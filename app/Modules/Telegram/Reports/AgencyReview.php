<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Reports;

use App\Core\Exceptions\ValidationException;
use App\Modules\Agency\Enums\AgencyRequestStatus;
use App\Modules\Agency\Models\AgencyLevel;
use App\Modules\Agency\Models\AgencyRequest;
use App\Modules\Agency\Services\AgencyActions;
use App\Modules\Agency\Services\AgencyLevels;
use App\Modules\Auth\Actor;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Telegram\Update\GroupHandler;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Exceptions\AccountChangedException;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Persian;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Log\LoggerInterface;

/**
 * «✅ تایید» (then a level) and «❌ رد» under an agency request in the main bot's report group, for its bot admins only —
 * under a renewal request, «✅ تایید» moves the agent's end on by the program's term at once.
 * A press reaching an agent's bot decides nothing: callback data is the client's to write, and an agent is their own
 * bot's admin. Decisions go through AgencyActions, as the agents page's do; an admin's own request is another admin's.
 */
final class AgencyReview implements GroupHandler
{
    /** What the buttons' callback data starts with: `ag:<action>:<request id>[:<level id>]`. */
    public const PREFIX = 'ag:';

    private const APPROVE = 'ok';
    private const LEVEL = 'lv';
    private const REJECT = 'no';
    private const BACK = 'bk';

    private const NOT_FOUND = 'این درخواست پیدا نشد.';
    private const NO_LEVELS = 'هنوز سطح نمایندگی تعریف نشده است؛ در پنل، صفحه «نمایندگان»، بخش «سطح‌ها» یکی بسازید.';
    private const LEVEL_GONE = 'این سطح دیگر وجود ندارد؛ دوباره «تایید» را بزنید.';
    private const LEVEL_CHANGED = 'نام یا قیمت این سطح عوض شده است؛ سطح‌ها را دوباره ببینید و انتخاب کنید.';
    private const APPROVED = '✅ نماینده شد، با سطح «%s».';
    private const REJECTED = '❌ درخواست رد شد.';
    private const RENEWED = '✅ نمایندگی تمدید شد تا %s.';

    public function __construct(
        private readonly GroupButtons $groupButtons,
        private readonly AgencyActions $agency,
        private readonly AgencyLevels $levels,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The two buttons under a waiting request, «تایید» on a Persian reader's right.
     *
     * @return list<list<array<string, mixed>>>
     */
    public static function buttons(int $requestId): array
    {
        return InlineKeyboard::make()
            ->row(InlineKeyboard::callback('❌ رد', CallbackData::build(self::PREFIX, self::REJECT, $requestId), 'danger'), InlineKeyboard::callback('✅ تایید', CallbackData::build(self::PREFIX, self::APPROVE, $requestId), 'success'))
            ->build()['inline_keyboard'];
    }

    /** A press on one of the buttons. */
    public function handle(Update $update): void
    {
        $args = $update->callbackArgs(self::PREFIX) ?? [];
        $action = $args[0] ?? '';
        // A level's button drawn before it carried its price has three: it picks again.
        $shaped = in_array($action, [self::APPROVE, self::REJECT, self::BACK], true) ? count($args) === 2 : ($action === self::LEVEL && in_array(count($args), [3, 4], true));
        if (!$shaped || !CurrentBot::isMain()) {
            $this->groupButtons->answer($update);

            return;
        }

        $admin = $this->groupButtons->presser($update, GroupButtons::onlyAdmins('درخواست نمایندگی را تایید یا رد کنند'));
        if ($admin === null) {
            return;
        }

        $request = AgencyRequest::query()->with(['user', 'level'])->find((int) $args[1]);
        if ($request === null || $request->status !== AgencyRequestStatus::Pending) {
            $this->groupButtons->dismiss($update, $request === null ? self::NOT_FOUND : AgencyActions::decided($request));

            return;
        }

        match (true) {
            $action === self::REJECT => $this->reject($update, $request, $admin),
            // A renewal is approved at once, by the program's term; it has no level to pick.
            $request->isRenewal() => $action === self::APPROVE ? $this->renew($update, $request, $admin) : $this->groupButtons->answer($update),
            $action === self::LEVEL => $this->approve($update, $request, $args, $admin),
            $action === self::APPROVE => $this->pickLevel($update, $request),
            default => $this->showButtons($update, self::buttons($request->id)),
        };
    }

    /** «تایید» opened: a button per level, in the admin's order, and «بازگشت»; the press answered with `$alert`, when given. */
    private function pickLevel(Update $update, AgencyRequest $request, ?string $alert = null): void
    {
        $levels = $this->levels->ordered();
        if ($levels->isEmpty()) {
            $this->groupButtons->answer($update, self::NO_LEVELS, alert: true);

            return;
        }

        $buttons = $levels->map(static fn(AgencyLevel $level): array => InlineKeyboard::callback(
            sprintf('🏅 %s · %s', $level->name, Money::format($level->price_per_gb)),
            CallbackData::build(self::PREFIX, self::LEVEL, $request->id, $level->id, CallbackData::mark(...self::offered($level))),
            'success',
        ))->values()->all();
        $back = InlineKeyboard::callback('⬅️ بازگشت', CallbackData::build(self::PREFIX, self::BACK, $request->id));

        $this->showButtons($update, InlineKeyboard::make()->grid($buttons, 2)->row($back)->build()['inline_keyboard'], $alert);
    }

    /**
     * What a level's button says of it, for its press to be held to.
     *
     * @return list<string>
     */
    private static function offered(AgencyLevel $level): array
    {
        return [$level->name, Money::format($level->price_per_gb)];
    }

    /**
     * The request's buttons replaced by `$rows`; the press answered with `$alert` in a popup, when given.
     *
     * @param list<list<array<string, mixed>>> $rows
     */
    private function showButtons(Update $update, array $rows, ?string $alert = null): void
    {
        $this->groupButtons->buttons($update, $rows);
        $this->groupButtons->answer($update, $alert, alert: $alert !== null);
    }

    /** @param list<string> $args A level's button's: the action, the request, the level, and the mark of what it said of it */
    private function approve(Update $update, AgencyRequest $request, array $args, User $admin): void
    {
        $level = AgencyLevel::query()->find((int) $args[2]);
        if ($level === null) {
            $this->showButtons($update, self::buttons($request->id), self::LEVEL_GONE);

            return;
        }
        if (!CallbackData::isAbout($args, ...self::offered($level))) {
            $this->pickLevel($update, $request, self::LEVEL_CHANGED);

            return;
        }

        if ($this->decide($update, $request, fn() => $this->agency->approve($request, Actor::groupAdmin($admin), $level, null))) {
            $this->decided($update, $request, sprintf(self::APPROVED, $level->name), 'approved');
        }
    }

    /**
     * A renewal's «تایید»: the agent's end moved on by the program's term (AgencyActions::termEnd()). Refused as it stands
     * — no term in the program, no end to move on, past the last day the shop keeps —, it keeps waiting with its buttons,
     * for the panel's «نمایندگان» to give an end of its own.
     */
    private function renew(Update $update, AgencyRequest $request, User $admin): void
    {
        if ($this->decide($update, $request, fn() => $this->agency->renew($request, Actor::groupAdmin($admin), $this->agency->termEnd($request)))) {
            $this->decided($update, $request, sprintf(self::RENEWED, $request->extended_to === null ? '—' : Persian::date($request->extended_to, withTime: true)), 'approved');
        }
    }

    private function reject(Update $update, AgencyRequest $request, User $admin): void
    {
        if ($this->decide($update, $request, fn() => $this->agency->reject($request, Actor::groupAdmin($admin), null))) {
            $this->decided($update, $request, self::REJECTED, 'rejected');
        }
    }

    /**
     * `$decision` made on the request; false after a popup saying what refused it: the admin's own request keeps its
     * buttons as they are, for another admin; one decided meanwhile loses them; one refused as it stands (the agency would
     * end past the last day the shop keeps) still waits, its two buttons there — back from the levels — for another try.
     *
     * @param \Closure(): mixed $decision
     */
    private function decide(Update $update, AgencyRequest $request, \Closure $decision): bool
    {
        try {
            $decision();

            return true;
        } catch (ActorRefusedException $e) {
            $this->groupButtons->answer($update, $e->getMessage(), alert: true);
        } catch (AccountChangedException|ModelNotFoundException) {
            // Its customer's account changed, or was merged into another (the request with it), this very moment: it still waits.
            $this->showButtons($update, self::buttons($request->id), AccountChangedException::MESSAGE);
        } catch (ValidationException $e) {
            if (array_key_exists('status', $e->errors())) {
                $this->groupButtons->dismiss($update, $e->getMessage());
            } elseif ($request->isRenewal()) {
                $this->groupButtons->answer($update, $e->getMessage(), alert: true);
            } else {
                $this->showButtons($update, self::buttons($request->id), $e->getMessage());
            }
        }

        return false;
    }

    /** The request decided here: its buttons gone, the press answered with `$word`, the decision (`$as`) logged. */
    private function decided(Update $update, AgencyRequest $request, string $word, string $as): void
    {
        $this->groupButtons->buttons($update, null);
        $this->groupButtons->answer($update, $word);
        $this->logger->info('Agency request {id} {decision} from the report group by {reviewer}', ['id' => $request->id, 'decision' => $as, 'reviewer' => $request->reviewer]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Agency\Services;

use App\Core\Database\Ledger;
use App\Core\Database\OpenedRow;
use App\Core\Database\Transitions;
use App\Core\Exceptions\KeyReusedException;
use App\Core\Exceptions\ValidationException;
use App\Modules\Agency\DTO\AgencyTerms;
use App\Modules\Agency\DTO\SellingTerms;
use App\Modules\Agency\Enums\AgencyRequestKind;
use App\Modules\Agency\Enums\AgencyRequestStatus;
use App\Modules\Agency\Models\AgencyLevel;
use App\Modules\Agency\Models\AgencyRequest;
use App\Modules\Auth\Actor;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Notifications\Enums\Delivery;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Tutorials\Services\DefaultTutorials;
use App\Modules\Users\Exceptions\AccountChangedException;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\StaffAccounts;
use App\Support\Input;
use App\Support\LocalTime;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Traffic;
use App\Support\Validation;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;

/**
 * Decisions about the agency («نمایندگی»), wherever they are made: a customer's request, support's verdict (the agents
 * page or the report group's buttons), an agent's terms, their traffic set right, the agency ended. Each is one
 * transaction — a verdict a compare-and-swap, the loser told which verdict stood (decided()) — and only the call that
 * decided tells the customer. Approval opens the agent's shop (their bot row and its wallet); a returning agent's shop is
 * switched on again, everything kept.
 */
final class AgencyActions
{
    /** What the customer may write about themselves with their request. */
    public const NOTE_MAX = 500;

    /** Refusals of terms for a customer who never was an agent, or whose agency ended (often a moment ago, elsewhere). */
    public const NOT_AGENT = 'این کاربر نماینده نیست.';
    public const AGENCY_ENDED = 'نمایندگی این کاربر پایان یافته است.';

    /** Refusals of a renewal's end: the program's term to give, an agency with no end to move on, an end not ahead. */
    public const RENEWAL_NO_TERM = 'در تنظیمات نمایندگی مدتی برای نمایندگی تعیین نشده است؛ پایان تازه را خودتان بدهید: در «نمایندگان» پنل یا «⚙️ مدیریت» ربات.';
    public const RENEWAL_NO_END = 'نمایندگی این نماینده دیگر تاریخ پایان ندارد؛ درخواست را رد کنید، یا پایان تازه را خودتان بدهید: در «نمایندگان» پنل یا «⚙️ مدیریت» ربات.';
    public const END_PASSED = 'تاریخ پایان تازه باید در آینده باشد.';
    public const END_EARLIER = 'پایان تازه نمی‌تواند زودتر از پایان فعلی نمایندگی باشد؛ برای کوتاه کردن نمایندگی، شرایط فروش نماینده را عوض کنید.';

    /** Why an agent's renewal request is not filed: one waits already, or their agency has no end to move on. */
    public const RENEWAL_WAITING = 'درخواست تمدید نمایندگی شما در انتظار بررسی است؛ نتیجه به شما اعلام می‌شود.';
    public const RENEWAL_NOT_NEEDED = 'نمایندگی شما تاریخ پایان ندارد؛ نیازی به تمدید نیست.';

    /** A renewal request still waiting when the agency ended: closed with it. */
    public const RENEWAL_CLOSED = 'با لغو نمایندگی بسته شد.';

    /** The most traffic the shop sets right at once, in GB. */
    private const ADJUST_MAX_GB = 100_000;

    public function __construct(
        private readonly AgencySettings $settings,
        private readonly AgencyStanding $standing,
        private readonly AgentBots $bots,
        private readonly PaymentMethods $methods,
        private readonly TrafficPool $pool,
        private readonly ShopReports $reports,
        private readonly CustomerNotifier $notifier,
        private readonly ConnectionInterface $db,
        private readonly DefaultTutorials $tutorials,
    ) {}

    /** Whether the customer may ask to become an agent: in the main shop, the program on, not an agent, no request waiting. */
    public function mayRequest(User $user): bool
    {
        return CurrentBot::isMain() && $this->settings->enabled() && !$user->isAgent() && $this->pendingRequest($user) === null;
    }

    /** The customer's request to become an agent still waiting for support, if they have one. */
    public function pendingRequest(User $user): ?AgencyRequest
    {
        return self::pending($user, AgencyRequestKind::Join);
    }

    /**
     * Whether the agent may ask for their agency's end to be moved on («درخواست تمدید نمایندگی»): an agent with a shop
     * whose agency has an end, passed or not, and no such request waiting. The program's switch has no say: it closes
     * the door to new agents, not to the ones there are.
     */
    public static function mayRequestRenewal(User $agent): bool
    {
        $bot = $agent->ownBot;

        return $agent->isAgent() && $bot !== null && $bot->agency_expires_at !== null && self::pendingRenewal($agent) === null;
    }

    /** The agent's request for their agency's end to be moved on still waiting for support, if they have one. */
    public static function pendingRenewal(User $agent): ?AgencyRequest
    {
        return self::pending($agent, AgencyRequestKind::Renewal);
    }

    /**
     * Files the agent's request for their agency's end to be moved on — from the main bot, their panel or their own
     * bot's «مدیریت», whichever shop the code runs in —; null when they may not (mayRequestRenewal()). Under a lock on
     * their row, so two taps make one. Its report goes to the main bot's group, with «تایید» / «رد» (AgencyReview).
     */
    public function requestRenewal(User $agent): ?AgencyRequest
    {
        return $this->db->transaction(function () use ($agent): ?AgencyRequest {
            $row = User::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($agent->id)->lockForUpdate()->first();
            if ($row === null || !self::mayRequestRenewal($row)) {
                return null;
            }

            $request = AgencyRequest::query()->create(['user_id' => $row->id, 'kind' => AgencyRequestKind::Renewal->value]);
            $this->reports->agencyRequested($request);

            return $request;
        });
    }

    /**
     * The end the program's term gives a renewal request's agent now (AgencyStanding::renewalEnd()) — what the report
     * group's «تایید» gives, and the panel's when it names none.
     *
     * @throws ValidationException 422 on `expires_at`: the program sets no term, the agent's agency has no end any more,
     *                             or the term ends past the last day the shop keeps (LocalTime::LAST_DAY)
     */
    public function termEnd(AgencyRequest $request): Carbon
    {
        $bot = $request->user->ownBot;
        if ($bot === null || $bot->agency_expires_at === null) {
            throw ValidationException::on('expires_at', self::RENEWAL_NO_END);
        }
        $end = $this->standing->renewalEnd($bot) ?? throw ValidationException::on('expires_at', self::RENEWAL_NO_TERM);
        self::refuseTooLongTerm($end);

        return $end;
    }

    /**
     * Approves an agent's renewal request: their agency's end becomes `$end` (null: none at all) — never earlier than an
     * end still ahead —, written with the request's verdict in one transaction that takes the agent's row first, as
     * revoke() does. Once committed they are told the renewal, and the end settles as a changed end does
     * (AgencyStanding::settle()): a suspension for an end passed lifts when the new one lies ahead — their bot selling
     * again told after the renewal. Nobody approves their own request.
     *
     * @throws ActorRefusedException 403 their own request
     * @throws ValidationException 422 on `status`: decided meanwhile (decided()), or the agency ended; on `expires_at`:
     *                             an end not ahead, earlier than the end still ahead, or past the last day the shop keeps
     */
    public function renew(AgencyRequest $request, Actor $actor, ?Carbon $end): AgencyRequest
    {
        if (!$request->isRenewal()) {
            throw new \LogicException("Agency request #{$request->id} asks to become an agent, not for a renewal.");
        }
        if ($request->status !== AgencyRequestStatus::Pending) {
            throw ValidationException::on('status', self::decided($request));
        }
        if ($actor->is($request->user_id)) {
            throw ActorRefusedException::ownRequest();
        }
        if ($end !== null && !$end->isFuture()) {
            throw ValidationException::on('expires_at', self::END_PASSED);
        }
        if ($end !== null && LocalTime::tooLate($end)) {
            throw ValidationException::on('expires_at', SellingTerms::endTooLate());
        }

        [$agent, $bot] = $this->db->transaction(function () use ($request, $actor, $end): array {
            $agent = User::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($request->user_id)->lockForUpdate()->first();
            $bot = $agent?->ownBot;
            if ($agent === null || !$agent->isAgent() || $bot === null) {
                // An agency ended closes its renewal (revoke()): one still waiting is told as decided, else as ended.
                throw ValidationException::on('status', $request->refresh()->status !== AgencyRequestStatus::Pending ? self::decided($request) : ($agent === null ? self::NOT_AGENT : self::notAgent($agent)));
            }
            $kept = $bot->agency_expires_at;
            // To the minute, as an end is kept and compared (SellingTerms::same()).
            if ($end !== null && $kept !== null && $kept->isFuture() && intdiv($end->getTimestamp(), 60) < intdiv($kept->getTimestamp(), 60)) {
                throw ValidationException::on('expires_at', self::END_EARLIER);
            }
            if (!Transitions::move($request, 'status', [AgencyRequestStatus::Pending], AgencyRequestStatus::Approved, ['extended_to' => $end, 'reviewer' => $actor->name(), 'decided_at' => now()])) {
                throw ValidationException::on('status', self::decided($request));
            }
            if ($this->standing->moveEnd($bot, $end)) {
                // One of the terms a form of theirs holds (change()).
                $agent->forceFill(['agency_saved_at' => OpenedRow::stamp($agent->agency_saved_at)])->save();
            }
            $this->reports->agencyDecided($request);

            return [$agent, $bot];
        });

        $this->notifier->agencyRenewed($agent, $end);
        $this->standing->settle($bot);

        return $request;
    }

    /**
     * Files the customer's request; null when they may not (mayRequest()). Under a lock on their row, so two taps make one.
     *
     * @throws ValidationException 422 on `note`: none, or longer than NOTE_MAX
     */
    public function request(User $user, string $note): ?AgencyRequest
    {
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > self::NOTE_MAX) {
            throw ValidationException::on('note', $note === '' ? 'چند کلمه درباره خودتان بنویسید.' : Validation::tooLong('توضیح', self::NOTE_MAX));
        }

        return $this->db->transaction(function () use ($user, $note): ?AgencyRequest {
            $row = User::query()->whereKey($user->id)->lockForUpdate()->first();
            if ($row === null || !$this->mayRequest($row)) {
                return null;
            }

            $request = AgencyRequest::query()->create(['user_id' => $row->id, 'note' => $note]);
            $this->reports->agencyRequested($request);

            return $request;
        });
    }

    /**
     * Approves a request on a level with `$credit` and `$selling` terms (the program's defaults when null). Their shop
     * opens and they are notified. Nobody approves their own request.
     *
     * @throws ActorRefusedException 403 their own request
     * @throws ValidationException 422 on `status`: decided meanwhile (decided()); on `level_id`: the level deleted
     *                             meanwhile; on `expires_at`: the program's term, counted from now, ends past the last
     *                             day the shop keeps (LocalTime::LAST_DAY)
     * @throws AccountChangedException 409 its customer's Telegram account changed since the request was read
     * @throws ModelNotFoundException their account was merged into another since, the request with it
     */
    public function approve(AgencyRequest $request, Actor $actor, AgencyLevel $level, ?string $credit, ?SellingTerms $selling = null): AgencyRequest
    {
        if ($request->isRenewal()) {
            // Its approval would open the agent's shop afresh (begin()): their minimum's months and a suspension gone.
            throw new \LogicException("Agency request #{$request->id} asks for a renewal: renew() approves it.");
        }
        if ($actor->is($request->user_id)) {
            throw ActorRefusedException::ownRequest();
        }
        $credit ??= $this->settings->defaultCredit();
        $selling ??= $this->standing->defaults();
        // An end the owner typed is held to the bound as it is read (SellingTerms::fromInput()); the program's is here.
        self::refuseTooLongTerm($selling->expiresAt);
        $returning = $this->db->transaction(function () use ($request, $level, $credit, $selling, $actor): ?Bot {
            if (!self::hold($level)) {
                throw ValidationException::on('level_id', AgencyTerms::NO_LEVEL);
            }
            if (!Transitions::move($request, 'status', [AgencyRequestStatus::Pending], AgencyRequestStatus::Approved, ['level_id' => $level->id, 'reviewer' => $actor->name(), 'decided_at' => now()])) {
                throw ValidationException::on('status', self::decided($request));
            }
            $returning = StaffAccounts::change($request->user, fn(): ?Bot => $this->assign($request->user, $level, $credit, $selling));
            $this->reports->agencyDecided($request);

            return $returning;
        });

        if ($returning !== null) {
            $this->bots->resume($returning);
        }
        $this->notifier->agencyApproved($request->user);

        return $request;
    }

    /**
     * Rejects a request — to become an agent, or a renewal — with the reason the customer reads (or none).
     *
     * @throws ValidationException 422 on `status`: decided meanwhile (decided())
     */
    public function reject(AgencyRequest $request, Actor $actor, ?string $reason): AgencyRequest
    {
        $this->db->transaction(function () use ($request, $reason, $actor): void {
            if (!Transitions::move($request, 'status', [AgencyRequestStatus::Pending], AgencyRequestStatus::Rejected, ['reason' => $reason, 'reviewer' => $actor->name(), 'decided_at' => now()])) {
                throw ValidationException::on('status', self::decided($request));
            }
            $this->reports->agencyDecided($request);
        });
        if ($request->isRenewal()) {
            $this->notifier->agencyRenewalRejected($request->user, $reason);
        } else {
            $this->notifier->agencyRejected($request->user, $reason);
        }

        return $request;
    }

    /**
     * Changes an agent's level or credit, and their terms of selling when given (AgencyStanding::change()) — on the terms
     * as they were opened (OpenedRow, `users.agency_saved_at`), read under the agent's lock: an agency ended at the same
     * moment is not given back. Returns whether they were told; null when nothing changed.
     *
     * @param array<string, mixed> $input AgencyTerms::fromInput()'s, and `updated_at`
     * @throws ValidationException 422 on `updated_at` (changed since the form was opened), on `status` (not an agent), or
     *                             under the terms' fields
     */
    public function change(User $agent, array $input): ?Delivery
    {
        $level = AgencyLevel::query()->find(Input::integer($input, 'level_id') ?? 0);
        [$changed, $moved] = $this->db->transaction(function () use ($agent, $input, $level): array {
            // The level's lock before the agent's, as its delete takes them; one deleted meanwhile is refused with the terms.
            if ($level !== null) {
                self::hold($level);
            }

            return OpenedRow::save($agent, $input, fn(): array => $this->write($agent, $input), 'agency_saved_at');
        }, Ledger::ATTEMPTS);

        if ($moved !== null) {
            $this->standing->settle($moved);
        }

        return $changed ? $this->notifier->agencyChanged($agent) : null;
    }

    /**
     * change()'s write, under the agent's lock: whether anything changed, and their shop when its terms of selling did.
     *
     * @param array<string, mixed> $input
     * @return array{bool, Bot|null}
     * @throws ValidationException
     */
    private function write(User $agent, array $input): array
    {
        if (!$agent->isAgent()) {
            throw ValidationException::on('status', self::notAgent($agent));
        }
        $bot = $agent->ownBot()->first();
        $terms = AgencyTerms::fromInput($input, $bot === null ? null : SellingTerms::of($bot));
        $moved = $terms->selling !== null && $bot !== null && $this->standing->change($bot, $terms->selling) ? $bot : null;
        $changed = $moved !== null || $agent->agency_level_id !== $terms->level->id || Money::compare($agent->credit_limit, $terms->credit) !== 0;
        if ($changed) {
            $agent->forceFill(['agency_level_id' => $terms->level->id, 'credit_limit' => $terms->credit, 'agency_saved_at' => OpenedRow::stamp($agent->agency_saved_at)])->save();
        }
        $agent->setRelation('agencyLevel', $terms->level)->setRelation('ownBot', $bot);

        return [$changed, $moved];
    }

    /**
     * Ends the agency: the level and credit go (a debt stays owed), their bot stops (Bot::status()) and its webhook is
     * taken down, their panel sessions and login link end, and a renewal request of theirs still waiting is closed
     * (RENEWAL_CLOSED; the agency's end tells them). Their shop is kept for a return. Of two at once, one does it.
     *
     * @throws ValidationException 422 on `status`: not an agent
     */
    public function revoke(User $agent, ?string $note): void
    {
        $bot = $this->db->transaction(function () use ($agent): ?Bot {
            // Lands only while they are an agent: of two at once, one ends it.
            if ($agent->newModelQuery()->whereKey($agent->id)->whereNotNull('agency_level_id')->update(['agency_level_id' => null, 'credit_limit' => '0']) !== 1) {
                throw ValidationException::on('status', self::notAgent($agent));
            }
            AgencyRequest::query()->where('user_id', $agent->id)->where('kind', AgencyRequestKind::Renewal->value)->where('status', AgencyRequestStatus::Pending->value)
                ->update(['status' => AgencyRequestStatus::Rejected->value, 'reason' => self::RENEWAL_CLOSED, 'decided_at' => now()]);
            $bot = $agent->refresh()->ownBot;
            if ($bot !== null) {
                Bot::query()->whereKey($bot->id)->increment('panel_epoch', 1, ['login_code' => null, 'login_code_expires_at' => null]);
            }

            return $bot;
        });

        if ($bot !== null) {
            $this->bots->takeDown($bot->refresh());
        }
        $this->notifier->agencyRevoked($agent, $note);
    }

    /**
     * Adds or (with a minus sign) removes GB of an agent's traffic, with the note they read on their ledger — under the
     * request's Idempotency-Key `$key` when it sent one: the same adjustment asked again is answered by the line it wrote,
     * never made twice (TrafficPool::adjust()).
     *
     * @param array<string, mixed> $input {gb, note?}
     * @throws ValidationException 422 on `status` (not an agent), `gb` (no amount, or more than the pool has) or `note`
     * @throws KeyReusedException 422 on `idempotency_key`: the key wrote another line
     */
    public function adjustTraffic(User $agent, Actor $actor, array $input, ?string $key = null): void
    {
        if (!$agent->isAgent()) {
            throw ValidationException::on('status', self::notAgent($agent));
        }
        $note = Input::note($input, 'note', Ledger::NOTE_MAX);
        $text = Input::text($input, 'gb');
        $less = in_array(mb_substr($text, 0, 1), ['-', '−'], true);
        $gb = Input::decimalOf($less ? mb_substr($text, 1) : $text);
        if ($gb === null || (float) $gb <= 0) {
            throw ValidationException::on('gb', 'حجم را به گیگابایت وارد کنید؛ برای کم کردن، عدد منفی بنویسید.');
        }
        if ((float) $gb > self::ADJUST_MAX_GB) {
            throw ValidationException::on('gb', 'هر بار حداکثر ' . Persian::number(self::ADJUST_MAX_GB) . ' گیگابایت اضافه یا کم می‌شود.');
        }

        $bot = $agent->ownBot ?? throw new \LogicException("Agent #{$agent->id} has no shop.");
        $this->pool->adjust($bot, $actor, ($less ? -1 : 1) * Traffic::bytesOfGb($gb), $note, $key);
    }

    /**
     * Writes the agent's level, credit and terms of selling (begun afresh: AgencyStanding::begin()) and opens their shop —
     * bot row, wallet and «آموزش» — the first time, in the caller's transaction. Returns their existing bot when it must
     * be resumed after the commit (AgentBots::resume()).
     */
    private function assign(User $agent, AgencyLevel $level, string $credit, SellingTerms $selling): ?Bot
    {
        $returning = !$agent->isAgent();
        $agent->forceFill(['agency_level_id' => $level->id, 'credit_limit' => $credit, 'agency_saved_at' => OpenedRow::stamp($agent->agency_saved_at)])->save();
        $agent->setRelation('agencyLevel', $level);

        $bot = $agent->ownBot;
        if ($bot !== null) {
            $this->standing->begin($bot, $selling);

            return $returning ? $bot : null;
        }

        $bot = $agent->ownBot()->create();
        $agent->setRelation('ownBot', $bot);
        $this->standing->begin($bot, $selling);
        // What every shop starts with: its built-in payment methods, and the default «آموزش».
        CurrentBot::run($bot, function (): void {
            $this->methods->createBuiltins();
            $this->tutorials->seed();
        });

        return null;
    }

    /**
     * Refuses an end the program's term works out past the last day the shop keeps (LocalTime::LAST_DAY).
     *
     * @throws ValidationException 422 on `expires_at`
     */
    private static function refuseTooLongTerm(?Carbon $end): void
    {
        if ($end !== null && LocalTime::tooLate($end)) {
            throw ValidationException::on('expires_at', LocalTime::tooLateFor('تاریخ پایان نمایندگی') . '؛ مدت نمایندگی را در تنظیمات نمایندگی کوتاه‌تر کنید یا تاریخ پایان را خودتان بنویسید.');
        }
    }

    /** The verdict that stood, for a verdict refused because the request was decided first. */
    public static function decided(AgencyRequest $request): string
    {
        return match ($request->status) {
            AgencyRequestStatus::Approved => 'این درخواست تایید شده است.',
            AgencyRequestStatus::Rejected => 'این درخواست رد شده است.',
            AgencyRequestStatus::Pending => 'این درخواست هنوز در انتظار بررسی است.',
        };
    }

    /** The customer's request of `$kind` still waiting for support, if they have one. */
    private static function pending(User $user, AgencyRequestKind $kind): ?AgencyRequest
    {
        return AgencyRequest::query()->where('user_id', $user->id)->where('kind', $kind->value)->where('status', AgencyRequestStatus::Pending->value)->latest('id')->first();
    }

    /** Why terms are refused: never an agent, or no longer one (their shop is kept when the agency ends). */
    private static function notAgent(User $user): string
    {
        return $user->ownBot()->exists() ? self::AGENCY_ENDED : self::NOT_AGENT;
    }

    /**
     * Holds the level an agent is about to be put on, for the caller's transaction, whose first statement it is: its
     * delete (AgencyLevels::delete()) waits for the agent to be on it, or was first; false when it was.
     */
    private static function hold(AgencyLevel $level): bool
    {
        return AgencyLevel::query()->whereKey($level->id)->sharedLock()->value('id') !== null;
    }
}

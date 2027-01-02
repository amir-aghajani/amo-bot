<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Reports\Customers;

use App\Core\Exceptions\DomainRuleException;
use App\Core\Exceptions\ValidationException;
use App\Modules\Auth\Actor;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Subscriptions\DTO\RefundQuote;
use App\Modules\Subscriptions\Enums\RefundReason;
use App\Modules\Subscriptions\Enums\SubscriptionAction;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Admin\Sections\Sales\ServiceMeter;
use App\Modules\Telegram\Admin\Sections\Sales\SubscriptionRefund;
use App\Modules\Telegram\Keyboard\InlineKeyboard;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Update\GroupHandler;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Models\User;
use App\Support\Input;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Traffic;
use App\Support\Unit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;

/**
 * «🛍 سرویس‌ها» on a customer's card in the report group (CustomerCards: the checks, the look, the questions): their
 * services, newest first, PER_PAGE a page — each a line with its state's icon, client, plan, location and end, and a
 * button opening it.
 *
 * A service's view says all of it — client and the customer's own name for it, plan, location, state, traffic, end,
 * devices, link; one the wallet pays as it is used («پرداخت به ازای مصرف») its meter in place of its quota and end: what it
 * used and cost so far, its price per GB, the last charge, «خاموش به‌خاطر موجودی» while off for the balance — with what
 * its state allows (SubscriptionActions::allowed()): «🔄 همگام‌سازی», «➕ زمان و حجم» (a preset,
 * asked again first, or an amount typed in reply to the bot's question), «⏸ غیرفعال» (asked first) or «▶️ فعال», «🗑 حذف»
 * (asked first — with money paid for what the service still has, what would go back to the customer's wallet
 * (RefundQuotes, its breakdown: why it is nothing, when the usage was last read) and the choice: that amount, none, or
 * another typed in reply within what was paid, asked again on the card; and which of its orders' gifts stay with the
 * customer (SubscriptionRefund::gifts()) — the amount carrying the fingerprint of the quote
 * it was chosen from, so one chosen of a quote that counts other orders since is refused and the choice shown afresh;
 * none for a service that ended). What gives is done once: a preset's «✔️ بله» carries a nonce drawn with it (CustomerCards::once()), a
 * typed amount answers its question once (CustomerCards::reply()) — pressed or answered again, by anyone, nothing more is
 * given (in an agent's shop, nothing more is drawn from their pool). Every change goes through SubscriptionActions under
 * the presser's name (Actor::groupAdmin()), by its rules; a refusal is a popup and the view as the service now stands.
 * The admin's own account, an agent's and a seat of the management are only read (CustomerCards::mayChange()); a
 * service of anyone but this customer is not found.
 */
final class CustomerServices implements GroupHandler, AnswersPrompts
{
    /** What the section's buttons' callback data starts with: `us:<action>:<customer id>[:<arg>…]`. */
    public const PREFIX = 'us:';

    /** The section opened from the card's front — the list, `[:<page>]` from 1. */
    public const OPEN = 'o';

    /** What a metered service's line in the list says in place of its end. */
    private const METERED = 'پرداخت به ازای مصرف';

    /** One service's view: `:<subscription id>`, as every action below. */
    private const VIEW = 'v';
    private const SYNC = 's';
    /**
     * «➕ زمان و حجم»: the presets; one asked again (`:<days>:<gb>`), then given (`:<days>:<gb>:<nonce>`); the question
     * for an amount typed.
     */
    private const EXTEND = 'x';
    private const EXTEND_ASK = 'xa';
    private const EXTEND_SET = 'xs';
    private const EXTEND_TYPED = 'xt';
    /** The switch off asked, then made; the switch on (nothing to ask). */
    private const DISABLE = 'd';
    private const DISABLE_SET = 'ds';
    private const ENABLE = 'e';
    /**
     * The delete asked, then made — with nothing given back (`rs:<subscription id>:<fingerprint>`), or with an amount to the
     * customer's wallet (`rg:<subscription id>:<amount>:<fingerprint>`) —, each with the fingerprint of the quote it was
     * asked by: a quote changed since is refused, a renewal paid meanwhile never deleted unseen; the question for an amount
     * typed (`rt`, asked with that fingerprint).
     */
    private const DELETE = 'r';
    private const DELETE_SET = 'rs';
    private const DELETE_REFUND = 'rg';
    private const DELETE_TYPED = 'rt';

    /** «➕ زمان و حجم»'s presets: label, days, gigabytes. */
    private const PRESETS = [['➕ ۷ روز', 7, 0], ['➕ ۳۰ روز', 30, 0], ['➕ ۱۰ گیگ', 0, 10], ['➕ ۵۰ گیگ', 0, 50]];

    /** Services a page of the list shows. */
    private const PER_PAGE = 8;

    private const SECTION = 'سرویس‌ها';
    private const NONE = 'هیچ سرویسی ندارد.';
    private const NOT_FOUND = 'این سرویس پیدا نشد.';
    private const STALE = 'این کار برای این سرویس دیگر ممکن نیست؛ کارت به‌روز شد.';
    private const OPEN_ORDER = "⏳ سفارش \u{200E}#%d این سرویس هنوز تمام نشده است؛ تا آن موقع حذف نمی‌شود.";

    private const SYNCED = '🔄 از پنل خوانده شد.';
    private const GONE_FROM_PANEL = '⚫️ کلاینتش دیگر روی پنل نیست.';
    private const EXTENDED = '✅ %s به سرویس %s اضافه شد؛ مشتری خبردار شد.';
    private const DISABLED = '⏸ غیرفعال شد.';
    private const ENABLED = '▶️ فعال شد.';
    /** Enabled, a metered one its wallet or the agent's traffic keeps off still: its state on the card says which. */
    private const ENABLED_OFF = '⏸ دیگر غیرفعال نیست، ولی هنوز خاموش است؛ دلیلش در وضعیت سرویس آمده است.';
    private const DELETED = '🗑 سرویس %s حذف شد.';
    private const DELETED_REFUND = '🗑 سرویس %s حذف شد و %s به کیف پول مشتری برگشت.';

    private const HOW_MUCH = '➕ <b>چه مقدار به آن اضافه شود؟</b> مشتری خبردار می‌شود.';
    private const ASK_EXTEND = '❓ <b>%s به سرویس <code>%s</code> اضافه شود؟</b> مشتری خبردار می‌شود.';
    private const ASK_DISABLE = '❓ <b>سرویس <code>%s</code> غیرفعال شود؟</b> کلاینتش روی پنل خاموش می‌شود و مشتری خبردار می‌شود.';
    private const ASK_DELETE = '❓ <b>سرویس <code>%s</code> حذف شود؟</b> کلاینتش از پنل سرور هم پاک می‌شود و این کار برگشت ندارد.';
    private const CUSTOMER_TOLD = ' مشتری خبردار می‌شود.';
    /** A metered service's delete, said with its question: its last usage read and charged first (SubscriptionActions::delete()). */
    private const METERED_DELETE = '📊 پیش از حذف، مصرف آخر سرویس از پنل خوانده و هزینه‌اش از کیف پول مشتری برداشته می‌شود؛ اگر پنل جواب ندهد سرویس حذف نمی‌شود.';
    private const ASK_REFUND = ' چه مقدار به کیف پول مشتری برگردد؟ مبلغ همان لحظه حذف به کیف پولش می‌رود.';
    /** Of a service not running, the delete is told only with money going back (SubscriptionActions::delete()). */
    private const TOLD_IF_REFUND = ' اگر مبلغی برگردد مشتری خبردار می‌شود؛ بدون بازگشت وجه به او چیزی گفته نمی‌شود.';
    private const ASK_DELETE_REFUND = '❓ <b>سرویس <code>%s</code> حذف شود و %s به کیف پول مشتری برگردد؟</b> کلاینتش از پنل سرور هم پاک می‌شود و این کار برگشت ندارد. مشتری خبردار می‌شود.';
    /** Nothing goes back, and why (the quote's reason, or nothing paid). */
    private const NOTHING_BACK = '💰 %s؛ چیزی به کیف پول مشتری برنمی‌گردد.';

    private const TYPE_REFUND = 'چند تومان از پرداخت سرویس %s به کیف پول مشتری برگردد؟ عددی از ۰ تا %s بنویسید؛ ۰ یعنی بدون بازگشت وجه. بعد، حذف روی کارت یک بار دیگر پرسیده می‌شود.';
    private const REFUND_PLACEHOLDER = '50000';
    private const REFUND_SET = '✏️ مبلغ ثبت شد؛ برای حذف، «✔️ بله» را روی کارت بزنید.';

    private const TYPE_AMOUNT = 'چند روز و چند گیگ به سرویس %s اضافه شود؟ اول روز و بعد گیگ را با یک فاصله بنویسید؛ مثلا «30 10»، یا «30 0» فقط برای روز.';
    private const TYPE_PLACEHOLDER = '30 10';
    private const TYPE_HOW = 'اول تعداد روز و بعد گیگ را با یک فاصله بنویسید؛ مثلا «30 10»، یا «30 0» فقط برای روز.';

    public function __construct(
        private readonly CustomerCards $cards,
        private readonly SubscriptionActions $actions,
        private readonly RefundQuotes $quotes,
        private readonly ProviderRegistry $providers,
        private readonly MeteringSettings $metering,
    ) {}

    public function handle(Update $update): void
    {
        $press = $this->cards->press($update, self::PREFIX);
        if ($press === null) {
            return;
        }
        if (!self::shaped($press)) {
            $this->cards->answer($press);

            return;
        }
        if ($press->action === self::OPEN) {
            $this->showList($press, $press->int(0) ?? 1);

            return;
        }

        $service = self::serviceOf($press->user, (int) $press->int(0));
        if ($service === null) {
            // Gone meanwhile, or a forged number of someone else's: the list as it is.
            $this->showList($press, 1, self::NOT_FOUND, alert: true);

            return;
        }

        try {
            match ($press->action) {
                self::SYNC => $this->sync($press, $service),
                self::EXTEND => $this->showExtend($press, $service),
                self::EXTEND_ASK => $this->askExtend($press, $service, (int) $press->int(1), (int) $press->int(2)),
                self::EXTEND_SET => $this->extend($press, $service, (int) $press->int(1), (int) $press->int(2), $press->args[3]),
                self::EXTEND_TYPED => $this->askAmount($press, $service),
                self::DISABLE => $this->askSwitchOff($press, $service),
                self::DISABLE_SET => $this->disable($press, $service),
                self::ENABLE => $this->enable($press, $service),
                self::DELETE => $this->askDelete($press, $service),
                self::DELETE_SET => $this->delete($press, $service, 0, $press->args[1] ?? null),
                self::DELETE_REFUND => $this->delete($press, $service, (int) $press->int(1), $press->args[2] ?? null),
                self::DELETE_TYPED => $this->askRefund($press, $service),
                default => $this->showService($press, $service),
            };
        } catch (DomainRuleException $e) {
            // A press the card did not offer (a forged one, or a card older than the service), or one its rules or its
            // panel refused: refused in a popup, the view as the service now stands.
            $this->refresh($press, $service->id, CustomerCards::words($e), alert: true);
        } catch (ModelNotFoundException) {
            $this->showList($press, 1, self::NOT_FOUND, alert: true);
        }
    }

    /**
     * «✍️ مقدار دلخواه» answered: «30 10» — days, then gigabytes, in any digits — given to the service, the card back on
     * its view; «✏️ مبلغ دیگر» answered: the amount to give back with the delete (refunded()). Anything else asked
     * again. A refusal is CustomerCards::reply()'s to word (the question kept).
     *
     * @throws DomainRuleException
     */
    public function answered(CardReply $reply): void
    {
        $service = in_array($reply->kind, [self::EXTEND_TYPED, self::DELETE_TYPED], true) ? self::serviceOf($reply->user, (int) $reply->int(0)) : null;
        if ($service === null) {
            $this->closeOnList($reply);

            return;
        }
        $this->cards->mayChange($reply->user, $reply->admin);
        if ($reply->kind === self::DELETE_TYPED) {
            $this->refunded($reply, $service);

            return;
        }
        $amounts = self::amounts($reply->text);
        if ($amounts === null) {
            $this->cards->retry($reply, self::TYPE_HOW);

            return;
        }

        [$days, $gigabytes] = $amounts;
        try {
            $this->give($service, $reply->admin, $days, $gigabytes);
        } catch (ModelNotFoundException) {
            $this->closeOnList($reply);

            return;
        }
        $now = self::serviceOf($reply->user, $service->id) ?? $service;
        [$html, $rows] = $this->view($reply->user, $reply->admin, $now);
        $this->cards->done($reply, sprintf(self::EXTENDED, Messages::gift($days, Traffic::bytesOfGb($gigabytes)), $service->remote_name), $html, $rows);
    }

    /** Whether the press carries what its action needs: a page or nothing for the list, the service, a preset's amounts. */
    private static function shaped(CardPress $press): bool
    {
        $numbers = count(array_filter(array_keys($press->args), static fn(int $i): bool => $press->int($i) !== null));

        return match ($press->action) {
            self::OPEN => count($press->args) <= 1 && $numbers === count($press->args),
            self::VIEW, self::SYNC, self::EXTEND, self::EXTEND_TYPED, self::DISABLE, self::DISABLE_SET, self::ENABLE, self::DELETE, self::DELETE_TYPED => count($press->args) === 1 && $numbers === 1,
            // One drawn before it carried a fingerprint asks again (delete()).
            self::DELETE_SET => $press->int(0) !== null && (count($press->args) === 1 || (count($press->args) === 2 && preg_match(RefundQuotes::FINGERPRINT, $press->args[1]) === 1)),
            // One carrying no fingerprint is refused by the delete's own rule (`refund_fingerprint`), as a forged one.
            self::DELETE_REFUND => $press->int(0) !== null && $press->int(1) !== null && (count($press->args) === 2 || (count($press->args) === 3 && preg_match(RefundQuotes::FINGERPRINT, $press->args[2]) === 1)),
            self::EXTEND_ASK => count($press->args) === 3 && $numbers === 3,
            self::EXTEND_SET => count($press->args) === 4 && $press->int(0) !== null && $press->int(1) !== null && $press->int(2) !== null
                && preg_match(CustomerCards::NONCE, $press->args[3]) === 1,
            default => false,
        };
    }

    /** The customer's service `$id` in the shop; null when it is gone or someone else's. */
    private static function serviceOf(User $user, int $id): ?Subscription
    {
        return Subscription::query()->with(['plan', 'server'])->where('user_id', $user->id)->find($id);
    }

    /** The list's page `$page` (from 1, kept within the pages there are), with its buttons; the press answered with `$word`. */
    private function showList(CardPress $press, int $page, ?string $word = null, bool $alert = false): void
    {
        [$html, $rows] = self::list($press->user, $page);
        $this->cards->show($press, $html, $rows, $word, $alert);
    }

    /** The service's view, with its buttons; the press answered with `$word`. */
    private function showService(CardPress $press, Subscription $service, ?string $word = null, bool $alert = false): void
    {
        [$html, $rows] = $this->view($press->user, $press->admin, $service);
        $this->cards->show($press, $html, $rows, $word, $alert);
    }

    /** The service `$id` read again and its view shown — the list when it is gone —; the press answered with `$word`. */
    private function refresh(CardPress $press, int $id, string $word, bool $alert = false): void
    {
        $service = self::serviceOf($press->user, $id);
        if ($service === null) {
            $this->showList($press, 1, $word, $alert);

            return;
        }
        $this->showService($press, $service, $word, $alert);
    }

    /** A question about a service gone meanwhile: the card back on the list, the question deleted. */
    private function closeOnList(CardReply $reply): void
    {
        [$html, $rows] = self::list($reply->user, 1);
        $this->cards->done($reply, self::NOT_FOUND, $html, $rows);
    }

    /**
     * The list's words and buttons: a line and a button a service (a Persian reader's right first in each row), then
     * «⬅️ بعدی» / «➡️ قبلی» when there are more pages, and «⬅️ بازگشت».
     *
     * @return array{string, list<list<array<string, mixed>>>}
     */
    private static function list(User $user, int $page): array
    {
        $total = Subscription::query()->where('user_id', $user->id)->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $services = Subscription::query()->with(['plan', 'server'])->where('user_id', $user->id)->orderByDesc('id')->forPage($page, self::PER_PAGE)->get();

        $lines = [CustomerCards::header($user, self::SECTION), ''];
        if ($total === 0) {
            $lines[] = self::NONE;
        } else {
            $lines[] = '🛍 ' . Persian::number($total) . ' سرویس' . ($pages > 1 ? ' · صفحه ' . Persian::number($page) . ' از ' . Persian::number($pages) : '');
            foreach ($services as $service) {
                $lines[] = implode(' · ', [self::icon($service) . ' <code>' . CustomerCards::name($service->remote_name) . '</code>', self::plan($service), CustomerCards::name($service->server->name), $service->isMetered() ? self::METERED : Messages::expiry($service->expires_at, $service->duration_hours, $service->isExpiredByTraffic())]);
            }
        }

        // A button's label is plain text: the client's name as it is.
        $buttons = $services->map(static fn(Subscription $service): array => CustomerCards::button(
            self::icon($service) . ' ' . CustomerCards::label($service->remote_name),
            CustomerCards::data(self::PREFIX, self::VIEW, $user->id, $service->id),
        ))->values()->all();
        $rows = InlineKeyboard::make()->grid($buttons, 2)->row(...CustomerCards::paging(self::PREFIX, $user->id, $page, $pages))->row(CustomerCards::back($user->id))->build()['inline_keyboard'];

        return [implode("\n", $lines), $rows];
    }

    /**
     * A service's view: its words, then what its state allows — «🔄 همگام‌سازی», «➕ زمان و حجم», «⏸ غیرفعال» or «▶️ فعال»,
     * «🗑 حذف» — and «⬅️ سرویس‌ها». The admin's own account, an agent's or a seat of the management gets only the way
     * back and why.
     *
     * @return array{string, list<list<array<string, mixed>>>}
     */
    private function view(User $user, User $admin, Subscription $service): array
    {
        $toList = CustomerCards::button('⬅️ سرویس‌ها', CustomerCards::data(self::PREFIX, self::OPEN, $user->id));
        $locked = $this->cards->lockOf($user, $admin);
        if ($locked !== null) {
            return [$this->text($user, $service) . "\n\n" . $locked, InlineKeyboard::make()->row($toList)->build()['inline_keyboard']];
        }

        $allowed = $this->actions->allowed($service);
        $data = static fn(string $action): string => CustomerCards::data(self::PREFIX, $action, $user->id, $service->id);
        $buttons = array_values(array_filter([
            $allowed[SubscriptionAction::Sync->value] ? CustomerCards::button('🔄 همگام‌سازی', $data(self::SYNC)) : null,
            $allowed[SubscriptionAction::Extend->value] ? CustomerCards::button('➕ زمان و حجم', $data(self::EXTEND)) : null,
            $allowed[SubscriptionAction::Disable->value] ? CustomerCards::button('⏸ غیرفعال', $data(self::DISABLE)) : null,
            $allowed[SubscriptionAction::Enable->value] ? CustomerCards::button('▶️ فعال', $data(self::ENABLE), 'success') : null,
            $allowed[SubscriptionAction::Delete->value] ? CustomerCards::button('🗑 حذف', $data(self::DELETE), 'danger') : null,
        ]));
        $open = $allowed[SubscriptionAction::Delete->value] ? null : SubscriptionActions::openOrderOf($service);
        $html = $this->text($user, $service) . ($open === null ? '' : "\n\n" . sprintf(self::OPEN_ORDER, $open));
        $rows = InlineKeyboard::make()->grid($buttons, 2)->row($toList)->build()['inline_keyboard'];

        return [$html, $rows];
    }

    /**
     * A service's words: the card's header, then its client and the customer's own name for it, plan, location, state,
     * traffic, end, devices, link and how many configs (on a server handing them over), and when its panel was last read.
     */
    private function text(User $user, Subscription $service): string
    {
        $remaining = $service->remainingBytes();
        $lines = [
            CustomerCards::header($user, self::SECTION),
            '',
            sprintf("🔖 سرویس: <code>%s</code> · اشتراک \u{200E}#%d", CustomerCards::name($service->remote_name), $service->id),
            ...(($service->label ?? '') === '' ? [] : ['✏️ نام دلخواه مشتری: ' . CustomerCards::name((string) $service->label)]),
            '📦 پلن: ' . self::plan($service),
            '📍 لوکیشن: ' . CustomerCards::name($service->server->name),
            '🚦 وضعیت: ' . $this->state($user, $service),
            ...($service->isMetered() ? self::meter($service) : [
                '📊 مصرف: ' . Messages::bytes($service->usedBytes()) . ' از ' . Messages::traffic($service->traffic_limit_bytes) . ($remaining === null ? '' : ' · مانده: ' . Messages::bytes($remaining)),
                '📅 پایان: ' . Messages::expiry($service->expires_at, $service->duration_hours, $service->isExpiredByTraffic()),
            ]),
            '👥 تعداد کاربر: ' . Messages::devices($service->ip_limit),
        ];
        $link = $service->subscription_url;
        if ($link !== null && $link !== '') {
            $lines[] = '🔗 لینک: <code>' . htmlspecialchars($link) . '</code>';
        }
        // Its server hands configs over («تحویل سرویس»): how many were read last — the configs themselves are the
        // customer's, on the service's screen.
        if ($service->server->delivery()->configs()) {
            $lines[] = '📄 کانفیگ: ' . ($service->configs === null ? 'هنوز خوانده نشده' : Persian::number(count($service->configs)) . ' عدد');
        }
        if ($service->last_synced_at !== null) {
            $lines[] = '🕘 آخرین خواندن از پنل: ' . Persian::date($service->last_synced_at, withTime: true);
        }

        return implode("\n", $lines);
    }

    /**
     * A metered service's meter as its view says it (HTML lines): what it used and what that cost so far, its price per
     * GB now — its plan's as last worked out, else the one it was last charged at — and when the wallet was last charged;
     * no end, as long as the wallet pays.
     *
     * @return list<string>
     */
    private static function meter(Subscription $service): array
    {
        $price = Meter::priceOf($service);

        return [
            '📊 ' . self::METERED . ' · مصرف تا الان: ' . Messages::bytes($service->meteredBytes()) . ' · هزینه تا الان: ' . Money::format($service->meter_spent),
            '💵 قیمت هر گیگابایت: ' . ($price === null ? '—' : Money::format($price)) . ' · آخرین برداشت: ' . ($service->meter_charged_at === null ? 'هنوز نه' : Persian::date($service->meter_charged_at, withTime: true)),
            '📅 پایان: ندارد؛ تا وقتی کیف پول مشتری موجودی دارد کار می‌کند',
        ];
    }

    /**
     * The icon of where a service stands: ⚫️ gone from its panel, ⏸ switched off — by support, with its server (frozen), or
     * for its balance (a metered one) —, 🔴 ended, 🟢 running.
     */
    private static function icon(Subscription $service): string
    {
        return match (true) {
            $service->status === SubscriptionStatus::Deleted => '⚫️',
            $service->status === SubscriptionStatus::Disabled, $service->isFrozen(), $service->meter_off_at !== null => '⏸',
            self::ended($service) => '🔴',
            default => '🟢',
        };
    }

    /**
     * Where a service stands, in words after its icon — a metered one in the words every screen says it (Meter::stateOf(),
     * its customer `$user`'s wallet as it stands): «روشن»; «خاموش به‌خاطر موجودی», back on once topped up; «خاموش به‌خاطر
     * حجم نمایندگی» (an agent's shop out of the agent's traffic, Meter::poolOut()), back on once the agent buys traffic;
     * «موقتا خاموش», just topped up and on again by itself. Support's switch first («غیرفعال»): a top-up never switches
     * that on.
     */
    private function state(User $user, Subscription $service): string
    {
        $meter = $service->isMetered() ? $this->metering->stateOf($service, $user->spendable()) : null;
        if ($meter === MeterState::Paused) {
            $meter = $meter->asSupport(Meter::poolOut((int) $service->bot_id));
        }

        return self::icon($service) . ' ' . match (true) {
            $service->status === SubscriptionStatus::Deleted => 'کلاینتش دیگر روی پنل نیست',
            $service->status === SubscriptionStatus::Disabled => $service->status->label() . ($meter === null ? '' : ' · شارژ کیف پول روشنش نمی‌کند'),
            $service->isFrozen() && $service->meter_off_at !== null => $service->status->label() . ' · ' . ServiceMeter::FROZEN_UNPAID,
            $service->isFrozen() => $service->status->label() . ' · با سرورش متوقف شده؛ زمان و حجمش کم نمی‌شود',
            $meter === MeterState::OffForBalance => $meter->label() . ' · با شارژ کیف پول خودکار روشن می‌شود',
            $meter === MeterState::PoolOut => $meter->label() . ' · با خرید حجم نمایندگی خودکار روشن می‌شود',
            $meter === MeterState::Paused => $meter->label() . ' · کیف پول تازه شارژ شده و خودکار روشن می‌شود',
            // Metered and on: «روشن», the meter's word, not the shared «فعال».
            $meter === MeterState::Running => $meter->label(),
            $service->isExpiredByTraffic() => 'حجمش تمام شده',
            self::ended($service) => SubscriptionStatus::Expired->label(),
            default => SubscriptionStatus::Active->label(),
        };
    }

    /** Ended: by its time or traffic, as its panel said or as its numbers already show before a sync says it. */
    private static function ended(Subscription $service): bool
    {
        return $service->isOver(Carbon::now()) || $service->isExpiredByTraffic();
    }

    /** The plan the service was sold or renewed on, «اکانت تست» for a free test, «—» for none (one claimed by its link). */
    private static function plan(Subscription $service): string
    {
        return $service->is_test ? 'اکانت تست' : CustomerCards::name($service->plan->name ?? '—');
    }

    /**
     * «🔄 همگام‌سازی»: the client read again from its panel; one the panel no longer has is marked gone.
     *
     * @throws DomainRuleException
     */
    private function sync(CardPress $press, Subscription $service): void
    {
        $this->cards->mayChange($press->user, $press->admin);
        $this->actions->sync($service, Actor::groupAdmin($press->admin));
        $now = self::serviceOf($press->user, $service->id);
        if ($now === null) {
            $this->showList($press, 1, self::NOT_FOUND, alert: true);

            return;
        }
        $this->showService($press, $now, $now->status === SubscriptionStatus::Deleted ? self::GONE_FROM_PANEL : self::SYNCED);
    }

    /**
     * «➕ زمان و حجم»: the presets the service can take — days for one that ends, traffic for one with a quota but on a
     * server that sells fixed packages (whose panel adds days alone) —, «✍️ مقدار دلخواه» and «⬅️ بازگشت» to its view.
     *
     * @throws DomainRuleException
     */
    private function showExtend(CardPress $press, Subscription $service): void
    {
        $this->cards->mayChange($press->user, $press->admin);
        if (!$this->offered($service, SubscriptionAction::Extend)) {
            $this->showService($press, $service, self::STALE, alert: true);

            return;
        }

        $user = $press->user;
        $traffic = $service->traffic_limit_bytes > 0 && !$this->providers->sellsPackages($service->server);
        $presets = [];
        foreach (self::PRESETS as [$label, $days, $gigabytes]) {
            if (($days === 0 || $service->hasTerm()) && ($gigabytes === 0 || $traffic)) {
                $presets[] = CustomerCards::button($label, CustomerCards::data(self::PREFIX, self::EXTEND_ASK, $user->id, $service->id, $days, $gigabytes));
            }
        }
        $rows = InlineKeyboard::make()
            ->grid($presets, 2)
            ->row(CustomerCards::button('✍️ مقدار دلخواه', CustomerCards::data(self::PREFIX, self::EXTEND_TYPED, $user->id, $service->id)))
            ->row(CustomerCards::button('⬅️ بازگشت', CustomerCards::data(self::PREFIX, self::VIEW, $user->id, $service->id)))
            ->build()['inline_keyboard'];

        $this->cards->show($press, $this->text($user, $service) . "\n\n" . self::HOW_MUCH, $rows);
    }

    /**
     * A preset asked again: «✔️ بله» — its nonce drawn now — gives it, «⬅️ انصراف» goes back to the presets.
     *
     * @throws DomainRuleException
     */
    private function askExtend(CardPress $press, Subscription $service, int $days, int $gigabytes): void
    {
        $this->cards->mayChange($press->user, $press->admin);
        if (!$this->offered($service, SubscriptionAction::Extend)) {
            $this->showService($press, $service, self::STALE, alert: true);

            return;
        }

        $question = sprintf(self::ASK_EXTEND, Messages::gift($days, Traffic::bytesOfGb($gigabytes)), CustomerCards::name($service->remote_name));
        $nonce = $this->cards->nonce($press, self::PREFIX, $question);
        $this->confirm($press, $service, $question, self::EXTEND, CustomerCards::data(self::PREFIX, self::EXTEND_SET, $press->user->id, $service->id, $days, $gigabytes, $nonce), 'success');
    }

    /**
     * «✔️ بله» on a preset: given once for its nonce, the customer told; pressed again, said so.
     *
     * @throws DomainRuleException
     */
    private function extend(CardPress $press, Subscription $service, int $days, int $gigabytes, string $nonce): void
    {
        $this->cards->mayChange($press->user, $press->admin);
        $this->cards->once($press, self::PREFIX, $nonce, fn() => $this->give($service, $press->admin, $days, $gigabytes));
        $this->refresh($press, $service->id, sprintf(self::EXTENDED, Messages::gift($days, Traffic::bytesOfGb($gigabytes)), $service->remote_name));
    }

    /**
     * «✍️ مقدار دلخواه»: the bot's question under the card; the admin's reply comes back to answered().
     *
     * @throws DomainRuleException
     */
    private function askAmount(CardPress $press, Subscription $service): void
    {
        $this->cards->mayChange($press->user, $press->admin);
        if (!$this->offered($service, SubscriptionAction::Extend)) {
            $this->showService($press, $service, self::STALE, alert: true);

            return;
        }

        $this->cards->ask($press, self::PREFIX, self::EXTEND_TYPED, [$service->id], sprintf(self::TYPE_AMOUNT, $service->remote_name), self::TYPE_PLACEHOLDER);
    }

    /**
     * `$days` and `$gigabytes` on top of what the service has, the customer told.
     *
     * @throws DomainRuleException|ModelNotFoundException
     */
    private function give(Subscription $service, User $admin, int $days, int $gigabytes): void
    {
        $this->actions->extend($service, Actor::groupAdmin($admin), ['days' => $days, 'traffic_gb' => $gigabytes, 'notify' => true]);
    }

    /**
     * «⏸ غیرفعال» asked again.
     *
     * @throws DomainRuleException
     */
    private function askSwitchOff(CardPress $press, Subscription $service): void
    {
        $this->cards->mayChange($press->user, $press->admin);
        if (!$this->offered($service, SubscriptionAction::Disable)) {
            $this->showService($press, $service, self::STALE, alert: true);

            return;
        }

        $question = sprintf(self::ASK_DISABLE, CustomerCards::name($service->remote_name));
        $this->confirm($press, $service, $question, self::VIEW, CustomerCards::data(self::PREFIX, self::DISABLE_SET, $press->user->id, $service->id), 'danger');
    }

    /** @throws DomainRuleException */
    private function disable(CardPress $press, Subscription $service): void
    {
        $this->cards->mayChange($press->user, $press->admin);
        $this->actions->disable($service, Actor::groupAdmin($press->admin), null);
        $this->refresh($press, $service->id, self::DISABLED);
    }

    /** @throws DomainRuleException */
    private function enable(CardPress $press, Subscription $service): void
    {
        $this->cards->mayChange($press->user, $press->admin);
        $this->actions->enable($service, Actor::groupAdmin($press->admin));
        $this->refresh($press, $service->id, $service->isMetered() && !$service->runs() ? self::ENABLED_OFF : self::ENABLED);
    }

    /**
     * «🗑 حذف» asked again: its client goes off its panel too, for good. With money paid for what the service still has
     * (RefundQuotes, as the panel's delete reads it), what would go back to the customer's wallet and the choice: «🗑 حذف
     * و بازگشت … به کیف پول» (the amount worked out, when it is any), «🗑 حذف بدون بازگشت وجه», «✏️ مبلغ دیگر» (typed in
     * reply) — each amount carrying this quote's fingerprint —; else (nothing paid, a service that ended) «✔️ بله», a line
     * saying why nothing goes back. `$word` answers the press (a refused amount: why).
     *
     * @throws DomainRuleException
     */
    private function askDelete(CardPress $press, Subscription $service, ?string $word = null, bool $alert = false): void
    {
        $this->cards->mayChange($press->user, $press->admin);
        if (!$this->offered($service, SubscriptionAction::Delete)) {
            $this->showService($press, $service, self::STALE, alert: true);

            return;
        }

        $question = sprintf(self::ASK_DELETE, CustomerCards::name($service->remote_name));
        $quote = $this->quotes->quote($service);
        if (!self::refundable($quote)) {
            $why = self::nothingBack($quote) . self::gifts($quote, refundable: false);
            $metered = $service->isMetered() && $service->status !== SubscriptionStatus::Deleted ? "\n" . self::METERED_DELETE : '';
            $this->confirm($press, $service, $question . ($service->isInForce() ? self::CUSTOMER_TOLD : '') . "\n" . $why . $metered, self::VIEW, CustomerCards::data(self::PREFIX, self::DELETE_SET, $press->user->id, $service->id, $quote->fingerprint), 'danger', $word, $alert);

            return;
        }

        $user = $press->user;
        $amount = self::whole($quote->amount);
        $rows = InlineKeyboard::make()
            ->row(...($amount > 0 ? [CustomerCards::button('🗑 حذف و بازگشت ' . Money::format($amount) . ' به کیف پول', CustomerCards::data(self::PREFIX, self::DELETE_REFUND, $user->id, $service->id, $amount, $quote->fingerprint), 'danger')] : []))
            ->row(CustomerCards::button('🗑 حذف بدون بازگشت وجه', CustomerCards::data(self::PREFIX, self::DELETE_SET, $user->id, $service->id, $quote->fingerprint), 'danger'))
            ->row(CustomerCards::button('✏️ مبلغ دیگر', CustomerCards::data(self::PREFIX, self::DELETE_TYPED, $user->id, $service->id)))
            ->row(CustomerCards::button('⬅️ انصراف', CustomerCards::data(self::PREFIX, self::VIEW, $user->id, $service->id)))
            ->build()['inline_keyboard'];
        $this->cards->show($press, $this->text($user, $service) . "\n\n" . self::breakdown($quote) . self::gifts($quote, refundable: true) . "\n\n" . $question . self::ASK_REFUND . ($service->isInForce() ? self::CUSTOMER_TOLD : self::TOLD_IF_REFUND), $rows, $word, $alert);
    }

    /** What becomes of the counted orders' gifts that do not go with the service, a line each (HTML), as the management says it. */
    private static function gifts(RefundQuote $quote, bool $refundable): string
    {
        return htmlspecialchars(SubscriptionRefund::gifts($quote->gifts->toArray() ?? [], $refundable));
    }

    /** Whether a refund may go with the delete by `$quote`: something paid, of a service not over. */
    private static function refundable(RefundQuote $quote): bool
    {
        return $quote->hasPaid() && !$quote->ended();
    }

    /** Why nothing goes back by `$quote`, a line: its reason, or nothing paid. */
    private static function nothingBack(RefundQuote $quote): string
    {
        return sprintf(self::NOTHING_BACK, ($quote->reason ?? RefundReason::NothingPaid)->label());
    }

    /**
     * What a delete would give back, a line each: what was paid for the current period, the traffic and time left —
     * each not counted when unlimited —, the share that goes back by the shop's rule and the fee, each counted order's
     * part of it (its share left and worth, SubscriptionRefund::ORDERS_SHOWN of them, and what the share is), the amount
     * — and why it is nothing —, and when the usage it is worked out from was last read from the panel.
     */
    private static function breakdown(RefundQuote $quote): string
    {
        $share = static fn(?float $left, string $none): string => $left === null ? $none : Persian::percent((int) round($left * 100));
        $amount = self::whole($quote->amount);
        $lines = $quote->lines();
        $orders = array_map(static fn(array $line): string => "▫️ \u{200E}#" . $line['order']->id . ' ' . htmlspecialchars(SubscriptionRefund::orderWorth($line['order']->type->value, $line['amount'], $line['left'], $line['worth'])), array_slice($lines, 0, SubscriptionRefund::ORDERS_SHOWN));
        $more = SubscriptionRefund::moreOrders(array_column($lines, 'worth'));

        return implode("\n", [
            '💰 <b>بازگشت وجه</b>',
            '💳 پرداخت دوره فعلی: ' . Money::format($quote->paid),
            '📶 حجم پرداختی باقی‌مانده: ' . $share($quote->trafficLeft, 'نامحدود؛ حساب نمی‌شود') . ' · ⏳ زمان پرداختی باقی‌مانده: ' . $share($quote->timeLeft, 'بدون پایان؛ حساب نمی‌شود'),
            '📐 ' . SubscriptionRefund::SHARE . ': ' . $share($quote->fraction, '—') . ' (' . $quote->basis->label() . ') · کارمزد: ' . ($quote->feePercent > 0 ? Persian::percent($quote->feePercent) : 'ندارد'),
            ...$orders,
            ...($more === null ? [] : ['▫️ ' . $more]),
            ...($lines === [] ? [] : ['ℹ️ ' . SubscriptionRefund::EACH_ORDER]),
            '↩️ مبلغ محاسبه‌شده: <b>' . Money::format($amount) . '</b>' . ($amount === 0 && $quote->reason !== null ? ' · ' . $quote->reason->label() : ''),
            '🕘 آخرین خواندن مصرف: ' . ($quote->syncedAt === null ? 'هنوز از پنل خوانده نشده؛ با «🔄 همگام‌سازی» دقیق می‌شود' : Persian::date($quote->syncedAt, withTime: true)),
        ]);
    }

    /**
     * «✏️ مبلغ دیگر»: the bot's question under the card — what was paid said, read now, the quote's fingerprint carried with
     * the question —; the admin's reply comes back to answered(). Nothing to give back now (nothing paid, the service
     * over): the delete asked as it now stands.
     *
     * @throws DomainRuleException
     */
    private function askRefund(CardPress $press, Subscription $service): void
    {
        $this->cards->mayChange($press->user, $press->admin);
        if (!$this->offered($service, SubscriptionAction::Delete)) {
            $this->showService($press, $service, self::STALE, alert: true);

            return;
        }
        $quote = $this->quotes->quote($service);
        if (!self::refundable($quote)) {
            $this->askDelete($press, $service, self::nothingBack($quote), alert: true);

            return;
        }

        $this->cards->ask($press, self::PREFIX, self::DELETE_TYPED, [$service->id, $quote->fingerprint], sprintf(self::TYPE_REFUND, $service->remote_name, Money::format(self::whole($quote->paid))), self::REFUND_PLACEHOLDER);
    }

    /**
     * «✏️ مبلغ دیگر» answered: whole Toman in any digits — «۵۰ هزار تومان» too —, within what was paid (read now); the card
     * then asks the delete again with that amount and the fingerprint of the quote the question was asked from (the one
     * read now for a question that carried none: a quote changed meanwhile is refused at the delete) — «✔️ بله» deletes,
     * nothing given back for 0. Anything else asked again.
     */
    private function refunded(CardReply $reply, Subscription $service): void
    {
        $amount = Input::amountOf($reply->text, Unit::Toman);
        if ($amount === null) {
            $this->cards->retry($reply, SubscriptionRefund::HOW);

            return;
        }
        $quote = $this->quotes->quote($service);
        $seen = isset($reply->args[1]) && preg_match(RefundQuotes::FINGERPRINT, $reply->args[1]) === 1 ? $reply->args[1] : $quote->fingerprint;
        $paid = self::refundable($quote) ? self::whole($quote->paid) : 0;
        if ($amount > $paid) {
            $this->cards->retry($reply, $paid > 0 ? sprintf(SubscriptionRefund::ABOVE, Money::format($paid)) : sprintf(self::NOTHING_BACK, RefundReason::NothingPaid->label()));

            return;
        }

        $user = $reply->user;
        $name = CustomerCards::name($service->remote_name);
        [$question, $yes] = $amount > 0
            ? [sprintf(self::ASK_DELETE_REFUND, $name, Money::format($amount)), CustomerCards::data(self::PREFIX, self::DELETE_REFUND, $user->id, $service->id, $amount, $seen)]
            : [sprintf(self::ASK_DELETE, $name) . ($service->isInForce() ? self::CUSTOMER_TOLD : ''), CustomerCards::data(self::PREFIX, self::DELETE_SET, $user->id, $service->id, $seen)];
        $rows = InlineKeyboard::make()->row(
            CustomerCards::button('⬅️ انصراف', CustomerCards::data(self::PREFIX, self::VIEW, $user->id, $service->id)),
            CustomerCards::button('✔️ بله', $yes, 'danger'),
        )->build()['inline_keyboard'];
        $this->cards->done($reply, self::REFUND_SET, $this->text($user, $service) . "\n\n" . $question, $rows);
    }

    /**
     * The delete made: the client off its panel and the service gone — `$refund` (whole Toman) given back to the
     * customer's wallet with it, `$stamp` the fingerprint of the quote it was asked by (SubscriptionActions::delete() works
     * it out again and refuses one of other orders) —; the card back on the list. A refusal of it (the quote changed since,
     * the service over, a forged one, one drawn before it carried any) shows the delete afresh, why in a popup.
     *
     * @throws DomainRuleException|ModelNotFoundException
     */
    private function delete(CardPress $press, Subscription $service, int $refund, ?string $stamp): void
    {
        $this->cards->mayChange($press->user, $press->admin);
        if ($stamp === null && $refund === 0) {
            $this->askDelete($press, $service, CustomerCards::BUTTON_OLD, alert: true);

            return;
        }
        try {
            $this->actions->delete($service, Actor::groupAdmin($press->admin), null, false, giveBack: $refund > 0 ? (string) $refund : null, fingerprint: $stamp);
        } catch (ValidationException $e) {
            $now = self::serviceOf($press->user, $service->id);
            if ($now === null || array_intersect_key($e->errors(), ['refund_amount' => true, 'refund_fingerprint' => true]) === []) {
                throw $e;
            }
            $this->askDelete($press, $now, CustomerCards::words($e), alert: true);

            return;
        }
        $this->refresh($press, $service->id, $refund > 0 ? sprintf(self::DELETED_REFUND, $service->remote_name, Money::format($refund)) : sprintf(self::DELETED, $service->remote_name));
    }

    /** An amount in whole Toman, rounded down, as the management's delete reads it (SubscriptionRefund::toman()). */
    private static function whole(string $amount): int
    {
        return SubscriptionRefund::toman($amount);
    }

    /**
     * A change asked again: the service's words with `$question`, «⬅️ انصراف» (to `$cancel`) and «✔️ بله» on the right;
     * the press answered with `$word`.
     */
    private function confirm(CardPress $press, Subscription $service, string $question, string $cancel, string $yes, string $style, ?string $word = null, bool $alert = false): void
    {
        $rows = InlineKeyboard::make()->row(
            CustomerCards::button('⬅️ انصراف', CustomerCards::data(self::PREFIX, $cancel, $press->user->id, $service->id)),
            CustomerCards::button('✔️ بله', $yes, $style),
        )->build()['inline_keyboard'];

        $this->cards->show($press, $this->text($press->user, $service) . "\n\n" . $question, $rows, $word, $alert);
    }

    /** Whether the service's state allows `$action` now (a card older than the service offers what it no longer does). */
    private function offered(Subscription $service, SubscriptionAction $action): bool
    {
        return $this->actions->allowed($service)[$action->value];
    }

    /**
     * Days and gigabytes as typed — «30 10», «۳۰ ۰» — two whole numbers in any digits; null for anything else.
     *
     * @return array{int, int}|null
     */
    private static function amounts(string $typed): ?array
    {
        $parts = preg_split('/\s+/u', trim($typed));
        if ($parts === false || count($parts) !== 2) {
            return null;
        }
        $days = Input::wholeOf($parts[0]);
        $gigabytes = Input::wholeOf($parts[1]);

        return $days === null || $gigabytes === null ? null : [$days, $gigabytes];
    }
}

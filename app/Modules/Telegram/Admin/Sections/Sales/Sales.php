<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Sales;

use App\Modules\Auth\Services\Reviewers;
use App\Modules\Orders\Enums\ManualPayment;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Payments\Enums\DepositStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\RenewalAheadUnseenException;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerScreen;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Messages;
use App\Support\Money;

/**
 * What the sales screens share: the section's name and its lists' (under()), each state of an order, a payment, a
 * service and a bank SMS in its enum's words, led by its chip — the one a row's button starts with —, the icons of the
 * actions they take, how a customer and whoever decided something are said, a bar of what is used, and the question
 * before a decision with more than one way to make it (with a note or without), facts quoted in it.
 */
final class Sales
{
    /** The section, as the paths say it («مدیریت › فروش › …»). */
    public const TITLE = 'فروش';

    /** The section's lists, as their titles and the paths under them say them. */
    public const PAYMENTS = 'پرداخت‌ها';
    public const ORDERS = 'سفارش‌ها';
    public const SERVICES = 'اشتراک‌ها';
    public const DEPOSITS = 'واریزهای پیامکی';

    // The icons of what the sales screens do: one each, so no two buttons of a screen look alike.

    public const APPROVE = '✅';
    public const REJECT = '❌';
    public const CANCEL = '🚫';
    public const CHECK = '🔍';
    public const TRANSACTION = '🔢';
    public const RETRY = '🔁';
    public const REMIND = '📨';
    public const REFUND = '↩️';
    public const ATTACH = '📎';
    public const FILE = '📄';
    public const NEXT = '⏭';
    public const MOVE = '🔀';
    public const HAND_OVER = '📤';
    public const EXTEND = '🎁';
    public const SYNC = '📥';
    public const CHAT = '💬';
    public const LINK = '🔗';
    public const REPLACED = '♻️';

    // The mark of each state, by its value; its name is its enum's (orderStatuses() and the others below).

    private const ORDER_MARKS = ['pending' => '⏳', 'paid' => '🟡', 'processing' => '🟡', 'fulfilled' => '✅', 'failed' => '🔴', 'cancelled' => '🚫', 'refunded' => '↩️'];
    private const PAYMENT_MARKS = ['pending' => '⏳', 'awaiting_review' => '🧾', 'paid' => '✅', 'failed' => '🔴', 'cancelled' => '🚫', 'refunded' => '↩️'];
    private const SUBSCRIPTION_MARKS = ['active' => '🟢', 'frozen' => '❄️', 'expired' => '⌛️', 'disabled' => '⏸', 'deleted' => '🗑'];
    private const DEPOSIT_MARKS = ['received' => '🟡', 'matched' => '✅', 'unmatched' => '❓', 'ambiguous' => '⚖️', 'ignored' => '🙈', 'test' => '🧪'];

    /** Under an online payment held for support. */
    public const HELD = 'نگه داشته شده برای پشتیبانی';

    /** The chip of a payment held for support (paymentMark()), over its status's. */
    public const HELD_MARK = '✋';

    /** The longest note the panel takes with a decision (Input::NOTE_MAX). */
    public const NOTE_LIMIT = 'اختیاری؛ حداکثر ۳۰۰ کاراکتر';

    /** A decision with an optional note (choose()): with one — asked, then done —, or done at once. */
    public const WITH_NOTE = '✍️ بله، با توضیح';
    public const WITHOUT_NOTE = '✔️ بله، بدون توضیح';

    /**
     * A renewal a newer one replaced before its period began (`replaced_by`), and the renewals one replaced so: the
     * labels of an order's and a payment's cards. The panel's dialogs say the first alike; the second they say
     * «جایگزین» with «سفارش #۱۲» in each link (a bigger target), the card's numbers being no links.
     */
    public const REPLACED_BY = 'جایگزین‌شده با';
    public const REPLACED_ORDERS = 'جایگزین سفارش';

    /** The order a free service came with as its gift, as the cards of its own order and payment say it. */
    public const GIFT_OF = 'هدیه همراه';

    /**
     * The path of a screen in the section: «مدیریت › فروش» and the sections `$more` under it.
     *
     * @return list<string>
     */
    public static function under(string ...$more): array
    {
        return [Words::ROOT, self::TITLE, ...array_values($more)];
    }

    /** @return array<string, string> An order's states as chips, by the API's value */
    public static function orderStatuses(): array
    {
        return Words::chips(self::ORDER_MARKS, static fn(string $status): string => OrderStatus::from($status)->label());
    }

    /** @return array<string, string> A payment's states as chips, by the API's value */
    public static function paymentStatuses(): array
    {
        return Words::chips(self::PAYMENT_MARKS, static fn(string $status): string => PaymentStatus::from($status)->label());
    }

    /** @return array<string, string> A service's states as chips, by the API's value */
    public static function subscriptionStatuses(): array
    {
        return Words::chips(self::SUBSCRIPTION_MARKS, static fn(string $status): string => SubscriptionStatus::from($status)->label());
    }

    /** @return array<string, string> What came of a bank deposit, as chips, by the API's value */
    public static function depositStatuses(): array
    {
        return Words::chips(self::DEPOSIT_MARKS, static fn(string $status): string => DepositStatus::from($status)->label());
    }

    /** What an order was for (its API `type`), in words; the value itself when it is none the shop knows. */
    public static function orderType(mixed $type): string
    {
        $type = is_scalar($type) ? (string) $type : '';

        return OrderType::tryFrom($type)?->label() ?? $type;
    }

    /**
     * A word of `$words` for `$key` (an API value), the value itself when the panel has none.
     *
     * @param array<string, string> $words
     */
    public static function word(array $words, mixed $key): string
    {
        $key = is_scalar($key) ? (string) $key : '';

        return $words[$key] ?? $key;
    }

    /**
     * The chip a state's words start with (its emoji).
     *
     * @param array<string, string> $words
     */
    public static function mark(array $words, mixed $key): string
    {
        return strtok(self::word($words, $key), ' ') ?: '•';
    }

    /**
     * A payment's chip, as its row's button starts with it: ✋ held for support, else its status's.
     *
     * @param array<string, mixed> $payment
     */
    public static function paymentMark(array $payment): string
    {
        return Json::on($payment, 'held') ? self::HELD_MARK : self::mark(self::paymentStatuses(), $payment['status'] ?? '');
    }

    /**
     * A payment as its row's button says it after its chip: the amount and the customer — what a row is looked for by
     * —, the number last.
     *
     * @param array<string, mixed> $payment
     */
    public static function paymentRow(array $payment): string
    {
        return Fmt::money(Json::text($payment, 'amount')) . ' · ' . Fmt::cut(self::customer(Json::part($payment, 'user')), 16) . ' · ' . Fmt::id((int) ($payment['id'] ?? 0));
    }

    /**
     * A customer in one line (plain text): the name, else the handle, else the Telegram id, the email or the number.
     *
     * @param array<string, mixed> $user
     */
    public static function customer(array $user): string
    {
        return Json::text($user, 'name')
            ?? (Json::text($user, 'username') !== null ? '@' . Json::text($user, 'username') : null)
            ?? Json::text($user, 'telegram_id')
            ?? Json::text($user, 'email')
            ?? '#' . (int) ($user['id'] ?? 0);
    }

    /**
     * A customer's facts as a row's card shows them: who, and their Telegram id (copyable) or their email.
     *
     * @param array<string, mixed> $user
     * @return array<string, string|null>
     */
    public static function customerFacts(array $user): array
    {
        $name = Json::text($user, 'name');
        $handle = Json::text($user, 'username');
        $who = $name !== null ? Fmt::e($name) . ($handle !== null ? ' ' . Fmt::ltr('@' . $handle) : '') : ($handle !== null ? Fmt::ltr('@' . $handle) : 'بدون نام');
        $telegram = Json::text($user, 'telegram_id');

        return [
            'مشتری' => $who,
            'شناسه تلگرام' => $telegram !== null ? Fmt::code($telegram) : null,
            'ایمیل' => $telegram === null ? (Json::text($user, 'email') !== null ? Fmt::ltr(Json::text($user, 'email')) : 'بدون ایمیل') : null,
        ];
    }

    /**
     * «👤 علی», the button to the customer's own screen, and — as a row's details offer it — «💬 گفتگو در تلگرام» to their
     * chat by their public handle (one without a handle is reached by the Telegram id shown: a link by id is refused
     * by Telegram where their privacy says so, and with it the whole screen).
     *
     * @param array<string, mixed> $user
     * @return list<Button>
     */
    public static function customerButtons(array $user): array
    {
        $handle = Json::text($user, 'username');
        $buttons = [Button::to(Icons::CUSTOMER . ' ' . self::customer($user), CustomerScreen::ID, 'show', (int) ($user['id'] ?? 0))];
        if ($handle !== null) {
            $buttons[] = Button::url(self::CHAT . ' گفتگو در تلگرام', 'https://t.me/' . rawurlencode($handle));
        }

        return $buttons;
    }

    /**
     * Who decided something (a row's `reviewer`), as the panel says it: their name where the API read it, a Persian word
     * as written, an admin kept by a number in words with the number apart («کاربر #۱۲»), else the identifier left to
     * right; a card payment a bank SMS approved says so.
     */
    public static function reviewer(string $name, ?string $person): string
    {
        if ($name === Reviewers::BANK_SMS) {
            return 'تایید با پیامک بانک';
        }
        if ($person !== null && $person !== '') {
            return 'توسط ' . Fmt::e($person);
        }
        if (preg_match('/\p{Arabic}/u', $name) === 1) {
            return 'توسط ' . Fmt::e($name);
        }
        foreach (['/^user#(\d+)$/D' => 'کاربر #', '/^agent#(\d+)$/D' => 'نماینده #', '/^tg:(\d+)$/D' => 'شناسه تلگرام '] as $pattern => $word) {
            if (preg_match($pattern, $name, $match) === 1) {
                return 'توسط ' . $word . Fmt::ltr($match[1]);
            }
        }

        return 'توسط ' . Fmt::ltr($name);
    }

    /**
     * What an order brings when it is an amount (extra traffic, time or devices, an agent's traffic — or what a month's
     * usage order charged for): its label and the amount; null for any other order.
     *
     * @param array<string, mixed> $order
     * @return array{0: string, 1: string}|null
     */
    public static function brings(array $order): ?array
    {
        $bytes = isset($order['traffic_bytes']) && is_numeric($order['traffic_bytes']) ? (int) $order['traffic_bytes'] : null;
        $days = isset($order['days']) && is_numeric($order['days']) ? (int) $order['days'] : null;
        $devices = isset($order['devices']) && is_numeric($order['devices']) ? (int) $order['devices'] : null;

        return match ($type = OrderType::tryFrom((string) Json::text($order, 'type'))) {
            OrderType::ExtraTraffic => $bytes === null ? null : [$type->label(), Fmt::bytes($bytes)],
            OrderType::ExtraTime => $days === null ? null : [$type->label(), $days > 0 ? Fmt::number($days) . ' روز' : 'نامحدود'],
            OrderType::ExtraDevices => $devices === null ? null : [$type->label(), Messages::devices($devices)],
            OrderType::Traffic => $bytes === null ? null : ['حجم', Fmt::bytes($bytes)],
            OrderType::Usage => $bytes === null ? null : ['مصرف', Fmt::bytes($bytes)],
            default => null,
        };
    }

    /**
     * The price an order was made at, or — one support made by hand — how it was paid; null for its plan's own price.
     *
     * @param array<string, mixed> $order
     */
    public static function pricing(array $order): ?string
    {
        $manual = Json::part($order, 'manual');
        if ($manual !== []) {
            return 'سفارش دستی · ' . (ManualPayment::tryFrom((string) Json::text($manual, 'payment'))?->label() ?? Fmt::NONE);
        }

        return OrderPricing::tryFrom((string) Json::text($order, 'pricing'))?->label();
    }

    /**
     * How a renewal added its package; null for any other order.
     *
     * @param array<string, mixed> $order
     */
    public static function renewal(array $order): ?string
    {
        return RenewalMethod::tryFrom((string) Json::text($order, 'renewal_method'))?->label();
    }

    /**
     * Which renewal replaced a renewal before its period began (HTML), as the panel's order dialog says it: its days and
     * traffic went, its money stayed with the shop — or, the replaced renewal refunded since (`$status`, its own), came
     * back with the refund.
     */
    public static function replacedBy(int $order, string $status): string
    {
        return 'سفارش ' . Fmt::id($order) . ($status === 'refunded' ? ' — مبلغش با بازپرداخت برگشت' : ' — مبلغش برنگشت');
    }

    /**
     * The renewals a renewal replaced (`replaced`, its order's), as the cards and a refund's confirmation name them:
     * «#۱۲، #۱۳».
     *
     * @param array<string, mixed> $order
     * @return list<int>
     */
    public static function replacedOrders(array $order): array
    {
        return array_values(array_filter((array) ($order['replaced'] ?? []), is_int(...)));
    }

    /**
     * An order's plan (plain text, names set apart): a renewal onto another plan says the plan it left first («A ← B»).
     */
    public static function planMoved(?string $was, string $plan): string
    {
        return ($was !== null ? Fmt::name($was) . ' ← ' : '') . Fmt::name($plan);
    }

    /**
     * Whether the payment, just settled (approved, retried, a deposit attached, its gateway asked), paid a renewal that
     * was not delivered — another renewal of the service came ahead of it that its checkout had not shown —: its row
     * says so (`not_renewed`); its money in the customer's wallet, its order cancelled.
     *
     * @param array<string, mixed> $payment
     */
    public static function landedInWallet(array $payment): bool
    {
        return Json::on($payment, 'not_renewed');
    }

    /**
     * Why a renewal its payment paid went to the wallet (landedInWallet()): the payment's note, the core's own words —
     * which an answer read before the delivery wrote it may not carry yet.
     *
     * @param array<string, mixed> $payment
     */
    public static function whyInWallet(array $payment): string
    {
        return Json::text($payment, 'description') ?? RenewalAheadUnseenException::REASON;
    }

    /**
     * The discounts an order took (HTML): the total, each line's share and the code; null for none.
     *
     * @param array<string, mixed> $order
     */
    public static function discounts(array $order): ?string
    {
        if (!is_numeric($order['discount_amount'] ?? null) || !Money::isPositive($order['discount_amount'])) {
            return null;
        }
        $lines = [];
        foreach (Json::rows($order, 'discounts') as $line) {
            $label = Json::text($line, 'source') === 'personal' ? 'تخفیف اختصاصی ' . Fmt::percent(is_numeric($line['percent'] ?? null) ? $line['percent'] : 0) : (string) ($line['label'] ?? '');
            $lines[] = Fmt::e($label) . ': ' . Fmt::money(Json::text($line, 'amount'));
        }
        $code = Json::text(Json::part($order, 'discount_code'), 'code');

        return '<b>' . Fmt::money((string) $order['discount_amount']) . '</b>' . ($lines === [] ? '' : ' (' . implode('، ', $lines) . ')') . ($code !== null ? ' · ' . Fmt::code($code) : '');
    }

    /**
     * The question before a decision that may go more than one way (with a note for the customer, or without —
     * WITH_NOTE, WITHOUT_NOTE —; a move with its previous server or without): `$question`, what it does (HTML), where it
     * is asked from, then each way — two a row while their labels are short —, «✖️ انصراف» (a way labelled so) last on
     * its own. A way not given its own colour is red for a decision that destroys (`$danger`), else green. A typed note
     * is never the decision by itself: a tap here chose to write one.
     */
    public static function choose(Admin $admin, string $question, string $detail, bool $danger, ?Button ...$ways): View
    {
        $view = View::make('❓ ' . $question, ...$admin->trail())->transient();
        if ($detail !== '') {
            $view->line($detail);
        }
        $doing = [];
        $cancel = null;
        foreach ($ways as $way) {
            if ($way === null) {
                continue;
            }
            if ($way->label === Words::CANCEL) {
                $cancel = $way;

                continue;
            }
            $doing[] = $way->style === null ? ($danger ? $way->danger() : $way->success()) : $way;
        }

        return $view->tiles(...$doing)->row($cancel);
    }

    /**
     * Facts as a quote in a question's words (what it is asked of): «label: value» a line — the value HTML, left as it
     * is (a summary card's would be bold) —, a null one left out.
     *
     * @param array<string, string|null> $facts
     */
    public static function quote(array $facts): string
    {
        $lines = [];
        foreach ($facts as $label => $value) {
            if ($value !== null) {
                $lines[] = Fmt::e((string) $label) . ': ' . $value;
            }
        }

        return '<blockquote>' . implode("\n", $lines) . '</blockquote>';
    }

    /**
     * The servers a services screen picks from — to narrow the list by, or to move a service to —, read as the seat's
     * panel reads them: the owner's seat every server with its running services, an agent's the shop's as the plan form
     * offers them. Each with why nothing can be moved onto it now (null when it can), and whether its panel sells fixed
     * packages (`packages`: nothing is moved onto it, nor traffic added to its services) or holds no traffic limit
     * (`no_quota`: only a service of unlimited traffic is moved onto it).
     *
     * @return list<array{id: int, name: string, reason: string|null, active: int|null, packages: bool, no_quota: bool}>
     * @throws ApiRefusal
     */
    public static function servers(Admin $admin): array
    {
        $owner = $admin->seat->isOwner();
        $servers = Json::rows($admin->api->get($owner ? '/servers' : '/plans/options'), 'servers');

        return array_map(static fn(array $server): array => [
            'id' => (int) ($server['id'] ?? 0),
            // As every line and button shows it (Fmt::name()): its id is what a button carries.
            'name' => Fmt::name((string) ($server['name'] ?? '')),
            'reason' => Json::text($server, 'move_refusal'),
            'active' => $owner && is_numeric(Json::part($server, 'counts')['active_subscriptions'] ?? null) ? (int) Json::part($server, 'counts')['active_subscriptions'] : null,
            // The owner's rows say it among their capabilities, the plan form's in a word of their own.
            'packages' => Json::on($owner ? Json::part($server, 'capabilities') : $server, $owner ? 'packages' : 'sells_packages'),
            'no_quota' => Json::on($owner ? Json::part($server, 'capabilities') : $server, 'no_quota'),
        ], $servers);
    }

    /**
     * A server's name by its id, as servers() offers it; its number when it is not among them.
     *
     * @throws ApiRefusal
     */
    public static function serverName(Admin $admin, int $id): string
    {
        foreach (self::servers($admin) as $server) {
            if ($server['id'] === $id) {
                return $server['name'];
            }
        }

        return Fmt::id($id);
    }

    /**
     * The servers a service (or several) may be moved to, as a picker's buttons — each to `$screen`'s `$action` with
     * `$args` and the server's id, its running services beside it —, and the lines of those that cannot take one now,
     * with the server's reason (a package server's: nothing is moved onto one); one that takes only services of unlimited
     * traffic (`no_quota`) says so on its button; the servers in `$skip` (where they are
     * already) left out.
     *
     * @param list<int> $skip
     * @param list<int|string> $args
     * @return array{0: list<Button>, 1: list<string>}
     * @throws ApiRefusal
     */
    public static function targets(Admin $admin, array $skip, string $screen, string $action, array $args): array
    {
        $choices = [];
        $closed = [];
        foreach (self::servers($admin) as $server) {
            if (in_array($server['id'], $skip, true)) {
                continue;
            }
            $reason = $server['reason'] ?? ($server['packages'] ? SubscriptionActions::PACKAGE_MOVE_TO : null);
            if ($reason !== null) {
                $closed[] = '⛔️ ' . Fmt::e($server['name']) . ': ' . Fmt::e($reason);

                continue;
            }
            $choices[] = Button::to(Icons::SERVERS . ' ' . $server['name'] . ($server['active'] !== null ? ' · ' . Fmt::number($server['active']) . ' فعال' : '') . ($server['no_quota'] ? ' · فقط حجم نامحدود' : ''), $screen, $action, ...[...$args, $server['id']]);
        }

        return [$choices, $closed];
    }

    /**
     * What is said, after its number, of an order not delivered though its payment is settled — its delivery failed, with
     * why, or is not over yet, another process having taken it —, as the panel says it; null once delivered (or closed).
     * `$again`: a delivery tried again.
     *
     * @param array<string, mixed> $order
     */
    public static function undelivered(array $order, bool $again = false): ?string
    {
        return match ($order['status'] ?? '') {
            'failed' => ($again ? 'باز هم تحویل نشد' : 'تایید شد ولی تحویل انجام نشد') . '. ' . (Json::text($order, 'notes') ?? ''),
            'paid', 'processing' => ($again ? 'هنوز تحویل نشده است' : 'تایید شد ولی تحویلش هنوز تمام نشده است') . '. کمی بعد دوباره نگاه کنید.',
            default => null,
        };
    }

    /** How long until a moment the panel wrote: «۳ روز مانده», «۵ ساعت مانده» within a day, «تمام شده» once past. */
    public static function left(string $iso): string
    {
        $moment = Fmt::moment($iso);
        $seconds = $moment === null ? 0 : $moment->getTimestamp() - now()->getTimestamp();

        return match (true) {
            $seconds <= 0 => 'تمام شده',
            $seconds < 86_400 => Fmt::number((int) ceil($seconds / 3_600)) . ' ساعت مانده',
            default => Fmt::number((int) ceil($seconds / 86_400)) . ' روز مانده',
        };
    }

    /** When the shop removes a service by itself, as the panel wrote it (`removes_at`): the moment and how long until it. */
    public static function removal(string $iso): string
    {
        return Fmt::date($iso, true) . ' (' . (Fmt::moment($iso)?->isFuture() === true ? self::left($iso) : 'در نوبت حذف') . ')';
    }

    /**
     * Whether the service still has its term to live: it runs, or is frozen with its server.
     *
     * @param array<array-key, mixed> $service
     */
    public static function inForce(array $service): bool
    {
        return in_array($service['status'] ?? null, SubscriptionStatus::IN_FORCE, true);
    }

    /**
     * A service's state, and since when where it was switched off or frozen — one its panel has not switched off yet
     * says so, its use counting until then — (HTML).
     *
     * @param array<string, mixed> $service
     */
    public static function standing(array $service): string
    {
        $status = (string) ($service['status'] ?? '');
        $frozen = Json::part($service, 'frozen');
        $since = match ($status) {
            'disabled' => Json::text($service, 'disabled_at'),
            'frozen' => Json::text($frozen, 'at'),
            default => null,
        };

        return Fmt::e(self::word(self::subscriptionStatuses(), $status))
            . ($since === null ? '' : ' · از ' . Fmt::date($since, true))
            . ($status === 'frozen' && !Json::on($frozen, 'off') ? ' <i>(هنوز روی پنل خاموش نشده؛ مصرفش تا خاموش شدن حساب می‌شود)</i>' : '');
    }

    /**
     * A moment the panel wrote, with the hour; null for none (a fact left out).
     *
     * @param array<string, mixed> $row
     */
    public static function when(array $row, string $key): ?string
    {
        $moment = Json::text($row, $key);

        return $moment === null ? null : Fmt::date($moment, true);
    }
}

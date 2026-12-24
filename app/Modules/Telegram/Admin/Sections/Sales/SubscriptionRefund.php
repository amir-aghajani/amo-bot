<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Sections\Sales;

use App\Modules\Metering\MeteredGates;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Services\GiftRefunds;
use App\Modules\Subscriptions\Enums\RefundBasis;
use App\Modules\Subscriptions\Enums\RefundReason;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Sections\Customers\CustomerRowsScreen;
use App\Modules\Telegram\Admin\Sections\Marketing\PurchaseGifts\Gifts;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\Button;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Json;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Prompt;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Support\Fingerprint;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Unit;

/**
 * A service's delete in the bot's management (SubscriptionScreen's «🗑 حذف سرویس»), with what it gives back. With money
 * paid for what the service still has it first shows what would go back to the customer's wallet (GET
 * /subscriptions/{id}/refund-quote, the server's amount, why it is nothing, when the usage was last read) and asks how
 * much: that amount, none, or another typed within what was paid; and what becomes of the gifts its orders came with that
 * do not go with the service (the quote's `gifts`) — then the delete's own question, the amount carried to
 * the end with the fingerprint of the quote it was chosen from (`refund_fingerprint`: one chosen of a quote that counts
 * other orders since is refused and the refund shown afresh). A claimed one may leave the shop alone, its client kept; a
 * panel that does not answer asks whether to delete without it — leaving the shop alone gives nothing back unless asked
 * apart, as the client keeps working. A service the wallet pays as it is used («پرداخت به ازای مصرف», ServiceMeter) has
 * no period to give a share of back and never leaves its client: its delete is asked at once, saying what it used last is
 * read from its panel and charged first; a panel that does not answer keeps it (MeteredGates::PANEL_DOWN), metered still.
 *
 * Actions (each with the service's id): `de` (the refund asked, when there is one to give) → `der` (amount,
 * fingerprint) | `dea` (asks an amount) → the delete asked → `deg` | `den` | `dek` (the client kept) → `dex` (without
 * its panel) — each of these four with the amount to give back (none: 0) and the fingerprint of the quote it was asked by,
 * none given back too: what its question said of the service's orders still holds, or it is asked again.
 */
final class SubscriptionRefund
{
    /** The actions it takes of SubscriptionScreen's, and the answers. */
    public const ACTIONS = ['de', 'der', 'dea', 'deg', 'den', 'dek', 'dex'];
    public const ANSWERS = ['den', 'dea'];

    /**
     * An amount to give back typed that is no whole Toman, and one past what was paid (`%s`, the most) — refused in these
     * words here and on the report group's customer card (Reports\Customers\CustomerServices).
     */
    public const HOW = 'مبلغ را به تومان و عدد صحیح بنویسید، مثل ۵۰۰۰۰ یا «۵۰ هزار تومان»؛ ۰ یعنی بدون بازگشت وجه.';
    public const ABOVE = 'مبلغی بین ۰ تا %s بنویسید؛ بیشتر از پرداخت دوره فعلی برنمی‌گردد.';

    /**
     * The share of what was paid that goes back, as a breakdown labels it, and what it is under the orders listed: each
     * counted order its own part left — one wording here and on the report group's card.
     */
    public const SHARE = 'سهم برگشتی';
    public const EACH_ORDER = 'هر سفارش به اندازه باقی‌مانده آنچه خودش آورده حساب می‌شود؛ جمع مبلغ‌های بعد از «=» مبلغ برگشتی پیش از کسر کارمزد است.';

    /** The most counted orders a breakdown lists one by one; the rest are said in a number. */
    public const ORDERS_SHOWN = 6;

    /** In a fingerprint's place on a delete asked without a quote: a metered service's, or one that could not be read. */
    private const UNQUOTED = '-';

    /** Why nothing goes back with the delete when the amount could not be read. */
    private const UNREAD = 'مبلغ قابل بازگشت خوانده نشد؛ سرویس بدون بازگشت وجه حذف می‌شود.';

    /**
     * A counted order of a breakdown, plain text after its number: what it was for, its share left by the shop's rule of
     * what it counts, and what that is worth before the fee — «خرید: ۱۰٪ از ۱۲۰٬۰۰۰ تومان = ۱۲٬۰۰۰ تومان» (the quote's
     * `orders[]`: `type`, `amount`, `left`, `worth`).
     */
    public static function orderWorth(string $type, mixed $amount, mixed $left, mixed $worth): string
    {
        return Sales::orderType($type) . ': ' . self::worthOf($amount, $left, $worth);
    }

    /** orderWorth() but what the order was for: «۱۰٪ از ۱۲۰٬۰۰۰ تومان = ۱۲٬۰۰۰ تومان». */
    private static function worthOf(mixed $amount, mixed $left, mixed $worth): string
    {
        $money = static fn(mixed $value): string => Money::format(is_numeric($value) ? (string) $value : '0');

        // To one decimal, as the panel shows a share («۱۶٫۷٪»).
        return Fmt::percent(is_numeric($left) ? (float) $left * 100 : 0) . ' از ' . $money($amount) . ' = ' . $money($worth);
    }

    /**
     * The counted orders past ORDERS_SHOWN in one line, with what they are worth together, so the worths on screen still
     * add up to the share — «و ۲ سفارش دیگر = ۳۰٬۰۰۰ تومان» (`$worths`: theirs, in Toman) —; null for none.
     *
     * @param list<mixed> $worths
     */
    public static function moreOrders(array $worths): ?string
    {
        $hidden = array_slice($worths, self::ORDERS_SHOWN);
        if ($hidden === []) {
            return null;
        }
        $sum = array_reduce($hidden, static fn(string $sum, mixed $worth): string => Money::add($sum, is_numeric($worth) ? (string) $worth : '0'), '0');

        return 'و ' . Persian::number(count($hidden)) . ' سفارش دیگر = ' . Money::format($sum);
    }

    /**
     * An amount of money as the API or a quote holds it (a decimal string) in whole Toman, rounded down — what was paid
     * may have a fraction of a Toman —, by bcmath; 0 for none, below 0 or no amount.
     */
    public static function toman(mixed $amount): int
    {
        $text = match (true) {
            is_int($amount), is_float($amount) => Money::normalize($amount),
            is_string($amount) => trim($amount),
            default => '',
        };
        if (preg_match('/^-?\d+(\.\d+)?$/D', $text) !== 1) {
            return 0;
        }

        return max(0, (int) bcadd(Money::normalize($text), '0', 0));
    }

    /**
     * A delete's action on the service `$id` (`$args` as the button carries them, the id first).
     *
     * @param list<string> $args
     */
    public static function act(Admin $admin, string $action, int $id, array $args): View
    {
        if ($action === 'dea') {
            return self::askRefund($admin, $id);
        }
        [$refund, $stamp] = self::refundOf($args);
        if ($action !== 'de' && $stamp === null) {
            // A window from before each of these said what it was asked by.
            $admin->alert(Words::CHANGED_SINCE);
        }
        if ($action === 'de' || $stamp === null) {
            return self::refunding($admin, SubscriptionScreen::service($admin, $id));
        }

        return match ($action) {
            'der' => self::deleting($admin, SubscriptionScreen::service($admin, $id), $refund, $stamp),
            'den' => self::askNote($admin, $id, $refund, $stamp),
            'dek' => self::deleted($admin, $id, null, true, $refund, $stamp),
            // The note typed before the panel did not answer, kept for the delete from the shop alone.
            'dex' => self::deleted($admin, $id, Json::text($admin->state(SubscriptionScreen::ID), 'note'), true, $refund, $stamp, panelDown: true),
            default => self::deleted($admin, $id, null, false, $refund, $stamp),
        };
    }

    /**
     * A delete's answer on the service `$id`: the note for the customer, or the amount typed.
     *
     * @param list<string> $args
     */
    public static function input(Admin $admin, string $action, int $id, array $args, Answer $answer): View
    {
        if ($action !== 'den') {
            return self::refundTyped($admin, $id, $answer, self::stampOf($args, 1));
        }
        [$refund, $stamp] = self::refundOf($args);
        if ($stamp === null) {
            // A question from before it said what it was asked by.
            $admin->alert(Words::CHANGED_SINCE);

            return self::refunding($admin, SubscriptionScreen::service($admin, $id));
        }

        return self::deleted($admin, $id, $answer->text(), false, $refund, $stamp);
    }

    /** «✍️ با توضیح» on the delete: the note the customer reads with it, the amount carried. */
    private static function askNote(Admin $admin, int $id, int $refund, string $stamp): View
    {
        return $admin->ask((new Prompt('توضیح برای مشتری', SubscriptionScreen::ID, 'den', [$id, ...self::carried($refund, $stamp)], $refund > 0 ? 'مشتری این متن را با خبر حذف سرویس و بازگشت وجه می‌بیند.' : 'فقط برای سرویسی که هنوز فعال است فرستاده می‌شود.'))
            ->example('درخواست خود مشتری')
            ->limits(Sales::NOTE_LIMIT));
    }

    /**
     * The amount to give back a delete's button carries (whole Toman, after the service's id), and the fingerprint of the
     * quote the amount was picked from (sent back as `refund_fingerprint`: a quote changed since is refused); null for
     * none carried.
     *
     * @param list<string> $args
     * @return array{0: int, 1: string|null}
     */
    private static function refundOf(array $args): array
    {
        return [isset($args[1]) && ctype_digit($args[1]) ? (int) $args[1] : 0, self::stampOf($args, 2)];
    }

    /**
     * The quote's fingerprint as a button or a question carries it at `$index` (the API's `fingerprint`), or UNQUOTED;
     * null for none.
     *
     * @param list<string> $args
     */
    private static function stampOf(array $args, int $index): ?string
    {
        $stamp = $args[$index] ?? '';

        return $stamp === self::UNQUOTED || preg_match(Fingerprint::PATTERN, $stamp) === 1 ? $stamp : null;
    }

    /**
     * What a delete's button carries after the service's id: the amount — none too —, and the fingerprint of the quote its
     * question was asked by.
     *
     * @return list<int|string>
     */
    private static function carried(int $refund, ?string $stamp): array
    {
        return [$refund, $stamp ?? self::UNQUOTED];
    }

    /**
     * «🗑 حذف سرویس» with money paid for what the service still has: what would go back to the customer's wallet, the
     * server's breakdown (what was paid, the traffic and time left, the shop's rule, the fee, the amount), and how much to
     * give back — that amount, none, or another typed, each carrying this quote's fingerprint —, then the delete's own
     * question. Anything else (nothing paid, a service that ended: the server refuses any amount for it) goes straight to
     * that question, a line saying why nothing goes back (the quote's reason).
     *
     * @param array<string, mixed> $service
     * @throws ApiRefusal
     */
    private static function refunding(Admin $admin, array $service): View
    {
        $id = (int) ($service['id'] ?? 0);
        if (ServiceMeter::of($service) !== null) {
            return self::deleting($admin, $service, 0, why: MeteredGates::PRORATED_REFUND);
        }
        $quote = self::quote($admin, $id);
        if ($quote === null) {
            return self::deleting($admin, $service, 0, why: self::UNREAD);
        }
        $why = self::nothingBack($quote);
        if ($why !== null) {
            return self::deleting($admin, $service, 0, self::stamp($quote), $why . self::gifts(Json::part($quote, 'gifts'), refundable: false));
        }
        $amount = self::whole($quote, 'amount');

        return Sales::choose(
            $admin,
            'سرویس ' . SubscriptionScreen::name($service) . ' حذف شود؟',
            self::breakdown($quote) . Fmt::e(self::gifts(Json::part($quote, 'gifts'), refundable: true)) . "\n" . Fmt::e('چه مقدار به کیف پول مشتری برگردد؟ مبلغ همان لحظه حذف به کیف پولش می‌رود و در خبر حذف به او گفته می‌شود. بعد از انتخاب، حذف یک بار دیگر پرسیده می‌شود.'),
            true,
            $amount > 0 ? Button::to('🗑 حذف و بازگشت ' . Fmt::money($amount) . ' به کیف پول', SubscriptionScreen::ID, 'der', $id, ...self::carried($amount, self::stamp($quote))) : null,
            Button::to('🗑 حذف بدون بازگشت وجه', SubscriptionScreen::ID, 'der', $id, ...self::carried(0, self::stamp($quote))),
            Button::to('✏️ مبلغ دیگر', SubscriptionScreen::ID, 'dea', $id)->primary(),
            Button::to(Words::CANCEL, SubscriptionScreen::ID, 'show', $id),
        );
    }

    /**
     * The quote's fingerprint, as it is carried and sent back (`refund_fingerprint`); null for none readable.
     *
     * @param array<string, mixed> $quote
     */
    private static function stamp(array $quote): ?string
    {
        return self::stampOf([is_string($quote['fingerprint'] ?? null) ? $quote['fingerprint'] : ''], 0);
    }

    /**
     * Why nothing may go back with the delete by the quote (plain text): nothing paid, or the service over — its reason
     * in the server's words —; null when an amount may.
     *
     * @param array<string, mixed> $quote
     */
    private static function nothingBack(array $quote): ?string
    {
        $reason = RefundReason::tryFrom(is_string($quote['reason'] ?? null) ? $quote['reason'] : '');
        if (self::whole($quote, 'paid') > 0 && $reason !== RefundReason::Ended) {
            return null;
        }

        return ($reason ?? RefundReason::NothingPaid)->label() . '؛ چیزی به کیف پول مشتری برنمی‌گردد.';
    }

    /**
     * What deleting the service would give back now (GET /subscriptions/{id}/refund-quote); null when it could not be
     * read — the delete then gives nothing back, as the panel's does. A service gone meanwhile is refused as it is.
     *
     * @return array<string, mixed>|null
     * @throws ApiRefusal 404
     */
    private static function quote(Admin $admin, int $id): ?array
    {
        try {
            return Json::part($admin->api->get("/subscriptions/{$id}/refund-quote"), 'quote');
        } catch (ApiRefusal $refusal) {
            if ($refusal->status === 404) {
                throw $refusal;
            }

            return null;
        }
    }

    /**
     * An amount of the quote's in whole Toman, rounded down (toman()).
     *
     * @param array<string, mixed> $quote
     */
    private static function whole(array $quote, string $key): int
    {
        return self::toman($quote[$key] ?? null);
    }

    /**
     * The quote's breakdown, quoted (HTML): what was paid for the current period, the traffic and the time left — each
     * not counted when unlimited —, the share that goes back by the shop's rule and each counted order's part of it (its
     * share left and worth, ORDERS_SHOWN of them), the fee, the amount — and why it is nothing (`reason`) —, and when the
     * usage it is worked out from was last read from the panel (`synced_at`); under it, what the share is.
     *
     * @param array<string, mixed> $quote
     */
    private static function breakdown(array $quote): string
    {
        $orders = Json::rows($quote, 'orders');
        $lines = [];
        foreach (array_slice($orders, 0, self::ORDERS_SHOWN) as $order) {
            $lines['▫️ ' . Fmt::id(is_int($order['id'] ?? null) ? $order['id'] : null) . ' ' . Sales::orderType($order['type'] ?? '')] = Fmt::e(self::worthOf($order['amount'] ?? null, $order['left'] ?? null, $order['worth'] ?? null));
        }
        $more = self::moreOrders(array_column($orders, 'worth'));
        if ($more !== null) {
            $lines['▫️ …'] = $more;
        }
        $share = static fn(mixed $left, string $none): string => is_numeric($left) ? Fmt::percent(round((float) $left * 100)) : $none;
        $basis = RefundBasis::tryFrom((string) ($quote['basis'] ?? ''));
        $fee = (int) ($quote['fee_percent'] ?? 0);
        $amount = self::whole($quote, 'amount');
        $reason = RefundReason::tryFrom(is_string($quote['reason'] ?? null) ? $quote['reason'] : '');
        $synced = Json::text($quote, 'synced_at');

        return Sales::quote([
            'پرداخت دوره فعلی' => Fmt::money((string) ($quote['paid'] ?? '0')),
            'حجم پرداختی باقی‌مانده' => $share($quote['traffic_left'] ?? null, 'نامحدود؛ حساب نمی‌شود'),
            'زمان پرداختی باقی‌مانده' => $share($quote['time_left'] ?? null, 'بدون پایان؛ حساب نمی‌شود'),
            self::SHARE => $share($quote['fraction'] ?? 0, Fmt::NONE) . ' · ' . Fmt::e($basis?->label() ?? ''),
            ...$lines,
            'کارمزد' => $fee > 0 ? Fmt::percent($fee) : 'ندارد',
            'مبلغ محاسبه‌شده' => '<b>' . Fmt::money($amount) . '</b>' . ($amount === 0 && $reason !== null ? ' · ' . Fmt::e($reason->label()) : ''),
            'آخرین خواندن مصرف' => $synced === null ? 'هنوز از پنل خوانده نشده؛ با «' . Sales::SYNC . ' به‌روزرسانی از پنل» دقیق می‌شود' : Fmt::date($synced, true),
        ]) . ($orders === [] ? '' : "\nℹ️ " . Fmt::e(self::EACH_ORDER));
    }

    /**
     * What becomes of the counted orders' gifts («هدیه همراه خرید», the quote's `gifts`) that do not go with the service,
     * plain text, each on a line of its own after what is said before it, in the panel's words — here and on the report
     * group's card: a free service and a code stay with the customer; and where money may
     * go back (`$refundable`) wallet credit still to be given is given all the same, the amount that much less, and
     * anything else not given yet never is once some does — without it, those are given as they were to be. '' for none.
     *
     * @param array<string, mixed> $gifts GiftsBack::toArray()
     */
    public static function gifts(array $gifts, bool $refundable): string
    {
        $fates = [];
        foreach (Json::rows($gifts, 'items') as $gift) {
            $given = Json::on($gift, 'given');
            if ($given ? Json::text($gift, 'why') === null : !$refundable) {
                continue;
            }
            $fate = match (true) {
                $given => '%s که هدیه سفارش است ' . GiftRefunds::STANDS . '.',
                ($gift['kind'] ?? null) === GiftKind::Wallet->value => '%s که هدیه سفارش است ' . GiftRefunds::WALLET_COMING . '.',
                default => 'اگر وجهی برگردد، %s که هدیه سفارش است و هنوز داده نشده، دیگر داده نمی‌شود.',
            };
            $fates[$fate][] = (string) ($gift['words'] ?? '');
        }

        return implode('', array_map(static fn(string $fate, array $words): string => "\n" . Icons::PURCHASE_GIFTS . ' ' . sprintf($fate, Gifts::listed($words)), array_keys($fates), $fates));
    }

    /**
     * «✏️ مبلغ دیگر»: the amount to give back asked, within what was paid (read afresh) — the quote's fingerprint carried
     * with the question, sent back with the amount as the quote the admin saw. Nothing to give back any more, or what
     * was paid not read: the delete as it now stands, saying why.
     */
    private static function askRefund(Admin $admin, int $id): View
    {
        $quote = self::quote($admin, $id);
        if ($quote === null || self::nothingBack($quote) !== null) {
            // A window kept from before it ended, or the quote unreadable now: never «از ۰ تا ۰ تومان».
            return self::refunding($admin, SubscriptionScreen::service($admin, $id));
        }
        $paid = self::whole($quote, 'paid');
        $seen = self::stamp($quote);

        return $admin->ask((new Prompt('مبلغ بازگشت به کیف پول', SubscriptionScreen::ID, 'dea', [$id, ...($seen === null ? [] : [$seen])], Fmt::e('به تومان؛ مبلغ محاسبه‌شده ' . Fmt::money(self::whole($quote, 'amount')) . ' است. ۰ یعنی بدون بازگشت وجه. بعد از آن، حذف یک بار دیگر پرسیده می‌شود.'), Button::to(Words::CANCEL, SubscriptionScreen::ID, 'de', $id)))
            ->example('۵۰۰۰۰')
            ->limits('از ۰ تا ' . Fmt::money($paid)));
    }

    /**
     * The amount typed for «✏️ مبلغ دیگر» — whole Toman in either script, «۵۰ هزار تومان» too —, within what was paid (read
     * now): the delete's own question with it, the fingerprint of the quote the question was asked from carried (the one
     * read now for a question that carried none) — a quote changed meanwhile is refused at the delete; anything else
     * refused, the question kept.
     *
     * @throws ApiRefusal 422 on `refund_amount`
     */
    private static function refundTyped(Admin $admin, int $id, Answer $answer, ?string $stamp): View
    {
        $amount = $answer->integer() ?? $answer->amount(Unit::Toman) ?? throw ApiRefusal::typed('refund_amount', self::HOW);
        $quote = self::quote($admin, $id);
        if ($quote === null && $amount > 0) {
            throw ApiRefusal::typed('refund_amount', 'مبلغ قابل بازگشت الان خوانده نشد؛ کمی بعد دوباره بفرستید، یا ۰ بنویسید تا بدون بازگشت وجه حذف شود.');
        }
        $stamp ??= self::stamp($quote ?? []);
        $most = self::whole($quote ?? [], 'paid');
        if ($amount > $most) {
            throw ApiRefusal::typed('refund_amount', $most > 0 ? sprintf(self::ABOVE, Fmt::money($most)) : 'برای دوره فعلی این سرویس پولی پرداخت نشده است؛ ۰ بنویسید یا انصراف را بزنید.');
        }

        return self::deleting($admin, SubscriptionScreen::service($admin, $id), $amount, $stamp);
    }

    /**
     * The delete asked in the panel's words — a service gone from its panel leaves the shop alone, nobody told unless
     * money goes back; a claimed one, in the main shop, may leave the shop alone with its client kept on its panel —,
     * with `$refund` (whole Toman; `$stamp` its quote's fingerprint) going back to the customer's wallet said, or
     * `$why` nothing goes back. Leaving the shop alone gives nothing back unless asked apart: the client keeps working on
     * its panel.
     *
     * @param array<string, mixed> $service
     */
    private static function deleting(Admin $admin, array $service, int $refund, ?string $stamp = null, ?string $why = null): View
    {
        $id = (int) ($service['id'] ?? 0);
        $gone = ($service['status'] ?? '') === 'deleted';
        $metered = ServiceMeter::of($service) !== null;
        $keeps = !$metered && Json::text($service, 'claimed_at') !== null && $admin->seat->isOwner() && $admin->seat->shop()->isMain();
        $detail = $gone
            ? 'کلاینت این سرویس دیگر روی پنل نیست؛ سرویس از فروشگاه کامل حذف می‌شود و این کار برگشت ندارد.' . ($refund > 0 ? '' : ' به مشتری چیزی گفته نمی‌شود.')
            : 'کلاینت از پنل و سرویس از فروشگاه کامل حذف می‌شود و لینکش دیگر کار نمی‌کند؛ این کار برگشت ندارد. اگر سرویس فعال باشد، مشتری در تلگرام یا با ایمیل خبردار می‌شود.';
        if ($metered && !$gone) {
            $detail .= "\n\n📊 پیش از حذف، مصرف آخر سرویس از پنل خوانده و هزینه‌اش از کیف پول مشتری برداشته می‌شود؛ اگر پنل جواب ندهد سرویس حذف نمی‌شود و هزینه مصرفش مثل قبل برداشته می‌شود.";
        }
        if ($refund > 0) {
            $detail .= "\n\n↩️ " . Fmt::plain(Fmt::money($refund)) . ' به کیف پول مشتری برمی‌گردد و در خبر حذف به او گفته می‌شود.';
        } elseif ($why !== null) {
            $detail .= "\n\n↩️ " . $why;
        }
        if ($keeps) {
            $detail .= "\n\n" . 'اگر این سرویس به دست مشتری اشتباهی رسیده، فقط از فروشگاه حذفش کنید: کلاینت روی پنل می‌ماند و صاحبش می‌تواند با فرستادن لینک دوباره اضافه‌اش کند.';
            if ($refund > 0) {
                $detail .= "\n" . '⚠️ «فقط از فروشگاه» وجهی برنمی‌گرداند، چون کلاینت روی پنل می‌ماند و کار می‌کند. اگر با این حال باید ' . Fmt::plain(Fmt::money($refund)) . ' برگردد، «فقط از فروشگاه و بازگشت وجه» را بزنید.';
            }
        }
        // The customer hears of it — a note worth writing — while it runs, or when money goes back.
        $told = !$gone || $refund > 0;
        $carried = self::carried($refund, $stamp);

        return Sales::choose(
            $admin,
            'سرویس ' . SubscriptionScreen::name($service) . ' حذف شود؟',
            Fmt::e($detail),
            true,
            $told ? Button::to(Sales::WITH_NOTE, SubscriptionScreen::ID, 'den', $id, ...$carried) : null,
            Button::to($told ? Sales::WITHOUT_NOTE : Words::yes('حذف شود'), SubscriptionScreen::ID, 'deg', $id, ...$carried),
            $keeps ? Button::to('🗑 فقط از فروشگاه حذف شود (کلاینت روی پنل می‌ماند)', SubscriptionScreen::ID, 'dek', $id, ...self::carried(0, $stamp)) : null,
            $keeps && $refund > 0 ? Button::to('🗑 فقط از فروشگاه و بازگشت وجه', SubscriptionScreen::ID, 'dek', $id, ...$carried) : null,
            Button::to(Words::CANCEL, SubscriptionScreen::ID, 'show', $id),
        );
    }

    /**
     * Delete the service — without its panel when `$leave`, `$refund` (whole Toman) given back to the customer's wallet
     * with it, `$stamp` the fingerprint of the quote it was picked from (`refund_fingerprint`) —, then its list; a panel that
     * does not answer asks whether to delete it from the shop alone (the note kept for that) — with nothing given back,
     * as the client keeps working there, unless the amount is asked apart; a quote changed meanwhile (the server's
     * refusal: a renewal paid since, say, of a service asked about as ended) asks the delete afresh, as does a button that
     * carries none.
     */
    private static function deleted(Admin $admin, int $id, ?string $note, bool $leave, int $refund, string $stamp, bool $panelDown = false): View
    {
        $service = SubscriptionScreen::service($admin, $id);
        $server = Fmt::name((string) (Json::part($service, 'server')['name'] ?? ''));
        $agentShop = !$admin->seat->shop()->isMain();
        try {
            $admin->api->post("/subscriptions/{$id}/delete", ['note' => $note ?? '', 'leave_panel' => $leave, ...($refund > 0 ? ['refund_amount' => $refund] : []), ...($stamp === self::UNQUOTED ? [] : ['refund_fingerprint' => $stamp])]);
        } catch (ApiRefusal $refusal) {
            if ($refusal->field('refund_amount') !== null || $refusal->field('refund_fingerprint') !== null) {
                $admin->alert($refusal->lines());

                return self::refunding($admin, SubscriptionScreen::service($admin, $id));
            }
            $panel = $refusal->field('panel');
            if ($panel === null || $leave) {
                throw $refusal;
            }
            if (ServiceMeter::of($service) !== null) {
                // Its client never stays on its panel: what it used last would never be charged. It stays, metered still.
                $admin->alert('⚠️ ' . $panel . "\n" . MeteredGates::PANEL_DOWN);

                return $admin->open(SubscriptionScreen::ID, Nav::SHOW, [$id]);
            }
            $admin->remember(SubscriptionScreen::ID, ['note' => $note]);

            return Sales::choose(
                $admin,
                'پنل جواب نداد',
                '⚠️ ' . Fmt::e($panel) . "\n" . Fmt::e('سرویس بدون حذف از سرور، فقط از فروشگاه حذف شود؟ کلاینتش روی «' . $server . '» می‌ماند و اگر سرور دوباره در دسترس باشد، تا ' . ($agentShop ? 'پشتیبانی حذفش نکند' : 'خودتان حذفش نکنید') . ' کار می‌کند.'
                    . ($refund > 0 ? "\n\n⚠️ چون کلاینت کار می‌کند، این حذف وجهی برنمی‌گرداند. اگر با این حال باید " . Fmt::plain(Fmt::money($refund)) . ' به کیف پول مشتری برگردد، «فقط از فروشگاه و بازگشت وجه» را بزنید؛ در خبر حذف به او گفته می‌شود.' : '')),
                true,
                Button::to(Words::yes('فقط از فروشگاه حذف شود'), SubscriptionScreen::ID, 'dex', $id, ...self::carried(0, $stamp)),
                $refund > 0 ? Button::to('🗑 فقط از فروشگاه و بازگشت وجه', SubscriptionScreen::ID, 'dex', $id, ...self::carried($refund, $stamp)) : null,
                Button::to(Words::CANCEL, SubscriptionScreen::ID, 'show', $id),
            );
        }
        [$list, $at] = CustomerRowsScreen::back($admin, SubscriptionScreen::ID, $id, SubscriptionsScreen::ID);
        $admin->forget(SubscriptionScreen::ID);
        $back = $refund > 0 ? '؛ ' . Fmt::plain(Fmt::money($refund)) . ' به کیف پول مشتری برگشت' : '';
        $admin->notice('🗑 سرویس ' . SubscriptionScreen::name($service) . match (true) {
            ServiceMeter::of($service) !== null && ($service['status'] ?? '') !== 'deleted' => ' حذف شد؛ هزینه مصرف آخرش حساب شد',
            $leave && !$panelDown => ' فقط از فروشگاه حذف شد؛ کلاینتش روی سرور «' . $server . '» ماند تا صاحبش با لینکش اضافه‌اش کند' . $back,
            $leave => ' حذف شد؛ کلاینتش روی سرور «' . $server . '» ماند و ' . ($agentShop ? 'حذفش از سرور با پشتیبانی است' : 'باید خودتان حذفش کنید') . $back,
            default => ' حذف شد' . $back,
        });

        return $admin->open($list, Nav::SHOW, $at);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Controllers;

use App\Modules\Orders\Exceptions\FirstPurchaseUsedException;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use App\Support\Money;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * The page a customer's browser lands on when an online gateway sends them back to the shop: what the shop's own asking
 * found of the payment (respond()), with the way back to the bot for a customer who has a Telegram account; and the page
 * leading on to a gateway that takes customers only from the shop's address (go()). The only pages PHP answers: plain
 * HTML under their own policy — no script, nothing loaded, their styles inline.
 */
final class ReturnPage
{
    /** Its own Content-Security-Policy: nothing but its inline styles. */
    public const POLICY = "default-src 'none'; style-src 'unsafe-inline'; img-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'";

    /**
     * Paid after its order had closed — or a renewal paid and not delivered (Payment::notRenewed()) —: the money went to
     * the customer's wallet (Payment::wentToWallet()).
     */
    public const WALLET = 'wallet';

    /** Held for support (Services\OnlinePayments::isHeld()): not to be paid again. */
    public const HELD = 'held';

    /** Neither paid nor refused: the gateway could not be asked. */
    public const UNANSWERED = 'unanswered';

    /**
     * Not paid as far as the shop knows, and the gateway answers only with what a return names (Contracts\NamingReturn) —
     * none was kept to ask it with: nothing will tell the shop of a payment made, support checks it.
     */
    public const UNNAMED = 'unnamed';

    /**
     * Opened under another credential than its method has now (Contracts\CredentialBound: Zibal's or Zarinpal's merchant
     * code, BitPay.ir's key changed since): its gateway is not asked about it, and it is held for support when the shop's asks of it end —
     * support checks it.
     */
    public const MOVED = 'moved';

    /**
     * A page that opens once (Contracts\SingleUsePage) its customer was led on to, closed as the order's next checkout
     * opened a new one (Services\PaymentService::NOTE_REPLACED): its old «پرداخت» link leads nowhere now.
     */
    public const REPLACED = 'replaced';

    /** The address names no payment. */
    public const UNKNOWN = 'unknown';

    /**
     * By what was found: its heading, its words (%d: the order), and those for a customer with no Telegram account where
     * they differ. The order's number has a left-to-right mark (U+200E) before it: on the right-to-left page, after the
     * Persian words, «سفارش #12» would read «12# سفارش».
     *
     * @var array<string, array{0: string, 1: string, 2?: string}>
     */
    private const WORDS = [
        'paid' => ['✅ پرداخت شما تایید شد', "سفارش \u{200E}#%d پرداخت شد و نتیجه آن را در ربات برایتان فرستادیم.", "سفارش \u{200E}#%d پرداخت شد؛ نتیجه آن را در حساب خود در سایت فروشگاه می‌بینید."],
        self::WALLET => ['💰 مبلغ به کیف پول شما اضافه شد', "سفارش \u{200E}#%d پیش از رسیدن این پرداخت بسته شده بود؛ مبلغ آن به کیف پول شما اضافه شد و می‌توانید با آن خرید کنید."],
        'waiting' => ['⏳ پرداخت شما هنوز تایید نشده است', "اگر پرداخت را کامل کرده‌اید، تا چند دقیقه دیگر خودکار تایید می‌شود و نتیجه سفارش \u{200E}#%d را در ربات می‌بینید.", "اگر پرداخت را کامل کرده‌اید، تا چند دقیقه دیگر خودکار تایید می‌شود و نتیجه سفارش \u{200E}#%d را در حساب خود در سایت فروشگاه می‌بینید."],
        'closed' => ['❌ پرداخت انجام نشد', "سفارش \u{200E}#%d پرداخت نشد. اگر مبلغی از حسابتان کم شده است، با شماره سفارش به پشتیبانی پیام بدهید."],
        self::HELD => ['🎧 پرداخت شما به بررسی پشتیبانی رسید', PaymentHeldException::MESSAGE],
        self::UNANSWERED => ['⏳ نتیجه پرداخت هنوز معلوم نیست', "درگاه پرداخت الان پاسخ نمی‌دهد. اگر پرداخت سفارش \u{200E}#%d را کامل کرده‌اید، تا چند دقیقه دیگر خودکار بررسی و تایید می‌شود."],
        self::UNNAMED => ['⏳ پرداخت شما هنوز تایید نشده است', "این درگاه نتیجه پرداخت را خودکار به فروشگاه خبر نمی‌دهد. اگر پرداخت سفارش \u{200E}#%d را کامل کرده‌اید، با شماره سفارش به پشتیبانی پیام بدهید تا آن را در درگاه بررسی و تایید کند."],
        self::MOVED => ['⏳ پرداخت شما هنوز تایید نشده است', "فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد. اگر پرداخت سفارش \u{200E}#%d را کامل کرده‌اید، دوباره پرداخت نکنید؛ پشتیبانی آن را در درگاه بررسی می‌کند و برای پیگیری می‌توانید با شماره سفارش به پشتیبانی پیام بدهید."],
        self::REPLACED => ['🔄 صفحه تازه‌ای برای این سفارش باز شد', "این صفحه پرداخت دیگر باز نمی‌شود. برای پرداخت سفارش \u{200E}#%d از پیام تازه آن در ربات پرداخت کنید؛ اگر با این صفحه پرداخت کرده‌اید، با تایید درگاه ثبت می‌شود و اگر تایید نشود، درگاه مبلغ را به حساب شما برمی‌گرداند.", "این صفحه پرداخت دیگر باز نمی‌شود. برای پرداخت سفارش \u{200E}#%d از حساب خود در سایت فروشگاه دوباره پرداخت کنید؛ اگر با این صفحه پرداخت کرده‌اید، با تایید درگاه ثبت می‌شود و اگر تایید نشود، درگاه مبلغ را به حساب شما برمی‌گرداند."],
        self::UNKNOWN => ['پرداختی با این آدرس پیدا نشد', 'لینک را کامل باز کنید، یا از همان جایی که خرید کردید دوباره پرداخت کنید.'],
    ];

    /** HELD's heading and words for one held as its gateway hands the money back (Services\PaymentService::NOTE_HELD_MONEY_BACK). */
    private const MONEY_BACK = ['↩️ مبلغ پرداخت به حساب شما برمی‌گردد', PaymentHeldException::MONEY_BACK];

    /**
     * WALLET's heading and words (%d: the order, marked as in WORDS) for a renewal paid and not delivered
     * (Payment::notRenewed()): money its gateway took, never in the wallet before — put in it, not back.
     */
    private const NOT_RENEWED = [
        '💰 تمدید انجام نشد؛ مبلغ به کیف پول شما واریز شد',
        "تمدید سفارش \u{200E}#%d انجام نشد: این سرویس زودتر با سفارش دیگری تمدید شد که در پیش‌فاکتور شما نیامده بود. مبلغ آن به کیف پول شما واریز شد؛ اگر هنوز می‌خواهید، از صفحه سرویس در ربات دوباره تمدید کنید.",
        "تمدید سفارش \u{200E}#%d انجام نشد: این سرویس زودتر با سفارش دیگری تمدید شد که در پیش‌فاکتور شما نیامده بود. مبلغ آن به کیف پول شما واریز شد؛ اگر هنوز می‌خواهید، از صفحه سرویس در حساب خود در سایت فروشگاه دوباره تمدید کنید.",
    ];

    /** WALLET's heading and words for an order the shop's own rule refused at its delivery (Orders\Services\OrderService). */
    private const NOT_FIRST = ['💰 سفارش انجام نشد؛ مبلغ به کیف پول شما واریز شد', "سفارش \u{200E}#%d انجام نشد: قیمت یا کد تخفیف آن مخصوص خرید اول بود و خرید دیگری از شما زودتر پرداخت شده بود. مبلغ آن به کیف پول شما واریز شد و می‌توانید با آن خرید کنید."];
    private const NOT_THEIRS = ['💰 سفارش انجام نشد؛ مبلغ به کیف پول شما واریز شد', "سفارش \u{200E}#%d انجام نشد: سرویس آن پیش از تحویل به حساب دیگری منتقل شد. مبلغ آن به کیف پول شما واریز شد و می‌توانید با آن خرید کنید."];

    /** The page leading on to the gateway's: its heading (%d: the order, marked as in WORDS), its words (%s: the sum) and its button. */
    private const GO = ["💳 پرداخت سفارش \u{200E}#%d", 'مبلغ %s را در درگاه بانکی پرداخت کنید؛ پس از پرداخت به این فروشگاه برمی‌گردید و نتیجه را می‌بینید.', 'ورود به درگاه پرداخت'];

    /** Under the page of a customer who may have bought on the website too: where they go back to. */
    private const WEBSITE = 'اگر از سایت فروشگاه خرید کرده‌اید، به سایت برگردید؛ سفارش در حساب شما آنجا هم دیده می‌شود.';

    /**
     * The page as `$response`: what was found (an OnlineState's value, WALLET, HELD, UNANSWERED, UNNAMED, MOVED, REPLACED
     * or UNKNOWN) about `$payment`'s order (null: the address named none), under the shop's name. Its customer with a
     * Telegram account is shown «بازگشت به ربات» to `$bot` (its t.me address; null: none); one without is never told of
     * the bot.
     */
    public static function respond(Response $response, string $found, ?Payment $payment, string $shop, ?string $bot, int $status = 200): Response
    {
        $telegram = $payment === null || $payment->order->user->telegram_id !== null;
        $words = match (true) {
            $found === self::HELD && $payment?->note === PaymentService::NOTE_HELD_MONEY_BACK => self::MONEY_BACK,
            $found === self::WALLET && $payment?->notRenewed() === true => self::NOT_RENEWED,
            $found === self::WALLET && FirstPurchaseUsedException::says($payment?->note) => self::NOT_FIRST,
            $found === self::WALLET && ServiceChangedHandsException::says($payment?->note) => self::NOT_THEIRS,
            default => self::WORDS[$found] ?? self::WORDS[OnlineState::Waiting->value],
        };
        $text = $telegram ? $words[1] : ($words[2] ?? $words[1]);
        $back = $payment !== null && $telegram ? $bot : null;

        return self::page(
            $response,
            $shop,
            $words[0],
            sprintf($text, $payment->order_id ?? 0),
            $back === null ? '' : self::button($back, 'بازگشت به ربات'),
            $telegram ? self::WEBSITE : '',
            $status,
        );
    }

    /**
     * The page that leads the customer on to `$gateway`'s own page, for a gateway that takes them only from the shop's
     * address (a bank's gateway holds the referrer to the domain it was issued for): one button, which tells the gateway
     * the shop's origin and nothing more. Its amount in full Toman whatever the shop's price style: the exact sum the
     * gateway's page asks.
     */
    public static function go(Response $response, Payment $payment, string $shop, string $gateway): Response
    {
        return self::page(
            $response,
            $shop,
            sprintf(self::GO[0], $payment->order_id),
            sprintf(self::GO[1], Money::format($payment->amount)),
            self::button($gateway, self::GO[2], ' referrerpolicy="origin"'),
            '',
            200,
        );
    }

    /** A page of its words under the shop's name, `$button` below them and `$footer` under it all. */
    private static function page(Response $response, string $shop, string $heading, string $text, string $button, string $footer, int $status): Response
    {
        $html = '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . self::escape($heading) . '</title></head>'
            . '<body style="margin:0;padding:32px 16px;background:#f4f4f5;direction:rtl;text-align:right;font-family:Tahoma,\'Segoe UI\',Arial,sans-serif;color:#18181b;">'
            . '<main style="max-width:440px;margin:0 auto;padding:24px;border:1px solid #e4e4e7;border-radius:14px;background:#ffffff;">'
            . ($shop === '' ? '' : '<div style="margin:0 0 12px;font-size:13px;color:#71717a;">' . self::escape($shop) . '</div>')
            . '<h1 style="margin:0 0 12px;font-size:19px;line-height:1.6;">' . self::escape($heading) . '</h1>'
            . '<p style="margin:0;font-size:15px;line-height:1.9;">' . self::escape($text) . '</p>'
            . $button
            . ($footer === '' ? '' : '<p style="margin:16px 0 0;font-size:13px;line-height:1.8;color:#71717a;">' . self::escape($footer) . '</p>')
            . '</main></body></html>';

        $response->getBody()->write($html);

        return $response->withStatus($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Content-Security-Policy', self::POLICY);
    }

    /** A link drawn as a button; `$attributes` raw, the shop's own. */
    private static function button(string $href, string $label, string $attributes = ''): string
    {
        return '<a href="' . self::escape($href) . '"' . $attributes . ' style="display:block;margin:20px 0 0;padding:12px;border-radius:10px;background:#18181b;color:#ffffff;text-align:center;text-decoration:none;font-weight:bold;">' . self::escape($label) . '</a>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

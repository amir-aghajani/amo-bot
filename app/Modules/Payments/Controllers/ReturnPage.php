<?php

declare(strict_types=1);

namespace App\Modules\Payments\Controllers;

use App\Modules\Orders\Exceptions\FirstPurchaseUsedException;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Payments\DTO\CoinTransfer;
use App\Modules\Payments\Enums\HeldMoney;
use App\Modules\Payments\Enums\OnlineState;
use App\Modules\Payments\Exceptions\PaymentConfirmingException;
use App\Modules\Payments\Exceptions\PaymentHeldException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\CoinTransfers;
use App\Support\Money;
use App\Support\Persian;
use App\Support\QrSvg;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * The page a customer's browser lands on when an online gateway sends them back to the shop: what the shop's own asking
 * found of the payment (respond()), with the way back to the bot for a customer who has a Telegram account; and the page
 * leading on to a gateway that takes customers only from the shop's address (go()) — or, for a payment made straight on a
 * blockchain, which has no gateway's page, the page it is paid from (coin()). The only pages PHP answers: plain HTML under
 * their own policy — no script, nothing loaded, their styles and a QR code's drawing inline.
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
     * Opened under another credential than its method has now (Contracts\CredentialBound: a merchant code, a key or a bot
     * changed since): its gateway is not asked about it, and it is held for support when the shop's asks of it end —
     * support checks it.
     */
    public const MOVED = 'moved';

    /**
     * A page that opens once (Contracts\SingleUsePage) its customer was led on to, closed as the order's next checkout
     * opened a new one (Services\PaymentService::NOTE_REPLACED): its old «پرداخت» link leads nowhere now.
     */
    public const REPLACED = 'replaced';

    /**
     * Its gateway has money on it that is not settled yet, or its network has not made the transfer final
     * (Services\OnlinePayments::hasMoneyIn()): waited for, never to be paid again.
     */
    public const MONEY_IN = 'money_in';

    /** MONEY_IN of a payment made straight on a blockchain, final and less than it asked (Services\OnlinePayments::cameShort()). */
    public const MONEY_SHORT = 'money_short';

    /** MONEY_SHORT, the whole sum still to be sent (Services\OnlinePayments::sendsWhole()), and its network did not answer now. */
    public const MONEY_SHORT_UNREAD = 'money_short_unread';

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
        self::MONEY_IN => ['⏳ پرداخت شما رسیده و در حال بررسی است', "پرداخت سفارش \u{200E}#%d به درگاه رسیده و هنوز نهایی نشده است؛ دوباره پرداخت نکنید. وقتی نهایی شود، نتیجه سفارش را در ربات می‌بینید.", "پرداخت سفارش \u{200E}#%d به درگاه رسیده و هنوز نهایی نشده است؛ دوباره پرداخت نکنید. وقتی نهایی شود، نتیجه سفارش را در حساب خود در سایت فروشگاه می‌بینید."],
        self::HELD => ['🎧 پرداخت شما به بررسی پشتیبانی رسید', PaymentHeldException::MESSAGE],
        self::UNANSWERED => ['⏳ نتیجه پرداخت هنوز معلوم نیست', "درگاه پرداخت الان پاسخ نمی‌دهد. اگر پرداخت سفارش \u{200E}#%d را کامل کرده‌اید، دوباره پرداخت نکنید؛ چند دقیقه دیگر این صفحه را دوباره باز کنید و اگر هنوز تایید نشده بود، با شماره سفارش به پشتیبانی پیام بدهید."],
        self::UNNAMED => ['⏳ پرداخت شما هنوز تایید نشده است', "این درگاه نتیجه پرداخت را خودکار به فروشگاه خبر نمی‌دهد. اگر پرداخت سفارش \u{200E}#%d را کامل کرده‌اید، با شماره سفارش به پشتیبانی پیام بدهید تا آن را در درگاه بررسی و تایید کند."],
        self::MOVED => ['⏳ پرداخت شما هنوز تایید نشده است', "فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد. اگر پرداخت سفارش \u{200E}#%d را کامل کرده‌اید، دوباره پرداخت نکنید؛ پشتیبانی آن را در درگاه بررسی می‌کند و برای پیگیری می‌توانید با شماره سفارش به پشتیبانی پیام بدهید."],
        self::REPLACED => ['🔄 صفحه تازه‌ای برای این سفارش باز شد', "این صفحه پرداخت دیگر باز نمی‌شود. برای پرداخت سفارش \u{200E}#%d از پیام تازه آن در ربات پرداخت کنید؛ اگر با این صفحه پرداخت کرده‌اید، با تایید درگاه ثبت می‌شود و اگر تایید نشود، درگاه مبلغ را به حساب شما برمی‌گرداند.", "این صفحه پرداخت دیگر باز نمی‌شود. برای پرداخت سفارش \u{200E}#%d از حساب خود در سایت فروشگاه دوباره پرداخت کنید؛ اگر با این صفحه پرداخت کرده‌اید، با تایید درگاه ثبت می‌شود و اگر تایید نشود، درگاه مبلغ را به حساب شما برمی‌گرداند."],
        self::UNKNOWN => ['پرداختی با این آدرس پیدا نشد', 'لینک را کامل باز کنید، یا از همان جایی که خرید کردید دوباره پرداخت کنید.'],
    ];

    /**
     * WORDS of a payment made straight on a blockchain where they differ: no gateway to speak of, and a transfer that
     * nobody but its network can say came.
     *
     * @var array<string, array{0: string, 1: string, 2?: string}>
     */
    private const CHAIN_WORDS = [
        'closed' => ['⌛ این پرداخت دیگر باز نیست', "واریزی برای این پرداخت (سفارش \u{200E}#%d) پیدا نشد."],
        self::MONEY_IN => ['⏳ تراکنش شما پیدا شد', "شبکه هنوز تراکنش سفارش \u{200E}#%d را تایید می‌کند؛ دوباره نفرستید. چند دقیقه دیگر خودکار تایید می‌شود و نتیجه را در ربات می‌بینید.", "شبکه هنوز تراکنش سفارش \u{200E}#%d را تایید می‌کند؛ دوباره نفرستید. چند دقیقه دیگر خودکار تایید می‌شود و نتیجه را در حساب خود در سایت فروشگاه می‌بینید."],
        self::MONEY_SHORT => ['⚠️ واریز شما کامل نیست', PaymentConfirmingException::SHORT],
        self::MONEY_SHORT_UNREAD => ['⏳ نتیجه پرداخت هنوز معلوم نیست', "واریزی که برای سفارش \u{200E}#%d رسید به اندازه کل مبلغ نبود. الان معلوم نیست کل مبلغ رسیده است یا نه، چون شبکه جواب نمی‌دهد. اگر کل مبلغ را فرستاده‌اید دوباره نفرستید؛ چند دقیقه دیگر این صفحه را دوباره باز کنید."],
        self::UNANSWERED => ['⏳ نتیجه پرداخت هنوز معلوم نیست', "شبکه الان پاسخ نمی‌دهد. اگر برای سفارش \u{200E}#%d فرستاده‌اید، دوباره نفرستید؛ چند دقیقه دیگر این صفحه را دوباره باز کنید."],
    ];

    /**
     * After MONEY_IN while the rest of a sum paid in part is still paid on the gateway's page (Services\OnlinePayments::
     * takesRest()): the bot's BotText::PayOnlineRest.
     */
    private const REST = ' اگر فقط بخشی از مبلغ را پرداخت کرده‌اید، بقیه آن را در همان صفحه درگاه پرداخت کنید.';

    /**
     * After MONEY_IN of a gateway asked with what its customer's return names (GatewayRegistry::namedByReturn()), none
     * kept yet: the bot's BotText::PayOnlineReviewingReturn.
     */
    private const RETURN = ' اگر صفحه درگاه هنوز باز است، از همان صفحه به فروشگاه برگردید؛ وگرنه صبر کنید: یا پرداخت تایید می‌شود یا درگاه مبلغ را برمی‌گرداند.';

    /**
     * After 'closed' of CHAIN_WORDS: what one who sent it does — where the payer may still give the transfer's hash (%s:
     * BY_HASH), and where not.
     */
    private const CLOSED_HASH = ' اگر فرستاده‌اید، دوباره نفرستید؛ هش تراکنش را %s ثبت کنید تا فروشگاه آن را پیدا کند.';
    private const CLOSED_SUPPORT = ' اگر فرستاده‌اید، دوباره نفرستید و با شماره سفارش به پشتیبانی پیام بدهید.';

    /** Where a payer gives the transfer's hash: a customer with a Telegram account, and one without, who has the website alone. */
    private const BY_HASH = ['در همان جایی که سفارش دادید (ربات یا سایت)', 'در حساب خود در سایت فروشگاه'];

    /**
     * MONEY_SHORT's heading while the whole sum may still be sent (Services\OnlinePayments::sendsWhole()), and after its
     * words (cameShort()) the number support asks for (%d: the order, marked as in WORDS): over the way back to coin()'s
     * page, and on that page itself.
     */
    private const SHORT_OPEN = ['⚠️ واریز شما کامل نیست', " شماره سفارش شما \u{200E}#%d است."];

    /** HELD's heading and words for one whose gateway gives the money back: to the payer's account (HeldMoney::ToAccount), or by email. */
    private const MONEY_BACK = ['↩️ مبلغ پرداخت به حساب شما برمی‌گردد', PaymentHeldException::MONEY_BACK];
    private const MONEY_BACK_BY_EMAIL = ['↩️ مبلغ پرداخت برمی‌گردد', PaymentHeldException::MONEY_BACK_BY_EMAIL];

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

    /** Under its words for a gateway asked with what the customer's return names: the bot's BotText::PayOnlineReturn. */
    private const GO_RETURN = '⚠️ بعد از پرداخت، صفحه درگاه را نبندید و از همان صفحه به فروشگاه برگردید تا پرداخت همان لحظه تایید شود؛ اگر برنگردید، ممکن است تایید نشود.';

    /** The page a payment made straight on a blockchain is paid from: its heading (%d: the order, marked as in WORDS) and its words. */
    private const COIN = [
        "🪙 پرداخت سفارش \u{200E}#%d",
        'مقدار زیر را از کیف پول یا صرافی خودتان به این آدرس بفرستید. دقیقا همین مقدار باید به آدرس برسد، تا آخرین رقم اعشار و فقط روی همین شبکه؛ اگر صرافی کارمزد را از مقدار کم می‌کند، کارمزد را به آن اضافه کنید.',
    ];

    /**
     * Under it: that it settles by itself — and, where the payer may give the transfer's hash, where to (%s: BY_HASH; said
     * too when a check found nothing yet, or its network did not answer).
     */
    private const COIN_AFTER = 'چند دقیقه بعد از رسیدن واریز، پرداخت خودکار تایید می‌شود و رسیدی لازم نیست.';
    private const COIN_HASH = ' اگر فرستادید و تایید نشد، هش تراکنش را %s ثبت کنید.';

    /** Right under the comment: the transfer is known by it (the bot's BotText::PayCoinMemo). */
    private const COIN_MEMO = 'کامنت را هم حتما وارد کنید؛ پرداخت با آن شناخته می‌شود.';

    /** Under the page of a customer who may have bought on the website too: where they go back to. */
    private const WEBSITE = 'اگر از سایت فروشگاه خرید کرده‌اید، به سایت برگردید؛ سفارش در حساب شما آنجا هم دیده می‌شود.';

    /**
     * The page as `$response`: what was found (an OnlineState's value, WALLET, MONEY_IN, MONEY_SHORT, MONEY_SHORT_UNREAD,
     * HELD, UNANSWERED, UNNAMED, MOVED, REPLACED or UNKNOWN) about `$payment`'s order (null: the address named none), under
     * the shop's name. Its customer with a Telegram account is shown «بازگشت به ربات» to `$bot` (its t.me address; null:
     * none); one without is never told of the bot. A payment made straight on a blockchain (`$onChain`) is spoken of in
     * words of its own (CHAIN_WORDS), with where to give the transfer's hash while its payer may (`$byHash`); `$coinPage`:
     * the address of coin()'s page while the payment may still be paid there, to go back to. With money in: `$rest`, that
     * the rest of a sum paid in part is paid on the gateway's page (REST); `$return`, that one still on that page comes
     * back to the shop by it (RETURN).
     */
    public static function respond(
        Response $response,
        string $found,
        ?Payment $payment,
        string $shop,
        ?string $bot,
        int $status = 200,
        ?string $coinPage = null,
        bool $onChain = false,
        bool $byHash = false,
        bool $rest = false,
        bool $return = false,
    ): Response {
        $telegram = $payment === null || self::onTelegram($payment);
        $short = $payment !== null && $found === self::MONEY_SHORT && $coinPage !== null;
        $held = $payment !== null && $found === self::HELD ? HeldMoney::of($payment) : null;
        $words = match (true) {
            $held === HeldMoney::ToAccount => self::MONEY_BACK,
            $held === HeldMoney::ByEmail => self::MONEY_BACK_BY_EMAIL,
            $short => self::SHORT_OPEN,
            $found === self::WALLET && $payment?->notRenewed() === true => self::NOT_RENEWED,
            $found === self::WALLET && FirstPurchaseUsedException::says($payment?->note) => self::NOT_FIRST,
            $found === self::WALLET && ServiceChangedHandsException::says($payment?->note) => self::NOT_THEIRS,
            default => ($onChain ? self::CHAIN_WORDS[$found] ?? null : null) ?? self::WORDS[$found] ?? self::WORDS[OnlineState::Waiting->value],
        };
        $text = ($telegram ? $words[1] : ($words[2] ?? $words[1])) . match (true) {
            $onChain && $found === OnlineState::Closed->value => $byHash ? self::byHash(self::CLOSED_HASH, $telegram) : self::CLOSED_SUPPORT,
            $byHash && in_array($found, [OnlineState::Waiting->value, self::UNANSWERED], true) => self::byHash(self::COIN_HASH, $telegram),
            $rest && $found === self::MONEY_IN => self::REST,
            $return && $found === self::MONEY_IN => self::RETURN,
            default => '',
        };
        $back = $payment !== null && $telegram ? $bot : null;

        return self::page(
            $response,
            $shop,
            $words[0],
            $short ? self::cameShort($payment) : [sprintf($text, $payment->order_id ?? 0)],
            ($coinPage === null ? '' : self::button($coinPage, 'نمایش دوباره آدرس و مقدار')) . self::backToBot($back),
            $telegram ? self::WEBSITE : '',
            $status,
        );
    }

    /**
     * The page that leads the customer on to `$gateway`'s own page, for a gateway that takes them only from the shop's
     * address (a bank's gateway holds the referrer to the domain it was issued for): one button, which tells the gateway
     * the shop's origin and nothing more. `$sum`, in full Toman whatever the shop's price style: the exact sum the
     * gateway's page asks (DTO\PayLink::$amount: the payer's fee in it), as the checkout said it. `$return`: whether the
     * gateway is asked with what the customer's return names, so they are asked to come back (GO_RETURN).
     */
    public static function go(Response $response, Payment $payment, string $shop, string $gateway, string $sum, bool $return): Response
    {
        return self::page(
            $response,
            $shop,
            sprintf(self::GO[0], $payment->order_id),
            [sprintf(self::GO[1], Money::format($sum)), ...$return ? [self::GO_RETURN] : []],
            self::button($gateway, self::GO[2], ' referrerpolicy="origin"'),
            '',
            200,
        );
    }

    /**
     * The page a payment made straight on a blockchain is paid from (`$coin`), in place of a gateway's: the QR code of the
     * plain address — never of an address with the amount in it, which a scanner may misread —, the coin, its network, the
     * exact amount, the address and the comment it must carry, each selected whole by a tap (no script copies here), the
     * order's Toman and until when; then «پرداخت کردم» to `$check`, the address that asks what came of it, and a button to
     * the customer's wallet where the network has a link for one. `$byHash`: whether the payer may give the transfer's hash.
     * `$short`: a transfer of less came, and the whole sum is to be sent — what came and what to do stand first
     * (SHORT_OPEN, cameShort()), and, as it sends to support, «بازگشت به ربات» to `$bot` last, as respond() has it.
     */
    public static function coin(Response $response, Payment $payment, CoinTransfer $coin, string $shop, ?string $bot, string $check, bool $byHash, bool $short = false): Response
    {
        $rows = [
            self::row('ارز', sprintf('%s (%s)', $coin->coin->title(), $coin->coin->unit())),
            self::row('شبکه', $coin->network),
            self::row('مقدار', $coin->amount, copied: true),
            self::row('آدرس', $coin->address, copied: true),
            $coin->memo === null ? '' : self::row('کامنت (Memo)', $coin->memo, copied: true) . '<p style="margin:8px 0 0;font-size:15px;line-height:1.9;font-weight:bold;">' . self::escape(self::COIN_MEMO) . '</p>',
            self::row('مبلغ سفارش', Money::format($payment->amount)),
            $payment->link_expires_at === null ? '' : self::row('مهلت پرداخت', 'تا ' . Persian::date($payment->link_expires_at, withTime: true)),
        ];

        return self::page(
            $response,
            $shop,
            $short ? self::SHORT_OPEN[0] : sprintf(self::COIN[0], $payment->order_id),
            [...$short ? self::cameShort($payment) : [], self::COIN[1]],
            '<div role="img" aria-label="کد QR آدرس" style="width:200px;margin:20px auto 4px;border:1px solid #e4e4e7;border-radius:10px;overflow:hidden;line-height:0;">' . QrSvg::markup($coin->address) . '</div>'
                . implode('', $rows)
                . self::button($check, 'پرداخت کردم؛ بررسی کن')
                . ($coin->uri === null ? '' : self::button($coin->uri, 'باز کردن در کیف پول'))
                . self::backToBot($short && self::onTelegram($payment) ? $bot : null),
            self::COIN_AFTER . ($byHash ? self::byHash(self::COIN_HASH, self::onTelegram($payment)) : ''),
            200,
        );
    }

    /** CLOSED_HASH or COIN_HASH, saying where this customer gives the hash. */
    private static function byHash(string $words, bool $telegram): string
    {
        return sprintf($words, self::BY_HASH[$telegram ? 0 : 1]);
    }

    /**
     * CoinTransfers::CAME_SHORT a sentence to a paragraph, for a customer who reads the first lines alone: what came, what
     * to do, then when to wait, and support with the order's number.
     *
     * @return list<string>
     */
    private static function cameShort(Payment $payment): array
    {
        $sentences = explode("\n", str_replace(['. ', '؛ '], ".\n", CoinTransfers::CAME_SHORT));
        $sentences[] = array_pop($sentences) . sprintf(self::SHORT_OPEN[1], $payment->order_id);

        return $sentences;
    }

    /** Whether the payment's customer has a Telegram account: one without is never told of the bot. */
    private static function onTelegram(Payment $payment): bool
    {
        return $payment->order->user->telegram_id !== null;
    }

    private static function backToBot(?string $bot): string
    {
        return $bot === null ? '' : self::button($bot, 'بازگشت به ربات');
    }

    /**
     * A page of its paragraphs under the shop's name, `$button` below them and `$footer` under it all.
     *
     * @param list<string> $paragraphs
     */
    private static function page(Response $response, string $shop, string $heading, array $paragraphs, string $button, string $footer, int $status): Response
    {
        $html = '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex"><title>' . self::escape($heading) . '</title></head>'
            . '<body style="margin:0;padding:32px 16px;background:#f4f4f5;direction:rtl;text-align:right;font-family:Tahoma,\'Segoe UI\',Arial,sans-serif;color:#18181b;">'
            . '<main style="max-width:440px;margin:0 auto;padding:24px;border:1px solid #e4e4e7;border-radius:14px;background:#ffffff;">'
            . ($shop === '' ? '' : '<div style="margin:0 0 12px;font-size:13px;color:#71717a;">' . self::escape($shop) . '</div>')
            . '<h1 style="margin:0 0 12px;font-size:19px;line-height:1.6;">' . self::escape($heading) . '</h1>'
            . '<p style="margin:0;font-size:15px;line-height:1.9;">' . implode('</p><p style="margin:12px 0 0;font-size:15px;line-height:1.9;">', array_map(self::escape(...), $paragraphs)) . '</p>'
            . $button
            . ($footer === '' ? '' : '<p style="margin:16px 0 0;font-size:13px;line-height:1.8;color:#71717a;">' . self::escape($footer) . '</p>')
            . '</main></body></html>';

        $response->getBody()->write($html);

        return $response->withStatus($status)
            ->withHeader('Content-Type', 'text/html; charset=utf-8')
            ->withHeader('Content-Security-Policy', self::POLICY);
    }

    /** A fact of coin()'s page under its label; one to be `$copied` in a box of its own, left to right, selected whole by a tap. */
    private static function row(string $label, string $value, bool $copied = false): string
    {
        $style = $copied
            ? 'direction:ltr;text-align:left;font-family:Consolas,Menlo,monospace;font-size:15px;line-height:1.6;overflow-wrap:anywhere;padding:10px 12px;border-radius:10px;background:#f4f4f5;-webkit-user-select:all;user-select:all;'
            : 'font-size:15px;line-height:1.6;';

        return '<div style="margin:12px 0 4px;font-size:13px;color:#71717a;">' . self::escape($label) . '</div><div style="' . $style . '"><bdi>' . self::escape($value) . '</bdi></div>';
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

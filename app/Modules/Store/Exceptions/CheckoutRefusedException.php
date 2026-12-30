<?php

declare(strict_types=1);

namespace App\Modules\Store\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Orders\Exceptions\FirstPurchaseUsedException;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\DTO\Shortfall;
use App\Modules\Payments\Exceptions\PaymentConfirmingException;
use App\Modules\Payments\Models\Payment;
use App\Support\Money;
use App\Support\Prices\CustomerPriceStyle;

/**
 * A website checkout that paid nothing: the wallet short (422 on `method_id`), the price another than the website showed
 * (409 on `expected_amount`), a renewal whose renewals ahead it replaces are others than the website showed (409 on
 * `expected_replaces`), the order paid or closed elsewhere a moment ago (409), a repeated request whose order was
 * cancelled since (409), the wallet's refusal as it was charged (422), or the shop taking no orders while its bot is off,
 * or while an agent's selling is suspended (503) — or an online payment whose gateway could not be asked about it (503).
 * And a renewal paid and not delivered, its money in the wallet (409, notRenewed()). An amount it says is in the
 * customer's price style (CustomerPriceStyle: the web style the Store API answers in).
 */
final class CheckoutRefusedException extends DomainRuleException
{
    public const SHORT = 'موجودی کیف پول کافی نیست؛ %s کم است.';
    public const REPRICED = 'قیمت این سفارش تغییر کرده و الان %s است؛ اگر هنوز می‌خواهید، دوباره پرداخت کنید.';
    public const REPLACES_CHANGED = 'وضعیت تمدید این سرویس عوض شده است؛ پیش‌فاکتور تازه را ببینید و اگر هنوز می‌خواهید، دوباره پرداخت کنید.';
    /**
     * A renewal paid and not delivered (notRenewed()): paid from the wallet, its money back there; paid by card or on a
     * gateway, money that never was in the wallet, put in it (DEPOSITED); free, no money at all (FREE).
     */
    public const NOT_RENEWED = self::OVERTAKEN . ' مبلغ آن به کیف پول شما برگشت؛ ' . self::RENEW_AGAIN;
    public const NOT_RENEWED_DEPOSITED = self::OVERTAKEN . ' مبلغ آن به کیف پول شما واریز شد؛ ' . self::RENEW_AGAIN;
    public const NOT_RENEWED_FREE = self::OVERTAKEN . ' ' . self::RENEW_AGAIN;
    public const CLOSED = 'این سفارش همین حالا جای دیگری پرداخت یا بسته شد؛ وضعیت آن را در سفارش‌ها ببینید.';
    public const CANCELLED = 'این سفارش لغو شده است؛ پرداخت نشد یا پشتیبانی آن را لغو کرد. برای خرید دوباره، از نو شروع کنید.';
    public const REFUSED = 'پرداخت انجام نشد؛ دوباره امتحان کنید یا روش پرداخت دیگری انتخاب کنید.';
    public const PAUSED = 'فروشگاه فعلا سفارش نمی‌گیرد؛ کمی بعد دوباره سر بزنید.';
    /** Of any online payment, one in Telegram Stars too, which has no gateway to its customer. */
    public const UNREACHABLE = 'نتیجه پرداخت الان معلوم نشد. اگر پرداخت کرده‌اید، دوباره پرداخت نکنید؛ کمی بعد دوباره بررسی کنید و اگر تایید نشد، به پشتیبانی پیام بدهید.';
    /** UNREACHABLE of a payment made straight on a blockchain: the bot's BotText::PayCoinUnreachable. */
    public const NETWORK_UNREACHABLE = 'شبکه الان جواب نمی‌دهد. اگر فرستاده‌اید، دوباره پرداخت نکنید؛ کمی بعد دوباره بررسی کنید یا هش تراکنش را ثبت کنید.';
    /**
     * NETWORK_UNREACHABLE of a payment a transfer of less came for, the whole sum still to be sent (OnlinePayments::
     * sendsWhole()): beside the address and what is said over it. The bot's BotText::PayCoinShortUnread.
     */
    public const SHORT_UNREAD = 'الان معلوم نیست کل مبلغ رسیده است یا نه، چون شبکه جواب نمی‌دهد. اگر کل مبلغ را فرستاده‌اید دوباره نفرستید؛ چند دقیقه دیگر دوباره بررسی کنید.';
    /**
     * UNREACHABLE of a payment with money in, not settled yet: beside words that say so already (the order's `money_in`),
     * what this answer adds — nothing changed, the shop goes on asking, when to look again.
     */
    public const MONEY_IN_UNREACHABLE = 'الان جواب تازه‌ای نرسید و چیزی عوض نشد. دوباره پرداخت نکنید؛ فروشگاه خودش باز هم می‌پرسد و شما هم می‌توانید چند دقیقه دیگر دوباره بررسی کنید.';
    /** After it while the rest of a sum paid in part is paid on the gateway's page (OnlinePayments::takesRest()): BotText::PayOnlineRest. */
    public const REST = ' اگر فقط بخشی از مبلغ را پرداخت کرده‌اید، بقیه آن را در همان صفحه درگاه پرداخت کنید.';
    public const MOVED = PaymentConfirmingException::MOVED;

    /**
     * The hash of a payer's transfer given while its network cannot be asked: kept on the payment and asked with for
     * OnlinePayments::NAMED_HOURS, what is found told in a message — or (UNKEPT) not even kept.
     */
    public const HASH_KEPT = 'شبکه الان جواب نمی‌دهد. هش ثبت شد و فروشگاه تا ۲۴ ساعت خودش دوباره بررسی می‌کند و اگر واریز را پیدا کند به شما پیام می‌دهد؛ دوباره پرداخت نکنید. اگر تا آن موقع خبری نشد، با همین هش به پشتیبانی پیام بدهید.';
    /**
     * HASH_KEPT of a payment whose whole sum is still to be sent (OnlinePayments::sendsWhole()): only who sent it is told
     * not to send it again. The bot's BotText::PayCoinHashShortKept.
     */
    public const HASH_KEPT_SHORT = 'شبکه الان جواب نمی‌دهد و معلوم نیست کل مبلغ رسیده است یا نه. هش ثبت شد و فروشگاه تا ۲۴ ساعت خودش دوباره بررسی می‌کند. اگر کل مبلغ را فرستاده‌اید دوباره نفرستید و چند دقیقه صبر کنید؛ اگر نفرستاده‌اید، تا پایان مهلت کل مقدار را یک‌جا به همان آدرس و با همان کامنت بفرستید. اگر خبری نشد، با همین هش به پشتیبانی پیام بدهید.';
    public const HASH_UNKEPT = 'شبکه الان جواب نمی‌دهد و هش ثبت نشد؛ چند دقیقه بعد دوباره آن را بفرستید.';

    /** Why a paid order was refused at its delivery (notDeliveredWords()). */
    public const NOT_FIRST = 'این سفارش انجام نشد: قیمت یا کد تخفیف آن مخصوص خرید اول بود و خرید دیگری از شما زودتر پرداخت شده بود.';
    public const NOT_THEIRS = 'این سفارش انجام نشد: سرویس آن پیش از تحویل به حساب دیگری منتقل شد.';

    /** What the three NOT_RENEWED share: why the renewal was not delivered, and what to do. */
    private const OVERTAKEN = 'این تمدید انجام نشد: این سرویس زودتر با سفارش دیگری تمدید شد که در پیش‌فاکتور شما نیامده بود.';
    private const RENEW_AGAIN = 'اگر هنوز می‌خواهید، پیش‌فاکتور تازه را ببینید و دوباره تمدید کنید.';

    private function __construct(
        string $message,
        private readonly int $answer,
        private readonly ?string $about,
        private readonly ?bool $kept = null,
    ) {
        parent::__construct($message);
    }

    /** @return array{kept?: bool} Of a hash its network could not be asked with (hashUnasked()): whether it was kept */
    public function facts(): array
    {
        return $this->kept === null ? [] : ['kept' => $this->kept];
    }

    public static function short(Shortfall $shortfall): self
    {
        return new self(sprintf(self::SHORT, CustomerPriceStyle::orCanonical()->format($shortfall->missing)), 422, 'method_id');
    }

    /** `$now`: what the request would be charged, another than the website showed (CustomerCheckout::asShown()). */
    public static function repriced(string $now): self
    {
        return new self(sprintf(self::REPRICED, CustomerPriceStyle::orCanonical()->format($now)), 409, 'expected_amount');
    }

    /**
     * A renewal whose renewals ahead — what it replaces — are others now than the preview the website showed (its
     * `replaces`, CustomerCheckout::asSeen()): nothing ordered, the preview to be read again.
     */
    public static function replacesChanged(): self
    {
        return new self(self::REPLACES_CHANGED, 409, 'expected_replaces');
    }

    public static function closed(): self
    {
        return new self(self::CLOSED, 409, null);
    }

    public static function cancelled(): self
    {
        return new self(self::CANCELLED, 409, null);
    }

    /**
     * A renewal paid and not delivered — a renewal ahead its checkout did not show was delivered before it (Orders: one
     * closed so, its money in the wallet, its customer told) —: cancelled, as cancelled() is, in words of its own
     * (notRenewedWords(): `$payment` is the one that paid it).
     */
    public static function notRenewed(?Payment $payment): self
    {
        return new self(self::notRenewedWords($payment), 409, null);
    }

    /**
     * Why a renewal paid was not delivered, in its customer's words — where the core's own reason (Subscriptions\
     * Exceptions\RenewalAheadUnseenException::REASON, written for support) would be read: its money back in the wallet it
     * was paid from (NOT_RENEWED), put in the wallet when a card or a gateway paid it (NOT_RENEWED_DEPOSITED), or — free,
     * or no payment found — no word of money (NOT_RENEWED_FREE). Its method must be loaded.
     */
    public static function notRenewedWords(?Payment $payment): string
    {
        return match (true) {
            $payment === null || !Money::isPositive($payment->amount) => self::NOT_RENEWED_FREE,
            $payment->isFromWallet() => self::NOT_RENEWED,
            default => self::NOT_RENEWED_DEPOSITED,
        };
    }

    /**
     * A paid order the shop's own rule refused at its delivery (Orders\Services\OrderService), in the words of
     * notDeliveredWords(); null for any other order, or none.
     */
    public static function notDelivered(?Order $order): ?self
    {
        $words = $order === null ? null : self::notDeliveredWords($order->notes, $order->load('payments.method')->payments->first(static fn(Payment $payment): bool => $payment->wentToWallet()));

        return $words === null ? null : new self($words, 409, null);
    }

    /**
     * Why a paid order was refused at its delivery, in its customer's words, where `$note` — the order's or its payment's
     * — is the core's own reason, written for support (FirstPurchaseUsedException, ServiceChangedHandsException): with
     * where its money is, as notRenewedWords() says it; null for any other note. The payment's method must be loaded.
     */
    public static function notDeliveredWords(?string $note, ?Payment $payment): ?string
    {
        $why = match (true) {
            FirstPurchaseUsedException::says($note) => self::NOT_FIRST,
            ServiceChangedHandsException::says($note) => self::NOT_THEIRS,
            default => null,
        };

        return $why === null ? null : $why . match (true) {
            $payment === null || !Money::isPositive($payment->amount) => '',
            $payment->isFromWallet() => ' مبلغ آن به کیف پول شما برگشت.',
            default => ' مبلغ آن به کیف پول شما واریز شد.',
        };
    }

    /** `$reason`: the payment's note, as its customer reads it (OrderPresenter::note()). */
    public static function refused(?string $reason): self
    {
        return new self($reason ?? self::REFUSED, 422, 'method_id');
    }

    public static function paused(): self
    {
        return new self(self::PAUSED, 503, null);
    }

    /** An agent's shop whose selling the main shop suspended (Bot::sells()): no new order, a 503 as paused(). */
    public static function suspended(): self
    {
        return new self(SellingSuspendedException::MESSAGE, 503, null);
    }

    /**
     * The online gateway could not say what came of a payment asked about (GatewayUnavailableException): UNREACHABLE —
     * not the checkout's «another way to pay» (GatewayUnavailableException::UNAVAILABLE): the customer may have paid. Made
     * straight on a blockchain (`$onChain`), it is its network that did not answer; one with money in (`$moneyIn`) was paid
     * already, and is not to be paid again — but the rest of a sum paid in part, where the gateway's page still takes it
     * (`$rest`), and the whole sum where a transfer of less came on a blockchain (`$short`), if it was not sent yet.
     */
    public static function unreachable(bool $onChain = false, bool $moneyIn = false, bool $rest = false, bool $short = false): self
    {
        return new self(match (true) {
            $short => self::SHORT_UNREAD,
            $onChain => self::NETWORK_UNREACHABLE,
            $moneyIn => self::MONEY_IN_UNREACHABLE . ($rest ? self::REST : ''),
            default => self::UNREACHABLE,
        }, 503, null);
    }

    /**
     * The network of a payment made straight on a blockchain could not be asked with the hash its payer gave: whether it was
     * `$kept`; `$short`: the whole sum is still to be sent for it (OnlinePayments::sendsWhole()).
     */
    public static function hashUnasked(bool $kept, bool $short = false): self
    {
        // Not kept, it is to be given again: said under its field too.
        return $kept
            ? new self($short ? self::HASH_KEPT_SHORT : self::HASH_KEPT, 503, null, true)
            : new self(self::HASH_UNKEPT, 503, 'transaction', false);
    }

    /**
     * A payment opened under a merchant code or key its method has changed since (GatewayRegistry::credentialMoved()): the
     * shop cannot ask its gateway about it, now or later — MOVED: not to pay again, support checks it (the bot's
     * BotText::PayOnlineCredentialMoved).
     */
    public static function moved(): self
    {
        return new self(self::MOVED, 503, null);
    }

    public function status(): int
    {
        return $this->answer;
    }

    protected function field(): ?string
    {
        return $this->about;
    }
}

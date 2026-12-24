<?php

declare(strict_types=1);

namespace App\Modules\Store\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Orders\Exceptions\FirstPurchaseUsedException;
use App\Modules\Orders\Exceptions\ServiceChangedHandsException;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\DTO\Shortfall;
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
    public const UNREACHABLE = 'درگاه الان جواب نمی‌دهد؛ اگر پرداخت کرده‌اید، کمی بعد دوباره بررسی کنید.';
    public const MOVED = 'فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد؛ اگر پرداخت کرده‌اید دوباره پرداخت نکنید و به پشتیبانی پیام بدهید.';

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
    ) {
        parent::__construct($message);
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

    /** `$reason`: the payment's note, the gateway's words. */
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
     * not the checkout's «another way to pay» (GatewayUnavailableException::UNAVAILABLE): the customer may have paid.
     */
    public static function unreachable(): self
    {
        return new self(self::UNREACHABLE, 503, null);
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

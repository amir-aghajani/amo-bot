<?php

declare(strict_types=1);

namespace App\Modules\Payments\DTO;

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Models\Payment;

/**
 * What came of a checkout (Services\Checkout::pay()) for the bot or the website to show: the outcome and what it
 * carries. Asking an outcome for something it does not carry is a LogicException.
 */
final class CheckoutResult
{
    private function __construct(
        public readonly CheckoutOutcome $outcome,
        private readonly ?Order $order = null,
        private readonly ?Payment $payment = null,
        private readonly ?CardTransfer $card = null,
        private readonly ?Shortfall $shortfall = null,
        private readonly ?PayLink $link = null,
    ) {}

    /** Paid at once: the order as it ended — fulfilled, or failed and waiting for support (refunded since, made again). */
    public static function settled(Order $order): self
    {
        return new self(CheckoutOutcome::Settled, $order);
    }

    /** A card to transfer to, and the payment that waits for the receipt — or has it, with support. */
    public static function transfer(Order $order, Payment $payment, CardTransfer $card): self
    {
        return new self(CheckoutOutcome::Transfer, $order, $payment, $card);
    }

    /** An online gateway's page to pay on, and the payment that waits for the gateway's word. */
    public static function link(Order $order, Payment $payment, PayLink $link): self
    {
        return new self(CheckoutOutcome::Link, $order, $payment, link: $link);
    }

    /** Paid, and its delivery under way. */
    public static function processing(Order $order): self
    {
        return new self(CheckoutOutcome::Processing, $order);
    }

    /**
     * Paid or closed elsewhere in the same moment — or held back by the caller's own guard —: nothing charged. `$order`: the
     * one that closed (closedOrder()).
     */
    public static function closed(?Order $order = null): self
    {
        return new self(CheckoutOutcome::Closed, $order);
    }

    /**
     * Made again with its key, its order cancelled since — by support, or unpaid in its time —: nothing charged. Or a
     * renewal paid and not delivered (another renewal ahead its checkout did not show), or an order the shop's own rule
     * refused at its delivery: its money back in the wallet.
     */
    public static function cancelled(Order $order): self
    {
        return new self(CheckoutOutcome::Cancelled, $order);
    }

    /** The order that closed or was cancelled, when the checkout knows it: why is on it and its payment. */
    public function closedOrder(): ?Order
    {
        return in_array($this->outcome, [CheckoutOutcome::Closed, CheckoutOutcome::Cancelled], true) ? $this->order : null;
    }

    /** The wallet cannot cover it: nothing ordered. */
    public static function short(Shortfall $shortfall): self
    {
        return new self(CheckoutOutcome::Short, shortfall: $shortfall);
    }

    /** The gateway said no as it was charged: the payment failed with why (its `note`), the order still open. */
    public static function refused(Order $order, Payment $payment): self
    {
        return new self(CheckoutOutcome::Refused, $order, $payment);
    }

    /** The order — of every outcome but closed, cancelled and short. */
    public function order(): Order
    {
        return $this->order ?? throw new \LogicException("A {$this->outcome->value} checkout carries no order.");
    }

    /** An online payment's page, the exact sum it asks and the card it may show. */
    public function payLink(): PayLink
    {
        return $this->link ?? throw new \LogicException("A {$this->outcome->value} checkout carries no link.");
    }

    /** The payment: a transfer's, which the receipt is for; an online one's; the one the gateway refused. */
    public function payment(): Payment
    {
        return $this->payment ?? throw new \LogicException("A {$this->outcome->value} checkout carries no payment.");
    }

    /** A transfer's card: its number, its holder, the method's note — no card for one taken in support's private chat. */
    public function card(): CardTransfer
    {
        return $this->card ?? throw new \LogicException("A {$this->outcome->value} checkout carries no card.");
    }

    /** What a short wallet lacks. */
    public function shortfall(): Shortfall
    {
        return $this->shortfall ?? throw new \LogicException("A {$this->outcome->value} checkout carries no shortfall.");
    }
}

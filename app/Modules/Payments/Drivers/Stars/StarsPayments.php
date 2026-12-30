<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Stars;

use App\Core\Security\RateLimiter;
use App\Core\Security\ThrottleUnavailableException;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Telegram\Reports\ShopReports;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * What Telegram asks and says of a payment in Stars made in the current shop's bot (Telegram\Handlers\StarsHandler):
 * whether a payer may pay now (refusal()), asked before the Stars move — the one thing that limits a link nobody can
 * close —, and that a payment was made (paid()), which only makes the shop look at the bot's transactions. Whoever pays
 * may: a link is the order's, not its customer's.
 */
final class StarsPayments
{
    /** What the payer reads, as Telegram shows it: nothing was taken from them. */
    public const UNKNOWN = 'این لینک پرداخت معتبر نیست؛ در فروشگاه دوباره سفارش بدهید.';
    public const PAID = 'این سفارش قبلا پرداخت شده است؛ دوباره پرداخت نکنید.';
    public const HELD = 'پرداخت این سفارش در حال بررسی پشتیبانی است؛ دوباره پرداخت نکنید.';
    public const CLOSED = 'مهلت این پرداخت تمام شده یا سفارش بسته شده است؛ در فروشگاه دوباره سفارش بدهید.';
    public const BUSY = 'همین الان یک پرداخت برای این سفارش در حال انجام است؛ یک دقیقه دیگر دوباره امتحان کنید.';

    /** The payment's id in the shop's id of it at a gateway (OnlineInvoices::orderId()), which is then held to the whole. */
    private const ORDER_ID = '/^amo-(\d{1,18})-/';

    /** Looks at the bot's transactions for one payment that Telegram's word may bring in WINDOW seconds. */
    private const LOOKS = 6;
    private const WINDOW = 60;

    /** The longest payload Telegram takes, in bytes: a longer one is not of its making. */
    private const PAYLOAD_MOST = 128;

    public function __construct(
        private readonly OnlineInvoices $invoices,
        private readonly OnlinePayments $online,
        private readonly GatewayRegistry $gateways,
        private readonly ShopReports $reports,
        private readonly RateLimiter $limiter,
        private readonly StarsLog $log,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Why a payer may not pay `$total` of `$currency` for `$payload` now, in the words they read; null lets them, and keeps
     * the payment theirs for StarsGateway::APPROVAL_SECONDS (giveBack() ends it sooner): of two at once one is let
     * through. Asked of the database and a file of the shop's alone, since Telegram waits ten seconds.
     *
     * @throws ThrottleUnavailableException
     */
    public function refusal(string $payload, string $currency, int $total): ?string
    {
        $payment = $this->find($payload);
        if ($payment === null || $currency !== Currency::XTR->value || $total !== ($payment->invoice['stars'] ?? null)) {
            return self::UNKNOWN;
        }
        if ($payment->status->isSettled() || in_array($payment->order->status, [OrderStatus::Paid, OrderStatus::Processing, OrderStatus::Fulfilled], true)) {
            return self::PAID;
        }
        // Any payment of the order with support holds the order, as does one in Stars Telegram told of: paid again, it is
        // paid twice.
        if ($payment->order->payments()->with('method')->get()->contains(self::mayBePaid(...))) {
            return self::HELD;
        }
        if (!$payment->hasOpenPage() || $this->gateways->credentialMoved($payment) || !Order::payable()->whereKey($payment->order_id)->exists()) {
            return self::CLOSED;
        }

        return $this->letThrough($payment) ? null : self::BUSY;
    }

    /**
     * Telegram certainly did not take the yes refusal() gave for `$payload`: nobody is paying, so its turn is free. Never
     * asked after a no — the turn is another payer's then —, nor of a yes that may have arrived.
     */
    public function giveBack(string $payload): void
    {
        $id = self::idIn($payload);
        if ($id !== null) {
            $this->limiter->clear(self::turn($id));
        }
    }

    /**
     * Telegram says `$payload` was paid, as its transaction `$charge`: kept, and looked for in the bot's list at once. It
     * says so once, so one that could be neither is not left unsaid (notFollowed()).
     */
    public function paid(string $payload, string $charge): void
    {
        $payment = $this->find($payload);
        if ($payment === null) {
            $this->log->write(LogLevel::ERROR, 'unknown', 'Telegram says Stars were paid for {payload}, which is no payment of this shop: transaction {charge}', [
                'payload' => StarsLog::said($payload, self::PAYLOAD_MOST),
                'charge' => StarsLog::said($charge, StarsGateway::CHARGE_MOST),
            ]);

            return;
        }
        try {
            // A forged word sent over and over asks Telegram no more; the scheduler asks by itself.
            if ($this->limiter->attempt([['stars-paid|' . $payment->id, self::LOOKS, self::WINDOW]]) === 0
                && $this->online->hear($payment, [StarsGateway::CHARGE => $charge], each: true) === null) {
                $this->notFollowed($payment, $charge);
            }
        } catch (GatewayUnavailableException $e) {
            $this->logger->warning('Telegram says payment {id} was made in Stars, but it is not settled yet: {detail}', ['id' => $payment->id, 'detail' => $e->detail]);
        } catch (ThrottleUnavailableException $e) {
            $this->logger->error('Telegram says payment {id} was made in Stars (transaction {charge}), but it was not looked for: {message}', ['id' => $payment->id, 'charge' => $charge, 'message' => $e->getMessage()]);
        }
    }

    /**
     * A sale Telegram told of that could not be followed up (OnlinePayments::hear() answered null): said in the log, and to
     * the report group when its payment is settled already, since nothing asks about that one again. One still open is
     * looked for in the bot's list all the same (Tasks\OnlinePaymentsTask), which has its sales whatever was kept.
     */
    private function notFollowed(Payment $payment, string $charge): void
    {
        $this->logger->error('Telegram says payment {id} was made in Stars as transaction {charge}, which could not be followed up', ['id' => $payment->id, 'charge' => $charge]);
        if ($payment->status->isSettled()) {
            $reference = $payment->reference ?? $this->invoices->orderId($payment);
            $this->reports->paidBesides($payment, $reference, "Telegram told the bot of transaction {$charge} for payment #{$payment->id}, besides {$reference} that paid it, and the bot's list of transactions could not be asked about it");
        }
    }

    /** The current shop's payment in Stars opened as `$payload`; null for none. */
    private function find(string $payload): ?Payment
    {
        $id = self::idIn($payload);
        $payment = $id === null ? null : Payment::query()->with(['method', 'order'])->whereKey($id)->whereNotNull('link')->first();

        return $payment !== null && $payment->method->driver === StarsGateway::key() && hash_equals($this->invoices->orderId($payment), $payload) ? $payment : null;
    }

    /** The id of the payment a payload says it is of; null for none. */
    private static function idIn(string $payload): ?int
    {
        return preg_match(self::ORDER_ID, $payload, $id) === 1 ? (int) $id[1] : null;
    }

    /**
     * Whether the payment's order may be paid already: its money with support — a receipt in review, or held —, or, in
     * Stars, a sale of it Telegram told of that the bot's list has not shown yet. A word heard is none once the payment is
     * closed knowing nothing was paid (a sale given back); money in is one whatever its note says, which may be older: a
     * link closed as unpaid, then Telegram's late word.
     */
    private static function mayBePaid(Payment $payment): bool
    {
        return $payment->status === PaymentStatus::AwaitingReview
            || OnlinePayments::awaitsSupport($payment)
            || ($payment->method->driver === StarsGateway::key()
                && in_array($payment->status, [PaymentStatus::Pending, PaymentStatus::Failed], true)
                && (OnlinePayments::hasMoneyIn($payment)
                    || (isset($payment->invoice['heard']) && !OnlinePayments::closedKnownUnpaid($payment))));
    }

    /**
     * Lets one payer through: takes the payment's turn — a window of one attempt, so of two at once one has it, and it ends
     * by itself; kept apart from the payment, whose invoice other calls write back whole —, then notes when
     * (StarsGateway::APPROVED_AT) while the payment is still open and nothing was heard of it since it was read. No news of
     * the payment: its updated_at stays. That write failing lets nobody through, so the turn is given back.
     *
     * @throws ThrottleUnavailableException when the turn cannot be taken, so nobody is let through
     */
    private function letThrough(Payment $payment): bool
    {
        if ($this->limiter->attempt([[self::turn($payment->id), 1, StarsGateway::APPROVAL_SECONDS]]) !== 0) {
            return false;
        }
        $now = now();

        try {
            return Payment::query()->whereKey($payment->id)
                ->where('status', PaymentStatus::Pending->value)
                ->where('link_expires_at', '>', $now)
                ->whereNull('invoice->held')
                ->whereNull('invoice->heard')
                ->toBase()
                ->update(['invoice->' . StarsGateway::APPROVED_AT => $now->getTimestamp()]) === 1;
        } catch (\Throwable $e) {
            $this->limiter->clear(self::turn($payment->id));

            throw $e;
        }
    }

    /** The key of the payment's turn (RateLimiter). */
    private static function turn(int $id): string
    {
        return "stars-approve|{$id}";
    }
}

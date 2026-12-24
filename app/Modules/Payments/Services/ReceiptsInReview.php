<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Core\Database\Ledger;
use App\Modules\Bots\CurrentBot;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\ReceiptBlockedException;
use App\Modules\Payments\Exceptions\ReceiptInReviewException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * One receipt at a time (PaymentSettings::oneReceiptAtATime()): a customer whose receipt waits for support's review
 * sends no other receipt (the bot's ReceiptHandler, the website's CustomerReceipts) and starts no other card payment that
 * would need one (Checkout::pay(), both doors) until it is decided — told plainly that the last one is being reviewed.
 * And a receipt in review while its customer is on its method's block list is support's to decide by hand for good
 * (byHand()): lifting the block never lets the review window approve it unseen.
 */
final class ReceiptsInReview
{
    public function __construct(
        private readonly PaymentSettings $settings,
        private readonly GatewayRegistry $gateways,
        private readonly MethodAccess $access,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * Mark the receipts in review `$payments` finds «by hand only» (Payment::BY_HAND): the review window never approves
     * them (Payment::whereSelfApproving()), a block lifted later or not. The number marked.
     *
     * @param Builder<Payment> $payments
     */
    public function byHand(Builder $payments): int
    {
        return count(array_filter($this->unmarked($payments), $this->mark(...)));
    }

    /**
     * The receipts in review `$payments` finds that are not marked «by hand only» yet (mark()), by id.
     *
     * @param Builder<Payment> $payments
     * @return list<int>
     */
    public function unmarked(Builder $payments): array
    {
        return array_values(array_map(intval(...), $payments->where('status', PaymentStatus::AwaitingReview->value)->whereNull('invoice->' . Payment::BY_HAND)->pluck('id')->all()));
    }

    /** Marks one receipt «by hand only» (byHand()), locked and read again as it is; whether this call did. */
    public function mark(int $id): bool
    {
        return $this->db->transaction(static function () use ($id): bool {
            $payment = Payment::query()->whereKey($id)->lockForUpdate()->first();
            if ($payment === null || $payment->status !== PaymentStatus::AwaitingReview || $payment->byHandOnly()) {
                return false;
            }
            $payment->forceFill(['invoice' => [Payment::BY_HAND => true] + ($payment->invoice ?? [])])->save();

            return true;
        });
    }

    /**
     * Mark the customer `$userId`'s receipts in review for the method `$methodId` «by hand only» (byHand()): support put
     * them on its block list.
     */
    public function byHandFor(int $methodId, int $userId): int
    {
        return $this->byHand(Payment::query()->where('payment_method_id', $methodId)->whereRelation('order', 'user_id', $userId));
    }

    /**
     * Whether the review window may still approve `$payment` now, read again under its lock in the settlement that
     * approves it (PaymentService::approve()): still in review, not marked «by hand only», its picture not sent for another
     * payment since the window's list was read (Payment::samePicture()), nor its customer put on its method's block list —
     * one blocked meanwhile is marked so here, and left for support.
     */
    public function stillSelfApproving(Payment $payment): bool
    {
        return $this->db->transaction(function () use ($payment): bool {
            $now = Payment::query()->whereKey($payment->id)->lockForUpdate()->first();
            if ($now === null || $now->status !== PaymentStatus::AwaitingReview || $now->byHandOnly() || $now->samePicture() !== null) {
                return false;
            }
            if ($this->access->blocks($now->payment_method_id, (int) $payment->order->user_id)) {
                $now->forceFill(['invoice' => [Payment::BY_HAND => true] + ($now->invoice ?? [])])->save();

                return false;
            }

            return true;
        });
    }

    /**
     * Refuse a receipt for `$payment` while another of the customer's waits for review — asked before the receipt is
     * looked at; submit() asks again as it is taken.
     *
     * @throws ReceiptInReviewException
     */
    public function allowReceipt(User $customer, Payment $payment): void
    {
        self::refuse($this->blocking($customer), $payment);
    }

    /**
     * Take the receipt for `$payment` by `$take` (PaymentService::submitReceipt() or submitUpload(), true when it took
     * it) while no other of the customer's waits for review: asked under a lock on the customer's row — taken before
     * anything is read plainly —, so of two receipts sent at once to two payments (the bot and the website, an album) the
     * second finds the first in review. Tried again on a deadlock (Ledger::ATTEMPTS), so `$take` does database work only.
     *
     * @param \Closure(): bool $take
     * @throws ReceiptInReviewException nothing taken
     * @throws ReceiptBlockedException `$take` refused it: its customer is on its method's block list (PaymentService)
     */
    public function submit(User $customer, Payment $payment, \Closure $take): bool
    {
        if (!$this->settings->oneReceiptAtATime()) {
            return $take();
        }

        return $this->db->transaction(function () use ($customer, $payment, $take): bool {
            User::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($customer->id)->lockForUpdate()->first();
            self::refuse($this->blocking($customer), $payment);

            return $take();
        }, Ledger::ATTEMPTS);
    }

    /**
     * Refuse a card payment of `$price` with `$method` that would wait for a receipt while one of the customer's is in
     * review — not a free order, nor while the shop takes card payments in support's private chat (no receipt here then).
     * `$order` is a website request's order made again with its key: its own receipt in review lets it be answered as
     * before.
     *
     * Asked without a lock, before anything is ordered: what a receipt taken at the same moment could leave — a card
     * payment waiting for its transfer while a receipt of the customer's is in review — they reach without one too, by
     * starting two card payments before sending the first receipt. The rule itself, one receipt in review, is submit()'s,
     * under the customer's lock: the second payment's receipt waits for the first's verdict either way.
     *
     * @throws ReceiptInReviewException
     */
    public function allowCard(User $customer, PaymentMethod $method, string $price, ?Order $order = null): void
    {
        if (!$this->gateways->isManual($method) || !Money::isPositive($price) || $this->settings->sendsToSupport()) {
            return;
        }
        $blocking = $this->blocking($customer);
        if ($blocking !== null && $blocking->order_id !== $order?->id) {
            throw new ReceiptInReviewException($blocking);
        }
    }

    /** The customer's payment whose receipt waits for review — the oldest —, while the shop takes one at a time; null otherwise. */
    private function blocking(User $customer): ?Payment
    {
        if (!$this->settings->oneReceiptAtATime()) {
            return null;
        }

        return Payment::query()
            ->where('status', PaymentStatus::AwaitingReview->value)
            ->whereRelation('order', 'user_id', $customer->id)
            ->oldest('receipt_at')
            ->first();
    }

    /** @throws ReceiptInReviewException `$blocking` is another payment than `$payment` */
    private static function refuse(?Payment $blocking, Payment $payment): void
    {
        if ($blocking !== null && $blocking->id !== $payment->id) {
            throw new ReceiptInReviewException($blocking);
        }
    }
}

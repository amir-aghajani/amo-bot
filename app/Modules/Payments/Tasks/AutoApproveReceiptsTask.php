<?php

declare(strict_types=1);

namespace App\Modules\Payments\Tasks;

use App\Core\Database\Unreachable;
use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Drivers\Manual\ManualGateway;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\MethodAccess;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\ReceiptsInReview;
use Illuminate\Database\Eloquent\Relations\Relation;
use Psr\Log\LoggerInterface;

/**
 * Accepts receipts nobody reviewed within their card method's review window, as support would (PaymentActions::
 * autoApprove()), oldest first, within the run's time budget. Never one only an email or a phone number vouches for
 * nor one whose picture was sent for another payment too (Payment::selfApproving()), nor one of a customer on the method's
 * block list: that one is marked «by hand only» (ReceiptsInReview::byHand()), so lifting the block later never approves
 * it unseen. A receipt, or a method, that breaks is logged and stops no other. Every minute, in every shop.
 */
final class AutoApproveReceiptsTask implements Task
{
    public function __construct(
        private readonly PaymentActions $actions,
        private readonly ReceiptsInReview $receipts,
        private readonly Budget $budget,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(): void
    {
        $until = $this->budget->deadline();
        foreach (PaymentMethod::query()->where('driver', ManualGateway::key())->get() as $method) {
            try {
                $window = ManualGateway::reviewWindow($method);
                if ($window > 0) {
                    $this->markBlocked($method);
                    $this->approve($method, $window, $until);
                }
            } catch (\Throwable $e) {
                Unreachable::rethrow($e);
                $this->logger->error('The receipts of payment method {id} could not be gone through: {message}', ['id' => $method->id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /**
     * The method's receipts blocked by any door — a merge, a restore, a block set as the receipt came — and not marked yet:
     * support's for good. One that cannot be marked is not approved while its customer is blocked, and is tried again.
     */
    private function markBlocked(PaymentMethod $method): void
    {
        foreach ($this->receipts->unmarked(MethodAccess::whereBlocked(Payment::query())->where('payment_method_id', $method->id)) as $id) {
            try {
                $this->receipts->mark($id);
            } catch (\Throwable $e) {
                Unreachable::rethrow($e);
                $this->logger->error('Payment {id} could not be marked for support alone: {message}', ['id' => $id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /**
     * Approves the method's receipts that may approve on their own and wait past its window, oldest first, until the
     * moment `$until`: each delivers its order, a call to a panel, and what is left waits for the next run.
     */
    private function approve(PaymentMethod $method, int $window, float $until): void
    {
        $due = MethodAccess::whereBlocked(Payment::whereSelfApproving(Payment::query()), not: true)
            ->where('payment_method_id', $method->id)
            ->where('status', PaymentStatus::AwaitingReview->value)
            ->where('receipt_at', '<=', now()->subMinutes($window))
            // What an approval reads: the method, and the order with what its delivery reads.
            ->with(['method', 'order' => static fn(Relation $order) => $order->with(OrderService::DELIVERY_RELATIONS)])
            ->oldest('receipt_at')
            ->get();

        foreach ($due as $payment) {
            if (microtime(true) >= $until) {
                return;
            }
            try {
                if ($this->actions->autoApprove($payment)) {
                    $this->logger->info('Payment {id} auto-approved after its {minutes}-minute review window', ['id' => $payment->id, 'minutes' => $window]);
                }
            } catch (\Throwable $e) {
                Unreachable::rethrow($e);
                $this->logger->error('Auto-approval of payment {id} failed: {message}', ['id' => $payment->id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentMethodUser;
use App\Modules\Payments\Services\PaymentMethodRules;
use App\Modules\Payments\Tasks\AutoApproveReceiptsTask;
use App\Modules\Providers\Models\Server;
use App\Modules\Users\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * A receipt in review while its customer is on its method's block list is support's to approve by hand for good: marked
 * «by hand only» when the block is set (any door through PaymentMethodRules) or when the review window's run finds it
 * blocked (a merge, a restore), it is never approved on a timer after the block is lifted; a receipt sent after the lift
 * is approved as any other. A block made while a run approves the receipts before it stops a later one in that run.
 */
final class ReceiptsByHandTest extends DatabaseTestCase
{
    private Server $server;
    private Plan $plan;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-14 10:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->reportGroup();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(['price' => '150000.00'], $this->server);
        $this->card = $this->cardMethod(autoApproveAfter: 30);
    }

    public function testABlockSetByAnAdminLeavesTheReceiptInReviewForSupportAfterTheBlockIsLifted(): void
    {
        $ali = $this->customer(['username' => 'ali']);
        $payment = $this->receipt($this->cardPayment($this->purchaseOrder($ali, $this->plan, $this->server), $this->card));
        $rules = $this->service(PaymentMethodRules::class);

        $rules->setForCustomer($ali, $this->card, $this->panelActor(), ['rule' => 'block', 'note' => 'رسید جعلی']);
        self::assertTrue($payment->refresh()->byHandOnly(), 'marked as the block is set');
        Carbon::setTestNow(now()->addMinutes(120));
        $this->service(AutoApproveReceiptsTask::class)->run();
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status);

        // Support lifts the block (a mistake, or to let them pay another way): the old receipt still waits for a person.
        $rules->setForCustomer($ali, $this->card, $this->panelActor(), ['rule' => null]);
        Carbon::setTestNow(now()->addMinute());
        $this->service(AutoApproveReceiptsTask::class)->run();
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status, 'never approved unseen');
        self::assertFalse($payment->selfApproving());

        // A receipt sent after the lift is approved on its timer as any other.
        $next = $this->receipt($this->cardPayment($this->purchaseOrder($ali, $this->plan, $this->server), $this->card));
        Carbon::setTestNow(now()->addMinutes(31));
        $this->service(AutoApproveReceiptsTask::class)->run();
        self::assertSame(PaymentStatus::Paid, $next->refresh()->status);
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status);
    }

    /** A block that came another way than an admin's change (a merge brought it, a restore): the run marks the receipt. */
    public function testABlockFromAnotherDoorIsMarkedByTheReviewWindowsRun(): void
    {
        $ali = $this->customer(['username' => 'ali']);
        $payment = $this->receipt($this->cardPayment($this->purchaseOrder($ali, $this->plan, $this->server), $this->card));
        $this->block($ali);
        self::assertFalse($payment->refresh()->byHandOnly());

        $this->service(AutoApproveReceiptsTask::class)->run();
        self::assertTrue($payment->refresh()->byHandOnly(), 'marked by the run, due or not');

        PaymentMethodUser::query()->where('user_id', $ali->id)->delete();
        Carbon::setTestNow(now()->addMinutes(120));
        $this->service(AutoApproveReceiptsTask::class)->run();
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status);
        self::assertSame(0, Payment::whereSelfApproving(Payment::query())->whereKey($payment->id)->count(), 'the SQL twin leaves it out too');
        self::assertFalse($payment->selfApproving());
    }

    /** The run reads its due receipts once and approves them one by one: one blocked while those before it are approved waits. */
    public function testABlockMadeWhileTheRunApprovesStopsALaterReceipt(): void
    {
        $first = $this->receipt($this->cardPayment($this->purchaseOrder($this->customer(['telegram_id' => 5151]), $this->plan, $this->server), $this->card));
        $bob = $this->customer(['telegram_id' => 5252]);
        Carbon::setTestNow(now()->addSecond());
        $second = $this->receipt($this->cardPayment($this->purchaseOrder($bob, $this->plan, $this->server), $this->card));
        Carbon::setTestNow(now()->addMinutes(31));

        $blocked = false;
        $this->whileListening(QueryExecuted::class, function (QueryExecuted $query) use (&$blocked, $first, $bob): void {
            // Support blocks Bob while the first receipt is being approved.
            if (!$blocked && str_starts_with($query->sql, 'update') && str_contains($query->sql, self::sqlTable('payments')) && in_array($first->id, $query->bindings, true)) {
                $blocked = true;
                $this->db()->table('payment_method_users')->insert(['bot_id' => 1, 'payment_method_id' => $this->card->id, 'user_id' => $bob->id, 'rule' => 'block', 'note' => 'رسید جعلی', 'created_by' => 'admin', 'created_at' => now(), 'updated_at' => now()]);
            }
        }, fn() => $this->service(AutoApproveReceiptsTask::class)->run());

        self::assertTrue($blocked);
        self::assertSame(PaymentStatus::Paid, $first->refresh()->status);
        self::assertSame(PaymentStatus::AwaitingReview, $second->refresh()->status, 'left for support');
        self::assertTrue($second->byHandOnly());
    }

    private function block(User $customer): void
    {
        PaymentMethodUser::query()->create(['payment_method_id' => $this->card->id, 'user_id' => $customer->id, 'rule' => MethodRule::Block, 'note' => 'رسید جعلی', 'created_by' => 'admin']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Scheduler;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Tasks\AutoApproveReceiptsTask;
use App\Modules\Providers\Models\Server;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * The review window: a bot receipt nobody reviewed in time is approved by the timer (no reviewer's name), delivered and the
 * customer told; a receipt whose order was paid otherwise or closed is left to support; one failure holds up no other.
 */
final class AutoApproveReceiptsTest extends DatabaseTestCase
{
    private User $customer;
    private Plan $plan;
    private Server $server;
    private PaymentMethod $timed;
    private PaymentMethod $manualOnly;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutQr();
        $this->telegram();

        $this->server = $this->sellingServer();
        $this->plan = $this->plan(on: $this->server);
        $this->customer = $this->customer();

        $this->timed = $this->cardMethod(autoApproveAfter: 30);
        $this->manualOnly = $this->cardMethod('کارت به کارت (ملی)', 0, ['config' => ['card_number' => '5892101012345670']]);
    }

    public function testTheTimerLooksEveryMinuteInEveryShop(): void
    {
        self::assertSame(
            ['task' => AutoApproveReceiptsTask::class, 'key' => 'auto_approve_receipts', 'interval' => 60, 'start' => 0, 'eachBot' => true],
            $this->service(Scheduler::class)->tasks()[AutoApproveReceiptsTask::class],
        );
    }

    public function testAReceiptIsAcceptedOnceItsWindowPassesAndTheCustomerGetsTheSubscription(): void
    {
        $payment = $this->receiptOn($this->timed);
        $sent = now();

        $this->task()->run();
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status, 'not yet: the window is 30 minutes');
        self::assertSame([], $this->telegram()->calls());

        Carbon::setTestNow($sent->copy()->addMinutes(30)->subSecond());
        $this->task()->run();
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status, 'still inside the window, to its last second');

        Carbon::setTestNow($sent->copy()->addMinutes(30));
        $this->task()->run();

        $payment->refresh();
        self::assertSame(PaymentStatus::Paid, $payment->status);
        self::assertNull($payment->reviewer, 'nobody reviewed it by hand');
        self::assertTrue($payment->wasAutoApproved());
        self::assertSame(OrderStatus::Fulfilled, $payment->order->status);
        self::assertCount(1, FakeProvider::$created, 'the client was created on the panel');
        $service = $payment->order->subscription ?? self::fail('nothing delivered');
        self::assertSame([self::text(BotText::PaySuccess, $this->service(ServiceCard::class)->values($service))], $this->telegram()->sentTo(self::TELEGRAM_ID), 'the service, as support approving it would deliver it');
        self::assertSame(self::RECEIPT_MESSAGE, $this->telegram()->replyTarget(0), 'as a reply to the receipt');

        $this->task()->run();
        self::assertCount(1, $this->telegram()->calls(), 'settled payments are not touched again');
    }

    public function testMethodsWithoutAWindowWaitForAnAdmin(): void
    {
        $payment = $this->receiptOn($this->manualOnly);

        Carbon::setTestNow(now()->addDays(3));
        $this->task()->run();

        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status);
        self::assertSame([], $this->telegram()->calls());
    }

    public function testAReceiptForAnOrderPaidAnotherWayIsLeftToTheAdmin(): void
    {
        $payment = $this->receiptOn($this->timed);
        // The customer paid the same order again, and that one settled first.
        $this->service(OrderService::class)->markPaid($payment->order);

        Carbon::setTestNow(now()->addHours(2));
        $this->task()->run();

        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status, 'nothing to accept it against');
        self::assertSame([], $this->telegram()->calls());
    }

    public function testAReceiptWhoseOrderClosedAsTheTimerReachedItIsLeftToSupport(): void
    {
        $payment = $this->receiptOn($this->timed);
        Carbon::setTestNow(now()->addHours(2));
        $logs = $this->logs();

        $this->whileTheOrderClosesOnceRead(fn() => $this->task()->run());

        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status, 'the approval unwound: the receipt is support\'s');
        self::assertSame([], FakeProvider::$created);
        self::assertSame([], $this->telegram()->calls());
        self::assertFalse($logs->hasErrorRecords(), 'a decision that lost is no failure');
    }

    public function testAReceiptSupportRefusedAsTheTimerReachedItStaysRefused(): void
    {
        $payment = $this->receiptOn($this->timed);
        Carbon::setTestNow(now()->addHours(2));
        // The timer read it in review; support refused it before the timer's turn came (a delivery before it was slow).
        $read = Payment::query()->with(['method', 'order'])->findOrFail($payment->id);
        $this->service(PaymentActions::class)->reject($payment, $this->panelActor(), 'رسید جعلی است');
        $told = $this->telegram()->sentTo(self::TELEGRAM_ID);

        self::assertFalse($this->service(PaymentActions::class)->autoApprove($read));

        self::assertSame([PaymentStatus::Failed, 'رسید جعلی است'], [$payment->refresh()->status, $payment->note]);
        self::assertSame(OrderStatus::Pending, $payment->order->status);
        self::assertSame([], FakeProvider::$created, 'nothing delivered for a refused receipt');
        self::assertSame($told, $this->telegram()->sentTo(self::TELEGRAM_ID), 'the customer heard the refusal alone');
    }

    /** Approved by hand — or by another run — between the timer's reading and its turn: one delivery, one message. */
    public function testAReceiptApprovedAsTheTimerReachedItIsDeliveredAndToldOnce(): void
    {
        $payment = $this->receiptOn($this->timed);
        Carbon::setTestNow(now()->addHours(2));
        $read = Payment::query()->with(['method', 'order'])->findOrFail($payment->id);
        $this->service(PaymentActions::class)->approve($payment, $this->panelActor());
        $told = $this->telegram()->sentTo(self::TELEGRAM_ID);

        self::assertFalse($this->service(PaymentActions::class)->autoApprove($read));
        $this->task()->run();

        self::assertSame([PaymentStatus::Paid, 'root'], [$payment->refresh()->status, $payment->reviewer], "support's decision stands, under their name");
        self::assertCount(1, FakeProvider::$created, 'delivered once');
        self::assertSame($told, $this->telegram()->sentTo(self::TELEGRAM_ID), 'told once');
    }

    /** The scheduler runs the timer shop by shop: a run approves its own shop's receipts, by that shop's methods' windows. */
    public function testARunIsItsOwnShopsAlone(): void
    {
        $mine = $this->receiptOn($this->timed);
        $bot = $this->agentBot(traffic: 100);
        $theirs = CurrentBot::run($bot, fn(): Payment => $this->receipt($this->cardPayment($this->topUpOrder($this->customer(['telegram_id' => 7100]), '50000.00'), $this->cardMethod(autoApproveAfter: 60))));
        $status = static fn(): PaymentStatus => CurrentBot::run($bot, static fn(): PaymentStatus => $theirs->refresh()->status);

        Carbon::setTestNow(now()->addMinutes(60)->subSecond());
        $this->task()->run();
        CurrentBot::run($bot, fn() => $this->task()->run());
        self::assertSame([PaymentStatus::Paid, PaymentStatus::AwaitingReview], [$mine->refresh()->status, $status()], "the main shop's window is over, the agent's is not");

        Carbon::setTestNow(now()->addSecond());
        $this->task()->run();
        self::assertSame(PaymentStatus::AwaitingReview, $status(), "the main shop's run approves none of the agent's");
        CurrentBot::run($bot, fn() => $this->task()->run());
        self::assertSame(PaymentStatus::Paid, $status());
    }

    public function testTheCustomerIsToldWhenFulfilmentFailsAfterAutoApproval(): void
    {
        $payment = $this->receiptOn($this->timed);
        $this->server->forceFill(['is_active' => false])->save(); // no server can take the client any more

        Carbon::setTestNow(now()->addHours(1));
        $this->task()->run();

        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status, 'the money is accepted');
        self::assertSame(OrderStatus::Failed, $payment->order->status);
        self::assertSame([self::text(BotText::PayProvisionFailed)], $this->telegram()->sentTo(self::TELEGRAM_ID));
    }

    public function testAnApprovalThatBreaksIsLoggedAndTheOthersStillGo(): void
    {
        // A traffic order of a customer on an agency level whose shop was never opened: its delivery has nothing to add
        // the traffic to — a fault in the shop itself.
        $broken = $this->service(OrderService::class)->openTraffic($this->customer(['telegram_id' => 7007, 'agency_level_id' => $this->agencyLevel()->id]), 20);
        $first = $this->receipt($this->cardPayment($broken, $this->timed));
        Carbon::setTestNow(now()->addMinute());
        $second = $this->receiptOn($this->timed);
        $logs = $this->logs();

        Carbon::setTestNow(now()->addHour());
        $this->task()->run();

        self::assertTrue($logs->hasErrorThatContains("Auto-approval of payment {$first->id} failed"));
        self::assertSame([OrderStatus::Failed, OrderService::DELIVERY_BROKEN], [$broken->refresh()->status, $broken->notes]);
        self::assertSame(OrderStatus::Fulfilled, $second->refresh()->order->status, 'the next receipt was still accepted');
    }

    public function testARunOutOfTimeLeavesTheRestToTheNext(): void
    {
        $payment = $this->receiptOn($this->timed);
        Carbon::setTestNow(now()->addHour());
        $budget = $this->service(Budget::class);

        $budget->turn(0.0);
        $this->task()->run();
        self::assertSame(PaymentStatus::AwaitingReview, $payment->refresh()->status);

        $budget->turn(null);
        $this->task()->run();
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
    }

    /** A purchase paid with the method, its receipt just sent. */
    private function receiptOn(PaymentMethod $method): Payment
    {
        $order = $this->service(OrderService::class)->openPurchase($this->customer, $this->plan, $this->server);
        $payment = $this->receipt($this->cardPayment($order, $method));

        self::assertSame(PaymentStatus::AwaitingReview, $payment->status);
        self::assertNotNull($payment->receipt_at);

        return $payment;
    }

    private function task(): AutoApproveReceiptsTask
    {
        return $this->service(AutoApproveReceiptsTask::class);
    }
}

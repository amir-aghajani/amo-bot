<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\ChangeFeed;
use App\Core\Database\Transitions;
use App\Core\Scheduling\Scheduler;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Tasks\ResumeDeliveriesTask;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\FakeTelegram;

/**
 * Resuming deliveries a dead process left: stale paid orders are delivered as a retry would and the customer told only on
 * success; failed or possibly-still-running deliveries are left alone, one failure holds up no other, and the run stops at
 * its time budget.
 */
final class ResumeDeliveriesTest extends DatabaseTestCase
{
    private User $customer;
    private Server $server;
    private Plan $plan;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-06 10:00:00');
        $this->withoutQr();
        $this->telegram();
        $this->server = $this->sellingServer();
        $this->plan = $this->plan(['price' => '50000.00'], $this->server);
        $this->customer = $this->customer(['username' => 'ali']);
        $this->card = $this->cardMethod();
    }

    public function testTheTaskLooksEveryMinuteInEveryShop(): void
    {
        self::assertSame(
            ['task' => ResumeDeliveriesTask::class, 'key' => 'resume_deliveries', 'interval' => 60, 'start' => 0, 'eachBot' => true],
            $this->service(Scheduler::class)->tasks()[ResumeDeliveriesTask::class],
        );
    }

    public function testAPaidOrderNobodyDeliveredIsDeliveredOnceItIsStaleAndTheCustomerHearsIt(): void
    {
        $purchase = $this->paidOrder($this->purchaseOrder($this->customer, $this->plan, $this->server, ['status' => OrderStatus::Paid]));
        $topUp = $this->paidOrder($this->topUpOrder($this->customer, '20000.00', ['status' => OrderStatus::Paid]));

        $this->runAfter(OrderService::STALE_PAID_MINUTES - 1);
        self::assertSame([OrderStatus::Paid, OrderStatus::Paid], [$purchase->refresh()->status, $topUp->refresh()->status], 'its delivery may still be on its way');
        self::assertSame([], $this->telegram()->calls());

        $this->runAfter(OrderService::STALE_PAID_MINUTES);
        self::assertSame([OrderStatus::Fulfilled, OrderStatus::Fulfilled], [$purchase->refresh()->status, $topUp->refresh()->status]);
        self::assertCount(1, FakeProvider::$created, 'the client was made on the panel');
        self::assertSame('20000.00', $this->customer->balance(), 'the wallet charged');
        $service = $purchase->subscription ?? self::fail('nothing delivered');
        self::assertSame([
            self::text(BotText::PaySuccess, $this->service(ServiceCard::class)->values($service)),
            self::text(BotText::WalletCharged, ['balance' => Messages::balance('20000.00')]),
        ], $this->telegram()->sentTo(self::TELEGRAM_ID), 'what each brought, as its own delivery would have said it');
        self::assertSame(self::RECEIPT_MESSAGE, $this->telegram()->replyTarget(0), 'as a reply to the receipt');

        $this->telegram()->reset();
        $this->runAfter(OrderService::STALE_PAID_MINUTES * 3);
        self::assertSame([], $this->telegram()->calls(), 'delivered once');
        self::assertCount(1, FakeProvider::$created);
    }

    /** Several at once, each of a service of its own: what a delivery reads is read with the list, or the run stops there. */
    public function testSeveralOrdersOfServicesAreResumedInOneRun(): void
    {
        $this->extrasOnSale();
        $orders = [];
        foreach ([OrderType::Renewal, OrderType::Renewal, OrderType::ExtraTraffic, OrderType::ExtraTraffic, OrderType::ExtraTime, OrderType::ExtraTime] as $i => $type) {
            $service = $this->mirrored($this->subscription($this->customer, $this->plan, $this->server, "ali_{$i}"));
            $orders[] = $this->paidOrder(Order::query()->create(['user_id' => $this->customer->id, 'type' => $type, 'status' => OrderStatus::Paid, 'plan_id' => $this->plan->id, 'subscription_id' => $service->id, 'amount' => '1000']
                + match ($type) {
                    OrderType::ExtraTraffic => ['traffic_bytes' => 1 << 30],
                    OrderType::ExtraTime => ['days' => 5],
                    default => [],
                }));
        }

        $this->runAfter(OrderService::STALE_PAID_MINUTES);

        foreach ($orders as $order) {
            self::assertSame([OrderStatus::Fulfilled, null], [$order->refresh()->status, $order->diagnosis], $order->type->value);
        }
    }

    public function testAClaimGoneQuietIsTakenOverAndOneStillWorkedOnIsLeftAlone(): void
    {
        $order = $this->paidOrder($this->purchaseOrder($this->customer, $this->plan, $this->server, ['status' => OrderStatus::Processing]));

        $this->runAfter(OrderService::STALE_PROCESSING_MINUTES - 1);
        self::assertSame(OrderStatus::Processing, $order->refresh()->status, 'another process may be delivering it this moment');
        self::assertSame([], FakeProvider::$created);

        $this->runAfter(OrderService::STALE_PROCESSING_MINUTES);
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, 'the process holding it died');
        self::assertCount(1, FakeProvider::$created);
    }

    public function testADeliveryAtWorkOnTheSlowestPanelShowsItIsAliveSoItIsNeverTakenOver(): void
    {
        $this->server->forceFill(['meta' => ['timeout' => PanelConnection::MAX_TIMEOUT] + (array) $this->server->meta])->save();
        self::assertGreaterThanOrEqual(ProvisioningService::holdSeconds($this->server), OrderService::STALE_PROCESSING_MINUTES * 60, 'as long as one call to that panel may take');
        $purchase = $this->paidOrder($this->purchaseOrder($this->customer, $this->plan, $this->server, ['status' => OrderStatus::Paid]));
        $service = $this->mirrored($this->subscription($this->customer, $this->plan, $this->server, 'ali_renewed'));
        $renewal = $this->paidOrder(Order::query()->create(['user_id' => $this->customer->id, 'type' => OrderType::Renewal, 'status' => OrderStatus::Paid, 'plan_id' => $this->plan->id, 'subscription_id' => $service->id, 'amount' => $this->plan->price]));
        $feed = $this->service(ChangeFeed::class);

        foreach ([$purchase, $renewal] as $order) {
            $seen = [];
            // Each call takes nearly the whole window, so the delivery as a whole outlasts it.
            FakeProvider::$onCall = static function () use ($order, $feed, &$seen): void {
                Carbon::setTestNow(now()->addMinutes(OrderService::STALE_PROCESSING_MINUTES - 1));
                $seen[] = [Order::stale()->whereKey($order->id)->exists(), $feed->versions()['orders'] ?? 0];
            };
            self::assertTrue($this->service(OrderService::class)->deliver($order));

            self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, "{$order->type->value}: delivered by the process that began it");
            self::assertGreaterThanOrEqual(2, count($seen), 'several calls in a row');
            self::assertSame([false], array_values(array_unique(array_column($seen, 0))), 'never stale while its calls go on: no second process takes it over');
            self::assertCount(1, array_unique(array_column($seen, 1)), 'showing it is alive is no news for the panels');
        }
        self::assertCount(1, FakeProvider::$created);

        $paid = $this->paidOrder($this->topUpOrder($this->customer, '20000.00', ['status' => OrderStatus::Paid]));
        Carbon::setTestNow(now()->addMinutes(OrderService::STALE_PAID_MINUTES));
        self::assertTrue(OrderService::isStale($paid), 'one nobody began delivering waits no longer than before');
    }

    public function testADeliveryThatWentQuietPastTheWindowStopsOnceAnotherTookItOver(): void
    {
        // This process stalls past the window at its first call, and the order is claimed again meanwhile: by a process
        // still at work on it, then by one that delivers it there and then (the task's resume).
        foreach (['at work' => false, 'delivered' => true] as $case => $delivers) {
            $order = $this->paidOrder($this->purchaseOrder($this->customer, $this->plan, $this->server, ['status' => OrderStatus::Paid]));
            $stalled = false;
            FakeProvider::$onCall = function () use ($order, $delivers, &$stalled): void {
                if ($stalled) {
                    return;
                }
                $stalled = true;
                Carbon::setTestNow(now()->addMinutes(OrderService::STALE_PROCESSING_MINUTES));
                $other = Order::query()->with(OrderService::DELIVERY_RELATIONS)->findOrFail($order->id);
                self::assertTrue($delivers
                    ? $this->service(OrderService::class)->resume($other)
                    : Transitions::reclaim($other, 'status', OrderStatus::Processing, OrderService::STALE_PROCESSING_MINUTES * 60));
            };
            $created = count(FakeProvider::$created);

            self::assertFalse($this->service(OrderService::class)->deliver($order), "{$case}: another process has it");

            self::assertSame($delivers ? OrderStatus::Fulfilled : OrderStatus::Processing, $order->refresh()->status, "{$case}: the other's to fulfil or fail, never failed by this one");
            self::assertCount($created + ($delivers ? 1 : 0), FakeProvider::$created, "{$case}: this one stopped before its own client");
        }
        self::assertSame(1, Subscription::query()->count());
    }

    public function testADeliveryIsItsOwnWhicheverMomentTheSecondTurns(): void
    {
        // Twenty deliveries on a clock that goes on by a twentieth of a second at each look, each begun at another part of
        // the second its order was paid in: at one of them the second turns as the order is claimed.
        $start = now()->startOfSecond();
        for ($part = 0; $part < 20; $part++) {
            Carbon::setTestNow($start);
            $order = $this->paidOrder($this->purchaseOrder($this->customer, $this->plan, $this->server, ['status' => OrderStatus::Paid]));
            $looks = $part;
            Carbon::setTestNow(static function () use ($start, &$looks): Carbon {
                return $start->copy()->addMilliseconds(50 * $looks++);
            });

            self::assertTrue($this->service(OrderService::class)->deliver($order), "begun at {$part}/20 of the second");
            self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status);
        }
        self::assertCount(20, FakeProvider::$created);
    }

    public function testAFailedDeliveryWaitsForSupport(): void
    {
        $order = $this->paidOrder($this->purchaseOrder($this->customer, $this->plan, $this->server, ['status' => OrderStatus::Failed, 'notes' => 'پنل جواب نداد.']));

        $this->runAfter(24 * 60);

        self::assertSame([OrderStatus::Failed, 'پنل جواب نداد.'], [$order->refresh()->status, $order->notes]);
        self::assertSame([], FakeProvider::$created);
        self::assertSame([], $this->telegram()->calls());
    }

    public function testAnOrderThatFailedAfterItWasReadIsNotTakenUp(): void
    {
        $read = $this->paidOrder($this->purchaseOrder($this->customer, $this->plan, $this->server, ['status' => OrderStatus::Paid]));
        Carbon::setTestNow(now()->addMinutes(OrderService::STALE_PAID_MINUTES));
        // Read as paid and stale; another process (support's retry) took it and failed it before this one claimed it.
        Order::query()->whereKey($read->id)->update(['status' => OrderStatus::Failed->value]);

        self::assertFalse($this->service(OrderService::class)->resume($read));
        self::assertSame(OrderStatus::Failed, $read->refresh()->status);
        self::assertSame([], FakeProvider::$created);
    }

    public function testAnOrderWithoutItsTimeIsNeverTakenUp(): void
    {
        $order = $this->paidOrder($this->purchaseOrder($this->customer, $this->plan, $this->server, ['status' => OrderStatus::Paid]));
        // Written outside AmoBot without its time: nothing says its process died.
        Order::query()->whereKey($order->id)->update(['updated_at' => null]);

        $this->runAfter(OrderService::STALE_PAID_MINUTES * 3);
        self::assertSame(OrderStatus::Paid, $order->refresh()->status);
        self::assertFalse(OrderService::isStale($order), 'the same rule for the one order');
        self::assertSame([], FakeProvider::$created);
    }

    public function testAResumedDeliveryThatFailsIsLeftToSupportAndTheCustomerHearsNothing(): void
    {
        $order = $this->paidOrder($this->purchaseOrder($this->customer, $this->plan, $this->server, ['status' => OrderStatus::Paid]));
        $this->server->forceFill(['is_active' => false])->save();

        $this->runAfter(OrderService::STALE_PAID_MINUTES);
        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        self::assertNotNull($order->notes, 'support reads why');
        self::assertSame([], $this->telegram()->sentTo(self::TELEGRAM_ID), 'told only when it worked');

        $this->server->forceFill(['is_active' => true])->save();
        $this->runAfter(OrderService::STALE_PAID_MINUTES * 3);
        self::assertSame(OrderStatus::Failed, $order->refresh()->status, 'a failure is never taken up again');
    }

    public function testAnOrderThatBreaksHoldsUpNoneOfTheOthers(): void
    {
        // An agent's traffic for a bot they do not have: a fault in the shop itself, the order fails with the general reason.
        $broken = $this->paidOrder($this->topUpOrder($this->customer, '30000.00', ['type' => OrderType::Traffic, 'status' => OrderStatus::Paid, 'traffic_bytes' => 1]));
        $topUp = $this->paidOrder($this->topUpOrder($this->customer, '20000.00', ['status' => OrderStatus::Paid]));
        $logs = $this->logs();

        $this->runAfter(OrderService::STALE_PAID_MINUTES);

        self::assertSame([OrderStatus::Failed, OrderService::DELIVERY_BROKEN], [$broken->refresh()->status, $broken->notes]);
        self::assertTrue($logs->hasErrorThatContains('Resuming the delivery of order'), 'the fault is the log\'s');
        self::assertSame(OrderStatus::Fulfilled, $topUp->refresh()->status);
    }

    public function testTheRunStopsAtItsShareOfTime(): void
    {
        $order = $this->paidOrder($this->topUpOrder($this->customer, '20000.00', ['status' => OrderStatus::Paid]));
        Carbon::setTestNow(now()->addMinutes(OrderService::STALE_PAID_MINUTES));

        $this->withTheTurnOver($this->service(ResumeDeliveriesTask::class)->run(...));

        self::assertSame(OrderStatus::Paid, $order->refresh()->status, 'left for the next run');
    }

    public function testEachShopResumesItsOwn(): void
    {
        $bot = $this->agentBot();
        $order = CurrentBot::run($bot, fn(): Order => $this->paidOrder($this->topUpOrder($this->customer(['telegram_id' => 31]), '20000.00', ['status' => OrderStatus::Paid]), $this->cardMethod()));
        Carbon::setTestNow(now()->addMinutes(OrderService::STALE_PAID_MINUTES));

        $this->service(ResumeDeliveriesTask::class)->run();
        self::assertSame(OrderStatus::Paid, $order->refresh()->status, "the main bot's run is the main bot's shop");

        CurrentBot::run($bot, fn() => $this->service(ResumeDeliveriesTask::class)->run());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status);
        self::assertSame(FakeTelegram::AGENT_TOKEN, $this->telegram()->tokenOf(0), "the customer hears it from the agent's bot");
    }

    /** The order paid by a card whose receipt was approved — and then the process delivering it died. */
    private function paidOrder(Order $order, ?PaymentMethod $method = null): Order
    {
        $this->cardPayment($order, $method ?? $this->card, [
            'status' => PaymentStatus::Paid,
            'paid_at' => now(),
            'receipt_file_id' => 'receipt-1',
            'receipt_message_id' => self::RECEIPT_MESSAGE,
            'receipt_at' => now(),
        ]);

        return $order;
    }

    /** The task, `$minutes` after the orders were last touched (the test's start). */
    private function runAfter(int $minutes): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-06 10:00:00')->addMinutes($minutes));
        $this->service(ResumeDeliveriesTask::class)->run();
    }
}

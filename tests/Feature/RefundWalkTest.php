<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Modules\Agency\Models\TrafficTransaction;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Subscriptions\Tasks\NextPeriodTask;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * The prorated refund's walk (RefundQuotes): each counted order worth what is left of what it delivered itself — the time
 * and traffic used taken from the counted orders oldest first and from what came free last —, so free days and traffic
 * never turn into money, cheap extras never bring back a purchase used up, and a plan changed after the sale changes
 * nothing; a move or a renewed period begun keeps the count's whole (`prior_used_bytes`); orders count only since the
 * service last changed hands (`owner_since`); an ended service gives nothing; and in an agent's shop the traffic left of
 * the counted orders goes back to the agent's pool. The scenarios are the V8 review's probes, with the numbers the walk
 * gives.
 */
final class RefundWalkTest extends HttpTestCase
{
    private User $ali;
    private Server $server;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->fakePanel();
        $this->telegram();
        $this->withoutQr();
        $this->loginAsAdmin();

        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali_r']);
        $this->server = $this->sellingServer();
        // 120,000 Toman for 30 days and 30 GB.
        $this->plan = $this->plan([], $this->server);
    }

    public function testADeliveryKeepsWhatItDeliveredWhateverThePlanSaysSince(): void
    {
        $order = $this->buy($this->ali, $this->plan, $this->server);
        self::assertSame([30 * Traffic::GIGABYTE, 720], [$order->refresh()->delivered_bytes, $order->delivered_hours], 'a purchase keeps its package as delivered');
        $service = $order->subscription ?? self::fail('No service delivered.');
        $renewal = $this->renewBy($service, RenewalMethod::Extend);
        self::assertSame([30 * Traffic::GIGABYTE, 720], [$renewal->delivered_bytes, $renewal->delivered_hours], 'so does a renewal');

        // V8 T1: 30 GB sold, 3 used on day 1, then the plan raised to 60 GB (and 60 days).
        $sold = $this->running('ali_2');
        $this->sold($sold);
        // One delivered before 0.11.1 kept what it delivered.
        $old = $this->running('ali_3');
        $this->sold($old, ['delivered_bytes' => null, 'delivered_hours' => null]);
        $this->day(1, $sold, usedGb: 3);
        $this->used($old, 3);
        self::assertSame([['108000.00', 0.9], ['108000.00', 0.9]], [$this->amountAndFraction($sold), $this->amountAndFraction($old)]);

        $this->plan->forceFill(['traffic_gb' => 60, 'duration_hours' => 1440])->save();
        self::assertSame(['108000.00', 0.9], $this->amountAndFraction($sold), 'before: 54,000 — the 60 GB the plan says now');
        // An order whose delivery nothing kept reads its plan as it is now: its period holds less than its orders delivered,
        // so nothing of it is taken as left — never more money for what is not known (the 0.11.1 upgrade fills in what the
        // orders before it delivered: RefundGuardsTest).
        self::assertSame(['0.00', 0.0, 'unknown_usage'], [...$this->amountAndFraction($old), $this->quote($old)['reason']], 'before: 54,000');
    }

    public function testAQueuedPeriodBegunKeepsTheCountsWholeAndALoweredPlanChangesNothing(): void
    {
        // V8 T2.
        $service = $this->running();
        $this->sold($service);
        $this->day(20, $service, usedGb: 10);
        $this->renewBy($service, RenewalMethod::Extend);
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $this->day(31, $service, usedGb: 10);
        $this->service(NextPeriodTask::class)->run();
        self::assertSame([30 * Traffic::GIGABYTE, 0, 30 * Traffic::GIGABYTE], [$service->refresh()->traffic_limit_bytes, $service->usedBytes(), $service->prior_used_bytes], 'the panel counts afresh from the 30 GB queued; the 30 used or lost before are kept on the row');
        $this->day(35, $service, usedGb: 6);

        self::assertSame(['96000.00', 0.4, 0.4], [...$this->amountAndFraction($service), $this->quote($service)['traffic_left']], 'the renewal\'s 24 GB of 30; the purchase\'s traffic gone with its period');
        $this->plan->forceFill(['traffic_gb' => 10])->save();
        self::assertSame(['96000.00', 0.4], [$this->quote($service)['amount'], $this->quote($service)['fraction']], 'before: 192,000 — the plan lowered to 10 GB after both were delivered');
        $this->botSettings('refunds', ['refund_basis' => 'both']);
        self::assertSame('96000.00', $this->quote($service)['amount'], 'the renewal\'s 25 days of 30 and 24 GB of 30: the less (before: 100,000)');
    }

    public function testFreeTrafficIsUsedLastAndAMoveChangesNothing(): void
    {
        // V8 T3: 30 GB paid and 30 GB support gave free, 50 used, then a move.
        $target = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $target);
        $service = $this->running();
        $this->sold($service);
        $this->day(1, $service, usedGb: 0);
        self::assertSame(200, $this->postJson("/api/admin/subscriptions/{$service->id}/extend", ['days' => 0, 'traffic_gb' => 30, 'notify' => false])->getStatusCode());
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $this->day(5, $service->refresh(), usedGb: 20);
        self::assertSame(['40000.00', 0.3333], $this->amountAndFraction($service), '40 GB left: the free 30 first, then 10 of the paid 30');
        $this->day(5, $service, usedGb: 50);
        $before = $this->quote($service);
        self::assertSame(['0.00', 0.0, 'used_up'], [$before['amount'], $before['traffic_left'], $before['reason']], 'the paid 30 GB used, 10 of the free left (before: 20,000)');

        $this->service(SubscriptionActions::class)->move($service->refresh(), $this->panelActor(), $target->id, false);
        $service->refresh();
        self::assertSame([10 * Traffic::GIGABYTE, 0, 50 * Traffic::GIGABYTE], [$service->traffic_limit_bytes, $service->usedBytes(), $service->prior_used_bytes]);
        $after = $this->quote($service);
        self::assertSame(['0.00', 'used_up'], [$after['amount'], $after['reason']], 'the move keeps the count\'s 60 GB whole (before: 40,000)');
    }

    public function testAPlainMoveThenExtraTraffic(): void
    {
        // V8 P10.
        $this->extrasOnSale();
        $target = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $target);
        $service = $this->running();
        $this->sold($service);
        $this->day(5, $service, usedGb: 20);
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        self::assertSame('40000.00', $this->quote($service)['amount']);

        $this->service(SubscriptionActions::class)->move($service->refresh(), $this->panelActor(), $target->id, false);
        self::assertSame('40000.00', $this->quote($service)['amount']);

        $this->paidExtra($service->refresh(), ExtraKind::Traffic, 10, '20000');
        self::assertSame([20 * Traffic::GIGABYTE, 0], [$service->refresh()->traffic_limit_bytes, $service->usedBytes()]);
        self::assertSame(['140000.00', '60000.00'], [$this->quote($service)['paid'], $this->quote($service)['amount']], 'the extra whole (20,000), the purchase\'s 10 GB of 30 (40,000) — before: 70,000');
    }

    public function testCheapExtrasNeverBringBackAPurchaseUsedUp(): void
    {
        // V8 T4: the purchase's 27 GB of 30 used on day 3; extra GB at 2,000 each, then the delete asked for.
        $this->extrasOnSale();
        $service = $this->running();
        $this->sold($service);
        $this->day(3, $service, usedGb: 27);
        self::assertSame('12000.00', $this->quote($service)['amount']);

        $bought = [[30], [100], [100, 40]];
        $expected = [['180000.00', '72000.00'], ['380000.00', '272000.00'], ['660000.00', '552000.00']];
        foreach ($bought as $round => $amounts) {
            foreach ($amounts as $gb) {
                $this->paidExtra($service->refresh(), ExtraKind::Traffic, $gb, (string) ($gb * 2000));
            }
            $quote = $this->quote($service);
            self::assertSame($expected[$round], [$quote['paid'], $quote['amount']]);
            self::assertSame(108000.0, (float) $quote['paid'] - (float) $quote['amount'], 'the customer pays for the 27 GB used, whatever they buy after (before: 81,000, 64,125, 66,000)');
        }
    }

    public function testFreeDaysNeverTurnIntoMoney(): void
    {
        // V8 T8: 30 days paid, 30 more given free on day 1.
        $service = $this->running();
        $this->sold($service);
        $this->day(1, $service, usedGb: 1);
        self::assertSame('116000.00', $this->quote($service)['amount']);
        $this->service(SubscriptionActions::class)->extend($service->refresh(), $this->panelActor(), ['days' => 30, 'traffic_gb' => 0, 'notify' => false]);

        $this->day(29, $service->refresh(), usedGb: 3);
        $quote = $this->quote($service);
        self::assertSame(['4000.00', 0.0333, 0.9, 0.0333], [$quote['amount'], $quote['time_left'], $quote['traffic_left'], $quote['fraction']], 'one paid day of 30 left, the free 30 used last (before: 62,000)');

        $this->day(31, $service, usedGb: 3);
        $quote = $this->quote($service);
        self::assertSame(['0.00', 'used_up', SubscriptionStatus::Active], [$quote['amount'], $quote['reason'], $service->status], 'every paid day used; it runs on the free ones');
    }

    public function testAnEndedServiceGivesNothingBackUnderAnyRule(): void
    {
        // V8 T6.
        $expired = $this->running('ali_1', null, ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDays(60), 'starts_at' => now()->subDays(90)]);
        $this->sold($expired, overrides: ['fulfilled_at' => now()->subDays(90), 'created_at' => now()->subDays(90)]);
        $this->used($expired, 3);
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $quote = $this->quote($expired);
        self::assertSame(['120000.00', '0.00', 0.0, 'ended'], [$quote['paid'], $quote['amount'], $quote['fraction'], $quote['reason']], 'its time passed 60 days ago, 27 GB unused (before: 108,000)');

        $depleted = $this->running('ali_2');
        $this->sold($depleted);
        $this->day(1, $depleted, usedGb: 30);
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        self::assertSame(['0.00', 'ended'], [$this->quote($depleted)['amount'], $this->quote($depleted)['reason']], 'its traffic used up on day 1, 29 days to run (before: 116,000)');
    }

    public function testOrdersCountOnlySinceTheServiceLastChangedHands(): void
    {
        // V8 T7b: Ali buys, hands it to Sara, who renews; she hands it back.
        $service = $this->running();
        $this->sold($service);
        $this->day(1, $service, usedGb: 0);
        $sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        $transfers = $this->service(ServiceTransfers::class);
        $transfers->transfer($service->refresh(), $sara, $this->panelActor());
        self::assertEquals(now(), $service->refresh()->owner_since);
        $renewal = $this->renewBy($service, RenewalMethod::Extend);
        self::assertSame(['120000.00', [$renewal->id]], [$this->quote($service)['paid'], array_column($this->quote($service)['orders'], 'id')], 'Sara\'s own renewal, not Ali\'s purchase');

        $transfers->transfer($service->refresh(), $this->ali, $this->panelActor());
        $this->day(25, $service->refresh(), usedGb: 5);
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        $quote = $this->quote($service);
        self::assertSame(['0.00', [], 'nothing_paid'], [$quote['paid'], $quote['orders'], $quote['reason']], 'back with Ali, his purchase is from before it changed hands (before: 70,000)');
    }

    public function testAnOrderNotCountedIsUsedLastLikeAGift(): void
    {
        // V8 T7: handed over by changing the row alone — nothing says when —, the other customer's renewal is not counted.
        $service = $this->running();
        $purchase = $this->sold($service);
        $this->day(1, $service, usedGb: 0);
        $sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        $service->forceFill(['user_id' => $sara->id])->save();
        $this->renewBy($service->refresh(), RenewalMethod::Extend);
        $service->refresh()->forceFill(['user_id' => $this->ali->id])->save();
        $this->day(25, $service->refresh(), usedGb: 5);
        $this->botSettings('refunds', ['refund_basis' => 'time']);

        $quote = $this->quote($service);
        self::assertSame(['120000.00', '20000.00', [$purchase->id]], [$quote['paid'], $quote['amount'], array_column($quote['orders'], 'id')], 'Ali\'s purchase: 5 of its 30 days left, Sara\'s 30 used last (before: 70,000)');
    }

    public function testBothResetsAtDifferentOrders(): void
    {
        // V8 P9: purchase on day 0, a reset renewal on day 10 (10 GB used), the other reset on day 20, the quote on day 25.
        $expected = [
            'reset_traffic then reset_time' => ['both' => ['240000.00', '100000.00'], 'time' => ['120000.00', '100000.00'], 'traffic' => ['240000.00', '148000.00']],
            'reset_time then reset_traffic' => ['both' => ['240000.00', '108000.00'], 'time' => ['240000.00', '180000.00'], 'traffic' => ['120000.00', '108000.00']],
        ];
        foreach ([[RenewalMethod::ResetTraffic, RenewalMethod::ResetTime], [RenewalMethod::ResetTime, RenewalMethod::ResetTraffic]] as $i => [$first, $second]) {
            Carbon::setTestNow('2026-11-01 12:00:00');
            $service = $this->running('ali_' . ($i + 1));
            $this->sold($service);
            $this->day(10, $service, usedGb: 10);
            $this->renewBy($service, $first);
            $this->day(20, $service->refresh(), usedGb: 20);
            $this->renewBy($service, $second);
            $this->day(25, $service->refresh(), usedGb: intdiv($service->usedBytes(), Traffic::GIGABYTE) + 3);
            $case = "{$first->value} then {$second->value}";
            foreach (['both', 'time', 'traffic'] as $basis) {
                $this->botSettings('refunds', ['refund_basis' => $basis]);
                $quote = $this->quote($service);
                self::assertSame($expected[$case][$basis], [$quote['paid'], $quote['amount']], "{$case}, {$basis}");
            }
            $this->botSettings('refunds', ['refund_basis' => 'both']);
        }
    }

    public function testExtraDevicesAreWorthWhatIsLeftOfThePeriodTheyLast(): void
    {
        $this->extraDevicesOnSale();
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 0);
        $devices = $this->paidExtra($service, ExtraKind::Devices, 1, '10000');
        $this->day(20, $service->refresh(), usedGb: 10);

        $quote = $this->quote($service);
        self::assertSame(['130000.00', '45000.00'], [$quote['paid'], $quote['amount']], 'the purchase\'s 10 days of 30 (40,000); the devices\' 10 days left of the 20 they last (5,000)');
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        self::assertSame(['130000.00', '80000.00'], [$this->quote($service)['paid'], $this->quote($service)['amount']], 'devices have no traffic: worth nothing by traffic, counted all the same');
        self::assertContains($devices->id, array_column($this->quote($service)['orders'], 'id'));
    }

    public function testAHundredPercentFeeLeavesNothingWithNoReason(): void
    {
        // V8 P11.
        $service = $this->running();
        $this->sold($service);
        $this->botSettings('refunds', ['refund_fee_percent' => 100]);

        $quote = $this->quote($service);
        self::assertSame(['120000.00', 1.0, '0.00', null], [$quote['paid'], $quote['fraction'], $quote['amount'], $quote['reason']], 'all of it left; the fee takes it all, as the breakdown says');
    }

    public function testACountStartedAfreshForgetsWhatItUsedBefore(): void
    {
        $target = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $target);
        $service = $this->running();
        $this->sold($service);
        $this->day(5, $service, usedGb: 12);
        $this->service(SubscriptionActions::class)->move($service->refresh(), $this->panelActor(), $target->id, false);
        self::assertSame(12 * Traffic::GIGABYTE, $service->refresh()->prior_used_bytes);

        $renewal = $this->renewBy($service, RenewalMethod::ResetTraffic);
        self::assertTrue($renewal->reset_traffic);
        self::assertSame([0, 30 * Traffic::GIGABYTE], [$service->prior_used_bytes, $service->traffic_limit_bytes]);
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        self::assertSame(['120000.00', '120000.00'], [$this->quote($service)['paid'], $this->quote($service)['amount']], 'the renewal\'s 30 GB, none used');
    }

    public function testAnEndedServiceRenewedWithItsTrafficCarriedKeepsWhatItUsed(): void
    {
        $this->botSettings('renewal', ['carry_traffic' => true]);
        $service = $this->running('ali_1', null, ['status' => SubscriptionStatus::Expired, 'starts_at' => now()->subDays(31), 'expires_at' => now()->subDay()]);
        $this->sold($service, ['fulfilled_at' => now()->subDays(31), 'created_at' => now()->subDays(31)]);
        $this->used($service, 10);

        $renewal = $this->renewBy($service, RenewalMethod::Extend);
        self::assertSame([false, true], [$renewal->reset_traffic, $renewal->reset_term]);
        self::assertSame([50 * Traffic::GIGABYTE, 0, 10 * Traffic::GIGABYTE], [$service->traffic_limit_bytes, $service->usedBytes(), $service->prior_used_bytes], 'the 20 GB left carried onto the renewal\'s 30, counted afresh; the 10 used kept on the row');
        self::assertSame([now()->getTimestamp(), 10 * Traffic::GIGABYTE], [$service->counted_from?->getTimestamp(), $service->counted_used_bytes], 'brought back from its end: only orders since count, and the 10 GB used before are no counted order\'s');
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        self::assertSame(['120000.00', '120000.00'], [$this->quote($service)['paid'], $this->quote($service)['amount']], 'the renewal\'s 30 GB whole; the dead purchase\'s 20 GB carried came free (V10 G5 — before: 240,000 paid, 200,000 back)');
        $this->botSettings('refunds', ['refund_basis' => 'both']);
        self::assertSame('120000.00', $this->quote($service)['amount'], 'its term the renewal\'s alone, waiting for the first connection');
    }

    public function testAnAgentsPoolGetsBackTheTrafficLeftOfTheCountedOrders(): void
    {
        // V8 #9: a full refund gives an agent's sale its traffic back; a prorated one, what is left of it.
        $bot = $this->agentBot(traffic: 10);
        CurrentBot::run($bot, function () use ($bot): void {
            $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
            $order = $this->buy($reza, $this->plan(['price' => '50000.00', 'traffic_gb' => 4], $this->server), $this->server);
            self::assertSame(Traffic::bytesOfGb(6), $bot->trafficBalance());
            $service = $order->subscription ?? self::fail('No service delivered.');
            $service->forceFill(['starts_at' => now(), 'expires_at' => now()->addHours(720), 'download_bytes' => Traffic::GIGABYTE])->save();
            $this->mirrored($service);

            $quote = $this->service(RefundQuotes::class)->quote($service->refresh());
            self::assertSame(['50000.00', 0.75, '37500.00'], [$quote->paid, $quote->trafficLeft, $quote->amount]);
            $this->service(SubscriptionActions::class)->delete($service, $this->panelActor(), null, false, giveBack: '20000', fingerprint: $quote->fingerprint);

            self::assertSame(Traffic::bytesOfGb(9), $bot->trafficBalance(), 'its 3 GB unused back, whatever money support chose to give back');
            $line = TrafficTransaction::query()->where('bot_id', $bot->id)->latest('id')->firstOrFail();
            self::assertSame([sprintf(TrafficPool::LINE_LEFT_BACK, $order->id), $order->id], [$line->description, (int) $line->order_id]);
            self::assertSame(['20000.00', '20000.00'], [$reza->balance(), Order::query()->findOrFail($order->id)->refunded_amount]);

            // Given back once: the pool is never given more than the order drew.
            $this->service(TrafficPool::class)->giveBackLeft($order, $bot, Traffic::bytesOfGb(4));
            self::assertSame(Traffic::bytesOfGb(10), $bot->trafficBalance(), 'at most the 1 GB it still had out');
            $this->service(TrafficPool::class)->giveBackLeft($order, $bot, Traffic::bytesOfGb(4));
            self::assertSame(Traffic::bytesOfGb(10), $bot->trafficBalance());
        });
    }

    public function testAPreviousOwnersPaidDaysRunBeforeTheNewOwnersRenewal(): void
    {
        // R5 P6 (M4): Ali buys, hands it to Sara on day 1, Sara renews (extend) at once; by time, on day 25.
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        $sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        $service = $this->running();
        $this->sold($service);
        $this->day(1, $service, usedGb: 1);
        $this->service(ServiceTransfers::class)->transfer($service->refresh(), $sara, $this->panelActor());
        $renewal = $this->renewBy($service->refresh(), RenewalMethod::Extend);
        $this->day(25, $service->refresh(), usedGb: 2);

        $quote = $this->quote($service);
        self::assertSame(['120000.00', '120000.00', [$renewal->id]], [$quote['paid'], $quote['amount'], array_column($quote['orders'], 'id')], 'Ali\'s purchase runs days 0-30 though it is not counted: Sara\'s renewal starts on day 30, all of it left (before: 20,000)');
    }

    public function testAClaimedServicesOwnDaysRunBeforeItsRenewalBeforeAndAfterTheQueueBegins(): void
    {
        // R5 P6b: added by its link with 10 days left, renewed (extend) at once; by time.
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        $service = $this->running('ali_9', null, ['plan_id' => null, 'claimed_at' => now(), 'owner_since' => now(), 'duration_hours' => 240, 'starts_at' => null, 'expires_at' => now()->addHours(240)]);
        $this->renewBy($service->refresh(), RenewalMethod::Extend);
        $this->day(5, $service->refresh(), usedGb: 2);
        self::assertSame('120000.00', $this->quote($service)['amount'], 'the 10 days it came with run first: on day 5 the renewal\'s 30 days are all left (before: 100,000)');

        // The queued period begun (day 10): the row keeps when, and the 10 days stay ahead of the renewal.
        $this->day(11, $service->refresh(), usedGb: 3);
        $this->service(NextPeriodTask::class)->run();
        self::assertNull($service->refresh()->period_ends_at);
        self::assertSame('116000.00', $this->quote($service)['amount'], 'the renewal\'s 29 days of 30 left (free days last would give 76,000)');

        // Support's 5 days given since go last, and leave where the queue began as the row keeps it.
        $this->service(SubscriptionActions::class)->extend($service->refresh(), $this->panelActor(), ['days' => 5, 'traffic_gb' => 0, 'notify' => false]);
        self::assertSame('116000.00', $this->quote($service)['amount']);

        // A second renewal queued on day 35 behind day 45: the first runs days 10-40 and the 5 days 40-45.
        $this->day(35, $service->refresh(), usedGb: 5);
        $second = $this->renewBy($service, RenewalMethod::Extend);
        $this->day(36, $service->refresh(), usedGb: 6);
        self::assertSame(['240000.00', '136000.00'], [$this->quote($service)['paid'], $this->quote($service)['amount']], 'the first renewal\'s 4 days of 30 (16,000), the second whole');
        self::assertSame($second->id, $this->quote($service)['orders'][1]['id']);
    }

    public function testExtraDaysBoughtWhileARenewalWaitsRunBeforeIt(): void
    {
        // R5 P3 / P3b (L1): an extend renewal on day 20 waits behind day 30; 10 extra days bought on day 25; by time.
        $this->extrasOnSale();
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        foreach (['100000' => ['170000.00', '50,000 for the extra\'s 5 days of 10, the renewal whole (before: 200,000)'], '10000' => ['125000.00', '5,000 and the renewal whole (before: 110,000)']] as $price => [$amount, $why]) {
            Carbon::setTestNow('2026-11-01 12:00:00');
            $service = $this->running('ali_' . $price);
            $this->sold($service);
            $this->day(20, $service, usedGb: 5);
            $this->renewBy($service, RenewalMethod::Extend);
            $this->day(25, $service->refresh(), usedGb: 6);
            $this->paidExtra($service->refresh(), ExtraKind::Time, 10, (string) $price);
            self::assertSame('2026-12-11 12:00:00', $service->refresh()->period_ends_at?->toDateTimeString(), 'the days went in ahead of the renewal');
            $this->day(35, $service, usedGb: 8);
            self::assertSame($amount, $this->quote($service)['amount'], $why);
        }

        // Past the queued period's start, the task run: the renewal's 29 days of 30, the extra's days gone before it.
        $this->day(41, $service, usedGb: 9);
        $this->service(NextPeriodTask::class)->run();
        self::assertNull($service->refresh()->period_ends_at);
        self::assertSame('116000.00', $this->quote($service)['amount'], 'the renewal began on day 40 (in the order delivered: 86,000 — the extra taken as used after it)');
    }

    public function testExtraTrafficBoughtWhileARenewalWaitsIsUsedBeforeIt(): void
    {
        // L1 for traffic: the renewal's 30 GB wait behind day 30; 10 GB extra (20,000) on day 25 go into that period too.
        $this->extrasOnSale();
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $service = $this->running();
        $this->sold($service);
        $this->day(20, $service, usedGb: 10);
        $this->renewBy($service, RenewalMethod::Extend);
        $this->day(25, $service->refresh(), usedGb: 20);
        $this->paidExtra($service->refresh(), ExtraKind::Traffic, 10, '20000');
        self::assertSame(40 * Traffic::GIGABYTE, $service->refresh()->next_period_bytes);
        $this->day(26, $service, usedGb: 35);

        self::assertSame('130000.00', $this->quote($service)['amount'], 'the purchase\'s 30 GB used, 5 of the extra\'s 10 (10,000), the renewal whole (before: 120,000)');
    }

    public function testALegacyOrderReadOffALoweredPlanAfterAMoveCountsNoneOfItsTraffic(): void
    {
        // R5 P5 (L2), as the 0.11.1 upgrade leaves it: bought before 0.11.1 (what it delivered unknown), 20 of 30 GB used,
        // moved with nothing kept of what it used (prior 0), its plan's traffic lowered to 5 GB since.
        $target = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $target);
        $moved = $this->running();
        $this->sold($moved, ['delivered_bytes' => null, 'delivered_hours' => null]);
        $this->day(10, $moved, usedGb: 20);
        $this->service(SubscriptionActions::class)->move($moved->refresh(), $this->panelActor(), $target->id, false);
        $moved->refresh()->forceFill(['prior_used_bytes' => 0])->save();
        $this->plan->forceFill(['traffic_gb' => 5])->save();

        // The true share (10 of 30 GB, 40,000) is not known: the count holds 10 GB, more than the 5 its order is read as.
        foreach (['traffic' => ['0.00', 'unknown_usage'], 'both' => ['0.00', 'unknown_usage'], 'time' => ['80000.00', null]] as $basis => $expected) {
            $this->botSettings('refunds', ['refund_basis' => $basis]);
            $quote = $this->quote($moved);
            self::assertSame($expected, [$quote['amount'], $quote['reason']], "{$basis} (before: 120,000 by traffic, 80,000 by both)");
        }
    }

    public function testTheFingerprintFollowsTheRuleAndTheFee(): void
    {
        // R5 P2 (L6): the amount chosen by one rule; the shop's rule and fee changed before the delete.
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 3);
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $seen = $this->service(RefundQuotes::class)->quote($service->refresh());
        $this->botSettings('refunds', ['refund_basis' => 'both', 'refund_fee_percent' => 50]);
        $now = $this->service(RefundQuotes::class)->quote($service->refresh());
        self::assertSame(['108000.00', '40000.00'], [$seen->amount, $now->amount]);
        self::assertNotSame($seen->fingerprint, $now->fingerprint);

        try {
            $this->service(SubscriptionActions::class)->delete($service->refresh(), $this->panelActor(), null, false, giveBack: '108000', fingerprint: $seen->fingerprint);
            self::fail('The delete took an amount chosen by another rule.');
        } catch (ValidationException $e) {
            self::assertSame([sprintf(SubscriptionActions::QUOTE_STALE, Money::format('120000'), Money::format('40000'))], $e->errors()['refund_amount'] ?? null);
        }
        self::assertSame('0.00', $this->ali->balance());
        self::assertTrue(Subscription::query()->whereKey($service->id)->exists());

        // Usage read since changes nothing: the same orders, rule and fee.
        $this->day(11, $service->refresh(), usedGb: 4);
        self::assertSame($now->fingerprint, $this->quote($service)['fingerprint']);
    }

    public function testEachOrdersShareFollowsWhatIsLeftOfIt(): void
    {
        // R5 P8 (N1): by traffic — the purchase's 30 GB all used, a renewal queued whole.
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $service = $this->running();
        $purchase = $this->sold($service);
        $this->day(20, $service, usedGb: 10);
        $renewal = $this->renewBy($service, RenewalMethod::Extend);
        $this->day(25, $service->refresh(), usedGb: 30);

        $quote = $this->service(RefundQuotes::class)->quote($service->refresh());
        self::assertSame([
            ['id' => $purchase->id, 'type' => 'purchase', 'amount' => '120000.00', 'left' => '0.0000', 'worth' => '0.00'],
            ['id' => $renewal->id, 'type' => 'renewal', 'amount' => '120000.00', 'left' => '1.0000', 'worth' => '120000.00'],
        ], $quote->toArray()['orders'], 'each with its own share left and what that is worth');
        self::assertSame([$purchase->id => '0.00', $renewal->id => '50000.00'], $quote->shares('50000'), 'less given back: by what each is worth');
        self::assertSame([$purchase->id => '20000.00', $renewal->id => '120000.00'], $quote->shares('140000'), 'more than it is worth: each at most what it counts, the rest newest first');

        $this->service(SubscriptionActions::class)->delete($service, $this->panelActor(), null, false, giveBack: $quote->amount, fingerprint: $quote->fingerprint);
        self::assertSame(['0.00', '120000.00'], [Order::query()->findOrFail($purchase->id)->refunded_amount, Order::query()->findOrFail($renewal->id)->refunded_amount], 'nothing of the purchase was left: the renewal\'s 30 GB whole is what went back (before: 60,000 each)');
    }

    /** @param array<string, mixed> $overrides */
    private function running(string $name = 'ali_1', ?Plan $plan = null, array $overrides = []): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $plan ?? $this->plan, $this->server, $name, $overrides));
    }

    /**
     * The purchase that sold the service, delivered now at its plan's price, with what its delivery keeps of the package.
     *
     * @param array<string, mixed> $overrides
     */
    private function sold(Subscription $service, array $overrides = []): Order
    {
        $plan = $service->plan ?? $this->plan;

        return $this->purchaseOrder($this->ali, $plan, $this->server, $overrides + [
            'status' => OrderStatus::Fulfilled,
            'subscription_id' => $service->id,
            'amount' => $plan->price,
            'fulfilled_at' => now(),
            'delivered_bytes' => $plan->trafficBytes(),
            'delivered_hours' => $plan->duration_hours,
        ]);
    }

    /** `$days` days after the test began, the service having used `$usedGb` GB of its traffic count by then. */
    private function day(int $days, Subscription $service, int $usedGb): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-01 12:00:00')->addDays($days));
        $this->used($service, $usedGb);
    }

    /** The service having used `$gb` GB of its traffic count — its row and its client on the fake panel. */
    private function used(Subscription $service, int $gb): void
    {
        $service->forceFill(['upload_bytes' => 0, 'download_bytes' => $gb * Traffic::GIGABYTE])->save();
        FakeProvider::mirror($service);
    }

    /** A renewal of the service on the shop's plan by `$method`, paid from the wallet and delivered; the service read again. */
    private function renewBy(Subscription $service, RenewalMethod $method): Order
    {
        $this->service(WalletService::class)->credit($service->user, $this->plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($service->user, $service, $this->plan, $method);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        $service->refresh();

        return $order;
    }

    /** @return array<string, mixed> What deleting the service would give back now. */
    private function quote(Subscription $service): array
    {
        return $this->service(RefundQuotes::class)->quote($service->refresh())->toArray();
    }

    /** @return array{mixed, mixed} The quote's amount and fraction. */
    private function amountAndFraction(Subscription $service): array
    {
        $quote = $this->quote($service);

        return [$quote['amount'], $quote['fraction']];
    }
}

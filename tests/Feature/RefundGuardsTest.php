<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Exceptions\RewardUnavailableException;
use App\Modules\Rewards\Services\Rewards;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Subscriptions\Tasks\NextPeriodTask;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * The prorated refund's guards, each amount worked out by hand: the stale quote caught by its fingerprint (the orders
 * counted and what each counts), not only by what was paid; the term read off the deadline when days were added on the panel by hand; a renewal inside a queued period begun but not yet started keeping
 * what its cap took; a refunded reset-traffic renewal putting its count back; an ended service brought back by a cheap
 * extra counting only what was bought since (`counted_from`); the orders from before 0.11.1 filled in by its upgrade, what
 * their counts used before a move or a renewed period seeded by it, and a count that lost track of its traffic since
 * refunding nothing of it (`unknown_usage`); extra devices measured over the days they were charged for; counters reset
 * on the panel by hand kept as used. Then renewals, extras, moves and transfers together, and the integrity of the
 * delete's one transaction.
 */
final class RefundGuardsTest extends HttpTestCase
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

    public function testAQuoteWhoseOrdersChangedIsRefusedThoughWhatWasPaidIsTheSame(): void
    {
        // Under each rule: a renewal quoted, its payment refunded, the purchase of the same price counted in its place.
        $cases = [
            'time' => [RenewalMethod::ResetTime, 25, 5, '120000.00', '20000.00'],
            'traffic' => [RenewalMethod::ResetTraffic, 5, 25, '120000.00', '20000.00'],
        ];
        foreach ($cases as $basis => [$method, $days, $usedGb, $paid, $amount]) {
            Carbon::setTestNow('2026-11-01 12:00:00');
            $this->botSettings('refunds', ['refund_basis' => $basis]);
            $service = $this->running("ali_{$basis}");
            $this->sold($service);
            $this->day($days, $service, usedGb: $usedGb);
            $renewal = $this->renewBy($service, $method);
            $seen = $this->quote($service);
            self::assertSame(['120000.00', '120000.00'], [$seen['paid'], $seen['amount']], $basis);
            self::assertSame(200, $this->postJson("/api/admin/payments/{$renewal->payments()->firstOrFail()->id}/refund", [])->getStatusCode());
            $balance = $this->ali->balance();
            self::assertSame([$paid, $amount], [$this->quote($service)['paid'], $this->quote($service)['amount']], "{$basis}: what was paid as before, another order counted");

            $response = $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '120000', 'refund_fingerprint' => $seen['fingerprint']]);

            $this->assertRefusedUnder('refund_amount', sprintf(SubscriptionActions::QUOTE_STALE, Money::format($paid), Money::format($amount)), $response);
            self::assertSame($balance, $this->ali->balance(), "{$basis}: nothing more given back");
            self::assertTrue(Subscription::query()->whereKey($service->id)->exists());
        }
    }

    public function testAQuoteWhoseOrdersChangedIsRefusedUnderBoth(): void
    {
        // A purchase, its time reset on day 10, its traffic on day 20 (a reset of the traffic first would be ahead of the
        // period in use, replaced by the next): the two renewals counted; the second one's payment refunded leaves the
        // purchase and the first, 240,000 again.
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 10);
        $this->renewBy($service, RenewalMethod::ResetTime);
        $this->day(20, $service->refresh(), usedGb: 20);
        $second = $this->renewBy($service, RenewalMethod::ResetTraffic);
        $this->day(25, $service->refresh(), usedGb: 3);
        $seen = $this->quote($service);
        self::assertSame('240000.00', $seen['paid']);
        self::assertSame(200, $this->postJson("/api/admin/payments/{$second->payments()->firstOrFail()->id}/refund", [])->getStatusCode());
        $after = $this->quote($service);
        self::assertSame(['240000.00', '60000.00'], [$after['paid'], $after['amount']]);
        self::assertNotSame($seen['fingerprint'], $after['fingerprint']);

        $response = $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => (string) (int) $seen['amount'], 'refund_fingerprint' => $seen['fingerprint']]);

        $this->assertRefusedUnder('refund_amount', sprintf(SubscriptionActions::QUOTE_STALE, Money::format('240000'), Money::format('60000')), $response);
        self::assertSame('120000.00', $this->ali->balance(), 'the refunded renewal\'s money alone');
    }

    public function testARefundedResetTrafficRenewalPutsItsCountBack(): void
    {
        // 30 GB paid and 30 free, a reset-traffic renewal, then its payment refunded.
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        foreach ([50 => '0.00', 20 => '40000.00'] as $usedGb => $true) {
            Carbon::setTestNow('2026-11-01 12:00:00');
            $service = $this->running("ali_{$usedGb}");
            $this->sold($service);
            $this->day(1, $service, usedGb: 0);
            $this->service(SubscriptionActions::class)->extend($service->refresh(), $this->panelActor(), ['days' => 0, 'traffic_gb' => 30, 'notify' => false]);
            $this->day(5, $service->refresh(), usedGb: $usedGb);
            self::assertSame($true, $this->quote($service)['amount']);
            $renewal = $this->renewBy($service, RenewalMethod::ResetTraffic);
            self::assertSame([$usedGb * Traffic::GIGABYTE, 0], [$renewal->used_before_bytes, $service->prior_used_bytes], 'what the count it ended had used, kept on the reset');

            self::assertSame(200, $this->postJson("/api/admin/payments/{$renewal->payments()->firstOrFail()->id}/refund", [])->getStatusCode());

            self::assertSame($usedGb * Traffic::GIGABYTE, $service->refresh()->prior_used_bytes, 'put back with the count');
            self::assertSame($true, $this->quote($service)['amount'], "{$usedGb} GB used of 30 paid and 30 free");
        }
    }

    public function testAnEndedServiceBroughtBackByACheapExtraCountsOnlyWhatWasBoughtSince(): void
    {
        $this->extrasOnSale();
        // (a) Its traffic used up on day 1, then 1 GB bought for 2,000.
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        $depleted = $this->running('ali_1');
        $this->sold($depleted);
        $this->day(1, $depleted, usedGb: 30);
        self::assertSame('ended', $this->quote($depleted)['reason']);
        $this->paidExtra($depleted->refresh(), ExtraKind::Traffic, 1, '2000');
        self::assertSame([now()->getTimestamp(), 30 * Traffic::GIGABYTE], [$depleted->refresh()->counted_from?->getTimestamp(), $depleted->counted_used_bytes]);
        $quote = $this->quote($depleted);
        self::assertSame(['2000.00', '0.00', 'not_counted'], [$quote['paid'], $quote['amount'], $quote['reason']], 'by time: extra traffic has none');
        $this->botSettings('refunds', ['refund_basis' => 'both']);
        self::assertSame('2000.00', $this->quote($depleted)['amount'], 'the 1 GB, unused');

        // (b) Its time over with 27 GB unused, then a day bought for 1,000.
        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $expired = $this->running('ali_2', null, ['status' => SubscriptionStatus::Expired, 'starts_at' => now()->subDays(31), 'expires_at' => now()->subDay()]);
        $this->sold($expired, ['fulfilled_at' => now()->subDays(31), 'created_at' => now()->subDays(31)]);
        $this->used($expired, 3);
        $this->paidExtra($expired->refresh(), ExtraKind::Time, 1, '1000');
        $quote = $this->quote($expired);
        self::assertSame(['1000.00', '0.00', 'not_counted'], [$quote['paid'], $quote['amount'], $quote['reason']], 'by traffic: extra time has none');
        $this->botSettings('refunds', ['refund_basis' => 'both']);
        self::assertSame('1000.00', $this->quote($expired)['amount'], 'the day, its term waiting for the first connection');
    }

    public function testTheUpgradeTakesWhatEachOldOrderDelivered(): void
    {
        $service = $this->running();
        $purchase = $this->sold($service, ['delivered_bytes' => null, 'delivered_hours' => null]);
        $this->day(1, $service, usedGb: 5);
        $extend = $this->renewBy($service, RenewalMethod::Extend);
        $reset = $this->renewBy($service, RenewalMethod::ResetTraffic);
        $built = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'plan_id' => null, 'traffic_bytes' => 20 * Traffic::GIGABYTE, 'days' => 10]);
        $planless = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Fulfilled, 'plan_id' => null]);
        $pending = $this->purchaseOrder($this->ali, $this->plan, $this->server);
        // Another plan, left as it was since its order was delivered.
        $kept = $this->plan(['name' => 'دست‌نخورده', 'traffic_gb' => 40, 'duration_hours' => 480], $this->server);
        $untouched = $this->sold($this->running('ali_2', $kept), ['delivered_bytes' => null, 'delivered_hours' => null]);
        Order::query()->whereKey([$extend->id, $reset->id])->update(['delivered_bytes' => null, 'delivered_hours' => null]);
        // The plan changed after they were delivered, before the upgrade.
        $this->day(2, $service, usedGb: 5);
        $this->plan->forceFill(['traffic_gb' => 50, 'duration_hours' => 1440])->save();

        $this->upgrade();

        $delivered = static fn(Order $order): array => [$order->refresh()->delivered_bytes === null ? null : intdiv($order->delivered_bytes, Traffic::GIGABYTE), $order->delivered_hours];
        self::assertSame([40, 480], $delivered($untouched), 'a purchase whose plan is as it was: its plan\'s');
        self::assertSame([null, null], $delivered($purchase), 'a purchase whose plan changed since: unknown, never the plan as it is now');
        self::assertSame([30, 720], $delivered($extend), 'a renewal that started nothing afresh: what it gave, its package as delivered');
        self::assertSame([null, 720], $delivered($reset), 'a reset-traffic renewal: its traffic unknown (its plan changed since); what it gave of its term its own');
        self::assertSame([20, 240], $delivered($built), 'a service the customer built: its own');
        self::assertSame([null, null], $delivered($planless), 'its plan gone: unknown');
        self::assertSame([null, null], $delivered($pending), 'not delivered: nothing');
    }

    public function testAHalfAppliedDeliveryRetriedStillCountsOnlyWhatBroughtItBack(): void
    {
        // By time; its traffic used up on day 1; a reset-traffic renewal whose panel update fails after the counters reset.
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        $service = $this->running();
        $this->sold($service);
        $this->day(1, $service, usedGb: 30);
        $failed = false;
        FakeProvider::$onCall = static function (int $server, string $call) use (&$failed): void {
            if ($call === 'updateClient' && !$failed) {
                $failed = true;

                throw new ProviderException('update refused');
            }
        };
        $this->service(WalletService::class)->credit($this->ali, $this->plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($this->ali, $service->refresh(), $this->plan, RenewalMethod::ResetTraffic);
        try {
            $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        } catch (\Throwable) {
        }
        FakeProvider::$onCall = null;
        self::assertSame([OrderStatus::Failed, 30 * Traffic::GIGABYTE], [$order->refresh()->status, $service->refresh()->usedBytes()], 'the panel reset the counters; the row still says it ended');

        $this->service(OrderActions::class)->retry($order);

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status);
        self::assertNotNull($service->refresh()->counted_from, 'brought back from its end, though the retry read the counters reset');
        self::assertSame(['120000.00', '120000.00'], [$this->quote($service)['paid'], $this->quote($service)['amount']], 'the purchase ended with its traffic: the renewal alone');
    }

    public function testExtraDaysBoughtInAQueuedPeriodBegunButNotStartedBeginItFirst(): void
    {
        // 5 days (5,000) bought on day 31; the period queued behind day 30 not begun by NextPeriodTask yet.
        $this->extrasOnSale();
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $service = $this->running();
        $this->sold($service);
        $this->day(20, $service, usedGb: 10);
        $this->renewBy($service, RenewalMethod::Extend);
        $this->day(31, $service->refresh(), usedGb: 10);
        self::assertSame('120000.00', $this->quote($service)['amount']);

        $this->paidExtra($service->refresh(), ExtraKind::Time, 5, '5000');

        $service->refresh();
        self::assertSame([null, null, 40, 10, 20], [$service->period_ends_at, $service->next_period_bytes, intdiv($service->traffic_limit_bytes, Traffic::GIGABYTE), intdiv($service->usedBytes(), Traffic::GIGABYTE), intdiv($service->prior_used_bytes, Traffic::GIGABYTE)], 'begun as the task would: 30 GB left, the 20 the cap took kept as used');
        self::assertSame('120000.00', $this->quote($service)['amount'], 'the renewal\'s 30 GB; the days have none');
        $this->botSettings('refunds', ['refund_basis' => 'both']);
        self::assertSame('121000.00', $this->quote($service)['amount'], 'the renewal\'s 29 days of 30 (116,000), the 5 days bought (5,000)');
    }

    public function testDaysOrTrafficGivenToAnEndedServiceBringBackNothingPaidBefore(): void
    {
        // Its traffic used up, no sync since (still active on the row): 10 GB given brings it back, free.
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        $depleted = $this->running('ali_1');
        $this->sold($depleted);
        $this->day(1, $depleted, usedGb: 30);
        $this->service(ProvisioningService::class)->grant($depleted->refresh(), 0, 10 * Traffic::GIGABYTE);
        self::assertSame([now()->getTimestamp(), 30 * Traffic::GIGABYTE], [$depleted->refresh()->counted_from?->getTimestamp(), $depleted->counted_used_bytes]);
        self::assertSame(['0.00', '0.00', 'nothing_paid'], [$this->quote($depleted)['paid'], $this->quote($depleted)['amount'], $this->quote($depleted)['reason']], 'its purchase ended with its traffic');

        // A days prize for one whose deadline passed though no sync has said so: not taken.
        $expired = $this->running('ali_2', null, ['starts_at' => now()->subDays(31), 'expires_at' => now()->subDay()]);
        $this->sold($expired, ['fulfilled_at' => now()->subDays(31), 'created_at' => now()->subDays(31)]);
        $updated = count(FakeProvider::$updated);
        try {
            $this->service(Rewards::class)->give($this->ali, Reward::days(5), 'test', $expired->refresh());
            self::fail('a service that ended was given days');
        } catch (RewardUnavailableException) {
            self::assertSame([$updated, null], [count(FakeProvider::$updated), $expired->refresh()->counted_from], 'nothing sent to its panel, nothing brought back');
        }
    }

    public function testOldOrdersFilledInByTheUpgradeRefundNoMoreWhenThePlanChangesAfter(): void
    {
        // (a) An order from before 0.11.1: 30 free days on day 1, the plan's term raised to 60 days later.
        $old = $this->running('ali_1');
        $this->sold($old, ['delivered_bytes' => null, 'delivered_hours' => null]);
        $this->day(1, $old, usedGb: 1);
        $this->service(SubscriptionActions::class)->extend($old->refresh(), $this->panelActor(), ['days' => 30, 'traffic_gb' => 0, 'notify' => false]);
        // (b) 30 GB paid (an order from before) and 30 free, 20 used.
        $plan = $this->plan(['name' => 'b'], $this->server);
        $oldB = $this->running('ali_3', $plan);
        $this->sold($oldB, ['delivered_bytes' => null, 'delivered_hours' => null]);
        $this->service(SubscriptionActions::class)->extend($oldB->refresh(), $this->panelActor(), ['days' => 0, 'traffic_gb' => 30, 'notify' => false]);

        $this->upgrade();
        $this->plan->forceFill(['duration_hours' => 1440])->save();
        $plan->forceFill(['traffic_gb' => 60])->save();

        $this->day(29, $old->refresh(), usedGb: 3);
        self::assertSame('4000.00', $this->quote($old)['amount'], 'one paid day of 30 left');
        $this->used($oldB->refresh(), 20);
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        self::assertSame('40000.00', $this->quote($oldB)['amount'], '10 of the paid 30 GB left, the free 30 first');
    }

    public function testAMoveBeforeTheUpgradeIsSeededAsUsedItsFreeTrafficTakenAsNone(): void
    {
        // A service moved before 0.11.1, what it had used kept by nothing: 30 GB paid, 30 free, 50 used, then the move.
        $target = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $target);
        $moved = $this->running();
        $this->sold($moved);
        $this->day(1, $moved, usedGb: 0);
        $this->service(SubscriptionActions::class)->extend($moved->refresh(), $this->panelActor(), ['days' => 0, 'traffic_gb' => 30, 'notify' => false]);
        $this->day(5, $moved->refresh(), usedGb: 50);
        $this->service(SubscriptionActions::class)->move($moved->refresh(), $this->panelActor(), $target->id, false);
        $moved->refresh()->forceFill(['prior_used_bytes' => 0])->save();
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);

        // Kept by nothing, on a service from after the upgrade: the count holds 10 GB of the 30 its order delivered.
        self::assertSame(['0.00', 0.0, 'unknown_usage'], [$this->quote($moved)['amount'], $this->quote($moved)['traffic_left'], $this->quote($moved)['reason']]);

        // From before it: the upgrade seeds what the order delivered beyond the quota as used, the free 30 GB taken as none.
        $this->upgradeFromBefore();
        self::assertSame(20 * Traffic::GIGABYTE, $moved->refresh()->prior_used_bytes);
        self::assertSame(['40000.00', null], [$this->quote($moved)['amount'], $this->quote($moved)['reason']], 'the paid 30 GB\'s 10 left — the true value is 0 (the free 30 GB used last), the one case seeding gives more');
    }

    public function testARenewedPeriodBegunBeforeTheUpgradeIsSeeded(): void
    {
        // A queued period begun before 0.11.1, what its cap took kept by nothing: the count holds 30 GB of the 60 its orders delivered.
        $service = $this->running();
        $this->sold($service);
        $this->day(20, $service, usedGb: 10);
        $this->renewBy($service, RenewalMethod::Extend);
        $this->day(31, $service->refresh(), usedGb: 10);
        $this->service(NextPeriodTask::class)->run();
        $service->refresh()->forceFill(['prior_used_bytes' => 0])->save();
        $this->day(35, $service, usedGb: 6);
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        self::assertSame(['0.00', 'unknown_usage'], [$this->quote($service)['amount'], $this->quote($service)['reason']], 'kept by nothing: none of the renewal\'s 24 GB taken as left');

        $this->upgradeFromBefore();

        self::assertSame(30 * Traffic::GIGABYTE, $service->refresh()->prior_used_bytes, 'the 60 GB its orders delivered less its 30 GB quota');
        self::assertSame(['96000.00', null], [$this->quote($service)['amount'], $this->quote($service)['reason']], 'the renewal\'s 24 GB of 30, as since 0.11.1');
        $this->upgradeFromBefore();
        self::assertSame(30 * Traffic::GIGABYTE, $service->refresh()->prior_used_bytes, 'seeded once: a service with what it used kept is left alone');
    }

    public function testDaysAddedOnThePanelByHandAreFree(): void
    {
        // Support adds 30 days on the panel itself on day 1; the next sync moves the deadline alone.
        $service = $this->running();
        $this->sold($service);
        $this->day(1, $service, usedGb: 1);
        $service->refresh();
        FakeProvider::mirror((clone $service)->forceFill(['expires_at' => $service->expires_at?->copy()->addDays(30)]));
        $this->service(ProvisioningService::class)->inspect($service);
        self::assertSame(720, $service->refresh()->duration_hours, 'the row\'s term as it was');
        $this->day(29, $service, usedGb: 3);

        self::assertSame(['4000.00', 0.0333], [$this->quote($service)['amount'], $this->quote($service)['time_left']], 'one paid day of 30 left, the 30 days added used last');
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        self::assertSame('4000.00', $this->quote($service)['amount'], 'by time alone too');
    }

    public function testExtraDevicesAreMeasuredOverTheDaysTheyWereChargedFor(): void
    {
        // Devices bought on day 10 (20 days charged), 30 free days given that day.
        $this->extraDevicesOnSale();
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 0);
        $devices = $this->paidExtra($service, ExtraKind::Devices, 1, '10000');
        self::assertSame(20 * 24, $devices->refresh()->delivered_hours, 'the 20 days they were charged for');
        $this->service(SubscriptionActions::class)->extend($service->refresh(), $this->panelActor(), ['days' => 30, 'traffic_gb' => 0, 'notify' => false]);

        $this->day(20, $service->refresh(), usedGb: 10);
        self::assertSame('45000.00', $this->quote($service)['amount'], 'the purchase\'s 10 days of 30 (40,000), the devices\' 10 of their 20 (5,000)');
        $this->day(35, $service->refresh(), usedGb: 10);
        self::assertSame('0.00', $this->quote($service)['amount'], 'every paid day used, the devices\' too');
    }

    public function testARenewalInsideAQueuedPeriodBegunButNotStartedKeepsWhatTheCapTook(): void
    {
        // Traffic basis, unused traffic not carried. The free 30 GB were given before the renewal was queued: the queued
        // period holds the renewal's 30 GB alone, so it is left whole — and once that period began, what the cap took of
        // the free traffic is not told apart from free traffic given since: last.
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        foreach ([30 => ['120000.00', '120000.00', 50], 0 => ['120000.00', '240000.00', 20]] as $freeGb => [$before, $after, $prior]) {
            Carbon::setTestNow('2026-11-01 12:00:00');
            $service = $this->running("ali_{$freeGb}");
            $this->sold($service);
            $this->day(1, $service, usedGb: 0);
            if ($freeGb > 0) {
                $this->service(SubscriptionActions::class)->extend($service->refresh(), $this->panelActor(), ['days' => 0, 'traffic_gb' => $freeGb, 'notify' => false]);
            }
            $this->day(20, $service->refresh(), usedGb: 10);
            $this->renewBy($service, RenewalMethod::Extend);
            // The period ended on day 30; NextPeriodTask has yet to begin it.
            $this->day(31, $service->refresh(), usedGb: 10);
            self::assertSame($before, $this->quote($service)['amount'], "{$freeGb} GB free, before the second renewal");
            $this->renewBy($service, RenewalMethod::Extend);
            self::assertSame($prior * Traffic::GIGABYTE, $service->prior_used_bytes, 'what the cap took kept as used');
            self::assertSame($after, $this->quote($service)['amount'], "{$freeGb} GB free, after it");
            $this->service(NextPeriodTask::class)->run();
            self::assertSame($after, $this->quote($service->refresh())['amount'], 'nothing more once the task ran');
        }
    }

    public function testCountersResetOnThePanelByHandAreKeptAsUsed(): void
    {
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 20);
        self::assertSame('40000.00', $this->quote($service)['amount']);
        FakeProvider::mirror((clone $service->refresh())->forceFill(['download_bytes' => 0, 'upload_bytes' => 0]));

        $this->service(ProvisioningService::class)->inspect($service);

        self::assertSame([0, 20 * Traffic::GIGABYTE], [$service->refresh()->usedBytes(), $service->prior_used_bytes]);
        self::assertSame('40000.00', $this->quote($service)['amount'], 'no more than before the reset');
    }

    public function testTwoRenewalsOfDifferentPlansAndAQueuedPeriod(): void
    {
        // A on day 0, B (200,000, 60 days, 100 GB) on day 10, A on day 20 — which replaces B, ahead of the period
        // in use (its money the shop's): the purchase and the second A counted, A running days 30-60.
        $big = $this->plan(['name' => 'دوماهه', 'price' => '200000.00', 'duration_hours' => 1440, 'traffic_gb' => 100], $this->server);
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 10);
        $b = $this->renewBy($service, RenewalMethod::Extend, $big);
        $this->day(20, $service->refresh(), usedGb: 20);
        $a = $this->renewBy($service, RenewalMethod::Extend);
        self::assertSame([$a->id, $this->plan->id], [$b->refresh()->replaced_by, $service->plan_id]);
        $this->day(25, $service, usedGb: 25);
        self::assertSame(['240000.00', '140000.00'], [$this->quote($service)['paid'], $this->quote($service)['amount']], 'the purchase\'s 5 days and 5 GB left of 30, the second A whole');
        $this->day(31, $service->refresh(), usedGb: 26);
        self::assertSame('116000.00', $this->quote($service)['amount']);
        $this->service(NextPeriodTask::class)->run();
        $service->refresh();
        self::assertSame([30, 0, 30], [intdiv($service->traffic_limit_bytes, Traffic::GIGABYTE), $service->usedBytes(), intdiv($service->prior_used_bytes, Traffic::GIGABYTE)]);
        self::assertSame('116000.00', $this->quote($service)['amount']);
        $this->day(40, $service, usedGb: 10);
        self::assertSame('80000.00', $this->quote($service)['amount']);
    }

    public function testExtraTimeTrafficAndDevicesTogether(): void
    {
        // On day 20: the purchase's 8 GB of 30, less than its 10 days of 30 (32,000), the extra traffic and days whole
        // (30,000), the devices' 20 of the 30 days they were charged for (13,333).
        $this->extraDevicesOnSale();
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 12);
        $this->paidExtra($service, ExtraKind::Traffic, 10, '20000');
        $this->paidExtra($service->refresh(), ExtraKind::Time, 10, '10000');
        $this->paidExtra($service->refresh(), ExtraKind::Devices, 1, '20000');
        $this->day(20, $service->refresh(), usedGb: 22);

        self::assertSame(['170000.00', '75333.00'], [$this->quote($service)['paid'], $this->quote($service)['amount']]);
    }

    public function testAMoveAfterFreeTrafficAndAPaidExtra(): void
    {
        $this->extrasOnSale();
        $target = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $target);
        $service = $this->running();
        $this->sold($service);
        $this->day(1, $service, usedGb: 0);
        $this->service(SubscriptionActions::class)->extend($service->refresh(), $this->panelActor(), ['days' => 0, 'traffic_gb' => 20, 'notify' => false]);
        $this->day(2, $service->refresh(), usedGb: 0);
        $this->paidExtra($service, ExtraKind::Traffic, 10, '20000');
        $this->botSettings('refunds', ['refund_basis' => 'traffic']);
        $this->day(5, $service->refresh(), usedGb: 35);
        self::assertSame('10000.00', $this->quote($service)['amount']);
        $this->service(SubscriptionActions::class)->move($service->refresh(), $this->panelActor(), $target->id, false);
        self::assertSame('10000.00', $this->quote($service)['amount']);
        $this->day(6, $service->refresh(), usedGb: 3);
        self::assertSame('4000.00', $this->quote($service)['amount']);
        $this->botSettings('refunds', ['refund_basis' => 'both']);
        self::assertSame('4000.00', $this->quote($service)['amount']);
    }

    public function testAResetTermRenewalThenExtras(): void
    {
        $this->extrasOnSale();
        $service = $this->running();
        $this->sold($service);
        $this->day(10, $service, usedGb: 10);
        $this->renewBy($service, RenewalMethod::ResetTime);
        $this->day(15, $service->refresh(), usedGb: 15);
        $this->paidExtra($service, ExtraKind::Time, 10, '10000');
        $this->paidExtra($service->refresh(), ExtraKind::Traffic, 10, '20000');
        $this->day(20, $service->refresh(), usedGb: 20);

        self::assertSame(['270000.00', '110000.00'], [$this->quote($service)['paid'], $this->quote($service)['amount']]);
    }

    public function testATransferARenewalATransferBackAndARenewal(): void
    {
        $service = $this->running();
        $this->sold($service);
        $this->day(1, $service, usedGb: 0);
        $sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        $transfers = $this->service(ServiceTransfers::class);
        $transfers->transfer($service->refresh(), $sara, $this->panelActor());
        $this->renewBy($service->refresh(), RenewalMethod::Extend);
        $this->day(2, $service->refresh(), usedGb: 1);
        $transfers->transfer($service->refresh(), $this->ali, $this->panelActor());
        $this->day(3, $service->refresh(), usedGb: 2);
        $mine = $this->renewBy($service->refresh(), RenewalMethod::Extend);
        $this->day(10, $service->refresh(), usedGb: 5);

        // Ali's purchase runs days 0-30; Sara's renewal, queued behind day 30, was replaced by his own (30-60): on day 10
        // his renewal is whole, whoever paid for the days before it.
        $this->botSettings('refunds', ['refund_basis' => 'time']);
        self::assertSame([[$mine->id], '120000.00'], [array_column($this->quote($service)['orders'], 'id'), $this->quote($service)['amount']]);
        $this->botSettings('refunds', ['refund_basis' => 'both']);
        self::assertSame('120000.00', $this->quote($service)['amount']);
    }

    public function testOnlyGiftOrdersGiveNothing(): void
    {
        $service = $this->running();
        $this->sold($service, ['pricing' => OrderPricing::Gift]);
        $quote = $this->quote($service);
        self::assertSame(['0.00', '0.00', 'nothing_paid'], [$quote['paid'], $quote['amount'], $quote['reason']]);

        $this->assertRefusedUnder('refund_amount', SubscriptionActions::NOTHING_PAID, $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '1000', 'refund_fingerprint' => $quote['fingerprint']]));
        self::assertSame('0.00', $this->ali->balance());
    }

    public function testAFeeOfThirtySevenPercent(): void
    {
        // 19 of 30 GB left, less than the 23 of 30 days: 78,189.99…; 63% of it is 49,259.69…
        $service = $this->running();
        $this->sold($service, ['amount' => '123457.89']);
        $this->botSettings('refunds', ['refund_fee_percent' => 37]);
        $this->day(7, $service, usedGb: 11);

        self::assertSame('49259.00', $this->quote($service)['amount']);
    }

    public function testThreeOrdersTheirSharesAddUpWithinEach(): void
    {
        $this->extrasOnSale();
        $service = $this->running();
        $this->sold($service, ['amount' => '100000.01']);
        $this->day(5, $service, usedGb: 5);
        $this->paidExtra($service, ExtraKind::Traffic, 10, '33333.33');
        $this->paidExtra($service->refresh(), ExtraKind::Time, 10, '7777.77');
        $this->day(10, $service->refresh(), usedGb: 15);

        $quote = $this->service(RefundQuotes::class)->quote($service->refresh());
        self::assertSame(['141111.11', '91111.00'], [$quote->paid, $quote->amount]);
        foreach (['91111', '1', '2', '141111', '141111.11', '99999'] as $given) {
            $shares = $quote->shares($given);
            self::assertSame(Money::normalize($given), array_reduce($shares, static fn(string $sum, string $share): string => Money::add($sum, $share), '0.00'), "shares of {$given}");
            foreach ($quote->orders as $counted) {
                self::assertTrue(Money::compare($shares[$counted['order']->id], '0') >= 0 && Money::compare($shares[$counted['order']->id], $counted['amount']) <= 0, "{$given}: within what order #{$counted['order']->id} counts");
            }
        }
    }

    public function testNothingMovesWhenTheRemovingTransactionFailsAfterTheCredit(): void
    {
        $db = $this->service(ConnectionInterface::class);
        self::assertInstanceOf(Connection::class, $db);
        $orders = $db->getTablePrefix() . 'orders';
        $service = $this->running();
        $purchase = $this->sold($service);
        $seen = $this->quote($service)['fingerprint'];
        $db->unprepared("CREATE TRIGGER refund_fails BEFORE UPDATE OF refunded_amount ON {$orders} WHEN NEW.refunded_amount IS NOT NULL BEGIN SELECT RAISE(ABORT, 'injected'); END;");

        $response = $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '50000', 'refund_fingerprint' => $seen]);
        $db->unprepared('DROP TRIGGER refund_fails');

        self::assertSame(500, $response->getStatusCode());
        self::assertSame(['0.00', null, true], [$this->ali->balance(), $purchase->refresh()->refunded_amount, Subscription::query()->whereKey($service->id)->exists()]);
    }

    public function testAnAgentsPoolLineThatFailsTakesTheWholeDeleteBack(): void
    {
        $db = $this->service(ConnectionInterface::class);
        self::assertInstanceOf(Connection::class, $db);
        $lines = $db->getTablePrefix() . 'traffic_transactions';
        $bot = $this->agentBot(traffic: 10);
        CurrentBot::run($bot, function () use ($bot, $db, $lines): void {
            $reza = $this->customer(['telegram_id' => 7003, 'username' => 'reza']);
            $order = $this->buy($reza, $this->plan(['price' => '50000.00', 'traffic_gb' => 4], $this->server), $this->server);
            $service = $order->subscription ?? self::fail('No service delivered.');
            $service->forceFill(['starts_at' => now(), 'expires_at' => now()->addHours(720), 'download_bytes' => Traffic::GIGABYTE])->save();
            $this->mirrored($service);
            $pool = $bot->trafficBalance();
            $seen = $this->service(RefundQuotes::class)->quote($service->refresh())->fingerprint;
            $db->unprepared("CREATE TRIGGER pool_fails BEFORE INSERT ON {$lines} BEGIN SELECT RAISE(ABORT, 'injected'); END;");
            $thrown = false;
            try {
                $this->service(SubscriptionActions::class)->delete($service, $this->panelActor(), null, false, giveBack: '20000', fingerprint: $seen);
            } catch (\Throwable) {
                $thrown = true;
            } finally {
                $db->unprepared('DROP TRIGGER pool_fails');
            }

            self::assertTrue($thrown);
            self::assertSame(['0.00', $pool, null, true], [$reza->balance(), $bot->trafficBalance(), Order::query()->findOrFail($order->id)->refunded_amount, Subscription::query()->whereKey($service->id)->exists()]);
        });
    }

    /** The 0.11.1 upgrade run on this database as it is: its columns there, what old orders delivered filled in. */
    private function upgrade(): void
    {
        $db = $this->service(ConnectionInterface::class);
        self::assertInstanceOf(Connection::class, $db);
        (require dirname(__DIR__, 2) . '/database/upgrades/0.11.1.php')($db->getSchemaBuilder(), $db);
    }

    /**
     * The 0.11.1 upgrade's first run on this database, as on one from before it (its last column not there yet): what the
     * services' counts used before their counters last started afresh seeded too.
     */
    private function upgradeFromBefore(): void
    {
        $db = $this->service(ConnectionInterface::class);
        self::assertInstanceOf(Connection::class, $db);
        $db->getSchemaBuilder()->table('subscriptions', static fn(Blueprint $table) => $table->dropColumn('counted_used_bytes'));
        $this->upgrade();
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
            'type' => OrderType::Purchase,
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

    /**
     * A renewal of the service on `$plan` (the shop's) by `$method`, paid from the wallet and delivered — replacing a
     * renewal ahead, its customer shown it (CustomerRenewal::ahead()) —; the service read again.
     */
    private function renewBy(Subscription $service, RenewalMethod $method, ?Plan $plan = null): Order
    {
        $plan ??= $this->plan;
        $this->service(WalletService::class)->credit($service->user, $plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($service->user, $service, $plan, $method);
        $order->forceFill(['replaces_seen' => CustomerRenewal::ahead($service)->modelKeys()])->save();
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
}

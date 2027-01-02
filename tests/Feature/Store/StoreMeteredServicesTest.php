<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Enums\MeterState;
use App\Modules\Metering\MeteredGates;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Modules\Users\Models\WalletTransaction;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeProvider;
use Tests\Feature\Metering\MeteredServices;
use Tests\HttpTestCase;

/**
 * «پرداخت به ازای مصرف» through the Store API (the website and the mini app alike): a metered service carries its meter —
 * its state by the wallet and support, what it used (charged and not yet), what it cost, its price per GB now (its
 * plan's, else what it was last charged at), its last charge, and about how much more the wallet pays for — and whether
 * its customer may delete it (no order of it open); a service by the term carries none. While it is off for the wallet
 * in a shop that deletes such services after some days, it says when.
 */
final class StoreMeteredServicesTest extends HttpTestCase
{
    use MeteredServices;

    private Website $website;
    private User $ali;
    private Server $server;
    private Plan $usage;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->website = $this->website();
        $this->ali = $this->wallet($this->customer(['telegram_id' => 1001, 'username' => 'ali']), '50000');
        $this->server = $this->sellingServer();
        $this->usage = $this->usagePlan($this->server);
        $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 0, 'payg_delete_after_days' => 0]);
        $this->bearer($this->customerSession($this->ali));
    }

    public function testAMeteredServiceShowsItsMeterAndMayBeDeleted(): void
    {
        $service = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $this->meterOf($service, ['meter_billed_bytes' => 3 * Traffic::GIGABYTE, 'meter_unbilled_bytes' => 1000, 'meter_spent' => '15000.00', 'meter_charged_at' => now()->subMinutes(5)]);
        $this->charge($service, '10000.00', 2 * Traffic::GIGABYTE, now()->subHour());
        $this->charge($service, '5000.00', Traffic::GIGABYTE, now()->subMinutes(5));

        $row = $this->one($service);

        self::assertTrue($row['metered']);
        self::assertSame([
            'state' => MeterState::Running->value,
            'used_bytes' => 3 * Traffic::GIGABYTE + 1000,
            'unbilled_bytes' => 1000,
            'spent' => '15000.00',
            'gb_price' => '5000.00',
            'last_charge' => ['amount' => '5000.00', 'bytes' => Traffic::GIGABYTE, 'at' => '2026-12-12T11:55:00+00:00'],
            'off_at' => null,
            // 50,000 Toman above a stop at 0, at 5,000 a GB.
            'covered_bytes' => 10 * Traffic::GIGABYTE,
            'low' => false,
            'resume_amount' => null,
        ], $row['meter']);
        self::assertTrue($row['deletable']);
        self::assertSame([false, false, false, false], [$row['renewable'], $row['picks_plan'], $row['plan_change'], $row['auto_renew']['offered']], 'never renewed');
        self::assertSame(['traffic' => false, 'time' => false, 'devices' => false], $row['extras']);
        self::assertSame([0, 0, null], [$row['traffic']['limit_bytes'], $row['term']['duration_hours'], $row['removes_at']], 'no quota, no end');

        // The list says the same.
        $listed = array_column($this->decode($this->get($this->storeApi($this->website, '/subscriptions')))['subscriptions'], null, 'name');
        self::assertSame($row['meter'], $listed['ali_m']['meter']);
    }

    public function testTheAgentsTrafficDrawnAloneIsNoChargeOfTheirs(): void
    {
        $service = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        // An agent's shop's meter writes a charge of no Toman when the agent's traffic alone gives something.
        $this->charge($service, '0', 0, now()->subMinutes(30), 5 * Traffic::GIGABYTE);
        self::assertNull($this->one($service)['meter']['last_charge'], 'nothing was taken from their wallet yet');

        $this->charge($service, '5000.00', Traffic::GIGABYTE, now()->subMinutes(20));
        $this->charge($service, '0', 0, now()->subMinutes(10), Traffic::GIGABYTE);
        self::assertSame(['amount' => '5000.00', 'bytes' => Traffic::GIGABYTE, 'at' => '2026-12-12T11:40:00+00:00'], $this->one($service)['meter']['last_charge'], 'the last that took money');
    }

    public function testAServiceByTheTermHasNoMeterAndIsNotTheirsToDelete(): void
    {
        $term = $this->mirrored($this->subscription($this->ali, $this->plan([], $this->server), $this->server, 'ali_t'));

        $row = $this->one($term);

        self::assertSame([false, null, false], [$row['metered'], $row['meter'], $row['deletable']]);
    }

    public function testItsStateFollowsTheWalletAndSupport(): void
    {
        $service = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $off = now()->subDay();

        // Switched off with the wallet over its stop by more than the least charge: the next run switches it on.
        $this->meterOf($service, ['meter_off_at' => $off, 'meter_panel_off' => true]);
        self::assertSame([MeterState::Paused->value, $off->toIso8601String()], $this->stateOf($service));

        self::assertNull($this->one($service)['meter']['resume_amount'], 'no top-up switches it on: it comes on by itself');

        // Within the margin above the stop: off for the wallet still — on again at the stop and the least charge.
        $this->wallet($this->ali, '800');
        self::assertSame([MeterState::OffForBalance->value, '200'], [$this->stateOf($service)[0], $this->one($service)['meter']['resume_amount']]);
        // In debt: off, covering nothing; the debt, then the margin.
        $this->wallet($this->ali, '-2500');
        $row = $this->one($service);
        self::assertSame([MeterState::OffForBalance->value, 0, '3500', false], [$row['meter']['state'], $row['meter']['covered_bytes'], $row['meter']['resume_amount'], $row['meter']['low']]);
        self::assertTrue($row['deletable'], 'deleted whatever the wallet');

        // Frozen with its server, it says what it waits for besides — nothing, once the wallet pays again.
        Subscription::query()->whereKey($service->id)->update(['status' => SubscriptionStatus::Frozen->value, 'frozen_at' => now()]);
        self::assertSame([MeterState::Frozen->value, '3500'], [$this->stateOf($service)[0], $this->one($service)['meter']['resume_amount']]);
        $this->wallet($this->ali, '50000');
        self::assertSame([MeterState::Frozen->value, null], [$this->stateOf($service)[0], $this->one($service)['meter']['resume_amount']]);
        Subscription::query()->whereKey($service->id)->update(['status' => SubscriptionStatus::Active->value, 'frozen_at' => null]);

        // Support's switch wins over the wallet.
        Subscription::query()->whereKey($service->id)->update(['status' => SubscriptionStatus::Disabled->value, 'disabled_at' => now()]);
        self::assertSame(MeterState::Disabled->value, $this->stateOf($service)[0]);
        $this->wallet($this->ali, '0');
        self::assertNull($this->one($service)['meter']['resume_amount'], 'no top-up switches on what support switched off');

        // On, whatever the wallet: what the panel runs.
        Subscription::query()->whereKey($service->id)->update(['status' => SubscriptionStatus::Active->value, 'disabled_at' => null, 'meter_off_at' => null]);
        $this->wallet($this->ali, '0');
        self::assertSame([MeterState::Running->value, null], $this->stateOf($service));
    }

    public function testOffForTheWalletItSaysWhenTheShopDeletesItWhileTheShopDoes(): void
    {
        $service = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $this->wallet($this->ali, '0');
        // The wallet emptied two days ago, the service switched off a day ago.
        WalletTransaction::query()->where('user_id', $this->ali->id)->update(['created_at' => now()->subDays(2)]);
        $this->meterOf($service, ['meter_off_at' => now()->subDay(), 'meter_panel_off' => true]);
        self::assertNull($this->one($service)['removes_at'], 'kept while the shop keeps them');

        $this->botSettings('payg', ['payg_delete_after_days' => 3]);

        self::assertSame('2026-12-14T12:00:00+00:00', $this->one($service)['removes_at'], 'three days after it was switched off');
        $this->meterOf($service, ['meter_off_at' => null, 'meter_panel_off' => false]);
        self::assertNull($this->one($service)['removes_at'], 'on again: kept');

        // Gone from its panel: by whichever rule's date comes first, and by neither while it would be taken back.
        $this->botSettings('expired_services', ['expired_cleanup' => true, 'expired_cleanup_hours' => 240]);
        $this->meterOf($service, ['status' => SubscriptionStatus::Deleted->value, 'ended_at' => now(), 'last_synced_at' => now(), 'meter_off_at' => now()->subDays(5), 'meter_off_reason' => Meter::WALLET]);
        self::assertSame('2026-12-15T12:00:00+00:00', $this->one($service)['removes_at'], 'its days off are over: once it is gone for good');
        $this->botSettings('payg', ['payg_delete_after_days' => 0]);
        self::assertSame('2026-12-22T12:00:00+00:00', $this->one($service)['removes_at'], 'the ended ones\' ten days');
    }

    public function testOnlyTheDaysItsWalletKeptItOffCount(): void
    {
        $service = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $this->meterOf($service, ['meter_off_at' => now()->subDays(5), 'meter_off_reason' => Meter::POOL, 'meter_panel_off' => true]);
        $this->botSettings('payg', ['payg_delete_after_days' => 3]);

        // Off five days for the agent's traffic while the wallet pays: paused, never removed.
        self::assertSame([MeterState::Paused->value, null], [$this->stateOf($service)[0], $this->one($service)['removes_at']]);

        // Off for the wallet: its days count from when it went off for it.
        $this->meterOf($service, ['meter_off_at' => now()->subHour(), 'meter_off_reason' => Meter::WALLET]);
        $this->wallet($this->ali, '0');
        self::assertSame([MeterState::OffForBalance->value, '2026-12-15T11:00:00+00:00'], [$this->stateOf($service)[0], $this->one($service)['removes_at']]);

        // Topped up within the margin above the stop since: off for the wallet still, from when it went off.
        $this->wallet($this->ali, '800');
        self::assertSame('2026-12-15T11:00:00+00:00', $this->one($service)['removes_at']);

        // Support switched it off: never removed by the wallet's days.
        $this->meterOf($service, ['status' => SubscriptionStatus::Disabled->value, 'disabled_at' => now()]);
        self::assertSame([MeterState::Disabled->value, null], [$this->stateOf($service)[0], $this->one($service)['removes_at']]);
    }

    public function testWhatTheWalletCoversIsWhatIsLeftOnceEveryServiceOfTheirsIsPaid(): void
    {
        $this->botSettings('payg', ['payg_warn_gb' => 1]);
        $service = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $other = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_n');
        // The other used half a GB nobody was charged for yet: 2,500 of the 7,000 Toman are its.
        $this->meterOf($other, ['meter_unbilled_bytes' => intdiv(Traffic::GIGABYTE, 2)]);
        $this->wallet($this->ali, '7000');
        self::assertSame([(int) (Traffic::GIGABYTE * 0.9), true], [$this->one($service)['meter']['covered_bytes'], $this->one($service)['meter']['low']]);

        $this->meterOf($service, ['meter_off_at' => now(), 'meter_off_reason' => Meter::WALLET, 'meter_panel_off' => true]);
        $this->wallet($this->ali, '3000');
        self::assertSame([MeterState::OffForBalance->value, '500'], [$this->one($service)['meter']['state'], $this->one($service)['meter']['resume_amount']]);
    }

    public function testARunningOneIsLowByTheShopsOwnReminder(): void
    {
        $service = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $this->wallet($this->ali, '3000');
        self::assertFalse($this->one($service)['meter']['low'], 'the reminder off: never low');

        // Warned under 1 GB at 5,000 Toman: 3,000 pays for less.
        $this->botSettings('payg', ['payg_warn_gb' => 1]);
        self::assertSame([true, (int) (Traffic::GIGABYTE * 3 / 5)], [$this->one($service)['meter']['low'], $this->one($service)['meter']['covered_bytes']]);
        $this->wallet($this->ali, '6000');
        self::assertFalse($this->one($service)['meter']['low']);
        // Off for the wallet: its own notice, not the reminder.
        $this->wallet($this->ali, '0');
        $this->meterOf($service, ['meter_off_at' => now(), 'meter_panel_off' => true]);
        self::assertSame([MeterState::OffForBalance->value, false], [$this->stateOf($service)[0], $this->one($service)['meter']['low']]);
    }

    public function testAnOrderOfItNotFinishedWithHoldsItsDelete(): void
    {
        $service = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        $order = Order::query()->create(['user_id' => $this->ali->id, 'type' => OrderType::Purchase, 'status' => OrderStatus::Failed, 'plan_id' => $this->usage->id, 'server_id' => $this->server->id, 'subscription_id' => $service->id, 'amount' => '0.00']);

        self::assertFalse($this->one($service)['deletable']);

        $order->forceFill(['status' => OrderStatus::Fulfilled])->save();
        self::assertTrue($this->one($service)['deletable']);
    }

    public function testItsPriceIsItsPlansElseWhatItWasLastChargedAt(): void
    {
        $service = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m', ['meter_gb_price' => '4000.00']);
        self::assertSame('5000.00', $this->one($service)['meter']['gb_price'], "its plan's as last worked out");

        Subscription::query()->whereKey($service->id)->update(['plan_id' => null]);
        $meter = $this->one($service)['meter'];
        self::assertSame(['4000.00', null, 12 * Traffic::GIGABYTE + intdiv(Traffic::GIGABYTE, 2)], [$meter['gb_price'], $meter['last_charge'], $meter['covered_bytes']], 'without a plan, what it was last charged at');

        Subscription::query()->whereKey($service->id)->update(['meter_gb_price' => null]);
        $meter = $this->one($service)['meter'];
        self::assertSame([null, 0], [$meter['gb_price'], $meter['covered_bytes']], 'neither known: nothing covered');
    }

    public function testAUsagePlanIsOfferedWithItsPricePerGbAndItsPriceAsACreationFee(): void
    {
        $fee = $this->usagePlan($this->server, ['name' => 'مصرفی با هزینه ساخت', 'price' => '20000.00', 'gb_price' => '4000.00']);

        $listed = array_column(array_merge(...array_column($this->decode($this->get($this->storeApi($this->website, '/plans')))['groups'], 'plans')), null, 'name');

        $plan = $listed['مصرفی با هزینه ساخت'];
        self::assertSame(['usage', '4000.00', '20000.00', '20000.00', 0, 0, 0], [$plan['billing'], $plan['gb_price'], $plan['price'], $plan['offer_price'], $plan['traffic_gb'], $plan['duration_hours'], $plan['duration_days']]);
        self::assertSame(['usage', '5000.00', '0.00', '0.00'], [$listed['مصرفی']['billing'], $listed['مصرفی']['gb_price'], $listed['مصرفی']['price'], $listed['مصرفی']['offer_price']], 'no creation fee');
        self::assertSame($plan, $this->decode($this->get($this->storeApi($this->website, "/plans/{$fee->id}")))['plan'], 'read alone the same');

        // Off in the shop's settings: none is offered.
        $this->botSettings('payg', ['payg_enabled' => false]);
        self::assertSame([], array_merge(...array_column($this->decode($this->get($this->storeApi($this->website, '/plans')))['groups'], 'plans')));
    }

    public function testADeleteItsPanelDoesNotAnswerIsRefusedInTheCustomersWords(): void
    {
        $service = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m');
        FakeProvider::$down = [$this->server->id];

        $this->assertRefusedUnder('status', MeteredGates::PANEL_DOWN_CUSTOMER, $this->postJson($this->storeApi($this->website, "/subscriptions/{$service->id}/delete")));
        self::assertTrue($this->one($service)['deletable'], 'it stays, theirs to delete later');
    }

    /** @return iterable<string, array{list<string>}> The states the list's services stand in, one after another. */
    public static function metersOfTheList(): iterable
    {
        yield 'off for the wallet' => [[MeterState::OffForBalance->value]];
        yield 'paused' => [[MeterState::Paused->value]];
        yield 'on' => [[MeterState::Running->value]];
        yield 'each of them' => [[MeterState::OffForBalance->value, MeterState::Paused->value, MeterState::Running->value]];
    }

    /**
     * The list reads what its metered services share once — their customers with their wallets, their last charges and
     * open orders, the shop's settings —: twenty such services, whatever their state, cost the reads one of each does.
     *
     * @param list<string> $states
     */
    #[DataProvider('metersOfTheList')]
    public function testTheListReadsAsManyQueriesForTwentyMeteredServicesAsForOne(array $states): void
    {
        $this->botSettings('payg', ['payg_delete_after_days' => 3, 'payg_warn_gb' => 1]);
        // Above the stop by less than the least charge: off still for what the wallet switched off, enough for the rest.
        $this->wallet($this->ali, '800');
        $add = function (int $n) use ($states): void {
            $service = $this->meteredService($this->ali, $this->usage, $this->server, "ali_{$n}");
            $this->charge($service, '5000.00', Traffic::GIGABYTE, now()->subDay());
            $state = $states[$n % count($states)];
            if ($state !== MeterState::Running->value) {
                $this->meterOf($service, ['meter_off_at' => now()->subDay(), 'meter_off_reason' => $state === MeterState::Paused->value ? Meter::POOL : Meter::WALLET, 'meter_panel_off' => true]);
            }
        };
        array_map($add, array_keys($states));

        $few = $this->queriesOfTheList($states);
        array_map($add, range(count($states), 19));
        $twenty = $this->queriesOfTheList($states);

        self::assertSame([count($states), 20], [$few['rows'], $twenty['rows']]);
        self::assertSame($few['queries'], $twenty['queries'], "flat:\n" . implode("\n", $twenty['log']));
    }

    /** Topped up since the wallet switched them off, waiting for the next run: what the wallet has left is read once for all. */
    public function testServicesAboutToComeOnAgainAfterATopUpCostTheListNoQueryEach(): void
    {
        $this->botSettings('payg', ['payg_delete_after_days' => 3, 'payg_warn_gb' => 1]);
        $add = function (int $n): void {
            $service = $this->meteredService($this->ali, $this->usage, $this->server, "ali_{$n}");
            $this->charge($service, '5000.00', Traffic::GIGABYTE, now()->subDay());
            $this->meterOf($service, ['meter_off_at' => now()->subDay(), 'meter_off_reason' => Meter::WALLET, 'meter_panel_off' => true]);
        };
        $add(0);
        $few = $this->queriesOfTheList([MeterState::Paused->value]);
        array_map($add, range(1, 5));

        $more = $this->queriesOfTheList([MeterState::Paused->value]);

        self::assertSame([1, 6, $few['queries']], [$few['rows'], $more['rows'], $more['queries']], implode("\n", $more['log']));
        self::assertCount(1, array_filter($more['log'], static fn(string $query): bool => str_contains($query, '"meter_unbilled_bytes" > ?')), 'what their services owe: one read, however many');
    }

    /**
     * `GET /subscriptions` answered, its services in `$states` one after another: its rows, and the reads it took — the
     * writes left out (the session's sign of life is written at most once a while, whatever the list).
     *
     * @param list<string> $states
     * @return array{rows: int, queries: int, log: list<string>}
     */
    private function queriesOfTheList(array $states): array
    {
        $db = $this->db();
        $db->flushQueryLog();
        $db->enableQueryLog();
        try {
            $rows = $this->decode($this->get($this->storeApi($this->website, '/subscriptions')))['subscriptions'];
            $log = array_values(array_filter(array_column($db->getQueryLog(), 'query'), static fn(string $query): bool => str_starts_with(ltrim($query), 'select')));
        } finally {
            $db->disableQueryLog();
            $db->flushQueryLog();
        }
        foreach ($rows as $row) {
            $state = $states[(int) substr($row['name'], 4) % count($states)];
            self::assertSame(
                $state === MeterState::OffForBalance->value ? [$state, '2026-12-14T12:00:00+00:00', '200', false] : [$state, null, null, $state === MeterState::Running->value],
                [$row['meter']['state'], $row['removes_at'], $row['meter']['resume_amount'], $row['meter']['low']],
                "{$row['name']}: off for the wallet, deleted 3 days after; paused; or on, the wallet low",
            );
            self::assertSame('5000.00', $row['meter']['last_charge']['amount'] ?? null, $row['name']);
        }

        return ['rows' => count($rows), 'queries' => count($log), 'log' => $log];
    }

    /** @return array<string, mixed> The service as `GET /subscriptions/{id}` answers it. */
    private function one(Subscription $service): array
    {
        return $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$service->id}")))['subscription'];
    }

    /** @return array{string, string|null} Its meter's state and since when it is off. */
    private function stateOf(Subscription $service): array
    {
        $meter = $this->one($service)['meter'];

        return [$meter['state'], $meter['off_at']];
    }

    /**
     * The service's meter columns as the meter would have left them.
     *
     * @param array<string, mixed> $values
     */
    private function meterOf(Subscription $service, array $values): void
    {
        Subscription::query()->whereKey($service->id)->update($values);
    }

    /** A charge of the service's, `$pool` bytes drawn from an agent's traffic. */
    private function charge(Subscription $service, string $amount, int $bytes, Carbon $at, int $pool = 0): void
    {
        (new UsageCharge())->forceFill(['bot_id' => $service->bot_id, 'user_id' => $service->user_id, 'subscription_id' => $service->id, 'server_id' => $service->server_id, 'bytes' => $bytes, 'amount' => $amount, 'gb_price' => '5000.00', 'pool_bytes' => $pool, 'created_at' => $at])->save();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Core\Scheduling\Budget;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\MeteredGates;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Metering\Tasks\RollupUsageTask;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\Models\Server;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\MoveException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceCleanup;
use App\Modules\Subscriptions\Tasks\CleanupServicesTask;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\Deadlocks;

/**
 * What a metered service's readings are held to when a panel, a clock or the database goes wrong: a client gone from its
 * panel and there again is metered on, and never left working for nobody; a time kept while the server's clock was ahead
 * holds up no reading, charge or switch; a count no client could have used waits for a second reading, and is neither
 * billed on one nor lost at a delete or a move; a reading whose write met a deadlock is written again.
 */
final class MeterReadingsTest extends DatabaseTestCase
{
    use Deadlocks;
    use MeteredServices;

    private const GB = Traffic::GIGABYTE;
    private const MB = Traffic::MEGABYTE;

    private User $ali;
    private Server $server;
    private Plan $plan;
    private ProvisioningService $provisioning;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->logs();
        $this->server = $this->sellingServer();
        $this->plan = $this->usagePlan($this->server);
        $this->ali = $this->wallet($this->customer(['username' => 'ali']), '1000000');
        $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 0]);
        $this->provisioning = $this->service(ProvisioningService::class);
    }

    // —— A client gone from its panel, and there again ——

    public function testAClientGoneFromItsPanelAndThereAgainIsMeteredOn(): void
    {
        $service = $this->used(self::GB);
        $client = $this->goes($service);
        self::assertSame([SubscriptionStatus::Deleted, '2026-12-12 12:01:00'], [$service->status, $service->ended_at?->format('Y-m-d H:i:s')]);

        // Its panel is restored from an older backup, and two days later from a newer one: the client works again.
        Carbon::setTestNow(Carbon::now()->addDays(2));
        FakeProvider::put($this->server, $client);
        $this->clientUsed($service, 4 * self::GB);
        $this->minute();

        $service->refresh();
        self::assertSame([SubscriptionStatus::Active, null, null], [$service->status, $service->ended_at, $service->meter_off_at]);
        self::assertSame([4 * self::GB, 4 * self::GB], [$service->meter_counter_bytes, $service->meter_billed_bytes], 'from where it was: what it used meanwhile is charged, each byte once');
        self::assertTrue($this->logs()->hasWarningThatContains('again after its panel had lost it'), 'and the log says so');
    }

    public function testOneThereAgainFollowsItsCustomersWalletAndSupportsSwitch(): void
    {
        $service = $this->used(self::GB);
        $client = $this->goes($service);
        $this->wallet($this->ali, '0');
        FakeProvider::put($this->server, $client);

        $this->minute();
        self::assertSame([SubscriptionStatus::Active, Meter::WALLET], [$service->refresh()->status, $service->meter_off_reason]);
        self::assertFalse($this->client($service)->enabled, 'nothing to pay with: off in the run that found it');

        $this->provisioning->setEnabled($service, false);
        $client = $this->goes($service);
        $this->wallet($this->ali, '50000');
        FakeProvider::put($this->server, $client);
        $this->minute();
        self::assertSame(SubscriptionStatus::Disabled, $service->refresh()->status, 'switched off by support, before it went: still so');
        self::assertFalse($this->client($service)->enabled);
    }

    public function testOneGoneForLongIsNotTakenBackThoughWhatItUsedIsChargedAtItsDelete(): void
    {
        $service = $this->used(self::GB);
        $client = $this->goes($service);
        // Read again meanwhile, it is gone since it first was.
        Carbon::setTestNow(Carbon::now()->addDays(2));
        $this->minute();
        $this->provisioning->inspect($service->refresh());
        Carbon::setTestNow(Carbon::now()->addDays(2));
        FakeProvider::put($this->server, $client);
        $this->clientUsed($service, 3 * self::GB);

        $this->minute();
        $this->provisioning->inspect($service->refresh());
        self::assertSame(SubscriptionStatus::Deleted, $service->refresh()->status, 'four days gone: its customer was told so, and may have bought another');

        self::assertTrue($this->provisioning->delete($service));
        self::assertSame([['server' => $this->server->id, 'name' => 'ali_1']], FakeProvider::$deleted, 'its client does not work on for nobody');
        self::assertSame([3 * self::GB, '985000.00'], [(int) UsageCharge::query()->sum('bytes'), $this->ali->refresh()->balance()]);
    }

    public function testADeleteOfOneGoneAsksItsPanelAllTheSame(): void
    {
        $service = $this->used(self::GB);
        $client = $this->goes($service);
        FakeProvider::$down = [$this->server->id];
        self::assertSame(['status' => [MeteredGates::PANEL_DOWN]], $this->refusedWith(fn() => $this->provisioning->delete($service)), 'a panel that does not answer cannot say it is gone still');

        FakeProvider::$down = [];
        Carbon::setTestNow(Carbon::now()->addHour());
        FakeProvider::put($this->server, $client);
        self::assertTrue($this->provisioning->delete($service->refresh()));
        self::assertSame([['server' => $this->server->id, 'name' => 'ali_1']], FakeProvider::$deleted);
        self::assertNull(Subscription::query()->find($service->id));
    }

    public function testARuleThatRemovesTheOnesGoneLooksForThemFirst(): void
    {
        [$back, $gone] = [$this->used(self::GB), $this->used(self::GB, 'ali_2')];
        $client = $this->goes($back);
        $this->goes($gone);
        FakeProvider::put($this->server, $client);
        $still = static fn(Subscription $held): bool => $held->status === SubscriptionStatus::Deleted;

        self::assertFalse($this->provisioning->deleteIf($back, $still));
        self::assertSame(SubscriptionStatus::Active, $back->refresh()->status, 'there again: taken back, not removed');
        self::assertTrue($this->provisioning->deleteIf($gone, $still));
        self::assertSame([], FakeProvider::$deleted);
    }

    public function testOneTheShopTookOffItsPanelIsNeverTakenBack(): void
    {
        $service = $this->used(self::GB);
        $client = $this->client($service);
        // An order opened for it while its client was deleted keeps the row.
        $asked = 0;
        self::assertFalse($this->provisioning->deleteIf($service, static function () use (&$asked): bool {
            return ++$asked === 1;
        }));
        self::assertSame([SubscriptionStatus::Deleted, null], [$service->refresh()->status, $service->last_synced_at]);

        FakeProvider::put($this->server, $client);
        $this->minute();
        $this->provisioning->inspect($service);
        self::assertSame(SubscriptionStatus::Deleted, $service->refresh()->status);
    }

    public function testAServerIsReadNoMoreOftenForTheOnesGone(): void
    {
        $services = array_map(fn(int $i): Subscription => $this->used(self::GB, "ali_{$i}"), range(1, 5));
        $this->goes($services[0]);
        $this->goes($services[1]);
        $calls = [];
        FakeProvider::$onCall = static function (int $server, string $call) use (&$calls): void {
            $calls[] = $call;
        };

        $this->minute();
        self::assertSame(['listClients'], $calls, 'the list it reads anyway says whether they are back');

        FakeProvider::$onCall = null;
        Carbon::setTestNow(Carbon::now()->addSeconds(ProvisioningService::BACK_WITHIN_SECONDS + 60));
        $calls = [];
        FakeProvider::$onCall = static function (int $server, string $call) use (&$calls): void {
            $calls[] = $call;
        };
        $this->minute();
        self::assertSame(['findClient', 'findClient', 'findClient'], $calls, 'gone for long: not read any more');
    }

    public function testAPanelThatCannotListIsAskedForAFewOfTheOnesGoneEachRun(): void
    {
        FakeProvider::$lists = false;
        $services = array_map(fn(int $i): Subscription => $this->used(self::GB, "ali_{$i}"), range(1, 10));
        $clients = array_map(fn(Subscription $service): ClientInfo => $this->goes($service), array_slice($services, 0, 7));
        $asked = 0;
        FakeProvider::$onCall = static function (int $server, string $call) use (&$asked): void {
            $asked += $call === 'findClient' ? 1 : 0;
        };
        $this->minute();
        self::assertSame(3 + 3, $asked, 'the three it has, and three of the seven gone');

        FakeProvider::$onCall = null;
        foreach ($clients as $client) {
            FakeProvider::put($this->server, $client);
        }
        // Any three each time; never passed by for good.
        for ($run = 0; $run < 100 && Subscription::query()->where('status', SubscriptionStatus::Deleted)->exists(); $run++) {
            $this->minute();
        }
        foreach ($services as $service) {
            self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);
        }
    }

    public function testOneTheShopTookOffItsPanelWhileAListWasReadKeepsNoReading(): void
    {
        $services = array_map(fn(int $i): Subscription => $this->used(self::GB, "ali_{$i}"), range(1, 4));
        FakeProvider::$whileListing = function () use ($services): void {
            FakeProvider::$whileListing = null;
            $asked = 0;
            $this->provisioning->deleteIf(Subscription::query()->findOrFail($services[0]->id), static function () use (&$asked): bool {
                return ++$asked === 1;
            });
        };

        $this->minute();

        self::assertSame([SubscriptionStatus::Deleted, null], [$services[0]->refresh()->status, $services[0]->last_synced_at]);
    }

    public function testNoTimerRemovesOneGoneWhileItWouldBeTakenBack(): void
    {
        $this->botSettings('expired_services', ['expired_cleanup' => true, 'expired_cleanup_hours' => 24]);
        $this->botSettings('payg', ['payg_delete_after_days' => 1]);
        [$ended, $unpaid] = [$this->used(self::GB), $this->used(self::GB, 'ali_2')];
        $client = $this->goes($ended);
        $this->wallet($this->ali, '0');
        $this->minute();
        Carbon::setTestNow(Carbon::now()->addHours(23));
        $gone = Carbon::now();
        $this->goes($unpaid);
        self::assertNotNull($unpaid->meter_off_at, 'off for the wallet, then gone');
        $timers = function (): void {
            $this->service(CleanupServicesTask::class)->run();
            $this->service(RollupUsageTask::class)->run();
        };
        $dates = fn(Subscription $service): array => array_map(static fn(?Carbon $at): ?string => $at?->format('m-d H:i'), [
            $this->service(ServiceCleanup::class)->removesAt($service),
            $this->service(MeteringSettings::class)->removesAt($service, $this->ali->refresh()),
        ]);
        self::assertSame(['12-15 12:02', null], $dates($ended->refresh()), 'three days after it went, not one');
        self::assertSame([$until = $gone->copy()->addDays(3)->format('m-d H:i'), $until], $dates($unpaid->refresh()), 'by either rule');

        Carbon::setTestNow('2026-12-15 11:00:00');
        self::assertCount(0, $this->service(ServiceCleanup::class)->due(Carbon::now()), 'nor taken up, in the place of one whose time came');
        $timers();
        self::assertNotNull($unpaid->fresh());
        FakeProvider::put($this->server, $client);
        $this->minute();
        self::assertSame(SubscriptionStatus::Active, $ended->refresh()->status, 'there again within the three days: metered on');
        self::assertFalse($this->client($ended)->enabled, 'and off, as its wallet has it');

        Carbon::setTestNow($gone->copy()->addDays(3)->addMinute());
        $timers();
        self::assertNull($unpaid->fresh(), 'gone for good: its row goes');
    }

    public function testAPanelBackAtAnOlderBackupBillsNothingTwice(): void
    {
        $service = $this->used(60 * self::GB);
        $before = $this->ali->refresh()->balance();
        foreach ([20 * self::GB, 20 * self::GB + 100 * self::MB, 20 * self::GB + 300 * self::MB] as $count) {
            $this->clientUsed($service, $count);
            $this->minute();
        }

        self::assertSame([60 * self::GB + 300 * self::MB, 20 * self::GB + 300 * self::MB], [$service->refresh()->meteredBytes(), $service->meter_counter_bytes]);
        self::assertSame(1464, (int) $before - (int) $this->ali->refresh()->balance(), '300 MB at 5,000 Toman a GB');
    }

    // —— A clock that was ahead ——

    public function testAReadingKeptWhileTheClockWasAheadHoldsUpNone(): void
    {
        [$grown, $same] = [$this->used(self::GB), $this->used(self::GB, 'ali_2')];
        $this->clientUsed($grown, 3 * self::GB);
        Subscription::query()->update(['last_synced_at' => Carbon::now()->addMonth()]);

        $this->minute();

        $now = Carbon::now()->subMinute()->format('Y-m-d H:i:s');
        self::assertSame([3 * self::GB, $now], [$grown->refresh()->meter_billed_bytes, $grown->last_synced_at?->format('Y-m-d H:i:s')]);
        self::assertSame($now, $same->refresh()->last_synced_at?->format('Y-m-d H:i:s'), 'one with nothing new too');
    }

    public function testAReadingAMomentNewerStillStands(): void
    {
        $service = $this->used(self::GB);
        $this->clientUsed($service, 3 * self::GB);
        Subscription::query()->update(['last_synced_at' => Carbon::now()->addSeconds(5)]);

        $this->provisioning->inspect($service->refresh());

        self::assertSame(self::GB, $service->refresh()->meter_counter_bytes, 'another process read it later: this older answer is dropped');
    }

    public function testATimeOfItsOwnThatLiesAheadHoldsTheMeterUpNoLonger(): void
    {
        // Charged, switched off, and its client last switched on again, "next month".
        $ahead = Carbon::now()->addMonth();
        [$owing, $on, $off] = [$this->used(self::GB), $this->used(self::GB, 'ali_2'), $this->used(self::GB, 'ali_3')];
        $owing->forceFill(['meter_charged_at' => $ahead, 'meter_unbilled_bytes' => 100 * self::MB])->save();
        $on->forceFill(['meter_panel_off' => true])->save();
        FakeProvider::mirror($on->refresh(), enabled: false);
        $this->clientUsed($on, self::GB);
        $this->service(Settings::class)->set('metering.switches_asked', [$on->id => [6, $ahead->getTimestamp(), false, false]]);

        $this->minute();
        self::assertSame(0, $owing->refresh()->meter_unbilled_bytes >> 20, 'its day since the last charge is not waited for');
        self::assertTrue($this->client($on)->enabled);

        $this->wallet($this->ali, '0');
        $off->refresh()->forceFill(['meter_off_at' => $ahead, 'meter_off_reason' => Meter::WALLET, 'meter_panel_off' => true])->save();
        FakeProvider::mirror($off->refresh(), enabled: false);
        $this->clientUsed($off, self::GB);
        $now = Carbon::now()->format('Y-m-d H:i:s');
        $this->minute();
        self::assertSame([$now, Meter::WALLET], [$off->refresh()->meter_off_at?->format('Y-m-d H:i:s'), $off->meter_off_reason], 'the days it is kept off count from now');
    }

    // —— A count no client could have used ——

    public function testACountThatJumpsPastAnyLineIsBilledOnlyOnceReadTwice(): void
    {
        $service = $this->used(2 * self::GB);
        self::assertSame('990000.00', $this->ali->refresh()->balance());

        // For a minute its panel says 5,000 GB, then its own count again.
        $this->clientUsed($service, 5000 * self::GB);
        $this->minute();
        self::assertSame(['990000.00', null], [$this->ali->refresh()->balance(), $service->refresh()->meter_off_at]);
        $this->clientUsed($service, 2 * self::GB + 512 * self::MB);
        $this->minute();
        self::assertSame(2 * self::GB + 512 * self::MB, $service->refresh()->meteredBytes(), 'what it used since, and no reset seen in it');

        // One that is there the next minute too was used, and is paid for.
        $this->clientUsed($service, 150 * self::GB);
        $this->minute();
        self::assertSame(2 * self::GB + 512 * self::MB, $service->refresh()->meteredBytes());
        $this->clientUsed($service, 151 * self::GB);
        $this->minute();
        self::assertSame(151 * self::GB, $service->refresh()->meteredBytes());
        self::assertSame('245000.00', $this->ali->refresh()->balance());
    }

    public function testTheSyncAndTheMeterSecondsApartDoNotConfirmOneWrongCount(): void
    {
        $service = $this->used(2 * self::GB);
        $this->clientUsed($service, 5000 * self::GB);
        $this->provisioning->syncServer($this->server);
        Carbon::setTestNow(Carbon::now()->addSeconds(5));

        $this->minute();

        self::assertSame(2 * self::GB, $service->refresh()->meteredBytes());
    }

    public function testWhatALongOutageHidIsBilledAtItsFirstReading(): void
    {
        $service = $this->used(2 * self::GB);
        // 150 GB in two hours is a hundred and sixty Mbit/s.
        Carbon::setTestNow(Carbon::now()->addHours(2));
        $this->clientUsed($service, 152 * self::GB);

        $this->minute();

        self::assertSame(152 * self::GB, $service->refresh()->meter_billed_bytes);
    }

    public function testAHeldCountIsNeitherChargedNorLostAtADeleteOrAMove(): void
    {
        $target = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $target);
        $service = $this->used(2 * self::GB);
        $this->clientUsed($service, 150 * self::GB);

        self::assertSame(['status' => [MeteredGates::PANEL_DOWN]], $this->refusedWith(fn() => $this->provisioning->delete($service)));
        self::assertFalse($this->provisioning->deleteIf($service->refresh(), static fn(): bool => true));
        try {
            $this->provisioning->move($service->refresh(), $target, leavePrevious: false);
            self::fail('Moved with its last count unsure.');
        } catch (MoveException $e) {
            self::assertStringContainsString('باید یک بار دیگر خوانده شود', $e->getMessage());
        }
        self::assertSame([], FakeProvider::$deleted);

        Carbon::setTestNow(Carbon::now()->addMinute());
        self::assertTrue($this->provisioning->delete($service->refresh()));
        self::assertSame(150 * self::GB, (int) UsageCharge::query()->sum('bytes'));
    }

    // —— A write that met a deadlock ——

    public function testAReadingWhoseWriteMetADeadlockIsWrittenAgain(): void
    {
        $service = $this->used(self::GB);
        $this->clientUsed($service, 2 * self::GB);
        $this->swap(ConnectionInterface::class, $this->outermost(), ProvisioningService::class);
        $met = $this->deadlockOn('update ' . self::sqlTable('subscriptions'));

        $this->service(ProvisioningService::class)->inspect($service);

        self::assertSame(1, $met(), 'the write met one');
        self::assertSame(2 * self::GB, $service->refresh()->meter_counter_bytes);
    }

    /** On a panel asked for each, one whose reading breaks every time had its turn: a run cut short there leaves the next to others. */
    public function testOneThatCannotBeReadIsNotAskedForFirstEveryMinute(): void
    {
        [$broken, $next] = [$this->meteredService($this->ali, $this->plan, $this->server, 'ali_1'), $this->meteredService($this->ali, $this->plan, $this->server, 'ali_2')];
        $read = [];
        $this->db()->beforeExecuting(static function (string $query, array $bindings) use (&$read, $broken): void {
            if (str_starts_with($query, 'update ' . self::sqlTable('subscriptions')) && str_contains($query, '"last_synced_at" = ')) {
                $read[] = $id = $bindings[substr_count($query, '?', 0, (int) strpos($query, '"id" = ?'))];
                if ($id === $broken->id) {
                    // It took the run's whole time, too.
                    Budget::setTestNow(microtime(true) + 3600);
                    throw new \LogicException('nobody foresaw this');
                }
            }
        });

        foreach ([1, 2] as $minute) {
            Budget::setTestNow(null);
            Carbon::setTestNow(Carbon::now()->addMinute());
            $this->service(MeterUsageTask::class)->run();
        }

        self::assertSame([$broken->id, $next->id], array_slice($read, 0, 2), 'the second run began with the other');
    }

    public function testADeadlockOverOneServiceDoesNotStopTheSyncOfItsServer(): void
    {
        [$first, $second] = [$this->used(self::GB), $this->used(self::GB, 'ali_2')];
        $this->clientUsed($first, 2 * self::GB);
        $this->clientUsed($second, 2 * self::GB);
        $met = $this->deadlockOn('update ' . self::sqlTable('subscriptions'));

        $this->provisioning->syncServer($this->server);

        self::assertSame(1, $met());
        self::assertSame([self::GB, 2 * self::GB], [$first->refresh()->meter_counter_bytes, $second->refresh()->meter_counter_bytes]);
        self::assertTrue($this->logs()->hasErrorThatContains('Could not read subscription'), 'and it is said');
        $this->provisioning->syncServer($this->server);
        self::assertSame(2 * self::GB, $first->refresh()->meter_counter_bytes, 'the next read brings it');
    }

    // —— A change of owner ——

    public function testSeveralServicesOfOneOwnerAreRelabelledTogether(): void
    {
        $this->used(self::GB);
        $this->used(self::GB, 'ali_2');

        $this->provisioning->relabelServicesOf($this->ali);

        self::assertSame(['ali_1', 'ali_2'], array_map(static fn(ClientSpec $spec): string => $spec->name, FakeProvider::$updated));
    }

    /** A metered service of Ali's whose client used `$bytes`, read and charged. */
    private function used(int $bytes, string $name = 'ali_1'): Subscription
    {
        $service = $this->meteredService($this->ali, $this->plan, $this->server, $name);
        $this->clientUsed($service, $bytes);
        $this->minute();

        return $service->refresh();
    }

    /** The service's client gone from its panel, as the next read finds: what it was. */
    private function goes(Subscription $service): ClientInfo
    {
        $client = $this->client($service);
        unset(FakeProvider::$clients[$this->server->id][$service->remote_name]);
        $this->minute();
        $service->refresh();

        return $client;
    }

    private function client(Subscription $service): ClientInfo
    {
        return FakeProvider::$clients[$this->server->id][$service->remote_name] ?? self::fail("No client {$service->remote_name} on the panel.");
    }

    /** A run of the meter, a minute after what was before it. */
    private function minute(): void
    {
        $this->service(MeterUsageTask::class)->run();
        self::assertFalse($this->logs()->hasErrorRecords(), 'nothing failed and was logged');
        Carbon::setTestNow(Carbon::now()->addMinute());
    }
}

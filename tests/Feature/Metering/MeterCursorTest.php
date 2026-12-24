<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\MeteredGates;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * Where a metered service's usage is learnt (ProvisioningService): every read of its client moves its meter on — growth,
 * a count started afresh, a GB-rounding panel reading a little less — in the write that keeps the answer, never over a
 * charge made meanwhile, and a change's write that lost its hold leaves the meter alone. A sale of a usage plan is metered
 * from its new client (switched off while the wallet is at the stop line); a move charges the old client and goes on
 * from the new; a delete reads and charges the last usage first — refused while the panel does not answer, or to leave
 * the client on its panel; support's switch and a new link mind the balance's switch.
 */
final class MeterCursorTest extends DatabaseTestCase
{
    use MeteredServices;

    private const GB = Traffic::GIGABYTE;

    private User $ali;
    private Server $server;
    private Plan $plan;
    private ProvisioningService $provisioning;
    private Meter $meter;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->server = $this->sellingServer();
        $this->plan = $this->usagePlan($this->server);
        $this->ali = $this->customer(['username' => 'ali']);
        $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 0]);
        $this->provisioning = $this->service(ProvisioningService::class);
        $this->meter = $this->service(Meter::class);
        $this->wallet($this->ali, '100000');
    }

    public function testASyncMetersWhatTheCountGrewBy(): void
    {
        $service = $this->metered('ali_1');
        $this->used('ali_1', self::GB);
        $this->provisioning->syncServer($this->server);
        $this->assertMeter($service, self::GB, self::GB);

        $this->used('ali_1', (int) (2.5 * self::GB));
        $this->provisioning->syncServer($this->server);
        $this->assertMeter($service, (int) (2.5 * self::GB), (int) (2.5 * self::GB));
    }

    public function testACountStartedAfreshIsUsedFromItsFirstReadingOn(): void
    {
        $service = $this->metered('ali_1', ['meter_counter_bytes' => 10 * self::GB, 'meter_unbilled_bytes' => 7, 'download_bytes' => 10 * self::GB]);
        $this->used('ali_1', self::GB);

        $this->provisioning->syncServer($this->server);
        $this->assertMeter($service, 10 * self::GB, 7, 'a drop seen once may be the panel\'s dip: nothing yet');

        $this->used('ali_1', (int) (1.5 * self::GB));
        $this->provisioning->syncServer($this->server);
        $this->assertMeter($service, (int) (1.5 * self::GB), 7 + (int) (0.5 * self::GB), 'seen again and grown: another count, used from its first reading on');
    }

    public function testADipToNothingAndBackBillsOnce(): void
    {
        $service = $this->metered('ali_1', ['meter_counter_bytes' => 10 * self::GB, 'download_bytes' => 10 * self::GB]);
        foreach ([0, -4096, self::GB, 10 * self::GB + Traffic::MEGABYTE] as $reading) {
            $this->used('ali_1', $reading);
            $this->provisioning->syncServer($this->server);
        }

        $this->assertMeter($service, 10 * self::GB + Traffic::MEGABYTE, Traffic::MEGABYTE, 'the panel lost its count, dipped, came back: one MB used');
    }

    public function testCountersOutOfRangeAreKeptInRangeAndNeverBreakTheRead(): void
    {
        $service = $this->metered('ali_1');
        $client = FakeProvider::$clients[$this->server->id]['ali_1'];
        FakeProvider::put($this->server, new ClientInfo(name: 'ali_1', enabled: true, uploadBytes: PHP_INT_MAX, downloadBytes: PHP_INT_MAX, totalBytes: 0, expiry: $client->expiry, subscriptionUrl: $client->subscriptionUrl));

        $this->provisioning->syncServer($this->server);

        $service->refresh();
        self::assertSame([2 ** 60, 2 ** 60], [$service->upload_bytes, $service->download_bytes], 'kept as the most a counter is');
        self::assertSame([0, 0], [$service->meter_counter_bytes, $service->meter_unbilled_bytes], 'no reading: no exabyte is billed for a panel\'s error');

        FakeProvider::put($this->server, new ClientInfo(name: 'ali_1', enabled: true, uploadBytes: -7, downloadBytes: -1, totalBytes: 0, expiry: $client->expiry, subscriptionUrl: $client->subscriptionUrl));
        $this->provisioning->syncServer($this->server);
        $service->refresh();
        self::assertSame([0, 0, 0], [$service->upload_bytes, $service->download_bytes, $service->meter_counter_bytes], 'below zero is nothing: no reading');

        // The panel counts right again: only what it really counts is used.
        $this->used('ali_1', self::GB);
        $this->provisioning->syncServer($this->server);
        $this->assertMeter($service, self::GB, self::GB, 'metered from where it was');
    }

    public function testAReadingALittleLessLeavesTheCursorWhereItWas(): void
    {
        $service = $this->metered('ali_1', ['meter_counter_bytes' => 10 * self::GB]);
        $this->used('ali_1', (int) (9.7 * self::GB));
        $this->provisioning->syncServer($this->server);
        $this->assertMeter($service, 10 * self::GB, 0, 'a GB-rounding panel read less: nothing used, nothing given back');

        $this->used('ali_1', (int) (10.25 * self::GB));
        $this->provisioning->syncServer($this->server);
        $this->assertMeter($service, (int) (10.25 * self::GB), (int) (0.25 * self::GB));
    }

    public function testAServiceNotMeteredKeepsNoMeter(): void
    {
        $plain = $this->mirrored($this->subscription($this->ali, $this->plan([], $this->server), $this->server, 'ali_9'));
        $this->used('ali_9', 3 * self::GB);

        $this->provisioning->syncServer($this->server);

        $plain->refresh();
        self::assertSame(3 * self::GB, $plain->usedBytes());
        self::assertSame([0, 0], [$plain->meter_counter_bytes, $plain->meter_unbilled_bytes]);
    }

    public function testAChargeBetweenAReadAndItsWriteIsNeverWrittenOver(): void
    {
        $service = $this->metered('ali_1', ['meter_counter_bytes' => self::GB, 'meter_unbilled_bytes' => self::GB]);
        $this->used('ali_1', 2 * self::GB);
        // The meter charges the GB unbilled while the sync holds its list: its write must not put the GB back.
        FakeProvider::$whileListing = function () use ($service): void {
            $this->meter->settle(Subscription::query()->findOrFail($service->id), forced: true);
            FakeProvider::$whileListing = null;
        };

        $this->provisioning->syncServer($this->server);

        $this->assertMeter($service, self::GB, 0, 'the sync read before the charge: its write lets the charge stand');
        self::assertSame(self::GB, $service->meter_billed_bytes);

        $this->provisioning->syncServer($this->server);
        $this->assertMeter($service, 2 * self::GB, self::GB, 'the next read brings the growth, once');
        self::assertSame(2 * self::GB, $service->meter_billed_bytes + $service->meter_unbilled_bytes);
    }

    public function testAChangesWriteGoesOnFromTheMeterAsItIsUnderItsLock(): void
    {
        $service = $this->metered('ali_1', ['meter_counter_bytes' => self::GB, 'meter_unbilled_bytes' => self::GB]);
        $this->used('ali_1', 3 * self::GB);
        // A change holds the service (a new link); the meter charges it mid-call — it holds no lease.
        FakeProvider::$onCall = function (int $server, string $call) use ($service): void {
            if ($call === 'rotateClientCredentials') {
                FakeProvider::$onCall = null;
                $this->meter->settle(Subscription::query()->findOrFail($service->id), forced: true);
            }
        };

        $this->provisioning->rotateLink($service);

        $this->assertMeter($service, 3 * self::GB, 2 * self::GB, 'the change wrote the growth onto what the charge left');
        self::assertSame(self::GB, $service->meter_billed_bytes);
        self::assertSame(3 * self::GB, $service->meter_billed_bytes + $service->meter_unbilled_bytes, 'each byte once');
    }

    public function testAWriteThatLostItsHoldLeavesTheMeterAlone(): void
    {
        $service = $this->metered('ali_1', ['meter_counter_bytes' => self::GB]);
        $this->used('ali_1', 4 * self::GB);
        // Another change took the service while the panel worked: the change's answer is written by the row's key.
        FakeProvider::$onCall = function (int $server, string $call) use ($service): void {
            if ($call === 'rotateClientCredentials') {
                FakeProvider::$onCall = null;
                Subscription::query()->whereKey($service->id)->update(['lease_token' => str_repeat('b', 32), 'leased_until' => Carbon::now()->subSecond()]);
            }
        };

        $this->provisioning->rotateLink($service);

        $service->refresh();
        self::assertSame(4 * self::GB, $service->usedBytes(), 'the panel\'s answer is written all the same');
        self::assertSame([self::GB, 0], [$service->meter_counter_bytes, $service->meter_unbilled_bytes], 'but not the meter');

        $this->provisioning->syncServer($this->server);
        $this->assertMeter($service, 4 * self::GB, 3 * self::GB, 'the next read goes on from the cursor it left');
    }

    public function testARefreshDuringTheMetersListCountsEachByteOnce(): void
    {
        $service = $this->metered('ali_1');
        foreach (['ali_2', 'ali_3', 'ali_4'] as $other) {
            $this->metered($other);
        }
        $this->used('ali_1', self::GB);
        // The customer's screen reads the client (grown since) while the meter holds the list it read.
        FakeProvider::$whileListing = function () use ($service): void {
            FakeProvider::$whileListing = null;
            $this->used('ali_1', 2 * self::GB);
            $this->provisioning->inspect(Subscription::query()->findOrFail($service->id), presence: true);
        };

        $this->provisioning->meterServer($this->server, Subscription::query()->where('metered', true)->get());

        $this->assertMeter($service, 2 * self::GB, 2 * self::GB, 'the refresh\'s newer reading stands; the list\'s older one is dropped');
        $this->provisioning->meterServer($this->server, Subscription::query()->where('metered', true)->get());
        $this->assertMeter($service, 2 * self::GB, 2 * self::GB);
    }

    public function testTheMetersReadsAreAsksForEachOfAFewAndAListForMore(): void
    {
        $few = [$this->metered('ali_1'), $this->metered('ali_2')];
        $calls = [];
        FakeProvider::$onCall = static function (int $server, string $call) use (&$calls): void {
            $calls[] = $call;
        };

        $this->provisioning->meterServer($this->server, Subscription::query()->whereKey(array_map(static fn(Subscription $s): int => $s->id, $few))->get());
        self::assertSame(['findClient', 'findClient'], $calls);

        $calls = [];
        $more = [...$few, $this->metered('ali_3'), $this->metered('ali_4')];
        $this->provisioning->meterServer($this->server, Subscription::query()->whereKey(array_map(static fn(Subscription $s): int => $s->id, $more))->get());
        self::assertSame(['listClients'], $calls);
    }

    public function testASaleOfAUsagePlanIsMeteredFromItsNewClient(): void
    {
        $service = $this->sold();

        self::assertTrue($service->isMetered());
        self::assertSame('5000.00', $service->meter_gb_price);
        self::assertSame([0, 0, null, false], [$service->meter_counter_bytes, $service->meter_unbilled_bytes, $service->meter_off_at, $service->meter_panel_off]);
        self::assertFalse($service->auto_renew);
        $spec = FakeProvider::$created[0]['spec'];
        self::assertSame([0, null, null, true], [$spec->totalBytes, $spec->expiry->deadline(), $spec->expiry->pendingSeconds(), $spec->enabled], 'no quota, no end, switched on');
    }

    public function testASaleToAWalletAtTheStopLineIsMadeSwitchedOff(): void
    {
        $this->wallet($this->ali, '0');

        $service = $this->sold();

        self::assertFalse(FakeProvider::$created[0]['spec']->enabled, 'its client is made switched off');
        self::assertNotNull($service->meter_off_at);
        self::assertSame(Meter::WALLET, $service->meter_off_reason);
        self::assertTrue($service->meter_panel_off);
        self::assertFalse($service->runs());
        self::assertSame(SubscriptionStatus::Active, $service->status, 'switched off for the balance is not support\'s switch');
    }

    public function testAMoveChargesTheOldClientAndGoesOnFromTheNew(): void
    {
        $target = $this->fakeServer('هلند');
        $this->inbound($target, '1');
        $this->planEntry($this->plan, $target);
        $service = $this->metered('ali_1', ['meter_counter_bytes' => self::GB]);
        $this->used('ali_1', 3 * self::GB);

        $this->provisioning->move($service, $target, leavePrevious: false);

        $service->refresh();
        self::assertSame($target->id, $service->server_id);
        self::assertSame(2 * self::GB, $service->meter_billed_bytes, 'the old client\'s use, read before it went, charged');
        self::assertSame([0, 0], [$service->meter_counter_bytes, $service->meter_unbilled_bytes], 'the meter goes on from the new client');
        self::assertSame(2 * self::GB, (int) UsageCharge::query()->sum('bytes'));

        $this->used($service->remote_name, self::GB, $target);
        $this->provisioning->syncServer($target);
        $this->assertMeter($service, self::GB, self::GB, 'the new client\'s use is metered from its own count');
    }

    public function testAServiceOffForItsBalanceMovesSwitchedOff(): void
    {
        $target = $this->fakeServer('هلند');
        $this->inbound($target, '1');
        $this->planEntry($this->plan, $target);
        $service = $this->metered('ali_1', ['meter_off_at' => Carbon::now()->subDays(3), 'meter_off_reason' => Meter::WALLET, 'meter_panel_off' => true]);
        FakeProvider::mirror($service, enabled: false);

        $this->provisioning->move($service, $target, leavePrevious: true);

        self::assertFalse(FakeProvider::$created[0]['spec']->enabled, 'off for the balance: its new client is made switched off');
        $service->refresh();
        self::assertTrue($service->meter_panel_off);
        self::assertSame(['2026-12-09 12:00:00', Meter::WALLET], [$service->meter_off_at?->format('Y-m-d H:i:s'), $service->meter_off_reason], 'off since when it was, and why');
    }

    public function testADeleteReadsAndChargesTheLastUsageFirst(): void
    {
        $service = $this->metered('ali_1');
        $this->used('ali_1', intdiv(self::GB, 8));
        $id = $service->id;

        self::assertTrue($this->provisioning->delete($service));

        self::assertNull(Subscription::query()->find($id));
        $charge = UsageCharge::query()->sole();
        self::assertSame([intdiv(self::GB, 8), '625.00', null], [$charge->bytes, $charge->amount, $charge->subscription_id], 'charged though under the least charge; the charge stays with the service gone');
        self::assertSame('99375.00', $this->ali->refresh()->balance());
        self::assertSame([['server' => $this->server->id, 'name' => 'ali_1']], FakeProvider::$deleted);
    }

    public function testADeleteWhileThePanelDoesNotAnswerIsRefusedAndTheServiceStays(): void
    {
        $service = $this->metered('ali_1');
        FakeProvider::$down = [$this->server->id];

        $refusal = $this->refusedWith(fn() => $this->provisioning->delete($service));

        self::assertSame(['status' => [MeteredGates::PANEL_DOWN]], $refusal);
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);
        self::assertSame([], FakeProvider::$deleted);
        self::assertSame(0, UsageCharge::query()->count());

        FakeProvider::$down = [];
        self::assertTrue($this->server->refresh()->isBackingOff(), 'the failed read put its panel in backoff');
        self::assertSame(['status' => [MeteredGates::PANEL_DOWN]], $this->refusedWith(fn() => $this->provisioning->delete($service->refresh())), 'a panel in backoff is not asked');
    }

    public function testADeleteThatLeavesTheClientOnItsPanelIsRefused(): void
    {
        $service = $this->metered('ali_1');

        self::assertSame(['status' => [MeteredGates::LEAVE_ON_PANEL]], $this->refusedWith(fn() => $this->provisioning->delete($service, leavePanel: true)));
        self::assertNotNull(Subscription::query()->find($service->id));
    }

    public function testADeleteOnARuleChargesWhatItsReadFound(): void
    {
        $service = $this->metered('ali_1');
        $this->used('ali_1', 2 * self::GB);

        self::assertTrue($this->provisioning->deleteIf($service, static fn(Subscription $held): bool => true));

        self::assertSame([2 * self::GB, '10000.00'], [UsageCharge::query()->sole()->bytes, UsageCharge::query()->sole()->amount]);
    }

    public function testSupportsSwitchOnLeavesAServiceOffForItsBalanceOffOnItsPanel(): void
    {
        $service = $this->metered('ali_1', ['meter_off_at' => Carbon::now(), 'meter_panel_off' => true]);
        FakeProvider::mirror($service, enabled: false);

        self::assertTrue($this->provisioning->setEnabled($service, false));
        self::assertSame([['name' => 'ali_1', 'enabled' => false]], FakeProvider::$enabled);
        self::assertTrue($service->refresh()->meter_panel_off);

        self::assertTrue($this->provisioning->setEnabled($service, true));
        self::assertSame(1, count(FakeProvider::$enabled), 'its client stays off: no switch sent');
        $service->refresh();
        self::assertSame(SubscriptionStatus::Active, $service->status, 'support\'s mark goes');
        self::assertTrue($service->meter_panel_off);
        self::assertFalse($service->runs());

        $running = $this->metered('ali_2');
        self::assertTrue($this->provisioning->setEnabled($running, false));
        self::assertTrue($this->provisioning->setEnabled($running, true));
        self::assertSame([['name' => 'ali_2', 'enabled' => false]], array_slice(FakeProvider::$enabled, 1));
        self::assertTrue(FakeProvider::lastUpdate('ali_2')->enabled);
        self::assertFalse($running->refresh()->meter_panel_off);
    }

    public function testAServiceOffForItsBalanceGetsNoNewLink(): void
    {
        $service = $this->metered('ali_1', ['meter_off_at' => Carbon::now(), 'meter_panel_off' => true]);

        self::assertFalse($this->provisioning->rotatable($service));
        self::assertSame(['status' => [ProvisioningService::ROTATE_INACTIVE]], $this->refusedWith(fn() => $this->provisioning->rotateLink($service)));
        self::assertSame([], FakeProvider::$rotated);
    }

    public function testAGrantNeverSwitchesOnAClientItsBalanceSwitchedOff(): void
    {
        $service = $this->metered('ali_1', ['meter_off_at' => Carbon::now(), 'meter_panel_off' => true]);

        $this->provisioning->grant($service, 1, 0);

        self::assertFalse(FakeProvider::lastUpdate('ali_1')->enabled);
    }

    public function testTheMeterFollowsTheBalanceOnThePanelAndReadsTheLastBytesAtTheSwitch(): void
    {
        $service = $this->metered('ali_1', ['meter_off_at' => Carbon::now()]);
        $this->used('ali_1', self::GB);

        self::assertTrue($this->provisioning->followMeter($service));

        self::assertSame([['name' => 'ali_1', 'enabled' => false]], FakeProvider::$enabled);
        $this->assertMeter($service, self::GB, self::GB, 'read once more as it was switched off');
        self::assertTrue($service->meter_panel_off);
        self::assertNull($this->provisioning->followMeter($service), 'nothing more to switch');

        $service->forceFill(['meter_off_at' => null])->save();
        self::assertFalse($this->provisioning->followMeter($service));
        self::assertSame([['name' => 'ali_1', 'enabled' => false]], FakeProvider::$enabled);
        self::assertTrue(FakeProvider::lastUpdate('ali_1')->enabled, 'switched on with its terms: none');
        self::assertFalse($service->refresh()->meter_panel_off);

        // Support switched it off, but its panel says the client is on (switched on there by hand): off again.
        $support = $this->metered('ali_2', ['status' => SubscriptionStatus::Disabled, 'disabled_at' => Carbon::now()]);
        self::assertTrue($this->provisioning->followMeter($support));
        self::assertTrue($support->refresh()->meter_panel_off);
        self::assertSame([['name' => 'ali_2', 'enabled' => false]], array_slice(FakeProvider::$enabled, 1));
    }

    public function testEveryMeteredReadKeepsThePanelsSwitchSoAClientSwitchedOnByHandGoesOffAgain(): void
    {
        $off = $this->metered('ali_1', ['meter_off_at' => Carbon::now(), 'meter_off_reason' => Meter::WALLET, 'meter_panel_off' => true]);
        // Switched on by hand on the panel.
        FakeProvider::mirror($off);
        $this->provisioning->syncServer($this->server);
        self::assertFalse($off->refresh()->meter_panel_off, 'the read keeps the panel\'s word');

        self::assertTrue($this->provisioning->followMeter($off));
        self::assertFalse(FakeProvider::$clients[$this->server->id]['ali_1']->enabled);

        // Restored from a backup: the row says it runs, its panel has it off — switched on again.
        $running = $this->metered('ali_2');
        FakeProvider::mirror($running, enabled: false);
        $this->provisioning->syncServer($this->server);
        self::assertFalse($this->provisioning->followMeter($running->refresh()));
        self::assertTrue(FakeProvider::$clients[$this->server->id]['ali_2']->enabled);
    }

    public function testASwitchThePanelDidNotTakeIsNotCountedAsMade(): void
    {
        $service = $this->metered('ali_1', ['meter_off_at' => Carbon::now(), 'meter_off_reason' => Meter::WALLET]);
        // The panel says yes, but its client stays on.
        FakeProvider::$onCall = static function (int $server, string $call): void {
            if ($call === 'findClient') {
                $client = FakeProvider::$clients[$server]['ali_1'];
                FakeProvider::$clients[$server]['ali_1'] = new ClientInfo(name: 'ali_1', enabled: true, totalBytes: 0, expiry: $client->expiry, subscriptionUrl: $client->subscriptionUrl);
            }
        };

        try {
            $this->provisioning->followMeter($service);
            self::fail('Read back it is still on: its panel failed the switch.');
        } catch (PanelApiException $e) {
            self::assertStringContainsString('reads back on', $e->getMessage());
        }
        self::assertFalse($service->refresh()->meter_panel_off);
    }

    public function testTheMetersReadsStopAtTheirDeadlineLongestUnreadFirst(): void
    {
        // What a reading moves: when it was, and when the service was looked at.
        $this->metered('ali_1', ['last_synced_at' => Carbon::now()->subMinute(), 'updated_at' => Carbon::now()->subMinute()]);
        $this->metered('ali_2', ['last_synced_at' => Carbon::now()->subHours(3), 'updated_at' => Carbon::now()->subHours(3)]);
        $asked = [];
        FakeProvider::$onCall = static function (int $server, string $call, ?string $client = null) use (&$asked): void {
            $asked[] = [$call, $client];
        };

        self::assertSame(0, $this->provisioning->meterServer($this->server, Subscription::query()->orderBy('last_synced_at')->get(), microtime(true) - 1));
        self::assertSame([], $asked, 'its time is up: no panel asked');

        $this->service(MeterUsageTask::class)->run();
        self::assertSame([['findClient', 'ali_2'], ['findClient', 'ali_1']], $asked, 'the one read longest ago first');
    }

    public function testAReadThatFindsNothingNewWritesOnlyWhenItWasRead(): void
    {
        foreach (range(1, 5) as $i) {
            $this->metered("ali_{$i}");
        }
        $this->provisioning->syncServer($this->server);
        // One is held by a change, one used something, one was switched on or off by hand.
        Subscription::query()->where('remote_name', 'ali_1')->update(['lease_token' => str_repeat('b', 32), 'leased_until' => Carbon::now()->addHour()]);
        $this->used('ali_2', self::GB);
        FakeProvider::$clients[$this->server->id]['ali_3'] = new ClientInfo(name: 'ali_3', enabled: false, totalBytes: 0, expiry: FakeProvider::$clients[$this->server->id]['ali_3']->expiry, subscriptionUrl: FakeProvider::$clients[$this->server->id]['ali_3']->subscriptionUrl);
        Carbon::setTestNow('2026-12-12 12:05:00');
        $services = Subscription::query()->orderBy('id')->get();
        $writes = [];
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$writes): void {
            if (preg_match('/^update \W\w*subscriptions\W/', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        }, fn(): int => $this->provisioning->meterServer($this->server, $services));

        self::assertCount(3, $writes, 'the two that changed, and one for the rest');
        $read = static fn(string $name): Subscription => Subscription::query()->where('remote_name', $name)->firstOrFail();
        self::assertSame('2026-12-12 12:00:00', $read('ali_1')->last_synced_at?->format('Y-m-d H:i:s'), 'held: left alone');
        self::assertSame(self::GB, $read('ali_2')->meter_unbilled_bytes);
        self::assertTrue($read('ali_3')->meter_panel_off);
        foreach (['ali_2', 'ali_3', 'ali_4', 'ali_5'] as $name) {
            self::assertSame('2026-12-12 12:05:00', $read($name)->last_synced_at?->format('Y-m-d H:i:s'), $name);
        }
        self::assertFalse($services->firstOrFail(static fn(Subscription $service): bool => $service->remote_name === 'ali_5')->isDirty());
    }

    public function testAMoveThatLostItsHoldIsFinishedOnTheNewClientsCursor(): void
    {
        $target = $this->fakeServer('هلند');
        $this->inbound($target, '1');
        $this->planEntry($this->plan, $target);
        $service = $this->metered('ali_1', ['meter_counter_bytes' => 9 * self::GB, 'download_bytes' => 9 * self::GB]);
        $this->used('ali_1', 9 * self::GB);
        FakeProvider::$onCall = static function (int $server, string $call) use ($service): void {
            if ($call === 'deleteClient') {
                Subscription::query()->whereKey($service->id)->update(['lease_token' => str_repeat('b', 32), 'leased_until' => Carbon::now()->subSecond()]);
            }
        };

        try {
            $this->provisioning->move($service, $target, leavePrevious: false);
            self::fail('Landed by a move that lost the service.');
        } catch (ServiceBusyException) {
            self::assertTrue($this->provisioning->finishMove($service->refresh()));
        }

        $service->refresh();
        self::assertSame([$target->id, 0], [$service->server_id, $service->meter_counter_bytes], 'the new client\'s cursor, not the old one\'s');
        $this->used($service->remote_name, self::GB, $target);
        $this->provisioning->syncServer($target);
        self::assertSame(self::GB, $service->refresh()->meter_unbilled_bytes, 'the new client\'s use metered at its first read');
    }

    public function testSupportSwitchingItOnStartsItsDaysOffForTheBalanceAgain(): void
    {
        $service = $this->metered('ali_1', ['status' => SubscriptionStatus::Disabled, 'disabled_at' => Carbon::now(), 'meter_off_at' => Carbon::now()->subDays(20), 'meter_off_reason' => Meter::WALLET, 'meter_panel_off' => true]);
        FakeProvider::mirror($service, enabled: false);

        self::assertTrue($this->provisioning->setEnabled($service, true));

        self::assertSame('2026-12-12 12:00:00', $service->refresh()->meter_off_at?->format('Y-m-d H:i:s'));
    }

    /**
     * A metered service on the server, its client on the fake panel with nothing used, `$overrides` its columns.
     *
     * @param array<string, mixed> $overrides
     */
    private function metered(string $name, array $overrides = []): Subscription
    {
        $service = $this->subscription($this->ali, $this->plan, $this->server, $name, ['metered' => true, 'meter_gb_price' => '5000.00']);
        // The meter's own columns, as the meter would have left them.
        $service->forceFill($overrides)->save();
        $service->refresh();
        FakeProvider::mirror($service, enabled: !$service->meter_panel_off);

        return $service;
    }

    /** The client's count on its panel now: `$bytes` downloaded in all. */
    private function used(string $name, int $bytes, ?Server $on = null): void
    {
        $this->panelCounts($on ?? $this->server, $name, $bytes);
    }

    /** A paid sale of the usage plan to Ali, delivered. */
    private function sold(): Subscription
    {
        $order = $this->purchaseOrder($this->ali, $this->plan, $this->server, ['status' => OrderStatus::Processing]);

        return $this->provisioning->provision($order, static function (): void {})->refresh();
    }

    private function assertMeter(Subscription $service, int $cursor, int $unbilled, string $message = ''): void
    {
        $service->refresh();
        self::assertSame([$cursor, $unbilled], [$service->meter_counter_bytes, $service->meter_unbilled_bytes], $message);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Core\Scheduling\Budget;
use App\Modules\Backups\BackupScope;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServerFreezes;
use App\Modules\Subscriptions\Tasks\NextPeriodTask;
use App\Modules\Subscriptions\Tasks\ServerFreezesTask;
use App\Modules\Subscriptions\Tasks\SyncSubscriptionsTask;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Feature\Metering\MeteredServices;
use Tests\Support\BackupFiles;

/**
 * «توقف سرویس‌ها» over a restore (Backups\KeptFreezes), a shop's and the whole installation's. No restore touches a panel, so
 * a server stays frozen, or running, as it is now, and its services with it, whatever the file says: none is on in the shop
 * and off on its panel, none loses the time it stood still or what was added to it since the backup, and each customer is
 * told once that it stopped, and once that it runs again.
 */
final class RestoreKeepsFreezesTest extends DatabaseTestCase
{
    use BackupFiles;
    use MeteredServices;

    /** What a file made before 0.15.1 does not hold. */
    private const SINCE_0151 = ['sales_closed_at', 'renewals_closed_at', 'renewals_opened_at', 'frozen_at', 'freeze_reason', 'freeze_notify', 'freeze_failure', 'frozen_off', 'freezes', 'freeze_told_at', 'freeze_tried_at'];

    private Server $server;
    private Bot $bot;
    private User $ali;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 12:00:00');
        // One run works it through, however slow the machine.
        Budget::setTestNow(microtime(true));
        $this->telegram();
        $this->server = $this->sellingServer();
        $this->bot = $this->agentBot();
        CurrentBot::run($this->bot, function (): void {
            $this->ali = $this->customer(['telegram_id' => 1001]);
            $this->plan = $this->plan([], $this->server);
        });
    }

    /** @return iterable<string, array{bool}> */
    public static function scopes(): iterable
    {
        yield 'the whole installation' => [true];
        yield 'one shop' => [false];
    }

    #[DataProvider('scopes')]
    public function testAFileFromBeforeAFreezeRestoredDuringIt(bool $whole): void
    {
        $service = $this->ten();
        $file = $this->file($whole);
        $this->freeze(['reason' => 'قطعی دیتاسنتر']);
        $this->turns();
        self::assertCount(1, $this->said(), 'told that it stopped');

        // Past the end the file has for it.
        $this->later(12);
        $this->restore($file);
        $this->turns();
        self::assertSame([SubscriptionStatus::Frozen, '2026-12-23 12:00:00'], [$service->refresh()->status, $service->expires_at?->toDateTimeString()], 'ten days left of it still');
        self::assertSame(['2026-12-01 12:00:00', 'قطعی دیتاسنتر', true], [$this->server->refresh()->frozen_at?->toDateTimeString(), $this->server->freeze_reason, $this->server->freeze_notify]);
        self::assertSame([['name' => 'ali_1', 'enabled' => false]], FakeProvider::$enabled, 'off already: its panel is not asked to switch it again');
        self::assertCount(1, $this->said(), 'nor its customer told twice');

        $this->later(1);
        $this->unfreeze();
        $this->turns();
        $this->assertRuns($service, '2026-12-24 12:00:00');
        self::assertCount(2, $this->said(), 'who was told is told that it runs again');
    }

    #[DataProvider('scopes')]
    public function testAFileFromDuringAFreezeRestoredAfterIt(bool $whole): void
    {
        $service = $this->ten();
        $this->freeze();
        $this->turns();
        $file = $this->file($whole);
        $this->later(2);
        $this->unfreeze();
        $this->turns();
        $this->service(ProvisioningService::class)->grant($service->refresh(), 30, 0);
        $told = count($this->said());

        $this->later(3);
        $this->restore($file);
        $this->turns();
        self::assertNull($this->server->refresh()->frozen_at, 'the server runs, as it did');
        $this->assertRuns($service, '2027-01-12 12:00:00');
        self::assertSame(2 * 86400, $service->frozenSeconds(Carbon::parse('2026-12-01 12:00:00')), 'the two days it stood still, for a refund');
        self::assertCount($told, $this->said(), 'nobody is told again');
    }

    #[DataProvider('scopes')]
    public function testAFileFromDuringAnEarlierFreezeRestoredDuringALaterOne(bool $whole): void
    {
        $service = $this->ten();
        $this->freeze();
        $this->turns();
        $file = $this->file($whole);
        $this->later(1);
        $this->unfreeze();
        $this->turns();
        $this->later(3);
        $this->freeze(['reason' => 'جابه‌جایی']);
        $this->turns();
        $told = count($this->said());

        $this->later(2);
        $this->restore($file);
        $this->turns();
        self::assertSame(['2026-12-05 12:00:00', 'جابه‌جایی'], [$this->server->refresh()->frozen_at?->toDateTimeString(), $this->server->freeze_reason]);
        self::assertSame([SubscriptionStatus::Frozen, '2026-12-14 12:00:00'], [$service->refresh()->status, $service->expires_at?->toDateTimeString()], 'the three days it ran between the two are not given again');
        self::assertFalse($this->client($service)->enabled);
        self::assertCount($told, $this->said());

        $this->unfreeze();
        $this->turns();
        $this->assertRuns($service, '2026-12-14 12:00:00');
        self::assertCount($told + 1, $this->said());
    }

    /** What its panel was given since the backup is the customer's still, as it is of a service that runs. */
    #[DataProvider('scopes')]
    public function testWhatWasAddedSinceTheBackupIsNotTakenBackWithAFreeze(bool $whole): void
    {
        $service = $this->ten();
        $file = $this->file($whole);
        $this->service(ProvisioningService::class)->grant($service->refresh(), 30, 0);
        $this->freeze(['notify' => false]);
        $this->turns();

        $this->later(4);
        $this->restore($file);
        $this->unfreeze();
        $this->turns();
        $this->assertRuns($service, '2027-01-14 12:00:00');
    }

    /** Its server was let run again, and its panel has not switched it on yet: in the file it runs. */
    #[DataProvider('scopes')]
    public function testAServiceStillToBeSwitchedOnIsSwitchedOnAfterTheRestore(bool $whole): void
    {
        $service = $this->ten();
        $file = $this->file($whole);
        $this->freeze();
        $this->turns();
        $this->later(2);
        $this->unfreeze();

        $this->later(1);
        $this->restore($file);
        self::assertSame(SubscriptionStatus::Frozen, $service->refresh()->status, 'its panel has it off');
        $this->turns();
        $this->assertRuns($service, '2026-12-14 12:00:00');
        self::assertCount(2, $this->said());
    }

    /** Not frozen with the others, and running in the file: one support had switched off, one that had ended by then. */
    #[DataProvider('scopes')]
    public function testAnotherTheFileHasRunningIsFrozenSinceItsServerIs(bool $whole): void
    {
        $off = $this->ten('ali_1');
        $over = $this->ten('ali_2', ['expires_at' => now()->addDay()]);
        $file = $this->file($whole);
        $this->service(ProvisioningService::class)->setEnabled($off->refresh(), false);
        $this->later(2);
        $this->service(SyncSubscriptionsTask::class)->run();
        $this->freeze();
        $this->turns();
        self::assertSame([SubscriptionStatus::Disabled, SubscriptionStatus::Expired], [$off->refresh()->status, $over->refresh()->status]);

        $this->later(3);
        $this->restore($file);
        self::assertSame([SubscriptionStatus::Frozen, '2026-12-03 12:00:00', '2026-12-14 12:00:00'], [$off->refresh()->status, $off->frozen_at?->toDateTimeString(), $off->expires_at?->toDateTimeString()], 'as with the others: no day since the freeze is lost');
        self::assertSame([SubscriptionStatus::Active, null], [$over->refresh()->status, $over->frozen_at], 'over before the freeze: the sync says so');
        $this->service(SyncSubscriptionsTask::class)->run();
        self::assertSame(SubscriptionStatus::Expired, $over->refresh()->status);
    }

    /** @return iterable<string, array{bool, bool}> The whole installation, and the file made during the first freeze */
    public static function earlierFiles(): iterable
    {
        foreach (self::scopes() as $scope => [$whole]) {
            yield "{$scope}, from before both" => [$whole, false];
            yield "{$scope}, from during the first" => [$whole, true];
        }
    }

    /** Switched off by support between two freezes, so not frozen now: no panel is asked its end while its server is. */
    #[DataProvider('earlierFiles')]
    public function testOneNotFrozenNowOnAServerFrozenAgainKeepsItsTermOfNow(bool $whole, bool $during): void
    {
        [$service, $over] = [$this->ten('ali_1'), $this->ten('ali_2', ['expires_at' => now()->addDay()])];
        $file = $during ? null : $this->file($whole);
        $this->freeze(['notify' => false]);
        $this->turns();
        $file ??= $this->file($whole);
        $this->later(1);
        $this->unfreeze();
        $this->turns();
        $this->service(ProvisioningService::class)->setEnabled($service->refresh(), false);
        $this->later(4);
        $this->turns();
        $this->freeze(['notify' => false]);
        $this->turns();
        self::assertSame([SubscriptionStatus::Disabled, SubscriptionStatus::Expired], [$service->refresh()->status, $over->refresh()->status]);

        $this->later(1);
        $this->restore($file);
        $this->turns();
        self::assertSame([SubscriptionStatus::Frozen, '2026-12-06 12:00:00', '2026-12-13 12:00:00'], [$service->refresh()->status, $service->frozen_at?->toDateTimeString(), $service->expires_at?->toDateTimeString()], 'six days were left as its server was frozen again');

        $this->later(1);
        $this->unfreeze();
        $this->turns();
        $this->assertRuns($service, '2026-12-14 12:00:00');
        self::assertSame(3 * 86400, $service->frozenSeconds(Carbon::parse('2026-12-01 12:00:00')), 'the day of the first and the two of the second');
        self::assertSame(SubscriptionStatus::Expired, $over->refresh()->status, 'over between the two: no day of it is given again');
    }

    /** An older file restored during a freeze, and then the copy made before that restore. */
    #[DataProvider('scopes')]
    public function testSupportsSwitchComesBackWithTheUndoOfARestore(bool $whole): void
    {
        $service = $this->ten();
        $older = $this->file($whole);
        $this->service(ProvisioningService::class)->setEnabled($service->refresh(), false);
        $this->later(1);
        $this->freeze(['notify' => false]);
        $this->turns();
        $copy = $this->file($whole);
        $this->restore($older);
        $this->turns();
        self::assertSame(SubscriptionStatus::Frozen, $service->refresh()->status);

        $this->restore($copy);
        $this->unfreeze();
        $this->turns();
        self::assertSame([SubscriptionStatus::Disabled, false], [$service->refresh()->status, $this->client($service)->enabled]);
    }

    /** Moved off the frozen server since the backup: what it stood still there is not counted beside its freeze of now. */
    #[DataProvider('scopes')]
    public function testOneBackOnTheFrozenServerItLeftCountsItsFreezeOnce(bool $whole): void
    {
        $service = $this->ten();
        $file = $this->file($whole);
        $this->freeze(['notify' => false]);
        $this->turns();
        $this->later(2);
        $this->service(ProvisioningService::class)->move($service->refresh(), $this->sellingServer('فنلاند'), leavePrevious: true);

        $this->later(1);
        $this->restore($file);
        self::assertSame([$this->server->id, SubscriptionStatus::Frozen], [$service->refresh()->server_id, $service->status]);
        self::assertSame(3 * 86400, $service->frozenSeconds(Carbon::parse('2026-12-01 12:00:00')));
    }

    /** The row has the end its period had before the freeze until its panel is read. */
    #[DataProvider('scopes')]
    public function testAQueuedPeriodWaitsForTheEndItsPanelHasAfterAFreezeSinceTheBackup(bool $whole): void
    {
        $gb = Traffic::GIGABYTE;
        $service = $this->ten(overrides: [
            'expires_at' => now()->addDays(32), 'period_ends_at' => now()->addDays(2), 'traffic_limit_bytes' => 100 * $gb,
            'upload_bytes' => 20 * $gb, 'next_period_bytes' => 30 * $gb,
        ]);
        $file = $this->file($whole);
        $this->freeze(['notify' => false]);
        $this->turns();
        $this->later(5);
        $this->unfreeze();
        $this->turns();

        $begin = fn() => CurrentBot::run($this->bot, fn() => $this->service(NextPeriodTask::class)->run());
        $this->restore($file);
        $begin();
        self::assertSame(['2026-12-08 12:00:00', 30 * $gb, 100 * $gb], [$service->refresh()->period_ends_at?->toDateTimeString(), $service->next_period_bytes, $service->traffic_limit_bytes], 'two days of the period before are left');

        $this->later(2);
        $begin();
        self::assertSame([null, null], [$service->refresh()->period_ends_at, $service->next_period_bytes], 'and it begins then');
    }

    /** Nothing of a freeze is in the file, and its upgrade runs on top. */
    #[DataProvider('scopes')]
    public function testAFileMadeBefore0151RestoredDuringAFreeze(bool $whole): void
    {
        $service = $this->ten();
        $file = $this->olderFile($this->file($whole), '0.15.0', columns: self::SINCE_0151);
        $closed = ['sales_closed_at' => '2026-11-25 08:00:00', 'renewals_closed_at' => '2026-11-26 08:00:00', 'renewals_opened_at' => '2026-11-20 08:00:00'];
        $this->server->forceFill($closed)->save();
        $this->freeze(['reason' => 'قطعی دیتاسنتر']);
        $this->turns();

        $this->later(2);
        $this->restore($file);
        $this->turns();
        self::assertSame(['2026-12-01 12:00:00', 'قطعی دیتاسنتر', true], [$this->server->refresh()->frozen_at?->toDateTimeString(), $this->server->freeze_reason, $this->server->freeze_notify]);
        self::assertEquals($closed, array_intersect_key($this->row('servers', $this->server->id), $closed), 'what it does not hold is not opened');
        self::assertSame([SubscriptionStatus::Frozen, '2026-12-13 12:00:00'], [$service->refresh()->status, $service->expires_at?->toDateTimeString()]);
        self::assertCount(1, $this->said());

        $this->unfreeze();
        $this->turns();
        $this->assertRuns($service, '2026-12-13 12:00:00');
        self::assertCount(2, $this->said());
    }

    #[DataProvider('scopes')]
    public function testAFileMadeBefore0151RestoredWithNothingFrozen(bool $whole): void
    {
        $service = $this->ten();
        $before = [$this->row('servers', $this->server->id), $this->row('subscriptions', $service->id)];

        $this->restore($this->olderFile($this->file($whole), '0.15.0', columns: self::SINCE_0151));

        self::assertSame($before, [$this->row('servers', $this->server->id), $this->row('subscriptions', $service->id)]);
    }

    /** The one its wallet pays for: it has no end, and is switched on again. */
    #[DataProvider('scopes')]
    public function testAServicePaidByUsageRunsAgainWithItsServer(bool $whole): void
    {
        $service = CurrentBot::run($this->bot, function (): Subscription {
            $this->botSettings('payg', ['payg_enabled' => true]);

            return $this->meteredService($this->wallet($this->ali, '50000'), $this->usagePlan($this->server), $this->server, 'ali_1');
        });
        $file = $this->file($whole);
        $this->freeze(['notify' => false]);
        $this->turns();
        self::assertFalse($this->client($service)->enabled);

        $this->later(2);
        $this->restore($file);
        $this->service(MeterUsageTask::class)->run();
        $this->turns();
        self::assertSame(SubscriptionStatus::Frozen, $service->refresh()->status);
        self::assertFalse($this->client($service)->enabled, 'off while its server is');

        $frozen = $this->file($whole);
        $this->unfreeze();
        $this->turns();
        self::assertSame([SubscriptionStatus::Active, true], [$service->refresh()->status, $this->client($service)->enabled]);

        $this->restore($frozen);
        $this->service(MeterUsageTask::class)->run();
        $this->turns();
        self::assertSame([SubscriptionStatus::Active, true], [$service->refresh()->status, $this->client($service)->enabled], 'so it does after a file from during the freeze');
    }

    /** Told before the freeze that its wallet keeps it off: the restore makes that no news at its end. */
    #[DataProvider('scopes')]
    public function testOneOffForItsWalletBeforeTheFreezeIsNotToldOfItAgain(bool $whole): void
    {
        $service = CurrentBot::run($this->bot, function (): Subscription {
            $this->botSettings('payg', ['payg_enabled' => true]);

            return $this->meteredService($this->wallet($this->ali, '0'), $this->usagePlan($this->server), $this->server, 'ali_1');
        });
        $this->service(MeterUsageTask::class)->run();
        $file = $this->file($whole);
        self::assertCount(1, $this->said());
        $this->later(1);
        $this->freeze();
        $this->turns();

        $this->later(1);
        $this->restore($file);
        $this->unfreeze();
        $this->turns();
        self::assertCount(1, $this->said());
        self::assertSame('2026-12-03 12:00:00', $service->refresh()->meter_off_at?->toDateTimeString(), 'its days off count from here');
    }

    /** A server deleted since comes back as it was then, its services with it. */
    public function testAServerThatIsGoneNowComesBackAsTheFileHasIt(): void
    {
        $service = $this->ten();
        $this->freeze(['reason' => 'قطعی دیتاسنتر']);
        $this->turns();
        $file = $this->file(true);
        $before = [$this->row('servers', $this->server->id), $this->row('subscriptions', $service->id)];
        $this->db()->table('subscriptions')->delete();
        $this->db()->table('servers')->delete();

        $this->restore($file);

        self::assertSame([1, '2026-12-01 12:00:00'], [$before[1]['frozen_off'], $before[1]['freeze_tried_at']]);
        $before[1] = ['frozen_off' => 0, 'freeze_tried_at' => null] + $before[1];
        self::assertEquals($before, [$this->row('servers', $this->server->id), $this->row('subscriptions', $service->id)], 'but for its panel, asked for it again');
    }

    /** @return iterable<string, array{string|null, string|null, string|null}> The file's closing, the one now, and when the renewals last opened, after */
    public static function closings(): iterable
    {
        yield 'open then and now' => [null, null, '2026-11-20 08:00:00'];
        yield 'closed then, opened since' => ['2026-11-25 08:00:00', null, '2026-11-20 08:00:00'];
        yield 'closed then and now' => ['2026-11-25 08:00:00', '2026-11-25 08:00:00', '2026-11-20 08:00:00'];
        yield 'closed since: the restore opens them, and the clean-up counts from it' => [null, '2026-11-25 08:00:00', '2026-12-04 12:00:00'];
    }

    #[DataProvider('closings')]
    public function testRenewalsAreClosedAsTheFileHasThemAndTheirOpeningIsKnown(?string $then, ?string $now, string $opened): void
    {
        $this->server->forceFill(['renewals_closed_at' => $then, 'renewals_opened_at' => null, 'freeze_failure' => 'سرویس ali_1: …'])->save();
        $file = $this->file(true);
        $this->server->forceFill(['renewals_closed_at' => $now, 'renewals_opened_at' => '2026-11-20 08:00:00'])->save();

        $this->later(3);
        $this->restore($file);

        $server = $this->server->refresh();
        self::assertSame([$then, $opened, null], [$server->renewals_closed_at?->toDateTimeString(), $server->renewals_opened_at?->toDateTimeString(), $server->freeze_failure]);
    }

    /**
     * A service with ten days left, on its panel too.
     *
     * @param array<string, mixed> $overrides
     */
    private function ten(string $name = 'ali_1', array $overrides = []): Subscription
    {
        return CurrentBot::run($this->bot, fn(): Subscription => $this->mirrored($this->subscription($this->ali, $this->plan, $this->server, $name, $overrides + ['starts_at' => now()->subDays(20), 'expires_at' => now()->addDays(10)])));
    }

    private function file(bool $whole): string
    {
        return $this->backup($whole ? BackupScope::installation() : BackupScope::shop($this->bot->id));
    }

    /** @param array<string, mixed> $input */
    private function freeze(array $input = []): void
    {
        $this->service(ServerFreezes::class)->freeze($this->server->refresh(), $input, $this->panelActor());
    }

    private function unfreeze(): void
    {
        $this->service(ServerFreezes::class)->unfreeze($this->server->refresh(), $this->panelActor());
    }

    /** The scheduler's turns: the freezes, and the sync between two of them. */
    private function turns(): void
    {
        $this->service(ServerFreezesTask::class)->run();
        $this->service(SyncSubscriptionsTask::class)->run();
        $this->service(ServerFreezesTask::class)->run();
    }

    private function later(int $days): void
    {
        Carbon::setTestNow(now()->addDays($days));
    }

    private function client(Subscription $service): ClientInfo
    {
        return FakeProvider::$clients[$service->server_id][$service->remote_name] ?? self::fail("No client {$service->remote_name} on the panel.");
    }

    /** The service runs, on its panel too, until `$end` there and here. */
    private function assertRuns(Subscription $service, string $end): void
    {
        $service->refresh();
        $client = $this->client($service);
        self::assertSame([SubscriptionStatus::Active, null, $end], [$service->status, $service->frozen_at, $service->expires_at?->toDateTimeString()]);
        self::assertSame([true, $end], [$client->enabled, $client->expiry->deadline()?->format('Y-m-d H:i:s')]);
    }

    /** @return list<string> What the shop's bot wrote to the customer, in order. */
    private function said(): array
    {
        return $this->telegram()->sentTo(1001);
    }

    /** @return array<string, mixed> */
    private function row(string $table, int $id): array
    {
        return (array) $this->db()->table($table)->find($id);
    }
}

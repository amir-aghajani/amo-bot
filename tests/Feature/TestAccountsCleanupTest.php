<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\TestAccounts;
use App\Modules\Subscriptions\Tasks\CleanupServicesTask;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * The clean-up of free test accounts: a test that ended goes from its panel and the shop once its grace is over
 * (counted from when it ended), one never connected after the shop's days, one gone from its panel at once without
 * asking it — and its `test_accounts` row stays for the quota. A test its panel extended or first connected since the
 * last read is kept, so is one on a panel in backoff; a paid service is never touched, nothing goes while the clean-up
 * is off, and a dead process's claim is given back.
 */
final class TestAccountsCleanupTest extends DatabaseTestCase
{
    private Server $server;
    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->server = $this->sellingServer('آلمان', ['test_enabled' => true, 'test_on_hold' => false, 'test_duration_hours' => 2]);
        $this->ali = $this->customer(['username' => 'ali']);
        $this->testsOn();
    }

    public function testAnEndedTestGoesOnceItsGraceIsOver(): void
    {
        $test = $this->service(TestAccounts::class)->issue($this->ali, $this->server->id);

        Carbon::setTestNow('2026-10-08 13:59:00');
        $this->cleanUp();
        self::assertTrue(Subscription::query()->whereKey($test->id)->exists(), 'a minute short of a day after it ended at 14:00');

        Carbon::setTestNow('2026-10-08 14:00:00');
        $this->cleanUp();
        self::assertFalse(Subscription::query()->whereKey($test->id)->exists());
        self::assertSame([['server' => $this->server->id, 'name' => 'test_ali_1']], FakeProvider::$deleted);
        $given = TestAccount::query()->sole();
        self::assertNull($given->subscription_id, 'the row stays for the quota');
        self::assertNotNull($given->issued_at);
    }

    public function testWithNoGraceItGoesAtOnceAndTrafficEndsItToo(): void
    {
        $this->testsOn(['test_cleanup_hours' => 0]);
        $test = $this->service(TestAccounts::class)->issue($this->ali, $this->server->id);
        $this->usedUp($test);

        $this->cleanUp();

        self::assertFalse(Subscription::query()->whereKey($test->id)->exists(), 'its traffic ran out');
    }

    public function testOneNeverConnectedGoesAfterTheShopsDays(): void
    {
        $this->server->forceFill(['test_on_hold' => true])->save();
        $this->testsOn(['test_unused_days' => 3]);
        $test = $this->service(TestAccounts::class)->issue($this->ali, $this->server->id);

        Carbon::setTestNow('2026-10-10 11:59:00');
        $this->cleanUp();
        self::assertTrue(Subscription::query()->whereKey($test->id)->exists());

        Carbon::setTestNow('2026-10-10 12:00:00');
        $this->cleanUp();
        self::assertFalse(Subscription::query()->whereKey($test->id)->exists());

        $this->testsOn(['test_unused_days' => 0]);
        $kept = $this->service(TestAccounts::class)->issue($this->admin(['telegram_id' => 7010]), $this->server->id);
        Carbon::setTestNow('2027-10-10 12:00:00');
        $this->cleanUp();
        self::assertTrue(Subscription::query()->whereKey($kept->id)->exists(), '0 days: never');
    }

    public function testOneGoneFromItsPanelGoesWithoutAskingItEvenInBackoff(): void
    {
        $this->testsOn(['test_cleanup_hours' => 0]);
        $test = $this->service(TestAccounts::class)->issue($this->ali, $this->server->id);
        $test->forceFill(['status' => SubscriptionStatus::Deleted])->save();
        $this->server->forceFill(['last_error' => 'down', 'last_checked_at' => now()])->save();

        $this->cleanUp();

        self::assertFalse(Subscription::query()->whereKey($test->id)->exists());
        self::assertSame([], FakeProvider::$deleted);
    }

    public function testAPanelInBackoffWaits(): void
    {
        $this->testsOn(['test_cleanup_hours' => 0]);
        $test = $this->service(TestAccounts::class)->issue($this->ali, $this->server->id);
        Carbon::setTestNow('2026-10-07 14:05:00');
        $this->server->forceFill(['last_error' => 'down', 'last_checked_at' => now()])->save();

        $this->cleanUp();

        self::assertTrue(Subscription::query()->whereKey($test->id)->exists(), 'tried on a later run');
    }

    /**
     * A process that died once the panel made a test's client, before the shop recorded it: no service came of it and
     * nobody has its link, so it goes — once that process is surely dead, asked again while the panel is silent.
     */
    public function testAClientOfATestWhoseProcessDiedIsTakenOffItsPanel(): void
    {
        $this->reportGroup();
        $this->testItsProcessDiedOn();
        self::assertSame([['test_ali_1'], 0], [array_keys(FakeProvider::$clients[$this->server->id]), Subscription::query()->count()], 'made, not recorded');

        $this->cleanUp();
        self::assertSame([], FakeProvider::$deleted, 'its process may be at it still');

        Carbon::setTestNow(now()->addSeconds(ProvisioningService::LONGEST_SILENCE + 1));
        FakeProvider::$refusing = [$this->server->id => ['findClient']];
        $this->cleanUp();
        $this->cleanUp();
        self::assertSame([], FakeProvider::$deleted);
        self::assertSame(1, ReportMessage::query()->where('text', 'like', '%مانده باشد%test_ali_1%')->count(), 'the owner told, once');

        FakeProvider::$refusing = [];
        $this->cleanUp();
        self::assertSame([['server' => $this->server->id, 'name' => 'test_ali_1']], FakeProvider::$deleted);
        self::assertSame(0, $this->db()->table('kept_gifts')->count());

        self::assertSame('test_ali_2', $this->service(TestAccounts::class)->issue($this->ali, $this->server->id)->remote_name, 'he may take his one test');
        self::assertSame(0, $this->db()->table('kept_gifts')->count(), 'nothing kept of one that was made');
    }

    public function testAnotherClientByTheNameOfATestThatWasNeverMadeStays(): void
    {
        $this->reportGroup();
        $this->testItsProcessDiedOn();
        FakeProvider::put($this->server, new ClientInfo('test_ali_1', true, downloadBytes: 1, totalBytes: 5, subscriptionUrl: 'https://fake.test/sub/by-hand'));
        Carbon::setTestNow(now()->addHour());

        $this->cleanUp();

        self::assertSame([], FakeProvider::$deleted);
        self::assertSame([1, 0], [ReportMessage::query()->where('text', 'like', '%مانده باشد%test_ali_1%')->count(), $this->db()->table('kept_gifts')->count()]);
    }

    /** A clean-up that stalled while another settled the same client: one made by its name since is another test's. */
    public function testAStalledCleanUpLeavesTheClientMadeByThatNameSince(): void
    {
        $this->testItsProcessDiedOn();
        $client = FakeProvider::$clients[$this->server->id]['test_ali_1'];
        Carbon::setTestNow(now()->addSeconds(ProvisioningService::LONGEST_SILENCE + 1));
        $deletes = null;
        FakeProvider::$onCall = function (int $server, string $call) use ($client, &$deletes): void {
            if ($call === 'findClient' && $deletes === null) {
                $deletes = 0;
                $this->cleanUp();
                $deletes = count(FakeProvider::$deleted);
                // Another test's, its service not recorded yet.
                FakeProvider::put($this->server, $client);
            }
        };

        $this->cleanUp();

        self::assertSame(1, $deletes, 'the other clean-up removed the dead one');
        self::assertCount(1, FakeProvider::$deleted);
        self::assertSame(['test_ali_1'], array_keys(FakeProvider::$clients[$this->server->id]));
    }

    public function testAnUnmadeTestOnAServerWhoseConnectorIsNotInstalledStopsNoOtherRemoval(): void
    {
        $other = $this->sellingServer('هلند', ['test_enabled' => true, 'test_on_hold' => false, 'test_duration_hours' => 2]);
        $test = $this->service(TestAccounts::class)->issue($this->customer(['telegram_id' => 77, 'username' => 'sara']), $other->id);
        $this->testItsProcessDiedOn();
        $this->server->forceFill(['driver' => 'no-such-connector'])->save();
        Carbon::setTestNow(now()->addDays(3));

        $this->cleanUp();

        self::assertFalse(Subscription::query()->whereKey($test->id)->exists());
        self::assertSame(1, $this->db()->table('kept_gifts')->count(), 'looked for once the connector is there again');
    }

    /** ali's test, its client made and its process dead before anything of it was recorded, or taken back. */
    private function testItsProcessDiedOn(): void
    {
        $died = false;
        $insert = 'insert into ' . self::sqlTable('subscriptions');
        $this->db()->beforeExecuting(static function (string $query) use (&$died, $insert): void {
            if (!$died && str_starts_with($query, $insert)) {
                $died = true;
                throw new \RuntimeException('the process died');
            }
        });
        FakeProvider::$onCall = static fn(int $server, string $call) => $call === 'deleteClient' ? throw new \RuntimeException('the process died') : null;
        try {
            $this->service(TestAccounts::class)->issue($this->ali, $this->server->id);
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        }
        FakeProvider::$onCall = null;
        self::assertTrue($died, 'Nothing was cut short.');
    }

    /** An answer that is no word of the client — a refusal, a page of what is in front of the panel — deletes nothing. */
    public function testAPanelWhoseAnswerSaysNothingOfTheClientDeletesNothing(): void
    {
        $this->testsOn(['test_cleanup_hours' => 0]);
        $test = $this->service(TestAccounts::class)->issue($this->ali, $this->server->id);
        $this->usedUp($test);

        // Read before it is judged: refused, and never deleted on the row's word alone.
        FakeProvider::$refusing = [$this->server->id => ['findClient']];
        $this->cleanUp();
        self::assertSame([], FakeProvider::$deleted);

        // Read, and the delete refused: the client is there, so its row stays with it.
        FakeProvider::$refusing = [$this->server->id => ['deleteClient']];
        $this->server->forceFill(['last_error' => null])->save();
        $this->cleanUp();
        self::assertSame(SubscriptionStatus::Expired, $test->refresh()->status);
        self::assertArrayHasKey('test_ali_1', FakeProvider::$clients[$this->server->id]);

        FakeProvider::$refusing = [];
        $this->server->forceFill(['last_error' => null])->save();
        $this->cleanUp();
        self::assertFalse(Subscription::query()->whereKey($test->id)->exists(), 'a later run removes it');
        self::assertCount(1, FakeProvider::$deleted);
    }

    /** A delete the panel made though its answer never came is made: the row goes, and no run asks again. */
    public function testADeleteWhoseAnswerNeverCameIsNotAskedTwice(): void
    {
        $this->testsOn(['test_cleanup_hours' => 0]);
        $test = $this->service(TestAccounts::class)->issue($this->ali, $this->server->id);
        $this->usedUp($test);
        FakeProvider::$unanswered = [$this->server->id => ['deleteClient']];

        $this->cleanUp();
        $this->cleanUp();

        self::assertFalse(Subscription::query()->whereKey($test->id)->exists());
        self::assertCount(1, FakeProvider::$deleted);
    }

    public function testAPaidServiceIsNeverTouchedAndNothingGoesWhileItIsOff(): void
    {
        $this->testsOn(['test_cleanup_hours' => 0]);
        $paid = $this->subscription($this->ali, $this->plan([], $this->server), $this->server, 'ali_1', ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDay()]);
        $test = $this->service(TestAccounts::class)->issue($this->admin(['telegram_id' => 7010]), $this->server->id);
        $this->usedUp($test);

        $this->testsOn(['test_cleanup' => false, 'test_cleanup_hours' => 0]);
        $this->cleanUp();
        self::assertTrue(Subscription::query()->whereKey($test->id)->exists(), 'off: kept');

        $this->testsOn(['test_cleanup_hours' => 0]);
        $this->cleanUp();
        self::assertFalse(Subscription::query()->whereKey($test->id)->exists());
        self::assertTrue(Subscription::query()->whereKey($paid->id)->exists());
    }

    public function testATestItsPanelExtendedMeanwhileIsKept(): void
    {
        $this->testsOn(['test_cleanup_hours' => 0]);
        $test = $this->service(TestAccounts::class)->issue($this->ali, $this->server->id);
        Carbon::setTestNow('2026-10-07 14:10:00');
        // Support gave it two days on the panel after the shop last read it: the row still says it ended at 14:00.
        $test->forceFill(['expires_at' => now()->addDays(2)]);
        FakeProvider::mirror($test);

        $this->cleanUp();

        $kept = Subscription::query()->findOrFail($test->id);
        self::assertSame('2026-10-09T14:10:00+00:00', $kept->expires_at?->toIso8601String(), 'read from its panel');
        self::assertNull($kept->ended_at, 'running again');
        self::assertSame([], FakeProvider::$deleted);
    }

    public function testATestFirstConnectedSinceTheSyncIsKept(): void
    {
        $this->server->forceFill(['test_on_hold' => true])->save();
        $this->testsOn(['test_unused_days' => 3]);
        $test = $this->service(TestAccounts::class)->issue($this->ali, $this->server->id);
        Carbon::setTestNow('2026-10-10 12:00:00');
        // The customer connected a minute ago: the panel started its clock, the shop has not read it yet.
        $test->forceFill(['starts_at' => now()->subMinute(), 'expires_at' => now()->addHours(24)->subMinute()]);
        FakeProvider::mirror($test);

        $this->cleanUp();

        self::assertTrue(Subscription::query()->whereKey($test->id)->exists());
        self::assertSame([], FakeProvider::$deleted);
    }

    public function testAStoppedAgentsShopIsCleanedUpToo(): void
    {
        $bot = $this->agentBot();
        $test = CurrentBot::run($bot, function (): Subscription {
            $this->testsOn(['test_cleanup_hours' => 0]);

            return $this->service(TestAccounts::class)->issue($this->customer(['telegram_id' => 7003, 'username' => 'reza']), $this->server->id);
        });
        $bot->forceFill(['token' => null])->save();
        Carbon::setTestNow('2026-10-07 14:10:00');

        $this->cleanUp();

        self::assertFalse(Subscription::acrossShops()->whereKey($test->id)->exists(), 'its bot no longer runs, its tests still go');
    }

    public function testADeadProcesssClaimIsGivenBack(): void
    {
        $this->testsOn(['test_cleanup' => false]);
        TestAccount::query()->create(['user_id' => $this->ali->id, 'server_id' => $this->server->id, 'traffic_bytes' => 1, 'duration_hours' => 1, 'on_hold' => true]);

        Carbon::setTestNow('2026-10-07 12:29:00');
        $this->cleanUp();
        self::assertSame(1, TestAccount::query()->count(), 'maybe still being made');

        Carbon::setTestNow('2026-10-07 12:31:00');
        $this->cleanUp();
        self::assertSame(0, TestAccount::query()->count());
    }

    /**
     * A process that only stalled while the panel made a test, so long that the clean-up may have been at it: at 20
     * minutes its client alone is gone, at 40 its claim too — and it wakes. It hands nothing over, and leaves nothing.
     */
    #[TestWith([20])]
    #[TestWith([40])]
    public function testAProcessThatWakesAfterTheCleanUpHandsNoTestOver(int $minutes): void
    {
        $stalled = false;
        $insert = 'insert into ' . self::sqlTable('subscriptions');
        // Between the panel's answer and the shop's record of it.
        $this->db()->beforeExecuting(function (string $query) use (&$stalled, $insert, $minutes): void {
            if (!$stalled && str_starts_with($query, $insert)) {
                $stalled = true;
                Carbon::setTestNow(now()->addMinutes($minutes));
                $this->cleanUp();
            }
        });

        try {
            $this->service(TestAccounts::class)->issue($this->ali, $this->server->id);
            self::fail('A test was handed over whose client is gone.');
        } catch (NoServerAvailableException) {
            self::assertTrue($stalled);
        }

        self::assertSame([[], 0, 0, 0], [
            FakeProvider::$clients[$this->server->id] ?? [],
            Subscription::query()->count(),
            TestAccount::query()->count(),
            $this->db()->table('kept_gifts')->count(),
        ], 'no client, service or claim');
        self::assertSame(SubscriptionStatus::Active, $this->service(TestAccounts::class)->issue($this->ali, $this->server->id)->status, 'his test is still his to take');
    }

    public function testSupportDeletingATestKeepsItsRow(): void
    {
        $test = $this->service(TestAccounts::class)->issue($this->ali, $this->server->id);

        $this->service(ProvisioningService::class)->delete($test);

        self::assertNull(TestAccount::query()->sole()->subscription_id);
    }

    /**
     * The shop's test accounts on, cleaned up a day after they end and a week after they were made unused — `$overrides`
     * on top.
     *
     * @param array<string, mixed> $overrides
     */
    private function testsOn(array $overrides = []): void
    {
        $this->botSettings('test_accounts', $overrides + [
            'test_enabled' => true,
            'test_per_user' => 1,
            'test_period_days' => 0,
            'test_daily_limit' => 0,
            'test_newcomers_only' => false,
            'test_cleanup' => true,
            'test_cleanup_hours' => 24,
            'test_unused_days' => 7,
        ]);
    }

    /** The test's traffic used up on its panel and as the last sync left the row. */
    private function usedUp(Subscription $test): void
    {
        $test->forceFill(['status' => SubscriptionStatus::Expired, 'download_bytes' => $test->traffic_limit_bytes])->save();
        FakeProvider::mirror($test);
    }

    private function cleanUp(): void
    {
        $this->service(CleanupServicesTask::class)->run();
    }
}

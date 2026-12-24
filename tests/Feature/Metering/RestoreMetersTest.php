<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Core\Scheduling\Budget;
use App\Modules\Agency\Enums\TrafficTransactionType;
use App\Modules\Agency\Models\TrafficTransaction;
use App\Modules\Backups\BackupAnalysis;
use App\Modules\Backups\BackupReader;
use App\Modules\Backups\BackupScope;
use App\Modules\Backups\Restorer;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Metering\Tasks\RollupUsageTask;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\MigrationLeftover;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Tasks\MigrationsTask;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\BackupFiles;

/**
 * A restore over «پرداخت به ازای مصرف» (Backups\ShopMeters): a shop's takes its wallets, charges and services back while
 * the agent's traffic and the panels' counts stay as they are now — so its services go on from what the agent's traffic
 * gave by now: no byte is drawn twice, none is lost to it, and what was used since the backup is not taken from a wallet
 * that lost its later top-ups. One sold since goes, its client removed from its panel; one moved since stays where it is:
 * none runs for nobody. The whole installation's takes the agent's traffic back too, meters it all again, once, and leaves
 * the clients alone.
 */
final class RestoreMetersTest extends DatabaseTestCase
{
    use BackupFiles {
        backup as private backupOf;
    }
    use MeteredServices;

    private const GB = Traffic::GIGABYTE;
    private const MB = Traffic::MEGABYTE;

    /** The agent's traffic as each test starts, in GB. */
    private const POOL = 100;

    private Server $server;
    private Bot $bot;
    private Plan $plan;
    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        // What the meter's task swallows and logs must not hide a failure.
        $this->logs();
        $this->server = $this->sellingServer();
        $this->bot = $this->agentBot(traffic: self::POOL);
        CurrentBot::run($this->bot, function (): void {
            $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 0]);
            $this->plan = $this->usagePlan($this->server);
            $this->ali = $this->wallet($this->customer(['telegram_id' => 1001]), '50000');
        });
    }

    protected function tearDown(): void
    {
        $this->service(Budget::class)->turn(null);

        parent::tearDown();
    }

    public function testAShopsRestoreDrawsNoByteTwiceAndSwitchesOnAServiceItsWalletPaysForAgain(): void
    {
        $service = $this->sold('ali_1');
        $this->uses($service, 2 * self::GB);
        $this->minute();
        $file = $this->backup();
        $this->uses($service, 12 * self::GB);
        $this->minute();
        self::assertSame([88 * self::GB, '-10000.00', false], [$this->pool(), $this->balance(), $this->on($service)], 'used up since: 10 GB more drawn, the wallet in debt, the service off on its panel');

        $this->restore($file);
        self::assertSame([88 * self::GB, '40000.00', 12 * self::GB], [$this->pool(), $this->balance(), $this->row($service)->meter_counter_bytes], 'the wallet as it was, its counter where the agent\'s traffic gave up to');
        $this->minute();
        $this->minute();
        self::assertSame([88 * self::GB, '40000.00', true], [$this->pool(), $this->balance(), $this->on($service)], 'neither drawn nor charged again, and on again');
        self::assertSame(1, $this->charges(), 'nothing was open at the backup: no charge of the restore\'s own');

        $this->uses($service, 13 * self::GB);
        $this->minute();
        self::assertSame([87 * self::GB, '35000.00'], [$this->pool(), $this->balance()], 'what it uses from now on, once from each');
    }

    public function testBytesNotDrawnAtTheBackupAndDrawnSinceAreGivenOnceAndThoseNotDrawnYetAreMeteredAgain(): void
    {
        $this->leastCharge('1000000');
        $service = $this->sold('ali_1');
        $this->uses($service, 300 * self::MB);
        $this->minute();
        self::assertSame([self::POOL * self::GB, 300 * self::MB], [$this->pool(), $this->row($service)->meter_unbilled_bytes], 'under a GB: neither charged nor drawn yet');
        $file = $this->backup();
        $this->uses($service, 1500 * self::MB);
        $this->minute();
        self::assertSame(self::POOL * self::GB - 1500 * self::MB, $this->pool(), 'drawn, the 300 MB of the backup among them');
        $this->uses($service, 1900 * self::MB);
        $this->minute();

        $this->restore($file);
        $row = $this->row($service);
        self::assertSame([1500 * self::MB, 300 * self::MB], [$row->meter_counter_bytes, $row->meter_unbilled_bytes], 'back to what the agent\'s traffic gave up to; what the wallet owed at the backup, it owes');
        $given = $this->lastCharge();
        self::assertSame([$service->id, 0, '0.00', 300 * self::MB, null], [$given->subscription_id, $given->bytes, $given->amount, $given->pool_bytes, $given->wallet_transaction_id], 'the backup\'s 300 MB: given since, said so');

        $this->minute();
        self::assertSame(700 * self::MB, $this->row($service)->meter_unbilled_bytes, 'the 400 MB the agent\'s traffic did not give yet, metered');
        self::assertSame(self::POOL * self::GB - 1500 * self::MB, $this->pool());
        $this->leastCharge('1000');
        $this->minute();
        self::assertSame(self::POOL * self::GB - 1900 * self::MB, $this->pool(), 'every byte its panel counted, once');
        self::assertSame(intdiv(700 * 5000, 1024), 50000 - (int) $this->balance());
    }

    public function testARestoreWithNothingDrawnSinceTheBackupGoesOnFromTheFilesCount(): void
    {
        $this->leastCharge('1000000');
        $service = $this->sold('ali_1');
        $this->uses($service, 300 * self::MB);
        $this->minute();
        $file = $this->backup();
        $this->uses($service, 800 * self::MB);
        $this->minute();

        $this->restore($file);
        self::assertSame([300 * self::MB, 300 * self::MB, 0], [$this->row($service)->meter_counter_bytes, $this->row($service)->meter_unbilled_bytes, $this->charges()]);
        $this->minute();
        $this->leastCharge('1000');
        $this->minute();
        self::assertSame(self::POOL * self::GB - 800 * self::MB, $this->pool(), 'drawn once, none of it lost');
    }

    public function testAServiceDeletedSinceTheBackupIsNotDrawnForAgainWhenItsClientIsFoundGone(): void
    {
        $service = $this->sold('ali_1');
        $new = $this->sold('ali_2');
        $this->uses($service, 2 * self::GB);
        $this->minute();
        $this->uses($service, 2 * self::GB + 100 * self::MB);
        $this->uses($new, 100 * self::MB);
        $this->minute();
        $file = $this->backup();
        CurrentBot::run($this->bot, function () use ($service, $new): void {
            foreach ([$service, $new] as $one) {
                $this->service(ProvisioningService::class)->delete($this->row($one));
            }
        });
        $pool = $this->pool();
        self::assertSame(98 * self::GB - 200 * self::MB, $pool, 'each charged its last bytes as it went');

        $this->restore($file);
        $before = (int) $this->balance();
        $this->minute();
        $this->minute();
        self::assertSame($pool, $this->pool(), 'the agent\'s traffic gave them as they were deleted');
        self::assertSame(2 * intdiv(100 * 5000, 1024), $before - (int) $this->balance(), 'the wallet, back to before that, pays them');
    }

    public function testTheStateFromBeforeARestoreBroughtBackDrawsNothingAgainForAServiceItRemoved(): void
    {
        $old = $this->backup();
        $service = $this->sold('ali_1');
        $this->uses($service, 2 * self::GB);
        $this->minute();
        $this->uses($service, 2 * self::GB + 100 * self::MB);
        $this->minute();
        $before = $this->backup();
        $this->restore($old);
        self::assertSame([0, 98 * self::GB - 100 * self::MB], [$this->allServices(), $this->pool()], 'sold after the backup: the shop knows it no more, and its last 100 MB are drawn as it goes');

        $this->restore($before);
        self::assertSame([2, 0, 100 * self::MB], [$this->charges(), $this->lastCharge()->bytes, $this->lastCharge()->pool_bytes], 'the 100 MB: given, said so');
        self::assertSame([SubscriptionStatus::Deleted, 1], [$this->row($service)->status, $this->leftovers()], 'its client waits to be removed: the undo does not bring it back');
        $this->uses($service, 3 * self::GB);
        $this->minute();
        $this->cleaned();
        $this->restore($before);
        $this->minute();
        self::assertSame([false, SubscriptionStatus::Deleted, 98 * self::GB - 100 * self::MB], [$this->onPanel($service), $this->row($service)->status, $this->pool()], 'its client is removed, and nothing drawn for it again');
    }

    public function testAServiceSoldSinceTheBackupGoesWithItsMoneyAndItsClient(): void
    {
        $file = $this->backup();
        $service = $this->sold('ali_1');
        $term = CurrentBot::run($this->bot, fn(): Subscription => $this->mirrored($this->subscription($this->ali, $this->plan(['traffic_gb' => 10], $this->server), $this->server, 'term_1')));
        $this->uses($service, self::GB);
        $this->minute();
        $this->uses($service, self::GB + 100 * self::MB);
        $this->minute();
        self::assertSame([99 * self::GB, '45000.00'], [$this->pool(), $this->balance()], 'the last 100 MB neither charged nor drawn yet');

        $this->restore($file);
        self::assertSame([0, '50000.00', 99 * self::GB - 100 * self::MB], [$this->allServices(), $this->balance(), $this->pool()], 'the money is back, and the agent\'s traffic gave all of it');
        $line = TrafficTransaction::query()->where('bot_id', $this->bot->id)->latest('id')->firstOrFail();
        self::assertSame([TrafficTransactionType::Usage, -100 * self::MB, null, 'مصرف ۱ سرویس که با بازگردانی پشتیبان حذف شد'], [$line->type, $line->bytes, $line->order_id, $line->description]);
        $left = MigrationLeftover::pending()->sole();
        self::assertSame([$this->server->id, 'ali_1', null, null], [$left->server_id, $left->remote_name, $left->subscription_id, $left->migration_id]);

        $this->cleaned();
        self::assertSame([false, true, 0], [$this->onPanel($service), $this->onPanel($term), $this->leftovers()], 'its client is removed; the one of a term, which ends by itself, is not');
        $this->minute();
        self::assertSame(99 * self::GB - 100 * self::MB, $this->pool());
    }

    public function testSoldAndRestoredAgainAndAgainNoClientStaysOn(): void
    {
        $file = $this->backup();
        foreach ([1, 2, 3] as $time) {
            $this->uses($this->sold("ali_{$time}"), self::GB);
            $this->minute();
            $this->restore($file);
            $this->cleaned();
            self::assertSame([[], (self::POOL - $time) * self::GB], [FakeProvider::$clients[$this->server->id], $this->pool()]);
        }
    }

    public function testAClientAPanelOutOfReachKeepsIsRemovedOnceItAnswers(): void
    {
        $file = $this->backup();
        $service = $this->sold('ali_1');
        FakeProvider::$down[] = $this->server->id;
        $this->restore($file);
        $this->cleaned();
        self::assertSame([true, 1], [$this->onPanel($service), $this->leftovers()], 'still to remove');
        self::assertNotNull(MigrationLeftover::pending()->sole()->last_error);

        FakeProvider::$down = [];
        $this->cleaned();
        self::assertTrue($this->onPanel($service), 'left alone until its backoff is over');
        Carbon::setTestNow(now()->addMinutes(Server::BACKOFF_MINUTES + 1));
        $this->cleaned();
        self::assertSame([false, 0], [$this->onPanel($service), $this->leftovers()]);
    }

    public function testAStateBroughtBackAfterItsClientWasRemovedFindsItGone(): void
    {
        $old = $this->backup();
        $service = $this->sold('ali_1');
        $this->uses($service, self::GB + 100 * self::MB);
        $this->minute();
        $before = $this->backup();
        $this->restore($old);
        $this->cleaned();
        $pool = $this->pool();

        $this->restore($before);
        $this->minute();
        $this->minute();
        self::assertSame([SubscriptionStatus::Deleted, $pool, 0], [$this->row($service)->status, $this->pool(), $this->leftovers()], 'gone from its panel, and drawn for once');
    }

    public function testAnOlderFileDoesNotTakeBackAClientWaitingToBeRemoved(): void
    {
        $old = $this->backup();
        $service = $this->sold('ali_1');
        $this->minute();
        $file = $this->backup();
        $this->uses($service, 5 * self::GB);
        for ($i = 0; $i < 10; $i++) {
            $this->minute();
        }
        FakeProvider::$down[] = $this->server->id;
        $this->restore($old);
        self::assertSame(95 * self::GB, $this->pool());

        // The file says nothing of the 5 GB: metered on, they would be drawn again.
        $this->restore($file);
        self::assertSame([SubscriptionStatus::Deleted, null, 1], [$this->row($service)->status, $this->row($service)->last_synced_at, $this->leftovers()]);
        FakeProvider::$down = [];
        Carbon::setTestNow(now()->addMinutes(Server::BACKOFF_MINUTES + 1));
        $this->minute();
        $this->cleaned();
        $this->minute();
        self::assertSame([95 * self::GB, false, SubscriptionStatus::Deleted], [$this->pool(), $this->onPanel($service), $this->row($service)->status]);
    }

    public function testAServiceMovedSinceTheBackupStaysWhereItIsAndIsMeteredThere(): void
    {
        $service = $this->sold('ali_1');
        $this->uses($service, self::GB);
        $this->minute();
        $file = $this->backup();
        $this->uses($service, 2 * self::GB + 100 * self::MB);
        $this->minute();
        $moved = $this->moved($service, $this->sellingServer());
        $this->uses($moved, 2 * self::GB);
        $this->minute();
        $this->uses($moved, 2 * self::GB + 50 * self::MB);
        $this->minute();
        $open = $this->open($moved);
        self::assertSame(self::POOL * self::GB, $this->pool() + 4 * self::GB + 150 * self::MB - $open, 'each byte given or still to give');
        self::assertGreaterThan(0, $open);
        $place = ['server_id', 'remote_name', 'subscription_url', 'configs', 'credentials', 'prior_used_bytes', 'upload_bytes', 'download_bytes', 'last_synced_at', 'meter_panel_off'];
        $was = $this->row($service)->only($place);

        $pool = $this->pool();
        $this->restore($file);
        self::assertEquals($was, $this->row($service)->only($place), 'its panel is not restored: it stays on it');
        self::assertSame([$pool, '45000.00', 0], [$this->pool(), $this->balance(), $this->leftovers()], 'the wallet as it was');
        $this->minute();
        self::assertSame([$open, true], [$this->open($moved), $this->on($moved)], 'what was not drawn yet, metered again');
        $this->uses($moved, 10 * self::GB);
        $this->minute();
        self::assertSame(self::POOL * self::GB - 12 * self::GB - 100 * self::MB, $this->pool(), 'every byte of both clients, once');
        self::assertSame([$this->server->id => [], $moved->server_id => [$moved->remote_name]], array_map(array_keys(...), FakeProvider::$clients));
    }

    /** A backup made as the process moving a service had died, the move finished since: it is not finished once more. */
    public function testAMoveCutShortAtTheBackupAndFinishedSinceIsNotFinishedAgain(): void
    {
        $service = $this->sold('ali_1');
        $target = $this->fakeServer('هلند');
        $this->inbound($target, '7');
        $this->db()->beforeExecuting(static function (string $query) use (&$died): void {
            if ($died === null && FakeProvider::$deleted !== []) {
                $died = true;
                throw new \RuntimeException('the process died');
            }
        });
        try {
            $this->moved($service, $target);
            self::fail('Nothing was cut short.');
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        }
        $file = $this->backup();
        Carbon::setTestNow(now()->addHour());
        $this->cleaned();
        $this->uses($this->row($service), 3 * self::GB);
        $this->minute();
        self::assertSame([$target->id, 97 * self::GB], [$this->row($service)->server_id, $this->pool()], 'moved, and metered there');

        $this->restore($file);
        self::assertSame([$target->id, null], [$this->row($service)->server_id, $this->row($service)->getRawOriginal('moving')], 'where it is now, no move of it under way');
        $this->minute();
        $this->minute();
        self::assertSame([97 * self::GB, 3 * self::GB, '50000.00'], [$this->pool(), $this->row($service)->meter_counter_bytes, $this->balance()], 'nothing drawn nor charged again');
    }

    public function testBytesNotDrawnBeforeAMoveAreMeteredAgainThoughTheCounterCannotGoBackOverThem(): void
    {
        $this->leastCharge('1000000');
        $service = $this->sold('ali_1');
        $file = $this->backup();
        $this->uses($service, 300 * self::MB);
        $this->minute();
        $moved = $this->moved($service, $this->sellingServer());
        $this->uses($moved, 200 * self::MB);
        $this->minute();
        self::assertSame([self::POOL * self::GB, 500 * self::MB], [$this->pool(), $this->open($moved)]);

        $this->restore($file);
        $this->minute();
        self::assertSame(500 * self::MB, $this->open($moved), '300 MB of the client before the move, 200 MB of this one');
        $this->uses($moved, 800 * self::MB);
        $this->minute();
        self::assertSame(self::POOL * self::GB - 1100 * self::MB, $this->pool());
    }

    public function testAServiceGoneFromItsPanelAtTheBackupAndBackSinceIsMeteredOn(): void
    {
        $service = $this->sold('ali_1');
        $this->uses($service, self::GB);
        $this->minute();
        $client = FakeProvider::$clients[$this->server->id]['ali_1'];
        unset(FakeProvider::$clients[$this->server->id]['ali_1']);
        $this->minute();
        self::assertSame(SubscriptionStatus::Deleted, $this->row($service)->status);
        $file = $this->backup();
        FakeProvider::put($this->server, $client);
        $this->minute();
        $this->minute();
        self::assertSame(SubscriptionStatus::Active, $this->row($service)->status, 'its panel has it again');

        Carbon::setTestNow(now()->addDays(4));
        $this->restore($file);
        $this->uses($service, 3 * self::GB);
        $this->minute();
        self::assertSame([SubscriptionStatus::Active, null, 97 * self::GB], [$this->row($service)->status, $this->row($service)->ended_at, $this->pool()], 'it runs: neither forgotten for the file\'s word nor free');
    }

    public function testAServiceOfTheFileNeverTakesTheClientAnotherHasNow(): void
    {
        $this->uses($first = $this->sold('ali'), self::GB);
        $this->minute();
        $term = CurrentBot::run($this->bot, fn(): Subscription => $this->mirrored($this->subscription($this->ali, $this->plan(['traffic_gb' => 10], $this->server), $this->server, 'reza')));
        $file = $this->backup();
        CurrentBot::run($this->bot, function () use ($first, $term): void {
            foreach ([$first, $term] as $one) {
                $this->service(ProvisioningService::class)->delete($this->row($one));
            }
        });
        // The names, free again, are two others' now, both paid as they are used.
        $this->uses($this->sold('ali'), 2 * self::GB);
        $this->uses($this->sold('reza'), 3 * self::GB);
        $this->minute();
        $pool = $this->pool();
        self::assertSame(94 * self::GB, $pool);

        $this->restore($file);
        self::assertSame([SubscriptionStatus::Deleted, SubscriptionStatus::Deleted], [$this->row($first)->status, $this->row($term)->status], 'not theirs any more');
        $this->minute();
        $this->cleaned();
        $this->minute();
        self::assertSame([[], $pool, 0], [FakeProvider::$clients[$this->server->id], $this->pool(), $this->leftovers()], 'the two sold since are removed, and nothing is drawn twice');
    }

    public function testAServiceMovedOntoAnothersNameSinceTheBackupKeepsIt(): void
    {
        $target = $this->sellingServer();
        $moving = $this->sold('ali');
        $other = CurrentBot::run($this->bot, fn(): Subscription => $this->meteredService($this->ali, $this->plan, $target, 'ali'));
        $file = $this->backup();
        CurrentBot::run($this->bot, fn() => $this->service(ProvisioningService::class)->delete($this->row($other)));
        $moved = $this->moved($moving, $target);
        self::assertSame('ali', $moved->remote_name);

        $this->restore($file);
        $this->uses($moved, 2 * self::GB);
        $this->minute();
        $this->cleaned();
        self::assertSame([$target->id, 'ali', 98 * self::GB], [$this->row($moving)->server_id, $this->row($moving)->remote_name, $this->pool()]);
        self::assertSame([SubscriptionStatus::Deleted, 'ali~' . $other->id], [$this->row($other)->status, $this->row($other)->remote_name], 'its name marked: another service is by it');
        self::assertTrue($this->on($moved));
    }

    public function testTheWarningCountsAndNamesTheServicesARestoreRemoves(): void
    {
        $kept = $this->sold('kept');
        $file = $this->backup();
        $whole = $this->backup(BackupScope::installation());
        self::assertSame([], $this->analysed($file)->warnings());

        $this->sold('new_1');
        CurrentBot::run($this->bot, fn() => $this->subscription($this->ali, $this->plan(['traffic_gb' => 10], $this->server), $this->server, 'term_1'));
        self::assertSame(["حذف می‌شود: ۱ سرویس «پرداخت به ازای مصرف» که بعد از این پشتیبان فروخته شده: \u{2068}new_1\u{2069}. کلاینتشان از پنل هم پاک می‌شود و با بازگردانی حالت قبل هم برنمی‌گردد؛ به مشتری‌هایشان سرویس تازه بفروشید."], $this->analysed($file)->warnings());

        foreach (range(2, 7) as $n) {
            $this->sold("new_{$n}");
        }
        Subscription::acrossShops()->where('remote_name', 'new_7')->update(['status' => SubscriptionStatus::Deleted->value]);
        self::assertSame([$kept->id + 1, 6], [array_key_first($this->analysed($file)->removed), count($this->analysed($file)->removed)], 'one gone from its panel already is not said to be removed');
        self::assertStringContainsString('۶ سرویس «پرداخت به ازای مصرف»', $this->analysed($file)->warnings()[0]);
        self::assertStringContainsString("\u{2068}new_5\u{2069} و ۱ سرویس دیگر.", $this->analysed($file)->warnings()[0]);
        self::assertSame([], $this->analysed($whole)->warnings(), 'the whole installation\'s leaves the clients alone');
    }

    public function testACountThatStartedAfreshSinceTheBackupIsNotMeteredAgain(): void
    {
        $service = $this->sold('ali_1');
        $this->uses($service, 5 * self::GB);
        $this->minute();
        $file = $this->backup();
        // Reset on its panel: read so twice, it is a count started afresh.
        foreach ([1, 2] as $gb) {
            $this->uses($service, $gb * self::GB);
            $this->minute();
        }
        $pool = $this->pool();
        self::assertSame(2 * self::GB, $this->row($service)->meter_counter_bytes);

        $this->restore($file);
        $this->minute();
        $this->uses($service, 3 * self::GB);
        $this->minute();
        $this->minute();
        self::assertSame($pool - self::GB, $this->pool(), 'the GB used since the restore alone');
    }

    /** @return array<string, array{int}> */
    public static function seeds(): array
    {
        return ['seed 3' => [3], 'seed 11' => [11], 'seed 2026' => [2026]];
    }

    /** Growth, minutes, backups and restores of any of them, in any order: the agent's traffic gave what the panel counted. */
    #[DataProvider('seeds')]
    public function testWhateverIsRestoredTheAgentsTrafficGivesEachByteOnce(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        $service = $this->sold('ali_1');
        $used = 0;
        $this->minute();
        $files = [$this->backup()];
        for ($step = 1; $step <= 60; $step++) {
            switch ($random->getInt(1, 8)) {
                case 1:
                    $files[] = $this->backup();
                    break;
                case 2:
                    $this->restore($files[$random->getInt(0, count($files) - 1)]);
                    break;
                case 3:
                    $this->leastCharge((string) $random->getInt(1, 8000));
                    break;
                default:
                    $used += $random->getInt(1, 700) * self::MB;
                    $this->uses($service, $used);
            }
            $this->minute();
            $open = $this->open($service);
            self::assertSame([$used, $used], [$this->row($service)->meter_counter_bytes, self::POOL * self::GB - $this->pool() + $open], "seed {$seed}, step {$step}: read to the end, and each byte given or still to give");
            self::assertGreaterThanOrEqual(0, $open);
        }
    }

    /** @return array<string, array{int}> */
    public static function shopSeeds(): array
    {
        return ['seed 5' => [5], 'seed 17' => [17], 'seed 404' => [404], 'seed 2027' => [2027]];
    }

    /**
     * Services sold, used, moved and deleted, clients removed, backups and restores of any of them, in any order: the
     * agent's traffic gave what every client was seen to use, and no client is on for nobody.
     */
    #[DataProvider('shopSeeds')]
    public function testWhateverAShopDoesAndRestoresNoClientRunsFreeAndNoByteIsDrawnTwice(int $seed): void
    {
        $random = new Randomizer(new Mt19937($seed));
        $servers = [$this->server, $this->sellingServer()];
        CurrentBot::run($this->bot, fn() => $this->wallet($this->ali, '100000000'));
        $used = 0;
        $files = [$this->backup()];
        for ($step = 1; $step <= 90; $step++) {
            $running = Subscription::acrossShops()->where('status', SubscriptionStatus::Active->value)->get()->filter($this->onPanel(...))->values();
            $one = $running->isEmpty() ? null : $running[$random->getInt(0, $running->count() - 1)];
            match ($random->getInt(1, 12)) {
                1, 2 => $files[] = $this->backup(),
                3 => $this->restore($files[$random->getInt(0, count($files) - 1)]),
                4 => $this->restore($files[count($files) - 1]),
                5 => $one !== null ? $this->moved($one, $servers[$one->server_id === $servers[0]->id ? 1 : 0]) : null,
                6 => $one !== null ? CurrentBot::run($this->bot, fn() => $this->service(ProvisioningService::class)->delete($this->row($one))) : null,
                7 => $this->cleaned(),
                8 => $this->leastCharge((string) $random->getInt(1, 8000)),
                9 => $this->soldByAFreeName($random->getInt(1, 5)),
                default => null,
            };
            foreach (Subscription::acrossShops()->with('server')->where('status', SubscriptionStatus::Active->value)->get()->filter($this->onPanel(...)) as $service) {
                $more = $random->getInt(0, 500) * self::MB;
                $used += $more;
                $this->uses($service, FakeProvider::$clients[$service->server_id][$service->remote_name]->downloadBytes + $more);
            }
            $this->minute();

            $rows = Subscription::acrossShops()->get();
            self::assertSame($used, self::POOL * self::GB - $this->pool() + $rows->sum($this->open(...)), "seed {$seed}, step {$step}: each byte given or still to give");
            $known = [];
            foreach ([...$rows->where('status', SubscriptionStatus::Active), ...MigrationLeftover::pending()->get()] as $row) {
                $known["{$row->server_id}/{$row->remote_name}"] = true;
            }
            foreach (FakeProvider::$clients as $server => $clients) {
                foreach (array_keys($clients) as $name) {
                    self::assertArrayHasKey("{$server}/{$name}", $known, "seed {$seed}, step {$step}: metered, or waiting to be removed");
                }
            }
        }
    }

    public function testTheWholeInstallationsRestoreDrawsOnceWhatWasUsedSinceTheBackup(): void
    {
        $service = $this->sold('ali_1');
        $this->uses($service, 2 * self::GB);
        $this->minute();
        $file = $this->backup(BackupScope::installation());
        $this->uses($service, 7 * self::GB);
        $this->minute();

        $this->restore($file);
        self::assertSame([98 * self::GB, 2 * self::GB], [$this->pool(), $this->row($service)->meter_counter_bytes], 'the agent\'s traffic is back with the services\' counters');
        $this->minute();
        self::assertSame([93 * self::GB, '15000.00'], [$this->pool(), $this->balance()], 'metered again, once: from the agent\'s traffic, and from the wallet as the backup had it');
    }

    public function testTheWholeInstallationsRestoreLeavesTheClientsAlone(): void
    {
        $file = $this->backup(BackupScope::installation());
        $service = $this->sold('ali_1');
        $this->restore($file);
        $this->cleaned();
        self::assertSame([0, true, 0], [$this->allServices(), $this->onPanel($service), $this->leftovers()]);
    }

    /** @return array<string, array{bool}> */
    public static function scopes(): array
    {
        return ['a shop' => [false], 'the whole installation' => [true]];
    }

    #[DataProvider('scopes')]
    public function testAServiceThatComesBackSwitchedOffIsNotDeletedForTheDaysBeforeTheRestore(bool $whole): void
    {
        CurrentBot::run($this->bot, fn() => $this->botSettings('payg', ['payg_delete_after_days' => 7]));
        $service = $this->sold('ali_1');
        $this->uses($service, 10 * self::GB);
        $this->minute();
        self::assertNotNull($this->row($service)->meter_off_at, 'its wallet is empty');
        $file = $this->backup($whole ? BackupScope::installation() : null);
        CurrentBot::run($this->bot, fn() => $this->wallet($this->ali, '30000'));
        $this->minute();
        self::assertTrue($this->on($service), 'topped up');

        Carbon::setTestNow(now()->addDays(10));
        $this->restore($file);
        $this->minute();
        $this->service(RollupUsageTask::class)->run();
        self::assertSame([1, false], [$this->allServices(), $this->on($service)], 'off again as the wallet is empty again, for no longer than the restore');

        Carbon::setTestNow(now()->addDays(8));
        $this->minute();
        $this->service(RollupUsageTask::class)->run();
        self::assertSame(0, $this->allServices(), 'nobody topped up in its days since');
    }

    private function sold(string $name): Subscription
    {
        return CurrentBot::run($this->bot, fn(): Subscription => $this->meteredService($this->ali, $this->plan, $this->server, $name));
    }

    /** A service by one of a few names a buyer may choose, unless a service has it or a client is by it already. */
    private function soldByAFreeName(int $name): void
    {
        if (Subscription::acrossShops()->where('remote_name', "ali_{$name}")->doesntExist() && !isset(FakeProvider::$clients[$this->server->id]["ali_{$name}"])) {
            $this->sold("ali_{$name}");
        }
    }

    private function leastCharge(string $toman): void
    {
        CurrentBot::run($this->bot, fn() => $this->botSettings('payg', ['payg_least_charge' => $toman]));
    }

    /** The client's count on its panel now: `$bytes` in all. */
    private function uses(Subscription $service, int $bytes): void
    {
        $this->clientUsed($service, $bytes);
    }

    /** The service moved to another server, its client on the one before removed: as it is now. */
    private function moved(Subscription $service, Server $target): Subscription
    {
        CurrentBot::run($this->bot, fn() => $this->service(ProvisioningService::class)->move($this->row($service), $target, leavePrevious: false));

        return $this->row($service);
    }

    /** The scheduler's turn at the clients left on panels to remove. */
    private function cleaned(): void
    {
        $this->service(MigrationsTask::class)->run();
    }

    /** How many clients still wait to be removed. */
    private function leftovers(): int
    {
        return MigrationLeftover::pending()->count();
    }

    /** The scheduler's next minute. */
    private function minute(): void
    {
        Carbon::setTestNow(now()->addMinute());
        $this->service(MeterUsageTask::class)->run();
    }

    /** A backup made now: the agent's shop's, unless another scope is given. */
    private function backup(?BackupScope $scope = null): string
    {
        return $this->backupOf($scope ?? BackupScope::shop($this->bot->id));
    }

    private function analysed(string $path): BackupAnalysis
    {
        return $this->service(Restorer::class)->analyse($path, $this->service(BackupReader::class)->read($path));
    }

    private function row(Subscription $service): Subscription
    {
        return Subscription::acrossShops()->findOrFail($service->id);
    }

    private function allServices(): int
    {
        return Subscription::acrossShops()->count();
    }

    private function charges(): int
    {
        return UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->count();
    }

    private function lastCharge(): UsageCharge
    {
        return UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->orderByDesc('id')->firstOrFail();
    }

    /** What is left of the agent's traffic. */
    private function pool(): int
    {
        return $this->bot->trafficBalance();
    }

    /** The bytes metered of the service that the agent's traffic has not given yet. */
    private function open(Subscription $service): int
    {
        $row = $this->row($service);

        return $row->meter_billed_bytes + $row->meter_unbilled_bytes - (int) UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('subscription_id', $service->id)->sum('pool_bytes');
    }

    private function balance(): string
    {
        return CurrentBot::run($this->bot, fn(): string => User::query()->findOrFail($this->ali->id)->balance());
    }

    private function onPanel(Subscription $service): bool
    {
        return isset(FakeProvider::$clients[$service->server_id][$service->remote_name]);
    }

    private function on(Subscription $service): bool
    {
        return FakeProvider::$clients[$service->server_id][$service->remote_name]->enabled;
    }
}

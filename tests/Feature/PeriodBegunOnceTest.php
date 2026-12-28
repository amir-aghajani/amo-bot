<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\KeptGifts;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Tasks\NextPeriodTask;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * A queued period begins with two writes, its counters emptied and then its terms: wherever a try stops between them, the
 * counters are emptied once, and what the customer uses until the terms land is the new period's
 * (ProvisioningService::startNextPeriod(), KeptGifts::keepPeriod()). What the count of a period begun in two tries adds up
 * to is PanelWritesOnceTest's.
 */
final class PeriodBegunOnceTest extends DatabaseTestCase
{
    private const GB = Traffic::GIGABYTE;

    private Server $server;
    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->server = $this->sellingServer();
        // 60 GB, 20 of them used in the period that has just ended; the next one brings 30.
        $this->service = $this->mirrored($this->subscription($this->customer(['username' => 'ali']), $this->plan(['traffic_gb' => 30], $this->server), $this->server, 'ali_1', [
            'traffic_limit_bytes' => 60 * self::GB, 'download_bytes' => 20 * self::GB, 'expires_at' => now()->addDays(30), 'period_ends_at' => now()->subMinute(), 'next_period_bytes' => 30 * self::GB,
        ]));
    }

    public function testAPanelThatTakesTheResetAndRefusesTheTermsIsEmptiedOnceHoweverOftenItIsTried(): void
    {
        FakeProvider::$refusing = [$this->server->id => ['updateClient']];
        foreach ([5, 10, 15] as $usedSince) {
            $this->service(NextPeriodTask::class)->run();
            self::assertSame(['ali_1'], FakeProvider::$trafficReset);
            $this->uses(5);
            self::assertSame($usedSince * self::GB, $this->client()->usedBytes(), 'counted on');
            Carbon::setTestNow(now()->addMinutes(10));
        }
        self::assertNotNull($this->service->refresh()->period_ends_at);

        FakeProvider::$refusing = [];
        $this->service(NextPeriodTask::class)->run();

        self::assertSame(['ali_1'], FakeProvider::$trafficReset);
        $this->assertBegun(usedGb: 15);
    }

    /** @return iterable<string, array{\Closure(int): void, bool}> How the panel fails the reset or its shop dies on it, and whether the counters were emptied */
    public static function moments(): iterable
    {
        yield 'the process dead before the reset is sent' => [static function (): void {
            FakeProvider::$onCall = static fn(int $server, string $call) => $call === 'resetClientTraffic' ? throw new \RuntimeException('the process died') : null;
        }, false];
        yield 'the process dead as the reset was made' => [static function (int $server): void {
            FakeProvider::$unanswered = [$server => ['resetClientTraffic']];
            FakeProvider::$silence = new \RuntimeException('the process died');
        }, true];
        yield 'no answer to the reset made, nor to the look for it' => [static function (int $server): void {
            FakeProvider::$unanswered = [$server => ['resetClientTraffic']];
            FakeProvider::$silence = new ConnectionException(ConnectionFailure::Timeout, 'timed out');
            FakeProvider::$onCall = static fn(int $server, string $call) => $call === 'resetClientTraffic' ? FakeProvider::$failing = [$server => ['findClient' => ConnectionFailure::Timeout]] : null;
        }, true];
        yield 'no answer to a reset that never arrived, nor to the look for it' => [static function (int $server): void {
            FakeProvider::$failing = [$server => ['resetClientTraffic' => ConnectionFailure::Timeout, 'findClient' => ConnectionFailure::Timeout]];
            FakeProvider::$onCall = static function (int $server, string $call): void {
                // The read before it is answered.
                if ($call === 'findClient' && !isset(FakeProvider::$credentials[$server]['read'])) {
                    FakeProvider::$credentials[$server]['read'] = [];
                    unset(FakeProvider::$failing[$server]['findClient']);
                } else {
                    FakeProvider::$failing[$server]['findClient'] = ConnectionFailure::Timeout;
                }
            };
        }, false];
        yield 'the reset refused' => [static function (int $server): void {
            FakeProvider::$refusing = [$server => ['resetClientTraffic']];
        }, false];
    }

    /** @param \Closure(int): void $breaks */
    #[DataProvider('moments')]
    public function testWhereverATryStopsTheNextEmptiesTheCountersOnlyIfTheyWereNot(\Closure $breaks, bool $emptied): void
    {
        $breaks($this->server->id);
        $this->fails();
        [FakeProvider::$onCall, FakeProvider::$failing, FakeProvider::$refusing, FakeProvider::$unanswered, FakeProvider::$silence] = [null, [], [], [], null];
        self::assertSame($emptied ? ['ali_1'] : [], FakeProvider::$trafficReset);
        $this->uses(5);

        $this->provisioning()->startNextPeriod($this->freed());

        self::assertSame(['ali_1'], FakeProvider::$trafficReset, 'once');
        $this->assertBegun(usedGb: $emptied ? 5 : 0);
    }

    public function testTwoRunsAtOnceEmptyThemOnce(): void
    {
        $other = null;
        FakeProvider::$onCall = function (int $server, string $call) use (&$other): void {
            if ($call === 'updateClient' && $other === null) {
                $other = 'busy';
                try {
                    $this->provisioning()->startNextPeriod($this->service->fresh() ?? self::fail('gone'));
                    $other = 'went on';
                } catch (ServiceBusyException) {
                }
            }
        };

        $this->provisioning()->startNextPeriod($this->service);

        self::assertSame(['busy', ['ali_1']], [$other, FakeProvider::$trafficReset]);
        $this->assertBegun(usedGb: 0);
    }

    /** What is kept of a period goes with it, however it goes, and the next one queued is emptied for itself. */
    public function testWhatIsKeptGoesOnceAnotherChangeBeganThePeriodAndTheNextOneIsBegunForItself(): void
    {
        $this->stopsAfterTheReset();

        $this->provisioning()->grant($this->service->refresh(), 1, 0);

        self::assertSame([null, 0], [$this->service->refresh()->period_ends_at, $this->kept()]);
        $this->service->forceFill(['period_ends_at' => now()->subMinute(), 'next_period_bytes' => 10 * self::GB])->save();
        $this->uses(5);
        $this->provisioning()->startNextPeriod($this->service);
        self::assertSame([['ali_1', 'ali_1'], 10 * self::GB, 0], [FakeProvider::$trafficReset, $this->client()->totalBytes, $this->client()->usedBytes()]);
    }

    public function testWhatIsKeptGoesWithTheServiceDeletedOrGoneFromItsPanel(): void
    {
        $this->stopsAfterTheReset();
        $client = $this->client();
        FakeProvider::$clients[$this->server->id] = [];
        $this->provisioning()->startNextPeriod($this->service->refresh());
        self::assertSame(0, $this->kept(), 'gone from its panel');

        FakeProvider::put($this->server, $client);
        $this->service->refresh()->forceFill(['status' => 'active', 'ended_at' => null, 'period_ends_at' => now()->subMinute(), 'next_period_bytes' => 30 * self::GB])->save();
        $this->stopsAfterTheReset();
        self::assertTrue($this->provisioning()->delete($this->service->refresh()));
        self::assertSame(0, $this->kept(), 'deleted');
    }

    /** Moved meanwhile, its new client has counted from nothing since: no reset there either. */
    public function testAServiceMovedMeanwhileBeginsItsPeriodThereWithNoOtherReset(): void
    {
        $this->stopsAfterTheReset();
        $target = $this->sellingServer('هلند');
        $this->provisioning()->move($this->service->refresh(), $target, leavePrevious: false);
        $this->server = $target;
        $this->uses(5);

        $this->provisioning()->startNextPeriod($this->service->refresh());

        self::assertSame(['ali_1'], FakeProvider::$trafficReset);
        self::assertSame([30 * self::GB, 5 * self::GB, null, 0], [$this->client()->totalBytes, $this->client()->usedBytes(), $this->service->refresh()->period_ends_at, $this->kept()]);
    }

    /** No gift: whoever settles gifts, or changes the service, passes it by. */
    public function testWhatIsKeptIsNoGift(): void
    {
        $this->stopsAfterTheReset();
        Carbon::setTestNow(now()->addDays(3));

        self::assertSame([], $this->service(KeptGifts::class)->due(['spin', 'winner', 'grant', KeptGifts::TEST]));
        self::assertTrue($this->provisioning()->setEnabled($this->service->refresh(), false));
        self::assertSame(1, $this->kept());
    }

    private function stopsAfterTheReset(): void
    {
        FakeProvider::$refusing = [$this->server->id => ['updateClient']];
        $this->fails();
        FakeProvider::$refusing = [];
        self::assertSame(1, $this->kept());
    }

    private function fails(): void
    {
        try {
            $this->provisioning()->startNextPeriod($this->service);
        } catch (ProviderException|\RuntimeException) {
            return;
        }
        self::fail('Begun.');
    }

    /** The service as the next process finds it. */
    private function freed(): Subscription
    {
        Carbon::setTestNow(now()->addMinutes(10));

        return $this->service->refresh();
    }

    private function uses(int $gb): void
    {
        FakeProvider::put($this->server, new ClientInfo(...['downloadBytes' => $this->client()->downloadBytes + $gb * self::GB] + get_object_vars($this->client())));
    }

    private function client(): ClientInfo
    {
        return FakeProvider::$clients[$this->server->id][$this->service->remote_name];
    }

    private function kept(): int
    {
        return $this->db()->table('kept_gifts')->where('kind', KeptGifts::PERIOD)->count();
    }

    private function provisioning(): ProvisioningService
    {
        return $this->service(ProvisioningService::class);
    }

    /** The period runs with its 30 GB, `$usedGb` of them used, on the panel and in the shop, and nothing of it is kept. */
    private function assertBegun(int $usedGb): void
    {
        self::assertSame([30 * self::GB, $usedGb * self::GB], [$this->client()->totalBytes, $this->client()->usedBytes()]);
        $row = $this->service->refresh();
        self::assertSame([null, null, 30 * self::GB, $usedGb * self::GB], [$row->period_ends_at, $row->next_period_bytes, $row->traffic_limit_bytes, $row->usedBytes()]);
        self::assertSame(30 * self::GB, $row->prior_used_bytes, 'the 20 used before, and the 10 the period leaves out');
        self::assertSame(0, $this->kept());
    }
}

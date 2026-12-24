<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\Lease;
use App\Core\Scheduling\Budget;
use App\Modules\Auth\Actor;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Subscriptions\Enums\GrantStatus;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\GrantPart;
use App\Modules\Subscriptions\Models\GrantShare;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\Grants;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Tasks\GrantsTask;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * Days and traffic given to many services while some of them move between servers — a server in trouble is emptied and
 * its customers given days for it at once: each service gets them once, on whatever server it is when its turn comes, and
 * is counted once, in the part of the server it was on when the grant was issued. A panel out of reach holds up its own
 * services alone.
 */
final class GrantsWhileMovingTest extends HttpTestCase
{
    private User $ali;
    private Server $germany;
    private Server $holland;
    private Plan $plan;
    private Subscription $alis;
    private Subscription $saras;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-20 12:00:00');
        Budget::setTestNow(microtime(true));
        $this->fakePanel();
        $this->telegram();
        $this->loginAsAdmin();
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $sara = $this->customer(['telegram_id' => 1003, 'username' => 'sara']);
        $this->germany = $this->fakeServer('آلمان');
        $this->inbound($this->germany, '1');
        $this->holland = $this->fakeServer('هلند');
        $this->inbound($this->holland, '7');
        $this->plan = $this->plan();
        $this->alis = $this->running($this->ali, $this->germany, 'ali_1');
        $this->saras = $this->running($sara, $this->holland, 'sara_1');
    }

    public function testAServiceMovedFromAPartThatGaveItToOneStillToRunGetsItOnce(): void
    {
        [$germanys, $hollands] = $this->toAll();

        $this->process($germanys);
        $this->move($this->alis, $this->holland);
        $this->process($hollands);

        self::assertSame([5, 5], [$this->daysMore($this->alis), $this->daysMore($this->saras)], 'five days each, once');
        self::assertSame([[1, 1, 0, 0, 0], [1, 1, 0, 0, 0]], [$this->tallies($germanys), $this->tallies($hollands)]);
    }

    public function testAServiceMovedOntoAServerWhosePartIsOverStillGetsIt(): void
    {
        [$germanys, $hollands] = $this->toAll();

        $this->process($germanys);
        $this->move($this->saras, $this->germany);
        $this->process($hollands);

        self::assertSame(5, $this->daysMore($this->saras));
        self::assertSame([[1, 1, 0, 0, 0], [1, 1, 0, 0, 1]], [$this->tallies($germanys), $this->tallies($hollands)], "counted in Holland's part, as one that had moved");
        self::assertSame([GrantStatus::Done, GrantStatus::Done], [$germanys->refresh()->status, $hollands->refresh()->status]);
    }

    public function testAServiceMovedOffTheOneServerAGrantIsForGetsItOnItsNewServer(): void
    {
        $part = $this->toGermany();
        $this->move($this->alis, $this->holland);

        $this->process($part);

        self::assertSame([5, 0], [$this->daysMore($this->alis), $this->daysMore($this->saras)], "Holland's own services are no part of it");
        self::assertSame([1, 1, 0, 0, 1], $this->tallies($part));
        $row = $this->decode($this->get('/api/admin/mass-grants'))['grants'][0];
        self::assertSame([1, 1], [$row['moved'], $row['parts'][0]['moved']], 'and both screens are told');
        self::assertSame(1, $this->decode($this->get("/api/admin/servers/{$this->germany->id}/grants"))['grants'][0]['moved']);
    }

    /** The server a gift began on looks empty once its services moved away: deleted, it would take their days with it. */
    public function testAServerWhoseGiftIsNotThroughIsNotDeletedThoughItsServicesLeftIt(): void
    {
        $part = $this->toGermany();
        $this->move($this->alis, $this->holland);

        $refused = $this->deleteJson("/api/admin/servers/{$this->germany->id}");
        self::assertSame([409, sprintf(ServerService::GIFT_HERE, '۱')], [$refused->getStatusCode(), $this->decode($refused)['message']]);

        $this->process($part);
        self::assertSame(5, $this->daysMore($this->alis));
        self::assertSame(204, $this->deleteJson("/api/admin/servers/{$this->germany->id}")->getStatusCode(), 'given, it can go');
    }

    public function testAServerWhoseGiftWasStoppedIsDeleted(): void
    {
        $part = $this->toGermany();
        $this->move($this->alis, $this->holland);
        $this->service(Grants::class)->cancelPart($part);

        self::assertSame(204, $this->deleteJson("/api/admin/servers/{$this->germany->id}")->getStatusCode());
    }

    public function testTheServicesMovedOffAServerOutOfReachGetTheirsAndTheRestWait(): void
    {
        $left = $this->running($this->ali, $this->germany, 'ali_2');
        $this->provisioning()->move($left, $this->holland, leavePrevious: true);
        FakeProvider::$down = [$this->germany->id];
        $last = $this->running($this->ali, $this->germany, 'ali_3');
        $part = $this->toGermany(before: fn() => $this->provisioning()->move($last, $this->holland, leavePrevious: true));

        $this->process($part);

        self::assertSame([0, 5], [$this->daysMore($this->alis), $this->daysMore($last)], 'Germany is asked first and does not answer; the one that left it is given');
        self::assertSame([GrantStatus::Running, [2, 1, 0, 0, 1]], [$part->refresh()->status, $this->tallies($part)]);
        self::assertNotNull($part->waiting_reason);
        self::assertSame(0, $this->daysMore($left), 'on another server when it was issued');

        FakeProvider::$down = [];
        Carbon::setTestNow(now()->addMinutes(Server::BACKOFF_MINUTES + 1));
        $this->process($part);
        self::assertSame([5, 5], [$this->daysMore($this->alis), $this->daysMore($last)]);
        self::assertSame([GrantStatus::Done, null, [2, 2, 0, 0, 1]], [$part->refresh()->status, $part->waiting_reason, $this->tallies($part)]);
    }

    public function testAServerAServiceMovedToThatIsOutOfReachIsNamedAndHoldsUpNoOther(): void
    {
        $other = $this->running($this->ali, $this->germany, 'ali_2');
        $part = $this->toGermany();
        $this->move($this->alis, $this->holland);
        FakeProvider::$down = [$this->holland->id];

        $this->process($part);

        self::assertSame([0, 5], [$this->daysMore($this->alis), $this->daysMore($other)]);
        self::assertStringStartsWith('سرور «هلند»: ', (string) $part->refresh()->waiting_reason);
    }

    public function testAServiceBeingMovedAsItsTurnComesIsComeBackTo(): void
    {
        $part = $this->toGermany();
        // Another process is moving it: its old client gone, the new one not recorded.
        unset(FakeProvider::$clients[$this->germany->id]['ali_1']);
        $this->holdAs('alive', now()->addMinutes(3));

        $this->process($part);
        self::assertSame([GrantStatus::Running, [1, 0, 0, 0, 0]], [$part->refresh()->status, $this->tallies($part)], 'neither passed by nor given');

        // The move is recorded.
        FakeProvider::put($this->holland, new ClientInfo(name: 'ali_1', enabled: true, totalBytes: 30 * Traffic::GIGABYTE, expiry: Expiry::at(now()->addDays(20)->toDateTimeImmutable())));
        Subscription::query()->whereKey($this->alis->id)->toBase()->update(['server_id' => $this->holland->id] + Lease::FREE);
        $this->process($part);

        self::assertSame([5, [1, 1, 0, 0, 1]], [$this->daysMore($this->alis), $this->tallies($part)]);
    }

    public function testACutMovesDeadTargetHoldsUpThatServiceAlone(): void
    {
        $other = $this->running($this->ali, $this->germany, 'ali_2');
        $part = $this->toGermany();
        $this->cutShort($this->alis, $this->holland);
        FakeProvider::$down = [$this->holland->id];

        for ($turn = 0; $turn < 3; $turn++) {
            $this->process($part);
        }

        self::assertSame(['ali_2'], FakeProvider::updatedNames());
        self::assertSame([GrantStatus::Running, [2, 1, 0, 0, 0]], [$part->refresh()->status, $this->tallies($part)]);
        self::assertStringStartsWith('انتقال سرویس ali_1 به سرور «هلند» نیمه‌کاره مانده', (string) $part->waiting_reason);
        self::assertSame(5, $this->daysMore($other));

        // The target answers: the move is finished, and the days are given there.
        FakeProvider::$down = [];
        Carbon::setTestNow(now()->addMinutes(Server::BACKOFF_MINUTES + 1));
        $this->process($part);
        self::assertSame([$this->holland->id, 5], [$this->alis->refresh()->server_id, $this->daysMore($this->alis)]);
        self::assertSame([GrantStatus::Done, [2, 2, 0, 0, 1]], [$part->refresh()->status, $this->tallies($part)]);
    }

    /** @return iterable<string, array{bool, int, int, int}> Whether the panel took it, then the days more, given, failed */
    public static function deaths(): iterable
    {
        yield 'after the panel took it' => [true, 5, 1, 0];
        yield 'before the panel got it' => [false, 0, 0, 1];
    }

    #[DataProvider('deaths')]
    public function testAProcessThatDiedWithAMovedServiceClaimedLeavesItCountedOnceAndNeverGivenAgain(bool $took, int $days, int $given, int $failed): void
    {
        [$germanys, $hollands] = $this->toAll();
        $this->move($this->alis, $this->holland);
        /** @var \ArrayObject<string, bool> $process */
        $process = new \ArrayObject(['dead' => false]);
        $this->db()->beforeExecuting(static function () use ($process): void {
            if ($process['dead']) {
                throw new \RuntimeException('the process died');
            }
        });
        FakeProvider::$onCall = static function (int $server, string $call) use ($process, $took): void {
            if ($call === 'updateClient') {
                $process['dead'] = true;
                if (!$took) {
                    throw new \RuntimeException('the process died');
                }
            }
        };
        try {
            $this->process($germanys);
            self::fail('Nothing was cut short.');
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        } finally {
            $process['dead'] = false;
            FakeProvider::$onCall = null;
        }

        $this->process($hollands);
        Carbon::setTestNow(now()->addSeconds(ProvisioningService::LONGEST_SILENCE));
        $this->service(GrantsTask::class)->run();
        $this->service(GrantsTask::class)->run();

        self::assertSame([$days, 5], [$this->daysMore($this->alis), $this->daysMore($this->saras)]);
        self::assertSame([[1, $given, 0, $failed, 1], [1, 1, 0, 0, 0]], [$this->tallies($germanys), $this->tallies($hollands)]);
        self::assertSame([GrantStatus::Done, GrantStatus::Done], [$germanys->refresh()->status, $hollands->refresh()->status]);
        self::assertSame($failed === 1, str_contains((string) $germanys->last_failure, 'سرویس ali_1 روی سرور «هلند»: '), 'named with the server it is on');
    }

    public function testEveryServiceOfAGrantIsCountedThoughItEndedOrWentBeforeItsTurn(): void
    {
        $ended = $this->running($this->ali, $this->germany, 'ali_2');
        $deleted = $this->running($this->ali, $this->germany, 'ali_3');
        $part = $this->toGermany();
        $ended->forceFill(['status' => SubscriptionStatus::Expired])->save();
        $deleted->delete();

        $this->process($part);

        self::assertSame([GrantStatus::Done, [3, 1, 2, 0, 0]], [$part->refresh()->status, $this->tallies($part)]);
        self::assertSame(3, GrantShare::query()->where('grant_id', $part->grant_id)->whereNotNull('reached_at')->count(), 'each named once');
    }

    public function testAServiceThatCameIntoTheAudienceMeanwhileIsReachedAndCountedOnceWhereverItMoves(): void
    {
        $mina = $this->customer(['telegram_id' => 1004, 'username' => 'mina']);
        $hers = $this->running($mina, $this->germany, 'mina_1');
        $group = $this->customerGroup('VIP', [$this->ali, $this->saras->user]);
        $this->service(Grants::class)->start(['days' => 5, 'audience' => 'group', 'group_id' => $group->id, 'notify' => false], Actor::system());
        [$germanys, $hollands] = $this->parts();
        $group->users()->attach($mina->id);
        $later = $this->running($mina, $this->germany, 'mina_2');

        $this->process($germanys);
        $this->move($hers, $this->holland);
        $this->process($hollands);

        self::assertSame([5, 5, 5, 0], [$this->daysMore($this->alis), $this->daysMore($this->saras), $this->daysMore($hers), $this->daysMore($later)], 'one made after it was issued is no part of it');
        self::assertSame([[2, 2, 0, 0, 0], [1, 1, 0, 0, 0]], [$this->tallies($germanys), $this->tallies($hollands)]);
    }

    /** A worker that lost the part comes back to a service nothing was sent for, once another saw the part through. */
    public function testAServiceComeBackToAfterItsPartWasDoneIsCountedFailedAndNamed(): void
    {
        $part = $this->toGermany();
        $taken = false;
        FakeProvider::$onCall = function (int $server, string $call) use (&$taken, $part): void {
            if ($call === 'updateClient' && !$taken) {
                $taken = true;
                Carbon::setTestNow(now()->addSeconds(ProvisioningService::holdSeconds($this->germany) + 1));
                $this->process(GrantPart::query()->findOrFail($part->id));
                FakeProvider::$failing[$server]['updateClient'] = ConnectionFailure::Refused;
            }
        };

        $this->process($part);

        self::assertTrue($taken);
        self::assertSame([GrantStatus::Done, [1, 0, 0, 1, 0]], [$part->refresh()->status, $this->tallies($part)]);
        self::assertStringStartsWith('سرویس ali_1: ', (string) $part->last_failure);
    }

    public function testAServerWhoseConnectorIsNotInstalledWaitsIsToldOfOnceAndHoldsUpNoOther(): void
    {
        $this->reportGroup();
        $this->toAll();
        $this->germany->forceFill(['driver' => 'no-such-connector', 'last_checked_at' => now()->subHour()])->save();

        for ($run = 0; $run < 3; $run++) {
            $this->service(GrantsTask::class)->run();
            Carbon::setTestNow(now()->addMinutes(Server::BACKOFF_MINUTES + 1));
        }

        [$germanys, $hollands] = $this->parts();
        self::assertSame([GrantStatus::Running, ServerReadiness::NO_CONNECTOR], [$germanys->status, $germanys->waiting_reason]);
        self::assertSame([GrantStatus::Done, 5], [$hollands->status, $this->daysMore($this->saras)]);
        self::assertSame(1, ReportMessage::query()->where('text', 'like', '%' . ServerReadiness::NO_CONNECTOR . '%')->count());
    }

    public function testAFailureOfTheShopItselfAboutOneServiceIsNamedAndTheOthersGoOn(): void
    {
        $other = $this->running($this->ali, $this->germany, 'ali_2');
        $part = $this->toGermany();
        FakeProvider::$onCall = static function (int $server, string $call, ?string $client = null): void {
            if ($call === 'findClient' && $client === 'ali_1') {
                throw new \LogicException('a bug of the shop');
            }
        };

        $this->process($part);

        self::assertSame([GrantStatus::Done, [2, 1, 0, 1, 0], 5], [$part->refresh()->status, $this->tallies($part), $this->daysMore($other)]);
        self::assertStringStartsWith('سرویس ali_1: ', (string) $part->last_failure);
    }

    private function running(User $of, Server $on, string $name): Subscription
    {
        return $this->mirrored($this->subscription($of, $this->plan, $on, $name, ['expires_at' => now()->addDays(20)]));
    }

    /** @return array{GrantPart, GrantPart} Five days for everyone: Germany's part and Holland's */
    private function toAll(): array
    {
        $this->service(Grants::class)->start(['days' => 5, 'audience' => 'all', 'notify' => false], Actor::system());

        return $this->parts();
    }

    /** @return array{GrantPart, GrantPart} */
    private function parts(): array
    {
        [$germanys, $hollands] = GrantPart::query()->with(['server', 'grant'])->orderBy('server_id')->get()->all();

        return [$germanys, $hollands];
    }

    /**
     * Five days for Germany's services; `$before` happens right after it is issued.
     *
     * @param (\Closure(): mixed)|null $before
     */
    private function toGermany(?\Closure $before = null): GrantPart
    {
        $part = $this->service(Grants::class)->startOn($this->germany, ['days' => 5, 'notify' => false], Actor::system());
        if ($before !== null) {
            $before();
        }

        return $part;
    }

    private function process(GrantPart $part): void
    {
        $this->service(Grants::class)->process($part->refresh(), microtime(true) + 60);
    }

    private function move(Subscription $service, Server $to): void
    {
        $this->provisioning()->move($service->refresh(), $to, false);
        FakeProvider::$updated = [];
    }

    /** The service's move dies once its old client is gone, and its hold runs out. */
    private function cutShort(Subscription $service, Server $to): void
    {
        $died = false;
        $this->db()->beforeExecuting(static function () use (&$died): void {
            if (!$died && FakeProvider::$deleted !== []) {
                $died = true;
                throw new \RuntimeException('the process died');
            }
        });
        try {
            $this->provisioning()->move($service, $to, false);
            self::fail('Nothing was cut short.');
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        }
        $this->holdAs('killed', now()->subSecond());
        self::assertNotNull($service->refresh()->moving);
    }

    private function holdAs(string $token, Carbon $until): void
    {
        Subscription::query()->whereKey($this->alis->id)->toBase()->update([Lease::TOKEN => $token, Lease::UNTIL => $until]);
    }

    /** How many whole days later than at first the service ends. */
    private function daysMore(Subscription $service): int
    {
        return (int) round(Carbon::parse('2026-10-10 12:00:00')->diffInDays($service->refresh()->expires_at));
    }

    /** @return list<int> total, granted, skipped, failed, moved */
    private function tallies(GrantPart $part): array
    {
        $part->refresh();

        return [$part->total, $part->granted, $part->skipped, $part->failed, $part->moved];
    }

    private function provisioning(): ProvisioningService
    {
        return $this->service(ProvisioningService::class);
    }
}

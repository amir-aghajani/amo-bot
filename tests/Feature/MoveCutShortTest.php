<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\Lease;
use App\Core\Scheduling\Budget;
use App\Modules\Auth\Actor;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ServerInUseException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Subscriptions\DTO\KeptMove;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\MoveException;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Exceptions\ServiceNotReadException;
use App\Modules\Subscriptions\Models\MigrationFailure;
use App\Modules\Subscriptions\Models\MigrationLeftover;
use App\Modules\Subscriptions\Models\ServerMigration;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServerMigrations;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Subscriptions\Tasks\MigrationsTask;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;
use Tests\Support\Asleep;

/**
 * A move to another server whose process dies, or whose record the database refuses, once the move is past undoing
 * (KeptMove, ProvisioningService::settleMove()): whatever comes to the service next — the minute's clean-up of what moves
 * leave behind, any change of it, its server's sync, its own screen, the bulk move it was part of — finishes the move. One
 * service, on one server, known to the shop; nothing left on either panel that the shop does not name; the customer sent
 * the new link once.
 */
final class MoveCutShortTest extends HttpTestCase
{
    use Asleep;

    private User $ali;
    private Server $source;
    private Server $target;
    private Plan $plan;
    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-20 12:00:00');
        Budget::setTestNow(microtime(true));
        $this->fakePanel();
        $this->telegram();
        $this->loginAsAdmin();
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $this->source = $this->fakeServer('آلمان');
        $this->inbound($this->source, '1');
        $this->target = $this->fakeServer('هلند');
        $this->inbound($this->target, '7');
        $this->plan = $this->plan();
        $this->service = $this->mirrored($this->subscription($this->ali, $this->plan, $this->source, 'ali_1', ['download_bytes' => Traffic::bytesOfGb(10)]));
    }

    /**
     * Where the process dies once the move is written down — before the old panel is asked to delete its client, or once
     * that client is gone —, and each way the service is next come to.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function next(): iterable
    {
        foreach (['before', 'after'] as $death) {
            foreach (['the clean-up', 'a change', 'the sync', 'its screen'] as $next) {
                yield "{$death}: {$next}" => [$death, $next];
            }
        }
    }

    #[DataProvider('next')]
    public function testWhateverComesNextFinishesTheMove(string $death, string $next): void
    {
        $this->cutShort($death);
        self::assertSame([$this->source->id, 'ali_1', SubscriptionStatus::Active], [$this->service->refresh()->server_id, $this->service->remote_name, $this->service->status]);

        match ($next) {
            'the clean-up' => $this->service(MigrationsTask::class)->run(),
            'a change' => $this->provisioning()->grant($this->service, 3, 0),
            'the sync' => $this->provisioning()->syncServer($this->source),
            'its screen' => $this->provisioning()->look($this->service),
            default => self::fail($next),
        };

        $this->assertMovedOnce();
        self::assertSame(Traffic::bytesOfGb(10), $this->service->prior_used_bytes, 'what the old client used is kept');
        self::assertSame(1, $this->told(), 'the customer has the new link, once');
        if ($next === 'a change') {
            self::assertCount(1, FakeProvider::$updated, 'and the change went to the new client');
        }

        // What the move left on the old panel, if anything, goes with the next round: nothing is there unnamed.
        $this->service(MigrationsTask::class)->run();
        self::assertSame([], FakeProvider::$clients[$this->source->id]);
        self::assertSame(['ali_1'], array_keys(FakeProvider::$clients[$this->target->id]));
        self::assertSame(0, MigrationLeftover::pending()->count());
        self::assertSame(1, $this->told());
    }

    /** The database refused the record, and this process lived on: the same. */
    public function testAMoveTheDatabaseRefusedToRecordIsFinishedLater(): void
    {
        $refused = false;
        $this->db()->beforeExecuting(static function (string $query) use (&$refused): void {
            if (!$refused && FakeProvider::$deleted !== [] && str_starts_with($query, 'update ' . self::sqlTable('subscriptions')) && str_contains($query, '"server_id" = ')) {
                $refused = true;
                throw new \RuntimeException('the database is gone');
            }
        });
        try {
            $this->provisioning()->move($this->service, $this->target, false);
            self::fail('Nothing was refused.');
        } catch (\RuntimeException $e) {
            self::assertSame('the database is gone', $e->getMessage());
        }
        self::assertSame([], FakeProvider::$clients[$this->source->id], 'its old client is gone');
        self::assertSame($this->source->id, $this->service->refresh()->server_id);

        $this->service(MigrationsTask::class)->run();

        $this->assertMovedOnce();
        self::assertSame(1, $this->told());
    }

    /** After the record there is nothing to finish. */
    public function testAMoveRecordedLeavesNothingToFinish(): void
    {
        $this->provisioning()->move($this->service, $this->target, false);

        $this->assertMovedOnce();
        self::assertNull(Subscription::query()->toBase()->value('moving'));
        self::assertFalse($this->provisioning()->finishMove($this->service));
        self::assertSame(0, $this->told(), 'whoever moved it tells the customer');
    }

    /** What the row keeps of the move is no reading for whoever sees the database: the new link and password are in it. */
    public function testWhatIsKeptOfTheMoveIsEncrypted(): void
    {
        $this->cutShort('after');

        $kept = (string) Subscription::query()->toBase()->value('moving');
        self::assertNotSame('', $kept);
        self::assertStringNotContainsString('ali_1', $kept);
        self::assertStringNotContainsString('fake.test', $kept);
        self::assertArrayNotHasKey('moving', $this->service->refresh()->toArray());
    }

    /**
     * The target out of reach: the service may be on it alone, so no change of it goes on — nor is it taken for one its
     * old panel deleted —; it is finished once the target answers.
     */
    public function testATargetOutOfReachIsWaitedForAndTheServiceNeverTakenForGone(): void
    {
        $this->cutShort('after');
        FakeProvider::$down = [$this->target->id];

        $this->provisioning()->syncServer($this->source);
        $this->service(MigrationsTask::class)->run();
        try {
            $this->provisioning()->grant($this->service, 3, 0);
            self::fail('Days were added to a client nobody could find.');
        } catch (ProviderException) {
            self::assertSame([], FakeProvider::$updated);
        }
        self::assertSame([$this->source->id, SubscriptionStatus::Active], [$this->service->refresh()->server_id, $this->service->status]);
        self::assertSame(0, $this->told());

        FakeProvider::$down = [];
        $this->provisioning()->grant($this->service, 3, 0);

        $this->assertMovedOnce();
    }

    /**
     * A reader that took the row as the move had just read it, and asks the old panel after it: a service that is moving
     * is not gone.
     */
    public function testAReadBegunBeforeTheMoveDoesNotTakeTheServiceForGone(): void
    {
        // The move's own reading, at the same second, writes the same.
        $this->provisioning()->inspect($this->service);
        $asReadBefore = Subscription::query()->findOrFail($this->service->id);
        $this->cutShort('after');

        self::assertNull($this->provisioning()->inspect($asReadBefore), 'its old panel has it no more');

        self::assertSame(SubscriptionStatus::Active, $this->service->refresh()->status);
        $this->service(MigrationsTask::class)->run();
        $this->assertMovedOnce();
    }

    /** The new client deleted by hand meanwhile: nothing moved, and the old panel says what is left of the service. */
    public function testANewClientNoLongerThereLeavesTheServiceWhereItWas(): void
    {
        $this->cutShort('before');
        unset(FakeProvider::$clients[$this->target->id]['ali_1']);

        $this->service(MigrationsTask::class)->run();

        self::assertSame([$this->source->id, 'ali_1'], [$this->service->refresh()->server_id, $this->service->remote_name]);
        self::assertNull($this->service->moving);
        self::assertSame(0, MigrationLeftover::pending()->count());
        $this->provisioning()->syncServer($this->source);
        self::assertSame(SubscriptionStatus::Active, $this->service->refresh()->status, 'still running there');
        self::assertSame(0, $this->told());
    }

    /** Moved on by hand, the old server left out (its panel is dead): the cut move is finished first, then this one. */
    public function testARescueAfterACutMoveCarriesTheServiceFromWhereItTrulyIs(): void
    {
        $this->cutShort('after');
        $third = $this->fakeServer('فرانسه');
        $this->inbound($third, '9');
        FakeProvider::$down = [$this->source->id];

        $this->provisioning()->move($this->service, $third, leavePrevious: true);

        self::assertSame($third->id, $this->service->refresh()->server_id);
        self::assertSame(['ali_1'], array_keys(FakeProvider::$clients[$third->id]));
        self::assertEqualsCanonicalizing([$this->source->id, $this->target->id], MigrationLeftover::pending()->pluck('server_id')->all(), 'both clients before it named, to be removed');
    }

    /** The server the cut move was to is the one a failure names, not the old one. */
    public function testAMoveAskedForWhileTheTargetIsOutOfReachNamesTheServerThatFailed(): void
    {
        $this->cutShort('after');
        $third = $this->fakeServer('فرانسه');
        $this->inbound($third, '9');
        FakeProvider::$down = [$this->target->id];

        try {
            $this->provisioning()->move($this->service, $third, leavePrevious: false);
            self::fail('Moved from nowhere.');
        } catch (MoveException $e) {
            self::assertStringContainsString('هلند', $e->worded(static fn(): string => 'x')->getMessage());
        }
        self::assertSame([], FakeProvider::$clients[$third->id] ?? []);
    }

    /**
     * The server a cut move was to is gone for good — silent, or its connector no longer installed —: a rescue to a third
     * goes on without it, from what the shop last knew. Should that panel come back, the client on it is removed.
     *
     * @param array<string, string> $gone
     */
    #[DataProvider('gone')]
    public function testARescueIsTheWayOutOfATargetGoneForGood(string $death, array $gone): void
    {
        $this->cutShort($death);
        $third = $this->fakeServer('فرانسه');
        $this->inbound($third, '9');
        $driver = $this->target->driver;
        $this->target->forceFill($gone)->save();
        FakeProvider::$down = $gone === [] ? [$this->target->id] : [];

        $this->provisioning()->move($this->service->refresh(), $third, leavePrevious: true);

        self::assertSame([$third->id, null, SubscriptionStatus::Active], [$this->service->refresh()->server_id, $this->service->getRawOriginal('moving'), $this->service->status]);
        self::assertSame(Traffic::bytesOfGb(20), $this->service->traffic_limit_bytes, 'the 20 GB that were left');
        self::assertEqualsCanonicalizing([[$this->source->id, 'ali_1'], [$this->target->id, 'ali_1']], $this->left());

        FakeProvider::$down = [];
        $this->target->forceFill(['driver' => $driver, 'last_error' => null])->save();
        $this->service(MigrationsTask::class)->run();
        self::assertSame([[], [], ['ali_1']], array_map(static fn(Server $server): array => array_keys(FakeProvider::$clients[$server->id]), [$this->source, $this->target, $third]), 'one client, wherever it was cut short');
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function gone(): iterable
    {
        yield 'silent, cut before the delete' => ['before', []];
        yield 'silent, cut after it' => ['after', []];
        yield 'its connector gone' => ['after', ['driver' => 'no-such-connector']];
    }

    /**
     * A shop with two servers alone, the cut move's target silent: the service is made anew on the server it is on, under
     * another name. Once the silent panel answers, one client is left, wherever the move was cut.
     */
    #[DataProvider('unreadable')]
    public function testARescueMayBeToTheServicesOwnServerWhileAMoveOfItIsCutShort(string $death): void
    {
        $this->cutShort($death);
        FakeProvider::$down = [$this->target->id];
        self::assertTrue(ProvisioningService::isCutShort($this->service->refresh()));

        $this->provisioning()->move($this->service, $this->source, leavePrevious: true);

        $this->service->refresh();
        self::assertSame([$this->source->id, null, SubscriptionStatus::Active, Traffic::bytesOfGb(20)], [$this->service->server_id, $this->service->getRawOriginal('moving'), $this->service->status, $this->service->traffic_limit_bytes]);
        self::assertNotSame('ali_1', $this->service->remote_name);
        self::assertEqualsCanonicalizing([[$this->source->id, 'ali_1'], [$this->target->id, 'ali_1']], $this->left(), 'both before it are named');

        FakeProvider::$down = [];
        Carbon::setTestNow(now()->addMinutes(Server::BACKOFF_MINUTES + 1));
        $this->service(MigrationsTask::class)->run();
        self::assertSame([[$this->service->remote_name], []], [array_keys(FakeProvider::$clients[$this->source->id]), array_keys(FakeProvider::$clients[$this->target->id])]);
    }

    /** …never when nothing was cut: beside a client that works, another would be a second service. */
    public function testAServiceIsNotMadeAnewOnItsOwnServerBesideAClientThatWorks(): void
    {
        $refused = function (): void {
            try {
                $this->provisioning()->move($this->service, $this->service->server, leavePrevious: true);
                self::fail('Made beside its own.');
            } catch (MoveException $e) {
                self::assertSame('این سرویس از قبل روی همین سرور است.', $e->getMessage());
            }
        };
        $refused();

        // It landed a moment ago, its customer still to be told.
        $this->provisioning()->move($this->service, $this->target, false, tells: true);
        self::assertNotNull($this->service->refresh()->getRawOriginal('moving'));
        self::assertFalse(ProvisioningService::isCutShort($this->service));
        $refused();

        self::assertSame(['ali_1'], array_keys(FakeProvider::$clients[$this->target->id]));
    }

    /**
     * The client on neither server (the target's panel was rebuilt, the old client deleted): the owner is told once, the
     * service is not taken for one its panel deleted, and no change of it but a rescue goes on — to any server, the rebuilt
     * one and its own among them.
     */
    #[DataProvider('rescues')]
    public function testAServiceOnNeitherServerIsKeptForARescueAndTheOwnerToldOnce(string $to): void
    {
        $this->reportGroup();
        $this->cutShort('after');
        FakeProvider::$clients[$this->target->id] = [];

        $this->provisioning()->syncServer($this->source);
        $this->service(MigrationsTask::class)->run();
        $this->provisioning()->syncServer($this->source);
        try {
            $this->provisioning()->grant($this->service, 3, 0);
            self::fail('Given to nobody.');
        } catch (NotFoundException) {
            self::assertSame([], FakeProvider::$updated);
        }
        self::assertSame([$this->source->id, SubscriptionStatus::Active], [$this->service->refresh()->server_id, $this->service->status]);
        self::assertSame(1, ReportMessage::query()->where('text', 'like', '%پیدا نمی‌شود%')->count());

        $server = match ($to) {
            'third' => $this->fakeServer('فرانسه'),
            'target' => $this->target,
            default => $this->source,
        };
        if ($to === 'third') {
            $this->inbound($server, '9');
        }
        $this->provisioning()->move($this->service, $server, leavePrevious: true);

        self::assertSame([$server->id, null, Traffic::bytesOfGb(20)], [$this->service->refresh()->server_id, $this->service->getRawOriginal('moving'), $this->service->traffic_limit_bytes]);
        $this->service(MigrationsTask::class)->run();
        self::assertSame([$this->service->remote_name], array_keys(array_merge(...array_values(FakeProvider::$clients))), 'one client in all');
    }

    /** @return iterable<string, array{string}> */
    public static function rescues(): iterable
    {
        yield 'to a third server' => ['third'];
        yield 'to the rebuilt one' => ['target'];
        yield 'to its own' => ['own'];
    }

    /** …or deleted, a refund of its purchase among the deletes; and one that ended meanwhile is let go, for the timers. */
    public function testAServiceOnNeitherServerIsDeletedOrEndsAsAnyOther(): void
    {
        $this->cutShort('after');
        FakeProvider::$clients[$this->target->id] = [];
        $this->provisioning()->syncServer($this->source);
        $ends = Carbon::parse($this->service->refresh()->expires_at)->addMinute();

        Carbon::setTestNow($ends);
        $this->provisioning()->syncServer($this->source);
        $this->provisioning()->syncServer($this->source);
        self::assertSame([null, SubscriptionStatus::Deleted], [$this->service->refresh()->getRawOriginal('moving'), $this->service->status], 'nothing to rescue');

        $other = $this->mirrored($this->subscription($this->ali, $this->plan, $this->source, 'ali_2'));
        $move = new KeptMove($this->target->id, 'ali_2', 0, 0, null, null, null, 0, null, true);
        $other->forceFill(['moving' => $move->toArray()])->save();
        FakeProvider::$clients[$this->source->id] = [];
        self::assertTrue($this->provisioning()->delete($other));
        self::assertNull(Subscription::query()->find($other->id));
    }

    /** The target has no client, and the service's own panel cannot say: nobody knows yet, so it waits. */
    public function testATargetWithoutTheClientIsNotBelievedAloneWhileTheOldPanelIsSilent(): void
    {
        $this->reportGroup();
        $this->cutShort('after');
        FakeProvider::$clients[$this->target->id] = [];
        FakeProvider::$down = [$this->source->id];

        $this->service(MigrationsTask::class)->run();
        self::assertNotNull($this->service->refresh()->getRawOriginal('moving'));
        self::assertSame(0, ReportMessage::query()->where('text', 'like', '%پیدا نمی‌شود%')->count());

        // Yet a rescue goes on, to the very server that answered.
        $this->provisioning()->move($this->service, $this->target, leavePrevious: true);
        self::assertSame([$this->target->id, null], [$this->service->refresh()->server_id, $this->service->getRawOriginal('moving')]);
    }

    /** A second move that fails before the customer was told of the first: they are still told of that one. */
    public function testAMoveThatFailsLeavesTheOneBeforeItToBeToldOf(): void
    {
        $this->provisioning()->move($this->service, $this->target, false, tells: true);
        FakeProvider::$refusing = [$this->target->id => ['deleteClient']];
        try {
            $this->provisioning()->move($this->service->refresh(), $this->source, false, tells: true);
            self::fail('Moved.');
        } catch (MoveException) {
            self::assertSame([$this->target->id, []], [$this->service->refresh()->server_id, FakeProvider::$clients[$this->source->id]]);
        }
        FakeProvider::$refusing = [];

        Carbon::setTestNow(now()->addMinutes(15));
        $this->provisioning()->syncServer($this->target);

        self::assertSame([1, null], [$this->told(), $this->service->refresh()->getRawOriginal('moving')]);
    }

    /** …and so are they by a bulk move that tells nobody, or one cut short and let go. */
    #[DataProvider('owed')]
    public function testACustomerOwedALinkIsNotForgottenByTheNextMove(bool $lands): void
    {
        $this->provisioning()->move($this->service, $this->target, false, tells: true);
        $job = $this->service(ServerMigrations::class)->start($this->target, ['target_server_id' => $this->source->id, 'mode' => 'migrate', 'notify' => false], Actor::system());
        if ($lands) {
            $this->service(ServerMigrations::class)->process($job, microtime(true) + 60);
            self::assertSame($this->source->id, $this->service->refresh()->server_id);
        } else {
            $this->dying('before', fn() => $this->provisioning()->move($this->service->refresh(), $this->source, false, by: $job));
            Subscription::query()->whereKey($this->service->id)->toBase()->update([Lease::TOKEN => 'killed', Lease::UNTIL => now()->subSecond()]);
            FakeProvider::$clients[$this->source->id] = [];
            $this->service(ServerMigrations::class)->cancel($job->refresh());
        }
        self::assertSame(0, $this->told());

        Carbon::setTestNow(now()->addMinutes(15));
        // The one cut short is let go by the first to come, the customer told by the next.
        for ($run = 0; $run < 2; $run++) {
            $this->provisioning()->syncServer($this->service->refresh()->server);
        }

        self::assertSame([1, null], [$this->told(), $this->service->refresh()->getRawOriginal('moving')]);
    }

    /** @return iterable<string, array{bool}> */
    public static function owed(): iterable
    {
        yield 'it lands' => [true];
        yield 'it is let go' => [false];
    }

    /** The rescue fails too, or is to the very server that is silent: the service waits as it did, never taken for gone. */
    public function testARescueThatFailsLeavesTheCutMoveToBeFinished(): void
    {
        $this->cutShort('after');
        $third = $this->fakeServer('فرانسه');
        $this->inbound($third, '9');
        FakeProvider::$down = [$this->target->id, $third->id];

        foreach ([$third, $this->target] as $to) {
            try {
                $this->provisioning()->move($this->service, $to, leavePrevious: true);
                self::fail("Rescued to {$to->name}.");
            } catch (MoveException) {
                $this->provisioning()->syncServer($this->source);
                self::assertSame([$this->source->id, SubscriptionStatus::Active], [$this->service->refresh()->server_id, $this->service->status]);
            }
        }

        FakeProvider::$down = [];
        Carbon::setTestNow(now()->addMinutes(Server::BACKOFF_MINUTES + 1));
        $this->service(MigrationsTask::class)->run();
        $this->assertMovedOnce();
    }

    /** A rescue asleep past its hold: what another change gave the service meanwhile is not lost to it. */
    public function testARescueThatLostTheServiceTakesItsClientBack(): void
    {
        $was = $this->service->expires_at?->copy();
        FakeProvider::$onCall = function (int $server, string $call): void {
            if ($server === $this->target->id && $call === 'createClient') {
                FakeProvider::$onCall = null;
                Carbon::setTestNow(now()->addSeconds(ProvisioningService::holdSeconds($this->source, $this->target) + 1));
                $this->provisioning()->grant(Subscription::query()->findOrFail($this->service->id), 10, 0);
            }
        };

        try {
            $this->provisioning()->move($this->service, $this->target, leavePrevious: true);
            self::fail('Moved a service another change took.');
        } catch (ServiceBusyException) {
            self::assertSame([], FakeProvider::$clients[$this->target->id]);
        }
        self::assertSame($this->source->id, $this->service->refresh()->server_id);
        self::assertSame(10.0, $was?->diffInDays($this->service->expires_at), 'the ten days are the customer\'s');
        self::assertSame([], $this->left());
    }

    /** The target looks empty — the service is on neither list —, yet its client there may be all the customer has. */
    public function testAServerAServiceIsStillMovingToIsNotDeleted(): void
    {
        $servers = $this->service(ServerService::class);
        $this->cutShort('after');
        // One a rescue left there long ago holds up nothing.
        $other = $this->mirrored($this->subscription($this->ali, $this->plan, $this->source, 'ali_2'));
        MigrationLeftover::query()->create(['server_id' => $this->target->id, 'remote_name' => 'ali_2', 'subscription_id' => $other->id]);

        try {
            $servers->delete($this->target);
            self::fail('Deleted with the only client of a service.');
        } catch (ServerInUseException $e) {
            self::assertSame(sprintf(ServerService::MOVING_HERE, "\u{2068}ali_1\u{2069}"), $e->getMessage());
        }
        // Its link in the row can be read no more: known by the client it made.
        Subscription::query()->whereKey($this->service->id)->toBase()->update(['moving' => 'of-another-key']);
        self::assertSame($this->service->id, ProvisioningService::movingOnto($this->target)?->id);

        $third = $this->fakeServer('فرانسه');
        $this->inbound($third, '9');
        FakeProvider::$down = [$this->target->id, $this->source->id];
        $this->provisioning()->move($this->service->refresh(), $third, leavePrevious: true);
        $servers->delete($this->target);
        self::assertNull(Server::query()->find($this->target->id), 'rescued, nothing is on its way there');
    }

    /** A move at work, its client just asked for and nothing written on the service yet: the same. */
    public function testAServerAMoveIsAtWorkOnIsNotDeleted(): void
    {
        $refused = null;
        FakeProvider::$onCall = function (int $server, string $call) use (&$refused): void {
            if ($call === 'createClient') {
                FakeProvider::$onCall = null;
                try {
                    $this->service(ServerService::class)->delete($this->target);
                } catch (ServerInUseException $e) {
                    $refused = $e;
                }
            }
        };

        $this->provisioning()->move($this->service, $this->target, false);

        self::assertInstanceOf(ServerInUseException::class, $refused);
        $this->assertMovedOnce();
    }

    /**
     * A kept move no longer readable (another APP_KEY): the service's own client says whether anything of it is needed, and
     * the client it made is known from what moves may leave behind. Its readings never stop for it.
     */
    #[DataProvider('unreadable')]
    public function testAMoveKeptUnderAnotherKeyIsStillSettled(string $death): void
    {
        $this->cutShort($death);
        Subscription::query()->whereKey($this->service->id)->toBase()->update(['moving' => 'of-another-key']);

        $this->provisioning()->syncServer($this->source);

        if ($death === 'after') {
            $this->assertMovedOnce();
            self::assertSame(1, $this->told());

            return;
        }
        self::assertSame([$this->source->id, null], [$this->service->refresh()->server_id, $this->service->getRawOriginal('moving')], 'its old client works still: nothing moved');
        FakeProvider::put($this->source, new ClientInfo(name: 'ali_1', enabled: true, downloadBytes: Traffic::bytesOfGb(12), totalBytes: $this->service->traffic_limit_bytes));
        $this->provisioning()->syncServer($this->source);
        self::assertSame(Traffic::bytesOfGb(12), $this->service->refresh()->download_bytes, 'read again');
        $this->service(MigrationsTask::class)->run();
        self::assertSame([], FakeProvider::$clients[$this->target->id], 'the new client is removed');
    }

    /** @return iterable<string, array{string}> */
    public static function unreadable(): iterable
    {
        yield 'cut before the delete' => ['before'];
        yield 'cut after it' => ['after'];
    }

    /** With the target left alone a while (backoff), the customer's screen does not wait out its timeout. */
    public function testTheCustomersScreenDoesNotWaitForATargetKnownToBeDown(): void
    {
        $this->cutShort('after');
        $this->target->forceFill(['last_error' => 'down', 'last_checked_at' => now()])->save();
        FakeProvider::$onCall = static fn(int $server, string $call) => self::fail("Asked {$call}.");

        $this->expectException(ServiceNotReadException::class);
        $this->provisioning()->look($this->service->refresh());
    }

    /**
     * The move is recorded and whoever moved it dies before its message: what comes to the service next tells the customer,
     * once — but not while the mover may still be at it.
     */
    #[DataProvider('movers')]
    public function testACustomerNotToldOfTheirMoveIsToldByWhatComesNext(bool $bulk): void
    {
        // Its last statement before the message: whether the customer is still to be told.
        $this->db()->beforeExecuting(static function (string $query) use (&$died): void {
            if ($died === null && str_starts_with($query, 'select exists') && str_contains($query, '"moving" = ')) {
                $died = true;
                throw new \RuntimeException('the process died');
            }
        });
        try {
            if ($bulk) {
                $job = $this->service(ServerMigrations::class)->start($this->source, ['target_server_id' => $this->target->id, 'mode' => 'migrate', 'notify' => true], Actor::system());
                $this->service(ServerMigrations::class)->process($job, microtime(true) + 60);
            } else {
                $this->service(SubscriptionActions::class)->move($this->service, $this->panelActor(), $this->target->id, false);
            }
            self::fail('Nothing was cut short.');
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        }
        self::assertSame([$this->target->id, 0], [$this->service->refresh()->server_id, $this->told()]);
        self::assertStringNotContainsString('fake.test', (string) json_encode($this->service->moving), 'nothing the row says already');

        $this->provisioning()->syncServer($this->target);
        self::assertSame(0, $this->told(), 'its mover is at it');
        Carbon::setTestNow(now()->addMinutes(15));
        $this->provisioning()->syncServer($this->target);
        self::assertSame([1, null], [$this->told(), $this->service->refresh()->getRawOriginal('moving')]);

        FakeProvider::put($this->target, new ClientInfo(name: 'ali_1', enabled: true, downloadBytes: Traffic::bytesOfGb(3), totalBytes: $this->service->traffic_limit_bytes, expiry: FakeProvider::$clients[$this->target->id]['ali_1']->expiry));
        $this->provisioning()->syncServer($this->target);
        $this->provisioning()->grant($this->service, 1, 0);
        self::assertSame([1, Traffic::bytesOfGb(3)], [$this->told(), $this->service->refresh()->download_bytes], 'once, and read as ever');
    }

    /** @return iterable<string, array{bool}> */
    public static function movers(): iterable
    {
        yield 'a single move' => [false];
        yield 'a bulk move' => [true];
    }

    /** The mover was only slow: told by another meanwhile, the customer is not told again; told by the mover, nor by the next. */
    public function testACustomerIsToldOfTheirMoveOnce(): void
    {
        $this->provisioning()->move($this->service, $this->target, false, tells: true);
        Carbon::setTestNow(now()->addMinutes(15));
        $this->provisioning()->syncServer($this->target);

        $this->service(CustomerNotifier::class)->serviceMoved($this->service);
        self::assertSame(1, $this->told());

        $this->service(SubscriptionActions::class)->move($this->service->refresh(), $this->panelActor(), $this->source->id, false);
        self::assertSame([2, null], [$this->told(), $this->service->refresh()->getRawOriginal('moving')], 'moved back, and told at once');
        Carbon::setTestNow(now()->addMinutes(15));
        $this->provisioning()->syncServer($this->source);
        self::assertSame(2, $this->told());
    }

    /** Deleted from the shop alone, no panel asked: the new client is still named, and goes. */
    public function testAServiceDeletedFromTheShopAloneLeavesItsNewClientToTheCleanUp(): void
    {
        $this->cutShort('after');

        self::assertTrue($this->provisioning()->delete($this->service, leavePanel: true));
        self::assertSame([[$this->target->id, 'ali_1']], $this->left());

        $this->service(MigrationsTask::class)->run();
        self::assertSame([], FakeProvider::$clients[$this->target->id]);
    }

    /** «فراموش کردن» on the target's page never forgets the client a cut move is about to hand the customer. */
    public function testForgettingATargetsLeftoversKeepsTheOneAMoveGoesOnBy(): void
    {
        $this->cutShort('after');
        MigrationLeftover::query()->create(['server_id' => $this->target->id, 'remote_name' => 'someone_1']);

        self::assertSame(1, $this->service(ServerMigrations::class)->forgetLeftovers($this->target));

        self::assertSame([[$this->target->id, 'ali_1']], $this->left());
        $this->service(MigrationsTask::class)->run();
        $this->assertMovedOnce();
    }

    /**
     * A bulk move whose process died there: whoever takes it over finishes that service, counts it moved — not failed — and
     * tells its customer as the owner chose.
     */
    #[DataProvider('bulk')]
    public function testABulkMoveTakenOverCountsTheServiceItFinishesAsMoved(string $death, bool $notify, int $told): void
    {
        $job = $this->service(ServerMigrations::class)->start($this->source, ['target_server_id' => $this->target->id, 'mode' => 'migrate', 'notify' => $notify], Actor::system());
        $this->dying($death, fn() => $this->service(ServerMigrations::class)->process($job, microtime(true) + 60));
        ServerMigration::query()->whereKey($job->id)->update([Lease::TOKEN => 'killed', Lease::UNTIL => now()->subSecond(), 'status' => 'running']);
        // Played in one process, the one that "died" named the service as failed; a dead one names nothing, and has it in hand.
        MigrationFailure::query()->delete();
        ServerMigration::query()->whereKey($job->id)->update(['failed' => 0, 'carrying' => $this->service->id]);

        $this->service(ServerMigrations::class)->process($job->refresh(), microtime(true) + 60);

        $job->refresh();
        self::assertSame(['done', 1, 0, 0], [$job->status->value, $job->moved, $job->failed, $job->skipped]);
        $this->assertMovedOnce();
        self::assertSame($told, $this->told());
    }

    /** @return iterable<string, array{string, bool, int}> */
    public static function bulk(): iterable
    {
        yield 'before the delete, told' => ['before', true, 1];
        yield 'after the delete, told' => ['after', true, 1];
        yield 'after the delete, told nothing' => ['after', false, 0];
    }

    /** …one whose kept move can no longer be read too: finished, it is not counted failed. */
    public function testABulkMoveTakenOverFinishesAMoveKeptUnderAnotherKey(): void
    {
        $job = $this->service(ServerMigrations::class)->start($this->source, ['target_server_id' => $this->target->id, 'mode' => 'migrate', 'notify' => true], Actor::system());
        $this->cutShort('after');
        Subscription::query()->whereKey($this->service->id)->toBase()->update(['moving' => 'of-another-key']);
        ServerMigration::query()->whereKey($job->id)->update([Lease::TOKEN => 'killed', Lease::UNTIL => now()->subSecond(), 'status' => 'running', 'carrying' => $this->service->id, 'last_subscription_id' => $this->service->id]);

        $this->service(ServerMigrations::class)->process($job->refresh(), microtime(true) + 60);

        self::assertSame(['done', 0], [$job->refresh()->status->value, $job->failed]);
        $this->assertMovedOnce();
    }

    /** A metered service's meter goes on from the new client's count, nothing used on it lost or charged twice. */
    public function testAMeteredServicesMeterGoesOnFromItsNewClientsFirstCount(): void
    {
        $this->service->forceFill(['metered' => true, 'traffic_limit_bytes' => 0, 'expires_at' => null, 'duration_hours' => 0, 'meter_gb_price' => '1000', 'meter_counter_bytes' => Traffic::bytesOfGb(10)])->save();
        $this->mirrored($this->service->refresh());
        $this->wallet($this->ali, '50000');
        $this->cutShort('after');
        $client = FakeProvider::$clients[$this->target->id]['ali_1'];
        FakeProvider::put($this->target, new ClientInfo(name: 'ali_1', enabled: true, downloadBytes: Traffic::bytesOfGb(2), expiry: $client->expiry, subscriptionUrl: $client->subscriptionUrl, ipLimit: $client->ipLimit));

        $this->service(MigrationsTask::class)->run();

        self::assertSame([$this->target->id, 0], [$this->service->refresh()->server_id, $this->service->meter_counter_bytes], 'the 2 GB used on it since are still to be metered');
    }

    /**
     * The clean-up stalls past its hold between seeing that no service is by the old client's name there and the delete,
     * and the service moves back to that server meanwhile: the client is its own, and stays.
     */
    public function testACleanUpThatStalledPastItsHoldDeletesNoClientOfAServiceThatCameBack(): void
    {
        FakeProvider::$down = [$this->source->id];
        $this->provisioning()->move($this->service, $this->target, leavePrevious: true);
        FakeProvider::$down = [];
        self::assertSame([[$this->source->id, 'ali_1']], $this->left());
        Carbon::setTestNow(now()->addMinutes(Server::BACKOFF_MINUTES + 1));

        $stalled = false;
        $look = 'select exists(select * from ' . self::sqlTable('subscriptions') . ' where "server_id" in';
        $this->whileListening(QueryExecuted::class, function (QueryExecuted $query) use (&$stalled, $look): void {
            if ($stalled || !str_starts_with($query->sql, $look)) {
                return;
            }
            $stalled = true;
            Carbon::setTestNow(now()->addHour());
            // Removed on the panel by hand, so the service is given its old name there again.
            unset(FakeProvider::$clients[$this->source->id]['ali_1']);
            $this->provisioning()->move(Subscription::query()->findOrFail($this->service->id), $this->source, leavePrevious: false);
        }, fn() => $this->service(MigrationsTask::class)->run());

        self::assertTrue($stalled, 'Nothing stalled.');
        self::assertSame([$this->source->id, 'ali_1'], [$this->service->refresh()->server_id, $this->service->remote_name]);
        self::assertSame(['ali_1'], array_keys(FakeProvider::$clients[$this->source->id]), 'its client is still there');

        $this->service(MigrationsTask::class)->run();
        self::assertSame([['ali_1'], []], [array_keys(FakeProvider::$clients[$this->source->id]), $this->left()], 'and forgotten by the next round');
    }

    /**
     * The mover is only asleep past its hold, at its old client's delete: another process finishes the move, and the
     * service is changed since, or moved on. What it wakes to is not its to write.
     */
    #[DataProvider('wakings')]
    public function testAMoverThatWakesAfterItsMoveWasFinishedLandsItNoMore(string $asleep, bool $bulk, string $since): void
    {
        $third = $this->fakeServer('فرانسه');
        $this->inbound($third, '9');
        $meanwhile = function () use ($since, $third): void {
            $this->service(MigrationsTask::class)->run();
            self::assertSame($this->target->id, $this->service->refresh()->server_id, 'finished by another');
            match ($since) {
                'a grant' => $this->provisioning()->grant($this->service, 3, Traffic::bytesOfGb(5)),
                'a move on' => $this->provisioning()->move($this->service, $third, false),
                default => null,
            };
        };
        $slept = $this->asleepOn('deleteClient', $meanwhile, before: $asleep === 'before');

        $mine = Subscription::query()->findOrFail($this->service->id);
        $job = null;
        if ($bulk) {
            $job = $this->service(ServerMigrations::class)->start($this->source, ['target_server_id' => $this->target->id, 'mode' => 'migrate', 'notify' => true], Actor::system());
            $this->service(ServerMigrations::class)->process($job, microtime(true) + 60);
        } else {
            try {
                $this->provisioning()->move($mine, $this->target, false);
                self::fail('Landed twice.');
            } catch (ServiceBusyException) {
                // Another change has it.
            }
        }

        self::assertTrue($slept(), 'Nobody slept.');
        $on = $since === 'a move on' ? $third : $this->target;
        $gb = $since === 'a grant' ? 25 : 20;
        $asLeft = fn(): array => [$this->service->refresh()->server_id, $this->service->traffic_limit_bytes, $this->service->status];
        self::assertSame([$on->id, Traffic::bytesOfGb($gb), SubscriptionStatus::Active], $asLeft());
        foreach ([$this->source, $this->target, $third] as $server) {
            $this->provisioning()->syncServer($server);
        }
        self::assertSame([$on->id, Traffic::bytesOfGb($gb), SubscriptionStatus::Active], $asLeft(), 'a paid service, working');
        self::assertSame(['ali_1'], array_keys(FakeProvider::$clients[$on->id]));
        self::assertSame(1, $this->told(), 'told by whoever finished it');
        if ($job !== null) {
            self::assertSame([1, 1, 0], [$job->refresh()->total, $job->moved, $job->failed], 'counted once');
        }
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function wakings(): iterable
    {
        foreach (['before', 'after'] as $asleep) {
            foreach (['a grant', 'a move on'] as $since) {
                yield "a single move, asleep {$asleep} the delete, {$since}" => [$asleep, false, $since];
            }
            yield "a bulk move, asleep {$asleep} the delete" => [$asleep, true, 'nothing'];
        }
    }

    /** So is whoever finishes a cut move and falls asleep as the target says what it has. */
    public function testAFinisherThatWakesAfterAnotherFinishedTheMoveLandsItNoMore(): void
    {
        $this->cutShort('after');
        $third = $this->fakeServer('فرانسه');
        $this->inbound($third, '9');
        $slept = $this->asleepOn('findClient', function () use ($third): void {
            $this->service(MigrationsTask::class)->run();
            $this->provisioning()->move($this->service->refresh(), $third, false);
        });

        $this->provisioning()->syncServer($this->source);

        self::assertTrue($slept(), 'Nobody slept.');
        self::assertSame([$third->id, null], [$this->service->refresh()->server_id, $this->service->getRawOriginal('moving')]);
        self::assertSame(1, $this->told());
    }

    /**
     * The target deleted as the move is about to ask for its client, or as its inbounds are read: refused in words, its
     * panel not asked, the service where it was.
     */
    #[DataProvider('deletedTargets')]
    public function testAMoveToAServerDeletedAtThatMomentIsRefusedInWords(string $statement, bool $after): void
    {
        $this->planEntry($this->plan, $this->target);
        $met = $gone = false;
        $this->db()->beforeExecuting(function (string $query) use (&$met, &$gone, $statement, $after): void {
            $now = $after && $met;
            $met = $met || str_starts_with($query, $statement);
            if (!$gone && ($now || ($met && !$after))) {
                $gone = true;
                Server::query()->whereKey($this->target->id)->toBase()->delete();
            }
        });

        try {
            $this->provisioning()->move($this->service, $this->target, false);
            self::fail('Moved to no server.');
        } catch (NoServerAvailableException $e) {
            self::assertSame('«هلند»: این سرور دیگر نیست؛ سرور دیگری انتخاب کنید.', $e->getMessage());
        }

        self::assertSame([[], $this->source->id, null], [FakeProvider::$created, $this->service->refresh()->server_id, $this->service->getRawOriginal('moving')]);
        self::assertSame(['ali_1'], array_keys(FakeProvider::$clients[$this->source->id]));
    }

    /** @return iterable<string, array{string, bool}> The statement it is deleted before, or after */
    public static function deletedTargets(): iterable
    {
        yield 'as its client is written down' => ['insert into ' . self::sqlTable('migration_leftovers'), false];
        yield 'once the plan\'s entry there was read' => ['select * from ' . self::sqlTable('plan_servers'), true];
    }

    /** The process moving the service dies at `$death`, and everything it held runs out. */
    private function cutShort(string $death): void
    {
        $this->dying($death, fn() => $this->provisioning()->move($this->service, $this->target, false));
        self::assertSame($death === 'before' ? ['ali_1'] : [], array_keys(FakeProvider::$clients[$this->source->id]));
        self::assertSame(['ali_1'], array_keys(FakeProvider::$clients[$this->target->id]));
        self::assertSame([[$this->target->id, 'ali_1']], $this->left(), 'the new client is named');
        FakeProvider::$updated = [];
        Subscription::query()->whereKey($this->service->id)->toBase()->update([Lease::TOKEN => 'killed', Lease::UNTIL => now()->subSecond()]);
    }

    /** `$work` by a process that dies as the old client is to be deleted (`before`), or was (`after`): nothing of it runs on. */
    private function dying(string $death, \Closure $work): void
    {
        $died = false;
        $die = static function () use (&$died): never {
            $died = true;
            throw new \RuntimeException('the process died');
        };
        FakeProvider::$onCall = static function (int $server, string $call) use ($death, &$died, $die): void {
            if ($died || ($death === 'before' && $call === 'deleteClient')) {
                $die();
            }
        };
        $this->db()->beforeExecuting(static function (string $query) use ($death, &$died, $die): void {
            if (!$died && $death === 'after' && FakeProvider::$deleted !== []) {
                $die();
            }
        });
        try {
            $work();
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        }
        self::assertTrue($died, 'Nothing was cut short.');
        FakeProvider::$onCall = null;
    }

    private function assertMovedOnce(): void
    {
        $this->service->refresh();
        self::assertSame([$this->target->id, 'ali_1', SubscriptionStatus::Active, null], [$this->service->server_id, $this->service->remote_name, $this->service->status, $this->service->moving]);
        self::assertSame(FakeProvider::$clients[$this->target->id]['ali_1']->subscriptionUrl, $this->service->subscription_url, 'the new client\'s link');
        self::assertSame(1, Subscription::query()->count());
        self::assertCount(1, FakeProvider::$created, 'made once');
        foreach (array_keys(FakeProvider::$clients[$this->source->id] ?? []) as $name) {
            self::assertContains([$this->source->id, $name], $this->left(), 'an old client still there is named, to be removed');
        }
    }

    /** @return list<array{int, string}> The clients the shop knows moves left behind: on which server, by what name */
    private function left(): array
    {
        return array_values(MigrationLeftover::pending()->oldest('id')->get()->map(static fn(MigrationLeftover $left): array => [$left->server_id, $left->remote_name])->all());
    }

    /** How many messages the customer was sent. */
    private function told(): int
    {
        $told = 0;
        foreach ($this->telegram()->calls() as $i => $method) {
            $told += str_starts_with($method, 'send') && ($this->telegram()->params($i)['chat_id'] ?? null) === '1001' ? 1 : 0;
        }

        return $told;
    }

    private function provisioning(): ProvisioningService
    {
        return $this->service(ProvisioningService::class);
    }
}

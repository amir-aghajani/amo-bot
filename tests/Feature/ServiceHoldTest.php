<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\Lease;
use App\Core\Exceptions\ValidationException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\GrantStatus;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ChangeUnsureException;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Models\MigrationLeftover;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\Grants;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Traffic;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\Asleep;
use Tests\Support\Deadlocks;

/**
 * A change of a service on its panel holds the service with a lease renewed before every panel call, so a slow panel
 * never loses it. A change that lost the lease after the panel took it is still recorded by the row's key, and nothing is
 * given, renewed or moved twice; one that lost it before touching the panel did nothing (busy, retried). A move the
 * database could not record never leaves the customer without the client they still have. The holder's write of the
 * service's state is tried again when it meets a deadlock.
 */
final class ServiceHoldTest extends DatabaseTestCase
{
    use Asleep;
    use Deadlocks;

    private User $ali;
    private Server $server;
    private Plan $plan;
    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-09-20 12:00:00');
        $this->fakePanel();
        $this->telegram();
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $this->server = $this->fakeServer();
        $this->plan = $this->plan();
        $this->subscription = $this->subscription($this->ali, $this->plan, $this->server, 'ali_1', ['expires_at' => now()->addDays(10)]);
        FakeProvider::mirror($this->subscription);
    }

    public function testAGrantWhoseHoldRanOutAfterThePanelTookItIsGivenOnce(): void
    {
        $logs = $this->logs();
        $grants = $this->service(Grants::class);
        $part = $grants->start(['days' => '3', 'traffic_gb' => '0', 'audience' => 'server', 'server_id' => $this->server->id], $this->panelActor())->parts()->sole();
        $this->takenOverOn('updateClient');

        $grants->process($part, microtime(true) + 5);
        $this->letGo();
        $grants->process($part->refresh(), microtime(true) + 5);

        self::assertCount(1, FakeProvider::$updated, 'the panel took it once: the service is not given again');
        self::assertSame('2026-10-03', FakeProvider::lastUpdate('ali_1')->expiry->deadline()?->format('Y-m-d'));
        self::assertSame('2026-10-03', $this->subscription->refresh()->expires_at?->format('Y-m-d'), 'what the panel answered is on the row');
        self::assertSame([GrantStatus::Done, 1, 0, 0], [$part->refresh()->status, $part->granted, $part->skipped, $part->failed]);
        self::assertTrue($logs->hasWarningThatContains('outlasted its hold'), 'two changes of the service overlapped: logged');
    }

    public function testARenewalWhoseHoldRanOutAfterThePanelTookItIsDeliveredOnce(): void
    {
        $this->takenOverOn('updateClient');

        $order = $this->payRenewal();

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertCount(1, FakeProvider::$updated);
        self::assertSame('2026-10-30', FakeProvider::lastUpdate('ali_1')->expiry->deadline()?->format('Y-m-d'), 'the plan\'s 30 days, once');
        self::assertSame('2026-10-30', $this->subscription->refresh()->expires_at?->format('Y-m-d'));
        self::assertSame($this->plan->id, $this->subscription->plan_id);
    }

    public function testARenewalThePanelTookThoughItsAnswerNeverCameIsDeliveredOnce(): void
    {
        $logs = $this->logs();
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];

        $order = $this->payRenewal();

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame('2026-10-30', $this->subscription->refresh()->expires_at?->format('Y-m-d'), 'the plan\'s 30 days the panel has, on the row');
        self::assertCount(1, FakeProvider::$updated, 'never sent again: a retry would have added the 30 days twice');
        self::assertTrue($logs->hasInfoThatContains('took the update of client ali_1 though it did not answer'));
    }

    public function testARenewalADayRoundingPanelTookThoughItsAnswerNeverCameIsDeliveredOnce(): void
    {
        // A panel keeping whole days (Hiddify) answers the renewal's deadline rounded up to its day: still the one sent.
        FakeProvider::$capabilities = new Capabilities(inbounds: true, wholeDays: true);
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];

        $order = $this->payRenewal();

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertCount(1, FakeProvider::$updated, 'never sent again');
        self::assertSame('00:00', $this->subscription->refresh()->expires_at?->format('H:i'), 'the panel\'s day, on the row');
    }

    public function testAOneDayTakeBackADayRoundingPanelNeverGotIsNotTaken(): void
    {
        // On a panel keeping whole days the service ends at a midnight; a refund of a day bought on top sends the midnight
        // before. Timed out before the panel took it, the client still ends a whole day later: the day not taken back.
        FakeProvider::$capabilities = new Capabilities(inbounds: true, wholeDays: true);
        $this->subscription->update(['expires_at' => Carbon::parse('2026-09-30 00:00:00')]);
        FakeProvider::mirror($this->subscription->refresh());
        $order = $this->paidExtra($this->subscription, ExtraKind::Time, 1, '1000');
        self::assertSame('2026-10-01 00:00', $this->subscription->expires_at?->format('Y-m-d H:i'), 'the day bought');
        FakeProvider::$failing = [$this->server->id => ['updateClient' => ConnectionFailure::Timeout]];

        try {
            $this->service(PaymentActions::class)->refund($order->payments()->firstOrFail(), $this->panelActor(), null);
            self::fail('refunded though the panel kept the day');
        } catch (RefundRefusedException) {
            // Refused as the panel failed it.
        }

        self::assertSame([OrderStatus::Fulfilled, null], [$order->refresh()->status, $order->taken_back_at], 'nothing refunded, nothing taken back');
        self::assertSame('2026-10-01 00:00', $this->subscription->refresh()->expires_at?->format('Y-m-d H:i'), 'the day the panel still gives');
    }

    public function testATakeBackThePanelTookThenSwitchedOffAsUsedUpIsTakenBackOnce(): void
    {
        // A refund of extra traffic the customer has partly used leaves the client past the quota left. The take-back's
        // answer never came, and S-UI's minute job switched the client off before the read-back: still the take-back the
        // panel took — not refused, so a retry does not take the traffic off twice.
        $order = $this->paidExtra($this->subscription, ExtraKind::Traffic, 10, '1000');
        $quota = (int) $this->subscription->traffic_limit_bytes;
        $client = FakeProvider::$clients[$this->server->id]['ali_1'];
        FakeProvider::$clients[$this->server->id]['ali_1'] = new ClientInfo(...['downloadBytes' => $quota - 2 * 1024 ** 3] + get_object_vars($client));
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];
        FakeProvider::$onCall = function (int $server, string $call): void {
            $client = FakeProvider::$clients[$server]['ali_1'] ?? null;
            if ($call === 'findClient' && $client !== null && $client->uploadBytes + $client->downloadBytes >= $client->totalBytes) {
                FakeProvider::$clients[$server]['ali_1'] = new ClientInfo(...['enabled' => false] + get_object_vars($client));
            }
        };

        $this->service(PaymentActions::class)->refund($order->payments()->firstOrFail(), $this->panelActor(), null);

        self::assertNotNull($order->refresh()->taken_back_at, (string) $order->notes);
        self::assertCount(2, FakeProvider::$updated, 'the purchase and one take-back');
        self::assertSame($quota - 10 * 1024 ** 3, (int) $this->subscription->refresh()->traffic_limit_bytes, 'the 10 GB taken back once');
    }

    public function testARenewalADayRoundingPanelStartedThoughItsAnswerNeverCameIsDeliveredOnce(): void
    {
        // An ended service's 30 days from the first connection, which Hiddify counts from that connection's day: first
        // connected to while the call was out, they end at the end of that day's thirtieth day after.
        FakeProvider::$capabilities = new Capabilities(inbounds: true, wholeDays: true);
        FakeProvider::$defersClock = false;
        $this->subscription->update(['expires_at' => now()->subDay()]);
        FakeProvider::mirror($this->subscription->refresh());
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];

        $order = $this->payRenewal();

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertCount(1, FakeProvider::$updated, 'never sent again: a retry would have added the 30 days twice');
        self::assertSame('2026-10-21 00:00', $this->subscription->refresh()->expires_at?->format('Y-m-d H:i'), 'the panel\'s day, on the row');
    }

    public function testARenewalADayRoundingPanelNeverGotIsNotTakenForTheTermThatStartedAsItWasSent(): void
    {
        // A service waiting with two days on Hiddify is first connected to as its 12-hour renewal is sent, which times
        // out before the panel took it: the two days now end at the end of the third day, later than the 60 hours sent
        // would — but sooner than the three whole days the panel would have kept for them. Not the renewal.
        FakeProvider::$capabilities = new Capabilities(inbounds: true, wholeDays: true);
        $this->plan->update(['duration_hours' => 12, 'traffic_gb' => 0]);
        $this->subscription->update(['expires_at' => null, 'starts_at' => null, 'duration_hours' => 48, 'traffic_limit_bytes' => 0]);
        FakeProvider::mirror($this->subscription->refresh());
        FakeProvider::$onCall = function (int $server, string $call): void {
            if ($call === 'updateClient') {
                $client = FakeProvider::$clients[$server]['ali_1'];
                FakeProvider::$clients[$server]['ali_1'] = new ClientInfo(...['expiry' => Expiry::at(new \DateTimeImmutable('2026-09-23 00:00:00'))] + get_object_vars($client));
            }
        };
        FakeProvider::$failing = [$this->server->id => ['updateClient' => ConnectionFailure::Timeout]];

        $order = $this->payRenewal();

        self::assertSame(OrderStatus::Failed, $order->refresh()->status, 'the renewal is not lost: its retry gives it');
    }

    public function testARenewalAPanelKeepingWaitingTermsInDaysTookThoughItsAnswerNeverCameIsDeliveredOnce(): void
    {
        // An ended service's renewal is a term from the first connection, which S-UI keeps in whole days: a 36-hour plan
        // waits there two days. Read back so, it is the renewal the panel took.
        FakeProvider::$capabilities = new Capabilities(inbounds: true, wholeDayTerms: true);
        $this->plan->update(['duration_hours' => 36]);
        $this->subscription->update(['expires_at' => now()->subDay()]);
        FakeProvider::mirror($this->subscription->refresh());
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];

        $order = $this->payRenewal();

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame(36 * 3600, FakeProvider::lastUpdate('ali_1')->expiry->pendingSeconds(), 'sent as the plan\'s 36 hours from the first connection');
        self::assertCount(1, FakeProvider::$updated, 'never sent again: a retry would have added the term twice');
        self::assertNull($this->subscription->refresh()->expires_at, 'still waiting for the first connection');
    }

    public function testARenewalAPanelKeepingWaitingTermsInDaysStartedThoughItsAnswerNeverCameIsDeliveredOnce(): void
    {
        // The two days S-UI keeps for a 36-hour term started at a first traffic while the call was out: a deadline two
        // days from that moment is the renewal the panel took.
        FakeProvider::$capabilities = new Capabilities(inbounds: true, wholeDayTerms: true);
        FakeProvider::$defersClock = false;
        $this->plan->update(['duration_hours' => 36]);
        $this->subscription->update(['expires_at' => now()->subDay()]);
        FakeProvider::mirror($this->subscription->refresh());
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];

        $order = $this->payRenewal();

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertCount(1, FakeProvider::$updated, 'never sent again: a retry would have added the term twice');
        self::assertSame('2026-09-22 12:00', $this->subscription->refresh()->expires_at?->format('Y-m-d H:i'), 'two days from the first traffic, on the row');
    }

    public function testAOneDayTakeBackAPanelKeepingWaitingTermsInDaysNeverGotIsNotTaken(): void
    {
        // A service waiting with three days on S-UI, one of them bought on top; its refund sends two. Timed out before the
        // panel took it, the client still waits three days — whether still waiting, or started at a first traffic while
        // the call was out (three days from then): the day not taken back.
        foreach (['waiting' => false, 'started meanwhile' => true] as $case => $starts) {
            FakeProvider::reset();
            FakeProvider::$capabilities = new Capabilities(inbounds: true, wholeDayTerms: true);
            $this->subscription->update(['expires_at' => null, 'starts_at' => null, 'duration_hours' => 48]);
            FakeProvider::mirror($this->subscription->refresh());
            $order = $this->paidExtra($this->subscription, ExtraKind::Time, 1, '1000');
            self::assertSame(3 * 86_400, FakeProvider::$clients[$this->server->id]['ali_1']->expiry->pendingSeconds(), "{$case}: the day bought");
            FakeProvider::$onCall = $starts ? function (int $server, string $call): void {
                if ($call === 'updateClient') {
                    $client = FakeProvider::$clients[$server]['ali_1'];
                    FakeProvider::$clients[$server]['ali_1'] = new ClientInfo(...['expiry' => Expiry::at(now()->addDays(3)->toDateTimeImmutable())] + get_object_vars($client));
                }
            } : null;
            FakeProvider::$failing = [$this->server->id => ['updateClient' => ConnectionFailure::Timeout]];

            try {
                $this->service(PaymentActions::class)->refund($order->payments()->firstOrFail(), $this->panelActor(), null);
                self::fail("{$case}: refunded though the panel kept the day");
            } catch (RefundRefusedException) {
                // Refused as the panel failed it.
            }

            self::assertSame([OrderStatus::Fulfilled, null], [$order->refresh()->status, $order->taken_back_at], "{$case}: nothing refunded, nothing taken back");
        }
    }

    public function testARenewalThePanelStartedAtOnceThoughItsAnswerNeverCameIsDeliveredOnce(): void
    {
        // An ended service's renewal is a term from the first connection, which Remnawave starts at once: read back as a
        // deadline that far from a moment while the call was out, it is the renewal the panel took.
        $this->subscription->update(['expires_at' => now()->subDay()]);
        FakeProvider::mirror($this->subscription->refresh());
        FakeProvider::$defersClock = false;
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];

        $order = $this->payRenewal();

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertNotNull(FakeProvider::lastUpdate('ali_1')->expiry->pendingSeconds(), 'sent as a term from the first connection');
        self::assertSame('2026-10-20', $this->subscription->refresh()->expires_at?->format('Y-m-d'), 'the plan\'s 30 days from now, once');
        self::assertCount(1, FakeProvider::$updated, 'never sent again: a retry would have added the 30 days twice');
    }

    public function testARenewalThePanelTookThoughItsReadBackWasRefusedIsDeliveredOnce(): void
    {
        FakeProvider::$unread = [$this->server->id => ['updateClient']];

        $order = $this->payRenewal();

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame('2026-10-30', $this->subscription->refresh()->expires_at?->format('Y-m-d'), 'what the panel has, on the row');
        self::assertCount(1, FakeProvider::$updated, 'a failed order\'s retry would have added the 30 days twice');
    }

    public function testARenewalWhoseAnswerNeverCameFailsWhileThePanelDoesNotHaveIt(): void
    {
        // The update timed out before the panel took it: the client is as it was.
        FakeProvider::$failing = [$this->server->id => ['updateClient' => ConnectionFailure::Timeout]];

        $order = $this->payRenewal();

        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        self::assertSame('2026-09-30', $this->subscription->refresh()->expires_at?->format('Y-m-d'), 'nothing given');
    }

    public function testAMoveWhoseHoldRanOutAfterBothPanelsChangedPointsTheServiceAtItsNewClient(): void
    {
        $target = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $target);
        $this->takenOverOn('deleteClient');

        try {
            $this->service(ProvisioningService::class)->move($this->subscription, $target, false);
            self::fail('Landed by a move that lost the service.');
        } catch (ServiceBusyException) {
            // Whoever has the service now finishes the move.
        }
        $this->letGo();
        self::assertTrue($this->service(ProvisioningService::class)->finishMove($this->subscription->refresh()));

        $this->subscription->refresh();
        self::assertSame([$target->id, 'ali_1'], [$this->subscription->server_id, $this->subscription->remote_name], 'never the client deleted on the old panel');
        self::assertSame([['server' => $this->server->id, 'name' => 'ali_1']], FakeProvider::$deleted);
        self::assertSame([$target->id], array_column(FakeProvider::$created, 'server'));
    }

    public function testAMoveTheDatabaseCouldNotPointAtItsNewClientOnceTheOldOneWentKeepsTheNewOne(): void
    {
        $logs = $this->logs();
        $target = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $target);
        $this->refusingMoves();

        $this->refusedByTheDatabase(fn() => $this->service(ProvisioningService::class)->move($this->subscription, $target, false));

        self::assertSame([['server' => $this->server->id, 'name' => 'ali_1']], FakeProvider::$deleted, 'the old client gone; the new one never taken back');
        self::assertArrayHasKey('ali_1', FakeProvider::$clients[$target->id], 'the only service the customer has');
        self::assertTrue($logs->hasErrorThatContains('so the new one is kept'));
    }

    public function testAMoveTheDatabaseCouldNotPointAtItsNewClientWhileTheOldOneStaysTakesTheNewOneBack(): void
    {
        $target = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $target);
        $this->refusingMoves();

        $this->refusedByTheDatabase(fn() => $this->service(ProvisioningService::class)->move($this->subscription, $target, true));

        self::assertSame([['server' => $target->id, 'name' => 'ali_1']], FakeProvider::$deleted, 'the old client still his: nothing moved');
        self::assertSame([$this->server->id, 0], [$this->subscription->refresh()->server_id, MigrationLeftover::query()->count()], 'nor is the old one written down');
    }

    public function testARotationWhoseHoldRanOutAfterThePanelTookItKeepsTheNewLink(): void
    {
        $this->takenOverOn('rotateClientCredentials');

        $this->service(ProvisioningService::class)->rotateLink($this->subscription);

        self::assertSame(['ali_1'], FakeProvider::$rotated, 'rotated once: the link handed out is the one that works');
        self::assertSame(FakeProvider::$clients[$this->server->id]['ali_1']->subscriptionUrl, $this->subscription->refresh()->subscription_url);
    }

    /**
     * A change asleep past its hold as its panel took it, the service moved to another server meanwhile: what the old
     * panel answered, and what the change makes of it, is not written over the client the customer has now.
     *
     * @param \Closure(ProvisioningService, Subscription): mixed $change
     */
    #[DataProvider('changes')]
    public function testAChangeThatWakesAfterItsServiceWasMovedLeavesItAsTheMoveDid(string $call, \Closure $change, bool $unsure): void
    {
        $target = $this->sellingServer('هلند');
        $this->planEntry($this->plan, $target);
        FakeProvider::put($this->server, new ClientInfo(...['downloadBytes' => 10 * Traffic::GIGABYTE] + get_object_vars(FakeProvider::$clients[$this->server->id]['ali_1'])));
        $row = fn(): array => array_diff_key((array) Subscription::query()->whereKey($this->subscription->id)->toBase()->first(), array_flip([Lease::TOKEN, Lease::UNTIL, 'updated_at']));
        $asMoved = [];
        // A delete the panel had carried out leaves nothing to move: that one is asleep before it.
        $slept = $this->asleepOn($call, function () use ($target, $row, &$asMoved): void {
            $this->service(ProvisioningService::class)->move(Subscription::query()->findOrFail($this->subscription->id), $target, false);
            $asMoved = $row();
        }, before: $call === 'deleteClient');

        try {
            $change($this->service(ProvisioningService::class), $this->subscription);
            self::assertFalse($unsure, 'nobody can say what became of it');
        } catch (ChangeUnsureException) {
            self::assertTrue($unsure);
        }

        self::assertTrue($slept(), 'Nobody slept.');
        self::assertSame($target->id, $asMoved['server_id'] ?? null);
        self::assertSame($asMoved, $row());
        $this->service(ProvisioningService::class)->syncServer($target);
        self::assertSame([SubscriptionStatus::Active, $asMoved['prior_used_bytes']], [$this->subscription->refresh()->status, $this->subscription->prior_used_bytes]);
    }

    /** @return iterable<string, array{string, \Closure(ProvisioningService, Subscription): mixed, bool}> */
    public static function changes(): iterable
    {
        yield 'days by hand' => ['updateClient', static fn(ProvisioningService $service, Subscription $its) => $service->grant($its, 3, 0), false];
        yield 'a new link' => ['rotateClientCredentials', static fn(ProvisioningService $service, Subscription $its) => $service->rotateLink($its), false];
        yield 'switched off' => ['setClientEnabled', static fn(ProvisioningService $service, Subscription $its) => $service->setEnabled($its, false), true];
        yield 'deleted' => ['deleteClient', static fn(ProvisioningService $service, Subscription $its) => $service->delete($its), true];
    }

    public function testALinkIsNeverRotatedForACustomerTheServiceLeftMeanwhile(): void
    {
        $read = Subscription::query()->findOrFail($this->subscription->id); // as Ali's screen read it
        $sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        $this->subscription->forceFill(['user_id' => $sara->id])->save(); // handed to Sara as Ali taps «تغییر لینک»

        try {
            $this->service(ProvisioningService::class)->rotateLink($read);
            self::fail('Ali was given the new link of Sara\'s service');
        } catch (ValidationException $e) {
            self::assertSame(['status' => [ServiceTransfers::MOVED_ON]], $e->errors());
        }

        self::assertSame([], FakeProvider::$rotated, 'Sara\'s link stands');
    }

    public function testAChangeKeepsItsHoldThroughCallsSlowerThanOneHold(): void
    {
        $hold = ProvisioningService::holdSeconds($this->server);
        $others = [];
        // Each call to the panel takes most of a hold: two of them would outlast one.
        FakeProvider::$onCall = function (int $server, string $call) use ($hold, &$others): void {
            Carbon::setTestNow(now()->addSeconds($hold - 10));
            if ($call === 'updateClient') {
                $others[] = Lease::take(Subscription::query()->findOrFail($this->subscription->id), 60);
            }
        };

        $order = $this->payRenewal();

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame([null], $others, 'renewed before the second call: no other change took the service meanwhile');
    }

    public function testAHoldIsAsLongAsACallToTheSlowestPanelAskedMayTake(): void
    {
        $slow = $this->fakeServer('هلند', ['meta' => ['timeout' => 90]]);

        self::assertGreaterThan(ProvisioningService::holdSeconds($this->server), ProvisioningService::holdSeconds($slow), 'a panel given longer to answer is held longer');
        self::assertSame(ProvisioningService::holdSeconds($slow), ProvisioningService::holdSeconds($this->server, $slow), 'a move: the slower of its two panels');

        $held = [];
        FakeProvider::$onCall = function (int $server, string $call) use (&$held): void {
            $held[] = $this->subscription->newModelQuery()->whereKey($this->subscription->id)->value(Lease::UNTIL);
        };
        $this->service(ProvisioningService::class)->grant($this->subscription, 3, 0);

        self::assertSame([now()->addSeconds(ProvisioningService::holdSeconds($this->server))->toDateTimeString()], array_map(static fn(mixed $until): string => Carbon::parse((string) $until)->toDateTimeString(), $held));
    }

    public function testAHoldLostBeforeTheChangeTouchedThePanelChangesNothingAndTheRetryRenewsOnce(): void
    {
        // Taken over while the renewal reads the panel: the change has not touched it yet.
        $this->takenOverOn('findClient');

        $order = $this->payRenewal();

        self::assertSame([OrderStatus::Failed, (new ServiceBusyException())->getMessage()], [$order->refresh()->status, $order->notes]);
        self::assertSame([], FakeProvider::$updated, 'the panel was not asked to renew it');

        $this->letGo();
        FakeProvider::$onCall = null;
        $this->service(OrderActions::class)->retry($order->load('payments'));

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status);
        self::assertSame('2026-10-30', FakeProvider::lastUpdate('ali_1')->expiry->deadline()?->format('Y-m-d'), 'renewed once');
    }

    // —— A write of its state that met a deadlock ——
    // The state is in an index its owner leads, so the write meets one when a merge is moving the owner's services.

    public function testASwitchWhoseWriteMetADeadlockIsWrittenAgain(): void
    {
        $this->swap(ConnectionInterface::class, $this->outermost(), ProvisioningService::class);
        $met = $this->deadlockOn('update ' . self::sqlTable('subscriptions'), with: '"status" = ?');

        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($this->subscription, false));

        self::assertSame(1, $met(), 'the write met one');
        self::assertSame(SubscriptionStatus::Disabled, $this->subscription->refresh()->status, 'the row says what its panel has');
        self::assertSame([['name' => 'ali_1', 'enabled' => false]], FakeProvider::$enabled, 'and the panel was asked once');
    }

    public function testAClientFoundGoneIsMarkedDeletedThoughThatWriteMetADeadlock(): void
    {
        unset(FakeProvider::$clients[$this->server->id]['ali_1']);
        $this->swap(ConnectionInterface::class, $this->outermost(), ProvisioningService::class);
        $met = $this->deadlockOn('update ' . self::sqlTable('subscriptions'), with: '"status" = ?');

        // A delete on a rule that no longer holds reads the service under its hold, and leaves it.
        self::assertFalse($this->service(ProvisioningService::class)->deleteIf($this->subscription, static fn(): bool => false));

        self::assertSame(1, $met(), 'the write met one');
        self::assertSame(SubscriptionStatus::Deleted, $this->subscription->refresh()->status);
    }

    /** As the panel takes `$call`, another change takes the service over (its hold, a token of its own). */
    private function takenOverOn(string $call): void
    {
        $taken = false;
        FakeProvider::$onCall = function (int $server, string $made) use ($call, &$taken): void {
            if ($made === $call && !$taken) {
                $taken = true;
                Subscription::query()->whereKey($this->subscription->id)->update([Lease::TOKEN => str_repeat('x', 32), Lease::UNTIL => now()->addMinute()]);
            }
        };
    }

    /** The other change lets the service go. */
    private function letGo(): void
    {
        Subscription::query()->whereKey($this->subscription->id)->update(Lease::FREE);
    }

    /** The database refuses to point a service at another server — its disk failed, say. */
    private function refusingMoves(): void
    {
        $this->db()->statement('CREATE TRIGGER refusing_moves BEFORE UPDATE OF server_id ON ' . self::TABLE_PREFIX . "subscriptions BEGIN SELECT RAISE(ABORT, 'disk I/O error'); END");
    }

    /** @param \Closure(): mixed $work */
    private function refusedByTheDatabase(\Closure $work): void
    {
        try {
            $work();
            self::fail("the database's refusal went untold");
        } catch (QueryException) {
            // Refused as the database refused it.
        }
    }

    /** Ali renews the service on its plan from his wallet: the order, delivered — or not — as it stands. */
    private function payRenewal(): Order
    {
        $this->service(WalletService::class)->credit($this->ali, $this->plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($this->ali, $this->subscription, $this->plan);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order;
    }
}

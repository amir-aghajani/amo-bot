<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database\Lease;
use App\Modules\Accounts\Services\AccountMerger;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Rewards\Services\Rewards;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ClientNaming;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Feature\Metering\MeteredServices;
use Tests\Support\Asleep;

/**
 * What an order makes on a panel, adds to a service there, and what a refund takes back from it, reaches the panel once
 * though its process dies at the worst moment (KeptClients; ProvisioningService::keep(), holds()): what the panel holds
 * is recorded as it was kept, what it never got is sent. Every kind of sale gives one service, and its refund the money
 * once. A renewal's own cases are RenewalReplaceTest's, a package panel's PackageServersTest's, a free test's
 * TestAccountsCleanupTest's, a move's ServerMigrationsTest's.
 */
final class PanelWritesOnceTest extends DatabaseTestCase
{
    use Asleep;
    use MeteredServices;

    private const GB = Traffic::GIGABYTE;

    private User $ali;
    private Server $server;
    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        // 30 GB and 2 devices until 9 November.
        $this->service = $this->mirrored($this->subscription($this->ali, $this->plan(['ip_limit' => 2], $this->server), $this->server, 'ali_1', ['ip_limit' => 2]));
    }

    /** @return iterable<string, array{ExtraKind, int, array{int, string|null, int}}> What is bought, and the client with it once */
    public static function extras(): iterable
    {
        yield 'traffic' => [ExtraKind::Traffic, 10, [40 * self::GB, '2026-11-09 12:00:00', 2]];
        yield 'time' => [ExtraKind::Time, 7, [30 * self::GB, '2026-11-16 12:00:00', 2]];
        yield 'devices' => [ExtraKind::Devices, 1, [30 * self::GB, '2026-11-09 12:00:00', 3]];
    }

    /** @param array{int, string|null, int} $once */
    #[DataProvider('extras')]
    public function testAnExtraWhoseProcessDiedAfterThePanelTookItIsRecordedNotAddedAgain(ExtraKind $kind, int $quantity, array $once): void
    {
        $order = $this->paid($kind, $quantity);
        $this->dies($order, afterPanel: true);
        self::assertSame($once, $this->client(), 'the panel has it');

        self::assertTrue($this->service(OrderActions::class)->resume($order->refresh()));

        self::assertSame([OrderStatus::Fulfilled, null], [$order->refresh()->status, $order->sending], (string) $order->notes);
        self::assertSame([$once, $once], [$this->client(), $this->row()], 'added once, and the shop knows it');
        self::assertCount(1, FakeProvider::$updated, 'the panel not asked for it again');
    }

    /** @param array{int, string|null, int} $once */
    #[DataProvider('extras')]
    public function testAnExtraWhoseProcessDiedBeforeThePanelGotItIsSent(ExtraKind $kind, int $quantity, array $once): void
    {
        $order = $this->paid($kind, $quantity);
        $this->dies($order, afterPanel: false);
        self::assertSame([], FakeProvider::$updated, 'the panel got nothing');

        self::assertTrue($this->service(OrderActions::class)->resume($order->refresh()));

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame([$once, $once], [$this->client(), $this->row()], 'added now');
        self::assertCount(1, FakeProvider::$updated);
    }

    public function testDaysNeverSentAreSentThoughTheEndTheyWouldHaveMadeWentByMeanwhile(): void
    {
        $this->service->forceFill(['expires_at' => now()->addDays(2)])->save();
        $this->mirrored($this->service);
        $order = $this->paid(ExtraKind::Time, 7);
        $this->dies($order, afterPanel: false);

        Carbon::setTestNow('2026-10-25 12:00:00');
        $this->service(OrderActions::class)->resume($order->refresh());

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame(7 * 24 * 3600, FakeProvider::$clients[$this->server->id]['ali_1']->expiry->pendingSeconds(), 'an end gone by is no proof the days were added: they start at the next connection');
    }

    /** @param array{int, string|null, int} $with */
    #[DataProvider('extras')]
    public function testARefundWhoseProcessDiedAfterThePanelGaveItBackTakesNothingTwice(ExtraKind $kind, int $quantity, array $with): void
    {
        $before = $this->client();
        $order = $this->paid($kind, $quantity);
        $this->service(OrderService::class)->deliver($order);
        self::assertSame($with, $this->client());

        $this->cut(fn() => $this->refund($order), afterPanel: true);
        self::assertSame([$before, OrderStatus::Fulfilled, null], [$this->client(), $order->refresh()->status, $order->taken_back_at], 'off the panel, not recorded, no money back');
        $this->refund($order);

        self::assertSame([$before, $before], [$this->client(), $this->row()], 'taken back once');
        self::assertSame([OrderStatus::Refunded, true, null], [$order->refresh()->status, $order->taken_back_at !== null, $order->sending]);
        self::assertCount(2, FakeProvider::$updated, 'the extra and its take-back, each sent once');
    }

    public function testARefundWhoseProcessDiedBeforeThePanelGotItIsSent(): void
    {
        $order = $this->paid(ExtraKind::Traffic, 10);
        $this->service(OrderService::class)->deliver($order);

        $this->cut(fn() => $this->refund($order), afterPanel: false);
        self::assertSame(40 * self::GB, $this->client()[0], 'the panel got nothing');
        $this->refund($order);

        self::assertSame([30 * self::GB, OrderStatus::Refunded], [$this->client()[0], $order->refresh()->status]);
    }

    public function testATakeBackIsKnownThoughSupportSwitchedTheServiceOffSince(): void
    {
        $order = $this->paid(ExtraKind::Traffic, 10);
        $this->service(OrderService::class)->deliver($order);
        $this->cut(fn() => $this->refund($order), afterPanel: true);
        // Switched off on the panel and in the shop, the take-back still unrecorded.
        $this->service->refresh()->forceFill(['status' => SubscriptionStatus::Disabled, 'disabled_at' => now(), 'traffic_limit_bytes' => $this->client()[0]])->save();
        FakeProvider::mirror($this->service, enabled: false);

        $this->refund($order);

        self::assertSame([30 * self::GB, OrderStatus::Refunded], [$this->client()[0], $order->refresh()->status]);
        self::assertSame(SubscriptionStatus::Disabled, $this->service->refresh()->status, 'off still');
    }

    public function testAnotherChangeOfTheServiceFirstRecordsWhatThePanelTook(): void
    {
        $order = $this->paid(ExtraKind::Traffic, 10);
        $this->dies($order, afterPanel: true);

        $this->service(ProvisioningService::class)->grant($this->service, 0, 5 * self::GB);
        self::assertSame([45 * self::GB, OrderStatus::Fulfilled], [$this->client()[0], $order->refresh()->status], 'the extra recorded, the grant on top');

        $this->cut(fn() => $this->refund($order), afterPanel: true);
        $this->service(ProvisioningService::class)->grant($this->service->refresh(), 0, 5 * self::GB);
        self::assertSame([40 * self::GB, true], [$this->client()[0], $order->refresh()->taken_back_at !== null], 'the take-back recorded, the grant on top');

        $this->refund($order);
        self::assertSame([40 * self::GB, OrderStatus::Refunded], [$this->client()[0], $order->refresh()->status], 'only the money left to go');
    }

    public function testTheSameAmountAddedByAnotherChangeIsNotTakenForAnExtraThePanelNeverGot(): void
    {
        $lost = $this->paid(ExtraKind::Traffic, 10);
        FakeProvider::$failing[$this->server->id] = ['updateClient' => ConnectionFailure::Timeout];
        $this->service(OrderService::class)->deliver($lost);
        FakeProvider::$failing = [];
        self::assertSame([OrderStatus::Failed, 30 * self::GB], [$lost->refresh()->status, $this->client()[0]]);

        // Ten more gigabytes by support's hand: the panel stands just where the lost ten would have left it.
        $this->service(ProvisioningService::class)->grant($this->service, 0, 10 * self::GB);
        self::assertSame(OrderStatus::Failed, $lost->refresh()->status);
        $this->service(OrderActions::class)->retry($lost);

        self::assertSame([50 * self::GB, OrderStatus::Fulfilled], [$this->client()[0], $lost->refresh()->status], 'both are there');
    }

    /**
     * The same while the retry waits: support's ten gigabytes hold the service as the lost extra is tried again, so what the
     * order says of itself is read once the service is its own.
     */
    public function testARetryThatWaitedForTheSameAmountAddedByHandSendsItsOwn(): void
    {
        $lost = $this->lostExtra();
        $this->meanwhile(fn() => $this->service(ProvisioningService::class)->grant(Subscription::query()->findOrFail($this->service->id), 0, 10 * self::GB));

        $this->service(OrderActions::class)->retry($lost);

        self::assertSame([50 * self::GB, OrderStatus::Fulfilled], [$this->client()[0], $lost->refresh()->status], 'both are there');
    }

    /** A move while the retry waits: what the order kept is of the client left behind, its counters too. */
    public function testARetryThatWaitedForAMoveCountsFromTheNewClient(): void
    {
        $order = $this->trafficReset();
        FakeProvider::$failing[$this->server->id] = ['resetClientTraffic' => ConnectionFailure::Refused];
        $this->orders()->deliver($order);
        FakeProvider::$failing = [];
        $target = $this->fakeServer('دوم');
        $this->inbound($target, '7');
        $this->meanwhile(fn() => $this->service(ProvisioningService::class)->move(Subscription::query()->findOrFail($this->service->id), $target, false));

        $this->service(OrderActions::class)->retry($order->refresh());

        self::assertSame([OrderStatus::Fulfilled, $target->id], [$order->refresh()->status, $this->service->refresh()->server_id], (string) $order->notes);
        self::assertSame([40 * self::GB, 40 * self::GB], [(int) $order->given_bytes, (int) $order->used_before_bytes], 'the 40 used are given back, no more');
    }

    /** An agent's traffic is short, so the panel is asked first: not even there is another change taken for the order's. */
    public function testAShortPoolsLookDoesNotTakeAnotherChangeForTheOrders(): void
    {
        $bot = $this->agentBot(traffic: 30);
        CurrentBot::run($bot, function () use ($bot): void {
            $sara = $this->customer(['telegram_id' => 4242, 'username' => 'sara']);
            $service = $this->mirrored($this->subscription($sara, $this->plan(['traffic_gb' => 30], $this->server), $this->server, 'sara_1'));
            $order = $this->paidFor($this->orders()->openExtra($sara, $service, ExtraKind::Traffic, 30, '50000'));
            FakeProvider::$failing[$this->server->id] = ['updateClient' => ConnectionFailure::Timeout];
            $this->orders()->deliver($order);
            FakeProvider::$failing = [];
            $this->traffic($bot, 10);
            $this->meanwhile(fn() => $this->service(ProvisioningService::class)->grant(Subscription::query()->findOrFail($service->id), 0, 30 * self::GB));

            $this->service(OrderActions::class)->retry($order->refresh());

            self::assertSame([OrderStatus::Failed, 10 * self::GB], [$order->refresh()->status, $bot->trafficBalance()], 'it still waits for the agent\'s traffic');
        });
    }

    /**
     * A delivery asleep between keeping its change and sending it, the same amount added meanwhile: it sends nothing, and
     * its order does not take the other's for its own at the next try.
     */
    public function testAChangeCertainlyNotSentIsNeverFoundOnThePanel(): void
    {
        $order = $this->paid(ExtraKind::Traffic, 10);
        [$kept, $slept] = [false, false];
        $this->db()->beforeExecuting(function (string $query, array $bindings) use (&$kept, &$slept): void {
            if (str_starts_with($query, 'update ' . self::sqlTable('orders')) && str_contains($query, '"sending"') && str_contains((string) json_encode($bindings), 'total_bytes')) {
                $kept = true;
            } elseif ($kept && !$slept && str_starts_with($query, 'update ' . self::sqlTable('subscriptions')) && str_contains($query, 'leased_until')) {
                $slept = true;
                Carbon::setTestNow(now()->addSeconds(ProvisioningService::holdSeconds($this->server) + 1));
                $this->service(ProvisioningService::class)->grant(Subscription::query()->findOrFail($this->service->id), 0, 10 * self::GB);
            }
        });
        $this->orders()->deliver($order);
        self::assertSame([true, 40 * self::GB, OrderStatus::Failed], [$slept, $this->client()[0], $order->refresh()->status], (string) $order->notes);

        $this->service(OrderActions::class)->retry($order);

        self::assertSame([50 * self::GB, OrderStatus::Fulfilled], [$this->client()[0], $order->refresh()->status], 'both are there');
    }

    /**
     * A queued period begins, its counters started afresh, and the panel fails the next call — or the reset itself: begun a
     * minute later, it counts what was used once, and until then the row never says less was used than its panel does.
     */
    #[DataProvider('periodFailures')]
    public function testAPeriodBegunInTwoTriesCountsWhatWasUsedOnce(string $call): void
    {
        $sums = [];
        foreach ([1 => null, 2 => $call] as $n => $fails) {
            $service = $this->mirrored($this->subscription($this->customer(['telegram_id' => 5000 + $n]), $this->sold(), $this->server, "queued_{$n}", ['ip_limit' => 2, 'traffic_limit_bytes' => 50 * self::GB, 'download_bytes' => 20 * self::GB, 'expires_at' => now()->addDays(30), 'period_ends_at' => now()->subMinute(), 'next_period_bytes' => 25 * self::GB]));
            if ($fails !== null) {
                FakeProvider::$failing[$this->server->id] = [$fails => ConnectionFailure::Refused];
                try {
                    $this->service(ProvisioningService::class)->startNextPeriod($service);
                    self::fail('Not refused.');
                } catch (ProviderException) {
                    self::assertSame(FakeProvider::$clients[$this->server->id]["queued_{$n}"]->usedBytes(), $service->refresh()->usedBytes());
                }
                FakeProvider::$failing = [];
            }
            $this->service(ProvisioningService::class)->startNextPeriod($service->refresh());
            $service->refresh();
            $sums[] = [$service->period_ends_at, intdiv($service->traffic_limit_bytes, self::GB), $service->usedBytes(), intdiv($service->prior_used_bytes, self::GB)];
        }

        self::assertSame([null, 25, 0, 25], $sums[0], 'the 20 used and the 5 the queued traffic leaves out');
        self::assertSame($sums[0], $sums[1]);
    }

    /** @return iterable<string, array{string}> */
    public static function periodFailures(): iterable
    {
        yield 'the counters started afresh' => ['updateClient'];
        yield 'nothing done' => ['resetClientTraffic'];
    }

    /**
     * The panel has the queued period's quota, and nobody could tell the shop: the next try, a reading in between or not,
     * still counts the 25 GB of the old quota it left out as used — and what was used since, of the new one.
     *
     * @param array{int, int, int} $counts The quota it goes on with, what is used of it and what was used before it, in GB
     */
    #[TestWith([false, [25, 0, 25]], 'the next try')]
    #[TestWith([true, [25, 3, 25]], 'three used and read first')]
    public function testAPeriodThePanelBeganUnrecordedCountsWhatItLeftOutAsUsed(bool $read, array $counts): void
    {
        $this->service->forceFill(['traffic_limit_bytes' => 50 * self::GB, 'download_bytes' => 20 * self::GB, 'expires_at' => now()->addDays(30), 'period_ends_at' => now()->subMinute(), 'next_period_bytes' => 25 * self::GB])->save();
        $this->mirrored($this->service->refresh());
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];
        FakeProvider::$onCall = function (int $server, string $call): void {
            if ($call === 'updateClient') {
                FakeProvider::$failing[$server] = ['findClient' => ConnectionFailure::Timeout];
            }
        };
        try {
            $this->service(ProvisioningService::class)->startNextPeriod($this->service);
            self::fail('Begun, by a panel that said nothing.');
        } catch (ProviderException) {
            self::assertSame(25 * self::GB, $this->client()[0], 'the panel has it');
        }
        [FakeProvider::$onCall, FakeProvider::$failing, FakeProvider::$unanswered] = [null, [], []];
        if ($read) {
            FakeProvider::put($this->server, new ClientInfo(...['downloadBytes' => 3 * self::GB] + get_object_vars(FakeProvider::$clients[$this->server->id]['ali_1'])));
            $this->service(ProvisioningService::class)->syncServer($this->server);
        }

        $this->service(ProvisioningService::class)->startNextPeriod($this->service->refresh());

        $row = $this->service->refresh();
        self::assertSame([null, $counts], [$row->period_ends_at, array_map(static fn(int $bytes): int => intdiv($bytes, self::GB), [$row->traffic_limit_bytes, $row->usedBytes(), $row->prior_used_bytes])]);
    }

    /**
     * A change that settles a refund's take-back a dead process left, and falls asleep as the panel says it holds it: another
     * settles it and gives 5 GB meanwhile. What the row says of them is not put back.
     */
    public function testALookThatOutlastedItsHoldRecordsNothingOverWhatCameSince(): void
    {
        $order = $this->paid(ExtraKind::Traffic, 10);
        $this->service(OrderService::class)->deliver($order);
        $this->cut(fn() => $this->refund($order), afterPanel: true);
        $mine = Subscription::query()->findOrFail($this->service->id);
        $slept = $this->asleepOn('findClient', fn() => $this->service(ProvisioningService::class)->grant(Subscription::query()->findOrFail($this->service->id), 0, 5 * self::GB));

        try {
            $this->service(ProvisioningService::class)->grant($mine, 1, 0);
            self::fail('Given by a change that lost the service.');
        } catch (ServiceBusyException) {
            // Another change has it.
        }

        self::assertTrue($slept(), 'Nobody slept.');
        self::assertSame([35 * self::GB, '2026-11-09 12:00:00', 2], $this->client());
        self::assertSame($this->client(), $this->row());
    }

    /**
     * 50 GB for ever renewed by the same 50 GB with its count started afresh: what is sent is what the client has, and only
     * its counters tell whether the panel did it.
     */
    #[DataProvider('next')]
    public function testATrafficResetThatNeverReachedThePanelIsNotTakenForDone(string $next): void
    {
        $order = $this->trafficReset();
        FakeProvider::$failing[$this->server->id] = ['resetClientTraffic' => ConnectionFailure::Refused];
        $this->service(OrderService::class)->deliver($order);
        self::assertSame([OrderStatus::Failed, []], [$order->refresh()->status, FakeProvider::$trafficReset]);
        FakeProvider::$failing = [];

        if ($next === 'another change') {
            $this->service(ProvisioningService::class)->grant($this->service->refresh(), 0, self::GB);
            self::assertSame([OrderStatus::Failed, []], [$order->refresh()->status, FakeProvider::$trafficReset], 'the grant finds no renewal');
        }
        $this->service(OrderActions::class)->retry($order);

        self::assertSame([OrderStatus::Fulfilled, ['ali_1'], 0, 50 * self::GB], [$order->refresh()->status, FakeProvider::$trafficReset, $this->used(), $this->client()[0]], 'delivered: the count started afresh');
    }

    /** The process dies before the panel gets it, or once it did: reset once. */
    #[DataProvider('deaths')]
    public function testATrafficResetWhoseProcessDiedIsMadeOnce(bool $afterPanel): void
    {
        $order = $this->trafficReset();
        if ($afterPanel) {
            $this->dies($order, afterPanel: true);
        } else {
            FakeProvider::$onCall = static fn(int $server, string $call) => $call === 'resetClientTraffic' ? throw new \RuntimeException('the process died') : null;
            try {
                $this->service(OrderService::class)->deliver($order);
            } catch (\RuntimeException $e) {
                self::assertSame('the process died', $e->getMessage());
            }
            FakeProvider::$onCall = null;
            $this->leftProcessing($order);
        }
        self::assertSame($afterPanel ? 0 : 40 * self::GB, $this->used());

        self::assertTrue($this->service(OrderActions::class)->resume($order->refresh()));

        self::assertSame([OrderStatus::Fulfilled, ['ali_1'], 0], [$order->refresh()->status, FakeProvider::$trafficReset, $this->used()], (string) $order->notes);
        self::assertSame([0, 0], [$this->service->refresh()->usedBytes(), $this->service->prior_used_bytes]);
    }

    /** @return iterable<string, array{bool}> */
    public static function deaths(): iterable
    {
        yield 'before the panel got it' => [false];
        yield 'once the panel did it' => [true];
    }

    /** @return iterable<string, array{string}> */
    public static function next(): iterable
    {
        yield 'its retry' => ['its retry'];
        yield 'another change, then its retry' => ['another change'];
    }

    /**
     * In an agent's shop: the panel took the change, no answer came, the agent's traffic went back and elsewhere. What the
     * panel holds is recorded whatever is left of that traffic, by whatever comes to the service first, and never given again.
     */
    #[DataProvider('agentsChanges')]
    public function testWhatThePanelHoldsIsRecordedThoughTheAgentsTrafficIsShort(string $what, string $next): void
    {
        $bot = $this->agentBot(traffic: 30);
        CurrentBot::run($bot, function () use ($bot, $what, $next): void {
            $sara = $this->customer(['telegram_id' => 4242, 'username' => 'sara']);
            $plan = $this->plan(['ip_limit' => 2, 'traffic_gb' => 30], $this->server);
            $service = $this->mirrored($this->subscription($sara, $plan, $this->server, 'sara_1', ['ip_limit' => 2]));
            $orders = $this->orders();
            $order = $this->paidFor($what === 'a renewal' ? $orders->createRenewal($sara, $service, $plan, RenewalMethod::Extend) : $orders->openExtra($sara, $service, ExtraKind::Traffic, 30, '50000'));
            // Taken, no answer, and the panel silent when asked after it.
            FakeProvider::$unanswered = [$this->server->id => ['updateClient']];
            FakeProvider::$onCall = fn(int $server, string $call) => $call === 'updateClient' ? FakeProvider::$failing[$this->server->id] = ['findClient' => ConnectionFailure::Timeout] : null;
            $orders->deliver($order);
            [FakeProvider::$unanswered, FakeProvider::$onCall, FakeProvider::$failing] = [[], null, []];
            $total = fn(): int => intdiv(FakeProvider::$clients[$this->server->id]['sara_1']->totalBytes, self::GB);
            self::assertSame([OrderStatus::Failed, 60, 30], [$order->refresh()->status, $total(), intdiv($bot->trafficBalance(), self::GB)], (string) $order->notes);
            $this->traffic($bot, 10);

            if ($next === 'another change') {
                $this->service(ProvisioningService::class)->grant($service->refresh(), 1, 0);
            } else {
                $this->service(OrderActions::class)->retry($order);
            }

            self::assertSame([OrderStatus::Fulfilled, null, 60], [$order->refresh()->status, $order->sending, $total()], (string) $order->notes);
            self::assertSame(-20 * self::GB, $bot->trafficBalance(), 'what is out is drawn, the rest a debt');
            self::assertCount($next === 'another change' ? 2 : 1, FakeProvider::$updated, 'sent once');
        });
    }

    /** @return iterable<string, array{string, string}> */
    public static function agentsChanges(): iterable
    {
        foreach (['a renewal', 'extra traffic'] as $what) {
            foreach (['its retry', 'another change'] as $next) {
                yield "{$what}: {$next}" => [$what, $next];
            }
        }
    }

    /** A sale too: its customer's client works on the panel, so it is theirs, and the agent is charged for it. */
    public function testASalesClientOnThePanelIsHandedOverThoughTheAgentsTrafficIsShort(): void
    {
        $bot = $this->agentBot(traffic: 30);
        CurrentBot::run($bot, function () use ($bot): void {
            $order = $this->agentsSale();
            FakeProvider::$unanswered = [$this->server->id => ['createClient']];
            FakeProvider::$onCall = fn(int $server, string $call) => $call === 'createClient' ? FakeProvider::$failing[$this->server->id] = ['findClient' => ConnectionFailure::Timeout] : null;
            $this->orders()->deliver($order);
            [FakeProvider::$unanswered, FakeProvider::$onCall, FakeProvider::$failing] = [[], null, []];
            self::assertSame([OrderStatus::Failed, 30 * self::GB], [$order->refresh()->status, $bot->trafficBalance()]);
            $made = FakeProvider::$created[0]['spec']->name;
            $this->traffic($bot, 10);

            $this->service(OrderActions::class)->retry($order);

            self::assertSame([OrderStatus::Fulfilled, null, $made], [$order->refresh()->status, $order->sending, $order->subscription?->remote_name], (string) $order->notes);
            self::assertSame([-20 * self::GB, 1, []], [$bot->trafficBalance(), count(FakeProvider::$created), FakeProvider::$deleted], 'drawn once, the rest a debt');
        });
    }

    /** …but one whose client is not there waits for the traffic, and nothing is made of it. */
    public function testASaleThePanelNeverGotIsRefusedWhileTheAgentsTrafficIsShort(): void
    {
        $bot = $this->agentBot(traffic: 30);
        CurrentBot::run($bot, function () use ($bot): void {
            $order = $this->agentsSale();
            FakeProvider::$failing[$this->server->id] = ['createClient' => ConnectionFailure::Timeout];
            $this->orders()->deliver($order);
            FakeProvider::$failing = [];
            $this->traffic($bot, 10);

            $this->service(OrderActions::class)->retry($order->refresh());

            self::assertSame([OrderStatus::Failed, 10 * self::GB, []], [$order->refresh()->status, $bot->trafficBalance(), FakeProvider::$created], (string) $order->notes);
        });
    }

    /** One the panel does not hold still waits for the agent's traffic. */
    public function testWhatThePanelNeverGotIsRefusedWhileTheAgentsTrafficIsShort(): void
    {
        $bot = $this->agentBot(traffic: 30);
        CurrentBot::run($bot, function () use ($bot): void {
            $sara = $this->customer(['telegram_id' => 4242, 'username' => 'sara']);
            $service = $this->mirrored($this->subscription($sara, $this->plan(['traffic_gb' => 30], $this->server), $this->server, 'sara_1'));
            $order = $this->paidFor($this->orders()->openExtra($sara, $service, ExtraKind::Traffic, 30, '50000'));
            $this->dies($order, afterPanel: false);
            $this->service(TrafficPool::class)->giveBack($order, $bot);
            $this->traffic($bot, 10);

            $this->service(OrderActions::class)->resume($order->refresh());

            self::assertSame([OrderStatus::Failed, 10 * self::GB, []], [$order->refresh()->status, $bot->trafficBalance(), FakeProvider::$updated]);
        });
    }

    /**
     * A process asleep past every limit, its order and the service taken over meanwhile: it writes nothing over what the
     * other is sending, and the order is not its to fail.
     */
    #[DataProvider('extras')]
    public function testAProcessOvertakenLeavesTheChangeToTheOther(ExtraKind $kind, int $quantity): void
    {
        $order = $this->paid($kind, $quantity);
        FakeProvider::$onCall = function (int $server, string $call) use ($order): void {
            FakeProvider::$onCall = null;
            self::assertSame('findClient', $call);
            Carbon::setTestNow(now()->addHour());
            Order::query()->whereKey($order->id)->toBase()->update(['updated_at' => now(), 'sending' => '{"theirs":true}']);
            Subscription::query()->whereKey($this->service->id)->toBase()->update([Lease::TOKEN => 'theirs', Lease::UNTIL => now()->addMinutes(10)]);
        };

        self::assertFalse($this->service(OrderService::class)->deliver($order), 'the order is the other\'s');

        self::assertSame([OrderStatus::Processing, null, ['theirs' => true]], [$order->refresh()->status, $order->notes, $order->sending]);
        self::assertSame([], FakeProvider::$updated);
    }

    /**
     * The customer's account is merged into an older one of theirs while the panel is asked: what was bought is the
     * account's that stays, its cashback with it, and nothing is made or added twice.
     */
    #[DataProvider('mergedMeanwhile')]
    public function testWhatIsDeliveredAsItsAccountIsMergedIsTheAccountsThatStays(string $what, string $during): void
    {
        $this->cashbackOn();
        $this->cashbackRule(10);
        $older = $this->webCustomer();
        $older->forceFill(['created_at' => now()->subYear()])->save();
        $order = match ($what) {
            'a purchase' => $this->purchase(),
            'a renewal' => $this->paidFor($this->orders()->createRenewal($this->ali, $this->service, $this->sold(), RenewalMethod::Extend)),
            default => $this->paid(ExtraKind::Traffic, 10),
        };
        $merged = false;
        $merge = function () use (&$merged, $older): void {
            if (!$merged) {
                $merged = true;
                $this->service(AccountMerger::class)->merge($this->ali, $older, 'admin');
            }
        };
        if ($during === 'the hold') {
            $this->db()->beforeExecuting(static fn(string $query) => str_starts_with($query, 'update ' . self::sqlTable('subscriptions')) && str_contains($query, 'lease_token') ? $merge() : null);
        } else {
            FakeProvider::$onCall = static fn(int $server, string $call) => $call === $during ? $merge() : null;
        }

        self::assertTrue($this->service(OrderService::class)->deliver($order));

        self::assertSame([true, OrderStatus::Fulfilled, $older->id], [$merged, $order->refresh()->status, $order->user_id], (string) $order->notes);
        self::assertSame($older->id, $order->subscription?->user_id);
        self::assertSame([$what === 'a purchase' ? 1 : 0, []], [count(FakeProvider::$created), FakeProvider::$deleted]);
        self::assertSame($what === 'an extra', $older->refresh()->balance() === '0.00', 'and what it earns: cashback, but for an extra');
        if ($what === 'a purchase') {
            self::assertSame($this->service(ClientNaming::class)->comment($older), FakeProvider::lastUpdate((string) $order->subscription->remote_name)->comment, 'its client names them');
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function mergedMeanwhile(): iterable
    {
        yield 'a purchase, as its client is made' => ['a purchase', 'createClient'];
        foreach (['a renewal', 'an extra'] as $what) {
            foreach (['the hold', 'findClient', 'updateClient'] as $during) {
                yield "{$what}: {$during}" => [$what, $during];
            }
        }
    }

    /** Support's change, asleep past its hold: what another process is sending is not marked as passed over. */
    public function testAChangeThatLostTheServiceMarksNoneOfItsOrdersPassed(): void
    {
        $lost = $this->paid(ExtraKind::Traffic, 10);
        $this->dies($lost, afterPanel: false);
        FakeProvider::$onCall = function (): void {
            FakeProvider::$onCall = null;
            Carbon::setTestNow(now()->addHour());
            Subscription::query()->whereKey($this->service->id)->toBase()->update([Lease::TOKEN => 'theirs', Lease::UNTIL => now()->addMinutes(10)]);
        };

        try {
            $this->service(ProvisioningService::class)->grant($this->service, 0, self::GB);
            self::fail('Given to a service another change holds.');
        } catch (ServiceBusyException) {
            self::assertArrayNotHasKey('passed', $lost->refresh()->sending ?? []);
        }
    }

    public function testAPurchasesRefundWhoseProcessDiedAfterThePanelDeletedItsClientIsFinishedByTheNext(): void
    {
        $order = $this->purchase();
        $this->service(OrderService::class)->deliver($order);
        $name = $order->refresh()->subscription->remote_name ?? self::fail('nothing delivered');

        $this->dyingAt('delete from ' . self::sqlTable('subscriptions'), fn() => $this->refund($order));
        self::assertArrayNotHasKey($name, FakeProvider::$clients[$this->server->id], 'off the panel');
        self::assertSame([OrderStatus::Fulfilled, '0.00', true], [$order->refresh()->status, $this->ali->balance(), $order->subscription()->exists()], 'nothing recorded, no money back');

        $this->refund($order);

        self::assertSame([OrderStatus::Refunded, $order->amount, false], [$order->refresh()->status, $this->ali->balance(), $order->subscription()->exists()], 'the row gone, the money given once');
    }

    /**
     * Every order that makes a client on a panel, and how it is opened and paid — its delivery begins with it.
     *
     * @return iterable<string, array{\Closure(self): mixed}>
     */
    public static function sales(): iterable
    {
        $pay = static fn(self $test, Order $order) => $test->service(PaymentService::class)->createForOrder($order, $test->walletMethod());
        yield 'a purchase of a plan' => [static fn(self $test) => $pay($test, $test->orders()->openPurchase($test->ali, $test->sold(), $test->server))];
        yield 'a name the customer typed' => [static fn(self $test) => $pay($test, $test->orders()->openPurchase($test->ali, $test->sold(), $test->server, clientName: 'my_own'))];
        yield 'a service the customer built' => [static fn(self $test) => $pay($test, $test->orders()->openCustomPurchase($test->ali, 50, 30, $test->server, quote: new Quote('50000.00', OrderPricing::Regular)))];
        yield 'a free service of a gift' => [static fn(self $test) => $test->service(Rewards::class)->settleFree($test->orders()->openGift($test->ali, $test->sold(), $test->server))];
        yield 'an order support made' => [static fn(self $test) => $test->service(ManualOrders::class)->make($test->ali, $test->panelActor(), ['plan_id' => $test->sold()->id, 'server_id' => $test->server->id, 'payment' => 'free'], 'manual-1')];
        yield 'paid as it is used' => [static fn(self $test) => $pay($test, $test->orders()->openPurchase($test->ali, $test->usagePlan($test->server), $test->server))];
    }

    /** @param \Closure(self): mixed $sell */
    #[DataProvider('sales')]
    public function testASaleWhoseProcessDiedAfterThePanelMadeItsClientIsThatClient(\Closure $sell): void
    {
        $order = $this->sellsAndDies($sell);
        $made = FakeProvider::$created[0]['spec']->name;
        self::assertArrayHasKey($made, FakeProvider::$clients[$this->server->id], 'the panel has it');
        $balance = $this->ali->balance();

        self::assertTrue($this->service(OrderActions::class)->resume($order->refresh()));

        self::assertSame([OrderStatus::Fulfilled, null], [$order->refresh()->status, $order->sending], (string) $order->notes);
        $service = Subscription::query()->whereKeyNot($this->service->id)->sole();
        self::assertSame([$made, $order->id], [$service->remote_name, Order::query()->where('subscription_id', $service->id)->sole()->id]);
        self::assertSame([1, ['ali_1', $made], []], [count(FakeProvider::$created), array_keys(FakeProvider::$clients[$this->server->id]), FakeProvider::$deleted], 'nothing made again, none left over');
        self::assertSame([$order->plan_id, $order->package()?->bytes, $order->package()?->hours], [$service->plan_id, $order->delivered_bytes, $order->delivered_hours]);
        self::assertSame($balance, $this->ali->balance());
    }

    /** @param \Closure(self): mixed $sell */
    #[DataProvider('sales')]
    public function testASaleWhoseProcessDiedBeforeThePanelGotItIsMadeOnceUnderTheSameName(\Closure $sell): void
    {
        $order = $this->sellsAndDies($sell, afterPanel: false);
        self::assertSame([], FakeProvider::$created);
        $name = $order->refresh()->sending['client']['name'] ?? self::fail('nothing was kept');

        self::assertTrue($this->service(OrderActions::class)->resume($order));

        self::assertSame([OrderStatus::Fulfilled, null, $name], [$order->refresh()->status, $order->sending, $order->subscription?->remote_name], (string) $order->notes);
        self::assertCount(1, FakeProvider::$created);
    }

    public function testASaleWhosePanelCannotBeAskedWaitsNamingItsClientAndTheRetryHandsItOver(): void
    {
        $this->reportGroup();
        $order = $this->sellsAndDies(self::purchases());
        $made = FakeProvider::$created[0]['spec']->name;
        FakeProvider::$failing[$this->server->id] = ['findClient' => ConnectionFailure::Refused];

        $this->service(OrderActions::class)->resume($order->refresh());
        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        self::assertStringContainsString(ProviderErrorPresenter::leftClient($made, retried: true), (string) $order->diagnosis);
        self::assertStringNotContainsString($made, (string) $order->notes, 'the owner\'s alone');
        $this->service(OrderActions::class)->retry($order);
        self::assertCount(1, FakeProvider::$created, 'nothing made while nobody can say');
        self::assertSame(1, ReportMessage::query()->where('text', 'like', "%مانده باشد%{$made}%")->count(), 'told once');

        FakeProvider::$failing = [];
        $this->service(OrderActions::class)->retry($order->refresh());
        self::assertSame([OrderStatus::Fulfilled, $made, null], [$order->refresh()->status, $order->subscription?->remote_name, $order->diagnosis]);
        self::assertCount(1, FakeProvider::$created);
    }

    /** A retry whose copy of the order is from before the last try: the client that one may have made is still looked for. */
    public function testARetryFromAnOlderCopyOfTheOrderFindsTheClientMadeSince(): void
    {
        $order = $this->sellsAndDies(self::purchases());
        $sending = Order::query()->whereKey($order->id)->toBase()->value('sending');
        Order::query()->whereKey($order->id)->toBase()->update(['status' => OrderStatus::Failed->value, 'sending' => null]);
        $older = Order::query()->findOrFail($order->id);
        Order::query()->whereKey($order->id)->toBase()->update(['sending' => $sending]);

        $this->service(OrderActions::class)->retry($older);

        self::assertSame([OrderStatus::Fulfilled, 1], [$order->refresh()->status, count(FakeProvider::$created)], 'made once');
    }

    /** The look says what the panel had then: the plan sold may be another by now, its server closed for sale. */
    public function testASaleFoundOnItsPanelIsHandedOverAsItWasSold(): void
    {
        $order = $this->sellsAndDies(self::purchases());
        $order->refresh()->plan?->forceFill(['traffic_gb' => 80, 'duration_hours' => 48])->save();
        $this->server->forceFill(['capacity' => 0])->save();

        $this->service(OrderActions::class)->resume($order->refresh());

        self::assertSame([OrderStatus::Fulfilled, 30 * self::GB, 720], [$order->refresh()->status, $order->delivered_bytes, $order->delivered_hours], (string) $order->notes);
        self::assertSame([30 * self::GB, 720], [$order->subscription?->traffic_limit_bytes, $order->subscription?->duration_hours]);
    }

    public function testAnotherClientByTheNameIsNeitherSoldNorDeletedAndTheOwnerIsTold(): void
    {
        $this->reportGroup();
        $order = $this->sellsAndDies(self::purchases(), afterPanel: false);
        $name = $order->refresh()->sending['client']['name'];
        FakeProvider::put($this->server, new ClientInfo($name, true, downloadBytes: self::GB, totalBytes: 30 * self::GB, subscriptionUrl: 'https://fake.test/sub/by-hand'));

        $this->service(OrderActions::class)->resume($order);

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertNotSame($name, $order->subscription?->remote_name);
        self::assertSame([], FakeProvider::$deleted);
        self::assertSame(ProviderErrorPresenter::leftClient($name), $order->diagnosis);
        self::assertSame(1, ReportMessage::query()->where('text', 'like', "%مانده باشد%{$name}%")->count());
    }

    public function testAClientAServiceOfTheShopHasIsNotHandedOverTwice(): void
    {
        $order = $this->sellsAndDies(self::purchases());
        $made = FakeProvider::$created[0]['spec']->name;
        $this->subscription($this->customer(['telegram_id' => 77]), $this->sold(), $this->server, $made);

        $this->service(OrderActions::class)->resume($order->refresh());

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertNotSame($made, $order->subscription?->remote_name);
        self::assertArrayHasKey($made, FakeProvider::$clients[$this->server->id], 'the other customer\'s stays');
    }

    /** A process only slow, not dead: the one that took its order over handed the client over, so it must not delete it. */
    public function testAProcessOvertakenLeavesTheClientTheOtherHandedOver(): void
    {
        $this->server->forceFill(['meta' => ['delivery' => Delivery::Both->value]])->save();
        $order = $this->purchase();
        $overtaken = false;
        FakeProvider::$onCall = function (int $server, string $call) use (&$overtaken, $order): void {
            if ($call === 'configsOf' && !$overtaken) {
                $overtaken = true;
                $this->leftProcessing($order);
                self::assertTrue($this->service(OrderActions::class)->resume(Order::query()->findOrFail($order->id)));
            }
        };

        self::assertFalse($this->service(OrderService::class)->deliver($order), 'the order is the other\'s');

        self::assertTrue($overtaken);
        self::assertSame([OrderStatus::Fulfilled, 1, []], [$order->refresh()->status, count(FakeProvider::$created), FakeProvider::$deleted]);
        self::assertArrayHasKey((string) $order->subscription?->remote_name, FakeProvider::$clients[$this->server->id]);
    }

    /**
     * The other way round: the process whose order was taken over was only slow, and records its sale as the one that took it
     * is about to look for the client. That one makes no second client, and writes nothing on an order that is delivered.
     */
    public function testAProcessThatOvertookASlowOneMakesNoSecondClient(): void
    {
        $order = $this->sellsAndDies(self::purchases());
        $made = FakeProvider::$created[0]['spec']->name;
        $recorded = false;
        $this->db()->beforeExecuting(function (string $query) use (&$recorded, $order, $made): void {
            if (!$recorded && preg_match('/exists.*remote_name/', $query) === 1) {
                $recorded = true;
                $service = $this->subscription($this->ali, $this->sold(), $this->server, $made);
                Order::query()->whereKey($order->id)->toBase()->update(['status' => OrderStatus::Fulfilled->value, 'subscription_id' => $service->id, 'sending' => null]);
            }
        });

        self::assertFalse($this->service(OrderActions::class)->resume($order->refresh()), 'the order was the slow one\'s to fulfil');

        self::assertSame([true, 1, []], [$recorded, count(FakeProvider::$created), FakeProvider::$deleted]);
        self::assertSame([OrderStatus::Fulfilled, null, $made], [$order->refresh()->status, $order->sending, $order->subscription?->remote_name]);
    }

    /** @return \Closure(self): mixed */
    private static function purchases(): \Closure
    {
        return [...self::sales()]['a purchase of a plan'][0];
    }

    /**
     * An order opened and paid by a process that dies as its client is asked of the panel: once the panel made it, before
     * the shop records it — or takes it back — or before the panel gets it. Left processing, long enough to be taken over.
     *
     * @param \Closure(self): mixed $sell
     */
    private function sellsAndDies(\Closure $sell, bool $afterPanel = true): Order
    {
        $this->wallet($this->ali, '500000');
        $died = false;
        $die = static function () use (&$died): never {
            $died = true;
            throw new \RuntimeException('the process died');
        };
        $insert = 'insert into ' . self::sqlTable('subscriptions');
        $this->db()->beforeExecuting(static function (string $query) use ($afterPanel, &$died, $insert, $die): void {
            if ($afterPanel && !$died && str_starts_with($query, $insert)) {
                $die();
            }
        });
        // Nor does a process that died take the client back.
        FakeProvider::$onCall = static fn(int $server, string $call) => $call === ($afterPanel ? 'deleteClient' : 'createClient') ? $die() : null;
        try {
            $sell($this);
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        }
        self::assertTrue($died, 'Nothing was cut short.');
        FakeProvider::$onCall = null;
        $order = Order::query()->latest('id')->firstOrFail();
        $this->leftProcessing($order);

        return $order;
    }

    private function orders(): OrderService
    {
        return $this->service(OrderService::class);
    }

    /** The plan of the service there is. */
    private function sold(): Plan
    {
        return $this->service->plan ?? self::fail('no plan');
    }

    /** A purchase of the service's plan, paid and not delivered yet. */
    private function purchase(): Order
    {
        $order = $this->purchaseOrder($this->ali, $this->service->plan ?? self::fail('no plan'), $this->server, ['status' => OrderStatus::Paid]);
        $this->cardPayment($order, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);

        return $order->refresh();
    }

    /**
     * `$work` cut short at the first statement that begins with `$sql`: nothing of its transaction is kept.
     *
     * @param \Closure(): mixed $work
     */
    private function dyingAt(string $sql, \Closure $work): void
    {
        $armed = true;
        $this->db()->beforeExecuting(static function (string $query) use (&$armed, $sql): void {
            if ($armed && str_starts_with($query, $sql)) {
                $armed = false;
                throw new \RuntimeException('the process died');
            }
        });
        try {
            $work();
            self::fail('Nothing was cut short.');
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        }
    }

    /** An extra of the service, paid and not delivered yet. */
    private function paid(ExtraKind $kind, int $quantity): Order
    {
        return $this->paidFor($this->service(OrderService::class)->openExtra($this->ali, $this->service->refresh(), $kind, $quantity, '50000'));
    }

    /** Ten gigabytes bought and paid, their delivery failed: nothing of them on the panel. */
    private function lostExtra(): Order
    {
        $lost = $this->paid(ExtraKind::Traffic, 10);
        FakeProvider::$failing[$this->server->id] = ['updateClient' => ConnectionFailure::Timeout];
        $this->orders()->deliver($lost);
        FakeProvider::$failing = [];
        self::assertSame([OrderStatus::Failed, 30 * self::GB], [$lost->refresh()->status, $this->client()[0]]);

        return $lost;
    }

    /** `$work` done, once, by whoever holds the service as the next to ask for it does: that one waits for it. */
    private function meanwhile(\Closure $work): void
    {
        $done = false;
        $this->db()->beforeExecuting(static function (string $query) use (&$done, $work): void {
            if (!$done && str_starts_with($query, 'update ' . self::sqlTable('subscriptions')) && str_contains($query, 'lease_token')) {
                $done = true;
                $work();
            }
        });
    }

    /** A sale of 30 GB in the agent's shop, paid and not delivered yet. */
    private function agentsSale(): Order
    {
        $sara = $this->customer(['telegram_id' => 4242, 'username' => 'sara']);

        return $this->paidFor($this->purchaseOrder($sara, $this->plan(['ip_limit' => 2, 'traffic_gb' => 30], $this->server), $this->server));
    }

    /** The order paid by card, its delivery not begun. */
    private function paidFor(Order $order): Order
    {
        $this->cardPayment($order, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $order->forceFill(['status' => OrderStatus::Paid])->save();

        return $order->refresh();
    }

    /** The service on 50 GB that never end, 40 of them used, and its renewal by a reset of its traffic: paid, not delivered yet. */
    private function trafficReset(): Order
    {
        $plan = $this->plan(['duration_hours' => 0, 'traffic_gb' => 50, 'ip_limit' => 2], $this->server);
        $this->service->forceFill(['plan_id' => $plan->id, 'traffic_limit_bytes' => 50 * self::GB, 'download_bytes' => 40 * self::GB, 'expires_at' => null, 'starts_at' => null, 'duration_hours' => 0])->save();
        $this->mirrored($this->service->refresh());

        return $this->paidFor($this->orders()->createRenewal($this->ali, $this->service, $plan, RenewalMethod::ResetTraffic));
    }

    /** What the client has used, by its panel. */
    private function used(): int
    {
        return FakeProvider::$clients[$this->server->id]['ali_1']->usedBytes();
    }

    private function refund(Order $order): void
    {
        $this->service(PaymentActions::class)->refund($order->refresh()->payments()->sole(), $this->panelActor(), null);
    }

    /** The order's delivery begun by a process that dies: left processing, for long enough to be taken over. */
    private function dies(Order $order, bool $afterPanel): void
    {
        $this->cut(fn() => $this->service(OrderService::class)->deliver($order), $afterPanel);
        $this->leftProcessing($order);
    }

    /** The order as a process that died on it leaves it, long enough ago to be taken over. */
    private function leftProcessing(Order $order): void
    {
        Order::query()->whereKey($order->id)->toBase()->update(['status' => OrderStatus::Processing->value, 'notes' => null, 'updated_at' => now()->subHours(2)]);
    }

    /**
     * `$work` cut short as its change goes to the panel: before the panel gets it, or once it took it (`$afterPanel`),
     * before the shop records anything of it.
     *
     * @param \Closure(): mixed $work
     */
    private function cut(\Closure $work, bool $afterPanel): void
    {
        $sent = count(FakeProvider::$updated);
        $armed = true;
        if ($afterPanel) {
            $this->db()->beforeExecuting(static function (string $query) use (&$armed, $sent): void {
                if ($armed && count(FakeProvider::$updated) > $sent && str_starts_with($query, 'update') && str_contains($query, 'last_synced_at')) {
                    $armed = false;
                    throw new \RuntimeException('the process died');
                }
            });
        } else {
            FakeProvider::$onCall = static function (int $server, string $call) use (&$armed): void {
                if ($armed && $call === 'updateClient') {
                    $armed = false;
                    throw new \RuntimeException('the process died');
                }
            };
        }
        try {
            $work();
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        } finally {
            FakeProvider::$onCall = null;
        }
        self::assertFalse($armed, 'Nothing was cut short.');
    }

    /** @return array{int, string|null, int} The client on its panel: its quota, its deadline, its devices */
    private function client(): array
    {
        $client = FakeProvider::$clients[$this->server->id]['ali_1'];

        return [$client->totalBytes, $client->expiry->deadline()?->format('Y-m-d H:i:s'), (int) $client->ipLimit];
    }

    /** @return array{int, string|null, int} The same, as the shop's row has it */
    private function row(): array
    {
        $this->service->refresh();

        return [$this->service->traffic_limit_bytes, $this->service->expires_at?->format('Y-m-d H:i:s'), $this->service->ip_limit];
    }
}

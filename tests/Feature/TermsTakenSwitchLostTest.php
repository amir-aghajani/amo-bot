<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\DTO\GiftFor;
use App\Modules\Subscriptions\DTO\KeptGift;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\GiftUnsureException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Subscriptions\Services\KeptGifts;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\RefundedDeliveries;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * A panel that takes the terms of a renewal or an extra, leaves the client switched off and answers with a failure
 * (wg-easy's WireGuard not told, a Marzneshin user off its nodes): the order's retry sends the same terms again, switched
 * on, and never works them out on top of themselves (ProvisioningService::landKept()); another change of the service that
 * comes first lands them before its own (settle()); a refund waits for the retry (RefundedDeliveries::undelivered()), and
 * a rescue to another server has a person look first. A gift is sent again as an order's is. A change a panel took whole,
 * or never got, is PanelWritesOnceTest's.
 */
final class TermsTakenSwitchLostTest extends DatabaseTestCase
{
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
        $this->service = $this->mirrored($this->subscription($this->ali, $this->plan(['ip_limit' => 2, 'traffic_gb' => 30], $this->server), $this->server, 'ali_1', ['ip_limit' => 2]));
    }

    /** @return iterable<string, array{string, bool, array{int, string|null, int|null}}> The service, whether its panel starts a term at the first connection, and the client with the renewal once */
    public static function renewals(): iterable
    {
        yield 'its time over' => ['time', true, [30 * self::GB, null, 30 * 86400]];
        yield 'its time over, on a panel that starts the term at once' => ['time', false, [30 * self::GB, '2026-11-09 12:30:00', null]];
        yield 'its traffic used up' => ['traffic', true, [60 * self::GB, '2026-12-09 12:00:00', null]];
        yield 'running still' => ['none', true, [60 * self::GB, '2026-12-09 12:00:00', null]];
    }

    /** @param array{int, string|null, int|null} $once */
    #[DataProvider('renewals')]
    public function testARenewalIsSentAgainAsItWasAndDeliveredOnce(string $ended, bool $defers, array $once): void
    {
        FakeProvider::$defersClock = $defers;
        $this->ends($ended);
        $order = $this->renewal();

        $this->leavesOff();
        $this->service(OrderService::class)->deliver($order);
        self::assertSame([OrderStatus::Failed, false], [$order->refresh()->status, $this->isOn()], 'the terms taken, the client off');
        $resets = FakeProvider::$trafficReset;

        $this->repaired();
        Carbon::setTestNow(now()->addMinutes(30));
        $this->service(OrderActions::class)->retry($order);

        $this->deliveredOnce($order, $once);
        self::assertCount(2, FakeProvider::$updated);
        self::assertSame($resets, FakeProvider::$trafficReset, 'its counters not reset again');
    }

    /** Each try while the panel is broken sends the same, whatever it answers: a timeout, a 500, a refusal, no connection. */
    #[TestWith(['left off again'])]
    #[TestWith(['refused'])]
    #[TestWith(['not reached'])]
    public function testATryThatFailsAgainLeavesWhatTheOrderKeptAndTheNextDeliversItOnce(string $again): void
    {
        $this->ends('time');
        $order = $this->renewal();
        $this->leavesOff();
        $this->service(OrderService::class)->deliver($order);
        $kept = $order->refresh()->sending;
        self::assertIsArray($kept);

        if ($again !== 'left off again') {
            $this->repaired();
            FakeProvider::$refusing = $again === 'refused' ? [$this->server->id => ['updateClient']] : [];
            FakeProvider::$failing = $again === 'not reached' ? [$this->server->id => ['updateClient' => ConnectionFailure::Refused]] : [];
        }
        Carbon::setTestNow(now()->addMinutes(30));
        $this->service(OrderActions::class)->retry($order);
        self::assertSame([OrderStatus::Failed, false], [$order->refresh()->status, $this->isOn()]);
        self::assertSame($kept, $order->sending, 'nothing of it changed, no mark put on it');

        $this->repaired();
        FakeProvider::$refusing = FakeProvider::$failing = [];
        Carbon::setTestNow(now()->addMinutes(30));
        $this->service(OrderActions::class)->retry($order);

        $this->deliveredOnce($order, [30 * self::GB, null, 30 * 86400]);
        self::assertCount($again === 'left off again' ? 3 : 2, FakeProvider::$updated);
    }

    /** @return iterable<string, array{string, ExtraKind, int, array{int, string|null, int|null}}> What had ended the service, what is bought, and the client with it once */
    public static function extras(): iterable
    {
        yield 'days on a service whose time is over' => ['time', ExtraKind::Time, 7, [30 * self::GB, null, 7 * 86400]];
        yield 'traffic on a used-up service' => ['traffic', ExtraKind::Traffic, 10, [40 * self::GB, '2026-11-09 12:00:00', null]];
    }

    /** @param array{int, string|null, int|null} $once */
    #[DataProvider('extras')]
    public function testAnExtraIsSentAgainAsItWasAndTheServiceRuns(string $ended, ExtraKind $kind, int $quantity, array $once): void
    {
        $this->ends($ended);
        $order = $this->extra($kind, $quantity);
        $this->leavesOff();
        $this->service(OrderService::class)->deliver($order);
        $kept = $order->refresh()->sending;
        $this->service(OrderActions::class)->retry($order);
        self::assertSame([OrderStatus::Failed, false, $kept], [$order->refresh()->status, $this->isOn(), $order->sending], 'broken still: not called delivered with its client off');

        $this->repaired();
        $this->service(OrderActions::class)->retry($order);

        $this->deliveredOnce($order, $once);
        self::assertCount(3, FakeProvider::$updated);
    }

    /** Support switched the service off since: what the panel has of an extra is recorded, and no retry switches it on. */
    public function testAnExtrasRetryNeverSwitchesOnAServiceSupportSwitchedOff(): void
    {
        $this->ends('traffic');
        $order = $this->extra(ExtraKind::Traffic, 10);
        $this->leavesOff();
        $this->service(OrderService::class)->deliver($order);
        $this->repaired();
        $this->service->refresh()->forceFill(['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()])->save();

        $this->service(OrderActions::class)->retry($order->refresh());

        self::assertSame([OrderStatus::Fulfilled, SubscriptionStatus::Disabled, false], [$order->refresh()->status, $this->service->refresh()->status, $this->isOn()]);
        self::assertCount(1, FakeProvider::$updated, 'nothing sent');
        self::assertSame(40 * self::GB, $this->service->traffic_limit_bytes);
    }

    public function testARenewalOfAServiceSupportSwitchedOffIsRefusedAndNoPanelAsked(): void
    {
        $this->ends('time');
        $order = $this->renewal();
        $this->leavesOff();
        $this->service(OrderService::class)->deliver($order);
        $this->repaired();
        $kept = $order->refresh()->sending;
        $this->service->refresh()->forceFill(['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()])->save();
        $asked = [];
        FakeProvider::$onCall = static function (int $server, string $call) use (&$asked): void {
            $asked[] = $call;
        };

        $this->service(OrderActions::class)->retry($order);

        self::assertSame([OrderStatus::Failed, CustomerExtras::NOT_RUNNING, $kept], [$order->refresh()->status, $order->notes, $order->sending]);
        self::assertSame([[], false], [$asked, $this->isOn()]);
    }

    /** The terms never on the panel: worked out from what it says now — ten gigabytes support added there since included. */
    public function testARenewalThePanelDoesNotHoldIsStillWorkedOutAfresh(): void
    {
        $order = $this->renewal();
        FakeProvider::$failing = [$this->server->id => ['updateClient' => ConnectionFailure::Timeout]];
        $this->service(OrderService::class)->deliver($order);
        self::assertSame([OrderStatus::Failed, []], [$order->refresh()->status, FakeProvider::$updated]);
        FakeProvider::$failing = [];
        $this->put(['totalBytes' => 40 * self::GB, 'enabled' => false]);

        $this->service(OrderActions::class)->retry($order);

        $this->assertDelivered($order, [70 * self::GB, '2026-12-09 12:00:00', null]);
        self::assertCount(1, FakeProvider::$updated);
    }

    /** The panel took all of it, its client on — or off by itself, the renewed traffic used since —: recorded, no write. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testARenewalThePanelHoldsIsRecordedWithNoWrite(bool $usedSince): void
    {
        $order = $this->renewal();
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];
        FakeProvider::$onCall = fn(int $server, string $call) => $call === 'updateClient' ? FakeProvider::$failing[$this->server->id] = ['findClient' => ConnectionFailure::Timeout] : null;
        $this->service(OrderService::class)->deliver($order);
        $this->repaired();
        FakeProvider::$failing = [];
        self::assertSame([OrderStatus::Failed, true], [$order->refresh()->status, $this->isOn()]);
        if ($usedSince) {
            $this->put(['downloadBytes' => 60 * self::GB, 'enabled' => false]);
        }

        $this->service(OrderActions::class)->retry($order);

        self::assertSame([OrderStatus::Fulfilled, null, 60 * self::GB], [$order->refresh()->status, $order->sending, $this->service->refresh()->traffic_limit_bytes]);
        self::assertSame($usedSince ? SubscriptionStatus::Expired : SubscriptionStatus::Active, $this->service->status);
        self::assertCount(1, FakeProvider::$updated, 'the panel not asked for it again');
    }

    /** In an agent's shop: what the panel has of it is drawn from the agent's traffic however little is left, and finished. */
    public function testItIsFinishedThoughTheAgentsTrafficIsShort(): void
    {
        $bot = $this->agentBot(traffic: 30);
        CurrentBot::run($bot, function () use ($bot): void {
            $this->server = $this->sellingServer('Paris');
            $this->ali = $this->customer(['telegram_id' => 4242, 'username' => 'sara']);
            $this->service = $this->mirrored($this->subscription($this->ali, $this->plan(['ip_limit' => 2, 'traffic_gb' => 30], $this->server), $this->server, 'ali_1', ['ip_limit' => 2]));
            $order = $this->renewal();
            $this->leavesOff();
            $this->service(OrderService::class)->deliver($order);
            self::assertSame([OrderStatus::Failed, 30], [$order->refresh()->status, self::left($bot)]);
            $this->traffic($bot, 10);
            $this->repaired();

            $this->service(OrderActions::class)->retry($order);

            $this->deliveredOnce($order, [60 * self::GB, '2026-12-09 12:00:00', null]);
            self::assertSame(-20, self::left($bot), 'what is out is drawn, the rest a debt');
        });
    }

    // --- another change of the service before the retry (ProvisioningService::settle()) ---

    /** @return iterable<string, array{string}> */
    public static function earlier(): iterable
    {
        yield 'a renewal left off' => ['renewal'];
        yield 'an extra left off' => ['extra'];
    }

    /** The grant finds the earlier order's terms there: they are landed first, its day goes on top, each once. */
    #[DataProvider('earlier')]
    public function testAGrantLandsTheEarlierOrderFirst(string $earlier): void
    {
        $order = $this->leftOff($earlier);

        $this->grantADay();

        $with = $earlier === 'renewal' ? [60 * self::GB, '2026-12-10 12:00:00', null] : [40 * self::GB, '2026-11-10 12:00:00', null];
        $this->assertDelivered($order, $with);
        self::assertCount(3, FakeProvider::$updated, 'the order, itself again, the day');
        self::assertCount(1, $this->telegram()->sentTo((int) $this->ali->telegram_id), 'its customer told, as a retry tells them');
    }

    public function testAnExtraLandsTheEarlierRenewalFirst(): void
    {
        $order = $this->leftOff('renewal');
        $extra = $this->extra(ExtraKind::Traffic, 10);

        $this->service(OrderService::class)->deliver($extra);

        $this->assertDelivered($order, [70 * self::GB, '2026-12-09 12:00:00', null]);
        self::assertSame(OrderStatus::Fulfilled, $extra->refresh()->status, (string) $extra->notes);
    }

    /** Of a service that had ended, the earlier renewal is the period in use: the second goes on top of it. */
    public function testASecondRenewalLandsTheEarlierOneFirst(): void
    {
        $this->ends('time');
        $order = $this->leftOff('renewal');
        $renewal = $this->renewal();

        $this->service(OrderService::class)->deliver($renewal);

        $this->assertDelivered($order, [60 * self::GB, null, 60 * 86400]);
        self::assertSame(OrderStatus::Fulfilled, $renewal->refresh()->status, (string) $renewal->notes);
    }

    /** Of a running one it is ahead, and the second's checkout never showed it: that payment lands in the wallet, as ever. */
    public function testASecondRenewalThatNeverSawTheEarlierOneLandsInTheWallet(): void
    {
        $order = $this->leftOff('renewal');
        $renewal = $this->renewal();

        $this->service(OrderService::class)->deliver($renewal);

        $this->deliveredOnce($order, [60 * self::GB, '2026-12-09 12:00:00', null]);
        self::assertSame([OrderStatus::Cancelled, $renewal->amount], [$renewal->refresh()->status, $this->ali->refresh()->balance()]);
    }

    public function testAMoveCarriesTheEarlierRenewalOnce(): void
    {
        $order = $this->leftOff('renewal');
        $target = $this->sellingServer('Paris');

        $this->provisioning()->move($this->service->refresh(), $target, leavePrevious: false);

        self::assertSame([OrderStatus::Fulfilled, null, $target->id], [$order->refresh()->status, $order->sending, $this->service->refresh()->server_id]);
        $client = FakeProvider::$clients[$target->id][$this->service->remote_name];
        self::assertSame([60 * self::GB, '2026-12-09 12:00:00', true], [$client->totalBytes, $client->expiry->deadline()?->format('Y-m-d H:i:s'), $client->enabled]);
    }

    /** A refund of an extra bought before takes its own alone: the renewal is landed, then ten gigabytes go. */
    public function testATakeBackLandsTheEarlierRenewalFirst(): void
    {
        $extra = $this->extra(ExtraKind::Traffic, 10);
        $this->service(OrderService::class)->deliver($extra);
        $order = $this->leftOff('renewal');

        self::assertTrue($this->provisioning()->undo($extra->refresh(), $this->service->refresh()));

        $this->assertDelivered($order, [60 * self::GB, '2026-12-09 12:00:00', null]);
        self::assertNotNull($extra->refresh()->taken_back_at);
    }

    public function testAQueuedPeriodBeginsWithTheEarlierExtraOnce(): void
    {
        $this->service->forceFill(['period_ends_at' => now()->addDays(5), 'next_period_bytes' => 20 * self::GB])->save();
        $order = $this->leftOff('extra');
        Carbon::setTestNow(now()->addDays(6));

        $this->provisioning()->startNextPeriod($this->service->refresh());

        self::assertSame([OrderStatus::Fulfilled, null, null, true], [$order->refresh()->status, $order->sending, $this->service->refresh()->period_ends_at, $this->isOn()]);
        self::assertSame([30 * self::GB, 30 * self::GB], [$this->client()->totalBytes, $this->service->traffic_limit_bytes], 'the 20 queued and the 10 bought, once');
    }

    // --- a term that went by while the client was off ---

    /** @return iterable<string, array{bool, int}> Whether a renewal of two hours or one extra day, and the hours until the retry */
    public static function lapses(): iterable
    {
        yield 'an extra day' => [false, 26];
        yield 'an hourly renewal' => [true, 3];
    }

    /** Its panel starts a term as it is given: gone by with the client off, it was never the customer's to use. */
    #[DataProvider('lapses')]
    public function testATermThatWentByWithTheClientOffIsGivenByTheRetry(bool $renewal, int $hours): void
    {
        [$order, $term] = $this->lapsing($renewal);
        Carbon::setTestNow(now()->addHours($hours));

        $this->service(OrderActions::class)->retry($order);

        $this->assertDelivered($order, [30 * self::GB, now()->addHours($term)->format('Y-m-d H:i:s'), null]);
        self::assertCount(2, FakeProvider::$updated);
    }

    /** The answer lost, the client was on: a term its customer used until it went by is recorded, never given again. */
    public function testATermThatWentByInUseIsRecordedWithNothingSent(): void
    {
        [$order] = $this->lapsing(renewal: false);
        $this->put(['downloadBytes' => $this->client()->downloadBytes + 1]);
        Carbon::setTestNow(now()->addHours(26));

        $this->service(OrderActions::class)->retry($order);

        self::assertSame([OrderStatus::Fulfilled, null, SubscriptionStatus::Expired], [$order->refresh()->status, $order->sending, $this->service->refresh()->status]);
        self::assertCount(1, FakeProvider::$updated);
    }

    // --- the other ways a delivery comes back to it ---

    /** Its process died before it could say so: the scheduler finishes it as support's retry does. */
    public function testADeliveryWhoseProcessDiedWithTheClientLeftOffIsFinishedOnce(): void
    {
        $order = $this->leftOff('renewal');
        $order->forceFill(['status' => OrderStatus::Processing, 'notes' => null])->save();
        Carbon::setTestNow(now()->addMinutes(OrderService::STALE_PROCESSING_MINUTES));

        self::assertTrue($this->service(OrderActions::class)->resume($order->refresh()));

        $this->deliveredOnce($order, [60 * self::GB, '2026-12-09 12:00:00', null]);
        self::assertCount(2, FakeProvider::$updated);
    }

    public function testATryWhoseSecondSendingLandedUnrecordedIsRecordedByTheNextWithNoWrite(): void
    {
        $order = $this->leftOff('renewal');
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];
        FakeProvider::$onCall = fn(int $server, string $call) => $call === 'updateClient' ? FakeProvider::$failing[$this->server->id] = ['findClient' => ConnectionFailure::Timeout] : null;
        $this->service(OrderActions::class)->retry($order);
        $this->repaired();
        FakeProvider::$failing = [];
        self::assertSame([OrderStatus::Failed, true], [$order->refresh()->status, $this->isOn()]);

        $this->service(OrderActions::class)->retry($order);

        $this->deliveredOnce($order, [60 * self::GB, '2026-12-09 12:00:00', null]);
        self::assertCount(2, FakeProvider::$updated);
    }

    /** Of a service that never ends, its quota the same again, only the counters tell: reset once, the same terms sent again. */
    public function testATrafficResetThatChangesNoTermsIsMadeOnce(): void
    {
        $this->service->plan?->forceFill(['duration_hours' => 0])->save();
        $this->service->forceFill(['duration_hours' => 0, 'expires_at' => null, 'starts_at' => null, 'status' => SubscriptionStatus::Expired, 'ended_at' => now(), 'download_bytes' => 30 * self::GB])->save();
        $this->mirrored($this->service, enabled: false);
        $order = $this->renewal(RenewalMethod::ResetTraffic);
        $this->leavesOff();
        $this->service(OrderService::class)->deliver($order);
        $this->repaired();
        self::assertTrue($order->refresh()->sending['same'] ?? null);

        $this->service(OrderActions::class)->retry($order);

        $this->deliveredOnce($order, [30 * self::GB, null, null]);
        self::assertSame([['ali_1'], 0], [FakeProvider::$trafficReset, $this->client()->usedBytes()]);
    }

    /** @return iterable<string, array{RenewalMethod, array{int, string, null}}> */
    public static function resets(): iterable
    {
        // Ten gigabytes and ten days used of the period in use.
        yield 'its time started again' => [RenewalMethod::ResetTime, [60 * self::GB, '2026-11-19 12:00:00', null]];
        yield 'its traffic counted afresh' => [RenewalMethod::ResetTraffic, [30 * self::GB, '2026-12-09 12:00:00', null]];
    }

    /** @param array{int, string, null} $once */
    #[DataProvider('resets')]
    public function testARenewalThatStartsAPartAfreshIsDeliveredOnce(RenewalMethod $method, array $once): void
    {
        FakeProvider::$defersClock = false;
        Carbon::setTestNow(now()->addDays(10));
        $this->service->forceFill(['download_bytes' => 10 * self::GB])->save();
        $this->mirrored($this->service);
        $order = $this->renewal($method);
        $this->leavesOff();
        $this->service(OrderService::class)->deliver($order);
        $this->repaired();
        $resets = FakeProvider::$trafficReset;

        $this->service(OrderActions::class)->retry($order->refresh());

        $this->deliveredOnce($order, $once);
        self::assertCount(2, FakeProvider::$updated);
        self::assertSame($resets, FakeProvider::$trafficReset);
    }

    public function testDevicesBoughtAreAddedOnce(): void
    {
        $order = $this->extra(ExtraKind::Devices, 3);
        $this->leavesOff();
        $this->service(OrderService::class)->deliver($order);
        $this->repaired();

        $this->service(OrderActions::class)->retry($order->refresh());

        $this->deliveredOnce($order, [30 * self::GB, '2026-11-09 12:00:00', null]);
        self::assertSame([5, 5], [$this->client()->ipLimit, $this->service->ip_limit]);
    }

    /** Given a traffic limit since, the plan could not be delivered there now: what the panel has of it was sold before. */
    public function testARenewalThePanelHasIsFinishedThoughItsPlanCouldNotBeSoldThereNow(): void
    {
        FakeProvider::$capabilities = new Capabilities(inbounds: true, ipLimit: true, configs: true, switches: true, quota: false);
        $this->service->plan?->forceFill(['traffic_gb' => 0])->save();
        $this->service->forceFill(['traffic_limit_bytes' => 0])->save();
        $this->mirrored($this->service);
        $order = $this->leftOff('renewal');
        $this->service->plan?->forceFill(['traffic_gb' => 30])->save();

        $this->service(OrderActions::class)->retry(Order::query()->findOrFail($order->id));

        $this->deliveredOnce($order, [0, '2026-12-09 12:00:00', null]);
    }

    /** Another change lands it in an agent's shop as its retry would: the traffic drawn, whatever is left of it. */
    public function testAnotherChangeInAnAgentsShopLandsItAndDrawsItsTraffic(): void
    {
        $bot = $this->agentBot(traffic: 30);
        CurrentBot::run($bot, function () use ($bot): void {
            $this->server = $this->sellingServer('Paris');
            $this->ali = $this->customer(['telegram_id' => 4242, 'username' => 'sara']);
            $this->service = $this->mirrored($this->subscription($this->ali, $this->plan(['ip_limit' => 2, 'traffic_gb' => 30], $this->server), $this->server, 'ali_1', ['ip_limit' => 2]));
            $order = $this->leftOff('renewal');
            $this->traffic($bot, 10);

            $this->grantADay();

            $this->assertDelivered($order, [60 * self::GB, '2026-12-10 12:00:00', null]);
            self::assertSame(-20, self::left($bot));
        });
    }

    // --- a gift ---

    /** A present never costs its customer the service they had: the day the panel took is sent again as it was, switched on. */
    public function testAGiftThatLeftARunningServiceOffIsSentAgainAndGivenOnce(): void
    {
        $gift = $this->giftLeftOff();

        self::assertTrue($this->provisioning()->fateOf($this->service->refresh(), $gift));

        $client = $this->client();
        self::assertSame([true, '2026-11-10 12:00:00', 30 * self::GB], [$client->enabled, $client->expiry->deadline()?->format('Y-m-d H:i:s'), $client->totalBytes]);
        self::assertSame([SubscriptionStatus::Active, '2026-11-10 12:00:00'], [$this->service->refresh()->status, $this->service->expires_at?->format('Y-m-d H:i:s')]);
        self::assertCount(2, FakeProvider::$updated);
        self::assertEquals(FakeProvider::$updated[0], FakeProvider::$updated[1]);
        self::assertTrue($this->service(KeptGifts::class)->find($gift->service, $gift->kind, $gift->id)?->is('landed'), 'its giver counts it');
    }

    /** The panel failing it again, nobody can say yet: the gift stays as it was kept, for the next look. */
    public function testAGiftThatIsLeftOffAgainStaysKept(): void
    {
        $gift = $this->giftLeftOff();
        $this->leavesOff();

        $failure = null;
        try {
            $this->provisioning()->fateOf($this->service->refresh(), $gift);
        } catch (ProviderException $failure) {
        }

        self::assertNotNull($failure);
        self::assertEquals($gift, $this->service(KeptGifts::class)->find($gift->service, $gift->kind, $gift->id));
        $this->repaired();
        self::assertTrue($this->provisioning()->fateOf($this->service->refresh(), $gift));
        self::assertTrue($this->isOn());
    }

    /** Support's switch stands: the day is the service's, and nothing switches it on. */
    public function testAGiftToAServiceSupportSwitchedOffSinceIsRecordedWithNothingSent(): void
    {
        $gift = $this->giftLeftOff();
        $this->service->refresh()->forceFill(['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()])->save();

        self::assertTrue($this->provisioning()->fateOf($this->service, $gift));

        self::assertSame([false, SubscriptionStatus::Disabled, '2026-11-10 12:00:00'], [$this->isOn(), $this->service->refresh()->status, $this->service->expires_at?->format('Y-m-d H:i:s')]);
        self::assertCount(1, FakeProvider::$updated);
    }

    // --- a switch-off told as it was made ---

    /** Whatever breaks as the earlier order is recorded after it: the switch stands, and is not told as failed. */
    public function testASwitchOffThatWasMadeIsNotToldAsFailedWhenTheEarlierOrderCannotBeRecorded(): void
    {
        $order = $this->leftOff('extra');
        $off = false;
        FakeProvider::$onCall = static function (int $server, string $call) use (&$off): void {
            if ($call === 'setClientEnabled') {
                $off = true;
            } elseif ($off && $call === 'findClient') {
                throw new \RuntimeException('the shop breaks');
            }
        };

        self::assertTrue($this->provisioning()->setEnabled($this->service->refresh(), false));

        self::assertSame([SubscriptionStatus::Disabled, false, OrderStatus::Failed], [$this->service->refresh()->status, $this->isOn(), $order->refresh()->status]);
        self::assertNotNull($order->sending, 'its retry, or the next change, finds it');
    }

    // --- its refund ---

    /** @param 'renewal'|'extra' $what */
    #[DataProvider('earlier')]
    public function testAFailedOrderThePanelHoldsIsRefundedOnlyOnceItIsDelivered(string $what): void
    {
        $order = $this->leftOff($what);

        self::assertSame(RefundedDeliveries::HELD, $this->refundRefusal($order));
        self::assertSame([OrderStatus::Failed, '0.00'], [$order->refresh()->status, $this->ali->refresh()->balance()], 'nothing moved, nothing delivered');
        self::assertCount(1, FakeProvider::$updated);

        $this->service(OrderActions::class)->retry($order);
        self::assertNull($this->refundRefusal($order));

        self::assertSame([OrderStatus::Refunded, Money::normalize($order->amount)], [$order->refresh()->status, $this->ali->refresh()->balance()]);
        self::assertSame([30 * self::GB, '2026-11-09 12:00:00'], [$this->client()->totalBytes, $this->client()->expiry->deadline()?->format('Y-m-d H:i:s')], 'taken back');
    }

    /** Its retry is refused while the service is off, so the refund says the way that works — and it does. */
    public function testARenewalHeldOnAServiceSupportSwitchedOffIsRefundedOnceTheServiceIsSwitchedOn(): void
    {
        $order = $this->leftOff('renewal');
        $this->service->refresh()->forceFill(['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()])->save();
        self::assertSame(RefundedDeliveries::HELD_OFF, $this->refundRefusal($order));
        $this->service(OrderActions::class)->retry($order->refresh());
        self::assertSame([OrderStatus::Failed, CustomerExtras::NOT_RUNNING], [$order->refresh()->status, $order->notes], 'no use to say «retry» here');

        self::assertTrue($this->provisioning()->setEnabled($this->service->refresh(), true));
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertNull($this->refundRefusal($order));
        self::assertTrue($this->provisioning()->setEnabled($this->service->refresh(), false));

        self::assertSame([OrderStatus::Refunded, Money::normalize($order->amount)], [$order->refresh()->status, $this->ali->refresh()->balance()]);
        self::assertSame([30 * self::GB, '2026-11-09 12:00:00', false], [$this->client()->totalBytes, $this->client()->expiry->deadline()?->format('Y-m-d H:i:s'), $this->isOn()], 'taken back, and off again');
    }

    /** An extra's retry lands on a service switched off, so there «retry» is what the refund says. */
    public function testAnExtraHeldOnAServiceSupportSwitchedOffIsRefundedOnceItIsRetried(): void
    {
        $order = $this->leftOff('extra');
        $this->service->refresh()->forceFill(['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()])->save();
        self::assertSame(RefundedDeliveries::HELD, $this->refundRefusal($order));

        $this->service(OrderActions::class)->retry($order->refresh());

        self::assertNull($this->refundRefusal($order));
        self::assertSame([OrderStatus::Refunded, 30 * self::GB, false], [$order->refresh()->status, $this->client()->totalBytes, $this->isOn()]);
    }

    /** The panel left behind cannot be asked: the money goes back, and the log says what to compare. */
    public function testARescuedOrderIsRefundedAndTheLogSaysTheServiceMayHaveComeWithIt(): void
    {
        $logs = $this->logs();
        $order = $this->leftOff('renewal');
        $this->provisioning()->move($this->service->refresh(), $this->sellingServer('Paris'), leavePrevious: true);

        self::assertNull($this->refundRefusal($order));

        self::assertSame(OrderStatus::Refunded, $order->refresh()->status);
        self::assertTrue($logs->hasWarningThatContains('may have come along with what was paid for'));
    }

    public function testAFailedOrderThePanelDoesNotHoldIsRefundedAsItIs(): void
    {
        $order = $this->renewal();
        FakeProvider::$failing = [$this->server->id => ['updateClient' => ConnectionFailure::Timeout]];
        $this->service(OrderService::class)->deliver($order);
        FakeProvider::$failing = [];
        self::assertNotNull($order->refresh()->sending);

        self::assertNull($this->refundRefusal($order));

        self::assertSame([OrderStatus::Refunded, Money::normalize($order->amount)], [$order->refresh()->status, $this->ali->refresh()->balance()]);
    }

    /** A dead panel never keeps a customer's money: refunded, and the log says what nobody could ask. */
    public function testAFailedOrderWhosePanelCannotBeAskedIsRefundedAndTheLogSaysSo(): void
    {
        $logs = $this->logs();
        $order = $this->leftOff('renewal');
        FakeProvider::$down = [$this->server->id];

        self::assertNull($this->refundRefusal($order));

        self::assertSame([OrderStatus::Refunded, Money::normalize($order->amount)], [$order->refresh()->status, $this->ali->refresh()->balance()]);
        self::assertTrue($logs->hasWarningThatContains('may hold what was paid for'));
    }

    // --- a rescue in between ---

    /**
     * The old panel was not asked, and may have had it: its next try stops once, for someone to compare, sending nothing;
     * the one after delivers.
     */
    #[DataProvider('earlier')]
    public function testARescuedOrderAsksAPersonBeforeItIsGivenOnTheNewServer(string $what): void
    {
        $order = $this->leftOff($what);
        $sent = count(FakeProvider::$updated);
        $target = $this->sellingServer('Paris');
        $this->provisioning()->move($this->service->refresh(), $target, leavePrevious: true);
        self::assertSame(['rescued' => true], $order->refresh()->sending);
        // Another move before the retry forgets nothing of it.
        $this->provisioning()->move($this->service->refresh(), $this->sellingServer('Rome'), leavePrevious: false);

        $this->service(OrderActions::class)->retry($order->refresh());

        self::assertSame([OrderStatus::Failed, ProvisioningService::RESCUED_MAYBE_GIVEN, null], [$order->refresh()->status, $order->notes, $order->sending]);
        self::assertCount($sent, FakeProvider::$updated, 'nothing sent');

        $this->service(OrderActions::class)->retry($order);

        self::assertSame([OrderStatus::Fulfilled, null], [$order->refresh()->status, $order->sending], (string) $order->notes);
        self::assertCount($sent + 1, FakeProvider::$updated);
    }

    /** Certainly not on the old panel — it refused it —, a rescued order is delivered by its first retry. */
    public function testARescuedOrderItsOldPanelRefusedIsDeliveredAtOnce(): void
    {
        $order = $this->renewal();
        FakeProvider::$refusing = [$this->server->id => ['updateClient']];
        $this->service(OrderService::class)->deliver($order);
        FakeProvider::$refusing = [];
        $this->provisioning()->move($this->service->refresh(), $this->sellingServer('Paris'), leavePrevious: true);

        $this->service(OrderActions::class)->retry($order->refresh());

        self::assertSame([OrderStatus::Fulfilled, null], [$order->refresh()->status, $order->sending], (string) $order->notes);
    }

    /** The panel fails the earlier order again: the change that came does not go through, and says nothing of it was done. */
    #[DataProvider('earlier')]
    public function testAGrantDoesNotGoThroughWhileTheEarlierOrderCannotBeLanded(string $earlier): void
    {
        $order = $this->leftOff($earlier);
        $kept = $order->sending;
        $this->leavesOff();

        $failure = null;
        try {
            $this->grantADay();
        } catch (ProviderException $failure) {
        }

        self::assertFalse($failure?->mayHaveBeenDone(), 'the day was certainly not given');
        self::assertSame([OrderStatus::Failed, $kept, false], [$order->refresh()->status, $order->sending, $this->isOn()], 'not passed over');
        $this->repaired();
        $this->service(OrderActions::class)->retry($order);
        $this->deliveredOnce($order, $earlier === 'renewal' ? [60 * self::GB, '2026-12-09 12:00:00', null] : [40 * self::GB, '2026-11-09 12:00:00', null]);
    }

    public function testAnExtraFailsWhileTheEarlierRenewalCannotBeLandedAndItsRetryDeliversBoth(): void
    {
        $order = $this->leftOff('renewal');
        $kept = $order->sending;
        $extra = $this->extra(ExtraKind::Traffic, 10);
        $this->leavesOff();

        $this->service(OrderService::class)->deliver($extra);

        self::assertSame([OrderStatus::Failed, null, OrderStatus::Failed, $kept], [$extra->refresh()->status, $extra->sending, $order->refresh()->status, $order->sending]);
        self::assertNotSame('', (string) $extra->notes, 'support reads why');
        $this->repaired();
        $this->service(OrderActions::class)->retry($extra);
        self::assertSame(OrderStatus::Fulfilled, $extra->refresh()->status, (string) $extra->notes);
        $this->assertDelivered($order, [70 * self::GB, '2026-12-09 12:00:00', null]);
    }

    /** Support's switch-off has the last word: never on in between, the order recorded with it, and on again as it was sold. */
    #[DataProvider('earlier')]
    public function testASwitchOffIsNotUndoneAndRecordsTheEarlierOrder(string $earlier): void
    {
        $order = $this->leftOff($earlier);

        self::assertTrue($this->provisioning()->setEnabled($this->service->refresh(), false));

        self::assertSame([SubscriptionStatus::Disabled, true, false], [$this->service->refresh()->status, $this->service->disabled_at !== null, $this->isOn()]);
        self::assertSame([OrderStatus::Fulfilled, null], [$order->refresh()->status, $order->sending], (string) $order->notes);
        self::assertCount(1, FakeProvider::$updated, 'nothing sent that would switch it on');
        self::assertSame([false], array_column(FakeProvider::$enabled, 'enabled'));

        self::assertTrue($this->provisioning()->setEnabled($this->service, true));
        $this->assertDelivered($order, $earlier === 'renewal' ? [60 * self::GB, '2026-12-09 12:00:00', null] : [40 * self::GB, '2026-11-09 12:00:00', null]);
    }

    /** A switch-off the panel refuses calls nothing delivered: the client is off, and the order waits for its retry. */
    public function testASwitchOffThatFailsLeavesTheEarlierOrderToItsRetry(): void
    {
        $order = $this->leftOff('extra');
        $kept = $order->sending;
        FakeProvider::$failing = [$this->server->id => ['setClientEnabled' => ConnectionFailure::Refused]];
        // Refused, and the client found on: the switch was certainly not made.
        FakeProvider::$onCall = fn(int $server, string $call) => $call === 'setClientEnabled' ? $this->put(['enabled' => true]) : null;

        $failure = null;
        try {
            $this->provisioning()->setEnabled($this->service->refresh(), false);
        } catch (ProviderException $failure) {
        }

        self::assertNotNull($failure);
        self::assertSame([OrderStatus::Failed, $kept, SubscriptionStatus::Active], [$order->refresh()->status, $order->sending, $this->service->refresh()->status]);
    }

    /** Switched off by support before anything settled it: a day given lands the renewal, and nothing switches it on. */
    public function testAGrantToAServiceSupportSwitchedOffRecordsTheEarlierRenewalAndLeavesItOff(): void
    {
        $order = $this->leftOff('renewal');
        $this->service->refresh()->forceFill(['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()])->save();

        $this->grantADay();

        self::assertSame([OrderStatus::Fulfilled, null], [$order->refresh()->status, $order->sending]);
        self::assertSame([SubscriptionStatus::Disabled, 60 * self::GB, '2026-12-10 12:00:00'], [$this->service->refresh()->status, $this->service->traffic_limit_bytes, $this->service->expires_at?->format('Y-m-d H:i:s')]);
        self::assertSame([false, false], [$this->isOn(), FakeProvider::lastUpdate('ali_1')->enabled]);
    }

    /** Deleted, the service is never switched on first, and the order is not called delivered: its money can go back whole. */
    #[DataProvider('earlier')]
    public function testADeleteSwitchesNothingOnAndLeavesTheEarlierOrderFailed(string $earlier): void
    {
        $order = $this->leftOff($earlier);

        self::assertTrue($this->provisioning()->delete($this->service->refresh()));

        self::assertSame([OrderStatus::Failed, null], [$order->refresh()->status, $order->subscription_id]);
        self::assertCount(1, FakeProvider::$updated);
        self::assertSame([], FakeProvider::$clients[$this->server->id]);
    }

    /** The order's terms taken, its client left off, its delivery failed — and the panel well again. */
    private function leftOff(string $what): Order
    {
        $order = $what === 'renewal' ? $this->renewal() : $this->extra(ExtraKind::Traffic, 10);
        $this->leavesOff();
        $this->service(OrderService::class)->deliver($order);
        self::assertSame([OrderStatus::Failed, false], [$order->refresh()->status, $this->isOn()]);
        $this->repaired();

        return $order;
    }

    /**
     * An extra day of an ended service, or its renewal by the hour, on a panel that starts a term as it is given: the terms
     * taken, the client left off, the delivery failed — and the panel well again.
     *
     * @return array{Order, int} The order, and the hours it gives
     */
    private function lapsing(bool $renewal): array
    {
        FakeProvider::$defersClock = false;
        $this->ends('time');
        if ($renewal) {
            $this->service->plan?->forceFill(['duration_hours' => 2])->save();
        }
        $order = $renewal ? $this->renewal() : $this->extra(ExtraKind::Time, 1);
        $this->leavesOff();
        $this->service(OrderService::class)->deliver($order);
        $this->repaired();
        self::assertSame([OrderStatus::Failed, false], [$order->refresh()->status, $this->isOn()]);

        return [$order, $renewal ? 2 : 24];
    }

    /** A day given to the running service that its panel took, leaving the client off: nobody could say it was given. */
    private function giftLeftOff(): KeptGift
    {
        $for = new GiftFor(GiftFor::SPIN, 7, static fn(): null => null);
        $gifts = $this->service(KeptGifts::class);
        $gifts->begin($this->service, $for);
        $this->leavesOff();
        try {
            $this->provisioning()->grant($this->service->refresh(), 1, 0, $for);
            self::fail('Given, by a panel that failed it.');
        } catch (GiftUnsureException) {
            self::assertFalse($this->isOn());
        }
        $this->repaired();

        return $gifts->find($this->service->id, $for->kind, $for->id) ?? self::fail('Nothing kept.');
    }

    /** Why the order's payment is not refunded; null once it was. */
    private function refundRefusal(Order $order): ?string
    {
        $payment = $order->refresh()->load('payments')->paidBy() ?? self::fail('unpaid');
        try {
            $this->service(PaymentActions::class)->refund($payment, $this->panelActor(), null);
        } catch (RefundRefusedException $e) {
            return $e->getMessage();
        }

        return null;
    }

    private function grantADay(): void
    {
        $this->provisioning()->grant($this->service->refresh(), 1, 0);
    }

    private function provisioning(): ProvisioningService
    {
        return $this->service(ProvisioningService::class);
    }

    /** The service as its time or its traffic ended it, its client switched off by its panel; `none`: it runs. */
    private function ends(string $by): void
    {
        $this->service->forceFill(match ($by) {
            'time' => ['status' => SubscriptionStatus::Expired, 'starts_at' => now()->subDays(31), 'expires_at' => now()->subDay(), 'ended_at' => now()->subDay(), 'download_bytes' => 5 * self::GB],
            'traffic' => ['status' => SubscriptionStatus::Expired, 'ended_at' => now()->subDay(), 'download_bytes' => 30 * self::GB],
            default => [],
        })->save();
        $this->mirrored($this->service, enabled: $by === 'none');
    }

    /** The panel takes each update's terms, leaves the client off, and answers with its own failure. */
    private function leavesOff(): void
    {
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];
        FakeProvider::$silence = new UnexpectedResponseException(500, 'Server Error');
        $sent = count(FakeProvider::$updated);
        FakeProvider::$onCall = function (int $server, string $call) use ($sent): void {
            if ($call === 'findClient' && count(FakeProvider::$updated) > $sent) {
                $this->put(['enabled' => false]);
            }
        };
    }

    private function repaired(): void
    {
        [FakeProvider::$unanswered, FakeProvider::$silence, FakeProvider::$onCall] = [[], null, null];
    }

    /** @param array<string, mixed> $changes The client changed on its panel: ClientInfo's arguments by name */
    private function put(array $changes): void
    {
        FakeProvider::put($this->server, new ClientInfo(...array_replace(get_object_vars($this->client()), $changes)));
    }

    private function client(): ClientInfo
    {
        return FakeProvider::$clients[$this->server->id]['ali_1'];
    }

    private function isOn(): bool
    {
        return $this->client()->enabled;
    }

    private function renewal(RenewalMethod $method = RenewalMethod::Extend): Order
    {
        return $this->paidFor($this->service(OrderService::class)->createRenewal($this->ali, $this->service, $this->service->plan ?? self::fail('no plan'), $method));
    }

    private function extra(ExtraKind $kind, int $quantity): Order
    {
        return $this->paidFor($this->service(OrderService::class)->openExtra($this->ali, $this->service, $kind, $quantity, '50000'));
    }

    /** The order paid by card, its delivery not begun. */
    private function paidFor(Order $order): Order
    {
        $this->cardPayment($order, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $order->forceFill(['status' => OrderStatus::Paid])->save();

        return $order->refresh();
    }

    /**
     * Delivered, every write of it the same terms for the same customer, switched on.
     *
     * @param array{int, string|null, int|null} $once
     */
    private function deliveredOnce(Order $order, array $once): void
    {
        $this->assertDelivered($order, $once);
        $sent = array_map(static fn(ClientSpec $spec): array => [$spec->totalBytes, $spec->expiry->deadline()?->getTimestamp(), $spec->expiry->pendingSeconds(), $spec->ipLimit, $spec->telegramId, $spec->comment, $spec->enabled], FakeProvider::$updated);
        self::assertGreaterThan(1, count($sent));
        self::assertCount(1, array_unique($sent, SORT_REGULAR), 'the same sent each time');
        self::assertSame([$this->ali->telegram_id, true], [$sent[0][4], $sent[0][6]]);
    }

    /** @param array{int, string|null, int|null} $once The quota, the end, and the term waiting for the first connection */
    private function assertDelivered(Order $order, array $once): void
    {
        self::assertSame([OrderStatus::Fulfilled, null], [$order->refresh()->status, $order->sending], (string) $order->notes);
        $client = $this->client();
        self::assertSame([...$once, true], [$client->totalBytes, $client->expiry->deadline()?->format('Y-m-d H:i:s'), $client->expiry->pendingSeconds(), $client->enabled], 'on the panel');
        $row = $this->service->refresh();
        self::assertSame([$once[0], $once[1], SubscriptionStatus::Active], [$row->traffic_limit_bytes, $row->expires_at?->format('Y-m-d H:i:s'), $row->status], 'and in the shop');
        if ($once[2] !== null) {
            self::assertSame($once[2], $row->duration_hours * 3600);
        }
    }

    private static function left(Bot $bot): int
    {
        return intdiv($bot->trafficBalance(), self::GB);
    }
}

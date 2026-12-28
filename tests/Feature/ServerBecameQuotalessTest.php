<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Subscriptions\DTO\KeptMove;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Users\Services\WalletService;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Fakes\FakeQuotalessDriver;

/**
 * A service sold with a traffic limit on a server that holds its clients to none any more («پنل سفارشی», its recipe
 * changed: Capabilities::$quota): no new limit is put there, and the one the service has stands in nobody's way — it takes
 * days, a switch, a refund, a move away and a delete, and renews on a plan of unlimited traffic. What such a server
 * sells, and every door that refuses a new limit, is QuotalessServerGatesTest's.
 */
final class ServerBecameQuotalessTest extends BotTestCase
{
    private const GB = Traffic::GIGABYTE;

    private Server $server;
    private Subscription $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 12:00:00');
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->server = $this->sellingServer('آلمان');
        $this->service(ProviderRegistry::class)->register(new FakeQuotalessDriver());
        $this->extrasOnSale();
        // 30 GB until 27 January.
        $this->service = $this->mirrored($this->subscription($this->customer(['telegram_id' => 1001]), $this->plan(['ip_limit' => 2], $this->server), $this->server, 'ali_1'));
    }

    protected function tearDown(): void
    {
        $this->service(ProviderRegistry::class)->unregister(FakeQuotalessDriver::KEY);

        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function bought(): iterable
    {
        yield 'a renewal' => ['renewal'];
        yield 'extra days' => ['time'];
        yield 'extra traffic' => ['traffic'];
    }

    /** Bought while the limit was held, refunded since: the service goes back to the limit it had, and no reason is made up. */
    #[DataProvider('bought')]
    public function testARefundThatLeavesTheServiceItsLimitGoesThrough(string $what): void
    {
        $order = match ($what) {
            'renewal' => $this->renew($this->service),
            'time' => $this->paidExtra($this->service, ExtraKind::Time, 10, '10000'),
            default => $this->paidExtra($this->service, ExtraKind::Traffic, 10, '18000'),
        };
        $this->becomesQuotaless();
        $payment = $order->payments()->firstOrFail();
        self::assertTrue($this->service(PaymentActions::class)->allowed($payment)['refund']);

        $this->service(PaymentActions::class)->refund($payment, $this->panelActor(), null);

        self::assertSame([OrderStatus::Refunded, true], [$order->refresh()->status, $order->taken_back_at !== null]);
        $this->assertService(30, '2027-01-27 12:00:00');
    }

    /** A renewal onto unlimited traffic, its service on a limit again by a later one: its refund leaves that limit as it is. */
    public function testARefundOfARenewalThatEndedALimitGoesThroughOnceTheServiceHasOneAgain(): void
    {
        FakeProvider::$defersClock = false;
        $this->service->forceFill(['status' => SubscriptionStatus::Expired, 'starts_at' => now()->subDays(31), 'expires_at' => now()->subDay(), 'ended_at' => now()->subDay()])->save();
        $this->mirrored($this->service, enabled: false);
        $limited = $this->service->plan ?? self::fail('no plan');
        $order = $this->renew($this->service, $this->plan(['name' => 'نامحدود', 'traffic_gb' => 0, 'ip_limit' => 2], $this->server));
        self::assertNotNull($order->quota_was);
        $this->renew($this->service, $limited);
        $had = $this->service->traffic_limit_bytes;
        self::assertGreaterThan(0, $had);
        $this->becomesQuotaless();
        $payment = $order->payments()->firstOrFail();
        self::assertTrue($this->service(PaymentActions::class)->allowed($payment)['refund']);

        $this->service(PaymentActions::class)->refund($payment, $this->panelActor(), null);

        self::assertSame(OrderStatus::Refunded, $order->refresh()->status);
        self::assertSame([$had, $had], [$this->service->refresh()->traffic_limit_bytes, FakeProvider::$clients[$this->server->id]['ali_1']->totalBytes]);
    }

    public function testItRenewsOnAPlanOfUnlimitedTrafficAndTheRefundOfThatPutsNoLimitBack(): void
    {
        $this->becomesQuotaless();
        $unlimited = $this->plan(['name' => 'نامحدود', 'traffic_gb' => 0, 'ip_limit' => 2], $this->server);

        $order = $this->renew($this->service, $unlimited);

        $this->assertService(0, '2027-02-26 12:00:00');
        $payment = $order->payments()->firstOrFail();
        self::assertFalse($this->service(PaymentActions::class)->allowed($payment)['refund'], 'that would be a new limit there');
    }

    public function testItTakesDaysAndDevicesBoughtAndDaysGiven(): void
    {
        $this->becomesQuotaless();

        $this->paidExtra($this->service, ExtraKind::Time, 10, '10000');
        $this->paidExtra($this->service, ExtraKind::Devices, 1, '10000');
        $this->provisioning()->grant($this->service, 1, 0);

        $this->assertService(30, '2027-02-07 12:00:00');
        self::assertSame(3, $this->service->ip_limit);
    }

    public function testItsQueuedPeriodBegins(): void
    {
        $this->service->forceFill(['traffic_limit_bytes' => 60 * self::GB, 'period_ends_at' => now()->subMinute(), 'next_period_bytes' => 20 * self::GB])->save();
        $this->mirrored($this->service);
        $this->becomesQuotaless();

        $this->provisioning()->startNextPeriod($this->service);

        $this->assertService(20, '2027-01-27 12:00:00');
        self::assertNull($this->service->period_ends_at);
    }

    public function testItIsSwitchedOffAndOnMovedAwayAndDeleted(): void
    {
        $target = $this->sellingServer('هلند');
        $this->becomesQuotaless();

        self::assertTrue($this->provisioning()->setEnabled($this->service, false));
        self::assertTrue($this->provisioning()->setEnabled($this->service, true));
        $this->provisioning()->move($this->service, $target, leavePrevious: false);

        self::assertSame([$target->id, 30 * self::GB], [$this->service->refresh()->server_id, $this->service->traffic_limit_bytes]);
        self::assertSame([], FakeProvider::$clients[$this->server->id]);
        self::assertTrue($this->provisioning()->delete($this->service));
    }

    public function testItIsDeletedThere(): void
    {
        $this->becomesQuotaless();

        self::assertTrue($this->provisioning()->delete($this->service));
        self::assertSame([], FakeProvider::$clients[$this->server->id]);
    }

    public function testItTakesNeitherARenewalWithALimitNorTrafficOnTop(): void
    {
        $orders = $this->service(OrderService::class);
        $renewal = $orders->createRenewal($this->service->user, $this->service, $this->service->plan ?? self::fail('no plan'));
        $extra = $orders->openExtra($this->service->user, $this->service, ExtraKind::Traffic, 10, '18000');
        $this->service(WalletService::class)->credit($this->service->user, '1000000', 'test');
        $this->becomesQuotaless();

        foreach ([$renewal, $extra] as $order) {
            $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        }

        self::assertSame([OrderStatus::Failed, ServerSelector::NO_QUOTA_RENEWAL], [$renewal->refresh()->status, $renewal->notes]);
        self::assertSame([OrderStatus::Failed, CustomerExtras::NO_QUOTA], [$extra->refresh()->status, $extra->notes]);
        self::assertSame([], FakeProvider::$updated);
        $this->assertService(30, '2027-01-27 12:00:00');
    }

    /** Its move cut short on a silent server, it is made anew where it is — no new limit there —, yet on no other such server. */
    public function testCutShortOnItsWayItIsMadeAnewWhereItIsAndOnNoOtherSuchServer(): void
    {
        $silent = $this->sellingServer('هلند');
        $other = $this->sellingServer('فرانسه');
        $this->becomesQuotaless();
        $other->forceFill(['driver' => FakeQuotalessDriver::KEY])->save();
        $this->service->forceFill(['moving' => (new KeptMove($silent->id, 'ali_1', 0, 0, null, null, null, 0, null, true))->toArray()])->save();
        FakeProvider::$down = [$silent->id];

        try {
            $this->provisioning()->move($this->service->refresh(), $other, leavePrevious: true);
            self::fail('A limit put where none is held.');
        } catch (NoServerAvailableException $e) {
            self::assertStringContainsString(ServerSelector::NO_QUOTA_MOVE, $e->getMessage());
        }
        $this->provisioning()->move($this->service->refresh(), $this->server->refresh(), leavePrevious: true);

        self::assertSame([$this->server->id, null, 30 * self::GB], [$this->service->refresh()->server_id, $this->service->getRawOriginal('moving'), $this->service->traffic_limit_bytes]);
        self::assertNotSame('ali_1', $this->service->remote_name);
    }

    /** The server's panel holds its clients to no traffic limit from now on; what it has is as it was. */
    private function becomesQuotaless(): void
    {
        $this->server->forceFill(['driver' => FakeQuotalessDriver::KEY])->save();
        $this->service->refresh();
        FakeProvider::$updated = [];
    }

    private function provisioning(): ProvisioningService
    {
        return $this->service(ProvisioningService::class);
    }

    /** The service runs with this quota and end, in the shop and on its panel. */
    private function assertService(int $gb, string $end): void
    {
        $client = FakeProvider::$clients[$this->server->id]['ali_1'];
        self::assertSame([$gb * self::GB, $end, true], [$client->totalBytes, $client->expiry->deadline()?->format('Y-m-d H:i:s'), $client->enabled]);
        $row = $this->service->refresh();
        self::assertSame([$gb * self::GB, $end, SubscriptionStatus::Active], [$row->traffic_limit_bytes, $row->expires_at?->format('Y-m-d H:i:s'), $row->status]);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;

/**
 * A panel that keeps a quota in steps, rounded up (Capabilities::$quotaStep: Eylandoo's hundredths of a MB): the quota it
 * says is the one it was sent while it is less than a step above it, so what it took without an answer is recognised and
 * given once — and a quota a whole step off, or one below, is another. PanelWritesOnceTest holds the rest of it on a
 * panel that keeps a quota to the byte.
 */
final class RoundedQuotaTest extends DatabaseTestCase
{
    private const STEP = 10486;

    /** 1.23 GB: no whole number of steps. */
    private const QUOTA = 1_320_702_444;

    private User $ali;
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-10 12:00:00');
        $this->telegram();
        $this->withoutQr();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        FakeProvider::$capabilities = new Capabilities(inbounds: true, ipLimit: true, configs: true, switches: true, quotaStep: self::STEP);
        self::assertSame(self::QUOTA, Traffic::bytesOfGb(1.23));
        self::assertGreaterThan(self::QUOTA, self::rounded(self::QUOTA));
    }

    #[TestWith([RenewalMethod::Extend], 'on top of what it has')]
    #[TestWith([RenewalMethod::ResetTraffic], 'counted afresh')]
    public function testARenewalWhoseAnswerWasLostIsRecognisedAndGivenOnce(RenewalMethod $method): void
    {
        $service = $this->serviceOf($this->smallPlan());
        $order = $this->renewal($service, $method);
        $this->unanswered();

        $this->service(OrderService::class)->deliver($order);

        $quota = $method === RenewalMethod::Extend ? self::rounded(self::rounded(self::QUOTA) + self::QUOTA) : self::rounded(self::QUOTA);
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame([$quota, '2026-12-09 12:00:00'], [$service->refresh()->traffic_limit_bytes, $service->expires_at?->format('Y-m-d H:i:s')], 'the row has the panel\'s number');
        self::assertCount(1, FakeProvider::$updated);
    }

    /** Neither the update nor the look answered: the retry finds what the panel has, and sends nothing. */
    public function testARetryRecognisesTheRenewalThePanelHas(): void
    {
        $service = $this->serviceOf($this->smallPlan());
        $order = $this->renewal($service);
        $this->unanswered(silent: true);
        $this->service(OrderService::class)->deliver($order);
        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        $this->answers();

        $this->service(OrderActions::class)->retry($order);

        self::assertSame([OrderStatus::Fulfilled, null], [$order->refresh()->status, $order->sending], (string) $order->notes);
        self::assertSame(self::rounded(self::rounded(self::QUOTA) + self::QUOTA), $service->refresh()->traffic_limit_bytes);
        self::assertCount(1, FakeProvider::$updated);
    }

    /** @param int $off How far the panel's quota is from the one sent */
    #[TestWith([self::STEP], 'a whole step above')]
    #[TestWith([-1], 'a byte below')]
    public function testAnotherQuotaIsNotTakenForTheRenewals(int $off): void
    {
        $service = $this->serviceOf($this->smallPlan());
        $order = $this->renewal($service);
        $sent = self::rounded(self::QUOTA) + self::QUOTA;
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];
        FakeProvider::$onCall = fn(int $server, string $call) => $call === 'findClient' && FakeProvider::$updated !== [] ? $this->put('ali_1', $sent + $off) : null;

        $this->service(OrderService::class)->deliver($order);

        self::assertSame([OrderStatus::Failed, true], [$order->refresh()->status, $order->sending !== null]);
    }

    /** What renewed nothing visible is known by its counters alone, the quota it asks being the one the panel keeps rounded. */
    public function testATrafficResetNeverMadeIsNotTakenForDoneByItsQuota(): void
    {
        $service = $this->serviceOf($this->smallPlan(['duration_hours' => 0]), ['download_bytes' => 1000]);
        $order = $this->renewal($service, RenewalMethod::ResetTraffic);
        FakeProvider::$failing = [$this->server->id => ['resetClientTraffic' => ConnectionFailure::Timeout]];
        $this->service(OrderService::class)->deliver($order);
        self::assertSame([OrderStatus::Failed, true], [$order->refresh()->status, $order->sending['same'] ?? null]);
        FakeProvider::$failing = [];

        $this->service(OrderActions::class)->retry($order);

        self::assertSame([OrderStatus::Fulfilled, ['ali_1'], 0], [$order->refresh()->status, FakeProvider::$trafficReset, $service->refresh()->usedBytes()]);
    }

    public function testASaleWhoseAnswerWasLostIsHandedOverOnTheClientMade(): void
    {
        FakeProvider::$unanswered = [$this->server->id => ['createClient']];
        $this->rounds();

        $order = $this->paid($this->purchaseOrder($this->ali, $this->smallPlan(), $this->server));
        $this->service(OrderService::class)->deliver($order);

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertCount(1, FakeProvider::$created);
        self::assertSame(self::rounded(self::QUOTA), $order->subscription?->traffic_limit_bytes);
    }

    /** The panel began the queued period unrecorded: what it left out counts as used once, however often it is read after. */
    public function testAQueuedPeriodThePanelBeganUnrecordedIsKnownByItsQuota(): void
    {
        $old = self::rounded(3 * self::QUOTA);
        $service = $this->serviceOf($this->smallPlan(), ['traffic_limit_bytes' => $old, 'expires_at' => now()->addDays(30), 'period_ends_at' => now()->subMinute(), 'next_period_bytes' => self::QUOTA]);
        $this->unanswered(silent: true);
        try {
            $this->service(ProvisioningService::class)->startNextPeriod($service);
            self::fail('Begun, by a panel that said nothing.');
        } catch (ProviderException) {
        }
        $this->answers();

        foreach ([1, 2] as $read) {
            $this->service(ProvisioningService::class)->inspect($service->refresh());
            self::assertSame([self::rounded(self::QUOTA), $old], [$service->refresh()->traffic_limit_bytes, $service->traffic_limit_bytes + $service->prior_used_bytes], "read {$read}");
        }
        $this->service(ProvisioningService::class)->startNextPeriod($service->refresh());
        self::assertSame([null, SubscriptionStatus::Active], [$service->refresh()->period_ends_at, $service->status]);
        self::assertEqualsWithDelta($old, $service->traffic_limit_bytes + $service->prior_used_bytes, self::STEP, 'nor once it is begun in the shop too');
    }

    // --- a device limit above the most a panel holds (Capabilities::$mostDevices) ---

    /** 150 devices are no limit there, and read back as none: that is the renewal, whichever way it is looked for. */
    #[TestWith([false], 'looked for at once')]
    #[TestWith([true], 'by its retry')]
    public function testARenewalOfMoreDevicesThanThePanelHoldsIsRecognisedAndGivenOnce(bool $silent): void
    {
        $this->holdsDevicesUpTo(99);
        $service = $this->serviceOf($this->smallPlan(['ip_limit' => 150]), ['ip_limit' => 150, 'status' => SubscriptionStatus::Expired, 'starts_at' => now()->subDays(31), 'expires_at' => now()->subDay(), 'ended_at' => now()->subDay()]);
        $order = $this->renewal($service);
        $this->unanswered($silent);
        $this->service(OrderService::class)->deliver($order);
        if ($silent) {
            self::assertSame(OrderStatus::Failed, $order->refresh()->status);
            $this->answers();
            $this->service(OrderActions::class)->retry($order);
        }

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertCount(1, FakeProvider::$updated);
        self::assertSame(0, FakeProvider::$clients[$this->server->id]['ali_1']->ipLimit);
        $this->answers();
        $this->service(ProvisioningService::class)->inspect($service->refresh());
        self::assertSame(150, $service->refresh()->ip_limit, 'what was sold stays known, however often the panel says "none"');
    }

    /** @param int $most The most devices the panel holds; 0: any number */
    #[TestWith([99, 99, 98], 'one fewer than sent')]
    #[TestWith([99, 99, 0], 'none, for a limit it holds')]
    #[TestWith([99, 150, 99], 'a limit, for one it does not hold')]
    #[TestWith([0, 150, 0], 'none, on a panel that holds any')]
    public function testAnotherDeviceLimitIsNotTakenForTheRenewals(int $most, int $sent, int $has): void
    {
        $this->holdsDevicesUpTo($most);
        $service = $this->serviceOf($this->smallPlan(['ip_limit' => $sent]), ['ip_limit' => $sent]);
        $order = $this->renewal($service);
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];
        FakeProvider::$onCall = fn(int $server, string $call) => $call === 'findClient' && FakeProvider::$updated !== [] ? $this->put('ali_1', FakeProvider::$updated[0]->totalBytes, $has) : null;

        $this->service(OrderService::class)->deliver($order);

        self::assertSame([OrderStatus::Failed, true], [$order->refresh()->status, $order->sending !== null]);
    }

    #[TestWith([99, 99])]
    #[TestWith([0, 150])]
    public function testADeviceLimitThePanelHoldsIsRecognisedAsItWasSent(int $most, int $sent): void
    {
        $this->holdsDevicesUpTo($most);
        $service = $this->serviceOf($this->smallPlan(['ip_limit' => $sent]), ['ip_limit' => $sent]);
        $order = $this->renewal($service);
        $this->unanswered();

        $this->service(OrderService::class)->deliver($order);

        self::assertSame([OrderStatus::Fulfilled, $sent, $sent], [$order->refresh()->status, $service->refresh()->ip_limit, FakeProvider::$clients[$this->server->id]['ali_1']->ipLimit]);
    }

    /** From one number it does not hold to another nothing shows on the panel: only its counters say the reset was made. */
    public function testATrafficResetNeverMadeIsNotTakenForDoneByItsDevices(): void
    {
        $this->holdsDevicesUpTo(99);
        $service = $this->serviceOf($this->smallPlan(['ip_limit' => 160, 'duration_hours' => 0]), ['ip_limit' => 150, 'download_bytes' => 1000]);
        $order = $this->renewal($service, RenewalMethod::ResetTraffic);
        FakeProvider::$failing = [$this->server->id => ['resetClientTraffic' => ConnectionFailure::Timeout]];
        $this->service(OrderService::class)->deliver($order);
        FakeProvider::$failing = [];

        $this->service(OrderActions::class)->retry($order->refresh());

        self::assertSame([OrderStatus::Fulfilled, ['ali_1']], [$order->refresh()->status, FakeProvider::$trafficReset]);
    }

    public function testAMoveKeepsTheDevicesSoldWhereTheNextPanelHoldsNoneSoLarge(): void
    {
        $this->holdsDevicesUpTo(99);
        $service = $this->serviceOf($this->smallPlan(['ip_limit' => 150]), ['ip_limit' => 150]);
        $target = $this->fakeServer('هلند');
        $this->inbound($target, '1');

        $this->service(ProvisioningService::class)->move($service, $target, leavePrevious: false);

        self::assertSame([$target->id, 150], [$service->refresh()->server_id, $service->ip_limit]);
        self::assertSame(150, FakeProvider::$created[0]['spec']->ipLimit, 'sent as sold: its connector says it in its panel\'s words');
    }

    /** The panel holds a client to so many devices at most (0: any number), a larger limit read back as none. */
    private function holdsDevicesUpTo(int $most): void
    {
        FakeProvider::$capabilities = new Capabilities(inbounds: true, ipLimit: true, configs: true, switches: true, quotaStep: self::STEP, mostDevices: $most);
        $this->rounds();
    }

    /** @param array<string, mixed> $with */
    private function smallPlan(array $with = []): Plan
    {
        return $this->plan($with + ['traffic_gb' => 1.23], $this->server);
    }

    /** @param array<string, mixed> $with */
    private function serviceOf(Plan $plan, array $with = []): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $plan, $this->server, 'ali_1', $with + ['traffic_limit_bytes' => self::rounded(self::QUOTA)]));
    }

    private function renewal(Subscription $service, RenewalMethod $method = RenewalMethod::Extend): Order
    {
        return $this->paid($this->service(OrderService::class)->createRenewal($this->ali, $service, $service->plan ?? self::fail('no plan'), $method));
    }

    private function paid(Order $order): Order
    {
        $this->cardPayment($order, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        $order->forceFill(['status' => OrderStatus::Paid])->save();

        return $order->refresh();
    }

    /** The panel takes each update and never says so — nor, `$silent`, answers the look for it. */
    private function unanswered(bool $silent = false): void
    {
        FakeProvider::$unanswered = [$this->server->id => ['updateClient']];
        $this->rounds();
        if ($silent) {
            $rounds = FakeProvider::$onCall;
            FakeProvider::$onCall = function (int $server, string $call) use ($rounds): void {
                if ($rounds !== null) {
                    $rounds($server, $call);
                }
                if ($call === 'updateClient') {
                    FakeProvider::$failing = [$server => ['findClient' => ConnectionFailure::Timeout]];
                }
            };
        }
    }

    private function answers(): void
    {
        [FakeProvider::$unanswered, FakeProvider::$failing] = [[], []];
        $this->rounds();
    }

    /** The panel answers each quota as it keeps it, rounded up to its step, and a device limit it does not hold as none. */
    private function rounds(): void
    {
        FakeProvider::$onCall = function (int $server, string $call): void {
            $most = FakeProvider::$capabilities->mostDevices;
            foreach ($call === 'findClient' && $server === $this->server->id ? FakeProvider::$clients[$server] ?? [] : [] as $name => $client) {
                $this->put($name, self::rounded($client->totalBytes), $most > 0 && $client->ipLimit > $most ? 0 : $client->ipLimit);
            }
        };
    }

    private function put(string $name, int $quota, ?int $devices = null): void
    {
        $client = get_object_vars(FakeProvider::$clients[$this->server->id][$name]);
        FakeProvider::put($this->server, new ClientInfo(...['totalBytes' => $quota, 'ipLimit' => $devices ?? $client['ipLimit']] + $client));
    }

    private static function rounded(int $bytes): int
    {
        return (int) ceil($bytes / self::STEP) * self::STEP;
    }
}

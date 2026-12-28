<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Auth\PrincipalKind;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Subscriptions\Enums\MigrationStatus;
use App\Modules\Subscriptions\Models\MigrationFailure;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ServerMigrations;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Users\Models\User;
use App\Support\Persian;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\FakePackageDriver;
use Tests\Fakes\FakeProvider;
use Tests\Fakes\FakeQuotalessDriver;
use Tests\Feature\Metering\MeteredServices;
use Tests\HttpTestCase;

/**
 * Whom a refused move is about. A selection is moved one service at a time and stops at a refusal under `server_id`,
 * the target's own: the next would fail the same way. What the target cannot take of one service alone — its traffic
 * limit, its meter, its plan's inbounds — comes under `status`, and the rest of the selection, or of its server, goes on.
 * A previous server that answers is not left out: under `leave_previous`, for every service on it.
 */
final class MoveRefusalsTest extends HttpTestCase
{
    use MeteredServices;

    private Server $from;
    /** Its panel holds no traffic limit and switches no client off and on, as wg-easy's. */
    private Server $plain;
    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 12:00:00');
        $this->telegram();
        $this->from = $this->sellingServer('آلمان');
        $this->service(ProviderRegistry::class)->register(new FakeQuotalessDriver(switches: false));
        $this->plain = $this->fakeServer('وایرگارد', ['driver' => FakeQuotalessDriver::KEY]);
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $this->loginAsAdmin();
    }

    protected function tearDown(): void
    {
        $this->service(ProviderRegistry::class)->unregister(FakeQuotalessDriver::KEY);

        parent::tearDown();
    }

    public function testOfAMixedSelectionTheTargetTakesTheUnlimitedServicesAndRefusesTheOthersEachForItself(): void
    {
        [$metered, $limited, $first, $second] = $this->mixed();

        $this->assertRefusedForItself(ServerSelector::USAGE_NO_SWITCH, $this->move($metered, $this->plain));
        $this->assertRefusedForItself(ServerSelector::NO_QUOTA_MOVE, $this->move($limited, $this->plain));
        self::assertSame([200, 200], [$this->move($first, $this->plain)->getStatusCode(), $this->move($second, $this->plain)->getStatusCode()]);
        self::assertSame([$this->from->id, $this->from->id, $this->plain->id, $this->plain->id], self::serversOf($metered, $limited, $first, $second));
    }

    public function testOfAMixedSelectionLeavingASilentServerEachRefusalIsStillTheServicesOwn(): void
    {
        [$metered, $limited, $first, $second] = $this->mixed();
        FakeProvider::$down = [$this->from->id];

        $this->assertRefusedForItself(ServerSelector::USAGE_NO_SWITCH, $this->move($metered, $this->plain, leave: true));
        $this->assertRefusedForItself(ServerSelector::NO_QUOTA_MOVE, $this->move($limited, $this->plain, leave: true));
        self::assertSame([200, 200], [$this->move($first, $this->plain, leave: true)->getStatusCode(), $this->move($second, $this->plain, leave: true)->getStatusCode()]);
        self::assertSame([$this->from->id, $this->from->id, $this->plain->id, $this->plain->id], self::serversOf($metered, $limited, $first, $second));
    }

    public function testAPreviousServerThatAnswersIsNotLeftOutWhicheverServiceAsks(): void
    {
        $bot = $this->agentBot();
        $customer = CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => 2001, 'username' => 'reza']));
        [$limited, $unlimited] = CurrentBot::run($bot, fn(): array => array_map(
            fn(string $name, int $gb): Subscription => $this->mirrored($this->subscription($customer, $this->plan(['name' => $name, 'traffic_gb' => $gb]), $this->from, $name)),
            ['reza_1', 'reza_2'],
            [30, 0],
        ));
        $this->loginAsAgent($bot);

        foreach ([$limited, $unlimited] as $service) {
            $answer = $this->postJson("/api/agent/subscriptions/{$service->id}/move", ['server_id' => $this->plain->id, 'leave_previous' => true]);
            self::assertSame([422, ['leave_previous' => [sprintf(SubscriptionActions::LEAVE_REFUSED, 'آلمان')]]], [$answer->getStatusCode(), $this->decode($answer)['errors'] ?? null]);
        }
        self::assertSame([], FakeProvider::$created, 'no second client on the target');
    }

    public function testAMoveOfAWholeServerFailsTheMeteredServiceAloneAndTakesTheRest(): void
    {
        $usage = $this->usagePlan($this->from);
        $metered = $this->meteredService($this->ali, $usage, $this->from, 'ali_m');
        $unlimited = $this->unlimited('ali_1');
        $migrations = $this->service(ServerMigrations::class);

        $job = $migrations->start($this->from, ['target_server_id' => $this->plain->id, 'mode' => 'migrate', 'notify' => false], $this->panelActor());
        $migrations->run($job);

        self::assertSame([MigrationStatus::Done, 1, 1], [$job->refresh()->status, $job->moved, $job->failed]);
        self::assertSame('«وایرگارد»: ' . ServerSelector::USAGE_NO_SWITCH, MigrationFailure::query()->sole()->reason);
        self::assertSame([$this->from->id, $this->plain->id], self::serversOf($metered, $unlimited));
    }

    public function testATrafficLimitFoundOnThePreviousPanelIsTheServicesOwnRefusalToo(): void
    {
        $service = $this->unlimited('ali_1');
        // Given a limit on its panel by hand: the shop's copy has none until the move reads it.
        $limited = clone $service;
        FakeProvider::mirror($limited->forceFill(['traffic_limit_bytes' => 5 * 1024 ** 3]));

        $this->assertRefusedForItself(ServerSelector::NO_QUOTA_MOVE, $this->move($service, $this->plain));
        self::assertSame([[], $this->from->id], [FakeProvider::$created, $service->refresh()->server_id]);
    }

    public function testATargetWithNothingForTheServicesPlanRefusesThatServiceAlone(): void
    {
        $target = $this->sellingServer('هلند');
        $plan = $this->plan([], [$this->from, $target]);
        $plan->servers()->where('server_id', $target->id)->update(['all_inbounds' => false]);
        $service = $this->mirrored($this->subscription($this->ali, $plan, $this->from, 'ali_1'));

        $refused = $this->decode($this->move($service, $target))['errors'] ?? [];
        self::assertSame(['status'], array_keys($refused));
        self::assertStringStartsWith('«هلند»: ', $refused['status'][0]);
        self::assertSame(200, $this->move($this->mirrored($this->subscription($this->ali, $this->plan([], $this->from), $this->from, 'ali_2')), $target)->getStatusCode());
    }

    public function testATargetThatCanTakeNoServiceRefusesUnderItself(): void
    {
        $service = $this->unlimited('ali_1');
        $this->plain->forceFill(['is_active' => false])->save();
        $this->assertRefusedUnder('server_id', '«وایرگارد»: سرور غیرفعال است.', $this->move($service, $this->plain));

        $metered = $this->meteredService($this->ali, $this->usagePlan($this->from), $this->from, 'ali_m');
        $this->assertRefusedUnder('server_id', '«وایرگارد»: سرور غیرفعال است.', $this->move($metered, $this->plain));
    }

    public function testAServerKeptFromTheAgentsShopAnswersThemAsOneThatDoesNotExist(): void
    {
        $registry = $this->service(ProviderRegistry::class);
        $registry->register(new FakePackageDriver());
        try {
            $packages = $this->fakeServer('پکیجی', ['driver' => FakePackageDriver::KEY]);
            $off = $this->fakeServer('خاموش', ['is_active' => false]);
            $hidden = [$this->plain->id, $packages->id, $off->id];
            $bot = $this->agentBot();
            $bot->hideServers($hidden);
            $limited = CurrentBot::run($bot, fn(): Subscription => $this->mirrored($this->subscription($this->customer(['telegram_id' => 2001]), $this->plan(), $this->from, 'reza_1')));
            $this->loginAsAgent($bot);
            $answer = function (int $target) use ($limited): array {
                $response = $this->postJson("/api/agent/subscriptions/{$limited->id}/move", ['server_id' => $target]);

                return [$response->getStatusCode(), array_diff_key($this->decode($response), ['request_id' => 1])];
            };
            $staff = $this->panelActor('sara', PrincipalKind::Staff);
            $toStaff = fn(int $target): array => $this->refusedWith(fn() => $this->service(SubscriptionActions::class)->move($limited, $staff, $target, false));

            $none = $answer(9_999);
            self::assertSame([422, ['server_id' => ['سرور مقصد را انتخاب کنید.']]], [$none[0], $none[1]['errors'] ?? null]);
            foreach ($hidden as $server) {
                self::assertSame($none, $answer($server), "server {$server}: whatever it is, its name and why are not theirs to read");
                self::assertSame($none[1]['errors'], $toStaff($server), "server {$server}: nor an admin's of the shop's website");
            }
        } finally {
            $registry->unregister(FakePackageDriver::KEY);
        }
    }

    public function testTheOwnerMovesAnAgentsServiceOntoAServerKeptFromTheShop(): void
    {
        $bot = $this->agentBot();
        $bot->hideServers([$this->plain->id]);
        $service = CurrentBot::run($bot, fn(): Subscription => $this->mirrored($this->subscription($this->customer(['telegram_id' => 2001]), $this->plan(['traffic_gb' => 0]), $this->from, 'reza_1')));

        CurrentBot::run($bot, fn() => $this->service(SubscriptionActions::class)->move($service, $this->panelActor(), $this->plain->id, false));

        self::assertSame([$this->plain->id], self::serversOf($service));
    }

    public function testAPreviousOwnersPaidRenewalHoldsBackNoMove(): void
    {
        $service = $this->unlimited('ali_1');
        $limited = $this->plan(['name' => 'حجمی'], [$this->from]);
        $order = $this->service(OrderService::class)->createRenewal($this->ali, $service, $limited);
        $order->forceFill(['status' => OrderStatus::Paid])->save();
        $owner = $this->panelActor();
        $migrations = $this->service(ServerMigrations::class);
        $problem = fn(): ?string => $migrations->preview($this->from, ['target_server_id' => $this->plain->id])['target']['problem'] ?? null;
        $held = sprintf(ServerMigrations::NO_QUOTA, Persian::number(1));
        $this->assertRefusedForItself(sprintf(SubscriptionActions::NO_QUOTA_OPEN_RENEWAL, $order->id), $this->move($service, $this->plain));
        self::assertSame($held, $problem());

        // Handed on, the order can put no limit on it; handed back, it can again.
        $sara = $this->customer(['telegram_id' => 1002, 'username' => 'sara']);
        $transfers = $this->service(ServiceTransfers::class);
        $transfers->transfer($service->refresh(), $sara, $owner);
        self::assertSame(OrderStatus::Paid, Order::query()->findOrFail($order->id)->status, 'left for support');
        $handedOn = $problem();
        $transfers->transfer($service->refresh(), $this->ali, $owner);
        self::assertSame([null, $held], [$handedOn, $problem()]);

        $transfers->transfer($service->refresh(), $sara, $owner);
        self::assertSame(200, $this->move($service, $this->plain)->getStatusCode());
        self::assertSame([$this->plain->id], self::serversOf($service));
    }

    /**
     * A metered service, one with a traffic limit and two unlimited ones, in the order they are moved.
     *
     * @return array{Subscription, Subscription, Subscription, Subscription}
     */
    private function mixed(): array
    {
        return [
            $this->meteredService($this->ali, $this->usagePlan($this->from), $this->from, 'ali_m'),
            $this->mirrored($this->subscription($this->ali, $this->plan([], $this->from), $this->from, 'ali_l')),
            $this->unlimited('ali_1'),
            $this->unlimited('ali_2'),
        ];
    }

    private function unlimited(string $name): Subscription
    {
        return $this->mirrored($this->subscription($this->ali, $this->plan(['name' => 'نامحدود', 'traffic_gb' => 0], $this->from), $this->from, $name));
    }

    private function move(Subscription $service, Server $target, bool $leave = false): ResponseInterface
    {
        return $this->postJson("/api/admin/subscriptions/{$service->id}/move", ['server_id' => $target->id, 'leave_previous' => $leave]);
    }

    /** The move to the plain server is refused for `$why`, under `status` and nothing else: a selection goes on past it. */
    private function assertRefusedForItself(string $why, ResponseInterface $answer): void
    {
        self::assertSame([422, ['status' => ["«وایرگارد»: {$why}"]]], [$answer->getStatusCode(), $this->decode($answer)['errors'] ?? null]);
    }

    /** @return list<int> */
    private static function serversOf(Subscription ...$services): array
    {
        return array_values(array_map(static fn(Subscription $service): int => (int) $service->refresh()->server_id, $services));
    }
}

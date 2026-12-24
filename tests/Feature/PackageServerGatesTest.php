<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\CustomServices;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\RefundRefusedException;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\PanelFailedException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\PanelBalances;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Enums\PrizeState;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Exceptions\RewardUnavailableException;
use App\Modules\Rewards\Models\WheelSpin;
use App\Modules\Rewards\Services\LuckyWheel;
use App\Modules\Rewards\Services\Rewards;
use App\Modules\Rewards\Tasks\GiveGiftsTask;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\MigrationStatus;
use App\Modules\Subscriptions\Enums\TestRefusal;
use App\Modules\Subscriptions\Exceptions\TestAccountRefusedException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Subscriptions\Services\Grants;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\RefundedDeliveries;
use App\Modules\Subscriptions\Services\ServerMigrations;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Subscriptions\Services\TestAccounts;
use App\Modules\Subscriptions\Services\TestServers;
use App\Modules\Subscriptions\Tasks\SyncSubscriptionsTask;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakePackageDriver;
use Tests\Fakes\FakeProvider;
use Tests\Support\FakePackagePanel;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * A server that sells fixed packages (Capabilities::$packages) takes nothing that sets a service's traffic or end
 * directly: no extra traffic or devices, no staff or mass grant of traffic, days only where its panel adds them, no move
 * or migration from or onto it, no refund that takes a renewal or an extra back, no free test, no service the customer
 * builds — each refused in plain words, and left out of what the shop offers —, while a terms server goes on as before.
 * A server sells nothing while it delivers a username and password its connector gives none of, or while its panel
 * blocks the shop's account — which the 15-minute sync reads off every «پنل سفارشی» server, keeping the last answer when
 * a read fails.
 */
final class PackageServerGatesTest extends DatabaseTestCase
{
    private FakePackageDriver $packages;
    private Server $terms;
    private Server $package;
    private User $ali;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-08 12:00:00');
        $this->telegram();
        $this->terms = $this->sellingServer('آلمان');
        $this->packages = new FakePackageDriver();
        $this->service(ProviderRegistry::class)->register($this->packages);
        $this->package = $this->fakeServer('فروشنده', ['driver' => FakePackageDriver::KEY]);
        $this->inbound($this->package, 'pkg-15');
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $this->plan = $this->plan();
    }

    public function testAServiceOnAPackageServerBuysNoTrafficNorDevicesAndDaysOnlyWhereItsPanelAddsThem(): void
    {
        $this->extrasOnSale(['extra_devices_price' => '30000']);
        $onTerms = $this->subscription($this->ali, $this->plan, $this->terms, 'ali_1');
        $onPackage = $this->subscription($this->ali, $this->plan, $this->package, 'ali_2');
        $extras = $this->service(CustomerExtras::class);

        foreach (ExtraKind::cases() as $kind) {
            self::assertNull($extras->refusal($onTerms, $kind), "{$kind->value} on a terms server");
        }
        self::assertSame(
            [CustomerExtras::PACKAGE_TRAFFIC, CustomerExtras::PACKAGE_TIME, CustomerExtras::PACKAGE_DEVICES],
            [$extras->refusal($onPackage, ExtraKind::Traffic), $extras->refusal($onPackage, ExtraKind::Time), $extras->refusal($onPackage, ExtraKind::Devices)],
            'its panel claims a device limit: the packages alone refuse them',
        );
        $offers = $extras->offersFor([$onTerms, $onPackage]);
        self::assertNotContains(null, $offers[$onTerms->id]);
        self::assertSame(['traffic' => null, 'time' => null, 'devices' => null], $offers[$onPackage->id], 'none offered');
        self::assertSame(['status' => [CustomerExtras::PACKAGE_TRAFFIC]], $this->refusedWith(static fn() => $extras->quote($onPackage, ExtraKind::Traffic, 10)));

        $this->packages->addDays = true;
        self::assertNull($extras->refusal($onPackage, ExtraKind::Time), 'its panel adds days');
        self::assertNotNull($extras->offer($onPackage, ExtraKind::Time));
        self::assertSame(CustomerExtras::PACKAGE_TRAFFIC, $extras->refusal($onPackage, ExtraKind::Traffic));
    }

    public function testStaffGiveAServiceOnAPackageServerDaysAloneAndOnlyWhereItsPanelAddsThem(): void
    {
        $onTerms = $this->mirrored($this->subscription($this->ali, $this->plan, $this->terms, 'ali_1'));
        $onPackage = $this->mirrored($this->subscription($this->ali, $this->plan, $this->package, 'ali_2'));
        $actions = $this->service(SubscriptionActions::class);
        $owner = $this->panelActor();

        self::assertSame([true, false], [$actions->allowed($onTerms)['extend'], $actions->allowed($onPackage)['extend']]);
        self::assertSame(['status' => [SubscriptionActions::PACKAGE_EXTEND]], $this->refusedWith(static fn() => $actions->extend($onPackage, $owner, ['days' => 5, 'notify' => false])));

        $this->packages->addDays = true;
        self::assertTrue($actions->allowed($onPackage)['extend']);
        self::assertSame(['traffic_gb' => [SubscriptionActions::PACKAGE_TRAFFIC]], $this->refusedWith(static fn() => $actions->extend($onPackage, $owner, ['days' => 5, 'traffic_gb' => 10, 'notify' => false])));
        self::assertSame([], FakeProvider::$updated, 'no panel asked');

        $actions->extend($onTerms, $owner, ['days' => 5, 'traffic_gb' => 10, 'notify' => false]);
        self::assertSame(40 * Traffic::GIGABYTE, $onTerms->refresh()->traffic_limit_bytes);
    }

    public function testNoServiceMovesFromOrOntoAPackageServer(): void
    {
        $netherlands = $this->sellingServer('هلند');
        $onTerms = $this->mirrored($this->subscription($this->ali, $this->plan, $this->terms, 'ali_1'));
        $onPackage = $this->mirrored($this->subscription($this->ali, $this->plan, $this->package, 'ali_2'));
        $actions = $this->service(SubscriptionActions::class);
        $owner = $this->panelActor();

        self::assertSame([true, false], [$actions->allowed($onTerms)['move'], $actions->allowed($onPackage)['move']]);
        self::assertSame(['server_id' => ['«فروشنده»: ' . SubscriptionActions::PACKAGE_MOVE_TO]], $this->refusedWith(fn() => $actions->move($onTerms, $owner, $this->package->id, false)), 'about the target: a batch stops');
        self::assertSame(['status' => [SubscriptionActions::PACKAGE_MOVE_FROM]], $this->refusedWith(static fn() => $actions->move($onPackage, $owner, $netherlands->id, false)), 'about the service: a batch moves on');
        self::assertSame([], FakeProvider::$created);

        $actions->move($onTerms, $owner, $netherlands->id, false);
        self::assertSame($netherlands->id, $onTerms->refresh()->server_id);
    }

    public function testNoMigrationRunsFromOrOntoAPackageServer(): void
    {
        $netherlands = $this->sellingServer('هلند');
        $this->mirrored($this->subscription($this->ali, $this->plan, $this->terms, 'ali_1'));
        $this->mirrored($this->subscription($this->ali, $this->plan, $this->package, 'ali_2'));
        $migrations = $this->service(ServerMigrations::class);
        $owner = $this->panelActor();

        self::assertSame(SubscriptionActions::PACKAGE_MOVE_TO, $migrations->preview($this->terms, ['target_server_id' => $this->package->id])['target']['problem'] ?? null);
        self::assertSame(SubscriptionActions::PACKAGE_MOVE_FROM, $migrations->preview($this->package, ['target_server_id' => $netherlands->id])['target']['problem'] ?? null);
        self::assertSame(['problem' => null, 'room' => null], $migrations->preview($this->terms, ['target_server_id' => $netherlands->id])['target']);
        self::assertSame(['migration' => [SubscriptionActions::PACKAGE_MOVE_FROM]], $this->refusedWith(fn() => $migrations->start($this->package, ['target_server_id' => $netherlands->id, 'mode' => 'migrate'], $owner)));
        self::assertSame(['target_server_id' => ['«فروشنده»: ' . SubscriptionActions::PACKAGE_MOVE_TO]], $this->refusedWith(fn() => $migrations->start($this->terms, ['target_server_id' => $this->package->id, 'mode' => 'rescue'], $owner)));

        // A target that took to selling packages after the job started ends it before any panel is asked.
        $job = $migrations->start($this->terms, ['target_server_id' => $netherlands->id, 'mode' => 'migrate', 'notify' => false], $owner);
        $netherlands->forceFill(['driver' => FakePackageDriver::KEY])->save();
        $migrations->run($job);
        $job->refresh();
        self::assertSame([MigrationStatus::Failed, 'سرور مقصد «هلند»: ' . SubscriptionActions::PACKAGE_MOVE_TO, 0], [$job->status, $job->reason, $job->moved]);
        self::assertSame([], FakeProvider::$created);
    }

    public function testAGrantGivesAServiceOnAPackageServerNoTrafficAndDaysOnlyWhereItsPanelAddsThem(): void
    {
        $this->subscription($this->ali, $this->plan, $this->terms, 'ali_1');
        $this->subscription($this->ali, $this->plan, $this->package, 'ali_2');
        $grants = $this->service(Grants::class);
        $owner = $this->panelActor();

        self::assertSame(
            ['days' => [SubscriptionActions::PACKAGE_DAYS], 'traffic_gb' => [SubscriptionActions::PACKAGE_TRAFFIC]],
            $this->refusedWith(fn() => $grants->startOn($this->package, ['days' => 3, 'traffic_gb' => 5], $owner)),
        );
        self::assertSame(['running' => 0, 'unstarted' => 0], $grants->reach($this->package));
        $audience = $grants->audience();
        self::assertSame([$this->terms->id], array_column($audience['servers'], 'id'), 'a server whose services take no grant is no choice');
        self::assertSame(['running' => 1, 'unstarted' => 0], $audience['all']);

        // Everyone's: a part on the terms server alone.
        $everyone = $grants->start(['audience' => 'all', 'days' => 3, 'traffic_gb' => 5], $owner);
        self::assertSame([$this->terms->id], $everyone->parts()->pluck('server_id')->map(intval(...))->all());
        $grants->cancel($everyone);

        $this->packages->addDays = true;
        self::assertSame(['traffic_gb' => [SubscriptionActions::PACKAGE_TRAFFIC]], $this->refusedWith(fn() => $grants->startOn($this->package, ['days' => 3, 'traffic_gb' => 5], $owner)));
        self::assertSame(['running' => 1, 'unstarted' => 0], $grants->reach($this->package));
        self::assertSame([$this->terms->id, $this->package->id], array_column($grants->audience()['servers'], 'id'));
        $traffic = $grants->start(['audience' => 'all', 'traffic_gb' => 5], $owner);
        self::assertSame([$this->terms->id], $traffic->parts()->pluck('server_id')->map(intval(...))->all(), 'traffic reaches no package');
        self::assertSame(1, $grants->startOn($this->package, ['days' => 3], $owner)->total);
    }

    public function testDaysAPackagePanelMayHaveSoldThoughItsAnswerWasLostAreSaidSoAndNeverSentAgain(): void
    {
        $panel = $this->outgoingFake(FakePackagePanel::class);
        [$server, $service] = $this->packagePanelService();
        $grants = $this->service(Grants::class);
        $owner = $this->panelActor();

        $panel->loses = 'POST /clients/extend-plan';
        $part = $grants->startOn($server, ['days' => 3], $owner);
        $grants->runPart($part);
        $part->refresh();
        self::assertSame([0, 1, 'سرویس ' . $service->remote_name . ': ' . ProvisioningService::PACKAGE_MAYBE_BOUGHT], [$part->granted, $part->failed, $part->last_failure]);

        $server->forceFill(['last_error' => null])->save();
        $panel->loses = 'POST /clients/extend-plan';
        try {
            $this->service(SubscriptionActions::class)->extend($service->refresh(), $owner, ['days' => 3, 'notify' => false]);
            self::fail('Days whose answer was lost were taken for given.');
        } catch (PanelFailedException $e) {
            self::assertSame('پنل «Reseller»: ' . ProvisioningService::PACKAGE_MAYBE_BOUGHT, $e->getMessage());
        }
        self::assertCount(2, array_filter($panel->calls, static fn(string $call): bool => $call === 'POST /clients/extend-plan'), 'each sent once');
    }

    public function testDaysWonThatAPackagePanelMayHaveSoldStayUnsureForSupport(): void
    {
        $panel = $this->outgoingFake(FakePackagePanel::class);
        [$server, $service] = $this->packagePanelService();
        $this->wheelOn(['wheel_cost' => 5000]);
        $this->wheelPrize('۳ روز', ['kind' => RewardKind::Days, 'amount' => '3']);
        $winner = $this->wallet($service->user, '5000');
        $panel->loses = 'POST /clients/extend-plan';

        self::assertTrue($this->service(LuckyWheel::class)->spin($winner)->unsure());
        $server->forceFill(['last_error' => null])->save();
        Carbon::setTestNow(now()->addHours(2));
        $this->service(GiveGiftsTask::class)->run();
        $this->service(GiveGiftsTask::class)->run();

        self::assertSame([PrizeState::Unsure, '0.00'], [WheelSpin::query()->sole()->state(), $winner->balance()], 'it cannot be looked for: neither given nor given back');
        self::assertCount(1, array_filter($panel->calls, static fn(string $call): bool => $call === 'POST /clients/extend-plan'), 'sent once');
        self::assertSame(0, $this->db()->table('kept_gifts')->count(), 'nothing left to look for');
    }

    public function testDaysAPackagePanelMayHaveSoldStayUnsureThoughTheirServiceIsDeletedSince(): void
    {
        $panel = $this->outgoingFake(FakePackagePanel::class);
        [, $service] = $this->packagePanelService();
        $this->wheelOn(['wheel_cost' => 5000]);
        $this->wheelPrize('۳ روز', ['kind' => RewardKind::Days, 'amount' => '3']);
        $winner = $this->wallet($service->user, '5000');
        $panel->loses = 'POST /clients/extend-plan';
        self::assertTrue($this->service(LuckyWheel::class)->spin($winner)->unsure());

        $service->delete();
        Carbon::setTestNow(now()->addHours(2));
        $this->service(GiveGiftsTask::class)->run();

        self::assertSame([PrizeState::Unsure, '0.00'], [WheelSpin::query()->sole()->state(), $winner->balance()], 'support\'s: nobody can say it was not given');
        self::assertSame(0, $this->db()->table('kept_gifts')->count());
    }

    public function testAPrizeOfTrafficGoesToNoServiceOnAPackageServerAndOfDaysOnlyWhereItsPanelAddsThem(): void
    {
        $onTerms = $this->subscription($this->ali, $this->plan, $this->terms, 'ali_1');
        $onPackage = $this->subscription($this->ali, $this->plan, $this->package, 'ali_2');
        $rewards = $this->service(Rewards::class);

        self::assertSame($onTerms->id, $rewards->serviceFor($this->ali, Reward::traffic(5))?->id, 'the newest service that takes it');
        self::assertSame($onTerms->id, $rewards->serviceFor($this->ali, Reward::days(3))?->id);
        try {
            $rewards->give($this->ali, Reward::traffic(5), 'جایزه', $onPackage);
            self::fail('Prize traffic went to a package.');
        } catch (RewardUnavailableException $e) {
            self::assertSame(RewardUnavailableException::NO_SERVICE, $e->getMessage());
        }

        $this->packages->addDays = true;
        self::assertSame($onPackage->id, $rewards->serviceFor($this->ali, Reward::days(3))?->id, 'its panel adds days');
        self::assertSame($onTerms->id, $rewards->serviceFor($this->ali, Reward::traffic(5))?->id);
    }

    public function testARefundTakesNoRenewalOrExtraBackFromAServiceOnAPackageServer(): void
    {
        $this->extrasOnSale();
        $onTerms = $this->mirrored($this->subscription($this->ali, $this->plan, $this->terms, 'ali_1'));
        $extra = $this->paidExtra($onTerms, ExtraKind::Traffic, 10, '18000');
        $payments = $this->service(PaymentActions::class);
        self::assertTrue($payments->allowed($extra->payments()->firstOrFail())['refund']);
        $refunds = $this->service(RefundedDeliveries::class);
        self::assertSame('ali_1', $refunds->takeBack($extra, $this->panelActor()));
        self::assertSame(30 * Traffic::GIGABYTE, $onTerms->refresh()->traffic_limit_bytes, 'its 10 GB back');

        $onPackage = $this->mirrored($this->subscription($this->ali, $this->plan, $this->package, 'ali_2'));
        $renewal = Order::query()->create([
            'user_id' => $this->ali->id,
            'type' => OrderType::Renewal,
            'status' => OrderStatus::Fulfilled,
            'plan_id' => $this->plan->id,
            'server_id' => $this->package->id,
            'subscription_id' => $onPackage->id,
            'amount' => '120000.00',
            'fulfilled_at' => now(),
        ]);
        $paid = $this->cardPayment($renewal, $this->cardMethod(), ['status' => PaymentStatus::Paid, 'paid_at' => now()]);
        self::assertFalse($payments->allowed($paid)['refund'], 'no screen offers it');
        self::assertSame(['status' => [RefundedDeliveries::PACKAGE]], $this->refusedWith(fn() => $payments->refund($paid, $this->panelActor(), null)));
        try {
            $refunds->takeBack($renewal, $this->panelActor());
            self::fail('A renewal on a package server was taken back.');
        } catch (RefundRefusedException $e) {
            self::assertSame(RefundedDeliveries::PACKAGE, $e->getMessage(), 'nor does the take-back itself');
        }
        self::assertSame(PaymentStatus::Paid, $paid->refresh()->status, 'nothing refunded');
        self::assertNotContains('ali_2', FakeProvider::updatedNames(), 'its panel never asked');
        self::assertSame([], FakeProvider::$deleted);

        // As it says: the service deleted, the refund goes through in full.
        $this->service(SubscriptionActions::class)->delete($onPackage, $this->panelActor(), null, false);
        self::assertTrue($payments->allowed($paid->refresh())['refund']);
        $payments->refund($paid, $this->panelActor(), null);
        self::assertSame(PaymentStatus::Refunded, $paid->refresh()->status);

        // A purchase still takes its service with it.
        $bought = $this->mirrored($this->subscription($this->ali, $this->plan, $this->package, 'ali_3'));
        $purchase = $this->purchaseOrder($this->ali, $this->plan, $this->package, ['status' => OrderStatus::Fulfilled, 'subscription_id' => $bought->id, 'fulfilled_at' => now()]);
        self::assertSame('ali_3', $refunds->takeBack($purchase, $this->panelActor()));
        self::assertNull(Subscription::query()->find($bought->id));
    }

    public function testNoFreeTestIsGivenOnAPackageServer(): void
    {
        $this->botSettings('test_accounts', ['test_enabled' => true, 'test_per_user' => 1, 'test_period_days' => 0, 'test_daily_limit' => 0, 'test_newcomers_only' => false]);
        $this->terms->forceFill(['test_enabled' => true])->save();
        $this->terms->refresh();
        // Switched on before its connector sold packages.
        $this->package->forceFill(['test_enabled' => true])->save();
        $this->package->refresh();
        $servers = $this->service(TestServers::class);

        self::assertSame([$this->terms->id], array_map(static fn(array $choice): int => $choice['server']->id, $servers->choices()));
        self::assertNull($servers->choice($this->package->id));
        try {
            $this->service(TestAccounts::class)->issue($this->ali, $this->package->id);
            self::fail('A test was given on a package server.');
        } catch (TestAccountRefusedException $e) {
            self::assertSame(TestRefusal::NoServer, $e->reason);
        }
        self::assertSame([], FakeProvider::$created);

        $form = ['test_enabled' => true, 'test_traffic_mb' => 500, 'test_duration_hours' => 24, 'test_on_hold' => true];
        self::assertSame(['test_enabled' => [TestServers::PACKAGE]], $this->refusedWith(fn() => $servers->update($this->package, $form)));
        self::assertFalse($servers->update($this->package, ['test_enabled' => false] + $form)->refresh()->test_enabled, 'switched off it may be');
        self::assertTrue($servers->update($this->terms, $form)->refresh()->test_enabled);
    }

    public function testNoServiceIsBuiltOnAPackageServer(): void
    {
        self::assertSame(['custom_servers' => ['«فروشنده»: ' . CustomServices::PACKAGE]], $this->refusedWith(fn() => $this->customServicesOn([$this->terms, $this->package])), 'not one of the builder\'s');

        // One that took to selling packages after it was set is left out.
        $later = $this->sellingServer('فرانسه');
        $this->customServicesOn([$this->terms, $later]);
        $later->forceFill(['driver' => FakePackageDriver::KEY])->save();
        $custom = $this->service(CustomServices::class);

        self::assertSame([$this->terms->id], array_map(static fn(Server $server): int => $server->id, $custom->servers()));
        self::assertSame(['server_id' => [CustomServices::PACKAGE]], $this->refusedWith(static fn() => $custom->server($later->id)));
        self::assertSame($this->terms->id, $custom->server(null)->id, 'the only one there is');
    }

    public function testAServerSellsNothingWhileItsPanelBlocksTheShopOrItDeliversCredentialsItsConnectorGivesNone(): void
    {
        $readiness = $this->service(ServerReadiness::class);
        self::assertNull($readiness->problem($this->terms));

        foreach ([Delivery::Credentials, Delivery::SubscriptionCredentials] as $delivery) {
            $this->terms->forceFill(['meta' => ['delivery' => $delivery->value]]);
            self::assertSame(ServerService::NO_CREDENTIALS, $readiness->problem($this->terms), $delivery->value);
        }
        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true, configs: true, credentials: true);
        self::assertNull($readiness->problem($this->terms), 'its connector gives them');

        $this->terms->forceFill(['meta' => [PanelBalances::META => ['available' => '0', 'blocked' => true, 'read_at' => now()->toIso8601String()]]]);
        self::assertSame(ServerReadiness::BLOCKED, $readiness->problem($this->terms));
        $this->terms->forceFill(['meta' => [PanelBalances::META => ['available' => '90000', 'blocked' => false, 'read_at' => now()->toIso8601String()]]]);
        self::assertNull($readiness->problem($this->terms));
    }

    public function testTheSyncKeepsWhatACustomPanelSaysOfTheShopsAccountTheLastOneWhenAReadFails(): void
    {
        $panel = $this->outgoingFake(FakePackagePanel::class);
        $panel->wallet = 250_000;
        $raw = RecipeTest::packagePanel();
        $server = $this->packagePanelServer($raw);
        $readiness = $this->service(ServerReadiness::class);
        self::assertNull($readiness->problem($server), 'sold before anything is read');

        $this->sync();
        $read = now()->toIso8601String();
        self::assertSame(['available' => '1250000', 'blocked' => false, 'read_at' => $read], PanelBalances::of($server->refresh()), 'read with no service on it');
        self::assertNull($readiness->problem($server));

        $panel->blocked = true;
        Carbon::setTestNow(now()->addMinutes(15));
        $this->sync();
        self::assertSame(['available' => '1250000', 'blocked' => true, 'read_at' => now()->toIso8601String()], PanelBalances::of($server->refresh()));
        self::assertSame(ServerReadiness::BLOCKED, $readiness->problem($server));
        $blocked = PanelBalances::of($server);

        $panel->fails = 'GET /seller/balance';
        Carbon::setTestNow(now()->addMinutes(15));
        $this->sync();
        self::assertSame($blocked, PanelBalances::of($server->refresh()), 'a read that failed keeps the last one');

        // Paid up, it sells again.
        $panel->blocked = false;
        Carbon::setTestNow(now()->addMinutes(15));
        $this->sync();
        self::assertNull($readiness->problem($server->refresh()));

        // A recipe without the request keeps none.
        unset($raw['requests']['balance'], $raw['balance']);
        $server->forceFill(['meta' => ['recipe' => Recipe::parse($raw)->toArray()] + ($server->meta ?? [])])->save();
        $this->sync();
        self::assertNull(PanelBalances::of($server->refresh()));
        self::assertArrayHasKey('recipe', $server->meta ?? [], 'the rest of its settings kept');
    }

    /**
     * A «پنل سفارشی» server on the fake package panel by `$raw`, passed for its delivery (so it sells), no service on
     * it.
     *
     * @param array<string, mixed> $raw
     */
    private function packagePanelServer(array $raw): Server
    {
        $url = 'https://panel.example' . FakePackagePanel::BASE;
        $recipe = Recipe::parse($raw);

        return Server::query()->create([
            'name' => 'Reseller',
            'driver' => 'custom',
            'base_url' => $url,
            'api_token' => FakePackagePanel::TOKEN,
            'is_active' => true,
            'serves_subscriptions' => true,
            'meta' => ['recipe' => $recipe->toArray(), 'delivery' => Delivery::Subscription->value, CustomPass::META => CustomPass::fingerprint($recipe, $url, Delivery::Subscription)],
        ]);
    }

    /**
     * A service of the customer's sold on the fake package panel: its 15 GB package paired with a plan, bought by the
     * wallet.
     *
     * @return array{Server, Subscription}
     */
    private function packagePanelService(): array
    {
        $server = $this->packagePanelServer(RecipeTest::packagePanel());
        $servers = $this->service(ServerService::class);
        $servers->syncInbounds($server);
        $package = ServerInbound::query()->where('server_id', $server->id)->where('remote_key', FakePackagePanel::PLAN_15)->firstOrFail();
        $servers->setSelectable($package, true);
        $plan = $this->plan(['name' => 'Package 15', 'price' => '60000.00', 'traffic_gb' => 15, 'duration_hours' => 33 * 24, 'ip_limit' => 1]);
        $this->planEntry($plan, $server, [$package->id]);

        return [$server, $this->buy($this->ali, $plan, $server)->subscription ?? self::fail('no service')];
    }

    private function sync(): void
    {
        $this->service(SyncSubscriptionsTask::class)->run();
    }
}

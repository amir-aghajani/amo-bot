<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Drivers\Descriptor;
use App\Core\Exceptions\DomainRuleException;
use App\Core\Forms\Form;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\CustomServices;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Contracts\ShapedPerServer;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\CustomWaiver;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Exceptions\RewardUnavailableException;
use App\Modules\Rewards\Services\Eligibility;
use App\Modules\Rewards\Services\Rewards;
use App\Modules\Subscriptions\DTO\KeptMove;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\MigrationStatus;
use App\Modules\Subscriptions\Enums\RenewalRefusal;
use App\Modules\Subscriptions\Enums\TestRefusal;
use App\Modules\Subscriptions\Exceptions\TestAccountRefusedException;
use App\Modules\Subscriptions\Models\MigrationFailure;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\AutoRenewal;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\Grants;
use App\Modules\Subscriptions\Services\RefundedDeliveries;
use App\Modules\Subscriptions\Services\ServerMigrations;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Subscriptions\Services\TestAccounts;
use App\Modules\Subscriptions\Services\TestServers;
use App\Modules\Telegram\Admin\Sections\Owner\Servers\ServerWords;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Handlers\RenewalHandler;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Persian;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Fakes\FakeQuotalessDriver;
use Tests\Support\GiftRows;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * A server whose panel holds no client to a traffic limit (Capabilities::$quota false: a WireGuard panel that counts
 * traffic and cuts no one off) takes everything a server does except a traffic limit: no plan with one is attached to it,
 * sold, given or renewed by there, no service with one is built, moved or migrated onto it, no traffic is added on it, and
 * it gives no free test — each refused before anyone pays, in plain words, or left out of what the shop offers —, while
 * the same with unlimited traffic goes through. The fake panel would take a limit without a word: each refusal is the
 * shop's own.
 */
final class QuotalessServerGatesTest extends BotTestCase
{
    use GiftRows;

    private FakeQuotalessDriver $driver;
    private Server $normal;
    private Server $quotaless;
    private User $ali;
    /** A plan with a traffic limit, on the normal server and — from before its panel was known to hold none — the other. */
    private Plan $limited;
    /** One of unlimited traffic, on both. */
    private Plan $unlimited;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 12:00:00');
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->normal = $this->sellingServer('آلمان');
        $this->driver = new FakeQuotalessDriver();
        $this->service(ProviderRegistry::class)->register($this->driver);
        $this->quotaless = $this->fakeServer('وایرگارد', ['driver' => FakeQuotalessDriver::KEY]);
        $this->ali = $this->customer(['telegram_id' => 1001, 'username' => 'ali']);
        $this->limited = $this->plan(['name' => 'حجمی'], [$this->normal, $this->quotaless]);
        $this->unlimited = $this->plan(['name' => 'نامحدود', 'traffic_gb' => 0], [$this->normal, $this->quotaless]);
    }

    protected function tearDown(): void
    {
        $this->service(ProviderRegistry::class)->unregister(FakeQuotalessDriver::KEY);

        parent::tearDown();
    }

    public function testAPlanWithATrafficLimitIsSoldThereByNoDoorAndOneWithoutIs(): void
    {
        $selector = $this->service(ServerSelector::class);
        self::assertSame([$this->normal->id], self::serversOf($selector->choices($this->limited)), 'left out; its other server sells it');
        self::assertSame([$this->normal->id, $this->quotaless->id], self::serversOf($selector->choices($this->unlimited)));
        self::assertSame(ServerSelector::NO_QUOTA, $selector->problem($this->quotaless, $this->limited->servers()->where('server_id', $this->quotaless->id)->firstOrFail()), 'the owner is told why beside its name');
        self::assertNull($selector->problem($this->quotaless), 'nothing wrong with the server itself');

        $only = $this->plan(['name' => 'فقط آنجا'], $this->quotaless);
        self::assertArrayNotHasKey($only->id, $selector->offers(Plan::query()->get()), 'customers are not shown it');
        self::assertArrayHasKey($this->unlimited->id, $selector->offers(Plan::query()->get()));
        self::assertSame("هیچ‌کدام از سرورهای پلن «{$only->name}» الان در دسترس نیست.", self::refusal(static fn() => $selector->resolve($only, null)), 'as any plan with no server able to sell it');
        self::assertStringContainsString("برای پلن «{$this->limited->name}» در دسترس نیست", self::refusal(fn() => $selector->resolve($this->limited, $this->quotaless->id)));

        self::assertSame($this->quotaless->id, $this->buy($this->ali, $this->unlimited, $this->quotaless)->subscription?->server_id);
        self::assertSame([0], array_map(static fn(array $made): int => $made['spec']->totalBytes, FakeProvider::$created));
    }

    public function testTheWireGuardConnectorsOwnServerIsHeldToTheSame(): void
    {
        $server = $this->panelServer('WG', ['driver' => 'wg-easy', 'base_url' => 'https://vpn.example', 'username' => 'admin', 'password' => 'a long password', 'serves_subscriptions' => false, 'meta' => ['delivery' => 'configs']]);
        $selector = $this->service(ServerSelector::class);

        self::assertSame([], $selector->choices($this->plan(['name' => 'یک'], $server)));
        self::assertCount(1, $selector->choices($this->plan(['name' => 'دو', 'traffic_gb' => 0], $server)));
        self::assertTrue($this->service(ProviderRegistry::class)->capabilities($server)->traits()['no_quota'] ?? false);
        self::assertArrayNotHasKey('no_quota', $this->service(ProviderRegistry::class)->capabilities($this->normal)->traits(), 'said only when so');
    }

    public function testACustomPanelWhoseRecipeSendsNoTrafficLimitIsHeldToTheSameAndWhatItCarriesStays(): void
    {
        $recipe = RecipeTest::marzban();
        $server = $this->panelServer('CP', ['driver' => 'custom', 'base_url' => 'https://panel.example', 'username' => 'admin', 'password' => 'p', 'serves_subscriptions' => true, 'meta' => self::soldUntried($recipe)]);
        $limited = $this->plan(['name' => 'یک'], $server);
        $selector = $this->service(ServerSelector::class);
        self::assertCount(1, $selector->choices($limited), 'its recipe sends the limit');
        $service = $this->subscription($this->ali, $limited, $server, 'ali_1');

        // Saved without the limit, to sell without the full test, which would have caught it.
        foreach (['create', 'update', 'create_on_hold'] as $key) {
            $recipe['requests'][$key]['body']['json'] = str_replace('"data_limit": "{{traffic_bytes}}",', '', $recipe['requests'][$key]['body']['json']);
        }
        $server->forceFill(['meta' => self::soldUntried($recipe)])->save();

        self::assertSame([], $selector->choices($limited));
        self::assertNull($selector->problem($server->refresh()), 'the server itself sells');
        self::assertCount(1, $selector->choices($this->plan(['name' => 'دو', 'traffic_gb' => 0], $server)));
        $service->setRelation('server', $server);
        $extras = $this->service(CustomerExtras::class);
        self::assertSame([CustomerExtras::NO_QUOTA, null], [$extras->refusal($service, ExtraKind::Traffic), $extras->refusal($service, ExtraKind::Time)], 'no more traffic on a service sold before; days are');
        $allowed = $this->service(SubscriptionActions::class)->allowed($service);
        self::assertSame([true, true, true], [$allowed['disable'], $allowed['move'], $allowed['extend']], 'all else of it goes on');
    }

    public function testAnOrderPaidAllTheSameFailsWithTheReasonAndNoPanelIsAsked(): void
    {
        $order = $this->purchaseOrder($this->ali, $this->limited, $this->quotaless);
        $this->paidByCard($order);
        self::assertSame([OrderStatus::Failed, '«وایرگارد»: ' . ServerSelector::NO_QUOTA], [$order->refresh()->status, $order->notes], 'support reads why');

        $service = $this->mirrored($this->subscription($this->ali, $this->unlimited, $this->quotaless, 'ali_1'));
        $this->service(WalletService::class)->credit($this->ali, '500000', 'test');
        $renewal = $this->service(OrderService::class)->createRenewal($this->ali, $service, $this->limited);
        $this->service(PaymentService::class)->createForOrder($renewal, $this->walletMethod());

        self::assertSame([OrderStatus::Failed, ServerSelector::NO_QUOTA_RENEWAL], [$renewal->refresh()->status, $renewal->notes]);
        self::assertSame([[], []], [FakeProvider::$created, FakeProvider::$updated]);
        self::assertSame(0, $service->refresh()->traffic_limit_bytes);
    }

    public function testThePlansFormRefusesATrafficLimitOnTheServerAndSaysWhatToDo(): void
    {
        $plans = $this->service(PlanService::class);
        $form = fn(string $gb): array => ['name' => 'تازه', 'price' => '60000', 'duration_hours' => 720, 'traffic_gb' => $gb, 'ip_limit' => 1, 'servers' => [['server_id' => $this->quotaless->id, 'all_inbounds' => true]]];
        $refused = ['servers' => ['«وایرگارد»: ' . ServerSelector::NO_QUOTA]];

        self::assertSame($refused, $this->refusedWith(static fn() => $plans->create($form('30'))), 'the server on a limited plan');
        $made = $plans->create($form('0'));
        self::assertSame($refused, $this->refusedWith(static fn() => $plans->update($made, ['updated_at' => $made->updated_at?->toIso8601String()] + $form('0.5'))), 'a limit on a plan attached to it');
        self::assertSame(0.0, (float) $made->refresh()->traffic_gb);

        $options = array_column($plans->options()['servers'], null, 'id');
        self::assertTrue($options[$this->quotaless->id]['no_quota']);
        self::assertArrayNotHasKey('no_quota', $options[$this->normal->id], 'said only when so');
        $entries = array_column($plans->present($this->limited)['servers'], 'unsellable_reason');
        self::assertSame([null, ServerSelector::NO_QUOTA], $entries, 'one attached before says why');
    }

    public function testTheBotsPlanScreensLeaveTheServerOutOfALimitedPlansAndSayWhy(): void
    {
        $this->owner();
        $limited = $this->plan(['name' => 'دیگر'], $this->normal);

        $this->tapAs(Nav::to('ple', 'edit', $limited->id));
        $this->tapAs(Nav::to('ple', 'sum', 'servers'));
        $this->tapAs(Nav::to('pls', 'show'));
        self::assertStringContainsString('۱ سرور برای این پلن نیست، چون پنلش حجم را محدود نمی‌کند.', Fmt::plain($this->said()[0]));
        $this->tapAs(Nav::to('pls', 'add'));
        self::assertNotContains(Nav::to('pls', 'pick', $this->quotaless->id), $this->callbacks(0));
        $this->tapAs(Nav::to('pls', 'all', $this->quotaless->id));
        self::assertSame(ServerSelector::NO_QUOTA, $this->popup(), 'an older button');

        $this->tapAs(Nav::to('ple', 'edit', $this->limited->id));
        $this->tapAs(Nav::to('pls', 'show'));
        self::assertStringContainsString('⚠️ ' . ServerSelector::NO_QUOTA, $this->said()[0], 'one on it already');

        $unlimited = $this->plan(['name' => 'باز', 'traffic_gb' => 0], $this->normal);
        $this->tapAs(Nav::to('ple', 'edit', $unlimited->id));
        $this->tapAs(Nav::to('pls', 'add'));
        self::assertContains(Nav::to('pls', 'pick', $this->quotaless->id), $this->callbacks(0));
    }

    public function testTheBotsServerScreensSayWhatTheServerTakes(): void
    {
        $this->owner();
        $service = $this->subscription($this->ali, $this->limited, $this->normal, 'ali_1');

        $this->tapAs(Nav::to('svv', 'show', $this->quotaless->id));
        self::assertStringContainsString(ServerWords::NO_QUOTA, $this->said()[0]);
        self::assertStringNotContainsString('اکانت تست', implode("\n", $this->buttonLabels(0)));

        $this->tapAs(Nav::to('svgn', 'new', $this->quotaless->id));
        $this->sayAs('۲');
        self::assertStringContainsString('دلیل', implode("\n", $this->said()), 'the reason next: no traffic asked');

        $this->tapAs(Nav::to('sbv', 'mv', $service->id));
        self::assertStringContainsString('وایرگارد · ۰ فعال · فقط حجم نامحدود', implode("\n", $this->buttonLabels(0)));

        $this->tapAs(Nav::to('css', 'e', 8));
        $labels = implode("\n", $this->buttonLabels(0));
        self::assertStringContainsString('آلمان', $labels);
        self::assertStringNotContainsString('وایرگارد', $labels, 'nothing is built on it');
    }

    public function testStaffMakeAServiceThereOnlyOfUnlimitedTraffic(): void
    {
        $orders = $this->service(ManualOrders::class);
        $make = fn(array $what): Order => $orders->make($this->ali, $this->panelActor(), $what + ['server_id' => $this->quotaless->id, 'payment' => 'free'], bin2hex(random_bytes(8)));

        self::assertSame('«وایرگارد»: ' . ServerSelector::NO_QUOTA, self::refusal(fn() => $make(['plan_id' => $this->limited->id])));
        self::assertSame('«وایرگارد»: ' . ServerSelector::NO_QUOTA_BUILT, self::refusal(static fn() => $make(['traffic_gb' => 10, 'days' => 30, 'devices' => 1])));
        self::assertSame([[], 0], [FakeProvider::$created, Order::query()->count()], 'nothing ordered');

        self::assertSame(OrderStatus::Fulfilled, $make(['plan_id' => $this->unlimited->id])->status);
        self::assertSame(OrderStatus::Fulfilled, $make(['traffic_gb' => 0, 'days' => 30, 'devices' => 1])->status, 'its own numbers, of unlimited traffic');
    }

    public function testNoGiftOrPrizeMakesALimitedServiceThere(): void
    {
        $only = $this->plan(['name' => 'فقط آنجا'], $this->quotaless);
        $free = $this->plan(['name' => 'باز', 'traffic_gb' => 0], $this->quotaless);
        $givable = $this->service(Eligibility::class)->givable($this->ali, ['limited' => Reward::plan($only), 'unlimited' => Reward::plan($free)]);

        self::assertSame(['unlimited'], array_keys($givable));
        try {
            $this->service(Rewards::class)->give($this->ali, Reward::plan($only), 'جایزه');
            self::fail('A limited plan was given there.');
        } catch (RewardUnavailableException) {
            self::assertSame([], FakeProvider::$created);
        }
        self::assertSame(OrderStatus::Fulfilled, $this->service(Rewards::class)->give($this->ali, Reward::plan($free), 'جایزه')->order?->status);
    }

    public function testNoServiceIsBuiltThere(): void
    {
        self::assertSame(['custom_servers' => ['«وایرگارد»: ' . CustomServices::NO_QUOTA]], $this->refusedWith(fn() => $this->customServicesOn([$this->normal, $this->quotaless])), 'not one of the builder\'s');

        // One that turned into such a server after it was set is left out.
        $later = $this->sellingServer('فرانسه');
        $this->customServicesOn([$this->normal, $later]);
        $later->forceFill(['driver' => FakeQuotalessDriver::KEY])->save();
        $custom = $this->service(CustomServices::class);
        self::assertSame([$this->normal->id], array_map(static fn(Server $server): int => $server->id, $custom->servers()));
        self::assertSame(['server_id' => [CustomServices::SERVER_UNAVAILABLE]], $this->refusedWith(static fn() => $custom->server($later->id)), 'a customer reads of no panel');
    }

    public function testAServiceWithoutAPlanRenewsThereByAPlanAndNeverByAPackageItsCustomerBuilds(): void
    {
        $this->customServicesOn([$this->normal]);
        $renewals = $this->service(CustomerRenewal::class);
        $there = $this->claimedSubscription($this->ali, $this->quotaless, 'c_1', ['traffic_limit_bytes' => 0]);
        $elsewhere = $this->claimedSubscription($this->ali, $this->normal, 'c_2');
        self::assertSame([false, true], [$renewals->buildable($there), $renewals->buildable($elsewhere)]);

        $picks = $renewals->picksFor([$there, $elsewhere]);
        self::assertSame([$this->unlimited->id], $picks[$there->id]?->modelKeys(), 'the plans of unlimited traffic there are its list');
        self::assertNull($picks[$elsewhere->id], 'a built package may renew it as well');
        self::assertSame([$there->id => true, $elsewhere->id => true], $renewals->pickable([$there, $elsewhere]));

        $this->unlimited->forceFill(['is_active' => false])->save();
        self::assertSame([$there->id => false, $elsewhere->id => true], $renewals->pickable([$there, $elsewhere]), 'nothing left to pick there');
    }

    public function testABuiltServicePaidForBeforeItsServerHeldNoLimitFailsWithTheReason(): void
    {
        $later = $this->sellingServer('فرانسه');
        $this->customServicesOn([$later]);
        $payment = $this->receipt($this->cardPayment($this->service(OrderService::class)->openCustomPurchase($this->ali, 10, 30, $later), $this->cardMethod()));
        // Its receipt waits while the server becomes one, as a custom panel does by a recipe that sends no limit.
        $later->forceFill(['driver' => FakeQuotalessDriver::KEY])->save();
        $this->service(PaymentService::class)->approve($payment, 'admin');

        $order = Order::query()->sole();
        self::assertSame([OrderStatus::Failed, '«فرانسه»: ' . ServerSelector::NO_QUOTA_BUILT], [$order->status, $order->notes], 'support reads why');
        self::assertSame([[], 0], [FakeProvider::$created, Subscription::query()->count()]);
    }

    public function testNoFreeTestIsGivenThere(): void
    {
        $this->botSettings('test_accounts', ['test_enabled' => true, 'test_per_user' => 1, 'test_period_days' => 0, 'test_daily_limit' => 0, 'test_newcomers_only' => false]);
        foreach ([$this->normal, $this->quotaless] as $server) {
            $server->forceFill(['test_enabled' => true])->save();
            $server->refresh();
        }
        $servers = $this->service(TestServers::class);

        self::assertSame([$this->normal->id], self::serversOf($servers->choices()));
        try {
            $this->service(TestAccounts::class)->issue($this->ali, $this->quotaless->id);
            self::fail('A test was given there.');
        } catch (TestAccountRefusedException $e) {
            self::assertSame(TestRefusal::NoServer, $e->reason);
        }
        self::assertSame([], FakeProvider::$created);

        $form = ['test_enabled' => true, 'test_traffic_mb' => 500, 'test_duration_hours' => 24, 'test_on_hold' => true];
        self::assertSame(['test_enabled' => [TestServers::NO_QUOTA]], $this->refusedWith(fn() => $servers->update($this->quotaless, $form)));
        self::assertFalse($servers->update($this->quotaless, ['test_enabled' => false] + $form)->refresh()->test_enabled, 'switched off it may be');
        self::assertTrue($servers->update($this->normal, $form)->refresh()->test_enabled);
    }

    public function testAServiceThereRenewsOnlyByAPlanOfUnlimitedTraffic(): void
    {
        $renewals = $this->service(CustomerRenewal::class);
        $claimed = $this->claimedSubscription($this->ali, $this->quotaless, 'c_1', ['traffic_limit_bytes' => 0]);
        $onNormal = $this->claimedSubscription($this->ali, $this->normal, 'c_2');
        self::assertSame([$this->unlimited->id], $renewals->choices($claimed)->modelKeys(), 'the limited one is not among its plans');
        self::assertSame([$this->limited->id, $this->unlimited->id], $renewals->choices($onNormal)->modelKeys());
        self::assertSame(RenewalRefusal::PlanNotOffered, $renewals->refusal($claimed, $this->limited->id));
        self::assertNotNull($renewals->preview($claimed, $this->unlimited->id));

        // Its own plan given a limit since: another renews it, never that one, by hand or by itself.
        $own = $this->subscription($this->ali, $this->unlimited, $this->quotaless, 'ali_1');
        $stale = $this->subscription($this->ali, $this->limited, $this->quotaless, 'ali_2', ['traffic_limit_bytes' => 0]);
        self::assertSame($this->unlimited->id, $renewals->planFor($own)?->id);
        self::assertNull($renewals->planFor($stale));
        self::assertSame([$this->unlimited->id], $renewals->choices($stale)->modelKeys());
        $auto = $this->service(AutoRenewal::class);
        $this->walletMethod();
        self::assertSame([true, false], [$auto->renews($own, $auto->wallet()), $auto->renews($stale, $auto->wallet())]);

        $this->mirrored($own);
        $this->renew($own);
        self::assertSame([0, '2027-02-26 12:00:00'], [$own->traffic_limit_bytes, $own->expires_at?->format('Y-m-d H:i:s')]);
    }

    public function testNoTrafficIsAddedToAServiceThereByAnyDoorAndDaysAre(): void
    {
        $this->extrasOnSale();
        $service = $this->mirrored($this->subscription($this->ali, $this->unlimited, $this->quotaless, 'ali_1'));
        $extras = $this->service(CustomerExtras::class);
        self::assertSame([CustomerExtras::UNLIMITED, null], [$extras->refusal($service, ExtraKind::Traffic), $extras->refusal($service, ExtraKind::Time)]);

        // A row that says it has a limit all the same (its server's panel was another before): the server refuses.
        $stale = $this->subscription($this->ali, $this->limited, $this->quotaless, 'ali_2');
        self::assertSame(CustomerExtras::NO_QUOTA, $extras->refusal($stale, ExtraKind::Traffic));
        $rewards = $this->service(Rewards::class);
        self::assertNull($rewards->serviceFor($this->ali, Reward::traffic(5)));
        self::assertSame($stale->id, $rewards->serviceFor($this->ali, Reward::days(3))?->id);

        $actions = $this->service(SubscriptionActions::class);
        $owner = $this->panelActor();
        self::assertSame(['traffic_gb' => [SubscriptionActions::NO_QUOTA_TRAFFIC]], $this->refusedWith(static fn() => $actions->extend($stale, $owner, ['traffic_gb' => 10, 'notify' => false])));
        self::assertArrayHasKey('traffic_gb', $this->refusedWith(static fn() => $actions->extend($service, $owner, ['traffic_gb' => 10, 'notify' => false])));
        $actions->extend($service, $owner, ['days' => 5, 'notify' => false]);
        self::assertSame([0, '2027-02-01 12:00:00'], [$service->refresh()->traffic_limit_bytes, $service->expires_at?->format('Y-m-d H:i:s')]);
    }

    public function testAGrantGivesTheServicesThereDaysAlone(): void
    {
        $this->subscription($this->ali, $this->limited, $this->normal, 'ali_1');
        $this->subscription($this->ali, $this->unlimited, $this->quotaless, 'ali_2');
        $grants = $this->service(Grants::class);
        $owner = $this->panelActor();

        self::assertSame(['traffic_gb' => [SubscriptionActions::NO_QUOTA_TRAFFIC]], $this->refusedWith(fn() => $grants->startOn($this->quotaless, ['days' => 3, 'traffic_gb' => 5], $owner)));
        $everyone = $grants->start(['audience' => 'all', 'traffic_gb' => 5], $owner);
        self::assertSame([$this->normal->id], $everyone->parts()->pluck('server_id')->map(intval(...))->all(), 'traffic for everyone passes it by');
        self::assertSame(1, $grants->startOn($this->quotaless, ['days' => 3], $owner)->total);
    }

    public function testAServiceWithATrafficLimitIsNotMovedThereAndAnUnlimitedOneIs(): void
    {
        $limited = $this->mirrored($this->subscription($this->ali, $this->limited, $this->normal, 'ali_1'));
        // Its plan has a limit now; the service itself has none, and that is what counts.
        $unlimited = $this->mirrored($this->subscription($this->ali, $this->limited, $this->normal, 'ali_2', ['traffic_limit_bytes' => 0]));
        $actions = $this->service(SubscriptionActions::class);
        $owner = $this->panelActor();

        self::assertSame(['status' => ['«وایرگارد»: ' . ServerSelector::NO_QUOTA_MOVE]], $this->refusedWith(fn() => $actions->move($limited, $owner, $this->quotaless->id, false)), 'about the service: a batch moves on');
        self::assertSame('«وایرگارد»: ' . ServerSelector::NO_QUOTA_MOVE, self::refusal(fn() => $this->service(ServerSelector::class)->moveTarget($this->limited, $this->quotaless, limited: true)), 'the move itself says so too');
        self::assertSame([[], $this->normal->id], [FakeProvider::$created, $limited->refresh()->server_id]);

        $actions->move($unlimited, $owner, $this->quotaless->id, false);
        self::assertSame($this->quotaless->id, $unlimited->refresh()->server_id);
        $actions->move($unlimited, $owner, $this->normal->id, false);
        self::assertSame($this->normal->id, $unlimited->refresh()->server_id, 'and off it again');
    }

    public function testAMigrationThereTakesOnlyServicesOfUnlimitedTraffic(): void
    {
        $this->mirrored($this->subscription($this->ali, $this->limited, $this->normal, 'ali_1'));
        $free = $this->mirrored($this->subscription($this->ali, $this->unlimited, $this->normal, 'ali_2'));
        $second = $this->mirrored($this->subscription($this->ali, $this->unlimited, $this->normal, 'ali_3'));
        $migrations = $this->service(ServerMigrations::class);
        $owner = $this->panelActor();
        $refused = sprintf(ServerMigrations::NO_QUOTA, Persian::number(1));
        $onto = ['target_server_id' => $this->quotaless->id];

        self::assertSame($refused, $migrations->preview($this->normal, $onto)['target']['problem'] ?? null);
        self::assertSame(['target_server_id' => ["«وایرگارد»: {$refused}"]], $this->refusedWith(fn() => $migrations->start($this->normal, $onto + ['mode' => 'migrate'], $owner)));
        $chosen = $onto + ['plan_ids' => [$this->unlimited->id]];
        self::assertNull($migrations->preview($this->normal, $chosen)['target']['problem'] ?? null, 'narrowed to unlimited plans it goes');

        // One given a limit after the job started fails alone, with why; the rest go.
        $job = $migrations->start($this->normal, $chosen + ['mode' => 'migrate', 'notify' => false], $owner);
        $second->forceFill(['traffic_limit_bytes' => 5 * Traffic::GIGABYTE])->save();
        $migrations->run($job);
        $job->refresh();
        self::assertSame([MigrationStatus::Done, 1, 1], [$job->status, $job->moved, $job->failed]);
        self::assertSame('«وایرگارد»: ' . ServerSelector::NO_QUOTA_MOVE, MigrationFailure::query()->sole()->reason);
        self::assertSame([$this->quotaless->id, $this->normal->id], [$free->refresh()->server_id, $second->refresh()->server_id]);
    }

    public function testAServiceWithALimitedRenewalNotFinishedWithGoesThereByNeitherMoveNorMigration(): void
    {
        $service = $this->mirrored($this->subscription($this->ali, $this->unlimited, $this->normal, 'ali_1'));
        $other = $this->mirrored($this->subscription($this->ali, $this->unlimited, $this->normal, 'ali_2'));
        $actions = $this->service(SubscriptionActions::class);
        $migrations = $this->service(ServerMigrations::class);
        $owner = $this->panelActor();
        $onto = ['target_server_id' => $this->quotaless->id];
        $renewed = fn(Plan $plan, Subscription $on): Order => $this->service(OrderService::class)->createRenewal($this->ali, $on, $plan);

        $unlimited = $renewed($this->unlimited, $service);
        self::assertNull($migrations->preview($this->normal, $onto)['target']['problem'] ?? null, 'a renewal of unlimited traffic is no matter');
        // A job under way as the renewal is ordered: the service fails at its turn, the other goes.
        $job = $migrations->start($this->normal, $onto + ['mode' => 'migrate', 'notify' => false], $owner);
        $order = $renewed($this->limited, $service);
        $why = '«وایرگارد»: ' . sprintf(SubscriptionActions::NO_QUOTA_OPEN_RENEWAL, $order->id);
        $migrations->run($job);
        self::assertSame([MigrationStatus::Done, 1, 1], [$job->refresh()->status, $job->moved, $job->failed]);
        self::assertSame($why, MigrationFailure::query()->sole()->reason);
        self::assertSame([$this->normal->id, $this->quotaless->id], [$service->refresh()->server_id, $other->refresh()->server_id]);

        $payment = $this->receipt($this->cardPayment($order, $this->cardMethod()));
        self::assertSame(['status' => [$why]], $this->refusedWith(fn() => $actions->move($service, $owner, $this->quotaless->id, false)), 'its receipt waits');
        self::assertSame(sprintf(ServerMigrations::NO_QUOTA, Persian::number(1)), $migrations->preview($this->normal, $onto)['target']['problem'] ?? null);

        // The order over, the service goes.
        $this->service(PaymentActions::class)->reject($payment, $owner, null);
        $order->refresh();
        if ($order->status === OrderStatus::Pending) {
            $this->service(OrderActions::class)->cancel($order, $owner, null);
        }
        self::assertSame(OrderStatus::Cancelled, $order->refresh()->status);
        $actions->move($service, $owner, $this->quotaless->id, false);
        self::assertSame([$this->quotaless->id, OrderStatus::Pending], [$service->refresh()->server_id, $unlimited->refresh()->status]);
    }

    public function testALimitThatComesToAServiceAsItsMoveBeginsStopsTheMoveWithItsReason(): void
    {
        $actions = $this->service(SubscriptionActions::class);
        $migrations = $this->service(ServerMigrations::class);
        $owner = $this->panelActor();
        $service = fn(string $name): Subscription => $this->mirrored($this->subscription($this->ali, $this->unlimited, $this->normal, $name));
        // Nothing in the shop's row says so: its panel's word gives it a limit as the move reads it.
        $raised = function (Subscription $service): string {
            $panel = clone $service;
            $this->mirrored($panel->forceFill(['traffic_limit_bytes' => 5 * Traffic::GIGABYTE]));

            return ServerSelector::NO_QUOTA_MOVE;
        };
        // A renewal ordered while the old panel is asked, the first check passed.
        $ordered = function (Subscription $service): string {
            $order = null;
            FakeProvider::$onCall = function () use ($service, &$order): void {
                $order ??= $this->service(OrderService::class)->createRenewal($this->ali, $service, $this->limited);
            };

            return sprintf(SubscriptionActions::NO_QUOTA_OPEN_RENEWAL, (int) Order::query()->max('id') + 1);
        };

        foreach (['raised' => $raised, 'ordered' => $ordered] as $case => $comes) {
            $moved = $service("{$case}_1");
            $why = '«وایرگارد»: ' . $comes($moved);
            self::assertSame($why, self::refusal(fn() => $actions->move($moved, $owner, $this->quotaless->id, false)), "{$case}, moved by hand");
            FakeProvider::$onCall = null;
            $moved->delete();

            $migrated = $service("{$case}_2");
            $job = $migrations->start($this->normal, ['target_server_id' => $this->quotaless->id, 'mode' => 'migrate', 'notify' => false], $owner);
            $why = '«وایرگارد»: ' . $comes($migrated);
            $migrations->run($job);
            FakeProvider::$onCall = null;
            self::assertSame([MigrationStatus::Done, 0, 1, 0], [$job->refresh()->status, $job->moved, $job->failed, $job->skipped], "{$case}, migrated");
            self::assertSame($why, MigrationFailure::query()->where('migration_id', $job->id)->sole()->reason);
            self::assertSame($this->normal->id, $migrated->refresh()->server_id);
            $migrated->delete();
        }
        self::assertSame([[], []], [FakeProvider::$created, FakeProvider::$deleted], 'no client made nor taken');
    }

    public function testAServiceThereIsMadeAnewWhereItIsThoughALimitedRenewalOfItIsOpen(): void
    {
        $service = $this->mirrored($this->subscription($this->ali, $this->unlimited, $this->quotaless, 'ali_1'));
        $this->service(OrderService::class)->createRenewal($this->ali, $service, $this->limited);
        $service->forceFill(['moving' => (new KeptMove($this->normal->id, 'ali_1', 0, 0, null, null, null, 0, null, true))->toArray()])->save();
        FakeProvider::$down = [$this->normal->id];
        $this->normal->forceFill(['last_error' => 'خاموش', 'last_checked_at' => now()])->save();

        $this->service(SubscriptionActions::class)->move($service->refresh(), $this->panelActor(), $this->quotaless->id, true);

        self::assertSame([$this->quotaless->id, null], [$service->refresh()->server_id, $service->getRawOriginal('moving')]);
        self::assertNotSame('ali_1', $service->remote_name, 'a move cut short, finished on the server it is on');
    }

    public function testTheBotsCustomerBuysAndRenewsThereOnlyByAPlanOfUnlimitedTraffic(): void
    {
        $only = $this->plan(['name' => 'فقط آنجا', 'traffic_gb' => 0], $this->quotaless);
        $ali = $this->wallet($this->customer(), '500000');
        $wallet = $this->walletMethod();
        // A checkout drawn while the plan could be sold there, its button tapped once it has a limit; then as it should be.
        $this->send($this->tap($this->checkoutOf($only, $this->quotaless)));
        $pay = $this->payButton($only, $this->quotaless, $wallet);
        self::assertContains($pay, $this->callbacks(0));
        $only->forceFill(['traffic_gb' => 30])->save();
        $this->send($this->tap($pay));
        self::assertSame([0, '500000.00'], [Order::query()->count(), $ali->balance()], 'an old button orders nothing');
        $this->send($this->tap($this->checkoutOf($only, $this->quotaless)));
        self::assertNotContains($pay, $this->offered());

        $only->forceFill(['traffic_gb' => 0])->save();
        $this->send($this->tap($this->checkoutOf($only, $this->quotaless)));
        $this->send($this->tap($pay));
        $service = Subscription::query()->where('user_id', $ali->id)->sole();
        self::assertSame([$this->quotaless->id, 0, '380000.00'], [$service->server_id, $service->traffic_limit_bytes, $ali->balance()]);

        // Its renewal on that plan, the same way.
        $this->send($this->tap(RenewalHandler::checkoutCallback($service->id)));
        $renew = array_values(array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, RenewalHandler::payCallback($service->id, 0, $wallet->id))))[0] ?? self::fail('no way to pay the renewal');
        $only->forceFill(['traffic_gb' => 30])->save();
        $this->send($this->tap($renew));
        self::assertSame([1, '380000.00'], [Order::query()->count(), $ali->balance()], 'an old button renews nothing');
        $this->send($this->tap(RenewalHandler::checkoutCallback($service->id)));
        self::assertNotContains($renew, $this->callbacks(0));
        $picks = array_filter($this->callbacks(0), static fn(string $data): bool => str_starts_with($data, RenewalHandler::PREFIX));
        self::assertSame([RenewalHandler::checkoutCallback($service->id, 0, $this->unlimited->id)], array_values($picks), 'the plans to pick from: the one without a limit');

        $only->forceFill(['traffic_gb' => 0])->save();
        $this->send($this->tap(RenewalHandler::checkoutCallback($service->id)));
        $this->send($this->tap($renew));
        self::assertSame([OrderStatus::Fulfilled, '260000.00'], [Order::query()->latest('id')->firstOrFail()->status, $ali->balance()]);
    }

    public function testWhatAServerCanDoIsWorkedOutOnceForAListAndAgainOnceItsSettingsChange(): void
    {
        $driver = new class implements ShapedPerServer {
            public int $asked = 0;

            public function key(): string
            {
                return 'fake-shaped';
            }

            public function describe(): Descriptor
            {
                return new Descriptor('fake-shaped', 'Fake shaped', 'A connector shaped per server', new Form('fake-shaped', []));
            }

            public function capabilities(): Capabilities
            {
                return new Capabilities();
            }

            public function capabilitiesOf(Server $server): Capabilities
            {
                $this->asked++;

                return new Capabilities(quota: ($server->meta['quota'] ?? false) === true);
            }

            public function problemOf(Server $server): ?string
            {
                return null;
            }

            public function connect(Server $server, PanelHttp $http): ProviderInterface
            {
                return new FakeProvider($server);
            }
        };
        $registry = $this->service(ProviderRegistry::class);
        $registry->register($driver);
        try {
            $server = $this->fakeServer('شخصی', ['driver' => 'fake-shaped', 'meta' => ['quota' => false]]);
            foreach (range(1, 10) as $i) {
                $this->plan(['name' => "پلن {$i}"], $server);
            }
            $selector = $this->service(ServerSelector::class);
            $driver->asked = 0;
            self::assertCount(2, $selector->offers(Plan::query()->get()), 'the two on other servers');
            self::assertSame(1, $driver->asked, 'ten plans on one server: worked out once');

            // The model in hand and one read anew both say what the settings are now, in the same process.
            self::assertFalse($registry->holdsQuota($server));
            $server->meta = ['quota' => true];
            self::assertTrue($registry->holdsQuota($server));
            $server->save();
            self::assertCount(12, $selector->offers(Plan::query()->get()));
        } finally {
            $registry->unregister('fake-shaped');
        }
    }

    public function testARefundPutsNoTrafficLimitBackOnAServiceThatLivesThereNow(): void
    {
        [$service, $renewal] = $this->limitEndedByARenewal();
        $actions = $this->service(SubscriptionActions::class);
        $actions->move($service, $this->panelActor(), $this->quotaless->id, false);
        $payment = $renewal->payments()->firstOrFail();
        $written = count(FakeProvider::$updated);

        self::assertFalse($this->service(PaymentActions::class)->allowed($payment)['refund'], 'no screen offers it');
        self::assertSame(RefundedDeliveries::NO_QUOTA, self::refusal(fn() => $this->service(PaymentActions::class)->refund($payment, $this->panelActor(), null)));
        self::assertSame(RefundedDeliveries::NO_QUOTA, self::refusal(fn() => $this->service(RefundedDeliveries::class)->takeBack($renewal, $this->panelActor())), 'nor does the take-back itself');
        self::assertSame([2, []], [Subscription::query()->count(), array_values(array_filter(FakeProvider::$deleted, static fn(array $gone): bool => $gone['name'] !== 'ali_1'))], 'the free service stays');
        self::assertSame([PaymentStatus::Paid, 0, $written], [$payment->refresh()->status, $service->refresh()->traffic_limit_bytes, count(FakeProvider::$updated)], 'nothing refunded, nothing written');

        // Moved to where a limit is held, as it says, it goes through.
        $actions->move($service, $this->panelActor(), $this->normal->id, false);
        self::assertTrue($this->service(PaymentActions::class)->allowed($payment->refresh())['refund']);
        $this->service(PaymentActions::class)->refund($payment, $this->panelActor(), null);
        self::assertSame(PaymentStatus::Refunded, $payment->refresh()->status);
        self::assertGreaterThan(0, $service->refresh()->traffic_limit_bytes);
    }

    public function testARefundPutsNoTrafficLimitBackOnAServiceMovedThereWhileItsGiftsWereTaken(): void
    {
        [$service, $renewal] = $this->limitEndedByARenewal();
        $written = count(FakeProvider::$updated);
        // On a server that holds a limit as the refund is judged; support moves it as the free service is being deleted.
        FakeProvider::$onCall = function () use ($service): void {
            FakeProvider::$onCall = null;
            $this->service(SubscriptionActions::class)->move($service->fresh() ?? self::fail('gone'), $this->panelActor(), $this->quotaless->id, false);
        };

        self::assertSame(RefundedDeliveries::NO_QUOTA, self::refusal(fn() => $this->service(PaymentActions::class)->refund($renewal->payments()->firstOrFail(), $this->panelActor(), null)));
        self::assertNull(FakeProvider::$onCall, 'the move came in between');
        self::assertSame([$this->quotaless->id, 0, null], [$service->refresh()->server_id, $service->traffic_limit_bytes, $renewal->refresh()->taken_back_at]);
        self::assertSame([PaymentStatus::Paid, $written], [$renewal->payments()->firstOrFail()->status, count(FakeProvider::$updated)], 'nothing refunded, no limit written');
    }

    public function testPayAsYouGoIsSoldThereWhereItsPanelSwitchesAClientOffAndSendsNoLimit(): void
    {
        $this->botSettings('payg', ['payg_enabled' => true]);
        $this->walletMethod();
        $this->service(WalletService::class)->credit($this->ali, '100000', 'test');
        $usage = $this->plan(['name' => 'مصرفی', 'billing' => 'usage', 'price' => '0', 'gb_price' => '2500', 'traffic_gb' => 0, 'duration_hours' => 0, 'for_renewal' => false], $this->quotaless);
        $selector = $this->service(ServerSelector::class);

        self::assertCount(1, $selector->choices($usage));
        $service = $this->buy($this->ali, $usage, $this->quotaless)->subscription ?? self::fail('no service');
        self::assertTrue($service->isMetered());
        self::assertSame(0, FakeProvider::$created[0]['spec']->totalBytes, 'the wallet is all that stops it');

        $this->driver->switches = false;
        self::assertSame([], $selector->choices($usage), 'a panel that switches no client off, as the WireGuard one, sells none');
        self::assertSame(ServerSelector::USAGE_NO_SWITCH, $selector->problem($this->quotaless, $usage->servers()->firstOrFail(), $usage));
    }

    /**
     * A custom server's `meta` with `$raw` as its recipe, its owner's choice to sell without the full test kept for it.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private static function soldUntried(array $raw): array
    {
        $recipe = Recipe::parse($raw);

        return ['recipe' => $recipe->toArray(), CustomWaiver::META => CustomWaiver::of(CustomPass::fingerprint($recipe, 'https://panel.example', Delivery::Subscription), 'owner')];
    }

    /**
     * A service with a traffic limit on the normal server, renewed onto the unlimited plan, which ended the limit and
     * brought a free service — its refund would put the limit back —, and that renewal.
     *
     * @return array{Subscription, Order}
     */
    private function limitEndedByARenewal(): array
    {
        $week = $this->plan(['name' => 'هفتگی', 'price' => '10000'], $this->normal);
        $this->giftOfferRow('هدیه', [['kind' => GiftKind::Service, 'plan_id' => $week->id]], ['on_purchase' => false, 'on_renewal' => true]);
        $service = $this->mirrored($this->subscription($this->ali, $this->limited, $this->normal, 'ali_1'));
        $renewal = $this->renew($service, $this->unlimited);
        self::assertSame(2, Subscription::query()->count(), 'and brought a free service');
        self::assertSame([0, 30 * Traffic::GIGABYTE], [$service->traffic_limit_bytes, $renewal->quota_was], 'the renewal ended its limit');

        return [$service, $renewal];
    }

    /**
     * @param array<array{server: Server}> $choices
     * @return list<int>
     */
    private static function serversOf(array $choices): array
    {
        return array_values(array_map(static fn(array $choice): int => $choice['server']->id, $choices));
    }

    /** What the refusal of `$work` says. */
    private static function refusal(\Closure $work): string
    {
        try {
            $work();
        } catch (DomainRuleException $e) {
            return $e->getMessage();
        }

        return self::fail('Nothing was refused.');
    }
}

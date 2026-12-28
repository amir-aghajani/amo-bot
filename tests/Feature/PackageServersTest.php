<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Models\PlanServer;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\Credentials;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Services\ServerService;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\RenewalRefusal;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\MoveException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\AutoRenewal;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceReminders;
use App\Modules\Subscriptions\Tasks\AutoRenewTask;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\FakePackagePanel;

/**
 * The shop on a panel that sells fixed packages — tests/Fixtures/custom-panel-package.json's recipe on the fake
 * package panel (tests/Support/FakePackagePanel.php), delivering the link with the username and password: its packages
 * synced as the server's inbounds, a plan paired with exactly one whose terms it equals, a sale made on it, a renewal
 * that buys it again, days the panel adds, and a purchase whose answer was lost never made twice. Terms servers keep
 * their own suites; what is new for them (the delivery field, the server's credit kept across a save) is here too.
 */
final class PackageServersTest extends DatabaseTestCase
{
    private const GIB = 1024 ** 3;

    private FakePackagePanel $panel;
    private Server $server;
    private User $customer;
    /** The plan paired with the 15 GB package, and the one with the 45 GB package, on the same server. */
    private Plan $plan;
    private Plan $bigger;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 12:00:00');

        $this->panel = $this->outgoingFake(FakePackagePanel::class);
        $recipe = Recipe::parse(json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/custom-panel-package.json'), true));
        $base = 'https://panel.example' . FakePackagePanel::BASE;
        $this->server = $this->panelServer('Reseller', [
            'driver' => 'custom', 'base_url' => $base, 'api_token' => FakePackagePanel::TOKEN, 'serves_subscriptions' => true, 'is_active' => true,
            'meta' => ['recipe' => $recipe->toArray(), 'delivery' => Delivery::SubscriptionCredentials->value, CustomPass::META => CustomPass::fingerprint($recipe, $base, Delivery::SubscriptionCredentials)],
        ]);
        $this->service(ServerService::class)->syncInbounds($this->server);
        $this->select(FakePackagePanel::PLAN_15);
        $this->select(FakePackagePanel::PLAN_45);

        $this->customer = $this->customer(['username' => 'ali', 'telegram_id' => 42]);
        $this->plan = $this->plan(['name' => 'Package 15', 'price' => '60000.00', 'traffic_gb' => 15, 'duration_hours' => 33 * 24, 'ip_limit' => 1]);
        $this->planEntry($this->plan, $this->server, [$this->package(FakePackagePanel::PLAN_15)->id]);
        $this->bigger = $this->plan(['name' => 'Package 45', 'price' => '120000.00', 'traffic_gb' => 45, 'duration_hours' => 33 * 24, 'ip_limit' => 1]);
        $this->planEntry($this->bigger, $this->server, [$this->package(FakePackagePanel::PLAN_45)->id]);
    }

    public function testThePanelsPackagesAreItsInboundsWithTheirTermsAndManyAreOnSaleAtOnce(): void
    {
        $fifteen = $this->package(FakePackagePanel::PLAN_15);
        self::assertSame(['(1x) 15GB-1M + 3D', 15 * self::GIB, 33, 1, '60000'], [$fifteen->remark, $fifteen->package_bytes, $fifteen->package_days, $fifteen->package_ip_limit, $fifteen->package_price]);
        $unlimited = $this->package(FakePackagePanel::PLAN_UNLIMITED);
        self::assertSame([0, 390, 4, false], [$unlimited->package_bytes, $unlimited->package_days, $unlimited->package_ip_limit, $unlimited->is_selectable], 'unlimited traffic is 0; not on sale until the owner ticks it');
        self::assertTrue($this->package(FakePackagePanel::PLAN_45)->is_selectable, 'a second package on sale beside the first: no one-inbound rule');

        $shown = array_column($this->service(ServerService::class)->presentInbounds($this->server), 'package', 'remote_key');
        self::assertSame(['title' => '(1x) 15GB-1M + 3D', 'total_bytes' => 15 * self::GIB, 'days' => 33, 'ip_limit' => 1, 'price' => '60000'], $shown[FakePackagePanel::PLAN_15]);

        // A package the panel stops selling is switched off, its terms kept; one whose terms change is read anew.
        unset($this->panel->plans[FakePackagePanel::PLAN_UNLIMITED]);
        $this->panel->plans[FakePackagePanel::PLAN_45]['traffic_amount'] = 50;
        $this->service(ServerService::class)->syncInbounds($this->server);
        self::assertSame([false, 390], [$this->package(FakePackagePanel::PLAN_UNLIMITED)->enabled, $this->package(FakePackagePanel::PLAN_UNLIMITED)->package_days]);
        self::assertSame(50 * self::GIB, $this->package(FakePackagePanel::PLAN_45)->package_bytes);
    }

    public function testAPlanPairsWithExactlyOnePackageOnSaleWhoseTrafficTermAndDevicesItEquals(): void
    {
        $plans = $this->service(PlanService::class);
        $fifteen = $this->package(FakePackagePanel::PLAN_15);
        $input = fn(array $entry, array $with = []): array => $with + [
            'name' => 'Package 15', 'price' => '60000', 'duration_hours' => 33 * 24, 'traffic_gb' => 15, 'ip_limit' => 1,
            'servers' => [['server_id' => $this->server->id] + $entry],
        ];

        $made = $plans->create($input(['inbound_ids' => [$fifteen->id]]));
        self::assertSame([$fifteen->id], $made->servers()->firstOrFail()->inbounds()->pluck('server_inbounds.id')->all());
        $entry = $plans->present($made)['servers'][0];
        self::assertSame([true, false, null], [$entry['sells_packages'], $entry['sold_whole'], $entry['unsellable_reason']]);
        self::assertSame(15 * self::GIB, $entry['inbounds'][0]['package']['total_bytes']);

        $mismatch = sprintf(ServerSelector::PACKAGE_MISMATCH, '(1x) 15GB-1M + 3D', 'Reseller');
        $refusals = [
            'more traffic' => [$input(['inbound_ids' => [$fifteen->id]], ['traffic_gb' => 16]), $mismatch],
            'a term in hours that is no whole number of days' => [$input(['inbound_ids' => [$fifteen->id]], ['duration_hours' => 33 * 24 - 1]), $mismatch],
            'another device limit' => [$input(['inbound_ids' => [$fifteen->id]], ['ip_limit' => 2]), $mismatch],
            'the whole server' => [$input(['all_inbounds' => true]), '«Reseller»: ' . ServerSelector::PACKAGE_ONE],
            'two packages' => [$input(['inbound_ids' => [$fifteen->id, $this->package(FakePackagePanel::PLAN_45)->id]]), '«Reseller»: ' . ServerSelector::PACKAGE_ONE],
            'one not on sale' => [$input(['inbound_ids' => [$this->package(FakePackagePanel::PLAN_UNLIMITED)->id]], ['traffic_gb' => 0, 'duration_hours' => 390 * 24, 'ip_limit' => 4]), sprintf(ServerSelector::PACKAGE_UNSELECTED, '(4x) Unlimited-12M + 30D', 'Reseller')],
        ];
        foreach ($refusals as $case => [$sent, $refused]) {
            try {
                $plans->create($sent);
                self::fail("{$case}: saved");
            } catch (ValidationException $e) {
                self::assertSame([$refused], $e->errors()['servers'] ?? null, $case);
            }
        }
    }

    public function testAPairingThePanelNoLongerMatchesIsNotSoldNorRenewedBy(): void
    {
        $selector = $this->service(ServerSelector::class);
        self::assertCount(1, $selector->choices($this->plan));
        self::assertSame([FakePackagePanel::PLAN_15], $selector->choices($this->plan)[0]['inbounds']->pluck('remote_key')->all(), 'the sale gets the one package');
        $subscription = $this->bought();

        $this->panel->plans[FakePackagePanel::PLAN_15]['traffic_amount'] = 20;
        unset($this->panel->plans[FakePackagePanel::PLAN_45]);
        $this->service(ServerService::class)->syncInbounds($this->server);

        self::assertSame([], $selector->choices($this->plan));
        self::assertSame(sprintf(ServerSelector::PACKAGE_MISMATCH, '(1x) 15GB-1M + 3D', 'Reseller'), $selector->problem($this->server, $this->entryOf($this->plan), $this->plan));
        self::assertSame(sprintf(ServerSelector::PACKAGE_GONE, '(1x) 45GB-1M + 3D', 'Reseller'), $selector->problem($this->server, $this->entryOf($this->bigger), $this->bigger));
        self::assertNull($selector->wholeServer($this->server), 'never sold whole: no free test, no service built there');
        self::assertSame(ServerSelector::PACKAGES_ONLY, $this->builtOnRefusal());
        try {
            $selector->moveTarget($this->plan, $this->server);
            self::fail('moved to');
        } catch (NoServerAvailableException $e) {
            self::assertSame('«Reseller»: ' . ServerSelector::NO_MOVE_TO_PACKAGES, $e->getMessage());
        }
        self::assertSame(sprintf(ServerSelector::PACKAGE_MISMATCH, '(1x) 15GB-1M + 3D', 'Reseller'), $selector->renewalProblem($this->plan, $this->server));

        $order = $this->renewal($subscription, $this->plan);
        self::assertSame([OrderStatus::Failed, sprintf(ServerSelector::PACKAGE_MISMATCH, '(1x) 15GB-1M + 3D', 'Reseller')], [$order->status, $order->notes]);
        self::assertSame(0, $this->panel->purchases('add-plan'), 'nothing bought');
    }

    public function testASaleMakesTheClientOnThePlansPackageAndKeepsWhatThePanelAnswers(): void
    {
        $subscription = $this->bought();

        self::assertSame(1, $this->panel->purchases('store'));
        self::assertSame(FakePackagePanel::PLAN_15, $this->panel->purchases[0]['plan']);
        $id = $this->panel->idOf('ali_1') ?? self::fail('no user on the panel');
        $user = $this->panel->clients[$id];
        self::assertSame('ali_1', $subscription->remote_name);
        self::assertSame(15 * self::GIB, $subscription->traffic_limit_bytes);
        self::assertSame(Carbon::now()->addDays(33)->getTimestamp(), $subscription->expires_at?->getTimestamp(), 'the term the panel started');
        self::assertSame($user['subscription_link'], $subscription->subscription_url);
        self::assertSame([$user['username'], $user['password']], [$subscription->credentials?->username, $subscription->credentials?->password], 'the username the panel made, the secret the shop sent');
    }

    public function testAPurchaseWhoseCreateAnswerWasLostIsLookedUpByNameNeverMadeAgain(): void
    {
        // The panel's package grew since the last sync: the client found is the one made whatever its numbers.
        $this->panel->plans[FakePackagePanel::PLAN_15]['traffic_amount'] = 20;
        $this->panel->loses = 'POST /clients/store';
        $subscription = $this->bought();

        self::assertSame(1, $this->panel->purchases('store'));
        $calls = array_values(array_filter($this->panel->calls, static fn(string $call): bool => in_array($call, ['POST /clients/store', 'GET /clients'], true)));
        self::assertSame(['POST /clients/store', 'GET /clients'], array_slice($calls, 0, 2), 'looked up, not sent again');
        self::assertSame(20 * self::GIB, $subscription->traffic_limit_bytes, 'kept as the panel made it, never compared with the spec');

        // One the panel cannot be asked about may have been bought: support looks first.
        $this->panel->loses = 'POST /clients/store';
        $this->panel->fails = 'GET /clients';
        $order = $this->purchase();
        self::assertSame([OrderStatus::Failed, ProvisioningService::PACKAGE_MAYBE_BOUGHT], [$order->status, $order->notes]);
        self::assertStringStartsWith(ProvisioningService::PACKAGE_MAYBE_BOUGHT, (string) $order->diagnosis);
        self::assertSame(2, $this->panel->purchases('store'));

        // It was: the retry finds it there and buys nothing.
        $this->service(OrderService::class)->deliver($order);
        self::assertSame([OrderStatus::Fulfilled, 'ali_2', 2], [$order->refresh()->status, $order->subscription?->remote_name, $this->panel->purchases('store')], (string) $order->notes);
    }

    public function testARenewalBuysThePlansPackageAgainAndTheRowTakesWhatThePanelAnswers(): void
    {
        $subscription = $this->bought();
        $end = $subscription->expires_at?->getTimestamp();

        $order = $this->renew($subscription);

        self::assertSame(1, $this->panel->purchases('add-plan'));
        self::assertSame(FakePackagePanel::PLAN_15, $this->panel->purchases[1]['plan']);
        self::assertNotContains('POST /clients/update', $this->panel->calls, 'no terms sent');
        self::assertSame([15 * self::GIB, $end], [$subscription->traffic_limit_bytes, $subscription->expires_at?->getTimestamp()], 'queued by the panel: the package in use as it was');
        self::assertSame([null, null, null], [$subscription->period_ends_at, $subscription->next_period_bytes, $subscription->next_period_ip_limit], 'the shop queues nothing of its own');
        self::assertSame([15 * self::GIB, 33 * 24, false], [$order->delivered_bytes, $order->delivered_hours, (bool) $order->gave_plan]);

        // Another plan's package on the same server, bought again likewise; the service takes that plan.
        $this->renew($subscription, $this->bigger);
        self::assertSame(FakePackagePanel::PLAN_45, $this->panel->purchases[2]['plan']);
        self::assertSame($this->bigger->id, $subscription->plan_id);

        // The panel starts the queued package once the one in use ends: the sync reads it.
        $this->panel->endPlan((string) $this->panel->idOf('ali_1'));
        $this->service(ProvisioningService::class)->syncServer($this->server->refresh());
        self::assertSame(Carbon::now()->addDays(33)->getTimestamp(), $subscription->refresh()->expires_at?->getTimestamp());
    }

    public function testARenewalOfAnEndedServiceStartsTheBoughtPackageAtOnce(): void
    {
        $subscription = $this->bought();
        $this->panel->endPlan((string) $this->panel->idOf('ali_1'));
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->service(ProvisioningService::class)->syncServer($this->server->refresh());
        self::assertSame(SubscriptionStatus::Expired, $subscription->refresh()->status);

        $order = $this->renew($subscription);

        self::assertSame(1, $this->panel->purchases('add-plan'));
        self::assertSame(SubscriptionStatus::Active, $subscription->status);
        self::assertSame(15 * self::GIB, $subscription->traffic_limit_bytes);
        self::assertSame(Carbon::now()->addDays(33)->getTimestamp(), $subscription->expires_at?->getTimestamp(), 'the panel started it now');
        self::assertSame([33 * 24, Carbon::now()->getTimestamp()], [$subscription->duration_hours, $subscription->starts_at?->getTimestamp()], 'a new term, the package\'s, from now');
        self::assertNotNull($subscription->counted_from, 'brought back: only orders since count towards a prorated refund');
        self::assertSame(OrderStatus::Fulfilled, $order->status);
    }

    public function testAPackageTheOwnerNoLongerOffersStillRenewsTheServicesOnIt(): void
    {
        $subscription = $this->bought();
        $this->service(ServerService::class)->setSelectable($this->package(FakePackagePanel::PLAN_15), false);

        self::assertSame([], $this->service(ServerSelector::class)->choices($this->plan), 'no new sale');
        self::assertNull($this->service(ServerSelector::class)->renewalProblem($this->plan, $this->server));
        $this->renew($subscription);
        self::assertSame(1, $this->panel->purchases('add-plan'));
    }

    public function testACustomerRenewalIsOfferedOnlyWhileThePlansPackageRenewsItAndPreviewsWhatThePackageGives(): void
    {
        $renewals = $this->service(CustomerRenewal::class);
        $subscription = $this->bought();
        $end = (int) $subscription->expires_at?->getTimestamp();

        $this->botSettings('renewal', ['renew_extend' => true, 'renew_reset_time' => true, 'renew_default_method' => 'extend']);
        self::assertCount(2, $renewals->methods(), 'the shop offers two');
        $preview = $renewals->preview($subscription) ?? self::fail('no checkout');
        self::assertSame([RenewalMethod::Extend, [RenewalMethod::Extend]], [$preview->method, $preview->methods], 'one way on a package server: the package bought again');
        self::assertSame([15 * self::GIB, 33 * 24], [$preview->package->bytes, $preview->package->hours], 'what the package gives');
        self::assertSame($end + 33 * 86400, $preview->after->expires_at?->getTimestamp(), 'its days after the package in use, as the panel queues it');
        self::assertSame([15 * self::GIB, null, null], [$preview->after->traffic_limit_bytes, $preview->after->period_ends_at, $preview->after->next_period_bytes], 'none of the shop\'s own queued period');

        // Ended, the package starts at once.
        $this->panel->endPlan((string) $this->panel->idOf('ali_1'));
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->service(ProvisioningService::class)->syncServer($this->server->refresh());
        $after = ($renewals->preview($subscription->refresh()) ?? self::fail('no checkout'))->after;
        self::assertSame([15 * self::GIB, 0, Carbon::now()->addDays(33)->getTimestamp()], [$after->traffic_limit_bytes, $after->usedBytes(), $after->expires_at?->getTimestamp()]);

        // The pairing gone stale: no checkout on it, nothing to pay for — another package plan of the server renews it
        // (plans may change on renewal), and none once that is gone too.
        $this->panel->plans[FakePackagePanel::PLAN_15]['traffic_amount'] = 20;
        $this->service(ServerService::class)->syncInbounds($this->server);
        self::assertSame([null, null, RenewalRefusal::PickAPlan], [$renewals->planFor($subscription), $renewals->preview($subscription), $renewals->refusal($subscription)]);
        self::assertSame([[$this->bigger->id], false], [array_map(static fn(Plan $plan): int => $plan->id, $renewals->picks($subscription)['plans']), $renewals->picks($subscription)['builds']]);
        $this->panel->plans[FakePackagePanel::PLAN_45]['traffic_amount'] = 50;
        $this->service(ServerService::class)->syncInbounds($this->server);
        self::assertSame([RenewalRefusal::NotRenewable, ['plans' => [], 'builds' => false]], [$renewals->refusal($subscription), $renewals->picks($subscription)]);
    }

    public function testAServiceWithoutAPlanPicksOnlyAPlanWhosePackageRenewsItAndBuildsNothing(): void
    {
        $this->fakePanel();
        $this->customServicesOn([$this->sellingServer('Terms')]);
        $renewals = $this->service(CustomerRenewal::class);
        $claimed = $this->claimedSubscription($this->customer, $this->server, 'ali_7');

        self::assertSame(['Package 15', 'Package 45'], $renewals->choices($claimed)->pluck('name')->all());
        $this->panel->plans[FakePackagePanel::PLAN_45]['traffic_amount'] = 50;
        $this->service(ServerService::class)->syncInbounds($this->server);

        self::assertSame(['Package 15'], $renewals->choices($claimed)->pluck('name')->all(), 'the stale pairing left out');
        self::assertFalse($renewals->buildable($claimed), 'nothing built on a package server, the builder on or not');
        self::assertSame([$claimed->id => true], $renewals->pickable([$claimed]));
        self::assertSame(RenewalRefusal::PickAPlan, $renewals->refusal($claimed));
    }

    public function testAutoRenewalBuysOnlyWhileThePlansPackageRenewsTheService(): void
    {
        $autoRenewal = $this->service(AutoRenewal::class);
        $subscription = $this->bought();
        $subscription->forceFill(['auto_renew' => true])->save();
        $this->service(WalletService::class)->credit($this->customer, '300000', 'test');
        Carbon::setTestNow(Carbon::now()->addDays(33)->subHours(12));

        $this->panel->plans[FakePackagePanel::PLAN_15]['traffic_amount'] = 20;
        $this->service(ServerService::class)->syncInbounds($this->server);
        self::assertFalse($autoRenewal->offeredFor($subscription->refresh()));
        $autoRenewal->renew($subscription);
        self::assertSame([0, 1], [$this->panel->purchases('add-plan'), Order::query()->count()], 'nothing ordered, nothing bought');

        $this->panel->plans[FakePackagePanel::PLAN_15]['traffic_amount'] = 15;
        $this->service(ServerService::class)->syncInbounds($this->server);
        self::assertTrue($autoRenewal->offeredFor($subscription));
        $autoRenewal->renew($subscription->refresh());
        self::assertSame(1, $this->panel->purchases('add-plan'));
    }

    /**
     * A panel that queues a renewal leaves the service's end where it was: the next runs, still within the window, buy
     * nothing more — nor after a renewal whose answer was lost (it waits for support, never a second purchase).
     */
    public function testAutoRenewalBuysOnceThoughThePanelQueuesItAndKeepsTheEnd(): void
    {
        $autoRenewal = $this->service(AutoRenewal::class);
        $wallet = $this->service(WalletService::class);
        $subscription = $this->bought();
        $subscription->forceFill(['auto_renew' => true])->save();
        $wallet->credit($this->customer, '300000', 'test');
        $before = $this->customer->balance();
        $ends = $subscription->refresh()->expires_at?->toIso8601String();
        Carbon::setTestNow(Carbon::now()->addDays(33)->subHours(12));

        $autoRenewal->renew($subscription->refresh());
        self::assertSame(1, $this->panel->purchases('add-plan'));
        self::assertSame($ends, $subscription->refresh()->expires_at?->toIso8601String(), 'queued: the end the panel reads is where it was');

        foreach ([1, 2, 3] as $run) {
            Carbon::setTestNow(Carbon::now()->addMinutes(AutoRenewTask::INTERVAL_MINUTES));
            $autoRenewal->renew($subscription->refresh());
        }
        self::assertSame(1, $this->panel->purchases('add-plan'), 'bought once, whatever the end still says');
        self::assertSame(1, Order::query()->where('subscription_id', $subscription->id)->where('type', OrderType::Renewal->value)->count());
        self::assertSame(bcsub($before, (string) $this->plan->price, 2), $this->customer->refresh()->balance(), 'the wallet charged once');
    }

    public function testAnAutoRenewalWhoseAnswerWasLostIsNeverBoughtAgainByTheNextRuns(): void
    {
        $autoRenewal = $this->service(AutoRenewal::class);
        $subscription = $this->bought();
        $subscription->forceFill(['auto_renew' => true])->save();
        $this->service(WalletService::class)->credit($this->customer, '300000', 'test');
        Carbon::setTestNow(Carbon::now()->addDays(33)->subHours(12));

        $this->panel->loses = 'POST /clients/add-plan';
        $autoRenewal->renew($subscription->refresh());
        $order = Order::query()->where('subscription_id', $subscription->id)->where('type', OrderType::Renewal->value)->sole();
        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertStringStartsWith(ProvisioningService::PACKAGE_MAYBE_BOUGHT, (string) $order->notes);

        foreach ([1, 2, 3] as $run) {
            Carbon::setTestNow(Carbon::now()->addMinutes(AutoRenewTask::INTERVAL_MINUTES));
            $autoRenewal->renew($subscription->refresh());
        }
        self::assertSame(1, $this->panel->purchases('add-plan'), 'the lost one only: it waits for support');
        self::assertSame(1, Order::query()->where('subscription_id', $subscription->id)->where('type', OrderType::Renewal->value)->count());
    }

    /** A service renewed during the package in use is not reminded of the end the panel keeps; one not renewed is. */
    public function testAServiceRenewedDuringThePackageInUseIsNotRemindedOfTheEndThePanelKeeps(): void
    {
        $this->botSettings('reminders', ['expiry_reminder' => true, 'expiry_reminder_days' => 3, 'traffic_reminder' => false, 'traffic_reminder_percent' => 80]);
        $renewed = $this->bought();
        $notRenewed = $this->purchase()->subscription ?? self::fail('no service');
        $this->renew($renewed);
        self::assertSame($notRenewed->expires_at?->getTimestamp(), $renewed->refresh()->expires_at?->getTimestamp(), 'queued: both end alike');

        Carbon::setTestNow(Carbon::now()->addDays(31));
        $this->service(ServiceReminders::class)->send();

        self::assertNull($renewed->refresh()->expiry_reminded_at, 'renewed already: told nothing');
        self::assertNotNull($notRenewed->refresh()->expiry_reminded_at, 'the other is reminded as ever');
    }

    public function testAManualOrderOnAPackageServerIsAPlansPackageNeverSupportsOwnNumbers(): void
    {
        $manual = $this->service(ManualOrders::class);
        $input = ['server_id' => $this->server->id, 'payment' => 'free', 'amount' => '0'];
        try {
            $manual->make($this->customer, $this->panelActor(), $input + ['traffic_gb' => '10', 'days' => '21', 'devices' => '1'], 'key-1');
            self::fail('made');
        } catch (ValidationException $e) {
            self::assertSame(['«Reseller»: ' . ServerSelector::PACKAGES_ONLY], $e->errors()['server_id'] ?? null);
        }

        $order = $manual->make($this->customer, $this->panelActor(), $input + ['plan_id' => $this->plan->id], 'key-2');
        self::assertSame([OrderStatus::Fulfilled, null], [$order->refresh()->status, $order->traffic_bytes], 'the plan\'s, carrying no numbers of its own');
        self::assertSame(FakePackagePanel::PLAN_15, $this->panel->purchases[0]['plan']);
    }

    public function testEveryReadKeepsTheUsernameAndPasswordAsLastRead(): void
    {
        $subscription = $this->bought();
        $id = (string) $this->panel->idOf('ali_1');

        $this->panel->clients[$id]['password'] = 'newpas12';
        $this->service(ProvisioningService::class)->inspect($subscription);
        self::assertSame('newpas12', $this->passwordOf($subscription));

        $this->panel->clients[$id]['password'] = 'syncpas3';
        $this->service(ProvisioningService::class)->syncServer($this->server->refresh());
        self::assertSame('syncpas3', $this->passwordOf($subscription), 'the sync too');
    }

    public function testARenewalByAPlanWithNoPackageThereFailsBeforeAnythingIsBought(): void
    {
        $subscription = $this->bought();
        $elsewhere = $this->plan(['name' => 'Other', 'traffic_gb' => 15, 'duration_hours' => 33 * 24]);

        $order = $this->renewal($subscription, $elsewhere);

        self::assertSame([OrderStatus::Failed, sprintf(ServerSelector::NO_PACKAGE, 'Other', 'Reseller')], [$order->status, $order->notes]);
        self::assertSame(0, $this->panel->purchases('add-plan'));
    }

    public function testARenewalWhoseAnswerWasLostGoesToSupportAndIsNeverBoughtTwice(): void
    {
        $subscription = $this->bought();

        foreach (['loses', 'fails'] as $i => $how) {
            $this->panel->{$how} = 'POST /clients/add-plan';
            $order = $this->renewal($subscription, $this->plan);

            self::assertSame([OrderStatus::Failed, ProvisioningService::PACKAGE_MAYBE_BOUGHT], [$order->status, $order->notes], $how);
            self::assertStringStartsWith(ProvisioningService::PACKAGE_MAYBE_BOUGHT, (string) $order->diagnosis, $how);
            self::assertSame($i + 1, $this->panel->purchases('add-plan'), "{$how}: bought once, never sent again");
        }
        self::assertCount(2, array_filter($this->panel->calls, static fn(string $call): bool => $call === 'POST /clients/add-plan'));
    }

    public function testDaysAreAddedByThePanelAndTrafficNever(): void
    {
        $provisioning = $this->service(ProvisioningService::class);
        $subscription = $this->bought();
        $end = (int) $subscription->expires_at?->getTimestamp();

        $provisioning->grant($subscription, 5, 0);
        self::assertSame($end + 5 * 86400, $subscription->refresh()->expires_at?->getTimestamp());
        self::assertSame(15 * self::GIB, $subscription->traffic_limit_bytes);

        $calls = count($this->panel->calls);
        $refused = null;
        try {
            $provisioning->grant($subscription, 0, 5 * self::GIB);
        } catch (UnsupportedOperationException $e) {
            $refused = $e;
        }
        self::assertNotNull($refused, 'no traffic on top of a package');
        self::assertCount($calls, $this->panel->calls, 'nothing sent');

        // Extra time bought: the panel adds it.
        $this->extrasOnSale();
        $this->paidExtra($subscription, ExtraKind::Time, 7, '7000');
        self::assertSame($end + 12 * 86400, $subscription->expires_at?->getTimestamp());
        self::assertCount(2, array_filter($this->panel->calls, static fn(string $call): bool => $call === 'POST /clients/extend-plan'));
    }

    public function testDaysWhoseAnswerWasLostAreNeverAddedTwice(): void
    {
        $subscription = $this->bought();

        $this->panel->loses = 'POST /clients/extend-plan';
        $failure = null;
        try {
            $this->service(ProvisioningService::class)->grant($subscription, 5, 0);
        } catch (ProviderException $e) {
            $failure = $e;
        }
        self::assertTrue($failure?->mayHaveBeenDone(), 'a grant counts it, never retrying');

        $this->extrasOnSale();
        $this->panel->loses = 'POST /clients/extend-plan';
        $this->service(WalletService::class)->credit($this->customer, '7000', 'test');
        $order = $this->service(OrderService::class)->openExtra($this->customer, $subscription, ExtraKind::Time, 7, '7000');
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame([OrderStatus::Failed, ProvisioningService::PACKAGE_MAYBE_BOUGHT], [$order->refresh()->status, $order->notes]);
        self::assertCount(2, array_filter($this->panel->calls, static fn(string $call): bool => $call === 'POST /clients/extend-plan'), 'each sent once');
    }

    /** The process dies between the panel's answer and the shop's record: what it bought cannot be looked for there. */
    public function testAPurchaseItsProcessDiedOnGoesToSupportBeforeItIsSentAgain(): void
    {
        $this->extrasOnSale();
        $subscription = $this->bought();
        $orders = $this->service(OrderService::class);
        foreach ([
            'POST /clients/extend-plan' => fn(): Order => $orders->openExtra($this->customer, $subscription->refresh(), ExtraKind::Time, 7, '7000'),
            'POST /clients/add-plan' => fn(): Order => $orders->createRenewal($this->customer, $subscription->refresh(), $this->plan),
        ] as $call => $open) {
            $sent = fn(): int => count(array_filter($this->panel->calls, static fn(string $made): bool => $made === $call));
            $order = $open();
            $order->forceFill(['status' => OrderStatus::Paid])->save();
            unset($died); // the listener of the round before keeps its own
            $died = false;
            $this->db()->beforeExecuting(static function (string $query) use (&$died, $sent): void {
                if (!$died && $sent() > 0 && str_starts_with($query, 'update') && str_contains($query, 'last_synced_at')) {
                    $died = true;
                    throw new \RuntimeException('the process died');
                }
            });
            try {
                $orders->deliver($order);
            } catch (\RuntimeException $e) {
                self::assertSame('the process died', $e->getMessage());
            }
            self::assertSame([true, 1], [$died, $sent()], "{$call}: bought, not recorded");

            self::assertTrue($orders->deliver($order->refresh()));
            self::assertSame([OrderStatus::Failed, ProvisioningService::PACKAGE_MAYBE_BOUGHT, null], [$order->refresh()->status, $order->notes, $order->sending], $call);
            self::assertSame(1, $sent(), "{$call}: not sent again unawares");

            // Support looked on the panel and tries again: sent.
            self::assertTrue($orders->deliver($order));
            self::assertSame([OrderStatus::Fulfilled, null, 2], [$order->refresh()->status, $order->sending, $sent()], $call . ': ' . $order->notes);
        }
    }

    /** A process asleep past every limit, its order taken over meanwhile: it buys nothing, and the other's mark stands. */
    public function testAPurchaseOfAProcessOvertakenIsTheOthersToMake(): void
    {
        $order = $this->service(OrderService::class)->createRenewal($this->customer, $this->bought(), $this->plan);
        $order->forceFill(['status' => OrderStatus::Paid])->save();
        $asleep = false;
        $this->db()->beforeExecuting(static function (string $query) use (&$asleep, $order): void {
            // As the panel's numbers, just read, are kept: the next thing written is the purchase's mark.
            if (!$asleep && str_starts_with($query, 'update') && str_contains($query, 'last_synced_at')) {
                $asleep = true;
                Order::query()->whereKey($order->id)->toBase()->update(['updated_at' => now()->addHour(), 'sending' => '{"theirs":true}']);
            }
        });

        self::assertFalse($this->service(OrderService::class)->deliver($order));

        self::assertSame([true, OrderStatus::Processing, ['theirs' => true], 0], [$asleep, $order->refresh()->status, $order->sending, $this->panel->purchases('add-plan')]);
    }

    /** As the renewal's and the days' above: a sale's package bought twice is the owner's money. */
    public function testASaleItsProcessDiedOnBuysNoSecondPackageUnawares(): void
    {
        $this->reportGroup();
        $orders = $this->service(OrderService::class);
        $order = $this->saleItsProcessDiedOn();
        self::assertSame([1, 1], [count($this->panel->clients), $this->panel->purchases('store')], 'bought, not recorded');
        $asked = count($this->panel->calls);

        self::assertTrue($orders->deliver($order->refresh()));

        $left = ProviderErrorPresenter::leftClient('ali_1', retried: true);
        self::assertSame([OrderStatus::Failed, ProvisioningService::PACKAGE_MAYBE_BOUGHT, ProvisioningService::PACKAGE_MAYBE_BOUGHT . ' ' . $left], [$order->refresh()->status, $order->notes, $order->diagnosis]);
        self::assertCount($asked, $this->panel->calls, 'someone looks first');
        self::assertSame(1, ReportMessage::query()->where('text', 'like', '%مانده باشد%ali_1%')->count());

        // Support looked and tries again: the one there is the service, nothing bought.
        self::assertTrue($orders->deliver($order));
        self::assertSame([OrderStatus::Fulfilled, null, 'ali_1'], [$order->refresh()->status, $order->sending, $order->subscription?->remote_name], (string) $order->notes);
        self::assertSame([1, 1], [count($this->panel->clients), $this->panel->purchases('store')]);
    }

    public function testASaleItsProcessDiedOnThatIsNotOnThePanelIsBoughtOnceSupportTriesAgain(): void
    {
        $orders = $this->service(OrderService::class);
        $order = $this->saleItsProcessDiedOn();
        $this->panel->clients = [];

        $orders->deliver($order->refresh());
        self::assertSame([OrderStatus::Failed, 1], [$order->refresh()->status, $this->panel->purchases('store')]);

        // While the panel cannot say, nothing is bought either.
        $this->panel->loses = 'GET /clients';
        $orders->deliver($order);
        self::assertSame([OrderStatus::Failed, ProvisioningService::PACKAGE_MAYBE_BOUGHT, 1], [$order->refresh()->status, $order->notes, $this->panel->purchases('store')]);

        $orders->deliver($order);
        self::assertSame([OrderStatus::Fulfilled, 'ali_1', 2], [$order->refresh()->status, $order->subscription?->remote_name, $this->panel->purchases('store')], (string) $order->notes);
    }

    /** A sale of the 15 GB package whose process died once the panel made its client, before the shop recorded it. */
    private function saleItsProcessDiedOn(): Order
    {
        $order = $this->purchaseOrder($this->customer, $this->plan, $this->server, ['status' => OrderStatus::Paid]);
        $atDeath = null;
        $this->db()->beforeExecuting(function (string $query) use (&$atDeath, $order): void {
            if ($atDeath === null && str_starts_with($query, 'insert into ' . self::sqlTable('subscriptions'))) {
                $atDeath = [$this->panel->clients];
                $atDeath[] = Order::query()->whereKey($order->id)->toBase()->value('sending');
                throw new \RuntimeException('the process died');
            }
        });
        try {
            $this->service(OrderService::class)->deliver($order);
        } catch (\RuntimeException $e) {
            self::assertSame('the process died', $e->getMessage());
        }
        // A process that died took nothing back, nor wrote that it did: what the failure's own clean-up did is undone.
        [$this->panel->clients, $sending] = $atDeath ?? self::fail('Nothing was cut short.');
        Order::query()->whereKey($order->id)->toBase()->update(['status' => OrderStatus::Paid->value, 'notes' => null, 'sending' => $sending]);

        return $order;
    }

    public function testANewOwnerReachesThePanelAsDetailsAlone(): void
    {
        $subscription = $this->bought();
        $other = $this->customer(['username' => 'sara', 'telegram_id' => 77]);
        $subscription->forceFill(['user_id' => $other->id])->save();

        $this->service(ProvisioningService::class)->relabel($subscription->refresh());

        $id = (string) $this->panel->idOf('ali_1');
        self::assertStringContainsString('77', (string) $this->panel->clients[$id]['notes'], 'the details sent');
        self::assertSame(1, $this->panel->purchases(), 'nothing bought');
        self::assertSame(15 * self::GIB, $subscription->traffic_limit_bytes);
    }

    public function testTheUsernameAndPasswordAreDeliveredOnlyWhereThePanelGivesThem(): void
    {
        $this->fakePanel();
        $servers = $this->service(ServerService::class);
        foreach (['create' => static fn(array $input) => $servers->create($input), 'update' => fn(array $input) => $servers->update($this->fakeServer('X'), $input)] as $how => $save) {
            try {
                $save(['driver' => FakeProvider::driver(), 'name' => 'X', 'is_active' => true, 'delivery' => Delivery::Credentials->value]);
                self::fail("{$how}: saved");
            } catch (ValidationException $e) {
                self::assertSame([ServerService::NO_CREDENTIALS], $e->errors()['delivery'] ?? null, $how);
            }
        }

        FakeProvider::$capabilities = new Capabilities(inbounds: true, credentials: true);
        $saved = $servers->update($this->fakeServer('Z'), ['driver' => FakeProvider::driver(), 'name' => 'Z', 'is_active' => true, 'delivery' => Delivery::SubscriptionCredentials->value]);
        self::assertSame(Delivery::SubscriptionCredentials, $saved->delivery());

        // A panel that claims them but gives none for the client: the sale is taken back.
        $this->inbound($saved, '1');
        $plan = $this->plan(['name' => 'Fake'], $saved);
        $order = $this->purchase($plan, $saved);
        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertStringContainsString(ProvisioningService::NO_CREDENTIALS, (string) $order->notes);
        self::assertSame([['server' => $saved->id, 'name' => 'ali_1']], FakeProvider::$deleted);
    }

    public function testAMoveTakesTheTargetsUsernameAndPasswordNeverThePreviousPanels(): void
    {
        $this->fakePanel();
        $from = $this->fakeServer('A');
        $this->inbound($from, '1');
        $plan = $this->plan(['name' => 'Fake'], $from);
        $subscription = $this->mirrored($this->subscription($this->customer, $plan, $from, 'ali_9'));
        $subscription->credentials = new Credentials('old-user', 'old-pass');
        $subscription->save();

        // A target handing them over that gives none: nothing moves, its client taken back.
        FakeProvider::$capabilities = new Capabilities(inbounds: true, credentials: true);
        $giving = $this->fakeServer('B', ['meta' => ['delivery' => Delivery::SubscriptionCredentials->value]]);
        $this->inbound($giving, '1');
        try {
            $this->service(ProvisioningService::class)->move($subscription, $giving, leavePrevious: false);
            self::fail('moved');
        } catch (MoveException) {
        }
        self::assertSame([$from->id, ['server' => $giving->id, 'name' => 'ali_9']], [$subscription->refresh()->server_id, FakeProvider::$deleted[0] ?? null]);

        // One that gives none and hands none over: the previous panel's are not kept.
        $plain = $this->fakeServer('C');
        $this->inbound($plain, '1');
        $this->service(ProvisioningService::class)->move($subscription, $plain, leavePrevious: false);
        self::assertSame($plain->id, $subscription->refresh()->server_id);
        self::assertNull($subscription->credentials);
    }

    public function testASaveKeepsTheCreditTheSyncReadOfThePanel(): void
    {
        $this->fakePanel();
        $server = $this->fakeServer('Y', ['meta' => ['panel_balance' => ['available' => '1000', 'blocked' => true, 'read_at' => Carbon::now()->toIso8601String()]]]);

        $this->service(ServerService::class)->update($server, ['driver' => FakeProvider::driver(), 'name' => 'Y2', 'is_active' => true]);

        self::assertSame(['available' => '1000', 'blocked' => true, 'read_at' => Carbon::now()->toIso8601String()], $server->refresh()->meta['panel_balance'] ?? null);
        self::assertSame(['available' => '1000', 'blocked' => true, 'read_at' => Carbon::now()->toIso8601String()], $this->service(ServerService::class)->present($server)['panel_balance']);
    }

    /** A custom panel's save may check the panel for a minute: a sync's read meanwhile — a blocked account — stands. */
    public function testASaveKeepsTheCreditReadSinceItsServerWasLoaded(): void
    {
        $this->fakePanel();
        $server = $this->fakeServer('Y', ['meta' => ['panel_balance' => ['available' => '1000', 'blocked' => false, 'read_at' => Carbon::now()->toIso8601String()]]]);
        $loaded = Server::query()->findOrFail($server->id);
        $blocked = ['available' => '0', 'blocked' => true, 'read_at' => Carbon::now()->toIso8601String()];
        $server->forceFill(['meta' => ['panel_balance' => $blocked]])->save();

        $this->service(ServerService::class)->update($loaded, ['driver' => FakeProvider::driver(), 'name' => 'Y2', 'is_active' => true]);

        self::assertSame($blocked, $server->refresh()->meta['panel_balance'] ?? null);
        self::assertSame('Y2', $server->name);
    }

    /** The password the service keeps, as its row has it now. */
    private function passwordOf(Subscription $subscription): ?string
    {
        return $subscription->refresh()->credentials?->password;
    }

    /** Opt the package with key `$key` in for sale. */
    private function select(string $key): void
    {
        $this->service(ServerService::class)->setSelectable($this->package($key), true);
    }

    private function package(string $key): ServerInbound
    {
        return ServerInbound::query()->where('server_id', $this->server->id)->where('remote_key', $key)->firstOrFail();
    }

    private function entryOf(Plan $plan): PlanServer
    {
        return $plan->servers()->with('inbounds')->firstOrFail();
    }

    /** Why a service built on the server would be refused there. */
    private function builtOnRefusal(): string
    {
        try {
            $this->service(ServerSelector::class)->builtOn($this->server, 15 * self::GIB);
        } catch (\Throwable $e) {
            return str_replace('«Reseller»: ', '', $e->getMessage());
        }

        return self::fail('a package server was sold whole');
    }

    /** The customer's purchase of the 15 GB plan, delivered: its service. */
    private function bought(): Subscription
    {
        return $this->buy($this->customer, $this->plan, $this->server)->subscription ?? self::fail('no service');
    }

    /** A wallet-paid purchase, delivered or failed as the panel answers. */
    private function purchase(?Plan $plan = null, ?Server $server = null): Order
    {
        $plan ??= $this->plan;
        $this->service(WalletService::class)->credit($this->customer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($this->customer, $plan, $server ?? $this->server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order->refresh();
    }

    /** A wallet-paid renewal of the service by `$plan`, delivered or failed as the panel answers. */
    private function renewal(Subscription $subscription, Plan $plan): Order
    {
        $this->service(WalletService::class)->credit($this->customer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($this->customer, $subscription, $plan);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order->refresh();
    }
}

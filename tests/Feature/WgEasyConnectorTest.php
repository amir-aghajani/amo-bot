<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Drivers\WgEasy\WgEasyApiException;
use App\Modules\Providers\Drivers\WgEasy\WgEasyClient;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Subscriptions\Enums\RenewalRefusal;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ChangeUnsureException;
use App\Modules\Subscriptions\Exceptions\MoveException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\PanelFailures;

/**
 * A wg-easy panel through the generic code, against a fake of its API: added on the servers screen with its admin's
 * login, sold whole through plans of unlimited traffic, its customers handed a WireGuard file; a plan with a traffic
 * limit refused by the shop, and by the connector should one reach it; a write WireGuard never got not taken for done;
 * ended by the panel and renewed; switched, moved, deleted and synced by a name the panel does not keep unique — nothing
 * outside the connector knows which panel it is.
 */
final class WgEasyConnectorTest extends HttpTestCase
{
    private const ADDRESS = 'https://vpn.example/wg';
    private const LIST = 'GET /wg/api/client';
    private const MONTH = '2027-01-27T12:00:00.000Z';
    private const GIB = 1024 ** 3;

    /** The file of the client as the panel writes it. */
    private const FILE = "[Interface]\nPrivateKey = AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=\nAddress = 10.8.0.2/32\nMTU = 1420\n\n[Peer]\nPublicKey = BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBA=\nAllowedIPs = 0.0.0.0/0, ::/0\nPersistentKeepalive = 0\nEndpoint = vpn.example:51820\n";

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 12:00:00');
        $this->loginAsAdmin();
    }

    // --- the servers screen ---------------------------------------------------------------------------------------

    public function testAddingAServerStoresItsLoginAndHandsOverConfigsFromTheStart(): void
    {
        $this->panelHttp()->raw(self::interface(), self::answer([]), self::defaults());

        $response = $this->postJson('/api/admin/servers', self::form(['base_url' => self::ADDRESS . '/']));
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode(), (string) json_encode($data, JSON_UNESCAPED_UNICODE));
        self::assertSame(['wg-easy', true, false], [$data['server']['driver_label'], $data['probe']['ok'], $data['server']['serves_subscriptions']]);
        self::assertNull($data['probe']['status'], 'the panel tells nothing of its host');
        self::assertSame(['GET /wg/api/admin/interface', self::LIST, 'GET /wg/api/admin/userconfig'], $this->panelHttp()->calls(), 'neither inbounds nor links to ask for');
        self::assertSame('Basic ' . base64_encode('admin:a long password'), $this->panelHttp()->request(0)->getHeaderLine('Authorization'));

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertNotSame('a long password', $server->getRawOriginal('password'), 'stored encrypted');
        self::assertSame(Delivery::Configs, $server->delivery(), 'the form said nothing: the panel has no link to hand over');
        self::assertSame(0, $server->inbounds()->count(), 'sold whole');
    }

    public function testTheCheckSaysWhyAPanelCannotBeConnected(): void
    {
        $old = json_decode((string) self::interface()->getBody(), true);
        self::assertIsArray($old);
        unset($old['jC']);
        $cases = [
            'wg-easy 14' => [[self::answer(['error' => 'Incorrect Password'], 401)], 'latest'],
            'wg-easy 15.0' => [[self::answer($old)], WgEasyClient::FLOOR],
            'a wrong password' => [[self::refusal(401, 'Session failed')], 'رمز اشتباه'],
            'a two-factor sign-in, in the same words' => [[self::refusal(401, 'Session failed')], 'Two Factor Authentication'],
            'sign-in by password switched off' => [[self::refusal(403, 'Password authentication is disabled')], 'DISABLE_PASSWORD_AUTH'],
            'a user who is no admin' => [[self::refusal(403, 'Permission denied')], 'فقط ادمین'],
            'files no customer could be handed' => [[self::interface(), self::answer([]), self::defaults(['defaultI1' => '<b 0x' . str_repeat('ab', 1400) . '>']), self::answer(['isAwg' => true])], 'I5'],
            'another site\'s page' => [[new Response(200, ['Content-Type' => 'text/html'], '<!doctype html><title>Welcome</title>')], 'آدرس پنل'],
        ];
        foreach ($cases as $case => [$answers, $says]) {
            $this->panelHttp()->reset();
            $this->panelHttp()->raw(...$answers);

            $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

            self::assertFalse($probe['ok'], $case);
            self::assertStringContainsString($says, $probe['error'], $case);
            self::assertCount(count($answers), $this->panelHttp()->calls(), "{$case}: nothing asked after it");
        }
        self::assertSame(0, Server::query()->count());
    }

    public function testTheFormTakesNeitherAPageOfThePanelsNorAToken(): void
    {
        self::assertSame(422, $this->postJson('/api/admin/servers', self::form(['base_url' => 'https://vpn.example/login']))->getStatusCode());
        self::assertSame(422, $this->unchecked()->postJson('/api/admin/servers', self::form(['auth_mode' => 'token', 'api_token' => 'tok']))->getStatusCode());
        self::assertSame([], $this->panelHttp()->calls());
    }

    // --- a sale ---------------------------------------------------------------------------------------------------

    public function testASaleOfUnlimitedTrafficHandsOverTheClientsFile(): void
    {
        $server = $this->wgServer();
        $this->panelHttp()->raw(...[self::answer([]), ...self::roomy(), self::made(), self::answer([self::client()]), self::answer([self::client()]), self::file()]);

        $order = $this->buy($this->amir(), $this->unlimited($server), $server);

        self::assertSame([self::LIST, 'GET /wg/api/admin/interface', self::LIST, 'POST /wg/api/client', self::LIST, self::LIST, 'GET /wg/api/client/7/configuration'], $this->panelHttp()->calls());
        self::assertSame(['name' => 'amir_1', 'expiresAt' => self::MONTH], $this->panelHttp()->params(3), 'a term from the first connection is a deadline here');
        self::assertSame('https://vpn.example', $this->panelHttp()->request(3)->getHeaderLine('Origin'));

        $service = $order->refresh()->subscription()->sole();
        self::assertSame(['amir_1', null, 0, SubscriptionStatus::Active], [$service->remote_name, $service->subscription_url, $service->traffic_limit_bytes, $service->status]);
        self::assertSame('2027-01-27 12:00:00', $service->expires_at?->format('Y-m-d H:i:s'));
        self::assertSame(['amir_1.conf', self::FILE], self::fileOf($service));
    }

    /** A client's name is its tunnel's in a WireGuard app, which takes 15 characters: the shop shortens the username, not the number. */
    public function testALongUsernameIsShortenedSoTheNameIsTheTunnels(): void
    {
        $server = $this->wgServer();
        $this->panelHttp()->raw(...[self::answer([]), ...self::roomy(), self::made(), self::answer([self::client(['name' => 'amirhosseinre_1'])]), self::answer([self::client(['name' => 'amirhosseinre_1'])]), self::file()]);

        $service = $this->buy($this->customer(['username' => 'amirhosseinrezaei', 'telegram_id' => 4242]), $this->unlimited($server), $server)->refresh()->subscription()->sole();

        self::assertSame('amirhosseinre_1', $service->remote_name);
        self::assertSame('amirhosseinre_1.conf', self::fileOf($service)[0]);
    }

    /** One the panel has by a longer name, from before: cut in the file alone, its start and its end kept. */
    public function testALongerNameThePanelHasIsCutInTheFileAlone(): void
    {
        $service = $this->serviceOn($this->wgServer(), ['remote_name' => 'shopname_12345678_1']);
        $this->panelHttp()->raw(self::answer([self::client(['name' => 'shopname_12345678_1'])]), self::file());

        $this->service(ServiceConfigs::class)->refresh($service);

        self::assertSame(['shopname_12345678_1', 'shopnam345678_1.conf'], [$service->refresh()->remote_name, self::fileOf($service)[0]]);
    }

    /**
     * A plan with a traffic limit on this server, from before the shop refused one: no customer is shown it, the owner is
     * told why, and one ordered and paid all the same fails without the panel being asked.
     */
    public function testAPlanWithATrafficLimitIsShownToNoCustomerAndNeverReachesThePanel(): void
    {
        $server = $this->wgServer();
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $selector = $this->service(ServerSelector::class);

        self::assertArrayNotHasKey($plan->id, $selector->offers(Plan::query()->get()), 'not among what the shop sells');
        self::assertArrayHasKey($this->unlimited($server)->id, $selector->offers(Plan::query()->get()));
        self::assertSame(ServerSelector::NO_QUOTA, $selector->problem($server->refresh(), $plan->servers()->sole()), 'what the owner reads beside it');

        $form = ['name' => 'تازه', 'price' => '60000', 'duration_hours' => 720, 'traffic_gb' => '30', 'ip_limit' => 1, 'servers' => [['server_id' => $server->id, 'all_inbounds' => true]]];
        $errors = [];
        try {
            $this->service(PlanService::class)->create($form);
        } catch (ValidationException $e) {
            $errors = $e->errors();
        }
        self::assertSame(['servers' => ['«WG»: ' . ServerSelector::NO_QUOTA]], $errors, 'nor may the owner put the two together now');

        $refused = null;
        try {
            $selector->resolve($plan, $server->id); // an old button
        } catch (NoServerAvailableException $refused) {
        }
        self::assertNotNull($refused, 'stopped before an order is made, so before any payment');

        $order = $this->purchaseOrder($this->amir(), $plan, $server);
        $this->paidByCard($order);
        self::assertSame([OrderStatus::Failed, 0], [$order->refresh()->status, Subscription::query()->count()]);
        self::assertSame([], $this->panelHttp()->calls());
    }

    /** The connector's own refusal, the last line: a limit that reached it writes nothing, nor asks anything. */
    public function testATrafficLimitThatReachesTheConnectorIsRefusedBeforeAnyCall(): void
    {
        $panel = $this->service(ProviderRegistry::class)->forServer($this->wgServer());
        $spec = new ClientSpec('amir_1', 30 * self::GIB);
        foreach ([static fn() => $panel->createClient([], $spec), static fn() => $panel->updateClient($spec)] as $call) {
            $refused = null;
            try {
                $call();
            } catch (WgEasyApiException $refused) {
            }
            self::assertNotNull($refused);
            self::assertStringContainsString('حجم را محدود نمی‌کند', $refused->hint);
            self::assertFalse($refused->mayHaveBeenDone());
        }
        self::assertSame([], $this->panelHttp()->calls());
    }

    /**
     * The panel keeps a client in its database, then fails to hand it to WireGuard: such a file connects to nothing. It
     * fails so at the delete too, once the client is gone: the owner is not sent to look for it.
     */
    public function testAClientWireGuardNeverGotIsNotDelivered(): void
    {
        $this->reportGroup();
        $server = $this->wgServer();
        $order = $this->purchaseOrder($this->amir(), $this->unlimited($server), $server);
        $dead = self::client(['transferRx' => null, 'transferTx' => null]);
        $this->panelHttp()->raw(...[self::answer([]), ...self::roomy(), self::refusal(500, 'Server Error'), self::answer([$dead]), self::answer([$dead]), self::refusal(500, 'Server Error'), self::answer([])]);

        $this->paidByCard($order);

        self::assertSame([OrderStatus::Failed, 0], [$order->refresh()->status, Subscription::query()->count()]);
        self::assertSame(['POST /wg/api/client', 'DELETE /wg/api/client/7'], $this->writes(), 'and it is taken back');
        self::assertStringContainsString('Server Allowed IPs', (string) $order->diagnosis);
        self::assertSame(['DELETE /wg/api/client/7', self::LIST], array_slice($this->panelHttp()->calls(), -2), 'the delete\'s error, looked into');
        self::assertFalse(ReportMessage::query()->where('text', 'like', '%شاید کلاینتی روی پنل%')->exists());
        self::assertStringNotContainsString('شاید کلاینت', (string) $order->diagnosis);
    }

    /** The panel gives its whole list whatever page is asked: one past the host's memory costs no customer their sale. */
    public function testASaleGoesThroughThoughThePanelsListIsTooLargeToCount(): void
    {
        $server = $this->wgServer();
        $large = new Response(200, ['Content-Length' => (string) (PanelHttp::ANSWER_MOST + 1)], '[]');
        $this->panelHttp()->raw(self::answer([]), self::interface(), $large, self::made(), self::answer([self::client()]), self::answer([self::client()]), self::file());

        self::assertSame(OrderStatus::Fulfilled, $this->buy($this->amir(), $this->unlimited($server), $server)->refresh()->status);
    }

    public function testASaleOnAFullNetworkSaysSoAndSendsNothing(): void
    {
        $server = $this->wgServer();
        $order = $this->purchaseOrder($this->amir(), $this->unlimited($server), $server);
        $others = array_map(static fn(int $id): array => self::client(['id' => $id, 'name' => "other_{$id}"]), range(1, 253));
        $this->panelHttp()->raw(self::answer([]), self::interface(), self::answer($others), self::answer([]));

        $this->paidByCard($order);

        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        self::assertStringContainsString('برای 253 کلاینت', (string) $order->diagnosis);
        self::assertSame([], $this->writes());
    }

    public function testOfClientsThatShareANameTheShopsIsMadeUnderTheNext(): void
    {
        $server = $this->wgServer();
        $next = self::client(['name' => 'amir_2']);
        $this->panelHttp()->raw(...[self::answer([self::client(['id' => 3]), self::client(['id' => 4])]), self::answer([]), ...self::roomy(), self::made(), self::answer([$next]), self::answer([$next]), self::file()]);

        $service = $this->buy($this->amir(), $this->unlimited($server), $server)->refresh()->subscription()->sole();

        self::assertSame('amir_2', $service->remote_name);
        self::assertSame('amir_2', $this->panelHttp()->params(4)['name'], 'no create was sent for the first');
    }

    public function testASaleWhoseCreateGotNoAnswerKeepsTheClientThePanelMade(): void
    {
        $server = $this->wgServer();
        $this->panelHttp()->raw(self::answer([]), ...self::roomy());
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(self::answer([self::client()]), self::answer([self::client()]), self::file());

        $service = $this->buy($this->amir(), $this->unlimited($server), $server)->refresh()->subscription()->sole();

        self::assertSame('amir_1.conf', self::fileOf($service)[0]);
        self::assertCount(1, $this->writes(), 'looked for, never made again');
    }

    // --- a renewal ------------------------------------------------------------------------------------------------

    public function testARenewalOfARunningServicePostsTheClientBackWithItsNewEnd(): void
    {
        $server = $this->wgServer();
        $service = $this->serviceOn($server, ['expires_at' => now()->addDays(10), 'starts_at' => now()->subDays(20)]);
        $now = self::client(['expiresAt' => '2027-01-07T12:00:00.000Z', 'transferRx' => self::GIB]);
        $renewed = ['expiresAt' => '2027-02-06T12:00:00.000Z'] + $now;
        $this->panelHttp()->raw(self::answer([$now]), self::answer([$now]), self::answer($now), self::yes(), self::answer([$renewed]));

        $this->renew($service);

        self::assertSame(['POST /wg/api/client/7'], $this->writes());
        $sent = $this->panelHttp()->params(3);
        self::assertSame(['2027-02-06T12:00:00.000Z', true, ['9.9.9.9'], '10.8.0.2'], [$sent['expiresAt'], $sent['enabled'], $sent['dns'], $sent['ipv4Address']], 'what the owner set in the panel goes back as it was');
        self::assertSame([SubscriptionStatus::Active, '2027-02-06 12:00:00', self::GIB], [$service->status, $service->expires_at?->format('Y-m-d H:i:s'), $service->usedBytes()], 'its count goes on');
    }

    /** The panel switched it off by itself as it ended, and its count went with it: the renewal switches it on. */
    public function testARenewalOfAnEndedServiceSwitchesItsClientOnAgain(): void
    {
        $server = $this->wgServer();
        $service = $this->serviceOn($server, ['status' => SubscriptionStatus::Expired, 'starts_at' => now()->subDays(31), 'expires_at' => now()->subDay(), 'ended_at' => now()->subDay(), 'upload_bytes' => 5]);
        $ended = self::client(['expiresAt' => '2026-12-27T12:00:00.000Z', 'enabled' => false, 'transferRx' => null, 'transferTx' => null, 'latestHandshakeAt' => null]);
        // Read as it is; read for the reset, which has nothing to zero here; then the change.
        $this->panelHttp()->raw(self::answer([$ended]), self::answer([$ended]), self::answer([$ended]), self::answer($ended), self::yes(), self::answer([self::client(['transferRx' => 0, 'transferTx' => 0])]));

        $this->renew($service);

        self::assertSame(['POST /wg/api/client/7'], $this->writes(), 'one change does both');
        $sent = $this->panelHttp()->params(4);
        self::assertSame([self::MONTH, true], [$sent['expiresAt'], $sent['enabled']]);
        self::assertSame([SubscriptionStatus::Active, '2027-01-27 12:00:00', 0], [$service->status, $service->expires_at?->format('Y-m-d H:i:s'), $service->usedBytes()]);
    }

    /** Such a plan is not offered for the renewal; ordered and paid all the same, it changes nothing and says why. */
    public function testAServiceIsNotRenewedOnAPlanWithATrafficLimit(): void
    {
        $server = $this->wgServer();
        $service = $this->serviceOn($server);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $renewals = $this->service(CustomerRenewal::class);
        self::assertNotContains($plan->id, $renewals->choices($service)->modelKeys(), 'not among the plans its customer picks from');
        self::assertSame(RenewalRefusal::PlanNotOffered, $renewals->refusal($service, $plan->id), 'nor taken from an old button: stopped before any payment');

        $this->service(WalletService::class)->credit($service->user, $plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($service->user, $service, $plan);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame([OrderStatus::Failed, ServerSelector::NO_QUOTA_RENEWAL, null], [$order->refresh()->status, $order->notes, $order->diagnosis]);
        self::assertSame([], $this->panelHttp()->calls());
        self::assertSame([SubscriptionStatus::Active, 0, '2027-01-27 12:00:00'], [$service->refresh()->status, $service->traffic_limit_bytes, $service->expires_at?->format('Y-m-d H:i:s')]);
    }

    /** Kept by the panel and never handed to WireGuard, a renewal is not done; tried again, it leaves the service on. */
    public function testARenewalWireGuardNeverGotIsNotRecordedAndItsRetrySwitchesTheClientOn(): void
    {
        $server = $this->wgServer();
        $service = $this->serviceOn($server, ['status' => SubscriptionStatus::Expired, 'starts_at' => now()->subDays(31), 'expires_at' => now()->subDay(), 'ended_at' => now()->subDay()]);
        $ended = self::client(['expiresAt' => '2026-12-27T12:00:00.000Z', 'enabled' => false]);
        $dead = self::client(['transferRx' => null, 'transferTx' => null]);
        $this->service(WalletService::class)->credit($service->user, $service->plan->price ?? '0', 'test');
        $order = $this->service(OrderService::class)->createRenewal($service->user, $service, $service->plan ?? self::fail('no plan'));
        $this->panelHttp()->raw(self::answer([$ended]), self::answer([$ended]), self::answer([$ended]), self::answer($ended), self::refusal(500, 'Server Error'), self::answer([$dead]));
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        self::assertSame(self::MONTH, $this->panelHttp()->params(4)['expiresAt']);

        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::answer([$dead]), self::answer([$dead]), self::answer($dead), self::yes(), self::answer([self::client()]));
        $this->service(OrderActions::class)->retry(Order::query()->findOrFail($order->id));

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->diagnosis);
        self::assertSame([SubscriptionStatus::Active, '2027-01-27 12:00:00'], [$service->refresh()->status, $service->expires_at?->format('Y-m-d H:i:s')], 'renewed once');
        $update = array_search('POST /wg/api/client/7', $this->panelHttp()->calls(), true);
        self::assertIsInt($update);
        self::assertSame([self::MONTH, true], [$this->panelHttp()->params($update)['expiresAt'], $this->panelHttp()->params($update)['enabled']], 'the same end again, switched on');
        self::assertCount(1, $this->writes());
    }

    // --- a switch and a delete ------------------------------------------------------------------------------------

    public function testAServiceIsSwitchedOffAndOn(): void
    {
        $service = $this->serviceOn($this->wgServer());
        $off = self::client(['enabled' => false, 'transferRx' => null, 'transferTx' => null]);
        $provisioning = $this->service(ProvisioningService::class);

        $this->panelHttp()->raw(self::answer([self::client()]), self::yes(), self::answer([$off]));
        self::assertTrue($provisioning->setEnabled($service, false));
        self::assertSame(SubscriptionStatus::Disabled, $service->refresh()->status);

        $this->panelHttp()->raw(self::answer([$off]), self::yes(), self::answer([self::client()]));
        self::assertTrue($provisioning->setEnabled($service, true));
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);
        self::assertSame(['POST /wg/api/client/7/disable', 'POST /wg/api/client/7/enable'], $this->writes());
    }

    /**
     * WireGuard has the client still: the service is not called off, the panel's row is put back on — or its next change
     * that gets through would cut the customer off —, and asked again the switch is sent again.
     */
    public function testASwitchOffWireGuardNeverGotIsNotRecordedAndIsSentAgain(): void
    {
        $service = $this->serviceOn($this->wgServer());
        $provisioning = $this->service(ProvisioningService::class);

        $this->panelHttp()->raw(...self::failedSwitchOff());
        $failure = null;
        try {
            $provisioning->setEnabled($service, false);
        } catch (ProviderException $failure) {
        }
        self::assertNotNull($failure);
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);
        self::assertSame(['POST /wg/api/client/7/disable', 'POST /wg/api/client/7/enable'], $this->writes());

        $this->panelHttp()->raw(self::answer([self::client()]), self::yes(), self::answer([self::client(['enabled' => false])]));
        self::assertTrue($provisioning->setEnabled($service, false));
        self::assertSame(SubscriptionStatus::Disabled, $service->refresh()->status);
        self::assertCount(3, $this->writes());
    }

    /** One that ended while support had it off: the panel would refuse to switch it on, and its renewal does it. */
    public function testAnEndedServiceSwitchedOnIsEndedAndNothingIsSent(): void
    {
        $service = $this->serviceOn($this->wgServer(), ['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()->subDays(2), 'starts_at' => now()->subDays(31), 'expires_at' => now()->subDay()]);
        $ended = self::client(['expiresAt' => '2026-12-27T12:00:00.000Z', 'enabled' => false]);

        $this->panelHttp()->raw(self::answer([$ended]));
        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, true));
        self::assertSame([], $this->writes());

        $this->panelHttp()->raw(self::answer([$ended]));
        $this->service(ProvisioningService::class)->syncServer($service->server->refresh());
        self::assertSame(SubscriptionStatus::Expired, $service->refresh()->status, 'support\'s mark is gone, its end stands');
    }

    /** To a delete of a client it does not have the panel says yes: the shop deletes what it just read, and no other. */
    public function testAServiceIsDeletedAndOneGoneAlreadyIsDeletedAllTheSame(): void
    {
        $server = $this->wgServer();
        $provisioning = $this->service(ProvisioningService::class);

        $this->panelHttp()->raw(self::answer([self::client(['id' => 6, 'name' => 'amir_10']), self::client()]), self::yes(), self::answer([self::client(['enabled' => false])]), self::yes());
        self::assertTrue($provisioning->delete($this->serviceOn($server)));
        self::assertSame(['POST /wg/api/client/7/disable', 'DELETE /wg/api/client/7'], $this->writes(), 'off WireGuard first');

        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::answer([self::client(['id' => 6, 'name' => 'amir_10'])]));
        self::assertTrue($provisioning->delete($this->serviceOn($server)));
        self::assertSame([self::LIST], $this->panelHttp()->calls(), 'nothing sent for one that is not there');
        self::assertSame(0, Subscription::query()->count());
    }

    /** A panel that cannot tell WireGuard keeps the client connected: its service is not deleted, and the owner can try again. */
    public function testAServiceWhoseClientStaysConnectedIsNotDeleted(): void
    {
        $server = $this->wgServer();
        $service = $this->serviceOn($server);
        $provisioning = $this->service(ProvisioningService::class);

        $this->panelHttp()->raw(...self::failedSwitchOff());
        $failure = null;
        try {
            $provisioning->delete($service);
        } catch (ProviderException|ChangeUnsureException $failure) {
        }
        self::assertNotNull($failure);
        self::assertSame(['POST /wg/api/client/7/disable', 'POST /wg/api/client/7/enable'], $this->writes(), 'kept on in the panel too');
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status, 'there, and kept');

        $this->panelHttp()->raw(self::answer([self::client()]), self::yes(), self::answer([self::client(['enabled' => false])]), self::yes());
        self::assertTrue($provisioning->delete($service));
        self::assertSame(0, Subscription::query()->count());
    }

    /** The old panel would not let the client go, so nothing moved: its row is on again, as the service that stays there is. */
    public function testAMoveTheOldPanelStoppedLeavesItsClientSwitchedOn(): void
    {
        $from = $this->wgServer();
        $to = $this->panelServer('WG 2', ['base_url' => 'https://other.example', 'is_active' => true] + self::wgLogin());
        $service = $this->serviceOn($from);
        $this->planEntry($service->plan ?? self::fail('no plan'), $to);
        $off = self::client(['enabled' => false]);
        $this->panelHttp()->raw(...[
            self::answer([self::client()]), // the service as it is
            self::answer([]), ...self::roomy(), self::made(), self::answer([self::client()]), self::answer([self::client()]), self::file(), // its new client
            ...self::failedSwitchOff(),
            self::answer([self::client()]), self::yes(), self::answer([$off]), self::yes(), // the new one taken back
        ]);

        $refused = null;
        try {
            $this->service(ProvisioningService::class)->move($service, $to, false);
        } catch (MoveException $refused) {
        }

        self::assertNotNull($refused);
        self::assertSame([$from->id, SubscriptionStatus::Active], [$service->refresh()->server_id, $service->status]);
        $old = array_values(array_filter($this->writes(), static fn(string $call): bool => str_contains($call, ' /wg/')));
        self::assertSame(['POST /wg/api/client/7/disable', 'POST /wg/api/client/7/enable'], $old);
        self::assertSame(['POST /api/client/7/disable', 'DELETE /api/client/7'], array_slice($this->writes(), -2), 'the new client alone is deleted');
    }

    /** Another client by the service's name, made by hand: neither is touched, and the service is not called gone. */
    public function testTwoClientsByOneNameAreLeftAloneAndTheServiceStays(): void
    {
        $server = $this->wgServer();
        $service = $this->serviceOn($server);
        $two = self::answer([self::client(), self::client(['id' => 9])]);

        $this->panelHttp()->raw($two);
        $failure = null;
        try {
            $this->service(ProvisioningService::class)->delete($service);
        } catch (ProviderException $failure) {
        }
        self::assertNotNull($failure);

        $this->panelHttp()->raw($two, $two);
        $this->service(ProvisioningService::class)->syncServer($server->refresh());
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);
        self::assertSame([], $this->writes());
    }

    // --- the sync -------------------------------------------------------------------------------------------------

    /** The count is the server's own: after a restart the row shows what it has counted since, and nothing is lost of it but that. */
    public function testASyncReadsTheUsageAndShowsItFromZeroAfterARestart(): void
    {
        $server = $this->wgServer();
        $service = $this->serviceOn($server);
        $gone = $this->serviceOn($server, ['remote_name' => 'amir_2']);
        $provisioning = $this->service(ProvisioningService::class);

        $this->panelHttp()->raw(self::answer([self::client(['transferRx' => self::GIB, 'transferTx' => 4 * self::GIB])]), self::answer([]));
        $provisioning->syncServer($server);
        self::assertSame([self::GIB, 4 * self::GIB, SubscriptionStatus::Active], [$service->refresh()->upload_bytes, $service->download_bytes, $service->status]);
        self::assertSame(SubscriptionStatus::Deleted, $gone->refresh()->status, 'asked for by its name before it is called gone');
        self::assertStringContainsString('filter=amir_2', $this->panelHttp()->request(1)->getUri()->getQuery());

        $this->panelHttp()->raw(self::answer([self::client(['transferRx' => 0, 'transferTx' => 7, 'latestHandshakeAt' => null])]));
        $provisioning->syncServer($server->refresh());
        self::assertSame([7, 0, SubscriptionStatus::Active], [$service->refresh()->usedBytes(), $service->prior_used_bytes, $service->status], 'unlimited: a count that fell ends nothing and is kept nowhere');

        // The panel's next release answers in pages: the same services.
        $this->panelHttp()->raw(self::answer(['clients' => [self::client(['transferRx' => 1, 'transferTx' => 9])], 'total' => 1, 'page' => 1, 'pageSize' => 100]));
        $provisioning->syncServer($server->refresh());
        self::assertSame(10, $service->refresh()->usedBytes());
    }

    // --- helpers --------------------------------------------------------------------------------------------------

    /** A wg-easy server as the form leaves it: checked, serving no links, handing over configs. */
    private function wgServer(): Server
    {
        return $this->panelServer('WG', ['base_url' => self::ADDRESS] + self::wgLogin());
    }

    /** @return array<string, mixed> What every wg-easy server here has but its address */
    private static function wgLogin(): array
    {
        return ['driver' => 'wg-easy', 'api_token' => null, 'username' => 'admin', 'password' => 'a long password', 'serves_subscriptions' => false, 'meta' => ['delivery' => 'configs']];
    }

    /**
     * The panel's answers while WireGuard takes no change from it, to a switch-off of a running client, to the switch
     * back on, and to the shop's look after: each switch is written down, then answered with an error.
     *
     * @return list<Response>
     */
    private static function failedSwitchOff(): array
    {
        $on = self::answer([self::client()]);
        $left = self::answer([self::client(['enabled' => false, 'transferRx' => 5, 'transferTx' => 5])]);
        $error = self::refusal(500, 'Server Error');

        return [$on, $error, $left, $error, $on, $on];
    }

    private function amir(): User
    {
        return $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
    }

    /** A month of unlimited traffic, sold on the whole of `$server`. */
    private function unlimited(Server $server): Plan
    {
        return $this->plan(['traffic_gb' => 0, 'duration_hours' => 720], $server);
    }

    /**
     * A running service of unlimited traffic on `$server`, its client `amir_1`.
     *
     * @param array<string, mixed> $overrides
     */
    private function serviceOn(Server $server, array $overrides = []): Subscription
    {
        $customer = User::query()->where('telegram_id', 4242)->first() ?? $this->amir();

        return $this->subscription($customer, $this->unlimited($server), $server, 'amir_1', $overrides + ['subscription_url' => null]);
    }

    /** @return list<string> The writes sent, in order */
    private function writes(): array
    {
        return array_values(array_filter($this->panelHttp()->calls(), static fn(string $call): bool => !str_starts_with($call, 'GET ')));
    }

    /** @return array{string|null, string|null} The name and the text of the one file the service keeps */
    private static function fileOf(Subscription $service): array
    {
        $configs = $service->refresh()->configs ?? [];
        self::assertCount(1, $configs);
        $file = ConfigFile::read($configs[0]);

        return [$file?->name, $file?->text];
    }

    /**
     * A client as wg-easy lists it, and — but for the last five — as it gives one: running to the end of a month.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function client(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7, 'userId' => 1, 'interfaceId' => 'wg0', 'name' => 'amir_1', 'ipv4Address' => '10.8.0.2', 'ipv6Address' => 'fdcc::2', 'publicKey' => 'DDDD',
            'preUp' => '', 'postUp' => '', 'preDown' => '', 'postDown' => '', 'expiresAt' => self::MONTH, 'allowedIps' => null, 'serverAllowedIps' => [], 'firewallIps' => null,
            'persistentKeepalive' => 0, 'mtu' => 1420, 'dns' => ['9.9.9.9'], 'serverEndpoint' => null, 'enabled' => true, 'createdAt' => '2026-12-28 12:00:00', 'updatedAt' => '2026-12-28 12:00:00',
            'oneTimeLink' => null, 'latestHandshakeAt' => null, 'endpoint' => null,
        ] + (($overrides['enabled'] ?? true) === false ? ['transferRx' => null, 'transferTx' => null] : ['transferRx' => 0, 'transferTx' => 0]);
    }

    private static function interface(): Response
    {
        return self::answer(['name' => 'wg0', 'device' => 'eth0', 'port' => 51820, 'publicKey' => 'BBBB', 'ipv4Cidr' => '10.8.0.0/24', 'ipv6Cidr' => 'fdcc::/112', 'mtu' => 1420, 'jC' => 7, 'enabled' => true, 'firewallEnabled' => false]);
    }

    /** @return list<Response> The answers to a look for a free address: the network, and its clients so far */
    private static function roomy(): array
    {
        return [self::interface(), self::answer([])];
    }

    /** @param array<string, mixed> $overrides */
    private static function defaults(array $overrides = []): Response
    {
        return self::answer($overrides + ['id' => 'wg0', 'defaultDns' => ['1.1.1.1'], 'defaultAllowedIps' => ['0.0.0.0/0', '::/0'], 'defaultJC' => 7, 'defaultJMin' => 10, 'defaultJMax' => 1000, 'defaultI1' => null, 'host' => 'vpn.example', 'port' => 51820]);
    }

    private static function made(): Response
    {
        return self::answer(['success' => true, 'clientId' => 7]);
    }

    private static function yes(): Response
    {
        return self::answer(['success' => true]);
    }

    private static function file(): Response
    {
        return new Response(200, ['Content-Type' => 'application/octet-stream'], rtrim(self::FILE));
    }

    private static function refusal(int $status, string $said): Response
    {
        return self::answer(['error' => true, 'statusCode' => $status, 'statusMessage' => $said, 'message' => $said], $status);
    }

    /**
     * A wg-easy server's form as the screen sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = []): array
    {
        return $overrides + ['driver' => 'wg-easy', 'name' => 'WG', 'base_url' => self::ADDRESS, 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'a long password', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }

    private static function answer(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

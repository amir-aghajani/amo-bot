<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Drivers\Wui\WuiClient;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ChangeUnsureException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Users\Services\WalletService;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\PanelFailures;

/**
 * A W-UI panel through the generic code, against a fake of its API: added and checked on the servers screen with the
 * owner's token or an operator's, sold through a plan's tunnels under a name the shop makes sure is free, renewed after
 * its one wait for a first connection, given a new link, synced page by page, and delivering configs — nothing outside
 * the connector knows which panel it is.
 */
final class WuiConnectorTest extends HttpTestCase
{
    private const OWNER = 'wui_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM';
    private const OPERATOR = 'wuo_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM';
    private const ADDRESS = 'https://vpn.example:2053/k3x9';
    private const TOKEN = 'k9Zt3XvQm1Lr8Yw2Ns6Pb0Hd4Gf7Jc5A';
    private const NEW_TOKEN = 'Zz8Yy7Xx6Ww5Vv4Uu3Tt2Ss1Rr0Qq9Pp';
    private const LINKS = 'https://vpn.example:2053/subscribe/';
    private const GIB = 1024 ** 3;

    /** What GET /api/meta answers a caller let in. */
    private const META = ['version' => 'v3.4.3', 'protocols' => ['openvpn', 'wireguard'], 'locales' => ['en', 'fa'], 'defaultLocale' => 'en', 'enforcementActive' => true, 'shapingActive' => true];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-24 12:00:00');
        $this->loginAsAdmin();
    }

    // --- the servers screen ---------------------------------------------------------------------------------------

    public function testAddingAServerWithTheOwnersTokenStoresItsTunnels(): void
    {
        $this->panelHttp()->raw(self::answer(self::META), self::page([]), self::answer(self::overview()), self::answer(self::tunnels()), self::linkService());

        $response = $this->postJson('/api/admin/servers', self::form(['base_url' => self::ADDRESS . '/']));
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode(), (string) json_encode($data));
        self::assertSame('W-UI', $data['server']['driver_label']);
        self::assertTrue($data['probe']['ok']);
        self::assertTrue($data['server']['serves_subscriptions']);
        self::assertSame(['GET /k3x9/api/meta', 'GET /k3x9/api/clients', 'GET /k3x9/api/overview/full', 'GET /k3x9/api/interfaces', 'GET /k3x9/api/subscription'], $this->panelHttp()->calls());
        self::assertSame('Bearer ' . self::OWNER, $this->panelHttp()->request(0)->getHeaderLine('Authorization'));

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertNotSame(self::OWNER, $server->getRawOriginal('api_token'), 'stored encrypted');
        $inbounds = $server->inbounds()->oldest('id')->get();
        self::assertSame(['1', '2'], $inbounds->pluck('remote_key')->all());
        self::assertSame(['wg0', 'reality (frankfurt)'], $inbounds->pluck('remark')->all());
        self::assertSame(['wireguard', 'vless'], $inbounds->pluck('protocol')->all());
    }

    /** An operator's token is told nothing of the host nor of the settings, and lists what it sells on alone. */
    public function testAddingAServerWithAnOperatorsTokenStoresTheTunnelsItSellsOn(): void
    {
        $this->panelHttp()->raw(
            self::answer(self::META),
            self::page([]),
            self::answer([['id' => 2, 'name' => 'reality', 'protocol' => 'xray-native', 'status' => 'up', 'clients' => 3, 'online' => 1]]),
            self::answer(self::tunnels()),
            self::page([self::panelCustomer()]),
            self::link(),
        );

        $data = $this->decode($this->postJson('/api/admin/servers', self::form(['api_token' => self::OPERATOR])));

        self::assertTrue($data['probe']['ok'], (string) json_encode($data));
        self::assertNull($data['probe']['status']);
        self::assertTrue($data['server']['serves_subscriptions'], 'told beside a customer\'s link');
        self::assertSame(['GET /k3x9/api/meta', 'GET /k3x9/api/clients', 'GET /k3x9/api/operator/servers', 'GET /k3x9/api/interfaces', 'GET /k3x9/api/clients', 'GET /k3x9/api/clients/7/subscription'], $this->panelHttp()->calls());
        self::assertSame(['2'], Server::query()->findOrFail($data['server']['id'])->inbounds()->pluck('remote_key')->all());
    }

    public function testTheCheckRefusesAnotherPanelAnOldOneATokenNotTakenAndAPausedOperator(): void
    {
        $cases = [
            'the dashboard\'s page, or another site\'s' => [[new Response(200, ['Content-Type' => 'text/html'], '<!doctype html><title>W-UI</title>')], 'مسیر مخفی'],
            'another panel\'s JSON' => [[self::answer(['success' => true, 'obj' => []])], 'مسیر مخفی'],
            'a path outside the secret one' => [[new Response(404, ['Content-Type' => 'text/plain'], '404 page not found')], 'k3x9'],
            'an older W-UI' => [[self::answer(['version' => 'v3.2.0'] + self::META), self::page([])], WuiClient::FLOOR],
            'a token not taken' => [[self::answer(array_diff_key(self::META, ['version' => true])), self::refusal(401, 'that access token is not valid')], 'API Token'],
            'an operator paused' => [[self::answer(array_diff_key(self::META, ['version' => true])), self::refusal(401, 'your account\'s term has ended')], 'متوقف'],
            'an admin without the customers\' page' => [[self::answer(self::META), self::refusal(403, 'this page is not one of yours')], 'Customers'],
        ];
        foreach ($cases as $case => [$answers, $says]) {
            $this->panelHttp()->reset();
            $this->panelHttp()->raw(...$answers);

            $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form(['api_token' => self::OPERATOR])))['probe'];

            self::assertFalse($probe['ok'], $case);
            self::assertStringContainsString($says, $probe['error'], $case);
            self::assertCount(count($answers), $this->panelHttp()->calls(), "{$case}: nothing asked after it");
        }
        self::assertSame(0, Server::query()->count());
    }

    /** The subscription service is off on a new panel: the server is added, and says what to switch on before it sells. */
    public function testAPanelWithItsSubscriptionServiceOffSellsNoLink(): void
    {
        $this->panelHttp()->raw(self::answer(self::META), self::page([]), self::answer(self::overview()), self::answer(self::tunnels()), self::linkService(on: false));

        $data = $this->decode($this->postJson('/api/admin/servers', self::form()));

        self::assertTrue($data['probe']['ok']);
        self::assertFalse($data['server']['serves_subscriptions']);
        self::assertStringContainsString('Subscription', $data['probe']['capabilities']['no_links']);

        // Switched off after the server was checked: a sale asks first, and makes nobody.
        $server = $this->wuiServer();
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $this->service(WalletService::class)->credit($customer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($customer, $plan, $server);
        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::linkService(on: false));
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        self::assertSame(['GET /k3x9/api/subscription'], $this->panelHttp()->calls());
        self::assertSame(0, Subscription::query()->count());
    }

    // --- a sale ---------------------------------------------------------------------------------------------------

    public function testASaleMakesACustomerWaitingForItsFirstConnectionAndASyncLearnsItsDeadline(): void
    {
        $server = $this->wuiServer();
        // 36 hours: the panel waits in whole days, so two.
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 36, 'ip_limit' => 2], $server);
        $this->panelHttp()->raw(self::linkService(), self::page([]), self::answer(self::waiting(['durationDays' => 2, 'deviceLimit' => 2]), 201), self::page([self::waiting()]), self::link());

        $order = $this->buy($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $plan, $server);

        self::assertSame(['GET /k3x9/api/subscription', 'GET /k3x9/api/clients', 'POST /k3x9/api/clients', 'GET /k3x9/api/clients', 'GET /k3x9/api/clients/7/subscription'], $this->panelHttp()->calls());
        self::assertStringContainsString('search=amir_1&', $this->panelHttp()->request(1)->getUri()->getQuery(), 'the name first: the panel would make a second by it');
        $sent = $this->panelHttp()->params(2);
        ksort($sent);
        self::assertSame(['deviceLimit' => 2, 'durationDays' => 2, 'enabled' => true, 'interfaceIds' => [1], 'name' => 'amir_1', 'note' => '4242 | amir', 'quotaBytes' => 30 * self::GIB, 'resetCycle' => 'none', 'startOnFirstUse' => true, 'telegramId' => 4242], $sent);

        $service = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertSame(['amir_1', self::LINKS . self::TOKEN, 2], [$service->remote_name, $service->subscription_url, (int) $service->ip_limit], 'the link on https, as the panel is reached');
        self::assertNull($service->expires_at, 'the clock waits for the first connection');

        // The customer connected: the panel started its two days, and counted some traffic.
        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::page([self::waiting(['durationDays' => 2, 'deviceLimit' => 2, 'activatedAt' => '2026-12-24T13:00:00.123456789Z', 'expiresAt' => '2026-12-26T13:00:00.123456789Z', 'usedBytes' => 5 * self::GIB, 'upBytes' => self::GIB, 'downBytes' => 4 * self::GIB])]));
        $this->service(ProvisioningService::class)->syncServer($server->refresh());

        self::assertSame(['GET /k3x9/api/clients'], $this->panelHttp()->calls(), 'the links\' prefix is known from the sale');
        $service->refresh();
        self::assertSame('2026-12-26 13:00:00', $service->expires_at?->format('Y-m-d H:i:s'));
        self::assertSame(5 * self::GIB, $service->usedBytes());
    }

    public function testANameAnotherCustomerHoldsGivesWayToTheNextWithoutACreateSentForIt(): void
    {
        $server = $this->wuiServer();
        $this->panelHttp()->raw(self::linkService(), self::page([self::panelCustomer(['id' => 3, 'subId' => 'somebody-else-1'])]), self::page([]), self::answer(self::waiting(['name' => 'amir_2']), 201), self::page([]), self::link());

        $order = $this->buy($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server);

        self::assertSame(['GET /k3x9/api/subscription', 'GET /k3x9/api/clients', 'GET /k3x9/api/clients', 'POST /k3x9/api/clients', 'GET /k3x9/api/clients', 'GET /k3x9/api/clients/7/subscription'], $this->panelHttp()->calls(), 'whether links are served is asked once a sale');
        self::assertSame('amir_2', $this->panelHttp()->params(3)['name']);
        self::assertSame('amir_2', $order->refresh()->subscription()->sole()->remote_name);
    }

    public function testASaleWhoseCreateGotNoAnswerKeepsTheCustomerThePanelMade(): void
    {
        $server = $this->wuiServer();
        $this->panelHttp()->raw(self::linkService(), self::page([]));
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(self::page([self::waiting()]), self::link());

        $order = $this->buy($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server);

        self::assertSame(['GET /k3x9/api/subscription', 'GET /k3x9/api/clients', 'POST /k3x9/api/clients', 'GET /k3x9/api/clients', 'GET /k3x9/api/clients/7/subscription'], $this->panelHttp()->calls(), 'looked for, never made again');
        self::assertSame(self::LINKS . self::TOKEN, $order->refresh()->subscription()->sole()->subscription_url);
    }

    // --- a renewal ------------------------------------------------------------------------------------------------

    /** The panel lets a customer wait once: a service that connected before starts its new term as it is renewed. */
    public function testARenewalOfAServiceThatOnceConnectedIsADeadlineFromNow(): void
    {
        $server = $this->wuiServer();
        $service = $this->subscription($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server, 'amir_1', [
            'status' => SubscriptionStatus::Expired,
            'starts_at' => now()->subDays(31),
            'expires_at' => now()->subDay(),
            'ended_at' => now()->subDay(),
            'subscription_url' => self::LINKS . self::TOKEN,
        ]);
        $ended = self::waiting(['status' => 'expired', 'activatedAt' => '2026-11-23T12:00:00Z', 'expiresAt' => '2026-12-23T12:00:00Z', 'usedBytes' => 9 * self::GIB]);
        $reset = ['usedBytes' => 0] + $ended;
        $this->panelHttp()->raw(
            self::page([$ended]), // the service read as it is
            self::link(),
            self::answer($ended),
            self::answer($reset),
            self::answer($reset),
            self::answer(['status' => 'active', 'startOnFirstUse' => false, 'durationDays' => 0, 'expiresAt' => '2027-01-23T12:00:00Z'] + $reset),
        );

        $this->renew($service);

        self::assertSame(['GET /k3x9/api/clients', 'GET /k3x9/api/clients/7/subscription', 'GET /k3x9/api/clients/7', 'POST /k3x9/api/clients/7/reset', 'GET /k3x9/api/clients/7', 'PATCH /k3x9/api/clients/7'], $this->panelHttp()->calls());
        $sent = $this->panelHttp()->params(5);
        self::assertSame([false, '2027-01-23T12:00:00Z', 'active', 30 * self::GIB], [$sent['startOnFirstUse'], $sent['expiresAt'], $sent['status'], $sent['quotaBytes']]);
        self::assertArrayNotHasKey('interfaceIds', $sent, 'its tunnels stay');
        self::assertSame([SubscriptionStatus::Active, '2027-01-23 12:00:00', 0], [$service->status, $service->expires_at?->format('Y-m-d H:i:s'), $service->usedBytes()]);
    }

    // --- a new link -----------------------------------------------------------------------------------------------

    public function testANewLinkRenewsTheWireGuardFileAndMakesTheXrayFileAnew(): void
    {
        $server = $this->wuiServer();
        $service = $this->withLink($server);
        $this->panelHttp()->raw(
            self::page([self::onTwoTunnels()]),
            self::link(),
            self::answer(self::tunnels()),
            self::rotated(),
            self::answer([['id' => 21, 'deviceName' => 'user-2'], ['id' => 22, 'deviceName' => 'user-2']], 201),
            new Response(204),
            new Response(204),
        );

        $this->service(ProvisioningService::class)->rotateLink($service);

        self::assertSame([
            'GET /k3x9/api/clients',
            'GET /k3x9/api/clients/7/subscription',
            'GET /k3x9/api/interfaces',
            'POST /k3x9/api/clients/7/rotate-keys',
            'POST /k3x9/api/clients/7/devices',
            'DELETE /k3x9/api/devices/11',
            'DELETE /k3x9/api/devices/12',
        ], $this->panelHttp()->calls());
        self::assertSame(self::LINKS . self::NEW_TOKEN, $service->refresh()->subscription_url);
    }

    /** Stopped half way, the old link is dead while the old Xray config works on: unsure, and the link there is now kept. */
    public function testANewLinkStoppedHalfWayIsUnsureAndKeepsTheLinkThePanelHas(): void
    {
        $server = $this->wuiServer();
        $service = $this->withLink($server);
        $now = self::onTwoTunnels(['subId' => self::NEW_TOKEN]);
        $this->panelHttp()->raw(
            self::page([self::onTwoTunnels()]),
            self::link(),
            self::answer(self::tunnels()),
            self::rotated(),
            self::refusal(400, 'Every address on reality is in use. Give it a wider subnet', 'interface.addressesExhausted'),
            self::answer($now), // how the panel stands
            self::page([$now]), // whose the old link is
        );

        $failure = null;
        try {
            $this->service(ProvisioningService::class)->rotateLink($service);
        } catch (ChangeUnsureException $failure) {
        }

        self::assertNotNull($failure, 'neither done nor not done');
        self::assertSame(['POST /k3x9/api/clients/7/rotate-keys', 'POST /k3x9/api/clients/7/devices'], array_values(array_filter($this->panelHttp()->calls(), static fn(string $call): bool => !str_starts_with($call, 'GET '))), 'each sent once');
        self::assertSame(self::LINKS . self::NEW_TOKEN, $service->refresh()->subscription_url, 'the old one opens nothing any more');
    }

    /**
     * A new link whose answer was lost: the new one is found on the panel, but the first step makes it before the rest is
     * done — the user's own link, an Xray file —, so it is no word that the old ones are dead. Unsure, to be asked again.
     */
    public function testALostNewLinkIsUnsureThoughTheNewOneIsFoundOnThePanel(): void
    {
        $server = $this->wuiServer();
        $service = $this->withLink($server);
        $now = self::panelCustomer(['subId' => self::NEW_TOKEN]);
        $this->panelHttp()->raw(self::page([self::panelCustomer()]), self::link());
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(self::answer($now), self::page([$now]));

        $failure = null;
        try {
            $this->service(ProvisioningService::class)->rotateLink($service);
        } catch (ChangeUnsureException $failure) {
        }

        self::assertNotNull($failure);
        self::assertSame(self::LINKS . self::NEW_TOKEN, $service->refresh()->subscription_url);
        self::assertCount(1, array_filter($this->panelHttp()->calls(), static fn(string $call): bool => str_starts_with($call, 'POST ')), 'asked for once');
    }

    // --- a customer brought in from a node ------------------------------------------------------------------------

    /**
     * The panel would leave such a customer working on its node, without a limit, once deleted: the shop's first delete
     * switches it off and keeps the service, a later one deletes both.
     */
    public function testACustomerBroughtInFromANodeIsDeletedInTwoSteps(): void
    {
        $server = $this->wuiServer();
        $service = $this->withLink($server);
        $brought = self::panelCustomer(['updatedAt' => '2026-12-20T00:00:00Z', 'accounts' => [['id' => 11, 'interfaceId' => 2, 'deviceName' => 'device-1', 'nodeId' => 3, 'adopted' => 'alice@node', 'lastHandshake' => null]]]);
        $off = ['status' => 'disabled', 'updatedAt' => '2026-12-24T12:00:00Z'] + $brought;
        $this->panelHttp()->raw(self::page([$brought]), self::answer($off), self::answer($off), self::link());

        $failure = null;
        try {
            $this->service(ProvisioningService::class)->delete($service);
        } catch (ChangeUnsureException $failure) {
        }

        self::assertNotNull($failure, 'not deleted, and off');
        self::assertSame(['GET /k3x9/api/clients', 'PATCH /k3x9/api/clients/7', 'GET /k3x9/api/clients/7', 'GET /k3x9/api/clients/7/subscription'], $this->panelHttp()->calls());
        self::assertTrue(Subscription::query()->whereKey($service->id)->exists());
        self::assertNull($server->refresh()->last_error, 'nothing against the server');

        Carbon::setTestNow('2026-12-24 12:01:00');
        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::answer($off), self::answer([['id' => 3, 'enabled' => true, 'reachable' => true, 'lastSeenAt' => '2026-12-24T12:00:55Z']]), new Response(204));
        self::assertTrue($this->service(ProvisioningService::class)->delete($service->refresh()));

        self::assertSame(['GET /k3x9/api/clients/7', 'GET /k3x9/api/nodes', 'DELETE /k3x9/api/clients/7'], $this->panelHttp()->calls());
        self::assertSame(0, Subscription::query()->count());
    }

    // --- configs and the sync -------------------------------------------------------------------------------------

    /** A customer whose files are no links — OpenVPN's, say — has no configs, which is no fault of the server's. */
    public function testAServerDeliveringConfigsKeepsTheLinksOfItsCustomersFiles(): void
    {
        $server = $this->wuiServer(['meta' => ['delivery' => 'configs']]);
        $service = $this->withLink($server);
        $links = ['wireguard://cHJpdmF0ZQ%3D%3D@vpn.example:51820?publickey=cHVi&address=10.66.0.2%2F32#wg0', 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@vpn.example:443?security=reality#reality'];
        $this->panelHttp()->raw(self::page([self::onTwoTunnels()]), new Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], base64_encode(implode("\n", $links))));

        self::assertSame($links, $this->service(ServiceConfigs::class)->refresh($service));
        self::assertSame($links, $service->refresh()->configs);
        self::assertSame(['GET /k3x9/api/clients', 'GET /k3x9/api/clients/7/configs'], $this->panelHttp()->calls());

        $this->panelHttp()->raw(self::answer(self::panelCustomer()), self::refusal(404, 'Nothing on this subscription has a link a proxy app imports: amir_1', 'notFound'));
        $this->service(ServiceConfigs::class)->refresh($service);
        self::assertNull($server->refresh()->last_error);
    }

    public function testASyncReadsEveryPageWithOneReadOfTheLinksPrefixAndMarksOnlyTheMissingGone(): void
    {
        $server = $this->wuiServer();
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $last = $this->subscription($customer, $plan, $server, 'amir_1');
        $gone = $this->subscription($customer, $plan, $server, 'amir_2');
        $others = array_map(static fn(int $id): array => self::panelCustomer(['id' => $id, 'name' => "other_{$id}", 'subId' => "token-of-{$id}"]), range(101, 300));
        $this->panelHttp()->raw(self::page($others, 201), self::link('token-of-101'), self::page([self::panelCustomer(['quotaBytes' => 30 * self::GIB, 'usedBytes' => 7, 'expiresAt' => '2027-01-23T12:00:00Z'])], 201), self::page([]));

        $this->service(ProvisioningService::class)->syncServer($server);

        self::assertSame(['GET /k3x9/api/clients', 'GET /k3x9/api/clients/101/subscription', 'GET /k3x9/api/clients', 'GET /k3x9/api/clients'], $this->panelHttp()->calls());
        self::assertStringContainsString('page=2&perPage=200', $this->panelHttp()->request(2)->getUri()->getQuery());
        self::assertStringContainsString('search=amir_2', $this->panelHttp()->request(3)->getUri()->getQuery(), 'one not listed is asked for by its name before it is called gone');
        self::assertSame([7, self::LINKS . self::TOKEN], [$last->refresh()->usedBytes(), $last->subscription_url]);
        self::assertSame(SubscriptionStatus::Deleted, $gone->refresh()->status);
    }

    // --- helpers --------------------------------------------------------------------------------------------------

    /**
     * A W-UI server of the owner's token, its WireGuard tunnel synced.
     *
     * @param array<string, mixed> $overrides
     */
    private function wuiServer(array $overrides = []): Server
    {
        $server = $this->panelServer('WU', $overrides + ['driver' => 'w-ui', 'base_url' => self::ADDRESS, 'api_token' => self::OWNER, 'serves_subscriptions' => true]);
        $this->inbound($server, '1', ['tag' => 'wg0', 'remark' => 'wg0', 'protocol' => 'wireguard', 'port' => 51820]);

        return $server;
    }

    /** A running service of Amir's on `$server`, with the link its customer there has. */
    private function withLink(Server $server): Subscription
    {
        return $this->subscription($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server, 'amir_1', ['subscription_url' => self::LINKS . self::TOKEN]);
    }

    /**
     * A customer as W-UI answers one: active, endless, unlimited, with one WireGuard file.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function panelCustomer(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7,
            'name' => 'amir_1',
            'note' => '',
            'protocol' => 'wireguard',
            'telegramId' => 0,
            'quotaBytes' => 0,
            'usedBytes' => 0,
            'upBytes' => 0,
            'downBytes' => 0,
            'expiresAt' => null,
            'startOnFirstUse' => false,
            'durationDays' => 0,
            'durationHours' => 0,
            'activatedAt' => null,
            'deviceLimit' => 1,
            'onlineNow' => 0,
            'resetCycle' => 'none',
            'status' => 'active',
            'subId' => self::TOKEN,
            'accounts' => [['id' => 11, 'interfaceId' => 1, 'deviceName' => 'device-1', 'publicKey' => 'cHVibGljLWtleQ==', 'lastHandshake' => null]],
        ];
    }

    /**
     * The customer a sale of the month's plan makes: 30 GB, waiting thirty days for its first connection.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function waiting(array $overrides = []): array
    {
        return self::panelCustomer($overrides + ['quotaBytes' => 30 * self::GIB, 'startOnFirstUse' => true, 'durationDays' => 30]);
    }

    /**
     * The customer with a WireGuard file and an Xray one, of which the panel tells neither a key nor a username.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function onTwoTunnels(array $overrides = []): array
    {
        return self::panelCustomer($overrides + ['accounts' => [
            ['id' => 11, 'interfaceId' => 1, 'deviceName' => 'device-1', 'publicKey' => 'cHVibGljLWtleQ==', 'lastHandshake' => null],
            ['id' => 12, 'interfaceId' => 2, 'deviceName' => 'device-1', 'lastHandshake' => null],
        ]]);
    }

    /** @return list<array<string, mixed>> GET /api/interfaces: a WireGuard tunnel here and an Xray one on a node */
    private static function tunnels(): array
    {
        $tunnel = ['enabled' => true, 'mode' => 'standard', 'overCapacity' => false, 'expired' => false, 'clients' => 0, 'nodeUp' => true, 'running' => true];

        return [
            ['id' => 1, 'name' => 'wg0', 'protocol' => 'wireguard', 'listenPort' => 51820, 'nodeName' => 'local', 'nodeLocal' => true] + $tunnel,
            ['id' => 2, 'name' => 'reality', 'protocol' => 'xray-native', 'listenPort' => 443, 'nodeName' => 'frankfurt', 'nodeLocal' => false, 'xray' => ['variant' => 'vless', 'transport' => 'tcp', 'security' => 'reality']] + $tunnel,
        ];
    }

    /** @return array<string, mixed> */
    private static function overview(): array
    {
        return [
            'system' => ['cpu' => ['percent' => 12.5], 'memory' => ['used' => 2, 'total' => 8], 'disk' => ['used' => 30, 'total' => 100], 'host' => ['uptimeSec' => 3600], 'network' => ['tcpConns' => 41, 'udpConns' => 9]],
            'panel' => ['version' => 'v3.4.3', 'enforcementActive' => true],
            'clients' => [],
            'interfaces' => [],
        ];
    }

    /** @param list<array<string, mixed>> $customers */
    private static function page(array $customers, ?int $total = null): Response
    {
        return self::answer(['items' => $customers, 'total' => $total ?? count($customers), 'page' => 1, 'perPage' => 200]);
    }

    /** The subscription service's settings, the owner's to read. */
    private static function linkService(bool $on = true): Response
    {
        return self::answer(['enabled' => $on, 'path' => '/subscribe/']);
    }

    /** What the panel says of one customer's link: on plain http, as it writes its own address. */
    private static function link(string $token = self::TOKEN): Response
    {
        return self::answer(['link' => 'http://vpn.example:2053/subscribe/' . $token, 'token' => $token, 'enabled' => true]);
    }

    private static function rotated(): Response
    {
        return self::answer(['rotated' => 1, 'link' => 'http://vpn.example:2053/subscribe/' . self::NEW_TOKEN, 'token' => self::NEW_TOKEN]);
    }

    private static function refusal(int $status, string $error, string $code = ''): Response
    {
        return self::answer(['error' => $error] + ($code !== '' ? ['code' => $code] : []), $status);
    }

    /**
     * A W-UI server's form as the screen sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = []): array
    {
        return $overrides + ['driver' => 'w-ui', 'name' => 'WU', 'base_url' => self::ADDRESS, 'auth_mode' => 'token', 'api_token' => self::OWNER, 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }

    private static function answer(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], (string) json_encode($body));
    }
}

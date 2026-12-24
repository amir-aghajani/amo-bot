<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Support\Files;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Drivers\Zagros\ZagrosDriver;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Subscriptions\Exceptions\ChangeUnsureException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceClaims;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Users\Services\WalletService;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\PanelFailures;

/**
 * A Zagros panel through the generic code, against a fake of its HTTP API: added and checked on the servers screen with
 * an admin's username and password, sold through a plan entry on Xray's inbounds and on other cores', and synced —
 * nothing outside the connector knows which panel it is.
 */
final class ZagrosConnectorTest extends HttpTestCase
{
    private const MONTH = 30 * 86400;

    /** What the panel's grant picker lists: the built-in Xray's inbounds, sing-box's and WireGuard's. */
    private const CATALOG = ['groups' => [
        ['core_id' => 'xray', 'name' => 'Xray (built-in)', 'enabled' => true, 'inbounds' => [['tag' => 'VLESS TCP REALITY', 'protocol' => 'vless', 'security_class' => null], ['tag' => 'VMess WS', 'protocol' => 'vmess', 'security_class' => null]]],
        ['core_id' => 'sing-box', 'name' => 'sing-box', 'enabled' => true, 'inbounds' => [['tag' => 'hy2-main', 'protocol' => 'hysteria2', 'security_class' => 'tls']]],
        ['core_id' => 'wireguard', 'name' => 'WireGuard', 'enabled' => true, 'inbounds' => [['tag' => 'wireguard', 'protocol' => 'wireguard', 'security_class' => null]]],
    ], 'restricted' => false];

    /** The running Xray config's inbounds as GET /api/inbounds answers them, grouped by protocol. */
    private const RUNNING = [
        'vless' => [['tag' => 'VLESS TCP REALITY', 'protocol' => 'vless', 'network' => 'tcp', 'tls' => 'reality', 'port' => 443]],
        'vmess' => [['tag' => 'VMess WS', 'protocol' => 'vmess', 'network' => 'ws', 'tls' => 'none', 'port' => 8080]],
    ];

    private const SYSTEM = ['version' => '1.1.6', 'mem_total' => 4096, 'mem_used' => 1024, 'cpu_cores' => 2, 'cpu_usage' => 3.5];

    private const TOKEN = ['access_token' => 'jwt-1', 'token_type' => 'bearer'];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-05 12:00:00');
        $this->loginAsAdmin();
    }

    public function testAddingAServerSignsInChecksItAndStoresTheInboundsOfEveryCore(): void
    {
        $this->panelHttp()->raw(
            self::answer(self::TOKEN),
            self::answer(self::CATALOG), // the connection test: what only Zagros answers,
            self::answer(self::SYSTEM), // its version,
            self::answer(['username' => 'admin', 'is_sudo' => true, 'permissions' => null]), // and an admin that may change users
            self::answer(self::SYSTEM),
            self::answer(['version' => '25.10.31', 'started' => true, 'logs_websocket' => '/api/core/logs']),
            self::answer(self::CATALOG),
            self::answer(self::RUNNING),
        );

        $response = $this->postJson('/api/admin/servers', self::form(['base_url' => 'https://zg.example:8000/']));
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('Zagros', $data['server']['driver_label']);
        self::assertSame(
            ['auth_mode' => 'password', 'username' => 'admin', 'password' => true, 'limit_devices_by' => 'ip', 'verify_tls' => true, 'timeout' => 30, 'subscription_url' => '', 'proxy_enabled' => false, 'proxy_host' => '', 'proxy_port' => 1080, 'proxy_username' => '', 'proxy_password' => false, 'delivery' => 'subscription', 'link_configs' => true],
            array_map(static fn(mixed $value): mixed => is_array($value) ? $value['set'] : $value, array_diff_key($data['server']['form'], array_flip(['name', 'emoji_id', 'base_url', 'capacity', 'notes', 'is_active', 'button_style', 'button_row']))),
            'its connection as kept: the admin\'s password, never shown, and no token',
        );
        self::assertTrue($data['probe']['ok']);
        self::assertSame(['running', 'Xray', '25.10.31'], [$data['probe']['status']['core_state'], $data['probe']['status']['core_name'], $data['probe']['status']['core_version']]);
        self::assertTrue($data['server']['serves_subscriptions'], 'Zagros always serves its links');
        self::assertSame(['POST /api/admin/token', 'GET /api/zagros/access-catalog', 'GET /api/system', 'GET /api/admin', 'GET /api/system', 'GET /api/core', 'GET /api/zagros/access-catalog', 'GET /api/inbounds'], $this->panelHttp()->calls(), 'signed in once for the whole probe');
        self::assertSame(['grant_type' => 'password', 'username' => 'admin', 'password' => 'S3cret pass'], $this->panelHttp()->params(0));

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertNotSame('S3cret pass', $server->getRawOriginal('password'), 'stored encrypted');
        self::assertNull($server->api_token);
        $inbounds = $server->inbounds()->oldest('id')->get();
        self::assertSame(['xray:VLESS TCP REALITY', 'xray:VMess WS', 'sing-box:hy2-main', 'wireguard:wireguard'], $inbounds->pluck('remote_key')->all(), 'each keyed by its core');
        self::assertSame(['VLESS TCP REALITY', 'VMess WS', 'hy2-main (sing-box)', 'WireGuard'], $inbounds->pluck('remark')->all(), 'another core\'s named with it');
        self::assertSame(['vless', 'vmess', 'hysteria2', 'wireguard'], $inbounds->pluck('protocol')->all());
        self::assertSame([443, 8080, null, null], $inbounds->pluck('port')->all());
        self::assertSame(['reality', 'none', 'tls', null], $inbounds->pluck('security')->all());
    }

    public function testARefusedLoginIsExplainedInPersianWithThePanelsWords(): void
    {
        $this->panelHttp()->raw(new Response(401, ['Content-Type' => 'application/json', 'WWW-Authenticate' => 'Bearer'], '{"detail":"Incorrect username or password"}'));

        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

        self::assertFalse($probe['ok']);
        self::assertStringContainsString('نام کاربری یا رمز عبور', $probe['error']);
        self::assertSame('Incorrect username or password', $probe['error_detail']);
    }

    public function testAnApiTokenIsNoWayIn(): void
    {
        $response = $this->unchecked()->postJson('/api/admin/servers/test', ['driver' => 'zagros', 'name' => 'ZG', 'base_url' => 'https://zg.example:8000', 'auth_mode' => 'token', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true]);

        self::assertSame(422, $response->getStatusCode());
        self::assertArrayHasKey('auth_mode', $this->decode($response)['errors']);
        self::assertSame([], $this->panelHttp()->calls());
    }

    /** A Marzban panel signs the admin in and answers every route Zagros kept from it: the check asks for what it lacks. */
    public function testAMarzbanPanelAnOlderZagrosAndAReadOnlyAdminAreRefusedAtTheCheck(): void
    {
        $this->panelHttp()->raw(self::answer(self::TOKEN), self::answer(['detail' => 'Not Found'], 404));
        $marzban = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];
        self::assertFalse($marzban['ok']);
        self::assertStringContainsString('Marzban', $marzban['error'], 'what the address may be instead');
        self::assertSame(['POST /api/admin/token', 'GET /api/zagros/access-catalog'], $this->panelHttp()->calls());

        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::answer(self::TOKEN), self::answer(self::CATALOG), self::answer(['version' => '1.1.5'] + self::SYSTEM));
        $old = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];
        self::assertFalse($old['ok']);
        self::assertStringContainsString('1.1.5', $old['error']);
        self::assertStringContainsString('1.1.6', $old['error']);

        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::answer(self::TOKEN), self::answer(self::CATALOG), self::answer(self::SYSTEM), self::answer(['username' => 'reseller', 'is_sudo' => false, 'permissions' => ['v' => 1, 'sections' => ['users' => 'view'], 'inbounds' => null]]));
        $readOnly = $this->decode($this->postJson('/api/admin/servers/test', self::form(['username' => 'reseller'])))['probe'];
        self::assertFalse($readOnly['ok']);
        self::assertStringContainsString('users', $readOnly['error'], 'which permission to give it');
    }

    /**
     * Zagros gives a user on hold nothing to connect with, so a plan's term starts as its user is made: the service has
     * its deadline at once, as the panel has it, and a sync reads its usage.
     */
    public function testASaleMakesAnActiveUserItsTermStartedAndASyncReadsItsUsage(): void
    {
        $server = $this->zagrosServer('admin');
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720, 'ip_limit' => 2], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $ends = Carbon::now()->getTimestamp() + self::MONTH;
        $made = self::user(['status' => 'active', 'expire' => $ends, 'on_hold_expire_duration' => null]);
        $this->panelHttp()->raw(self::answer(self::TOKEN), self::answer(self::CATALOG), self::answer($made));

        $order = $this->buy($customer, $plan, $server);

        self::assertSame(['POST /api/admin/token', 'GET /api/zagros/access-catalog', 'POST /api/user'], $this->panelHttp()->calls());
        $sent = $this->panelHttp()->params(2);
        self::assertSame('amir_1', $sent['username']);
        self::assertSame(['vless' => []], $sent['proxies'], 'the panel mints the credentials');
        self::assertSame(['vless' => ['VLESS TCP REALITY']], $sent['inbounds']);
        self::assertSame([], $sent['core_access'], 'no other core: said, so the panel adds none of its own default');
        self::assertStringContainsString('"core_access":{}', (string) $this->panelHttp()->request(2)->getBody());
        self::assertSame(['active', $ends], [$sent['status'], $sent['expire']], 'a month from the sale: no term waits for a first connection on Zagros');
        self::assertArrayNotHasKey('on_hold_expire_duration', $sent);
        self::assertSame(30 * 1024 ** 3, $sent['data_limit']);
        self::assertSame([2, 0], [$sent['ip_limit'], $sent['device_limit']], 'the plan\'s devices, by the IP limit unless the server says otherwise');
        self::assertSame('4242 | amir', $sent['note']);
        self::assertSame(-1, $sent['auto_delete_in_days'], 'never removed by the panel\'s own clean-up: the shop removes an ended service itself');
        self::assertSame('Bearer jwt-1', $this->panelHttp()->request(2)->getHeaderLine('Authorization'));

        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertSame('amir_1', $subscription->remote_name);
        self::assertSame('https://zg.example:8000/sub/YW1pcl8xLDE3NjAyNjI0MDA4f3Kq1ZbXy', $subscription->subscription_url);
        self::assertSame('2026-11-04 12:00:00', $subscription->expires_at?->format('Y-m-d H:i:s'), 'thirty days from the sale');
        self::assertSame('2026-10-05 12:00:00', $subscription->starts_at?->format('Y-m-d H:i:s'));
        self::assertSame(30 * 24, $subscription->duration_hours);
        self::assertSame(2, (int) $subscription->ip_limit);

        // The customer connected: the panel counted some traffic.
        $this->panelHttp()->raw(
            self::answer(['username' => 'admin', 'is_sudo' => true, 'permissions' => null]),
            self::answer(['users' => [['used_traffic' => 1024 ** 3] + $made], 'total' => 1]),
        );
        $this->panelHttp()->reset();
        $this->service(ProvisioningService::class)->syncServer($server->refresh());

        self::assertSame(['GET /api/admin', 'GET /api/users'], $this->panelHttp()->calls(), 'a sudo admin\'s panel is listed at once; the token the sale signed in for serves the sync: the panel is not signed in to again');

        // Another request builds a client of its own: the token is kept across requests, encrypted, in the shop's storage.
        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::answer($made));
        $this->service(ZagrosDriver::class)->connect($server, $this->service(PanelHttp::class))->findClient('amir_1');
        self::assertSame(['GET /api/user/amir_1'], $this->panelHttp()->calls());
        self::assertSame('Bearer jwt-1', $this->panelHttp()->request(0)->getHeaderLine('Authorization'));
        $kept = Files::in($this->app()->container()->get('panel.tokens'));
        self::assertCount(1, $kept);
        self::assertStringNotContainsString('jwt-1', (string) file_get_contents($kept[0]));

        $subscription->refresh();
        self::assertSame('2026-11-04 12:00:00', $subscription->expires_at?->format('Y-m-d H:i:s'), 'the deadline stays where the sale put it');
        self::assertSame(1024 ** 3, $subscription->usedBytes());
    }

    /**
     * A server whose owner chose the device limit (HWID): the plan's devices go there and no IP limit is set. A service
     * sold before, under the IP limit, keeps its device count through a sync: it is read from the limit it has.
     */
    public function testASaleOnAServerSetToTheDeviceLimitIsHeldByItAndEveryServiceKeepsItsDevices(): void
    {
        $server = $this->zagrosServer('admin', ['limit_devices_by' => 'hwid']);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720, 'ip_limit' => 2], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $made = self::user(['status' => 'active', 'expire' => Carbon::now()->getTimestamp() + self::MONTH, 'ip_limit' => null, 'device_limit' => 2]);
        $this->panelHttp()->raw(self::answer(self::TOKEN), self::answer(self::CATALOG), self::answer($made));

        $order = $this->buy($customer, $plan, $server);

        $sent = $this->panelHttp()->params(2);
        self::assertSame([0, 2], [$sent['ip_limit'], $sent['device_limit']]);
        $sold = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertSame(2, (int) $sold->ip_limit);

        $before = $this->subscription($customer, $plan, $server, 'amir_before');
        $before->forceFill(['ip_limit' => 3])->save();
        $this->panelHttp()->raw(
            self::answer(['username' => 'admin', 'is_sudo' => true, 'permissions' => null]),
            self::answer(['users' => [['used_traffic' => 1024 ** 3] + $made, self::user(['username' => 'amir_before', 'status' => 'active', 'expire' => $made['expire'], 'used_traffic' => 1024 ** 3, 'ip_limit' => 3])], 'total' => 2]),
        );
        $this->service(ProvisioningService::class)->syncServer($server->refresh());

        self::assertSame([1024 ** 3, 1024 ** 3], [$sold->refresh()->usedBytes(), $before->refresh()->usedBytes()], 'both were read');
        self::assertSame([2, 3], [(int) $sold->ip_limit, (int) $before->ip_limit]);
    }

    /**
     * A user made on the panel by hand under its device limit, on a server of the IP limit: claimed by one of its configs
     * it keeps its devices — on the service, and on the panel, where the claim's own update writes them as the server's
     * choice holds them.
     */
    public function testAClaimedServiceKeepsTheDevicesItsOtherLimitSets(): void
    {
        $this->claimsOn();
        $this->zagrosServer('admin');
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $user = self::user(['username' => 'manual_7', 'status' => 'active', 'expire' => Carbon::now()->getTimestamp() + self::MONTH, 'ip_limit' => null, 'device_limit' => 2]);
        $this->panelHttp()->raw(
            self::answer(self::TOKEN),
            self::answer(['users' => [$user], 'total' => 1]),
            self::answer($user), // the client found,
            self::answer($user), // read again to name its new owner on it,
            self::answer($user), // and by the connector before the update
            self::answer(['ip_limit' => 2, 'device_limit' => null] + $user),
        );

        $service = $this->service(ServiceClaims::class)->claim($customer, 'vless://b1c0e3f4-0000-4000-8000-000000000000@zg.example:443?security=reality&type=tcp#manual');

        self::assertSame('PUT /api/user/manual_7', $this->panelHttp()->calls()[5] ?? null);
        self::assertSame([2, 0], [$this->panelHttp()->params(5)['ip_limit'], $this->panelHttp()->params(5)['device_limit']], 'held by the server\'s choice from here on, as many as before');
        self::assertSame(2, (int) $service->refresh()->ip_limit);
    }

    /**
     * A service switched back on while a core it has an account on is off: the panel refuses its grants there once the
     * user's row is written, so the change goes once more without them, which brings the user back on Xray.
     */
    public function testAServiceSwitchedOnWhileACoreOfItIsOffComesBackOnXray(): void
    {
        $server = $this->zagrosServer('admin');
        $service = $this->subscription($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server, 'amir_1');
        $service->forceFill(['status' => 'disabled', 'disabled_at' => Carbon::now()])->save();
        $user = self::user(['status' => 'disabled', 'expire' => Carbon::now()->getTimestamp() + self::MONTH, 'core_access' => ['wireguard' => ['wireguard']]]);
        $this->panelHttp()->raw(
            self::answer(self::TOKEN),
            self::answer($user),
            self::answer(['groups' => array_slice(self::CATALOG['groups'], 0, 2), 'restricted' => false]),
            self::answer(['detail' => "core 'wireguard' is not available (not installed/enabled)"], 502),
            self::answer(['status' => 'active'] + $user),
            self::answer(['status' => 'active'] + $user),
        );

        $this->service(ProvisioningService::class)->setEnabled($service, true);

        self::assertSame(['POST /api/admin/token', 'GET /api/user/amir_1', 'GET /api/zagros/access-catalog', 'PUT /api/user/amir_1', 'PUT /api/user/amir_1'], array_slice($this->panelHttp()->calls(), 0, 5));
        self::assertSame(['status' => 'active'], $this->panelHttp()->params(4), 'without its grants, nor its end or quota, which the panel would hold to the admin\'s own');
        self::assertSame('active', $service->refresh()->status->value);
    }

    /** A plan that gives inbounds of other cores: its user is granted them, core by core, beside its Xray inbound. */
    public function testASaleWithAnotherCoresInboundGrantsIt(): void
    {
        $server = $this->zagrosServer('admin');
        $this->inbound($server, 'wireguard:wireguard', ['tag' => 'wireguard', 'remark' => 'WireGuard', 'protocol' => 'wireguard', 'port' => null]);
        $this->inbound($server, 'sing-box:hy2-main', ['tag' => 'hy2-main', 'remark' => 'hy2-main (sing-box)', 'protocol' => 'hysteria2', 'port' => null]);
        $ends = Carbon::now()->getTimestamp() + self::MONTH;
        $this->panelHttp()->raw(
            self::answer(self::TOKEN),
            self::answer(self::CATALOG),
            self::answer(self::user(['status' => 'active', 'expire' => $ends, 'on_hold_expire_duration' => null, 'core_access' => ['wireguard' => ['wireguard'], 'sing-box' => ['hy2-main']]])),
        );

        $order = $this->buy($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server);

        $sent = $this->panelHttp()->params(2);
        self::assertSame(['vless' => ['VLESS TCP REALITY']], $sent['inbounds']);
        self::assertSame(['wireguard' => ['wireguard'], 'sing-box' => ['hy2-main']], $sent['core_access']);
        self::assertSame(['active', $ends], [$sent['status'], $sent['expire']]);
        self::assertArrayNotHasKey('on_hold_expire_duration', $sent);

        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertSame('2026-11-04 12:00:00', $subscription->expires_at?->format('Y-m-d H:i:s'), 'thirty days from the sale');
        self::assertSame('2026-10-05 12:00:00', $subscription->starts_at?->format('Y-m-d H:i:s'));
    }

    /**
     * An admin whose own account ends may have its users' ends cut to that day, without a word: a sale the panel made
     * shorter than its plan is taken back and fails, with what to change on the panel — its customer is not given less
     * than was paid for.
     */
    public function testASaleThePanelCutShortIsTakenBackAndFails(): void
    {
        $server = $this->zagrosServer('reseller');
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $this->service(WalletService::class)->credit($customer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($customer, $plan, $server);
        $this->panelHttp()->raw(
            self::answer(self::TOKEN),
            self::answer(self::CATALOG),
            self::answer(self::user(['status' => 'active', 'expire' => Carbon::now()->getTimestamp() + 10 * 86400, 'on_hold_expire_duration' => null])),
            self::answer(['detail' => 'User successfully deleted']),
            self::answer(['detail' => 'User not found'], 404),
        );

        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        self::assertSame(
            ['POST /api/admin/token', 'GET /api/zagros/access-catalog', 'POST /api/user', 'DELETE /api/user/amir_1', 'GET /api/user/amir_1'],
            $this->panelHttp()->calls(),
            'made, found to end ten days on where thirty were sold, and taken back; the name was not the trouble, so no other is tried',
        );
        self::assertSame(0, Subscription::query()->count());
    }

    public function testANonSudoAdminsServerIsSyncedServiceByService(): void
    {
        $server = $this->zagrosServer('reseller');
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $made = self::user(['status' => 'active', 'expire' => Carbon::now()->getTimestamp() + self::MONTH, 'on_hold_expire_duration' => null]);
        $this->panelHttp()->raw(self::answer(self::TOKEN), self::answer(self::CATALOG), self::answer($made));
        $order = $this->buy($customer, $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server);

        // A non-sudo admin lists only the users it made: the panel is not listed at once, its services are read one by one.
        $this->panelHttp()->raw(
            self::answer(['username' => 'reseller', 'is_sudo' => false, 'permissions' => null]),
            self::answer(['used_traffic' => 1024 ** 3] + $made),
        );
        $this->panelHttp()->reset();
        $this->service(ProvisioningService::class)->syncServer($server->refresh());

        self::assertSame(['GET /api/admin', 'GET /api/user/amir_1'], $this->panelHttp()->calls());
        self::assertSame(1024 ** 3, Subscription::query()->findOrFail($order->refresh()->subscription_id)->usedBytes());
    }

    /** A name another user has is a 409, whoever made that user: the sale goes on under the customer's next. */
    public function testANameTakenGivesWayToTheNext(): void
    {
        $server = $this->zagrosServer('reseller');
        $this->panelHttp()->raw(
            self::answer(self::TOKEN),
            self::answer(self::CATALOG),
            self::answer(['detail' => 'User already exists'], 409),
            self::answer(self::CATALOG),
            self::answer(self::user(['username' => 'amir_2', 'status' => 'active', 'expire' => Carbon::now()->getTimestamp() + self::MONTH, 'on_hold_expire_duration' => null])),
        );

        $order = $this->buy($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server);

        self::assertSame(['POST /api/admin/token', 'GET /api/zagros/access-catalog', 'POST /api/user', 'GET /api/zagros/access-catalog', 'POST /api/user'], $this->panelHttp()->calls());
        self::assertSame(['amir_1', 'amir_2'], [$this->panelHttp()->params(2)['username'], $this->panelHttp()->params(4)['username']]);
        self::assertSame('amir_2', Subscription::query()->findOrFail($order->refresh()->subscription_id)->remote_name);
    }

    /**
     * A limit the panel set on the shop's admin refuses a new user with a 403: no name taken — the next name would meet
     * the same limit. The shop looks once whether the panel has a client by that name, finds none, and the sale fails
     * there, for support to deliver or give back.
     */
    public function testALimitSetOnTheAdminFailsTheSaleOnceAndTriesNoOtherName(): void
    {
        $server = $this->zagrosServer('reseller');
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $this->service(WalletService::class)->credit($customer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($customer, $plan, $server);
        $this->panelHttp()->raw(
            self::answer(self::TOKEN),
            self::answer(self::CATALOG),
            self::answer(['detail' => "admin 'reseller' reached the user cap (50); delete a user or raise the cap first."], 403),
            self::answer(['detail' => 'User not found'], 404),
        );

        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        self::assertSame(['POST /api/admin/token', 'GET /api/zagros/access-catalog', 'POST /api/user', 'GET /api/user/amir_1'], $this->panelHttp()->calls(), 'one name, one try');
        self::assertSame(0, Subscription::query()->count());
    }

    public function testASaleWhoseCreateGotNoAnswerKeepsTheUserZagrosMade(): void
    {
        $server = $this->zagrosServer('admin');
        $this->panelHttp()->raw(self::answer(self::TOKEN), self::answer(self::CATALOG));
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(self::answer(self::user(['status' => 'active', 'expire' => Carbon::now()->getTimestamp() + self::MONTH, 'on_hold_expire_duration' => null])));

        $order = $this->buy($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server);

        self::assertSame(['POST /api/admin/token', 'GET /api/zagros/access-catalog', 'POST /api/user', 'GET /api/user/amir_1'], $this->panelHttp()->calls(), 'looked for, never made again');
        $service = $order->refresh()->subscription()->sole();
        self::assertSame(['amir_1', 'https://zg.example:8000/sub/YW1pcl8xLDE3NjAyNjI0MDA4f3Kq1ZbXy'], [$service->remote_name, $service->subscription_url]);
        self::assertSame('2026-11-04 12:00:00', $service->expires_at?->format('Y-m-d H:i:s'), 'the month the lost create started');
    }

    public function testAServiceIsDeletedWithOneCallAndOneGoneAlreadyIsDeletedAllTheSame(): void
    {
        $server = $this->zagrosServer('admin');
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $first = $this->subscription($customer, $plan, $server, 'amir_1');
        $second = $this->subscription($customer, $plan, $server, 'amir_2');
        $this->panelHttp()->raw(self::answer(self::TOKEN), self::answer(['detail' => 'User successfully deleted']), self::answer(['detail' => 'User not found'], 404));

        self::assertTrue($this->service(ProvisioningService::class)->delete($first));
        self::assertTrue($this->service(ProvisioningService::class)->delete($second));

        self::assertSame(['POST /api/admin/token', 'DELETE /api/user/amir_1', 'DELETE /api/user/amir_2'], $this->panelHttp()->calls());
        self::assertSame(0, Subscription::query()->count());
    }

    /**
     * A new link whose answer was lost. Zagros signs another link into every answer, so another one tells nothing, and it
     * has no route that says whose a link is: nobody can say whether the old one still opens — the change is unsure, and
     * the link the panel has now is kept.
     */
    public function testALostNewLinkIsUnsureSinceThePanelCannotBeAskedWhoseALinkIs(): void
    {
        $server = $this->zagrosServer('admin');
        $service = $this->subscription($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server, 'amir_1', ['subscription_url' => 'https://zg.example:8000/sub/T2xkLXRva2VuLXNpZ25lZC0x']);
        $this->panelHttp()->raw(
            self::answer(self::TOKEN),
            new Response(504, ['Content-Type' => 'text/html'], '<html><body><h1>504 Gateway Time-out</h1></body></html>'),
            self::answer(self::user(['status' => 'active', 'subscription_url' => '/sub/TmV3LXRva2VuLXNpZ25lZC0y'])),
        );

        $failure = null;
        try {
            $this->service(ProvisioningService::class)->rotateLink($service);
        } catch (ChangeUnsureException $failure) {
        }

        self::assertNotNull($failure, 'neither done nor not done');
        self::assertSame(['POST /api/admin/token', 'POST /api/user/amir_1/revoke_sub', 'GET /api/user/amir_1'], $this->panelHttp()->calls(), 'asked for once, and no subscription read as the customer\'s app');
        self::assertSame('https://zg.example:8000/sub/TmV3LXRva2VuLXNpZ25lZC0y', $service->refresh()->subscription_url, 'a link the panel signed now opens either way');
    }

    /**
     * A server delivering configs: the service's are its user's links — its Xray configs —, read with the token the shop
     * signed in for and kept on the service, what only carries a remark left out.
     */
    public function testAServiceOnAServerDeliveringConfigsKeepsItsUsersXrayLinks(): void
    {
        $server = $this->zagrosServer('admin', ['delivery' => 'configs']);
        $service = $this->subscription($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server, 'amir_1');
        $config = 'vless://b1c0e3f4-0000-4000-8000-000000000000@zg.example:443?security=reality&type=tcp&sni=www.speedtest.net&pbk=pKey&sid=6ba85179#%F0%9F%9A%80%20Zagros%20%28amir_1%29%20%5BVLESS%20-%20tcp%5D';
        $this->panelHttp()->raw(
            self::answer(self::TOKEN),
            self::answer(self::user(['status' => 'active', 'links' => [$config, 'vless://b1c0e3f4-0000-4000-8000-000000000000@127.0.0.1:1#Note']])),
        );

        self::assertSame([$config], $this->service(ServiceConfigs::class)->refresh($service));

        self::assertSame(['POST /api/admin/token', 'GET /api/user/amir_1'], $this->panelHttp()->calls());
        self::assertSame([$config], $service->refresh()->configs);
    }

    /**
     * A Zagros server signed in to as `$admin`, its one Xray inbound synced.
     *
     * @param array<string, mixed> $meta
     */
    private function zagrosServer(string $admin, array $meta = []): Server
    {
        $server = $this->panelServer('ZG', ['driver' => 'zagros', 'base_url' => 'https://zg.example:8000', 'api_token' => null, 'username' => $admin, 'password' => 'S3cret pass', 'serves_subscriptions' => true] + ($meta !== [] ? ['meta' => $meta] : []));
        $this->inbound($server, 'xray:VLESS TCP REALITY', ['tag' => 'VLESS TCP REALITY', 'remark' => 'VLESS TCP REALITY', 'protocol' => 'vless', 'port' => 443]);

        return $server;
    }

    /**
     * A user as Zagros answers one, its link a path on the panel.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function user(array $overrides): array
    {
        return $overrides + [
            'username' => 'amir_1',
            'proxies' => ['vless' => ['id' => 'b1c0e3f4-0000-4000-8000-000000000000', 'flow' => '']],
            'inbounds' => ['vless' => ['VLESS TCP REALITY']],
            'core_access' => null,
            'core_access_error' => false,
            'used_traffic' => 0,
            'lifetime_used_traffic' => 0,
            'data_limit' => 30 * 1024 ** 3,
            'ip_limit' => 2,
            'device_limit' => null,
            'online_at' => null,
            'note' => '4242 | amir',
            'created_at' => '2026-10-05T10:00:00',
            'links' => [],
            'subscription_url' => '/sub/YW1pcl8xLDE3NjAyNjI0MDA4f3Kq1ZbXy',
        ];
    }

    /**
     * A Zagros server's form, with an admin's username and password, as the screen sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = []): array
    {
        return $overrides + ['driver' => 'zagros', 'name' => 'ZG', 'base_url' => 'https://zg.example:8000', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'S3cret pass', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }

    /** What the fake panel answers: JSON, as every Zagros API answer is. */
    private static function answer(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

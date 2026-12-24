<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Users\Services\WalletService;
use GuzzleHttp\HandlerStack;
use Tests\HttpTestCase;
use Tests\Unit\Providers\Sui\KeepingPanel;

/**
 * An F-UI panel through the generic code, against a fake of its API: added and checked on the servers screen, told there
 * from the S-UI it is built on, sold on the protocols it adds, its configs read — a Telegram proxy's among them —,
 * renewed and given a new link. What F-UI does as S-UI does is SuiConnectorTest's.
 */
final class FuiConnectorTest extends HttpTestCase
{
    private const TOKEN = 'Xk3pQ9vLm2Rt7Wz5Ab8Cd1Ef4Gh6Jk0N';
    private const GIB = 1024 ** 3;

    /** F-UI's settings: S-UI's, with its own two. */
    private const SETTINGS = ['subPort' => '2096', 'subPath' => '/sub/', 'subDomain' => 'sub.example.com', 'subCertFile' => '/c.pem', 'subKeyFile' => '/k.pem', 'subURI' => '', 'fuiIranDomains' => 'none', 'fuiIranIps' => 'none'];

    /** What its `inbounds` answers: users listed on every one but the tun, those with one key for everyone too. */
    private const INBOUNDS = [
        ['id' => 1, 'type' => 'vless', 'tag' => 'vless-443', 'enable' => true, 'tls_id' => 1, 'listen_port' => 443, 'users' => []],
        ['id' => 2, 'type' => 'tun', 'tag' => 'tun-in', 'enable' => true, 'tls_id' => 0],
        ['id' => 3, 'type' => 'mieru', 'tag' => 'mieru-27459', 'enable' => true, 'tls_id' => 0, 'listen_port' => 27459, 'users' => ['old_1']],
        ['id' => 4, 'type' => 'sudoku', 'tag' => 'sudoku-8080', 'enable' => true, 'tls_id' => 0, 'listen_port' => 8080, 'users' => ['old_1']],
        ['id' => 5, 'type' => 'trusttunnel', 'tag' => 'tt-8443', 'enable' => true, 'tls_id' => 2, 'listen_port' => 8443, 'users' => []],
        ['id' => 6, 'type' => 'cottendns', 'tag' => 'cottendns-53', 'enable' => true, 'tls_id' => 0, 'listen_port' => 53, 'users' => []],
        ['id' => 7, 'type' => 'soar', 'tag' => 'soar-53', 'enable' => true, 'tls_id' => 0, 'listen_port' => 53, 'users' => []],
        ['id' => 8, 'type' => 'mtproto', 'tag' => 'mtproto-2053', 'enable' => true, 'tls_id' => 0, 'listen_port' => 2053, 'users' => []],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    public function testAddingAServerStoresTheInboundsWithALoginOfEachClientsOwn(): void
    {
        $this->panelHttp()->ok(
            self::SETTINGS, // the connection test: what only F-UI has,
            ['sys' => ['appVersion' => '1.6.10.5', 'coreVersion' => '1.13.4']], // and its version
            ['cpu' => 4.5, 'mem' => ['current' => 1, 'total' => 4], 'dsk' => ['current' => 1, 'total' => 8], 'sys' => ['coreVersion' => '1.13.4', 'bootTime' => time() - 60], 'sbd' => ['running' => true]],
            ['inbounds' => self::INBOUNDS],
        );

        $response = $this->postJson('/api/admin/servers', self::form());
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('F-UI', $data['server']['driver_label']);
        self::assertTrue($data['probe']['ok']);
        self::assertTrue($data['server']['serves_subscriptions']);
        self::assertSame(['GET /app/apiv2/settings', 'GET /app/apiv2/status', 'GET /app/apiv2/status', 'GET /app/apiv2/inbounds'], $this->panelHttp()->calls());

        $inbounds = Server::query()->findOrFail($data['server']['id'])->inbounds()->oldest('id')->get();
        self::assertSame(['1', '3', '5', '8'], $inbounds->pluck('remote_key')->all(), 'no Sudoku, CottenDNS or Soar: one key for everyone');
        self::assertSame(['vless', 'mieru', 'trusttunnel', 'mtproto'], $inbounds->pluck('protocol')->all());
        self::assertSame(['vless-443', 'mieru-27459', 'tt-8443', 'mtproto-2053'], $inbounds->pluck('remark')->all());
        self::assertSame([443, 27459, 8443, 2053], $inbounds->pluck('port')->all());
    }

    public function testAPlainSuiAndAnOlderFuiAreRefusedAtTheCheck(): void
    {
        $this->panelHttp()->ok(array_diff_key(self::SETTINGS, ['fuiIranDomains' => 0, 'fuiIranIps' => 0]));
        $sui = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];
        self::assertFalse($sui['ok']);
        self::assertStringContainsString("«\u{2068}S-UI\u{2069}»", $sui['error'], 'which connector to add it with');
        self::assertSame(['GET /app/apiv2/settings'], $this->panelHttp()->calls());

        $this->panelHttp()->reset();
        $this->panelHttp()->ok(self::SETTINGS, ['sys' => ['appVersion' => '1.6.10.4']]);
        $old = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];
        self::assertFalse($old['ok']);
        self::assertStringContainsString('آخرین نسخه را نصب کنید', $old['error']);
        self::assertSame('F-UI 1.6.10.4 is older than 1.6.10.5', $old['error_detail']);
    }

    /**
     * A sale on the protocols F-UI adds, then what the shop changes later: the client's own Iran routing, which an admin
     * set on the panel meanwhile, stays through a renewal and a new link, and the new link renews every login.
     */
    public function testASaleGivesALoginForEveryProtocolARenewalKeepsThemAndANewLinkRenewsThem(): void
    {
        $server = $this->fuiServer();
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $panel = $this->keepingPanel();

        $order = $this->buy($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $plan, $server);

        self::assertSame(['GET /app/apiv2/inbounds', 'POST /app/apiv2/save', 'GET /app/apiv2/clients', 'GET /app/apiv2/settings'], $panel->calls);
        self::assertSame(['new'], array_column($panel->saves, 'action'));
        $made = (array) $panel->saves[0]['data'];
        self::assertMatchesRegularExpression('/^amir_1~[a-z0-9]{12}\z/', $made['name']);
        self::assertEqualsCanonicalizing([3, 5, 8], $made['inbounds']);
        self::assertSame([30 * self::GIB, 0, true, 30, '4242 | amir'], [$made['volume'], $made['expiry'], $made['delayStart'], $made['resetDays'], $made['desc']]);
        self::assertArrayNotHasKey('iranRule', $made, 'the server\'s routing holds, as for a client made on the panel');
        self::assertCount(18, $made['config']);
        self::assertSame([$made['name'], $made['name'], $made['name']], [$made['config']['mieru']['username'], $made['config']['trusttunnel']['username'], $made['config']['mtproto']['name']]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\z/', $made['config']['mtproto']['secret']);

        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertSame(['amir_1', "https://sub.example.com:2096/sub/{$made['name']}"], [$subscription->remote_name, $subscription->subscription_url]);
        self::assertSame([null, 30 * 24, 30 * self::GIB], [$subscription->expires_at, $subscription->duration_hours, $subscription->traffic_limit_bytes], 'the clock waits for the first connection');

        // The customer connected, used some traffic and came to the term's end, and an admin gave the client a routing of its own.
        $deadline = time() - 86400;
        $panel->row = ['iranRule' => 'direct', 'up' => 1024, 'down' => self::GIB, 'expiry' => $deadline, 'delayStart' => false] + (array) $panel->row;
        $this->service(ProvisioningService::class)->syncServer($server);
        self::assertSame([$deadline, self::GIB + 1024], [$subscription->refresh()->expires_at?->getTimestamp(), $subscription->usedBytes()]);
        $panel->forget();
        $this->renew($subscription);

        self::assertNotSame([], $panel->saves);
        foreach ($panel->saves as $save) {
            $data = (array) $save['data'];
            self::assertSame(['edit', 'direct', $made['name'], $made['config']], [$save['action'], $data['iranRule'] ?? null, $data['name'], $data['config']], 'the routing and the logins stay');
        }
        self::assertSame([0, 0], [$panel->row['up'], $panel->row['down']]);

        $panel->forget();
        $this->service(ProvisioningService::class)->rotateLink($subscription->refresh());

        self::assertCount(1, $panel->saves);
        $rotated = (array) $panel->saves[0]['data'];
        self::assertNotSame($made['name'], $rotated['name']);
        self::assertSame('direct', $rotated['iranRule']);
        self::assertEqualsCanonicalizing(array_keys($made['config']), array_keys($rotated['config']));
        foreach ($made['config'] as $protocol => $set) {
            foreach (array_intersect_key($set, array_flip(['uuid', 'password', 'auth_str', 'userkey', 'secret'])) as $key => $secret) {
                self::assertNotSame($secret, $rotated['config'][$protocol][$key], "{$protocol}: its old config would still connect");
            }
            self::assertSame($rotated['name'], $rotated['config'][$protocol]['name'] ?? $rotated['config'][$protocol]['username'], $protocol);
        }
        self::assertSame([['u' => $made['name']]], $panel->closed);
        self::assertSame("https://sub.example.com:2096/sub/{$rotated['name']}", $subscription->refresh()->subscription_url);
    }

    public function testAServerDeliveringConfigsKeepsTheClientsLinksTheTelegramProxyOpeningInTelegram(): void
    {
        $server = $this->fuiServer(['delivery' => 'configs']);
        $subscription = $this->subscription($this->customer(), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server, 'amir_1');
        $panel = $this->keepingPanel();
        $mieru = 'mierus://amir_1~k3x9p2m7q8wz:Mi3ruPass16chars@s.example?port=27459&profile=mieru-27459&protocol=TCP#mieru-27459';
        $trust = 'tt://?AAEBAQlzLmV4YW1wbGUCDnMuZXhhbXBsZTo4NDQz';
        $telegram = 'server=s.example&port=2053&secret=ee0123456789abcdef0123456789abcdef7777772e6578616d706c652e636f6d';
        $panel->row = [
            'id' => 7, 'enable' => true, 'name' => 'amir_1~k3x9p2m7q8wz', 'inbounds' => [3, 5, 8], 'volume' => 30 * self::GIB, 'expiry' => 0, 'up' => 0, 'down' => 0, 'iranRule' => '',
            'links' => [
                ['remark' => 'mieru-27459', 'type' => 'local', 'uri' => $mieru],
                ['remark' => 'tt-8443', 'type' => 'local', 'uri' => $trust],
                ['remark' => 'mtproto-2053', 'type' => 'local', 'uri' => "https://t.me/proxy?{$telegram}"],
            ],
        ];

        $configs = $this->service(ServiceConfigs::class)->refresh($subscription);

        self::assertSame([$mieru, $trust, "tg://proxy?{$telegram}"], $configs);
        self::assertSame($configs, $subscription->refresh()->configs, 'kept on the service');
        self::assertSame([], $panel->saves, 'reads alone');
    }

    /**
     * An inbound the shop sells made a Sudoku one on the panel since: S-UI's rule, users listed, would take the sale and
     * give a key no one can take back. It fails with nothing sent, and no other name is tried.
     */
    public function testASaleOnAnInboundThatCameToHaveOneKeyForEveryoneFailsWithNothingSent(): void
    {
        $server = $this->fuiServer();
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $this->service(WalletService::class)->credit($customer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($customer, $plan, $server);
        $panel = $this->keepingPanel(array_map(static fn(array $inbound): array => $inbound['id'] === 3 ? ['type' => 'sudoku'] + $inbound : $inbound, self::INBOUNDS));

        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        self::assertSame([], $panel->saves);
        self::assertSame(['GET /app/apiv2/inbounds', 'GET /app/apiv2/clients'], $panel->calls, 'refused before the save; the name looked for once');
        self::assertSame(0, Subscription::query()->count());
    }

    /**
     * An F-UI server the shop sells mieru, TrustTunnel and the Telegram proxy on.
     *
     * @param array<string, mixed>|null $meta
     */
    private function fuiServer(?array $meta = null): Server
    {
        $server = $this->panelServer('FU', ['driver' => 'f-ui', 'base_url' => 'https://s.example:2095/app', 'api_token' => self::TOKEN, 'serves_subscriptions' => true, 'meta' => $meta]);
        $server->inbounds()->delete();
        foreach ([['3', 'mieru-27459', 'mieru', 27459], ['5', 'tt-8443', 'trusttunnel', 8443], ['8', 'mtproto-2053', 'mtproto', 2053]] as [$key, $tag, $protocol, $port]) {
            $this->inbound($server, $key, ['tag' => $tag, 'remark' => $tag, 'protocol' => $protocol, 'port' => $port]);
        }

        return $server;
    }

    /**
     * The transport for the rest of the test: an F-UI that keeps what it is sent, as S-UI does (KeepingPanel).
     *
     * @param list<array<string, mixed>> $inbounds What its `inbounds` answers
     */
    private function keepingPanel(array $inbounds = self::INBOUNDS): KeepingPanel
    {
        $panel = new KeepingPanel(self::SETTINGS, $inbounds);
        $this->panelHttp();
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        $transport->setHandler($panel);

        return $panel;
    }

    /** @return array<string, mixed> An F-UI server's form as the screen sends it, with its API token */
    private static function form(): array
    {
        return ['driver' => 'f-ui', 'name' => 'FU', 'base_url' => 'https://s.example:2095/app', 'auth_mode' => 'token', 'api_token' => self::TOKEN, 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }
}

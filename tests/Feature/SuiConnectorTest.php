<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ServiceNotReadException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Subscriptions\Tasks\CleanupServicesTask;
use App\Modules\Subscriptions\Tasks\SyncSubscriptionsTask;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\HttpTestCase;
use Tests\Support\FakePanel;
use Tests\Unit\Providers\Sui\KeepingPanel;

/**
 * An S-UI panel through the generic code, against a fake of its API: added and checked on the servers screen (its token,
 * its version, or an admin's sign-in), sold through a plan entry, synced, renewed, given a new link and deleted, its
 * configs read for a server delivering them — nothing outside the connector knows which panel it is.
 */
final class SuiConnectorTest extends HttpTestCase
{
    private const TOKEN = 'Xk3pQ9vLm2Rt7Wz5Ab8Cd1Ef4Gh6Jk0N';
    private const GIB = 1024 ** 3;

    /** S-UI's settings: its subscription server on its own domain, with a certificate. */
    private const SETTINGS = ['subPort' => '2096', 'subPath' => '/sub/', 'subDomain' => 'sub.example.com', 'subCertFile' => '/c.pem', 'subKeyFile' => '/k.pem', 'subURI' => ''];

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    public function testAddingAServerChecksItsTokenAndVersionAndStoresItsInbounds(): void
    {
        $this->panelHttp()->ok(
            ['sys' => ['appVersion' => '1.6.9', 'coreVersion' => '1.13.4']], // the connection test
            ['cpu' => 4.5, 'mem' => ['current' => 1, 'total' => 4], 'dsk' => ['current' => 1, 'total' => 8], 'sys' => ['coreVersion' => '1.13.4', 'bootTime' => time() - 60], 'sbd' => ['running' => true]],
            ['inbounds' => [
                ['id' => 1, 'type' => 'vless', 'tag' => 'vless-443', 'enable' => true, 'tls_id' => 1, 'listen_port' => 443, 'users' => []],
                ['id' => 3, 'type' => 'hysteria2', 'tag' => 'hy2-8443', 'enable' => true, 'tls_id' => 2, 'listen_port' => 8443, 'users' => ['old_1']],
            ]],
        );

        $response = $this->postJson('/api/admin/servers', self::form(['base_url' => 'https://s.example:2095/app/']));
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('S-UI', $data['server']['driver_label']);
        self::assertTrue($data['probe']['ok']);
        self::assertNotNull($data['probe']['status']);
        self::assertTrue($data['server']['serves_subscriptions'], 'S-UI\'s subscription server always runs');
        self::assertSame(['GET /app/apiv2/status', 'GET /app/apiv2/status', 'GET /app/apiv2/inbounds'], $this->panelHttp()->calls());
        self::assertSame(self::TOKEN, $this->panelHttp()->request(0)->getHeaderLine('Token'));

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertSame('https://s.example:2095/app', $server->base_url);
        self::assertNotSame(self::TOKEN, $server->getRawOriginal('api_token'), 'stored encrypted');
        $inbounds = $server->inbounds()->oldest('id')->get();
        self::assertSame(['1', '3'], $inbounds->pluck('remote_key')->all());
        self::assertSame(['vless-443', 'hy2-8443'], $inbounds->pluck('remark')->all());
    }

    public function testAPanelBelowTheFloorIsRefusedByTheTestNamingItsVersion(): void
    {
        $this->panelHttp()->ok(['sys' => ['appVersion' => '1.6.5']]);

        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

        self::assertFalse($probe['ok']);
        self::assertStringContainsString('1.6.8', $probe['error']);
        self::assertSame('S-UI 1.6.5 is older than 1.6.8', $probe['error_detail']);
    }

    public function testARefusedTokenIsExplainedInPersianWithWhereToMakeAnother(): void
    {
        $this->panelHttp()->fail(": invalid token\n");

        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

        self::assertFalse($probe['ok']);
        self::assertStringContainsString('توکن API', $probe['error']);
        self::assertStringContainsString('«ادمین‌ها»', $probe['error']);
        self::assertSame('invalid token', $probe['error_detail']);
    }

    public function testAnAdminsPasswordSignsInThroughThePanelsSessionApi(): void
    {
        $this->panelHttp()->ok(null, ['sys' => ['appVersion' => '1.6.8']], ['cpu' => 1], ['inbounds' => []]);

        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form(['auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw-123'], token: false)))['probe'];

        self::assertTrue($probe['ok']);
        self::assertSame(['POST /app/api/login', 'GET /app/api/status', 'GET /app/api/status', 'GET /app/api/inbounds'], $this->panelHttp()->calls());
        self::assertSame(['user' => 'admin', 'pass' => 'pw-123'], $this->panelHttp()->params(0));
    }

    public function testASaleMakesATailedClientASyncLearnsTheDeadlineARenewalKeepsItsCredentialsANewLinkRenamesItAndADeleteRemovesIt(): void
    {
        $server = $this->panelServer('SU', ['driver' => 's-ui', 'base_url' => 'https://s.example:2095/app', 'api_token' => self::TOKEN, 'serves_subscriptions' => true]);
        $this->inbound($server, '1', ['tag' => 'vless-443', 'remark' => 'vless-443', 'protocol' => 'vless', 'port' => 443]);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $panel = $this->keepingPanel();

        $order = $this->buy($customer, $plan, $server);

        self::assertSame(['GET /app/apiv2/inbounds', 'POST /app/apiv2/save', 'GET /app/apiv2/clients', 'GET /app/apiv2/settings'], $panel->calls, 'the inbounds asked first');
        $made = (array) $panel->saves[0]['data'];
        self::assertSame('new', $panel->saves[0]['action']);
        self::assertMatchesRegularExpression('/^amir_1~[a-z0-9]{12}\z/', $made['name'], 'the shop\'s name with a secret tail');
        self::assertSame([[1], 30 * self::GIB, 0, true, 30, '4242 | amir'], [$made['inbounds'], $made['volume'], $made['expiry'], $made['delayStart'], $made['resetDays'], $made['desc']]);
        self::assertCount(15, $made['config'], 'credentials for every protocol');

        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertSame('amir_1', $subscription->remote_name, 'the shop knows it by its own name');
        self::assertSame("https://sub.example.com:2096/sub/{$made['name']}", $subscription->subscription_url, 'the link is the tailed name');
        self::assertNull($subscription->expires_at, 'the clock waits for the first connection');
        self::assertSame(30 * 24, $subscription->duration_hours);

        // The customer connected: S-UI's minute job started the month, and counted some traffic.
        $deadline = new \DateTimeImmutable('2026-11-04 10:00:00', new \DateTimeZone('UTC'));
        $panel->row = ['expiry' => $deadline->getTimestamp(), 'delayStart' => false, 'up' => 1024 ** 2, 'down' => self::GIB] + (array) $panel->row;
        $panel->forget();
        $this->service(ProvisioningService::class)->syncServer($server);

        self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/settings'], $panel->calls, 'a client with a deadline needs no full row');
        $subscription->refresh();
        self::assertSame("https://sub.example.com:2096/sub/{$made['name']}", $subscription->subscription_url);
        self::assertSame('2026-11-04 10:00:00', $subscription->expires_at?->format('Y-m-d H:i:s'));
        self::assertSame(self::GIB + 1024 ** 2, $subscription->usedBytes());

        // A renewal: the client's own row goes back each time.
        $panel->forget();
        $this->renew($subscription);

        self::assertNotContains('POST /app/apiv2/resetTraffic', $panel->calls, 'never the reset of every client');
        self::assertNotSame([], $panel->saves);
        foreach ($panel->saves as $save) {
            $data = (array) $save['data'];
            self::assertSame('edit', $save['action']);
            self::assertSame([$made['name'], $made['config'], [1], 1764000000], [$data['name'], $data['config'], $data['inbounds'], $data['createdAt']], 'its name and credentials stay');
        }
        self::assertSame(['GET /app/apiv2/clients', 'POST /app/apiv2/save', 'GET /app/apiv2/clients'], array_slice($panel->calls, -3), 'each change read back');
        self::assertSame(['reset', 'renewal'], array_map(static fn(array $save): string => ((array) $save['data'])['up'] === 0 && ((array) $save['data'])['down'] === 0 ? 'reset' : 'renewal', $panel->saves), 'only the reset sends both counters at 0');
        self::assertSame([0, 0, 30 * self::GIB, 0, true, 30], [$panel->row['up'], $panel->row['down'], $panel->row['volume'], $panel->row['expiry'], $panel->row['delayStart'], $panel->row['resetDays']], 'the month starts afresh, from the next connection');
        $subscription->refresh();
        self::assertSame(30 * self::GIB, $subscription->traffic_limit_bytes);
        self::assertSame([null, 0], [$subscription->expires_at, $subscription->usedBytes()]);

        // «تغییر لینک» while sing-box is down: a new tail and new secrets; S-UI refuses to close the old name's connections
        // (the save dropped them already), which leaves the new link standing.
        $panel->forget();
        $panel->coreDown = true;
        $this->service(ProvisioningService::class)->rotateLink($subscription);

        $rotated = (array) $panel->saves[0]['data'];
        self::assertMatchesRegularExpression('/^amir_1~[a-z0-9]{12}\z/', $rotated['name']);
        self::assertNotSame($made['name'], $rotated['name']);
        self::assertNotSame($made['config']['vless']['uuid'], $rotated['config']['vless']['uuid']);
        self::assertSame($made['config']['vless']['flow'], $rotated['config']['vless']['flow'], 'what is no secret stays');
        self::assertSame([['u' => $made['name']]], $panel->closed, 'asked, and refused');
        $subscription->refresh();
        self::assertSame(['amir_1', "https://sub.example.com:2096/sub/{$rotated['name']}"], [$subscription->remote_name, $subscription->subscription_url]);

        // A delete: the bare id, and the client gone.
        $panel->forget();
        self::assertTrue($this->service(ProvisioningService::class)->delete($subscription));
        self::assertSame([['action' => 'del', 'data' => 7]], $panel->saves);
        self::assertNull($panel->row);
        self::assertNull(Subscription::query()->find($subscription->id));
    }

    /**
     * An answer S-UI never gives — a success without its clients, another site's JSON, a proxy's page — is no word that a
     * client is gone: the sync marks nothing, and the clean-up of ended services deletes nothing.
     */
    #[DataProvider('answersNotUnderstood')]
    public function testAnAnswerNotUnderstoodMarksNothingGoneAndDeletesNothing(Response $answer): void
    {
        Carbon::setTestNow('2026-10-07 12:00:00');
        $server = $this->panelServer('SU', ['driver' => 's-ui', 'base_url' => 'https://s.example:2095/app', 'api_token' => self::TOKEN, 'serves_subscriptions' => true]);
        $plan = $this->plan([], $server);
        $ali = $this->customer();
        $running = $this->subscription($ali, $plan, $server, 'ali_1');
        $ended = $this->subscription($ali, $plan, $server, 'ali_2', ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDays(3), 'ended_at' => now()->subDays(3)]);
        $this->botSettings('expired_services', ['expired_cleanup' => true, 'expired_cleanup_hours' => 1]);
        $panel = $this->panelHttp();
        $panel->raw(...array_fill(0, 20, $answer));

        $this->service(SyncSubscriptionsTask::class)->run();
        $server->forceFill(['last_error' => null])->save();
        $this->service(CleanupServicesTask::class)->run();

        self::assertSame([SubscriptionStatus::Active, SubscriptionStatus::Expired], [$running->refresh()->status, $ended->refresh()->status]);
        self::assertNotSame([], $panel->calls(), 'the panel was asked');
        self::assertSame([], array_values(array_filter($panel->calls(), static fn(string $call): bool => !str_starts_with($call, 'GET '))), 'and told nothing');
    }

    /**
     * S-UI and Hiddify find a client in their whole list alone: too large for the host's memory, no call about a client
     * works, and the server says so alike whichever met it — a customer's screen never clears what the sync found.
     */
    #[TestWith(['s-ui', 'https://s.example:2095/app'])]
    #[TestWith(['hiddify', 'https://hd.example/Ad7Pq2Lm9Xc'])]
    public function testAListTooLargeForTheHostIsTheServersErrorWhicheverCallMeetsIt(string $driver, string $url): void
    {
        $token = $driver === 'hiddify' ? 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b4c5d' : self::TOKEN;
        $server = $this->panelServer('SU', ['driver' => $driver, 'base_url' => $url, 'api_token' => $token, 'serves_subscriptions' => true, 'meta' => $driver === 'hiddify' ? ['subscription_url' => 'https://sub.example.com/Us3rP4th'] : null]);
        $service = $this->subscription($this->customer(), $this->plan([], $server), $server, 'ali_1');
        $list = new Response(200, ['Content-Length' => (string) (PanelHttp::ANSWER_MOST + 1)], '{}');
        $this->panelHttp()->raw($list, $list);
        $said = ProviderErrorPresenter::describe(new ResponseTooLargeException(PanelHttp::ANSWER_MOST));
        // The most read is what the memory left has room for (PanelHttp::most()), and the error names it: a PHP without a
        // limit reads the most whatever the tests before this one took of the suite's.
        $limit = ini_set('memory_limit', '-1');

        try {
            try {
                $this->service(ProvisioningService::class)->look($service);
                self::fail('Read a list that is not read.');
            } catch (ServiceNotReadException) {
            }
            self::assertSame($said, $server->refresh()->last_error, 'met by a screen');
            self::assertTrue($server->isBackingOff());

            $server->forceFill(['last_error' => null])->save();
            $this->service(SyncSubscriptionsTask::class)->run();
            self::assertSame($said, $server->refresh()->last_error, 'met by the sync');
        } finally {
            ini_set('memory_limit', (string) $limit);
        }
    }

    /** @return iterable<string, array{Response}> */
    public static function answersNotUnderstood(): iterable
    {
        yield 'a success holding nothing' => [FakePanel::success(null)];
        yield 'a success without its clients' => [FakePanel::success(['inbounds' => []])];
        yield 'clients that are no list' => [FakePanel::success(['clients' => 'none'])];
        yield "another site's JSON" => [new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}')];
        yield "a proxy's page" => [new Response(200, ['Content-Type' => 'text/html'], '<html>Just a moment…</html>')];
    }

    public function testAServerDeliveringConfigsKeepsTheLinksOnTheClientsRowButThoseOfAnInboundSwitchedOff(): void
    {
        $server = $this->panelServer('SU', ['driver' => 's-ui', 'base_url' => 'https://s.example:2095/app', 'api_token' => self::TOKEN, 'serves_subscriptions' => true, 'meta' => ['delivery' => 'configs']]);
        $subscription = $this->subscription($this->customer(), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server, 'amir_1');
        $panel = $this->keepingPanel([
            ['id' => 1, 'type' => 'vless', 'tag' => 'vless-443', 'enable' => true, 'tls_id' => 1, 'listen_port' => 443, 'users' => ['amir_1~k3x9p2m7q8wz']],
            ['id' => 3, 'type' => 'hysteria2', 'tag' => 'hy2-8443', 'enable' => false, 'tls_id' => 2, 'listen_port' => 8443, 'users' => ['amir_1~k3x9p2m7q8wz']],
        ]);
        $vless = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@s.example:443?security=reality&sni=www.speedtest.net&fp=chrome&type=tcp#vless-443';
        $panel->row = [
            'id' => 7, 'enable' => true, 'name' => 'amir_1~k3x9p2m7q8wz', 'inbounds' => [1, 3], 'volume' => 30 * self::GIB, 'expiry' => 0, 'up' => 0, 'down' => 0,
            'links' => [
                ['remark' => 'vless-443', 'type' => 'local', 'uri' => $vless],
                ['remark' => 'hy2-8443', 'type' => 'local', 'uri' => 'hysteria2://Q7w2Er9Ty4@s.example:8443?sni=s.example#hy2-8443'],
                ['remark' => 'list', 'type' => 'sub', 'uri' => 'https://sub.other.example/s/k3x9p2m7'],
            ],
        ];

        $configs = $this->service(ServiceConfigs::class)->refresh($subscription);

        self::assertSame([$vless], $configs);
        self::assertSame([$vless], $subscription->refresh()->configs, 'kept on the service');
        self::assertSame(['GET /app/apiv2/clients', 'GET /app/apiv2/clients', 'GET /app/apiv2/inbounds'], $panel->calls, 'reads alone');
        self::assertSame([], $panel->saves);
    }

    /**
     * The transport for the rest of the test: an S-UI that keeps what it is sent (KeepingPanel).
     *
     * @param list<array<string, mixed>>|null $inbounds What its `inbounds` answers: one vless inbound unless given
     */
    private function keepingPanel(?array $inbounds = null): KeepingPanel
    {
        $panel = new KeepingPanel(self::SETTINGS, $inbounds ?? [['id' => 1, 'type' => 'vless', 'tag' => 'vless-443', 'enable' => true, 'tls_id' => 1, 'listen_port' => 443, 'users' => []]]);
        $this->panelHttp();
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        $transport->setHandler($panel);

        return $panel;
    }

    /**
     * An S-UI server's form as the screen sends it: its API token, or (`$token` false) the fields given.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = [], bool $token = true): array
    {
        return $overrides + ['driver' => 's-ui', 'name' => 'SU', 'base_url' => 'https://s.example:2095/app', 'auth_mode' => 'token'] + ($token ? ['api_token' => self::TOKEN] : []) + ['verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }
}

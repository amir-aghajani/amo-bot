<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\PanelFailures;

/**
 * An NX-Panel panel through the generic code, against a fake of its API: added and checked on the servers screen, sold
 * through a plan entry, and synced — nothing outside the connector knows which panel it is.
 */
final class NxPanelConnectorTest extends HttpTestCase
{
    private const TOKEN = 'nxt_4f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a8c0b3d5e';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-05 12:00:00');
        $this->loginAsAdmin();
    }

    public function testAddingAServerChecksItsTokenAndReleaseAndStoresItsTemplates(): void
    {
        $info = ['version' => 'v0.2.1', 'uptime' => 86400, 'num_cpu' => 4, 'sys_mem_total' => 8 * 1024 ** 3, 'sys_mem_used' => 3 * 1024 ** 3, 'load_avg_1' => 0.42, 'disk_total' => 80 * 1024 ** 3, 'disk_used' => 20 * 1024 ** 3];
        $this->panelHttp()->raw(
            self::answer(['id' => 1, 'username' => 'token:AmoBot', 'role' => 'sudo', 'base' => 'sudo', 'token' => true, 'scopes' => ['users:write', 'templates:read', 'settings:read']]), // the connection test
            self::answer($info), // its release
            self::answer($info), // the host's status
            self::answer(['items' => [
                ['id' => 3, 'name' => 'Germany', 'remark' => '', 'inbounds' => [['id' => 1, 'tag' => 'vless-reality', 'type' => 'vless'], ['id' => 2, 'tag' => 'hy2', 'type' => 'hysteria2']], 'endpoints' => []],
                ['id' => 4, 'name' => 'Empty', 'remark' => '', 'inbounds' => [], 'endpoints' => []],
            ], 'total' => 2, 'limit' => 1000, 'offset' => 0]),
        );

        $response = $this->postJson('/api/admin/servers', self::form(['base_url' => 'https://nx.example:28431/k3Yp9/']));
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('NX-Panel', $data['server']['driver_label']);
        self::assertSame(
            ['auth_mode' => 'token', 'api_token' => true, 'verify_tls' => true, 'timeout' => 30, 'subscription_url' => '', 'proxy_enabled' => false, 'proxy_host' => '', 'proxy_port' => 1080, 'proxy_username' => '', 'proxy_password' => false, 'delivery' => 'subscription', 'link_configs' => true],
            array_map(static fn(mixed $value): mixed => is_array($value) ? $value['set'] : $value, array_diff_key($data['server']['form'], array_flip(['name', 'emoji_id', 'base_url', 'capacity', 'notes', 'is_active', 'button_style', 'button_row']))),
            'its connection as kept: its token, never shown, and no username or password',
        );
        self::assertTrue($data['probe']['ok']);
        self::assertNotNull($data['probe']['status'], 'the panel\'s own readout');
        self::assertTrue($data['server']['serves_subscriptions'], 'NX-Panel always serves its links');
        self::assertSame(['GET /k3Yp9/api/v1/me', 'GET /k3Yp9/api/v1/panel/info', 'GET /k3Yp9/api/v1/panel/info', 'GET /k3Yp9/api/v1/templates'], $this->panelHttp()->calls(), 'under the panel\'s secret path');
        self::assertSame('Bearer ' . self::TOKEN, $this->panelHttp()->request(0)->getHeaderLine('Authorization'));

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertNotSame(self::TOKEN, $server->getRawOriginal('api_token'), 'stored encrypted');
        $inbounds = $server->inbounds()->oldest('id')->get();
        self::assertSame(['3', '4'], $inbounds->pluck('remote_key')->all());
        self::assertSame(['Germany', 'Empty'], $inbounds->pluck('remark')->all());
        self::assertSame([true, false], $inbounds->pluck('enabled')->map(static fn(mixed $on): bool => (bool) $on)->all(), 'a template without inbounds gives a user nothing');
    }

    public function testARefusedTokenIsExplainedInPersianWithWhereToMakeAnother(): void
    {
        $this->panelHttp()->raw(new Response(401, ['Content-Type' => 'application/json'], '{"error":"invalid or expired token"}'));

        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

        self::assertFalse($probe['ok']);
        self::assertStringContainsString('توکن API', $probe['error']);
        self::assertStringContainsString('Access ← API tokens', $probe['error']);
        self::assertSame('invalid or expired token', $probe['error_detail']);
    }

    public function testATokenWithoutTheScopesASaleNeedsIsRefusedByTheTestNamingThem(): void
    {
        $this->panelHttp()->raw(self::answer(['id' => 1, 'username' => 'token:AmoBot', 'role' => 'admin', 'base' => 'admin', 'token' => true, 'scopes' => ['users:read', 'nodes:read']]));

        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

        self::assertFalse($probe['ok']);
        self::assertStringContainsString('دسترسی لازم را ندارد', $probe['error']);
        self::assertStringContainsString('users:write، templates:read', $probe['error']);
        self::assertSame('Missing scope: users:write, templates:read', $probe['error_detail']);
    }

    public function testAPanelOlderThanTheFloorIsRefusedByTheTest(): void
    {
        $this->panelHttp()->raw(self::answer(['id' => 1, 'username' => 'token:AmoBot', 'role' => 'sudo', 'base' => 'sudo', 'token' => true, 'scopes' => []]), self::answer(['version' => 'v0.0.2']));

        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

        self::assertFalse($probe['ok']);
        self::assertStringContainsString('0.1.0', $probe['error']);
        self::assertStringContainsString('به‌روز', $probe['error']);
    }

    public function testASaleMakesAUserOnTheEntrysTemplatesAndASyncLearnsTheDeadlineItsFirstConnectionSet(): void
    {
        $server = $this->panelServer('NX', ['driver' => 'nxpanel', 'base_url' => 'https://nx.example:28431/k3Yp9', 'api_token' => self::TOKEN, 'serves_subscriptions' => true]);
        $this->inbound($server, '3', ['remark' => 'Germany', 'protocol' => null, 'port' => null]);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $this->panelHttp()->raw(self::answer(self::user([])));

        $order = $this->buy($customer, $plan, $server);

        self::assertSame(['POST /k3Yp9/api/v1/users'], $this->panelHttp()->calls(), 'the answer is the user, its link included');
        self::assertSame([
            'name' => 'amir_1',
            'enable' => true,
            'volume' => 30 * 1024 ** 3,
            'ipLimit' => 1,
            'allTemplates' => false,
            'templateIds' => [3],
            'expiry' => 0,
            'duration' => 30 * 86400,
            'desc' => '4242 | amir',
            'contact' => ['telegram_id' => '4242'],
        ], $this->panelHttp()->params(0));
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $this->panelHttp()->request(0)->getHeaderLine('Idempotency-Key'));

        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertSame('amir_1', $subscription->remote_name);
        self::assertSame('https://sub.example.com/sub/a1b2c3d4e5f60718', $subscription->subscription_url);
        self::assertNull($subscription->expires_at, 'the clock waits for the first connection');
        self::assertSame(30 * 24, $subscription->duration_hours);

        // The customer connected: NX-Panel started the month, and counted some traffic.
        $deadline = new \DateTimeImmutable('2026-11-04 10:00:00', new \DateTimeZone('UTC'));
        $this->panelHttp()->raw(self::answer(['items' => [self::user(['activatedAt' => $deadline->getTimestamp() - 30 * 86400, 'expiry' => $deadline->getTimestamp(), 'up' => 1024 ** 2, 'down' => 1024 ** 3])], 'total' => 1, 'limit' => 1000, 'offset' => 0]));
        $this->service(ProvisioningService::class)->syncServer($server);

        $subscription->refresh();
        self::assertSame('2026-11-04 10:00:00', $subscription->expires_at?->format('Y-m-d H:i:s'));
        self::assertSame('2026-10-05 10:00:00', $subscription->starts_at?->format('Y-m-d H:i:s'));
        self::assertSame(1024 ** 3 + 1024 ** 2, $subscription->usedBytes());
    }

    public function testASaleWhoseCreateGotNoAnswerKeepsTheUserNxPanelMade(): void
    {
        $server = $this->panelServer('NX', ['driver' => 'nxpanel', 'base_url' => 'https://nx.example:28431/k3Yp9', 'api_token' => self::TOKEN, 'serves_subscriptions' => true]);
        $this->inbound($server, '3', ['remark' => 'Germany', 'protocol' => null, 'port' => null]);
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(self::answer(['items' => [self::user([])], 'total' => 1, 'limit' => 1000, 'offset' => 0]));

        $order = $this->buy($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server);

        self::assertSame(['POST /k3Yp9/api/v1/users', 'GET /k3Yp9/api/v1/users'], $this->panelHttp()->calls(), 'looked for, never made again');
        $service = $order->refresh()->subscription()->sole();
        self::assertSame(['amir_1', 'https://sub.example.com/sub/a1b2c3d4e5f60718'], [$service->remote_name, $service->subscription_url]);
    }

    /**
     * A customer's claim that runs the token out of its calls a minute fails that claim alone: the server stays in use —
     * no backoff of its sales and renewals, no report of it down.
     */
    public function testAClaimPastTheTokensCallsAMinuteLeavesTheServerInUse(): void
    {
        $server = $this->panelServer('NX', ['driver' => 'nxpanel', 'base_url' => 'https://nx.example:28431/k3Yp9', 'api_token' => self::TOKEN, 'serves_subscriptions' => true]);
        $server->forceFill(['last_checked_at' => now()->subHour()])->save();
        $limited = static fn(): Response => new Response(429, ['Content-Type' => 'application/json', 'Retry-After' => '12'], '{"error":"rate limit exceeded"}');
        $this->panelHttp()->raw($limited(), self::answer(['items' => [self::user([])], 'total' => 2500, 'limit' => 1000, 'offset' => 0]), $limited());

        $links = [
            'a subscription link, searched for' => 'https://sub.example.com/sub/a1b2c3d4e5f60718',
            'a config, matched against the users' => 'vless://0f0e0d0c-0b0a-4908-8706-050403020100@de1.example.com:443#x',
        ];
        foreach ($links as $case => $text) {
            try {
                $this->service(ProvisioningService::class)->findByLink($server, ClientLink::find($text) ?? self::fail($text));
                self::fail("{$case}: the panel refused the call");
            } catch (ProviderException $e) {
                self::assertFalse($e->unavailable(), $case);
            }

            $server->refresh();
            self::assertNull($server->last_error, $case);
            self::assertFalse($server->isBackingOff(), "{$case}: still sold and renewed");
        }
        self::assertCount(3, $this->panelHttp()->calls());
    }

    /**
     * A claim's 429 says nothing of the server's health either way, in JSON or not (a limiter in front of the panel): a
     * server down earlier is not reported back up, one in use not down.
     */
    public function testAClaimsRunOutCallsSayNothingOfTheServersHealth(): void
    {
        $this->reportGroup();
        $answers = [
            'json' => new Response(429, ['Content-Type' => 'application/json'], '{"error":"rate limit exceeded"}'),
            'empty' => new Response(429, [], ''),
            'text' => new Response(429, ['Content-Type' => 'text/plain'], 'Too Many Requests'),
        ];
        foreach ($answers as $case => $answer) {
            foreach (['down earlier' => 'رسیدن به سقف درخواست‌ها', 'in use' => null] as $state => $lastError) {
                $server = $this->panelServer("NX {$case} {$state}", ['driver' => 'nxpanel', 'base_url' => 'https://nx.example:28431/k3Yp9', 'api_token' => self::TOKEN, 'serves_subscriptions' => true]);
                $server->forceFill(['last_checked_at' => now()->subMinutes(20), 'last_error' => $lastError])->save();
                $this->panelHttp()->raw($answer);

                try {
                    $this->service(ProvisioningService::class)->findByLink($server, ClientLink::find('https://sub.example.com/sub/a1b2c3d4e5f60718') ?? self::fail('link'));
                    self::fail("{$case}, {$state}: the panel refused the call");
                } catch (ProviderException $e) {
                    self::assertFalse($e->unavailable(), "{$case}, {$state}");
                    self::assertTrue($e->saysNothing(), "{$case}, {$state}");
                }

                self::assertSame($lastError, $server->refresh()->last_error, "{$case}, {$state}");
            }
        }
        self::assertSame(0, ReportMessage::query()->where('topic', Topic::Errors->value)->count());
    }

    /**
     * A server delivering configs («تحویل سرویس» «کانفیگ»): a running service's configs are the user's share links by its
     * id, read and kept on its row; the next read goes by the id kept, held to the name.
     */
    public function testAServiceOnAServerDeliveringConfigsGetsItsShareLinks(): void
    {
        $server = $this->panelServer('NX', ['driver' => 'nxpanel', 'base_url' => 'https://nx.example:28431/k3Yp9', 'api_token' => self::TOKEN, 'serves_subscriptions' => true, 'meta' => ['delivery' => 'configs']]);
        $subscription = $this->subscription($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720]), $server, 'amir_1');
        $configs = ['vless://b1c0e3f4-1234-4abc-8def-0123456789ab@de1.example.com:443?security=reality&type=tcp#DE-Reality', 'hysteria2://Tr0jan-Pass-0123456789@de2.example.com:8444/?sni=de2.example.com#DE-Hysteria'];
        $this->panelHttp()->raw(
            self::answer(['items' => [self::user([])], 'total' => 1, 'limit' => 1000, 'offset' => 0]),
            self::answer(['links' => [$configs[0], 'https://sub.example.com/sub/a1b2c3d4e5f60718', $configs[1]]]),
        );

        self::assertSame($configs, $this->service(ServiceConfigs::class)->refresh($subscription));
        self::assertSame($configs, $subscription->refresh()->configs, 'kept on the service');
        self::assertSame(['GET /k3Yp9/api/v1/users', 'GET /k3Yp9/api/v1/users/7/links'], $this->panelHttp()->calls());
        self::assertSame('Bearer ' . self::TOKEN, $this->panelHttp()->request(1)->getHeaderLine('Authorization'));
    }

    /**
     * A user as NX-Panel answers one: on the Germany template, its term waiting a month.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function user(array $overrides): array
    {
        return $overrides + [
            'id' => 7,
            'name' => 'amir_1',
            'enable' => true,
            'disabledReason' => '',
            'config' => ['uuid' => 'b1c0e3f4-1234-4abc-8def-0123456789ab', 'password' => 'Tr0jan-Pass-0123456789', 'flow' => 'xtls-rprx-vision'],
            'desc' => '4242 | amir',
            'contact' => ['telegram_id' => '4242'],
            'subToken' => 'tK9mQ2xW7pL4vB8n',
            'subId' => 'a1b2c3d4e5f60718',
            'volume' => 30 * 1024 ** 3,
            'ipLimit' => 1,
            'expiry' => 0,
            'duration' => 30 * 86400,
            'activatedAt' => 0,
            'up' => 0,
            'down' => 0,
            'onlineAt' => 0,
            'allTemplates' => false,
            'templateIds' => [3],
            'subUrl' => 'https://sub.example.com/sub/a1b2c3d4e5f60718',
        ];
    }

    /**
     * An NX-Panel server's form, with its API token, as the screen sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = []): array
    {
        return $overrides + ['driver' => 'nxpanel', 'name' => 'NX', 'base_url' => 'https://nx.example:28431/k3Yp9', 'auth_mode' => 'token', 'api_token' => self::TOKEN, 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }

    /** What the fake panel answers: JSON, as every answer of NX-Panel's API is. */
    private static function answer(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

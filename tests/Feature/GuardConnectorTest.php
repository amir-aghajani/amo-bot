<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Core\Support\Files;
use App\Modules\Providers\Drivers\Guard\GuardDriver;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\PanelFailures;

/**
 * A Guard panel through the generic code, against a fake of its API: added and checked on the servers screen with an
 * admin's key or its sign-in, sold through a plan entry under a lower-case name, synced, and a link claimed — nothing
 * outside the connector knows which panel it is.
 */
final class GuardConnectorTest extends HttpTestCase
{
    private const KEY = 'gk_3f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a';
    private const ADMIN_KEY = 'b7a1d2e4f6a8c0b3d5e3f9a1c7e2b8d6';
    private const ACCESS_KEY = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-06 12:00:00');
        $this->loginAsAdmin();
    }

    public function testAddingAServerChecksItsKeyAndStoresItsServices(): void
    {
        $this->panelHttp()->raw(
            self::answer(self::panelAdmin()), // the connection test
            self::answer(['items' => [
                ['id' => 3, 'name' => 'Germany', 'nodes' => [], 'admin_ids' => [], 'auto_node_ids' => []],
                ['id' => 4, 'name' => 'Netherlands', 'nodes' => [], 'admin_ids' => [], 'auto_node_ids' => []],
            ], 'page' => 1, 'limit' => 100, 'total' => 2]),
        );

        $response = $this->postJson('/api/admin/servers', self::form(['base_url' => 'https://guard.example/']));
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('Guard', $data['server']['driver_label']);
        self::assertTrue($data['probe']['ok']);
        self::assertNull($data['probe']['status'], 'Guard reports no host statistics');
        self::assertTrue($data['server']['serves_subscriptions'], 'Guard always serves its links');
        self::assertSame(['GET /api/admins/current', 'GET /api/services'], $this->panelHttp()->calls());
        self::assertSame(self::KEY, $this->panelHttp()->request(0)->getHeaderLine('X-API-Key'));

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertNotSame(self::KEY, $server->getRawOriginal('api_token'), 'stored encrypted');
        $inbounds = $server->inbounds()->oldest('id')->get();
        self::assertSame(['3', '4'], $inbounds->pluck('remote_key')->all());
        self::assertSame(['Germany', 'Netherlands'], $inbounds->pluck('remark')->all());
    }

    public function testAnAdminsSignInIsTradedOnceForItsOwnKey(): void
    {
        $this->panelHttp()->raw(
            self::answer(['token' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIyIn0.c2ln', 'type' => 'bearer', 'admin' => self::panelAdmin()]),
            self::answer(self::panelAdmin()),
            self::answer(['items' => [], 'page' => 1, 'limit' => 100, 'total' => 0]),
        );

        $data = $this->decode($this->postJson('/api/admin/servers', self::form(['auth_mode' => 'password', 'api_token' => '', 'username' => 'seller1', 'password' => 'S3ller-Pass'])));

        self::assertTrue($data['probe']['ok']);
        self::assertSame(['POST /api/admins/token', 'GET /api/admins/current', 'GET /api/services'], $this->panelHttp()->calls(), 'signed in once for the check');
        self::assertSame(['username' => 'seller1', 'password' => 'S3ller-Pass'], $this->panelHttp()->params(0));
        self::assertSame([self::ADMIN_KEY, self::ADMIN_KEY], [$this->panelHttp()->request(1)->getHeaderLine('X-API-Key'), $this->panelHttp()->request(2)->getHeaderLine('X-API-Key')]);
        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertSame(['seller1', null], [$server->username, $server->api_token], 'one way in kept');
        // The key that sign-in gave is kept for the saved server, encrypted: the next requests' clients send it, signing in no more.
        $kept = Files::in($this->app()->container()->get('panel.tokens'));
        self::assertCount(1, $kept);
        self::assertStringNotContainsString(self::ADMIN_KEY, (string) file_get_contents($kept[0]));
        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::answer(['items' => null, 'page' => 1, 'limit' => 100, 'total' => 0]), self::answer(['items' => null, 'page' => 1, 'limit' => 100, 'total' => 0]));
        foreach ([1, 2] as $request) {
            self::assertNull($this->service(GuardDriver::class)->connect($server, $this->service(PanelHttp::class))->findClient('amir_1'), "request {$request}");
        }
        self::assertSame(['GET /api/subscriptions', 'GET /api/subscriptions'], $this->panelHttp()->calls());
        self::assertSame([self::ADMIN_KEY, self::ADMIN_KEY], [$this->panelHttp()->request(0)->getHeaderLine('X-API-Key'), $this->panelHttp()->request(1)->getHeaderLine('X-API-Key')]);
    }

    public function testARefusedKeyIsExplainedInPersianWithWhereTheKeyIs(): void
    {
        $this->panelHttp()->raw(new Response(401, ['Content-Type' => 'text/plain; charset=utf-8'], 'Invalid or expired credentials'));

        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

        self::assertFalse($probe['ok']);
        self::assertStringContainsString('پروفایل ادمین', $probe['error']);
        self::assertSame('Invalid or expired credentials', $probe['error_detail']);
    }

    /** Guard answers a path it does not have with its dashboard: the test says the address is no Guard API. */
    public function testAnAddressAnsweringWithAPageIsNoGuardApi(): void
    {
        $this->panelHttp()->raw(new Response(200, ['Content-Type' => 'text/html'], '<!doctype html><html><head><title>Guard</title></head><body><div id="root"></div></body></html>'));

        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

        self::assertFalse($probe['ok']);
        self::assertStringContainsString('GuardCore', $probe['error']);
    }

    public function testASaleMakesALowerCaseSubscriptionOnTheEntrysServicesAndASyncLearnsItsDeadline(): void
    {
        $server = $this->panelServer('GD', ['driver' => 'guard', 'base_url' => 'https://guard.example', 'api_token' => self::KEY, 'serves_subscriptions' => true]);
        $this->inbound($server, '3', ['remark' => 'Germany', 'protocol' => null, 'port' => null]);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'Amir', 'telegram_id' => 4242]);
        $this->panelHttp()->raw(self::answer([self::panelSubscription([])], 201));

        $order = $this->buy($customer, $plan, $server);

        self::assertSame(['POST /api/subscriptions'], $this->panelHttp()->calls(), 'the answer is the subscription, its link included');
        self::assertSame([
            'username' => 'amir_1',
            'services' => [3],
            'limit_usage' => 30 * 1024 ** 3,
            'limit_expire' => -30 * 86400,
            'telegram_id' => '4242',
            'note' => '4242 | Amir',
        ], $this->panelHttp()->params(0), 'the name lowered for the panel; no device limit');

        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertSame('amir_1', $subscription->remote_name);
        self::assertSame('https://sub.example.com/guard/' . self::ACCESS_KEY, $subscription->subscription_url);
        self::assertNull($subscription->expires_at, 'the clock waits for the first use');

        // The customer connected: Guard started the month, and counted some traffic past a reset.
        $deadline = new \DateTimeImmutable('2027-01-05 10:00:00', new \DateTimeZone('UTC'));
        $this->panelHttp()->raw(self::answer(['items' => [self::panelSubscription(['activated' => true, 'limit_expire' => $deadline->getTimestamp(), 'total_usage' => 3 * 1024 ** 3, 'reset_usage' => 1024 ** 3])], 'page' => 1, 'limit' => 100, 'total' => 1]));
        $this->service(ProvisioningService::class)->syncServer($server);

        $subscription->refresh();
        self::assertSame('2027-01-05 10:00:00', $subscription->expires_at?->format('Y-m-d H:i:s'));
        self::assertSame(2 * 1024 ** 3, $subscription->usedBytes());

        // A customer claims it back by its link.
        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::answer(['items' => [self::panelSubscription([])], 'page' => 1, 'limit' => 100, 'total' => 1]));
        $found = $this->service(ProvisioningService::class)->findByLink($server, ClientLink::find('https://sub.example.com/guard/' . self::ACCESS_KEY) ?? self::fail('link'));
        self::assertSame('amir_1', $found?->name);
        self::assertSame(['GET /api/subscriptions'], $this->panelHttp()->calls(), 'the server\'s own list, never the link\'s address');
    }

    public function testASaleWhoseCreateGotNoAnswerKeepsTheSubscriptionGuardMade(): void
    {
        $server = $this->panelServer('GD', ['driver' => 'guard', 'base_url' => 'https://guard.example', 'api_token' => self::KEY, 'serves_subscriptions' => true]);
        $this->inbound($server, '3', ['remark' => 'Germany', 'protocol' => null, 'port' => null]);
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(self::answer(['items' => [self::panelSubscription([])], 'page' => 1, 'limit' => 100, 'total' => 1]));

        $order = $this->buy($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server), $server);

        self::assertSame(['POST /api/subscriptions', 'GET /api/subscriptions'], $this->panelHttp()->calls(), 'looked for, never made again');
        $service = $order->refresh()->subscription()->sole();
        self::assertSame(['amir_1', 'https://sub.example.com/guard/' . self::ACCESS_KEY], [$service->remote_name, $service->subscription_url]);
    }

    /**
     * A server delivering configs («تحویل سرویس» «کانفیگ»): a running service's configs are its links by the admin API,
     * those carrying its server key alone, kept on its row. An older Guard answering that route with its dashboard gives
     * none: the configs read before stay, and the server is not marked down for it.
     */
    public function testAServiceOnAServerDeliveringConfigsGetsTheLinksCarryingItsKey(): void
    {
        $server = $this->panelServer('GD', ['driver' => 'guard', 'base_url' => 'https://guard.example', 'api_token' => self::KEY, 'serves_subscriptions' => true, 'meta' => ['delivery' => 'configs']]);
        $subscription = $this->subscription($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720]), $server, 'amir_1');
        $config = 'vless://b1c0e3f4-1234-4abc-8def-0123456789ab@de1.example.com:443?security=reality&type=tcp#Germany';
        $lookup = static fn(): Response => self::answer(['items' => [self::panelSubscription([])], 'page' => 1, 'limit' => 100, 'total' => 1]);
        $this->panelHttp()->raw($lookup(), self::answer(['username' => 'amir_1', 'links' => [
            ['label' => 'statistic', 'link' => 'vless://5d1e4c2a-8b7f-4e3d-9a1c-2f6b8e0d4a71@1.1.1.1:443#Days%20left%3A%2012', 'link_name' => 'statistic'],
            ['label' => 'Germany', 'link' => $config, 'link_name' => 'Germany'],
        ]]));

        self::assertSame([$config], $this->service(ServiceConfigs::class)->refresh($subscription));
        self::assertSame([$config], $subscription->refresh()->configs, 'kept on the service');
        self::assertSame(['GET /api/subscriptions', 'GET /api/subscriptions/amir_1/links'], $this->panelHttp()->calls());

        $this->panelHttp()->reset();
        $this->panelHttp()->raw($lookup(), new Response(200, ['Content-Type' => 'text/html'], '<!doctype html><html><head><title>Guard</title></head><body><div id="root"></div></body></html>'));
        self::assertSame([$config], $this->service(ServiceConfigs::class)->refresh($subscription->refresh()), 'the ones read before');
        self::assertNull($server->refresh()->last_error, 'an older Guard is no server down');
    }

    /**
     * Guard's revoke renews the access key alone: on a server whose customers get configs («کانفیگ», or both) «تغییر
     * لینک» is not offered — the old configs would go on working —, and asking for it anyway sends nothing to the panel.
     * A server handing the link alone offers it.
     */
    public function testAServerDeliveringConfigsOffersNoNewLink(): void
    {
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720]);
        $provisioning = $this->service(ProvisioningService::class);
        foreach (['configs' => false, 'both' => false, 'subscription' => true] as $delivery => $rotates) {
            $server = $this->panelServer("GD {$delivery}", ['driver' => 'guard', 'base_url' => 'https://guard.example', 'api_token' => self::KEY, 'serves_subscriptions' => true, 'meta' => ['delivery' => $delivery]]);
            $subscription = $this->subscription($customer, $plan, $server, 'amir_1');

            self::assertSame($rotates, $provisioning->rotates($subscription), $delivery);
            if (!$rotates) {
                try {
                    $provisioning->rotateLink($subscription);
                    self::fail("{$delivery}: rotated");
                } catch (ValidationException $e) {
                    self::assertSame(ProvisioningService::ROTATE_UNSUPPORTED, $e->errors()['status'][0] ?? null, $delivery);
                }
            }
        }
        self::assertSame([], $this->panelHttp()->calls(), 'nothing asked of the panel');
    }

    /** @return array<string, mixed> GET /api/admins/current for a seller, its key in it. */
    private static function panelAdmin(): array
    {
        return ['id' => 2, 'username' => 'seller1', 'role' => 'seller', 'enabled' => true, 'api_key' => self::ADMIN_KEY, 'all_services' => false, 'services' => [['id' => 3, 'name' => 'Germany']]];
    }

    /**
     * A subscription as Guard answers one: on the Germany service, on hold for a month.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function panelSubscription(array $overrides): array
    {
        return $overrides + [
            'id' => 7,
            'username' => 'amir_1',
            'owner_id' => 2,
            'enabled' => true,
            'activated' => false,
            'access_key' => self::ACCESS_KEY,
            'server_key' => 'b1c0e3f4-1234-4abc-8def-0123456789ab',
            'subscription_link' => 'https://sub.example.com/guard/' . self::ACCESS_KEY,
            'services' => [3],
            'limit_usage' => 30 * 1024 ** 3,
            'limit_expire' => -30 * 86400,
            'total_usage' => 0,
            'reset_usage' => 0,
            'last_online_at' => '0001-01-01T00:00:00Z',
            'note' => '4242 | Amir',
            'telegram_id' => '4242',
        ];
    }

    /**
     * A Guard server's form, with an admin's API key, as the screen sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = []): array
    {
        return $overrides + ['driver' => 'guard', 'name' => 'GD', 'base_url' => 'https://guard.example', 'auth_mode' => 'token', 'api_token' => self::KEY, 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }

    /** What the fake panel answers: JSON, as every answer of Guard's API but its 401 is. */
    private static function answer(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

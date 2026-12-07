<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Application;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Exceptions\MoveException;
use App\Modules\Subscriptions\Exceptions\ServiceNotReadException;
use App\Modules\Subscriptions\Models\MigrationLeftover;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Users\Services\WalletService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;

/**
 * A Hiddify Manager panel through the generic code, against a fake of its admin API: added and checked on the servers
 * screen — no inbounds, its user path read for the links —, sold through a plan entry under a fresh random UUID (under
 * the next name, when a user has the first already), and synced — the term its first connection started read back on
 * the panel's calendar. Nothing outside the connector knows which panel it is; every call says it is the connector, not
 * the shop's «AmoBot», which Hiddify refuses.
 */
final class HiddifyConnectorTest extends HttpTestCase
{
    private const KEY = '6F1C2A3B-4D5E-4F60-8A1B-2C3D4E5F6A7B';
    private const ADMIN = '/Ad7Pq2Lm9Xc/api/v2/admin';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(new Carbon('2026-12-03 10:00:00', 'UTC'));
        $this->loginAsAdmin();
    }

    public function testAddingAServerChecksItsAdminAndVersionAndReadsItsUserPath(): void
    {
        $this->panelHttp()->raw(
            self::answer(['name' => 'Owner', 'uuid' => strtolower(self::KEY), 'mode' => 'super_admin', 'lang' => 'fa']), // the connection test
            self::answer(['version' => '14.2.0']),
            self::answer(['stats' => ['system' => ['cpu_percent' => 6.25, 'num_cpus' => 4, 'ram_used' => 1.0, 'ram_total' => 4.0, 'disk_used' => 8.0, 'disk_total' => 40.0, 'total_connections' => 12], 'top5' => []], 'usage_history' => []]),
            self::answer(['users' => [], 'me_uuid' => strtolower(self::KEY), 'link_domains' => [['domain' => 'hd.example', 'label' => 'hd.example', 'kind' => 'current', 'base' => 'https://hd.example/Us3rP4th/']]]),
        );

        $response = $this->postJson('/api/admin/servers', self::form(['base_url' => 'https://hd.example/Ad7Pq2Lm9Xc/']));
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('Hiddify Manager', $data['server']['driver_label']);
        self::assertSame(
            ['auth_mode' => 'token', 'api_token' => true, 'panel_timezone' => 'Asia/Tehran', 'verify_tls' => true, 'timeout' => 30, 'subscription_url' => '', 'proxy_enabled' => false, 'proxy_host' => '', 'proxy_port' => 1080, 'proxy_username' => '', 'proxy_password' => false, 'delivery' => 'subscription'],
            array_map(static fn(mixed $value): mixed => is_array($value) ? $value['set'] : $value, array_diff_key($data['server']['form'], array_flip(['name', 'emoji_id', 'base_url', 'capacity', 'notes', 'is_active', 'button_style', 'button_row']))),
            'its connection as kept: the UUID, never shown, and the panel\'s zone',
        );
        self::assertTrue($data['probe']['ok']);
        self::assertEquals(25, $data['probe']['status']['cpu_percent'] ?? null, 'Hiddify\'s CPU share multiplied back by its cores');
        self::assertSame([], $data['probe']['inbounds'], 'the whole server is sold');
        self::assertTrue($data['server']['serves_subscriptions'], 'its user path read');
        self::assertSame(['GET ' . self::ADMIN . '/me/', 'GET /Ad7Pq2Lm9Xc/api/v2/panel/info/', 'GET ' . self::ADMIN . '/server_status/', 'GET ' . self::ADMIN . '/users/'], $this->panelHttp()->calls());
        foreach ($this->panelHttp()->history as $entry) {
            self::assertSame(strtolower(self::KEY), $entry['request']->getHeaderLine('Hiddify-API-Key'));
            self::assertSame('Amo-Connector/' . Application::VERSION, $entry['request']->getHeaderLine('User-Agent'), 'not the shop\'s own «AmoBot/…», a bot to Hiddify');
        }

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertSame('https://hd.example/Ad7Pq2Lm9Xc', $server->base_url);
        self::assertNotSame(self::KEY, $server->getRawOriginal('api_token'), 'stored encrypted');
        self::assertSame(0, $server->inbounds()->count());
    }

    public function testARefusedKeyIsExplainedInPersianWithWhereTheUuidIs(): void
    {
        $this->panelHttp()->raw(new Response(403, ['Content-Type' => 'application/json'], '{"msg":"Unathorized"}'));

        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

        self::assertFalse($probe['ok']);
        self::assertStringContainsString('«کلید API» همان UUID آخر لینک پنل ادمین است', $probe['error']);
        self::assertSame('Unathorized', $probe['error_detail']);
    }

    public function testAWrongAdminPathAndAPanelTooOldAreSaidSo(): void
    {
        $this->panelHttp()->raw(new Response(200, ['Content-Type' => 'text/html'], '<html><body><h1>Welcome to my blog</h1></body></html>'));
        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form(['base_url' => 'https://hd.example/WrongPath'])))['probe'];
        self::assertFalse($probe['ok']);
        self::assertStringContainsString('سایت پوششی', $probe['error']);

        $this->panelHttp()->raw(self::answer(['name' => 'Owner', 'uuid' => strtolower(self::KEY), 'mode' => 'admin']), self::answer(['version' => '10.20.4']));
        $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];
        self::assertFalse($probe['ok']);
        self::assertStringContainsString('10.50', $probe['error']);
    }

    public function testASaleMakesTheClientUnderAFreshRandomUuidAndASyncLearnsTheDayItsFirstConnectionStarted(): void
    {
        $server = $this->panelServer('HD', ['driver' => 'hiddify', 'base_url' => 'https://hd.example/Ad7Pq2Lm9Xc', 'api_token' => self::KEY, 'serves_subscriptions' => true, 'meta' => ['subscription_url' => 'https://sub.example.com/Us3rP4th']]);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $this->panelHttp()->raw(self::answer(['msg' => 'You have no user'], 404), $this->echoed());

        $order = $this->buy($customer, $plan, $server);

        self::assertSame(['GET ' . self::ADMIN . '/user/', 'POST ' . self::ADMIN . '/user/'], $this->panelHttp()->calls(), 'its name looked for; Hiddify answers the user it stored');
        $uuid = $this->panelHttp()->params(1)['uuid'];
        self::assertIsString($uuid);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid);
        self::assertSame([
            'name' => 'amir_1',
            'uuid' => $uuid,
            'usage_limit_GB' => 30,
            'package_days' => 30,
            'start_date' => null,
            'mode' => 'no_reset',
            'enable' => true,
            'comment' => '4242 | amir',
            'telegram_id' => 4242,
        ], $this->panelHttp()->params(1), 'the plan\'s month from the first connection; no device limit');
        self::assertSame('Amo-Connector/' . Application::VERSION, $this->panelHttp()->request(1)->getHeaderLine('User-Agent'));

        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertSame('amir_1', $subscription->remote_name);
        self::assertSame('https://sub.example.com/Us3rP4th/' . $uuid . '/', $subscription->subscription_url);
        self::assertNull($subscription->expires_at, 'the clock waits for the first connection');
        self::assertSame(30 * 24, $subscription->duration_hours);

        // The customer connected today: Hiddify set the start date and counted a GiB.
        $this->panelHttp()->raw(self::answer([self::user($uuid, ['start_date' => '2026-12-03', 'current_usage_GB' => 1.0, 'last_online' => '2026-12-03 13:29:00'])]));
        $this->service(ProvisioningService::class)->syncServer($server);

        $subscription->refresh();
        self::assertSame(['GET ' . self::ADMIN . '/user/'], array_slice($this->panelHttp()->calls(), 2));
        self::assertSame('2027-01-02 20:30:00', $subscription->expires_at?->format('Y-m-d H:i:s'), 'Jan 3 00:00 in Tehran: through its last day, the 30th after today');
        self::assertSame(1024 ** 3, $subscription->usedBytes());
    }

    /**
     * Hiddify takes any number of users by one name; the shop finds its client by its name. A name a user has already —
     * one made by hand, another bot's — is taken: the sale makes its client under the next, and the other is never its.
     */
    public function testANameAUserHasAlreadyIsTakenAndTheSaleTakesTheNext(): void
    {
        $server = $this->panelServer('HD', ['driver' => 'hiddify', 'base_url' => 'https://hd.example/Ad7Pq2Lm9Xc', 'api_token' => self::KEY, 'serves_subscriptions' => true, 'meta' => ['subscription_url' => 'https://sub.example.com/Us3rP4th']]);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $byHand = static fn(): Response => self::answer([self::user('c2d1f4a5-1234-4abc-8def-0123456789ab', ['id' => 3, 'comment' => null, 'telegram_id' => null])]);
        $this->panelHttp()->raw($byHand(), $byHand(), $this->echoed());

        $order = $this->buy($customer, $plan, $server);

        self::assertSame(['GET ' . self::ADMIN . '/user/', 'GET ' . self::ADMIN . '/user/', 'POST ' . self::ADMIN . '/user/'], $this->panelHttp()->calls(), 'nothing sent under the name taken');
        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertNotSame('amir_1', $subscription->remote_name);
        self::assertSame($subscription->remote_name, $this->panelHttp()->params(2)['name']);
        self::assertSame('https://sub.example.com/Us3rP4th/' . $this->panelHttp()->params(2)['uuid'] . '/', $subscription->subscription_url);
    }

    /**
     * A create that got no answer may have been made: the shop asks the panel — at the UUID the create sent, no listing —
     * and keeps the client it finds as it was asked, so none is made twice under another name or left unrecorded.
     */
    public function testASaleWhoseCreateGotNoAnswerKeepsTheClientThePanelMade(): void
    {
        $server = $this->panelServer('HD', ['driver' => 'hiddify', 'base_url' => 'https://hd.example/Ad7Pq2Lm9Xc', 'api_token' => self::KEY, 'serves_subscriptions' => true, 'meta' => ['subscription_url' => 'https://sub.example.com/Us3rP4th']]);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $this->panelHttp()->raw(self::answer(['msg' => 'You have no user'], 404));
        $this->panelHttp()->refuse(new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received', new Request('POST', 'x')));
        $this->panelHttp()->raw($this->echoed());

        $order = $this->buy($customer, $plan, $server);

        $uuid = $this->panelHttp()->params(1)['uuid'];
        self::assertIsString($uuid);
        self::assertSame(['GET ' . self::ADMIN . '/user/', 'POST ' . self::ADMIN . '/user/', 'GET ' . self::ADMIN . '/user/' . $uuid . '/'], $this->panelHttp()->calls());
        $subscription = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertSame(['amir_1', 'https://sub.example.com/Us3rP4th/' . $uuid . '/'], [$subscription->remote_name, $subscription->subscription_url]);
    }

    /**
     * The read of the names before the create timing out sent nothing: the sale fails as the server out of reach, and a
     * user made by hand under the name the shop drew is neither looked for, given to the customer nor deleted.
     */
    public function testASaleWhoseNameCheckTimedOutTakesNoUserOfItsName(): void
    {
        $this->saleWhoseReadBeforeTheCreateTimesOut('https://sub.example.com/Us3rP4th', 'GET ' . self::ADMIN . '/user/');
    }

    /** The same for the read of the user path, on a server without «آدرس اشتراک»: the sale's look for its link meets it first. */
    public function testASaleWhoseUserPathTimedOutTakesNoUserOfItsName(): void
    {
        foreach (glob($this->app()->container()->get('panel.tokens') . '/*.path') ?: [] as $kept) {
            unlink($kept); // what an earlier test of this run kept
        }
        $this->saleWhoseReadBeforeTheCreateTimesOut(null, 'GET /Ad7Pq2Lm9Xc/api/v2/panel/info/');
    }

    /**
     * A move onto a server without «آدرس اشتراک» whose user path times out as the client is made sent nothing there: the
     * move fails, and nothing is left on the target to delete later by its name — the user made by hand under it stays.
     */
    public function testAMoveWhoseUserPathTimedOutLeavesNothingOnTheTarget(): void
    {
        foreach (glob($this->app()->container()->get('panel.tokens') . '/*.path') ?: [] as $kept) {
            unlink($kept); // what an earlier test of this run kept
        }
        $source = $this->panelServer('DE');
        $target = $this->panelServer('HD', ['driver' => 'hiddify', 'base_url' => 'https://hd.example/Ad7Pq2Lm9Xc', 'api_token' => self::KEY, 'serves_subscriptions' => true, 'is_active' => true]);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $source);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $subscription = $this->subscription($customer, $plan, $source, 'amir_1', ['expires_at' => now()->addDays(10)]);
        $this->panelHttp()->refuse(new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received', new Request('GET', 'x')));
        $this->panelHttp()->raw(self::answer([self::user('c2d1f4a5-1234-4abc-8def-0123456789ab', ['id' => 3, 'comment' => 'made by hand', 'telegram_id' => null])]));

        try {
            $this->service(ProvisioningService::class)->move($subscription, $target, leavePrevious: true);
            self::fail('moved though the target sent nothing');
        } catch (MoveException) {
            // The target failed it.
        }

        self::assertSame(['GET /Ad7Pq2Lm9Xc/api/v2/panel/info/'], $this->panelHttp()->calls(), 'no create, no look for one, nothing deleted');
        self::assertSame(0, MigrationLeftover::query()->count(), 'nothing left on the target to delete by its name');
        self::assertSame($source->id, $subscription->refresh()->server_id);
    }

    /**
     * A server delivering configs («تحویل سرویس» «کانفیگ»): a running service's configs are what the user API under the
     * server's «آدرس اشتراک» gives the user itself — its UUID the key, never the admin's —, its config rows alone, kept
     * on its row.
     */
    public function testAServiceOnAServerDeliveringConfigsGetsWhatTheUserApiGivesTheUser(): void
    {
        $uuid = 'b1f0c3d2-5e6f-4a7b-8c9d-0e1f2a3b4c5d';
        $server = $this->panelServer('HD', ['driver' => 'hiddify', 'base_url' => 'https://hd.example/Ad7Pq2Lm9Xc', 'api_token' => self::KEY, 'serves_subscriptions' => true, 'meta' => ['subscription_url' => 'https://sub.example.com/Us3rP4th', 'delivery' => 'configs']]);
        $subscription = $this->subscription($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720]), $server, 'amir_1');
        $configs = ["vless://{$uuid}@hd.example:443?security=reality&type=tcp#amir_1%20vless", "trojan://{$uuid}@cdn.example:443?security=tls&type=ws#amir_1%20trojan"];
        $this->panelHttp()->raw(self::answer([self::user($uuid, [])]), self::answer([
            ['name' => 'Auto', 'domain' => 'ALL', 'link' => "https://sub.example.com/Us3rP4th/{$uuid}/auto/#amir_1", 'protocol' => '', 'transport' => '', 'security' => '', 'type' => '', 'category' => 'subscription'],
            ['name' => 'vless', 'domain' => 'direct', 'link' => $configs[0], 'protocol' => 'vless', 'transport' => 'tcp', 'security' => 'reality', 'type' => 'hd.example', 'category' => 'config'],
            ['name' => 'trojan', 'domain' => 'cdn', 'link' => $configs[1], 'protocol' => 'trojan', 'transport' => 'WS', 'security' => 'tls', 'type' => 'cdn.example', 'category' => 'config'],
        ]));

        self::assertSame($configs, $this->service(ServiceConfigs::class)->refresh($subscription));
        self::assertSame($configs, $subscription->refresh()->configs, 'kept on the service');
        self::assertSame(['GET ' . self::ADMIN . '/user/', 'GET /Us3rP4th/api/v2/user/all-configs/'], $this->panelHttp()->calls());
        $asked = $this->panelHttp()->request(1);
        self::assertSame(['sub.example.com', $uuid, 'Amo-Connector/' . Application::VERSION], [$asked->getUri()->getHost(), $asked->getHeaderLine('Hiddify-API-Key'), $asked->getHeaderLine('User-Agent')], 'where its links start, as the user itself');
    }

    /**
     * The configs' read timing out where the links start leaves the server alone for a while, as any timeout does: the
     * customer's look keeps the configs kept, and the next look waits for nothing — the panel is not asked.
     */
    public function testAConfigsReadThatTimesOutLeavesTheServerAloneSoTheNextLookAsksNothing(): void
    {
        $uuid = 'b1f0c3d2-5e6f-4a7b-8c9d-0e1f2a3b4c5d';
        $server = $this->panelServer('HD', ['driver' => 'hiddify', 'base_url' => 'https://hd.example/Ad7Pq2Lm9Xc', 'api_token' => self::KEY, 'serves_subscriptions' => true, 'meta' => ['subscription_url' => 'https://sub.example.com/Us3rP4th', 'delivery' => 'configs']]);
        $kept = ["vless://{$uuid}@hd.example:443?security=reality&type=tcp#amir_1%20vless"];
        $subscription = $this->subscription($this->customer(['username' => 'amir', 'telegram_id' => 4242]), $this->plan(['traffic_gb' => 30, 'duration_hours' => 720]), $server, 'amir_1', ['configs' => $kept]);
        // The look's read of the client by its name, then by the UUID it found; the configs' read times out.
        $this->panelHttp()->raw(self::answer([self::user($uuid, [])]), self::answer(self::user($uuid, [])));
        $this->panelHttp()->refuse(new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received', new Request('GET', 'x')));
        $provisioning = $this->service(ProvisioningService::class);

        self::assertNotNull($provisioning->look($subscription), 'the client read by the admin API');
        self::assertSame($kept, $subscription->refresh()->configs, 'the configs kept stay');
        self::assertTrue($server->refresh()->isBackingOff(), 'left alone for a while');
        self::assertStringContainsString('«آدرس اشتراک»', (string) $server->last_error, 'what to check there');
        $asked = $this->panelHttp()->calls();
        self::assertSame('GET /Us3rP4th/api/v2/user/all-configs/', end($asked));

        try {
            $provisioning->look($subscription->refresh());
            self::fail('read though the server is left alone');
        } catch (ServiceNotReadException) {
            // Told at once.
        }
        self::assertSame($asked, $this->panelHttp()->calls(), 'the next look asks nothing');
    }

    /** A sale whose first read (`$call`) times out, a user made by hand under the shop's name ready to be listed. */
    private function saleWhoseReadBeforeTheCreateTimesOut(?string $prefix, string $call): void
    {
        $server = $this->panelServer('HD', ['driver' => 'hiddify', 'base_url' => 'https://hd.example/Ad7Pq2Lm9Xc', 'api_token' => self::KEY, 'serves_subscriptions' => true, 'meta' => $prefix === null ? [] : ['subscription_url' => $prefix]]);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $this->panelHttp()->refuse(new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received', new Request('GET', 'x')));
        $this->panelHttp()->raw(self::answer([self::user('c2d1f4a5-1234-4abc-8def-0123456789ab', ['id' => 3, 'comment' => 'made by hand', 'telegram_id' => null])]));

        $logs = $this->logs();
        $this->service(WalletService::class)->credit($customer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($customer, $plan, $server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame(OrderStatus::Failed, $order->refresh()->status, 'not delivered');
        self::assertSame([$call], $this->panelHttp()->calls(), 'no create, no look for one, nothing deleted');
        self::assertFalse(Subscription::query()->where('subscription_url', 'like', '%c2d1f4a5-1234-4abc-8def-0123456789ab%')->exists(), 'the hand-made user given to no one');
        self::assertFalse($logs->hasWarningThatContains('did not say whether it made client'), 'nothing left to delete by hand: no create was sent');
    }

    /**
     * What Hiddify answers with: the user it stored, at the UUID the request it answers sent — in its body (minted in the
     * call, unknown beforehand), else in its path —, under the name it was sent.
     */
    private function echoed(): Response
    {
        $done = false;

        return new Response(200, ['Content-Type' => 'application/json'], new PumpStream(function () use (&$done): string|false {
            if ($done) {
                return false;
            }
            $done = true;
            $index = count($this->panelHttp()->history) - 1;
            $sent = $this->panelHttp()->params($index);
            $uuid = is_string($sent['uuid'] ?? null)
                ? $sent['uuid']
                : (preg_match('#/user/([0-9a-f-]{36})/$#', $this->panelHttp()->request($index)->getUri()->getPath(), $match) === 1 ? $match[1] : '');

            return (string) json_encode(self::user($uuid, ['name' => $sent['name'] ?? 'amir_1']));
        }));
    }

    /**
     * A user as Hiddify answers one: amir_1, 30 GiB, its month waiting for the first connection.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function user(string $uuid, array $overrides): array
    {
        return $overrides + [
            'id' => 1,
            'uuid' => $uuid,
            'name' => 'amir_1',
            'usage_limit_GB' => 30.0,
            'package_days' => 30,
            'mode' => 'no_reset',
            'start_date' => null,
            'current_usage_GB' => 0.0,
            'last_online' => '0001-01-01 00:00:00',
            'comment' => '4242 | amir',
            'telegram_id' => 4242,
            'enable' => true,
            'is_active' => true,
        ];
    }

    /**
     * A Hiddify server's form, with an admin's UUID, as the screen sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = []): array
    {
        return $overrides + ['driver' => 'hiddify', 'name' => 'HD', 'base_url' => 'https://hd.example/Ad7Pq2Lm9Xc', 'auth_mode' => 'token', 'api_token' => self::KEY, 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }

    /** What the fake panel answers: JSON, as every answer of Hiddify's API is. */
    private static function answer(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

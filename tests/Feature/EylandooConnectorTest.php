<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Subscriptions\Enums\ClaimRefusal;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ServiceClaimRefusedException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceClaims;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\HttpTestCase;
use Tests\Support\PanelFailures;

/**
 * An Eylandoo panel through the generic code, against a fake of its API: added and checked on the servers screen with an
 * API key, sold through a plan's protocols, WireGuards and sing-box inbounds, renewed, switched, given a new link, synced,
 * claimed and deleted — and where the panel does otherwise than it was told, a sale or a renewal that says so. Nothing
 * outside the connector knows which panel it is.
 */
final class EylandooConnectorTest extends HttpTestCase
{
    private const KEY = 'y0ur_s3cur3_ap1_k3y_h3r3';
    private const ADDRESS = 'https://eylan.example:5000';
    private const TOKEN = '9f2c7be1a04d4c6f';
    private const NEW_TOKEN = '0a1b2c3d4e5f6071';
    private const UUID = 'ba85c0cb-1529-4325-9da8-c0e229e6af5a';
    private const CONFIG = 'vless://' . self::UUID . '@eylan.example:20001?type=tcp&security=reality#amir_1-Reality%20Main';
    private const GIB = 1024 ** 3;

    private const STATS = 'GET /api/v1/users/stats';
    private const CREATE = 'POST /api/v1/users';
    private const USER = '/api/v1/users/amir_1';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 12:00:00');
        $this->loginAsAdmin();
    }

    // --- the servers screen ---------------------------------------------------------------------------------------

    public function testAddingAServerChecksItsKeyAndStoresWhatTheKeyMayGive(): void
    {
        $this->panelHttp()->raw(self::stats(), self::answer(['users' => [self::row()]]), self::user(), self::sub(), self::stats());

        $response = $this->postJson('/api/admin/servers', self::form(['base_url' => self::ADDRESS . '/', 'panel_timezone' => 'UTC']));
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode(), (string) json_encode($data));
        self::assertSame('Eylandoo', $data['server']['driver_label']);
        self::assertTrue($data['probe']['ok']);
        self::assertNull($data['probe']['status'], 'the panel tells no vitals');
        self::assertTrue($data['server']['serves_subscriptions']);
        self::assertSame([self::STATS, 'GET /api/v1/users/list_all', 'GET ' . self::USER, 'GET ' . self::USER . '/sub', self::STATS], $this->panelHttp()->calls());
        self::assertSame(self::KEY, $this->panelHttp()->request(0)->getHeaderLine('X-API-KEY'));

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertNotSame(self::KEY, $server->getRawOriginal('api_token'), 'stored encrypted');
        self::assertSame('UTC', $server->meta['panel_timezone'] ?? null);
        $inbounds = $server->inbounds()->oldest('id')->get();
        self::assertSame(['openvpn', 'l2tp', 'cisco', 'wg:1', 'wg:2', 'sb:4'], $inbounds->pluck('remote_key')->all());
        self::assertSame(['OpenVPN', 'L2TP', 'Cisco', 'WireGuard Default', 'Fast WG', 'Reality Main'], $inbounds->pluck('remark')->all());
        self::assertSame([null, null, null, 51821, 6556, 20001], $inbounds->pluck('port')->all());
    }

    public function testTheFormRefusesAPathALoginAndAnUnknownClockBeforeThePanelIsAsked(): void
    {
        foreach ([
            'base_url' => [['base_url' => self::ADDRESS . '/my_panel'], true],
            'auth_mode' => [['auth_mode' => 'password'], false],
            'api_token' => [['api_token' => 'short'], true],
            'panel_timezone' => [['panel_timezone' => 'Europe/Paris'], false],
        ] as $field => [$with, $described]) {
            // A way in and a clock the API's description does not list are sent as another client might.
            $response = ($described ? $this : $this->unchecked())->postJson('/api/admin/servers/test', self::form($with));

            self::assertSame(422, $response->getStatusCode(), $field);
            self::assertArrayHasKey($field, $this->decode($response)['errors'], $field);
        }
        self::assertSame([], $this->panelHttp()->calls());
    }

    public function testTheCheckRefusesAKeyNotTakenAnOldPanelAndAnotherSite(): void
    {
        foreach ([
            'a key not taken' => [self::refusal('Invalid or inactive API key', 401), 'API Keys'],
            'a panel that takes "stats" for a user' => [self::gone(), 'به‌روز'],
            'a panel that does not say what a key may give' => [self::answer(['total_users' => 3]), 'به‌روز'],
            'a release that says no end of a user' => [[self::stats(), self::answer(['users' => [self::row()]]), self::answer(array_diff_key(self::row(), ['expiry_date_actual_iso' => true]))], 'به‌روز'],
            'its sign-in page, or another site\'s' => [new Response(200, ['Content-Type' => 'text/html'], '<title>Login</title>'), 'آدرس پنل'],
        ] as $case => [$answer, $says]) {
            $this->panelHttp()->reset();
            $answers = is_array($answer) ? $answer : [$answer];
            $this->panelHttp()->raw(...$answers);

            $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

            self::assertFalse($probe['ok'], $case);
            self::assertStringContainsString($says, $probe['error'], $case);
            self::assertCount(count($answers), $this->panelHttp()->calls(), "{$case}: nothing asked after it");
        }
        self::assertSame(0, Server::query()->count());
    }

    // --- a sale ---------------------------------------------------------------------------------------------------

    /** The plan's inbounds of every kind, its devices and quota, and thirty-six hours as the two whole days the panel keeps. */
    public function testASaleMakesAUserOnThePlansInboundsWaitingForItsFirstConnectionAndASyncLearnsTheRest(): void
    {
        $server = $this->eylandooServer(['wg:1', 'wg:2', 'sb:4']);
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 36, 'ip_limit' => 2], $server);
        $made = self::waiting(['pending_activation_days' => 2, 'max_clients' => 2]);
        $this->panelHttp()->raw(self::stats(), self::made(), self::user($made), self::sub());

        $order = $this->buy($this->amir(), $plan, $server);

        self::assertSame([self::STATS, self::CREATE, 'GET ' . self::USER, 'GET ' . self::USER . '/sub'], $this->panelHttp()->calls());
        self::assertEquals([
            'username' => 'amir_1', 'max_clients' => 2, 'data_limit' => 30, 'data_limit_unit' => 'GB',
            'activation_type' => 'flexible_days', 'pending_activation_days' => 2, 'nodes' => [1, 4],
            'enable_openvpn' => true, 'enable_l2tp' => false, 'enable_cisco' => false, 'enable_wg1' => true,
            'wg_instances' => ['wg2'], 'enable_singbox' => true, 'singbox_inbounds' => ['reality-main'], 'notes' => '4242 | amir',
        ], $this->panelHttp()->params(1));

        $service = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        self::assertSame(['amir_1', self::linkOf(), 2], [$service->remote_name, $service->subscription_url, (int) $service->ip_limit]);
        self::assertNull($service->expires_at, 'the clock waits for the first connection');

        // The customer connected at half past four, Tehran's clock. The list gives no link: the service keeps its own.
        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::answer(['main_admin_users' => [self::row(['first_connection_at_iso' => '2026-12-28T16:30:00', 'expiry_date_actual_iso' => '2026-12-30T16:30:00', 'upload_bytes' => self::GIB, 'download_bytes' => 4 * self::GIB, 'total_traffic_bytes' => 5 * self::GIB] + $made)], 'sub_admins' => []]));
        $this->service(ProvisioningService::class)->syncServer($server->refresh());

        self::assertSame(['GET /api/v1/users/list_all'], $this->panelHttp()->calls());
        $service->refresh();
        self::assertSame(['2026-12-30 13:00:00', 5 * self::GIB, self::linkOf()], [$service->expires_at?->format('Y-m-d H:i:s'), $service->usedBytes(), $service->subscription_url]);
    }

    /** No devices is a hundred there and none here; no traffic limit and no end are said by leaving them out. */
    public function testAPlanWithoutLimitsIsSoldAndSyncedWithoutThem(): void
    {
        $server = $this->eylandooServer();
        $plan = $this->plan(['traffic_gb' => 0, 'duration_hours' => 0, 'ip_limit' => 0], $server);
        $made = ['data_limit' => null, 'max_clients' => 100];
        $this->panelHttp()->raw(self::stats(), self::made(), self::user($made), self::sub());

        $service = $this->buy($this->amir(), $plan, $server)->refresh()->subscription()->sole();

        $sent = $this->panelHttp()->params(1);
        self::assertSame(100, $sent['max_clients']);
        self::assertArrayNotHasKey('data_limit', $sent);
        self::assertArrayNotHasKey('expiry_date_str', $sent);

        $this->panelHttp()->raw(self::answer(['users' => [self::row(['total_traffic_bytes' => 700] + $made)]]));
        $this->service(ProvisioningService::class)->syncServer($server->refresh());
        $service->refresh();
        self::assertSame([0, 0, null, 700, SubscriptionStatus::Active], [(int) $service->traffic_limit_bytes, (int) $service->ip_limit, $service->expires_at, $service->usedBytes(), $service->status]);
    }

    /** A list that does not say its users' ends is no reading of them: each service is asked for on its own. */
    public function testAPanelWhoseListSaysTooLittleIsSyncedServiceByService(): void
    {
        $server = $this->eylandooServer();
        $service = $this->sold($server);
        $this->panelHttp()->raw(
            self::answer(['users' => [['username' => 'amir_1', 'data_limit' => 30, 'download_bytes' => 10240, 'is_active' => true]]]),
            self::user(self::dated(['total_traffic_bytes' => self::GIB])),
            self::sub(),
        );

        $this->service(ProvisioningService::class)->syncServer($server);

        self::assertSame(['GET /api/v1/users/list_all', 'GET ' . self::USER, 'GET ' . self::USER . '/sub'], $this->panelHttp()->calls());
        self::assertSame([self::GIB, SubscriptionStatus::Active], [$service->refresh()->usedBytes(), $service->status]);
    }

    /** The panel does not page its list: past what this host reads, its services are read all the same. */
    public function testAPanelWhoseListIsTooLargeIsSyncedServiceByService(): void
    {
        $server = $this->eylandooServer();
        $service = $this->sold($server);
        $this->panelHttp()->raw(new Response(200, ['Content-Length' => (string) (PanelHttp::ANSWER_MOST + 1)], '{}'), self::user(self::dated(['total_traffic_bytes' => self::GIB])), self::sub());

        $this->service(ProvisioningService::class)->syncServer($server);

        self::assertSame(['GET /api/v1/users/list_all', 'GET ' . self::USER, 'GET ' . self::USER . '/sub'], $this->panelHttp()->calls());
        self::assertSame(self::GIB, $service->refresh()->usedBytes());
    }

    /** "Deleted" is final: an answer in unknown words beside a list that was not understood does not say it. */
    public function testAServiceIsNotDeletedOnAListThatWasNotUnderstood(): void
    {
        $server = $this->eylandooServer();
        $service = $this->sold($server);
        $this->panelHttp()->raw(self::refusal('No such account', 404), self::answer(['users' => [['name' => 'amir_1', 'data_limit' => 30]]]));

        try {
            $this->service(ProvisioningService::class)->inspect($service);
            self::fail('read a list that says nobody\'s name');
        } catch (UnexpectedResponseException) {
        }
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);
    }

    public function testAWaitingServiceWhoseDaysTheAnswerLeavesOutKeepsItsTerm(): void
    {
        $server = $this->eylandooServer();
        $service = $this->sold($server, ['expires_at' => null, 'starts_at' => null]);
        $this->panelHttp()->raw(self::answer(array_diff_key(self::row(self::waiting()), ['pending_activation_days' => 1])));

        try {
            $this->service(ProvisioningService::class)->inspect($service);
            self::fail('read a term whose days are not said');
        } catch (UnexpectedResponseException) {
        }
        self::assertSame(720, (int) $service->refresh()->duration_hours);
    }

    /** To a reseller's key a name taken is a success under another name: that user goes, and the next name is tried. */
    public function testANameTakenUnderAResellersKeyLeavesNoStrayUserAndGivesWayToTheNext(): void
    {
        $server = $this->eylandooServer();
        $this->panelHttp()->raw(self::stats(), self::made('amir_1482'), self::done(), self::stats(), self::made('amir_2'), self::user(self::waiting(['username' => 'amir_2'])), self::sub(name: 'amir_2'));

        $order = $this->buy($this->amir(), $this->month($server), $server);

        self::assertSame([self::STATS, self::CREATE, 'DELETE /api/v1/users/amir_1482', self::STATS, self::CREATE, 'GET /api/v1/users/amir_2', 'GET /api/v1/users/amir_2/sub'], $this->panelHttp()->calls());
        self::assertSame(['amir_2', self::linkOf(name: 'amir_2')], [$order->refresh()->subscription()->sole()->remote_name, $order->subscription()->sole()->subscription_url]);
    }

    /** The other user could not be deleted: the sale stops there, and the order says which one to look for. */
    public function testAStrayUserThatStaysFailsTheSaleAndIsNamed(): void
    {
        $server = $this->eylandooServer();
        $this->panelHttp()->raw(self::stats(), self::made('amir_1482'), self::refusal('No.', 500), self::gone());

        $order = $this->order($server);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertStringContainsString('amir_1482', (string) $order->diagnosis, 'to the owner');
        self::assertStringNotContainsString('amir_1482', (string) $order->notes, 'and to nobody else');
        self::assertSame([self::STATS, self::CREATE, 'DELETE /api/v1/users/amir_1482', 'GET ' . self::USER], $this->panelHttp()->calls());
    }

    /** The main admin's key is refused a name taken in words that are not known: the shop looks, finds it, and goes on. */
    public function testANameRefusedToTheMainAdminsKeyIsLookedForAndGivesWayToTheNext(): void
    {
        $server = $this->eylandooServer();
        $this->panelHttp()->raw(self::stats(), self::refusal('This name is in use.', 400), self::user(), self::sub(), self::stats(), self::made('amir_2'), self::user(self::waiting(['username' => 'amir_2'])), self::sub(name: 'amir_2'));

        $order = $this->buy($this->amir(), $this->month($server), $server);

        self::assertSame('amir_2', $order->refresh()->subscription()->sole()->remote_name);
    }

    /** A reseller out of credit, or at its cap: no name's fault, so one try, and support is left with the order. */
    public function testASaleThePanelRefusesFailsOnceAndTriesNoOtherName(): void
    {
        $server = $this->eylandooServer();
        $this->panelHttp()->raw(self::stats(), self::refusal('Insufficient wallet balance', 400), self::gone());

        self::assertSame(OrderStatus::Failed, $this->order($server)->status);
        self::assertSame([self::STATS, self::CREATE, 'GET ' . self::USER], $this->panelHttp()->calls());
        self::assertSame(0, Subscription::query()->count());
    }

    public function testASaleThePanelMadeOtherwiseIsTakenBackAndFails(): void
    {
        foreach (['fewer days' => ['sara', ['pending_activation_days' => 10]], 'less traffic' => ['reza', ['data_limit' => 10]], 'a protocol withheld' => ['mina', ['enable_openvpn' => false]]] as $case => [$username, $with]) {
            $server = $this->eylandooServer();
            $customer = $this->customer(['username' => $username, 'telegram_id' => null]);
            $user = "/api/v1/users/{$username}_1";
            $this->panelHttp()->reset();
            $this->panelHttp()->raw(self::stats(), self::made("{$username}_1"), self::user(self::waiting(['username' => "{$username}_1"] + $with)), self::done(), self::gone());

            self::assertSame(OrderStatus::Failed, $this->order($server, $customer)->status, $case);
            self::assertSame([self::STATS, self::CREATE, "GET {$user}", "DELETE {$user}", "GET {$user}"], $this->panelHttp()->calls(), "{$case}: the name was not the trouble, so no other is tried");
            self::assertSame(0, Subscription::query()->count(), $case);
        }
    }

    public function testASaleWhoseCreateGotNoAnswerKeepsTheUserThePanelMade(): void
    {
        $server = $this->eylandooServer();
        $this->panelHttp()->raw(self::stats());
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(self::user(self::waiting()), self::sub());

        $service = $this->buy($this->amir(), $this->month($server), $server)->refresh()->subscription()->sole();

        self::assertSame([self::STATS, self::CREATE, 'GET ' . self::USER, 'GET ' . self::USER . '/sub'], $this->panelHttp()->calls(), 'looked for, never made again');
        self::assertSame(['amir_1', self::linkOf()], [$service->remote_name, $service->subscription_url]);
    }

    /**
     * 1.23 GB is no whole hundredth of a MB, so the panel keeps a little more than was sent: it is the sale's client all
     * the same, found at once or, where the panel stayed silent, by «تلاش دوباره».
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testASaleOfAnOddTrafficWhoseCreateGotNoAnswerMakesOneUser(bool $silent): void
    {
        $server = $this->eylandooServer();
        $plan = $this->plan(['traffic_gb' => 1.23, 'duration_hours' => 720], $server);
        $made = self::user(self::waiting(['data_limit' => 1259.53, 'data_limit_unit' => 'MB']));
        $lost = PanelFailures::curl(PanelFailures::TIMEOUT);
        $this->panelHttp()->raw(self::stats());
        $this->panelHttp()->refuse($lost);
        if ($silent) {
            $this->panelHttp()->refuse($lost);
        }
        $this->panelHttp()->raw($made, self::sub());

        $order = $this->order($server, plan: $plan);
        if ($silent) {
            self::assertSame(OrderStatus::Failed, $order->status);
            Carbon::setTestNow(now()->addMinutes(30));
            $this->service(OrderActions::class)->retry($order);
        }

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->diagnosis);
        self::assertSame(1259.53, $this->panelHttp()->params(1)['data_limit']);
        self::assertCount(1, array_filter($this->panelHttp()->calls(), static fn(string $call): bool => $call === self::CREATE), 'made once');
        self::assertSame(['amir_1', self::linkOf()], [$order->subscription()->sole()->remote_name, $order->subscription()->sole()->subscription_url]);
    }

    /** More than 99 devices is no limit on this panel: sold as one, never refused after the customer paid. */
    public function testAPlanOfAHundredAndFiftyDevicesIsSoldWithoutALimit(): void
    {
        $server = $this->eylandooServer();
        $this->panelHttp()->raw(self::stats(), self::made(), self::user(self::waiting(['max_clients' => 100])), self::sub());

        $order = $this->order($server, plan: $this->many($server));

        self::assertSame(OrderStatus::Fulfilled, $order->status, (string) $order->diagnosis);
        self::assertSame(100, $this->panelHttp()->params(1)['max_clients']);
    }

    // --- a renewal ------------------------------------------------------------------------------------------------

    /** The new plan's devices wait for the period's end: its traffic is emptied once then, and the period begins. */
    public function testAPeriodOfAHundredAndFiftyDevicesBeginsOnce(): void
    {
        $server = $this->eylandooServer();
        $service = $this->sold($server);
        $before = self::dated(['total_traffic_bytes' => self::GIB]);
        $renewed = ['expiry_date_actual_iso' => '2027-02-05T00:00:00', 'data_limit' => 60] + $before;
        $this->panelHttp()->raw(self::user($before), self::sub(), self::user($before), self::done(), self::user($renewed));
        self::assertSame(OrderStatus::Fulfilled, $this->renewal($service, $this->many($server))->status);
        self::assertNotNull($service->refresh()->period_ends_at);

        Carbon::setTestNow('2027-01-06 12:00:00');
        $used = ['total_traffic_bytes' => 20 * self::GIB] + $renewed;
        $empty = ['total_traffic_bytes' => 0] + $renewed;
        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::user($used), self::sub(), self::user($used), self::done(), self::user($empty), self::user($empty), self::done(), self::user(['data_limit' => 30, 'max_clients' => 100] + $empty));
        $this->service(ProvisioningService::class)->startNextPeriod($service);

        $calls = $this->panelHttp()->calls();
        self::assertNull($service->refresh()->period_ends_at, 'begun');
        self::assertSame(['POST ' . self::USER . '/reset_traffic', 'PUT ' . self::USER], array_values(array_filter($calls, static fn(string $call): bool => !str_starts_with($call, 'GET '))));
        self::assertSame(100, $this->panelHttp()->params((int) array_search('PUT ' . self::USER, $calls, true))['max_clients']);

        $this->service(ProvisioningService::class)->startNextPeriod($service);
        self::assertSame($calls, $this->panelHttp()->calls(), 'the next run has nothing to do');
    }

    /** Out of traffic with time left, its traffic started afresh by a plan of more devices than the panel limits. */
    public function testATrafficResetOntoAHundredAndFiftyDevicesIsGiven(): void
    {
        $server = $this->eylandooServer();
        $service = $this->sold($server, ['download_bytes' => 30 * self::GIB]);
        $out = self::dated(['total_traffic_bytes' => 30 * self::GIB, 'is_active' => false, 'is_data_limited' => true]);
        $empty = self::dated();
        $this->panelHttp()->raw(self::user($out), self::sub(), self::user($out), self::done(), self::user($empty), self::user($empty), self::done(), self::user(self::dated(['expiry_date_actual_iso' => '2027-02-05T00:00:00', 'max_clients' => 100])));

        $order = $this->renewal($service, $this->many($server), RenewalMethod::ResetTraffic);

        self::assertSame(OrderStatus::Fulfilled, $order->status, (string) $order->diagnosis);
        self::assertSame(100, $this->panelHttp()->params(6)['max_clients']);
        self::assertSame(0, $service->refresh()->usedBytes());
    }

    /** The panel took the renewal and its answer was lost: "no limit" there is the plan's 150 devices, so it is given once. */
    public function testALostRenewalOfAHundredAndFiftyDevicesIsGivenOnce(): void
    {
        $server = $this->eylandooServer();
        $service = $this->sold($server, ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDay(), 'ended_at' => now()->subDay()]);
        $ended = self::waiting(['is_active' => false, 'is_expired' => true, 'first_connection_at_iso' => '2026-11-27T15:30:00', 'expiry_date_actual_iso' => '2026-12-27T15:30:00', 'total_traffic_bytes' => 9 * self::GIB]);
        $reset = self::user(['total_traffic_bytes' => 0] + $ended);
        $this->panelHttp()->raw(self::user($ended), self::sub(), self::user($ended), self::done(), $reset, $reset);
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(self::user(self::waiting(['max_clients' => 100])), self::sub());

        $order = $this->renewal($service, $this->many($server));

        self::assertSame(OrderStatus::Fulfilled, $order->status, (string) $order->diagnosis);
        self::assertCount(1, array_filter($this->panelHttp()->calls(), static fn(string $call): bool => str_starts_with($call, 'PUT ')));
    }

    /** The panel took a renewal of 1.23 GB and its answer was lost: it is given once, whether seen at once or on the retry. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testARenewalOfAnOddTrafficWhoseAnswerWasLostIsGivenOnce(bool $silent): void
    {
        $server = $this->eylandooServer();
        $service = $this->subscription($this->amir(), $this->plan(['traffic_gb' => 1.23, 'duration_hours' => 720], $server), $server, 'amir_1', ['starts_at' => now()->subDays(22), 'expires_at' => Carbon::parse('2027-01-05 20:30:00'), 'subscription_url' => self::linkOf()]);
        $user = self::user(self::dated(['data_limit' => 1259.53, 'data_limit_unit' => 'MB']));
        $after = self::user(['expiry_date_actual_iso' => '2027-02-05T00:00:00', 'data_limit' => 2519.06, 'data_limit_unit' => 'MB']);
        $lost = PanelFailures::curl(PanelFailures::TIMEOUT);
        $this->panelHttp()->raw($user, self::sub(), $user);
        $this->panelHttp()->refuse($lost);
        if ($silent) {
            $this->panelHttp()->refuse($lost);
        }
        $this->panelHttp()->raw($after, self::sub());

        $order = $this->renewal($service);
        if ($silent) {
            self::assertSame(OrderStatus::Failed, $order->status);
            Carbon::setTestNow(now()->addMinutes(30));
            $this->service(OrderActions::class)->retry($order);
        }

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->diagnosis);
        $puts = array_values(array_filter(array_keys($this->panelHttp()->calls()), fn(int $i): bool => str_starts_with($this->panelHttp()->calls()[$i], 'PUT ')));
        self::assertCount(1, $puts, 'given once');
        self::assertSame([2519.06, '2027-02-05'], [$this->panelHttp()->params($puts[0])['data_limit'], $this->panelHttp()->params($puts[0])['expiry_date_str']]);
        self::assertSame('2027-02-04 20:30:00', $service->refresh()->expires_at?->format('Y-m-d H:i:s'));
    }

    public function testARenewalOfARunningServiceAddsItsTermToTheEndThePanelHas(): void
    {
        $server = $this->eylandooServer();
        $service = $this->sold($server);
        // The panel's end is the sixth's midnight in Tehran; thirty days on is one too.
        $user = self::dated(['total_traffic_bytes' => self::GIB]);
        $after = ['expiry_date_actual_iso' => '2027-02-05T00:00:00', 'data_limit' => 60] + $user;
        $this->panelHttp()->raw(self::user($user), self::sub(), self::user($user), self::done(), self::user($after));

        $this->renew($service);

        self::assertSame(['GET ' . self::USER, 'GET ' . self::USER . '/sub', 'GET ' . self::USER, 'PUT ' . self::USER, 'GET ' . self::USER], $this->panelHttp()->calls());
        $sent = $this->panelHttp()->params(3);
        self::assertSame(['fixed_date', '2027-02-05', 60], [$sent['activation_type'], $sent['expiry_date_str'], $sent['data_limit']]);
        self::assertArrayNotHasKey('is_disabled', $sent, 'on already');
        self::assertArrayNotHasKey('enable_openvpn', $sent, 'its protocols stay');
        self::assertSame(['2027-02-04 20:30:00', self::linkOf(), SubscriptionStatus::Active], [$service->expires_at?->format('Y-m-d H:i:s'), $service->subscription_url, $service->status], 'whole days, and the link it had');
    }

    /** An ended service waits for its next connection: the panel's count is started over, or the old end would stand. */
    public function testARenewalOfAnEndedServiceStartsThePanelsCountOver(): void
    {
        $server = $this->eylandooServer();
        $service = $this->sold($server, ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDay(), 'ended_at' => now()->subDay()]);
        $ended = self::waiting(['is_active' => false, 'is_expired' => true, 'first_connection_at_iso' => '2026-11-27T15:30:00', 'expiry_date_actual_iso' => '2026-12-27T15:30:00', 'total_traffic_bytes' => 9 * self::GIB]);
        $reset = ['total_traffic_bytes' => 0] + $ended;
        $this->panelHttp()->raw(
            self::user($ended), // the service read as it is
            self::sub(),
            self::user($ended), // its counters emptied, and seen to be
            self::done(),
            self::user($reset),
            self::user($reset), // and its new term
            self::done(),
            self::user(self::waiting()),
        );

        $this->renew($service);

        self::assertSame(['GET ' . self::USER, 'GET ' . self::USER . '/sub', 'GET ' . self::USER, 'POST ' . self::USER . '/reset_traffic', 'GET ' . self::USER, 'GET ' . self::USER, 'PUT ' . self::USER, 'GET ' . self::USER], $this->panelHttp()->calls());
        $sent = $this->panelHttp()->params(6);
        self::assertSame(['flexible_days', 30, true, 30, 'GB'], [$sent['activation_type'], $sent['pending_activation_days'], $sent['reset_activation'], $sent['data_limit'], $sent['data_limit_unit']]);
        self::assertSame([SubscriptionStatus::Active, null, 0], [$service->status, $service->expires_at, $service->usedBytes()]);
    }

    /** Forty-five of fifty gigabytes used, the time over, one day bought: a day more, and the five gigabytes left. */
    public function testADayBoughtAfterTheEndGivesNoTrafficBack(): void
    {
        $this->extrasOnSale();
        $server = $this->eylandooServer();
        $service = $this->sold($server, ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDay(), 'ended_at' => now()->subDay(), 'traffic_limit_bytes' => 50 * self::GIB, 'download_bytes' => 45 * self::GIB]);
        $ended = self::waiting(['is_active' => false, 'is_expired' => true, 'data_limit' => 50, 'first_connection_at_iso' => '2026-11-27T15:30:00', 'expiry_date_actual_iso' => '2026-12-27T15:30:00', 'total_traffic_bytes' => 45 * self::GIB]);
        $this->panelHttp()->raw(self::user($ended), self::sub(), self::user($ended), self::done(), self::user(['is_active' => true, 'is_expired' => false, 'activation_type' => 'fixed_date', 'expiry_date_actual_iso' => '2026-12-30T00:00:00'] + $ended));

        $this->service(WalletService::class)->credit($this->amir(), '1000', 'test');
        self::assertSame(OrderStatus::Fulfilled, $this->buyExtra($service, ExtraKind::Time, 1)->order()->status);

        self::assertSame(['GET ' . self::USER, 'GET ' . self::USER . '/sub', 'GET ' . self::USER, 'PUT ' . self::USER, 'GET ' . self::USER], $this->panelHttp()->calls(), 'no traffic reset');
        $sent = $this->panelHttp()->params(3);
        self::assertArrayNotHasKey('reset_activation', $sent, 'which empties the traffic too');
        self::assertSame(['fixed_date', '2026-12-30', 50], [$sent['activation_type'], $sent['expiry_date_str'], $sent['data_limit']]);
        self::assertFalse($sent['is_disabled'], 'bought back on');
        $service->refresh();
        self::assertSame([SubscriptionStatus::Active, 45 * self::GIB, '2026-12-29 20:30:00'], [$service->status, $service->usedBytes(), $service->expires_at?->format('Y-m-d H:i:s')]);
    }

    /** A service with a quota and no end, renewed on a month's plan: its term starts, and the traffic used stays used. */
    public function testATimedRenewalOfAServiceWithoutAnEndGivesNoTrafficBack(): void
    {
        $server = $this->eylandooServer();
        $service = $this->sold($server, ['expires_at' => null, 'duration_hours' => 0, 'traffic_limit_bytes' => 50 * self::GIB, 'download_bytes' => 20 * self::GIB]);
        $user = ['data_limit' => 50, 'first_connection_at_iso' => '2026-11-27T15:30:00', 'total_traffic_bytes' => 20 * self::GIB];
        $after = self::user(['data_limit' => 80, 'expiry_date_actual_iso' => '2027-01-28T00:00:00'] + $user);
        $this->panelHttp()->raw(self::user($user), self::sub(), self::user($user), self::done(), $after);

        $this->renew($service);

        self::assertSame(['GET ' . self::USER, 'GET ' . self::USER . '/sub', 'GET ' . self::USER, 'PUT ' . self::USER, 'GET ' . self::USER], $this->panelHttp()->calls(), 'no traffic reset');
        $sent = $this->panelHttp()->params(3);
        self::assertArrayNotHasKey('reset_activation', $sent);
        self::assertSame(['fixed_date', '2027-01-28', 80], [$sent['activation_type'], $sent['expiry_date_str'], $sent['data_limit']]);
        self::assertSame([20 * self::GIB, '2027-01-27 20:30:00'], [$service->usedBytes(), $service->expires_at?->format('Y-m-d H:i:s')]);
    }

    /** The panel took the renewal and kept another end: the money is not counted as delivered, and the failure is told. */
    public function testARenewalThePanelKeptOtherwiseIsNotRecordedAsDone(): void
    {
        $server = $this->eylandooServer();
        $service = $this->sold($server);
        $user = self::dated();
        $half = self::user(['data_limit' => 60] + $user);
        $this->panelHttp()->raw(self::user($user), self::sub(), self::user($user), self::done(), $half, $half, self::sub());

        $order = $this->renewal($service);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertStringContainsString('آن چیزی نیست که باید باشد', (string) $order->diagnosis);
        self::assertCount(1, array_filter($this->panelHttp()->calls(), static fn(string $call): bool => str_starts_with($call, 'PUT ')), 'sent once');
        self::assertSame('2027-01-05 20:30:00', $service->refresh()->expires_at?->format('Y-m-d H:i:s'), 'as the panel has it');
    }

    // --- a switch, a new link, a delete ---------------------------------------------------------------------------

    public function testAServiceIsSwitchedOffAndOnAgain(): void
    {
        $service = $this->sold($this->eylandooServer());
        $off = self::dated(['is_active' => false]);
        $this->panelHttp()->raw(self::user(self::dated()), self::done(), self::user($off));

        $this->service(ProvisioningService::class)->setEnabled($service, false);
        self::assertSame(['PUT ' . self::USER, ['is_disabled' => true]], [$this->panelHttp()->calls()[1], $this->panelHttp()->params(1)]);
        self::assertSame(SubscriptionStatus::Disabled, $service->refresh()->status);

        // Off by hand on the panel's word too, it stays off as it is read — and comes back on when asked.
        Carbon::setTestNow(now()->addMinute());
        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::user(['total_traffic_bytes' => 700] + $off), self::sub(), self::user($off), self::done(), self::user(self::dated()));
        $this->service(ProvisioningService::class)->inspect($service);
        self::assertSame([SubscriptionStatus::Disabled, 700], [$service->refresh()->status, $service->usedBytes()]);
        $this->service(ProvisioningService::class)->setEnabled($service, true);
        self::assertSame(['is_disabled' => false], $this->panelHttp()->params(3));
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);
    }

    public function testANewLinkIsTheOneThePanelMadeAndTheOldOneIsNotKept(): void
    {
        $service = $this->sold($this->eylandooServer());
        $user = self::user(self::dated());
        $this->panelHttp()->raw($user, self::sub(), self::done(), $user, self::sub(self::NEW_TOKEN));

        $this->service(ProvisioningService::class)->rotateLink($service);

        self::assertSame(['GET ' . self::USER, 'GET ' . self::USER . '/sub', 'POST ' . self::USER . '/revoke', 'GET ' . self::USER, 'GET ' . self::USER . '/sub'], $this->panelHttp()->calls());
        self::assertSame(self::linkOf(self::NEW_TOKEN), $service->refresh()->subscription_url);
    }

    /** The sing-box configs would go on working: the change is refused before the panel is asked. */
    public function testAServerDeliveringConfigsOffersNoNewLinkAndGivesTheSingBoxOnes(): void
    {
        foreach (['configs', 'both'] as $delivery) {
            $server = $this->eylandooServer(meta: ['delivery' => $delivery]);
            $service = $this->sold($server, name: "amir_{$delivery}");
            self::assertFalse($this->service(ProvisioningService::class)->rotates($service), $delivery);
            try {
                $this->service(ProvisioningService::class)->rotateLink($service);
                self::fail("{$delivery}: a new link was given");
            } catch (ValidationException $e) {
                self::assertSame([ProvisioningService::ROTATE_UNSUPPORTED], $e->errors()['status'] ?? null);
            }
            self::assertSame([], $this->panelHttp()->calls());
        }

        $this->panelHttp()->raw(self::configs());
        self::assertSame([self::CONFIG], $this->service(ServiceConfigs::class)->refresh($service), 'no WireGuard file among them');
        self::assertSame([self::CONFIG], $service->refresh()->configs);
    }

    /** A new link whose answer was lost is judged by whose each link is: the row's nobody's any more, the new one its. */
    public function testALostNewLinkIsFoundOnThePanel(): void
    {
        $service = $this->sold($this->eylandooServer());
        $user = self::user(self::dated());
        $new = self::sub(self::NEW_TOKEN);
        $this->panelHttp()->raw($user, self::sub());
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(
            $user,
            $new, // how the panel stands
            $new, // whose the old link is: nobody's
            $new,
            $user,
            $new, // whose the new one is
        );

        $this->service(ProvisioningService::class)->rotateLink($service);

        self::assertSame(self::linkOf(self::NEW_TOKEN), $service->refresh()->subscription_url);
        self::assertCount(1, array_filter($this->panelHttp()->calls(), static fn(string $call): bool => str_starts_with($call, 'POST ')), 'asked for once');
    }

    public function testAServiceIsDeletedOnThePanelAndOneGoneAlreadyIsDeletedAllTheSame(): void
    {
        $server = $this->eylandooServer();
        $first = $this->sold($server);
        $second = $this->sold($server, name: 'amir_2');
        $this->panelHttp()->raw(self::user(self::dated()), self::done(), self::gone());

        self::assertTrue($this->service(ProvisioningService::class)->delete($first));
        self::assertTrue($this->service(ProvisioningService::class)->delete($second));

        self::assertSame(['GET ' . self::USER, 'DELETE ' . self::USER, 'GET /api/v1/users/amir_2'], $this->panelHttp()->calls());
        self::assertSame(0, Subscription::query()->count());
    }

    // --- a claim --------------------------------------------------------------------------------------------------

    public function testAUserMadeByHandIsClaimedByItsLinkOrByASingBoxConfig(): void
    {
        $this->claimsOn();
        $server = $this->eylandooServer();
        $hand = self::dated(['username' => 'manual_77', 'max_clients' => 3]);
        $user = self::user($hand);
        $sub = self::sub(name: 'manual_77');
        $written = [$user, $sub, $user, self::done(), $user];

        $this->panelHttp()->raw($sub, $user, $sub, ...$written);
        $service = $this->service(ServiceClaims::class)->claim($this->amir(), 'لینک من: ' . self::linkOf(name: 'manual_77'));
        self::assertSame(['manual_77', self::linkOf(name: 'manual_77'), 3, '2027-01-05 20:30:00'], [$service->refresh()->remote_name, $service->subscription_url, (int) $service->ip_limit, $service->expires_at?->format('Y-m-d H:i:s')]);
        $puts = array_values(array_filter(array_keys($this->panelHttp()->history), fn(int $i): bool => str_starts_with($this->panelHttp()->calls()[$i], 'PUT ')));
        self::assertCount(1, $puts, implode(', ', $this->panelHttp()->calls()));
        self::assertSame(['4242 | amir', 3, '2027-01-06', 30], [$this->panelHttp()->params($puts[0])['notes'], $this->panelHttp()->params($puts[0])['max_clients'], $this->panelHttp()->params($puts[0])['expiry_date_str'], $this->panelHttp()->params($puts[0])['data_limit']], 'its limits as they were');

        $service->delete();
        $this->panelHttp()->raw(self::answer(['users' => [self::row($hand)]]), $user, $sub, ...$written);
        self::assertSame('manual_77', $this->service(ServiceClaims::class)->claim($this->amir(), self::CONFIG)->remote_name);
        self::assertSame($server->id, Subscription::query()->sole()->server_id);
    }

    /** A username of few characters is claimed by its link as any other — by the token beside it, never by the name. */
    public function testALinkOfAShortUsernameIsClaimedByItsTokenAlone(): void
    {
        $this->claimsOn();
        $this->eylandooServer();
        $customer = $this->amir();
        $user = self::user(self::dated());

        $this->panelHttp()->raw(self::sub());
        $refused = null;
        try {
            $this->service(ServiceClaims::class)->claim($customer, self::linkOf('a-guessed-token-1'));
        } catch (ServiceClaimRefusedException $refused) {
        }
        self::assertSame(ClaimRefusal::NotFound->message(), $refused?->getMessage());
        self::assertSame(['GET ' . self::USER . '/sub'], $this->panelHttp()->calls());

        $this->panelHttp()->raw(self::sub(), $user, self::sub(), $user, self::sub(), $user, self::done(), $user);
        self::assertSame('amir_1', $this->service(ServiceClaims::class)->claim($customer, self::linkOf())->remote_name);
    }

    /** The last part of a link may be a secret of another panel's customer: a refusal that quotes it is logged without it. */
    public function testAFailedClaimLogsNoPartOfTheLink(): void
    {
        $this->claimsOn();
        $this->eylandooServer();
        $logs = $this->logs();
        $name = 'k7m2qxhd83kfh2k9';
        $this->panelHttp()->raw(self::refusal("Database is locked ({$name})", 500));

        try {
            $this->service(ServiceClaims::class)->claim($this->amir(), self::linkOf(name: $name));
            self::fail('claimed from a panel that answered nothing');
        } catch (ServiceClaimRefusedException $e) {
            self::assertSame(ClaimRefusal::Unavailable->message(), $e->getMessage());
        }
        self::assertTrue($logs->hasWarningThatContains('Database is locked'));
        self::assertStringNotContainsString($name, implode("\n", array_map(static fn(LogRecord $record): string => $record->message . json_encode($record->context), $logs->getRecords())));
    }

    // --- the panel and the shop -----------------------------------------------------------------------------------

    /**
     * A server whose key gives OpenVPN and `$more`, its inbounds synced.
     *
     * @param list<string> $more
     * @param array<string, mixed> $meta
     */
    private function eylandooServer(array $more = [], array $meta = []): Server
    {
        $server = $this->panelServer('EY', ['driver' => 'eylandoo', 'base_url' => self::ADDRESS, 'api_token' => self::KEY, 'serves_subscriptions' => true] + ($meta !== [] ? ['meta' => $meta] : []));
        foreach (['openvpn', ...$more] as $key) {
            $this->inbound($server, $key, ['tag' => $key, 'remark' => $key, 'protocol' => $key === 'openvpn' ? 'openvpn' : null, 'port' => null]);
        }

        return $server;
    }

    private function amir(): User
    {
        return User::query()->where('telegram_id', 4242)->first() ?? $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
    }

    /** Thirty days, 30 GB, one device. */
    private function month(Server $server): Plan
    {
        return $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
    }

    /** The month's plan for 150 devices, more than the panel limits. */
    private function many(Server $server): Plan
    {
        return $this->plan(['title' => 'many', 'traffic_gb' => 30, 'duration_hours' => 720, 'ip_limit' => 150], $server);
    }

    /**
     * A running service of Amir's on `$server`, ending as dated() does.
     *
     * @param array<string, mixed> $with
     */
    private function sold(Server $server, array $with = [], string $name = 'amir_1'): Subscription
    {
        return $this->subscription($this->amir(), $this->month($server), $server, $name, $with + ['starts_at' => now()->subDays(22), 'expires_at' => Carbon::parse('2027-01-05 20:30:00'), 'subscription_url' => self::linkOf(name: $name)]);
    }

    /** A purchase of `$plan`, or the month's, paid from the wallet, however its delivery went. */
    private function order(Server $server, ?User $customer = null, ?Plan $plan = null): Order
    {
        $customer ??= $this->amir();
        $plan ??= $this->month($server);
        $this->service(WalletService::class)->credit($customer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($customer, $plan, $server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order->refresh();
    }

    /** A renewal on `$plan`, or the service's own, paid from the wallet, however its delivery went. */
    private function renewal(Subscription $service, ?Plan $plan = null, RenewalMethod $method = RenewalMethod::Extend): Order
    {
        $plan ??= $service->plan ?? self::fail('no plan');
        $this->service(WalletService::class)->credit($this->amir(), $plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($this->amir(), $service, $plan, $method);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order->refresh();
    }

    /**
     * A user as the panel answers one: 30 GB, one device, no end, switched on.
     *
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function row(array $with = []): array
    {
        return $with + [
            'username' => 'amir_1', 'is_active' => true, 'is_online' => false, 'active_connections' => 0, 'max_clients' => 1,
            'data_limit' => 30, 'data_limit_unit' => 'GB', 'download_bytes' => 0, 'upload_bytes' => 0, 'total_traffic_bytes' => 0,
            'activation_type' => 'fixed_date', 'pending_activation_days' => null, 'first_connection_at_iso' => null, 'expiry_date_actual_iso' => null,
            'enable_openvpn' => true, 'singbox_uuid' => self::UUID, 'singbox_password' => 'HngeNRKmOf/PqSiMftXV0Q==', 'notes' => '4242 | amir',
        ];
    }

    /**
     * One waiting thirty days for its first connection.
     *
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function waiting(array $with = []): array
    {
        return $with + ['activation_type' => 'flexible_days', 'pending_activation_days' => 30];
    }

    /**
     * One that ends on 6 January, at Tehran's midnight.
     *
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function dated(array $with = []): array
    {
        return $with + ['expiry_date_actual_iso' => '2027-01-06T00:00:00'];
    }

    /** @param array<string, mixed> $with */
    private static function user(array $with = []): Response
    {
        return self::answer(self::row($with));
    }

    private static function stats(): Response
    {
        return self::answer(['total_users' => 19, 'allowed_resources' => [
            'nodes' => [['id' => 1, 'name' => 'eylan1', 'status' => 'online'], ['id' => 4, 'name' => 'eylan4', 'status' => 'online']],
            'wg_instances' => [['id' => 1, 'name' => 'wg1', 'display_name' => 'WireGuard Default', 'port' => 51821, 'is_default' => true], ['id' => 2, 'name' => 'wg2', 'display_name' => 'Fast WG', 'port' => 6556, 'is_default' => false]],
            'singbox_inbounds' => [['id' => 4, 'tag' => 'reality-main', 'type' => 'vless', 'display_name' => 'Reality Main', 'listen_port' => 20001]],
        ]]);
    }

    private static function made(string $name = 'amir_1'): Response
    {
        return self::answer(['message' => '1 user(s) created.', 'created_users' => [$name]]);
    }

    private static function done(): Response
    {
        return self::answer(['message' => 'Done.']);
    }

    private static function linkOf(string $token = self::TOKEN, string $name = 'amir_1'): string
    {
        return "https://sub.eylan.example:2083/sub/{$token}/{$name}";
    }

    private static function sub(string $token = self::TOKEN, string $name = 'amir_1'): Response
    {
        return self::answer(['sub_url' => self::linkOf($token, $name)]);
    }

    private static function configs(): Response
    {
        return self::answer([
            'wireguard_config' => ['enabled' => true, 'servers' => [['name' => 'Main Server', 'full_config_text' => '[Interface]']]],
            'singbox_inbounds' => [['tag' => 'reality-main', 'type' => 'vless', 'servers' => [['name' => 'Reality Main', 'share_link' => self::CONFIG]]]],
        ]);
    }

    private static function gone(): Response
    {
        return self::refusal('User not found or permission denied', 404);
    }

    private static function refusal(string $message, int $status): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode(['success' => false, 'message' => $message]));
    }

    /**
     * What the panel says to a call that went through, in its envelope.
     *
     * @param array<string, mixed> $body
     */
    private static function answer(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['success' => true] + $body));
    }

    /**
     * An Eylandoo server's form as the screen sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = []): array
    {
        return $overrides + ['driver' => 'eylandoo', 'name' => 'EY', 'base_url' => self::ADDRESS, 'auth_mode' => 'token', 'api_token' => self::KEY, 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }
}

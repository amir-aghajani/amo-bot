<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Services\Meter;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\ClaimRefusal;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ServiceClaimRefusedException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceClaims;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Telegram\Tasks\SendReportsTask;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\HttpTestCase;
use Tests\Support\PanelFailures;

/**
 * A Marzneshin panel through the generic code, against a fake of its HTTP API: added and checked on the servers screen
 * with an admin's username and password, sold through a plan's services, renewed, switched, given a new link, reset,
 * synced, claimed and deleted — by a sudo admin and by one that is not, whom the panel tells the same of a user that is
 * gone and of another admin's. Nothing outside the connector knows which panel it is.
 */
final class MarzneshinConnectorTest extends HttpTestCase
{
    private const ADDRESS = 'https://mn.example:8000';
    private const GIB = 1024 ** 3;
    private const MONTH = 30 * 86400;

    private const KEY = '0f1e2d3c4b5a69788796a5b4c3d2e1f0';
    private const NEW_KEY = 'ffeeddccbbaa99887766554433221100';
    private const CONFIG = 'trojan://Tr0jan-Pass-1@de.example:443?security=tls#DE';

    private const SIGN_IN = 'POST /api/admins/token';
    private const CREATE = 'POST /api/users';
    private const USER = '/api/users/amir_1';

    /** One that waits a month for its first connection. */
    private const WAITING = ['expire_strategy' => 'start_on_first_use', 'usage_duration' => self::MONTH];

    /** One that ends on 5 January. */
    private const DATED = ['expire_strategy' => 'fixed_date', 'expire_date' => '2027-01-05T20:30:00'];

    private const OFF = ['enabled' => false, 'activated' => false, 'is_active' => false];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 12:00:00');
        $this->loginAsAdmin();
    }

    // --- the servers screen ---------------------------------------------------------------------------------------

    public function testAddingAServerSignsInChecksItAndStoresItsServices(): void
    {
        $services = self::page([['id' => 1, 'name' => 'Germany', 'inbound_ids' => [1, 5], 'user_ids' => [7, 8]], ['id' => 3, 'name' => null, 'inbound_ids' => [2], 'user_ids' => []], ['id' => 4, 'name' => 'Empty', 'inbound_ids' => [], 'user_ids' => []]]);
        $this->panelHttp()->raw(self::token(), self::page([self::row()]), self::signedIn(), $services);

        $response = $this->postJson('/api/admin/servers', self::form(['base_url' => self::ADDRESS . '/']));
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('Marzneshin', $data['server']['driver_label']);
        self::assertTrue($data['probe']['ok']);
        self::assertNull($data['probe']['status'], 'the panel reports no host statistics');
        self::assertTrue($data['server']['serves_subscriptions']);
        self::assertSame([self::SIGN_IN, 'GET /api/users', 'GET /api/admins/current', 'GET /api/services'], $this->panelHttp()->calls(), 'signed in once for the whole probe');

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertNotSame('S3cret pass', $server->getRawOriginal('password'), 'stored encrypted');
        self::assertNull($server->api_token);
        self::assertSame([['1', 'Germany', true], ['3', '#3', true], ['4', 'Empty', false]], $server->inbounds()->oldest('id')->get()->map(static fn($inbound): array => [$inbound->remote_key, $inbound->remark, $inbound->enabled])->all());
    }

    public function testTheFormRefusesAPageOfThePanelsAndATokenBeforeThePanelIsAsked(): void
    {
        $page = $this->postJson('/api/admin/servers/test', self::form(['base_url' => self::ADDRESS . '/dashboard/']));
        self::assertSame([422, ['base_url']], [$page->getStatusCode(), array_keys($this->decode($page)['errors'])]);

        $token = $this->unchecked()->postJson('/api/admin/servers/test', array_diff_key(self::form(['auth_mode' => 'token', 'api_token' => 'tok']), ['username' => true, 'password' => true]));
        self::assertSame(422, $token->getStatusCode());
        self::assertArrayHasKey('auth_mode', $this->decode($token)['errors']);
        self::assertSame([], $this->panelHttp()->calls());
    }

    public function testTheCheckTakesAnAdminThatMayChangeUsersAndSaysWhatIsWrongWithAnyOther(): void
    {
        $users = self::page([self::row()]);
        $refused = [
            'a wrong password' => [[self::refusal('Incorrect username or password', 401)], 'نام کاربری یا رمز عبور'],
            'an admin switched off' => [[self::token(), self::refusal('Could not validate credentials', 401)], 'غیرفعال'],
            'one that may change no user' => [[self::token(), $users, self::signedIn(['is_sudo' => false, 'modify_users_access' => false])], 'modify_users_access'],
            'a panel too old' => [[self::token(), self::page([array_diff_key(self::row(), ['sub_revoked_at' => true])])], '0.6.0'],
            'a panel that fails at its own list' => [[self::token(), self::crash(), self::signedIn()], 'قطع نمی‌کند'],
            'a panel that fails at everything' => [[self::token(), self::crash(), self::crash()], 'دیتابیس پنل در دسترس نیست'],
            'a Marzban panel' => [[self::refusal('Not Found', 404)], 'Marzban'],
            'a panel with no user yet, its description hidden' => [[self::token(), self::page([]), self::refusal('Not Found', 404)], 'یک کاربر در پنل بسازید'],
        ];
        foreach ($refused as $case => [$answers, $said]) {
            $this->panelHttp()->raw(...$answers);
            $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

            self::assertFalse($probe['ok'], $case);
            self::assertStringContainsString($said, $probe['error'], $case);
        }

        $this->panelHttp()->raw(self::token(), $users, self::signedIn(['is_sudo' => false]), self::page([]));
        self::assertTrue($this->decode($this->postJson('/api/admin/servers/test', self::form(['username' => 'reseller'])))['probe']['ok'], 'one that is not sudo sells too');
    }

    // --- a sale ---------------------------------------------------------------------------------------------------

    public function testASaleMakesAUserInThePlansServicesWaitingForItsFirstConnectionAndASyncLearnsTheRest(): void
    {
        $server = $this->marzneshinServer(['1', '3']);
        $made = self::row(self::WAITING + ['service_ids' => [1, 3]]);
        $this->panelHttp()->raw(self::token(), self::answer($made));

        $service = $this->buy($this->amir(), $this->month($server), $server)->refresh()->subscription()->sole();

        self::assertSame([self::SIGN_IN, self::CREATE], $this->panelHttp()->calls());
        $sent = $this->panelHttp()->params(1);
        self::assertSame(['amir_1', [1, 3], 30 * self::GIB, 'no_reset', '4242 | amir'], [$sent['username'], $sent['service_ids'], $sent['data_limit'], $sent['data_limit_reset_strategy'], $sent['note']]);
        self::assertSame(['start_on_first_use', self::MONTH, null], [$sent['expire_strategy'], $sent['usage_duration'], $sent['expire_date']]);
        self::assertSame(['amir_1', self::linkOf(), null, SubscriptionStatus::Active], [$service->remote_name, $service->subscription_url, $service->expires_at, $service->status], 'its month waits for the first connection');

        // The customer connected yesterday: the panel started the term, and counts.
        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::signedIn(), self::page([['used_traffic' => self::GIB, 'expire_strategy' => 'fixed_date', 'expire_date' => '2027-01-26T09:15:30.123456', 'usage_duration' => null] + $made]));
        $this->service(ProvisioningService::class)->syncServer($server->refresh());

        self::assertSame(['GET /api/admins/current', 'GET /api/users'], $this->panelHttp()->calls(), 'the list, with the token the sale signed in for');
        self::assertSame(['2027-01-26 09:15:30', self::GIB], [$service->refresh()->expires_at?->format('Y-m-d H:i:s'), $service->usedBytes()]);
    }

    public function testAPlanWithoutLimitsIsAUserWithNoQuotaAndNoEnd(): void
    {
        $server = $this->marzneshinServer();
        $this->panelHttp()->raw(self::token(), self::answer(self::row(['data_limit' => null])));

        $service = $this->buy($this->amir(), $this->plan(['traffic_gb' => 0, 'duration_hours' => 0], $server), $server)->refresh()->subscription()->sole();

        self::assertSame([0, 'never', null, null], [$this->panelHttp()->params(1)['data_limit'], $this->panelHttp()->params(1)['expire_strategy'], $this->panelHttp()->params(1)['expire_date'], $this->panelHttp()->params(1)['usage_duration']]);
        self::assertSame([null, 0], [$service->expires_at, (int) $service->traffic_limit_bytes]);
    }

    /** The panel drops a service it no longer has and says nothing: the user is taken back, and the owner told where to look. */
    public function testASaleThePanelMadeWithoutAServiceIsTakenBackAndFails(): void
    {
        $server = $this->marzneshinServer(['1', '9']);
        $this->panelHttp()->raw(self::token(), self::answer(self::row(self::WAITING)), self::done(), self::gone());

        $order = $this->order($server);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertSame([self::SIGN_IN, self::CREATE, 'DELETE ' . self::USER, 'GET ' . self::USER], $this->panelHttp()->calls(), 'the name was not the trouble: no other is tried');
        self::assertStringContainsString('بدون بعضی از سرویس‌های این پلن', (string) $order->diagnosis, 'to the owner');
        self::assertStringNotContainsString('Marzneshin', (string) $order->notes, 'nobody else hears of the panel');
        self::assertSame(0, Subscription::query()->count());
    }

    public function testANameTakenGivesWayToTheNext(): void
    {
        $server = $this->marzneshinServer();
        $this->panelHttp()->raw(self::token(), self::refusal('User already exists', 409), self::answer(self::row(self::WAITING + ['username' => 'amir_2', 'subscription_url' => '/sub/amir_2/' . self::KEY])));

        $service = $this->buy($this->amir(), $this->month($server), $server)->refresh()->subscription()->sole();

        self::assertSame([self::SIGN_IN, self::CREATE, self::CREATE], $this->panelHttp()->calls());
        self::assertSame(['amir_2', self::linkOf(name: 'amir_2')], [$service->remote_name, $service->subscription_url]);
    }

    public function testASaleWhoseCreateGotNoAnswerKeepsTheUserThePanelMade(): void
    {
        $server = $this->marzneshinServer();
        $this->panelHttp()->raw(self::token());
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(self::answer(self::row(self::WAITING)));

        $service = $this->buy($this->amir(), $this->month($server), $server)->refresh()->subscription()->sole();

        self::assertSame([self::SIGN_IN, self::CREATE, 'GET ' . self::USER], $this->panelHttp()->calls(), 'looked for, never made again');
        self::assertSame(['amir_1', self::linkOf()], [$service->remote_name, $service->subscription_url]);
    }

    /** The answer lost, and the user of that name is not as it was sold: never handed over as if it were, nor deleted unasked. */
    public function testASaleWhoseLostCreateReadsBackOtherwiseIsNotHandedOver(): void
    {
        $server = $this->marzneshinServer();
        $this->panelHttp()->raw(self::token());
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(self::answer(self::row(['data_limit' => 10 * self::GIB] + self::WAITING)));

        $order = $this->order($server);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertSame([self::SIGN_IN, self::CREATE, 'GET ' . self::USER], $this->panelHttp()->calls());
        self::assertStringContainsString('amir_1', (string) $order->diagnosis, 'the owner is told which user to look at');
        self::assertSame(0, Subscription::query()->count());
    }

    // --- what the customer is handed ------------------------------------------------------------------------------

    /** Configs come from the panel's own address, whatever address the owner gives links; the link is whole on theirs. */
    public function testTheCustomerIsHandedTheLinkTheConfigsOrBothAsTheServerDelivers(): void
    {
        foreach (['subscription' => ['sara', null], 'configs' => ['reza', [self::CONFIG]], 'both' => ['mina', [self::CONFIG]]] as $delivery => [$username, $handed]) {
            $server = $this->marzneshinServer(meta: ['delivery' => $delivery, 'subscription_url' => 'https://sub.example.com/sub']);
            $name = "{$username}_1";
            $user = self::answer(self::row(self::WAITING + ['username' => $name]));
            $this->panelHttp()->reset();
            $this->panelHttp()->raw(self::token(), $user);
            if ($handed !== null) {
                $this->panelHttp()->raw($user, self::configs());
            }

            $service = $this->buy($this->customer(['username' => $username, 'telegram_id' => null]), $this->month($server), $server)->refresh()->subscription()->sole();

            self::assertSame("https://sub.example.com/sub/{$name}/" . self::KEY, $service->subscription_url, $delivery);
            self::assertSame($handed, $service->configs, $delivery);
            self::assertSame([self::SIGN_IN, self::CREATE, ...($handed !== null ? ["GET /api/users/{$name}", "GET /sub/{$name}/" . self::KEY . '/v2ray'] : [])], $this->panelHttp()->calls(), $delivery);
            if ($handed !== null) {
                self::assertSame('mn.example', $this->panelHttp()->request(3)->getUri()->getHost(), $delivery);
                self::assertFalse($this->panelHttp()->request(3)->hasHeader('Authorization'), $delivery);
            }
        }
    }

    /** A proxy that keeps /sub from the panel's address: the customer's configs are not read, and the server goes on selling. */
    public function testConfigsThePanelsAddressDoesNotServePutNoServerOutOfUse(): void
    {
        $server = $this->marzneshinServer(meta: ['delivery' => 'both']);
        $service = $this->sold($server);
        $this->panelHttp()->raw(self::token(), self::answer(self::row(self::DATED)), self::refusal('Not Found', 404));

        try {
            $this->service(ServiceConfigs::class)->refresh($service);
        } catch (ProviderException) {
            // Whether the shop throws it or keeps the last configs is the shop's: what is held here is the server.
        }

        self::assertNull($service->refresh()->configs);
        self::assertFalse($server->refresh()->isBackingOff());
        self::assertNull($server->last_error);
    }

    // --- a renewal ------------------------------------------------------------------------------------------------

    public function testARenewalOfARunningServiceAddsItsTermToTheEndThePanelHas(): void
    {
        $service = $this->sold($this->marzneshinServer());
        $user = self::row(self::DATED + ['used_traffic' => self::GIB]);
        $after = ['data_limit' => 60 * self::GIB, 'expire_date' => '2027-02-04T20:30:00'] + $user;
        $this->panelHttp()->raw(self::token(), self::answer($user), self::answer($user), self::answer($after));

        $this->renew($service);

        self::assertSame([self::SIGN_IN, 'GET ' . self::USER, 'GET ' . self::USER, 'PUT ' . self::USER], $this->panelHttp()->calls(), 'read by the shop, and by the connector before it changes it');
        $sent = $this->panelHttp()->params(3);
        self::assertSame(['amir_1', 60 * self::GIB, 'fixed_date', '2027-02-04T20:30:00', null], [$sent['username'], $sent['data_limit'], $sent['expire_strategy'], $sent['expire_date'], $sent['usage_duration']]);
        self::assertArrayNotHasKey('service_ids', $sent, 'its services stay');
        self::assertSame(['2027-02-04 20:30:00', self::GIB, SubscriptionStatus::Active], [$service->expires_at?->format('Y-m-d H:i:s'), $service->usedBytes(), $service->status]);
    }

    /**
     * A panel whose database runs on Tehran's time cut the service in its last hours, and still counts it as active: a
     * PUT would send it nowhere, so it is switched off and on before the renewal is sent — the panel starting anew
     * meanwhile —, and its customer is connected for the new term.
     */
    public function testARenewalOfAServiceThePanelsClockCutEarlyPutsItBackOnItsNodes(): void
    {
        $service = $this->sold($this->marzneshinServer());
        $user = self::row(self::DATED);
        $cut = self::answer(['activated' => false] + $user);
        $this->panelHttp()->raw(self::token(), $cut, $cut, self::answer(self::OFF + $user));
        $this->panelHttp()->refuse(self::refusedConnection());
        $this->panelHttp()->raw(self::answer($user), self::answer(['data_limit' => 60 * self::GIB, 'expire_date' => '2027-02-04T20:30:00'] + $user));

        $this->renew($service);

        self::assertSame([self::SIGN_IN, 'GET ' . self::USER, 'GET ' . self::USER, 'POST ' . self::USER . '/disable', 'POST ' . self::USER . '/enable', 'POST ' . self::USER . '/enable', 'PUT ' . self::USER], $this->panelHttp()->calls());
        self::assertSame(['2027-02-04 20:30:00', SubscriptionStatus::Active], [$service->expires_at?->format('Y-m-d H:i:s'), $service->status]);
    }

    /**
     * The same, and the panel did not come back in time to switch the user on: the order fails with nothing sent of what
     * it buys, and its retry switches the user on and delivers it, once.
     */
    #[TestWith(['renewal'])]
    #[TestWith(['extra'])]
    public function testAnOrderThatLeftTheUserSwitchedOffIsDeliveredOnceByItsRetry(string $kind): void
    {
        $service = $this->sold($this->marzneshinServer());
        $user = self::row(self::DATED);
        $bought = $kind === 'renewal' ? ['data_limit' => 60 * self::GIB, 'expire_date' => '2027-02-04T20:30:00'] : ['data_limit' => 35 * self::GIB];
        $cut = self::answer(['activated' => false] + $user);
        $off = self::answer(self::OFF + $user);
        $this->panelHttp()->raw(self::token(), $cut, $cut, $off);
        for ($try = 1; $try <= 3; $try++) {
            $this->panelHttp()->refuse(self::refusedConnection());
        }

        $order = $kind === 'renewal' ? $this->renewal($service) : $this->extra($service, ExtraKind::Traffic, 5);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertSame([], $this->sent('PUT'), 'nothing of it sent');

        Carbon::setTestNow(now()->addMinutes(30));
        $this->panelHttp()->reset();
        $this->panelHttp()->raw($off, $off, self::answer($user), self::answer($bought + $user));
        $this->service(OrderActions::class)->retry($order);

        self::assertSame(['GET ' . self::USER, 'GET ' . self::USER, 'POST ' . self::USER . '/enable', 'PUT ' . self::USER], $this->panelHttp()->calls());
        self::assertSame($bought + ['expire_date' => '2027-01-05T20:30:00'], array_intersect_key($this->panelHttp()->params(3), ['data_limit' => true, 'expire_date' => true]), 'what it was paid for, not twice that');
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status);
        self::assertSame([SubscriptionStatus::Active, $bought['data_limit']], [$service->refresh()->status, (int) $service->traffic_limit_bytes]);
    }

    /**
     * An ended service waits for its next connection, its traffic set to zero. An activation deadline its first term was
     * made with by hand, which the panel kept and did not show while the user had an end, is moved out of the new term's
     * way.
     */
    public function testARenewalOfAnEndedServiceWaitsAgainAndAnOldActivationDeadlineDoesNotStartIt(): void
    {
        $service = $this->sold($this->marzneshinServer(), ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDay(), 'ended_at' => now()->subDay()]);
        $ended = self::row(['expire_strategy' => 'fixed_date', 'expire_date' => '2026-12-27T12:00:00', 'expired' => true, 'is_active' => false, 'activated' => false, 'used_traffic' => 9 * self::GIB]);
        $this->panelHttp()->raw(
            self::token(),
            self::answer($ended), // the service read as it is,
            self::answer(['used_traffic' => 0] + $ended), // its traffic emptied,
            self::answer(['used_traffic' => 0] + $ended), // switched on and nowhere to be sent: it ended,
            self::answer(self::row(self::WAITING + ['activation_deadline' => '2026-12-01T00:00:00'])), // its new term, which would start at once,
            self::answer(self::row(self::WAITING + ['activation_deadline' => '9999-12-31T00:00:00'])), // and no longer does
        );

        $this->renew($service);

        self::assertSame([self::SIGN_IN, 'GET ' . self::USER, 'POST ' . self::USER . '/reset', 'GET ' . self::USER, 'PUT ' . self::USER, 'PUT ' . self::USER], $this->panelHttp()->calls());
        self::assertSame(['start_on_first_use', self::MONTH, 30 * self::GIB], [$this->panelHttp()->params(4)['expire_strategy'], $this->panelHttp()->params(4)['usage_duration'], $this->panelHttp()->params(4)['data_limit']]);
        self::assertSame('9999-12-31T00:00:00', $this->panelHttp()->params(5)['activation_deadline']);
        self::assertSame([SubscriptionStatus::Active, null, 0], [$service->status, $service->expires_at, $service->usedBytes()]);
    }

    public function testARenewalOfAServiceThatStillWaitsMakesItsWaitLonger(): void
    {
        $service = $this->sold($this->marzneshinServer(), ['starts_at' => null, 'expires_at' => null]);
        $this->panelHttp()->raw(self::token(), self::answer(self::row(self::WAITING)), self::answer(self::row(self::WAITING)), self::answer(self::row(['usage_duration' => 2 * self::MONTH, 'data_limit' => 60 * self::GIB] + self::WAITING)));

        $this->renew($service);

        self::assertSame([self::SIGN_IN, 'GET ' . self::USER, 'GET ' . self::USER, 'PUT ' . self::USER], $this->panelHttp()->calls());
        self::assertSame(['start_on_first_use', 2 * self::MONTH], [$this->panelHttp()->params(3)['expire_strategy'], $this->panelHttp()->params(3)['usage_duration']]);
        self::assertSame([null, 60 * 24], [$service->expires_at, $service->duration_hours]);
    }

    /** The panel took the renewal and kept another end: the money is not counted as delivered, and the failure is told. */
    public function testARenewalThePanelKeptOtherwiseIsNotRecordedAsDone(): void
    {
        $service = $this->sold($this->marzneshinServer());
        $half = self::answer(self::row(self::DATED + ['data_limit' => 60 * self::GIB]));
        $this->panelHttp()->raw(self::token(), self::answer(self::row(self::DATED)), self::answer(self::row(self::DATED)), $half, $half);

        $order = $this->renewal($service);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertStringContainsString('جز آنچه فرستاده شد', (string) $order->diagnosis);
        self::assertCount(1, $this->sent('PUT'), 'sent once');
        self::assertSame('2027-01-05 20:30:00', $service->refresh()->expires_at?->format('Y-m-d H:i:s'), 'as the panel has it');
    }

    public function testARenewalWhoseAnswerWasLostIsFoundDoneAndNotSentAgain(): void
    {
        $service = $this->sold($this->marzneshinServer());
        $this->panelHttp()->raw(self::token(), self::answer(self::row(self::DATED)), self::answer(self::row(self::DATED)));
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(self::answer(self::row(['data_limit' => 60 * self::GIB, 'expire_date' => '2027-02-04T20:30:00'] + self::DATED)));

        $this->renew($service);

        self::assertCount(1, $this->sent('PUT'));
        self::assertSame('2027-02-04 20:30:00', $service->expires_at?->format('Y-m-d H:i:s'));
    }

    /**
     * Its traffic over before its time: the plan's traffic and month come on top of what it has, its counter kept, and
     * the panel puts the user, active again, back on its nodes by itself.
     */
    public function testARenewalOfAServiceOutOfTrafficAddsToItAndRunsItAgain(): void
    {
        $service = $this->sold($this->marzneshinServer());
        $used = ['used_traffic' => 30 * self::GIB, 'data_limit_reached' => true, 'is_active' => false, 'activated' => false] + self::row(self::DATED);
        $after = self::answer(self::row(['used_traffic' => 30 * self::GIB, 'data_limit' => 60 * self::GIB, 'expire_date' => '2027-02-04T20:30:00'] + self::DATED));
        $this->panelHttp()->raw(self::token(), self::answer($used), self::answer($used), $after);

        $this->renew($service);

        self::assertSame([self::SIGN_IN, 'GET ' . self::USER, 'GET ' . self::USER, 'PUT ' . self::USER], $this->panelHttp()->calls(), 'off its nodes as it should be: not switched');
        self::assertSame([60 * self::GIB, '2027-02-04T20:30:00'], [$this->panelHttp()->params(3)['data_limit'], $this->panelHttp()->params(3)['expire_date']]);
        self::assertSame([SubscriptionStatus::Active, 30 * self::GIB, 60 * self::GIB], [$service->status, $service->usedBytes(), (int) $service->traffic_limit_bytes]);
    }

    // --- extras, pay as you go, a refund --------------------------------------------------------------------------

    /** Extra traffic adds to the quota and extra days to the end; days for a service that ended wait for its next connection. */
    public function testExtraTrafficAndDaysAddToWhatTheServiceHasRunningOrEnded(): void
    {
        $server = $this->marzneshinServer();
        $ended = ['is_active' => false, 'activated' => false];
        $cases = [
            'traffic, running' => ['amir_11', ExtraKind::Traffic, 5, ['used_traffic' => self::GIB] + self::DATED, [], [35 * self::GIB, 'fixed_date', '2027-01-05T20:30:00', null]],
            'traffic, used up' => ['amir_12', ExtraKind::Traffic, 5, ['used_traffic' => 30 * self::GIB, 'data_limit_reached' => true] + $ended + self::DATED, [], [35 * self::GIB, 'fixed_date', '2027-01-05T20:30:00', null]],
            'days, running' => ['amir_13', ExtraKind::Time, 7, self::DATED, [], [30 * self::GIB, 'fixed_date', '2027-01-12T20:30:00', null]],
            'days, ended' => ['amir_14', ExtraKind::Time, 7, ['expired' => true, 'expire_date' => '2026-12-27T12:00:00'] + $ended + self::DATED, ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDay(), 'ended_at' => now()->subDay()], [30 * self::GIB, 'start_on_first_use', null, 7 * 86400]],
        ];
        foreach ($cases as $case => [$name, $kind, $quantity, $with, $row, $terms]) {
            $service = $this->sold($server, $row, $name);
            $before = self::row(['username' => $name] + $with);
            [$limit, $strategy, $ends, $duration] = $terms;
            $after = ['data_limit' => $limit, 'expire_strategy' => $strategy, 'expire_date' => $ends, 'usage_duration' => $duration, 'is_active' => true, 'activated' => true, 'expired' => false, 'data_limit_reached' => false] + $before;
            $this->panelHttp()->reset();
            $this->panelHttp()->raw(...($case === 'traffic, running' ? [self::token()] : []), ...[self::answer($before), self::answer($before), self::answer($after)]);

            $order = $this->extra($service, $kind, $quantity);

            self::assertSame(OrderStatus::Fulfilled, $order->status, "{$case}: {$order->diagnosis}");
            self::assertSame(["GET /api/users/{$name}", "GET /api/users/{$name}", "PUT /api/users/{$name}"], array_values(array_diff($this->panelHttp()->calls(), [self::SIGN_IN])), "{$case}: its counter stays, and nobody is switched");
            $sent = $this->panelHttp()->params(count($this->panelHttp()->calls()) - 1);
            self::assertSame($terms, [$sent['data_limit'], $sent['expire_strategy'], $sent['expire_date'], $sent['usage_duration']], $case);
            self::assertSame([SubscriptionStatus::Active, $limit], [$service->refresh()->status, (int) $service->traffic_limit_bytes], $case);
        }
    }

    /** A service the wallet pays as it is used: off on the panel while the wallet cannot, on again without a cap or an end. */
    public function testAServicePaidAsItIsUsedIsSwitchedOffAndOnWithItsWallet(): void
    {
        $service = $this->sold($this->marzneshinServer(), ['traffic_limit_bytes' => 0, 'expires_at' => null, 'duration_hours' => 0]);
        $service->forceFill(['metered' => true, 'meter_gb_price' => '5000.00', 'meter_off_at' => now(), 'meter_off_reason' => Meter::WALLET])->save();
        $user = ['data_limit' => null, 'used_traffic' => 7] + self::row();
        $off = self::answer(self::OFF + $user);
        $this->panelHttp()->raw(self::token(), $off, $off);

        $this->service(Meter::class)->follow($service->refresh());

        self::assertSame([self::SIGN_IN, 'POST ' . self::USER . '/disable', 'GET ' . self::USER], $this->panelHttp()->calls());
        self::assertTrue($service->refresh()->meter_panel_off);

        $service->forceFill(['meter_off_at' => null, 'meter_off_reason' => null])->save();
        $on = self::answer($user);
        $this->panelHttp()->reset();
        $this->panelHttp()->raw($off, $on, $on, $on);
        $this->service(Meter::class)->follow($service->refresh());

        self::assertSame(['GET ' . self::USER, 'POST ' . self::USER . '/enable', 'PUT ' . self::USER, 'GET ' . self::USER], $this->panelHttp()->calls());
        self::assertSame([0, 'never'], [$this->panelHttp()->params(2)['data_limit'], $this->panelHttp()->params(2)['expire_strategy']]);
        self::assertFalse($service->refresh()->meter_panel_off);
    }

    /** A renewal given back: its traffic and its days come off the panel, and the money goes back once. */
    public function testARefundTakesTheRenewalOffThePanel(): void
    {
        $service = $this->sold($this->marzneshinServer());
        $user = self::row(self::DATED);
        $renewed = ['data_limit' => 60 * self::GIB, 'expire_date' => '2027-02-04T20:30:00'] + $user;
        $this->panelHttp()->raw(self::token(), self::answer($user), self::answer($user), self::answer($renewed));
        $order = $this->renew($service);

        $this->panelHttp()->reset();
        $this->panelHttp()->raw(self::answer($renewed), self::answer($renewed), self::answer($user));
        $payment = Payment::query()->where('order_id', $order->id)->sole();
        $this->service(PaymentActions::class)->refund($payment, $this->panelActor(), null);

        self::assertSame(['GET ' . self::USER, 'GET ' . self::USER, 'PUT ' . self::USER], $this->panelHttp()->calls());
        self::assertSame([30 * self::GIB, '2027-01-05T20:30:00'], [$this->panelHttp()->params(2)['data_limit'], $this->panelHttp()->params(2)['expire_date']]);
        self::assertSame(['2027-01-05 20:30:00', 30 * self::GIB, SubscriptionStatus::Active], [$service->refresh()->expires_at?->format('Y-m-d H:i:s'), (int) $service->traffic_limit_bytes, $service->status]);
        self::assertSame(OrderStatus::Refunded, $order->refresh()->status);
        self::assertSame($order->amount, $this->amir()->refresh()->balance());
    }

    // --- a switch, a new link, a delete ---------------------------------------------------------------------------

    /** One switched so on the panel by hand already answers a 409: done, as much as one switched now. */
    public function testAServiceIsSwitchedOffAndOnAgainWhateverThePanelHadItAt(): void
    {
        $service = $this->sold($this->marzneshinServer());
        $provisioning = $this->service(ProvisioningService::class);
        foreach (['switched' => [self::answer(self::row(self::OFF + self::DATED)), self::answer(self::row(self::DATED))], 'so already' => [self::refusal('User is not enabled', 409), self::refusal('User is already enabled', 409)]] as $case => [$off, $on]) {
            $read = $case === 'so already' ? [self::answer(self::row(self::DATED))] : [];
            $this->panelHttp()->reset();
            $this->panelHttp()->raw(...($case === 'switched' ? [self::token(), $off, $on] : [$off, $on, ...$read]));

            $provisioning->setEnabled($service, false);
            self::assertSame(SubscriptionStatus::Disabled, $service->refresh()->status, $case);
            $provisioning->setEnabled($service, true);
            self::assertSame(SubscriptionStatus::Active, $service->refresh()->status, $case);

            self::assertSame(['POST ' . self::USER . '/disable', 'POST ' . self::USER . '/enable', ...($read !== [] ? ['GET ' . self::USER] : [])], array_values(array_diff($this->panelHttp()->calls(), [self::SIGN_IN])), $case);
        }
    }

    public function testANewLinkEndsTheOldOne(): void
    {
        $service = $this->sold($this->marzneshinServer());
        $this->panelHttp()->raw(self::token(), self::answer(self::row(self::DATED + ['key' => self::NEW_KEY, 'subscription_url' => '/sub/amir_1/' . self::NEW_KEY])));

        $this->service(ProvisioningService::class)->rotateLink($service);

        self::assertSame([self::SIGN_IN, 'POST ' . self::USER . '/revoke_sub'], $this->panelHttp()->calls());
        self::assertSame(self::linkOf(self::NEW_KEY), $service->refresh()->subscription_url);
    }

    /** A new link whose answer was lost is judged by the user's key, for a name of any length; every read is of that one user. */
    public function testALostNewLinkIsSettledByTheUsersKey(): void
    {
        foreach (['given' => self::NEW_KEY, 'not given' => self::KEY] as $case => $key) {
            $service = $this->sold($this->marzneshinServer());
            $user = self::answer(self::row(self::DATED + ['key' => $key, 'subscription_url' => "/sub/amir_1/{$key}"]));
            $this->panelHttp()->reset();
            $this->panelHttp()->raw(self::token());
            $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
            $this->panelHttp()->raw(...($case === 'given' ? [$user, $user, $user] : [$user]));

            $failure = null;
            try {
                $this->service(ProvisioningService::class)->rotateLink($service);
            } catch (ProviderException $failure) {
            }

            self::assertSame($case === 'not given', $failure !== null, $case);
            self::assertSame(self::linkOf($key), $service->refresh()->subscription_url, $case);
            self::assertCount(1, $this->sent('POST ' . self::USER), "{$case}: asked for once");
            self::assertSame(['GET ' . self::USER], array_values(array_unique($this->sent('GET'))), "{$case}: never the whole panel");
            $service->delete();
        }
    }

    public function testAServiceIsDeletedWithOneCallAndOneGoneAlreadyIsDeletedAllTheSame(): void
    {
        $server = $this->marzneshinServer();
        $first = $this->sold($server);
        $second = $this->sold($server, name: 'amir_2');
        $this->panelHttp()->raw(self::token(), self::done(), self::gone());

        self::assertTrue($this->service(ProvisioningService::class)->delete($first));
        self::assertTrue($this->service(ProvisioningService::class)->delete($second));

        self::assertSame([self::SIGN_IN, 'DELETE ' . self::USER, 'DELETE /api/users/amir_2'], $this->panelHttp()->calls());
        self::assertSame(0, Subscription::query()->count());
    }

    // --- a sync ---------------------------------------------------------------------------------------------------

    /** One user the panel's own answer does not take fails its whole list: the services are read one by one, and it goes on selling. */
    public function testAPanelThatFailsAtItsListIsSyncedServiceByService(): void
    {
        $server = $this->marzneshinServer();
        $service = $this->sold($server);
        $this->panelHttp()->raw(self::token(), self::signedIn(), self::crash(), self::signedIn(), self::answer(self::row(self::DATED + ['used_traffic' => 5])));

        self::assertSame(1, $this->service(ProvisioningService::class)->syncServer($server));

        self::assertSame([self::SIGN_IN, 'GET /api/admins/current', 'GET /api/users', 'GET /api/admins/current', 'GET ' . self::USER], $this->panelHttp()->calls(), 'asked whether it answers anything else');
        self::assertSame(5, $service->refresh()->usedBytes());
        self::assertFalse($server->refresh()->isBackingOff());
    }

    /** The users the panel crashes at are left as they were; every other service of the server is read all the same. */
    public function testUsersThePanelCrashesAtHoldUpNoOtherServiceOfTheirServer(): void
    {
        $server = $this->marzneshinServer();
        $services = [];
        foreach (['amir_1', 'amir_2', 'amir_3'] as $after => $name) {
            $services[$name] = $this->sold($server, ['updated_at' => now()->addSeconds($after)], $name);
        }
        $this->panelHttp()->raw(self::token(), self::signedIn(), self::crash(), self::signedIn());
        $this->panelHttp()->raw(self::crash(), self::signedIn(), self::answer(self::row(self::DATED + ['username' => 'amir_2', 'used_traffic' => 5])), self::crash(), self::signedIn());

        self::assertSame(1, $this->service(ProvisioningService::class)->syncServer($server));

        self::assertSame(['GET /api/users', 'GET ' . self::USER, 'GET /api/users/amir_2', 'GET /api/users/amir_3'], $this->sent('GET /api/users'));
        self::assertSame(5, $services['amir_2']->refresh()->usedBytes());
        self::assertSame([SubscriptionStatus::Active, SubscriptionStatus::Active], [$services['amir_1']->refresh()->status, $services['amir_3']->refresh()->status]);
        self::assertFalse($server->refresh()->isBackingOff());
        self::assertNull($server->last_error);
    }

    public function testAServiceThePanelCrashesAtLeavesItsServerInUseWhenItIsOpened(): void
    {
        $server = $this->marzneshinServer();
        $service = $this->sold($server);
        $this->panelHttp()->raw(self::token(), self::crash(), self::signedIn());

        $failure = null;
        try {
            $this->service(ProvisioningService::class)->inspect($service);
        } catch (ProviderException $failure) {
        }

        self::assertFalse($failure?->unavailable());
        self::assertFalse($server->refresh()->isBackingOff());
    }

    /** With its database gone the panel crashes at every call in the same words: that is the panel, not one user. */
    public function testAPanelThatCrashesAtEverythingIsLeftAloneForAWhile(): void
    {
        $server = $this->marzneshinServer();
        $service = $this->sold($server);
        $this->panelHttp()->raw(self::token(), self::crash(), self::crash());

        $failure = null;
        try {
            $this->service(ProvisioningService::class)->inspect($service);
        } catch (ProviderException $failure) {
        }

        self::assertTrue($failure?->unavailable());
        self::assertTrue($server->refresh()->isBackingOff());
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);
    }

    /** To a sudo admin a user is gone only when the panel says so of that one: a list without it is no word on it. */
    public function testAUserMissingFromTheListIsAskedForBeforeItIsMarkedGone(): void
    {
        $server = $this->marzneshinServer();
        $service = $this->sold($server);
        $this->panelHttp()->raw(self::token(), self::signedIn(), self::page([]), self::gone());

        $this->service(ProvisioningService::class)->syncServer($server);

        self::assertSame('GET ' . self::USER, $this->panelHttp()->calls()[3] ?? null);
        self::assertSame(SubscriptionStatus::Deleted, $service->refresh()->status);
    }

    // --- an admin that is not sudo --------------------------------------------------------------------------------

    /** The panel hides a user that is gone as it hides another admin's: the service stays, whoever reads it. */
    public function testAUserHiddenFromTheAdminIsNeverTakenForGone(): void
    {
        $server = $this->marzneshinServer(admin: 'reseller');
        $hidden = $this->sold($server);
        $running = $this->sold($server, ['updated_at' => now()->addSecond()], 'amir_2');
        $this->panelHttp()->raw(self::token(), self::signedIn(['is_sudo' => false]), self::hidden(), self::answer(self::row(self::DATED + ['username' => 'amir_2', 'used_traffic' => 5])));

        $this->service(ProvisioningService::class)->syncServer($server);

        self::assertSame([self::SIGN_IN, 'GET /api/admins/current', 'GET ' . self::USER, 'GET /api/users/amir_2'], $this->panelHttp()->calls(), 'its panel is not listed at once');
        self::assertSame(SubscriptionStatus::Active, $hidden->refresh()->status);
        self::assertSame(5, $running->refresh()->usedBytes(), 'and it holds up no other');
        self::assertFalse($server->refresh()->isBackingOff(), 'the panel is fine');

        // Neither is it deleted from the shop for good: the owner is asked whether to.
        $this->panelHttp()->raw(self::hidden());
        $refused = null;
        try {
            $this->service(ProvisioningService::class)->delete($hidden);
        } catch (ProviderException $refused) {
        }
        self::assertNotNull($refused);
        self::assertTrue($this->service(ProvisioningService::class)->delete($hidden, leavePanel: true), 'from the shop alone');
    }

    /**
     * A sale the panel made without one of its services: the user is taken back and the sale fails there. The panel hides
     * what is gone from this admin, but the connector deleted that user itself: no other name is tried.
     */
    public function testASaleTakenBackForSuchAnAdminIsTriedUnderOneNameAlone(): void
    {
        $server = $this->marzneshinServer(['1', '9'], admin: 'reseller');
        $this->panelHttp()->raw(self::token(), self::answer(self::row(self::WAITING)), self::done(), self::hidden());

        $order = $this->order($server);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertSame([self::SIGN_IN, self::CREATE, 'DELETE ' . self::USER, 'GET ' . self::USER], $this->panelHttp()->calls());
        self::assertStringContainsString('بدون بعضی از سرویس‌های این پلن', (string) $order->diagnosis);
    }

    /**
     * A new user refused for something else than its name — a field a release to come would not take —: the panel hides
     * each name looked for, so each counts as taken and ten are tried, none of them made. In the end the sale fails with
     * the panel's own words for the owner, and support has the order.
     */
    public function testARefusedSaleOfSuchAnAdminIsTriedTenTimesAndFailsInThePanelsWords(): void
    {
        $telegram = $this->telegram();
        $this->reportGroup();
        $server = $this->marzneshinServer(admin: 'reseller');
        $this->panelHttp()->raw(self::token());
        for ($try = 1; $try <= 10; $try++) {
            $this->panelHttp()->raw(self::answer(['detail' => ['note' => 'Value error']], 422), self::hidden());
        }

        $order = $this->order($server);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertCount(10, $this->sent(self::CREATE));
        self::assertSame([], $this->sent('DELETE'), 'none was made');
        self::assertStringContainsString('note: Value error', (string) $order->diagnosis, 'the owner reads the refusal itself');
        self::assertStringNotContainsString('Value error', (string) $order->notes, 'nobody else does');
        $this->service(SendReportsTask::class)->run();
        $reported = array_values(array_filter($telegram->sentTo(self::REPORT_GROUP), static fn(string $said): bool => str_contains($said, 'تحویل سفارش')));
        self::assertCount(1, $reported, 'one report for the ten tries');
        self::assertStringContainsString('note: Value error', $reported[0]);
        self::assertSame('0.00', $this->amir()->refresh()->balance(), 'the money stays with the order, for support to deliver it or give it back');
        self::assertSame(0, Subscription::query()->count());
        self::assertFalse($server->refresh()->isBackingOff());
    }

    /**
     * A create whose answer was lost: the user may be there or not, the panel hides either. Nothing is handed over, no
     * second one is made, and the owner is told which name to look for; the order's next try looks again.
     */
    public function testALostCreateOfSuchAnAdminThatIsHiddenIsNeitherSoldNorMadeAgain(): void
    {
        $server = $this->marzneshinServer(admin: 'reseller');
        $this->panelHttp()->raw(self::token());
        $this->panelHttp()->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->panelHttp()->raw(self::hidden());

        $order = $this->order($server);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertSame([self::SIGN_IN, self::CREATE, 'GET ' . self::USER], $this->panelHttp()->calls());
        self::assertStringContainsString('amir_1', (string) $order->diagnosis);
        self::assertSame(0, Subscription::query()->count());
    }

    // --- a claim --------------------------------------------------------------------------------------------------

    public function testAUserMadeByHandIsClaimedByItsLinkOrByAConfig(): void
    {
        $this->claimsOn();
        $this->marzneshinServer();
        $hand = self::row(self::DATED + ['username' => 'ali', 'note' => null, 'subscription_url' => '/sub/ali/' . self::KEY]);
        $user = self::answer($hand);

        // Found by the name in its link, its key the link's; then read again and named for its new owner.
        $this->panelHttp()->raw(self::token(), $user, $user, $user, $user);
        $service = $this->service(ServiceClaims::class)->claim($this->amir(), 'لینک من: https://old.example/sub/ali/' . self::KEY);
        self::assertSame(['ali', self::linkOf(name: 'ali'), '2027-01-05 20:30:00', 30 * self::GIB], [$service->refresh()->remote_name, $service->subscription_url, $service->expires_at?->format('Y-m-d H:i:s'), (int) $service->traffic_limit_bytes]);
        self::assertSame(['GET /api/users/ali'], array_values(array_unique($this->sent('GET'))), 'that one user alone, though its name is short');
        $put = array_search('PUT /api/users/ali', $this->panelHttp()->calls(), true);
        self::assertIsInt($put);
        self::assertSame(['4242 | amir', 'fixed_date', '2027-01-05T20:30:00', 30 * self::GIB], [$this->panelHttp()->params($put)['note'], $this->panelHttp()->params($put)['expire_strategy'], $this->panelHttp()->params($put)['expire_date'], $this->panelHttp()->params($put)['data_limit']], 'its limits as they were');

        $service->delete();
        $this->panelHttp()->raw(self::page([$hand]), $user, $user, $user);
        self::assertSame('ali', $this->service(ServiceClaims::class)->claim($this->amir(), 'trojan://' . hash('xxh128', self::KEY) . '@de.example:443#DE')->remote_name);
    }

    /** Whoever knows a user's name has not its service: the key must be that user's now. */
    public function testALinkWithAnotherKeyThanItsUsersClaimsNothing(): void
    {
        $this->claimsOn();
        $this->marzneshinServer();
        $this->panelHttp()->raw(self::token(), self::answer(self::row(self::DATED)));

        $refused = null;
        try {
            $this->service(ServiceClaims::class)->claim($this->amir(), self::linkOf(self::NEW_KEY));
        } catch (ServiceClaimRefusedException $refused) {
        }

        self::assertSame(ClaimRefusal::NotFound->message(), $refused?->getMessage());
        self::assertSame([self::SIGN_IN, 'GET ' . self::USER], $this->panelHttp()->calls());
        self::assertSame(0, Subscription::query()->count());
    }

    // --- the panel and the shop -----------------------------------------------------------------------------------

    /**
     * A server signed in to as `$admin`, the panel's services `$services` synced as its inbounds.
     *
     * @param list<string> $services
     * @param array<string, mixed> $meta
     */
    private function marzneshinServer(array $services = ['1'], array $meta = [], string $admin = 'admin'): Server
    {
        $server = $this->panelServer('MN', ['driver' => 'marzneshin', 'base_url' => self::ADDRESS, 'api_token' => null, 'username' => $admin, 'password' => 'S3cret pass', 'serves_subscriptions' => true] + ($meta !== [] ? ['meta' => $meta] : []));
        foreach ($services as $id) {
            $this->inbound($server, $id, ['tag' => "service {$id}", 'remark' => "service {$id}", 'protocol' => null, 'port' => null]);
        }

        return $server;
    }

    private function amir(): User
    {
        return User::query()->where('telegram_id', 4242)->first() ?? $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
    }

    /** Thirty days, 30 GB. */
    private function month(Server $server): Plan
    {
        return $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
    }

    /**
     * A running service of Amir's on `$server`, ending as DATED does.
     *
     * @param array<string, mixed> $with
     */
    private function sold(Server $server, array $with = [], string $name = 'amir_1'): Subscription
    {
        return $this->subscription($this->amir(), $this->month($server), $server, $name, $with + ['starts_at' => now()->subDays(22), 'expires_at' => Carbon::parse('2027-01-05 20:30:00'), 'subscription_url' => self::linkOf(name: $name)]);
    }

    /** A purchase of the month's plan paid from the wallet, however its delivery went. */
    private function order(Server $server): Order
    {
        $plan = $this->month($server);
        $this->service(WalletService::class)->credit($this->amir(), $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($this->amir(), $plan, $server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order->refresh();
    }

    /** A renewal paid from the wallet, however its delivery went. */
    private function renewal(Subscription $service): Order
    {
        $plan = $service->plan ?? self::fail('no plan');
        $this->service(WalletService::class)->credit($this->amir(), $plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($this->amir(), $service, $plan);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order->refresh();
    }

    /** An extra paid from the wallet, however its delivery went. */
    private function extra(Subscription $service, ExtraKind $kind, int $quantity): Order
    {
        $this->service(WalletService::class)->credit($this->amir(), '10000', 'test');
        $order = $this->service(OrderService::class)->openExtra($this->amir(), $service, $kind, $quantity, '10000');
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order->refresh();
    }

    /** A panel that is starting anew: nothing listens. */
    private static function refusedConnection(): NetworkException
    {
        return PanelFailures::curl('cURL error 7: Failed to connect to mn.example port 8000: Connection refused');
    }

    /** @return list<string> The calls so far that begin with `$start` */
    private function sent(string $start): array
    {
        return array_values(array_filter($this->panelHttp()->calls(), static fn(string $call): bool => $call === $start || str_starts_with($call, "{$start} ") || str_starts_with($call, "{$start}/")));
    }

    private static function linkOf(string $key = self::KEY, string $name = 'amir_1'): string
    {
        return self::ADDRESS . "/sub/{$name}/{$key}";
    }

    /**
     * A user as Marzneshin answers one: 30 GB, no end, switched on, in one service, its link a path on the panel.
     *
     * @param array<string, mixed> $with
     * @return array<string, mixed>
     */
    private static function row(array $with = []): array
    {
        return $with + [
            'id' => 7, 'username' => 'amir_1', 'expire_strategy' => 'never', 'expire_date' => null, 'usage_duration' => null, 'activation_deadline' => null,
            'key' => self::KEY, 'data_limit' => 30 * self::GIB, 'data_limit_reset_strategy' => 'no_reset', 'note' => '4242 | amir',
            'sub_updated_at' => null, 'sub_last_user_agent' => null, 'online_at' => null, 'activated' => true, 'is_active' => true, 'expired' => false,
            'data_limit_reached' => false, 'enabled' => true, 'used_traffic' => 0, 'lifetime_used_traffic' => 0, 'sub_revoked_at' => null,
            'created_at' => '2026-12-06T10:00:00', 'service_ids' => [1], 'subscription_url' => '/sub/amir_1/' . self::KEY, 'owner_username' => 'admin', 'traffic_reset_at' => null,
        ];
    }

    /** Marzneshin's own crash: the framework's plain text, whatever it crashed at. */
    private static function crash(): Response
    {
        return new Response(500, ['Content-Type' => 'text/plain; charset=utf-8'], 'Internal Server Error');
    }

    private static function token(): Response
    {
        return self::answer(['access_token' => 'jwt-1', 'is_sudo' => true, 'token_type' => 'bearer']);
    }

    /** @param array<string, mixed> $with */
    private static function signedIn(array $with = []): Response
    {
        return self::answer($with + ['id' => 1, 'username' => 'admin', 'is_sudo' => true, 'enabled' => true, 'all_services_access' => false, 'modify_users_access' => true, 'service_ids' => [1], 'subscription_url_prefix' => '']);
    }

    /** @param list<array<string, mixed>> $items */
    private static function page(array $items): Response
    {
        return self::answer(['items' => $items, 'total' => count($items), 'page' => 1, 'size' => 100, 'pages' => 1]);
    }

    private static function configs(): Response
    {
        return new Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], base64_encode(self::CONFIG));
    }

    private static function done(): Response
    {
        return self::answer(new \stdClass());
    }

    /** What a sudo admin is told of a user the panel does not have. */
    private static function gone(): Response
    {
        return self::refusal('User not found', 404);
    }

    /** What any other admin is told of it — and of another admin's. */
    private static function hidden(): Response
    {
        return self::refusal("You're not allowed", 403);
    }

    private static function refusal(string $detail, int $status): Response
    {
        return self::answer(['detail' => $detail], $status);
    }

    private static function answer(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /**
     * A Marzneshin server's form as the screen sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = []): array
    {
        return $overrides + ['driver' => 'marzneshin', 'name' => 'MN', 'base_url' => self::ADDRESS, 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'S3cret pass', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }
}

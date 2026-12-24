<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Security\Totp;
use App\Modules\Metering\Services\Meter;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ChangeUnsureException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Users\Services\WalletService;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Unit\Providers\VpnUi\VpnUiAnswers;
use Tests\Unit\Providers\VpnUi\VpnUiPanel;

/**
 * A VPN-UI panel through the generic code, against a fake that keeps what it is told (VpnUiPanel): added and checked on
 * the servers screen with a super admin's username and password, sold through a plan on Xray's inbounds and a VPN's,
 * renewed, switched, given a new link, deleted and synced — each judged by where the customer's client then works.
 */
final class VpnUiConnectorTest extends HttpTestCase
{
    private const GB = 1024 ** 3;
    private const LIST = 'GET /panel/api/clients/list';
    private const SEATS = 'GET /panel/api/clients/assignable';
    private const SUPER = 'GET /panel/admins/permissions';
    private const SETTINGS = 'POST /panel/setting/defaultSettings';
    private const ADD = 'POST /panel/api/inbounds/addClient';
    private const BULK = 'POST /panel/api/inbounds/bulkUpdateClients';
    private const RESTART = 'POST /panel/api/server/restartXrayService';

    private VpnUiPanel $vpnUi;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-05 12:00:00');
        $this->loginAsAdmin();
        $this->panelHttp();
        $transport = $this->app()->container()->get('http.transport');
        self::assertInstanceOf(HandlerStack::class, $transport);
        $transport->setHandler($this->vpnUi = new VpnUiPanel());
    }

    public function testAddingAServerSignsInProvesASuperAdminAndStoresTheInboundsOfEveryProtocol(): void
    {
        $response = $this->postJson('/api/admin/servers', self::form());
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame('VPN-UI', $data['server']['driver_label']);
        self::assertTrue($data['probe']['ok']);
        self::assertSame(['running', 'Xray', '25.10.31'], [$data['probe']['status']['core_state'], $data['probe']['status']['core_name'], $data['probe']['status']['core_version']]);
        self::assertTrue($data['server']['serves_subscriptions']);
        self::assertSame(['POST /login', self::SEATS, self::SUPER, 'GET /panel/api/server/checkUpdate', 'GET /panel/api/server/status', self::SEATS, self::SETTINGS], $this->vpnUi->calls, 'signed in once for the whole probe');
        self::assertSame(['username' => ['admin'], 'password' => ['S3cret pass']], VpnUiAnswers::form($this->vpnUi->requests[0]));
        self::assertSame('vpn-ui=session-1', $this->vpnUi->requests[1]->getHeaderLine('Cookie'));

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertNotSame('S3cret pass', $server->getRawOriginal('password'), 'stored encrypted');
        $inbounds = $server->inbounds()->oldest('id')->get();
        self::assertSame([['1', 'vless', 'VLESS Reality', 443], ['2', 'trojan', 'Trojan WS', 8443], ['3', 'l2tp', 'L2TP', 1701]], $inbounds->map(static fn($inbound): array => [$inbound->remote_key, $inbound->protocol, $inbound->remark, $inbound->port])->all());
    }

    public function testAnAdminWithTwoFactorLoginNeedsItsSecret(): void
    {
        $this->vpnUi->twoFactor = true;

        $without = $this->probe();
        self::assertFalse($without['ok']);
        self::assertStringContainsString('TOTP', $without['error']);

        $this->vpnUi->reset();
        $data = $this->decode($this->postJson('/api/admin/servers', self::form(['totp_secret' => 'jbsw y3dp ehpk 3pxp'])));
        self::assertTrue($data['probe']['ok']);
        self::assertSame([Totp::code('JBSWY3DPEHPK3PXP')], VpnUiAnswers::form($this->vpnUi->requests[0])['twoFactorCode']);
        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertSame('JBSWY3DPEHPK3PXP', $server->totp_secret);
        self::assertNotSame('JBSWY3DPEHPK3PXP', $server->getRawOriginal('totp_secret'), 'stored encrypted');
    }

    public function testTheCheckRefusesWhatTheShopCouldNotSellOn(): void
    {
        $wrong = $this->probe(['password' => 'wrong']);
        self::assertFalse($wrong['ok']);
        self::assertStringContainsString('نام کاربری یا رمز عبور', $wrong['error']);
        self::assertSame('Invalid username or password or two-factor code.', $wrong['error_detail']);

        $this->vpnUi->superAdmin = false;
        $ordinary = $this->probe();
        self::assertFalse($ordinary['ok']);
        self::assertStringContainsString('Super Admin', $ordinary['error']);

        $this->vpnUi->superAdmin = true;
        $this->vpnUi->version = '1.9.2';
        $old = $this->probe();
        self::assertFalse($old['ok']);
        self::assertStringContainsString('1.9.2', $old['error']);
        self::assertStringContainsString('1.9.3', $old['error']);
    }

    /** 3x-ui signs in at the same route: with a session of its own name, or behind a guard of its own. */
    public function testAPlain3xUiPanelIsRefusedNamingItsOwnConnector(): void
    {
        foreach ([
            'version 2' => new Response(200, ['Content-Type' => 'application/json', 'Set-Cookie' => '3x-ui=abc; Path=/'], '{"success":true,"msg":"","obj":null}'),
            'version 3' => new Response(403, ['Content-Type' => 'application/json'], '{"success":false,"msg":"invalid CSRF token"}'),
        ] as $case => $answer) {
            $fake = $this->panelHttp();
            $fake->raw($answer);
            $transport = $this->app()->container()->get('http.transport');
            self::assertInstanceOf(HandlerStack::class, $transport);
            $transport->setHandler($fake);

            $probe = $this->probe();

            self::assertFalse($probe['ok'], $case);
            self::assertStringContainsString('3X-UI', $probe['error'], $case);
        }
    }

    public function testAPanelWhoseSubscriptionServerIsOffIsAddedMarkedAsServingNoLinks(): void
    {
        $this->vpnUi->subscriptions = false;

        $data = $this->decode($this->postJson('/api/admin/servers', self::form()));

        self::assertTrue($data['probe']['ok'], 'the panel is reached');
        self::assertFalse($data['server']['serves_subscriptions']);
        self::assertStringContainsString('Subscription', (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'what to switch on');
    }

    public function testASaleOnTwoXrayInboundsAndAVpnMakesOneAccountThatWorksOnAll(): void
    {
        $server = $this->server([1, 2, 3]);

        $service = $this->sold($server);

        self::assertSame(['POST /login', self::SETTINGS, self::SEATS, self::inboundRead(1), self::ADD, self::LIST], $this->vpnUi->calls, 'the panel restarts Xray by itself for the VPN: no other write is needed');
        self::assertSame([['3'], ['3', '1', '2']], [VpnUiAnswers::form($this->vpnUi->requests[4])['id'], VpnUiAnswers::form($this->vpnUi->requests[4])['inboundIds']], 'addressed to the one with most to check');
        $sent = $this->vpnUi->sent(4);
        self::assertSame(['amir_1', 'amir_1', 30 * self::GB, -30 * 86400 * 1000, 2, 2, 4242, '4242 | amir', true], [$sent['email'], $sent['id'], $sent['totalGB'], $sent['expiryTime'], $sent['limitIp'], $sent['userLimitOverride'], $sent['tgId'], $sent['comment'], $sent['enable']]);
        self::assertSame([1, 2, 3], $this->vpnUi->worksOn('amir_1'));

        self::assertSame(['amir_1', "https://sub.vu.example/sub/{$sent['subId']}", null, 720, 2], [$service->remote_name, $service->subscription_url, $service->expires_at, $service->duration_hours, (int) $service->ip_limit], 'its month waits for the first connection');
    }

    /** The panel tells Xray's process of the inbound a write names, without the flow: the shop does the rest. */
    public function testASaleOnXrayInboundsAloneWorksOnEachWithoutARestart(): void
    {
        $this->sold($this->server([1, 2]));

        $made = $this->vpnUi->sent(4);
        self::assertSame(['POST /login', self::SETTINGS, self::SEATS, self::inboundRead(1), self::ADD, self::LIST, self::update($made['password'])], $this->vpnUi->calls);
        self::assertSame('xtls-rprx-vision', $made['flow'], 'read off the inbound');
        self::assertSame([1, 2], $this->vpnUi->worksOn('amir_1'));
        self::assertSame(0, $this->vpnUi->restarts, 'no other customer was cut');
    }

    public function testASaleWhoseAnswerWasLostIsKeptAndFinishedOnItsOtherInbounds(): void
    {
        $server = $this->server([1, 2]);
        $this->vpnUi->loseTheAnswerTo('addClient');

        $service = $this->sold($server);

        self::assertCount(1, array_keys($this->vpnUi->calls, self::ADD, true), 'never made again');
        self::assertSame([1, 2], $this->vpnUi->worksOn('amir_1'), 'not on the first alone');
        self::assertSame("https://sub.vu.example/sub/{$this->vpnUi->accounts['amir_1']['subId']}", $service->subscription_url);
    }

    /** The panel says it made the client, and has it on the first inbound alone, with no account: listed nowhere, metered by nothing. */
    public function testASaleThePanelMadeNoAccountOfIsTakenBackAndFails(): void
    {
        $server = $this->server([1, 2]);
        $this->vpnUi->losesAccounts = true;

        $order = $this->paid($server);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertSame([[1 => [], 2 => [], 3 => []], [1 => [], 2 => []]], [$this->vpnUi->entries, $this->vpnUi->xray], 'nothing left on the panel, nor in Xray');
        self::assertSame(['POST /login', self::SETTINGS, self::SEATS, self::inboundRead(1), self::ADD, self::LIST, self::SUPER, self::delete(1), self::LIST, self::SUPER], $this->vpnUi->calls, 'the name was not the trouble: it is looked for once, and no other is tried');
        self::assertSame(0, Subscription::query()->count());
    }

    public function testANameTakenGivesWayToTheNext(): void
    {
        $server = $this->server([1, 2]);
        $this->sold($server);
        Subscription::query()->delete();
        $this->vpnUi->reset();

        $service = $this->sold($server, 'reza', 4343, name: 'amir');

        self::assertSame('amir_2', $service->remote_name);
        self::assertCount(2, array_keys($this->vpnUi->calls, self::ADD, true));
        self::assertSame([[1, 2], [1, 2]], [$this->vpnUi->worksOn('amir_1'), $this->vpnUi->worksOn('amir_2')], 'the other\'s left alone');
    }

    /** One whose month ended is counted afresh; one that only used its traffic up is given more. The panel had taken both out of Xray everywhere. */
    public function testARenewalWorksAgainOnEveryInboundWithoutARestart(): void
    {
        foreach (['its month ended' => [self::GB, -60, true], 'its traffic used up' => [30 * self::GB, 86400, false]] as $case => [$used, $left, $afresh]) {
            $service = $this->sold($this->server([1, 2]), 'amir' . $used, 5000 + (int) $afresh);
            $name = $service->remote_name;
            $this->vpnUi->accounts[$name] = ['down' => $used, 'expiryTime' => Carbon::now()->addSeconds($left)->getTimestampMs()] + $this->vpnUi->accounts[$name];
            $this->vpnUi->sweep();
            self::assertSame([], $this->vpnUi->worksOn($name), $case);
            $this->service(ProvisioningService::class)->syncServer($service->server);
            self::assertSame(SubscriptionStatus::Expired, $service->refresh()->status, $case);
            $this->vpnUi->reset();

            $this->renew($service);

            self::assertSame($afresh, in_array("POST /panel/api/inbounds/updateClientTraffic/{$name}", $this->vpnUi->calls, true), $case);
            self::assertSame([[1, 2], 0], [$this->vpnUi->worksOn($name), $this->vpnUi->restarts], $case);
            $account = $this->vpnUi->accounts[$name];
            self::assertSame([SubscriptionStatus::Active, $service->traffic_limit_bytes, $service->usedBytes()], [$service->status, $account['totalGB'], $account['up'] + $account['down']], "{$case}: the shop keeps what the panel has");
            self::assertSame($afresh ? -30 * 86400 * 1000 : (int) $service->expires_at?->getTimestampMs(), $account['expiryTime'], "{$case}: a new month waits for the next connection, one that runs goes on");
            self::assertSame(30 * self::GB, $account['totalGB'] - $account['down'], "{$case}: a month's traffic to use");
        }
    }

    /** Made since Xray last started, the service is in no config the panel would restart Xray over. */
    public function testAServiceIsSwitchedOffOnEveryInboundAndOnAgain(): void
    {
        $service = $this->sold($this->server([1, 2]));
        $configs = $this->vpnUi->configs('amir_1');

        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, false));
        self::assertSame([[], 1], [$this->vpnUi->opens($configs), $this->vpnUi->restarts], 'out of Xray\'s process on each');
        self::assertSame($configs, $this->vpnUi->configs('amir_1'), 'its configs are its own still');
        self::assertSame(SubscriptionStatus::Disabled, $service->refresh()->status);

        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, true));
        self::assertSame([1, 2], $this->vpnUi->worksOn('amir_1'));
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);
        self::assertSame(-30 * 86400 * 1000, $this->vpnUi->accounts['amir_1']['expiryTime'], 'its month still waits');
    }

    /** Its customer is connected still, and the panel says on again: the shop records nothing of it, a sync neither, and it is made when asked again. */
    public function testASwitchOffWhoseRestartFailedIsNotRecordedAndDoneWhenAskedAgain(): void
    {
        foreach (['refused' => null, 'unreachable' => 'cURL error 7: Failed to connect to vu.example port 2083: Connection refused'] as $case => $unreachable) {
            $service = $this->sold($this->server([1, 2]), "amir{$case}", 5000 + strlen($case));
            $configs = $this->vpnUi->configs($service->remote_name);
            $unreachable === null ? $this->vpnUi->refuse('restartXrayService', 'xray did not start') : $this->vpnUi->breakOff('restartXrayService', $unreachable);

            $failure = null;
            try {
                $this->service(ProvisioningService::class)->setEnabled($service, false);
            } catch (ProviderException $failure) {
            }
            self::assertNotNull($failure, $case);
            self::assertSame([[1, 2], true], [$this->vpnUi->opens($configs), $this->vpnUi->accounts[$service->remote_name]['on']], $case);
            self::assertSame(SubscriptionStatus::Active, $service->refresh()->status, $case);
            $this->service(ProvisioningService::class)->syncServer($service->server);
            self::assertSame(SubscriptionStatus::Active, $service->refresh()->status, "{$case}: synced");

            self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, false), $case);
            self::assertSame([[], SubscriptionStatus::Disabled], [$this->vpnUi->opens($configs), $service->refresh()->status], $case);
        }

        $service = $this->sold($this->server([1, 2]), 'late', 6000);
        $configs = $this->vpnUi->configs($service->remote_name);
        $this->vpnUi->loseTheAnswerTo('restartXrayService');
        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, false), 'its answer lost: looked for, and found off');
        self::assertSame([[], SubscriptionStatus::Disabled], [$this->vpnUi->opens($configs), $service->refresh()->status]);
    }

    /** A balance used up: the meter's switch met a refused restart, and a read between finds the client on, so the meter asks again. */
    public function testAMeteredServiceWhoseRestartFailedIsAskedAgainByTheMeter(): void
    {
        $service = $this->sold($this->server([1, 2]));
        $configs = $this->vpnUi->configs('amir_1');
        $service->forceFill(['metered' => true, 'meter_gb_price' => '5000.00', 'meter_off_at' => now(), 'meter_off_reason' => Meter::WALLET])->save();
        $this->vpnUi->refuse('restartXrayService', 'xray did not start');

        $failure = null;
        try {
            $this->service(Meter::class)->follow($service->refresh());
        } catch (ProviderException $failure) {
        }
        self::assertNotNull($failure);
        self::assertSame([1, 2], $this->vpnUi->opens($configs));

        $this->service(ProvisioningService::class)->syncServer($service->server);
        self::assertFalse($service->refresh()->meter_panel_off, 'the panel\'s last word is what is true');

        $this->service(Meter::class)->follow($service);
        self::assertSame([[], true], [$this->vpnUi->opens($configs), $service->refresh()->meter_panel_off]);
    }

    /** The meter's switch, its first answer lost, or every inbound switched off by an admin before: made once, and not asked for again. */
    public function testAMeteredServiceIsSwitchedOffOnceWhateverItsFirstWriteMeets(): void
    {
        foreach (['its answer lost' => true, 'every inbound off by an admin\'s hand' => false] as $case => $lost) {
            $service = $this->sold($this->server([1, 2]), 'amir' . (int) $lost, 5000 + (int) $lost);
            $name = $service->remote_name;
            $configs = $this->vpnUi->configs($name);
            $service->forceFill(['metered' => true, 'meter_gb_price' => '5000.00', 'meter_off_at' => now(), 'meter_off_reason' => Meter::WALLET])->save();
            if ($lost) {
                $this->vpnUi->loseTheAnswerTo('bulkUpdateClients');
            } else {
                $this->vpnUi->switchOffOn(1, $name);
                $this->vpnUi->switchOffOn(2, $name);
            }

            $this->service(Meter::class)->follow($service->refresh());
            self::assertSame([[], true], [$this->vpnUi->opens($configs), $service->refresh()->meter_panel_off], $case);

            $this->vpnUi->reset();
            $this->service(ProvisioningService::class)->syncServer($service->server);
            $this->service(Meter::class)->follow($service->refresh());
            self::assertNotContains(self::RESTART, $this->vpnUi->calls, "{$case}: Xray is left alone from then on");
        }
    }

    /** Nothing of the client is deleted while it may run on in Xray: the service stays, and asked again it goes. */
    public function testADeleteWhoseRestartFailedKeepsTheService(): void
    {
        $service = $this->sold($this->server([1, 2]));
        $configs = $this->vpnUi->configs('amir_1');
        $this->vpnUi->switchOff('amir_1', 1);
        $this->vpnUi->refuse('restartXrayService', 'xray did not start');

        $failure = null;
        try {
            $this->service(ProvisioningService::class)->delete($service);
        } catch (ProviderException $failure) {
        }
        self::assertNotNull($failure);
        self::assertSame(['amir_1'], array_keys($this->vpnUi->accounts));

        self::assertTrue($this->service(ProvisioningService::class)->delete($service->refresh()));
        self::assertSame([[], [], 0], [$this->vpnUi->accounts, $this->vpnUi->opens($configs), Subscription::query()->count()]);
    }

    /** Switched off first, by the shop or on the panel's page, whose write leaves it running on the inbounds it does not name. */
    public function testAServiceSwitchedOffOrOnThePanelLeavesNothingBehindWhenDeleted(): void
    {
        foreach (['by the shop' => true, 'by an admin, on one inbound\'s page' => false] as $case => $byShop) {
            $service = $this->sold($this->server([1, 2, 3]), 'amir' . (int) $byShop, 5000 + (int) $byShop);
            $name = $service->remote_name;
            $configs = $this->vpnUi->configs($name);
            $byShop ? $this->service(ProvisioningService::class)->setEnabled($service, false) : $this->vpnUi->switchOff($name, 1);

            self::assertTrue($this->service(ProvisioningService::class)->delete($service), $case);
            self::assertSame([[], []], [$this->vpnUi->opens($configs), $this->vpnUi->accounts], $case);
        }

        $service = $this->sold($this->server([1, 2]), 'reza', 4343);
        $configs = $this->vpnUi->configs('reza_1');
        $this->vpnUi->switchOff('reza_1', 1);
        self::assertSame([2], $this->vpnUi->opens($configs), 'the panel\'s own switch leaves it running on the other');
        $this->service(ProvisioningService::class)->delete($service);
        self::assertSame([], $this->vpnUi->opens($configs));
    }

    /** The first inbound's delete takes its counters: left on another, the client would connect without a limit. */
    public function testADeleteThatFailsOnOneInboundIsTriedOnEveryOther(): void
    {
        $service = $this->sold($this->server([1, 2]));
        $configs = $this->vpnUi->configs('amir_1');
        $this->vpnUi->refuse('/1/delClientByEmail', 'database is locked');

        try {
            $this->service(ProvisioningService::class)->delete($service);
            self::fail('It is on one still.');
        } catch (ProviderException|ChangeUnsureException) {
        }
        self::assertSame([1], $this->vpnUi->opens($configs));

        self::assertTrue($this->service(ProvisioningService::class)->delete($service->refresh()));
        self::assertSame([], $this->vpnUi->opens($configs));
    }

    /** An admin's switch on one inbound is that inbound's alone: no write of the shop's makes it the whole account's, or undoes it. */
    public function testAnInboundAnAdminSwitchedOffStaysOffAndTheServiceStaysOn(): void
    {
        foreach ([1 => [2], 2 => [1]] as $off => $works) {
            $service = $this->sold($this->server([1, 2]), "amir{$off}", 5000 + $off);
            $name = $service->remote_name;
            $this->vpnUi->startXray();
            $this->vpnUi->switchOffOn($off, $name);
            self::assertSame($works, $this->vpnUi->worksOn($name));

            $this->renew($service);
            self::assertSame([$works, true], [$this->vpnUi->worksOn($name), $this->vpnUi->accounts[$name]['on']], "{$off}: renewed");

            $configs = $this->vpnUi->configs($name);
            $this->service(ProvisioningService::class)->rotateLink($service);
            self::assertSame([$works, true, []], [$this->vpnUi->worksOn($name), $this->vpnUi->accounts[$name]['on'], $this->vpnUi->opens($configs)], "{$off}: a new link");

            $this->service(ProvisioningService::class)->setEnabled($service, false);
            self::assertSame([], $this->vpnUi->worksOn($name), "{$off}: off");
            $this->service(ProvisioningService::class)->setEnabled($service, true);
            self::assertSame([$works, true], [$this->vpnUi->worksOn($name), $this->vpnUi->accounts[$name]['on']], "{$off}: on again");
        }
    }

    /** The switch was made and its answer lost: the shop takes it for made, so its other inbounds must be told all the same. */
    public function testASwitchBackOnWhoseAnswerWasLostWorksOnEveryInbound(): void
    {
        $service = $this->sold($this->server([1, 2]));
        $this->service(ProvisioningService::class)->setEnabled($service, false);
        $this->vpnUi->loseTheAnswerTo('updateClient/');

        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, true));
        self::assertSame([1, 2], $this->vpnUi->worksOn('amir_1'));
    }

    public function testADeletedServiceIsOffEveryInboundAndOneGoneAlreadyIsDeletedAllTheSame(): void
    {
        $server = $this->server([1, 2, 3]);
        $service = $this->sold($server);
        $configs = $this->vpnUi->configs('amir_1');
        $this->vpnUi->reset();

        self::assertTrue($this->service(ProvisioningService::class)->delete($service));
        self::assertSame([['inboundId' => 3, 'email' => 'amir_1']], json_decode(VpnUiAnswers::form($this->vpnUi->requests[3])['data'][0], true)['targets'], 'on the VPN alone: an entry that says off is not taken out of Xray');
        self::assertSame([self::LIST, self::inboundRead(1), self::inboundRead(2), self::BULK, self::delete(1), self::delete(2), self::delete(3)], $this->vpnUi->calls, 'its VPN connection ended first');
        self::assertSame([[], []], [$this->vpnUi->accounts, $this->vpnUi->opens($configs)]);

        $gone = $this->subscription($this->customer(['username' => 'reza', 'telegram_id' => 4343]), $this->plan([], $server), $server, 'reza_1');
        $this->vpnUi->reset();
        self::assertTrue($this->service(ProvisioningService::class)->delete($gone));
        self::assertSame([self::LIST, self::SUPER], $this->vpnUi->calls);
        self::assertSame(0, Subscription::query()->count());
    }

    public function testANewLinkRenewsTheAccountOnEveryInbound(): void
    {
        $service = $this->sold($this->server([1, 2]));
        [$was, $link, $configs] = [$this->vpnUi->accounts['amir_1'], $service->subscription_url, $this->vpnUi->configs('amir_1')];
        $this->vpnUi->reset();

        $this->service(ProvisioningService::class)->rotateLink($service);

        $now = $this->vpnUi->accounts['amir_1'];
        self::assertSame([self::LIST, self::inboundRead(1), self::inboundRead(2), self::update($was['uuid']), self::update($now['password']), self::LIST], $this->vpnUi->calls);
        self::assertSame([], array_intersect([$was['uuid'], $was['password'], $was['subId']], [$now['uuid'], $now['password'], $now['subId']]));
        self::assertSame([[1, 2], [], 0], [$this->vpnUi->worksOn('amir_1'), $this->vpnUi->opens($configs), $this->vpnUi->restarts], 'the new configs open, no old one does');
        self::assertNotSame($link, $service->refresh()->subscription_url);
        self::assertSame("https://sub.vu.example/sub/{$now['subId']}", $service->subscription_url);
    }

    /**
     * The entry a sale is addressed to carries the credentials of the account's other inbounds, and the panel lifts them
     * back whenever it writes that inbound: a VPN's, which has no credential of its own there to renew, too.
     */
    public function testANewLinkOnXrayInboundsAndAVpnLeavesNoOldCredentialToComeBack(): void
    {
        $service = $this->sold($this->server([1, 2, 3]));
        foreach ([1, 2] as $time) {
            $was = $this->vpnUi->accounts['amir_1'];
            $configs = $this->vpnUi->configs('amir_1');
            $this->service(ProvisioningService::class)->rotateLink($service);

            $now = $this->vpnUi->accounts['amir_1'];
            self::assertSame([], array_intersect([$was['uuid'], $was['password'], $was['subId']], [$now['uuid'], $now['password'], $now['subId']]), "{$time}");
            self::assertSame([$now['uuid'], $now['password'], $now['password']], [$this->vpnUi->entries[1]['amir_1']['id'], $this->vpnUi->entries[2]['amir_1']['password'], $this->vpnUi->entries[3]['amir_1']['password']], "{$time}");
            self::assertSame([[1, 2, 3], []], [$this->vpnUi->worksOn('amir_1'), $this->vpnUi->opens($configs)], "{$time}");
        }
        $configs = $this->vpnUi->configs('amir_1');
        $this->renew($service);
        self::assertSame([[1, 2, 3], $configs], [$this->vpnUi->worksOn('amir_1'), $this->vpnUi->configs('amir_1')], 'nor at a later change');
    }

    /** A success of the panel's whose log says that the account was not changed: its old link is no new one. */
    public function testANewLinkThePanelDidNotKeepIsNotToldAsDone(): void
    {
        $service = $this->sold($this->server([1]));
        $link = $service->subscription_url;
        $this->vpnUi->losesAccounts = true;

        $failure = null;
        try {
            $this->service(ProvisioningService::class)->rotateLink($service);
        } catch (ProviderException $failure) {
        }
        self::assertNotNull($failure);
        self::assertSame($link, $service->refresh()->subscription_url, 'which opens it still');
    }

    /** Refused, or its answer lost, with an inbound still to renew: an old config may open there, so no one is told that it is done. */
    public function testANewLinkCutInTheMiddleIsToldAsUnsureAndDoneWholeWhenAskedAgain(): void
    {
        foreach (['the second write refused' => ['updateClient/', false], 'the first write\'s answer lost' => ['updateClient/', true]] as $case => [$part, $lost]) {
            $this->vpnUi->accounts = [];
            $this->vpnUi->entries = [1 => [], 2 => [], 3 => []];
            $this->vpnUi->xray = [1 => [], 2 => []];
            Subscription::query()->delete();
            $service = $this->sold($this->server([1, 2]), 'amir' . strlen($case), 5000 + strlen($case));
            $name = $service->remote_name;
            $lost ? $this->vpnUi->loseTheAnswerTo($part) : $this->vpnUi->refuse($part, 'database is locked', after: 1);
            $configs = $this->vpnUi->configs($name);

            $unsure = null;
            try {
                $this->service(ProvisioningService::class)->rotateLink($service);
            } catch (ChangeUnsureException $unsure) {
            }
            self::assertNotNull($unsure, $case);
            self::assertSame("https://sub.vu.example/sub/{$this->vpnUi->accounts[$name]['subId']}", $service->refresh()->subscription_url, "{$case}: the link that opens now is kept");
            self::assertSame([2], $this->vpnUi->opens($configs), "{$case}: an old config still opens");

            $this->service(ProvisioningService::class)->rotateLink($service);
            self::assertSame([[1, 2], []], [$this->vpnUi->worksOn($name), $this->vpnUi->opens($configs)], $case);
        }
    }

    /** On one inbound the one write is all of it: whose the new link is settles that it was done. */
    public function testANewLinkOnOneInboundWhoseAnswerWasLostIsSettledByTheLink(): void
    {
        $service = $this->sold($this->server([1]));
        [$link, $configs] = [$service->subscription_url, $this->vpnUi->configs('amir_1')];
        $this->vpnUi->loseTheAnswerTo('updateClient/');

        $this->service(ProvisioningService::class)->rotateLink($service);

        self::assertNotSame($link, $service->refresh()->subscription_url);
        self::assertSame("https://sub.vu.example/sub/{$this->vpnUi->accounts['amir_1']['subId']}", $service->subscription_url);
        self::assertSame([], $this->vpnUi->opens($configs));
    }

    public function testASyncListsTheAccountsReadsTheirUsageAndTheTermTheFirstTrafficStarted(): void
    {
        $server = $this->server([1, 2]);
        $service = $this->sold($server);
        $ends = Carbon::now()->addDays(30);
        $this->vpnUi->accounts['amir_1'] = ['up' => 1, 'down' => self::GB, 'expiryTime' => $ends->getTimestampMs()] + $this->vpnUi->accounts['amir_1'];
        $this->vpnUi->reset();

        $this->service(ProvisioningService::class)->syncServer($server->refresh());

        self::assertSame([self::SUPER, self::LIST], $this->vpnUi->calls, 'every account in one read, once the sign-in is known to see them all');
        self::assertSame([self::GB + 1, $ends->format('Y-m-d H:i:s')], [$service->refresh()->usedBytes(), $service->expires_at?->format('Y-m-d H:i:s')]);

        // An admin who is a super admin no more is shown fewer accounts, in silence: none is taken for deleted.
        $this->vpnUi->superAdmin = false;
        $this->vpnUi->accounts = [];
        try {
            $this->service(ProvisioningService::class)->syncServer($server->refresh());
        } catch (ProviderException) {
            // Out of use until its owner signs in as one again.
        }
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);
    }

    public function testASessionLostInTheMiddleIsSignedInAgainOnce(): void
    {
        $service = $this->sold($this->server([1, 2]));
        $this->vpnUi->reset();
        $this->vpnUi->forgetTheSession();

        $this->service(ProvisioningService::class)->setEnabled($service, false);

        self::assertSame([self::LIST, 'POST /login', self::LIST, self::inboundRead(1), self::BULK, self::RESTART], $this->vpnUi->calls);
        self::assertSame(['vpn-ui=session-1', 'vpn-ui=session-2'], [$this->vpnUi->requests[0]->getHeaderLine('Cookie'), $this->vpnUi->requests[3]->getHeaderLine('Cookie')]);
        self::assertSame(SubscriptionStatus::Disabled, $service->refresh()->status);
    }

    /**
     * What the add-server form's test says of the panel.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function probe(array $overrides = []): array
    {
        return $this->decode($this->postJson('/api/admin/servers/test', self::form($overrides)))['probe'];
    }

    /** @param list<int> $inbounds The panel's, as its form would have stored them */
    private function server(array $inbounds): Server
    {
        $server = $this->panelServer('VU', ['driver' => 'vpn-ui', 'base_url' => 'https://vu.example:2083/aX9k2m', 'api_token' => null, 'username' => 'admin', 'password' => 'S3cret pass', 'serves_subscriptions' => true]);
        foreach ($inbounds as $id) {
            $this->inbound($server, (string) $id, ['protocol' => [1 => 'vless', 2 => 'trojan', 3 => 'l2tp'][$id]]);
        }

        return $server;
    }

    /** A service of a month, 30 GB and two devices, sold on the server to a customer. */
    private function sold(Server $server, string $username = 'amir', int $telegramId = 4242, ?string $name = null): Subscription
    {
        $customer = $this->customer(['username' => $name ?? $username, 'telegram_id' => $telegramId]);
        $order = $this->buy($customer, $this->plan(['traffic_gb' => 30, 'duration_hours' => 720, 'ip_limit' => 2], $server), $server);

        return Subscription::query()->findOrFail($order->refresh()->subscription_id);
    }

    /** An order of the same, paid for, whatever became of it. */
    private function paid(Server $server): Order
    {
        $plan = $this->plan(['traffic_gb' => 30, 'duration_hours' => 720, 'ip_limit' => 2], $server);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $this->service(WalletService::class)->credit($customer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($customer, $plan, $server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order->refresh();
    }

    private static function inboundRead(int $inbound): string
    {
        return "GET /panel/api/inbounds/get/{$inbound}";
    }

    private static function update(string $identity): string
    {
        return "POST /panel/api/inbounds/updateClient/{$identity}";
    }

    private static function delete(int $inbound): string
    {
        return "POST /panel/api/inbounds/{$inbound}/delClientByEmail/amir_1";
    }

    /**
     * A VPN-UI server's form as the screen sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = []): array
    {
        return $overrides + ['driver' => 'vpn-ui', 'name' => 'VU', 'base_url' => 'https://vu.example:2083/aX9k2m', 'auth_mode' => 'password', 'username' => 'admin', 'password' => 'S3cret pass', 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }
}

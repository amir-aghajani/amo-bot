<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderActions;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardClient;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Support\ConfigFile;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ServiceNotReadException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Tasks\SyncSubscriptionsTask;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\PanelFailures;
use Tests\Unit\Providers\WgDashboard\FakeDashboard;

/**
 * A WGDashboard through the generic code, against one that behaves as its source does (FakeDashboard): added on the
 * servers screen with its API key, its tunnels sold one at a time, a customer handed the peer's file; a service's traffic
 * and end held by the panel's jobs through sales, renewals and switches, whatever answer is lost on the way, and put back
 * by a sync when the panel loses them — nothing outside the connector knows which panel it is.
 */
final class WgDashboardConnectorTest extends HttpTestCase
{
    private const ADDRESS = 'https://vpn.example:10086';
    private const GIB = 1024 ** 3;

    /** The panel's host is in Tehran: its clock is what its jobs run by. */
    private const OFFSET = 12600;

    private FakeDashboard $panel;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 12:00:00');
        $this->loginAsAdmin();
        $this->panel = $this->outgoingFake(FakeDashboard::class);
        $this->panel->offset = self::OFFSET;
    }

    // --- the servers screen ---------------------------------------------------------------------------------------

    public function testAddingAServerStoresItsKeyAndListsWhatCannotBeSoldAsOffWithTheReason(): void
    {
        $this->panel->configurations += [
            'awg0' => ['Protocol' => 'awg'] + $this->panel->configurations['wg0'],
            'home' => ['Protocol' => 'wg', 'Status' => true, 'Info' => ['Description' => '', 'OverridePeerSettings' => ['PeerRemoteEndpoint' => '192.168.1.5:51820']]],
        ];
        $response = $this->postJson('/api/admin/servers', self::form());
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode(), (string) json_encode($data, JSON_UNESCAPED_UNICODE));
        self::assertSame(['WGDashboard', true, false], [$data['server']['driver_label'], $data['probe']['ok'], $data['server']['serves_subscriptions']]);
        self::assertSame('v4.3.5', $data['probe']['status']['core_version']);

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertNotSame(FakeDashboard::KEY, $server->getRawOriginal('api_token'), 'stored encrypted');
        self::assertSame(Delivery::Configs, $server->delivery(), 'the form said nothing: the panel has no link to hand over');
        $rows = $server->inbounds()->orderBy('id')->get()->keyBy('remote_key');
        self::assertSame(['wg0' => true, 'awg0' => false, 'home' => false], $rows->map(static fn($row): bool => $row->enabled)->all());
        self::assertSame('wg0 (WireGuard)', $rows['wg0']?->remark);
        self::assertStringContainsString('AmneziaWG', (string) $rows['awg0']?->remark);
        self::assertStringContainsString('آدرس اتصال داخلی', (string) $rows['home']?->remark);
        self::assertSame([], $this->panel->writes());
    }

    public function testTheCheckSaysWhyAPanelCannotBeConnected(): void
    {
        $cases = [
            'a key it does not have' => [static fn(FakeDashboard $panel) => null, ['api_token' => str_repeat('a', 43)], 'Never Expire'],
            'keys switched off' => [static fn(FakeDashboard $panel) => $panel->takesKeys = false, [], 'خاموش است'],
            'an older one' => [static fn(FakeDashboard $panel) => $panel->version = 'v4.3.4', [], WgDashboardClient::FLOOR],
            'an address nobody outside reaches' => [static fn(FakeDashboard $panel) => $panel->endpoint = '10.0.0.4', [], 'Peer Remote Endpoint'],
            'AmneziaWG alone' => [static fn(FakeDashboard $panel) => $panel->configurations['wg0']['Protocol'] = 'awg', [], 'AmneziaWG'],
            'no tunnel at all' => [static fn(FakeDashboard $panel) => $panel->configurations = [], [], 'Configuration'],
        ];
        $fresh = get_object_vars($this->panel);
        foreach ($cases as $case => [$make, $input, $says]) {
            foreach (['takesKeys', 'version', 'endpoint', 'configurations'] as $property) {
                $this->panel->{$property} = $fresh[$property];
            }
            $make($this->panel);
            $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form($input)))['probe'];

            self::assertFalse($probe['ok'], $case);
            self::assertStringContainsString($says, $probe['error'], $case);
        }
        self::assertSame(0, Server::query()->count());
    }

    public function testTheFormTakesNeitherAPageNorALoginNorAnotherAddressForLinks(): void
    {
        self::assertSame(422, $this->postJson('/api/admin/servers', self::form(['base_url' => self::ADDRESS . '/api']))->getStatusCode());
        self::assertSame(422, $this->unchecked()->postJson('/api/admin/servers', self::form(['auth_mode' => 'password', 'username' => 'admin', 'password' => 'pw']))->getStatusCode());
        $drivers = array_column($this->decode($this->get('/api/admin/servers/drivers'))['drivers'], null, 'key');
        self::assertNotContains('subscription_url', array_column($drivers['wgdashboard']['fields'], 'name'));
        self::assertSame([], $this->panel->calls());
    }

    // --- a sale ---------------------------------------------------------------------------------------------------

    /** A term from the first connection is a deadline here, by the clock of the panel's host. */
    public function testASaleLandsAsThePlanSaysAndHandsOverThePeersFile(): void
    {
        $service = $this->sold();

        self::assertSame(['amir_1', null, 30 * self::GIB, SubscriptionStatus::Active], [$service->remote_name, $service->subscription_url, $service->traffic_limit_bytes, $service->status]);
        self::assertSame('2027-01-27 12:00:00', $service->expires_at?->format('Y-m-d H:i:s'));
        self::assertSame([['total_data', '30'], ['date', '2027-01-27 15:30:00']], $this->jobs());
        $notes = $this->peer()['notes'];
        self::assertIsString($notes);
        self::assertStringStartsWith('[shop:1 quota=32212254720 end=2027-01-27T12:00:00Z', $notes);
        self::assertStringContainsString('state=on]', $notes);
        self::assertStringContainsString('4242', $notes, 'the shop\'s comment beside it');

        [$name, $text] = self::fileOf($service);
        self::assertSame('amir_1.conf', $name);
        self::assertStringStartsWith("[Interface]\nPrivateKey = ", (string) $text);
        self::assertStringContainsString('Endpoint = vpn.example.com:51820', (string) $text);
    }

    public function testANameIsMadeToFitTheAppAndItsFileIsCalledSo(): void
    {
        $server = $this->dashboard();
        $service = $this->buy($this->customer(['username' => 'amirhosseinrezaei', 'telegram_id' => 4242]), $this->month($server), $server)->refresh()->subscription()->sole();

        self::assertLessThanOrEqual(15, strlen($service->remote_name));
        self::assertSame("{$service->remote_name}.conf", self::fileOf($service)[0]);
        self::assertNotNull($this->provider($server)->findClient($service->remote_name));
    }

    public function testANameAnotherPeerHasGivesWayToTheNext(): void
    {
        $this->panel->put('amir_1');
        $service = $this->sold();

        self::assertSame('amir_2', $service->remote_name);
        self::assertSame(1, count(array_keys($this->panel->writes(), 'POST addPeers', true)));
    }

    /** Two sales in one moment on one address: the peer goes, the money stays with the order, its next try delivers. */
    public function testASaleThatGotAnAddressTwiceIsTakenBackAndDeliveredByItsNextTry(): void
    {
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call): void {
            if ($call === 'POST updatePeerSettings') {
                $panel->meanwhile = null;
                $panel->put('sara_1', ['allowed_ip' => '10.8.0.2/32']);
            }
        };
        $order = $this->paid();

        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        self::assertStringContainsString('یک آدرس داد', (string) $order->diagnosis);
        self::assertSame(['sara_1'], array_values(array_column($this->panel->peers['wg0'], 'name')), 'nothing of it is left');

        $this->service(OrderActions::class)->retry(Order::query()->findOrFail($order->id));
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status);
        self::assertCount(2, $this->panel->peers['wg0']);
    }

    /** The panel made the peer and its answer was lost: a peer without its limits is no sale, and is not kept. */
    public function testASaleWhoseCreateGotNoAnswerLeavesNoPeerWithoutLimits(): void
    {
        $this->panel->failing('POST addPeers', PanelFailures::curl(PanelFailures::TIMEOUT), done: true);
        $order = $this->paid();

        self::assertSame([OrderStatus::Failed, 0], [$order->refresh()->status, Subscription::query()->count()]);
        self::assertSame([], $this->panel->peers['wg0'], 'taken back');

        $this->service(OrderActions::class)->retry(Order::query()->findOrFail($order->id));
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status);
        self::assertCount(1, $this->panel->peers['wg0']);
        self::assertSame([['total_data', '30'], ['date', '2027-01-27 15:30:00']], $this->jobs());
    }

    // --- a renewal ------------------------------------------------------------------------------------------------

    public function testARenewalOfARunningServiceMovesItsEnd(): void
    {
        $service = $this->sold();
        Carbon::setTestNow('2027-01-17 12:00:00');
        $this->panel->use('amir_1', 1, 2);
        $this->renew($service);

        self::assertCount(1, $this->panel->peers['wg0']);
        $jobs = $this->jobs();
        self::assertCount(2, $jobs, 'the old ones are gone');
        self::assertSame($service->expires_at?->copy()->addSeconds(self::OFFSET)->format('Y-m-d H:i:s'), $jobs[array_search('date', array_column($jobs, 0), true)][1]);
        self::assertGreaterThan('2027-02-10', $service->expires_at?->format('Y-m-d'));
        self::assertSame(SubscriptionStatus::Active, $service->status);
    }

    /** Used up, the panel shut it out, and half an hour later has no job of it any more. */
    public function testARenewalLetsInAServiceThatUsedItsTrafficUpAndOneThatEnded(): void
    {
        foreach (['used up', 'ended'] as $case) {
            $this->panel->peers = $this->panel->restricted = $this->panel->jobs = [];
            Carbon::setTestNow('2026-12-28 12:00:00');
            $service = $this->sold();
            $case === 'ended' ? Carbon::setTestNow('2027-01-28 12:00:00') : $this->panel->use($service->remote_name, 10, 21);
            $this->panel->runJobs();
            $this->panel->dropStaleJobs();
            self::assertCount(1, $this->panel->restricted['wg0'], $case);
            $this->service(ProvisioningService::class)->syncServer($service->server->refresh());
            self::assertSame(SubscriptionStatus::Expired, $service->refresh()->status, $case);

            $this->renew($service);

            self::assertSame([[], 1], [$this->panel->restricted['wg0'], count($this->panel->peers['wg0'])], "{$case}: in again");
            self::assertSame(SubscriptionStatus::Active, $service->status, $case);
            self::assertGreaterThan($service->usedBytes(), $service->traffic_limit_bytes, "{$case}: with traffic to use");
            self::assertSame([['total_data', (string) intdiv($service->traffic_limit_bytes, self::GIB)], ['date', $service->expires_at?->copy()->addSeconds(self::OFFSET)->format('Y-m-d H:i:s')]], $this->jobs(), "{$case}: held to what the shop now says");
        }
    }

    /** The panel says of the old end's job that it has none, and has it: the renewal does not leave it in force. */
    public function testARenewalWhoseOldJobIsStillListedDeletesItOnceMore(): void
    {
        $service = $this->sold();
        Carbon::setTestNow('2027-01-17 12:00:00');
        $this->panel->failing('DELETE PeerScheduleJob', FakeDashboard::said('Job does not exist'));
        $this->renew($service);

        self::assertCount(2, $this->jobs());
        self::assertNotContains(['date', '2027-01-27 15:30:00'], $this->jobs());
    }

    /** The panel fails before the shop wrote down what it renewed: the service is as it was, and the next try is whole. */
    public function testARenewalThatBreaksOffBeforeItsNotesIsMadeByTheNextTryOnce(): void
    {
        $service = $this->sold();
        Carbon::setTestNow('2027-01-17 12:00:00');
        $this->service(WalletService::class)->credit($service->user, '120000.00', 'test');
        $order = $this->service(OrderService::class)->createRenewal($service->user, $service, $service->plan ?? self::fail('no plan'));
        $this->panel->failing('POST updatePeerSettings', PanelFailures::curl(PanelFailures::TIMEOUT));
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertSame(OrderStatus::Failed, $order->refresh()->status);
        $this->service(ProvisioningService::class)->syncServer($service->server->refresh());
        self::assertSame('2027-01-27 12:00:00', $service->refresh()->expires_at?->format('Y-m-d H:i:s'), 'as it was');
        self::assertContains(['date', '2027-01-27 15:30:00'], $this->jobs(), '… and held to that');

        $this->service(OrderActions::class)->retry(Order::query()->findOrFail($order->id));
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status);
        $jobs = $this->jobs();
        self::assertCount(2, $jobs);
        $service->refresh();
        self::assertSame($service->expires_at?->copy()->addSeconds(self::OFFSET)->format('Y-m-d H:i:s'), $jobs[array_search('date', array_column($jobs, 0), true)][1]);
        self::assertLessThan('2027-02-27', $service->expires_at?->format('Y-m-d'), 'renewed once');
    }

    // --- switches, a reset, a delete, a new link ------------------------------------------------------------------

    public function testAServiceIsSwitchedOffAndOnWithItsLimits(): void
    {
        $service = $this->sold();
        $provisioning = $this->service(ProvisioningService::class);

        self::assertTrue($provisioning->setEnabled($service, false));
        self::assertSame([SubscriptionStatus::Disabled, 1], [$service->refresh()->status, count($this->panel->restricted['wg0'])]);
        $this->panel->dropStaleJobs();
        self::assertSame([], $this->panel->jobs);

        self::assertTrue($provisioning->setEnabled($service, true));
        self::assertSame([SubscriptionStatus::Active, 1], [$service->refresh()->status, count($this->panel->peers['wg0'])]);
        self::assertSame([['total_data', '30'], ['date', '2027-01-27 15:30:00']], $this->jobs());
    }

    /** Somebody edited the shop's record in the notes: support must be able to stop the service all the same. */
    public function testAServiceWhoseRecordIsBrokenIsSwitchedOffAllTheSame(): void
    {
        $service = $this->sold();
        $this->panel->peers['wg0'][array_key_first($this->panel->peers['wg0'])]['notes'] = '[shop:1 quota=thirty]';

        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, false));
        self::assertSame([SubscriptionStatus::Disabled, 1], [$service->refresh()->status, count($this->panel->restricted['wg0'])]);
    }

    /** The panel's code fails on the deletion of a peer that is shut out: it is let in for it. */
    public function testAServiceIsDeletedWhetherItIsInOrOut(): void
    {
        $provisioning = $this->service(ProvisioningService::class);
        foreach ([false, true] as $out) {
            $service = $this->sold();
            if ($out) {
                $provisioning->setEnabled($service, false);
            }
            self::assertTrue($provisioning->delete($service->refresh()));
            self::assertSame([[], []], [$this->panel->peers['wg0'], $this->panel->restricted['wg0'] ?? []]);
        }
        self::assertSame(0, Subscription::query()->count());
    }

    public function testATrafficResetStartsTheCountAfreshUnderTheSameLimits(): void
    {
        $service = $this->sold();
        $this->panel->use('amir_1', 1, 2);
        $this->provider($service->server)->resetClientTraffic('amir_1');
        $this->service(ProvisioningService::class)->syncServer($service->server->refresh());

        self::assertSame([0, 30 * self::GIB], [$service->refresh()->usedBytes(), $service->traffic_limit_bytes]);
        self::assertSame([['total_data', '30'], ['date', '2027-01-27 15:30:00']], $this->jobs());
    }

    public function testANewLinkIsRefusedAndNothingIsSent(): void
    {
        $service = $this->sold();
        self::assertFalse($this->service(ProviderRegistry::class)->capabilities($service->server)->linkRotation);
        $writes = $this->panel->writes();
        $refused = null;
        try {
            $this->provider($service->server)->rotateClientCredentials('amir_1');
        } catch (UnsupportedOperationException $refused) {
        }
        self::assertStringContainsString('public key', $refused instanceof UnsupportedOperationException ? $refused->getMessage() : '');
        self::assertSame($writes, $this->panel->writes());
        // From the customer's own door, which offers none.
        $this->bearer($this->customerSession($this->amir()));
        $response = $this->postJson($this->storeApi($this->website(), "/subscriptions/{$service->id}/rotate-link"));
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('لینک', (string) $response->getBody());
        self::assertSame($writes, $this->panel->writes());
    }

    // --- the sync -------------------------------------------------------------------------------------------------

    public function testASyncReadsTheUsageAndPutsBackTheJobsThePanelLost(): void
    {
        $service = $this->sold();
        $provisioning = $this->service(ProvisioningService::class);
        $this->panel->use('amir_1', 1, 4);
        $provisioning->syncServer($service->server->refresh());
        self::assertSame([self::GIB, 4 * self::GIB, SubscriptionStatus::Active], [$service->refresh()->upload_bytes, $service->download_bytes, $service->status]);

        // The configuration did not load for half an hour: every job of its peers is gone.
        $this->panel->jobs = [];
        Carbon::setTestNow(Carbon::now()->addHour());
        $provisioning->syncServer($service->server->refresh());
        self::assertSame([['total_data', '30'], ['date', '2027-01-27 15:30:00']], $this->jobs());
        self::assertSame([30 * self::GIB, '2027-01-27 12:00:00'], [$service->refresh()->traffic_limit_bytes, $service->expires_at?->format('Y-m-d H:i:s')]);

        // So the panel ends it when its time comes, and the next sync says so.
        Carbon::setTestNow('2027-01-27 12:00:01');
        $this->panel->runJobs();
        self::assertCount(1, $this->panel->restricted['wg0']);
        $provisioning->syncServer($service->server->refresh());
        self::assertSame(SubscriptionStatus::Expired, $service->refresh()->status);
    }

    /**
     * The panel lost its jobs, and its customer renews while the sync puts the old ones back: the renewal stands, whole as
     * that sync ends — also where it keeps the quota, and with it the job just put back.
     */
    public function testARenewalDuringTheSyncsRepairStands(): void
    {
        foreach (['used up' => [10, 21, 1], 'ended, its quota the same' => [1, 1, 2]] as $case => [$up, $down, $nth]) {
            $this->panel->peers = $this->panel->restricted = $this->panel->jobs = [];
            Carbon::setTestNow('2026-12-28 12:00:00');
            $service = $this->sold();
            $this->panel->use($service->remote_name, $up, $down);
            $this->panel->jobs = [];
            Carbon::setTestNow('2027-01-28 12:00:00');
            $made = 0;
            $this->panel->meanwhile = function (FakeDashboard $panel, string $call) use ($service, $nth, &$made): void {
                if ($call === 'POST PeerScheduleJob' && ++$made === $nth) {
                    $panel->meanwhile = null;
                    $this->renew(Subscription::query()->findOrFail($service->id));
                }
            };
            $provisioning = $this->service(ProvisioningService::class);
            $provisioning->syncServer($service->server->refresh());
            self::assertSame($nth, $made, $case);
            $this->panel->runJobs();
            $jobs = $this->jobs();
            $provisioning->syncServer($service->server->refresh());

            self::assertSame([SubscriptionStatus::Active, '2027-02-27 12:00:00'], [$service->refresh()->status, $service->expires_at?->format('Y-m-d H:i:s')], $case);
            self::assertCount(1, $this->panel->peers['wg0'], "{$case}: in");
            self::assertEqualsCanonicalizing([['total_data', (string) intdiv($service->traffic_limit_bytes, self::GIB)], ['date', '2027-02-27 15:30:00']], $jobs, $case);
        }
    }

    public function testAServiceIsGoneOnlyWhenThePanelReallyHasNoPeerOfIt(): void
    {
        $service = $this->sold();
        $provisioning = $this->service(ProvisioningService::class);
        $peers = $this->panel->peers;
        $reads = 0;
        $this->panel->meanwhile = static function (FakeDashboard $panel, string $call) use (&$reads, $peers): void {
            if ($call === 'GET getWireguardConfigurationInfo') {
                // Its list read as it is filled anew: empty the first two times.
                $panel->peers = $reads++ === 1 ? ['wg0' => [FakeDashboard::peerKey(9) => ['id' => FakeDashboard::peerKey(9), 'name' => 'x'] + current($peers['wg0'])]] : ($reads < 3 ? ['wg0' => []] : $peers);
            }
        };
        $provisioning->syncServer($service->server->refresh());
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);

        $this->panel->meanwhile = null;
        $this->panel->peers = ['wg0' => []];
        $provisioning->syncServer($service->server->refresh());
        self::assertSame(SubscriptionStatus::Deleted, $service->refresh()->status);
    }

    /**
     * The panel lists a tunnel only once it loaded its file, and never says whether one it does not list was deleted. So
     * its services stay as they were while it is missing, whatever its owner reads of the server meanwhile and however
     * often — listed as sold on before that or not —, and are read again when it is back.
     */
    public function testNothingReadOfAServerMakesTheServicesOfAMissingTunnelDeleted(): void
    {
        $service = $this->sold();
        $server = $service->server;
        $provisioning = $this->service(ProvisioningService::class);
        $this->panel->configurations['wg1'] = $this->panel->configurations['wg0'];
        $whole = $this->panel->configurations;
        $actions = ['its inbounds' => "/api/admin/servers/{$server->id}/inbounds/sync", 'its check' => "/api/admin/servers/{$server->id}/test"];
        foreach ([true, false] as $isUp) {
            foreach ($actions as $action => $path) {
                $case = $action . ($isUp ? '' : ', its tunnel down as it was last listed');
                $this->panel->configurations = $whole;
                $this->panel->configurations['wg0']['Status'] = $isUp;
                self::assertSame(200, $this->postJson($path)->getStatusCode());
                foreach ([['wg1' => $whole['wg1']], []] as $loaded) {
                    $this->panel->configurations = $loaded;
                    foreach ([5, 5, 600] as $seconds) {
                        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
                        self::assertSame($loaded === [] && $action === 'its inbounds' ? 502 : 200, $this->postJson($path)->getStatusCode());
                        $failure = null;
                        try {
                            $provisioning->syncServer($server->refresh());
                        } catch (ProviderException $failure) {
                        }
                        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status, $case);
                    }
                    self::assertSame($loaded === [], $failure !== null && $server->refresh()->last_error !== null, 'a panel that lists none is out of reach, and its owner told');
                }
            }
        }
        $this->panel->configurations = $whole;
        $this->panel->use('amir_1', 1, 2);
        $provisioning->syncServer($server->refresh());
        self::assertSame([SubscriptionStatus::Active, 3 * self::GIB], [$service->refresh()->status, $service->usedBytes()]);
    }

    /**
     * A tunnel its owner deleted for good: a service of it is deleted from the shop alone, or — each of them, whoever's
     * and however it is paid — read as gone once the panel has a tunnel by that name again, without them.
     */
    public function testTheServicesOfATunnelItsOwnerDeletedCanBeLetGo(): void
    {
        [$one, $other] = [$this->sold(), $this->sold()];
        $server = $one->server;
        $this->panel->configurations['wg1'] = $this->panel->configurations['wg0'];
        $whole = $this->panel->configurations;
        $this->panel->peers = $this->panel->jobs = [];
        $this->panel->configurations = ['wg1' => $whole['wg1']];

        $path = "/api/admin/subscriptions/{$one->id}/delete";
        $response = $this->postJson($path, ['leave_panel' => false]);
        self::assertSame(502, $response->getStatusCode(), 'no delete is claimed that nobody could make');
        self::assertStringContainsString('wg0', (string) json_encode($this->decode($response), JSON_UNESCAPED_UNICODE), 'which tunnel');
        self::assertSame(204, $this->postJson($path, ['leave_panel' => true])->getStatusCode());
        self::assertNull(Subscription::query()->find($one->id));

        $this->panel->configurations = $whole;
        $this->panel->configurations['wg0']['Status'] = false;
        $this->service(ProvisioningService::class)->syncServer($server->refresh());
        self::assertSame(SubscriptionStatus::Deleted, $other->refresh()->status);
    }

    /**
     * A peer that lost its limits runs without them until a read puts them back, and only a server with an active service
     * is read by itself: so it is never "used up" or "ended" before that, whoever looks first and whatever fails.
     */
    public function testAServiceThatLostItsLimitsStaysInTheSyncsRoundUntilTheyAreBack(): void
    {
        $cases = [
            'nobody looks' => static fn() => null,
            'the repair gets no answer once' => fn() => $this->panel->failing('POST PeerScheduleJob', PanelFailures::curl(PanelFailures::TIMEOUT)),
            'its customer looks first' => function (Subscription $service): void {
                $failure = null;
                try {
                    $this->service(ProvisioningService::class)->look($service);
                } catch (ServiceNotReadException $failure) {
                }
                self::assertNotNull($failure, 'not shown as ended while its peer is in');
            },
        ];
        foreach ($cases as $case => $happens) {
            foreach (['its traffic' => [10, 25, '2026-12-28 13:00:00'], 'its time' => [1, 1, '2027-01-28 12:00:00']] as $past => [$up, $down, $now]) {
                $this->panel->peers = $this->panel->restricted = $this->panel->jobs = [];
                Carbon::setTestNow('2026-12-28 12:00:00');
                $service = $this->sold();
                $this->panel->use($service->remote_name, $up, $down);
                $this->panel->jobs = [];
                Carbon::setTestNow($now);
                $happens($service);
                self::assertSame(SubscriptionStatus::Active, $service->refresh()->status, "{$case}, past {$past}");

                for ($turn = 0; $turn < 2; $turn++) {
                    $this->service(SyncSubscriptionsTask::class)->run();
                    $this->panel->runJobs();
                    self::assertNull($service->server->refresh()->last_error, 'one peer\'s failure is not its server\'s');
                    Carbon::setTestNow(Carbon::now()->addMinutes(15));
                }
                self::assertNotSame(SubscriptionStatus::Active, $service->refresh()->status, "{$case}, past {$past}");
                self::assertCount(1, $this->panel->restricted['wg0'] ?? [], "{$case}, past {$past}: shut out");
            }
        }
    }

    /** One record nobody can read holds up no other service of its server. */
    public function testASyncReadsTheOthersBesideARecordOfAMomentThatIsNone(): void
    {
        $broken = $this->sold();
        $other = $this->sold();
        $notes = $this->peer()['notes'];
        self::assertIsString($notes);
        $this->panel->peers['wg0'][array_key_first($this->panel->peers['wg0'])]['notes'] = str_replace('until=2027-01-27', 'until=2027-02-31', $notes);
        $this->panel->use($other->remote_name, 1, 2);
        $this->service(ProvisioningService::class)->syncServer($broken->server->refresh());

        self::assertSame([SubscriptionStatus::Active, 3 * self::GIB], [$broken->refresh()->status, $other->refresh()->usedBytes()]);
    }

    /** A record nobody can read is a failure about that service alone: neither gone, nor unlimited. */
    public function testASyncLeavesAServiceWhoseRecordIsBrokenAsItWas(): void
    {
        $service = $this->sold();
        $this->panel->peers['wg0'][array_key_first($this->panel->peers['wg0'])]['notes'] = '[shop:1 quota=thirty]';
        $this->service(ProvisioningService::class)->syncServer($service->server->refresh());

        self::assertSame([SubscriptionStatus::Active, 30 * self::GIB], [$service->refresh()->status, $service->traffic_limit_bytes]);
        self::assertNull($service->server->refresh()->last_error);
        $failure = null;
        try {
            $this->provider($service->server)->findClient('amir_1');
        } catch (ProviderException $failure) {
        }
        self::assertNotNull($failure);
    }

    // --- helpers --------------------------------------------------------------------------------------------------

    /** A WGDashboard as the form leaves it: checked, serving no links, handing over configs, its tunnel synced. */
    private function dashboard(): Server
    {
        $server = Server::query()->where('driver', 'wgdashboard')->first();
        if ($server === null) {
            $server = $this->panelServer('WD', ['driver' => 'wgdashboard', 'base_url' => self::ADDRESS, 'api_token' => FakeDashboard::KEY, 'serves_subscriptions' => false, 'meta' => ['delivery' => 'configs']]);
            $this->inbound($server, 'wg0', ['tag' => 'wg0', 'remark' => 'wg0 (WireGuard)', 'protocol' => 'wireguard', 'port' => 51820]);
        }

        return $server;
    }

    private function amir(): User
    {
        return User::query()->where('telegram_id', 4242)->first() ?? $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
    }

    /** A month of 30 GB, sold on `$server`. */
    private function month(Server $server): Plan
    {
        return Plan::query()->first() ?? $this->plan(['traffic_gb' => 30, 'duration_hours' => 720], $server);
    }

    /** A service of Amir's, bought and delivered. */
    private function sold(): Subscription
    {
        $server = $this->dashboard();

        return $this->buy($this->amir(), $this->month($server), $server)->refresh()->subscription()->sole();
    }

    /** An order of Amir's paid from his wallet, whatever became of its delivery. */
    private function paid(): Order
    {
        $server = $this->dashboard();
        $plan = $this->month($server);
        $this->service(WalletService::class)->credit($this->amir(), $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($this->amir(), $plan, $server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order;
    }

    private function provider(Server $server): ProviderInterface
    {
        return $this->service(ProviderRegistry::class)->forServer($server);
    }

    /** @return array<string, mixed> The first peer that is in */
    private function peer(): array
    {
        return array_values($this->panel->peers['wg0'])[0] ?? self::fail('no peer is in');
    }

    /** @return list<array{string|null, string|null}> The field and value of each job on the panel */
    private function jobs(): array
    {
        return array_values(array_map(static fn(array $job): array => [$job['Field'], $job['Value']], $this->panel->jobs));
    }

    /** @return array{string|null, string|null} The name and the text of the one file the service keeps */
    private static function fileOf(Subscription $service): array
    {
        $configs = $service->refresh()->configs ?? [];
        self::assertCount(1, $configs);
        $file = ConfigFile::read($configs[0]);

        return [$file?->name, $file?->text];
    }

    /**
     * A WGDashboard server's form as the screen sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = []): array
    {
        return $overrides + ['driver' => 'wgdashboard', 'name' => 'WD', 'base_url' => self::ADDRESS, 'auth_mode' => 'token', 'api_token' => FakeDashboard::KEY, 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }
}

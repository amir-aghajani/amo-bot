<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Exceptions\ValidationException;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Subscriptions\Enums\ClientNameMode;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ChangeUnsureException;
use App\Modules\Subscriptions\Exceptions\ServiceClaimRefusedException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ClientNaming;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceClaims;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\PanelFailures;
use Tests\Unit\Providers\XPanel\FakeXPanel;

/**
 * An X-Panel through the generic code, against a panel that keeps what it is sent (FakeXPanel): added on the servers
 * screen, where it starts by handing over the username and password; sold, renewed, switched, given a new password,
 * reset, claimed and deleted — with its ends at Tehran's midnight, its refusals that are a 200, and the answers lost on
 * the way. Nothing outside the connector knows which panel it is.
 */
final class XPanelConnectorTest extends HttpTestCase
{
    private const ADDRESS = 'https://xp.example:8082';
    private const GIB = 1024 ** 3;

    private FakeXPanel $panel;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 12:00:00');
        $this->loginAsAdmin();
        $this->panel = $this->outgoingFake(FakeXPanel::class);
    }

    // --- the servers screen ---------------------------------------------------------------------------------------

    public function testAServerJustAddedIsReadyToSellItsUsernamesAndPasswords(): void
    {
        $response = $this->postJson('/api/admin/servers', self::form(['base_url' => self::ADDRESS . '/', 'customer_host' => 'SSH.example.com']));
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode(), (string) json_encode($data));
        self::assertTrue($data['probe']['ok'], (string) json_encode($data['probe']));
        self::assertSame('X-Panel', $data['server']['driver_label']);
        self::assertSame(['GET /api/{token}/user/connection-test-0', 'GET /api/{token}/online'], $this->panel->calls());

        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertSame([Delivery::Credentials, 'ssh.example.com'], [$server->delivery(), $server->meta['customer_host'] ?? null]);
        self::assertNotSame(FakeXPanel::TOKEN, $server->getRawOriginal('api_token'), 'stored encrypted');
        self::assertStringNotContainsString(FakeXPanel::TOKEN, (string) json_encode($data));

        // Straight from the form to a sale: nothing else to choose.
        $service = $this->sold($server);
        self::assertSame($this->panel->row('xp_amir_1')['password'], $service->credentials?->password);
    }

    public function testTheFormRefusesWhatIsNoHostNoTokenAndNoAddress(): void
    {
        foreach ([
            'customer_host' => ['customer_host' => 'https://ssh.example.com:22'],
            'api_token' => ['api_token' => 'short'],
            'base_url' => ['base_url' => self::ADDRESS . '/cp/login'],
        ] as $field => $wrong) {
            $response = $this->postJson('/api/admin/servers', self::form($wrong));
            self::assertSame(422, $response->getStatusCode(), $field);
            self::assertSame([$field], array_keys($this->decode($response)['errors']), $field);
        }
        self::assertSame([0, []], [Server::query()->count(), $this->panel->calls()]);
    }

    public function testTheCheckSaysWhyAPanelWillNotDo(): void
    {
        foreach ([
            'a token or an address not taken, said with a 200' => [FakeXPanel::refusal(), 0, 'مجاز'],
            'another site' => [new Response(200, ['Content-Type' => 'text/html'], '<title>Welcome</title>'), 0, 'پورت'],
            'a panel from before the calls it needs' => [FakeXPanel::json(['message' => 'The route could not be found.'], 404), 1, '3.9.7'],
        ] as $case => [$answer, $nth, $says]) {
            $this->panel->fail($answer, $nth);
            $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

            self::assertFalse($probe['ok'], $case);
            self::assertStringContainsString($says, $probe['error'], $case);
        }
        self::assertSame(0, Server::query()->count());
    }

    // --- a sale ---------------------------------------------------------------------------------------------------

    /** A plan from the first connection: the panel waits, a day more in it, and a sync learns the end it set. */
    public function testASaleLandsAsThePlanSaysAndASyncReadsItsUsageAndItsEnd(): void
    {
        $server = $this->server();
        $service = $this->sold($server, ['ip_limit' => 2]);

        self::assertSame(['POST /api/adduser', 'GET /api/{token}/user/xp_amir_1'], $this->panel->calls());
        $row = $this->panel->row('xp_amir_1');
        self::assertSame(['30720', '2', '31', '', '4242 | amir', 'active'], [$row['traffic'], $row['multiuser'], $row['date_one_connect'], $row['start_date'], $row['desc'], $row['status']]);
        self::assertSame(['xp_amir_1', 'xp_amir_1', $row['password'], null, 2], [$service->remote_name, $service->credentials?->username, $service->credentials?->password, $service->expires_at, (int) $service->ip_limit]);

        $this->panel->connects('xp_amir_1');
        $this->panel->users[0]['total'] = '5120';
        $this->service(ProvisioningService::class)->syncServer($server->refresh());

        $service->refresh();
        self::assertSame(5 * self::GIB, $service->usedBytes());
        self::assertSame('2027-01-27 20:30:00', self::end($service), '31 dates on, at Tehran\'s midnight: no less than thirty days');
        self::assertSame(SubscriptionStatus::Active, $service->status);
    }

    public function testWhatTheCustomerIsHandedIsWhatTheServerDelivers(): void
    {
        $login = $this->sold($this->server());
        $password = $this->panel->row('xp_amir_1')['password'];
        $handed = implode("\n", $this->service(ServiceCard::class)->delivery($login, BotText::PaySuccess)->messages);
        self::assertStringContainsString('<code>xp_amir_1</code>', $handed);
        self::assertStringContainsString("<code>{$password}</code>", $handed);

        $this->panel->users = [];
        $configs = $this->sold($this->server(['meta' => ['delivery' => 'configs', 'customer_host' => 'ssh.example.com']]), customer: 'sara');
        $password = $this->panel->row('xp_sara_1')['password'];
        $links = array_map(static fn(int $port): string => "ssh://xp_sara_1:{$password}@ssh.example.com:{$port}/#xp_sara_1", [22, 444, 2083]);
        self::assertSame($links, $configs->configs, 'read as it is sold, on the customers\' host');
        $handed = implode("\n", $this->service(ServiceCard::class)->delivery($configs, BotText::PaySuccess)->messages);
        foreach ($links as $link) {
            self::assertStringContainsString($link, $handed);
        }
    }

    /** The shop's pattern by the Telegram id: a Linux account begins with a letter, and the shop's under its prefix. */
    public function testANameThatBeginsWithADigitIsSoldUnderThePrefix(): void
    {
        $this->botSettings('client_names', ['name_pattern' => '{tg_id}_{n}']);

        $service = $this->sold($this->server());

        self::assertSame('xp_4242_1', $service->remote_name);
        self::assertSame('active', $this->panel->row('xp_4242_1')['status']);
    }

    /**
     * The panel sets the password of an account the server has by the name asked, and deletes it with its home at the
     * service's end: neither a name a buyer types nor their Telegram username may be one.
     */
    public function testNoBuyersNameIsAnAccountTheOwnersServerHas(): void
    {
        $this->botSettings('client_names', ['name_custom' => true, 'name_pattern' => '{username}_{n}']);
        $server = $this->server();
        $this->panel->accounts += ['ubuntu' => 'the owner\'s', 'deploy_1' => 'the owner\'s'];
        $owners = $this->panel->accounts;

        $typed = $this->service(ClientNaming::class)->requested(ClientNameMode::Custom, 'ubuntu', $server);
        self::assertSame('xp_ubuntu', $typed);
        $buyer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $plan = $this->plan([], $server);
        $this->service(WalletService::class)->credit($buyer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($buyer, $plan, $server);
        $order->forceFill(['client_name' => $typed])->save();
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());
        $named = Subscription::query()->findOrFail($order->refresh()->subscription_id);
        $patterned = $this->sold($server, customer: 'deploy');

        self::assertSame(['xp_ubuntu', 'xp_deploy_1'], [$named->remote_name, $patterned->remote_name]);
        foreach ([$named, $patterned] as $service) {
            self::assertTrue($this->service(ProvisioningService::class)->delete($service));
        }
        self::assertSame($owners, $this->panel->accounts, 'the server\'s own as they were, through a sale and a delete');
    }

    /** The panel counts no connection of a name that holds «root»: a buyer by one would be held to no number of devices. */
    public function testNoNameHoldsTheWordThatHidesItFromTheDeviceLimit(): void
    {
        $this->botSettings('client_names', ['name_custom' => true]);
        $server = $this->server();

        foreach (['groot', 'ROOT', 'xp_root1'] as $typed) {
            $refused = null;
            try {
                $this->service(ClientNaming::class)->requested(ClientNameMode::Custom, $typed, $server);
            } catch (ValidationException $refused) {
            }
            self::assertSame(['client_name' => [ClientNaming::PANEL_REFUSES]], $refused?->errors(), "{$typed}: refused before it is paid for");
        }

        $service = $this->sold($server, ['ip_limit' => 2], 'groot');
        self::assertSame('xp_g_1', $service->remote_name);
        self::assertSame('2', $this->panel->row('xp_g_1')['multiuser']);
    }

    /** A service named as its old server took it: the new account goes under the prefix, whatever it was called. */
    public function testAServiceMovedHereIsGivenANameUnderThePrefix(): void
    {
        $service = $this->running($this->server(['name' => 'OLD', 'base_url' => 'https://old.example:8082']), ['username' => 'deploy']);
        $service->forceFill(['remote_name' => 'deploy'])->save();

        $this->service(ProvisioningService::class)->move($service, $this->server()->refresh(), leavePrevious: true);

        self::assertSame('xp_amir_1', $service->refresh()->remote_name);
        self::assertSame(['deploy', 'xp_amir_1'], array_column($this->panel->users, 'username'));
        self::assertSame($this->panel->row('xp_amir_1')['password'], $service->credentials?->password);
    }

    public function testANameTakenOnThePanelGivesWayToTheNext(): void
    {
        $this->panel->has(['username' => 'xp_amir_1', 'password' => 'THE-OWNERS-OWN']);

        $service = $this->sold($this->server());

        self::assertSame('xp_amir_2', $service->remote_name);
        self::assertSame('THE-OWNERS-OWN', $this->panel->row('xp_amir_1')['password'], 'the other user as it was');
    }

    public function testASaleWhoseAnswerWasLostKeepsTheUserThePanelMade(): void
    {
        $server = $this->server();
        $this->panel->lose(PanelFailures::curl(PanelFailures::TIMEOUT));

        $service = $this->sold($server);

        self::assertCount(1, $this->panel->users, 'looked for, never made again');
        self::assertSame(['xp_amir_1', $this->panel->row('xp_amir_1')['password']], [$service->remote_name, $service->credentials?->password]);
        self::assertCount(1, array_keys($this->panel->calls(), 'POST /api/adduser', true));
    }

    /** The refusal is a page with a 200: read as a success, the customer would have paid for nothing. */
    public function testASaleThePanelRefusesWithA200Fails(): void
    {
        $server = $this->server();
        $this->panel->fail(FakeXPanel::refusal());

        $order = $this->paid($server);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertSame([0, []], [Subscription::query()->count(), $this->panel->users]);
        self::assertSame(['POST /api/adduser'], $this->panel->calls(), 'no other name is tried');
        self::assertNotNull($server->refresh()->last_error);
    }

    // --- a renewal ------------------------------------------------------------------------------------------------

    public function testARunningServiceIsRenewedWithAllElseAsItWas(): void
    {
        $server = $this->server();
        $service = $this->running($server, ['email' => 'a@example.com'], '1024');
        $password = $this->panel->row()['password'];

        $this->renew($service);

        $row = $this->panel->row();
        self::assertSame(['active', $password, 'a@example.com', '1'], [$row['status'], $row['password'], $row['email'], $row['multiuser']]);
        self::assertSame($row['end_date'], $service->expires_at?->setTimezone('Asia/Tehran')->format('Y-m-d'), 'the shop keeps the end the panel has');
        self::assertGreaterThan('2027-01-20', $row['end_date']);
        self::assertSame(SubscriptionStatus::Active, $service->status);
    }

    public function testAnEndedServiceIsRenewedFromNowWithItsTrafficAnew(): void
    {
        $server = $this->server();
        $service = $this->running($server, ['status' => 'expired', 'end_date' => '2026-12-20'], '20000', ['status' => SubscriptionStatus::Expired, 'expires_at' => Carbon::parse('2026-12-19 20:30:00'), 'ended_at' => Carbon::parse('2026-12-19 20:30:00')]);

        $this->renew($service);

        $row = $this->panel->row();
        self::assertSame(['active', '0', '30720', '2027-01-28'], [$row['status'], $row['total'], $row['traffic'], $row['end_date']]);
        self::assertSame([SubscriptionStatus::Active, '2027-01-27 20:30:00', 0], [$service->status, self::end($service), $service->usedBytes()]);
        $this->panel->minute();
        self::assertSame('active', $this->panel->row()['status'], 'the panel leaves it on');
    }

    /** The panel cannot lengthen a wait: the renewed service must have both terms all the same, connected or not. */
    public function testAServiceStillWaitingIsRenewedWithoutLosingTime(): void
    {
        $service = $this->sold($this->server());
        self::assertNull($service->expires_at);

        $this->renew($service);

        $this->panel->connects('xp_amir_1');
        $row = $this->panel->row('xp_amir_1');
        self::assertGreaterThanOrEqual('2027-02-26', $row['end_date'], 'sixty days, whether or not it has connected');
        $this->service(ProvisioningService::class)->syncServer($service->server->refresh());
        self::assertSame($row['end_date'], $service->refresh()->expires_at?->setTimezone('Asia/Tehran')->format('Y-m-d'));
    }

    /** An edit sends the whole user: one not read must not be sent, or it would be emptied. */
    public function testARenewalWhoseReadFailsSendsNoWrite(): void
    {
        $service = $this->running($this->server(), ['end_date' => '2027-01-10']);
        $before = $this->panel->row();
        $this->panel->fail(PanelFailures::curl(PanelFailures::TIMEOUT))->fail(PanelFailures::curl(PanelFailures::TIMEOUT), 1);
        $plan = $service->plan ?? self::fail('no plan');
        $this->service(WalletService::class)->credit($service->user, $plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($service->user, $service, $plan);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        self::assertNotSame(OrderStatus::Fulfilled, $order->refresh()->status);
        self::assertSame([], $this->writes());
        self::assertSame($before, $this->panel->row());
    }

    // --- a service's life -----------------------------------------------------------------------------------------

    public function testAServiceIsSwitchedOffAndOnAgain(): void
    {
        $service = $this->sold($this->server());

        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, false));
        self::assertSame(['deactive', SubscriptionStatus::Disabled], [$this->panel->row('xp_amir_1')['status'], $service->refresh()->status]);

        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, true));
        self::assertSame(['active', SubscriptionStatus::Active, ''], [$this->panel->row('xp_amir_1')['status'], $service->refresh()->status, $this->panel->row('xp_amir_1')['start_date']], 'its term still waits');
    }

    public function testANewLinkIsANewPasswordAndEndsTheSessions(): void
    {
        $service = $this->sold($this->server(['meta' => ['delivery' => 'configs']]));
        $old = $this->panel->row('xp_amir_1')['password'];
        $this->panel->history = [];

        $this->service(ProvisioningService::class)->rotateLink($service);

        $new = $this->panel->row('xp_amir_1')['password'];
        self::assertNotSame($old, $new);
        self::assertSame(['POST /api/edituser', 'GET /api/{token}/kill/user/xp_amir_1'], $this->writes());
        $service->refresh();
        self::assertSame($new, $service->credentials?->password);
        self::assertStringContainsString(":{$new}@", implode(' ', $service->configs ?? []));
        self::assertStringNotContainsString($old, implode(' ', $service->configs ?? []));
    }

    /** Sold for thirty days from the first connection, renewed without an end: the panel keeps the thirty for ever. */
    public function testANewLinkLeavesAServiceRenewedWithoutAnEndWithoutOne(): void
    {
        $server = $this->server();
        $service = $this->sold($server);
        $this->panel->connects('xp_amir_1');
        $this->service(ProvisioningService::class)->syncServer($server->refresh());
        self::assertNotNull($service->refresh()->expires_at);
        ($service->plan ?? self::fail('no plan'))->forceFill(['duration_hours' => 0])->save();
        $service = Subscription::query()->findOrFail($service->id);
        $this->renew($service);
        self::assertSame([null, null], [$this->panel->row('xp_amir_1')['end_date'], $service->refresh()->expires_at]);

        Carbon::setTestNow('2027-06-20 12:00:00');
        $old = $this->panel->row('xp_amir_1')['password'];
        $this->service(ProvisioningService::class)->rotateLink($service);

        self::assertNotSame($old, $this->panel->row('xp_amir_1')['password']);
        self::assertSame([null, null], [$this->panel->row('xp_amir_1')['end_date'], $service->refresh()->expires_at]);
        Carbon::setTestNow('2027-06-22 12:00:00');
        $this->panel->minute();
        self::assertSame('active', $this->panel->row('xp_amir_1')['status']);
    }

    /** Neither another user's number nobody can read nor a list the host cannot hold stops the others' sync. */
    public function testASyncReadsAServiceBesideAUserOrAListThatCannotBeRead(): void
    {
        $server = $this->server();
        $service = $this->running($server, ['end_date' => '2027-01-12'], '7');
        $this->panel->has(['username' => 'odd_1', 'start_date' => '', 'date_one_connect' => '200000000000000']);

        $this->service(ProvisioningService::class)->syncServer($server);
        self::assertSame(7 * 1024 ** 2, $service->refresh()->usedBytes());

        $this->panel->users[0]['total'] = '9';
        $this->panel->history = [];
        $this->panel->fail(new Response(200, ['Content-Length' => (string) (PanelHttp::ANSWER_MOST + 1)], '[]'));
        $this->service(ProvisioningService::class)->syncServer($server->refresh());
        self::assertSame(['GET /api/{token}/listuser', 'GET /api/{token}/user/amir_1'], $this->panel->calls());
        self::assertSame(9 * 1024 ** 2, $service->refresh()->usedBytes());
        self::assertNull($server->refresh()->last_error);
    }

    /** The old password is dead, the old sessions may live: told as unsure, and the password there is now kept. */
    public function testANewLinkWhoseSessionsCouldNotBeEndedIsUnsureAndKeepsTheNewPassword(): void
    {
        foreach (['the sessions not ended' => 2, 'the edit\'s answer lost' => null] as $case => $nth) {
            $this->panel->users = [];
            Subscription::query()->delete();
            $service = $this->running($this->server());
            $old = $this->panel->row()['password'];
            $timeout = PanelFailures::curl(PanelFailures::TIMEOUT);
            $nth !== null ? $this->panel->fail($timeout, $nth) : $this->panel->lose($timeout, 1);

            $failure = null;
            try {
                $this->service(ProvisioningService::class)->rotateLink($service);
            } catch (ChangeUnsureException $failure) {
            }

            self::assertNotNull($failure, $case);
            self::assertNotSame($old, $this->panel->row()['password'], $case);
            self::assertSame($this->panel->row()['password'], $service->refresh()->credentials?->password, "{$case}: the one that works");
        }
    }

    public function testAServiceIsDeletedWhateverItsStateAndOneGoneAlreadyAllTheSame(): void
    {
        $server = $this->server();
        foreach (['active', 'deactive', 'expired', 'gone'] as $state) {
            $this->panel->users = [];
            $service = $this->running($server, ['status' => $state]);
            if ($state === 'gone') {
                $this->panel->users = [];
            }

            self::assertTrue($this->service(ProvisioningService::class)->delete($service), $state);
            self::assertSame([[], 0], [$this->panel->users, Subscription::query()->count()], $state);
        }
        self::assertNull($server->refresh()->last_error);

        // Taken without a word, and there still: the service is kept.
        $service = $this->running($server, ['status' => 'expired']);
        $this->panel->fail(new Response(200, [], ''), 1);
        $failure = null;
        try {
            $this->service(ProvisioningService::class)->delete($service);
        } catch (ProviderException $failure) {
        }
        self::assertNotNull($failure);
        self::assertSame(1, Subscription::query()->count());
    }

    /** Traffic given to one the panel stopped starts it again; so does a renewal, whose reset leaves it stopped by itself. */
    public function testAServiceThePanelStoppedForItsTrafficWorksAgainAfterMoreOrAReset(): void
    {
        $server = $this->server();
        $service = $this->running($server, ['status' => 'traffic'], '30721');
        $this->service(ProvisioningService::class)->syncServer($server);
        self::assertSame(SubscriptionStatus::Expired, $service->refresh()->status);

        self::assertTrue($this->service(ProvisioningService::class)->grant($service, 0, 5 * self::GIB));
        $row = $this->panel->row();
        self::assertSame(['active', '35841', '30721', '2027-01-12'], [$row['status'], $row['traffic'], $row['total'], $row['end_date']], 'the five on top of what was used, its end as it was');
        $this->panel->minute();
        self::assertSame('active', $this->panel->row()['status']);
        self::assertSame(SubscriptionStatus::Active, $service->refresh()->status);

        // Used up again and its time over since, it is counted afresh as it is renewed: the reset's answer is lost, and
        // it is not sent twice.
        $this->panel->users[0] = ['status' => 'traffic', 'total' => '35842', 'end_date' => '2026-12-20'] + $this->panel->users[0];
        $this->service(ProvisioningService::class)->syncServer($server->refresh());
        $this->answerLost('/api/retraffic');
        $this->panel->history = [];
        $this->renew($service->refresh());

        self::assertCount(1, array_keys($this->panel->calls(), 'POST /api/retraffic', true));
        self::assertSame(['active', '0'], [$this->panel->row()['status'], $this->panel->row()['total']]);
        self::assertSame([SubscriptionStatus::Active, 0], [$service->refresh()->status, $service->usedBytes()]);
    }

    public function testASyncMarksGoneOnlyTheOneThePanelDoesNotHave(): void
    {
        $server = $this->server();
        $here = $this->running($server, ['end_date' => '2027-01-28', 'status' => 'expired'], '7');
        $gone = $this->subscription($here->user, $here->plan ?? self::fail('no plan'), $server, 'amir_2');

        // The token replaced on the panel: a page for every read, and no one is gone.
        $this->panel->fail(FakeXPanel::refusal());
        try {
            $this->service(ProvisioningService::class)->syncServer($server);
        } catch (ProviderException) {
            // Out of reach: the server's turn is over.
        }
        self::assertNotSame(SubscriptionStatus::Deleted, $gone->refresh()->status);

        $server->refresh()->forceFill(['last_error' => null])->save();
        $this->service(ProvisioningService::class)->syncServer($server->refresh());
        self::assertSame(SubscriptionStatus::Deleted, $gone->refresh()->status);
        self::assertSame(7 * 1024 ** 2, $here->refresh()->usedBytes());
    }

    /** Its counters set to zero on the panel after it was stopped: no account there, and support must see it off and start it. */
    public function testAServiceStoppedForNothingItsNumbersSayIsReadOffAndSupportStartsIt(): void
    {
        $server = $this->server();
        $service = $this->running($server, ['status' => 'traffic', 'end_date' => '2027-01-28']);
        self::assertFalse($this->service(ProvisioningService::class)->inspect($service)?->enabled, 'off on the panel, which the service\'s screen says');

        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, false));
        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, true));
        self::assertSame([SubscriptionStatus::Active, 'active'], [$service->refresh()->status, $this->panel->row()['status']]);
        self::assertArrayHasKey('amir_1', $this->panel->accounts);
    }

    // --- a claim --------------------------------------------------------------------------------------------------

    public function testAUserMadeByHandIsClaimedByItsSshLinkAndNotByItsNameAlone(): void
    {
        $this->claimsOn();
        $this->server();
        $this->panel->has(['username' => 'manual_7', 'password' => 'H4ndMade2345', 'end_date' => '2027-01-28', 'email' => 'x@example.com', 'multiuser' => '3']);
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);

        $refused = null;
        try {
            $this->service(ServiceClaims::class)->claim($customer, 'ssh://manual_7:guessed-password@xp.example:22/#manual_7');
        } catch (ServiceClaimRefusedException $refused) {
        }
        self::assertNotNull($refused);
        self::assertSame(0, Subscription::query()->count());

        $service = $this->service(ServiceClaims::class)->claim($customer, 'سلام ssh://manual_7:H4ndMade2345@xp.example:22/#manual_7');

        self::assertSame(['manual_7', $customer->id, 3, 'H4ndMade2345'], [$service->remote_name, $service->user_id, (int) $service->ip_limit, $service->credentials?->password]);
        $row = $this->panel->row('manual_7');
        self::assertSame(['H4ndMade2345', '2027-01-28', '1024', '3', 'x@example.com', '4242 | amir'], [$row['password'], $row['end_date'], (string) (float) $row['traffic'], $row['multiuser'], $row['email'], $row['desc']], 'its owner\'s name put on it, and nothing else changed');
    }

    // --- helpers --------------------------------------------------------------------------------------------------

    /** @param array<string, mixed> $overrides */
    private function server(array $overrides = []): Server
    {
        return $this->panelServer('XP', $overrides + ['driver' => 'x-panel', 'base_url' => self::ADDRESS, 'api_token' => FakeXPanel::TOKEN, 'serves_subscriptions' => false, 'meta' => ['delivery' => 'credentials']]);
    }

    /**
     * A service bought on `$server`: 30 GB and thirty days from the first connection.
     *
     * @param array<string, mixed> $plan
     */
    private function sold(Server $server, array $plan = [], string $customer = 'amir'): Subscription
    {
        $this->panel->history = [];
        $order = $this->buy($this->customer(['username' => $customer, 'telegram_id' => $customer === 'amir' ? 4242 : 4343]), $this->plan($plan, $server), $server);

        return Subscription::query()->findOrFail($order->subscription_id);
    }

    /** A purchase of Amir's paid for, however it went. */
    private function paid(Server $server): Order
    {
        $customer = $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $plan = $this->plan([], $server);
        $this->service(WalletService::class)->credit($customer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($customer, $plan, $server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order->refresh();
    }

    /**
     * A service of Amir's that has run a while, and its user on the panel: half its thirty days left, unless said.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $service
     */
    private function running(Server $server, array $row = [], string $total = '0', array $service = []): Subscription
    {
        $this->panel->has($row + ['end_date' => '2027-01-12', 'traffic' => '30720', 'multiuser' => '1'], $total);
        $customer = User::query()->where('telegram_id', 4242)->first() ?? $this->customer(['username' => 'amir', 'telegram_id' => 4242]);
        $made = $this->subscription($customer, $this->plan([], $server), $server, 'amir_1', $service + ['subscription_url' => null, 'starts_at' => now()->subDays(15), 'expires_at' => Carbon::parse('2027-01-11 20:30:00')]);
        $this->panel->history = [];

        return $made;
    }

    /** @return list<string> Every write sent, the one by GET among them */
    private function writes(): array
    {
        return array_values(array_filter($this->panel->calls(), static fn(string $call): bool => str_starts_with($call, 'POST ') || str_contains($call, '/kill/')));
    }

    private static function end(Subscription $service): ?string
    {
        return $service->expires_at?->format('Y-m-d H:i:s');
    }

    /**
     * An X-Panel server's form as the screen sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = []): array
    {
        return $overrides + ['driver' => 'x-panel', 'name' => 'XP', 'base_url' => self::ADDRESS, 'auth_mode' => 'token', 'api_token' => FakeXPanel::TOKEN, 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }
}

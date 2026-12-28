<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Drivers\Ibsng\IbsngDriver;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ChangeUnsureException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Telegram\Notifications\ServiceCard;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\Feature\Metering\MeteredServices;
use Tests\HttpTestCase;
use Tests\Support\PanelFailures;
use Tests\Unit\Providers\Ibsng\IbsngAnswers;
use Tests\Unit\Providers\Ibsng\IbsngPanel;

/**
 * An IBSng through the generic code, against a panel that keeps what it is told (IbsngPanel): added on the servers
 * screen with its groups, sold, handed over, renewed, switched, given a new password, synced and deleted — with its
 * customers connected or not, and the answers lost on the way. Nothing outside the connector knows which panel it is.
 */
final class IbsngConnectorTest extends HttpTestCase
{
    use MeteredServices;

    private const ADDRESS = 'https://ibs.example.com/shop-rpc';
    private const GIB = 1024 ** 3;
    private const MONTH = 30 * 86_400;
    private const QUOTA = 'traffic_periodic_accounting_daily';
    private const UPDATE = 'user.updateUserAttrs';

    private IbsngPanel $panel;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-28 12:00:00');
        $this->loginAsAdmin();
        $this->panel = $this->outgoingFake(IbsngPanel::class);
    }

    // --- the servers screen ---------------------------------------------------------------------------------------

    public function testAServerJustAddedListsItsGroupsAndIsReadyToSellUsernamesAndPasswords(): void
    {
        $this->panel->groups += ['Paid' => ['normal_charge' => 'Paid'], 'Slow' => ['normal_charge' => 'Slow'], 'Month' => ['normal_charge' => 'Free', 'rel_exp_date' => '2592000']];
        $this->panel->charges['Slow'] = [['cpm' => 0.0, 'cpk' => 0.0, 'assumed_kps' => 8]];

        $response = $this->postJson('/api/admin/servers', self::form(['base_url' => self::ADDRESS . '/']));
        $data = $this->decode($response);

        self::assertSame(201, $response->getStatusCode(), (string) json_encode($data));
        self::assertTrue($data['probe']['ok'], (string) json_encode($data['probe']));
        self::assertStringNotContainsString(IbsngPanel::PASSWORD, (string) json_encode($data));
        $server = Server::query()->findOrFail($data['server']['id']);
        self::assertSame(Delivery::Credentials, $server->delivery(), 'nothing to choose first');
        self::assertNotSame(IbsngPanel::PASSWORD, $server->getRawOriginal('password'), 'stored encrypted');

        $groups = ServerInbound::query()->where('server_id', $server->id)->orderBy('id')->get()->keyBy('remote_key');
        self::assertSame(['30d' => true, 'VIP' => true, 'Paid' => false, 'Slow' => false, 'Month' => false], $groups->map(static fn(ServerInbound $group): bool => $group->enabled)->all());
        foreach (['30d' => '12800 KB/s', 'Paid' => 'قیمت', 'Slow' => 'یا بیشتر بگذارید', 'Month' => 'تاریخ انقضا'] as $group => $says) {
            self::assertStringContainsString($says, (string) $groups[$group]->remark, $group);
        }

        $service = $this->sold($server);
        self::assertSame($this->user()['password'], $service->credentials?->password);
    }

    public function testTheFormRefusesTheSignInEveryIbsngHasAndItsWebPages(): void
    {
        foreach ([
            'password' => ['username' => 'system', 'password' => 'system'],
            'base_url' => ['base_url' => 'http://ibs.example.com/IBSng/admin'],
        ] as $field => $wrong) {
            $response = $this->postJson('/api/admin/servers', self::form($wrong));
            self::assertSame(422, $response->getStatusCode(), $field);
            self::assertSame([$field], array_keys($this->decode($response)['errors']), $field);
        }
        self::assertSame([0, []], [Server::query()->count(), $this->panel->calls]);
    }

    /** The port itself may be opened, in clear: taken, with the form saying what that means for the password. */
    public function testAPlainHttpAddressIsTakenAndTheFormSaysThePasswordGoesWithEveryCall(): void
    {
        $drivers = array_column($this->decode($this->get('/api/admin/servers/drivers'))['drivers'], null, 'key');
        $hints = array_column($drivers['ibsng']['fields'], 'hint', 'name');
        self::assertStringContainsString('با هر درخواست فرستاده می‌شود', $hints['username']);
        self::assertStringContainsString('https', $hints['username']);
        self::assertStringContainsString('HTTPS', $hints['base_url']);

        self::assertTrue($this->decode($this->postJson('/api/admin/servers/test', self::form(['base_url' => 'http://203.0.113.9:1235'])))['probe']['ok']);
    }

    public function testTheCheckSaysWhyAPanelWillNotDo(): void
    {
        foreach ([
            'a closed port' => ['util.version', PanelFailures::curl('cURL error 7: Failed to connect to ibs.example.com port 1235: Connection refused'), 'IBS_SERVER_IP'],
            'a wrong password' => ['group.listGroups', IbsngAnswers::fault('INCORRECT_PASSWORD|Incorrect password'), 'پنل نام کاربری یا رمز عبور را نپذیرفت'],
            'an admin without GOD' => ['perm.hasPerm', IbsngAnswers::ok(false), 'GOD'],
            'the commercial one' => ['util.version', IbsngAnswers::ok(['version' => '1.35']), 'A1.24'],
        ] as $case => [$method, $answer, $says]) {
            $this->panel->fail($method, $answer);
            $probe = $this->decode($this->postJson('/api/admin/servers/test', self::form()))['probe'];

            self::assertFalse($probe['ok'], $case);
            self::assertStringContainsString($says, $probe['error'], $case);
        }
        self::assertSame(0, Server::query()->count());
    }

    // --- a sale ---------------------------------------------------------------------------------------------------

    /** The plan's time, which counts from the first connection elsewhere, counts from the sale here. */
    public function testASaleLandsAsThePlanSays(): void
    {
        $service = $this->sold($this->server(), ['ip_limit' => 2], group: 'VIP');

        $ends = now()->getTimestamp() + self::MONTH;
        $attrs = $this->panel->attrs('amir_1');
        self::assertSame(['VIP', 1.0], [$this->user()['group'], $this->user()['credit']]);
        self::assertSame(['3650', (string) (30 * self::GIB), '2', (string) $ends, '4242 | amir'], [$attrs[self::QUOTA], $attrs[self::QUOTA . '_limit'], $attrs['multi_login'], $attrs['abs_exp_date'], $attrs['comment']]);
        self::assertArrayNotHasKey('rel_exp_date', $attrs);
        self::assertSame(['amir_1', $ends, 2, null], [$service->remote_name, $service->expires_at?->getTimestamp(), (int) $service->ip_limit, $service->subscription_url]);
        self::assertSame([null, null, 'MAX_CONCURRENT'], [$this->signIn($service), $this->signIn($service), $this->signIn($service)]);
    }

    public function testTheCustomerIsHandedAUsernameAndAPassword(): void
    {
        $service = $this->sold($this->server());

        $handed = implode("\n", $this->service(ServiceCard::class)->delivery($service, BotText::PaySuccess)->messages);

        self::assertStringContainsString('<code>amir_1</code>', $handed);
        self::assertStringContainsString("<code>{$this->user()['password']}</code>", $handed);
    }

    public function testANameTakenOnThePanelGivesWayToTheNext(): void
    {
        $this->panel->has('amir_1', password: 'THE-OWNERS-OWN');

        $service = $this->sold($this->server());

        self::assertSame('amir_2', $service->remote_name);
        self::assertSame(['THE-OWNERS-OWN', 2], [$this->user()['password'], count($this->panel->users)], 'the other user as it was');
    }

    /** All the user is was written; only the answer was lost: found by its name, never made again. */
    public function testASaleWhoseSecondAnswerWasLostKeepsTheUserThePanelMade(): void
    {
        $server = $this->server();
        $this->panel->fail(self::UPDATE, PanelFailures::curl(PanelFailures::TIMEOUT), done: true);

        $service = $this->sold($server);

        self::assertCount(1, $this->panel->users);
        self::assertSame(['amir_1', $this->user()['password']], [$service->remote_name, $service->credentials?->password]);
        self::assertNull($this->signIn($service));
    }

    /** The first answer lost, the panel has a user nobody can use; the order's own next try sells another. */
    public function testASaleWhoseFirstAnswerWasLostDeliversNothingAndItsNextTryDoes(): void
    {
        $server = $this->server();
        $this->panel->fail('user.addNewUsers', PanelFailures::curl(PanelFailures::TIMEOUT), done: true);

        $order = $this->paid($server);

        self::assertNotSame(OrderStatus::Fulfilled, $order->status);
        self::assertSame([0, [null]], [Subscription::query()->count(), array_column($this->panel->users, 'name')], 'one without a name, which lets nobody in');

        $this->service(OrderService::class)->deliver($order);
        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame([null, 'amir_1'], array_column($this->panel->users, 'name'));
    }

    /** Python's own error, or the database's: it may have come after the change was kept, so the panel is looked at. */
    public function testAFaultWithoutAKeyIsLookedAtBeforeItIsBelieved(): void
    {
        $server = $this->server();
        $this->panel->fail(self::UPDATE, IbsngAnswers::fault('maximum recursion depth exceeded'), done: true);
        self::assertSame('amir_1', $this->sold($server)->remote_name, 'kept all the same');

        $this->panel->users = [];
        Subscription::query()->delete();
        $this->panel->fail(self::UPDATE, IbsngAnswers::fault('ERROR:  deadlock detected'));
        self::assertNotSame(OrderStatus::Fulfilled, $this->paid($server)->status);
        self::assertSame(0, Subscription::query()->count());
    }

    public function testAGroupThatTookAPriceSinceIsSoldOnNoMore(): void
    {
        $server = $this->server();
        $this->panel->groups['30d'] = ['normal_charge' => 'Paid'];

        $order = $this->paid($server);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertSame([], $this->panel->users);
    }

    // --- a renewal ------------------------------------------------------------------------------------------------

    public function testARunningServiceIsRenewedWhileItsCustomerIsConnectedOnTwoDevices(): void
    {
        $service = $this->sold($this->server(), ['ip_limit' => 3]);
        $password = $this->user()['password'];
        [$this->signIn($service), $this->signIn($service)];
        $this->panel->transfers('amir_1', 7 * self::GIB, 0);
        $this->panel->transfers('amir_1', 2 * self::GIB, 1);
        $this->panel->signOut('amir_1');
        $this->later(10 * 86_400);
        $ends = $service->expires_at?->getTimestamp() ?? 0;

        $this->renew($service);

        self::assertGreaterThan($ends, $service->expires_at?->getTimestamp());
        self::assertSame([(string) $service->expires_at?->getTimestamp(), $password], [$this->panel->attrs('amir_1')['abs_exp_date'], $this->user()['password']]);
        self::assertSame(1, $this->panel->sessions('amir_1'), 'nobody is cut');

        // What the shop and the panel say of its traffic stays one, and the open session ends as any does.
        $this->synced($service);
        $left = (int) $service->traffic_limit_bytes - $service->usedBytes();
        self::assertSame((int) $this->panel->attrs('amir_1')[self::QUOTA . '_limit'] - $this->panel->used('amir_1'), $left);
        $this->panel->transfers('amir_1', 5);
        $this->panel->signOut('amir_1');
        self::assertSame(0, $this->panel->sessions('amir_1'));
        $before = $service->usedBytes();
        $this->synced($service);
        self::assertSame($before + 5, $service->usedBytes());
    }

    /** Used up while connected, its counter is emptied by the two writes it takes, and the same session goes on. */
    public function testAUsedUpServiceIsRenewedWithItsTrafficAnewWhileItsCustomerIsConnected(): void
    {
        $server = $this->server();
        $service = $this->sold($server);
        $this->signIn($service);
        $this->panel->transfers('amir_1', 30 * self::GIB);
        $this->synced($service);
        self::assertSame(SubscriptionStatus::Expired, $service->status);
        $this->panel->calls = [];

        $order = $this->resetRenewal($service);

        self::assertSame(OrderStatus::Fulfilled, $order->status, (string) $order->notes);
        $service->refresh();
        self::assertSame([SubscriptionStatus::Active, 0], [$service->status, $service->usedBytes()]);
        self::assertSame([3650, 3651, 3651], array_column(array_column($this->updates(), 'attrs'), self::QUOTA), 'as it is, then over another period, then its terms');
        self::assertSame(0, $this->panel->used('amir_1'));
        $this->panel->signOut('amir_1');
        self::assertNull($this->signIn($service));
    }

    public function testAnEndedServiceIsRenewedFromNow(): void
    {
        $service = $this->sold($this->server());
        $this->signIn($service);
        $this->panel->transfers('amir_1', self::GIB);
        $this->panel->signOut('amir_1');
        $this->later(self::MONTH + 3600);
        $this->synced($service);
        self::assertSame([SubscriptionStatus::Expired, 'ABS_EXP_DATE_REACHED'], [$service->status, $this->signIn($service)]);

        $this->renew($service);

        self::assertSame([SubscriptionStatus::Active, now()->getTimestamp() + self::MONTH, 0], [$service->status, $service->expires_at?->getTimestamp(), $service->usedBytes()]);
        self::assertNull($this->signIn($service));
    }

    /**
     * The counter emptied, then the terms refused: the renewal waits, and its next try gives them once — worked out on
     * the traffic that was used up, not on the thirty the emptied counter made look unused.
     */
    public function testARenewalWhoseTermsWereRefusedAfterItsResetIsFinishedByItsNextTry(): void
    {
        $service = $this->usedUp($this->server());
        $ends = $service->expires_at?->getTimestamp() ?? 0;
        $this->failNth(self::UPDATE, 2, IbsngAnswers::fault('INVALID_MULTI_LOGIN|Invalid Multi Login Value'));

        $order = $this->resetRenewal($service);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertSame([0, (string) $ends], [$this->panel->used('amir_1'), $this->panel->attrs('amir_1')['abs_exp_date']]);
        self::assertNull($this->signIn($service));
        $this->panel->transfers('amir_1', self::GIB);
        $this->panel->signOut('amir_1');

        $this->service(OrderService::class)->deliver($order);

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        $service->refresh();
        self::assertSame([(string) (30 * self::GIB), 0], [$this->panel->attrs('amir_1')[self::QUOTA . '_limit'], $this->panel->used('amir_1')], 'the plan\'s thirty, not sixty');
        self::assertSame([30 * self::GIB, 0], [(int) $service->traffic_limit_bytes, $service->usedBytes()], 'as the shop says');
        self::assertSame((string) $service->expires_at?->getTimestamp(), $this->panel->attrs('amir_1')['abs_exp_date']);
        self::assertGreaterThan($ends, $service->expires_at?->getTimestamp());

        $this->service(OrderService::class)->deliver($order->refresh());
        self::assertSame((string) $service->expires_at?->getTimestamp(), $this->panel->attrs('amir_1')['abs_exp_date'], 'once');
    }

    /** The panel took the terms and its answer was lost: found there, the renewal is done and never sent again. */
    public function testARenewalWhoseTermsWereTakenWithoutAnAnswerIsDone(): void
    {
        $service = $this->usedUp($this->server());
        $this->panel->calls = [];
        $this->failNth(self::UPDATE, 2, PanelFailures::curl(PanelFailures::TIMEOUT), done: true);

        $order = $this->resetRenewal($service);

        self::assertSame(OrderStatus::Fulfilled, $order->status, (string) $order->notes);
        self::assertCount(2, $this->updates());
        $service->refresh();
        self::assertSame([0, 30 * self::GIB, (string) $service->expires_at?->getTimestamp()], [$service->usedBytes(), (int) $service->traffic_limit_bytes, $this->panel->attrs('amir_1')['abs_exp_date']]);
    }

    /** Two devices, one of them gone: what it used is in the panel's table alone, and must not come back with the terms. */
    public function testATrafficResetWithOneOfTwoSessionsEndedStaysOne(): void
    {
        $service = $this->halfConnected($this->server());

        self::assertSame(OrderStatus::Fulfilled, $this->resetRenewal($service)->status);
        $this->synced($service);

        self::assertSame([0, 0], [$service->usedBytes(), $this->panel->used('amir_1')]);
        $this->panel->transfers('amir_1', 11);
        $this->panel->signOut('amir_1');
        self::assertSame(0, $this->panel->sessions('amir_1'), 'the other session ends as any does');
        $this->synced($service);
        self::assertSame(11, $service->usedBytes());
    }

    public function testExtraTrafficBoughtWithOneOfTwoSessionsEndedIsAddedToWhatIsLeft(): void
    {
        $service = $this->halfConnected($this->server());
        $this->extrasOnSale();
        $this->service(WalletService::class)->credit($service->user, '10000', 'test');

        $order = $this->buyExtra($service, ExtraKind::Traffic, 5)->order();

        self::assertSame(OrderStatus::Fulfilled, $order->refresh()->status, (string) $order->notes);
        self::assertSame((string) (35 * self::GIB), $this->panel->attrs('amir_1')[self::QUOTA . '_limit']);
        self::assertSame(1, $this->panel->sessions('amir_1'), 'nobody is cut');
        $this->synced($service);
        self::assertSame([35 * self::GIB, $this->panel->used('amir_1')], [(int) $service->traffic_limit_bytes, $service->usedBytes()], 'the shop says what the panel holds it to');
    }

    /** More devices than the panel holds anyone to are none there: a renewal of so many, its answer lost, is known for done. */
    public function testARenewalOfMoreDevicesThanThePanelHoldsIsKnownWhenItsAnswerWasLost(): void
    {
        $service = $this->sold($this->server(), ['ip_limit' => 300]);
        self::assertSame('255', $this->panel->attrs('amir_1')['multi_login']);
        $this->signIn($service);
        $this->panel->transfers('amir_1', 30 * self::GIB);
        $this->panel->signOut('amir_1');
        $this->synced($service);
        $this->panel->calls = [];
        $this->failNth(self::UPDATE, 2, PanelFailures::curl(PanelFailures::TIMEOUT), done: true);

        $order = $this->resetRenewal($service);

        self::assertSame(OrderStatus::Fulfilled, $order->status, (string) $order->notes);
        self::assertCount(2, $this->updates(), 'its counter emptied, then its terms, once');
        self::assertSame('255', $this->panel->attrs('amir_1')['multi_login']);
    }

    // --- a service's life -----------------------------------------------------------------------------------------

    public function testAServiceSwitchedOffIsCutAndLetInAgainWhenItIsOn(): void
    {
        $service = $this->sold($this->server());
        $this->signIn($service);

        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, false));
        self::assertContains('user.killUser', $this->panel->methods());
        self::assertSame([0, 'USER_LOCKED', SubscriptionStatus::Disabled], [$this->panel->sessions('amir_1'), $this->signIn($service), $service->refresh()->status]);

        self::assertTrue($this->service(ProvisioningService::class)->setEnabled($service, true));
        self::assertSame([null, SubscriptionStatus::Active], [$this->signIn($service), $service->refresh()->status]);
    }

    public function testANewLinkIsANewPasswordAndEndsTheSession(): void
    {
        $service = $this->sold($this->server());
        $old = $this->user()['password'];
        $this->signIn($service);

        $this->service(ProvisioningService::class)->rotateLink($service);

        $new = $this->user()['password'];
        self::assertNotSame($old, $new);
        self::assertSame([$new, 0], [$service->refresh()->credentials?->password, $this->panel->sessions('amir_1')]);
        self::assertSame(['WRONG_PASSWORD', null], [$this->panel->signIn('amir_1', $old), $this->signIn($service)]);

        // Its answer lost, nobody can say; the password that works is kept all the same.
        $this->panel->fail('normal_user.changePassword', PanelFailures::curl(PanelFailures::TIMEOUT), done: true);
        $failure = null;
        try {
            $this->service(ProvisioningService::class)->rotateLink($service);
        } catch (ChangeUnsureException $failure) {
        }
        self::assertNotNull($failure);
        self::assertNotSame($new, $this->user()['password']);
        self::assertSame($this->user()['password'], $service->refresh()->credentials?->password);
    }

    /** Stopped once it was locked, the service stays with the shop, its user lets nobody in, and the next delete ends it. */
    public function testADeleteStoppedHalfwayIsFinishedByTheNext(): void
    {
        $service = $this->sold($this->server());
        $this->signIn($service);
        $this->panel->fail('report.getOnlineUsers', PanelFailures::curl(PanelFailures::TIMEOUT));

        $failure = null;
        try {
            $this->service(ProvisioningService::class)->delete($service);
        } catch (ProviderException $failure) {
        }
        self::assertNotNull($failure);
        self::assertSame([1, 1], [Subscription::query()->count(), count($this->panel->users)]);
        self::assertSame('USER_LOCKED', $this->signIn($service));

        self::assertTrue($this->service(ProvisioningService::class)->delete($service->refresh()));
        self::assertSame([0, []], [Subscription::query()->count(), $this->panel->users]);
    }

    /** Deleted for its money back while its customer is connected: nothing is paid before the panel lets go of the user. */
    public function testADeleteWithARefundPaysOnceAndOnlyOnceTheUserIsGone(): void
    {
        $service = $this->sold($this->server());
        $this->signIn($service);
        $this->panel->transfers('amir_1', 15 * self::GIB);
        $this->synced($service);
        $quote = $this->decode($this->get("/api/admin/subscriptions/{$service->id}/refund-quote"))['quote'];
        self::assertSame(['120000.00', '60000.00'], [$quote['paid'], $quote['amount']], 'half its traffic used');
        $delete = fn() => $this->postJson("/api/admin/subscriptions/{$service->id}/delete", ['refund_amount' => '60000', 'refund_fingerprint' => $quote['fingerprint']]);

        $this->panel->fail('user.delUser', PanelFailures::curl(PanelFailures::TIMEOUT));
        self::assertGreaterThanOrEqual(400, $delete()->getStatusCode());
        self::assertSame([1, 1, '0.00'], [Subscription::query()->count(), count($this->panel->users), $service->user->balance()]);

        self::assertSame(204, $delete()->getStatusCode());
        self::assertSame([0, [], '60000.00'], [Subscription::query()->count(), $this->panel->users, $service->user->balance()]);
    }

    /**
     * The wallet is empty and the VPN server does not hear the kill: the user is locked and the shop has it switched off,
     * while the open session goes on. The owner has the card's word for it, and a warning where IBSng itself refused.
     */
    public function testAPayAsYouGoServiceIsOffThoughItsOpenSessionCouldNotBeCut(): void
    {
        $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 0]);
        $server = $this->server();
        $plan = $this->usagePlan();
        $this->planEntry($plan, $server, [ServerInbound::query()->where(['server_id' => $server->id, 'remote_key' => '30d'])->firstOrFail()->id]);
        $customer = $this->customerNamed('amir');
        $this->service(WalletService::class)->credit($customer, '5000', 'test');
        $service = Subscription::query()->findOrFail($this->buy($customer, $plan, $server)->subscription_id);
        self::assertTrue($service->isMetered());
        $this->signIn($service);
        $this->panel->kills = false;
        $this->panel->transfers('amir_1', 2 * self::GIB);

        $this->service(MeterUsageTask::class)->run();

        $service->refresh();
        self::assertNotNull($service->meter_off_at);
        self::assertTrue($service->meter_panel_off);
        self::assertSame(1, $this->panel->sessions('amir_1'), 'still open');
        self::assertSame('USER_LOCKED', $this->signIn($service), 'and no other');
        self::assertSame('-5000.00', $customer->balance());
        self::assertFalse($server->refresh()->isBackingOff());
        self::assertStringContainsString('اتصال باز تا پایان خودش می‌ماند', implode(' ', (new IbsngDriver())->describe()->notes));

        // What the open session takes after that is metered all the same.
        $this->panel->transfers('amir_1', self::GIB);
        $this->service(MeterUsageTask::class)->run();
        self::assertSame('-10000.00', $customer->balance());
        $this->panel->signOut('amir_1');
        self::assertSame('USER_LOCKED', $this->signIn($service));

        // Topped up, it is let in again.
        $this->service(WalletService::class)->credit($customer, '50000', 'test');
        $this->service(MeterUsageTask::class)->run();
        self::assertNull($this->signIn($service));
    }

    // --- the sync -------------------------------------------------------------------------------------------------

    /** One user IBSng cannot tell of — its end past 2038 — holds up nobody, is not taken for gone, nor the server for down. */
    public function testASyncReadsEveryServiceButTheOneIbsngCannotTellOf(): void
    {
        $server = $this->server();
        $here = $this->sold($server);
        $far = $this->sold($server, customer: 'sara');
        $gone = $this->sold($server, customer: 'reza');
        $this->signIn($here);
        $this->panel->transfers('amir_1', 3 * self::GIB);
        foreach ($this->panel->users as $id => $user) {
            if ($user['name'] === 'sara_1') {
                $this->panel->users[$id]['attrs'] = ['rel_exp_date' => (string) (12 * 365 * 86_400), 'first_login' => (string) now()->getTimestamp()];
            } elseif ($user['name'] === 'reza_1') {
                unset($this->panel->users[$id]);
            }
        }

        $this->service(ProvisioningService::class)->syncServer($server->refresh());

        self::assertSame(3 * self::GIB, $here->refresh()->usedBytes());
        self::assertSame(SubscriptionStatus::Active, $far->refresh()->status);
        self::assertSame(SubscriptionStatus::Deleted, $gone->refresh()->status);
        self::assertFalse($server->refresh()->isBackingOff());
    }

    /** A number no IBSng keeps is its one user's: the others are read, and that service stays as it was last read. */
    public function testASyncReadsEveryServiceButTheOneWhoseNumbersCannotBeRead(): void
    {
        $server = $this->server();
        $here = $this->sold($server);
        $odd = $this->sold($server, customer: 'sara');
        $this->signIn($here);
        $this->panel->transfers('amir_1', 3 * self::GIB);
        foreach ($this->panel->users as $id => $user) {
            if ($user['name'] === 'sara_1') {
                $this->panel->users[$id]['attrs'][self::QUOTA . '_limit'] = '99999999999999999999';
            }
        }

        $this->service(ProvisioningService::class)->syncServer($server->refresh());

        self::assertSame(3 * self::GIB, $here->refresh()->usedBytes());
        self::assertSame([SubscriptionStatus::Active, 30 * self::GIB], [$odd->refresh()->status, (int) $odd->traffic_limit_bytes], 'never unlimited');
        self::assertFalse($server->refresh()->isBackingOff());
    }

    /** An owner stops a customer by a quota of nothing: naming its service's customer anew gives them nothing back. */
    public function testAServiceStoppedByAQuotaOfNothingStaysStoppedThroughAChangeOfTheShops(): void
    {
        $service = $this->sold($this->server());
        $this->signIn($service);
        $this->panel->transfers('amir_1', 7);
        $this->panel->signOut('amir_1');
        foreach (array_keys($this->panel->users) as $id) {
            $this->panel->users[$id]['attrs'][self::QUOTA . '_limit'] = '0';
        }
        $this->synced($service);
        self::assertSame([1, SubscriptionStatus::Expired], [(int) $service->traffic_limit_bytes, $service->status]);

        $this->panel->calls = [];
        $this->service(ProvisioningService::class)->relabel($service);

        self::assertCount(1, $this->updates(), 'written with its terms');
        self::assertSame(['1', 'TRAFFIC_QUOTA_EXCEEDED'], [$this->panel->attrs('amir_1')[self::QUOTA . '_limit'], $this->signIn($service)]);
    }

    /** More such users than one listing leaves out: the panel is read one service at a time, and no sync stops for them. */
    public function testASyncGoesOnPastAnyNumberOfUsersIbsngCannotTellOf(): void
    {
        $service = $this->sold($this->server());
        $this->signIn($service);
        $this->panel->transfers('amir_1', self::GIB);
        for ($i = 1; $i <= 11; $i++) {
            $this->panel->has("far_{$i}", ['rel_exp_date' => (string) (12 * 365 * 86_400), 'first_login' => (string) now()->getTimestamp()]);
        }

        $this->synced($service);

        self::assertSame(self::GIB, $service->usedBytes());
        self::assertNull($service->server->refresh()->last_error);
    }

    // --- helpers --------------------------------------------------------------------------------------------------

    /** A server as the screen leaves it, its groups read. */
    private function server(): Server
    {
        $server = $this->panelServer('IBS', ['driver' => 'ibsng', 'base_url' => self::ADDRESS, 'api_token' => null, 'username' => IbsngPanel::ADMIN, 'password' => IbsngPanel::PASSWORD, 'serves_subscriptions' => false, 'meta' => ['delivery' => 'credentials']]);
        foreach (['30d', 'VIP'] as $group) {
            $this->inbound($server, $group, ['tag' => $group, 'remark' => $group, 'protocol' => null, 'port' => null]);
        }

        return $server;
    }

    /**
     * A service bought on `$group` of `$server`: 30 GB and thirty days.
     *
     * @param array<string, mixed> $plan
     */
    private function sold(Server $server, array $plan = [], string $customer = 'amir', string $group = '30d'): Subscription
    {
        $made = $this->plan($plan);
        $this->planEntry($made, $server, [ServerInbound::query()->where(['server_id' => $server->id, 'remote_key' => $group])->firstOrFail()->id]);
        $order = $this->buy($this->customerNamed($customer), $made, $server);

        return Subscription::query()->findOrFail($order->subscription_id);
    }

    /** A service whose traffic is all used, its customer gone. */
    private function usedUp(Server $server): Subscription
    {
        $service = $this->sold($server);
        $this->signIn($service);
        $this->panel->transfers('amir_1', 30 * self::GIB);
        $this->panel->signOut('amir_1');
        $this->synced($service);
        self::assertSame(SubscriptionStatus::Expired, $service->status);

        return $service;
    }

    /** A service of three devices, connected on two of which one has gone since: 9 GB used. */
    private function halfConnected(Server $server): Subscription
    {
        $service = $this->sold($server, ['ip_limit' => 3]);
        [$this->signIn($service), $this->signIn($service)];
        $this->panel->transfers('amir_1', 7 * self::GIB, 0);
        $this->panel->transfers('amir_1', 2 * self::GIB, 1);
        $this->panel->signOut('amir_1');
        $this->synced($service);
        self::assertSame(9 * self::GIB, $service->usedBytes());

        return $service;
    }

    /** A renewal that starts the traffic afresh, paid for, however it went. */
    private function resetRenewal(Subscription $service): Order
    {
        $plan = $service->plan ?? self::fail('no plan');
        $this->service(WalletService::class)->credit($service->user, $plan->price, 'test');
        $order = $this->service(OrderService::class)->createRenewal($service->user, $service, $plan, RenewalMethod::ResetTraffic);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order->refresh();
    }

    /** The `$nth` call of `$method` from now on fails, the panel having done it (`$done`) or not. */
    private function failNth(string $method, int $nth, Response|\Throwable $failure, bool $done = false): void
    {
        if ($nth === 1) {
            $this->panel->fail($method, $failure, $done);

            return;
        }
        $this->panel->meanwhile[$method] = function () use ($method, $nth, $failure, $done): void {
            $this->panel->meanwhile[$method] = function () use ($method, $nth, $failure, $done): void {
                $this->failNth($method, $nth - 1, $failure, $done);
            };
        };
    }

    /** A purchase of Amir's paid for, however it went. */
    private function paid(Server $server): Order
    {
        $customer = $this->customerNamed('amir');
        $plan = $this->plan();
        $this->planEntry($plan, $server, [ServerInbound::query()->where(['server_id' => $server->id, 'remote_key' => '30d'])->firstOrFail()->id]);
        $this->service(WalletService::class)->credit($customer, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($customer, $plan, $server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order->refresh();
    }

    private function customerNamed(string $name): User
    {
        $id = ['amir' => 4242, 'sara' => 4343, 'reza' => 4444][$name] ?? self::fail($name);

        return User::query()->where('telegram_id', $id)->first() ?? $this->customer(['username' => $name, 'telegram_id' => $id]);
    }

    /** The customer signs in with what the shop has for them. */
    private function signIn(Subscription $service): ?string
    {
        return $this->panel->signIn($service->remote_name, (string) $service->refresh()->credentials?->password);
    }

    private function synced(Subscription $service): void
    {
        $this->service(ProvisioningService::class)->syncServer($service->server->refresh());
        $service->refresh();
    }

    /** @return list<array<string, mixed>> What each change of a user was sent */
    private function updates(): array
    {
        return array_column(array_filter($this->panel->calls, static fn(array $call): bool => $call[0] === self::UPDATE), 1);
    }

    /** @return array{name: string|null, password: string, group: string, credit: float, attrs: array<string, string>} Amir's user */
    private function user(): array
    {
        return array_values(array_filter($this->panel->users, static fn(array $user): bool => $user['name'] === 'amir_1'))[0];
    }

    private function later(int $seconds): void
    {
        Carbon::setTestNow(now()->addSeconds($seconds));
    }

    /**
     * An IBSng server's form as the screen sends it.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function form(array $overrides = []): array
    {
        return $overrides + ['driver' => 'ibsng', 'name' => 'IBS', 'base_url' => self::ADDRESS, 'auth_mode' => 'password', 'username' => IbsngPanel::ADMIN, 'password' => IbsngPanel::PASSWORD, 'verify_tls' => true, 'timeout' => 30, 'proxy_enabled' => false, 'is_active' => true];
    }
}

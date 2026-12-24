<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Orders\Services\OrderDirectory;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Enums\Unsellable;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Rewards\Enums\GiftCodeKind;
use App\Modules\Rewards\Services\GiftCodes;
use App\Modules\Subscriptions\Enums\ClaimRefusal;
use App\Modules\Subscriptions\Enums\MoveStep;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\MoveException;
use App\Modules\Subscriptions\Exceptions\ServiceClaimRefusedException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceClaims;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Traffic;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Support\Deadlocks;

/**
 * «تحویل سرویس»: a server that delivers configs hands over its client's config links, each on its own — read from its
 * panel as the service is made, moved or re-linked, and again when the customer or support looks —, a server delivering
 * configs alone needing no subscription link; one that delivers both keeps the link too, and one delivering the link
 * alone reads no configs, as before. A client whose configs cannot be read on a server delivering configs alone goes
 * back, and the sale or move fails, the panel's reason kept for the owner; one delivering both hands the link over and
 * reads them at the next look; a new link whose configs cannot be read keeps none. What the shop reads again keeps the
 * last configs when its panel fails, never writes over a change made since the read began, and is not read for a service
 * that does not run, a panel left alone, or a connector without configs.
 */
final class ConfigDeliveryTest extends DatabaseTestCase
{
    use Deadlocks;

    private const UUID = 'b1c0e3f4-1234-4abc-8def-0123456789ab';
    private const VLESS = 'vless://' . self::UUID . '@de.example.com:443?type=tcp&security=reality#Berlin-VLESS';
    private const TROJAN = 'trojan://secret@de.example.com:8443#Berlin-Trojan';
    private const OLD = 'vless://00000000-0000-4000-8000-000000000000@old.example.com:443#Old';

    private User $ali;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-12 12:00:00');
        $this->fakePanel();
        $this->ali = $this->customer(['username' => 'ali']);
    }

    public function testAConfigsServerWithItsSubscriptionServerOffSellsTheConfigsAndNeverAsksForALink(): void
    {
        FakeProvider::$subscriptionBase = null;
        $server = $this->deliveringServer('Berlin', Delivery::Configs, ['serves_subscriptions' => false]);
        $plan = $this->plan([], $server);
        $calls = [];
        FakeProvider::$onCall = static function (int $id, string $call) use (&$calls): void {
            $calls[] = $call;
        };

        self::assertNull($this->service(ServerReadiness::class)->problem($server), 'no link to hand over: a panel serving none holds nothing back');
        self::assertSame(['Berlin'], array_map(static fn(array $choice): string => $choice['server']->name, $this->service(ServerSelector::class)->choices($plan)));
        $service = $this->buy($this->ali, $plan, $server)->subscription ?? self::fail('The purchase made no service.');

        self::assertNotContains('servesSubscriptions', $calls, 'never asked whether it serves links');
        $service->refresh();
        self::assertNull($service->subscription_url, 'the panel gave none, and none is needed');
        self::assertSame([FakeProvider::configOf('ali_1', 'sub-1')], $service->configs, 'read at once and kept');
        $deliverable = $service->deliverable();
        self::assertSame([Delivery::Configs, null, [FakeProvider::configOf('ali_1', 'sub-1')]], [$deliverable->delivery, $deliverable->link, $deliverable->configs]);
    }

    public function testABothServerKeepsTheLinkAndTheConfigs(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Both);
        FakeProvider::$configs[$server->id]['ali_1'] = [self::VLESS, self::TROJAN];

        $service = $this->buy($this->ali, $this->plan([], $server), $server)->subscription?->refresh() ?? self::fail('The purchase made no service.');

        self::assertSame(['https://fake.test/sub/sub-1', [self::VLESS, self::TROJAN]], [$service->subscription_url, $service->configs]);
        $deliverable = $service->deliverable();
        self::assertSame(['https://fake.test/sub/sub-1', [self::VLESS, self::TROJAN]], [$deliverable->link, $deliverable->configs]);
    }

    public function testABothServerWhosePanelStoppedServingLinksStillFailsTheSale(): void
    {
        FakeProvider::$subscriptionBase = null;
        $server = $this->deliveringServer('Berlin', Delivery::Both);

        $order = $this->checkout($this->ali, $this->plan([], $server), $server);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertStringContainsString('پنل «Berlin» لینک اشتراک نمی‌دهد؛ ', (string) $order->notes, 'the link is due as before');
        self::assertSame([], FakeProvider::$created);
    }

    public function testAGiftCodesServiceIsHandedItsConfigs(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        FakeProvider::$configs[$server->id]['ali_1'] = [self::VLESS];
        $this->giftCodesOn();
        $this->giftCode('PLANCODE2345', ['kind' => GiftCodeKind::Plan, 'amount' => null, 'plan_id' => $this->plan([], $server)->id]);

        $redeemed = $this->service(GiftCodes::class)->redeem($this->ali, 'PLANCODE2345', tell: false);

        $service = $redeemed->given->order?->subscription?->refresh() ?? self::fail('The gift made no service.');
        self::assertSame([self::VLESS], $service->configs, 'read as any sale\'s');
    }

    public function testAManualOrdersServiceIsHandedItsConfigs(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        FakeProvider::$configs[$server->id]['ali_1'] = [self::VLESS];

        $order = $this->service(ManualOrders::class)->make($this->ali, $this->panelActor(), ['plan_id' => $this->plan([], $server)->id, 'server_id' => $server->id, 'payment' => 'free'], 'manual-1');

        self::assertSame(OrderStatus::Fulfilled, $order->status);
        self::assertSame([self::VLESS], $order->subscription?->refresh()->configs, 'read as any sale\'s');
    }

    public function testASubscriptionServerReadsNoConfigs(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Subscription);

        $service = $this->buy($this->ali, $this->plan([], $server), $server)->subscription?->refresh() ?? self::fail('The purchase made no service.');

        self::assertSame(['https://fake.test/sub/sub-1', null], [$service->subscription_url, $service->configs]);
        self::assertSame([], FakeProvider::$configsAsked, 'as before: the link alone');
    }

    /** @return array<string, array{string}> */
    public static function configsNotGiven(): array
    {
        return ['none given' => ['none'], 'refused' => ['refused'], 'out of reach' => ['unreachable']];
    }

    #[DataProvider('configsNotGiven')]
    public function testAClientWhoseConfigsAreNotGivenIsTakenBackAndTheOrderFails(string $how): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        $failure = $this->configsFail($server, 'ali_1', $how);

        $order = $this->checkout($this->ali, $this->plan([], $server), $server);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertSame('پنل «Berlin» ' . ProvisioningService::NO_CONFIGS, $order->notes, 'what any reader of the order may read');
        self::assertSame($failure === null ? null : 'پنل «Berlin» ' . ProvisioningService::NO_CONFIGS . ' ' . ProviderErrorPresenter::describe($failure), $order->diagnosis, "the shop's reason — a client made and taken back — then the panel's own, for the owner");
        self::assertCount(1, FakeProvider::$created, 'the client was made…');
        self::assertSame([['server' => $server->id, 'name' => 'ali_1']], FakeProvider::$deleted, '…and taken back, so a retry leaves no stray behind');
        self::assertSame(0, Subscription::query()->count());
    }

    #[DataProvider('configsNotGiven')]
    public function testABothServerWhoseConfigsAreNotGivenDeliversTheLinkAndReadsThemAtTheNextLook(string $how): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Both);
        $failure = $this->configsFail($server, 'ali_1', $how);
        $this->reportGroup();

        $order = $this->checkout($this->ali, $this->plan([], $server), $server);

        self::assertSame(OrderStatus::Fulfilled, $order->status, 'the link carries every config');
        $shortfall = 'پنل «Berlin» ' . ProvisioningService::NO_CONFIGS_YET;
        self::assertSame($failure === null ? $shortfall : $shortfall . ' ' . ProviderErrorPresenter::describe($failure), $order->diagnosis, 'why, for the owner: a panel that keeps failing them is noticed');
        $purchase = ReportMessage::query()->where('topic', Topic::Purchases->value)->value('text');
        self::assertStringContainsString(ProvisioningService::NO_CONFIGS_YET, (string) $purchase, "the main shop's purchase report says so: its group is the owner's");
        self::assertNull($order->notes, 'nothing for anyone else: the order was delivered');
        self::assertNull(OrderDirectory::notes($order), 'no reader but the owner reads it');
        $service = $order->subscription?->refresh() ?? self::fail('The purchase made no service.');
        self::assertSame(['https://fake.test/sub/sub-1', null], [$service->subscription_url, $service->configs], 'none kept: not read yet');
        self::assertSame([], FakeProvider::$deleted, 'its client stays');

        unset(FakeProvider::$configs[$server->id]['ali_1']);
        FakeProvider::$refusing = FakeProvider::$failing = [];
        $server->forceFill(['last_error' => null])->save();
        $this->provisioning()->look($service->setRelation('server', $server));
        self::assertSame([FakeProvider::configOf('ali_1', 'sub-1')], $service->refresh()->configs, 'read at the next look');
    }

    public function testAClientWhoseConfigsAreRefusedAndWhoseTakeBackFailsIsNeverMadeTwice(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        FakeProvider::$refusing[$server->id] = ['configsOf', 'deleteClient'];
        $logs = $this->logs();

        $order = $this->checkout($this->ali, $this->plan([], $server), $server);

        self::assertSame(OrderStatus::Failed, $order->status);
        self::assertCount(1, FakeProvider::$created, 'a refusal of the configs is no name taken: no second client under the next name');
        self::assertTrue($logs->hasErrorThatContains('Could not take back client ali_1 on Berlin; delete it by hand'));
    }

    public function testANewLinkOnAConfigsServerReadsTheNewConfigsWithoutNeedingALink(): void
    {
        FakeProvider::$subscriptionBase = null;
        $server = $this->deliveringServer('Berlin', Delivery::Configs, ['serves_subscriptions' => false]);
        $service = $this->buy($this->ali, $this->plan([], $server), $server)->subscription ?? self::fail('The purchase made no service.');

        $this->provisioning()->rotateLink($service);

        self::assertSame(['ali_1'], FakeProvider::$rotated);
        $service->refresh();
        self::assertNull($service->subscription_url);
        self::assertSame([FakeProvider::configOf('ali_1', 'sub-rotated-1')], $service->configs, 'the new credentials\' configs');
    }

    public function testANewLinkOnAConfigsServerWhosePanelStoppedServingLinksKeepsNoDeadLink(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        $service = $this->buy($this->ali, $this->plan([], $server), $server)->subscription ?? self::fail('The purchase made no service.');
        self::assertSame('https://fake.test/sub/sub-1', $service->subscription_url);
        FakeProvider::$subscriptionBase = null;

        $this->provisioning()->rotateLink($service);

        $service->refresh();
        self::assertNull($service->subscription_url, 'the old link died with the old credentials: never kept');
        self::assertSame([FakeProvider::configOf('ali_1', 'sub-rotated-1')], $service->configs);
    }

    public function testANewLinkOnABothServerTakesTheNewLinkAndConfigs(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Both);
        $service = $this->buy($this->ali, $this->plan([], $server), $server)->subscription ?? self::fail('The purchase made no service.');

        $this->provisioning()->rotateLink($service);

        $service->refresh();
        self::assertSame(['https://fake.test/sub/sub-rotated-1', [FakeProvider::configOf('ali_1', 'sub-rotated-1')]], [$service->subscription_url, $service->configs]);
    }

    public function testANewLinkWhoseRecordMeetsADeadlockIsRecordedAllTheSame(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Both);
        $service = $this->buy($this->ali, $this->plan([], $server), $server)->subscription ?? self::fail('The purchase made no service.');
        $this->swap(ConnectionInterface::class, $this->outermost(), ProvisioningService::class);
        $met = $this->deadlockOn('update ' . self::sqlTable('subscriptions') . ' set "configs"');

        $this->provisioning()->rotateLink($service);

        self::assertSame(1, $met());
        $service->refresh();
        self::assertSame(['https://fake.test/sub/sub-rotated-1', [FakeProvider::configOf('ali_1', 'sub-rotated-1')]], [$service->subscription_url, $service->configs], 'the old ones are dead: neither stays');
    }

    public function testANewLinkHoldsTheServiceWhileItsConfigsAreRead(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        $service = $this->buy($this->ali, $this->plan([], $server), $server)->subscription ?? self::fail('The purchase made no service.');
        $held = null;
        FakeProvider::$onCall = static function (int $id, string $call) use ($server, $service, &$held): void {
            if ($call === 'rotateClientCredentials') {
                // A slow panel: the rotation takes as long as the hold it was given.
                Carbon::setTestNow(now()->addSeconds(ProvisioningService::holdSeconds($server) + 1));
            } elseif ($call === 'configsOf') {
                $held = Subscription::query()->whereKey($service->id)->where('leased_until', '>', now())->exists();
            }
        };

        $this->provisioning()->rotateLink($service);

        self::assertTrue($held, 'its hold renewed before the panel is asked again: no other change takes it meanwhile');
    }

    public function testANewLinkWhoseConfigsCannotBeReadKeepsNoneAndStands(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Both);
        $service = $this->buy($this->ali, $this->plan([], $server), $server)->subscription ?? self::fail('The purchase made no service.');
        FakeProvider::$refusing[$server->id] = ['configsOf'];
        $logs = $this->logs();

        $this->provisioning()->rotateLink($service);

        $service->refresh();
        self::assertSame(['ali_1'], FakeProvider::$rotated, 'rotated');
        self::assertSame('https://fake.test/sub/sub-rotated-1', $service->subscription_url);
        self::assertNull($service->configs, 'the old ones died with the old credentials: none kept');
        self::assertTrue($logs->hasWarningThatContains('could not read its new config links'));
    }

    public function testAMoveOntoAConfigsServerTakesItsConfigsAndNoLinkOfThePreviousServers(): void
    {
        [$berlin, $paris, $plan] = $this->twoServers(Delivery::Subscription, Delivery::Configs);
        $service = $this->mirrored($this->subscription($this->ali, $plan, $berlin, 'ali_1'));
        FakeProvider::$mintsSubId = false; // the target serves no link for its clients
        FakeProvider::$configs[$paris->id]['ali_1'] = [self::VLESS, self::TROJAN];

        $this->provisioning()->move($service, $paris, leavePrevious: false);

        $service->refresh();
        self::assertSame([$paris->id, 'ali_1'], [$service->server_id, $service->remote_name]);
        self::assertNull($service->subscription_url, 'a link of the previous server\'s is no longer the customer\'s');
        self::assertSame([self::VLESS, self::TROJAN], $service->configs);
        self::assertSame([['server' => $berlin->id, 'name' => 'ali_1']], FakeProvider::$deleted, 'the old client gone');
    }

    #[DataProvider('configsNotGiven')]
    public function testAMoveOntoAConfigsServerThatGivesNoneIsRefusedAndTheNewClientTakenBack(string $how): void
    {
        [$berlin, $paris, $plan] = $this->twoServers(Delivery::Subscription, Delivery::Configs);
        $service = $this->mirrored($this->subscription($this->ali, $plan, $berlin, 'ali_1'));
        $failure = $this->configsFail($paris, 'ali_1', $how);

        try {
            $this->provisioning()->move($service, $paris, leavePrevious: false);
            self::fail('Moved onto a server that gave no configs.');
        } catch (MoveException $e) {
            self::assertSame(MoveStep::Target, $e->step);
            $why = 'سرور مقصد «Paris»: ' . ProvisioningService::NO_CONFIGS;
            if ($failure === null) {
                self::assertSame($why, $e->getMessage());
                self::assertNull($e->getPrevious());
            } else {
                self::assertSame($why . ' ' . ProviderErrorPresenter::summary($failure), $e->getMessage(), 'the panel\'s part in a word, until the reader\'s words replace it');
                self::assertSame($why . ' ' . ProviderErrorPresenter::describe($failure), $e->worded(ProviderErrorPresenter::describe(...))->getMessage(), 'the owner\'s');
                self::assertInstanceOf($failure::class, $e->getPrevious());
                self::assertSame($how === 'unreachable', $e->getPrevious()->unavailable(), 'a target out of reach holds a batch move until it answers');
            }
        }

        self::assertSame([['server' => $paris->id, 'name' => 'ali_1']], FakeProvider::$deleted, 'only the new client, taken back');
        self::assertArrayHasKey('ali_1', FakeProvider::$clients[$berlin->id], 'the old one untouched');
        $service->refresh();
        self::assertSame([$berlin->id, 'https://fake.test/sub/ali_1', null], [$service->server_id, $service->subscription_url, $service->configs]);
    }

    public function testAMoveOntoABothServerWhoseConfigsCannotBeReadTakesTheLinkAlone(): void
    {
        [$berlin, $paris, $plan] = $this->twoServers(Delivery::Subscription, Delivery::Both);
        $service = $this->mirrored($this->subscription($this->ali, $plan, $berlin, 'ali_1'));
        FakeProvider::$failing[$paris->id] = ['configsOf' => ConnectionFailure::Timeout];

        $this->provisioning()->move($service, $paris, leavePrevious: false);

        $service->refresh();
        self::assertSame([$paris->id, 'https://fake.test/sub/sub-1', null], [$service->server_id, $service->subscription_url, $service->configs], 'as a sale there: the link, the configs read at the next look');
        self::assertSame([['server' => $berlin->id, 'name' => 'ali_1']], FakeProvider::$deleted, 'the old client gone, the new one kept');
    }

    public function testANewLinkOnAServerNowDeliveringTheLinkAloneKeepsNoDeadConfigs(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Both);
        $service = $this->buy($this->ali, $this->plan([], $server), $server)->subscription ?? self::fail('The purchase made no service.');
        self::assertNotNull($service->configs);
        $server->forceFill(['meta' => ['delivery' => Delivery::Subscription->value]])->save();
        $service->setRelation('server', $server);

        $this->provisioning()->rotateLink($service);

        $service->refresh();
        self::assertSame(['https://fake.test/sub/sub-rotated-1', null], [$service->subscription_url, $service->configs], 'the old ones died with the old credentials: switched back to configs, none are handed out');
        self::assertSame(['ali_1'], FakeProvider::$configsAsked, 'read at the sale alone');
    }

    public function testAMoveOntoAServerDeliveringTheLinkAloneKeepsNoConfigsOfThePreviousServers(): void
    {
        [$berlin, $paris, $plan] = $this->twoServers(Delivery::Configs, Delivery::Subscription);
        $service = $this->mirrored($this->subscription($this->ali, $plan, $berlin, 'ali_1', ['configs' => [self::OLD]]));

        $this->provisioning()->move($service, $paris, leavePrevious: false);

        $service->refresh();
        self::assertSame([$paris->id, 'https://fake.test/sub/sub-1', null], [$service->server_id, $service->subscription_url, $service->configs]);
        self::assertSame([], FakeProvider::$configsAsked);
    }

    public function testAServiceMovedSwitchedOffHasNoConfigsReadUntilItRuns(): void
    {
        [$berlin, $paris, $plan] = $this->twoServers(Delivery::Subscription, Delivery::Configs);
        $service = $this->mirrored($this->subscription($this->ali, $plan, $berlin, 'ali_1', ['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()]), enabled: false);

        $this->provisioning()->move($service, $paris, leavePrevious: false, switchedOff: true);

        $service->refresh();
        self::assertSame([$paris->id, SubscriptionStatus::Disabled, null], [$service->server_id, $service->status, $service->configs]);
        self::assertSame([], FakeProvider::$configsAsked, 'a switched-off client may be given notice configs in place of its own');
    }

    public function testALinklessClientOnAConfigsServerIsClaimedWithItsConfigsAndRefusedWhereTheLinkIsDue(): void
    {
        $this->claimsOn();
        $server = $this->deliveringServer('Berlin', Delivery::Both, ['serves_subscriptions' => false]);
        FakeProvider::put($server, new ClientInfo(name: 'manual_1', enabled: true, totalBytes: 30 * Traffic::GIGABYTE, expiry: Expiry::at(new \DateTimeImmutable('2026-11-01 12:00:00')), subscriptionUrl: null));
        FakeProvider::$credentials[$server->id]['manual_1'] = [self::UUID];
        FakeProvider::$configs[$server->id]['manual_1'] = [self::VLESS];
        $claims = $this->service(ServiceClaims::class);

        try {
            $claims->claim($this->ali, self::VLESS);
            self::fail('Claimed without the link its server hands over.');
        } catch (ServiceClaimRefusedException $e) {
            self::assertSame(ClaimRefusal::NoLink, $e->reason);
        }

        $server->forceFill(['meta' => ['delivery' => Delivery::Configs->value]])->save();
        // Its client named after the customer a while after it was claimed: that write stamps the row anew.
        FakeProvider::$onCall = static function (int $id, string $call): void {
            if ($call === 'updateClient') {
                Carbon::setTestNow(now()->addMinute());
            }
        };
        $claimed = $claims->claim($this->ali, self::VLESS)->refresh();

        self::assertSame(['manual_1', $server->id, null], [$claimed->remote_name, $claimed->server_id, $claimed->subscription_url]);
        self::assertSame([self::VLESS], $claimed->configs, 'read once it is the customer\'s');
    }

    public function testTheCustomersLookReadsTheConfigsAgain(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]));
        FakeProvider::$configs[$server->id]['ali_1'] = [self::VLESS, self::TROJAN];
        // A while after the row was written: the look's own read of the client stamps the row anew before the configs.
        Carbon::setTestNow(now()->addMinute());

        $this->provisioning()->look($service);

        self::assertSame([self::VLESS, self::TROJAN], $service->refresh()->configs);
    }

    public function testAReadKeepsWhatThePanelGivesNowEvenNone(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]));
        FakeProvider::$configs[$server->id]['ali_1'] = [];

        self::assertSame([], $this->configs()->refresh($service));
        self::assertSame([], $service->refresh()->configs, 'read, and none: not "never read"');
        self::assertSame([], $service->deliverable()->configs);
    }

    public function testAReadNeverWritesOverConfigsANewLinkWroteMeanwhile(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]));
        $reading = Subscription::query()->findOrFail($service->id);
        FakeProvider::$configs[$server->id]['ali_1'] = [self::OLD, self::TROJAN];
        // While the panel is read, a new link writes its own configs, a second later.
        $wrote = false;
        FakeProvider::$onCall = static function (int $id, string $call) use ($service, &$wrote): void {
            if ($call === 'configsOf' && !$wrote) {
                $wrote = true;
                Carbon::setTestNow(now()->addSecond());
                $service->refresh()->forceFill(['configs' => [self::VLESS]])->save();
            }
        };

        self::assertSame([self::VLESS], $this->configs()->refresh($reading), 'the row as it is now');
        self::assertSame([self::VLESS], $service->refresh()->configs, 'the read that started before it never writes over it');

        self::assertSame([self::OLD, self::TROJAN], $this->configs()->refresh($service), 'a read from the row as it is now is kept');
        self::assertSame([self::OLD, self::TROJAN], $service->refresh()->configs);
    }

    public function testAReadNeverWritesOverAChangeUnderWay(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]));
        FakeProvider::$configs[$server->id]['ali_1'] = [self::VLESS];
        // Another change holds the service (a new link reading its configs): its own write is due when it is through.
        $service->forceFill(['lease_token' => str_repeat('a', 32), 'leased_until' => now()->addMinute()])->save();

        self::assertSame([self::OLD], $this->configs()->refresh($service), 'the row as it is');
        self::assertSame([self::OLD], $service->refresh()->configs);
    }

    public function testAReadKeepsNothingForAServiceThatStoppedMeanwhile(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]));
        $reading = Subscription::query()->findOrFail($service->id);
        // Switched off before the read began: a panel may give a switched-off client notice configs in place of its own.
        $service->forceFill(['status' => SubscriptionStatus::Disabled, 'disabled_at' => now()])->save();

        self::assertSame([self::OLD], $this->configs()->refresh($reading));
        self::assertSame([self::OLD], $service->refresh()->configs);
    }

    public function testConfigsAreKeptAsTheRowsOtherWritesKeepThem(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]));
        $named = 'vless://' . self::UUID . '@de.example.com:443?path=%2Fws#' . rawurlencode('آلمان/۱');
        FakeProvider::$configs[$server->id]['ali_1'] = [$named];

        $this->configs()->refresh($service);

        $raw = Subscription::query()->whereKey($service->id)->toBase()->value('configs');
        self::assertSame((new Subscription())->forceFill(['configs' => [$named]])->getAttributes()['configs'], $raw, 'one encoding, whoever writes them');
    }

    public function testAFailedReadKeepsTheConfigsKeptAndIsRecordedOnTheServer(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]));
        FakeProvider::$failing[$server->id] = ['configsOf' => ConnectionFailure::Timeout];
        $logs = $this->logs();

        self::assertSame([self::OLD], $this->configs()->refresh($service));

        self::assertSame([self::OLD], $service->refresh()->configs);
        self::assertNotNull($server->refresh()->last_error, 'a panel out of reach, as any contact records it');
        self::assertTrue($logs->hasWarningThatContains('Could not read the config links of service #' . $service->id));
    }

    public function testNothingIsReadForAServerDeliveringTheLinkAlone(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Subscription);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]));

        self::assertSame([self::OLD], $this->configs()->refresh($service), 'the row\'s, as it is');
        $this->provisioning()->look($service);

        self::assertSame([], FakeProvider::$configsAsked);
    }

    public function testNothingIsReadForAServiceThatDoesNotRun(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        $plan = $this->plan([], $server);
        $ended = $this->mirrored($this->subscription($this->ali, $plan, $server, 'ali_1', ['status' => SubscriptionStatus::Expired, 'expires_at' => now()->subDay(), 'configs' => [self::OLD]]));
        $off = $this->mirrored($this->subscription($this->ali, $plan, $server, 'ali_2', ['status' => SubscriptionStatus::Disabled, 'disabled_at' => now(), 'configs' => [self::OLD]]), enabled: false);
        $gone = $this->subscription($this->ali, $plan, $server, 'ali_3', ['status' => SubscriptionStatus::Deleted, 'ended_at' => now()]);

        self::assertSame([[self::OLD], [self::OLD], null], [$this->configs()->refresh($ended), $this->configs()->refresh($off), $this->configs()->refresh($gone)]);
        self::assertSame([], FakeProvider::$configsAsked, 'a panel may give an ended or switched-off client notice configs');
    }

    public function testNothingIsReadFromAPanelLeftAloneAfterAFailure(): void
    {
        $server = $this->deliveringServer('Berlin', Delivery::Configs, ['last_error' => 'Connection timed out', 'last_checked_at' => now()]);
        $service = $this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]);

        self::assertSame([self::OLD], $this->configs()->refresh($service));
        self::assertSame([], FakeProvider::$configsAsked);
    }

    public function testNothingIsAskedOfAConnectorThatGivesNoConfigs(): void
    {
        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true);
        $server = $this->deliveringServer('Berlin', Delivery::Configs);
        $service = $this->subscription($this->ali, $this->plan([], $server), $server, 'ali_1', ['configs' => [self::OLD]]);
        $asked = [];
        FakeProvider::$onCall = static function (int $id, string $call) use (&$asked): void {
            $asked[] = $call;
        };

        self::assertSame([self::OLD], $this->configs()->refresh($service));
        self::assertSame([], $asked, 'its panel not asked at all');
    }

    public function testAServerDeliveringConfigsOnAConnectorWithoutThemCannotSell(): void
    {
        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true);
        $configs = $this->deliveringServer('Berlin', Delivery::Configs);
        $both = $this->deliveringServer('Paris', Delivery::Both);
        $readiness = $this->service(ServerReadiness::class);

        self::assertSame([ServerReadiness::NO_CONFIGS, ServerReadiness::NO_CONFIGS], [$readiness->problem($configs), $readiness->problem($both)]);
        self::assertSame(Unsellable::NoConfigs, $readiness->verdict($configs)[0] ?? null);
        self::assertSame([], $this->service(ServerSelector::class)->choices($this->plan([], [$configs, $both])), 'neither offered');
    }

    public function testOnlyAServerHandingOverTheLinkIsHeldBackByItsSubscriptions(): void
    {
        $readiness = $this->service(ServerReadiness::class);
        $unchecked = $this->deliveringServer('Berlin', Delivery::Configs, ['serves_subscriptions' => null]);
        $none = $this->deliveringServer('Paris', Delivery::Configs, ['serves_subscriptions' => false]);
        $both = $this->deliveringServer('Rome', Delivery::Both, ['serves_subscriptions' => false]);
        $link = $this->deliveringServer('Oslo', Delivery::Subscription, ['serves_subscriptions' => false]);

        self::assertSame([null, null], [$readiness->problem($unchecked), $readiness->problem($none)], 'configs alone: whether links are served does not matter');
        $noLinks = 'سرور لینک اشتراک نمی‌دهد؛ سرور را دوباره بررسی کنید. به جای آن می‌توانید «تحویل سرویس» سرور را «کانفیگ» کنید.';
        self::assertSame([$noLinks, $noLinks], [$readiness->problem($both), $readiness->problem($link)], 'the link due: as before, with configs offered as the way out');

        FakeProvider::$capabilities = new Capabilities(inbounds: true, linkRotation: true, ipLimit: true);
        self::assertSame('سرور لینک اشتراک نمی‌دهد؛ سرور را دوباره بررسی کنید.', $readiness->problem($link), 'no configs to offer on a connector without them');
    }

    /**
     * A server on the fake panel delivering as `$delivery` says, with one selectable inbound (key "1").
     *
     * @param array<string, mixed> $overrides
     */
    private function deliveringServer(string $name, Delivery $delivery, array $overrides = []): Server
    {
        $server = $this->fakeServer($name, $overrides + ['meta' => ['delivery' => $delivery->value]]);
        $this->inbound($server, '1');

        return $server;
    }

    /**
     * The client's configs not given by the server's panel, as `$how` says (configsNotGiven()): none, refused, or out of
     * reach — and the failure its panel answers with, null for none.
     */
    private function configsFail(Server $server, string $name, string $how): ?ProviderException
    {
        if ($how === 'none') {
            FakeProvider::$configs[$server->id][$name] = [];

            return null;
        }
        if ($how === 'refused') {
            FakeProvider::$refusing[$server->id] = ['configsOf'];

            return new PanelApiException('The fake panel refused configsOf.', 200, 'refused by the test');
        }
        FakeProvider::$failing[$server->id] = ['configsOf' => ConnectionFailure::Timeout];

        return new ConnectionException(ConnectionFailure::Timeout, 'Connection failed');
    }

    /** @return array{Server, Server, Plan} Berlin and Paris, delivering as said, and a plan sold on both. */
    private function twoServers(Delivery $berlin, Delivery $paris): array
    {
        $from = $this->deliveringServer('Berlin', $berlin);
        $to = $this->deliveringServer('Paris', $paris);

        return [$from, $to, $this->plan([], [$from, $to])];
    }

    /** A wallet-paid purchase of the plan on the server, delivered or not: the order as it was left. */
    private function checkout(User $user, Plan $plan, Server $server): Order
    {
        $this->service(WalletService::class)->credit($user, $plan->price, 'test');
        $order = $this->service(OrderService::class)->openPurchase($user, $plan, $server);
        $this->service(PaymentService::class)->createForOrder($order, $this->walletMethod());

        return $order->refresh();
    }

    private function provisioning(): ProvisioningService
    {
        return $this->service(ProvisioningService::class);
    }

    private function configs(): ServiceConfigs
    {
        return $this->service(ServiceConfigs::class);
    }
}

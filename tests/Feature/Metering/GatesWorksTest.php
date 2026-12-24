<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Accounts\Services\AccountMerger;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Services\ManualOrders;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Store\Models\Website;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ServiceConfigs;
use App\Modules\Subscriptions\Services\SubscriptionActions;
use App\Modules\Telegram\Handlers\TopUpHandler;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Tests\Fakes\FakeProvider;
use Tests\HttpTestCase;

/**
 * What works for a service the wallet pays as it is used as for any service: its configs, a new link, its own name, its
 * device limit, support's switch, a move and a delete on the services screen, a manual order of its plan (in an agent's
 * shop too). One switched off for its balance is not running: its configs are not read from its panel (a switched-off
 * client may be given notice configs), the ones kept still shown.
 */
final class GatesWorksTest extends HttpTestCase
{
    use MeteredServices;

    private Website $website;
    private User $ali;
    private Server $server;
    private Plan $usage;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->website = $this->website();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer();
        $this->usage = $this->usagePlan($this->server);
        $this->bearer($this->customerSession($this->ali));
    }

    public function testABalanceOffServiceIsNotRunningForItsConfigs(): void
    {
        $handing = $this->sellingServer('هلند', ['meta' => ['delivery' => Delivery::Configs->value]]);
        $running = $this->meteredService($this->ali, $this->usage, $handing, 'ali_on', ['configs' => ['vless://kept-on']]);
        $off = $this->meteredService($this->ali, $this->usage, $handing, 'ali_off', ['configs' => ['vless://kept-off'], 'meter_off_at' => now()->subMinute(), 'meter_panel_off' => true]);
        $configs = $this->service(ServiceConfigs::class);

        $configs->refresh($running);
        self::assertSame(['ali_on'], FakeProvider::$configsAsked, 'the running one read from its panel');
        self::assertSame(['vless://kept-off'], $configs->refresh($off), 'the one off for its balance: the ones kept');
        self::assertSame(['ali_on'], FakeProvider::$configsAsked, 'its panel not asked');
        self::assertTrue($configs->offered($off), 'the ones kept still shown');

        // Inside the link: only while it runs.
        $linked = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_link');
        self::assertTrue($configs->insideLink($linked));
        $linked->forceFill(['meter_off_at' => now(), 'meter_panel_off' => true])->save();
        self::assertFalse($configs->insideLink($linked->refresh()));
    }

    public function testWhatWorksForAnyServiceWorksForIt(): void
    {
        $metered = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_m', ['ip_limit' => 2]);
        $path = $this->storeApi($this->website, "/subscriptions/{$metered->id}");

        $row = $this->decode($this->get($path))['subscription'];
        self::assertSame([2, true, true], [$row['devices'], $row['link_rotation'], $row['configs_offered']], 'its device limit, a new link, its configs');
        self::assertSame(200, $this->postJson("{$path}/rotate-link")->getStatusCode());
        self::assertSame(['ali_m'], FakeProvider::$rotated);
        self::assertSame('خانه', $this->decode($this->patchJson($path, ['label' => 'خانه']))['subscription']['label'], 'its own name');
        self::assertSame(200, $this->get("{$path}/configs")->getStatusCode());

        $actions = $this->service(SubscriptionActions::class);
        $allowed = $actions->allowed($metered->refresh());
        self::assertSame([true, true, true, true, false], [$allowed['sync'], $allowed['disable'], $allowed['move'], $allowed['delete'], $allowed['enable']]);
        $actions->disable($metered, $this->panelActor(), null);
        self::assertSame(SubscriptionStatus::Disabled, $metered->refresh()->status, 'support switches it off');
        self::assertTrue($actions->allowed($metered)['enable']);
        $actions->enable($metered, $this->panelActor());
        self::assertSame(SubscriptionStatus::Active, $metered->refresh()->status, 'and on');
        $said = $this->telegram()->sentTo((int) $this->ali->telegram_id);
        self::assertSame(self::text(BotText::ServiceEnabledBySupport, ['client' => $metered->shownAs()]), end($said), 'running again: told so');
    }

    public function testSupportsSwitchAndTheBalancesAreTwo(): void
    {
        $off = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_off', ['meter_off_at' => now()->subHour(), 'meter_panel_off' => true]);
        FakeProvider::mirror($off, enabled: false);
        $actions = $this->service(SubscriptionActions::class);

        $actions->disable($off, $this->panelActor(), null);
        self::assertSame(SubscriptionStatus::Disabled, $off->refresh()->status, 'support switches it off as well');
        $actions->enable($off, $this->panelActor());

        $off->refresh();
        self::assertSame([SubscriptionStatus::Active, true], [$off->status, $off->meter_off_at !== null], 'support\'s mark gone, its balance\'s kept');
        self::assertNotContains(['name' => 'ali_off', 'enabled' => true], FakeProvider::$enabled, 'its client left off on its panel until a top-up');
        self::assertFalse($off->runs());

        // Never told it runs again: it stays off until a top-up — how much, past the shop's stop (0) by its least charge —,
        // with the balance and the way to top up.
        $chat = (int) $this->ali->telegram_id;
        $said = $this->telegram()->sentTo($chat);
        self::assertSame(self::text(BotText::ServiceEnabledStillOff, ['client' => 'ali_off', 'balance' => Messages::balance('0'), 'need' => Money::format(self::leastTopUp($this->service(MeteringSettings::class)))]), end($said));
        self::assertSame([TopUpHandler::START], array_column(array_merge(...$this->telegram()->buttonsSentTo($chat)), 'callback_data'));
    }

    public function testSwitchedOnAsItsCustomersAccountIsMergedAwayTheNoticeIsByTheWalletOfTheOneThatStays(): void
    {
        $off = $this->meteredService($this->ali, $this->usage, $this->server, 'ali_off', ['status' => SubscriptionStatus::Disabled, 'meter_off_at' => now()->subHour()]);
        $stays = $this->wallet($this->webCustomer(), '50000');
        $stays->forceFill(['created_at' => now()->subYear()])->save();
        $merged = false;
        FakeProvider::$onCall = function (int $server, string $call) use ($stays, &$merged): void {
            if ($call === 'setClientEnabled' && !$merged) {
                $merged = true;
                $this->service(AccountMerger::class)->merge($stays, $this->ali, 'root');
            }
        };

        $this->service(SubscriptionActions::class)->enable($off, $this->panelActor());

        self::assertTrue($merged);
        self::assertSame(SubscriptionStatus::Active, $off->refresh()->status);
        self::assertSame([[$stays->id, self::text(BotText::UsagePaused, ['client' => 'ali_off'])]], Notification::query()->where('type', NoticeType::ServiceEnabled->value)->get()->map(static fn(Notification $notice): array => [$notice->user_id, $notice->text])->all(), 'their wallet pays for it: no top-up asked');
    }

    public function testInAShopThatTakesNoTopUpsTheStillOffNoticeOffersNone(): void
    {
        $bot = $this->sellingTerms($this->agentBot(traffic: 100), now()->subDay());
        self::assertFalse($bot->sells(), 'the main shop suspended its selling: no top-ups there');
        $reza = CurrentBot::run($bot, fn(): User => $this->customer(['telegram_id' => 8080, 'username' => 'reza']));
        $theirs = CurrentBot::run($bot, fn(): Plan => $this->usagePlan($this->server));
        $off = CurrentBot::run($bot, fn(): Subscription => $this->meteredService($reza, $theirs, $this->server, 'reza_off', ['status' => SubscriptionStatus::Disabled, 'meter_off_at' => now()->subHour(), 'meter_panel_off' => true]));

        $this->service(SubscriptionActions::class)->enable($off, $this->panelActor());

        self::assertSame([], $this->telegram()->buttonsSentTo(8080), 'no top-up button');
        $said = $this->telegram()->sentTo(8080);
        $need = CurrentBot::run($bot, fn(): string => self::leastTopUp($this->service(MeteringSettings::class)));
        self::assertSame(self::text(BotText::ServiceEnabledStillOff, ['client' => 'reza_off', 'balance' => Messages::balance('0'), 'need' => Money::format($need)]), end($said), 'what it takes all the same');
    }

    public function testSwitchedOnBySupportWhileTheAgentsTrafficIsOutNoTopUpIsAskedFor(): void
    {
        $bot = $this->agentBot(traffic: 0);
        [$reza, $off] = CurrentBot::run($bot, function (): array {
            $reza = $this->wallet($this->customer(['telegram_id' => 8080, 'username' => 'reza']), '50000');

            return [$reza, $this->meteredService($reza, $this->usagePlan($this->server), $this->server, 'reza_off', ['status' => SubscriptionStatus::Disabled, 'meter_off_at' => now()->subHour(), 'meter_off_reason' => Meter::POOL, 'meter_panel_off' => true])];
        });

        $this->service(SubscriptionActions::class)->enable($off, $this->panelActor());

        self::assertSame([SubscriptionStatus::Active, false], [$off->refresh()->status, $off->runs()], "support's mark gone, the agent's traffic still out");
        $said = $this->telegram()->sentTo(8080);
        self::assertSame(self::text(BotText::UsagePaused, ['client' => 'reza_off']), end($said), 'their wallet pays for it: neither running again nor a top-up away');
        self::assertSame([], $this->telegram()->buttonsSentTo(8080));
        self::assertSame('50000.00', $reza->refresh()->balance());
    }

    public function testSupportMakesAnOrderOfItsPlanByHand(): void
    {
        $this->botSettings('payg', ['payg_enabled' => true]);

        $order = $this->service(ManualOrders::class)->make($this->ali, $this->panelActor(), ['plan_id' => $this->usage->id, 'server_id' => $this->server->id, 'payment' => 'free', 'expected_gb_price' => $this->usage->gbPrice()], 'manual-1');

        self::assertSame(OrderStatus::Fulfilled, $order->status, (string) $order->notes);
        $made = Subscription::query()->findOrFail($order->subscription_id);
        self::assertSame([true, 0, null], [$made->isMetered(), $made->traffic_limit_bytes, $made->expires_at]);
    }

    public function testAnAgentMakesAnOrderOfTheirPlanByHand(): void
    {
        $bot = $this->agentBot(traffic: 100);
        [$reza, $theirs] = CurrentBot::run($bot, function (): array {
            $this->botSettings('payg', ['payg_enabled' => true]);

            return [$this->customer(['telegram_id' => 8080, 'username' => 'reza']), $this->usagePlan($this->server)];
        });

        $order = CurrentBot::run($bot, fn() => $this->service(ManualOrders::class)->make($reza, $this->panelActor(), ['plan_id' => $theirs->id, 'server_id' => $this->server->id, 'payment' => 'free', 'expected_gb_price' => $theirs->gbPrice()], 'manual-1'));

        self::assertSame(OrderStatus::Fulfilled, $order->status, (string) $order->notes);
        self::assertTrue(Subscription::query()->withoutGlobalScopes()->findOrFail($order->subscription_id)->isMetered());
        self::assertSame(100 * 1024 ** 3, $bot->refresh()->trafficBalance(), 'nothing drawn from the pool at delivery: usage draws it');

        // Its traffic used up: the service would draw from nothing.
        $this->traffic($bot, 0);
        self::assertSame(['plan_id' => [ManualOrders::USAGE_NO_TRAFFIC]], $this->refusedWith(fn() => CurrentBot::run($bot, fn() => $this->service(ManualOrders::class)->make($reza, $this->panelActor(), ['plan_id' => $theirs->id, 'server_id' => $this->server->id, 'payment' => 'free', 'expected_gb_price' => $theirs->gbPrice()], 'manual-2'))));
    }

    /**
     * What an empty wallet must be topped up by for a service it switched off, owing nothing, to come on again: the stop
     * and the least charge.
     */
    private static function leastTopUp(MeteringSettings $settings): string
    {
        return bcadd($settings->stopBalance(), $settings->leastCharge(), 0);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\PlanService;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentActions;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Handlers\AgencyHandler;
use App\Modules\Telegram\Handlers\PurchaseHandler;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Handlers\TopUpHandler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Users\Models\User;
use App\Support\Money;
use App\Support\Traffic;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;

/**
 * An agent's shop selling «پرداخت به ازای مصرف» from its first plan to a service deleted, as its customer reads it in the
 * bot: the price per GB written in Tether, a top-up, the purchase, usage charged by the minute, the agent's traffic used
 * up (off for a while, nothing asked of the customer) and bought again, the wallet run out (off for the balance, what a
 * top-up must bring) and topped up, the delete with its last charge — and the shop's books right at the end.
 */
final class AgentShopStoryTest extends BotTestCase
{
    private const GB = Traffic::GIGABYTE;

    private Server $server;
    private User $agent;
    private Bot $bot;
    private Plan $plan;
    private User $ali;
    private PaymentMethod $card;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->withoutQr();
        $this->server = $this->sellingServer();
        $this->service(RateUpdater::class)->configure(['currencies' => [Currency::USDT->value => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']], 'rounding_step' => 1000]);
        $this->agent = $this->agent(credit: '500000', overrides: ['telegram_id' => self::AGENT_TELEGRAM_ID, 'username' => 'agent']);
        $this->bot = $this->agentBot($this->agent, traffic: 3);
    }

    public function testFromTheAgentsPlanToTheCustomersDelete(): void
    {
        $this->theAgentMakesAPlan();
        $service = $this->aliBuysIt();

        // A GB used: 2,500 Toman of his 40,000, a GB of the agent's three.
        $this->uses($service, 1);
        $this->minute();
        self::assertSame([], $this->toldAli(), 'nothing to tell');
        $this->assertScreen($service, BotText::ServiceStatusUsageOn, used: 1, spent: '2500', balance: '37500');
        self::assertContains(TopUpHandler::START, $this->callbacks(0));

        // Past the agent's traffic: off for a while — his wallet pays —, with nothing for him to do.
        $this->uses($service, 3.5);
        $this->minute();
        self::assertSame([self::text(BotText::UsagePaused, ['client' => $service->shownAs()])], $this->toldAli());
        self::assertSame([], $this->telegram()->buttonsSentTo(self::CHAT), 'no top-up offered: it would switch nothing on');
        self::assertFalse($this->onItsPanel($service));
        self::assertSame(-self::GB / 2, $this->bot->trafficBalance(), 'the half GB past it, the agent\'s to make good');
        $this->assertScreen($service, BotText::ServiceStatusUsagePaused, used: 3.5, spent: '8750', balance: '31250');
        self::assertNotContains(TopUpHandler::START, $this->callbacks(0));
        self::assertStringNotContainsString('🪫', $this->lastSaid(), 'no word of the wallet');
        $this->sendTo($this->bot, $this->tap(PurchaseHandler::planCallback($this->plan->id)));
        self::assertStringEndsWith(self::text(BotText::PlanNoServer), $this->lastSaid(), 'nor is another sold meanwhile');

        // The agent buys 50 GB in the main bot, on their credit: on again at the next minute, and he is told.
        $this->theAgentBuysTraffic();
        $this->minute();
        self::assertSame([self::text(BotText::UsageOn, ['client' => $service->shownAs(), 'balance' => Money::format('31250')])], $this->toldAli());
        self::assertTrue($this->onItsPanel($service));
        $this->assertScreen($service, BotText::ServiceStatusUsageOn, used: 3.5, spent: '8750', balance: '31250');

        // 14 GB more: the wallet runs out, 3,750 below. Off for the balance: what a top-up must bring, and its button.
        $this->uses($service, 17.5);
        $this->minute();
        $need = Money::format('4750');
        self::assertSame([self::text(BotText::UsageOff, ['client' => $service->shownAs(), 'balance' => Messages::balance('-3750'), 'need' => $need])], $this->toldAli());
        self::assertSame([TopUpHandler::START], array_column(array_merge(...$this->telegram()->buttonsSentTo(self::CHAT)), 'callback_data'));
        self::assertFalse($this->onItsPanel($service));
        $this->assertScreen($service, BotText::ServiceStatusUsageOff, used: 17.5, spent: '43750', balance: '-3750');
        self::assertStringEndsWith(self::text(BotText::ServiceUsageOffHint, ['need' => $need]), $this->lastSaid());
        self::assertContains(TopUpHandler::START, $this->callbacks(0));
        $this->pay($this->checkoutOf($this->plan, $this->server), $this->card);
        self::assertSame([self::text(BotText::PlanUsageInDebt, ['balance' => Messages::balance('-3750')])], $this->said(), 'no other bought on a debt');

        // Topped up: on its way at once, on again at the next minute.
        $this->aliTopsUp(10000);
        $this->assertScreen($service, BotText::ServiceStatusUsagePaused, used: 17.5, spent: '43750', balance: '6250');
        $this->telegram()->reset();
        $this->minute();
        self::assertSame([self::text(BotText::UsageOn, ['client' => $service->shownAs(), 'balance' => Money::format('6250')])], $this->toldAli());
        self::assertTrue($this->onItsPanel($service));
        $this->assertScreen($service, BotText::ServiceStatusUsageOn, used: 17.5, spent: '43750', balance: '6250');

        $this->aliDeletesIt($service);
    }

    /** «قیمت هر گیگابایت» 0.025 Tether and a creation fee of 0.1: 2,500 and 10,000 Toman at the rate. */
    private function theAgentMakesAPlan(): void
    {
        CurrentBot::run($this->bot, function (): void {
            $this->botSettings('payg', ['payg_enabled' => true, 'payg_stop_balance' => '0', 'payg_least_charge' => '1000', 'payg_warn_gb' => 0]);
            $this->plan = $this->service(PlanService::class)->create([
                'name' => 'مصرفی', 'billing' => 'usage', 'price_currency' => Currency::USDT->value, 'price' => '0.1', 'gb_price' => '0.025', 'ip_limit' => '2', 'is_active' => true,
                'servers' => [['server_id' => $this->server->id, 'all_inbounds' => true]],
            ]);
            $this->card = $this->cardMethod();
            $this->ali = $this->customer(['username' => 'ali']);
        });
        self::assertSame(['2500.00', '10000.00'], [$this->plan->refresh()->gbPrice(), $this->plan->price]);
    }

    private function aliBuysIt(): Subscription
    {
        $this->sendTo($this->bot, $this->tap(MainMenu::PLANS));
        self::assertContains(self::text(BotText::PlanUsageButton, ['plan' => 'مصرفی', 'unit_price' => Money::format('2500')]), $this->buttonLabels(0));
        $this->sendTo($this->bot, $this->tap(PurchaseHandler::planCallback($this->plan->id)));
        self::assertStringContainsString(Money::format('2500'), $this->lastSaid());
        self::assertStringContainsString(Money::format('10000'), $this->lastSaid());

        // Nothing in his wallet yet: short by the fee, with the way to top up.
        $checkout = $this->checkoutOf($this->plan, $this->server);
        $this->pay($checkout, $this->walletOf($this->bot));
        self::assertContains(TopUpHandler::START, $this->callbacks(0));
        $this->aliTopsUp(50000);
        $this->telegram()->reset();
        $this->pay($checkout, $this->walletOf($this->bot));

        $service = CurrentBot::run($this->bot, fn(): Subscription => Subscription::query()->where('user_id', $this->ali->id)->sole());
        self::assertSame([true, 0, null, null], [$service->isMetered(), $service->traffic_limit_bytes, $service->expires_at, $service->meter_off_at]);
        $delivered = implode("\n", $this->said());
        self::assertStringContainsString(self::text(BotText::ServiceUsageTerm), $delivered, 'no «نامحدود»: as long as the wallet has money');
        self::assertStringNotContainsString('نامحدود', $delivered);
        self::assertSame(3 * self::GB, $this->bot->trafficBalance(), 'nothing drawn at the delivery');
        $this->assertScreen($service, BotText::ServiceStatusUsageOn, used: 0, spent: '0', balance: '40000');

        return $service;
    }

    /** `$amount` Toman by card in the agent's bot: the receipt sent, then approved. */
    private function aliTopsUp(int $amount): void
    {
        $this->sendTo($this->bot, $this->tap(TopUpHandler::START));
        $this->pay(TopUpHandler::checkoutCallback($amount), $this->card);
        CurrentBot::run($this->bot, function (): void {
            $payment = Payment::query()->whereHas('order', fn($order) => $order->where('user_id', $this->ali->id)->where('type', OrderType::WalletTopUp->value))->latest('id')->firstOrFail();
            $this->service(PaymentActions::class)->approve($this->receipt($payment), $this->panelActor());
        });
    }

    private function theAgentBuysTraffic(): void
    {
        $checkout = AgencyHandler::checkoutCallback(50);
        $this->send($this->tap(AgencyHandler::TRAFFIC, chat: self::AGENT_TELEGRAM_ID));
        $this->send($this->tap($checkout, chat: self::AGENT_TELEGRAM_ID));
        $this->send($this->tap(CallbackData::build($checkout, $this->walletOf(null)->id), chat: self::AGENT_TELEGRAM_ID));
        self::assertSame(50 * self::GB - self::GB / 2, $this->bot->trafficBalance(), 'what was past it taken from it');
        $this->telegram()->reset();
    }

    /** Asked first, then the last GB charged and it is gone — its charges gathered, the agent's traffic drawn by the byte. */
    private function aliDeletesIt(Subscription $service): void
    {
        $this->uses($service, 18.5);
        $this->sendTo($this->bot, $this->tap(SubscriptionHandler::serviceCallback($service->id, 'delete')));
        self::assertStringContainsString($service->remote_name, $this->lastSaid());
        self::assertTrue($this->onItsPanel($service), 'asked first');
        $this->sendTo($this->bot, $this->tap(SubscriptionHandler::serviceCallback($service->id, 'delete', 'yes')));

        self::assertStringContainsString(Money::format('3750'), $this->lastSaid(), 'the balance its last charge left');
        self::assertArrayNotHasKey($service->remote_name, FakeProvider::$clients[$this->server->id] ?? []);
        CurrentBot::run($this->bot, function (): void {
            self::assertSame(0, Subscription::query()->count());
            self::assertSame('3750.00', $this->ali->refresh()->balance(), '60,000 in, 10,000 for the creation, 46,250 for 18.5 GB');
            self::assertSame('46250.00', Money::normalize((string) UsageCharge::query()->sum('amount')));
            $usage = Order::query()->where('type', OrderType::Usage->value)->sole();
            self::assertSame([OrderStatus::Fulfilled, '46250.00'], [$usage->status, (string) $usage->amount], 'the month\'s usage, one order');
        });
        self::assertSame((int) (34.5 * self::GB), $this->bot->trafficBalance(), '53 GB bought, 18.5 used');
        $this->sendTo($this->bot, $this->tap(MainMenu::SUBSCRIPTIONS));
        self::assertSame([self::text(BotText::SubscriptionsEmpty)], $this->said());
    }

    /** The checkout `$checkout` drawn in the agent's bot, then paid with `$method`. */
    private function pay(string $checkout, PaymentMethod $method): void
    {
        $this->sendTo($this->bot, $this->tap($checkout));
        $this->sendTo($this->bot, $this->tap(CallbackData::build($checkout, $method->id)));
    }

    private function walletOf(?Bot $bot): PaymentMethod
    {
        return CurrentBot::run($bot ?? Bot::MAIN, fn(): PaymentMethod => $this->walletMethod());
    }

    /** The client's count on its panel now: `$gb` GB downloaded in all. */
    private function uses(Subscription $service, float $gb): void
    {
        $client = FakeProvider::$clients[$this->server->id][$service->remote_name];
        FakeProvider::put($this->server, new ClientInfo($client->name, $client->enabled, downloadBytes: (int) ($gb * self::GB), subscriptionUrl: $client->subscriptionUrl, ipLimit: $client->ipLimit));
    }

    /** The scheduler's next minute, what the bot says from here on its own. */
    private function minute(): void
    {
        $this->telegram()->reset();
        Carbon::setTestNow(now()->addMinute());
        $this->service(MeterUsageTask::class)->run();
    }

    /** @return list<string> What Ali was told since. */
    private function toldAli(): array
    {
        return array_values($this->telegram()->sentTo(self::CHAT));
    }

    private function onItsPanel(Subscription $service): bool
    {
        return FakeProvider::$clients[$this->server->id][$service->remote_name]->enabled;
    }

    /** The service's screen as Ali opens it now: its state's word, its price per GB, what it used and cost, his balance. */
    private function assertScreen(Subscription $service, BotText $state, float $used, string $spent, string $balance): void
    {
        $this->sendTo($this->bot, $this->tap(SubscriptionHandler::serviceCallback($service->id)));

        $wallet = Messages::balance($balance);
        self::assertStringStartsWith(self::text(BotText::ServiceUsageDetails, [
            'client' => $service->shownAs(),
            'plan' => 'مصرفی',
            'server' => $this->server->name,
            'status' => self::text($state),
            'unit_price' => Money::format('2500'),
            'used' => $used > 0 ? Messages::bytes((int) ($used * self::GB)) : self::text(BotText::ServiceUnused),
            'spent' => Money::format($spent),
            'balance' => $wallet,
            'devices' => Messages::devices(2),
            'last_online' => self::text(BotText::ServiceNeverConnected),
            'connection' => self::text(BotText::ServiceOffline),
        ]), $this->lastSaid());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Agency\Models\TrafficTransaction;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\PlanRepricer;
use App\Modules\Catalog\Services\SellingCurrencies;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\UsageServiceOffException;
use App\Modules\Orders\Exceptions\WalletInDebtException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Services\UserActions;
use App\Modules\Users\Services\WalletService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;

/**
 * A «پرداخت به ازای مصرف» plan sold: its creation fee is its order (nothing to pay, settled at once), its service has no
 * quota and no end, a customer whose wallet is below zero buys none until the debt is paid, an agent's shop draws nothing
 * from its traffic at the delivery — and its price per GB, written in another currency, comes to whole Toman at each
 * rate, through a change of the plans' prices too, the last one standing while the rate is not usable.
 */
final class PlansSaleTest extends HttpTestCase
{
    private Server $berlin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 12:00:00');
        $this->telegram();
        $this->berlin = $this->sellingServer('Berlin');
        $this->botSettings('payg', ['payg_enabled' => true]);
    }

    public function testItsCreationFeeIsItsOrderAndAFreeOneIsSettledAtOnce(): void
    {
        $website = $this->website();
        $free = $this->usagePlan('0');
        $user = $this->customer(['username' => 'ali']);
        $this->bearer($this->customerSession($user));

        $response = $this->placeOrder($website, $free, $this->berlin, $this->cardMethod(), key: 'free-1');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $checkout = $this->decode($response)['checkout'];
        self::assertSame(['settled', 'fulfilled', '0.00', null], [$checkout['outcome'], $checkout['order']['status'], $checkout['order']['amount'], $checkout['transfer']], 'no fee: nothing to transfer');
        $service = Subscription::query()->findOrFail($checkout['subscription']['id']);
        self::assertSame([0, null], [(int) $service->traffic_limit_bytes, $service->expires_at], 'its client has no quota and no end');

        $fee = $this->usagePlan('15000', 'با هزینه ساخت');
        $order = $this->buy($user, $fee, $this->berlin);
        self::assertSame(['15000.00', '0.00'], [(string) $order->amount, $user->balance()], 'its fee, paid from the wallet');
    }

    public function testAUsagePlanIsNotBoughtOnAWalletBelowZero(): void
    {
        $website = $this->website();
        $plan = $this->usagePlan('0');
        $term = $this->plan(['name' => 'ماهانه'], $this->berlin);
        $user = $this->customer(['username' => 'ali']);
        $this->service(WalletService::class)->debit($user, '3000', 'test', UserActions::DEBT_MAX);
        $this->bearer($this->customerSession($user));
        $card = $this->cardMethod();

        $refused = $this->placeOrder($website, $plan, $this->berlin, $card, key: 'debt-1');
        self::assertSame([422, WalletInDebtException::MESSAGE], [$refused->getStatusCode(), $this->decode($refused)['message'] ?? null]);
        self::assertSame(0, Order::query()->where('plan_id', $plan->id)->count(), 'nothing ordered');
        self::assertSame(200, $this->placeOrder($website, $term, $this->berlin, $card, key: 'term-1')->getStatusCode(), 'a plan by the term is bought as before');
        $thrown = null;
        try {
            $this->service(OrderService::class)->openPurchase($user, $plan, $this->berlin);
        } catch (WalletInDebtException $e) {
            $thrown = $e;
        }
        self::assertNotNull($thrown, 'whichever door asks');

        $this->service(WalletService::class)->credit($user, '3000', 'test');
        $order = $this->buy($user, $plan, $this->berlin);
        self::assertSame(OrderStatus::Fulfilled, $order->status, 'the debt paid: bought');

        $agent = $this->agent(credit: '50000', overrides: ['telegram_id' => 7001, 'username' => 'agent']);
        $this->service(WalletService::class)->debit($agent, '3000', 'test', $agent->credit());
        self::assertSame(OrderStatus::Fulfilled, $this->buy($agent, $plan, $this->berlin)->status, 'an agent below zero within their credit: what their wallet can pay is above it');
    }

    public function testNoUsagePlanIsBoughtWhileAUsageServiceIsOffForTheWallet(): void
    {
        $plan = $this->usagePlan('0');
        $user = $this->customer();
        $off = $this->subscription($user, $plan, $this->berlin, 'ali_1', ['metered' => true, 'meter_off_at' => now()]);
        $open = function () use ($user, $plan): ?string {
            try {
                $this->service(OrderService::class)->openPurchase($user, $plan, $this->berlin);

                return null;
            } catch (UsageServiceOffException $e) {
                return $e->getMessage();
            }
        };

        self::assertSame(UsageServiceOffException::MESSAGE, $open(), 'a new one would be born off too: the top-up first');
        $off->forceFill(['status' => SubscriptionStatus::Disabled])->save();
        self::assertNull($open(), 'one switched off by support is no wallet\'s');

        $off->forceFill(['status' => SubscriptionStatus::Active])->save();
        $this->service(WalletService::class)->credit($user, '5000', 'test');
        self::assertNull($open(), 'topped up past the stop and a least charge: its next run switches it on');
    }

    /**
     * Under MySQL's repeatable read what is read before the customer's row is locked stays as it was then: the open order
     * two taps at once share would be looked for as it was before the first of them made it, and the second make another.
     */
    public function testTheCustomerIsLockedBeforeAnythingOfThemIsRead(): void
    {
        $plan = $this->usagePlan('15000');
        $user = $this->customer();
        $outside = Order::query()->getConnection()->transactionLevel();
        $asked = [];
        $order = $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$asked, $outside): void {
            if ($query->connection->transactionLevel() > $outside) {
                $asked[] = $query->sql;
            }
        }, fn(): Order => $this->service(OrderService::class)->openPurchase($user, $plan, $this->berlin));

        self::assertMatchesRegularExpression('/^select "id" from "\w*users" where /', $asked[0]);
        self::assertSame($order->id, $this->service(OrderService::class)->openPurchase($user, $plan, $this->berlin)->id);
    }

    public function testAnAgentsUsageSaleDrawsNothingFromItsTrafficAtTheDelivery(): void
    {
        $bot = $this->agentBot(traffic: 20);

        CurrentBot::run($bot, function () use ($bot): void {
            $this->botSettings('payg', ['payg_enabled' => true]);
            $plan = $this->usagePlan('0');
            $before = $bot->trafficBalance();

            $order = $this->buy($this->customer(), $plan, $this->berlin);

            self::assertSame($before, $bot->refresh()->trafficBalance(), 'a service of no quota draws what it uses, as it is charged');
            self::assertSame(0, TrafficTransaction::query()->where('order_id', $order->id)->count());
        });
    }

    public function testAForeignPricePerGbComesToWholeTomanAtEachRateAndTheLastStandsWhileTheRateIsNotUsable(): void
    {
        $this->loginAsAdmin();
        $this->manual('100450');
        $form = fn(string $gbPrice): array => [
            'name' => 'تتری', 'billing' => 'usage', 'price_currency' => 'USDT', 'price' => '1.50', 'gb_price' => $gbPrice, 'traffic_gb' => '0', 'ip_limit' => '1',
            'servers' => [['server_id' => $this->berlin->id, 'all_inbounds' => true]],
        ];
        $fine = $this->decode($this->postJson('/api/admin/plans', $form('0.0251')))['plan'];
        self::assertSame(['0.0251', '2522.00'], [$fine['base_prices']['gb_price'], $fine['gb_price']], 'four places a GB (the price two): 2,521.295 up to the Toman');
        $this->assertRefusedUnder('gb_price', 'قیمت هر گیگابایت را به تتر وارد کنید، بیشتر از 0 و حداکثر با ۴ رقم اعشار.', $this->postJson('/api/admin/plans', $form('0.02515')));
        $this->assertRefusedUnder('price', 'هزینه ساخت را به تتر وارد کنید، حداکثر با ۲ رقم اعشار؛ برای ساخت رایگان 0 بگذارید.', $this->postJson('/api/admin/plans', ['price' => '1.505'] + $form('0.05')), message: 'the price keeps the currency\'s places');
        self::assertSame('0.00', $this->decode($this->postJson('/api/admin/plans', ['name' => 'بی‌هزینه', 'price' => ''] + $form('0.05')))['plan']['price'], 'a creation fee left blank: none');
        $this->assertRefusedUnder('gb_price', 'قیمت هر گیگابایت به تومان حداکثر ۱۰۰٬۰۰۰٬۰۰۰ تومان است؛ آن را کمتر کنید.', $this->postJson('/api/admin/plans', $form('1000')));

        $made = $this->postJson('/api/admin/plans', $form('0.05'));
        self::assertSame(201, $made->getStatusCode(), (string) $made->getBody());
        $plan = $this->decode($made)['plan'];
        self::assertSame(['151000.00', '5023.00', '0.05'], [$plan['price'], $plan['gb_price'], $plan['base_prices']['gb_price']], '150,675 up to the thousand; 5,022.5 up to the Toman');

        $this->manual('100470');
        $kept = Plan::query()->findOrFail($plan['id']);
        self::assertSame(['151000.00', '5024.00', '100470'], [(string) $kept->price, $kept->gbPrice(), $kept->priced_rate], 'worked out again with the rate');

        $changed = $this->postJson('/api/admin/plans/prices', ['plan_ids' => [$plan['id']], 'direction' => 'increase', 'mode' => 'percent', 'value' => '10', 'round_to' => 1000, 'prices' => ['price']]);
        self::assertSame(200, $changed->getStatusCode(), (string) $changed->getBody());
        $kept = Plan::query()->findOrFail($plan['id']);
        self::assertSame(['166000.00', '5024.00', '0.05'], [(string) $kept->price, $kept->gbPrice(), $kept->basePrices()['gb_price'] ?? null], 'a change of its price keeps its price per GB as written');

        $this->postJson('/api/admin/plans/prices', ['plan_ids' => [$plan['id']], 'direction' => 'increase', 'mode' => 'percent', 'value' => '7', 'round_to' => 1000, 'prices' => ['gb_price']]);
        $kept = Plan::query()->findOrFail($plan['id']);
        self::assertSame(['166000.00', '5376.00', '0.0535'], [(string) $kept->price, $kept->gbPrice(), $kept->basePrices()['gb_price'] ?? null], 'its price per GB moved, to the nearest of its four places: 0.0535 Tether, 5,375.145 up to the Toman');

        $logs = $this->logs();
        $this->service(PlanRepricer::class)->pricingRateChanged(Currency::USDT, '2000000000', 1000);
        $kept = Plan::query()->findOrFail($plan['id']);
        self::assertSame(['100470', '5376.00'], [$kept->priced_rate, $kept->gbPrice()], 'past a hundred million Toman a GB at that rate: left unstamped, not sold at it, its last price per GB standing');
        self::assertTrue($logs->hasWarningThatContains('would cost more Toman than a price may'));

        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false, 'sources' => ['manual'], 'manual_rate' => '100470']], 'rounding_step' => 1000]);
        $kept = Plan::query()->findOrFail($plan['id']);
        self::assertFalse($this->service(SellingCurrencies::class)->sells($kept), 'not sold while its rate is not usable');
        self::assertSame('5376.00', $kept->gbPrice(), 'its services are charged at the last one');
        $this->expectException(NoServerAvailableException::class);
        $this->service(ServerSelector::class)->resolve($kept, $this->berlin->id);
    }

    public function testAUsagePlanWhosePricePerGbAsWrittenCannotBeReadIsNotPricedAndNotSold(): void
    {
        $logs = $this->logs();
        $this->manual('100000');
        $this->botSettings('payg', ['payg_enabled' => true]);
        $plan = $this->usagePlan('150000');
        $plan->forceFill(['price_currency' => Currency::USDT, 'base_prices' => ['price' => '1.50', 'first_purchase_price' => null, 'agent_price' => null, 'gb_price' => '5e-2'], 'gb_price' => '5000', 'priced_rate' => '99000', 'priced_step' => 1000])->save();

        $this->service(PlanRepricer::class)->pricingRateChanged(Currency::USDT, '100000', 1000);

        $kept = Plan::query()->findOrFail($plan->id);
        self::assertSame(['5000.00', '99000'], [$kept->gbPrice(), $kept->priced_rate], 'left as it is: its last price per GB is not lost, and it is not stamped at the rate now');
        self::assertTrue($logs->hasWarningThatContains('no prices written in it that can be read'));
        $currencies = $this->service(SellingCurrencies::class);
        self::assertFalse($currencies->sells($kept));
        self::assertSame(sprintf(SellingCurrencies::WRITE_AGAIN, 'تتر'), $currencies->planReason($kept));
    }

    /** A usage plan of the current shop on Berlin: `$fee` Toman to make, 2,500 a GB. */
    private function usagePlan(string $fee, string $name = 'مصرفی'): Plan
    {
        return $this->plan(['name' => $name, 'billing' => PlanBilling::Usage, 'gb_price' => '2500', 'price' => $fee, 'duration_hours' => 0, 'traffic_gb' => 0, 'for_renewal' => false], $this->berlin);
    }

    /** Tether switched on in «نرخ ارز» at the owner's manual rate, Toman prices rounded up to the thousand. */
    private function manual(string $rate): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => [Currency::USDT->value => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $rate]], 'rounding_step' => 1000]);
    }
}

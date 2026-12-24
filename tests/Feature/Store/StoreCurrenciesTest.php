<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Store\Models\Website;
use App\Modules\Store\Services\CustomerCheckout;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\CustomerExtras;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Tests\HttpTestCase;
use Tests\Support\FakeNowPayments;

/**
 * Prices in a currency on the website: Toman everywhere as ever, and where a price is written exactly in other
 * currencies — a plan's own and its fixed prices, an extras list's or the builder's — the plan, every quote and the order
 * say what it comes to in them after the same discounts (`priced`); a way to pay asked in another currency (NOWPayments'
 * dollars) says its currency and, given the amount, what it would ask (the Toman converted), and a payment of it what
 * its gateway was asked — the exact dollars of an order that has them. Anything priced in a currency with no usable rate
 * is refused in the customer's words, not as a plan off sale or a builder switched off.
 */
final class StoreCurrenciesTest extends HttpTestCase
{
    /** What a customer reads of anything priced in Tether while its rate is not usable. */
    private const PAUSED = 'قیمت این مورد به تتر است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.';

    private FakeNowPayments $now;
    private Website $website;
    private User $ali;
    private Server $server;
    private PaymentMethod $dollars;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-11 16:35:00');
        $this->config(['app.url' => 'https://shop.example']);
        $this->telegram();
        $this->withoutQr();
        $this->now = $this->nowPayments();
        $this->website = $this->website();
        $this->ali = $this->customer(['username' => 'ali']);
        $this->server = $this->sellingServer('Berlin');
        $this->manual(Currency::USD, '100000');
        // Asked at the shop's dollar («نرخ ارز»), no rate of its own.
        $this->dollars = $this->nowPaymentsMethod('NOWPayments', rate: 0);
        $this->bearer($this->customerSession($this->ali));
    }

    public function testAPlanWrittenInDollarsSaysWhatTheReadersPriceComesToInThem(): void
    {
        $plan = $this->dollarPlan();
        $toman = $this->plan(['name' => 'تومانی'], $this->server);
        $this->sale('فروش ویژه', 20);

        $offered = $this->decode($this->get($this->storeApi($this->website, "/plans/{$plan->id}")))['plan'];
        self::assertSame(['500000.00', '400000.00'], [$offered['price'], $offered['offer_price']], 'Toman, as ever');
        self::assertSame(['USD' => '4.00', 'USDT' => '4.08'], $offered['priced'], 'its dollars and its fixed Tether less the same 20%, a Tether cent up');

        $listed = array_column($this->decode($this->get($this->storeApi($this->website, '/plans')))['groups'][0]['plans'], 'priced', 'id');
        self::assertSame([$plan->id => ['USD' => '4.00', 'USDT' => '4.08'], $toman->id => []], $listed, 'the catalogue says the same; a Toman plan none');
    }

    public function testAWayAskedInDollarsSaysItsCurrencyAndWhatItWouldAskForTheAmount(): void
    {
        $methods = fn(string $query): array => array_column($this->decode($this->get($this->storeApi($this->website, "/payment-methods?for=purchase{$query}")))['methods'], null, 'id');
        $wallet = $this->walletMethod();
        $asks = static fn(array $listed): array => array_map(static fn(array $method): array => [$method['currency'], $method['currency_amount']], $listed);

        self::assertSame([$wallet->id => ['IRT', null], $this->dollars->id => ['USD', '1.24']], $asks($methods('&amount=123456')), '123,456 Toman at 100,000: 1.23456 dollars, a cent up');
        self::assertSame(['USD', null], $asks($methods(''))[$this->dollars->id], 'no amount: the currency alone');
        self::assertSame(['USD', null], $asks($methods('&amount=0'))[$this->dollars->id], 'nothing to pay asks nothing');

        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => false]]]);

        self::assertArrayNotHasKey($this->dollars->id, $methods('&amount=123456'), 'the dollar off: not offered');
        self::assertSame(['USD', null], $asks($methods('&amount=0'))[$this->dollars->id], 'a free order still names it, asking nothing — no refusal');
    }

    public function testAPurchaseInDollarsIsQuotedAndAskedItsExactDollarsAfterItsDiscounts(): void
    {
        $plan = $this->dollarPlan();
        $this->sale('فروش ویژه', 20);
        $this->discountCode('MORE', 10);

        $quote = $this->decode($this->postJson($this->storeApi($this->website, '/discount-codes/check'), ['code' => 'more', 'for' => 'purchase', 'plan_id' => $plan->id, 'server_id' => $this->server->id]))['quote'];
        self::assertSame(['360000.00', ['USD' => '3.60', 'USDT' => '3.68']], [$quote['amount'], $quote['priced']], '20% then 10% of what is left: 72% of 5.00 dollars and of 5.10 Tether, a cent up');

        $checkout = $this->checkout($this->placeOrder($this->website, $plan, $this->server, $this->dollars, ['discount_code' => 'more', 'expected_amount' => '360000.00']));
        $payment = Payment::query()->sole();
        self::assertSame(['link', '360000.00', ['USD' => '3.60', 'USDT' => '3.68']], [$checkout['outcome'], $checkout['order']['amount'], $checkout['order']['priced']]);
        self::assertSame(['USD', '3.60'], [$checkout['link']['currency'], $checkout['link']['currency_amount']], 'the page asks its exact dollars');
        self::assertSame(['360000.00', 'USD', '3.60'], [$checkout['order']['payments'][0]['amount'], $checkout['order']['payments'][0]['currency'], $checkout['order']['payments'][0]['currency_amount']], 'the payment its Toman, the dollars beside');
        self::assertSame(['USD', null], [$checkout['order']['payments'][0]['method']['currency'], $checkout['order']['payments'][0]['method']['currency_amount']], 'its way names its currency, nothing asked of it there');
        self::assertEquals(3.6, $this->now->invoices[$this->now->onlyInvoice()]['price_amount'], 'what NOWPayments was asked');
        self::assertSame([Currency::USD, '3.60'], [$payment->currency, $payment->currency_amount]);

        $read = $this->decode($this->get($this->storeApi($this->website, "/orders/{$checkout['order']['id']}")))['order'];
        self::assertSame([['USD' => '3.60', 'USDT' => '3.68'], 'USD', '3.60', $checkout['link']], [$read['priced'], $read['payments'][0]['currency'], $read['payments'][0]['currency_amount'], $read['payments'][0]['link']], 'the order read again says the same');
    }

    public function testATopUpInDollarsIsItsTomanConverted(): void
    {
        $checkout = $this->checkout($this->placeTopUp($this->website, 123456, $this->dollars));

        self::assertSame([[], 'USD', '1.24'], [$checkout['order']['priced'], $checkout['link']['currency'], $checkout['link']['currency_amount']], 'nothing written in dollars: its Toman at the dollar, a cent up');
    }

    public function testARenewalSaysItsFixedDollarPriceBeforeItIsOrderedAndIsAskedThat(): void
    {
        $plan = $this->plan(['name' => 'ثابت', 'price' => '500000.00', 'fixed_prices' => ['USD' => '7.00']], $this->server);
        $service = $this->mirrored($this->subscription($this->ali, $plan, $this->server, 'ali_1'));
        $this->sale('فروش ویژه', 20);

        $preview = $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal")))['renewal'];
        $plans = array_column($this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal-plans")))['plans'], 'priced', 'id');
        $listed = array_column($this->decode($this->get($this->storeApi($this->website, '/payment-methods?for=renewal&amount=400000')))['methods'], 'currency_amount', 'id');
        self::assertSame(['400000.00', ['USD' => '5.60']], [$preview['price'], $preview['priced']], 'its fixed 7.00 dollars less the same 20%, before anything is ordered');
        self::assertSame([$plan->id => ['USD' => '5.60']], $plans, 'the plans to renew on say the same');
        self::assertSame('4.00', $listed[$this->dollars->id], 'the list takes the Toman alone: converted — the mini app shows the preview\'s instead');

        $renewal = $this->checkout($this->send('POST', $this->storeApi($this->website, "/subscriptions/{$service->id}/renewal"), ['method_id' => $this->dollars->id, 'expected_amount' => '400000.00'], ['Idempotency-Key' => 'renew-1']));
        self::assertSame(['USD' => '5.60'], $renewal['order']['priced']);
        self::assertSame(['USD', '5.60'], [$renewal['link']['currency'], $renewal['link']['currency_amount']], 'asked what the preview said');
    }

    public function testAnExtrasListInTetherSaysEachPriceThereAsItsOrderAsksIt(): void
    {
        $this->manual(Currency::USDT, '100000');
        $this->extraDevicesOnSale(['extras_currency' => 'USDT', 'extra_traffic_price' => '0.03', 'extra_traffic_options' => [['quantity' => 10, 'price' => '0.24'], ['quantity' => 50, 'price' => null]], 'extra_time_price' => '0.01', 'extra_time_options' => [], 'extra_devices_price' => '0.30', 'extra_devices_options' => []]);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $this->server), $this->server, 'ali_1', ['expires_at' => now()->addDays(30)]));
        $this->wallet($this->ali, '1000000');
        $extras = fn(): array => $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/extras")))['extras'];

        $plain = $extras();
        self::assertSame([['USDT' => '0.03'], [['USDT' => '0.24'], ['USDT' => '1.50']]], [$plain['traffic']['offer_priced'], array_column($plain['traffic']['options'], 'priced')], 'as written, no discount');
        self::assertSame([['USDT' => '0.01'], []], [$plain['time']['offer_priced'], $plain['devices']['offer_priced']], 'a day as written; devices none — prorated, a payment converts them');
        self::assertSame(['USDT' => '0.21'], $this->extraTraffic($service, 7, 'plain-7')['order']['priced'], 'a typed amount: the unit\'s times it');

        $this->sale('فروش ویژه', 10);

        $sold = $extras()['traffic'];
        self::assertSame([['USDT' => '0.03'], [['USDT' => '0.22'], ['USDT' => '1.35']]], [$sold['offer_priced'], array_column($sold['options'], 'priced')], 'less the same 10%, each a cent up');
        $offered = $this->extraTraffic($service, 10, 'sold-10')['order'];
        self::assertSame(['21600.00', ['USDT' => '0.22']], [$offered['amount'], $offered['priced']], 'an amount offered: asked what it said');
        self::assertSame(['USDT' => '0.19'], $this->extraTraffic($service, 7, 'sold-7')['order']['priced'], 'typed under a discount: 0.21 less 10% rounded once — not 7 × the unit\'s 0.03: the mini app says no figure for it');
    }

    public function testAnExtraAndABuiltServiceInTetherAreQuotedInIt(): void
    {
        $this->manual(Currency::USDT, '100000');
        $this->extrasOnSale(['extras_currency' => 'USDT', 'extra_traffic_price' => '0.03', 'extra_traffic_options' => [], 'extra_time_price' => '0.01', 'extra_time_options' => []]);
        $this->customServicesOn([$this->server], ['custom_currency' => 'USDT', 'custom_traffic_tiers' => [['from' => 1, 'price' => '0.03']], 'custom_days_tiers' => [['from' => 1, 'price' => '0.02']]]);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $this->server), $this->server, 'ali_1'));
        $this->discountCode('MORE', 10);

        $extra = $this->decode($this->postJson($this->storeApi($this->website, '/discount-codes/check'), ['code' => 'MORE', 'for' => 'extra_traffic', 'subscription_id' => $service->id, 'gb' => 10]))['quote'];
        self::assertSame(['30000.00', '27000.00', ['USDT' => '0.27']], [$extra['base'], $extra['amount'], $extra['priced']], '10 GB at 0.03 Tether: 0.30, less the code\'s 10%');

        $built = $this->decode($this->postJson($this->storeApi($this->website, '/custom-services/quote'), ['gb' => 10, 'days' => 30]))['quote'];
        self::assertSame(['90000.00', ['USDT' => '0.90']], [$built['amount'], $built['priced']], '0.30 Tether of GB and 0.60 of days');
    }

    public function testWhatIsPricedInACurrencyWithNoRateIsRefusedInTheCustomersWords(): void
    {
        $this->manual(Currency::USDT, '100000');
        $tether = $this->plan(['name' => 'تتری', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '1.20', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '120000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $this->server);
        $service = $this->mirrored($this->subscription($this->ali, $tether, $this->server, 'ali_1'));
        $test = $this->mirrored($this->subscription($this->ali, $tether, $this->server, 'ali_test', ['is_test' => true]));
        $disabled = $this->mirrored($this->subscription($this->ali, $tether, $this->server, 'ali_off', ['status' => SubscriptionStatus::Disabled]));
        $onToman = $this->mirrored($this->subscription($this->ali, $this->plan(['name' => 'تومانی'], $this->server), $this->server, 'ali_toman'));
        $this->customServicesOn([$this->server], ['custom_currency' => 'USDT', 'custom_traffic_tiers' => [['from' => 1, 'price' => '0.03']], 'custom_days_tiers' => [['from' => 1, 'price' => '0.02']]]);
        $this->discountCode('MORE', 10);
        self::assertSame(200, $this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal"))->getStatusCode(), 'renewed while its rate is usable');

        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false]]]);

        $this->assertRefusedUnder('status', self::PAUSED, $this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal")), message: 'its own plan: why it is not renewed now — not «pick a plan», which it is not offered');
        $this->assertRefusedUnder('plan_id', self::PAUSED, $this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal?plan_id={$tether->id}")), message: 'named');
        $this->assertRefusedUnder('status', self::PAUSED, $this->send('POST', $this->storeApi($this->website, "/subscriptions/{$service->id}/renewal"), ['method_id' => $this->walletMethod()->id], ['Idempotency-Key' => 'renew-1']), message: 'renewed');
        $this->assertRefusedUnder('status', CustomerCheckout::NOT_RENEWABLE, $this->get($this->storeApi($this->website, "/subscriptions/{$test->id}/renewal")), message: 'a test account is never renewed, whatever its plan\'s currency');
        $this->assertRefusedUnder('status', CustomerCheckout::NOT_RENEWABLE, $this->get($this->storeApi($this->website, "/subscriptions/{$disabled->id}/renewal")), message: 'nor one switched off');
        $this->assertRefusedUnder('plan_id', CustomerCheckout::PLAN_NOT_OFFERED, $this->get($this->storeApi($this->website, "/subscriptions/{$onToman->id}/renewal?plan_id={$tether->id}")), message: 'another plan named while plans do not change: its currency is not why');
        $elsewhere = $this->plan(['name' => 'جای دیگر'], $this->sellingServer('Paris'));
        $this->assertRefusedUnder('plan_id', CustomerCheckout::PLAN_NOT_OFFERED, $this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal?plan_id={$elsewhere->id}")), message: 'a plan named not offered to it: not its own plan\'s currency');
        $tether->forceFill(['for_renewal' => false])->save();
        $this->assertRefusedUnder('plan_id', CustomerCheckout::PICK_A_PLAN, $this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/renewal")), message: 'its plan not offered in renewals: the core\'s own words, whatever its currency');
        $tether->forceFill(['for_renewal' => true])->save();
        $this->assertRefusedUnder('server_id', self::PAUSED, $this->placeOrder($this->website, $tether, $this->server, $this->walletMethod()), message: 'bought: refused at its location, as ever');
        $this->assertRefusedUnder('plan_id', self::PAUSED, $this->postJson($this->storeApi($this->website, '/discount-codes/check'), ['code' => 'MORE', 'for' => 'purchase', 'plan_id' => $tether->id]), message: 'a code checked before a location is picked');
        $this->assertRefusedUnder('status', self::PAUSED, $this->postJson($this->storeApi($this->website, '/custom-services/quote'), ['gb' => 10, 'days' => 30]), message: 'the builder: not «switched off»');
        $this->assertRefusedUnder('status', self::PAUSED, $this->postJson($this->storeApi($this->website, '/custom-services/quote'), ['gb' => 10, 'days' => 30, 'server_id' => $this->server->id]));
        $this->assertRefusedUnder('status', self::PAUSED, $this->send('POST', $this->storeApi($this->website, '/custom-services/orders'), ['gb' => 10, 'days' => 30, 'method_id' => $this->walletMethod()->id], ['Idempotency-Key' => 'built-1']));
        self::assertSame(0, Payment::query()->count(), 'nothing ordered');

        $builder = $this->decode($this->get($this->storeApi($this->website, '/custom-services')))['custom_services'];
        self::assertSame([false, self::PAUSED], [$builder['offered'], $builder['paused']], 'the builder says why it is not offered');

        // Switched off, the builder is said to be so, whatever its tiers are written in.
        $this->botSettings('custom_services', ['custom_enabled' => false]);
        $this->assertRefusedUnder('status', 'ساخت سرویس دلخواه الان در دسترس نیست.', $this->postJson($this->storeApi($this->website, '/custom-services/quote'), ['gb' => 10, 'days' => 30]));
        self::assertNull($this->decode($this->get($this->storeApi($this->website, '/custom-services')))['custom_services']['paused'], 'nor any word of its currency');
    }

    public function testExtrasInACurrencyWithNoRateOrPastTheMostSayWhyTheyAreNotOffered(): void
    {
        $this->manual(Currency::USDT, '100000');
        $this->extrasOnSale(['extras_currency' => 'USDT', 'extra_traffic_price' => '0.03', 'extra_traffic_options' => [], 'extra_time_price' => '0.01', 'extra_time_options' => []]);
        $service = $this->mirrored($this->subscription($this->ali, $this->plan([], $this->server), $this->server, 'ali_1', ['expires_at' => now()->addDays(30)]));
        $test = $this->mirrored($this->subscription($this->ali, $this->plan([], $this->server), $this->server, 'ali_test', ['is_test' => true]));
        $extras = fn(Subscription $of): array => $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$of->id}/extras")));

        self::assertNull($extras($service)['paused'], 'sold: no word');

        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false]]]);
        self::assertSame(['extras' => ['traffic' => null, 'time' => null, 'devices' => null], 'paused' => self::PAUSED], $extras($service), 'its rate gone: why');
        self::assertNull($extras($test)['paused'], 'a test account takes none whatever their currency: no word of it');

        $this->extrasOnSale(['extras_currency' => 'USDT', 'extra_traffic_price' => '999', 'extra_traffic_options' => [], 'extra_time_price' => '0.01', 'extra_time_options' => []]);
        $this->manual(Currency::USDT, '200000');
        $past = $this->decode($this->get($this->storeApi($this->website, "/subscriptions/{$service->id}/extras")));
        self::assertSame([null, CustomerExtras::TOO_MUCH], [$past['extras']['traffic'], $past['paused']], '999 Tether at 200,000: past the most');
        self::assertNotNull($past['extras']['time'], 'what still sells is offered beside it');
    }

    /**
     * `$gb` GB of extra traffic for `$service` from the wallet, under the Idempotency-Key `$key`: the checkout's answer.
     *
     * @return array<string, mixed>
     */
    private function extraTraffic(Subscription $service, int $gb, string $key): array
    {
        return $this->checkout($this->send('POST', $this->storeApi($this->website, "/subscriptions/{$service->id}/extra-traffic"), ['gb' => $gb, 'method_id' => $this->walletMethod()->id], ['Idempotency-Key' => $key]));
    }

    /** A plan written in dollars: 5.00 (500,000 Toman at the shop's 100,000), and 5.10 Tether fixed. */
    private function dollarPlan(): Plan
    {
        return $this->plan([
            'name' => 'دلاری',
            'price_currency' => Currency::USD,
            'base_prices' => ['price' => '5.00', 'first_purchase_price' => null, 'agent_price' => null],
            'fixed_prices' => ['USDT' => '5.10'],
            'price' => '500000.00',
            'priced_rate' => '100000',
            'priced_step' => 1000,
        ], $this->server);
    }

    /** `$currency` switched on in «نرخ ارز» at the owner's manual rate, Toman prices rounded up to the thousand. */
    private function manual(Currency $currency, string $rate): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => [$currency->value => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $rate]], 'rounding_step' => 1000]);
    }

    /**
     * A checkout's answer, which must be a 200.
     *
     * @return array<string, mixed>
     */
    private function checkout(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['checkout'];
    }
}

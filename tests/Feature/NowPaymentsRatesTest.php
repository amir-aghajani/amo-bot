<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Http\Urls;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\DTO\DiscountLine;
use App\Modules\Discounts\Enums\DiscountSource;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\Enums\CheckoutOutcome;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\GatewayRegistry;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\OnlineInvoices;
use App\Modules\Payments\Services\OnlinePayments;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Exceptions\CurrencyUnavailableException;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\HttpTestCase;
use Tests\Support\FakeNowPayments;
use Tests\Support\FakeRates;

/**
 * A payment method asked in another currency than Toman — NOWPayments' dollars —: offered while it can ask in it (a rate
 * of its own, from before the shop had rates, or the shop's dollar usable in «نرخ ارز»), asking each order its exact
 * dollar price where it has one (beating the method's own rate), else its Toman at the method's own rate or the shop's
 * payment rate (its pricing rate without the markup), a cent rounded up — a Tether price, a top-up, an agent's traffic
 * converted —; the dollars and the rate (an exact price's: what it was worth at) kept on the payment beside its amount,
 * which stays the order's Toman; an answer for fewer dollars still held.
 */
final class NowPaymentsRatesTest extends HttpTestCase
{
    private User $customer;
    private FakeNowPayments $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->withoutQr();
        $this->now = $this->nowPayments();
        $this->customer = $this->customer();
    }

    public function testWithoutARateOfItsOwnItIsOfferedOnlyWhileTheShopsDollarIsUsable(): void
    {
        $methods = $this->service(PaymentMethods::class);
        $own = $this->nowPaymentsMethod('NOWPayments', rate: 100_000);
        $shops = $this->nowPaymentsMethod('NOWPayments (rates)', rate: 0);
        $wallet = $this->walletMethod();
        $offered = fn(): array => array_map(static fn(PaymentMethod $method): int => $method->id, $methods->forOrder(OrderType::Purchase, '50000.00', $this->customer));

        // The dollar off in «نرخ ارز» (as on every shop the upgrade finds): its own rate still asks, as before.
        self::assertEqualsCanonicalizing([$own->id, $wallet->id], array_intersect($offered(), [$own->id, $shops->id, $wallet->id]));
        self::assertNull($methods->payable($shops->id, OrderType::Purchase, '50000.00', $this->customer), 'not payable either');
        self::assertNull($methods->payable($shops->id, OrderType::Purchase, null, $this->customer), 'nor for any amount');
        self::assertNotNull($methods->payable($shops->id, OrderType::Purchase, '0', $this->customer), 'a free order: the wallet settles it whatever was picked');
        self::assertContains($shops->id, array_map(static fn(PaymentMethod $method): int => $method->id, $methods->forOrder(OrderType::Purchase, '0', $this->customer)), 'listed for it too, as allow() takes it');
        try {
            $methods->allow($shops, OrderType::Purchase, '50000.00', $this->customer);
            self::fail('A method with no dollar rate was allowed.');
        } catch (MethodUnavailableException $e) {
            self::assertSame('«NOWPayments (rates)» به دلار آمریکا پرداخت می‌شود و نرخ آن فعلا در دسترس نیست؛ روش دیگری انتخاب کنید.', $e->getMessage());
        }
        $methods->allow($shops, OrderType::Purchase, '0.00', $this->customer);
        $this->expectRefusal(fn() => $methods->asksFor($shops, '50000.00'), 'what it would ask is no dollars');
        $this->expectRefusal(fn() => $methods->asksFor($shops, '50000.00', ['USD' => '0.50']), 'not even a price written in dollars: the method is not offered');
        self::assertSame('0.50', $methods->asksFor($own, '50000.00', ['USD' => '0.50'])?->amount, 'its own rate asks: exact dollars too');

        // Should the dollar go at the moment it is paid, the payment is refused as the method is, nothing written.
        $order = $this->service(OrderService::class)->openTopUp($this->customer, 50_000);
        try {
            $this->service(PaymentService::class)->createForOrder($order, $shops);
            self::fail('A payment was made with no dollar rate.');
        } catch (MethodUnavailableException $e) {
            self::assertStringContainsString('به دلار آمریکا پرداخت می‌شود', $e->getMessage());
        }
        self::assertSame(0, $order->payments()->count());

        // The dollar on, at 95,000 Toman.
        $this->dollar('95000');
        self::assertEqualsCanonicalizing([$own->id, $shops->id, $wallet->id], array_intersect($offered(), [$own->id, $shops->id, $wallet->id]));
        $methods->allow($shops, OrderType::Purchase, '50000.00', $this->customer);
        self::assertNull($methods->asksFor($wallet, '50000.00', ['USD' => '1.00']), 'the wallet asks Toman: nothing beside them');

        // Off again: hidden again.
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => false]]]);
        self::assertNotContains($shops->id, $offered());
    }

    public function testWhatAMethodAsksIsTheExactDollarsElseTheTomanAtItsRateACentRoundedUp(): void
    {
        $methods = $this->service(PaymentMethods::class);
        $own = $this->nowPaymentsMethod('NOWPayments', rate: 100_000);
        $shops = $this->nowPaymentsMethod('NOWPayments (rates)', rate: 0);
        $this->dollar('95000');

        $asked = $methods->asksFor($shops, '50000.00');
        self::assertSame([Currency::USD, '0.53', '95000'], [$asked?->currency, $asked?->amount, $asked?->rate], '0.5263… up to the cent, at the shop\'s rate');
        $asked = $methods->asksFor($own, '50000.00');
        self::assertSame(['0.50', '100000'], [$asked?->amount, $asked?->rate], 'at its own rate, which beats the shop\'s');

        // A price written in dollars is asked as written — at any rate, the method's own too —, the rate beside it what
        // its dollars are worth.
        foreach ([[$own, '100000'], [$shops, '95000']] as [$method, $worth]) {
            $asked = $methods->asksFor($method, '500000.00', ['USD' => '4.75', 'USDT' => '4.80']);
            self::assertSame(['4.75', $worth], [$asked?->amount, $asked?->rate], "{$method->label}: exact, worth its dollars at its rate");
        }
        // A Tether price is no dollars: converted.
        $asked = $methods->asksFor($shops, '500000.00', ['USDT' => '5.10']);
        self::assertSame(['5.27', '95000'], [$asked?->amount, $asked?->rate], '500,000 ÷ 95,000 = 5.263… up');
    }

    public function testTheOwnersMarkupNeverLowersWhatAPaymentAsks(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11 16:35:00', 'UTC'));
        $this->outgoingFake(FakeRates::class);
        $method = $this->nowPaymentsMethod('NOWPayments', rate: 0);
        $updater = $this->service(RateUpdater::class);
        $updater->configure(['sources' => ['tgju' => ['base_url' => FakeRates::TGJU]], 'currencies' => ['USD' => ['enabled' => true, 'sources' => ['sarfe', 'tgju']]]]);
        $updater->run();
        $updater->configure(['currencies' => ['USD' => ['markup' => '5']]]);

        // 1,000,000 Toman at 290,600: 3.441… up to 3.45 — never 3.28 at the 305,130 the markup prices dollar prices at.
        $asked = $this->service(PaymentMethods::class)->asksFor($method, '1000000.00');
        self::assertSame(['3.45', '290600'], [$asked?->amount, $asked?->rate]);
        $asked = $this->service(PaymentMethods::class)->asksFor($method, '1000000.00', ['USD' => '3.10']);
        self::assertSame(['3.10', '290600'], [$asked?->amount, $asked?->rate], 'an exact price is worth its dollars at the same rate');
    }

    public function testANeverOpenedPaymentAsksAgainWhatItsMethodAsksNow(): void
    {
        $method = $this->nowPaymentsMethod('NOWPayments', rate: 0);
        $this->dollar('95000');
        $order = $this->service(OrderService::class)->openTopUp($this->customer, 123_456);
        // A payment made at an older rate whose page was never opened (its process stopped short of the gateway).
        $kept = Payment::query()->create(['order_id' => $order->id, 'payment_method_id' => $method->id, 'status' => PaymentStatus::Pending, 'amount' => '123456.00', 'currency' => Currency::USD, 'currency_amount' => '1.00', 'currency_rate' => '112233', 'worth' => '112233.00']);

        $payment = $this->topUp('123456', $method)->payment()->refresh();

        self::assertSame($kept->id, $payment->id, 'the same payment');
        self::assertSame(['1.30', '95000', '123456.00'], [$payment->currency_amount, $payment->currency_rate, $payment->getAttribute('worth')], 'asked what its method asks now, worth its Toman');
        self::assertSame(1.3, $this->now->invoices[$this->now->onlyInvoice()]['price_amount']);

        // Once opened, a page keeps what it asked whatever the rate does.
        $this->dollar('120000');
        self::assertSame([$payment->id, '1.30'], [$this->topUp('123456', $method)->payment()->id, $payment->refresh()->currency_amount]);
    }

    public function testAPageKeepsWhatItAsksWhicheverOpenerKeptIt(): void
    {
        $method = $this->nowPaymentsMethod('NOWPayments', rate: 0);
        $this->dollar('95000');
        $order = $this->service(OrderService::class)->openTopUp($this->customer, 123_456);
        $payment = Payment::query()->create(['order_id' => $order->id, 'payment_method_id' => $method->id, 'status' => PaymentStatus::Pending, 'amount' => '123456.00', 'currency' => Currency::USD, 'currency_amount' => '1.20', 'currency_rate' => '95000', 'worth' => '114000.00']);
        // Another tap at the same moment asked again at another rate while this one was at the gateway.
        Payment::query()->whereKey($payment->id)->update(['currency_amount' => '1.03', 'currency_rate' => '120000', 'worth' => '123456.00']);

        $gateway = $this->service(GatewayRegistry::class)->forMethod($method);
        self::assertInstanceOf(OnlineGateway::class, $gateway);
        $this->service(OnlineInvoices::class)->open($payment->load('order.user', 'method'), $gateway);

        $payment->refresh();
        self::assertSame(['1.20', '95000', '114000.00', '1.20'], [$payment->currency_amount, $payment->currency_rate, $payment->getAttribute('worth'), $payment->invoice['usd'] ?? null], 'the page this opener kept, what it asks and its worth');
    }

    public function testACheckoutAsksTheShopsRateAndKeepsTheDollarsBesideTheOrdersToman(): void
    {
        $method = $this->nowPaymentsMethod('NOWPayments', rate: 0);
        $this->dollar('95000');

        $payment = $this->topUp('123456', $method)->payment()->refresh();

        $id = $this->now->onlyInvoice();
        self::assertSame(1.3, $this->now->invoices[$id]['price_amount'], '123,456 ÷ 95,000 = 1.2995… up to 1.30');
        self::assertSame(['usd' => '1.30', 'rate' => '95000'], array_intersect_key($payment->invoice ?? [], ['usd' => 1, 'rate' => 1]));
        self::assertSame(['123456.00', Currency::USD, '1.30', '95000'], [$payment->amount, $payment->currency, $payment->currency_amount, $payment->currency_rate], 'the amount the order\'s Toman, the dollars beside it');

        // The rate moves while its page is open: the page shown again asks what it asked.
        $this->dollar('120000');
        $again = $this->topUp('123456', $method)->payment();
        self::assertSame([$payment->id, '1.30'], [$again->id, $again->refresh()->currency_amount]);

        // Paid: the wallet gets the order's Toman, never dollars turned back at another rate.
        $paid = $this->now->pick($id);
        $this->now->finish($paid);
        self::assertSame(200, $this->webhook($this->now->ipn($paid))->getStatusCode());
        self::assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        self::assertSame('123456.00', $this->customer->balance());
    }

    public function testAnOrderPricedInDollarsIsAskedItsExactDollarsAfterItsDiscounts(): void
    {
        // Its own rate would make 400,000 Toman 4.45 dollars.
        $method = $this->nowPaymentsMethod('NOWPayments', rate: 90_000);
        $this->dollar('95000');
        [$server, $plan] = $this->planOnServer();
        $sale = new DiscountLine(DiscountSource::Sale, 'فروش ویژه ۲۰٪', '100000.00', 20);
        $quote = new Quote('500000.00', OrderPricing::Regular, $sale, exact: ['USD' => '5.00', 'USDT' => '5.10']);

        $result = $this->purchase($method, $server, $plan, $quote);

        $payment = $result->payment()->refresh();
        $order = $payment->order;
        self::assertSame(['400000.00', ['USD' => '4.00', 'USDT' => '4.08']], [$order->amount, $order->pricedIn()], 'the order keeps its dollars less the same 20%');
        self::assertEquals(4, $this->now->invoices[$this->now->onlyInvoice()]['price_amount'], 'asked exactly, its own rate never used');
        self::assertSame(['400000.00', Currency::USD, '4.00', '90000'], [$payment->amount, $payment->currency, $payment->currency_amount, $payment->currency_rate], 'the rate its dollars are worth at: the method\'s own');
        self::assertSame(['usd' => '4.00', 'rate' => '90000'], array_intersect_key($payment->invoice ?? [], ['usd' => 1, 'rate' => 1]));
        self::assertSame('360000.00', $payment->worth(), '4.00 dollars at 90,000: what it brings back, never the order\'s 400,000');

        // NOWPayments answering for fewer dollars than that is held, as ever.
        $id = $this->now->pick($this->now->onlyInvoice());
        $this->now->payments[$id]['price_amount'] = 3.99;
        $this->now->finish($id);
        self::assertSame(200, $this->webhook($this->now->ipn($id))->getStatusCode());
        self::assertTrue(OnlinePayments::isHeld($payment->refresh()), 'fewer dollars than its exact price: held for support');
        self::assertSame(PaymentStatus::Pending, $payment->status);
    }

    public function testAnAgentsTrafficIsConvertedAndALatePaymentCreditsItsToman(): void
    {
        $method = $this->nowPaymentsMethod('NOWPayments', rate: 0);
        $this->dollar('95000');

        // 10 GB at 3,000 Toman: 30,000 ÷ 95,000 = 0.3157… up to 0.32.
        $traffic = $this->service(OrderService::class)->openTraffic($this->agent(overrides: ['telegram_id' => 5555, 'username' => 'agent']), 10);
        $asked = $this->service(PaymentMethods::class)->asks($method, $traffic);
        self::assertSame(['30000.00', [], '0.32', '95000'], [$traffic->amount, $traffic->pricedIn(), $asked?->amount, $asked?->rate]);

        // Paid after its order closed: the wallet gets the payment's Toman, never its dollars turned back.
        $payment = $this->topUp('80000', $method)->payment()->refresh();
        self::assertSame(['80000.00', '0.85'], [$payment->amount, $payment->currency_amount]);
        $this->service(OrderService::class)->cancel($payment->order, 'لغو');
        $paid = $this->now->pick($this->now->onlyInvoice());
        $this->now->finish($paid);
        self::assertSame(200, $this->webhook($this->now->ipn($paid))->getStatusCode());
        self::assertTrue($payment->refresh()->wentToWallet());
        self::assertSame('80000.00', $this->customer->balance());
    }

    public function testATetherPriceOrAFreeOrderAsksNoDollarsOfItsOwn(): void
    {
        $method = $this->nowPaymentsMethod('NOWPayments', rate: 0);
        $this->dollar('95000');
        [$server, $plan] = $this->planOnServer();

        $tether = $this->purchase($method, $server, $plan, new Quote('500000.00', OrderPricing::Regular, exact: ['USDT' => '5.10']))->payment()->refresh();
        self::assertSame([Currency::USD, '5.27', '95000'], [$tether->currency, $tether->currency_amount, $tether->currency_rate], 'converted: a Tether price is no dollars');

        $free = new Quote('500000.00', OrderPricing::Regular, new DiscountLine(DiscountSource::Personal, 'تخفیف شما', '500000.00', 100), exact: ['USD' => '5.00']);
        $result = $this->purchase($method, $server, $plan, $free, '0.00');
        $order = Order::query()->latest('id')->firstOrFail();
        self::assertSame(['0.00', []], [$order->amount, $order->pricedIn()], 'nothing to pay: no dollars kept');
        $paid = $order->payments()->firstOrFail();
        self::assertTrue($paid->method->isWallet(), 'the wallet settles it, whatever was picked');
        self::assertNull($paid->currency);
        self::assertNotSame(CheckoutOutcome::Link, $result->outcome);
    }

    public function testACardOrTheWalletKeepsNoCurrency(): void
    {
        $this->dollar('95000');
        $this->wallet($this->customer, '100000');
        [$server, $plan] = $this->planOnServer();

        $this->purchase($this->walletMethod(), $server, $plan, new Quote('50000.00', OrderPricing::Regular, exact: ['USD' => '0.55']));
        $payment = Payment::query()->latest('id')->firstOrFail();
        self::assertSame(['50000.00', null, null, null], [$payment->amount, $payment->currency, $payment->currency_amount, $payment->currency_rate]);
        self::assertSame(['USD' => '0.55'], $payment->order->pricedIn(), 'the order keeps its dollars all the same');

        $card = $this->purchase($this->cardMethod(), $server, $plan, new Quote('60000.00', OrderPricing::Regular, exact: ['USD' => '0.66']))->payment()->refresh();
        self::assertSame(['60000.00', null, null, null], [$card->amount, $card->currency, $card->currency_amount, $card->currency_rate], 'a card transfer: Toman alone');
    }

    /** The dollar switched on in «نرخ ارز» at the owner's manual rate. */
    private function dollar(string $rate): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $rate]]]);
    }

    /** @return array{Server, Plan} */
    private function planOnServer(): array
    {
        $server = $this->sellingServer('Berlin');

        return [$server, $this->plan(['price' => '500000.00'], $server)];
    }

    private function topUp(string $amount, PaymentMethod $method): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method, OrderType::WalletTopUp, $amount, fn(?OrderKey $key): Order => $orders->openTopUp($this->customer, (int) $amount, $key));
    }

    private function purchase(PaymentMethod $method, Server $server, Plan $plan, Quote $quote, ?string $price = null): CheckoutResult
    {
        $orders = $this->service(OrderService::class);

        return $this->service(Checkout::class)->pay($this->customer, $method, OrderType::Purchase, $price ?? $quote->amount(), fn(?OrderKey $key): Order => $orders->openPurchase($this->customer, $plan, $server, $key, $quote));
    }

    /**
     * NOWPayments' notice as it posts it, its raw body as signed, to the shop's address for its driver.
     *
     * @param array{body: string, headers: array<string, string>} $notice
     */
    private function webhook(array $notice): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost' . str_replace('{driver:[a-z0-9]+}', 'nowpayments', Urls::PAYMENT_WEBHOOK))
            ->withBody((new StreamFactory())->createStream($notice['body']));
        foreach ($notice['headers'] as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->app()->http()->handle($request);
    }

    /** @param \Closure(): mixed $call */
    private function expectRefusal(\Closure $call, string $why): void
    {
        try {
            $call();
            self::fail($why);
        } catch (CurrencyUnavailableException $e) {
            self::assertSame(Currency::USD, $e->state->currency, $why);
        }
    }
}

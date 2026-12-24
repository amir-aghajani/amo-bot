<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Http\Urls;
use App\Modules\Admin\Services\DashboardStats;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Payments\DTO\CheckoutResult;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\Checkout;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Referrals\Models\ReferralCommission;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Models\Cashback as CashbackRow;
use App\Modules\Rewards\Services\Cashback;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Services\CustomerRenewal;
use App\Modules\Subscriptions\Services\RefundQuotes;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\HttpTestCase;
use Tests\Support\FakeNowPayments;
use Tests\Support\GiftRows;

/**
 * A payment asked in another currency is worth what it was asked at the rate kept beside it (Payment::worth()): money it
 * brings back — a late payment credited to the wallet, a renewal not delivered, a refund — and what it earns — cashback,
 * a referrer's commission — never count more than that, nor more than its Toman. An exact dollar price is worth its
 * dollars at the method's own rate or the shop's, whatever Toman the order came to.
 */
final class ForeignPaymentWorthTest extends HttpTestCase
{
    use GiftRows;

    private User $customer;
    private FakeNowPayments $now;
    private PaymentMethod $method;
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['app.url' => 'https://shop.example', 'telegram.username' => 'amo_shop_bot']);
        $this->telegram();
        $this->withoutQr();
        $this->now = $this->nowPayments();
        $this->customer = $this->customer();
        $this->method = $this->nowPaymentsMethod('NOWPayments', rate: 0);
        $this->server = $this->sellingServer('Berlin');
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']]]);
    }

    /** 500,000 Toman with a fixed price of 3.00 dollars, paid from the wallet while its dollar page was open. */
    public function testADollarPaymentLandingLateCreditsWhatItsDollarsWereWorth(): void
    {
        $plan = $this->plan(['price' => '500000.00', 'fixed_prices' => ['USD' => '3.00']], $this->server);
        $this->wallet($this->customer, '500000');

        $payment = $this->checkout($this->method, $plan)->payment()->refresh();
        self::assertSame(['500000.00', '3.00', '100000', '300000.00'], [$payment->amount, $payment->currency_amount, $payment->currency_rate, $payment->getAttribute('worth')], 'exact, and the rate its dollars were worth at and their worth kept beside');
        $this->checkout($this->walletMethod(), $plan);
        self::assertSame([OrderStatus::Fulfilled, '0.00'], [$payment->order->refresh()->status, $this->customer->balance()]);

        $this->paidOnNowPayments();

        self::assertTrue($payment->refresh()->wentToWallet());
        self::assertSame('300000.00', $payment->worth());
        self::assertSame('300000.00', $this->customer->balance(), 'its 3.00 dollars at 100,000: never the order\'s 500,000');
    }

    public function testAPaymentKeepsItsWorthFromTheMomentItIsMade(): void
    {
        $plan = $this->plan(['price' => '500000.00', 'fixed_prices' => ['USD' => '3.00']], $this->server);
        // NOWPayments out of reach: the payment is made, and fails before any page is opened.
        $this->now->down();

        $this->checkout($this->method, $plan);

        $payment = Payment::query()->latest('id')->firstOrFail();
        self::assertSame([PaymentStatus::Failed, null], [$payment->status, $payment->link]);
        self::assertSame(['3.00', '100000', '300000.00'], [$payment->currency_amount, $payment->currency_rate, $payment->getAttribute('worth')]);
    }

    public function testARefundGivesBackWhatTheDollarsWereWorthLessTheCashbackEarnedOnThat(): void
    {
        $this->cashbackOn();
        $this->cashbackRule(10);
        $plan = $this->plan(['price' => '500000.00', 'fixed_prices' => ['USD' => '3.00']], $this->server);

        $payment = $this->checkout($this->method, $plan)->payment();
        $this->paidOnNowPayments();
        self::assertSame(OrderStatus::Fulfilled, $payment->order->refresh()->status);
        self::assertSame(['30000.00', '30000.00'], [CashbackRow::query()->where('order_id', $payment->order_id)->value('amount'), $this->customer->balance()], 'cashback on the 300,000 its dollars were worth');

        self::assertTrue($this->service(PaymentService::class)->refund($payment->refresh(), 'root', null));
        self::assertSame('300000.00', $this->customer->balance(), 'its worth back — 270,000, the cashback earned on it kept back —, never the order\'s 500,000');
    }

    /** An offer may promise as much as the order's Toman: what is given never passes what its dollars were worth. */
    public function testAWalletGiftIsNoMoreThanTheDollarsWereWorthAndItsRefundGivesTheRest(): void
    {
        $this->giftOfferRow('هدیه', [['kind' => GiftKind::Wallet, 'amount' => '400000']]);
        $plan = $this->plan(['price' => '500000.00', 'fixed_prices' => ['USD' => '3.00']], $this->server);

        $payment = $this->checkout($this->method, $plan)->payment();
        $this->paidOnNowPayments();
        self::assertSame([OrderStatus::Fulfilled, '300000.00'], [$payment->order->refresh()->status, $this->customer->balance()]);

        self::assertTrue($this->service(PaymentService::class)->refund($payment->refresh(), 'root', null));
        self::assertSame('300000.00', $this->customer->balance(), 'the gift was all of it: nothing more to give, and never less than nothing');
    }

    public function testCashbackInAnAgentsShopIsOnWhatItsDollarsWereWorthWhicheverShopAsks(): void
    {
        $bot = $this->agentBot($this->agent(overrides: ['telegram_id' => 5555, 'username' => 'agent']));
        $order = CurrentBot::run($bot, function (): Order {
            $this->cashbackOn();
            $this->cashbackRule(10);
            $customer = $this->customer(['telegram_id' => 6006, 'username' => 'sara']);
            $order = Order::query()->create(['user_id' => $customer->id, 'type' => OrderType::Purchase, 'status' => OrderStatus::Fulfilled, 'amount' => '500000.00']);
            Payment::query()->create(['order_id' => $order->id, 'payment_method_id' => $this->nowPaymentsMethod()->id, 'status' => PaymentStatus::Paid, 'paid_at' => now(), 'amount' => '500000.00', 'currency' => Currency::USD, 'currency_amount' => '3.00', 'currency_rate' => '100000']);

            return $order;
        });

        // Earned from the main shop's process, as a delivery may run: the order's payment read in its own shop.
        self::assertSame('30000.00', $this->service(Cashback::class)->earn($order)?->amount);
    }

    public function testAReferrersCommissionIsOnWhatTheDollarsWereWorth(): void
    {
        $this->referralProgram(rate: 10);
        $referrer = $this->customer(['telegram_id' => 7004, 'username' => 'nima']);
        $this->customer->forceFill(['referred_by' => $referrer->id])->save();
        $plan = $this->plan(['price' => '500000.00', 'fixed_prices' => ['USD' => '3.00']], $this->server);

        $this->checkout($this->method, $plan);
        $this->paidOnNowPayments();

        self::assertSame(['30000.00', '30000.00'], [ReferralCommission::query()->value('commission'), $referrer->refresh()->balance()], '10% of 300,000');
    }

    public function testARenewalNotDeliveredCreditsWhatItsDollarsWereWorth(): void
    {
        $month = $this->plan(['name' => 'یک‌ماهه', 'price' => '120000.00'], $this->server);
        $half = $this->plan(['name' => 'پانزده‌روزه', 'price' => '60000.00', 'duration_hours' => 360, 'traffic_gb' => 15, 'fixed_prices' => ['USD' => '0.40']], $this->server);
        $service = $this->mirrored($this->subscription($this->customer, $month, $this->server, 'ali_1'));
        $orders = $this->service(OrderService::class);
        // Its dollar page opened while nothing was ahead; then a renewal paid from the wallet goes ahead of it.
        $late = $orders->openRenewal($this->customer, $service, $half, RenewalMethod::Extend);
        self::assertSame(['USD' => '0.40'], $late->refresh()->pricedIn());
        $this->service(PaymentService::class)->createForOrder($late, $this->method);
        $this->service(WalletService::class)->credit($this->customer, $month->price, 'test');
        $ahead = $orders->openRenewal($this->customer, $service, $month, RenewalMethod::Extend, replacesSeen: CustomerRenewal::ahead($service)->modelKeys());
        $this->service(PaymentService::class)->createForOrder($ahead, $this->walletMethod());
        self::assertSame([OrderStatus::Fulfilled, '0.00'], [$ahead->refresh()->status, $this->customer->balance()]);

        $this->paidOnNowPayments();

        self::assertSame(OrderStatus::Cancelled, $late->refresh()->status, 'not delivered');
        self::assertSame('40000.00', $this->customer->balance(), 'its 0.40 dollars at 100,000: never the order\'s 60,000');
    }

    public function testAPaymentIsWorthItsTomanUnlessItsSumElsewhereIsWorthLess(): void
    {
        $payment = static fn(array $columns): Payment => (new Payment())->forceFill($columns + ['amount' => '500000.00']);

        self::assertSame('500000.00', $payment([])->worth(), 'Toman: its amount');
        self::assertSame('300000.00', $payment(['currency' => Currency::USD, 'currency_amount' => '3.00', 'currency_rate' => '100000'])->worth());
        self::assertSame('500000.00', $payment(['currency' => Currency::USD, 'currency_amount' => '5.01', 'currency_rate' => '100000'])->worth(), 'converted and rounded up: never more than its Toman');
        self::assertSame('303703.00', $payment(['currency' => Currency::USD, 'currency_amount' => '3.00', 'currency_rate' => '101234.567'])->worth(), 'rounded down to whole Toman');
        self::assertSame('500000.00', $payment(['currency' => Currency::USD, 'currency_amount' => '3.00'])->worth(), 'kept without a rate: its amount');
        self::assertSame('500000.00', $payment(['currency' => Currency::USD, 'currency_amount' => '3e2', 'currency_rate' => '100000'])->worth(), 'no such sum: its amount');
        self::assertSame('250000.00', $payment(['currency' => Currency::USD, 'currency_amount' => '3.00', 'currency_rate' => '100000', 'worth' => '250000.00'])->worth(), 'kept: what is kept');
        self::assertSame('500000.00', $payment(['worth' => '600000.00'])->worth(), 'never above its amount');
    }

    public function testADeletesRefundIsNoMoreThanWhatTheDollarsWereWorth(): void
    {
        $plan = $this->plan(['price' => '500000.00'], $this->server);
        $service = $this->mirrored($this->subscription($this->customer, $plan, $this->server, 'ali_1'));
        $sold = static fn(string $amount) => [
            'status' => OrderStatus::Fulfilled, 'subscription_id' => $service->id, 'amount' => $amount, 'fulfilled_at' => now(),
            'delivered_bytes' => $plan->trafficBytes(), 'delivered_hours' => $plan->duration_hours,
        ];
        $order = $this->purchaseOrder($this->customer, $plan, $this->server, $sold('500000.00'));
        Payment::query()->create(['order_id' => $order->id, 'payment_method_id' => $this->method->id, 'status' => PaymentStatus::Paid, 'paid_at' => now(), 'amount' => '500000.00', 'currency' => Currency::USD, 'currency_amount' => '3.00', 'currency_rate' => '100000', 'worth' => '300000.00']);

        $quote = $this->service(RefundQuotes::class)->quote($service->refresh())->toArray();

        self::assertSame(['300000.00', '300000.00'], [$quote['paid'], $quote['amount']], 'unused: what its 3.00 dollars were worth, never the order\'s 500,000');
    }

    public function testTheShopsTakingsCountWhatPaymentsWereWorth(): void
    {
        $this->loginAsAdmin();
        $orders = $this->service(OrderService::class);
        $dollars = $orders->openTopUp($this->customer, 500_000);
        Payment::query()->create(['order_id' => $dollars->id, 'payment_method_id' => $this->method->id, 'status' => PaymentStatus::Paid, 'paid_at' => now(), 'amount' => '500000.00', 'currency' => Currency::USD, 'currency_amount' => '3.00', 'currency_rate' => '100000', 'worth' => '300000.00']);
        $card = $orders->openTopUp($this->customer, 100_000);
        Payment::query()->create(['order_id' => $card->id, 'payment_method_id' => $this->cardMethod()->id, 'status' => PaymentStatus::Paid, 'paid_at' => now(), 'amount' => '100000.00']);

        $summary = $this->service(DashboardStats::class)->summary(7);
        self::assertSame('400000.00', $summary['kpis']['revenue']['value'], '«درآمد»: the dollars at what they were worth, the card\'s Toman');
        self::assertSame('400000.00', array_reduce($summary['series'], static fn(string $sum, array $day): string => Money::add($sum, $day['revenue']), '0'), 'the chart too');

        $meta = $this->decode($this->get('/api/admin/payments'))['meta'];
        self::assertSame([2, '400000.00'], [$meta['paid'], $meta['paid_amount']], 'the payments screen\'s total');
    }

    /**
     * Opens a checkout of `$plan` with `$method` at the customer's price.
     */
    private function checkout(PaymentMethod $method, Plan $plan): CheckoutResult
    {
        $orders = $this->service(OrderService::class);
        $quote = $this->service(Pricing::class)->purchase($this->customer, $plan, $this->server);
        $customer = $this->customer;
        $server = $this->server;

        return $this->service(Checkout::class)->pay($customer, $method, OrderType::Purchase, $quote->amount(), static fn(?OrderKey $key): Order => $orders->openPurchase($customer, $plan, $server, $key, $quote));
    }

    /** The customer pays the latest invoice on NOWPayments' page in full, and its signed notice comes. */
    private function paidOnNowPayments(): void
    {
        $invoices = array_keys($this->now->invoices);
        $paid = $this->now->pick((string) end($invoices));
        $this->now->finish($paid);
        self::assertSame(200, $this->webhook($this->now->ipn($paid))->getStatusCode());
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
}

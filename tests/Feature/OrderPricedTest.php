<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Discounts\DTO\DiscountLine;
use App\Modules\Discounts\Enums\DiscountSource;
use App\Modules\Orders\DTO\OrderKey;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rates\Enums\Currency;
use Tests\HttpTestCase;

/**
 * An order made at a price written exactly in other currencies keeps what they came to after its discounts
 * (`orders.priced`); picking a way to pay again finds the open order only at the same Toman and the same amounts in
 * them — an order whose dollars moved is another —, while a request made again with its key is answered by its order
 * whatever its price. The admin's orders and payments screens show them.
 */
final class OrderPricedTest extends HttpTestCase
{
    public function testAnOpenOrderIsFoundAgainOnlyAtTheSameAmountsInCurrencies(): void
    {
        $server = $this->sellingServer('Berlin');
        $plan = $this->plan(['price' => '500000.00'], $server);
        $ali = $this->customer();
        $orders = $this->service(OrderService::class);
        $dollars = static fn(string $usd): Quote => new Quote('500000.00', OrderPricing::Regular, exact: ['USD' => $usd, 'USDT' => '5.10']);

        $first = $orders->openPurchase($ali, $plan, $server, quote: $dollars('5.00'));
        self::assertSame(['USD' => '5.00', 'USDT' => '5.10'], $first->refresh()->pricedIn());
        self::assertSame('{"USD":"5.00","USDT":"5.10"}', $first->priced, 'kept in the codes\' order');
        self::assertSame($first->id, $orders->openPurchase($ali, $plan, $server, quote: $dollars('5.00'))->id, 'picked again: the same order');

        $moved = $orders->openPurchase($ali, $plan, $server, quote: $dollars('6.00'));
        self::assertNotSame($first->id, $moved->id, 'its dollars moved, its Toman the same: another price, another order');
        $toman = $orders->openPurchase($ali, $plan, $server, quote: new Quote('500000.00', OrderPricing::Regular));
        self::assertNotContains($toman->id, [$first->id, $moved->id], 'in Toman alone: another');
        self::assertNull($toman->refresh()->priced);
        self::assertSame($toman->id, $orders->openPurchase($ali, $plan, $server, quote: new Quote('500000.00', OrderPricing::Regular))->id, 'none matches none');

        // A request made again with its key is its order, whatever its price now.
        $key = new OrderKey('buy-once', $this->walletMethod()->id);
        $keyed = $orders->openPurchase($ali, $plan, $server, $key, $dollars('7.00'));
        self::assertSame($keyed->id, $orders->openPurchase($ali, $plan, $server, $key, $dollars('8.00'))->id);
        self::assertSame(['USD' => '7.00', 'USDT' => '5.10'], $keyed->refresh()->pricedIn());
    }

    public function testATopUpInTomanKeepsNone(): void
    {
        $ali = $this->customer();
        $orders = $this->service(OrderService::class);

        self::assertNull($orders->openTopUp($ali, 50_000)->refresh()->priced);
        self::assertSame([], $orders->openTopUp($ali, 50_000)->pricedIn());
    }

    public function testTheOrdersAndPaymentsScreensShowTheCurrencies(): void
    {
        $this->loginAsAdmin();
        $this->withoutQr();
        $server = $this->sellingServer('Berlin');
        $plan = $this->plan(['price' => '500000.00'], $server);
        $ali = $this->customer();
        $orders = $this->service(OrderService::class);
        $sale = new DiscountLine(DiscountSource::Sale, 'فروش ویژه ۱۰٪', '50000.00', 10);
        $priced = $orders->openPurchase($ali, $plan, $server, quote: new Quote('500000.00', OrderPricing::Regular, $sale, exact: ['USD' => '5.00']));
        $plain = $orders->openTopUp($ali, 50_000);
        Payment::query()->create(['order_id' => $priced->id, 'payment_method_id' => $this->nowPaymentsMethod()->id, 'status' => 'pending', 'amount' => '450000.00', 'currency' => Currency::USD, 'currency_amount' => '4.50', 'currency_rate' => '100000', 'worth' => '440000.00']);
        Payment::query()->create(['order_id' => $plain->id, 'payment_method_id' => $this->nowPaymentsMethod('NOWPayments 2')->id, 'status' => 'pending', 'amount' => '50000.00', 'currency' => Currency::USD, 'currency_amount' => '0.53', 'currency_rate' => '95000']);
        $this->cardPayment($plain, $this->cardMethod());

        $answer = $this->get('/api/admin/orders');
        $rows = array_column($this->decode($answer)['orders'], null, 'id');
        self::assertSame(['USD' => '4.50'], $rows[$priced->id]['priced'], 'its dollars less the same 10%');
        self::assertSame([], $rows[$plain->id]['priced']);
        self::assertStringContainsString('"priced":{}', (string) $answer->getBody(), 'none: an empty object, never a list');

        $payments = $this->decode($this->get('/api/admin/payments'))['payments'];
        self::assertSame([
            ['450000.00', 'USD', '4.50', '100000', '440000.00'],
            ['50000.00', 'USD', '0.53', '95000', '50000.00'],
            ['50000.00', null, null, null, '50000.00'],
        ], array_map(static fn(array $row): array => [$row['amount'], $row['currency'], $row['currency_amount'], $row['currency_rate'], $row['worth']], array_reverse($payments)), 'the amount always Toman, what the gateway was asked beside it, and what it was worth — the kept worth, else worked out (never above the amount)');
    }
}

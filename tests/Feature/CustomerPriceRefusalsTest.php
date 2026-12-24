<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Exceptions\MethodUnavailableException;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\Prices\PriceCurrency;
use App\Support\Prices\PriceStyle;
use Tests\DatabaseTestCase;

/**
 * A refusal worded for a customer alone and reached through code that carries no style — the top-up's bounds, a way to
 * pay's bounds — says its amounts in the style of the customer the work answers (CustomerPriceStyle), a style passed
 * winning; answering nobody, full Toman; and what keeps a refusal (the order it cancels) keeps full Toman.
 */
final class CustomerPriceRefusalsTest extends DatabaseTestCase
{
    public function testTheTopUpsBoundsAreInTheStyleOfTheCustomerTheWorkAnswers(): void
    {
        $orders = $this->service(OrderService::class);
        $customer = $this->customer();

        self::assertSame('مبلغ شارژ باید بین ۱۰٬۰۰۰ تومان و ۵۰۰٬۰۰۰٬۰۰۰ تومان باشد.', $orders->topUpBounds());
        CustomerPriceStyle::run(self::thousands(), function () use ($orders, $customer): void {
            self::assertSame('مبلغ شارژ باید بین ۱۰ ت و ۵۰۰٬۰۰۰ ت باشد.', $orders->topUpBounds());
            self::assertSame('مبلغ شارژ باید بین ۱۰۰٬۰۰۰ ریال و ۵٬۰۰۰٬۰۰۰٬۰۰۰ ریال باشد.', $orders->topUpBounds(self::rials()), 'a style passed wins');
            self::assertSame(['amount' => ['مبلغ شارژ باید بین ۱۰ ت و ۵۰۰٬۰۰۰ ت باشد.']], $this->refusedWith(static fn() => $orders->openTopUp($customer, 5_000)), 'the order refused as it opens');
        });
    }

    public function testAWayToPaysBoundsAreInTheStyleOfTheCustomerWhileTheOrderItCancelsKeepsFullToman(): void
    {
        $server = $this->sellingServer();
        $order = $this->purchaseOrder($this->customer(), $this->plan(['price' => '120000.00'], $server), $server);
        $card = $this->cardMethod(overrides: ['min_amount' => '150000', 'max_amount' => '900000']);

        $refusal = CustomerPriceStyle::run(self::thousands(), function () use ($order, $card): MethodUnavailableException {
            try {
                $this->service(PaymentService::class)->createForOrder($order, $card);
            } catch (MethodUnavailableException $e) {
                return $e;
            }

            self::fail('120,000 Toman is below the card\'s least');
        });
        self::assertSame('«کارت به کارت (ملت)» برای مبلغ‌های بین ۱۵۰ ت و ۹۰۰ ت است؛ روش دیگری انتخاب کنید.', $refusal->getMessage());
        self::assertSame(['method_id' => [$refusal->getMessage()]], $refusal->errors());
        self::assertSame('«کارت به کارت (ملت)» برای مبلغ‌های بین ۱۵۰٬۰۰۰ تومان و ۹۰۰٬۰۰۰ تومان است؛ روش دیگری انتخاب کنید.', $refusal->kept(), 'what an order keeps');

        self::assertSame('«کارت به کارت (ملت)» برای مبلغ‌های بین ۱۵۰٬۰۰۰ تومان و ۹۰۰٬۰۰۰ تومان است؛ روش دیگری انتخاب کنید.', MethodUnavailableException::outOfBounds($card)->getMessage(), 'answering nobody');
        self::assertSame('«کارت به کارت (ملت)» برای مبلغ‌های بین ۱٬۵۰۰٬۰۰۰ ریال و ۹٬۰۰۰٬۰۰۰ ریال است؛ روش دیگری انتخاب کنید.', MethodUnavailableException::outOfBounds($card, self::rials())->getMessage());
        self::assertSame(MethodUnavailableException::off($card)->getMessage(), MethodUnavailableException::off($card)->kept(), 'a refusal naming no amount keeps its words');

        $card->forceFill(['max_amount' => null])->save();
        self::assertSame('برای مبلغ‌های از ۱۵۰ ت به بالا است', CustomerPriceStyle::run(self::thousands(), static fn(): string => PaymentMethods::boundsInWords($card)));
        $card->forceFill(['min_amount' => null, 'max_amount' => '900000'])->save();
        self::assertSame('برای مبلغ‌های تا ۹۰۰ ت است', CustomerPriceStyle::run(self::thousands(), static fn(): string => PaymentMethods::boundsInWords($card)));
    }

    private static function thousands(): PriceStyle
    {
        return new PriceStyle(PriceCurrency::Toman, 3, 'ت');
    }

    private static function rials(): PriceStyle
    {
        return new PriceStyle(PriceCurrency::Rial, 0, 'ریال');
    }
}

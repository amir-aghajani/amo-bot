<?php

declare(strict_types=1);

namespace Tests\Unit\Orders;

use App\Modules\Discounts\DTO\DiscountLine;
use App\Modules\Discounts\Enums\DiscountSource;
use App\Modules\Orders\DTO\Quote;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Models\Order;
use PHPUnit\Framework\TestCase;

/**
 * A price written exactly in other currencies (Quote::$exact) comes to what the order keeps (priced()): each amount less
 * the share the discounts took off the Toman — multiplied first, rounded up to the currency's scale, never a cent short
 * —, as it is without a discount, nothing for a free order; kept as one JSON text per set of amounts (Order::pricedText()).
 */
final class QuotePricedTest extends TestCase
{
    public function testWithoutADiscountEachAmountIsAsWritten(): void
    {
        $quote = new Quote('1385000.00', OrderPricing::Regular, exact: ['USD' => '5.00', 'BTC' => '0.00004210', 'TON' => '1.2500']);

        self::assertSame(['BTC' => '0.00004210', 'TON' => '1.2500', 'USD' => '5.00'], $quote->priced(), 'exact, by code');
        self::assertSame('{"BTC":"0.00004210","TON":"1.2500","USD":"5.00"}', $quote->attributes()['priced']);
    }

    public function testADiscountTakesTheSameShareRoundedUpToEachScale(): void
    {
        // 20% off 1,385,000: 1,108,000 — 80% of 5.00 is 4.00, of 3.33 is 2.664 → 2.67, of 0.00004211 is 0.000033688 → 0.00003369.
        $off = new DiscountLine(DiscountSource::Sale, 'فروش ویژه ۲۰٪', '277000.00', 20);
        $quote = new Quote('1385000.00', OrderPricing::Regular, $off, exact: ['USD' => '5.00', 'USDT' => '3.33', 'BTC' => '0.00004211']);

        self::assertSame('1108000.00', $quote->amount());
        self::assertSame(['BTC' => '0.00003369', 'USD' => '4.00', 'USDT' => '2.67'], $quote->priced());

        // A code after it: 100,000 off what was left — 1,008,000 of 1,385,000 (0.727797...): 5.00 → 3.6389... → 3.64.
        $coded = $quote->withCode(new DiscountLine(DiscountSource::Code, 'کد NOWRUZ', '100000.00', null, 7, code: 'NOWRUZ'));
        self::assertSame(['BTC' => '0.00003065', 'USD' => '3.64', 'USDT' => '2.43'], $coded->priced(), 'the code keeps the exact prices, and takes its share too');
        self::assertSame(7, $coded->attributes()['discount_code_id']);
    }

    public function testAShareExactlyOnTheLastPlaceIsNotRoundedFurther(): void
    {
        // Half off: 5.00 → 2.50 exactly, never 2.51.
        $quote = new Quote('100000.00', OrderPricing::Regular, new DiscountLine(DiscountSource::Personal, 'تخفیف شما', '50000.00', 50), exact: ['USD' => '5.00']);

        self::assertSame(['USD' => '2.50'], $quote->priced());
        self::assertSame(['USD' => '2.51'], $quote->withExact(['USD' => '5.01'])->priced(), '2.505 up to the cent');
        // A third off: 1.00 → 0.6666… → 0.67; 0.00000003 → 0.00000002 exactly.
        $third = new Quote('30000.00', OrderPricing::Regular, new DiscountLine(DiscountSource::Tier, 'سطح طلایی', '10000.00', 33), exact: ['USDT' => '1.00', 'BTC' => '0.00000003']);
        self::assertSame(['BTC' => '0.00000002', 'USDT' => '0.67'], $third->priced());
    }

    public function testNothingToPayOrNothingExactKeepsNone(): void
    {
        $free = new Quote('100000.00', OrderPricing::Regular, code: new DiscountLine(DiscountSource::Code, 'کد FREE', '100000.00', 100, 3, code: 'FREE'), exact: ['USD' => '5.00']);
        self::assertSame('0.00', $free->amount());
        self::assertSame([], $free->priced(), 'a free order pays no currency');
        self::assertNull($free->attributes()['priced']);

        self::assertNull((new Quote('100000.00', OrderPricing::Regular))->attributes()['priced'], 'a price in Toman: none');
        self::assertSame([], (new Quote('0.00', OrderPricing::Gift, exact: ['USD' => '5.00']))->priced(), 'no base, nothing to share');
    }

    public function testDiscountsPastThePriceLeaveNothingToPayNeverLess(): void
    {
        $sale = new DiscountLine(DiscountSource::Sale, 'فروش ویژه', '80000.00');
        $quote = new Quote('100000.00', OrderPricing::Regular, $sale, new DiscountLine(DiscountSource::Code, 'کد BIG', '50000.00', null, 3, code: 'BIG'), ['USD' => '5.00']);

        self::assertSame(['0.00', []], [$quote->amount(), $quote->priced()]);
        self::assertSame('0.01', (new Quote('80000.01', OrderPricing::Regular, $sale))->amount(), 'the least left is left');
    }

    public function testTheLeastAndTheLargestPriceKeepEveryPlace(): void
    {
        $off = static fn(string $amount): DiscountLine => new DiscountLine(DiscountSource::Personal, 'تخفیف شما', $amount);

        self::assertSame(['USD' => '0.01'], (new Quote('100.00', OrderPricing::Regular, $off('99.99'), exact: ['USD' => '0.01']))->priced(), 'a cent is never rounded to nothing');
        $largest = new Quote('999999999999.99', OrderPricing::Regular, $off('0.01'), exact: ['USD' => '9999999.99', 'BTC' => '99.99999999']);
        self::assertSame('999999999999.98', $largest->amount());
        self::assertSame(['BTC' => '99.99999999', 'USD' => '9999999.99'], $largest->priced(), 'a share of less than a place is rounded back up');
    }

    public function testTomanAndWhatIsNoCurrencyOrNoAmountAreLeftOut(): void
    {
        $quote = (new Quote('100000.00', OrderPricing::Agent))->withExact(['IRT' => '100000', 'XYZ' => '1.00', 'EUR' => '-1', 'GBP' => '4.20']);

        self::assertSame(['GBP' => '4.20'], $quote->priced());
        self::assertSame(OrderPricing::Agent, $quote->pricing);
        self::assertSame(['IRT' => '100000', 'XYZ' => '1.00', 'EUR' => '-1', 'GBP' => '4.20'], $quote->exact, 'kept as given: priced() judges');
    }

    public function testOneTextForOneSetOfAmounts(): void
    {
        self::assertSame(Order::pricedText(['USD' => '5.00', 'BTC' => '0.1']), Order::pricedText(['BTC' => '0.1', 'USD' => '5.00']), 'in the codes\' order whatever the order given');
        self::assertNull(Order::pricedText([]));

        $order = new Order();
        $order->priced = '{"USD":"5.00","USDT":"x","IRT":"5","BTC":"0.00000001","FOO":"1"}';
        self::assertSame(['USD' => '5.00', 'BTC' => '0.00000001'], $order->pricedIn(), 'what is no amount of a foreign currency is left out');
        self::assertSame([], (new Order())->pricedIn(), 'none kept');
        $broken = new Order();
        $broken->priced = 'not json';
        self::assertSame([], $broken->pricedIn());
    }
}

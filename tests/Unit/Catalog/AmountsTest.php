<?php

declare(strict_types=1);

namespace Tests\Unit\Catalog;

use App\Modules\Catalog\Support\Amounts;
use App\Modules\Rates\Enums\Currency;
use PHPUnit\Framework\TestCase;

/**
 * Prices written in a currency: read as typed (Toman as ever, another currency at most its decimals, zero only where a
 * free price may be), kept, multiplied, shared up and rounded to the nearest at each currency's scale.
 */
final class AmountsTest extends TestCase
{
    public function testAnAmountIsReadInItsCurrencyTomanAsEver(): void
    {
        self::assertSame('120000.00', Amounts::typed('۱۲۰٬۰۰۰', Currency::IRT), 'Toman as Money keeps it');
        self::assertSame('120000.00', Amounts::typed('120000.00', Currency::IRT), "the API's own form");
        self::assertNull(Amounts::typed('1.5', Currency::IRT), 'no fraction of a Toman');
        self::assertSame('5.00', Amounts::typed('5', Currency::USDT), 'every place of its scale written');
        self::assertSame('5.25', Amounts::typed('۵٫۲۵', Currency::USDT), 'Persian digits and point');
        self::assertNull(Amounts::typed('5.255', Currency::USDT), 'past its scale');
        self::assertSame('0.00012345', Amounts::typed('0.00012345', Currency::BTC));
        self::assertNull(Amounts::typed('0', Currency::USDT), 'nothing is no price');
        self::assertSame('0.00', Amounts::typed('0', Currency::USDT, zero: true), 'free where a free price may be');
        self::assertSame('0.00', Amounts::typed('0', Currency::IRT, zero: true));
        self::assertNull(Amounts::typed('abc', Currency::USDT, zero: true));
        self::assertNull(Amounts::typed('1234567890', Currency::USDT), 'nine whole digits at most');
        self::assertSame('999999999.99', Amounts::typed('999,999,999.99', Currency::USDT), 'the most');
        self::assertSame(['1.00', '0.01'], [Amounts::typed('1', Currency::IRT), Amounts::typed('0.01', Currency::USDT)], 'the least');
        self::assertSame([null, null], [Amounts::typed('-1', Currency::IRT, zero: true), Amounts::typed('-1', Currency::USDT, zero: true)], 'never below nothing');
        self::assertNull(Amounts::typed('۱٬۵', Currency::USDT), 'a thousands mark is no point: not fifteen');
    }

    public function testAKeptAmountReadsAsKeptAWholeOneAsMoneyKeepsToman(): void
    {
        self::assertSame(['5.25', '0.00012345', '120000.00', '120000.00'], [Amounts::kept('5.25'), Amounts::kept('0.00012345'), Amounts::kept('120000.00'), Amounts::kept(120000)]);
        self::assertSame(['999999999999.99', null, null], [Amounts::kept('999999999999.99'), Amounts::kept('1000000000000'), Amounts::kept('0.123456789')], 'twelve whole digits and eight decimals at most');
        self::assertSame([null, null, null, null], [Amounts::kept('0'), Amounts::kept('-1'), Amounts::kept('1e3'), Amounts::kept(['5'])]);
    }

    public function testASharedPriceIsRoundedUpToItsCurrencysScale(): void
    {
        self::assertSame('3.34', Amounts::shareOf('10.00', 1, 3, Currency::USDT), 'a third of ten dollars, up to the cent');
        self::assertSame('4.50', Amounts::shareOf('5.00', '450000.00', '500000.00', Currency::USD), 'the share one Toman price is of another');
        self::assertSame('4.51', Amounts::shareOf('5.00', '450001.00', '500000.00', Currency::USD), 'never less than it comes to');
        self::assertSame('10000.00', Amounts::shareOf('30000.00', 10, 30, Currency::IRT), 'Toman as Money::shareOf() takes it');
        self::assertSame('10001.00', Amounts::shareOf('30001.00', 10, 30, Currency::IRT), 'whole Toman, up');
        self::assertSame('0.00000034', Amounts::shareOf('0.00000100', 1, 3, Currency::BTC));
        self::assertSame(['5.00', '0.00', '0.01'], [Amounts::shareOf('10.00', 1, 2, Currency::USDT), Amounts::shareOf('10.00', 0, 3, Currency::USDT), Amounts::shareOf('0.01', 1, 30, Currency::USDT)], 'an exact share as it is, none of it nothing, the least a cent');

        $this->expectException(\InvalidArgumentException::class);
        Amounts::shareOf('10.00', 1, 0, Currency::USDT);
    }

    public function testThePercentOfAPriceIsRoundedToTheNearestOfItsDecimalsAHalfAwayFromZero(): void
    {
        self::assertSame(['5.78', '5.77', '0.00', '120001.00'], [
            Amounts::nearest('5.775', Currency::USDT),
            Amounts::nearest('5.7749', Currency::USDT),
            Amounts::nearest('0.004', Currency::USDT),
            Amounts::nearest('120000.5', Currency::IRT),
        ]);
        self::assertSame(['120000.00', '-5.78', '-5.77'], [
            Amounts::nearest('120000.49', Currency::IRT),
            Amounts::nearest('-5.775', Currency::USDT),
            Amounts::nearest('-5.7749', Currency::USDT),
        ]);
    }

    public function testArithmeticAtTheCurrencysScale(): void
    {
        self::assertSame(['15.75', '0.00036000', '360000.00'], [Amounts::times('5.25', 3, Currency::USDT), Amounts::times('0.00012000', 3, Currency::BTC), Amounts::times('120000.00', 3, Currency::IRT)]);
        self::assertSame(['8.50', '-1', '0'], [Amounts::add('5.25', '3.25', Currency::USDT), (string) Amounts::compare('5.24', '5.25', Currency::USDT), (string) Amounts::compare('5.250', '5.25', Currency::USDT)]);
    }
}

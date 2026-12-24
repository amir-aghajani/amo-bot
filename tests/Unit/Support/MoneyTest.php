<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testNormalizeGivesTheStoredFormWhateverTheAmountCameAs(): void
    {
        self::assertSame('120000.00', Money::normalize('120000'));
        self::assertSame('12.50', Money::normalize('12.5'));
        self::assertSame('12.50', Money::normalize(12.5));
        self::assertSame('7.00', Money::normalize(7));
        self::assertSame('120000.00', Money::normalize('۱۲۰٬۰۰۰'), 'Persian digits and the Persian thousands mark');
        self::assertSame('12.50', Money::normalize('۱۲٫۵'), 'the Persian decimal mark');
        self::assertSame('1.00', Money::normalize(' 1 '));
    }

    public function testNormalizeRoundsAThirdDecimalHalfUp(): void
    {
        self::assertSame('12.35', Money::normalize('12.345'));
        self::assertSame('12.34', Money::normalize('12.344'));
        self::assertSame('-12.35', Money::normalize('-12.345'));
        self::assertSame('100000000000000.00', Money::normalize(1e14), 'a float is not written in exponent form');
    }

    public function testNormalizeRefusesTextThatIsNotAnAmount(): void
    {
        foreach (['abc', '۱٬۵', '۱٬۲۰۰۰'] as $text) {
            try {
                $normalised = Money::normalize($text);
                self::fail("'{$text}' is not an amount, yet it became {$normalised}");
            } catch (\ValueError) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testArithmeticAndComparisonUseTheNormalisedForms(): void
    {
        self::assertSame('25.00', Money::add('10', 15));
        self::assertSame('14.50', Money::subtract(25, '10.50'));
        self::assertSame(0, Money::compare('12.50', 12.5));
        self::assertSame(-1, Money::compare('۱۰', '11'));
        self::assertSame(1, Money::compare('11', 10.994));
        self::assertSame(0, Money::compare('11', 10.999), 'a float rounds like text does');
        self::assertTrue(Money::isPositive('0.01'));
        self::assertFalse(Money::isPositive('0'));
        self::assertFalse(Money::isPositive('-5'));
    }

    public function testFormatIsWholeTomanWithPersianDigits(): void
    {
        self::assertSame('۱۲۰٬۰۰۰ تومان', Money::format('120000.00'));
        self::assertSame('۱۲۰٬۰۰۰ تومان', Money::format('۱۲۰۰۰۰'));
        self::assertSame('۱۳ تومان', Money::format('12.50'), 'no fraction, rounded');
        self::assertSame('۰ تومان', Money::format(0));
    }

    public function testDigitsAreTheWholeTomanFormatShowsInLatinDigitsWithoutSeparators(): void
    {
        self::assertSame('120000', Money::digits('120000.00'));
        self::assertSame('120000', Money::digits('۱۲۰۰۰۰'), 'Persian digits in, Latin out');
        self::assertSame('13', Money::digits('12.50'), 'rounded as format() shows it: «۱۳ تومان»');
        self::assertSame('12', Money::digits('12.49'));
        self::assertSame('0', Money::digits(0));
    }

    public function testRialsAreTenToTheTomanAsABankingAppTakesThem(): void
    {
        self::assertSame('1200000', Money::rials('120000.00'));
        self::assertSame('1200370', Money::rials('120037.00'), 'to the last Toman a gateway added');
        self::assertSame('130', Money::rials('12.50'), 'the Toman the customer reads, rounded as format() shows them, times ten');
        self::assertSame('1200000', Money::rials('۱۲۰۰۰۰'));
        self::assertSame('0', Money::rials(0));
    }

    public function testDollarsAreRoundedUpToACentAndNeverNothing(): void
    {
        self::assertSame('10.00', Money::dollars(1_000_000, 100_000), 'exact');
        self::assertSame('10.01', Money::dollars(1_000_001, 100_000), 'a Toman more is a cent more');
        self::assertSame('3.44', Money::dollars(1_000_000, 290_700), '3.4399…');
        self::assertSame('0.01', Money::dollars(1, 290_700), 'never asked for nothing');
    }

    public function testADecimalKeptAsTextIsLatinDigitsAndAFractionAlone(): void
    {
        $decimals = ['0', '5', '3.00', '0.00012345', '007'];
        $others = ['', '.5', '5.', '-1', '+1', '1e5', '1,000', ' 1', "1\n", '۱۲', '1.2.3'];
        self::assertSame($decimals, array_values(array_filter([...$others, ...$decimals], Money::isDecimal(...))));
    }

    public function testWhatIsLeftIsNeverBelowZero(): void
    {
        self::assertSame('120.50', Money::atLeastZero('120.5'));
        self::assertSame('0.00', Money::atLeastZero('-30000.00'), 'a debt leaves nothing');
        self::assertSame('0.00', Money::atLeastZero(0));
    }

    public function testSeveralOfOnePrice(): void
    {
        self::assertSame('288000.00', Money::times('96000.00', 3));
        self::assertSame('192000.00', Money::times('۹۶۰۰۰', 2), 'Persian digits too');
        self::assertSame('0.00', Money::times('96000', 0));
    }

    public function testAPercentOfAnAmountIsWholeTomanRoundedDown(): void
    {
        self::assertSame('12000.00', Money::percentOf('120000.00', 10));
        self::assertSame('8399.00', Money::percentOf('119999', 7), '8,399.93 — the shop never pays a fraction');
        self::assertSame('0.00', Money::percentOf('9', 10));
        self::assertSame('120000.00', Money::percentOf('120000', 100));
    }

    /** The contract the panels' lib/money is held to as well: tests/Fixtures/amounts.json. */
    public function testArithmeticIsWhatTheContractSharedWithThePanelsSays(): void
    {
        $contract = json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/amounts.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['add' => Money::add(...), 'subtract' => Money::subtract(...), 'times' => Money::times(...), 'percent' => Money::percentOf(...)] as $name => $sum) {
            self::assertNotEmpty($contract[$name]);
            foreach ($contract[$name] as [$amount, $by, $comes]) {
                self::assertSame($comes, $sum($amount, $by), "{$name}: {$amount}, {$by}");
            }
        }
    }

    public function testAShareOfAPeriodsPriceIsWholeTomanRoundedUp(): void
    {
        self::assertSame('18000.00', Money::shareOf('30000.00', 18, 30));
        self::assertSame('234.00', Money::shareOf('1000', 7, 30), '233.33 — the shop never charges a fraction short');
        self::assertSame('1.00', Money::shareOf('1', 1, 30));
        self::assertSame('90000.00', Money::shareOf('30000', 90, 30), 'more than the period: more than its price');
        self::assertSame('0.00', Money::shareOf('30000', 0, 30));
    }
}

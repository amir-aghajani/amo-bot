<?php

declare(strict_types=1);

namespace Tests\Unit\Rates;

use App\Modules\Rates\Support\Decimal;
use PHPUnit\Framework\TestCase;

/**
 * A source's price read strictly — positive decimals alone, a JSON number to its exact digits — and kept in one form; the
 * percents the rates are judged by, and a markup, with bcmath.
 */
final class DecimalTest extends TestCase
{
    public function testAPriceIsReadInTheKeptForm(): void
    {
        self::assertSame('296112', Decimal::of('296112.0000000000000000'), "Wallex's padding");
        self::assertSame('0.26951', Decimal::of('0.2695100000000000'));
        self::assertSame('296112', Decimal::of('0296112'));
        self::assertSame('290700', Decimal::of(290700), 'a JSON integer');
        self::assertSame('46770.5', Decimal::of(46770.5), 'a JSON number with a fraction: its shortest exact digits');
        self::assertSame('0.27047', Decimal::of(0.27047), 'never the float\'s noise');
        self::assertSame('0.00001', Decimal::of(1.0E-5), 'an exponent PHP writes, written out');
        self::assertSame('12000000000000000000000', Decimal::of(1.2E22));
        self::assertSame('99999999999999999999', Decimal::of('99999999999999999999'), 'a big integer kept as text');
    }

    /** php.ini's `serialize_precision` is the host's: 17 writes a float's noise into JSON, 5 cuts its digits off. */
    public function testAJsonNumberIsReadAlikeWhateverTheHostsSerializePrecision(): void
    {
        $host = (string) ini_get('serialize_precision');
        try {
            foreach (['17', '5', '-1'] as $precision) {
                ini_set('serialize_precision', $precision);
                self::assertSame(['8.03', '0.27047', '46770.5', '0.00001', '123456.789'], array_map(Decimal::of(...), [8.03, 0.27047, 46770.5, 1.0E-5, 123456.789]), $precision);
                self::assertSame($precision, ini_get('serialize_precision'), 'left as the host has it');
            }
        } finally {
            ini_set('serialize_precision', $host);
        }
    }

    public function testWhatIsNoPositivePriceIsNone(): void
    {
        foreach (['-', '', ' 5', '5 ', '5,000', '-5', '+5', '1e5', '0x1A', '.5', '5.', '0', '0.000', 'NaN', '۵'] as $text) {
            self::assertNull(Decimal::of($text), "\"{$text}\"");
        }
        foreach ([null, true, false, 0, -5, 0.0, -0.5, INF, NAN, [], ['5']] as $value) {
            self::assertNull(Decimal::of($value), var_export($value, true));
        }
        self::assertNull(Decimal::of(str_repeat('9', 41)), 'past forty characters');
    }

    public function testPercentsAndAMarkup(): void
    {
        self::assertSame('1.000000', Decimal::percentApart('101', '100'));
        self::assertSame('1.000000', Decimal::percentApart('99', '100'), 'either way');
        self::assertSame('20.000001', Decimal::percentApart('120.000001', '100'));
        self::assertSame('0.000000', Decimal::percentApart('295699', '295699'));

        self::assertSame([-1, 0, 1], [Decimal::compareApart('299073.11', '296112', '1'), Decimal::compareApart('299073.12', '296112', '1'), Decimal::compareApart('299073.13', '296112', '1')], 'exactly, a hair either side');
        self::assertSame([0, 1], [Decimal::compareApart('236889.6', '296112', '20'), Decimal::compareApart('358887.745', '299073.12', '20')], 'below as above; 20.0000003% is past 20');

        self::assertSame('300134.485', Decimal::withPercent('295699', '1.5', 8));
        self::assertSame('281357.5985', Decimal::withPercent('295699', '-4.85', 8), 'a markup below zero takes off');
        self::assertSame('295699', Decimal::withPercent('295699', '0', 8));
        self::assertSame('0.33333333', Decimal::round('0.333333333', 8));
        self::assertSame('0.66666667', Decimal::round('0.666666666', 8), 'a half up');
        self::assertSame('13809260132', Decimal::round('13809260132.000', 8));
    }
}

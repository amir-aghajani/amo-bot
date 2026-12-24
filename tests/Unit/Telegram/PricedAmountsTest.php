<?php

declare(strict_types=1);

namespace Tests\Unit\Telegram;

use App\Modules\Rates\Enums\Currency;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Ui\PricedAmounts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A typed list of amounts offered, each with its own price or none: one grammar for the shop's extras and a plan's —
 * «10=30000» or «۱۰ ۴۵۰۰۰», lines or commas between —, and what may be read two ways refused, never guessed at.
 */
final class PricedAmountsTest extends TestCase
{
    /** @return iterable<string, array{string, Currency, array<int, string|null>}> */
    public static function lists(): iterable
    {
        yield 'prices after «=»' => ['10=30000، 20=55000، 50', Currency::IRT, [10 => '30000', 20 => '55000', 50 => null]];
        yield 'prices after a space, a line each' => ["۱۰\n۵۰ ۱۲۰۰۰۰", Currency::IRT, [10 => null, 50 => '120000']];
        yield 'after a colon or a dash' => ["10: 45000\n20 - 90000", Currency::IRT, [10 => '45000', 20 => '90000']];
        yield 'a small price said with «=» or «:»' => ['5=10، 6:500', Currency::IRT, [5 => '10', 6 => '500']];
        yield 'both forms in one list' => ['10=30000؛ 20 55000', Currency::IRT, [10 => '30000', 20 => '55000']];
        yield 'Latin commas between' => ['10=30000,20=55000', Currency::IRT, [10 => '30000', 20 => '55000']];
        yield 'bare amounts' => ['۱۰،۲۰،۵۰', Currency::IRT, [10 => null, 20 => null, 50 => null]];
        yield 'bare amounts of three digits' => ['۱۰۰،۲۰۰،۵۰۰', Currency::IRT, [100 => null, 200 => null, 500 => null]];
        yield 'thousands in a price' => ['10=30,500، 20 ۴۵٬۰۰۰', Currency::IRT, [10 => '30500', 20 => '45000']];
        yield 'thousands in an amount' => ["1,000=900000\n2 000 = 1 800 000", Currency::IRT, [1000 => '900000', 2000 => '1800000']];
        yield 'a scale word' => ['۱۰ ۵۰ هزار تومان، ۲۰ = ۹۰ هزار', Currency::IRT, [10 => '50000', 20 => '90000']];
        yield 'another currency' => ["10=0.24\n50 1.5", Currency::USDT, [10 => '0.24', 50 => '1.50']];
        yield 'another currency, a small whole price' => ['10 5', Currency::USDT, [10 => '5.00']];
        yield 'direction marks' => ["\u{200F}10=30000\u{200E}، \u{2068}20\u{2069}", Currency::IRT, [10 => '30000', 20 => null]];
        yield 'nothing' => [' ، ', Currency::IRT, []];
    }

    /** @param array<int, string|null> $expected */
    #[DataProvider('lists')]
    public function testAListIsReadInEitherForm(string $typed, Currency $currency, array $expected): void
    {
        self::assertSame($expected, array_column(self::read($typed, $currency), 'price', 'quantity'));
    }

    /** @return iterable<string, array{string, Currency, string}> */
    public static function refused(): iterable
    {
        yield 'a thousands mark that groups none' => ['۱٬۵ ۴۵۰۰۰', Currency::IRT, '«۱٬۵» خوانده نشد: برای اعشار نقطه'];
        yield 'the same in a price' => ['۱۰=۱٬۵', Currency::USDT, '«۱٬۵» خوانده نشد: برای اعشار نقطه'];
        yield 'a decimal comma' => ['10=1,5', Currency::USDT, '«10=1,5» خوانده نشد: برای اعشار نقطه'];
        yield 'a decimal comma after a space' => ['10 1,5', Currency::USDT, '«10 1,5» خوانده نشد: برای اعشار نقطه'];
        yield 'a Persian comma: 45,500, or 45 and 500 more' => ['10=45،500', Currency::IRT, '«10=45،500» خوانده نشد: هزارگان قیمت را'];
        yield 'the same after a space' => ["۱۰ ۴۵،۰۰۰\n۲۰ ۹۰،۰۰۰", Currency::IRT, '«10 45،000» خوانده نشد: هزارگان قیمت را'];
        yield 'two amounts, or 10 Toman' => ['5 10', Currency::IRT, '«5 10» خوانده نشد: قیمت را بعد از «=»'];
        yield '10,500, or 500 Toman' => ['10 500', Currency::IRT, '«10 500» خوانده نشد: قیمت را بعد از «=»'];
        yield 'a range, or 10 Toman' => ['5-10', Currency::IRT, '«5-10» خوانده نشد: قیمت را بعد از «=»'];
        yield 'the same with spaces around the dash' => ['۵ - ۱۰', Currency::IRT, '«5 - 10» خوانده نشد: قیمت را بعد از «=»'];
        yield 'a range of hundreds, or 500 a piece' => ['10-500', Currency::USDT, '«10-500» خوانده نشد: قیمت را بعد از «=»'];
        yield 'words for an amount' => ['10=30000، بیست', Currency::IRT, 'amount: بیست'];
        yield 'a fraction of an amount' => ['1.5=3000', Currency::IRT, 'amount: 1.5=3000'];
        yield 'words for a price' => ['10=گران', Currency::IRT, 'price: 10=گران'];
        yield 'a price left out after «=»' => ['10=', Currency::IRT, 'price: 10='];
        yield 'a fraction of a Toman' => ['10=300.5', Currency::IRT, 'price: 10=300.5'];
    }

    #[DataProvider('refused')]
    public function testWhatReadsTwoWaysOrNoneIsRefusedUnderItsField(string $typed, Currency $currency, string $why): void
    {
        try {
            $read = self::read($typed, $currency);
            self::fail('read as ' . json_encode($read));
        } catch (ApiRefusal $refusal) {
            self::assertStringStartsWith($why, (string) $refusal->field('options'));
        }
    }

    /** @return list<array{quantity: int, price: numeric-string|null}> */
    private static function read(string $typed, Currency $currency): array
    {
        return PricedAmounts::read($typed, $currency, 'options', static fn(string $part, bool $priced): string => ($priced ? 'price' : 'amount') . ": {$part}");
    }
}

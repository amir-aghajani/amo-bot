<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Prices;

use App\Support\Input;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Prices\PriceCurrency;
use App\Support\Prices\PriceStyle;
use App\Support\Unit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * «نمایش قیمت»'s styles: each case of tests/Fixtures/prices.json — the contract the panel's lib/prices.ts is held to as
 * well —, what a style shows read back as the amount it stands for, full Toman shown as Money::format() shows it and
 * read as Input::amountOf() reads it, a style from a client's or a row's data taken whole or not at all, and one out of
 * bounds a programming error.
 */
final class PriceStyleTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../../Fixtures/prices.json';

    /** @return array<string, array{array{currency: string, zeros: int, unit: string}, string, string, string}> */
    public static function formats(): array
    {
        $cases = [];
        foreach (self::contract()['format'] as $i => $case) {
            $cases["#{$i} {$case['toman']} as " . json_encode($case['style'], JSON_UNESCAPED_UNICODE)] = [$case['style'], $case['toman'], $case['format'], $case['number']];
        }

        return $cases;
    }

    /** @return array<string, array{array{currency: string, zeros: int, unit: string}, string, int|null}> */
    public static function reads(): array
    {
        $cases = [];
        foreach (self::contract()['read'] as $i => $case) {
            $cases["#{$i} \"{$case['typed']}\" in " . json_encode($case['style'], JSON_UNESCAPED_UNICODE)] = [$case['style'], $case['typed'], $case['read']];
        }

        return $cases;
    }

    public function testAPersianCommaGroupsThousandsAsInputReadsIt(): void
    {
        $style = PriceStyle::canonical();
        self::assertSame([880_000, 1_500_000], [$style->read('۸۸۰،۰۰۰'), $style->read('۱،۵۰۰،۰۰۰ تومان')]);
        self::assertSame([null, null], [$style->read('۸۸۰،۰۰'), $style->read('۱،۵')]);
    }

    /** @param array{currency: string, zeros: int, unit: string} $style */
    #[DataProvider('formats')]
    public function testAnAmountIsShownAsTheContractSays(array $style, string $toman, string $format, string $number): void
    {
        $priced = self::style($style);

        self::assertSame($format, $priced->format($toman));
        self::assertSame($number, $priced->number($toman));
        if ($priced->toArray() === PriceStyle::canonical()->toArray()) {
            self::assertSame(Money::format($toman), $format, 'the canonical style is what Money::format() shows');
        }
    }

    /** @param array{currency: string, zeros: int, unit: string} $style */
    #[DataProvider('reads')]
    public function testWhatACustomerTypedIsReadAsTheContractSays(array $style, string $typed, ?int $read): void
    {
        self::assertSame($read, self::style($style)->read($typed));
    }

    /** A price copied from what a style shows — a Latin unit's isolates and all — reads back as the Toman it stands for. */
    public function testWhatAStyleShowsReadsBackAsTheAmountItStandsFor(): void
    {
        $read = 0;
        foreach (self::contract()['format'] as $case) {
            $priced = self::style($case['style']);
            $toman = Money::digits($case['toman']);
            if (str_starts_with($toman, '-') || strlen($toman) > 12 || $case['style']['unit'] === '') {
                continue;
            }
            self::assertSame((int) $toman, $priced->read($priced->format($case['toman'])), $case['format']);
            self::assertSame((int) $toman, $priced->read("\u{200F}" . $priced->format($case['toman']) . "\u{200E}"), "{$case['format']}, between marks");
            $read++;
        }
        self::assertGreaterThan(40, $read);
    }

    public function testTheContractHoldsEnoughCasesOfEachKind(): void
    {
        self::assertGreaterThanOrEqual(60, count(self::contract()['format']));
        self::assertGreaterThanOrEqual(60, count(self::contract()['read']));
    }

    public function testTheCanonicalStyleShowsWhatMoneyFormatShows(): void
    {
        $amounts = [0.4, -0.4, 0.5, -0.5, 12.25, -12.75, 1999.99, 880000.0];
        for ($i = 0; $i <= 2_000; $i++) {
            array_push($amounts, $i, -$i);
        }
        for ($n = 1; $n < 1_000_000_000_000; $n = intdiv($n * 37, 10) + 1) {
            foreach (['', '.00', '.004', '.49', '.495', '.5', '.51', '.995'] as $cents) {
                array_push($amounts, "{$n}{$cents}", "-{$n}{$cents}");
            }
        }

        $canonical = PriceStyle::canonical();
        foreach ($amounts as $amount) {
            self::assertSame(Money::format($amount), $canonical->format($amount), (string) $amount);
        }
        self::assertGreaterThan(4_000, count($amounts));
    }

    public function testTheCanonicalStyleReadsWhatAmountOfReadsAndRialBesides(): void
    {
        $canonical = PriceStyle::canonical();
        $words = ['', ' تومان', 'تومان', "\u{200C}تومان", ' ت', ' تومن', ' تومانی', ' toman', ' TOMAN'];
        $read = 0;
        foreach ([0, 7, 99, 880, 1_000, 50_000, 880_000, 1_250_500, 999_999_999, 999_999_999_999] as $n) {
            $forms = [(string) $n, number_format($n), number_format($n, 0, '', ' '), Persian::digits(number_format($n, 0, '', '٬')), "{$n}.00", "{$n}.0"];
            foreach ($forms as $form) {
                foreach (['', ' هزار', 'هزار', ' میلیون'] as $scale) {
                    foreach ($words as $word) {
                        $typed = $form . $scale . $word;
                        self::assertSame(Input::amountOf($typed, Unit::Toman), $canonical->read($typed), $typed);
                        $read++;
                    }
                }
            }
            if ($n <= 99_999_999_999) {
                self::assertNull(Input::amountOf(($n * 10) . ' ریال', Unit::Toman));
                self::assertSame($n, $canonical->read(($n * 10) . ' ریال'), 'Rial, converted');
            }
        }
        self::assertGreaterThan(2_000, $read);

        $refusals = ['', 'abc', '-5', '+5', '1,5', '880.5', '880.05', '880.000', '۸۸۰٫۰۰۰', '1.5 میلیون', '880/5', '880 1200', '20 گیگ', '5 روز', 'تومان', 'هزار', '880 دلار', '880 تومان تومان', 'ت 880', '1234567890123', '1000000 میلیون', '8805 ریال'];
        foreach ($refusals as $refused) {
            self::assertNull(Input::amountOf($refused, Unit::Toman), $refused);
            self::assertNull($canonical->read($refused), "both refuse \"{$refused}\"");
        }
        self::assertSame(880_000, $canonical->read("880'000"), "beyond amountOf(): a thousands «'»");
    }

    public function testAStyleFromDataIsTakenWholeOrFallsBackWhole(): void
    {
        $custom = PriceStyle::fromArray(['currency' => 'rial', 'zeros' => 4, 'unit' => ' هزار تومان ']);
        self::assertSame(['currency' => 'rial', 'zeros' => 4, 'unit' => 'هزار تومان'], $custom->toArray(), 'its unit trimmed');
        self::assertSame($custom->toArray(), PriceStyle::fromArray($custom->toArray())->toArray(), 'toArray() comes back as it was');
        self::assertSame(['currency' => 'toman', 'zeros' => 3, 'unit' => ''], PriceStyle::fromArray(['currency' => 'toman', 'zeros' => '۳', 'unit' => ''])->toArray(), 'a blank unit is a unit: the number alone');

        // One field wrong and the whole style is the fallback: three zeros never stand under «تومان» for a unit too long.
        $fallback = new PriceStyle(PriceCurrency::Toman, 3, 'هزار تومان');
        $junk = [
            'nothing' => [],
            'an unknown currency' => ['currency' => 'usd', 'zeros' => 3, 'unit' => 'ت'],
            'a currency not text' => ['currency' => ['rial'], 'zeros' => 3, 'unit' => 'ت'],
            'no zeros' => ['currency' => 'rial', 'unit' => 'ت'],
            'too many zeros' => ['currency' => 'rial', 'zeros' => 7, 'unit' => 'ت'],
            'zeros below none' => ['currency' => 'rial', 'zeros' => -1, 'unit' => 'ت'],
            'zeros a switch' => ['currency' => 'rial', 'zeros' => true, 'unit' => 'ت'],
            'zeros a fraction' => ['currency' => 'rial', 'zeros' => '2.5', 'unit' => 'ت'],
            'no unit' => ['currency' => 'rial', 'zeros' => 3],
            'a unit too long' => ['currency' => 'rial', 'zeros' => 3, 'unit' => str_repeat('ت', 17)],
            'a unit not text' => ['currency' => 'rial', 'zeros' => 3, 'unit' => 5],
            'a unit not UTF-8' => ['currency' => 'rial', 'zeros' => 3, 'unit' => "\xC3\x28"],
            'a unit across lines' => ['currency' => 'rial', 'zeros' => 3, 'unit' => "ت\nت"],
        ];
        foreach ($junk as $why => $data) {
            self::assertSame(PriceStyle::canonical()->toArray(), PriceStyle::fromArray($data)->toArray(), "{$why}: canonical by default");
            self::assertSame($fallback->toArray(), PriceStyle::fromArray($data, $fallback)->toArray(), "{$why}: the fallback given, whole");
        }
    }

    public function testAStyleShowsFullTomanOnlyWhereEveryAmountReadsAsMoneyFormatShowsIt(): void
    {
        self::assertTrue(PriceStyle::canonical()->showsFullToman());
        self::assertTrue((new PriceStyle(PriceCurrency::Rial, 1, 'تومان'))->showsFullToman(), 'Rial with a zero dropped is Toman digits');
        self::assertTrue((new PriceStyle(PriceCurrency::Toman, 0, " تومان\n"))->showsFullToman(), 'the unit trimmed');
        foreach ([[PriceCurrency::Toman, 0, 'ت'], [PriceCurrency::Toman, 0, 'هزار تومان'], [PriceCurrency::Toman, 3, 'تومان'], [PriceCurrency::Toman, 3, 'هزار تومان'], [PriceCurrency::Rial, 0, 'ریال'], [PriceCurrency::Rial, 0, 'تومان'], [PriceCurrency::Rial, 2, 'تومان'], [PriceCurrency::Toman, 0, '']] as [$currency, $zeros, $unit]) {
            self::assertFalse((new PriceStyle($currency, $zeros, $unit))->showsFullToman(), "{$currency->value}, {$zeros}, «{$unit}»");
        }

        // Its promise: where it says so, every amount of the contract is shown exactly as full Toman.
        $canonical = PriceStyle::canonical();
        foreach (self::contract()['format'] as $case) {
            $priced = self::style($case['style']);
            if ($priced->showsFullToman()) {
                self::assertSame($canonical->format($case['toman']), $priced->format($case['toman']), $case['toman']);
            }
        }

        self::assertNotSame(PriceStyle::canonical()->toArray(), (new PriceStyle(PriceCurrency::Toman, 0, 'ت'))->toArray());
        self::assertSame(PriceStyle::canonical()->toArray(), (new PriceStyle(PriceCurrency::Toman, 0, " تومان\n"))->toArray(), 'the unit trimmed');
        self::assertSame(['تومان', 'ریال', 1, 10], [PriceCurrency::Toman->label(), PriceCurrency::Rial->label(), PriceCurrency::Toman->factor(), PriceCurrency::Rial->factor()]);
    }

    public function testAStyleOutOfBoundsIsAProgrammingError(): void
    {
        foreach ([[7, 'ت'], [-1, 'ت'], [3, str_repeat('ت', 17)]] as [$zeros, $unit]) {
            try {
                new PriceStyle(PriceCurrency::Toman, $zeros, $unit);
                self::fail("{$zeros} zeros, \"{$unit}\"");
            } catch (\LogicException) {
                self::addToAssertionCount(1);
            }
        }
        self::assertSame(str_repeat('ت', 16), (new PriceStyle(PriceCurrency::Toman, 6, str_repeat('ت', 16)))->unit, 'sixteen characters, not bytes');
    }

    /** @return array{format: list<array{style: array{currency: string, zeros: int, unit: string}, toman: string, format: string, number: string}>, read: list<array{style: array{currency: string, zeros: int, unit: string}, typed: string, read: int|null}>} */
    private static function contract(): array
    {
        return json_decode((string) file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array{currency: string, zeros: int, unit: string} $style */
    private static function style(array $style): PriceStyle
    {
        return new PriceStyle(PriceCurrency::from($style['currency']), $style['zeros'], $style['unit']);
    }
}

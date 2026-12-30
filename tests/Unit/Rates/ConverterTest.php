<?php

declare(strict_types=1);

namespace Tests\Unit\Rates;

use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\CurrencyKind;
use App\Modules\Rates\Support\Converter;
use PHPUnit\Framework\TestCase;

/**
 * Amounts between a currency and Toman: a price in a currency comes to whole Toman rounded up to the owner's step, Toman
 * asked in a currency rounds up to its scale — never a Toman or a cent short —, Toman passes as it is, and an amount
 * typed in a currency is read to its scale or refused. The catalog: each currency's scale, kind and words.
 */
final class ConverterTest extends TestCase
{
    public function testAPriceInACurrencyComesToWholeTomanRoundedUpToTheStep(): void
    {
        self::assertSame('1479000.00', Converter::toToman('5.00', Currency::USDT, '295699', 1000), '1,478,495 up to the thousand');
        self::assertSame('1478495.00', Converter::toToman('5', Currency::USDT, '295699', 1), 'a step of one: the exact Toman');
        self::assertSame('1478500.00', Converter::toToman('5', Currency::USDT, '295699', 100));
        self::assertSame('1480000.00', Converter::toToman('5', Currency::USDT, '295699', 10000));
        self::assertSame('1479000.00', Converter::toToman('5', Currency::USDT, '295800', 1000), 'exactly on a step stays on it');
        self::assertSame('3000.00', Converter::toToman('0.01', Currency::USD, '290700', 1000), 'a cent: 2,907 Toman, up to the thousand');
        self::assertSame('2908.00', Converter::toToman('0.01', Currency::USD, '290700.5', 1), 'any fraction of a Toman is a Toman more');
    }

    public function testBitcoinsEightDecimalsAtTensOfBillionsComeOutExact(): void
    {
        // 0.00012345 BTC at 13,828,245,455.12345678 Toman: 1,707,096.90… — up to the next Toman, then the thousand.
        self::assertSame('1707097.00', Converter::toToman('0.00012345', Currency::BTC, '13828245455.12345678', 1));
        self::assertSame('1708000.00', Converter::toToman('0.00012345', Currency::BTC, '13828245455.12345678', 1000));
        self::assertSame('13828245456.00', Converter::toToman('1.00000000', Currency::BTC, '13828245455.12345678', 1));
        self::assertSame('0.00012346', Converter::fromToman('1707097', Currency::BTC, '13828245455.12345678'), 'and back: up to the satoshi');
    }

    public function testZeroIsZeroBothWays(): void
    {
        self::assertSame('0.00', Converter::toToman('0', Currency::USD, '290700', 1000));
        self::assertSame('0.00', Converter::fromToman('0', Currency::USD, '290700'));
        self::assertSame('0.00000000', Converter::fromToman('0.00', Currency::BTC, '13828245455'));
    }

    public function testTomanAskedInACurrencyRoundsUpToItsScaleNeverACentShort(): void
    {
        self::assertSame('5.00', Converter::fromToman('1478495', Currency::USDT, '295699'), 'exact: five Tether');
        self::assertSame('5.01', Converter::fromToman('1478496', Currency::USDT, '295699'), 'a Toman more is a cent more');
        self::assertSame('3.4400', Converter::fromToman('787.3472', Currency::TON, '228.88'), 'four places for TON, exactly');
        self::assertSame('3.4401', Converter::fromToman('787.3473', Currency::TON, '228.88'));
        self::assertSame('17.48', Converter::fromToman('5000000', Currency::USD, '286200.12345678'), 'a rate with decimals: 17.4702…, up');
        // Never short: what is asked, back at the rate, covers the Toman.
        foreach (['1', '999', '1478494', '5000000', '123456789.99'] as $toman) {
            $asked = Converter::fromToman($toman, Currency::USDT, '295699.5');
            self::assertGreaterThanOrEqual(0, bccomp(bcmul($asked, '295699.5', 4), $toman, 4), $toman);
            self::assertLessThan(0, bccomp(bcmul(bcsub($asked, '0.01', 2), '295699.5', 4), $toman, 4), "{$toman}: a cent less would be short");
        }
    }

    public function testTomanPassesAsItIs(): void
    {
        self::assertSame('120000.00', Converter::toToman('120000', Currency::IRT, 'ignored', 1000), 'no rate, no step');
        self::assertSame('120001', Converter::fromToman('120000.40', Currency::IRT, 'ignored'), 'whole Toman, rounded up');
        self::assertSame('120000', Converter::fromToman('120000.00', Currency::IRT, 'ignored'));
    }

    public function testWhatIsNoAmountOrNoRateIsTheCallersMistake(): void
    {
        foreach ([['-5', '295699', 1000], ['5', '0', 1000], ['5', '-1', 1000], ['5', '295699', 0], ['1e3', '295699', 1000], ['', '295699', 1000]] as [$amount, $rate, $step]) {
            try {
                Converter::toToman($amount, Currency::USDT, $rate, $step);
                self::fail("{$amount} at {$rate} by {$step} was converted");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        Converter::fromToman('100', Currency::USD, '0.00');
    }

    public function testAnAmountTypedInACurrencyIsReadToItsScaleOrRefused(): void
    {
        self::assertSame('5.00', Converter::amount('5', Currency::USD));
        self::assertSame('5.25', Converter::amount('۵٫۲۵', Currency::USD), 'Persian digits and the Persian point');
        self::assertSame('1250.50', Converter::amount('1,250.5', Currency::EUR), 'thousands separated');
        self::assertSame('0.00012345', Converter::amount('0.00012345', Currency::BTC));
        self::assertSame('3.5000', Converter::amount(3.5, Currency::TON), 'a JSON number');
        self::assertSame('5.00', Converter::amount('5.000', Currency::USD), 'a zero past the scale is no decimal');
        self::assertSame('999999999.00', Converter::amount('999999999', Currency::USDT));
        self::assertSame('150000', Converter::amount('150000', Currency::IRT));

        foreach (['0', '0.00', '-5', '5.001', '1000000000', 'abc', '', '5 USD', '1e3', '5,5'] as $typed) {
            self::assertNull(Converter::amount($typed, Currency::USD), $typed);
        }
        self::assertNull(Converter::amount('0.000000001', Currency::BTC), 'past a satoshi');
        self::assertNull(Converter::amount('1.5', Currency::IRT), 'no fraction of a Toman');
        self::assertNull(Converter::amount(true, Currency::USD));
    }

    public function testTheCatalogHasEachCurrencysScaleKindAndWords(): void
    {
        self::assertSame(['IRT' => 0, 'USD' => 2, 'EUR' => 2, 'GBP' => 2, 'AED' => 2, 'TRY' => 2, 'USDT' => 2, 'USDC' => 2, 'BTC' => 8, 'ETH' => 8, 'TRX' => 2, 'TON' => 4, 'LTC' => 8, 'DOGE' => 2, 'XTR' => 0], array_combine(array_column(Currency::cases(), 'value'), array_map(static fn(Currency $c): int => $c->scale(), Currency::cases())));
        self::assertSame([CurrencyKind::Base, CurrencyKind::Fiat, CurrencyKind::Crypto], [Currency::IRT->kind(), Currency::AED->kind(), Currency::USDT->kind()]);
        self::assertSame(['تومان', 'دلار آمریکا', 'تتر', 'بیت‌کوین'], [Currency::IRT->title(), Currency::USD->title(), Currency::USDT->title(), Currency::BTC->title()], 'the dollar and Tether are two currencies');
        self::assertSame(['$', '₺', 'USDT', 'AED'], [Currency::USD->symbol(), Currency::TRY->symbol(), Currency::USDT->symbol(), Currency::AED->symbol()]);
        self::assertNotContains(Currency::IRT, Currency::foreign());
        self::assertCount(13, Currency::foreign());
        self::assertSame([Currency::IRT, ...Currency::foreign()], Currency::catalog());
        foreach (Currency::cases() as $currency) {
            self::assertDoesNotMatchRegularExpression('/[\x{064B}-\x{065F}\x{06C0}]/u', $currency->title(), 'plain Persian: no diacritics, no «ۀ»');
        }
    }

    /** Renamed by its network in June 2026: read by its new name, stored by the old one. */
    public function testTonsCoinIsGramToWhoReadsIt(): void
    {
        self::assertSame(['TON', 'GRAM', 'GRAM', 'گرام'], [Currency::TON->value, Currency::TON->symbol(), Currency::TON->unit(), Currency::TON->title()]);
    }

    public function testTheTelegramStarIsAskedInButIsNoneOfTheCatalog(): void
    {
        self::assertNotContains(Currency::XTR, Currency::catalog());
        self::assertSame([CurrencyKind::InApp, false, 'Stars', 'USD'], [Currency::XTR->kind(), Currency::XTR->isListed(), Currency::XTR->unit(), Currency::USD->unit()]);
        self::assertSame([null, null, Currency::USD, Currency::IRT], [Currency::listed('XTR'), Currency::listed('nope'), Currency::listed('USD'), Currency::listed('IRT')]);
        self::assertSame(['39', '1'], [Converter::fromToman('50000', Currency::XTR, '1300'), Converter::fromToman('1', Currency::XTR, '1300')], 'whole Stars, rounded up');
    }
}

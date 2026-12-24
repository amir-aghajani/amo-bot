<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\LocalTime;
use App\Support\Persian;
use PHPUnit\Framework\TestCase;

final class PersianTest extends TestCase
{
    protected function tearDown(): void
    {
        LocalTime::use(\Tests\TestCase::ZONE);

        parent::tearDown();
    }

    public function testMinutesReadLikePeopleSayThem(): void
    {
        self::assertSame('۳۰ دقیقه', Persian::minutes(30));
        self::assertSame('۱ ساعت', Persian::minutes(60));
        self::assertSame('۱ ساعت و ۳۰ دقیقه', Persian::minutes(90));
        self::assertSame('۲ ساعت', Persian::minutes(120));
        self::assertSame('۱ روز', Persian::minutes(1440));
        self::assertSame('۲۵ ساعت', Persian::minutes(1500));
        self::assertSame('۰ دقیقه', Persian::minutes(0));
    }

    public function testDigitsGoBothWays(): void
    {
        self::assertSame('۱۲۳', Persian::digits(123));
        self::assertSame('123', Persian::latinDigits('۱۲۳'));
        self::assertSame('123', Persian::latinDigits('١٢٣'));
        self::assertSame('1,234.5', Persian::latinDigits('۱٬۲۳۴٫۵'), 'the Persian thousands mark is a comma, its decimal mark a point');
        self::assertSame('1,5', Persian::latinDigits('۱٬۵'), 'never dropped: «۱٬۵» is no 15');
    }

    public function testAnArabicKeyboardsLettersArePersianOnes(): void
    {
        self::assertSame('یک میلیون', Persian::letters('يك ميليون'));
        self::assertSame('یک کد', Persian::letters('یک کد'), 'Persian ones as they are');
    }

    public function testANumberIsGroupedInThousandsWithPersianDigits(): void
    {
        self::assertSame('۱٬۲۳۴٬۵۶۷', Persian::number(1234567));
        self::assertSame('۱۳', Persian::number(12.5), 'whole, rounded');
        self::assertSame('۰', Persian::number(0));
    }

    public function testADecimalKeptAsTextIsShownWithEveryDigitItHas(): void
    {
        self::assertSame(
            ['۲۹۶٬۱۱۲', '۱۳٬۸۶۵٫۱', '۰٫۰۰۰۰۰۰۰۱', '۰', '۰', '۹۹۹', '۱٬۰۰۰', '۱۲٬۳۴۵٬۶۷۸٬۹۰۱٬۲۳۴٬۵۶۷٬۸۹۰'],
            array_map(Persian::decimal(...), ['296112', '13865.10', '0.00000001', '0', '000.00', '999', '1000', '12345678901234567890']),
        );
    }

    public function testAPercentAndAChoiceInWords(): void
    {
        self::assertSame(['۲۰٪', '۰٪', '۱٬۰۰۰٪'], [Persian::percent(20), Persian::percent(0), Persian::percent(1000)]);
        self::assertSame(['۳٫۱٪', '۳٪', '۱۰٪', '۰٫۰۵٪'], array_map(Persian::percent(...), ['3.10', '3.00', '10', '0.05']), 'kept as text');
        self::assertSame(['', 'الف', 'الف یا ب', 'الف، ب یا ج'], [Persian::either([]), Persian::either(['الف']), Persian::either(['الف', 'ب']), Persian::either(['الف', 'ب', 'ج'])]);
    }

    public function testDatesAreJalali(): void
    {
        $date = new \DateTimeImmutable('2026-09-19 14:05:00', new \DateTimeZone('UTC'));

        self::assertSame('۲۸ شهریور ۱۴۰۵', Persian::date($date));
        self::assertSame('۲۸ شهریور ۱۴۰۵، ۱۷:۳۵', Persian::date($date, withTime: true), "on the shop's clock, in Tehran");
        self::assertSame('۱ فروردین ۱۴۰۵', Persian::date(new \DateTimeImmutable('2026-03-21')), 'Nowruz');
        self::assertSame('۳۰ اسفند ۱۴۰۳', Persian::date(new \DateTimeImmutable('2025-03-20')), 'the leap day before it');
        self::assertSame('—', Persian::date(null, withTime: true), 'a row without its time');
    }

    public function testAJalaliDateIsReadBack(): void
    {
        self::assertSame([2026, 3, 21], Persian::gregorian(1405, 1, 1), 'Nowruz');
        self::assertSame([2025, 3, 20], Persian::gregorian(1403, 12, 30), 'a leap year\'s last day');
        foreach ([[1404, 12, 30], [1405, 7, 31], [1405, 13, 1], [1405, 0, 1], [1405, 1, 32], [1405, 1, 0]] as $none) {
            self::assertNull(Persian::gregorian(...$none), implode('/', $none));
        }

        // Every day of forty years, there and back.
        $utc = new \DateTimeZone('UTC');
        for ($day = new \DateTimeImmutable('2000-01-01', $utc); $day < new \DateTimeImmutable('2040-01-01', $utc); $day = $day->modify('+1 day')) {
            self::assertSame($day->format('Y-n-j'), implode('-', Persian::gregorian(...Persian::jalali($day)) ?? []));
        }
    }

    public function testADateReadsInTheShopsZone(): void
    {
        // 21:00 UTC on 5 October is already the 6th in Tehran (+03:30).
        $moment = new \DateTimeImmutable('2026-10-05 21:00:00', new \DateTimeZone('UTC'));

        LocalTime::use('UTC');
        self::assertSame('۱۳ مهر ۱۴۰۵، ۲۱:۰۰', Persian::date($moment, withTime: true));

        LocalTime::use('Asia/Tehran');
        self::assertSame('۱۴ مهر ۱۴۰۵، ۰۰:۳۰', Persian::date($moment, withTime: true));

        LocalTime::use('Not/A_Zone');
        self::assertSame('UTC', LocalTime::zone()->getName(), 'a zone PHP does not know reads as UTC');
    }
}

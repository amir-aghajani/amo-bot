<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Persian digits, durations and Jalali dates for what the PHP side words for people (the bot, error messages). The
 * panels have their own in lib/format.ts.
 */
final class Persian
{
    private const DIGITS = ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹'];

    private const JALALI_MONTHS = ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'];

    /** Replace ASCII digits with Persian ones. */
    public static function digits(string|int|float $value): string
    {
        return strtr((string) $value, self::DIGITS);
    }

    /**
     * The reverse for user input: Persian and Arabic-Indic digits become ASCII, the Persian decimal mark a point and the
     * thousands mark a comma — never dropped: «۱٬۵» is no 15. A number is read from it by Input alone.
     */
    public static function latinDigits(string $value): string
    {
        return strtr($value, array_flip(self::DIGITS) + ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '٬' => ',']);
    }

    /** An Arabic keyboard's «ي» and «ك» as Persian «ی» and «ک»: how typed words are kept and matched. */
    public static function letters(string $text): string
    {
        return strtr($text, ['ي' => 'ی', 'ك' => 'ک']);
    }

    /** "۳۰ دقیقه", "۲ ساعت", "۱ ساعت و ۳۰ دقیقه", "۱ روز" — a duration given in minutes. */
    public static function minutes(int $minutes): string
    {
        $minutes = max(0, $minutes);
        if ($minutes >= 1440 && $minutes % 1440 === 0) {
            return self::digits(intdiv($minutes, 1440)) . ' روز';
        }

        $parts = [];
        if ($minutes >= 60) {
            $parts[] = self::digits(intdiv($minutes, 60)) . ' ساعت';
        }
        if ($minutes % 60 !== 0 || $parts === []) {
            $parts[] = self::digits($minutes % 60) . ' دقیقه';
        }

        return implode(' و ', $parts);
    }

    /** Thousands-separated integer with Persian digits: "۱۲٬۳۴۵". */
    public static function number(int|float $value): string
    {
        return self::digits(number_format($value, 0, '٫', '٬'));
    }

    /**
     * A decimal kept as text ("296112", "13865.10"), its whole part in groups of three and every decimal it has but the
     * zeros at its end («۱۳٬۸۶۵٫۱»): never through a float, nothing rounded away.
     */
    public static function decimal(string $decimal): string
    {
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');
        $whole = ltrim($whole, '0');
        $fraction = rtrim($fraction, '0');

        return self::digits(preg_replace('/(?<=[0-9])(?=(?:[0-9]{3})+\z)/', '٬', $whole === '' ? '0' : $whole) . ($fraction === '' ? '' : '٫' . $fraction));
    }

    /** A percent: "۲۰٪" — or one kept as decimal text, its point «٫» and no zeros after its fraction ("3.10" → "۳٫۱٪"). */
    public static function percent(int|string $percent): string
    {
        if (is_int($percent)) {
            return self::number($percent) . '٪';
        }

        return self::digits(str_replace('.', '٫', str_contains($percent, '.') ? rtrim(rtrim($percent, '0'), '.') : $percent)) . '٪';
    }

    /**
     * One of them, in words: "الف، ب یا ج".
     *
     * @param array<string> $words
     */
    public static function either(array $words): string
    {
        $last = (string) array_pop($words);

        return $words === [] ? $last : implode('، ', $words) . ' یا ' . $last;
    }

    /**
     * "۲۶ شهریور ۱۴۰۵" — Jalali date in the shop's zone (LocalTime), computed here so no PHP extension is required; "—"
     * for none (a row written outside AmoBot without its time).
     */
    public static function date(?\DateTimeInterface $date, bool $withTime = false): string
    {
        if ($date === null) {
            return '—';
        }
        [$year, $month, $day] = self::jalali($date);
        $text = self::digits($day) . ' ' . self::jalaliMonth($year, $month);

        return $withTime ? $text . '، ' . self::digits(LocalTime::of($date)->format('H:i')) : $text;
    }

    /**
     * The Jalali date of a moment in the shop's zone (LocalTime), as numbers.
     *
     * @return array{0: int, 1: int, 2: int} [year, month, day]
     */
    public static function jalali(\DateTimeInterface $date): array
    {
        $date = LocalTime::of($date);

        return self::toJalali((int) $date->format('Y'), (int) $date->format('n'), (int) $date->format('j'));
    }

    /** "مهر ۱۴۰۵" — a Jalali month (1–12) of a year. */
    public static function jalaliMonth(int $year, int $month): string
    {
        return self::JALALI_MONTHS[$month - 1] . ' ' . self::digits($year);
    }

    /**
     * The Gregorian date of a Jalali one, as numbers (toJalali()'s inverse); null for no real day (1404/12/30, of a
     * common year).
     *
     * @return array{0: int, 1: int, 2: int}|null [year, month, day]
     */
    public static function gregorian(int $year, int $month, int $day): ?array
    {
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31) {
            return null;
        }
        $jy = $year + 1595;
        $days = -355668 + (365 * $jy) + (intdiv($jy, 33) * 8) + intdiv(($jy % 33) + 3, 4) + $day + ($month < 7 ? ($month - 1) * 31 : (($month - 7) * 30) + 186);
        $gy = 400 * intdiv($days, 146097);
        $days %= 146097;
        if ($days > 36524) {
            $days--;
            $gy += 100 * intdiv($days, 36524);
            $days %= 36524;
            if ($days >= 365) {
                $days++;
            }
        }
        $gy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $gy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        // What is left is the day of that Gregorian year, from 0.
        $date = (new \DateTimeImmutable('2000-01-01'))->setDate($gy, 1, 1 + $days);
        $gregorian = [(int) $date->format('Y'), (int) $date->format('n'), (int) $date->format('j')];

        return self::toJalali(...$gregorian) === [$year, $month, $day] ? $gregorian : null;
    }

    /**
     * Gregorian → Jalali (the standard algorithm used by most Persian calendar libraries).
     *
     * @return array{0: int, 1: int, 2: int} [year, month, day]
     */
    private static function toJalali(int $gy, int $gm, int $gd): array
    {
        $gDaysInMonth = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];

        $gy2 = $gm > 2 ? $gy + 1 : $gy;
        $days = 355666 + (365 * $gy) + intdiv($gy2 + 3, 4) - intdiv($gy2 + 99, 100) + intdiv($gy2 + 399, 400) + $gd + $gDaysInMonth[$gm - 1];

        $jy = -1595 + (33 * intdiv($days, 12053));
        $days %= 12053;
        $jy += 4 * intdiv($days, 1461);
        $days %= 1461;

        if ($days > 365) {
            $jy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }

        if ($days < 186) {
            $jm = 1 + intdiv($days, 31);
            $jd = 1 + ($days % 31);
        } else {
            $jm = 7 + intdiv($days - 186, 30);
            $jd = 1 + (($days - 186) % 30);
        }

        return [$jy, $jm, $jd];
    }
}

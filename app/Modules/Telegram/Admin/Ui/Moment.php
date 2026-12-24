<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Admin\Ui;

use App\Support\LocalTime;
use App\Support\Persian;
use App\Support\Text;
use Illuminate\Support\Carbon;

/**
 * A moment as the bot's forms take one — an end of a discount's window, an agency's end —: a Jalali day typed as the
 * panel's form takes one («1405/07/20», Persian digits too) and an hour after it if wanted («1405/07/20 18»,
 * «… ساعت ۱۸:۳۰»), on the shop's clock — kept in a draft as the panels send it ("2026-10-12T18:00", LocalTime::MOMENT),
 * said back as the bot says dates.
 */
final class Moment
{
    /** A typed year from here on is a Gregorian one («2027/03/20»), never a Jalali year. */
    private const GREGORIAN_FROM = 1900;

    /** What either end of a window takes, for its question: a day typed alone is taken at `$hour` (parse()). */
    public static function hint(int $hour): string
    {
        return 'تاریخ شمسی را بنویسید و اگر خواستید، ساعت را هم بعد از آن؛ بدون ساعت، ' . Persian::digits(sprintf('%02d:00', $hour)) . ' همان روز حساب می‌شود، به وقت فروشگاه.';
    }

    /** A typed day (and hour) as the API takes it; null for text that is no real Jalali day. `$hour` stands in for none typed. */
    public static function parse(string $typed, int $hour): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', Persian::latinDigits(Text::undirected($typed))) ?? '');
        if (preg_match('~^(\d{4})[/.\-](\d{1,2})[/.\-](\d{1,2})(?: (?:ساعت ?)?(\d{1,2})(?:[:.](\d{2}))?)?\z~u', $text, $match) !== 1) {
            return null;
        }
        $date = (int) $match[1] >= self::GREGORIAN_FROM ? null : Persian::gregorian((int) $match[1], (int) $match[2], (int) $match[3]);
        $hour = ($match[4] ?? '') !== '' ? (int) $match[4] : $hour;
        $minute = ($match[5] ?? '') !== '' ? (int) $match[5] : 0;

        return $date === null || $hour > 23 || $minute > 59
            ? null
            : (new \DateTimeImmutable('now', LocalTime::zone()))->setDate(...$date)->setTime($hour, $minute)->format(LocalTime::MOMENT);
    }

    /** A moment the panel answered (ISO 8601) as a draft keeps it, on the shop's clock; null for none. */
    public static function fromIso(mixed $iso): ?string
    {
        if (!is_string($iso) || $iso === '') {
            return null;
        }

        try {
            return LocalTime::of(Carbon::parse($iso))->format(LocalTime::MOMENT);
        } catch (\Throwable) {
            return null;
        }
    }

    /** A draft's moment in words: «۲۰ مهر ۱۴۰۵، ۱۸:۰۰». */
    public static function words(string $moment): string
    {
        $parsed = \DateTimeImmutable::createFromFormat(LocalTime::MOMENT, $moment, LocalTime::zone());

        return $parsed === false ? Persian::digits($moment) : Persian::date($parsed, true);
    }

    /** A draft's moment as it is typed back (its question's value now): «۱۴۰۵/۰۷/۲۰ ۱۸:۰۰». */
    public static function typed(string $moment): string
    {
        $parsed = \DateTimeImmutable::createFromFormat(LocalTime::MOMENT, $moment, LocalTime::zone());
        if ($parsed === false) {
            return Persian::digits($moment);
        }
        [$year, $month, $day] = Persian::jalali($parsed);

        return Persian::digits(sprintf('%04d/%02d/%02d %s', $year, $month, $day, $parsed->format('H:i')));
    }

    /** What a moment looks like typed, a week from now at 18: its question's example. */
    public static function example(): string
    {
        $then = LocalTime::of(Carbon::now())->modify('+7 days');
        [$year, $month, $day] = Persian::jalali($then);

        return Persian::digits(sprintf('%04d/%02d/%02d 18', $year, $month, $day));
    }

    /** `$days` from now on the shop's clock, at the next whole hour: a quick end of a window. */
    public static function inDays(int $days): string
    {
        $then = LocalTime::of(Carbon::now())->modify("+{$days} days");
        if ((int) $then->format('i') > 0 || (int) $then->format('s') > 0) {
            $then = $then->modify('+1 hour');
        }

        return $then->setTime((int) $then->format('H'), 0)->format(LocalTime::MOMENT);
    }
}

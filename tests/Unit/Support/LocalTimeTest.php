<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Core\Database\DateRange;
use App\Core\Scheduling\Scheduler;
use App\Support\LocalTime;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The shop's clock: when its day began, and a moment the panels send read on it — both in UTC. */
final class LocalTimeTest extends TestCase
{
    protected function tearDown(): void
    {
        LocalTime::use(\Tests\TestCase::ZONE);
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testTodayBeganAtTheShopsMidnight(): void
    {
        LocalTime::use('Asia/Tehran');
        Carbon::setTestNow('2026-10-13 21:00:00');

        self::assertSame('2026-10-13 20:30:00', LocalTime::midnight()->format('Y-m-d H:i:s'), 'half past nine in UTC is already the 14th in Tehran');
        self::assertSame('UTC', LocalTime::midnight()->getTimezone()->getName());
        self::assertSame('2026-10-12 20:30:00', LocalTime::midnight(new \DateTimeImmutable('2026-10-13 20:29:59', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'), 'a moment of its own');

        LocalTime::use('UTC');
        self::assertSame('2026-10-13 00:00:00', LocalTime::midnight()->format('Y-m-d H:i:s'));
    }

    /**
     * A day begins at its first moment, whatever moment of it is asked about, ends where the next begins, and is the same
     * day to all that work by it (DateRange, Scheduler::timeOfDay()). Past years' dates: the rules of a zone's years to
     * come may change.
     */
    #[DataProvider('daysTheClockMoves')]
    public function testADayBeginsAtItsFirstMomentOnANightTheClockMoves(string $zone, string $day, string $begins, string $ends): void
    {
        LocalTime::use($zone);
        $of = static fn(string $at): \DateTimeImmutable => new \DateTimeImmutable($at, new \DateTimeZone('UTC'));
        $said = static fn(?Carbon $at): ?string => $at?->format('Y-m-d H:i:s e');

        // Its first second, its last, and every half hour between: the hour the clock repeats, both times.
        for ($at = $of($begins); $at < $of($ends); $at = $at->modify('+30 minutes')) {
            self::assertSame("{$begins} UTC", $said(LocalTime::midnight($at)), $at->format('H:i') . ' UTC');
        }
        self::assertSame("{$begins} UTC", $said(LocalTime::midnight($of($ends)->modify('-1 second'))));
        self::assertSame("{$ends} UTC", $said(LocalTime::midnight($of($ends))), 'the next day begins where it ends');
        self::assertSame("{$ends} UTC", $said(LocalTime::midnight($of($begins), 1)));
        self::assertSame("{$begins} UTC", $said(LocalTime::midnight($of($ends), -1)));
        self::assertSame("{$begins} UTC", $said(LocalTime::midnight($of($ends)->modify('+30 days'), -31)), 'counted by the calendar');

        $range = DateRange::of($day, $day);
        self::assertSame(["{$begins} UTC", "{$ends} UTC"], [$said($range->from), $said($range->until)]);
        self::assertSame($of($begins)->getTimestamp(), Scheduler::timeOfDay($day, 0, LocalTime::zone()));
    }

    /** @return iterable<string, array{string, string, string, string}> The zone, the day, when it begins and ends (UTC) */
    public static function daysTheClockMoves(): iterable
    {
        yield 'Havana, 01:00 back to 00:00: midnight twice' => ['America/Havana', '2024-11-03', '2024-11-03 04:00:00', '2024-11-04 05:00:00'];
        yield 'the Azores, 01:00 back to 00:00: midnight twice' => ['Atlantic/Azores', '2024-10-27', '2024-10-27 00:00:00', '2024-10-28 01:00:00'];
        yield 'Havana, 00:00 on to 01:00: no midnight' => ['America/Havana', '2024-03-10', '2024-03-10 05:00:00', '2024-03-11 04:00:00'];
        yield 'Cairo, 00:00 on to 01:00: no midnight' => ['Africa/Cairo', '2024-04-26', '2024-04-25 22:00:00', '2024-04-26 21:00:00'];
        yield 'Cairo, 24:00 back to 23:00: the day before is an hour longer' => ['Africa/Cairo', '2024-10-31', '2024-10-30 21:00:00', '2024-10-31 22:00:00'];
        yield 'Berlin, 03:00 back to 02:00: midnight untouched' => ['Europe/Berlin', '2024-10-27', '2024-10-26 22:00:00', '2024-10-27 23:00:00'];
        yield 'Tehran, no change' => ['Asia/Tehran', '2024-10-27', '2024-10-26 20:30:00', '2024-10-27 20:30:00'];
    }

    /** The last day a date may name still ends where the next begins: whoever keeps it refuses it as too late, or reads up to it. */
    public function testTheLastDayADateMayNameHasAnEndToo(): void
    {
        foreach (['Asia/Tehran' => '9999-12-31T20:30:00', 'UTC' => '+10000-01-01T00:00:00', 'America/Havana' => '+10000-01-01T05:00:00'] as $zone => $ends) {
            LocalTime::use($zone);

            $until = DateRange::of('', '9999-12-31')->until;
            self::assertInstanceOf(Carbon::class, $until);
            self::assertSame($ends, $until->format('x-m-d\TH:i:s'), $zone);
            self::assertTrue(LocalTime::tooLate($until));
            self::assertEquals($until, LocalTime::midnight($until), 'and that day begins there');
            self::assertEquals($until, LocalTime::midnight(LocalTime::dayStart('9999-12-31'), 1));

            $range = DateRange::of(LocalTime::LAST_DAY, LocalTime::LAST_DAY);
            self::assertEquals(LocalTime::last(), $range->until, "{$zone}: the end of the last day the shop keeps");
            self::assertFalse(LocalTime::tooLate($range->until ?? LocalTime::last()));
        }
    }

    public function testTheOffsetsOfARangeAreTheOneItBeginsWithAndEveryChangeOnTheWay(): void
    {
        [$from, $to] = [new \DateTimeImmutable('2026-10-20 00:00:00 UTC'), new \DateTimeImmutable('2026-10-26 00:00:00 UTC')];
        $begins = $from->getTimestamp();

        foreach (['Asia/Tehran' => 12600, '+03:30' => 12600, 'UTC' => 0] as $zone => $offset) {
            LocalTime::use($zone);
            self::assertSame([['from' => $begins, 'offset' => $offset]], LocalTime::offsets($from, $to), "{$zone} never changes its clock");
        }
        LocalTime::use('Europe/Berlin');
        self::assertSame(
            [['from' => $begins, 'offset' => 7200], ['from' => strtotime('2026-10-25 01:00:00 UTC'), 'offset' => 3600]],
            LocalTime::offsets($from, $to),
        );
    }

    public function testAMomentThePanelsSendIsReadOnTheShopsClock(): void
    {
        LocalTime::use('Asia/Tehran');

        foreach (['2026-03-20T18:00', ' ۲۰۲۶-۰۳-۲۰T۱۸:۰۰ '] as $sent) {
            $moment = LocalTime::moment($sent);
            self::assertInstanceOf(Carbon::class, $moment, $sent);
            self::assertSame(['2026-03-20 14:30:00', 'UTC'], [$moment->format('Y-m-d H:i:s'), $moment->getTimezone()->getName()], 'six in the evening in Tehran; Persian digits and spaces around too');
        }
        foreach ([null, '', '  '] as $blank) {
            self::assertNull(LocalTime::moment($blank), 'none: ' . var_export($blank, true));
        }
        self::assertSame('2028-02-29 06:30:00', (LocalTime::moment('2028-02-29T10:00') ?: null)?->format('Y-m-d H:i:s'), 'a leap day');
        foreach (['2026-02-29T10:00', '2026-03-20T24:00', '2026-03-20T18:60', '2026-13-01T10:00', "2026-03-20T18:00\n2026", '2026-02-30T10:00','2026-03-20', '2026-03-20 18:00', '2026-03-20T18:00:00', 1774018800, ['2026-03-20T18:00']] as $refused) {
            self::assertFalse(LocalTime::moment($refused), 'refused: ' . var_export($refused, true));
        }
    }

    /** An end typed past LAST_DAY is too late on any shop's clock, and the last it may be is one MySQL's TIMESTAMP keeps. */
    public function testAMomentPastTheLastDayIsTooLateOnAnyClock(): void
    {
        $timestampEnds = new \DateTimeImmutable('2038-01-19 03:14:07', new \DateTimeZone('UTC'));
        foreach (['Asia/Tehran', 'Pacific/Kiritimati', 'Etc/GMT+12', 'UTC'] as $zone) {
            LocalTime::use($zone);
            $last = LocalTime::moment(LocalTime::LAST_DAY . 'T23:59');
            $next = LocalTime::moment('2038-01-18T00:01');
            self::assertInstanceOf(Carbon::class, $last);
            self::assertInstanceOf(Carbon::class, $next);

            self::assertFalse(LocalTime::tooLate($last), "{$zone}: the last day's last minute");
            self::assertTrue($last < $timestampEnds, "{$zone}: kept before the TIMESTAMP ends");
            self::assertTrue(LocalTime::tooLate($next), "{$zone}: the next day");
            self::assertTrue(LocalTime::tooLate(new \DateTimeImmutable('9999-12-31 00:00')));
            self::assertFalse(LocalTime::tooLate(new \DateTimeImmutable('2026-10-16 12:00')));
        }

        LocalTime::use('Asia/Tehran');
        self::assertSame('زمان پایان نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد', LocalTime::tooLateFor('زمان پایان'));
    }
}

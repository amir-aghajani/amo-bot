<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\WgDashboard;

use App\Modules\Providers\Drivers\WgDashboard\PanelClock;
use App\Modules\Providers\Drivers\WgDashboard\PeerJob;
use App\Modules\Providers\Drivers\WgDashboard\PeerRecord;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardApiException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a quota and an end are written as on a panel that keeps neither: the values of its jobs, of which one it cannot
 * read stops them all; an end by the clock of its host, whatever zone that is in; and the shop's own record in a peer's
 * notes.
 */
final class PeerLimitsTest extends TestCase
{
    /** What Python's float() takes of plain digits: the panel compares its own GiB with it. */
    private const FLOAT = '/^\d+(\.\d+)?$/D';

    /** What Python's strptime() takes as `%Y-%m-%d %H:%M:%S`. */
    private const STRPTIME = '/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01]) ([01]\d|2[0-3]):[0-5]\d:[0-5]\d$/D';

    public function testAQuotaIsPlainGibibytesThatReadBackToTheByte(): void
    {
        foreach ([1 => '0.0000000009', 1023 => null, 1 << 30 => '1', 30 << 30 => '30', (30 << 30) + 1 => '30.0000000009', 3 << 29 => '1.5', 10 ** 15 => null, 1 << 52 => '4194304'] as $bytes => $value) {
            $job = PeerJob::quota($bytes);
            self::assertMatchesRegularExpression(self::FLOAT, $job->value);
            self::assertSame($bytes, $job->bytes());
            if ($value !== null) {
                self::assertSame($value, $job->value);
            }
        }
        self::assertMatchesRegularExpression(self::FLOAT, PeerJob::quota(PHP_INT_MAX)->value);
    }

    public function testAnEndIsAMomentTheCalendarHas(): void
    {
        self::assertSame('2028-02-29 23:59:59', PeerJob::end('2028-02-29 23:59:59')->value);
        foreach (['', '2027-02-29 12:00:00', '2027-13-01 00:00:00', '2027-01-01 24:00:00', '2027-01-01T00:00:00', '2027-01-01', '12027-01-01 00:00:00', "2027-01-01 00:00:00\n", '-001-01-01 00:00:00'] as $value) {
            $refused = false;
            try {
                PeerJob::end($value);
            } catch (\InvalidArgumentException) {
                $refused = true;
            }
            self::assertTrue($refused, "«{$value}» would stop every job of the panel");
        }
    }

    public function testAJobSaysWhatItIsAndGoesByAnIdTheShopKnows(): void
    {
        $job = PeerJob::quota(1 << 30);
        self::assertSame(['JobID' => $job->id, 'Field' => 'total_data', 'Operator' => 'lgt', 'Value' => '1', 'Action' => 'restrict'], $job->fields());
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}\z/', $job->mark());
        self::assertNotSame($job->id, PeerJob::quota(1 << 30)->id);
        self::assertSame($job, PeerJob::marked([PeerJob::quota(1), $job], PeerJob::QUOTA, $job->mark()));
        self::assertNull(PeerJob::marked([$job], PeerJob::QUOTA, ''));
    }

    /**
     * The days of this century are of years whose clock changes PHP's own zone files work out from each zone's rule; the
     * older ones of years whose changes every zone file lists, as a host's own files list every year's — PHP gives the
     * two differently (PanelClock::latest()), and the suite is held to both wherever it runs.
     *
     * @return iterable<string, array{string, string, string}> A zone, the day the clock is measured, and the ends to try from
     */
    public static function zones(): iterable
    {
        foreach (['UTC', 'Europe/Amsterdam', 'Europe/London', 'Asia/Tehran', 'America/New_York', 'Asia/Kathmandu', 'Australia/Sydney', 'Asia/Dubai', 'America/Santiago'] as $zone) {
            foreach (['2026-12-28T12:00:00Z', '2026-07-15T12:00:00Z', '2026-10-24T23:30:00Z', '1990-01-15T12:00:00Z', '1994-12-28T12:00:00Z', '2001-07-15T12:00:00Z'] as $day) {
                yield "{$zone}, on {$day}" => [$zone, $day, $day];
            }
        }
    }

    /** No paid hour is lost: in none of these zones does the panel's clock pass the time written before the end sold, nor two hours after it. */
    #[DataProvider('zones')]
    public function testAJobNeverRunsBeforeTheEndSoldAndAtMostAnHourOrSoAfterIt(string $zone, string $measured, string $from): void
    {
        $host = new \DateTimeZone($zone);
        $at = (new \DateTimeImmutable($measured))->getTimestamp();
        $local = static fn(int $instant): string => (new \DateTimeImmutable("@{$instant}"))->setTimezone($host)->format('Y-m-d H:i:s');
        // Its clock is 40 seconds from the shop's.
        $clock = PanelClock::measured($local($at + 40), $at, $at);
        self::assertNotNull($clock);
        self::assertSame($host->getOffset(new \DateTimeImmutable("@{$at}")), $clock->offset);

        $start = (new \DateTimeImmutable($from))->getTimestamp();
        // Through the days of every clock change of a year, half an hour at a time; the rest of it five days at a time.
        $ends = range($start + 3600, $start + 366 * 86400, 5 * 86400);
        foreach ($host->getTransitions($start, $start + 366 * 86400) ?: [] as $change) {
            array_push($ends, ...range(max($start + 1, $change['ts'] - 10800), $change['ts'] + 10800, 1800));
        }
        foreach ($ends as $end) {
            $value = $clock->local($end);
            self::assertMatchesRegularExpression(self::STRPTIME, $value);
            foreach ([1, 1799, 3599] as $before) {
                self::assertLessThanOrEqual($value, $local($end - $before), "{$before}s before " . gmdate('c', $end));
            }
            self::assertGreaterThan($value, $local($end + 7201), 'after ' . gmdate('c', $end));
        }
    }

    /**
     * A clock put back at the end's own second showed an hour more just before it. PHP gives that change or leaves it
     * out by the zone files it reads (PanelClock::latest()): 1990's is listed in every zone file, 2027's is worked out
     * from the zone's rule by PHP's own files and listed in a system's.
     *
     * @return iterable<string, array{string, string, string}> The day the clock is measured, the end, and the time written
     */
    public static function endsAsTheClockGoesBack(): iterable
    {
        yield 'a change every zone file lists' => ['1990-01-15T12:00:00Z', '1990-10-28T01:00:00Z', '1990-10-28 02:00:00'];
        yield 'a change PHP\'s own files work out' => ['2026-12-28T12:00:00Z', '2027-10-31T01:00:00Z', '2027-10-31 02:00:00'];
    }

    #[DataProvider('endsAsTheClockGoesBack')]
    public function testAnEndAtTheSecondLondonsClockGoesBackIsWrittenByTheHourBeforeIt(string $measured, string $end, string $written): void
    {
        $at = strtotime($measured) ?: 0;
        $clock = PanelClock::measured(gmdate('Y-m-d H:i:s', $at), $at, $at);

        self::assertSame(0, $clock?->offset);
        self::assertSame($written, $clock->local(strtotime($end) ?: 0));
    }

    public function testAnEndBeforeAnyClockChangeIsExact(): void
    {
        $clock = PanelClock::measured('2026-12-28 13:00:01', strtotime('2026-12-28T12:00:00Z') ?: 0, strtotime('2026-12-28T12:00:00Z') ?: 0);
        self::assertSame('2027-01-27 13:00:00', $clock?->local(strtotime('2027-01-27T12:00:00Z') ?: 0));
        self::assertSame('2027-07-01 14:00:00', $clock->local(strtotime('2027-07-01T12:00:00Z') ?: 0), 'summer time, or an hour late where there is none');
        $tehran = PanelClock::measured('2026-12-28 15:29:59', strtotime('2026-12-28T12:00:00Z') ?: 0, strtotime('2026-12-28T12:00:00Z') ?: 0);
        self::assertSame('2027-07-01 15:30:00', $tehran?->local(strtotime('2027-07-01T12:00:00Z') ?: 0), 'no zone that far from UTC changes its clock');

        // The last end sold is one a job can say on any host, however far ahead its clock is.
        $ahead = PanelClock::measured('9998-01-01 14:00:00', strtotime('9998-01-01T00:00:00Z') ?: 0, 0);
        self::assertSame('9999-12-31 23:59:59', PeerJob::end((string) $ahead?->local(PeerRecord::LAST_END))->value);

        foreach (['', '2026-12-28', '2026-12-30 12:00:00', '2026-12-27 12:00:00', "2026-12-28 12:00:00\0", "2026-12-28 12:00:00\n", '2026-12-28 12:00', 'now', str_repeat('9', 20)] as $no) {
            self::assertNull(PanelClock::measured($no, strtotime('2026-12-28T12:00:00Z') ?: 0, 0), $no);
        }
        self::assertSame('2026-12-29 02:00:00', PanelClock::furthest(0)->local(strtotime('2026-12-28T12:00:00Z') ?: 0));
    }

    public function testARecordReadsBackAsItWasWritten(): void
    {
        $records = [
            new PeerRecord(0, null, PeerRecord::NEW),
            new PeerRecord(1 << 40, 1_800_000_000, PeerRecord::ON, '2027-01-15 09:00:00', 'aaaaaaaaaaaaaaaa', 'bbbbbbbbbbbbbbbb'),
            new PeerRecord(PHP_INT_MAX, 253_402_128_000, PeerRecord::OFF),
        ];
        foreach ($records as $record) {
            foreach ([null, '', '42 | amir', "سرویس\r\nامیر", 'a [shop:1 quota=5 end=never until=- jobs=-,- state=on] b', '[shop:oh'] as $comment) {
                $notes = $record->in('', $comment);
                self::assertStringNotContainsString("\n", $notes, 'one line, as the panel\'s field for it');
                self::assertEquals($record, PeerRecord::read($notes), $notes);
                self::assertSame($notes, $record->in($notes, null), 'written again, the notes are the same');
            }
        }
        self::assertStringEndsWith('] vip', $records[0]->in('vip', null));
        self::assertStringEndsWith('] new', $records[0]->in('vip', 'new'));
        self::assertNull(PeerRecord::read('vip [shop] shop:1'));
        self::assertFalse(PeerRecord::isIn(''));
        self::assertTrue(PeerRecord::isIn('x [shop:7'));
        self::assertTrue($records[1]->sellsAs(new PeerRecord(1 << 40, 1_800_000_000, PeerRecord::ON)));
        self::assertFalse($records[1]->sellsAs(new PeerRecord(1 << 40, 1_800_000_000, PeerRecord::OFF)));
    }

    public function testARecordBrokenByAHandIsRefused(): void
    {
        foreach (['[shop:1]', '[shop:1 quota=1', '[shop:2 quota=0 end=never until=- jobs=-,- state=on]', '[shop:1 quota=-1 end=never until=- jobs=-,- state=on]', '[shop:1 quota=0 end=2027-02-30T00:00:00Z until=- jobs=-,- state=on]', '[shop:1 quota=0 end=never until=- jobs=-,- state=paused]', '[shop:1 quota=0 end=2027-01-27T12:00:00Z until=2027-02-31T12:00:00 jobs=-,- state=on]', '[shop:1 quota=0 end=2027-01-27T12:00:00Z until=2027-01-27T25:00:00 jobs=-,- state=on]', '[shop:1 quota=0 end=2027-01-27T12:00:00Z until=0000-01-01T00:00:00 jobs=-,- state=on]', '[shop:1 quota=0 end=0000-01-01T00:00:00Z until=- jobs=-,- state=on]', '[shop:1 quota=0 end=9999-12-31T23:59:59Z until=- jobs=-,- state=on]'] as $notes) {
            $refused = false;
            try {
                PeerRecord::read($notes);
            } catch (WgDashboardApiException) {
                $refused = true;
            }
            self::assertTrue($refused, $notes);
        }
    }
}

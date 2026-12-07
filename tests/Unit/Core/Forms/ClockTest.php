<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Forms;

use App\Core\Forms\Fields\Clock;
use App\Core\Forms\Fields\FieldRefused;
use PHPUnit\Framework\TestCase;

/** A Clock: a time of the day typed as a clock is, kept "HH:MM" — and an hour kept alone before read on the dot. */
final class ClockTest extends TestCase
{
    public function testWhatIsTypedIsKeptAsTheServerAnswersIt(): void
    {
        $clock = self::clock();

        foreach (['09:30' => '09:30', '۹:۳۰' => '09:30', '9' => '09:00', ' 21.45 ' => '21:45', '۰۰:۰۵' => '00:05', '23:59' => '23:59'] as $typed => $kept) {
            self::assertSame($kept, $clock->read(['daily_report_time' => (string) $typed], null), "«{$typed}»");
        }
        self::assertSame('07:00', $clock->read(['daily_report_time' => 7], null), 'a bare number is an hour too');
    }

    public function testWhatIsNoTimeOfTheDayIsRefusedInItsWords(): void
    {
        $clock = self::clock();

        // Neither is what was typed a clock: true would read "1" (01:00), JSON's 21.30 "21.3" (21:03), 9.5 09:05.
        foreach (['24:00', '9:60', 'noon', '09:30:00', '-1', true, 21.30, 9.5, ['09:30']] as $typed) {
            try {
                $clock->read(['daily_report_time' => $typed], null);
                self::fail('«' . var_export($typed, true) . '» taken');
            } catch (FieldRefused $refused) {
                self::assertSame('ساعت را به شکل ۰۹:۳۰ بنویسید.', $refused->getMessage(), var_export($typed, true));
            }
        }

        $this->expectExceptionObject(new FieldRefused('ساعت گزارش را وارد کنید.'));
        $clock->read([], '09:30');
    }

    public function testAKeptHourReadsOnTheDotAndAnythingElseAsTheDefault(): void
    {
        $clock = self::clock();

        self::assertSame(['09:00', '00:00', '23:00', '18:30'], [$clock->cast(9), $clock->cast(0), $clock->cast(23), $clock->cast('18:30')]);
        foreach ([null, 24, -1, '24:00', '9:30', '7', 9.5, true, []] as $kept) {
            self::assertSame('06:15', $clock->cast($kept), var_export($kept, true));
        }
    }

    public function testItsDefaultIsATimeOfTheDay(): void
    {
        $this->expectException(\LogicException::class);
        new Clock('x', 'x', '25:00', 'x', 'x');
    }

    private static function clock(): Clock
    {
        return new Clock('daily_report_time', 'reports.daily_hour', '06:15', 'ساعت گزارش', 'ساعت را به شکل ۰۹:۳۰ بنویسید.');
    }
}

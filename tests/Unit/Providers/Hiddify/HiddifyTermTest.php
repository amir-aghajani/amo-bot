<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Hiddify;

use App\Modules\Providers\Drivers\Hiddify\HiddifyTerm;
use App\Modules\Providers\DTO\Expiry;
use PHPUnit\Framework\TestCase;

/**
 * A term both ways on Hiddify's calendar — whole days on the panel server's clock (Tehran on a usual install, UTC in
 * Docker) —: a deadline rounded up to the end of its day and never shorter than paid, read back as the midnight after
 * the last day, and that reading written again the same (a renewal on it stays exact); a term from the first connection
 * in whole days, rounded up; "never" as a term too long to end; and a deadline gone by written as a day gone by.
 */
final class HiddifyTermTest extends TestCase
{
    private const DAY = 86_400;

    public function testADeadlineIsItsLastDayOnThePanelsCalendarReadBackAsTheMidnightAfter(): void
    {
        $now = self::utc('2026-12-03 10:00:00');
        $deadline = self::utc('2027-01-02 10:00:00');

        // Tehran: 13:30 on Dec 3; the deadline is 13:30 on Jan 2 — the last usable day.
        self::assertSame(['start_date' => '2026-12-03', 'package_days' => 30], HiddifyTerm::toPanel(Expiry::at($deadline), $now, self::tehran()));
        $read = HiddifyTerm::fromPanel(['start_date' => '2026-12-03', 'package_days' => 30], $now, self::tehran())->deadline();
        self::assertSame('2027-01-02 20:30:00', $read?->format('Y-m-d H:i:s'), 'Jan 3 00:00 in Tehran, in UTC');
        self::assertSame('UTC', $read->getTimezone()->getName(), 'a moment as the shop keeps them');

        self::assertSame(['start_date' => '2026-12-03', 'package_days' => 30], HiddifyTerm::toPanel(Expiry::at($deadline), $now, self::zone('UTC')));
        self::assertSame('2027-01-03 00:00:00', HiddifyTerm::fromPanel(['start_date' => '2026-12-03', 'package_days' => 30], $now, self::zone('UTC'))->deadline()?->format('Y-m-d H:i:s'));
    }

    public function testTodayIsThePanelsDateNotTheShops(): void
    {
        // 22:00 UTC is 01:30 the next day in Tehran: that is the day Hiddify counts from.
        $now = self::utc('2026-12-03 22:00:00');

        self::assertSame(['start_date' => '2026-12-04', 'package_days' => 29], HiddifyTerm::toPanel(Expiry::at(self::utc('2027-01-02 10:00:00')), $now, self::tehran()));
        self::assertSame(['start_date' => '2026-12-03', 'package_days' => 30], HiddifyTerm::toPanel(Expiry::at(self::utc('2027-01-02 10:00:00')), $now, self::zone('UTC')));
    }

    public function testADeadlineOnTheStrokeOfMidnightComesBackAsItWent(): void
    {
        $now = self::utc('2026-12-03 10:00:00');
        $midnight = self::utc('2027-01-02 20:30:00'); // Jan 3 00:00 in Tehran

        $sent = HiddifyTerm::toPanel(Expiry::at($midnight), $now, self::tehran());

        self::assertSame(['start_date' => '2026-12-03', 'package_days' => 30], $sent, 'the second before it is Jan 2');
        self::assertEquals($midnight, HiddifyTerm::fromPanel($sent, $now, self::tehran())->deadline());
    }

    /**
     * Every deadline, in every zone Hiddify's installs set: never sooner than paid, at most a day later, and its reading
     * written again — the next day too — the same moment.
     */
    public function testNoDeadlineIsCutShortAndItsReadingIsAFixedPoint(): void
    {
        $now = self::utc('2026-12-03 10:00:00');
        foreach (['Asia/Tehran', 'UTC', 'Europe/Moscow', 'Asia/Shanghai'] as $name) {
            $zone = self::zone($name);
            for ($minutes = 7; $minutes < 4 * 24 * 60; $minutes += 37) {
                $deadline = $now->modify("+{$minutes} minutes");
                $read = HiddifyTerm::fromPanel(HiddifyTerm::toPanel(Expiry::at($deadline), $now, $zone), $now, $zone)->deadline();
                self::assertNotNull($read);
                self::assertGreaterThanOrEqual($deadline->getTimestamp(), $read->getTimestamp(), "{$name}: {$deadline->format('c')}");
                self::assertLessThan($deadline->getTimestamp() + self::DAY, $read->getTimestamp(), "{$name}: {$deadline->format('c')}");

                foreach ([$now, $now->modify('+1 day')] as $later) {
                    $again = HiddifyTerm::fromPanel(HiddifyTerm::toPanel(Expiry::at($read), $later, $zone), $later, $zone)->deadline();
                    self::assertEquals($read, $again, "{$name}: {$deadline->format('c')} written again");
                }
            }
        }
    }

    public function testADeadlineLaterTodayKeepsTheDayAndOneGoneByIsADayGoneBy(): void
    {
        $now = self::utc('2026-12-03 10:00:00');

        $later = HiddifyTerm::toPanel(Expiry::at(self::utc('2026-12-03 12:00:00')), $now, self::tehran());
        self::assertSame(['start_date' => '2026-12-03', 'package_days' => 0], $later, 'usable to the end of today');

        foreach (['an hour ago' => '2026-12-03 09:00:00', 'just now' => '2026-12-03 10:00:00', 'last month' => '2026-11-01 10:00:00'] as $case => $at) {
            $sent = HiddifyTerm::toPanel(Expiry::at(self::utc($at)), $now, self::tehran());
            self::assertLessThan(0, $sent['package_days'], "{$case}: 0 would keep today usable");
            $read = HiddifyTerm::fromPanel($sent, $now, self::tehran())->deadline();
            self::assertLessThanOrEqual($now->getTimestamp(), $read?->getTimestamp(), "{$case}: read back as over");
        }
        self::assertSame(-1, HiddifyTerm::toPanel(Expiry::at(self::utc('2026-12-03 09:00:00')), $now, self::tehran())['package_days']);
        self::assertSame(-32, HiddifyTerm::toPanel(Expiry::at(self::utc('2026-11-01 10:00:00')), $now, self::tehran())['package_days']);
    }

    public function testATermFromTheFirstConnectionIsWholeDaysRoundedUp(): void
    {
        $now = self::utc('2026-12-03 10:00:00');

        self::assertSame(['start_date' => null, 'package_days' => 30], HiddifyTerm::toPanel(Expiry::afterFirstUse(30 * self::DAY), $now, self::tehran()));
        self::assertSame(['start_date' => null, 'package_days' => 2], HiddifyTerm::toPanel(Expiry::afterFirstUse(36 * 3600), $now, self::tehran()), 'an hourly plan\'s 36 hours: two days');
        self::assertSame(['start_date' => null, 'package_days' => 1], HiddifyTerm::toPanel(Expiry::afterFirstUse(60), $now, self::tehran()));

        self::assertSame(30 * self::DAY, HiddifyTerm::fromPanel(['start_date' => null, 'package_days' => 30], $now, self::tehran())->pendingSeconds());
        self::assertSame(2 * self::DAY, HiddifyTerm::fromPanel(['start_date' => null, 'package_days' => 2], $now, self::tehran())->pendingSeconds());
    }

    public function testNeverIsATermTooLongToEnd(): void
    {
        $now = self::utc('2026-12-03 10:00:00');

        self::assertSame(['start_date' => '2026-12-03', 'package_days' => HiddifyTerm::NEVER_DAYS], HiddifyTerm::toPanel(Expiry::never(), $now, self::tehran()));
        foreach ([['start_date' => '2026-12-03', 'package_days' => 10_000], ['start_date' => null, 'package_days' => 10_000], ['start_date' => '2020-01-01', 'package_days' => 36_500]] as $user) {
            $expiry = HiddifyTerm::fromPanel($user, $now, self::tehran());
            self::assertSame([null, null], [$expiry->deadline(), $expiry->pendingSeconds()]);
        }

        // A deadline further than that is the longest the panel keeps, not "never".
        self::assertSame(HiddifyTerm::NEVER_DAYS - 1, HiddifyTerm::toPanel(Expiry::at(self::utc('2099-01-01 00:00:00')), $now, self::tehran())['package_days']);
    }

    public function testAUserMadeByHandWithNoDaysOrNoneReadsAsTheLeastOrOver(): void
    {
        $now = self::utc('2026-12-03 10:00:00');

        self::assertSame(1, HiddifyTerm::fromPanel(['start_date' => null, 'package_days' => 0], $now, self::tehran())->pendingSeconds(), 'it runs out the day it starts');
        foreach ([['start_date' => null, 'package_days' => -1], ['start_date' => null, 'package_days' => null], ['start_date' => null]] as $user) {
            self::assertSame('2026-12-02 20:30:00', HiddifyTerm::fromPanel($user, $now, self::tehran())->deadline()?->format('Y-m-d H:i:s'), 'over: today\'s start');
        }
        self::assertSame('2026-11-30 20:30:00', HiddifyTerm::fromPanel(['start_date' => '2026-12-01', 'package_days' => null], $now, self::tehran())->deadline()?->format('Y-m-d H:i:s'));
        self::assertSame(5 * self::DAY, HiddifyTerm::fromPanel(['start_date' => 'soon', 'package_days' => 5], $now, self::tehran())->pendingSeconds(), 'an unreadable start: still waiting');
    }

    public function testAMomentThePanelWroteIsItsZonesAndYearOneIsNever(): void
    {
        self::assertSame('2026-12-03 09:59:00', HiddifyTerm::moment('2026-12-03 13:29:00', self::tehran())?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-03 13:29:00', HiddifyTerm::moment('2026-12-03 13:29:00', self::zone('UTC'))?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-03 09:59:00', HiddifyTerm::moment('2026-12-03 13:29:00.123456', self::tehran())?->format('Y-m-d H:i:s'));
        self::assertNull(HiddifyTerm::moment('0001-01-01 00:00:00', self::tehran()), 'Hiddify\'s "never online"');
        self::assertNull(HiddifyTerm::moment('', self::tehran()));
        self::assertNull(HiddifyTerm::moment(null, self::tehran()));
        self::assertNull(HiddifyTerm::moment('yesterday', self::tehran()));
    }

    private static function utc(string $at): \DateTimeImmutable
    {
        return new \DateTimeImmutable($at, new \DateTimeZone('UTC'));
    }

    private static function tehran(): \DateTimeZone
    {
        return self::zone('Asia/Tehran');
    }

    private static function zone(string $name): \DateTimeZone
    {
        return new \DateTimeZone($name);
    }
}

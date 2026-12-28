<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Eylandoo;

use App\Modules\Providers\Drivers\Eylandoo\EylandooQuota;
use App\Modules\Providers\Drivers\Eylandoo\EylandooTerm;
use App\Modules\Providers\DTO\Expiry;
use App\Support\Traffic;
use PHPUnit\Framework\TestCase;

/** A term and a quota as Eylandoo keeps them: never less than was bought, and stable when written back as they were read. */
final class EylandooTermTest extends TestCase
{
    private const DAY = 86400;

    public function testAnEndIsTheFirstMidnightAtOrAfterItOnThePanelsClock(): void
    {
        foreach ([
            // Tehran is 3:30 ahead: its midnight is 20:30 of the day before.
            ['Asia/Tehran', '2027-01-05 10:00:00', '2027-01-06', '2027-01-05 20:30:00'],
            ['Asia/Tehran', '2027-01-05 20:30:00', '2027-01-06', '2027-01-05 20:30:00'],
            ['Asia/Tehran', '2027-01-05 20:30:01', '2027-01-07', '2027-01-06 20:30:00'],
            ['UTC', '2027-01-05 10:00:00', '2027-01-06', '2027-01-06 00:00:00'],
            ['UTC', '2027-01-05 00:00:00', '2027-01-05', '2027-01-05 00:00:00'],
            ['Asia/Shanghai', '2027-01-05 16:00:00', '2027-01-06', '2027-01-05 16:00:00'],
        ] as [$zone, $deadline, $date, $back]) {
            $sent = self::send(Expiry::at(new \DateTimeImmutable("{$deadline} UTC")), $zone);
            self::assertSame(['activation_type' => 'fixed_date', 'expiry_date_str' => $date], $sent, "{$zone} {$deadline}");

            $user = self::fixed("{$date}T00:00:00");
            self::assertTrue(EylandooTerm::isKept($sent, $user));
            $read = EylandooTerm::fromPanel($user, new \DateTimeZone($zone));
            self::assertSame("{$back} UTC", $read->deadline()?->format('Y-m-d H:i:s T'));
            self::assertSame($sent, self::send($read, $zone), 'written back as it was read');
        }
    }

    /** One gone by is the day it fell on: another midnight would give the time back. */
    public function testAnEndGoneByStaysGoneBy(): void
    {
        self::assertSame('2026-12-28', self::send(Expiry::at(new \DateTimeImmutable('2026-12-28 09:59:00 UTC')), 'UTC')['expiry_date_str'] ?? null);
        self::assertSame('2026-12-28', self::send(Expiry::at(new \DateTimeImmutable('2026-12-28 10:00:00 UTC')), 'UTC')['expiry_date_str'] ?? null, 'now is gone by');
        self::assertSame('2026-12-29', self::send(Expiry::at(new \DateTimeImmutable('2026-12-28 10:00:01 UTC')), 'UTC')['expiry_date_str'] ?? null);
    }

    public function testATermFromTheFirstConnectionIsWholeDaysRoundedUp(): void
    {
        foreach ([[3600, 1], [self::DAY, 1], [self::DAY + 1, 2], [30 * self::DAY, 30]] as [$seconds, $days]) {
            $sent = self::send(Expiry::afterFirstUse($seconds), 'UTC');
            self::assertSame(['activation_type' => 'flexible_days', 'pending_activation_days' => $days], $sent);
            self::assertSame($days * self::DAY, EylandooTerm::fromPanel(self::flexible($days), new \DateTimeZone('UTC'))->pendingSeconds());
            self::assertTrue(EylandooTerm::isKept($sent, self::flexible($days)));
            self::assertTrue(EylandooTerm::isKept($sent, self::flexible($days, '2026-12-28T10:05:00', '2027-01-27T10:05:00')), 'started meanwhile');
            self::assertFalse(EylandooTerm::isKept($sent, self::flexible($days + 1)));
        }
        self::assertTrue(EylandooTerm::isTold(self::flexible(0)));
        self::assertSame(1, EylandooTerm::fromPanel(self::flexible(0), new \DateTimeZone('UTC'))->pendingSeconds(), 'no days at all are over as they start');
    }

    public function testAStartedTermEndsWhenThePanelSaysOrElseItsDaysAfterTheFirstConnection(): void
    {
        $tehran = new \DateTimeZone('Asia/Tehran');

        self::assertSame('2027-01-27 06:35:00', EylandooTerm::fromPanel(self::flexible(30, '2026-12-28T10:05:00', '2027-01-27T10:05:00'), $tehran)->deadline()?->format('Y-m-d H:i:s'), 'to the minute');
        self::assertSame('2027-01-27 06:35:00', EylandooTerm::fromPanel(self::flexible(30, '2026-12-28 10:05:00.123456', null), $tehran)->deadline()?->format('Y-m-d H:i:s'), 'never taken for no end');
    }

    public function testNoEndIsAFixedEndWithoutItsDate(): void
    {
        $sent = self::send(Expiry::never(), 'UTC');

        self::assertSame(['activation_type' => 'fixed_date', 'expiry_date_str' => null], $sent);
        foreach ([null, ''] as $none) {
            $read = EylandooTerm::fromPanel(self::fixed($none), new \DateTimeZone('UTC'));
            self::assertSame([null, null], [$read->deadline(), $read->pendingSeconds()]);
            self::assertTrue(EylandooTerm::isKept($sent, self::fixed($none)));
        }
        self::assertFalse(EylandooTerm::isKept($sent, self::fixed('2027-01-05T00:00:00')));
        self::assertFalse(EylandooTerm::isKept($sent, self::flexible(30)));
    }

    /** A bare date is its midnight, however the panel writes one: a renewal on it drifts by no day. An hour of its own stays. */
    public function testAFixedEndKeepsAnHourOfItsOwnAlone(): void
    {
        $tehran = new \DateTimeZone('Asia/Tehran');
        $end = EylandooTerm::fromPanel(self::fixed('2027-01-05T14:30:00'), $tehran);
        self::assertSame('2027-01-05 11:00:00', $end->deadline()?->format('Y-m-d H:i:s'));
        // Thirty days on it: the panel's date is the first midnight after, never before.
        self::assertSame('2027-02-05', self::send(Expiry::at($end->deadline()->modify('+30 days')), 'Asia/Tehran')['expiry_date_str'] ?? null);

        foreach (['2027-01-05T00:00:00', '2027-01-05T00:00:00Z', '2027-01-05'] as $written) {
            self::assertSame('2027-01-05 00:00', EylandooTerm::fromPanel(self::fixed($written), new \DateTimeZone('UTC'))->deadline()?->format('Y-m-d H:i'), $written);
        }
    }

    /** A panel that writes a date to its last minute cuts the user at the midnight after it, and is sent the date before one. */
    public function testAnEndOfTheDayIsTheNextMidnightAndGoesBackAsTheSameDate(): void
    {
        $utc = new \DateTimeZone('UTC');
        foreach (['2027-01-05T23:59:59', '2027-01-05T23:59:00'] as $written) {
            $user = self::fixed($written);
            $end = EylandooTerm::fromPanel($user, $utc);
            self::assertSame('2027-01-06 00:00:00', $end->deadline()?->format('Y-m-d H:i:s'), $written);
            self::assertTrue(EylandooTerm::namesDayEnds($user));

            $sent = EylandooTerm::toPanel($end, new \DateTimeImmutable('2026-12-28 10:00:00 UTC'), $utc, dayEnds: true);
            self::assertSame('2027-01-05', $sent['expiry_date_str'] ?? null, 'no day more each time');
            self::assertTrue(EylandooTerm::isKept($sent, $user));
        }
        self::assertFalse(EylandooTerm::namesDayEnds(self::fixed('2027-01-05T00:00:00')));
        self::assertFalse(EylandooTerm::namesDayEnds(self::flexible(30, '2026-12-28T23:59:00', '2027-01-27T23:59:00')), 'a started term ends when it ends');
    }

    public function testAnAnswerWithoutTheTermSaysNoTerm(): void
    {
        self::assertTrue(EylandooTerm::isTold(self::fixed(null)));
        self::assertTrue(EylandooTerm::isTold(self::flexible(30)));
        self::assertTrue(EylandooTerm::isTold(self::flexible(null, '2026-12-28T10:05:00', '2027-01-27T10:05:00')), 'started: its end is told, its days are not needed');
        $began = '2026-12-28T10:05:00';
        foreach ([
            'waiting, its days left out' => array_diff_key(self::flexible(30), ['pending_activation_days' => 1]),
            'waiting, its days null' => self::flexible(null),
            'started without an end, its days left out' => array_diff_key(self::flexible(30, $began), ['pending_activation_days' => 1]),
            'started without an end, at no moment' => self::flexible(30, 'yes'),
            'days that are half a one' => ['pending_activation_days' => 0.5] + self::flexible(30),
            'days that are no number' => ['pending_activation_days' => 'thirty'] + self::flexible(30),
            'another kind' => ['activation_type' => 'lifetime'] + self::fixed(null),
            'an end no calendar has' => self::fixed('0000-00-00T00:00:00'),
            'the thirtieth of February' => self::fixed('2027-02-30T00:00:00'),
            'no end' => array_diff_key(self::fixed(null), ['expiry_date_actual_iso' => 1]),
            'no kind' => array_diff_key(self::fixed(null), ['activation_type' => 1]),
            'an end that is no date' => self::fixed('Unlimited'),
            'no first connection' => array_diff_key(self::flexible(30), ['first_connection_at_iso' => 1]),
        ] as $case => $user) {
            self::assertFalse(EylandooTerm::isTold($user), $case);
        }
    }

    public function testAQuotaIsWholeGigabytesOrMegabytesRoundedUpToAHundredth(): void
    {
        $gib = 1024 ** 3;
        foreach ([
            [0, null, 'GB', 0],
            [30 * $gib, 30, 'GB', 30 * $gib],
            [1_000_000 * $gib, 1_000_000, 'GB', 1_000_000 * $gib],
            [512 * 1024 ** 2, 512, 'MB', 512 * 1024 ** 2],
            [1, 0.01, 'MB', 10485],
            [$gib + 1, 1024.01, 'MB', $gib + 10485],
        ] as [$bytes, $limit, $unit, $back]) {
            $sent = EylandooQuota::toPanel($bytes);
            self::assertSame(['data_limit' => $limit, 'data_limit_unit' => $unit], $sent, (string) $bytes);
            self::assertSame($back, EylandooQuota::fromPanel($sent));
            self::assertGreaterThanOrEqual($bytes, $back, 'never less than was bought');
            self::assertSame($sent, EylandooQuota::toPanel($back), 'written back as it was read');
        }
    }

    /** What the shop goes by to know a quota it sent as it reads it back (Capabilities::$quotaStep). */
    public function testAQuotaReadsBackLessThanOneStepAboveTheOneSentAndThenStays(): void
    {
        $mib = 1024 ** 2;
        $gib = 1024 ** 3;
        $amounts = [Traffic::bytesOfGb(1.23), 1, 2, 10_485, 10_486, 10_487, $mib - 1, $mib + 1, $gib - 1, $gib + 1, 1000 * $gib - 1, 1_000_000 * $gib + 1];
        for ($i = 1; $i <= 2000; $i++) {
            // Spread over every remainder, from a few bytes to some 40 TB, whole GB among them.
            array_push($amounts, $i * 7_919, $i * 20_971_529, $i * 19_999_999_999 + $i ** 2, $i * $gib, $i * $gib + $i * 5_243);
        }
        $most = 0;
        foreach ($amounts as $bytes) {
            $back = EylandooQuota::fromPanel(EylandooQuota::toPanel($bytes)) ?? self::fail("{$bytes} read as no quota");
            self::assertGreaterThanOrEqual($bytes, $back, 'never less than was bought');
            self::assertLessThan($bytes + EylandooQuota::STEP, $back, (string) $bytes);
            self::assertSame($back, EylandooQuota::fromPanel(EylandooQuota::toPanel($back)), "{$bytes}: sent again, it is the same");
            $most = max($most, $back - $bytes);
        }
        self::assertGreaterThan(EylandooQuota::STEP - 10, $most, 'the step is no larger than it must be');
    }

    public function testAQuotaThatIsNotSaidIsNotUnlimited(): void
    {
        self::assertSame([0, 0, 0], [EylandooQuota::fromPanel(['data_limit' => null]), EylandooQuota::fromPanel(['data_limit' => 0]), EylandooQuota::fromPanel(['data_limit' => ''])]);
        self::assertSame(intdiv(123 * 1024 ** 3, 100), EylandooQuota::fromPanel(['data_limit' => '1.23']), 'GB unless said');
        foreach ([[], ['data_limit' => 'many'], ['data_limit' => 1, 'data_limit_unit' => 'TB'], ['data_limit' => 1e30], ['data_limit' => '99999999999999999999'], ['data_limit' => INF], ['data_limit' => 8589934591.999], ['data_limit' => -1], ['data_limit' => 0.004]] as $user) {
            self::assertNull(EylandooQuota::fromPanel($user), var_export($user, true));
        }
    }

    /** @return array{activation_type: string, expiry_date_str?: string|null, pending_activation_days?: int} */
    private static function send(Expiry $expiry, string $zone): array
    {
        return EylandooTerm::toPanel($expiry, new \DateTimeImmutable('2026-12-28 10:00:00 UTC'), new \DateTimeZone($zone));
    }

    /** @return array<string, mixed> */
    private static function fixed(?string $end): array
    {
        return ['activation_type' => 'fixed_date', 'expiry_date_actual_iso' => $end];
    }

    /** @return array<string, mixed> */
    private static function flexible(?int $days, ?string $first = null, ?string $end = null): array
    {
        return ['activation_type' => 'flexible_days', 'pending_activation_days' => $days, 'first_connection_at_iso' => $first, 'expiry_date_actual_iso' => $end];
    }
}

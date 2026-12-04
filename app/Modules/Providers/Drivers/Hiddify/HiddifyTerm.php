<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Hiddify;

use App\Modules\Providers\DTO\Expiry;

/**
 * A client's term as Hiddify keeps it, both ways: whole days on the panel's own calendar. Hiddify counts `package_days`
 * from `start_date` (a date, or null until the first traffic sets it to that day) and keeps the user active through the
 * day `start_date + package_days` — `remaining_days = package_days - (today - start_date)`, active while it is 0 or
 * more —, `today` being the date of the panel server's clock: Asia/Tehran on a usual install (Moscow or Shanghai for a
 * Russian or Chinese one), UTC in Docker. The shop's dates are taken in that zone (HiddifyDriver's «ساعت سرور پنل»).
 *
 * A deadline is rounded up to the end of its day, so a client never gets less than was paid: its last day is the date
 * of the second before the deadline, and it reads back as the midnight after that day. That reading written again gives
 * the same day, so a renewal on it adds whole days and stays exact. A term from the first connection is whole days,
 * rounded up. "Never" is NEVER_DAYS days from today, and anything as long reads back as never.
 */
final class HiddifyTerm
{
    /** "Never": about 27 years (Hiddify's own form takes no more), from today. */
    public const NEVER_DAYS = 10_000;

    private const DAY = 86_400;

    private const DATE = 'Y-m-d';

    /**
     * The `start_date` and `package_days` a term is written with — always both: Hiddify before 13 applies `start_date`
     * only with `package_days` in the same request.
     *
     * @return array{start_date: string|null, package_days: int}
     */
    public static function toPanel(Expiry $expiry, \DateTimeImmutable $now, \DateTimeZone $zone): array
    {
        $today = self::date($now, $zone);
        $pending = $expiry->pendingSeconds();
        $deadline = $expiry->deadline();
        if ($pending !== null) {
            return ['start_date' => null, 'package_days' => max(1, (int) ceil($pending / self::DAY))];
        }
        if ($deadline === null) {
            return ['start_date' => $today, 'package_days' => self::NEVER_DAYS];
        }

        $days = self::between($today, self::date($deadline->modify('-1 second'), $zone));
        // A deadline gone by is a day gone by: 0 would keep today usable.
        if ($deadline->getTimestamp() <= $now->getTimestamp()) {
            $days = min($days, -1);
        }

        return ['start_date' => $today, 'package_days' => min($days, self::NEVER_DAYS - 1)];
    }

    /**
     * A user's term as the contract's. A term still waiting for the first traffic is its days; one of no days at all
     * (made by hand) runs out the day it starts — a second, the least the contract says —, and a negative one or none is
     * over already.
     *
     * @param array<string, mixed> $user
     */
    public static function fromPanel(array $user, \DateTimeImmutable $now, \DateTimeZone $zone): Expiry
    {
        $days = is_numeric($user['package_days'] ?? null) ? (int) $user['package_days'] : null;
        if ($days !== null && $days >= self::NEVER_DAYS) {
            return Expiry::never();
        }

        $start = self::parse($user['start_date'] ?? null, $zone);
        if ($start === null) {
            return match (true) {
                $days === null || $days < 0 => Expiry::at(self::utc(self::midnight(self::date($now, $zone), $zone))),
                $days === 0 => Expiry::afterFirstUse(1),
                default => Expiry::afterFirstUse($days * self::DAY),
            };
        }

        return Expiry::at(self::utc($start->modify(sprintf('%+d days', ($days ?? -1) + 1))));
    }

    /** A moment the panel wrote ("Y-m-d H:i:s", its own zone's), in UTC; null for none or its "never" (year 1). */
    public static function moment(mixed $value, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', substr($value, 0, 19), $zone);
        if ($moment === false || (int) $moment->format('Y') < 2000) {
            return null;
        }

        return self::utc($moment);
    }

    /** The same moment, in UTC — as the shop keeps moments. */
    private static function utc(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'));
    }

    /** The date of `$moment` on the panel's calendar. */
    private static function date(\DateTimeImmutable $moment, \DateTimeZone $zone): string
    {
        return $moment->setTimezone($zone)->format(self::DATE);
    }

    /** Whole days from one date to another. */
    private static function between(string $from, string $to): int
    {
        $utc = new \DateTimeZone('UTC');

        return intdiv(self::midnight($to, $utc)->getTimestamp() - self::midnight($from, $utc)->getTimestamp(), self::DAY);
    }

    /** The start of a date in a zone. */
    private static function midnight(string $date, \DateTimeZone $zone): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat('!' . self::DATE, $date, $zone) ?: throw new \LogicException("Not a date: {$date}");
    }

    /** A `start_date` as the start of that day in the panel's zone; null for none or one unreadable. */
    private static function parse(mixed $value, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}/', $value) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!' . self::DATE, substr($value, 0, 10), $zone);

        return $date === false ? null : $date;
    }
}

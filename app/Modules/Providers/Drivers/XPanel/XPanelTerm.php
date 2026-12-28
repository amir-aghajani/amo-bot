<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\XPanel;

use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Support\Raw;

/**
 * A term as X-Panel keeps it: a date without a time (`end_date`), the user ended as that date begins on the panel's
 * calendar (its cronexp(): `end_date <= today`), or a number of days (`date_one_connect`) counted from the day of the
 * first connection, `start_date` empty until then.
 *
 * The calendar is Tehran's on a panel in Persian and UTC on any other (its config/app.php), and no answer says which. So
 * a date is read and written as Tehran's midnight, which is never later than UTC's: a service ends at or after the end
 * it was sold with, by less than a day, and 3.5 hours more on a panel in UTC.
 */
final class XPanelTerm
{
    private const DAY = 86400;

    /** The longest wait read, in days: some 7,900 years, whose end is still a date of four digits. */
    private const DAYS_MOST = 2_900_000;

    /** An end date as the panel writes one. */
    private const DATE = '/^\d{4}-\d{2}-\d{2}$/D';

    /** The first date whose beginning in Tehran is at `$timestamp` or after it. */
    public static function date(int $timestamp): string
    {
        $day = (new \DateTimeImmutable('@' . $timestamp))->setTimezone(self::tehran());
        $midnight = $day->setTime(0, 0);

        return ($midnight->getTimestamp() < $timestamp ? $midnight->modify('+1 day') : $midnight)->format('Y-m-d');
    }

    /** The moment `$date` begins in Tehran, in UTC; null for no date of the calendar. */
    public static function begins(string $date): ?\DateTimeImmutable
    {
        $day = preg_match(self::DATE, $date) === 1 ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date, self::tehran()) : false;

        return $day !== false && $day->format('Y-m-d') === $date ? $day->setTimezone(new \DateTimeZone('UTC')) : null;
    }

    /**
     * The days the panel is to count from the first connection for a term of `$seconds`: whole days, rounded up, and one
     * more — it counts the day of the connection as a whole one, however late in it the customer connected.
     */
    public static function days(int $seconds): int
    {
        return intdiv($seconds + self::DAY - 1, self::DAY) + 1;
    }

    /**
     * The term of a user the panel answers. The days it waits with are read as days() wrote them, one less: a customer
     * is promised no more than it surely gets. An end or days the shop cannot read are no answer, never a user without
     * an end.
     *
     * @param array<string, mixed> $user
     * @throws XPanelApiException
     */
    public static function of(array $user): Expiry
    {
        $date = self::kept($user, 'end_date');
        if ($date !== '') {
            return Expiry::at(self::begins($date) ?? throw XPanelApiException::unreadableEnd());
        }

        return self::waits($user) ? Expiry::afterFirstUse(max(1, self::daysOf($user) - 1) * self::DAY) : Expiry::never();
    }

    /**
     * Whether the user's clock waits for its first connection, whatever its days say, readable or not. The panel then
     * writes its end as it starts, over any end an edit gave it meanwhile.
     *
     * @param array<string, mixed> $user
     */
    public static function waits(array $user): bool
    {
        return self::kept($user, 'start_date') === '' && self::hasDays($user);
    }

    /**
     * The end date a user's first connection gave it and an edit took away again: a clock that has started, days it was
     * to run, and no end; null for any other user. Asked only of a user that waited as it was read before that edit: the
     * panel keeps the days for ever, so one renewed without an end after its first connection looks the same.
     *
     * @param array<string, mixed> $user
     * @throws XPanelApiException
     */
    public static function lost(array $user): ?string
    {
        $started = self::begins(self::kept($user, 'start_date'));
        if ($started === null || !self::hasDays($user) || self::kept($user, 'end_date') !== '') {
            return null;
        }
        $days = self::daysOf($user);

        return $started->setTimezone(self::tehran())->modify("+{$days} days")->format('Y-m-d');
    }

    /**
     * Whether the user was made with days to count from its first connection.
     *
     * @param array<string, mixed> $user
     */
    private static function hasDays(array $user): bool
    {
        return !in_array(self::kept($user, 'date_one_connect'), ['', '0'], true);
    }

    /**
     * The days the panel counts from the first connection, for a user that has some (hasDays()).
     *
     * @param array<string, mixed> $user
     * @throws XPanelApiException
     */
    private static function daysOf(array $user): int
    {
        return XPanelNumber::count($user, 'date_one_connect', self::DAYS_MOST);
    }

    /**
     * A field of the user, '' for none: the panel's own pages take the word NULL for none too (an old panel's import).
     *
     * @param array<string, mixed> $user
     */
    private static function kept(array $user, string $field): string
    {
        $value = Raw::string($user, $field);

        return $value === 'NULL' ? '' : $value;
    }

    private static function tehran(): \DateTimeZone
    {
        return new \DateTimeZone('Asia/Tehran');
    }
}

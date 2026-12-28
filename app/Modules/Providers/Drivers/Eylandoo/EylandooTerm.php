<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Eylandoo;

use App\Modules\Providers\DTO\Expiry;

/**
 * A user's term as Eylandoo keeps it, both ways. A fixed end (`activation_type: fixed_date`) is a date alone, read back as
 * its midnight (`expiry_date_actual_iso`: "2025-01-20T00:00:00", without a zone); a term from the first connection
 * (`flexible_days`) is whole days, waiting until the user has a first connection.
 *
 * The reference says neither the zone of that midnight nor whether a user still works through the day named. The shop
 * takes it in the zone the owner chose («ساعت سرور پنل») and sends the first midnight at or after the deadline: read
 * either way, the customer never gets less than was paid for, and up to a day more by the shop's reading. A deadline
 * gone by is the date it fell on, whose midnight has passed too. What a midnight reads back as is written again as the
 * same date, so a renewal on it adds whole days exactly; an end the panel gives an hour of its own keeps it.
 */
final class EylandooTerm
{
    private const DAY = 86_400;

    /** The longest term read, in days (some 8,000 years): a longer one is no term, and its seconds may be no integer. */
    private const DAYS_MOST = 2_932_896;

    private const FIXED = 'fixed_date';
    private const FLEXIBLE = 'flexible_days';

    /** The hour a panel that means the end of the day named writes a bare date with. */
    private const DAY_ENDS = '23:59';

    /** A moment as the panel writes it; a zone after it is left out, as the maker's own bot does. */
    private const MOMENT = '/^(\d{4}-\d{2}-\d{2})(?:[T ](\d{2}:\d{2}(?::\d{2})?))?/';

    /**
     * The fields a term is written with. "Never" is a fixed end without its date: null, as the maker's bot clears one. To a
     * panel whose dates end with their day (`$dayEnds`: namesDayEnds()), a midnight is the date before it.
     *
     * @return array{activation_type: string, expiry_date_str?: string|null, pending_activation_days?: int}
     */
    public static function toPanel(Expiry $expiry, \DateTimeImmutable $now, \DateTimeZone $zone, bool $dayEnds = false): array
    {
        $pending = $expiry->pendingSeconds();
        if ($pending !== null) {
            return ['activation_type' => self::FLEXIBLE, 'pending_activation_days' => (int) ceil($pending / self::DAY)];
        }
        $deadline = $expiry->deadline()?->setTimezone($zone);
        if ($deadline === null) {
            return ['activation_type' => self::FIXED, 'expiry_date_str' => null];
        }
        $midnight = $deadline->setTime(0, 0);
        $date = $deadline->getTimestamp() <= $now->getTimestamp() || $midnight->getTimestamp() === $deadline->getTimestamp()
            ? $midnight
            : $midnight->modify('+1 day');

        return ['activation_type' => self::FIXED, 'expiry_date_str' => ($dayEnds ? $date->modify('-1 day') : $date)->format('Y-m-d')];
    }

    /**
     * Whether the user's end is a date the panel means to its last minute (23:59): the next one written on it is too, or an
     * end sent back as it was read would come out a day later each time.
     *
     * @param array<mixed> $user
     */
    public static function namesDayEnds(array $user): bool
    {
        return ($user['activation_type'] ?? null) === self::FIXED
            && self::moment($user['expiry_date_actual_iso'] ?? null, new \DateTimeZone('UTC'))?->format('H:i') === self::DAY_ENDS;
    }

    /**
     * A term from the first connection (`$waiting`) as the deadline it is when it starts now: its whole days, as the panel
     * would keep it waiting. For a user the panel makes wait again only by emptying its traffic (EylandooProvider).
     */
    public static function startedNow(Expiry $waiting, \DateTimeImmutable $now): Expiry
    {
        return Expiry::at($now->modify('+' . (int) ceil(($waiting->pendingSeconds() ?? 0) / self::DAY) . ' days'));
    }

    /**
     * Whether an answer says the user's term: its kind, one of the two; its end (null for none); of a term from the first
     * connection, that connection and — where they are what the term is read from: it waits, or started without its end
     * told — its days (days(); null is not told). Without them it would read as never ending, or as over in a second.
     *
     * @param array<mixed> $user
     */
    public static function isTold(array $user): bool
    {
        $utc = new \DateTimeZone('UTC');
        $end = $user['expiry_date_actual_iso'] ?? null;
        $ends = $end !== null && $end !== '';
        if (!array_key_exists('expiry_date_actual_iso', $user) || ($ends && self::moment($end, $utc) === null)) {
            return false;
        }

        return match ($user['activation_type'] ?? null) {
            self::FIXED => true,
            self::FLEXIBLE => array_key_exists('first_connection_at_iso', $user) && match (true) {
                !self::hasConnected($user) => self::days($user) !== null,
                $ends => true,
                default => self::days($user) !== null && self::moment($user['first_connection_at_iso'], $utc) !== null,
            },
            default => false,
        };
    }

    /**
     * A user's term (isTold()) as the contract's. A waiting term of 0 days (made by hand) runs out as it starts: a second,
     * the least the contract says. A started one without its end told ends that many days after the first connection,
     * never "never".
     *
     * @param array<mixed> $user
     */
    public static function fromPanel(array $user, \DateTimeZone $zone): Expiry
    {
        $days = self::days($user) ?? 0;
        if (self::isWaiting($user)) {
            return Expiry::afterFirstUse(max(1, $days * self::DAY));
        }
        $flexible = $user['activation_type'] === self::FLEXIBLE;
        $end = self::moment($user['expiry_date_actual_iso'] ?? null, $zone);
        if ($end === null) {
            $began = $flexible ? self::moment($user['first_connection_at_iso'] ?? null, $zone) : null;

            return $began === null ? Expiry::never() : Expiry::at(self::utc($began->modify("+{$days} days")));
        }

        // A day's last minute is the midnight after it. An hour of its own (a started term the panel fixed) stays: cut off, a
        // renewal on it would lose the customer that time.
        return Expiry::at(self::utc(self::namesDayEnds($user) ? $end->setTime(0, 0)->modify('+1 day') : $end));
    }

    /**
     * Whether a user has the term that was sent (toPanel()); one from the first connection may have started meanwhile.
     *
     * @param array{activation_type: string, expiry_date_str?: string|null, pending_activation_days?: int} $sent
     * @param array<mixed> $user
     */
    public static function isKept(array $sent, array $user): bool
    {
        if (($user['activation_type'] ?? null) !== $sent['activation_type']) {
            return false;
        }
        if ($sent['activation_type'] === self::FLEXIBLE) {
            return self::days($user) === ($sent['pending_activation_days'] ?? null);
        }

        return self::moment($user['expiry_date_actual_iso'] ?? null, new \DateTimeZone('UTC'))?->format('Y-m-d') === ($sent['expiry_date_str'] ?? null);
    }

    /**
     * Whether a user's term is the one it had (`$before`), one waiting for the first connection maybe started meanwhile.
     *
     * @param array<mixed> $before
     * @param array<mixed> $after
     */
    public static function isSame(array $before, array $after): bool
    {
        return $before['activation_type'] === $after['activation_type']
            && ($before['activation_type'] !== self::FLEXIBLE || self::days($before) === self::days($after))
            && (self::isWaiting($before) || ($before['expiry_date_actual_iso'] ?? null) === ($after['expiry_date_actual_iso'] ?? null));
    }

    /**
     * Whether the user has connected already, so a term from the first connection must be started over
     * (`reset_activation`) to wait for the next.
     *
     * @param array<mixed> $user
     */
    public static function hasConnected(array $user): bool
    {
        return ($user['first_connection_at_iso'] ?? null) !== null && $user['first_connection_at_iso'] !== '';
    }

    /** @param array<mixed> $user */
    private static function isWaiting(array $user): bool
    {
        return $user['activation_type'] === self::FLEXIBLE && !self::hasConnected($user);
    }

    /**
     * The days of a term from the first connection; null where the answer does not say them: none, no whole number, one
     * below zero or past DAYS_MOST.
     *
     * @param array<mixed> $user
     */
    private static function days(array $user): ?int
    {
        $days = $user['pending_activation_days'] ?? null;

        return is_numeric($days) && $days >= 0 && $days <= self::DAYS_MOST && floor((float) $days) === (float) $days ? (int) $days : null;
    }

    /** A moment the panel wrote, in `$zone`; null for none, one unreadable, or a date no calendar has. */
    private static function moment(mixed $value, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        if (!is_string($value) || preg_match(self::MOMENT, $value, $parts) !== 1) {
            return null;
        }
        $time = str_pad($parts[2] ?? '00:00', 8, ':00');

        $moment = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', "{$parts[1]} {$time}", $zone) ?: null;

        // "0000-00-00" and "2027-02-31" are rolled over to another day.
        return $moment?->format('Y-m-d') === $parts[1] ? $moment : null;
    }

    /** The same moment, in UTC — as the shop keeps moments. */
    private static function utc(\DateTimeImmutable $moment): \DateTimeImmutable
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'));
    }
}

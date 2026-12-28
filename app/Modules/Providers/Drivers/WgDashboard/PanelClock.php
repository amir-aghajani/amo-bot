<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgDashboard;

/**
 * The clock of a WGDashboard's host, by which its date jobs run: `datetime.now()` against a time written without a zone
 * (PeerJobs.runJob()). The panel never says its zone — its Docker image is in Amsterdam's unless told otherwise —, so its
 * distance from UTC is measured, by the moment the panel puts on a job as it makes it (measured()).
 *
 * That is the distance of today: a clock change before an end moves it, and no answer says whether the host has any. So
 * an end is written by the largest distance it can have by then in any zone that is this far from UTC today (local()),
 * an hour at most past today's: the job never runs before the end sold, and runs up to an hour after it where such a
 * change may come and does not.
 *
 * A host whose clock is simply wrong shows in its answers' `Date` against the shop's own clock. One that is ahead would
 * end everyone early, so its ends are written that much later. One that is behind is left alone: it ends services that
 * much later, and an end written earlier for it would cut them short on the day somebody sets the clock right.
 */
final class PanelClock
{
    /** The furthest any zone is ahead of UTC, in seconds: what a clock not measured yet is taken for (furthest()). */
    private const FURTHEST = 14 * 3600;

    /** The furthest any zone is behind UTC. */
    private const FURTHEST_BEHIND = 12 * 3600;

    /** Zones lie whole quarters of an hour from UTC. */
    private const QUARTER = 900;

    /** A clock change is an hour. */
    private const HOUR = 3600;

    /** How far two clocks may be apart unnoticed: an answer's way, and what a shared host's clock drifts. */
    private const SLACK = 180;

    /** What a clock that is ahead is so by, in steps: two measurements of one clock are seconds apart. */
    private const STEP = 300;

    /** The last moment of four digits' years, "9999-12-31 23:59:59". */
    private const LAST = 253_402_300_799;

    private function __construct(
        /** How far ahead of UTC the clock was, in seconds. */
        public readonly int $offset,
        /** When it was so: unix seconds. */
        private readonly int $at,
        private readonly bool $known,
        /** How far the host's clock is off the shop's, in seconds, ahead or (below 0) behind; 0 for one that is right. */
        public readonly int $skew = 0,
    ) {}

    /**
     * The clock by which it was `$local` ("2026-12-28 13:00:01") as its host's answer said `$at`, and the shop's clock
     * `$now`; null when that is no moment, or no zone's clock is that far off.
     */
    public static function measured(string $local, int $at, int $now): ?self
    {
        $read = PeerJob::momentOf($local);
        if ($read === null) {
            return null;
        }
        $offset = (int) round(($read - $at) / self::QUARTER) * self::QUARTER;

        return $offset >= -self::FURTHEST_BEHIND && $offset <= self::FURTHEST ? new self($offset, $now, true, abs($at - $now) > self::SLACK ? $at - $now : 0) : null;
    }

    /** The clock furthest ahead there is, for a first job written before the panel's is measured: never too early. */
    public static function furthest(int $at): self
    {
        return new self(self::FURTHEST, $at, false);
    }

    /**
     * `$instant` (unix seconds) as a date job takes it: the time this clock has passed at no moment before it; the last a
     * job can say for one past that.
     */
    public function local(int $instant): string
    {
        $latest = $instant + $this->offset;
        if ($this->known && $instant > $this->at) {
            $latest = min($latest + self::HOUR, self::latest($instant, $this->offset, $this->at) ?? $latest);
        }

        $ahead = $this->skew > 0 ? (int) ceil($this->skew / self::STEP) * self::STEP : 0;

        return gmdate('Y-m-d H:i:s', min($latest + $ahead, self::LAST));
    }

    /**
     * The latest time a clock shows up to `$instant` in any zone that was `$offset` from UTC at `$at`; null when none
     * was. A clock put back within the hours before `$instant` — or at it — showed a later time just before that than
     * at it.
     */
    private static function latest(int $instant, int $offset, int $at): ?int
    {
        $latest = null;
        foreach (\DateTimeZone::listIdentifiers() as $name) {
            $zone = new \DateTimeZone($name);
            if ($zone->getOffset(new \DateTimeImmutable("@{$at}")) !== $offset) {
                continue;
            }
            $latest = max($latest ?? PHP_INT_MIN, $instant + $zone->getOffset(new \DateTimeImmutable("@{$instant}")));
            $before = null;
            // Asked a second past `$instant`: PHP leaves a change at the range's last second out when the zone's file
            // lists it (every change, in the files of a host's own system), and gives it when it works it out from the
            // zone's rule (PHP's own files, for the years since the rule last changed).
            foreach ($zone->getTransitions($instant - 3 * self::HOUR, $instant + 1) ?: [] as $change) {
                if ($change['ts'] > $instant) {
                    break;
                }
                $latest = max($latest, $before !== null ? $change['ts'] + $before : $latest);
                $before = $change['offset'];
            }
        }

        return $latest;
    }
}

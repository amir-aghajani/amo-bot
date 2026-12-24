<?php

declare(strict_types=1);

namespace App\Core\Scheduling;

/**
 * How long the current piece of scheduled work may go on. A task working through a queue (broadcasts, report groups,
 * grants) stops at deadline(); the scheduler gives each turn its share of RUN_SECONDS, so a run does not grow with the
 * number of shops. Outside a run (a test, a request) work gets OUTSIDE_A_RUN; an open screen working a job a request at
 * a time (a grant, a server's move) gets screen().
 */
final class Budget
{
    /** Seconds a piece of work started outside a run may take. */
    public const OUTSIDE_A_RUN = 25;

    /** Seconds one request of an open screen works on a job; the screen asks again while it stays open. */
    public const SCREEN_SECONDS = 3;

    /** The end of the turn running now (now()); null outside a run. */
    private ?float $deadline = null;

    /** The moment a test holds now() at (setTestNow()); null for the real one. */
    private static ?float $testNow = null;

    /** The moment the work running now stops (now()). */
    public function deadline(): float
    {
        return $this->deadline ?? self::now() + self::OUTSIDE_A_RUN;
    }

    /** Seconds left, with the fraction: a turn's share of a busy run may be under a second, and is still time to work. */
    public function seconds(): float
    {
        return max(0.0, $this->deadline() - self::now());
    }

    /** Start a turn of `$seconds`, or end the run (null). */
    public function turn(?float $seconds): void
    {
        $this->deadline = $seconds === null ? null : self::now() + max(0.0, $seconds);
    }

    /** The moment one request of an open screen stops working on a job (now()): SCREEN_SECONDS from now. */
    public static function screen(): float
    {
        return self::now() + self::SCREEN_SECONDS;
    }

    /**
     * The clock a budget is measured by: real seconds (microtime), not the shop's clock. The jobs an open screen works
     * (screen()) ask it whether their time is up.
     */
    public static function now(): float
    {
        return self::$testNow ?? microtime(true);
    }

    /**
     * Holds now() still at `$now` for a test — its request then works a job through however slow the machine is, or stops
     * where the test moves the clock past its budget —; null lets it run again.
     */
    public static function setTestNow(?float $now): void
    {
        self::$testNow = $now;
    }
}

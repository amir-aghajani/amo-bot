<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

/**
 * The pace of a network's public API asked without a key (`$key` empty), which takes about one call a second from a
 * server: pace() goes before each call and waits (`$sleeper`) for what is left of PACE since this process's last one to
 * that network — each class that uses this counts its own. With a key nothing waits. Measured by a clock nobody sets: the
 * wall clock put back would have the bot's one process sleep as long. WAITS is how long an answer is waited for, by a key
 * or none.
 *
 * Two processes at once — an opening beside the scheduler — are not paced: the network refuses one of them as too many,
 * and what then is its own rule. toncenter's caller asks once more after the pace (TonNetwork); TronGrid shuts one out for
 * five seconds, too long to hold a customer's tap for, so its refusal stands (TronNetwork).
 */
trait KeylessPace
{
    /** Microseconds between two calls. */
    private const PACE = 1_100_000;

    /**
     * Seconds an answer, and a connection, is waited for, whatever the shop's own limit is: a customer's tap makes several
     * calls, one after the other.
     */
    private const WAITS = ['timeout' => 15, 'connect_timeout' => 5];

    /** When this process last called without a key, of hrtime(), in nanoseconds. */
    private static ?int $called = null;

    private function pace(): void
    {
        if ($this->key !== '') {
            return;
        }
        $wait = self::$called === null ? 0 : self::PACE - intdiv(hrtime(true) - self::$called, 1_000);
        if ($wait > 0) {
            $this->sleeper->usleep($wait);
        }
        self::$called = hrtime(true);
    }
}

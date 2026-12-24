<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * For a request whose work must not stop halfway (the webhook, /cron, an update step): keep going when the caller hangs
 * up, within a time limit of its own instead of the host's default. Does nothing to the command line's (unlimited) time.
 */
final class LongRunning
{
    public static function keepGoing(int $seconds): void
    {
        ignore_user_abort(true);

        // A host may have taken set_time_limit() away (disable_functions): the default limit stands then.
        if (PHP_SAPI !== 'cli' && function_exists('set_time_limit')) {
            set_time_limit($seconds);
        }
    }

    /**
     * Seconds a request may work before it answers and asks to be called again: `$seconds`, or half of PHP's own limit
     * where that is less. The web server's limit, often shorter than PHP's, cannot be read: `$seconds` stays well within it.
     */
    public static function share(int $seconds): float
    {
        $limit = (int) ini_get('max_execution_time');

        return $limit > 0 ? min($seconds, $limit / 2) : $seconds;
    }
}

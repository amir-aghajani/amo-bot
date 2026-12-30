<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Stars;

use App\Core\Security\RateLimiter;
use App\Core\Security\ThrottleUnavailableException;
use App\Modules\Bots\CurrentBot;
use Psr\Log\LoggerInterface;

/**
 * The log's lines about payments in Stars that whoever writes to a bot can bring about: an agent knows their webhook's
 * secret, so what it is sent may be forged, and the log is one for the whole installation. LOGGED lines of a kind are
 * written per bot in WINDOW seconds, and one more that says the rest are not.
 */
final class StarsLog
{
    public const LOGGED = 10;

    private const WINDOW = 600;

    public function __construct(
        private readonly RateLimiter $counts,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Writes a line of the kind `$kind` while the current bot's window of it has room.
     *
     * @param \Psr\Log\LogLevel::* $level
     * @param array<string, mixed> $context
     */
    public function write(string $level, string $kind, string $message, array $context): void
    {
        try {
            $count = $this->counts->hit("stars-log|{$kind}|" . CurrentBot::id(), self::WINDOW);
        } catch (ThrottleUnavailableException) {
            // Uncounted they would fill the log; the throttle's folder is told of where it matters.
            return;
        }
        if ($count <= self::LOGGED) {
            $this->logger->log($level, $message, $context);
        } elseif ($count === self::LOGGED + 1) {
            $this->logger->log($level, $message . '; more of these within {minutes} minutes go unlogged', $context + ['minutes' => intdiv(self::WINDOW, 60)]);
        }
    }

    /** Words anyone may have sent, for a line: `$most` bytes of them, on one line. */
    public static function said(string $words, int $most): string
    {
        return (string) json_encode(mb_strcut($words, 0, $most), JSON_INVALID_UTF8_SUBSTITUTE);
    }
}

<?php

declare(strict_types=1);

namespace App\Core\Scheduling;

use App\Core\Support\Files;
use Illuminate\Support\Carbon;

/**
 * How long the shop was last held for an update (Installation::isBehind(), public/index.php's flag), kept in a file: no
 * gateway is asked and no callback acted on meanwhile, so the hours a payment is asked about after its page closed do not
 * count that time (ScheduleSettings::lateHours()). Begun by whichever door first finds the shop held, ended by the first
 * scheduler run after it. Nothing here may fail the request or the run it is called from.
 */
final class HeldTime
{
    /** The file's path from the app's folder; public/index.php writes it before there is a container. */
    public const FILE = 'storage/held-time.json';

    /** A hold that begins this soon after the last one goes on from it: what was not asked about since still waits. */
    private const JOINED_SECONDS = 72 * 3600;

    public function __construct(private readonly string $path) {}

    /** The shop is held now: noted once a hold. */
    public function begin(): void
    {
        $kept = $this->read();
        if ($kept !== null && $kept['until'] === null) {
            return;
        }
        $now = Carbon::now()->getTimestamp();
        $before = $kept !== null && $now - $kept['until'] < self::JOINED_SECONDS ? max(0, $kept['until'] - $kept['since']) : 0;
        $this->write($now - $before, null);
    }

    /** The shop is open: the hold, if one was on, ended now. */
    public function end(): void
    {
        $kept = $this->read();
        if ($kept !== null && $kept['until'] === null) {
            $this->write($kept['since'], Carbon::now()->getTimestamp());
        }
    }

    /**
     * The hours a wait of `$hours` is longer by, so that the time the shop was held is no part of it: the last hold's, whole
     * hours, for the first `$hours` (one at least) after it ended; none otherwise.
     */
    public function addedTo(int $hours): int
    {
        $kept = $this->read();
        if ($kept === null) {
            return 0;
        }
        $now = Carbon::now()->getTimestamp();
        $until = $kept['until'] ?? $now;

        return $now - $until < max(1, $hours) * 3600 ? intdiv(max(0, $until - $kept['since']) + 3599, 3600) : 0;
    }

    /** @return array{since: int, until: int|null}|null */
    private function read(): ?array
    {
        $kept = json_decode(Files::read($this->path) ?? '', true);
        if (!is_array($kept) || !is_int($kept['since'] ?? null)) {
            return null;
        }

        return ['since' => $kept['since'], 'until' => is_int($kept['until'] ?? null) ? $kept['until'] : null];
    }

    private function write(int $since, ?int $until): void
    {
        try {
            Files::writeAtomically($this->path, (string) json_encode(['since' => $since, 'until' => $until]));
        } catch (\RuntimeException) {
            // A folder that takes no file: the wait keeps the length the owner set.
        }
    }
}

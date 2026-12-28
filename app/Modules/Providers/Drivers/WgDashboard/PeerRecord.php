<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgDashboard;

/**
 * The shop's own record of a peer, kept between brackets in the peer's notes. WGDashboard gives a peer no quota and no
 * end of its own: they are jobs, which it drops once they ran, and from a peer that is switched off after half an hour.
 * What was sold is then nowhere on the panel but here.
 *
 *     [shop:1 quota=32212254720 end=2027-01-23T12:00:00Z until=2027-01-23T13:00:00 jobs=9f86d081884c7d65,60303ae22b998861 state=on]
 *
 * The version of the record; the quota in bytes (0: none); the end as a UTC instant (or `never`); the same end as the
 * panel's clock was told it (`-` for none); the ids of the quota's and the end's job (`-` for one that is not there);
 * and whether the shop has the peer switched on or off — or `new`, for one whose jobs are not made yet, which is no
 * finished sale. What stands around it is the shop's comment, or the owner's own words. It is all one line: the
 * panel edits notes in a field of one line, which joins several without a space once they are changed there.
 */
final class PeerRecord
{
    public const NEW = 'new';
    public const ON = 'on';
    public const OFF = 'off';

    /** The last end there is (unix seconds): a job's year has four digits, and a panel's clock may be ahead of UTC. */
    public const LAST_END = 253_402_128_000;

    /** What a record begins with, whatever its version. */
    private const MARK = '[shop:';

    private const RECORD = '/\[shop:1 quota=(\d{1,19}) end=(never|\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ) until=(-|\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d) jobs=(-|[0-9a-f]{16}),(-|[0-9a-f]{16}) state=(new|on|off)\]/';

    public function __construct(
        /** Bytes; 0: no quota. */
        public readonly int $quota,
        /** Unix seconds; null: no end. */
        public readonly ?int $end,
        /** NEW, ON or OFF. */
        public readonly string $state,
        /** The end as its job was given it, by the panel's own clock ("2027-01-23 13:00:00"); '' without one. */
        public readonly string $until = '',
        /** The shop's part of the quota job's id; '' without one. */
        public readonly string $quotaJob = '',
        /** The shop's part of the end job's id; '' without one. */
        public readonly string $endJob = '',
    ) {}

    /** Whether notes hold a record of the shop's, readable or not. */
    public static function isIn(string $notes): bool
    {
        return str_contains($notes, self::MARK);
    }

    /**
     * The record in a peer's notes; null when they hold none (a peer the shop did not make).
     *
     * @throws WgDashboardApiException when a record is begun there and is not as the shop writes it, or is there twice:
     *                                 what was sold is not guessed from it
     */
    public static function read(string $notes): ?self
    {
        $begun = substr_count($notes, self::MARK);
        if ($begun === 0) {
            return null;
        }
        if ($begun > 1 || preg_match(self::RECORD, $notes, $parts) !== 1) {
            throw WgDashboardApiException::recordUnreadable();
        }
        [, $quota, $end, $until, $quotaJob, $endJob, $state] = $parts;
        $word = static fn(string $part): string => $part === '-' ? '' : str_replace('T', ' ', $part);
        $ends = $end === 'never' ? null : PeerJob::momentOf(rtrim($word($end), 'Z'));
        // A moment no calendar has ("2027-02-31", 25 o'clock), or past what a job can say, is none the shop wrote.
        if (($end !== 'never' && ($ends === null || $ends < 0 || $ends > self::LAST_END)) || ($until !== '-' && PeerJob::momentOf($word($until)) === null)) {
            throw WgDashboardApiException::recordUnreadable();
        }

        return new self((int) $quota, $ends, $state, $word($until), $word($quotaJob), $word($endJob));
    }

    /**
     * The notes with this record in them: it first, then the shop's comment — without one (null), what the notes said
     * beside a record.
     */
    public function in(string $notes, ?string $comment): string
    {
        // A record an edit cut short has no end to go by: what follows it up to the next bracket, or all of it, goes too.
        $rest = trim((string) preg_replace(['/\[shop:[^\]]*\]?/', '/\s+/u'], ' ', $comment ?? $notes));

        return $this->text() . ($rest !== '' ? " {$rest}" : '');
    }

    /** Whether the other record sells the same: the quota, the end and the switch, whatever its jobs are. */
    public function sellsAs(self $other): bool
    {
        return [$this->quota, $this->end, $this->state] === [$other->quota, $other->end, $other->state];
    }

    private function text(): string
    {
        $or = static fn(string $part): string => $part !== '' ? $part : '-';

        return sprintf(
            '%s1 quota=%d end=%s until=%s jobs=%s,%s state=%s]',
            self::MARK,
            $this->quota,
            $this->end !== null ? gmdate('Y-m-d\TH:i:s\Z', $this->end) : 'never',
            $or(str_replace(' ', 'T', $this->until)),
            $or($this->quotaJob),
            $or($this->endJob),
            $this->state,
        );
    }
}

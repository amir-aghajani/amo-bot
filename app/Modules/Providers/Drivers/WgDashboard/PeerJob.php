<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\WgDashboard;

use App\Modules\Providers\Support\Raw;
use App\Support\Traffic;

/**
 * One of a peer's jobs as WGDashboard keeps it (PeerJob.py): when a field of the peer passes a value, restrict the peer.
 * It is how the panel holds a peer to a quota (`total_data`, in GiB) or to an end (`date`, by its host's clock). Its
 * thread runs them every three minutes (PeerJobs.runJob()).
 *
 * **The panel checks no value as a job is saved, and one it cannot read stops every job of the panel**: its `float()` or
 * `strptime()` throws out of the loop over all of them, and the thread begins again without a pause. So a value is made
 * here alone, in the one form each parser takes, and held to that form before it is sent (checked()).
 *
 * The shop chooses a job's id, and it says two things: when the job was made, so that one left by a change that broke off
 * is told from one of a change still at work (madeAt()); and, for a job put back where the panel lost one, which it
 * stands for (inPlaceOf()) — the panel keeps the row of a job it dropped, and takes no other by that id.
 */
final class PeerJob
{
    public const QUOTA = 'total_data';
    public const END = 'date';

    /** What the id of a job of the shop's begins with; the panel makes a job by whatever id it is given. */
    private const ID = 'shop-';

    /**
     * An id of the shop's: the mark its record names it by — when it was made, then four random bytes —, and for one put
     * back when that was, a checksum of the value it was given (wasChanged()), and four random bytes: many put back in
     * one moment may all stand for a job that had no name.
     */
    private const ID_PARTS = '/^shop-(([0-9a-f]{8})[0-9a-f]{8})(?:-([0-9a-f]{8})-([0-9a-f]{8})-[0-9a-f]{8})?\z/';

    /** The mark of a job the record names none for: of a peer that was not to run, and was let in by hand. */
    private const UNNAMED = '0000000000000000';

    /** The most digits after the point: a byte is 9.3e-10 GiB, so ten tell every byte apart. */
    private const DIGITS = 10;

    private const QUOTA_VALUE = '/^\d{1,10}(?:\.\d{1,10})?\z/';
    private const END_VALUE = '/^(\d{4})-(\d\d)-(\d\d) (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d\z/';

    private function __construct(
        /** The job's whole id on the panel. */
        public readonly string $id,
        public readonly string $field,
        public readonly string $value,
    ) {}

    /** A new job that restricts the peer past `$bytes` of traffic. */
    public static function quota(int $bytes): self
    {
        return new self(self::newId(), self::QUOTA, self::checked(self::QUOTA, self::gib($bytes)));
    }

    /** A new job that restricts the peer once the panel's clock has passed `$local` (PanelClock::local()). */
    public static function end(string $local): self
    {
        return new self(self::newId(), self::END, self::checked(self::END, $local));
    }

    /** The same job for another moment. */
    public function until(string $local): self
    {
        return new self($this->id, self::END, self::checked(self::END, $local));
    }

    /** This job as the one that stands for the job the record names by `$mark`, which the panel lost. */
    public function inPlaceOf(string $mark): self
    {
        return new self(sprintf('%s%s-%08x-%08x-%s', self::ID, $mark !== '' ? $mark : self::UNNAMED, now()->getTimestamp(), crc32($this->value), bin2hex(random_bytes(4))), $this->field, $this->value);
    }

    /** What the shop's record names the job by (PeerRecord); '' for a job that is not the shop's. */
    public function mark(): string
    {
        return $this->parts()[1] ?? '';
    }

    /** When the shop made the job, by its own clock (unix seconds); null for a job that is not the shop's. */
    public function madeAt(): ?int
    {
        $parts = $this->parts();

        return $parts === [] ? null : (int) hexdec($parts[3] ?? $parts[2]);
    }

    /** Whether the value is another than `$given`, or than the one a job put back was given: its owner changed it. */
    public function wasChanged(string $given): bool
    {
        $sum = $this->parts()[4] ?? null;

        return $sum !== null ? $sum !== sprintf('%08x', crc32($this->value)) : $this->value !== $given;
    }

    /**
     * The jobs that hold the peer to a quota or an end by restricting it, whoever made them. Any other — one that
     * deletes the peer, or starts its traffic afresh — is the owner's own, and no business of the shop's.
     *
     * @param array<string, mixed> $peer
     * @return list<self>
     */
    public static function of(array $peer): array
    {
        $jobs = [];
        foreach (Raw::objectsOf($peer['jobs'] ?? null) as $job) {
            $field = Raw::string($job, 'Field');
            if (in_array($field, [self::QUOTA, self::END], true) && Raw::string($job, 'Operator') === 'lgt' && Raw::string($job, 'Action') === 'restrict' && Raw::string($job, 'JobID') !== '') {
                $jobs[] = new self(Raw::string($job, 'JobID'), $field, Raw::string($job, 'Value'));
            }
        }

        return $jobs;
    }

    /**
     * The job on `$field` the shop's record names by `$mark` ('' : none), among `$jobs`, or one put back in its place;
     * null when the panel has neither.
     *
     * @param list<self> $jobs
     */
    public static function marked(array $jobs, string $field, string $mark): ?self
    {
        foreach ($jobs as $job) {
            if ($job->field === $field && $job->mark() === ($mark !== '' ? $mark : self::UNNAMED)) {
                return $job;
            }
        }

        return null;
    }

    /**
     * The bytes a quota job allows — one byte for a job that allows none, as 0 would say "no limit" —; null for a value
     * that is no number.
     */
    public function bytes(): ?int
    {
        $value = trim($this->value);

        return is_numeric($value) && (float) $value * Traffic::GIGABYTE < PHP_INT_MAX ? (int) round(max(1.0, (float) $value * Traffic::GIGABYTE)) : null;
    }

    /** The moment of an end job by the panel's clock, as if that clock were UTC (unix seconds); null for no such moment. */
    public function moment(): ?int
    {
        return self::momentOf($this->value);
    }

    /**
     * `$local` ("2027-01-23 13:00:00"), written as an end job is given it, as if it were UTC (unix seconds); null for
     * anything else, and for a moment no calendar has.
     */
    public static function momentOf(string $local): ?int
    {
        return self::fits(self::END, $local) ? (new \DateTimeImmutable($local, new \DateTimeZone('UTC')))->getTimestamp() : null;
    }

    /**
     * What the panel's routes about jobs take of it.
     *
     * @return array{JobID: string, Field: string, Operator: string, Value: string, Action: string}
     */
    public function fields(): array
    {
        return ['JobID' => $this->id, 'Field' => $this->field, 'Operator' => 'lgt', 'Value' => self::checked($this->field, $this->value), 'Action' => 'restrict'];
    }

    /** A quota in GiB as the panel's `float()` reads it, without an exponent, a sign or zeros at its end. */
    private static function gib(int $bytes): string
    {
        return rtrim(rtrim(sprintf('%.' . self::DIGITS . 'F', $bytes / Traffic::GIGABYTE), '0'), '.');
    }

    /** `$value`, once it is one the panel's own parser takes; nothing else is ever sent. */
    private static function checked(string $field, string $value): string
    {
        return self::fits($field, $value) ? $value : throw new \InvalidArgumentException("\"{$value}\" is no value for a WGDashboard job on {$field}.");
    }

    private static function fits(string $field, string $value): bool
    {
        if ($field === self::QUOTA) {
            return preg_match(self::QUOTA_VALUE, $value) === 1;
        }

        return preg_match(self::END_VALUE, $value, $date) === 1 && checkdate((int) $date[2], (int) $date[3], (int) $date[1]);
    }

    private static function newId(): string
    {
        return sprintf('%s%08x%s', self::ID, now()->getTimestamp(), bin2hex(random_bytes(4)));
    }

    /** @return array<int, string> The parts of an id of the shop's (ID_PARTS); empty for another's */
    private function parts(): array
    {
        return preg_match(self::ID_PARTS, $this->id, $parts) === 1 ? $parts : [];
    }
}

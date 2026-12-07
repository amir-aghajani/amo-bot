<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * Where a value of a user is in the answer, and the unit it is in: traffic in bytes, kb, mb or gb; a deadline in unix
 * seconds or milliseconds, ISO 8601, or days left; a term waiting for the first connection in seconds or days; a
 * presence as true/false or the moment last seen; a count (the IP limit) in none.
 */
final readonly class Value
{
    public const TRAFFIC = ['bytes', 'kb', 'mb', 'gb'];
    public const MOMENT = ['unix', 'unix_ms', 'iso', 'days_left'];
    public const TERM = ['seconds', 'days'];
    public const PRESENCE = ['bool', 'unix', 'unix_ms', 'iso'];

    public function __construct(
        public string $path,
        /** Null for a count. */
        public ?string $unit = null,
    ) {}

    /**
     * @param list<string>|null $units The units it may be in; null for a count, which has none
     */
    public static function read(mixed $raw, string $where, ?array $units, Problems $problems): ?self
    {
        // A count's `unit`, if any is sent, is not read.
        $raw = $problems->object($raw, $where, ['path', 'unit']);
        if ($raw === null) {
            return null;
        }
        $path = $problems->path($raw['path'] ?? null, "{$where} › مسیر", required: true);
        $unit = $units === null ? null : $problems->choice($raw['unit'] ?? null, "{$where} › واحد", $units);

        return $path === null || ($units !== null && $unit === null) ? null : new self($path, $unit);
    }

    /** @return array{path: string, unit?: string} */
    public function toArray(): array
    {
        return ['path' => $this->path] + ($this->unit !== null ? ['unit' => $this->unit] : []);
    }
}

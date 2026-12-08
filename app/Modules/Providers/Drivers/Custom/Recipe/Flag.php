<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

use App\Modules\Providers\Drivers\Custom\Paths;

/**
 * A yes or no an answer says by a value (`{"path": "is_expired", "values": [true]}`): yes while the value at `path` is
 * one of `values` (`1` and `"1"`, `true` and `"true"` the same) — a user ended now (`user.ended`), a panel account
 * blocked (`balance.blocked`).
 */
final readonly class Flag
{
    /** The most values listed. */
    private const MOST = 20;

    /** @param list<mixed> $values Scalars */
    public function __construct(
        public string $path,
        public array $values,
    ) {}

    /** @param string $valuesLabel The values' field in the editor's words */
    public static function read(mixed $raw, string $where, string $valuesLabel, Problems $problems): ?self
    {
        $raw = $problems->object($raw, $where, ['path', 'values']);
        if ($raw === null) {
            return null;
        }
        $path = $problems->path($raw['path'] ?? null, "{$where} › مسیر", required: true);
        $listed = $raw['values'] ?? null;
        if (!is_array($listed) || !array_is_list($listed) || $listed === [] || count($listed) > self::MOST) {
            $problems->add("{$where} › {$valuesLabel}", sprintf('فهرست مقدارها را بدهید (مثل [true])، حداکثر %d تا.', self::MOST));

            return null;
        }
        $before = count($problems->all());
        $values = [];
        foreach ($listed as $value) {
            $values[] = $problems->scalar($value, "{$where} › {$valuesLabel}");
        }

        return $path === null || count($problems->all()) > $before ? null : new self($path, $values);
    }

    /** Whether `$answer` (decoded JSON) holds one of the values at the path. */
    public function holds(mixed $answer): bool
    {
        [$found, $value] = Paths::get($answer, $this->path);
        if (!$found) {
            return false;
        }
        foreach ($this->values as $expected) {
            if (Paths::same($value, $expected)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{path: string, values: list<mixed>} */
    public function toArray(): array
    {
        return ['path' => $this->path, 'values' => $this->values];
    }
}

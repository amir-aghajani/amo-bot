<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

use App\Modules\Providers\Drivers\Custom\Paths;

/**
 * A request's extra test of a 2xx answer (`ok`): the value at `path` equals `equals` — for a panel that answers a refusal
 * with a success status and says it in its body (`{"success": false}`).
 */
final readonly class Expect
{
    public function __construct(
        public string $path,
        public mixed $equals,
    ) {}

    public static function read(mixed $raw, string $where, Problems $problems): ?self
    {
        $raw = $problems->object($raw, $where, ['path', 'equals']);
        if ($raw === null) {
            return null;
        }
        $path = $problems->path($raw['path'] ?? null, "{$where} › مسیر در جواب");
        if (!array_key_exists('equals', $raw)) {
            $problems->add($where, '«برابر با» داده نشده است (equals).');

            return null;
        }
        $equals = $problems->scalar($raw['equals'], "{$where} › برابر با");

        return $path === null ? null : new self($path, $equals);
    }

    /** Whether `$answer` (decoded JSON) holds `equals` at `path`. */
    public function holds(mixed $answer): bool
    {
        [$found, $value] = Paths::get($answer, $this->path);

        return $found && Paths::same($value, $this->equals);
    }

    /** Whether `$answer` has anything at `path`: one without it says neither yes nor no. */
    public function says(mixed $answer): bool
    {
        return Paths::get($answer, $this->path)[0];
    }

    /** @return array{path: string, equals: mixed} */
    public function toArray(): array
    {
        return ['path' => $this->path, 'equals' => $this->equals];
    }
}

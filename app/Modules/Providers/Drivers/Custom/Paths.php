<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

/**
 * Where things are in a panel's answer, as the recipe says it: a dot path ("data.user.name"), a segment of digits an
 * item of a list ("data.users.0.name"), "" the whole answer. No wildcards, no expressions: the owner never writes code.
 */
final class Paths
{
    /**
     * The value at `$path` in `$data` (decoded JSON): [found, value].
     *
     * @return array{bool, mixed}
     */
    public static function get(mixed $data, string $path): array
    {
        if ($path === '') {
            return [true, $data];
        }
        foreach (explode('.', $path) as $segment) {
            if (!is_array($data)) {
                return [false, null];
            }
            $key = preg_match('/^\d+\z/', $segment) === 1 ? (int) $segment : $segment;
            if (!array_key_exists($key, $data)) {
                return [false, null];
            }
            $data = $data[$key];
        }

        return [true, $data];
    }

    /**
     * Whether an answer's value is the recipe's: the same JSON value, or the same when spelled out — `1` and `"1"`,
     * `true` and `"true"` —, so a panel's loosely typed answer still reads.
     */
    public static function same(mixed $value, mixed $expected): bool
    {
        if ($value === $expected) {
            return true;
        }
        if (!is_scalar($value) || !is_scalar($expected)) {
            return false;
        }
        if (is_numeric($value) && is_numeric($expected)) {
            return (float) $value === (float) $expected;
        }

        return strtolower(Vars::spelled($value)) === strtolower(Vars::spelled($expected));
    }

    /** A value as text for a search in it: a scalar spelled, a list or an object as its JSON, nothing as empty. */
    public static function text(mixed $value): string
    {
        return match (true) {
            is_array($value) => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => Vars::spelled($value),
        };
    }
}

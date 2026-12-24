<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * What a field's `pattern` (a regular expression, as the description writes it) says of the texts it takes, for the names
 * and secrets the shop makes: read as text, never run.
 */
final class TextPattern
{
    /** The longest pattern read, in bytes: a rule of names is far shorter. */
    private const LONGEST = 500;

    /** `$field`'s pattern; '' for none, or one longer than any rule of names. */
    public static function of(?Field $field): string
    {
        $pattern = $field?->schema['pattern'] ?? null;

        return is_string($pattern) && strlen($pattern) <= self::LONGEST ? $pattern : '';
    }

    /**
     * The shortest and longest text a simple pattern takes — each class or letter once, or as its quantifier says
     * (`^[a-z]\w{2,15}$` 3 to 16) —; null for either where it is unbounded or the pattern is not that simple.
     *
     * @return array{int|null, int|null}
     */
    public static function lengths(string $pattern): array
    {
        $body = (string) preg_replace('/^\^|\$\z/', '', $pattern);
        if ($body === '' || preg_match('/[()|]/', $body) === 1) {
            return [null, null];
        }
        $min = 0;
        $max = 0;
        for ($at = 0; $at < strlen($body); $at += strlen($token[0])) {
            // One class, escaped letter or letter, and how many times.
            if (preg_match('/\G(?:\[(?:\\\\.|[^\]\\\\])*+\]|\\\\.|[^\[\\\\])(\{(\d++)(?:,(\d*+))?\}|[+*?])?/s', $body, $token, 0, $at) !== 1) {
                return [null, null];
            }
            [$least, $most] = match ($token[1] ?? '') {
                '' => [1, 1],
                '+' => [1, null],
                '*' => [0, null],
                '?' => [0, 1],
                default => [(int) $token[2], ($token[3] ?? $token[2]) === '' ? null : (int) ($token[3] ?? $token[2])],
            };
            $min += $least;
            $max = $max === null || $most === null ? null : $max + $most;
        }

        return [$min > 0 ? $min : null, $max];
    }

    /**
     * The characters a name's pattern allows, as the recipe's choices name them, whether only lowercase letters, and
     * whether `_` is among them; null for a pattern of no character class read.
     *
     * @return array{string, bool, bool}|null
     */
    public static function characters(string $pattern): ?array
    {
        if (preg_match_all('/\[[^\]]++\]|\\\\w/', $pattern, $classes) === 0) {
            return null;
        }
        $all = implode('', $classes[0]);
        $word = str_contains($all, '\w');
        $upper = $word || str_contains($all, 'A-Z');
        $chars = match (true) {
            str_contains($all, '.') => 'a-zA-Z0-9_.-',
            preg_match('/-\]|\[-|\\\\-/', $all) === 1 => 'a-zA-Z0-9_-',
            $upper => 'a-zA-Z0-9_',
            default => 'a-z0-9_',
        };

        return [$chars, !$upper, $word || str_contains($all, '_')];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\MirzaBot;

use App\Support\Money;
use App\Support\Persian;

/**
 * A value of MirzaBot's database as it writes it, read — and of Faoxima's, descended from it: text whose placeholders
 * («none», «null») mean nothing, numbers kept as text (Persian digits or thousands separators now and then), unix times,
 * comma-separated lists, the chats its customers must join.
 */
final class Cell
{
    /** What the bot writes in a text column that holds nothing (it never leaves one empty when it can say so). */
    private const PLACEHOLDERS = ['none', 'null'];

    /** Trimmed text; null for none, blank or a placeholder. */
    public static function text(?string $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' || in_array(strtolower($text), self::PLACEHOLDERS, true) ? null : $text;
    }

    /**
     * What an import knows a discount or gift code by: the code, or — a row that holds none, which the report names as
     * unreadable — its row's number («#12»).
     *
     * @param array<string, ?string> $row
     */
    public static function codeKey(string $code, array $row, int $seq): string
    {
        return $code !== '' ? $code : '#' . (self::text($row['id'] ?? null) ?? $seq);
    }

    /**
     * A number in its plainest digits ("10", "12.5", "-3"): Persian digits read, thousands set apart in threes ("10,000")
     * too, trailing zeros dropped; null for anything that is no number — a separator anywhere else ("1,5") with it, never
     * read as another number.
     *
     * @return numeric-string|null
     */
    public static function number(?string $value): ?string
    {
        $text = str_replace('،', ',', Persian::latinDigits(trim((string) $value)));
        if (preg_match('/^-?(?:\d{1,15}|\d{1,3}(?:[, ]\d{3}){1,4})(?:\.\d+)?$/D', $text) !== 1) {
            return null;
        }
        $plain = bcadd(str_replace([',', ' '], '', $text), '0', 6);
        $plain = str_contains($plain, '.') ? rtrim(rtrim($plain, '0'), '.') : $plain;

        return $plain === '-0' ? '0' : $plain;
    }

    /** Whether each value is a number or says nothing: what the bot meant is known, where whole() and amount() give 0. */
    public static function readable(?string ...$values): bool
    {
        foreach ($values as $value) {
            if (self::text($value) !== null && self::number($value) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether each value is a whole number from 0 up, or says nothing — a code's uses and its limits of them —: whole()
     * would cut «0.5» to 0, no limit, and fewer uses than none leave more than the limit.
     */
    public static function readableCount(?string ...$values): bool
    {
        foreach ($values as $value) {
            if (self::text($value) !== null && !ctype_digit((string) self::number($value))) {
                return false;
            }
        }

        return true;
    }

    /** A whole number; 0 for none (a fraction is cut). */
    public static function whole(?string $value): int
    {
        $number = self::number($value);

        return $number === null ? 0 : (int) $number;
    }

    /** Toman as the shop keeps it ("120000.00"); 0 for none. */
    public static function amount(?string $value): string
    {
        return Money::normalize(self::number($value) ?? '0');
    }

    /** A moment kept as unix seconds; null for none, 0 or anything else. */
    public static function moment(?string $value): ?\DateTimeImmutable
    {
        $seconds = trim((string) $value);

        return preg_match('/^[1-9]\d{0,10}$/D', $seconds) === 1 ? new \DateTimeImmutable('@' . $seconds) : null;
    }

    /** Whether a value is a moment or says there is none (0, blank): what the bot meant is known, where moment() gives null. */
    public static function readableMoment(?string $value): bool
    {
        return self::text($value) === null || self::number($value) === '0' || self::moment($value) !== null;
    }

    /**
     * A comma-separated list, each item trimmed, blanks and repeats left out.
     *
     * @return list<string>
     */
    public static function list(?string $value): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), explode(',', (string) $value)), static fn(string $item): bool => $item !== '')));
    }

    /**
     * A value kept as JSON — an object or a list —, decoded; empty for none, or anything else.
     *
     * @return array<array-key, mixed>
     */
    public static function json(?string $value): array
    {
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * A required channel (`channels.link`) as the bot asks Telegram about it — a -100… chat id, or an @username kept with
     * its @, bare, or in a t.me link; null for none of those (an invite link).
     */
    public static function chat(string $link): ?string
    {
        return match (true) {
            preg_match('/^-\d{5,18}$/D', $link) === 1, preg_match('/^@[A-Za-z][A-Za-z0-9_]{3,31}$/D', $link) === 1 => $link,
            preg_match('~^(?:https?://)?(?:www\.)?(?:t\.me|telegram\.me|telegram\.dog)/(?:s/)?([A-Za-z][A-Za-z0-9_]{3,31})/?(?:\?.*)?$~Di', $link, $match) === 1 && strtolower($match[1]) !== 'joinchat' => '@' . $match[1],
            preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/D', $link) === 1 => '@' . $link,
            default => null,
        };
    }
}

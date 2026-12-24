<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Text cut to a length in characters (a ticket's subject, a button's label) — text sized for Telegram is counted as
 * Telegram counts it instead: Telegram\Api\Limits::fit() —, text that shows nothing told apart (blank()), text
 * without the direction marks pasted with it (undirected()), and Latin text set apart in a Persian line (isolated()).
 */
final class Text
{
    /**
     * What draws nothing: a space of any kind (a no-break space among them), a control or format character (zero-width
     * ones), and the letters and marks made to look empty — the Hangul fillers, the blank Braille pattern, the combining
     * grapheme joiner, the Khmer inherent vowels — that a Telegram name made to look empty is typed with.
     */
    private const INVISIBLE = '/[\p{Z}\p{Cc}\p{Cf}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{2800}\x{3164}\x{FFA0}]+/u';

    /** The marks that set a text's direction and draw nothing: LRM, RLM, ALM, the embeddings, overrides and isolates. */
    private const DIRECTION_MARKS = '/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** `$text` without its direction marks, as a value copied from a message carries them; text that is not UTF-8 as it is. */
    public static function undirected(string $text): string
    {
        return preg_replace(self::DIRECTION_MARKS, '', $text) ?? $text;
    }

    /**
     * `$text` — a Latin name, a handle, an address, a code — set apart in a Persian line by Unicode's isolates
     * (U+2068 … U+2069), so each reads in its own order. Plain text: whoever writes HTML escapes it (Admin\Ui\Fmt::ltr()).
     */
    public static function isolated(string $text): string
    {
        return "\u{2068}{$text}\u{2069}";
    }

    /** Whether `$text` shows nothing at all (INVISIBLE characters alone, or none). */
    public static function blank(string $text): bool
    {
        return preg_replace(self::INVISIBLE, '', $text) === '';
    }

    /**
     * `$text` when it fits `$max` characters, else cut to `$max` with «…» included. `$atWord` cuts at the last space in
     * the second half, so no word is left in pieces.
     */
    public static function fit(string $text, int $max, bool $atWord = false): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        $kept = mb_substr($text, 0, max(0, $max - 1));
        $space = $atWord ? mb_strrpos($kept, ' ') : false;
        if ($space !== false && $space >= intdiv($max, 2)) {
            $kept = mb_substr($kept, 0, $space);
        }

        return rtrim($kept) . '…';
    }
}

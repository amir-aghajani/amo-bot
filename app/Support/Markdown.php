<?php

declare(strict_types=1);

namespace App\Support;

/** Markdown shown as it is written (a release's notes): cut where a reader would stop, never inside a link or a code span. */
final class Markdown
{
    /** A line that begins a block: a list item, a heading. */
    private const BLOCK = '/^\s*(?:[-*+]|\d+[.)])\s|^#{1,6}\s/';

    private const HEADING = '/^#{1,6}\s/';

    /**
     * The longest start of `$text` within `$units` (UTF-16 units, as Telegram and a browser count) that ends with a
     * paragraph or a list item, no heading left last without its text. A first paragraph longer than that is cut between
     * two words, with «…». The text itself when it fits.
     */
    public static function start(string $text, int $units): string
    {
        if (self::length($text) <= $units) {
            return $text;
        }

        $kept = [];
        $whole = 0;
        $length = 0;
        $fenced = false;
        foreach (explode("\n", $text) as $line) {
            if (!$fenced && (trim($line) === '' || preg_match(self::BLOCK, $line) === 1)) {
                $whole = count($kept);
            }
            $length += self::length($line) + ($kept === [] ? 0 : 1);
            if ($length > $units) {
                break;
            }
            $kept[] = $line;
            $fenced = $fenced !== (preg_match('/^\s*(?:```|~~~)/', $line) === 1);
        }
        $kept = array_slice($kept, 0, $whole);
        while ($kept !== [] && (trim(end($kept)) === '' || preg_match(self::HEADING, end($kept)) === 1)) {
            array_pop($kept);
        }

        return $kept !== [] ? implode("\n", $kept) : self::inside($text, $units);
    }

    /** The start of a paragraph longer than `$units`, cut after a word, before the link or the code span it would end in. */
    private static function inside(string $text, int $units): string
    {
        $start = mb_convert_encoding(mb_strcut(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8'), 0, max(0, $units - 1) * 2, 'UTF-16LE'), 'UTF-8', 'UTF-16LE');
        $end = strlen($start);
        $space = strrpos($start, ' ');
        if ($space !== false && $space > 0) {
            $end = $space;
        }

        return rtrim(substr($start, 0, self::before($text, $end))) . '…';
    }

    /**
     * Where to cut `$text` at `$end` or before it: at the start of the code span (a run of backticks to the next as long)
     * or the link it falls in. One pass, whatever the text: a pattern's work would grow with the square of a hostile one.
     */
    private static function before(string $text, int $end): int
    {
        preg_match_all('/`+/', $text, $runs, PREG_OFFSET_CAPTURE);
        $places = [];
        $passed = [];
        foreach ($runs[0] as [$run, $at]) {
            $places[strlen($run)][] = $at;
        }
        // The first `$mark` at or after a place that only moves on, each part of the text looked through once.
        $found = [];
        $next = static function (string $mark, int $from) use ($text, &$found): int {
            if (($found[$mark] ?? -1) < $from) {
                $at = strpos($text, $mark, $from);
                $found[$mark] = $at === false ? PHP_INT_MAX : $at;
            }

            return $found[$mark];
        };
        $at = 0;
        while (($at += strcspn($text, '`[', $at)) < $end) {
            $past = $at + 1;
            if ($text[$at] === '`') {
                $length = strspn($text, '`', $at);
                $passed[$length] ??= 0;
                while (($places[$length][$passed[$length]] ?? PHP_INT_MAX) <= $at) {
                    $passed[$length]++;
                }
                $past = ($places[$length][$passed[$length]] ?? $at) + $length;
            } else {
                $close = $next(']', $past);
                if ($close !== PHP_INT_MAX && ($text[$close + 1] ?? '') === '(' && $next(')', $close + 2) !== PHP_INT_MAX) {
                    $past = $next(')', $close + 2) + 1;
                }
            }
            if ($past > $end) {
                return $at;
            }
            $at = $past;
        }

        return $end;
    }

    private static function length(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }
}

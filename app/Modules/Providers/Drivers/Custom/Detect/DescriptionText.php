<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Support\Persian;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The text of an API description decoded into arrays, JSON or YAML: capped before parsing (its size, and the parts and
 * nesting a parser would build — PHP arrays cost far more than their text), a UTF-8 or UTF-16 BOM taken off, YAML read
 * with no PHP objects, constants, custom tags or merge keys. Every refusal is one Persian line.
 *
 * What parsing may cost stays modest whatever the text (about 40 MB past what is already used, for any text the caps
 * let through; a hostile YAML of 180 KB could take 150 MB without them): the collections are counted from the text, and
 * YAML's nesting weighed as its parser copies it. YAML anchors and aliases are read — the parser shares an aliased
 * collection rather than copying it, and takes at most 128 of them a file —, but a merge key (`<<`) copies the map it
 * names at every use, so a file with one is refused (its JSON form reads).
 */
final class DescriptionText
{
    /**
     * The most collections the text may hold, counted before parsing from its brackets and the YAML blocks it opens (each
     * costs a PHP array, a few hundred bytes); a real 2 MiB description holds about 50 000.
     */
    private const MOST_PARTS = 80_000;

    /**
     * The most a YAML text may weigh: the parser copies a nested block once per level it is nested in (three times its
     * bytes, and a little more a line), so the heaviest chain of nested blocks is what it holds at its peak — measured
     * at most this many bytes of memory over every shape tried; a real 2 MiB description weighs about 36 MiB.
     */
    private const MOST_WEIGHT = 40 * 1_048_576;

    /** What a byte of a nested YAML block costs the parser at each level. */
    private const BYTE_COST = 3;

    /** What a line of a nested YAML block costs the parser at each level beside its bytes. */
    private const LINE_COST = 96;

    /** The deepest YAML block nesting read (the parser stops at 128; real descriptions nest about 20). */
    private const MOST_BLOCKS = 100;

    /** How far back in a line's code what comes before a quote is looked at, in bytes: past any anchor or tag. */
    private const LOOK_BACK = 256;

    public const TOO_BIG = "فایل توضیح \u{2068}API\u{2069} بزرگ‌تر از %s مگابایت است.";

    public const EMPTY = "فایل توضیح \u{2068}API\u{2069} خالی است.";

    public const NOT_UTF8 = "فایل توضیح \u{2068}API\u{2069} باید با کدگذاری \u{2068}UTF-8\u{2069} ذخیره شده باشد.";

    public const TOO_HEAVY = "فایل توضیح \u{2068}API\u{2069} بیش از اندازه بخش یا لایه‌های تو در تو دارد و خوانده نشد.";

    public const TOO_HEAVY_YAML = "فایل توضیح \u{2068}API\u{2069} به شکل \u{2068}YAML\u{2069} بیش از اندازه لایه‌های تو در تو دارد و خوانده نشد؛ اگر شکل \u{2068}JSON\u{2069} همین فایل را دارید، آن را بارگذاری کنید.";

    public const MERGE_KEYS = "فایل توضیح \u{2068}API\u{2069} کلید ادغام \u{2068}YAML\u{2069} (\u{2068}<<\u{2069}) دارد که خوانده نمی‌شود؛ شکل \u{2068}JSON\u{2069} همین فایل را بارگذاری کنید.";

    public const BAD_JSON = "فایل توضیح \u{2068}API\u{2069} یک \u{2068}JSON\u{2069} درست نیست.";

    public const BAD_YAML = "فایل توضیح \u{2068}API\u{2069} نه \u{2068}JSON\u{2069} درستی است نه \u{2068}YAML\u{2069} درستی.";

    public const BAD_YAML_AT = "فایل توضیح \u{2068}API\u{2069} نه \u{2068}JSON\u{2069} درستی است نه \u{2068}YAML\u{2069} درستی (اشکال نزدیک خط %s).";

    /**
     * The decoded document of `$text`; DescriptionRefused when it is too big (past MOST_BYTES as received, or once UTF-16
     * is made UTF-8 — the text parsed is never larger), empty, not UTF-8, too heavy to parse, or neither JSON nor YAML of
     * a mapping.
     *
     * @return array<mixed>
     */
    public static function decode(string $text): array
    {
        $tooBig = sprintf(self::TOO_BIG, Persian::digits(intdiv(ApiDescription::MOST_BYTES, 1_048_576)));
        if (strlen($text) > ApiDescription::MOST_BYTES) {
            throw new DescriptionRefused($tooBig);
        }
        $text = self::utf8($text);
        if (strlen($text) > ApiDescription::MOST_BYTES) {
            throw new DescriptionRefused($tooBig);
        }
        if (trim($text) === '') {
            throw new DescriptionRefused(self::EMPTY);
        }

        $json = in_array(ltrim($text)[0], ['{', '['], true);
        if ($json) {
            self::capParts(substr_count($text, '{') + substr_count($text, '['));
            try {
                $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $decoded = self::yaml($text, true);
            }
        } else {
            self::capYaml($text);
            $decoded = self::yaml(self::quoteTimes($text), false);
        }

        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new DescriptionRefused(DescriptionReader::NOT_A_DESCRIPTION);
        }

        return $decoded;
    }

    /** `$text` as UTF-8 with no BOM: UTF-16 with its BOM converted; anything else that is not UTF-8 refused. */
    private static function utf8(string $text): string
    {
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        } elseif (str_starts_with($text, "\xFF\xFE") || str_starts_with($text, "\xFE\xFF")) {
            $from = str_starts_with($text, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE';
            $body = substr($text, 2);
            if (strlen($body) % 2 !== 0 || !mb_check_encoding($body, $from)) {
                throw new DescriptionRefused(self::NOT_UTF8);
            }
            $text = mb_convert_encoding($body, 'UTF-8', $from);
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new DescriptionRefused(self::NOT_UTF8);
        }

        return $text;
    }

    /** YAML `$text` decoded, refused in the owner's words when it is not YAML (or, `$json`, a broken JSON). */
    private static function yaml(string $text, bool $json): mixed
    {
        if ($json) {
            self::capYaml($text);
        }
        set_error_handler(static function (int $level, string $message): bool {
            if (($level & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
                return true;
            }

            throw new \ErrorException($message, 0, $level);
        });
        try {
            return Yaml::parse($text, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE | Yaml::PARSE_DATETIME);
        } catch (ParseException $e) {
            if ($json) {
                throw new DescriptionRefused(self::BAD_JSON);
            }
            $line = $e->getParsedLine();

            throw new DescriptionRefused($line > 0 ? sprintf(self::BAD_YAML_AT, Persian::digits($line)) : self::BAD_YAML);
        } catch (\Throwable) {
            throw new DescriptionRefused($json ? self::BAD_JSON : self::BAD_YAML);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * YAML whose plain dates and times (`example: 2026-12-20 00:00:00`) are quoted, so they stay the text the JSON form of
     * the same description holds — the parser would make them a date that no longer says how it was written. Lines inside
     * a block scalar (`|`, `>`) are left as they are; any date this misses is written back by DescriptionDocument.
     */
    private static function quoteTimes(string $text): string
    {
        if (preg_match('/\d{4}-\d\d?-\d/', $text) !== 1) {
            return $text;
        }
        $quoted = '';
        $block = null;
        $length = strlen($text);
        $offset = 0;
        while ($offset < $length) {
            $end = strpos($text, "\n", $offset);
            $end = $end === false ? $length : $end;
            $row = substr($text, $offset, $end - $offset);
            $offset = $end + 1;
            $indent = strspn($row, ' ');
            if ($block === null || (trim($row) !== '' && $indent <= $block)) {
                $block = preg_match('/(?:^|[:\-][ \t])[ \t]*[|>][-+0-9]*[ \t]*(?:#.*)?\r?\z/', $row) === 1 ? $indent : null;
                if ($block === null && preg_match('/\d{4}-\d\d?-\d/', $row) === 1) {
                    $row = self::quoteLine($row);
                }
            }
            $quoted .= $row . ($end < $length ? "\n" : '');
        }

        return $quoted;
    }

    /**
     * One YAML line with each plain date that is a whole scalar quoted: a value after `key: `, `- ` or (in a flow
     * collection) `[`, `{`, `,`, or a key. A date opening the line is quoted only as a key — else it may go on a plain
     * scalar of the line above. Quoted scalars and comments are passed over.
     */
    private static function quoteLine(string $row): string
    {
        $cr = str_ends_with($row, "\r") ? "\r" : '';
        $row = substr($row, 0, strlen($row) - strlen($cr));
        $time = '\d{4}-\d\d?-\d\d?(?:(?:[Tt]|[ \t]+)\d\d?:\d\d:\d\d(?:\.\d*)?(?:[ \t]*(?:Z|[-+]\d\d?(?::\d\d)?))?)?';
        $out = '';
        $length = strlen($row);
        $flow = 0;
        $state = 'line';
        for ($i = 0; $i < $length;) {
            $char = $row[$i];
            $next = $row[$i + 1] ?? '';
            $spaced = $next === '' || $next === ' ' || $next === "\t";
            if ($char === ' ' || $char === "\t") {
                $out .= $char;
                $i++;

                continue;
            }
            if ($char === '#' && ($i === 0 || in_array($row[$i - 1], [' ', "\t"], true))) {
                return $out . substr($row, $i) . $cr;
            }
            if ($state !== 'scalar' && ($char === '"' || $char === "'")) {
                $close = self::quotedEnd($row, $i);
                $out .= substr($row, $i, $close - $i);
                $i = $close;
                $state = 'scalar';

                continue;
            }
            $indicator = match (true) {
                ($char === '[' || $char === '{') && ($state !== 'scalar' || $flow > 0) => 'open',
                ($char === ']' || $char === '}') && $flow > 0 => 'close',
                $char === ',' && $flow > 0 => 'token',
                $char === ':' && ($spaced || ($flow > 0 && in_array($next, [',', ']', '}'], true))) => 'token',
                $char === '-' && $state !== 'scalar' && $flow === 0 && $spaced => 'token',
                default => null,
            };
            if ($indicator !== null) {
                $flow += match ($indicator) {
                    'open' => 1,
                    'close' => -1,
                    default => 0,
                };
                $state = $indicator === 'close' ? 'scalar' : 'token';
                $out .= $char;
                $i++;

                continue;
            }
            $ends = $flow > 0 ? '|[,\]}]' : '';
            if ($state !== 'scalar' && preg_match('/\G(' . $time . ')(?=[ \t]*(?:\z|#|(?<key>:)(?:[ \t]|\z)' . $ends . '))/', $row, $match, 0, $i) === 1
                && ($state === 'token' || ($match['key'] ?? '') !== '')) {
                $out .= "'" . $match[1] . "'";
                $i += strlen($match[1]);
                $state = 'scalar';

                continue;
            }
            $state = 'scalar';
            $out .= $char;
            $i++;
        }

        return $out . $cr;
    }

    /** Where the quoted scalar opening at `$at` ends (past its closing quote, or the line's end when it goes on). */
    private static function quotedEnd(string $row, int $at): int
    {
        $end = self::closing($row, $at + 1, $row[$at]);

        return $end < 0 ? strlen($row) : $end;
    }

    /** Refuses more collections than a parser may build within memory. */
    private static function capParts(int $parts): void
    {
        if ($parts > self::MOST_PARTS) {
            throw new DescriptionRefused(self::TOO_HEAVY);
        }
    }

    /**
     * Refuses YAML whose parse would cost too much memory, or that has a merge key, from one pass over its lines (no
     * copies of them): the collections (blocks it opens, flow brackets), the deepest block, and the weight of its
     * heaviest chain of nested blocks — each block's cost (BYTE_COST a byte, LINE_COST a line, its nested blocks' too)
     * plus that of its heaviest nested chain. Compact nested sequences (`- - a`) open a block a dash. A merge key is
     * looked for in each line's code (see code()), so one in a comment, a quoted text or a block of text is none.
     */
    private static function capYaml(string $text): void
    {
        $parts = substr_count($text, '{') + substr_count($text, '[');
        // The innermost open block (its column, its cost so far, its heaviest nested chain) and the ones around it.
        [$column, $cost, $heaviest] = [-1, 0, 0];
        /** @var list<array{int, int, int}> $outer */
        $outer = [];
        $scalar = null;
        $quote = null;
        $length = strlen($text);
        $offset = 0;
        while ($offset < $length) {
            $end = strpos($text, "\n", $offset);
            $end = $end === false ? $length : $end;
            $size = $end - $offset;
            $indent = strspn($text, ' ', $offset, $size);
            if ($indent < $size && !in_array($text[$offset + $indent], ['#', "\r"], true)) {
                $columns = [$indent];
                for ($at = $indent; $text[$offset + $at] === '-' && in_array($text[$offset + $at + 1] ?? "\n", [' ', "\t", "\n", "\r"], true);) {
                    $at += 1 + strspn($text, " \t", $offset + $at + 1, max(0, $size - $at - 1));
                    if ($at >= $size) {
                        break;
                    }
                    $columns[] = $at;
                    // Each dash after the first opens a block of its own: a line of them alone is refused as it is counted.
                    if (count($columns) > self::MOST_BLOCKS + 1) {
                        throw new DescriptionRefused(self::TOO_HEAVY_YAML);
                    }
                }
                while ($outer !== [] && $column > $indent) {
                    self::closeBlock($outer, $column, $cost, $heaviest);
                }
                foreach ($columns as $opens) {
                    if ($column < $opens) {
                        $outer[] = [$column, $cost, $heaviest];
                        [$column, $cost, $heaviest] = [$opens, 0, 0];
                        $parts++;
                    }
                }
                if (count($outer) > self::MOST_BLOCKS) {
                    throw new DescriptionRefused(self::TOO_HEAVY_YAML);
                }
                $cost += self::BYTE_COST * ($size + 1) + self::LINE_COST;
            }
            if ($quote !== null || $scalar === null || ($indent < $size && $indent <= $scalar)) {
                $row = substr($text, $offset, $size);
                if ($quote === null) {
                    $scalar = preg_match('/(?:^|[:\-][ \t])[ \t]*[|>][-+0-9]*[ \t]*(?:#.*)?\r?\z/', $row) === 1 ? $indent : null;
                }
                if ($quote !== null || strpbrk($row, '<\'"') !== false) {
                    [$code, $quote] = self::code($row, $quote);
                    if (str_contains($code, '<<') && preg_match('/(?:^|[{,]|-[ \t])[ \t]*<<[ \t]*:/', $code) === 1) {
                        throw new DescriptionRefused(self::MERGE_KEYS);
                    }
                }
            }
            $offset = $end + 1;
        }
        while ($outer !== []) {
            self::closeBlock($outer, $column, $cost, $heaviest);
        }
        if ($cost + $heaviest > self::MOST_WEIGHT) {
            throw new DescriptionRefused(self::TOO_HEAVY_YAML);
        }
        self::capParts($parts);
    }

    /**
     * The code of one YAML line: its quoted scalars each made one `q`, its comment cut off; with the quote a scalar
     * opened and left open at the line's end (`$quote` is the one the line above left open). A quote opens a scalar only
     * where a scalar may start; a quote elsewhere (`it's`) leaves the rest of the line all code, its `#` too — what is
     * unsure is looked at whole, so a merge key is never hidden.
     *
     * @return array{string, ?string}
     */
    private static function code(string $row, ?string $quote): array
    {
        $code = '';
        $at = 0;
        if ($quote !== null) {
            $at = self::closing($row, 0, $quote);
            if ($at < 0) {
                return ['', $quote];
            }
            $code = 'q';
        }
        $length = strlen($row);
        $sure = true;
        while ($at < $length) {
            $plain = strcspn($row, '\'"#', $at);
            $code .= substr($row, $at, $plain);
            $at += $plain;
            if ($at >= $length) {
                break;
            }
            $char = $row[$at];
            if ($char === '#') {
                if ($sure && ($at === 0 || $row[$at - 1] === ' ' || $row[$at - 1] === "\t")) {
                    return [$code, null];
                }
                $code .= '#';
                $at++;
            } elseif ($sure && self::opensScalar($code)) {
                $at = self::closing($row, $at + 1, $char);
                if ($at < 0) {
                    return [$code, $char];
                }
                $code .= 'q';
            } else {
                $sure = false;
                $code .= $char;
                $at++;
            }
        }

        return [$code, null];
    }

    /**
     * Whether a scalar may start after `$code`: at the line's start or after an indicator, anchors and tags between. Only
     * its last LOOK_BACK bytes are looked at — a line may be the whole file, asked at every quote of it —, the rest standing
     * as one letter: an anchor or a tag longer than that counts as plain text.
     */
    private static function opensScalar(string $code): bool
    {
        $code = rtrim(strlen($code) > self::LOOK_BACK ? 'x' . substr($code, -self::LOOK_BACK) : $code);
        while (preg_match('/(?:^|[ \t])[&!][^ \t]*\z/', $code, $tag, PREG_OFFSET_CAPTURE) === 1) {
            $code = rtrim(substr($code, 0, $tag[0][1]));
        }

        return $code === '' || in_array($code[strlen($code) - 1], [':', '-', '[', '{', ',', '?'], true);
    }

    /**
     * Where the `$quote`d scalar going on at `$from` ends: past its closing quote (a `''` in single quotes and a
     * backslash's next character in double quotes are none), or -1 when it goes on past the line.
     */
    private static function closing(string $row, int $from, string $quote): int
    {
        $length = strlen($row);
        for ($i = $from; $i < $length; $i++) {
            if ($quote === '"' && $row[$i] === '\\') {
                $i++;
            } elseif ($row[$i] === $quote) {
                if ($quote === "'" && ($row[$i + 1] ?? '') === "'") {
                    $i++;

                    continue;
                }

                return $i + 1;
            }
        }

        return -1;
    }

    /**
     * Closes the innermost open block, its parent becoming the innermost: the block's cost joins its parent's, and its
     * chain (its cost and its heaviest nested chain) becomes the parent's heaviest when it is.
     *
     * @param non-empty-list<array{int, int, int}> $outer
     * @param-out list<array{int, int, int}> $outer
     */
    private static function closeBlock(array &$outer, int &$column, int &$cost, int &$heaviest): void
    {
        $chain = $cost + $heaviest;
        $inner = $cost;
        [$column, $cost, $heaviest] = array_pop($outer);
        $cost += $inner;
        $heaviest = max($heaviest, $chain);
    }
}

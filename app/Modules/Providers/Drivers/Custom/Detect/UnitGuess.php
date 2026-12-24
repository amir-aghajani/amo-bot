<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Modules\Providers\Drivers\Custom\Recipe\Problems;

/**
 * The unit of a described field, as its description states it — in its words («in GB», «unix timestamp», «0 means
 * unlimited»), its name's ending (`_gb`, `_ms`), its format (`date-time`) — or else guessed from its type, never taken
 * silently: a Guess not `stated` is one the owner confirms.
 */
final class UnitGuess
{
    /** Each traffic unit in the editor's words. */
    public const TRAFFIC = ['bytes' => 'بایت', 'kb' => 'کیلوبایت', 'mb' => 'مگابایت', 'gb' => 'گیگابایت'];

    /** Each time format in the editor's words (`date`: a day alone, `Y-m-d`, as a request sends it). */
    public const MOMENT = [
        'unix' => 'ثانیه یونیکس',
        'unix_ms' => 'میلی‌ثانیه یونیکس',
        'iso' => "تاریخ \u{2068}ISO\u{2069}",
        'days_left' => 'روز باقی‌مانده',
        'date' => "تاریخ \u{2068}ISO\u{2069} (فقط روز)",
    ];

    /** A term waiting for the first connection, in the editor's words. */
    public const TERM = ['seconds' => 'ثانیه', 'days' => 'روز'];

    /** How "no limit" is sent, in the editor's words. */
    public const ABSENT = ['zero' => 'صفر (0)', 'null' => "\u{2068}null\u{2069}", 'omit' => 'کلید فرستاده نشود'];

    /** A traffic unit's words in a description, each unit's pattern. */
    private const TRAFFIC_WORDS = [
        'gb' => '/\b(gb|gib|gigabytes?)\b|گیگ/iu',
        'mb' => '/\b(mb|mib|megabytes?)\b|مگابایت/iu',
        'kb' => '/\b(kb|kib|kilobytes?)\b|کیلوبایت/iu',
        'bytes' => '/\bbytes?\b|(?<!گیگا|مگا|کیلو)بایت/iu',
    ];

    /** "No limit" in a description's words. */
    private const UNLIMITED = '(unlimited|no limit|no quota|infinite|without limit|limitless|never|forever|no expir\w*|نامحدود|بدون محدودیت|بدون انقضا)';

    /**
     * The traffic unit of `$field` — stated, or guessed as `$like` (a unit the panel states for its other traffic),
     * else by its type: a whole number bytes, any other number gigabytes.
     */
    public static function traffic(Field $field, ?Guess $like = null): Guess
    {
        $name = Problems::latin($field->name);
        $words = $field->words();
        $suffix = match (end($words)) {
            'gb', 'gib' => 'gb',
            'mb', 'mib' => 'mb',
            'kb', 'kib' => 'kb',
            'byte' => 'bytes',
            default => null,
        };
        $said = self::said($field->about());
        // A name's unit and its words' disagreeing (`totalGB` "in bytes"): the words, which say it of this field in so
        // many words where a name may be history — for the owner to confirm.
        if ($suffix !== null && $said !== null && $said !== $suffix) {
            return new Guess($said, false, sprintf(
                'نام %s واحد آن را %s نشان می‌دهد اما %s آن را %s گفته است؛ %s گذاشته شد، چون توضیح واحد خود این مقدار را گفته و نام ممکن است از قدیم مانده باشد. اگر پنل %s می‌گیرد، واحد را در ویرایشگر عوض کنید.',
                $name,
                self::TRAFFIC[$suffix],
                Findings::API,
                self::TRAFFIC[$said],
                self::TRAFFIC[$said],
                self::TRAFFIC[$suffix],
            ));
        }
        if ($suffix !== null) {
            return new Guess($suffix, true, sprintf('نام %s واحد آن را %s نشان می‌دهد.', $name, self::TRAFFIC[$suffix]));
        }
        if ($said !== null) {
            return new Guess($said, true, sprintf('%s واحد %s را %s گفته است.', Findings::API, $name, self::TRAFFIC[$said]));
        }
        $guess = $like->value ?? ($field->is('integer') || !$field->numeric() ? 'bytes' : 'gb');

        return new Guess($guess, false, sprintf('%s واحد %s را نگفته؛ %s حدس زده شد.', Findings::API, $name, self::TRAFFIC[$guess]));
    }

    /**
     * The time format of a moment `$field` (an end, a last connection): `date-time` ISO, `date` (or `Y-m-d` in its words)
     * a day alone; a number in unix seconds or milliseconds as its words say (a "timestamp" alone says neither: guessed),
     * or days left; else guessed — unix seconds for a number, ISO for text.
     */
    public static function moment(Field $field): Guess
    {
        $name = Problems::latin($field->name);
        $format = $field->format();
        $about = $field->about();
        $words = $field->words();
        $said = static fn(string $unit): Guess => new Guess($unit, true, sprintf('%s قالب %s را %s گفته است.', Findings::API, $name, self::MOMENT[$unit]));
        if ($format === 'date-time') {
            return new Guess('iso', true, sprintf('قالب %s در %s: %s.', Problems::latin($format), Findings::API, self::MOMENT['iso']));
        }
        // A date written otherwise — with slashes, day first, Jalali —: said, but neither sent nor read by the recipe.
        $example = is_scalar($field->schema['example'] ?? null) ? (string) $field->schema['example'] : '';
        if (!$field->numeric() && (preg_match('/yyyy\/mm\/dd|\bd\/m\/y\b|dd\/mm\/yyyy|mm\/dd\/yyyy|jalali|shamsi|solar hijri|persian (date|calendar)|شمسی|جلالی|\b1[34]\d\d\/\d\d?\/\d\d?\b/iu', $about) === 1
            || preg_match('~^\d{1,4}/\d{1,2}/\d{1,4}\z~', $example) === 1)) {
            // Its own example, else a date its words give, else one of the kind they name.
            preg_match('~\b\d{1,4}/\d{1,2}/\d{1,4}\b~', $about, $written);
            $jalali = preg_match('/jalali|shamsi|solar hijri|persian (date|calendar)|شمسی|جلالی|\b1[34]\d\d\/\d/iu', $about) === 1;
            $like = $example !== '' ? $example : ($written[0] ?? ($jalali ? '1405/01/31' : (preg_match('/\bd\/m\/y\b|dd\/mm\/yyyy/i', $about) === 1 ? '31/12/2026' : '2026/12/31')));

            return new Guess('iso', false, sprintf('%s تاریخ %s را به شکلی گفته (مثل %s%s) که دستورها نه می‌فرستند و نه می‌خوانند؛ آنها فقط تاریخ %s یا ثانیه یونیکس دارند. اگر پنل شکل دیگری نمی‌پذیرد، این پنل با دستورها کار نمی‌کند.', Findings::API, $name, Problems::latin($like), $jalali ? '، شمسی' : '', Problems::latin('ISO')));
        }
        if ($format === 'date' || preg_match('/\bY-m-d\b(?! ?H)/', $about) === 1 || preg_match('/yyyy-mm-dd(?![ t]?hh)/i', $about) === 1) {
            return new Guess('date', true, sprintf('%s قالب %s را %s گفته است.', Findings::API, $name, self::MOMENT['date']));
        }
        if ($field->numeric()) {
            $unit = match (true) {
                end($words) === 'ms' || preg_match('/milli|\bms\b|میلی/iu', $about) === 1 => 'unix_ms',
                in_array('day', $words, true) && (in_array('left', $words, true) || in_array('remaining', $words, true)) => 'days_left',
                preg_match('/\b(days? (left|remaining)|remaining days?)\b|روز(های)? باقی/iu', $about) === 1 => 'days_left',
                preg_match('/\b(unix|epoch|seconds)\b|یونیکس/iu', $about) === 1 || in_array('unix', $words, true) => 'unix',
                default => null,
            };
            if ($unit !== null) {
                return $said($unit);
            }
            $why = preg_match('/timestamp/i', $about) === 1 || in_array('timestamp', $words, true)
                ? sprintf('%s گفته %s یک %s است، اما نگفته ثانیه است یا میلی‌ثانیه؛ %s حدس زده شد.', Findings::API, $name, Problems::latin('timestamp'), self::MOMENT['unix'])
                : sprintf('%s قالب زمان %s را نگفته؛ %s حدس زده شد.', Findings::API, $name, self::MOMENT['unix']);

            return new Guess('unix', false, $why);
        }
        if (preg_match('/\b(iso|8601|rfc ?3339|date-?time)\b/i', $about) === 1) {
            return $said('iso');
        }

        return new Guess('iso', false, sprintf('%s قالب زمان %s را نگفته؛ %s حدس زده شد.', Findings::API, $name, self::MOMENT['iso']));
    }

    /**
     * The unit of a term waiting for the first connection, `$field`: seconds or days as its name or words say; else
     * seconds guessed.
     */
    public static function term(Field $field): Guess
    {
        $name = Problems::latin($field->name);
        $words = $field->words();
        $unit = match (true) {
            in_array('second', $words, true) => 'seconds',
            in_array('day', $words, true) => 'days',
            preg_match('/\bseconds?\b|ثانیه/iu', $field->about()) === 1 => 'seconds',
            preg_match('/\bdays?\b|روز/iu', $field->about()) === 1 => 'days',
            default => null,
        };

        return $unit !== null
            ? new Guess($unit, true, sprintf('%s واحد %s را %s گفته است.', Findings::API, $name, self::TERM[$unit]))
            : new Guess('seconds', false, sprintf('%s واحد %s را نگفته؛ %s حدس زده شد.', Findings::API, $name, self::TERM['seconds']));
    }

    /** How a last connection `$field` says a user is online: true/false, or a moment as moment() reads it. */
    public static function presence(Field $field): Guess
    {
        if ($field->is('boolean')) {
            return new Guess('bool', true, sprintf('%s درست یا نادرست است.', Problems::latin($field->name)));
        }
        $moment = self::moment($field);

        return $moment->value === 'date' || $moment->value === 'days_left' ? new Guess('iso', false, $moment->why) : $moment;
    }

    /**
     * How the panel is told "no limit" by `$field` — a traffic limit's, or an end's (`$end`: "never ends") —: 0 or null
     * where its words say so; else guessed — 0 for a number (null, or the key left out, where its least value is above
     * 0), never 0 for a date: null where it may be null, else the key left out.
     */
    public static function unlimited(Field $field, bool $end = false): Guess
    {
        $name = Problems::latin($field->name);
        $what = $end ? 'بدون تاریخ پایان' : 'نامحدود';
        // A least value above 0 (3.0's exclusiveMinimum a flag, 3.1's a number) refuses a 0; a date is never 0.
        $least = $field->whole('minimum');
        $exclusive = $field->schema['exclusiveMinimum'] ?? null;
        $noZero = !$field->numeric() || ($least !== null && $least > 0) || ($exclusive === true && $least === 0) || ((is_int($exclusive) || is_float($exclusive)) && $exclusive >= 0);
        $fallback = $field->nullable() ? 'null' : 'omit';
        // Each clause says what one value means: the value beside "no limit" is the one — `null` read first; a 0 beside
        // "blocked", "none" or "expired" means just that, never no limit.
        $said = ['null' => false, 'zero' => false, 'zero_not' => false, 'other' => null];
        foreach (preg_split('/[.,;()\n]|\band\b|\bor\b|،|؛/iu', $field->about()) ?: [] as $clause) {
            $unlimited = preg_match('/' . self::UNLIMITED . '/iu', $clause) === 1;
            $not = preg_match('/\b(block\w*|none|nothing|no access|no traffic|expired?|disabled?|now|immediately|suspend\w*)\b|مسدود|منقضی/iu', $clause) === 1;
            $null = preg_match('/\bnull\b|\bnil\b|\bnone\b(?=\s*(=|:|means|is))/i', $clause) === 1;
            $zero = preg_match('/(?<![\d.-])0(?![\d.])|\bzero\b|صفر/iu', $clause) === 1;
            if ($null && $unlimited) {
                $said['null'] = true;
            } elseif ($zero && $unlimited && !$not) {
                $said['zero'] = true;
            } elseif ($zero && $not) {
                $said['zero_not'] = true;
            }
            if ($unlimited && preg_match('/(?<![\d.])(-\d+|\d{2,})(?![\d.])/', $clause, $other) === 1) {
                $said['other'] ??= $other[1];
            }
        }
        if ($said['null']) {
            return new Guess('null', true, sprintf('%s گفته %s با %s %s است.', Findings::API, $name, Problems::latin('null'), $what));
        }
        if ($said['zero']) {
            return new Guess('zero', true, sprintf('%s گفته %s با 0 %s است.', Findings::API, $name, $what));
        }
        if ($said['other'] !== null) {
            return new Guess($fallback, false, sprintf(
                '%s گفته %s با %s %s است، اما دستورها «%s» را فقط به شکل 0، %s یا نفرستادن کلید می‌فرستند؛ %s گذاشته شد. پیش از فروش سرویس %s ببینید پنل با آن چه می‌کند.',
                Findings::API,
                $name,
                Problems::latin($said['other']),
                $what,
                $what,
                Problems::latin('null'),
                self::ABSENT[$fallback],
                $what,
            ));
        }
        $guess = $noZero || $said['zero_not'] ? $fallback : 'zero';
        $why = $said['zero_not']
            ? sprintf('%s گفته 0 در %s یعنی چیزی جز «%s»؛ پس 0 فرستاده نمی‌شود و %s حدس زده شد.', Findings::API, $name, $what, self::ABSENT[$guess])
            : sprintf('%s نگفته پنل «%s» را در %s چطور می‌گیرد؛ %s حدس زده شد.', Findings::API, $what, $name, self::ABSENT[$guess]);

        return new Guess($guess, false, $why);
    }

    /** The one traffic unit `$about` names — or, naming several, the one it says a value is "in"; null for none. */
    private static function said(string $about): ?string
    {
        if ($about === '') {
            return null;
        }
        $found = array_keys(array_filter(self::TRAFFIC_WORDS, static fn(string $pattern): bool => preg_match($pattern, $about) === 1));
        if (count($found) === 1) {
            // A unit said only in passing — "up to 500 GB" — says what a limit may be, not what it is sent in.
            return preg_match('/\b(up to|max(imum)?|at most|limit of|no more than)\s+[\d.,]+\s*(gb|gib|mb|mib|kb|tb)\b/i', $about) === 1 ? null : $found[0];
        }
        // Of several, the one a value is sent in ("send bytes"), then the one a value is "in".
        if (preg_match('/\b(send|sent|given|pass|expects?|takes?|accepts?)\s+(?:it\s+|the\s+value\s+)?(?:in\s+)?(gb|gib|gigabytes?|mb|mib|megabytes?|kb|kib|kilobytes?|bytes?)\b/i', $about, $in) === 1
            || preg_match('/\bin (gb|gib|gigabytes?|mb|mib|megabytes?|kb|kib|kilobytes?|bytes?)\b/i', $about, $in) === 1) {
            $in[1] = (string) end($in);
            foreach (self::TRAFFIC_WORDS as $unit => $pattern) {
                if (preg_match($pattern, $in[1]) === 1) {
                    return $unit;
                }
            }
        }

        return null;
    }
}

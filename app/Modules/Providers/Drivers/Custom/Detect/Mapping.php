<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

/**
 * What a described field stands for in a recipe, by its words, its type, its format and its enum: a user's name, the
 * panel's id for it, the package it is sold, its traffic limit and usage, its end, its switch, its link … Looking for one
 * kind among many fields picks the shallowest, then the one whose name says least beside it (`used_traffic` before
 * `lifetime_used_traffic`), then a required one.
 */
final class Mapping
{
    public const USERNAME = 'username';
    public const NAME = 'name';
    public const ID = 'id';
    public const PACKAGE = 'package';
    public const SECOND = 'second';
    public const SECRET = 'secret';
    public const TRAFFIC = 'traffic';
    public const USED = 'used';
    public const UPLOAD = 'upload';
    public const DOWNLOAD = 'download';
    public const EXPIRE = 'expire';
    public const DAYS = 'days';
    public const IP_LIMIT = 'ip_limit';
    public const COMMENT = 'comment';
    public const TELEGRAM = 'telegram';
    public const ENABLED = 'enabled';
    public const STATUS = 'status';
    public const DISABLED = 'disabled';
    public const LINK = 'link';
    public const CONFIGS = 'configs';
    public const ONLINE = 'online';
    public const ENDED = 'ended';
    public const TITLE = 'title';
    public const PRICE = 'price';
    public const AVAILABLE = 'available';
    public const BLOCKED = 'blocked';
    public const MESSAGE = 'message';
    public const EMAIL = 'email';
    public const HOLD = 'hold';

    /** A traffic limit's words, the plainest first: `bandwidth` and `total` say it less (a speed, a sum). */
    private const TRAFFIC_WORDS = ['traffic', 'data', 'volume', 'quota', 'bandwidth', 'total', 'transfer'];

    /** The plain words of a traffic limit. */
    private const TRAFFIC_PLAIN = ['traffic', 'data', 'volume', 'quota', 'transfer'];

    /** Words of something that is never traffic: money, a speed. */
    private const NOT_TRAFFIC = ['price', 'cost', 'fee', 'speed', 'rate', 'gbps', 'mbps', 'kbps', 'bps', 'money', 'net', 'profit'];

    /** A unit a name ends in, which says nothing of what the field is. */
    private const SUFFIXES = ['gb', 'gib', 'mb', 'mib', 'kb', 'kib', 'byte', 'ms', 'sec', 'second', 'milli', 'at'];

    /** Words that make an end relative — a time left, not a moment: `expires_in`, `ttl`, `days_left`. */
    private const RELATIVE = ['in', 'ttl', 'left', 'remaining', 'duration', 'period', 'after', 'for'];

    /** Words that make a moment a start rather than an end: `valid_from`, `start_date`. */
    private const START = ['from', 'start', 'since', 'begin', 'created', 'issued', 'started'];

    /** Words that make a traffic field something else than its limit. */
    private const NOT_LIMIT = ['used', 'usage', 'reset', 'strategy', 'day', 'ip', 'device', 'connection', 'user', 'period', 'consumed', 'remaining', 'left', 'upload', 'download', 'up', 'down', 'lifetime', 'count', 'client'];

    /** Words that make a usage its cap: `limit_usage`, `max_traffic`. */
    private const CAP_WORDS = ['limit', 'max', 'quota', 'cap', 'allowance'];

    private const SECRET_WORDS = ['password', 'pass', 'passwd', 'secret', 'pwd', 'passphrase'];

    private const END_WORDS = ['expire', 'expiry', 'expiration', 'end', 'until', 'valid'];

    private const DEVICE_WORDS = ['ip', 'device', 'connection', 'concurrent', 'session', 'simultaneous'];

    private const COMMENT_WORDS = ['note', 'comment', 'remark', 'memo', 'description'];

    private const MESSAGE_WORDS = [['message'], ['detail'], ['error'], ['msg'], ['error', 'message'], ['reason'], ['description']];

    /** A switch's words beside on and off: `is_active`, `enabled`, `status`. */
    private const SWITCH_WORDS = ['active', 'enabled', 'enable'];

    /** Whether `$field` is a `$kind`. */
    public static function is(Field $field, string $kind): bool
    {
        $words = $field->words();
        $scalar = !$field->is('object') && !$field->is('array');
        $bare = array_values(array_diff($words, ['is', 'has', 'current', 'max', 'total', 'of', 'the', ...Lexicon::USERS]));

        return match ($kind) {
            self::USERNAME => $scalar && Lexicon::namesUsername($words) && !$field->numeric(),
            self::NAME => $scalar && ($words === ['name'] || (count($words) === 2 && $words[1] === 'name' && in_array($words[0], Lexicon::USERS, true))),
            self::ID => $scalar && Lexicon::namesId($words) && !Lexicon::any($words, Lexicon::CATALOGUE) && array_diff($words, Lexicon::ID, Lexicon::USERS) === [],
            self::PACKAGE => $scalar && Lexicon::any($words, Lexicon::CATALOGUE) && array_diff($words, Lexicon::CATALOGUE, Lexicon::ID) === [],
            self::SECOND => $scalar && Lexicon::any($words, Lexicon::CATALOGUE) && Lexicon::namesId($words) && Lexicon::any($words, [...Lexicon::USERS, 'current', 'active']),
            // A user's own password alone (`password`, `user_password`): never one of a protocol's or an admin's.
            self::SECRET => $scalar && Lexicon::any($words, self::SECRET_WORDS) && !$field->numeric() && array_diff($words, self::SECRET_WORDS, Lexicon::USERS) === [],
            self::HOLD => $field->numeric() && Lexicon::any($words, Lexicon::ON_HOLD) && Lexicon::any($words, ['duration', 'expire', 'period', 'term', 'second', 'day'])
                && !Lexicon::any($words, ['timeout', 'since', 'at', 'until']),
            self::TRAFFIC => $field->numeric() && !Lexicon::any($words, self::NOT_TRAFFIC) && !self::moneyOrSpeed($field)
                && (!in_array('amount', $words, true) || Lexicon::any($words, self::TRAFFIC_PLAIN))
                && ((Lexicon::any($words, self::TRAFFIC_WORDS) && !Lexicon::any($words, self::NOT_LIMIT))
                || (Lexicon::any($words, self::CAP_WORDS) && Lexicon::any($words, ['usage', 'traffic', 'data', 'bandwidth']) && !Lexicon::any($words, ['reset', 'strategy', 'day', 'ip', 'device']))
                // A bare `limit` is the traffic's where its words say so ("Traffic limit in MiB").
                || ($words === ['limit'] && preg_match('/traffic|bandwidth|quota|volume|\bdata\b|\b[kmgt]i?b\b|bytes?/i', $field->about()) === 1)),
            self::USED => $field->numeric() && Lexicon::any($words, ['used', 'usage', 'consumed', 'consumption', 'spent']) && !Lexicon::any($words, ['reset', 'strategy', 'count', 'day', 'online', ...self::CAP_WORDS]),
            self::UPLOAD => $field->numeric() && Lexicon::any($words, ['upload', 'up', 'uplink']) && !Lexicon::any($words, ['date', 'time', 'at']),
            self::DOWNLOAD => $field->numeric() && Lexicon::any($words, ['download', 'down', 'downlink']) && !Lexicon::any($words, ['date', 'time', 'at']),
            // A moment the user ends at: `valid` only as `valid_until`; never a time left (`expires_in`) or a start.
            self::EXPIRE => $scalar && !$field->is('boolean') && Lexicon::any($words, self::END_WORDS) && !Lexicon::any($words, ['day', 'strategy', 'notify', 'notification', 'reminder', ...self::RELATIVE, ...self::START])
                && (!in_array('valid', $words, true) || Lexicon::any($words, ['until', 'to', 'till', 'through']))
                && self::duration($field) === null,
            // A count of days: named so, or a duration its words say is in days ("number of days the account is valid").
            self::DAYS => $field->numeric() && (in_array('day', $words, true) || self::duration($field) === 'days')
                && !Lexicon::any($words, ['left', 'remaining', 'gift', 'bonus', 'reset', 'notify', 'delete', 'auto', 'warning', 'before', 'hold', 'onhold']),
            self::IP_LIMIT => $field->numeric() && Lexicon::any($words, self::DEVICE_WORDS) && !Lexicon::any($words, ['used', 'online', 'connected', 'current']),
            self::COMMENT => $scalar && !$field->numeric() && Lexicon::any($words, self::COMMENT_WORDS),
            self::TELEGRAM => $scalar && Lexicon::any($words, ['telegram', 'tg']),
            // A switch: true or false, or — a whole number named as a switch (`active: 1`) — 1 or 0.
            self::ENABLED => ($field->is('boolean') || ($field->is('integer') && self::oneOrZero($field))) && $bare !== [] && array_diff($bare, self::SWITCH_WORDS) === [],
            self::DISABLED => $field->is('boolean') && $bare !== [] && array_diff($bare, ['disabled', 'suspended', 'blocked', 'banned']) === [],
            self::STATUS => $scalar && Lexicon::any($words, ['status', 'state']) && array_diff($bare, ['status', 'state']) === [] && self::switchValues($field) !== null,
            self::LINK => $scalar && !$field->numeric() && array_diff($words, ['sub', 'subscription', 'link', 'url', 'uri', 'full', 'public']) === []
                && (Lexicon::any($words, ['link', 'url', 'uri']) || preg_match('/\b(sub|subscription) ?(url|link|uri)\b/i', $field->about()) === 1),
            self::CONFIGS => self::strings($field) && Lexicon::any($words, ['link', 'config', 'configuration', 'uri', 'url']),
            self::ONLINE => $scalar && Lexicon::any($words, ['online', 'seen', 'connected']) && !Lexicon::any($words, ['count', 'ip', 'device', 'first']),
            self::ENDED => $field->is('boolean') && Lexicon::any($words, ['expired', 'ended', 'finished']),
            self::TITLE => $scalar && !$field->numeric() && Lexicon::any($words, ['title', 'name', 'label']) && !Lexicon::any($words, ['persian', 'english', 'fa', 'en']),
            self::PRICE => $field->numeric() && Lexicon::any($words, ['price', 'cost', 'amount', 'fee']) && !Lexicon::any($words, ['traffic', 'data', 'net', 'profit']),
            self::AVAILABLE => $field->numeric() && (in_array('available', $words, true) || in_array($words, [['balance'], ['credit'], ['wallet', 'balance'], ['remaining', 'credit'], ['credit', 'left']], true)),
            self::BLOCKED => $field->is('boolean') && Lexicon::any($words, ['blocked', 'suspended', 'locked', 'frozen', 'banned', 'disabled']),
            self::MESSAGE => $field->is('string') && in_array($words, self::MESSAGE_WORDS, true),
            self::EMAIL => $field->format() === 'email' || $words === ['email'],
            default => false,
        };
    }

    /**
     * The best of `$fields` that is a `$kind`; null for none.
     *
     * @param list<Field> $fields
     */
    public static function find(array $fields, string $kind): ?Field
    {
        return self::all($fields, $kind)[0] ?? null;
    }

    /**
     * Every one of `$fields` that is a `$kind`, best first: the shallowest, then — of a traffic — one named plainly
     * (`traffic`, `data`, `quota`, `volume`) before `bandwidth` or `total`, then the one whose name says least beside it
     * (its unit's ending not counted: `quota_bytes` is as plain as `quota`), then a required one.
     *
     * @param list<Field> $fields
     * @return list<Field>
     */
    public static function all(array $fields, string $kind): array
    {
        $found = array_values(array_filter($fields, static fn(Field $field): bool => self::is($field, $kind)));
        $rank = static fn(Field $field): array => [
            $field->depth,
            $kind === self::TRAFFIC && !Lexicon::any($field->words(), self::TRAFFIC_PLAIN) ? 1 : 0,
            count(array_diff($field->words(), self::SUFFIXES)),
            !$field->required,
        ];
        usort($found, static fn(Field $a, Field $b): int => $rank($a) <=> $rank($b));

        return $found;
    }

    /**
     * The field of a switching operation's body that it switches by: a boolean switch, else a status with on and off words.
     *
     * @param list<Field> $fields
     */
    public static function switchField(array $fields): ?Field
    {
        return self::find($fields, self::ENABLED) ?? self::find($fields, self::STATUS);
    }

    /**
     * A status's values for on and off, [on, off]: its enum's words, or the numbers its words give them («1 enabled, 0
     * disabled», "0 = active, 1 = blocked"), as text; null when either is not said.
     *
     * @return array{string, string}|null
     */
    public static function switchValues(Field $field): ?array
    {
        $on = self::onWord($field->enum());
        $off = self::valuesOf($field->enum(), Lexicon::OFF)[0] ?? null;
        if ($on !== null && $off !== null) {
            return [$on, $off];
        }
        if (!$field->is('integer')) {
            return null;
        }
        $on = $off = null;
        $said = '(?:active|enabled?|activated|on|ok|normal|disabled?|inactive|deactivated|suspended|blocked|banned|paused|off)';
        preg_match_all('/\b(-?\d++)\s*+(?:(?:=>?|:|-|means|is|for|→)\s*+)?(' . $said . ')\b|\b(' . $said . ')\s*+(?:=>?|:|-|is|→)\s*+(-?\d++)\b/iu', $field->about(), $pairs, PREG_SET_ORDER);
        foreach ($pairs as $pair) {
            [$number, $word] = $pair[1] !== '' ? [$pair[1], $pair[2]] : [$pair[4] ?? '', $pair[3] ?? ''];
            if (in_array(strtolower($word), Lexicon::ON, true)) {
                $on ??= $number;
            } else {
                $off ??= $number;
            }
        }

        return $on !== null && $off !== null && $on !== $off ? [$on, $off] : null;
    }

    /**
     * The value of a status enum that means switched on, plainly (`active`, `enabled`); null for none.
     *
     * @param list<mixed> $enum
     */
    public static function onWord(array $enum): ?string
    {
        return self::valuesOf($enum, Lexicon::ON)[0] ?? null;
    }

    /**
     * The texts of `$enum` said wholly in `$words` (Lexicon::ON, Lexicon::OFF).
     *
     * @param list<mixed> $enum
     * @param list<string> $words
     * @return list<string>
     */
    private static function valuesOf(array $enum, array $words): array
    {
        return array_values(array_filter($enum, static fn(mixed $value): bool => is_string($value) && Lexicon::raw($value) !== [] && array_diff(Lexicon::raw($value), $words) === []));
    }

    /**
     * The value of a status enum that means a term waiting for its first connection (`on_hold`); null for none.
     *
     * @param list<mixed> $enum
     */
    public static function holdWord(array $enum): ?string
    {
        foreach ($enum as $value) {
            if (is_string($value) && Lexicon::any(Lexicon::raw($value), Lexicon::ON_HOLD)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The values of a status enum that mean a user may connect: the on words, and a term waiting for its first
     * connection (`on_hold`).
     *
     * @param list<mixed> $enum
     * @return list<string>
     */
    public static function onValues(array $enum): array
    {
        $on = self::valuesOf($enum, Lexicon::ON);

        return array_values(array_filter($enum, static fn(mixed $value): bool => is_string($value) && (in_array($value, $on, true) || Lexicon::any(Lexicon::raw($value), Lexicon::ON_HOLD))));
    }

    /**
     * Where the configs are in a configs operation's answer, and how it gives them: [path, `json`|`text`] — the whole
     * text body, a list of links, or such a list in an object; null for none.
     *
     * @return array{string, string}|null
     */
    public static function configsAnswer(Facts $fact): ?array
    {
        foreach ($fact->operation->successes() as $reply) {
            if ($reply->mediaType !== null && str_starts_with(strtolower($reply->mediaType), 'text/')) {
                return ['', 'text'];
            }
            if ($reply->schema === null) {
                continue;
            }
            if (self::strings(new Field('', '', $reply->schema, true, 0))) {
                return ['', 'json'];
            }
            $field = self::find(SchemaFields::fields($reply->schema), self::CONFIGS);
            if ($field !== null) {
                return [$field->path, 'json'];
            }
        }

        return null;
    }

    /**
     * The list of packages in a catalogue's answer: [its path, its items' fields] — a list of objects with a key and a
     * title; null for none.
     *
     * @param array<string, mixed> $answer
     * @return array{string, list<Field>}|null
     */
    public static function packageList(array $answer): ?array
    {
        foreach (SchemaFields::lists($answer) as [$path, $items]) {
            $fields = SchemaFields::fields($items, 1);
            if (self::find($fields, self::ID) !== null && self::find($fields, self::TITLE) !== null) {
                return [$path, $fields];
            }
        }

        return null;
    }

    /**
     * Whether `$field` is a length of time rather than a moment, as its words say ("validity in seconds", "number of days
     * the account is valid", a ttl, a time left): `days`, `seconds`, or `time` for one of no unit said; null for none.
     */
    public static function duration(Field $field): ?string
    {
        $about = $field->about();
        $words = $field->words();
        $moment = preg_match('/\b(unix|epoch|timestamp|date|datetime|iso|8601|moment|at which|point in time)\b/i', $about) === 1 || in_array($field->format(), ['date', 'date-time'], true);
        $length = preg_match('/\b(validity|valid for|duration|ttl|time to live|lifetime|number of (days|seconds|hours)|how (many|long)|(seconds?|days?|hours?) (left|remaining|from now|until)|from now)\b|مدت اعتبار|باقی/iu', $about) === 1
            || Lexicon::any($words, ['ttl', 'duration', 'validity', 'period']);
        if (!$field->numeric() || $moment || !$length) {
            return null;
        }

        return match (true) {
            preg_match('/\bdays?\b|روز/iu', $about) === 1 || in_array('day', $words, true) => 'days',
            preg_match('/\bseconds?\b|ثانیه/iu', $about) === 1 || in_array('second', $words, true) => 'seconds',
            default => 'time',
        };
    }

    /** Whether a whole-number `$field` may be a 1-or-0 switch: its enum, if any, only 0 and 1; its example, if any, one of them. */
    private static function oneOrZero(Field $field): bool
    {
        $enum = $field->enum();
        $example = $field->schema['example'] ?? null;

        return ($enum === [] || array_diff($enum, [0, 1]) === []) && ($example === null || in_array($example, [0, 1], true));
    }

    /** Whether `$field`'s words say it is money or a speed: a price, Mbps. */
    private static function moneyOrSpeed(Field $field): bool
    {
        return preg_match('/\b(price|cost|money|toman|rial|usd|irt|speed|mbps|kbps|bit\/s|per second)\b/i', $field->about()) === 1;
    }


    /** Whether `$field` is a list of texts. */
    private static function strings(Field $field): bool
    {
        if (!$field->is('array')) {
            return false;
        }
        $items = $field->schema['items'] ?? null;

        return is_array($items) && in_array('string', SchemaFields::types($items), true);
    }
}

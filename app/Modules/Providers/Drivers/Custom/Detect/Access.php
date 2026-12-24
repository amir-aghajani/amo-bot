<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Modules\Providers\Drivers\Custom\Recipe\Problems;

/**
 * The recipe's sign-in (`auth`) from a description's security schemes and requirements: HTTP bearer the form's token
 * in `Authorization: Bearer {{token}}`; an API key in a header or the query the token under its name; HTTP Basic the
 * form's username and password; OAuth2's password flow a sign-in request — the form's username and password to its
 * token URL with `grant_type=password`, the token at `access_token`, sent as a bearer —, only where that URL is a
 * sign-in (its answer holds a token, or its words say so) on the panel's own address; none required, none — guessed, as
 * a description may leave its security out. Of several, the one most of the user's operations require; of
 * alternatives, the one a recipe says best.
 */
final class Access
{
    /** How well a recipe says each kind of scheme: lower first. */
    private const RANK = ['bearer' => 0, 'header' => 1, 'query' => 2, 'basic' => 3, 'password' => 4, 'cookie' => 8];

    /** A name the token may go under (Attach). */
    private const NAME = '/^[A-Za-z0-9_.-]{1,100}\z/';

    private const WHERE = 'ورود به پنل';

    /** The form's token field, as the form names it. */
    private const TOKEN_FIELD = "توکن \u{2068}API\u{2069}";

    /**
     * The sign-in `$operations` (the user's, as the recipe sends them) need.
     *
     * @param list<Facts> $operations
     * @return array<string, mixed>
     */
    public static function of(ApiDescription $description, array $operations, Findings $findings): array
    {
        // Scheme names as text: a name of digits alone is an array key PHP keeps as a number.
        $counts = [];
        $open = 0;
        foreach ($operations as $fact) {
            $requirements = $fact->operation->security ?? $description->security;
            if ($requirements === [] || in_array([], $requirements, true)) {
                $open++;

                continue;
            }
            foreach (array_unique(array_map(strval(...), array_merge(...array_map(array_keys(...), $requirements)))) as $name) {
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }
        $schemes = [];
        foreach ($description->securitySchemes as $name => $scheme) {
            $schemes[(string) $name] = $scheme;
        }
        $guessed = false;
        if ($counts === [] && $open === 0 && $schemes !== []) {
            // Schemes described, none said to be required: the one the recipe says best, guessed.
            $counts = array_fill_keys(array_map(strval(...), array_keys($schemes)), 1);
            $guessed = true;
        }
        if ($counts === []) {
            // No security described is no proof there is none: many descriptions leave it out.
            $findings->add('auth', self::WHERE, Finding::GUESSED, sprintf('%s برای درخواست‌های کاربرها راه ورودی نگفته؛ «بدون ورود» گذاشته شد. اگر پنل توکن یا نام کاربری و رمز می‌خواهد، راه ورود را در ویرایشگر انتخاب کنید.', Findings::API), 'security');

            return ['mode' => 'none'];
        }
        $names = array_map(strval(...), array_keys($counts));
        $most = max($counts);
        $alternatives = array_values(array_filter($names, static fn(string $name): bool => $counts[$name] === $most));
        usort($alternatives, static fn(string $a, string $b): int => self::rank($schemes[$a] ?? []) <=> self::rank($schemes[$b] ?? []));
        $name = $alternatives[0];
        $scheme = $schemes[$name] ?? [];
        $source = "components.securitySchemes.{$name}";
        $state = $guessed ? Finding::GUESSED : Finding::FOUND;
        $type = strtolower(self::text($scheme['type'] ?? null));
        $http = strtolower(self::text($scheme['scheme'] ?? null));
        $in = strtolower(self::text($scheme['in'] ?? null));
        $key = self::text($scheme['name'] ?? null);

        if ($type === 'http' && $http === 'bearer') {
            self::together($description, $operations, $name, $findings);
            $findings->add('auth', self::WHERE, $state, sprintf(
                'ورود به پنل با توکن است، در هدر %s (%s)؛ توکن را در «%s» فرم بنویسید.',
                Problems::latin('Authorization'),
                Problems::latin('Bearer'),
                self::TOKEN_FIELD,
            ), $source);

            return ['mode' => 'token', 'token' => ['in' => 'header', 'name' => 'Authorization', 'value' => 'Bearer {{token}}']];
        }
        if ($type === 'apikey' && in_array($in, ['header', 'query'], true) && preg_match(self::NAME, $key) === 1) {
            // A key in Authorization goes after the word its description puts before it ("Token …", "Bearer …").
            $prefix = $in === 'header' && strtolower($key) === 'authorization' ? self::prefix(self::text($scheme['description'] ?? null)) : null;
            $findings->add('auth', self::WHERE, $state, sprintf(
                'ورود به پنل با کلید است، %s %s%s؛ آن را در «%s» فرم بنویسید.',
                $in === 'header' ? 'در هدر' : 'در پارامتر ' . Problems::latin('query'),
                Problems::latin($key),
                $prefix !== null ? ' با پیشوند ' . Problems::latin($prefix) : '',
                self::TOKEN_FIELD,
            ), $source);
            self::together($description, $operations, $name, $findings);

            return ['mode' => 'token', 'token' => ['in' => $in, 'name' => $key, 'value' => ($prefix !== null ? $prefix . ' ' : '') . '{{token}}']];
        }
        if ($type === 'http' && $http === 'basic') {
            $findings->add('auth', self::WHERE, $state, sprintf('پنل نام کاربری و رمز را با هر درخواست می‌گیرد (%s)؛ آن‌ها را در فرم بنویسید.', Problems::latin('Basic')), $source);

            return ['mode' => 'basic'];
        }
        $flows = is_array($scheme['flows'] ?? null) ? $scheme['flows'] : [];
        $tokenUrl = is_array($flows['password'] ?? null) ? ($flows['password']['tokenUrl'] ?? null) : null;
        if ($type === 'oauth2' && is_string($tokenUrl)) {
            return self::signIn($description, $tokenUrl, $findings, $state, $source);
        }
        $findings->add('auth', self::WHERE, Finding::MISSING, sprintf('دستورها از راه ورود %s پشتیبانی نمی‌کنند؛ راه ورود پنل را خودتان در ویرایشگر انتخاب کنید.', Problems::latin($name)), $source);

        return ['mode' => 'none'];
    }

    /**
     * OAuth2's sign-in by the form's username and password to `$tokenUrl`: the described operation there, its body as it
     * takes it with `grant_type=password`, its token where its answer has one — missing where the URL is on another host
     * or outside the panel's address, where it says nothing of a sign-in, or where it requires a field the description
     * gives no value of.
     *
     * @return array<string, mixed>
     */
    private static function signIn(ApiDescription $description, string $tokenUrl, Findings $findings, string $state, string $source): array
    {
        $path = self::path($description, $tokenUrl);
        $problem = null;
        if ($path === null) {
            $problem = sprintf('آدرس ورود پنل (%s) بیرون از آدرس پنل است و دستورها فقط زیر «آدرس پنل» درخواست می‌فرستند؛ درخواست ورود را در ویرایشگر درست کنید.', Problems::latin($tokenUrl));
            $path = '/' . ltrim((string) parse_url($tokenUrl, PHP_URL_PATH), '/');
        }
        $operation = null;
        foreach ($description->operations as $candidate) {
            if ($candidate->method === 'POST' && $candidate->path === $path) {
                $operation = $candidate;
            }
        }
        $json = $operation?->body !== null && str_contains(strtolower($operation->body->mediaType), 'json');
        $fields = $operation?->body !== null ? SchemaFields::fields($operation->body->schema, 1) : [];
        $user = Mapping::find($fields, Mapping::USERNAME)->name ?? 'username';
        $password = Mapping::find($fields, Mapping::SECRET)->name ?? 'password';
        // The password grant says itself: RFC 6749 requires grant_type=password on every such sign-in.
        $values = ['grant_type' => 'password', $user => '{{username}}', $password => '{{password}}'];
        $lacking = [];
        foreach ($fields as $field) {
            if (!$field->required || isset($values[$field->name])) {
                continue;
            }
            $value = self::given($field);
            if ($value === null) {
                $lacking[] = $field->name;
                $value = '';
            }
            $values[$field->name] = $value;
        }
        $answer = $operation === null ? null : Facts::of($operation)->answer();
        $token = null;
        foreach ($answer === null ? [] : SchemaFields::fields($answer) as $field) {
            if ($field->is('string') && in_array($field->words(), [['access', 'token'], ['token'], ['jwt'], ['access'], ['id', 'token'], ['auth', 'token']], true)) {
                $token ??= $field->path;
            }
        }
        // A sign-in by its path or operationId alone (prose never excuses a write), and its answer holding the token.
        if ($problem === null && !Lexicon::signsIn($path, $operation)) {
            $problem = sprintf('%s آدرس %s را برای ورود گفته، اما از مسیر و نامش برنمی‌آید که درخواست ورود باشد؛ نام کاربری و رمز به آن فرستاده نمی‌شود. درخواست ورود را در ویرایشگر بنویسید.', Findings::API, Problems::latin($path));
        }
        if ($problem === null && $token === null) {
            $problem = sprintf('%s نگفته جواب %s توکنی دارد؛ نام کاربری و رمز به درخواستی فرستاده نمی‌شود که توکن نمی‌دهد. درخواست ورود را در ویرایشگر بنویسید.', Findings::API, Problems::latin($path));
        }
        if ($problem === null && $lacking !== []) {
            $problem = sprintf('درخواست ورود %s را هم لازم دارد که %s مقدارش را نگفته؛ آن را در ویرایشگر بنویسید.', implode('، ', array_map(Problems::latin(...), $lacking)), Findings::API);
        }
        $findings->add('auth', self::WHERE, $problem !== null ? Finding::MISSING : $state, $problem ?? sprintf(
            'ورود به پنل با نام کاربری و رمز ادمین است: درخواست ورود به %s می‌رود، توکن از %s در جواب آن خوانده می‌شود و در هدر %s (%s) فرستاده می‌شود.',
            Problems::latin($path),
            Problems::latin((string) $token),
            Problems::latin('Authorization'),
            Problems::latin('Bearer'),
        ), $operation !== null ? "{$operation->method} {$operation->path}" : $source);
        // A sign-in with any problem keeps no path: the recipe is refused until the owner writes it, so no username and
        // password can reach a request that was not one.
        $request = [
            'method' => 'POST',
            'path' => $problem === null ? $path : '',
            'query' => [],
            'headers' => [],
            'body' => $json
                ? ['type' => 'json', 'json' => (string) json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'form' => []]
                : ['type' => 'form', 'json' => '', 'form' => array_map(static fn(string $name, mixed $value): array => [$name, is_bool($value) ? ($value ? 'true' : 'false') : (string) $value], array_keys($values), $values)],
        ];

        return ['mode' => 'login', 'login' => ['request' => $request, 'token_path' => $token ?? 'access_token', 'send' => ['in' => 'header', 'name' => 'Authorization', 'value' => 'Bearer {{token}}'], 'minutes' => 60]];
    }

    /** The value a required sign-in field takes that the description gives: its default, its one enum value, or `^x$`. */
    private static function given(Field $field): mixed
    {
        $enum = $field->enum();
        $default = $field->schema['default'] ?? null;

        return match (true) {
            is_scalar($default) => $default,
            count($enum) === 1 && is_scalar($enum[0]) => $enum[0],
            preg_match('/^\^([A-Za-z0-9_.-]+)\$\z/', TextPattern::of($field), $only) === 1 => $only[1],
            default => null,
        };
    }

    /**
     * A token URL as a path under the panel's address, which is the description's server URL: an absolute one's path, or
     * a host's path (`/api/admin/token`), less the server's path (`/api`); one with no leading `/` is relative to the
     * server already. Null for one on another host than the server's, or outside the server's path: no request of the
     * recipe can reach it.
     */
    private static function path(ApiDescription $description, string $url): ?string
    {
        $absolute = preg_match('~^[a-z][a-z0-9+.-]*://~i', $url) === 1;
        $path = $absolute ? (string) parse_url($url, PHP_URL_PATH) : (string) strtok($url, '?#');
        $server = $description->servers[0] ?? '';
        $host = parse_url($server, PHP_URL_HOST);
        if ($absolute && (!is_string($host) || strtolower((string) parse_url($url, PHP_URL_HOST)) !== strtolower($host))) {
            return null;
        }
        if (!$absolute && !str_starts_with($path, '/')) {
            return '/' . $path;
        }
        $base = rtrim((string) parse_url($server, PHP_URL_PATH), '/');
        if ($base === '') {
            return '/' . ltrim($path, '/');
        }

        return str_starts_with($path, $base . '/') ? substr($path, strlen($base)) : null;
    }

    /** @param array<string, mixed> $scheme */
    private static function rank(array $scheme): int
    {
        $type = strtolower(self::text($scheme['type'] ?? null));
        $flows = is_array($scheme['flows'] ?? null) ? $scheme['flows'] : [];
        $kind = match (true) {
            $type === 'http' && strtolower(self::text($scheme['scheme'] ?? null)) === 'bearer' => 'bearer',
            $type === 'http' && strtolower(self::text($scheme['scheme'] ?? null)) === 'basic' => 'basic',
            $type === 'apikey' => strtolower(self::text($scheme['in'] ?? null)),
            $type === 'oauth2' && is_array($flows['password'] ?? null) => 'password',
            default => 'other',
        };

        return self::RANK[$kind] ?? 9;
    }

    /**
     * Note a requirement of `$name` with another key beside it (two headers at once): the recipe sends one way in, the
     * other is the owner's to add.
     *
     * @param list<Facts> $operations
     */
    private static function together(ApiDescription $description, array $operations, string $name, Findings $findings): void
    {
        foreach ($operations as $fact) {
            foreach ($fact->operation->security ?? $description->security as $requirement) {
                $keys = array_map(strval(...), array_keys($requirement));
                if (in_array($name, $keys, true) && count($keys) > 1) {
                    // Each scheme by what it is sent as: a key's header or parameter name, else its own name.
                    $sent = static function (string $key) use ($description): string {
                        $named = $description->securitySchemes[$key]['name'] ?? null;

                        return is_string($named) && $named !== '' ? $named : $key;
                    };
                    $others = array_map(static fn(string $key): string => Problems::latin($sent($key)), array_diff($keys, [$name]));
                    $findings->add('auth.together', self::WHERE, Finding::MISSING, sprintf(
                        'درخواست‌های پنل %1$s را همراه %2$s می‌خواهند، اما دستورها فقط یکی را می‌فرستند (%2$s)؛ %1$s را در ویرایشگر به درخواست‌ها اضافه کنید.',
                        implode(' و ', $others),
                        Problems::latin($sent($name)),
                    ), 'security');

                    return;
                }
            }
        }
    }

    /** The word a key goes after, as a description says it ("prefix \"Token\"", "Bearer <token>"); null for none. */
    private static function prefix(string $about): ?string
    {
        if (preg_match('/prefix(?:ed)?(?:\s+(?:with|of|is))?\W{0,3}["\'«]?([A-Za-z][A-Za-z-]{1,20})["\'»]?/i', $about, $found) === 1 && strtolower($found[1]) !== 'the') {
            return $found[1];
        }

        return preg_match('/\b(Bearer|Token|JWT|Key|Api-Key)\s*[<{]/i', $about, $found) === 1 ? $found[1] : null;
    }

    /** A scheme's value as text: a string as it is, anything else (a list, a map) nothing. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}

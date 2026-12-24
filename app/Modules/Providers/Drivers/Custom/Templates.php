<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom;

use App\Modules\Providers\Drivers\Custom\Recipe\Absent;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;

/**
 * The `{{name}}` placeholders of a recipe's requests: which there are, which each request may use (checked as a recipe is
 * saved), and how a request's parts are written with a request's values (Vars). In a JSON body a string that is one
 * placeholder alone becomes the typed value (a number, true/false, null, text); inside a longer string it is written as
 * text. A value that came out "no limit" is written as the recipe's `values` say: 0, null, or — `omit` — the JSON key
 * holding it left out (a query or form parameter that is that placeholder alone too). A path's values are URL-encoded
 * and none may come out empty or only dots, so a request reaches the path it names and no other; a header's may hold
 * no line break.
 */
final class Templates
{
    /** One placeholder, as it is written. */
    public const PLACEHOLDER = '/\{\{([a-z_]+)\}\}/';

    /** What a client's create and update may say: the client and its terms. */
    public const USER = [
        'username', 'id', 'traffic_bytes', 'traffic_kb', 'traffic_mb', 'traffic_gb', 'expire_unix', 'expire_unix_ms',
        'expire_iso', 'expire_date', 'expire_days', 'on_hold_seconds', 'on_hold_days', 'ip_limit', 'telegram_id',
        'comment', 'enabled', 'status', 'uuid', 'random', 'now_unix',
    ];

    /** What a request about one client but its terms may say: who it is. */
    public const CLIENT = ['username', 'id', 'uuid', 'random', 'now_unix'];

    /** What a request about no client (the list, a connection test) may say. */
    public const PANEL = ['random', 'now_unix'];

    /** What the sign-in request may say: the admin's username and password. */
    public const LOGIN = ['username', 'password', 'uuid', 'random', 'now_unix'];

    /** What the way a token is sent may say. */
    public const TOKEN = ['token'];

    /** A client's terms: what a package panel's create and update never say, its package setting them. */
    public const TERMS = [
        'traffic_bytes', 'traffic_kb', 'traffic_mb', 'traffic_gb', 'expire_unix', 'expire_unix_ms', 'expire_iso',
        'expire_date', 'expire_days', 'on_hold_seconds', 'on_hold_days', 'ip_limit',
    ];

    /** What pages a list or a catalogue: the page from 1, the offset from 0, the page's size. */
    public const PAGING = ['page', 'offset', 'page_size'];

    /** Every placeholder there is. */
    public const ALL = [...self::USER, 'password', 'token', 'package', 'second_id', 'add_days', 'secret', ...self::PAGING];

    /** What a header's value never holds once written. */
    private const LINE_BREAK = '/[\r\n]/';

    /** One placeholder alone, the whole of a template. */
    private const ONLY = '/^\{\{([a-z_]+)\}\}\z/';

    /**
     * The placeholders the request `$request` (a key of `requests`, or `login`) may use — in a package panel's recipe
     * (`$packages`), a create and an update none of the terms (TERMS), a create the package: a create none of its
     * client's id (it is not made yet), a get none of it (the get is what reads it), nor of its second id; a new secret
     * only where the user's password is set (create, rotate); the paging only in a list or a catalogue.
     *
     * @return list<string>
     */
    public static function allowed(string $request, bool $packages = false): array
    {
        $terms = $packages ? self::TERMS : [];

        return match ($request) {
            'create', 'create_on_hold' => self::without([...self::USER, 'secret', ...($packages ? ['package'] : [])], ['id', ...$terms]),
            'update', 'update_on_hold' => self::without([...self::USER, 'second_id'], $terms),
            'get' => self::without(self::CLIENT, ['id']),
            'delete', 'enable', 'disable', 'reset', 'configs' => [...self::CLIENT, 'second_id'],
            'rotate' => [...self::CLIENT, 'second_id', 'secret'],
            'renew' => [...self::CLIENT, 'second_id', 'package'],
            'add_days' => [...self::CLIENT, 'second_id', 'add_days'],
            'list', 'packages' => [...self::PANEL, ...self::PAGING],
            'login' => self::LOGIN,
            default => self::PANEL,
        };
    }

    /**
     * The placeholders `$template` uses, in order, once each.
     *
     * @return list<string>
     */
    public static function names(string $template): array
    {
        preg_match_all(self::PLACEHOLDER, $template, $found);

        return array_values(array_unique($found[1]));
    }

    /**
     * Note what is wrong with `$template` (part `$where` of the recipe): a `{{` that is no placeholder, a placeholder
     * there is not, or one `$allowed` does not list — a term in a package panel's recipe (`$packages`) said to be the
     * package's.
     *
     * @param list<string> $allowed
     */
    public static function check(string $template, array $allowed, string $where, Problems $problems, bool $packages = false): void
    {
        $rest = (string) preg_replace(self::PLACEHOLDER, '', $template);
        if (str_contains($rest, '{{') || str_contains($rest, '}}')) {
            $problems->add($where, 'جای‌نما ناقص است: هر جای‌نما به شکل {{username}} با حروف کوچک انگلیسی و _ نوشته می‌شود.');
        }
        foreach (self::names($template) as $name) {
            if (!in_array($name, self::ALL, true)) {
                $problems->add($where, sprintf('جای‌نمای %s وجود ندارد.', Problems::latin("{{{$name}}}")));
            } elseif (!in_array($name, $allowed, true)) {
                $problems->add($where, sprintf($packages && in_array($name, self::TERMS, true)
                    ? 'جای‌نمای %s در دستورهای پنل پکیجی به کار نمی‌رود: حجم، زمان و تعداد کاربر را پکیج تعیین می‌کند.'
                    : 'جای‌نمای %s اینجا به کار نمی‌رود.', Problems::latin("{{{$name}}}")));
            }
        }
    }

    /**
     * Check a JSON body's text: an object or a list whose strings hold the placeholders (`{"a": "{{username}}"}`), never
     * a key.
     *
     * @param list<string> $allowed
     */
    public static function checkJson(string $json, array $allowed, string $where, Problems $problems, bool $packages = false): void
    {
        if (trim($json) === '') {
            $problems->add($where, 'بدنه JSON خالی است.');

            return;
        }
        $tree = json_decode($json, true, 64);
        if (!is_array($tree)) {
            $problems->add($where, 'متن JSON درست نیست؛ جای‌نماها باید داخل رشته باشند، مثل "{{traffic_bytes}}".');

            return;
        }
        array_walk_recursive($tree, static function (mixed $value) use ($allowed, $where, $problems, $packages): void {
            if (is_string($value)) {
                self::check($value, $allowed, $where, $problems, $packages);
            }
        });
        self::checkKeys($tree, $where, $problems);
    }

    /**
     * `$template` written with `$vars` as text; null when it is one placeholder alone that came out "no limit" with
     * `omit` (the parameter holding it is left out). `$encode` encodes each value (a path's).
     *
     * @param (\Closure(string): string)|null $encode
     */
    public static function text(string $template, Vars $vars, ?\Closure $encode = null): ?string
    {
        if (preg_match(self::ONLY, $template, $only) === 1 && $vars->absent($only[1]) === Absent::Omit) {
            return null;
        }

        return (string) preg_replace_callback(self::PLACEHOLDER, static function (array $match) use ($vars, $encode): string {
            $text = $vars->text($match[1]);

            return $encode !== null ? $encode($text) : $text;
        }, $template);
    }

    /**
     * A request's path written with `$vars`: each value URL-encoded, none empty or only dots (`/api/user/{{id}}` with no
     * id read would be the users' collection, `..` its parent), and the outcome a path of the panel's address alone:
     * from `/`, no empty segment, no `.` or `..` segment, encoded or not.
     *
     * @throws \UnexpectedValueException for a value that came out empty or only dots, or a path that would not stay so
     */
    public static function path(string $template, Vars $vars): string
    {
        $path = (string) self::text($template, $vars, static function (string $value): string {
            if ($value === '' || preg_match('/^\.+\z/', $value) === 1) {
                throw new \UnexpectedValueException('A value of the request\'s path came out empty or only dots.');
            }

            return rawurlencode($value);
        });
        if (!str_starts_with($path, '/') || str_contains($path, '//') || self::climbs($path)) {
            throw new \UnexpectedValueException('The request\'s path would not stay a path of the panel\'s address.');
        }

        return $path;
    }

    /**
     * Whether a path has a `.` or `..` segment as any server may read it: percent-encoded (`%2e`), or between slashes that
     * are (`a%2F..%2Fb`) or are backslashes.
     */
    public static function climbs(string $path): bool
    {
        return array_intersect(explode('/', strtr(rawurldecode($path), '\\', '/')), ['.', '..']) !== [];
    }

    /**
     * A header's value written with `$vars`; null for one left out (text()). A form's values go through text(): they
     * are URL-encoded, a line break in them harmless.
     *
     * @throws \UnexpectedValueException for a value that would hold a line break
     */
    public static function line(string $template, Vars $vars): ?string
    {
        $line = self::text($template, $vars);
        if ($line !== null && preg_match(self::LINE_BREAK, $line) === 1) {
            throw new \UnexpectedValueException('A header of the request would hold a line break.');
        }

        return $line;
    }

    /**
     * A JSON body's text written with `$vars`: each string that is one placeholder alone its typed value, the others
     * written as text; a key whose value holds a placeholder that came out "no limit" with `omit` left out (an item of
     * a list so too). Objects stay objects, `{}` among them.
     *
     * @throws \JsonException for a body that is no JSON (a recipe checked never has one)
     */
    public static function json(string $json, Vars $vars): string
    {
        $tree = json_decode($json, false, 64, JSON_THROW_ON_ERROR);

        return json_encode(self::written($tree, $vars), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** A JSON value written with `$vars`; an Omitted for one to leave out. */
    private static function written(mixed $value, Vars $vars): mixed
    {
        if ($value instanceof \stdClass) {
            $object = new \stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $item = self::written($item, $vars);
                if (!$item instanceof Omitted) {
                    $object->{$key} = $item;
                }
            }

            return $object;
        }
        if (is_array($value)) {
            return array_values(array_filter(array_map(static fn(mixed $item): mixed => self::written($item, $vars), $value), static fn(mixed $item): bool => !$item instanceof Omitted));
        }
        if (!is_string($value)) {
            return $value;
        }
        foreach (self::names($value) as $name) {
            if ($vars->absent($name) === Absent::Omit) {
                return new Omitted();
            }
        }
        if (preg_match(self::ONLY, $value, $only) === 1) {
            return $vars->typed($only[1]);
        }

        return self::text($value, $vars);
    }

    /**
     * `$names` without `$left`, in order.
     *
     * @param list<string> $names
     * @param list<string> $left
     * @return list<string>
     */
    private static function without(array $names, array $left): array
    {
        return array_values(array_diff($names, $left));
    }

    /**
     * Note a key of the body's objects that holds a placeholder: a key is the panel's field, never a value.
     *
     * @param array<mixed> $tree
     */
    private static function checkKeys(array $tree, string $where, Problems $problems): void
    {
        foreach ($tree as $key => $value) {
            if (is_string($key) && str_contains($key, '{{')) {
                $problems->add($where, sprintf('کلید %s جای‌نما دارد؛ جای‌نما فقط در مقدارها به کار می‌رود.', Problems::latin($key)));
            }
            if (is_array($value)) {
                self::checkKeys($value, $where, $problems);
            }
        }
    }
}

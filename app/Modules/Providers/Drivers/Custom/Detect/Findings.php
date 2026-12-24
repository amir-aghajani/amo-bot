<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Modules\Providers\Drivers\Custom\Recipe\ListMap;
use App\Modules\Providers\Drivers\Custom\Recipe\PackagesMap;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Drivers\Custom\Recipe\Request;

/**
 * The findings of one build, in the order they were made — one a part, the first kept —, and each problem
 * Recipe::parse() refused the built recipe for made a `missing` finding of its place (`درخواست ساخت کاربر › مسیر` →
 * `requests.create`), labelled as the editor names it.
 */
final class Findings
{
    /** "The API description", as every note says it. */
    public const API = "توضیح \u{2068}API\u{2069}";

    /** The places of the «خواندن جواب» tab, in the editor's words, by their part. */
    public const ANSWER = [
        'root' => 'جای کاربر در جواب',
        'many' => 'در این جا لیستی از کاربرهاست',
        'total' => 'تعداد کل در جواب',
        'name' => 'نام کاربر',
        'id' => 'شناسه کاربر',
        'second_id' => 'شناسه دوم',
        'used' => 'مصرف',
        'upload' => 'آپلود',
        'download' => 'دانلود',
        'limit' => 'حجم',
        'expire' => 'انقضا',
        'on_hold' => 'مدت در انتظار اولین اتصال',
        'enabled' => 'روشن بودن',
        'ended' => 'تمام شده',
        'link' => 'لینک اشتراک',
        'configs' => 'کانفیگ‌ها',
        'online' => 'آنلاین بودن',
        'ip_limit' => 'تعداد کاربر هم‌زمان',
        'credentials' => 'نام کاربری و رمز',
    ];

    /** «خطاها»' places, by their part. */
    public const ERRORS = ['not_found' => 'کاربر پیدا نشد', 'taken' => 'نام تکراری است', 'no_credit' => 'اعتبار کافی نیست', 'message' => 'جای متن خطای پنل'];

    /** @var array<string, Finding> By part */
    private array $found = [];

    /** The label of the «خواندن جواب» place `$part` (ANSWER). */
    public static function answer(string $part): string
    {
        return 'خواندن جواب › ' . self::ANSWER[$part];
    }

    /** Note `$part` — kept only when it is the part's first finding. */
    public function add(string $part, string $label, string $state, string $note, ?string $source = null): void
    {
        $this->found[$part] ??= new Finding($part, $label, $state, $note, $source);
    }

    /** @return list<Finding> */
    public function all(): array
    {
        return array_values($this->found);
    }

    /** `$text` with each run of Latin not yet set apart (`JSON`, `user.id`) set apart as its neighbours are. */
    private static function isolated(string $text): string
    {
        $parts = preg_split("/(\u{2068}[^\u{2069}]*\u{2069})/u", $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];

        return implode('', array_map(static fn(string $part): string => str_starts_with($part, "\u{2068}")
            ? $part
            : (string) preg_replace_callback('/[A-Za-z{][A-Za-z0-9_{}.\-\[\]]*(?: [A-Za-z][A-Za-z0-9_.\-]*)*/', static fn(array $latin): string => Problems::latin($latin[0]), $part), $parts));
    }

    /** Forget what was noted of `$part` and of its parts (`list`, `list.page_size`): a decision undone. */
    public function drop(string $part): void
    {
        foreach (array_keys($this->found) as $key) {
            if ($key === $part || str_starts_with($key, "{$part}.") || str_starts_with($key, "{$part}#")) {
                unset($this->found[$key]);
            }
        }
    }

    /** Note `$part` over what was noted of it before: a later decision undoes an earlier one (a list found, then dropped). */
    public function replace(string $part, string $label, string $state, string $note, ?string $source = null): void
    {
        $this->found[$part] = new Finding($part, $label, $state, $note, $source);
    }

    /**
     * Each problem of a refused recipe (`{where}: {what}`, as Problems keeps it) as a `missing` finding of its place — but
     * one of a place the builder already found missing, which says it in its own words.
     *
     * @param list<string> $problems
     * @param \Closure(string): ?string $source The operation a part's place was made of
     */
    public function refused(array $problems, \Closure $source): void
    {
        foreach ($problems as $index => $problem) {
            // A value left for the owner to fill is noted where it was left, with what to put there.
            if (str_contains($problem, Requests::FILL)) {
                continue;
            }
            [$where, $what] = str_contains($problem, ': ') ? explode(': ', $problem, 2) : ['دستورها', $problem];
            $part = self::part($where, $what);
            // A sign-in left without a path is said where the sign-in was found wanting.
            $said = $part === 'requests.login' ? 'auth' : $part;
            if (($this->found[$said] ?? null)?->state === Finding::MISSING) {
                continue;
            }
            $this->found[isset($this->found[$part]) ? "{$part}#{$index}" : $part] = new Finding($part, self::isolated($where), Finding::MISSING, self::isolated($what), $source($part));
        }
    }

    /** A place in an answer (a dot path; '' the whole of it), as every note says it. */
    public static function place(string $path): string
    {
        return $path === '' ? 'کل جواب' : Problems::latin($path);
    }

    /** The label of request `$key` in the editor's words (a package panel's update is its details'). */
    public static function request(string $key, bool $packages = false): string
    {
        return $packages && $key === 'update' ? Request::DETAILS : (Request::LABELS[$key] ?? $key);
    }

    /** The place of a problem's `$where` (and, for the requests' tab, the request its `$what` names) as a part. */
    private static function part(string $where, string $what): string
    {
        $head = explode(' › ', $where);
        $first = $head[0];
        $second = $head[1] ?? '';
        $requests = array_flip(Request::LABELS) + [Request::DETAILS => 'update'];
        if (str_starts_with($first, 'درخواست ')) {
            return 'requests.' . ($requests[substr($first, strlen('درخواست '))] ?? 'requests');
        }
        if ($first === 'درخواست‌ها') {
            foreach ($requests as $label => $key) {
                if (str_contains($what, "«{$label}»")) {
                    return "requests.{$key}";
                }
            }

            return 'requests';
        }
        if ($first === 'خواندن جواب') {
            $answer = array_flip(self::ANSWER);

            return match (true) {
                in_array($second, ['جای کاربرها', 'تعداد کل کاربرها', ListMap::PAGE_SIZE], true) => 'list',
                in_array($second, ['پکیج‌ها', PackagesMap::PAGE_SIZE], true) => 'packages',
                $second === 'اعتبار پنل' => 'balance',
                in_array($second, ['جای کانفیگ‌ها در جواب', 'نوع جواب'], true) => 'configs_answer',
                isset($answer[$second]) => 'user.' . $answer[$second],
                default => 'user',
            };
        }
        if ($first === 'خطاها') {
            $errors = array_flip(self::ERRORS);

            return isset($errors[$second]) ? 'errors.' . $errors[$second] : 'errors';
        }

        return match ($first) {
            'ورود به پنل' => 'auth',
            'نام کاربرها' => 'names',
            'مقدارها' => 'values',
            'رمز کاربرها' => 'secret',
            default => 'recipe',
        };
    }
}

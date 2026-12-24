<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

use App\Modules\Providers\Drivers\Custom\Templates;

/**
 * One HTTP request of the recipe: its method, its path under the panel's address, its query and header rows, its body
 * (none, JSON text with placeholders inside its strings, or form rows sent URL-encoded or as multipart/form-data) and
 * an optional extra test of a 2xx answer (`ok`: the value at a path equals a value). Every part is a template
 * (Templates), checked against the placeholders its request may use. A path is a path of the panel's address alone: from
 * `/`, never a scheme, a host, `..` or `//`. A request that only reads (READS) is a GET or a POST: it is what a try sends
 * as it is written, and what «تست اتصال» sends.
 */
final readonly class Request
{
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** The requests that only read: never a PUT, a PATCH or a DELETE. */
    public const READS = ['get', 'list', 'configs', 'test', 'packages', 'balance'];

    /** The methods a request that only reads may have. */
    private const READ_METHODS = ['GET', 'POST'];

    private const BODIES = ['none', 'json', 'form', 'multipart'];

    /** The bodies of rows (`form`): URL-encoded, or multipart/form-data. */
    private const ROW_BODIES = ['form', 'multipart'];

    /** Each request in the owner's words, by its key (and the sign-in's). */
    public const LABELS = [
        'login' => 'ورود به پنل',
        'create' => 'ساخت کاربر',
        'get' => 'خواندن کاربر',
        'update' => 'ویرایش کاربر',
        'delete' => 'حذف کاربر',
        'enable' => 'روشن کردن کاربر',
        'disable' => 'خاموش کردن کاربر',
        'reset' => 'صفر کردن مصرف',
        'list' => 'لیست کاربرها',
        'rotate' => 'تغییر لینک',
        'configs' => 'خواندن کانفیگ‌ها',
        'test' => 'تست اتصال',
        'create_on_hold' => 'ساخت کاربر با شروع از اولین اتصال',
        'update_on_hold' => 'ویرایش کاربر با شروع از اولین اتصال',
        'packages' => 'خواندن پکیج‌ها',
        'renew' => 'تمدید با پکیج',
        'add_days' => 'افزودن روز',
        'balance' => 'اعتبار پنل',
    ];

    /** What a package panel's update is: its details alone (Recipe::sellsPackages()). */
    public const DETAILS = 'ویرایش مشخصات';

    /** The placeholders that page a list or a catalogue. */
    private const PAGING = ['page', 'offset'];

    /** The most rows of a query, the headers or a form. */
    private const ROWS = 30;

    /** The longest JSON body's text. */
    private const JSON_MAX = 20000;

    /** The longest path. */
    private const PATH_MAX = 1000;

    /** A header's name: an HTTP token. */
    private const HEADER_NAME = "/^[!#$%&'*+\\-.^_`|~0-9A-Za-z]{1,100}\\z/";

    /** Headers the shop sets itself, or that would send the request elsewhere. */
    private const OWN_HEADERS = ['host', 'content-length', 'transfer-encoding', 'connection'];

    /**
     * @param list<array{string, string}> $query
     * @param list<array{string, string}> $headers
     * @param list<array{string, string}> $form
     */
    public function __construct(
        /** The request's key (`create`, `get` …, `login`). */
        public string $key,
        public string $method,
        public string $path,
        public array $query = [],
        public array $headers = [],
        public string $body = 'none',
        public string $json = '',
        public array $form = [],
        public ?Expect $ok = null,
        /** Its name where the recipe's kind names it otherwise (DETAILS); null for its key's. */
        public ?string $called = null,
    ) {}

    /** The request's name in the owner's words. */
    public function label(): string
    {
        return $this->called ?? self::LABELS[$this->key] ?? $this->key;
    }

    /** Whether it pages (holds `{{page}}` or `{{offset}}`): asked page after page, as its answer map's page size says. */
    public function paged(): bool
    {
        return array_intersect(self::PAGING, $this->placeholders()) !== [];
    }

    /** Note that it uses a paging placeholder without the page size («`$label`», kept at `$key`) its value comes from. */
    public function noteNoPageSize(string $label, string $key, Problems $problems): void
    {
        $used = array_intersect(Templates::PAGING, $this->placeholders());
        $problems->add('درخواست ' . $this->label(), sprintf(
            'جای‌نمای %s به کار رفته، اما «%s» (%s) داده نشده است.',
            implode('، ', array_map(static fn(string $name): string => Problems::latin("{{{$name}}}"), $used)),
            $label,
            $key,
        ));
    }

    /** Whether any of its parts uses the placeholder `$name`. */
    public function uses(string $name): bool
    {
        return in_array($name, $this->placeholders(), true);
    }

    /**
     * Every placeholder its parts use — a JSON body's as its strings are read, escapes and all (a brace written as its
     * JSON escape is a brace, as Templates::json() writes it).
     *
     * @return list<string>
     */
    public function placeholders(): array
    {
        $texts = [$this->path, ...array_column($this->query, 1), ...array_column($this->headers, 1)];
        $texts = [...$texts, ...match ($this->body) {
            'json' => self::strings($this->json),
            'form', 'multipart' => array_column($this->form, 1),
            default => [],
        }];

        return array_values(array_unique(array_merge(...array_map(Templates::names(...), $texts))));
    }

    /**
     * Read the request `$key` of the recipe — of a package panel's (`$packages`), whose create and update say nothing of
     * terms; null (noted) for one that is no request.
     */
    public static function read(mixed $raw, string $key, Problems $problems, bool $packages = false): ?self
    {
        $called = $packages && $key === 'update' ? self::DETAILS : null;
        $where = 'درخواست ' . ($called ?? self::LABELS[$key] ?? $key);
        $raw = $problems->object($raw, $where, ['method', 'path', 'query', 'headers', 'body', 'ok']);
        if ($raw === null) {
            return null;
        }
        $allowed = Templates::allowed($key, $packages);
        $before = count($problems->all());

        $method = $problems->choice($raw['method'] ?? null, "{$where} › متد", self::METHODS);
        // A read sent as a write would change the panel where only a read is meant: by a try, by «تست اتصال».
        if ($method !== null && in_array($key, self::READS, true) && !in_array($method, self::READ_METHODS, true)) {
            $problems->add("{$where} › متد", 'این درخواست فقط می‌خواند: متدش GET یا POST است، نه PUT، PATCH یا DELETE.');
        }
        $path = $problems->text($raw['path'] ?? null, "{$where} › مسیر", max: self::PATH_MAX);
        if ($path !== null) {
            self::checkPath($path, $allowed, "{$where} › مسیر", $problems, $packages);
        }
        $query = $problems->pairs($raw['query'] ?? null, "{$where} › پارامترهای query", self::ROWS);
        $headers = $problems->pairs($raw['headers'] ?? null, "{$where} › هدرها", self::ROWS, self::HEADER_NAME, 'نام هدر فقط حروف انگلیسی، رقم و - است.');
        self::checkRows($query, $allowed, "{$where} › پارامترهای query", $problems, $packages);
        self::checkRows($headers, $allowed, "{$where} › هدرها", $problems, $packages);
        foreach ($headers as [$name]) {
            if (in_array(strtolower($name), self::OWN_HEADERS, true)) {
                $problems->add("{$where} › هدرها", sprintf('هدر %s را فروشگاه خودش می‌فرستد.', Problems::latin($name)));
            }
        }
        [$body, $json, $form] = self::readBody($raw['body'] ?? null, "{$where} › بدنه درخواست", $allowed, $problems, $packages);
        $ok = isset($raw['ok']) ? Expect::read($raw['ok'], "{$where} › آزمون موفقیت", $problems) : null;

        if ($method === null || $path === null || count($problems->all()) > $before) {
            return null;
        }

        return new self($key, $method, $path, $query, $headers, $body, $json, $form, $ok, $called);
    }

    /**
     * The strings of a JSON body, where its placeholders are — escapes read; the text itself when it is no JSON (a
     * request made in code, never one read).
     *
     * @return list<string>
     */
    private static function strings(string $json): array
    {
        $tree = json_decode($json, true, 64);
        if (!is_array($tree)) {
            return [$json];
        }
        $strings = [];
        array_walk_recursive($tree, static function (mixed $value) use (&$strings): void {
            if (is_string($value)) {
                $strings[] = $value;
            }
        });

        return $strings;
    }

    /**
     * The request as the recipe keeps it: every part present, the body's other kinds empty.
     *
     * @return array{method: string, path: string, query: list<array{string, string}>, headers: list<array{string, string}>, body: array{type: string, json: string, form: list<array{string, string}>}, ok?: array{path: string, equals: mixed}}
     */
    public function toArray(): array
    {
        return [
            'method' => $this->method,
            'path' => $this->path,
            'query' => $this->query,
            'headers' => $this->headers,
            'body' => ['type' => $this->body, 'json' => $this->body === 'json' ? $this->json : '', 'form' => in_array($this->body, self::ROW_BODIES, true) ? $this->form : []],
        ] + ($this->ok !== null ? ['ok' => $this->ok->toArray()] : []);
    }

    /**
     * A path of the panel's address alone: from `/`, no `//`, no `.` or `..` segment (written `%2e` or not), no query or
     * fragment (the query has rows of its own), no space, and placeholders its request may use (`$packages`: in a package
     * panel's recipe).
     *
     * @param list<string> $allowed
     */
    private static function checkPath(string $path, array $allowed, string $where, Problems $problems, bool $packages): void
    {
        $problem = match (true) {
            !str_starts_with($path, '/') => 'باید با / شروع شود؛ آدرس پنل جلوی آن می‌آید (نه http:// و نام هاست).',
            str_contains($path, '//') => 'نباید // داشته باشد؛ هر درخواست فقط به همان پنل می‌رود.',
            Templates::climbs($path) => 'نباید . یا .. داشته باشد؛ هر درخواست فقط به همان پنل می‌رود.',
            str_contains($path, '?') || str_contains($path, '#') => 'نباید ? یا # داشته باشد؛ پارامترهای query ردیف‌های خودشان را دارند.',
            preg_match('/\s/u', $path) === 1 => 'نباید فاصله داشته باشد.',
            default => null,
        };
        if ($problem !== null) {
            $problems->add($where, $problem);

            return;
        }
        Templates::check($path, $allowed, $where, $problems, $packages);
    }

    /**
     * Note what is wrong with rows of [name, template] (`$where` the editor's group): a name holding a placeholder, a
     * value one its request may not use — each named by its row's name.
     *
     * @param list<array{string, string}> $rows
     * @param list<string> $allowed
     */
    private static function checkRows(array $rows, array $allowed, string $where, Problems $problems, bool $packages): void
    {
        foreach ($rows as [$name, $value]) {
            $field = "{$where} › " . Problems::latin($name);
            if (str_contains($name, '{{')) {
                $problems->add($field, 'نام جای‌نما ندارد؛ جای‌نما فقط در مقدار به کار می‌رود.');
            }
            Templates::check($value, $allowed, $field, $problems, $packages);
        }
    }

    /**
     * The body: its kind, and its JSON text or rows (a form's, a multipart form's).
     *
     * @param list<string> $allowed
     * @return array{string, string, list<array{string, string}>}
     */
    private static function readBody(mixed $raw, string $where, array $allowed, Problems $problems, bool $packages): array
    {
        if ($raw === null) {
            return ['none', '', []];
        }
        $raw = $problems->object($raw, $where, ['type', 'json', 'form']);
        if ($raw === null) {
            return ['none', '', []];
        }
        $type = $problems->choice($raw['type'] ?? null, "{$where} › نوع", self::BODIES) ?? 'none';
        if ($type === 'json') {
            $json = $raw['json'] ?? null;
            if (!is_string($json) || mb_strlen($json) > self::JSON_MAX || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $json) === 1) {
                $problems->add("{$where} › JSON", sprintf('باید متن JSON باشد، حداکثر %d کاراکتر.', self::JSON_MAX));

                return ['json', '', []];
            }
            Templates::checkJson($json, $allowed, "{$where} › JSON", $problems, $packages);

            return ['json', $json, []];
        }
        if (in_array($type, self::ROW_BODIES, true)) {
            $form = $problems->pairs($raw['form'] ?? null, "{$where} › فیلدهای فرم", self::ROWS);
            self::checkRows($form, $allowed, "{$where} › فیلدهای فرم", $problems, $packages);
            if ($form === []) {
                $problems->add("{$where} › فیلدهای فرم", 'بدنه فرم ردیفی ندارد.');
            }

            return [$type, '', $form];
        }

        return ['none', '', []];
    }
}

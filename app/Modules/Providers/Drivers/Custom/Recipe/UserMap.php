<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * Where a user is in the get request's answer (`root`; with `many`, a list in which the user is the item of its name),
 * and where each of its values is in it — the same paths read each item of the list request's answer. Its name, quota,
 * term and switch are required, its traffic used one way (`used`, or `upload` and `download`); the rest as the panel
 * tells them: its id on the panel (what `{{id}}` stands for), a term waiting for the first connection, its subscription
 * link (a relative one put after `prefix`), its config links, presence and IP limit.
 */
final readonly class UserMap
{
    private const WHERE = 'خواندن جواب';

    /** @param list<mixed> $enabledOn The values at `enabledPath` that mean switched on */
    public function __construct(
        public string $root,
        public bool $many,
        public string $name,
        public ?string $id,
        public ?Value $used,
        public ?Value $upload,
        public ?Value $download,
        public Value $limit,
        public Value $expire,
        public ?Value $onHold,
        public string $enabledPath,
        public array $enabledOn,
        public ?string $linkPath = null,
        public ?string $linkPrefix = null,
        public ?string $configsPath = null,
        public ?Value $online = null,
        public ?Value $ipLimit = null,
    ) {}

    public static function read(mixed $raw, Problems $problems): ?self
    {
        $raw = $problems->object($raw, self::WHERE, ['root', 'many', 'name', 'id', 'used', 'upload', 'download', 'limit', 'expire', 'on_hold', 'enabled', 'link', 'configs', 'online', 'ip_limit']);
        if ($raw === null) {
            return null;
        }
        $before = count($problems->all());
        $at = static fn(string $what): string => self::WHERE . ' › ' . $what;

        $root = $problems->path($raw['root'] ?? '', $at('جای کاربر در جواب')) ?? '';
        $many = $problems->bool($raw['many'] ?? null, $at('در این جا لیستی از کاربرهاست'));
        $name = $problems->path($raw['name'] ?? null, $at('نام کاربر'), required: true);
        $id = self::optionalPath($raw, 'id', $at('شناسه کاربر'), $problems);
        $used = self::optional($raw, 'used', $at('مصرف'), Value::TRAFFIC, $problems);
        $upload = self::optional($raw, 'upload', $at('آپلود'), Value::TRAFFIC, $problems);
        $download = self::optional($raw, 'download', $at('دانلود'), Value::TRAFFIC, $problems);
        if (!isset($raw['used']) && !(isset($raw['upload']) && isset($raw['download']))) {
            $problems->add($at('مصرف'), 'مصرف کاربر را بدهید: یا مصرف کل (used)، یا آپلود و دانلود (upload و download).');
        }
        $limit = isset($raw['limit']) ? Value::read($raw['limit'], $at('حجم'), Value::TRAFFIC, $problems) : null;
        if (!isset($raw['limit'])) {
            $problems->add($at('حجم'), 'جای حجم کاربر در جواب (limit) داده نشده است.');
        }
        $expire = isset($raw['expire']) ? Value::read($raw['expire'], $at('انقضا'), Value::MOMENT, $problems) : null;
        if (!isset($raw['expire'])) {
            $problems->add($at('انقضا'), 'جای انقضای کاربر در جواب (expire) داده نشده است.');
        }
        $onHold = self::optional($raw, 'on_hold', $at('مدت در انتظار اولین اتصال'), Value::TERM, $problems);
        [$enabledPath, $enabledOn] = self::enabled($raw['enabled'] ?? null, $at('روشن بودن'), $problems);
        [$linkPath, $linkPrefix] = self::link($raw['link'] ?? null, $at('لینک اشتراک'), $problems);
        $configs = null;
        if (isset($raw['configs'])) {
            $map = $problems->object($raw['configs'], $at('کانفیگ‌ها'), ['path']);
            $configs = $map === null ? null : $problems->path($map['path'] ?? null, $at('کانفیگ‌ها › مسیر'), required: true);
        }
        $online = self::optional($raw, 'online', $at('آنلاین بودن'), Value::PRESENCE, $problems);
        $ipLimit = self::optional($raw, 'ip_limit', $at('تعداد کاربر هم‌زمان'), null, $problems);

        if ($name === null || $limit === null || $expire === null || $enabledPath === null || count($problems->all()) > $before) {
            return null;
        }

        return new self($root, $many, $name, $id, $used, $upload, $download, $limit, $expire, $onHold, $enabledPath, $enabledOn, $linkPath, $linkPrefix, $configs, $online, $ipLimit);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $values = ['used' => $this->used, 'upload' => $this->upload, 'download' => $this->download];
        $more = ['on_hold' => $this->onHold];

        return array_filter([
            'root' => $this->root,
            'many' => $this->many,
            'name' => $this->name,
            'id' => $this->id,
            ...array_map(static fn(?Value $value): ?array => $value?->toArray(), $values),
            'limit' => $this->limit->toArray(),
            'expire' => $this->expire->toArray(),
            ...array_map(static fn(?Value $value): ?array => $value?->toArray(), $more),
            'enabled' => ['path' => $this->enabledPath, 'on' => $this->enabledOn],
            'link' => $this->linkPath === null ? null : ['path' => $this->linkPath] + ($this->linkPrefix !== null ? ['prefix' => $this->linkPrefix] : []),
            'configs' => $this->configsPath === null ? null : ['path' => $this->configsPath],
            'online' => $this->online?->toArray(),
            'ip_limit' => $this->ipLimit?->toArray(),
        ], static fn(mixed $part): bool => $part !== null);
    }

    /**
     * An optional value: absent (or null) is none.
     *
     * @param array<string, mixed> $raw
     * @param list<string>|null $units
     */
    private static function optional(array $raw, string $key, string $where, ?array $units, Problems $problems): ?Value
    {
        return isset($raw[$key]) ? Value::read($raw[$key], $where, $units, $problems) : null;
    }

    /**
     * An optional path: absent, null or "" is none.
     *
     * @param array<string, mixed> $raw
     */
    private static function optionalPath(array $raw, string $key, string $where, Problems $problems): ?string
    {
        $path = isset($raw[$key]) ? $problems->path($raw[$key], $where) : null;

        return $path === '' ? null : $path;
    }

    /**
     * Where the switch is, and the values that mean on.
     *
     * @return array{string|null, list<mixed>}
     */
    private static function enabled(mixed $raw, string $where, Problems $problems): array
    {
        if ($raw === null) {
            $problems->add($where, 'جای روشن بودن کاربر در جواب (enabled) داده نشده است.');

            return [null, []];
        }
        $raw = $problems->object($raw, $where, ['path', 'on']);
        if ($raw === null) {
            return [null, []];
        }
        $path = $problems->path($raw['path'] ?? null, "{$where} › مسیر", required: true);
        $on = $raw['on'] ?? null;
        if (!is_array($on) || !array_is_list($on) || $on === [] || count($on) > 20) {
            $problems->add("{$where} › مقدارهای روشن", 'فهرست مقدارهایی که یعنی کاربر روشن است را بدهید (مثل ["active"])، حداکثر 20 تا.');

            return [null, []];
        }
        $values = [];
        foreach ($on as $value) {
            $values[] = $problems->scalar($value, "{$where} › مقدارهای روشن");
        }

        return [$path, $values];
    }

    /**
     * Where the subscription link is, and what a relative one goes after (an http(s) address; "" none).
     *
     * @return array{string|null, string|null}
     */
    private static function link(mixed $raw, string $where, Problems $problems): array
    {
        if ($raw === null) {
            return [null, null];
        }
        $raw = $problems->object($raw, $where, ['path', 'prefix']);
        if ($raw === null) {
            return [null, null];
        }
        $path = $problems->path($raw['path'] ?? null, "{$where} › مسیر", required: true);
        $prefix = $problems->text($raw['prefix'] ?? '', "{$where} › پیشوند لینک نسبی", required: false, max: 255);
        if ($prefix !== null && $prefix !== '' && preg_match('~^https?://[^/\s?#]+~i', $prefix) !== 1) {
            $problems->add("{$where} › پیشوند لینک نسبی", 'باید آدرس کامل باشد (مثل https://sub.example.com).');
            $prefix = null;
        }

        return [$path, $prefix === '' ? null : ($prefix !== null ? rtrim($prefix, '/') : null)];
    }
}

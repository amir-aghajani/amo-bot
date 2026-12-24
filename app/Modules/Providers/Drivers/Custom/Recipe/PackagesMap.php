<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * Where a package panel's packages are in the answer of the «خواندن پکیج‌ها» request (`packages`), and each one's values:
 * its key (what `{{package}}` stands for), title, traffic (in a unit as the user's limit; 0, null, absent or one of
 * `unlimited`'s words no limit), whole days, and — when the panel says them — its devices and its price (the panel's own
 * number, shown to the owner alone). Its presence makes the recipe a package panel's (Recipe::sellsPackages()). With a
 * paging placeholder in its request, `page_size` packages a page.
 */
final readonly class PackagesMap
{
    /** The answer in the editor's words (the «خواندن جواب» tab, the packages request's answer). */
    public const WHERE = 'خواندن جواب › پکیج‌ها';

    /** The page size, in the editor's words. */
    public const PAGE_SIZE = 'پکیج‌های هر صفحه';

    /** The most words listed as no limit. */
    private const UNLIMITED_MOST = 20;

    /** @param list<string> $unlimited Words at the traffic path that mean no limit */
    public function __construct(
        public string $items,
        public string $key,
        public string $title,
        public Value $traffic,
        public array $unlimited,
        public string $days,
        public ?string $devices = null,
        public ?string $price = null,
        public ?int $pageSize = null,
    ) {}

    public static function read(mixed $raw, Problems $problems): ?self
    {
        $raw = $problems->object($raw, self::WHERE, ['items', 'key', 'title', 'traffic', 'unlimited', 'days', 'devices', 'price', 'page_size']);
        if ($raw === null) {
            return null;
        }
        $before = count($problems->all());
        $at = static fn(string $what): string => self::WHERE . ' › ' . $what;

        $items = $problems->path($raw['items'] ?? '', $at('جای پکیج‌ها'));
        $key = $problems->path($raw['key'] ?? null, $at('شناسه پکیج'), required: true);
        $title = $problems->path($raw['title'] ?? null, $at('نام پکیج'), required: true);
        $traffic = isset($raw['traffic']) ? Value::read($raw['traffic'], $at('حجم پکیج'), Value::TRAFFIC, $problems) : null;
        if (!isset($raw['traffic'])) {
            $problems->add($at('حجم پکیج'), 'جای حجم پکیج در جواب (packages.traffic) داده نشده است.');
        }
        $unlimited = self::words($raw['unlimited'] ?? [], $at('مقدارهای حجم نامحدود'), $problems);
        $days = $problems->path($raw['days'] ?? null, $at('روزهای پکیج'), required: true);
        $devices = isset($raw['devices']) ? $problems->path($raw['devices'], $at('تعداد کاربر پکیج')) : null;
        $price = isset($raw['price']) ? $problems->path($raw['price'], $at('قیمت پکیج')) : null;
        $pageSize = isset($raw['page_size']) ? $problems->whole($raw['page_size'], 'خواندن جواب › ' . self::PAGE_SIZE, 1, ListMap::PAGE_MOST) : null;

        if ($items === null || $key === null || $title === null || $traffic === null || $days === null || count($problems->all()) > $before) {
            return null;
        }

        return new self($items, $key, $title, $traffic, $unlimited, $days, $devices === '' ? null : $devices, $price === '' ? null : $price, $pageSize);
    }

    /** The same map without a page size: what is kept when its request has no paging placeholder. */
    public function unpaged(): self
    {
        return new self($this->items, $this->key, $this->title, $this->traffic, $this->unlimited, $this->days, $this->devices, $this->price);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'items' => $this->items,
            'key' => $this->key,
            'title' => $this->title,
            'traffic' => $this->traffic->toArray(),
            'unlimited' => $this->unlimited === [] ? null : $this->unlimited,
            'days' => $this->days,
            'devices' => $this->devices,
            'price' => $this->price,
            'page_size' => $this->pageSize,
        ], static fn(mixed $part): bool => $part !== null);
    }

    /**
     * The words that mean no limit: a list of texts, trimmed as the panel's is read (Reader::package()).
     *
     * @return list<string>
     */
    private static function words(mixed $raw, string $where, Problems $problems): array
    {
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > self::UNLIMITED_MOST) {
            $problems->add($where, sprintf('باید فهرستی از متن‌ها باشد (مثل ["Unlimited"])، حداکثر %d تا.', self::UNLIMITED_MOST));

            return [];
        }
        $words = [];
        foreach ($raw as $word) {
            $word = $problems->text($word, $where, max: 100);
            if ($word !== null) {
                $words[] = trim($word);
            }
        }

        return array_values(array_unique($words));
    }
}

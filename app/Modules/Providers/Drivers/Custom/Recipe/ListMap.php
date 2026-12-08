<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * Where the users are in the list request's answer (`list.items`, each read as the get's user is) and, when the panel
 * says it, how many it has in all (`list.total`): a total above the users given is a list the shop does not read at
 * once — it then asks client by client. With a paging placeholder in its request, `page_size` users a page.
 */
final readonly class ListMap
{
    /** Where the users are, in the editor's words (the «خواندن جواب» tab, the list's answer). */
    public const WHERE = 'خواندن جواب › جای کاربرها';

    /** The page size, in the editor's words. */
    public const PAGE_SIZE = 'کاربرهای هر صفحه';

    /** The largest page a paged list or catalogue asks for. */
    public const PAGE_MOST = 500;

    public function __construct(
        public string $items,
        public ?string $total = null,
        public ?int $pageSize = null,
    ) {}

    public static function read(mixed $raw, Problems $problems): ?self
    {
        $raw = $problems->object($raw, self::WHERE, ['items', 'total', 'page_size']);
        if ($raw === null) {
            return null;
        }
        $before = count($problems->all());
        $items = $problems->path($raw['items'] ?? '', self::WHERE);
        $total = isset($raw['total']) ? $problems->path($raw['total'], 'خواندن جواب › تعداد کل کاربرها') : null;
        $pageSize = isset($raw['page_size']) ? $problems->whole($raw['page_size'], 'خواندن جواب › ' . self::PAGE_SIZE, 1, self::PAGE_MOST) : null;

        return $items === null || count($problems->all()) > $before ? null : new self($items, $total === '' ? null : $total, $pageSize);
    }

    /** The same map without a page size: what is kept when its request has no paging placeholder. */
    public function unpaged(): self
    {
        return new self($this->items, $this->total);
    }

    /** @return array{items: string, total?: string, page_size?: int} */
    public function toArray(): array
    {
        return ['items' => $this->items] + ($this->total !== null ? ['total' => $this->total] : []) + ($this->pageSize !== null ? ['page_size' => $this->pageSize] : []);
    }
}

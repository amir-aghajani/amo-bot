<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * Where the users are in the list request's answer (`list.items`, each read as the get's user is) and, when the panel
 * says it, how many it has in all (`list.total`): a total above the users given is a list the shop does not read at
 * once — it then asks client by client.
 */
final readonly class ListMap
{
    /** Where the users are, in the editor's words (the «خواندن جواب» tab, the list's answer). */
    public const WHERE = 'خواندن جواب › جای کاربرها';

    public function __construct(
        public string $items,
        public ?string $total = null,
    ) {}

    public static function read(mixed $raw, Problems $problems): ?self
    {
        $raw = $problems->object($raw, self::WHERE, ['items', 'total']);
        if ($raw === null) {
            return null;
        }
        $items = $problems->path($raw['items'] ?? '', self::WHERE);
        $total = isset($raw['total']) ? $problems->path($raw['total'], 'خواندن جواب › تعداد کل کاربرها') : null;

        return $items === null ? null : new self($items, $total === '' ? null : $total);
    }

    /** @return array{items: string, total?: string} */
    public function toArray(): array
    {
        return ['items' => $this->items] + ($this->total !== null ? ['total' => $this->total] : []);
    }
}

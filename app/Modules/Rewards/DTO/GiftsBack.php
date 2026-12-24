<?php

declare(strict_types=1);

namespace App\Modules\Rewards\DTO;

use App\Modules\Rewards\Enums\GiftKind;

/**
 * What a refund would do with an order's gifts, for whoever confirms it: the order's own (Services\GiftRefunds::quote()),
 * or a prorated one with its service's delete (Services\GiftRefunds::left()).
 */
final readonly class GiftsBack
{
    /**
     * @param numeric-string $wallet The wallet credit they gave — a prorated refund's: or are still to give —, kept back of the money
     * @param list<GiftBack> $items Every gift given or still to be given, wallet credit among them
     */
    public function __construct(
        public string $wallet = '0.00',
        public array $items = [],
    ) {}

    /**
     * The free services the order's gifts gave, or began to.
     *
     * @return list<GiftBack>
     */
    public function services(): array
    {
        return array_values(array_filter($this->items, static fn(GiftBack $item): bool => $item->gift->kind === GiftKind::Service && $item->gift->gift_order_id !== null));
    }

    /**
     * As the refund's confirmation reads it; null for an order with no gift to speak of.
     *
     * @return array{wallet: string, items: list<array{id: int, kind: string|null, words: string, given: bool, back: bool, replaced: bool, why: string|null}>}|null
     */
    public function toArray(): ?array
    {
        return $this->items === [] ? null : [
            'wallet' => $this->wallet,
            'items' => array_map(static fn(GiftBack $item): array => $item->toArray(), $this->items),
        ];
    }
}

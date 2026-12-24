<?php

declare(strict_types=1);

namespace App\Modules\Rewards\DTO;

use App\Modules\Orders\Models\Order;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Services\GiftRefunds;

/** One of an order's gifts as a refund would leave it (Services\GiftRefunds): taken back, never given, or standing. */
final readonly class GiftBack
{
    public function __construct(
        public OrderGift $gift,
        /** Why it stands, in support's words; null: the refund leaves the customer without it. */
        public ?string $stands = null,
        /** Days, traffic or devices of a renewal a newer one replaced: they went off the service then. */
        public bool $replaced = false,
        /** A free service delivered and deleted since: there is nothing of it to take back. */
        public bool $gone = false,
    ) {}

    /** Whether the customer has it — a free service from the moment its order is paid —: only that can be taken back. */
    public function given(): bool
    {
        return $this->gift->status === OrderGiftStatus::Given || in_array($this->gift->giftOrder?->status->value, Order::KEPT, true);
    }

    /** @return array{id: int, kind: string|null, words: string, given: bool, back: bool, replaced: bool, why: string|null} */
    public function toArray(): array
    {
        return [
            'id' => $this->gift->id,
            'kind' => $this->gift->kind?->value,
            'words' => $this->gift->line()?->words() ?? $this->gift->offer_name,
            'given' => $this->given(),
            'back' => $this->stands === null,
            'replaced' => $this->replaced,
            'why' => $this->stands ?? ($this->gone ? GiftRefunds::GONE : null),
        ];
    }
}

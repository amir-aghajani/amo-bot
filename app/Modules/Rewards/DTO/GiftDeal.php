<?php

declare(strict_types=1);

namespace App\Modules\Rewards\DTO;

use App\Modules\Rewards\Enums\GiftMode;
use Illuminate\Support\Carbon;

/**
 * One gift offer as it holds for one order: how its gifts go and the gifts the order can be given (`lines`, never empty:
 * those its server, plan or price cannot take are left out — Services\GiftPromises).
 */
final readonly class GiftDeal
{
    /** @param non-empty-list<GiftLine> $lines In the offer's order */
    public function __construct(
        public int $offerId,
        public string $name,
        public GiftMode $mode,
        public array $lines,
        /** The gift picked of a `choice` offer — the first of `lines` while nobody picked —; null for the other modes. */
        public ?int $picked = null,
        public bool $firstOnly = false,
        /** The offer has a cap: an unpaid order holds a use of it. */
        public bool $capped = false,
        public ?Carbon $endsAt = null,
    ) {}

    /**
     * The offer with these of its gifts alone.
     *
     * @param non-empty-list<GiftLine> $lines
     */
    public function only(array $lines): self
    {
        return new self($this->offerId, $this->name, $this->mode, $lines, $this->picked, $this->firstOnly, $this->capped, $this->endsAt);
    }

    /** The offer with the gift `$itemId` of it picked (a `choice` offer's). */
    public function picking(int $itemId): self
    {
        return new self($this->offerId, $this->name, $this->mode, $this->lines, $itemId, $this->firstOnly, $this->capped, $this->endsAt);
    }

    /**
     * The gifts known to be the order's: every one of an `all` offer, the picked one of a `choice` — none of a lucky box,
     * which is drawn at the delivery.
     *
     * @return list<GiftLine>
     */
    public function certain(): array
    {
        return match ($this->mode) {
            GiftMode::All => $this->lines,
            GiftMode::Choice => array_values(array_filter($this->lines, fn(GiftLine $line): bool => $line->itemId === $this->picked)),
            GiftMode::Random => [],
        };
    }
}

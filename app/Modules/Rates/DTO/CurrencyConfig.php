<?php

declare(strict_types=1);

namespace App\Modules\Rates\DTO;

use App\Modules\Rates\Drivers\ManualSource;
use App\Modules\Rates\Enums\RateSide;

/**
 * How the owner has one currency's rate made («نرخ ارز»): switched on or not; its sources in the order they are asked
 * (a fallback after the first) — or the manual rate alone —; the symbol a source reads it by where the owner names
 * another than the source's own (by source key); the side of the price read; the markup in percent (below zero takes
 * off; not on a manual rate); and the manual rate, Toman per unit.
 */
final class CurrencyConfig
{
    /**
     * @param list<string> $sources
     * @param array<string, string> $symbols
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly array $sources,
        public readonly array $symbols,
        public readonly RateSide $side,
        public readonly string $markup,
        public readonly ?string $manualRate,
    ) {}

    /** Its rate is the owner's own number. */
    public function isManual(): bool
    {
        return $this->sources === [ManualSource::KEY];
    }

    /** @return array{enabled: bool, sources: list<string>, symbols: array<string, string>, side: string, markup: string, manual_rate: string|null} */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'sources' => $this->sources,
            'symbols' => $this->symbols,
            'side' => $this->side->value,
            'markup' => $this->markup,
            'manual_rate' => $this->manualRate,
        ];
    }
}

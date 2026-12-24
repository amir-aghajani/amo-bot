<?php

declare(strict_types=1);

namespace App\Modules\Rates\DTO;

use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateStatus;

/**
 * Where a currency's rate stands now (Services\ExchangeRates::state()): its status and, when it is not plainly fresh,
 * why in the owner's words (`reason`); its live rate (the last good read, before the markup), its pricing rate (what its
 * prices come to Toman at, the markup in it; the manual rate as it is), where and when the live rate was read, and when
 * it grows too old (`staleAt`; null: never — Toman, a manual rate, no rate); a rate held or waiting for the owner, and
 * why the last run read nothing new.
 */
final class RateState
{
    public function __construct(
        public readonly Currency $currency,
        public readonly RateStatus $status,
        public readonly ?string $reason,
        public readonly ?string $liveRate = null,
        public readonly ?string $pricingRate = null,
        public readonly ?string $source = null,
        public readonly ?\DateTimeImmutable $fetchedAt = null,
        public readonly ?\DateTimeImmutable $sourceTime = null,
        public readonly ?\DateTimeImmutable $staleAt = null,
        public readonly ?string $heldRate = null,
        public readonly ?string $heldSource = null,
        public readonly ?\DateTimeImmutable $heldAt = null,
        public readonly ?string $lastError = null,
    ) {}

    /** Prices in the currency may be turned into Toman, and payments asked in it. */
    public function usable(): bool
    {
        return $this->status->usable();
    }
}

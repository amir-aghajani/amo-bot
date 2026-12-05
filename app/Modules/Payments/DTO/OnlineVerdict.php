<?php

declare(strict_types=1);

namespace App\Modules\Payments\DTO;

use App\Modules\Payments\Enums\OnlineState;

/**
 * An online gateway's word on a payment: paid (with its own reference, if any), waiting, or closed. Waiting with money
 * in (`moneyIn`): some of it came, or a receipt is in review at the gateway — the shop never gives up on it by itself.
 * Paid with more on it (`besides`): what the gateway has beside what paid it — another of its payments on the same
 * invoice paid, to hold or with money in (NOWPayments) —, which settling it leaves out: the report group's to look at.
 */
final class OnlineVerdict
{
    private function __construct(
        public readonly OnlineState $state,
        public readonly ?string $reference = null,
        public readonly bool $moneyIn = false,
        public readonly ?string $besides = null,
    ) {}

    public static function paid(?string $reference = null, ?string $besides = null): self
    {
        return new self(OnlineState::Paid, $reference, besides: $besides);
    }

    public static function waiting(bool $moneyIn = false): self
    {
        return new self(OnlineState::Waiting, moneyIn: $moneyIn);
    }

    public static function closed(): self
    {
        return new self(OnlineState::Closed);
    }
}

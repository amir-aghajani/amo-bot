<?php

declare(strict_types=1);

namespace App\Modules\Payments\DTO;

use App\Modules\Payments\Enums\OnlineState;

/**
 * An online gateway's word on a payment: paid (with its own reference, if any), waiting, or closed. Waiting with money
 * in (`moneyIn`): some of it came, or a receipt is in review at the gateway — the shop never gives up on it by itself.
 * With it, `short`: made straight on a blockchain, all that came for the payment is final and less than it asked, the
 * network read up to now — its customer is told so (Services\OnlinePayments::cameShort()), never that it is on its way.
 * Paid with more on it (`besides`): what the gateway has beside what paid it — another of its payments on the same
 * invoice paid, to hold or with money in (NOWPayments) —, which settling it leaves out: the report group's to look at.
 * Waiting or closed `unasked`: the gateway was not asked at all — the shop had nothing to ask it with (a payment no
 * customer's return named anything on, Contracts\NamingReturn) —, never the gateway's word that nothing was paid.
 */
final class OnlineVerdict
{
    private function __construct(
        public readonly OnlineState $state,
        public readonly ?string $reference = null,
        public readonly bool $moneyIn = false,
        public readonly ?string $besides = null,
        public readonly bool $unasked = false,
        public readonly bool $short = false,
    ) {}

    public static function paid(?string $reference = null, ?string $besides = null): self
    {
        return new self(OnlineState::Paid, $reference, besides: $besides);
    }

    public static function waiting(bool $moneyIn = false, bool $unasked = false, bool $short = false): self
    {
        return new self(OnlineState::Waiting, moneyIn: $moneyIn, unasked: $unasked, short: $short);
    }

    public static function closed(bool $unasked = false): self
    {
        return new self(OnlineState::Closed, unasked: $unasked);
    }
}

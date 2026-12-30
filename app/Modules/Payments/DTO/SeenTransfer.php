<?php

declare(strict_types=1);

namespace App\Modules\Payments\DTO;

use App\Modules\Rates\Enums\Currency;

/**
 * The transfer a payment made straight on a blockchain is held for (Exceptions\GatewayUnavailableException's `seen`), for
 * the report's own words — the exception's detail is the log's —: the coin, the amount that came, written as the network
 * counts it, when, and the transaction's id — and the first payment the same transfer held, when that is another
 * (`heldFirst`, its number: of any shop whose wallet it is): it is to be given once. And in whole Toman: `worthNow`, what
 * came at the shop's rate now — null while it has none to go by: the coin's is not usable, or a lower one is held back for
 * the owner's word (Rates\Services\ExchangeRates::trustedRate()) —, and, of one held since it was sent after its payment's
 * time and is worth less by now (Enums\UnverifiedHold::CameLate) alone, `worthThen`, the payment's own sum as it was opened.
 */
final class SeenTransfer
{
    /**
     * @param numeric-string $amount
     * @param numeric-string|null $worthThen
     * @param numeric-string|null $worthNow
     */
    public function __construct(
        public readonly Currency $coin,
        public readonly string $amount,
        public readonly \DateTimeImmutable $at,
        public readonly string $transaction,
        public readonly ?int $heldFirst = null,
        public readonly ?string $worthThen = null,
        public readonly ?string $worthNow = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\DTO;

use App\Modules\Rates\Enums\Currency;

/**
 * Where a payment made straight on a blockchain goes (Drivers\Chain): the coin and the network it is sent on, as the
 * customer reads them, the shop's address there, the exact amount of the coin — written as it is sent, every decimal of
 * it: the amount is how the shop tells the transfer apart —, the comment the transfer must carry where the network has
 * one (`memo`: TON's; null for none) and, where wallets take one, a link that opens a wallet with all of it filled in
 * (`uri`; null for none). The QR code a screen draws holds the plain address, which every wallet's scanner reads, never
 * that link.
 */
final class CoinTransfer
{
    /**
     * @param numeric-string $amount
     */
    public function __construct(
        public readonly Currency $coin,
        public readonly string $network,
        public readonly string $address,
        public readonly string $amount,
        public readonly ?string $memo = null,
        public readonly ?string $uri = null,
    ) {}
}

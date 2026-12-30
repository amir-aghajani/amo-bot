<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

use App\Modules\Rates\Enums\Currency;

/**
 * A coin at the shop owner's address on a network: what a Network reads. `address` is in the network's one form
 * (Network::address()); `account` is where the network keeps the coin's transfers to it (Network::account()): the address
 * itself, but where a coin is held in an account of its own (USDT on TON).
 */
final class Wallet
{
    public function __construct(
        public readonly Currency $coin,
        public readonly string $address,
        public readonly string $account,
    ) {}
}

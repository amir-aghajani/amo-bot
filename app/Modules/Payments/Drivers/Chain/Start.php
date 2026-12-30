<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

/**
 * Where a network is now (Network::start()): its own clock (`at`, a Unix time), which a payment's transfers are dated by
 * whatever the shop server's says, and the cursor a wallet watched from now on is read from — every transfer made after
 * this moment is past it.
 */
final class Start
{
    public function __construct(
        public readonly int $at,
        public readonly string $cursor,
    ) {}
}

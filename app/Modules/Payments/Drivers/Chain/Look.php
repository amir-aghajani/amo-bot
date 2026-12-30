<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

/**
 * One transaction as the network's authoritative source tells it (Network::find()): where it stands, and every sum of the
 * wallet's coin it moved to the wallet — none for one that paid somebody else, or in another coin.
 */
final class Look
{
    /** @param list<Transfer> $transfers Of a pending or final transaction; none otherwise */
    public function __construct(
        public readonly LookState $state,
        public readonly array $transfers = [],
    ) {}
}

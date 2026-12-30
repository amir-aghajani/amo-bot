<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

/**
 * The time one read of a wallet has (Network::read()), by a clock nobody sets: well under what its reader holds the wallet
 * for (WalletReader), since a read that outlives the hold is thrown away. A network looks at it between its calls.
 */
final class ReadTime
{
    /** @param int $until Of hrtime(), in nanoseconds */
    private function __construct(private readonly int $until) {}

    public static function of(int $seconds): self
    {
        return new self(hrtime(true) + $seconds * 1_000_000_000);
    }

    /** @phpstan-impure time goes by */
    public function isOver(): bool
    {
        return hrtime(true) >= $this->until;
    }
}

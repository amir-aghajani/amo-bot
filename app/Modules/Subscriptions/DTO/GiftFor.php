<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\DTO;

use App\Modules\Orders\Models\Order;
use App\Modules\Subscriptions\Models\Subscription;

/**
 * What days or traffic are a gift of — a spin of the wheel, a winner of the draw, a grant's part on a server —, so what
 * is sent for it is kept by that name (Services\KeptGifts) and written down as given with it: `$given` runs in the
 * transaction that records the panel's answer, database work alone, and may run again after a deadlock.
 */
final readonly class GiftFor
{
    public const SPIN = 'spin';
    public const WINNER = 'winner';
    public const GRANT = 'grant';

    /**
     * @param self::* $kind
     * @param int $id The spin's, the winner's or the part's
     * @param \Closure(?Subscription, ?Order): void $given
     * @param array<string, int|string> $besides Kept with it, for whoever settles it later
     */
    public function __construct(
        public string $kind,
        public int $id,
        public \Closure $given,
        public array $besides = [],
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Modules\Rewards\DTO;

use App\Modules\Rewards\Models\OrderGift;

/** What a refund took back of its order's gifts (Services\GiftRefunds): wallet credit as one sum, the others each. */
final readonly class GiftsTakenBack
{
    /**
     * @param numeric-string $money The wallet credit they had given: the refund gave that much less
     * @param list<OrderGift> $others The free services deleted and the unused codes switched off
     */
    public function __construct(
        public string $money = '0.00',
        public array $others = [],
    ) {}
}

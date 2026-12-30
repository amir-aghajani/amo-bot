<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/**
 * A driver in a foreign currency (GatewayDriver::currency()) whose method may carry a rate of its own — Toman per unit —
 * that its payments are converted at instead of the shop's pricing rate («نرخ ارز»): one the owner keeps up with the
 * market (NOWPayments' `usd_rate`, from before the shop had rates), or one worked out of another currency's (Telegram
 * Stars: the dollar's rate by what a Star is worth in dollars). Asked of the method's settings, its secrets left out.
 */
interface OwnRate
{
    /**
     * The method's own rate, Toman per unit as decimal text; null when it has none (the shop's pricing rate is used).
     *
     * @param array<string, mixed> $settings Its form's values by field name, its secrets left out
     * @return numeric-string|null
     */
    public function ownRate(array $settings): ?string;
}

<?php

declare(strict_types=1);

namespace App\Modules\Discounts\Models\Concerns;

use App\Modules\Orders\Enums\OrderType;

/**
 * What a discount code or a sale applies to, and when: the kinds of order it names (`order_types`, null = every kind a
 * customer buys for themselves), and the plans and the window of PlanScope.
 */
trait DiscountScope
{
    use PlanScope;

    /** Whether it applies to an order of `$kind`. */
    public function takesKind(OrderType $kind): bool
    {
        return $this->order_types === null ? $kind->forThemselves() : in_array($kind->value, $this->order_types, true);
    }
}

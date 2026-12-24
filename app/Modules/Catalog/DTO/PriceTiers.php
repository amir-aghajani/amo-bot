<?php

declare(strict_types=1);

namespace App\Modules\Catalog\DTO;

/**
 * A price by tiers («قیمت‌گذاری پلکانی», the custom builder's for each GB and each day): each tier from a quantity on, at
 * its price per unit, in the builder's «ارز قیمت». A quantity is priced whole at the rate of the tier it
 * falls into — 60 GB with tiers from 1 at 3,000 and from 50 at 2,500 costs 60 × 2,500 (Services\CustomServices::quote()).
 */
final readonly class PriceTiers
{
    /**
     * @param list<array{from: int, price: string}> $tiers The smallest `from` first, each once; prices in the builder's
     *                                                     currency (Services\CustomServiceSettings::currency())
     */
    public function __construct(public array $tiers) {}

    /** Whether it prices anything. */
    public function sells(): bool
    {
        return $this->tiers !== [];
    }

    /** The price of one unit at `$quantity`: its tier's; null below the first tier. */
    public function unitPrice(int $quantity): ?string
    {
        $price = null;
        foreach ($this->tiers as $tier) {
            if ($quantity < $tier['from']) {
                break;
            }
            $price = $tier['price'];
        }

        return $price;
    }
}

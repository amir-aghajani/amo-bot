<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Forms;

use App\Support\Money;
use App\Support\Persian;

/**
 * A price by tiers (DTO\PriceTiers) as a list of {from, price}: each `from` a whole number from 1 to `$max`, each price
 * per unit above zero in the list's currency (ListedPrices). At most MOST tiers.
 *
 * @extends ListedPrices<array{from: int, price: string}>
 */
final class TierPrices extends ListedPrices
{
    /** How many tiers a price list holds at most. */
    public const MOST = 10;

    /** @param \Closure(array<string, mixed>): ListCurrency $currency How a save reads its prices: its list's currency */
    public function __construct(string $name, string $key, string $label, int $max, string $unit, int $priceMax, \Closure $currency)
    {
        parent::__construct($name, $key, $label, $max, $unit, $priceMax, 'from', self::MOST, $currency);
    }

    protected function notAList(): string
    {
        return sprintf('%s باید فهرستی از «از» و «قیمت» باشد.', $this->label);
    }

    protected function amountOutside(): string
    {
        return sprintf('شروع هر پله %s باید بین 1 تا %d %s باشد.', $this->label, $this->max, $this->unit);
    }

    protected function twice(int $amount): string
    {
        return sprintf('پله‌ای از %s دو بار آمده است.', $this->words($amount));
    }

    protected function priceOutside(int $amount): string
    {
        $currency = $this->readIn();

        return $currency->isBase()
            ? sprintf('قیمت پله از %s باید بین %s تا %s باشد.', $this->words($amount), Money::format(1), Money::format($this->priceMax))
            : sprintf('قیمت پله از %s باید مبلغی بیشتر از صفر به %s باشد، با حداکثر %s رقم اعشار.', $this->words($amount), $currency->title(), Persian::digits($currency->scale()));
    }

    protected function tooMany(): string
    {
        return sprintf('%s حداکثر %d پله می‌تواند داشته باشد.', $this->label, self::MOST);
    }
}

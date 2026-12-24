<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Forms;

use App\Core\Forms\Fields\FieldRefused;
use App\Core\Forms\Fields\PricedRows;
use App\Modules\Catalog\Support\Amounts;
use App\Modules\Rates\Enums\Currency;

/**
 * Amounts each at a price (PricedRows) in their list's own currency: whole Toman, or at most another currency's decimals.
 * The builder's tiers and an extra's buttons are two of them.
 *
 * @template TRow of array<string, int|string|null>
 * @extends PricedRows<TRow>
 */
abstract class ListedPrices extends PricedRows
{
    /** The currency the save being read takes prices in; null outside a read (a kept list reads as it was kept). */
    private ?Currency $reading = null;

    /** @param \Closure(array<string, mixed>): ListCurrency $currency How a save reads its prices: its list's currency */
    public function __construct(string $name, string $key, string $label, int $max, string $unit, int $priceMax, string $amountKey, int $most, private readonly \Closure $currency)
    {
        parent::__construct($name, $key, $label, $max, $unit, $priceMax, $amountKey, $most);
    }

    /**
     * The rows read in the list's currency — none of them as it was kept while that currency changes, none past the most
     * Toman at the rate now (ListCurrency).
     */
    public function read(array $input, mixed $kept): array
    {
        $reading = ($this->currency)($input);
        $before = array_column($reading->changed() ? $this->cast($kept) : [], 'price', $this->amountKey);
        $this->reading = $reading->currency;
        try {
            $rows = parent::read($input, $kept);
        } finally {
            $this->reading = null;
        }
        foreach ($rows as $row) {
            [$amount, $price] = [(int) $row[$this->amountKey], $row['price']];
            if ($price === null) {
                continue;
            }
            $what = sprintf('قیمت %s', $this->words($amount));
            if ($reading->sameAsBefore((string) $price, $before[$amount] ?? null)) {
                throw new FieldRefused($reading->refusal($what));
            }
            $past = $reading->pastMost((string) $price, $this->priceMax, $what);
            if ($past !== null) {
                throw new FieldRefused($past);
            }
        }

        return $rows;
    }

    protected function price(mixed $sent): ?string
    {
        return match (true) {
            $this->reading === null => Amounts::kept($sent),
            $this->reading->isBase() => parent::price($sent),
            default => Amounts::typed($sent, $this->reading),
        };
    }

    /** The currency a refused price was read in. */
    protected function readIn(): Currency
    {
        return $this->reading ?? Currency::IRT;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Forms;

use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\FieldRefused;
use App\Core\Forms\FieldType;
use App\Modules\Catalog\Forms\ListCurrency;
use App\Modules\Catalog\Support\Amounts;
use App\Support\Input;
use App\Support\Money;
use App\Support\Persian;

/**
 * The price of one unit of an extra (a GB of traffic, a day of time), or none: blank sells only the amounts with their
 * own price, and nothing typed. In its list's currency (`$currency`: the shop's «ارز قیمت», a plan's own): whole Toman
 * as an admin types it (Input::optionalAmountOf()), from 1 to `$max` — free extras are support's extension, not a sale
 * —; another currency above zero at most its decimals (Amounts::typed()), no more than `$max` Toman at the rate now.
 * Refused as it was kept while the list's currency changes (ListCurrency::sameAsBefore()).
 *
 * @extends Field<string|null>
 */
final class UnitPrice extends Field
{
    /** @param \Closure(array<string, mixed>): ListCurrency $currency How a save reads it: its list's currency */
    public function __construct(
        string $name,
        string $key,
        /** What the refusals call it. */
        public readonly string $label,
        private readonly int $max,
        private readonly \Closure $currency,
    ) {
        parent::__construct($name, $key, null);
    }

    public function type(): FieldType
    {
        return FieldType::Amount;
    }

    public function read(array $input, mixed $kept): ?string
    {
        $sent = $input[$this->name] ?? null;
        if ($sent === null || (is_string($sent) && trim($sent) === '')) {
            return null;
        }
        $reading = ($this->currency)($input);
        $currency = $reading->currency;
        $price = $currency->isBase() ? Input::optionalAmountOf($sent, 1, $this->max) : Amounts::typed($sent, $currency);
        if ($price === false || $price === null) {
            throw new FieldRefused($currency->isBase()
                ? sprintf('%s باید بین %s تا %s باشد، یا خالی بماند.', $this->label, Money::format(1), Money::format($this->max))
                : sprintf('%s باید مبلغی بیشتر از صفر به %s باشد، با حداکثر %s رقم اعشار، یا خالی بماند.', $this->label, $currency->title(), Persian::digits($currency->scale())));
        }
        if ($reading->sameAsBefore($price, $kept)) {
            throw new FieldRefused($reading->refusal($this->label));
        }
        $past = $reading->pastMost($price, $this->max, $this->label);
        if ($past !== null) {
            throw new FieldRefused($past);
        }

        return $price;
    }

    public function cast(mixed $kept): ?string
    {
        return Amounts::kept($kept);
    }

    protected function bounds(): array
    {
        return [1, $this->max];
    }
}

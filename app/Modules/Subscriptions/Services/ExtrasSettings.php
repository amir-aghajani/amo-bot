<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\Number;
use App\Core\Forms\Fields\Toggle;
use App\Core\Forms\Form;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Forms\CurrencyChoice;
use App\Modules\Catalog\Forms\ListCurrency;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\SellingCurrencies;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Settings\DeclaresSettings;
use App\Modules\Settings\Services\Settings;
use App\Modules\Subscriptions\DTO\ExtraOffer;
use App\Modules\Subscriptions\DTO\ExtraPrices;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Forms\ExtraOptions;
use App\Modules\Subscriptions\Forms\UnitPrice;
use App\Support\Persian;

/**
 * «حجم، زمان و کاربر اضافه» settings (the `extras` group of each shop's bot settings): the switch — off by default,
 * and off nothing is sold whatever a plan says — and the shop's price list, which a plan may replace with its own
 * (`plans.extras`, PlanService). A price list has the same fields wherever it is kept: per kind the unit price (blank
 * for none), the amounts offered as buttons (each at its own price or the unit price), and the least and most a
 * customer may type. A device's prices are for 30 days (DTO\ExtraOffer::PERIOD_DAYS), prorated when sold.
 *
 * The shop's list is written in its «ارز قیمت» (`extras_currency`, Toman at first), a plan's own in the plan's currency;
 * either sells in Toman at that currency's pricing rate — a unit's price, and an amount's own, to whole Toman: never the
 * owner's step, so a unit's Toman times an amount is what it costs (prices(), planPrices(): DTO\ExtraOffer converts) —,
 * and nothing of it sells while the rate is not usable (CustomerExtras). A save reads the prices in the currency it
 * leaves: a change to a currency not usable now is refused (Catalog\Forms\CurrencyChoice), so is a change that sends a
 * price as it was written in the old one, and a price past PRICE_MAX Toman at the rate now (Catalog\Forms\ListCurrency).
 */
final class ExtrasSettings implements DeclaresSettings
{
    /** The most devices one extra may bring; its GB and days are a sale's by the unit (Catalog\DTO\Package::MAX_GB, MAX_DAYS), its prices too (PRICE_MAX). */
    public const MAX_DEVICES = 20;

    /** Prefixes of the shop's price list fields: the bot settings screen is one flat map of every group's fields. */
    private const NAMES = 'extra_';
    private const KEYS = 'extras.';

    private readonly Toggle $enabled;

    private readonly CurrencyChoice $currency;

    public function __construct(
        private readonly Settings $settings,
        private readonly SellingCurrencies $selling,
    ) {
        $this->enabled = new Toggle('extras_enabled', 'extras.enabled', default: false);
        $this->currency = new CurrencyChoice('extras_currency', 'extras.currency', $selling->reason(...));
    }

    public function groups(): array
    {
        $currency = fn(array $input): ListCurrency => $this->selling->list($this->currency->sent($input, $this->currency()), $this->currency());

        return [new Form('extras', [$this->enabled, ...self::priceForm(self::NAMES, self::KEYS, $currency)->fields, $this->currency])];
    }

    /** «ارز قیمت» of the shop's list: what its prices are written in. */
    public function currency(): Currency
    {
        return Currency::from($this->settings->read($this->currency));
    }

    /** Whether the shop sells extras at all, at its prices or a plan's own. */
    public function enabled(): bool
    {
        return $this->settings->read($this->enabled);
    }

    /**
     * The shop's price list, in its currency (currency()), sold in Toman at that currency's pricing rate — while it is
     * usable: ask SellingCurrencies before selling from it.
     */
    public function prices(): ExtraPrices
    {
        return $this->pricesOf(self::NAMES, self::KEYS, fn(Field $field): mixed => $this->settings->get($field->key), $this->currency());
    }

    /**
     * A plan's own price list, in the plan's currency, sold as prices() is; null when the plan sells at the shop's.
     */
    public function planPrices(Plan $plan): ?ExtraPrices
    {
        $own = $plan->extras;

        return $own === null ? null : $this->pricesOf('', '', static fn(Field $field): mixed => $own[$field->key] ?? null, $plan->currency());
    }

    /**
     * The list a service of `$plan` buys its extras from: the plan's own, else the shop's (`$shop`, read once for a
     * page of services).
     */
    public function listFor(?Plan $plan, ?ExtraPrices &$shop = null): ExtraPrices
    {
        return ($plan === null ? null : $this->planPrices($plan)) ?? $shop ??= $this->prices();
    }

    /**
     * The form of a plan's own price list, its prices read as `$currency` says (the plan's currency, the one it had, what
     * they come to in Toman; a currency alone: as written, no Toman asked): the bare field names, kept under the same
     * keys in `plans.extras`.
     */
    public static function planForm(Currency|ListCurrency $currency = Currency::IRT): Form
    {
        $reading = $currency instanceof ListCurrency ? $currency : ListCurrency::of($currency);

        return self::priceForm('', '', static fn(): ListCurrency => $reading);
    }

    /**
     * The fields of a price list, every name and key after its prefix, its prices read in the currency `$currency` says
     * a save leaves.
     *
     * @param \Closure(array<string, mixed>): ListCurrency $currency
     */
    private static function priceForm(string $names, string $keys, \Closure $currency): Form
    {
        return new Form('extra_prices', array_merge(...array_map(static fn(ExtraKind $kind): array => array_values(self::fields($kind, $names, $keys, $currency)), ExtraKind::cases())));
    }

    /**
     * A price list read from where it is kept, its prices in `$currency` — sold in whole Toman at its pricing rate
     * (SellingCurrencies::wholeToman(), a refusal while it is not usable).
     *
     * @param \Closure(Field<mixed>): mixed $kept What is kept under a field's key (null: nothing)
     */
    private function pricesOf(string $names, string $keys, \Closure $kept, Currency $currency): ExtraPrices
    {
        $toman = $currency->isBase() ? null : fn(string $amount): string => $this->selling->wholeToman($amount, $currency);
        $offer = static function (ExtraKind $kind) use ($names, $keys, $kept, $currency, $toman): ExtraOffer {
            ['price' => $price, 'options' => $options, 'min' => $min, 'max' => $max] = self::fields($kind, $names, $keys, static fn(): ListCurrency => ListCurrency::of($currency));
            $offered = [];
            foreach ($options->cast($kept($options)) as $option) {
                $offered[$option['quantity']] = $option['price'];
            }

            return new ExtraOffer($price->cast($kept($price)), $offered, $min->cast($kept($min)), $max->cast($kept($max)), null, $currency, $toman);
        };

        return new ExtraPrices($offer(ExtraKind::Traffic), $offer(ExtraKind::Time), $offer(ExtraKind::Devices), $currency);
    }

    /**
     * One kind's fields of a price list: the price of a unit, the amounts offered, and the least and the most typed — the
     * prices read in the currency `$currency` says a save leaves.
     *
     * @param \Closure(array<string, mixed>): ListCurrency $currency
     * @return array{price: UnitPrice, options: ExtraOptions, min: Number, max: Number}
     */
    private static function fields(ExtraKind $kind, string $names, string $keys, \Closure $currency): array
    {
        $name = static fn(string $field): string => "{$names}{$kind->value}_{$field}";
        $key = static fn(string $field): string => "{$keys}{$kind->value}_{$field}";
        [$priceLabel, $optionsLabel, $minLabel, $maxLabel, $most, $defaultMax] = match ($kind) {
            ExtraKind::Traffic => ['قیمت هر گیگابایت', 'حجم‌های پیشنهادی', 'کمترین حجم دلخواه', 'بیشترین حجم دلخواه', Package::MAX_GB, 100],
            ExtraKind::Time => ['قیمت هر روز', 'زمان‌های پیشنهادی', 'کمترین زمان دلخواه', 'بیشترین زمان دلخواه', Package::MAX_DAYS, 30],
            ExtraKind::Devices => ['قیمت هر کاربر برای ' . Persian::number(ExtraOffer::PERIOD_DAYS) . ' روز', 'تعدادهای پیشنهادی', 'کمترین تعداد دلخواه', 'بیشترین تعداد دلخواه', self::MAX_DEVICES, 5],
        };
        $price = new UnitPrice($name('price'), $key('price'), $priceLabel, Package::PRICE_MAX, $currency);
        $least = new Number($name('min'), $key('min'), default: 1, label: $minLabel, min: 1, max: $most, unit: $kind->unit());

        return [
            'price' => $price,
            'options' => new ExtraOptions($name('options'), $key('options'), $optionsLabel, $most, $kind->unit(), $price, Package::PRICE_MAX, $currency),
            'min' => $least,
            'max' => new Number($name('max'), $key('max'), default: $defaultMax, label: $maxLabel, min: 1, max: $most, unit: $kind->unit(), atLeast: $least),
        ];
    }
}

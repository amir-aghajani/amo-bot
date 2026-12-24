<?php

declare(strict_types=1);

namespace App\Modules\Settings\Services;

use App\Core\Forms\Fields\Choice;
use App\Core\Forms\Fields\Number;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\Form;
use App\Modules\Settings\DeclaresSettings;
use App\Support\Prices\PriceCurrency;
use App\Support\Prices\PriceStyle;
use App\Support\Prices\PriceSurface;

/**
 * «نمایش قیمت» (the `prices` group, each shop its own): how customers read prices — two styles, a custom one («نمایش
 * سفارشی»: Toman with three zeros dropped, «هزار تومان», by default) and the main one («نمایش اصلی»: full Toman, as
 * Money::format() shows it) —, and which of them each place shows (PriceSurface; the main one everywhere by default, so
 * nothing changes until the admin chooses). Admins always read full Toman. The rest of the code asks PriceDisplay.
 */
final class PriceSettings implements DeclaresSettings
{
    /** The style a place shows. */
    public const MAIN = 'main';
    public const CUSTOM = 'custom';

    private readonly Choice $customCurrency;
    private readonly Number $customZeros;
    private readonly Text $customUnit;
    /** @var array<string, Choice> Each place's choice of style, by PriceSurface value */
    private readonly array $surfaces;
    private readonly Choice $mainCurrency;
    private readonly Number $mainZeros;
    private readonly Text $mainUnit;

    public function __construct(private readonly Settings $settings)
    {
        // The panel and the bot word these fields themselves (their «نمایش قیمت» screens): no FieldSpec here.
        $currencies = array_map(static fn(PriceCurrency $currency): string => $currency->value, PriceCurrency::cases());
        $this->customCurrency = new Choice('price_custom_currency', 'prices.custom_currency', PriceCurrency::Toman->value, $currencies, 'واحد پول نمایش سفارشی باید «تومان» یا «ریال» باشد.');
        $this->customZeros = new Number('price_custom_zeros', 'prices.custom_zeros', default: 3, label: 'صفرهای حذف‌شده (نمایش سفارشی)', min: 0, max: PriceStyle::ZEROS_MAX);
        $this->customUnit = new Text('price_custom_unit', 'prices.custom_unit', default: 'هزار تومان', label: 'واحد نمایشی (نمایش سفارشی)', max: PriceStyle::UNIT_MAX);

        $surfaces = [];
        foreach (PriceSurface::cases() as $surface) {
            $surfaces[$surface->value] = new Choice("price_{$surface->value}", "prices.{$surface->value}", self::MAIN, [self::MAIN, self::CUSTOM], "نمایش قیمت «{$surface->label()}» باید «اصلی» یا «سفارشی» باشد.");
        }
        $this->surfaces = $surfaces;

        $this->mainCurrency = new Choice('price_main_currency', 'prices.main_currency', PriceCurrency::Toman->value, $currencies, 'واحد پول نمایش اصلی باید «تومان» یا «ریال» باشد.');
        $this->mainZeros = new Number('price_main_zeros', 'prices.main_zeros', default: 0, label: 'صفرهای حذف‌شده (نمایش اصلی)', min: 0, max: PriceStyle::ZEROS_MAX);
        $this->mainUnit = new Text('price_main_unit', 'prices.main_unit', default: 'تومان', label: 'واحد نمایشی (نمایش اصلی)', max: PriceStyle::UNIT_MAX);
    }

    public function groups(): array
    {
        return [new Form('prices', [$this->customCurrency, $this->customZeros, $this->customUnit, ...array_values($this->surfaces), $this->mainCurrency, $this->mainZeros, $this->mainUnit])];
    }

    /** «نمایش اصلی»: full Toman («۸۸۰٬۰۰۰ تومان») until the admin changes it. */
    public function main(): PriceStyle
    {
        return $this->style($this->mainCurrency, $this->mainZeros, $this->mainUnit);
    }

    /** «نمایش سفارشی»: «۸۸۰ هزار تومان» until the admin changes it. */
    public function custom(): PriceStyle
    {
        return $this->style($this->customCurrency, $this->customZeros, $this->customUnit);
    }

    /** The style `$surface` shows. */
    public function styleOf(PriceSurface $surface): PriceStyle
    {
        return $this->settings->read($this->surfaces[$surface->value]) === self::CUSTOM ? $this->custom() : $this->main();
    }

    /**
     * A style as kept — or, when any part of it is one the form would not take now (a unit over 16 characters, a currency
     * unknown here), that style's defaults whole: zeros never stand under a unit they were not chosen for. So the parts
     * are judged as they are kept, not each read through its field, which would put its own default in one's place.
     */
    private function style(Choice $currency, Number $zeros, Text $unit): PriceStyle
    {
        $defaults = new PriceStyle(PriceCurrency::from($currency->default), $zeros->default, $unit->default);
        $kept = fn(Choice|Number|Text $field): mixed => $this->settings->get($field->key) ?? $field->default;

        return PriceStyle::fromArray(['currency' => $kept($currency), 'zeros' => $kept($zeros), 'unit' => $kept($unit)], $defaults);
    }
}

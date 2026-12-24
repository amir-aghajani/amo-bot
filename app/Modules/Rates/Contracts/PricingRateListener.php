<?php

declare(strict_types=1);

namespace App\Modules\Rates\Contracts;

use App\Modules\Rates\Enums\Currency;

/**
 * What prices in a currency come to in Toman, told to what keeps Toman prices (the `rates.listeners` of
 * bootstrap/container.php): every usable currency's pricing rate and the rounding step, after every run of the rates and
 * every change of the owner's — whether or not anything moved, so a listener is self-correcting: it skips a currency
 * only when both are what it last priced at, and a call it failed (or one it never got) is made good at the next run. A
 * currency switched off or not usable is never told. Called by Services\RateUpdater under its lock, after the change is
 * committed; one that throws is logged and the rest are still told.
 */
interface PricingRateListener
{
    /**
     * `$rate`: the pricing rate now, Toman per unit, the markup in it (as ExchangeRates::pricingRate() reads it);
     * `$roundingStep`: the step Toman prices in it are rounded up to (as Converter::toToman() rounds).
     */
    public function pricingRateChanged(Currency $currency, string $rate, int $roundingStep): void;
}

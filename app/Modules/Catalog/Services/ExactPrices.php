<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Core\Exceptions\ValidationException;
use App\Modules\Catalog\Enums\CustomQuantity;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Support\Amounts;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Services\ExtrasSettings;
use App\Support\Money;

/**
 * What a price comes to exactly in currencies other than Toman, before any discount — where it was written in them, so a
 * payment method in one of those currencies asks exactly that (Orders keep it as `orders.priced`), and any other
 * currency is the Toman at its pricing rate. By currency code, decimal text at each currency's scale; never Toman.
 *
 * - A plan (plan()): its own currency's price for the tier as written (`base_prices`) — while that currency is usable,
 *   its Toman coming from it —, and each of its fixed prices (`fixed_prices`) whatever its currency's rate — a fixed
 *   price is as written; whether a method in its currency is offered is Payments' business —, as written for the
 *   regular price, for a first-purchase or agent price taking the share that price's Toman is of the regular one,
 *   rounded up to the currency's scale.
 * - An extra (extra()): from the list its service buys from (the plan's own in its currency, else the shop's in
 *   `extras_currency`), by ExtraOffer's rule, while that currency is usable. Devices, prorated to what is left of a
 *   service's period, have none: the service is not asked here, and a payment converts their Toman.
 * - A service built («سرویس دلخواه», build()): its GB and days by the tiers in `custom_currency`, by CustomServices'
 *   rule, while that currency is usable.
 */
final class ExactPrices
{
    public function __construct(
        private readonly ExchangeRates $rates,
        private readonly ExtrasSettings $extras,
        private readonly CustomServices $custom,
    ) {}

    /**
     * The plan's exact prices for `$tier` (a gift's: none), by currency code.
     *
     * @return array<string, string>
     */
    public function plan(Plan $plan, OrderPricing $tier): array
    {
        $field = Plan::TIER_FIELDS[$tier->value] ?? null;
        $price = Money::normalize($plan->price);
        $toman = match ($tier) {
            OrderPricing::Regular => $price,
            OrderPricing::FirstPurchase => $plan->firstPurchasePrice(),
            OrderPricing::Agent => $plan->agentPrice(),
            OrderPricing::Gift => null,
        };
        if ($field === null || $toman === null) {
            return [];
        }

        $exact = [];
        $own = $plan->currency();
        $written = $plan->basePrices()[$field] ?? null;
        if ($written !== null && $this->rates->usable($own)) {
            $exact[$own->value] = $written;
        }
        foreach ($plan->fixedPrices() as $code => $amount) {
            $currency = Currency::from($code);
            if ($tier === OrderPricing::Regular) {
                $exact[$code] = $amount;
            } elseif (Money::isPositive($price)) {
                $exact[$code] = Amounts::shareOf($amount, $toman, $price, $currency);
            }
        }

        return Amounts::inOrder($exact);
    }

    /**
     * `$quantity` of extra `$kind` for a service of `$plan` (null: one without a plan, at the shop's list), by currency
     * code — none in Toman, for devices, or for an amount the list does not sell.
     *
     * @return array<string, string>
     */
    public function extra(ExtraKind $kind, int $quantity, ?Plan $plan): array
    {
        if ($kind === ExtraKind::Devices) {
            return [];
        }
        $list = $this->extras->listFor($plan);
        if ($list->currency->isBase() || !$this->rates->usable($list->currency)) {
            return [];
        }
        $exact = $list->of($kind)->exactOf($quantity);

        return $exact === null ? [] : [$list->currency->value => $exact];
    }

    /**
     * A service built of `$gb` GB for `$days` days, by currency code — none in Toman, or for an amount outside the
     * builder's bounds.
     *
     * @return array<string, string>
     */
    public function build(int $gb, int $days): array
    {
        $currency = $this->custom->currency();
        if ($currency->isBase() || !$this->rates->usable($currency)) {
            return [];
        }
        try {
            return [$currency->value => Amounts::add($this->custom->exact(CustomQuantity::Traffic, $gb), $this->custom->exact(CustomQuantity::Days, $days), $currency)];
        } catch (ValidationException) {
            return [];
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Rates\Support;

use App\Modules\Rates\Enums\Currency;
use App\Support\Input;
use App\Support\Money;

/**
 * Amounts between a currency and Toman at a rate (Toman per unit), with bcmath alone: a price written in a currency
 * comes to whole Toman rounded up to the owner's step (toToman()); Toman asked in a currency is rounded up to its
 * scale (fromToman()) — the shop is never paid less than its price. An amount the owner types in a currency is read by
 * amount(). Toman itself goes through as it is.
 */
final class Converter
{
    /** The places a rate is kept to: Toman per unit, eight decimals. */
    public const RATE_SCALE = 8;

    /** The most whole digits of a rate, ten trillion Toman per unit: more is no price of anything in the catalog. */
    public const RATE_DIGITS = 13;

    /**
     * `$amount` of `$currency` in Toman at `$rate`, rounded up to a multiple of `$step` Toman, as Money keeps it
     * ("1384000.00"); Toman itself is its amount as Money keeps it, neither rate nor step applied.
     *
     * @return numeric-string
     * @throws \InvalidArgumentException for a negative amount, a rate that is not positive, or a step below one
     */
    public static function toToman(string $amount, Currency $currency, string $rate, int $step): string
    {
        self::nonNegative($amount);
        if ($currency->isBase()) {
            return Money::normalize($amount);
        }
        self::positive($rate);
        if ($step < 1) {
            throw new \InvalidArgumentException("A Toman price is rounded to a step of at least one, not {$step}.");
        }

        $scale = Decimal::places($amount) + Decimal::places($rate);
        $exact = bcmul(Decimal::numeric($amount), Decimal::numeric($rate), $scale);
        $steps = bcdiv($exact, (string) $step, 0);
        if (bccomp(bcmul($steps, (string) $step, $scale), $exact, $scale) < 0) {
            $steps = bcadd($steps, '1', 0);
        }

        return Money::normalize(bcmul($steps, (string) $step, 0));
    }

    /**
     * `$toman` in `$currency` at `$rate`, rounded up to the currency's scale, every place written ("5.00",
     * "0.00010000"); Toman itself is whole Toman rounded up ("120001").
     *
     * @return numeric-string
     * @throws \InvalidArgumentException for a negative amount or a rate that is not positive
     */
    public static function fromToman(string $toman, Currency $currency, string $rate): string
    {
        self::nonNegative($toman);
        $rate = $currency->isBase() ? '1' : $rate;
        self::positive($rate);

        $scale = $currency->scale();
        $exactScale = $scale + Decimal::places($rate);
        $amount = bcdiv(Decimal::numeric($toman), Decimal::numeric($rate), $scale);
        if (bccomp(bcmul($amount, $rate, $exactScale), $toman, max($exactScale, Decimal::places($toman))) < 0) {
            $amount = bcadd($amount, $scale === 0 ? '1' : '0.' . str_repeat('0', $scale - 1) . '1', $scale);
        }

        return bcadd($amount, '0', $scale);
    }

    /**
     * An amount the owner typed in `$currency` — Persian digits and «٫» for the point too, thousands separated by
     * commas —, every place of its scale written ("5" in dollars is "5.00"); null when it is not above zero, has more
     * decimals than the currency's scale, or more whole digits than it takes (Currency::wholeDigits()). `$scale`: the
     * places it may have instead of the currency's (a plan's price per GB, Catalog's Amounts::perGbScale()).
     *
     * @return numeric-string|null
     */
    public static function amount(mixed $typed, Currency $currency, ?int $scale = null): ?string
    {
        $scale ??= $currency->scale();
        if (preg_match('/^(' . Input::WHOLE . ')(?:\.([0-9]+))?$/D', Input::numberOf($typed), $match) !== 1) {
            return null;
        }
        $whole = ltrim(str_replace([',', ' '], '', $match[1]), '0');
        $fraction = $match[2] ?? '';
        if (strlen($whole) > $currency->wholeDigits() || strlen(rtrim($fraction, '0')) > $scale) {
            return null;
        }
        $amount = bcadd(($whole === '' ? '0' : $whole) . ($fraction === '' ? '' : '.' . $fraction), '0', $scale);

        return bccomp($amount, '0', $scale) > 0 ? $amount : null;
    }

    private static function nonNegative(string $amount): void
    {
        if (!Money::isDecimal($amount)) {
            throw new \InvalidArgumentException("\"{$amount}\" is no amount: a decimal of zero or more.");
        }
    }

    private static function positive(string $rate): void
    {
        self::nonNegative($rate);
        if (bccomp($rate, '0', Decimal::places($rate)) <= 0) {
            throw new \InvalidArgumentException("A rate is above zero, not \"{$rate}\".");
        }
    }
}

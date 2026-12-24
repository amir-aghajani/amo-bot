<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Support;

use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Support\Converter;
use App\Modules\Rates\Support\Decimal;
use App\Support\Input;
use App\Support\Money;
use App\Support\Unit;

/**
 * Prices written in a currency (a plan's, an extras list's, the builder's tiers), with bcmath alone: read as the owner
 * types them, multiplied, shared and compared at the currency's scale. Toman goes the way Money has always taken it —
 * whole Toman typed, "120000.00" kept —, so a Toman price reads and works out exactly as before; another currency keeps
 * every place of its scale ("5.00" dollars, "0.00012000" bitcoin).
 */
final class Amounts
{
    /** A kept amount in any currency: up to twelve whole digits and eight decimals (Currency::scale() at most). */
    private const KEPT = '/^[0-9]{1,12}(?:\.[0-9]{1,8})?$/D';

    /**
     * The places a plan's price per GB («قیمت هر گیگابایت») may have in another currency than Toman, at least: a GB is
     * priced in small sums (0.025 dollars).
     */
    public const PER_GB_PLACES = 4;

    /**
     * An amount a form sends in `$currency`: Toman whole (Input::amountOf(), "120000.00" too) and kept as Money keeps it;
     * another currency at most its scale (Converter::amount()), every place written. Zero only while `$zero` (a free
     * plan); null for anything else.
     *
     * @return numeric-string|null
     */
    public static function typed(mixed $value, Currency $currency, bool $zero = false): ?string
    {
        if ($currency->isBase()) {
            $amount = Input::amountOf($value, Unit::Toman);

            return $amount === null || (!$zero && $amount < 1) ? null : Money::normalize($amount);
        }
        $amount = Converter::amount($value, $currency);
        if ($amount !== null) {
            return $amount;
        }

        return $zero && self::isNothing(Input::numberOf($value)) ? self::zero($currency) : null;
    }

    /** Whether `$text` is zero as a price writes it ("0", "0.00"): free. */
    public static function isNothing(string $text): bool
    {
        return preg_match('/^0+(?:\.0+)?$/D', $text) === 1;
    }

    /** The places a price per GB may have in `$currency`: its own, PER_GB_PLACES at least; none in Toman (whole Toman). */
    public static function perGbScale(Currency $currency): int
    {
        return $currency->isBase() ? 0 : max($currency->scale(), self::PER_GB_PLACES);
    }

    /**
     * A price per GB a form sends in `$currency`, above zero: as typed() reads a price — Toman whole —, but with up to
     * perGbScale() places in another currency, kept with the currency's own places at least and no zero past them
     * ("0.05", "0.025" dollars). Null for anything else.
     *
     * @return numeric-string|null
     */
    public static function typedPerGb(mixed $value, Currency $currency): ?string
    {
        if ($currency->isBase()) {
            return self::typed($value, $currency);
        }
        $amount = Converter::amount($value, $currency, self::perGbScale($currency));

        return $amount === null ? null : self::perGb($amount, $currency);
    }

    /**
     * `$amount` (at more places than a price per GB has: a percent taken off) rounded to the nearest of perGbScale(), a
     * half going away from zero, kept as typedPerGb() keeps one.
     *
     * @return numeric-string
     */
    public static function nearestPerGb(string $amount, Currency $currency): string
    {
        $nearest = self::rounded($amount, self::perGbScale($currency));

        return $currency->isBase() ? Money::normalize($nearest) : self::perGb($nearest, $currency);
    }

    /**
     * `$amount` (at perGbScale() places) with its zeros past the currency's own places dropped.
     *
     * @return numeric-string
     */
    private static function perGb(string $amount, Currency $currency): string
    {
        $scale = $currency->scale();
        $point = strpos($amount, '.');
        if ($point === false) {
            return self::canonical($amount, $currency);
        }
        $fraction = rtrim(substr($amount, $point + 1), '0');

        return bcadd($amount, '0', max($scale, strlen($fraction)));
    }

    /**
     * A price as kept (a settings value, a JSON column) while it reads as one — a decimal above zero, at most twelve
     * whole digits and eight decimals —, as it was kept, a whole number as Money keeps Toman ("120000.00"); null
     * otherwise. It was checked against its currency when it was saved.
     *
     * @return numeric-string|null
     */
    public static function kept(mixed $value): ?string
    {
        $text = is_int($value) ? (string) $value : (is_string($value) ? $value : '');
        if (preg_match(self::KEPT, $text) !== 1 || bccomp($text, '0', 8) <= 0) {
            return null;
        }

        return str_contains($text, '.') ? bcadd($text, '0', Decimal::places($text)) : Money::normalize($text);
    }

    /**
     * `$amount` of `$currency` as kept: every place of its scale written ("5" dollars is "5.00"); Toman as Money keeps it.
     *
     * @return numeric-string
     */
    public static function canonical(string $amount, Currency $currency): string
    {
        return $currency->isBase() ? Money::normalize($amount) : bcadd($amount, '0', $currency->scale());
    }

    /** @return numeric-string Nothing, in `$currency` as kept. */
    public static function zero(Currency $currency): string
    {
        return self::canonical('0', $currency);
    }

    /**
     * `$amount` of `$currency` `$times` over (a unit price times a quantity), at its scale.
     *
     * @return numeric-string
     */
    public static function times(string $amount, int $times, Currency $currency): string
    {
        return $currency->isBase() ? Money::times($amount, $times) : bcmul($amount, (string) $times, $currency->scale());
    }

    /**
     * `$a` and `$b` of `$currency` added, at its scale.
     *
     * @return numeric-string
     */
    public static function add(string $a, string $b, Currency $currency): string
    {
        return $currency->isBase() ? Money::add($a, $b) : bcadd($a, $b, $currency->scale());
    }

    /** -1, 0 or 1 like bccomp(), at `$currency`'s scale. */
    public static function compare(string $a, string $b, Currency $currency): int
    {
        return $currency->isBase() ? Money::compare($a, $b) : bccomp($a, $b, $currency->scale());
    }

    /**
     * `$part` / `$whole` of `$amount` of `$currency`, rounded up to its scale — a share is never less than it comes to:
     * Toman as Money::shareOf() takes it (whole Toman, up), for the days of a device's period; another currency for a
     * plan's special price taking the same share off a fixed price (`$part`, `$whole` decimals: two Toman prices).
     *
     * @return numeric-string
     * @throws \InvalidArgumentException for a whole that is not above zero
     */
    public static function shareOf(string $amount, string|int $part, string|int $whole, Currency $currency): string
    {
        [$part, $whole] = [(string) $part, (string) $whole];
        if (bccomp($whole, '0', 8) <= 0) {
            throw new \InvalidArgumentException("A share is of a whole above zero, not \"{$whole}\".");
        }
        if ($currency->isBase() && ctype_digit($part) && ctype_digit($whole)) {
            return Money::shareOf($amount, (int) $part, (int) $whole);
        }

        $scale = $currency->scale();
        $places = Decimal::places($amount) + Decimal::places($part);
        $scaled = bcmul($amount, $part, $places);
        $share = bcdiv($scaled, $whole, $scale);
        $exactly = max($places, $scale + Decimal::places($whole));
        if (bccomp(bcmul($share, $whole, $exactly), $scaled, $exactly) < 0) {
            $share = bcadd($share, $scale === 0 ? '1' : '0.' . str_repeat('0', $scale - 1) . '1', $scale);
        }

        return self::canonical($share, $currency);
    }

    /**
     * `$amount` (at more places than its scale: a percent taken off) rounded to the nearest of `$currency`'s scale, a half
     * going away from zero — as a change of several plans' prices rounds Toman to its step.
     *
     * @return numeric-string
     */
    public static function nearest(string $amount, Currency $currency): string
    {
        return self::canonical(self::rounded($amount, $currency->scale()), $currency);
    }

    /**
     * Amounts by currency code, in the catalog's order of currencies; Toman, and a code that is none of them, left out.
     *
     * @param array<string, string> $amounts
     * @return array<string, string>
     */
    public static function inOrder(array $amounts): array
    {
        $ordered = [];
        foreach (Currency::foreign() as $currency) {
            if (isset($amounts[$currency->value])) {
                $ordered[$currency->value] = $amounts[$currency->value];
            }
        }

        return $ordered;
    }

    /**
     * `$amount` to the nearest of `$scale` places, a half going away from zero.
     *
     * @return numeric-string
     */
    private static function rounded(string $amount, int $scale): string
    {
        $half = '0.' . str_repeat('0', $scale) . '5';

        return str_starts_with($amount, '-') ? bcsub($amount, $half, $scale) : bcadd($amount, $half, $scale);
    }
}

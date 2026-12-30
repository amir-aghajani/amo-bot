<?php

declare(strict_types=1);

namespace App\Modules\Rates\Support;

use App\Support\Money;

/**
 * Positive decimals as text, for rates: read strictly from what a source answered (of()), kept in one form — no
 * leading zero but one before the point, no trailing zero after it ("296112", "0.2695") — and compared and moved with
 * bcmath, never as floats.
 */
final class Decimal
{
    /** The longest number a source's answer is read as: digits past this are no price. */
    private const LONGEST = 40;

    /** A JSON number PHP wrote with an exponent ("1.0e-5"): its digits and the power of ten. */
    private const EXPONENT = '/^([0-9]+)(?:\.([0-9]+))?[eE]([+-]?[0-9]+)$/D';

    /**
     * A price as a source wrote it — digits with a point as text, or a JSON number — in the kept form; null for anything
     * else: "-", "", null, a boolean, zero, a sign, a separator, an exponent written as text, a number past LONGEST
     * characters, a float that is not finite.
     */
    public static function of(mixed $value): ?string
    {
        $text = match (true) {
            is_int($value) => (string) $value,
            is_float($value) && is_finite($value) => self::fromFloat($value),
            is_string($value) => $value,
            default => null,
        };
        if ($text === null || strlen($text) > self::LONGEST || !Money::isDecimal($text)) {
            return null;
        }
        $kept = self::canonical($text);

        return bccomp($kept, '0', self::places($kept)) > 0 ? $kept : null;
    }

    /**
     * Plain digits (Money::isDecimal()) in the kept form: "0296112.0000" is "296112", "0.50" is "0.5", "000" is "0".
     *
     * @return numeric-string
     */
    public static function canonical(string $decimal): string
    {
        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');
        $whole = ltrim($whole, '0');
        $fraction = rtrim($fraction, '0');
        $text = ($whole === '' ? '0' : $whole) . ($fraction === '' ? '' : '.' . $fraction);
        if (!is_numeric($text)) {
            throw new \InvalidArgumentException("\"{$decimal}\" is no decimal.");
        }

        return $text;
    }

    /** How many digits it has after its point. */
    public static function places(string $decimal): int
    {
        $point = strpos($decimal, '.');

        return $point === false ? 0 : strlen($decimal) - $point - 1;
    }

    /**
     * A non-negative decimal rounded to `$scale` places, a half up, in the kept form.
     *
     * @return numeric-string
     */
    public static function round(string $decimal, int $scale): string
    {
        self::numeric($decimal);
        if (self::places($decimal) <= $scale) {
            return self::canonical($decimal);
        }

        return self::canonical(bcadd($decimal, '0.' . str_repeat('0', $scale) . '5', $scale));
    }

    /**
     * How far `$value` is from `$base`, as a percent of `$base` (positive, six places): 101 from 100 is "1.000000".
     *
     * @return numeric-string
     */
    public static function percentApart(string $value, string $base): string
    {
        $scale = max(self::places($value), self::places($base));
        $difference = bcsub(self::numeric($value), self::numeric($base), $scale);
        $difference = ltrim($difference, '-');

        return bcdiv(bcmul(self::numeric($difference), '100', $scale), $base, 6);
    }

    /**
     * How the distance of `$value` from `$base` compares to `$percent` percent of `$base`, exactly (bccomp()'s -1, 0, 1):
     * no division, so a rate a hair past a bound is past it.
     */
    public static function compareApart(string $value, string $base, string $percent): int
    {
        $scale = max(self::places($value), self::places($base));
        $distance = ltrim(bcsub(self::numeric($value), self::numeric($base), $scale), '-');
        $product = self::places($base) + self::places($percent);

        return bccomp(bcmul(self::numeric($distance), '100', $scale), bcmul(self::numeric($percent), $base, $product), max($scale, $product));
    }

    /**
     * `$value` moved by `$percent` percent (a markup, negative to take off), at `$scale` places, a half up, in the kept
     * form.
     *
     * @return numeric-string
     */
    public static function withPercent(string $value, string $percent, int $scale): string
    {
        $factor = bcadd('100', self::numeric($percent), self::places($percent));
        $exact = bcdiv(bcmul(self::numeric($value), $factor, self::places($value) + self::places($percent)), '100', self::places($value) + self::places($percent) + 2);

        return self::round($exact, $scale);
    }

    /**
     * The text as bcmath takes it; a LogicException for anything else, which no caller should hand over.
     *
     * @return numeric-string
     */
    public static function numeric(string $decimal): string
    {
        if (preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $decimal) !== 1 || !is_numeric($decimal)) {
            throw new \LogicException("\"{$decimal}\" is no decimal bcmath takes.");
        }

        return $decimal;
    }

    /**
     * A float as its shortest exact text, an exponent written out ("1.0e-5" is "0.00001"); none for one that is no
     * number. A precision of -1 asks for those digits whatever the host's `serialize_precision` says — at 17, JSON
     * writes 8.03 as "8.0299999999999994", and a host may lock that setting.
     */
    private static function fromFloat(float $value): ?string
    {
        if (!is_finite($value)) {
            return null;
        }
        $text = sprintf('%.*h', -1, $value);
        if (preg_match(self::EXPONENT, $text, $match) !== 1) {
            return $text;
        }

        $digits = $match[1] . $match[2];
        $point = strlen($match[1]) + (int) $match[3];
        if ($point <= 0) {
            return '0.' . str_repeat('0', -$point) . $digits;
        }

        return $point >= strlen($digits) ? $digits . str_repeat('0', $point - strlen($digits)) : substr($digits, 0, $point) . '.' . substr($digits, $point);
    }
}

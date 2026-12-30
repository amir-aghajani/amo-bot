<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain;

use App\Modules\Rates\Support\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;

/**
 * A coin's base units — what a chain counts in — as decimal digits, never a PHP number: 10 USDT on a chain of 18
 * decimals is past PHP's integers. Every sum of the Chain drivers is kept, compared and added as such digits, with no
 * leading zero, so two equal sums are the same text.
 */
final class Units
{
    /** An amount of the coin («10.00») in base units of `$decimals` decimals. */
    public static function of(string $amount, int $decimals): string
    {
        return (string) BigDecimal::of($amount)->withPointMovedRight($decimals)->toBigInteger();
    }

    /**
     * Base units as an amount of the coin, every decimal that counts and no more: «10.0023».
     *
     * @return numeric-string
     */
    public static function written(string $units, int $decimals): string
    {
        return Decimal::canonical((string) BigDecimal::ofUnscaledValue($units, $decimals));
    }

    /** Base units written in hex (a contract's log), without its `0x`; null for anything but hex digits. */
    public static function ofHex(mixed $hex): ?string
    {
        return is_string($hex) && preg_match('/\A[0-9a-f]{1,64}\z/i', $hex) === 1 ? (string) BigInteger::fromBase($hex, 16) : null;
    }

    /** Base units as an answer writes them — a whole number, or its digits —; null for anything else. */
    public static function read(mixed $value): ?string
    {
        return match (true) {
            is_int($value) && $value >= 0 => (string) $value,
            is_string($value) && preg_match('/\A[0-9]{1,78}\z/', $value) === 1 => (string) BigInteger::of($value),
            default => null,
        };
    }

    public static function add(string $units, string $more): string
    {
        return (string) BigInteger::of($units)->plus($more);
    }

    /** `$percent` percent more than the units, in whole units. */
    public static function more(string $units, int $percent): string
    {
        return (string) BigInteger::of($units)->multipliedBy(100 + $percent)->quotient(100);
    }

    public static function atLeast(string $units, string $least): bool
    {
        return BigInteger::of($units)->isGreaterThanOrEqualTo($least);
    }
}

<?php

declare(strict_types=1);

namespace App\Support\Prices;

/** What a price shown counts before its zeros are dropped (PriceStyle): Toman, as amounts are kept, or Rial, ten to it. */
enum PriceCurrency: string
{
    case Toman = 'toman';
    case Rial = 'rial';

    /** Its name, as a customer reads it. */
    public function label(): string
    {
        return match ($this) {
            self::Toman => 'تومان',
            self::Rial => 'ریال',
        };
    }

    /** How many of it a Toman is. */
    public function factor(): int
    {
        return match ($this) {
            self::Toman => 1,
            self::Rial => 10,
        };
    }
}

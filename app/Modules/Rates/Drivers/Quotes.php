<?php

declare(strict_types=1);

namespace App\Modules\Rates\Drivers;

use App\Modules\Rates\DTO\RateQuote;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Exceptions\RateSourceException;

/** A source's answer read for the currencies it was asked: the same way for every source, whatever its answer looks like. */
final class Quotes
{
    /**
     * `$read`'s quote for each currency and its symbol, those it gave none for — or none with a price a rate may be
     * (RateQuote) — left out.
     *
     * @param string $name The source, as its failures name it
     * @param array<string, string> $symbols By currency code (RateSource::quotes())
     * @param \Closure(Currency, string): ?RateQuote $read
     * @return list<RateQuote>
     * @throws RateSourceException when it priced none of them
     */
    public static function of(string $name, array $symbols, \Closure $read): array
    {
        $quotes = [];
        foreach ($symbols as $code => $symbol) {
            $quote = $read(Currency::from($code), $symbol);
            if ($quote !== null && $quote->prices !== []) {
                $quotes[] = $quote;
            }
        }

        return $quotes === [] && $symbols !== [] ? throw RateSourceException::nothingPriced($name) : $quotes;
    }
}

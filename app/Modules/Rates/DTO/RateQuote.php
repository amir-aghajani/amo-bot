<?php

declare(strict_types=1);

namespace App\Modules\Rates\DTO;

use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateSide;
use App\Modules\Rates\Support\Converter;
use App\Modules\Rates\Support\Decimal;

/**
 * One currency's prices in one source's answer, in Toman per unit — a driver's quotes are Toman, whatever the source
 * counts in: Rial divided by ten, a price in Tether or dollars crossed with the same answer's Tether or dollar (`via`).
 * Each side the source gave (RateSide's values) as decimal text, at the places a rate is kept to — one that rounds to
 * nothing there, or is past what a rate may be (Converter::RATE_DIGITS), is no price —; `symbol` is what the source
 * names it by.
 */
final class RateQuote
{
    /** @var array<string, string> By RateSide value: the sides the source gave */
    public readonly array $prices;

    /** @param array<string, string> $prices By RateSide value, at whatever places they came or were worked out to */
    private function __construct(
        public readonly Currency $currency,
        public readonly string $symbol,
        array $prices,
        public readonly ?Currency $via = null,
        public readonly ?\DateTimeImmutable $sourceTime = null,
    ) {
        $this->prices = array_filter(
            array_map(static fn(string $price): string => Decimal::round($price, Converter::RATE_SCALE), $prices),
            static fn(string $price): bool => $price !== '0' && strlen(explode('.', $price)[0]) <= Converter::RATE_DIGITS,
        );
    }

    /** One price, its last (a source that gives one: tgju, Sarfe's crypto). */
    public static function single(Currency $currency, string $symbol, string $price, ?\DateTimeImmutable $sourceTime = null): self
    {
        return new self($currency, $symbol, [RateSide::Last->value => $price], sourceTime: $sourceTime);
    }

    /**
     * An exchange's market: its last trade, best bid and best ask, each that it gave — with their middle, and the higher
     * and the lower of the two; null when it gave none.
     */
    public static function book(Currency $currency, string $symbol, ?string $last, ?string $bid, ?string $ask): ?self
    {
        $prices = array_filter([RateSide::Last->value => $last, RateSide::Buy->value => $bid, RateSide::Sell->value => $ask], static fn(?string $price): bool => $price !== null);
        if ($bid !== null && $ask !== null) {
            $prices += self::bounds($bid, $ask);
        }

        return $prices === [] ? null : new self($currency, $symbol, $prices);
    }

    /** Two prices a source gives without saying which is which (Sarfe's money): the higher, the lower and their middle. */
    public static function pair(Currency $currency, string $symbol, string $first, string $second): self
    {
        return new self($currency, $symbol, self::bounds($first, $second));
    }

    /**
     * The price on `$side`: the side's own, else the last, else the middle — what a source with fewer sides has; null
     * when it has none of them.
     */
    public function price(RateSide $side): ?string
    {
        return $this->prices[$side->value] ?? $this->prices[RateSide::Last->value] ?? $this->prices[RateSide::Mid->value] ?? null;
    }

    /** These prices, counted in Rial, as Toman: each a tenth. */
    public function fromRial(): self
    {
        return new self($this->currency, $this->symbol, array_map(static fn(string $price): string => bcdiv($price, '10', Decimal::places($price) + 1), $this->prices), $this->via, $this->sourceTime);
    }

    /**
     * These prices, counted in `$leg`'s unit (Tether, dollars), as Toman: each side times the leg's price on the same
     * side — the leg from the same answer. The older of the two times, if either has one.
     */
    public function crossed(self $leg): self
    {
        $prices = [];
        foreach ($this->prices as $side => $price) {
            $per = $leg->price(RateSide::from($side));
            if ($per !== null) {
                $prices[$side] = bcmul($price, $per, Decimal::places($price) + Decimal::places($per));
            }
        }
        $times = array_filter([$this->sourceTime, $leg->sourceTime]);

        return new self($this->currency, $this->symbol, $prices, $leg->currency, $times === [] ? null : min($times));
    }

    /** @return array<string, string> */
    private static function bounds(string $first, string $second): array
    {
        $scale = max(Decimal::places($first), Decimal::places($second));
        [$lower, $higher] = bccomp($first, $second, $scale) <= 0 ? [$first, $second] : [$second, $first];

        return [
            RateSide::Mid->value => bcdiv(bcadd($first, $second, $scale), '2', $scale + 1),
            RateSide::Higher->value => $higher,
            RateSide::Lower->value => $lower,
        ];
    }
}

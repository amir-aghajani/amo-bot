<?php

declare(strict_types=1);

namespace App\Modules\Orders\DTO;

use App\Modules\Discounts\DTO\DiscountLine;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Models\Order;
use App\Modules\Rates\Enums\Currency;
use App\Support\Money;

/**
 * What a customer pays and why (Services\Pricing): the base price, less the automatic discount and then the code's,
 * each a DiscountLine; amount() never goes below zero. Where the price was written exactly in other currencies (a
 * plan's own currency and its fixed prices, an extras list's or the builder's — Catalog\Services\ExactPrices), `exact`
 * keeps those amounts before any discount, and priced() what they come to after the discounts took the same share.
 * attributes() is what an order made at it keeps.
 */
final readonly class Quote
{
    public function __construct(
        /** Toman before any discount, normalised */
        public string $base,
        public OrderPricing $pricing,
        public ?DiscountLine $automatic = null,
        public ?DiscountLine $code = null,
        /** @var array<string, string> The price written exactly in other currencies, before any discount: by code, decimal text at each one's scale; never Toman */
        public array $exact = [],
    ) {}

    /** What is paid: the base less every discount, never below zero. */
    public function amount(): string
    {
        return Money::atLeastZero(Money::subtract($this->base, $this->discountAmount()));
    }

    /** The Toman all discounts took off. */
    public function discountAmount(): string
    {
        $off = Money::normalize(0);
        foreach ($this->lines() as $line) {
            $off = Money::add($off, $line->amount);
        }

        return $off;
    }

    /** What the automatic discount left — what a code applies to. */
    public function afterAutomatic(): string
    {
        return $this->automatic === null ? Money::normalize($this->base) : Money::subtract($this->base, $this->automatic->amount);
    }

    /**
     * The discounts taken, the automatic one first.
     *
     * @return list<DiscountLine>
     */
    public function lines(): array
    {
        return array_values(array_filter([$this->automatic, $this->code]));
    }

    /** The same quote with the code's line — or none. */
    public function withCode(?DiscountLine $code): self
    {
        return new self($this->base, $this->pricing, $this->automatic, $code, $this->exact);
    }

    /**
     * The same quote with the price written exactly in other currencies (`$exact`, by code; Toman or a code of no
     * currency is left out) — what the Toman base came from.
     *
     * @param array<string, string> $exact
     */
    public function withExact(array $exact): self
    {
        return new self($this->base, $this->pricing, $this->automatic, $this->code, $exact);
    }

    /**
     * What the price written exactly in each other currency comes to once the discounts took off it the share they took
     * off the Toman: each `exact` amount × amount() ÷ base, rounded up to its currency's scale — the shop is never paid
     * less than its price —, by code in the codes' order; each as it is without a discount. Empty for none, and for
     * nothing to pay (a free order pays no currency).
     *
     * @return array<string, numeric-string>
     */
    public function priced(): array
    {
        $amount = $this->amount();
        if (!Money::isPositive($amount) || !Money::isPositive($this->base)) {
            return [];
        }
        $priced = [];
        foreach ($this->exact as $code => $exact) {
            $currency = Currency::tryFrom($code);
            if ($currency === null || $currency->isBase() || !Money::isDecimal($exact)) {
                continue;
            }
            $priced[$code] = self::share($exact, $amount, $this->base, $currency->scale());
        }
        ksort($priced, SORT_STRING);

        return $priced;
    }

    /**
     * As the APIs answer a price before anything is ordered: the base, each discount line, what is left to pay.
     *
     * @return array{base: string, discounts: list<array{source: string, label: string, amount: string, percent: int|null}>, amount: string}
     */
    public function present(): array
    {
        return ['base' => $this->base, 'discounts' => DiscountLine::presentAll($this->lines()), 'amount' => $this->amount()];
    }

    /**
     * What an order made at this quote keeps — its amounts in other currencies (priced()) as the order keeps them
     * (Order::pricedText()).
     *
     * @return array{amount: string, pricing: OrderPricing, discount_amount: string, discounts: list<array<string, mixed>>|null, discount_code_id: int|null, priced: string|null}
     */
    public function attributes(): array
    {
        $lines = array_map(static fn(DiscountLine $line): array => $line->toArray(), $this->lines());

        return [
            'amount' => $this->amount(),
            'pricing' => $this->pricing,
            'discount_amount' => $this->discountAmount(),
            'discounts' => $lines === [] ? null : $lines,
            'discount_code_id' => $this->code?->id,
            'priced' => Order::pricedText($this->priced()),
        ];
    }

    /**
     * `$exact` × `$amount` ÷ `$base` of non-negative decimals (`$base` above zero), rounded up to `$scale` places, every
     * place written ("4.50"): multiplied first, then divided, and one more of the last place when the division left
     * anything over.
     *
     * @return numeric-string
     */
    private static function share(string $exact, string $amount, string $base, int $scale): string
    {
        $places = strlen((string) strrchr($exact, '.')) + strlen((string) strrchr($amount, '.')) + strlen((string) strrchr($base, '.'));
        $whole = bcmul($exact, $amount, $places);
        $share = bcdiv($whole, $base, $scale);
        if (bccomp(bcmul($share, $base, $places + $scale), $whole, $places + $scale) < 0) {
            $share = bcadd($share, $scale === 0 ? '1' : '0.' . str_repeat('0', $scale - 1) . '1', $scale);
        }

        return bcadd($share, '0', $scale);
    }
}

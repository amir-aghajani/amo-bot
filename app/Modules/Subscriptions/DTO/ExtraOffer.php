<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\DTO;

use App\Modules\Catalog\Support\Amounts;
use App\Modules\Rates\Enums\Currency;
use App\Support\Money;

/**
 * What a shop sells of one extra kind (Enums\ExtraKind): the unit price (or none), the amounts offered as buttons (each
 * at its own price or the unit price), and — with a unit price — the least and most a customer may type. With neither,
 * none of it is sold. Devices are priced for PERIOD_DAYS and charged for the days left of a service's period (prorated()).
 *
 * Its prices are written in its list's currency (`currency`: the shop's «ارز قیمت», a plan's own); what it costs is
 * told in Toman (priceOf(), unitPrice(), choices()) — a price in another currency at its pricing rate (`toman`,
 * Catalog\Services\SellingCurrencies::wholeToman(): to whole Toman, never the owner's step): an amount's own price
 * whole, an amount at the unit price as the unit's Toman times it, so the unit price shown times an amount is what it
 * costs (the website works it out so). exactOf() tells it in the list's currency by the same rule.
 */
final readonly class ExtraOffer
{
    /** The days a device's prices are set for. */
    public const PERIOD_DAYS = 30;

    /**
     * @param array<int, string|null> $options Each amount offered => its own price, or null for the unit price; smallest
     *                                         first
     * @param (\Closure(string): string)|null $toman An amount in `currency` in Toman (SellingCurrencies::wholeToman()); null for
     *                                               Toman, which is its own
     */
    public function __construct(
        /** A GB's, a day's or a device's price (in `currency`); null: only amounts priced their own sell. */
        public ?string $price,
        public array $options,
        /** The least and the most a customer may type, while a unit price prices it. */
        public int $min,
        public int $max,
        /** The days its prices are charged for, of the PERIOD_DAYS they are set for; null: at the prices set. */
        public ?int $days = null,
        /** What its prices are written in. */
        public Currency $currency = Currency::IRT,
        private ?\Closure $toman = null,
    ) {}

    /** Whether it sells anything: an amount offered at a price, or any amount typed at the unit price. */
    public function sells(): bool
    {
        return $this->typed() || $this->choices() !== [];
    }

    /** Whether a customer may type any amount between `min` and `max`: a unit price prices it. */
    public function typed(): bool
    {
        return $this->price !== null && $this->min <= $this->max;
    }

    /**
     * What `$quantity` costs in Toman: an amount offered at its own price or the unit price; any other amount at the unit
     * price while it may be typed — prorated to `days`, rounded up to whole Toman. Null when not sold.
     */
    public function priceOf(int $quantity): ?string
    {
        $priced = $this->pricedAs($quantity);

        return $priced === null ? null : $this->charged($priced[0] === null ? $this->inToman($priced[1]) : Money::times($this->inToman($priced[1]), $priced[0]), Currency::IRT);
    }

    /**
     * What `$quantity` costs in the list's currency, by priceOf()'s rule — prorated to `days`, rounded up to its scale.
     * Null when not sold.
     */
    public function exactOf(int $quantity): ?string
    {
        $priced = $this->pricedAs($quantity);

        return $priced === null ? null : $this->charged($priced[0] === null ? $priced[1] : Amounts::times($priced[1], $priced[0], $this->currency), $this->currency);
    }

    /** Whether each of its prices — the unit's, each amount's own — comes to no more than `$most` Toman. */
    public function within(int $most): bool
    {
        foreach ([$this->price, ...array_values($this->options)] as $price) {
            if ($price !== null && Money::compare($this->inToman($price), (string) $most) > 0) {
                return false;
            }
        }

        return true;
    }

    /** The unit price as charged in Toman — prorated to `days`, rounded up —; null without one. */
    public function unitPrice(): ?string
    {
        return $this->price === null ? null : $this->charged($this->inToman($this->price), Currency::IRT);
    }

    /**
     * The amounts offered as buttons, each with what it costs in Toman, the smallest first.
     *
     * @return list<array{quantity: int, price: string}>
     */
    public function choices(): array
    {
        $choices = [];
        foreach (array_keys($this->options) as $quantity) {
            $price = $this->priceOf($quantity);
            if ($price !== null) {
                $choices[] = ['quantity' => $quantity, 'price' => $price];
            }
        }

        return $choices;
    }

    /**
     * The offer held to `$most` (what an agent's pool may still sell, the days a service may still take): the amounts
     * above it go, and so does the room to type above it.
     */
    public function upTo(int $most): self
    {
        return new self(
            $this->price,
            array_filter($this->options, static fn(int $quantity): bool => $quantity <= $most, ARRAY_FILTER_USE_KEY),
            $this->min,
            min($this->max, $most),
            $this->days,
            $this->currency,
            $this->toman,
        );
    }

    /** The offer charged for `$days` of the PERIOD_DAYS its prices are set for: devices for what is left of a period. */
    public function prorated(int $days): self
    {
        return new self($this->price, $this->options, $this->min, $this->max, $days, $this->currency, $this->toman);
    }

    /**
     * How `$quantity` is priced: [null, its own price] for an amount offered at one; [the amount, the unit price] for one
     * at the unit price — offered, or typed within `min` and `max`; null when it is not sold.
     *
     * @return array{int|null, string}|null
     */
    private function pricedAs(int $quantity): ?array
    {
        $own = array_key_exists($quantity, $this->options) ? $this->options[$quantity] : null;
        if ($own !== null) {
            return [null, $own];
        }
        $unit = array_key_exists($quantity, $this->options) || ($this->typed() && $quantity >= $this->min && $quantity <= $this->max) ? $this->price : null;

        return $unit === null ? null : [$quantity, $unit];
    }

    /** A price in the list's currency, in Toman. */
    private function inToman(string $amount): string
    {
        return $this->toman === null ? $amount : ($this->toman)($amount);
    }

    /** A price as charged: prorated to `days` while it is set, rounded up to `$currency`'s scale. */
    private function charged(string $price, Currency $currency): string
    {
        return $this->days === null ? $price : Amounts::shareOf($price, $this->days, self::PERIOD_DAYS, $currency);
    }
}

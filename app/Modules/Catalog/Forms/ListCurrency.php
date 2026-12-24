<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Forms;

use App\Modules\Catalog\Support\Amounts;
use App\Modules\Rates\Enums\Currency;
use App\Support\Money;

/**
 * How a save reads a price list's prices (an extras list's, the builder's tiers, a plan's own extras): in `currency`,
 * the one the save leaves; `was` the one they were written in before (the same unless the save changes it). A change of
 * currency that sends a price numerically as it was kept is refused (sameAsBefore(), refusal()): it was written in the
 * other currency. `toman`, while the currency is usable, tells what a price comes to in whole Toman now — a price past
 * the most a list takes in Toman is refused.
 */
final readonly class ListCurrency
{
    /** @param (\Closure(string): string)|null $toman A price in `currency` in whole Toman at its rate now; null for Toman, or while it is not usable */
    public function __construct(
        public Currency $currency,
        public Currency $was,
        public ?\Closure $toman = null,
    ) {}

    /** The list read in `$currency`, as it was written: no change. */
    public static function of(Currency $currency, ?\Closure $toman = null): self
    {
        return new self($currency, $currency, $toman);
    }

    public function changed(): bool
    {
        return $this->currency !== $this->was;
    }

    /**
     * Whether `$sent` (read in `currency`) is the price kept (`$kept`, written in `was`) sent again as it was, while the
     * save changes the currency: a number above zero equal to it.
     */
    public function sameAsBefore(?string $sent, mixed $kept): bool
    {
        $before = $this->changed() && $sent !== null ? Amounts::kept($kept) : null;

        return $before !== null && bccomp($sent, $before, 8) === 0;
    }

    /** The refusal of `$what` sent as it was kept while the currency changes. */
    public function refusal(string $what): string
    {
        return sprintf('ارز قیمت از %s به %s عوض شده است ولی %s همان عدد قبلی است؛ قیمت‌ها را به %s بنویسید.', $this->was->title(), $this->currency->title(), $what, $this->currency->title());
    }

    /**
     * Why `$price` (read in `currency`) is past `$most` Toman now, worded with `$what`; null while it is within it, in
     * Toman, or while the rate is not usable (a quote refuses it then).
     */
    public function pastMost(string $price, int $most, string $what): ?string
    {
        if ($this->toman === null) {
            return null;
        }
        $toman = ($this->toman)($price);

        return Money::compare($toman, (string) $most) > 0
            ? sprintf('%s به نرخ الان %s می‌شود؛ هر قیمت این فهرست حداکثر %s می‌تواند باشد.', $what, Money::format($toman), Money::format($most))
            : null;
    }
}

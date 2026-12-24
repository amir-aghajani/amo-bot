<?php

declare(strict_types=1);

namespace App\Modules\Rates\DTO;

use App\Modules\Rates\Enums\Currency;

/**
 * «نرخ ارز» as the owner set it (Services\RateSettings), one for the whole installation: each foreign currency's own
 * (CurrencyConfig), the step Toman prices are rounded up to, how far the live rate moves before prices follow
 * (`threshold`, percent; 0: every move), how old a rate may be before what is priced in it waits (`maxAgeHours`), how
 * far a new rate may jump before it is held (`spike`, percent), how near two sources must be for a first rate to stand
 * (`agreement`, percent), and each source's form values (tgju's address), by source key.
 */
final class RateConfig
{
    /**
     * @param array<string, CurrencyConfig> $currencies Every foreign currency's, by code
     * @param array<string, array<string, mixed>> $sources By source key: its form's values by field key
     */
    public function __construct(
        public readonly array $currencies,
        public readonly int $roundingStep,
        public readonly string $threshold,
        public readonly int $maxAgeHours,
        public readonly string $spike,
        public readonly string $agreement,
        public readonly array $sources,
    ) {}

    public function currency(Currency $currency): CurrencyConfig
    {
        return $this->currencies[$currency->value] ?? throw new \LogicException("{$currency->value} has no settings: Toman needs none.");
    }

    /**
     * The currencies switched on, in the catalog's order.
     *
     * @return list<Currency>
     */
    public function enabled(): array
    {
        return array_values(array_filter(Currency::foreign(), fn(Currency $currency): bool => $this->currency($currency)->enabled));
    }

    /** @return array<string, mixed> As it is kept */
    public function toArray(): array
    {
        return [
            'currencies' => array_map(static fn(CurrencyConfig $config): array => $config->toArray(), $this->currencies),
            'rounding_step' => $this->roundingStep,
            'threshold' => $this->threshold,
            'max_age_hours' => $this->maxAgeHours,
            'spike' => $this->spike,
            'agreement' => $this->agreement,
            'sources' => $this->sources,
        ];
    }
}

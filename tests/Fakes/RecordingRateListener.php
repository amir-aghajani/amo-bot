<?php

declare(strict_types=1);

namespace Tests\Fakes;

use App\Modules\Rates\Contracts\PricingRateListener;
use App\Modules\Rates\Enums\Currency;

/**
 * Remembers every pricing rate it is told of, as "USDT 296112", and the rounding step with each (`steps`) — or throws
 * while `fails`, to stand for a listener that fails.
 */
final class RecordingRateListener implements PricingRateListener
{
    /** @var list<string> */
    public array $told = [];

    /** @var list<int> */
    public array $steps = [];

    public function __construct(public bool $fails = false) {}

    public function pricingRateChanged(Currency $currency, string $rate, int $roundingStep): void
    {
        if ($this->fails) {
            throw new \RuntimeException("The listener failed on {$currency->value}.");
        }
        $this->told[] = "{$currency->value} {$rate}";
        $this->steps[] = $roundingStep;
    }

    /** Forget what it was told. */
    public function clear(): void
    {
        $this->told = [];
        $this->steps = [];
    }
}

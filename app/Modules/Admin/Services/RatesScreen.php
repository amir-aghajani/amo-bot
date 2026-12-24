<?php

declare(strict_types=1);

namespace App\Modules\Admin\Services;

use App\Core\Exceptions\ValidationException;
use App\Core\Forms\Fields\Field;
use App\Modules\Rates\DTO\RateConfig;
use App\Modules\Rates\DTO\RateQuote;
use App\Modules\Rates\DTO\RateState;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateSide;
use App\Modules\Rates\Exceptions\RateRefusedException;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Services\RateSettings;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Rates\Support\Decimal;
use App\Support\Input;

/**
 * «نرخ ارز», the owner's screen, the main shop's (one set of rates for the whole installation): each foreign currency
 * with where its rate stands and how it is made, the global numbers, the sources — each with its form, the symbols it
 * reads the catalog by and how it fared —; saved a part at a time, read again now («دریافت دوباره»), a source tried
 * («تست»), a rate held or waiting accepted («پذیرفتن»).
 */
final class RatesScreen
{
    public function __construct(
        private readonly ExchangeRates $rates,
        private readonly RateSettings $settings,
        private readonly RateUpdater $updater,
    ) {}

    /** @return array<string, mixed> */
    public function present(): array
    {
        $config = $this->settings->read();
        $health = $this->updater->health();
        $sources = [];
        foreach ($this->settings->sources() as $source) {
            $kept = $config->sources[$source->key()] ?? [];
            $fared = $health[$source->key()] ?? null;
            $sources[] = [
                'driver' => $source->describe()->toArray(),
                'symbols' => (object) $source->symbols(),
                'values' => (object) $source->describe()->form->present(static fn(Field $field): mixed => $kept[$field->key] ?? null),
                'health' => $fared === null ? null : [
                    'failures' => $fared['failures'],
                    'error' => $fared['error'],
                    'failed_at' => self::moment($fared['failed_at']),
                    'ok_at' => self::moment($fared['ok_at']),
                    'wait_until' => self::moment($fared['wait_until']),
                ],
            ];
        }

        return [
            'currencies' => array_map(fn(RateState $state): array => $this->currency($state, $config), $this->rates->states()),
            'settings' => [
                'rounding_step' => $config->roundingStep,
                'threshold' => $config->threshold,
                'max_age_hours' => $config->maxAgeHours,
                'spike' => $config->spike,
                'agreement' => $config->agreement,
            ],
            'sources' => $sources,
            'sides' => array_map(static fn(RateSide $side): array => ['value' => $side->value, 'label' => $side->label()], RateSide::cases()),
            'roundings' => RateSettings::ROUNDINGS,
        ];
    }

    /**
     * Any part of the settings saved (a PATCH): checked against the rest as it stands, between two readings of the rates,
     * a manual rate used at once.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException
     * @throws RateRefusedException 409 while a reading held on all the while
     */
    public function save(array $input): void
    {
        $this->updater->configure($input);
    }

    /** @throws RateRefusedException while a run is at it */
    public function refresh(): void
    {
        $this->updater->refresh();
    }

    /**
     * One source tried now, nothing kept: its quotes, or its failure.
     *
     * @param array<string, mixed> $input `source`, and `values` for its form not saved yet
     * @return array{source: string, error: string|null, quotes: list<array<string, mixed>>}
     * @throws RateRefusedException|ValidationException
     */
    public function test(array $input): array
    {
        $key = Input::text($input, 'source');
        $values = $input['values'] ?? null;
        $result = $this->updater->test($key, is_array($values) ? $values : null);

        return ['source' => $key, 'error' => $result['error'], 'quotes' => array_map(static fn(RateQuote $quote): array => [
            'currency' => $quote->currency->value,
            'symbol' => $quote->symbol,
            'via' => $quote->via?->value,
            'prices' => (object) $quote->prices,
            'source_time' => $quote->sourceTime?->format(DATE_ATOM),
        ], $result['quotes'])];
    }

    /**
     * The rate held, or the first rate waiting, accepted — as the owner saw it (`rate`).
     *
     * @param array<string, mixed> $input
     * @throws RateRefusedException|ValidationException
     */
    public function accept(array $input): void
    {
        $currency = Currency::tryFrom(Input::text($input, 'currency'));
        if ($currency === null || $currency->isBase()) {
            throw RateRefusedException::noSuchCurrency();
        }
        $rate = Decimal::of(Input::text($input, 'rate'));
        if ($rate === null) {
            throw ValidationException::on('rate', 'نرخ را همان‌طور که صفحه نشان می‌دهد بفرستید.');
        }
        $this->updater->accept($currency, $rate);
    }

    /** @return array<string, mixed> */
    private function currency(RateState $state, RateConfig $config): array
    {
        $currency = $state->currency;
        $mine = $config->currency($currency)->toArray();
        // A map, never an empty list.
        $mine['symbols'] = (object) $mine['symbols'];

        return [
            'code' => $currency->value,
            'name' => $currency->title(),
            'symbol' => $currency->symbol(),
            'scale' => $currency->scale(),
            'kind' => $currency->kind()->value,
            'status' => $state->status->value,
            'status_label' => $state->status->label(),
            'usable' => $state->usable(),
            'reason' => $state->reason,
            'live_rate' => $state->liveRate,
            'pricing_rate' => $state->pricingRate,
            'source' => $state->source,
            'fetched_at' => $state->fetchedAt?->format(DATE_ATOM),
            'source_time' => $state->sourceTime?->format(DATE_ATOM),
            'stale_at' => $state->staleAt?->format(DATE_ATOM),
            'held_rate' => $state->heldRate,
            'held_source' => $state->heldSource,
            'held_at' => $state->heldAt?->format(DATE_ATOM),
            'last_error' => $state->lastError,
            'settings' => $mine,
        ];
    }

    private static function moment(?int $timestamp): ?string
    {
        return $timestamp === null ? null : gmdate(DATE_ATOM, $timestamp);
    }
}

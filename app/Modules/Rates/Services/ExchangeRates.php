<?php

declare(strict_types=1);

namespace App\Modules\Rates\Services;

use App\Modules\Rates\Drivers\ManualSource;
use App\Modules\Rates\DTO\CurrencyConfig;
use App\Modules\Rates\DTO\RateConfig;
use App\Modules\Rates\DTO\RateState;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateStatus;
use App\Modules\Rates\Models\ExchangeRate;
use App\Modules\Rates\Support\Converter;
use App\Modules\Rates\Support\Decimal;
use App\Support\Money;
use App\Support\Persian;
use Illuminate\Support\Carbon;

/**
 * The exchange rates as everything that prices or pays reads them — never a source: only RateUpdater asks those. Each
 * currency's state (state()) is judged against the clock at every read — a rate grows too old between two runs —, from
 * the settings and the rows read once a request (a long-lived process, the poller, reads them again after KEEP_SECONDS;
 * RateUpdater forgets them as it writes). A currency is usable while it is switched on and its accepted rate is fresh
 * (or held back from a spike: the accepted one stands); Toman always is, at one, and one outside the catalog (the Telegram
 * Star) never.
 */
final class ExchangeRates
{
    /** Seconds what was read stands for: a request's whole, and no longer in a process that serves many. */
    private const KEEP_SECONDS = 10;

    /** What a currency switched off is, in the owner's words. */
    private const OFF = 'این ارز در «نرخ ارز» روشن نیست.';

    /** What one outside the catalog is: only its payment method knows its rate. */
    private const UNLISTED = 'این واحد در «نرخ ارز» نیست؛ نرخ آن را روش پرداختش از ارز دیگری حساب می‌کند.';

    private ?RateConfig $config = null;

    /** @var array<string, ExchangeRate>|null The rows, by currency code */
    private ?array $rows = null;

    private float $readAt = 0.0;

    public function __construct(private readonly RateSettings $settings) {}

    /**
     * Whether prices in `$currency` may be turned into Toman and payments asked in it now. A currency switched off is
     * answered without reading any rate.
     */
    public function usable(Currency $currency): bool
    {
        return $currency->isBase() || ($currency->isListed() && $this->config()->currency($currency)->enabled && $this->state($currency)->usable());
    }

    /**
     * Toman per unit that prices in `$currency` come to now — the pricing rate, the owner's markup in it —, "1" for
     * Toman; null while the currency is not usable.
     */
    public function pricingRate(Currency $currency): ?string
    {
        $state = $this->state($currency);

        return $state->usable() ? $state->pricingRate : null;
    }

    /**
     * Toman per unit a payment asked in `$currency` is converted at, and what a price written exactly in it is worth: the
     * pricing rate WITHOUT the owner's markup — the markup raises the Toman prices of what is priced in a currency, and
     * must never lower what a payment in it asks —; "1" for Toman; null while the currency is not usable.
     *
     * @return numeric-string|null
     */
    public function paymentRate(Currency $currency): ?string
    {
        if ($currency->isBase()) {
            return '1';
        }
        $pricing = $this->state($currency)->usable() ? ($this->rows()[$currency->value] ?? null)?->pricing_rate : null;

        return $pricing === null ? null : Decimal::canonical($pricing);
    }

    /**
     * paymentRate(), as what an amount of `$currency` already sent is worth today; null too while a lower rate is held back
     * from a spike: the accepted one still sells until the owner says, by their own bound, but nobody knows which of the two
     * the currency is worth. (A price in Tether is crossed within its source's own answer, so no other row has a say.)
     *
     * @return numeric-string|null
     */
    public function trustedRate(Currency $currency): ?string
    {
        $rate = $this->paymentRate($currency);
        $state = $this->state($currency);
        if ($rate === null || $state->status !== RateStatus::Held || $state->heldRate === null) {
            return $rate;
        }
        $held = Decimal::canonical($state->heldRate);

        return bccomp($held, $rate, max(Decimal::places($held), Decimal::places($rate))) < 0 ? null : $rate;
    }

    /** Where `$currency`'s rate stands now, why in the owner's words when it is not fresh. */
    public function state(Currency $currency): RateState
    {
        if ($currency->isBase()) {
            return new RateState($currency, RateStatus::Base, null, '1', '1');
        }
        if (!$currency->isListed()) {
            return new RateState($currency, RateStatus::Off, self::UNLISTED);
        }
        $config = $this->config();
        $mine = $config->currency($currency);
        $row = $this->rows()[$currency->value] ?? null;
        if ($row === null) {
            return new RateState($currency, $mine->enabled ? RateStatus::Missing : RateStatus::Off, $mine->enabled ? 'هنوز نرخی برای این ارز خوانده نشده است.' : self::OFF);
        }

        $at = self::moment($row);
        $staleAt = $mine->isManual() || $at === null ? null : $at->modify("+{$config->maxAgeHours} hours");
        // A first rate waits whatever an older one the row keeps; the manual rate given up is no rate of the sources.
        [$status, $reason] = match (true) {
            !$mine->enabled => [RateStatus::Off, self::OFF],
            $mine->isManual() => $row->source === ManualSource::KEY && $row->live_rate !== null && $row->live_rate === $mine->manualRate
                ? [RateStatus::Fresh, null]
                : [RateStatus::Missing, 'نرخ دستی تازه هنوز به کار نرفته است؛ چند لحظه دیگر به کار می‌رود.'],
            $row->status === RateStatus::Waiting => [RateStatus::Waiting, trim('اولین نرخ این ارز منتظر تایید شماست. ' . $row->last_error)],
            $row->live_rate === null || $row->pricing_rate === null => [RateStatus::Missing, trim('هنوز نرخی برای این ارز خوانده نشده است. ' . $row->last_error)],
            $row->source === ManualSource::KEY => [RateStatus::Missing, 'این ارز دیگر نرخ دستی ندارد؛ تا اولین نرخ منبع‌هایش پذیرفته شود، چیزی به آن فروخته نمی‌شود.'],
            $staleAt !== null && $staleAt->getTimestamp() < Carbon::now()->getTimestamp() => [RateStatus::Stale, sprintf(
                'نرخ این ارز از %s به‌روز نشده است، بیش از %s ساعت؛ هر چه به این ارز قیمت دارد تا خواندن نرخ تازه فروخته نمی‌شود.',
                Persian::date($at, withTime: true),
                Persian::digits($config->maxAgeHours),
            )],
            $row->status === RateStatus::Held => [RateStatus::Held, sprintf(
                'نرخ تازه %s از منبع %s بیش از %s درصد با نرخ پذیرفته‌شده فاصله دارد و نگه داشته شده است؛ تا آن را بپذیرید یا نرخ به محدوده برگردد، با نرخ قبلی فروخته می‌شود.',
                Money::format((string) $row->held_rate),
                $this->settings->label((string) $row->held_source),
                Persian::digits(str_replace('.', '٫', $config->spike)),
            )],
            default => [RateStatus::Fresh, null],
        };

        return new RateState(
            $currency,
            $status,
            $reason,
            $row->live_rate,
            $row->pricing_rate === null ? null : self::priced($row->pricing_rate, $mine),
            $row->source,
            $row->fetched_at?->toDateTimeImmutable(),
            $row->source_time?->toDateTimeImmutable(),
            $staleAt,
            $row->held_rate,
            $row->held_source,
            $row->held_at?->toDateTimeImmutable(),
            $row->last_error,
        );
    }

    /**
     * Every foreign currency's state, in the catalog's order.
     *
     * @return list<RateState>
     */
    public function states(): array
    {
        return array_map($this->state(...), Currency::foreign());
    }

    /** Read again at the next ask: RateUpdater wrote. */
    public function forget(): void
    {
        $this->config = null;
        $this->rows = null;
    }

    /**
     * A pricing rate as prices take it: the owner's markup in it, Toman per unit (a manual rate as it is).
     *
     * @return numeric-string
     */
    public static function priced(string $pricing, CurrencyConfig $config): string
    {
        return $config->isManual() ? Decimal::canonical($pricing) : Decimal::withPercent($pricing, $config->markup, Converter::RATE_SCALE);
    }

    /** When the live rate dates from: when it was read, or when its source priced it if that is earlier. */
    private static function moment(ExchangeRate $row): ?\DateTimeImmutable
    {
        $times = array_filter([$row->fetched_at?->toDateTimeImmutable(), $row->source_time?->toDateTimeImmutable()]);

        return $times === [] ? null : min($times);
    }

    private function config(): RateConfig
    {
        $this->fresh();

        return $this->config ??= $this->settings->read();
    }

    /** @return array<string, ExchangeRate> */
    private function rows(): array
    {
        $this->fresh();
        if ($this->rows === null) {
            $this->rows = [];
            foreach (ExchangeRate::query()->get() as $row) {
                $this->rows[$row->currency->value] = $row;
            }
        }

        return $this->rows;
    }

    /** What was read KEEP_SECONDS ago is read again. */
    private function fresh(): void
    {
        if (microtime(true) - $this->readAt > self::KEEP_SECONDS) {
            $this->forget();
            $this->readAt = microtime(true);
        }
    }
}

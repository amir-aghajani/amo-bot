<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Exceptions\PlanUnpricedException;
use App\Modules\Catalog\Forms\ListCurrency;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Exceptions\CurrencyUnavailableException;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Services\RateSettings;
use App\Modules\Rates\Support\Converter;
use App\Support\Money;

/**
 * Whether what is priced in a currency sells now — a plan, an extras list, the builder's tiers —, judged from the
 * currency's rate as ExchangeRates reads it once a request (never a mark on the plan): Toman always; another currency
 * while its rate is usable (fresh, or held back from a spike with the accepted one standing) — and a plan only while its
 * Toman were worked out at that rate and the owner's step (sells(): PlanRepricer catches up as the rate moves; one it
 * could not price waits). Its refusal in the customer's words (refusal(), planRefusal(): CurrencyUnavailableException's),
 * and why in the owner's (reason(), planReason()).
 *
 * Extras and the builder's tiers come to whole Toman at the rate (wholeToman()): the owner's rounding step is a plan's.
 */
final class SellingCurrencies
{
    /** A foreign plan whose prices as written cannot be read: the owner's words, its currency's name. */
    public const WRITE_AGAIN = 'قیمت‌های این پلن به %s خوانده نشد؛ آن‌ها را در فرم پلن دوباره بنویسید.';

    private const UNREADABLE = 'unreadable';
    private const PAST_MOST = 'past_most';
    private const PAST_MOST_GB = 'past_most_gb';

    public function __construct(
        private readonly ExchangeRates $rates,
        private readonly RateSettings $settings,
    ) {}

    public function usable(Currency $currency): bool
    {
        return $this->rates->usable($currency);
    }

    /**
     * The pricing rate and the owner's rounding step a plan in `$currency` is priced at now; null while the currency is
     * not usable.
     *
     * @return array{string, int}|null
     */
    public function now(Currency $currency): ?array
    {
        $rate = $this->rates->pricingRate($currency);

        return $rate === null ? null : [$rate, $this->settings->read()->roundingStep];
    }

    /**
     * `$amount` of `$currency` in Toman at its pricing rate, rounded up to whole Toman — never the owner's step: an extra's
     * unit, which a customer's amount multiplies; a built service's total.
     *
     * @return numeric-string
     * @throws CurrencyUnavailableException while the currency is not usable
     */
    public function wholeToman(string $amount, Currency $currency): string
    {
        if ($currency->isBase()) {
            return Money::normalize($amount);
        }

        return Converter::toToman($amount, $currency, $this->rates->pricingRate($currency) ?? throw new CurrencyUnavailableException($this->rates->state($currency)), 1);
    }

    /**
     * How a save reads a list written in `$was` and left in `$currency`: with what its prices come to in Toman now while
     * the currency is usable.
     */
    public function list(Currency $currency, ?Currency $was = null): ListCurrency
    {
        $toman = $currency->isBase() || !$this->usable($currency) ? null : fn(string $amount): string => $this->wholeToman($amount, $currency);

        return new ListCurrency($currency, $was ?? $currency, $toman);
    }

    /**
     * Whether the plan sells now as far as its currency goes: Toman always; another currency while it is usable and the
     * plan's Toman were worked out at its pricing rate and the owner's step now (`priced_rate`, `priced_step`).
     */
    public function sells(Plan $plan): bool
    {
        $currency = $plan->currency();
        if ($currency->isBase()) {
            return true;
        }
        $now = $this->now($currency);

        return $now !== null && $plan->priced_rate === $now[0] && $plan->priced_step === $now[1];
    }

    /** What is priced in `$currency` refused while it is not usable, in the customer's words; null while it is. */
    public function refusal(Currency $currency): ?CurrencyUnavailableException
    {
        return $this->usable($currency) ? null : new CurrencyUnavailableException($this->rates->state($currency));
    }

    /**
     * The plan refused while it does not sell (sells()), in the customer's words: its currency's (CurrencyUnavailableException:
     * a while later it sells again) — but a plan whose Toman cannot be worked out at a rate that is usable (its prices as
     * written unreadable, or past the most a price may be: unpriced()) waits for no rate, and asks for support
     * (PlanUnpricedException); null while it sells.
     */
    public function planRefusal(Plan $plan): CurrencyUnavailableException|PlanUnpricedException|null
    {
        return match (true) {
            $this->sells($plan) => null,
            $this->unpriced($plan) !== null => new PlanUnpricedException(),
            default => new CurrencyUnavailableException($this->rates->state($plan->currency())),
        };
    }

    /** Why what is priced in `$currency` does not sell now, in the owner's words; null while it does. */
    public function reason(Currency $currency): ?string
    {
        if ($this->usable($currency)) {
            return null;
        }
        $why = $this->rates->state($currency)->reason;

        return trim(sprintf('قیمت به %s است و نرخ آن الان قابل استفاده نیست؛ تا نرخ آن در «نرخ ارز» آماده نشود فروخته نمی‌شود. %s', $currency->title(), $why ?? ''));
    }

    /**
     * Why the plan does not sell now as far as its currency goes, in the owner's words: its rate not usable, or its Toman
     * not yet worked out at the rate now — past the most a price may be, or waiting for the next reading; null while it
     * sells.
     */
    public function planReason(Plan $plan): ?string
    {
        if ($this->sells($plan)) {
            return null;
        }
        $currency = $plan->currency();

        return $this->reason($currency) ?? match ($this->unpriced($plan)) {
            self::UNREADABLE => sprintf(self::WRITE_AGAIN, $currency->title()),
            self::PAST_MOST => sprintf('قیمت این پلن به نرخ الان %s بیشتر از بیشترین قیمت مجاز (%s) می‌شود؛ قیمت‌هایش را کمتر کنید یا ارز قیمتش را عوض کنید، تا آن موقع فروخته نمی‌شود.', $currency->title(), Money::format(PlanRepricer::PRICE_MAX)),
            self::PAST_MOST_GB => sprintf('قیمت هر گیگابایت این پلن به نرخ الان %s بیشتر از %s می‌شود؛ آن را کمتر کنید یا ارز قیمتش را عوض کنید، تا آن موقع فروخته نمی‌شود.', $currency->title(), Money::format(PlanRepricer::GB_PRICE_MAX)),
            default => sprintf('قیمت تومانی این پلن هنوز با نرخ تازه %s حساب نشده است؛ با خواندن بعدی نرخ‌ها حساب می‌شود و تا آن موقع فروخته نمی‌شود.', $currency->title()),
        };
    }

    /**
     * Why the plan's Toman cannot be worked out at its currency's rate though it is usable — its prices as written
     * unreadable (UNREADABLE), or past the most a price may be at the rate now (PAST_MOST; its price per GB alone,
     * PAST_MOST_GB) —; null when they can (or for Toman, or while the rate is not usable: its own refusal).
     */
    private function unpriced(Plan $plan): ?string
    {
        $currency = $plan->currency();
        $now = $currency->isBase() ? null : $this->now($currency);
        if ($now === null) {
            return null;
        }
        $base = $plan->basePrices();
        if ($base === null) {
            return self::UNREADABLE;
        }

        $toman = PlanRepricer::inToman($base, $currency, ...$now);

        return match (true) {
            PlanRepricer::fits($toman) => null,
            PlanRepricer::fits(['gb_price' => null] + $toman) => self::PAST_MOST_GB,
            default => self::PAST_MOST,
        };
    }
}

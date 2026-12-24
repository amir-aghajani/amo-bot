<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Services;

use App\Core\Database\ChangeFeed;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Rates\Contracts\PricingRateListener;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Support\Converter;
use App\Modules\Settings\Services\Settings;
use App\Support\Money;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * Keeps the Toman of plans priced in another currency what their prices as written come to (`rates.listeners`): told a
 * currency's pricing rate and the owner's rounding step after every reading of the rates, it works out again — in every
 * shop at once, agents' too — each plan in that currency last priced at another rate or step (or never), in one read,
 * and writes its Toman only where they move, stamping the rate and step it priced at (`priced_rate`, `priced_step`) so
 * the next call passes it by — and a plan sells only once stamped at the rate now (SellingCurrencies::sells()). The
 * writes go in one transaction, each a compare-and-swap on what was read (a save of the plan meanwhile wins, and is
 * priced as it saves), by the query builder, quietly (ChangeFeed::quietly(): no `updated_at`, no panel told). A row it
 * cannot price — its prices as written unreadable, a conversion that fails — is logged and the rest go on; one whose
 * Toman would pass PRICE_MAX (a price per GB, GB_PRICE_MAX) is left unstamped (so not sold) and logged once until it
 * fits again (`catalog.over_cap`, the main shop's). Never throws: it runs under the rates' lock, and what it missed is
 * made good at the next call.
 *
 * A special price that no longer stays below the price once rounded is written as it comes, and logged as it stops:
 * Plan::firstPurchasePrice() and agentPrice() pass it by until it is below again; a save refuses it (PlanService). A
 * usage plan's price per GB («قیمت هر گیگابایت», `gb_price`) is worked out with the rest, to whole Toman (a customer's
 * GB multiply it, as an extra's unit): while its currency's rate is not usable the last one stands, and is charged.
 */
final class PlanRepricer implements PricingRateListener
{
    /** The most a plan's Toman may come to: what its columns keep. */
    public const PRICE_MAX = '999999999999';

    /**
     * The most a usage plan's price per GB may come to in Toman: the most the shop's «پرداخت به ازای مصرف» amounts are
     * (a GB priced past it would charge nothing for most of a GB's bytes at a time).
     */
    public const GB_PRICE_MAX = MeteringSettings::AMOUNT_MOST;

    /** The plans whose Toman would pass PRICE_MAX, by id, told once until they fit: a setting of the main shop. */
    private const OVER_CAP = 'catalog.over_cap';

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Settings $settings,
        private readonly ChangeFeed $feed,
        private readonly LoggerInterface $logger,
    ) {}

    public function pricingRateChanged(Currency $currency, string $rate, int $roundingStep): void
    {
        try {
            $moved = $this->reprice($currency, $rate, $roundingStep);
            if ($moved > 0) {
                $this->logger->info('Plans priced in {currency} worked out again at {rate}: {count} changed', ['currency' => $currency->value, 'rate' => $rate, 'count' => $moved]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Plans priced in {currency} could not be worked out again: {message}', ['currency' => $currency->value, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * `$base` (a plan's prices as written in `$currency`) in Toman at `$rate`, each rounded up to `$step` — but the price per
     * GB, rounded up to whole Toman — (Converter::toToman()), as Money keeps them.
     *
     * @param array{price: string, first_purchase_price: string|null, agent_price: string|null, gb_price: string|null} $base
     * @return array{price: string, first_purchase_price: string|null, agent_price: string|null, gb_price: string|null}
     */
    public static function inToman(array $base, Currency $currency, string $rate, int $step): array
    {
        $toman = static fn(?string $amount, int $step): ?string => $amount === null ? null : Converter::toToman($amount, $currency, $rate, $step);

        return [
            'price' => (string) $toman($base['price'], $step),
            'first_purchase_price' => $toman($base['first_purchase_price'], $step),
            'agent_price' => $toman($base['agent_price'], $step),
            'gb_price' => $toman($base['gb_price'], 1),
        ];
    }

    /**
     * Whether `$toman` (a plan's prices in Toman) all fit their columns — a price per GB (`gb_price`) GB_PRICE_MAX.
     *
     * @param array<string, string|null> $toman
     */
    public static function fits(array $toman): bool
    {
        foreach ($toman as $field => $amount) {
            if ($amount !== null && Money::compare($amount, $field === 'gb_price' ? self::GB_PRICE_MAX : self::PRICE_MAX) > 0) {
                return false;
            }
        }

        return true;
    }

    /** The plans in `$currency` not priced at `$rate` and `$step`, worked out again; how many Toman moved. */
    private function reprice(Currency $currency, string $rate, int $step): int
    {
        return CurrentBot::everywhere(function () use ($currency, $rate, $step): int {
            $stale = Plan::query()
                ->where('price_currency', $currency->value)
                ->where(static fn($priced) => $priced->whereNull('priced_rate')->orWhereNull('priced_step')->orWhere('priced_rate', '<>', $rate)->orWhere('priced_step', '<>', $step))
                ->toBase()
                ->get(['id', 'billing', 'base_prices', 'price', 'first_purchase_price', 'agent_price', 'gb_price', 'priced_rate', 'priced_step']);
            $told = $this->overCap();
            $over = [];
            $moved = $stale->isEmpty() ? 0 : $this->db->transaction(function () use ($stale, $currency, $rate, $step, $told, &$over): int {
                $moved = 0;
                foreach ($stale as $row) {
                    try {
                        $moved += $this->write($row, $currency, $rate, $step, $told, $over) ? 1 : 0;
                    } catch (\Throwable $e) {
                        $this->logger->error('Plan {id} priced in {currency} could not be worked out again: {message}', ['id' => $row->id, 'currency' => $currency->value, 'message' => $e->getMessage(), 'exception' => $e]);
                    }
                }

                return $moved;
            });
            // This currency's plans past the most are those found so now: one that fits again (or was not met) is told again next time.
            $prefix = $currency->value . ':';
            $this->keepOverCap(array_merge(array_values(array_filter($told, static fn(string $key): bool => !str_starts_with($key, $prefix))), $over));

            return $moved;
        });
    }

    /**
     * One plan's row worked out again and written, compared and swapped on what was read; whether its Toman moved. One
     * past PRICE_MAX is left unstamped, noted in `$over` and told unless it was (`$told`, "CODE:id" each).
     *
     * @param list<string> $told
     * @param list<string> $over
     */
    private function write(object $row, Currency $currency, string $rate, int $step, array $told, array &$over): bool
    {
        $id = (int) $row->id;
        $base = (new Plan())->forceFill(['price_currency' => $currency, 'billing' => $row->billing, 'base_prices' => $row->base_prices === null ? null : json_decode((string) $row->base_prices, true)])->basePrices();
        if ($base === null) {
            $this->logger->warning('Plan {id} is priced in {currency} but has no prices written in it that can be read: left as it is', ['id' => $id, 'currency' => $currency->value]);

            return false;
        }
        $toman = self::inToman($base, $currency, $rate, $step);
        if (!self::fits($toman)) {
            $over[] = "{$currency->value}:{$id}";
            if (!in_array("{$currency->value}:{$id}", $told, true)) {
                $this->logger->warning('Plan {id} would cost more Toman than a price may at {rate}: not sold until it fits', ['id' => $id, 'rate' => $rate]);
            }

            return false;
        }

        $kept = static fn(mixed $amount): ?string => $amount === null ? null : Money::normalize((string) $amount);
        $before = ['price' => $kept($row->price), 'first_purchase_price' => $kept($row->first_purchase_price), 'agent_price' => $kept($row->agent_price), 'gb_price' => $kept($row->gb_price)];
        $moves = $toman !== $before;
        $written = $this->feed->quietly(static fn(): int => Plan::query()
            ->whereKey($id)
            ->where('price_currency', $currency->value)
            ->where(static fn($same) => $row->base_prices === null ? $same->whereNull('base_prices') : $same->where('base_prices', $row->base_prices))
            ->where(static fn($same) => $row->priced_rate === null ? $same->whereNull('priced_rate') : $same->where('priced_rate', $row->priced_rate))
            ->where(static fn($same) => $row->priced_step === null ? $same->whereNull('priced_step') : $same->where('priced_step', $row->priced_step))
            ->toBase()
            ->update(($moves ? $toman : []) + ['priced_rate' => $rate, 'priced_step' => $step]));
        if ($written === 1 && $moves) {
            $this->collapsed($id, $before, $toman, $rate);
        }

        return $moves && $written === 1;
    }

    /**
     * A special price that was below the plan's price and is no more once worked out at `$rate`, logged: it counts for
     * nothing until it is below again.
     *
     * @param array<string, string|null> $before
     * @param array<string, string|null> $after
     */
    private function collapsed(int $id, array $before, array $after, string $rate): void
    {
        foreach (['first_purchase_price', 'agent_price'] as $field) {
            $was = $before[$field] !== null && $before['price'] !== null && Money::compare($before[$field], $before['price']) < 0;
            if ($was && $after[$field] !== null && Money::compare($after[$field], $after['price']) >= 0) {
                $this->logger->warning('Plan {id}: its {field} no longer stays below its price at {rate} once rounded; it counts for nothing until it does', ['id' => $id, 'field' => $field, 'rate' => $rate]);
            }
        }
    }

    /** @return list<string> The plans told of as past PRICE_MAX, each "CODE:id" */
    private function overCap(): array
    {
        $kept = $this->settings->get(self::OVER_CAP, [], Bot::MAIN);

        return is_array($kept) ? array_values(array_filter($kept, is_string(...))) : [];
    }

    /** @param list<string> $over Kept when it changed. */
    private function keepOverCap(array $over): void
    {
        sort($over);
        if ($over !== $this->overCap()) {
            $this->settings->set(self::OVER_CAP, $over, Bot::MAIN);
        }
    }
}

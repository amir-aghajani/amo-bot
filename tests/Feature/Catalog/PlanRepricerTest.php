<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Core\Database\ChangeFeed;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\PlanRepricer;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;

/**
 * The repricer (`rates.listeners`): told a currency's pricing rate and the owner's step, it works out again — in one
 * read, in every shop — the plans in that currency priced at another rate or step, writes their Toman only where they
 * move, stamps the rate and step either way, never touches `updated_at` nor the panels' change feed, passes by a plan it
 * cannot price, and never throws.
 */
final class PlanRepricerTest extends DatabaseTestCase
{
    public function testARateThatMovesThePlansTomanRewritesItQuietlyInEveryShop(): void
    {
        $this->manual('100000');
        $main = $this->tether('5.25', '4.99');
        $agentShop = $this->agentBot();
        $theirs = CurrentBot::run($agentShop, fn(): Plan => $this->tether('2.10'));
        $toman = $this->plan(['name' => 'تومانی']);
        Carbon::setTestNow(Carbon::now()->addHour());
        $feed = fn(): int => $this->service(ChangeFeed::class)->versions()['plans'] ?? 0;
        $before = $feed();

        $this->manual('100400');

        $main = Plan::query()->findOrFail($main->id);
        self::assertSame(['528000.00', '501000.00', '100400', 1000], [(string) $main->price, (string) $main->first_purchase_price, $main->priced_rate, $main->priced_step], '527,100 and 500,996 up to the thousand');
        $theirs = Plan::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($theirs->id);
        self::assertSame(['211000.00', '100400'], [(string) $theirs->price, $theirs->priced_rate], "an agent's shop's plan too: the owner's rates");
        self::assertSame('120000.00', (string) Plan::query()->findOrFail($toman->id)->price, 'a Toman plan is no business of it');
        self::assertSame($before, $feed(), 'no panel told');
        self::assertTrue($main->updated_at?->lt(Carbon::now()), 'its updated_at as it was');
    }

    public function testToldTheSameRateAgainItReadsOnceAndWritesNothingAndAMoveRoundingHidesOnlyStampsIt(): void
    {
        $this->manual('100100');
        $plan = $this->tether('5.25', rate: '100100');
        $repricer = $this->service(PlanRepricer::class);

        self::assertSame(['select'], $this->queriesWhile(static fn() => $repricer->pricingRateChanged(Currency::USDT, '100100', 1000)), 'one read, nothing written: idempotent');

        self::assertSame(['select', 'update'], $this->queriesWhile(static fn() => $repricer->pricingRateChanged(Currency::USDT, '100150', 1000)));
        $kept = Plan::query()->findOrFail($plan->id);
        self::assertSame(['526000.00', '100150'], [(string) $kept->price, $kept->priced_rate], '525,525 and 525,787.5 are both 526,000: only the stamp moves');
        self::assertSame(['select'], $this->queriesWhile(static fn() => $repricer->pricingRateChanged(Currency::USDT, '100150', 1000)), 'then passed by');

        self::assertSame(['select', 'update'], $this->queriesWhile(static fn() => $repricer->pricingRateChanged(Currency::USDT, '100150', 10000)), 'the step is told with the rate');
        self::assertSame(['530000.00', 10000], [(string) Plan::query()->findOrFail($plan->id)->price, Plan::query()->findOrFail($plan->id)->priced_step]);
    }

    public function testAPlanItCannotPriceIsPassedByAndLoggedNeverThrown(): void
    {
        $logs = $this->logs();
        $this->manual('100000');
        $broken = $this->tether('5.25');
        Plan::query()->whereKey($broken->id)->toBase()->update(['base_prices' => null, 'priced_rate' => null]);
        $huge = $this->tether('9000000.00');
        Plan::query()->whereKey($huge->id)->toBase()->update(['priced_rate' => null]);

        $this->service(PlanRepricer::class)->pricingRateChanged(Currency::USDT, '200000000', 1000);

        self::assertSame(['525000.00', null], [(string) Plan::query()->findOrFail($broken->id)->price, Plan::query()->findOrFail($broken->id)->priced_rate], 'no prices written in its currency: left as it is');
        self::assertNull(Plan::query()->findOrFail($huge->id)->priced_rate, 'past the most a price may be: left as it is');
        self::assertTrue($logs->hasWarningThatContains('has no prices written in it'));
        self::assertSame(['525000.00', null], [(string) Plan::query()->findOrFail($broken->id)->price, Plan::query()->findOrFail($broken->id)->priced_rate], 'and stays unstamped: not sold');
        self::assertTrue($logs->hasWarningThatContains('would cost more Toman than a price may'));
    }

    public function testARowThatFailsIsLoggedAndTheRestAreStillWorkedOutInOneTransaction(): void
    {
        $logs = $this->logs();
        $this->manual('100000');
        $first = $this->tether('5.25');
        $second = $this->tether('2.10');
        $unreadable = $this->tether('3.00');
        Plan::query()->whereKey($unreadable->id)->toBase()->update(['base_prices' => json_encode(['price' => '5.2e1', 'first_purchase_price' => null, 'agent_price' => null])]);
        $plans = $this->db()->getTablePrefix() . 'plans';
        $this->db()->statement("CREATE TRIGGER refuse_first BEFORE UPDATE ON {$plans} WHEN OLD.id = {$first->id} BEGIN SELECT RAISE(ABORT, 'refused here'); END");
        $began = 0;

        $this->whileListening(TransactionBeginning::class, static function () use (&$began): void {
            ++$began;
        }, fn() => $this->service(PlanRepricer::class)->pricingRateChanged(Currency::USDT, '110000', 1000));

        self::assertSame('231000.00', (string) Plan::query()->findOrFail($second->id)->price, 'the next one worked out all the same');
        self::assertSame('100000', Plan::query()->findOrFail($first->id)->priced_rate, 'the one that failed left as it was');
        self::assertTrue($logs->hasErrorThatContains('could not be worked out again'));
        self::assertTrue($logs->hasWarningThatContains('no prices written in it that can be read'), 'a price kept as "5.2e1" reads as none');
        self::assertSame(1, $began, 'every write in one transaction');
    }

    public function testAPlanPastTheMostIsToldOnceUntilItFitsAgain(): void
    {
        $logs = $this->logs();
        $this->manual('100000');
        $huge = $this->tether('9000000.00');
        $repricer = $this->service(PlanRepricer::class);
        $told = static fn(): int => count(array_filter($logs->getRecords(), static fn($record): bool => str_contains($record->message, 'would cost more Toman')));

        $repricer->pricingRateChanged(Currency::USDT, '200000000', 1000);
        $repricer->pricingRateChanged(Currency::USDT, '200000000', 1000);
        $repricer->pricingRateChanged(Currency::USDT, '210000000', 1000);
        self::assertSame(1, $told(), 'once for the episode');
        self::assertSame('100000', Plan::query()->findOrFail($huge->id)->priced_rate, 'left at the rate it was priced at: not sold at the rate now');

        $repricer->pricingRateChanged(Currency::USDT, '100000', 1000);
        $repricer->pricingRateChanged(Currency::USDT, '200000000', 1000);
        self::assertSame(2, $told(), 'fitting in between ended it: told again');
    }

    public function testASpecialPriceThatStopsBelowThePriceIsLogged(): void
    {
        $logs = $this->logs();
        $this->manual('100000');
        $plan = $this->tether('5.00', '4.95');
        self::assertSame('495000.00', (string) $plan->first_purchase_price);

        $this->service(PlanRepricer::class)->pricingRateChanged(Currency::USDT, '100000', 10000);

        self::assertSame(['500000.00', '500000.00'], [(string) Plan::query()->findOrFail($plan->id)->price, (string) Plan::query()->findOrFail($plan->id)->first_purchase_price]);
        self::assertTrue($logs->hasWarningThatContains('no longer stays below its price'), 'the owner may hear of it');
        self::assertNull(Plan::query()->findOrFail($plan->id)->firstPurchasePrice(), 'it counts for nothing meanwhile');
    }

    public function testASaveMadeMeanwhileWinsOverWhatItRead(): void
    {
        $this->manual('100000');
        $plan = $this->tether('5.25');
        $saved = false;
        // Between its read and its write, the owner saves new prices (as PlanService prices them).
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use ($plan, &$saved): void {
            if (!$saved && str_starts_with(strtolower(ltrim($query->sql)), 'select') && str_contains($query->sql, 'priced_rate')) {
                $saved = true;
                Plan::query()->whereKey($plan->id)->toBase()->update(['base_prices' => json_encode(['price' => '6.00', 'first_purchase_price' => null, 'agent_price' => null]), 'price' => '600000.00']);
            }
        }, fn() => $this->service(PlanRepricer::class)->pricingRateChanged(Currency::USDT, '110000', 1000));

        self::assertSame(['600000.00', '100000'], [(string) Plan::query()->findOrFail($plan->id)->price, Plan::query()->findOrFail($plan->id)->priced_rate], 'its write found the row changed: nothing written over it');
    }

    /** A plan of the current shop in Tether, saved as the plan form saves one at `$rate`. */
    private function tether(string $price, ?string $first = null, string $rate = '100000'): Plan
    {
        $toman = PlanRepricer::inToman(['price' => $price, 'first_purchase_price' => $first, 'agent_price' => null, 'gb_price' => null], Currency::USDT, $rate, 1000);

        return $this->plan(['price_currency' => Currency::USDT, 'base_prices' => ['price' => $price, 'first_purchase_price' => $first, 'agent_price' => null], 'priced_rate' => $rate, 'priced_step' => 1000] + $toman);
    }

    /** Tether priced by hand at `$rate` Toman, rounded up to the thousand. */
    private function manual(string $rate): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => $rate]], 'rounding_step' => 1000]);
    }

    /**
     * The kind of each statement `$work` ran on `plans`.
     *
     * @param \Closure(): mixed $work
     * @return list<string>
     */
    private function queriesWhile(\Closure $work): array
    {
        $kinds = [];
        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$kinds): void {
            if (str_contains($query->sql, 'plans')) {
                $kinds[] = strtolower((string) strtok(ltrim($query->sql), ' '));
            }
        }, $work);

        return $kinds;
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Rates;

use App\Core\Scheduling\Budget;
use App\Core\Support\FileLock;
use App\Core\Support\Sleeper;
use App\Modules\Catalog\Services\SellingCurrencies;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateStatus;
use App\Modules\Rates\Exceptions\CurrencyUnavailableException;
use App\Modules\Rates\Exceptions\RateRefusedException;
use App\Modules\Rates\Models\ExchangeRate;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Services\RateSettings;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Rates\Support\Converter;
use App\Modules\Rates\Tasks\UpdateRatesTask;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Telegram\Reports\Topic;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Tests\DatabaseTestCase;
use Tests\Fakes\RecordingRateListener;
use Tests\Support\FakeRates;

/**
 * The rates as a run reads and keeps them, against every state a currency's rate can be in — none, waiting for the owner,
 * accepted, held, too old — and every turn a run can take: a good read, a jump past the spike bound, a source that gives
 * nothing, the owner accepting a rate or changing the settings. A first rate stands only once two sources agree or the
 * owner accepts it; then the pricing rate follows the live rate past the threshold, a jump is held with the accepted rate
 * standing until it is too old — when a first rate is needed again —, a manual rate is the owner's number as it is. Each
 * source is asked once a run, only when needed; the report group is told once an episode; the listeners are told every
 * usable currency's pricing rate after every run and every change.
 */
final class RateUpdaterTest extends DatabaseTestCase
{
    private FakeRates $sources;

    private RecordingRateListener $listener;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 16:35:00', 'UTC'));
        $this->sources = $this->outgoingFake(FakeRates::class);
        $this->listener = new RecordingRateListener();
        $this->listening($this->listener);
        $this->reportGroup();
    }

    public function testNothingIsAskedOrReadWhileNoCurrencyIsOn(): void
    {
        $this->db()->enableQueryLog();
        $this->service(UpdateRatesTask::class)->run();

        self::assertSame([], $this->sources->calls());
        self::assertSame([], array_filter(array_column($this->db()->getQueryLog(), 'query'), static fn(string $sql): bool => str_contains($sql, 'exchange_')), 'its tables untouched');
        self::assertSame([], $this->listener->told);
        self::assertFalse($this->rates()->usable(Currency::USDT));
        self::assertSame(RateStatus::Off, $this->rates()->state(Currency::USDT)->status);
    }

    public function testAFirstRateTwoSourcesAgreeOnStandsAtOnce(): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]);
        self::assertSame([], $this->listener->told, 'switched on with no rate: nothing to tell');

        $this->updater()->run();

        $state = $this->rates()->state(Currency::USDT);
        self::assertSame([RateStatus::Fresh, '296112', '296112', 'wallex'], [$state->status, $state->liveRate, $state->pricingRate, $state->source], 'Wallex first; Nobitex 295,480 within 3%');
        self::assertSame('296112', $this->rates()->pricingRate(Currency::USDT));
        self::assertSame('1481000.00', $this->toman('5.00', Currency::USDT), '1,480,560 up to the thousand');
        self::assertSame('296112', $this->rates()->paymentRate(Currency::USDT), 'what a payment in it is converted at: no markup set');
        self::assertSame([['USDT 296112'], [1000]], [$this->listener->told, $this->listener->steps], 'its pricing rate and the rounding step');
        self::assertSame([['accepted', '296112', 'wallex']], $this->history());
        self::assertSame(0, $this->errorReports(), 'nothing to tell');
    }

    public function testAFirstRateOneSourceAloneWaitsForTheOwnerWhoAcceptsIt(): void
    {
        $this->configure(['USD' => ['enabled' => true, 'sources' => ['sarfe']]]);

        $this->updater()->run();
        $this->updater()->run();

        $state = $this->rates()->state(Currency::USD);
        self::assertSame([RateStatus::Waiting, '290600', 'sarfe'], [$state->status, $state->heldRate, $state->heldSource], 'Sarfe\'s money has no last price: the middle of its two');
        self::assertFalse($this->rates()->usable(Currency::USD));
        self::assertNull($this->rates()->pricingRate(Currency::USD));
        self::assertStringContainsString('فقط منبع Sarfe نرخ داد', (string) $state->reason);
        self::assertSame(1, $this->errorReports(), 'told once, not every run');
        self::assertStringContainsString('اولین نرخ «دلار آمریکا» منتظر تایید شماست', $this->lastReport());
        try {
            $this->service(SellingCurrencies::class)->wholeToman('5', Currency::USD);
            self::fail('a dollar price became Toman at no accepted rate');
        } catch (CurrencyUnavailableException $e) {
            self::assertSame('قیمت این مورد به دلار آمریکا است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.', $e->getMessage());
            self::assertSame(RateStatus::Waiting, $e->state->status);
        }
        self::assertSame([], $this->listener->told, 'a currency not usable is never told');

        $this->updater()->accept(Currency::USD, '290600');

        $state = $this->rates()->state(Currency::USD);
        self::assertSame([RateStatus::Fresh, '290600', '290600', 'sarfe', null], [$state->status, $state->liveRate, $state->pricingRate, $state->source, $state->heldRate]);
        self::assertSame(['USD 290600'], $this->listener->told);
        self::assertSame([['waiting', '290600', 'sarfe'], ['accepted', '290600', 'sarfe']], $this->history());
    }

    public function testFirstRatesThatDisagreeWaitWithBoth(): void
    {
        $this->tether('nobitex:rls', '3200000');
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]);

        $this->updater()->run();

        $state = $this->rates()->state(Currency::USDT);
        self::assertSame([RateStatus::Waiting, '296112'], [$state->status, $state->heldRate], '320,000 is 8% off');
        self::assertStringContainsString('منبع‌ها با هم نمی‌خوانند: والکس ۲۹۶٬۱۱۲ تومان، نوبیتکس ۳۲۰٬۰۰۰ تومان', (string) $state->lastError);
    }

    public function testThePricingRateFollowsOnlyAMoveOfTheThresholdFromItself(): void
    {
        $this->accepted('296112');

        $this->tether('wallex', '297500');
        $this->tick();
        self::assertSame(['297500', '296112'], $this->live(), 'a 0.47% move: the live rate alone');

        $this->tether('wallex', '298950');
        $this->tick();
        self::assertSame(['298950', '296112'], $this->live(), '0.958% from the pricing rate: still under 1%');

        $this->tether('wallex', '299100');
        $this->tick();
        self::assertSame(['299100', '299100'], $this->live(), '1.009%: prices follow');
        self::assertSame(['USDT 296112', 'USDT 296112', 'USDT 299100'], $this->listener->told, 'told the pricing rate in force after every run');
    }

    public function testDriftPastTheThresholdFromThePricingRateMovesIt(): void
    {
        $this->accepted('296112');

        foreach (['297800', '299500'] as $last) {
            $this->tether('wallex', $last);
            $this->tick();
        }

        self::assertSame(['299500', '299500'], $this->live(), '0.57%, then 1.14% from the pricing rate: it follows the second, though each step was under 1%');
        self::assertSame(['USDT 296112', 'USDT 299500'], $this->listener->told);
        self::assertSame(['live', 'live', 'pricing'], array_column(array_slice($this->history(), 1), 0));
    }

    public function testAThresholdOfZeroFollowsEveryMove(): void
    {
        $this->accepted('296112', ['threshold' => '0']);

        $this->tether('wallex', '296113');
        $this->tick();

        self::assertSame(['296113', '296113'], $this->live());
        self::assertSame(['pricing'], array_values(array_diff(array_column(array_slice($this->history(), 1), 0), ['live'])));
        $this->tick();
        self::assertCount(2, array_filter($this->history(), static fn(array $row): bool => $row[0] === 'live' || $row[0] === 'pricing'), 'the same rate again moves nothing');
    }

    public function testASpikeIsHeldTheAcceptedRateStandsAndTheOwnerMayAcceptIt(): void
    {
        $this->owned('wallex', '296112');
        $readAt = $this->row()->fetched_at;

        $this->tether('wallex', '360000');
        $this->tick();
        $this->tick();

        $state = $this->rates()->state(Currency::USDT);
        self::assertSame([RateStatus::Held, '296112', '296112', '360000'], [$state->status, $state->liveRate, $state->pricingRate, $state->heldRate], '21.6% off: held');
        self::assertTrue($state->usable(), 'the accepted rate still sells');
        self::assertEquals($readAt, $this->row()->fetched_at, 'the accepted rate\'s time is not moved by a held read');
        self::assertSame(1, $this->errorReports(), 'told once a hold');
        self::assertStringContainsString('نرخ تازه «تتر» نگه داشته شد', $this->lastReport());
        self::assertStringContainsString('فاصله: ۲۱٫۶ درصد', $this->lastReport());
        self::assertSame(['USDT 296112', 'USDT 296112'], $this->listener->told, 'the accepted rate, still in force');

        $this->refused(fn() => $this->updater()->accept(Currency::USDT, '340000'), 409, 'نرخ پیشنهادی همین حالا عوض شد؛ صفحه را تازه کنید و نرخ تازه را ببینید.');
        $this->updater()->accept(Currency::USDT, '360000.000');

        self::assertSame(['360000', '360000'], $this->live());
        self::assertSame(RateStatus::Fresh, $this->rates()->state(Currency::USDT)->status);
        self::assertSame('USDT 360000', $this->lastTold());
        $this->refused(fn() => $this->updater()->accept(Currency::USDT, '360000'), 422, 'نرخی برای پذیرفتن نیست؛ صفحه را تازه کنید.');
    }

    /** @return iterable<string, array{string, string, string}> What Wallex says of Tether's 296,112, how far off its alert says it is, and the rate it tells */
    public static function wildRates(): iterable
    {
        yield 'a thousand times up' => ['296112000', '۹۹٬۹۰۰ درصد', '۲۹۶٬۱۱۲٬۰۰۰ تومان'];
        yield 'in Rial' => ['2961120', '۹۰۰ درصد', '۲٬۹۶۱٬۱۲۰ تومان'];
        yield 'a tenth' => ['29611.2', '۹۰ درصد', '۲۹٬۶۱۱٫۲ تومان'];
        yield 'a thousandth' => ['296.112', '۹۹٫۹ درصد', '۲۹۶٫۱۱۲ تومان'];
        yield 'nearly nothing' => ['0.00000001', '۱۰۰ درصد', '۰٫۰۰۰۰۰۰۰۱ تومان'];
    }

    /** A rate wildly off, up or down: held run after run, prices worked out at the accepted one all the while, one alert. */
    #[DataProvider('wildRates')]
    public function testARateWildlyOffIsHeldAndToldOnceWhilePricesStand(string $rate, string $distance, string $told): void
    {
        $this->accepted('296112');

        $this->tether('wallex', $rate);
        for ($run = 0; $run < 5; $run++) {
            $this->tick();
            self::assertSame([RateStatus::Held, '296112', '296112'], [$this->rates()->state(Currency::USDT)->status, ...$this->live()]);
            self::assertSame('1481000.00', $this->toman('5', Currency::USDT), 'five Tether cost what they did');
        }

        self::assertSame(['USDT 296112'], array_values(array_unique($this->listener->told)), 'no plan is worked out at it');
        self::assertSame(1, $this->errorReports(), 'told once');
        self::assertStringContainsString("فاصله: {$distance}", $this->lastReport());
        self::assertStringContainsString("نرخ تازه: {$told}", $this->lastReport());
    }

    /** @return iterable<string, array{mixed}> What Wallex says in place of a price */
    public static function noPrices(): iterable
    {
        yield 'zero' => ['0'];
        yield 'below zero' => ['-296112'];
        yield 'blank' => [''];
        yield 'nothing' => [null];
        yield 'words' => ['NaN'];
        yield 'a dash' => ['-'];
        yield 'a list' => [[]];
        yield 'yes' => [true];
    }

    /** What is no price is none: never a rate of nothing nor one held — the next source is asked, and else the last stands. */
    #[DataProvider('noPrices')]
    public function testWhatIsNoPriceIsNoRateAndTheNextSourceIsAsked(mixed $said): void
    {
        $this->accepted('296112');
        $this->sources->edit('wallex', static function (array $json) use ($said): array {
            // Every side of its book: one left would be the price in the last trade's place.
            foreach ($json['result']['symbols']['USDTTMN']['stats'] as $name => $value) {
                $json['result']['symbols']['USDTTMN']['stats'][$name] = $said;
            }

            return $json;
        });

        $this->tick();
        $state = $this->rates()->state(Currency::USDT);
        self::assertSame([RateStatus::Fresh, '295480', 'nobitex', null], [$state->status, $state->liveRate, $state->source, $state->heldRate]);

        $this->sources->down('nobitex:rls');
        $this->tick();
        $state = $this->rates()->state(Currency::USDT);
        self::assertSame([RateStatus::Fresh, '295480', '296112', null], [$state->status, $state->liveRate, $state->pricingRate, $state->heldRate], 'no source has one: the last good rate stands');
        self::assertSame('1481000.00', $this->toman('5', Currency::USDT));
    }

    public function testAHeldRateAcceptedAsShownTakesTheOneARunReadSinceWithinTheAgreement(): void
    {
        $this->owned('wallex', '296112');
        $this->tether('wallex', '400000');
        $this->tick();
        $shown = (string) $this->rates()->state(Currency::USDT)->heldRate;

        $this->tether('wallex', '400100');
        $this->tick();
        $this->updater()->accept(Currency::USDT, $shown);

        self::assertSame(['400100', '400100'], $this->live(), 'the screen showed 400,000; the run read 400,100 since, 0.03% off: the rate as it is now');
        self::assertSame('accepted', $this->history()[array_key_last($this->history())][0]);
    }

    public function testAHeldRateEndsWhenTheRateComesBack(): void
    {
        $this->owned('wallex', '296112');
        $this->tether('wallex', '360000');
        $this->tick();

        $this->tether('wallex', '297000');
        $this->tick();

        $state = $this->rates()->state(Currency::USDT);
        self::assertSame([RateStatus::Fresh, '297000', null], [$state->status, $state->liveRate, $state->heldRate]);
        self::assertFalse($this->row()->held_alerted, 'the episode over');
    }

    public function testAJumpIsHeldWhicheverSourceGaveItThoughAnotherMightBeWithinTheBound(): void
    {
        $this->accepted('296112');
        $calls = count($this->sources->calls());

        $this->tether('wallex', '360000');
        $this->tick();

        $state = $this->rates()->state(Currency::USDT);
        self::assertSame([RateStatus::Held, '296112', '360000', 'wallex'], [$state->status, $state->liveRate, $state->heldRate, $state->heldSource], 'a fallback that lags would sell on at the old rate unseen: held, the owner told');
        self::assertSame(['GET https://api.wallex.ir/v1/markets'], array_slice($this->sources->calls(), $calls), 'Nobitex not asked');
        self::assertSame(1, $this->errorReports());
    }

    public function testARampOfStepsEachWithinTheBoundIsHeldOnceItPassesTheBoundFromTheWindowsStart(): void
    {
        $this->accepted('296112');

        foreach (['355000', '425000'] as $step) {
            $this->tether('wallex', $step);
            $this->tick();
        }

        $state = $this->rates()->state(Currency::USDT);
        self::assertSame([RateStatus::Held, '355000', '425000'], [$state->status, $state->liveRate, $state->heldRate], '+19.9%, then +19.7% from it but +43.5% from 296,112, the rate the window began at');
        self::assertStringContainsString('💱 نرخ پذیرفته‌شده: ۲۹۶٬۱۱۲ تومان — فاصله: ۴۳٫۵ درصد', $this->lastReport());

        // Read every hour for seven at 355,000: past the window, the rate it begins at is the one in force then.
        $this->tether('wallex', '355000');
        for ($hour = 0; $hour < 7; $hour++) {
            $this->tick();
            Carbon::setTestNow(Carbon::now()->addHour());
        }
        $this->tether('wallex', '400000');
        $this->tick();
        self::assertSame([RateStatus::Fresh, '400000'], [$this->rates()->state(Currency::USDT)->status, $this->live()[0]], '+12.7% from 355,000, the rate in force when the window began');
    }

    public function testTheThresholdBoundIsInclusive(): void
    {
        $this->owned('wallex', '296112');

        $this->tether('wallex', '299073.11');
        $this->tick();
        self::assertSame(['299073.11', '296112'], $this->live(), '0.99999…% from the pricing rate');
        $this->tether('wallex', '299073.12');
        $this->tick();
        self::assertSame(['299073.12', '299073.12'], $this->live(), 'exactly 1%: prices follow');
    }

    public function testTheSpikeBoundIsInclusive(): void
    {
        $this->owned('wallex', '296112');

        $this->tether('wallex', '355334.41');
        $this->tick();
        self::assertSame(RateStatus::Held, $this->rates()->state(Currency::USDT)->status, '20.0000034% past the live rate: held');
        $this->tether('wallex', '355334.4');
        $this->tick();
        self::assertSame([RateStatus::Fresh, '355334.4'], [$this->rates()->state(Currency::USDT)->status, $this->live()[0]], 'exactly 20%: no spike');
    }

    public function testTwoSourcesExactlyTheAgreementApartAgree(): void
    {
        $this->tether('nobitex:rls', '2872286.3');
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]);
        $this->tick();
        self::assertSame(RateStatus::Waiting, $this->rates()->state(Currency::USDT)->status, '287,228.63 is 3.0000034% under 296,112');

        $this->tether('nobitex:rls', '2872286.4');
        $this->tick();
        self::assertSame([RateStatus::Fresh, '296112'], [$this->rates()->state(Currency::USDT)->status, $this->live()[1]], 'exactly 3%: they agree');
    }

    public function testARunAsksEachCurrencysFirstSourceHoweverShortTheSchedulersTurn(): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['wallex']], 'BTC' => ['enabled' => true, 'sources' => ['nobitex']]]);
        $budget = $this->service(Budget::class);
        $budget->turn(0.0);

        try {
            $this->service(UpdateRatesTask::class)->run();
        } finally {
            $budget->turn(null);
        }

        self::assertEqualsCanonicalizing(['GET https://api.wallex.ir/v1/markets', 'GET https://apiv2.nobitex.ir/market/stats?dstCurrency=rls'], $this->sources->calls(), 'a turn of no time, as a run of many shops gives it: both still asked');
        self::assertSame(['296112', '13809260132'], [$this->rates()->state(Currency::USDT)->heldRate, $this->rates()->state(Currency::BTC)->heldRate]);
    }

    public function testARateTooOldStopsSellingAndOnceBackNeedsAFirstRateAgain(): void
    {
        $this->owned('wallex', '296112');
        $this->sources->down('wallex');

        Carbon::setTestNow(Carbon::now()->addHours(5));
        $this->tick();
        self::assertSame(RateStatus::Fresh, $this->rates()->state(Currency::USDT)->status, 'five hours: still within six');
        self::assertSame('منبع والکس جواب نداد.', $this->rates()->state(Currency::USDT)->lastError);
        self::assertSame(['USDT 296112'], $this->listener->told, 'still usable: told');
        $this->listener->clear();

        Carbon::setTestNow(Carbon::now()->addMinutes(65));
        $this->tick();
        $this->tick();
        $state = $this->rates()->state(Currency::USDT);
        self::assertSame(RateStatus::Stale, $state->status);
        self::assertFalse($this->rates()->usable(Currency::USDT));
        self::assertNull($this->rates()->pricingRate(Currency::USDT));
        self::assertSame('296112', $state->pricingRate, 'kept for the owner to see');
        self::assertSame([], $this->listener->told, 'too old: never told');

        $reports = $this->errorTexts();
        self::assertCount(2, $reports, 'the rate too old, then its source down after three runs — each once');
        self::assertStringContainsString('نرخ «تتر» به‌روز نیست', $reports[0]);
        self::assertStringContainsString('❗️ علت: منبع والکس جواب نداد.', $reports[0]);
        self::assertStringContainsString('منبع نرخ «والکس» جواب نمی‌دهد', $reports[1]);
        self::assertStringContainsString('🔁 ۳ بار پشت سر هم', $reports[1]);

        $this->sources->restore('wallex');
        $this->tick();
        $state = $this->rates()->state(Currency::USDT);
        self::assertSame([RateStatus::Waiting, '296112'], [$state->status, $state->heldRate], 'its accepted rate too old to judge a jump by: a first rate again, which one source alone cannot make');
        $reports = $this->errorTexts();
        self::assertCount(4, $reports);
        self::assertStringContainsString('اولین نرخ «تتر» منتظر تایید شماست', $reports[2]);
        self::assertStringContainsString('منبع نرخ «والکس» دوباره جواب می‌دهد', $reports[3]);
    }

    public function testAnAcceptedRateTooOldNeedsAFirstRateAgainEvenWhileHeld(): void
    {
        $this->owned('wallex', '296112');
        $this->tether('wallex', '360000');
        $this->tick();

        Carbon::setTestNow(Carbon::now()->addHours(7));
        $this->tick();

        $state = $this->rates()->state(Currency::USDT);
        self::assertSame([RateStatus::Waiting, '360000'], [$state->status, $state->heldRate], 'held for seven hours: the accepted rate is no reference — the owner\'s');
        self::assertSame(2, $this->errorReports(), 'the hold, and then the first rate waiting (past the cooldown)');
    }

    public function testAFallbackIsAskedOnlyWhenTheSourceBeforeItGivesNothing(): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['nobitex', 'wallex']]]);
        $this->tick();
        self::assertSame('295480', $this->live()[0], 'its first rate: Nobitex, Wallex agreeing');
        $calls = count($this->sources->calls());

        $this->tick();
        self::assertSame(['GET https://apiv2.nobitex.ir/market/stats?dstCurrency=rls'], array_slice($this->sources->calls(), $calls), 'Nobitex alone once accepted');

        $this->sources->down('nobitex:rls');
        $this->tick();
        $state = $this->rates()->state(Currency::USDT);
        self::assertSame(['296112', 'wallex', 'منبع نوبیتکس جواب نداد.'], [$state->liveRate, $state->source, $state->lastError]);
    }

    public function testEachSourceIsAskedOnceARunWhateverItReads(): void
    {
        $this->configure([
            'USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']],
            'BTC' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']],
            'DOGE' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']],
        ]);

        $this->tick();

        self::assertSame(['GET https://api.wallex.ir/v1/markets', 'GET https://apiv2.nobitex.ir/market/stats?dstCurrency=rls'], $this->sources->calls());
        self::assertSame(['13868410175', '13886'], [$this->rates()->state(Currency::BTC)->liveRate, $this->rates()->state(Currency::DOGE)->liveRate]);
    }

    public function testACrossedRateIsKeptToItsLastDecimalAndNeverCrossedWithAnotherSourcesTether(): void
    {
        $this->configure(['BTC' => ['enabled' => true, 'sources' => ['wallex'], 'symbols' => ['wallex' => 'BTCUSDT'], 'side' => 'buy']]);
        $this->tick();
        $this->updater()->accept(Currency::BTC, '13816538634.36');

        self::assertSame('13816538634.36', $this->rates()->pricingRate(Currency::BTC), "Wallex's bid in Tether times its Tether bid, read back as written");
        self::assertSame('1706000.00', $this->toman('0.00012345', Currency::BTC), '1,705,651.69… up to the thousand');

        // Wallex without its own Tether market: its Bitcoin in Tether is no price, and Nobitex's Tether is never used for it.
        $this->sources->edit('wallex', static function (array $json): array {
            unset($json['result']['symbols']['USDTTMN']);

            return $json;
        });
        $this->configure(['BTC' => ['sources' => ['wallex', 'nobitex']]]);
        $this->tick();
        $state = $this->rates()->state(Currency::BTC);
        self::assertSame(['13784099349', 'nobitex', 'منبع والکس برای هیچ‌یک از نمادهای خواسته‌شده قیمتی نداد.'], [$state->liveRate, $state->source, $state->lastError], 'Nobitex\'s own btc-rls, its bid; Wallex priced nothing it was asked');
    }

    public function testAManualRateIsTheOwnersNumberNeverHeldNorOld(): void
    {
        $this->configure(['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '۲۹۰٬۰۰۰', 'markup' => '5']]);

        $state = $this->rates()->state(Currency::USD);
        self::assertSame([RateStatus::Fresh, '290000', '290000', 'manual', null], [$state->status, $state->liveRate, $state->pricingRate, $state->source, $state->staleAt], 'used at the save, its markup not on it');
        self::assertSame(['USD 290000'], $this->listener->told);

        Carbon::setTestNow(Carbon::now()->addDays(30));
        $this->tick();
        self::assertSame(RateStatus::Fresh, $this->rates()->state(Currency::USD)->status, 'a month on: never too old');
        self::assertSame([], $this->sources->calls(), 'nothing asked for it');

        $this->configure(['USD' => ['manual_rate' => '400000']]);
        self::assertSame(['400000', '400000'], [$this->rates()->state(Currency::USD)->liveRate, $this->rates()->pricingRate(Currency::USD)], 'a jump of 38%: the owner\'s, not held');
        self::assertSame(['USD 290000', 'USD 290000', 'USD 400000'], $this->listener->told);
    }

    public function testTheMarkupIsInThePricingRateNeverInWhatIsGuarded(): void
    {
        $this->accepted('296112');

        $this->configure(['USDT' => ['markup' => '2']]);

        self::assertSame('302034.24', $this->rates()->pricingRate(Currency::USDT));
        self::assertSame('296112', $this->rates()->state(Currency::USDT)->liveRate);
        self::assertSame(['USDT 302034.24'], $this->listener->told, 'a markup changes what prices come to');
        $this->tick();
        self::assertSame(RateStatus::Fresh, $this->rates()->state(Currency::USDT)->status, 'the same read is no 2% jump');
        self::assertSame('1511000.00', $this->toman('5', Currency::USDT), '1,510,171.2 up to the thousand');

        $this->configure(['USDT' => ['markup' => '-1.5']]);
        self::assertSame('291670.32', $this->rates()->pricingRate(Currency::USDT), 'below zero takes off');
    }

    public function testTheRoundingStepIsTheOwnersAndToldWithEveryRate(): void
    {
        $this->accepted('296112');
        $this->configure(['BTC' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '13800000000']]);
        $this->listener->clear();

        $this->configure([], ['rounding_step' => 100]);

        self::assertSame('1480600.00', $this->toman('5', Currency::USDT));
        self::assertSame([['USDT 296112', 'BTC 13800000000'], [100, 100]], [$this->listener->told, $this->listener->steps], 'the same rates, another step: told, so prices are rounded anew');
    }

    public function testATgjuQuoteItDatedTooLongAgoIsNoneAndTheRatesAgeCountsFromItsSourcesTime(): void
    {
        $this->configure(['USD' => ['enabled' => true, 'sources' => ['tgju', 'sarfe'], 'side' => 'lower']], ['sources' => ['tgju' => ['base_url' => FakeRates::TGJU]]]);

        $this->tick();
        $state = $this->rates()->state(Currency::USD);
        self::assertSame([RateStatus::Fresh, '290850', 'tgju'], [$state->status, $state->liveRate, $state->source], 'tgju\'s 290,850, Sarfe\'s lower 290,500 within 3%');
        self::assertEquals(new \DateTimeImmutable('2026-12-11 22:29:40 UTC'), $state->staleAt, 'six hours from when tgju priced it, not from the read');

        Carbon::setTestNow(Carbon::parse('2026-12-11 17:35:00', 'UTC'));
        $this->sources->edit('tgju', static function (array $json): array {
            $json['data']['price_dollar_rl']['updatedAt'] = '2026-12-11T11:00:00.000Z';

            return $json;
        });
        $this->tick();
        $state = $this->rates()->state(Currency::USD);
        self::assertSame(['290500', 'sarfe'], [$state->liveRate, $state->source], 'tgju\'s price is from 11:00, past six hours: Sarfe\'s');
        self::assertStringContainsString('نرخ منبع tgju (سرور خودتان) برای دلار آمریکا قدیمی بود.', (string) $state->lastError);
    }

    public function testASourceThatAskedToWaitIsLeftAloneUntilThen(): void
    {
        $this->owned('nobitex', '295480');
        $this->sources->answer('nobitex:rls', new Response(429, [], (string) json_encode(['status' => 'failed', 'backOff' => 120])));
        $this->updater()->run();
        $calls = count($this->sources->calls());

        Carbon::setTestNow(Carbon::now()->addSeconds(60));
        $this->updater()->run();
        self::assertCount($calls, $this->sources->calls(), 'within its two minutes: not asked');
        self::assertSame('منبع نوبیتکس این بار پرسیده نشد.', $this->rates()->state(Currency::USDT)->lastError);

        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        $this->sources->restore('nobitex:rls');
        $this->updater()->run();
        self::assertCount($calls + 1, $this->sources->calls());
        self::assertSame(0, $this->updater()->health()['nobitex']['failures'], 'answered: counted from naught again');
    }

    public function testAListenerThatFailsIsLoggedAndTheOthersAreStillTold(): void
    {
        $other = new RecordingRateListener();
        $this->listening(new RecordingRateListener(fails: true), $other);
        $logs = $this->logs();

        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]);
        $this->tick();

        self::assertSame(['USDT 296112'], $other->told);
        self::assertTrue($logs->hasErrorThatContains('A listener of USDT\'s pricing rate failed'));
        self::assertSame(RateStatus::Fresh, $this->rates()->state(Currency::USDT)->status, 'the rate stands');
    }

    public function testTomanIsAlwaysUsableAtOne(): void
    {
        self::assertTrue($this->rates()->usable(Currency::IRT));
        self::assertSame('1', $this->rates()->pricingRate(Currency::IRT));
        self::assertSame(RateStatus::Base, $this->rates()->state(Currency::IRT)->status);
        self::assertSame('1', $this->rates()->paymentRate(Currency::IRT));
        $this->refused(fn() => $this->updater()->accept(Currency::IRT, '1'), 422, 'این ارز در فهرست ارزها نیست.');
    }

    public function testARunWaitsForNoOtherAndARefreshAnAcceptanceOrASaveIsRefusedWhileOneIsAtIt(): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]);
        $lock = FileLock::take($this->app()->container()->get('rates.lock'));
        self::assertNotNull($lock);
        $busy = 'نرخ‌ها همین حالا در حال دریافت‌اند؛ چند ثانیه دیگر صفحه را تازه کنید.';

        try {
            $this->updater()->run();
            self::assertSame([], $this->sources->calls(), 'the task leaves it to the run at it');
            $this->refused(fn() => $this->updater()->refresh(), 409, $busy);
            $this->refused(fn() => $this->updater()->accept(Currency::USDT, '296112'), 409, $busy);
            $this->refused(fn() => $this->updater()->configure(['currencies' => ['USDT' => ['markup' => '3']]]), 409, $busy);
            self::assertSame('0', $this->service(RateSettings::class)->read()->currency(Currency::USDT)->markup, 'nothing saved: a save waits for a run, and is refused when it never ends');
        } finally {
            $lock->release();
        }

        $this->updater()->refresh();
        self::assertSame(RateStatus::Fresh, $this->rates()->state(Currency::USDT)->status);
    }

    public function testTheHistoryIsKeptAFewDays(): void
    {
        $this->accepted('296112');
        $this->tether('wallex', '297000');

        Carbon::setTestNow(Carbon::now()->addDays(RateUpdater::HISTORY_DAYS)->addMinute());
        $this->tick();

        self::assertSame([['accepted', '297000', 'wallex']], $this->history(), 'the first rate of four days ago gone; the accepted one too old, a first rate again — the two sources agree');
    }

    /**
     * USDT on Wallex then Nobitex, accepted at `$rate` read from `$source`, with the global settings `$global`; the
     * listener's record emptied.
     *
     * @param array<string, mixed> $global
     */
    private function accepted(string $rate, array $global = [], string $source = 'wallex'): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => [$source, $source === 'wallex' ? 'nobitex' : 'wallex']]], $global);
        $this->tick();
        self::assertSame([$rate, $rate], $this->live());
        $this->listener->clear();
    }

    /** USDT on `$source` alone: its first rate waits, and the owner accepts it at `$rate`; the records emptied. */
    private function owned(string $source, string $rate): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => [$source]]]);
        $this->tick();
        $this->updater()->accept(Currency::USDT, $rate);
        self::assertSame([$rate, $rate], $this->live());
        $this->listener->clear();
        ReportMessage::query()->delete();
    }

    /**
     * The settings saved as the owner's screen saves them.
     *
     * @param array<string, array<string, mixed>> $currencies
     * @param array<string, mixed> $global
     */
    private function configure(array $currencies, array $global = []): void
    {
        $this->updater()->configure(['currencies' => $currencies] + $global);
    }

    /** A run, five minutes after the last: as the task runs. */
    private function tick(): void
    {
        $this->updater()->run();
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
    }

    /** Tether's last price on `$source` ('wallex' in Toman, 'nobitex:rls' in Rial). */
    private function tether(string $source, string $last): void
    {
        $this->sources->edit($source, static function (array $json) use ($source, $last): array {
            if ($source === 'wallex') {
                $json['result']['symbols']['USDTTMN']['stats']['lastPrice'] = $last;
            } else {
                $json['stats']['usdt-rls']['latest'] = $last;
            }

            return $json;
        });
    }

    /** @return array{string|null, string|null} Tether's live and pricing rates as kept */
    private function live(): array
    {
        $row = $this->row();

        return [$row->live_rate, $row->pricing_rate];
    }

    private function row(): ExchangeRate
    {
        return ExchangeRate::query()->whereKey(Currency::USDT->value)->firstOrFail();
    }

    private function lastTold(): ?string
    {
        return $this->listener->told === [] ? null : $this->listener->told[array_key_last($this->listener->told)];
    }

    /** @return list<array{string, string, string|null}> Every change kept, oldest first: [event, rate, source] */
    private function history(): array
    {
        return array_map(static fn(object $row): array => [(string) $row->event, (string) $row->rate, $row->source], $this->db()->table('exchange_rate_history')->orderBy('id')->get()->all());
    }

    private function errorReports(): int
    {
        return ReportMessage::query()->where('topic', Topic::Errors->value)->count();
    }

    /** @return list<string> */
    private function errorTexts(): array
    {
        return array_values(ReportMessage::query()->where('topic', Topic::Errors->value)->orderBy('id')->pluck('text')->all());
    }

    private function lastReport(): string
    {
        return (string) ReportMessage::query()->where('topic', Topic::Errors->value)->latest('id')->value('text');
    }

    private function refused(\Closure $work, int $status, string $message): void
    {
        try {
            $work();
            self::fail("Not refused: {$message}");
        } catch (RateRefusedException $e) {
            self::assertSame([$status, $message], [$e->status(), $e->getMessage()]);
        }
    }

    /** What a plan's price in `$currency` comes to now: at its pricing rate, up to the owner's step. */
    private function toman(string $amount, Currency $currency): string
    {
        [$rate, $step] = $this->service(SellingCurrencies::class)->now($currency) ?? self::fail('the currency is not usable');

        return Converter::toToman($amount, $currency, $rate, $step);
    }

    private function rates(): ExchangeRates
    {
        return $this->service(ExchangeRates::class);
    }

    private function updater(): RateUpdater
    {
        return $this->service(RateUpdater::class);
    }

    /** The updater built with `$listeners` as the listeners the container gives it, the task with it. */
    private function listening(RecordingRateListener ...$listeners): void
    {
        $container = $this->app()->container();
        $this->swap(RateUpdater::class, new RateUpdater(
            $container->get('rates.drivers'),
            $this->service(RateSettings::class),
            $this->service(ExchangeRates::class),
            $this->service(Settings::class),
            $this->service(ShopReports::class),
            $this->db(),
            $this->service(Sleeper::class),
            $this->service(LoggerInterface::class),
            array_values($listeners),
            $container->get('rates.lock'),
        ), UpdateRatesTask::class);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature\Rates;

use App\Core\Exceptions\ValidationException;
use App\Core\Support\Sleeper;
use App\Modules\Bots\Models\Bot;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateStatus;
use App\Modules\Rates\Exceptions\RateRefusedException;
use App\Modules\Rates\Models\ExchangeRate;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Services\RateSettings;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Rates\Tasks\UpdateRatesTask;
use App\Modules\Settings\Models\Setting;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Telegram\Reports\Topic;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;
use Tests\DatabaseTestCase;
use Tests\Fakes\RecordingRateListener;
use Tests\Support\FakeRates;

/**
 * A run as a whole, and the owner's changes between runs: the listeners told every usable currency's pricing rate and
 * the rounding step after every run and every change — so a call that failed, or a step that died, is made good at the
 * next run — and never a currency switched off or not usable; one currency's failure no other's; the settings read anew
 * at every run; a currency's first source asked before any fallback, the most needed first; a source's time read in UTC
 * and none ahead of the clock; the report group told of a flap once in a while. And the owner's rules: a first rate again
 * after the manual rate or a long rest, an acceptance as it stands now — never of a currency switched off.
 */
final class RateRunsTest extends DatabaseTestCase
{
    private FakeRates $sources;

    private RecordingRateListener $listener;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 16:35:00', 'UTC'));
        $this->sources = $this->outgoingFake(FakeRates::class);
        $this->listener = new RecordingRateListener();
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
            [$this->listener],
            $container->get('rates.lock'),
        ), UpdateRatesTask::class);
        $this->reportGroup();
    }

    public function testOneCurrencysFailureCostsNoOtherItsRateNorItsTelling(): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']], 'BTC' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]);
        $this->tick();
        $this->listener->clear();
        $logs = $this->logs();

        $this->tether('300000');
        // BTC's step fails (here a row that is no decimal; live, a database error, a report refused).
        ExchangeRate::query()->whereKey('BTC')->update(['live_rate' => 'garbage']);
        $this->tick();

        self::assertSame(['300000', '300000'], $this->rate(Currency::USDT), 'USDT moved past the threshold');
        self::assertContains('USDT 300000', $this->listener->told, 'and was told, though BTC\'s step failed after it');
        self::assertTrue($logs->hasErrorThatContains('The rates could not do the rate of BTC'));
        self::assertSame(0, $this->updater()->health()['wallex']['failures'], 'the sources\' health still kept');
    }

    public function testAListenerThatFailedIsToldAgainAtTheNextRun(): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]);
        $this->tick();
        $this->tether('300000');
        $this->listener->clear();

        $this->listener->fails = true;
        $this->tick();
        $this->listener->fails = false;
        $this->tick();

        self::assertSame(['USDT 300000'], $this->listener->told, 'the repricer that failed learns the rate in force at the next run');
    }

    public function testACurrencySwitchedOffIsNeverToldAndSwitchedOnAgainIs(): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]);
        $this->tick();
        $this->configure(['USDT' => ['enabled' => false]]);
        $this->listener->clear();

        $this->configure(['USDT' => ['markup' => '5']]);
        $this->tick();
        self::assertSame([], $this->listener->told, 'off: nothing told, its markup or a run');

        $this->configure(['USDT' => ['enabled' => true]]);
        self::assertSame(['USDT 310917.6'], $this->listener->told, 'on again: told at once, the markup in it');
    }

    public function testEveryRunReadsTheSettingsAsTheyAreNow(): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '250000']]);
        // This process read the settings; another (the owner's save in a web request) changed them since.
        $kept = Setting::query()->where('bot_id', Bot::MAIN)->where('key', RateSettings::KEY)->firstOrFail();
        $value = json_decode((string) $kept->getRawOriginal('value'), true);
        $value['currencies']['USDT']['manual_rate'] = '260000';
        Setting::query()->whereKey($kept->getKey())->update(['value' => json_encode($value)]);

        $this->tick();

        self::assertSame(['260000', '260000'], $this->rate(Currency::USDT), 'the owner\'s 260,000, never the 250,000 this process had read');
    }

    public function testEachCurrencysFirstSourceIsAskedBeforeAnyFallbackTheMostNeededFirst(): void
    {
        $this->configure([
            'USD' => ['enabled' => true, 'sources' => ['sarfe']],
            'USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']],
            'BTC' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']],
        ]);

        $this->tick();

        self::assertSame(['GET https://api.wallex.ir/v1/markets', 'GET https://sarfe.erfjab.com/api/prices', 'GET https://apiv2.nobitex.ir/market/stats?dstCurrency=rls'], $this->sources->calls(), 'Wallex (two currencies\' first), then Sarfe (one\'s), then Nobitex, a fallback');
    }

    public function testASourceTimeAheadOfTheClockOrPastWhatIsKeptIsNoTime(): void
    {
        $this->configure(['USD' => ['enabled' => true, 'sources' => ['tgju', 'sarfe']]], ['sources' => ['tgju' => ['base_url' => FakeRates::TGJU]]]);
        foreach (['2026-12-11T16:45:00Z' => 'ten minutes ahead', '2040-01-01T00:00:00Z' => 'past 2038'] as $time => $what) {
            $this->sources->edit('tgju', static function (array $json) use ($time): array {
                $json['data']['price_dollar_rl']['updatedAt'] = $time;

                return $json;
            });
            ExchangeRate::query()->delete();
            $this->tick();
            $state = $this->rates()->state(Currency::USD);
            self::assertSame([RateStatus::Fresh, null], [$state->status, $state->sourceTime], $what);
        }
    }

    public function testATimeWithAnOffsetIsKeptInUtc(): void
    {
        $this->sources->edit('tgju', static function (array $json): array {
            $json['data']['price_dollar_rl']['updatedAt'] = '2026-12-11T11:29:40-05:00';

            return $json;
        });
        $this->configure(['USD' => ['enabled' => true, 'sources' => ['tgju', 'sarfe']]], ['sources' => ['tgju' => ['base_url' => FakeRates::TGJU]]]);
        $this->tick();

        $state = $this->rates()->state(Currency::USD);
        self::assertSame(['2026-12-11T16:29:40+00:00', '2026-12-11T22:29:40+00:00'], [$state->sourceTime?->format(DATE_ATOM), $state->staleAt?->format(DATE_ATOM)], 'six minutes old, too old six hours on');
    }

    public function testAnAcceptedRateIsDatedWhenItsSourcePricedIt(): void
    {
        $this->sources->edit('tgju', static function (array $json): array {
            $json['data']['price_dollar_rl']['updatedAt'] = '2026-12-11T16:05:00Z';

            return $json;
        });
        $this->configure(['USD' => ['enabled' => true, 'sources' => ['tgju']]], ['sources' => ['tgju' => ['base_url' => FakeRates::TGJU]]]);
        $this->tick();

        $this->updater()->accept(Currency::USD, '290850');

        self::assertSame('2026-12-11T22:05:00+00:00', $this->rates()->state(Currency::USD)->staleAt?->format(DATE_ATOM), 'priced at 16:05, read at 16:35: too old six hours from 16:05');
    }

    public function testAHeldRateThatFlapsIsToldOnceInTheCooldown(): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]);
        $this->tick();
        foreach (['400000', '296112', '400000', '296112'] as $last) {
            $this->tether($last);
            $this->tick();
        }
        self::assertSame(1, $this->errorReports(), 'two holds twenty minutes apart: one alert');

        Carbon::setTestNow(Carbon::now()->addHours(RateUpdater::ALERT_COOLDOWN_HOURS));
        $this->tether('296200');
        $this->tick();
        $this->tether('400000');
        $this->tick();
        self::assertSame(2, $this->errorReports(), 'a hold past the cooldown: told');
    }

    public function testASourceThatFlapsIsToldDownAndUpOnceInTheCooldown(): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]);
        $this->tick();
        for ($cycle = 0; $cycle < 2; $cycle++) {
            $this->sources->down('wallex');
            $this->tick();
            $this->tick();
            $this->tick();
            $this->sources->restore('wallex');
            $this->tick();
        }

        self::assertSame(2, $this->errorReports(), 'down and up once, not every twenty minutes');
    }

    public function testASourceThatPricedNothingAskedIsAFailure(): void
    {
        $this->configure(['TON' => ['enabled' => true, 'sources' => ['sarfe']]]);
        $this->sources->edit('sarfe', static fn(array $json): array => array_change_key_case($json, CASE_LOWER));

        for ($run = 0; $run < RateUpdater::FAILURES_ALERT; $run++) {
            $this->tick();
        }

        self::assertSame(RateUpdater::FAILURES_ALERT, $this->updater()->health()['sarfe']['failures']);
        self::assertStringContainsString("منبع نرخ «\u{200F}\u{2068}Sarfe\u{2069}» جواب نمی‌دهد", (string) ReportMessage::query()->where('topic', Topic::Errors->value)->latest('id')->value('text'));
    }

    public function testATetherSymbolOfACurrencySwitchedOffAsksNothing(): void
    {
        $this->configure(['BTC' => ['symbols' => ['nobitex' => 'btc-usdt']], 'USDT' => ['enabled' => true, 'sources' => ['nobitex']]]);

        $this->tick();

        self::assertSame(['GET https://apiv2.nobitex.ir/market/stats?dstCurrency=rls'], $this->sources->calls(), 'Bitcoin is off: no Tether call for it');
    }

    public function testFromTheManualRateToASourceIsAFirstRateAgain(): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '250000']]);
        $this->configure(['USDT' => ['sources' => ['wallex']]]);
        self::assertSame(RateStatus::Missing, $this->rates()->state(Currency::USDT)->status, 'the manual rate given up: no rate to sell at');

        $this->tick();

        $state = $this->rates()->state(Currency::USDT);
        self::assertSame([RateStatus::Waiting, '296112'], [$state->status, $state->heldRate], 'one source alone: the owner\'s to accept');
        self::assertFalse($this->rates()->usable(Currency::USDT));
    }

    public function testSwitchedOnAgainAfterLongerThanTheMaxAgeIsAFirstRateAgain(): void
    {
        $this->configure(['USDT' => ['enabled' => true, 'sources' => ['wallex']]]);
        $this->tick();
        $this->updater()->accept(Currency::USDT, '296112');
        $this->configure(['USDT' => ['enabled' => false]]);

        Carbon::setTestNow(Carbon::now()->addDays(2));
        $this->tether('330000');
        $this->configure(['USDT' => ['enabled' => true]]);
        $this->tick();

        self::assertSame([RateStatus::Waiting, '330000'], [$this->rates()->state(Currency::USDT)->status, $this->rates()->state(Currency::USDT)->heldRate], 'not judged against a rate two days old');
    }

    public function testACurrencySwitchedOffCannotHaveARateAccepted(): void
    {
        $this->configure(['USD' => ['enabled' => true, 'sources' => ['sarfe']]]);
        $this->tick();
        $this->configure(['USD' => ['enabled' => false]]);

        try {
            $this->updater()->accept(Currency::USD, '290600');
            self::fail('accepted while off');
        } catch (RateRefusedException $e) {
            self::assertSame([422, 'این ارز خاموش است؛ اول آن را در «نرخ ارز» روشن کنید.'], [$e->status(), $e->getMessage()]);
        }
        self::assertSame(RateStatus::Waiting, ExchangeRate::query()->whereKey('USD')->firstOrFail()->status);
    }

    public function testTheMaxAgeIsAtLeastTwiceTheTasksInterval(): void
    {
        $this->service(Settings::class)->set('schedule.update_rates.minutes', 45, Bot::MAIN);

        try {
            $this->updater()->configure(['max_age_hours' => 1]);
            self::fail('a max age of an hour with a run every 45 minutes was kept');
        } catch (ValidationException $e) {
            self::assertSame(['max_age_hours' => ['حداکثر عمر نرخ باید دست‌کم دو برابر فاصله اجرای «به‌روزرسانی نرخ ارز» باشد که الان هر 45 دقیقه اجرا می‌شود.']], $e->errors());
        }
        $this->updater()->configure(['max_age_hours' => 2]);
        self::assertSame(2, $this->service(RateSettings::class)->read()->maxAgeHours);
    }

    /**
     * @param array<string, array<string, mixed>> $currencies
     * @param array<string, mixed> $global
     */
    private function configure(array $currencies, array $global = []): void
    {
        $this->updater()->configure(['currencies' => $currencies] + $global);
    }

    private function tick(): void
    {
        $this->updater()->run();
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
    }

    private function tether(string $last): void
    {
        $this->sources->edit('wallex', static function (array $json) use ($last): array {
            $json['result']['symbols']['USDTTMN']['stats']['lastPrice'] = $last;

            return $json;
        });
    }

    /** @return array{string|null, string|null} The currency's live and pricing rates as kept */
    private function rate(Currency $currency): array
    {
        $row = ExchangeRate::query()->whereKey($currency->value)->firstOrFail();

        return [$row->live_rate, $row->pricing_rate];
    }

    private function errorReports(): int
    {
        return ReportMessage::query()->where('topic', Topic::Errors->value)->count();
    }

    private function rates(): ExchangeRates
    {
        return $this->service(ExchangeRates::class);
    }

    private function updater(): RateUpdater
    {
        return $this->service(RateUpdater::class);
    }
}

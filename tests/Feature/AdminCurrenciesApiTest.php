<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Admin\Api\CurrenciesController;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateStatus;
use App\Modules\Rates\Models\ExchangeRate;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Services\RateUpdater;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;

/**
 * The currencies a price form offers (`GET /api/{panel}/currencies`): Toman first and always usable at one, then every
 * foreign currency of the catalog, usable or not — why not in the owner's words, never a reason while it is usable (a
 * rate held past the spike bound stands at the accepted one) —, the pricing rate with the owner's markup in it, and the
 * owner's rounding step; the same in an agent's panel, the owner's rates serving every shop — why one is not usable said
 * plainly there, never in the owner's words.
 */
final class AdminCurrenciesApiTest extends HttpTestCase
{
    /** What a currency switched off is, in the owner's words (ExchangeRates::OFF). */
    private const OFF = 'این ارز در «نرخ ارز» روشن نیست.';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 16:35:00', 'UTC'));
        $this->loginAsAdmin();
    }

    public function testTomanFirstThenEveryCurrencyOffUntilSwitchedOn(): void
    {
        $answer = $this->currencies();

        self::assertSame(array_map(static fn(Currency $currency): string => $currency->value, Currency::catalog()), array_column($answer['currencies'], 'code'), 'IRT first, then the catalog in its order');
        self::assertSame(['code' => 'IRT', 'name' => 'تومان', 'symbol' => 'IRT', 'scale' => 0, 'usable' => true, 'reason' => null, 'pricing_rate' => '1'], $answer['currencies'][0]);
        self::assertSame(['code' => 'BTC', 'name' => 'بیت‌کوین', 'symbol' => 'BTC', 'scale' => 8, 'usable' => false, 'reason' => self::OFF, 'pricing_rate' => null], $this->currency($answer, 'BTC'));
        self::assertSame(['$', 2], [$this->currency($answer, 'USD')['symbol'], $this->currency($answer, 'USD')['scale']]);
        self::assertSame(1000, $answer['rounding_step'], "the owner's step by default");
    }

    public function testAUsableCurrencyCarriesItsPricingRateWithTheMarkupAndTheOwnersStep(): void
    {
        $this->service(RateUpdater::class)->configure([
            'currencies' => ['USDT' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']],
            'rounding_step' => 100,
        ]);
        $this->rate(Currency::USD, ['live_rate' => '290000', 'pricing_rate' => '290000', 'source' => 'sarfe', 'fetched_at' => Carbon::now()->subHour()], markup: '1.5');

        $answer = $this->currencies();

        self::assertSame(['usable' => true, 'reason' => null, 'pricing_rate' => '100000'], $this->facts($answer, 'USDT'), 'a manual rate, as it is');
        self::assertSame(['usable' => true, 'reason' => null, 'pricing_rate' => '294350'], $this->facts($answer, 'USD'), 'the markup in it, as prices take it');
        self::assertSame(100, $answer['rounding_step']);
    }

    public function testARateHeldIsUsableWithoutAReasonWhileAWaitingOrStaleOneSaysWhy(): void
    {
        $this->rate(Currency::USD, ['live_rate' => '290000', 'pricing_rate' => '290000', 'source' => 'sarfe', 'fetched_at' => Carbon::now()->subHour(), 'status' => RateStatus::Held, 'held_rate' => '400000', 'held_source' => 'sarfe', 'held_at' => Carbon::now()]);
        $this->rate(Currency::EUR, ['status' => RateStatus::Waiting, 'held_rate' => '340000', 'held_source' => 'sarfe', 'held_at' => Carbon::now(), 'last_error' => 'منبع دوم نرخی نداد.']);
        $this->rate(Currency::GBP, ['live_rate' => '390000', 'pricing_rate' => '390000', 'source' => 'sarfe', 'fetched_at' => Carbon::now()->subHours(7)]);

        $answer = $this->currencies();

        self::assertSame(['usable' => true, 'reason' => null, 'pricing_rate' => '290000'], $this->facts($answer, 'USD'), 'held: the accepted rate stands');
        $waiting = $this->facts($answer, 'EUR');
        self::assertSame([false, null], [$waiting['usable'], $waiting['pricing_rate']]);
        self::assertStringStartsWith('اولین نرخ این ارز منتظر تایید شماست.', (string) $waiting['reason']);
        $stale = $this->facts($answer, 'GBP');
        self::assertSame([false, null], [$stale['usable'], $stale['pricing_rate']]);
        self::assertStringContainsString('به‌روز نشده است', (string) $stale['reason'], 'older than six hours');
    }

    public function testAnAgentsPanelReadsTheOwnersRatesWhyOneIsNotUsableSaidPlainly(): void
    {
        $this->service(RateUpdater::class)->configure([
            'currencies' => ['USDT' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']],
            'rounding_step' => 10000,
        ]);
        $this->rate(Currency::EUR, ['status' => RateStatus::Waiting, 'held_rate' => '340000', 'held_source' => 'sarfe', 'held_at' => Carbon::now()]);
        $this->loginAsAgent($this->agentBot());

        $answer = $this->decode($this->get('/api/agent/currencies'));

        self::assertSame(['usable' => true, 'reason' => null, 'pricing_rate' => '100000'], $this->facts($answer, 'USDT'));
        self::assertSame(['usable' => false, 'reason' => CurrenciesController::AGENT_OFF, 'pricing_rate' => null], $this->facts($answer, 'USD'), 'not the owner\'s «روشن نیست»');
        self::assertSame(['usable' => false, 'reason' => CurrenciesController::AGENT_WAITING, 'pricing_rate' => null], $this->facts($answer, 'EUR'), 'never «منتظر تایید شماست»');
        self::assertSame(10000, $answer['rounding_step']);
    }

    /** @return array<string, mixed> */
    private function currencies(): array
    {
        $response = $this->get('/api/admin/currencies');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response);
    }

    /**
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private function currency(array $answer, string $code): array
    {
        foreach ($answer['currencies'] as $currency) {
            if ($currency['code'] === $code) {
                return $currency;
            }
        }
        self::fail("no {$code}");
    }

    /**
     * @param array<string, mixed> $answer
     * @return array{usable: mixed, reason: mixed, pricing_rate: mixed}
     */
    private function facts(array $answer, string $code): array
    {
        $currency = $this->currency($answer, $code);

        return ['usable' => $currency['usable'], 'reason' => $currency['reason'], 'pricing_rate' => $currency['pricing_rate']];
    }

    /**
     * `$currency` switched on with Sarfe for its source (and `$markup`), its row as given.
     *
     * @param array<string, mixed> $row
     */
    private function rate(Currency $currency, array $row, string $markup = '0'): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => [$currency->value => ['enabled' => true, 'sources' => ['sarfe'], 'markup' => $markup]]]);
        ExchangeRate::query()->updateOrCreate(['currency' => $currency->value], $row);
        $this->service(ExchangeRates::class)->forget();
    }
}

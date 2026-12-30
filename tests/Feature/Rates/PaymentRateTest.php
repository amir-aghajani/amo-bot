<?php

declare(strict_types=1);

namespace Tests\Feature\Rates;

use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Services\RateUpdater;
use Illuminate\Support\Carbon;
use Tests\DatabaseTestCase;
use Tests\Support\FakeRates;

/**
 * The rate a payment in a currency is converted at, and an exact price in it is worth (ExchangeRates::paymentRate()):
 * the pricing rate without the owner's markup — which raises what is priced in the currency, never lowers what a payment
 * in it asks —; "1" for Toman; none while the currency is not usable.
 */
final class PaymentRateTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 16:35:00', 'UTC'));
        $this->outgoingFake(FakeRates::class);
    }

    public function testItIsThePricingRateWithoutTheMarkup(): void
    {
        $updater = $this->service(RateUpdater::class);
        $rates = $this->service(ExchangeRates::class);
        // The dollar from Sarfe and tgju, which agree on its first rate: 290,600 Toman.
        $updater->configure(['sources' => ['tgju' => ['base_url' => FakeRates::TGJU]], 'currencies' => ['USD' => ['enabled' => true, 'sources' => ['sarfe', 'tgju']]]]);
        $updater->run();
        self::assertSame(['290600', '290600'], [$rates->pricingRate(Currency::USD), $rates->paymentRate(Currency::USD)]);

        $updater->configure(['currencies' => ['USD' => ['markup' => '5']]]);
        self::assertSame('305130', $rates->pricingRate(Currency::USD), 'prices in dollars come to 5% more Toman');
        self::assertSame('290600', $rates->paymentRate(Currency::USD), 'a payment in dollars is converted at the rate itself');

        $updater->configure(['currencies' => ['USD' => ['markup' => '-3']]]);
        self::assertSame('290600', $rates->paymentRate(Currency::USD), 'a markup below zero neither');

        $updater->configure(['currencies' => ['USD' => ['enabled' => false]]]);
        self::assertNull($rates->paymentRate(Currency::USD), 'switched off: none');
        self::assertNull($rates->paymentRate(Currency::EUR), 'never read: none');
        self::assertSame('1', $rates->paymentRate(Currency::IRT));
    }

    /** The accepted rate stands over one held back for the owner's word, but it is no worth of the currency once that one is lower. */
    public function testARateIsTrustedUnlessALowerOneIsHeldBack(): void
    {
        $updater = $this->service(RateUpdater::class);
        $rates = $this->service(ExchangeRates::class);
        $sources = $this->outgoingFake(FakeRates::class);
        $updater->configure(['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]]);
        $seen = [];
        foreach (['296112', '200000', '400000', '290000'] as $last) {
            $sources->edit('wallex', static function (array $json) use ($last): array {
                $json['result']['symbols']['USDTTMN']['stats']['lastPrice'] = $last;

                return $json;
            });
            $updater->run();
            $seen[] = [$rates->state(Currency::USDT)->heldRate, $rates->paymentRate(Currency::USDT), $rates->trustedRate(Currency::USDT)];
        }
        self::assertSame([[null, '296112', '296112'], ['200000', '296112', null], ['400000', '296112', '296112'], [null, '290000', '290000']], $seen);

        $updater->configure(['currencies' => ['USDT' => ['enabled' => false]]]);
        self::assertSame([null, null, '1'], [$rates->trustedRate(Currency::USDT), $rates->trustedRate(Currency::EUR), $rates->trustedRate(Currency::IRT)], 'none where a payment has none');
    }

    public function testAManualRateIsItsOwn(): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '101500.50']]]);

        self::assertSame('101500.5', $this->service(ExchangeRates::class)->paymentRate(Currency::USDT));
    }
}

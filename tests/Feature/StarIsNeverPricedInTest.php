<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Catalog\Forms\CurrencyChoice;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Models\ExchangeRate;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Services\RateUpdater;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\HttpTestCase;

/**
 * The Telegram Star (XTR) is a currency a payment may be asked in and nothing else: every way in an owner sends a
 * currency's code through refuses it as it refuses a code of no currency — a plan's prices, the extras' and the
 * builder's list, the rates —, it has no rate, and the API's description names it for a payment alone.
 */
final class StarIsNeverPricedInTest extends HttpTestCase
{
    private const PLAN = ['name' => 'یک ماهه', 'price' => '120000', 'duration_days' => '30', 'traffic_gb' => '30', 'ip_limit' => '2', 'is_active' => true, 'servers' => []];

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('doors')]
    public function testAPriceOrARateInStarsIsRefusedUnderItsField(string $method, string $path, array $body, string $field, string $why, bool $described): void
    {
        // Where the description lists the codes it has not the Star's, so no panel sends it: unchecked().
        $response = ($described ? $this : $this->unchecked())->json($method, "/api/admin{$path}", $body);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame([$why], $this->decode($response)['errors'][$field] ?? null, 'refused as no currency of the catalog, not for its rate');
        self::assertSame([0, 0], [Plan::query()->count(), ExchangeRate::query()->where('currency', 'XTR')->count()], 'nothing kept');
    }

    /** @return iterable<string, array{string, string, array<string, mixed>, string, string, bool}> The last: whether the description lets the request by */
    public static function doors(): iterable
    {
        yield 'a plan\'s currency' => ['POST', '/plans', ['price_currency' => 'XTR'] + self::PLAN, 'price_currency', CurrencyChoice::REFUSED, false];
        yield 'a plan\'s currency in small letters' => ['POST', '/plans', ['price_currency' => 'xtr'] + self::PLAN, 'price_currency', CurrencyChoice::REFUSED, false];
        yield 'a plan\'s fixed price' => ['POST', '/plans', ['fixed_prices' => ['XTR' => '5']] + self::PLAN, 'fixed_prices.XTR', 'قیمت ثابت فقط به ارزهای «نرخ ارز» نوشته می‌شود، نه به تومان.', true];
        yield 'the extras\' currency' => ['PUT', '/bot/settings/extras', ['extras_currency' => 'XTR'], 'extras_currency', CurrencyChoice::REFUSED, false];
        yield 'the builder\'s currency' => ['PUT', '/bot/settings/custom_services', ['custom_currency' => 'XTR'], 'custom_currency', CurrencyChoice::REFUSED, false];
        yield 'a rate\'s settings' => ['PATCH', '/rates/settings', ['currencies' => ['XTR' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '1300']]], 'currencies.XTR', 'ارز XTR در فهرست ارزها نیست.', true];
        yield 'a rate accepted' => ['POST', '/rates/accept', ['currency' => 'XTR', 'rate' => '1300'], 'currency', 'این ارز در فهرست ارزها نیست.', true];
    }

    /** A rates form that says what it was opened on is compared before it is checked: the Star has no settings to compare. */
    public function testARateInStarsIsRefusedTooWhenTheFormSaysWhatItWasOpenedOn(): void
    {
        $response = $this->patchJson('/api/admin/rates/settings', [
            'currencies' => ['XTR' => ['enabled' => true]],
            'opened' => ['values' => ['currencies' => ['XTR' => ['enabled' => false]]]],
        ]);

        self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(['currencies.XTR'], array_keys($this->decode($response)['errors']));
    }

    public function testAListKeptInStarsReadsAsToman(): void
    {
        $field = new CurrencyChoice('extras_currency', 'extras.currency', static fn(): ?string => null);

        self::assertSame(['IRT', 'USDT'], [$field->cast('XTR'), $field->cast('USDT')]);
        self::assertSame(Currency::USDT, $field->sent(['extras_currency' => 'XTR'], Currency::USDT), 'its prices are read in the currency kept');
    }

    /** With the dollar's rate there, which a Star's worth is worked out from, there is still none to price in it at. */
    public function testItHasNoRate(): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']]]);
        $rates = $this->service(ExchangeRates::class);

        self::assertTrue($rates->usable(Currency::USD));
        self::assertFalse($rates->usable(Currency::XTR));
        self::assertNull($rates->pricingRate(Currency::XTR));
        self::assertNull($rates->paymentRate(Currency::XTR));
        self::assertNotContains('XTR', array_column($this->decode($this->get('/api/admin/rates'))['rates']['currencies'], 'code'));
        self::assertNotContains('XTR', array_column($this->decode($this->get('/api/admin/currencies'))['currencies'], 'code'));
    }

    /** The description's two lists of codes are the enum's: the catalog's for a price, every currency for a payment. */
    public function testTheDescriptionListsTheCatalogForAPriceAndEveryCurrencyForAPayment(): void
    {
        $schemas = self::apiDescription()->components->schemas ?? [];
        $codes = static fn(array $currencies): array => array_map(static fn(Currency $currency): string => $currency->value, $currencies);

        self::assertSame($codes(Currency::catalog()), $schemas['CurrencyCode']->enum);
        self::assertSame($codes(Currency::cases()), $schemas['PaymentCurrencyCode']->enum);
    }
}

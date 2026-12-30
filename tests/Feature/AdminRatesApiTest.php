<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Support\FileLock;
use App\Modules\Bots\Models\Bot;
use App\Modules\Rates\Models\ExchangeRate;
use App\Modules\Rates\Services\RateSettings;
use App\Modules\Settings\Models\Setting;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\HttpTestCase;
use Tests\Support\FakeRates;

/**
 * «نرخ ارز», the owner's, in the main shop: every foreign currency off until switched on, the sources with their forms
 * and symbols; the settings saved a part at a time — each refusal under its field, all at once, nothing kept —; a
 * reading now, a source tried with nothing kept, a held or waiting rate accepted as the owner saw it. An agent has none
 * of it.
 */
final class AdminRatesApiTest extends HttpTestCase
{
    private FakeRates $sources;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 16:35:00', 'UTC'));
        $this->sources = $this->outgoingFake(FakeRates::class);
        $this->loginAsAdmin();
    }

    public function testEveryCurrencyIsOffUntilSwitchedOnWithTheSourcesAndTheirSymbols(): void
    {
        $rates = $this->rates();

        self::assertSame(['USD', 'EUR', 'GBP', 'AED', 'TRY', 'USDT', 'USDC', 'BTC', 'ETH', 'TRX', 'TON', 'LTC', 'DOGE'], array_column($rates['currencies'], 'code'));
        $usdt = $this->currency($rates, 'USDT');
        self::assertSame(['تتر', 'USDT', 2, 'crypto', 'off', false, null], [$usdt['name'], $usdt['symbol'], $usdt['scale'], $usdt['kind'], $usdt['status'], $usdt['usable'], $usdt['live_rate']]);
        self::assertSame(['enabled' => false, 'sources' => ['nobitex', 'wallex', 'sarfe'], 'symbols' => [], 'side' => 'last', 'markup' => '0', 'manual_rate' => null], $usdt['settings'], 'by default the exchanges, then Sarfe');
        self::assertSame(['sarfe'], $this->currency($rates, 'USD')['settings']['sources'], 'money: Sarfe alone prices it');
        $ton = $this->currency($rates, 'TON');
        self::assertSame(['گرام', 'GRAM', ['nobitex', 'wallex', 'sarfe']], [$ton['name'], $ton['symbol'], $ton['settings']['sources']], 'renamed; stored as TON for good');
        self::assertSame(['rounding_step' => 1000, 'threshold' => '1', 'max_age_hours' => 6, 'spike' => '20', 'agreement' => '3'], $rates['settings']);
        self::assertSame(['wallex', 'nobitex', 'tgju', 'sarfe', 'manual'], array_column(array_column($rates['sources'], 'driver'), 'key'));
        $tgju = $rates['sources'][2];
        self::assertSame(['base_url'], array_column($tgju['driver']['fields'], 'name'));
        self::assertSame(['base_url' => ''], $tgju['values']);
        self::assertSame('price_dollar_rl', $tgju['symbols']['USD']);
        self::assertNull($tgju['health']);
        self::assertSame([1, 100, 1000, 10000], $rates['roundings']);
        self::assertSame([], $this->sources->calls(), 'the screen asks no source');
    }

    public function testTheSettingsSaveAPartAtATime(): void
    {
        $saved = $this->decode($this->patchJson('/api/admin/rates/settings', [
            'currencies' => ['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex'], 'symbols' => ['wallex' => ' USDTTMN '], 'side' => 'sell', 'markup' => '۱٫۵']],
            'rounding_step' => '100',
            'threshold' => 0.5,
        ]))['rates'];

        $usdt = $this->currency($saved, 'USDT');
        self::assertSame(['enabled' => true, 'sources' => ['wallex', 'nobitex'], 'symbols' => ['wallex' => 'USDTTMN'], 'side' => 'sell', 'markup' => '1.5', 'manual_rate' => null], $usdt['settings']);
        self::assertSame([100, '0.5'], [$saved['settings']['rounding_step'], $saved['settings']['threshold']]);
        self::assertSame('missing', $usdt['status'], 'switched on, no rate read yet');

        $saved = $this->decode($this->patchJson('/api/admin/rates/settings', ['currencies' => ['USDT' => ['markup' => -2, 'symbols' => ['wallex' => null]]]]))['rates'];
        self::assertSame(['enabled' => true, 'sources' => ['wallex', 'nobitex'], 'symbols' => [], 'side' => 'sell', 'markup' => '-2', 'manual_rate' => null], $this->currency($saved, 'USDT')['settings'], 'the rest as it was; null back to the source\'s own symbol');
        self::assertSame(1, Setting::query()->where('bot_id', Bot::MAIN)->where('key', RateSettings::KEY)->count(), 'one value, the main shop\'s');
    }

    public function testWhatNoRateCouldBeMadeByIsRefusedEveryRefusalAtOnceAndNothingKept(): void
    {
        // Sent as no panel sends it: a switch that is none, an enum's value that is none.
        $response = $this->unchecked()->patchJson('/api/admin/rates/settings', [
            'currencies' => [
                'XYZ' => ['enabled' => true],
                'IRT' => ['enabled' => true],
                'USD' => ['enabled' => true, 'sources' => ['wallex']],
                'EUR' => ['enabled' => true, 'sources' => ['manual']],
                'GBP' => ['enabled' => 'maybe', 'sources' => ['manual', 'sarfe']],
                'AED' => ['enabled' => true, 'sources' => ['sarfe', 'sarfe']],
                'TRY' => ['enabled' => true, 'sources' => ['coinbase']],
                'USDT' => ['enabled' => true, 'sources' => ['tgju'], 'symbols' => ['wallex' => 'USDT TMN', 'manual' => 'x', 'nobitex' => ''], 'side' => 'best', 'markup' => '150', 'manual_rate' => '-5'],
            ],
            'rounding_step' => 500,
            'max_age_hours' => 0,
            'threshold' => '25',
            'spike' => '20',
            'agreement' => '0',
            'sources' => ['tgju' => ['base_url' => 'https://user:pass@prices.example.com'], 'coinbase' => ['x' => 'y']],
        ]);

        self::assertSame(422, $response->getStatusCode());
        self::assertEqualsCanonicalizing([
            'sources.tgju.base_url' => ['آدرس سرور tgju نباید نام کاربری یا رمز داشته باشد.'],
            'sources.coinbase' => ['منبع coinbase در فهرست منبع‌ها نیست.'],
            'currencies.XYZ' => ['ارز XYZ در فهرست ارزها نیست.'],
            'currencies.IRT' => ['ارز IRT در فهرست ارزها نیست.'],
            'currencies.USD.sources' => ['منبع والکس برای دلار آمریکا نمادی ندارد؛ نماد را وارد کنید یا منبع دیگری انتخاب کنید.'],
            'currencies.EUR.manual_rate' => ['نرخ دستی را وارد کنید.'],
            'currencies.GBP.enabled' => ['مقدار این گزینه باید روشن یا خاموش باشد.'],
            'currencies.GBP.sources' => ['نرخ دستی همراه منبع دیگری انتخاب نمی‌شود.'],
            'currencies.AED.sources' => ['هر منبع یک بار در فهرست می‌آید.'],
            'currencies.TRY.sources' => ['منبع coinbase در فهرست منبع‌ها نیست.'],
            'currencies.USDT.symbols.wallex' => ['نماد فقط حرف و رقم لاتین و . _ / - است، حداکثر 64 کاراکتر.'],
            'currencies.USDT.symbols.manual' => ['نرخ دستی نماد ندارد.'],
            'currencies.USDT.symbols.nobitex' => ['نماد را خالی نگذارید؛ برای نماد خود منبع، آن را بردارید.'],
            'currencies.USDT.side' => ['قیمتی که نرخ از آن خوانده می‌شود را از فهرست انتخاب کنید.'],
            'currencies.USDT.markup' => ["افزایش یا کاهش نرخ باید عددی بین \u{2066}-50\u{2069} تا 100 باشد، حداکثر با دو رقم اعشار؛ عدد منفی از نرخ کم می‌کند."],
            'currencies.USDT.manual_rate' => ['نرخ دستی را به تومان برای یک واحد بنویسید: عددی بیشتر از صفر، حداکثر با هشت رقم اعشار.'],
            'currencies.USDT.sources' => ['اول آدرس سرور tgju را در بخش منبع‌ها وارد کنید.'],
            'rounding_step' => ['«گرد کردن قیمت تومانی» را از فهرست انتخاب کنید.'],
            'max_age_hours' => ['حداکثر عمر نرخ باید عددی بین 1 تا 72 ساعت باشد.'],
            'threshold' => ['آستانه تغییر قیمت باید کمتر از حد جهش نرخ باشد؛ وگرنه هر نرخ تازه‌ای که قیمت‌ها را جابه‌جا کند، نگه داشته می‌شود.'],
            'agreement' => ['توافق منبع‌ها برای اولین نرخ باید عددی بین 0.1 تا 20 درصد باشد، حداکثر با دو رقم اعشار.'],
        ], $this->decode($response)['errors']);
        self::assertSame(0, Setting::query()->where('key', RateSettings::KEY)->count(), 'nothing kept');

        $refused = $this->decode($this->patchJson('/api/admin/rates/settings', ['sources' => ['tgju' => ['base_url' => 'ftp://prices.example.com']], 'threshold' => '60']));
        self::assertSame(['آدرس سرور tgju را کامل بنویسید، مثل https://prices.example.com'], $refused['errors']['sources.tgju.base_url']);
        self::assertSame(['آستانه تغییر قیمت باید عددی بین 0 تا 50 درصد باشد، حداکثر با دو رقم اعشار.'], $refused['errors']['threshold']);
    }

    public function testACommaIsReadOnlyBetweenGroupsOfThreeDigitsNeverAsTheDecimalPoint(): void
    {
        $saved = $this->decode($this->patchJson('/api/admin/rates/settings', [
            'currencies' => [
                'BTC' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '13,865,000,000.5'],
                'USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '۲۹۰٬۸۵۰٫۵'],
                'EUR' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '313 500'],
                'USDT' => ['markup' => '۱٫۵'],
            ],
            'rounding_step' => '10,000',
        ]))['rates'];
        self::assertSame(['13865000000.5', '290850.5', '313500', '1.5'], [$this->currency($saved, 'BTC')['settings']['manual_rate'], $this->currency($saved, 'USD')['settings']['manual_rate'], $this->currency($saved, 'EUR')['settings']['manual_rate'], $this->currency($saved, 'USDT')['settings']['markup']], 'a comma, «٬» or a space between groups of three; "." or «٫» the point');
        self::assertSame(10000, $saved['settings']['rounding_step']);

        $refused = $this->patchJson('/api/admin/rates/settings', [
            'currencies' => ['USD' => ['manual_rate' => '95000,5'], 'BTC' => ['manual_rate' => '13865,1'], 'USDT' => ['markup' => '1,5']],
            'threshold' => '0,5',
            'spike' => '۲۰،۵',
            'agreement' => '2,5',
            'max_age_hours' => '6,5',
            'rounding_step' => '1,00',
        ]);
        self::assertSame(422, $refused->getStatusCode());
        $comma = static fn(string $label): array => ["در {$label}، «,» فقط رقم‌ها را سه‌تا سه‌تا جدا می‌کند؛ برای جدا کردن اعشار از «.» یا «٫» استفاده کنید."];
        self::assertEqualsCanonicalizing([
            'currencies.USD.manual_rate' => $comma('نرخ دستی'),
            'currencies.BTC.manual_rate' => $comma('نرخ دستی'),
            'currencies.USDT.markup' => $comma('افزایش یا کاهش نرخ'),
            'threshold' => $comma('آستانه تغییر قیمت'),
            'spike' => $comma('حد جهش نرخ'),
            'agreement' => $comma('توافق منبع‌ها برای اولین نرخ'),
            'max_age_hours' => $comma('حداکثر عمر نرخ'),
            'rounding_step' => $comma('گرد کردن قیمت تومانی'),
        ], $this->decode($refused)['errors'], 'never read as 950,005 or 138,651, nor 15%');
        $rates = $this->rates();
        self::assertSame(['290850.5', '13865000000.5', '1.5'], [$this->currency($rates, 'USD')['settings']['manual_rate'], $this->currency($rates, 'BTC')['settings']['manual_rate'], $this->currency($rates, 'USDT')['settings']['markup']], 'nothing kept');
    }

    public function testCurrenciesOrSourcesThatAreNoObjectAreRefused(): void
    {
        foreach ([['currencies' => [['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '1']]], ['currencies' => 'USDT'], ['sources' => [['base_url' => 'https://x.example']]]] as $sent) {
            $response = $this->unchecked()->patchJson('/api/admin/rates/settings', $sent);
            self::assertSame(422, $response->getStatusCode(), (string) json_encode($sent));
        }
        self::assertSame(['currencies' => ['ارزها را به ازای کد هر ارز بفرستید.']], $this->decode($this->unchecked()->patchJson('/api/admin/rates/settings', ['currencies' => 'USDT']))['errors']);
        self::assertSame(['sources' => ['منبع‌ها را به ازای کلید هر منبع بفرستید.']], $this->decode($this->unchecked()->patchJson('/api/admin/rates/settings', ['sources' => ['x']]))['errors']);
        self::assertSame(0, Setting::query()->where('key', RateSettings::KEY)->count());
    }

    public function testAReadingRunningAllTheWhileRefusesASave(): void
    {
        $lock = FileLock::take($this->app()->container()->get('rates.lock'));
        self::assertNotNull($lock);

        try {
            $response = $this->patchJson('/api/admin/rates/settings', ['threshold' => '2']);
        } finally {
            $lock->release();
        }

        self::assertSame([409, 'نرخ‌ها همین حالا در حال دریافت‌اند؛ چند ثانیه دیگر صفحه را تازه کنید.'], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertSame(0, Setting::query()->where('key', RateSettings::KEY)->count());
    }

    public function testTgjuIsReadFromTheOwnersAddressOnceSaved(): void
    {
        $saved = $this->decode($this->patchJson('/api/admin/rates/settings', [
            'sources' => ['tgju' => ['base_url' => 'https://prices.example.com/']],
            'currencies' => ['EUR' => ['enabled' => true, 'sources' => ['tgju', 'sarfe']]],
        ]))['rates'];
        self::assertSame(['base_url' => 'https://prices.example.com'], $saved['sources'][2]['values']);

        $read = $this->decode($this->postJson('/api/admin/rates/refresh'))['rates'];

        $eur = $this->currency($read, 'EUR');
        self::assertSame(['fresh', '313500', '313500', 'tgju', '2026-12-11T16:29:40+00:00', '2026-12-11T22:29:40+00:00'], [$eur['status'], $eur['live_rate'], $eur['pricing_rate'], $eur['source'], $eur['source_time'], $eur['stale_at']], 'Sarfe\'s 313,450 agrees');
        self::assertSame(0, $read['sources'][2]['health']['failures']);
    }

    public function testAReadingNowIsRefusedWhileAnotherIsAtIt(): void
    {
        $this->patchJson('/api/admin/rates/settings', ['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]]);
        $lock = FileLock::take($this->app()->container()->get('rates.lock'));
        self::assertNotNull($lock);

        try {
            $response = $this->postJson('/api/admin/rates/refresh');
            self::assertSame(409, $response->getStatusCode());
            self::assertSame('نرخ‌ها همین حالا در حال دریافت‌اند؛ چند ثانیه دیگر صفحه را تازه کنید.', $this->decode($response)['message']);
        } finally {
            $lock->release();
        }

        $usdt = $this->currency($this->decode($this->postJson('/api/admin/rates/refresh'))['rates'], 'USDT');
        self::assertSame(['fresh', true, '296112'], [$usdt['status'], $usdt['usable'], $usdt['pricing_rate']]);
    }

    public function testASourceIsTriedWithNothingKept(): void
    {
        $test = $this->decode($this->postJson('/api/admin/rates/test', ['source' => 'nobitex']))['test'];
        self::assertSame(['nobitex', null], [$test['source'], $test['error']]);
        $usdt = array_column($test['quotes'], null, 'currency')['USDT'];
        self::assertSame(['usdt-rls', null, '295480', '295699'], [$usdt['symbol'], $usdt['via'], $usdt['prices']['last'], $usdt['prices']['sell']]);

        $test = $this->decode($this->postJson('/api/admin/rates/test', ['source' => 'tgju', 'values' => ['base_url' => FakeRates::TGJU]]))['test'];
        self::assertSame(['USD', 'EUR', 'GBP', 'AED', 'TRY', 'USDT', 'BTC'], array_column($test['quotes'], 'currency'), 'the address typed, not saved yet');

        $this->sources->answer('sarfe', new Response(502, [], 'Bad gateway'));
        $test = $this->decode($this->postJson('/api/admin/rates/test', ['source' => 'sarfe']))['test'];
        self::assertSame(['منبع Sarfe خطا داد (HTTP 502).', []], [$test['error'], $test['quotes']], 'its failure, in the owner\'s words');

        self::assertSame(0, ExchangeRate::query()->count(), 'no rate kept');
        self::assertNull($this->rates()['sources'][3]['health'], 'nor how it fared');
        self::assertSame(0, Setting::query()->where('key', RateSettings::KEY)->count(), 'nor its address');

        self::assertSame(['values.base_url' => ['آدرس سرور tgju را کامل بنویسید، مثل https://prices.example.com']], $this->decode($this->postJson('/api/admin/rates/test', ['source' => 'tgju', 'values' => ['base_url' => 'prices']]))['errors']);
        self::assertSame('آدرس سرور منبع tgju وارد نشده است.', $this->decode($this->postJson('/api/admin/rates/test', ['source' => 'tgju']))['test']['error']);
        self::assertSame(['source' => ['نرخ دستی را خودتان وارد می‌کنید و چیزی برای تست کردن ندارد.']], $this->decode($this->postJson('/api/admin/rates/test', ['source' => 'manual']))['errors']);
        self::assertSame(['source' => ['این منبع در فهرست منبع‌ها نیست.']], $this->decode($this->postJson('/api/admin/rates/test', ['source' => 'coinbase']))['errors']);
    }

    public function testAWaitingRateIsAcceptedAsTheOwnerSawIt(): void
    {
        $this->patchJson('/api/admin/rates/settings', ['currencies' => ['USD' => ['enabled' => true, 'sources' => ['sarfe'], 'side' => 'higher']]]);
        $usd = $this->currency($this->decode($this->postJson('/api/admin/rates/refresh'))['rates'], 'USD');
        self::assertSame(['waiting', '290700', false], [$usd['status'], $usd['held_rate'], $usd['usable']]);
        self::assertStringContainsString('فقط منبع Sarfe نرخ داد', (string) $usd['reason']);

        $moved = $this->postJson('/api/admin/rates/accept', ['currency' => 'USD', 'rate' => '250000']);
        self::assertSame([409, ['rate' => ['نرخ پیشنهادی همین حالا عوض شد؛ صفحه را تازه کنید و نرخ تازه را ببینید.']]], [$moved->getStatusCode(), $this->decode($moved)['errors']]);
        self::assertSame(['rate' => ['نرخ را همان‌طور که صفحه نشان می‌دهد بفرستید.']], $this->decode($this->postJson('/api/admin/rates/accept', ['currency' => 'USD', 'rate' => 'about 290k']))['errors']);
        self::assertSame(['currency' => ['این ارز در فهرست ارزها نیست.']], $this->decode($this->postJson('/api/admin/rates/accept', ['currency' => 'IRT', 'rate' => '1']))['errors']);

        $usd = $this->currency($this->decode($this->postJson('/api/admin/rates/accept', ['currency' => 'USD', 'rate' => '290650']))['rates'], 'USD');
        self::assertSame(['fresh', true, '290700', '290700', null], [$usd['status'], $usd['usable'], $usd['live_rate'], $usd['pricing_rate'], $usd['held_rate']], '290,650 shown, within the agreement of 290,700: the rate as it is');
        self::assertSame(422, $this->postJson('/api/admin/rates/accept', ['currency' => 'USD', 'rate' => '290700'])->getStatusCode(), 'nothing left to accept');
    }

    public function testAWaitingRateOlderThanTheLimitIsRefused(): void
    {
        $this->patchJson('/api/admin/rates/settings', ['currencies' => ['USD' => ['enabled' => true, 'sources' => ['sarfe']]]]);
        $this->postJson('/api/admin/rates/refresh');
        // Read seven hours ago (the panel's session would not outlive a clock moved on).
        ExchangeRate::query()->whereKey('USD')->update(['held_at' => Carbon::now()->subHours(7)]);

        $response = $this->postJson('/api/admin/rates/accept', ['currency' => 'USD', 'rate' => '290600']);

        self::assertSame([422, 'نرخ پیشنهادی قدیمی است؛ اول «دریافت دوباره» را بزنید.'], [$response->getStatusCode(), $this->decode($response)['message']]);
    }

    public function testItIsTheOwnersAlone(): void
    {
        $this->loginAsAgent($this->agentBot());

        self::assertSame(404, $this->get('/api/agent/rates')->getStatusCode());
        self::assertSame(404, $this->unchecked()->patchJson('/api/agent/rates/settings', ['threshold' => 1])->getStatusCode());
    }

    /** @return array<string, mixed> */
    private function rates(): array
    {
        return $this->decode($this->get('/api/admin/rates'))['rates'];
    }

    /**
     * @param array<string, mixed> $rates
     * @return array<string, mixed>
     */
    private function currency(array $rates, string $code): array
    {
        return array_column($rates['currencies'], null, 'code')[$code];
    }
}

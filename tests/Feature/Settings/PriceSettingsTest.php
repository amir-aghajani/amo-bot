<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Modules\Bots\CurrentBot;
use App\Modules\Settings\Models\Setting;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Settings\Services\PriceSettings;
use App\Modules\Settings\Services\Settings;
use App\Support\Prices\PriceCurrency;
use App\Support\Prices\PriceStyle;
use App\Support\Prices\PriceSurface;
use Tests\HttpTestCase;

/**
 * «نمایش قیمت» (the `prices` group, either panel, each shop its own): by default every place shows full Toman, as
 * Money::format() does; a save is checked field by field and kept, and PriceDisplay — the code's one door to it — reads
 * it at once, in the shop the code runs in. A style kept as the form would not take it reads as its defaults, whole.
 */
final class PriceSettingsTest extends HttpTestCase
{
    private const PATH = '/api/admin/bot/settings/prices';

    /** The group as a save sends it: the custom style on the bot's messages and the web, the main one on its buttons. */
    private const SAVED = [
        'price_custom_currency' => 'toman',
        'price_custom_zeros' => '۳',
        'price_custom_unit' => 'ت',
        'price_bot_messages' => 'custom',
        'price_bot_buttons' => 'main',
        'price_web' => 'custom',
        'price_main_currency' => 'rial',
        'price_main_zeros' => 1,
        'price_main_unit' => 'تومان',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
    }

    public function testByDefaultEveryPlaceShowsFullToman(): void
    {
        $settings = $this->decode($this->get('/api/admin/bot/settings'))['settings'];
        self::assertSame([
            'price_custom_currency' => 'toman',
            'price_custom_zeros' => 3,
            'price_custom_unit' => 'هزار تومان',
            'price_bot_messages' => 'main',
            'price_bot_buttons' => 'main',
            'price_web' => 'main',
            'price_main_currency' => 'toman',
            'price_main_zeros' => 0,
            'price_main_unit' => 'تومان',
        ], array_filter($settings, static fn(string $name): bool => str_starts_with($name, 'price_'), ARRAY_FILTER_USE_KEY), 'the group, in its order');

        $display = $this->service(PriceDisplay::class);
        foreach (PriceSurface::cases() as $surface) {
            self::assertSame(PriceStyle::canonical()->toArray(), $display->style($surface)->toArray(), $surface->label());
        }
        self::assertSame('۸۸۰٬۰۰۰ تومان', $display->messages()->format(880_000));
        self::assertSame('۸۸۰٬۰۰۰ تومان', $display->buttons()->format('880000.00'));
        $prices = $this->service(PriceSettings::class);
        self::assertSame(['currency' => 'toman', 'zeros' => 3, 'unit' => 'هزار تومان'], $prices->custom()->toArray(), 'ready to be chosen');
    }

    public function testASaveIsKeptAndPriceDisplayFollowsItAtOnce(): void
    {
        $display = $this->service(PriceDisplay::class);
        self::assertSame('۸۸۰٬۰۰۰ تومان', $display->messages()->format(880_000), 'read before the save');

        $saved = $this->putJson(self::PATH, self::SAVED);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame(3, $this->decode($saved)['settings']['price_custom_zeros'], 'Persian digits read');

        self::assertSame('۸۸۰ ت', $display->messages()->format(880_000), 'the same door, the save seen');
        self::assertSame('۸۸۰ ت', $display->style(PriceSurface::Web)->format(880_000));
        self::assertSame('۸۸۰٬۰۰۰ تومان', $display->buttons()->format(880_000), 'the main style, now Rial with a zero dropped');
        self::assertSame(['currency' => 'rial', 'zeros' => 1, 'unit' => 'تومان'], $display->buttons()->toArray());

        $blank = $this->putJson(self::PATH, ['price_custom_unit' => '  '] + self::SAVED);
        self::assertSame('', $this->decode($blank)['settings']['price_custom_unit'], 'a blank unit is kept blank');
        self::assertSame('۸۸۰', $display->messages()->format(880_000), 'the number alone');
        self::assertSame(880_000, $display->messages()->read('۸۸۰'), 'and read in the unit shown');
    }

    public function testASaveIsRefusedUnderEachFieldAndKeepsNothing(): void
    {
        $bad = $this->unchecked()->putJson(self::PATH, [
            'price_custom_currency' => 'usd',
            'price_custom_zeros' => 7,
            'price_custom_unit' => str_repeat('ت', 17),
            'price_web' => 'both',
            'price_main_zeros' => -1,
            'price_main_unit' => "ت\nت",
        ] + self::SAVED);

        self::assertSame(422, $bad->getStatusCode());
        self::assertSame([
            'price_custom_currency' => ['واحد پول نمایش سفارشی باید «تومان» یا «ریال» باشد.'],
            'price_custom_zeros' => ["صفرهای حذف\u{200C}شده (نمایش سفارشی) باید عددی بین 0 تا 6 باشد."],
            'price_custom_unit' => ['واحد نمایشی (نمایش سفارشی) حداکثر 16 کاراکتر است.'],
            'price_web' => ["نمایش قیمت «مینی\u{200C}اپ و وب\u{200C}سایت» باید «اصلی» یا «سفارشی» باشد."],
            'price_main_zeros' => ["صفرهای حذف\u{200C}شده (نمایش اصلی) باید عددی بین 0 تا 6 باشد."],
            'price_main_unit' => ['واحد نمایشی (نمایش اصلی) باید یک خط متن باشد، بدون کاراکترهای کنترلی.'],
        ], $this->decode($bad)['errors'], 'every refusal at once, each under its field; the fields sent right none');

        $missing = $this->unchecked()->putJson(self::PATH, ['price_custom_unit' => 'ت']);
        self::assertSame(422, $missing->getStatusCode(), 'a choice or a number left out is refused');
        self::assertArrayHasKey('price_custom_zeros', $this->decode($missing)['errors']);

        self::assertSame(PriceStyle::canonical()->toArray(), $this->service(PriceDisplay::class)->messages()->toArray(), 'nothing kept');
        self::assertSame(['currency' => 'toman', 'zeros' => 3, 'unit' => 'هزار تومان'], $this->service(PriceSettings::class)->custom()->toArray());
    }

    public function testAStyleKeptAsTheFormWouldNotTakeItFallsBackToItsDefaultsWhole(): void
    {
        $prices = $this->service(PriceSettings::class);
        $this->keep(['custom_currency' => 'rial', 'custom_zeros' => 5, 'custom_unit' => ' ' . str_repeat('ر', 16) . '  ', 'main_currency' => 'rial', 'main_zeros' => 3, 'main_unit' => str_repeat('ت', 16), 'web' => 'custom']);
        self::assertSame(['currency' => 'rial', 'zeros' => 5, 'unit' => str_repeat('ر', 16)], $prices->custom()->toArray(), 'sixteen characters, trimmed: kept as written');
        self::assertSame(['currency' => 'rial', 'zeros' => 3, 'unit' => str_repeat('ت', 16)], $prices->main()->toArray());

        // A unit too long, written past the form (a restored row): never the zeros under another unit.
        $this->keep(['custom_unit' => str_repeat('ر', 17), 'main_unit' => ' ' . str_repeat('ت', 17) . ' ']);
        self::assertSame(['currency' => 'toman', 'zeros' => 3, 'unit' => 'هزار تومان'], $prices->custom()->toArray(), "the custom style's defaults whole, not Rial with five zeros");
        self::assertSame(PriceStyle::canonical()->toArray(), $prices->main()->toArray(), "the main style's: full Toman, not Rial with three zeros");

        $display = $this->service(PriceDisplay::class);
        self::assertSame('۸۸۰ هزار تومان', $display->style(PriceSurface::Web)->format(880_000));
        self::assertSame('۸۸۰٬۰۰۰ تومان', $display->messages()->format(880_000));

        // A currency or zeros no form takes: the other two parts do not stand without it either.
        $this->keep(['custom_currency' => 'usd', 'custom_zeros' => 1, 'custom_unit' => 'دلار', 'main_currency' => 'rial', 'main_zeros' => 9, 'main_unit' => 'ریال']);
        self::assertSame(['currency' => 'toman', 'zeros' => 3, 'unit' => 'هزار تومان'], $prices->custom()->toArray());
        self::assertSame(PriceStyle::canonical()->toArray(), $prices->main()->toArray());
    }

    public function testEachShopHasItsOwnAndOneProcessReadsEachShopsOwn(): void
    {
        $agent = $this->agentBot();
        $this->loginAsAgent($agent);
        $saved = $this->putJson('/api/agent/bot/settings/prices', ['price_custom_zeros' => 6, 'price_custom_unit' => 'میلیون'] + self::SAVED);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());

        $display = $this->service(PriceDisplay::class);
        self::assertSame('۱٫۲۵ میلیون', CurrentBot::run($agent, static fn(): string => $display->messages()->format(1_250_000)), "the agent's shop");
        self::assertSame('۱٬۲۵۰٬۰۰۰ تومان', $display->messages()->format(1_250_000), "the main shop's, read after it in the same process");
        self::assertSame('۱٫۲۵ میلیون', CurrentBot::run($agent, static fn(): string => $display->messages()->format(1_250_000)), 'and the agent\'s again: no style held over');
        self::assertSame('main', $this->decode($this->get('/api/admin/bot/settings'))['settings']['price_bot_messages'], "the owner's panel: the main shop's untouched");

        $this->openShop($agent);
        self::assertSame(6, $this->decode($this->get('/api/admin/bot/settings'))['settings']['price_custom_zeros'], "the owner with the agent's shop open");
        $owner = $this->putJson(self::PATH, ['price_bot_messages' => 'main'] + self::SAVED);
        self::assertSame(200, $owner->getStatusCode(), (string) $owner->getBody());
        self::assertSame((new PriceStyle(PriceCurrency::Rial, 1, 'تومان'))->toArray(), CurrentBot::run($agent, static fn(): array => $display->messages()->toArray()), "the owner's save of the agent's shop, seen in it");
    }

    /**
     * The main shop's `prices.*` rows written straight into the table, as a restore or an old version leaves them, and
     * read again.
     *
     * @param array<string, mixed> $rows By key under `prices.`
     */
    private function keep(array $rows): void
    {
        foreach ($rows as $key => $value) {
            Setting::query()->updateOrCreate(['bot_id' => CurrentBot::id(), 'key' => "prices.{$key}"], ['value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        }
        $this->service(Settings::class)->refresh();
    }
}

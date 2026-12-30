<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Rates\DTO\CurrencyConfig;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateSide;
use App\Modules\Rates\Enums\RateStatus;
use App\Modules\Rates\Services\ExchangeRates;
use App\Modules\Rates\Services\RateSettings;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Users\Enums\UserRole;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Support\FakeRates;

/**
 * «📈 نرخ ارز» in the bot's management (Telegram\Admin\Sections\Owner\Rates), the panel's page's parity, the main shop's
 * owner's alone: the currencies and where their rates stand, «دریافت دوباره», a currency turned on and off (off asked
 * first), its sources chained in order, the symbol a source reads it by, the side, the markup and the manual rate, a held
 * or first rate accepted — the one the screen showed and none other —, the global numbers, the sources' health and
 * «تست» (a value tried before it is saved) — each through the panel's own routes (RateUpdater behind them).
 */
final class OwnerRatesTest extends BotTestCase
{
    private FakeRates $sources;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 16:35:00', 'UTC'));
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->sources = $this->outgoingFake(FakeRates::class);
        $this->owner();
    }

    public function testTheOwnerSeesTheCurrenciesAndReadsTheRatesAgain(): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['wallex', 'nobitex']]]]);

        $this->tapAs(Nav::to('hs'));
        self::assertContains(Nav::to('fx'), $this->callbacks(0), 'on the shop menu');

        $this->tapAs(Nav::to('fx'));
        $page = $this->said()[0];
        self::assertStringContainsString('نرخ ارز', $page);
        self::assertStringContainsString('۱٬۰۰۰ تومان', $page, 'the rounding step');
        self::assertStringContainsString('۶ ساعت', $page, 'how long a rate is used');
        self::assertContains('⚪️ تتر · بدون نرخ', $this->buttonLabels(0), 'no rate read yet');
        self::assertContains(Nav::to('fxc', 'show', 'USDT'), $this->callbacks(0));
        self::assertContains(Nav::to('fxn'), $this->callbacks(0));
        self::assertContains(Nav::to('fxs'), $this->callbacks(0));

        $this->tapAs(Nav::to('fx', 'rf'));
        self::assertStringContainsString('خوانده می‌شوند', (string) $this->popup(), 'the tap answered first: the sources may take a while');
        self::assertSame(RateStatus::Fresh, $this->service(ExchangeRates::class)->state(Currency::USDT)->status, 'two sources agreed: a first rate');
        self::assertStringContainsString('نرخ‌ها دوباره خوانده شد', $this->lastSaid());
        self::assertContains('🟢 تتر · ۲۹۶٬۱۱۲ تومان', $this->buttonLabels($this->buttonsCall()), 'its chip and its rate');
    }

    public function testAnAgentAndAnotherShopHaveNoRates(): void
    {
        $bot = $this->agentBot();
        $this->sendTo($bot, $this->tap(Nav::to('hs'), chat: self::AGENT_TELEGRAM_ID));
        self::assertNotContains(Nav::to('fx'), $this->callbacks(0), 'one set of rates, the owner\'s');
        $this->sendTo($bot, $this->tap(Nav::to('fx'), chat: self::AGENT_TELEGRAM_ID));
        self::assertNotContains(Nav::to('fx', 'rf'), $this->callbacks(0), 'opened anyway: the home');
        // Its buttons made up, one after the other: every price in a currency follows these.
        foreach ([Nav::to('fxc', 'on', 'USDT', 1), Nav::to('fxc', 'man', 'USD'), '1000', Nav::to('fxc', 'sad', 'USD', 'sarfe'), Nav::to('fxn', 'c', 'rounding_step', 3)] as $step) {
            $this->sendTo($bot, str_starts_with($step, Nav::PREFIX) ? $this->tap($step, chat: self::AGENT_TELEGRAM_ID) : $this->message($step, chat: self::AGENT_TELEGRAM_ID));
        }
        self::assertSame([false, null, 1000], [$this->currency(Currency::USDT)->enabled, $this->currency(Currency::USD)->manualRate, $this->service(RateSettings::class)->read()->roundingStep]);

        // The owner working the agent's shop: the rates are the main shop's.
        $this->tapAs(Nav::to('shop', 'pick', $bot->id));
        $this->tapAs(Nav::to('hs'));
        self::assertNotContains(Nav::to('fx'), $this->callbacks(0));
        $this->tapAs(Nav::to('fxc', 'on', 'USDT', 1));
        self::assertFalse($this->currency(Currency::USDT)->enabled, 'a button of the main shop\'s changes nothing from another');
    }

    /** A coin shown under another name than the code its rows keep — TON's is GRAM — is called that on its own page too. */
    public function testACurrencysPageNamesItAsAnAmountOfItIsWritten(): void
    {
        $this->tapAs(Nav::to('fxc', 'show', 'TON'));

        self::assertStringContainsString('(' . Currency::TON->unit() . ')', $this->said()[0]);
        self::assertStringNotContainsString('(TON)', $this->said()[0]);
    }

    public function testACurrencyIsTurnedOnItsSourcesChainedAndOffOnAYes(): void
    {
        $this->tapAs(Nav::to('fxc', 'show', 'USDT'));
        self::assertStringContainsString('تتر (USDT)', $this->said()[0]);
        self::assertContains(Nav::to('fxc', 'on', 'USDT', 1), $this->callbacks(0), 'the switch carries what it sets');

        $this->tapAs(Nav::to('fxc', 'on', 'USDT', 1));
        self::assertTrue($this->currency(Currency::USDT)->enabled, 'on, with its default chain');
        self::assertSame(['nobitex', 'wallex', 'sarfe'], $this->currency(Currency::USDT)->sources);

        $this->tapAs(Nav::to('fxc', 'src', 'USDT'));
        self::assertContains(Nav::to('fxc', 'srm', 'USDT', 'wallex'), $this->callbacks(0));
        self::assertContains(Nav::to('fxc', 'sup', 'USDT', 'wallex'), $this->callbacks(0), 'one moved up');
        self::assertContains(Nav::to('fxc', 'sad', 'USDT', 'tgju'), $this->callbacks(0), 'one added at the end');
        $this->tapAs(Nav::to('fxc', 'sup', 'USDT', 'wallex'));
        self::assertSame(['wallex', 'nobitex', 'sarfe'], $this->currency(Currency::USDT)->sources);
        $this->tapAs(Nav::to('fxc', 'srm', 'USDT', 'sarfe'));
        $this->tapAs(Nav::to('fxc', 'srm', 'USDT', 'sarfe'));
        self::assertSame(['wallex', 'nobitex'], $this->currency(Currency::USDT)->sources, 'a second tap changes nothing');

        $this->tapAs(Nav::to('fxc', 'side', 'USDT'));
        self::assertContains(Nav::to('fxc', 'sd', 'USDT', 'sell'), $this->callbacks(0));
        self::assertStringContainsString('بهترین پیشنهاد فروشندگان', $this->said()[0], 'each side said in full');
        $this->tapAs(Nav::to('fxc', 'sd', 'USDT', 'sell'));
        self::assertSame(RateSide::Sell, $this->currency(Currency::USDT)->side);

        $this->tapAs(Nav::to('fxc', 'mk', 'USDT'));
        $this->sayAs('۱٫۵');
        self::assertSame('1.5', $this->currency(Currency::USDT)->markup);
        $this->tapAs(Nav::to('fxc', 'mk', 'USDT'));
        $this->sayAs('1,5');
        self::assertStringContainsString('«,» فقط رقم‌ها را سه‌تا سه‌تا جدا می‌کند', implode("\n", $this->said()), 'a comma is no decimal point: sent as typed, the server refuses it — never 15%');
        self::assertSame('1.5', $this->currency(Currency::USDT)->markup);
        $this->tapAs(Nav::to('fxc', 'mk', 'USDT'));
        $this->sayAs('۲۰۰');
        self::assertStringContainsString("افزایش یا کاهش نرخ باید عددی بین \u{2066}-50\u{2069} تا 100 باشد", implode("\n", $this->said()), 'refused in the server\'s words, asked again');
        self::assertSame('1.5', $this->currency(Currency::USDT)->markup);

        $this->tapAs(Nav::to('fxc', 'sym', 'USDT'));
        self::assertStringContainsString('USDTTMN', $this->said()[0], 'the source\'s own symbol');
        $this->tapAs(Nav::to('fxc', 'sy', 'USDT', 'wallex'));
        $this->sayAs('USDTTMN2');
        self::assertSame(['wallex' => 'USDTTMN2'], $this->currency(Currency::USDT)->symbols);
        $this->tapAs(Nav::to('fxc', 'syx', 'USDT', 'wallex'));
        self::assertSame([], $this->currency(Currency::USDT)->symbols, 'back to the source\'s own');

        $this->tapAs(Nav::to('fxc', 'on', 'USDT', 0));
        self::assertStringContainsString('«تتر» خاموش شود؟', $this->said()[0], 'off asked first: what is priced in it stops selling');
        self::assertTrue($this->currency(Currency::USDT)->enabled);
        $this->tapAs(Nav::to('fxc', 'on', 'USDT', 0, 'y'));
        self::assertFalse($this->currency(Currency::USDT)->enabled);
    }

    public function testAMarkupBelowZeroIsDrawnSignFirstAndTakenBackAsCopied(): void
    {
        $this->tapAs(Nav::to('fxc', 'mk', 'USDT'));
        $this->sayAs('-۲');
        self::assertSame('-2', $this->currency(Currency::USDT)->markup);

        $this->tapAs(Nav::to('fxc', 'mk', 'USDT'));
        self::assertStringContainsString("<code>\u{2066}-۲٪\u{2069}</code>", $this->said()[0], 'isolated: its sign stays before it in a Persian line');
        $this->sayAs("\u{2066}-۲٪\u{2069}");
        self::assertSame('-2', $this->currency(Currency::USDT)->markup, 'the value copied from the question sent back');
        self::assertStringNotContainsString('⚠️ افزایش یا کاهش نرخ باید', implode("\n", $this->said()));
    }

    public function testTheManualRateIsTheOwnersNumberAlone(): void
    {
        $this->tapAs(Nav::to('fxc', 'man', 'USD'));
        self::assertStringContainsString('نرخ دستی دلار آمریکا', $this->said()[0]);
        $this->sayAs('90500,5');
        self::assertStringContainsString('«,» فقط رقم‌ها را سه‌تا سه‌تا جدا می‌کند', implode("\n", $this->said()), 'a decimal comma sent as typed, refused — never 905005');
        self::assertNull($this->currency(Currency::USD)->manualRate);
        $this->sayAs('90,500');
        self::assertSame('90500', $this->currency(Currency::USD)->manualRate, 'a comma between groups of three: thousands');
        $this->tapAs(Nav::to('fxc', 'man', 'USD'));
        $this->sayAs('۹۰٬۵۰۰');
        self::assertSame(['manual'], $this->currency(Currency::USD)->sources);
        self::assertSame('90500', $this->currency(Currency::USD)->manualRate);

        $this->tapAs(Nav::to('fxc', 'on', 'USD', 1));
        $state = $this->service(ExchangeRates::class)->state(Currency::USD);
        self::assertSame([RateStatus::Fresh, '90500'], [$state->status, $state->pricingRate], 'used at once');
        self::assertStringContainsString('۹۰٬۵۰۰ تومان', $this->said()[0]);
        self::assertNotContains(Nav::to('fxc', 'mk', 'USD'), $this->callbacks(0), 'a manual rate takes no markup');

        $this->tapAs(Nav::to('fxc', 'sad', 'USD', 'sarfe'));
        self::assertSame(['sarfe'], $this->currency(Currency::USD)->sources, 'a source in its place');
    }

    public function testTheAcceptSaysTheMarkupAndTheAnswerTheRateApplied(): void
    {
        $updater = $this->service(RateUpdater::class);
        $updater->configure(['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['wallex'], 'markup' => '1.5']]]);
        $updater->run();
        $this->tapAs(Nav::to('fxc', 'show', 'USDT'));
        $this->tapAs(Nav::to('fxc', 'acc', 'USDT', self::mark('296112')));
        $question = $this->said()[0];
        self::assertStringContainsString('همین نرخ با افزایش درصدی شما (۱٫۵٪) است', $question, 'the rate accepted is without the markup; prices use it plus the markup');
        self::assertStringContainsString('تا ۳٪ نزدیک به آن خوانده شده باشد، همان پذیرفته می‌شود', $question);

        // A reading since, within the agreement: the one accepted, and said.
        $this->tether('296200');
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
        $updater->run();
        $this->tapAs(Nav::to('fxc', 'accy', 'USDT', self::mark('296112')));
        $rates = $this->service(ExchangeRates::class);
        self::assertSame(['296200', '300643'], [$rates->state(Currency::USDT)->liveRate, $rates->pricingRate(Currency::USDT)]);
        self::assertSame('✅ نرخ ۲۹۶٬۲۰۰ تومان برای تتر پذیرفته شد؛ نرخ قیمت‌ها: ۳۰۰٬۶۴۳ تومان', $this->popup(), 'the rate applied, and what prices use now');
    }

    public function testAFirstRateAndAHeldOneAreAcceptedAsTheScreenShowedThem(): void
    {
        $updater = $this->service(RateUpdater::class);
        $updater->configure(['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['wallex']]]]);
        $updater->run();

        $this->tapAs(Nav::to('fx'));
        self::assertStringContainsString('اولین نرخ «تتر» منتظر تایید شماست', $this->said()[0], 'what waits for the owner first');
        $this->tapAs(Nav::to('fxc', 'show', 'USDT'));
        self::assertStringContainsString('۲۹۶٬۱۱۲ تومان', $this->said()[0]);
        $accept = Nav::to('fxc', 'acc', 'USDT', self::mark('296112'));
        self::assertContains($accept, $this->callbacks(0), 'its accept carries the rate shown');

        $this->tapAs($accept);
        self::assertStringContainsString('نرخ ۲۹۶٬۱۱۲ تومان برای تتر پذیرفته شود؟', $this->said()[0], 'asked first');
        $this->tapAs(Nav::to('fxc', 'accy', 'USDT', self::mark('296112')));
        self::assertSame(['296112', RateStatus::Fresh], [$this->service(ExchangeRates::class)->pricingRate(Currency::USDT), $this->service(ExchangeRates::class)->state(Currency::USDT)->status]);

        // A jump past the spike bound: held, the accepted rate standing.
        $this->tether('400000');
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
        $updater->run();
        $this->tapAs(Nav::to('fxc', 'show', 'USDT'));
        self::assertStringContainsString('نرخ تازه نگه‌داشته', $this->said()[0]);
        $shown = Nav::to('fxc', 'accy', 'USDT', self::mark('400000'));

        // Another reading moves it on and the screen shows it: the old window's yes accepts nothing.
        $this->tether('480000');
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
        $updater->run();
        $this->tapAs(Nav::to('fxc', 'show', 'USDT'));
        $this->tapAs($shown);
        self::assertStringContainsString('نرخ پیشنهادی عوض شده است', (string) $this->popup());
        self::assertSame('296112', $this->service(ExchangeRates::class)->pricingRate(Currency::USDT), 'nothing accepted');

        $this->tapAs(Nav::to('fxc', 'accy', 'USDT', self::mark('480000')));
        self::assertSame('480000', $this->service(ExchangeRates::class)->pricingRate(Currency::USDT), 'the one shown now');
        self::assertStringContainsString('نرخ ۴۸۰٬۰۰۰ تومان برای تتر پذیرفته شد', (string) $this->popup());
    }

    public function testARateAReadingMovedOnMeanwhileIsRefusedByTheServerAndShownAnew(): void
    {
        $updater = $this->service(RateUpdater::class);
        $updater->configure(['currencies' => ['USDT' => ['enabled' => true, 'sources' => ['wallex']]]]);
        $updater->run();
        $updater->accept(Currency::USDT, '296112');
        $this->tether('400000');
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
        $updater->run();
        $this->tapAs(Nav::to('fxc', 'show', 'USDT'));

        // A reading moves it past the agreement while the screen still shows 400,000: no redraw, its yes tapped.
        $this->tether('480000');
        Carbon::setTestNow(Carbon::now()->addMinutes(5));
        $updater->run();
        $this->tapAs(Nav::to('fxc', 'accy', 'USDT', self::mark('400000')));

        self::assertStringContainsString('نرخ پیشنهادی همین حالا عوض شد', implode("\n", [(string) $this->popup(), ...$this->said()]), 'the server\'s words');
        self::assertSame('296112', $this->service(ExchangeRates::class)->pricingRate(Currency::USDT), 'nothing accepted');
        self::assertContains(Nav::to('fxc', 'acc', 'USDT', self::mark('480000')), $this->callbacks($this->buttonsCall()), 'shown anew: the rate held now');
    }

    public function testAMainBotAdminWorksTheRatesAsTheOwnerDoes(): void
    {
        $this->customer(['telegram_id' => 7100, 'first_name' => 'Boss', 'role' => UserRole::Admin]);

        $this->send($this->tap(Nav::to('hs'), chat: 7100));
        self::assertContains(Nav::to('fx'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('fxn', 'e', 2), chat: 7100));
        $this->send($this->message('۱۲', chat: 7100));
        self::assertSame(12, $this->service(RateSettings::class)->read()->maxAgeHours);
    }

    public function testTheGlobalNumbersAreSavedOneAtATime(): void
    {
        $this->tapAs(Nav::to('fxn'));
        self::assertStringContainsString('قاعده‌های نرخ', $this->said()[0]);
        $this->tapAs(Nav::to('fxn', 'e', 0));
        self::assertContains(Nav::to('fxn', 'c', 'rounding_step', 3), $this->callbacks(0), 'the steps to pick among');
        $this->tapAs(Nav::to('fxn', 'c', 0, 3));
        self::assertSame(10000, $this->service(RateSettings::class)->read()->roundingStep);

        $this->tapAs(Nav::to('fxn', 'e', 1));
        $this->sayAs('۲٫۵٪');
        self::assertSame('2.5', $this->service(RateSettings::class)->read()->threshold);
        self::assertStringContainsString('۲٫۵٪', $this->lastSaid());

        $this->tapAs(Nav::to('fxn', 'e', 3));
        $this->sayAs('۲');
        self::assertStringContainsString('آستانه', implode("\n", $this->said()), 'a spike bound not above the threshold refused in the server\'s words');
        self::assertSame('20', $this->service(RateSettings::class)->read()->spike);
    }

    public function testASourcesHealthItsAddressAndItsTestAValueTriedBeforeItIsSaved(): void
    {
        $this->tapAs(Nav::to('fxs'));
        $page = $this->said()[0];
        self::assertStringContainsString('هنوز نرخی از آن خوانده نشده است', $page);
        self::assertContains(Nav::to('fxs', 't', 'wallex'), $this->callbacks(0));
        self::assertContains(Nav::to('fxs', 'f', 'tgju', 0), $this->callbacks(0), 'tgju\'s address');
        self::assertNotContains(Nav::to('fxs', 't', 'manual'), $this->callbacks(0), 'the manual rate is no source to ask');

        $this->tapAs(Nav::to('fxs', 't', 'wallex'));
        self::assertStringContainsString('خوانده می‌شوند…', (string) $this->popup(), 'the tap answered first');
        self::assertStringContainsString('تتر', $this->lastSaid(), 'its prices of each currency');
        self::assertStringContainsString('۲۹۶٬۱۱۲ تومان', $this->lastSaid());

        $this->tapAs(Nav::to('fxs', 'tv', 'tgju', 0));
        $this->sayAs(FakeRates::TGJU);
        self::assertStringContainsString('ذخیره نشده', implode("\n", $this->said()), 'tried, not kept');
        self::assertStringNotContainsString('خوانده می‌شوند…', implode("\n", $this->said()), 'its result, not «being read» over it');
        self::assertSame([], $this->service(RateSettings::class)->read()->sources['tgju'] ?? [], 'nothing saved by a test');
        self::assertContains(Nav::to('fxs', 'sv', 'tgju', 0), $this->offered());
        $this->tapAs(Nav::to('fxs', 'sv', 'tgju', 0));
        self::assertSame(FakeRates::TGJU, $this->service(RateSettings::class)->read()->sources['tgju']['base_url'] ?? null, 'saved from its result, on a tap');

        $this->tapAs(Nav::to('fxs', 'f', 'tgju', 0));
        self::assertStringContainsString(FakeRates::TGJU, $this->said()[0], 'its address now, to copy');
        self::assertNotContains(Nav::to('fxs', 'fx', 'tgju', 0), $this->callbacks(0), 'an address tgju needs: changed, never emptied');
        $this->sayAs('ftp://prices.example.com');
        self::assertStringContainsString('آدرس سرور tgju را کامل بنویسید', implode("\n", $this->said()), 'refused in the server\'s words');
        self::assertSame(FakeRates::TGJU, $this->service(RateSettings::class)->read()->sources['tgju']['base_url'] ?? null);
    }

    private function currency(Currency $currency): CurrencyConfig
    {
        return $this->service(RateSettings::class)->read()->currency($currency);
    }

    /** Tether's last price on Wallex. */
    private function tether(string $last): void
    {
        $this->sources->edit('wallex', static function (array $json) use ($last): array {
            $json['result']['symbols']['USDTTMN']['stats']['lastPrice'] = $last;

            return $json;
        });
    }
}

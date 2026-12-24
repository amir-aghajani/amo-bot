<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Providers\Models\Server;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateUpdater;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * Prices in another currency in the bot's management, the panel's forms' parity: a plan's «ارز قیمت» (asked of a new
 * plan only while another currency may be picked; one whose rate is not usable said why, never picked; a change asked
 * first while prices are written, every price written in the old one emptied), its prices typed and said in it with
 * what they come to in Toman now, its «قیمت ثابت ارزی», its own extras in its currency; the plans list and a plan's page
 * with the price as written; the shop's extras list's currency and the builder's, each changed in one save with its
 * prices emptied, their prices typed at the currency's decimals and never rounded.
 */
final class CatalogCurrencyTest extends BotTestCase
{
    private Server $server;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-11 16:35:00', 'UTC'));
        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
        $this->server = $this->sellingServer('هلند');
        // Tether at 100,000 Toman (the owner's own number), dollars at 90,000, prices rounded up to the thousand.
        $this->service(RateUpdater::class)->configure(['currencies' => [
            'USDT' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000'],
            'USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '90000'],
        ], 'rounding_step' => 1000]);
    }

    public function testANewPlanIsPricedInTetherThroughItsQuestions(): void
    {
        $this->tapAs(Nav::to('ple', 'new'));
        $this->sayAs('تتری');
        self::assertStringContainsString('ارز قیمت', $this->said()[0], 'another currency may be picked: asked');
        self::assertContains(Nav::to('plc', 'v', 'USDT'), $this->callbacks(0));
        self::assertContains('تتر · ۱۰۰٬۰۰۰ تومان', $this->buttonLabels(0), 'each with its rate now');
        self::assertContains('⚠️ یورو', $this->buttonLabels(0), 'one not usable marked');
        self::assertContains(Nav::to('ple', 'skip', 'price_currency'), $this->callbacks(0), 'Toman kept with a skip');

        $this->tapAs(Nav::to('plc', 'v', 'EUR'));
        self::assertStringContainsString('«یورو» الان انتخاب نمی‌شود', (string) $this->popup(), 'not usable: why, nothing picked');

        $this->tapAs(Nav::to('plc', 'v', 'USDT'));
        self::assertStringContainsString('قیمت (تتر)', $this->said()[0], 'on to the price, in Tether');
        self::assertStringContainsString('5.25', $this->said()[0], 'an example at its decimals');
        $this->sayAs('1.255');
        self::assertStringContainsString('حداکثر با ۲ رقم اعشار', implode("\n", $this->said()), 'past its decimals: asked again');
        $this->sayAs('۱٫۲');
        $this->tapAs(Nav::to('ple', 'v', 'traffic_gb', '30'));
        $this->sayAs('30');
        $this->tapAs(Nav::to('ple', 'v', 'ip_limit', '1'));
        $this->tapAs(Nav::to('pls', 'add'));
        $this->tapAs(Nav::to('pls', 'pick', $this->server->id));
        $this->tapAs(Nav::to('pls', 'all', $this->server->id));
        $this->tapAs(Nav::to('ple', 'next', 'servers'));
        $this->tapAs(Nav::to('ple', 'skip', 'description'));
        $this->tapAs(Nav::to('ple', 'skip', 'first_purchase_price'));
        $this->tapAs(Nav::to('ple', 'skip', 'agent_price'));
        $summary = $this->said()[0];
        self::assertStringContainsString("\u{2068}1.20 USDT\u{2069} ≈ ۱۲۰٬۰۰۰ تومان با نرخ فعلی", $summary, 'as written, in Latin, and the Toman it comes to now');
        self::assertStringContainsString('ارز قیمت: <b>تتر</b>', $summary);

        $this->tapAs(Nav::to('ple', 'save'));
        $plan = Plan::query()->sole();
        self::assertSame([Currency::USDT, '1.20', '120000.00'], [$plan->currency(), $plan->basePrices()['price'] ?? null, (string) $plan->price]);

        $this->tapAs(Nav::to('pl'));
        self::assertContains("🟢 تتری · ۱۲۰٬۰۰۰ تومان (\u{2068}1.20 USDT\u{2069})", $this->buttonLabels(0), 'the Toman and the price as written');
        $this->tapAs(Nav::to('plv', 'show', $plan->id));
        self::assertStringContainsString("\u{2068}1.20 USDT\u{2069} · ۱۲۰٬۰۰۰ تومان", $this->said()[0]);
    }

    public function testAFreePlanInTetherSaysFreeAndACoinsLongPriceIsLeftOutOfItsButtonRatherThanCut(): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['BTC' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '14000000000']]]);
        $free = $this->plan(['name' => 'رایگان تتری', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '0.00', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '0.00', 'priced_rate' => '100000', 'priced_step' => 1000], $this->server);
        $this->plan(['name' => 'بیت‌کوینی', 'price_currency' => Currency::BTC, 'base_prices' => ['price' => '0.00012000', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '1680000.00', 'priced_rate' => '14000000000', 'priced_step' => 1000, 'for_purchase' => false], $this->server);

        $this->tapAs(Nav::to('ple', 'edit', $free->id));
        self::assertStringContainsString('قیمت: <b>رایگان</b>', $this->said()[0], 'nothing to pay, in any currency');

        $this->tapAs(Nav::to('pl'));
        $labels = $this->buttonLabels(0);
        self::assertContains('🟢 بیت‌کوینی · فقط تمدید · ۱٬۶۸۰٬۰۰۰ تومان', $labels, 'past the button\'s room: the Toman alone, never an amount cut');
        self::assertContains('🟢 رایگان تتری · رایگان', $labels);
    }

    public function testTheSameNumbersInTheNewCurrencyAreRefusedOnThePricesTab(): void
    {
        $plan = $this->plan(['name' => 'تتری', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '5.00', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '500000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $this->server);

        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('plc', 'v', 'USD'));
        self::assertStringContainsString('همان عددهای قبلی به ارز تازه پذیرفته نمی‌شوند', $this->said()[0], 'said before it is done');
        $this->tapAs(Nav::to('plc', 'vy', 'USD'));
        $this->tapAs(Nav::to('ple', 'f', 'price'));
        $this->sayAs('5');
        $this->tapAs(Nav::to('ple', 'save'));
        $summary = $this->said()[0];
        self::assertStringContainsString('همان عدد قبلی است', $summary, 'the server\'s refusal over its field');
        self::assertStringContainsString(Words::CHIP . '💰 قیمت و سهمیه ⚠️', implode("\n", $this->buttonLabels($this->buttonsCall())), 'on the prices tab');
        self::assertSame(Currency::USDT, $plan->refresh()->currency(), 'nothing kept');
    }

    public function testAFixedPriceSetAsideByAChangeOfCurrencyComesBackWithTheCurrencyLeft(): void
    {
        $plan = $this->plan(['name' => 'ماهانه', 'fixed_prices' => ['USDT' => '1.10', 'USD' => '1.30']], $this->server);

        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('plc', 'vy', 'USDT'));
        self::assertStringContainsString("قیمت ثابت ارزی: <b>\u{2068}1.30 USD\u{2069}</b>", $this->said()[0], 'Tether\'s set aside: the plan\'s own takes none');
        $this->tapAs(Nav::to('plc', 'v', 'IRT'));
        self::assertStringContainsString("\u{2068}1.10 USDT\u{2069}", $this->said()[0], 'back to Toman: Tether\'s fixed price again');
        $this->tapAs(Nav::to('ple', 'f', 'price'));
        $this->sayAs('120000');
        $this->tapAs(Nav::to('ple', 'save'));
        self::assertSame(['USD' => '1.30', 'USDT' => '1.10'], $plan->refresh()->fixedPrices());
    }

    public function testAForeignPlanWhoseWrittenPricesCannotBeReadStartsBlankNeverWithItsToman(): void
    {
        $plan = $this->plan(['name' => 'تتری', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '5.25', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '525000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $this->server);
        Plan::query()->whereKey($plan->id)->toBase()->update(['base_prices' => null]);

        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        self::assertStringNotContainsString('525000', $this->said()[0], 'its Toman is no price in Tether');
        $this->tapAs(Nav::to('ple', 'save'));
        self::assertSame('525000.00', (string) $plan->refresh()->price, 'refused: no price typed, nothing saved as 525,000 Tether');
        self::assertNull($plan->basePrices());
    }

    public function testAnAnswerAskedInOneCurrencyIsNeverSavedInAnother(): void
    {
        // The shop's extras list: asked in Toman, moved to Tether meanwhile (the panel, another admin).
        $this->botSettings('extras', ['extras_enabled' => true, 'extra_traffic_price' => '3000']);
        $this->tapAs(Nav::to('bsx', 'e', 'extra_traffic_price'));
        $this->botSettings('extras', ['extras_currency' => 'USDT', 'extra_traffic_price' => null, 'extra_traffic_options' => []]);
        $this->sayAs('500');
        self::assertStringContainsString('ارز قیمت این فهرست همین حالا تتر شد و پاسخ به تومان ذخیره نشد', implode("\n", $this->said()));
        self::assertNull($this->setting('extra_traffic_price'), 'never 500 Tether a GB');

        // The builder's tiers: the same.
        $this->tapAs(Nav::to('cst', 'add', 'traffic'));
        $this->botSettings('custom_services', ['custom_currency' => 'USDT', 'custom_traffic_tiers' => [], 'custom_days_tiers' => []]);
        $this->sayAs('1 500');
        self::assertStringContainsString('ارز قیمت سرویس دلخواه همین حالا تتر شد', implode("\n", $this->said()));
        self::assertSame([], $this->setting('custom_traffic_tiers'));

        // A plan's draft is the chat's own: its currency changes only at a tap, which leaves the question waiting — an
        // answer then is no answer to it.
        $plan = $this->plan(['name' => 'ماهانه'], $this->server);
        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('ple', 'f', 'price'));
        $this->tapAs(Nav::to('plc', 'vy', 'USDT'));
        $this->sayAs('120000');
        $this->tapAs(Nav::to('ple', 'sum', 'quota'));
        self::assertStringContainsString('قیمت: <b>—</b>', $this->said()[0], 'never 120,000 Tether');
    }

    public function testAnAmountsDecimalCommaIsAskedAgainNeverReadAsTwoAmounts(): void
    {
        $this->botSettings('extras', ['extras_enabled' => true, 'extras_currency' => 'USDT', 'extra_traffic_price' => '0.03']);
        $this->tapAs(Nav::to('bsx', 'e', 'extra_traffic_options'));
        $this->sayAs('10=1,5');
        self::assertStringContainsString('«10=1,5» خوانده نشد: برای اعشار نقطه بنویسید', implode("\n", $this->said()), 'asked again');
        self::assertSame([], $this->setting('extra_traffic_options'), 'never 10 at 1.00 and a 5 GB button');
        $this->sayAs('10=1.5، 50');
        self::assertSame([['quantity' => 10, 'price' => '1.50'], ['quantity' => 50, 'price' => null]], $this->setting('extra_traffic_options'));

        $plan = $this->plan(['name' => 'تتری', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '1.20', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '120000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $this->server);
        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('plx', 'mode', 'own'));
        $this->tapAs(Nav::to('plx', 'f', 'traffic', 'options'));
        $this->sayAs('10 1,5');
        self::assertStringContainsString('«10 1,5» خوانده نشد', implode("\n", $this->said()), 'the plan\'s own list too');
    }

    public function testWithNoOtherCurrencyUsableANewPlanIsNotAskedItsCurrency(): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USDT' => ['enabled' => false], 'USD' => ['enabled' => false]]]);

        $this->tapAs(Nav::to('ple', 'new'));
        $this->sayAs('تومانی');
        self::assertStringContainsString('قیمت (تومان)', $this->said()[0], 'Toman alone: on to the price');
    }

    public function testAChangeOfCurrencyIsAskedFirstAndEmptiesThePricesWrittenInTheOldOne(): void
    {
        $plan = $this->plan(['name' => 'ماهانه', 'first_purchase_price' => '90000.00', 'fixed_prices' => ['USDT' => '1.10', 'USD' => '1.30']], $this->server);

        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('ple', 'f', 'price_currency'));
        self::assertContains('✅ تومان', $this->buttonLabels(0), 'the plan\'s own marked');
        $this->tapAs(Nav::to('plc', 'v', 'USDT'));
        self::assertStringContainsString('ارز قیمت تتر شود؟', $this->said()[0], 'prices written: asked first');
        self::assertStringContainsString('پاک می‌شوند', $this->said()[0]);
        $this->tapAs(Nav::to('plc', 'vy', 'USDT'));
        $summary = $this->said()[0];
        self::assertStringContainsString('قیمت‌ها را به تتر بنویسید', (string) $this->popup());
        self::assertStringContainsString("قیمت ثابت ارزی: <b>\u{2068}1.30 USD\u{2069}</b>", $summary, 'its fixed price in Tether dropped: the plan\'s own takes none');
        self::assertStringContainsString('قیمت خرید اول: <b>ندارد</b>', $summary, 'emptied, to be typed in Tether');

        $this->tapAs(Nav::to('ple', 'save'));
        self::assertStringContainsString('قیمت', $this->said()[0]);
        self::assertSame(Currency::IRT, $plan->refresh()->currency(), 'refused: no price, nothing kept');

        $this->tapAs(Nav::to('ple', 'f', 'price'));
        self::assertStringContainsString('قیمت (تتر)', $this->said()[0]);
        $this->sayAs('1.5');
        $this->tapAs(Nav::to('ple', 'save'));
        $plan->refresh();
        self::assertSame([Currency::USDT, '150000.00', null, ['USD' => '1.30']], [$plan->currency(), (string) $plan->price, $plan->first_purchase_price, $plan->fixedPrices()]);

        // Back to Toman with no price written in Tether but its price: asked again; taken back, nothing changes.
        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('plc', 'v', 'IRT'));
        self::assertStringContainsString('ارز قیمت تومان شود؟', $this->said()[0]);
        $this->tapAs(Nav::to('plc'));
        self::assertContains('✅ تتر', $this->buttonLabels(0), 'still Tether');
    }

    public function testFixedPricesAreAddedChangedAndTakenOut(): void
    {
        $this->service(RateUpdater::class)->configure(['currencies' => ['USD' => ['enabled' => false]]]);
        $plan = $this->plan(['name' => 'ماهانه'], $this->server);

        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('ple', 'f', 'fixed_prices'));
        self::assertStringContainsString('قیمت ثابتی به ارز دیگری ندارد', $this->said()[0]);
        $this->tapAs(Nav::to('plc', 'fa'));
        self::assertContains(Nav::to('plc', 'fe', 'USD'), $this->callbacks(0), 'one not usable now too: its price waits for its rate');
        self::assertNotContains(Nav::to('plc', 'fe', 'IRT'), $this->callbacks(0), 'never Toman');
        self::assertContains('⚠️ دلار آمریکا', $this->buttonLabels(0));
        $this->tapAs(Nav::to('plc', 'fe', 'USD'));
        $this->sayAs('5');
        self::assertStringContainsString("\u{2068}5.00 USD\u{2069}", $this->said()[0], 'every place of its decimals');
        self::assertStringContainsString('نرخش الان آماده نیست؛ روشی که نرخ خودش را دارد (مثل NOWPayments با نرخ دلار خودش) باز هم همین مبلغ را می‌خواهد', $this->said()[0], 'a method with its own rate charges it all the same');
        $this->tapAs(Nav::to('plc', 'fe', 'USDT'));
        $this->sayAs('4.9');
        $this->tapAs(Nav::to('plc', 'fx', 'USD'));
        self::assertStringNotContainsString('USD ', $this->said()[0]);

        $this->tapAs(Nav::to('ple', 'save'));
        self::assertSame(['USDT' => '4.90'], $plan->refresh()->fixedPrices());
    }

    public function testAPlansOwnExtrasAreInItsCurrency(): void
    {
        $plan = $this->plan(['name' => 'تتری', 'price_currency' => Currency::USDT, 'base_prices' => ['price' => '1.20', 'first_purchase_price' => null, 'agent_price' => null], 'price' => '120000.00', 'priced_rate' => '100000', 'priced_step' => 1000], $this->server);

        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        self::assertStringContainsString("\u{2068}1.20 USDT\u{2069}", $this->said()[0], 'edited in its currency');
        $this->tapAs(Nav::to('plx', 'mode', 'own'));
        $this->tapAs(Nav::to('plx', 'f', 'traffic', 'price'));
        self::assertStringContainsString('قیمت هر گیگابایت (تتر)', $this->said()[0]);
        $this->sayAs('0.03');
        self::assertStringContainsString("\u{2068}0.03 USDT\u{2069} ≈ ۳٬۰۰۰ تومان", $this->said()[0], 'a unit to whole Toman at the rate');
        $this->tapAs(Nav::to('plx', 'f', 'traffic', 'options'));
        $this->sayAs("10 0.24\n50");
        $kind = $this->said()[0];
        self::assertStringContainsString("۱۰ گیگابایت · \u{2068}0.24 USDT\u{2069} ≈ ۲۴٬۰۰۰ تومان", $kind);
        self::assertStringContainsString("۵۰ گیگابایت · \u{2068}1.50 USDT\u{2069} ≈ ۱۵۰٬۰۰۰ تومان", $kind, 'the unit\'s Toman times the amount');

        $this->tapAs(Nav::to('ple', 'save'));
        $extras = (array) $plan->refresh()->extras;
        self::assertSame('0.03', (string) ($extras['traffic_price'] ?? ''));
    }

    public function testTheShopsExtrasListMovesToTetherInOneSaveAndIsPricedInIt(): void
    {
        $this->botSettings('extras', ['extras_enabled' => true, 'extra_traffic_price' => '3000', 'extra_traffic_options' => [['quantity' => 10, 'price' => '25000']]]);
        $currency = 'extras_currency';

        $this->tapAs(Nav::to('bsx'));
        self::assertStringContainsString('ارز قیمت: <b>تومان</b>', $this->said()[0]);
        $this->tapAs(Nav::to('bsx', 'e', $currency));
        self::assertContains(Nav::to('bsx', 'c', $currency, 6), $this->callbacks(0), 'Tether, as any choice');
        $this->tapAs(Nav::to('bsx', 'c', $currency, 2));
        self::assertStringContainsString('الان انتخاب نمی‌شود', (string) $this->popup());
        $this->tapAs(Nav::to('bsx', 'c', $currency, 6));
        self::assertStringContainsString('ارز قیمت خرید اضافه تتر شود؟', $this->said()[0], 'prices written: asked first');
        self::assertSame('IRT', $this->setting('extras_currency'));
        $this->tapAs($this->marked(Nav::to('bsx', 'cury', 'USDT')));
        self::assertSame(['USDT', null, []], [$this->setting('extras_currency'), $this->setting('extra_traffic_price'), $this->setting('extra_traffic_options')], 'one save: the currency, the prices and amounts emptied');

        $this->tapAs(Nav::to('bsx', 'e', 'extra_traffic_price'));
        self::assertStringContainsString('قیمت هر گیگابایت (تتر)', $this->said()[0]);
        $this->sayAs('0.025');
        self::assertStringContainsString('حداکثر با ۲ رقم اعشار', implode("\n", $this->said()), 'past its decimals: asked again');
        $this->sayAs('0.03');
        self::assertSame('0.03', $this->setting('extra_traffic_price'));
        $this->tapAs(Nav::to('bsx', 'e', 'extra_traffic_options'));
        $this->sayAs('10=0.24، 50');
        self::assertSame([['quantity' => 10, 'price' => '0.24'], ['quantity' => 50, 'price' => null]], $this->setting('extra_traffic_options'));
        $this->tapAs(Nav::to('bsx', 'p', 0));
        self::assertStringContainsString("\u{2068}0.03 USDT\u{2069}", $this->said()[0], 'said in Tether');
        self::assertStringContainsString("۱۰ گیگابایت · \u{2068}0.24 USDT\u{2069}", $this->said()[0]);
    }

    public function testTheBuildersTiersMoveToTetherAndAreTypedAtItsDecimals(): void
    {
        $this->botSettings('custom_services', ['custom_enabled' => true, 'custom_traffic_tiers' => [['from' => 1, 'price' => '3000']], 'custom_days_tiers' => [['from' => 1, 'price' => '1000']]]);

        $this->tapAs(Nav::to('css', 'e', 'custom_currency'));
        self::assertContains(Nav::to('css', 'c', 'custom_currency', 6), $this->callbacks(0), 'Tether, as any choice');
        $this->tapAs(Nav::to('css', 'c', 'custom_currency', 6));
        self::assertStringContainsString('پله‌های قیمت حجم و مدت', $this->said()[0], 'asked first: the tiers are emptied');
        $this->tapAs($this->marked(Nav::to('css', 'cury', 'USDT')));
        self::assertSame(['USDT', [], [], true], [$this->setting('custom_currency'), $this->setting('custom_traffic_tiers'), $this->setting('custom_days_tiers'), $this->setting('custom_enabled')], 'switched on all the while: no tiers, nothing to sell until typed');
        $this->tapAs(Nav::to('cs'));
        self::assertStringContainsString('پله قیمت ندارد', $this->said()[0], 'said on its page');

        $this->tapAs(Nav::to('cst', 'add', 'traffic'));
        self::assertStringContainsString('به تتر، حداکثر با ۲ رقم اعشار', $this->said()[0]);
        $this->sayAs('1 0.03');
        $this->tapAs(Nav::to('cst', 'add', 'traffic'));
        $this->sayAs('50 0.025');
        self::assertStringContainsString('حداکثر با ۲ رقم اعشار', implode("\n", $this->said()), 'past its decimals: refused');
        $this->tapAs(Nav::to('cst', 'add', 'traffic'));
        $this->sayAs('50 0.02');
        $this->tapAs(Nav::to('cst', 'all', 'days'));
        $this->sayAs('1 0.01');
        self::assertSame([['from' => 1, 'price' => '0.03'], ['from' => 50, 'price' => '0.02']], $this->setting('custom_traffic_tiers'), 'every tier kept as written: never rounded to a whole');

        $this->tapAs(Nav::to('cst', 'del', 'traffic', 50));
        $this->tapAs(Nav::to('cst', 'gone', 'traffic', 50));
        self::assertSame([['from' => 1, 'price' => '0.03']], $this->setting('custom_traffic_tiers'), 'the other tier untouched');

        $this->tapAs(Nav::to('csc'));
        self::assertStringContainsString("۵۰ گیگابایت × \u{2068}0.03 USDT\u{2069} = \u{2068}1.50 USDT\u{2069}", $this->said()[0], 'in Tether');
        self::assertStringContainsString('قیمت سرویس: <b>' . "\u{2068}1.80 USDT\u{2069} ≈ ۱۸۰٬۰۰۰ تومان", $this->said()[0], '50 GB × 0.03 + 30 days × 0.01, whole Toman at the rate');
    }

    private function setting(string $name): mixed
    {
        return $this->service(BotSettingsScreen::class)->present()[$name] ?? null;
    }
}

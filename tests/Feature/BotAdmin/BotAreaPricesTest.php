<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Core\Forms\Fields\Number;
use App\Core\Forms\Fields\Text;
use App\Modules\Bots\CurrentBot;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Settings\Services\PriceDisplay;
use App\Modules\Settings\Services\PriceSettings;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Admin\Sections\Panel\Search\SettingsEntry;
use App\Modules\Telegram\Admin\Sections\Panel\Search\SettingsIndex;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\BaseScreen;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Screens;
use App\Modules\Telegram\Admin\Ui\View;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Enums\UserRole;
use App\Support\Prices\CustomerPriceStyle;
use App\Support\Validation;
use Tests\BotTestCase;

/**
 * «💲 نمایش قیمت» from the bot (Sections\Bot\Settings\PricesCard): the `prices` group on «🤖 تنظیمات ربات» — which style
 * each place shows switched at a tap, each style's currency at a tap, its zeros tapped or typed, its unit typed or
 * emptied —, saved through the panel's own route and refused by its rules, each style's example following what is set
 * and a soft warning where a unit's words say other than its numbers; an agent's own bot edits its own shop's; the
 * settings search finds it by the words owners type. And the management itself reads full Toman whatever style
 * customers see (ForAdmins).
 */
final class BotAreaPricesTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
    }

    public function testTheCardIsOnTheMenuAndSaysTheDefaults(): void
    {
        $this->owner(UserRole::Admin);

        $this->send($this->tap(Nav::to('bs'), chat: self::OWNER));
        self::assertContains(Nav::to('bsd'), $this->callbacks(0));

        $this->send($this->tap(Nav::to('bsd'), chat: self::OWNER));
        $card = $this->said()[0];
        self::assertStringStartsWith('<b>💲 نمایش قیمت</b>', $card);
        foreach (['پیام‌های ربات', 'دکمه‌های ربات', 'مینی‌اپ و وب‌سایت'] as $place) {
            self::assertStringContainsString("{$place}: <b>اصلی</b>", $card, "{$place}: the main style, as before");
        }
        self::assertStringContainsString('<b>✨ نمایش سفارشی</b>', $card);
        self::assertStringContainsString('صفرهای حذف‌شده: <b>۳</b>', $card);
        self::assertStringContainsString('واحد نمایشی: <b>هزار تومان</b>', $card);
        self::assertStringContainsString('نمایش سفارشی: ۸۸۰٬۰۰۰ تومان ← <b>۸۸۰ هزار تومان</b>', $card, 'the example of each style');
        self::assertStringContainsString('نمایش اصلی: ۸۸۰٬۰۰۰ تومان ← <b>۸۸۰٬۰۰۰ تومان</b>', $card);
        self::assertStringContainsString('مدیرها همه‌جا مبلغ کامل به تومان می‌بینند', $card);
        self::assertStringNotContainsString('⚠️', $card, 'the defaults agree with their words');

        $buttons = $this->callbacks(0);
        foreach (['price_bot_messages', 'price_bot_buttons', 'price_web'] as $place) {
            self::assertContains(Nav::to('bsd', 'c', $place, 1), $buttons, "{$place}: the custom style a tap away");
        }
        self::assertContains(Nav::to('bsd', 'p', 0), $buttons);
        self::assertContains(Nav::to('bsd', 'p', 1), $buttons);
        self::assertContains('🔁 نمایش سفارشی برای پیام‌های ربات', $this->buttonLabels(0));
        foreach ($buttons as $data) {
            self::assertLessThanOrEqual(64, strlen($data), $data);
        }
    }

    public function testAPlaceSwitchesAtATapAndAStylesCurrencyZerosAndUnitAreSet(): void
    {
        $this->owner(UserRole::Admin);
        $display = $this->service(PriceDisplay::class);

        $this->send($this->tap(Nav::to('bsd', 'c', 'price_bot_messages', 1), chat: self::OWNER));
        self::assertSame('custom', $this->settings()['price_bot_messages'], 'saved through the panel\'s route');
        self::assertSame('۸۸۰ هزار تومان', $display->messages()->format(880_000), 'the bot\'s messages read the custom style now');
        self::assertSame('۸۸۰٬۰۰۰ تومان', $display->buttons()->format(880_000), 'the buttons still the main one');
        self::assertStringContainsString('پیام‌های ربات: <b>سفارشی</b>', $this->lastSaid());
        self::assertContains(Nav::to('bsd', 'c', 'price_bot_messages', 0), $this->callbacks($this->buttonsCall()), 'and back to the main one a tap away');

        // The custom style's part: its currency at a tap — the example following, the unit's «تومان» warned of.
        $this->send($this->tap(Nav::to('bsd', 'p', 0), chat: self::OWNER));
        self::assertStringStartsWith('<b>✨ نمایش سفارشی</b>', $this->said()[0]);
        self::assertStringContainsString('صفرهای حذف‌شده: ۸۸۰٬۰۰۰ تومان ← ۸۸۰ هزار تومان', $this->said()[0], 'its example, in the part');
        self::assertContains(Nav::to('bsd', 'c', 'price_custom_currency', 1), $this->callbacks(0));
        $this->send($this->tap(Nav::to('bsd', 'c', 'price_custom_currency', 1), chat: self::OWNER));
        self::assertSame('rial', $this->settings()['price_custom_currency']);
        self::assertStringStartsWith('<b>✨ نمایش سفارشی</b>', $this->lastSaid(), 'back in the part');
        self::assertStringContainsString('⚠️ نمایش سفارشی: واحد از تومان می‌گوید ولی عددها به ریال شمرده می‌شوند: ۸۸۰٬۰۰۰ تومان به شکل «۸٬۸۰۰ هزار تومان» دیده می‌شود.', $this->lastSaid());
        self::assertStringContainsString('⚠️ نمایش سفارشی: واحد «هزار» دارد ولی ۳ صفر حذف می‌شود: ۸۸۰٬۰۰۰ تومان به شکل «۸٬۸۰۰ هزار تومان» دیده می‌شود و مشتری مبلغ‌ها را ۱۰ برابر می‌خواند. با این واحد ۴ صفر حذف کنید.', $this->lastSaid(), 'a thousand Toman are four zeros of Rial');

        // Its zeros: each count a tap away, saying what 880,000 Toman becomes in Rial.
        $this->send($this->tap(Nav::to('bsd', 'e', 'price_custom_zeros'), chat: self::OWNER));
        self::assertContains(Nav::to('bsd', 'z', 'price_custom_zeros', 6), $this->callbacks(0));
        self::assertContains('✅ ۳ · ۸٬۸۰۰', $this->buttonLabels(0), 'the count in force marked');
        self::assertContains('۶ · ۸٫۸', $this->buttonLabels(0));
        $this->send($this->tap(Nav::to('bsd', 'z', 'price_custom_zeros', 4), chat: self::OWNER));
        self::assertSame(4, $this->settings()['price_custom_zeros']);
        self::assertStringContainsString('۸۸۰٬۰۰۰ تومان ← ۸۸۰ هزار تومان', $this->lastSaid(), '4 zeros of 8,800,000 Rial: 880');
        self::assertStringNotContainsString('مبلغ‌ها را', $this->lastSaid(), 'the scale agrees now');
        self::assertStringNotContainsString('واحد از تومان می‌گوید', $this->lastSaid(), 'and the currency: the figures are the thousands of Toman the unit says');

        // … or typed.
        $this->send($this->tap(Nav::to('bsd', 'e', 'price_custom_zeros'), chat: self::OWNER));
        $this->send($this->message('۲', chat: self::OWNER));
        self::assertSame(2, $this->settings()['price_custom_zeros']);

        // Its unit typed — the example and the warnings following —, then emptied: the number alone.
        $this->send($this->tap(Nav::to('bsd', 'e', 'price_custom_unit'), chat: self::OWNER));
        self::assertStringContainsString('هزار تومان', $this->said()[0], 'the value now');
        self::assertContains(Nav::to('bsd', 'x', 'price_custom_unit'), $this->callbacks(0), '«🗑 خالی کردن»');
        $this->send($this->message('ریال', chat: self::OWNER));
        self::assertSame('ریال', $this->settings()['price_custom_unit']);
        self::assertStringContainsString('۸۸٬۰۰۰ ریال', $this->lastSaid());
        self::assertStringNotContainsString('⚠️', $this->lastSaid(), 'Rial said in Rial, no scale claimed: nothing to warn of');
        self::assertSame('۸۸٬۰۰۰ ریال', $display->messages()->format(880_000));

        $this->send($this->tap(Nav::to('bsd', 'x', 'price_custom_unit'), chat: self::OWNER));
        self::assertSame('', $this->settings()['price_custom_unit']);
        self::assertStringContainsString('واحد نمایشی: <b>بدون واحد؛ فقط عدد</b>', $this->lastSaid());
        self::assertStringContainsString('⚠️ نمایش سفارشی: بدون واحد، مشتری نمی‌داند «۸۸٬۰۰۰» یعنی ۸۸۰٬۰۰۰ تومان', $this->lastSaid());
        self::assertSame('۸۸٬۰۰۰', $display->messages()->format(880_000));

        // Put back as it comes.
        $this->send($this->tap(Nav::to('bsd', 'e', 'price_custom_unit'), chat: self::OWNER));
        self::assertContains(Nav::to('bsd', 'd', 'price_custom_unit'), $this->callbacks(0), '«↩️ پیش‌فرض»');
        $this->send($this->tap(Nav::to('bsd', 'd', 'price_custom_unit'), chat: self::OWNER));
        self::assertSame('هزار تومان', $this->settings()['price_custom_unit']);

        // The main style's part has its own: the main style's currency, zeros and unit.
        $this->send($this->tap(Nav::to('bsd', 'p', 1), chat: self::OWNER));
        self::assertStringStartsWith('<b>🔹 نمایش اصلی</b>', $this->said()[0]);
        $this->send($this->tap(Nav::to('bsd', 'e', 'price_main_unit'), chat: self::OWNER));
        $this->send($this->message('ت', chat: self::OWNER));
        self::assertSame('ت', $this->settings()['price_main_unit']);
        self::assertSame('۸۸۰٬۰۰۰ ت', $display->buttons()->format(880_000));
    }

    public function testWhatThePanelRefusesIsRefusedInItsWordsAndNothingKept(): void
    {
        $this->owner(UserRole::Admin);
        $before = $this->settings();
        // The panel's own refusals, worded by the group's fields.
        $label = fn(string $name): string => match (true) {
            ($field = $this->service(BotSettingsScreen::class)->field($name)) instanceof Number, $field instanceof Text => $field->label,
            default => self::fail("no field {$name}"),
        };
        $zeros = sprintf('%s باید عددی بین 0 تا 6 باشد.', $label('price_custom_zeros'));

        $this->send($this->tap(Nav::to('bsd', 'e', 'price_custom_zeros'), chat: self::OWNER));
        $this->send($this->message('۹', chat: self::OWNER));
        self::assertStringContainsString($zeros, $this->said()[0], 'the panel\'s own refusal');

        $this->send($this->tap(Nav::to('bsd', 'e', 'price_custom_zeros'), chat: self::OWNER));
        $this->send($this->message('سه', chat: self::OWNER));
        self::assertStringContainsString(Words::NOT_NUMBER, $this->said()[0]);

        $this->send($this->tap(Nav::to('bsd', 'e', 'price_custom_unit'), chat: self::OWNER));
        $this->send($this->message(str_repeat('ت', 17), chat: self::OWNER));
        self::assertStringContainsString(Validation::tooLong($label('price_custom_unit'), 16), $this->said()[0]);

        // A forged count past the bounds: the panel's check, at a tap.
        $this->send($this->tap(Nav::to('bsd', 'z', 'price_custom_zeros', 9), chat: self::OWNER));
        self::assertStringContainsString($zeros, implode("\n", [(string) $this->popup(), ...$this->said()]));
        // … and a button naming no style's zeros changes nothing.
        $this->send($this->tap(Nav::to('bsd', 'z', 'price_custom_unit', 2), chat: self::OWNER));
        $this->send($this->tap(Nav::to('bsd', 'z', 'x', 2), chat: self::OWNER));

        self::assertSame($before, $this->settings(), 'nothing kept');
    }

    public function testTheWarningsFollowWhatTheUnitsWordsSay(): void
    {
        $this->owner(UserRole::Admin);

        $this->botSettings('prices', ['price_custom_zeros' => 6, 'price_main_unit' => 'ریال']);
        $this->send($this->tap(Nav::to('bsd'), chat: self::OWNER));
        $card = $this->said()[0];
        self::assertStringContainsString('⚠️ نمایش سفارشی: واحد «هزار» دارد ولی ۶ صفر حذف می‌شود: ۸۸۰٬۰۰۰ تومان به شکل «۰٫۸۸ هزار تومان» دیده می‌شود و مشتری مبلغ‌ها را ۱٬۰۰۰ برابر کمتر می‌خواند. با این واحد ۳ صفر حذف کنید.', $card, 'the panel\'s words');
        self::assertStringContainsString('⚠️ نمایش اصلی: واحد از ریال می‌گوید ولی عددها به تومان شمرده می‌شوند: ۸۸۰٬۰۰۰ تومان به شکل «۸۸۰٬۰۰۰ ریال» دیده می‌شود.', $card);

        $this->botSettings('prices', ['price_custom_unit' => 'میلیون تومان', 'price_main_currency' => 'rial']);
        $this->send($this->tap(Nav::to('bsd'), chat: self::OWNER));
        self::assertStringNotContainsString('⚠️', $this->said()[0], '«میلیون» with 6 zeros, «ریال» counted in Rial');
        self::assertStringContainsString('نمایش سفارشی: ۸۸۰٬۰۰۰ تومان ← <b>۰٫۸۸ میلیون تومان</b>', $this->said()[0]);

        // A Latin unit the admin typed: escaped, kept in its order.
        $this->botSettings('prices', ['price_custom_unit' => '<b>K', 'price_custom_zeros' => 3]);
        $this->send($this->tap(Nav::to('bsd'), chat: self::OWNER));
        self::assertStringContainsString(Fmt::e("\u{2068}۸۸۰ <b>K\u{2069}"), $this->said()[0]);

        // «۸۸۰ تومان» for 880,000 Toman is a shop's own way of writing it: no scale word, nothing judged by the zeros.
        $this->botSettings('prices', ['price_custom_unit' => 'تومان', 'price_main_unit' => 'ت']);
        $this->send($this->tap(Nav::to('bsd'), chat: self::OWNER));
        self::assertStringNotContainsString('⚠️ نمایش سفارشی', $this->said()[0]);
        self::assertStringContainsString('⚠️ نمایش اصلی: واحد از تومان می‌گوید ولی عددها به ریال شمرده می‌شوند', $this->said()[0], '«ت» alone is Toman');
    }

    /**
     * A unit naming the other currency is warned of unless the figures are exactly the amount in it — the panel's
     * unitProblems(), case for case.
     */
    public function testAUnitOfTheOtherCurrencyIsWarnedOfUnlessTheFiguresAreThatCurrencysAmount(): void
    {
        $this->owner(UserRole::Admin);
        $warning = '⚠️ نمایش سفارشی: واحد از ';
        $cases = [
            ['rial', 1, 'تومن', false, 'one zero of Rial dropped: Toman, as «تومن» says'],
            ['rial', 4, 'هزار تومان', false, 'four zeros of Rial: thousands of Toman'],
            ['rial', 1, '', false, 'no unit, the figures full Toman all the same'],
            ['rial', 0, 'تومان', true, 'Rial figures under «تومان»'],
            ['rial', 2, 'تومان', true, 'tens of Toman under «تومان»'],
            ['toman', 0, 'ریال', true, 'Toman figures under «ریال»'],
        ];
        foreach ($cases as [$currency, $zeros, $unit, $warned, $why]) {
            $this->botSettings('prices', ['price_custom_currency' => $currency, 'price_custom_zeros' => $zeros, 'price_custom_unit' => $unit]);
            $this->send($this->tap(Nav::to('bsd'), chat: self::OWNER));
            self::assertSame($warned, str_contains($this->said()[0], $warning), "{$currency}/{$zeros} «{$unit}»: {$why}");
            if ($unit === '') {
                self::assertStringNotContainsString('⚠️ نمایش سفارشی', $this->said()[0], $why);
            }
        }
        self::assertStringContainsString('⚠️ نمایش سفارشی: واحد از ریال می‌گوید ولی عددها به تومان شمرده می‌شوند: ۸۸۰٬۰۰۰ تومان به شکل «۸۸۰٬۰۰۰ ریال» دیده می‌شود.', $this->said()[0], 'the panel\'s words');
    }

    public function testAStyleKeptWithAValueItDoesNotTakeShowsItsDefaultsAsCustomersReadIt(): void
    {
        $this->owner(UserRole::Admin);
        $this->service(Settings::class)->set('prices.custom_unit', str_repeat('ت', 17));

        $this->send($this->tap(Nav::to('bsd'), chat: self::OWNER));

        self::assertStringContainsString('نمایش سفارشی: ۸۸۰٬۰۰۰ تومان ← <b>۸۸۰ هزار تومان</b>', $this->said()[0], 'the custom style\'s defaults whole, never full Toman under its zeros');
        self::assertSame('۸۸۰ هزار تومان', $this->service(PriceSettings::class)->custom()->format(880_000), 'as customers read it');
    }

    public function testTheTextsVariablesShowEachSampleEscapedOnce(): void
    {
        $this->owner(UserRole::Admin);
        $this->botSettings('prices', ['price_custom_currency' => 'toman', 'price_custom_zeros' => 1, 'price_custom_unit' => 'T&C', 'price_bot_messages' => 'custom']);

        $this->send($this->tap(Nav::to('txv', 'vars', BotText::WalletHistory->value), chat: self::OWNER));
        self::assertStringContainsString('<i>(نمونه: ➕ ' . "\u{2068}۵٬۰۰۰ T&amp;C\u{2069}", $this->said()[0], 'an HTML sample: its text as the customer reads it, escaped once');
        self::assertStringNotContainsString('&amp;amp;', $this->said()[0]);

        $this->send($this->tap(Nav::to('txv', 'vars', BotText::PlanDetails->value), chat: self::OWNER));
        self::assertStringContainsString("<i>(نمونه: \u{2068}۱۲٬۰۰۰ T&amp;C\u{2069})</i>", $this->said()[0], 'a plain one: escaped once');

        $this->send($this->tap(Nav::to('txv', 'vars', BotText::PaySuccessConfigs->value), chat: self::OWNER));
        self::assertStringContainsString('?type=tcp&amp;security=reality', $this->said()[0], 'a config\'s «&» in its HTML sample');
        self::assertStringNotContainsString('&amp;amp;', $this->said()[0]);
    }

    public function testAnAgentsBotEditsItsOwnShopsDisplayAndTheOwnerWorksItThere(): void
    {
        $this->owner(UserRole::Admin);
        $shop = $this->agentBot();
        $theirs = fn(): array => CurrentBot::run($shop, fn(): array => $this->service(BotSettingsScreen::class)->present());

        $this->sendTo($shop, $this->tap(Nav::to('bs'), chat: self::AGENT_TELEGRAM_ID));
        self::assertContains(Nav::to('bsd'), $this->callbacks(0), 'on an agent\'s menu too');
        $this->sendTo($shop, $this->tap(Nav::to('bsd', 'c', 'price_bot_buttons', 1), chat: self::AGENT_TELEGRAM_ID));
        self::assertSame('custom', $theirs()['price_bot_buttons'], 'saved in the agent\'s shop');
        self::assertSame('main', $this->settings()['price_bot_buttons'], 'the main shop\'s untouched');
        self::assertSame('۸۸۰ هزار تومان', CurrentBot::run($shop, fn(): string => $this->service(PriceDisplay::class)->buttons()->format(880_000)));

        // The owner in the agent's shop: its values said and saved there, not the main shop's.
        CurrentBot::run($shop, fn() => $this->botSettings('prices', ['price_custom_unit' => 'ت']));
        $this->send($this->tap(Nav::to('shop', 'pick', $shop->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('bsd'), chat: self::OWNER));
        self::assertStringContainsString('نمایش سفارشی: ۸۸۰٬۰۰۰ تومان ← <b>۸۸۰ ت</b>', $this->said()[0], 'the shop worked, not the one the bot runs in');
        $this->send($this->tap(Nav::to('bsd', 'c', 'price_web', 1), chat: self::OWNER));
        self::assertSame('custom', $theirs()['price_web']);
        self::assertSame('main', $this->settings()['price_web']);
    }

    public function testTheSettingsSearchFindsItByItsWords(): void
    {
        $this->owner(UserRole::Admin);

        foreach (['قیمت', 'تومان', 'ریال', 'واحد', 'صفر', 'تومن', 'price'] as $word) {
            $screens = array_map(static fn(SettingsEntry $entry): string => $entry->screen, SettingsIndex::find($word, static fn(): bool => true));
            self::assertContains('bsd', $screens, "«{$word}»");
        }

        $this->send($this->tap(Nav::to('ss'), chat: self::OWNER));
        $this->send($this->message('نمایش قیمت', chat: self::OWNER));
        $found = $this->callbacks($this->windowCall());
        self::assertSame(Nav::to('bsd'), $found[0] ?? null, 'the card first');
        self::assertContains(Nav::to('bsd', 'p', 0), $found, '«نمایش سفارشی», its part');

        // A style's zeros found: asked at once, its counts a tap away; a place found: its choices, never a flip.
        $this->send($this->tap(Nav::to('bsd', 'f', 'price_main_zeros'), chat: self::OWNER));
        self::assertStringContainsString('<b>✍️ صفرهای حذف‌شده</b>', $this->said()[0]);
        self::assertStringContainsString('نمایش اصلی', $this->said()[0], 'the part it is on, in its path');
        self::assertContains(Nav::to('bsd', 'z', 'price_main_zeros', 3), $this->callbacks(0));
        $this->send($this->tap(Nav::to('bsd', 'f', 'price_web'), chat: self::OWNER));
        self::assertContains(Nav::to('bsd', 'c', 'price_web', 1), $this->callbacks(0));
        self::assertSame('main', $this->settings()['price_web']);
    }

    public function testTheManagementReadsFullTomanWhateverStyleCustomersSee(): void
    {
        $this->owner(UserRole::Admin);
        $this->botSettings('prices', ['price_bot_messages' => 'custom']);
        $method = (new PaymentMethod())->forceFill(['label' => 'کارت به کارت', 'min_amount' => '10000', 'max_amount' => '500000']);
        $customers = CustomerPriceStyle::run($this->service(PriceDisplay::class)->messages(), static fn(): string => PaymentMethods::boundsInWords($method));
        self::assertStringContainsString('۱۰ هزار تومان', $customers, 'what a customer reads of the bounds now');

        // A screen of the management worded by the shop's services: run outside the customers' style.
        $probe = new class ($method) extends BaseScreen {
            public function __construct(private readonly PaymentMethod $method) {}

            public function show(Admin $admin, array $args): View
            {
                return View::make('روش')->line(Fmt::e(PaymentMethods::boundsInWords($this->method)));
            }
        };
        $made = new \ReflectionProperty(Screens::class, 'made');
        $screens = $this->service(Screens::class);
        $made->setValue($screens, ['prb' => $probe] + (array) $made->getValue($screens));
        try {
            $this->send($this->tap(Nav::to('prb'), chat: self::OWNER));
        } finally {
            $left = (array) $made->getValue($screens);
            unset($left['prb']);
            $made->setValue($screens, $left);
        }
        self::assertStringContainsString('برای مبلغ‌های بین ۱۰٬۰۰۰ تومان و ۵۰۰٬۰۰۰ تومان است', $this->said()[0]);
    }

    /** @return array<string, mixed> Every bot settings field as the panel reads them. */
    private function settings(): array
    {
        return $this->service(BotSettingsScreen::class)->present();
    }
}

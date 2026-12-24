<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Bots\CurrentBot;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\BotSettings;
use App\Modules\Telegram\Qr\QrBackground;
use App\Modules\Telegram\Session\SessionStore;
use App\Modules\Users\Enums\UserRole;
use GuzzleHttp\Psr7\Response;
use Tests\BotTestCase;
use Tests\Support\Pixel;

/**
 * «🤖 تنظیمات ربات» from the bot (Sections\Bot\Settings): every card of the panel's page on its menu, a switch flipped at a
 * tap and a value typed, each saved through the panel's own route and refused by its rules; the cards' own ways — the
 * amounts with prices, a method switched off taking automatic renewal's with it, a plan picked, the QR picture sent —;
 * and all of it for a shop's admin, as for the owner.
 */
final class BotAreaSettingsTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
    }

    public function testTheMenuHasEveryCardAndASwitchSavesAtATap(): void
    {
        $this->owner(UserRole::Admin);

        $this->send($this->tap(Nav::to('hc'), chat: self::OWNER));
        self::assertContains(Nav::to('bs'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('bs'), chat: self::OWNER));
        foreach (['bsg', 'bsn', 'bsw', 'bst', 'bsp', 'bsq', 'bsr', 'bsx', 'bsm', 'bse', 'bsv', 'bsc'] as $card) {
            self::assertContains(Nav::to($card), $this->callbacks(0), $card);
        }
        foreach (['ch', 'rg', 'bsf', 'dcs', 'gcs', 'whs', 'cbs', 'lts', 'tss', 'css'] as $elsewhere) {
            self::assertNotContains(Nav::to($elsewhere, 'show', 'from.bs'), $this->callbacks(0), "{$elsewhere}: reached from its own feature alone");
        }
        self::assertStringContainsString('کانال‌های اجباری و گروه گزارش‌ها', $this->said()[0], 'the folded help says where they went');

        $this->send($this->tap(Nav::to('bsg'), chat: self::OWNER));
        self::assertStringContainsString('ربات فعال باشد', $this->said()[0]);
        self::assertContains(Nav::to('bsg', 'e', 'enabled', 0), $this->callbacks(0), 'the switch\'s button carries the value it sets');

        // Off holds every customer back: asked first; a second «yes» (a double tap) changes nothing more.
        $this->send($this->tap(Nav::to('bsg', 'e', 'enabled', 0), chat: self::OWNER));
        self::assertTrue($this->service(BotSettings::class)->enabled(), 'asked, not done');
        self::assertContains(Nav::to('bsg', 'e', 'enabled', 0, 'y'), $this->callbacks(0));
        self::assertContains(Nav::to('bsg', 'v'), $this->callbacks(0), '«✖️ انصراف» back to the card');
        $this->send($this->tap(Nav::to('bsg', 'e', 'enabled', 0, 'y'), chat: self::OWNER));
        self::assertFalse($this->service(BotSettings::class)->enabled(), 'saved through the panel\'s route');
        self::assertStringContainsString('ذخیره شد', (string) $this->popup());
        $this->send($this->tap(Nav::to('bsg', 'e', 'enabled', 0, 'y'), chat: self::OWNER));
        self::assertFalse($this->service(BotSettings::class)->enabled());
        self::assertStringContainsString('از قبل خاموش است', (string) $this->popup(), 'a stale button sets what it said, never the opposite');

        $this->send($this->tap(Nav::to('bs'), chat: self::OWNER));
        self::assertStringContainsString('ربات خاموش است', $this->said()[0], 'said over the menu, as over the panel\'s page');
        self::assertStringContainsString('مالک، نماینده و مدیران ربات', $this->said()[0]);

        $this->send($this->tap(Nav::to('bsg', 'e', 'enabled', 1), chat: self::OWNER));
        self::assertTrue($this->service(BotSettings::class)->enabled(), 'on again at one tap');

        $this->send($this->tap(Nav::to('bsg', 'e', 'phone_required', 1), chat: self::OWNER));
        self::assertFalse($this->settings()['phone_required'], 'the phone rule on is asked first');
        $this->send($this->tap(Nav::to('bsg', 'e', 'phone_required', 1, 'y'), chat: self::OWNER));
        self::assertTrue($this->settings()['phone_required']);

        $this->send($this->tap(Nav::to('bsg', 'help'), chat: self::OWNER));
        self::assertStringContainsString('برای تعطیلی موقت', $this->said()[0], 'a switch\'s hint, one tap away');
    }

    public function testACardOpenedFromTheMenuGoesBackThereAndFromItsOwnPlaceToThat(): void
    {
        $this->owner(UserRole::Admin);

        // A program's card: back to the menu it was opened from, across its own actions — and to its list otherwise.
        $this->send($this->tap(Nav::to('dcs', 'show', 'from.bs'), chat: self::OWNER));
        self::assertContains(Nav::to('bs'), $this->callbacks(0));
        self::assertContains(Nav::to('dcs', 'help'), $this->callbacks(0), 'every card has its hints one tap away');
        $this->send($this->tap(Nav::to('dcs', 'e', 'agents_without_perks', 1), chat: self::OWNER));
        self::assertContains(Nav::to('bs'), $this->callbacks($this->buttonsCall()), 'still, after a switch');
        $this->send($this->tap(Nav::to('dcs', 'e', 'hold_minutes'), chat: self::OWNER));
        self::assertContains(Nav::to('dcs', 'v'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('dcs', 'v'), chat: self::OWNER));
        self::assertContains(Nav::to('bs'), $this->callbacks(0), 'still, after a question left');
        $this->send($this->tap(Nav::to('dcs'), chat: self::OWNER));
        self::assertNotContains(Nav::to('bs'), $this->callbacks(0));
        self::assertContains(Nav::to('dc'), $this->callbacks(0), 'opened from its own list: back there');

        // The channels and the report group: back to the menu, through their own screens.
        $channel = $this->channel(-1001000000009, 'اخبار');
        $this->send($this->tap(Nav::to('ch', 'show', 'from.bs'), chat: self::OWNER));
        self::assertContains(Nav::to('bs'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('chv', 'show', $channel->id), chat: self::OWNER));
        self::assertContains(Nav::to('ch', 'v'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('ch', 'v'), chat: self::OWNER));
        self::assertContains(Nav::to('bs'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('ch'), chat: self::OWNER));
        self::assertContains(Nav::to('hb'), $this->callbacks(0), 'from the hub: back to the hub');

        $this->send($this->tap(Nav::to('rg', 'show', 'from.bs'), chat: self::OWNER));
        $this->send($this->tap(Nav::to('rgt'), chat: self::OWNER));
        self::assertContains(Nav::to('rg', 'v'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('rg', 'v'), chat: self::OWNER));
        self::assertContains(Nav::to('bs'), $this->callbacks(0));
    }

    public function testAListOfNumbersIsSentAsTypedAndAPartThatIsNoNumberRefused(): void
    {
        $this->owner(UserRole::Admin);
        $this->botSettings('wallet', ['topup_presets' => [50_000]]);

        foreach (['پنجاه هزار', '50000 1oo000'] as $typed) {
            $this->send($this->tap(Nav::to('bsw', 'e', 'topup_presets'), chat: self::OWNER));
            $this->send($this->message($typed, chat: self::OWNER));
            self::assertSame([50_000], $this->settings()['topup_presets'], "«{$typed}»: refused whole, nothing trimmed");
            self::assertStringStartsWith('<b>⚠️', $this->said()[0]);
        }
    }

    public function testTheExtrasRefusalSaysWhichPartFailed(): void
    {
        $this->owner(UserRole::Admin);
        $this->botSettings('extras', ['extras_enabled' => true]);

        $this->send($this->tap(Nav::to('bsx', 'e', 'extra_traffic_options'), chat: self::OWNER));
        $this->send($this->message('10=30000، بیست', chat: self::OWNER));
        self::assertStringContainsString('«بیست» خوانده نشد', $this->said()[0]);
    }

    public function testTheOwnerSavesAnAgentShopsCardInThatShop(): void
    {
        $this->owner(UserRole::Admin);
        $shop = $this->agentBot();
        $present = fn(): array => CurrentBot::run($shop, fn(): array => $this->service(BotSettingsScreen::class)->present());
        self::assertFalse($present()['expiry_reminder'] ?? true);

        $this->send($this->tap(Nav::to('shop', 'pick', $shop->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('rgt'), chat: self::OWNER));
        self::assertSame([], array_intersect([Nav::to('rgt', 'e', 'report_agency', 0), Nav::to('rgt', 'e', 'report_agency', 1)], $this->callbacks(0)), 'an agent\'s group has no agency topic');
        $this->send($this->tap(Nav::to('bsm', 'e', 'expiry_reminder', 1), chat: self::OWNER));
        self::assertTrue($present()['expiry_reminder'], 'saved in the shop worked');
        self::assertFalse($this->settings()['expiry_reminder'], 'the main shop\'s untouched');
    }

    public function testATypedValueIsSavedAndAWarningFollowsTheValues(): void
    {
        $this->owner(UserRole::Admin);
        $this->botSettings('general', ['support_contact' => '@old_support']);
        $this->botSettings('payments', ['card_to_support' => true]);

        $this->send($this->tap(Nav::to('bsg', 'e', 'support_contact'), chat: self::OWNER));
        self::assertStringContainsString('@old_support', $this->said()[0], 'the value now');
        self::assertContains(Nav::to('bsg', 'x', 'support_contact'), $this->callbacks(0), 'an optional field may be emptied');

        $this->send($this->message('@my_support', chat: self::OWNER));
        self::assertSame('@my_support', $this->service(BotSettings::class)->supportContact());
        self::assertStringContainsString('ذخیره شد', $this->said()[0]);

        $this->send($this->tap(Nav::to('bsg', 'x', 'support_contact'), chat: self::OWNER));
        self::assertSame('', $this->service(BotSettings::class)->supportContact());
        self::assertStringContainsString('بدون راه ارتباط با پشتیبانی کار نمی‌کند', $this->said()[0], 'the panel\'s warning, as the values now stand');
    }

    public function testAmountsAreReadAsTypedAndTheRulesRefuseWhatTheyRefuse(): void
    {
        $this->owner(UserRole::Admin);

        $this->send($this->tap(Nav::to('bsw', 'e', 'topup_presets'), chat: self::OWNER));
        $this->send($this->message('50000، ۱۰۰۰۰۰', chat: self::OWNER));
        self::assertSame([50_000, 100_000], $this->settings()['topup_presets']);

        $this->send($this->tap(Nav::to('bsw', 'e', 'topup_min'), chat: self::OWNER));
        $this->send($this->message('۵۰ هزار تومان', chat: self::OWNER));
        self::assertSame(50_000, $this->settings()['topup_min']);

        $this->send($this->tap(Nav::to('bsw', 'e', 'topup_min'), chat: self::OWNER));
        foreach (['10' => 'below the least the panel takes', '-20000' => 'no amount', '2e4' => 'no 20,000', '۲۰٬۵' => 'no 205', '20000 30000' => 'two numbers', '۲۰۰۰۰ ریال' => 'another unit', str_repeat('9', 5000) => 'past any amount'] as $typed => $why) {
            $this->send($this->message((string) $typed, chat: self::OWNER));
            self::assertSame(50_000, $this->settings()['topup_min'], "{$why}: nothing kept");
            self::assertStringStartsWith('<b>⚠️ ', $this->said()[0], "{$why}: said over the question");
            self::assertSame(Admin::INPUT, $this->service(SessionStore::class)->load(self::OWNER)->state(), "{$why}: which still waits");
        }
    }

    public function testTheAmountsOfferedAreTypedWithTheirPrices(): void
    {
        $this->owner(UserRole::Admin);

        $this->send($this->tap(Nav::to('bsx', 'e', 'extras_enabled', 1), chat: self::OWNER));
        self::assertTrue($this->settings()['extras_enabled']);
        self::assertContains(Nav::to('bsx', 'p', 0), $this->callbacks($this->buttonsCall()), 'the price list, a part each, shown while extras are sold');
        $this->send($this->tap(Nav::to('bsx', 'p', 0), chat: self::OWNER));
        self::assertContains(Nav::to('bsx', 'e', 'extra_traffic_options'), $this->callbacks($this->buttonsCall()), '«حجم اضافه»: its own fields');

        $this->send($this->tap(Nav::to('bsx', 'e', 'extra_traffic_options'), chat: self::OWNER));
        $this->send($this->message('10=30000، 20', chat: self::OWNER));
        self::assertSame([], $this->settings()['extra_traffic_options'], 'an amount with no price, and no unit price: refused');
        self::assertStringContainsString('قیمت ندارد', implode("\n", $this->said()));

        $this->send($this->message("10=30000\n۲۰=۵۵۰۰۰", chat: self::OWNER));
        self::assertSame([10, 20], array_column($this->settings()['extra_traffic_options'], 'quantity'));
        self::assertStringContainsString('۱۰ گیگابایت · ۳۰٬۰۰۰ تومان', $this->said()[0]);
    }

    public function testAGroupedPriceOrAmountOfferedIsNeverReadAsAnother(): void
    {
        $this->botSettings('extras', ['extras_enabled' => true, 'extra_traffic_price' => '3000']);
        $this->owner(UserRole::Admin);
        $options = fn(): array => $this->settings()['extra_traffic_options'];

        $this->send($this->tap(Nav::to('bsx', 'e', 'extra_traffic_options'), chat: self::OWNER));
        $this->send($this->message('10=30,500، 20', chat: self::OWNER));
        self::assertSame([['quantity' => 10, 'price' => '30500.00'], ['quantity' => 20, 'price' => null]], $options(), 'never 10 at 30 Toman and a 500 GB button');

        $this->send($this->tap(Nav::to('bsx', 'e', 'extra_traffic_options'), chat: self::OWNER));
        $this->send($this->message('5 10', chat: self::OWNER));
        self::assertStringContainsString('«5 10» خوانده نشد', implode("\n", $this->said()));
        self::assertSame([10, 20], array_column($options(), 'quantity'), 'never 510 GB: asked again');

        $this->send($this->message('۱۰ = ۵۰ هزار تومان', chat: self::OWNER));
        self::assertSame([['quantity' => 10, 'price' => '50000.00']], $options());
    }

    public function testAMethodSwitchedOffTakesAutomaticRenewalsWithIt(): void
    {
        $this->owner(UserRole::Admin);

        $this->send($this->tap(Nav::to('bsr', 'e', 'renew_reset_traffic', 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('bsr', 'e', 'renew_default_method'), chat: self::OWNER));
        self::assertContains(Nav::to('bsr', 'pk', 'renew_default_method', 'reset_traffic'), $this->callbacks($this->buttonsCall()), 'picked among the methods switched on');
        self::assertNotContains(Nav::to('bsr', 'pk', 'renew_default_method', 'reset_time'), $this->callbacks($this->buttonsCall()));
        $this->send($this->tap(Nav::to('bsr', 'pk', 'renew_default_method', 'reset_traffic'), chat: self::OWNER));
        self::assertSame('reset_traffic', $this->settings()['renew_default_method']);

        $this->send($this->tap(Nav::to('bsr', 'e', 'renew_reset_traffic', 0), chat: self::OWNER));
        self::assertFalse($this->settings()['renew_reset_traffic']);
        self::assertSame('extend', $this->settings()['renew_default_method'], 'the first still on, in the same save');
    }

    public function testPlansChangingOnRenewalIsASwitchOfTheRenewalCardWordForWordThePanels(): void
    {
        $this->owner(UserRole::Admin);

        $this->send($this->tap(Nav::to('bsr'), chat: self::OWNER));
        self::assertStringContainsString('تغییر پلن در تمدید', $this->said()[0], 'on the card itself, in no part');
        self::assertContains(Nav::to('bsr', 'e', 'renewal_plan_change', 0), $this->callbacks(0));
        self::assertTrue($this->settings()['renewal_plan_change'], 'on as it comes');

        $this->send($this->tap(Nav::to('bsr', 'e', 'renewal_plan_change', 0), chat: self::OWNER));
        self::assertFalse($this->settings()['renewal_plan_change'], 'saved through the panel\'s route');
        $this->send($this->tap(Nav::to('bsr', 'e', 'renewal_plan_change', 1), chat: self::OWNER));
        self::assertTrue($this->settings()['renewal_plan_change']);

        $this->send($this->tap(Nav::to('bsr', 'help'), chat: self::OWNER));
        self::assertStringContainsString('فقط پلن‌هایی پیشنهاد می‌شوند که روی همان اینباندهای سرویس او فروخته می‌شوند', $this->said()[0]);
        $panel = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/panel/src/components/bot/settings/renewal-section.tsx');
        foreach (['تغییر پلن در تمدید', 'روشن: مشتری هنگام تمدید (ربات و سایت) می‌تواند به جای پلن فعلی، پلن دیگری از همان سرور را انتخاب کند'] as $words) {
            self::assertStringContainsString($words, $panel, 'the panel\'s switch says the same');
        }
    }

    /**
     * «آستانه مجاز تمدید» counts on the period in use — its end, its traffic —, not the service's end or traffic: a
     * renewal ahead is replaced by the next one. Said so under the numbers and in the card's help, word for word the
     * panel's.
     */
    public function testTheRenewalWindowSaysItCountsOnThePeriodInUseWordForWordThePanels(): void
    {
        $this->owner(UserRole::Admin);

        $this->send($this->tap(Nav::to('bsr', 'e', 'renew_window_days'), chat: self::OWNER));
        $this->send($this->message('3', chat: self::OWNER));
        $this->send($this->tap(Nav::to('bsr', 'e', 'renew_window_percent'), chat: self::OWNER));
        $this->send($this->message('20', chat: self::OWNER));
        self::assertSame([3, 20], [$this->settings()['renew_window_days'], $this->settings()['renew_window_percent']]);
        $this->send($this->tap(Nav::to('bsr', 'p', 0), chat: self::OWNER));
        $said = implode("\n", $this->said());
        $days = 'روز مانده به پایان دوره فعلی سرویس، مشتری می‌تواند آن را تمدید کند.';
        $percent = 'از حجم دوره فعلی سرویس یا کمتر مانده باشد، مشتری می‌تواند آن را تمدید کند.';
        self::assertStringContainsString('از ۳ ' . $days, $said);
        self::assertStringContainsString('وقتی ۲۰٪ ' . $percent, $said);
        self::assertStringNotContainsString('به پایان سرویس،', $said);

        $this->send($this->tap(Nav::to('bsr'), chat: self::OWNER));
        $this->send($this->tap(Nav::to('bsr', 'help'), chat: self::OWNER));
        $about = 'روزها تا پایان دوره فعلی سرویس شمرده می‌شود و درصد از حجم همان دوره؛ تمدیدی که دوره‌اش هنوز شروع نشده حساب نمی‌شود، چون تمدید تازه جای آن را می‌گیرد.';
        self::assertStringContainsString($about, $this->said()[0]);
        $panel = (string) file_get_contents(dirname(__DIR__, 3) . '/resources/panel/src/components/bot/settings/renewal-section.tsx');
        foreach ([$days, $percent, $about] as $words) {
            self::assertStringContainsString($words, $panel, 'the panel\'s card says the same');
        }
    }

    public function testTheReferralRewardsPlanIsPickedAmongThePlans(): void
    {
        $this->owner(UserRole::Admin);
        $plan = $this->plan(['name' => 'جایزه ماهانه']);
        $this->inlineStartMenu();

        $this->send($this->tap(Nav::to('bsf', 'e', 'referral_enabled', 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('bsf', 'e', 'referral_reward_every'), chat: self::OWNER));
        $this->send($this->message('3', chat: self::OWNER));
        self::assertSame(0, $this->settings()['referral_reward_every'], 'a count with no plan: refused');
        self::assertStringContainsString('پلن جایزه را انتخاب کنید', $this->said()[0]);

        $this->send($this->tap(Nav::to('bsf', 'e', 'referral_reward_plan_id'), chat: self::OWNER));
        self::assertContains(Nav::to('bsf', 'pk', 'referral_reward_plan_id', $plan->id), $this->callbacks($this->buttonsCall()));
        $this->send($this->tap(Nav::to('bsf', 'pk', 'referral_reward_plan_id', $plan->id), chat: self::OWNER));
        self::assertSame($plan->id, $this->settings()['referral_reward_plan_id']);
        self::assertStringContainsString('جایزه ماهانه', $this->said()[0], 'the plan by its name');
        self::assertStringContainsString('دکمه «زیرمجموعه‌گیری» در منوی ربات نیست', $this->said()[0], 'a program with no way to it on the menu is warned of');

        $this->send($this->tap(Nav::to('bsf', 'e', 'referral_reward_every'), chat: self::OWNER));
        $this->send($this->message('3', chat: self::OWNER));
        self::assertSame(3, $this->settings()['referral_reward_every']);
    }

    public function testAPatternShowsTheNameItGivesAndTheReportTopicsSwitch(): void
    {
        $this->owner(UserRole::Admin);

        $this->send($this->tap(Nav::to('bsn', 'e', 'name_pattern'), chat: self::OWNER));
        self::assertStringContainsString('{username}', $this->said()[0], 'the variables listed where it is typed');
        $this->send($this->message('shop_{n}', chat: self::OWNER));
        self::assertSame('shop_{n}', $this->settings()['name_pattern']);
        self::assertStringContainsString('نمونه:', $this->said()[0]);

        $this->send($this->tap(Nav::to('rgt', 'e', 'report_purchases', 0), chat: self::OWNER));
        self::assertFalse($this->settings()['report_purchases']);
        // Many switches alike: chips, the state said once — on the chip, not in a summary too.
        $topics = array_merge(...$this->inlineKeyboard($this->windowCall()));
        self::assertContains(['text' => '⏸ خریدها', 'callback_data' => Nav::to('rgt', 'e', 'report_purchases', 1)], $topics, 'the chip says its state and carries the other');
        self::assertContains('🟢 تمدیدها', array_column($topics, 'text'));
        self::assertStringNotContainsString('خریدها: <b>', implode("\n", $this->said()));

        // The daily report's time beside them, said and typed as a clock is — a bare hour on the dot.
        self::assertStringContainsString('ساعت گزارش روزانه: <b>۰۰:۰۰</b>', implode("\n", $this->said()));
        $this->send($this->tap(Nav::to('rgt', 'e', 'daily_report_time'), chat: self::OWNER));
        $this->send($this->message('۹', chat: self::OWNER));
        self::assertSame('09:00', $this->settings()['daily_report_time']);
        self::assertStringContainsString('ساعت گزارش روزانه: <b>۰۹:۰۰</b>', implode("\n", $this->said()));
        $this->send($this->tap(Nav::to('rgt', 'e', 'daily_report_time'), chat: self::OWNER));
        self::assertStringContainsString('<code>09:00</code>', $this->said()[0], 'the time now, to copy as it is taken back');
        $this->send($this->message('21.45', chat: self::OWNER));
        self::assertSame('21:45', $this->settings()['daily_report_time']);
        self::assertStringContainsString('ساعت گزارش روزانه: <b>۲۱:۴۵</b>', implode("\n", $this->said()));

        // Its bounds said where it is typed, its default at a tap; a time past them refused, the time kept.
        $this->send($this->tap(Nav::to('rgt', 'e', 'daily_report_time'), chat: self::OWNER));
        self::assertStringContainsString(Words::LIMITS . ': از ۰۰:۰۰ تا ۲۳:۵۹', $this->said()[0]);
        self::assertContains(Nav::to('rgt', 'd', 'daily_report_time'), $this->callbacks($this->buttonsCall()), '«↩️ پیش‌فرض» while it holds another time');
        $this->send($this->message('24:00', chat: self::OWNER));
        self::assertSame('21:45', $this->settings()['daily_report_time'], '24:00 is no time of the day');
        self::assertStringContainsString('ساعت گزارش روزانه را به شکل ۰۹:۳۰ بنویسید', implode("\n", [...$this->said(), (string) $this->popup()]), 'the panel\'s refusal');
        $this->send($this->tap(Nav::to('rgt', 'd', 'daily_report_time'), chat: self::OWNER));
        self::assertSame('00:00', $this->settings()['daily_report_time'], 'back to its default');
    }

    public function testTheQrPictureIsSentSeenAndPutBack(): void
    {
        $this->owner(UserRole::Admin);
        $png = Pixel::PNG;

        $this->send($this->tap(Nav::to('bsq'), chat: self::OWNER));
        self::assertStringContainsString('پیش‌فرض', $this->said()[0]);
        $this->send($this->tap(Nav::to('bsq', 'up'), chat: self::OWNER));
        $this->telegram()->on('getFile', static fn(): array => ['file_path' => 'photos/bg.png', 'file_size' => strlen($png)]);
        $this->telegram()->on('bg.png', static fn(): Response => new Response(200, [], $png));
        $this->send($this->message(null, ['photo' => [['file_id' => 'bg-1', 'file_size' => strlen($png)]]], chat: self::OWNER));
        self::assertSame('background.png', $this->service(Settings::class)->get(QrBackground::KEY), 'uploaded through the panel\'s route');
        self::assertStringContainsString('آپلودشده', implode("\n", $this->said()));

        $this->send($this->tap(Nav::to('bsq', 'back'), chat: self::OWNER));
        $this->send($this->tap($this->marked(Nav::to('bsq', 'gone')), chat: self::OWNER));
        self::assertNull($this->service(Settings::class)->get(QrBackground::KEY));
    }

    public function testAShopsAdminTurnsTheBotOffAndOnAsTheOwnerDoes(): void
    {
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);

        $this->send($this->tap(Nav::to('bs'), chat: 7100));
        self::assertStringContainsString('تنظیمات ربات', $this->said()[0], 'the menu, not the home');
        self::assertContains(Nav::to('bsg'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('bsg', 'e', 'enabled', 0, 'y'), chat: 7100));
        self::assertFalse($this->service(BotSettings::class)->enabled(), 'off, through the panel\'s route');
        $this->send($this->tap(Nav::to('bsg', 'e', 'enabled', 1), chat: 7100));
        self::assertTrue($this->service(BotSettings::class)->enabled(), 'and on again');
    }

    /** @return array<string, mixed> Every bot settings field as the panel reads them. */
    private function settings(): array
    {
        return $this->service(BotSettingsScreen::class)->present();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Imports\MirzaBot;

use App\Modules\Imports\Migrators\MirzaBot\ShopSettings;
use App\Modules\Imports\Records\ImportedSettings;
use App\Modules\Imports\Survey\LeftBehind;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\ArrayStaged;

/**
 * The shop-wide settings of a bot of MirzaBot's line read into the shop's own: MirzaBot 0.9.3's `config` rows and the
 * wide `setting` row Faoxima (and an older MirzaBot) keeps; each group at its fixed place, resumable; money and access
 * left switched off and said so; the renewal method, the clients' naming and the custom service only when every panel
 * agrees; what has no home named.
 */
final class ShopSettingsTest extends TestCase
{
    private const PRICED = '{"f":"3000","n":"2500","n2":"2000"}';

    public function testMirzaBotsSettingsComeEachGroupAtItsPlace(): void
    {
        $records = iterator_to_array(ShopSettings::settings($this->mirzaBot()));

        self::assertSame(range(1, 12), array_keys($records), 'every group, at its fixed place');
        self::assertSame(['reminders.expiry' => true, 'reminders.expiry_days' => 3, 'reminders.traffic' => false], $records[1]->values, 'the traffic reminder comes off: the shop\'s percent would remind every imported service past it at once');
        self::assertSame(['reminders.expiry' => 'cron_status.day', 'reminders.expiry_days' => 'daywarn', 'reminders.traffic' => 'cron_status.volume'], $records[1]->sources);
        self::assertSame([['expired.cleanup_hours' => 48], 'expired.cleanup'], [$records[2]->values, $records[2]->guard], 'two days, in hours; its switch never written');
        self::assertSame([['test.per_user' => 2, 'test.cleanup' => true], 'test.enabled'], [$records[3]->values, $records[3]->guard]);
        self::assertSame(['renewal.method_extend' => true, 'renewal.method_reset_traffic' => false, 'renewal.method_reset_time' => false, 'renewal.default_method' => 'extend', 'renewal.carry_traffic' => true], $records[4]->values, 'a key and a legacy label agreeing, a closed panel too; the hand-sold one not asked');
        self::assertSame(['names.pattern' => 'shop_{n}'], $records[5]->values, 'the open panels\' own text and the shop-wide count');
        self::assertSame([
            'custom.currency' => 'IRT',
            'custom.traffic_tiers' => [['from' => 1, 'price' => '3000']],
            'custom.traffic_min' => 5,
            'custom.traffic_max' => 200,
            'custom.days_tiers' => [['from' => 1, 'price' => '500']],
            'custom.days_min' => 7,
            'custom.days_max' => 60,
        ], $records[6]->values);
        self::assertSame([['custom.servers' => ['آلمان', 'Holland']], 'custom.enabled'], [$records[6]->servers, $records[6]->guard], 'on the servers its panels map to; the closed panel sells nothing new');
        self::assertSame(['extras.enabled' => true], $records[7]->values, 'sold, at no price: «قدیمی», closed to new sales, sold no extra traffic, which one price here would sell on its services too (the warning names it); no extra days sold (offtimeextraa)');
        self::assertSame(['referral.rate' => 10, 'referral.renewal_rate' => 0, 'referral.first_only' => true, 'referral.start_referrer' => '5000', 'referral.start_when' => 'join'], $records[8]->values, 'no commission on a renewal in MirzaBot');
        self::assertSame(['lottery.prize' => 'wallet', 'lottery.wallet' => '50000', 'lottery.winners' => 2, 'lottery.exclude_agents' => true], $records[9]->values);
        self::assertSame(['bot.support_contact' => '@shop_support'], $records[10]->values);
        self::assertSame(['general', 'bot.phone_required'], [$records[11]->group, $records[11]->guard]);
        self::assertSame(['bot.phone_scope' => 'moments', 'bot.phone_on_purchase' => true, 'bot.phone_on_renewal' => false, 'bot.phone_on_test' => true, 'bot.phone_on_card' => true, 'bot.phone_iran_only' => true], $records[11]->values, 'ready at the moments MirzaBot asked, never switched on');
        self::assertSame(['reports.topic.users' => false], $records[12]->values);
        foreach ($records as $record) {
            self::assertNotContains($record->guard, $record->keys(), 'a feature\'s own switch is never written');
            self::assertSame([], array_diff($record->keys(), array_keys($record->sources)), 'each says where it came from');
        }
        self::assertSame(12, ShopSettings::of($this->mirzaBot())->count(), 'a card a step: as many as the stage goes through');
    }

    public function testWhatCameSwitchedOffAndWhatNeverComesIsSaid(): void
    {
        $shop = ShopSettings::of($this->mirzaBot());
        $warnings = $shop->warnings();

        self::assertCount(6, $warnings);
        [$off, $phone, $traffic, $extras, $wheel, $group] = $warnings;
        foreach (['«اکانت تست» (۲ تست', '«حذف خودکار سرویس‌های منقضی‌شده» (۲ روز', 'هر گیگابایت ۳٬۰۰۰ تومان و هر روز ۵۰۰ تومان', "«\u{2068}آلمان\u{2069}»، «\u{2068}Holland\u{2069}»", 'پورسانت ۱۰ درصد از خرید، فقط اولین خرید و هدیه ۵٬۰۰۰ تومان به معرف', '۲ برنده، هر کدام ۵۰٬۰۰۰ تومان، بدون نماینده‌ها', 'با جایزه‌های ۵۰٬۰۰۰ تومان و ۳۰٬۰۰۰ تومان، ولی اینجا'] as $said) {
            self::assertStringContainsString($said, $off);
        }
        self::assertStringContainsString('فقط شماره ایران', $phone);
        self::assertStringContainsString('۲ گیگابایت', $traffic);
        self::assertStringContainsString("(«\u{2068}آلمان\u{2069}»، «\u{2068}Holland\u{2069}»: ۴٬۰۰۰ تومان؛ «\u{2068}قدیمی\u{2069}»: نمی‌فروخت)", $extras);
        self::assertStringContainsString('جایزه ۲۰٬۰۰۰ تومان با شانس ۱ از ۶، فقط برای مشتری‌هایی که هنوز خرید نکرده بودند، بدون نماینده‌ها', $wheel);
        self::assertStringContainsString('گروه گزارش‌ها', $group);
        self::assertEquals([new LeftBehind('تنظیمات روشن ربات قبلی که اینجا معادلی ندارند: پذیرش قوانین پیش از استفاده', 1), new LeftBehind('امتیاز مشتری‌ها برای قرعه‌کشی', 1)], $shop->left());
        self::assertDoesNotMatchRegularExpression('/[\x{064B}-\x{0652}\x{0654}]/u', implode('', $warnings), 'no diacritics');
    }

    public function testFaoximasWideRowAndItsOwnWays(): void
    {
        $staged = new ArrayStaged([
            'setting' => [[
                'id' => '1', 'cron_status' => '{"day":"1","volume":"0","remove":"0","test":"0"}', 'daywarn' => '40', 'volumewarn' => '2', 'limit_usertest_all' => '0',
                'get_number' => 'offAuthenticationphone', 'iran_number' => 'onAuthenticationiran', 'statusnewuser' => 'onnewuser', 'affiliatespercentage' => '0',
                'Lottery_prize' => '{"one":"0","tow":"0","theree":"0"}', 'scorestatus' => '0', 'statussupportpv' => 'offpvsupport', 'id_support' => 'help',
                'Debtsettlement' => '1', 'bulkbuy' => 'onbulk', 'roll_Status' => 'rolleoff',
            ]],
            'shopsetting' => [['Namevalue' => 'statusextra', 'value' => 'offextra'], ['Namevalue' => 'statustimeextra', 'value' => 'offtimeextraa']],
            'affiliates' => [['status_commission' => 'offcommission', 'Discount' => 'offDiscountaffiliates', 'price_Discount' => '0', 'require_phone_verified' => 'on_require_phone']],
            'marzban_panel' => [
                self::panel('DE', ['Methodextend' => 'رزرو اشتراک', 'MethodUsername' => 'نام کاربری + حروف و عدد رندوم', 'customvolume' => '{"f":"1"}', 'fx_pricing_config' => '{"enabled":"1","base_rate":"60000"}']),
                self::panel('NL', ['Methodextend' => '', 'MethodUsername' => 'نام کاربری + حروف و عدد رندوم', 'status' => 'active']),
            ],
        ]);
        $shop = ShopSettings::of($staged, ShopSettings::FAOXIMA);

        $records = iterator_to_array(ShopSettings::settings($staged, 0, ShopSettings::FAOXIMA));
        self::assertSame([1, 3, 4, 5, 7, 11, 12], array_keys($records));
        self::assertSame(['reminders.expiry' => true, 'reminders.expiry_days' => 30, 'reminders.traffic' => false], $records[1]->values, 'past the shop\'s most: its most');
        self::assertSame(['test.cleanup' => false], $records[3]->values, 'no allowance of 0 here');
        self::assertSame(['renewal.method_extend' => true, 'renewal.method_reset_traffic' => false, 'renewal.method_reset_time' => false, 'renewal.default_method' => 'extend', 'renewal.carry_traffic' => false], $records[4]->values, 'a reserved renewal and Faoxima\'s blank default alike');
        self::assertSame(['names.pattern' => '{username}-{random}'], $records[5]->values, 'Faoxima\'s own method, with its dash');
        self::assertSame(['extras.enabled' => false], $records[7]->values);
        self::assertTrue($records[11]->values['bot.phone_iran_only'], 'Faoxima asks for an Iranian number alone too');
        self::assertSame(['reports.topic.users' => true], $records[12]->values);
        self::assertSame(7, $shop->count());

        $warnings = $shop->warnings();
        self::assertCount(2, $warnings, 'the phone rule, and a custom service priced by an exchange rate');
        self::assertStringContainsString('فقط شماره ایران', $warnings[0]);
        self::assertStringContainsString("«سرویس دلخواه» ربات قبلی منتقل نشد: پنل «\u{2068}DE\u{2069}»", $warnings[1]);
        self::assertEquals([new LeftBehind('تنظیمات روشن ربات قبلی که اینجا معادلی ندارند: خرید عمده، تسویه بدهی، محدودیت‌های زیرمجموعه‌گیری (شماره تاییدشده، عمر حساب، سقف روزانه و ماهانه)', 3)], $shop->left());
    }

    public function testPanelsThatDisagreeBringNoneOfWhatTheShopKeepsOneOf(): void
    {
        $staged = new ArrayStaged([
            'setting' => [['id' => '1', 'statusnewuser' => 'onnewuser']],
            'marzban_panel' => [
                self::panel('A', ['Methodextend' => 'resetVolumeAddTime', 'MethodUsername' => 'usernameSequential', 'customvolume' => '{"f":"1"}', 'pricecustomvolume' => self::PRICED]),
                self::panel('B', ['Methodextend' => 'ریست زمان و اضافه کردن حجم قبلی', 'MethodUsername' => 'آیدی عددی+عدد ترتیبی', 'status_extend' => 'off_extend', 'customvolume' => '{"f":"1"}', 'pricecustomvolume' => '{"f":"4000"}']),
            ],
        ]);
        $shop = ShopSettings::of($staged);

        self::assertSame([7, 12], array_keys(iterator_to_array(ShopSettings::settings($staged))));
        self::assertSame(['extras.enabled' => false], self::record($staged, 7)?->values, 'extra days on by MirzaBot\'s seed, but at no price on either panel');
        $warnings = $shop->warnings();
        self::assertCount(4, $warnings);
        self::assertStringContainsString("«\u{2068}A\u{2069}»: ریست حجم + افزایش روز؛ «\u{2068}B\u{2069}»: ریست زمان + انتقال حجم", $warnings[0]);
        self::assertStringContainsString("تمدید سرویس‌های پنل «\u{2068}B\u{2069}»", $warnings[1]);
        self::assertStringContainsString("«\u{2068}A\u{2069}»: \u{2068}{username}_{seq}\u{2069}؛ «\u{2068}B\u{2069}»: \u{2068}{tg_id}_{seq}\u{2069}", $warnings[2]);
        self::assertStringContainsString("پنل «\u{2068}A\u{2069}»، «\u{2068}B\u{2069}»", $warnings[3]);
    }

    public function testMirzaBotsUntouchedDefaultsBringItsBehaviourAndNothingThatGivesMoney(): void
    {
        $staged = new ArrayStaged([
            'config' => self::config([
                'setting' => [
                    'Bot_Status' => 'botstatuson', 'roll_Status' => 'rolleon', 'get_number' => 'offAuthenticationphone', 'iran_number' => 'offAuthenticationiran', 'NotUser' => 'offnotuser',
                    'Channel_Report' => null, 'limit_usertest_all' => '1', 'affiliatespercentage' => '0', 'removedayc' => '0', 'statusnewuser' => 'onnewuser', 'volumewarn' => '2',
                    'id_support' => null, 'statussupportpv' => 'offpvsupport', 'agentreqprice' => '0', 'bulkbuy' => 'onbulk', 'scorestatus' => '0',
                    'Lottery_prize' => '{"one":"0","tow":"0","theree":"0"}', "wheel\u{0640}luck_price" => '0', 'daywarn' => '2', 'Debtsettlement' => '0', 'Dice' => '0',
                    'cron_status' => '{"day":true,"volume":true,"remove":false,"remove_volume":false,"test":false,"on_hold":false,"uptime_node":false,"uptime_panel":false}',
                ],
                'shop' => ['statusextra' => 'offextra', 'statustimeextra' => 'ontimeextraa'],
                'topic' => ['buyreport' => '0'],
            ]),
            'affiliates' => [['status_commission' => 'oncommission', 'Discount' => 'onDiscountaffiliates', 'price_Discount' => null, 'porsant_one_buy' => 'off_buy_porsant']],
            'marzban_panel' => [self::panel('آلمان', ['Methodextend' => 'resetVolumeTime', 'MethodUsername' => 'numericIdRandom', 'customvolume' => '{"f":"0","n":"0","n2":"0"}', 'priceextratime' => '{"f":"1000","n":"800","n2":"800"}'])],
        ]);

        $records = iterator_to_array(ShopSettings::settings($staged));

        self::assertSame([1, 3, 4, 5, 7, 12], array_keys($records), 'no removal, referral, draw, support, phone rule or wheel: never set up');
        self::assertSame(['reminders.expiry' => true, 'reminders.expiry_days' => 2, 'reminders.traffic' => false], $records[1]->values);
        self::assertSame(['test.per_user' => 1, 'test.cleanup' => false], $records[3]->values);
        self::assertSame(['renewal.method_extend' => true, 'renewal.method_reset_traffic' => false, 'renewal.method_reset_time' => false, 'renewal.default_method' => 'extend', 'renewal.carry_traffic' => false], $records[4]->values);
        self::assertSame(['names.pattern' => '{tg_id}_{random}'], $records[5]->values);
        self::assertSame(['extras.enabled' => true, 'extras.time_price' => '1000', 'extras.currency' => 'IRT'], $records[7]->values, 'MirzaBot sells extra days from the start: its Toman price, in Toman');
        self::assertSame(['reports.topic.users' => true], $records[12]->values);
    }

    public function testItResumesAfterAPlaceAndANameOfDigitsIsAName(): void
    {
        $staged = $this->mirzaBot();

        self::assertSame(range(5, 12), array_keys(iterator_to_array(ShopSettings::settings($staged, 4))));
        self::assertSame([], iterator_to_array(ShopSettings::settings($staged, 12)));
        $digits = new ArrayStaged(['marzban_panel' => [self::panel('1234', ['customvolume' => '{"f":"1"}'])]]);
        self::assertSame(['custom.servers' => ['1234']], self::record($digits, 6)?->servers);
    }

    public function testFiguresPastTheShopsBoundsComeAtTheSafeOneAndMoneyNotAtAll(): void
    {
        $staged = new ArrayStaged([
            'config' => self::config(['setting' => [
                'cron_status' => '{"day":true,"volume":false,"remove":true,"test":false}', 'daywarn' => '45', 'removedayc' => '400', 'limit_usertest_all' => '500',
                'affiliatespercentage' => '150', 'Lottery_prize' => '{"one":"500","tow":"300","theree":"0"}',
            ]]),
            'affiliates' => [['status_commission' => 'oncommission', 'Discount' => 'onDiscountaffiliates', 'price_Discount' => '20000000', 'porsant_one_buy' => 'off_buy_porsant']],
            'marzban_panel' => [self::panel('آلمان', ['customvolume' => '{"f":"1"}', 'maxvolume' => '{"f":"20000"}', 'maintime' => '{"f":"0"}', 'maxtime' => '{"f":"400"}'])],
            'user' => [['id' => '1', 'score' => '9']],
        ]);
        $shop = ShopSettings::of($staged);
        $records = iterator_to_array(ShopSettings::settings($staged));

        self::assertSame([1, 2, 3, 4, 5, 6, 7], array_keys($records), 'no referral nor draw: their money past the shop\'s bounds');
        self::assertSame(30, $records[1]->values['reminders.expiry_days']);
        self::assertSame(8760, $records[2]->values['expired.cleanup_hours'], 'the longest delay the shop has, never its 24-hour default');
        self::assertSame(100, $records[3]->values['test.per_user'], 'the fewer tests');
        self::assertSame([1, 365, 5, 10000], [$records[6]->values['custom.days_min'], $records[6]->values['custom.days_max'], $records[6]->values['custom.traffic_min'], $records[6]->values['custom.traffic_max']]);

        [$off, $outside] = $shop->warnings();
        self::assertStringContainsString('«اکانت تست» (۱۰۰ تست برای هر مشتری، بیشترین مقدار اینجا، به جای ۵۰۰ تست ربات قبلی؛', $off);
        self::assertStringContainsString('(۳۶۵ روز بعد از پایان، بیشترین مقدار اینجا، به جای ۴۰۰ روز ربات قبلی؛', $off);
        self::assertStringContainsString('از ۵ تا ۱۰٬۰۰۰ گیگابایت و ۱ تا ۳۶۵ روز، روی سرورهای پنل «' . "\u{2068}آلمان\u{2069}" . '»؛ حدهای بیرون از حد اینجا به نزدیک‌ترین حد رسید)', $off);
        self::assertStringNotContainsString('زیرمجموعه‌گیری', $off);
        self::assertStringNotContainsString('قرعه‌کشی', $off);
        self::assertSame('این‌ها از ربات قبلی بیرون از حد این فروشگاه بود و منتقل نشد؛ اگر لازم است، خودتان تنظیمشان کنید: «درصد پورسانت» ۱۵۰ درصد (اینجا ۱ تا ۱۰۰ درصد)؛ «هدیه شروع معرف» ۲۰٬۰۰۰٬۰۰۰ تومان (اینجا تا ۱۰٬۰۰۰٬۰۰۰ تومان)؛ «قرعه‌کشی شبانه» با جایزه ۵۰۰ تومان (اینجا ۱٬۰۰۰ تومان تا ۱۰۰٬۰۰۰٬۰۰۰ تومان).', $outside);
        self::assertSame([], $shop->left(), 'no draw came: its points are not named either');

        $free = new ArrayStaged(['marzban_panel' => [self::panel('آلمان', ['customvolume' => '{"f":"1"}', 'pricecustomvolume' => '{"f":"0"}'])]]);
        self::assertNull(self::record($free, 6), 'a free GB the shop cannot sell');
        self::assertStringContainsString('«سرویس دلخواه» با هر گیگابایت ۰ تومان و هر روز ۵۰۰ تومان (اینجا ۱ تومان تا ۱۰۰٬۰۰۰٬۰۰۰ تومان)', ShopSettings::of($free)->warnings()[0]);
    }

    /** Money, tests and days whose figure cannot be read, or is below zero, bring no setting: never the nearest one, nor a delay of none. */
    public function testAFigureThatIsNoNumberBringsNoSetting(): void
    {
        foreach (['1,5', '-5', 'abc', '99999999999999999999', ''] as $kept) {
            $staged = new ArrayStaged([
                'config' => self::config(['setting' => [
                    'cron_status' => '{"day":true,"remove":true}', 'daywarn' => $kept, 'removedayc' => $kept, 'limit_usertest_all' => $kept, 'affiliatespercentage' => $kept,
                    'Lottery_prize' => (string) json_encode(['one' => $kept, 'tow' => $kept]), "wheel\u{0640}luck_price" => $kept,
                ], 'shop' => ['statusextra' => 'onextra', 'statustimeextra' => 'offtimeextraa']]),
                'affiliates' => [['status_commission' => 'oncommission', 'Discount' => 'onDiscountaffiliates', 'price_Discount' => $kept]],
                'marzban_panel' => [self::panel('آلمان', ['customvolume' => '{"f":"1"}', 'maintime' => (string) json_encode(['f' => 'x']), 'pricecustomvolume' => (string) json_encode(['f' => $kept]), 'priceextravolume' => (string) json_encode(['f' => $kept])])],
            ]);

            $records = iterator_to_array(ShopSettings::settings($staged));
            self::assertSame([1, 4, 5, 7], array_keys($records), "«{$kept}»: no removal, tests, custom service, referral or draw");
            self::assertSame(['reminders.expiry' => false], $records[1]->values, "«{$kept}»");
            self::assertSame(['extras.enabled' => false], $records[7]->values, "«{$kept}»: sold at no price that can be told");
        }
    }

    public function testACommissionPastTheBoundsIsNotACommissionSwitchedOff(): void
    {
        $staged = new ArrayStaged([
            'config' => self::config(['setting' => ['affiliatespercentage' => '150']]),
            'affiliates' => [['status_commission' => 'oncommission', 'Discount' => 'onDiscountaffiliates', 'price_Discount' => '5000']],
        ]);

        [$off, $outside] = ShopSettings::of($staged)->warnings();

        self::assertStringContainsString('«زیرمجموعه‌گیری» (هدیه ۵٬۰۰۰ تومان به معرف برای هر عضو تازه)', $off);
        self::assertStringContainsString('«درصد پورسانت» ۱۵۰ درصد', $outside);
    }

    public function testFaoximasAllowanceComesOnlyWhileAPanelGaveTestsOnTheShopsQuota(): void
    {
        $faoxima = static fn(?string $terms): ArrayStaged => new ArrayStaged([
            'setting' => [['id' => '1', 'limit_usertest_all' => '3']],
            'marzban_panel' => [self::panel('DE', ['TestAccount' => 'ONTestAccount', 'test_settings' => $terms])],
        ]);

        self::assertSame(3, self::record($faoxima(null), 3, ShopSettings::FAOXIMA)?->values['test.per_user'] ?? null, 'old terms: the shop\'s quota');
        $own = '{"limit_unlimited":false,"limit":2,"time_unlimited":false,"time_hours":1,"volume_unlimited":false,"volume_mb":100}';
        self::assertNull(self::record($faoxima($own), 3, ShopSettings::FAOXIMA), 'each panel its own quota: Faoxima never read the shop\'s');
        self::assertSame(3, self::record($faoxima($own), 3)?->values['test.per_user'] ?? null, 'MirzaBot reads it whatever its panels do');
    }

    public function testExtrasPricesComeWhenEveryPanelWithAConnectorSoldThemAtOnePrice(): void
    {
        $staged = static fn(array $panels, array $shop = ['statusextra' => 'onextra', 'statustimeextra' => 'offtimeextraa']): ArrayStaged => new ArrayStaged([
            'config' => self::config(['setting' => ['statusnewuser' => 'onnewuser'], 'shop' => $shop]),
            'marzban_panel' => $panels,
        ]);
        $split = static fn(string $panels): string => "قیمت هر گیگابایت حجم اضافه در پنل‌های ربات قبلی یکی نبود ({$panels})؛ اینجا یک قیمت برای همه پلن‌هاست و منتقل نشد: آن را در «تنظیمات ربات › خرید اضافه» بگذارید.";

        $agreed = $staged([
            self::panel('A', ['priceextravolume' => '{"f":"4000","n":"3000","n2":"3000"}', 'priceextratime' => '{"f":"1000"}']),
            self::panel('B', ['priceextravolume' => '{"f":"4000"}', 'priceextratime' => '{"f":"1000"}']),
        ], ['statusextra' => 'onextra']);
        $extras = self::record($agreed, 7);
        self::assertSame(
            [['extras.enabled' => true, 'extras.traffic_price' => '4000', 'extras.time_price' => '1000', 'extras.currency' => 'IRT'], ['extras.enabled' => 'statusextra', 'extras.traffic_price' => 'priceextravolume', 'extras.time_price' => 'priceextratime', 'extras.currency' => 'priceextravolume']],
            [$extras?->values, $extras?->sources],
            'every panel sold both at one price, the customers\' (extra days on by MirzaBot\'s seed, its statustimeextra never kept)',
        );

        // R2's case: one panel sold extra traffic, another with a connector here sold none — one price here would sell it on that one's plans and services too.
        foreach (['closed to extras' => ['status_extend' => 'off_extend', 'priceextravolume' => '{"f":"3000"}'], 'priced at 0' => ['priceextravolume' => '{"f":"0"}'], 'never priced' => []] as $why => $nl) {
            $one = $staged([self::panel('DE', ['priceextravolume' => '{"f":"3000"}']), self::panel('NL', $nl)]);
            self::assertSame(['extras.enabled' => true], self::record($one, 7)?->values, "NL {$why}: sold, at no price");
            self::assertContains($split("«\u{2068}DE\u{2069}»: ۳٬۰۰۰ تومان؛ «\u{2068}NL\u{2069}»: نمی‌فروخت"), ShopSettings::of($one)->warnings(), "NL {$why}: named as selling none");
        }
        $foreign = $staged([self::panel('DE', ['priceextravolume' => '{"f":"3000"}']), self::panel('MZ', ['type' => 'marzneshin'])]);
        self::assertSame(['extras.enabled' => true, 'extras.traffic_price' => '3000', 'extras.currency' => 'IRT'], self::record($foreign, 7)?->values, 'a panel with no connector here that sold none takes no part: its services never come');
        self::assertSame([], array_values(array_filter(ShopSettings::of($foreign)->warnings(), static fn(string $warning): bool => str_contains($warning, 'خرید اضافه'))));

        $dear = $staged([self::panel('DE', ['priceextravolume' => '{"f":"200000000"}'])]);
        self::assertSame(['extras.enabled' => true], self::record($dear, 7)?->values, 'sold, at a price past the shop\'s most: none comes');
        self::assertStringContainsString('قیمت هر گیگابایت حجم اضافه ۲۰۰٬۰۰۰٬۰۰۰ تومان (اینجا تا ۱۰۰٬۰۰۰٬۰۰۰ تومان)', implode(' ', ShopSettings::of($dear)->warnings()), 'said with what stayed past the shop\'s bounds');

        $apart = $staged([
            self::panel('A', ['priceextravolume' => '{"f":"4000"}', 'priceextratime' => '{"f":"1000"}']),
            self::panel('B', ['priceextravolume' => '{"f":"5000"}', 'priceextratime' => '{"f":"1000"}']),
            self::panel('C', ['status_extend' => 'off_extend', 'priceextravolume' => '{"f":"9000"}', 'priceextratime' => '{"f":"7000"}']),
        ], ['statusextra' => 'onextra']);
        self::assertSame(['extras.enabled' => true], self::record($apart, 7)?->values, 'A and B charged a GB apart; C, closed to extras, sold neither');
        self::assertContains($split("«\u{2068}A\u{2069}»: ۴٬۰۰۰ تومان؛ «\u{2068}B\u{2069}»: ۵٬۰۰۰ تومان؛ «\u{2068}C\u{2069}»: نمی‌فروخت"), ShopSettings::of($apart)->warnings());

        $off = new ArrayStaged([
            'config' => self::config(['shop' => ['statusextra' => 'offextra', 'statustimeextra' => 'offtimeextraa']]),
            'marzban_panel' => [self::panel('A', ['priceextravolume' => '{"f":"4000"}', 'priceextratime' => '{"f":"1000"}'])],
        ]);
        self::assertSame(['extras.enabled' => false], self::record($off, 7)?->values, 'both switched off: priced, never sold');
        self::assertNull(self::record(new ArrayStaged(['marzban_panel' => [self::panel('A', ['priceextratime' => '{"f":"1000"}'])]]), 7), 'no settings at all: nothing tells it was sold');
    }

    public function testFaoximasExtrasFollowEachPanelsOwnSwitch(): void
    {
        $faoxima = static fn(array $shop, array $features): ArrayStaged => new ArrayStaged([
            'setting' => [['id' => '1', 'statusnewuser' => 'onnewuser']],
            'shopsetting' => array_map(static fn(string $name, string $value): array => ['Namevalue' => $name, 'value' => $value], array_keys($shop), array_values($shop)),
            'marzban_panel' => array_map(static fn(int $i, ?string $own): array => self::panel("P{$i}", ['shop_features' => $own, 'priceextravolume' => '{"f":"4000"}', 'priceextratime' => '{"f":"1000"}']), array_keys($features), array_values($features)),
        ]);
        $extras = static fn(ArrayStaged $staged): ?bool => self::record($staged, 7, ShopSettings::FAOXIMA)?->values['extras.enabled'] ?? null;

        self::assertSame(['extras.enabled' => true], self::record($faoxima(['statusextra' => 'offextra'], [null, '{"extravolume":"1"}']), 7, ShopSettings::FAOXIMA)?->values, 'one panel sells extra traffic of its own; the other, by the shop\'s switch, none: no one price');
        self::assertSame(['extras.enabled' => true, 'extras.traffic_price' => '4000', 'extras.currency' => 'IRT'], self::record($faoxima(['statusextra' => 'offextra'], ['{"extravolume":"1"}', '{"extravolume":"1"}']), 7, ShopSettings::FAOXIMA)?->values, 'each panel sells it of its own, at one price');
        self::assertFalse($extras($faoxima(['statusextra' => 'onextra', 'statustimeextra' => 'ontimeextraa'], ['{"extravolume":"0","timeextra":"0"}'])), 'every panel switched both off');
        self::assertTrue($extras($faoxima([], ['{"timeextra":"1"}'])), 'no shop setting, a panel\'s own');
        self::assertFalse($extras($faoxima(['statustimeextra' => 'onextra'], [null])), 'Faoxima\'s word for extra time is «ontimeextraa» alone');
        self::assertNull(self::record($faoxima([], [null]), 7, ShopSettings::FAOXIMA), 'nothing kept of it anywhere');
    }

    public function testAReferralProgramSwitchedOffThereIsSaidSo(): void
    {
        $affiliates = [['status_commission' => 'oncommission', 'porsant_one_buy' => 'off_buy_porsant']];
        $off = static fn(ArrayStaged $staged, string $bot = ShopSettings::MIRZABOT): bool => str_contains(ShopSettings::of($staged, $bot)->warnings()[0] ?? '', '(پورسانت ۱۰ درصد از خرید؛ در ربات قبلی هم خاموش بود)');
        $keyboard = static fn(string ...$buttons): string => (string) json_encode(['keyboard' => [array_map(static fn(string $text): array => ['text' => $text], $buttons)]]);

        self::assertTrue($off(new ArrayStaged(['setting' => [['id' => '1', 'affiliatespercentage' => '10', 'affiliatesstatus' => 'offaffiliates']], 'affiliates' => $affiliates]), ShopSettings::FAOXIMA), 'Faoxima\'s switch');
        self::assertFalse($off(new ArrayStaged(['setting' => [['id' => '1', 'affiliatespercentage' => '10', 'affiliatesstatus' => 'onaffiliates']], 'affiliates' => $affiliates]), ShopSettings::FAOXIMA));
        self::assertTrue($off(new ArrayStaged(['config' => self::config(['setting' => ['affiliatespercentage' => '10', 'keyboardmain' => $keyboard('text_sell', 'text_usertest')]]), 'affiliates' => $affiliates])), 'MirzaBot 0.9.3: no button for it');
        self::assertFalse($off(new ArrayStaged(['config' => self::config(['setting' => ['affiliatespercentage' => '10', 'keyboardmain' => $keyboard('text_sell', 'text_affiliates')]]), 'affiliates' => $affiliates])));
        self::assertFalse($off(new ArrayStaged(['config' => self::config(['setting' => ['affiliatespercentage' => '10']]), 'affiliates' => $affiliates])), 'neither kept: not known, not said');
    }

    public function testNothingStagedBringsNothing(): void
    {
        $shop = ShopSettings::of(new ArrayStaged([]));

        self::assertSame([0, [], []], [$shop->count(), $shop->warnings(), $shop->left()]);
        self::assertSame([], iterator_to_array(ShopSettings::settings(new ArrayStaged([]))));
    }

    /** A MirzaBot 0.9.3 with every feature set up. */
    private function mirzaBot(): ArrayStaged
    {
        return new ArrayStaged([
            'config' => self::config([
                'setting' => [
                    'cron_status' => '{"day":true,"volume":true,"remove":true,"remove_volume":false,"test":true,"on_hold":false}',
                    'daywarn' => '3', 'volumewarn' => '2', 'removedayc' => '2', 'limit_usertest_all' => '2',
                    'affiliatespercentage' => '10', 'scorestatus' => '1', 'Lottery_prize' => '{"one":"50000","tow":"30000","theree":"0"}', 'Lotteryagent' => '0',
                    'id_support' => '@shop_support', 'statussupportpv' => 'onpvsupport', 'get_number' => 'onAuthenticationphone', 'iran_number' => 'onAuthenticationiran',
                    'statusnewuser' => 'offnewuser', "wheel\u{0640}luck_price" => '20000', 'Dice' => '1', 'statusfirstwheel' => '1', 'wheelagent' => '0',
                    'Channel_Report' => '-1001234567890', 'roll_Status' => 'rolleon', 'bulkbuy' => 'offbulk', 'verifystart' => 'offverify', 'Debtsettlement' => '0',
                    'NotUser' => 'offnotuser', 'agentreqprice' => '0',
                ],
                'shop' => ['statusextra' => 'onextra', 'statustimeextra' => 'offtimeextraa'],
            ]),
            'affiliates' => [['status_commission' => 'oncommission', 'Discount' => 'onDiscountaffiliates', 'price_Discount' => '5000', 'porsant_one_buy' => 'on_buy_porsant']],
            'marzban_panel' => [
                self::panel('آلمان', ['Methodextend' => 'addTimeVolumeNextMonth', 'MethodUsername' => 'customTextSequential', 'namecustom' => 'shop', 'customvolume' => '{"f":"1","n":"0","n2":"0"}', 'priceextravolume' => '{"f":"4000","n":"3000","n2":"3000"}']),
                self::panel('Holland', ['Methodextend' => 'اضافه شدن زمان و حجم به ماه بعد', 'MethodUsername' => 'متن دلخواه + عدد ترتیبی', 'namecustom' => 'shop', 'customvolume' => '{"f":"1"}', 'priceextravolume' => '4000']),
                self::panel('دستی', ['type' => 'Manualsale', 'Methodextend' => 'resetVolumeAddTime', 'MethodUsername' => 'customUsername']),
                self::panel('قدیمی', ['status' => 'disabled', 'Methodextend' => 'addTimeConvertVolume', 'MethodUsername' => 'customUsername', 'customvolume' => '{"f":"1"}', 'pricecustomvolume' => '{"f":"9000"}']),
            ],
            'user' => [['id' => '1', 'score' => '4'], ['id' => '2', 'score' => '0']],
        ]);
    }

    /**
     * MirzaBot 0.9.3's `config` rows.
     *
     * @param array<string, array<string, ?string>> $scopes
     * @return list<array{scope: string, name: string, value: ?string}>
     */
    private static function config(array $scopes): array
    {
        $rows = [];
        foreach ($scopes as $scope => $values) {
            foreach ($values as $name => $value) {
                $rows[] = ['scope' => $scope, 'name' => (string) $name, 'value' => $value];
            }
        }

        return $rows;
    }

    /**
     * A panel row, its custom service priced for customers at 3,000 a GB and 500 a day, 5 to 200 GB and 7 to 60 days.
     *
     * @param array<string, ?string> $overrides
     * @return array<string, ?string>
     */
    private static function panel(string $name, array $overrides = []): array
    {
        return $overrides + [
            'name_panel' => $name,
            'type' => 'marzban',
            'status' => 'active',
            'Methodextend' => 'resetVolumeTime',
            'MethodUsername' => 'numericIdRandom',
            'namecustom' => 'none',
            'customvolume' => '{"f":"0","n":"0","n2":"0"}',
            'pricecustomvolume' => self::PRICED,
            'pricecustomtime' => '{"f":"500","n":"500","n2":"500"}',
            'mainvolume' => '{"f":"5","n":"1","n2":"1"}',
            'maxvolume' => '{"f":"200","n":"1000","n2":"1000"}',
            'maintime' => '{"f":"7","n":"1","n2":"1"}',
            'maxtime' => '{"f":"60","n":"1000","n2":"1000"}',
            'status_extend' => 'on_extend',
            'changeloc' => 'offchangeloc',
        ];
    }

    /** The record a staged copy gives at `$place`, read as `$bot`'s; null for none. */
    private static function record(ArrayStaged $staged, int $place, string $bot = ShopSettings::MIRZABOT): ?ImportedSettings
    {
        return iterator_to_array(ShopSettings::settings($staged, 0, $bot))[$place] ?? null;
    }
}

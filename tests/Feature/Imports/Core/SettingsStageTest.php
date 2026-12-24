<?php

declare(strict_types=1);

namespace Tests\Feature\Imports\Core;

use App\Core\Security\Encrypter;
use App\Modules\Imports\Choices;
use App\Modules\Imports\Links;
use App\Modules\Imports\Migrators\MirzaBot\ShopSettings;
use App\Modules\Imports\Models\Import;
use App\Modules\Imports\Records\ImportedSettings;
use App\Modules\Imports\Writers\Run;
use App\Modules\Imports\Writers\SettingsWriter;
use App\Modules\Settings\Models\Setting;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Settings\Services\Settings;
use App\Modules\Telegram\BotSettings;
use Illuminate\Database\Events\QueryExecuted;
use Tests\Fakes\ArrayStaged;

/**
 * The settings stage: each setting the shop has never set kept through its group's own form, alone — the group's other
 * fields left unwritten —, once (a later import counts it as come, and leaves the owner's change of it alone); one the
 * owner set, or one of a feature the owner runs, theirs; one the form refuses named in its words while the rest come; a
 * setting of servers set to the servers the panels map to.
 */
final class SettingsStageTest extends ImportTestCase
{
    public function testEverySettingABotOfMirzaBotsLineGivesIsOneItsFormTakes(): void
    {
        $server = $this->fakeServer();
        $panel = static fn(string $name, string $method, string $naming): array => [
            'name_panel' => $name, 'type' => 'marzban', 'status' => 'active', 'Methodextend' => $method, 'MethodUsername' => $naming, 'namecustom' => 'shop',
            'customvolume' => '{"f":"1"}', 'pricecustomvolume' => '{"f":"3000"}', 'pricecustomtime' => '{"f":"500"}', 'mainvolume' => '{"f":"5"}', 'maxvolume' => '{"f":"200"}',
            'maintime' => '{"f":"7"}', 'maxtime' => '{"f":"60"}', 'priceextratime' => '{"f":"1000","n":"800"}',
        ];
        $staged = new ArrayStaged([
            'config' => array_map(static fn(string $name, string $value): array => ['scope' => 'setting', 'name' => $name, 'value' => $value], ...self::columns([
                'cron_status' => '{"day":true,"volume":true,"remove":true,"test":true}', 'daywarn' => '3', 'volumewarn' => '2', 'removedayc' => '2', 'limit_usertest_all' => '2',
                'affiliatespercentage' => '10', 'scorestatus' => '1', 'Lottery_prize' => '{"one":"50000","tow":"30000","theree":"0"}', 'Lotteryagent' => '1',
                'id_support' => 'shop_support', 'statussupportpv' => 'onpvsupport', 'get_number' => 'onAuthenticationphone', 'iran_number' => 'offAuthenticationiran', 'statusnewuser' => 'offnewuser',
            ])),
            'affiliates' => [['status_commission' => 'oncommission', 'Discount' => 'onDiscountaffiliates', 'price_Discount' => '5000', 'porsant_one_buy' => 'off_buy_porsant']],
            'marzban_panel' => [$panel('آلمان', 'resetVolumeAddTime', 'customTextRandom'), $panel('هلند', 'ریست شدن حجم و اضافه شدن زمان', 'متن دلخواه + عدد رندوم')],
        ]);
        $import = $this->reviewed();
        $run = new Run($import, Choices::of(['panels' => ['آلمان' => ['action' => Choices::SERVER, 'server_id' => $server->id], 'هلند' => ['action' => Choices::SKIP]]]), 'MirzaBot', $this->service(Links::class), $this->service(Encrypter::class));

        foreach (ShopSettings::settings($staged) as $record) {
            $this->service(SettingsWriter::class)->write($run, $record);
        }

        self::assertSame([], $run->problems());
        $records = iterator_to_array(ShopSettings::settings($staged));
        self::assertSame(count($records), ShopSettings::of($staged)->count(), 'the survey counts the cards the stage goes through');
        self::assertSame(array_sum(array_map(static fn(ImportedSettings $record): int => count($record->keys()), $records)), $run->counts()['settings']['created'] ?? 0, 'every setting of them');
        self::assertSame([
            'bot.phone_iran_only' => false, 'bot.phone_on_card' => true, 'bot.phone_on_purchase' => true, 'bot.phone_on_renewal' => false, 'bot.phone_on_test' => true, 'bot.phone_scope' => 'moments',
            'bot.support_contact' => '@shop_support',
            'custom.currency' => 'IRT', 'custom.days_max' => 60, 'custom.days_min' => 7, 'custom.days_tiers' => [['from' => 1, 'price' => '500.00']], 'custom.servers' => [$server->id],
            'custom.traffic_max' => 200, 'custom.traffic_min' => 5, 'custom.traffic_tiers' => [['from' => 1, 'price' => '3000.00']],
            'expired.cleanup_hours' => 48,
            'extras.currency' => 'IRT', 'extras.enabled' => true, 'extras.time_price' => '1000.00',
            'lottery.exclude_agents' => false, 'lottery.prize' => 'wallet', 'lottery.wallet' => '50000.00', 'lottery.winners' => 2,
            'names.pattern' => 'shop_{random}',
            'referral.first_only' => false, 'referral.rate' => 10, 'referral.renewal_rate' => 0, 'referral.start_referrer' => '5000.00', 'referral.start_when' => 'join',
            'reminders.expiry' => true, 'reminders.expiry_days' => 3, 'reminders.traffic' => false,
            'renewal.default_method' => 'reset_traffic', 'renewal.method_extend' => false, 'renewal.method_reset_time' => false, 'renewal.method_reset_traffic' => true,
            'reports.topic.users' => false,
            'test.cleanup' => true, 'test.per_user' => 2,
        ], $this->rows(), 'kept as the forms keep them; no feature switched on');
        self::assertFalse($this->service(BotSettings::class)->phoneRequired());
    }

    public function testEachComesAloneThroughItsFormAndOnce(): void
    {
        $record = new ImportedSettings('reminders', 'reminders', ['reminders.expiry' => true, 'reminders.expiry_days' => 5], ['reminders.expiry' => 'cron_status.day', 'reminders.expiry_days' => 'daywarn']);

        $run = $this->write($record);

        self::assertSame(['reminders.expiry' => true, 'reminders.expiry_days' => 5], $this->rows());
        self::assertSame(['created' => 2], $run->counts()['settings']);
        self::assertSame([], $run->problems());

        $this->settings()->set('reminders.expiry_days', 9);
        $again = $this->write($record, $this->reviewed());
        self::assertSame(['created' => 0, 'linked' => 2, 'skipped' => 0], Run::tally($again->counts())['settings'] ?? null, 'brought once by an import of this bot');
        self::assertSame(9, $this->settings()->get('reminders.expiry_days'), 'the owner\'s change sticks');
    }

    public function testWhatTheOwnerSetOrRunsIsTheirs(): void
    {
        $this->settings()->set('referral.rate', 25);
        $referral = new ImportedSettings('referral', 'referral', ['referral.rate' => 10, 'referral.first_only' => true], ['referral.rate' => 'affiliatespercentage', 'referral.first_only' => 'porsant_one_buy'], guard: 'referral.enabled');

        $run = $this->write($referral);

        self::assertSame(['referral.first_only' => true, 'referral.rate' => 25], $this->rows());
        self::assertSame([1, 1], [$run->counts()['settings']['created'] ?? 0, Run::reasons($run->counts())['set_already'] ?? 0]);

        $this->settings()->set('lottery.enabled', true);
        $lottery = new ImportedSettings('lottery', 'lottery', ['lottery.wallet' => '20000', 'lottery.winners' => 2], [], guard: 'lottery.enabled');
        $run = $this->write($lottery);
        self::assertNull($this->settings()->get('lottery.winners'), 'a draw the owner runs keeps its own numbers');
        self::assertSame(2, Run::reasons($run->counts())['set_already'] ?? 0);
    }

    public function testWhatTheOwnerSavesWhileALongImportRunsIsTheirs(): void
    {
        $this->settings()->get('referral.rate'); // an earlier stage of the same process read the settings
        // The owner saves the referral card from the panel — another process — while the import runs.
        foreach (['referral.enabled' => 'true', 'referral.rate' => '25', 'referral.start_referrer' => '"0.00"', 'referral.start_when' => '"purchase"'] as $key => $value) {
            Setting::query()->create(['bot_id' => 1, 'key' => $key, 'value' => $value]);
        }
        $referral = new ImportedSettings('referral', 'referral', ['referral.rate' => 10, 'referral.renewal_rate' => 0, 'referral.first_only' => false, 'referral.start_referrer' => '5000', 'referral.start_when' => 'join'], [], guard: 'referral.enabled');

        $run = $this->write($referral);

        self::assertSame(['referral.enabled' => true, 'referral.rate' => 25, 'referral.start_referrer' => '0.00', 'referral.start_when' => 'purchase'], $this->rows(), 'a program running: none of its numbers touched');
        self::assertSame(5, Run::reasons($run->counts())['set_already'] ?? 0);
    }

    public function testARowWrittenAfterTheReadingIsNeverReplaced(): void
    {
        $owner = static function (string $key, string $value): void {
            Setting::query()->insert(['bot_id' => 1, 'key' => $key, 'value' => $value, 'updated_at' => now()]);
        };
        $record = new ImportedSettings('reminders', 'reminders', ['reminders.expiry' => true, 'reminders.expiry_days' => 5], ['reminders.expiry' => 'cron_status.day', 'reminders.expiry_days' => 'daywarn']);
        $import = $this->reviewed();

        // The owner's save lands right after the stage read the settings (its first look at the table).
        $run = $this->afterTheFirstReading(static fn() => $owner('reminders.expiry_days', '9'), fn(): Run => $this->write($record, $import));

        self::assertSame(['reminders.expiry' => true, 'reminders.expiry_days' => 9], $this->rows(), 'kept where no row was; the owner\'s row stays');
        self::assertSame(9, $this->settings()->get('reminders.expiry_days'), 'and read as the table has it');
        self::assertSame([1, 1], [$run->counts()['settings']['created'] ?? 0, Run::reasons($run->counts())['set_already'] ?? 0]);
        self::assertFalse($this->service(Links::class)->brought($run->import, Links::SETTING, 'reminders.expiry_days'), 'never counted as brought');

        $lottery = new ImportedSettings('lottery', 'lottery', ['lottery.winners' => 2], [], guard: 'lottery.enabled');
        $import = $this->reviewed();
        $run = $this->afterTheFirstReading(static fn() => $owner('lottery.enabled', 'true'), fn(): Run => $this->write($lottery, $import));
        self::assertNull($this->settings()->get('lottery.winners'), 'a draw switched on meanwhile keeps its own numbers');
        self::assertSame(1, Run::reasons($run->counts())['set_already'] ?? 0);
    }

    public function testOneFigureRefusedTakesOnlyWhatTheRulesTieToIt(): void
    {
        $record = new ImportedSettings('custom', 'custom_services', [
            'custom.traffic_tiers' => [['from' => 1, 'price' => '3000']], 'custom.traffic_min' => 5, 'custom.traffic_max' => 200,
            'custom.days_tiers' => [['from' => 1, 'price' => '500']], 'custom.days_min' => 100, 'custom.days_max' => 400,
        ], ['custom.days_min' => 'maintime', 'custom.days_max' => 'maxtime'], guard: 'custom.enabled');

        $run = $this->write($record);

        self::assertSame(['custom.days_tiers' => [['from' => 1, 'price' => '500.00']], 'custom.traffic_max' => 200, 'custom.traffic_min' => 5, 'custom.traffic_tiers' => [['from' => 1, 'price' => '3000.00']]], $this->rows());
        self::assertSame(['created' => 4, 'linked' => 0, 'skipped' => 2], Run::tally($run->counts())['settings'] ?? null);
        $problems = array_column($run->problems(), 'detail', 'source_key');
        self::assertSame(['maxtime', 'maintime'], array_keys($problems), 'the figure past the most, then the one the shop\'s own most (90 days) refuses beside it');
        self::assertStringStartsWith("\u{2068}400\u{2069}: ", (string) $problems['maxtime']);
        self::assertStringStartsWith("\u{2068}100\u{2069}: ", (string) $problems['maintime']);
    }

    public function testAListsPricesComeOnlyInTheCurrencyTheShopKeepsItIn(): void
    {
        $record = static fn(): ImportedSettings => new ImportedSettings('extras', 'extras', ['extras.enabled' => true, 'extras.traffic_price' => '2000', 'extras.traffic_min' => 5, 'extras.currency' => 'IRT'], ['extras.enabled' => 'statusextra', 'extras.traffic_price' => 'priceextravolume', 'extras.traffic_min' => 'mainvolume', 'extras.currency' => 'currency']);
        // The owner keeps the shop's extras in dollars: its Toman prices would be read as dollars.
        $this->settings()->set('extras.currency', 'USD');

        $run = $this->write($record());

        self::assertSame(['extras.currency' => 'USD', 'extras.enabled' => true, 'extras.traffic_min' => 5], $this->rows(), 'the price left behind; what is no price comes');
        self::assertSame(
            [['priceextravolume', 'refused', 'این قیمت به تومان است و «ارز قیمت» همین بخش در فروشگاه دلار آمریکا است؛ منتقل نشد تا با ارز دیگری خوانده نشود.']],
            array_map(static fn(array $problem): array => [$problem['source_key'], $problem['reason'], $problem['detail']], $run->problems()),
        );
        self::assertSame(['created' => 2, 'linked' => 0, 'skipped' => 2], Run::tally($run->counts())['settings'] ?? null, 'the currency the owner\'s, the price refused');

        // Kept in Toman by the owner: the prices come.
        Setting::query()->where('key', 'like', 'extras.%')->delete();
        $this->settings()->refresh();
        $this->settings()->set('extras.currency', 'IRT');
        $this->write($record());
        self::assertSame('2000.00', $this->rows()['extras.traffic_price'] ?? null);
    }

    public function testAFieldTheShopHidesIsNotWrittenAndIsSaidSo(): void
    {
        $this->service(BotSettingsScreen::class)->save('lottery', ['lottery_enabled' => false, 'lottery_time' => '22:00', 'lottery_winners' => 1, 'lottery_prize' => 'traffic', 'lottery_traffic_gb' => 5, 'lottery_entries' => 'order', 'lottery_exclude_agents' => true]);
        $lottery = new ImportedSettings('lottery', 'lottery', ['lottery.prize' => 'wallet', 'lottery.wallet' => '50000', 'lottery.winners' => 2, 'lottery.exclude_agents' => false], [], guard: 'lottery.enabled');

        $run = $this->write($lottery);

        self::assertSame(['created' => 0, 'linked' => 0, 'skipped' => 4], Run::tally($run->counts())['settings'] ?? null, 'the wallet\'s prize too, hidden by the owner\'s traffic prize');
        self::assertSame(4, Run::reasons($run->counts())['set_already'] ?? 0);
        self::assertNull($this->settings()->get('lottery.wallet'));

        $days = new ImportedSettings('lottery', 'lottery', ['lottery.days' => 7], ['lottery.days' => 'Lottery_prize']);
        $this->settings()->forget('lottery.prize');
        $run = $this->write($days);
        self::assertSame(
            [['Lottery_prize', 'refused', 'با انتخاب فعلی همین بخش در فروشگاه، این مورد پنهان است و منتقل نشد.']],
            array_map(static fn(array $problem): array => [$problem['source_key'], $problem['reason'], $problem['detail']], $run->problems()),
            'hidden by the card\'s own default prize, which nobody chose: named',
        );
        self::assertSame(['created' => 0, 'linked' => 0, 'skipped' => 1], Run::tally($run->counts())['settings'] ?? null);
    }

    public function testFiguresPastTheShopsBoundsComeAtThemAndTheFormsTakeThem(): void
    {
        $staged = new ArrayStaged([
            'config' => array_map(static fn(string $name, string $value): array => ['scope' => 'setting', 'name' => $name, 'value' => $value], ...self::columns([
                'cron_status' => '{"day":true,"volume":true,"remove":true,"test":true}', 'daywarn' => '400', 'volumewarn' => '2', 'removedayc' => '40000', 'limit_usertest_all' => '5000',
                'affiliatespercentage' => '100',
            ])),
            'affiliates' => [['status_commission' => 'oncommission', 'Discount' => 'onDiscountaffiliates', 'price_Discount' => '10000000', 'porsant_one_buy' => 'on_buy_porsant']],
            'marzban_panel' => [[
                'name_panel' => 'آلمان', 'type' => 'marzban', 'status' => 'active', 'customvolume' => '{"f":"1"}', 'pricecustomvolume' => '{"f":"100000000"}', 'pricecustomtime' => '{"f":"1"}',
                'mainvolume' => '{"f":"0"}', 'maxvolume' => '{"f":"99999"}', 'maintime' => '{"f":"0"}', 'maxtime' => '{"f":"9999"}',
            ]],
        ]);

        $run = new Run($this->reviewed(), Choices::of(['panels' => ['آلمان' => ['action' => Choices::SERVER, 'server_id' => $this->fakeServer()->id]]]), 'MirzaBot', $this->service(Links::class), $this->service(Encrypter::class));
        foreach (ShopSettings::settings($staged) as $record) {
            $this->service(SettingsWriter::class)->write($run, $record);
        }

        self::assertSame([], $run->problems(), 'every figure at the shop\'s bounds: none refused');
        $rows = $this->rows();
        self::assertSame([30, 8760, 100, 100, '10000000.00', 1, 10000, 1, 365], [$rows['reminders.expiry_days'], $rows['expired.cleanup_hours'], $rows['test.per_user'], $rows['referral.rate'], $rows['referral.start_referrer'], $rows['custom.traffic_min'], $rows['custom.traffic_max'], $rows['custom.days_min'], $rows['custom.days_max']]);
    }

    public function testOneTheFormRefusesIsNamedAndTheRestCome(): void
    {
        $record = new ImportedSettings('reminders', 'reminders', ['reminders.expiry' => true, 'reminders.expiry_days' => 40], ['reminders.expiry' => 'cron_status.day', 'reminders.expiry_days' => 'daywarn']);

        $run = $this->write($record);

        self::assertSame(['reminders.expiry' => true], $this->rows());
        $problems = $run->problems();
        self::assertCount(1, $problems);
        self::assertSame(['settings', 'daywarn', 'refused'], [$problems[0]['kind'], $problems[0]['source_key'], $problems[0]['reason']]);
        self::assertSame("\u{2068}40\u{2069}: تعداد روز باید عددی بین 1 تا 30 باشد.", $problems[0]['detail']);
        self::assertSame(['created' => 1, 'linked' => 0, 'skipped' => 1], Run::tally($run->counts())['settings'] ?? null);
    }

    public function testTheFormsRulesAcrossFieldsHold(): void
    {
        $record = new ImportedSettings('renewal', 'renewal', ['renewal.method_extend' => false, 'renewal.method_reset_traffic' => true, 'renewal.method_reset_time' => false, 'renewal.default_method' => 'reset_traffic'], []);

        $this->write($record);

        self::assertSame(['renewal.default_method' => 'reset_traffic', 'renewal.method_extend' => false, 'renewal.method_reset_time' => false, 'renewal.method_reset_traffic' => true], $this->rows(), 'every method off but one, and that one the default: checked together');
    }

    public function testServersAreThoseThePanelsMapTo(): void
    {
        $server = $this->fakeServer();
        $record = new ImportedSettings('custom', 'custom_services', ['custom.traffic_min' => 5], [], ['custom.servers' => ['p1', 'p2']], 'custom.enabled');

        $this->write($record, choices: ['panels' => ['p1' => ['action' => Choices::SERVER, 'server_id' => $server->id], 'p2' => ['action' => Choices::SKIP]]]);
        self::assertSame(['custom.servers' => [$server->id], 'custom.traffic_min' => 5], $this->rows());
    }

    public function testServersOfPanelsThatCameToNoneAreNone(): void
    {
        $record = new ImportedSettings('custom', 'custom_services', ['custom.traffic_min' => 5], [], ['custom.servers' => ['p1']], 'custom.enabled');

        $run = $this->write($record, choices: ['panels' => ['p1' => ['action' => Choices::SKIP]]]);

        self::assertSame(['custom.traffic_min' => 5], $this->rows(), 'no panel of it came: nothing to sell on');
        self::assertSame(1, Run::reasons($run->counts())['panel_skipped'] ?? 0);
    }

    /**
     * The record written by the stage for `$import` (a fresh one in review unless given), with `$choices`.
     *
     * @param array<string, mixed> $choices
     */
    private function write(ImportedSettings $record, ?Import $import = null, array $choices = []): Run
    {
        $run = new Run($import ?? $this->reviewed(), Choices::of($choices), 'ربات آزمایشی', $this->service(Links::class), $this->service(Encrypter::class));
        $this->service(SettingsWriter::class)->write($run, $record);

        return $run;
    }

    private function settings(): Settings
    {
        return $this->service(Settings::class);
    }

    /**
     * `$work` done while `$then` runs once right after its first reading of the shop's settings — as another process's
     * save would land.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function afterTheFirstReading(\Closure $then, \Closure $work): mixed
    {
        $done = false;

        return $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$done, $then): void {
            if (!$done && preg_match('/^select\b.*\bfrom\W+\w*settings\W/i', $query->sql) === 1) {
                $done = true;
                $then();
            }
        }, $work);
    }

    /**
     * A map as two lists, its keys and its values, for array_map() to walk together.
     *
     * @param array<string, string> $map
     * @return array{list<string>, list<string>}
     */
    private static function columns(array $map): array
    {
        return [array_map(strval(...), array_keys($map)), array_values($map)];
    }

    /** @return array<string, mixed> The main shop's settings rows, decoded, by key. */
    private function rows(): array
    {
        return Setting::query()->where('bot_id', 1)->orderBy('key')->get()->mapWithKeys(static fn(Setting $row): array => [$row->key => json_decode((string) $row->value, true)])->all();
    }
}

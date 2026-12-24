<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Rates\DTO\CurrencyConfig;
use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Services\RateSettings;
use App\Modules\Settings\Services\BotSettingsScreen;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\Sections\Owner\Agency\AgencyEnd;
use App\Modules\Telegram\Admin\Ui\Answer;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Screens;
use App\Modules\Telegram\Admin\Ui\Settings\FieldDef;
use App\Modules\Telegram\Admin\Ui\Settings\SettingsScreen;
use App\Modules\Telegram\Api\BotApi;
use App\Support\LocalTime;
use App\Support\Persian;
use App\Support\Traffic;
use App\Support\Unit;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;

/**
 * A number typed at a question of the bot's management is never saved as another, whichever screen asks it: «۱٬۵» — a
 * thousands mark that groups no thousands — is asked again, never 15; a part of a list that is no number refuses the
 * list, never left out of it.
 */
final class TypedNumbersTest extends BotTestCase
{
    /** What is no whole number, each of them one to a reader that drops what it does not know: 15, 125, 5000, 510, 7. */
    private const NO_WHOLE = ['۱٬۵', '12,5', '۵۰،۰۰', '۱٫۵', '5 10', '1e3', '-7', '9999999999999'];

    /** The same where a fraction is taken: «۱٫۵» is one there, two points are not. */
    private const NO_DECIMAL = ['۱٬۵', '12,5', '۵۰،۰۰', '1.5.5', '5 10', '1e3', '-7', '9999999999999'];

    /** The settings cards' numbers (`screen.field`) hidden beside the one of them asked: the draw's other two prizes. */
    private const HIDDEN = ['lts.lottery_traffic_gb', 'lts.lottery_days'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
    }

    public function testAnAccountsAgeIsNever15ForOnePointFive(): void
    {
        $card = $this->cardMethod();
        $this->tapAs(Nav::to('pmv', 'age', $card->id));
        $this->sayAs('۱٬۵');
        self::assertNull($card->refresh()->min_account_days);
        self::assertStringContainsString('حداقل عمر حساب باید عددی از ۰ تا ۳٬۶۵۰ روز باشد', implode("\n", $this->said()));
    }

    public function testACustomersOwnDiscountIsNever15ForOnePointFive(): void
    {
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $this->tapAs(Nav::to('usv', 'disc', $ali->id));
        $this->sayAs('۱٬۵');
        self::assertSame(0, $ali->refresh()->discount_percent);
        $this->sayAs("\u{200F}۱۵\u{200E}");
        self::assertSame(15, $ali->refresh()->discount_percent, 'direction marks pasted with it are no part of it');
    }

    public function testAMarkupAndAManualRateAreReadAsTheServerReadsThem(): void
    {
        $this->tapAs(Nav::to('fxc', 'mk', 'USDT'));
        $this->sayAs('۱٬۵');
        self::assertSame('0', $this->currency(Currency::USDT)->markup, 'never 15%');
        $this->tapAs(Nav::to('fxc', 'man', 'USD'));
        $this->sayAs('۹۰۵۰۰٬۵');
        self::assertNull($this->currency(Currency::USD)->manualRate, 'never 905,005 Toman');
        $this->sayAs('۹۰،۵۰۰');
        self::assertSame('90500', $this->currency(Currency::USD)->manualRate, 'a Persian comma between groups of three digits: thousands');
    }

    public function testAnAgencysEndIsNever15DaysForOnePointFive(): void
    {
        self::assertNull(AgencyEnd::typed('۱٬۵'));
        self::assertNotNull(AgencyEnd::typed("\u{200F}۱۵"), 'fifteen days, a direction mark before it');
    }

    public function testAnAnswersWordsKeepTheirThousandsMarkAndItsListIsWholeOrNone(): void
    {
        $answer = fn(string $text): Answer => new Answer($this->message($text), $this->service(BotApi::class));

        self::assertSame(['1,5', '90,500', 'https://example.com:8443'], [$answer('۱٬۵')->latin(), $answer('۹۰٬۵۰۰')->latin(), $answer('https://example.com:۸۴۴۳')->latin()]);
        self::assertSame([50_000, 100_000], $answer('۵۰٬۰۰۰، ۱۰۰٬۰۰۰')->numbers());
        self::assertSame([], $answer('۵۰۰۰۰، ۱۲٫۵')->numbers(), 'a part that is no whole number: the list asked again, not saved without it');
        self::assertSame([50_000, 50_000, null], [$answer('۵۰،۰۰۰')->integer(), $answer("\u{2068}۵۰،۰۰۰\u{2069}")->integer(), $answer('۵۰،۰۰')->integer()]);
        self::assertSame('1.5', $answer("۱٫۵ گیگ\u{200F}")->fraction(Unit::Gigabyte));
        self::assertSame('1.5', $answer("\u{200F}۱/۵")->decimal());
    }

    public function testTheShopsAmountsAndAPlansAreTypedInTheSameTwoForms(): void
    {
        $this->botSettings('extras', ['extras_enabled' => true, 'extra_traffic_price' => '3000']);
        $shop = fn(): mixed => $this->service(BotSettingsScreen::class)->present()['extra_traffic_options'] ?? null;
        $this->tapAs(Nav::to('bsx', 'e', 2));
        $this->sayAs('10=45،500');
        self::assertStringContainsString('«10=45،500» خوانده نشد', implode("\n", $this->said()));
        self::assertSame([], $shop(), 'never 10 at 45 Toman and a 500 GB button');
        $this->sayAs("۱۰ ۴۵۰۰۰\n20=90000");
        self::assertSame([['quantity' => 10, 'price' => '45000.00'], ['quantity' => 20, 'price' => '90000.00']], $shop());

        $plan = $this->plan(['name' => 'ماهانه'], $this->sellingServer());
        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        $this->tapAs(Nav::to('plx', 'mode', 'own'));
        $this->tapAs(Nav::to('plx', 'f', 'traffic', 'options'));
        $this->sayAs("1,000=900000\n20 90000");
        $this->tapAs(Nav::to('ple', 'save'));
        self::assertSame([[20, '90000.00'], [1000, '900000.00']], array_map(static fn(array $option): array => [$option['quantity'], $option['price']], $plan->refresh()->extras['traffic_options'] ?? []));
    }

    /** A percent's sign is let go beside its number alone: between two digits it is no decimal point, nor nothing. */
    public function testAPercentSignInsideANumberIsNotDroppedFromIt(): void
    {
        $this->tapAs(Nav::to('fxc', 'mk', 'USDT'));
        $this->sayAs('۱٪۵');
        self::assertSame('0', $this->currency(Currency::USDT)->markup, 'never 15%');
        $this->sayAs('٪۱٫۵');
        self::assertSame('1.5', $this->currency(Currency::USDT)->markup, 'its sign first, as many write it');

        $this->tapAs(Nav::to('fxn', SettingsScreen::FIELD, 'spike'));
        $spike = $this->service(RateSettings::class)->read()->spike;
        $this->sayAs('۲٪۵');
        self::assertSame($spike, $this->service(RateSettings::class)->read()->spike, 'never 25%');
        $this->sayAs('۲۵٪');
        self::assertSame('25', $this->service(RateSettings::class)->read()->spike);
    }

    /**
     * Every number, amount and list of numbers of every settings card there is, found on the cards themselves: one a card
     * gets later is asked here too.
     */
    public function testNoNumberOfAnySettingsCardIsReadAsAnother(): void
    {
        // What hides a number while it is off.
        $this->botSettings('extras', ['extras_enabled' => true]);
        $this->botSettings('referral', ['referral_enabled' => true]);
        $this->botSettings('payg', ['payg_enabled' => true]);
        $this->botSettings('wallet_transfers', ['wallet_transfer_enabled' => true]);
        $this->botSettings('reminders', ['expiry_reminder' => true, 'traffic_reminder' => true]);
        $this->botSettings('expired_services', ['expired_cleanup' => true]);
        $this->botSettings('wheel', ['wheel_enabled' => true]);
        $this->botSettings('lottery', ['lottery_enabled' => true, 'lottery_prize' => 'wallet']);
        $server = $this->sellingServer();
        $this->tapAs(Nav::to('tsrv', 'srv', $server->id));

        $screens = $this->service(Screens::class);
        $seat = $this->service(AdminSeats::class)->of($this->owner()) ?? self::fail('no seat');
        $ids = (new \ReflectionMethod(Screens::class, 'all'))->invoke(null);
        self::assertIsArray($ids);
        $kept = fn(): array => [$this->rows('settings'), $server->refresh()->getAttributes()];
        $before = $kept();
        $asked = [];
        $hidden = [];
        foreach (array_keys($ids) as $id) {
            $card = $screens->get((string) $id);
            if (!$card instanceof SettingsScreen || !$card->allows($seat)) {
                continue;
            }
            $fields = (new \ReflectionMethod($card, 'fields'))->invoke($card);
            foreach (is_array($fields) ? $fields : [] as $field) {
                if (!$field instanceof FieldDef || !in_array($field->type, [FieldDef::NUMBER, FieldDef::MONEY, FieldDef::LIST], true)) {
                    continue;
                }
                $this->wait();
                $this->tapAs(Nav::to((string) $id, SettingsScreen::FIELD, $field->name));
                if (!str_contains($this->lastSaid(), '✍️')) {
                    $hidden[] = "{$id}.{$field->name}";

                    continue;
                }
                $asked[] = "{$id}.{$field->name}";
                // In a list «,» that groups no thousands parts two numbers ("1,5"); «٬» never does (Input::numbersOf()).
                foreach ($field->type === FieldDef::LIST ? ['۱٬۵', '۵۰، ۱٫۵', '50، 1e3', '۵۰ -۷'] : ['۱٬۵', '۱٫۵', '5 10', '-7'] as $typed) {
                    $this->sayAs($typed);
                    self::assertStringContainsString('⚠️', $this->lastSaid(), "{$id}.{$field->name}: «{$typed}» refused");
                    self::assertStringContainsString('✍️ ', $this->lastSaid(), "{$id}.{$field->name}: «{$typed}» asked again");
                }
                self::assertSame($before, $kept(), "{$id}.{$field->name}: nothing of it kept");
            }
        }
        self::assertGreaterThan(45, count($asked), 'the cards were walked: ' . implode(', ', $asked));
        self::assertSame(self::HIDDEN, $hidden, 'every other number was asked: turn on above what hides a new one');
    }

    /** Days and gigabytes given: to every service, to one, to a server's, to an agent's bot. */
    public function testDaysAndTrafficGivenAreNeverReadAsAnother(): void
    {
        $this->fakePanel();
        $server = $this->sellingServer();
        $service = $this->mirrored($this->subscription($this->customer(['telegram_id' => 1111]), $this->plan([], $server), $server, 'ali_1'));

        $this->tapAs(Nav::to('mgn', 'new'));
        $this->tapAs(Nav::to('mgn', 'a', 'all'));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۱٬۰۰۰ روز');
        $this->refuses(self::NO_DECIMAL);
        $this->sayAs('۱٫۵');
        $this->tapAs(Nav::to('mgn', 'skip', 'why'));
        self::assertStringContainsString('۱٬۰۰۰ روز', $this->lastSaid());
        self::assertStringContainsString('۱٫۵ گیگ', $this->lastSaid());

        $this->tapAs(Nav::to('sbe', 'new', $service->id));
        $this->tapAs(Nav::to('sbe', 'dt', $service->id));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۱۵');
        $this->tapAs(Nav::to('sbe', 'gt', $service->id));
        $this->refuses(self::NO_DECIMAL);
        $this->sayAs('۰/۵ گیگ');
        self::assertStringContainsString('۱۵ روز', $this->lastSaid());
        self::assertStringContainsString('۰٫۵ گیگ', $this->lastSaid());

        $this->tapAs(Nav::to('svgn', 'new', $server->id));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۱۵');
        $this->refuses(self::NO_DECIMAL);
        $this->sayAs('۱٫۵');
        $this->tapAs(Nav::to('svgn', 's', 'reason'));
        self::assertStringContainsString('<b>۱۵</b>', str_replace(' روز', '', $this->lastSaid()));
        self::assertStringContainsString('<b>۱٫۵ گیگابایت</b>', $this->lastSaid());

        $bot = $this->agentBot(traffic: 20);
        $this->tapAs(Nav::to('agt', 'show', $bot->user_id));
        $this->tapAs(Nav::to('agt', 'add'));
        $this->refuses(self::NO_DECIMAL);
        $this->sayAs('۱٫۵');
        self::assertStringContainsString('۱٫۵ گیگابایت به حجم ربات', $this->lastSaid());
        self::assertSame(Traffic::bytesOfGb(20), $bot->refresh()->trafficBalance());
    }

    /** Money moved by hand: a wallet, an order support makes, a refund, an agent's credit and minimum. */
    public function testAnAmountOfMoneyIsNeverReadAsAnother(): void
    {
        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->fakePanel();
        $server = $this->sellingServer();
        $plan = $this->plan(['price' => '120000.00'], $server);
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);

        $this->tapAs(Nav::to('usw', 'add', $ali->id));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۵۰،۰۰۰');
        $this->tapAs(Nav::to('usw', 'skip', $ali->id));
        $this->tapAs($this->marked(Nav::to('usw', 'do', $ali->id)));
        self::assertSame('50000.00', $ali->balance(), 'the one answer that was a number, once');

        $this->tapAs(Nav::to('uso', 'new', $ali->id));
        $this->tapAs(Nav::to('uso', 'k', $ali->id, 'custom'));
        foreach (['۱۵ گیگ', '۱۵ روز', '۲ کاربره'] as $good) {
            $this->refuses(self::NO_WHOLE);
            $this->sayAs($good);
        }
        $this->tapAs(Nav::to('uso', 's', $ali->id, $server->id));
        $this->tapAs(Nav::to('uso', 'pm', $ali->id, 'wallet'));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۴۵ هزار تومان');
        foreach (['۱۵ گیگابایت', '۱۵ روز', '۲ کاربر', '۴۵٬۰۰۰ تومان'] as $fact) {
            self::assertStringContainsString($fact, $this->lastSaid());
        }

        $service = $this->mirrored($this->subscription($ali, $plan, $server, 'ali_1', ['starts_at' => now()->subDays(10), 'expires_at' => now()->addDays(20)]));
        $this->purchaseOrder($ali, $plan, $server, ['status' => OrderStatus::Fulfilled, 'subscription_id' => $service->id, 'fulfilled_at' => now()->subDays(10)]);
        $this->tapAs(Nav::to('sbv', 'dea', $service->id));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۴۵،۰۰۰');
        self::assertStringContainsString('۴۵٬۰۰۰ تومان به کیف پول مشتری برمی‌گردد', $this->lastSaid());

        $agent = $this->agentBot()->agent ?? self::fail('no agent');
        $this->tapAs(Nav::to('age', 'edit', $agent->id));
        foreach (['cr' => ['۱۰۰ هزار', '۱۰۰٬۰۰۰ تومان'], 'mn' => ['۲۰۰،۰۰۰', '۲۰۰٬۰۰۰ تومان'], 'ex' => ['۱۵', Persian::date(now()->addDays(15))]] as $field => [$good, $said]) {
            $this->tapAs(Nav::to('age', $field));
            $this->refuses(self::NO_WHOLE);
            $this->sayAs($good);
            self::assertStringContainsString($said, $this->lastSaid(), $field);
        }
        self::assertSame('0.00', $agent->refresh()->credit_limit, 'a draft until it is saved');
    }

    /** What is sold: a plan's prices and terms, its own extras, prices changed together, the custom services' tiers. */
    public function testAPlansNumbersAreNeverReadAsOthers(): void
    {
        $plan = $this->plan(['name' => 'ماهانه', 'price' => '100000.00'], $this->sellingServer());
        $this->tapAs(Nav::to('ple', 'edit', $plan->id));
        foreach (['price' => '۱۲۰،۰۰۰', 'first_purchase_price' => '۹۰ هزار تومان', 'agent_price' => '80000', 'ip_limit' => '۲'] as $field => $good) {
            $this->tapAs(Nav::to('ple', 'f', $field));
            $this->refuses(self::NO_WHOLE);
            $this->sayAs($good);
        }
        $this->tapAs(Nav::to('ple', 'f', 'traffic_gb'));
        $this->refuses(self::NO_DECIMAL);
        $this->sayAs('۱٫۵ گیگ');
        $this->tapAs(Nav::to('ple', 'f', 'duration_hours'));
        $this->refuses([...self::NO_WHOLE, '۱٬۵ ساعت', '۱ روز و ۱٬۵ ساعت', '۱۲٫۵ ساعت']);
        $this->sayAs('۱ روز و ۶ ساعت');
        $this->tapAs(Nav::to('plx', 'mode', 'own'));
        foreach (['price' => '۳٬۰۰۰', 'min' => '۵', 'max' => '۱٬۰۰۰'] as $field => $good) {
            $this->tapAs(Nav::to('plx', 'f', 'traffic', $field));
            $this->refuses(self::NO_WHOLE);
            $this->sayAs($good);
        }
        $this->tapAs(Nav::to('ple', 'save'));
        $plan->refresh();
        self::assertSame(['120000.00', '90000.00', '80000.00', 2, 1.5, 30], [$plan->price, $plan->first_purchase_price, $plan->agent_price, $plan->ip_limit, (float) $plan->traffic_gb, $plan->duration_hours]);
        self::assertSame(['3000.00', 5, 1000], [$plan->extras['traffic_price'] ?? null, $plan->extras['traffic_min'] ?? null, $plan->extras['traffic_max'] ?? null]);

        $this->tapAs(Nav::to('plp', 'new'));
        $this->tapAs(Nav::to('plp', 'val'));
        $this->refuses(self::NO_DECIMAL);
        $this->sayAs('۷٫۵');
        self::assertStringContainsString('درصد تغییر: <b>۷٫۵٪</b>', $this->lastSaid());
        $this->tapAs(Nav::to('plp', 'mode', 'amount'));
        $this->tapAs(Nav::to('plp', 'val'));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۵،۰۰۰');
        self::assertStringContainsString('مبلغ تغییر: <b>۵٬۰۰۰ تومان</b>', $this->lastSaid());

        $this->tapAs(Nav::to('cst', 'add', 'traffic'));
        $this->refuses(['۱٬۵ ۲۵۰۰', '۵۰ ۲٬۵', '50 2,5', '۵۰ ۲۵۰۰٫۵', '1.5 2500', '50']);
        $this->sayAs('۵۰ ۲،۵۰۰');
        self::assertStringContainsString('۲٬۵۰۰ تومان', $this->lastSaid());
        $this->tapAs(Nav::to('cst', 'add', 'days'));
        $this->sayAs('۱ ۱۰۰۰');
        foreach (['gb' => ['۶۰', '۶۰ گیگابایت × ۲٬۵۰۰ تومان'], 'days' => ['۴۵', '۴۵ روز × ۱٬۰۰۰ تومان']] as $field => [$good, $said]) {
            $this->tapAs(Nav::to('csc', $field));
            $this->refuses(self::NO_WHOLE);
            $this->sayAs($good);
            self::assertStringContainsString($said, $this->lastSaid());
        }
    }

    /** The forms of the discounts and rewards read each kind of number in one place (Marketing\Form\Step): one of each kind. */
    public function testARewardsNumbersAndDaysAreNeverReadAsOthers(): void
    {
        Carbon::setTestNow('2026-11-01 12:00:00');
        $this->tapAs(Nav::to('dcf', 'new'));
        $this->sayAs('nowruz');
        $this->tapAs(Nav::to('dcf', 'pick', 'type', 0, self::mark('percent')));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۱۵');
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۵۰ هزار تومان');
        $this->tapAs(Nav::to('dcf', 'ask', 'max_uses'));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۱٬۰۰۰');
        $this->tapAs(Nav::to('dcf', 'ask', 'ends_at'));
        $this->refuses(['۱۵', '۱۴۰۶/۱۳/۰۱', '۱۴۰۶/۰۷/۳۱', '1406/01/15 25', '1406/01/15 1,5', '۱۴۰۶/۰۱', '06/01/15', 'فردا']);
        $this->sayAs('۱۴۰۶/۰۱/۱۵ ۱۸');
        $this->tapAs(Nav::to('dcf', 'save'));
        $code = DiscountCode::query()->sole();
        self::assertSame(['15.00', '50000.00', 1000], [$code->value, $code->max_discount, $code->max_uses]);
        self::assertSame('2027-04-04 18:00', LocalTime::of($code->ends_at ?? self::fail('no end'))->format('Y-m-d H:i'));

        $this->tapAs(Nav::to('whf', 'new'));
        $this->sayAs('حجم');
        $this->tapAs(Nav::to('whf', 'pick', 1, 1));
        $this->refuses(self::NO_DECIMAL);
        $this->sayAs('۲٫۵ گیگ');
        $this->tapAs(Nav::to('whf', 'q', 6, 0));
        self::assertStringContainsString('۲٫۵ گیگابایت', $this->lastSaid());
    }

    /** The owner's forms: a server's timeout, a card's cap, an agency level's price, a config.php group, a task's timing. */
    public function testTheOwnersFormsAndTheScheduleReadNoNumberAsAnother(): void
    {
        $this->configFile(['APP_NAME' => 'AmoBot', 'APP_URL' => 'http://localhost', 'APP_KEY' => 'base64:x', 'LOG_LEVEL' => 'info']);
        $server = $this->panelServer('DE-1');
        $this->tapAs(Nav::to('svf', 'edit', $server->id));
        $this->tapAs(Nav::to('svf', 'adv', 1));
        $this->tapAs(Nav::to('svf', 'e', 'timeout'));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۲۵');
        self::assertStringContainsString('<b>۲۵ ثانیه</b>', $this->lastSaid());

        $method = $this->cardMethod();
        $this->tapAs(Nav::to('pmc', 'show', $method->id));
        $this->tapAs(Nav::to('pmcn', 'edit', $method->cards()->sole()->id));
        $this->tapAs(Nav::to('pmcn', 'e', 'daily_cap'));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۳۰۰،۰۰۰');
        $this->tapAs(Nav::to('pmcn', 'save'));
        self::assertSame('300000.00', $method->cards()->sole()->daily_cap);

        $level = $this->agencyLevel();
        $this->tapAs(Nav::to('agkn', 'edit', $level->id));
        $this->tapAs(Nav::to('agkn', 'e', 'price_per_gb'));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۴،۰۰۰');
        $this->tapAs(Nav::to('agkn', 'save'));
        self::assertSame('4000.00', $level->refresh()->price_per_gb);

        $this->tapAs(Nav::to('ppt', 'e', 'poll_timeout'));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۲۵');
        self::assertStringContainsString('<b>۲۵', $this->lastSaid());
        $this->tapAs(Nav::to('ppid', 'e', 'port'));
        $this->refuses(self::NO_WHOLE);
        $this->sayAs('۳۳۰۷');
        self::assertStringContainsString('پورت: <b>3307<', $this->lastSaid(), 'a port\'s digits are Latin');

        $kept = $this->rows('settings');
        $this->tapAs(Nav::to('ppjt', 'e', 0, 0));
        $this->refuses(self::NO_WHOLE);
        self::assertSame($kept, $this->rows('settings'));
        $this->sayAs('۷۷');
        self::assertNotSame($kept, $kept = $this->rows('settings'), 'the one that was a number, saved');
        $this->tapAs(Nav::to('ppjt', 'es', 0));
        // «۲٬۳۰» and «2.30» are half past two there (Scheduler::typedClock()).
        $this->refuses(['230', '۲۴:۰۰', '۱۲:۶۰', '-1:30', '2:30:15', 'صبح']);
        self::assertSame($kept, $this->rows('settings'), 'no time of day: nothing saved');
        $this->sayAs('۲:۳۰');
        self::assertStringContainsString('۰۲:۳۰', $this->lastSaid());
    }

    /** A number that names someone — a Telegram id, a customer's number — names nobody once it is another number. */
    public function testANumberThatNamesACustomerNamesNoOther(): void
    {
        $sara = $this->customer(['telegram_id' => 5252, 'first_name' => 'Sara']);
        $this->tapAs(Nav::to('ba', 'add'));
        foreach (['۵٬۲۵۲', '5,252', '#۵٬۲۵۲', '-5252', '05252'] as $typed) {
            $this->wait();
            $this->sayAs($typed);
            self::assertStringNotContainsString('این کاربر مدیر ربات شود؟', $this->lastSaid(), $typed);
        }
        $this->sayAs("\u{200E}۵۲۵۲");
        self::assertStringContainsString('این کاربر مدیر ربات شود؟', $this->lastSaid());
        self::assertStringContainsString('Sara', $this->lastSaid());
        self::assertFalse($sara->refresh()->isAdmin(), 'asked first');

        $service = $this->subscription($this->customer(['telegram_id' => 1111]), $this->plan(), $this->fakeServer(), 'ali_1');
        $this->tapAs(Nav::to('sbv', 'tr', $service->id));
        $this->refuses(['۵٬۲۵۲', '5,252', '-5252', '5252.0']);
        $this->sayAs('۵۲۵۲');
        self::assertStringContainsString('Sara', $this->lastSaid());
    }

    /**
     * Each of `$typed` sent at the question waiting: refused, over the same question asked again.
     *
     * @param list<string> $typed
     */
    private function refuses(array $typed): void
    {
        $question = fn(): string => preg_match('/✍️ [^\n<]+/u', $this->lastSaid(), $match) === 1 ? $match[0] : self::fail('No question is waiting: ' . $this->lastSaid());
        $asked = $question();
        foreach ($typed as $answer) {
            $this->wait();
            $this->sayAs($answer);
            self::assertStringContainsString('⚠️', $this->lastSaid(), "«{$asked}»: «{$answer}» refused");
            self::assertSame($asked, $question(), "«{$answer}»: asked again");
        }
    }

    /** A person takes their time: a flood is not what is tested here. */
    private function wait(): void
    {
        Carbon::setTestNow(now()->addSeconds(10));
    }

    /**
     * Every row of a table, to tell that none was written.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $table): array
    {
        return array_map(static fn(object $row): array => (array) $row, $this->db()->table($table)->orderBy('id')->get()->all());
    }

    private function currency(Currency $currency): CurrencyConfig
    {
        return $this->service(RateSettings::class)->read()->currency($currency);
    }
}

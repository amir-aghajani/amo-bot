<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\MirzaBot;

use App\Modules\Catalog\DTO\Package;
use App\Modules\Imports\Migrators\Faoxima\Panels as FaoximaPanels;
use App\Modules\Imports\Records\ImportedSettings;
use App\Modules\Imports\Staging\Staged;
use App\Modules\Imports\Survey\LeftBehind;
use App\Modules\Referrals\Enums\StartGiftTrigger;
use App\Modules\Referrals\Services\ReferralSettings;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Services\LotterySettings;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Services\ExpiredServicesSettings;
use App\Modules\Telegram\BotSettings;
use App\Support\Money;
use App\Support\Persian;

/**
 * The shop-wide settings of a bot of MirzaBot's line — MirzaBot's and Faoxima's keep them under the same names (Config) —
 * that the shop has a home for, each group of the shop's own at a place of its own (PLACES): the reminders, the removal
 * of ended services, the free tests' allowance, the renewal method and the clients' names (when every panel agrees: the
 * shop has one for all), the custom service, the extras' switch and prices, the referral program, the nightly draw, the support
 * contact, the phone rule and the newcomers' reports. What gives money or access comes switched off — a referral's
 * commission, a draw's prize, a free test, a built service, the phone rule, the removal of ended services, the traffic
 * reminder — its numbers brought for the owner to switch it on (warnings()); a feature the owner runs already is theirs
 * (ImportedSettings::$guard). A figure past the shop's bounds comes at the nearest one on the safe side (the fewer tests,
 * the longer delay, the smaller build), and money the shop cannot take as it was does not come at all — never a bigger
 * default in its stead —; the review says which. What the shop has no home for is named (left(), warnings()): the old
 * bot's report group, its lucky wheel's prize, and the switches of features the shop does not have.
 */
final class ShopSettings
{
    public const MIRZABOT = 'mirzabot';
    public const FAOXIMA = 'faoxima';

    /** Each record's place (the generator's key): fixed, so a resumed import finds the same one. */
    private const PLACES = ['reminders' => 1, 'cleanup' => 2, 'tests' => 3, 'renewal' => 4, 'names' => 5, 'custom' => 6, 'extras' => 7, 'referral' => 8, 'lottery' => 9, 'support' => 10, 'phone' => 11, 'reports' => 12];

    /** The extras the shop keeps one price of, by LinePanels' kind: the price's key here, and the column the bot kept it in. */
    private const EXTRAS = ['traffic' => ['extras.traffic_price', 'priceextravolume'], 'time' => ['extras.time_price', 'priceextratime']];

    /** The most the shop's forms take, where they keep no constant of it: ReminderSettings' days, TestAccountSettings' tests, ReferralSettings' percent. */
    private const EXPIRY_DAYS_MOST = 30;
    private const TESTS_MOST = 100;
    private const RATE_MOST = 100;

    /** Configs sold by hand («فروش دستی»): no panel behind them. */
    private const MANUAL = 'Manualsale';

    /** The audience a panel's custom service is read for: the bot's customers (`f`), not its agents' levels. */
    private const CUSTOMERS = 'f';

    /** The column of the wheel's prize, its name as the bots spell it: a tatweel (U+0640) between «wheel» and «luck». */
    private const WHEEL_PRIZE = "wheel\u{0640}luck_price";

    /** The wheel's switch Faoxima and an older MirzaBot keep, «0» for off (MirzaBot dropped it for its keyboard's button). */
    private const WHEEL_SWITCH = "wheel\u{0640}luck";

    /**
     * How a panel's renewal (`Methodextend`) adds its package, as the shop's method and — for «تمدید پلن فعلی» — whether
     * the traffic left carries over: MirzaBot's keys since 0.9.x and the labels it and Faoxima kept before (Persian and
     * English). Resetting both at once has no match here: it renews as «تمدید پلن فعلی», the new period starting when the
     * current one ends (Faoxima's «رزرو اشتراک» too).
     */
    private const RENEWALS = [
        'resetVolumeTime' => ['extend', false],
        'ریست حجم و زمان' => ['extend', false],
        'رزرو اشتراک' => ['extend', false],
        'addTimeVolumeNextMonth' => ['extend', true],
        'افزودن حجم و زمان' => ['extend', true],
        'اضافه شدن زمان و حجم به ماه بعد' => ['extend', true],
        'Adding time and volume to the next month' => ['extend', true],
        'addTimeConvertVolume' => ['extend', true],
        'انتقال باقی مانده به ماه بعد' => ['extend', true],
        'اضافه شدن زمان و تبدیل حجم کل به حجم باقی مانده' => ['extend', true],
        'Adding time and converting total volume to remaining volume' => ['extend', true],
        'smartRenew' => ['extend', true],
        'تمدید هوشمند (قبل از اتمام: انتقال باقی مانده، بعد از اتمام: شروع از صفر)' => ['extend', true],
        'resetTimeAddVolume' => ['reset_time', null],
        'ریست زمان، افزودن حجم' => ['reset_time', null],
        'ریست زمان و اضافه کردن حجم قبلی' => ['reset_time', null],
        'Reset time and add previous volume' => ['reset_time', null],
        'resetVolumeAddTime' => ['reset_traffic', null],
        'ریست حجم، افزودن زمان' => ['reset_traffic', null],
        'ریست شدن حجم و اضافه شدن زمان' => ['reset_traffic', null],
        'Reset volume and add time' => ['reset_traffic', null],
    ];

    /**
     * How a panel names its clients (`MethodUsername`), as the shop's pattern — `{sep}` the bot's separator, `{text}` the
     * panel's own text (`namecustom`) — or `custom` for a name the buyer types: MirzaBot's keys and the labels both bots
     * keep. MirzaBot's per-customer count is {seq}, its shop-wide one {n}.
     */
    private const NAMES = [
        'usernameSequential' => '{username}{sep}{seq}',
        'نام کاربری + عدد به ترتیب' => '{username}{sep}{seq}',
        'numericIdRandom' => '{tg_id}{sep}{random}',
        'آیدی عددی + حروف و عدد رندوم' => '{tg_id}{sep}{random}',
        'customUsername' => 'custom',
        'نام کاربری دلخواه' => 'custom',
        'customUsernameRandom' => 'custom',
        'نام کاربری دلخواه + عدد رندوم' => 'custom',
        'customTextRandom' => '{text}{sep}{random}',
        'متن دلخواه + عدد رندوم' => '{text}{sep}{random}',
        'customTextSequential' => '{text}{sep}{n}',
        'متن دلخواه + عدد ترتیبی' => '{text}{sep}{n}',
        'numericIdSequential' => '{tg_id}{sep}{seq}',
        'آیدی عددی+عدد ترتیبی' => '{tg_id}{sep}{seq}',
        'agentCustomTextSequential' => '{text}{sep}{n}',
        'متن دلخواه نماینده + عدد ترتیبی' => '{text}{sep}{n}',
    ];

    /** Faoxima's own methods; «آیدی عددی» names every service of a customer alike, which no pattern here may. */
    private const FAOXIMA_NAMES = [
        'نام کاربری + حروف و عدد رندوم' => '{username}{sep}{random}',
        'متن دلخواه کاربر + رندوم' => 'custom',
        'آیدی عددی' => null,
    ];

    /** What either bot names a client by when its method is blank or one it does not know. */
    private const NAME_FALLBACK = '{tg_id}{sep}{random}';

    private const OFF = 'این‌ها از ربات قبلی آمد ولی خاموش است تا اول بررسی‌شان کنید و بعد روشنشان کنید: %s.';
    private const TESTS = '«اکانت تست» (%s تست برای هر مشتری%s؛ شرایط تست هر سرور را هم ببینید)';
    private const CLEANUP = '«حذف خودکار سرویس‌های منقضی‌شده» (%s روز بعد از پایان%s؛ اینجا سرویسی که حجمش تمام شده هم با همین فاصله حذف می‌شود)';
    private const CAPPED = '، بیشترین مقدار اینجا، به جای %s ربات قبلی';
    private const CUSTOM = '«سرویس دلخواه» (هر گیگابایت %s و هر روز %s، از %s تا %s گیگابایت و %s تا %s روز، روی سرورهای پنل %s%s)';
    private const CUSTOM_CAPPED = '؛ حدهای بیرون از حد اینجا به نزدیک‌ترین حد رسید';
    private const REFERRAL = '«زیرمجموعه‌گیری» (%s%s)';
    private const REFERRAL_WAS_OFF = '؛ در ربات قبلی هم خاموش بود';
    private const OUTSIDE = 'این‌ها از ربات قبلی بیرون از حد این فروشگاه بود و منتقل نشد؛ اگر لازم است، خودتان تنظیمشان کنید: %s.';
    private const RATE_OUTSIDE = '«درصد پورسانت» %s درصد (اینجا ۱ تا ۱۰۰ درصد)';
    private const GIFT_OUTSIDE = '«هدیه شروع معرف» %s (اینجا تا %s)';
    private const PRIZE_OUTSIDE = '«قرعه‌کشی شبانه» با جایزه %s (اینجا %s تا %s)';
    private const EXTRA_PRICE_OUTSIDE = 'قیمت %s %s (اینجا تا %s)';
    private const CUSTOM_PRICE_OUTSIDE = '«سرویس دلخواه» با هر گیگابایت %s و هر روز %s (اینجا %s تا %s)';
    private const CUSTOM_BOUNDS_OUTSIDE = '«سرویس دلخواه» با کمترینی بیشتر از بیشترین (%s تا %s گیگابایت و %s تا %s روز)';
    private const COMMISSION = 'پورسانت %s درصد از خرید';
    private const FIRST_ONLY = '، فقط اولین خرید';
    private const JOIN_GIFT = 'هدیه %s به معرف برای هر عضو تازه';
    private const NO_COMMISSION = 'پورسانت در ربات قبلی خاموش بود، ولی «درصد پورسانت» اینجا دست‌کم ۱ است';
    private const LOTTERY = '«قرعه‌کشی شبانه» (%s برنده، هر کدام %s%s؛ در ربات قبلی %s نفر اول امتیاز برنده می‌شدند%s، ولی اینجا قرعه بین خریداران است)';
    private const NO_AGENTS = '، بدون نماینده‌ها';
    private const PRIZES = ' با جایزه‌های %s';
    private const PHONE = 'ربات قبلی شماره موبایل مشتری را موقع خرید، اکانت تست و شارژ کیف پول می‌خواست%s. «تایید شماره موبایل» با «فقط موقع این کارها» (خرید، اکانت تست و پرداخت کارت به کارت) آماده آمد ولی خاموش است: اینجا در وب‌سایت و مینی‌اپ هم پرسیده می‌شود، و مشتری‌ای که شماره‌اش نیامده (شماره غیرایرانی، یا «شماره موبایل‌ها» خاموش) باید دوباره آن را بفرستد. بعد از بررسی، آن را در «تنظیمات ربات › عمومی» روشن کنید.';
    private const IRAN_ONLY = '، فقط شماره ایران';
    private const TRAFFIC_REMINDER = 'یادآوری حجم در ربات قبلی وقتی می‌آمد که %s گیگابایت از سرویس مانده بود؛ اینجا با درصد مصرف‌شده است و خاموش آمد تا سرویس‌های منتقل‌شده یک‌باره پیام نگیرند: «بعد از مصرف چند درصد حجم» را در «یادآوری» تنظیم کنید و بعد آن را روشن کنید.';
    private const RENEWAL_SPLIT = 'روش تمدید پنل‌ها در ربات قبلی یکی نبود (%s)؛ اینجا یک روش برای همه سرورهاست و منتقل نشد: آن را در «تنظیمات ربات › تمدید سرویس» انتخاب کنید.';
    private const RENEWAL_CLOSED = 'تمدید سرویس‌های پنل %s در ربات قبلی بسته بود؛ اینجا سرویس هر سروری تمدید می‌شود.';
    private const NAMES_SPLIT = 'نام کاربری سرویس‌ها در پنل‌های ربات قبلی یک‌جور ساخته نمی‌شد (%s)؛ اینجا یک الگو برای همه است و منتقل نشد: آن را در «تنظیمات ربات › نام کاربری سرویس» بگذارید.';
    private const NAME_TYPED = 'نامی که مشتری می‌نویسد';
    private const NAME_NONE = 'فقط آیدی عددی، که اینجا جایی ندارد';
    private const EXTRA_SPLIT = 'قیمت %s در پنل‌های ربات قبلی یکی نبود (%%s)؛ اینجا یک قیمت برای همه پلن‌هاست و منتقل نشد: آن را در «تنظیمات ربات › خرید اضافه» بگذارید.';
    private const EXTRA_UNITS = ['traffic' => 'هر گیگابایت حجم اضافه', 'time' => 'هر روز زمان اضافه'];
    private const EXTRA_UNSOLD = 'نمی‌فروخت';
    private const CUSTOM_SPLIT = '«سرویس دلخواه» ربات قبلی منتقل نشد: پنل %s قیمت یا حد یکسانی نداشتند، یا قیمتشان به تعرفه مدت یا نرخ ارز بسته بود؛ اینجا یک قیمت برای همه است و آن را در «سرویس دلخواه» تنظیم کنید.';
    private const WHEEL = 'گردونه شانس ربات قبلی (جایزه %s با شانس %s%s) منتقل نشد: گردونه اینجا خانه‌هایی دارد که در «گردونه شانس» خودتان می‌سازید.';
    private const WHEEL_DICE = '۱ از ۶';
    private const WHEEL_SLOT = '۱ از ۱۶';
    private const WHEEL_NEWCOMERS = '، فقط برای مشتری‌هایی که هنوز خرید نکرده بودند';
    private const REPORT_GROUP = 'گروه گزارش‌های ربات قبلی منتقل نمی‌شود: این ربات را به همان گروه (یا گروهی تازه) اضافه کنید و آن را از «تنظیمات ربات › گروه گزارش‌ها» وصل کنید.';
    private const NO_HOME = 'تنظیمات روشن ربات قبلی که اینجا معادلی ندارند: %s';
    private const SCORES = 'امتیاز مشتری‌ها برای قرعه‌کشی';

    /** @var array<string, ImportedSettings>|null By record, in place order, once read */
    private ?array $records = null;

    /** @var list<string> What the records left out for being past the shop's bounds (OUTSIDE), as they were read */
    private array $outside = [];

    private Panels|FaoximaPanels|null $linePanels = null;

    /**
     * @param array<string, array<string, ?string>> $panels The panels with clients, by name, in the order staged
     * @param array<string, ?string> $affiliates The referral program's one row
     * @param array<array-key, mixed> $cron Which of the bot's scheduled jobs ran (`cron_status`)
     */
    private function __construct(
        private readonly Staged $staged,
        private readonly Config $config,
        private readonly array $panels,
        private readonly array $affiliates,
        private readonly array $cron,
        private readonly bool $faoxima,
    ) {}

    /** The staged copy's settings, as the bot `$bot` (MIRZABOT, FAOXIMA) reads them. */
    public static function of(Staged $staged, string $bot = self::MIRZABOT): self
    {
        $config = Config::of($staged);
        $panels = [];
        foreach ($staged->all('marzban_panel') as $row) {
            $name = Cell::text($row['name_panel'] ?? null);
            if ($name !== null && !isset($panels[$name]) && trim((string) ($row['type'] ?? '')) !== self::MANUAL) {
                $panels[$name] = $row;
            }
        }

        return new self($staged, $config, $panels, $staged->all('affiliates')[0] ?? [], $config->json(Config::SETTING, 'cron_status') ?? [], $bot === self::FAOXIMA);
    }

    /**
     * The settings, a group at a time, under their places (PLACES) after `$after`.
     *
     * @return \Generator<int, ImportedSettings>
     */
    public static function settings(Staged $staged, int $after = 0, string $bot = self::MIRZABOT): \Generator
    {
        foreach (self::of($staged, $bot)->records() as $name => $record) {
            if (self::PLACES[$name] > $after) {
                yield self::PLACES[$name] => $record;
            }
        }
    }

    /**
     * How many of the shop's settings cards would come (the survey's `settings`): the records the stage goes through, one
     * step each, so its progress reaches its total.
     */
    public function count(): int
    {
        return count($this->records());
    }

    /**
     * What the bot set that never comes: the switches of features the shop has no match for, and the customers' points
     * of a draw that came.
     *
     * @return list<LeftBehind>
     */
    public function left(): array
    {
        $none = array_values(array_filter([
            $this->config->is(Config::SETTING, 'roll_Status', 'rolleon') ? 'پذیرش قوانین پیش از استفاده' : null,
            $this->config->is(Config::SETTING, 'verifystart', 'onverify') ? 'تایید حساب مشتری‌های تازه با مدیر' : null,
            $this->config->is(Config::SETTING, 'bulkbuy', 'onbulk') ? 'خرید عمده' : null,
            array_filter($this->panels, static fn(array $row): bool => trim((string) ($row['changeloc'] ?? '')) === 'onchangeloc') !== [] ? 'تغییر لوکیشن سرویس با مشتری' : null,
            $this->config->is(Config::SETTING, 'Debtsettlement', '1') ? 'تسویه بدهی' : null,
            $this->config->is(Config::SETTING, 'NotUser', 'onnotuser') ? 'جستجوی سرویس با نام کاربری (اینجا «افزودن سرویس با لینک» هست)' : null,
            self::flag($this->cron['on_hold'] ?? null) === true ? 'یادآوری سرویس وصل‌نشده' : null,
            ($this->config->int(Config::SETTING, 'agentreqprice') ?? 0) > 0 ? 'هزینه درخواست نمایندگی' : null,
            $this->faoxima && $this->referralLimits() ? 'محدودیت‌های زیرمجموعه‌گیری (شماره تاییدشده، عمر حساب، سقف روزانه و ماهانه)' : null,
        ]));
        $scores = 0;
        if (isset($this->records()['lottery'])) {
            foreach ($this->staged->rows('user') as $row) {
                $scores += Cell::whole($row['score'] ?? null) > 0 ? 1 : 0;
            }
        }

        return array_values(array_filter([
            new LeftBehind(sprintf(self::NO_HOME, implode('، ', $none)), count($none)),
            new LeftBehind(self::SCORES, $scores),
        ], static fn(LeftBehind $left): bool => $left->count > 0));
    }

    /**
     * What to know first: what came switched off — each figure as it will be, and where it was capped at the shop's bound
     * what it was —, what did not come for being past the shop's bounds, the phone rule ready but off, the traffic
     * reminder's other measure, panels that disagreed on what the shop keeps one of, renewals a panel had closed, the
     * lucky wheel's prize and the report group, which never come.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        $records = $this->records();
        $off = array_values(array_filter([
            isset($records['tests']->values['test.per_user']) ? $this->testsItem((int) $records['tests']->values['test.per_user']) : null,
            isset($records['cleanup']) ? $this->cleanupItem((int) $records['cleanup']->values['expired.cleanup_hours']) : null,
            isset($records['custom']) ? $this->customItem($records['custom']) : null,
            isset($records['referral']) ? $this->referralItem($records['referral']) : null,
            isset($records['lottery']) ? $this->lotteryItem($records['lottery']) : null,
        ]));
        $closed = array_keys(array_filter($this->panels, static fn(array $row): bool => trim((string) ($row['status_extend'] ?? '')) === 'off_extend'));

        return array_values(array_filter([
            $off !== [] ? sprintf(self::OFF, implode('؛ ', $off)) : null,
            $this->outside !== [] ? sprintf(self::OUTSIDE, implode('؛ ', $this->outside)) : null,
            isset($records['phone']) ? sprintf(self::PHONE, $records['phone']->values['bot.phone_iran_only'] === true ? self::IRAN_ONLY : '') : null,
            isset($records['reminders']->values['reminders.traffic']) && $this->trafficReminded() ? sprintf(self::TRAFFIC_REMINDER, Persian::digits((string) $this->volumeWarn())) : null,
            $this->split(self::RENEWAL_SPLIT, $this->renewals(), self::renewalLabel(...)),
            $closed !== [] ? sprintf(self::RENEWAL_CLOSED, Notes::names(array_map(strval(...), $closed))) : null,
            $this->split(self::NAMES_SPLIT, $this->names(), self::nameLabel(...)),
            $this->customSplit(),
            ...$this->extraSplits(),
            $this->wheel(),
            !in_array($this->config->get(Config::SETTING, 'Channel_Report'), [null, '0'], true) ? self::REPORT_GROUP : null,
        ]));
    }

    /**
     * Every record the bot's settings give, by name, in place order.
     *
     * @return array<string, ImportedSettings>
     */
    private function records(): array
    {
        if ($this->records === null) {
            $this->records = !$this->config->any() && $this->panels === [] ? [] : array_filter([
                'reminders' => $this->reminders(),
                'cleanup' => $this->cleanup(),
                'tests' => $this->tests(),
                'renewal' => $this->renewal(),
                'names' => $this->naming(),
                'custom' => $this->custom(),
                'extras' => $this->extras(),
                'referral' => $this->referral(),
                'lottery' => $this->lottery(),
                'support' => $this->support(),
                'phone' => $this->phone(),
                'reports' => $this->reports(),
            ]);
        }

        return $this->records;
    }

    /**
     * The reminders: a service ending (`cron_status.day`, so many days before: `daywarn`, never at 0, at most the shop's
     * most) — the bot kept whether it had reminded each service (`invoice.notifctions`), which the services' stage is to
     * carry, or the first run reminds those again — and its traffic running low (`cron_status.volume`), which comes
     * switched off: the bot reminded at so many GB left (`volumewarn`), and the shop's percent of it used would remind
     * every imported service past it at once.
     */
    private function reminders(): ?ImportedSettings
    {
        $values = $sources = [];
        $day = self::flag($this->cron['day'] ?? null);
        if ($day !== null) {
            $days = $this->config->int(Config::SETTING, 'daywarn');
            $values['reminders.expiry'] = $day && $days !== null && $days >= 1;
            $sources['reminders.expiry'] = 'cron_status.day';
            if ($values['reminders.expiry']) {
                $values['reminders.expiry_days'] = min((int) $days, self::EXPIRY_DAYS_MOST);
                $sources['reminders.expiry_days'] = 'daywarn';
            }
        }
        if (self::flag($this->cron['volume'] ?? null) !== null) {
            $values['reminders.traffic'] = false;
            $sources['reminders.traffic'] = 'cron_status.volume';
        }

        return $values === [] ? null : new ImportedSettings('reminders', 'reminders', $values, $sources);
    }

    /**
     * The removal of ended services (`cron_status.remove`), so many days after the end (`removedayc`) — its hours alone,
     * at most the shop's most (the longer delay), the switch left as the shop has it.
     */
    private function cleanup(): ?ImportedSettings
    {
        $days = $this->config->int(Config::SETTING, 'removedayc');
        if (self::flag($this->cron['remove'] ?? null) !== true || $days === null || $days < 0) {
            return null;
        }

        return new ImportedSettings('cleanup', 'expired_services', ['expired.cleanup_hours' => min($days, intdiv(ExpiredServicesSettings::HOURS_MAX, 24)) * 24], ['expired.cleanup_hours' => 'removedayc'], guard: 'expired.cleanup');
    }

    /**
     * The free tests: how many a new customer had (allowance()) — at most the shop's most —, and whether ended ones were
     * removed (`cron_status.test`). The shop's switch stays as it is.
     */
    private function tests(): ?ImportedSettings
    {
        $values = $sources = [];
        $allowance = $this->allowance();
        if ($allowance !== null && $allowance >= 1) {
            $values['test.per_user'] = min($allowance, self::TESTS_MOST);
            $sources['test.per_user'] = 'limit_usertest_all';
        }
        $cleanup = self::flag($this->cron['test'] ?? null);
        if ($cleanup !== null) {
            $values['test.cleanup'] = $cleanup;
            $sources['test.cleanup'] = 'cron_status.test';
        }

        return $values === [] ? null : new ImportedSettings('tests', 'test_accounts', $values, $sources, guard: 'test.enabled');
    }

    /** The renewal method every panel shares (renewals()): that one offered alone, and automatic renewal's. */
    private function renewal(): ?ImportedSettings
    {
        $method = self::agreed($this->renewals());
        if ($method === null) {
            return null;
        }
        [$name, $carry] = $method;
        $values = [
            'renewal.method_extend' => $name === RenewalMethod::Extend->value,
            'renewal.method_reset_traffic' => $name === RenewalMethod::ResetTraffic->value,
            'renewal.method_reset_time' => $name === RenewalMethod::ResetTime->value,
            'renewal.default_method' => $name,
        ];
        if ($carry !== null) {
            $values['renewal.carry_traffic'] = $carry;
        }

        return new ImportedSettings('renewal', 'renewal', $values, array_fill_keys(array_keys($values), 'Methodextend'));
    }

    /** The clients' naming every panel open to sales shares (names()): its pattern, or the buyer's own name. */
    private function naming(): ?ImportedSettings
    {
        $naming = self::agreed($this->names());
        if ($naming === null) {
            return null;
        }
        $values = $naming === 'custom' ? ['names.custom' => true] : ['names.pattern' => $naming];

        return new ImportedSettings('names', 'client_names', $values, array_fill_keys(array_keys($values), 'MethodUsername'));
    }

    /**
     * The custom service the panels open to sales built for customers (`customvolume`), when they agree on its prices
     * and bounds (customOffers()): a price a GB and a day, and the least and most of each — each within the shop's bounds,
     * the nearest one when past it —, sold on their servers. Prices the shop cannot take, or a least past the most, leave
     * it behind (OUTSIDE). Its switch stays as the shop has it.
     */
    private function custom(): ?ImportedSettings
    {
        $offers = $this->customOffers();
        $offer = self::agreed($offers);
        if ($offer === null) {
            return null;
        }
        [$gb, $day, $leastGb, $mostGb, $leastDays, $mostDays] = $offer;
        $priced = static fn(string $price): bool => Money::compare($price, '1') >= 0 && Money::compare($price, (string) Package::PRICE_MAX) <= 0;
        if (!$priced($gb) || !$priced($day)) {
            $this->outside[] = sprintf(self::CUSTOM_PRICE_OUTSIDE, Money::format($gb), Money::format($day), Money::format(1), Money::format(Package::PRICE_MAX));

            return null;
        }
        $within = static fn(string $amount, int $most): int => max(1, min((int) $amount, $most));
        if ((int) $leastGb > (int) $mostGb || (int) $leastDays > (int) $mostDays) {
            $this->outside[] = sprintf(self::CUSTOM_BOUNDS_OUTSIDE, Persian::number((int) $leastGb), Persian::number((int) $mostGb), Persian::number((int) $leastDays), Persian::number((int) $mostDays));

            return null;
        }
        $values = [
            'custom.traffic_tiers' => [['from' => 1, 'price' => $gb]],
            'custom.traffic_min' => $within($leastGb, Package::MAX_GB),
            'custom.traffic_max' => $within($mostGb, Package::MAX_GB),
            'custom.days_tiers' => [['from' => 1, 'price' => $day]],
            'custom.days_min' => $within($leastDays, Package::MAX_DAYS),
            'custom.days_max' => $within($mostDays, Package::MAX_DAYS),
        ];
        $sources = [
            'custom.traffic_tiers' => 'pricecustomvolume',
            'custom.traffic_min' => 'mainvolume',
            'custom.traffic_max' => 'maxvolume',
            'custom.days_tiers' => 'pricecustomtime',
            'custom.days_min' => 'maintime',
            'custom.days_max' => 'maxtime',
            'custom.servers' => 'customvolume',
        ];

        return new ImportedSettings('custom', 'custom_services', $values, $sources, ['custom.servers' => array_map(strval(...), array_keys($offers))], 'custom.enabled');
    }

    /**
     * The extras: whether they were sold, and what customers paid a GB and a day — the shop keeps one price of each for
     * all its plans, so a kind's comes when every panel that sold it (LinePanels::extraPrice(): its switch on — MirzaBot's
     * shop-wide `statusextra`, `statustimeextra`, their seeds where it kept none; Faoxima's each panel's own `shop_features`
     * first —, the panel open to extras, a price) charged the same and every other panel with a connector here sold it
     * too (LinePanels::extraWays()); panels that disagreed bring none of it, and say so (extraSplits()); a price past the
     * shop's most does not come (OUTSIDE). Sold when any panel sold one; with no panel, as the bot's switches say.
     */
    private function extras(): ?ImportedSettings
    {
        $traffic = $this->config->get(Config::SHOP, 'statusextra');
        $days = $this->config->get(Config::SHOP, 'statustimeextra');
        $known = $this->faoxima
            ? $traffic !== null || $days !== null || array_filter($this->panels, static fn(array $row): bool => array_intersect(['extravolume', 'timeextra'], array_keys(self::json($row['shop_features'] ?? null))) !== []) !== []
            : $this->config->any();
        if (!$known) {
            return null;
        }
        $values = ['extras.enabled' => $this->linePanels()->panels() === [] && ($this->faoxima ? $traffic === 'onextra' || $days === 'ontimeextraa' : ($traffic ?? 'offextra') !== 'offextra' || ($days ?? 'ontimeextraa') !== 'offtimeextraa')];
        $sources = ['extras.enabled' => 'statusextra'];
        foreach (self::EXTRAS as $kind => [$key, $column]) {
            $prices = $this->extraPrices($kind);
            $values['extras.enabled'] = $values['extras.enabled'] || $prices !== [];
            $price = self::agreed($prices);
            if ($price !== null && Money::compare($price, (string) Package::PRICE_MAX) > 0) {
                $this->outside[] = sprintf(self::EXTRA_PRICE_OUTSIDE, self::EXTRA_UNITS[$kind], Money::format($price), Money::format(Package::PRICE_MAX));
            } elseif ($price !== null) {
                $values[$key] = $price;
                $sources[$key] = $column;
            }
        }

        return new ImportedSettings('extras', 'extras', $values, $sources);
    }

    /**
     * What each panel charged customers for a unit of an extra of `$kind` (`traffic`, `time`), whole Toman — '' on one
     * that did not sell it while others did (LinePanels::extraWays()); empty when none sold it.
     *
     * @return array<string, string> By panel
     */
    private function extraPrices(string $kind): array
    {
        return $this->linePanels()->extraWays($kind, $this->config);
    }

    /**
     * The extras whose price the panels that sold them disagreed on, each with its panels' prices.
     *
     * @return list<string>
     */
    private function extraSplits(): array
    {
        $splits = [];
        foreach (array_keys(self::EXTRAS) as $kind) {
            $splits[] = $this->split(sprintf(self::EXTRA_SPLIT, self::EXTRA_UNITS[$kind]), $this->extraPrices($kind), static fn(mixed $price): string => $price === '' ? self::EXTRA_UNSOLD : Money::format(is_scalar($price) ? (string) $price : '0'));
        }

        return array_values(array_filter($splits));
    }

    /** The bot's panels as the import reads them (LinePanels), MirzaBot's or Faoxima's. */
    private function linePanels(): Panels|FaoximaPanels
    {
        return $this->linePanels ??= $this->faoxima ? FaoximaPanels::of($this->staged) : Panels::of($this->staged);
    }

    /**
     * The referral program (`affiliates`): its commission — a percent of a purchase (`affiliatespercentage`), the first
     * one alone or each (`porsant_one_buy`), none on a renewal — while it paid one (`status_commission`), and the gift
     * to the referrer as someone joins (`Discount`, `price_Discount`); either past the shop's bounds does not come
     * (OUTSIDE). The program's switch stays as the shop has it (whether it ran there: referralOff()).
     */
    private function referral(): ?ImportedSettings
    {
        $values = $sources = [];
        $percent = $this->config->int(Config::SETTING, 'affiliatespercentage');
        if ($this->affiliate('status_commission') === 'oncommission' && $percent !== null && $percent > self::RATE_MOST) {
            $this->outside[] = sprintf(self::RATE_OUTSIDE, Persian::number($percent));
        } elseif ($this->affiliate('status_commission') === 'oncommission' && $percent !== null && $percent >= 1) {
            $values += ['referral.rate' => $percent, 'referral.renewal_rate' => 0, 'referral.first_only' => $this->affiliate('porsant_one_buy') === 'on_buy_porsant'];
            $sources += ['referral.rate' => 'affiliatespercentage', 'referral.renewal_rate' => 'affiliatespercentage', 'referral.first_only' => 'porsant_one_buy'];
        }
        $gift = Cell::number($this->affiliates['price_Discount'] ?? null);
        if ($this->affiliate('Discount') === 'onDiscountaffiliates' && $gift !== null && Money::compare($gift, ReferralSettings::START_GIFT_MAX) > 0) {
            $this->outside[] = sprintf(self::GIFT_OUTSIDE, Money::format($gift), Money::format(ReferralSettings::START_GIFT_MAX));
        } elseif ($this->affiliate('Discount') === 'onDiscountaffiliates' && $gift !== null && Money::isPositive($gift)) {
            $values += ['referral.start_referrer' => $gift, 'referral.start_when' => StartGiftTrigger::Join->value];
            $sources += ['referral.start_referrer' => 'price_Discount', 'referral.start_when' => 'Discount'];
        }

        return $values === [] ? null : new ImportedSettings('referral', 'referral', $values, $sources, guard: 'referral.enabled');
    }

    /**
     * The nightly draw's prizes (`Lottery_prize`: the first three by points each won their own, in the wallet): as many
     * winners as were given one, each the first's prize — the shop gives every winner the same —, agents left out unless
     * the bot let them in (`Lotteryagent`); a prize past the shop's bounds leaves the draw behind (OUTSIDE), never under
     * the shop's own prize. The draw's switch stays as the shop has it.
     */
    private function lottery(): ?ImportedSettings
    {
        $won = $this->prizes();
        if ($won === []) {
            return null;
        }
        if (Money::compare($won[0], (string) Reward::WALLET_MIN) < 0 || Money::compare($won[0], LotterySettings::WALLET_MAX) > 0) {
            $this->outside[] = sprintf(self::PRIZE_OUTSIDE, Money::format($won[0]), Money::format(Reward::WALLET_MIN), Money::format(LotterySettings::WALLET_MAX));

            return null;
        }
        $values = ['lottery.prize' => RewardKind::Wallet->value, 'lottery.wallet' => $won[0], 'lottery.winners' => count($won), 'lottery.exclude_agents' => !$this->config->is(Config::SETTING, 'Lotteryagent', '1')];

        return new ImportedSettings('lottery', 'lottery', $values, ['lottery.prize' => 'Lottery_prize', 'lottery.wallet' => 'Lottery_prize', 'lottery.winners' => 'Lottery_prize', 'lottery.exclude_agents' => 'Lotteryagent'], guard: 'lottery.enabled');
    }

    /** The support account customers were sent to (`id_support`) while the bot showed it them (`statussupportpv`). */
    private function support(): ?ImportedSettings
    {
        $id = preg_replace('~^(?:https?://)?(?:www\.)?(?:t|telegram)\.me/~i', '', (string) $this->config->get(Config::SETTING, 'id_support'));
        $id = ltrim((string) $id, '@');
        if (!$this->config->is(Config::SETTING, 'statussupportpv', 'onpvsupport') || preg_match('/^[A-Za-z][A-Za-z0-9_]{3,31}$/', $id) !== 1) {
            return null;
        }

        return new ImportedSettings('support', 'general', ['bot.support_contact' => '@' . $id], ['bot.support_contact' => 'id_support']);
    }

    /**
     * The phone rule as the bot asked it (`get_number`; Faoxima's `iran_number` asks too), at a purchase, a free test and a
     * top-up: ready at the moments here closest — a purchase, a free test, a card-to-card payment —, Iranian numbers alone
     * when the bot took no other (`iran_number`). Its switch stays as the shop has it.
     */
    private function phone(): ?ImportedSettings
    {
        $iran = $this->config->is(Config::SETTING, 'iran_number', 'onAuthenticationiran');
        if (!$this->config->is(Config::SETTING, 'get_number', 'onAuthenticationphone') && !($this->faoxima && $iran)) {
            return null;
        }
        $values = ['bot.phone_scope' => BotSettings::PHONE_MOMENTS, 'bot.phone_on_purchase' => true, 'bot.phone_on_renewal' => false, 'bot.phone_on_test' => true, 'bot.phone_on_card' => true, 'bot.phone_iran_only' => $iran];
        $sources = array_fill_keys(array_keys($values), 'get_number');
        $sources['bot.phone_iran_only'] = 'iran_number';

        return new ImportedSettings('phone', 'general', $values, $sources, guard: 'bot.phone_required');
    }

    /** Whether the report group heard of each newcomer (`statusnewuser`): the topic «کاربران جدید». */
    private function reports(): ?ImportedSettings
    {
        $newcomers = $this->config->get(Config::SETTING, 'statusnewuser');
        if (!in_array($newcomers, ['onnewuser', 'offnewuser'], true)) {
            return null;
        }

        return new ImportedSettings('reports', 'reports', ['reports.topic.users' => $newcomers === 'onnewuser'], ['reports.topic.users' => 'statusnewuser']);
    }

    /**
     * Each panel's renewal (RENEWALS) — blank, the bot's default (MirzaBot's and Faoxima's alike: «ریست حجم و زمان»);
     * one MirzaBot does not know falls back to its default too, while Faoxima renews nothing by it (null).
     *
     * @return array<string, array{string, ?bool}|null> By panel
     */
    private function renewals(): array
    {
        $renewals = self::plainKeys(self::RENEWALS);
        $methods = [];
        foreach ($this->panels as $name => $row) {
            $method = self::plain((string) Cell::text($row['Methodextend'] ?? null));
            $methods[(string) $name] = $renewals[$method === '' ? self::plain('resetVolumeTime') : $method] ?? ($this->faoxima ? null : $renewals[self::plain('resetVolumeTime')]);
        }

        return $methods;
    }

    /**
     * Each panel open to sales's naming (NAMES): the pattern with its separator — MirzaBot's `_`, Faoxima's `-` — and the
     * panel's text — MirzaBot's as kept («none» when there is none), Faoxima's with its `_` as `-` (`u` and the customer's
     * id when there is none) —, `custom`, or null for none here.
     *
     * @return array<string, string|null> By panel
     */
    private function names(): array
    {
        $methods = self::plainKeys($this->faoxima ? self::FAOXIMA_NAMES + self::NAMES : self::NAMES);
        $separator = $this->faoxima ? '-' : '_';
        $names = [];
        foreach ($this->open() as $name => $row) {
            $method = self::plain((string) Cell::text($row['MethodUsername'] ?? null));
            $template = array_key_exists($method, $methods) ? $methods[$method] : self::NAME_FALLBACK;
            $text = Cell::text($row['namecustom'] ?? null);
            $text = $this->faoxima ? ($text === null ? 'u{tg_id}' : str_replace('_', '-', $text)) : ($text ?? 'none');
            $names[(string) $name] = $template === null || $template === 'custom' ? $template : strtr($template, ['{sep}' => $separator, '{text}' => $text]);
        }

        return $names;
    }

    /**
     * The custom service of each panel open to sales that built one for customers: its price a GB and a day, and the least
     * and most GB and days — null when one is unreadable, or when Faoxima priced it by the duration's tariff or by an
     * exchange rate, which no price here follows.
     *
     * @return array<string, array{string, string, string, string, string, string}|null> By panel
     */
    private function customOffers(): array
    {
        $offers = [];
        foreach ($this->open() as $name => $row) {
            if (self::audience($row['customvolume'] ?? null) !== '1') {
                continue;
            }
            $offer = array_map(static fn(string $column): ?string => Cell::number(self::audience($row[$column] ?? null)), ['pricecustomvolume', 'pricecustomtime', 'mainvolume', 'maxvolume', 'maintime', 'maxtime']);
            $floating = $this->faoxima && (self::switchedOn(self::json($row['custom_duration_pricing'] ?? null)[self::CUSTOMERS]['enabled'] ?? null) || self::switchedOn(self::json($row['fx_pricing_config'] ?? null)['enabled'] ?? null));
            $offers[(string) $name] = in_array(null, $offer, true) || $floating ? null : [(string) $offer[0], (string) $offer[1], (string) $offer[2], (string) $offer[3], (string) $offer[4], (string) $offer[5]];
        }

        return $offers;
    }

    /**
     * The panels open to new sales (MirzaBot's `status` «active» or blank; Faoxima's anything but «disable»).
     *
     * @return array<string, array<string, ?string>>
     */
    private function open(): array
    {
        return array_filter($this->panels, function (array $row): bool {
            $status = strtolower(trim((string) ($row['status'] ?? '')));

            return $this->faoxima ? $status !== 'disable' : ($status === '' || $status === 'active');
        });
    }

    /**
     * The draw's prizes the bot gave, in rank order, each above zero.
     *
     * @return list<string>
     */
    private function prizes(): array
    {
        $prizes = [];
        foreach ($this->config->json(Config::SETTING, 'Lottery_prize') ?? [] as $prize) {
            $amount = is_scalar($prize) ? Cell::number((string) $prize) : null;
            if ($amount !== null && Money::isPositive($amount)) {
                $prizes[] = $amount;
            }
        }

        return array_slice($prizes, 0, 3);
    }

    /** The traffic left, GB, when the bot reminded (`volumewarn`); 0 for never. */
    private function volumeWarn(): float
    {
        return (float) (Cell::number($this->config->get(Config::SETTING, 'volumewarn')) ?? 0);
    }

    /** Whether the bot reminded of traffic running low (`cron_status.volume`, at so many GB left). */
    private function trafficReminded(): bool
    {
        return self::flag($this->cron['volume'] ?? null) === true && $this->volumeWarn() > 0;
    }

    /**
     * How many free tests a new customer had (`limit_usertest_all`) — Faoxima's only while a panel gave tests on the old
     * terms that count against it (Faoxima\Panels::testsOnShopQuota(); others hold to each panel's own quota) —; null for
     * none.
     */
    private function allowance(): ?int
    {
        if ($this->faoxima && !FaoximaPanels::of($this->staged)->testsOnShopQuota()) {
            return null;
        }

        return $this->config->int(Config::SETTING, 'limit_usertest_all');
    }

    /**
     * Whether the referral program was switched off there: its switch (`affiliatesstatus`, Faoxima's and an older
     * MirzaBot's), or — MirzaBot since it dropped the switch for its keyboard's button — no «text_affiliates» button on
     * its main keyboard (`keyboardmain`). Neither kept: not known, so not said.
     */
    private function referralOff(): bool
    {
        if ($this->config->get(Config::SETTING, 'affiliatesstatus') !== null) {
            return $this->config->is(Config::SETTING, 'affiliatesstatus', 'offaffiliates');
        }
        $keyboard = $this->faoxima ? null : ($this->config->json(Config::SETTING, 'keyboardmain')['keyboard'] ?? null);
        if (!is_array($keyboard)) {
            return false;
        }
        foreach ($keyboard as $row) {
            foreach (is_array($row) ? $row : [] as $button) {
                if (is_array($button) && ($button['text'] ?? null) === 'text_affiliates') {
                    return false;
                }
            }
        }

        return true;
    }

    /** A column of the referral program's row, trimmed. */
    private function affiliate(string $column): string
    {
        return trim((string) ($this->affiliates[$column] ?? ''));
    }

    /** Whether Faoxima limited who earns from a referral: a verified number, an account's age, a daily or monthly cap. */
    private function referralLimits(): bool
    {
        return $this->affiliate('require_phone_verified') === 'on_require_phone'
            || Cell::whole($this->affiliates['min_account_age_hours'] ?? null) > 0
            || Cell::whole($this->affiliates['daily_referral_cap'] ?? null) > 0
            || Cell::whole($this->affiliates['monthly_referral_cap'] ?? null) > 0;
    }

    private function testsItem(int $tests): string
    {
        $was = (int) $this->allowance();

        return sprintf(self::TESTS, Persian::number($tests), $was > $tests ? sprintf(self::CAPPED, Persian::number($was) . ' تست') : '');
    }

    private function cleanupItem(int $hours): string
    {
        $days = intdiv($hours, 24);
        $was = (int) $this->config->int(Config::SETTING, 'removedayc');

        return sprintf(self::CLEANUP, Persian::number($days), $was > $days ? sprintf(self::CAPPED, Persian::number($was) . ' روز') : '');
    }

    private function customItem(ImportedSettings $record): string
    {
        $tier = static fn(string $key): string => Money::format((string) (self::tierPrice($record->values[$key] ?? null) ?? '0'));
        $number = static fn(string $key): string => Persian::number((int) ($record->values[$key] ?? 0));
        $offer = self::agreed($this->customOffers());
        $capped = $offer !== null && array_map(intval(...), array_slice($offer, 2)) !== array_map(static fn(string $key): int => (int) ($record->values[$key] ?? 0), ['custom.traffic_min', 'custom.traffic_max', 'custom.days_min', 'custom.days_max']);

        return sprintf(self::CUSTOM, $tier('custom.traffic_tiers'), $tier('custom.days_tiers'), $number('custom.traffic_min'), $number('custom.traffic_max'), $number('custom.days_min'), $number('custom.days_max'), Notes::names($record->servers['custom.servers'] ?? []), $capped ? self::CUSTOM_CAPPED : '');
    }

    private function referralItem(ImportedSettings $record): string
    {
        $parts = [];
        if (isset($record->values['referral.rate'])) {
            $parts[] = sprintf(self::COMMISSION, Persian::number((int) $record->values['referral.rate'])) . ($record->values['referral.first_only'] === true ? self::FIRST_ONLY : '');
        }
        if (isset($record->values['referral.start_referrer'])) {
            $parts[] = sprintf(self::JOIN_GIFT, Money::format((string) $record->values['referral.start_referrer']));
            // A commission past the shop's bounds is said apart (OUTSIDE): it was not off.
            if (!isset($record->values['referral.rate']) && !($this->affiliate('status_commission') === 'oncommission' && ($this->config->int(Config::SETTING, 'affiliatespercentage') ?? 0) > self::RATE_MOST)) {
                $parts[] = self::NO_COMMISSION;
            }
        }

        return sprintf(self::REFERRAL, implode(' و ', $parts), $this->referralOff() ? self::REFERRAL_WAS_OFF : '');
    }

    private function lotteryItem(ImportedSettings $record): string
    {
        $prizes = $this->prizes();
        $agents = $record->values['lottery.exclude_agents'] === true ? self::NO_AGENTS : '';
        $several = count(array_unique($prizes)) > 1 ? sprintf(self::PRIZES, implode(' و ', array_map(Money::format(...), $prizes))) : '';

        return sprintf(self::LOTTERY, Persian::number(count($prizes)), Money::format((string) $record->values['lottery.wallet']), $agents, Persian::number(count($prizes)), $several);
    }

    /**
     * The panels' disagreement on what the shop keeps one of, each way with the panels it was theirs on; null when they
     * agreed.
     *
     * @param array<string, mixed> $ways By panel
     * @param \Closure(mixed): string $label
     */
    private function split(string $words, array $ways, \Closure $label): ?string
    {
        $grouped = [];
        foreach ($ways as $panel => $way) {
            $grouped[(string) json_encode($way)][] = (string) $panel;
        }
        if (count($grouped) < 2) {
            return null;
        }
        $parts = [];
        foreach ($grouped as $way => $panels) {
            $parts[] = Notes::names($panels) . ': ' . $label(json_decode($way, true));
        }

        return sprintf($words, implode('؛ ', $parts));
    }

    /** The custom service when the panels selling it disagreed, or priced it some way the shop's cannot follow. */
    private function customSplit(): ?string
    {
        $offers = $this->customOffers();
        if ($offers === [] || self::agreed($offers) !== null) {
            return null;
        }

        return sprintf(self::CUSTOM_SPLIT, Notes::names(array_map(strval(...), array_keys($offers))));
    }

    /** The lucky wheel's prize, which the shop's wheel keeps as a prize of its own (its prizes are the owner's to make). */
    private function wheel(): ?string
    {
        $prize = Cell::number($this->config->get(Config::SETTING, self::WHEEL_PRIZE));
        if ($prize === null || !Money::isPositive($prize) || $this->config->is(Config::SETTING, self::WHEEL_SWITCH, '0')) {
            return null;
        }
        $extra = ($this->config->is(Config::SETTING, 'statusfirstwheel', '1') ? self::WHEEL_NEWCOMERS : '')
            . (!$this->config->is(Config::SETTING, 'wheelagent', '1') ? self::NO_AGENTS : '');

        return sprintf(self::WHEEL, Money::format($prize), $this->config->is(Config::SETTING, 'Dice', '1') ? self::WHEEL_DICE : self::WHEEL_SLOT, $extra);
    }

    /** A renewal way in the owner's words. */
    private static function renewalLabel(mixed $way): string
    {
        if (!is_array($way) || !is_string($way[0] ?? null)) {
            return 'نامعلوم';
        }
        $label = RenewalMethod::tryFrom($way[0])?->label() ?? 'نامعلوم';

        return $label . (($way[1] ?? null) === true ? ' با انتقال حجم باقی‌مانده' : '');
    }

    /** A naming in the owner's words: its pattern, set apart. */
    private static function nameLabel(mixed $naming): string
    {
        return match (true) {
            $naming === 'custom' => self::NAME_TYPED,
            is_string($naming) => "\u{2068}{$naming}\u{2069}",
            default => self::NAME_NONE,
        };
    }

    /**
     * The one way every panel shares; null when they differ, none of them has one, or there are no panels.
     *
     * @template T
     * @param array<string, T|null> $ways
     * @return T|null
     */
    private static function agreed(array $ways): mixed
    {
        $distinct = array_unique(array_map(static fn(mixed $way): string => (string) json_encode($way), $ways));

        return count($distinct) === 1 ? reset($ways) : null;
    }

    /**
     * A switch as the bots keep one in JSON: true, 1 or "1" ("true", "on", "yes"), and their opposites; null for
     * anything else.
     */
    private static function flag(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $value = is_scalar($value) ? strtolower(trim((string) $value)) : null;

        return match (true) {
            in_array($value, ['1', 'true', 'on', 'yes'], true) => true,
            in_array($value, ['0', 'false', 'off', 'no', ''], true) => false,
            default => null,
        };
    }

    /** Whether a JSON switch is on (flag()); anything unreadable is off. */
    private static function switchedOn(mixed $value): bool
    {
        return self::flag($value) === true;
    }

    /** The customers' value (`f`) of a panel's per-audience JSON, as text; null for none. */
    private static function audience(?string $value): ?string
    {
        $value = self::json($value)[self::CUSTOMERS] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * A column kept as a JSON object, decoded; empty for anything else.
     *
     * @return array<array-key, mixed>
     */
    private static function json(?string $value): array
    {
        $decoded = json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** A one-tier price list's price. */
    private static function tierPrice(mixed $tiers): ?string
    {
        $price = is_array($tiers) && is_array($tiers[0] ?? null) ? ($tiers[0]['price'] ?? null) : null;

        return is_scalar($price) ? (string) $price : null;
    }

    /** A label as compared: the zero-width non-joiner and spaces dropped, Arabic yeh and kaf as Persian. */
    private static function plain(string $label): string
    {
        return str_replace(["\u{200C}", ' ', 'ي', 'ك'], ['', '', 'ی', 'ک'], $label);
    }

    /**
     * A map by its labels as compared (plain()).
     *
     * @template T
     * @param array<string, T> $map
     * @return array<string, T>
     */
    private static function plainKeys(array $map): array
    {
        $plain = [];
        foreach ($map as $label => $value) {
            $plain[self::plain((string) $label)] = $value;
        }

        return $plain;
    }
}

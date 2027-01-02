<?php

declare(strict_types=1);

namespace App\Modules\Settings\Services;

use App\Core\Forms\Fields\Number;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\FieldSpec;
use App\Core\Scheduling\HeldTime;
use App\Core\Scheduling\Intervals;
use App\Core\Scheduling\Scheduler;
use App\Modules\Bots\Models\Bot;
use App\Support\Input;

/**
 * «زمان‌بندی کارها», the owner's — one for the whole installation, kept with the main shop, since one scheduler runs
 * every shop's work: how often each scheduled task runs and the time of day its runs are counted from (Intervals —
 * bootstrap/schedule.php's minutes and starts the defaults), and the times the tasks decide by: when an unpaid order is
 * dropped, how the online gateways are asked about a payment, and how long the notices, the tickets' pictures and the
 * report group's messages are kept. Each has its default, the value the shop ran with before it was a setting. What
 * keeps the shop safe stays fixed: how long an update is remembered so one Telegram sends again runs once, how long a
 * checkout's request key answers again, when a delivery left half-way counts as stuck, and how long a test account's
 * claim may wait.
 */
final class ScheduleSettings implements Intervals
{
    /** The longest a task may wait between two runs: a week, in minutes. */
    public const EVERY_MAX = 7 * 24 * 60;

    /** What a task's start is: the hint beside its field. */
    public const START_HINT = 'به وقت فروشگاه. اجراها از این ساعت شمرده می‌شوند: هر روز یک بار در همین ساعت، و بعد هر بار به اندازه فاصله اجرا؛ مثلا هر ۱۰ دقیقه از ۰۰:۰۳ یعنی ۰۰:۰۳، ۰۰:۱۳، ۰۰:۲۳ و همین‌طور تا آخر. اگر یک اجرا کمی دیر شود، ساعت اجراهای بعدی عوض نمی‌شود. اگر ساعتی را بگذارید که امروز گذشته و کار از آن ساعت به بعد اجرا نشده، در نوبت بعدی یک بار اجرا می‌شود. فاصله بیشتر از یک روز، از شنبه شمرده می‌شود. برای کاری که هر دقیقه اجرا می‌شود، ساعت شروع اثری ندارد.';

    /** The times' defaults: what the shop ran with before they were settings. */
    public const ORDER_MINUTES = 48 * 60;
    public const CHECK_MINUTES = 3;
    public const LATE_HOURS = 2;
    public const LATE_CHECK_MINUTES = 15;
    public const REVIEW_HOURS = 48;
    public const NOTICE_DAYS = 180;
    public const PICTURE_DAYS = 30;
    public const REPORT_DAYS = 7;
    public const REPORT_WAIT_HOURS = 24;

    /**
     * Where «مهلت سفارش پرداخت‌نشده» was kept, in hours (1 to 720), before 0.11.1 kept it in minutes: its hours times 60
     * while no minutes are kept (48 hours reads as 2880 minutes — a shop that set it then, a backup restored from then),
     * forgotten at the next save of the schedule.
     */
    public const ORDER_HOURS_KEY = 'schedule.expire_orders_hours';

    /** What each scheduled task is called and does, by its key (Scheduler::key()), as the owner reads it. */
    public const TASKS = [
        'auto_approve_receipts' => ['تایید خودکار رسیدها', 'رسید کارت به کارتی که تا پایان مهلت بررسی‌اش کسی آن را بررسی نکرده، خودکار تایید می‌شود.'],
        'online_payments' => ['بررسی پرداخت‌های آنلاین', 'وضعیت پرداخت‌های آنلاینی که هنوز تایید نشده‌اند از درگاه پرسیده می‌شود، تا اگر خبر پرداختی به فروشگاه نرسیده باشد جا نماند.'],
        'resume_deliveries' => ['ادامه تحویل‌های نیمه‌کاره', 'سفارش پرداخت‌شده‌ای که تحویلش با قطع شدن برنامه نیمه‌کاره مانده، دوباره تحویل داده می‌شود.'],
        'give_gifts' => ['دادن هدیه‌های جامانده', 'هدیه همراه خریدی که با تحویل سفارش داده نشده (مثلا سروری برای سرویس رایگان در دسترس نبوده)، دوباره امتحان می‌شود؛ هر بار با فاصله بیشتر. هدیه‌ای که تا سه روز داده نشود کنار گذاشته می‌شود و خبرش به گروه گزارش‌ها می‌رود.'],
        'expire_orders' => ['کنار گذاشتن سفارش‌های رهاشده', 'سفارش پرداخت‌نشده‌ای که مدتی دست‌نخورده مانده کنار گذاشته می‌شود؛ سفارشی که کد تخفیف یا هدیه‌ای با ظرفیت محدود دارد، زودتر: وقتی مهلت نگه داشتن آن تمام شود.'],
        'send_broadcasts' => ['ارسال پیام‌های همگانی', 'پیام همگانی دسته‌دسته فرستاده می‌شود؛ در هر اجرا، به یک دسته از گیرنده‌ها.'],
        'auto_renew' => ['تمدید خودکار', 'سرویس‌هایی که تمدید خودکارشان روشن است و به موعدشان نزدیک شده‌اند، از کیف پول تمدید می‌شوند.'],
        'next_period' => ['شروع دوره تمدیدشده', 'وقتی دوره پرداخت‌شده سرویس تمام شود، دوره تمدیدشده بعدی روی پنل شروع می‌شود.'],
        'server_freezes' => ['توقف سرویس‌های سرور', 'سرویس‌های سروری که «توقف سرویس‌ها» برایش زده شده روی پنل خاموش می‌شوند و وقتی سرور دوباره راه بیفتد روشن؛ پنلی که جواب نمی‌دهد دوباره امتحان می‌شود، و بعد به مشتری‌ها خبر داده می‌شود.'],
        'grants' => ['افزودن زمان و حجم و هدیه همگانی', 'اگر صفحه «افزودن زمان و حجم» یا «هدیه همگانی» وسط کار بسته شود، کار از همین‌جا دسته‌دسته ادامه پیدا می‌کند.'],
        'migrations' => ['انتقال سرویس‌ها', 'اگر صفحه انتقال سرویس‌ها به سرور دیگر وسط کار بسته شود، انتقال از همین‌جا دسته‌دسته ادامه پیدا می‌کند.'],
        'meter_usage' => ['خواندن مصرف و برداشت از کیف پول', 'مصرف سرویس‌های «پرداخت به ازای مصرف» از پنل‌ها خوانده و هزینه‌اش از کیف پول مشتری برداشته می‌شود؛ وقتی موجودی تمام شود سرویس روی پنل خاموش می‌شود و بعد از شارژ کیف پول دوباره روشن.'],
        'sync_subscriptions' => ['همگام‌سازی سرویس‌ها', 'مصرف، پایان و لینک همه سرویس‌های فعال از پنل‌ها خوانده می‌شود؛ برای هر سرور یک درخواست.'],
        'send_reminders' => ['یادآوری‌ها', 'به سرویس‌هایی که به پایان نزدیک شده‌اند یا حجمشان کم مانده یادآوری فرستاده می‌شود.'],
        'cleanup_services' => ['حذف سرویس‌های تمام‌شده', 'سرویس‌های تمام‌شده و اکانت‌های تست، طبق قوانین هر فروشگاه، از پنل‌ها حذف می‌شوند.'],
        'rollup_usage' => ['جمع‌بندی ماهانه مصرف', 'بعد از تمام شدن هر ماه، هزینه‌های مصرف هر مشتری «پرداخت به ازای مصرف» در آن ماه یک سفارش می‌شود (ماهی که جا مانده، در اجرای بعدی)؛ و سرویسی که به‌خاطر کمبود موجودی بیشتر از مهلت «حذف سرویس خاموش‌شده» خاموش مانده، حذف می‌شود.'],
        'agency_standing' => ['شرایط نمایندگی', 'پایان نمایندگی و حداقل خرید ماهانه نماینده‌ها بررسی می‌شود: هشدار پیش از موعد، و توقف فروش وقتی شرط برقرار نیست.'],
        'prune_updates' => ['پاک‌سازی سابقه پیام‌های ربات', 'سابقه پیام‌هایی که ربات گرفته، وقتی دیگر ممکن نیست تلگرام دوباره بفرستدشان، پاک می‌شود.'],
        'prune_accounts' => ['پاک‌سازی حساب‌های وب‌سایت', 'ورودهای تمام‌شده وب‌سایت، کدهای ورود منقضی و اعلان‌های قدیمی پاک می‌شوند.'],
        'prune_tickets' => ['پاک‌سازی تیکت‌ها', 'تصویرهای تیکت‌های بسته‌شده و گزارش‌های قدیمی تیکت‌ها در گروه گزارش‌ها پاک می‌شوند.'],
        'nightly_draw' => ['قرعه‌کشی شبانه', 'بعد از رسیدن ساعت قرعه‌کشی، قرعه‌کشی همان روز یک بار انجام می‌شود. ساعتش همان «ساعت قرعه‌کشی» است؛ اینجا فقط تعیین می‌کنید هر چند وقت یک بار بررسی شود که وقتش رسیده است یا نه. قرعه‌کشی در اولین بررسی از آن ساعت به بعد انجام می‌شود و اگر اجرای کارها مدتی متوقف بوده باشد، تا پایان همان روز فرصت دارد. اگر ساعتش نزدیک نیمه‌شب باشد و بررسی به روز بعد بیفتد، تا یک ساعت بعد از ساعت قرعه‌کشی (یا به اندازه فاصله اجرا، اگر بیشتر است) هنوز انجام می‌شود؛ دیرتر از آن، قرعه‌کشی آن روز انجام نمی‌شود.'],
        'send_backups' => ['ارسال پشتیبان به گروه', 'فایل پشتیبان به تاپیک «پشتیبان‌گیری» گروه گزارش‌های هر فروشگاه فرستاده می‌شود: گروه فروشگاه اصلی پشتیبان کل نصب را می‌گیرد، گروه هر نماینده پشتیبان فروشگاه خودش را.'],
        'prune_imports' => ['پاک‌سازی انتقال‌ها', 'انتقالی که یک هفته باز و دست‌نخورده مانده لغو می‌شود، و داده‌هایی که از ربات قبلی برای انتقال خوانده شده و فایل پشتیبانش، بعد از پایان انتقال پاک می‌شوند.'],
        'daily_report' => ['گزارش روزانه', 'بعد از رسیدن «ساعت گزارش روزانه» هر فروشگاه، آمار روزی که گذشت یک بار به تاپیک «گزارش روزانه» گروه گزارش‌هایش فرستاده می‌شود. اینجا فقط تعیین می‌کنید هر چند وقت یک بار بررسی شود که وقتش رسیده است یا نه. گزارش در اولین بررسی از آن ساعت به بعد فرستاده می‌شود و اگر اجرای کارها مدتی متوقف بوده باشد، تا پایان همان روز فرصت دارد. اگر ساعتش نزدیک نیمه‌شب باشد و بررسی به روز بعد بیفتد، تا یک ساعت بعد از ساعت گزارش (یا به اندازه فاصله اجرا، اگر بیشتر است) هنوز فرستاده می‌شود؛ دیرتر از آن، گزارش آن روز فرستاده نمی‌شود.'],
        'check_releases' => ['بررسی نسخه تازه', 'آخرین نسخه AmoBot از GitHub خوانده می‌شود تا داشبورد بگوید نسخه تازه‌ای آمده است.'],
        'update_rates' => ['به‌روزرسانی نرخ ارز', 'نرخ ارزهایی که در «نرخ ارز» روشن کرده‌اید از منبع‌هایشان خوانده می‌شود؛ هر منبع یک بار در هر اجرا. تا ارزی روشن نباشد، کاری نمی‌کند.'],
        'send_reports' => ['ارسال گزارش‌ها', 'گزارش‌هایی که در صف مانده‌اند، با سرعتی که تلگرام می‌پذیرد، به گروه گزارش‌ها فرستاده می‌شوند.'],
    ];

    private readonly Number $orderMinutes;
    private readonly Number $checkMinutes;
    private readonly Number $lateHours;
    private readonly Number $lateCheckMinutes;
    private readonly Number $reviewHours;
    private readonly Number $noticeDays;
    private readonly Number $pictureDays;
    private readonly Number $reportDays;
    private readonly Number $reportWaitHours;

    public function __construct(
        private readonly Settings $settings,
        /** The time an update held the shop is no part of the hours an online payment is asked about */
        private readonly HeldTime $held,
    ) {
        // Its name is not `expire_orders_minutes`: that is the task's interval (intervalField()).
        $this->orderMinutes = self::number('expire_orders_after_minutes', self::ORDER_MINUTES, 'مهلت سفارش پرداخت‌نشده', 10, 30 * 24 * 60, 'دقیقه', 'سفارش پرداخت‌نشده‌ای که این مدت دست‌نخورده بماند کنار گذاشته می‌شود. سفارشی که پولش در دست پشتیبانی است، یا درگاه پولی از پرداختش گرفته ولی هنوز تسویه نکرده، هیچ‌وقت کنار گذاشته نمی‌شود. سفارشی هم که صفحه پرداخت آنلاینش باز است، یا وضعیتش پس از بسته شدن صفحه هنوز از درگاه پرسیده می‌شود («پرسیدن پس از بسته شدن صفحه»)، تا پایان پرسیدن می‌ماند. سفارش‌ها در هر اجرای «کنار گذاشتن سفارش‌های رهاشده» بررسی می‌شوند (به‌طور پیش‌فرض هر ۱۰ دقیقه)، پس ممکن است سفارشی تا همین اندازه دیرتر کنار گذاشته شود. ۱٬۴۴۰ دقیقه یک روز است.');
        $this->checkMinutes = self::number('online_payments_check_minutes', self::CHECK_MINUTES, 'فاصله پرسیدن، صفحه پرداخت باز', 1, 60, 'دقیقه', 'تا وقتی صفحه پرداخت باز است، وضعیت پرداخت با این فاصله از درگاه پرسیده می‌شود. از درگاهی که پول تاییدنشده را پس از چند دقیقه به پرداخت‌کننده برمی‌گرداند (نکست‌پی، پی‌پینگ، وندار، پی‌استار)، بعد از بسته شدن صفحه هم تا پایان همان مهلت با همین فاصله پرسیده می‌شود.');
        $this->lateHours = self::number('online_payments_late_hours', self::LATE_HOURS, 'پرسیدن پس از بسته شدن صفحه', 0, 72, 'ساعت', 'تا این مدت پس از بسته شدن صفحه پرداخت، وضعیت پرداخت هنوز از درگاه پرسیده می‌شود؛ ممکن است پول دیرتر به درگاه برسد.');
        $this->lateCheckMinutes = self::number('online_payments_late_check_minutes', self::LATE_CHECK_MINUTES, 'فاصله پرسیدن، صفحه بسته', 1, 24 * 60, 'دقیقه', 'پس از بسته شدن صفحه پرداخت (و پایان مهلت تایید درگاهی که پول تاییدنشده را برمی‌گرداند)، وضعیت پرداخت با این فاصله از درگاه پرسیده می‌شود.');
        $this->reviewHours = self::number('online_payments_review_hours', self::REVIEW_HOURS, 'مهلت پول تسویه‌نشده', 1, 30 * 24, 'ساعت', 'اگر درگاه پولی از پرداخت گرفته ولی هنوز تسویه نکرده باشد، وضعیتش تا این مدت پس از بسته شدن صفحه پرسیده می‌شود و بعد بررسی‌اش به پشتیبانی سپرده می‌شود.', atLeast: $this->lateHours);
        $this->noticeDays = self::number('notices_keep_days', self::NOTICE_DAYS, 'نگه‌داری اعلان‌های وب‌سایت', 1, 3650, 'روز', 'اعلان‌های مشتری در وب‌سایت تا این مدت می‌مانند و بعد پاک می‌شوند.');
        $this->pictureDays = self::number('ticket_pictures_keep_days', self::PICTURE_DAYS, 'نگه‌داری تصویرهای تیکت بسته', 1, 3650, 'روز', 'تصویرهایی که در تیکت‌ها بارگذاری شده، تا این مدت پس از بسته شدن تیکت نگه داشته می‌شوند.');
        $this->reportDays = self::number('reports_keep_days', self::REPORT_DAYS, 'نگه‌داری گزارش‌های فرستاده‌شده', 1, 365, 'روز', 'گزارش‌های گروه تا این مدت نگه داشته می‌شوند تا پاسخ به آن‌ها شناخته شود؛ گزارش‌های تیکت باز همیشه می‌مانند.');
        $this->reportWaitHours = self::number('reports_wait_hours', self::REPORT_WAIT_HOURS, 'مهلت ارسال گزارش', 1, 7 * 24, 'ساعت', 'گزارشی که این مدت در صف مانده و فرستاده نشده، کنار گذاشته می‌شود.');
    }

    /** The task's interval as the owner set it, minutes; `$default` while they set none (or set what no field takes). */
    public function minutes(string $key, int $default): int
    {
        $minutes = Input::integerOf($this->settings->get(self::intervalKey($key), null, Bot::MAIN));

        return $minutes !== null && $minutes >= 1 && $minutes <= self::EVERY_MAX ? $minutes : $default;
    }

    /**
     * The minute of the shop's day the task's runs are counted from, as the owner set it; `$default` while they set none
     * (or set what is no time of day).
     */
    public function start(string $key, int $default): int
    {
        $kept = $this->settings->get(self::startKey($key), null, Bot::MAIN);

        return (is_string($kept) ? Scheduler::minuteOf(Scheduler::typedClock($kept)) : null) ?? $default;
    }

    /**
     * The field a task's start is set by, "HH:MM" on the shop's clock (Scheduler::CLOCK_PATTERN), its default
     * `$default` (the schedule's). What is typed is read first (Scheduler::typedClock()): Persian digits («۰۰:۰۳» is 00:03), one
     * digit for the hour or the minute ("3:5" is 03:05, "0:03" 00:03), a bare hour ("3" is 03:00), «٫», ".", "：", ","
     * or «،» for the colon, any space left out; then "24:00", "3:60", "9:30am" or anything else that is no time of day
     * is refused in the field's words (`mismatch`) — only past sixteen characters for its length.
     */
    public function startField(string $key, int $default): Text
    {
        return new Text(
            $key . '_start',
            self::startKey($key),
            Scheduler::clock($default),
            'ساعت شروع «' . (self::TASKS[$key][0] ?? $key) . '»',
            // Room for what does not read as a time ("9:30am", "09:300"): the pattern's words refuse it, not a length's.
            16,
            required: true,
            pattern: Scheduler::CLOCK_PATTERN,
            mismatch: 'ساعت شروع را به شکل ۰۰:۰۳ بنویسید، از ۰۰:۰۰ تا ۲۳:۵۹.',
            normalize: Scheduler::typedClock(...),
            spec: new FieldSpec('ساعت شروع', hint: self::START_HINT),
        );
    }

    /** The field a task's interval is set by, its default `$default` minutes (the schedule's). */
    public function intervalField(string $key, int $default): Number
    {
        return new Number($key . '_minutes', self::intervalKey($key), $default, label: 'فاصله اجرای «' . (self::TASKS[$key][0] ?? $key) . '»', min: 1, max: self::EVERY_MAX, unit: 'دقیقه', spec: new FieldSpec('فاصله اجرا'));
    }

    /**
     * The fields a task decides by, beside its interval, by its key: none for most.
     *
     * @return list<Number>
     */
    public function timingFields(string $key): array
    {
        return match ($key) {
            'expire_orders' => [$this->orderMinutes],
            'online_payments' => [$this->checkMinutes, $this->lateHours, $this->lateCheckMinutes, $this->reviewHours],
            'prune_accounts' => [$this->noticeDays],
            'prune_tickets' => [$this->pictureDays],
            'send_reports' => [$this->reportDays, $this->reportWaitHours],
            default => [],
        };
    }

    /** Minutes an unpaid order nobody touched waits before it is dropped (ExpireOrdersTask). */
    public function orderMinutes(): int
    {
        return $this->value($this->orderMinutes);
    }

    /**
     * A field's value as the owner set it, its default while they set none — «مهلت سفارش پرداخت‌نشده» kept in hours
     * before 0.11.1 (ORDER_HOURS_KEY) reading as its hours times 60 while no minutes are kept (48 hours as 2880 minutes).
     * What the schedule screen shows (Admin\Services\ScheduleScreen), so a whole-form save keeps it.
     */
    public function value(Number $field): int
    {
        if ($field->key === $this->orderMinutes->key && $this->settings->get($field->key, null, Bot::MAIN) === null) {
            $hours = Input::integerOf($this->settings->get(self::ORDER_HOURS_KEY, null, Bot::MAIN));
            if ($hours !== null && $hours >= 1 && $hours <= 30 * 24) {
                return $hours * 60;
            }
        }

        return $this->read($field);
    }

    /** The schedule saved: the hours kept before 0.11.1 are its minutes now, kept or the default — they go. */
    public function forgetOrderHours(): void
    {
        $this->settings->forget(self::ORDER_HOURS_KEY, Bot::MAIN);
    }

    /** Minutes between two asks about an online payment whose page takes money (OnlinePaymentsTask). */
    public function checkMinutes(): int
    {
        return $this->read($this->checkMinutes);
    }

    /**
     * Hours after its page closed that an online payment is still asked about (and its order kept) — the owner's, and for a
     * while after an update held the shop, the hours it did: a payment made meanwhile is never too old to ask about.
     */
    public function lateHours(): int
    {
        $hours = $this->read($this->lateHours);

        return $hours + $this->held->addedTo($hours);
    }

    /** Minutes between two asks about an online payment whose page closed. */
    public function lateCheckMinutes(): int
    {
        return $this->read($this->lateCheckMinutes);
    }

    /** Hours after its page closed that one with money in at its gateway, unsettled, is asked about before support holds it. */
    public function reviewHours(): int
    {
        // Never before the late hours are over: the form holds the two to each other, a row written past it may not.
        $hours = $this->read($this->reviewHours);

        return max($hours + $this->held->addedTo($hours), $this->lateHours());
    }

    /** Days a website notice is kept (PruneAccountsTask). */
    public function noticeDays(): int
    {
        return $this->read($this->noticeDays);
    }

    /** Days an uploaded picture of a closed ticket is kept after it closed (PruneTicketsTask). */
    public function pictureDays(): int
    {
        return $this->read($this->pictureDays);
    }

    /** Days a report group's message sent, or given up on, is kept (SendReportsTask, PruneTicketsTask). */
    public function reportDays(): int
    {
        return $this->read($this->reportDays);
    }

    /** Hours a report may wait in the queue before it is given up on (SendReportsTask). */
    public function reportWaitHours(): int
    {
        return $this->read($this->reportWaitHours);
    }

    private function read(Number $field): int
    {
        return $this->settings->read($field, Bot::MAIN);
    }

    private static function intervalKey(string $key): string
    {
        return "schedule.{$key}.minutes";
    }

    private static function startKey(string $key): string
    {
        return "schedule.{$key}.start";
    }

    private static function number(string $name, int $default, string $label, int $min, int $max, string $unit, string $hint, ?Number $atLeast = null): Number
    {
        return new Number($name, 'schedule.' . $name, $default, $label, $min, $max, $unit, new FieldSpec($label, hint: $hint), $atLeast);
    }
}

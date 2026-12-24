<?php

declare(strict_types=1);

namespace App\Modules\Telegram;

use App\Modules\Subscriptions\Enums\ExtraKind;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Services\ServiceTerms;
use App\Modules\Telegram\Texts\BotTexts;
use App\Support\Money;
use App\Support\Persian;
use App\Support\Prices\PriceStyle;
use App\Support\Traffic;

/**
 * The bot's words that are not the admin's to reword: the formatters' units and phrases (a quota, a term, «۳ روز
 * مانده»), the main menu's default labels, and what the bot says to its own admins (/broadcast, /emoji). Everything a
 * customer reads is a BotText instead. fill() only fills `%name%` placeholders: callers escape their own values.
 */
final class Messages
{
    /** The word for "no limit": a quota of 0, a term of 0, no device cap. */
    public const UNLIMITED = 'نامحدود';

    // Units — quotas, terms and device counts are worded through traffic(), bytes(), duration(), devices().
    private const UNIT_DAYS = 'روز';
    private const UNIT_HOURS = 'ساعت';
    private const UNIT_GB = 'گیگابایت';
    private const UNIT_MB = 'مگابایت';

    // When a service ends (expiry()): the clock starts at the first connection, so until then there is no date.
    private const EXPIRY_PENDING = '⏳ در انتظار اولین اتصال (%term%)';
    private const EXPIRY_DAYS_LEFT = '%days% روز مانده';
    private const EXPIRY_HOURS_LEFT = '%hours% ساعت مانده';
    private const EXPIRY_ENDED = 'تمام شده';
    /** Its date still ahead, but its traffic used up: it has ended all the same (the status word «⚠️ حجم تمام شده»). */
    private const EXPIRY_DEPLETED = 'حجم تمام شده';

    // When automatic renewal renews a service (autoRenews()): so many days before its end, or — by «ریست زمان», which
    // throws away the term left — shortly before it.
    private const AUTO_RENEWS_DAYS_BEFORE = '%days% روز پیش از پایان سرویس';
    private const AUTO_RENEWS_AT_THE_END = 'کمی پیش از پایان سرویس';

    // A wallet below zero (a debt: an agent's credit in use, or support's debit by hand), and an agent without credit
    // (balance(), credit()).
    private const DEBT = '%amount% بدهی';
    private const NO_CREDIT = 'ندارد';

    // The main menu's default labels; a reply-keyboard tap sends its label, so these are routes too (MainMenu).
    public const MENU_BUY = '🔐 خرید اشتراک';
    public const MENU_APP = '📱 اپلیکیشن فروشگاه';
    public const MENU_TEST = '🧪 اکانت تست';
    public const MENU_SERVICES = '🛍️ سرویس‌های من';
    public const MENU_RENEW = '♻️ تمدید سرویس';
    public const MENU_TUTORIAL = '📚 آموزش';
    public const MENU_WALLET = '💰 کیف پول + شارژ';
    public const MENU_AFFILIATES = '👥 زیرمجموعه‌گیری';
    public const MENU_SUPPORT = '☎️ پشتیبانی';
    public const MENU_AGENCY = '🤝 نمایندگی';
    public const MENU_GIFT = '🎁 کد هدیه';
    public const MENU_WHEEL = '🎡 گردونه شانس';

    // /broadcast (admins only): a message copied or forwarded to an audience, with live progress and its controls.
    public const BROADCAST_ASK = '📣 پیامی را که می‌خواهید برای کاربران ارسال شود بفرستید — متن، عکس، ویدیو یا هر پیام دیگری. برای فوروارد، پیام کانال را همین‌جا فوروارد کنید.';
    public const BROADCAST_DRAFT = '📣 <b>ارسال همگانی</b> — پیش‌نویس

📝 پیام: %content%
↪️ روش: %mode%
👥 مخاطب: %audience% — <b>%count%</b> نفر%blocked%
📌 پین: %pin%
🔘 دکمه‌ها: %buttons%';
    public const BROADCAST_DRAFT_BLOCKED = ' (%count% نفرشان ربات را مسدود کرده‌اند)';
    public const BROADCAST_MODE_COPY = 'کپی، از طرف ربات';
    public const BROADCAST_MODE_FORWARD = 'فوروارد، با نام فرستنده اصلی';
    public const BROADCAST_ON = 'روشن';
    public const BROADCAST_OFF = 'خاموش';
    public const BROADCAST_NO_BUTTONS = 'ندارد';
    public const BROADCAST_BUTTON_COUNT = '%count% دکمه';
    public const BROADCAST_FORWARD_NO_BUTTONS = 'پیام فورواردی دکمه نمی‌گیرد';
    public const BROADCAST_BTN_MODE = '↪️ روش: %mode%';
    public const BROADCAST_BTN_COPY = 'کپی';
    public const BROADCAST_BTN_FORWARD = 'فوروارد';
    public const BROADCAST_BTN_AUDIENCE = '👥 مخاطب';
    public const BROADCAST_BTN_PIN = '📌 پین: %state%';
    public const BROADCAST_BTN_BUTTONS = '🔘 دکمه‌ها';
    public const BROADCAST_SEND = '✅ ارسال به %count% نفر';
    /** «ارسال» asked once more, what goes to how many said: the run starts only at its yes. */
    public const BROADCAST_CONFIRM = '❓ <b>به %count% نفر ارسال شود؟</b>

📝 %content%
👥 %audience%%blocked%%pin%

بعد از شروع می‌توانید ارسال را متوقف یا لغو کنید؛ ولی پیامی که به کسی رسیده برنمی‌گردد.';
    public const BROADCAST_CONFIRM_PIN = ' · 📌 پین می‌شود';
    public const BROADCAST_CONFIRM_YES = '✔️ بله، ارسال شود';
    public const BROADCAST_CONFIRM_NO = '✖️ انصراف';
    /** What the admin's message is, on the draft card — by the update's field that carries it. */
    public const BROADCAST_CONTENT = [
        'text' => 'متن',
        'photo' => 'عکس',
        'video' => 'ویدیو',
        'animation' => "\u{2068}GIF\u{2069}",
        'document' => 'فایل',
        'audio' => 'آهنگ',
        'voice' => 'پیام صوتی',
        'video_note' => 'ویدیو مسیج',
        'sticker' => 'استیکر',
        'poll' => 'نظرسنجی',
    ];
    public const BROADCAST_CONTENT_OTHER = 'پیام';
    public const BROADCAST_AUDIENCE_ASK = '👥 پیام برای چه کسانی ارسال شود؟';
    public const BROADCAST_AUDIENCE_OPTION = '%label% (%count%)';
    public const BROADCAST_AUDIENCE_GONE = 'این مخاطب دیگر وجود ندارد (گروه یا سرورش حذف شده یا مشتری فعالی ندارد)؛ مخاطب دیگری انتخاب کنید.';
    public const BROADCAST_GROUP_ASK = '👥 برای کدام گروه؟';
    public const BROADCAST_SERVER_ASK = '👥 مشتری‌های کدام سرور؟ (کسانی که سرویس فعال روی آن دارند)';
    public const BROADCAST_NO_GROUPS = 'هنوز گروهی ساخته نشده است؛ در پنل، صفحه «کاربران»، بخش «گروه‌ها».';
    public const BROADCAST_NO_SERVERS = 'هیچ سروری نیست که مشتری‌های این ربات سرویس فعالی روی آن داشته باشند.';
    public const BROADCAST_EMPTY_AUDIENCE = 'این مخاطب کسی را ندارد؛ مخاطب دیگری انتخاب کنید.';
    public const BROADCAST_BUTTONS_ASK = '🔘 دکمه‌های زیر پیام را بفرستید: هر ردیف در یک خط، دکمه‌های یک ردیف جدا با «|»، و هر دکمه «متن - لینک»:

<code>عضویت در کانال - https://t.me/mychannel</code>
<code>سایت - https://example.com | پشتیبانی - https://t.me/support</code>';
    public const BROADCAST_BUTTONS_INVALID = '⚠️ «%line%» درست نیست: هر دکمه «متن - لینک» است و لینک با http://، https:// یا tg:// شروع می‌شود (متن حداکثر %max% کاراکتر).';
    public const BROADCAST_BUTTONS_TOO_MANY = '⚠️ حداکثر %rows% ردیف و در هر ردیف %per_row% دکمه.';
    public const BROADCAST_BUTTONS_CLEAR = '🗑️ حذف دکمه‌ها';
    public const BROADCAST_CANCELLED = 'ارسال همگانی لغو شد.';
    // A left-to-right mark (U+200E) before a command or a handle in Persian, and before a row's number after Persian
    // words: bare, «/broadcast» reads «broadcast/», and «ارسال همگانی #12» reads «12#».
    public const BROADCAST_EXPIRED = "این پیش‌نویس دیگر معتبر نیست؛ دوباره \u{200E}/broadcast را بزنید.";
    public const BROADCAST_PROGRESS = "📣 <b>ارسال همگانی \u{200E}#%id%</b> — %status%
👥 %audience%%pin%

✅ رسید: %sent%
🚫 ربات را مسدود کرده‌اند: %blocked%
⚠️ نرسید: %failed%
⏳ %done% از %total%";
    public const BROADCAST_PROGRESS_PINNED = ' · 📌 پین‌شده';
    public const UNPIN_PROGRESS = "📌 <b>لغو پین ارسال \u{200E}#%source%</b> — %status%

✅ برداشته شد: %sent%
⚠️ نشد: %failed%
⏳ %done% از %total%";
    /** Of the customers a worker died at: counted under «نرسید» (an unpin's «نشد»). Shown in the panel too. */
    public const BROADCAST_INTERRUPTED = 'ارسال به %count% نفر نیمه‌کاره ماند و معلوم نیست پیام به دستشان رسیده باشد؛ دوباره فرستاده نمی‌شود و جزو «نرسید» شمرده شده است.';
    public const UNPIN_INTERRUPTED = 'برداشتن پین برای %count% نفر نیمه‌کاره ماند و معلوم نیست انجام شده باشد؛ جزو «نشد» شمرده شده است.';
    public const BROADCAST_PAUSE = '⏸️ توقف';
    public const BROADCAST_RESUME = '▶️ ادامه';
    public const BROADCAST_STOP = '✖️ لغو ارسال';
    public const BROADCAST_UNPIN = '📌 لغو پین';
    public const BROADCAST_PAUSED = 'ارسال متوقف شد؛ هر وقت خواستید «ادامه» را بزنید.';
    public const BROADCAST_RESUMED = 'ارسال ادامه پیدا کرد.';
    public const BROADCAST_STOPPED = 'ارسال لغو شد؛ کسانی که گرفته‌اند همان را دارند.';
    public const BROADCAST_UNPINNING = 'لغو پین شروع شد.';
    public const BROADCAST_UNPIN_NOT_PINNED = 'این ارسال پین نشده بود.';
    public const BROADCAST_UNPIN_OPEN = 'اول باید ارسال تمام یا لغو شود.';
    public const BROADCAST_UNPIN_NOTHING = 'پینی برای برداشتن نمانده، یا برداشتنش در حال انجام است.';
    public const BROADCAST_UNCHANGED = 'این کار دیگر برای این ارسال ممکن نیست.';
    public const BROADCAST_DONE = "📣 ارسال همگانی \u{200E}#%id% تمام شد.
✅ رسید: %sent%
🚫 ربات را مسدود کرده‌اند: %blocked%
⚠️ نرسید: %failed%";

    // /emoji (admins only): premium emoji for the bot's texts, shown to the bot in a message.
    public const EMOJI_ASK = '✨ پیامی را که ایموجی پرمیوم دارد بفرستید — همان‌طور که می‌خواهید مشتری ببیند، با قالب‌بندی و متغیرها. ایموجی‌ها برای پنل ذخیره می‌شوند و متن آماده برای «متن‌های ربات» را برمی‌گردانم.';
    public const EMOJI_NONE = 'این پیام ایموجی پرمیوم ندارد. پیامی بفرستید که دست‌کم یک ایموجی پرمیوم داشته باشد، یا برای خروج یکی از دکمه‌های منو را بزنید.';
    public const EMOJI_SAVED = '✅ %count% ایموجی پرمیوم ذخیره شد (%new% تازه). در پنل، هنگام ویرایش «متن‌های ربات»، از دکمه «ایموجی پرمیوم» در دسترس است.';
    public const EMOJI_WORKS = 'پیام بالا را ربات خودش فرستاده و ایموجی‌ها پرمیوم مانده‌اند؛ ربات می‌تواند در پیام‌هایش از آن‌ها استفاده کند.';
    public const EMOJI_BLOCKED = "⚠️ تلگرام ایموجی‌های پرمیوم را از پیام ربات برداشت و جایشان ایموجی معمولی گذاشت. ربات فقط وقتی ایموجی پرمیوم می‌فرستد که حسابی که ربات را در \u{200E}@BotFather ساخته اشتراک تلگرام پرمیوم داشته باشد؛ تا آن موقع مشتری‌ها ایموجی معمولی می‌بینند.";
    public const EMOJI_TEMPLATE = 'متن آماده برای «متن‌های ربات» (با لمس کپی می‌شود):';
    public const EMOJI_TEMPLATE_LONG = 'متن این پیام بلندتر از آن است که اینجا نشان داده شود؛ ایموجی‌هایش در پنل هست.';

    /** A quota: "۳۰ گیگابایت", "۵۱۲ مگابایت" under a gigabyte, "نامحدود" for 0. */
    public static function traffic(int $bytes): string
    {
        return $bytes <= 0 ? self::UNLIMITED : self::bytes($bytes);
    }

    /** An amount of traffic: "۱٫۵ گیگابایت", "۵۱۲ مگابایت" under a gigabyte (0 is "۰ مگابایت" — say "unlimited" or "unused" yourself). */
    public static function bytes(int $bytes): string
    {
        $bytes = max(0, $bytes);

        return $bytes >= Traffic::GIGABYTE
            ? self::amount($bytes / Traffic::GIGABYTE) . ' ' . self::UNIT_GB
            : self::amount($bytes / Traffic::MEGABYTE) . ' ' . self::UNIT_MB;
    }

    /**
     * What is left of an agent's traffic: "۱۲ گیگابایت", or below zero "۲٫۵ گیگابایت بدهی" — what pay-as-you-go services
     * used past it, which the next traffic bought pays — as a wallet's debt reads (balance()); a debt that reads as
     * nothing ("۰ مگابایت") is none.
     */
    public static function trafficBalance(int $bytes): string
    {
        $debt = $bytes < 0 ? self::bytes(-$bytes) : null;

        return $debt !== null && $debt !== self::bytes(0) ? self::fill(self::DEBT, ['amount' => $debt]) : self::bytes($bytes);
    }

    /** A quantity with up to two decimals, trailing zeros dropped, in Persian: "۳۰", "۱٫۵", "۱٬۰۲۴". */
    private static function amount(float $value): string
    {
        $text = rtrim(rtrim(number_format($value, 2, '.', ','), '0'), '.');

        return Persian::digits(strtr($text, ['.' => '٫', ',' => '٬']));
    }

    /** A share, whole percents rounded down: "۸۲٪". */
    public static function percent(int $part, int $whole): string
    {
        return Persian::percent($whole > 0 ? intdiv($part * 100, $whole) : 0);
    }

    /** What a grant or an extension gave a service: "۳ روز و ۱۰ گیگابایت", "۳ روز" or "۱۰ گیگابایت". */
    public static function gift(int $days, int $bytes): string
    {
        return implode(' و ', array_filter([$days > 0 ? self::duration($days * ServiceTerms::HOURS_A_DAY) : '', $bytes > 0 ? self::bytes($bytes) : '']));
    }

    /**
     * When automatic renewal renews a service by `$method` (AutoRenewal): "۲ روز پیش از پایان سرویس", or shortly before
     * its end by «ریست زمان».
     */
    public static function autoRenews(RenewalMethod $method, int $days): string
    {
        return $method === RenewalMethod::ResetTime ? self::AUTO_RENEWS_AT_THE_END : self::fill(self::AUTO_RENEWS_DAYS_BEFORE, ['days' => Persian::digits($days)]);
    }

    /** A term from its hours: "۳۰ روز", "۶ ساعت" under a day, "۱ روز و ۶ ساعت" between; "نامحدود" for 0. */
    public static function duration(int $hours): string
    {
        $days = intdiv(max(0, $hours), ServiceTerms::HOURS_A_DAY);
        $left = max(0, $hours) % ServiceTerms::HOURS_A_DAY;

        return match (true) {
            $hours <= 0 => self::UNLIMITED,
            $left === 0 => Persian::digits($days) . ' ' . self::UNIT_DAYS,
            $days === 0 => Persian::digits($left) . ' ' . self::UNIT_HOURS,
            default => Persian::digits($days) . ' ' . self::UNIT_DAYS . ' و ' . Persian::digits($left) . ' ' . self::UNIT_HOURS,
        };
    }

    /**
     * A «پرداخت به ازای مصرف» plan's terms to support, where another's quota and term are said: «پرداخت به ازای مصرف،
     * ۵٬۰۰۰ تومان هر گیگابایت از کیف پول مشتری» — `$short` on a button: «مصرفی، ۵٬۰۰۰ تومان هر گیگابایت» —; «—» for a
     * price per GB it has none of.
     */
    public static function usageTerms(?string $gbPrice, bool $short = false): string
    {
        $price = ($gbPrice === null ? '—' : Money::format($gbPrice)) . ' هر گیگابایت';

        return $short ? "مصرفی، {$price}" : "پرداخت به ازای مصرف، {$price} از کیف پول مشتری";
    }

    /**
     * How many devices may connect at once — a plan's, a service's, «کاربر اضافه» bought —, in the one word they are
     * counted in (ExtraKind::Devices): "۲ کاربر", "نامحدود" for 0.
     */
    public static function devices(int $count): string
    {
        return $count > 0 ? ExtraKind::Devices->words($count) : self::UNLIMITED;
    }

    /**
     * A wallet's balance: "۸۰٬۰۰۰ تومان", or "۲۰٬۰۰۰ تومان بدهی" below zero — anyone's debt, never a bare minus; a debt
     * under half a Toman reads "۰ تومان", never "۰ تومان بدهی" (isDebt()). In `$style` for a customer («نمایش قیمت»);
     * full Toman without one, as admins read it.
     */
    public static function balance(string $balance, ?PriceStyle $style = null): string
    {
        $style ??= PriceStyle::canonical();

        return self::isDebt($balance) ? self::fill(self::DEBT, ['amount' => $style->format(Money::subtract(0, $balance))]) : $style->format(Money::atLeastZero($balance));
    }

    /** Whether a balance reads as a debt: below zero by at least the whole Toman Money::format() shows. */
    public static function isDebt(string $balance): bool
    {
        return Money::compare(Money::digits($balance), 0) < 0;
    }

    /** An agent's credit: "۵۰۰٬۰۰۰ تومان", "ندارد" for none — in `$style` for a customer, as balance(). */
    public static function credit(string $limit, ?PriceStyle $style = null): string
    {
        return Money::isPositive($limit) ? ($style ?? PriceStyle::canonical())->format($limit) : self::NO_CREDIT;
    }

    /**
     * An amount of money a customer is about to move — a top-up to pay, a transfer to confirm —, in `$style`, and when the
     * style is not full Toman (PriceStyle::showsFullToman()) the full Toman beside it: "۸۸۰ ت (۸۸۰٬۰۰۰ تومان)", so what
     * they typed in the unit they read is confirmed in the one the money moves in.
     */
    public static function moved(string|int $amount, PriceStyle $style): string
    {
        return $style->showsFullToman() ? $style->format($amount) : $style->format($amount) . ' (' . Money::format($amount) . ')';
    }

    /**
     * When a service ends: "۲۷ آذر ۱۴۰۵ (۹۰ روز مانده)" (with the hour and hours left on its last day), "⏳ در انتظار
     * اولین اتصال (۹۰ روز)" while its clock waits for the first connection, "نامحدود" for no term. A service whose traffic
     * ran out (`$depleted`) before its date says so in place of the time left: "۲۷ آذر ۱۴۰۵ (حجم تمام شده)".
     */
    public static function expiry(?\DateTimeInterface $at, int $hours, bool $depleted = false): string
    {
        if ($at === null) {
            return $hours > 0 ? self::fill(self::EXPIRY_PENDING, ['term' => self::duration($hours)]) : self::UNLIMITED;
        }

        $left = $at->getTimestamp() - now()->getTimestamp();
        $lastDay = $left > 0 && $left < ServiceTerms::DAY;
        $note = match (true) {
            $left <= 0 => self::EXPIRY_ENDED,
            $depleted => self::EXPIRY_DEPLETED,
            $lastDay => self::fill(self::EXPIRY_HOURS_LEFT, ['hours' => Persian::digits((int) ceil($left / ServiceTerms::HOUR))]),
            default => self::fill(self::EXPIRY_DAYS_LEFT, ['days' => Persian::digits((int) ceil($left / ServiceTerms::DAY))]),
        };

        return Persian::date($at, withTime: $lastDay) . ' (' . $note . ')';
    }

    /**
     * `$text` with a left-to-right mark (U+200E) before each row's number in it («#12», in either digits) that has words
     * before it on its line and no mark yet — the bot's isolateIds() (the panel's): a ledger line's note, worded by the
     * server («شارژ کیف پول (سفارش #4)») or by support, carries them bare, and right to left after Persian letters the
     * number reads «4#». One with no words before it is left: the line takes the direction of its first letter, and the
     * mark would be it.
     */
    public static function rowNumbers(string $text): string
    {
        return (string) preg_replace_callback('/(?<!\x{200E})#(?=[0-9۰-۹])/u', static function (array $hash) use ($text): string {
            return self::wordsBefore(substr($text, 0, $hash[0][1])) ? "\u{200E}#" : '#';
        }, $text, flags: PREG_OFFSET_CAPTURE);
    }

    /**
     * Whether the last line of `$before` has a word in it — a letter outside markup (a tag, an entity, a `%variable%`):
     * what follows it there reads in a Persian sentence, where a row's number or a handle needs a left-to-right mark
     * (rowNumbers(), BotTexts). An emoji is no word.
     */
    public static function wordsBefore(string $before): bool
    {
        $line = substr($before, (int) strrpos("\n" . $before, "\n"));

        return preg_match('/\p{L}/u', (string) preg_replace(['/<[^<>]*>/', '/&#?\w+;/', BotTexts::VARIABLE], '', $line)) === 1;
    }

    /**
     * The template with its `%variables%` filled in one pass, so a filled-in value is never read again for variables
     * (a plan named "x %balance%" stays that).
     *
     * @param array<string, scalar> $replace
     */
    public static function fill(string $template, array $replace = []): string
    {
        $pairs = [];
        foreach ($replace as $key => $value) {
            $pairs['%' . $key . '%'] = (string) $value;
        }

        return strtr($template, $pairs);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Texts;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Enums\CustomQuantity;
use App\Modules\Catalog\Services\CustomServices;
use App\Modules\Subscriptions\Enums\ClaimRefusal;

/**
 * Describes every BotText: its group on the «متن‌های ربات» screen, its kind, title, where the customer meets it, its
 * default wording (Telegram HTML with `%variables%`) and the variables the code fills in. A variable means the same
 * thing in every text (VARIABLES). Each group is a method listing its texts through the kind helpers (message(),
 * part()…). Emoji keep one form per glyph: the U+FE0F form for symbols that need it (⛔️ 🛍️ 🗜️ ⚠️ ⚙️ ☎️ ♻️ ↩️ ✏️ ⬅️).
 * The keys are stored in the settings table: never rename one.
 *
 * @phpstan-type Draft array{TextKind, string, string, string, array<string, string|null>, list<string>}
 */
final class TextCatalog
{
    /** The screen's groups, in its order. */
    public const GROUPS = [
        'general' => 'عمومی',
        'gates' => 'شماره موبایل و عضویت در کانال',
        'shop' => 'خرید اشتراک',
        'checkout' => 'پرداخت و رسید',
        'delivery' => 'تحویل و نتیجه پرداخت',
        'services' => 'سرویس‌های من',
        'service' => 'صفحه سرویس',
        'rotation' => 'تغییر لینک',
        'support_actions' => 'کارهای پشتیبانی روی سرویس',
        'renewal' => 'تمدید',
        'extras' => 'حجم، زمان و کاربر اضافه',
        'reminders' => 'یادآوری',
        'wallet' => 'کیف پول',
        'referral' => 'زیرمجموعه‌گیری',
        'agency' => 'نمایندگی',
        'account' => 'حساب وب‌سایت',
        'support' => 'پشتیبانی',
        'gift_codes' => 'کد هدیه',
        'wheel' => 'گردونه شانس',
        'test_accounts' => 'اکانت تست',
        'loyalty' => 'سطح وفاداری، کش‌بک و قرعه‌کشی',
    ];

    /** Every variable a text may offer: what it holds, and a value for the screen's preview. */
    public const VARIABLES = [
        'name' => ['نام مشتری در تلگرام', 'امیر'],
        'client' => ['نام کاربری سرویس روی پنل؛ در لیست سرویس‌ها، پرسش‌ها و تاییدها و پیام‌های کوتاه درباره سرویس، اگر مشتری در مینی‌اپ یا وب‌سایت نامی به سرویس داده باشد، آن نام و نام کاربری در پرانتز. متن‌هایی که مشخصات سرویس را نشان می‌دهند (صفحه سرویس، تحویل، یادآوری‌ها و مانند آن) همیشه فقط نام کاربری را دارند، همان که مشتری کپی می‌کند', 'amir_1'],
        'plan' => ['نام پلن', 'یک‌ماهه'],
        'server' => ['نام سرور (لوکیشن)', 'آلمان'],
        'duration' => ['مدت سرویس', '۳۰ روز'],
        'expires' => ['تاریخ پایان سرویس و روزهای مانده', '۲۷ آبان ۱۴۰۵ (۳۰ روز مانده)'],
        'traffic' => ['حجم سرویس', '۳۰ گیگابایت'],
        'remaining' => ['حجم باقی‌مانده', '۱۲ گیگابایت'],
        'used' => ['حجم مصرف‌شده', '۱۸ گیگابایت'],
        'subscription' => ['لینک اشتراک سرویس؛ خالی وقتی «تحویل سرویس» سرور لینک ندارد («کانفیگ» یا «نام کاربری و رمز»)', 'https://sub.example.com/sub/amir1'],
        'configs' => ['کانفیگ‌های سرویس، هر کدام جدا با نامش بالای آن، که با یک بار زدن کپی می‌شود؛ اگر همه در یک پیام جا نشوند، بقیه در پیام‌های بعدی می‌آیند', "DE-1\n<code>vless://8f1c2a7e-4b3d-4e6f-9a10-2c5d7e9f1b3a@de.example.com:443?type=tcp&amp;security=reality#DE-1</code>\n\nDE-2\n<code>trojan://k7m2p9qa@de2.example.com:443?security=tls#DE-2</code>"],
        'credentials' => ['نام کاربری و رمز ورود سرویس، هر کدام در یک خط که با یک بار زدن کپی می‌شود (متن‌های «خط نام کاربری» و «خط رمز»)؛ یا «نام کاربری و رمز در دسترس نیست» وقتی هنوز از پنل خوانده نشده‌اند', "👤 نام کاربری: <code>amir_1</code>\n🔑 رمز عبور: <code>k7m2p9qa</code>"],
        'username' => ['نام کاربری ورود سرویس، همان‌طور که پنل داده است', 'amir_1'],
        'password' => ['رمز ورود سرویس، همان‌طور که پنل داده یا فروشگاه ساخته است', 'k7m2p9qa'],
        'status' => ['وضعیت سرویس (یکی از متن‌های وضعیت)', '✅ فعال'],
        'last_online' => ['آخرین اتصال', '۲۵ آبان ۱۴۰۵، ۱۸:۳۰'],
        'connection' => ['وضعیت اتصال (آنلاین یا آفلاین)', '🟢 آنلاین'],
        'category' => ['نام دسته', 'اقتصادی'],
        'platform' => ['نام دستگاه در «آموزش‌ها»', '🤖 اندروید'],
        'platform_note' => ['توضیح دستگاه از «آموزش‌ها» در خط‌های جدا، یا خالی وقتی دستگاه توضیحی ندارد', "\n\nبرای <b>اندروید ۷</b> و بالاتر."],
        'description' => ['توضیح پلن در خط جدا، اگر پلن توضیح داشته باشد', "\nمناسب استفاده روزانه"],
        'devices' => ['تعداد کاربر هم‌زمان', '۲ کاربر'],
        'price' => ['قیمت پلن', '۱۲۰٬۰۰۰ تومان'],
        'regular' => ['قیمت عادی پلن، بدون قیمت خرید اول یا قیمت نماینده', '۱۵۰٬۰۰۰ تومان'],
        'plan_note' => ['یادداشت پیش‌فاکتور پلن، از فرم پلن', 'این سرویس روی اپلیکیشن‌های Happ و v2rayNG تست شده است.'],
        'order' => ['شماره سفارش', '142'],
        'amount' => ['مبلغ', '۱۲۰٬۰۰۰ تومان'],
        'amount_digits' => ['مبلغ به تومان با رقم انگلیسی و بدون جداکننده', '120000'],
        'amount_rial' => ['مبلغ به ریال (ده برابر تومان) با رقم انگلیسی و بدون جداکننده، همان‌طور که اپلیکیشن بانک می‌پذیرد؛ با یک بار زدن کپی می‌شود', '1200000'],
        'balance' => ['موجودی کیف پول', '۸۰٬۰۰۰ تومان'],
        'missing' => ['کسری موجودی', '۴۰٬۰۰۰ تومان'],
        'reason' => ['دلیل', 'پاسخی از درگاه نرسید'],
        'card' => ['شماره کارت، ۱۶ رقم بدون فاصله', '6037997700001119'],
        'holder' => ['نام صاحب کارت', 'سارا احمدی'],
        'card_holder' => ['نام صاحب کارت (متن «صاحب کارت پرداخت آنلاین»)، یا خالی وقتی درگاه نامی نداده است', "\n👤 به نام <b>سارا احمدی</b>"],
        'bank' => ['بانک کارت (متن «بانک کارت»)، یا خالی وقتی برای کارت بانکی نوشته نشده است', "\n🏦 بانک: ملت"],
        'bank_name' => ['نام بانک کارت، همان‌طور که در کارت‌های روش پرداخت نوشته شده است یا درگاه گفته است', 'ملت'],
        'instructions' => ['توضیح روش پرداخت، از صفحه روش‌های پرداخت', 'لطفا فقط از کارت‌های به نام خودتان واریز کنید.'],
        'outcome' => ['نتیجه تایید رسید (یکی از متن‌های نتیجه رسید)', 'اشتراک شما فعال و همین‌جا ارسال می‌شود'],
        'wait' => ['حداکثر زمان انتظار', '۳۰ دقیقه'],
        'deadline' => ['مهلت صفحه پرداخت درگاه (متن «مهلت پرداخت آنلاین»)', "\n⏳ مهلت پرداخت: تا ۲۵ آبان ۱۴۰۵، ۱۸:۳۰"],
        'until' => ['زمانی که صفحه پرداخت درگاه تا آن پول می‌پذیرد', '۲۵ آبان ۱۴۰۵، ۱۸:۳۰'],
        'gateway_fee' => ['کارمزد درگاه که بر عهده مشتری است (متن «کارمزد پرداخت آنلاین»)، یا خالی وقتی کارمزدی بر عهده مشتری نیست', ' (شامل ۳٬۰۰۰ تومان کارمزد درگاه)'],
        'fee' => ['کارمزد درگاه که مشتری می‌پردازد', '۳٬۰۰۰ تومان'],
        'note' => ['توضیح پشتیبانی (متن «توضیح پشتیبانی»)، یا خالی', "\nتوضیح پشتیبانی: سفارش تکراری بود"],
        'comment' => ['متنی که پشتیبانی نوشته است', 'سفارش تکراری بود'],
        'page' => ['شماره صفحه', '۱'],
        'pages' => ['تعداد صفحه‌ها', '۳'],
        'days' => ['تعداد روز', '۲'],
        'gift' => ['زمان و حجمی که اضافه شد', '۳ روز و ۱۰ گیگابایت'],
        'leftover' => ['توضیح حجم باقی‌مانده (یکی از دو متن حجم باقی‌مانده)، یا خالی', "\n\n📥 حجم باقی‌مانده دوره قبل هم به دوره جدید منتقل شد."],
        'devices_from' => ['از کی تعداد کاربر تمدید اعمال می‌شود (متن «تعداد کاربر از پایان دوره»)، یا خالی', ' (از ۲۷ آبان ۱۴۰۵)'],
        'renews' => ['کی تمدید خودکار انجام می‌شود', '۲ روز پیش از پایان سرویس'],
        'link_change' => ['راهنمای «تغییر لینک» برای قطع دستگاه‌های صاحب قبلی (متن «راهنمای تغییر لینک سرویس منتقل‌شده»)، یا خالی وقتی سرور امکان تغییر لینک ندارد', "\n🔐 صاحب قبلی این سرویس هنوز لینک آن را دارد؛ برای قطع دستگاه‌های او، در صفحه سرویس «تغییر لینک» را بزنید."],
        'cancelled' => ['سفارش‌های پرداخت‌نشده سرویس که با انتقال آن لغو شد (متن «سفارش‌های لغوشده با انتقال سرویس»)، یا خالی', "\n🧾 سفارش‌های پرداخت‌نشده شما برای این سرویس هم لغو شد: \u{200E}#142"],
        'orders' => ['شماره سفارش‌ها', "\u{200E}#142، \u{200E}#143"],
        'expiring' => ['حجمی که با پایان دوره فعلی از بین می‌رود', '۸ گیگابایت'],
        'date' => ['تاریخ پایان دوره فعلی', '۲۷ آبان ۱۴۰۵'],
        'next' => ['حجم دوره جدید', '۳۰ گیگابایت'],
        'opens' => ['از کی تمدید سرویس ممکن می‌شود: تاریخ و ساعت، روزهای مانده به پایان یا حجم باقی‌مانده', 'از ۲۵ آبان ۱۴۰۵، ۱۸:۳۰ یا وقتی ۲۰٪ از حجم یا کمتر مانده باشد'],
        'method' => ['روش تمدید', 'ریست حجم + افزایش روز'],
        'hint' => ['نکته تمدید خودکار (متن «نکته تمدید خودکار»)، یا خالی', "\n\n💡 با روشن کردن «تمدید خودکار» در صفحه سرویس، سرویس پیش از پایان از کیف پول تمدید می‌شود."],
        'percent' => ['درصد مصرف حجم', '۸۳٪'],
        'history' => ['آخرین تراکنش‌ها، هر کدام در یک خط', "➕ ۵۰٬۰۰۰ تومان · شارژ کیف پول · ۲۰ آبان ۱۴۰۵\n➖ ۱۲۰٬۰۰۰ تومان · خرید یک‌ماهه · ۱۸ آبان ۱۴۰۵"],
        'entry' => ['شرح تراکنش', 'شارژ کیف پول'],
        'when' => ['تاریخ تراکنش', '۲۰ آبان ۱۴۰۵'],
        'min' => ['حداقل مبلغ شارژ', '۱۰٬۰۰۰ تومان'],
        'sendable' => ['بیشترین مبلغی که مشتری الان می‌تواند منتقل کند: موجودی خود کیف پول (نه اعتبار نمایندگی)، و نه بیشتر از بیشترین مبلغ هر انتقال و آنچه از سقف روزانه مانده', '۲۵۰٬۰۰۰ تومان'],
        'contact' => ['راه تماس با پشتیبانی، از تنظیمات ربات', '@amo_support'],
        'title' => ['نام کانال', 'کانال ما'],
        'terms' => ['شرط‌های زیرمجموعه‌گیری: شرط پورسانت (یکی از دو متن شرط پورسانت)، پورسانت تمدید، و هدیه شروع و جایزه دعوت وقتی روشن‌اند', "دوستانتان را با لینک زیر به ربات دعوت کنید؛ از هر پرداخت موفق آن‌ها ۱۰٪ به عنوان پورسانت به کیف پول شما اضافه می‌شود.\n\n🎁 هدیه شروع: با اولین خرید هر دوستتان، ۲۰٬۰۰۰ تومان به کیف پول شما و ۱۰٬۰۰۰ تومان به کیف پول خود او اضافه می‌شود."],
        'link' => ['لینک دعوت مشتری', 'https://t.me/amo_shop_bot?start=ref_k7m2p9qa'],
        'referrals' => ['تعداد زیرمجموعه‌ها', '۱۲'],
        'earned' => ['جمع پورسانت‌های دریافتی', '۸۴٬۰۰۰ تومان'],
        'rate' => ['درصد پورسانت، از تنظیمات ربات', '۱۰٪'],
        'commission' => ['مبلغ پورسانت', '۱۲٬۰۰۰ تومان'],
        'paid' => ['مبلغی که زیرمجموعه پرداخت کرد', '۱۲۰٬۰۰۰ تومان'],
        'trigger' => ['زمان هدیه شروع: با عضویت یا با اولین خرید', 'با اولین خرید'],
        'you' => ['هدیه شروع معرف', '۲۰٬۰۰۰ تومان'],
        'friend' => ['هدیه شروع زیرمجموعه', '۱۰٬۰۰۰ تومان'],
        'invites' => ['هر چند زیرمجموعه خریدار یک جایزه', '۵'],
        'buyers' => ['تعداد زیرمجموعه‌هایی که خرید کرده‌اند', '۱۰'],
        'levels' => ['سطح‌های نمایندگی با قیمت هر گیگابایت هر کدام، هر کدام در یک خط', "• برنزی: هر گیگابایت ۴٬۰۰۰ تومان\n• طلایی: هر گیگابایت ۳٬۰۰۰ تومان"],
        'level' => ['سطح نمایندگی', 'طلایی'],
        'credit' => ['اعتبار خرید نماینده (تا چه اندازه موجودی‌اش می‌تواند منفی شود)', '۵۰۰٬۰۰۰ تومان'],
        'minimum' => ['کف خرید حجم ماهانه نماینده', '۲٬۰۰۰٬۰۰۰ تومان'],
        'purchased' => ['خرید حجم نماینده در این ماه', '۱٬۲۵۰٬۰۰۰ تومان'],
        'month' => ['ماه شمسی', 'مهر ۱۴۰۵'],
        'bot' => ['ربات نماینده', '@my_shop_bot'],
        'customers' => ['تعداد مشتری‌های ربات نماینده', '۱۲۰'],
        'sold' => ['تعداد سرویس‌های فروخته‌شده ربات نماینده', '۴۲'],
        'active' => ['تعداد سرویس‌های فعال', '۳۰'],
        'minutes' => ['چند دقیقه', '۱۰'],
        'login' => ['لینک ورود به پنل نمایندگی', 'https://shop.example.com/agent/login#code=Xq2v8LmP3tR9sKw4yZ7bHn1cDfGj5aQe'],
        'ticket' => ['شماره تیکت', '37'],
        'subject' => ['موضوع تیکت', 'قطعی اتصال سرور آلمان'],
        'answer' => ['متن پاسخ پشتیبانی', 'سلام، مشکل سرور برطرف شد؛ لطفا یک بار اتصال را قطع و وصل کنید.'],
        'picture' => ['اشاره به تصویر همراه پاسخ (متن «تصویر همراه پاسخ»)، یا خالی', "\n\n🖼️ این پاسخ یک تصویر هم دارد."],
        'service' => ['سرویسی که تیکت درباره آن است (متن «سرویس تیکت»)، یا خالی', "\n🔖 سرویس: <code>amir_1</code>"],
        'rating' => ['امتیاز مشتری به تیکت، از ۱ تا ۵', '۴'],
        'rated' => ['امتیاز مشتری به تیکت (متن «امتیاز تیکت»)، یا خالی', "\n⭐ امتیاز شما: ۴ از ۵"],
        'messages' => ['آخرین پیام‌های تیکت، هر کدام با نویسنده و زمانش (متن‌های «پیام مشتری» و «پیام پشتیبانی»)', "\n👤 <b>شما</b> · ۲۵ آبان ۱۴۰۵، ۱۸:۳۰\nسرویس من از دیشب وصل نمی‌شود.\n\n🎧 <b>پشتیبانی</b> · ۲۵ آبان ۱۴۰۵، ۱۹:۰۵\nسلام، مشکل سرور برطرف شد؛ لطفا یک بار اتصال را قطع و وصل کنید."],
        'message' => ['متن پیام', 'سرویس من از دیشب وصل نمی‌شود.'],
        'earlier' => ['تعداد پیام‌های قبلی‌ای که نشان داده نمی‌شود', '۳'],
        'reopens' => ['اینکه پیام، تیکت بسته را دوباره باز می‌کند (متن «باز شدن دوباره تیکت»)، یا خالی', "\n\n🔓 این تیکت بسته شده است؛ با فرستادن پیام دوباره باز می‌شود."],
        'number' => ['شماره تصویر در صفحه تیکت؛ دکمه «تصویر» با همین شماره آن را می‌فرستد', '۱'],
        'kept' => ['اینکه تصویر همراه پیام نگه داشته شد و با پیام بعدی می‌رود (متن «تصویر نگه داشته شد»)، یا خالی', "\n\n🖼️ تصویر شما نگه داشته شد و با پیام بعدی‌تان به تیکت فرستاده می‌شود."],
        'way' => ['روش ورود (تلگرام، گوگل، ایمیل یا شماره موبایل)', 'گوگل'],
        'extra' => ['حجم، زمان یا کاربر اضافه', '۱۰ گیگابایت'],
        'extra_traffic' => ['حجم اضافه', '۱۰ گیگابایت'],
        'extra_time' => ['زمان اضافه', '۷ روز'],
        'extra_devices' => ['کاربر اضافه', '۲ کاربر'],
        'days_left' => ['روزهایی که قیمت کاربر اضافه برایشان حساب می‌شود و کاربرهای اضافه می‌مانند: روزهای مانده از دوره فعلی سرویس (تا تاریخ اتمام، یا اگر زودتر تمدید شده تا شروع دوره تمدید)، همه مدتش اگر هنوز وصل نشده، یا ۳۰ روز برای سرویس بدون پایان', '۱۸ روز'],
        'unit_price' => ['قیمت هر گیگابایت، هر روز یا هر کاربر', '۳٬۰۰۰ تومان'],
        'tiers' => ['پله‌های قیمت سرویس دلخواه، هر کدام در یک خط (متن «پله قیمت سرویس دلخواه»)', "• از ۱ گیگابایت: ۳٬۰۰۰ تومان\n• از ۵۰ گیگابایت: ۲٬۵۰۰ تومان"],
        'from' => ['شروع یک پله قیمت سرویس دلخواه', '۵۰ گیگابایت'],
        'traffic_price' => ['قیمت حجم سرویس دلخواه، با پله‌ای که حجم در آن است', '۱۲۵٬۰۰۰ تومان'],
        'days_price' => ['قیمت مدت سرویس دلخواه، با پله‌ای که مدت در آن است', '۶۰٬۰۰۰ تومان'],
        'least' => ['کمترین مقدار دلخواه', '۱'],
        'most' => ['بیشترین مقدار دلخواه', '۱۰۰'],
        'typed' => ['متن مقدار دلخواه، یا خالی', "\n\n✏️ برای حجم دلخواه، عددی بین ۱ تا ۱۰۰ گیگابایت بنویسید؛ هر گیگابایت ۳٬۰۰۰ تومان."],
        'restart' => ['متن «زمان تمام‌شده»، یا خالی', "\n\n⏳ زمان این سرویس تمام شده است؛ روزهایی که می‌خرید از اولین اتصال بعدی شما شمرده می‌شود."],
        'discount' => ['تخفیف، با نام و درصدش', 'فروش ویژه نوروز ۲۰٪'],
        'prize' => ['جایزه گردونه، همان‌طور که گردونه نشانش می‌دهد', '۱۰ گیگ حجم'],
        'prizes' => ['جایزه‌های گردونه، هر کدام در یک خط (متن «جایزه گردونه»)', "🎁 ۱۰ گیگ حجم\n🎁 ۵۰ هزار تومان شارژ\n🎁 پوچ"],
        'cost' => ['هزینه و فاصله چرخش‌ها (یکی از دو متن «هزینه گردونه» و «گردونه رایگان»)', "\n\n🎁 چرخیدن رایگان است؛ هر ۲۴ ساعت یک بار می‌توانید بچرخانید."],
        'turn' => ['زمان چرخش بعدی (متن «چرخش بعدی»)، یا خالی وقتی همین حالا می‌شود چرخاند', "\n\n🕒 چرخش بعدی شما: ۲۵ آبان ۱۴۰۵، ۱۸:۳۰ (۵ ساعت دیگر)"],
        'every' => ['فاصله دو چرخش، از تنظیمات گردونه', '۲۴ ساعت'],
        'left' => ['زمان مانده تا چرخش بعدی', '۵ ساعت'],
        'given' => ['آنچه جایزه داد و کجا رفت (یکی از متن‌های «جایزه داده شد»)', '۵۰٬۰۰۰ تومان به کیف پول شما اضافه شد؛ موجودی: ۸۰٬۰۰۰ تومان.'],
        'refund' => ['برگشت هزینه چرخش (متن «برگشت هزینه چرخش»)، یا خالی', "\n💰 هزینه چرخش به کیف پول شما برگشت."],
        'servers' => ['سرورهایی که اکانت تست می‌دهند، هر کدام در یک خط (متن «سرور اکانت تست»)', "🌍 <b>آلمان</b>: ۵۰۰ مگابایت، ۱ روز (از اولین اتصال)\n🌍 <b>هلند</b>: ۱ گیگابایت، ۱۲ ساعت"],
        'hold' => ['اینکه مدت اکانت تست از اولین اتصال شمرده می‌شود (متن «از اولین اتصال»)، یا خالی', ' (از اولین اتصال)'],
        'next_test' => ['زمانی که اکانت تست بعدی ممکن می‌شود', '۲۷ آبان ۱۴۰۵، ۱۸:۳۰'],
        'loyalty_tier' => ['سطح وفاداری مشتری', 'طلایی'],
        'next_tier' => ['سطح وفاداری بعدی', 'الماس'],
        'to_next_tier' => ['مبلغ خریدی که تا سطح بعدی مانده', '۲۵۰٬۰۰۰ تومان'],
        'tier_climb' => ['فاصله تا سطح بعدی (متن «تا سطح بعدی»)، یا خالی در بالاترین سطح', ' — ۲۵۰٬۰۰۰ تومان تا سطح الماس'],
        'tier_discount' => ['درصد تخفیف سطح', '۵٪'],
        'tier_cashback' => ['درصد کش‌بک اضافه سطح', '۲٪'],
        'tier_perks' => ['مزیت‌های سطح، هر کدام در یک خط (متن‌های «تخفیف سطح» و «کش‌بک سطح»)، یا خالی', "\n🏷️ ۵٪ تخفیف روی خریدهای شما\n💸 ۲٪ کش‌بک اضافه از هر پرداخت"],
        'cashback_amount' => ['مبلغ کش‌بک', '۶٬۰۰۰ تومان'],
        'draw_prize' => ['جایزه قرعه‌کشی شبانه', '۵۰٬۰۰۰ تومان شارژ کیف پول'],
    ];

    /**
     * A text's own preview value of a variable whose shared sample (VARIABLES) it never says: an unpaid order's deadline
     * is a time within a day («ساعت ۱۴:۳۰», «فردا ساعت ۱۴:۳۰»: PayDeadline::words()), never a date.
     *
     * @var array<string, array<string, string>>
     */
    public const SAMPLES = [
        BotText::OrderDeadline->value => ['until' => 'ساعت ۱۴:۳۰'],
    ];

    /**
     * The variables the bot fills with Telegram HTML as it is — another text's wording (BotTexts::part()), lines of them,
     * or the shop's own written as the bot texts are (a device's note in «آموزش‌ها») —, never escaped: their samples are HTML too, which the screen's preview shows as the bot would. A plain value
     * that stands in a part's words when there is nothing to say (a planless service's `%plan%`) is not one.
     */
    public const HTML_VARIABLES = [
        'status', 'connection', 'outcome', 'card_holder', 'bank', 'deadline', 'gateway_fee', 'note', 'leftover',
        'devices_from', 'link_change', 'cancelled', 'hint', 'history', 'terms', 'levels', 'picture', 'service', 'rated',
        'messages', 'reopens', 'kept', 'tiers', 'typed', 'restart', 'prizes', 'cost', 'turn', 'given', 'refund',
        'servers', 'hold', 'tier_climb', 'tier_perks', 'platform_note', 'configs', 'credentials',
    ];

    /** What `%price%` means on a plan's button and its details: the customer's own price. */
    private const PLAN_PRICE = 'قیمت پلن برای این مشتری: قیمت خرید اول اگر هنوز سرویسی نخریده، یا قیمت نماینده اگر نماینده یا همکار است، و بعد از بیشترین تخفیف خودکار او (فروش ویژه، تخفیف اختصاصی یا سطح وفاداری)';

    /** What every text about one service is filled with (Notifications\ServiceCard::values()). */
    private const SERVICE = ['client', 'plan', 'server', 'duration', 'expires', 'traffic', 'remaining', 'subscription'];

    /**
     * What a text handing over a service's configs is filled with (Notifications\ServiceCard): the service's values but
     * its link — such a text is sent for a server delivering configs alone, which gives the customer no link —, and its
     * configs.
     */
    private const CONFIGS_SERVICE = ['client', 'plan', 'server', 'duration', 'expires', 'traffic', 'remaining', 'configs'];

    /**
     * And one handing over the username and password the customer signs in with, for a server delivering them alone: the
     * service's values but its link, and them.
     */
    private const CREDENTIALS_SERVICE = ['client', 'plan', 'server', 'duration', 'expires', 'traffic', 'remaining', 'credentials'];

    /** The groups only the main bot says: an agent's bot has no agency of its own (MainMenu::absent()). */
    private const MAIN_BOT_ONLY = ['agency'];

    /**
     * And the texts of other groups only the main bot says: an agent's credit is on their wallet with the main bot, and
     * only the main shop takes services by their link (ServiceClaims) and has the custom builder (CustomServices).
     */
    private const MAIN_BOT_ONLY_TEXTS = [
        BotText::WalletCredit,
        BotText::CustomButton,
        BotText::CustomTraffic,
        BotText::CustomTrafficButton,
        BotText::CustomDays,
        BotText::CustomDaysButton,
        BotText::CustomTier,
        BotText::CustomServer,
        BotText::CustomCheckout,
        BotText::CustomTrafficInvalid,
        BotText::CustomDaysInvalid,
        BotText::CustomUnavailable,
        BotText::CustomPlanName,
        BotText::CustomRenewButton,
        BotText::CustomRenewTraffic,
        BotText::CustomRenewDays,
        // Only the main shop has services without a plan (added by their link, or built).
        BotText::RenewPickPlan,
        BotText::RenewCategoryPlans,
        BotText::RenewNoPlans,
        BotText::NoPlanName,
        BotText::ClaimButton,
        BotText::ClaimPrompt,
        BotText::ClaimAdded,
        BotText::ClaimOff,
        BotText::ClaimNotALink,
        BotText::ClaimNotFound,
        BotText::ClaimTaken,
        BotText::ClaimYours,
        BotText::ClaimNoLink,
        BotText::ClaimUnavailable,
        BotText::ClaimWait,
    ];

    /** The texts only an agent's bot says: the main shop's selling is never suspended (Bot::sells()). */
    private const AGENT_BOT_ONLY_TEXTS = [BotText::SellingPaused];

    /**
     * U+200E LEFT-TO-RIGHT MARK, put before a command or a handle in a default text («/menu», «@BotFather») and before a
     * row's number after Persian words («سفارش #142»): in a Persian line the «/» or «@» would go to the far side
     * («menu/»), and the «#» after the number («142#»). Never where no word comes before it on its line (a ticket's
     * button, which reads right as it is): the line takes the direction of its first letter, and the mark would be it.
     * Every Telegram client knows the mark; it is never seen.
     */
    private const LRM = "\u{200E}";

    /**
     * U+200F RIGHT-TO-LEFT MARK, put at the start of a line that starts with a flag («🇺🇳 لوکیشن»): a flag's letters are
     * left to right, and the line would take their direction.
     */
    private const RLM = "\u{200F}";

    /** @var array<string, TextSpec>|null */
    private static ?array $specs = null;

    public static function spec(BotText $text): TextSpec
    {
        return (self::$specs ??= self::build())[$text->value] ?? throw new \LogicException("The catalog does not describe the bot text \"{$text->value}\".");
    }

    /** @return array<string, string> The screen's groups the current bot says, in its order (GROUPS). */
    public static function groups(): array
    {
        return CurrentBot::isMain() ? self::GROUPS : array_diff_key(self::GROUPS, array_flip(self::MAIN_BOT_ONLY));
    }

    /** Whether the current bot ever says the text — what its «متن‌های ربات» screen lists and lets be reworded. */
    public static function says(BotText $text): bool
    {
        return array_key_exists(self::spec($text)->group, self::groups())
            && (CurrentBot::isMain() ? !in_array($text, self::AGENT_BOT_ONLY_TEXTS, true) : !in_array($text, self::MAIN_BOT_ONLY_TEXTS, true));
    }

    /** @return array<string, TextSpec> Every text's spec, by its key, each in the group whose method declares it. */
    private static function build(): array
    {
        $groups = [
            'general' => self::general(),
            'gates' => self::gates(),
            'shop' => self::shop(),
            'checkout' => self::checkout(),
            'delivery' => self::delivery(),
            'services' => self::services(),
            'service' => self::service(),
            'rotation' => self::rotation(),
            'support_actions' => self::supportActions(),
            'renewal' => self::renewal(),
            'extras' => self::extras(),
            'reminders' => self::reminders(),
            'wallet' => self::wallet(),
            'referral' => self::referral(),
            'agency' => self::agency(),
            'account' => self::account(),
            'support' => self::support(),
            'gift_codes' => self::giftCodes(),
            'wheel' => self::wheel(),
            'test_accounts' => self::testAccounts(),
            'loyalty' => self::loyalty(),
        ];

        $specs = [];
        foreach ($groups as $group => $drafts) {
            foreach ($drafts as $key => $draft) {
                $specs[$key] = new TextSpec($group, ...$draft);
            }
        }

        return $specs;
    }

    /** @return array<string, Draft> */
    private static function general(): array
    {
        return [
            BotText::Welcome->value => self::message('خوش‌آمدگویی', 'وقتی مشتری ربات را استارت می‌کند و در تلگرام نام دارد؛ منوی اصلی همراه آن می‌آید.', "سلام %name% 👋\nخوش آمدید! یکی از گزینه‌های زیر را انتخاب کنید.", self::vars('name')),
            BotText::WelcomeNameless->value => self::message('خوش‌آمدگویی بدون نام', 'همان خوش‌آمدگویی، برای حسابی که در تلگرام نامی ندارد.', "سلام 👋\nخوش آمدید! یکی از گزینه‌های زیر را انتخاب کنید."),
            BotText::MenuPrompt->value => self::message('همراه منوی اصلی', 'متنی که منوی اصلی همراه آن دوباره فرستاده می‌شود.', 'یکی از گزینه‌های زیر را انتخاب کنید:'),
            BotText::Unknown->value => self::message('پیام نامفهوم', 'وقتی مشتری چیزی می‌فرستد که ربات برایش پاسخی ندارد؛ منوی اصلی همراه آن می‌آید.', 'متوجه نشدم. لطفا از منوی زیر استفاده کنید.'),
            BotText::Error->value => self::popup('خطای ربات', 'وقتی در پاسخ به مشتری خطایی پیش می‌آید؛ به صورت پیام یا اعلان کوتاه.', 'مشکلی پیش آمد. لطفا کمی بعد دوباره تلاش کنید.'),
            BotText::Banned->value => self::popup('حساب مسدود', 'پاسخ ربات به هر پیام یا دکمه مشتری مسدودشده.', 'حساب شما مسدود شده است. اگر فکر می‌کنید اشتباهی رخ داده با پشتیبانی تماس بگیرید.'),
            BotText::BotOff->value => self::popup('ربات خاموش', 'وقتی ربات از تنظیمات ربات خاموش است؛ مشتری به جای هر پاسخی همین را می‌بیند.', '⛔️ ربات فعلا غیرفعال است. لطفا کمی بعد دوباره سر بزنید.'),
            BotText::Tutorial->value => self::message('آموزش', 'صفحه «آموزش» منوی اصلی، بالای دکمه دستگاه‌ها؛ دستگاه‌ها و آموزش هر برنامه در «آموزش‌ها» ساخته می‌شوند.', '📚 <b>آموزش اتصال</b>

دستگاه خود را انتخاب کنید تا برنامه‌های مناسب آن و آموزش قدم به قدم هر کدام را ببینید. لینک اشتراک هر سرویس در «سرویس‌های من» است.

اگر سوالی دارید یا وصل نشدید، از «پشتیبانی» تیکت بفرستید؛ پاسخ همین‌جا به شما می‌رسد.'),
            BotText::TutorialPlatform->value => self::message('برنامه‌های یک دستگاه', 'بعد از انتخاب یک دستگاه در «آموزش»، بالای دکمه برنامه‌های آن؛ برنامه پیشنهادی با ⭐ نشان داده می‌شود و هر دکمه آموزش همان برنامه را می‌فرستد.', '<b>%platform%</b>%platform_note%

یک برنامه انتخاب کنید تا آموزش نصب و اتصال آن را ببینید:', self::vars('platform', 'platform_note')),
            BotText::TutorialGone->value => self::popup('آموزش دیگر نیست', 'اعلان وقتی مشتری دکمه دستگاه یا برنامه‌ای را از صفحه‌ای قدیمی می‌زند که از آن پس حذف یا خاموش شده است؛ فهرست آن لحظه به جای آن صفحه نشان داده می‌شود.', 'این آموزش دیگر در دسترس نیست.'),
            BotText::TutorialSending->value => self::popup('در حال فرستادن آموزش', 'اعلان کوتاه وقتی مشتری در «آموزش» دکمه یک برنامه را می‌زند، تا رسانه‌ها و متن آموزش برسند (بار اول، ویدیوی بزرگ کمی طول می‌کشد)؛ اگر تا تمام شدن فرستادن دوباره بزند، همین را می‌بیند و آموزش دوباره فرستاده نمی‌شود.', '⏳ در حال فرستادن آموزش…'),
            BotText::Cancel->value => self::button('دکمه انصراف', 'زیر پرسش تغییر لینک و پرسش انتقال سرویس؛ کارت پیش‌نویس ارسال همگانی، که فقط مدیرهای ربات می‌بینند، هم همین دکمه را دارد.', '❌ انصراف'),
            BotText::Back->value => self::button('دکمه بازگشت', 'دکمه بازگشت زیر صفحه‌های ربات.', '⬅️ بازگشت'),
            BotText::AppScreen->value => self::message('اپلیکیشن فروشگاه', 'بعد از دکمه «اپلیکیشن» منوی اصلی، وقتی منو پایین صفحه است (در منوی شیشه‌ای همان دکمه اپلیکیشن را باز می‌کند)؛ دکمه باز کردن اپلیکیشن زیر آن می‌آید.', '📱 <b>اپلیکیشن فروشگاه</b>

خرید، سرویس‌ها و کیف پول شما در اپلیکیشن فروشگاه، همین‌جا داخل تلگرام. روی دکمه زیر بزنید تا باز شود.'),
            BotText::AppButton->value => self::button('دکمه باز کردن اپلیکیشن', 'زیر صفحه اپلیکیشن فروشگاه؛ اپلیکیشن را داخل تلگرام باز می‌کند.', '📱 باز کردن اپلیکیشن'),
            BotText::AppUnavailable->value => self::message('اپلیکیشن در دسترس نیست', 'وقتی مشتری دکمه «اپلیکیشن» منوی اصلی را می‌زند ولی اپلیکیشن فروشگاه همان موقع خاموش است یا باز نمی‌شود.', 'اپلیکیشن فروشگاه فعلا در دسترس نیست؛ همه کارها از منوی ربات هم انجام می‌شود.'),
        ];
    }

    /** @return array<string, Draft> */
    private static function gates(): array
    {
        return [
            BotText::PhonePrompt->value => self::message('درخواست شماره موبایل', 'وقتی تایید شماره موبایل روشن است و محدوده‌اش «کل ربات» است و مشتری هنوز شماره‌اش را نفرستاده؛ تا شماره نرسد، به هر پیامی همین جواب داده می‌شود.', '📱 برای استفاده از ربات باید شماره موبایل خود را تایید کنید.
روی دکمه زیر بزنید تا شماره‌تان از تلگرام ارسال شود؛ لازم نیست چیزی تایپ کنید.'),
            BotText::PhoneNeeded->value => self::message('درخواست شماره پیش از کار', 'وقتی تایید شماره موبایل روشن است و محدوده‌اش «فقط موقع این کارها» است و مشتری بدون شماره تاییدشده یکی از همان کارها را انجام می‌دهد: خرید، تمدید یا حجم، زمان و کاربر اضافه، اکانت تست، یا پرداخت کارت به کارت. کاری انجام نمی‌شود؛ بعد از ارسال شماره منو می‌آید و مشتری دوباره امتحان می‌کند.', '📱 برای ادامه، شماره موبایل خود را با دکمه زیر بفرستید؛ بعد دوباره امتحان کنید.'),
            BotText::PhoneButton->value => self::button('دکمه ارسال شماره', 'دکمه‌ای که شماره تلگرام مشتری را می‌فرستد.', '📱 ارسال شماره موبایل'),
            BotText::PhoneNotYours->value => self::message('شماره متعلق به دیگری', 'وقتی مشتری شماره حساب دیگری را می‌فرستد.', 'این شماره متعلق به حساب تلگرام شما نیست. لطفا از دکمه زیر استفاده کنید تا شماره خودتان ارسال شود.'),
            BotText::PhoneNotIranian->value => self::message('فقط شماره ایران', 'وقتی «فقط شماره‌های ایران» در تنظیمات ربات روشن است و مشتری شماره کشور دیگری را می‌فرستد — یا شماره‌ای که از قبل دارد ایرانی نیست و ربات شماره را از او می‌خواهد. شماره پذیرفته نمی‌شود و دکمه ارسال شماره دوباره می‌آید.', '📵 این ربات فقط شماره‌های ایران (' . self::LRM . '+98) را می‌پذیرد. اگر حساب تلگرامتان با شماره ایرانی است، با دکمه زیر بفرستید؛ وگرنه با پشتیبانی تماس بگیرید.'),
            BotText::PhoneVerified->value => self::message('تایید شماره', 'بعد از اینکه شماره مشتری تایید شد؛ و وقتی مشتری با شماره تاییدشده شماره خودش را دوباره می‌فرستد، مثلا از اپلیکیشن فروشگاه.', '✅ شماره شما تایید شد.'),
            BotText::PhoneNotNeeded->value => self::message('شماره لازم نیست', 'وقتی مشتری شماره‌ای می‌فرستد که ربات نخواسته است: تایید شماره موبایل خاموش است، مشتری از آن معاف است، یا شماره شخص دیگری است؛ شماره ذخیره نمی‌شود و ربات در همان مرحله‌ای که بود می‌ماند.', '📱 ربات به این شماره نیازی ندارد و آن را ذخیره نکرد.'),
            BotText::JoinPrompt->value => self::message('درخواست عضویت', 'وقتی عضویت در کانال‌ها لازم است؛ دکمه هر کانال و «عضو شدم» زیر آن می‌آید.', '📢 برای استفاده از ربات ابتدا در کانال‌های زیر عضو شوید و بعد روی «عضو شدم» بزنید:'),
            BotText::JoinButton->value => self::button('دکمه «عضو شدم»', 'زیر درخواست عضویت، برای بررسی دوباره.', '✅ عضو شدم'),
            BotText::JoinChannel->value => self::button('دکمه کانال', 'زیر درخواست عضویت، یک دکمه برای هر کانالی که مشتری هنوز عضو آن نیست.', '📢 %title%', self::vars('title'), ['title']),
            BotText::JoinStillMissing->value => self::popup('هنوز عضو نیست', 'اعلان وقتی مشتری «عضو شدم» را می‌زند ولی هنوز عضو یکی از کانال‌ها نیست.', 'هنوز عضو «%title%» نشده‌اید.', self::vars('title')),
            BotText::JoinDone->value => self::popup('تایید عضویت', 'اعلان کوتاه بعد از اینکه عضویت مشتری تایید شد.', '✅ عضویت شما تایید شد.'),
        ];
    }

    /** @return array<string, Draft> */
    private static function shop(): array
    {
        return [
            BotText::CategoriesTitle->value => self::message('انتخاب دسته', 'بالای دکمه‌های دسته‌ها در «خرید اشتراک».', 'یک دسته انتخاب کنید:'),
            BotText::CategoryOther->value => self::button('دسته «سایر پلن‌ها»', 'نام دسته پلن‌هایی که دسته‌ای ندارند.', 'سایر پلن‌ها'),
            BotText::CategoryEmpty->value => self::message('دسته خالی', 'وقتی دسته‌ای باز می‌شود که پلن قابل فروشی ندارد.', 'در دسته «%category%» فعلا پلنی برای فروش نیست.', self::vars('category')),
            BotText::PlansTitle->value => self::message('انتخاب پلن', 'بالای دکمه‌های پلن‌ها.', 'یک پلن انتخاب کنید:'),
            BotText::PlansEmpty->value => self::message('پلنی نیست', 'وقتی هیچ پلنی برای فروش نیست.', 'در حال حاضر پلنی موجود نیست. لطفا بعدا مراجعه کنید.'),
            BotText::SellingPaused->value => self::message('فروش متوقف است', 'وقتی فروش این ربات از طرف فروشگاه اصلی متوقف شده است: به جای لیست پلن‌ها، و به خرید، تمدید، حجم، زمان و کاربر اضافه، شارژ کیف پول و اکانت تست.', '🛑 فعلا خرید، تمدید و اکانت تست در این ربات ممکن نیست.
سرویس‌های فعلی شما مثل قبل کار می‌کنند؛ برای اطلاعات بیشتر با پشتیبانی در تماس باشید.'),
            BotText::CategoryPlans->value => self::message('انتخاب پلن در دسته', 'بالای دکمه‌های پلن‌های یک دسته.', '<b>%category%</b>

یک پلن انتخاب کنید:', self::vars('category')),
            BotText::PlanButton->value => self::button('دکمه پلن', 'هر پلن در لیست پلن‌ها — و در انتخاب پلن تمدید سرویسی که پلن ندارد — یک دکمه است.', '%plan% — %traffic% / %duration% — %price%', self::vars('plan', 'traffic', 'duration', 'price', traffic: 'حجم پلن', duration: 'مدت پلن', price: self::PLAN_PRICE . '؛ در انتخاب پلن تمدید، قیمت تمدید با همان پلن'), ['plan']),
            BotText::CustomButton->value => self::button('دکمه ساخت سرویس دلخواه', 'زیر پلن‌ها (یا دسته‌ها) در «خرید اشتراک»، وقتی سرویس دلخواه روشن است و سروری برای آن در دسترس است.', '🛠 ساخت سرویس دلخواه'),
            BotText::CustomTraffic->value => self::message('سرویس دلخواه: انتخاب حجم', 'بعد از دکمه ساخت سرویس دلخواه؛ دکمه حجم‌های پیشنهادی زیر آن می‌آید و مشتری عدد دلخواهش را هم می‌تواند بنویسد.', '🛠 <b>ساخت سرویس دلخواه</b>

حجم سرویس را انتخاب کنید، یا عددی بین %least% تا %most% گیگابایت بنویسید.

💰 قیمت هر گیگابایت:
%tiers%', self::vars('least', 'most', 'tiers', least: 'کمترین حجم سرویس دلخواه', most: 'بیشترین حجم سرویس دلخواه')),
            BotText::CustomTrafficButton->value => self::button('دکمه حجم سرویس دلخواه', 'یک دکمه برای هر حجم پیشنهادی سرویس دلخواه.', '%traffic%', self::vars('traffic', traffic: 'حجم پیشنهادی'), ['traffic']),
            BotText::CustomDays->value => self::message('سرویس دلخواه: انتخاب مدت', 'بعد از انتخاب حجم؛ دکمه زمان‌های پیشنهادی زیر آن می‌آید و مشتری عدد دلخواهش را هم می‌تواند بنویسد.', '🛠 <b>ساخت سرویس دلخواه</b>

🗜️ حجم: %traffic%

مدت سرویس را انتخاب کنید، یا عددی بین %least% تا %most% روز بنویسید.

💰 قیمت هر روز:
%tiers%', self::vars('traffic', 'least', 'most', 'tiers', traffic: 'حجمی که مشتری انتخاب کرد', least: 'کمترین روز سرویس دلخواه', most: 'بیشترین روز سرویس دلخواه')),
            BotText::CustomDaysButton->value => self::button('دکمه مدت سرویس دلخواه', 'یک دکمه برای هر زمان پیشنهادی سرویس دلخواه.', '%duration%', self::vars('duration', duration: 'زمان پیشنهادی'), ['duration']),
            BotText::CustomTier->value => self::part('پله قیمت سرویس دلخواه', 'یک خط برای هر پله قیمت، در %tiers% انتخاب حجم و انتخاب مدت؛ همه حجم (یا همه روزها) با قیمت پله‌ای حساب می‌شود که در آن است.', '• از %from%: %unit_price%', self::vars('from', 'unit_price', unit_price: 'قیمت هر گیگابایت یا هر روز در این پله')),
            BotText::CustomServer->value => self::message('سرویس دلخواه: انتخاب سرور', 'بعد از انتخاب مدت، وقتی سرویس دلخواه روی چند سرور ساخته می‌شود؛ یک دکمه برای هر سرور زیر آن می‌آید.', '🛠 <b>ساخت سرویس دلخواه</b>

🗜️ حجم: %traffic%
⏳ مدت: %duration%

سرور را انتخاب کنید:', self::vars('traffic', 'duration', traffic: 'حجمی که مشتری انتخاب کرد', duration: 'مدتی که مشتری انتخاب کرد')),
            BotText::CustomCheckout->value => self::message('صفحه پرداخت سرویس دلخواه', 'بعد از انتخاب سرور؛ دکمه روش‌های پرداخت زیر آن می‌آید. سفارش وقتی ثبت می‌شود که مشتری روش پرداخت را انتخاب کند.', '🧾 <b>سرویس دلخواه</b>

🗜️ حجم: %traffic% — %traffic_price%
⏳ مدت: %duration% — %days_price%
👥 تعداد کاربر: %devices%
🌍 سرور: %server%
مبلغ: <b>%amount%</b>

روش پرداخت را انتخاب کنید:', self::vars('traffic', 'traffic_price', 'duration', 'days_price', 'devices', 'server', 'amount', traffic: 'حجم سرویس', duration: 'مدت سرویس', devices: 'تعداد کاربر هم‌زمان سرویس دلخواه، از تنظیمات آن', amount: 'مبلغ سفارش، بعد از تخفیف‌ها')),
            BotText::CustomTrafficInvalid->value => self::message('حجم دلخواه نامعتبر', 'وقتی مشتری برای سرویس دلخواه (یا تمدید با آن) عددی بیرون از کمترین و بیشترین حجم می‌نویسد.', self::outside(CustomQuantity::Traffic), self::vars('least', 'most', least: 'کمترین حجم سرویس دلخواه', most: 'بیشترین حجم سرویس دلخواه')),
            BotText::CustomDaysInvalid->value => self::message('مدت دلخواه نامعتبر', 'وقتی مشتری برای سرویس دلخواه (یا تمدید با آن) عددی بیرون از کمترین و بیشترین روز می‌نویسد.', self::outside(CustomQuantity::Days), self::vars('least', 'most', least: 'کمترین روز سرویس دلخواه', most: 'بیشترین روز سرویس دلخواه')),
            BotText::CustomUnavailable->value => self::message('سرویس دلخواه در دسترس نیست', 'وقتی سرویس دلخواه خاموش شده، یا سروری برای آن در دسترس نیست — در خرید، و در تمدید با سرویس دلخواه.', CustomServices::OFF . ' لطفا بعدا دوباره تلاش کنید.'),
            BotText::CustomPlanName->value => self::part('نام سرویس دلخواه', 'مقدار %plan% برای سرویسی که مشتری با «ساخت سرویس دلخواه» خریده است: در صفحه سرویس و پیام‌های آن.', 'سرویس دلخواه'),
            BotText::CustomRenewButton->value => self::button('دکمه تمدید با سرویس دلخواه', 'زیر پلن‌ها در انتخاب پلن تمدید سرویسی که پلن ندارد، وقتی سرویس دلخواه روشن است و سروری برای آن در دسترس است — تنها، وقتی پلنی روی سرور آن سرویس فروخته نمی‌شود. مشتری حجم و مدت تمدید را خودش انتخاب می‌کند و سرویس بعد از تمدید هم پلن ندارد.', '🛠 تمدید با سرویس دلخواه'),
            BotText::CustomRenewTraffic->value => self::message('تمدید با سرویس دلخواه: انتخاب حجم', 'بعد از دکمه تمدید با سرویس دلخواه؛ دکمه حجم‌های پیشنهادی زیر آن می‌آید و مشتری عدد دلخواهش را هم می‌تواند بنویسد.', '♻️ <b>تمدید سرویس</b> <code>%client%</code> با سرویس دلخواه

حجم تمدید را انتخاب کنید، یا عددی بین %least% تا %most% گیگابایت بنویسید.

💰 قیمت هر گیگابایت:
%tiers%', self::vars('client', 'least', 'most', 'tiers', least: 'کمترین حجم سرویس دلخواه', most: 'بیشترین حجم سرویس دلخواه')),
            BotText::CustomRenewDays->value => self::message('تمدید با سرویس دلخواه: انتخاب مدت', 'بعد از انتخاب حجم تمدید؛ دکمه زمان‌های پیشنهادی زیر آن می‌آید و مشتری عدد دلخواهش را هم می‌تواند بنویسد. بعد از آن صفحه پرداخت تمدید می‌آید.', '♻️ <b>تمدید سرویس</b> <code>%client%</code> با سرویس دلخواه

🗜️ حجم: %traffic%

مدت تمدید را انتخاب کنید، یا عددی بین %least% تا %most% روز بنویسید.

💰 قیمت هر روز:
%tiers%', self::vars('client', 'traffic', 'least', 'most', 'tiers', traffic: 'حجمی که مشتری انتخاب کرد', least: 'کمترین روز سرویس دلخواه', most: 'بیشترین روز سرویس دلخواه')),
            BotText::PlanDetails->value => self::message('جزئیات پلن', 'بعد از انتخاب پلن؛ «انتخاب سرور» یا «سروری در دسترس نیست» زیر آن می‌آید.', '<b>%plan%</b>%description%

🗜️ حجم سرویس: %traffic%
⏳ مدت: %duration%
👥 تعداد کاربر: %devices%
💰 قیمت: <b>%price%</b>', self::vars('plan', 'description', 'traffic', 'duration', 'devices', 'price', traffic: 'حجم پلن', duration: 'مدت پلن', price: self::PLAN_PRICE)),
            BotText::PlanFirstPurchase->value => self::part('قیمت خرید اول', 'زیر جزئیات پلنی که قیمت خرید اول دارد، برای مشتری‌ای که هنوز سرویسی نخریده است؛ قیمت جزئیات همان قیمت خرید اول است.', '🎁 این قیمت ویژه اولین خرید شماست؛ قیمت عادی این پلن %regular% است.', self::vars('regular')),
            BotText::PlanAgentPrice->value => self::part('قیمت نماینده', 'زیر جزئیات پلنی که قیمت نماینده دارد، برای نماینده‌ها و مشتری‌های گروه‌های همکار؛ قیمت جزئیات همان قیمت نماینده است.', '🤝 این قیمت ویژه نمایندگان و همکاران است؛ قیمت عادی این پلن %regular% است.', self::vars('regular')),
            BotText::PlanSale->value => self::part('فروش ویژه پلن', 'زیر جزئیات پلنی که فروش ویژه‌ای روی آن است، وقتی تخفیف آن از تخفیف‌های خودکار دیگر مشتری بیشتر است؛ قیمت جزئیات بعد از این تخفیف است.', '🔥 %discount% — قیمت بدون این تخفیف: %regular%', self::vars('discount', 'regular', discount: 'نام فروش ویژه و درصد آن', regular: 'قیمت پلن برای این مشتری پیش از این تخفیف')),
            BotText::PlanPersonalDiscount->value => self::part('تخفیف اختصاصی مشتری', 'زیر جزئیات پلن برای مشتری‌ای که پشتیبانی برایش تخفیف اختصاصی گذاشته است، وقتی از تخفیف‌های خودکار دیگر بیشتر است؛ قیمت جزئیات بعد از این تخفیف است.', '🎯 %discount% — قیمت بدون این تخفیف: %regular%', self::vars('discount', 'regular', discount: 'تخفیف اختصاصی مشتری و درصد آن', regular: 'قیمت پلن برای این مشتری پیش از این تخفیف')),
            BotText::PlanTierDiscount->value => self::part('تخفیف سطح وفاداری', 'زیر جزئیات پلن برای مشتری‌ای که سطح وفاداری‌اش تخفیف دارد، وقتی از تخفیف‌های خودکار دیگر بیشتر است؛ قیمت جزئیات بعد از این تخفیف است.', '⭐ تخفیف %discount% — قیمت بدون این تخفیف: %regular%', self::vars('discount', 'regular', discount: 'سطح وفاداری مشتری و درصد تخفیف آن', regular: 'قیمت پلن برای این مشتری پیش از این تخفیف')),
            BotText::PlanPickServer->value => self::part('انتخاب سرور', 'زیر جزئیات پلن، بالای دکمه‌های سرورها.', 'سرور را انتخاب کنید:'),
            BotText::ServerButton->value => self::button('دکمه سرور', 'زیر جزئیات پلن، صفحه اکانت تست و مرحله سرور سرویس دلخواه، یک دکمه برای هر سرور، به رنگ و جای دکمه‌ای که برای آن سرور تعیین شده است.', '🌍 %server%', self::vars('server'), ['server']),
            BotText::PlanNoServer->value => self::message('سروری در دسترس نیست', 'وقتی هیچ سرور این پلن فعلا قابل فروش نیست.', 'در حال حاضر سروری برای این پلن در دسترس نیست. لطفا بعدا دوباره تلاش کنید.'),
            BotText::PlanGone->value => self::message('پلن دیگر فروخته نمی‌شود', 'وقتی پلنی که مشتری انتخاب کرده دیگر فروخته نمی‌شود.', 'این پلن دیگر در دسترس نیست.'),
        ];
    }

    /** @return array<string, Draft> */
    private static function checkout(): array
    {
        return [
            BotText::Checkout->value => self::message('صفحه پرداخت', 'بعد از انتخاب سرور؛ دکمه روش‌های پرداخت زیر آن می‌آید. سفارش وقتی ثبت می‌شود که مشتری روش پرداخت را انتخاب کند.', '🧾 <b>خرید اشتراک</b>

پلن: %plan%
سرور: %server%
مبلغ: <b>%amount%</b>

روش پرداخت را انتخاب کنید:', self::vars('plan', 'server') + ['amount' => 'مبلغ سفارش']),
            BotText::TopupCheckout->value => self::message('صفحه پرداخت شارژ کیف پول', 'همان صفحه پرداخت، برای شارژ کیف پول.', '🧾 <b>شارژ کیف پول</b>

مبلغ: <b>%amount%</b>

روش پرداخت را انتخاب کنید:', ['amount' => 'مبلغ شارژ']),
            BotText::CheckoutNoGateway->value => self::message('روش پرداختی فعال نیست', 'وقتی هیچ روش پرداختی فعال نیست.', 'هیچ روش پرداختی فعال نیست. لطفا با پشتیبانی تماس بگیرید.'),
            BotText::CheckoutNoMethodForAmount->value => self::message('روش پرداختی برای این مبلغ نیست', 'زیر صفحه پرداخت، وقتی روش پرداخت فعالی هست اما هیچ کدام این مبلغ را نمی‌پذیرد: بیرون از کمترین و بیشترین مبلغ هر روش است، یا کارت‌های روش کارت به کارت سقف روزانه‌شان پر شده است.', 'برای این مبلغ روش پرداختی نیست؛ مبلغ دیگری انتخاب کنید یا با پشتیبانی تماس بگیرید.'),
            BotText::CheckoutMethodBlocked->value => self::popup('روش پرداخت برای مشتری بسته است', 'اعلان وقتی مشتری روشی را انتخاب می‌کند که پشتیبانی آن را برای او مسدود کرده است (لیست سیاه همان روش پرداخت)، مثلا با دکمه صفحه پرداختی که پیش از مسدود شدن باز کرده بود؛ چیزی سفارش داده نمی‌شود و صفحه پرداخت بدون آن روش دوباره می‌آید. روش مسدود در صفحه پرداخت او نشان داده نمی‌شود.', '⛔️ این روش پرداخت برای شما فعال نیست؛ روش دیگری انتخاب کنید یا به پشتیبانی پیام دهید.'),
            BotText::CheckoutFree->value => self::button('دکمه دریافت رایگان', 'در صفحه پرداخت پلن رایگان (قیمت صفر)، به جای دکمه‌های روش پرداخت؛ سرویس بدون پرداخت تحویل می‌شود.', '🎁 دریافت رایگان'),
            BotText::CheckoutPlanNote->value => self::part('یادداشت پیش‌فاکتور پلن', 'زیر صفحه پرداخت پلنی که یادداشت پیش‌فاکتور دارد (فرم پلن)، چه خرید و چه تمدید، درست بالای دکمه‌های روش پرداخت.', '📌 %plan_note%', self::vars('plan_note')),
            BotText::CheckoutDiscount->value => self::part('خط تخفیف', 'زیر صفحه پرداخت خرید، تمدید، حجم، زمان یا کاربر اضافه، یک خط برای هر تخفیفی که روی مبلغ آمده است: تخفیف خودکار (فروش ویژه، تخفیف اختصاصی یا سطح وفاداری) و کد تخفیف.', '🏷 %discount%: %amount% تخفیف', self::vars('discount', 'amount', discount: 'تخفیف، با نام و درصدش، یا کد تخفیف', amount: 'مبلغی که این تخفیف کم کرد')),
            BotText::CheckoutBeforeDiscount->value => self::part('مبلغ پیش از تخفیف', 'زیر خط‌های تخفیف صفحه پرداخت؛ مبلغ صفحه پرداخت بعد از همه تخفیف‌هاست.', 'مبلغ پیش از تخفیف: <s>%regular%</s>', self::vars('regular', regular: 'مبلغ پیش از تخفیف‌ها')),
            BotText::CheckoutName->value => self::part('نام کاربری سرویس', 'زیر صفحه پرداخت خرید، وقتی فروشگاه انتخاب نام کاربری سرویس را به مشتری داده (تنظیمات ربات › نام کاربری سرویس) و مشتری نامی گرفته (رندوم) یا نوشته (دلخواه) است.', '📝 نام کاربری سرویس: <code>%client%</code>', self::vars('client', client: 'نامی که مشتری گرفته یا نوشته است')),
            BotText::CheckoutNamePattern->value => self::part('نام کاربری ترتیبی', 'به جای «نام کاربری سرویس» زیر صفحه پرداخت خرید، وقتی مشتری نامی انتخاب نکرده و سرویس با الگوی فروشگاه نام می‌گیرد.', '📝 نام کاربری سرویس: ترتیبی؛ با دکمه‌های زیر می‌توانید نام دیگری انتخاب کنید.'),
            BotText::CheckoutNameSequential->value => self::button('دکمه نام ترتیبی', 'زیر صفحه پرداخت خرید، وقتی فروشگاه انتخاب نام کاربری سرویس را به مشتری داده است؛ سرویس با الگوی فروشگاه نام می‌گیرد.', '🔢 ترتیبی'),
            BotText::CheckoutNameRandom->value => self::button('دکمه نام رندوم', 'زیر صفحه پرداخت خرید، وقتی نام رندوم روشن است؛ هر بار زدن آن یک نام تصادفی تازه می‌دهد.', '🎲 رندوم'),
            BotText::CheckoutNameCustom->value => self::button('دکمه نام دلخواه', 'زیر صفحه پرداخت خرید، وقتی نام دلخواه روشن است؛ مشتری با آن نام کاربری سرویسش را می‌نویسد.', '✏️ دلخواه'),
            BotText::CheckoutNameAsk->value => self::message('درخواست نام دلخواه', 'بعد از دکمه «دلخواه»؛ پیام بعدی مشتری نام کاربری سرویس اوست.', '✏️ نام کاربری دلخواه سرویس را بفرستید.

بین ۳ تا ۳۲ کاراکتر، فقط حروف و رقم انگلیسی، _ و -.'),
            BotText::CheckoutNameRefused->value => self::message('نام دلخواه پذیرفته نشد', 'وقتی نامی که مشتری نوشته پذیرفته نمی‌شود (کاراکتر نادرست، یا نامی که روی آن سرور گرفته شده است)؛ ربات منتظر نام دیگری می‌ماند و دکمه «بازگشت» به صفحه پرداخت برمی‌گردد.', '⛔️ %reason%

نام دیگری بفرستید، یا به صفحه پرداخت برگردید.', self::vars('reason', reason: 'چرا نام پذیرفته نشد')),
            BotText::DiscountCodeButton->value => self::button('دکمه کد تخفیف', 'زیر صفحه پرداخت خرید، تمدید، حجم، زمان یا کاربر اضافه؛ مشتری با آن کد تخفیفش را می‌فرستد.', '🏷 کد تخفیف دارم'),
            BotText::DiscountCodeRemove->value => self::button('دکمه حذف کد تخفیف', 'زیر صفحه پرداختی که کد تخفیف روی آن آمده است، به جای «کد تخفیف دارم».', '❌ حذف کد تخفیف'),
            BotText::DiscountCodeAsk->value => self::message('درخواست کد تخفیف', 'بعد از دکمه «کد تخفیف دارم»؛ پیام بعدی مشتری کد تخفیف اوست.', '🏷 کد تخفیف خود را بفرستید.

حروف کوچک و بزرگ فرقی ندارد.'),
            BotText::DiscountCodeRefused->value => self::message('کد تخفیف پذیرفته نشد', 'وقتی کدی که مشتری فرستاده برای این خرید معتبر نیست؛ ربات منتظر کد دیگری می‌ماند و دکمه «بازگشت» به صفحه پرداخت برمی‌گردد.', '⛔️ %reason%

کد دیگری بفرستید، یا به صفحه پرداخت برگردید.', self::vars('reason', reason: 'چرا کد پذیرفته نشد')),
            BotText::DiscountCodeDropped->value => self::part('کد تخفیف برداشته شد', 'زیر صفحه پرداخت، وقتی کد تخفیفی که مشتری برای همین خرید فرستاده بود دیگر معتبر نیست و برداشته شد.', '⚠️ کد تخفیف شما برداشته شد: %reason%', self::vars('reason', reason: 'چرا کد دیگر معتبر نیست')),
            BotText::DiscountCodeLost->value => self::message('کد تخفیف هنگام پرداخت', 'وقتی مشتری روش پرداخت را انتخاب می‌کند و کد تخفیفش همان لحظه دیگر معتبر نیست (مثلا ظرفیتش پر شد)؛ چیزی سفارش داده نمی‌شود و دکمه «بازگشت» صفحه پرداخت را بدون کد نشان می‌دهد.', '⛔️ کد تخفیف شما دیگر معتبر نیست: %reason%

چیزی پرداخت نشد؛ به صفحه پرداخت برگردید.', self::vars('reason', reason: 'چرا کد دیگر معتبر نیست')),
            BotText::OrderNotPending->value => self::message('سفارش دیگر باز نیست', 'وقتی مشتری سفارشی را پرداخت می‌کند که پرداخت یا لغو شده است، یا «بررسی پرداخت» صفحه پرداخت آنلاین چنین سفارشی را می‌زند و پرداختی روی آن ثبت نشده است.', 'این سفارش دیگر قابل پرداخت نیست.'),
            BotText::PayInsufficient->value => self::message('موجودی کافی نیست', 'وقتی مشتری با کیف پول پرداخت می‌کند و موجودی کم است؛ دکمه افزایش موجودی زیر آن می‌آید.', 'موجودی کیف پول کافی نیست.
موجودی: <b>%balance%</b>
مبلغ سفارش: <b>%amount%</b>
کمبود: <b>%missing%</b>', self::vars('balance', 'missing') + ['amount' => 'مبلغ سفارش']),
            BotText::PayFailed->value => self::message('پرداخت ناموفق', 'وقتی پرداخت انجام نمی‌شود.', 'پرداخت انجام نشد: %reason%', self::vars('reason')),
            BotText::CardInstructions->value => self::message('راهنمای کارت به کارت', 'بعد از انتخاب روش کارت به کارت؛ «درخواست ارسال رسید» پشت آن می‌آید (وقتی «تایید خودکار واریز» روشن است، «واریز دقیق و تایید خودکار») و دکمه‌های کپی شماره کارت و مبلغ زیر آن. وقتی «جلوگیری از اسکرین‌شات و فوروارد» روشن است (تنظیمات ربات › پرداخت کارت به کارت)، این پیام فوروارد و ذخیره نمی‌شود.', 'لطفا مبلغ %amount% را به شماره کارت زیر واریز کنید:

💳 شماره کارت: <code>%card%</code>
👤 به نام <b>%holder%</b>%bank%
💰 مبلغ: <code>%amount_rial%</code> ریال

%instructions%', self::vars('card', 'holder', 'bank', 'instructions', 'amount_digits', 'amount_rial') + ['amount' => 'مبلغی که مشتری واریز می‌کند'], ['card']),
            BotText::CardBank->value => self::part('بانک کارت', 'مقدار %bank% در راهنمای کارت به کارت، وقتی برای کارت بانکی نوشته شده است (کارت‌های روش پرداخت)، و در کارت پرداخت آنلاین، وقتی درگاه بانک کارت را گفته است؛ وگرنه نمی‌آید.', '
🏦 بانک: %bank_name%', self::vars('bank_name'), ['bank_name']),
            BotText::CardCopyNumber->value => self::button('دکمه کپی شماره کارت', 'زیر راهنمای کارت به کارت، و زیر پیام پرداخت آنلاین وقتی کارتی نشان می‌دهد؛ شماره کارت را بدون فاصله کپی می‌کند.', '📋 کپی شماره کارت'),
            BotText::CardCopyAmount->value => self::button('دکمه کپی مبلغ', 'زیر راهنمای کارت به کارت، و زیر پیام پرداخت آنلاین وقتی کارتی نشان می‌دهد؛ مبلغ را به ریال (ده برابر تومان)، با رقم انگلیسی و بدون جداکننده کپی می‌کند، همان‌طور که اپلیکیشن بانک می‌پذیرد.', '📋 کپی مبلغ (ریال)'),
            BotText::CardToSupport->value => self::message('پرداخت کارت به کارت در پیوی پشتیبانی', 'به جای راهنمای کارت به کارت، وقتی «هدایت پرداخت کارت به کارت به پیوی پشتیبانی» روشن است (تنظیمات ربات › پرداخت کارت به کارت)؛ شماره کارتی نشان داده نمی‌شود و دکمه پیوی پشتیبانی زیر آن می‌آید. ربات منتظر رسید نمی‌ماند و پشتیبانی پرداخت را در پنل تایید می‌کند. وقتی «تایید خودکار واریز» هم روشن است، «پرداخت در پیوی پشتیبانی با تایید خودکار» به جای آن می‌آید.', '🧾 سفارش ' . self::LRM . '#%order% ثبت شد.
مبلغ: <b>%amount%</b>

برای پرداخت کارت به کارت به پیوی پشتیبانی پیام بدهید: %contact%
شماره سفارش را بفرستید تا شماره کارت را بگیرید و بعد از واریز، عکس رسید را همان‌جا برای پشتیبانی بفرستید. بعد از تایید پشتیبانی، %outcome%.

%instructions%', self::vars('order', 'amount', 'contact', 'outcome', 'instructions', amount: 'مبلغی که مشتری واریز می‌کند')),
            BotText::CardToSupportAuto->value => self::message('پرداخت در پیوی پشتیبانی با تایید خودکار', 'به جای «پرداخت کارت به کارت در پیوی پشتیبانی»، وقتی «تایید خودکار واریز» هم روشن است: مبلغ پرداخت چند تومان بیشتر از مبلغ سفارش و مخصوص همین پرداخت است، و واریز آن با پیامک بانک خودکار تایید می‌شود. شماره کارتی نشان داده نمی‌شود و دکمه پیوی پشتیبانی زیر آن می‌آید؛ ربات منتظر رسید نمی‌ماند.', '🧾 سفارش ' . self::LRM . '#%order% ثبت شد.
مبلغ: <b>%amount%</b> (<code>%amount_rial%</code> ریال)

برای پرداخت کارت به کارت به پیوی پشتیبانی پیام بدهید: %contact%
شماره سفارش را بفرستید تا شماره کارت را بگیرید و دقیقا همین مبلغ را، تا آخرین رقم، واریز کنید. پرداخت شما خودکار تایید می‌شود، معمولا تا یک دقیقه، و %outcome%؛ نیازی به فرستادن رسید نیست. فقط اگر تا چند دقیقه تایید نشد، عکس رسید را برای پشتیبانی بفرستید.

%instructions%', self::vars('order', 'amount', 'amount_rial', 'contact', 'outcome', 'instructions', amount: 'مبلغی که مشتری واریز می‌کند')),
            BotText::CardToSupportButton->value => self::button('دکمه پیوی پشتیبانی', 'زیر پیام پرداخت کارت به کارت در پیوی پشتیبانی، وقتی راه ارتباط با پشتیبانی (تنظیمات ربات › عمومی) یک آی‌دی یا لینک است؛ پیوی پشتیبانی را باز می‌کند.', '💬 پیام به پشتیبانی'),
            BotText::PayInstructionsSuffix->value => self::part('درخواست ارسال رسید', 'انتهای راهنمای کارت به کارت؛ وقتی «تایید خودکار واریز» روشن است، «واریز دقیق و تایید خودکار» به جای آن می‌آید.', '

بعد از واریز، عکس رسید را همین‌جا بفرستید.'),
            BotText::PayInstructionsAuto->value => self::part('واریز دقیق و تایید خودکار', 'به جای «درخواست ارسال رسید» در انتهای راهنمای کارت به کارت، وقتی «تایید خودکار واریز» روشن است: مبلغ هر پرداخت کارت به کارت چند تومان بیشتر از مبلغ سفارش و مخصوص همان پرداخت است، و واریز همین مبلغ با پیامک بانک خودکار تایید می‌شود. ربات همچنان منتظر رسید می‌ماند، برای وقتی که واریز تایید نشد.', '

⚠️ دقیقا همین مبلغ را واریز کنید، تا آخرین رقم؛ رقم‌های آخر آن مخصوص پرداخت شماست.
✅ پرداخت شما خودکار تایید می‌شود، معمولا تا یک دقیقه؛ نیازی به فرستادن رسید نیست. فقط اگر تا چند دقیقه تایید نشد، عکس رسید را همین‌جا بفرستید.'),
            BotText::OrderDeadline->value => self::part('مهلت پرداخت سفارش', 'فقط زیر «راهنمای کارت به کارت» (شماره کارت و مبلغ) و زیر «یادآوری پرداخت» که پشتیبانی می‌فرستد، وقتی سفارش پرداخت‌نشده تا یک روز دیگر خودکار لغو می‌شود («مهلت سفارش پرداخت‌نشده» در «زمان‌بندی کارها»، از آخرین تغییر سفارش)؛ مهلت دورتر نشان داده نمی‌شود. سفارشی که رسیدش در بررسی پشتیبانی است لغو نمی‌شود.', '⏳ مهلت پرداخت: تا %until%', self::vars('until', until: 'زمانی که سفارش پرداخت‌نشده تا آن باز می‌ماند و بعد خودکار لغو می‌شود، به وقت فروشگاه'), ['until']),
            BotText::PayOnline->value => self::message('پرداخت آنلاین', 'بعد از انتخاب روشی که در صفحه درگاه پرداخت می‌شود (مثل CubePay)؛ دکمه «پرداخت» صفحه درگاه را باز می‌کند و «بررسی پرداخت» و «بازگشت» زیر آن می‌آید. وقتی درگاه کارتی برای نمایش می‌دهد (در CubePay با «🤖 نمایش کارت در ربات»، در اطلس‌پی با «نمایش مستقیم اطلاعات پرداخت»، و در آبان گیت وی با «نمایش کارت در ربات و سایت» در تنظیمات روش پرداخت فروشگاه)، کارت هم زیر آن می‌آید (متن «کارت پرداخت آنلاین»). رسیدی لازم نیست: وقتی درگاه پرداخت را تایید کند، سفارش خودکار تحویل می‌شود.', '💳 <b>پرداخت آنلاین سفارش ' . self::LRM . '#%order%</b>

💰 مبلغ: <b>%amount%</b>%gateway_fee%%deadline%

با دکمه زیر به صفحه پرداخت بروید و همین مبلغ را بپردازید. پس از پرداخت، سفارش خودکار تحویل می‌شود و نیازی به فرستادن رسید نیست؛ %outcome%.', self::vars('order', 'deadline', 'gateway_fee', amount: 'مبلغی که صفحه درگاه می‌خواهد؛ ممکن است از مبلغ سفارش بیشتر باشد: چند تومانی که درگاه برای شناختن واریز اضافه می‌کند، و کارمزد درگاه وقتی مشتری آن را می‌پردازد', outcome: 'نتیجه پرداخت (یکی از متن‌های نتیجه رسید)')),
            BotText::PayOnlineDeadline->value => self::part('مهلت پرداخت آنلاین', 'مقدار %deadline% در پیام پرداخت آنلاین: تا کی صفحه درگاه پول می‌پذیرد — مهلتی که درگاه گفته است، یا وقتی درگاه مهلتی نگفته است، مدتی که فروشگاه صفحه آن درگاه را نگه می‌دارد.', '
⏳ مهلت پرداخت: تا %until%', self::vars('until'), ['until']),
            BotText::PayOnlineFee->value => self::part('کارمزد پرداخت آنلاین', 'مقدار %gateway_fee% در پیام پرداخت آنلاین، وقتی مشتری کارمزد درگاه را می‌پردازد: کارمزدی که در تنظیمات روش پرداخت بر عهده مشتری گذاشته‌اید (CubePay)، کارمزدی که در پنل زرین‌پال بر عهده پرداخت‌کننده است، کارمزدی که در داشبورد ریالیت بر عهده مشتری گذاشته‌اید، یا مبلغی که اطلس‌پی روی مبلغ سفارش می‌گذارد؛ وگرنه نمی‌آید.', ' (شامل %fee% کارمزد درگاه)', self::vars('fee'), ['fee']),
            BotText::PayOnlineCard->value => self::part('کارت پرداخت آنلاین', 'زیر پیام پرداخت آنلاین، وقتی درگاه کارتی برای نمایش می‌دهد: در CubePay با «🤖 نمایش کارت در ربات»، در اطلس‌پی با «نمایش مستقیم اطلاعات پرداخت»، و در آبان گیت وی با «نمایش کارت در ربات و سایت» در تنظیمات روش پرداخت فروشگاه؛ نام صاحب کارت و بانک آن وقتی درگاه گفته است (متن‌های «صاحب کارت پرداخت آنلاین» و «بانک کارت»)، و دکمه‌های کپی شماره کارت و مبلغ زیر پیام می‌آید. درگاه واریز را خودش تایید می‌کند. وقتی «جلوگیری از اسکرین‌شات و فوروارد» روشن است (تنظیمات ربات › پرداخت کارت به کارت)، این پیام فوروارد و ذخیره نمی‌شود.', 'یا همین مبلغ را به این کارت واریز کنید:
💳 شماره کارت: <code>%card%</code>%card_holder%%bank%
💰 مبلغ: <code>%amount_rial%</code> ریال

⚠️ مبلغ باید دقیقا همین باشد، تا آخرین رقم؛ وگرنه پرداخت شناخته نمی‌شود.', self::vars('card', 'card_holder', 'bank', 'amount_digits', 'amount_rial'), ['card']),
            BotText::PayOnlineCardHolder->value => self::part('صاحب کارت پرداخت آنلاین', 'مقدار %card_holder% در کارت پرداخت آنلاین، وقتی درگاه نام صاحب کارت را داده است؛ وگرنه نمی‌آید.', '
👤 به نام <b>%holder%</b>', self::vars('holder'), ['holder']),
            BotText::PayOnlineButton->value => self::button('دکمه پرداخت آنلاین', 'زیر پیام پرداخت آنلاین؛ صفحه پرداخت درگاه را باز می‌کند.', '💳 پرداخت'),
            BotText::PayOnlineCheck->value => self::button('دکمه بررسی پرداخت', 'زیر پیام پرداخت آنلاین؛ از درگاه می‌پرسد پرداخت انجام شده است یا نه، و اگر شده سفارش را تحویل می‌دهد.', '🔄 بررسی پرداخت'),
            BotText::PayOnlineWaiting->value => self::popup('پرداخت آنلاین هنوز نرسیده', 'اعلان وقتی مشتری «بررسی پرداخت» را می‌زند و درگاه هنوز پرداختی ثبت نکرده است، یا مشتری چند ثانیه پیش هم پرسیده بود.', 'هنوز پرداختی ثبت نشده است. اگر پرداخت کرده‌اید، چند لحظه بعد دوباره «بررسی پرداخت» را بزنید.'),
            BotText::PayOnlineReviewing->value => self::popup('پرداخت آنلاین در حال بررسی درگاه', 'اعلان وقتی مشتری «بررسی پرداخت» را می‌زند و درگاه پولی برای این پرداخت گرفته ولی هنوز آن را بررسی می‌کند: رسیدی در بررسی، یا بخشی از مبلغ که رسیده است.', 'پرداخت شما به درگاه رسیده و هنوز در حال بررسی است؛ دوباره پرداخت نکنید. چند دقیقه بعد دوباره «بررسی پرداخت» را بزنید.'),
            BotText::PayOnlinePaid->value => self::popup('پرداخت آنلاین تایید شد', 'اعلان وقتی «بررسی پرداخت» پرداخت را تایید می‌کند؛ نتیجه (سرویس، تمدید، شارژ کیف پول…) در پیام جدا می‌آید.', '✅ پرداخت شما تایید شد؛ نتیجه همین‌جا فرستاده می‌شود.'),
            BotText::PayOnlineAlreadyPaid->value => self::popup('پرداخت آنلاین قبلا تایید شده', 'اعلان وقتی «بررسی پرداخت» پرداختی را می‌پرسد که پیش از آن تایید شده است.', '✅ این پرداخت قبلا تایید شده است.'),
            BotText::PayOnlineDone->value => self::message('صفحه پرداخت آنلاین پرداخت شد', 'به جای پیام پرداخت آنلاین، وقتی «بررسی پرداخت» می‌گوید پرداخت تایید شده است؛ دکمه‌های پرداخت و کارت از زیر آن برداشته می‌شود و نتیجه در پیام جدا می‌آید.', '✅ پرداخت آنلاین سفارش ' . self::LRM . '#%order% تایید شد.', self::vars('order')),
            BotText::PayOnlineClosed->value => self::message('مهلت پرداخت آنلاین تمام شد', 'وقتی مشتری «بررسی پرداخت» را می‌زند، مهلت صفحه درگاه بدون پرداخت تمام شده است و سفارش هنوز باز است؛ دکمه «بازگشت» صفحه پرداخت همان سفارش را دوباره نشان می‌دهد تا با صفحه تازه‌ای پرداخت شود. سفارشی که دیگر باز نیست «سفارش دیگر باز نیست» را می‌گیرد.', '⌛ مهلت پرداخت سفارش ' . self::LRM . '#%order% در صفحه درگاه تمام شد و پرداختی ثبت نشد.

برای پرداخت، دوباره روش پرداخت را انتخاب کنید.', self::vars('order')),
            BotText::PayOnlineHeld->value => self::popup('پرداخت آنلاین در بررسی پشتیبانی', 'اعلان وقتی مشتری «بررسی پرداخت» را می‌زند و پرداخت برای بررسی به پشتیبانی رسیده است: درگاه آن را با سفارش یا مبلغ دیگری تایید کرد، آن را با مبلغی جز مبلغ خواسته‌شده تایید نکرد یا روشن نگفت که تایید کرده است، پولی را که روی آن گرفت تا پایان مهلت تسویه (به‌طور پیش‌فرض دو روز، «زمان‌بندی کارها») بی‌نتیجه نگه داشت، آن را بست یا پولش را برگرداند با اینکه پیش‌تر گفته بود پولی برای آن رسیده است، یا درباره پرداخت‌هایی که اعلان‌هایش یا بازگشت‌های مشتری نام بردند تا آن موقع جوابی نداد؛ پرداختی که درگاهش دیگر نصب نیست؛ و پرداختی که سفارشش پیش‌تر بسته شده بود (مهلتش تمام شده یا با روش دیگری پرداخت شده) ولی درگاه برایش از پولی خبر داد، تا وقتی پشتیبانی «لغو پرداخت» را بزند. همین متن وقتی هم می‌آید که مشتری همان سفارش را دوباره پرداخت می‌کند؛ چیزی پرداخت نمی‌شود و دکمه پیوی پشتیبانی زیر آن می‌آید. پرداختی که پشتیبانی آن را لغو کرده است دیگر این متن را نمی‌گیرد، و پرداختی که درگاه پولش را به مشتری برمی‌گرداند «پرداخت آنلاین برگشتی» را می‌گیرد.', 'پرداخت شما برای بررسی به پشتیبانی رسید؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.'),
            BotText::PayOnlineHeldMoneyBack->value => self::popup('پرداخت آنلاین برگشتی', 'به جای «پرداخت آنلاین در بررسی پشتیبانی»، وقتی درگاه پرداخت را تایید نکرده است و پولش را به مشتری برمی‌گرداند (مبلغی جز مبلغ خواسته‌شده، یا پولی که پس از گفتن «در حال تایید» برگرداند). همین متن وقتی هم می‌آید که مشتری همان سفارش را دوباره پرداخت می‌کند؛ چیزی پرداخت نمی‌شود و دکمه پیوی پشتیبانی زیر آن می‌آید.', 'درگاه این پرداخت را تایید نکرد و مبلغ آن را به حساب شما برمی‌گرداند؛ سفارش در بررسی پشتیبانی است و برای پیگیری می‌توانید به پشتیبانی پیام بدهید.'),
            BotText::PayOnlineUnreachable->value => self::popup('درگاه پرداخت جواب نمی‌دهد', 'اعلان وقتی مشتری «بررسی پرداخت» را می‌زند و الان نمی‌شود از درگاه پرسید؛ چیزی تغییر نمی‌کند و درگاه بعدا دوباره پرسیده می‌شود.', 'الان نمی‌شود از درگاه پرسید؛ اگر پرداخت کرده‌اید کمی بعد دوباره بزنید.'),
            BotText::PayOnlineCredentialMoved->value => self::popup('پرداخت با کد قبلی درگاه', 'وقتی پرداخت با کد مرچنت یا کلیدی باز شده است که در تنظیمات روش پرداخت عوض شده، و فروشگاه نتیجه‌اش را خودکار از درگاه نمی‌گیرد.', 'فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد؛ اگر پرداخت کرده‌اید دوباره پرداخت نکنید و به پشتیبانی پیام بدهید.'),
            BotText::PayOnlineUnasked->value => self::popup('درگاه پرسیده نشد', 'اعلان وقتی مشتری «بررسی پرداخت» را می‌زند، صفحه درگاه هنوز باز است و درگاه پرسیده نمی‌شود، یا چند ثانیه پس از بررسی قبلی دوباره آن را می‌زند: درگاهی (مثل بیت‌پی) که فقط با شماره تراکنشی جواب می‌دهد که هنگام بازگشت مشتری از صفحه‌اش به فروشگاه می‌رسد، و هنوز بازگشتی نرسیده است. پشتیبانی می‌تواند شماره تراکنش را از پنل درگاه بردارد و با «ثبت شماره تراکنش» ثبت کند.', 'این درگاه فقط وقتی پرسیده می‌شود که پس از پرداخت از صفحه آن به فروشگاه برگردید و هنوز بازگشتی نرسیده است. اگر پرداخت کرده‌اید و برنگشتید، به پشتیبانی پیام بدهید.'),
            BotText::PayOnlineClosedUnasked->value => self::message('مهلت پرداخت آنلاین تمام شد و درگاه پرسیده نشد', 'به جای «مهلت پرداخت آنلاین تمام شد»، وقتی مهلت صفحه درگاهی (مثل بیت‌پی) تمام شده است که فقط با شماره تراکنشی جواب می‌دهد که هنگام بازگشت مشتری از صفحه‌اش به فروشگاه می‌رسد، و بازگشتی نرسید: درگاه پرسیده نشد، پس نمی‌شود گفت پرداختی نشده است. دکمه پیوی پشتیبانی و «بازگشت» زیر آن می‌آید؛ «بازگشت» وقتی سفارش هنوز باز است صفحه پرداخت همان سفارش را دوباره نشان می‌دهد تا اگر مشتری پرداخت نکرده است با صفحه تازه‌ای پرداخت کند، وگرنه به منوی اصلی برمی‌گردد. پشتیبانی می‌تواند شماره تراکنش را از پنل درگاه بردارد و با «ثبت شماره تراکنش» ثبت کند.', '⌛ مهلت پرداخت سفارش ' . self::LRM . '#%order% در صفحه درگاه تمام شد و از درگاه پرسیده نشد: این درگاه فقط وقتی جواب می‌دهد که پس از پرداخت از صفحه آن به فروشگاه برگردید، و بازگشتی نرسید.

اگر پرداخت کرده‌اید، دوباره پرداخت نکنید و به پشتیبانی پیام بدهید تا آن را در پنل درگاه بررسی کند.', self::vars('order')),
            BotText::ReceiptInReview->value => self::message('رسید قبلی در حال بررسی', 'وقتی «هر مشتری فقط یک رسید در انتظار بررسی» روشن است (تنظیمات ربات › پرداخت کارت به کارت) و مشتری رسید دیگری می‌فرستد یا پرداخت کارت به کارت تازه‌ای شروع می‌کند، در حالی که رسید قبلی‌اش هنوز در انتظار بررسی است؛ چیزی سفارش داده نمی‌شود.', '⏳ رسید سفارش ' . self::LRM . '#%order% هنوز در حال بررسی پشتیبانی است.

لطفا تا اعلام نتیجه صبر کنید؛ بعد از آن می‌توانید رسید تازه بفرستید یا پرداخت کارت به کارت تازه‌ای شروع کنید.', self::vars('order', order: 'شماره سفارشی که رسیدش در حال بررسی است')),
            BotText::ReceiptBlocked->value => self::message('رسید از مشتری مسدود', 'وقتی مشتری رسید پرداختی را می‌فرستد که روش پرداختش را پشتیبانی برای او مسدود کرده است (لیست سیاه همان روش پرداخت؛ معمولا بعد از رسید جعلی)؛ رسید پذیرفته نمی‌شود و پرداخت برای تصمیم پشتیبانی می‌ماند.', '⛔️ رسید سفارش ' . self::LRM . '#%order% پذیرفته نمی‌شود. لطفا برای پیگیری به پشتیبانی پیام دهید.', self::vars('order')),
            BotText::ReceiptOrderExpired->value => self::message('رسید پس از پایان مهلت پرداخت', 'وقتی مشتری رسید پرداختی را می‌فرستد که سفارشش با تمام شدن «مهلت سفارش پرداخت‌نشده» («زمان‌بندی کارها») لغو شده است؛ رسید پذیرفته نمی‌شود. اگر مشتری واریز کرده باشد، رسید را در «پشتیبانی» می‌فرستد تا پشتیبانی بررسی کند.', '⌛ مهلت پرداخت این فاکتور (سفارش ' . self::LRM . '#%order%) تمام شده بود؛ اگر واریز کرده‌اید، رسید را در «پشتیبانی» بفرستید تا بررسی شود.', self::vars('order')),
            BotText::ReceiptWaiting->value => self::message('منتظر رسید', 'وقتی ربات منتظر عکس رسید است: بعد از «ارسال رسید» یک یادآوری، و وقتی مشتری به جای عکس رسید چیز دیگری می‌نویسد (وقتی «تایید خودکار واریز» روشن است، «منتظر رسید با تایید خودکار» به جای آن). دکمه‌ای زیر آن نیست؛ منوی ربات با ' . self::LRM . '/menu می‌آید.', 'لطفا عکس رسید پرداخت را بفرستید. برای کار دیگری ' . self::LRM . '/menu را بفرستید.'),
            BotText::ReceiptWaitingAuto->value => self::message('منتظر رسید با تایید خودکار', 'به جای «منتظر رسید»، وقتی «تایید خودکار واریز» روشن است و مشتری بعد از راهنمای کارت به کارت به جای عکس رسید چیزی می‌نویسد؛ بعد از دکمه «ارسال رسید» همان «منتظر رسید» می‌آید. دکمه‌ای زیر آن نیست؛ منوی ربات با ' . self::LRM . '/menu می‌آید.', 'با واریز دقیق همان مبلغ، پرداخت شما خودکار تایید می‌شود و نیازی به فرستادن رسید نیست. اگر واریز کرده‌اید و تا چند دقیقه تایید نشد، عکس رسید را همین‌جا بفرستید. برای کار دیگری ' . self::LRM . '/menu را بفرستید.'),
            BotText::ReceiptNotImage->value => self::message('رسید باید عکس باشد', 'وقتی مشتری به جای عکس رسید، فایل یا پیام دیگری می‌فرستد.', 'فقط عکس رسید پذیرفته می‌شود. لطفا اسکرین‌شات یا عکس رسید واریز را بفرستید.'),
            BotText::ReceiptReceived->value => self::message('دریافت رسید', 'بعد از دریافت رسید، وقتی رسید فقط دستی تایید می‌شود.', 'رسید دریافت شد ✅
بعد از تایید توسط پشتیبانی، %outcome%.', self::vars('outcome')),
            BotText::ReceiptReceivedTimed->value => self::message('دریافت رسید با مهلت', 'بعد از دریافت رسید، وقتی روش پرداخت مهلت تایید خودکار دارد.', 'رسید دریافت شد ✅
بعد از بررسی، %outcome%؛ حداکثر تا %wait% دیگر.', self::vars('outcome', 'wait')),
            BotText::ReceiptOutcomeSubscription->value => self::part('نتیجه رسید: اشتراک', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد» و پیام «پرداخت آنلاین»، وقتی سفارش خرید اشتراک است.', 'اشتراک شما فعال و همین‌جا ارسال می‌شود'),
            BotText::ReceiptOutcomeRenewal->value => self::part('نتیجه رسید: تمدید', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد» و پیام «پرداخت آنلاین»، وقتی سفارش تمدید سرویس است.', 'سرویس شما تمدید می‌شود و همین‌جا خبر می‌دهیم'),
            BotText::ReceiptOutcomeTopup->value => self::part('نتیجه رسید: شارژ کیف پول', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد» و پیام «پرداخت آنلاین»، وقتی سفارش شارژ کیف پول است.', 'کیف پول شما شارژ می‌شود و همین‌جا خبر می‌دهیم'),
            BotText::ReceiptOutcomeExtraTraffic->value => self::part('نتیجه رسید: حجم اضافه', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد» و پیام «پرداخت آنلاین»، وقتی سفارش خرید حجم اضافه برای سرویس است.', 'حجم به سرویس شما اضافه می‌شود و همین‌جا خبر می‌دهیم'),
            BotText::ReceiptOutcomeExtraTime->value => self::part('نتیجه رسید: زمان اضافه', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد» و پیام «پرداخت آنلاین»، وقتی سفارش خرید زمان اضافه برای سرویس است.', 'زمان به سرویس شما اضافه می‌شود و همین‌جا خبر می‌دهیم'),
            BotText::ReceiptOutcomeExtraDevices->value => self::part('نتیجه رسید: کاربر اضافه', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد» و پیام «پرداخت آنلاین»، وقتی سفارش خرید کاربر اضافه برای سرویس است.', 'کاربر به سرویس شما اضافه می‌شود و همین‌جا خبر می‌دهیم'),
            BotText::PayProcessing->value => self::message('پرداخت انجام شد', 'وقتی پرداخت از کیف پول انجام شد ولی تحویل سفارش هنوز در جریان است؛ نتیجه‌اش بعدا همین‌جا فرستاده می‌شود.', '✅ پرداخت سفارش ' . self::LRM . '#%order% انجام شد؛ %outcome%.', self::vars('order', outcome: 'نتیجه پرداخت (یکی از متن‌های نتیجه رسید)')),
        ];
    }

    /** @return array<string, Draft> */
    private static function delivery(): array
    {
        return [
            BotText::PaySuccess->value => self::caption('تحویل سرویس', 'بعد از پرداخت موفق، وقتی «تحویل سرویس» سرور لینک اشتراک دارد؛ همراه عکس کد QR لینک، وقتی ساخت آن روشن است. برای «لینک اشتراک و کانفیگ»، «کانفیگ‌ها بعد از لینک» پشت آن می‌آید و برای «لینک اشتراک و نام کاربری و رمز»، «نام کاربری و رمز بعد از لینک»؛ برای «کانفیگ»، «تحویل سرویس با کانفیگ» به جای آن و برای «نام کاربری و رمز»، «تحویل سرویس با نام کاربری و رمز».', '✅ سرویس با موفقیت ایجاد شد

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
⏳ مدت زمان: %duration%
🗜️ حجم سرویس: %traffic%

🔗 لینک اتصال:

<code>%subscription%</code>', self::vars(...self::SERVICE), ['subscription']),
            BotText::PaySuccessConfigs->value => self::message('تحویل سرویس با کانفیگ', 'بعد از پرداخت موفق، به جای «تحویل سرویس» وقتی «تحویل سرویس» سرور «کانفیگ» است: کانفیگ‌های سرویس هر کدام جدا، و دکمه کد QR آن‌ها زیر آن وقتی ساخت کد QR روشن است. کانفیگ‌ها هیچ‌وقت زیر عکس نمی‌آیند؛ اگر در یک پیام جا نشوند، بقیه در پیام‌های بعدی می‌آیند.', '✅ سرویس با موفقیت ایجاد شد

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
⏳ مدت زمان: %duration%
🗜️ حجم سرویس: %traffic%

📄 کانفیگ‌های اتصال:

%configs%

💡 برای کپی، روی هر کانفیگ بزنید.', self::vars(...self::CONFIGS_SERVICE), ['configs']),
            BotText::ConfigsFollowUp->value => self::message('کانفیگ‌ها بعد از لینک', 'وقتی «تحویل سرویس» سرور «لینک اشتراک و کانفیگ» است، درست بعد از پیام لینک — تحویل سرویس، اکانت تست، انتقال سرویس به سرور دیگر و لینک جدید: کانفیگ‌های سرویس هر کدام جدا، و دکمه کد QR آن‌ها زیر آن وقتی ساخت کد QR روشن است. اگر کانفیگ‌ها در یک پیام جا نشوند، بقیه در پیام‌های بعدی می‌آیند.', '📄 کانفیگ‌های سرویس <code>%client%</code>

%configs%

💡 برای کپی، روی هر کانفیگ بزنید.', self::vars('client', 'configs'), ['configs']),
            BotText::PaySuccessCredentials->value => self::message('تحویل سرویس با نام کاربری و رمز', 'بعد از پرداخت موفق، به جای «تحویل سرویس» وقتی «تحویل سرویس» سرور «نام کاربری و رمز» است: نام کاربری و رمز ورود سرویس، هر کدام در یک خط که با یک بار زدن کپی می‌شود. اگر هنوز از پنل خوانده نشده باشند، «نام کاربری و رمز در دسترس نیست» به جای آن‌ها می‌آید. نسخه‌ای که وب‌سایت نگه می‌دارد و با ایمیل می‌رود به جای آن‌ها «نام کاربری و رمز در وب‌سایت و ایمیل» را دارد.', '✅ سرویس با موفقیت ایجاد شد

🔖 سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
⏳ مدت زمان: %duration%
🗜️ حجم سرویس: %traffic%

🔐 اطلاعات ورود:

%credentials%

💡 برای کپی، روی هر کدام بزنید.', self::vars(...self::CREDENTIALS_SERVICE), ['credentials']),
            BotText::CredentialsFollowUp->value => self::message('نام کاربری و رمز بعد از لینک', 'وقتی «تحویل سرویس» سرور «لینک اشتراک و نام کاربری و رمز» است، درست بعد از پیام لینک — تحویل سرویس، اکانت تست، انتقال سرویس به سرور دیگر و لینک جدید: نام کاربری و رمز ورود سرویس، هر کدام در یک خط که با یک بار زدن کپی می‌شود. نسخه‌ای که وب‌سایت نگه می‌دارد و با ایمیل می‌رود به جای آن‌ها «نام کاربری و رمز در وب‌سایت و ایمیل» را دارد.', '🔐 اطلاعات ورود سرویس <code>%client%</code>

%credentials%

💡 برای کپی، روی هر کدام بزنید.', self::vars('client', 'credentials'), ['credentials']),
            BotText::CredentialsUsername->value => self::part('خط نام کاربری', 'یک خط از %credentials%: نام کاربری ورود سرویس، وقتی پنل آن را داده است.', '👤 نام کاربری: <code>%username%</code>', self::vars('username'), ['username']),
            BotText::CredentialsPassword->value => self::part('خط رمز', 'یک خط از %credentials%: رمز ورود سرویس، وقتی پنل آن را داده یا فروشگاه آن را ساخته است.', '🔑 رمز عبور: <code>%password%</code>', self::vars('password'), ['password']),
            BotText::CredentialsUnavailable->value => self::part('نام کاربری و رمز در دسترس نیست', 'به جای %credentials%، وقتی نام کاربری و رمز سرویس باید داده شوند ولی هنوز از پنل خوانده نشده‌اند (یا برای نشان دادن بیش از حد بلندند): در پیام تحویل و صفحه سرویس.', 'نام کاربری و رمز این سرویس هنوز از سرور خوانده نشده است؛ کمی بعد صفحه سرویس را دوباره باز کنید.'),
            BotText::CredentialsKeptElsewhere->value => self::part('نام کاربری و رمز در وب‌سایت و ایمیل', 'به جای %credentials% در نسخه‌ای از پیام تحویل که وب‌سایت فروشگاه نگه می‌دارد و با ایمیل فرستاده می‌شود: نام کاربری و رمز در آن نسخه نمی‌آیند؛ پیام تلگرام آن‌ها را دارد و صفحه سرویس هم نشانشان می‌دهد.', 'نام کاربری و رمز ورود را در صفحه همین سرویس ببینید.'),
            BotText::PayProvisionFailed->value => self::message('ساخت سرویس ناموفق', 'وقتی پرداخت انجام شد ولی ساخت سرویس روی سرور ناموفق بود.', 'پرداخت ثبت شد ولی ساخت اشتراک روی سرور ناموفق بود. پشتیبانی به‌زودی آن را فعال می‌کند؛ نیازی به پرداخت دوباره نیست.'),
            BotText::PayFirstPurchaseUsed->value => self::message('سفارش خرید اول، پس از خرید دیگر', 'وقتی سفارشی با قیمت خرید اول یا کد تخفیف خرید اول پرداخت شد ولی خرید دیگری از همین مشتری زودتر پرداخت شده بود، پس این سفارش دیگر خرید اول او نبود و انجام نشد؛ پشتیبانی مبلغ آن را برمی‌گرداند.', '⚠️ پرداخت سفارش ' . self::LRM . '#%order% ثبت شد، ولی این سفارش با قیمت یا کد تخفیف خرید اول ثبت شده بود و خرید دیگری از شما زودتر پرداخت شد؛ پس دیگر خرید اول شما نبود و انجام نشد.

پشتیبانی مبلغ آن را با شما تسویه می‌کند.', self::vars('order')),
            BotText::PayServiceChangedHands->value => self::message('تمدید یا خرید اضافه سرویسی که منتقل شد', 'وقتی تمدید یا حجم، زمان یا کاربر اضافه سرویسی پرداخت شد ولی آن سرویس پیش از انجامش به حساب دیگری منتقل شده بود، پس دیگر سرویس این مشتری نبود و چیزی به آن اضافه نشد؛ پشتیبانی مبلغ آن را برمی‌گرداند.', '⚠️ پرداخت سفارش ' . self::LRM . '#%order% ثبت شد، ولی سرویس <code>%client%</code> پیش از انجام آن به حساب دیگری منتقل شد و دیگر سرویس شما نیست؛ پس چیزی به آن اضافه نشد.

پشتیبانی مبلغ آن را با شما تسویه می‌کند.', self::vars('order', 'client')),
            BotText::ReceiptRejected->value => self::message('رد رسید', 'وقتی پشتیبانی رسید را رد می‌کند؛ در پاسخ به همان رسید.', '❌ رسید شما برای سفارش ' . self::LRM . '#%order% تایید نشد.%note%

می‌توانید از منو دوباره خرید کنید یا با پشتیبانی در تماس باشید.', self::vars('order', 'note')),
            BotText::PaymentCredited->value => self::message('پرداخت پس از بسته شدن سفارش', 'وقتی درگاه آنلاین پرداختی را تایید می‌کند که سفارشش پیش از آن بسته شده بود (با روش دیگری پرداخت یا لغو شده بود)؛ مبلغ به کیف پول مشتری می‌رود.', '💳 پرداخت شما برای سفارش ' . self::LRM . '#%order% پس از بسته شدن آن سفارش رسید؛ مبلغ %amount% به کیف پول شما افزوده شد.
موجودی: <b>%balance%</b>', self::vars('order', 'balance') + ['amount' => 'مبلغ پرداخت']),
            BotText::PaymentHeld->value => self::message('پرداخت در بررسی پشتیبانی پس از بسته شدن سفارش', 'وقتی درگاه آنلاین پس از بسته شدن سفارش (تمام شدن مهلت پرداخت یا پرداخت با روش دیگر) درباره پرداخت آن پاسخی می‌دهد که باید پشتیبانی بررسی کند، مثلا پرداخت کمتر از مبلغ؛ پرداخت برای پشتیبانی نگه داشته می‌شود. دکمه پیوی پشتیبانی زیر آن می‌آید. پرداختی که درگاه تاییدش نکرده و پولش را به مشتری برمی‌گرداند این متن را نمی‌گیرد: پولی از مشتری به فروشگاه نرسیده است؛ پرداختی هم که با کد یا کلید قبلی درگاه باز شده بود و فروشگاه نتوانست از درگاه بپرسد این متن را نمی‌گیرد: گزارشش در «خطاها» به پشتیبانی می‌رسد.', '🎧 پرداخت شما برای سفارش ' . self::LRM . '#%order% پس از بسته شدن آن سفارش به بررسی پشتیبانی رسید؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.', self::vars('order')),
            BotText::OrderCancelledByAdmin->value => self::message('لغو سفارش توسط پشتیبانی', 'وقتی پشتیبانی سفارشی را لغو می‌کند؛ در پاسخ به رسید، اگر فرستاده شده باشد.', '❌ سفارش ' . self::LRM . '#%order% توسط پشتیبانی لغو شد.%note%

اگر مبلغی واریز کرده‌اید، با پشتیبانی در تماس باشید.', self::vars('order', 'note')),
            BotText::PaymentRefunded->value => self::message('برگشت مبلغ به کیف پول', 'وقتی پشتیبانی مبلغ پرداخت را به کیف پول مشتری برمی‌گرداند.', '↩️ مبلغ %amount% بابت سفارش ' . self::LRM . '#%order% به کیف پول شما برگشت داده شد.%note%
موجودی: <b>%balance%</b>', self::vars('order', 'note', 'balance') + ['amount' => 'مبلغ برگشتی']),
            BotText::PaymentRefundedService->value => self::part('حذف سرویس خرید برگشتی', 'زیر پیام برگشت مبلغ، وقتی مبلغ یک خرید برگشت داده شد و سرویسی که با آن ساخته شده بود حذف شد.', '
🗑️ سرویس <code>%client%</code> که با این خرید ساخته شده بود حذف شد.', self::vars('client')),
            BotText::PaymentRefundedTakenBack->value => self::part('پس گرفتن تمدید یا حجم و زمان اضافه', 'زیر پیام برگشت مبلغ، وقتی مبلغ یک تمدید یا حجم و زمان اضافه برگشت داده شد و آنچه به سرویس داده بود پس گرفته شد.', '
↩️ زمان و حجمی که این سفارش به سرویس <code>%client%</code> داده بود پس گرفته شد.', self::vars('client')),
            BotText::PaymentRefundedDevicesTakenBack->value => self::part('پس گرفتن کاربر اضافه', 'زیر پیام برگشت مبلغ، وقتی مبلغ خرید کاربر اضافه برگشت داده شد و کاربرهایی که به سرویس اضافه کرده بود پس گرفته شد.', '
↩️ کاربرهایی که این سفارش به سرویس <code>%client%</code> اضافه کرده بود پس گرفته شد.', self::vars('client')),
            BotText::TopupRefunded->value => self::message('برگشت شارژ کیف پول', 'وقتی پشتیبانی پرداخت یک شارژ کیف پول را برمی‌گرداند و مبلغ شارژ از کیف پول مشتری کم می‌شود.', '↩️ پرداخت %amount% برای شارژ کیف پول (سفارش ' . self::LRM . '#%order%) برگشت داده شد و این مبلغ از کیف پول شما کم شد.%note%
موجودی: <b>%balance%</b>', self::vars('order', 'note', 'balance') + ['amount' => 'مبلغ شارژ']),
            BotText::TopupRefundedUndelivered->value => self::message('برگشت شارژی که نرسیده بود', 'وقتی پشتیبانی پرداخت شارژ کیف پولی را برمی‌گرداند که هنوز به کیف پول مشتری نرسیده بود؛ چیزی از موجودی کم نمی‌شود.', '↩️ پرداخت %amount% برای شارژ کیف پول (سفارش ' . self::LRM . '#%order%) برگشت داده شد. این شارژ به کیف پول شما نرسیده بود و موجودی شما تغییری نکرد.%note%', self::vars('order', 'note') + ['amount' => 'مبلغ شارژ']),
            BotText::AdminNote->value => self::part('توضیح پشتیبانی', 'مقدار %note% در پیام‌های رد رسید، لغو، برگشت مبلغ و کارهای پشتیبانی روی سرویس؛ اگر پشتیبانی توضیحی ننوشته باشد، نمی‌آید.', '
توضیح پشتیبانی: %comment%', self::vars('comment'), ['comment']),
            BotText::PaymentReminder->value => self::message('یادآوری پرداخت', 'وقتی پشتیبانی یادآوری پرداخت می‌فرستد؛ دکمه‌های «ارسال رسید» و «پرداخت دوباره» زیر آن می‌آید.', '⏳ پرداخت سفارش ' . self::LRM . '#%order% (%amount%) هنوز کامل نشده است.
اگر واریز کرده‌اید، عکس رسید را بفرستید؛ وگرنه می‌توانید دوباره پرداخت کنید.', self::vars('order') + ['amount' => 'مبلغ پرداخت']),
            BotText::PaymentReminderToSupport->value => self::message('یادآوری پرداخت در پیوی پشتیبانی', 'همان یادآوری، وقتی «هدایت پرداخت کارت به کارت به پیوی پشتیبانی» روشن است (تنظیمات ربات › پرداخت کارت به کارت)؛ رسید در پیوی پشتیبانی فرستاده می‌شود، نه در ربات. دکمه پیوی پشتیبانی (وقتی راه ارتباط با پشتیبانی یک آی‌دی یا لینک است) و «پرداخت دوباره» زیر آن می‌آید.', '⏳ پرداخت سفارش ' . self::LRM . '#%order% (%amount%) هنوز کامل نشده است.
اگر واریز کرده‌اید، عکس رسید را در پیوی پشتیبانی بفرستید: %contact%
وگرنه می‌توانید دوباره پرداخت کنید.', self::vars('order', 'contact') + ['amount' => 'مبلغ پرداخت']),
            BotText::PaymentReminderRejected->value => self::message('یادآوری پرداخت بعد از رد رسید', 'همان یادآوری، برای پرداختی که رسیدش رد شده است؛ فقط دکمه «پرداخت دوباره» زیر آن می‌آید.', '⏳ پرداخت سفارش ' . self::LRM . '#%order% (%amount%) هنوز کامل نشده است.
رسید قبلی تایید نشد؛ می‌توانید دوباره پرداخت کنید.', self::vars('order') + ['amount' => 'مبلغ پرداخت']),
            BotText::PayAgain->value => self::button('دکمه پرداخت دوباره', 'زیر یادآوری پرداخت.', '🔄 پرداخت دوباره'),
            BotText::SendReceipt->value => self::button('دکمه ارسال رسید', 'زیر یادآوری پرداخت.', '📎 ارسال رسید'),
        ];
    }

    /** @return array<string, Draft> */
    private static function services(): array
    {
        return [
            BotText::SubscriptionsTitle->value => self::message('لیست سرویس‌ها', 'بالای دکمه‌های سرویس‌ها در «سرویس‌های من».', '🛍️ سرویس‌های فعال شما
برای دیدن جزئیات و مدیریت، روی نام سرویس بزنید.'),
            BotText::SubscriptionsPage->value => self::part('شماره صفحه', 'زیر لیست سرویس‌ها و لیست تیکت‌ها، و زیر هر لیست بلند دیگر (پلن‌ها، دسته‌ها، سرورها)، وقتی بیش از یک صفحه است.', '
صفحه %page% از %pages%', self::vars('page', 'pages')),
            BotText::SubscriptionsEmpty->value => self::message('سرویسی نیست', 'وقتی مشتری سرویس فعالی ندارد.', 'شما هنوز سرویس فعالی ندارید.'),
            BotText::ServiceButton->value => self::button('دکمه سرویس', 'هر سرویس در لیست سرویس‌ها — و در انتخاب سرویس تیکت جدید — یک دکمه است.', '✨ %client% ✨', self::vars('client'), ['client']),
            BotText::PageNext->value => self::button('دکمه صفحه بعد', 'زیر لیست سرویس‌ها و لیست تیکت‌ها، و زیر هر لیست بلند دیگر (پلن‌ها، دسته‌ها، سرورها).', 'بعدی'),
            BotText::PagePrev->value => self::button('دکمه صفحه قبل', 'زیر لیست سرویس‌ها و لیست تیکت‌ها، و زیر هر لیست بلند دیگر (پلن‌ها، دسته‌ها، سرورها).', 'قبلی'),
            BotText::ClaimButton->value => self::button('دکمه افزودن سرویس', 'زیر لیست «سرویس‌های من» (و زیر «سرویسی نیست»)، وقتی «افزودن سرویس با لینک» در تنظیمات ربات روشن است؛ مشتری با آن لینک سرویسی را می‌فرستد که پشتیبانی روی پنل برایش ساخته است.', '➕ افزودن سرویس'),
            BotText::ClaimPrompt->value => self::message('درخواست لینک سرویس', 'بعد از دکمه «افزودن سرویس»؛ پیام بعدی مشتری لینک سرویس حساب می‌شود. مشتری لینک را بدون این دکمه هم می‌تواند بفرستد.', '🔗 لینک اشتراک (ساب) یا یکی از کانفیگ‌های سرویس را بفرستید تا به سرویس‌های شما اضافه شود.'),
            BotText::ClaimAdded->value => self::message('سرویس اضافه شد', 'وقتی سرویسی که مشتری لینکش را فرستاده به سرویس‌های او اضافه شد؛ دکمه «مشاهده سرویس» زیر آن می‌آید.', '✅ سرویس <code>%client%</code> روی لوکیشن %server% به سرویس‌های شما اضافه شد.', self::vars('client', 'server')),
            BotText::ClaimOff->value => self::message('افزودن سرویس خاموش', 'وقتی مشتری دکمه «افزودن سرویس» را می‌زند یا لینک را در جواب آن می‌فرستد و «افزودن سرویس با لینک» در این فاصله خاموش شده است. لینکی که بدون این دکمه فرستاده شود، وقتی این امکان خاموش است، همان پاسخ «پیام نامفهوم» را می‌گیرد.', ClaimRefusal::Off->message()),
            BotText::ClaimNotALink->value => self::message('لینک سرویس نیست', 'وقتی مشتری در جواب «افزودن سرویس» چیزی جز لینک اشتراک یا کانفیگ می‌فرستد، یا لینکی که نشانی از سرویس ندارد؛ ربات همچنان منتظر لینک می‌ماند.', ClaimRefusal::NotALink->message()),
            BotText::ClaimNotFound->value => self::message('سرویس پیدا نشد', 'وقتی هیچ‌کدام از سرورهای فروشگاه سرویسی با لینکی که مشتری فرستاده ندارد.', '❌ ' . ClaimRefusal::NotFound->message()),
            BotText::ClaimTaken->value => self::message('سرویس مال مشتری دیگری است', 'وقتی سرویسی که مشتری لینکش را فرستاده پیش‌تر به حساب مشتری دیگری اضافه شده یا از فروشگاه خریده شده است.', '❌ ' . ClaimRefusal::Taken->message()),
            BotText::ClaimYours->value => self::message('سرویس از قبل مال مشتری است', 'وقتی مشتری لینک یکی از سرویس‌های خودش را می‌فرستد؛ دکمه «مشاهده سرویس» زیر آن می‌آید.', ClaimRefusal::Yours->message()),
            BotText::ClaimNoLink->value => self::message('سرویس لینک اشتراک ندارد', 'وقتی سرویس روی پنل پیدا شد ولی پنل برایش لینک اشتراک نمی‌سازد و «تحویل سرویس» سرور آن لینک اشتراک دارد؛ سرویس اضافه نمی‌شود.', '⚠️ ' . ClaimRefusal::NoLink->message()),
            BotText::ClaimUnavailable->value => self::message('بررسی لینک ممکن نیست', 'وقتی سروری که ممکن است سرویس روی آن باشد جواب نداد و بقیه سرورها هم آن را ندارند.', '⚠️ ' . ClaimRefusal::Unavailable->message()),
            BotText::ClaimWait->value => self::message('تلاش زیاد برای افزودن سرویس', 'وقتی مشتری در ده دقیقه لینک‌های زیادی فرستاده است.', '⏳ تلاش‌ها زیاد بود؛ %minutes% دقیقه دیگر دوباره امتحان کنید.', self::vars('minutes')),
        ];
    }

    /** @return array<string, Draft> */
    private static function service(): array
    {
        return [
            BotText::ServiceDetails->value => self::message('صفحه سرویس', 'وقتی مشتری یک سرویس را باز می‌کند؛ اطلاعات همان لحظه از پنل خوانده می‌شود.', '📊 وضعیت سرویس: %status%
👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%

🗜️ حجم سرویس: %traffic%
📤 حجم مصرفی: %used%
📥 حجم باقی‌مانده: %remaining%

📅 تاریخ اتمام: %expires%
👥 تعداد کاربر: %devices%

📶 آخرین اتصال: %last_online%
📡 وضعیت اتصال: %connection%', self::vars('status', 'client', 'plan', 'server', 'traffic', 'used', 'remaining', 'expires', 'devices', 'last_online', 'connection', devices: 'تعداد کاربر هم‌زمان سرویس، با کاربرهای اضافه‌ای که برایش خریده شده؛ «نامحدود» وقتی محدودیتی ندارد')),
            BotText::ServiceRotateHint->value => self::part('راهنمای تغییر لینک', 'زیر صفحه سرویس، وقتی سرور امکان تغییر لینک دارد.', '💡 برای قطع دسترسی دیگران به این سرویس، روی «تغییر لینک» بزنید؛ لینک، کانفیگ‌ها یا رمز تازه می‌گیرید.'),
            BotText::ServiceCredentials->value => self::part('نام کاربری و رمز در صفحه سرویس', 'زیر صفحه سرویس، وقتی «تحویل سرویس» سرور «نام کاربری و رمز» یا «لینک اشتراک و نام کاربری و رمز» است: نام کاربری و رمز ورود سرویس، هر کدام با یک بار زدن کپی می‌شود (یا «نام کاربری و رمز در دسترس نیست»).', '🔐 اطلاعات ورود:
%credentials%', self::vars('credentials'), ['credentials']),
            BotText::ServiceStale->value => self::part('پنل در دسترس نبود', 'زیر صفحه سرویس، وقتی پنل جواب نداد و اطلاعات مربوط به آخرین به‌روزرسانی است.', '⚠️ سرور در دسترس نبود؛ اطلاعات مربوط به آخرین به‌روزرسانی است.'),
            BotText::NoPlanName->value => self::part('نام سرویس بدون پلن', 'مقدار %plan% برای سرویسی که پلن ندارد و اکانت تست نیست — سرویسی که مشتری با لینکش اضافه کرده و روی پلنی تمدید نشده است: در صفحه سرویس و پیام‌های آن.', 'بدون پلن'),
            BotText::ServiceRemoval->value => self::part('حذف خودکار سرویس', 'زیر صفحه سرویسی که زمان یا حجمش تمام شده است و صفحه پرداخت تمدید آن، وقتی حذف خودکار سرویس‌های تمام‌شده روشن است: سرویس در این زمان از سرور و فروشگاه حذف می‌شود، مگر اینکه پیش از آن تمدید شود.', '🗑️ اگر این سرویس تا %date% تمدید نشود، حذف می‌شود.', self::vars('date', date: 'زمان حذف خودکار سرویس')),
            BotText::ServiceTestRemoval->value => self::part('حذف خودکار اکانت تست', 'زیر صفحه اکانت تست، وقتی حذف خودکار اکانت‌های تست روشن است: چند ساعت بعد از تمام شدن اکانت، یا برای اکانتی که هنوز وصل نشده چند روز بعد از ساخت آن (تنظیمات اکانت تست).', '🗑️ این اکانت تست %date% حذف می‌شود.', self::vars('date', date: 'زمان حذف خودکار اکانت تست')),
            BotText::ServiceStatusActive->value => self::part('وضعیت: فعال', 'مقدار %status% در صفحه سرویس.', '✅ فعال'),
            BotText::ServiceStatusDisabled->value => self::part('وضعیت: غیرفعال', 'مقدار %status% در صفحه سرویس.', '⛔️ غیرفعال'),
            BotText::ServiceStatusExpired->value => self::part('وضعیت: منقضی', 'مقدار %status% در صفحه سرویس.', '⌛ منقضی شده'),
            BotText::ServiceStatusDepleted->value => self::part('وضعیت: حجم تمام شده', 'مقدار %status% در صفحه سرویس.', '⚠️ حجم تمام شده'),
            BotText::ServiceStatusDeleted->value => self::part('وضعیت: حذف شده', 'مقدار %status% در صفحه سرویس.', '❌ حذف شده'),
            BotText::ServiceUnused->value => self::part('مصرف نشده', 'مقدار %used% وقتی سرویس هنوز مصرفی ندارد.', 'مصرف نشده'),
            BotText::ServiceNeverConnected->value => self::part('هنوز متصل نشده', 'مقدار %last_online% وقتی سرویس هنوز وصل نشده است.', 'هنوز متصل نشده'),
            BotText::ServiceOnline->value => self::part('آنلاین', 'مقدار %connection% وقتی سرویس همین حالا وصل است.', '🟢 آنلاین'),
            BotText::ServiceOffline->value => self::part('آفلاین', 'مقدار %connection% وقتی سرویس وصل نیست.', '⚪ آفلاین'),
            BotText::ServiceUnknown->value => self::part('نامشخص', 'وقتی پنل چیزی را نمی‌داند: آخرین اتصال، وضعیت اتصال، یا دلیل پرداخت ناموفق.', 'نامشخص'),
            BotText::ServiceNotFound->value => self::message('سرویس پیدا نشد', 'وقتی سرویسی که مشتری باز می‌کند دیگر وجود ندارد.', 'این سرویس پیدا نشد.'),
            BotText::ServiceInactive->value => self::popup('سرویس فعال نیست', 'وقتی کاری روی سرویسی خواسته می‌شود که فعال نیست.', 'این سرویس فعال نیست.'),
            BotText::ServiceRefreshed->value => self::popup('اطلاعات به‌روز شد', 'اعلان کوتاه بعد از «به‌روزرسانی اطلاعات».', '✅ اطلاعات به‌روز شد'),
            BotText::ServiceRefreshFailed->value => self::popup('اطلاعات به‌روز نشد', 'اعلان وقتی «به‌روزرسانی اطلاعات» به پنل نمی‌رسد؛ صفحه همان‌طور می‌ماند.', '⚠️ ارتباط با سرور برقرار نشد و اطلاعات به‌روز نشد؛ کمی بعد دوباره تلاش کنید.'),
            BotText::ServiceRefresh->value => self::button('دکمه به‌روزرسانی اطلاعات', 'در صفحه سرویس.', '🔄 به‌روزرسانی اطلاعات'),
            BotText::ServiceLink->value => self::button('دکمه لینک اشتراک', 'در صفحه سرویس، و زیر پیام «لینک جدید ارسال نشد»، وقتی «تحویل سرویس» سرور لینک اشتراک دارد و سرویس لینک دارد.', '🔗 لینک اشتراک'),
            BotText::ServiceConfigsButton->value => self::button('دکمه کانفیگ‌ها', 'در صفحه سرویس، و زیر پیام «لینک جدید ارسال نشد»، وقتی «تحویل سرویس» سرور «کانفیگ» یا «لینک اشتراک و کانفیگ» است؛ کانفیگ‌های سرویس را می‌فرستد.', '📄 کانفیگ‌ها'),
            BotText::ServiceRenew->value => self::button('دکمه تمدید سرویس', 'در صفحه سرویس، جز اکانت تست؛ صفحه پرداخت تمدید همان سرویس را باز می‌کند، یا برای سرویسی که پلن ندارد اول انتخاب پلن تمدید را.', '♻️ تمدید سرویس'),
            BotText::ServiceTransfer->value => self::button('دکمه انتقال سرویس به مشتری دیگر', 'در صفحه سرویس، وقتی «انتقال سرویس» در تنظیمات ربات روشن است، جز اکانت تست؛ شناسه عددی تلگرام گیرنده را می‌پرسد.', '🔁 انتقال سرویس'),
            BotText::TransferAsk->value => self::message('پرسیدن گیرنده انتقال', 'بعد از دکمه «انتقال سرویس»؛ ربات منتظر شناسه عددی تلگرام گیرنده می‌ماند و دکمه بازگشت به صفحه سرویس زیر آن می‌آید.', '🔁 انتقال سرویس <code>%client%</code> به مشتری دیگر

شناسه عددی تلگرام کسی را که سرویس به او منتقل می‌شود بفرستید؛ او باید یک بار این ربات را استارت کرده باشد.

💡 گیرنده شناسه عددی خود را از ربات‌هایی مثل ' . self::LRM . '@userinfobot می‌گیرد.', self::vars('client')),
            BotText::TransferRecipientRefused->value => self::message('گیرنده پذیرفته نشد', 'وقتی شناسه‌ای که مشتری فرستاده درست نیست یا سرویس به آن منتقل نمی‌شود (مشتری این فروشگاه نیست، خود صاحب سرویس است یا مسدود است)؛ ربات منتظر شناسه دیگری می‌ماند.', '⚠️ %reason%

شناسه عددی دیگری بفرستید، یا به صفحه سرویس برگردید.', self::vars('reason', reason: 'چرا سرویس به این شناسه منتقل نمی‌شود'), ['reason']),
            BotText::TransferRefused->value => self::message('انتقال ممکن نیست', 'وقتی این سرویس الان منتقل نمی‌شود: انتقال در تنظیمات خاموش است، سفارشی از آن هنوز باز است، اکانت تست است یا کلاینتش روی سرور نیست، یا مشتری در مدت کوتاهی زیاد تلاش کرده است.', '⚠️ این سرویس الان منتقل نمی‌شود: %reason%', self::vars('reason', reason: 'چرا سرویس منتقل نمی‌شود'), ['reason']),
            BotText::TransferConfirm->value => self::message('پرسش انتقال سرویس', 'وقتی گیرنده پیدا شد، برای تایید مشتری؛ دکمه‌های تایید و انصراف زیر آن می‌آید. اگر مشتری شناسه دیگری بفرستد، همین پرسش برای آن می‌آید.', '🔁 سرویس <code>%client%</code> به این مشتری منتقل شود؟

👤 %name%

با انتقال، سرویس از «سرویس‌های من» شما برداشته می‌شود و به حساب او می‌رود؛ این کار برگشت ندارد.', self::vars('client', 'name', name: 'نام گیرنده در تلگرام، با نام کاربری‌اش اگر دارد'), ['name']),
            BotText::TransferYes->value => self::button('دکمه تایید انتقال', 'زیر پرسش انتقال سرویس.', '✅ تایید انتقال'),
            BotText::TransferExpired->value => self::popup('تایید انتقال گذشته', 'وقتی تایید انتقال دوباره زده می‌شود، یا بعد از اینکه مشتری به بخش دیگری رفته است؛ سرویس منتقل نمی‌شود.', 'این تایید دیگر معتبر نیست؛ برای انتقال، از صفحه سرویس دوباره «انتقال سرویس» را بزنید.'),
            BotText::TransferDone->value => self::message('سرویس منتقل شد', 'بعد از انتقال سرویس، به جای پرسش انتقال؛ دکمه بازگشت به لیست سرویس‌ها زیر آن می‌آید.', '✅ سرویس <code>%client%</code> به %name% منتقل شد و دیگر در «سرویس‌های من» شما نیست.', self::vars('client', 'name', name: 'نام گیرنده در تلگرام، با نام کاربری‌اش اگر دارد')),
            BotText::ServiceReceived->value => self::message('سرویس منتقل‌شده به مشتری', 'وقتی سرویسی به حساب مشتری منتقل می‌شود، از طرف صاحب قبلی‌اش یا پشتیبانی؛ دکمه «مشاهده سرویس» زیر آن می‌آید.', '🎁 سرویس <code>%client%</code> به حساب شما منتقل شد و از این پس در «سرویس‌های من» شماست.

🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%

💡 لینک اتصال در صفحه سرویس است.%link_change%', self::vars(...self::SERVICE) + self::vars('link_change')),
            BotText::ServiceReceivedLinkChange->value => self::part('راهنمای تغییر لینک سرویس منتقل‌شده', 'مقدار %link_change% در پیام «سرویس منتقل‌شده به مشتری»، وقتی سرور سرویس امکان تغییر لینک دارد: صاحب قبلی هنوز لینک سرویس را دارد.', '
🔐 صاحب قبلی این سرویس هنوز لینک آن را دارد؛ برای قطع دستگاه‌های او، در صفحه سرویس «تغییر لینک» را بزنید.'),
            BotText::ServiceReport->value => self::button('دکمه گزارش اختلال', 'در صفحه سرویس؛ تیکت پشتیبانی درباره همان سرویس باز می‌کند.', '⚠️ ارسال گزارش اختلال'),
            BotText::ServiceRotate->value => self::button('دکمه تغییر لینک', 'در صفحه سرویس، وقتی سرور امکان تغییر لینک دارد.', '⚙️ تغییر لینک'),
            BotText::ServiceBack->value => self::button('دکمه بازگشت به لیست سرویس‌ها', 'پایین صفحه سرویس.', '⬅️ بازگشت به لیست سرویس‌ها'),
            BotText::LinkRequested->value => self::caption('لینک اشتراک', 'بعد از دکمه «لینک اشتراک»؛ همراه عکس کد QR، وقتی ساخت آن روشن است.', '🔗 لینک اشتراک سرویس

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%

<code>%subscription%</code>

💡 برای کپی، روی لینک بزنید.', self::vars(...self::SERVICE), ['subscription']),
            BotText::ConfigsRequested->value => self::message('کانفیگ‌ها', 'بعد از دکمه «کانفیگ‌ها»، به جای صفحه سرویس: کانفیگ‌هایی که آخرین بار از پنل خوانده شد (اگر هنوز خوانده نشده باشد، همان لحظه از پنل خوانده می‌شود)؛ دکمه کد QR کانفیگ‌ها (وقتی ساخت کد QR روشن است) و بازگشت زیر آن می‌آید. اگر کانفیگ‌ها در یک پیام جا نشوند، بقیه در پیام‌های بعدی می‌آیند.', '📄 کانفیگ‌های سرویس

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%

%configs%

💡 برای کپی، روی هر کانفیگ بزنید.', self::vars(...self::CONFIGS_SERVICE), ['configs']),
            BotText::ConfigsQrButton->value => self::button('دکمه کد QR کانفیگ‌ها', 'زیر هر پیام کانفیگ‌ها، وقتی ساخت کد QR روشن است؛ برای هر کانفیگ (تا ۱۰ کانفیگ) یک عکس کد QR می‌فرستد که نام کانفیگ زیر آن است، همه با هم در یک آلبوم. کانفیگی که برای کد QR بیش از حد بلند است فرستاده نمی‌شود.', '🔳 کد QR کانفیگ‌ها'),
            BotText::ConfigsUnavailable->value => self::message('کانفیگ‌ها در دسترس نیست', 'وقتی کانفیگ‌های سرویس باید فرستاده شوند ولی از پنل خوانده نشدند: بعد از دکمه «کانفیگ‌ها» یا «کد QR کانفیگ‌ها»؛ و در پیامی که کانفیگ‌ها را تحویل می‌دهد (مثلا بعد از خرید یا تغییر لینک)، به جای کانفیگ‌ها، وقتی کانفیگ‌های سرویس خوانده نشد.', 'کانفیگ‌های این سرویس الان در دسترس نیست؛ کمی بعد از صفحه سرویس دوباره بگیرید.'),
            BotText::ConfigsNotHandedOver->value => self::popup('کانفیگ‌ها جدا داده نمی‌شوند', 'اعلان وقتی مشتری «کد QR کانفیگ‌ها» را زیر پیام قدیمی‌ای می‌زند و سرور سرویس دیگر کانفیگ تحویل نمی‌دهد («تحویل سرویس» آن «لینک اشتراک» شده است).', 'کانفیگ‌های این سرویس دیگر جدا داده نمی‌شوند؛ لینک اشتراک آن را از صفحه سرویس بگیرید.'),
        ];
    }

    /** @return array<string, Draft> */
    private static function rotation(): array
    {
        return [
            BotText::ServiceRotateConfirm->value => self::message('پرسش تغییر لینک', 'پیش از تغییر لینک، برای تایید مشتری؛ دکمه‌های تایید و انصراف زیر آن می‌آید.', '⚠️ با تغییر لینک، لینک، کانفیگ‌ها یا رمز فعلی از کار می‌افتد و هر دستگاهی که با آن‌ها متصل است قطع می‌شود؛ باید اطلاعات جدید را در دستگاه‌های خود جایگزین کنید.

لینک، کانفیگ‌ها یا رمز سرویس «%client%» تغییر کند؟', self::vars('client')),
            BotText::ServiceRotateYes->value => self::button('دکمه تایید تغییر لینک', 'زیر پرسش تغییر لینک.', '✅ بله، تغییر بده'),
            BotText::ServiceRotateExpired->value => self::popup('تایید تغییر لینک گذشته', 'وقتی تایید تغییر لینک دوباره زده می‌شود، یا بعد از اینکه مشتری به بخش دیگری رفته است؛ لینک تغییر نمی‌کند.', 'این تایید دیگر معتبر نیست؛ برای تغییر لینک، از صفحه سرویس دوباره «تغییر لینک» را بزنید.'),
            BotText::ServiceRotated->value => self::popup('لینک تغییر کرد', 'اعلان کوتاه بعد از تغییر لینک.', '✅ لینک، کانفیگ‌ها یا رمز سرویس تغییر کرد'),
            BotText::ServiceRotateFailed->value => self::message('تغییر لینک ناموفق', 'وقتی پنل لینک را تغییر نمی‌دهد.', '❌ تغییر لینک انجام نشد؛ کمی بعد دوباره تلاش کنید یا با پشتیبانی در تماس باشید.'),
            BotText::ServiceRotatedUnsent->value => self::message('لینک جدید ارسال نشد', 'وقتی لینک تغییر کرد ولی پیام لینک جدید ارسال نشد؛ دکمه «لینک اشتراک» (و «کانفیگ‌ها»، برای سروری که کانفیگ تحویل می‌دهد، یا «مشاهده سرویس»، برای سروری که نام کاربری و رمز تحویل می‌دهد) زیر آن می‌آید.', '⚠️ لینک، کانفیگ‌ها یا رمز سرویس تغییر کرد ولی ارسال آن‌ها ناموفق بود؛ آن‌ها را با دکمه زیر بگیرید.'),
            BotText::LinkRotated->value => self::caption('لینک جدید', 'بعد از تغییر لینک، وقتی «تحویل سرویس» سرور لینک اشتراک دارد؛ همراه عکس کد QR، وقتی ساخت آن روشن است. برای «لینک اشتراک و کانفیگ»، «کانفیگ‌ها بعد از لینک» پشت آن می‌آید و برای «لینک اشتراک و نام کاربری و رمز»، «نام کاربری و رمز بعد از لینک».', '🔄 لینک سرویس شما تغییر کرد

لینک قبلی دیگر کار نمی‌کند؛ لینک جدید را در همه دستگاه‌های خود جایگزین کنید.

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
🗜️ حجم سرویس: %traffic%

🔗 لینک اتصال:

<code>%subscription%</code>', self::vars(...self::SERVICE), ['subscription']),
            BotText::ConfigsRotated->value => self::message('کانفیگ‌های جدید', 'بعد از تغییر لینک، به جای «لینک جدید» وقتی «تحویل سرویس» سرور «کانفیگ» است؛ دکمه کد QR کانفیگ‌ها زیر آن، وقتی ساخت کد QR روشن است. اگر کانفیگ‌های تازه از پنل خوانده نشد، «کانفیگ‌ها در دسترس نیست» در همین متن به جای کانفیگ‌ها می‌آید.', '🔄 کانفیگ‌های سرویس شما تغییر کرد

کانفیگ‌های قبلی دیگر کار نمی‌کنند؛ کانفیگ‌های جدید را در همه دستگاه‌های خود جایگزین کنید.

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
🗜️ حجم سرویس: %traffic%

📄 کانفیگ‌های اتصال:

%configs%', self::vars(...self::CONFIGS_SERVICE), ['configs']),
            BotText::CredentialsRotated->value => self::message('نام کاربری و رمز جدید', 'بعد از تغییر لینک، به جای «لینک جدید» وقتی «تحویل سرویس» سرور «نام کاربری و رمز» است. اگر نام کاربری و رمز تازه از پنل خوانده نشد، «نام کاربری و رمز در دسترس نیست» در همین متن به جای آن‌ها می‌آید.', '🔄 اطلاعات ورود سرویس شما تغییر کرد

رمز قبلی دیگر کار نمی‌کند؛ اطلاعات جدید را در همه دستگاه‌های خود وارد کنید.

🔖 سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
🗜️ حجم سرویس: %traffic%

🔐 اطلاعات ورود:

%credentials%', self::vars(...self::CREDENTIALS_SERVICE), ['credentials']),
        ];
    }

    /** @return array<string, Draft> */
    private static function supportActions(): array
    {
        return [
            BotText::ServiceDisabledBySupport->value => self::message('غیرفعال شدن سرویس', 'وقتی پشتیبانی سرویس را غیرفعال می‌کند.', '⛔️ سرویس <code>%client%</code> توسط پشتیبانی غیرفعال شد.%note%

برای پیگیری با پشتیبانی در تماس باشید.', self::vars('client', 'note')),
            BotText::ServiceEnabledBySupport->value => self::message('فعال شدن دوباره سرویس', 'وقتی پشتیبانی سرویس را دوباره فعال می‌کند.', '✅ سرویس <code>%client%</code> دوباره فعال شد.', self::vars('client')),
            BotText::ServiceMoved->value => self::caption('انتقال سرویس', 'وقتی پشتیبانی سرویس را به سرور دیگری منتقل می‌کند و «تحویل سرویس» سرور جدید لینک اشتراک دارد؛ همراه عکس کد QR لینک جدید، وقتی ساخت آن روشن است. برای «لینک اشتراک و کانفیگ»، «کانفیگ‌ها بعد از لینک» پشت آن می‌آید و برای «لینک اشتراک و نام کاربری و رمز»، «نام کاربری و رمز بعد از لینک».', '🔄 سرویس شما به سرور دیگری منتقل شد

لینک جدید را در همه دستگاه‌های خود جایگزین کنید؛ زمان و حجم باقی‌مانده همان است.

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %traffic%

🔗 لینک اتصال:

<code>%subscription%</code>', self::vars(...self::SERVICE, server: 'نام سرور جدید', traffic: 'حجم سرویس روی سرور جدید (همان باقی‌مانده)'), ['subscription']),
            BotText::ServiceMovedConfigs->value => self::message('انتقال سرویس با کانفیگ', 'وقتی پشتیبانی سرویس را به سرور دیگری منتقل می‌کند و «تحویل سرویس» سرور جدید «کانفیگ» است، به جای «انتقال سرویس»؛ دکمه کد QR کانفیگ‌ها زیر آن، وقتی ساخت کد QR روشن است.', '🔄 سرویس شما به سرور دیگری منتقل شد

کانفیگ‌های جدید را در همه دستگاه‌های خود جایگزین کنید؛ زمان و حجم باقی‌مانده همان است.

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %traffic%

📄 کانفیگ‌های اتصال:

%configs%', self::vars(...self::CONFIGS_SERVICE, server: 'نام سرور جدید', traffic: 'حجم سرویس روی سرور جدید (همان باقی‌مانده)'), ['configs']),
            BotText::ServiceMovedCredentials->value => self::message('انتقال سرویس با نام کاربری و رمز', 'وقتی پشتیبانی سرویس را به سرور دیگری منتقل می‌کند و «تحویل سرویس» سرور جدید «نام کاربری و رمز» است، به جای «انتقال سرویس». اگر نام کاربری و رمز از پنل جدید خوانده نشد، «نام کاربری و رمز در دسترس نیست» به جای آن‌ها می‌آید.', '🔄 سرویس شما به سرور دیگری منتقل شد

اطلاعات ورود جدید را در همه دستگاه‌های خود وارد کنید؛ زمان و حجم باقی‌مانده همان است.

🔖 سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %traffic%

🔐 اطلاعات ورود:

%credentials%', self::vars(...self::CREDENTIALS_SERVICE, server: 'نام سرور جدید', traffic: 'حجم سرویس روی سرور جدید (همان باقی‌مانده)'), ['credentials']),
            BotText::ServiceDeletedBySupport->value => self::message('حذف سرویس', 'وقتی پشتیبانی سرویسی را که هنوز فعال بود حذف می‌کند، یا هر سرویسی را که با حذفش مبلغی به کیف پول مشتری برمی‌گردد (آن مبلغ با «بازگشت وجه حذف سرویس» بعد از توضیح پشتیبانی می‌آید).', '🗑️ سرویس <code>%client%</code> توسط پشتیبانی حذف شد.%note%

برای پیگیری با پشتیبانی در تماس باشید.', self::vars('client', 'note')),
            BotText::ServiceDeletedRefund->value => self::part('بازگشت وجه حذف سرویس', 'در پیام «حذف سرویس»، بعد از توضیح پشتیبانی (همان جای %note%؛ اگر متن «حذف سرویس» %note% نداشته باشد، در پاراگرافی جدا در پایان آن)، وقتی پشتیبانی هنگام حذف بخشی از مبلغی را که برای دوره فعلی سرویس پرداخت شده بود به کیف پول مشتری برگرداند (تنظیمات ربات › کیف پول › بازگشت وجه)؛ وگرنه نمی‌آید.', '
💰 %amount% بابت باقی‌مانده سرویس به کیف پول شما برگشت.', self::vars('amount', amount: 'مبلغی که به کیف پول برگشت'), ['amount']),
            BotText::ServiceTransferredBySupport->value => self::message('انتقال سرویس به مشتری دیگر', 'وقتی پشتیبانی سرویس مشتری را به حساب مشتری دیگری منتقل می‌کند؛ گیرنده پیام «سرویس منتقل‌شده به مشتری» را می‌گیرد.', '🔁 سرویس <code>%client%</code> توسط پشتیبانی به حساب دیگری منتقل شد و دیگر در «سرویس‌های من» شما نیست.%cancelled%

برای پیگیری با پشتیبانی در تماس باشید.', self::vars('client', 'cancelled')),
            BotText::ServiceTransferredOrders->value => self::part('سفارش‌های لغوشده با انتقال سرویس', 'مقدار %cancelled% در پیام «انتقال سرویس به مشتری دیگر»، وقتی سفارش‌های پرداخت‌نشده مشتری برای آن سرویس (تمدید یا حجم، زمان و کاربر اضافه) با انتقال لغو شد؛ سفارشی که رسیدش در انتظار بررسی است لغو نمی‌شود.', '
🧾 سفارش‌های پرداخت‌نشده شما برای این سرویس هم لغو شد: %orders%', self::vars('orders')),
            BotText::ServiceGranted->value => self::message('افزودن زمان و حجم', 'وقتی پشتیبانی به سرویس زمان یا حجم اضافه می‌کند: از صفحه سرور، از «هدیه همگانی» یا برای همین یک سرویس از صفحه اشتراک‌ها.', '🎁 %gift% به سرویس <code>%client%</code> اضافه شد.%note%

📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%', self::vars(...self::SERVICE) + self::vars('gift', 'note')),
        ];
    }

    /** @return array<string, Draft> */
    private static function renewal(): array
    {
        return [
            BotText::RenewChoose->value => self::message('انتخاب سرویس برای تمدید', 'بعد از دکمه «تمدید سرویس» منوی اصلی؛ دکمه سرویس‌هایی که می‌شود تمدید کرد، فعال یا منقضی، زیر آن می‌آید.', '♻️ تمدید سرویس
برای تمدید، روی نام سرویس بزنید.'),
            BotText::RenewNothing->value => self::message('سرویسی برای تمدید نیست', 'وقتی مشتری دکمه «تمدید سرویس» منوی اصلی را می‌زند و سرویسی ندارد که بشود تمدید کرد.', 'شما سرویسی برای تمدید ندارید.'),
            BotText::RenewPickPlan->value => self::message('انتخاب پلن تمدید', 'به جای صفحه پرداخت تمدید، برای سرویسی که پلن ندارد (سرویسی که مشتری با لینکش اضافه کرده یا با سرویس دلخواه ساخته)؛ زیر آن یک دکمه برای هر پلن در حال فروش روی سرور همان سرویس می‌آید — یا، وقتی این پلن‌ها در بیش از یک دسته‌اند، یک دکمه برای هر دسته، مثل «خرید اشتراک» —، و وقتی سرویس دلخواه روشن است دکمه تمدید با سرویس دلخواه — تنها، وقتی پلنی آنجا فروخته نمی‌شود. پلنی که انتخاب شود، بعد از تمدید پلن همان سرویس می‌شود.', '♻️ تمدید سرویس <code>%client%</code>

برای تمدید، یکی از گزینه‌های زیر را انتخاب کنید:', self::vars('client')),
            BotText::RenewCategoryPlans->value => self::message('انتخاب پلن تمدید در دسته', 'بعد از انتخاب دسته در «انتخاب پلن تمدید»، وقتی پلن‌هایی که سرویس بدون پلن می‌تواند رویشان تمدید شود در بیش از یک دسته‌اند؛ یک دکمه برای هر پلن آن دسته زیر آن می‌آید.', '♻️ تمدید سرویس <code>%client%</code>

<b>%category%</b>
یک پلن انتخاب کنید:', self::vars('client', 'category')),
            BotText::RenewNoPlans->value => self::popup('پلنی برای تمدید نیست', 'اعلان وقتی مشتری سرویسی را تمدید می‌کند که پلن ندارد، هیچ پلنی روی سرور آن فروخته نمی‌شود و سرویس دلخواه هم در دسترس نیست — و همین به‌صورت پیام، وقتی مدت تمدید با سرویس دلخواه را نوشته است.', 'فعلا پلنی برای تمدید این سرویس فروخته نمی‌شود؛ با پشتیبانی تماس بگیرید.'),
            BotText::RenewCheckout->value => self::message('صفحه پرداخت تمدید', 'بعد از دکمه «تمدید سرویس» صفحه سرویس، انتخاب سرویس در «تمدید سرویس» منوی اصلی، انتخاب پلن تمدید برای سرویسی که پلن ندارد، یا انتخاب مدت در تمدید با سرویس دلخواه؛ دکمه روش‌های پرداخت زیر آن می‌آید، و وقتی بیش از یک روش تمدید روشن است دکمه روش‌های تمدید بالای آن‌ها (تاریخ اتمام و حجم بعد از تمدید با روش انتخاب‌شده حساب می‌شود). سفارش وقتی ثبت می‌شود که مشتری روش پرداخت را انتخاب کند.', '🧾 <b>تمدید سرویس</b>

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
⏳ مدت: %duration%
🗜️ حجم سرویس: %traffic%
👥 تعداد کاربر: %devices%%devices_from%
💰 مبلغ: <b>%amount%</b>

بعد از تمدید:
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%%leftover%

روش پرداخت را انتخاب کنید:', self::vars(
                'client',
                'plan',
                'devices_from',
                plan: 'نام پلن تمدید؛ در تمدید با سرویس دلخواه، حجم و مدت آن: «سرویس دلخواه · ۵۰ گیگ · ۳۰ روز»',
                duration: 'مدت تمدید (مدت پلن، یا مدت سرویس دلخواه)',
                traffic: 'حجم تمدید (حجم پلن، یا حجم سرویس دلخواه)',
                devices: 'تعداد کاربر هم‌زمان سرویس بعد از تمدید (تعداد کاربر پلن یا سرویس دلخواه؛ کاربرهای اضافه خریده‌شده با پایان دوره خود تمام می‌شوند)',
                amount: 'مبلغ تمدید',
                expires: 'تاریخ پایان سرویس بعد از تمدید',
                remaining: 'حجم باقی‌مانده بعد از تمدید',
                leftover: 'متن «حجم دوره فعلی»، وقتی حجم باقی‌مانده به دوره جدید نمی‌رود؛ یا خالی',
            )),
            BotText::RenewMethodButton->value => self::button('دکمه روش تمدید', 'زیر صفحه پرداخت تمدید، وقتی بیش از یک روش تمدید روشن است: یکی برای هر روش؛ صفحه پرداخت را با آن روش دوباره حساب می‌کند.', '%method%', self::vars('method'), ['method']),
            BotText::RenewMethodChosen->value => self::button('دکمه روش تمدید انتخاب‌شده', 'همان دکمه روش تمدید، برای روشی که صفحه پرداخت با آن حساب شده است.', '✅ %method%', self::vars('method'), ['method']),
            BotText::RenewUnavailable->value => self::popup('تمدید ممکن نیست', 'اعلان وقتی مشتری سرویسی را تمدید می‌کند که الان نمی‌شود: پشتیبانی آن را غیرفعال کرده، پلنش دیگر چیزی تمدید نمی‌کند یا تمدید فعلا در دسترس نیست — و همین به‌صورت پیام، وقتی مدت تمدید با سرویس دلخواه را نوشته است.', 'تمدید این سرویس در حال حاضر ممکن نیست؛ لطفا با پشتیبانی در تماس باشید.'),
            BotText::RenewNotYet->value => self::popup('هنوز زمان تمدید نیست', 'اعلان وقتی مشتری سرویسی را زودتر از آستانه مجاز تمدید (تنظیمات تمدید سرویس) تمدید می‌کند — و همین به‌صورت پیام، وقتی مدت تمدید با سرویس دلخواه را نوشته است.', '⏳ تمدید این سرویس %opens% ممکن است.', self::vars('opens'), ['opens']),
            BotText::RenewUnderWay->value => self::popup('تمدید در جریان است', 'اعلان وقتی برای سرویس یک تمدید در جریان است: رسیدش پیش پشتیبانی است، یا پرداخت شده و در حال انجام است — و همین به‌صورت پیام، وقتی مدت تمدید با سرویس دلخواه را نوشته است.', 'برای این سرویس یک تمدید در حال بررسی یا انجام است؛ نتیجه همین‌جا اعلام می‌شود و نیازی به پرداخت دوباره نیست.'),
            BotText::ServiceAutoRenewOn->value => self::button('دکمه تمدید خودکار: روشن', 'در صفحه سرویس، وقتی تمدید خودکار روشن است.', '🔁 تمدید خودکار: روشن'),
            BotText::ServiceAutoRenewOff->value => self::button('دکمه تمدید خودکار: خاموش', 'در صفحه سرویس، وقتی تمدید خودکار خاموش است.', '🔁 تمدید خودکار: خاموش'),
            BotText::AutoRenewEnabled->value => self::popup('روشن شدن تمدید خودکار', 'اعلان وقتی مشتری تمدید خودکار را روشن می‌کند.', '✅ تمدید خودکار روشن شد: %renews%، %amount% از کیف پول کسر و سرویس تمدید می‌شود.', ['renews' => 'کی تمدید می‌شود: چند روز پیش از پایان سرویس، یا با روش «ریست زمان» کمی پیش از پایان آن', 'days' => 'چند روز پیش از پایان سرویس (روزهای تمدید خودکار)', 'amount' => 'هزینه تمدید']),
            BotText::AutoRenewDisabled->value => self::popup('خاموش شدن تمدید خودکار', 'اعلان کوتاه وقتی مشتری تمدید خودکار را خاموش می‌کند.', 'تمدید خودکار خاموش شد.'),
            BotText::AutoRenewUnavailable->value => self::popup('تمدید خودکار در دسترس نیست', 'اعلان وقتی تمدید خودکار برای سرویس ممکن نیست.', 'تمدید خودکار برای این سرویس در دسترس نیست.'),
            BotText::AutoRenewed->value => self::message('تمدید خودکار انجام شد', 'بعد از تمدید خودکار از کیف پول.', '♻️ سرویس <code>%client%</code> خودکار تمدید شد.

💰 %amount% از کیف پول کسر شد؛ موجودی فعلی: %balance%
🌿 نام سرویس: %plan%
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%%leftover%', self::vars(...self::SERVICE) + self::vars('balance', 'leftover') + ['amount' => 'مبلغ کسرشده از کیف پول']),
            BotText::AutoRenewShort->value => self::message('موجودی کافی برای تمدید خودکار نیست', 'یک بار در هر دوره تمدید، وقتی موجودی کیف پول کم است؛ دکمه افزایش موجودی زیر آن می‌آید.', '⚠️ تمدید خودکار سرویس <code>%client%</code> انجام نشد: موجودی کیف پول کافی نیست.

💰 هزینه تمدید: %amount%
💳 موجودی کیف پول: %balance%
📅 پایان سرویس: %expires%

کیف پول را دست‌کم %missing% شارژ کنید تا سرویس پیش از پایان، خودکار تمدید شود.', self::vars('client', 'balance', 'expires') + ['amount' => 'هزینه تمدید', 'missing' => 'کسری موجودی: مبلغی که شارژ باید بیاورد تا هزینه تمدید پرداخت شود (بدهی کیف پول هم حساب می‌شود)']),
            BotText::Renewed->value => self::message('تمدید انجام شد', 'بعد از تمدید سرویس از ربات — همان لحظه وقتی از کیف پول پرداخت شد، یا بعد از تایید رسید —، و وقتی تمدیدی که پرداخت شده بود بعدا تحویل می‌شود.', '♻️ سرویس <code>%client%</code> تمدید شد.

🌿 نام سرویس: %plan%
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%%leftover%', self::vars(...self::SERVICE) + self::vars('leftover')),
            BotText::RenewalLeftoverUntil->value => self::part('حجم دوره فعلی', 'مقدار %leftover% در پیام‌های تمدید و خطی زیر صفحه سرویس، وقتی حجم باقی‌مانده به دوره جدید نمی‌رود.', '

⏳ %expiring% از حجم باقی‌مانده مال دوره فعلی است و فقط تا %date% قابل استفاده است؛ از آن روز دوره جدید با %next% شروع می‌شود.', self::vars('expiring', 'date', 'next')),
            BotText::RenewalLeftoverCarried->value => self::part('انتقال حجم باقی‌مانده', 'مقدار %leftover% در پیام‌های تمدید، وقتی حجم باقی‌مانده به دوره جدید منتقل شد.', '

📥 حجم باقی‌مانده دوره قبل هم به دوره جدید منتقل شد.'),
            BotText::RenewalDevicesFrom->value => self::part('تعداد کاربر از پایان دوره', 'مقدار %devices_from% در صفحه پرداخت تمدید، وقتی تعداد کاربر تمدید از پایان دوره فعلی اعمال می‌شود؛ کاربرهای اضافه خریده‌شده تا آن روز می‌مانند.', ' (از %date%)', self::vars('date')),
            BotText::RenewFailed->value => self::message('تمدید ناموفق', 'وقتی تمدید پرداخت شد ولی روی سرور انجام نشد.', 'پرداخت تمدید سرویس <code>%client%</code> ثبت شد ولی تمدید روی سرور انجام نشد. پشتیبانی به‌زودی آن را انجام می‌دهد؛ نیازی به پرداخت دوباره نیست.', self::vars('client')),
        ];
    }

    /** @return array<string, Draft> */
    private static function extras(): array
    {
        return [
            BotText::ServiceExtraTraffic->value => self::button('دکمه حجم اضافه', 'در صفحه سرویس، و در صفحه پرداخت تمدیدی که از فهرست «♻️ تمدید سرویس» باز شده، وقتی فروشگاه برای این سرویس حجم اضافه می‌فروشد.', '🔋 حجم اضافه'),
            BotText::ServiceExtraTime->value => self::button('دکمه زمان اضافه', 'در صفحه سرویس، و در صفحه پرداخت تمدیدی که از فهرست «♻️ تمدید سرویس» باز شده، وقتی فروشگاه برای این سرویس زمان اضافه می‌فروشد.', '⏳ زمان اضافه'),
            BotText::ServiceExtraDevices->value => self::button('دکمه کاربر اضافه', 'در صفحه سرویس، و در صفحه پرداخت تمدیدی که از فهرست «♻️ تمدید سرویس» باز شده، وقتی فروشگاه برای این سرویس کاربر اضافه می‌فروشد.', '👥 کاربر اضافه'),
            BotText::ExtraTrafficMenu->value => self::message('صفحه حجم اضافه', 'بعد از دکمه «حجم اضافه» صفحه سرویس؛ دکمه حجم‌های پیشنهادی، هر کدام با قیمتش، زیر آن می‌آید. سفارش وقتی ثبت می‌شود که مشتری روش پرداخت را انتخاب کند.', '🔋 <b>خرید حجم اضافه</b>

👤 نام کاربری سرویس: <code>%client%</code>
📥 حجم باقی‌مانده: %remaining%
📅 تاریخ اتمام: %expires%%typed%', self::vars('client', 'remaining', 'expires', typed: 'متن «حجم دلخواه»، وقتی مشتری می‌تواند حجم دلخواه بنویسد؛ یا خالی')),
            BotText::ExtraTrafficTyped->value => self::part('حجم دلخواه', 'مقدار %typed% در صفحه حجم اضافه، وقتی قیمت هر گیگابایت تعیین شده و مشتری می‌تواند حجم دلخواه بنویسد.', '

✏️ برای حجم دلخواه، عددی بین %least% تا %most% گیگابایت بنویسید؛ هر گیگابایت %unit_price%.', self::vars(least: 'کمترین حجم دلخواه', most: 'بیشترین حجم دلخواه', unit_price: 'قیمت هر گیگابایت برای این مشتری، بعد از بیشترین تخفیف خودکار او')),
            BotText::ExtraTimeMenu->value => self::message('صفحه زمان اضافه', 'بعد از دکمه «زمان اضافه» صفحه سرویس؛ دکمه زمان‌های پیشنهادی، هر کدام با قیمتش، زیر آن می‌آید. سفارش وقتی ثبت می‌شود که مشتری روش پرداخت را انتخاب کند.', '⏳ <b>خرید زمان اضافه</b>

👤 نام کاربری سرویس: <code>%client%</code>
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%%restart%%typed%', self::vars('client', 'expires', 'remaining', 'restart', typed: 'متن «زمان دلخواه»، وقتی مشتری می‌تواند تعداد روز دلخواه بنویسد؛ یا خالی')),
            BotText::ExtraTimeRestart->value => self::part('زمان تمام‌شده', 'مقدار %restart% در صفحه زمان اضافه، وقتی زمان سرویس تمام شده است.', '

⏳ زمان این سرویس تمام شده است؛ روزهایی که می‌خرید از اولین اتصال بعدی شما شمرده می‌شود.'),
            BotText::ExtraTimeTyped->value => self::part('زمان دلخواه', 'مقدار %typed% در صفحه زمان اضافه، وقتی قیمت هر روز تعیین شده و مشتری می‌تواند تعداد روز دلخواه بنویسد.', '

✏️ برای زمان دلخواه، تعداد روز را بین %least% تا %most% بنویسید؛ هر روز %unit_price%.', self::vars(least: 'کمترین تعداد روز دلخواه', most: 'بیشترین تعداد روز دلخواه', unit_price: 'قیمت هر روز برای این مشتری، بعد از بیشترین تخفیف خودکار او')),
            BotText::ExtraDevicesMenu->value => self::message('صفحه کاربر اضافه', 'بعد از دکمه «کاربر اضافه» صفحه سرویس؛ دکمه تعدادهای پیشنهادی، هر کدام با قیمتش، زیر آن می‌آید. قیمت هر کاربر برای ۳۰ روز است و به نسبت روزهای مانده از دوره فعلی سرویس حساب می‌شود؛ کاربرهای اضافه تا پایان همان دوره می‌مانند و تمدید، تعداد کاربر خودش را می‌آورد. سفارش وقتی ثبت می‌شود که مشتری روش پرداخت را انتخاب کند.', '👥 <b>خرید کاربر اضافه</b>

👤 نام کاربری سرویس: <code>%client%</code>
👥 تعداد کاربر: %devices%
📅 تاریخ اتمام: %expires%

💡 قیمت‌ها برای %days_left% مانده از دوره فعلی سرویس حساب شده است؛ کاربرهای اضافه تا پایان همین دوره می‌مانند و برای دوره بعد از تمدید باید دوباره بخرید.%typed%', self::vars('client', 'expires', 'days_left', devices: 'تعداد کاربر هم‌زمان سرویس', typed: 'متن «تعداد کاربر دلخواه»، وقتی مشتری می‌تواند تعداد دلخواه بنویسد؛ یا خالی')),
            BotText::ExtraDevicesTyped->value => self::part('تعداد کاربر دلخواه', 'مقدار %typed% در صفحه کاربر اضافه، وقتی قیمت هر کاربر تعیین شده و مشتری می‌تواند تعداد دلخواه بنویسد.', '

✏️ برای تعداد دلخواه، عددی بین %least% تا %most% کاربر بنویسید؛ هر کاربر %unit_price%.', self::vars(least: 'کمترین تعداد کاربر دلخواه', most: 'بیشترین تعداد کاربر دلخواه', unit_price: 'قیمت هر کاربر برای روزهای مانده از دوره فعلی سرویس، بعد از بیشترین تخفیف خودکار مشتری')),
            BotText::ExtraOption->value => self::button('دکمه مقدار پیشنهادی', 'دکمه‌های صفحه حجم، زمان و کاربر اضافه: هر حجم، زمان یا تعداد کاربر پیشنهادی با قیمتش.', '%extra% · %amount%', self::vars('extra', amount: 'قیمت آن')),
            BotText::ExtraInvalid->value => self::message('مقدار دلخواه نامعتبر', 'وقتی مشتری در صفحه حجم، زمان یا کاربر اضافه عددی می‌نویسد که فروخته نمی‌شود.', 'این مقدار فروخته نمی‌شود؛ عددی بین %least% تا %most% بنویسید.', self::vars('least', 'most')),
            BotText::ExtraTrafficCheckout->value => self::message('صفحه پرداخت حجم اضافه', 'بعد از انتخاب یا نوشتن حجم در صفحه حجم اضافه؛ دکمه روش‌های پرداخت زیر آن می‌آید.', '🧾 <b>خرید حجم اضافه</b>

👤 نام کاربری سرویس: <code>%client%</code>
🔋 حجم اضافه: %extra_traffic%
💰 مبلغ: <b>%amount%</b>

بعد از خرید:
📥 حجم باقی‌مانده: %remaining%
📅 تاریخ اتمام: %expires%

روش پرداخت را انتخاب کنید:', self::vars('client', 'extra_traffic', amount: 'مبلغ خرید', remaining: 'حجم باقی‌مانده بعد از خرید', expires: 'تاریخ پایان سرویس')),
            BotText::ExtraTimeCheckout->value => self::message('صفحه پرداخت زمان اضافه', 'بعد از انتخاب یا نوشتن تعداد روز در صفحه زمان اضافه؛ دکمه روش‌های پرداخت زیر آن می‌آید.', '🧾 <b>خرید زمان اضافه</b>

👤 نام کاربری سرویس: <code>%client%</code>
⏳ زمان اضافه: %extra_time%
💰 مبلغ: <b>%amount%</b>

بعد از خرید:
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%

روش پرداخت را انتخاب کنید:', self::vars('client', 'extra_time', amount: 'مبلغ خرید', expires: 'تاریخ پایان سرویس بعد از خرید', remaining: 'حجم باقی‌مانده')),
            BotText::ExtraDevicesCheckout->value => self::message('صفحه پرداخت کاربر اضافه', 'بعد از انتخاب یا نوشتن تعداد در صفحه کاربر اضافه؛ دکمه روش‌های پرداخت زیر آن می‌آید. کاربرهای اضافه تا پایان دوره فعلی سرویس می‌مانند: تا تاریخ اتمام، یا اگر زودتر تمدید شده تا شروع دوره تمدید.', '🧾 <b>خرید کاربر اضافه</b>

👤 نام کاربری سرویس: <code>%client%</code>
👥 کاربر اضافه: %extra_devices%
💰 مبلغ: <b>%amount%</b> (برای %days_left%)

بعد از خرید:
👥 تعداد کاربر: %devices%
📅 تاریخ اتمام: %expires%

💡 کاربرهای اضافه تا پایان دوره فعلی سرویس می‌مانند.

روش پرداخت را انتخاب کنید:', self::vars('client', 'extra_devices', 'days_left', amount: 'مبلغ خرید', devices: 'تعداد کاربر هم‌زمان سرویس بعد از خرید', expires: 'تاریخ پایان سرویس')),
            BotText::ExtraUnavailable->value => self::popup('خرید حجم، زمان یا کاربر ممکن نیست', 'اعلان وقتی مشتری برای سرویسی حجم، زمان یا کاربر اضافه می‌خرد که الان نمی‌شود: پشتیبانی آن را غیرفعال کرده، تمام شده، یا فروشگاه دیگر برایش نمی‌فروشد — و همین به‌صورت پیام، وقتی مقداری را نوشته است.', 'خرید حجم، زمان یا کاربر اضافه برای این سرویس در حال حاضر ممکن نیست.'),
            BotText::ExtraTrafficAdded->value => self::message('حجم اضافه شد', 'بعد از خرید حجم اضافه — همان لحظه وقتی از کیف پول پرداخت شد، یا بعد از تایید رسید —، و وقتی خریدی که پرداخت شده بود بعدا تحویل می‌شود.', '✅ %extra_traffic% به سرویس <code>%client%</code> اضافه شد.

📥 حجم باقی‌مانده: %remaining%
📅 تاریخ اتمام: %expires%', self::vars(...self::SERVICE) + self::vars('extra_traffic')),
            BotText::ExtraTimeAdded->value => self::message('زمان اضافه شد', 'بعد از خرید زمان اضافه — همان لحظه وقتی از کیف پول پرداخت شد، یا بعد از تایید رسید —، و وقتی خریدی که پرداخت شده بود بعدا تحویل می‌شود.', '✅ %extra_time% به زمان سرویس <code>%client%</code> اضافه شد.

📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%', self::vars(...self::SERVICE) + self::vars('extra_time')),
            BotText::ExtraDevicesAdded->value => self::message('کاربر اضافه شد', 'بعد از خرید کاربر اضافه — همان لحظه وقتی از کیف پول پرداخت شد، یا بعد از تایید رسید —، و وقتی خریدی که پرداخت شده بود بعدا تحویل می‌شود.', '✅ %extra_devices% به سرویس <code>%client%</code> اضافه شد.

👥 تعداد کاربر: %devices%
📅 تاریخ اتمام: %expires%', self::vars(...self::SERVICE) + self::vars('extra_devices', devices: 'تعداد کاربر هم‌زمان سرویس بعد از خرید')),
            BotText::ExtraFailed->value => self::message('خرید حجم، زمان یا کاربر ناموفق', 'وقتی خرید حجم، زمان یا کاربر اضافه پرداخت شد ولی روی سرور انجام نشد.', 'پرداخت شما ثبت شد ولی %extra% به سرویس <code>%client%</code> اضافه نشد. پشتیبانی به‌زودی آن را انجام می‌دهد؛ نیازی به پرداخت دوباره نیست.', self::vars('client', 'extra')),
        ];
    }

    /** @return array<string, Draft> */
    private static function reminders(): array
    {
        return [
            BotText::ExpiryReminder->value => self::message('یادآوری پایان سرویس', 'چند روز پیش از پایان سرویس، وقتی این یادآوری روشن است؛ دکمه «مشاهده سرویس» زیر آن می‌آید.', '⏳ سرویس <code>%client%</code> رو به پایان است.

📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%

برای اینکه سرویس قطع نشود، پیش از پایان تمدیدش کنید.%hint%', self::vars(...self::SERVICE) + self::vars('hint')),
            BotText::TrafficReminder->value => self::message('یادآوری پایان حجم', 'وقتی بیشتر حجم سرویس مصرف شده، وقتی این یادآوری روشن است؛ دکمه «مشاهده سرویس» زیر آن می‌آید.', '⚠️ %percent% از حجم سرویس <code>%client%</code> مصرف شده است.

📥 حجم باقی‌مانده: %remaining% از %traffic%
📅 تاریخ اتمام: %expires%

برای اینکه سرویس قطع نشود، پیش از تمام شدن حجم تمدیدش کنید.', self::vars(...self::SERVICE) + self::vars('percent')),
            BotText::ReminderAutoRenewHint->value => self::part('نکته تمدید خودکار', 'مقدار %hint% در یادآوری پایان سرویس، وقتی سرویس می‌تواند خودکار تمدید شود و تمدید خودکارش خاموش است.', '

💡 با روشن کردن «تمدید خودکار» در صفحه سرویس، سرویس پیش از پایان از کیف پول تمدید می‌شود.'),
            BotText::ReminderOpenService->value => self::button('دکمه مشاهده سرویس', 'زیر پیام‌های یادآوری، زیر پیام تمدید یا حجم، زمان یا کاربر اضافه وقتی از ربات با کیف پول پرداخت شد، زیر پیام سرویسی که به حساب مشتری منتقل شد، زیر اکانت تست تحویل‌شده یا پیام ارسال‌نشدن آن، و زیر «لینک جدید ارسال نشد» برای سروری که نام کاربری و رمز تحویل می‌دهد.', '📊 مشاهده سرویس'),
        ];
    }

    /** @return array<string, Draft> */
    private static function wallet(): array
    {
        return [
            BotText::WalletBalance->value => self::message('موجودی کیف پول', 'بالای صفحه کیف پول؛ تراکنش‌ها و دکمه افزایش موجودی زیر آن می‌آید.', '💳 موجودی کیف پول: <b>%balance%</b>', self::vars('balance')),
            BotText::WalletHistory->value => self::part('آخرین تراکنش‌ها', 'زیر موجودی در صفحه کیف پول.', '

📜 آخرین تراکنش‌ها:
%history%', self::vars('history'), ['history']),
            BotText::WalletHistoryCredit->value => self::part('تراکنش واریز', 'یک خط از آخرین تراکنش‌ها، برای مبلغی که به کیف پول اضافه شد.', '➕ %amount% · %entry% · %when%', self::vars('amount', 'entry', 'when')),
            BotText::WalletHistoryDebit->value => self::part('تراکنش برداشت', 'یک خط از آخرین تراکنش‌ها، برای مبلغی که از کیف پول کم شد.', '➖ %amount% · %entry% · %when%', self::vars('amount', 'entry', 'when')),
            BotText::WalletNoHistory->value => self::part('تراکنشی نیست', 'زیر موجودی، وقتی مشتری هنوز تراکنشی ندارد.', '

هنوز تراکنشی ندارید.'),
            BotText::WalletTopup->value => self::button('دکمه افزایش موجودی', 'در صفحه کیف پول، زیر «موجودی کافی نیست» و زیر پیام کمبود موجودی تمدید خودکار.', '➕ افزایش موجودی'),
            BotText::WalletSend->value => self::button('دکمه انتقال موجودی', 'در صفحه کیف پول کنار «افزایش موجودی»، وقتی «انتقال موجودی» در تنظیمات ربات روشن است؛ شناسه عددی تلگرام گیرنده را می‌پرسد.', '💸 انتقال موجودی'),
            BotText::WalletSendAsk->value => self::message('پرسیدن گیرنده انتقال موجودی', 'بعد از دکمه «انتقال موجودی»؛ ربات منتظر شناسه عددی تلگرام گیرنده می‌ماند و دکمه بازگشت به کیف پول زیر آن می‌آید.', '💸 <b>انتقال موجودی</b>

شناسه عددی تلگرام کسی را که موجودی به او منتقل می‌شود بفرستید؛ او باید یک بار این ربات را استارت کرده باشد.

💳 مبلغ قابل انتقال: از %min% تا %sendable%

💡 گیرنده شناسه عددی خود را از ربات‌هایی مثل ' . self::LRM . '@userinfobot می‌گیرد.', self::vars('min', 'sendable', min: 'کمترین مبلغ انتقال')),
            BotText::WalletSendRecipientRefused->value => self::message('گیرنده انتقال موجودی پذیرفته نشد', 'وقتی شناسه‌ای که مشتری فرستاده درست نیست یا موجودی به آن منتقل نمی‌شود (مشتری این فروشگاه نیست، خود مشتری است یا مسدود است)؛ ربات منتظر شناسه دیگری می‌ماند.', '⚠️ %reason%

شناسه عددی دیگری بفرستید، یا به کیف پول برگردید.', self::vars('reason', reason: 'چرا موجودی به این شناسه منتقل نمی‌شود'), ['reason']),
            BotText::WalletSendRefused->value => self::message('انتقال موجودی ممکن نیست', 'وقتی موجودی منتقل نمی‌شود: انتقال در تنظیمات خاموش است، موجودی کیف پول از کمترین مبلغ انتقال کمتر است یا همان لحظه کم شد، سقف انتقال روزانه پر شده است، یا مشتری در مدت کوتاهی زیاد تلاش کرده است.', '⚠️ انتقال موجودی الان ممکن نیست: %reason%', self::vars('reason', reason: 'چرا موجودی منتقل نمی‌شود'), ['reason']),
            BotText::WalletSendAmount->value => self::message('پرسیدن مبلغ انتقال', 'وقتی گیرنده پیدا شد؛ ربات منتظر مبلغ می‌ماند و دکمه بازگشت به کیف پول زیر آن می‌آید.', '💸 انتقال موجودی به %name%

مبلغ را به تومان بفرستید: از %min% تا %sendable%.
💳 موجودی کیف پول: %balance%', self::vars('name', 'min', 'sendable', 'balance', name: 'نام گیرنده در تلگرام، با نام کاربری‌اش اگر دارد', min: 'کمترین مبلغ انتقال'), ['name']),
            BotText::WalletSendAmountInvalid->value => self::message('مبلغ انتقال نامعتبر', 'وقتی مبلغی که مشتری برای انتقال فرستاده عدد درستی نیست، یا کمتر از کمترین مبلغ انتقال یا بیشتر از مبلغی است که الان می‌تواند منتقل کند؛ ربات منتظر مبلغ دیگری می‌ماند.', 'مبلغ نامعتبر است. عددی از %min% تا %sendable% به تومان بفرستید.', self::vars('min', 'sendable', min: 'کمترین مبلغ انتقال')),
            BotText::WalletSendConfirm->value => self::message('پرسش انتقال موجودی', 'وقتی مبلغ پذیرفته شد، برای تایید مشتری؛ دکمه‌های تایید و انصراف زیر آن می‌آید. اگر مشتری مبلغ دیگری بفرستد، همین پرسش برای آن می‌آید.', '💸 %amount% به این مشتری منتقل شود؟

👤 %name%

💳 موجودی شما بعد از انتقال: %balance%

این کار برگشت ندارد.', self::vars('amount', 'name', 'balance', amount: 'مبلغ انتقال', name: 'نام گیرنده در تلگرام، با نام کاربری‌اش اگر دارد', balance: 'موجودی کیف پول بعد از انتقال'), ['amount', 'name']),
            BotText::WalletSendYes->value => self::button('دکمه تایید انتقال موجودی', 'زیر پرسش انتقال موجودی.', '✅ تایید انتقال'),
            BotText::WalletSendExpired->value => self::popup('تایید انتقال موجودی گذشته', 'وقتی تایید انتقال موجودی دوباره زده می‌شود، یا بعد از اینکه مشتری به بخش دیگری رفته است؛ موجودی منتقل نمی‌شود.', 'این تایید دیگر معتبر نیست؛ برای انتقال، از کیف پول دوباره «انتقال موجودی» را بزنید.'),
            BotText::WalletSendDone->value => self::message('موجودی منتقل شد', 'بعد از انتقال موجودی، به جای پرسش انتقال؛ دکمه بازگشت به کیف پول زیر آن می‌آید.', '✅ %amount% به %name% منتقل شد.
💳 موجودی کیف پول: %balance%', self::vars('amount', 'name', 'balance', amount: 'مبلغ انتقال', name: 'نام گیرنده در تلگرام، با نام کاربری‌اش اگر دارد')),
            BotText::WalletSent->value => self::message('موجودی شما منتقل شد', 'به فرستنده انتقال موجودی: همیشه در اعلان‌های وب‌سایت او، و وقتی از وب‌سایت منتقل کرده در تلگرام هم (در ربات، پیام «موجودی منتقل شد» جای آن است).', '💸 %amount% از کیف پول شما به %name% منتقل شد.
💳 موجودی کیف پول: %balance%', self::vars('amount', 'name', 'balance', amount: 'مبلغ انتقال', name: 'نام گیرنده در تلگرام، با نام کاربری‌اش اگر دارد')),
            BotText::WalletReceived->value => self::message('موجودی به شما منتقل شد', 'وقتی مشتری دیگری از کیف پول خودش موجودی به کیف پول این مشتری منتقل می‌کند.', '💰 %amount% از طرف %name% به کیف پول شما منتقل شد.
💳 موجودی کیف پول: %balance%', self::vars('amount', 'name', 'balance', amount: 'مبلغ انتقال', name: 'نام فرستنده در تلگرام، با نام کاربری‌اش اگر دارد')),
            BotText::WalletCharged->value => self::message('شارژ کیف پول', 'بعد از شارژ موفق کیف پول.', '✅ کیف پول شما شارژ شد.
موجودی جدید: <b>%balance%</b>', self::vars('balance')),
            BotText::TopupPick->value => self::message('انتخاب مبلغ شارژ', 'بعد از «افزایش موجودی»؛ دکمه مبلغ‌ها و «مبلغ دلخواه» زیر آن می‌آید.', 'مبلغ شارژ را انتخاب کنید، یا مبلغ دلخواه خود را بفرستید (حداقل %min%):', self::vars('min')),
            BotText::TopupCustom->value => self::button('دکمه مبلغ دلخواه', 'زیر انتخاب مبلغ شارژ.', '✏️ مبلغ دلخواه'),
            BotText::TopupAsk->value => self::message('پرسش مبلغ دلخواه', 'بعد از «مبلغ دلخواه».', 'مبلغ شارژ را به تومان بفرستید (حداقل %min%):', self::vars('min')),
            BotText::TopupInvalid->value => self::message('مبلغ نامعتبر', 'وقتی مبلغی که مشتری فرستاده عدد درستی نیست یا از حداقل کمتر است.', 'مبلغ نامعتبر است. یک عدد به تومان بفرستید، حداقل %min%.', self::vars('min')),
            BotText::TopupFailed->value => self::message('شارژ ناموفق', 'وقتی پرداخت انجام شد ولی شارژ کیف پول انجام نشد.', 'پرداخت ثبت شد ولی شارژ کیف پول انجام نشد. پشتیبانی به‌زودی درستش می‌کند؛ نیازی به پرداخت دوباره نیست.'),
            BotText::WalletCredit->value => self::part('اعتبار نمایندگی', 'زیر موجودی در صفحه کیف پول، برای نماینده‌ای که اعتبار خرید دارد.', '
🏦 اعتبار خرید نمایندگی: %credit%', self::vars('credit')),
        ];
    }

    /** @return array<string, Draft> */
    private static function referral(): array
    {
        return [
            BotText::ReferralScreen->value => self::message('زیرمجموعه‌گیری', 'صفحه «زیرمجموعه‌گیری»: لینک دعوت مشتری، شرط پورسانت و آمار او؛ دکمه ارسال لینک زیر آن می‌آید.', '👥 <b>زیرمجموعه‌گیری</b>

%terms%

🔗 لینک دعوت شما:
<code>%link%</code>

👤 تعداد زیرمجموعه‌ها: %referrals%
💰 پورسانت دریافتی: %earned%', self::vars('terms', 'link', 'referrals', 'earned'), ['link']),
            BotText::ReferralTermsEvery->value => self::part('شرط پورسانت: هر پرداخت', 'مقدار %terms% در صفحه زیرمجموعه‌گیری، وقتی هر پرداخت زیرمجموعه پورسانت دارد.', 'دوستانتان را با لینک زیر به ربات دعوت کنید؛ از هر پرداخت موفق آن‌ها %rate% به عنوان پورسانت به کیف پول شما اضافه می‌شود.', self::vars('rate')),
            BotText::ReferralTermsFirst->value => self::part('شرط پورسانت: اولین پرداخت', 'مقدار %terms% در صفحه زیرمجموعه‌گیری، وقتی فقط اولین پرداخت هر زیرمجموعه پورسانت دارد.', 'دوستانتان را با لینک زیر به ربات دعوت کنید؛ از اولین پرداخت موفق هر کدام از آن‌ها %rate% به عنوان پورسانت به کیف پول شما اضافه می‌شود.', self::vars('rate')),
            BotText::ReferralTermsRenewal->value => self::part('پورسانت تمدید', 'زیر شرط پورسانت در صفحه زیرمجموعه‌گیری، وقتی هر پرداخت پورسانت دارد و درصد پورسانت تمدید سرویس با درصد پورسانت فرق دارد.', 'پورسانت تمدید سرویس‌ها %rate% است.', self::vars('rate', rate: 'درصد پورسانت تمدید، از تنظیمات ربات')),
            BotText::ReferralTermsNoRenewal->value => self::part('تمدید بدون پورسانت', 'زیر شرط پورسانت در صفحه زیرمجموعه‌گیری، وقتی هر پرداخت پورسانت دارد ولی تمدید سرویس پورسانت ندارد.', 'تمدید سرویس‌ها پورسانت ندارد.'),
            BotText::ReferralTermsGiftBoth->value => self::part('هدیه شروع: هر دو', 'در صفحه زیرمجموعه‌گیری، وقتی هدیه شروع هم به معرف و هم به زیرمجموعه داده می‌شود.', '
🎁 هدیه شروع: %trigger% هر دوستتان، %you% به کیف پول شما و %friend% به کیف پول خود او اضافه می‌شود.', self::vars('trigger', 'you', 'friend')),
            BotText::ReferralTermsGiftYou->value => self::part('هدیه شروع: معرف', 'در صفحه زیرمجموعه‌گیری، وقتی هدیه شروع فقط به معرف داده می‌شود.', '
🎁 هدیه شروع: %trigger% هر دوستتان، %you% به کیف پول شما اضافه می‌شود.', self::vars('trigger', 'you')),
            BotText::ReferralTermsGiftFriend->value => self::part('هدیه شروع: زیرمجموعه', 'در صفحه زیرمجموعه‌گیری، وقتی هدیه شروع فقط به زیرمجموعه داده می‌شود.', '
🎁 هدیه شروع: دوستانتان %trigger% خود، %friend% به کیف پولشان هدیه می‌گیرند.', self::vars('trigger', 'friend')),
            BotText::ReferralTermsReward->value => self::part('جایزه دعوت', 'در صفحه زیرمجموعه‌گیری، وقتی جایزه دعوت روشن است: به ازای هر چند زیرمجموعه‌ای که خرید کنند، یک سرویس رایگان.', '
🏆 جایزه دعوت: به ازای هر %invites% دوستی که خرید کنند، یک سرویس «%plan%» رایگان می‌گیرید.', self::vars('invites', 'plan', plan: 'پلن جایزه دعوت')),
            BotText::ReferralShare->value => self::button('دکمه ارسال لینک', 'زیر صفحه زیرمجموعه‌گیری؛ پنجره اشتراک‌گذاری تلگرام را با لینک دعوت باز می‌کند.', '📤 ارسال لینک برای دوستان'),
            BotText::ReferralOff->value => self::message('زیرمجموعه‌گیری خاموش', 'صفحه «زیرمجموعه‌گیری»، وقتی زیرمجموعه‌گیری در تنظیمات ربات خاموش است.', 'زیرمجموعه‌گیری فعلا فعال نیست.'),
            BotText::ReferralJoined->value => self::message('زیرمجموعه جدید', 'به معرف، وقتی کسی اولین بار با لینک دعوت او وارد ربات می‌شود.', '🎉 یک زیرمجموعه جدید با لینک دعوت شما وارد ربات شد.', ['name' => 'نام زیرمجموعه جدید']),
            BotText::ReferralCommission->value => self::message('دریافت پورسانت', 'به معرف، وقتی پرداخت یکی از زیرمجموعه‌هایش پورسانت دارد و به کیف پول او اضافه می‌شود.', '💰 %commission% پورسانت زیرمجموعه به کیف پول شما اضافه شد.
موجودی جدید: <b>%balance%</b>', self::vars('commission', 'paid', 'balance')),
            BotText::ReferralCommissionTakenBack->value => self::message('برگشت پورسانت', 'به معرف، وقتی شارژ کیف پولی از زیرمجموعه‌اش که برای او پورسانت آورده بود بازپرداخت می‌شود (پولش بیرون از فروشگاه به مشتری برمی‌گردد) و همان پورسانت از کیف پول او برداشته می‌شود. بازپرداخت خرید یا تمدید پورسانت را برنمی‌دارد.', '↩️ %commission% پورسانت زیرمجموعه از کیف پول شما برداشته شد؛ شارژ کیف پولی که آن را آورده بود بازپرداخت شد.
موجودی جدید: <b>%balance%</b>', self::vars('commission', 'balance')),
            BotText::ReferralStartGiftReferrer->value => self::message('هدیه شروع معرف', 'به معرف، وقتی هدیه شروع یک زیرمجموعه (با عضویت یا اولین خرید او، به انتخاب تنظیمات ربات) به کیف پولش اضافه می‌شود.', '🎁 %amount% هدیه شروع بابت زیرمجموعه جدیدتان به کیف پول شما اضافه شد.
موجودی جدید: <b>%balance%</b>', self::vars('amount', 'name', 'balance', amount: 'هدیه شروع معرف', name: 'نام زیرمجموعه')),
            BotText::ReferralStartGiftInvitee->value => self::message('هدیه شروع زیرمجموعه', 'به زیرمجموعه، وقتی هدیه شروع او (با عضویت یا اولین خرید، به انتخاب تنظیمات ربات) به کیف پولش اضافه می‌شود.', '🎁 %amount% هدیه شروع به کیف پول شما اضافه شد؛ به خاطر عضویت با لینک دعوت دوستتان.
موجودی جدید: <b>%balance%</b>', self::vars('amount', 'balance', amount: 'هدیه شروع زیرمجموعه')),
            BotText::ReferralRewarded->value => self::message('جایزه دعوت', 'به معرف، وقتی زیرمجموعه‌های خریدارش به تعداد جایزه دعوت می‌رسند و یک سرویس رایگان به او داده می‌شود؛ خود سرویس جدا می‌آید.', '🏆 جایزه دعوت: %buyers% نفر از دوستانی که دعوت کردید خرید کرده‌اند و یک سرویس «%plan%» رایگان به شما هدیه داده شد.', self::vars('buyers', 'plan', plan: 'پلن جایزه دعوت')),
        ];
    }

    /** @return array<string, Draft> */
    private static function agency(): array
    {
        $group = 'agency';
        $price = ['price' => 'قیمت هر گیگابایت برای نماینده'];
        $left = ['traffic' => 'حجم باقی‌مانده ربات نماینده'];
        $ends = ['date' => 'تاریخ و ساعت پایان نمایندگی'];

        return [
            BotText::AgencyOff->value => self::message('نمایندگی خاموش', 'صفحه «نمایندگی»، وقتی نمایندگی در تنظیمات ربات خاموش است.', 'نمایندگی فعلا فعال نیست.'),
            BotText::AgencyTerms->value => self::message('معرفی نمایندگی', 'صفحه «نمایندگی» برای کسی که هنوز نماینده نیست؛ دکمه «درخواست نمایندگی» زیر آن می‌آید.', '🤝 <b>نمایندگی</b>

نماینده‌ها ربات فروش خودشان را دارند: پلن‌ها، قیمت‌ها، روش‌های پرداخت و مشتری‌هایش مال خودشان است و سرویس‌ها روی سرورهای ما ساخته می‌شوند. حجمی که ربات می‌فروشد را از همین‌جا می‌خرند.

قیمت هر گیگابایت در هر سطح:
%levels%

برای شروع درخواست بدهید؛ پشتیبانی آن را بررسی می‌کند و نتیجه همین‌جا اعلام می‌شود.', self::vars('levels')),
            BotText::AgencyLevelLine->value => self::part('سطح نمایندگی در معرفی', 'یک خط از %levels% در معرفی نمایندگی، برای هر سطح.', '• %level%: هر گیگابایت %price%', self::vars('level') + ['price' => 'قیمت هر گیگابایت این سطح']),
            BotText::AgencyNoLevels->value => self::part('هنوز سطحی نیست', 'مقدار %levels% در معرفی نمایندگی، وقتی هنوز سطحی ساخته نشده است.', 'به‌زودی اعلام می‌شود'),
            BotText::AgencyApply->value => self::button('دکمه درخواست نمایندگی', 'زیر معرفی نمایندگی.', '📝 درخواست نمایندگی'),
            BotText::AgencyAskNote->value => self::message('پرسش توضیح درخواست', 'بعد از «درخواست نمایندگی»؛ آنچه مشتری می‌نویسد همراه درخواست به پشتیبانی می‌رسد.', 'درباره خودتان و فروشتان چند خط بنویسید (مثلا کانال یا تعداد مشتری‌ها)؛ پشتیبانی آن را همراه درخواست می‌بیند.'),
            BotText::AgencyNoteInvalid->value => self::message('توضیح نامعتبر', 'وقتی مشتری به جای متن چیز دیگری می‌فرستد یا متنش بلند است.', 'لطفا توضیح را به صورت متن و حداکثر ۵۰۰ کاراکتر بفرستید.'),
            BotText::AgencyRequested->value => self::message('ثبت درخواست', 'بعد از اینکه درخواست نمایندگی ثبت شد.', '✅ درخواست نمایندگی شما ثبت شد. نتیجه بررسی همین‌جا به شما اعلام می‌شود.'),
            BotText::AgencyPending->value => self::message('درخواست در حال بررسی', 'صفحه «نمایندگی»، وقتی درخواست مشتری هنوز بررسی نشده است.', '⏳ درخواست نمایندگی شما در حال بررسی است. نتیجه همین‌جا به شما اعلام می‌شود.'),
            BotText::AgencyApproved->value => self::message('تایید نمایندگی', 'وقتی پشتیبانی درخواست نمایندگی را تایید می‌کند.', '🎉 درخواست نمایندگی شما تایید شد!

🏅 سطح: %level%
💾 قیمت هر گیگابایت: %price%
🏦 اعتبار خرید: %credit%

از «نمایندگی» در منوی ربات خودتان را وصل کنید، حجم بخرید و وارد پنل فروشگاهتان شوید.', self::vars('level', 'credit') + $price),
            BotText::AgencyRejected->value => self::message('رد درخواست نمایندگی', 'وقتی پشتیبانی درخواست نمایندگی را رد می‌کند.', '❌ درخواست نمایندگی شما تایید نشد.%note%', self::vars('note')),
            BotText::AgencyChanged->value => self::message('تغییر نمایندگی', 'وقتی پشتیبانی سطح یا اعتبار نماینده را تغییر می‌دهد.', '🔄 نمایندگی شما به‌روز شد.

🏅 سطح: %level%
💾 قیمت هر گیگابایت: %price%
🏦 اعتبار خرید: %credit%', self::vars('level', 'credit') + $price),
            BotText::AgencyRevoked->value => self::message('لغو نمایندگی', 'وقتی پشتیبانی نمایندگی را لغو می‌کند.', '⛔️ نمایندگی شما لغو شد.%note%

ربات فروش شما خاموش شد و ورود به پنل آن دیگر ممکن نیست.', self::vars('note')),
            BotText::AgencyPanel->value => self::message('حساب نمایندگی', 'صفحه «نمایندگی» برای نماینده؛ دکمه‌های خرید حجم، ربات من، ورود به پنل و افزایش موجودی زیر آن می‌آید، و درخواست تمدید نمایندگی وقتی نمایندگی تاریخ پایان دارد.', '🤝 <b>حساب نمایندگی</b>

🏅 سطح: %level% (هر گیگابایت %price%)
💾 حجم باقی‌مانده: %traffic%
💳 موجودی کیف پول: %balance%
🏦 اعتبار خرید: %credit%

🤖 ربات شما: %bot%
👥 مشتری‌ها: %customers%
📦 سرویس‌های فروخته‌شده: %sold%
✅ سرویس‌های فعال: %active%', self::vars('level', 'balance', 'credit', 'bot', 'customers', 'sold', 'active') + $price + $left),
            BotText::AgencyBuyTraffic->value => self::button('دکمه خرید حجم', 'در حساب نمایندگی، و زیر خبر کم آمدن حجم.', '💾 خرید حجم'),
            BotText::AgencyMyBot->value => self::button('دکمه ربات من', 'در حساب نمایندگی.', '🤖 ربات من'),
            BotText::AgencyPanelLogin->value => self::button('دکمه ورود به پنل', 'در حساب نمایندگی و زیر لینک ورود.', '🔐 ورود به پنل'),
            BotText::AgencyTraffic->value => self::message('خرید حجم', 'بعد از «خرید حجم»؛ دکمه حجم‌های پیشنهادی زیر آن می‌آید.', '💾 <b>خرید حجم</b>

قیمت هر گیگابایت: %price%
حجم باقی‌مانده ربات: %traffic%

یکی از حجم‌ها را بزنید، یا تعداد گیگابایت را بفرستید (حداقل %min%).', $price + $left + ['min' => 'کمترین خرید حجم، به گیگابایت']),
            BotText::AgencyTrafficButton->value => self::button('دکمه حجم پیشنهادی', 'زیر صفحه خرید حجم، یکی برای هر حجم پیشنهادی.', '%traffic% · %amount%', ['traffic' => 'حجم', 'amount' => 'قیمت این حجم']),
            BotText::AgencyTrafficInvalid->value => self::message('حجم نامعتبر', 'وقتی عددی که نماینده برای حجم فرستاده درست نیست، یا کمتر یا بیشتر از حجمی است که یک بار خریده می‌شود.', 'تعداد گیگابایت را به عدد بفرستید؛ بین %min% تا %most% گیگابایت.', ['min' => 'کمترین خرید حجم، به گیگابایت', 'most' => 'بیشترین خرید حجم در یک سفارش، به گیگابایت']),
            BotText::AgencyTrafficCheckout->value => self::message('صفحه پرداخت خرید حجم', 'همان صفحه پرداخت، برای خرید حجم نمایندگی.', '🧾 <b>خرید حجم نمایندگی</b>

حجم: <b>%traffic%</b>
مبلغ: <b>%amount%</b>

روش پرداخت را انتخاب کنید:', ['traffic' => 'حجمی که خریده می‌شود', 'amount' => 'مبلغ']),
            BotText::AgencyTrafficAdded->value => self::message('حجم اضافه شد', 'بعد از پرداخت موفق خرید حجم.', '✅ %traffic% به حجم ربات شما اضافه شد.
حجم باقی‌مانده: <b>%remaining%</b>', ['traffic' => 'حجمی که خریده شد', 'remaining' => 'حجم باقی‌مانده ربات نماینده']),
            BotText::AgencyTrafficFailed->value => self::message('خرید حجم ناموفق', 'وقتی پرداخت انجام شد ولی حجم اضافه نشد.', 'پرداخت ثبت شد ولی افزودن حجم انجام نشد؛ پشتیبانی به‌زودی آن را انجام می‌دهد.'),
            BotText::AgencyTrafficShort->value => self::message('حجم ربات کم است', 'به نماینده، وقتی ربات او سفارشی را به خاطر کم بودن حجم تحویل نداد؛ دکمه خرید حجم زیر آن می‌آید.', '⚠️ حجم ربات شما برای تحویل سفارش ' . self::LRM . '#%order% کافی نیست.
حجم باقی‌مانده: %traffic%

حجم بخرید و سپس در پنل، تحویل سفارش را دوباره امتحان کنید.', self::vars('order') + $left),
            BotText::AgencyExpiryLine->value => self::part('پایان نمایندگی', 'یک خط در حساب نمایندگی و در پیام تایید یا تغییر نمایندگی، وقتی نمایندگی تاریخ پایان دارد.', '📅 پایان نمایندگی: %date%', $ends),
            BotText::AgencyMinimumLine->value => self::part('کف خرید ماهانه', 'یک خط در پیام تایید یا تغییر نمایندگی، وقتی نماینده کف خرید ماهانه دارد.', '📈 کف خرید حجم ماهانه: %minimum%', self::vars('minimum')),
            BotText::AgencyMonthLine->value => self::part('خرید این ماه', 'یک خط در حساب نمایندگی، وقتی نماینده کف خرید ماهانه دارد: خرید حجم ماه جاری و کف آن.', '📈 خرید حجم %month%: %purchased% از کف %minimum%', self::vars('month', 'purchased', 'minimum')),
            BotText::AgencySellingLine->value => self::part('فروش متوقف', 'یک خط در حساب نمایندگی، وقتی فروش ربات نماینده متوقف است.', '⛔️ فروش ربات شما متوقف است: %reason%', ['reason' => 'چرا فروش ربات متوقف است']),
            BotText::AgencyExpiring->value => self::message('نزدیک پایان نمایندگی', 'به نماینده، یک بار چند روز پیش از پایان نمایندگی (روزها از تنظیمات نمایندگی)؛ دکمه درخواست تمدید نمایندگی زیر آن می‌آید.', '⏳ نمایندگی شما %date% به پایان می‌رسد.

از آن به بعد در ربات شما خرید، تمدید، حجم، زمان و کاربر اضافه، شارژ کیف پول و اکانت تست تازه انجام نمی‌شود؛ سرویس‌های فعلی مشتری‌ها کار می‌کنند. برای تمدید نمایندگی، «درخواست تمدید نمایندگی» را بزنید.', $ends),
            BotText::AgencyMinimumShort->value => self::message('کف خرید ماهانه نرسیده', 'به نماینده، یک بار چند روز پیش از پایان ماه وقتی خرید حجمش هنوز به کف خرید ماهانه نرسیده؛ دکمه خرید حجم زیر آن می‌آید.', '📈 تا پایان %month% %days% روز مانده و خرید حجم شما در این ماه %purchased% است؛ کف خرید ماهانه %minimum% است.

اگر تا پایان ماه به کف نرسد، فروش ربات شما متوقف می‌شود.', self::vars('month', 'days', 'purchased', 'minimum', days: 'روزهای مانده تا پایان ماه')),
            BotText::AgencySuspended->value => self::message('توقف فروش ربات', 'به نماینده، وقتی فروش ربات او متوقف می‌شود: با پایان نمایندگی (دکمه درخواست تمدید نمایندگی زیر آن می‌آید)، با نرسیدن خرید ماه به کف خرید ماهانه (دکمه خرید حجم زیر آن می‌آید)، یا به دست پشتیبانی.', '⛔️ فروش ربات شما متوقف شد: %reason%.%note%

ربات، پنل و سرویس‌های فعلی مشتری‌ها کار می‌کنند، ولی خرید، تمدید، حجم، زمان و کاربر اضافه، شارژ کیف پول و اکانت تست تازه انجام نمی‌شود. اگر دلیلش پایان نمایندگی است، «درخواست تمدید نمایندگی» را بزنید؛ اگر کف خرید ماهانه است، با خرید حجم در این ماه به اندازه کف، فروش خودکار باز می‌شود؛ وگرنه با پشتیبانی در تماس باشید.', self::vars('note') + ['reason' => 'چرا فروش ربات متوقف شد']),
            BotText::AgencyResumed->value => self::message('ادامه فروش ربات', 'به نماینده، وقتی فروش ربات او دوباره باز می‌شود.', '✅ فروش ربات شما دوباره باز شد؛ مشتری‌ها از همین حالا می‌توانند خرید و تمدید کنند.'),
            BotText::AgencyRenewalButton->value => self::button('دکمه درخواست تمدید نمایندگی', 'در حساب نمایندگی وقتی نمایندگی تاریخ پایان دارد، و زیر پیام نزدیک پایان نمایندگی و پیام توقف فروش با پایان نمایندگی.', '🔄 درخواست تمدید نمایندگی'),
            BotText::AgencyRenewalRequested->value => self::message('ثبت درخواست تمدید', 'بعد از اینکه نماینده «درخواست تمدید نمایندگی» را زد و درخواستش ثبت شد.', '✅ درخواست تمدید نمایندگی شما ثبت شد. نتیجه بررسی همین‌جا به شما اعلام می‌شود.'),
            BotText::AgencyRenewalPending->value => self::part('درخواست تمدید در حال بررسی', 'یک خط در حساب نمایندگی، وقتی درخواست تمدید نماینده هنوز بررسی نشده است؛ دکمه درخواست تمدید تا آن وقت نمی‌آید.', '⏳ درخواست تمدید نمایندگی شما در حال بررسی است.'),
            BotText::AgencyRenewed->value => self::message('تایید تمدید نمایندگی', 'به نماینده، وقتی پشتیبانی درخواست تمدید نمایندگی را تایید می‌کند.', '✅ درخواست تمدید نمایندگی شما تایید شد.

📅 پایان نمایندگی: %date%', ['date' => 'تاریخ و ساعت پایان تازه نمایندگی، یا «بدون پایان»']),
            BotText::AgencyRenewalRejected->value => self::message('رد درخواست تمدید', 'به نماینده، وقتی پشتیبانی درخواست تمدید نمایندگی را رد می‌کند.', '❌ درخواست تمدید نمایندگی شما تایید نشد.%note%', self::vars('note')),
            BotText::ReceiptOutcomeTraffic->value => self::part('نتیجه رسید: خرید حجم', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد» و پیام «پرداخت آنلاین»، وقتی سفارش خرید حجم نمایندگی است.', 'حجم به ربات شما اضافه می‌شود و همین‌جا خبر می‌دهیم'),
            BotText::AgencyNoBot->value => self::part('ربات هنوز وصل نشده', 'مقدار %bot% در حساب نمایندگی، وقتی نماینده هنوز رباتش را وصل نکرده است.', 'هنوز وصل نشده'),
            BotText::AgencyBotNone->value => self::message('وصل کردن ربات', 'بعد از «ربات من»، وقتی نماینده هنوز رباتش را وصل نکرده است.', '🤖 <b>ربات من</b>

۱. در ' . self::LRM . '@BotFather با دستور ' . self::LRM . '/newbot یک ربات بسازید.
۲. توکنی را که ' . self::LRM . '@BotFather می‌دهد همین‌جا بفرستید.

ربات شما همین حالا راه می‌افتد؛ پلن‌ها، قیمت‌ها، روش‌های پرداخت و متن‌هایش را در پنل خودتان می‌سازید.'),
            BotText::AgencyBotInfo->value => self::message('ربات من', 'بعد از «ربات من»، وقتی ربات نماینده وصل است.', '🤖 ربات شما: %bot%
%status%

اگر توکن ربات را در ' . self::LRM . '@BotFather عوض کردید، توکن تازه را همین‌جا بفرستید.', self::vars('bot') + ['status' => 'وضعیت ربات (یکی از دو متن وضعیت ربات)']),
            BotText::AgencyBotRunning->value => self::part('وضعیت ربات: فعال', 'مقدار %status% در صفحه ربات من، وقتی ربات بدون مشکل کار می‌کند.', '✅ فعال است و به مشتری‌ها جواب می‌دهد.'),
            BotText::AgencyBotProblem->value => self::part('وضعیت ربات: مشکل', 'در صفحه ربات من و حساب نمایندگی، وقتی چیزی جلوی کار ربات را گرفته است.', '⚠️ %reason%', ['reason' => 'آنچه جلوی کار ربات را گرفته']),
            BotText::AgencyBotSaved->value => self::message('ربات وصل شد', 'بعد از اینکه نماینده توکن درست را فرستاد.', '✅ ربات %bot% وصل شد و از همین حالا به مشتری‌ها جواب می‌دهد.

حالا وارد پنل شوید و پلن‌ها و روش‌های پرداخت ربات را بسازید.', self::vars('bot')),
            BotText::AgencyBotRefused->value => self::message('توکن پذیرفته نشد', 'وقتی توکنی که نماینده فرستاده پذیرفته نمی‌شود.', '⚠️ %reason%', ['reason' => 'چرا توکن پذیرفته نشد']),
            BotText::AgencyLogin->value => self::message('لینک ورود به پنل', 'بعد از «ورود به پنل»؛ لینکی که یک بار و برای چند دقیقه کار می‌کند.', '🔐 <b>ورود به پنل نمایندگی</b>

این لینک فقط یک بار و تا %minutes% دقیقه کار می‌کند؛ آن را به کسی ندهید:
%login%', self::vars('minutes', 'login'), ['login']),
        ];
    }

    /** @return array<string, Draft> */
    private static function account(): array
    {
        return [
            BotText::TwoFactorDisabled->value => self::message('خاموش شدن ورود دو مرحله‌ای', 'وقتی پشتیبانی ورود دو مرحله‌ای حساب مشتری در وب‌سایت را خاموش می‌کند (مثلا گوشی‌اش گم شده است).', '🔐 ورود دو مرحله‌ای حساب شما در وب‌سایت توسط پشتیبانی خاموش شد.

از این پس برای ورود با ایمیل، رمز عبور کافی است؛ هر وقت خواستید می‌توانید آن را دوباره از حساب‌تان در وب‌سایت روشن کنید.'),
            BotText::TwoFactorTurnedOn->value => self::message('روشن کردن ورود دو مرحله‌ای', 'وقتی مشتری ورود دو مرحله‌ای حسابش در وب‌سایت را روشن می‌کند.', '🔐 ورود دو مرحله‌ای حساب شما در وب‌سایت روشن شد؛ از این پس برای ورود با ایمیل، کد برنامه احراز هویت هم خواسته می‌شود.

اگر این کار شما نبود، هر چه زودتر با پشتیبانی در تماس باشید.'),
            BotText::TwoFactorTurnedOff->value => self::message('خاموش کردن ورود دو مرحله‌ای', 'وقتی مشتری خودش ورود دو مرحله‌ای حسابش در وب‌سایت را خاموش می‌کند.', '🔐 ورود دو مرحله‌ای حساب شما در وب‌سایت خاموش شد.

اگر این کار شما نبود، رمز عبور حساب‌تان دست کس دیگری است؛ هر چه زودتر آن را عوض کنید و با پشتیبانی در تماس باشید.'),
            BotText::WayInAdded->value => self::message('روش ورود تازه', 'وقتی روش ورود تازه‌ای (تلگرام، گوگل، ایمیل یا شماره موبایل) به حساب مشتری در وب‌سایت اضافه می‌شود.', '🔐 ورود با %way% به حساب شما در وب‌سایت اضافه شد.

اگر این کار شما نبود، هر چه زودتر با پشتیبانی در تماس باشید.', self::vars('way'), ['way']),
            BotText::WayInRemoved->value => self::message('برداشتن روش ورود', 'وقتی یکی از روش‌های ورود حساب مشتری در وب‌سایت برداشته می‌شود.', '🔐 ورود با %way% از حساب شما در وب‌سایت برداشته شد.

اگر این کار شما نبود، هر چه زودتر با پشتیبانی در تماس باشید.', self::vars('way'), ['way']),
            BotText::PasswordChanged->value => self::message('رمز عبور تازه', 'وقتی رمز عبور حساب مشتری در وب‌سایت گذاشته یا عوض می‌شود — از حسابش، یا با «فراموشی رمز عبور».', '🔐 رمز عبور تازه‌ای برای حساب شما در وب‌سایت گذاشته شد.

اگر این کار شما نبود، هر چه زودتر با پشتیبانی در تماس باشید.'),
            BotText::AccountMerged->value => self::message('یکی شدن دو حساب', 'وقتی مشتری حساب دیگری از خودش را با حسابش در وب‌سایت یکی می‌کند.', '🔗 حساب دیگری از شما با این حساب یکی شد؛ سرویس‌ها، سفارش‌ها و کیف پول هر دو از این پس در یک حساب است.

اگر این کار شما نبود، هر چه زودتر با پشتیبانی در تماس باشید.'),
            BotText::SecondStepLocked->value => self::message('کد اشتباه ورود دو مرحله‌ای', 'وقتی کد ورود دو مرحله‌ای حساب مشتری در وب‌سایت آن‌قدر اشتباه وارد می‌شود که ورود با ایمیل مدتی بسته می‌ماند؛ روزی یک بار.', '⚠️ کسی رمز عبور حساب شما در وب‌سایت را درست وارد کرد، ولی کد ورود دو مرحله‌ای را چند بار اشتباه زد؛ ورود با ایمیل و رمز عبور مدتی بسته ماند.

اگر این شما نبودید، رمز عبورتان دست کس دیگری است؛ هر چه زودتر آن را عوض کنید.'),
            BotText::EmailCodesFailed->value => self::message('کد اشتباه ایمیل', 'وقتی کدی که برای ایمیل حساب مشتری در وب‌سایت فرستاده می‌شود (بازیابی رمز عبور یا افزودن ایمیل) آن‌قدر اشتباه وارد می‌شود که تا مدتی کد تازه‌ای به آن ایمیل نمی‌رود؛ روزی یک بار.', '⚠️ کدی که برای ایمیل حساب شما در وب‌سایت فرستاده شد چند بار اشتباه وارد شد؛ تا مدتی کد تازه‌ای به این ایمیل فرستاده نمی‌شود.

اگر این شما نبودید، کسی می‌خواهد با ایمیل شما وارد حساب‌تان شود؛ برای امنیت بیشتر، ورود دو مرحله‌ای را در حساب‌تان روشن کنید.'),
        ];
    }

    /** @return array<string, Draft> */
    private static function support(): array
    {
        return [
            BotText::SupportContact->value => self::message('پشتیبانی', 'صفحه «پشتیبانی»؛ راه تماس از تنظیمات ربات می‌آید.', 'نیاز به کمک دارید؟ با ما در تماس باشید: %contact%', self::vars('contact'), ['contact']),
            BotText::SupportUnavailable->value => self::message('پشتیبانی بدون راه تماس', 'صفحه «پشتیبانی»، وقتی راه تماسی در تنظیمات ربات نیست؛ دکمه‌های «تیکت جدید» و «تیکت‌های من» زیر آن می‌آید.', 'نیاز به کمک دارید؟ با دکمه‌های زیر تیکت پشتیبانی ثبت کنید یا تیکت‌های قبلی خود را ببینید؛ پاسخ پشتیبانی همین‌جا به شما می‌رسد.'),
            BotText::TicketNew->value => self::button('دکمه تیکت جدید', 'در صفحه «پشتیبانی»، و زیر لیست تیکت‌ها وقتی مشتری هنوز تیکتی ندارد.', '📨 تیکت جدید'),
            BotText::TicketMine->value => self::button('دکمه تیکت‌های من', 'در صفحه «پشتیبانی».', '🗂️ تیکت‌های من'),
            BotText::TicketPickService->value => self::message('انتخاب سرویس تیکت', 'بعد از «تیکت جدید»، وقتی مشتری سرویس فعالی دارد؛ دکمه هر سرویس و «بدون سرویس مشخص» زیر آن می‌آید.', '📨 <b>تیکت جدید</b>

تیکت شما درباره کدام سرویس است؟'),
            BotText::TicketNoService->value => self::button('دکمه بدون سرویس مشخص', 'زیر انتخاب سرویس تیکت جدید.', 'بدون سرویس مشخص'),
            BotText::TicketAsk->value => self::message('نوشتن تیکت جدید', 'بعد از انتخاب سرویس — یا «تیکت جدید»، وقتی مشتری سرویسی ندارد —؛ پیام بعدی مشتری تیکت را باز می‌کند و خط اول آن موضوع تیکت می‌شود.', '📨 <b>تیکت جدید</b>%service%

مشکل یا سوال خود را در یک پیام بنویسید؛ خط اول پیام، موضوع تیکت می‌شود.
اگر تصویری دارید، آن را همراه توضیح (کپشن) بفرستید.', self::vars('service')),
            BotText::TicketReportAsk->value => self::message('گزارش اختلال سرویس', 'بعد از «ارسال گزارش اختلال» در صفحه سرویس؛ پیام بعدی مشتری تیکتی درباره همان سرویس باز می‌کند و خط اول آن موضوع تیکت می‌شود.', '⚠️ <b>گزارش اختلال</b>
🔖 سرویس: <code>%client%</code>

مشکل این سرویس را در یک پیام بنویسید: از کی، روی چه دستگاهی و با کدام اینترنت وصل نمی‌شود؛ خط اول پیام، موضوع تیکت می‌شود.
اگر تصویری از خطا دارید، آن را همراه توضیح (کپشن) بفرستید.', self::vars('client')),
            BotText::TicketService->value => self::part('سرویس تیکت', 'مقدار %service% در نوشتن تیکت جدید و صفحه تیکت، وقتی تیکت درباره یکی از سرویس‌های مشتری است.', '
🔖 سرویس: <code>%client%</code>', self::vars('client')),
            BotText::TicketPictureNeedsWords->value => self::message('تصویر بدون توضیح', 'وقتی مشتری برای تیکت تصویری بدون توضیح (کپشن) می‌فرستد؛ تصویر نگه داشته می‌شود و پیام متنی بعدی همراه آن فرستاده می‌شود.', '🖼️ تصویر رسید؛ حالا توضیح آن را در یک پیام بنویسید تا همراه تصویر فرستاده شود.'),
            BotText::TicketTextOnly->value => self::message('فقط متن یا تصویر', 'وقتی مشتری برای تیکت چیزی جز متن یا تصویر می‌فرستد: فایل، ویس، ویدیو، استیکر و مانند آن.', 'برای تیکت فقط متن یا تصویر فرستاده می‌شود؛ پیام خود را بنویسید، یا تصویر را همراه توضیح بفرستید.'),
            BotText::TicketTooShort->value => self::message('پیام کوتاه', 'وقتی پیامی که تیکت جدید را باز می‌کند کوتاه‌تر از آن است که موضوع تیکت شود (کمتر از سه حرف)؛ تصویری که همراهش بود نگه داشته می‌شود.', 'پیام شما خیلی کوتاه است؛ لطفا مشکل یا سوال خود را کمی بیشتر توضیح دهید.%kept%', self::vars('kept')),
            BotText::TicketRefused->value => self::message('پیام پذیرفته نشد', 'وقتی پیام تیکت پذیرفته نمی‌شود: خیلی طولانی است، تیکت به سقف پیام‌ها رسیده، یا مشتری در مدت کوتاهی تیکت یا پیام زیادی فرستاده است؛ تصویری که همراهش بود نگه داشته می‌شود.', '⚠️ %reason%%kept%', self::vars('reason', 'kept', reason: 'چرا پیام پذیرفته نشد'), ['reason']),
            BotText::TicketOpened->value => self::message('ثبت تیکت', 'بعد از اینکه تیکت جدید باز شد؛ دکمه «مشاهده تیکت» زیر آن می‌آید. پیام‌های بعدی مشتری به همین تیکت اضافه می‌شود، تا وقتی به بخش دیگری از ربات برود.', '✅ تیکت ' . self::LRM . '#%ticket% ثبت شد.
📌 موضوع: %subject%

پاسخ پشتیبانی همین‌جا برایتان فرستاده می‌شود. اگر توضیح دیگری دارید، همین حالا بفرستید تا به این تیکت اضافه شود.', self::vars('ticket', 'subject')),
            BotText::TicketMessageSent->value => self::message('ثبت پیام تیکت', 'بعد از هر پیام مشتری به تیکتش؛ دکمه «مشاهده تیکت» زیر آن می‌آید.', '✅ پیام شما به تیکت ' . self::LRM . '#%ticket% اضافه شد.', self::vars('ticket')),
            BotText::TicketView->value => self::button('دکمه مشاهده تیکت', 'زیر ثبت تیکت و ثبت پیام، و زیر پاسخ پشتیبانی و بسته شدن تیکت.', '🗂️ مشاهده تیکت'),
            BotText::TicketsTitle->value => self::message('لیست تیکت‌ها', 'بالای دکمه‌های تیکت‌ها در «تیکت‌های من»؛ تیکتی که تازه‌تر پیام گرفته بالاتر است.', '🗂️ <b>تیکت‌های شما</b>
برای دیدن گفتگو و پاسخ دادن، روی تیکت بزنید.

🟡 در انتظار پاسخ · 🟢 پاسخ داده شده · 🔒 بسته'),
            BotText::TicketsEmpty->value => self::message('تیکتی نیست', 'وقتی مشتری هنوز تیکتی ندارد؛ دکمه «تیکت جدید» زیر آن می‌آید.', 'شما هنوز تیکتی ندارید. برای پرسیدن سوال یا گزارش مشکل، تیکت جدید بفرستید.'),
            BotText::TicketButtonOpen->value => self::button('دکمه تیکت در انتظار پاسخ', 'در لیست تیکت‌ها، برای تیکتی که منتظر پاسخ پشتیبانی است.', '🟡 #%ticket% · %subject%', self::vars('ticket', 'subject'), ['ticket']),
            BotText::TicketButtonAnswered->value => self::button('دکمه تیکت پاسخ‌داده‌شده', 'در لیست تیکت‌ها، برای تیکتی که پشتیبانی به آن پاسخ داده است.', '🟢 #%ticket% · %subject%', self::vars('ticket', 'subject'), ['ticket']),
            BotText::TicketButtonClosed->value => self::button('دکمه تیکت بسته', 'در لیست تیکت‌ها، برای تیکت بسته.', '🔒 #%ticket% · %subject%', self::vars('ticket', 'subject'), ['ticket']),
            BotText::TicketScreen->value => self::message('صفحه تیکت', 'وقتی مشتری یک تیکت را باز می‌کند؛ آخرین پیام‌های گفتگو در آن است و دکمه‌های پاسخ، بستن یا امتیاز زیر آن می‌آید.', '🎫 <b>تیکت ' . self::LRM . '#%ticket%</b>
📌 موضوع: %subject%
📊 وضعیت: %status%%service%%rated%
%messages%', self::vars('ticket', 'subject', 'status', 'service', 'rated', 'messages', status: 'وضعیت تیکت (یکی از متن‌های وضعیت تیکت)'), ['messages']),
            BotText::TicketStatusOpen->value => self::part('وضعیت تیکت: در انتظار پاسخ', 'مقدار %status% در صفحه تیکت، وقتی تیکت منتظر پاسخ پشتیبانی است.', '🟡 در انتظار پاسخ پشتیبانی'),
            BotText::TicketStatusAnswered->value => self::part('وضعیت تیکت: پاسخ داده شده', 'مقدار %status% در صفحه تیکت، وقتی پشتیبانی به تیکت پاسخ داده است.', '🟢 پاسخ داده شده'),
            BotText::TicketStatusClosed->value => self::part('وضعیت تیکت: بسته', 'مقدار %status% در صفحه تیکت، وقتی تیکت بسته است.', '🔒 بسته شده'),
            BotText::TicketRating->value => self::part('امتیاز تیکت', 'مقدار %rated% در صفحه تیکت، وقتی مشتری به تیکت بسته امتیاز داده است.', '
⭐ امتیاز شما: %rating% از ۵', self::vars('rating')),
            BotText::TicketEarlier->value => self::part('پیام‌های قبلی', 'بالای گفتگوی صفحه تیکت، وقتی پیام‌های قدیمی‌تری هست که نشان داده نمی‌شود.', '
⋯ %earlier% پیام قبلی', self::vars('earlier')),
            BotText::TicketFromCustomer->value => self::part('پیام مشتری', 'هر پیام مشتری در گفتگوی صفحه تیکت.', '
👤 <b>شما</b> · %when%
%message%%picture%', self::vars('when', 'message', 'picture', when: 'زمان پیام', picture: 'اشاره به تصویر پیام (متن «تصویر پیام»)، یا خالی'), ['message']),
            BotText::TicketFromSupport->value => self::part('پیام پشتیبانی', 'هر پیام پشتیبانی در گفتگوی صفحه تیکت.', '
🎧 <b>پشتیبانی</b> · %when%
%message%%picture%', self::vars('when', 'message', 'picture', when: 'زمان پیام', picture: 'اشاره به تصویر پیام (متن «تصویر پیام»)، یا خالی'), ['message']),
            BotText::TicketMessagePicture->value => self::part('تصویر پیام', 'مقدار %picture% در پیام‌های صفحه تیکت، وقتی پیام تصویری دارد؛ دکمه «تصویر» با همین شماره زیر صفحه، خود تصویر را می‌فرستد.', '
🖼️ همراه تصویر %number%', self::vars('number')),
            BotText::TicketPictureRemoved->value => self::part('تصویر پیام دیگر نیست', 'مقدار %picture% در پیام‌های صفحه تیکت، وقتی تصویری که همراه پیام بود دیگر نگه داشته نمی‌شود (تصویرهای آپلودشده تیکت بسته، به‌طور پیش‌فرض ۳۰ روز بعد از بسته شدن پاک می‌شوند).', '
🖼️ تصویر این پیام دیگر نگه داشته نمی‌شود.'),
            BotText::TicketPicture->value => self::button('دکمه تصویر', 'زیر صفحه تیکت، یکی برای هر پیام نمایش‌داده‌شده‌ای که تصویر دارد؛ تصویر را جدا می‌فرستد.', '🖼️ تصویر %number%', self::vars('number')),
            BotText::TicketPictureCaption->value => self::message('توضیح تصویر تیکت', 'زیر تصویری که دکمه «تصویر» صفحه تیکت می‌فرستد (توضیح بلندتر از هزار حرف، تصویر را بی‌توضیح می‌فرستد).', '🖼️ تصویر پیام %when% — تیکت ' . self::LRM . '#%ticket%', self::vars('when', 'ticket', when: 'زمان پیامی که تصویر همراه آن بود')),
            BotText::TicketPictureGone->value => self::popup('تصویر در دسترس نیست', 'وقتی تصویری که مشتری با دکمه «تصویر» می‌خواهد دیگر نیست: تلگرام آن را نمی‌دهد، یا فایلش پاک شده است.', 'این تصویر دیگر در دسترس نیست.'),
            BotText::TicketPictureKept->value => self::part('تصویر نگه داشته شد', 'مقدار %kept% در «پیام کوتاه» و «پیام پذیرفته نشد»، وقتی همراه پیام تصویری هم بود: تصویر نگه داشته می‌شود و با پیام بعدی مشتری می‌رود.', '

🖼️ تصویر شما نگه داشته شد و با پیام بعدی‌تان به تیکت فرستاده می‌شود.'),
            BotText::TicketNotFound->value => self::message('تیکت پیدا نشد', 'وقتی تیکتی که مشتری باز می‌کند پیدا نمی‌شود.', 'این تیکت پیدا نشد.'),
            BotText::TicketReply->value => self::button('دکمه پاسخ', 'در صفحه تیکت و زیر پاسخ پشتیبانی.', '✍️ پاسخ'),
            BotText::TicketReplyAsk->value => self::message('نوشتن پاسخ', 'بعد از «پاسخ»؛ پیام بعدی مشتری به تیکت اضافه می‌شود.', '✍️ پیام خود برای تیکت ' . self::LRM . '#%ticket% را بنویسید؛ اگر تصویری دارید، آن را همراه توضیح (کپشن) بفرستید.%reopens%', self::vars('ticket', 'reopens')),
            BotText::TicketReplyReopens->value => self::part('باز شدن دوباره تیکت', 'مقدار %reopens% در نوشتن پاسخ، وقتی تیکت بسته است.', '

🔓 این تیکت بسته شده است؛ با فرستادن پیام دوباره باز می‌شود.'),
            BotText::TicketClose->value => self::button('دکمه بستن تیکت', 'در صفحه تیکتی که هنوز باز است.', '🔒 بستن تیکت'),
            BotText::TicketClosedByCustomer->value => self::popup('تیکت بسته شد', 'اعلان کوتاه بعد از اینکه مشتری تیکت را می‌بندد.', '🔒 تیکت بسته شد.'),
            BotText::TicketAlreadyClosed->value => self::popup('تیکت پیش‌تر بسته شده', 'وقتی مشتری تیکتی را می‌بندد که همان لحظه بسته شده است.', 'این تیکت پیش‌تر بسته شده است.'),
            BotText::TicketRate->value => self::button('دکمه امتیاز', 'در صفحه تیکت بسته‌ای که هنوز امتیاز نگرفته، و زیر خبر بسته شدن تیکت.', '⭐ امتیاز'),
            BotText::TicketRateAsk->value => self::message('امتیاز به تیکت', 'بعد از «امتیاز»؛ دکمه‌های ۱ تا ۵ زیر آن می‌آید.', '⭐ از پاسخ‌گویی پشتیبانی در تیکت ' . self::LRM . '#%ticket% چقدر راضی بودید؟ از ۱ تا ۵ امتیاز دهید.', self::vars('ticket')),
            BotText::TicketStar->value => self::button('دکمه امتیاز ۱ تا ۵', 'زیر «امتیاز به تیکت»، یک دکمه برای هر امتیاز.', '%rating% ⭐', self::vars(rating: 'امتیازی که این دکمه می‌دهد، از ۱ تا ۵'), ['rating']),
            BotText::TicketRatedThanks->value => self::popup('ثبت امتیاز', 'اعلان کوتاه بعد از ثبت امتیاز.', '⭐ امتیاز شما ثبت شد؛ ممنون!'),
            BotText::TicketRateUnavailable->value => self::popup('امتیاز فقط برای تیکت بسته', 'وقتی مشتری به تیکتی امتیاز می‌دهد که همان لحظه دوباره باز شده است.', 'امتیاز را پس از بسته شدن تیکت می‌توانید ثبت کنید.'),
            BotText::TicketAnswered->value => self::message('پاسخ پشتیبانی به تیکت', 'وقتی پشتیبانی — از پنل یا گروه گزارش‌ها — به تیکت مشتری پاسخ می‌دهد؛ دکمه‌های «پاسخ» و «مشاهده تیکت» زیر آن می‌آید، و مشتری بدون تلگرام آن را با ایمیل می‌گیرد. پاسخی که تصویر دارد همراه تصویرش فرستاده می‌شود و این متن توضیح تصویر است، تا وقتی در توضیح یک تصویر جا شود.', '💬 <b>پاسخ پشتیبانی به تیکت ' . self::LRM . '#%ticket%</b>
📌 %subject%

%answer%%picture%', self::vars('ticket', 'subject', 'answer', 'picture'), ['answer']),
            BotText::TicketAnswerPicture->value => self::part('تصویر همراه پاسخ', 'مقدار %picture% در پاسخ پشتیبانی به تیکت، وقتی پاسخ تصویری هم دارد.', '

🖼️ این پاسخ یک تصویر هم دارد.'),
            BotText::TicketClosed->value => self::message('بسته شدن تیکت', 'وقتی پشتیبانی تیکت مشتری را می‌بندد؛ دکمه‌های «امتیاز» و «مشاهده تیکت» زیر آن می‌آید.', '🔒 تیکت ' . self::LRM . '#%ticket% («%subject%») توسط پشتیبانی بسته شد.

اگر هنوز سوالی دارید، به همین تیکت پیام بدهید تا دوباره باز شود.', self::vars('ticket', 'subject')),
            BotText::SupportMessage->value => self::message('پیام پشتیبانی به مشتری', 'وقتی پشتیبانی — از پنل، بخش مدیریت وب‌سایت یا کارت کاربر در گروه گزارش‌ها — با «ارسال پیام» به مشتری پیام می‌دهد؛ %message% همان متنی است که نوشته. اگر «عنوان پیام پشتیبانی» در تنظیمات ربات خاموش باشد، فقط خود متن فرستاده می‌شود و این متن به کار نمی‌رود.', '📩 پیام از طرف پشتیبانی:

%message%', self::vars('message'), ['message']),
        ];
    }

    /** @return array<string, Draft> */
    private static function giftCodes(): array
    {
        return [
            BotText::GiftCodeAsk->value => self::message('کد هدیه', 'صفحه «کد هدیه» منوی اصلی؛ پیام بعدی مشتری کد هدیه‌ای است که دارد.', '🎁 <b>کد هدیه</b>

اگر کد هدیه دارید، همین‌جا بفرستید تا اعتبار یا سرویسش برای شما فعال شود.'),
            BotText::GiftCodeOff->value => self::message('کد هدیه خاموش', 'صفحه «کد هدیه»، وقتی کد هدیه در تنظیمات خاموش است.', 'کد هدیه فعلا فعال نیست.'),
            BotText::GiftCodeWallet->value => self::message('شارژ با کد هدیه', 'وقتی کد هدیه‌ای که مبلغ دارد پذیرفته می‌شود.', '🎉 کد هدیه پذیرفته شد: %amount% به کیف پول شما اضافه شد.
💰 موجودی: %balance%', self::vars('amount', 'balance', amount: 'مبلغ کد هدیه')),
            BotText::GiftCodePlan->value => self::message('سرویس با کد هدیه', 'وقتی کد هدیه‌ای که سرویس رایگان دارد پذیرفته می‌شود؛ خود سرویس جدا و پیش از این پیام فرستاده می‌شود.', '🎉 کد هدیه پذیرفته شد: سرویس «%plan%» برای شما ساخته شد و همین‌جا فرستاده شد.', self::vars('plan')),
            BotText::GiftCodePlanPending->value => self::message('سرویس کد هدیه در راه', 'وقتی کد هدیه پذیرفته شد ولی ساخت سرویسش روی سرور ناموفق بود؛ پشتیبانی آن را تحویل می‌دهد.', '🎉 کد هدیه پذیرفته شد: سرویس «%plan%» (سفارش ' . self::LRM . '#%order%) برای شما ثبت شد و به‌زودی همین‌جا فرستاده می‌شود.', self::vars('plan', 'order')),
            BotText::GiftCodeUnknown->value => self::message('کد پیدا نشد', 'وقتی کدی که مشتری فرستاده در فروشگاه نیست؛ می‌تواند کد دیگری بفرستد.', '❌ این کد پیدا نشد؛ آن را دوباره بررسی کنید و بفرستید.'),
            BotText::GiftCodeTaken->value => self::message('کد استفاده‌شده', 'وقتی کد را کس دیگری پیش‌تر استفاده کرده است.', '❌ این کد پیش‌تر استفاده شده است.'),
            BotText::GiftCodeYours->value => self::message('کد استفاده‌شده توسط خود مشتری', 'وقتی مشتری کدی را دوباره می‌فرستد که خودش پیش‌تر استفاده کرده است.', 'این کد را پیش‌تر خودتان استفاده کرده‌اید.'),
            BotText::GiftCodeExpired->value => self::message('کد منقضی', 'وقتی مهلت استفاده از کد تمام شده است.', '⌛ مهلت استفاده از این کد تمام شده است.'),
            BotText::GiftCodeUnavailable->value => self::message('کد فعلا قابل استفاده نیست', 'وقتی جایزه کد همین الان داده نمی‌شود (مثلا سروری سرویس هدیه را تحویل نمی‌دهد)؛ کد برای مشتری می‌ماند.', '⚠️ این کد الان قابل استفاده نیست: %reason%
کد هنوز معتبر است؛ کمی بعد دوباره بفرستید.', self::vars('reason')),
            BotText::GiftCodeWait->value => self::message('کد اشتباه زیاد', 'وقتی مشتری در یک ساعت کد اشتباه زیادی فرستاده است.', '⏳ کد اشتباه زیادی فرستاده‌اید؛ %minutes% دقیقه دیگر دوباره امتحان کنید.', self::vars('minutes')),
        ];
    }

    /** @return array<string, Draft> */
    private static function wheel(): array
    {
        return [
            BotText::WheelScreen->value => self::message('گردونه شانس', 'صفحه «گردونه شانس» منوی اصلی؛ دکمه «بچرخان» زیر آن می‌آید، یا وقتی نوبت نرسیده زمان چرخش بعدی در آن است.', '🎡 <b>گردونه شانس</b>

گردونه را بچرخانید و یکی از این جایزه‌ها را ببرید:
%prizes%%cost%%turn%', self::vars('prizes', 'cost', 'turn')),
            BotText::WheelPrizeLine->value => self::part('جایزه گردونه', 'مقدار %prizes% در صفحه گردونه شانس، یک خط برای هر جایزه.', '🎁 %prize%', self::vars('prize')),
            BotText::WheelCost->value => self::part('هزینه گردونه', 'مقدار %cost% در صفحه گردونه شانس، وقتی هر چرخش هزینه دارد.', '

💰 هزینه هر چرخش %amount% از کیف پول است و هر %every% یک بار می‌توانید بچرخانید.', self::vars('amount', 'every', amount: 'هزینه هر چرخش')),
            BotText::WheelFree->value => self::part('گردونه رایگان', 'مقدار %cost% در صفحه گردونه شانس، وقتی چرخش رایگان است.', '

🎁 چرخیدن رایگان است؛ هر %every% یک بار می‌توانید بچرخانید.', self::vars('every')),
            BotText::WheelNext->value => self::part('چرخش بعدی', 'مقدار %turn% در صفحه گردونه شانس و نتیجه چرخش، وقتی نوبت چرخش بعدی مشتری هنوز نرسیده.', '

🕒 چرخش بعدی شما: %when% (%left% دیگر)', self::vars('when', 'left', when: 'زمان چرخش بعدی')),
            BotText::WheelSpinButton->value => self::button('دکمه بچرخان', 'زیر صفحه گردونه شانس، وقتی نوبت مشتری است.', '🎡 بچرخان'),
            BotText::WheelOff->value => self::message('گردونه خاموش', 'صفحه «گردونه شانس»، وقتی گردونه در تنظیمات خاموش است.', 'گردونه شانس فعلا فعال نیست.'),
            BotText::WheelBuyersOnly->value => self::message('گردونه فقط برای خریداران', 'صفحه «گردونه شانس»، وقتی گردونه فقط برای مشتری‌هایی است که سرویس خریده‌اند و این مشتری هنوز نخریده است.', '🎡 گردونه شانس ویژه مشتری‌هایی است که دست‌کم یک سرویس خریده‌اند؛ بعد از اولین خرید، شما هم می‌توانید بچرخانید.'),
            BotText::WheelEmpty->value => self::message('گردونه بدون جایزه', 'وقتی گردونه جایزه‌ای ندارد، یا هیچ‌کدام از جایزه‌هایش الان به این مشتری نمی‌رسد (مثلا همه حجم یا زمان‌اند و او سرویس فعالی ندارد).', 'گردونه شانس فعلا جایزه‌ای برای شما ندارد؛ کمی بعد سر بزنید.'),
            BotText::WheelTooSoon->value => self::popup('هنوز نوبت نیست', 'اعلان وقتی مشتری پیش از رسیدن نوبتش «بچرخان» را می‌زند.', 'هنوز نوبت چرخش بعدی نرسیده؛ %left% دیگر.', self::vars('left')),
            BotText::WheelShort->value => self::message('موجودی کم برای چرخش', 'وقتی کیف پول مشتری هزینه چرخش را ندارد؛ دکمه افزایش موجودی زیر آن می‌آید.', '💰 موجودی کیف پول برای چرخش کافی نیست: هزینه هر چرخش %amount% است و %missing% کم دارید.', self::vars('amount', 'missing', amount: 'هزینه هر چرخش')),
            BotText::WheelSlice->value => self::part('خانه گردونه', 'بالای نتیجه چرخش، یک خط برای هر جایزه گردونه که گردونه رویش نایستاد.', '▫️ %prize%', self::vars('prize')),
            BotText::WheelSliceCurrent->value => self::part('خانه زیر نشانگر', 'بالای نتیجه چرخش، خط جایزه‌ای که گردونه رویش ایستاد.', '👉 <b>%prize%</b>', self::vars('prize')),
            BotText::WheelWon->value => self::message('برنده گردونه', 'وقتی گردونه روی جایزه‌ای می‌ایستد و جایزه داده می‌شود.', '🎉 <b>بردی: %prize%</b>

%given%%turn%', self::vars('prize', 'given', 'turn')),
            BotText::WheelGivenWallet->value => self::part('جایزه به کیف پول', 'مقدار %given%، وقتی جایزه شارژ کیف پول است.', '%amount% به کیف پول شما اضافه شد؛ موجودی: %balance%.', self::vars('amount', 'balance', amount: 'مبلغ جایزه')),
            BotText::WheelGivenService->value => self::part('جایزه به سرویس', 'مقدار %given%، وقتی جایزه حجم یا زمان است.', '%extra% به سرویس <code>%client%</code> اضافه شد.', self::vars('extra', 'client', extra: 'حجم یا زمانی که جایزه داد')),
            BotText::WheelGivenPlan->value => self::part('جایزه سرویس', 'مقدار %given%، وقتی جایزه یک سرویس است؛ خود سرویس جدا و پیش از این پیام فرستاده می‌شود.', 'سرویس «%plan%» برای شما ساخته شد و همین‌جا فرستاده شد.', self::vars('plan')),
            BotText::WheelGivenPlanPending->value => self::part('جایزه سرویس در راه', 'مقدار %given%، وقتی ساخت سرویس جایزه روی سرور ناموفق بود؛ پشتیبانی آن را تحویل می‌دهد.', 'سرویس «%plan%» (سفارش ' . self::LRM . '#%order%) برای شما ثبت شد و به‌زودی همین‌جا فرستاده می‌شود.', self::vars('plan', 'order')),
            BotText::WheelNothing->value => self::message('پوچ', 'وقتی گردونه روی جایزه «پوچ» می‌ایستد.', '😕 <b>پوچ!</b>

این بار جایزه‌ای نبود؛ دفعه بعد شانس با شماست.%turn%', self::vars('turn')),
            BotText::WheelFailed->value => self::message('جایزه داده نشد', 'وقتی گردونه روی جایزه‌ای ایستاد ولی جایزه همان لحظه داده نشد (مثلا سرور در دسترس نبود)؛ این چرخش حساب نمی‌شود.', '⚠️ گردونه روی «%prize%» ایستاد، ولی جایزه الان داده نشد: %reason%%refund%

این چرخش حساب نشد؛ می‌توانید دوباره بچرخانید.', self::vars('prize', 'reason', 'refund')),
            BotText::WheelRefunded->value => self::part('برگشت هزینه چرخش', 'مقدار %refund%، وقتی چرخشی که جایزه‌اش داده نشد هزینه داشت.', '
💰 هزینه چرخش به کیف پول شما برگشت.'),
        ];
    }

    /** @return array<string, Draft> */
    private static function testAccounts(): array
    {
        return [
            BotText::TestScreen->value => self::message('اکانت تست', 'صفحه «اکانت تست» منوی اصلی (و لینک ?start=usertest و دستور ' . self::LRM . '/free)؛ یک دکمه برای هر سرور زیر آن می‌آید.', '🧪 <b>اکانت تست رایگان</b>

پیش از خرید، سرویس ما را رایگان امتحان کنید. یکی از سرورهای زیر را انتخاب کنید:

%servers%', self::vars('servers')),
            BotText::TestServerLine->value => self::part('سرور اکانت تست', 'مقدار %servers% در صفحه اکانت تست، یک خط برای هر سرور.', '🌍 <b>%server%</b>: %traffic%، %duration%%hold%', self::vars('server', 'traffic', 'duration', 'hold', traffic: 'حجم اکانت تست این سرور', duration: 'مدت اکانت تست این سرور')),
            BotText::TestOnHold->value => self::part('از اولین اتصال', 'مقدار %hold% در خط سرور، وقتی مدت اکانت تست آن سرور از اولین اتصال شمرده می‌شود.', ' (از اولین اتصال)'),
            BotText::TestOff->value => self::message('اکانت تست خاموش', 'صفحه «اکانت تست»، وقتی اکانت تست در تنظیمات خاموش است.', 'اکانت تست فعلا فعال نیست.'),
            BotText::TestNewcomersOnly->value => self::message('اکانت تست فقط برای کاربران جدید', 'وقتی اکانت تست فقط برای کسانی است که هنوز سرویسی نخریده‌اند و این مشتری خریده است؛ دکمه «خرید اشتراک» زیر آن می‌آید.', '🧪 اکانت تست ویژه کاربرانی است که هنوز سرویسی نخریده‌اند. برای ادامه، یکی از پلن‌ها را انتخاب کنید.'),
            BotText::TestUsed->value => self::message('اکانت تست گرفته شده', 'وقتی مشتری همه اکانت‌های تستی را که به او می‌رسد گرفته است و دیگر اکانت تستی به او نمی‌رسد؛ دکمه «خرید اشتراک» زیر آن می‌آید.', '🧪 اکانت تست خود را پیش‌تر گرفته‌اید. اگر از سرویس راضی بودید، یکی از پلن‌ها را انتخاب کنید.'),
            BotText::TestUsedUntil->value => self::message('اکانت تست بعدی', 'وقتی سهمیه اکانت تست مشتری در این دوره تمام شده است؛ زمانی که اکانت تست بعدی ممکن می‌شود در آن است و دکمه «خرید اشتراک» زیر آن می‌آید.', '🧪 سهمیه اکانت تست شما فعلا تمام شده است؛ اکانت تست بعدی از %next_test% ممکن می‌شود.
تا آن موقع می‌توانید یکی از پلن‌ها را انتخاب کنید.', self::vars('next_test')),
            BotText::TestDailyLimit->value => self::message('سقف روزانه اکانت تست', 'وقتی فروشگاه امروز به اندازه سقف روزانه اکانت تست داده است؛ دکمه «خرید اشتراک» زیر آن می‌آید.', '⏳ ظرفیت اکانت تست امروز تمام شده است؛ فردا دوباره سر بزنید یا یکی از پلن‌ها را انتخاب کنید.'),
            BotText::TestNoServer->value => self::message('سروری برای اکانت تست نیست', 'وقتی هیچ سروری الان اکانت تست نمی‌دهد: هیچ‌کدام برای تست روشن نیست یا جای کلاینت تازه ندارد، یا در ربات نماینده حجم باقی‌مانده نماینده به اندازه اکانت تست نیست. وقتی مشتری سروری را بزند که دیگر اکانت تست نمی‌دهد هم، اگر سرور دیگری نمانده باشد همین پیام می‌آید و اگر مانده باشد صفحه اکانت تست با همان سرورها.', 'فعلا سروری برای اکانت تست در دسترس نیست؛ کمی بعد دوباره سر بزنید.'),
            BotText::TestBuyButton->value => self::button('دکمه خرید اشتراک', 'زیر پیام‌هایی که می‌گویند اکانت تست به مشتری نمی‌رسد؛ لیست پلن‌ها را باز می‌کند.', '🔐 خرید اشتراک'),
            BotText::TestDelivered->value => self::caption('تحویل اکانت تست', 'بعد از ساخت اکانت تست، وقتی «تحویل سرویس» سرور لینک اشتراک دارد؛ همراه عکس کد QR لینک، وقتی ساخت آن روشن است، و دکمه «مشاهده سرویس» زیر آن. برای «لینک اشتراک و کانفیگ»، «کانفیگ‌ها بعد از لینک» پشت آن می‌آید و برای «لینک اشتراک و نام کاربری و رمز»، «نام کاربری و رمز بعد از لینک».', '🧪 <b>اکانت تست رایگان شما آماده است</b>

👤 نام کاربری سرویس: <code>%client%</code>
' . self::RLM . '🇺🇳 لوکیشن: %server%
🗜️ حجم سرویس: %traffic%
📅 تاریخ اتمام: %expires%

🔗 لینک اتصال:

<code>%subscription%</code>

💡 برای کپی، روی لینک بزنید.', self::vars(...self::SERVICE), ['subscription']),
            BotText::TestDeliveredConfigs->value => self::message('تحویل اکانت تست با کانفیگ', 'بعد از ساخت اکانت تست، به جای «تحویل اکانت تست» وقتی «تحویل سرویس» سرور «کانفیگ» است؛ دکمه کد QR کانفیگ‌ها (وقتی ساخت کد QR روشن است) و «مشاهده سرویس» زیر آن.', '🧪 <b>اکانت تست رایگان شما آماده است</b>

👤 نام کاربری سرویس: <code>%client%</code>
' . self::RLM . '🇺🇳 لوکیشن: %server%
🗜️ حجم سرویس: %traffic%
📅 تاریخ اتمام: %expires%

📄 کانفیگ‌های اتصال:

%configs%

💡 برای کپی، روی هر کانفیگ بزنید.', self::vars(...self::CONFIGS_SERVICE), ['configs']),
            BotText::TestDeliveredCredentials->value => self::message('تحویل اکانت تست با نام کاربری و رمز', 'بعد از ساخت اکانت تست، به جای «تحویل اکانت تست» وقتی «تحویل سرویس» سرور «نام کاربری و رمز» است؛ دکمه «مشاهده سرویس» زیر آن. اگر نام کاربری و رمز از پنل خوانده نشد، «نام کاربری و رمز در دسترس نیست» به جای آن‌ها می‌آید.', '🧪 <b>اکانت تست رایگان شما آماده است</b>

🔖 سرویس: <code>%client%</code>
' . self::RLM . '🇺🇳 لوکیشن: %server%
🗜️ حجم سرویس: %traffic%
📅 تاریخ اتمام: %expires%

🔐 اطلاعات ورود:

%credentials%

💡 برای کپی، روی هر کدام بزنید.', self::vars(...self::CREDENTIALS_SERVICE), ['credentials']),
            BotText::TestUnsent->value => self::message('اکانت تست ارسال نشد', 'وقتی اکانت تست ساخته شد ولی پیام تحویل آن ارسال نشد؛ اکانت از سهمیه مشتری کم شده است و دکمه «مشاهده سرویس» زیر آن می‌آید.', '⚠️ اکانت تست شما ساخته شد ولی ارسال آن ناموفق بود؛ آن را با دکمه زیر ببینید.'),
            BotText::TestFailed->value => self::message('ساخت اکانت تست ناموفق', 'وقتی ساخت اکانت تست روی سرور ناموفق بود؛ چیزی از سهمیه مشتری کم نمی‌شود.', '⚠️ ساخت اکانت تست الان ممکن نشد؛ کمی بعد دوباره امتحان کنید.'),
            BotText::TestPlanName->value => self::part('نام سرویس اکانت تست', 'مقدار %plan% برای اکانت تست، که پلنی ندارد: در صفحه سرویس و پیام‌های لینک آن.', 'اکانت تست'),
        ];
    }

    /** @return array<string, Draft> */
    private static function loyalty(): array
    {
        return [
            BotText::LoyaltyTierLine->value => self::part('سطح وفاداری در کیف پول', 'زیر موجودی در صفحه کیف پول، برای مشتری‌ای که روی یکی از سطح‌های وفاداری است؛ بدون سطح، این خط نمی‌آید.', '

🏅 سطح شما: <b>%loyalty_tier%</b>%tier_climb%', self::vars('loyalty_tier', 'tier_climb', 'tier_discount', 'tier_cashback')),
            BotText::LoyaltyTierClimb->value => self::part('تا سطح بعدی', 'مقدار %tier_climb% کنار سطح مشتری، تا وقتی سطح بالاتری هست.', ' — %to_next_tier% تا سطح %next_tier%', self::vars('to_next_tier', 'next_tier')),
            BotText::LoyaltyNoTier->value => self::part('هنوز بدون سطح', 'زیر موجودی در صفحه کیف پول، برای مشتری‌ای که هنوز به اولین سطح وفاداری نرسیده است.', '

🏅 با %to_next_tier% خرید دیگر به سطح <b>%next_tier%</b> می‌رسید.', self::vars('to_next_tier', 'next_tier')),
            BotText::LoyaltyTierUp->value => self::message('رسیدن به سطح بالاتر', 'وقتی تحویل یک خرید، مشتری را به سطح وفاداری بالاتری می‌رساند.', '🎉 تبریک! سطح وفاداری شما به <b>%loyalty_tier%</b> رسید.
%tier_perks%', self::vars('loyalty_tier', 'tier_perks', 'tier_discount', 'tier_cashback'), ['loyalty_tier']),
            BotText::LoyaltyPerkDiscount->value => self::part('تخفیف سطح', 'یک خط از %tier_perks%، وقتی سطح تخفیف دارد.', '🏷️ %tier_discount% تخفیف روی خریدهای شما', self::vars('tier_discount')),
            BotText::LoyaltyPerkCashback->value => self::part('کش‌بک سطح', 'یک خط از %tier_perks%، وقتی سطح کش‌بک اضافه دارد.', '💸 %tier_cashback% کش‌بک اضافه از هر پرداخت', self::vars('tier_cashback')),
            BotText::CashbackEarned->value => self::message('کش‌بک', 'وقتی سفارش تحویل شد و بخشی از مبلغش به عنوان کش‌بک به کیف پول مشتری برگشت.', '💸 کش‌بک سفارش ' . self::LRM . '#%order%: <b>%cashback_amount%</b> به کیف پول شما اضافه شد.
موجودی کیف پول: <b>%balance%</b>', self::vars('order', 'cashback_amount', 'balance'), ['cashback_amount']),
            BotText::CashbackTakenBack->value => self::part('کسر کش‌بک از مبلغ برگشتی', 'زیر پیام برگشت مبلغ به کیف پول، وقتی کش‌بک آن سفارش از مبلغ برگشتی کم شد.', '
💸 کش‌بکی که این سفارش گرفته بود (%cashback_amount%) از مبلغ برگشتی کم شد.', self::vars('cashback_amount')),
            BotText::LotteryWon->value => self::message('برنده قرعه‌کشی شبانه', 'وقتی مشتری در قرعه‌کشی شبانه خریداران برنده می‌شود و جایزه‌اش داده می‌شود.', '🎉 تبریک! شما برنده قرعه‌کشی شبانه خریداران شدید.
🎁 جایزه شما: <b>%draw_prize%</b>', self::vars('draw_prize'), ['draw_prize']),
        ];
    }

    /**
     * A text sent as a message (Telegram HTML).
     *
     * @param array<string, string|null> $variables vars()
     * @param list<string> $required The variables the wording must keep
     * @return Draft
     */
    private static function message(string $title, string $description, string $default, array $variables = [], array $required = []): array
    {
        return [TextKind::Message, $title, $description, $default, $variables, $required];
    }

    /**
     * The caption of a service's QR card (Telegram HTML).
     *
     * @param array<string, string|null> $variables
     * @param list<string> $required
     * @return Draft
     */
    private static function caption(string $title, string $description, string $default, array $variables = [], array $required = []): array
    {
        return [TextKind::Caption, $title, $description, $default, $variables, $required];
    }

    /**
     * A popup or toast answering a tap (plain text).
     *
     * @param array<string, string|null> $variables
     * @param list<string> $required
     * @return Draft
     */
    private static function popup(string $title, string $description, string $default, array $variables = [], array $required = []): array
    {
        return [TextKind::Popup, $title, $description, $default, $variables, $required];
    }

    /**
     * A button's label (plain text, one line).
     *
     * @param array<string, string|null> $variables
     * @param list<string> $required
     * @return Draft
     */
    private static function button(string $title, string $description, string $default, array $variables = [], array $required = []): array
    {
        return [TextKind::Button, $title, $description, $default, $variables, $required];
    }

    /**
     * A piece another text takes in as a variable, or a hint under a screen; the admin may empty it.
     *
     * @param array<string, string|null> $variables
     * @param list<string> $required
     * @return Draft
     */
    private static function part(string $title, string $description, string $default, array $variables = [], array $required = []): array
    {
        return [TextKind::Part, $title, $description, $default, $variables, $required];
    }

    /**
     * The builder's refusal of an amount of `$quantity` outside its bounds, in the words the website gets too
     * (CustomServices::OUTSIDE), the bounds left as `%least%` and `%most%`.
     */
    private static function outside(CustomQuantity $quantity): string
    {
        return sprintf(CustomServices::OUTSIDE, $quantity->noun(), '%least%', '%most%', $quantity->unit());
    }

    /**
     * The variables a text offers, in the order the screen shows them, each meaning what VARIABLES says — or what a
     * named argument says for this text (`self::vars('plan', 'traffic', traffic: 'حجم پلن')`).
     *
     * @return array<string, string|null>
     */
    private static function vars(string ...$names): array
    {
        $variables = [];
        foreach ($names as $key => $name) {
            if (is_int($key)) {
                $variables[$name] = null;
            } else {
                $variables[$key] = $name;
            }
        }

        return $variables;
    }
}

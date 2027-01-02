<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Texts;

use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\Enums\CustomQuantity;
use App\Modules\Catalog\Services\CustomServices;
use App\Modules\Metering\MeteredGates;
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
        'spent' => ['هزینه مصرف سرویس «پرداخت به ازای مصرف» از ساخت تا الان', '۴۲٬۵۰۰ تومان'],
        'need' => ['کمترین مبلغی که با شارژ کیف پول، سرویس «پرداخت به ازای مصرف» خاموش‌شده را دوباره روشن می‌کند', '۱۲٬۰۰۰ تومان'],
        'subscription' => ['لینک اشتراک سرویس؛ خالی وقتی «تحویل سرویس» سرور لینک ندارد («کانفیگ» یا «نام کاربری و رمز»)', 'https://sub.example.com/sub/amir1'],
        'configs' => ['کانفیگ‌های سرویس، هر کدام جدا با نامش بالای آن، که با یک بار زدن کپی می‌شود (کانفیگی که فایل است، فقط نامش)؛ اگر همه در یک پیام جا نشوند، بقیه در پیام‌های بعدی می‌آیند', "DE-1\n<code>vless://8f1c2a7e-4b3d-4e6f-9a10-2c5d7e9f1b3a@de.example.com:443?type=tcp&amp;security=reality#DE-1</code>\n\nDE-2\n<code>trojan://k7m2p9qa@de2.example.com:443?security=tls#DE-2</code>"],
        'count' => ['تعداد کانفیگ‌های سرویس', '۵'],
        'place' => ['شماره کانفیگ در لیست کانفیگ‌های سرویس', '۲'],
        'config_name' => ['نام کانفیگ، همان‌طور که در خود کانفیگ آمده است؛ برای کانفیگی که نامی ندارد، متن «کانفیگ بی‌نام»', 'DE-1'],
        'config' => ['لینک کانفیگ (یا متن آن، وقتی کانفیگ فایل است)، که با یک بار زدن کپی می‌شود', 'vless://8f1c2a7e-4b3d-4e6f-9a10-2c5d7e9f1b3a@de.example.com:443?type=tcp#DE-1'],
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
        'outcome' => ['نتیجه تایید رسید (یکی از متن‌های نتیجه رسید)', 'اشتراک شما فعال می‌شود و همین‌جا برایتان می‌فرستیم'],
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
        'link_change' => ['راهنمای «تغییر لینک» برای قطع دستگاه‌های صاحب قبلی (متن «راهنمای تغییر لینک سرویس منتقل‌شده»)، یا خالی وقتی سرور امکان تغییر لینک ندارد یا سرویس همراه سرورش متوقف شده است', "\n🔐 صاحب قبلی این سرویس هنوز لینک آن را دارد؛ برای قطع دستگاه‌های او، در صفحه سرویس «تغییر لینک» را بزنید."],
        'cancelled' => ['سفارش‌های پرداخت‌نشده سرویس که با انتقال آن لغو شد (متن «سفارش‌های لغوشده با انتقال سرویس»)، یا خالی', "\n🧾 سفارش‌های پرداخت‌نشده شما برای این سرویس هم لغو شد: \u{200E}#142"],
        'orders' => ['شماره سفارش‌ها', "\u{200E}#142، \u{200E}#143"],
        'expiring' => ['حجمی که با پایان دوره فعلی از بین می‌رود', '۸ گیگابایت'],
        'date' => ['تاریخ پایان دوره فعلی', '۲۷ آبان ۱۴۰۵'],
        'next' => ['حجم دوره جدید', '۳۰ گیگابایت'],
        'opens' => ['از کی تمدید سرویس ممکن می‌شود: تاریخ و ساعت، روزهای مانده به پایان یا حجم باقی‌مانده', 'از ۲۵ آبان ۱۴۰۵، ۱۸:۳۰ یا وقتی ۲۰٪ از حجم یا کمتر مانده باشد'],
        'method' => ['روش تمدید', 'ریست حجم + افزایش روز'],
        'hint' => ['هدیه تمدید زودهنگام (متن «هدیه تمدید زودهنگام») و نکته تمدید خودکار (متن «نکته تمدید خودکار»)، هر کدام وقتی گفتنی است، یا خالی', "\n\n💡 با روشن کردن «تمدید خودکار» در صفحه سرویس، سرویس پیش از پایان از کیف پول تمدید می‌شود."],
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
        'next_test' => ['زمانی که مشتری می‌تواند اکانت تست بعدی را بگیرد', '۲۷ آبان ۱۴۰۵، ۱۸:۳۰'],
        'loyalty_tier' => ['سطح وفاداری مشتری', 'طلایی'],
        'next_tier' => ['سطح وفاداری بعدی', 'الماس'],
        'to_next_tier' => ['مبلغ خریدی که تا سطح بعدی مانده', '۲۵۰٬۰۰۰ تومان'],
        'tier_climb' => ['فاصله تا سطح بعدی (متن «تا سطح بعدی»)، یا خالی در بالاترین سطح', ' — ۲۵۰٬۰۰۰ تومان تا سطح الماس'],
        'tier_discount' => ['درصد تخفیف سطح', '۵٪'],
        'tier_cashback' => ['درصد کش‌بک اضافه سطح', '۲٪'],
        'tier_perks' => ['مزیت‌های سطح، هر کدام در یک خط (متن‌های «تخفیف سطح» و «کش‌بک سطح»)، یا خالی', "\n🏷 ۵٪ تخفیف روی خریدهای شما\n💸 ۲٪ کش‌بک اضافه از هر پرداخت"],
        'cashback_amount' => ['مبلغ کش‌بک', '۶٬۰۰۰ تومان'],
        'gift_lines' => ['هدیه‌هایی که رسید، هر کدام در یک خط؛ کد تخفیف با پایان مهلتش، که با یک بار زدن کپی می‌شود', "• ۲۰٬۰۰۰ تومان شارژ کیف پول\n• کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید یا تمدید بعدی: <code>GIFT-7K3M9Q</code> (تا ۲۷ آبان ۱۴۰۵)"],
        'gift_amount' => ['مبلغی که هدیه سفارش به کیف پول داده بود', '۲۰٬۰۰۰ تومان'],
        'gifts_back' => ['هدیه‌هایی که پس گرفته شد، با «،» از هم جدا', 'سرویس رایگان «یک‌ماهه»، کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید یا تمدید بعدی'],
        'gifts' => ['هدیه‌هایی که همراه سفارش می‌آید، هر کدام در یک خط', "• هدیه نوروز: ۵ روز زمان اضافه و ۲۰٬۰۰۰ تومان شارژ کیف پول\n• هدیه انتخابی، یکی به انتخاب شما: ۱۰ گیگابایت حجم اضافه یا سرویس رایگان «یک‌ماهه»"],
        'gift_name' => ['نام پیشنهاد هدیه، همان که در پنل نوشته‌اید', 'هدیه نوروز'],
        'gift_words' => ['یک هدیه، یا چند هدیه پشت هم', '۲۰٬۰۰۰ تومان شارژ کیف پول'],
        'gift_discount' => ['تخفیف کدی که مشتری هدیه گرفته است: درصد یا مبلغ، و سقفش', '۲۰٪ تا سقف ۵۰٬۰۰۰ تومان'],
        'gift_code' => ['کد تخفیفی که مشتری همراه یکی از خریدهایش هدیه گرفته است', 'GIFT-7K3M9Q'],
        'draw_prize' => ['جایزه قرعه‌کشی شبانه', '۵۰٬۰۰۰ تومان شارژ کیف پول'],
        'plans' => ['نام پلن‌ها، با «،» از هم جدا', 'یک‌ماهه'],
        'replaced' => ['زمان و حجمی که تمدید جایگزین‌شده به سرویس می‌داد', '۳۰ روز و ۳۰ گیگابایت'],
        'plan_was' => ['نام پلن قبلی سرویس', 'برنزی'],
        'payment_method' => ['نام روش پرداخت، همان که روی دکمه آن است', 'NOWPayments'],
        'currency' => ['ارزی که درگاه مبلغ را به آن می‌خواهد', 'دلار آمریکا'],
        'currency_amount' => ['مبلغ به ارز درگاه، با رقم انگلیسی و کد ارز', '5.00 USD'],
        'coin' => ['ارز دیجیتالی که مشتری می‌فرستد: نام و نماد آن', 'تتر (USDT)'],
        'network' => ['شبکه‌ای که ارز باید روی آن فرستاده شود', 'TRON (TRC20)'],
        'coin_amount' => ['مقدار دقیق ارز، با رقم انگلیسی و همه اعشارش؛ مخصوص همین پرداخت است و با یک بار زدن کپی می‌شود', '5.0017'],
        'coin_address' => ['آدرس کیف پول فروشگاه؛ با یک بار زدن کپی می‌شود', 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf'],
        'memo_line' => ['کامنتی که انتقال باید داشته باشد (متن «کامنت پرداخت با ارز دیجیتال»)، یا خالی وقتی کامنتی لازم نیست', "\nکامنت (Memo): <code>48213705</code>"],
        'memo' => ['کامنت (Memo) این پرداخت؛ با یک بار زدن کپی می‌شود', '48213705'],
    ];

    /**
     * A text's own preview value of a variable whose shared sample (VARIABLES) it never says: an unpaid order's deadline
     * is a time within a day («ساعت ۱۴:۳۰», «فردا ساعت ۱۴:۳۰»: PayDeadline::words()), never a date; an agent's least
     * traffic to buy is a count of GB, never money (NOT_MONEY); the renewals a renewal replaces are mostly one, never a
     * service's configs.
     *
     * @var array<string, array<string, string>>
     */
    public const SAMPLES = [
        BotText::OrderDeadline->value => ['until' => 'ساعت ۱۴:۳۰'],
        BotText::AgencyTraffic->value => ['min' => '۱۰'],
        BotText::AgencyTrafficInvalid->value => ['min' => '۱۰'],
        BotText::RenewalReplaces->value => ['count' => '۱'],
        BotText::GiftChoice->value => ['gift_name' => 'هدیه انتخابی', 'gift_words' => '۱۰ گیگابایت حجم اضافه، ۲۰٬۰۰۰ تومان شارژ کیف پول یا سرویس رایگان «یک‌ماهه»'],
        BotText::GiftBox->value => ['gift_name' => 'جعبه شانس نوروز', 'gift_words' => '۱۰ گیگابایت حجم اضافه، ۲۰٬۰۰۰ تومان شارژ کیف پول یا سرویس رایگان «یک‌ماهه»'],
        BotText::CheckoutGiftPicked->value => ['gift_name' => 'هدیه انتخابی', 'gift_words' => '۱۰ گیگابایت حجم اضافه'],
        BotText::CheckoutGiftButton->value => ['gift_words' => 'سرویس رایگان «یک‌ماهه»'],
        BotText::CheckoutGiftChosen->value => ['gift_words' => '۱۰ گیگابایت حجم اضافه'],
        BotText::OrderGifts->value => ['gifts' => "• ۵ روز زمان اضافه (روی همین سرویس اعمال شد)\n• ۲۰٬۰۰۰ تومان شارژ کیف پول\n• کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید یا تمدید بعدی: <code>GIFT-7K3M9Q</code> (تا ۲۷ آبان ۱۴۰۵)"],
        BotText::OrderGiftCounted->value => ['gift_words' => '۵ روز زمان اضافه و ۱۰ گیگابایت حجم اضافه'],
        BotText::OrderGiftCountedLater->value => ['gift_words' => '۱ کاربر اضافه', 'date' => '۱۴ آبان ۱۴۰۵'],
        BotText::OrderGiftComing->value => ['gift_words' => 'سرویس رایگان «یک‌ماهه»'],
        BotText::GiftsMore->value => ['count' => '۳'],
        BotText::OrderGiftNotGiven->value => ['reason' => 'این هدیه برای خرید اول بود.'],
        BotText::RenewEarlyGifts->value => ['gifts' => '• هدیه تمدید زودهنگام: ۵ روز زمان اضافه و ۲۰٬۰۰۰ تومان شارژ کیف پول'],
    ];

    /**
     * The variables the bot fills with Telegram HTML as it is — another text's wording (BotTexts::part()), lines of them,
     * or the shop's own written as the bot texts are (a device's note in «آموزش‌ها») —, never escaped: their samples are
     * HTML too, which the screen's preview shows as the bot would. A plain value that stands in a part's words when
     * there is nothing to say (a planless service's `%plan%`) is not one.
     */
    public const HTML_VARIABLES = [
        'status', 'connection', 'outcome', 'card_holder', 'bank', 'deadline', 'gateway_fee', 'note', 'leftover',
        'devices_from', 'link_change', 'cancelled', 'hint', 'history', 'terms', 'levels', 'picture', 'service', 'rated',
        'messages', 'reopens', 'kept', 'tiers', 'typed', 'restart', 'prizes', 'cost', 'turn', 'given', 'refund',
        'servers', 'hold', 'tier_climb', 'tier_perks', 'platform_note', 'configs', 'credentials', 'gift_lines', 'gifts',
        'memo_line',
    ];

    /**
     * The variables whose samples hold amounts of money as Money::format() writes them, alone or in their words («۲۰٬۰۰۰
     * تومان به کیف پول شما…»): the screen previews each amount in the shop's price style, as customers read it
     * (BotTexts::present()). A wheel prize's label is the admin's own words, never one.
     */
    public const MONEY_VARIABLES = [
        'price', 'regular', 'amount', 'balance', 'missing', 'gateway_fee', 'fee', 'history', 'min', 'sendable', 'terms',
        'earned', 'commission', 'paid', 'you', 'friend', 'levels', 'credit', 'minimum', 'purchased', 'unit_price', 'tiers',
        'traffic_price', 'days_price', 'typed', 'given', 'to_next_tier', 'tier_climb', 'cashback_amount', 'draw_prize',
        'spent', 'need', 'gift_lines', 'gift_amount', 'gifts_back', 'gifts', 'gift_words', 'gift_discount',
    ];

    /**
     * The money-named variables (MONEY_VARIABLES goes by name) that hold no money in a text, by text: an agent's least
     * traffic to buy, a count of GB; the days, traffic and devices given with an order, and a free service.
     *
     * @var array<string, list<string>>
     */
    private const NOT_MONEY = [
        BotText::AgencyTraffic->value => ['min'],
        BotText::AgencyTrafficInvalid->value => ['min'],
        BotText::OrderGiftCounted->value => ['gift_words'],
        BotText::OrderGiftCountedLater->value => ['gift_words'],
        BotText::OrderGiftComing->value => ['gift_words'],
    ];

    /**
     * The texts whose money is a sum to pay exactly — a card transfer's, a gateway's, a pending payment's `%amount%`, and
     * the gateway's fee inside the online payment's sum (PayOnlineFee's `%fee%`, PayOnline's `%gateway_fee%`) —: the bot
     * fills it in full Toman whatever the shop's price style, and the screen previews it so.
     */
    public const EXACT_AMOUNTS = [
        BotText::CardInstructions,
        BotText::CardToSupport,
        BotText::CardToSupportAuto,
        BotText::PayOnline,
        BotText::PayOnlineFee,
        BotText::PayCoin,
        BotText::PaymentReminder,
        BotText::PaymentReminderToSupport,
        BotText::PaymentReminderRejected,
    ];

    /**
     * The texts whose `%amount%` is money a customer typed and is about to move: in the style, and the full Toman beside it
     * where the style does not show it (Messages::moved()), as the bot fills it and the screen previews it.
     */
    public const MOVED_AMOUNTS = [BotText::TopupCheckout, BotText::WalletSendConfirm];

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

    /** And one listing them, a button each, when they are too many for one message: how many there are in their place. */
    private const CONFIGS_LIST = ['client', 'plan', 'server', 'duration', 'expires', 'traffic', 'remaining', 'count'];

    /**
     * And one handing over the username and password the customer signs in with, for a server delivering them alone: the
     * service's values but its link, and them.
     */
    private const CREDENTIALS_SERVICE = ['client', 'plan', 'server', 'duration', 'expires', 'traffic', 'remaining', 'credentials'];

    /**
     * How the default wordings that hand configs over end, true of a config that is a link and of one that is a file: a
     * tap on a file's name copies nothing.
     */
    private const CONFIGS_HINT = '💡 برای کپی، روی کانفیگ بزنید؛ اگر کانفیگ فایل است، آن را در برنامه باز کنید.';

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
        // Only the main shop has services without a plan (added by their link, or built) — the plans to pick for a
        // renewal onto another plan («🔁 تمدید با پلن دیگر») are every shop's.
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
        BotText::ClaimMetered,
        BotText::ClaimNameClash,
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

    /** Whether `$text`'s variable `$name` holds money: MONEY_VARIABLES names it, and not as one of NOT_MONEY. */
    public static function isMoney(BotText $text, string $name): bool
    {
        return in_array($name, self::MONEY_VARIABLES, true) && !in_array($name, self::NOT_MONEY[$text->value] ?? [], true);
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
            BotText::Unknown->value => self::message('پیام نامفهوم', 'وقتی مشتری چیزی می‌فرستد که ربات برایش پاسخی ندارد؛ منوی اصلی همراه آن می‌آید. وقتی دکمه‌ای قدیمی از خرید، تمدید یا شارژ کیف پول را می‌زند که دیگر کار نمی‌کند هم همین متن به جای آن صفحه می‌آید، بدون منو.', 'متوجه نشدم؛ یکی از گزینه‌های منوی زیر را انتخاب کنید.'),
            BotText::Error->value => self::popup('خطای ربات', 'وقتی در پاسخ به مشتری خطایی پیش می‌آید؛ به صورت پیام یا اعلان کوتاه.', 'مشکلی پیش آمد؛ کمی بعد دوباره امتحان کنید.'),
            BotText::Crossed->value => self::popup('هم‌زمانی با کار دیگر', 'به جای «خطای ربات»، وقتی کار مشتری با کار دیگری که در همان لحظه در جریان بود هم‌زمان شد و کامل نشد؛ به صورت پیام یا اعلان کوتاه.', 'کار دیگری هم‌زمان در جریان بود و این یکی کامل نشد؛ چند لحظه دیگر دوباره امتحان کنید.'),
            BotText::Banned->value => self::popup('حساب مسدود', 'پاسخ ربات به هر پیام یا دکمه مشتری مسدودشده.', 'حساب شما مسدود شده است. اگر فکر می‌کنید اشتباهی شده، به پشتیبانی پیام بدهید.'),
            BotText::BotOff->value => self::popup('ربات خاموش', 'وقتی ربات از تنظیمات ربات خاموش است؛ مشتری به جای هر پاسخی همین را می‌بیند.', '⛔️ ربات فعلا غیرفعال است؛ کمی بعد دوباره سر بزنید.'),
            BotText::Tutorial->value => self::message('آموزش', 'صفحه «آموزش» منوی اصلی (و دکمه «آموزش اتصال» صفحه سرویس، در پیامی جدا)، بالای دکمه دستگاه‌ها؛ دستگاه‌ها و آموزش هر برنامه در «آموزش‌ها» ساخته می‌شوند.', '📚 <b>آموزش اتصال</b>

دستگاهتان را انتخاب کنید تا برنامه‌های مناسب آن و آموزش قدم به قدم هر کدام را ببینید. لینک اشتراک هر سرویس در «سرویس‌های من» است.

اگر سوالی دارید یا وصل نشدید، از «پشتیبانی» تیکت بفرستید؛ پاسخ همین‌جا به شما می‌رسد.'),
            BotText::TutorialPlatform->value => self::message('برنامه‌های یک دستگاه', 'بعد از انتخاب یک دستگاه در «آموزش»، بالای دکمه برنامه‌های آن؛ برنامه پیشنهادی با ⭐ نشان داده می‌شود و هر دکمه آموزش همان برنامه را می‌فرستد.', '<b>%platform%</b>%platform_note%

یک برنامه انتخاب کنید تا آموزش نصب و اتصال آن را ببینید:', self::vars('platform', 'platform_note')),
            BotText::TutorialGone->value => self::popup('آموزش دیگر نیست', 'اعلان وقتی مشتری دکمه دستگاه یا برنامه‌ای را از صفحه‌ای قدیمی می‌زند که از آن پس حذف یا خاموش شده است؛ فهرست آن لحظه به جای آن صفحه نشان داده می‌شود. دکمه «آموزش اتصال» صفحه سرویس هم وقتی دیگر دستگاهی نمانده همین را می‌گوید.', 'این آموزش دیگر در دسترس نیست.'),
            BotText::TutorialSending->value => self::popup('در حال فرستادن آموزش', 'اعلان کوتاه وقتی مشتری در «آموزش» دکمه یک برنامه را می‌زند، تا رسانه‌ها و متن آموزش برسند (بار اول، ویدیوی بزرگ کمی طول می‌کشد)؛ اگر تا تمام شدن فرستادن دوباره بزند، همین را می‌بیند و آموزش دوباره فرستاده نمی‌شود.', '⏳ در حال فرستادن آموزش…'),
            BotText::Cancel->value => self::button('دکمه انصراف', 'زیر پرسش تغییر لینک، انتقال سرویس، حذف سرویس و انتقال موجودی؛ کارت پیش‌نویس ارسال همگانی، که فقط مدیرهای ربات می‌بینند، هم همین دکمه را دارد.', '❌ انصراف'),
            BotText::Back->value => self::button('دکمه بازگشت', 'دکمه بازگشت زیر صفحه‌های ربات.', '⬅️ بازگشت'),
            BotText::AppScreen->value => self::message('اپلیکیشن فروشگاه', 'بعد از دکمه «اپلیکیشن» منوی اصلی، وقتی منو پایین صفحه است (در منوی شیشه‌ای همان دکمه اپلیکیشن را باز می‌کند)؛ دکمه باز کردن اپلیکیشن زیر آن می‌آید.', '📱 <b>اپلیکیشن فروشگاه</b>

خرید، سرویس‌ها و کیف پولتان در اپلیکیشن فروشگاه است، همین‌جا داخل تلگرام. برای باز کردنش دکمه زیر را بزنید.'),
            BotText::AppButton->value => self::button('دکمه باز کردن اپلیکیشن', 'زیر صفحه اپلیکیشن فروشگاه؛ اپلیکیشن را داخل تلگرام باز می‌کند.', '📱 باز کردن اپلیکیشن'),
            BotText::AppUnavailable->value => self::message('اپلیکیشن در دسترس نیست', 'وقتی مشتری دکمه «اپلیکیشن» منوی اصلی را می‌زند ولی اپلیکیشن فروشگاه همان موقع خاموش است یا باز نمی‌شود.', 'اپلیکیشن فروشگاه فعلا در دسترس نیست؛ همه کارها را از منوی ربات هم می‌توانید انجام دهید.'),
            BotText::Terms->value => self::message('شرایط فروشگاه', 'پاسخ دستور ' . self::LRM . '/terms. در پرداخت با ستاره تلگرام، صورتحساب و صفحه دکمه پرداخت (در ربات و اپلیکیشن فروشگاه) می‌گویند که پرداخت یعنی پذیرش همین شرایط؛ اگر فروشگاه شما قانون یا شرطی دارد، آن را اینجا بنویسید.', '📜 <b>شرایط فروشگاه</b>

با خرید از این فروشگاه، شرایط آن را می‌پذیرید: آنچه در همین پیام و در صفحه‌های فروشگاه آمده است.

سرویس شما بعد از تایید پرداخت تحویل می‌شود.

اگر درباره پرداختی سوال یا مشکلی دارید، ' . self::LRM . '/paysupport را بفرستید تا به پشتیبانی برسید.'),
        ];
    }

    /** @return array<string, Draft> */
    private static function gates(): array
    {
        return [
            BotText::PhonePrompt->value => self::message('درخواست شماره موبایل', 'وقتی تایید شماره موبایل روشن است و محدوده‌اش «کل ربات» است و مشتری هنوز شماره‌اش را نفرستاده؛ تا شماره نرسد، به هر پیامی همین جواب داده می‌شود.', '📱 برای استفاده از ربات باید شماره موبایلتان را تایید کنید.
دکمه زیر را بزنید تا شماره‌تان از تلگرام فرستاده شود؛ لازم نیست چیزی تایپ کنید.'),
            BotText::PhoneNeeded->value => self::message('درخواست شماره پیش از کار', 'وقتی تایید شماره موبایل روشن است و محدوده‌اش «فقط موقع این کارها» است و مشتری بدون شماره تاییدشده یکی از همان کارها را انجام می‌دهد: خرید، تمدید یا حجم، زمان و کاربر اضافه، اکانت تست، یا پرداخت کارت به کارت. کاری انجام نمی‌شود؛ بعد از ارسال شماره منو می‌آید و مشتری دوباره امتحان می‌کند.', '📱 برای ادامه، شماره موبایلتان را با دکمه زیر بفرستید؛ بعد دوباره امتحان کنید.'),
            BotText::PhoneButton->value => self::button('دکمه ارسال شماره', 'دکمه‌ای که شماره تلگرام مشتری را می‌فرستد.', '📱 ارسال شماره موبایل'),
            BotText::PhoneNotYours->value => self::message('شماره متعلق به دیگری', 'وقتی مشتری شماره حساب دیگری را می‌فرستد.', 'این شماره مال حساب تلگرام شما نیست؛ دکمه زیر را بزنید تا شماره خودتان فرستاده شود.'),
            BotText::PhoneNotIranian->value => self::message('فقط شماره ایران', 'وقتی «فقط شماره‌های ایران» در تنظیمات ربات روشن است و مشتری شماره کشور دیگری را می‌فرستد — یا شماره‌ای که از قبل دارد ایرانی نیست و ربات شماره را از او می‌خواهد. شماره پذیرفته نمی‌شود و دکمه ارسال شماره دوباره می‌آید.', '📵 این ربات فقط شماره‌های ایران (' . self::LRM . '+98) را می‌پذیرد. اگر حساب تلگرامتان با شماره ایرانی است، آن را با دکمه زیر بفرستید؛ وگرنه به پشتیبانی پیام بدهید.'),
            BotText::PhoneVerified->value => self::message('تایید شماره', 'بعد از اینکه شماره مشتری تایید شد؛ و وقتی مشتری با شماره تاییدشده شماره خودش را دوباره می‌فرستد، مثلا از اپلیکیشن فروشگاه.', '✅ شماره شما تایید شد.'),
            BotText::PhoneNotNeeded->value => self::message('شماره لازم نیست', 'وقتی مشتری شماره‌ای می‌فرستد که ربات نخواسته است: تایید شماره موبایل خاموش است، مشتری از آن معاف است، یا شماره شخص دیگری است؛ شماره ذخیره نمی‌شود و ربات در همان مرحله‌ای که بود می‌ماند.', '📱 ربات به این شماره نیازی ندارد و آن را ذخیره نکرد.'),
            BotText::JoinPrompt->value => self::message('درخواست عضویت', 'وقتی عضویت در کانال‌ها لازم است؛ دکمه هر کانال و «عضو شدم» زیر آن می‌آید.', '📢 برای استفاده از ربات، اول در کانال‌های زیر عضو شوید و بعد «عضو شدم» را بزنید:'),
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
            BotText::PlansEmpty->value => self::message('پلنی نیست', 'وقتی هیچ پلنی برای فروش نیست.', 'فعلا پلنی برای فروش نداریم؛ کمی بعد دوباره سر بزنید.'),
            BotText::SellingPaused->value => self::message('فروش متوقف است', 'وقتی فروش این ربات از طرف فروشگاه اصلی متوقف شده است: به جای لیست پلن‌ها، و به خرید، تمدید، حجم، زمان و کاربر اضافه، شارژ کیف پول و اکانت تست.', '🛑 فعلا خرید، تمدید و اکانت تست در این ربات ممکن نیست.
سرویس‌های فعلی شما مثل قبل کار می‌کنند؛ برای اطلاعات بیشتر به پشتیبانی پیام بدهید.'),
            BotText::CategoryPlans->value => self::message('انتخاب پلن در دسته', 'بالای دکمه‌های پلن‌های یک دسته.', '<b>%category%</b>

یک پلن انتخاب کنید:', self::vars('category')),
            BotText::PlanButton->value => self::button('دکمه پلن', 'هر پلن در لیست پلن‌ها — و در انتخاب پلن تمدید، برای سرویسی که پلن ندارد یا تمدید با پلن دیگر (جز پلن فعلی سرویس، که «دکمه پلن فعلی در انتخاب پلن تمدید» است) — یک دکمه است.', '%plan% — %traffic% / %duration% — %price%', self::vars('plan', 'traffic', 'duration', 'price', traffic: 'حجم پلن', duration: 'مدت پلن', price: self::PLAN_PRICE . '؛ در انتخاب پلن تمدید، قیمت تمدید با همان پلن'), ['plan']),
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
            BotText::CustomUnavailable->value => self::message('سرویس دلخواه در دسترس نیست', 'وقتی سرویس دلخواه خاموش شده، یا سروری برای آن در دسترس نیست — در خرید، و در تمدید با سرویس دلخواه.', CustomServices::OFF . ' کمی بعد دوباره سر بزنید.'),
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
            BotText::GiftMark->value => self::part('نشان هدیه روی دکمه پلن', 'آخر دکمه پلنی که خرید یا تمدید آن برای این مشتری هدیه دارد («هدیه همراه خرید»)، روی هر سروری که انتخاب کند؛ یک ایموجی یا یک کلمه کوتاه. خالی بماند، دکمه پلن نشانی ندارد.', '🎁'),
            BotText::PlanGifts->value => self::part('هدیه‌های پلن', 'زیر جزئیات پلنی که خرید آن هدیه دارد: هدیه‌هایی که روی همه سرورهای پلن به مشتری می‌رسد.', '🎁 <b>هدیه همراه این خرید:</b>
%gifts%', self::vars('gifts')),
            BotText::PlanGiftsSomeServers->value => self::part('هدیه‌های بعضی سرورها', 'زیر جزئیات پلن، برای هدیه‌هایی که فقط روی بعضی از سرورهای پلن می‌رسد (مثلا سروری که زمان و حجم اضافه نمی‌پذیرد)؛ صفحه پرداخت هر سرور، هدیه‌های خودش را نشان می‌دهد.', '🎁 هدیه فقط روی بعضی سرورها:
%gifts%', self::vars('gifts', gifts: 'هدیه‌هایی که فقط بعضی سرورهای پلن دارند، هر کدام در یک خط')),
            BotText::GiftOffer->value => self::part('هدیه یک پیشنهاد', 'یک خط از هدیه‌های پلن و صفحه پرداخت (و یادآوری تمدید زودهنگام): نام پیشنهاد هدیه و همه چیزی که می‌دهد.', '%gift_name%: %gift_words%', self::vars('gift_name', 'gift_words')),
            BotText::GiftChoice->value => self::part('هدیه به انتخاب مشتری', 'یک خط از هدیه‌های پلن (و یادآوری تمدید زودهنگام)، برای هدیه‌ای که مشتری یکی را از چند هدیه انتخاب می‌کند؛ خود انتخاب در صفحه پرداخت است.', '%gift_name%، یکی به انتخاب شما: %gift_words%', self::vars('gift_name', 'gift_words', gift_words: 'هدیه‌هایی که مشتری یکی را انتخاب می‌کند')),
            BotText::GiftBox->value => self::part('جعبه شانس', 'یک خط از هدیه‌های پلن و صفحه پرداخت، برای «جعبه شانس»: هنگام تحویل، یکی از چند هدیه با قرعه به مشتری می‌رسد.', '🎲 %gift_name%، یکی از این‌ها به قید قرعه: %gift_words%', self::vars('gift_name', 'gift_words', gift_words: 'هدیه‌هایی که ممکن است از جعبه شانس بیرون بیاید')),
            BotText::GiftFirstPurchase->value => self::part('هدیه مخصوص اولین خرید', 'داخل پرانتز بعد از هدیه‌ای در جزئیات پلن که فقط با اولین خرید مشتری داده می‌شود.', 'فقط برای خرید اول'),
            BotText::GiftUntil->value => self::part('پایان مهلت هدیه', 'داخل پرانتز بعد از هدیه‌ای در جزئیات پلن که تاریخ پایان دارد.', 'تا %date%', self::vars('date', date: 'تاریخ و ساعت پایان هدیه')),
            BotText::GiftsMore->value => self::part('هدیه‌های دیگر', 'آخر فهرست هدیه‌ها (پلن، صفحه پرداخت، تحویل سفارش و یادآوری تمدید)، وقتی هدیه‌ها آن‌قدر زیادند که در یک پیام تلگرام جا نمی‌شوند: چند هدیه دیگر هم هست.', 'و %count% هدیه دیگر', self::vars('count', count: 'تعداد هدیه‌هایی که نوشته نشد')),
            BotText::PlanUsageButton->value => self::button('دکمه پلن «پرداخت به ازای مصرف»', 'به جای «دکمه پلن»، برای پلنی که «پرداخت به ازای مصرف» است: هزینه هر گیگابایتی که سرویس آن مصرف می‌کند از کیف پول برداشته می‌شود.', '%plan% — مصرفی — هر گیگابایت %unit_price%', self::vars('plan', 'unit_price', 'price', unit_price: 'قیمت هر گیگابایت مصرف این پلن', price: 'هزینه ساخت سرویس این پلن برای این مشتری، صفر وقتی هزینه ساخت ندارد'), ['plan']),
            BotText::PlanUsageDetails->value => self::message('جزئیات پلن «پرداخت به ازای مصرف»', 'به جای «جزئیات پلن»، بعد از انتخاب پلنی که «پرداخت به ازای مصرف» است؛ «انتخاب سرور» یا «سروری در دسترس نیست» زیر آن می‌آید. قیمت خرید اول، قیمت نماینده و تخفیف‌ها روی هزینه ساخت می‌آیند و خط‌هایشان زیر آن.', '<b>%plan%</b>%description%

💳 پرداخت به ازای مصرف
💰 قیمت هر گیگابایت: <b>%unit_price%</b>
🧾 هزینه ساخت: %price%
👥 تعداد کاربر: %devices%

💡 این سرویس سقف حجم و تاریخ پایان ندارد و هزینه هر گیگابایتی که مصرف می‌کنید از کیف پول برداشته می‌شود. وقتی موجودی کیف پول تمام شود، سرویس خاموش می‌شود (حذف نمی‌شود) و با شارژ کیف پول، خودکار دوباره روشن می‌شود؛ اگر موقع خرید موجودی نداشته باشید، سرویس خاموش ساخته می‌شود تا کیف پول را شارژ کنید. تا وقتی کیف پول بدهی دارد یا سرویس دیگری از همین نوع به‌خاطر موجودی خاموش است، نمی‌توانید این پلن را بخرید.', self::vars('plan', 'description', 'unit_price', 'price', 'devices', unit_price: 'قیمت هر گیگابایت مصرف این پلن', price: 'هزینه ساخت سرویس برای این مشتری: قیمت خرید اول اگر هنوز سرویسی نخریده، یا قیمت نماینده اگر نماینده یا همکار است، و بعد از بیشترین تخفیف خودکار او؛ یا متن «بدون هزینه ساخت»')),
            BotText::PlanUsageNoFee->value => self::part('بدون هزینه ساخت', 'مقدار %price% در جزئیات پلن «پرداخت به ازای مصرف» و %amount% صفحه پرداخت آن، وقتی هزینه ساخت سرویس صفر است.', 'بدون هزینه ساخت'),
            BotText::PlanUsageFeeOnly->value => self::part('قیمت ویژه فقط برای هزینه ساخت', 'زیر جزئیات و صفحه پرداخت پلن «پرداخت به ازای مصرف»، بعد از خط‌های قیمت خرید اول، قیمت نماینده یا تخفیف، وقتی یکی از آن‌ها آمده است.', 'ℹ️ قیمت ویژه و تخفیف بالا فقط برای هزینه ساخت است؛ قیمت هر گیگابایت برای همه یکی است.'),
            BotText::PlanUsageInDebt->value => self::message('خرید با کیف پول بدهکار', 'وقتی مشتری پلن «پرداخت به ازای مصرف» را می‌خرد ولی کیف پولش بدهکار است؛ چیزی سفارش داده نمی‌شود و دکمه افزایش موجودی زیر آن می‌آید.', 'کیف پول شما بدهی دارد؛ اول آن را شارژ کنید تا بدهی صاف شود، بعد سرویس «پرداخت به ازای مصرف» تازه بخرید.

💳 موجودی کیف پول: %balance%', self::vars('balance')),
            BotText::PlanUsageServiceOff->value => self::message('خرید وقتی سرویس دیگری خاموش است', 'وقتی مشتری پلن «پرداخت به ازای مصرف» را می‌خرد ولی سرویس دیگری از همین نوع دارد که به‌خاطر موجودی کیف پول خاموش است؛ چیزی سفارش داده نمی‌شود و دکمه افزایش موجودی زیر آن می‌آید.', '🪫 سرویس <code>%client%</code> شما به‌خاطر موجودی کیف پول خاموش است؛ با شارژ دست‌کم %need% خودکار روشن می‌شود.

بعد از شارژ، سرویس تازه بخرید.', self::vars('client', 'need')),
            BotText::ServerButton->value => self::button('دکمه سرور', 'زیر جزئیات پلن، صفحه اکانت تست و مرحله سرور سرویس دلخواه، یک دکمه برای هر سرور، به رنگ و جای دکمه‌ای که برای آن سرور تعیین شده است.', '🌍 %server%', self::vars('server'), ['server']),
            BotText::PlanNoServer->value => self::message('سروری در دسترس نیست', 'وقتی هیچ سرور این پلن فعلا قابل فروش نیست.', 'فعلا سروری برای این پلن در دسترس نیست؛ کمی بعد دوباره سر بزنید.'),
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
            BotText::CheckoutNoGateway->value => self::message('روش پرداختی فعال نیست', 'وقتی هیچ روش پرداختی فعال نیست.', 'فعلا هیچ روش پرداختی فعال نیست؛ به پشتیبانی پیام بدهید.'),
            BotText::CheckoutNoMethodForAmount->value => self::message('روش پرداختی برای این مبلغ نیست', 'زیر صفحه پرداخت، وقتی روش پرداخت فعالی هست اما هیچ کدام این مبلغ را نمی‌پذیرد: بیرون از کمترین و بیشترین مبلغ هر روش است، یا کارت‌های روش کارت به کارت سقف روزانه‌شان پر شده است.', 'برای این مبلغ روش پرداختی نیست؛ مبلغ دیگری انتخاب کنید یا به پشتیبانی پیام بدهید.'),
            BotText::CheckoutMethodBlocked->value => self::popup('روش پرداخت برای مشتری بسته است', 'اعلان وقتی مشتری روشی را انتخاب می‌کند که پشتیبانی آن را برای او مسدود کرده است (لیست سیاه همان روش پرداخت)، مثلا با دکمه صفحه پرداختی که پیش از مسدود شدن باز کرده بود؛ چیزی سفارش داده نمی‌شود و صفحه پرداخت بدون آن روش دوباره می‌آید. روش مسدود در صفحه پرداخت او نشان داده نمی‌شود.', '⛔️ این روش پرداخت برای شما فعال نیست؛ روش دیگری انتخاب کنید یا به پشتیبانی پیام بدهید.'),
            BotText::CheckoutFree->value => self::button('دکمه دریافت رایگان', 'در صفحه پرداخت پلن رایگان (قیمت صفر)، به جای دکمه‌های روش پرداخت؛ سرویس بدون پرداخت تحویل می‌شود.', '🎁 دریافت رایگان'),
            BotText::CheckoutUsage->value => self::message('صفحه پرداخت پلن «پرداخت به ازای مصرف»', 'به جای «صفحه پرداخت»، بعد از انتخاب سرور پلنی که «پرداخت به ازای مصرف» است؛ دکمه روش‌های پرداخت هزینه ساخت زیر آن می‌آید، یا «ساخت سرویس» وقتی هزینه ساخت ندارد. سفارش وقتی ثبت می‌شود که مشتری یکی را بزند.', '🧾 <b>خرید اشتراک</b>

پلن: %plan%
سرور: %server%
💳 پرداخت به ازای مصرف: هر گیگابایت %unit_price%
هزینه ساخت: <b>%amount%</b>

💡 هزینه هر گیگابایت مصرف از کیف پول برداشته می‌شود؛ وقتی موجودی تمام شود، سرویس خاموش می‌شود و با شارژ کیف پول دوباره روشن می‌شود.', self::vars('plan', 'server', 'unit_price', 'amount', unit_price: 'قیمت هر گیگابایت مصرف این پلن', amount: 'هزینه ساخت سرویس، بعد از تخفیف‌ها؛ یا متن «بدون هزینه ساخت»')),
            BotText::CheckoutUsageFree->value => self::button('دکمه ساخت سرویس «پرداخت به ازای مصرف»', 'در صفحه پرداخت پلن «پرداخت به ازای مصرف» که هزینه ساخت ندارد، به جای «دریافت رایگان»؛ سرویس همان لحظه ساخته می‌شود.', '✅ ساخت سرویس'),
            BotText::CheckoutPlanNote->value => self::part('یادداشت پیش‌فاکتور پلن', 'زیر صفحه پرداخت پلنی که یادداشت پیش‌فاکتور دارد (فرم پلن)، چه خرید و چه تمدید، درست بالای دکمه‌های روش پرداخت.', '📌 %plan_note%', self::vars('plan_note')),
            BotText::CheckoutDiscount->value => self::part('خط تخفیف', 'زیر صفحه پرداخت خرید، تمدید، حجم، زمان یا کاربر اضافه، یک خط برای هر تخفیفی که روی مبلغ آمده است: تخفیف خودکار (فروش ویژه، تخفیف اختصاصی یا سطح وفاداری) و کد تخفیف.', '🏷 %discount%: %amount% تخفیف', self::vars('discount', 'amount', discount: 'تخفیف، با نام و درصدش، یا کد تخفیف', amount: 'مبلغی که این تخفیف کم کرد')),
            BotText::CheckoutBeforeDiscount->value => self::part('مبلغ پیش از تخفیف', 'زیر خط‌های تخفیف صفحه پرداخت؛ مبلغ صفحه پرداخت بعد از همه تخفیف‌هاست.', 'مبلغ پیش از تخفیف: <s>%regular%</s>', self::vars('regular', regular: 'مبلغ پیش از تخفیف‌ها')),
            BotText::CheckoutGifts->value => self::part('هدیه‌های سفارش', 'زیر صفحه پرداخت خرید یا تمدید پلن، بعد از خط‌های تخفیف: هدیه‌هایی که با همین سفارش می‌رسد («هدیه همراه خرید»).', '🎁 <b>هدیه این سفارش:</b>
%gifts%', self::vars('gifts')),
            BotText::CheckoutGiftPicked->value => self::part('هدیه انتخاب‌شده', 'یک خط از هدیه‌های صفحه پرداخت، برای هدیه‌ای که مشتری خودش انتخاب می‌کند؛ دکمه هر هدیه زیر همان صفحه است.', '%gift_name%: %gift_words% (با دکمه‌های زیر می‌توانید عوضش کنید)', self::vars('gift_name', 'gift_words', gift_words: 'هدیه‌ای که الان انتخاب شده است')),
            BotText::CheckoutGiftButton->value => self::button('دکمه هدیه', 'زیر صفحه پرداخت، برای هر هدیه‌ای که مشتری می‌تواند انتخاب کند.', '🎁 %gift_words%', self::vars('gift_words'), ['gift_words']),
            BotText::CheckoutGiftChosen->value => self::button('دکمه هدیه انتخاب‌شده', 'همان دکمه هدیه، برای هدیه‌ای که الان انتخاب شده است.', '✅ %gift_words%', self::vars('gift_words'), ['gift_words']),
            BotText::CheckoutGiftsChanged->value => self::popup('هدیه‌های سفارش عوض شد', 'اعلان وقتی مشتری یک روش پرداخت را می‌زند و هدیه‌های سفارش از وقتی صفحه پرداخت نشان داده شد عوض شده است: مهلت هدیه تمام شده، ظرفیتش پر شده یا هدیه تازه‌ای آمده است. چیزی سفارش یا پرداخت نمی‌شود و صفحه پرداخت تازه به جای آن می‌آید.', 'هدیه این سفارش تغییر کرد؛ پیش‌فاکتور تازه را ببینید و دوباره روش پرداخت را بزنید.'),
            BotText::CheckoutMethodCurrency->value => self::part('مبلغ روش پرداخت ارزی', 'زیر صفحه پرداخت، یک خط برای هر روش پرداختی که درگاهش مبلغ را به ارز دیگری می‌خواهد (مثل NOWPayments به دلار): مبلغی که آن روش برای همین صفحه می‌خواهد، با تخفیف‌ها. قیمتی که به همان ارز نوشته شده است (ارز قیمت پلن یا «قیمت ثابت ارزی») همان‌طور می‌آید؛ وگرنه مبلغ تومانی با نرخ «نرخ ارز»، یا نرخی که در تنظیمات خود روش پرداخت نوشته شده است. روشی که نرخ ارز آن الان در دسترس نیست در صفحه پرداخت نمی‌آید.', '💵 %payment_method%: <b>%currency_amount%</b>', self::vars('payment_method', 'currency_amount', currency_amount: 'مبلغی که این روش پرداخت به ارز درگاهش می‌خواهد، با رقم انگلیسی و کد ارز'), ['currency_amount']),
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
            BotText::DiscountCodeAsk->value => self::message('درخواست کد تخفیف', 'بعد از دکمه «کد تخفیف دارم»؛ پیام بعدی مشتری کد تخفیف اوست.', '🏷 کد تخفیفتان را بفرستید.

حروف کوچک و بزرگ فرقی ندارند.'),
            BotText::DiscountCodeOwn->value => self::part('کدهای تخفیف مشتری', 'زیر «درخواست کد تخفیف»، بالای دکمه کدهایی که مشتری همراه خریدهایش هدیه گرفته و هنوز استفاده نکرده است.', '🎁 کدهای تخفیف شما؛ برای استفاده، روی کد بزنید:'),
            BotText::DiscountCodeOwnButton->value => self::button('دکمه کد تخفیف مشتری', 'زیر «درخواست کد تخفیف»، برای هر کد تخفیفی که مشتری هدیه گرفته است؛ با زدن آن، کد روی صفحه پرداخت اعمال می‌شود.', '🎁 کد %gift_discount%: %gift_code%', self::vars('gift_discount', 'gift_code', gift_discount: 'تخفیف کد: درصد (با سقفش) یا مبلغ'), ['gift_code']),
            BotText::DiscountCodeRefused->value => self::message('کد تخفیف پذیرفته نشد', 'وقتی کدی که مشتری فرستاده برای این خرید معتبر نیست؛ ربات منتظر کد دیگری می‌ماند و دکمه «بازگشت» به صفحه پرداخت برمی‌گردد.', '⛔️ %reason%

کد دیگری بفرستید، یا به صفحه پرداخت برگردید.', self::vars('reason', reason: 'چرا کد پذیرفته نشد')),
            BotText::DiscountCodeDropped->value => self::part('کد تخفیف برداشته شد', 'زیر صفحه پرداخت، وقتی کد تخفیفی که مشتری برای همین خرید فرستاده بود دیگر معتبر نیست و برداشته شد.', '⚠️ کد تخفیف شما برداشته شد: %reason%', self::vars('reason', reason: 'چرا کد دیگر معتبر نیست')),
            BotText::DiscountCodeLost->value => self::message('کد تخفیف هنگام پرداخت', 'وقتی مشتری روش پرداخت را انتخاب می‌کند و کد تخفیفش همان لحظه دیگر معتبر نیست (مثلا ظرفیتش پر شد)؛ چیزی سفارش داده نمی‌شود و دکمه «بازگشت» صفحه پرداخت را بدون کد نشان می‌دهد.', '⛔️ کد تخفیف شما دیگر معتبر نیست: %reason%

چیزی پرداخت نشد؛ به صفحه پرداخت برگردید.', self::vars('reason', reason: 'چرا کد دیگر معتبر نیست')),
            BotText::OrderNotPending->value => self::message('سفارش دیگر باز نیست', 'وقتی مشتری سفارشی را پرداخت می‌کند یا رسید سفارشی را می‌فرستد که پرداخت یا لغو شده است، یا «بررسی پرداخت» صفحه پرداخت آنلاین چنین سفارشی را می‌زند و پرداختی روی آن ثبت نشده است.', 'این سفارش دیگر قابل پرداخت نیست.'),
            BotText::PayInsufficient->value => self::message('موجودی کافی نیست', 'وقتی مشتری با کیف پول پرداخت می‌کند و موجودی کم است؛ دکمه افزایش موجودی زیر آن می‌آید.', 'موجودی کیف پول کافی نیست.
موجودی: <b>%balance%</b>
مبلغ سفارش: <b>%amount%</b>
کمبود: <b>%missing%</b>', self::vars('balance', 'missing') + ['amount' => 'مبلغ سفارش']),
            BotText::PayFailed->value => self::message('پرداخت ناموفق', 'وقتی پرداخت انجام نمی‌شود.', 'پرداخت انجام نشد: %reason%', self::vars('reason')),
            BotText::CardInstructions->value => self::message('راهنمای کارت به کارت', 'بعد از انتخاب روش کارت به کارت؛ «درخواست ارسال رسید» پشت آن می‌آید (وقتی «تایید خودکار واریز» روشن است، «واریز دقیق و تایید خودکار») و دکمه‌های کپی شماره کارت و مبلغ زیر آن. وقتی «جلوگیری از اسکرین‌شات و فوروارد» روشن است (تنظیمات ربات › پرداخت کارت به کارت)، این پیام فوروارد و ذخیره نمی‌شود.', 'مبلغ %amount% را به شماره کارت زیر واریز کنید:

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

برای پرداخت کارت به کارت، به پیوی پشتیبانی پیام بدهید: %contact%
شماره سفارش را بفرستید تا شماره کارت را بگیرید و بعد از واریز، عکس رسید را همان‌جا برای پشتیبانی بفرستید. بعد از تایید پشتیبانی، %outcome%.

%instructions%', self::vars('order', 'amount', 'contact', 'outcome', 'instructions', amount: 'مبلغی که مشتری واریز می‌کند')),
            BotText::CardToSupportAuto->value => self::message('پرداخت در پیوی پشتیبانی با تایید خودکار', 'به جای «پرداخت کارت به کارت در پیوی پشتیبانی»، وقتی «تایید خودکار واریز» هم روشن است: مبلغ پرداخت چند تومان بیشتر از مبلغ سفارش و مخصوص همین پرداخت است، و واریز آن با پیامک بانک خودکار تایید می‌شود. شماره کارتی نشان داده نمی‌شود و دکمه پیوی پشتیبانی زیر آن می‌آید؛ ربات منتظر رسید نمی‌ماند.', '🧾 سفارش ' . self::LRM . '#%order% ثبت شد.
مبلغ: <b>%amount%</b> (<code>%amount_rial%</code> ریال)

برای پرداخت کارت به کارت، به پیوی پشتیبانی پیام بدهید: %contact%
شماره سفارش را بفرستید تا شماره کارت را بگیرید و دقیقا همین مبلغ را، تا آخرین رقم، واریز کنید. پرداخت شما خودکار تایید می‌شود، معمولا تا یک دقیقه، و %outcome%؛ لازم نیست رسید بفرستید. فقط اگر تا چند دقیقه تایید نشد، عکس رسید را برای پشتیبانی بفرستید.

%instructions%', self::vars('order', 'amount', 'amount_rial', 'contact', 'outcome', 'instructions', amount: 'مبلغی که مشتری واریز می‌کند')),
            BotText::CardToSupportButton->value => self::button('دکمه پیوی پشتیبانی', 'زیر پیام پرداخت کارت به کارت در پیوی پشتیبانی و یادآوری آن، و زیر پیام پرداخت آنلاینی که پشتیبانی باید بررسی کند، وقتی راه ارتباط با پشتیبانی (تنظیمات ربات › عمومی) یک آی‌دی یا لینک است؛ پیوی پشتیبانی را باز می‌کند.', '💬 پیام به پشتیبانی'),
            BotText::PayInstructionsSuffix->value => self::part('درخواست ارسال رسید', 'انتهای راهنمای کارت به کارت؛ وقتی «تایید خودکار واریز» روشن است، «واریز دقیق و تایید خودکار» به جای آن می‌آید.', '

بعد از واریز، عکس رسید را همین‌جا بفرستید.'),
            BotText::PayInstructionsAuto->value => self::part('واریز دقیق و تایید خودکار', 'به جای «درخواست ارسال رسید» در انتهای راهنمای کارت به کارت، وقتی «تایید خودکار واریز» روشن است: مبلغ هر پرداخت کارت به کارت چند تومان بیشتر از مبلغ سفارش و مخصوص همان پرداخت است، و واریز همین مبلغ با پیامک بانک خودکار تایید می‌شود. ربات همچنان منتظر رسید می‌ماند، برای وقتی که واریز تایید نشد.', '

⚠️ دقیقا همین مبلغ را واریز کنید، تا آخرین رقم؛ رقم‌های آخر آن مخصوص پرداخت شماست.
✅ پرداخت شما خودکار تایید می‌شود، معمولا تا یک دقیقه؛ لازم نیست رسید بفرستید. فقط اگر تا چند دقیقه تایید نشد، عکس رسید را همین‌جا بفرستید.'),
            BotText::OrderDeadline->value => self::part('مهلت پرداخت سفارش', 'فقط زیر «راهنمای کارت به کارت» (شماره کارت و مبلغ) و زیر «یادآوری پرداخت» که پشتیبانی می‌فرستد، وقتی سفارش پرداخت‌نشده تا یک روز دیگر خودکار لغو می‌شود («مهلت سفارش پرداخت‌نشده» در «زمان‌بندی کارها»، از آخرین تغییر سفارش)؛ مهلت دورتر نشان داده نمی‌شود. سفارشی که رسیدش در بررسی پشتیبانی است لغو نمی‌شود.', '⏳ مهلت پرداخت: تا %until%', self::vars('until', until: 'زمانی که سفارش پرداخت‌نشده تا آن باز می‌ماند و بعد خودکار لغو می‌شود، به وقت فروشگاه'), ['until']),
            BotText::PayOnline->value => self::message('پرداخت آنلاین', 'بعد از انتخاب روشی که در صفحه درگاه پرداخت می‌شود (مثل CubePay)؛ دکمه «پرداخت» صفحه درگاه را باز می‌کند و «بررسی پرداخت» و «بازگشت» زیر آن می‌آید. وقتی درگاه کارتی برای نمایش می‌دهد (در CubePay با «🤖 نمایش کارت در ربات»، در اطلس‌پی با «نمایش مستقیم اطلاعات پرداخت»، و در آبان گیت وی با «نمایش کارت در ربات و سایت» در تنظیمات روش پرداخت فروشگاه)، کارت هم زیر آن می‌آید (متن «کارت پرداخت آنلاین»). رسیدی لازم نیست: وقتی درگاه پرداخت را تایید کند، سفارش خودکار تحویل می‌شود.', '💳 <b>پرداخت آنلاین سفارش ' . self::LRM . '#%order%</b>

💰 مبلغ: <b>%amount%</b>%gateway_fee%%deadline%

با دکمه زیر به صفحه پرداخت بروید و همین مبلغ را بپردازید. بعد از پرداخت، سفارش خودکار تحویل می‌شود و لازم نیست رسید بفرستید؛ %outcome%.', self::vars('order', 'deadline', 'gateway_fee', amount: 'مبلغی که صفحه درگاه می‌خواهد؛ ممکن است از مبلغ سفارش بیشتر باشد: چند تومانی که درگاه برای شناختن واریز اضافه می‌کند، و کارمزد درگاه وقتی مشتری آن را می‌پردازد', outcome: 'نتیجه پرداخت (یکی از متن‌های نتیجه رسید)')),
            BotText::PayOnlineDeadline->value => self::part('مهلت پرداخت آنلاین', 'مقدار %deadline% در پیام پرداخت آنلاین: تا کی صفحه درگاه پول می‌پذیرد — مهلتی که درگاه گفته است، یا وقتی درگاه مهلتی نگفته است، مدتی که فروشگاه صفحه آن درگاه را نگه می‌دارد.', '
⏳ مهلت پرداخت: تا %until%', self::vars('until'), ['until']),
            BotText::PayOnlineFee->value => self::part('کارمزد پرداخت آنلاین', 'مقدار %gateway_fee% در پیام پرداخت آنلاین، وقتی مشتری کارمزد درگاه را می‌پردازد: کارمزدی که در تنظیمات روش پرداخت بر عهده مشتری گذاشته‌اید (CubePay)، کارمزدی که در پنل زرین‌پال بر عهده پرداخت‌کننده است، کارمزدی که در داشبورد ریالیت بر عهده مشتری گذاشته‌اید، یا مبلغی که اطلس‌پی روی مبلغ سفارش می‌گذارد؛ وگرنه نمی‌آید.', ' (شامل %fee% کارمزد درگاه)', self::vars('fee'), ['fee']),
            BotText::PayOnlineCurrency->value => self::part('مبلغ ارزی پرداخت آنلاین', 'زیر پیام پرداخت آنلاین، وقتی درگاه مبلغ را به ارز دیگری می‌خواهد (مثل NOWPayments به دلار): مبلغی که صفحه درگاه به آن ارز می‌خواهد، همان که با ساختن پرداخت ثبت شد. برای درگاهی که به تومان پرداخت می‌شود نمی‌آید.', '💵 مبلغ به %currency%: <b>%currency_amount%</b>', self::vars('currency', 'currency_amount'), ['currency_amount']),
            BotText::PayOnlineCard->value => self::part('کارت پرداخت آنلاین', 'زیر پیام پرداخت آنلاین، وقتی درگاه کارتی برای نمایش می‌دهد: در CubePay با «🤖 نمایش کارت در ربات»، در اطلس‌پی با «نمایش مستقیم اطلاعات پرداخت»، و در آبان گیت وی با «نمایش کارت در ربات و سایت» در تنظیمات روش پرداخت فروشگاه؛ نام صاحب کارت و بانک آن وقتی درگاه گفته است (متن‌های «صاحب کارت پرداخت آنلاین» و «بانک کارت»)، و دکمه‌های کپی شماره کارت و مبلغ زیر پیام می‌آید. درگاه واریز را خودش تایید می‌کند. وقتی «جلوگیری از اسکرین‌شات و فوروارد» روشن است (تنظیمات ربات › پرداخت کارت به کارت)، این پیام فوروارد و ذخیره نمی‌شود.', 'یا همین مبلغ را به این کارت واریز کنید:
💳 شماره کارت: <code>%card%</code>%card_holder%%bank%
💰 مبلغ: <code>%amount_rial%</code> ریال

⚠️ مبلغ باید دقیقا همین باشد، تا آخرین رقم؛ وگرنه پرداخت شناخته نمی‌شود.', self::vars('card', 'card_holder', 'bank', 'amount_digits', 'amount_rial'), ['card']),
            BotText::PayOnlineCardHolder->value => self::part('صاحب کارت پرداخت آنلاین', 'مقدار %card_holder% در کارت پرداخت آنلاین، وقتی درگاه نام صاحب کارت را داده است؛ وگرنه نمی‌آید.', '
👤 به نام <b>%holder%</b>', self::vars('holder'), ['holder']),
            BotText::PayOnlineReturn->value => self::part('بازگشت به فروشگاه بعد از پرداخت آنلاین', 'زیر پیام پرداخت آنلاین، فقط برای درگاهی که پرداخت را با مشخصات همراه بازگشت مشتری از صفحه‌اش تایید می‌کند (پی‌استار، بیت‌پی و پی‌پینگ). پی‌استار و پی‌پینگ پولی را که تا ۱۰ دقیقه تایید نشود به مشتری برمی‌گردانند.', '⚠️ بعد از پرداخت، صفحه درگاه را نبندید و از همان صفحه به فروشگاه برگردید تا پرداخت همان لحظه تایید شود؛ اگر برنگردید، ممکن است تایید نشود.'),
            BotText::PayOnlineButton->value => self::button('دکمه پرداخت آنلاین', 'زیر پیام پرداخت آنلاین؛ صفحه پرداخت درگاه را باز می‌کند.', '💳 پرداخت'),
            BotText::PayOnlineCheck->value => self::button('دکمه بررسی پرداخت', 'زیر پیام پرداخت آنلاین؛ از درگاه می‌پرسد پرداخت انجام شده است یا نه، و اگر شده سفارش را تحویل می‌دهد.', '🔄 بررسی پرداخت'),
            BotText::PayOnlineWaiting->value => self::popup('پرداخت آنلاین هنوز نرسیده', 'اعلان وقتی مشتری «بررسی پرداخت» را می‌زند و درگاه هنوز پرداختی ثبت نکرده است، یا مشتری چند ثانیه پیش هم پرسیده بود.', 'هنوز پرداختی ثبت نشده است. اگر پرداخت کرده‌اید، چند لحظه بعد دوباره «بررسی پرداخت» را بزنید.'),
            BotText::PayOnlineReviewing->value => self::popup('پرداخت آنلاین در حال بررسی درگاه', 'اعلان وقتی مشتری «بررسی پرداخت» را می‌زند و درگاه پولی برای این پرداخت گرفته ولی هنوز آن را بررسی می‌کند: رسیدی در بررسی، یا بخشی از مبلغ که رسیده است. اگر مشتری همان سفارش را دوباره با همان روش پرداخت کند، همین متن به جای پیام پرداخت آنلاین می‌آید.', 'پرداخت شما رسیده و هنوز در حال بررسی است؛ دوباره پرداخت نکنید. چند دقیقه بعد دوباره «بررسی پرداخت» را بزنید.'),
            BotText::PayOnlineReviewingReturn->value => self::popup('پرداخت آنلاین رسیده و بازگشتی ثبت نشده', 'به جای «پرداخت آنلاین در حال بررسی درگاه»، در اعلان «بررسی پرداخت» و وقتی مشتری همان سفارش را دوباره پرداخت می‌کند، برای درگاهی که پرداخت را با مشخصات همراه بازگشت مشتری از صفحه‌اش تایید می‌کند (مثل پی‌استار) و هنوز بازگشتی نرسیده است.', 'پرداخت شما رسیده و هنوز تایید نشده است؛ دوباره پرداخت نکنید. اگر هنوز در صفحه درگاه هستید، از همان صفحه به فروشگاه برگردید؛ وگرنه صبر کنید: یا تایید می‌شود یا درگاه مبلغ را برمی‌گرداند.'),
            BotText::PayOnlineReviewingRest->value => self::popup('پرداخت آنلاین در حال بررسی درگاه، با راه پرداخت بقیه', 'به جای «پرداخت آنلاین در حال بررسی درگاه» در اعلان «بررسی پرداخت»، وقتی صفحه پرداخت هنوز باز است و درگاه مبلغ را در چند بخش هم می‌پذیرد (مثل آبان گیت وی و اطلس‌پی).', 'پرداخت شما رسیده و در حال بررسی است؛ دوباره پرداخت نکنید. اگر فقط بخشی از مبلغ را پرداخت کرده‌اید، بقیه را در همان صفحه پرداخت کنید. چند دقیقه بعد دوباره «بررسی پرداخت» را بزنید.'),
            BotText::PayOnlineRest->value => self::part('پرداخت بقیه مبلغ در درگاه', 'زیر «پرداخت آنلاین در حال بررسی درگاه»، وقتی مشتری سفارشی را دوباره پرداخت می‌کند که درگاه پولی برای آن گرفته و صفحه پرداختش هنوز باز است، در درگاهی که مبلغ را در چند بخش هم می‌پذیرد (مثل آبان گیت وی و اطلس‌پی)؛ دکمه «پرداخت» همان صفحه را باز می‌کند.', 'اگر فقط بخشی از مبلغ را پرداخت کرده‌اید، بقیه آن را با دکمه زیر در همان صفحه پرداخت کنید.%deadline%', self::vars('deadline')),
            BotText::PayOnlineConfirming->value => self::message('پرداخت آنلاین رسیده و در حال تایید', 'وقتی مشتری سفارشی را دوباره پرداخت می‌کند که درگاه (مثل پی‌استار) پولش را گرفته ولی هنوز تایید نکرده است و صفحه پرداختش دوباره باز نمی‌شود؛ صفحه تازه‌ای باز نمی‌شود تا مشتری دو بار پرداخت نکند.', '⏳ پرداخت سفارش ' . self::LRM . '#%order% به درگاه رسیده و در حال تایید است؛ دوباره پرداخت نکنید.

اگر هنوز در صفحه درگاه هستید، از همان صفحه به فروشگاه برگردید؛ وگرنه کمی صبر کنید: یا پرداخت تایید می‌شود یا درگاه مبلغ را به حساب شما برمی‌گرداند. اگر طول کشید، با شماره سفارش به پشتیبانی پیام بدهید.', self::vars('order')),
            BotText::PayOnlinePaid->value => self::popup('پرداخت آنلاین تایید شد', 'اعلان وقتی «بررسی پرداخت» پرداخت را تایید می‌کند؛ نتیجه (سرویس، تمدید، شارژ کیف پول…) در پیام جدا می‌آید.', '✅ پرداخت شما تایید شد؛ نتیجه همین‌جا فرستاده می‌شود.'),
            BotText::PayOnlineAlreadyPaid->value => self::popup('پرداخت آنلاین قبلا تایید شده', 'اعلان وقتی «بررسی پرداخت» پرداختی را می‌پرسد که پیش از آن تایید شده است.', '✅ این پرداخت قبلا تایید شده است.'),
            BotText::PayOnlineDone->value => self::message('صفحه پرداخت آنلاین پرداخت شد', 'به جای پیام پرداخت آنلاین، وقتی «بررسی پرداخت» می‌گوید پرداخت تایید شده است؛ دکمه‌های پرداخت و کارت از زیر آن برداشته می‌شود و نتیجه در پیام جدا می‌آید.', '✅ پرداخت آنلاین سفارش ' . self::LRM . '#%order% تایید شد.', self::vars('order')),
            BotText::PayOnlineClosed->value => self::message('مهلت پرداخت آنلاین تمام شد', 'وقتی مشتری «بررسی پرداخت» را می‌زند، مهلت صفحه درگاه بدون پرداخت تمام شده است و سفارش هنوز باز است؛ دکمه «بازگشت» صفحه پرداخت همان سفارش را دوباره نشان می‌دهد تا با صفحه تازه‌ای پرداخت شود. سفارشی که دیگر باز نیست «سفارش دیگر باز نیست» را می‌گیرد.', '⌛ مهلت پرداخت سفارش ' . self::LRM . '#%order% تمام شد و پرداختی ثبت نشد.

برای پرداخت، دوباره روش پرداخت را انتخاب کنید.', self::vars('order')),
            BotText::PayOnlineHeld->value => self::popup('پرداخت آنلاین در بررسی پشتیبانی', 'اعلان وقتی مشتری «بررسی پرداخت» را می‌زند و پرداخت برای بررسی به پشتیبانی رسیده است: درگاه آن را با سفارش یا مبلغ دیگری تایید کرد، آن را با مبلغی جز مبلغ خواسته‌شده تایید نکرد یا روشن نگفت که تایید کرده است، پولی را که روی آن گرفت تا پایان مهلت تسویه (به‌طور پیش‌فرض دو روز، «زمان‌بندی کارها») بی‌نتیجه نگه داشت، آن را بست یا پولش را برگرداند با اینکه پیش‌تر گفته بود پولی برای آن رسیده است، یا درباره پرداخت‌هایی که اعلان‌هایش یا بازگشت‌های مشتری نام بردند تا آن موقع جوابی نداد؛ پرداختی که درگاهش دیگر نصب نیست؛ ارز دیجیتالی که پس از پایان مهلت پرداخت به کیف پول فروشگاه فرستاده شد و ارزشش دیگر به مبلغ آن نمی‌رسد؛ و پرداختی که سفارشش پیش‌تر بسته شده بود (مهلتش تمام شده یا با روش دیگری پرداخت شده) ولی درگاه برایش از پولی خبر داد، تا وقتی پشتیبانی «لغو پرداخت» را بزند. همین متن وقتی هم می‌آید که مشتری همان سفارش را دوباره پرداخت می‌کند؛ چیزی پرداخت نمی‌شود و دکمه پیوی پشتیبانی زیر آن می‌آید. پرداختی که پشتیبانی آن را لغو کرده است دیگر این متن را نمی‌گیرد، و پرداختی که درگاه پولش را به مشتری برمی‌گرداند «پرداخت آنلاین برگشتی» را می‌گیرد.', 'پرداخت شما برای بررسی به پشتیبانی رسید؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.'),
            BotText::PayOnlineHeldMoneyBack->value => self::popup('پرداخت آنلاین برگشتی', 'به جای «پرداخت آنلاین در بررسی پشتیبانی»، وقتی درگاهی که مبلغ را به تومان می‌خواهد پرداخت را تایید نکرده است و پولش را به حساب مشتری برمی‌گرداند: مبلغی جز مبلغ خواسته‌شده رسید، پرداخت به موقع تایید نشد، یا درگاه پول را برگرداند با اینکه پیش‌تر گفته بود پرداخت شده یا در حال تایید است. همین متن وقتی هم می‌آید که مشتری همان سفارش را دوباره پرداخت می‌کند؛ چیزی پرداخت نمی‌شود و دکمه پیوی پشتیبانی زیر آن می‌آید. اگر فروشگاه خودش، نه در جواب مشتری، آن را بفهمد، «پول پرداخت آنلاین برمی‌گردد» فرستاده می‌شود. برای درگاهی که مبلغ را به ارز دیگری می‌خواهد، «پرداخت آنلاین برگشتی با ایمیل» می‌آید.', 'درگاه این پرداخت را تایید نکرد و مبلغ آن را به حساب شما برمی‌گرداند؛ سفارش در بررسی پشتیبانی است و برای پیگیری می‌توانید به پشتیبانی پیام بدهید.'),
            BotText::PayOnlineHeldMoneyBackEmail->value => self::popup('پرداخت آنلاین برگشتی با ایمیل', 'به جای «پرداخت آنلاین برگشتی»، همان‌جاها، برای درگاهی که مبلغ را به ارز دیگری می‌خواهد و با ارز دیجیتال پرداخت می‌شود (NOWPayments، OxaPay و CoinPayments)؛ مثلا وقتی پول پس از پایان مهلت درگاه رسید. بعضی از آن‌ها، مثل CoinPayments، پول را با ایمیلی پس می‌دهند که مشتری در صفحه درگاه نوشته است و خودش باید آن را پس بگیرد. اگر فروشگاه خودش، نه در جواب مشتری، آن را بفهمد، «پول پرداخت آنلاین با ایمیل برمی‌گردد» فرستاده می‌شود.', 'درگاه این پرداخت را تایید نکرد و مبلغ آن را برمی‌گرداند. اگر در صفحه درگاه ایمیل داده‌اید، ایمیلتان را ببینید؛ شاید باید پول را از آنجا پس بگیرید. برای پیگیری به پشتیبانی پیام بدهید.'),
            BotText::PayOnlineUnreachable->value => self::popup('درگاه پرداخت جواب نمی‌دهد', 'اعلان وقتی مشتری «بررسی پرداخت» را می‌زند و الان نمی‌شود از درگاه پرسید؛ چیزی تغییر نمی‌کند و مشتری می‌تواند کمی بعد دوباره بررسی کند.', 'نتیجه پرداخت الان معلوم نشد. اگر پرداخت کرده‌اید، دوباره پرداخت نکنید؛ کمی بعد دوباره «بررسی پرداخت» را بزنید و اگر تایید نشد، به پشتیبانی پیام بدهید.'),
            BotText::PayOnlineCredentialMoved->value => self::popup('پرداخت با کد قبلی درگاه', 'وقتی پرداخت با کد مرچنت یا کلیدی باز شده است که در تنظیمات روش پرداخت عوض شده، و فروشگاه نتیجه‌اش را خودکار از درگاه نمی‌گیرد: اعلان «بررسی پرداخت»، و پیامی که به جای صفحه تازه می‌آید اگر مشتری سفارشی را که درگاه پولی برایش گرفته دوباره پرداخت کند.', 'فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد؛ اگر پرداخت کرده‌اید دوباره پرداخت نکنید و به پشتیبانی پیام بدهید.'),
            BotText::PayOnlineUnasked->value => self::popup('درگاه پرسیده نشد', 'اعلان وقتی مشتری «بررسی پرداخت» را می‌زند، صفحه درگاه هنوز باز است و درگاه پرسیده نمی‌شود، یا چند ثانیه پس از بررسی قبلی دوباره آن را می‌زند: درگاهی (مثل بیت‌پی) که فقط با شماره تراکنشی جواب می‌دهد که هنگام بازگشت مشتری از صفحه‌اش به فروشگاه می‌رسد، و هنوز بازگشتی نرسیده است. پشتیبانی می‌تواند شماره تراکنش را از پنل درگاه بردارد و با «ثبت شماره تراکنش» ثبت کند.', 'این درگاه نتیجه را فقط وقتی به ما می‌دهد که بعد از پرداخت، از صفحه آن به فروشگاه برگردید؛ هنوز بازگشتی ثبت نشده است. اگر پرداخت کرده‌اید و برنگشتید، به پشتیبانی پیام بدهید.'),
            BotText::PayOnlineClosedUnasked->value => self::message('مهلت پرداخت آنلاین تمام شد و درگاه پرسیده نشد', 'به جای «مهلت پرداخت آنلاین تمام شد»، وقتی مهلت صفحه درگاهی (مثل بیت‌پی) تمام شده است که فقط با شماره تراکنشی جواب می‌دهد که هنگام بازگشت مشتری از صفحه‌اش به فروشگاه می‌رسد، و بازگشتی نرسید: درگاه پرسیده نشد، پس نمی‌شود گفت پرداختی نشده است. دکمه پیوی پشتیبانی و «بازگشت» زیر آن می‌آید؛ «بازگشت» وقتی سفارش هنوز باز است صفحه پرداخت همان سفارش را دوباره نشان می‌دهد تا اگر مشتری پرداخت نکرده است با صفحه تازه‌ای پرداخت کند، وگرنه به منوی اصلی برمی‌گردد. پشتیبانی می‌تواند شماره تراکنش را از پنل درگاه بردارد و با «ثبت شماره تراکنش» ثبت کند.', '⌛ مهلت پرداخت سفارش ' . self::LRM . '#%order% در صفحه درگاه تمام شد و معلوم نیست پرداخت شده است یا نه: این درگاه نتیجه را فقط وقتی به ما می‌دهد که بعد از پرداخت، از صفحه آن به فروشگاه برگردید، و بازگشتی ثبت نشد.

اگر پرداخت کرده‌اید، دوباره پرداخت نکنید و به پشتیبانی پیام بدهید تا آن را در پنل درگاه بررسی کند.', self::vars('order')),
            BotText::PayCoin->value => self::message('پرداخت مستقیم با ارز دیجیتال', 'بعد از انتخاب روشی که مشتری در آن ارز دیجیتال را مستقیم به آدرس فروشگاه می‌فرستد (بدون صفحه درگاه). دکمه‌های کپی مقدار و آدرس، کد QR، «بررسی پرداخت»، «ثبت هش تراکنش» و «بازگشت» زیر آن می‌آید. فروشگاه واریز را خودش در شبکه پیدا می‌کند و رسیدی لازم نیست. مقدار هر پرداخت کمی بیشتر از قیمت و مخصوص همان پرداخت است.', '🪙 <b>پرداخت سفارش ' . self::LRM . '#%order%</b>
💰 مبلغ سفارش: <b>%amount%</b>%deadline%

از کیف پول یا صرافی خودتان بفرستید:
ارز: <b>%coin%</b>
شبکه: <b>%network%</b>
مقدار: <code>%coin_amount%</code>
آدرس: <code>%coin_address%</code>%memo_line%

⚠️ دقیقا همین مقدار باید به آدرس برسد، تا آخرین رقم اعشار و فقط روی همین شبکه. اگر صرافی کارمزد را از مقدار کم می‌کند، کارمزد را به آن اضافه کنید.
✅ چند دقیقه بعد از رسیدن آن، سفارش خودکار تحویل می‌شود و لازم نیست رسید بفرستید؛ %outcome%.', self::vars('order', 'amount', 'deadline', 'coin', 'network', 'coin_amount', 'coin_address', 'memo_line', outcome: 'نتیجه پرداخت (یکی از متن‌های نتیجه رسید)'), ['coin', 'network', 'coin_amount', 'coin_address', 'memo_line']),
            BotText::PayCoinMemo->value => self::part('کامنت پرداخت با ارز دیجیتال', 'مقدار %memo_line% در «پرداخت مستقیم با ارز دیجیتال»، وقتی انتقال باید کامنت (Memo) داشته باشد؛ وگرنه نمی‌آید.', '
کامنت (Memo): <code>%memo%</code>
📝 کامنت را هم حتما وارد کنید؛ پرداخت با آن شناخته می‌شود.', self::vars('memo'), ['memo']),
            BotText::PayCoinCopyAmount->value => self::button('دکمه کپی مقدار ارز', 'زیر «پرداخت مستقیم با ارز دیجیتال»؛ مقدار را با رقم انگلیسی کپی می‌کند.', '📋 کپی مقدار'),
            BotText::PayCoinCopyAddress->value => self::button('دکمه کپی آدرس', 'زیر «پرداخت مستقیم با ارز دیجیتال»؛ آدرس فروشگاه را کپی می‌کند.', '📋 کپی آدرس'),
            BotText::PayCoinCopyMemo->value => self::button('دکمه کپی کامنت', 'زیر «پرداخت مستقیم با ارز دیجیتال»، وقتی انتقال باید کامنت (Memo) داشته باشد.', '📋 کپی کامنت'),
            BotText::PayCoinPage->value => self::button('دکمه کد QR آدرس', 'زیر «پرداخت مستقیم با ارز دیجیتال»؛ صفحه‌ای از فروشگاه را با کد QR آدرس و همین مشخصات باز می‌کند.', '📷 کد QR آدرس'),
            BotText::PayCoinWaiting->value => self::popup('واریز ارز دیجیتال هنوز نرسیده', 'اعلان وقتی مشتری زیر «پرداخت مستقیم با ارز دیجیتال» «بررسی پرداخت» را می‌زند و واریزی با مقدار آن در شبکه پیدا نشده است، یا چند ثانیه پیش هم پرسیده بود.', 'هنوز واریزی با این مقدار پیدا نشده است؛ تایید شبکه چند دقیقه طول می‌کشد. اگر فرستاده‌اید، دوباره پرداخت نکنید و کمی بعد دوباره «بررسی پرداخت» را بزنید.'),
            BotText::PayCoinConfirming->value => self::popup('واریز ارز دیجیتال در حال تایید شبکه', 'وقتی تراکنش مشتری در شبکه پیدا شده ولی هنوز نهایی نیست: اعلان «بررسی پرداخت»، و جواب هشی که مشتری فرستاده است.', 'تراکنش شما پیدا شد و شبکه هنوز آن را تایید می‌کند؛ دوباره پرداخت نکنید. یکی دو دقیقه بعد «بررسی پرداخت» را بزنید.'),
            BotText::PayCoinShort->value => self::popup('واریز ارز دیجیتال کمتر از مبلغ', 'به جای «واریز ارز دیجیتال در حال تایید شبکه»، وقتی واریزی با کامنت همین پرداخت نهایی شده ولی به اندازه کل مبلغ نیست و مهلت پرداخت هنوز تمام نشده است. واریزها با هم جمع نمی‌شوند: فقط واریز کل مبلغ، یک‌جا و با همان کامنت، پرداخت را تایید می‌کند. اگر مشتری همان سفارش را دوباره با همان روش پرداخت کند، این متن بالای «پرداخت مستقیم با ارز دیجیتال» می‌آید تا آدرس، مقدار و کامنت را دوباره ببیند.', '⚠️ واریز رسیده به اندازه کل مبلغ نیست و واریزها جمع نمی‌شوند. تا پایان مهلت، کل مقدار را یک‌جا با همان کامنت بفرستید، نه باقی را؛ اگر تازه فرستاده‌اید صبر کنید، یا به پشتیبانی پیام بدهید.'),
            BotText::PayCoinShortUnread->value => self::popup('واریز ارز دیجیتال کمتر از مبلغ، وقتی شبکه جواب نمی‌دهد', 'اعلان وقتی مشتری «بررسی پرداخت» را می‌زند، پیش‌تر واریزی کمتر از کل مبلغ برای این پرداخت رسیده و مهلت آن هنوز تمام نشده است، ولی الان نمی‌شود واریزها را از شبکه خواند؛ آدرس و مقدار سر جای خود می‌مانند.', 'الان معلوم نیست کل مبلغ رسیده است یا نه، چون شبکه جواب نمی‌دهد. اگر کل مبلغ را فرستاده‌اید دوباره نفرستید؛ چند دقیقه دیگر دوباره «بررسی پرداخت» را بزنید.'),
            BotText::PayCoinShortOver->value => self::popup('واریز ارز دیجیتال کمتر از مبلغ، پس از مهلت', 'به جای «واریز ارز دیجیتال کمتر از مبلغ»، وقتی مهلت پرداخت هم تمام شده است: آدرس دیگر نشان داده نمی‌شود و پرداخت به بررسی پشتیبانی می‌رسد.', '⚠️ واریزی که برای سفارش ' . self::LRM . '#%order% رسید به اندازه کل مبلغ نیست و مهلت آن تمام شده است. دیگر چیزی برای آن نفرستید و با شماره سفارش به پشتیبانی پیام بدهید.', self::vars('order')),
            BotText::PayCoinUnreachable->value => self::popup('شبکه ارز دیجیتال جواب نمی‌دهد', 'اعلان وقتی مشتری «بررسی پرداخت» را می‌زند و الان نمی‌شود واریزها را از شبکه خواند؛ چیزی تغییر نمی‌کند و مشتری می‌تواند کمی بعد دوباره بررسی کند یا هش تراکنش را بدهد.', 'شبکه الان جواب نمی‌دهد. اگر فرستاده‌اید، دوباره پرداخت نکنید؛ کمی بعد دوباره بررسی کنید یا هش تراکنش را ثبت کنید.'),
            BotText::PayCoinClosed->value => self::message('مهلت پرداخت با ارز دیجیتال تمام شد', 'به جای «پرداخت مستقیم با ارز دیجیتال»، وقتی مشتری «بررسی پرداخت» را می‌زند، مهلت پرداخت تمام شده و واریزی با مقدار آن پیدا نشده است و سفارش هنوز باز است؛ «ثبت هش تراکنش» زیر آن می‌ماند و «بازگشت» صفحه پرداخت همان سفارش را دوباره نشان می‌دهد.', '⌛ مهلت پرداخت سفارش ' . self::LRM . '#%order% تمام شد و واریزی با مقدار آن پیدا نشد.

اگر فرستاده‌اید، دوباره پرداخت نکنید و هش تراکنش را ثبت کنید. اگر نفرستاده‌اید و هنوز می‌خواهید، با «بازگشت» دوباره روش پرداخت را انتخاب کنید.', self::vars('order')),
            BotText::PayCoinHash->value => self::button('دکمه ثبت هش تراکنش', 'زیر «پرداخت مستقیم با ارز دیجیتال» و پس از تمام شدن مهلت آن؛ هش تراکنش را از مشتری می‌پرسد.', '🔎 ثبت هش تراکنش'),
            BotText::PayCoinHashHint->value => self::part('راهنمای ثبت هش تراکنش', 'زیر «پرداخت مستقیم با ارز دیجیتال»، زیر «مهلت پرداخت با ارز دیجیتال تمام شد»، و زیر «سفارش دیگر باز نیست» وقتی مشتری «بررسی پرداخت» چنین پرداختی را می‌زند: کی مشتری هش تراکنش را بدهد.', '🔎 اگر فرستادید و تا چند دقیقه تایید نشد، «ثبت هش تراکنش» را بزنید تا فروشگاه همان تراکنش را پیدا کند.'),
            BotText::PayCoinHashAsk->value => self::message('درخواست هش تراکنش', 'بعد از زدن «ثبت هش تراکنش»؛ ربات منتظر هش یا لینک تراکنش می‌ماند.', '🔎 هش (TxID) تراکنش پرداخت سفارش ' . self::LRM . '#%order% یا لینک آن را همین‌جا بفرستید.

کیف پول یا صرافی، هش را بعد از ارسال در جزئیات تراکنش یا برداشت نشان می‌دهد.', self::vars('order')),
            BotText::PayCoinHashRefused->value => self::message('هش تراکنش پذیرفته نشد', 'وقتی متنی که مشتری فرستاده هش تراکنش نیست، یا چند هش پشت هم فرستاده است؛ ربات همچنان منتظر هش می‌ماند.', '⚠️ %reason%', self::vars(reason: 'چرا پذیرفته نشد و مشتری چه کند'), ['reason']),
            BotText::PayCoinHashNotFound->value => self::message('تراکنشی با این هش پیدا نشد', 'وقتی مشتری هش را فرستاده، ولی شبکه هنوز آن را نمی‌شناسد یا آن تراکنش واریز این پرداخت نیست. هش روی پرداخت می‌ماند و فروشگاه تا ۲۴ ساعت، حتی اگر سفارش بسته شود، خودش دوباره نگاه می‌کند و اگر چیزی پیدا کند به مشتری پیام می‌دهد.', '🔎 هش ثبت شد، ولی هنوز واریزی با آن برای این پرداخت پیدا نشده است. دوباره پرداخت نکنید.

اگر تازه فرستاده‌اید، فروشگاه تا ۲۴ ساعت خودش دوباره بررسی می‌کند و اگر واریز را پیدا کند به شما پیام می‌دهد. اگر نه، ببینید هش کامل و درست باشد و روی همان شبکه فرستاده باشید. اگر تا آن موقع خبری نشد، با همین هش به پشتیبانی پیام بدهید.'),
            BotText::PayCoinHashClosed->value => self::message('هش پس از مهلت پرداخت پیدا نشد', 'به جای «تراکنشی با این هش پیدا نشد»، وقتی مهلت پرداخت هم تمام شده است؛ دکمه پیوی پشتیبانی زیر آن می‌آید.', '🔎 هش ثبت شد، ولی واریزی با آن برای پرداخت سفارش ' . self::LRM . '#%order% پیدا نشد و مهلت این پرداخت تمام شده است.

اگر فرستاده‌اید، دوباره پرداخت نکنید؛ هش و شبکه را بررسی کنید و با شماره سفارش به پشتیبانی پیام بدهید.', self::vars('order')),
            BotText::PayCoinHashShort->value => self::message('هش ثبت شد و کل مبلغ هنوز نرسیده', 'به جای «تراکنشی با این هش پیدا نشد»، وقتی واریزی کمتر از کل مبلغ برای این پرداخت رسیده و مهلت آن هنوز تمام نشده است: چه هش همان واریز را داده باشد، چه هش واریز کل مبلغ را که هنوز دیده نشده است. «بررسی پرداخت»، «ثبت هش تراکنش» و دکمه پیوی پشتیبانی زیر آن می‌آید؛ «بازگشت» به صفحه پرداخت همان سفارش می‌برد و با انتخاب دوباره همان روش، آدرس و مقدار نشان داده می‌شود.', '🔎 هش ثبت شد، ولی هنوز واریزی به اندازه کل مبلغ این پرداخت پیدا نشده است.

اگر کل مبلغ را یک‌جا فرستاده‌اید، دوباره نفرستید و چند دقیقه صبر کنید؛ فروشگاه خودش دوباره بررسی می‌کند و وقتی آن را پیدا کند همین‌جا به شما پیام می‌دهد. اگر نفرستاده‌اید، تا پایان مهلت کل مقدار را یک‌جا به همان آدرس و با همان کامنت بفرستید؛ واریزها با هم جمع نمی‌شوند. اگر خبری نشد، با همین هش به پشتیبانی پیام بدهید.'),
            BotText::PayCoinHashShortKept->value => self::message('هش ثبت شد، کل مبلغ هنوز نرسیده و شبکه جواب نمی‌دهد', 'به جای «هش ثبت شد و شبکه جواب نمی‌دهد»، وقتی پیش‌تر واریزی کمتر از کل مبلغ برای این پرداخت رسیده و مهلت آن هنوز تمام نشده است. «بررسی پرداخت» و دکمه پیوی پشتیبانی زیر آن می‌آید؛ «بازگشت» به صفحه پرداخت همان سفارش می‌برد و با انتخاب دوباره همان روش، آدرس و مقدار نشان داده می‌شود.', '⏳ هش ثبت شد، ولی شبکه الان جواب نمی‌دهد و معلوم نیست کل مبلغ این پرداخت رسیده است یا نه.

اگر کل مبلغ را فرستاده‌اید، دوباره نفرستید و چند دقیقه صبر کنید؛ فروشگاه خودش دوباره بررسی می‌کند و وقتی آن را پیدا کند همین‌جا به شما پیام می‌دهد. اگر نفرستاده‌اید، تا پایان مهلت کل مقدار را یک‌جا به همان آدرس و با همان کامنت بفرستید؛ واریزها با هم جمع نمی‌شوند. اگر خبری نشد، با همین هش به پشتیبانی پیام بدهید.'),
            BotText::PayCoinHashKept->value => self::message('هش ثبت شد و شبکه جواب نمی‌دهد', 'وقتی مشتری هش را فرستاده و الان نمی‌شود آن را از شبکه پرسید؛ هش روی پرداخت می‌ماند و فروشگاه تا ۲۴ ساعت، حتی اگر سفارش بسته شود، خودش دوباره می‌پرسد. اگر شبکه در این مدت هیچ جوابی ندهد، پرداخت به بررسی پشتیبانی می‌رسد و مشتری پیام می‌گیرد.', '⏳ هش ثبت شد، ولی شبکه الان جواب نمی‌دهد.

دوباره پرداخت نکنید؛ فروشگاه تا ۲۴ ساعت خودش دوباره بررسی می‌کند و اگر واریز را پیدا کند همین‌جا به شما پیام می‌دهد. اگر تا آن موقع خبری نشد، با همین هش به پشتیبانی پیام بدهید.'),
            BotText::PayCoinHashUnkept->value => self::message('هش ثبت نشد', 'وقتی الان نمی‌شود هش را از شبکه پرسید و روی پرداخت هم نماند (چند هش هم‌زمان رسید)؛ مشتری باید آن را دوباره بفرستد.', '⚠️ شبکه الان جواب نمی‌دهد و هش ثبت نشد؛ چند دقیقه بعد «ثبت هش تراکنش» را بزنید و دوباره آن را بفرستید.'),
            BotText::ReceiptInReview->value => self::message('رسید قبلی در حال بررسی', 'وقتی «هر مشتری فقط یک رسید در انتظار بررسی» روشن است (تنظیمات ربات › پرداخت کارت به کارت) و مشتری رسید دیگری می‌فرستد یا پرداخت کارت به کارت تازه‌ای شروع می‌کند، در حالی که رسید قبلی‌اش هنوز در انتظار بررسی است؛ چیزی سفارش داده نمی‌شود.', '⏳ رسید سفارش ' . self::LRM . '#%order% هنوز در حال بررسی پشتیبانی است.

تا اعلام نتیجه صبر کنید؛ بعد از آن می‌توانید رسید تازه بفرستید یا پرداخت کارت به کارت تازه‌ای شروع کنید.', self::vars('order', order: 'شماره سفارشی که رسیدش در حال بررسی است')),
            BotText::ReceiptBlocked->value => self::message('رسید از مشتری مسدود', 'وقتی مشتری رسید پرداختی را می‌فرستد که روش پرداختش را پشتیبانی برای او مسدود کرده است (لیست سیاه همان روش پرداخت؛ معمولا بعد از رسید جعلی)؛ رسید پذیرفته نمی‌شود و پرداخت برای تصمیم پشتیبانی می‌ماند.', '⛔️ رسید سفارش ' . self::LRM . '#%order% پذیرفته نمی‌شود؛ برای پیگیری به پشتیبانی پیام بدهید.', self::vars('order')),
            BotText::ReceiptOrderExpired->value => self::message('رسید پس از پایان مهلت پرداخت', 'وقتی مشتری رسید پرداختی را می‌فرستد که سفارشش با تمام شدن «مهلت سفارش پرداخت‌نشده» («زمان‌بندی کارها») لغو شده است؛ رسید پذیرفته نمی‌شود. اگر مشتری واریز کرده باشد، رسید را در «پشتیبانی» می‌فرستد تا پشتیبانی بررسی کند.', '⌛ مهلت پرداخت این فاکتور (سفارش ' . self::LRM . '#%order%) تمام شده بود؛ اگر واریز کرده‌اید، رسید را در «پشتیبانی» بفرستید تا بررسی شود.', self::vars('order')),
            BotText::ReceiptWaiting->value => self::message('منتظر رسید', 'وقتی ربات منتظر عکس رسید است: بعد از «ارسال رسید» یک یادآوری، و وقتی مشتری به جای عکس رسید چیز دیگری می‌نویسد (وقتی «تایید خودکار واریز» روشن است، «منتظر رسید با تایید خودکار» به جای آن). دکمه‌ای زیر آن نیست؛ منوی ربات با ' . self::LRM . '/menu می‌آید.', 'عکس رسید پرداخت را بفرستید. برای کار دیگری ' . self::LRM . '/menu را بفرستید.'),
            BotText::ReceiptWaitingAuto->value => self::message('منتظر رسید با تایید خودکار', 'به جای «منتظر رسید»، وقتی «تایید خودکار واریز» روشن است و مشتری بعد از راهنمای کارت به کارت به جای عکس رسید چیزی می‌نویسد؛ بعد از دکمه «ارسال رسید» همان «منتظر رسید» می‌آید. دکمه‌ای زیر آن نیست؛ منوی ربات با ' . self::LRM . '/menu می‌آید.', 'وقتی دقیقا همان مبلغ را واریز کنید، پرداخت شما خودکار تایید می‌شود و لازم نیست رسید بفرستید. اگر واریز کرده‌اید و تا چند دقیقه تایید نشد، عکس رسید را همین‌جا بفرستید. برای کار دیگری ' . self::LRM . '/menu را بفرستید.'),
            BotText::ReceiptNotImage->value => self::message('رسید باید عکس باشد', 'وقتی مشتری به جای عکس رسید، فایل یا پیام دیگری می‌فرستد.', 'فقط عکس رسید پذیرفته می‌شود؛ عکس یا اسکرین‌شات رسید واریز را بفرستید.'),
            BotText::ReceiptReceived->value => self::message('دریافت رسید', 'بعد از دریافت رسید، وقتی رسید فقط دستی تایید می‌شود.', 'رسید دریافت شد ✅
بعد از تایید پشتیبانی، %outcome%.', self::vars('outcome')),
            BotText::ReceiptReceivedTimed->value => self::message('دریافت رسید با مهلت', 'بعد از دریافت رسید، وقتی روش پرداخت مهلت تایید خودکار دارد.', 'رسید دریافت شد ✅
بعد از بررسی، %outcome%؛ حداکثر تا %wait% دیگر.', self::vars('outcome', 'wait')),
            BotText::ReceiptOutcomeSubscription->value => self::part('نتیجه رسید: اشتراک', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد»، پیام «پرداخت آنلاین» و پیام پرداخت در پیوی پشتیبانی، وقتی سفارش خرید اشتراک است.', 'اشتراک شما فعال می‌شود و همین‌جا برایتان می‌فرستیم'),
            BotText::ReceiptOutcomeRenewal->value => self::part('نتیجه رسید: تمدید', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد»، پیام «پرداخت آنلاین» و پیام پرداخت در پیوی پشتیبانی، وقتی سفارش تمدید سرویس است.', 'سرویس شما تمدید می‌شود و همین‌جا خبر می‌دهیم'),
            BotText::ReceiptOutcomeTopup->value => self::part('نتیجه رسید: شارژ کیف پول', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد»، پیام «پرداخت آنلاین» و پیام پرداخت در پیوی پشتیبانی، وقتی سفارش شارژ کیف پول است.', 'کیف پول شما شارژ می‌شود و همین‌جا خبر می‌دهیم'),
            BotText::ReceiptOutcomeExtraTraffic->value => self::part('نتیجه رسید: حجم اضافه', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد»، پیام «پرداخت آنلاین» و پیام پرداخت در پیوی پشتیبانی، وقتی سفارش خرید حجم اضافه برای سرویس است.', 'حجم به سرویس شما اضافه می‌شود و همین‌جا خبر می‌دهیم'),
            BotText::ReceiptOutcomeExtraTime->value => self::part('نتیجه رسید: زمان اضافه', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد»، پیام «پرداخت آنلاین» و پیام پرداخت در پیوی پشتیبانی، وقتی سفارش خرید زمان اضافه برای سرویس است.', 'زمان به سرویس شما اضافه می‌شود و همین‌جا خبر می‌دهیم'),
            BotText::ReceiptOutcomeExtraDevices->value => self::part('نتیجه رسید: کاربر اضافه', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد»، پیام «پرداخت آنلاین» و پیام پرداخت در پیوی پشتیبانی، وقتی سفارش خرید کاربر اضافه برای سرویس است.', 'کاربر به سرویس شما اضافه می‌شود و همین‌جا خبر می‌دهیم'),
            BotText::PayProcessing->value => self::message('پرداخت انجام شد', 'وقتی پرداخت از کیف پول انجام شد ولی تحویل سفارش هنوز در جریان است؛ نتیجه‌اش بعدا همین‌جا فرستاده می‌شود.', '✅ پرداخت سفارش ' . self::LRM . '#%order% انجام شد؛ %outcome%.', self::vars('order', outcome: 'نتیجه پرداخت (یکی از متن‌های نتیجه رسید)')),
        ];
    }

    /** @return array<string, Draft> */
    private static function delivery(): array
    {
        return [
            BotText::PaySuccess->value => self::caption('تحویل سرویس', 'بعد از پرداخت موفق، وقتی «تحویل سرویس» سرور لینک اشتراک دارد؛ همراه عکس کد QR لینک، وقتی ساخت آن روشن است. برای «لینک اشتراک و کانفیگ»، «کانفیگ‌ها بعد از لینک» پشت آن می‌آید و برای «لینک اشتراک و نام کاربری و رمز»، «نام کاربری و رمز بعد از لینک»؛ برای «کانفیگ»، «تحویل سرویس با کانفیگ» به جای آن و برای «نام کاربری و رمز»، «تحویل سرویس با نام کاربری و رمز».', '✅ سرویس شما آماده است

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
⏳ مدت زمان: %duration%
🗜️ حجم سرویس: %traffic%

🔗 لینک اتصال:

<code>%subscription%</code>', self::vars(...self::SERVICE), ['subscription']),
            BotText::OrderGifts->value => self::part('هدیه‌های سفارش تحویل‌شده', 'زیر پیام تحویل سرویس یا تمدید، وقتی آن سفارش هدیه داشت («هدیه همراه خرید»): چه هدیه‌هایی رسید، و اگر هدیه‌ای نرسید چرا.', '🎁 <b>هدیه این سفارش:</b>
%gifts%', self::vars('gifts', gifts: 'هدیه‌های سفارش، هر کدام در یک خط؛ کد تخفیف با یک بار زدن کپی می‌شود')),
            BotText::OrderGiftCounted->value => self::part('هدیه حساب‌شده در سرویس', 'یک خط از هدیه‌های سفارش تحویل‌شده، برای زمان، حجم یا کاربر هدیه: به همان سرویس اضافه شده است.', '%gift_words% (روی همین سرویس اعمال شد)', self::vars('gift_words')),
            BotText::OrderGiftCountedLater->value => self::part('کاربر هدیه از دوره بعد', 'به جای «هدیه حساب‌شده در سرویس»، برای کاربر اضافه‌ای که همراه تمدید هدیه شده است و مثل خود تمدید از دوره بعدی سرویس حساب می‌شود.', '%gift_words% (از %date% روی همین سرویس اعمال می‌شود)', self::vars('gift_words', 'date', date: 'تاریخ شروع دوره بعدی سرویس')),
            BotText::OrderGiftComing->value => self::part('سرویس رایگان همراه سفارش', 'یک خط از هدیه‌های سفارش تحویل‌شده، برای سرویس رایگانی که پیام تحویل خودش همان موقع پشت سر این پیام می‌آید.', '%gift_words% (مشخصاتش در پیام بعدی)', self::vars('gift_words')),
            BotText::OrderGiftDue->value => self::part('هدیه‌ای که هنوز داده نشده', 'یک خط از هدیه‌های سفارش تحویل‌شده، برای هدیه‌ای که هنوز داده نشده است؛ ربات کمی بعد دوباره آن را می‌دهد و جدا خبرش را می‌فرستد.', '%gift_words% (به‌زودی داده می‌شود)', self::vars('gift_words')),
            BotText::OrderGiftForFriend->value => self::part('کد تخفیف برای یک دوست', 'زیر کد تخفیفی که همراه سفارش برای اولین خرید یک دوست هدیه شده است.', '👥 این کد را برای دوستتان بفرستید؛ خودتان نمی‌توانید از آن استفاده کنید.'),
            BotText::OrderGiftBox->value => self::part('نتیجه جعبه شانس', 'یک خط از هدیه‌های سفارش تحویل‌شده، برای هدیه‌ای که از «جعبه شانس» بیرون آمد.', '🎲 جعبه شانس: %gift_words%', self::vars('gift_words', gift_words: 'هدیه‌ای که از جعبه شانس بیرون آمد')),
            BotText::OrderGiftNotGiven->value => self::part('هدیه‌ای که داده نشد', 'یک خط از هدیه‌های سفارش تحویل‌شده، برای هدیه‌ای که با تحویل سفارش داده نشد، با دلیلش.', '%gift_words% داده نشد: %reason%', self::vars('gift_words', 'reason', reason: 'چرا هدیه داده نشد')),
            BotText::GiftService->value => self::part('سرویس هدیه', 'زیر پیام تحویل سرویسی که خودش هدیه یک سفارش است («هدیه همراه خرید»).', '🎁 این سرویس هدیه سفارش ' . self::LRM . '#%order% شماست.', self::vars('order', order: 'شماره سفارشی که این سرویس هدیه آن است')),
            BotText::UsageStartedOff->value => self::message('سرویس خاموش ساخته شد', 'بعد از تحویل سرویس «پرداخت به ازای مصرف»، در پیامی جدا، وقتی موجودی کیف پول مشتری هنگام خرید تمام شده بود و سرویس خاموش ساخته شد؛ دکمه افزایش موجودی زیر آن می‌آید، وقتی ربات شارژ کیف پول را می‌پذیرد.', '🪫 سرویس <code>%client%</code> خاموش ساخته شد: موجودی کیف پول برای هزینه مصرف کافی نیست.

💳 موجودی کیف پول: %balance%

با شارژ دست‌کم %need% سرویس خودکار روشن می‌شود.', self::vars('client', 'balance', 'need')),
            BotText::UsageStartedPaused->value => self::message('سرویس موقتا خاموش ساخته شد', 'بعد از تحویل سرویس «پرداخت به ازای مصرف» در ربات نماینده، در پیامی جدا، وقتی سرویس با اینکه موجودی کیف پول مشتری برای آن کافی است موقتا خاموش ساخته شد؛ وقتی روشن شود، «روشن شدن دوباره سرویس» می‌آید.', '⏳ سرویس <code>%client%</code> موقتا خاموش ساخته شد و خودکار روشن می‌شود؛ لازم نیست کیف پول را شارژ کنید. اگر طولانی شد، به پشتیبانی پیام بدهید.', self::vars('client')),
            BotText::PaySuccessConfigs->value => self::message('تحویل سرویس با کانفیگ', 'بعد از پرداخت موفق، به جای «تحویل سرویس» وقتی «تحویل سرویس» سرور «کانفیگ» است: کانفیگ‌های سرویس هر کدام جدا، و دکمه کد QR آن‌ها زیر آن وقتی ساخت کد QR روشن است. کانفیگ‌ها هیچ‌وقت زیر عکس نمی‌آیند؛ اگر در یک پیام جا نشوند، بقیه در پیام‌های بعدی می‌آیند. کانفیگی که فایل است فقط با نامش در متن می‌آید؛ خود فایل، و کد QR آن وقتی ساخت کد QR روشن است و متن فایل برای اسکن بیش از حد بلند نیست، پشت پیام فرستاده می‌شود.', '✅ سرویس شما آماده است

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
⏳ مدت زمان: %duration%
🗜️ حجم سرویس: %traffic%

📄 کانفیگ‌های اتصال:

%configs%

' . self::CONFIGS_HINT, self::vars(...self::CONFIGS_SERVICE), ['configs']),
            BotText::ConfigsFollowUp->value => self::message('کانفیگ‌ها بعد از لینک', 'وقتی «تحویل سرویس» سرور «لینک اشتراک و کانفیگ» است، درست بعد از پیام لینک — تحویل سرویس، اکانت تست، انتقال سرویس به سرور دیگر و لینک جدید: کانفیگ‌های سرویس هر کدام جدا، و دکمه کد QR آن‌ها زیر آن وقتی ساخت کد QR روشن است. اگر کانفیگ‌ها در یک پیام جا نشوند، بقیه در پیام‌های بعدی می‌آیند. کانفیگی که فایل است فقط با نامش در متن می‌آید؛ خود فایل، و کد QR آن وقتی ساخت کد QR روشن است و متن فایل برای اسکن بیش از حد بلند نیست، پشت پیام فرستاده می‌شود.', '📄 کانفیگ‌های سرویس <code>%client%</code>

%configs%

' . self::CONFIGS_HINT, self::vars('client', 'configs'), ['configs']),
            BotText::ConfigFileKeptElsewhere->value => self::part('فایل کانفیگ در وب‌سایت و ایمیل', 'به جای کانفیگی که فایل است، در نسخه‌ای از پیام تحویل که وب‌سایت فروشگاه نگه می‌دارد و با ایمیل فرستاده می‌شود: خود فایل در آن نسخه نمی‌آید، چون کلید خصوصی مشتری در آن است؛ ربات فایل را فرستاده است و صفحه سرویس هم آن را دارد.', '📎 فایل %config_name% را از صفحه همین سرویس بگیرید.', self::vars('config_name')),
            BotText::PaySuccessCredentials->value => self::message('تحویل سرویس با نام کاربری و رمز', 'بعد از پرداخت موفق، به جای «تحویل سرویس» وقتی «تحویل سرویس» سرور «نام کاربری و رمز» است: نام کاربری و رمز ورود سرویس، هر کدام در یک خط که با یک بار زدن کپی می‌شود. اگر هنوز از پنل خوانده نشده باشند، «نام کاربری و رمز در دسترس نیست» به جای آن‌ها می‌آید. نسخه‌ای که وب‌سایت نگه می‌دارد و با ایمیل می‌رود به جای آن‌ها «نام کاربری و رمز در وب‌سایت و ایمیل» را دارد.', '✅ سرویس شما آماده است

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
            BotText::CredentialsKeptElsewhere->value => self::part('نام کاربری و رمز در وب‌سایت و ایمیل', 'به جای %credentials% در نسخه‌ای از پیام تحویل که وب‌سایت فروشگاه نگه می‌دارد و با ایمیل فرستاده می‌شود: نام کاربری و رمز در آن نسخه نمی‌آیند؛ پیام تلگرام آن‌ها را دارد و صفحه سرویس هم نشانشان می‌دهد. لینک اکانت SSH هم، که رمز در خود آن است، در آن نسخه نمی‌آید و این متن زیر نامش می‌آید.', 'نام کاربری و رمز ورود را در صفحه همین سرویس ببینید.'),
            BotText::DeliveryUnsent->value => self::message('سرویس آماده است، پیام آن نرسید', 'وقتی خرید، تمدید یا خرید اضافه انجام شد ولی تلگرام پیام آن را نپذیرفت؛ دکمه «مشاهده سرویس» زیر آن می‌آید.', '✅ سرویس شما آماده است و آن را در «سرویس‌های من» می‌بینید. اگر پیام آن به شما نرسیده، لازم نیست دوباره پرداخت کنید.'),
            BotText::DoneUnsent->value => self::message('انجام شد، پیام آن نرسید', 'وقتی کاری که سرویس نیست (افزایش یا انتقال موجودی، گردونه، کد هدیه و مانند آن‌ها) انجام شد ولی تلگرام پیام نتیجه را نپذیرفت.', '✅ انجام شد. اگر پیام نتیجه به شما نرسیده، لازم نیست دوباره امتحان کنید.'),
            BotText::MessageComing->value => self::popup('انجام شد، پیام در راه است', 'اعلان وقتی کار مشتری (خرید، تمدید، اکانت تست، انتقال موجودی و مانند آن‌ها) انجام شد ولی تلگرام فعلا پیام آن را نمی‌گیرد؛ ربات پیام را کمی بعد می‌فرستد.', '✅ انجام شد؛ پیام آن کمی بعد می‌رسد. لازم نیست دوباره امتحان یا پرداخت کنید.'),
            BotText::PayProvisionFailed->value => self::message('ساخت سرویس ناموفق', 'وقتی پرداخت انجام شد ولی ساخت سرویس روی سرور ناموفق بود.', 'پرداخت شما ثبت شد ولی سرویس روی سرور ساخته نشد. پشتیبانی به‌زودی آن را فعال می‌کند؛ لازم نیست دوباره پرداخت کنید.'),
            BotText::PayFirstPurchaseUsed->value => self::message('سفارش خرید اول، پس از خرید دیگر', 'وقتی سفارشی با قیمت خرید اول یا کد تخفیف خرید اول پرداخت شد ولی خرید دیگری از همین مشتری زودتر پرداخت شده بود، پس این سفارش دیگر خرید اول او نبود و انجام نشد؛ سفارش لغو می‌شود و مبلغ آن به کیف پول مشتری می‌رود.', '⚠️ پرداخت سفارش ' . self::LRM . '#%order% ثبت شد، ولی سفارش انجام نشد: قیمت یا کد تخفیف آن مخصوص خرید اول بود و شما خرید دیگری را زودتر پرداخت کرده بودید.

اگر مبلغی پرداخت کرده بودید، به کیف پول شما اضافه شد.', self::vars('order')),
            BotText::PayServiceChangedHands->value => self::message('تمدید یا خرید اضافه سرویسی که منتقل شد', 'وقتی تمدید یا حجم، زمان یا کاربر اضافه سرویسی پرداخت شد ولی آن سرویس پیش از انجامش به حساب دیگری منتقل شده بود، پس دیگر سرویس این مشتری نبود و چیزی به آن اضافه نشد؛ سفارش لغو می‌شود و مبلغ آن به کیف پول مشتری می‌رود.', '⚠️ پرداخت سفارش ' . self::LRM . '#%order% ثبت شد، ولی سرویس <code>%client%</code> پیش از انجام آن به حساب دیگری منتقل شد و دیگر سرویس شما نیست؛ پس چیزی به آن اضافه نشد.

اگر مبلغی پرداخت کرده بودید، به کیف پول شما اضافه شد.', self::vars('order', 'client')),
            BotText::ReceiptRejected->value => self::message('رد رسید', 'وقتی پشتیبانی رسید را رد می‌کند؛ در پاسخ به همان رسید.', '❌ رسید شما برای سفارش ' . self::LRM . '#%order% تایید نشد.%note%

می‌توانید از منو دوباره خرید کنید یا به پشتیبانی پیام بدهید.', self::vars('order', 'note')),
            BotText::PaymentCredited->value => self::message('پرداخت پس از بسته شدن سفارش', 'وقتی درگاه آنلاین پرداختی را تایید می‌کند که سفارشش پیش از آن بسته شده بود (با روش دیگری پرداخت یا لغو شده بود)؛ مبلغ به کیف پول مشتری می‌رود.', '💳 پرداخت شما برای سفارش ' . self::LRM . '#%order% بعد از بسته شدن سفارش رسید؛ مبلغ %amount% به کیف پول شما اضافه شد.
موجودی: <b>%balance%</b>', self::vars('order', 'balance') + ['amount' => 'مبلغ پرداخت']),
            BotText::PaymentHeld->value => self::message('پرداخت آنلاین به بررسی پشتیبانی رسید', 'وقتی فروشگاه خودش، نه در جواب مشتری، می‌فهمد پولی برای یک پرداخت آنلاین رسیده که با آن جور نیست (مثلا کمتر از مبلغ، یا پولی که درگاه تا پایان مهلت تسویه نکرد) و پرداخت را برای بررسی پشتیبانی نگه می‌دارد، چه سفارش باز باشد چه بسته شده باشد. دکمه پیوی پشتیبانی زیر آن می‌آید. اگر رسیدن پول معلوم نباشد، «پرداخت آنلاین تایید نشد و به پشتیبانی رسید» فرستاده می‌شود.', '🎧 پرداخت شما برای سفارش ' . self::LRM . '#%order% برای بررسی به پشتیبانی رسید؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.', self::vars('order')),
            BotText::PaymentUnconfirmed->value => self::message('پرداخت آنلاین تایید نشد و به پشتیبانی رسید', 'به جای «پرداخت آنلاین به بررسی پشتیبانی رسید»، وقتی پرداخت برای بررسی پشتیبانی نگه داشته می‌شود ولی معلوم نیست پولی به فروشگاه رسیده باشد: درگاه جواب نداد یا روشن نگفت، یا پرداخت با کد یا کلید قبلی درگاه باز شده بود. اگر درگاه پول را به مشتری برمی‌گرداند، «پول پرداخت آنلاین برمی‌گردد» فرستاده می‌شود. اگر سفارش پیش از آن بسته شده باشد و مشتری شماره تراکنشی نداده باشد، چیزی فرستاده نمی‌شود. دکمه پیوی پشتیبانی زیر آن می‌آید.', '🎧 فروشگاه نتوانست پرداخت سفارش ' . self::LRM . '#%order% را خودش تایید کند و بررسی آن به پشتیبانی رسید.

اگر پرداخت کرده‌اید، دوباره پرداخت نکنید و با شماره سفارش به پشتیبانی پیام بدهید.', self::vars('order')),
            BotText::PaymentUnconfirmedCoin->value => self::message('پرداخت ارز دیجیتال تایید نشد و به پشتیبانی رسید', 'همان «پرداخت آنلاین تایید نشد و به پشتیبانی رسید»، برای پرداختی که مشتری در آن ارز دیجیتال را مستقیم به آدرس فروشگاه می‌فرستد: وقتی شبکه تا ۲۴ ساعت درباره هش ثبت‌شده جوابی نداد، یا واریزی که پیدا شد با هیچ پرداختی جور نبود.', '🎧 فروشگاه نتوانست پرداخت سفارش ' . self::LRM . '#%order% را خودش تایید کند و بررسی آن به پشتیبانی رسید.

اگر فرستاده‌اید، دوباره نفرستید و با شماره سفارش و هش تراکنش به پشتیبانی پیام بدهید.', self::vars('order')),
            BotText::PaymentMoneyBack->value => self::message('پول پرداخت آنلاین برمی‌گردد', 'به جای «پرداخت آنلاین به بررسی پشتیبانی رسید»، وقتی فروشگاه خودش، نه در جواب مشتری، می‌فهمد درگاهی که مبلغ را به تومان می‌خواهد پرداخت را تایید نکرده است و پولش را به حساب مشتری برمی‌گرداند. دکمه پیوی پشتیبانی زیر آن می‌آید. برای درگاهی که مبلغ را به ارز دیگری می‌خواهد، «پول پرداخت آنلاین با ایمیل برمی‌گردد» فرستاده می‌شود.', '↩️ درگاه پرداخت سفارش ' . self::LRM . '#%order% را تایید نکرد و مبلغ آن را به حساب شما برمی‌گرداند؛ این سفارش در بررسی پشتیبانی است و برای پیگیری می‌توانید به پشتیبانی پیام بدهید.', self::vars('order')),
            BotText::PaymentMoneyBackEmail->value => self::message('پول پرداخت آنلاین با ایمیل برمی‌گردد', 'به جای «پول پرداخت آنلاین برمی‌گردد»، برای درگاهی که مبلغ را به ارز دیگری می‌خواهد و با ارز دیجیتال پرداخت می‌شود (NOWPayments، OxaPay و CoinPayments). بعضی از آن‌ها، مثل CoinPayments، پول را با ایمیلی پس می‌دهند که مشتری در صفحه درگاه نوشته است و خودش باید آن را پس بگیرد. دکمه پیوی پشتیبانی زیر آن می‌آید.', '↩️ درگاه پرداخت سفارش ' . self::LRM . '#%order% را تایید نکرد و مبلغ آن را برمی‌گرداند.

اگر در صفحه درگاه ایمیل داده‌اید، ایمیلتان را ببینید؛ شاید باید پول را از آنجا پس بگیرید. این سفارش در بررسی پشتیبانی است و برای پیگیری می‌توانید به پشتیبانی پیام بدهید.', self::vars('order')),
            BotText::OrderCancelledByAdmin->value => self::message('لغو سفارش توسط پشتیبانی', 'وقتی پشتیبانی سفارشی را لغو می‌کند؛ در پاسخ به رسید، اگر فرستاده شده باشد.', '❌ پشتیبانی سفارش ' . self::LRM . '#%order% را لغو کرد.%note%

اگر مبلغی واریز کرده‌اید، به پشتیبانی پیام بدهید.', self::vars('order', 'note')),
            BotText::PaymentRefunded->value => self::message('برگشت مبلغ به کیف پول', 'وقتی پشتیبانی مبلغ پرداخت را به کیف پول مشتری برمی‌گرداند.', '↩️ مبلغ %amount% بابت سفارش ' . self::LRM . '#%order% به کیف پول شما برگشت.%note%
موجودی: <b>%balance%</b>', self::vars('order', 'note', 'balance') + ['amount' => 'مبلغ برگشتی']),
            BotText::FreeOrderRefunded->value => self::message('برگشت سفارش رایگان', 'وقتی پشتیبانی سفارشی را بازپرداخت می‌کند که مشتری برایش پولی نداده بود (سرویس رایگان یا هدیه)؛ مبلغی به کیف پول برنمی‌گردد و موجودی عوض نمی‌شود.', '↩️ سفارش ' . self::LRM . '#%order% برگشت داده شد. این سفارش رایگان بود و موجودی کیف پول شما تغییری نکرد.%note%', self::vars('order', 'note')),
            BotText::PaymentRefundedService->value => self::part('حذف سرویس خرید برگشتی', 'زیر پیام برگشت مبلغ، وقتی مبلغ یک خرید برگشت داده شد و سرویسی که با آن ساخته شده بود حذف شد.', '
🗑️ سرویس <code>%client%</code> که با این خرید ساخته شده بود حذف شد.', self::vars('client')),
            BotText::PaymentRefundedTakenBack->value => self::part('پس گرفتن تمدید یا حجم و زمان اضافه', 'زیر پیام برگشت مبلغ، وقتی مبلغ یک تمدید یا حجم و زمان اضافه برگشت داده شد و آنچه به سرویس داده بود پس گرفته شد.', '
↩️ زمان و حجمی که این سفارش به سرویس <code>%client%</code> داده بود پس گرفته شد.', self::vars('client')),
            BotText::PaymentRefundedDevicesTakenBack->value => self::part('پس گرفتن کاربر اضافه', 'زیر پیام برگشت مبلغ، وقتی مبلغ خرید کاربر اضافه برگشت داده شد و کاربرهایی که به سرویس اضافه کرده بود پس گرفته شد.', '
↩️ کاربرهایی که این سفارش به سرویس <code>%client%</code> اضافه کرده بود پس گرفته شد.', self::vars('client')),
            BotText::PaymentRefundedGiftMoney->value => self::part('کسر هدیه کیف پول از مبلغ برگشتی', 'زیر پیام برگشت مبلغ به کیف پول، وقتی شارژ کیف پولی که همراه آن سفارش هدیه شده بود از مبلغ برگشتی کم شد.', '
🎁 %gift_amount% شارژ هدیه این سفارش از این مبلغ کم شد.', self::vars('gift_amount')),
            BotText::PaymentRefundedGifts->value => self::part('پس گرفتن هدیه‌های سفارش', 'زیر پیام برگشت مبلغ، وقتی هدیه‌های دیگر آن سفارش (سرویس رایگان، کد تخفیف استفاده‌نشده) هم پس گرفته شد.', '
🎁 هدیه‌های این سفارش هم پس گرفته شد: %gifts_back%', self::vars('gifts_back')),
            BotText::TopupRefunded->value => self::message('برگشت شارژ کیف پول', 'وقتی پشتیبانی پرداخت یک شارژ کیف پول را برمی‌گرداند و مبلغ شارژ از کیف پول مشتری کم می‌شود.', '↩️ پشتیبانی پرداخت %amount% برای شارژ کیف پول (سفارش ' . self::LRM . '#%order%) را برگرداند و این مبلغ از کیف پول شما کم شد.%note%
موجودی: <b>%balance%</b>', self::vars('order', 'note', 'balance') + ['amount' => 'مبلغ شارژ']),
            BotText::TopupRefundedUndelivered->value => self::message('برگشت شارژی که نرسیده بود', 'وقتی پشتیبانی پرداخت شارژ کیف پولی را برمی‌گرداند که هنوز به کیف پول مشتری نرسیده بود؛ چیزی از موجودی کم نمی‌شود.', '↩️ پشتیبانی پرداخت %amount% برای شارژ کیف پول (سفارش ' . self::LRM . '#%order%) را برگرداند. این شارژ به کیف پول شما نرسیده بود و موجودی شما تغییری نکرد.%note%', self::vars('order', 'note') + ['amount' => 'مبلغ شارژ']),
            BotText::AdminNote->value => self::part('توضیح پشتیبانی', 'مقدار %note% در پیام‌های رد رسید، لغو، برگشت مبلغ و کارهای پشتیبانی روی سرویس، و دلیل توقف سرویس‌های یک سرور؛ اگر چیزی نوشته نشده باشد، نمی‌آید.', '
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
            BotText::ServiceButton->value => self::button('دکمه سرویس', 'هر سرویس در لیست «سرویس‌های من»، در لیست «تمدید سرویس» و در انتخاب سرویس تیکت جدید یک دکمه است.', '✨ %client% ✨', self::vars('client'), ['client']),
            BotText::ServiceUsageButton->value => self::button('دکمه سرویس «پرداخت به ازای مصرف»', 'به جای «دکمه سرویس»، برای سرویس «پرداخت به ازای مصرف» در لیست «سرویس‌های من».', '✨ %client% (مصرفی) ✨', self::vars('client'), ['client']),
            BotText::PageNext->value => self::button('دکمه صفحه بعد', 'زیر لیست سرویس‌ها و لیست تیکت‌ها، و زیر هر لیست بلند دیگر (پلن‌ها، دسته‌ها، سرورها)؛ زیر هر کانفیگ هم، برای رفتن به کانفیگ بعدی.', 'بعدی'),
            BotText::PagePrev->value => self::button('دکمه صفحه قبل', 'زیر لیست سرویس‌ها و لیست تیکت‌ها، و زیر هر لیست بلند دیگر (پلن‌ها، دسته‌ها، سرورها)؛ زیر هر کانفیگ هم، برای رفتن به کانفیگ قبلی.', 'قبلی'),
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
            BotText::ClaimMetered->value => self::message('سرویس «پرداخت به ازای مصرف» بوده است', 'وقتی سرویسی که مشتری لینکش را فرستاده، پیش‌تر در فروشگاه سرویس «پرداخت به ازای مصرف» بوده و حذف شده است؛ با لینک دوباره اضافه نمی‌شود.', '❌ ' . ClaimRefusal::Metered->message()),
            BotText::ClaimNameClash->value => self::message('نام سرویس تکراری است', 'وقتی نام سرویسی که مشتری لینکش را فرستاده با نام سرویس دیگری از همان سرور فقط در کوچکی و بزرگی حروف فرق دارد؛ تا نام یکی از آن‌ها در پنل عوض نشود، سرویس اضافه نمی‌شود.', '⚠️ ' . ClaimRefusal::NameClash->message()),
            BotText::ClaimWait->value => self::message('تلاش زیاد برای افزودن سرویس', 'وقتی مشتری در ده دقیقه لینک‌های زیادی فرستاده است.', '⏳ لینک‌های زیادی فرستاده‌اید؛ %minutes% دقیقه دیگر دوباره امتحان کنید.', self::vars('minutes')),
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
            BotText::ServiceRotateHint->value => self::part('راهنمای تغییر لینک', 'زیر صفحه سرویس، وقتی سرور امکان تغییر لینک دارد.', '💡 برای قطع دسترسی دیگران به این سرویس، «تغییر لینک» را بزنید تا لینک، کانفیگ‌ها یا رمز تازه بگیرید.'),
            BotText::ServiceCredentials->value => self::part('نام کاربری و رمز در صفحه سرویس', 'زیر صفحه سرویس، وقتی «تحویل سرویس» سرور «نام کاربری و رمز» یا «لینک اشتراک و نام کاربری و رمز» است: نام کاربری و رمز ورود سرویس، هر کدام با یک بار زدن کپی می‌شود (یا «نام کاربری و رمز در دسترس نیست»).', '🔐 اطلاعات ورود:
%credentials%', self::vars('credentials'), ['credentials']),
            BotText::ServiceStale->value => self::part('پنل در دسترس نبود', 'زیر صفحه سرویس، وقتی پنل جواب نداد و اطلاعات مربوط به آخرین به‌روزرسانی است.', '⚠️ سرور در دسترس نبود؛ این اطلاعات از آخرین به‌روزرسانی است.'),
            BotText::NoPlanName->value => self::part('نام سرویس بدون پلن', 'مقدار %plan% برای سرویسی که پلن ندارد و اکانت تست نیست — سرویسی که مشتری با لینکش اضافه کرده و روی پلنی تمدید نشده است: در صفحه سرویس و پیام‌های آن.', 'بدون پلن'),
            BotText::ServiceRemoval->value => self::part('حذف خودکار سرویس', 'زیر صفحه سرویسی که زمان یا حجمش تمام شده است و صفحه پرداخت تمدید آن، وقتی حذف خودکار سرویس‌های تمام‌شده روشن است: سرویس در این زمان از سرور و فروشگاه حذف می‌شود، مگر اینکه پیش از آن تمدید شود.', '🗑️ اگر این سرویس تا %date% تمدید نشود، حذف می‌شود.', self::vars('date', date: 'زمان حذف خودکار سرویس')),
            BotText::ServiceTestRemoval->value => self::part('حذف خودکار اکانت تست', 'زیر صفحه اکانت تست، وقتی حذف خودکار اکانت‌های تست روشن است: چند ساعت بعد از تمام شدن اکانت، یا برای اکانتی که هنوز وصل نشده چند روز بعد از ساخت آن (تنظیمات اکانت تست).', '🗑️ این اکانت تست %date% حذف می‌شود.', self::vars('date', date: 'زمان حذف خودکار اکانت تست')),
            BotText::ServiceRenewedAhead->value => self::part('سرویس تمدیدشده', 'زیر صفحه سرویسی که تمدید شده و دوره تمدیدشده آن هنوز شروع نشده است: از چه روزی دوره بعدی شروع می‌شود، تا مشتری اشتباهی دوباره تمدید نکند — تمدید تازه جای آن تمدید را می‌گیرد و مبلغش برنمی‌گردد.', '🔄 این سرویس تمدید شده است؛ دوره بعدی از %date% شروع می‌شود.', self::vars('date', date: 'روزی که دوره تمدیدشده شروع می‌شود (پایان دوره فعلی)')),
            BotText::ServiceRenewedAheadWaiting->value => self::part('سرویس تمدیدشده پیش از اولین اتصال', 'به جای «سرویس تمدیدشده»، برای سرویسی که هنوز وصل نشده و زمانش از اولین اتصال شمرده می‌شود: دوره تمدیدشده بعد از پایان دوره اول شروع می‌شود.', '🔄 این سرویس تمدید شده است؛ دوره بعدی بعد از پایان دوره اول شروع می‌شود.'),
            BotText::ServiceStatusActive->value => self::part('وضعیت: فعال', 'مقدار %status% در صفحه سرویس.', '✅ فعال'),
            BotText::ServiceStatusDisabled->value => self::part('وضعیت: غیرفعال', 'مقدار %status% در صفحه سرویس.', '⛔️ غیرفعال'),
            BotText::ServiceStatusExpired->value => self::part('وضعیت: منقضی', 'مقدار %status% در صفحه سرویس.', '⌛ منقضی شده'),
            BotText::ServiceStatusDepleted->value => self::part('وضعیت: حجم تمام شده', 'مقدار %status% در صفحه سرویس.', '⚠️ حجم تمام شده'),
            BotText::ServiceStatusDeleted->value => self::part('وضعیت: حذف شده', 'مقدار %status% در صفحه سرویس.', '❌ حذف شده'),
            BotText::ServiceStatusFrozen->value => self::part('وضعیت: متوقف‌شده', 'مقدار %status% در صفحه سرویسی که همراه سرورش متوقف شده است («توقف سرویس‌ها» در صفحه سرور)، سرویس «پرداخت به ازای مصرف» هم.', '⏸ متوقف‌شده'),
            BotText::ServiceFrozenHint->value => self::part('راهنمای سرویس متوقف‌شده', 'زیر صفحه سرویسی که همراه سرورش متوقف شده است («توقف سرویس‌ها» در صفحه سرور)، و زیر پیام «سرویس منتقل‌شده به مشتری» برای چنین سرویسی: تا راه افتادن دوباره، زمان و حجمش سر جایش می‌ماند. %note% دلیلی است که مدیر فروشگاه هنگام توقف نوشته است؛ اگر ننوشته باشد خالی می‌ماند.', '⏸ این سرویس فعلا متوقف است؛ تا دوباره راه بیفتد، زمان و حجمی از آن کم نمی‌شود و لازم نیست کاری بکنید.%note%', self::vars('note')),
            BotText::ServiceFrozenUnpaidHint->value => self::part('راهنمای سرویس متوقف‌شده با موجودی تمام‌شده', 'به جای «راهنمای سرویس متوقف‌شده»، برای سرویس «پرداخت به ازای مصرف» که موجودی کیف پول برای هزینه مصرفش هم تمام شده است: بعد از راه افتادن دوباره، فقط وقتی روشن می‌شود که کیف پول شارژ شده باشد؛ دکمه افزایش موجودی در صفحه سرویس است. %need% کمترین شارژی است که برای روشن شدنش لازم است. %note% دلیلی است که مدیر فروشگاه هنگام توقف نوشته است؛ اگر ننوشته باشد خالی می‌ماند.', '⏸ این سرویس فعلا متوقف است. موجودی کیف پول هم برای هزینه مصرف تمام شده است؛ برای اینکه بعد از راه افتادن دوباره روشن شود، کیف پول را دست‌کم %need% شارژ کنید.%note%', self::vars('need', 'note')),
            BotText::ServiceUsageDetails->value => self::message('صفحه سرویس «پرداخت به ازای مصرف»', 'به جای «صفحه سرویس»، وقتی مشتری سرویس «پرداخت به ازای مصرف» را باز می‌کند؛ اطلاعات همان لحظه از پنل خوانده می‌شود. دکمه‌های افزایش موجودی و حذف سرویس زیر آن می‌آید؛ این سرویس تمدید، حجم، زمان و کاربر اضافه و انتقال ندارد.', '📊 وضعیت سرویس: %status%
👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%

💳 پرداخت به ازای مصرف
💰 قیمت هر گیگابایت: %unit_price%
📤 مصرف تا الان: %used%
🧾 هزینه تا الان: %spent%
👛 موجودی کیف پول: %balance%
👥 تعداد کاربر: %devices%

📶 آخرین اتصال: %last_online%
📡 وضعیت اتصال: %connection%', self::vars('status', 'client', 'plan', 'server', 'unit_price', 'used', 'spent', 'balance', 'devices', 'last_online', 'connection', unit_price: 'قیمت هر گیگابایت مصرف سرویس', used: 'حجمی که سرویس از ساخت تا الان مصرف کرده و حساب شده است', devices: 'تعداد کاربر هم‌زمان سرویس؛ «نامحدود» وقتی محدودیتی ندارد')),
            BotText::ServiceUsageOffHint->value => self::part('راهنمای سرویس خاموش به‌خاطر موجودی', 'زیر صفحه سرویس «پرداخت به ازای مصرف» که به‌خاطر تمام شدن موجودی کیف پول خاموش است؛ دکمه افزایش موجودی در صفحه سرویس است.', '🪫 موجودی کیف پول برای هزینه مصرف تمام شده و سرویس خاموش است؛ با شارژ دست‌کم %need% خودکار روشن می‌شود.', self::vars('need')),
            BotText::ServiceUsageRemoval->value => self::part('حذف خودکار سرویس خاموش‌شده', 'زیر صفحه سرویس «پرداخت به ازای مصرف» که به‌خاطر تمام شدن موجودی کیف پول خاموش است، وقتی «حذف سرویس خاموش‌شده» در تنظیمات «پرداخت به ازای مصرف» روشن است: سرویس در این زمان از سرور و فروشگاه حذف می‌شود، مگر اینکه پیش از آن کیف پول شارژ شود.', '🗑️ اگر کیف پول تا %date% شارژ نشود، این سرویس حذف می‌شود.', self::vars('date', date: 'زمان حذف خودکار سرویس')),
            BotText::ServiceStatusUsageOn->value => self::part('وضعیت: روشن', 'مقدار %status% در صفحه سرویس «پرداخت به ازای مصرف»، وقتی روشن است.', '✅ روشن'),
            BotText::ServiceStatusUsageOff->value => self::part('وضعیت: خاموش به‌خاطر موجودی', 'مقدار %status% در صفحه سرویس «پرداخت به ازای مصرف»، وقتی به‌خاطر تمام شدن موجودی کیف پول خاموش است؛ با شارژ کیف پول خودکار روشن می‌شود.', '🪫 خاموش به‌خاطر موجودی'),
            BotText::ServiceStatusUsagePaused->value => self::part('وضعیت: موقتا خاموش', 'مقدار %status% در صفحه سرویس «پرداخت به ازای مصرف»، وقتی خاموش است ولی موجودی کیف پول برای آن کافی است: کیف پول تازه شارژ شده، یا سرویس در ربات نماینده موقتا خاموش شده است؛ خودکار روشن می‌شود و کاری لازم نیست.', '⏳ موقتا خاموش؛ خودکار دوباره روشن می‌شود'),
            BotText::ServiceUsageTraffic->value => self::part('حجم سرویس «پرداخت به ازای مصرف»', 'مقدار %traffic% و %remaining% در متن‌های سرویس «پرداخت به ازای مصرف» (تحویل سرویس، لینک جدید و مانند آن): این سرویس سقف حجم ندارد و هزینه هر گیگابایت مصرفش از کیف پول برداشته می‌شود.', 'پرداخت به ازای مصرف'),
            BotText::ServiceUsageTerm->value => self::part('مدت سرویس «پرداخت به ازای مصرف»', 'مقدار %duration% و %expires% در متن‌های سرویس «پرداخت به ازای مصرف» (تحویل سرویس، لینک جدید و مانند آن): این سرویس تاریخ پایان ندارد.', 'تا وقتی کیف پول موجودی دارد'),
            BotText::ServiceDelete->value => self::button('دکمه حذف سرویس', 'در صفحه سرویس «پرداخت به ازای مصرف»؛ پیش از حذف، تایید مشتری را می‌پرسد. سرویس‌های دیگر را فقط پشتیبانی حذف می‌کند.', '🗑️ حذف سرویس'),
            BotText::ServiceDeleteConfirm->value => self::message('پرسش حذف سرویس', 'بعد از دکمه «حذف سرویس»، برای تایید مشتری؛ دکمه‌های تایید و انصراف زیر آن می‌آید.', '🗑️ سرویس <code>%client%</code> حذف شود؟

با حذف، سرویس از سرور پاک می‌شود و دیگر وصل نمی‌شود. پیش از حذف، مصرف آخر آن خوانده و هزینه‌اش از کیف پول برداشته می‌شود؛ چیزی به کیف پول برنمی‌گردد.

این کار برگشت ندارد.', self::vars('client'), ['client']),
            BotText::ServiceDeleteYes->value => self::button('دکمه تایید حذف سرویس', 'زیر پرسش حذف سرویس.', '🗑️ بله، حذف شود'),
            BotText::ServiceDeleteExpired->value => self::popup('تایید حذف سرویس گذشته', 'وقتی تایید حذف سرویس دوباره زده می‌شود، یا بعد از اینکه مشتری به بخش دیگری رفته است؛ سرویس حذف نمی‌شود.', 'این تایید دیگر معتبر نیست؛ برای حذف، از صفحه سرویس دوباره «حذف سرویس» را بزنید.'),
            BotText::ServiceDeleteDone->value => self::message('سرویس حذف شد', 'بعد از حذف سرویس «پرداخت به ازای مصرف» به دست خود مشتری، به جای پرسش حذف؛ دکمه بازگشت به لیست سرویس‌ها زیر آن می‌آید.', '✅ سرویس <code>%client%</code> حذف شد و دیگر در «سرویس‌های من» شما نیست.
💳 موجودی کیف پول: %balance%', self::vars('client', 'balance', balance: 'موجودی کیف پول بعد از برداشت هزینه مصرف آخر سرویس')),
            BotText::ServiceDeleteFailed->value => self::message('حذف سرویس ممکن نیست', 'وقتی سرویس «پرداخت به ازای مصرف» حذف نمی‌شود: پنل سرور جواب نداد (سرویس می‌ماند و هزینه مصرفش مثل قبل برداشته می‌شود)، سفارشی از آن هنوز تمام نشده، سرویس همین حالا در حال تغییر است، یا مشتری در مدت کوتاهی سرویس‌های زیادی را حذف کرده است؛ دکمه بازگشت به صفحه سرویس زیر آن می‌آید.', '⚠️ سرویس حذف نشد: %reason%', self::vars('reason', reason: 'چرا سرویس حذف نشد'), ['reason']),
            BotText::ServiceUnused->value => self::part('مصرف نشده', 'مقدار %used% وقتی سرویس هنوز مصرفی ندارد.', 'مصرف نشده'),
            BotText::ServiceNeverConnected->value => self::part('هنوز متصل نشده', 'مقدار %last_online% وقتی سرویس هنوز وصل نشده است.', 'هنوز متصل نشده'),
            BotText::ServiceOnline->value => self::part('آنلاین', 'مقدار %connection% وقتی سرویس همین حالا وصل است.', '🟢 آنلاین'),
            BotText::ServiceOffline->value => self::part('آفلاین', 'مقدار %connection% وقتی سرویس وصل نیست.', '⚪ آفلاین'),
            BotText::ServiceUnknown->value => self::part('نامشخص', 'به جای چیزی که معلوم نیست: آخرین اتصال، وضعیت اتصال یا قیمت هر گیگابایت در صفحه سرویس، و دلیل در پیام «پرداخت ناموفق».', 'نامشخص'),
            BotText::ServiceNotFound->value => self::message('سرویس پیدا نشد', 'وقتی سرویسی که مشتری باز می‌کند دیگر وجود ندارد یا دیگر مال او نیست (به مشتری دیگری منتقل شده است).', 'این سرویس پیدا نشد.'),
            BotText::ServiceInactive->value => self::popup('سرویس فعال نیست', 'وقتی کاری روی سرویسی خواسته می‌شود که فعال نیست.', 'این سرویس فعال نیست.'),
            BotText::ServiceRefreshed->value => self::popup('اطلاعات به‌روز شد', 'اعلان کوتاه بعد از «به‌روزرسانی اطلاعات».', '✅ اطلاعات به‌روز شد'),
            BotText::ServiceRefreshFailed->value => self::popup('اطلاعات به‌روز نشد', 'اعلان وقتی «به‌روزرسانی اطلاعات» به پنل نمی‌رسد؛ صفحه همان‌طور می‌ماند.', '⚠️ ارتباط با سرور برقرار نشد و اطلاعات به‌روز نشد؛ کمی بعد دوباره امتحان کنید.'),
            BotText::ServiceRefresh->value => self::button('دکمه به‌روزرسانی اطلاعات', 'در صفحه سرویس.', '🔄 به‌روزرسانی اطلاعات'),
            BotText::ServiceLink->value => self::button('دکمه لینک اشتراک', 'در صفحه سرویس، و زیر پیام «لینک جدید ارسال نشد»، وقتی «تحویل سرویس» سرور لینک اشتراک دارد و سرویس لینک دارد.', '🔗 لینک اشتراک'),
            BotText::ServiceConfigsButton->value => self::button('دکمه کانفیگ‌ها', 'در صفحه سرویس، و زیر پیام «لینک جدید ارسال نشد»، وقتی «تحویل سرویس» سرور «کانفیگ» یا «لینک اشتراک و کانفیگ» است، یا لینک اشتراک تحویل می‌دهد و «کانفیگ‌های داخل لینک» آن روشن است (فقط برای پنلی که کانفیگ‌ها را می‌دهد و سرویسی که فعال است)؛ لیست کانفیگ‌های سرویس را نشان می‌دهد؛ برای سرویسی که تنها کانفیگش فایل است، همان فایل را می‌فرستد.', '📄 کانفیگ‌ها'),
            BotText::ServiceRenew->value => self::button('دکمه تمدید سرویس', 'در صفحه سرویس، جز اکانت تست؛ صفحه پرداخت تمدید همان سرویس را باز می‌کند، یا برای سرویسی که پلن ندارد اول انتخاب پلن تمدید را.', '♻️ تمدید سرویس'),
            BotText::ServiceTransfer->value => self::button('دکمه انتقال سرویس به مشتری دیگر', 'در صفحه سرویس، وقتی «انتقال سرویس» در تنظیمات ربات روشن است، جز اکانت تست؛ شناسه عددی تلگرام گیرنده را می‌پرسد.', '🔁 انتقال سرویس'),
            BotText::TransferAsk->value => self::message('پرسیدن گیرنده انتقال', 'بعد از دکمه «انتقال سرویس»؛ ربات منتظر شناسه عددی تلگرام گیرنده می‌ماند و دکمه بازگشت به صفحه سرویس زیر آن می‌آید.', '🔁 انتقال سرویس <code>%client%</code> به مشتری دیگر

شناسه عددی تلگرام گیرنده را بفرستید؛ او باید دست‌کم یک بار این ربات را استارت کرده باشد.

💡 گیرنده می‌تواند شناسه عددی‌اش را از ربات‌هایی مثل ' . self::LRM . '@userinfobot بگیرد.', self::vars('client')),
            BotText::TransferRecipientRefused->value => self::message('گیرنده پذیرفته نشد', 'وقتی شناسه‌ای که مشتری فرستاده درست نیست یا سرویس به آن منتقل نمی‌شود (مشتری این فروشگاه نیست، خود صاحب سرویس است یا مسدود است)؛ ربات منتظر شناسه دیگری می‌ماند.', '⚠️ %reason%

شناسه عددی دیگری بفرستید، یا به صفحه سرویس برگردید.', self::vars('reason', reason: 'چرا سرویس به این شناسه منتقل نمی‌شود'), ['reason']),
            BotText::TransferRefused->value => self::message('انتقال ممکن نیست', 'وقتی این سرویس الان منتقل نمی‌شود: انتقال در تنظیمات خاموش است، سفارشی از آن هنوز باز است، اکانت تست است یا کلاینتش روی سرور نیست، یا مشتری در مدت کوتاهی زیاد تلاش کرده است.', '⚠️ این سرویس را الان نمی‌شود منتقل کرد: %reason%', self::vars('reason', reason: 'چرا سرویس منتقل نمی‌شود'), ['reason']),
            BotText::TransferConfirm->value => self::message('پرسش انتقال سرویس', 'وقتی گیرنده پیدا شد، برای تایید مشتری؛ دکمه‌های تایید و انصراف زیر آن می‌آید. اگر مشتری شناسه دیگری بفرستد، همین پرسش برای آن می‌آید.', '🔁 سرویس <code>%client%</code> به این مشتری منتقل شود؟

👤 %name%

با انتقال، سرویس از «سرویس‌های من» شما برداشته می‌شود و به حساب او می‌رود؛ این کار برگشت ندارد.', self::vars('client', 'name', name: 'نام گیرنده در تلگرام، با نام کاربری‌اش اگر دارد'), ['name']),
            BotText::TransferYes->value => self::button('دکمه تایید انتقال', 'زیر پرسش انتقال سرویس.', '✅ تایید انتقال'),
            BotText::TransferExpired->value => self::popup('تایید انتقال گذشته', 'وقتی تایید انتقال دوباره زده می‌شود، یا بعد از اینکه مشتری به بخش دیگری رفته است؛ سرویس منتقل نمی‌شود.', 'این تایید دیگر معتبر نیست؛ برای انتقال، از صفحه سرویس دوباره «انتقال سرویس» را بزنید.'),
            BotText::TransferDone->value => self::message('سرویس منتقل شد', 'بعد از انتقال سرویس، به جای پرسش انتقال؛ دکمه بازگشت به لیست سرویس‌ها زیر آن می‌آید.', '✅ سرویس <code>%client%</code> به %name% منتقل شد و دیگر در «سرویس‌های من» شما نیست.', self::vars('client', 'name', name: 'نام گیرنده در تلگرام، با نام کاربری‌اش اگر دارد')),
            BotText::ServiceReceived->value => self::message('سرویس منتقل‌شده به مشتری', 'وقتی سرویسی به حساب مشتری منتقل می‌شود، از طرف صاحب قبلی‌اش یا پشتیبانی؛ دکمه «مشاهده سرویس» زیر آن می‌آید.', '🎁 سرویس <code>%client%</code> به حساب شما منتقل شد و از این به بعد در «سرویس‌های من» شماست.

🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%

💡 لینک اتصال در صفحه سرویس است.%link_change%', self::vars(...self::SERVICE) + self::vars('link_change')),
            BotText::ServiceReceivedLinkChange->value => self::part('راهنمای تغییر لینک سرویس منتقل‌شده', 'مقدار %link_change% در پیام «سرویس منتقل‌شده به مشتری»، وقتی سرور سرویس امکان تغییر لینک دارد و سرویس همراه سرورش متوقف نشده است: صاحب قبلی هنوز لینک سرویس را دارد.', '
🔐 صاحب قبلی این سرویس هنوز لینک آن را دارد؛ برای قطع دستگاه‌های او، در صفحه سرویس «تغییر لینک» را بزنید.'),
            BotText::ServiceReport->value => self::button('دکمه گزارش اختلال', 'در صفحه سرویس؛ تیکت پشتیبانی درباره همان سرویس باز می‌کند.', '⚠️ ارسال گزارش اختلال'),
            BotText::ServiceTutorial->value => self::button('دکمه آموزش اتصال', 'در صفحه سرویس، وقتی منوی اصلی (در «کیبوردها») دکمه «آموزش» دارد و در «آموزش‌ها» دستگاهی روشن با دست‌کم یک آموزش روشن هست؛ صفحه «آموزش» منوی اصلی را در پیامی جدا می‌فرستد و صفحه سرویس سر جایش می‌ماند.', '📚 آموزش اتصال'),
            BotText::ServiceRotate->value => self::button('دکمه تغییر لینک', 'در صفحه سرویس، وقتی سرور امکان تغییر لینک دارد.', '⚙️ تغییر لینک'),
            BotText::ServiceBack->value => self::button('دکمه بازگشت به لیست سرویس‌ها', 'پایین صفحه سرویس، و زیر پیام‌های «سرویس پیدا نشد»، «سرویس منتقل شد» و «سرویس حذف شد».', '⬅️ بازگشت به لیست سرویس‌ها'),
            BotText::LinkRequested->value => self::caption('لینک اشتراک', 'بعد از دکمه «لینک اشتراک»؛ همراه عکس کد QR، وقتی ساخت آن روشن است.', '🔗 لینک اشتراک سرویس

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%

<code>%subscription%</code>

💡 برای کپی، روی لینک بزنید.', self::vars(...self::SERVICE), ['subscription']),
            BotText::ConfigsRequested->value => self::message('کانفیگ‌ها', 'بعد از دکمه «کانفیگ‌ها»، به جای صفحه سرویس، وقتی همه کانفیگ‌ها در یک پیام جا می‌شوند: کانفیگ‌هایی که سرور تحویل می‌دهد، همان‌طور که آخرین بار از پنل خوانده شد (اگر هنوز خوانده نشده باشد، همان لحظه)، یا کانفیگ‌های داخل لینک اشتراک، که همان لحظه از پنل خوانده می‌شود؛ زیر آن برای هر کانفیگ یک دکمه، دکمه کد QR کانفیگ‌ها (وقتی ساخت کد QR روشن است و بیش از یک کانفیگ هست) و بازگشت می‌آید. اگر جا نشوند، «لیست کانفیگ‌ها» به جای آن می‌آید و این متن بعد از دکمه «همه لینک‌ها»، که اگر کانفیگ‌ها در یک پیام جا نشوند بقیه را در پیام‌های بعدی می‌فرستد. کانفیگی که فایل است فقط با نامش در متن می‌آید و دکمه آن فایل را می‌فرستد («همه لینک‌ها» فایل‌ها را هم می‌فرستد)؛ سرویسی که تنها کانفیگش فایل است، به جای این متن، مستقیم با متن «کانفیگ» باز می‌شود.', '📄 کانفیگ‌های سرویس

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%

%configs%

' . self::CONFIGS_HINT, self::vars(...self::CONFIGS_SERVICE), ['configs']),
            BotText::ConfigsQrButton->value => self::button('دکمه کد QR کانفیگ‌ها', 'زیر هر پیام کانفیگ‌ها، وقتی ساخت کد QR روشن است (زیر لیست کانفیگ‌ها و «همه لینک‌ها» وقتی بیش از یک کانفیگ هست)؛ برای هر کانفیگ (تا ۱۰ کانفیگ) یک عکس کد QR می‌فرستد که نام کانفیگ زیر آن است، همه با هم در یک آلبوم؛ کد کانفیگی که فایل است، متن فایل است. زیر پیام تحویلی که فقط فایل دارد نمی‌آید: کد هر فایل پشت خودش فرستاده می‌شود. کانفیگی که برای کد QR بیش از حد بلند است فرستاده نمی‌شود.', '🔳 کد QR کانفیگ‌ها'),
            BotText::ConfigsUnavailable->value => self::message('کانفیگ‌ها در دسترس نیست', 'وقتی کانفیگ‌های سرویس باید فرستاده شوند ولی از پنل خوانده نشدند: بعد از دکمه «کانفیگ‌ها»، «کد QR کانفیگ‌ها» یا یک کانفیگ؛ و در پیامی که کانفیگ‌ها را تحویل می‌دهد (مثلا بعد از خرید یا تغییر لینک)، به جای کانفیگ‌ها، وقتی کانفیگ‌های سرویس خوانده نشد. اگر فایل کانفیگی به دست مشتری نرسد هم، بعد از فرستادن بقیه یک بار می‌آید؛ اگر آن موقع تلگرام قطع باشد، بعد از وصل شدن دوباره‌اش.', 'کانفیگ‌های این سرویس الان در دسترس نیست؛ کمی بعد دوباره از صفحه سرویس بگیرید.'),
            BotText::ConfigsNotHandedOver->value => self::popup('کانفیگ‌ها جدا داده نمی‌شوند', 'اعلان وقتی مشتری «کد QR کانفیگ‌ها» را زیر پیام قدیمی‌ای می‌زند و کانفیگ‌های سرویس دیگر داده نمی‌شوند: سرور دیگر کانفیگ تحویل نمی‌دهد و «کانفیگ‌های داخل لینک» آن خاموش است، یا کانفیگ‌ها داخل لینک سرویسی بود که دیگر فعال نیست.', 'کانفیگ‌های این سرویس دیگر جدا داده نمی‌شوند؛ لینک اشتراک آن را از صفحه سرویس بگیرید.'),
            BotText::ConfigsList->value => self::message('لیست کانفیگ‌ها', 'بعد از دکمه «کانفیگ‌ها»، به جای صفحه سرویسی که سرورش کانفیگ تحویل می‌دهد، وقتی کانفیگ‌ها در یک پیام جا نمی‌شوند (وقتی جا می‌شوند، متن «کانفیگ‌ها» می‌آید)؛ زیر آن برای هر کانفیگ یک دکمه، دکمه «همه لینک‌ها»، دکمه کد QR کانفیگ‌ها (وقتی ساخت کد QR روشن است) و بازگشت می‌آید.', '📄 کانفیگ‌های سرویس

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%

این سرویس %count% کانفیگ دارد؛ برای دیدن لینک و کد QR هر کانفیگ، روی آن بزنید.', self::vars(...self::CONFIGS_LIST)),
            BotText::LinkConfigsList->value => self::message('لیست کانفیگ‌های داخل لینک', 'همان «لیست کانفیگ‌ها» برای سرویسی که سرورش لینک اشتراک تحویل می‌دهد و «کانفیگ‌های داخل لینک» آن روشن است: کانفیگ‌های داخل لینک اشتراک، که همان لحظه از پنل خوانده می‌شود.', '📄 کانفیگ‌های داخل لینک اشتراک

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%

لینک اشتراک این سرویس %count% کانفیگ دارد؛ برای دیدن لینک و کد QR هر کانفیگ، روی آن بزنید.', self::vars(...self::CONFIGS_LIST)),
            BotText::ConfigButton->value => self::button('دکمه کانفیگ', 'زیر کانفیگ‌ها و لیست کانفیگ‌ها، برای هر کانفیگ یک دکمه (تا ۳۰ کانفیگ)؛ لینک و کد QR همان کانفیگ را نشان می‌دهد؛ برای کانفیگی که فایل است، متن و کد QR آن را نشان می‌دهد و خود فایل را می‌فرستد.', '🔹 %config_name%', self::vars('config_name'), ['config_name']),
            BotText::ConfigUnnamed->value => self::part('کانفیگ بی‌نام', 'مقدار %config_name% برای کانفیگی که در خود کانفیگ نامی ندارد: روی دکمه آن و در صفحه آن.', 'کانفیگ %place%', self::vars('place'), ['place']),
            BotText::ConfigsLinksButton->value => self::button('دکمه همه لینک‌ها', 'زیر لیست کانفیگ‌ها؛ همه کانفیگ‌ها را با متن «کانفیگ‌ها» نشان می‌دهد و اگر در یک پیام جا نشوند، بقیه را در پیام‌های بعدی می‌فرستد. کانفیگ‌هایی که فایل‌اند پشت آن، هر کدام یک فایل، فرستاده می‌شوند.', '📋 همه لینک‌ها'),
            BotText::ConfigShown->value => self::caption('کانفیگ', 'بعد از دکمه یک کانفیگ، به جای کانفیگ‌ها: همراه عکس کد QR همان کانفیگ، وقتی ساخت کد QR روشن است و کانفیگ برای کد QR بیش از حد بلند نیست؛ وگرنه، یا اگر متن برای زیر عکس بلند باشد، تنها؛ و اگر برای یک پیام هم بلند باشد، به جای آن فقط نام و لینک کانفیگ. دکمه‌های کانفیگ بعدی و قبلی، «همه کانفیگ‌ها» و بازگشت به صفحه سرویس زیر آن می‌آید. برای کانفیگی که فایل است، متن فایل به جای لینک می‌آید و خود فایل پشت آن فرستاده می‌شود.', '🔹 %config_name% (%place% از %count%)

<code>%config%</code>

💡 برای کپی، روی کانفیگ بزنید.', self::vars('config_name', 'place', 'count', 'config'), ['config']),
            BotText::ConfigQrButton->value => self::button('دکمه کد QR کانفیگ', 'زیر کانفیگی که متنش برای زیر عکس بلند است، وقتی ساخت کد QR روشن است؛ عکس کد QR همان کانفیگ را جدا می‌فرستد. زیر کانفیگی که فایل است نمی‌آید: کد آن پشت فایل فرستاده می‌شود.', '🖼️ کد QR'),
            BotText::ConfigsBackButton->value => self::button('دکمه همه کانفیگ‌ها', 'زیر هر کانفیگ؛ به کانفیگ‌ها (یا لیست کانفیگ‌ها) برمی‌گردد.', '📄 همه کانفیگ‌ها'),
            BotText::ConfigChanged->value => self::popup('کانفیگ‌ها تغییر کرده است', 'اعلان وقتی مشتری دکمه کانفیگی را زیر پیام قدیمی‌ای می‌زند و کانفیگ‌های سرویس از آن موقع تغییر کرده است؛ کانفیگ‌ها به جای آن دوباره می‌آید.', 'کانفیگ‌های این سرویس تغییر کرده است؛ لیست تازه را ببینید.'),
        ];
    }

    /** @return array<string, Draft> */
    private static function rotation(): array
    {
        return [
            BotText::ServiceRotateConfirm->value => self::message('پرسش تغییر لینک', 'پیش از تغییر لینک، برای تایید مشتری؛ دکمه‌های تایید و انصراف زیر آن می‌آید.', '⚠️ با این کار، لینک، کانفیگ‌ها یا رمز فعلی از کار می‌افتد و هر دستگاهی که با آن وصل است قطع می‌شود؛ بعد باید اطلاعات جدید را در دستگاه‌هایتان وارد کنید.

لینک، کانفیگ‌ها یا رمز سرویس «%client%» تغییر کند؟', self::vars('client')),
            BotText::ServiceRotateYes->value => self::button('دکمه تایید تغییر لینک', 'زیر پرسش تغییر لینک.', '✅ بله، تغییر بده'),
            BotText::ServiceRotateExpired->value => self::popup('تایید تغییر لینک گذشته', 'وقتی تایید تغییر لینک دوباره زده می‌شود، یا بعد از اینکه مشتری به بخش دیگری رفته است؛ لینک تغییر نمی‌کند.', 'این تایید دیگر معتبر نیست؛ برای تغییر لینک، از صفحه سرویس دوباره «تغییر لینک» را بزنید.'),
            BotText::ServiceRotated->value => self::popup('لینک تغییر کرد', 'اعلان کوتاه بعد از تغییر لینک.', '✅ لینک، کانفیگ‌ها یا رمز سرویس تغییر کرد'),
            BotText::ServiceRotateFailed->value => self::message('تغییر لینک ناموفق', 'وقتی پنل لینک را تغییر نمی‌دهد.', '❌ تغییر لینک انجام نشد؛ کمی بعد دوباره امتحان کنید یا به پشتیبانی پیام بدهید.'),
            BotText::ServiceRotateUnsure->value => self::message('تغییر لینک نامشخص', 'وقتی پنل جواب نمی‌دهد و معلوم نیست لینک را تغییر داده باشد؛ دکمه بازگشت به سرویس زیر آن می‌آید.', '⚠️ سرور جواب نداد و شاید لینک، کانفیگ‌ها یا رمز سرویس تغییر کرده باشد. چند دقیقه دیگر صفحه سرویس را باز کنید؛ اطلاعات درست آنجا نشان داده می‌شود. اگر باز هم وصل نشدید، به پشتیبانی پیام بدهید.'),
            BotText::ServiceRotatedUnsent->value => self::message('لینک جدید ارسال نشد', 'وقتی لینک تغییر کرد ولی پیام لینک جدید ارسال نشد؛ دکمه «لینک اشتراک» (و «کانفیگ‌ها»، برای سروری که کانفیگ تحویل می‌دهد، یا «مشاهده سرویس»، برای سروری که نام کاربری و رمز تحویل می‌دهد) زیر آن می‌آید.', '⚠️ لینک، کانفیگ‌ها یا رمز سرویس تغییر کرد ولی فرستاده نشد؛ آن را با دکمه زیر بگیرید.'),
            BotText::LinkRotated->value => self::caption('لینک جدید', 'بعد از تغییر لینک، وقتی «تحویل سرویس» سرور لینک اشتراک دارد؛ همراه عکس کد QR، وقتی ساخت آن روشن است. برای «لینک اشتراک و کانفیگ»، «کانفیگ‌ها بعد از لینک» پشت آن می‌آید و برای «لینک اشتراک و نام کاربری و رمز»، «نام کاربری و رمز بعد از لینک».', '🔄 لینک سرویس شما تغییر کرد

لینک قبلی دیگر کار نمی‌کند؛ لینک جدید را در همه دستگاه‌هایتان جایگزین کنید.

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
🗜️ حجم سرویس: %traffic%

🔗 لینک اتصال:

<code>%subscription%</code>', self::vars(...self::SERVICE), ['subscription']),
            BotText::ConfigsRotated->value => self::message('کانفیگ‌های جدید', 'بعد از تغییر لینک، به جای «لینک جدید» وقتی «تحویل سرویس» سرور «کانفیگ» است؛ دکمه کد QR کانفیگ‌ها زیر آن، وقتی ساخت کد QR روشن است. اگر کانفیگ‌های تازه از پنل خوانده نشد، «کانفیگ‌ها در دسترس نیست» در همین متن به جای کانفیگ‌ها می‌آید. کانفیگی که فایل است فقط با نامش در متن می‌آید؛ خود فایل، و کد QR آن وقتی ساخت کد QR روشن است و متن فایل برای اسکن بیش از حد بلند نیست، پشت پیام فرستاده می‌شود.', '🔄 کانفیگ‌های سرویس شما تغییر کرد

کانفیگ‌های قبلی دیگر کار نمی‌کنند؛ کانفیگ‌های جدید را در همه دستگاه‌هایتان جایگزین کنید.

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
🗜️ حجم سرویس: %traffic%

📄 کانفیگ‌های اتصال:

%configs%', self::vars(...self::CONFIGS_SERVICE), ['configs']),
            BotText::CredentialsRotated->value => self::message('نام کاربری و رمز جدید', 'بعد از تغییر لینک، به جای «لینک جدید» وقتی «تحویل سرویس» سرور «نام کاربری و رمز» است. اگر نام کاربری و رمز تازه از پنل خوانده نشد، «نام کاربری و رمز در دسترس نیست» در همین متن به جای آن‌ها می‌آید.', '🔄 اطلاعات ورود سرویس شما تغییر کرد

رمز قبلی دیگر کار نمی‌کند؛ اطلاعات جدید را در همه دستگاه‌هایتان وارد کنید.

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
            BotText::ServiceDisabledBySupport->value => self::message('غیرفعال شدن سرویس', 'وقتی پشتیبانی سرویس را غیرفعال می‌کند.', '⛔️ پشتیبانی سرویس <code>%client%</code> را غیرفعال کرد.%note%

برای پیگیری به پشتیبانی پیام بدهید.', self::vars('client', 'note')),
            BotText::ServiceEnabledBySupport->value => self::message('فعال شدن دوباره سرویس', 'وقتی پشتیبانی سرویس را دوباره فعال می‌کند.', '✅ سرویس <code>%client%</code> دوباره فعال شد.', self::vars('client')),
            BotText::ServiceEnabledStillOff->value => self::message('فعال شدن دوباره سرویس خاموش به‌خاطر موجودی', 'وقتی پشتیبانی سرویس «پرداخت به ازای مصرف» را دوباره فعال می‌کند ولی موجودی کیف پول برای هزینه مصرف کافی نیست و سرویس تا شارژ کیف پول خاموش می‌ماند؛ دکمه افزایش موجودی زیر آن می‌آید، وقتی ربات شارژ کیف پول را می‌پذیرد.', '✅ پشتیبانی سرویس <code>%client%</code> را دوباره فعال کرد، ولی موجودی کیف پول برای هزینه مصرف کافی نیست و سرویس تا شارژ کیف پول خاموش می‌ماند.

💳 موجودی کیف پول: %balance%

با شارژ دست‌کم %need% خودکار دوباره روشن می‌شود.', self::vars('client', 'balance', 'need')),
            BotText::ServiceFrozen->value => self::message('توقف سرویس', 'وقتی مدیر فروشگاه سرویس‌های یک سرور را متوقف می‌کند («توقف سرویس‌ها» در صفحه سرور) و «خبر به مشتری‌ها» روشن است؛ برای هر سرویس یک پیام. %note% دلیلی است که هنگام توقف نوشته است.', '⏸ سرویس <code>%client%</code> فعلا متوقف شد.%note%

⏳ تا دوباره راه بیفتد، زمان و حجمی از آن کم نمی‌شود؛ بعد از آن خودکار فعال می‌شود و لازم نیست کاری بکنید.', self::vars('client', 'note')),
            BotText::ServiceUnfrozen->value => self::message('راه افتادن دوباره سرویس', 'وقتی سرویسی که همراه سرورش متوقف شده بود دوباره راه می‌افتد، برای مشتری‌ای که خبر توقف آن را گرفته است.', '▶️ سرویس <code>%client%</code> دوباره راه افتاد.

📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%', self::vars(...self::SERVICE)),
            BotText::ServiceMoved->value => self::caption('انتقال سرویس', 'وقتی پشتیبانی سرویس را به سرور دیگری منتقل می‌کند و «تحویل سرویس» سرور جدید لینک اشتراک دارد؛ همراه عکس کد QR لینک جدید، وقتی ساخت آن روشن است. برای «لینک اشتراک و کانفیگ»، «کانفیگ‌ها بعد از لینک» پشت آن می‌آید و برای «لینک اشتراک و نام کاربری و رمز»، «نام کاربری و رمز بعد از لینک».', '🔄 سرویس شما به سرور دیگری منتقل شد

لینک جدید را در همه دستگاه‌هایتان جایگزین کنید؛ زمان و حجم باقی‌مانده همان است.

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %traffic%

🔗 لینک اتصال:

<code>%subscription%</code>', self::vars(...self::SERVICE, server: 'نام سرور جدید', traffic: 'حجم سرویس روی سرور جدید (همان باقی‌مانده)'), ['subscription']),
            BotText::ServiceMovedConfigs->value => self::message('انتقال سرویس با کانفیگ', 'وقتی پشتیبانی سرویس را به سرور دیگری منتقل می‌کند و «تحویل سرویس» سرور جدید «کانفیگ» است، به جای «انتقال سرویس»؛ دکمه کد QR کانفیگ‌ها زیر آن، وقتی ساخت کد QR روشن است. کانفیگی که فایل است فقط با نامش در متن می‌آید؛ خود فایل، و کد QR آن وقتی ساخت کد QR روشن است و متن فایل برای اسکن بیش از حد بلند نیست، پشت پیام فرستاده می‌شود.', '🔄 سرویس شما به سرور دیگری منتقل شد

کانفیگ‌های جدید را در همه دستگاه‌هایتان جایگزین کنید؛ زمان و حجم باقی‌مانده همان است.

👤 نام کاربری سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %traffic%

📄 کانفیگ‌های اتصال:

%configs%', self::vars(...self::CONFIGS_SERVICE, server: 'نام سرور جدید', traffic: 'حجم سرویس روی سرور جدید (همان باقی‌مانده)'), ['configs']),
            BotText::ServiceMovedCredentials->value => self::message('انتقال سرویس با نام کاربری و رمز', 'وقتی پشتیبانی سرویس را به سرور دیگری منتقل می‌کند و «تحویل سرویس» سرور جدید «نام کاربری و رمز» است، به جای «انتقال سرویس». اگر نام کاربری و رمز از پنل جدید خوانده نشد، «نام کاربری و رمز در دسترس نیست» به جای آن‌ها می‌آید.', '🔄 سرویس شما به سرور دیگری منتقل شد

اطلاعات ورود جدید را در همه دستگاه‌هایتان وارد کنید؛ زمان و حجم باقی‌مانده همان است.

🔖 سرویس: <code>%client%</code>
🌿 نام سرویس: %plan%
' . self::RLM . '🇺🇳 لوکیشن: %server%
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %traffic%

🔐 اطلاعات ورود:

%credentials%', self::vars(...self::CREDENTIALS_SERVICE, server: 'نام سرور جدید', traffic: 'حجم سرویس روی سرور جدید (همان باقی‌مانده)'), ['credentials']),
            BotText::ServiceDeletedBySupport->value => self::message('حذف سرویس', 'وقتی پشتیبانی سرویسی را که هنوز فعال بود حذف می‌کند، یا هر سرویسی را که با حذفش مبلغی به کیف پول مشتری برمی‌گردد (آن مبلغ با «بازگشت وجه حذف سرویس» بعد از توضیح پشتیبانی می‌آید).', '🗑️ پشتیبانی سرویس <code>%client%</code> را حذف کرد.%note%

برای پیگیری به پشتیبانی پیام بدهید.', self::vars('client', 'note')),
            BotText::ServiceDeletedRefund->value => self::part('بازگشت وجه حذف سرویس', 'در پیام «حذف سرویس»، بعد از توضیح پشتیبانی (همان جای %note%؛ اگر متن «حذف سرویس» %note% نداشته باشد، در پاراگرافی جدا در پایان آن)، وقتی پشتیبانی هنگام حذف بخشی از مبلغی را که برای دوره فعلی سرویس پرداخت شده بود به کیف پول مشتری برگرداند (تنظیمات ربات › کیف پول › بازگشت وجه)؛ وگرنه نمی‌آید.', '
💰 %amount% بابت باقی‌مانده سرویس به کیف پول شما برگشت.', self::vars('amount', amount: 'مبلغی که به کیف پول برگشت'), ['amount']),
            BotText::ServiceTransferredBySupport->value => self::message('انتقال سرویس به مشتری دیگر', 'وقتی پشتیبانی سرویس مشتری را به حساب مشتری دیگری منتقل می‌کند؛ گیرنده پیام «سرویس منتقل‌شده به مشتری» را می‌گیرد.', '🔁 پشتیبانی سرویس <code>%client%</code> را به حساب دیگری منتقل کرد و این سرویس دیگر در «سرویس‌های من» شما نیست.%cancelled%

برای پیگیری به پشتیبانی پیام بدهید.', self::vars('client', 'cancelled')),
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
            BotText::RenewPickPlan->value => self::message('انتخاب پلن تمدید', 'به جای صفحه پرداخت تمدید، برای سرویسی که پلن ندارد (سرویسی که مشتری با لینکش اضافه کرده یا با سرویس دلخواه ساخته) یا پلنش دیگر تمدید نمی‌شود — و بعد از دکمه «تمدید با پلن دیگر»؛ زیر آن یک دکمه برای هر پلن در حال فروش روی سرور همان سرویس می‌آید (برای سرویسی که پلن دارد، پلن‌هایی که روی همان اینباندهای آن فروخته می‌شوند، و پلن فعلی‌اش اول) — یا، وقتی این پلن‌ها در بیش از یک دسته‌اند، یک دکمه برای هر دسته، مثل «خرید اشتراک» —، و وقتی سرویس دلخواه روشن است دکمه تمدید با سرویس دلخواه برای سرویسی که پلن ندارد — تنها، وقتی پلنی آنجا فروخته نمی‌شود. پلنی که انتخاب شود، بعد از تمدید پلن همان سرویس می‌شود.', '♻️ تمدید سرویس <code>%client%</code>

برای تمدید، یکی از گزینه‌های زیر را انتخاب کنید:', self::vars('client')),
            BotText::RenewCategoryPlans->value => self::message('انتخاب پلن تمدید در دسته', 'بعد از انتخاب دسته در «انتخاب پلن تمدید»، وقتی پلن‌هایی که سرویس می‌تواند رویشان تمدید شود در بیش از یک دسته‌اند؛ یک دکمه برای هر پلن آن دسته زیر آن می‌آید.', '♻️ تمدید سرویس <code>%client%</code>

<b>%category%</b>
یک پلن انتخاب کنید:', self::vars('client', 'category')),
            BotText::RenewNoPlans->value => self::popup('پلنی برای تمدید نیست', 'اعلان وقتی مشتری سرویسی را تمدید می‌کند که پلن ندارد، هیچ پلنی روی سرور آن فروخته نمی‌شود و سرویس دلخواه هم در دسترس نیست — و همین به‌صورت پیام، وقتی مدت تمدید با سرویس دلخواه را نوشته است.', 'فعلا پلنی برای تمدید این سرویس نداریم؛ به پشتیبانی پیام بدهید.'),
            BotText::RenewCheckout->value => self::message('صفحه پرداخت تمدید', 'بعد از دکمه «تمدید سرویس» صفحه سرویس، انتخاب سرویس در «تمدید سرویس» منوی اصلی، انتخاب پلن تمدید، یا انتخاب مدت در تمدید با سرویس دلخواه؛ دکمه روش‌های پرداخت زیر آن می‌آید، و وقتی بیش از یک روش تمدید روشن است دکمه روش‌های تمدید بالای آن‌ها (تاریخ اتمام و حجم بعد از تمدید با روش انتخاب‌شده حساب می‌شود)، و روی پلن فعلی سرویس، وقتی پلن دیگری هم ممکن است، دکمه «تمدید با پلن دیگر». تمدید روی پلن دیگر متن «تغییر پلن در تمدید» را زیر آن دارد، و تمدیدی که جای تمدید قبلی را می‌گیرد متن «هشدار جایگزینی تمدید قبلی» را — هر چه این متن باشد. سفارش وقتی ثبت می‌شود که مشتری روش پرداخت را انتخاب کند.', '🧾 <b>تمدید سرویس</b>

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
            BotText::RenewEarlyGifts->value => self::part('هدیه تمدید زودهنگام', 'زیر صفحه سرویس و زیر «یادآوری پایان سرویس»، وقتی فروشگاه برای تمدید زودهنگام هدیه گذاشته است و مشتری هنوز به آن می‌رسد: تا چه زمانی باید تمدید کند و چه می‌گیرد.', '⏰ اگر تا %date% تمدید کنید، این هدیه را هم می‌گیرید:
%gifts%', self::vars('date', 'gifts', date: 'آخرین زمانی که تمدید این سرویس هنوز زودهنگام حساب می‌شود')),
            BotText::RenewalReplaces->value => self::message('هشدار جایگزینی تمدید قبلی', 'زیر صفحه پرداخت تمدید — هر چه متن «صفحه پرداخت تمدید» باشد —، وقتی سرویس تمدیدی دارد که پرداخت و انجام شده ولی دوره‌اش هنوز شروع نشده است: با این تمدید، آن تمدید حذف می‌شود و مبلغش برنمی‌گردد؛ تاریخ اتمام و حجم صفحه پرداخت بدون آن حساب شده است. این متن خالی نمی‌شود، تا مشتری همیشه پیش از پرداخت باخبر باشد. اگر پیش از پرداخت این وضعیت عوض شود، پرداختی انجام نمی‌شود: اعلان «وضعیت تمدید عوض شد» می‌آید و صفحه پرداخت دوباره حساب می‌شود.', '⚠️ <b>این تمدید جایگزین تمدید قبلی می‌شود</b>
سرویس از قبل تمدید شده و دوره تمدیدشده هنوز شروع نشده است: %plans% (%replaced%). با پرداخت این تمدید، تمدید قبلی حذف می‌شود و مبلغ آن برنمی‌گردد؛ تاریخ اتمام و حجم بالا بدون آن حساب شده است.', self::vars(
                'count',
                'plans',
                'replaced',
                count: 'تعداد تمدیدهایی که جایگزین می‌شوند',
                plans: 'نام پلن تمدیدهایی که جایگزین می‌شوند؛ برای تمدید با سرویس دلخواه، حجم و مدت آن',
                replaced: 'زمان و حجمی که آن تمدیدها به سرویس می‌دادند',
            )),
            BotText::RenewalChanged->value => self::popup('وضعیت تمدید عوض شد', 'اعلان وقتی مشتری دکمه پرداخت صفحه پرداخت تمدید را می‌زند و از وقتی آن صفحه نشان داده شد، تمدیدی که جایگزین می‌شود عوض شده است: تمدید دیگری برای سرویس انجام شده، یا دوره تمدید قبلی شروع شده است. چیزی پرداخت نمی‌شود و صفحه پرداخت تازه به جای آن می‌آید.', 'وضعیت تمدید این سرویس عوض شده است؛ پیش‌فاکتور تازه را ببینید.'),
            BotText::RenewOtherPlan->value => self::button('دکمه تمدید با پلن دیگر', 'زیر صفحه پرداخت تمدید روی پلن فعلی سرویس، وقتی «تغییر پلن در تمدید» روشن است (تنظیمات ربات › تمدید سرویس) و پلن دیگری روی سرور سرویس، روی همان اینباندهای آن، فروخته می‌شود؛ پلن‌ها را برای انتخاب نشان می‌دهد («انتخاب پلن تمدید»).', '🔁 تمدید با پلن دیگر'),
            BotText::RenewCurrentPlan->value => self::button('دکمه پلن فعلی در انتخاب پلن تمدید', 'به جای «دکمه پلن»، برای پلن فعلی سرویس در انتخاب پلن تمدید (بعد از دکمه «تمدید با پلن دیگر»)؛ صفحه پرداخت تمدید روی همان پلن را باز می‌کند.', '%plan% (فعلی) — %traffic% / %duration% — %price%', self::vars('plan', 'traffic', 'duration', 'price', traffic: 'حجم پلن', duration: 'مدت پلن', price: 'قیمت تمدید با این پلن برای این مشتری، بعد از تخفیف خودکار او'), ['plan']),
            BotText::RenewPlanChange->value => self::part('تغییر پلن در تمدید', 'زیر صفحه پرداخت تمدیدی که روی پلنی جز پلن فعلی سرویس است، و زیر پیام «تمدید انجام شد» آن: پلن سرویس با این تمدید عوض می‌شود.', '🔁 تغییر پلن: %plan_was% ← %plan%', self::vars('plan_was', 'plan', plan: 'نام پلنی که سرویس روی آن تمدید می‌شود')),
            BotText::RenewMethodButton->value => self::button('دکمه روش تمدید', 'زیر صفحه پرداخت تمدید، وقتی بیش از یک روش تمدید روشن است: یکی برای هر روش؛ صفحه پرداخت را با آن روش دوباره حساب می‌کند.', '%method%', self::vars('method'), ['method']),
            BotText::RenewMethodChosen->value => self::button('دکمه روش تمدید انتخاب‌شده', 'همان دکمه روش تمدید، برای روشی که صفحه پرداخت با آن حساب شده است.', '✅ %method%', self::vars('method'), ['method']),
            BotText::RenewUnavailable->value => self::popup('تمدید ممکن نیست', 'اعلان وقتی مشتری سرویسی را تمدید می‌کند که الان نمی‌شود: پشتیبانی آن را غیرفعال کرده، پلنش دیگر چیزی تمدید نمی‌کند یا تمدید فعلا در دسترس نیست — و همین به‌صورت پیام، وقتی مدت تمدید با سرویس دلخواه را نوشته است.', 'این سرویس را الان نمی‌شود تمدید کرد؛ به پشتیبانی پیام بدهید.'),
            BotText::RenewNotYet->value => self::popup('هنوز زمان تمدید نیست', 'اعلان وقتی مشتری سرویسی را زودتر از آستانه مجاز تمدید (تنظیمات تمدید سرویس) تمدید می‌کند — و همین به‌صورت پیام، وقتی مدت تمدید با سرویس دلخواه را نوشته است.', '⏳ تمدید این سرویس %opens% ممکن است.', self::vars('opens'), ['opens']),
            BotText::RenewUnderWay->value => self::popup('تمدید در جریان است', 'اعلان وقتی برای سرویس یک تمدید در جریان است: رسیدش پیش پشتیبانی است، یا پرداخت شده و در حال انجام است — و همین به‌صورت پیام، وقتی مدت تمدید با سرویس دلخواه را نوشته است.', 'برای این سرویس یک تمدید در حال بررسی یا انجام است؛ نتیجه همین‌جا اعلام می‌شود و لازم نیست دوباره پرداخت کنید.'),
            BotText::RenewFrozen->value => self::popup('تمدید سرویس متوقف‌شده', 'اعلان وقتی مشتری سرویسی را تمدید می‌کند که سرویس‌های سرورش متوقف شده‌اند («توقف سرویس‌ها» در صفحه سرور) — و همین به‌صورت پیام، وقتی مدت تمدید با سرویس دلخواه را نوشته است.', '⏸ سرویس‌های این سرور فعلا متوقف‌اند؛ وقتی دوباره راه افتادند می‌توانید تمدید کنید.'),
            BotText::RenewClosed->value => self::popup('تمدید بسته است', 'اعلان وقتی مشتری سرویسی را تمدید می‌کند که تمدید سرویس‌های سرورش بسته شده است («بستن تمدید» در صفحه سرور) — و همین به‌صورت پیام، وقتی مدت تمدید با سرویس دلخواه را نوشته است.', 'تمدید سرویس‌های این سرور فعلا بسته است؛ بعدا دوباره امتحان کنید یا به پشتیبانی پیام بدهید.'),
            BotText::UsageRenewRefused->value => self::popup('تمدید سرویس «پرداخت به ازای مصرف»', 'اعلان وقتی مشتری سرویس «پرداخت به ازای مصرف» را تمدید می‌کند، با دکمه‌ای که از قبل در گفتگو مانده بود؛ این سرویس تمدید نمی‌شود — و همین به‌صورت پیام، وقتی مقداری را نوشته است.', MeteredGates::RENEWAL),
            BotText::UsageAutoRenewRefused->value => self::popup('تمدید خودکار سرویس «پرداخت به ازای مصرف»', 'اعلان وقتی مشتری تمدید خودکار سرویس «پرداخت به ازای مصرف» را روشن می‌کند، با دکمه‌ای که از قبل در گفتگو مانده بود.', MeteredGates::AUTO_RENEW),
            BotText::ServiceAutoRenewOn->value => self::button('دکمه تمدید خودکار: روشن', 'در صفحه سرویس، وقتی تمدید خودکار روشن است.', '🔁 تمدید خودکار: روشن'),
            BotText::ServiceAutoRenewOff->value => self::button('دکمه تمدید خودکار: خاموش', 'در صفحه سرویس، وقتی تمدید خودکار خاموش است.', '🔁 تمدید خودکار: خاموش'),
            BotText::AutoRenewEnabled->value => self::popup('روشن شدن تمدید خودکار', 'اعلان وقتی مشتری تمدید خودکار را روشن می‌کند.', '✅ تمدید خودکار روشن شد: %renews%، سرویس با برداشت %amount% از کیف پول تمدید می‌شود.', ['renews' => 'کی تمدید می‌شود: چند روز پیش از پایان سرویس، یا با روش «ریست زمان» کمی پیش از پایان آن', 'days' => 'چند روز پیش از پایان سرویس (روزهای تمدید خودکار)', 'amount' => 'هزینه تمدید']),
            BotText::AutoRenewDisabled->value => self::popup('خاموش شدن تمدید خودکار', 'اعلان کوتاه وقتی مشتری تمدید خودکار را خاموش می‌کند.', 'تمدید خودکار خاموش شد.'),
            BotText::AutoRenewUnavailable->value => self::popup('تمدید خودکار در دسترس نیست', 'اعلان وقتی تمدید خودکار برای سرویس ممکن نیست. وقتی سرویس‌های سرورش متوقف شده‌اند یا تمدید سرورش بسته است، دلیلش به جای این متن می‌آید.', 'تمدید خودکار برای این سرویس در دسترس نیست.'),
            BotText::AutoRenewed->value => self::message('تمدید خودکار انجام شد', 'بعد از تمدید خودکار از کیف پول.', '♻️ سرویس <code>%client%</code> خودکار تمدید شد.

💰 %amount% از کیف پول کم شد؛ موجودی: %balance%
🌿 نام سرویس: %plan%
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%%leftover%', self::vars(...self::SERVICE) + self::vars('balance', 'leftover') + ['amount' => 'مبلغ کسرشده از کیف پول']),
            BotText::AutoRenewShort->value => self::message('موجودی کافی برای تمدید خودکار نیست', 'یک بار در هر دوره تمدید، وقتی موجودی کیف پول کم است؛ دکمه افزایش موجودی زیر آن می‌آید.', '⚠️ تمدید خودکار سرویس <code>%client%</code> انجام نشد: موجودی کیف پول کافی نیست.

💰 هزینه تمدید: %amount%
💳 موجودی کیف پول: %balance%
📅 پایان سرویس: %expires%

کیف پول را دست‌کم %missing% شارژ کنید تا سرویس پیش از پایان، خودکار تمدید شود.', self::vars('client', 'balance', 'expires') + ['amount' => 'هزینه تمدید', 'missing' => 'کسری موجودی: مبلغی که شارژ باید بیاورد تا هزینه تمدید پرداخت شود (بدهی کیف پول هم حساب می‌شود)']),
            BotText::Renewed->value => self::message('تمدید انجام شد', 'بعد از تمدید سرویس از ربات — همان لحظه وقتی از کیف پول پرداخت شد، یا بعد از تایید رسید —، و وقتی تمدیدی که پرداخت شده بود بعدا تحویل می‌شود. وقتی تمدید جای تمدید قبلی را گرفت یا پلن سرویس را عوض کرد، متن‌های «تمدید جایگزین‌شده» و «تغییر پلن در تمدید» زیر آن می‌آید.', '♻️ سرویس <code>%client%</code> تمدید شد.

🌿 نام سرویس: %plan%
📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%%leftover%', self::vars(...self::SERVICE) + self::vars('leftover')),
            BotText::RenewalLeftoverUntil->value => self::part('حجم دوره فعلی', 'مقدار %leftover% در پیام‌های تمدید و خطی زیر صفحه سرویس، وقتی حجم باقی‌مانده به دوره جدید نمی‌رود.', '

⏳ %expiring% از حجم باقی‌مانده مال دوره فعلی است و فقط تا %date% می‌توانید از آن استفاده کنید؛ از آن روز دوره جدید با %next% شروع می‌شود.', self::vars('expiring', 'date', 'next')),
            BotText::RenewalLeftoverCarried->value => self::part('انتقال حجم باقی‌مانده', 'مقدار %leftover% در پیام‌های تمدید، وقتی حجم باقی‌مانده به دوره جدید منتقل شد.', '

📥 حجم باقی‌مانده دوره قبل هم به دوره جدید منتقل شد.'),
            BotText::RenewalDevicesFrom->value => self::part('تعداد کاربر از پایان دوره', 'مقدار %devices_from% در صفحه پرداخت تمدید، وقتی تعداد کاربر تمدید از پایان دوره فعلی اعمال می‌شود؛ کاربرهای اضافه خریده‌شده تا آن روز می‌مانند.', ' (از %date%)', self::vars('date')),
            BotText::RenewFailed->value => self::message('تمدید ناموفق', 'وقتی تمدید پرداخت شد ولی روی سرور انجام نشد.', 'پرداخت تمدید سرویس <code>%client%</code> ثبت شد ولی تمدید روی سرور انجام نشد. پشتیبانی به‌زودی آن را انجام می‌دهد؛ لازم نیست دوباره پرداخت کنید.', self::vars('client')),
            BotText::RenewalNotDelivered->value => self::message('تمدید انجام‌نشده با برگشت مبلغ', 'وقتی تمدیدی که از کیف پول پرداخت شده بود انجام نشد: پیش از تحویل آن، تمدید دیگری برای همان سرویس ثبت شده بود که در پیش‌فاکتور این تمدید نیامده بود (دو پیش‌فاکتور باز در یک زمان)؛ تمدید انجام نمی‌شود، سفارش لغو می‌شود و مبلغ به کیف پول مشتری برمی‌گردد. تمدیدی که با کارت به کارت یا درگاه پرداخت شده بود «تمدید انجام‌نشده با واریز مبلغ» را می‌گیرد، و تمدید رایگان «تمدید رایگان انجام‌نشده» را.', '⚠️ تمدید سرویس <code>%client%</code> (سفارش ' . self::LRM . '#%order%) انجام نشد: این سرویس زودتر با سفارش دیگری تمدید شد که در پیش‌فاکتور شما نیامده بود. مبلغ این سفارش به کیف پول شما برگشت؛ اگر هنوز می‌خواهید، دوباره تمدید کنید.', self::vars('client', 'order')),
            BotText::RenewalNotDeliveredCredited->value => self::message('تمدید انجام‌نشده با واریز مبلغ', 'به جای «تمدید انجام‌نشده با برگشت مبلغ»، وقتی آن تمدید با کارت به کارت یا درگاه پرداخت شده بود: مبلغ آن، که پیش از این در کیف پول مشتری نبود، به کیف پول او واریز می‌شود.', '⚠️ تمدید سرویس <code>%client%</code> (سفارش ' . self::LRM . '#%order%) انجام نشد: این سرویس زودتر با سفارش دیگری تمدید شد که در پیش‌فاکتور شما نیامده بود. مبلغ این سفارش به کیف پول شما واریز شد؛ اگر هنوز می‌خواهید، دوباره تمدید کنید.', self::vars('client', 'order')),
            BotText::RenewalNotDeliveredFree->value => self::message('تمدید رایگان انجام‌نشده', 'به جای «تمدید انجام‌نشده با برگشت مبلغ»، وقتی آن تمدید رایگان بود (مبلغی نداشت): پولی جابه‌جا نمی‌شود و فقط سفارش لغو می‌شود.', '⚠️ تمدید سرویس <code>%client%</code> (سفارش ' . self::LRM . '#%order%) انجام نشد: این سرویس زودتر با سفارش دیگری تمدید شد که در پیش‌فاکتور شما نیامده بود. اگر هنوز می‌خواهید، دوباره تمدید کنید.', self::vars('client', 'order')),
            BotText::RenewalToWallet->value => self::message('تمدید پرداخت‌شده به کیف پول رفت', 'به جای صفحه پرداخت تمدید، وقتی مشتری تمدیدی را از کیف پول پرداخت کرد ولی پیش از انجام آن تمدید دیگری برای همان سرویس انجام شده بود که در پیش‌فاکتور او نبود (دو پیش‌فاکتور باز در یک زمان): تمدید انجام نمی‌شود و مبلغ به کیف پول برمی‌گردد — پیام «تمدید انجام‌نشده با برگشت مبلغ» هم جدا می‌آید. همین متن وقتی هم می‌آید که مشتری «پرداخت دوباره» چنین سفارشی را بزند. دکمه صفحه سرویس زیر آن می‌آید. تمدیدی که با کارت به کارت یا درگاه پرداخت شده بود «تمدید پرداخت‌شده به کیف پول واریز شد» را می‌گیرد، و تمدید رایگان «تمدید رایگان انجام‌نشده در صفحه پرداخت» را.', '↩️ این تمدید انجام نشد و مبلغ آن به کیف پول شما برگشت: این سرویس زودتر با سفارش دیگری تمدید شد که در پیش‌فاکتور شما نیامده بود. اگر هنوز می‌خواهید، از صفحه سرویس دوباره تمدید کنید.'),
            BotText::RenewalToWalletCredited->value => self::message('تمدید پرداخت‌شده به کیف پول واریز شد', 'به جای «تمدید پرداخت‌شده به کیف پول رفت»، وقتی مشتری «پرداخت دوباره» تمدیدی را می‌زند که با کارت به کارت یا درگاه پرداخت شده بود و انجام نشد: مبلغ آن به کیف پول او واریز شده است. دکمه صفحه سرویس زیر آن می‌آید.', '↩️ این تمدید انجام نشد و مبلغ آن به کیف پول شما واریز شد: این سرویس زودتر با سفارش دیگری تمدید شد که در پیش‌فاکتور شما نیامده بود. اگر هنوز می‌خواهید، از صفحه سرویس دوباره تمدید کنید.'),
            BotText::RenewalToWalletFree->value => self::message('تمدید رایگان انجام‌نشده در صفحه پرداخت', 'به جای «تمدید پرداخت‌شده به کیف پول رفت»، وقتی آن تمدید رایگان بود (مبلغی نداشت): پولی جابه‌جا نشد — پیام «تمدید رایگان انجام‌نشده» هم جدا می‌آید. همین متن وقتی هم می‌آید که مشتری «پرداخت دوباره» چنین سفارشی را بزند. دکمه صفحه سرویس زیر آن می‌آید.', '⚠️ این تمدید انجام نشد: این سرویس زودتر با سفارش دیگری تمدید شد که در پیش‌فاکتور شما نیامده بود. اگر هنوز می‌خواهید، از صفحه سرویس دوباره تمدید کنید.'),
            BotText::RenewedReplaced->value => self::part('تمدید جایگزین‌شده', 'زیر پیام «تمدید انجام شد»، وقتی این تمدید جای تمدید قبلی سرویس را گرفت که دوره‌اش هنوز شروع نشده بود (مشتری پیش از پرداخت، با «هشدار جایگزینی تمدید قبلی» باخبر شده بود)؛ مبلغ آن تمدید برنگشت.', '♻️ این تمدید جایگزین تمدید قبلی (سفارش %orders%) شد که هنوز شروع نشده بود.', self::vars('orders', orders: 'شماره سفارش تمدیدهایی که جایگزین شدند')),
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
            BotText::ExtraUnavailable->value => self::popup('خرید حجم، زمان یا کاربر ممکن نیست', 'اعلان وقتی مشتری برای سرویسی حجم، زمان یا کاربر اضافه می‌خرد که الان نمی‌شود: پشتیبانی آن را غیرفعال کرده، تمام شده، یا فروشگاه دیگر برایش نمی‌فروشد — و همین به‌صورت پیام، وقتی مقداری را نوشته است. وقتی سرویس‌های سرورش متوقف شده‌اند یا تمدید سرورش بسته است، دلیلش به جای این متن می‌آید.', 'خرید حجم، زمان یا کاربر اضافه برای این سرویس فعلا ممکن نیست.'),
            BotText::UsageExtrasRefused->value => self::popup('حجم، زمان یا کاربر اضافه سرویس «پرداخت به ازای مصرف»', 'اعلان وقتی مشتری برای سرویس «پرداخت به ازای مصرف» حجم، زمان یا کاربر اضافه می‌خرد، با دکمه‌ای که از قبل در گفتگو مانده بود — و همین به‌صورت پیام، وقتی مقداری را نوشته است.', MeteredGates::EXTRAS),
            BotText::ExtraTrafficAdded->value => self::message('حجم اضافه شد', 'بعد از خرید حجم اضافه — همان لحظه وقتی از کیف پول پرداخت شد، یا بعد از تایید رسید —، و وقتی خریدی که پرداخت شده بود بعدا تحویل می‌شود.', '✅ %extra_traffic% به سرویس <code>%client%</code> اضافه شد.

📥 حجم باقی‌مانده: %remaining%
📅 تاریخ اتمام: %expires%', self::vars(...self::SERVICE) + self::vars('extra_traffic')),
            BotText::ExtraTimeAdded->value => self::message('زمان اضافه شد', 'بعد از خرید زمان اضافه — همان لحظه وقتی از کیف پول پرداخت شد، یا بعد از تایید رسید —، و وقتی خریدی که پرداخت شده بود بعدا تحویل می‌شود.', '✅ %extra_time% به زمان سرویس <code>%client%</code> اضافه شد.

📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%', self::vars(...self::SERVICE) + self::vars('extra_time')),
            BotText::ExtraDevicesAdded->value => self::message('کاربر اضافه شد', 'بعد از خرید کاربر اضافه — همان لحظه وقتی از کیف پول پرداخت شد، یا بعد از تایید رسید —، و وقتی خریدی که پرداخت شده بود بعدا تحویل می‌شود.', '✅ %extra_devices% به سرویس <code>%client%</code> اضافه شد.

👥 تعداد کاربر: %devices%
📅 تاریخ اتمام: %expires%', self::vars(...self::SERVICE) + self::vars('extra_devices', devices: 'تعداد کاربر هم‌زمان سرویس بعد از خرید')),
            BotText::ExtraFailed->value => self::message('خرید حجم، زمان یا کاربر ناموفق', 'وقتی خرید حجم، زمان یا کاربر اضافه پرداخت شد ولی روی سرور انجام نشد.', 'پرداخت شما ثبت شد ولی %extra% به سرویس <code>%client%</code> اضافه نشد. پشتیبانی به‌زودی آن را انجام می‌دهد؛ لازم نیست دوباره پرداخت کنید.', self::vars('client', 'extra')),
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
            BotText::ExpiryReminderClosed->value => self::message('یادآوری پایان سرویس، وقتی تمدید بسته است', 'به جای «یادآوری پایان سرویس»، وقتی تمدید سرویس‌های سرورش بسته شده است («بستن تمدید» در صفحه سرور)؛ دکمه «مشاهده سرویس» زیر آن می‌آید.', '⏳ سرویس <code>%client%</code> رو به پایان است.

📅 تاریخ اتمام: %expires%
📥 حجم باقی‌مانده: %remaining%

تمدید سرویس‌های این سرور فعلا بسته است؛ هر وقت دوباره باز شد، می‌توانید از صفحه سرویس تمدیدش کنید.', self::vars(...self::SERVICE)),
            BotText::TrafficReminderClosed->value => self::message('یادآوری پایان حجم، وقتی تمدید بسته است', 'به جای «یادآوری پایان حجم»، وقتی تمدید سرویس‌های سرورش بسته شده است («بستن تمدید» در صفحه سرور)؛ دکمه «مشاهده سرویس» زیر آن می‌آید.', '⚠️ %percent% از حجم سرویس <code>%client%</code> مصرف شده است.

📥 حجم باقی‌مانده: %remaining% از %traffic%
📅 تاریخ اتمام: %expires%

تمدید سرویس‌های این سرور فعلا بسته است؛ هر وقت دوباره باز شد، می‌توانید از صفحه سرویس تمدیدش کنید.', self::vars(...self::SERVICE) + self::vars('percent')),
            BotText::ReminderAutoRenewHint->value => self::part('نکته تمدید خودکار', 'مقدار %hint% در یادآوری پایان سرویس، وقتی سرویس می‌تواند خودکار تمدید شود و تمدید خودکارش خاموش است.', '

💡 با روشن کردن «تمدید خودکار» در صفحه سرویس، سرویس پیش از پایان از کیف پول تمدید می‌شود.'),
            BotText::ReminderOpenService->value => self::button('دکمه مشاهده سرویس', 'زیر پیام‌های یادآوری، زیر پیام تمدید یا حجم، زمان یا کاربر اضافه وقتی از ربات با کیف پول پرداخت شد، زیر پیام سرویسی که به حساب مشتری منتقل شد یا با لینکش اضافه شد، زیر پیام تمدیدی که انجام نشد و مبلغش به کیف پول رفت، زیر اکانت تست تحویل‌شده یا پیام ارسال‌نشدن آن، و زیر «لینک جدید ارسال نشد» برای سروری که نام کاربری و رمز تحویل می‌دهد.', '📊 مشاهده سرویس'),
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
            BotText::WalletTopup->value => self::button('دکمه افزایش موجودی', 'در صفحه کیف پول، حساب نمایندگی و صفحه سرویس «پرداخت به ازای مصرف»، و زیر پیام‌هایی که به کمبود موجودی مربوط‌اند: خرید، تمدید خودکار، چرخش گردونه شانس و سرویس «پرداخت به ازای مصرف».', '➕ افزایش موجودی'),
            BotText::WalletSend->value => self::button('دکمه انتقال موجودی', 'در صفحه کیف پول کنار «افزایش موجودی»، وقتی «انتقال موجودی» در تنظیمات ربات روشن است؛ شناسه عددی تلگرام گیرنده را می‌پرسد.', '💸 انتقال موجودی'),
            BotText::WalletSendAsk->value => self::message('پرسیدن گیرنده انتقال موجودی', 'بعد از دکمه «انتقال موجودی»؛ ربات منتظر شناسه عددی تلگرام گیرنده می‌ماند و دکمه بازگشت به کیف پول زیر آن می‌آید.', '💸 <b>انتقال موجودی</b>

شناسه عددی تلگرام گیرنده را بفرستید؛ او باید دست‌کم یک بار این ربات را استارت کرده باشد.

💳 مبلغ قابل انتقال: از %min% تا %sendable%

💡 گیرنده می‌تواند شناسه عددی‌اش را از ربات‌هایی مثل ' . self::LRM . '@userinfobot بگیرد.', self::vars('min', 'sendable', min: 'کمترین مبلغ انتقال')),
            BotText::WalletSendRecipientRefused->value => self::message('گیرنده انتقال موجودی پذیرفته نشد', 'وقتی شناسه‌ای که مشتری فرستاده درست نیست یا موجودی به آن منتقل نمی‌شود (مشتری این فروشگاه نیست، خود مشتری است یا مسدود است)؛ ربات منتظر شناسه دیگری می‌ماند.', '⚠️ %reason%

شناسه عددی دیگری بفرستید، یا به کیف پول برگردید.', self::vars('reason', reason: 'چرا موجودی به این شناسه منتقل نمی‌شود'), ['reason']),
            BotText::WalletSendRefused->value => self::message('انتقال موجودی ممکن نیست', 'وقتی موجودی منتقل نمی‌شود: انتقال در تنظیمات خاموش است، موجودی کیف پول از کمترین مبلغ انتقال کمتر است یا همان لحظه کم شد، سقف انتقال روزانه پر شده است، یا مشتری در مدت کوتاهی زیاد تلاش کرده است.', '⚠️ انتقال موجودی الان ممکن نیست: %reason%', self::vars('reason', reason: 'چرا موجودی منتقل نمی‌شود'), ['reason']),
            BotText::WalletSendAmount->value => self::message('پرسیدن مبلغ انتقال', 'وقتی گیرنده پیدا شد؛ ربات منتظر مبلغ می‌ماند و دکمه بازگشت به کیف پول زیر آن می‌آید.', '💸 انتقال موجودی به %name%

مبلغ را بفرستید: از %min% تا %sendable%.
💳 موجودی کیف پول: %balance%', self::vars('name', 'min', 'sendable', 'balance', name: 'نام گیرنده در تلگرام، با نام کاربری‌اش اگر دارد', min: 'کمترین مبلغ انتقال'), ['name']),
            BotText::WalletSendAmountInvalid->value => self::message('مبلغ انتقال نامعتبر', 'وقتی مبلغی که مشتری برای انتقال فرستاده عدد درستی نیست، یا کمتر از کمترین مبلغ انتقال یا بیشتر از مبلغی است که الان می‌تواند منتقل کند؛ ربات منتظر مبلغ دیگری می‌ماند.', 'مبلغ نامعتبر است. عددی از %min% تا %sendable% بفرستید.', self::vars('min', 'sendable', min: 'کمترین مبلغ انتقال')),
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
            BotText::TopupPick->value => self::message('انتخاب مبلغ شارژ', 'بعد از «افزایش موجودی»؛ دکمه مبلغ‌ها و «مبلغ دلخواه» زیر آن می‌آید.', 'مبلغ شارژ را انتخاب کنید، یا مبلغ دلخواهتان را بفرستید (حداقل %min%):', self::vars('min')),
            BotText::TopupCustom->value => self::button('دکمه مبلغ دلخواه', 'زیر انتخاب مبلغ شارژ.', '✏️ مبلغ دلخواه'),
            BotText::TopupAsk->value => self::message('پرسش مبلغ دلخواه', 'بعد از «مبلغ دلخواه».', 'مبلغ شارژ را بفرستید (حداقل %min%):', self::vars('min')),
            BotText::TopupInvalid->value => self::message('مبلغ نامعتبر', 'وقتی مبلغی که مشتری فرستاده عدد درستی نیست یا از حداقل کمتر است.', 'مبلغ نامعتبر است. یک عدد بفرستید، حداقل %min%.', self::vars('min')),
            BotText::TopupFailed->value => self::message('شارژ ناموفق', 'وقتی پرداخت انجام شد ولی شارژ کیف پول انجام نشد.', 'پرداخت شما ثبت شد ولی کیف پول شارژ نشد. پشتیبانی به‌زودی آن را انجام می‌دهد؛ لازم نیست دوباره پرداخت کنید.'),
            BotText::WalletCredit->value => self::part('اعتبار نمایندگی', 'زیر موجودی در صفحه کیف پول، برای نماینده‌ای که اعتبار خرید دارد.', '
🏦 اعتبار خرید نمایندگی: %credit%', self::vars('credit')),
            BotText::WalletUsageLine->value => self::part('سرویس‌های «پرداخت به ازای مصرف»', 'زیر موجودی در صفحه کیف پول، برای مشتری‌ای که سرویس «پرداخت به ازای مصرف» دارد: هزینه مصرف آن‌ها از همین کیف پول برداشته می‌شود و هر برداشت در آخرین تراکنش‌ها با «مصرف سرویس» می‌آید.', '
💡 هزینه مصرف %count% سرویس «پرداخت به ازای مصرف» شما از همین کیف پول برداشته می‌شود.', self::vars('count', count: 'تعداد سرویس‌های «پرداخت به ازای مصرف» مشتری')),
            BotText::UsageLow->value => self::message('موجودی کم برای پرداخت به ازای مصرف', 'برای سرویس «پرداخت به ازای مصرف»، وقتی موجودی کیف پول با قیمت هر گیگابایت آن کمتر از «یادآوری کم شدن موجودی» تنظیمات «پرداخت به ازای مصرف» را پوشش می‌دهد؛ یک بار، و تا موجودی دوباره بیشتر نشود تکرار نمی‌شود. دکمه افزایش موجودی زیر آن می‌آید.', '⚠️ موجودی کیف پول شما رو به پایان است.

سرویس <code>%client%</code> «پرداخت به ازای مصرف» است و هزینه مصرفش از کیف پول کم می‌شود.
💳 موجودی کیف پول: %balance%
💰 قیمت هر گیگابایت: %unit_price%
📥 این موجودی برای حدود %remaining% مصرف دیگر کافی است.

وقتی موجودی تمام شود، سرویس خاموش می‌شود؛ برای اینکه قطع نشود، کیف پول را شارژ کنید.', self::vars('client', 'balance', 'unit_price', 'remaining', unit_price: 'قیمت هر گیگابایت این سرویس', remaining: 'حجمی که موجودی کیف پول با قیمت هر گیگابایت این سرویس هنوز پوشش می‌دهد')),
            BotText::UsageOff->value => self::message('خاموش شدن سرویس به‌خاطر موجودی', 'وقتی سرویس «پرداخت به ازای مصرف» به‌خاطر تمام شدن موجودی کیف پول خاموش می‌شود (حذف نمی‌شود)؛ دکمه افزایش موجودی زیر آن می‌آید، وقتی ربات شارژ کیف پول را می‌پذیرد.', '🪫 سرویس <code>%client%</code> خاموش شد: موجودی کیف پول برای هزینه مصرف تمام شده است.

💳 موجودی کیف پول: %balance%

سرویس حذف نشده است؛ با شارژ دست‌کم %need% خودکار دوباره روشن می‌شود.', self::vars('client', 'balance', 'need')),
            BotText::UsagePaused->value => self::message('خاموش شدن موقت سرویس', 'وقتی سرویس «پرداخت به ازای مصرف» در ربات نماینده موقتا خاموش می‌شود، با اینکه موجودی کیف پول مشتری برای آن کافی است؛ وقتی دوباره روشن شود، «روشن شدن دوباره سرویس» می‌آید.', '⏳ سرویس <code>%client%</code> موقتا خاموش شد و خودکار دوباره روشن می‌شود؛ لازم نیست کیف پول را شارژ کنید. اگر طولانی شد، به پشتیبانی پیام بدهید.', self::vars('client')),
            BotText::UsageDeleted->value => self::message('حذف سرویس خاموش‌مانده', 'وقتی سرویس «پرداخت به ازای مصرف» بیشتر از روزهای «حذف سرویس خاموش‌شده» تنظیمات «پرداخت به ازای مصرف» به‌خاطر موجودی خاموش مانده و خودکار حذف می‌شود.', '🗑️ سرویس <code>%client%</code> حذف شد: %days% روز به‌خاطر موجودی کیف پول خاموش مانده بود.

برای خرید دوباره، اول کیف پول را شارژ کنید.', self::vars('client', 'days', days: 'روزهایی که سرویس پیش از حذف خاموش ماند، از تنظیمات «پرداخت به ازای مصرف»')),
            BotText::UsageOn->value => self::message('روشن شدن دوباره سرویس', 'وقتی سرویس «پرداخت به ازای مصرف» که خاموش شده بود (به‌خاطر موجودی، یا موقتا) دوباره روشن می‌شود.', '✅ سرویس <code>%client%</code> دوباره روشن شد.
💳 موجودی کیف پول: %balance%', self::vars('client', 'balance')),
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
            BotText::ReferralCommissionTakenBack->value => self::message('برگشت پورسانت', 'به معرف، وقتی شارژ کیف پولی از زیرمجموعه‌اش که برای او پورسانت آورده بود بازپرداخت می‌شود (پولش بیرون از فروشگاه به مشتری برمی‌گردد) و همان پورسانت از کیف پول او برداشته می‌شود. بازپرداخت خرید یا تمدید پورسانت را برنمی‌دارد.', '↩️ %commission% پورسانت زیرمجموعه از کیف پول شما برداشته شد، چون شارژ کیف پولی که این پورسانت بابت آن بود به مشتری پس داده شد.
موجودی جدید: <b>%balance%</b>', self::vars('commission', 'balance')),
            BotText::ReferralStartGiftReferrer->value => self::message('هدیه شروع معرف', 'به معرف، وقتی هدیه شروع یک زیرمجموعه (با عضویت یا اولین خرید او، به انتخاب تنظیمات ربات) به کیف پولش اضافه می‌شود.', '🎁 %amount% هدیه شروع بابت زیرمجموعه جدیدتان به کیف پول شما اضافه شد.
موجودی جدید: <b>%balance%</b>', self::vars('amount', 'name', 'balance', amount: 'هدیه شروع معرف', name: 'نام زیرمجموعه')),
            BotText::ReferralStartGiftInvitee->value => self::message('هدیه شروع زیرمجموعه', 'به زیرمجموعه، وقتی هدیه شروع او (با عضویت یا اولین خرید، به انتخاب تنظیمات ربات) به کیف پولش اضافه می‌شود.', '🎁 به خاطر عضویت با لینک دعوت دوستتان، %amount% هدیه شروع به کیف پول شما اضافه شد.
موجودی جدید: <b>%balance%</b>', self::vars('amount', 'balance', amount: 'هدیه شروع زیرمجموعه')),
            BotText::ReferralRewarded->value => self::message('جایزه دعوت', 'به معرف، وقتی زیرمجموعه‌های خریدارش به تعداد جایزه دعوت می‌رسند و یک سرویس رایگان به او داده می‌شود؛ خود سرویس جدا می‌آید.', '🏆 جایزه دعوت: %buyers% نفر از دوستانی که دعوت کردید خرید کرده‌اند و یک سرویس «%plan%» رایگان هدیه گرفتید.', self::vars('buyers', 'plan', plan: 'پلن جایزه دعوت')),
        ];
    }

    /** @return array<string, Draft> */
    private static function agency(): array
    {
        $price = ['price' => 'قیمت هر گیگابایت برای نماینده'];
        $left = ['traffic' => 'حجم باقی‌مانده ربات نماینده'];
        $ends = ['date' => 'تاریخ و ساعت پایان نمایندگی'];

        return [
            BotText::AgencyOff->value => self::message('نمایندگی خاموش', 'صفحه «نمایندگی»، وقتی نمایندگی در تنظیمات ربات خاموش است.', 'نمایندگی فعلا فعال نیست.'),
            BotText::AgencyTerms->value => self::message('معرفی نمایندگی', 'صفحه «نمایندگی» برای کسی که هنوز نماینده نیست؛ دکمه «درخواست نمایندگی» زیر آن می‌آید.', '🤝 <b>نمایندگی</b>

نماینده‌ها ربات فروش خودشان را دارند: پلن‌ها، قیمت‌ها، روش‌های پرداخت و مشتری‌هایش مال خودشان است و سرویس‌ها روی سرورهای ما ساخته می‌شوند. حجمی را که ربات می‌فروشد از همین‌جا می‌خرند.

قیمت هر گیگابایت در هر سطح:
%levels%

برای شروع درخواست بدهید؛ پشتیبانی آن را بررسی می‌کند و نتیجه همین‌جا اعلام می‌شود.', self::vars('levels')),
            BotText::AgencyLevelLine->value => self::part('سطح نمایندگی در معرفی', 'یک خط از %levels% در معرفی نمایندگی، برای هر سطح.', '• %level%: هر گیگابایت %price%', self::vars('level') + ['price' => 'قیمت هر گیگابایت این سطح']),
            BotText::AgencyNoLevels->value => self::part('هنوز سطحی نیست', 'مقدار %levels% در معرفی نمایندگی، وقتی هنوز سطحی ساخته نشده است.', 'به‌زودی اعلام می‌شود'),
            BotText::AgencyApply->value => self::button('دکمه درخواست نمایندگی', 'زیر معرفی نمایندگی.', '📝 درخواست نمایندگی'),
            BotText::AgencyAskNote->value => self::message('پرسش توضیح درخواست', 'بعد از «درخواست نمایندگی»؛ آنچه مشتری می‌نویسد همراه درخواست به پشتیبانی می‌رسد.', 'درباره خودتان و فروشتان چند خط بنویسید (مثلا کانال یا تعداد مشتری‌ها)؛ پشتیبانی آن را همراه درخواست می‌بیند.'),
            BotText::AgencyNoteInvalid->value => self::message('توضیح نامعتبر', 'وقتی مشتری به جای متن چیز دیگری می‌فرستد یا متنش بلند است.', 'توضیح را به صورت متن بفرستید، حداکثر ۵۰۰ کاراکتر.'),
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
            BotText::AgencyPanelLogin->value => self::button('دکمه ورود به پنل', 'در حساب نمایندگی، زیر لینک ورود و زیر پیام «ربات وصل شد».', '🔐 ورود به پنل'),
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
            BotText::AgencyTrafficFailed->value => self::message('خرید حجم ناموفق', 'وقتی پرداخت انجام شد ولی حجم اضافه نشد.', 'پرداخت شما ثبت شد ولی حجم به ربات شما اضافه نشد. پشتیبانی به‌زودی آن را انجام می‌دهد؛ لازم نیست دوباره پرداخت کنید.'),
            BotText::AgencyTrafficShort->value => self::message('حجم ربات کم است', 'به نماینده، وقتی ربات او سفارشی را به خاطر کم بودن حجم تحویل نداد؛ دکمه خرید حجم زیر آن می‌آید.', '⚠️ حجم ربات شما برای تحویل سفارش ' . self::LRM . '#%order% کافی نیست.
حجم باقی‌مانده: %traffic%

حجم بخرید و بعد در پنل، تحویل سفارش را دوباره امتحان کنید.', self::vars('order') + $left),
            BotText::AgencyExpiryLine->value => self::part('پایان نمایندگی', 'یک خط در حساب نمایندگی و در پیام تایید یا تغییر نمایندگی، وقتی نمایندگی تاریخ پایان دارد.', '📅 پایان نمایندگی: %date%', $ends),
            BotText::AgencyMinimumLine->value => self::part('کف خرید ماهانه', 'یک خط در پیام تایید یا تغییر نمایندگی، وقتی نماینده کف خرید ماهانه دارد.', '📈 کف خرید حجم ماهانه: %minimum%', self::vars('minimum')),
            BotText::AgencyMonthLine->value => self::part('خرید این ماه', 'یک خط در حساب نمایندگی، وقتی نماینده کف خرید ماهانه دارد: خرید حجم ماه جاری و کف آن.', '📈 خرید حجم %month%: %purchased% از کف %minimum%', self::vars('month', 'purchased', 'minimum')),
            BotText::AgencySellingLine->value => self::part('فروش متوقف', 'یک خط در حساب نمایندگی، وقتی فروش ربات نماینده متوقف است.', '⛔️ فروش ربات شما متوقف است: %reason%', ['reason' => 'چرا فروش ربات متوقف است']),
            BotText::AgencyExpiring->value => self::message('نزدیک پایان نمایندگی', 'به نماینده، یک بار چند روز پیش از پایان نمایندگی (روزها از تنظیمات نمایندگی)؛ دکمه درخواست تمدید نمایندگی زیر آن می‌آید.', '⏳ نمایندگی شما %date% به پایان می‌رسد.

از آن به بعد در ربات شما خرید، تمدید، حجم، زمان و کاربر اضافه، شارژ کیف پول و اکانت تست تازه انجام نمی‌شود؛ سرویس‌های فعلی مشتری‌ها کار می‌کنند. برای تمدید نمایندگی، «درخواست تمدید نمایندگی» را بزنید.', $ends),
            BotText::AgencyMinimumShort->value => self::message('کف خرید ماهانه نرسیده', 'به نماینده، یک بار چند روز پیش از پایان ماه وقتی خرید حجمش هنوز به کف خرید ماهانه نرسیده؛ دکمه خرید حجم زیر آن می‌آید.', '📈 تا پایان %month% %days% روز مانده و خرید حجم شما در این ماه %purchased% است؛ کف خرید ماهانه %minimum% است.

اگر تا پایان ماه به کف نرسد، فروش ربات شما متوقف می‌شود.', self::vars('month', 'days', 'purchased', 'minimum', days: 'روزهای مانده تا پایان ماه')),
            BotText::AgencySuspended->value => self::message('توقف فروش ربات', 'به نماینده، وقتی فروش ربات او متوقف می‌شود: با پایان نمایندگی (دکمه درخواست تمدید نمایندگی زیر آن می‌آید)، با نرسیدن خرید ماه به کف خرید ماهانه (دکمه خرید حجم زیر آن می‌آید)، یا به دست پشتیبانی.', '⛔️ فروش ربات شما متوقف شد: %reason%.%note%

ربات، پنل و سرویس‌های فعلی مشتری‌ها کار می‌کنند، ولی خرید، تمدید، حجم، زمان و کاربر اضافه، شارژ کیف پول و اکانت تست تازه انجام نمی‌شود. اگر دلیلش پایان نمایندگی است، «درخواست تمدید نمایندگی» را بزنید؛ اگر کف خرید ماهانه است، با خرید حجم در این ماه به اندازه کف، فروش خودکار باز می‌شود؛ وگرنه به پشتیبانی پیام بدهید.', self::vars('note') + ['reason' => 'چرا فروش ربات متوقف شد']),
            BotText::AgencyResumed->value => self::message('ادامه فروش ربات', 'به نماینده، وقتی فروش ربات او دوباره باز می‌شود.', '✅ فروش ربات شما دوباره باز شد؛ مشتری‌ها از همین حالا می‌توانند خرید و تمدید کنند.'),
            BotText::AgencyRenewalButton->value => self::button('دکمه درخواست تمدید نمایندگی', 'در حساب نمایندگی وقتی نمایندگی تاریخ پایان دارد، و زیر پیام نزدیک پایان نمایندگی و پیام توقف فروش با پایان نمایندگی.', '🔄 درخواست تمدید نمایندگی'),
            BotText::AgencyRenewalRequested->value => self::message('ثبت درخواست تمدید', 'بعد از اینکه نماینده «درخواست تمدید نمایندگی» را زد و درخواستش ثبت شد.', '✅ درخواست تمدید نمایندگی شما ثبت شد. نتیجه بررسی همین‌جا به شما اعلام می‌شود.'),
            BotText::AgencyRenewalPending->value => self::part('درخواست تمدید در حال بررسی', 'یک خط در حساب نمایندگی، وقتی درخواست تمدید نماینده هنوز بررسی نشده است؛ دکمه درخواست تمدید تا آن وقت نمی‌آید.', '⏳ درخواست تمدید نمایندگی شما در حال بررسی است.'),
            BotText::AgencyRenewed->value => self::message('تایید تمدید نمایندگی', 'به نماینده، وقتی پشتیبانی درخواست تمدید نمایندگی را تایید می‌کند.', '✅ درخواست تمدید نمایندگی شما تایید شد.

📅 پایان نمایندگی: %date%', ['date' => 'تاریخ و ساعت پایان تازه نمایندگی، یا «بدون پایان»']),
            BotText::AgencyRenewalRejected->value => self::message('رد درخواست تمدید', 'به نماینده، وقتی پشتیبانی درخواست تمدید نمایندگی را رد می‌کند.', '❌ درخواست تمدید نمایندگی شما تایید نشد.%note%', self::vars('note')),
            BotText::ReceiptOutcomeTraffic->value => self::part('نتیجه رسید: خرید حجم', 'مقدار %outcome% در پیام دریافت رسید، پیام «پرداخت انجام شد»، پیام «پرداخت آنلاین» و پیام پرداخت در پیوی پشتیبانی، وقتی سفارش خرید حجم نمایندگی است.', 'حجم به ربات شما اضافه می‌شود و همین‌جا خبر می‌دهیم'),
            BotText::AgencyNoBot->value => self::part('ربات هنوز وصل نشده', 'مقدار %bot% در حساب نمایندگی، وقتی نماینده هنوز رباتش را وصل نکرده است.', 'هنوز وصل نشده'),
            BotText::AgencyBotNone->value => self::message('وصل کردن ربات', 'بعد از «ربات من»، وقتی نماینده هنوز رباتش را وصل نکرده است.', '🤖 <b>ربات من</b>

۱. در ' . self::LRM . '@BotFather با دستور ' . self::LRM . '/newbot یک ربات بسازید.
۲. توکنی را که ' . self::LRM . '@BotFather می‌دهد همین‌جا بفرستید.

ربات شما همان لحظه راه می‌افتد؛ پلن‌ها، قیمت‌ها، روش‌های پرداخت و متن‌هایش را در پنل خودتان می‌سازید.'),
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
            BotText::TwoFactorDisabled->value => self::message('خاموش شدن ورود دو مرحله‌ای', 'وقتی پشتیبانی ورود دو مرحله‌ای حساب مشتری در وب‌سایت را خاموش می‌کند (مثلا گوشی‌اش گم شده است).', '🔐 پشتیبانی ورود دو مرحله‌ای حساب شما در وب‌سایت را خاموش کرد.

از این به بعد برای ورود با ایمیل، رمز عبور کافی است؛ هر وقت خواستید، آن را از حسابتان در وب‌سایت دوباره روشن کنید.'),
            BotText::TwoFactorTurnedOn->value => self::message('روشن کردن ورود دو مرحله‌ای', 'وقتی مشتری ورود دو مرحله‌ای حسابش در وب‌سایت را روشن می‌کند.', '🔐 ورود دو مرحله‌ای حساب شما در وب‌سایت روشن شد؛ از این به بعد برای ورود با ایمیل، کد برنامه احراز هویت هم خواسته می‌شود.

اگر این کار شما نبود، هر چه زودتر به پشتیبانی پیام بدهید.'),
            BotText::TwoFactorTurnedOff->value => self::message('خاموش کردن ورود دو مرحله‌ای', 'وقتی مشتری خودش ورود دو مرحله‌ای حسابش در وب‌سایت را خاموش می‌کند.', '🔐 ورود دو مرحله‌ای حساب شما در وب‌سایت خاموش شد.

اگر این کار شما نبود، رمز عبور حسابتان دست کس دیگری است؛ هر چه زودتر آن را عوض کنید و به پشتیبانی پیام بدهید.'),
            BotText::WayInAdded->value => self::message('روش ورود تازه', 'وقتی روش ورود تازه‌ای (تلگرام، گوگل، ایمیل یا شماره موبایل) به حساب مشتری در وب‌سایت اضافه می‌شود.', '🔐 ورود با %way% به حساب شما در وب‌سایت اضافه شد.

اگر این کار شما نبود، هر چه زودتر به پشتیبانی پیام بدهید.', self::vars('way'), ['way']),
            BotText::WayInRemoved->value => self::message('برداشتن روش ورود', 'وقتی یکی از روش‌های ورود حساب مشتری در وب‌سایت برداشته می‌شود.', '🔐 ورود با %way% از حساب شما در وب‌سایت برداشته شد.

اگر این کار شما نبود، هر چه زودتر به پشتیبانی پیام بدهید.', self::vars('way'), ['way']),
            BotText::PasswordChanged->value => self::message('رمز عبور تازه', 'وقتی رمز عبور حساب مشتری در وب‌سایت گذاشته یا عوض می‌شود — از حسابش، یا با «فراموشی رمز عبور».', '🔐 رمز عبور تازه‌ای برای حساب شما در وب‌سایت گذاشته شد.

اگر این کار شما نبود، هر چه زودتر به پشتیبانی پیام بدهید.'),
            BotText::AccountMerged->value => self::message('یکی شدن دو حساب', 'وقتی مشتری حساب دیگری از خودش را با حسابش در وب‌سایت یکی می‌کند.', '🔗 حساب دیگری از شما با این حساب یکی شد؛ سرویس‌ها، سفارش‌ها و کیف پول هر دو از این به بعد در یک حساب است.

اگر این کار شما نبود، هر چه زودتر به پشتیبانی پیام بدهید.'),
            BotText::SecondStepLocked->value => self::message('کد اشتباه ورود دو مرحله‌ای', 'وقتی کد ورود دو مرحله‌ای حساب مشتری در وب‌سایت آن‌قدر اشتباه وارد می‌شود که ورود با ایمیل مدتی بسته می‌ماند؛ روزی یک بار.', '⚠️ کسی رمز عبور حساب شما در وب‌سایت را درست وارد کرد، ولی کد ورود دو مرحله‌ای را چند بار اشتباه زد؛ ورود با ایمیل و رمز عبور مدتی بسته ماند.

اگر این شما نبودید، رمز عبورتان دست کس دیگری است؛ هر چه زودتر آن را عوض کنید.'),
            BotText::EmailCodesFailed->value => self::message('کد اشتباه ایمیل', 'وقتی کدی که برای ایمیل حساب مشتری در وب‌سایت فرستاده می‌شود (بازیابی رمز عبور یا افزودن ایمیل) آن‌قدر اشتباه وارد می‌شود که تا مدتی کد تازه‌ای به آن ایمیل نمی‌رود؛ روزی یک بار.', '⚠️ کدی که برای ایمیل حساب شما در وب‌سایت فرستاده شد چند بار اشتباه وارد شد؛ تا مدتی کد تازه‌ای به این ایمیل فرستاده نمی‌شود.

اگر این شما نبودید، کسی می‌خواهد با ایمیل شما وارد حسابتان شود؛ برای امنیت بیشتر، ورود دو مرحله‌ای را در حسابتان روشن کنید.'),
        ];
    }

    /** @return array<string, Draft> */
    private static function support(): array
    {
        return [
            BotText::SupportContact->value => self::message('پشتیبانی', 'صفحه «پشتیبانی»؛ راه تماس از تنظیمات ربات می‌آید.', 'نیاز به کمک دارید؟ با ما در تماس باشید: %contact%', self::vars('contact'), ['contact']),
            BotText::SupportUnavailable->value => self::message('پشتیبانی بدون راه تماس', 'صفحه «پشتیبانی»، وقتی راه تماسی در تنظیمات ربات نیست؛ دکمه‌های «تیکت جدید» و «تیکت‌های من» زیر آن می‌آید.', 'نیاز به کمک دارید؟ با دکمه‌های زیر تیکت پشتیبانی ثبت کنید یا تیکت‌های قبلی‌تان را ببینید؛ پاسخ پشتیبانی همین‌جا به شما می‌رسد.'),
            BotText::TicketNew->value => self::button('دکمه تیکت جدید', 'در صفحه «پشتیبانی»، و زیر لیست تیکت‌ها وقتی مشتری هنوز تیکتی ندارد.', '📨 تیکت جدید'),
            BotText::TicketMine->value => self::button('دکمه تیکت‌های من', 'در صفحه «پشتیبانی».', '🗂️ تیکت‌های من'),
            BotText::TicketPickService->value => self::message('انتخاب سرویس تیکت', 'بعد از «تیکت جدید»، وقتی مشتری سرویس فعالی دارد؛ دکمه هر سرویس و «بدون سرویس مشخص» زیر آن می‌آید.', '📨 <b>تیکت جدید</b>

تیکت شما درباره کدام سرویس است؟'),
            BotText::TicketNoService->value => self::button('دکمه بدون سرویس مشخص', 'زیر انتخاب سرویس تیکت جدید.', 'بدون سرویس مشخص'),
            BotText::TicketAsk->value => self::message('نوشتن تیکت جدید', 'بعد از انتخاب سرویس — یا «تیکت جدید»، وقتی مشتری سرویسی ندارد —؛ پیام بعدی مشتری تیکت را باز می‌کند و خط اول آن موضوع تیکت می‌شود.', '📨 <b>تیکت جدید</b>%service%

مشکل یا سوالتان را در یک پیام بنویسید؛ خط اول پیام، موضوع تیکت می‌شود.
اگر تصویری دارید، آن را همراه توضیح (کپشن) بفرستید.', self::vars('service')),
            BotText::TicketReportAsk->value => self::message('گزارش اختلال سرویس', 'بعد از «ارسال گزارش اختلال» در صفحه سرویس؛ پیام بعدی مشتری تیکتی درباره همان سرویس باز می‌کند و خط اول آن موضوع تیکت می‌شود.', '⚠️ <b>گزارش اختلال</b>
🔖 سرویس: <code>%client%</code>

مشکل این سرویس را در یک پیام بنویسید: از کی، روی چه دستگاهی و با کدام اینترنت وصل نمی‌شود؛ خط اول پیام، موضوع تیکت می‌شود.
اگر تصویری از خطا دارید، آن را همراه توضیح (کپشن) بفرستید.', self::vars('client')),
            BotText::TicketService->value => self::part('سرویس تیکت', 'مقدار %service% در نوشتن تیکت جدید و صفحه تیکت، وقتی تیکت درباره یکی از سرویس‌های مشتری است.', '
🔖 سرویس: <code>%client%</code>', self::vars('client')),
            BotText::TicketPictureNeedsWords->value => self::message('تصویر بدون توضیح', 'وقتی مشتری برای تیکت تصویری بدون توضیح (کپشن) می‌فرستد؛ تصویر نگه داشته می‌شود و پیام متنی بعدی همراه آن فرستاده می‌شود.', '🖼️ تصویر رسید؛ حالا توضیح آن را در یک پیام بنویسید تا همراه تصویر فرستاده شود.'),
            BotText::TicketTextOnly->value => self::message('فقط متن یا تصویر', 'وقتی مشتری برای تیکت چیزی جز متن یا تصویر می‌فرستد: فایل، ویس، ویدیو، استیکر و مانند آن.', 'برای تیکت فقط متن یا تصویر می‌شود فرستاد؛ پیامتان را بنویسید، یا تصویر را همراه توضیح بفرستید.'),
            BotText::TicketTooShort->value => self::message('پیام کوتاه', 'وقتی پیامی که تیکت جدید را باز می‌کند کوتاه‌تر از آن است که موضوع تیکت شود (کمتر از سه حرف)؛ تصویری که همراهش بود نگه داشته می‌شود.', 'پیام شما خیلی کوتاه است؛ مشکل یا سوالتان را کمی بیشتر توضیح دهید.%kept%', self::vars('kept')),
            BotText::TicketRefused->value => self::message('پیام پذیرفته نشد', 'وقتی پیام تیکت پذیرفته نمی‌شود: خیلی طولانی است، تیکت به سقف پیام‌ها رسیده، یا مشتری در مدت کوتاهی تیکت‌ها یا پیام‌های زیادی فرستاده است؛ تصویری که همراهش بود نگه داشته می‌شود.', '⚠️ %reason%%kept%', self::vars('reason', 'kept', reason: 'چرا پیام پذیرفته نشد'), ['reason']),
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
            BotText::TicketReplyAsk->value => self::message('نوشتن پاسخ', 'بعد از «پاسخ»؛ پیام بعدی مشتری به تیکت اضافه می‌شود.', '✍️ پیامتان را برای تیکت ' . self::LRM . '#%ticket% بنویسید؛ اگر تصویری دارید، آن را همراه توضیح (کپشن) بفرستید.%reopens%', self::vars('ticket', 'reopens')),
            BotText::TicketReplyReopens->value => self::part('باز شدن دوباره تیکت', 'مقدار %reopens% در نوشتن پاسخ، وقتی تیکت بسته است.', '

🔓 این تیکت بسته شده است؛ با فرستادن پیام دوباره باز می‌شود.'),
            BotText::TicketClose->value => self::button('دکمه بستن تیکت', 'در صفحه تیکتی که هنوز باز است.', '🔒 بستن تیکت'),
            BotText::TicketClosedByCustomer->value => self::popup('تیکت بسته شد', 'اعلان کوتاه بعد از اینکه مشتری تیکت را می‌بندد.', '🔒 تیکت بسته شد.'),
            BotText::TicketAlreadyClosed->value => self::popup('تیکت پیش‌تر بسته شده', 'وقتی مشتری تیکتی را می‌بندد که همان لحظه بسته شده است.', 'این تیکت قبلا بسته شده است.'),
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
            BotText::TicketClosed->value => self::message('بسته شدن تیکت', 'وقتی پشتیبانی تیکت مشتری را می‌بندد؛ دکمه‌های «امتیاز» و «مشاهده تیکت» زیر آن می‌آید.', '🔒 پشتیبانی تیکت ' . self::LRM . '#%ticket% («%subject%») را بست.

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
            BotText::GiftCodeTaken->value => self::message('کد استفاده‌شده', 'وقتی کد را کس دیگری پیش‌تر استفاده کرده است.', '❌ این کد قبلا استفاده شده است.'),
            BotText::GiftCodeYours->value => self::message('کد استفاده‌شده توسط خود مشتری', 'وقتی مشتری کدی را دوباره می‌فرستد که خودش پیش‌تر استفاده کرده است.', 'این کد را قبلا خودتان استفاده کرده‌اید.'),
            BotText::GiftCodeExpired->value => self::message('کد منقضی', 'وقتی مهلت استفاده از کد تمام شده است.', '⌛ مهلت استفاده از این کد تمام شده است.'),
            BotText::GiftCodeUnavailable->value => self::message('کد فعلا قابل استفاده نیست', 'وقتی جایزه کد همین الان داده نمی‌شود (مثلا سروری سرویس هدیه را تحویل نمی‌دهد)؛ کد برای مشتری می‌ماند.', '⚠️ این کد را الان نمی‌شود استفاده کرد: %reason%
کد هنوز معتبر است؛ کمی بعد دوباره بفرستید.', self::vars('reason')),
            BotText::GiftCodeWait->value => self::message('کد اشتباه زیاد', 'وقتی مشتری در یک ساعت کدهای اشتباه زیادی فرستاده است.', '⏳ کدهای اشتباه زیادی فرستاده‌اید؛ %minutes% دقیقه دیگر دوباره امتحان کنید.', self::vars('minutes')),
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
            BotText::WheelEmpty->value => self::message('گردونه بدون جایزه', 'وقتی گردونه جایزه‌ای ندارد، یا هیچ‌کدام از جایزه‌هایش الان به این مشتری نمی‌رسد (مثلا همه حجم یا زمان‌اند و او سرویس فعالی ندارد).', 'گردونه شانس فعلا جایزه‌ای برای شما ندارد؛ کمی بعد دوباره سر بزنید.'),
            BotText::WheelTooSoon->value => self::popup('هنوز نوبت نیست', 'اعلان وقتی مشتری پیش از رسیدن نوبتش «بچرخان» را می‌زند.', 'هنوز نوبت چرخش بعدی نرسیده است؛ %left% دیگر بچرخانید.', self::vars('left')),
            BotText::WheelChanged->value => self::popup('گردونه عوض شده', 'اعلان وقتی هزینه چرخش از وقتی مشتری صفحه گردونه را باز کرد عوض شده، یا «بچرخان» را از صفحه‌ای قدیمی می‌زند؛ گردونه نمی‌چرخد و هزینه‌ای کم نمی‌شود، و صفحه با هزینه فعلی دوباره نشان داده می‌شود.', 'صفحه گردونه قدیمی شده بود و گردونه نچرخید؛ هزینه فعلی را ببینید و اگر می‌خواهید، دوباره بچرخانید.'),
            BotText::WheelShort->value => self::message('موجودی کم برای چرخش', 'وقتی کیف پول مشتری هزینه چرخش را ندارد؛ دکمه افزایش موجودی زیر آن می‌آید.', '💰 موجودی کیف پول برای چرخش کافی نیست: هزینه هر چرخش %amount% است و %missing% کم دارید.', self::vars('amount', 'missing', amount: 'هزینه هر چرخش')),
            BotText::WheelSlice->value => self::part('خانه گردونه', 'بالای نتیجه چرخش، یک خط برای هر جایزه گردونه که گردونه رویش نایستاد.', '▫️ %prize%', self::vars('prize')),
            BotText::WheelSliceCurrent->value => self::part('خانه زیر نشانگر', 'بالای نتیجه چرخش، خط جایزه‌ای که گردونه رویش ایستاد.', '👉 <b>%prize%</b>', self::vars('prize')),
            BotText::WheelWon->value => self::message('برنده گردونه', 'وقتی گردونه روی جایزه‌ای می‌ایستد و جایزه داده می‌شود.', '🎉 <b>بردید: %prize%</b>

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
            BotText::WheelUnsure->value => self::message('جایزه در حال بررسی', 'وقتی گردونه روی جایزه حجم یا زمان ایستاد ولی سرور جواب نداد و معلوم نیست جایزه اضافه شده باشد؛ چرخش حساب می‌شود و نتیجه‌اش بعد از بررسی فرستاده می‌شود.', '⏳ گردونه روی «%prize%» ایستاد، ولی سرور هنوز جواب نداده است و معلوم نیست جایزه به سرویس شما اضافه شده باشد.

نتیجه را بعد از بررسی همین‌جا خبر می‌دهیم؛ اگر تا فردا خبری نشد، به پشتیبانی پیام بدهید.%turn%', self::vars('prize', 'turn')),
            BotText::PrizeAdded->value => self::message('جایزه بررسی و اضافه شد', 'بعد از بررسی جایزه گردونه یا قرعه‌کشی که سرور برایش جواب نداده بود، وقتی معلوم شد به سرویس اضافه شده است.', '✅ جایزه شما رسید: %extra% به سرویس <code>%client%</code> اضافه شده است.', self::vars('extra', 'client', extra: 'حجم یا زمانی که جایزه داد')),
            BotText::WheelNotAdded->value => self::message('جایزه بررسی شد و اضافه نشده بود', 'بعد از بررسی جایزه گردونه که سرور برایش جواب نداده بود، وقتی معلوم شد به سرویس اضافه نشده است؛ این چرخش حساب نمی‌شود.', '⚠️ جایزه گردونه شما («%prize%») به سرویس اضافه نشد.%refund%

این چرخش حساب نشد؛ می‌توانید دوباره بچرخانید.', self::vars('prize', 'refund')),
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
            BotText::TestUsed->value => self::message('اکانت تست گرفته شده', 'وقتی مشتری همه اکانت‌های تستی را که به او می‌رسد گرفته است و دیگر اکانت تستی به او نمی‌رسد؛ دکمه «خرید اشتراک» زیر آن می‌آید.', '🧪 شما قبلا اکانت تست گرفته‌اید. اگر از سرویس راضی بودید، یکی از پلن‌ها را انتخاب کنید.'),
            BotText::TestUsedUntil->value => self::message('اکانت تست بعدی', 'وقتی سهمیه اکانت تست مشتری در این دوره تمام شده است؛ زمانی که می‌تواند اکانت تست بعدی را بگیرد در آن است و دکمه «خرید اشتراک» زیر آن می‌آید.', '🧪 سهمیه اکانت تست شما فعلا تمام شده است؛ اکانت تست بعدی را از %next_test% می‌توانید بگیرید.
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
            BotText::TestDeliveredConfigs->value => self::message('تحویل اکانت تست با کانفیگ', 'بعد از ساخت اکانت تست، به جای «تحویل اکانت تست» وقتی «تحویل سرویس» سرور «کانفیگ» است؛ دکمه کد QR کانفیگ‌ها (وقتی ساخت کد QR روشن است) و «مشاهده سرویس» زیر آن. کانفیگی که فایل است فقط با نامش در متن می‌آید؛ خود فایل، و کد QR آن وقتی ساخت کد QR روشن است و متن فایل برای اسکن بیش از حد بلند نیست، پشت پیام فرستاده می‌شود.', '🧪 <b>اکانت تست رایگان شما آماده است</b>

👤 نام کاربری سرویس: <code>%client%</code>
' . self::RLM . '🇺🇳 لوکیشن: %server%
🗜️ حجم سرویس: %traffic%
📅 تاریخ اتمام: %expires%

📄 کانفیگ‌های اتصال:

%configs%

' . self::CONFIGS_HINT, self::vars(...self::CONFIGS_SERVICE), ['configs']),
            BotText::TestDeliveredCredentials->value => self::message('تحویل اکانت تست با نام کاربری و رمز', 'بعد از ساخت اکانت تست، به جای «تحویل اکانت تست» وقتی «تحویل سرویس» سرور «نام کاربری و رمز» است؛ دکمه «مشاهده سرویس» زیر آن. اگر نام کاربری و رمز از پنل خوانده نشد، «نام کاربری و رمز در دسترس نیست» به جای آن‌ها می‌آید.', '🧪 <b>اکانت تست رایگان شما آماده است</b>

🔖 سرویس: <code>%client%</code>
' . self::RLM . '🇺🇳 لوکیشن: %server%
🗜️ حجم سرویس: %traffic%
📅 تاریخ اتمام: %expires%

🔐 اطلاعات ورود:

%credentials%

💡 برای کپی، روی هر کدام بزنید.', self::vars(...self::CREDENTIALS_SERVICE), ['credentials']),
            BotText::TestUnsent->value => self::message('اکانت تست ارسال نشد', 'وقتی اکانت تست ساخته شد ولی پیام تحویل آن ارسال نشد؛ اکانت از سهمیه مشتری کم شده است و دکمه «مشاهده سرویس» زیر آن می‌آید.', '⚠️ اکانت تست شما ساخته شد ولی پیام آن فرستاده نشد؛ آن را با دکمه زیر ببینید.'),
            BotText::TestFailed->value => self::message('ساخت اکانت تست ناموفق', 'وقتی ساخت اکانت تست روی سرور ناموفق بود؛ چیزی از سهمیه مشتری کم نمی‌شود.', '⚠️ اکانت تست ساخته نشد؛ کمی بعد دوباره امتحان کنید.'),
            BotText::TestPlanName->value => self::part('نام سرویس اکانت تست', 'مقدار %plan% برای اکانت تست، که پلنی ندارد: در صفحه سرویس و پیام‌های لینک آن.', 'اکانت تست'),
        ];
    }

    /** @return array<string, Draft> */
    private static function loyalty(): array
    {
        return [
            BotText::LoyaltyTierLine->value => self::part('سطح وفاداری در کیف پول', 'زیر موجودی در صفحه کیف پول، برای مشتری‌ای که روی یکی از سطوح وفاداری است؛ بدون سطح، این خط نمی‌آید.', '

🏅 سطح شما: <b>%loyalty_tier%</b>%tier_climb%', self::vars('loyalty_tier', 'tier_climb', 'tier_discount', 'tier_cashback')),
            BotText::LoyaltyTierClimb->value => self::part('تا سطح بعدی', 'مقدار %tier_climb% کنار سطح مشتری، تا وقتی سطح بالاتری هست.', ' — %to_next_tier% تا سطح %next_tier%', self::vars('to_next_tier', 'next_tier')),
            BotText::LoyaltyNoTier->value => self::part('هنوز بدون سطح', 'زیر موجودی در صفحه کیف پول، برای مشتری‌ای که هنوز به اولین سطح وفاداری نرسیده است.', '

🏅 با %to_next_tier% خرید دیگر به سطح <b>%next_tier%</b> می‌رسید.', self::vars('to_next_tier', 'next_tier')),
            BotText::LoyaltyTierUp->value => self::message('رسیدن به سطح بالاتر', 'وقتی تحویل یک خرید، مشتری را به سطح وفاداری بالاتری می‌رساند.', '🎉 تبریک! سطح وفاداری شما به <b>%loyalty_tier%</b> رسید.
%tier_perks%', self::vars('loyalty_tier', 'tier_perks', 'tier_discount', 'tier_cashback'), ['loyalty_tier']),
            BotText::LoyaltyPerkDiscount->value => self::part('تخفیف سطح', 'یک خط از %tier_perks%، وقتی سطح تخفیف دارد.', '🏷 %tier_discount% تخفیف روی خریدهای شما', self::vars('tier_discount')),
            BotText::LoyaltyPerkCashback->value => self::part('کش‌بک سطح', 'یک خط از %tier_perks%، وقتی سطح کش‌بک اضافه دارد.', '💸 %tier_cashback% کش‌بک اضافه از هر پرداخت', self::vars('tier_cashback')),
            BotText::CashbackEarned->value => self::message('کش‌بک', 'وقتی سفارش تحویل شد و بخشی از مبلغش به عنوان کش‌بک به کیف پول مشتری برگشت.', '💸 کش‌بک سفارش ' . self::LRM . '#%order%: <b>%cashback_amount%</b> به کیف پول شما اضافه شد.
موجودی کیف پول: <b>%balance%</b>', self::vars('order', 'cashback_amount', 'balance'), ['cashback_amount']),
            BotText::CashbackTakenBack->value => self::part('کسر کش‌بک از مبلغ برگشتی', 'زیر پیام برگشت مبلغ به کیف پول، وقتی کش‌بک آن سفارش از مبلغ برگشتی کم شد.', '
💸 کش‌بکی که این سفارش گرفته بود (%cashback_amount%) از مبلغ برگشتی کم شد.', self::vars('cashback_amount')),
            BotText::PurchaseGifts->value => self::message('هدیه همراه خرید', 'وقتی هدیه یک سفارش (شارژ کیف پول یا کد تخفیف) با تحویل آن داده نشده بود و کمی بعد رسید؛ سرویس رایگان با پیام تحویل خودش می‌رسد.', '🎁 هدیه سفارش ' . self::LRM . '#%order% رسید:
%gift_lines%', self::vars('order', 'gift_lines'), ['gift_lines']),
            BotText::LotteryWon->value => self::message('برنده قرعه‌کشی شبانه', 'وقتی مشتری در قرعه‌کشی شبانه خریداران برنده می‌شود و جایزه‌اش داده می‌شود.', '🎉 تبریک! شما برنده قرعه‌کشی شبانه خریداران شدید.
🎁 جایزه شما: <b>%draw_prize%</b>', self::vars('draw_prize'), ['draw_prize']),
            BotText::LotteryUnsure->value => self::message('برنده قرعه‌کشی، جایزه در حال بررسی', 'وقتی مشتری در قرعه‌کشی شبانه برنده می‌شود ولی سرور جواب نداد و معلوم نیست جایزه به سرویسش اضافه شده باشد؛ نتیجه بعد از بررسی فرستاده می‌شود.', '🎉 تبریک! شما برنده قرعه‌کشی شبانه خریداران شدید.
🎁 جایزه شما: <b>%draw_prize%</b>

⏳ سرور هنوز جواب نداده است و معلوم نیست جایزه به سرویس شما اضافه شده باشد. نتیجه را بعد از بررسی همین‌جا خبر می‌دهیم؛ اگر تا فردا خبری نشد، به پشتیبانی پیام بدهید.', self::vars('draw_prize'), ['draw_prize']),
            BotText::LotteryNotAdded->value => self::message('جایزه قرعه‌کشی اضافه نشد', 'بعد از بررسی جایزه قرعه‌کشی که سرور برایش جواب نداده بود، وقتی معلوم شد به سرویس اضافه نشده است؛ پشتیبانی می‌تواند از صفحه سرویس اضافه‌اش کند.', '⚠️ جایزه قرعه‌کشی شما (<b>%draw_prize%</b>) به سرویس اضافه نشد. به پشتیبانی پیام بدهید تا اضافه‌اش کند.', self::vars('draw_prize'), ['draw_prize']),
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

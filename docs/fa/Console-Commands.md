[English](../Console-Commands.md)

<div dir="rtl" lang="fa">

# دستورهای کنسول

این صفحه برای کسی است که شل دارد: توسعه‌دهنده، یا فروشگاهی که هاستش ترمینال می‌دهد (cPanel › *Terminal*، یا SSH). فروشگاه
روی هاست اشتراکی به هیچ‌کدام از این دستورها نیاز ندارد؛ نصب‌کننده وب، تنظیمات پنل و Cron هاست همین کارها را انجام می‌دهند
([نصب](Installation.md))، و [به‌روزرسانی](Upgrading.md) می‌گوید برای نسخه تازه چه باید کرد.

دستور `php bin/console` فهرست دستورها را نشان می‌دهد و <code dir="ltr">php bin/console help &lt;command&gt;</code> گزینه‌های
هر کدام را. دستوری که در ترمینال یا Cron هاست اجرا شود با حساب شما اجرا می‌شود؛ پس اگر PHP با کاربر دیگری کار کند
(`mod_php` در Apache)، فایل‌هایی که دستور می‌سازد مال آن کاربر نیستند
([مالکیت فایل‌ها](Running-In-Production.md#مالکیت-فایل‌ها)).

| دستور | کاری که می‌کند |
|---|---|
| `schedule:run` | کارهای زمان‌بندی‌شده‌ای را که موعدشان رسیده اجرا می‌کند؛ همان دستوری که Cron صدا می‌زند ([زمان‌بند](Running-In-Production.md#زمان‌بند)). با <code dir="ltr">--force</code> همه کارها اجرا می‌شوند، موعدشان رسیده باشد یا نه |
| `bot:webhook:set` | برای همه ربات‌ها Webhook ثبت می‌کند، مثل «ثبت Webhook» در پنل: ربات اصلی در <code dir="ltr">APP_URL/webhooks/telegram/&lt;secret&gt;</code> و ربات هر نماینده در آدرس خودش. <code dir="ltr">--url</code> آدرس پایه دیگری می‌گیرد (آن هم با <code dir="ltr">https://</code>)؛ <code dir="ltr">--drop-pending</code> آپدیت‌هایی را که در این فاصله در صف مانده‌اند دور می‌ریزد |
| `bot:webhook:delete` | همه Webhookها را برمی‌دارد، مثل «برداشتن Webhook» در پنل. <code dir="ltr">--drop-pending</code> آپدیت‌های در صف را هم دور می‌ریزد |
| `bot:info` | مشخصات و وضعیت Webhook همه ربات‌ها را، همان‌طور که تلگرام می‌گوید، نشان می‌دهد |
| `bot:poll` | آپدیت‌های همه ربات‌ها را با هم و با long polling می‌گیرد و حدودا هر دقیقه زمان‌بند را هم اجرا می‌کند. برای توسعه‌دهنده‌هاست ([توسعه](Development.md))؛ فروشگاه روی هاست با Webhook کار می‌کند. <code dir="ltr">--watch</code> یک worker را زیر نظر دارد و هر وقت کد یا `config.php` عوض شود یا worker از کار بیفتد، دوباره راهش می‌اندازد؛ <code dir="ltr">--no-schedule</code> زمان‌بند را به Cron می‌سپارد؛ <code dir="ltr">--once</code> از هر ربات یک دسته می‌گیرد و تمام می‌شود؛ <code dir="ltr">--drop-pending</code> از آپدیت‌هایی که پیش از شروعش در صف بوده‌اند می‌گذرد |
| `panel:probe` | با کانکتور یک پنل VPN به آن وصل می‌شود و وضعیت، اینباندها و سرور اشتراکش را نشان می‌دهد؛ همان تست فرم افزودن سرور، از شل: <code dir="ltr">panel:probe 3x-ui &lt;url&gt; -t &lt;token&gt;</code>، یا <code dir="ltr">-u &lt;username&gt; -p &lt;password&gt;</code> (و اگر پنل 3x-ui یا vpn-ui ورود دومرحله‌ای دارد، <code dir="ltr">--totp &lt;secret&gt;</code>). <code dir="ltr">-k</code> برای گواهی self-signed بررسی TLS را کنار می‌گذارد. <code dir="ltr">--proxy socks5h://[user:password@]host[:port]</code> مثل «اتصال از طریق پراکسی SOCKS5» سرورها، از راه پراکسی به پنل می‌رسد (بدون پورت، 1080). بقیه کانکتورها هم همین‌طورند، مثلا <code dir="ltr">panel:probe pasarguard …</code>. Marzban، Zagros و VPN-UI فقط <code dir="ltr">-u</code> و <code dir="ltr">-p</code> می‌گیرند (<code dir="ltr">panel:probe marzban &lt;url&gt; -u &lt;username&gt; -p &lt;password&gt;</code>، <code dir="ltr">panel:probe zagros &lt;url&gt; -u &lt;username&gt; -p &lt;password&gt;</code>، <code dir="ltr">panel:probe vpn-ui https://host:2083/aX9k2m -u &lt;username&gt; -p &lt;password&gt;</code>)، که در VPN-UI باید مال یک سوپر ادمین باشد. این‌ها فقط <code dir="ltr">-t</code> می‌گیرند: Rebecca (<code dir="ltr">panel:probe rebecca &lt;url&gt; -t rk_…</code>)، Remnawave، بدون کلید دروازه (<code dir="ltr">panel:probe remnawave &lt;url&gt; -t eyJ…</code>)، NX-Panel (<code dir="ltr">panel:probe nxpanel &lt;url&gt; -t &lt;token&gt;</code>)، W-UI، که مسیر مخفی پنل هم در آدرسش می‌آید (<code dir="ltr">panel:probe w-ui https://vpn.example.com:2053/k3x9 -t &lt;token&gt;</code>)، و Hiddify Manager، که توکنش UUID ادمین است (<code dir="ltr">panel:probe hiddify https://panel.example.com/AdminPath -t &lt;UUID&gt;</code>)؛ ساعت پنل Hiddify تهران فرض می‌شود و «آدرس اشتراک» داده نمی‌شود، پس اگر پنل مسیر کاربرانش را نگوید، سرور اشتراکش خاموش نشان داده می‌شود. S-UI، F-UI و Guard هر دو راه را می‌پذیرند (<code dir="ltr">panel:probe s-ui https://panel.example.com:2095/app -t &lt;token&gt;</code>، <code dir="ltr">panel:probe f-ui https://panel.example.com:2095/app -t &lt;token&gt;</code>، <code dir="ltr">panel:probe guard https://panel.example.com -t &lt;key&gt;</code>)، و <code dir="ltr">-t</code> در Guard کلید API آن است. Marzneshin (`marzneshin`)، wg-easy (`wg-easy`) و IBSng (`ibsng`، با آدرس API آن) فقط <code dir="ltr">-u</code> و <code dir="ltr">-p</code> می‌گیرند، و Eylandoo (`eylandoo`)، WGDashboard (`wgdashboard`) و X-Panel (`x-panel`) فقط <code dir="ltr">-t</code>. برای پنلی که اینباند ندارد می‌گوید «None to pick from: a server on this panel is sold whole.»، و برای پنلی که لینک اشتراک ندارد، اینکه مشتری‌ها به جایش چه می‌گیرند: «This panel has none: customers get their configs.» (WGDashboard و wg-easy) یا «This panel has none: customers get a username and password.» (X-Panel و IBSng). «پنل سفارشی» را از اینجا نمی‌شود امتحان کرد: دستورهایش در پنل وب نوشته می‌شوند و «تست اتصال» و «آزمایش کامل» آن هم همان‌جاست ([پنل سفارشی](Custom-Panel.md)) |
| `import:run` | انتقال از ربات دیگر را از شل پیش می‌برد: <code dir="ltr">import:run &lt;id&gt;</code> (شماره انتقال، همان `id` در <code dir="ltr">GET /api/admin/imports</code>) داده‌ها را تا رسیدن به صفحه بررسی می‌خواند، یا اگر نوشتن در پنل مالک شروع شده باشد، تا آخر می‌نویسد. مثل پنل، هر قدم ۱۵ ثانیه است؛ بعد از هر قدم پیشرفت و در آخر گزارش را نشان می‌دهد. اگر قدم دیگری (از پنل، یا یک <code dir="ltr">import:run</code> دیگر) انتقال را در دست داشته باشد، یا پشتیبانی در حال بازگردانی یا نسخه‌ای در حال نصب باشد، حداکثر ۵ دقیقه منتظرش می‌ماند. خود صفحه بررسی فقط در پنل است. کد خروج ۰ یعنی به صفحه بررسی رسیده یا تمام شده، ۱ یعنی ناموفق یا لغو شده یا آنچه منتظرش بود تمام نشده، و ۲ یعنی چنین انتقالی نیست. پنل همین کار را با هر درخواست یک قدم انجام می‌دهد و فروشگاه هیچ‌وقت به این دستور نیاز ندارد ([انتقال از ربات دیگر](Importing.md)) |
| `db:rebuild` | مخصوص توسعه‌دهنده: دیتابیس را با `database/schema.php` ویرایش‌شده هماهنگ می‌کند؛ همه جدول‌ها از نو ساخته می‌شوند و ردیف‌ها از روی نام ستون‌ها منتقل می‌شوند. اول می‌پرسد، مگر با <code dir="ltr">--force</code>. در این مدت هیچ چیز نباید در دیتابیس بنویسد؛ پس اول دریافت آپدیت‌های ربات‌ها و زمان‌بند را متوقف کنید. فروشگاه نصب‌شده هیچ‌وقت آن را اجرا نمی‌کند: ارتقاهای هر نسخه دیتابیسش را به‌روز می‌کنند ([به‌روزرسانی](Upgrading.md#ارتقاهای-دیتابیس)) |

دستور `php bin/cron.php` همان <code dir="ltr">schedule:run --quiet</code> است، به شکل اسکریپتی که بعد از نامش چیزی نمی‌گیرد:
کار Cron برای هاستی که فرم *Cron Jobs* آن فقط اسکریپت PHP قبول می‌کند، و پنل خطش را آماده کپی می‌دهد
([اجرای زمان‌بند با دستور PHP](Installation.md#اجرای-زمان‌بند-با-دستور-php)). وقتی یک به‌روزرسانی در حال عوض کردن فایل‌های
فروشگاه است، بدون بارگذاری هیچ‌کدام از آن‌ها همان لحظه تمام می‌شود.

سه دستور `bot:webhook:set`، `bot:webhook:delete` و `bot:info` همه ربات‌های فروشگاه را یکی‌یکی و هر کدام را در فروشگاه خودش
پیش می‌برند: ربات اصلی، و ربات هر نماینده‌ای که نمایندگی‌اش برقرار است و رباتش را سپرده است. خطای یک ربات جلوی بقیه را
نمی‌گیرد، و نتیجه هر کدام چاپ می‌شود. در آدرس Webhook به جای بخش محرمانه `***` می‌آید، و در خطای هیچ دستوری، مثل لاگ، توکن
ربات نیست.

دستور `bot:poll` در شروع کار Webhookها را برمی‌دارد. اگر وسط کارش Webhook ثبت کنید متوقف می‌شود، چون تلگرام از آن به بعد به
Webhook می‌فرستد؛ ولی <code dir="ltr">--watch</code> دوباره راهش می‌اندازد و Webhookها باز برداشته می‌شوند. پس پیش از ثبت
Webhook، پولینگی را که با <code dir="ltr">--watch</code> اجرا شده کامل ببندید.

دستور `panel:probe` ردها و خطاها را با جمله‌های خود فرم افزودن سرور می‌گوید، یعنی به فارسی؛ بقیه خروجی دستورها انگلیسی است.

برای افزودن یک دستور، [افزودن قابلیت](Extending.md#دستور-کنسول) را ببینید.

</div>

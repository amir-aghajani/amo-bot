[English](../Console-Commands.md)

<div dir="rtl" lang="fa">

# دستورهای کنسول

این صفحه برای کسانی است که شل دارند: یک توسعه‌دهنده، یا فروشگاهی که هاستش ترمینال دارد (cPanel › *Terminal*، یا SSH).
فروشگاهی که روی هاست اشتراکی است به هیچ‌کدام از این دستورها نیاز ندارد: نصب‌کننده وب، تنظیمات پنل و Cron هاست کارشان را
انجام می‌دهند ([نصب](Installation.md))، و [به‌روزرسانی](Upgrading.md) می‌گوید به‌روزرسانی چه چیزهایی لازم دارد.

دستور `php bin/console` دستورها را فهرست می‌کند، و <code dir="ltr">php bin/console help &lt;command&gt;</code> گزینه‌های
هر کدام را نشان می‌دهد. دستوری که در ترمینال هاست یا از Cron آن اجرا شود، با اکانت شما اجرا می‌شود: جایی که PHP با کاربر
دیگری اجرا می‌شود (`mod_php` در Apache)، فایل‌هایی که این دستور می‌نویسد مال کاربر دیگری خواهند بود
([مالکیت فایل‌ها](Running-In-Production.md#مالکیت-فایل‌ها)).

| دستور | کاری که می‌کند |
|---|---|
| `schedule:run` | کارهای زمان‌بندی‌شده‌ای را که وقتشان رسیده اجرا می‌کند؛ همان دستور Cron ([زمان‌بند](Running-In-Production.md#زمان‌بند)). <code dir="ltr">--force</code> همه کارها را بدون توجه به فاصله زمانی‌شان اجرا می‌کند |
| `bot:webhook:set` | Webhook همه ربات‌ها را ثبت می‌کند: Webhook ربات اصلی در <code dir="ltr">APP_URL/webhooks/telegram/&lt;secret&gt;</code>، و Webhook هر نماینده در آدرسی مخصوص خودش؛ همان «ثبت Webhook» پنل. <code dir="ltr">--url</code> آدرس پایه عمومی دیگری به کار می‌برد (آن هم با <code dir="ltr">https://</code>)؛ <code dir="ltr">--drop-pending</code> پیام‌هایی را که در این فاصله در صف مانده‌اند دور می‌ریزد |
| `bot:webhook:delete` | Webhook همه ربات‌ها را برمی‌دارد؛ همان «برداشتن Webhook» پنل. <code dir="ltr">--drop-pending</code> پیام‌های در صف را دور می‌ریزد |
| `bot:info` | هویت و وضعیت Webhook همه ربات‌ها را، همان‌طور که تلگرام گزارش می‌دهد، نشان می‌دهد |
| `bot:poll` | پیام‌ها را با پولینگ (Long polling) برای همه ربات‌ها با هم دریافت می‌کند و تقریبا دقیقه‌ای یک بار زمان‌بند را اجرا می‌کند؛ راهی برای توسعه‌دهنده تا ربات‌ها را اجرا کند ([توسعه](Development.md))؛ فروشگاهی که روی هاست است با Webhook کار می‌کند. <code dir="ltr">--watch</code> یک worker را زیر نظر می‌گیرد و وقتی کد یا `config.php` تغییر کند یا worker کرش کند، دوباره راهش می‌اندازد؛ <code dir="ltr">--no-schedule</code> زمان‌بند را به Cron می‌سپارد؛ <code dir="ltr">--once</code> یک دسته از هر ربات می‌گیرد و متوقف می‌شود؛ <code dir="ltr">--drop-pending</code> پیام‌هایی را که پیش از شروعش در صف بوده‌اند نادیده می‌گیرد |
| `panel:probe` | از راه کانکتور یک پنل VPN به آن وصل می‌شود و وضعیت، اینباندها و سرور اشتراک آن را چاپ می‌کند؛ همان تست فرم افزودن سرور، از شل: <code dir="ltr">panel:probe 3x-ui &lt;url&gt; -t &lt;token&gt;</code>، یا <code dir="ltr">-u &lt;username&gt; -p &lt;password&gt;</code> (با <code dir="ltr">--totp &lt;secret&gt;</code> برای پنل 3x-ui با ورود دومرحله‌ای)؛ <code dir="ltr">-k</code> بررسی TLS را برای گواهی self-signed کنار می‌گذارد؛ <code dir="ltr">--proxy socks5h://[user:password@]host[:port]</code> از راه یک پراکسی SOCKS5 به پنل می‌رسد (اگر پورت را ننویسید، 1080)، همان‌طور که «اتصال از طریق پراکسی SOCKS5» یک سرور این کار را می‌کند. با هر کانکتوری کار می‌کند: <code dir="ltr">panel:probe pasarguard …</code>؛ Marzban فقط <code dir="ltr">-u</code> و <code dir="ltr">-p</code> را می‌گیرد (<code dir="ltr">panel:probe marzban &lt;url&gt; -u &lt;username&gt; -p &lt;password&gt;</code>)، و Rebecca فقط <code dir="ltr">-t</code> را (<code dir="ltr">panel:probe rebecca &lt;url&gt; -t rk_…</code>)، Remnawave هم فقط <code dir="ltr">-t</code> را، بدون کلید دروازه (<code dir="ltr">panel:probe remnawave &lt;url&gt; -t eyJ…</code>)، NX-Panel فقط <code dir="ltr">-t</code> را (<code dir="ltr">panel:probe nxpanel &lt;url&gt; -t &lt;token&gt;</code>)، Hiddify Manager فقط <code dir="ltr">-t</code> را، همان UUID ادمین، با ساعت پنل روی تهران و بدون «آدرس اشتراک»، پس پنلی که مسیر کاربرانش را نمی‌گوید سرور اشتراکش را خاموش نشان می‌دهد (<code dir="ltr">panel:probe hiddify https://panel.example.com/AdminPath -t &lt;UUID&gt;</code>)، S-UI هر دو راه را (<code dir="ltr">panel:probe s-ui https://panel.example.com:2095/app -t &lt;token&gt;</code>)، و Guard هم هر دو راه را، با <code dir="ltr">-t</code> برای کلید API آن (<code dir="ltr">panel:probe guard https://panel.example.com -t &lt;key&gt;</code>). «پنل سفارشی» این‌طور امتحان نمی‌شود: دستورهایش در پنل وب نوشته می‌شوند، که «تست اتصال» و «آزمایش کامل» آن هم همان‌جاست ([پنل سفارشی](Custom-Panel.md)) |
| `import:run` | یک انتقال از ربات دیگر را از شل پیش می‌برد: <code dir="ltr">import:run &lt;id&gt;</code> (شماره انتقال، همان `id` در <code dir="ltr">GET /api/admin/imports</code>) آن را تا صفحه بررسی می‌خواند، یا — وقتی در پنل مالک شروع شده — تا آخر می‌نویسد، هر قدم ۱۵ ثانیه، همان‌طور که پنل پیش می‌برد، و بعد از هر قدم پیشرفت و در پایان گزارشش را چاپ می‌کند. تا وقتی قدم دیگری (مال پنل، یا یک <code dir="ltr">import:run</code> دیگر) انتقال را در دست دارد، حداکثر ۵ دقیقه منتظرش می‌ماند. صفحه بررسی مال پنل است. کد خروج ۰ در صفحه بررسی یا پایان کار، ۱ وقتی ناموفق یا لغو شده یا قدم دیگری هنوز آن را در دست دارد، و ۲ برای انتقالی که نیست. پنل همین کار را با هر درخواست یک قدم انجام می‌دهد؛ فروشگاه هرگز به آن نیاز ندارد ([انتقال از ربات دیگر](Importing.md)) |
| `db:rebuild` | مخصوص توسعه‌دهنده: دیتابیس را با `database/schema.php` ویرایش‌شده هماهنگ می‌کند؛ همه جدول‌ها از نو ساخته می‌شوند و ردیف‌هایشان بر اساس نام ستون منتقل می‌شوند. اول می‌پرسد؛ با <code dir="ltr">--force</code> نمی‌پرسد. در این مدت هیچ چیز نباید در دیتابیس بنویسد: اول دریافت پیام‌های ربات‌ها و زمان‌بند را متوقف کنید. فروشگاه نصب‌شده هرگز آن را اجرا نمی‌کند: ارتقاهای هر نسخه دیتابیس آن را به‌روز می‌کنند ([به‌روزرسانی](Upgrading.md#ارتقاهای-دیتابیس)) |

دستورهای `bot:webhook:set`، `bot:webhook:delete` و `bot:info` همه ربات‌هایی را که فروشگاه اداره می‌کند یکی‌یکی طی
می‌کنند: ربات اصلی، و ربات هر نماینده‌ای که نمایندگی‌اش برقرار است و رباتش را به فروشگاه سپرده است، هر کدام در فروشگاه
خودش. خطای یک ربات جلوی نوبت بقیه را نمی‌گیرد، و نتیجه هر کدام چاپ می‌شود.

دستور `bot:poll` هنگام شروع، Webhookها را برمی‌دارد. ثبت Webhookها در حالی که در حال اجراست آن را متوقف می‌کند (آن‌وقت
تلگرام به Webhook می‌فرستد)، اما <code dir="ltr">--watch</code> دوباره راهش می‌اندازد و دوباره آن‌ها را برمی‌دارد: پیش از
آن، پولینگی را که با <code dir="ltr">--watch</code> زیر نظر است کامل متوقف کنید.

دستور `panel:probe` رد شدن یا خطا را با همان کلمات خود فرم افزودن سرور می‌گوید، یعنی به فارسی، همان‌طور که پنل
می‌گوید؛ بقیه چیزهایی که دستورها چاپ می‌کنند انگلیسی است.

افزودن یک دستور: [افزودن قابلیت](Extending.md#دستور-کنسول).

</div>

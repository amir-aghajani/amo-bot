[English](../Development.md)

<div dir="rtl" lang="fa">

# توسعه

برای کار روی خود AmoBot: چه لازم دارید، چطور روی سیستم خودتان اجرایش کنید، بررسی‌ها، و اینکه هر چیز کجاست. اول
[معماری](Architecture.md) را برای نقشه کلی بخوانید و [قراردادهای کد](Conventions.md) را برای شیوه نوشتن کد. قاعده‌های هر بخش
در صفحه ساختار داخلی خودش و در docblock کلاس‌هایش است.

## فناوری‌ها

| بخش | انتخاب |
|---|---|
| HTTP | [Slim 4](https://www.slimframework.com/) (PSR-7/15) و [PHP-DI](https://php-di.org/) |
| پنل‌ها | React 19، Vite، TypeScript، Tailwind 4 و shadcn/ui؛ پنل مدیریت و پنل نمایندگی در یک پروژه‌اند که به فایل‌های استاتیک بیلد می‌شود و با فید تغییرات (change feed) زنده به‌روز می‌ماند. مینی‌اپ تلگرام فروشگاه‌ها صفحه سوم همین پروژه است که جدا بیلد می‌شود |
| API | فقط JSON (<code dir="ltr">/api/admin</code> برای مالک فروشگاه، <code dir="ltr">/api/agent</code> برای نماینده، <code dir="ltr">/api/store/v1</code> برای وب‌سایت‌ها و مینی‌اپ‌های فروشگاه‌ها)، با توضیح OpenAPI 3 در `resources/api/openapi.yaml`: تست‌ها هر درخواست و پاسخ را با آن می‌سنجند، و نوع‌های TypeScript پنل‌ها از روی آن ساخته می‌شوند |
| دیتابیس | MySQL / MariaDB از راه Eloquent (`illuminate/database`)، پشت یک لایه درایور؛ SQLite برای تست‌ها |
| CLI | Symfony Console (`php bin/console`) |
| HTTP خروجی | Guzzle: پنل‌های VPN، تلگرام، سرویس‌دهنده‌های OpenID، Cloudflare |
| ایمیل | symfony/mailer، و API سرویس Resend |
| YAML | کتابخانه symfony/yaml، برای وقتی که توضیح API یک پنل با YAML نوشته شده و «ساخت خودکار» در «پنل سفارشی» باید آن را بخواند ([درایورها](Drivers.md#کانکتور-پنل-vpn)) |
| ورود | firebase/php-jwt (OpenID Connect)، و TOTP خود برنامه |
| لاگ | Monolog → <code dir="ltr">storage/logs/</code>، با حذف اطلاعات محرمانه از خط‌هایی که خود برنامه می‌نویسد (فایل `php-errors.log` خود PHP پاک‌سازی نمی‌شود) |
| کیفیت | PHPUnit 11، PHPStan (سطح ۶، و کد مرده: shipmonk/dead-code-detector)، PHP-CS-Fixer (PER-CS 2)؛ TypeScript، oxlint، knip، Prettier، Vitest |

## پیش‌نیازها

- نسخه 8.3.36، 8.4.27 یا 8.5.12 از PHP، یا جدیدتر در همان شاخه، با افزونه‌های صفحه [نصب](Installation.md#پیش‌نیازها)
  (XAMPP افزونه GD را دارد؛ در `php.ini` آن، خط `extension=gd` را از کامنت دربیاورید)، به‌علاوه `pdo_sqlite` برای تست‌ها. و
  Composer.
- دیتابیس MySQL یا MariaDB برای فروشگاه محلی (XAMPP کافی است). تست‌ها هیچ‌کدام را نمی‌خواهند: روی SQLite و در حافظه اجرا
  می‌شوند.
- نسخه 22.12 یا جدیدتر Node، و pnpm 12؛ فقط برای کار روی پنل‌ها، چون نسخه‌های منتشرشده آن‌ها را بیلدشده دارند. نسخه pnpm در
  `package.json` نوشته شده، و اگر Corepack روشن باشد (`corepack enable`) همان نسخه اجرا می‌شود.

## اجرای محلی

```bash
composer install
pnpm install && pnpm build       # the panels -> public/admin, public/agent, public/assets; the mini app -> public/app
composer serve                   # the API on http://127.0.0.1:8080 (php -S); /admin/, /agent/ and /app/ are the last build
```

آدرس <code dir="ltr">http://127.0.0.1:8080/</code> را باز کنید: به پنل مدیریت می‌رود، که تا وقتی فروشگاه نصب نشده
نصب‌کننده وب را شروع می‌کند ([نصب‌کننده وب](Installation.md#نصب‌کننده-وب))، درست مثل روی هاست.

برای کار روی پنل‌ها، `pnpm dev` را کنار `composer serve` اجرا کنید و <code dir="ltr">http://127.0.0.1:5173/admin/</code> (پنل
مدیریت) یا <code dir="ltr">http://127.0.0.1:5173/agent/</code> (پنل نمایندگی) را باز کنید. تغییرها خودشان دیده می‌شوند (hot
reload) و درخواست‌های <code dir="ltr">/api</code> به PHP می‌روند. آدرس‌های
<code dir="ltr">http://127.0.0.1:8080/admin/</code> و <code dir="ltr">/agent/</code> همیشه آخرین `pnpm build` را نشان
می‌دهند. این دستور هر دو بیلد را می‌گیرد: اول `vite build` برای پنل‌ها، بعد `vite build --mode app` برای مینی‌اپ. پنل مدیریت
فروشگاهی را که نشان می‌دهد در آدرسش نگه می‌دارد: <code dir="ltr">/admin/s/&lt;id&gt;/…</code> فروشگاه یک نماینده است. نماینده
فقط با لینک یک‌بارمصرفی وارد می‌شود که ربات اصلی به او می‌دهد («نمایندگی» › «🔐 ورود به پنل»)؛ کد این لینک در
<code dir="ltr">#fragment</code> آدرس است، که به لاگ هیچ سروری نمی‌رسد.

برای ربات، توکنی از @BotFather بگیرید و در «تنظیمات پنل › ربات تلگرام» بگذارید (یا `'TELEGRAM_BOT_TOKEN'` را در `config.php`
بنویسید)، بعد:

```bash
php bin/console bot:poll --watch -v # long polling for every bot; restarts on code changes; runs the scheduler too
php bin/console bot:info            # every bot's identity and webhook state
```

روش Long polling آدرس عمومی نمی‌خواهد و برای همین به درد سیستم توسعه‌دهنده می‌خورد؛ فروشگاه روی هاست با Webhook کار می‌کند
([دریافت پیام‌های ربات](Running-In-Production.md#دریافت-پیام‌های-ربات)). دستور `bot:poll` قفلی نگه می‌دارد، پس نمی‌شود دو تا از
آن را با هم اجرا کرد. در Windows، وقتی یک shell پس‌زمینه را می‌بندید ممکن است `php.exe` زیر آن با کد قدیمی باز بماند؛ از روی
خط فرمانش پیدایش کنید و متوقفش کنید.

## امتحان کردن مینی‌اپ

مینی‌اپ فروشگاه در <code dir="ltr">/app/{its key}/</code> است، همان آدرسی که بخش «مینی‌اپ تلگرام» پنل نشان می‌دهد. با `pnpm dev`
تغییرها خودشان دیده می‌شوند (<code dir="ltr">http://127.0.0.1:5173/app/{key}/</code>)، و `composer serve` آخرین `pnpm build` را
نشان می‌دهد (<code dir="ltr">http://127.0.0.1:8080/app/…</code>).

- **در مرورگر** داده ورود تلگرام در کار نیست، پس مینی‌اپ کسی را وارد نمی‌کند و می‌گوید از ربات بازش کنید. صفحه‌هایش را در
  «پیش‌نمایش» پنل ببینید: خود مینی‌اپ، همان‌طور که یکی از مشتری‌های فروشگاه می‌بیندش، فقط برای دیدن
  ([مینی‌اپ تلگرام](Mini-App.md#پیش‌نمایش)). هیچ تستی این صفحه‌ها را رندر نمی‌کند ([تست](Testing.md#پنل‌ها)).
- **در تلگرام**: تلگرام مینی‌اپ را فقط از آدرس https باز می‌کند و داده ورودش را با توکن ربات امضا می‌کند. از ربات آزمایشی
  خودتان استفاده کنید، نه ربات یک فروشگاه واقعی، چون روشن کردن مینی‌اپ دکمه منوی همان ربات را عوض می‌کند. `composer serve` را
  با یک تونل https (هر سرویسی که خواستید) در دسترس بگذارید، آدرس تونل را `APP_URL` کنید («تنظیمات پنل › برنامه»)، `pnpm build` را
  اجرا کنید و مینی‌اپ را در «مینی‌اپ تلگرام» روشن کنید. دکمه منوی ربات، کنار جای نوشتن پیام، بازش می‌کند (یا
  «📱 اپلیکیشن فروشگاه» در منوی اصلی، اگر منو شیشه‌ای است). بعد از هر تغییر دوباره `pnpm build` بگیرید و مینی‌اپ را از نو باز
  کنید. کارتان که تمام شد `APP_URL` را برگردانید؛ دفعه بعد که تنظیمات مینی‌اپ ذخیره شود، اگر مینی‌اپ باز نشود دکمه منو هم
  برداشته می‌شود.

## بررسی‌ها

```bash
composer check      # code style (dry run) + PHPStan (level 6, and dead code) + the PHP tests
composer fix        # apply the code style (PER-CS 2)
composer test       # the PHP tests alone
composer analyse    # PHPStan alone
pnpm check          # the panels: API types + settings index current + typecheck + oxlint + knip + prettier + tests
pnpm format         # prettier: import order, Tailwind's class order
pnpm api:types      # regenerate the panels' API types after changing resources/api/openapi.yaml
pnpm settings:index # regenerate the settings search's index (the panels' and the bot's) after changing a settings section
php scripts/docs.php          # regenerate the documentation's generated pages
php scripts/docs.php --check  # the documentation current, and every link between its pages leading somewhere
```

پیش از هر Pull request اجرایشان کنید؛ CI هم همه را اجرا می‌کند ([تست](Testing.md)). اگر فقط می‌خواهید سبک چند فایل را درست
کنید، پیکربندی را هم کنارشان بدهید:
<code dir="ltr">vendor/bin/php-cs-fixer fix --config=.php-cs-fixer.php &lt;paths&gt;</code>.

تست‌های PHP در یک پروسه چند دقیقه طول می‌کشند و در هشت پروسه کنار هم خیلی کمتر
([اجرای تکه‌تکه](Testing.md#اجرای-تکه‌تکه)). PHPStan جز قاعده‌های خودش سه چیز دیگر را هم می‌سنجد: کد مرده (چیزی که فقط تست‌ها
صدایش می‌زنند هم مرده حساب می‌شود)، متدهای کوئری که Eloquent رد می‌کند به builder، و الگویی که به <code dir="ltr">$</code> ختم
می‌شود ([قراردادهای کد](Conventions.md#خواندن-ورودی)).

هر چیز ساخته‌شده همراه منبعش commit می‌شود و تا وقتی کهنه است یکی از بررسی‌ها رد می‌شود: نوع‌های API و صفحه‌های مرجع مستندات بعد از
تغییر `openapi.yaml`، و دو فهرست جستجوی تنظیمات (یکی برای پنل‌ها، یکی برای ربات) بعد از تغییر متن‌های یک بخش تنظیمات
([افزودن قابلیت](Extending.md#تنظیم)).

## ساختار پروژه

```text
app/
  Core/            framework glue: Application, config.php, the database (schema, upgrades, change feed, drivers), the
                   HTTP kernel and its own endpoints (/api/app, /health, /cron), drivers and forms, mail, captcha,
                   security, sessions, logging, scheduling, files and locks
  Console/         bin/console's kernel and commands
  Modules/         one folder per domain (Controllers/ or Api/, Models/, Services/, …) — which modules each may name is
                   tests/Unit/Core/LayersTest's MODULES map
    Accounts       customers' sign-in on a website or the mini app, and their accounts: sessions, OpenID Connect, email,
                   two-factor, Telegram's launch data, ways in, merging
    Admin          the panels' JSON API (/api/admin, /api/agent) and the dashboard
    Agency         resellers: requests, levels (a price per GB), credit, their own bots and the traffic they sell
    Auth           the panels' sign-in: the owner's login and its recovery, an agent's one-time link, the throttle;
                   who acts — a principal, an Actor
    Backups        the shop's backup: made, sent to the report group, read and restored
    Bots           the bots, and whose shop the code works in
    Catalog        plans, their categories, which servers can sell them
    Discounts      discount codes, timed sales, loyalty tiers, a customer's own discount
    Imports        another bot's shop brought into the main shop: its backup or database read, reviewed, written;
                   the migrators (Faoxima, MirzaBot)
    Installer      the web installer's API (/api/install)
    Metering       pay as you go: usage read from the panels, charged to the wallets, gathered into a month's order
    Notifications  what the shop tells a customer: kept for their website, sent to Telegram or by email
    Orders         the order's lifecycle
    Payments       gateways (wallet, card-to-card, CubePay, Zarinpal, AtlasPay, AbanGateway, AqayePardakht, Variza,
                   Bluepal, Rialit, Rikhtam's crypto, NOWPayments, Zibal, NextPay, BitPay.ir, Vandar, PayPing,
                   PayStar, OxaPay, Crypto Pay, CoinPayments, Telegram Stars, a coin straight to the owner's wallet on
                   TON, TRON or BNB Smart Chain, and "outside": money support took for an order it made),
                   the bank deposits that approve card payments (ForApp, Rikhtam), the checkout, the settlement
    Providers      the VPN panels: the contract, 3X-UI, PasarGuard, HMPanel, Marzban, Rebecca, Remnawave, NX-Panel,
                   Hiddify Manager, S-UI, Guard, Zagros, F-UI, W-UI, VPN-UI, Marzneshin, Eylandoo, WGDashboard,
                   wg-easy, X-Panel, IBSng and the custom panel (the owner's
                   recipe), servers and inbounds
    Rates          exchange rates: their sources, the spike guard, prices in a currency
    Referrals      invite links and commissions
    Reviews        customers' reviews of the shop: written on its website, decided by support
    Rewards        cashback, gift codes, gifts with a purchase, the lucky wheel, the nightly draw
    Settings       the settings table, and the settings screens of config.php and the bot
    Store          the Store API (/api/store/v1) the shops' websites and mini apps call, and the mini apps' settings
    Subscriptions  services on the panels: provisioning, renewal, sync, moves, grants, reminders
    Support        support tickets
    Telegram       the Bot API client, the update dispatcher, handlers, keyboards, texts, broadcasts, the report group
    Tutorials      «آموزش»: devices, their guides, the guides' pictures and files
    Updates        the owner's one-press update from a signed GitHub release
    Users          customers, the wallet ledger, customer groups, pictures
  Support/         helpers: input, validation, money, prices (how a customer reads one), time (the shop's clock,
                   Jalali months), Persian, traffic, requirements
bootstrap/         app.php (boot), container.php (the DI definitions and the driver registries), schedule.php (the tasks)
config/            config.php's settings made into the app's parts
database/          schema.php (every table) and upgrades/ (a release's changes for installed shops — see Database)
docs/              this documentation
phpstan/           the project's own PHPStan extensions: Eloquent's forwarded query methods, what the dead-code check
                   counts as used (the container's entries, the routes, the models' relations something reads), and the
                   rule on patterns that end at `$` (see Conventions)
public/            the web root: index.php, .htaccess, the built panels (admin/, agent/, assets/) and mini app (app/)
resources/         panel/ (the panels' and the mini app's React source), api/openapi.yaml (the API's description), assets/
routes/            web.php, api.php, webhooks.php, bot.php
scripts/           release.php and release-key.php, docs.php, api-types.mjs, settings-index.mjs, timezones.php
storage/           logs, cache, sessions, uploads, installed.lock
tests/             PHPUnit: Feature/, Unit/, the fakes and the fixtures
```

پنل‌ها یک پروژه React هستند (`resources/panel`، با Vite، TypeScript، Tailwind 4 و shadcn/ui). اپ مالک و اپ نماینده
(`src/apps/admin`، `src/apps/agent`) روی صفحه‌هایی سوارند که هر دو دارند (`src/pages`)، با کامپوننت‌های مشترک
(`src/components`) و کتابخانه‌ها (`src/lib`). یک `vite build` هر دو پنل و فایل‌های مشترکشان را می‌سازد. مینی‌اپ تلگرام فروشگاه‌ها
(`src/apps/app`) جدا، با `vite build --mode app`، در `public/app` بیلد می‌شود
([ساختار داخلی: مینی‌اپ](Internals-Mini-App.md)).

برای اضافه کردن چیزی تازه: [افزودن قابلیت](Extending.md)، [درایورها](Drivers.md).

</div>

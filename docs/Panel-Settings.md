[فارسی](fa/Panel-Settings.md)

# Panel settings

«تنظیمات» at the foot of the sidebar › «تنظیمات پنل», the owner's: the installation's own settings — what `config.php`
keeps ([Configuration](Configuration.md)) —, your login, the backups, the import from another bot, the scheduled tasks'
times and AmoBot's own update. Each section is a page of its own, and each card on it is saved on its own («زمان‌بندی
کارها» saves its page whole). An agent's «تنظیمات پنل» has two sections alone: «ظاهر», and «پشتیبان‌گیری» for their own
shop's backups.

**A secret** — a token, a password, a key — is never shown back: its field shows a hint of it (a token's last four
characters, or dots alone for a password or a short secret) and says «خالی بماند، همان مقدار ذخیره‌شده می‌ماند.»: left
blank, it stays. «پاک کردن مقدار ذخیره‌شده» clears one that may be empty; a required one has no such button: type the new
one. A secret kept for an address must be typed again when the address moves, so it is never sent somewhere new.

**A text setting** of one line — here, as in the bot's, the website's and the mini app's settings and a server's or a
payment method's fields — refuses control characters and line breaks; one of a few lines allows only line breaks and
tabs.

**A setting changed elsewhere meanwhile** — in the bot's «🧰 تنظیمات پنل», in another tab — is never saved over unsaid. A
card you have not touched shows the new value within seconds. On one you are editing, a note says how many settings
changed, with three buttons ([The panels](Panels.md#live-and-safe-to-leave)):

- «دیدن مقدار تازه» shows the new values in the card's own fields, and «دیدن مقدار خودم» brings yours back;
- «نگه داشتن مقدار تازه» keeps the other change and drops yours;
- «ذخیره مقدار خودم» saves yours over it.

A line of `config.php` you edit by hand is seen when the page is next read, or when you save.

**While the web server may not write `config.php`**, the page says so in red and saves nothing: give the file (and the
app's folder) write permission in the host's File Manager — or edit the file by hand meanwhile.

## The Telegram bot

«ربات تلگرام», card «ربات اصلی» — the main bot, whichever shop is open:

- **«توکن ربات اصلی»** — from @BotFather (`/newbot`, or `/token` for an existing bot). A save checks only its shape;
  **«بررسی توکن»** asks Telegram who it is and fills **«نام کاربری ربات اصلی»** (without @) — press it, then save: the
  report group's link and the referral links need the @username.
- Under «تنظیمات پیشرفته»: «آدرس API تلگرام» (`https://api.telegram.org`; another for a local Bot API server or a
  mirror — no username or password in it, no `?` or `#`; the address that answers itself, since no Telegram call follows
  a redirect), «تایم‌اوت long polling (ثانیه)» (1 to 60, polling only), and
  «رمز Webhook» (the secret part of the webhook's address; «تولید رمز تازه»).
- **Moving «آدرس API تلگرام» elsewhere** — another scheme, host or port — sends every bot's token there from then on,
  the agents' bots' too. So the save asks two things, which the card says before you press it: the main bot's token
  typed again (the one kept never goes to a new address by itself), and **«رمز عبور فعلی پنل»**, your panel login's
  password — a wrong one counts as a failed sign-in to the panel, as on «ورود به پنل». A save that keeps its scheme,
  host and port asks neither.

A new token reaches a bot on webhooks with its next update. **Another bot's token, or a new webhook secret, needs the
webhooks set again** on the card below; the card's description says so after a save.

Card **«دریافت پیام‌ها»** — how every bot, the main one and the agents', gets its updates
([Running in production](Running-In-Production.md#how-the-bot-receives-updates)): «Webhook», «پولینگ» (a poller
answered in the last two minutes) or «مشکل دارد» (neither: the bots get no messages).

- **«ثبت Webhook»** («ثبت دوباره Webhook») — asks first, then puts every bot on webhooks at `APP_URL`: Telegram sends
  updates straight to the shop, nothing has to run on the host — the way a shop runs. A poller running stops.
  Telegram takes webhooks only on **https**: with an `APP_URL` on http the button is held.
- **«برداشتن Webhook»** — asks first, then takes every bot off webhooks: «Webhook برداشته شد؛ ربات تا Webhook دوباره
  ثبت نشود پیامی روی هاست نمی‌گیرد: در همین کارت «ثبت Webhook» را بزنید.» A shop on a host gets nothing until
  «ثبت Webhook» is pressed again (only a developer's machine, running the poller, receives updates without one —
  [Console commands](Console-Commands.md)). Taken off, every agent's bot forgets its webhook secret — one that is off,
  or has no token, too —, so the next registration of each gives it a new one: the way to renew them, after making the
  main bot's new «رمز Webhook» above. A running bot whose take-down Telegram refused keeps its secret («ثبت Webhook»
  puts it right), and a plain «ثبت دوباره Webhook» keeps them all. Meanwhile Telegram keeps the bots' messages and
  delivers them once the webhooks are registered again.

Each bot's outcome is said on its own line — the main bot's token refused, an agent's (they send a new one from the main
bot's «ربات من»), another program polling the same bot, Telegram out of reach.

## Database

«دیتابیس» — MySQL or MariaDB: «هاست» (`localhost` on shared hosting), «پورت» (3306), «نام دیتابیس», «نام کاربری», «رمز
عبور», and under «تنظیمات پیشرفته» «سوکت» (instead of host and port; empty on shared hosting) and «پیشوند جدول‌ها»
(only for a database shared with other apps — never change it after installing). «تست اتصال» tries them; **a save tries
them first and changes nothing if the database does not answer**, saying why — the user or password refused, no access,
no such database, the server out of reach, a server older than MySQL 5.7.8 / MariaDB 10.3. The password must be typed
again when the host, port or socket changes.

Moving to another database copies nothing: the new one must hold the shop's data already
([Backups](Backups.md#without-the-panel)).

## The app

«برنامه»:

- **«نام برنامه»** — the shop's name, 64 characters at most: in the panels' page titles, the bot's messages and the
  main shop's emails.
- **«آدرس سایت»** — `APP_URL`, where the shop is reached (with its sub-folder, no `/` at its end; no username or
  password in it, no `?` or `#`): the webhooks, the cron address, an agent's login link and the websites' API address are
  built on it. **Changing it, set the webhooks again**, and copy the cron line again («پیشرفته»).
- **«منطقه زمانی»** — the zone every date and time is shown in: the panels, the bot, the dashboard's days, the log.
  Changing it moves nothing kept.
- **«حالت Debug»** (off) — the details of a server error, but only to a request from the server itself; your browser
  never sees them. For finding a fault, then off.

## Email

«ایمیل» — how the shop's email goes out: website sign-up codes and password resets (every shop's website), and the
notices of customers Telegram cannot reach. Card «ارسال ایمیل», **«روش ارسال»**:

| Choice | What it needs |
|---|---|
| «خاموش» (default) | Nothing — no email sign-up on any website, no reset code, no notice by email |
| «SMTP» | An email account on a mail server (a cPanel *Email Account*): «سرور SMTP» (`mail.example.com`), «پورت» (587 STARTTLS, 465 SSL, 25 none), «رمزنگاری اتصال», «نام کاربری» (usually the whole address) and «رمز عبور» — typed again when the server, port, encryption or username change |
| «ایمیل خود هاست» | The host's own mail (PHP's `sendmail_path`) — the host must have set it up |
| «Resend» | resend.com: its «کلید API» (`re_…`), and the sender's domain verified there |

Then **«ایمیل فرستنده»** — an account of that SMTP server, an address of the host's domain, or of a domain verified in
Resend — and «نام فرستنده» (empty: each shop's name — the app's for the main shop, the bot's for an agent's). Card
**«ارسال ایمیل تست»** sends a short email with the saved settings to an address you type: check the inbox, and the
spam folder.

## SMS

«پیامک» — how the shop sends one-time codes by SMS: the codes of a website's sign-in by phone number («ورود با شماره
موبایل», [Website](Website.md)) — the main shop's website, and the agents' while you allow it. Card «ارسال پیامک»,
**«روش ارسال»**:

| Choice | What it needs |
|---|---|
| «خاموش» (default) | Nothing — no sign-in by phone number on any website |
| «IPPanel (ای‌پی پنل)» | An IPPanel account: «کلید دسترسی» (made in its panel's «توسعه‌دهندگان ← کلیدهای دسترسی»), «شماره فرستنده» (one of the account's lines: `3000505` or `+983000505`), «کد الگو» (a pattern approved there) and «نام متغیر کد» (`code` for a pattern's `%code%`); under «تنظیمات پیشرفته» «آدرس API» (`https://edge.ippanel.com/v1`) — the key typed again when it moves |

Then the switch **«سایت نماینده‌ها هم بتوانند کد ورود پیامکی بفرستند»** (off): agents' websites may send sign-in codes
too — every SMS, whichever shop's website asked for it, is paid from your one account. Card **«ارسال پیامک آزمایشی»**
sends a test code with the saved settings, through the same pattern, to a mobile number you type, and shows the code
sent; while a way is saved it shows «اعتبار حساب» (IPPanel's, in Rial), asked of IPPanel with the saved key — a key it
refuses says so there. Setting IPPanel up: [SMS](Sms.md).

## The panel's login

«ورود به پنل» — your username (2 to 64 characters: Latin letters, digits, `. _ @ -`) and password (8 characters at least,
72 bytes at most — 36 Persian letters), with **«رمز عبور فعلی»** asked first; a new password left empty keeps the old
one. Saving signs every other browser out; this one stays. It also lets go of every Telegram account linked in
«مدیریت از ربات» below, with its bot admin role (one you set by hand too, since an admin of the main bot has your
access in its «⚙️ مدیریت») — link them again afterwards. A wrong current password counts as a failed sign-in. Lost it: the
sign-in page's «رمز را فراموش کرده‌اید؟» ([the panel's login](Running-In-Production.md#the-panels-login)), which lets
the linked accounts go too.

Card **«مدیریت از ربات»** — your own Telegram accounts, which manage the shop from the main bot's private chat as this
login does the panel: «⚙️ مدیریت» or `/admin` opens every section of the panel there, in any shop, as the bot's menus
([Managing the shop from the bot](Bot-Management.md)).

- **The accounts linked**, each with its name, handle and Telegram id, and «برداشتن» (asked first): from its next message
  it is the owner no more, and the bot's admin role its link gave it goes too — an account that was the bot's admin
  before keeps it. Five stay linked at most; a sixth ends the oldest one's link, and the role it gave.
- **«ساخت لینک»** — asks the panel's password first, in place («رمز عبور فعلی», then «ساخت لینک» again, or «انصراف»; a
  wrong one is said under the field and counts as a failed sign-in). Then a one-time link to the main bot, shown once
  with «کپی لینک» and «باز کردن در تلگرام»: open it from the Telegram account that should be the owner, within 10
  minutes. A new link ends the last; leave the page without it, and only «یک لینک تا … باز است» is left — make another.
  While a link is open the list is read again every few seconds, so the account it links shows up. Until the main bot's
  token has been checked on «ربات تلگرام», the link cannot be made: the card says why.

Every account linked has this login's whole power: link only your own.

## Appearance

«ظاهر» — «تیره» (the default) or «روشن», kept in this browser alone; the switch in the top bar of every screen changes
it too.

## Update

«به‌روزرسانی» — the version the shop runs and the newest release of AmoBot, with its notes, read from GitHub once a day
by default ([«زمان‌بندی کارها»](#the-task-schedule); the dashboard's «وضعیت سیستم» card says when one is out) and at once
on «بررسی دوباره». «به‌روزرسانی به نسخه …» installs it
in a few steps, the shop answering «در حال به‌روزرسانی» for a moment; only a release signed with the key built into the
shop is installed, and the previous version is kept to put back. Back the shop up first
([«پشتیبان‌گیری»](#backups)). What each step does, what the host needs for it, and the update by hand:
[Upgrading](Upgrading.md).

## Backups

«پشتیبان‌گیری» — the shop's database saved to a file and put back from one. In the main shop it is the whole
installation's — every shop, the servers, the agents —; with an agent's shop open, and in the agent's own panel, that
shop's alone. Four cards:

- **«دریافت پشتیبان»** — «دریافت فایل پشتیبان» makes a backup now and saves it.
- **«ارسال خودکار به گروه گزارش‌ها»** — the switch «ارسال خودکار», the report group's «پشتیبان‌گیری» topic: a backup there
  once a day by default (how often is «ارسال پشتیبان به گروه» in [«زمان‌بندی کارها»](#the-task-schedule)), when the last
  one went or why it did not, and «اتصال گروه گزارش‌ها» while no group is connected.
- **«بازگردانی»** — «انتخاب فایل پشتیبان», under it the largest file the host takes; the file checked and described
  («زمان پشتیبان», «نسخه AmoBot», «محتوا», «ردیف‌ها», the fold «ردیف‌های هر جدول») with what a restore loses; then
  «می‌دانم هرچه بعد از این پشتیبان تغییر کرده، از دست می‌رود.» ticked, and the red «بازگردانی» — or «انصراف».
- **«پیش از بازگردانی‌ها»** — the state kept just before each restore, the last three, each with «دریافت».

A restore signs customers out of the websites and the mini app — every shop's, or the one shop's —, never anyone out of
the panels. What is in a backup, what is not, and moving to another host: [Backups](Backups.md).

## Importing from another bot

«انتقال از ربات دیگر», after «پشتیبان‌گیری» — in the main shop alone: with an agent's shop open, the list leaves it out.
Another Telegram bot's customers, their wallets and services, its plans, codes, required channels and bank cards — and
its payment methods, settings, guides and tickets — brought into the main shop, with nothing changed on the VPN panels
or in the other bot:

- **«انتقال تازه»** — the bot (Faoxima or MirzaBot), then where its data is read from: «فایل پشتیبان» (its backup, or an export
  of its database — the largest file the host takes said under it) or «اتصال به دیتابیس». For the import you keep, stop
  the other bot before its backup, as both tabs say: what changes there after it does not come.
- **The reading**, then **the review** — what it found, where each of its panels' services go, the switches of what to
  bring, what stays behind —, **«شروع انتقال»**, and **the writing**: each a step at a time while the page is open,
  going on where it stopped when you come back; «لغو انتقال» stops it.
- **The report** — what each kind came to and «آنچه نیامد» —, and «انتقال‌های قبلی», the earlier imports with theirs.

An import left open and untouched a week is cancelled by «پاک‌سازی انتقال‌ها» in [«زمان‌بندی کارها»](#the-task-schedule).
Everything about it: [Importing from another bot](Importing.md).

## The task schedule

«زمان‌بندی کارها» — how often each scheduled task runs and from what time of day («ساعت شروع»), and the times a few of
them decide by: when an unpaid order is dropped, how the online gateways are asked about a payment, and how long the
website's notices, the tickets' pictures and the report group's messages are kept. One for the whole installation,
every shop's work with it. Each task shows what it does, whether it runs in each shop, and when it last ran and is next
due.

- **The page is saved as one form**: every value checked, and all kept or none. One left at its default follows the default
  of a later version.
- **«ساعت شروع»** is a time of day on the shop's clock, any hour and minute picked on a clock.
- **«مهلت سفارش پرداخت‌نشده»** is in minutes: 2880 (two days) by default, 10 to 43200. The order goes the next time «کنار
  گذاشتن سفارش‌های رهاشده» runs, up to 10 minutes later by default. One whose money may be with support, or at its gateway,
  does not ([what runs by itself](Orders-And-Payments.md#unpaid-orders-expire)).

Every task, its default and its bounds: [the task schedule](Running-In-Production.md#the-task-schedule).

## Advanced

«پیشرفته»:

- **«سطح لاگ»** — what the log keeps: `debug`, `info` (the default), `notice`, `warning` or `error`; `debug` while
  finding a fault.
- **«طول Session پنل‌ها (دقیقه)»** — how long an unused panel session lasts, yours and the agents': 5 to 43200, 120 by
  default.
- **«تایم‌اوت درخواست‌های خروجی (ثانیه)»** — how long a call out may take — Telegram, the payment gateways, Google, the
  captcha, Resend: 5 to 120, 30 by default. A server's panel has its own, on the server.
- **«کوکی Session همیشه امن»** (off) — only behind a proxy (Cloudflare) that hides https from PHP; on a real http address
  it makes signing in impossible.
- **«توکن Cron»** — turns on the cron address, which runs the scheduled work without a shell
  ([the scheduler](Running-In-Production.md#the-scheduler)). Press «تولید توکن تازه» (the button beside the field) and
  save. Two lines then appear under the field, each with its copy button: the cron address («کپی آدرس Cron»), and a
  cron line for cPanel («کپی خط Cron»), `curl -fsS <the address> > /dev/null`. Paste the line into cPanel › *Cron
  Jobs*, its *Command* field, with *Once Per Minute* — or give the address to an outside cron service that calls it
  every minute ([Installation](Installation.md#shared-hosting), step 6). The screen shows the address with its token
  hidden; a copy holds it whole. A new token stops the old address: copy the line again.
- **«کپی خط PHP»** — the line under them, there with a token or without: the cron job for a host whose *Cron Jobs* form
  takes PHP scripts alone and refuses the cron line with *Only PHP scripts are allowed in cron jobs*. It is the command
  line of the PHP that answers the shop, then the shop's `bin/cron.php`, each by its whole path, and nothing after it.
  Paste it into the *Command* field with *Once Per Minute*. No token is in it, so it is shown whole, and a new token
  does not change it. It is left out where the web's PHP runs as another user than the shop's files (Apache's
  `mod_php`): a cron job is your account's, and what it wrote the web could not read — such a host keeps to the cron
  address ([the scheduler as a PHP command](Installation.md#the-scheduler-as-a-php-command)).

What the screen does not show — `APP_KEY`, `TRUSTED_PROXIES`, the log file, the session's cookie and folder — is
`config.php`'s alone ([Configuration](Configuration.md)).

## Watch out for

- **After changing `APP_URL`, the bot's token for another bot or the webhook's secret, press «ثبت دوباره Webhook»**: the
  address Telegram calls does not follow by itself.
- **After changing `APP_URL` or «توکن Cron», copy the cron line again** into cPanel's *Cron Jobs*: the line is built on
  both, and an old token no longer runs the scheduler. The PHP line holds neither: copy that one again after moving the
  shop's folder or changing the site's PHP version.
- **Email off** leaves customers without Telegram unreachable, and every website without email sign-up.
- **SMS off** leaves every website without sign-in by phone number; **every SMS is paid from your account**, the agents'
  websites' too once their switch is on.
- **A database password, an SMTP password, an IPPanel key or a bot token left blank after its address changed** is
  refused: type it again. Moving the Bot API's address asks your panel password too.

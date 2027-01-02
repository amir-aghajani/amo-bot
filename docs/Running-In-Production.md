[فارسی](fa/Running-In-Production.md)

# Running in production

What keeps an installed shop alive on its host: how its bots receive their updates, the scheduler, the settings to
check, the web server, who owns the files, uploads, the logs, and the way back into the panel when you are locked out.
Nothing here needs a shell: the panel and the host's own panel (cPanel's *Cron Jobs* and *File Manager*) do it all.
[Installation](Installation.md) comes first; [Backups](Backups.md) and [Upgrading](Upgrading.md) go with this page.

## How the bot receives updates

The main bot and every agent's bot get their updates through **webhooks**: Telegram calls the shop's address for each
update, so nothing has to keep running on the host. Register them in the panel: «تنظیمات پنل › ربات تلگرام», the
«دریافت پیام‌ها» card, «ثبت Webhook» ([Panel settings](Panel-Settings.md#the-telegram-bot)). Telegram calls only
`https://` addresses: while `APP_URL` is not on https, the card says so and the button is held.

- Each bot gets an address with a secret of its own.
- An agent's bot takes at most 600 updates a minute, and 300 an hour from customers it has never seen. What arrives
  past that is acknowledged and dropped, and the log says so once. Telegram makes at most 4 calls to an agent's bot at
  a time.
- A new token of the same bot, saved in the panel, is used from the bot's next update. Another bot's token, or a new
  webhook secret, needs «ثبت دوباره Webhook»; the panel says so.
- A webhook brings only the kinds of update it was registered for, and Telegram Stars need one more than versions before
  0.15.0 registered. You have nothing to press for it: the shop registers the bot's webhook again, where it is, as the
  first payment in Stars is opened. After the shop moves to another domain, press «ثبت دوباره Webhook» yourself: until
  then Telegram goes on calling the old address.
- An agent's bot that Telegram refuses (its token revoked), or that another program polls, keeps the reason on its row,
  where its agent and the owner see it.

Long polling (`bot:poll`) is a developer's way to run the bots on their own machine ([Development](Development.md)); a
shop on a host stays on webhooks. Where the host has a terminal, the webhooks can be set from it too:
[Console commands](Console-Commands.md).

## The scheduler

The shop's timed work runs in the scheduler, which the host's cron starts every minute in one of two ways:

- **the cron address**, `https://your-domain/cron/<CRON_TOKEN>`: the line the panel makes ready in «تنظیمات پنل ›
  پیشرفته» («کپی خط Cron»), which cPanel's *Cron Jobs* runs, or an outside cron or uptime service that calls the address
  ([Installation](Installation.md#shared-hosting), step 6);
- **PHP's command line**, where the host's cron runs PHP as your account: the line the panel makes ready beside the
  other («کپی خط PHP»: this PHP, then the shop's `bin/cron.php`) for a host whose cron takes PHP scripts alone, or
  `bin/console schedule:run` ([the scheduler as a PHP command](Installation.md#the-scheduler-as-a-php-command)).

One run goes at a time (a lock), and its time — 45 seconds — is shared out over its tasks, so a run does not grow with
the number of agents' bots. A task that belongs to a shop runs in every shop in turn, each with its own rules. No run
starts while a new version installs or a backup is restored ([what waits for what](#what-waits-for-what)).

**When it stops.** The dashboard's «وضعیت سیستم» card has a row for it, «کارهای زمان‌بندی‌شده»: «فعال» with its last run,
«تنظیم نشده» while it never ran, and «متوقف شده» once its last run is an hour and a half ago; the bot's dashboard says so
too. Look, then, at the host's *Cron Jobs*: is the line still there, every minute, with the address the panel shows now
(a new «توکن Cron» makes the old address refused)? Meanwhile nothing timed is done — renewals, reminders, reports,
queued broadcasts, payments whose gateway never called back. Each task runs once at the first run after; what is not
made up is the draws and daily reports of the days missed, and reports that waited over a day.

**Payments made straight on a blockchain need it most**, since no gateway calls the shop about them: the scheduler
reads the wallet, and looks for money that came late about every quarter of an hour ([Payment
methods](Payment-Methods.md#straight-to-your-own-wallet)), however long «فاصله پرسیدن، صفحه بسته» is set. A shop with
many wallet methods whose networks answer slowly is later than that — by reckoning, some 24 minutes with twelve of them,
still within what a network lists. A network
lists only so far back: on BNB Smart Chain the shop reads the last hour or so, and a transfer made while the scheduler
stood still for longer is not found by itself — its payment stays unanswered until the transfer's hash is given on it.

Every task, and how often it runs — yours to set: [the task schedule](#the-task-schedule).

### The task schedule

«تنظیمات پنل › زمان‌بندی کارها», the owner's: every scheduled task in the order a run takes them — what it does, whether
it runs in each shop, when it last ran and when it is next due — with how often it runs, from what time of day, and,
for a few, the times it decides by. One for the whole installation, kept with the main shop: one scheduler runs every
shop's work, an agent's too. The page is saved as one form — every value checked, and all kept or none.

- **How often** a task runs is 1 to 10080 minutes (a week). The cron starts the scheduler once a minute, so 1 is as
  often as any task can run.
- **«ساعت شروع»** is the time of day on the shop's clock its runs are counted from: a run at it every day, then one
  every interval after it — every 10 minutes from 00:03 is 00:03, 00:13, 00:23… An interval that does not fit a day
  evenly (every 25 minutes) starts again at that time each day; one longer than a day counts from it on a Saturday. It
  is typed as `HH:MM`, from 00:00 to 23:59, in Persian or Latin digits; "3:5" is 03:05 and a bare "9" is 09:00. A task
  that runs every minute has no use for it.
- **A late run** (Cron missed a minute, a task before it took long) does not move the next. A task that has not run
  since its last moment — Cron stopped for a while, or its start was moved to a time already past today — runs once at
  the next run.
- **At a daylight-saving change** the schedule follows the shop's clock: a moment the clock jumps over runs once, at the
  first minute after the jump (a daily 02:30 at 03:00 that day), and in the hour the clock repeats a daily task runs once
  while an hourly or more frequent one keeps going.
- **The nightly draw and the daily report go by their own time** («ساعت قرعه‌کشی», «ساعت گزارش روزانه»): their task's
  interval and start only say how often it looks whether that time has come. A time so late that the next look falls
  after midnight is still done then, if that look comes within an hour of it (or the task's interval, when longer) and
  5 minutes; missed by more, that day's draw or report is skipped.
- **While the database cannot be read**, every task runs at its defaults.
- **A task that breaks** stops no other and runs again at its next moment. The main bot's report group hears of it once,
  and once more when it runs clean again ([the errors topic](Telegram-Group.md#the-errors-topic)). The screen's last run
  is when it last began, broken or not.

By default the heavier tasks start apart, so the hour's and the day's runs do not all fall in one minute:
«همگام‌سازی سرویس‌ها», «یادآوری‌ها» and «حذف سرویس‌های تمام‌شده» at 00:05 (so :05, :20, :35, :50), «شرایط نمایندگی» at
00:10, «پاک‌سازی سابقه پیام‌های ربات» at 00:25, «پاک‌سازی حساب‌های وب‌سایت» at 00:40, «پاک‌سازی تیکت‌ها» at 00:55,
«پاک‌سازی انتقال‌ها» at 03:00 and «بررسی نسخه تازه» at 03:30; every other at 00:00.

| Task | What it does | Runs by default every |
|---|---|---|
| «تایید خودکار رسیدها» | Card-to-card receipts nobody reviewed within their method's window, approved ([Payment methods](Payment-Methods.md#approving-receipts-by-themselves)) | minute |
| «بررسی پرداخت‌های آنلاین» | Online payments not paid yet, asked about at their gateway — a few each run, in case a gateway's callback never came ([Payment methods](Payment-Methods.md#every-online-gateway)) | minute |
| «ادامه تحویل‌های نیمه‌کاره» | Paid orders that a process left undelivered when it died, delivered (a failed delivery waits for support) | minute |
| «دادن هدیه‌های جامانده» | The gifts of a purchase or a renewal that could not be given with its delivery — a free service no server could take then —, tried again, further apart each time; one not given in three days is given up on and said in the report group, unless it waits for a server whose services are stopped ([Gifts with a purchase](Purchase-Gifts.md#when-each-gift-arrives)) | minute |
| «کنار گذاشتن سفارش‌های رهاشده» | Unpaid orders nobody touched for a while, cancelled — one made with a discount code, or with a gift of a limited number, sooner, once the code's hold is over; never one whose money may be with support, nor one with money in at its online gateway, not settled yet, nor one whose online page is open or still asked about once it closed ([Orders and payments](Orders-And-Payments.md#what-runs-by-itself)) | 10 minutes |
| «ارسال پیام‌های همگانی» | Broadcasts, a batch at a time | minute |
| «تمدید خودکار» | The services whose «تمدید خودکار» is on and whose end is near, renewed from the wallet ([Services](Services.md#what-runs-by-itself)) | 30 minutes |
| «شروع دوره تمدیدشده» | A renewed service's next period, begun where the paid one ended | 10 minutes |
| «افزودن زمان و حجم و هدیه همگانی» | «افزودن زمان و حجم» and «هدیه همگانی» that no open screen is working on, a batch at a time | minute |
| «توقف سرویس‌های سرور» | The services of a server stopped by «توقف سرویس‌ها», switched off on its panel one at a time, and on again once you let them run; then their customers told ([Servers](Servers.md#stopping-its-services)) | minute |
| «انتقال سرویس‌ها» | «انتقال سرویس‌ها» that no open page is working on, a batch at a time; then the clients a rescue left on a panel that answers again, removed ([Servers](Servers.md#moving-its-services)) | minute |
| «همگام‌سازی سرویس‌ها» | Every running service read from its panel — usage, end, link —, one call per server; and the shop's credit on each «پنل سفارشی» panel that tells it, a blocked account stopping that server's sales | 15 minutes |
| «یادآوری‌ها» | «یادآوری» for the services near their end or low on traffic ([Bot settings](Bot-Settings.md#reminders)) | 15 minutes |
| «حذف سرویس‌های تمام‌شده» | The services that are done with, removed from their panels by each shop's rules: ended services the set hours after their end, where the shop removes them ([Bot settings](Bot-Settings.md#ended-services)), and free tests that ended or never connected ([Test accounts](Test-Accounts.md#the-clean-up)) — a stopped agent's shop too | 15 minutes |
| «شرایط نمایندگی» | The agents' terms: an agency's end and a month's minimum purchase warned of ahead, then the agent's selling suspended — or allowed again once the month's minimum is met ([Agency](Agency.md)) | hour (60 minutes) |
| «جمع‌بندی ماهانه مصرف» | Each customer's «پرداخت به ازای مصرف» charges of a month that is over, gathered into one order; and the services a wallet kept off longer than the shop allows, deleted ([Pay as you go](Pay-As-You-Go.md#the-monthly-order-and-rewards)) | 5 minutes |
| «پاک‌سازی سابقه پیام‌های ربات» | The updates the bots took, forgotten once Telegram can no longer send them again | hour |
| «پاک‌سازی حساب‌های وب‌سایت» | The websites' ended sessions, expired sign-in codes and old notices, removed | hour |
| «پاک‌سازی تیکت‌ها» | The pictures of closed tickets and the report groups' old reports of closed tickets, removed | hour |
| «قرعه‌کشی شبانه» | Once the shop's clock has passed the time of the draw, the day's draw — once a day, so the interval only sets how soon after that time it comes ([Loyalty, cashback and draws](Loyalty-Cashback-And-Draws.md#the-nightly-draw)) | 10 minutes |
| «ارسال پشتیبان به گروه» | Each shop's backup, sent to its report group's «پشتیبان‌گیری» topic: the main shop's group gets the whole installation's, an agent's group its own shop's — in every shop whose group is connected and whose topic is on ([Backups](Backups.md#in-the-report-group)); the main shop's run also sets the tutorials' files straight with their items, group or none ([Tutorials](Tutorials.md#files-and-backups)) | day (1440 minutes) |
| «پاک‌سازی انتقال‌ها» | An import from another bot left open and untouched for 7 days, cancelled; and whatever an ended import still keeps of the other bot's data — its copy of it, the uploaded file, the panels' passwords —, deleted ([Importing from another bot](Importing.md#the-imports-own-data)) | day (1440 minutes) |
| «گزارش روزانه» | Once a shop's clock has passed its «ساعت گزارش روزانه», its day before in figures to its report group's «گزارش روزانه» topic — once a day, so the interval only sets how soon after that time it comes ([Report group](Telegram-Group.md#the-daily-report)) | 10 minutes |
| «بررسی نسخه تازه» | AmoBot's newest release, read from GitHub, so the dashboard says when one is out ([Upgrading](Upgrading.md)) | day (1440 minutes) |
| «به‌روزرسانی نرخ ارز» | The exchange rates of the currencies switched on in «نرخ ارز», read from their sources — once for the whole installation, nothing at all while none is on ([Exchange rates](Exchange-Rates.md#how-the-rates-are-read)). Its interval may be at most half of «حداکثر عمر نرخ» (3 hours, at its default of 6): a longer one is refused, so a rate is read at least twice within its age | 5 minutes |
| «ارسال گزارش‌ها» | The report groups' queued messages, at Telegram's pace ([Report group](Telegram-Group.md#pace)) | minute |
| «خواندن مصرف و برداشت از کیف پول» | The «پرداخت به ازای مصرف» services of every shop read from their panels, the servers read longest ago first; what they used charged to the wallets, and each switched off or on by its balance ([Pay as you go](Pay-As-You-Go.md#how-usage-is-charged)). It comes last, on the time the run has left, and always gets 10 seconds at least. Whatever does not fit waits for the next run, and nothing of it is lost | minute |

A task's interval is also how late its work may come. «تمدید خودکار» by «ریست زمان + انتقال حجم» waits for the last run
before a service's end — its interval and 5 minutes ahead at most —, and the term it starts afresh throws away no more
than that: a longer interval renews such a service earlier ([Bot settings](Bot-Settings.md#renewal)).

The times the tasks decide by, each under its task:

| Task | Setting | Default | From – to |
|---|---|---|---|
| «کنار گذاشتن سفارش‌های رهاشده» | «مهلت سفارش پرداخت‌نشده» — an unpaid order nobody touched for this long is cancelled at the task's next run, so up to its interval later; never one whose money is with support, nor one with money in at its online gateway, not settled yet, nor one whose online page is open or still asked about once it closed (below: «پرسیدن پس از بسته شدن صفحه»), so an online order may stay that much longer. In minutes: 30 gives a card's daily room back sooner, and is safe for card to card ([Orders and payments](Orders-And-Payments.md#what-runs-by-itself)) | 2880 minutes (48 hours) | 10 – 43200 minutes (30 days) |
| «بررسی پرداخت‌های آنلاین» | «فاصله پرسیدن، صفحه پرداخت باز» — while a gateway's page is open, its payment is asked about this often; for a gateway that gives back money not verified within minutes (NextPay, PayPing, PayStar, Vandar), until that window is over after the page closed too — so keep it at a few minutes ([Payment methods](Payment-Methods.md#every-online-gateway)) | 3 minutes | 1 – 60 minutes |
| «بررسی پرداخت‌های آنلاین» | «پرسیدن پس از بسته شدن صفحه» — still asked about this long after its page closed: a gateway may take the money late. Its order is kept meanwhile, so money that comes late pays it. Set above 24 hours, it also puts off the hold of a payment on which a transaction was named that nobody gave an answer about: that waits until these hours end | 2 hours | 0 – 72 hours |
| «بررسی پرداخت‌های آنلاین» | «فاصله پرسیدن، صفحه بسته» — after its page closed (and the window of a gateway that gives back unverified money ended), a payment is asked about this often. Transfers that arrive late at [your own wallet](Payment-Methods.md#straight-to-your-own-wallet) are looked for at this pace too, but about every 15 minutes if more is set here | 15 minutes | 1 – 1440 minutes |
| «بررسی پرداخت‌های آنلاین» | «مهلت پول تسویه‌نشده» — one on which the gateway has money it has not settled is asked about until this long after its page closed, then held for support | 48 hours | 1 – 720 hours, never less than «پرسیدن پس از بسته شدن صفحه» |
| «پاک‌سازی حساب‌های وب‌سایت» | «نگه‌داری اعلان‌های وب‌سایت» — a customer's notices on the website kept this long | 180 days | 1 – 3650 days |
| «پاک‌سازی تیکت‌ها» | «نگه‌داری تصویرهای تیکت بسته» — the pictures uploaded to a ticket kept this long after it closed | 30 days | 1 – 3650 days |
| «ارسال گزارش‌ها» | «نگه‌داری گزارش‌های فرستاده‌شده» — the report group's messages kept this long, so a reply to one is still known; an open ticket's always | 7 days | 1 – 365 days |
| «ارسال گزارش‌ها» | «مهلت ارسال گزارش» — a report still queued after this long is given up | 24 hours | 1 – 168 hours |

**A value equal to its default is kept as none**: the field shows the default, and when a later version of AmoBot
changes a default, the shop follows it. A value you set stays until you set another.

**What stays fixed**, since what keeps the shop from doing a thing twice rests on it:

- an update the bots took is remembered 48 hours, so one Telegram sends again is served once (Telegram keeps an update a
  day);
- a checkout's request key answers again for a week, so a retry never buys twice
  ([the Idempotency-Key](Store-API-Buying.md#the-idempotency-key));
- a delivery left half-way counts as stuck after 10 minutes paid and not started, or 18 minutes with no sign of life, so
  one still running is never delivered again;
- a test a process left half-made is given back to the quota 30 minutes after it was claimed, so one still being made
  is never given back ([Test accounts](Test-Accounts.md#the-clean-up));
- how much of its work a task takes in one run (its batch), so a run keeps to its 45 seconds — or a few more, for the 10
  «خواندن مصرف و برداشت از کیف پول» always gets.

## What waits for what

Three long works change the whole shop, and one of them runs at a time: a new version being installed (or taken back),
a backup being restored, and a step of an import from another bot. One asked for while another runs is refused, saying
which it waits for — «نسخه تازه همین حالا در حال نصب است؛ …», «یک بازگردانی همین حالا در جریان است؛ …», «انتقال از ربات
دیگر همین حالا در جریان است؛ …» —, and nothing is changed: press again once that ended. An import's page waits and goes
on by itself.

- **An install and a restore** also wait up to a minute for a scheduler's run under way to end, and hold the next ones
  off until they are done. An import does not: payments, renewals and syncs go on beside it.
- **Between two steps of an import** nothing is held, so an install or a restore pressed at that moment goes ahead. A
  whole installation's restore ends an open import: start it again after ([Backups](Backups.md#restoring)).
- **A disk that keeps no file locks** (some network disks): a new version and an import do not start there — update by
  hand ([Upgrading](Upgrading.md#by-hand)) —, a restore and the scheduler go on without their lock and say so in the
  log. On such a host start one restore at a time, and have one cron line alone.

## A large shop

- **A scheduled run keeps to its 45 seconds** however many customers there are: what does not fit waits for the next run.
  So the cron belongs at every minute; one every quarter of an hour gives a large shop a fifteenth of the time.
- **An update's database step runs inside the install's one request**: new indexes are built, and old rows filled in
  batch by batch. On a very large shop this may take minutes. Should the host stop it half-way, «ادامه به‌روزرسانی» goes
  on from there: what was built and filled stays. The shop answers that it is updating all the while, a stop included
  ([Upgrading](Upgrading.md#from-the-panel)). Update at a quiet hour, with a backup made first.
- **A backup, and its restore**, take room and time with the shop: a file past 50 MB does not fit in the report group and
  is downloaded from the panel ([Backups](Backups.md#limits)).

## Checklist

- **`'APP_DEBUG' => false`** in `config.php`, as the installer leaves it. `true` adds a failure's details (its class,
  its message and the code it ran through) to the server's 500 answers — but only to a request made on the server
  itself, never through a proxy or a tunnel. Switch it on only to find a fault, and off again.
- **`APP_URL`** is the `https://` address the shop is reached at, its sub-folder included (`https://example.com/shop`).
- **The panel's login** is strong ([the panel's login](#the-panels-login)).
- **Behind Cloudflare or another reverse proxy**, list the proxies in `TRUSTED_PROXIES`, so the sign-in limits count
  each visitor rather than the proxy — unless the host's web server already gives PHP the visitor's address (Apache's
  mod_remoteip). How to write it: [Configuration](Configuration.md#behind-a-proxy-or-under-a-folder).
- **The document root** is `public/` wherever the host lets you set it, and nothing outside `public/` opens in a browser
  ([the web server](#the-web-server) has the check).
- **The time zone**: times are kept in UTC; «منطقه زمانی» («تنظیمات پنل › برنامه») sets how they read and when a day
  begins — the schedule's starts, the draw, the daily report, the daily caps —, and may change at any time.
- **The server's clock is right.** A payment in USDT on BNB Smart Chain, or on TON, is not opened while the network's
  newest block seems more than two minutes old to the server — or, on BNB Smart Chain, dated more than a minute and a
  half ahead of it —, so a clock that is off shuts the method; CoinPayments refuses a request signed over a minute off.
  The shop's log names the clock then. On shared hosting the clock is the host's to set.
- **The scheduler runs every minute and the bot gets its updates**: the dashboard's «وضعیت سیستم» card says both.
- **PHP is current**: the newest release of its branch. While the host runs one with known security holes, a strip over
  every page of the owner's panel says so ([what you need](Installation.md#what-you-need)).
- **PHP takes the pictures customers send**: `upload_max_filesize` `10M` and `post_max_size` `12M`
  ([what you need](Installation.md#what-you-need)) — more to restore a backup larger than that.
- **The shop is backed up**: the report group's «پشتیبان‌گیری» topic gets a backup every day, and `config.php` and
  `storage/uploads/` are kept beside them ([Backups](Backups.md)).

## The web server

AmoBot is made for **Apache, or a server that reads `.htaccess` as Apache does — LiteSpeed**, which most shared hosts
run. The release's own `.htaccess` files do two things: send every address to the right place (the panels' pages, the
mini app, PHP), and keep everything but `public/` from the web ([Security](Security.md#the-web-root)). Nothing is to be
set by hand.

**Check it once, after installing**: open `https://your-domain/storage/installed.lock` in a browser (with the
sub-folder, if the shop is in one: `https://your-domain/shop/storage/installed.lock`). «صفحه مورد نظر پیدا نشد», a 403 or
a 404 is right. If the file's text shows, the server ignores `.htaccess`, and your logs and backups are as open: point the
domain's document root at `public/` (cPanel › *Domains*), or ask the host to allow `.htaccess`, before anything else.

**nginx and other servers** that do not read `.htaccess` are not what the release is made for: no configuration for them
is shipped, and none was tested. Someone who runs their own would have to write its rules: the document root at
`public/`, and what the `.htaccess` files of `public/`, `public/app/` and the two `assets/` folders say, in that server's
words. An nginx that hands every request on to the host's Apache is no such case: the rules hold behind it. One that
serves files by itself may pass them by — make the check above.

## File ownership

Every file the app writes — `config.php`, the install and recovery keys, the scheduler's state, the sign-in limits'
counts, the pictures it keeps, the log, the sessions' folder — is made for the user PHP runs as. How far it is closed
to everyone else depends on who owns the app's folder, which the app reads as it starts:

- **PHP runs as the account that owns the app** — PHP-FPM, suEXEC, suPHP, LiteSpeed's LSAPI, CloudLinux, a console
  command. This is the common case, and the one to want: every file is its owner's alone (`0600`, its folders `0700`).
  That matters on a shared host, which has other accounts, since `config.php` holds the database's password, the bot's
  token and the key to everything kept encrypted. A host without the functions to tell (Windows) counts as this case.
- **PHP runs as another, server-wide user** — Apache's `mod_php` (DSO). Files are made `0644` and folders `0755`, so you
  can still open `config.php` and the install and recovery keys in the host's File Manager. On such a host every site's
  PHP is that one user anyway — an owner-only mode would protect nothing and only lock you out —, so the other accounts
  on the server can read the shop's files, `config.php` included. Ask the host for PHP-FPM or suEXEC, or choose another
  host.

A file the app writes again keeps the permissions it has (a `config.php` you made readable to your group stays so). PHP's
own error log, `storage/logs/php-errors.log`, is made with PHP's own permissions. Either way, every file must belong to
the user PHP runs as:

- The host's cron and its terminal run as your account — the user PHP runs as in the first case. Under `mod_php` a
  command run there would leave files the web server's PHP cannot write (the scheduler's state, the day's log): have the
  cron call the cron address instead ([the scheduler](#the-scheduler)).
- Files put back by hand from a backup must belong to that user too.

## Uploads and the host's disk

Customers send pictures — a card transfer's receipt or a ticket's picture from the shop's website — and support may add
one to a ticket's answer; the owner may upload a QR background. Each is judged by its bytes (JPEG, PNG or WebP) and may
be 10 MB at most (a QR background, 5 MB). Where PHP has `gd`, it is written again with nothing of the sender's file but
its pixels. The shop holds uploads to what a host can bear:

- **A customer** uploads 10 pictures an hour — receipts and tickets' pictures together.
- **A shop** takes 1 GB of pictures a day — every picture it keeps, support's too. Past that, every upload is refused
  with a `503` until the day is over, and the log says so once.
- **The disk**: no picture is taken while less than 200 MB is free on the disk `storage/` is on (a `503`, and a line in
  the log).

**The tutorials' files** ([Tutorials](Tutorials.md#media)) do not count toward a shop's gigabyte a day; they are kept
in `storage/uploads/tutorials`: a picture 10 MB at most, a video, a GIF or another file 50 MB; an agent's shop 300 MB in
all, the main shop with no quota. None is taken while less than 200 MB is free on the disk (a `503`, «فضای ذخیره سرور
پر شده و فعلا فایلی پذیرفته نمی‌شود؛ …»). A file sent to the bot is kept on the host up to 20 MB. Files no item names
any more after a restore are set aside in each shop's `.swept` — counted in an agent's 300 MB meanwhile —, and deleted
once no state kept from before a restore could name them, after 30 days at most
([Tutorials](Tutorials.md#files-and-backups)).

**Backups** take room on the same disk, in `storage/backups/`: a backup made for a download (deleted after an hour), a
file uploaded to restore (30 minutes), and the last three states kept from before a restore of each kind — the whole
installation's, and each shop's, each about as large as a backup of it ([Backups](Backups.md#limits)).

Pictures sent in the bot stay on Telegram: the shop keeps only their reference. A closed ticket's uploaded pictures are
removed 30 days after it closed by default ([the task schedule](#the-task-schedule)). The shop's sign-in emails have budgets of their own
too — a shop's hour and day, and the whole installation's ([limits](Store-API-Sign-In.md#limits-and-lifetimes)).

## Health and logs

- **`GET /health`** answers `200` with `{"status": "ok", "version": …, "installed": …, "database": "ok"}` while the
  database answers, `503` with `"status": "degraded"` and `"database": "unavailable"` while it does not (`"not_set"` before
  the installer has been given one), and `503` with
  `"status": "updating"` while an update waits to be finished on the panel's update screen — point an uptime monitor at it. It names nothing about the server; why the database did not answer is in the log.
- **A database the shop cannot reach** — stopped, out of reach, refusing the user, password or database `config.php`
  names, or out of connections (the host's limit on them reached) — makes every page of the panels say «دیتابیس فروشگاه
  در دسترس نیست…» (a `503`), not a bare server error. Check in the host's panel that the database is running and that
  `config.php`'s `DB_*` settings are its own; a limit on connections the host sets is theirs to raise. Each such request
  writes one line to the log, with the database's own words.
- **The logs** are in `storage/logs/`: `app-YYYY-MM-DD.log`, the app's own (kept `LOG_MAX_FILES` days, at `LOG_LEVEL`),
  and `php-errors.log`, PHP's own warnings and errors, which never go into an answer. The app takes secrets out of every
  line it writes: bot tokens, the secret part of the webhooks', the cron's and the payment callbacks' addresses, a login
  written into an address (a proxy's), and a key carried in an address's query; a panel's and a gateway's words come
  into it without the secrets the shop sent them ([Security](Security.md#secrets)). It does hold customers' ids in the
  shop and in Telegram, and visitors' addresses: to someone who helps you, send the lines in question, not the whole.
  `php-errors.log` is written by PHP itself and nothing is taken out of it: read it before you share it.
- **Every request has an id**: every answer says it (`X-Request-Id`), and every line the request writes carries it
  (`request_id`). A server failure shows it in the panel as «کد پیگیری» (under «جزئیات فنی», or after the error's words):
  search the logs for it to find what happened. A line written for someone signed in also says who (`actor`: your
  login, an agent, or one of the shop's admins on its website), and every change a website admin asks for gets a line of
  its own.
- **Failures of the panels' own pages** — in the owner's browser or an agent's — reach the log too («A panel page failed
  …»), held to a size and a rate.

## The panel's login

Change it in the panel: «تنظیمات» at the foot of the sidebar › «تنظیمات پنل» › «ورود به پنل»
([Panel settings](Panel-Settings.md#the-panels-login)). It asks for the current password — a wrong one counts as a
failed sign-in, as on the sign-in page — and a new username, a new password, or both (a new password left blank keeps
the one you have). Saving signs every other browser and device out of the panel; yours stays signed in.

Locked out, with the password or the username lost? No shell is needed (the screens, field by field:
[The panels](Panels.md#signing-in)):

1. On the sign-in page, press «رمز را فراموش کرده‌اید؟», then «ساختن کلید». The panel writes a one-time key to
   `storage/recovery-key.txt`.
2. Open that file in the host's File Manager and copy its text.
3. Paste it into the form with a new username and password. You are signed in under them, and every other browser is
   signed out.

Only someone with the host's files can read the key. It works for an hour — pressing «ساختن کلید» again meanwhile keeps
the same key — and it is deleted once used. Wrong keys have a count of their own: 10 from one IP address in 15 minutes
(for IPv6, from one /64 network), then that address waits.

Failed sign-ins to the owner's panel are counted too: 10 from one IP address (or IPv6 /64 network) in 15 minutes, and 50
for one username from every address together (a sign-in that works does not clear the second count); past either, the sign-in waits. An agent
signs in to their panel only with the one-time link the main bot gives them ([Agency](Agency.md)).

## What keeps it safe

The shop guards itself without any setting: what the code does — the answers PHP gives, the sign-in limits, the keys in
the host's files, the encrypted secrets, the payment gateways' callbacks — is on [Security](Security.md#how-a-shop-is-kept-safe),
and [Architecture](Architecture.md#failures-and-hardening) says how. What is yours to do is above: the
[checklist](#checklist), PHP running as your account ([file ownership](#file-ownership)), and [backups](Backups.md).

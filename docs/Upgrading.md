[فارسی](fa/Upgrading.md)

# Upgrading

A new release replaces the app's files. The shop's own — `config.php` and `storage/` — stay, and the database is
brought along by the upgrades the release ships, with every row kept. The owner's panel does all of it with one press.
On a host where it cannot, you replace the files in the host's File Manager and the panel still runs the database's
part. Neither way needs a command line.

Updating to **0.13.0**: read [what it changes](#updating-to-0130) first.

## Before you begin

1. **Choose a quiet hour.** The shop answers «فروشگاه در حال به‌روزرسانی است؛ چند لحظه دیگر دوباره امتحان کنید.» while
   the new version goes in: moments on most shops, minutes on one with a very large database.
2. **Take the panel's backup**: «تنظیمات پنل › پشتیبان‌گیری», in the main shop, downloads the whole installation's
   ([Backups](Backups.md)). It brings your data back on the version you run or a newer one.
3. **Take the host's copy of the database too**, if you want a way back to the version you run now: cPanel › *Backup*, or
   phpMyAdmin's *Export*. Download `config.php` and `storage/installed.lock` with it — the lock says which version the
   database is at ([going back](#going-back)).

## From the panel

«تنظیمات پنل › به‌روزرسانی» shows the version the shop runs and the newest release on GitHub, with its notes. The
scheduler reads the newest release once a day by default
([the task schedule](Running-In-Production.md#the-task-schedule)), so the dashboard's «وضعیت سیستم» card says when one
is out; «بررسی دوباره» reads it at once. In the bot («⬆️ به‌روزرسانی») a message has room for the start of long notes
alone: a line under them says they go on, with a link to the release's page.

Press «به‌روزرسانی به نسخه …» and confirm. The update goes a step a request, so keep the page open until it is done; if
it closes, open it again and «ادامه به‌روزرسانی» goes on from the same step:

1. **«دانلود و بررسی امضا»** — the release's zip from GitHub, checked against its signed manifest with the key built into
   the shop: nothing its maker did not sign is ever installed.
2. **«باز کردن بسته»** — the zip unpacked beside the shop, in `storage/updates/`.
3. **«بررسی هاست»** — the host's PHP and extensions against what the release needs, and whether PHP may change the app's
   files. A PHP with known security holes is refused, with the release to move to.
4. **«نصب»** — the new files swapped in, the old ones kept in `storage/updates/previous/`, and the database upgraded.
   Meanwhile the shop answers that it is updating; Telegram and the cron come again by themselves. On a shop with very
   many orders the database takes minutes: the page asks for it a share at a time, shows how far it is, and goes on by
   itself. It then reloads on the new panel.

«نصب» does not start while a backup is being restored or an import from another bot is at work — it says which: press
«تلاش دوباره» once that ended —, and waits up to a minute for a scheduler run under way to end.

**A payment made meanwhile is not lost.** What a payment gateway says while the shop is updating is kept, and heard in
order within a minute of the shop opening. A customer who comes back from a gateway sees a page that says the shop is
updating and opens the result by itself; should they close it, what they brought back is kept too. A payment is asked
about as long as on any day: the time the update took is not counted
([payment methods](Payment-Methods.md#every-online-gateway)). Choose a quiet hour all the same — nobody can buy while the
shop is closed —, and see that the cron runs afterwards: it is what hears them.

**From the bot**, the steps before «نصب» can be left and taken up again there. An install the host cuts short cannot: the
bot itself is silent until the update is through, and only you can finish it, by signing in to your panel in a browser.
So an admin of the bot should update when you can be reached. Update a shop with very many orders from the panel: the bot
has to take the whole install in one request, which is what a host cuts.

`config.php` and everything else under `storage/` are never touched. The `.htaccess` files are the release's, with what
cPanel's MultiPHP Manager and INI Editor wrote into them (the shop's PHP version and settings) carried over. Anything
else you put inside a folder or file the release replaces (`public/`, say) is in `storage/updates/previous/` afterwards.

When something fails:

- **Before the install**, the update stops and says why. Press «تلاش دوباره» once it is fixed, or «لغو به‌روزرسانی» to
  give up: what it fetched is deleted. Once the install has begun, it can no longer be cancelled.
- **During the install**, it takes itself back — the previous version's files return — and says why; try again. What an
  upgrade had already added to the database stays, and does no harm to the version before.
- **An install the host cut short** — a time limit, a crash — is finished by the next «ادامه به‌روزرسانی», the
  database's part going on from what it had done: nothing done is done again. Until it is through, the shop goes on
  answering that it is updating — the bot, the website, the mini app and the agents' panels —, so nobody buys on a
  database that is half upgraded; your own panel answers again two minutes after the cut at most, with this screen alone.

What the panel's update needs, and says it needs where it is missing:

- a PHP the release takes ([what you need](Installation.md#what-you-need)) — cPanel › *MultiPHP Manager* or *Select PHP
  Version*;
- PHP's **sodium** and **zip** extensions — cPanel › *Select PHP Version* › *Extensions*;
- PHP running as your account (PHP-FPM, LSAPI, suEXEC — the usual on shared hosting), so it may change the app's files;
- free disk of about four times the release's zip;
- a shop installed from a release zip, never a clone of the repository.

## By hand

1. **Back up** ([before you begin](#before-you-begin)), `config.php` and the whole of `storage/` with it, and check that
   the host's PHP is one the release takes ([what you need](Installation.md#what-you-need)): below 8.3.36 the new release
   does not start.
2. **Replace the files.** In the host's File Manager, delete every folder and file of the old release except
   `config.php` and `storage/`, then upload and extract the new release's zip in their place (its own `storage/` folder
   may be left out). Extracting over the old files would leave behind what the new release no longer has — a file of
   `config/` that every request still reads, the old panels' scripts. The new `.htaccess` lacks what cPanel wrote into
   the old one (the PHP version): choose the version again in cPanel › *MultiPHP Manager*, or copy those lines over.
3. **Bring the database along, at once.** Open your panel and sign in: new files on a database of an older version open
   on the update screen («به‌روزرسانی هنوز تمام نشده»), and «ادامه به‌روزرسانی» runs the release's database upgrades and
   records the version. Until it is done the shop is held: the bot is silent (Telegram keeps the messages and sends them
   after), the website and the mini app say the shop is updating, and no scheduled task runs.

Open tabs of the panels pick up the new build by themselves: a tab opened before the upgrade asks for the old build's
files, finds them gone and reloads once.

## After it

- **The dashboard's «وضعیت سیستم»**: the bot's last message is recent, and «کارهای زمان‌بندی‌شده» says «فعال» within a few
  minutes.
- **A purchase of your own**, from the bot: a cheap plan paid from the wallet, its link opened in an app. Refund it
  afterwards ([refunds](Orders-And-Payments.md#refunds)).
- **Each server**: «بررسی اتصال» on its page.
- **Each online payment method**: one small payment, to the end. A payment the shop could not make sure of waits for you in
  the report group's «خطاها» ([a payment held for you](Payment-Methods.md#a-payment-held-for-you)).
- **Your website**, if the shop has one: a sign-in and an order. What its developer should change is in the release's notes,
  under "For website developers" ([Releases](Releases.md)).

## Updating to 0.13.0

**The database.** The upgrade adds tables and columns for what is new, builds new indexes on the orders, the payments and
the agents' traffic lines, and fills in the order in which each customer's purchases were paid (it decides whose purchase
is the first). It takes seconds on most shops and minutes on one with hundreds of thousands of orders; customers get the
«در حال به‌روزرسانی» answer until it is through. Keep the page open.

Version 0.12's own updater installs this one, and it runs the whole database part in a single request, so a host with a
short time limit may cut it on a large shop. The page then says no answer came. Reload it — after two minutes at most, should
the panel too answer that the shop is updating —, sign in and press «ادامه به‌روزرسانی» once: from there the new version's
panel does the rest a share at a time and goes on by itself, from what was done already.

Going back to 0.12 afterwards takes the host's copy of the database ([going back](#going-back)).

**If the shop's website is on, look once at your admins and agents.** Open «کاربران», «نقش › مدیران ربات», and each
agent: is the Telegram account of each the right person's? In 0.12, someone who got into such an account on the website
with a password or a texted code alone could end up holding its role in the bot. This version closes that, but it cannot
tell whether it ever happened ([accounts that hold a role](Security.md#accounts-that-hold-a-role)).

**What looks different**, before you switch anything on:

- **A server whose last contact had failed says «هنوز بررسی نشده است.»** until the shop talks to it again: what the panel
  had said was cleared once, since it could hold a password of the panel's.
- **A renewal replaces the one bought ahead.** A customer who renews again before a renewal they bought has begun loses
  that one's days and traffic, and its money does not come back; they are told so before they pay
  ([Services](Services.md#renewals)). «آستانه مجاز تمدید» counts on the period in use.
- **Two names**: a plan's «قابل خرید» is «فعال», and the renewal method «تمدید پلن فعلی» is «افزایش روز و حجم».
- **A payment or a delivery the shop is not sure of is held, not guessed**: a gateway's unclear answer never counts as
  paid nor as refused, and a gift whose server did not answer is checked before it is given again. So you may see a few
  more notes in «خطاها» than before.

New and off until you use them: [prices in other currencies](Exchange-Rates.md), [pay as you go](Pay-As-You-Go.md),
[gifts with a purchase](Purchase-Gifts.md). Everything else is in the [release's notes](Releases.md).

**Try each server with a test account, and each gateway with a small real payment.** This version changed how every
connector and every gateway judges an answer: one it does not understand is never taken as a verdict. Those changes were
tested against the panels' and gateways' recorded descriptions and stand-ins, not against live services: one that
answers in a way its description does not say may be refused where it passed before. The checks [above](#after-it) show
it in a few minutes; should one fail, [report it](Contributing.md#proposing-a-change) with the words the panel shows.

## Going back

**An update that did not change the database** is taken back with «بازگرداندن نسخه قبلی», while the version it replaced
is kept — until the next update. It is not offered once the app's files were put in place by hand since. It is yours
alone: an admin of the main bot runs an update from the bot, but never takes one back.

**An update that changed the database**, 0.13.0 among them, is taken back by hand, from the host's copy you made before it.
Everything since — orders, payments, customers — is lost with it, and services sold since stay on their panels:

1. In the host's File Manager, delete the new release's folders and files except `config.php` and `storage/`, then move
   each folder and file in `storage/updates/previous/` back to where it was (after an upgrade by hand: extract the old
   release's zip).
2. Empty the shop's database in phpMyAdmin and *Import* the copy.
3. Put the `storage/installed.lock` you kept back. If you have none, open the file in the File Manager and write in it the
   version you went back to and nothing else — `0.12.1`, say. Never delete it: without it the shop opens its installer.

The panel's own backup is no way back to an older version: an older version refuses a newer one's file, and the database
itself stays as the update made it.

## When something went wrong

- **The shop answers «در حال به‌روزرسانی»** — an install is under way, or its database part is not finished: one the host
  cut short, or new files put in place by hand. Open your panel (after two minutes at most, should it give the same
  answer) and press «ادامه به‌روزرسانی»; the shop opens the moment it is through.
- **The update screen says the files are older than the database** — an older version's files were put in place by hand.
  The shop goes on, but may fail here and there. Put the files of the database's version, or a newer one, in place; if you
  took the database back too, put back the `storage/installed.lock` of that time ([going back](#going-back)).
- **The update screen says `storage/installed.lock` cannot be read** («نسخه دیتابیس معلوم نیست») — the file is empty, or
  holds something else. The shop stays closed rather than guess. Open it in the host's File Manager, delete what is in it,
  write the version the screen names and nothing else, save, and reload the panel.
- **The panel asks for «ادامه به‌روزرسانی» though you updated already** — the database lacks what an upgrade adds: a copy of
  an older one was imported, or the update ran no upgrade. The panel finds it as you open it, closes the shop and runs what
  is missing at your press. A shop on 0.12.1 whose folder has `[` or `]` in its name meets this once, after updating from
  the panel to 0.13.0: open the panel as soon as the update ends, and press it.
- **The shop opens its installer, with your data in the database** — `storage/installed.lock` is gone. Put it back, or go
  through the installer with the same database: it finds the shop there, keeps every row, and says which version it is;
  after your first sign-in the update screen opens, and «ادامه به‌روزرسانی» brings the database along.
- **The update screen says «بعضی محافظ‌های دیتابیس ساخته نشد»** — the host once cut this shop's installation short inside
  a table. The update to 0.13.0 completes such a table; a guard that rows already there break is left out, and the screen
  names the table, the guard and how many rows stand in its way (the report group's «خطاها» says it once). The shop
  works; only that guard is missing, so the database does not stop such rows from being written twice, or without what
  they belong to. Write the screen's text in an issue on the project's GitHub page
  ([Contributing](Contributing.md#proposing-a-change)): it holds names of tables and counts, nothing of your customers.
- **Every address says the page is not found, the panel too, after an update was cut** — the host stopped it at the one
  instant the `public` folder was being replaced. In the host's File Manager, if the shop's folder has no `public`, move
  the one in `storage/updates/previous/` back there; two minutes after the cut, open your panel and press
  «ادامه به‌روزرسانی».
- **The shop answers nothing but errors after an update** — the panel too, so the update screen cannot be opened: put the
  previous version back by hand ([going back](#going-back); the database only if the update had changed it). The reason
  is in the newest file of `storage/logs/`.

## The database's upgrades

Every release that changes the database ships an upgrade for it, `database/upgrades/<version>.php`. The upgrades newer
than the version `storage/installed.lock` records (a lock with a date and no version is 0.1.0's) run in version order, up to the
release's own. The version moves after each one, so an upgrade that fails is where the next try starts. A backup the
version before made restores on the new one too, brought along by the upgrades since
([restoring](Backups.md#restoring)). How an upgrade is written, and the rules it keeps:
[Database](Database.md#upgrades).

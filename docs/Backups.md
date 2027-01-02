[فارسی](fa/Backups.md)

# Backups

«تنظیمات پنل › پشتیبان‌گیری», in the owner's panel and in each agent's: the shop's database saved to a file — downloaded
there, and sent to the report group once a day — and put back from such a file in a few steps. The owner's backup in
the main shop is the whole installation's; any other panel's is its own shop's. The page has four cards: «دریافت
پشتیبان», «ارسال خودکار به گروه گزارش‌ها», «بازگردانی» and «پیش از بازگردانی‌ها». Uploaded pictures, the tutorials' files
and `config.php` are not in a backup: keep them as well ([what a backup leaves out](#what-a-backup-leaves-out)).

## What a backup holds

**The owner, in the main shop**, backs up the whole installation: every shop — the main one and each agent's —, the
servers and their inbounds, the agents' bots, levels, requests, terms and traffic, the servers and plans kept from their
shops, «افزودن زمان و حجم», «هدیه همگانی» and the moves of servers' services, the imports from another bot — their
reports, and what they brought ([Importing from another bot](Importing.md)) —, the exchange rates as last read and
accepted ([Exchange rates](Exchange-Rates.md)), and every shop's settings, «زمان‌بندی کارها» and «نرخ ارز» among them.
Restored, a rate older than «حداکثر عمر نرخ» is too old until it is read again — a first rate again, which a currency
read from one source waits for you to accept ([the first rate](Exchange-Rates.md#the-first-rate)).

**Any other panel** — an agent's, or the owner's with an agent's shop open
([the shop on screen](Panels.md#the-shop-on-screen)) — backs up that shop alone: its customers, their wallets, groups
and notices; its plans and categories, with the servers and inbounds each plan sells on; its services and free tests;
its payment methods and cards; its orders and payments; its discount codes, sales, gifts with a purchase and what each
order was given, loyalty tiers, cashback, gift codes, lucky wheel and draws; its referrals' commissions, gifts and
alerts; its tickets and reviews; its required channels, broadcasts, report group, website and mini app; its bot's
settings, texts and keyboards; and its tutorials — devices, guides and their media, without the files
([Tutorials](Tutorials.md#files-and-backups)). Nothing of the owner's is in it, and nothing of another shop: no server,
nor the agent's bot, terms, suspension or traffic — those are the main shop's, in the whole installation's backup. Nor
what only the owner reads of the shop's own rows: why a delivery failed in full — the panel's address with it — is left
out, and where the owner decided something in the shop (a payment, an order made by hand, a ticket's answer) the file
names «پشتیبانی», as the agent reads it everywhere.

**Never in a backup**, since it is true only now: the sign-ins to a website or the mini app and their codes, a chat with
the bot half-way, the reports waiting to go to a group, the keys that keep a request sent twice from being done twice,
the prizes and gifts of days or traffic on their way to a server, the updates Telegram sent, the panels' live feed, an
import's copy of another bot's data, and the exchange rates' history (the rates read in the last few days). An import
still open comes in the whole installation's backup as it is stored: its panels' connections — the other bot's
passwords — and the database it reads, encrypted with `APP_KEY` ([Importing](Importing.md#the-imports-own-data)).

## Downloading one

«دریافت پشتیبان» › «دریافت فایل پشتیبان» makes a backup now — it may take a few seconds («فایل پشتیبان در حال ساخت
است؛ چند لحظه صبر کنید.») — and the browser saves it: `amobot-backup-installation-<date>-<time>-….json.gz` for the
whole installation, `amobot-backup-<the bot's username>-…` for a shop. It is a gzip of the rows, signed with the
installation's key (`APP_KEY` in `config.php`): it restores in this installation of AmoBot alone.

Keep backup files to yourself: one holds your customers' names, phone numbers, emails and history as they are. The
secrets in it — the servers' panel passwords, the bots' tokens, the payment methods' keys — stay encrypted with
`APP_KEY`.

## In the report group

Each shop's backup also goes to its report group's «پشتیبان‌گیری» topic ([Report group](Telegram-Group.md#the-topics)),
once a day by default: the main shop's group gets the whole installation's, an agent's group its own shop's. It goes in
every shop whose group is connected and whose switch is on — on by default.

The card «ارسال خودکار به گروه گزارش‌ها» has the switch, «ارسال خودکار» — the same as the «پشتیبان‌گیری» topic's in
«بخش‌های گزارش» of «تنظیمات ربات › گروه گزارش‌ها». Its hint says how often the file goes. How often, and from what time
(once a day from 00:00, by default), is the owner's to set, for every shop: «ارسال پشتیبان به گروه» in «زمان‌بندی کارها»
([the task schedule](Running-In-Production.md#the-task-schedule)) — the owner's card links «تنظیمات پنل › زمان‌بندی
کارها», an agent's says «فاصله ارسال را مالک فروشگاه اصلی تعیین می‌کند.».

The card then says when the last one went («آخرین ارسال: …»), or, in a warning, what kept it — «آخرین ارسال (…) انجام
نشد: …», with Telegram's words, or that the file could not be made (the host's disk is full, or `storage` cannot be
written; the log has the exact reason). With no report group connected, a note says one is needed first, and links
«اتصال گروه گزارش‌ها».

A run's time is shared with the other tasks: once it is over, no shop's backup begins in that run. The shops left out —
or never reached, the run having stopped half-way — go first at the next one, before those whose backup went, so no
shop misses out run after run. The file goes up as it is read from the disk, never whole in memory.

The file comes with a caption: what it is of («🗄 پشتیبان کل نصب: همه فروشگاه‌ها، سرورها و نماینده‌ها», or «🗄 پشتیبان
فروشگاه»), the date, its size and rows, and where it is restored. Telegram takes 50 MB at most from a bot: a larger
backup is announced in the topic instead («⚠️ فایل از حدی که تلگرام از ربات می‌گیرد بزرگ‌تر است؛ …») — download it from
the panel.

Everyone in the group can download the file: keep the group to your team.

## Restoring

A restore puts the backup's rows in place of the ones there now: everything changed since the backup was made — orders,
payments, customers, settings — is lost. **Nothing changes until step 3**, and the state you have now is kept first, so a
restore can be taken back. On the card «بازگردانی», in the panel the backup belongs to:

1. **«انتخاب فایل پشتیبان»** — pick the backup (`.json.gz`). A file larger than the host takes in one upload is refused
   before it is sent («حجم این فایل … است؛ هاست فایل بزرگ‌تر از … را نمی‌پذیرد.») — [limits](#limits). While it goes up
   and is checked, the card says «فایل در حال بارگذاری و بررسی است؛ برای فایل بزرگ ممکن است چند دقیقه طول بکشد.» Nothing
   changes yet: the file is checked whole and described under «فایل انتخاب‌شده» — «زمان پشتیبان», «نسخه AmoBot», «محتوا» (the
   whole installation, or which shop) and «ردیف‌ها», with each table's rows in the fold «ردیف‌های هر جدول». What a
   restore would leave out comes next, a line each under «پیش از بازگردانی بدانید:» ([a shop's restore](#a-shops-restore)),
   then a red note of what goes back to the backup's time and what is lost. «انتخاب فایل دیگر» picks another file.
2. **Tick «می‌دانم هرچه بعد از این پشتیبان تغییر کرده، از دست می‌رود.»**, then press the red «بازگردانی» — it works only
   once the box is ticked. «انصراف» drops the file. A checked file waits 30 minutes (the page says until when); after
   that, pick it again.
3. **The state now is kept first**, as a backup of the same kind, and then the file is restored in one transaction: all
   of it, or — when anything fails — nothing. While it runs, «بازگردانی در حال انجام است؛ ممکن است چند دقیقه طول بکشد.»
   The card then says how many rows came back and names the state kept; «دریافت حالت قبل» saves it. A row of the file that
   names one that is not in it — a file this installation wrote should have none — does not stop the rest: it comes back
   without that reference, or, when it cannot stand without it (a payment without its order), is left out with what
   depends on it. The card says how many rows of each table either was.

**When no answer comes** — the host cut a long restore's request, or the connection went —, the restore may be done all the
same, or still at work. The card says so («جوابی نرسید و معلوم نیست بازگردانی انجام شد یا نه؛ …») and drops the file. Wait a
few minutes and look at «پیش از بازگردانی‌ها»: no state with this restore's time there means that it never began; with one
there, look at the latest orders, which are the backup's once it is done. **Do not restore the file again before you
know**: a second restore loses everything the shop recorded since the first.

**One long work at a time.** While a restore runs, no other one starts, in any shop of the installation, nor does an
update or an import from another bot, and the scheduled tasks wait; while one of those runs, a restore does not start,
and the page says which it is ([when a file is refused](#when-a-file-is-refused)). Nothing is lost by that: press
«بازگردانی» again once it is over.

The same is in the bot, «⚙️ مدیریت › ⚙️ تنظیمات › 🧰 تنظیمات پنل › 💾 پشتیبان‌گیری», for a file of up to 20 MB, the most
Telegram hands a bot ([Managing the shop from the bot](Bot-Management.md#settings)).

The card «پیش از بازگردانی‌ها» lists the last three states kept from before a restore, newest first, each with «دریافت»:
should a restore be the wrong one, pick that file in «بازگردانی» and restore it the same way. The oldest goes only once
a restore went through: one that failed leaves them all, and the state it kept besides.

### Whose file, and of which version

**A whole installation's backup** restores only in the owner's panel, in the main shop
([what it replaces](#the-whole-installations-restore)). **A shop's backup** restores only in that shop — in the agent's
panel, or in the owner's with that shop open ([what it replaces](#a-shops-restore)). Another shop's file, or a whole
installation's, is refused there. To take one shop back, use its own file: from its group, or downloaded in its panel; a
whole installation's file restores only whole.

**A file made before 0.11.0** holds each bot's webhook address with its secret, so it is yours, or an agent's for their
own shop: an admin working a bot's «⚙️ مدیریت» — with your seat or an agent's — neither downloads nor restores one, and
the states kept before 0.11.0 are not listed to them, as the bot's screen says.

**A file of an older version** is restored when this version still takes it — any made with AmoBot 0.8.0 or later —,
then brought along by the database upgrades since, as after an update. Those upgrades run once the rows are in, apart
from the restore's own transaction. While the whole installation's run, the shop answers that it is updating; should one
fail, or the host cut the restore short, the rows stay restored and the shop stays so until you open your panel and press
«ادامه به‌روزرسانی» ([Upgrading](Upgrading.md#when-something-went-wrong)). One shop's restore closes nothing: should its
upgrades fail, restoring the same file again runs them again. **A file older than that is refused**, saying which version made it: a version whose upgrade moves data from one
place to another restores no file made before it, whose data would not come back whole. Restore a newer backup, or the
host's own backup of the database ([without the panel](#without-the-panel)). **A file of a newer version** is refused:
update the shop first ([Upgrading](Upgrading.md)).

### What an older file does not hold

A backup holds nothing of a feature its version did not have. What you have of it now is kept as far as it can be, and
the page says it before you confirm.

**The tutorials** ([Tutorials](Tutorials.md#files-and-backups)): a backup made before 0.11.1 holds no «آموزش»: restoring
it leaves each shop's devices, guides, media and their files exactly as they are now (a shop the backup does not bring
back loses them with it). A backup made since 0.11.1 holds them, even when empty, and its restore replaces them. Their
pictures and videos are never in a backup: files no restored item names any more are set aside after the restore, not
deleted — so taking the restore back with its state from «پیش از بازگردانی‌ها» brings those files back with their
items —, and deleted once no state kept from before a restore could name them, after 30 days at most.

**The payment methods' rules** ([Payment methods](Payment-Methods.md#who-may-use-a-method)): a backup made before
0.11.1 holds no allow or block list and no «حداقل عمر حساب». Its restore keeps them as they are now for the customers
and methods it brings back — a blocked customer stays blocked —; the rows of a customer or a method it does not bring
back go with them.

**The cards' groups** ([Payment methods](Payment-Methods.md#cards-for-some-customer-groups)): a backup made before
0.11.2 holds no card's «نمایش به» and no group's «زیرمجموعه‌ها هم عضو شوند». Its restore keeps each card's groups as
they are now wherever both the card and the group are there after it; a card it brings back whose groups are all ones
it does not bring back is switched off, so that it is never shown to everyone — how many are is said first, «خاموش
می‌شود: … کارت بانکی، …», not counting a card that was off in the backup already —; and the groups come back with
«زیرمجموعه‌ها هم عضو شوند» off. Look the cards over afterwards, and switch on again those you give a group. A backup
made since 0.11.2 brings back each card's groups as they were then: a card that was for everyone comes back for
everyone.

**Gifts with a purchase** ([Gifts with a purchase](Purchase-Gifts.md)): a backup made before 0.13.0 holds none. Its
restore leaves the offers you have now as they are; one that gives a free service of a plan the backup does not bring back
needs another plan. What orders were given goes with the orders the restore replaces.

### The whole installation's restore

It replaces everything a backup holds, in every shop. What is never in a backup goes with it: everyone signed in to a
website or the mini app signs in again, a chat with a bot half-way starts over, and the reports waiting for a group are
dropped. An «افزودن زمان و حجم» or a mass gift under way in a backup made before 0.13.0 comes back stopped («لغوشده»): such
a file does not say who had already been given. An import from another bot still open stops at its next step — its copy of the other bot's data is gone —:
start it again. Each bot's webhook secret stays as it is now, so a restore never undoes new secrets made since; a bot
deleted since comes back with none, and gets a new one when you register the webhooks again («ثبت Webhook» in «دریافت
پیام‌ها»). Every restore, a shop's too, keeps the webhook addresses it brings back without their secret.

Each server's «بستن خرید» and «بستن تمدید» come back as the backup has them: look them over afterwards. A backup made
before 0.15.1 holds neither, and leaves both as they are now. Renewals that the restore opens count as opened then, so the
[automatic removal](Bot-Settings.md#ended-services) of ended services counts its hours from that moment. A server whose
services are stopped is [another matter](#what-a-backup-leaves-out).

**No restore signs anyone out of the panels**, yours or an agent's: the panels' sign-ins are not in the database.

### A shop's restore

A shop's restore touches its own rows alone. The owner's stay as they are now: the servers, the agent's bot, terms and
suspension, the servers kept from the shop, and the agent's traffic — a restore gives no traffic back, and takes none.
A plan the owner keeps from sale («پنهان‌شده توسط پشتیبانی») stays as the owner has it now, whatever the file says. So
does what only the owner reads, which the file never holds: why a delivery failed in full, and the owner's own name on
what they decided in the shop.

What is gone since the backup was made is said before you confirm, a line each:

- a plan's server, or inbound, that is no more: left out of the plan;
- an order, a free test or a usage charge whose server is no more: restored without its server;
- **a service on a server that is no more: the file is refused** — restored, it would be a service on no server.

So is what the restore removes from the panels: the [services paid by usage](#services-paid-by-usage) sold since.

A line of the agent's traffic about an order the file does not bring back keeps its amount, and names no order.

What is never in a backup goes with the shop's own rows: its customers signed in to its website or mini app sign in
again, a chat with its bot half-way starts over, and its reports waiting for its group are dropped. Every other shop's
stay as they are, and the panels stay signed in.

### Services paid by usage

The usage of a «پرداخت به ازای مصرف» service ([Pay as you go](Pay-As-You-Go.md)) is counted on its panel, which no restore
changes. So look at these around a restore of a shop that sells them:

- **What was used since the backup.** A shop's restore does not count it again: neither from the agent's traffic, which
  gave it already, nor from the customers' wallets, which are back to the backup's balance without their later top-ups.
  Only the last of it that the agent's traffic had not given yet, under a gigabyte a service, is still charged. **A whole
  installation's restore does count it again**, once: the agents' traffic is back to the backup's too. The wallets pay for
  it without the top-ups made since, so some go into debt and their services go off. Add the lost top-ups to the wallets
  by hand, from your gateways' and your bank's lists; the services come back on by themselves.
- **Services that were off.** One that was off for the wallet in the backup comes back on within a minute or so when its
  customer's restored balance pays for it. One that stays off starts its «حذف سرویس خاموش‌شده» days again from the
  restore, so none is deleted for days that passed before it.
- **Services sold after the backup.** Nothing on the panel would stop them — they have no traffic limit and no end —, so
  a shop's restore removes them: their clients go from the panel within a minute or so — one whose panel does not answer,
  once it does; until then it is on the server's «انتقال سرویس‌ها» card ([Servers](Servers.md#the-clients-a-rescue-left))
  —, what their customers paid is back in their wallets, and the last of their usage is drawn from the agent's traffic.
  How many there are, and a few of their names, is said before you confirm: «حذف می‌شود: …». If more are sold before you
  do, the restore is refused, and you upload the file again to see the new list. **Restoring the state kept from before
  does not bring them back**: they come back as deleted. Sell those customers a new one.
- **Services moved to another server since, or deleted.** One moved stays where it is now, and is counted there. One
  deleted comes back without its client, and reads as ended; nothing is charged for it again.

**A whole installation's restore leaves every client alone**, so a service sold after its backup stays on its panel with no
limit, no end and nobody paying, and one moved since is looked for on its old server. Before it, delete the ones sold
since in «فروش › اشتراک‌ها», or note their names and servers and delete those clients on the panel by hand after it.

## What a backup leaves out

A backup is the database alone. It does not hold, and a restore does not change:

- **The VPN panels.** A restore changes the shop's rows, not a server's clients: a service sold after the backup keeps
  its client on its panel, which the shop no longer knows; one deleted since comes back in the shop without its client.
  The sync reads every running service from its panel again — what it used, when it ends —, and one whose client is gone
  reads as ended. Only the clients of the «پرداخت به ازای مصرف» services sold after a shop's backup are removed, as they
  would run for good, paid by nobody: see [Services paid by usage](#services-paid-by-usage).
  **A server whose services are stopped** («توقف سرویس‌ها», [Servers](Servers.md#stopping-its-services)) stays so after
  any restore, and one that runs stays running, whatever the backup says: its panel is as it was. Its services go with it.
  One stopped now stays stopped and loses none of its time, nor what was added to it since the backup; one that was
  stopped in the backup and runs now runs on, until the end its panel has. Customers told of the stop are not told again,
  and are told when it runs. Only a server the shop does not have now — deleted since, or on a new host — comes back as
  the backup has it, stopped or not.
- **Uploaded files** — `storage/uploads/`: the mini apps' logos, the receipts and tickets' pictures uploaded on a website
  or in a panel, the QR backgrounds, and the tutorials' pictures, videos and files (`storage/uploads/tutorials`). Keep a
  copy of the folder (the host's File Manager compresses it). A tutorial's item restored without its file shows
  «فقط در ربات» while the shop's bot still holds it by Telegram's file id, else «فایل در دسترس نیست», skipped for
  customers until it is added again.
- **`config.php`** — the database's settings, the owner's login, the main bot's token, `APP_URL`, and `APP_KEY`: the key
  every backup is signed with and the secrets in it are encrypted with. A backup restores only where `config.php` has
  the same `APP_KEY`: keep a copy of the file with your backups.
- What already left the shop: the messages its bots sent, the money a gateway took.

## Moving to another host

1. On the new host, make the database and upload a release — the version the shop runs, or a newer one
   ([Installation](Installation.md#shared-hosting), steps 1 to 3).
2. Before opening the installer, upload the old `config.php` into the app's folder: the installer keeps its `APP_KEY`.
3. Run the installer ([the web installer](Installation.md#the-web-installer)): the new database's settings at «دیتابیس»,
   the new address at «سایت و ربات». The panel's login is the one `config.php` brought, unless you set another.
4. Sign in, open «تنظیمات پنل › پشتیبان‌گیری» in the main shop, and restore the whole installation's backup on its card
   «بازگردانی». Your Telegram accounts are not linked on the new host: link them again from «تنظیمات پنل › ورود به
   پنل», card «مدیریت از ربات» ([Managing the shop from the bot](Bot-Management.md)).
5. Put `storage/uploads/` back with the host's File Manager.
6. Register the webhooks again («تنظیمات پنل › ربات تلگرام», «ثبت Webhook» on the «دریافت پیام‌ها» card), and set the
   cron up with the line the panel makes ready ([Installation](Installation.md#shared-hosting), steps 5 and 6).

A backup larger than the new host takes in one upload: raise the host's limit first ([limits](#limits)), or move the
database with the host's own tools ([without the panel](#without-the-panel)).

## Without the panel

The host's own backups keep what the panel's cannot — the files — and take a database of any size. Back these up
together:

- **The database** — with the host's backups (cPanel › *Backup*, or the host's backup service), or phpMyAdmin's
  *Export*.
- **`config.php`** and **`storage/uploads/`**, as above.
- **`storage/installed.lock`** — the mark that the shop is installed (a shop without it opens its installer), and the
  version the database is at, which tells an upgrade where to start. Keep the one taken with the dump.

The rest of `storage/` — logs, sessions, caches, the updater's files, `storage/backups/` — needs no backup.

To restore: put a release's files back (the one the shop ran, or a newer one), then `config.php`,
`storage/installed.lock` and `storage/uploads/`; import the dump into the database `config.php` names (phpMyAdmin's
*Import*); and when the release is newer than the backup, open «تنظیمات پنل › به‌روزرسانی» and press «ادامه
به‌روزرسانی»: it brings the database along, as after an upgrade by hand ([Upgrading](Upgrading.md#by-hand)). On a new
address, set `APP_URL` («تنظیمات پنل › برنامه»), then the webhooks and the cron as in step 6 above.

The files you put back must belong to the user PHP runs as: the app makes its files for that user
([file ownership](Running-In-Production.md#file-ownership)).

## Limits

- **An upload** may be as large as the smaller of the host's PHP settings `upload_max_filesize` and `post_max_size`; the
  card «بازگردانی» shows that limit under its button. A larger file is refused before it is sent («حجم این فایل … است؛
  هاست فایل بزرگ‌تر از … را نمی‌پذیرد.»), or by the host where PHP does not say its limit («فایل بزرگ‌تر از چیزی است که
  هاست می‌پذیرد …»): raise both in the host's PHP settings (cPanel › *MultiPHP INI Editor*), `post_max_size` a little
  above `upload_max_filesize`.
- **The panel waits up to 15 minutes** for a backup to be made and downloaded, a file to be uploaded and checked, or a
  restore to finish.
- **Telegram** takes 50 MB at most from a bot; a larger backup is downloaded from the panel.
- **What stays fixed**: three states kept from before a restore, for each kind (the whole installation's, and each
  shop's); an uploaded file waits 30 minutes for its restore; a backup made for a download is deleted after an hour, as
  is what a write left half-made (a full disk). All of them are in `storage/backups/`, which the web never reaches.

## When a file is refused

| The page says | Why |
|---|---|
| «فایل پشتیبان را انتخاب کنید.» | No file came with the request: choose the backup file again |
| «آپلود فایل ناتمام ماند؛ دوباره تلاش کنید.» | The file did not arrive whole — the connection dropped on its way, or the host did not keep it: send it again |
| «این فایل، فایل پشتیبان AmoBot نیست.» | It is no backup of AmoBot |
| «این فایل پشتیبان ناقص است یا تغییر کرده، یا در نصب دیگری از AmoBot ساخته شده است؛ …» | Cut short, changed, or signed with another `APP_KEY`: only a file this installation made, unchanged, is restored. On a new host, put the old `config.php` back |
| «این پشتیبان با AmoBot … ساخته شده که از نسخه این فروشگاه (…) تازه‌تر است؛ …» | Made by a newer version: update the shop first |
| «این پشتیبان با AmoBot … ساخته شده و نسخه این فروشگاه (…) نمی‌تواند آن را بازگرداند؛ …» | Made by a version older than this one restores — its data would not come back whole ([restoring](#restoring)): restore a newer backup, or the host's own |
| «این پشتیبان کل نصب است و فقط از پنل مالک، در فروشگاه اصلی، بازگردانده می‌شود.» | A whole installation's backup, in a shop's panel |
| «این پشتیبان یک فروشگاه است، نه کل نصب؛ …» | A shop's backup, in the owner's panel in the main shop: open that shop first |
| «این پشتیبان فروشگاه دیگری است (…)؛ …» | Another shop's backup |
| «این پشتیبان ردیف‌هایی دارد که از آن این فروشگاه نیستند؛ بازگردانده نمی‌شود.» | It holds a table or rows outside what its kind of backup holds — another shop's in a shop's backup. A file this installation wrote never does, short of a bug: report it ([Contributing](Contributing.md)) |
| «این پشتیبان … سرویس روی سرورهایی دارد که دیگر نیستند (…)؛ …» | Services on servers deleted since ([a shop's restore](#a-shops-restore)) |
| «این فایل پشتیبان پیش از نسخه 0.11.0 ساخته شده و رمز Webhook ربات‌ها در آن است؛ …» | Made before 0.11.0, sent from a bot's «⚙️ مدیریت» by an admin: only you, or the agent in their own shop, restore it ([restoring](#restoring)) |
| «بازگردانی انجام نشد و چیزی عوض نشد: دیتابیس ردیفی از جدول … این پشتیبان را نپذیرفت، چون ….» | A row of the file clashes with one another shop has now, or holds a value this version's database does not take. Restore another backup, and report it ([Contributing](Contributing.md)) with the table's name |
| «این فایل دیگر آماده بازگردانی نیست. …» | Uploaded more than 30 minutes ago, or restored already: a state of that moment in «پیش از بازگردانی‌ها» says a restore of it began |
| «یک بازگردانی همین حالا در جریان است؛ تا تمام شدنش صبر کنید.» | One restore runs at a time in the whole installation, any shop's: wait for it, then press «بازگردانی» again |
| «نسخه تازه همین حالا در حال نصب است؛ …» | An update is being installed, or taken back: a few moments, then again |
| «انتقال از ربات دیگر همین حالا در جریان است؛ …» | An import is reading or writing in the main shop: wait for it to end, or cancel it — a whole installation's restore would take away what it brought |
| «کارهای زمان‌بندی‌شده هنوز در حال اجرا هستند؛ …» | A restore holds the scheduled tasks off while it works, and waited a minute for the run under way to end: press «بازگردانی» again a minute later |
| «حجم این فایل … است؛ هاست فایل بزرگ‌تر از … را نمی‌پذیرد.» | Larger than the host takes in one upload: the page did not send it ([limits](#limits)) |
| «فایل بزرگ‌تر از چیزی است که هاست می‌پذیرد (…)؛ …» | Larger than the host takes in one upload ([limits](#limits)) |

## Watch out for

- **Restore the right file**: everything since it was made is lost. The state before is kept, three deep, in «پیش از
  بازگردانی‌ها» — press «دریافت فایل پشتیبان» yourself too when in doubt.
- **Keep `config.php` with your backups.** Lost, or its `APP_KEY` changed, no backup made before restores, and the
  secrets in the database cannot be read.
- **Keep `storage/uploads/` too**: a backup has no picture, video or file in it — the tutorials' neither.
- **Everyone in the report group gets the shop's data**: keep the group to your team.
- **A backup made before 0.11.0 holds the bots' webhook secrets**, in the webhook addresses the shops kept; one made
  since holds none in the clear — the address is written without its secret even while the database still holds it
  whole. If anyone else could reach an older one, make new secrets ([Releases](Releases.md)).
- **Customers' passwords and two-factor sign-ins come back as the file has them**: one who changed a leaked password
  since has the old one again, and a site admin removed since is one again. The panels' own logins are in no backup —
  the owner's is `config.php`'s —, and an agent's «خروج از مرورگرهای دیگر» since the backup stands. So does who is the
  owner in the bot («مدیریت از ربات»): a whole installation's restore links no Telegram account you let go since the
  backup, nor makes it an admin again by its link, and one you linked since stays linked.

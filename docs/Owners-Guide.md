[فارسی](fa/Owners-Guide.md)

# Owner's guide

The shop is run from a panel: the owner's at `/admin/`, and each agent's — a reseller with a bot and a shop of their own
— at `/agent/` ([The panels](Panels.md)). These pages go through the panels a screen at a time: what each is for, how
the common tasks are done, and what to watch out for. The panels speak Persian; their words are quoted here in «» as
they show them, and a path such as «فروش › پرداخت‌ها» is a group of the sidebar and its page.

Everything here works the same in an agent's panel for the agent's own shop, except where a page says it is the owner's
alone: the servers, the agents, the mass gift («هدیه همگانی»), custom services, services added by their link, and the
installation's settings («تنظیمات پنل» — an agent's has «ظاهر» and their own shop's «پشتیبان‌گیری») with the import from
another bot among them.

Away from a computer, the same shop is run from the bot's private chat: link your Telegram account once, and
«⚙️ مدیریت» opens the panel's sections as the bot's menus — for an agent in their own bot, and for the shop's admins,
whose role alone gives them your access in the main bot ([Managing the shop from the bot](Bot-Management.md)).

## Setting a shop up

A new shop sells once it has a bot, a server, a plan and a way to pay. In order:

1. **The bot** — its token goes in «تنظیمات پنل › ربات تلگرام» (the installer may have taken it already), and Telegram
   is pointed at the shop with «ثبت Webhook» on the same screen
   ([how the bot receives updates](Running-In-Production.md#how-the-bot-receives-updates)). The scheduler must run too:
   the cron line of «تنظیمات پنل › پیشرفته» ([Installation](Installation.md#shared-hosting), step 6). The dashboard's
   «وضعیت سیستم» card says whether the bot gets its updates and the scheduler runs.
2. **A server** — «سرورها» › «افزودن سرور»: a VPN panel's address and its API token (or a username and password),
   tested, then saved; then mark which of its inbounds the shop sells on ([Servers](Servers.md)) — a panel none of the
   connectors speaks is a «پنل سفارشی», its recipe built from the panel's API description where it publishes one
   ([Custom panel](Custom-Panel.md)). Its customers get
   each service's subscription link; «تحویل سرویس» hands them its configs instead, or both — or, on a panel that gives
   them, a username and password ([what customers get](Servers.md#what-customers-get)).
3. **A plan** — «فروشگاه › پلن‌ها» › «افزودن پلن»: its name, price, traffic, days and devices, and the server it is sold
   on ([Plans](Plans.md)). Categories are optional.
4. **A way to pay** — the wallet is built in; for card-to-card payments add your card in «فروشگاه › روش‌های پرداخت»
   (confirmed by the bank's SMS with no receipt, if you wish, through ForApp or Rikhtam: [«تایید خودکار
   واریز»](Payment-Methods.md#confirmed-by-the-banks-sms)), and for payments confirmed without a receipt an online
   gateway — CubePay, Zarinpal, AtlasPay, AbanGateway, AqayePardakht, Variza, Bluepal, Rialit, Rikhtam's crypto
   payments, NOWPayments, Zibal, NextPay, BitPay.ir, Vandar, PayPing, PayStar, OxaPay, Crypto Pay, CoinPayments or
   Telegram Stars —, or a coin straight to your own wallet, on TON, TRON or BNB Smart Chain ([Payment
   methods](Payment-Methods.md)).
5. **The bot's rules and words** — the support contact, required channels, top-ups, renewals, the prices of extra
   traffic and time, reminders and the removal of ended services in «تنظیمات ربات» ([Bot settings](Bot-Settings.md));
   the welcome, the texts and the menu in «ربات › متن‌های ربات» and «ربات › کیبوردها»
   ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md)); how to connect, device by device, in «ربات › آموزش‌ها» —
   the shop starts with guides to the common apps; add your own pictures and videos ([Tutorials](Tutorials.md)).
6. **The report group** — a Telegram group of you and your team, where sales, receipts, failed deliveries and tickets
   arrive with buttons to act on them, and the shop's backup once a day ([Report group](Telegram-Group.md)). The buttons
   work only for whoever manages the shop from its bot, so link your own Telegram account first: «تنظیمات پنل › ورود به
   پنل», card «مدیریت از ربات», «ساخت لینک» ([Panel settings](Panel-Settings.md#the-panels-login)). A helper of yours starts
   the bot, then becomes its admin from their row's menu in «فروش › کاربران» («مدیر ربات کردن») — which gives them your
   access in the main bot, too.
7. **Then, as the shop grows**: [free test accounts](Test-Accounts.md), plans
   [paid as they are used](Pay-As-You-Go.md), [discounts](Discounts.md),
   [gifts with a purchase or a renewal](Purchase-Gifts.md), [loyalty tiers and cashback](Loyalty-Cashback-And-Draws.md),
   [gift codes and the lucky wheel](Gift-Codes-And-Lucky-Wheel.md), the [referral program](Referrals.md),
   [agents](Agency.md) with bots of their own, the shop's [mini app](Mini-App.md) inside Telegram, and a
   [website](Website.md) of the shop's own.

**Moving from another bot?** Add its panels as servers (step 2), then bring its customers, their wallets and services,
its plans, codes, channels and cards — and its payment methods, settings, guides and tickets — over in «تنظیمات پنل ›
انتقال از ربات دیگر» — nothing changes on the panels, and customers are told nothing
([Importing from another bot](Importing.md)); for the import you keep, stop the other bot before taking its backup.
Then check the plans, cards and payment methods it brought, switch on what came off once you have looked, and go on
from step 4.

Try it as a customer before telling anyone: `/start` the bot, buy the cheapest plan with a card, send a receipt, and
approve it in the panel.

## Day to day

| What | Where |
|---|---|
| What waits on you | The dashboard's «نیازمند توجه»: receipts to review, payments held for you, orders stuck, tickets waiting on an answer, reviews to decide, servers whose panel failed — and apart, uncounted, what waits on customers: services ending soon, unpaid orders. Each is a link to its list ([The panels](Panels.md#the-dashboard)) |
| Receipts | «فروش › پرداخت‌ها», the «در انتظار بررسی» tab — or «✅ تایید» and «❌ رد» under the receipt in the report group ([Orders and payments](Orders-And-Payments.md)) |
| Paid orders not delivered | «فروش › سفارش‌ها», the «نیازمند رسیدگی» tab: retry once the server is back ([Orders and payments](Orders-And-Payments.md#orders)) |
| An online payment held for support | The report group's «خطاها» says so once, «فروش › پرداخت‌ها» lists it under «نگه داشته شده», and the payment's dialog says why: check it at the gateway and settle it with the customer ([Orders and payments](Orders-And-Payments.md#a-payment-held-for-support)) |
| Customers' questions | «پشتیبانی» — or a reply in the report group's «تیکت‌ها» topic ([Support tickets](Support-Tickets.md)) |
| Reviews to publish | «نظرات», the «در انتظار بررسی» tab ([Reviews](Reviews.md)) |
| One customer | Their page: their name anywhere in the panel leads there ([Customers](Customers.md)) |
| One service | «فروش › اشتراک‌ها»: its link, usage, days and traffic added, switched off, moved, deleted ([Services](Services.md)) |
| A server down | Its page says why; its services' days can be made good afterwards, or its services rescued to another server ([Servers](Servers.md#moving-its-services)) |
| News for everyone | `/broadcast` in the bot; «ربات › ارسال همگانی» follows and controls the runs ([Broadcasts](Broadcasts.md)) |
| The day's figures | Every day in the report group's «گزارش روزانه» topic: income, sales, the plans sold most, the agents' sales ([Report group](Telegram-Group.md#the-daily-report)); any range on the dashboard |
| A backup | Every day in the report group's «پشتیبان‌گیری» topic; at any time, and a restore, in «تنظیمات پنل › پشتیبان‌گیری» — keep `config.php` and `storage/uploads/` with them ([Backups](Backups.md)) |

The menu counts what waits beside its entries — «پشتیبانی», «نظرات», «سفارش‌ها», «پرداخت‌ها» —, and every list follows the
shop live: there is no need to reload.

## The pages

| Page | What it covers |
|---|---|
| [The panels](Panels.md) | Signing in, the shop on screen, the menu, the dashboard, lists, live updates, failures |
| [Managing the shop from the bot](Bot-Management.md) | «⚙️ مدیریت» in the bot's private chat: your Telegram account linked, an agent's, the shop's admins and their seat, the home — its queues, the bot's switch, «⚡️ کلیدهای اصلی» —, the search and the settings search, the menus, typed answers |
| [Servers](Servers.md) | The VPN panels the shop sells on: adding one, what its customers get (the subscription link, configs, both, or a username and password), the packages of a panel that sells them, its inbounds, its health, days and traffic for its services, moving them all to another server |
| [Custom panel](Custom-Panel.md) | «پنل سفارشی»: a panel none of the connectors speaks, its HTTP API described in a recipe — built from the panel's API description, the editor, the placeholders, the full test run that lets it sell or selling without it, what it offers, a worked example |
| [Plans](Plans.md) | Plans, the servers they are sold on, and their categories |
| [Pay as you go](Pay-As-You-Go.md) | «پرداخت به ازای مصرف»: plans without a term or a quota, whose usage the customer's wallet pays as it is used — making one, the servers that can carry it, the charges, when a service goes off and comes back, agents' shops |
| [Payment methods](Payment-Methods.md) | The wallet, card-to-card, the automatic approval of receipts, and the online gateways |
| [Exchange rates](Exchange-Rates.md) | «نرخ ارز»: the rates a price written in dollars, Tether or another currency comes to Toman at, and a payment method in another currency asks at — their sources, rules and alerts, and what waits while a rate is not usable |
| [Customers](Customers.md) | The customers, a customer's page, bans and the bot's admins, groups, the wallet |
| [Orders and payments](Orders-And-Payments.md) | Receipts, approvals, rejections, refunds, reminders, stuck orders |
| [Services](Services.md) | Customers' services: read, extended, switched, moved, deleted — and what runs by itself |
| [Test accounts](Test-Accounts.md) | Free tests in the bot: each server's terms, the shop's quota, the clean-up |
| [Services added by their link](Service-Claims.md) | A client made by hand on a panel, added to a customer's account when they send its link |
| [Custom services](Custom-Services.md) | A service the customer builds of the traffic and days they choose, priced by tiers |
| [Support tickets](Support-Tickets.md) | Answering customers, from the panel and from the report group |
| [Reviews](Reviews.md) | Customers' reviews from the website and the mini app: approved, rejected, deleted |
| [Discounts](Discounts.md) | Discount codes, timed sales and a customer's own discount, and how they add up |
| [Gifts with a purchase](Purchase-Gifts.md) | «هدیه همراه خرید»: days, traffic, devices, wallet credit, a free service or a code that come with a plan bought or renewed — all of them, one the customer picks, or a lucky box; ready recipes, when each arrives, refunds, the report |
| [Loyalty, cashback and draws](Loyalty-Cashback-And-Draws.md) | Loyalty tiers, cashback rules and the nightly draw |
| [Gift codes and the lucky wheel](Gift-Codes-And-Lucky-Wheel.md) | Codes worth Toman or a free service, and the bot's wheel |
| [Referrals](Referrals.md) | Invite links, commissions, start gifts, plan rewards and fake-referral alerts |
| [Agency](Agency.md) | Agents with bots and shops of their own, their levels and their traffic |
| [Broadcasts](Broadcasts.md) | Messages to many customers, and gifts of days and traffic to all of them |
| [Report group](Telegram-Group.md) | The shop's Telegram group of reports, and acting from it |
| [Bot settings](Bot-Settings.md) | The bot's switches and rules |
| [Bot texts and keyboards](Bot-Texts-And-Keyboards.md) | Every word the bot says, and its menu ([reference](Bot-Texts-Reference.md)) |
| [Tutorials](Tutorials.md) | How to connect, device by device: each app's steps, install links, «اتصال سریع» address, pictures and videos — in the bot, the mini app and on the website |
| [Website](Website.md) | A shop's own website: its address, sign-ins, captcha, reviews, and the bot's admins working the shop from it |
| [Mini app](Mini-App.md) | The shop inside Telegram: what customers do in it, switching it on, its look, the bot's buttons that open it |
| [Panel settings](Panel-Settings.md) | The installation's own settings, the owner's login, the look, the backups ([Backups](Backups.md)), the task schedule, AmoBot's update |
| [Importing from another bot](Importing.md) | Another bot's customers, wallets, services, plans, codes, channels, cards, payment methods, settings, guides and tickets, brought into the main shop |

The customer's side of every screen — what the bot shows and says — is the [Bot guide](Bot-Guide.md).

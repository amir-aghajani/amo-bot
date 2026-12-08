[فارسی](fa/Roadmap.md)

# Roadmap

Rough order of work. Items marked ✅ exist in the code today; `[ ]` are open.

## Foundation
- ✅ Project skeleton, DI container, the shop's configuration in one `config.php` (no environment, no `.env`), logging (secrets taken out of the shop's log), sessions; PHP answers JSON only (one error shape) — the panels are static files
- ✅ Persian-only UI (bots, panels, installer), RTL panels with Vazirmatn, Persian digits and Jalali dates
- ✅ The schema in one file, `database/schema.php`, `db:rebuild` to follow an edit with the rows carried over, and from the first release on an upgrade for every change (`database/upgrades/`)
- ✅ Drivers, one family each — VPN panels, payment gateways, databases, mail, captchas: a new one is a class and its registration
- ✅ Database drivers: MySQL / MariaDB for a shop, SQLite for the tests and a developer
- ✅ CLI, a developer's tools (and the shop's, on a host with a terminal): db:rebuild, bot:poll, bot:webhook:set/delete, bot:info, panel:probe, schedule:run
- ✅ Panel connectors: the provider contract, 3X-UI and PasarGuard drivers
- ✅ Gateway contract + wallet & manual (card-to-card) drivers, and online gateways — CubePay first (card-to-card confirmed from the bank's text message, and crypto)
- ✅ Order / payment / provisioning services, every state change a compare-and-swap; one checkout for the bot and the website; support's wallet credits and debits, an agent's traffic adjustments and ticket answers made once however often the panel sends them (`Idempotency-Key`)
- ✅ Telegram: Bot API client, dispatcher (each update served once), session state, gates, webhook + long polling for every bot at once
- ✅ PHPUnit (SQLite), PHPStan level 6 with dead-code detection (code only the tests call counts as dead), PHP-CS-Fixer; every route walked for its guards
- ✅ API contract: `resources/api/openapi.yaml` describes every operation, request body and answer; every request and response of the HTTP tests (and of the panels' tests) is validated against it, and the panels' TypeScript types — each write typed by its path — are generated from it (`pnpm api:types`)
- ✅ Production hardening: security headers and a sandboxing policy on every PHP answer, HSTS, trusted proxies for the visitor's address, sign-in throttles that fail closed, uploads judged by their bytes, request bodies read to 1 MiB, a failure's details never shown to a visitor, a chat that floods a bot left unanswered
- ✅ Failures in one shape with a request id (`X-Request-Id`, on every log line, «کد پیگیری» in the panel); the panels' own crashes reach the shop's log
- ✅ Performance: indexes for measured queries (a shop of 50,000 customers), no query per row (a lazy load fails the tests), the poller's scheduler in a process of its own
- ✅ The shop's time zone: times kept in UTC, shown in `APP_TIMEZONE` by the bot and both panels
- ✅ Email: SMTP, the host's own mail or Resend, set from the panel with a test send
- ✅ Documentation: one tree in `docs/` for the repository, the wiki and GitHub Pages, its references generated from the code — `config.php`, the bot's texts and the API (with `docs/openapi.json`)
- [ ] The time columns moved from `TIMESTAMP` to `DATETIME` (an upgrade that keeps them in UTC): MySQL's `TIMESTAMP` ends at 2038-01-19, so until then no moment past `LocalTime::LAST_DAY` is kept — a purchase, a renewal, extra time, a prize, days given or an agent's term that would end later is refused with a message naming that day ([Database](Database.md#time-and-the-2038-bound))

## Customer flows (bot)
- ✅ Buy plan: plan details → choose server → choose how to pay (wallet / card receipt / an online gateway's page) → what the server delivers: the subscription link, the client's configs each on its own, or both, or a username and password, alone or beside the link («تحویل سرویس»); clients named by the owner's pattern (`username_n` / `USER_n` by default) or the buyer's choice, with the Telegram id in the comment
- ✅ My services: paged list, one screen per service (status, usage, expiry, last connection, online now; the row's last numbers when the panel is down), the link on request (QR card or text), the configs (each a tap to copy, their QR cards on request) and a username and password (each a tap to copy), «تغییر لینک», «تمدید خودکار», renewal by hand, a report of a problem (a support ticket about the service)
- ✅ Wallet: balance + ledger, top-up by preset or typed amount through the checkout; support's credit/debit from the users table
- ✅ Notifications: payment settled / rejected / refunded, an online payment that came after its order closed gone to the wallet, a service ending soon or its traffic running low («یادآوری»), a service granted, moved, switched off or deleted, an automatic renewal
- ✅ Referrals («زیرمجموعه‌گیری») and agency («نمایندگی»): invite links and commissions; agents' requests, levels, prepaid traffic and a bot of their own
- ✅ Support tickets: opened and answered in the bot, in the mini app, on the website, from both panels and from the report group
- ✅ «آموزش»: each shop's own tutorials by device — every app's steps, install links, quick-connect address, pictures,
  videos, files and links —, from defaults; in the bot, the mini app and on the website, edited in both panels and in the
  bot ([Tutorials](Tutorials.md))
- [ ] Tutorials: the main shop's offered to agents' shops as they are, and tutorials of a plan's own
- ✅ Extra traffic and time for a service («حجم و زمان اضافه»), hourly plans, first-purchase and agent prices
- ✅ Discounts and rewards: discount codes, timed sales, a customer's own discount, loyalty tiers, cashback, gift codes,
  the lucky wheel, a nightly draw among the day's buyers, referral start gifts and plan rewards with fake-referral alerts
- ✅ Free test accounts («اکانت تست»): taken in the bot from the menu, `/free` or a start link, on each server's own
  terms (traffic, hours, from the first connection or from the moment it is made), by each shop's quota; removed by
  themselves once they end; in an agent's shop drawn from the agent's traffic
- ✅ Services added by their link, custom services built by the customer (tiered prices), extra devices
  («کاربر اضافه»), a service given to another customer, the renewal window and the renewal methods (extend, reset
  traffic + add days, reset time + carry traffic)
- ✅ Wallet transfers («انتقال موجودی»): money sent from the wallet to another customer of the shop by their Telegram
  id, in the bot and on the website — no fee, never an agent's credit, within the owner's least, most and daily cap
- ✅ Card-to-card payments: buttons that copy the card and the amount, the card's message protected from forwarding and
  saving, one receipt waiting at a time, a card drawn at random among the method's cards with room today, support's
  private chat in place of a card; top-up buttons of random amounts, and a sum of its own for every card top-up
- ✅ Card payments confirmed by the bank's deposit SMS, with no receipt («تایید خودکار واریز»): a sum of its own for every card payment, the SMS brought by ForApp or by Rikhtam, a deposit attached to its payment by hand
- ✅ Online payments (CubePay, Zarinpal, AtlasPay, AbanGateway, AqayePardakht, Variza, Bluepal, Rialit, Rikhtam's crypto, NOWPayments, Zibal, NextPay, BitPay.ir, Vandar, PayPing): the gateway's page — or its card in the bot —, «🔄 بررسی پرداخت», delivered as soon as the gateway says it was paid, a payment that does not fit held for support
- [ ] Subscription link endpoint `/sub/{uuid}` of our own (today the panel's native subscription URL is handed out)

## The shop's website
- ✅ The Store API: every shop's website (the main shop's and each agent's) on one versioned, described API — sign-in by Telegram, Google or an email and password, two-factor sign-in, accounts merged, the catalogue, the checkout with receipts, services, wallet, referrals, notices, support tickets
- ✅ A captcha on the website's forms — Cloudflare Turnstile or ALTCHA (open source, no third party) — and for the site's own forms, judged by the shop for its backend
- ✅ Customers without Telegram, reached by email
- ✅ Reviews: switched on per website, written there by a customer or — behind the captcha — a guest, decided by support in the panels (or the website's admin side), the approved ones shown with their average — a captcha, a pace and a cap on what waits
- ✅ The shop's admins on the website: the panels' daily work under `/admin` for the bot's admins — let in, a strong sign-in asked and grants given from the panel; an admin's sign-in works for 12 hours, and a granted operation or a payment's approval asks one made in the last 15 minutes; no admin decides about themselves, every change logged with who made it
- ✅ Online payment gateways at the website's checkout: the gateway's page, the payment asked about on the customer's word
- ✅ Discount codes at the website's checkout (`discount_code`, priced first with `POST /discount-codes/check`), gift codes
  redeemed there, and loyalty standing in `GET /me`
- [ ] An AI support assistant
- The site's own content (blog, FAQ, app downloads) stays the site's.

## The Telegram mini app
- ✅ The shop's customer side inside Telegram, shipped with AmoBot and served on the shop's own address (`{APP_URL}/app/{key}/`) as a third door of the Store API: the same account, services, wallet and rules as the bot and the website; every shop its own (each agent's too), switched on and styled in «مینی‌اپ تلگرام» — its name, colour, logo, announcement, full screen and reviews
- ✅ Signed in by the launch data Telegram signs with the bot's token, no password; what moves a service or money away asks a recent sign-in — the launch's first 15 minutes, or the device's fingerprint or face
- ✅ Home (services, wallet, banners, shortcuts, notifications); buying (categories, locations, the plans' labels, discount codes, the custom builder, the free test); paying by the wallet, a card receipt or an online gateway; services (the QR card, quick connect to the apps the shop's tutorials name, renewals, extras, a name of the customer's own, handing over, adding by link); the wallet (top-ups, history, invoices kept as pictures, gift codes, transfers); the club (loyalty, cashback, the lucky wheel, the nightly draw, referrals); support as a chat with read ticks and ratings; the tutorial with connection guides; reviews; the account (an email added, the fingerprint, sessions, the phone number)
- ✅ The bot opens it: its menu button beside the message box, and «📱 اپلیکیشن فروشگاه» in its menu

## Panels
- ✅ Two panels from one React project: the owner's (`/admin/`, each tab in the shop its address names) and an agent's (`/agent/`, their shop only, signed in by a one-time link from the main bot) — the Claude Console's design language, light and dark
- ✅ Live: lists, counts, the dashboard and open detail modals follow changes within seconds (the change feed) — the owner's panel every shop's, an agent's panel and the website's admins their own shop's
- ✅ Dashboard; servers (checks, inbounds for sale, «افزودن زمان و حجم»); plans and categories; custom services; payment methods; users and their groups; orders, payments (receipts reviewed one after another with «بعدی», approve / reject / refund / retry, «استعلام از درگاه» for an online one) and subscriptions (sync, extend, switch, move, transfer, delete); referrals; agents; support tickets
- ✅ Lists: paged on the server, sorted by a column, filtered (status, customer, server, a range of days in the Jalali calendar), searched (`#12` is that row), the view kept in the address; the stuck-orders queue («نیازمند رسیدگی»), the receipts to review and the tickets waiting on an answer counted in the menu
- ✅ A customer's page: their services, payments, orders and tickets, wallet, referrals, groups, agency, website account
- ✅ Extend one service: days and traffic on top of what it has (an agent's GB from their traffic)
- ✅ Bot: keyboards editor (premium-emoji icons), bot texts editor (Telegram HTML checked as Telegram reads it, live preview), settings (master switch, phone, required channels, wallet, wallet transfers («انتقال موجودی»), card-to-card payments («پرداخت کارت به کارت»), renewal, extras, reminders, the removal of ended services, client usernames, services added by their link, service transfers, QR card), report group with topics and buttons, broadcasts («پیام همگانی», «هدیه همگانی»)
- ✅ Settings: the panel's own configuration in `config.php` (application, database, Telegram, email, advanced), the cron line for cPanel's Cron Jobs ready to copy, the bots' webhooks set or removed, the owner's login changed and recovered without a shell; the website's and the mini app's settings in both panels
- ✅ Failures drawn one way (what failed, why, what to do, the request's id), offline and stale-build handling
- ✅ «تخفیف و جوایز»: discount codes, sales, loyalty tiers, cashback, gift codes, the lucky wheel and the nightly draw;
  a customer's own discount on their page; several plans' prices changed at once
- ✅ Servers: a SOCKS5 proxy per server, for a panel the shop's host cannot reach directly; «انتقال سرویس‌ها», every
  shop's services on a server moved to another in the background — by migration, or by rescue when its panel is down
- ✅ Payments: each method's least and most amount (the wallet's too), several cards per card-to-card method with a
  daily cap each, and the receipts waiting for review rejected in bulk — those ticked, or every one waiting
- ✅ «افزودن سفارش» on a customer's page: an order support makes by hand — free, from the wallet or paid outside the
  shop —, delivered at once
- ✅ Agents: servers and plans hidden from an agent's shop, an end date and a monthly minimum purchase of traffic, warned
  of ahead, then the shop's selling suspended — never its bot —; the owner's «توقف فروش» and «ادامه فروش» too
- ✅ «انتقال از ربات دیگر»: another bot's customers, wallets, services (as they stand on their panels), plans, codes,
  required channels, cards, payment methods, settings, guides and tickets brought into the main shop from its backup or
  its database, reviewed first, never twice —
  Faoxima's and MirzaBot's first, each other bot a migrator driver
- ✅ The shop managed from its bot («⚙️ مدیریت», `/admin`): every section of the panel as the bot's own menus in the
  private chat, no web page, every read and write through the panel's own API; the owner from a Telegram account linked
  by a one-time link, in any shop, an agent in their own bot, the shop's admins with the seat of the bot they write to —
  the owner's in the main bot —; the bot's on/off switch and «⚡️ کلیدهای اصلی» on its home
- [ ] Activity log

## Scheduled tasks
- ✅ Auto-approval of unreviewed receipts, paid orders a dying process left undelivered resumed, walked-away checkouts dropped, broadcasts in batches, automatic renewal, the next renewed period, grants, the periodic sync of every running service, reminders, the removal of ended services and free tests, the moves of servers' services and the clients they left on panels that answer again, the online gateways' unpaid payments asked about, the agents' terms of selling checked every hour by default, the report groups' queue, the housekeeping — one run's time shared over them
- ✅ «زمان‌بندی کارها»: how often each task runs, and the times a few of them decide by (an unpaid order's hours, the online gateways' asking, how long notices, tickets' pictures and the report groups' messages are kept), the owner's for the whole installation — the old fixed values the defaults

## More connectors and gateways
- ✅ Marzban (0.8 and later), its token kept across requests
- ✅ Rebecca (1.0 and later), by an admin's API key, its services sold as inbounds
- ✅ Remnawave (2.1 and later), by an API token through its HTTPS proxy (an auth portal's key too), its internal squads
  sold as inbounds
- ✅ NX-Panel (0.1 and later), by an API token with its scopes checked, its templates sold as inbounds
- ✅ Hiddify Manager (10.50 and later), by an admin's UUID, a server sold whole, terms in whole days on the panel's own
  clock
- ✅ S-UI (1.6.8 and later), by an API token or an admin's login, every client's credentials made by the shop and its
  link kept unguessable
- ✅ Guard (ErfJab's, the new Guard — not GuardCore), by an admin's API key or login, the panel owner's or a seller's, its
  services sold as inbounds
- ✅ «پنل سفارشی»: any other panel with an HTTP API, described by the owner in a recipe in the web panel — one that sets
  each user's terms, sold whole; one whose customers sign in with a username and password; or a reseller's that sells
  fixed packages (Connectix), each plan paired with one package, renewals buying it again, the shop's credit there read
  — sold once a full test run on the panel passed
- [ ] Panels: WireGuard-based panels
- ✅ Zarinpal (Iran's bank cards), an online gateway
- ✅ AtlasPay (card-to-card it confirms from the bank's text, paid in its Telegram mini app), an online gateway
- ✅ AbanGateway (card-to-card to the merchant's own cards, confirmed from the bank's text), an online gateway
- ✅ NOWPayments (crypto: the customer's coin of choice or the owner's, the order priced in dollars at the owner's rate,
  confirmed by a notice it signs), an online gateway
- ✅ AqayePardakht (Iran's bank cards through Shaparak), an online gateway
- ✅ Variza (card-to-card it confirms from the bank's text, its word a signed webhook), an online gateway
- ✅ Bluepal (Iran's bank cards, through the bank's page), an online gateway
- ✅ Rialit (paid on its page, its fee on the customer if the owner wishes, its unsigned webhook only a reason to ask), an online gateway
- ✅ Rikhtam: crypto (Gram, Tether on TON or TRON, TRX) straight to the owner's wallet, an online gateway; and its bank deposits for «تایید خودکار واریز»
- ✅ Zibal (Iran's bank cards, through a page on the shop's address; Zibal's test account), an online gateway
- ✅ NextPay (Shetab cards through Shaparak), an online gateway
- ✅ BitPay.ir (Iran's bank cards — the Iranian bitpay.ir; asked only with what the customer's return brings), an online gateway
- ✅ Vandar (Iran's bank cards through Shaparak, through a page on the shop's address), an online gateway
- ✅ PayPing (Iran's bank cards, its fee on the customer if the owner wishes; its server abroad for a shop outside Iran), an online gateway
- [ ] Gateways: crypto of its own (direct TRX-USDT), IDPay-style IRR gateways, Telegram Stars — each an online gateway's driver now
- [ ] Databases: PostgreSQL (a driver; the schema tooling's sequences after a rebuild, a case-insensitive search)

## Installers and operations
- ✅ Shared hosting (cPanel, DirectAdmin…) as the one supported way: the host's cron (the line the panel prepares) or an outside service calling the cron address runs the scheduler, Telegram's webhooks bring the updates
- ✅ Web installer at `/admin/install` (install key → requirements → database → tables → panel login → site and bot → finish) over `/api/install`: the one way to install, no shell needed
- ✅ Release zips with `vendor/` and the built panels bundled (`scripts/release.php`, a GitHub release per tag)
- ✅ The owner's one-press update («تنظیمات پنل › به‌روزرسانی»): only a release signed with the key built into the shop, a step a request, the shop held a moment, taken back by itself when it fails; database upgrades from the first release on ([Upgrading](Upgrading.md))
- ✅ Backups in both panels («تنظیمات پنل › پشتیبان‌گیری»): the owner's in the main shop the whole installation's, any other panel its shop's alone; downloaded, sent to the report group once a day, and restored from the panel — only a file this installation signed, all or nothing, the state before kept ([Backups](Backups.md))
- [ ] The uploads (`storage/uploads/`) in a backup too, for moving between hosts in one step
- [ ] Docker compose for development

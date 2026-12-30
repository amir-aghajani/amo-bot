# AmoBot

[![Telegram group](https://img.shields.io/badge/Telegram-group-26A5E4?logo=telegram&logoColor=white)](https://t.me/AmoBot_Community)
[![Telegram channel](https://img.shields.io/badge/Telegram-channel-26A5E4?logo=telegram&logoColor=white)](https://t.me/AmoBot_Official)
[![Demo bot](https://img.shields.io/badge/Telegram-demo%20bot-26A5E4?logo=telegram&logoColor=white)](https://t.me/AmoBotDemoBot?start=)
[![CI](https://github.com/amir-aghajani/amo-bot/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/amir-aghajani/amo-bot/actions/workflows/ci.yml)

AmoBot is an open-source shop for selling VPN subscriptions. Customers buy, pay for and manage their services in a
Telegram bot; the owner runs the shop from a web panel; and AmoBot makes each service on the owner's own VPN panels. It
is a PHP application built for ordinary shared hosting: you upload a release zip and set it up in the browser, with no
shell.

Everything a customer, an agent or a shop owner sees is Persian and right to left, by design: prices in Toman, dates in
the Jalali calendar. The code is English; the documentation is English and Persian.

**Documentation: [amir-aghajani.github.io/amo-bot](https://amir-aghajani.github.io/amo-bot/)** — in English and in
[فارسی](https://amir-aghajani.github.io/amo-bot/#/fa/), with search.

> **Status: pre-release.** Versions are 0.x. [Releases](docs/Releases.md) says what each version brought — its
> *Unreleased* section is what `main` has that no release has yet —, and the [Roadmap](docs/Roadmap.md) what is planned.

## Contents

- [Who it is for](#who-it-is-for)
- [Features](#features)
- [Requirements](#requirements)
- [Quick start](#quick-start)
- [Documentation](#documentation)
- [Getting help](#getting-help)
- [Contributing](#contributing)
- [License](#license)

## Who it is for

- **Shop owners** who sell VPN services through Telegram from their own servers, or from a reseller's account on someone
  else's panel, and want the shop on an ordinary shared host — those moving from another bot too.
- **Agents** — a shop's resellers. The owner approves them, and each gets a bot, a shop and a panel of their own on the
  same installation: they install nothing.
- **Website developers** who build a shop's own website on the Store API.

## Features

**Selling**

- Plans by category and location, by the day or by the hour, with first-purchase and agent prices; services the customer
  builds by the gigabyte and the day; plans [paid from the wallet as they are used](docs/Pay-As-You-Go.md); free tests.
- Prices written in Toman, or in dollars, Tether and other currencies and
  [kept in Toman at the current rate](docs/Exchange-Rates.md).
- A service handed over as a subscription link with its QR card, as configs, or as a username and password; its own
  screen for its usage, renewal, extra traffic, time and devices, and a new link.
- A wallet, support tickets, reminders, referrals, and [guides for connecting each device](docs/Tutorials.md).
- Discount codes, timed sales, [gifts with a purchase](docs/Purchase-Gifts.md), loyalty tiers, cashback, gift codes, a
  lucky wheel and a nightly draw.
- Every text the bot says to a customer, and its menu, are the owner's to reword.

**Where customers buy**

- The Telegram bot, and a [mini app](docs/Mini-App.md) that opens inside Telegram with the same account, prices and
  rules.
- The shop's own website, on the [Store API](docs/Store-API.md): AmoBot has no storefront of its own.

**Payments** ([Payment methods](docs/Payment-Methods.md))

- The wallet, and card-to-card with a receipt — approved by hand, by itself after a review window, or the moment the
  bank's deposit SMS arrives (through ForApp or Rikhtam).
- Online gateways, which confirm a payment by themselves: Zarinpal, Zibal, NextPay, BitPay.ir, Vandar, PayPing, PayStar,
  AqayePardakht and Bluepal (Iranian bank cards), CubePay, AtlasPay, AbanGateway and Variza (card-to-card, confirmed from
  the bank's SMS), Rialit, and Rikhtam, NOWPayments, OxaPay, CoinPayments and Crypto Pay of `@CryptoBot` (crypto).
- Telegram Stars, paid inside Telegram.
- Crypto straight to your own wallet, with no gateway in between: GRAM and USDT on TON, TRX and USDT on TRON, USDT on
  BNB Smart Chain — the shop finds each transfer on the network itself.

**Running the shop**

- The owner's web panel, on a computer or a phone — and the same work [in the bot's private chat](docs/Bot-Management.md).
- A [report group](docs/Telegram-Group.md) in Telegram: sales, receipts to approve, failures, tickets and the daily
  backup.
- [Agents](docs/Agency.md) with their own bot, shop and panel, who buy the traffic they sell from the main shop.
- [Backups and restore](docs/Backups.md), one-press signed [updates](docs/Upgrading.md), and
  [moving in from another bot](docs/Importing.md) (Faoxima or MirzaBot).

**VPN panels** ([Servers](docs/Servers.md#the-connectors))

- 3X-UI, PasarGuard, HMPanel, Marzban, Rebecca, Remnawave, NX-Panel, Hiddify Manager, S-UI, Guard, Zagros, F-UI,
  W-UI, VPN-UI, Marzneshin, Eylandoo, WGDashboard, wg-easy, X-Panel and IBSng.
- Any other panel with an HTTP API, as a [«پنل سفارشی»](docs/Custom-Panel.md): its requests described in the web panel, or
  built from the panel's own OpenAPI file — a reseller's panel of fixed packages, and one that gives a username and
  password, among them.

## Requirements

[Installation](docs/Installation.md#what-you-need) has the details, and the web installer checks them:

| What | Needed |
|---|---|
| Hosting | Shared hosting with cPanel, DirectAdmin or the like — the one supported way to run a shop |
| PHP | 8.3.36, 8.4.27 or 8.5.12, or a later release of the same branch, with `pdo_mysql`, `curl`, `mbstring`, `openssl`, `bcmath`, `fileinfo` and `zlib`, and a `memory_limit` of 64M or more |
| Optional PHP extensions | `gd` for the QR card; `zip` and `sodium` to update from the panel; `sodium` also for «تغییر لینک» on Hiddify Manager servers |
| Database | MySQL 5.7.8+ or MariaDB 10.3+: an empty database, and a user with every privilege on it |
| Domain | HTTPS — Telegram sends its webhooks only to `https://` addresses |
| Uploads | 10 MB (`upload_max_filesize` 10M, `post_max_size` 12M), for receipts and pictures |
| Scheduler | A cron job every minute — or an outside service that calls the shop's cron address every minute |
| Telegram | A bot token from @BotFather |

## Quick start

### Running a shop

No step needs a console: each is done in the browser or in your host's control panel.
[Installation](docs/Installation.md#shared-hosting) has each one in full.

1. Download `amobot-<version>.zip` from the [releases](https://github.com/amir-aghajani/amo-bot/releases). Never upload
   a copy of the repository: only a release carries the PHP packages and the built panels.
2. In cPanel, create a database and its user (*MySQL Databases*), and pick the newest PHP the host offers for the domain.
3. Upload the zip and extract it. Best: point the domain's document root at the release's `public/` folder.
4. Open `https://your-domain/` and follow the web installer. It asks for the install key, in `storage/install-key.txt`:
   open that file in the host's File Manager.
5. Point Telegram at the shop: in the panel, «تنظیمات پنل › ربات تلگرام» › «ثبت Webhook».
6. Add the scheduler as a cron job every minute (cPanel › *Cron Jobs*): save a cron token in «تنظیمات پنل › پیشرفته», and
   copy the line it prepares with «کپی خط Cron».
7. Set the shop up — a server, a plan and a way to pay: the [Owner's guide](docs/Owners-Guide.md#setting-a-shop-up).

### Working on AmoBot

You need Composer, PHP's `pdo_sqlite` for the tests, and Node 22.12+ with pnpm 12
([Development](docs/Development.md#what-you-need)):

```bash
git clone https://github.com/amir-aghajani/amo-bot.git
cd amo-bot
composer install
pnpm install && pnpm build   # the panels and the mini app -> public/admin, public/agent, public/assets, public/app
composer serve               # http://127.0.0.1:8080 — the web installer, until the shop is installed
```

[Development](docs/Development.md) has the rest: hot reload, a local database, the bot by long polling, the checks to
run before a pull request.

## Documentation

It is the [`docs/`](docs/Home.md) folder, in English and in [Persian](docs/fa/Home.md). The
[site](https://amir-aghajani.github.io/amo-bot/) and the project's
[GitHub wiki](https://github.com/amir-aghajani/amo-bot/wiki) show the same pages. A release zip carries no `docs/`: read
them there.

| You are | Start with |
|---|---|
| A shop owner | [Installation](docs/Installation.md), then the [Owner's guide](docs/Owners-Guide.md); [Running in production](docs/Running-In-Production.md) keeps it going |
| Curious what customers see | The [Bot guide](docs/Bot-Guide.md) |
| Building a shop's website | The [Store API](docs/Store-API.md), its [reference](docs/Store-API-Reference.md), and the description as one file, [`docs/openapi.json`](docs/openapi.json) |
| Contributing | [Architecture](docs/Architecture.md), [Conventions](docs/Conventions.md) and [Development](docs/Development.md); [Drivers](docs/Drivers.md) to add a VPN panel or a payment gateway |

## Getting help

- **A question about running a shop**: the [Owner's guide](docs/Owners-Guide.md) first — most of its pages have a
  *Watch out for* section of the usual surprises — then the [Telegram group](https://t.me/AmoBot_Community).
- **A bug**: open an [issue](https://github.com/amir-aghajani/amo-bot/issues/new/choose) with the *Bug report* form.
  It asks for the version (the panel's dashboard shows it, on the «وضعیت سیستم» card), your host, the steps, and the
  «کد پیگیری» the panel showed with its log lines. Leave every token, password, key and customer's detail out.
- **An idea**: the *Feature request* form, on the same page.
- **A security weakness**: never in a public issue. Report it privately, through the repository's **Security** tab ›
  **Report a vulnerability** ([what to include](docs/Security.md#reporting-a-vulnerability)).

## Contributing

Issues and pull requests are welcome. Open an issue first for anything larger than a fix, so its shape is agreed before
the work. [Contributing](docs/Contributing.md) has the rules a change keeps, the checks to run, and how the
documentation works.

Versions follow [Semantic Versioning](https://semver.org/). While AmoBot is pre-release, fixes go to `main` and into the
next release; there are no older release lines ([supported versions](docs/Security.md#supported-versions)).

## License

MIT — see [LICENSE](LICENSE). What you contribute is published under the same license.

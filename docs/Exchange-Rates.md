[فارسی](fa/Exchange-Rates.md)

# Exchange rates

«فروشگاه › نرخ ارز», in the owner's panel, and «📈 نرخ ارز» under «📦 فروشگاه» in the bot's «⚙️ مدیریت»: the rates a
price written in another currency comes to Toman at, and a payment method that asks in one is paid at. One set of rates,
the main shop's, for the whole installation — every agent's shop reads the same.

## Toman stays the ledger

Customers see Toman and pay Toman; an order's amount, a payment's, the wallet, cashback, commission, refunds, the card
caps and every report are in Toman. A currency comes in at two places only:

- **A price written in it** — a plan's («ارز قیمت», [Plans](Plans.md#a-price-in-another-currency)), the shop's extras
  list ([Bot settings](Bot-Settings.md#extra-traffic-time-and-devices)) or the builder's tiers
  ([Custom services](Custom-Services.md#prices-in-another-currency)): its Toman is worked out at the currency's rate.
- **A payment method that asks in it** — the methods that take a coin [straight to your own
  wallet](Payment-Methods.md#straight-to-your-own-wallet) ask in Tether, TRX or GRAM; NOWPayments, OxaPay, Crypto Pay
  and CoinPayments ask in US dollars: the order's Toman is asked of them in dollars at the rate, or a price written
  exactly in dollars as it is ([Payment methods](Payment-Methods.md#a-method-that-asks-in-another-currency)).

Top-ups, agents' traffic, rewards, a discount code's amount and a method's least and most stay Toman.

Until a currency is switched on here, nothing can be priced in it, and a method that asks in it is offered only with a
rate of its own — NOWPayments with the dollar rate saved on it. A shop that prices in Toman alone never needs this page.

## The currencies

«ارزها», a row each: its name and code, where its rate stands, its switch and «تنظیم».

| Currency | Code | Decimals | Read by default from |
|---|---|---|---|
| «دلار آمریکا» | `USD` | 2 | Sarfe |
| «یورو», «پوند», «درهم امارات», «لیر ترکیه» | `EUR`, `GBP`, `AED`, `TRY` | 2 | Sarfe |
| «تتر» | `USDT` | 2 | Nobitex, Wallex, Sarfe |
| «یو اس دی کوین», «ترون», «دوج‌کوین» | `USDC`, `TRX`, `DOGE` | 2 | Nobitex, Wallex, Sarfe |
| «بیت‌کوین», «اتریوم», «لایت‌کوین» | `BTC`, `ETH`, `LTC` | 8 | Nobitex, Wallex, Sarfe |
| «گرام» | `GRAM` | 4 | Nobitex, Wallex, Sarfe |

**The dollar and Tether are two currencies.** «دلار آمریکا» is the cash market's dollar, «تتر» the exchanges'
Tether — a percent or two apart, each with its own rate. NOWPayments asks in dollars: a plan priced in Tether is
converted for it, never charged its Tether as dollars.

**«گرام» (GRAM) is the former Toncoin**, under the name it has now. The panels and the bot show it as `GRAM`; the code
the shop keeps for it, in its database and its API, is still `TON`. Its prices, its rate and its settings from before
0.15.0 stay as they were.

**The Telegram Star is none of these currencies.** The payment method [Telegram
Stars](Payment-Methods.md#telegram-stars) asks its payments in Stars, but the Star has no row here: it has no market to
read a rate from, it is never switched on, and nothing is priced in it — no plan, no extras list, no builder. What a
Star is worth in dollars is a setting of the method, «ارزش هر ستاره به دلار», and its Toman is that worth at the rate of
«دلار آمریکا», without your markup. So Stars need the dollar switched on here with a usable rate, a manual one or one
read from its sources: while the dollar cannot be used, the method is not offered.

The decimals are what an amount in the currency carries: a price is written with at most that many, and what a customer
is asked in it is rounded up to them.

**Switching a currency off** is asked first: everything priced in it — a plan, an extras list, the builder, in every
shop — stops selling until it is on again, and a method that asks in it at the shop's rate is not offered (one with a
rate of its own, NOWPayments with a rate saved on it, still is). Its prices are kept as they were written.

## Sources

«منبع‌ها»: where the rates are read from, each with what it gives, how it fared in the readings and «تست». The shop's
own server asks them — never a customer's request: only the task, «دریافت دوباره» and «تست» do —, and only a source a
switched-on currency reads.

| Source | What it gives | Its symbols |
|---|---|---|
| «والکس» (Wallex) | An exchange's crypto markets in Toman, or in Tether crossed with its Tether price of the same moment; no money of countries. No key | `USDTTMN`, `BTCTMN`, `GRAMTMN`, … |
| «نوبیتکس» (Nobitex) | An exchange's crypto markets in Rial (tenths taken: Toman), or in Tether crossed with its Tether price; no money of countries. No key; when it asks the shop to wait, it is left alone until then | `usdt-rls`, `btc-rls`, `gram-rls`, … (`btc-usdt` in Tether) |
| «Sarfe» | sarfe.erfjab.com: crypto in Toman or in Tether, and money of countries in Toman as two prices it does not name — read as «قیمت بالاتر», «قیمت پایین‌تر» or their middle. No key, no time of its prices | `USDT/IRT`, `BTC/USDT`, `TON/IRT` (GRAM by its old name), `usd`, `eur`, … |
| «tgju (سرور خودتان)» | tgju.org's prices from a server you run yourself ([below](#tgju-on-your-own-server)): money of countries, Tether and Bitcoin in Toman, a coin priced in dollars crossed with Tether (never with the cash dollar) | `price_dollar_rl`, `price_eur`, `crypto-tether-toman`, … |
| «نرخ دستی» | Your own number, Toman a unit: used as it is — no markup, no spike bound, no first-rate rule —, never too old until you change it. Alone in a currency's chain | — |

A price in Tether is always crossed with the same answer's Tether in Toman, so a source never mixes two moments. A
source answers within 10 seconds or is passed by for that reading, and its answer is read strictly: a missing or
non-positive price is no price.

### tgju on your own server

tgju-live-prices-api ([github.com/sabernoori/tgju-live-prices-api](https://github.com/sabernoori/tgju-live-prices-api))
is an open-source app that reads tgju.org's prices. It has no public address: run it on a server of yours as its README
says, then give its address — `https://prices.example.com` — under «آدرس سرور tgju» on its block and «ذخیره». It is in no
currency's chain until you add it to one.

- The shop's server must reach that address itself, with no redirect: one that sends elsewhere is not followed.
- **Its demo mode makes prices up**: an answer of it is refused, «سرور tgju در حالت نمایشی (DEMO_MODE) است و
  قیمت‌هایش ساختگی است؛ حالت نمایشی را در آن خاموش کنید.».
- An item it marks stale, suspicious or in error is no price; only its items in «تومان» and «دلار» are read.
- A currency whose chain has tgju needs its address: the save says «اول آدرس سرور tgju را در بخش منبع‌ها وارد کنید.»
  while it is blank.

### Testing a source

«تست» asks the source now, from the shop's server, for every currency it reads — with tgju's address as typed, saved or
not — and shows each currency's prices in Toman a unit, by side, with the symbol it read and the source's own time;
«از قیمت به تتر، با قیمت تتر همین منبع» marks one crossed with Tether. Nothing is kept. A source that failed says why.

Under each source's name: its last good answer («آخرین پاسخ درست: …»), its failures in a row with the last one's
words, and a wait it asked for («تا … نرخی از آن خوانده نمی‌شود؛ خود منبع خواسته است صبر کنیم.»). A source that fails three readings
in a row is said in the report group ([below](#alerts-in-the-report-group)).

## A currency's settings

«تنظیم» on its row:

- **«روشن»** — its rate is read, prices may be written in it, and the methods that ask in it are offered.
- **«نرخ از کجا»** — «از منبع‌ها», or «نرخ دستی».
- **«منبع‌ها، به ترتیب»** — the chain: the first is always asked, each next one only when those before it gave nothing
  (and, for a first rate, to agree with it: [below](#the-first-rate)). Each with its symbol — blank for the source's
  own; one a source does not read by default needs its symbol typed («… این ارز را به‌طور پیش‌فرض نمی‌خواند؛ نمادش را
  بنویسید.»). ▲▼ order them, ✕ takes one out, «افزودن منبع» adds one.
- **«کدام قیمت»** — the price the rate is read from: «آخرین معامله», «بهترین پیشنهاد خریداران (قیمتی که صرافی از شما
  می‌خرد)», «بهترین پیشنهاد فروشندگان (قیمتی که صرافی به شما می‌فروشد)», «میانه پیشنهاد خریداران و فروشندگان», «قیمت
  بالاتر» or «قیمت پایین‌تر» (Sarfe's two prices of money). A source without the price picked gives its last trade, else
  its middle.
- **«افزایش یا کاهش نرخ (درصد)»** — from −50 to 100, two decimals at most: the Toman prices written in the currency are
  worked out at a rate this much higher (lower, below zero). **It never lowers what a payment asks**: a method in the
  currency is asked at the rate without it ([Payment methods](Payment-Methods.md#a-method-that-asks-in-another-currency)).
  Not on a manual rate.
- **«نرخ دستی (تومان برای هر …)»** — with «نرخ دستی» picked: Toman for one unit, up to eight decimals, used the moment it
  is saved.

A number is typed with «.» or «٫» for its decimals; a comma («,», «٬» or «،») only between groups of three digits —
«13,865.1» reads 13865.1, and «13865,1» is refused rather than read as 138651. Under the field, «خوانده می‌شود: …» says
what will be saved. A save refused says why under the field.

## The rules of the rates

«قاعده‌های نرخ», the same for every currency, saved together:

| Field | Default | What it does |
|---|---|---|
| «گرد کردن قیمت تومانی» | 1,000 | A plan's Toman, rounded up to a multiple of it: «بدون گرد کردن», 100, 1,000 or 10,000. An extra's and a built service's Toman are rounded up to whole Toman alone |
| «آستانه تغییر قیمت (درصد)» | 1 | Prices follow a new rate only once it moved this far from the rate they were worked out at, so they do not twitch at every reading; 0 is every move. From 0 to 50, below «حد جهش نرخ» |
| «حداکثر عمر نرخ (ساعت)» | 6 | A rate not read again for this long is too old: what is priced or paid in its currency stops. From 1 to 72, and at least twice the interval of «به‌روزرسانی نرخ ارز» (every 5 minutes by default; the task schedule refuses an interval past half of it) |
| «حد جهش نرخ (درصد)» | 20 | A new rate this far from the accepted one is held for you ([below](#a-rate-held)). From 1 to 100 |
| «توافق منبع‌ها برای اولین نرخ (درصد)» | 3 | How near two sources must be for a currency's first rate to stand by itself ([below](#the-first-rate)). From 0.1 to 20 |

A change of «گرد کردن قیمت تومانی» works every plan priced in a currency out again at once.

## Where a rate stands

| Status | Means | Sells |
|---|---|---|
| «به‌روز» | Read lately enough | Yes |
| «نرخ تازه نگه داشته شده» | A new rate past the spike bound waits for you; the accepted one stands | Yes, at the accepted rate |
| «منتظر تایید اولین نرخ» | A first rate the sources did not agree on, or that one source alone gave | No |
| «قدیمی» | The accepted rate is older than «حداکثر عمر نرخ» | No |
| «بدون نرخ» | Switched on, no rate read yet — or a manual rate not used yet, or a manual rate given up | No |
| «خاموش» | Switched off | No |

A row says why, when it is not «به‌روز», and «خواندن آخر: …» when its last reading had a problem.

### The rate read and the rate prices use

Two rates a currency:

- **«نرخ خوانده‌شده»** — the last rate read from its sources (its source and «زمان نرخ» beside it: when it was read, or
  when the source priced it, if earlier).
- **«نرخ قیمت‌ها»** — the rate the Toman of everything priced in the currency is worked out at, the markup in it (the
  bot's currency page names it so too). It follows the rate read only once that moved «آستانه تغییر قیمت» or more from it.

When «نرخ قیمت‌ها» moves, every plan priced in the currency — in every shop — gets its Toman worked out again, rounded
up to the step: a plan's Toman is written only where it changed, quietly, its last change time untouched. Extras and
built services are worked out when a customer looks. «قدیمی می‌شود» says when the rate grows too old.

### The first rate

A currency's first rate — never read before, after a manual rate was given up, or after its accepted rate grew older
than «حداکثر عمر نرخ» — stands by itself only when a second source of its chain gives a rate within «توافق منبع‌ها
برای اولین نرخ» of the first's. Otherwise it waits, «منتظر تایید اولین نرخ», with why («فقط منبع … نرخ داد؛ …», or the
sources' rates apart), and nothing priced in the currency sells until you accept it ([below](#accepting-a-rate)).

**A currency read from one source waits every time**: by default the money of countries is read from Sarfe alone, so
«دلار آمریکا» switched on waits for your «پذیرفتن» — and again whenever its rate went too old. Add a second source to
its chain (tgju, for money) for it to stand by itself.

### A rate held

Once a currency has an accepted rate, a new one further than «حد جهش نرخ» from it — or from the rate at the start of
the last «حداکثر عمر نرخ» hours, so a climb of small steps is caught too — is held, whatever source it came from: the
accepted rate goes on selling, and the row shows «نرخ نگه‌داشته: …» with «پذیرفتن». A later reading back within the
bound ends the hold by itself. **A held rate is no reading**: the accepted rate keeps its time, and once it is older
than «حداکثر عمر نرخ» the currency is «قدیمی» and stops — accept the held rate before then, if it is right.

### A rate too old

A rate not read again within «حداکثر عمر نرخ» — every source failing, or its prices older than that — makes the currency
«قدیمی»: what is priced or paid in it stops ([below](#while-a-currency-cannot-be-used)) until a rate is read again,
which then needs the first-rate rule again. A source's price dated more than «حداکثر عمر نرخ» ago is passed by, and a
time ahead of the shop's clock is not believed. A manual rate never grows too old.

### Accepting a rate

«پذیرفتن», on a rate held or waiting, asks first: the rate a unit as read (without the markup), from which source, and
that prices are worked out at it — with your markup — at once. Accepted, it is both the rate read and the rate prices
use, dated when it was read. A reading since that put a rate within «توافق منبع‌ها برای اولین نرخ» of the one you saw is
accepted in its place; one further off is refused, «نرخ پیشنهادی همین حالا عوض شد؛ …», and the page shows it. A held rate
older than «حداکثر عمر نرخ» is refused too, «نرخ پیشنهادی قدیمی است؛ اول «دریافت دوباره» را بزنید.».

## How the rates are read

«به‌روزرسانی نرخ ارز», a scheduled task, every 5 minutes by default ([the task
schedule](Running-In-Production.md#the-task-schedule)): once for the whole installation, and nothing at all while no
currency is switched on. Each source is asked once a reading, for every currency that reads it; each currency's first
source always, the others when a currency needs them and the reading is not 25 seconds old yet. **«دریافت دوباره»**, at
the page's head, reads them now; while a reading is at it, it is refused, «نرخ‌ها همین حالا در حال دریافت‌اند؛ …», as is
a save that waited a minute for one.

A save of a currency or of the rules is used at once: a manual rate applied, the plans' Toman worked out again.

## Alerts in the report group

The main bot's [report group](Telegram-Group.md#the-topics), in «خطاها», hears of the rates — each once an episode:

- **A rate too old** — «🔴 نرخ «…» به‌روز نیست», when its last rate was read and why; and «🟢 نرخ «…» دوباره به‌روز
  است» once it is read again.
- **A rate held** — «⚠️ نرخ تازه «…» نگه داشته شد», with the new rate, its source, the accepted one and how far apart:
  at most once in six hours a currency, should it go back and forth.
- **A first rate waiting** — «🆕 اولین نرخ «…» منتظر تایید شماست», with the rate, its source and why.
- **A source down** — «🔴 منبع نرخ «…» جواب نمی‌دهد» once it failed three readings in a row (at most once in six hours
  a source), and «🟢 منبع نرخ «…» دوباره جواب می‌دهد».

## While a currency cannot be used

A currency switched off, without a rate, waiting for its first rate or too old is not usable. Then:

- **Plans priced in it** leave the purchase lists and the renewal choices — the list marks them «در ربات دیده نمی‌شود»
  with why —, and a checkout, a renewal or an old button of one is refused in the customer's words: «قیمت این مورد به
  … است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.». «تمدید خودکار» charges nothing for such a plan's
  services — their customers are reminded of the end instead — and is not switched on for them meanwhile.
- **An extras list or the builder priced in it** is not offered, and refused in the same words.
- **A method that asks in it at the shop's rate** is not offered; one tapped on a checkout drawn before says ««…» به …
  پرداخت می‌شود و نرخ آن فعلا در دسترس نیست؛ روش دیگری انتخاب کنید.». A method with a rate of its own still is — and
  still asks a plan's fixed price in its currency as written.
- **What goes on:** orders paid already are delivered; a plan given as a gift, a prize or a referral's gift, and a
  service support makes by hand, are given; a plan in Toman sells as ever. The services sold already on a «پرداخت به ازای
  مصرف» plan priced in it go on, charged at the last good rate ([Pay as you
  go](Pay-As-You-Go.md#changing-the-price-per-gb)).
- **Saving:** a new plan in it, a plan moved to it, or a plan's prices changed in it is refused, saying why; a save that
  leaves its prices as they are goes. An extras list or the builder is not moved to it; one priced in it already keeps
  its currency and waits.

It all comes back by itself once the rate is usable again.

## In the bot

«⚙️ مدیریت › 📦 فروشگاه › 📈 نرخ ارز», in the main bot, for you and its admins (who sit in your seat there): a rate held or
waiting first, the rules, the currencies as chips with their state («🟢 به‌روز · 🟠 نرخ تازه نگه داشته شده … · 🆕 اولین
نرخ منتظر تایید · 🔴 قدیمی · ⚪️ بدون نرخ · ⏸ خاموش»), «🔄 دریافت دوباره», the rules and the sources. A currency's page
has its state, «نرخ قیمت‌ها» and «نرخ خوانده‌شده», «✔️ پذیرفتن …» while one is held or waiting, and its settings; the
sources' page their health and «🧪 تست» — tgju's with «🧪 امتحان مقدار دیگر» for an address not saved, and «💾 ذخیره
همین» after it ([Managing the shop from the bot](Bot-Management.md#the-shop)).

## Agents' shops

An agent has no rates of their own: their shop reads yours. They may price their plans and their extras in any currency
you switched on, at your rates — their forms say «این ارز را فروشگاه اصلی روشن نکرده است.» for one you did not, and
«نرخ این ارز الان آماده نیست؛ نرخ‌ها را فروشگاه اصلی تنظیم می‌کند و …» for one waiting —, and their plans' Toman move with
your rates as yours do. Switching a currency off stops what they priced in it too. «نرخ ارز» is in your panel's menu
while you work the main shop alone: the rates are set there, for every shop.

## Watch out for

- **The dollar is not Tether.** Price in the one your method asks in, or let it convert.
- **A symbol you typed yourself for GRAM** in Nobitex or Wallex is read only under the coin's new name (`gram-rls`,
  `GRAMTMN`): one of the old name gives no price since 0.15.0. Clear the field for the source's own. Sarfe still lists the
  coin as `TON/IRT`; should it rename it, type `GRAM/IRT` there.
- **The markup is on prices, not payments**: a price written exactly in a method's currency is asked as written, and
  counts what it is worth at the rate without the markup — a little below the order's Toman for a plan priced in that
  currency, and whatever a fixed price is worth, never more than the plan's Toman
  ([Orders and payments](Orders-And-Payments.md#a-payment-in-another-currency)).
- **A manual rate is never too old**: keep it up with the market yourself.
- **The settings search** finds «نرخ دلار», «تتر», «گرد کردن قیمت» and «ارز قیمت» here and on the forms that have them
  ([The panels](Panels.md#searching-the-settings)).

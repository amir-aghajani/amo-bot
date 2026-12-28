[فارسی](fa/Bot-Settings.md)

# Bot settings

«تنظیمات ربات»: the bot's switches and rules — every shop its own, the same page in your panel and an agent's —, a
section each in the settings column. The agency's rules are the main shop's, on the agents page ([Agency](Agency.md)).

How the cards work:

- **Each card is saved on its own** — «ذخیره», and «بازگردانی تغییرات» to drop your changes; both are held while nothing
  differs from what is saved. Every refusal comes at once, under its field.
- **The bot follows a saved change within seconds**; nothing needs restarting.
- **A field that matters only while its switch is on** (in wallet transfers, extras, reminders, ended services and
  referrals — and, on their own pages, custom services, the free tests' removal, the nightly draw and the lucky wheel;
  not in pay as you go, whose rules hold for the services sold already)
  is held while the switch is off — unless you changed it: then it stays open, since the save still checks it.
- **Leaving a card with unsaved changes asks first**, and a card saved elsewhere meanwhile keeps your changes and says so
  ([The panels](Panels.md#live-and-safe-to-leave)).
- **The same cards are in the bot**, for you, an agent and the shop's admins, each field saved as it is changed: the
  bot's own in «⚙️ مدیریت › ⚙️ تنظیمات › 🤖 تنظیمات ربات», and a feature's with the feature — the channels and the
  report group in «🤖 ربات», the referral rules in «🔗 زیرمجموعه‌گیری»; the switches turned on and off most also in
  «⚡️ کلیدهای اصلی» ([Managing the shop from the bot](Bot-Management.md#settings)). The bot's «🔎 جستجوی تنظیمات»
  finds any of them by its words.

Some programs keep their part of these settings on their own pages: discount codes ([Discounts](Discounts.md)),
cashback and the nightly draw ([Loyalty, cashback and draws](Loyalty-Cashback-And-Draws.md)), gift codes and the lucky
wheel ([Gift codes and the lucky wheel](Gift-Codes-And-Lucky-Wheel.md)), and free test accounts, on «اکانت تست ›
تنظیمات» ([Test accounts](Test-Accounts.md#the-shops-rules)).

## General

«عمومی»:

- **«ربات فعال باشد»** (on) — off, every customer gets «ربات خاموش» (`⛔️ ربات فعلا غیرفعال است. …`, a text you may reword)
  to whatever they send, the menu taken away, **and the shop's website and mini app take no orders** (a purchase, a
  renewal, a top-up, a receipt — «فروشگاه فعلا سفارش نمی‌گیرد؛ …»). The bot's admins still pass, to try it, and so does
  whoever manages the shop from the bot. In the bot's management — this card, or «⏸ خاموش کردن ربات» and «⚡️ کلیدهای
  اصلی» on the home, which also says whether the bot is on —, switching it off asks first
  ([Managing the shop from the bot](Bot-Management.md#the-home)). The page says the bot is off above every section. For
  a pause, or when the servers are down.
- **«تایید شماره موبایل»** (off) — on, a customer must send their own Telegram number — one tap of «📱 ارسال شماره موبایل»
  — before anything else: a number typed, or someone else's card, is refused. Asked once; the number shows on their
  customer page. The bot's admins, and whoever manages the shop from the bot (your linked Telegram account, an agent in
  their own bot), are not asked, at a moment or in the mini app either, nor a customer you excused from it («معاف از ارسال شماره موبایل» on
  their page or the report group's card — [Customers](Customers.md#excused-from-the-phone-number)). The
  [mini app](Mini-App.md) asks for it too, on «حساب من»: Telegram sends the customer's own number to the bot, which
  takes it as it takes one sent in the chat. A card sent while the shop asks for no number, or once the customer's is
  verified, keeps nothing: the bot answers «شماره لازم نیست» — «تایید شماره» to their own number already verified — and
  the chat stays where it was.
  - **Where it is asked** — **«کل ربات»** (the default): as above, nothing works until the number is in. **«فقط موقع این
    کارها»**: the bot works as usual and asks for the number only when the customer is about to do one of the moments
    ticked — **«خرید سرویس»** (a plan or a service they build), **«تمدید»** (a renewal, and extra traffic, time or
    devices), **«گرفتن اکانت تست»**, **«پرداخت کارت به کارت»** (the shop's own card-to-card method, by receipt or
    «تایید خودکار واریز», whatever it pays for, a top-up too; the online gateways ask for no number). At that moment the
    checkout gives way to the ask with its one button; once the number is in, the customer taps again. All four are
    ticked when you first choose it; with none ticked, nothing is asked. A number the customer sends of their own
    accord meanwhile is kept, so «ثبت شماره تلفن» in the mini app still works.
  - **«فقط شماره‌های ایران (‎+98)»** (off) — on, only an Iranian number counts: another country's card is refused
    («فقط شماره ایران» — `📵 این ربات فقط شماره‌های ایران (‎+98) را می‌پذیرد…`, a text you may reword) and kept nowhere,
    the button offered again. A customer verified earlier with another country's number is asked again, wherever the
    number is asked; the mini app's «حساب من» asks them for an Iranian one. For a customer with no Iranian number, excuse
    them from the number on their page. Numbers verified by SMS on the website are Iranian already.
  - The shop's website asks for no number before an order, in either way: only before a free test (and a spin of the
    wheel with «کل ربات»), as it always has. Through the mini app the moments are asked as in the bot.
- **«راه ارتباط با پشتیبانی»** — a handle or link, 190 characters at most, shown on the bot's «☎️ پشتیبانی» above its
  ticket buttons («نیاز به کمک دارید؟ با ما در تماس باشید: …»); empty, the screen offers the tickets alone. The shop's
  website gets it as a link when it is one: `@handle`, an `https://` address, `t.me/…`, or a phone number.
- **«عنوان پیام پشتیبانی»** (on) — a message you write to a customer with «ارسال پیام» (their page, or their card in the
  report group — [Writing to a customer](Customers.md#writing-to-a-customer)) reaches them under «📩 پیام از طرف
  پشتیبانی:», so they know who is writing; the heading is the bot text «پیام پشتیبانی به مشتری», yours to reword. Off,
  they get your words alone.

## Service usernames

«نام کاربری سرویس» — what a service's client is called on its panel: the name the panel's client list shows, and the
bot's service screen («👤 نام کاربری سرویس»; «نام سرویس» there is the plan's).

- **«الگوی نام کاربری سرویس»** (`{username}_{seq}`: amir_1, amir_2 …) — the pattern a sold service's name follows.
- **«الگوی نام کاربری اکانت تست»** (`test_{username}_{seq}`: test_amir_3) — a free test's.
- **«نام رندوم»** (off) — on, a purchase's checkout offers «🎲 رندوم»: six letters and digits drawn at random, another
  at each tap.
- **«نام دلخواه»** (off) — on, it offers «✏️ دلخواه»: the customer types the name — 3 to 32 English letters, digits,
  `_` and `-` (Persian digits are read as Latin) —, one no service on that server has and its panel takes (PasarGuard
  refuses two of `_` and `-` side by side, and Marzban, Zagros, Guard, Marzneshin and IBSng any `-`, so the bot asks for
  another; on WGDashboard and wg-easy it has 15 characters at most, on X-Panel 29, on Guard 30).

A pattern is 48 characters at most: English letters, digits, `_ - . @` and the variables below. It must hold `{n}` or
`{random}`, or `{seq}` beside `{username}`, `{tg_id}` or `{user_id}` — `{seq}` alone counts each customer's services
from 1, so every customer's first service would be named alike. Blank is the default. Under each pattern, the name it
would give a sample customer as you type it; a tap on a variable writes it at the end of the pattern you are editing.

| Variable | Stands for |
|---|---|
| `{username}` | The customer's Telegram username, without the @; `USER` when they have none |
| `{seq}` | The customer's own count of services (1, 2, 3 …); customers without a username share one count |
| `{tg_id}` | The customer's Telegram id; `w` and their account number for a customer without Telegram |
| `{user_id}` | The customer's account number in the shop |
| `{n}` | The shop's count of services (1, 2, 3 …) |
| `{random}` | Six random lowercase letters and digits |
| `{date}` | The day it is made, `YYMMDD` on the shop's clock: `261013` |

How names are given:

- **A count only goes up**: a deleted service's number is never given again, and a count moves only while a pattern
  uses it, so a pattern changed back picks its count up where it was.
- **A name already taken is skipped.** One a service on that server already has — any shop's — gives way to the next,
  100 in a row at most: past that the delivery fails, saying to check the pattern. One a client made on the panel by
  hand has gives way once the panel refuses it — a customer's own name, and the name a service
  [moved to another server](Services.md#moving-services) keeps, too —, 10 in a row at most: past that the delivery (or
  the move) fails for you to retry. One another admin's user holds, on a panel where the shop's admin sees only its own
  users (Marzban's and Zagros's admins but sudo, Rebecca's standard and reseller ones, PasarGuard's limited to their
  own), is taken too, and gives way to the next — also when the panel refuses it as taken but will not show that user
  (PasarGuard 5). Hiddify Manager lets two users share a name, so a pattern's name a hand-made client has there is not
  skipped: the shop's client by that name is the one it made, told apart by its own UUID. W-UI lets two customers share
  a name too, but the shop makes no second there: a name taken by a customer its token sees gives way to the next. An
  operator's token (an admin's or a reseller's) sees its own customers, so a customer of that name it does not see does
  not count. WGDashboard and wg-easy let two share a name as well, and there too a name taken gives way to the
  next.
- **A name fits its panel.** In a name longer than its panel takes — 64 characters at most anywhere —, a long username
  is shortened first, then the rest of the pattern, from its end; never `{seq}`, `{n}` or `{random}`, which tell the
  names apart. Shortened, two customers' names may begin alike: a `{seq}` already taken then goes on from the count
  shared by customers without a username, up to 1,000 tries. On PasarGuard, two of `_ - . @` side by side become the
  first alone, and a name under 3 characters gets leading zeros (`{n}` gives `001`). On Marzban and Zagros a name is 3
  to 32 letters, digits and `_`: `-`, `.` and `@` are dropped, a long username gives way within 32 characters, and a
  name under 3 gets leading zeros. On Rebecca a name is 3 to 32 letters, digits and `_ . @ -`: a long username gives way
  within 32 characters, and a name under 3 gets leading zeros. On Remnawave a name is 3 to 36 letters, digits, `_` and
  `-`: `.` and `@` are dropped, a long username gives way within 36 characters, and a name under 3 gets leading zeros.
  On NX-Panel a name is 3 to 64 letters, digits and `_ . @ -`, on VPN-UI 3 or more of the same — the panel sets no
  longest, so the shop's own 64 holds —, and a name under 3 gets leading zeros. On Hiddify Manager and W-UI a name is 1
  to 64 letters, digits and `_ . @ -`: the shop's names go as they are. On S-UI and F-UI a name is 1 to 51 letters,
  digits and `. _ -`: `@` is dropped and a long username gives way within 51 characters — on the panel each client also
  carries a secret tail after its name, which is its subscription link; the shop, the bot and the customer see the name
  without it. On Guard a name is 3 to 30 lowercase letters, digits and `_`: the shop's names are made lower case, a long
  username gives way within 30 characters, and a name under 3 gets leading zeros; a name a buyer types — in the bot, a
  manual order or the website — is made lower case too (`Amir` is `amir` there), then held to that rule
  ([Servers](Servers.md#guard)). On Marzneshin a name is 3 to 32 letters, digits and `_`, made lower case as on Guard. On
  IBSng it is 3 to 32 letters, digits and `_`; on both, a name under 3 gets leading zeros. On Eylandoo, WGDashboard,
  wg-easy and X-Panel a short name gets none. On Eylandoo a name is letters, digits, `_` and `-` — the panel takes 80 of
  them, more than the shop ever makes. On WGDashboard (letters, digits and `_ = + . -`) and wg-easy (letters, digits and
  `_ . -`) a name has 15 characters at most, since the customer's WireGuard app calls the tunnel by it:
  `vip_{tg_id}_{seq}` gives `vip_123456789_1` for the customer 1234567890. On X-Panel a name is a Linux account on your
  server, so **every name the shop makes there begins with `xp_`**: `amir_1` is `xp_amir_1`, and `Ali`, typed by a
  buyer, is `xp_ali`. The rest is small letters, digits, `_` and `-`, 29 characters at most, and `root` is never in it:
  it is taken out of the pattern's names, and refused in a typed one.
- **`{n}` is each shop's own count**, so two shops selling on the same servers with one pattern of `{n}` would name
  alike, the one behind skipping the other's names: give each its own letters (`a{n}`, `b{n}`).
- **A name is never changed.** A new pattern names new services; those made before keep their names. So does a service
  handed to another customer ([service transfers](#service-transfers)): by the default pattern it still carries the
  previous owner's username (`ali_1`), with `{tg_id}` their id.

While neither switch is on, the customer is asked nothing. A name they chose that a service — or a client made by hand
on the panel — took before their order was delivered gives way to the pattern ([Bot guide](Bot-Guide.md#buying),
[Store API: buying](Store-API-Buying.md#a-purchase)).

## Channels

«کانال‌ها» — channels or groups a customer must join before using the bot:

- **«عضویت اجباری در کانال»** (off) — the rule. Checked after the phone, for customers only. On with an empty list, it
  asks nothing.
- **«کانال‌های اجباری»** — the list, which changes at once: «افزودن کانال» takes a link (`https://t.me/mychannel`), an
  `@name`, or — for a private channel — its numeric id (`-1001234567890`; an invite link cannot be looked up). **Make the
  bot an admin there first**: it must see the members, and for a private channel make the invite link itself (the
  «افزودن اعضا» right). ▲▼ the order, «بررسی دوباره» to check a channel again, «حذف» to take it off the list (asked
  first; the bot stays in the channel).

A customer missing a channel gets a button for each and «✅ عضو شدم», which checks again. Membership is trusted five
minutes once confirmed. When Telegram does not answer whether a customer is a member, the customer is let through — the
bot never locks the shop over a channel:

- **The channel is the reason** (the bot is no longer an admin there, or the channel is gone): everyone is let through,
  and the channel is flagged on the list («مدیر نیست»). Fix it and press «بررسی دوباره».
- **The reason is that one customer** (Telegram does not know them there), **or a moment's outage**: that customer is
  let through, and nothing is flagged.

A channel with no way in — its handle and invite link taken out of the database by hand — reads «لینک عضویت ندارد و از
کسی خواسته نمی‌شود» on the list, and no one is asked to join it. «بررسی دوباره» gets a public channel's handle back, or
a private one's invite link once the bot is an admin there.

## Prices

«نمایش قیمت» — how the shop's customers read prices: shorter, or in words of your own, «۸۸۰ هزار تومان» or «۸۸۰ ت»
for «۸۸۰٬۰۰۰ تومان». Amounts are kept, charged and paid in Toman as ever: only how they are written changes. **Nothing
changes until you choose** — every place shows the main display, full Toman, by default.

Two displays, the card leading with the one you make:

- **«نمایش سفارشی»** — Toman, 3 zeros dropped, «هزار تومان» by default.
- **«نمایش اصلی»** — Toman, no zero dropped, «تومان» by default: full Toman.

Each is three fields:

- **«واحد پول»** — «تومان» or «ریال» (ten to the Toman).
- **«صفرهای حذف‌شده»** — 0 to 6, each saying what 880,000 Toman becomes («۸۸۰٬۰۰۰ ← ۸۸۰»).
- **«واحد نمایشی»** — the words after the number, 16 characters at most: «تومان», «ت», «هزار تومان» and `T` a tap away
  («ریال», «هزار ریال» and `IRR` for Rial), any other typed; blank, the number alone.

Under each, «نمونه‌ها»: 880,000, 1,250,500, 99,000 and 0 Toman as customers would read them, and its warnings
([below](#warnings)).

**«کجا نشان داده شود»** — each place «اصلی» or «سفارشی», a preview under it following the form:

- **«پیام‌های ربات»** — the bot's messages, notices and reminders, and the wallet top-up's amount buttons; an amount a
  customer types is read in it too ([below](#what-customers-type)).
- **«دکمه‌های ربات»** — the buttons of the plans, of renewals, of the extras and of an agent's traffic.
- **«مینی‌اپ و وب‌سایت»** — the [mini app](Mini-App.md), the shop's website and any site on its Store API, one place for
  them all: a website reads the display from the API and shows prices as the shop does
  ([Store API: the shop](Store-API-Shop.md#showing-a-price)).

A price is written in whole Toman, rounded as everywhere, ten times that for Rial; then the zeros are dropped from its
end, and what they leave shows as a decimal, never rounded — «۱٬۲۵۰٬۵۰۰ تومان» with 3 zeros is «۱٬۲۵۰٫۵» —; then
Persian digits and the unit. A unit in Latin letters (`T`, `IRT`) stays after the number in right-to-left text.

| Display | 880,000 Toman reads |
|---|---|
| Toman, no zero, «تومان» (the main one's default) | «۸۸۰٬۰۰۰ تومان» |
| Toman, 3 zeros, «هزار تومان» (the custom one's default) | «۸۸۰ هزار تومان» |
| Toman, 3 zeros, «ت» | «۸۸۰ ت» |
| Toman, 3 zeros, blank | «۸۸۰» |
| Toman, 6 zeros, «میلیون تومان» | «۰٫۸۸ میلیون تومان» |
| Rial, no zero, «ریال» | «۸٬۸۰۰٬۰۰۰ ریال» |

**Always full Toman**, whatever the displays:

- **what an admin reads** — the panel, the bot's «⚙️ مدیریت», the report group, the website's admin API;
- **a sum the customer pays to the digit** — the card-to-card amount, with its Rial digits and «کپی مبلغ»; a gateway's
  sum and the gateway's fee inside it; a payment reminder's; the page they come back to after paying;
- **text kept for later** — an order's note, a draw's result, a refund's line in the wallet history.

A notice is worded in the display of «پیام‌های ربات» as it is sent, and the website's notices keep it so.

Every shop has its own displays: an agent sets theirs in their panel or bot, and you set an agent's while you work their
shop; an agent buying from the main bot reads the main shop's. In the bot: «💲 نمایش قیمت»
([Managing the shop from the bot](Bot-Management.md#settings)).

### What customers type

A top-up or a transfer typed — in the bot and in the mini app — is read in the unit the customer sees:

- **a number alone, or with the display's own unit**, counts in that unit: where prices read «۸۸۰ ت», «۸۸۰» is 880,000
  Toman, and «۱۲۰٫۵» 120,500;
- **«هزار» and «میلیون»** count as themselves: «۵۰ هزار تومان» is 50,000 Toman;
- **«تومان» or «ریال» after a number**, where it is not the display's own unit, means just that currency: «۲۰۰٬۰۰۰
  تومان» is 200,000 Toman in a «ت» shop;
- **a price copied from a message** reads back as it was.

**Whenever a display is not plain full Toman, every confirmation that moves money says the full Toman beside it**,
before anything is paid or sent: «۸۸۰ ت (۸۸۰٬۰۰۰ تومان)». In a shop showing whole Rial (Rial, no zero dropped), an
amount that is no whole Toman is refused, saying «رقم آخر مبلغ ریالی باید صفر باشد.». What you type in the panel, and
the Store API's numbers, stay whole Toman.

### Warnings

Under each display — and over the bot's card —, never holding a save back:

- **no unit** while the figures are not full Toman: a customer cannot tell «۸۸۰» is 880,000 Toman;
- **a unit naming the other currency** than the figures count — quiet where the zeros make the figures exactly that
  currency's amount (Rial with 1 zero dropped and «تومن»);
- **«هزار» or «میلیون» in the unit** with other zeros dropped than they need — it says how many to drop.

### In the panel

- **A price you type where customers see it** — a plan's prices, the wallet's offered amounts — says under it what they
  see while a place shows a display of your own: «مشتری می‌بیند: ۸۸۰ ت», with the place's name where not every place
  shows it alike.
- **The previews of «متن‌های ربات»** show amounts in the display of their place — a button's in that of the buttons
  ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md#amounts-in-a-text)).
- **«متن‌هایی که شاید باید عوض شوند»**, at the foot of «نمایش قیمت» — while the bot's messages or buttons show other than
  full Toman, the texts you reworded yourself that still say «تومان», «تومن» or «ریال» where it shows, each a link to its
  editor: an amount now carries its own unit, so such a text may say it twice, or wrongly.

## Wallet

«کیف پول» — the bot's «💰 کیف پول + شارژ»:

- **«حداقل مبلغ شارژ (تومان)»** — 1,000 to 500,000,000, 10,000 by default — `10000`, `10,000` or `۱۰٬۰۰۰`.
- **«مبلغ‌های پیشنهادی (تومان)»** — the amounts offered as buttons, apart by spaces, «،» or commas: 50000، 100000،
  200000، 500000 by default; 8 at most, none below the least; empty, «✏️ مبلغ دلخواه» alone. An amount may set its
  thousands apart (`50,000, 100,000` is two amounts); a comma between digits that are not a group of three splits them.
- **«دکمه‌های مبلغ تصادفی»** — buttons of amounts drawn at random, after the presets: **«تعداد دکمه‌ها»** (0 to 8, 0 by
  default: none), drawn between **«کمترین مبلغ تصادفی»** (50,000 by default, never below the least top-up) and
  **«بیشترین مبلغ تصادفی»** (500,000), each rounded to **«گرد کردن»** (1,000: whole thousands). The amounts are drawn
  anew each time the screen opens — the website's wallet gets its own draw too —, none twice and none a preset; a range
  holding no rounded amount offers none.
- **«مبلغ تصادفی افزوده به شارژ کارت به کارت (تومان)»** — 0 to 9,999, 0 (off) by default: a card-to-card top-up gets a
  small sum from 1 to this many Toman added at random, so every transfer is a different amount and its receipt is told
  apart at a glance; the customer transfers the whole sum and the whole sum goes to their wallet.

A customer picks an amount, or types any other from the least to 500,000,000 — Persian digits, separators, «هزار»,
«میلیون» and «تومان» are fine: «۵۰ هزار تومان» ([amounts typed](Bot-Guide.md#amounts-typed)). The buttons and what is
typed are in the display of the bot's messages ([Prices](#prices)): where it is not full Toman, the checkout says the
full Toman beside the amount. A top-up is paid by any way to pay but the wallet.

## Money back on a delete

«بازگشت وجه», the wallet section's second card (in the bot «🔙 بازگشت وجه», opened from the wallet's card) — what a
service's delete offers to give back to the customer's wallet, of what they paid for its current period
([Services](Services.md#money-back-with-a-delete)):

- **«مبنای محاسبه»** — «کمتر حجم و زمان باقی‌مانده» (the default: the customer used more of one, and that one counts),
  «فقط زمان باقی‌مانده» (however much traffic was used) or «فقط حجم باقی‌مانده» (however much time passed). Under the
  default, a service with unlimited traffic, or that never ends, is counted by the other alone; under «فقط حجم
  باقی‌مانده» a service with unlimited traffic, and under «فقط زمان باقی‌مانده» one that never ends, gets nothing back.
  The card works an example out by the rule chosen.
- **«کسر کارمزد (٪)»** — 0 to 100, 0 by default: that much of the amount worked out is kept.

The amount is only offered: support sees it with its breakdown before each delete, and gives back that, less, more up
to what was paid, or nothing.

## Wallet transfers

«انتقال موجودی», in every shop — whether a customer may send money from their wallet to another customer of the shop,
with no fee:

- **«مشتری‌ها بتوانند موجودی کیف پولشان را به مشتری دیگری منتقل کنند»** (off) — on, the wallet's screen in the bot
  shows «💸 انتقال موجودی» beside «➕ افزایش موجودی»: the customer sends the recipient's numeric Telegram id, sees their
  name, types the amount, and confirms whom and how much ([Bot guide](Bot-Guide.md#sending-money-to-another-customer));
  the website may offer it too. Off, nobody sends any.
- **«کمترین مبلغ انتقال (تومان)»** — 10,000 by default — and **«بیشترین مبلغ هر انتقال (تومان)»** — 5,000,000 by
  default, never below the least: one transfer moves no less and no more (1,000 to 500,000,000 each).
- **«سقف روزانه هر مشتری (تومان)»** — 10,000,000 by default; 0 is no cap: the most a customer sends in a day, counted
  from midnight on the shop's clock («منطقه زمانی», [Panel settings](Panel-Settings.md#the-app)). Any other cap is at
  least the least transfer — one below it would leave no transfer to make, and is refused (as is raising the least past
  the cap).

Only the wallet's own balance goes, never an agent's credit: a wallet in debt sends nothing, and says so. The recipient must be a
customer of the same shop who started the bot once, not banned. The money moves at once, in one piece: each wallet's
history gets a line naming the other customer («انتقال موجودی به Sara (@sara)», «دریافت موجودی از Ali (@ali)»), the
recipient is told in the bot, the sender keeps a notice on the website, and every transfer is reported in the report
group's «شارژ کیف پول» with both balances after it. A transfer is not taken back: to set one right, debit and credit the
two wallets by hand from their wallet dialogs ([Customers](Customers.md)), where a transfer's line links the other
customer. A customer looks up at most 10 ids in 10 minutes — service transfers' lookups counted with them — and sends at
most 10 transfers an hour.

## Card-to-card payments

«پرداخت کارت به کارت», in every shop — how a card-to-card payment is taken ([Orders and
payments](Orders-And-Payments.md#receipts)):

- **«جلوگیری از اسکرین‌شات و فوروارد»** (on) — the bot's message with the card number is sent protected: Telegram lets
  nobody forward or save it, or copy its text, and its mobile apps take no screenshot of it. It comes as a message of
  its own in place of the checkout (Telegram protects a message only as it is sent). Off, it is drawn in place of the
  checkout as any screen. Either way, buttons under it copy the card number and the amount — the amount in Rial (ten to
  the Toman), in Latin digits without separators, as a banking app takes it.
- **«هدایت پرداخت کارت به کارت به پیوی پشتیبانی»** (off) — on, no card is shown at all:
  - **The customer** reads the order's number and amount and is sent to support's private chat — «راه ارتباط با
    پشتیبانی» of [General](#general), with a button to it when it is a handle or a link — to get the card and send the
    receipt there. The method's note («توضیحات برای مشتری») comes under it, as under a card. A payment reminder of such a
    payment sends them there too (one shown a card before you switched this on still asks for its receipt in the bot).
    The website's checkout gives no card either, but the same way to support and the same note.
  - **The payment** waits for you to approve it on «پرداخت‌ها» once you see the money; the bot waits for no receipt. It
    never expires — not after an unpaid order's hours (48 by default), nor at a discount code's hold: cancel one never
    paid with «لغو پرداخت».
  - **No card of the method is picked** for it: none's daily cap fills, a method is offered whatever its cards'
    switches and caps («روش‌های پرداخت» says so), and «پرداخت‌ها» and the group's «رسیدها» say «کارت در پیوی پشتیبانی
    داده شد» where a card would be. A card-to-card top-up still asks its few Toman more («مبلغ تصادفی افزوده به شارژ
    کارت به کارت» of [Wallet](#wallet)), a sum no other open payment in support's chat asks — so a receipt sent there is
    told apart by its amount.
  - **It needs «راه ارتباط با پشتیبانی»**: refused while that is empty — and should it be emptied later, the card is
    shown again (both [General](#general) and this section warn of it).
  - **Switching it**: a payment begun before the switch keeps the card it was shown; one begun in support's chat stays
    waiting for you after you switch it off, and gets a card only when the customer pays it again.
- **«هر مشتری فقط یک رسید در انتظار بررسی»** (on) — while a receipt of a customer's waits for review, they send no
  other receipt and start no other card-to-card payment — in the bot or on the website, two receipts sent at the same
  moment included —; they are told the receipt of that order is with support. The wallet still pays. Off, a customer
  may send several receipts at once.

## Renewal

«تمدید سرویس», two cards:

- **«تمدید سرویس»** — the rule of every renewal, the customer's and the automatic one — but on a server that sells
  packages, where a renewal buys the plan's package again whatever these say
  ([Services](Services.md#a-service-on-a-server-that-sells-packages)) —, in two switches and two parts. Whatever they
  say, a renewal made before the period a renewal before it bought has begun takes that one's place: its days and
  traffic come off the service and its money is not given back, which the customer reads before paying
  ([Services](Services.md#renewals)).
  - **«حجم باقی‌مانده به دوره جدید منتقل شود»** (off), for «افزایش روز و حجم»: off, the traffic the paid period leaves
    unused stays usable until that period ends, then goes, and the new period starts with the plan's traffic; on, it is
    added to the new period. Renewing early never takes anything away before its time.
  - **«تغییر پلن در تمدید»** (on): a customer may renew a service onto another plan of its server, in the bot and on the
    website, paying that plan's renewal price — only a plan sold on the same inbounds as the service's own, since the
    service is not moved; on a server without inbounds or one that sells packages, any plan there —; the service is on
    the new plan from then on, «تمدید خودکار» too. Off, a service renews on its own plan alone — and one whose own plan
    is taken out of renewals is not renewed ([Services](Services.md#renewing-on-another-plan)). A service without a plan
    picks among the server's plans either way.
  - **«آستانه مجاز تمدید»** — from when a customer may renew a running service, in the bot and on the website: «روز
    مانده به پایان» (0 to 365) — once the end of its period in use is that near —, and «درصد حجم مانده» (0 to 100) —
    once that share of its period in use's traffic or less is left. A renewal ahead counts for neither, since the next
    renewal replaces it. With both, whichever comes first; with both 0 (the default), any time.
    - An ended service may always be renewed.
    - One waiting for its first connection has no end date yet: before it connects, only the traffic share lets it in.
    - One that never ends has no end date to wait for: only the traffic share holds it back — without one (none set, or
      an unlimited service), it may be renewed at any time.
    - One with unlimited traffic, with no days set, waits for that share of its term instead: a 30-day service at 20%
      from its last 6 days.

    Before then the bot's «♻️ تمدید سرویس» still lists it, and a tap says from when («⏳ تمدید این سرویس از … ممکن
    است.», a [bot text](Bot-Texts-And-Keyboards.md) you may reword). This threshold does not hold back automatic
    renewal, which runs on its own days before the end («تمدید خودکار», below).
  - **«روش‌های تمدید»** — how a renewal adds its plan, a switch each, one at least on:
    - **«افزایش روز و حجم»** (on): the plan's days on top of the days left, its traffic on top of the service's — the
      traffic left as the switch above says;
    - **«ریست حجم + افزایش روز»**: the plan's days on top of the days left; the traffic counted afresh from the plan's,
      what was left lost;
    - **«ریست زمان + انتقال حجم»**: the term starts again from now with the plan's (the days left lost); the plan's
      traffic on top of what is left, whatever the switch above says.

    Every method brings the plan's device limit, the extra devices bought for the period before gone with it — by the
    first two at the end of the period in use, by the third at once ([Plans](Plans.md#devices-and-renewals)).

    With more than one on, the customer picks one on the renewal's checkout (a button each in the bot; the website asks
    the same) and sees the end date and traffic it leaves; the checkout opens on the first one on, and the price is the
    same by each. **«روش تمدید خودکار»** — one of those on — is the one automatic renewal uses; by «ریست زمان + انتقال
    حجم», which drops the days left, it waits for the last run before the service's end (below). Switching a
    method off takes it away from checkouts at once; a checkout drawn before it shows itself again before anything is
    paid. A renewal's order says the method it was by in its dialog («روش تمدید»,
    [Orders](Orders-And-Payments.md#orders)), and the report group's «تمدیدها» names it unless it was «افزایش روز و حجم».
- **«تمدید خودکار»** — the customer's switch on a service's screen («🔁 تمدید خودکار»): «چند روز پیش از پایان سرویس» (1 to
  30, 2 by default) the plan's price is taken from their wallet and the service renewed. «برای سرویس‌های جدید روشن باشد»
  (off) starts services bought from then on with it on.
  - **Where it is offered**: on a service that is active, ends some day and still has its plan — a plan offered in
    renewals («در تمدید», [Plans](Plans.md#where-it-is-sold)) whose term is
    those days at least (an hourly plan's never is: a renewal adds its term, and a shorter one would leave the service
    due again at once) — **and only while the wallet is switched on** («روش‌های پرداخت») and takes its renewal price,
    within its «کمترین مبلغ» and «بیشترین مبلغ» ([Payment methods](Payment-Methods.md#the-least-and-most-amount)) — and
    while the renewal would end the service by 17 January 2038 («۲۸ دی ۱۴۱۶»), the last day the shop's dates hold: one
    that would end later is not offered it, and its customer is reminded of its end instead.
  - **A wallet short of the price** is told once, and tried at every run — every half hour by default — until it can
    pay. The panel's word on the end is asked first, so nothing is charged while a panel does not answer.
  - **Each end date is renewed once**: a renewal since its days began — automatic or the customer's own, refunded since
    or not — that left the end where it was is not followed by another. Nor is a service renewed whose renewed period
    has not begun: a renewal then would replace one paid for ([Services](Services.md#renewals)).
  - **By «ریست زمان + انتقال حجم»** the renewal waits for the last run before the end — the runs come every half hour by
    default, so at most 35 minutes ahead: the interval set in
    [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule) and 5 minutes —, and the term it starts afresh throws
    away no more than that. A wallet short of it is still told «چند روز پیش از پایان سرویس»; it then has to hold the
    price at that last run.

## Extra traffic, time and devices

«حجم، زمان و کاربر اضافه» («خرید اضافه» in the settings column) — what a customer buys on top of a service they have,
each on its own, from the service's screen in the bot ([Bot guide](Bot-Guide.md#extra-traffic-time-and-devices)) or on
the shop's website ([Store API](Store-API-Buying.md#extra-traffic-time-and-devices)): more traffic, by the GB, more
time, by the day, and more devices at once («کاربر اضافه» — the service's IP limit, «تعداد کاربر» on a plan), by the
device. Paid like a purchase — the wallet adds it at once, a card waits for its receipt —, each an order of its own
(«حجم اضافه», «زمان اضافه», «کاربر اضافه» on [the orders screen](Orders-And-Payments.md#orders)).

- **«فروش حجم، زمان و کاربر اضافه»** (off) — the switch, for all three. Off, nothing is sold: not at these prices, nor
  at a plan's own.
- **«ارز قیمت»** («تومان») — the currency the shop's prices below are written in: Toman, or one switched on in
  [«نرخ ارز»](Exchange-Rates.md) whose rate is usable now ([below](#extras-priced-in-another-currency)). The labels and
  bounds below are Toman's.
- **The shop's prices** — a block for each, «حجم اضافه», «زمان اضافه» and «کاربر اضافه», side by side where there is
  room:
  - «قیمت هر گیگابایت (تومان)» / «قیمت هر روز (تومان)» / «قیمت هر کاربر برای ۳۰ روز (تومان)» — the price of one unit,
    whole Toman (`3000`, `3,000` or `۳٬۰۰۰`), up to 100,000,000. Empty, that extra is sold only as the amounts below
    with a price of their own, and none is typed.
  - «حجم‌های پیشنهادی» / «زمان‌های پیشنهادی» / «تعدادهای پیشنهادی» — the amounts the customer gets as buttons, 8 at most
    («افزودن مقدار», ✕ to take one away): an amount — 1 to 10,000 GB, 1 to 365 days, 1 to 20 devices, each once — and
    its own price. Left empty, its price is the unit price times the amount, which the field shows; without a unit
    price, every amount needs its own. A row left empty is nothing.
  - «حجم دلخواه» / «زمان دلخواه» / «تعداد دلخواه» — «کمترین» and «بیشترین»: with a unit price, the customer may type any
    amount between them instead (1 to 100 GB, 1 to 30 days and 1 to 5 devices by default; 10,000 GB, 365 days and 20
    devices at most). Without one, they are kept unused.
  - «پیش‌نمایش در ربات» — the buttons the prices make as they are typed, each with what it costs, and what may be typed —
    or that nothing of that extra is sold. An amount that would have no price is drawn «بدون قیمت» and said so: the save
    refuses it.
- **Devices are priced for 30 days** and each service pays its share for the days left of its period, which is how long
  they last: the price of the amount × days left ÷ 30, rounded up to whole Toman — a service 15 days from its end pays
  half, one 60 days away twice. The days are counted to its end date — or, renewed before then, to the end of the period
  it is in, when the renewal takes over (a part of a day is a day, at least 1); a service still waiting for its first
  connection counts its whole term, one that never ends a full 30. The bot, the website and a discount code's check all
  show and charge that same share. A renewal brings its plan's device limit — at the end of the period in use, or at
  once for a service whose period is over ([Plans](Plans.md#devices-and-renewals)) — and the customer buys devices again
  for the new period; a refund takes them back while their period lasts.
- **A plan's own prices** stand in for these, for its services alone
  ([Plans](Plans.md#extra-traffic-time-and-devices)); these are every other plan's.

What counts as a change is what the save would keep: an empty row, the rows' order or how a number is written is none.
Traffic is offered for a service with a quota, days for one with a term — neither for one switched off by support, nor
for one ended on both counts, which a renewal is for, nor for a free test ([Test accounts](Test-Accounts.md)). Devices
are offered for a service with a device limit (an unlimited one takes none) whose time and traffic have not run out (a
renewal of one ended would replace their period at once), on a server whose panel enforces the limit — 3X-UI, HMPanel,
Rebecca and NX-Panel do, Remnawave by its HWID device limit, Zagros by its IP limit, its HWID device limit or both, as
its server is set, W-UI by its *Users*, a file for each, VPN-UI by its IP and device limits, and Eylandoo, X-Panel and
IBSng by connections at once; PasarGuard, Marzban, Hiddify Manager, S-UI, F-UI, Guard, Marzneshin, WGDashboard and
wg-easy have none, nor has a «پنل سفارشی» unless its recipe both sends and reads one ([Custom
panel](Custom-Panel.md#what-a-custom-server-offers)), so their services are offered none. Eylandoo counts each protocol
apart, and W-UI and VPN-UI do not hold every protocol to it: on VPN-UI's WireGuard, AmneziaWG and GRE, and on some of
its IKEv2, extra devices are sold and give nothing ([Servers](Servers.md#vpn-ui)). Eylandoo holds 99 devices at most and
IBSng 254, so a service there with more is unlimited and is offered none. In an agent's shop the extra traffic its
customers buy comes out of the agent's traffic, and no more is offered than is left ([Agency](Agency.md)); extra days
and devices cost it nothing.

### Extras priced in another currency

With «ارز قیمت» set to another currency — `0.03` Tether a gigabyte, say —, the shop's prices are written in it, with at
most its decimals, and customers pay their Toman at its «نرخ قیمت‌ها», each price rounded up to whole Toman (the owner's
rounding step is a plan's): an amount offered at its own price comes to whole Toman, and an amount at the unit price is
the unit's Toman times it — so the price shown for a unit times the amount is what is charged. The preview shows the
Toman beside each. A plan's own prices are in the plan's currency, the same way ([Plans](Plans.md#a-price-in-another-currency)).

- **Changing the currency** empties every price — the units' and the amounts' own, the amounts kept (the bot asks first,
  and drops the amounts too) —: write them in the new one; the same numbers sent again are refused. A currency whose rate
  is not usable is not picked; one picked before keeps its prices and waits.
- **While its rate is not usable** — switched off, waiting for its first rate, too old — nothing of the list is offered,
  and a checkout of it says «قیمت این مورد به … است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.»
  ([Exchange rates](Exchange-Rates.md#while-a-currency-cannot-be-used)). A price past the most a list takes at the rate
  now is refused at the save, and not sold.
- **The order keeps what it came to in the currency** («قیمت ارزی») — not for devices, whose price is a share of the days
  left —, and a payment method in that currency asks it exactly
  ([Orders and payments](Orders-And-Payments.md#a-payment-in-another-currency)).

## Pay as you go

«پرداخت به ازای مصرف» — plans with no traffic and no term, whose services the customer's wallet pays by the GB:

- **«فروش پلن‌های پرداخت به ازای مصرف»** (off) — whether the shop sells such plans. Off, none is offered, and the
  services sold already go on and are charged.
- **«موجودی خاموش شدن سرویس (تومان)»** — 0 to 100,000,000, 0 by default: at this balance or below, the customer's
  services go off until a top-up.
- **«کمترین مبلغ هر برداشت (تومان)»** — 1 to 100,000,000, 1,000 by default: usage is added up to this much, then taken; what
  is less, once a day.
- **«یادآوری کم شدن موجودی (گیگابایت)»** — 0 to 1000, 1 by default: one reminder when the wallet covers only this many GB
  more; `0` sends none.
- **«حذف سرویس خاموش‌شده (روز)»** — 0 to 365, 0 by default: a service the wallet kept off for this many days is deleted;
  `0` never deletes one.

How these work together, the plans themselves and what customers see: [Pay as you go](Pay-As-You-Go.md).

## Reminders

«یادآوری» — both off until switched on, each said once while the service stays past its line, and again after a
renewal or more traffic:

- **«یادآوری نزدیک شدن تاریخ پایان»** — «چند روز پیش از پایان سرویس», 1 to 30, 3 by default. A service whose «تمدید
  خودکار» is on hears from the renewal instead — but in an agent's bot whose selling is suspended, where nothing renews
  ([Agency](Agency.md#the-terms-of-selling-an-end-and-a-monthly-minimum)), or at a renewal price the wallet does not
  take ([Payment methods](Payment-Methods.md#the-least-and-most-amount)) —, and one whose term is no longer than those
  days (an hourly plan's) is not reminded at all: it would be the moment its clock started.
- **«یادآوری تمام شدن حجم»** — «بعد از مصرف چند درصد حجم», 50 to 99, 80 by default. Unlimited services never.

Each comes with «📊 مشاهده سرویس». The services are read from their panels every 15 minutes by default, and the
reminders follow ([the task schedule](Running-In-Production.md#the-task-schedule)).
A free test is never reminded.

## Ended services

«سرویس‌های منقضی‌شده», the card «حذف سرویس‌های منقضی‌شده» — whether a service that ended goes by itself:

- **«حذف خودکار سرویس‌های منقضی‌شده»** (off) — on, a service that ended — its time or traffic ran out, or its panel no
  longer has it — is removed from its panel and the shop once it has been over the hours below, quietly: the customer is
  not told, and the orders that sold it keep their record. The report group's «حذف سرویس‌ها» lists those each run
  removed, in one report. Off, an ended service stays until the customer renews it or
  you delete it.
- **«فاصله حذف (ساعت)»** — 0 to 8760 (a year), 24 by default, counted from when the service ended: the deadline it
  passed, else when its panel said its traffic was used up or its client gone. `0` removes it at once. The field's hint
  says what the number means («۱ روز بعد از پایان حذف می‌شود.»); it is held while the switch is off, unless you
  changed it.

Never removed:

- a service switched off by support;
- one with an order about it still open — waiting for its payment (a renewal whose receipt waits for review), being
  delivered, or failed and waiting for support's retry;
- one renewed or extended since the shop last read it: each is read from its panel again just before it goes. One that
  runs again starts its hours anew if it ends again.

The services are checked every 15 minutes by default ([the task schedule](Running-In-Production.md#the-task-schedule)),
right after they are read from their panels; one whose panel the shop leaves
alone after a failure waits for a later check, and one its panel no longer has goes without asking it
([Services](Services.md#what-runs-by-itself)). While the rule is on, the customer sees when an ended service goes: its
screen in the bot and its renewal's checkout say «🗑️ اگر این سرویس تا … تمدید نشود، حذف می‌شود.» (a bot text you may
reword or empty), and the shop's website reads the moment as `removes_at`. A service's dialog in the panels shows it as
«حذف خودکار». Free tests go by their own rule, on «اکانت تست › تنظیمات» ([Test accounts](Test-Accounts.md#the-clean-up)).

## Services added by their link

«افزودن سرویس با لینک», the main shop's alone — whether a customer may add a client you made by hand on a panel to their
account by sending its subscription link or one of its configs:

- **«مشتری‌ها بتوانند سرویس را با لینکش اضافه کنند»** (off) — on, the bot takes such a link anywhere it waits for
  nothing else, and «سرویس‌های من» shows «➕ افزودن سرویس»; the website may offer it too. The first customer to send a
  client's link gets it, and every one is reported in the report group's «خریدها». Off, a link sent to the bot is an
  unknown message. On a server that delivers configs alone, a client its panel serves no subscription link for is
  taken all the same.

The whole of it — what the customer sends, who gets it, putting a wrong one right, renewing one — is in [Services added
by their link](Service-Claims.md).

## Service transfers

«انتقال سرویس», in every shop — whether a customer may hand one of their services to another customer of the shop, free:

- **«مشتری‌ها بتوانند سرویسشان را به مشتری دیگری منتقل کنند»** (off) — on, a service's screen in the bot shows «🔁
  انتقال سرویس»: the customer sends the recipient's numeric Telegram id, sees their name, and confirms; the website may
  offer it too. Off, only support transfers a service, from its dialog
  ([Services](Services.md#handing-a-service-to-another-customer)) — which support may whatever this says.

The service goes as it is — its link, configs or username and password, end and traffic, and its name on the panel,
which by the default pattern carries the previous owner's username ([service usernames](#service-usernames)) —, its
«تمدید خودکار» off. The recipient is told in the bot — and that the previous owner keeps the link until they tap «تغییر
لینک» —, and every transfer is reported in the report group's «خریدها». The recipient must have started the bot once. A
free test, a service gone from its panel, and one with an order the customer made still open (waiting for its payment or
receipt, being delivered, or failed and waiting for you) stay where they are. A customer looks up at most 10 ids in 10
minutes and hands on at most 5 services an hour. What the customer sees, step by step: [Bot
guide](Bot-Guide.md#handing-a-service-to-another-customer).

## Referrals

«زیرمجموعه‌گیری» — the program's switch, «زیرمجموعه‌گیری فعال باشد», and four parts: «پورسانت» (the share of a
payment, a renewal's own share, «فقط اولین پرداخت هر زیرمجموعه»), «هدیه شروع», «جایزه دعوت» and «هشدار زیرمجموعه‌گیری
فیک». The whole of it: [Referrals](Referrals.md).

## The report group

«گروه گزارش‌ها» — connecting the shop's Telegram group, and «بخش‌های گزارش», a switch per topic, all on by default, with
«ساعت گزارش روزانه» (any hour and minute, picked on a clock; 00:00 by default) under «گزارش روزانه»'s switch, held while
it is off
([Report group](Telegram-Group.md#the-daily-report)).

## The QR card

«کد QR»:

- **«ساخت کد QR»** (on) — a delivered service, a moved one, a new link and «🔗 لینک اشتراک» come as a picture: the
  subscription link as a QR code the customer scans into their app, the service's text as its caption. Off, the text
  goes alone, the link in it. On a server that delivers configs ([what customers get](Servers.md#what-customers-get))
  the configs go as messages of their own — never in a caption —, and while this is on, «🔳 کد QR کانفیگ‌ها» under them
  sends a QR card of each config, its name as caption, in one album: ten at most, one too long for a code left out. A
  config's own screen in «📄 کانفیگ‌ها» — the configs a server hands over, or [the configs inside the
  link](Servers.md#the-configs-inside-the-link) — is its QR card, its name and link as caption. A config that is a file
  needs no button: the QR code of its text follows the file by itself, unless the text is too long to scan ([configs
  that are files](Servers.md#configs-that-are-files)). Off, the configs come without that button and the files without
  their codes, and a config's screen is its text.
- **«پس‌زمینه کد QR»** — the picture the code is drawn on: a dark one with a white square in the middle ships with the
  shop. «آپلود تصویر جدید» takes a PNG, JPG or WebP, at once:
  - 5 MB and 16 megapixels at most; a side over 2048 pixels is shrunk;
  - not a banner: a picture whose long side is more than 20 times its short side is refused, since Telegram takes no
    photo of that shape;
  - a square one, the white square in its middle, works best; a small one is drawn larger, so the code stays readable.
    The dense code of a config file takes the middle square of any other shape.

  «بازگشت به پیش‌فرض» asks first, then puts the shipped one back.

**When no card can be made, the text goes alone, the link in it** — the customer never loses their link to a picture:

- the server's PHP has no GD (the picture library);
- the text, with its values filled in, is too long for a picture's caption (1,024 characters);
- the link cannot be drawn as a QR code (one far too long);
- the background cannot be read, or the card would be larger than Telegram takes as a photo;
- Telegram refuses the picture: the text follows in its place.

## The bot's admins

«مدیران ربات», card «مدیریت فروشگاه از ربات» — nothing to set: the card explains what the bot's admins can do and links
to them. The shop's admins are its customers whose role is admin («کاربران › نقش › مدیران ربات»), and each manages the
shop from the bot's private chat, with «⚙️ مدیریت» or `/admin`, with your access in the main bot and the agent's in an
agent's bot ([Managing the shop from the bot](Bot-Management.md#the-shops-admins)). The role is the switch: there are no
grants, and taking the role away — or a ban — ends it at their next message.

Their decisions keep their own name, and none is about their own account, which is another admin's, or yours; what would
hand over the main bot or your seat is yours alone
([what an admin may not do](Bot-Management.md#what-an-admin-may-not-do)). Two admins can still decide about each other's
account: give the role only to people you trust. In the bot,
«⚙️ تنظیمات › 🛡 مدیران ربات» lists the admins and makes another. The shop's website lets them in apart, with grants of
its own ([Website](Website.md#the-shops-admins)).

## Watch out for

- **The bot's admins are customers given the role** on «کاربران» ([Customers](Customers.md#the-bots-admins)) — your panel
  login is not one of them; your own Telegram account is made one when you link it from «مدیریت از ربات»
  ([Managing the shop from the bot](Bot-Management.md#your-own-telegram-account)).
- **Reminders, automatic renewals, usage charges, the removal of ended services and approvals by themselves need the
  scheduler** running — the host's cron job (or the poller, where one runs:
  [Running in production](Running-In-Production.md#the-scheduler)).
- **A removed service is gone for good**: its customer can no longer renew it, and a new purchase gets a new link. Give
  «فاصله حذف» hours enough for a customer to come back and renew.
- **A display that drops zeros changes what a number typed means**: where prices read «۸۸۰ ت», a customer typing
  «۲۰۰٬۰۰۰» asks for 200,000,000 Toman — the confirmation says so in full Toman before anything moves
  ([Prices](#what-customers-type)).
- **Viewing an agent's shop**, you edit that agent's bot.

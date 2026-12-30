[فارسی](fa/Agency.md)

# Agency

An agent is a reseller with **a bot of their own** — its own customers, plans, payment methods, texts, menu, settings,
report group and website, built on the shop's servers —, who buys the traffic their bot sells from the main bot at their
level's price per GB. An agent is a customer of the main bot; their wallet with the shop may go below zero by the credit
you give them. «فروش › نمایندگان» is the owner's: «درخواست‌ها», «نماینده‌ها», «سطح‌ها» and «تنظیمات».

## Setting it up

1. **«سطح‌ها»** › «افزودن سطح»: a level is a name the customers and agents read («نام سطح»: «برنزی», 32 characters at
   most, unique) and **a price per GB** («قیمت هر گیگابایت (تومان)», whole Toman). ▲▼ is the order the bot lists them
   in. A level agents are on is not deleted: move them to another first.
2. **«تنظیمات»** — «برنامه نمایندگی»:

   | Field | What it is |
   |---|---|
   | «نمایندگی فعال باشد» | Off by default. Off, no new request is taken and the menu's «نمایندگی» is hidden from customers; agents keep their account and their bots run |
   | «اعتبار اولیه نماینده (تومان)» | How far below zero an agent's wallet may go, given by an approval from the report group (the panel asks it per approval); 0 by default |
   | «کمترین خرید حجم (گیگابایت)» | The least an agent may buy, 10 by default |
   | «حجم‌های پیشنهادی (گیگابایت)» | The amounts offered as buttons, apart by commas: 50، 100، 200، 500 by default — 8 at most, none below the least |
   | «مدت نمایندگی (روز)» | How long an agency approved now lasts, from its approval — its bot's selling stops then ([below](#the-terms-of-selling-an-end-and-a-monthly-minimum)); 0 (the default) for no end |
   | «کف خرید ماهانه (تومان)» | The traffic, in Toman, an agent approved now buys each Jalali month at least; 0 (the default) for none |
   | «هشدار پیش از توقف (روز)» | How many days before an agency's end, or before a month ends with its minimum unmet, the agent is warned; 3 by default |

   The term and the minimum are an approval's starting point — the panel's approval asks both, the report group's takes
   them as they are —; each agent's are changed on their own row afterwards.

3. The main bot's menu needs its **«🤝 نمایندگی»** button — the page warns while it is missing, with a link to «کیبوردها».

## Becoming an agent

A customer presses «🤝 نمایندگی» in the main bot: the terms and each level's price per GB, and «📝 درخواست نمایندگی»,
which asks a few words about them (500 characters) — one request at a time. It arrives in two places:

- **«درخواست‌ها»** (it opens on those waiting): «تایید» asks the level, the credit, the agency's end and the monthly
  minimum (the program's by default), and approves with «تایید و نماینده کردن»; «رد» asks an optional note the customer
  reads.
- **The main bot's report group, «نمایندگی»**: «✅ تایید» offers a button per level and approves with the program's
  credit; «❌ رد» rejects without a note. For whoever manages the main shop from its bot alone: its admins and your
  linked Telegram account. An approval refused as it stands — the program's
  «مدت نمایندگی» would end it after 17 January 2038 («۲۸ دی ۱۴۱۶»), the last day the shop can keep — says why in a popup
  and keeps the request's buttons: shorten the term in «تنظیمات», or approve it in the panel with an end of your own.

Whichever decides first stands; the other says it was decided. The customer is told — approved, with their level, price
and credit, and their agency's end and monthly minimum when they have them. **Approval opens their shop**: their bot's
place, with its wallet as a way to pay. A returning agent starts their terms of selling afresh, a suspension of before
gone.

«درخواست‌ها» shows who decided each request and when: a bot admin who decided it in the report group by the first and
last name on their account (by their @handle or Telegram id when it shows none), you by your login.

## The agent's side

In the main bot, «🤝 نمایندگی» is then their account — level and price per GB, the traffic their bot may still sell,
their wallet and credit, their bot and what it sold, their agency's end, this month's traffic bought against their
minimum, and why their bot sells nothing when it does not — with:

- **«💾 خرید حجم»** — a preset or a typed amount (from the least to 100,000 GB; «۵ هزار گیگ» is read as 5000), paid
  through the checkout at their level's price; the wallet counts their credit. The traffic is added as it is paid (a card's, once you approve its receipt).
- **«🤖 ربات من»** — the token of a bot they made in @BotFather, sent here; the message is deleted at once. A new token of
  the same bot replaces it; another bot is refused (its customers know the first) — moving an agent to another bot is
  not done from the panel.
- **«🔐 ورود به پنل»** — a link to their panel, good once and for ten minutes; its code never reaches a server's logs. A
  new link replaces the last. A browser holds one agent's panel at a time: a link opened where another agent is signed
  in asks before taking their place, and a tab still showing the other's panel then closes, saying so — nothing done in
  it reaches the wrong shop. Your own panel stays open beside an agent's.
- **«➕ افزایش موجودی»**.
- **«🔄 درخواست تمدید نمایندگی»** — while their agency has an end ([below](#renewing-an-agency)).

Their panel ([Panels](Panels.md#an-agents-account)) is their shop: plans, payment methods, orders, customers, texts,
tutorials, settings, website — and their account, with the traffic's history and their terms of selling («شرایط فروش»). They cannot
buy traffic there: it is the main bot's. Their shop's backups are theirs too («تنظیمات پنل › پشتیبان‌گیری», and their
report group's «پشتیبان‌گیری» topic): their own shop's rows alone, restored only in their shop, and never your part of
it — their traffic, terms and suspension, your servers, what you keep from their shop
([Backups](Backups.md#a-shops-restore)). While their bot's selling is suspended, or its end or a short month is near,
their account and their dashboard's «نیازمند توجه» say so, and why — and a strip over every other page of their panel
leads to the account.

**Prices in a currency, at your rates.** An agent may write their plans' prices, their fixed prices in other currencies
and their extras list in any currency you switched on in [«نرخ ارز»](Exchange-Rates.md#agents-shops) — the rates are
yours, the main shop's, for every shop: they have no page of rates, and their forms say «این ارز را فروشگاه اصلی روشن
نکرده است.» for a currency you did not switch on, and «نرخ این ارز الان آماده نیست؛ نرخ‌ها را فروشگاه اصلی تنظیم می‌کند
و …» for one not usable now. Their plans' Toman move with your rates as yours do, and stop with them: switching a
currency off, or its rate growing too old, stops what they priced in it too
([Plans](Plans.md#a-price-in-another-currency)). A method of theirs that asks in another currency — NOWPayments, OxaPay,
Crypto Pay, CoinPayments, Telegram Stars, or a coin straight to their own wallet, should they add it — asks at your
rate, unless it has a rate of its own, as NOWPayments may. For a coin, the address they enter is where the money goes
([Payment methods](Payment-Methods.md#straight-to-your-own-wallet)): yours reaches you, theirs reaches them. On BNB
Smart Chain their form has no field for a node of one's own. An agent's traffic stays priced in Toman, paid in Toman.

The same shop is theirs to run from their own bot's private chat: «⚙️ مدیریت» (or `/admin`) under their menu opens their
panel's sections as the bot's menus, from the Telegram account the agency is theirs by, with nothing to set up. Their
bot's admins — the customers they give the role — manage it there with the agent's access while the agency stands
([Managing the shop from the bot](Bot-Management.md#an-agent)).

## Their traffic

Every purchase and renewal their bot delivers draws its traffic from their pool, once per order. A failed delivery gives
it back, and so does a purchase, a renewal or extra traffic refunded (the refund takes what it gave back off the
service), and a service deleted with money back gives back the traffic left of the orders it counted — unless its
client stays on its panel, still using it ([Services](Services.md#money-back-with-a-delete)). A renewal a newer one
replaces before its period began gives back, in that delivery, what the customer had not used of it («بازگشت حجم
مصرف‌نشده تمدید جایگزین‌شده · سفارش #…») — counted as the pool is weighed for the new renewal, so one the pool alone
could not cover may still be offered — and, refunded later, the rest as any refund does
([Services](Services.md#renewals)). **A pool too short fails the order**: it waits for a retry («نیازمند رسیدگی» in
their shop), and the agent is told in the main bot, with «💾 خرید حجم». But a sale, a renewal or extra traffic that reached the
panel, its answer lost, is delivered and drawn once it is found there, whatever is left: the pool may go below zero by it, as
it may by [what pay-as-you-go services used](Pay-As-You-Go.md#agents-shops), and the agent's next traffic covers it.

- The GB their shop gives a service by hand («افزایش زمان و حجم») come out of the pool too.
- So does the extra traffic their customers buy («حجم اضافه»), which is never offered beyond what the pool holds. Extra
  days and devices cost it nothing.
- So do the traffic and the free services their own [gifts with a purchase](Purchase-Gifts.md#agents-shops) give: gift
  traffic with the order it comes with, a free service as it is made. A customer is shown a gift only while the pool
  covers it.
- So does what their customers' «پرداخت به ازای مصرف» services use, as it is used: nothing at the sale, then at each
  charge and at least once every gigabyte. While the pool is used up those services are off, whatever their customers'
  wallets hold, and come back once traffic is bought ([Pay as you go](Pay-As-You-Go.md#agents-shops)).
- So in their shop a plan needs traffic (unlimited plans are not sold there), and a plan their pool cannot cover is not
  offered. An order made by hand («افزودن سفارش») is refused up front, in the words a failed delivery gets.
- Their dashboard says when their traffic sells nothing — weighed against the plans customers can buy, not one only
  renewed ([Plans](Plans.md#where-it-is-sold)).
- Their traffic's history — «گردش حجم» on their account page, and in yours the «حجم» dialog of their row in
  «نماینده‌ها» — says who made each change by hand: they (by their bot's @handle), you («پشتیبانی» to them), or an admin
  of their website, by name.

**Free tests** their bot gives draw their traffic too, as each is made — a «فروش» line «اکانت تست · سرویس …» in their
traffic's history, written with the test itself, so a test that falls through draws nothing —, and a server whose test
their pool cannot cover is not offered for one. The terms are each server's, yours; the switch, the quota and the
clean-up are theirs ([Test accounts](Test-Accounts.md#agents-shops)).

Your own gifts — a server's, the mass gift — draw nothing from it.

## The terms of selling: an end and a monthly minimum

Each agent may have:

- **an end** — «پایان نمایندگی»: a Jalali day and a time (any hour and minute, picked on a clock) on the shop's clock;
  none: never. A day typed for an agent who had no end ends at 23:00 of it unless you pick another time. It may fall on 17 January 2038 («۲۸ دی ۱۴۱۶») at most,
  the last day the shop can keep;
- **a monthly minimum** — «کف خرید ماهانه (تومان)»: the Toman of traffic they buy in the main bot each Jalali month —
  traffic orders delivered, a refunded one not counted; 0: none, as in the program's setting.

Past either, **their bot's selling is suspended — never the bot**. From that moment their shop sells nothing new:

- no purchase, renewal (automatic renewal waits too), extra traffic, time or devices, or top-up;
- no free test, and no service given by the wheel, a gift code or a referral reward;
- of the gifts its orders still owe ([Gifts with a purchase](Purchase-Gifts.md#agents-shops)), only wallet credit: the
  rest waits until selling is open again;
- the agent and their staff extend no service by hand («افزایش زمان و حجم»: «فروش این فروشگاه متوقف است؛ دلیلش در
  «حساب نمایندگی» آمده است.») — you still may, with their shop open in your panel;
- nobody makes an order for a customer by hand («افزودن سفارش»), you neither: lift the suspension first («فروش این
  نماینده متوقف است و سفارشی در فروشگاهش ثبت نمی‌شود؛ اول از صفحه «نمایندگان» فروشش را باز کنید.»).

Its customers are told politely, in the bot and on the website («فروش این فروشگاه فعلا متوقف است…»): the website's API
answers an order with a `503`, and a renewal's preview or a discount code's check with a `422` on `status`
([buying](Store-API-Buying.md#the-flow)). Everything else goes on: the bot answers, their panel works, their customers'
services keep running, syncing and being reminded, a receipt for an order made before is still reviewed, and what was
paid is delivered. **They still buy traffic** in the main bot — that is how a minimum is met.

- **The end** — warned of once, «هشدار پیش از توقف» days ahead, in the main bot, with «🔄 درخواست تمدید نمایندگی»
  ([below](#renewing-an-agency)). The moment it passes their shop stops selling; within the hour they hear it, and so
  does your report group («نمایندگی»). A later end (or none) given on their row, or by a renewal, lifts it at once — unless the month before ended below their minimum and this month has not reached it yet: then
  their selling stays suspended, now for the minimum (below), and they and your group are told so.
- **The minimum** — judged once a Jalali month on the shop's clock is over; the month in which you set or changed it is
  not judged. They are warned once when the month nears its end short of it, with «💾 خرید حجم». A month that ended below
  it suspends their selling — and **as soon as the month they are in reaches the minimum**, it sells again by itself:
  the moment the traffic purchase that reaches it is delivered, or support's retry delivers it. Setting the minimum to
  0 lifts it too.
- **By hand** — «توقف فروش» on their row, with an optional note they read; only «ادامه فروش» lifts it. It stands over an
  end or a minimum, which «ادامه فروش» also lifts — but an end that has passed, which you extend instead.

The agent hears every suspension and every lifting in the main bot, with the reason; your group hears them under
«نمایندگی».

## Renewing an agency

An agent whose agency has an end — passed or not — asks for it to be moved on with **«🔄 درخواست تمدید نمایندگی»**:
in the main bot's «🤝 نمایندگی», under the warning before the end and under the message that their bot stopped selling
for it, and on «حساب نمایندگی» in their panel and in their own bot's «⚙️ مدیریت». One request waits at a time; while
it does, their account says so in place of the button. An agency with no end has nothing to renew, and the program's
switch has no say: it closes the door to new agents, not to the ones there are.

The request arrives where a request to become an agent does, marked as a renewal:

- **«درخواست‌ها»** — with the agent's end now. «تایید» offers the program's «مدت نمایندگی» counted on from their end
  while it lies ahead, from now once it passed (to the hour, as an approval's end), or an end of your own — never
  earlier than their end while it lies ahead —, or none at all; «رد» asks an optional note they read.
  «نوع» narrows the list to «درخواست نمایندگی» or «تمدید نمایندگی», each row's badge; a renewal's shows «پایان فعلی:
  …» (its day and the time left, or «(گذشته است)») until approved, «تمدید تا …» («تمدید: بدون پایان») after. «تایید» opens «تمدید نمایندگی …» —
  «پایان فعلی», «زمان درخواست» —: «پایان تازه نمایندگی» starts on the program's end, or blank with no term in the
  program, and nothing is approved until a day is written or «بدون پایان» ticked, which alone gives none; «تایید تمدید»
  approves («تایید بدون پایان» with the box ticked). «رد درخواست تمدید نمایندگی» says their end stays as it is, its note «توضیح برای نماینده
  (اختیاری)». The bot's «⚙️ مدیریت» decides them too, in its own words
  ([Managing the shop from the bot](Bot-Management.md#servers-and-agents)).
- **The report group, «نمایندگی»** — «✅ تایید» gives the program's term at once. With no term in the program
  («مدت نمایندگی» 0), or no end left to move on (you took it away meanwhile), it says so in a popup and keeps the
  buttons: give the end in the panel, or reject it. «❌ رد» rejects without a note.

The agent is told — the new end, or that it has none —, and a bot whose selling stopped for its end sells again,
which they hear right after; one you suspended by hand stays suspended. Only the end moves: their level, credit and
monthly minimum are as they were. **Ending the agency** («لغو نمایندگی») closes a renewal still waiting.

## Servers and plans kept from an agent's shop

«سرورها و پلن‌های پنهان» on an agent's row ticks:

- **Servers** — their plans are not sold on them (a plan on no other server is not offered at all), their free tests are
  not given there, they move or make no service there by hand, and the servers are none of their plan form's, their
  discount codes' or their website's locations. What they already have there keeps working: those services are renewed
  and take extras, and an order paid before is delivered there, since nothing new is sold. Your own moves still carry
  their services onto it: a server's [«انتقال سرویس‌ها»](Servers.md#moving-its-services), and one service's «انتقال»
  from their shop opened in your panel.
- **Their plans** — not sold, made by hand nor given as a prize, whatever their own switch says, nor picked for a new
  gift code, wheel slice, draw or reward; one picked before stays picked and is given to nobody (a purchase gift and
  a wheel slice say so on their pages). The agent sees them
  marked «پنهان‌شده توسط پشتیبانی» on their plans page («پشتیبانی فروشگاه اصلی این پلن را پنهان کرده است؛ …») and cannot
  show them again; a copy of one stays hidden. Services sold on one renew.

Your own shop and other agents' are untouched. Agents read your part in all this as «پشتیبانی فروشگاه اصلی», never as
the shop's owner.

## The agents list

«نماینده‌ها»: each agent with their bot («@bot» or «بدون توکن»; «فعال», «وصل نشده», «مشکل دارد» or «غیرفعال», the
traffic left, how many servers and plans you keep from it, and «فروش متوقف», «پایان: …» or «کف ماهانه نرسیده» when
their selling is suspended or near it — press it for why), their level and price, their wallet («… تومان بدهی» in red,
and their credit) and what their bot sold. Search by name, username, email or Telegram id, or `#12` for customer number 12
(as «مدیریت نماینده» on their customer page does); filter by level; sort by traffic, balance or sales. The name leads to their
customer page while the main shop is open. The row's menu:

- **«سطح، اعتبار و شرایط فروش»** — another level or credit, end or monthly minimum (this month's purchases shown above
  them); the agent is told (the toast says whether it reached them) — saved unchanged, nothing is sent. This form and
  «سرورها و پلن‌های پنهان» are [never saved over a change someone else made](Panels.md#live-and-safe-to-leave) while they were
  open, a renewal you approved among them.
- **«حجم»** — set their traffic right: «افزایش» or «کاهش» in GB, with an optional note they read in their traffic's
  history; never below zero. **The agent is not told.** Pressing «افزایش حجم» or «کاهش حجم» again after the panel got
  no answer never adjusts twice.
- **«سرورها و پلن‌های پنهان»** — [above](#servers-and-plans-kept-from-an-agents-shop).
- **«توقف فروش»** / **«ادامه فروش»** — their selling suspended by hand, with a note they read, or let go
  ([above](#the-terms-of-selling-an-end-and-a-monthly-minimum)).
- **«باز کردن فروشگاه»** — opens their shop in your panel (`/admin/s/<bot id>/`; Ctrl-click for a tab of its own): their
  plans, orders, customers and settings, as they see them — and your decisions there read «پشتیبانی» to them. Its
  dashboard's «نیازمند توجه» says their selling stopped, or its end or a short month near, in this list's words, with
  a link back to «نمایندگان».
- **«لغو نمایندگی»** — asks first, with an optional note. Their level and credit go (a debt stays owed), their bot stops,
  their panel signs out and their website's API closes; their shop and traffic are kept. They are told.

**Giving an agency back**: switch the program on; the customer asks again («🤝 نمایندگی»), and an approval brings their
shop and bot back as they were.

**An agent who is also an admin of the main bot** has these screens in its «⚙️ مدیریت», but not for their own agency:
its level, credit and terms, traffic, hidden servers and plans, suspension and end are another admin's, or yours
(«نمایندگی خودتان را نمی‌توانید تغییر دهید؛ این کار با مدیر دیگری است.») — as their own agency request is
([Managing the shop from the bot](Bot-Management.md#what-an-admin-may-not-do)).

## What an agent's shop has not

No «نمایندگی» of its own — no menu button, texts or report topic —, no «نماینده‌ها» broadcast audience, no servers (they
sell on yours; their «خطاها» topic hears of their own failed deliveries, not of servers), and none of the installation's
settings (their «تنظیمات پنل» has the look and their shop's backups alone). Nor your tutorials: their shop has its own,
from the defaults as it opens, its files 300 MB in all — and yours reach it only as a copy: «کپی از فروشگاه اصلی» on
«ربات › آموزش‌ها» of their panel, or of their shop opened in yours, and «📥 کپی از فروشگاه اصلی» on «📚 آموزش‌ها» in
their bot, or while you work their shop from the main bot — theirs to use as much as yours
([Tutorials](Tutorials.md#agents-shops)).

## Watch out for

- **An agency ended leaves its customers' services running** on your servers: move or delete them from that shop, if
  they must go.
- **An agent's sales draw their traffic at delivery**: approving their customers' receipts is theirs, but a delivery
  their pool cannot cover waits for them to buy more.
- **A suspended agent's services still end**: their customers cannot renew in the bot or on the website, and automatic
  renewal waits — a service that reaches its end meanwhile ends; its customer is reminded of the end as any service is
  («تمدید خودکار» on or not). Opening their shop in your panel, you may still extend one by hand.
- **Ending an agency is not suspending it**: «لغو نمایندگی» stops the bot, the panel and the website; «توقف فروش» stops
  only what is sold.
- **A currency switched off stops agents' plans too**: before switching one off in «نرخ ارز», know that what agents
  priced in it stops selling in their shops as well ([Exchange rates](Exchange-Rates.md#agents-shops)).

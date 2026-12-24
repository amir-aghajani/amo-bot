[فارسی](fa/Discounts.md)

# Discounts

Four ways a shop takes something off what its customers pay: discount codes («کدهای تخفیف») a customer types at the
checkout, timed sales («فروش ویژه») on the shop's plans, a customer's own discount («تخفیف اختصاصی») support gives them for
good, and the discount of their loyalty tier ([loyalty tiers](Loyalty-Cashback-And-Draws.md#loyalty-tiers)). Codes and
sales are under «تخفیف و جوایز» in either panel; every shop runs its own — the owner's, and each agent's in their bot.

## How they stack

What a purchase, a renewal, extra traffic, extra time or extra devices cost a customer is worked out the same way in the
bot, on the website and for an automatic renewal:

1. **The price** — the plan's price for this customer: its first-purchase price while they have bought nothing, its
   agent price for an agent or a colleague of a «همکار» group, the lowest of those that are theirs ([plans](Plans.md));
   for extra traffic, time and devices, the amount's own price.
2. **The automatic discount** — of a sale running on that plan, the customer's own discount and their loyalty tier's
   discount, only the largest is taken. They are never added together.
3. **The code** — a code the customer typed applies to what step 2 left.

Amounts are whole Toman, rounded down; nothing ever costs less than zero. An order that comes to zero is free: the
customer takes it with one button («🎁 دریافت رایگان»), with nothing to pay.

- A wallet top-up and an agent's traffic never take a discount, of any kind.
- A «پرداخت به ازای مصرف» plan's discount comes off its creation fee, once: its price per GB is the same for everybody,
  whatever sale, tier or code there is ([Pay as you go](Pay-As-You-Go.md#a-usage-plan)).
- An automatic renewal («تمدید خودکار») and the renewal's price shown before paying take the automatic discount. A code
  is only ever typed by the customer, at a checkout.
- A service the customer builds («سرویس دلخواه» — [Custom services](Custom-Services.md)) has no plan: it has no
  first-purchase or agent price, only a sale for every plan reaches it, and a code held to some plans or categories
  never holds for it.
- **Gifts** — «هدیه همراه خرید» takes nothing off a price: its gifts come beside whatever discount the order has, except
  that an order brought down to zero gets no wallet credit, free service or code
  ([Gifts with a purchase](Purchase-Gifts.md#the-rules)).

### Agents and colleagues

By default an agent, or a customer of a «همکار» group, has the customers' perks on top of the agent price: a sale or
their loyalty tier comes off it, a code applies, their first purchase may be cheaper still, and they earn cashback, spin
the wheel and enter the nightly draw. **«همکارها فقط با قیمت همکاری بخرند»**, on «کدهای تخفیف» › «تنظیمات» (card
«همکارها و نماینده‌ها» — «همکارها» in an agent's shop, which has no agents —, each shop its own), switched on, takes
every customer perk from whoever pays agent prices, whatever they buy:

- no sale, no loyalty tier (they stand on none), no first-purchase price;
- a code is refused («کد تخفیف برای حساب همکارها فعال نیست.»);
- no [gifts with a purchase](Purchase-Gifts.md), no cashback, no lucky wheel and no place in the nightly draw.

A plan's agent price is what they pay for it; where no agent price applies — a plan without one, extra traffic, time or
devices, a service they build — they pay the regular price, with nothing off. The bot and the mini app show them none of
it: no tier on the wallet screen, no wheel button, no sale banner, no «🏷 کد تخفیف دارم». A customer's own discount, which
you gave that one person, stays. Everyone else buys as before.

## Discount codes

### The list

«کدهای تخفیف» › «کدها» lists the shop's codes, the newest first. Each row has what the code takes off, what it is for,
its window, how many times it was used, and its state:

- «فعال»;
- «شروع‌نشده» — its window has not begun;
- «تمام‌شده» — its window is over;
- «ظرفیت پر» — its uses are all taken;
- «غیرفعال» — switched off.

The switch on each row turns a code on or off at once. The search finds a code by its text or its note.

**Codes given as gifts** — those the shop made for a customer with their order (`GIFT-…`,
[Gifts with a purchase](Purchase-Gifts.md#discount-codes-as-gifts)) — are not among your own: «منبع» above the list, on
«هدیه همراه خرید» in place of «خود فروشگاه», shows them, each with the order it came with and whose it is («فقط برای …»,
or «برای یک دوست، از طرف …»).

A code that was used in an order is never deleted — the order keeps what it was charged and why; switch it off instead.
Nor is one whose only orders were refunded: it counts no use, but those orders' history names it. For such a code, «حذف»
in its row's menu asks nothing: it says at once that the code is kept, and offers only «بستن» — «این کد ۳ بار در
سفارش‌ها استفاده شده و برای سابقه می‌ماند؛ به جای حذف، آن را غیرفعال کنید.», or «این کد فقط در سفارش‌هایی آمده که
بازپرداخت شده‌اند؛ …». One nobody ordered with — or only with orders cancelled unpaid — is deleted from the same menu,
after a question.

### A code's fields

«ساخت کد تخفیف»:

- «کد» — what the customer types: 3 to 32 letters, digits, dashes or underscores, one code a shop. Case does not matter,
  and Persian digits are read as digits. «ساخت کد تصادفی» fills in one.
- «نوع تخفیف»:
  - «درصدی» — «درصد تخفیف» (1 to 100) of the amount, held to «سقف تخفیف (تومان)» when one is given;
  - «مبلغ ثابت» — «مبلغ تخفیف (تومان)» off the amount, never more than the amount itself;
  - «رایگان» — the whole amount: the order is free.
- «برای چه سفارش‌هایی» — every kind of order, or the ones ticked: «خرید», «تمدید», «حجم اضافه», «زمان اضافه»,
  «کاربر اضافه».
- «شروع» and «پایان» — a Jalali day («1405/07/20») and a time each, any hour and minute picked on a clock, in the shop's
  time zone (`APP_TIMEZONE`); empty, from now and without end. The form says the day back in words as you type it.
  - A day typed for «پایان» ends at 23:00 of it, unless you pick another time.
  - A code that should end at a given time of a given day — an "hourly" code — is one whose «پایان» says so: from that
    moment it is refused.
  - Neither may fall after 17 January 2038 («۲۸ دی ۱۴۱۶»), the last day the shop can keep: a later one is refused («…
    نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد؛ …»). Leave «پایان» empty for no end.
  - A new «پایان» already past is refused («زمان پایان گذشته است؛ …»); a code that ended keeps the one it has when you
    change something else of it. A sale's and a gift offer's are the same.
- «سقف کل استفاده» — how many orders may be made with it in all; empty, without limit.
- «سقف استفاده هر مشتری» — how many by one customer; 1 makes it once a customer.
- «محدودیت‌های بیشتر», folded:
  - «پلن‌ها» — every plan, or the categories and plans ticked, which add up:
    - A category stands for every plan filed under it when the order is made — one moved there later, and one in a
      category switched off, too. A plan ticked counts whatever its category.
    - A renewal's plan is the one it renews on — its service's, or another picked
      ([Services](Services.md#renewing-on-another-plan)) —; an extra's is its service's.
    - Nothing ticked is refused, in the panel and in the bot: «همه پلن‌ها» is the way to every plan.
    - Deleting a category takes its plans out of the code (they are left in no category). A code whose categories and
      plans are all gone holds for no plan, until you tick another or «همه پلن‌ها».
  - «سرورها» — every server, or the ones ticked. A purchase's server is the one the customer picks; a renewal's and an
    extra's is their service's.
  - «حداقل مبلغ سفارش (تومان)» — the least an order must come to, after the automatic discount, for the code to hold.
  - «فقط برای خرید اول» — only a customer who has never bought a service from the shop, by the rule of the
    [first-purchase price](Plans.md#first-purchase-price): a purchase refunded since is none. It is asked again as the
    order is delivered: one paid after another purchase of theirs is not delivered, its money goes to their wallet, and the
    customer is told it was no longer their first purchase.
  - «یادداشت» — for the shop alone (a campaign's name); the customer never sees it.
- «فعال» — a code switched off is refused to everyone.

### When a code holds

At a checkout a code holds when:

- it is the shop's, switched on, and inside its window;
- it is for that kind of order, that plan (ticked itself, or filed under a category ticked) and that server;
- the customer has bought nothing, when it asks that;
- it is not a gift bound to somebody else: another customer's own code reads «این کد تخفیف پیدا نشد.», and one a customer
  got for a friend is refused to that customer («این کد را برای دوستتان گرفته‌اید؛ خودتان نمی‌توانید از آن استفاده کنید.»);
- the order comes to at least its least;
- it has uses left — in all, and for that customer.

Otherwise the customer is told why, in their own words — «این کد تخفیف برای این پلن نیست.», «مهلت استفاده از این کد
تخفیف تمام شده است.», «ظرفیت استفاده از این کد تخفیف تمام شده است.» and so on —, and nothing is ordered. A code is
checked as it is typed and again as the customer pays.

A customer may get 20 codes wrong in an hour, in the bot and on the website together; after that every code is refused
until the hour is over — guessing codes leads nowhere.

### Uses, and giving them back

A use is an order made with the code that is neither cancelled nor refunded — paid or still to be paid. So a code with
one use left is taken by the first customer who orders with it: of two paying at the same moment, the other is told it
is used up, and nothing is ordered for them.

An order nobody pays gives its use back: cancelled by support, or dropped as unpaid. So does a refunded one
([refunds](Orders-And-Payments.md#refunds)): the customer may use the code again. An order made with a code is dropped
sooner than any other unpaid order — after the hold set on «کدهای تخفیف» › «تنظیمات»:

- «مهلت (دقیقه)» — 0 to 1440, 60 by default. An unpaid order made with a code that nothing happened to for that long is
  cancelled with the note «مهلت استفاده از کد تخفیف تمام شد», and the code's use is free for someone else. 0 — such an
  order waits as long as any unpaid one (48 hours by default).
- An order whose money may still come is never dropped meanwhile: its receipt in review, its card payment sent to
  support's private chat, its money in at an online gateway and not settled yet (a part paid, confirmations awaited), or
  its online page open or still asked about ([Payment methods](Payment-Methods.md#every-online-gateway)).
- The same hold goes for an unpaid order that has a place in an offer of gifts with «حداکثر چند سفارش»: it is cancelled
  with «مهلت پرداخت سفارشی که هدیه محدود داشت تمام شد» ([Gifts with a purchase](Purchase-Gifts.md#caps)).

The check runs every ten minutes by default, so an order may wait up to ten minutes past its hold. How often it runs, and
how long any unpaid order waits, are set in [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule).

A customer coming back to the same checkout — the same plan, server and price with the same code — gets their own order
back, not a second one, and is not counted twice against the code. A customer whose last use of a code is held by
another unpaid order of theirs — another plan, another server — is told so, with its number: «این کد تخفیف روی سفارش
پرداخت‌نشده دیگری از شما ثبت است (سفارش #N)؛ آن سفارش را پرداخت کنید، یا صبر کنید تا مهلت پرداختش تمام شود و کد آزاد
شود.»

## Timed sales

«فروش ویژه» lists the shop's sales, each with its percent, what it is for, its window and its state («فعال», «شروع‌نشده»,
«تمام‌شده», «غیرفعال»), and its switch. «ساخت فروش ویژه»:

- «نام» — what the customer sees beside the price, 64 characters at most: «فروش ویژه نوروز».
- «درصد تخفیف» — 1 to 100.
- «برای چه سفارش‌هایی» — every kind of order, or the ones ticked (a purchase, a renewal, extra traffic, extra time,
  extra devices).
- «پلن‌ها», «شروع» and «پایان» — as a code's.
- «فعال».

While a sale runs, the bot's plan list shows its plans at their new price, and a plan's details say the sale and the
price without it; the website's catalogue says it as each plan's `offer_price` and `discount`. Two sales on one plan never
add up: the larger one is taken. A sale is deleted whenever the shop likes; orders made during it keep what they were
charged.

## A customer's own discount

On a customer's page, the card «تخفیف اختصاصی» sets their own percent (0 to 100; 0 takes it away) off everything they buy
for good — a colleague, a reseller, a friend of the shop. Set it with «تعیین» or «تغییر»; who set it is logged. It is one of
the automatic discounts: a sale or their loyalty tier's discount that is larger takes its place, never adds to it. The
same card is on a customer's page in the bot's management; a bot admin never sets their own there — «قیمت‌های خودتان را
نمی‌توانید عوض کنید؛ تخفیف اختصاصی و گروه «همکار» خودتان با مدیر دیگری است.» —: another admin, or you, does
([Managing the shop from the bot](Bot-Management.md#what-an-admin-may-not-do)). From the report group's card it is never
set on the admin's own account, an agent's, another admin's, a Telegram account linked as the owner or the agent's own
account in their bot.

Two accounts of one customer merged keep the larger of their two percents.

## In the bot

- **Plans** — a plan's button shows the customer's price after the automatic discount, and its details say which
  discount it is (a sale's, their own, their tier's) and the price without it. The words are bot texts the admin may
  reword or empty («فروش ویژه پلن», «تخفیف اختصاصی مشتری», «تخفیف سطح وفاداری»).
- **The checkout** — the amount after every discount, a line for each discount taken («🏷 فروش ویژه نوروز ۲۰٪: ۲۴٬۰۰۰ تومان
  تخفیف») and the amount before them. While the shop has a code switched on that has not ended, the checkout carries
  «🏷 کد تخفیف دارم»: the bot asks for the code, and the next message is it. A code that holds puts the checkout back with
  its line; one that does not says why and waits for another, «بازگشت» leading back to the checkout. With a code on,
  the button is «❌ حذف کد تخفیف». A customer who was [given a code](Purchase-Gifts.md#discount-codes-as-gifts) sees
  «🏷 کد تخفیف دارم» while it is good, and finds it there as a button: no need to type it.
- **Paying** — the code is checked again as a way to pay is picked. One that stopped holding meanwhile (its last use
  went to someone else, its window ended) is said so and nothing is ordered; the checkout comes back without it.

Every word is a bot text — the plan's parts in «خرید اشتراک», the checkout's in «پرداخت و رسید»
([bot texts](Bot-Texts-Reference.md)).

## On the website

The shop's website sends the code a customer typed as `discount_code` with their order, and may quote it first with
`POST /discount-codes/check`; the catalogue says each plan's price after the automatic discount (`offer_price`) and which
discount it is (`discount`). See [discount codes](Store-API-Buying.md#discount-codes) and
[discounts](Store-API-Shop.md#discounts) in the Store API's guide.

## What the shop sees of it

- **Orders** — an order's amount says what was taken off and the code under it; its dialog lists each discount. The
  payments' dialog says the same of the order paid.
- **The report group** — a purchase's, a renewal's and an extra's report carry a line «🏷 تخفیف: …» naming each
  discount taken.
- **Codes** — each code's uses on its row.

## An agent's shop

An agent's codes and sales are their shop's alone, made in their panel: they apply to their bot's customers and their
website's. What an agent's customer buys still draws its plan's traffic from the agent's pool whatever it cost the
customer — a free order too.

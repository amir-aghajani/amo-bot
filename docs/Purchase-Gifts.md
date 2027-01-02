[فارسی](fa/Purchase-Gifts.md)

# Gifts with a purchase

«هدیه همراه خرید» gives a customer something extra with a plan they buy or renew: more days, more traffic, one more
device, wallet credit, a free service or a discount code. You write an **offer** — what it gives, with which plans and
when —, and from then on it comes by itself with every order it fits. The customer reads it before paying and gets
exactly what they read; the price does not change. Every shop has its own offers, an agent's too. Until you make one,
nothing changes for anybody.

## Setting it up

**In the panel**: «تخفیف و جوایز › هدیه همراه خرید», in both panels.

1. **Start from a ready one, or from nothing.** An empty list offers four ready offers — [below](#ready-recipes) —;
   pressing one opens the form filled in, and nothing is kept until you save. «ساخت هدیه» opens it empty.
2. **Fill in the form**: its name, its gifts, the plans, and when it is given. The box at the end, «مشتری کنار پلن
   می‌خواند», shows the line customers will read.
3. **Save.** With «فعال» on it is given from that moment, or from its «شروع». The switch on each row of the list turns it
   off and on again at once. If the answer does not come, press save again in the same form: the offer is made once.

**In the bot**: «⚙️ مدیریت › 🎉 تخفیف و جوایز › 🎁 هدیه همراه خرید». «➕ ساخت هدیه» asks the same things one by one, and an
empty list has the same ready offers as «✨» buttons. An offer's screen has a button for each of its gifts, to change it,
move it up or down or remove it, and «➕ افزودن هدیه»; a change there holds at once.

**From a plan**: the plan's form has «هدیه‌های این پلن», every offer that reaches it, with «هدیه تازه برای این پلن», which
starts an offer of that plan alone. The plan's screen in the bot has the same. It shows on a saved plan of the kind
«زمانی».

### The offer's form

| Field | What it is |
|---|---|
| «نام» | 64 characters at most. **Customers read it** beside the gift, so name it for them: «هدیه نوروز» |
| «چه می‌دهد» | The gifts, 10 at most, and how they are given ([below](#all-one-of-them-or-a-lucky-box)) |
| «پلن‌ها» | «همه پلن‌ها», or the categories and plans ticked. They add up; a category is every plan filed under it, one added later too |
| «چه وقت» | «با خرید سرویس», «با تمدید سرویس» or both, each with a condition of its own ([below](#when-it-is-given)) |
| «شروع» and «پایان» | The campaign's window, on the shop's clock; empty is from now on, and with no end. A day picked for «پایان» ends at 23:00 unless you pick another hour; a new end already past is refused |
| «سقف استفاده» | Folded: «حداکثر چند سفارش» in all, and «حداکثر چند بار برای هر مشتری»; empty is no cap ([below](#caps)) |
| «فعال» | An offer switched off comes with no new order |

### What a gift can be

| «چه چیزی» | What you write | Not given |
|---|---|---|
| «زمان اضافه» | «تعداد روز», 1 to 365 | With a plan that has no end |
| «حجم اضافه» | «گیگابایت» (0.01 to 10,000), or «درصد حجم پلن» (1 to 500) | With an unlimited plan |
| «کاربر اضافه» | «تعداد کاربر», 1 to 100 | With a plan of no device limit, and on a server whose panel does not hold a service to its devices |
| «شارژ کیف پول» | «مبلغ ثابت» (from 1,000 Toman), or «درصد پرداختی» (1 to 100) with a «سقف مبلغ (تومان)» if you like | With an order nothing is paid for. It is never more than what was paid |
| «سرویس رایگان» | «پلن سرویس هدیه»: any plan of the shop, one switched off too ([below](#free-services)) | With an order nothing is paid for, and while no server can deliver that plan |
| «کد تخفیف» | «درصدی» with a «سقف مبلغ (تومان)» if you like, or «مبلغ ثابت»; its days; and whom it is for ([below](#discount-codes-as-gifts)) | With an order nothing is paid for |

A percent of the traffic is of the plan's own traffic, a percent of the payment of what is left to pay after every
discount, rounded down to whole Toman. Days, traffic and devices are not given either on a server that
[sells packages](Servers.md#a-server-that-sells-packages): what it sells is fixed by its panel.

What cannot be given with an order is not shown on it, so a customer is never promised something they will not get.

### All, one of them, or a lucky box

- **«همه هدیه‌ها»** — every order gets all of the offer's gifts together.
- **«یکی به انتخاب مشتری»** — the customer picks one before paying. If they pick none they get the first, marked
  «پیش‌فرض» in your form, and so does «تمدید خودکار», where nobody is there to pick; put the one you prefer first.
- **«جعبه شانس»** — one is drawn as the order is delivered, and the customer is told there. There is no blank: everyone
  gets one of them. «وزن در قرعه», 1 to 1,000, sets the chances, and the form shows each as a percent: weights 5, 4 and 1
  are 50%, 40% and 10%.

The last two need two gifts or more. When only one of them can be given with some order, that order simply gets it; and a
box draws among what can be given then, by the same weights — a free service whose server is
[stopped](Servers.md#stopping-its-services) among it: it is given once the server runs again.

### When it is given

- **«با خرید سرویس»** — a new service. **«فقط خرید اول مشتری»** under it keeps the offer for a customer who has bought
  nothing in the shop yet ([below](#a-first-purchase)).
- **«با تمدید سرویس»** — a renewal, the customer's own or «تمدید خودکار»'s. **«فقط تمدید زودهنگام»** under it keeps the
  offer for those who renew with at least so many days left ([below](#an-early-renewal)).

The two conditions do not go together on one offer: a renewal is never a first purchase. Make two offers.

### Ready recipes

The first four are the ready offers of an empty list; the rest take a minute.

| What you want | How |
|---|---|
| **10% more traffic on everything** | Ready: «۱۰٪ حجم بیشتر روی همه پلن‌ها», with every purchase and renewal |
| **A welcome gift** | Ready: «هدیه خرید اول», 3 days and 5 GB with a customer's first purchase |
| **A reason to renew early** | Ready: «تمدید زودهنگام», 3 days for whoever renews with 3 days or more left |
| **A box** | Ready: «جعبه شانس», 3 days (50%), 5 GB (40%) or 20,000 Toman of wallet credit (10%) with every purchase |
| **A 3-month plan with 10 days more** | Name «۱۰ روز هدیه»; «همه هدیه‌ها»; «زمان اضافه», 10; «پلن‌ها»: the 3-month plans ticked, or their category; «با خرید سرویس», and «با تمدید سرویس» if renewals should have it too |
| **Wallet credit on a first purchase** | «شارژ کیف پول», «مبلغ ثابت», 20,000; «با خرید سرویس» › «فقط خرید اول مشتری» |
| **Customers who bring friends** | «کد تخفیف», «درصدی», 20, «کد برای چه کسی»: «یک دوست»; every buyer gets a code to hand on |
| **A weekend campaign** | Any gift, with «شروع» and «پایان», and «حداکثر چند سفارش» if it should stop after, say, 100 orders |
| **A small second service with a big plan** | Make a small plan, switch it off so that nobody can buy it, and give it as «سرویس رایگان» with the big one |

## What the customer sees

**In the bot**, while buying:

- 🎁 at the end of the button of each plan that brings them a gift.
- Under the plan's details, «🎁 هدیه همراه این خرید:» with a line for each offer: its name and what it gives, «یکی به
  انتخاب شما» or «یکی از این‌ها به قید قرعه» where it is so, whether it is for a first purchase, and until when. Gifts
  that only some of the plan's servers can take are said apart: «🎁 هدیه فقط روی بعضی سرورها:».
- On the checkout, «🎁 هدیه این سفارش:», with a button for each gift where they may pick, the picked one marked ✅.
- Under the message that delivers the service, what they got: on this same service, in a message of its own (a free
  service), or a code to copy with its last day. A box says what came out of it.

**While renewing**: the same mark, checkout and lines. An offer for early renewals is said ahead, on the service's own
screen and in the reminder of its end: «⏰ اگر تا … تمدید کنید، این هدیه را هم می‌گیرید:».

**In the [mini app](Mini-App.md)**: «هدیه همراه خرید» on the plan's card, the gifts on its page and on the checkout, where
one is picked, «هدیه همراه تمدید» on a renewal, and each gift with what became of it on the order's page. A code for a
friend has «فرستادن برای دوست».

**On your website**: what its developer shows; the API gives all of it
([Gifts that come with a plan](Store-API-Shop.md#gifts-that-come-with-a-plan)).

The bot's words are [texts of the bot](Bot-Texts-And-Keyboards.md) you may reword; emptying «نشان هدیه روی دکمه پلن»
takes the mark off the buttons.

**If the offer changes while a customer is on the checkout** — its time ends, it fills up, you edit it —, nothing is
ordered and nothing is paid: they read «هدیه این سفارش تغییر کرد؛ پیش‌فاکتور تازه را ببینید و دوباره روش پرداخت را
بزنید.» and see the new checkout.

## When each gift arrives

| Gift | When |
|---|---|
| Days, traffic, devices | With the service itself, in the same moment. On a renewal, devices may start with the next period, as the renewal does; the message gives the date |
| Wallet credit | Right after the delivery, as «هدیه سفارش #…» in the wallet's history |
| Discount code | Right after the delivery, in the same message |
| Free service | Right after the delivery, with a delivery message of its own |

**What is not given at once is not lost.** A free service may find no server to be made on at that moment. The customer
reads «به‌زودی داده می‌شود», and the shop tries again by itself, a little later each time (the task «دادن هدیه‌های
جامانده» of [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule)); when it is given the customer is told.
After three days it stops, the gift reads «داده نشد», and the report group is told so that you can
[give it yourself](#giving-a-gift-again). A free service whose server's services are
[stopped](Servers.md#stopping-its-services) is not given up on meanwhile: it waits for as long as that lasts, and is given
once the server runs again. A free service its panel refuses while making it is an order that failed, as any other: it waits
under «نیازمند رسیدگی» of «سفارش‌ها» for your «تلاش دوباره برای تحویل».

**A gift never stops an order.** Whatever becomes of the gift, the service that was paid for is delivered.

## The rules

- **Offers add up.** An order that fits three offers gets the gifts of all three. To have one instead of another, give
  them different plans, or switch one off.
- **They come beside discounts.** A sale, a code or a loyalty tier takes off the price as ever, and the gift comes too.
- **Only with a plan.** «سرویس دلخواه», extra traffic, time and devices, a wallet top-up, an agent's traffic and a
  «پرداخت به ازای مصرف» plan bring none. Nor does an order that is itself a gift.
- **An order brought down to zero** — a 100% code, a free first purchase — still gets days, traffic and devices, but no
  wallet credit, free service or code: those are for orders something was paid for.
- **Wallet credit is never more than the payment.** All the wallet gifts of an order, with its
  [cashback](Loyalty-Cashback-And-Draws.md#cashback), come to at most what was paid.
- **Colleagues and agents** get gifts as any customer does, unless «همکارها فقط با قیمت همکاری بخرند» is on in the
  discount settings: then those who buy at the agent price get none ([Discounts](Discounts.md#agents-and-colleagues)).
- **Changing or deleting an offer changes no order made before.** Each order keeps the gifts it was shown, paid or not.
  A customer who opens the checkout again before paying gets what it shows then.

### A first purchase

It is judged as the [first-purchase price](Plans.md#first-purchase-price) is: a customer who bought nothing before, a
refunded purchase not counting. It is asked again at the delivery. If a customer makes two orders and pays both, the first
one paid gets the gift; the other is delivered without it, and its message says «این هدیه برای خرید اول بود.».

### An early renewal

The gift is for a service that is running and has at least that many whole days left. A renewal that replaces one already
bought ahead gets none: that customer had renewed already.

Gift days, traffic and devices belong to the renewal they came with. A renewal replaced by a newer one before its period
began takes them with it ([Services](Services.md#renewals)).

**Mind your renewal window.** If renewals open only a few days before the end («آستانه مجاز تمدید» in the
[bot settings](Bot-Settings.md#renewal)), ask for fewer days than that. The form and the list warn you when no customer
could ever get it.

### Caps

- **«حداکثر چند سفارش»** — after that many orders the offer reads «ظرفیت پر» and is given no more. **«حداکثر چند بار
  برای هر مشتری»** — the same for one customer.
- An order that is cancelled or refunded gives its place back. An unpaid one holds it, so that two customers are never
  promised the last gift.
- A customer's own unpaid orders do not count against each other. If they pay two and only one gift was left for them,
  the first one paid gets it; the other is delivered without, and its message says «این هدیه با سفارش دیگر شما داده شد.».
- An unpaid order holding a place in an offer with «حداکثر چند سفارش» does not hold it for long: it is dropped after the
  time you set for discount codes, 60 minutes by default («کدهای تخفیف › تنظیمات › مهلت (دقیقه)» —
  [Discounts](Discounts.md#uses-and-giving-them-back)).

## Discount codes as gifts

The shop makes a code for that one customer as the order is delivered: `GIFT-` and six letters, good once.

| «کد برای چه کسی» | Who can use it | On what |
|---|---|---|
| «خود خریدار» | Only the one who bought | Anything they order next: a purchase, a renewal, an extra |
| «یک دوست» | Anyone who has bought nothing yet, but not the one who got it | Their first purchase |

- «اعتبار کد (روز)» counts from the day it is given, 1 to 365; the form starts at 30.
- The customer finds their codes again when they press «🏷 کد تخفیف دارم»: each is a button there. The mini app shows them
  on the checkout.
- Your own list of codes leaves them out. «منبع» above «کدهای تخفیف › کدها», on «هدیه همراه خرید», shows them, each with
  its customer.
- One that ended unused is removed eight weeks later.

Do not mix them up with [«کدهای هدیه»](Gift-Codes-And-Lucky-Wheel.md), which are vouchers you make and hand out yourself.

## Free services

- It is a service of its own, on a server that sells that plan, with its own link and its own end. The customer renews it
  as any other, at that plan's price.
- **The plan may be off.** Give a small one you switched off, and nobody can buy it. It must still be on a server that can
  sell.
- It is not a sale: the report group's sales, the dashboard's takings and a customer's purchases do not count it. Its
  order says «هدیه همراه: سفارش #…».
- A plan given in an offer — or promised to an order that still waits for it, the offer gone — cannot be deleted, nor
  become a «پرداخت به ازای مصرف» plan: the refusal names the offer, or counts the orders.

## Refunds and deletes

**A full refund takes the gifts back too**, and the question before it lists each one with what becomes of it:

| Gift | What a refund does |
|---|---|
| Days, traffic, devices | Go with the service or the renewal |
| Wallet credit | Comes off the money given back |
| Code not used | Stops working |
| Code used already | Stays used: «استفاده شده و پس گرفته نمی‌شود» |
| Free service | Is deleted, unless the customer paid for it since (a renewal, an extra) or handed it to someone else |
| Not given yet | Is not given |

**Deleting a service with part of its price back** ([Services](Services.md#money-back-with-a-delete)) leaves the free
service and the code with the customer. Wallet credit comes off the amount. Gift days and gift traffic are used last, so
they never make the refund smaller: on day 10 of a 30-day plan with 10 days more, 10 of the 30 days paid for are gone.

## An order you make yourself

An order of a plan made by support, from the wallet or paid outside the shop, brings the same gifts
([Orders support makes](Orders-And-Payments.md#orders-support-makes)). The form shows exactly what this customer would
get, lets you pick where they could, and has «هدیه‌های پلن هم داده شود», on until you switch it off. A free order brings
none. In an agent's shop gift traffic comes out of the agent's traffic here too, as the form says.

## Giving a gift again

An order's dialog lists its gifts under «هدیه», each with how it stands:

| It reads | It means |
|---|---|
| «با تحویل داده می‌شود» | Promised; the order is not delivered yet |
| «در انتظار تحویل» | The order is delivered and the shop is still trying |
| «داده شد» | The customer has it |
| «داده نشد» | They will not get it; the reason is beside it |
| «پس گرفته شد» | A refund took it back |

**«دوباره بده»** gives wallet credit, a code or a free service that is waiting or was given up on, at once, and tells the
customer. Put right first what kept it, usually a server with no room. It may take an offer one past its cap.

## The report

«هدیه همراه خرید › گزارش», for the last 7, 30 or 90 days or for all time; in the bot «📊 گزارش هدیه‌ها».

- **«سفارش‌های هدیه‌دار»** — the orders given a gift, and **«فروش این سفارش‌ها»** — what they brought, less what was
  refunded.
- **«هزینه هدیه‌ها»** — what can be counted in Toman: wallet credit, free services at their plan's price, and what the
  codes really took off. Days, traffic and devices have no price; **«حجم، زمان و کاربر هدیه»** says how much was given.
- **Each offer**, with how often each of its gifts was given, picked or drawn. For a box this shows whether the draws are
  going as you meant.
- **«هدیه‌های سفارش‌ها»** — every gift with its order and customer, searched and filtered. «نیازمند رسیدگی» are those
  given up on, waiting for your «دوباره بده».

The report group's purchase and renewal messages name the gifts too: «🎁 هدیه: …».

## Agents' shops

An agent makes offers of their own, for their own plans, from their own panel or bot. What they give, they pay for:

- **Gift traffic and free services come out of the agent's traffic** («حجم نمایندگی»), as what they sell does. A gift is
  shown to the customer only while the traffic covers it with the plan, and a refund gives it back. A free service must be
  of a plan with a set amount of traffic.
- Days, devices, wallet credit and codes take nothing from it.
- While the agent's selling is suspended, only wallet credit still due is given; the rest waits until it is open again.
- A plan you keep from the agent's shop cannot be given there either.

## Questions

**A customer does not see the gift. Why?** Look at these, in order:

1. The offer's «وضعیت» in the list: is it «فعال»?
2. The warning under the offer, if it has one: it says why no order can get it.
3. The plan's form, «هدیه‌های این پلن»: does the offer reach this plan, or is it under «به این پلن داده نمی‌شود»?
4. The customer: have they bought before (for «فقط خرید اول مشتری»), reached «حداکثر چند بار برای هر مشتری», or do they
   buy at the agent price?
5. The server they picked: one that sells packages takes no days, traffic or devices.

**Can I give a gift to customers who bought before I made the offer?** No, an offer is for new orders. For everyone at
once there is the owner's «هدیه همگانی» ([Broadcasts](Broadcasts.md#the-mass-gift)); for one customer, add days and
traffic to their service ([Services](Services.md#adding-days-and-traffic)), or money to their wallet, by hand.

**Can I have a gift for one group of customers only?** No. An offer goes by the plan and the order, not by who buys: the
one condition on the customer is «فقط خرید اول مشتری».

**Does the gift make the next renewal dearer?** No. A renewal is at the plan's price, and gives the plan's own days and
traffic, with a gift only if an offer comes with renewals.

**Can a customer buy again and again with the wallet credit?** Only if the credit is the whole price and nothing caps it;
the list warns you then. «حداکثر چند بار برای هر مشتری», 1, or «فقط خرید اول مشتری» prevents it.

**How do I stop an offer?** Switch it off: the orders that have its gifts keep them, and you can switch it on again.
Delete it when you will not need it; its past stays in the report as «حذف‌شده».

**Are the offers in the backups?** Yes, with what each order was given. A backup made before 0.13.0 has none, and
restoring it leaves today's offers as they are ([Backups](Backups.md)).

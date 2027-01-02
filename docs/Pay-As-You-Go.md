[فارسی](fa/Pay-As-You-Go.md)

# Pay as you go

A plan of the kind «پرداخت به ازای مصرف» sells a service with no traffic limit and no end. The customer keeps money in
their wallet, and each gigabyte the service uses is taken out of it at the plan's price per GB. When the wallet runs
out the service is switched off — not deleted —, and it comes back by itself once the wallet is topped up. Every shop
may sell such plans, an agent's too; they are off until you switch them on.

## Setting it up

1. **Switch the sale on**: «تنظیمات ربات › پرداخت به ازای مصرف» › «فروش پلن‌های پرداخت به ازای مصرف». The other settings
   of the section have defaults you may keep ([below](#the-settings)).
2. **Make the plan**: «فروشگاه › پلن‌ها» › «افزودن پلن», «نوع پلن» on «پرداخت به ازای مصرف», its price per GB and the
   servers it is sold on ([below](#a-usage-plan)).
3. **See that the scheduler runs every minute**: the cron line of «تنظیمات پنل › پیشرفته», set to every minute in your
   host's control panel ([The scheduler](Running-In-Production.md#the-scheduler)). Usage is read by it. A host that
   allows one run every five minutes works too: nothing is lost, but a service goes off, and comes back, up to that
   much later.
4. **Try it**: buy one yourself with a little in your wallet, use it, and watch «مصرف تا الان» and the wallet.

## A usage plan

«نوع پلن», on «مشخصات» of the plan's form, is «زمانی» (a price for a period and a quota) or «پرداخت به ازای مصرف». It is picked as the plan is made, and stays: once an order or a service points at the plan its
kind cannot change — make another plan. Nor does a «زمانی» plan become one paid by usage while it is given as a prize or a
gift — the referral reward, the nightly draw, a slice of the lucky wheel, a gift code not used yet, a free service of
[«هدیه همراه خرید»](Purchase-Gifts.md#free-services) —: the refusal says
where, so pick another plan there first. On «قیمت»:

- **«قیمت هر گیگابایت»** — what the customer's wallet pays for each GB the service uses. Required, above zero, at most
  100,000,000 Toman. It is one price for everybody: no discount, sale, first-purchase price or agent price touches it.
- **«هزینه ساخت»** — paid once, as the service is bought, like any plan's price; `0` makes it free. The first-purchase
  price, the agent price, discount codes, sales and the customer's own percent all work on this fee alone, and the
  form calls the first two «هزینه ساخت خرید اول» and «هزینه ساخت نماینده».
- **«ارز قیمت»** — both prices may be written in another currency ([Prices in another
  currency](Plans.md#a-price-in-another-currency)). The price per GB takes at least four decimals there (`0.025`
  dollars) and is rounded up to whole Toman; the shop's rounding step is not used for it.
- **«تعداد کاربر»** — the devices at once, as on any plan.

There is no traffic, no duration and no «خرید اضافه» to fill in, and «در تمدید» stays off: such a service is never
renewed. The plans' list shows the price per GB, with the creation fee under it.

### Where it can be sold

Only on a server whose panel can switch a client off and on again: that is how the service stops when the wallet is
empty. Every built-in connector can but wg-easy — 3X-UI, PasarGuard, HMPanel, Marzban, Rebecca, Remnawave, NX-Panel,
Hiddify Manager, S-UI, Guard, Zagros, F-UI, W-UI, VPN-UI, Marzneshin, Eylandoo, WGDashboard, X-Panel and IBSng. Refused
as you tick them, with the reason:

- **A wg-easy server** («پنل این سرور سرویس را آن‌طور که «پرداخت به ازای مصرف» نیاز دارد خاموش و روشن نمی‌کند؛ …»):
  its count of the traffic starts from zero at each switch and each restart, so what was used could not be charged.
- **A server that sells packages** — its panel sells a fixed quota for a fixed price, not traffic as it is used («سرور
  پکیجی پلن «پرداخت به ازای مصرف» نمی‌فروشد.»).
- **A «پنل سفارشی» whose recipe cannot switch a user** (the same words): add the requests that do, or the user's
  state to its update ([Custom panel](Custom-Panel.md#what-a-custom-server-offers)).

On two of them the numbers charged are not exact: X-Panel samples traffic rather than counting it, so usage there is an
estimate ([Servers](Servers.md#x-panel)); and on IBSng a session your VPN server did not end when the service was
switched off goes on being charged, so the wallet can go below zero ([Servers](Servers.md#ibsng)).

### When customers do not see it

The plan leaves the bot, the mini app and the website while the sale is switched off in the settings; while the shop's
«کیف پول» is switched off in «روش‌های پرداخت», since it is what pays for the usage — the plans' list, the plan's dialog and
the settings say so, in the panel and in the bot, and an agent's shop goes by its own wallet —; while the rate of
its currency is not usable; in an agent's shop, while the agent's traffic is used up; and for the reasons any plan does
([Whether the bot shows it](Plans.md#whether-the-bot-shows-it)). The services sold already go on and are charged as
before — but where an agent's traffic is used up, they are switched off until it is bought ([below](#agents-shops)).

## The settings

«تنظیمات ربات › پرداخت به ازای مصرف» in both panels, each shop its own, and «📊 پرداخت به ازای مصرف» in the bot's
«⚙️ مدیریت»:

| Setting | Default | What it does |
|---|---|---|
| «فروش پلن‌های پرداخت به ازای مصرف» | off | Offers these plans. Off, none is sold, and the services sold already work and are charged as before |
| «موجودی خاموش شدن سرویس (تومان)» | 0 | At this balance or below, the customer's services go off. An agent customer's credit counts as money they have |
| «کمترین مبلغ هر برداشت (تومان)» | 1,000 | Usage is added up until it comes to this much, then taken at once, so the wallet's history is not full of tiny lines. It is also how far above the balance they go off at a top-up must bring the wallet for the service to come back |
| «یادآوری کم شدن موجودی (گیگابایت)» | 1 | The customer is reminded once when the wallet covers only this many GB more; again only after a top-up. `0` sends none |
| «حذف سرویس خاموش‌شده (روز)» | 0 | Deletes a service its customer's wallet kept off for this many days ([below](#deleted-by-itself)). `0` keeps it for good |

How often the panels are read is the owner's, for every shop at once: «خواندن مصرف و برداشت از کیف پول» in «تنظیمات پنل ›
زمان‌بندی کارها», every minute by default ([The task schedule](Running-In-Production.md#the-task-schedule)).

## How usage is charged

- **Read every minute.** The shop asks the service's panel how much it has used in all — upload and download together —
  and counts what it grew by. Nothing depends on the clock: after an hour of a panel out of reach, the first reading
  that works counts that hour's usage, once.
- **Taken when it is worth taking.** What was used waits until it comes to «کمترین مبلغ هر برداشت», and is taken **at
  least once a day** when it is less. It is taken at once when what **all** the customer's usage services owe together
  brings the wallet to the balance they go off at, when the service is switched off or deleted, and before other money
  leaves the wallet — a purchase, a transfer to another customer, a paid spin of the wheel, a top-up refunded — so nobody
  spends what they already used.
- **Whole Toman.** An amount is rounded down to whole Toman; the traffic that did not come to a Toman is not forgotten
  but waits for the next charge.
- **Its own line in the wallet**: «مصرف سرویس …», with the service's name and the traffic, beside the wallet's other
  lines.
- **Never twice, never back.** When a panel's count starts again — its traffic reset by hand, the service moved to
  another server, or the panel put back from an older backup — the shop counts on from there; it gives nothing back and
  takes nothing twice. A count that fell may be one that was charged already, so what it says when first read is charged
  to nobody: after a reset, the use of the first minute or so.
- **A count that cannot be true waits.** When the panel suddenly says more than a connection could have carried since the
  last reading (10 gigabits a second all along), nothing is charged until another reading, a minute later, says so too.
  A wrong count read once costs the customer nothing. For that minute the service can be neither deleted nor moved.

**Example.** At 5,000 Toman per GB and the default least charge of 1,000, a wallet pays about every 0.2 GB. A customer
who uses 3 GB in an evening pays 15,000 Toman; one whose phone uses 50 MB in a day pays about 240 Toman, once that day.

**The wallet may go a little below zero.** The panel is given no traffic limit, so what is used between two readings is
used before the shop knows of it — a fast connection may use a gigabyte or two. It is still charged, the wallet shows a
small debt, and the next top-up pays it first. To keep a margin, set «موجودی خاموش شدن سرویس» above zero.

## When a service goes off, and comes back

When a customer's wallet, less what all their usage services still owe together, comes to «موجودی خاموش شدن سرویس», the
shop takes what they owe and switches them off on their panels: they stop connecting, their links and settings stay as
they are, and the customer is told how much to top up. **All** of their usage services go off together, since they share
one wallet; their ordinary services are not touched. A panel that refuses the switch is asked again within three minutes,
and one out of reach once it answers; what the client uses until then is charged too.

A top-up that brings the wallet past that balance by «کمترین مبلغ هر برداشت» switches them on again by themselves within
a minute or so, and says so. A smaller one does not: the bot, the mini app and the website say the exact amount that is
enough («با شارژ دست‌کم …»).

**By hand**: a client you switch on yourself on the panel is switched off again while the wallet is empty. To keep a
service off whatever the wallet holds, use «غیرفعال کردن» in its dialog; no top-up undoes that. «فعال کردن دوباره» takes
your switch-off away, but does not pay: with an empty wallet the service stays off, and the customer is told how much to
top up. A traffic cap or an end date you set on the panel does not last either: about a minute after the panel cuts the
client off for it, the shop takes it off and switches the client on again.

## Changing the price per GB

**A new price holds at once**, for the services sold already too: what is not charged yet is charged at the new price
from the save. The price is not kept per service, so tell your customers before raising it. «تغییر گروهی قیمت» moves it
with the other prices when «قیمت هر گیگابایت» is ticked ([Changing several prices at
once](Plans.md#changing-several-prices-at-once)). The creation fee changes for later purchases alone.

**With a price in another currency**, the price per GB follows the rate as the other prices do. While that rate is too
old, held or missing, the plan is **not sold**, but the services sold already go on, charged at the last good rate
([Exchange rates](Exchange-Rates.md#while-a-currency-cannot-be-used)).

## Deleting one

- **The customer**, at any time: [below](#the-customers-side).
- **You**, in the service's dialog or from the bot. The panel is read once more and the last usage is charged first. So
  a delete is refused while the panel does not answer («پنل الان در دسترس نیست؛ …») — the service stays and goes on
  being charged; try again later —, and the client cannot be left on the panel. There is no part of the price to give
  back; to give money back, add it to the wallet by hand.
- **A purchase refunded** gives the creation fee back and deletes the service, its last usage charged first.
- **A client deleted by hand on the panel** ends the service in the shop at the next readings; what it still owed is
  charged within a day. If the client is there again within three days — a panel put back from an old backup, then from a
  newer one —, the service is taken back by itself: what it used meanwhile is charged, and it is on again if the wallet
  pays for it. After that it stays ended; deleting it in the shop still takes a client that came back off the panel.

### Deleted by itself

With «حذف سرویس خاموش‌شده» above `0`, a service its customer's wallet kept off for that many days is deleted from the
panel and the shop, and the customer is told; the report group's «حذف سرویس‌ها» hears of it. Its page says the date
beforehand. Only days off **for the wallet** count: neither those support switched it off for, nor those it was off for
an agent's traffic. Once a stopped server runs again ([stopping its services](Servers.md#stopping-its-services)), the days
of a service still off start over, and its page says the new date. The removal of ended services («حذف خودکار سرویس‌های منقضی‌شده») takes one only once its client is
gone from the panel, since it has no end otherwise. Neither removes one in the three days a client gone from its panel may
still come back in; the date its page says counts them.

## What such a service does not have

Each is refused with its reason, and its button is not shown:

| Not for a usage service | Instead |
|---|---|
| Renewal and «تمدید خودکار» | A top-up keeps it running |
| Extra traffic, time and devices; days or traffic added by support, by a server's grant or the mass gift | Money added to the wallet by hand |
| Handing it to another customer | The other customer buys their own |
| Part of the price back when it is deleted | Money added to the wallet by hand |
| Leaving its client on the panel at a delete | — |
| Adding it back by its link once it is gone from the panel | A new purchase |
| Being a prize: a gift code, the lucky wheel, the nightly draw, a referral reward, a gift with a purchase | A plan by the term |
| Bringing [gifts](Purchase-Gifts.md) with its purchase | A plan by the term |
| Reminders of its end or its traffic | The low-balance reminder |

What works as on any service: its link and configs, the QR card, a new link (not while it is off for the wallet), a name
of the customer's own, «📚 آموزش اتصال», switching it off and on by support, moving it to another server — read and charged on the old one
first —, and an order of support's own for a customer. Another bot's services brought by an import are never put on a
usage plan.

## The monthly order, and rewards

Each charge is a wallet line, not an order. When a month of the Persian calendar ends, a customer's charges of that month
are gathered into **one order** «پرداخت به ازای مصرف», paid already: nothing more is taken. It is what the rewards see;
when the customer's last usage service is deleted, it is made at once.

- **Loyalty tiers** count it as money spent; **cashback** counts it as a purchase, by the rules you set for purchases —
  it cannot be left out by itself. Both count a month of any size, in full.
- **A month of 1 GB or more counts as a purchase** wherever the shop asks whether a customer bought something: for the
  referrer's start gift and plan reward, for the alert on made-up referrals, for a lucky wheel kept for buyers, and for
  the nightly draw, where it is one entry at most per customer per draw. A smaller month counts for none of these: a
  bill of a few Toman must not make a fake referral or an entry in the draw.
- **Free test accounts** given to newcomers only are refused to a customer who paid for 1 GB or more of usage, from the
  moment it is charged: the month need not be over ([Test accounts](Test-Accounts.md#the-quota)).
- **No referral commission**, as for anything paid from the wallet: the top-up earned it
  ([Referrals](Referrals.md#what-earns-a-commission)).
- **Discount codes and sales** never touch it.
- **It is not refunded.** To give money back, add it to the customer's wallet by hand.

**The first purchase**: a usage plan with no creation fee is not one, so its customer still has their first-purchase
prices for a later plan. One whose fee the first-purchase price or a 100% code brought to 0 is: the offer was used.

## Agents' shops

An agent sells usage plans of their own, with their own settings and price. Their customer pays **the agent's price**
into the agent's shop, and the traffic used comes out of **the agent's traffic** («حجم نمایندگی»), as they buy it from
you:

- Nothing is taken from the agent's traffic as the service is sold; it is taken as it is used, at each charge and at
  least once every gigabyte. Its history says «مصرف سرویس …», «پرداخت به ازای مصرف».
- **When the traffic runs out** — counted with what all the shop's usage services used and was not taken from it yet —,
  every one of them goes off, whatever its customer's wallet holds, and no new one is sold. The customer is told it is
  off for a while and comes back by itself — that no top-up is needed —, and
  the panels say «خاموش به‌خاطر حجم نمایندگی». They come back once the agent buys traffic («💾 خرید حجم»).
- What was used in the last minutes may take the agent's traffic a little below zero; their next purchase covers it.
- While an agent's selling is suspended, their usage services go on and are charged, and none is deleted by itself.

## What you see of it

- **The service's dialog** («فروش › اشتراک‌ها»): its state, «مصرف تا الان» and how much of it is not charged yet, «هزینه
  تا الان», the price per GB, the last charge, the date it will be deleted, and **«برداشت‌ها»**: every charge, with its
  traffic, amount, the price per GB then, and the month's order that gathered it. In an agent's shop a line «برداشت از
  حجم نمایندگی» took from the agent's traffic alone, and nothing from the customer. The bot shows the same («🧾 همه
  برداشت‌ها»).
- **The states** in your lists: «روشن», «خاموش به‌خاطر موجودی», «خاموش به‌خاطر حجم نمایندگی», «موقتا خاموش» (just topped
  up, back within a minute or so), «متوقف‌شده» (stopped with its server, nothing charged:
  [Servers](Servers.md#stopping-its-services)) and «غیرفعال» (switched off by support).
- **The report group** hears of each purchase and each deletion, with the service's usage and cost in all — never of
  each charge. **The daily report** has a line for the day: «📶 پرداخت به ازای مصرف: …», the traffic used, what the
  wallets paid and how many customers. It is neither income nor a sale: the income was the top-up. An agent's report also
  says how much their traffic lost to it, yours what the agents' shops used ([The daily
  report](Telegram-Group.md#the-daily-report)).
- **The dashboard** does not count the monthly orders among its orders: nobody placed them. «فروش › سفارش‌ها» lists them.

## The customer's side

**Buying** is as for any plan ([Buying](Bot-Guide.md#buying)). The plan's button says «مصرفی» and the price per GB, and
its page says how it is paid. The creation fee is paid by any method; with no fee, the button is «✅ ساخت سرویس». With an
empty wallet the service is made switched off, and the message says how much to top up. Two things must be put right
first, each said with a button to top up: a wallet in debt, and another usage service of theirs that is off for the
wallet.

**The states** on the service's screen — the mini app says the same without the emoji:

| State | What it means | What to do |
|---|---|---|
| «✅ روشن» | It works, and the wallet pays for it | Nothing |
| «🪫 خاموش به‌خاطر موجودی» | The wallet ran out | Top up at least the amount shown; it comes back by itself |
| «⏳ موقتا خاموش؛ خودکار دوباره روشن می‌شود» | Just topped up; or, in an agent's shop, the shop's own traffic ran out | Nothing. If it lasts, write to support |
| «⏸ متوقف‌شده» | Its server's services are stopped for now; nothing is charged | Nothing; it comes back by itself. If the wallet ran out as well, top up: its screen says so, with «➕ افزایش موجودی» |
| «⛔️ غیرفعال» | Support switched it off | Write to support; a top-up does not switch it on |

Its screen also shows the price per GB, «مصرف تا الان», «هزینه تا الان» and the wallet's balance, with «➕ افزایش موجودی».
The wallet's page says how many such services it pays for.

**What the bot says by itself**: a balance running low, once; a service gone off, with the amount that brings it back; a
service back on; a service deleted for having stayed off. The website's notices carry them too.

**Deleting it** — «🗑️ حذف سرویس» on its screen, then «🗑️ بله، حذف شود»; the mini app and the website have it too. What it
used last is read and charged, the client goes from the server for good, and nothing comes back to the wallet; the money
left in it stays the customer's. It is refused while an order of the service is not finished with, and while the server
does not answer — the service then stays, charged as before. A customer may delete ten an hour at most.

## Watch out for

- **Your costs are traffic, not days.** A usage service has no end: one that connects once a month stays on your panel
  for good. A creation fee, and «حذف سرویس خاموش‌شده» for the ones left empty, keep the list short.
- **A reset of the traffic on the panel** — by hand, or one the panel does by itself every day or month — is noticed,
  and counting goes on from there, but what was used just before it and in the first minute after it goes uncounted. Set
  none on these clients.
- **A panel put back from an older backup** says less than was charged already: nothing is charged twice for it. But if you
  then put a newer backup back, minutes later or more, what lies between the two may be charged again; see to the wallets
  of those customers.
- **Do not give these clients a limit or an end on the panel by hand.** It is not the service's own to the shop: the
  panel cuts the customer off, and the shop takes it off again ([By hand](#when-a-service-goes-off-and-comes-back)).
- **If the cron job stops, the readings stop**: services go on working and nothing is charged until it runs again,
  then all of it is charged at once, and wallets may go well below zero. The dashboard's «وضعیت سیستم» says whether the
  scheduler runs.
- **A debt waits for a top-up.** Nothing else collects it, and a customer may leave owing it; «موجودی خاموش شدن سرویس»
  above zero keeps such debts rare.
- **Restoring a shop's backup removes the usage services sold since it was made**, from the panel too, and restoring the
  state from before does not bring them back. A whole installation's leaves their clients running with no limit, no end and
  nobody paying: see to them first. What a restore does to the wallets and the agents' traffic is there too
  ([Services paid by usage](Backups.md#services-paid-by-usage)).

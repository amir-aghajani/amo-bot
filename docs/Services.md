[فارسی](fa/Services.md)

# Services

«فروش › اشتراک‌ها», in both panels: the customers' services. A service is one client on a server's panel; the customer
adds its subscription link to their app, or its configs, each on its own, or signs in with its username and password —
whichever its server delivers ([what customers get](Servers.md#what-customers-get)) —, and from a link they may open the
configs inside it one by one ([the configs inside the link](Servers.md#the-configs-inside-the-link)). The shop keeps a
copy of each service's numbers, and the panel is the truth: about every 15 minutes by default the running services are
read from their panels — counters, quota, end, link, a username and password where the panel gives them; the configs
only when the customer opens the service, or the configs inside its link —, and a service whose time or traffic ran out
there ends here too.

**The term starts at the first connection**: a new service waits for it — «در انتظار اولین اتصال (n روز)», an hourly
plan's «(n ساعت)» — and its end is set then. A term is kept in hours (an hourly plan's hours, a daily one's days × 24);
less than a day before its end the bot and the panels give its hour too, and the hours left.

## The list

| Tab | What it holds |
|---|---|
| «همه» | Every service |
| «فعال» | Running, or waiting for their first connection |
| «متوقف‌شده» | Stopped with their server («توقف سرویس‌ها», [Servers](Servers.md#stopping-its-services)): off for now, their time and traffic kept |
| «رو به انقضا» | Active services ending within three days (counted beside it); one still waiting has no end yet, and a free test is never here |
| «منقضی‌شده» | Ended by time or traffic — renewed, they run again |
| «غیرفعال» | Switched off by support |
| «حذف‌شده» | Gone from their panel, found so by a sync or a read — nothing but delete is offered here, and in the bot its screen has only the way back to the list |

- **Filters**: «سرور» (a server's page links here, with its active services), «نوع» — «همه», «اکانت تست» for the free
  tests ([below](#test-services)), «سرویس عادی» for the services sold or given, neither a test nor added by their link,
  and in the main shop alone «افزوده‌شده با لینک» for the services customers added by their link
  ([below](#services-added-by-their-link)) —, and a customer, from their page. Search by a service's number (`#12` is
  service 12 alone), its name on the panel, a piece of its link, a config of its, pasted alone or in a sentence
  (up to 1024 characters are read, in the bot's «📡 اشتراک‌ها» and «🔎 جستجو» as well; found by
  the id or password in it, an id in whatever case; a vmess or Shadowsocks config carries them inside its base64 and is
  not found so), or the customer.
- **Sorting**: newest first, or by «پایان» (soonest first; the ones that never end, or have not started, last) or
  «مصرف» from their headers.
- **A row**: the service's name with its plan (a free test's «تست» badge, or a «با لینک» badge beside the plan of one
  added by its link), the customer, the server, the traffic used («X از Y», amber at 80%, red when used up) and its end
  («۵ روز مانده», amber within three days), its status, and «جزئیات». A service whose traffic is used up says
  «حجم تمام شده» under its end, in place of the days left.

Tick services to [move them](#moving-services) together: the selection stays while you page and sort, and is cleared
by another tab, server, «نوع», customer or search.

## A service's dialog

The link, with «کپی» (a link that no longer works — the client gone from its panel — is shown for what it was, said
dead; one its server does not hand over, delivering configs alone, is said to be the panel's alone; none kept on a
server that hands it — its panel gave none yet — is said so, «به‌روزرسانی از پنل» reading it); on a server that delivers
configs, «کانفیگ‌ها» as last read, each under its name and protocol with its «کپی» — a config that is a file with
«دانلود فایل» and «کپی متن» —, and «کپی همه», which copies the links (none read yet: «به‌روزرسانی از پنل» reads them; a
deleted service's say they were never read) — never the configs inside a link, which are the customer's to open; «نام
کاربری و رمز» as last read, each with its «کپی», on a server that hands them over or for a service that keeps them (one
its server does not hand them to says so; none read yet: «به‌روزرسانی از پنل» reads them; a deleted service's are shown
greyed, no longer working); the customer, the plan, the server, the traffic, the end and the term, the devices (and the
limit a renewal queued, from when it holds), when it was first used and bought, whether «تمدید خودکار» is on, the next
period when a renewal is queued («دوره بعدی»), and when the panel was last asked. While the shop is to remove it by
itself — an ended service while [the automatic removal](#what-runs-by-itself) is on, a free test by its rules —, «حذف
خودکار» says when, with the time left; «در نوبت حذف» once that moment passed, until the next run takes it. Then what may
be done with it now:

| Operation | Offered | What it does | The customer |
|---|---|---|---|
| «به‌روزرسانی از پنل» | Anything not gone from its panel | Reads it from the panel now and puts the copy right — its configs too, where its server delivers them, and its username and password, where its panel gives them; an ended service the panel extended runs again; a client the panel no longer has marks it «حذف‌شده» | Not told |
| «افزایش زمان و حجم» | An active service that ends some day or has a quota — on a server that sells packages, one that ends some day, where its panel adds days | [Below](#adding-days-and-traffic) | Told, unless you untick it |
| «غیرفعال کردن» | An active service | Asks for an optional note; the client is switched off on its panel | Told, with your note |
| «فعال کردن دوباره» | A service switched off here (an ended one needs a renewal) | The client switched on again | Told |
| «انتقال به سرور دیگر» | An active service, on a server that sells no packages | [Below](#moving-services) | Gets the new link, configs or username and password |
| «انتقال به مشتری دیگر» | Anything but a free test or a service gone from its panel | [Below](#handing-a-service-to-another-customer) | Both told: it left the one, it is the other's |
| «حذف سرویس» | While no order of it is open | Asks for an optional note, and offers part of what was paid back to the wallet ([below](#money-back-with-a-delete)); the client off its panel and the service off the shop — no trace but the report group's «حذف سرویس‌ها», which names who deleted it; the orders that sold it keep their record | Told when it was still active, or money went back to their wallet; otherwise an ended or switched-off one goes quietly |

**A service stopped with its server** («متوقف‌شده») says since when in its dialog, and that its panel has not
switched it off yet, while it has not. Its end moves on with the clock, so the days left stay the same. It is read, given days and traffic, moved, handed on and deleted as an active
one; «غیرفعال کردن» waits until it runs: «این سرویس همراه سرورش متوقف شده است و …». Moved to another server, it runs there at
once ([Servers](Servers.md#stopping-its-services)).

**«حذف سرویس» waits for the service's open orders.** While a renewal or an extra of it is unpaid, being delivered or
failed, the button is not offered, and a delete sent from elsewhere is refused: «سفارش #… این سرویس هنوز تمام نشده
است…». Deliver, cancel or refund that order first ([Orders and payments](Orders-And-Payments.md)), then delete the
service.

A change made on a panel holds the service while it runs: another change of the same service waits a few seconds, then
is refused («این سرویس همین حالا در حال تغییر است؛ …»). A panel that fails says so — the full diagnosis for you, in
any shop; a short word for an agent and the shop's admins on its website — and nothing changes. A service deleted
elsewhere meanwhile stays on screen as it was last read, said to be gone.

**A panel that took the request and never answered** is asked what it holds now: when the change is there, it counts as
done, and the customer is told as ever. When the panel cannot be asked either, nobody can say, and the screen says so —
«معلوم نیست این کار روی پنل انجام شده باشد؛ چند دقیقه دیگر دوباره امتحان کنید تا وضعیتش مشخص شود.» A switch or a
delete is safe to press again. So with a customer's «تغییر لینک»: they read that the link «شاید … تغییر کرده باشد» and
to open the service a few minutes later, where the link it has then is shown; if they stay disconnected,
«به‌روزرسانی از پنل» here reads it at once.

### Adding days and traffic

«افزایش زمان و حجم» makes one customer whole: «تعداد روز» (0 to 365) onto its end — or a longer term, for one that has
not started —, «حجم (گیگابایت)» (0 to 10000) on top of its quota, an optional note the customer reads under the gift, and
«پیام به مشتری» (on). Days only for a service that ends some day, traffic only for one with a quota. Days that would
end it after [the last day](#watch-out-for) are refused under «تعداد روز». The panel is read first: a service it has
ended or switched off takes nothing.

**On a server that sells packages** the panel adds the days itself, only where its recipe has «افزودن روز», and takes
no traffic: «این سرور پکیجی است؛ حجم به سرویس‌هایش اضافه نمی‌شود.» under «حجم» (without the request the button is not
offered: «این سرور پکیجی است؛ زمان و حجم به سرویس‌هایش اضافه نمی‌شود.»). Days whose answer was lost are never sent
again — the panel may have sold them: «پنل «…»: ممکن است پکیج روی پنل خریده شده باشد؛ …». Look on the panel before you
try again.

**In an agent's shop the traffic is the agent's**: it comes out of their bot's pool first (the field's hint says how
much is left, in the agent's own panel), refused while the pool is short, and given back if the extension fails; the
days cost nothing. In the main shop it costs nobody.

A whole server's services get days and traffic from [its page](Servers.md#adding-days-and-traffic), every server's from
the [mass gift](Broadcasts.md#the-mass-gift).

### Moving services

«انتقال به سرور دیگر» — from a service's dialog, or the bar under the list for the services ticked — moves services
that run, or are stopped with their server, to another server. Pick «سرور مقصد»: a server that cannot take a service is shown with why (switched off, full,
not checked, no subscription links, no configs or username and password from its connector, its connector missing, one
that sells packages: «این سرور پکیجی است؛ سرویسی به آن منتقل نمی‌شود.»); one whose panel holds no traffic limit
(wg-easy, or a «پنل سفارشی» whose recipe [does not send it](Custom-Panel.md#a-traffic-limit-on-the-panel)) takes only
services of unlimited traffic («پنل این سرور حجم را محدود نمی‌کند؛ سرویس حجم‌دار به آن منتقل نمی‌شود.»,
[Servers](Servers.md#a-server-whose-panel-holds-no-traffic-limit)); and a server whose inbounds offer nothing to sell
for a service's plan refuses it («اینباند قابل فروشی ندارد؛ …»). A service on a server that sells packages is not moved:
«این سرور پکیجی است؛ سرویسی از آن منتقل نمی‌شود.» «انتقال n سرویس» then moves them one at a time, a line of progress
each; any other, or one on that server already, is left as it is.

For each: the old panel is read, one client is made on the target — the same name unless the target has it, the traffic
left as its quota, the same end (or the same term still waiting for its first connection) —, then the old client is
deleted, and the customer gets what the target delivers — the new link (a QR card, or text), its configs, its username
and password, or the link with the configs or them. If the target gives no link where it hands one over, no configs
where it hands those over, or no username and password where it hands them over, or the old panel refuses the delete and
still has the old client as it was, the new client is taken back and the service stays where it was. A service moved
switched off has its configs read once it runs again. An old client the panel switched off yet would not delete leaves
the service moved: taking the new one back would leave the customer no working service, so the old one is left behind
like the ones below. A panel that stops answering half-way is asked again before anything is undone; a client it may
still have — the old one, or one the target may have made — is listed on that server's page and removed by itself once
the panel answers ([Servers](Servers.md#the-clients-a-rescue-left)), so the customer never keeps two working services.

- **The old server does not answer**: the batch pauses on a question — «انتقال بدون حذف از سرور قبلی» moves this service
  (and the rest from that server, without asking again) and leaves the old client on its panel until it answers again,
  then it is removed by itself; «لغو انتقال» stops there — what moved stays moved.
- **The target takes no service now, or fails**, too much was sent to the panels in a minute, or the old server you
  chose to leave out answers again (these two in an agent's shop): the batch stops, since the next ones would fail the
  same way; what was not moved stays ticked.
- **One service's own trouble** (it ended meanwhile, it is busy, or the target cannot take that one: its traffic limit,
  its «پرداخت به ازای مصرف», its plan's inbounds): the batch goes on; failed ones stay ticked.

While it runs, the dialog's one button is «توقف بعد از این سرویس», and closing the tab asks first. To move every service
on a server — every shop's, with no tab to keep open, or rescued from a panel that is gone —, use «انتقال سرویس‌ها» on
[the server's page](Servers.md#moving-its-services).

### Handing a service to another customer

«انتقال به مشتری دیگر» gives the service to another customer of the shop — one who moved to a new Telegram account, a
friend they bought it for. Type their numeric Telegram id («شناسه عددی تلگرام مشتری جدید»): the customer it names in
this shop is shown as you type — they must have started the bot once —, and the strip's «انتقال به مشتری دیگر» hands the
service over. You may always, whatever the customers' own switch says ([Bot settings](Bot-Settings.md#service-transfers):
with it on, customers do it themselves in the bot and on the website).

- **The service stays as it is** — its link, end, traffic, plan and server — and is the new customer's from then on: in
  their «سرویس‌های من», renewed and reminded for them. Its «تمدید خودکار» goes off: the new customer switches it on if
  their wallet should pay.
- **The link, configs and username and password go with it**, so the previous customer's devices stay connected until
  the new one taps «تغییر لینک» on its screen: the new customer's message says so, where its server can change a link.
  The previous customer can no longer change the link or the «تمدید خودکار» switch — a press made just as the service
  changes hands is refused too («این سرویس همین حالا به حساب دیگری منتقل شد.»).
- **Both customers are told** in the bot: the previous one that support moved it to another account (and which of their
  unpaid orders were cancelled with it, below), the new one what it is, with «📊 مشاهده سرویس».
- **The report group's «خریدها»** hears of every transfer: from whom, to whom, and who did it.
- **On its panel** the client takes the new customer's Telegram id and comment — as a service added by its link does
  ([below](#services-added-by-their-link)); its name there stays — by the default pattern the previous customer's
  username and a number (`ali_1`), with `{tg_id}` their id ([Bot settings](Bot-Settings.md#service-usernames)): a
  client is never renamed —, and one switched off stays off. A panel that does not
  answer leaves them as they were (logged) and the service changes hands all the same; its next change on the panel
  writes them.
- **Refused**: a free test, a service gone from its panel, an id that names no customer of this shop, the service's own
  customer, a banned account — and, on a shop's website, an admin's own service or one handed to themselves.
- **A customer's own transfer** ([Bot settings](Bot-Settings.md#service-transfers)) also waits while an order of it they
  made is open. One whose delivery failed sends them to you: retry it, or give the money back
  ([refunds](Orders-And-Payments.md#refunds)), and they may transfer it.
- The orders that sold or renewed it stay their buyer's. A renewal or an extra of it the previous customer left unpaid
  is cancelled with the transfer — it is no longer theirs to pay for —; one whose online page is still open stays while
  the page takes money, then expires as an unpaid order does — no late asking keeps it —, and money the gateway takes on
  it after that goes to the previous customer's wallet. One whose receipt waits for your review stays, and approved, it
  is not delivered onto the new customer's service: it is cancelled, and the money goes to the previous customer's
  wallet. So does that of one paid but not yet sent to the panel as you hand it on. The previous customer is told: the
  service is no longer theirs, and what they paid is in their wallet («⚠️ پرداخت سفارش #… ثبت شد، ولی سرویس … پیش از انجام آن به حساب دیگری منتقل شد و دیگر
  سرویس شما نیست؛ …»). While one is being sent to the panel right then, the transfer waits for it: «این سرویس همین حالا
  روی سرور در حال تغییر است؛ چند لحظه بعد دوباره امتحان کنید.» Nor does a refund of what the previous customer bought
  take anything from the new one: it is refused until you take the service back by hand.

### When the panel fails a delete

A panel that fails «حذف سرویس» asks whether to delete the service from the shop alone: «حذف فقط از فروشگاه» deletes it
here and leaves its client on the panel — **it keeps working until you remove it there** —; «لغو حذف» changes nothing.

### Money back with a delete

A delete — from the dialog, the bot's «⚙️ مدیریت» or the report group's customer card — first works out what of what
the customer paid for the service's current period is left, by the shop's rule («بازگشت وجه» in
[Bot settings](Bot-Settings.md#money-back-on-a-delete)), and shows it with its breakdown:

- **«پرداخت دوره فعلی»** — what the counted orders came to, then each of them by number and kind, with its share left
  and what that is worth before the fee: «#12 تمدید: ۴۰٪ از ۱۲۰٬۰۰۰ تومان = ۴۸٬۰۰۰ تومان» (0 when nothing goes back).
  An order counts when it is
  delivered and not refunded — nor a renewal a newer one replaced ([renewals](#renewals)) —, of this service, placed by
  its customer since it last changed hands — and, for a service
  that ended and was brought back by a renewal or an extra, only since then —, a purchase, a renewal, or extra traffic,
  time or devices (an order support made by hand for them too, not a gift), each less the cashback it earned and the
  wallet credit its [gifts](Purchase-Gifts.md#refunds-and-deletes) gave — one paid
  in another currency counts what its payment was worth, never more than its Toman
  ([a payment in another currency](Orders-And-Payments.md#a-payment-in-another-currency)). Only
  those since the period the service's limits count from: a renewal that resets the time starts the term afresh, one
  that resets the traffic the traffic's count, an extend renewal neither — so the two may start with different orders;
  extra devices whose period ended are left out.
- **«حجم پرداختی باقی‌مانده»** and **«زمان پرداختی باقی‌مانده»** — the share of the traffic and of the days *paid for*
  that is left, not of the whole service. What the service used is taken from its paid orders in the order it used
  them — every paid order of the period, counted or not (a previous owner's, say): as they were
  delivered, but extra days or traffic bought while a renewal waited for the period in use to end come before that
  renewal —, and from what came free — support's «افزایش زمان و حجم», days added on the panel by hand, a grant, a prize,
  a gift order, the days and traffic an order brought as a gift — last; a purchase's or a renewal's traffic counts as it
  was delivered, whatever its plan says now. Beside the time, how long the service has left. Unlimited traffic or a
  service that never ends is not counted («نامحدود؛ حساب نمی‌شود»).
- **«سهم برگشتی»**, **«کارمزد»** and **«مبلغ محاسبه‌شده»** — the share of what was paid that goes back, the rule beside
  it («(کمتر حجم و زمان باقی‌مانده)»): each counted order is worth what is left of what it delivered itself (extra devices, what is
  left of the period they last), by the rule — the time, the traffic, or the less of the two —, so the share may be
  below both shares above; the line under it says so («هر سفارش به اندازه باقی‌مانده آنچه خودش آورده حساب می‌شود؛ …»).
  Then the fee is taken off, rounded down to whole Toman. An amount of 0 says why: nothing paid, the rule counts nothing
  of this service (no end, or unlimited traffic), all that was paid for is used and what is left came free, or the
  traffic used was not fully recorded (its quota lowered on the panel by hand, say, or an order whose traffic is read
  off its plan as it is now not adding up: «مصرف حجم این سرویس کامل ثبت نشده است…») — then none of the traffic paid for
  is taken as left.
- **«آخرین خواندن مصرف»** — when the usage was last read from the panel; «به‌روزرسانی از پنل» first makes it exact.

Under it, **«بازگرداندن به کیف پول»** — on when the amount is above 0 — with «مبلغ بازگشت (تومان)», the amount worked
out, which you may change to anything from 0 to what was paid. The money reaches the customer's wallet only when the
delete goes through, as one line, «بازگشت وجه سرویس amir_1 (از ۳۰۰٬۰۰۰ تومان پرداختی دوره فعلی)», kept with who gave
it; the delete's notice tells them («💰 ۵۰٬۰۰۰ تومان بابت باقی‌مانده سرویس به کیف پول شما برگشت.», a bot text, «بازگشت
وجه حذف سرویس») — after the message, should your wording of «حذف سرویس» leave out its `%note%` —, the report group's
«حذف سرویس‌ها» line adds «💰 بازگشت به کیف پول مشتری: …», and the log names the amount and who gave it.

- **A delete that leaves the client on its panel gives nothing back unless you ask**: «حذف فقط از فروشگاه» for a
  service added by its link, and the delete without the panel when it does not answer, each have their own switch
  («با «حذف فقط از فروشگاه» هم برگردد», «بازگرداندن … به کیف پول»), off by default — the client stays and keeps
  working, so the customer would have the money and the service both. The bot offers it as a button of its own,
  «🗑 فقط از فروشگاه و بازگشت وجه», with the same warning.
- **A service that ended** — its time passed or its traffic used up — gives nothing back, and a refund with its delete
  is refused. **A service with nothing paid** — given free or as a prize, added by its link, brought by an import, or
  bought by whoever had it before — says so too.
- **The gifts that came with its orders** ([Gifts with a purchase](Purchase-Gifts.md#refunds-and-deletes)) are listed
  with what becomes of each. Gift days, traffic and devices go with the service. A free service and a discount code stay
  with the customer. Wallet credit is off the amount already, credit still to be given too, which they get all the same;
  any other gift not given yet is given no more once money goes back.
- **The breakdown is checked again**: the delete carries the breakdown it was chosen from (which orders count, what
  each counts, the shop's rule and fee). Should it have changed since — a renewal delivered, a payment of it refunded,
  the rule or the fee changed in the settings —, the delete is
  refused before the panel is asked, naming what was paid now and the amount worked out now («محاسبه بازگشت وجه این
  سرویس از وقتی مبلغ را دیدید تغییر کرده است: …»); found as the service is removed, after its panel took the delete,
  the service stays in the shop («… همین حالا تغییر کرد و سرویس هنوز در فروشگاه است …»). Check the amount and delete
  again.
- **An order part of which went back is not refunded in full later** ([refunds](Orders-And-Payments.md#refunds)), and
  no later delete counts it again. **Nor is any other order of the service** still standing when it was deleted with
  money given back — one the breakdown did not count: the delete closes it at nothing («این سفارش با حذف سرویسش بسته
  شده است؛ بازپرداخت کامل آن ممکن نیست.»). A delete that gives nothing back closes no order.
- **What went back is taken off the order where spending counts**: a customer's spending for the loyalty tiers, the
  nightly draw's entries and the daily report's sales count each order at its amount less what went back of it — one
  given back in full enters no draw, and is one sale of 0 Toman in the day's report. The order stays delivered: the
  revenue (money that came in), the first-purchase rules and a discount code's uses count it as before
  ([Loyalty, cashback and the draw](Loyalty-Cashback-And-Draws.md)).
- **In an agent's shop** the money goes to their customer's wallet in their shop, and the traffic left of the orders it
  counted goes back to the agent's pool, as a payment's refund gives an order's back — unless the client stays on its
  panel («حذف فقط از فروشگاه», or the delete without the panel): it goes on using that traffic, so the pool gets none
  back.
- **The shop's admins on its website** give money back only with «بازپرداخت» besides «حذف یا انتقال سرویس»
  ([Website](Website.md#the-shops-admins)); nobody gives it back for their own service.

**Services from before 0.11.1.** 0.11.0 did not keep everything the breakdown reads, so the update — and the restore of
an older backup, which runs it again — filled in what it could: what each purchase and renewal delivered, the traffic
used before the panel's counters last started afresh (a move, a reset-traffic renewal), when the service last changed
hands, and when an order last brought it back after it ended. Where that could not be known, the amount worked out may
be off, so look at it before you give it — it is yours to lower:

- **Too high, it may be**: free traffic given before a move or a reset-traffic renewal before 0.11.1 is kept nowhere,
  so the traffic paid for may read as less used than it was; a service brought back after it ended by extra traffic or
  a «ریست زمان» renewal is not told apart, so its purchase from before may still count; a service handed back and forth
  longer ago than the shop keeps its website notices («نگه‌داری اعلان‌های وب‌سایت», 180 days by default), with no order
  by the other customer, may count its first owner's older orders.
- **Nothing for the traffic**, rather than a guess: an order from before 0.11.1 whose plan was edited after it
  (repriced, resorted) reads its traffic off the plan as it is now, and when that does not add up, no traffic paid for
  is taken as left.
- **Too low, it may be**: what a service brought back after it ended had used by then is taken as nothing, so more of
  what is left is taken as free.

On any service, free traffic given before a queued renewal's period began is still taken as used last once that period
began, so the renewal's traffic may read as more used than it was — the amount, lower.

### A service on a server that sells packages

On a server whose panel sells fixed packages ([Servers](Servers.md#a-server-that-sells-packages)) a service's traffic,
end and devices are its package's, set by the panel: the copy shows what the panel answers.

- **A renewal buys the plan's package again** — the customer's, a manual one of yours, or «تمدید خودکار»'s: the panel
  adds it at once, or queues it behind the package in use, as it decides. The shop queues no period of its own (no
  «دوره بعدی»), and the renewal methods have no say: the checkout offers none to pick. Its preview shows what the
  package gives: a service that ended starts it now — its traffic from zero, its days from now —; a running one keeps
  the package in use and ends the package's days later.
- **Only while the plan's package there is still the plan's** — on the panel, with the plan's terms; whether it is
  marked for sale does not matter. Otherwise the service has no renewal: no checkout, not among the plans to pick,
  «تمدید خودکار» buys nothing; a plan with no package on its server fails («پلن «…» روی سرور «…» پکیجی ندارد؛ …»).
  Nothing the customer builds renews it ([Custom services](Custom-Services.md)).
- **Once renewed it is renewed**: a renewal the panel queued leaves the end it reports where it was, so «تمدید خودکار»
  buys once a deadline whatever that end still says, and «یادآوری» does not remind a service renewed during the package
  in use.
- **Extras**: no extra traffic or devices; extra time only where the panel adds days, added by the panel.
- **A purchase whose answer was lost** — a renewal, extra days — is never sent again: the order fails for your retry
  with «ممکن است پکیج روی پنل خریده شده باشد؛ پیش از تلاش دوباره، پنل را بررسی کنید.» Retry only once the panel shows
  it did not take it: a retry buys again.
- **A refund of a renewal or an extra takes nothing back** from the panel, so it is refused
  ([Orders and payments](Orders-And-Payments.md#refunds)).
- It is never moved, takes no traffic given, and days given only where its panel adds them. Deleting it — with money
  back by the rule above —, switching it off and on, «تغییر لینک» and handing it to another customer work as anywhere.

### A service paid by the wallet

A service of a «پرداخت به ازای مصرف» plan has no traffic limit and no end: the wallet pays each GB it uses
([Pay as you go](Pay-As-You-Go.md)). On the list it is marked «مصرفی», and «خاموش» too while it is off for the wallet;
its tab stays «فعال». Its dialog shows, in place of the traffic and the end, its state in one line, «مصرف تا الان» and what
of it is not charged yet, «هزینه تا الان», the price per GB, the last charge, when it will be deleted, and «برداشت‌ها».

- **Offered**: «به‌روزرسانی از پنل» (what it reads is counted), «غیرفعال کردن» and «فعال کردن دوباره», «انتقال به سرور
  دیگر» and «حذف سرویس». «افزایش زمان و حجم» and «انتقال به مشتری دیگر» are not.
- **«فعال کردن دوباره»** takes your switch-off away; while the wallet cannot pay, the service stays off, and the panel and
  the customer are told so, with how much to top up.
- **A move** reads the old server first and charges what it finds, then counts on from the new client. A rescue from a
  panel that does not answer cannot: what was used since its last reading is not charged.
- **A delete** reads the panel once more and charges that. It is refused while the panel does not answer, never leaves the
  client there, and offers no part of the price back.

## Renewals

A customer renews a service in the bot ([Bot guide](Bot-Guide.md#renewing)), the [mini app](Mini-App.md) or on the
shop's website, and «تمدید خودکار» renews it from the wallet ([below](#what-runs-by-itself)). How a renewal adds its plan
is the shop's renewal method ([Bot settings](Bot-Settings.md#renewal)); what it counts is the same by every method:

- **The period in use and the one bought, nothing more.** A renewal delivered whose period has not begun yet — a renewal
  ahead — is replaced by a newer one: its days and traffic are taken off the service, the new renewal is added in their
  place, and its money stays with the shop (no refund, nothing to the wallet). A service in a 30-day period renewed by
  30 days has 60; renewed again by 15 before those 30 began, it has 45, not 75. Every method takes the renewals ahead off
  first, then adds its own.
- **A service waiting for its first connection**: its first term is the period in use; renewals bought while it waits
  are ahead, and the next renewal replaces them.
- **Nothing is replaced unseen.** Before paying, the customer reads what a renewal replaces and that its money does not
  come back — in the bot, the mini app and on the website —, and the order keeps what they were shown. A renewal paid
  after another renewal of the service was delivered since its checkout opened (two checkouts open at once) replaces
  nothing: it is not delivered, its order is cancelled, what paid it goes to the customer's wallet (a free one moves no
  money) and the customer is told to renew again ([a renewal not
  delivered](Orders-And-Payments.md#a-renewal-not-delivered)).
- **Its gifts go with it.** The days, traffic and devices a replaced renewal brought as a gift are taken off with its own
  ([Gifts with a purchase](Purchase-Gifts.md)).
- **A gift for renewing early** is said ahead, on the service's screen and in the reminder of its end, while the customer
  can still reach it: «⏰ اگر تا … تمدید کنید، این هدیه را هم می‌گیرید:»
  ([an early renewal](Purchase-Gifts.md#an-early-renewal)).
- **A renewal ahead is shown**: the bot's service screen says from when the next period runs («🔄 این سرویس تمدید شده
  است؛ دوره بعدی از … شروع می‌شود.»), and so do the mini app's service page and the website, so nobody renews twice by
  mistake.
- **A server that sells packages** queues nothing of the shop's: each renewal buys the package again, and nothing is
  replaced ([above](#a-service-on-a-server-that-sells-packages)).
- **Not while its server is closed to renewals, or stopped**: no service there is renewed, by its customer or by
  «تمدید خودکار», until you open it ([Servers](Servers.md#closing-purchases-and-renewals)). A renewal paid before that is
  delivered.
- **In an agent's shop** the agent's pool gets back the traffic a replaced renewal drew, less what the customer used of
  it («بازگشت حجم مصرف‌نشده تمدید جایگزین‌شده · سفارش #…»), and that traffic counts as the pool is weighed for the new
  renewal.
- **«آستانه مجاز تمدید»** counts on the period in use — the days to its end, the share of its traffic left
  ([Bot settings](Bot-Settings.md#renewal)) —: a renewal ahead counts for neither, since the next renewal replaces it.
- **«تمدید خودکار»** never renews a service that holds a renewal ahead: that would replace a renewal paid for.
- **Support sees it**: a replaced renewal's order says which order replaced it, and that its money stayed («جایگزین‌شده
  با: سفارش #… — مبلغش برنگشت»); the newer one, which it replaced («جایگزین: سفارش #…»)
  ([Orders and payments](Orders-And-Payments.md#orders)).
  Refunding a replaced renewal gives back its money alone ([refunds](Orders-And-Payments.md#refunds)).

### Renewing on another plan

While «تغییر پلن در تمدید» is on ([Bot settings](Bot-Settings.md#renewal); on by default), a customer may renew a
service onto another plan of its server, at that plan's renewal price, rather than on its own:

- **Only a plan sold on the same inbounds**: the service keeps its client and inbounds on the panel, so the other plan's
  entry on its server must take the same inbounds as its own plan's — both «کل سرور», or the same inbounds picked. On a
  server without inbounds (Hiddify Manager, wg-easy, X-Panel, a «پنل سفارشی») and on one that sells packages, any plan
  of the server. A plan on other inbounds is another product, and is not offered.
- **Only a plan switched on and offered in renewals** («فعال» and «در تمدید», [Plans](Plans.md#where-it-is-sold)) — one
  only renewed among them —, and in an agent's shop one their traffic covers.
- **The service is on the new plan from then**: its next renewal, «تمدید خودکار» and its extras' prices follow it. Its
  order says «پلن: A ← B» — A the plan it left, B the plan it renewed onto
  ([Orders and payments](Orders-And-Payments.md#orders)).
- **A service whose own plan no longer renews it** («در تمدید» off, or it gives nothing any more) renews only onto
  another; with none to pick, or with the switch off, it is not renewed, and its customer is told to ask support.
- **A service without a plan** (added by its link, or built) picks among every plan offered in renewals on its server,
  whatever its inbounds, switch or not.
- **A free test never renews** — one brought from another bot with its plan neither.
- **A refund** of such a renewal puts the plan before back while it is the service's last renewal standing
  ([refunds](Orders-And-Payments.md#refunds)).

## Test services

A free test a customer took in the bot ([Test accounts](Test-Accounts.md)) is a service like the others, marked «تست»
where a service shows its plan — in the list and on the customer's page —; its dialog's «پلن» reads «اکانت تست رایگان».
It has no plan — one brought from another bot may keep one — and is never renewed — by the customer or by «تمدید خودکار», which its dialog does not show —, buys no
extra traffic, time or devices, is not reminded of its end, and a server's «افزودن زمان و حجم» and the mass gift pass it
by. It is never among «رو به انقضا» — here or on the dashboard, whose «اشتراک‌های فعال» leaves it out too — and its end
is never amber; it still takes room in its server's «ظرفیت».

Every operation above still works on it: read it, give it days and traffic (it runs again until it ends again), switch
it off or on, move it (if the target has its name, the new one follows the shop's test pattern — `test_…` by default,
[Bot settings](Bot-Settings.md#service-usernames)), delete it. A test deleted
here still counts in its customer's quota. The tests that ended, and those never connected, are removed by themselves
([below](#what-runs-by-itself)).

## Services added by their link

A client you made by hand on a panel becomes a customer's service when they send its link to the bot or the website
([Services added by their link](Service-Claims.md)). It is a service like the others, kept as its panel had it — its
client there takes the customer's Telegram id and comment, as a [transferred](#handing-a-service-to-another-customer)
one does — and filed under «نوع › افزوده‌شده با لینک»; its dialog says when it was added. It has no plan until its
first renewal, when the customer picks one offered in renewals on its server ([Plans](Plans.md#where-it-is-sold)); from
then on it renews on that plan. Until then the
dialog's «پلن» reads «بدون پلن» and says the customer picks one when renewing. (A plan a service names cannot be
deleted, only switched off: [Plans](Plans.md).)

Every operation works on it. Its delete confirmation has one more choice, «حذف فقط از فروشگاه (کلاینت روی پنل
می‌ماند)»: what puts right a service added to the wrong account — the client keeps working on its panel, and the right
customer sends the link again. As with «حذف سرویس», the customer of a running service is told it was deleted, with your
note.

## A customer's own name for a service

A customer may give a service of theirs a name of their own — «نام دلخواه», one line of 32 characters at most, «گوشی
من» — in the [mini app](Mini-App.md) or on the shop's website, and take it away again. The bot shows it beside the
client's name, «گوشی من (amir_1)», where it names the service in passing — the bot texts' `%client%` in «سرویس‌های
من» and the buttons that pick a service, the questions and confirmations of renewing it, its extras, a new link, handing
it on and a ticket about it, and the short notices about it (support switching it off or on, deleting it or handing it
on, an automatic renewal the wallet could not pay, a renewal or an extra paid but not delivered). The texts that carry
the service's details — its screen, its delivery, a new link, a renewal or an extra done, the reminders, a service
moved to another server, handed to the customer or given time and traffic — keep the client's name alone in their
`%client%`: the username the customer copies and support asks for. The panels and the report group name a service by
its client alone. A service that changes hands — handed to another customer, or added to another account by its link —
leaves the name behind.

## Agents' shops

Working an agent's shop — the agent in their panel, or you with their shop open — has rules of its own:

- **A client is left on its panel** (a delete from the shop alone, a move without deleting the old client) only while
  that panel does not answer — its last contact failed within ten minutes. A panel that answers refuses it («پنل سرور
  «…» در دسترس است؛ …»): a client left on a working panel would be a second service nobody paid for. A client the shop
  leaves on a panel stays there until you delete it on the panel yourself.
- **60 panel operations a minute** — reads, extensions, switches, each moved service, deletes — then a short wait
  («درخواست‌های زیادی به پنل سرورها فرستاده‌اید؛ …»); a longer move batch marks the rest failed. Your own work in the main
  shop has no such limit.
- **Traffic added** comes out of the agent's pool ([above](#adding-days-and-traffic)); a deleted service gives none back.
- A panel's failure reads to the agent as a short word; you still read the diagnosis.

## The shop's admins on its website

The bot's admins may work the services from the shop's website while it lets them in ([Website](Website.md#the-shops-admins)):
read one from its panel, switch it off or on, move it — and, when the website grants it, give it days and traffic, or
delete it or hand it to another customer (the delete's grant). They are held to an agent's shop's rules in every shop,
the main one too: a client left on its panel only while the panel does not answer, 60 panel operations a minute (theirs
together, in an agent's shop with the agent's own), a failure in a short word. And **an admin never changes their own
service**, nor takes a customer's — another admin, or you, does.

## What runs by itself

How often each of these runs is a default: you set it in
[«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule).

- **The sync**, every 15 minutes by default: the running services read from their panels — their usage, and what you
  changed there by hand: traffic, end, and on 3X-UI the device limit, which the next extra then builds on (a renewal
  brings its plan's) — and a username and password where the panel gives them; a panel whose last contact failed is left
  alone ten minutes ([Servers](Servers.md#health)).
- **Renewal** — the customer renews a service on its own plan — or onto another of its server
  ([another plan](#renewing-on-another-plan)) — at its price today, in the bot or on the website, an ended
  one too — a running one, once its period in use nears its end if the shop holds it back till then («آستانه مجاز
  تمدید»; a service that never ends has no end to near, so only a traffic percent can hold it back) —, replacing a
  renewal ahead of it ([renewals](#renewals)), by one of
  the shop's renewal methods: the days left carried over and the traffic left by the shop's rule («افزایش روز و حجم»), the
  traffic counted afresh («ریست حجم + افزایش روز»), or the term started again with the traffic carried («ریست زمان +
  انتقال حجم») ([Bot settings](Bot-Settings.md#renewal)). Each brings its plan's device limit, the extra devices bought
  for the period before gone with it ([Plans](Plans.md#devices-and-renewals)). On a server that sells packages, the
  plan's package bought again ([above](#a-service-on-a-server-that-sells-packages)).
- **«حجم، زمان و کاربر اضافه»** — the customer buys more traffic, more days or more devices for a service, each on its
  own, in the bot or on the website, at its plan's prices or the shop's (off until you turn it on,
  [Bot settings](Bot-Settings.md#extra-traffic-time-and-devices)). Traffic brings a service whose traffic ran out back. Days for one
  whose time ran out start its term again from its next connection. Devices last until the period in use ends. One
  ended on both counts needs a renewal. On a server that sells packages, days alone, where its panel adds them.
- **«تمدید خودکار»** — the customer's switch: the wallet renews the service days before its end; a wallet short of it is
  told once a window and tried again until it can pay. Not on a plan whose term is shorter than those days — an hourly
  plan's: a renewal adds the plan's term, and a shorter one would leave the service due again at once —, and never for
  a service without a plan (added by its link, or built: [Custom services](Custom-Services.md#renewing-a-built-service))
  until a renewal on a plan gives it one; nor on a plan taken out of renewals («در تمدید» off: its customer is reminded
  of the end instead, [Plans](Plans.md#where-it-is-sold)), nor for a service that holds a renewal ahead
  ([renewals](#renewals)), nor — while it lasts — on a plan priced in a currency whose rate is not usable: nothing is
  charged, the switch is not offered meanwhile, and its customer is reminded of the end instead; renewed once the rate is
  back, if still due ([Exchange rates](Exchange-Rates.md#while-a-currency-cannot-be-used)). A service bought
  at a first-purchase price renews at the plan's price, as any; an agent's or a colleague's at the plan's agent price —
  and only a price within the wallet's least and most amount: one outside them is renewed by hand, its customer reminded
  of its end ([Payment methods](Payment-Methods.md#the-least-and-most-amount)). On a server that sells packages, only
  while its plan's package there still renews it. The service's dialog shows the switch as the customer left it,
  whether it renews then or not.
- **Pay as you go** — every minute by default, the «پرداخت به ازای مصرف» services of every shop read from their panels and
  charged to their customers' wallets, then switched off or on again by the balance; and, every 5 minutes, the ended
  months gathered into their orders and the services off for too long deleted, where the shop asked for that
  ([Pay as you go](Pay-As-You-Go.md#how-usage-is-charged)).
- **The next period** — a running service renewed before its end goes on with the paid period: when it ends, the plan's
  device limit takes over and — with the traffic not carried — what is left of the old traffic goes and the new
  period's begins. A renewal before then replaces the one queued ([renewals](#renewals)). The dialog's «دوره بعدی» shows the traffic part; «کاربر هم‌زمان» says from when the plan's device
  limit holds («از …: ۱ کاربر») while it differs from the one now — also for a renewal whose traffic counted at once.
- **A stopped server's services** — every minute by default, those of a server whose services you stopped are switched off
  on its panel, or on again once you let them run, and their customers told
  ([Servers](Servers.md#stopping-its-services)).
- **«یادآوری»** — a service near its end, or near its traffic's end, is told once while it stays there (both off until
  switched on, [Bot settings](Bot-Settings.md#reminders)). A free test never is, nor a service stopped with its server.
- **The automatic removal**, every 15 minutes by default, after the sync, in every shop that has ended services or tests
  — a stopped agent's too —, by each shop's rules, quietly (the customer not told; the report group's «حذف سرویس‌ها»
  lists the ended services each run removed, in one report): a service that ended — its time or traffic ran out, or its
  panel no longer has it — is removed from its panel and the shop «فاصله حذف» hours after it ended, while the shop's
  «حذف خودکار سرویس‌های منقضی‌شده» is on (off until switched on, [Bot settings](Bot-Settings.md#ended-services)); the
  orders that sold it keep their record. A free test that ended goes after the shop's own grace, and one never connected
  after its days ([Test accounts](Test-Accounts.md#the-clean-up)). When a service ended is the deadline it passed, else
  when its panel said its traffic was used up or its client gone; one that runs again starts afresh. Each is read from
  its panel again first, so one renewed, extended or connected to since the sync stays. One switched off here is left
  for you, and one with an order about it still open — a renewal waiting for its receipt, a delivery waiting for
  support's retry — waits for it. So does one whose server is closed to renewals or stopped: its hours count from when its
  customer can renew again. A run takes at most 100 of each rule in a shop, the oldest first; the rest wait for
  the next. The bot's service screen and the shop's website tell the customer when an ended service goes.

## Watch out for

- **«حذف سرویس» leaves no trace** and cannot be undone; the customer of a running service is told. To stop a service
  for a while, switch it off; its days go on meanwhile. To stop a whole server's with their days kept, see
  [«توقف سرویس‌ها»](Servers.md#stopping-its-services).
- **No service may end after 17 January 2038 («۲۸ دی ۱۴۱۶»)**, the last day the shop can keep. A purchase, a renewal,
  extra days or days you give that would end one later are refused before anything is charged or sent to a panel: «تاریخ
  پایان سرویس نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد؛ مدت کوتاه‌تری انتخاب کنید.» A new service is judged as if it connected
  at once. Extra days are offered only as far as that day; a server's or the mass gift's days pass such a service by;
  «تمدید خودکار» does not renew it — its customer is reminded of its end instead.
- **A service the automatic removal takes is gone for good** too: its customer can no longer renew it, and a new
  purchase gets a new link to add to their app. Set «فاصله حذف» with that in mind — long enough for a customer to come
  back and renew.
- **A client left on its panel keeps working** until you remove it there.
- **A service handed on keeps its link, configs and username and password**: devices the previous customer added them to
  still connect. The new customer cuts them off with «تغییر لینک» on the service's screen in the bot, where its panel
  can.
- **«غیرفعال» is yours, «منقضی‌شده» the panel's**: a switched-off service is switched on here; an ended one is renewed.
- **The subscriptions list shows the open shop's services**: an agent's customers' services on your servers are in their
  shop.

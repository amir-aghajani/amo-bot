[فارسی](fa/Telegram-Group.md)

# Report group

A Telegram supergroup with topics where the shop reports to its admins — a topic for each kind of report, with buttons to
act on them —, so support works from Telegram as well as from the panel. Every shop has its own: the main bot's, and
each agent's bot's. It is set up from «تنظیمات ربات › گروه گزارش‌ها».

## Connecting it

1. In Telegram, make a group (or take an empty one) and turn **Topics** on in its settings.
2. On the screen, «ساخت لینک اتصال», then «افزودن ربات به گروه»: Telegram asks which group, and adds the bot as an admin
   that may manage topics («مدیریت تاپیک‌ها»).
3. The screen sees the group connect — the bot makes every topic itself, each with a first message saying what it is
   for.

The link works once, for an hour; «لینک تازه» replaces it. **When the link does not open in Telegram** («لینک در تلگرام
باز نشد؟»): make the bot an admin of the group yourself, with «مدیریت تاپیک‌ها», and send the command the screen shows
(`/start@<bot> reports_<code>`, «کپی پیام اتصال») in the group. The link needs the bot's @username: on a fresh shop, press
«بررسی توکن» under «تنظیمات پنل › ربات تلگرام» and save first; an agent's bot has its own once the agent hands it over
(its token sent in the main bot, «نمایندگی» › «ربات من»).

A group that will not do is refused, in the group and on the screen, with why: topics off, the bot not an admin, or
without the right to manage topics. The refusal spends the link — everyone in that group could read it —: once the
group is put right, make a new one.

**Connected**, the screen shows the group, any problem it has now (the bot removed or demoted — fix it, then «بررسی
دوباره»), the reports waiting to be sent, each topic, and:

- **«پیام تست»** — a test message in every topic that is on.
- **«بررسی دوباره»** — checks the bot's rights again, and makes any topic missing.
- **«اتصال گروه دیگر»** — the connect steps again; the reports then go to the new group.
- **«قطع اتصال»** — asks first: no more reports, those waiting are dropped; the bot stays in the group with its messages
  (remove it from Telegram if you like).

## The topics

| Topic | What it hears |
|---|---|
| «خریدها» | A service sold and delivered: the customer, the plan, the location, the service, the amount and the way it was paid, the referrer's commission, the [gifts that came with it](Purchase-Gifts.md) («🎁 هدیه: …»); a service a customer added to their account by its link: the customer, the service and its location ([Services added by their link](Service-Claims.md#who-gets-it)); a service handed to another customer: from whom, to whom, the service, its location, and whether its customer or support did it ([Services](Services.md#handing-a-service-to-another-customer)); under an order support made by hand, «🎧 ثبت دستی توسط پشتیبانی» and how it was paid ([Orders and payments](Orders-And-Payments.md)); in the main bot's group, a purchase from a server delivering «لینک اشتراک و کانفیگ» whose panel gave no configs says so, under «⚠️» ([what customers get](Servers.md#what-customers-get)); the nightly draw's result; and a prize of the wheel or the draw whose server gave no answer («⏳»), then what was found («✅» it was there, «⚠️» it was not: [a spin](Gift-Codes-And-Lucky-Wheel.md#a-spin)) |
| «تمدیدها» | A renewal — by which method, unless «افزایش روز و حجم» — and the new end; onto another plan, «🔀 پلن: A ← B» (A the plan left); each renewal it replaced before its period began, «↪️ جایگزین تمدید #12 · plan · term — مبلغش برنگشت» (that last words only for one that had a price) ([Services](Services.md#renewals)); the gifts it brought («🎁 هدیه: …»); extra traffic, time or devices bought for a service («حجم، زمان و کاربر اضافه»), and what the service has now |
| «اکانت‌های تست» | A free test taken — on the bot, the website or the mini app: the customer, the service, its location, its traffic and end, and how many tests the customer has taken in the shop ([Test accounts](Test-Accounts.md#what-a-test-is)) |
| «حذف سرویس‌ها» | A service support deleted («🗑»): the customer, the service and its plan («اکانت تست» for a test), its location, the traffic and time it still had (or that its panel had lost it already), who of support and their note, a client left on its panel when «حذف فقط از فروشگاه» was chosen, and «💰 بازگشت به کیف پول مشتری: …» when money went back with it ([Services](Services.md#money-back-with-a-delete)); a purchase's service a refund took back, with its order ([Services](Services.md#a-services-dialog)); and the ended services «حذف خودکار سرویس‌های منقضی‌شده» removed («🧹»), one report a run: each by its client, customer and location, as many as fit a message, then how many more. A test the clean-up removes is not reported — its taking was. A «پرداخت به ازای مصرف» service says what it used and cost in all in place of what was left — one its customer deleted («مشتری سرویسش را حذف کرد»), one support did, one removed for being off too long («سرویس خاموش‌مانده به‌خاطر موجودی حذف شد»), one whose client was gone from its panel («🧹») ([Pay as you go](Pay-As-You-Go.md#deleting-one)) |
| «شارژ کیف پول» | A wallet top-up, and the balance; money one customer sent another («انتقال موجودی»), with both balances; an online payment that came after its order closed, its amount gone to the customer's wallet («💳 پرداخت آنلاین پس از بسته شدن سفارش»); a renewal paid but not delivered because another renewal of the service came first, which its checkout had not shown — «♻️ تمدید انجام نشد؛ مبلغ به کیف پول رفت» with the amount, the method and the balance, or «♻️ تمدید رایگان انجام نشد» ([Orders and payments](Orders-And-Payments.md#a-renewal-not-delivered)) |
| «رسیدها» | A copy of each card receipt with what it pays for and the card it was shown («🏦 کارت: …», or «🏦 کارت در پیوی پشتیبانی داده شد» for one taken in support's private chat), «✅ تایید» and «❌ رد»; then its verdict as a reply to it; receipts support dismissed at once («🗑»): how many, and support's note; and the bank deposits (an SMS ForApp forwarded, or one Rikhtam reported) that approved nothing while «تایید خودکار واریز» is on — «💰 واریز بدون پرداخت», «⚠️ واریز با چند پرداخت هم‌مبلغ» ([Payment methods](Payment-Methods.md#confirmed-by-the-banks-sms)) |
| «کاربران جدید» | A newcomer, and who brought them; a referrer whose referrals look made up ([Referrals](Referrals.md)) |
| «خطاها» | What waits for a person: a delivery that failed, a payment held for support, a server or a rate source that stopped answering, a scheduled task that breaks ([report by report](#the-errors-topic)) |
| «نمایندگی» | The main bot's group alone: a request to become an agent — or an agent's to renew their agency («🔄», with their bot and its end) — with its buttons, then the verdict; a purchase of traffic; an agent's selling suspended («⛔️», with why and what opens it again) and opened again («✅») ([Agency](Agency.md)) |
| «تیکت‌ها» | A ticket opened, then every later message, its closing, opening again and rating — [Support tickets](Support-Tickets.md#from-the-report-group) |
| «نظرات» | A review written on the website: its number, name, stars, where they use the service from, who wrote it, the words — no buttons: it is decided on the panel's «نظرات» ([Reviews](Reviews.md)) |
| «پشتیبان‌گیری» | The shop's backup, as a file, once a day by default: in the main bot's group the whole installation's — every shop, the servers, the agents —, in an agent's group its own shop's; with what it is of, the date, its size and rows, and where it is restored. One larger than Telegram takes from a bot (50 MB) is said in a line instead, to download from the panel. It is sent at its time, apart from the queue below ([Backups](Backups.md#in-the-report-group)) |
| «گزارش روزانه» | The shop's day before in figures, once a day from the hour you set ([below](#the-daily-report)) |

«بخش‌های گزارش», on the same screen, has a switch for each (all on) — «پشتیبان‌گیری»'s is on «تنظیمات پنل ›
پشتیبان‌گیری» too. A topic switched off sends nothing, and its topic stays in the group.

**A payment asked in another currency** — NOWPayments' dollars ([Orders and
payments](Orders-And-Payments.md#a-payment-in-another-currency)) — is said by what it was worth, its sum beside it: «💳
مبلغ: ۳۰۰٬۰۰۰ تومان (3.00 USD) · NOWPayments» in a sale or a renewal, «💰 …» for money gone to the wallet. Where support
may act on it — a payment held for support, money besides its order, a transaction id not asked — both are said,
«💳 مبلغ: ارزش ۳۰۰٬۰۰۰ تومان (3.00 USD)؛ سفارش ۵۰۰٬۰۰۰ تومان · NOWPayments»: what came in is what to give back by hand,
never the order's Toman.

### The errors topic

«خطاها», in every shop's group:

- **A paid order whose delivery failed** — whose it is, why, and «🔁 تلاش دوباره برای تحویل». In your group the reason has
  the panel's own words; an agent's group reads a plain summary.
- **«🎁 هدیه سفارش #… داده نشد»** — a gift given up on after three days: give it with «دوباره بده» on its order
  ([Gifts with a purchase](Purchase-Gifts.md#giving-a-gift-again)).
- **«⚠️ پرداخت آنلاین برای بررسی پشتیبانی نگه داشته شد»** — an online payment the shop would not settle by itself, said
  once: the customer, what it pays for, the amount, the method, its id at the gateway, why, and what the gateway said —
  and who asked, when support's «استعلام از درگاه» found it. The report says what to do for its case: while the order is
  open it takes no other payment and is never cancelled by itself, so give the customer what is theirs by hand first and
  press «لغو پرداخت» after, which closes the order too; after the order closed, look in the gateway's panel before «لغو
  پرداخت»; opened under a merchant code or key changed since, look it up there under the old one ([Payment
  methods](Payment-Methods.md#a-payment-held-for-you)). It names the place to look: the gateway's panel, for Telegram
  Stars the bot's Star transactions in Telegram, and for a coin sent to [your own
  wallet](Payment-Methods.md#what-is-held-for-you) its network and that wallet. For such a coin it says the exact amount
  asked («🪙 مقدار دقیقی که باید می‌رسید»), the address, the hashes given, and what arrived, what that is worth today,
  when and by which transaction («📦 آنچه رسیده است»). A transfer [sent after the payment's
  time](Payment-Methods.md#money-that-comes-late) is said to be so, whatever the payment is held for: what is due is its
  worth today, not the payment's sum, and the report says how to work it out; one held for that very reason has both
  worths («💱 ارزش آن: هنگام باز شدن پرداخت … · حالا …»). **A hash does not say who sent the coin**: make sure it is this customer's before
  you give anything. «⛔️ همین واریز پیش‌تر پرداخت #… را هم نگه داشته است …» means that the same transfer was named on
  another payment too: give it once.
- **«⚠️ درگاه نتیجه پرداخت آنلاین را نگفت»** — a payment closed without the shop learning whether it was paid, with the
  last error: look it up in the gateway's panel, and if it was paid press «استعلام از درگاه» once the gateway answers.
  For Telegram Stars it is «⚠️ تلگرام نتیجه پرداخت با ستاره را نگفت», and for a coin sent to your own wallet «⚠️ نتیجه
  پرداخت آنلاین از شبکه گرفته نشد»: look in the wallet, and give the transfer's hash with «ثبت هش تراکنش» if it is
  there. The first five of a method a day; the rest have the same note on «پرداخت‌ها».
- **«⚠️ شماره تراکنش پرداخت آنلاین از درگاه پرسیده نشد»** — a transaction id the shop will not ask the gateway about
  again, with the id («🔢 شماره تراکنش»), why, and where it came from: look it up in the gateway's panel, and give it
  with «ثبت شماره تراکنش» where the gateway takes it. For a coin sent to your own wallet it is «⚠️ هش تراکنش پرداخت
  آنلاین از شبکه پرسیده نشد», given with «ثبت هش تراکنش». Three a payment a day at most ([Payment
  methods](Payment-Methods.md#every-online-gateway)).
- **«⚠️ پول دیگری روی پرداخت آنلاین تسویه‌شده»** — a second payment of one NOWPayments invoice, or of one order in
  Telegram Stars; for a coin sent to your own wallet it is «⚠️ پول بیشتری روی پرداخت آنلاین تسویه‌شده», more than the sum
  in the transfer that paid it, or another transfer. The shop neither settles nor holds it; check it at the gateway (for
  Stars, in the bot's transactions in Telegram; for a coin, in your wallet) and give the customer what is theirs by hand
  ([NOWPayments](Payment-Methods.md#nowpayments), [Telegram Stars](Payment-Methods.md#telegram-stars)) — of a coin, what
  the part beyond the sum is worth today. For a coin, a whole second sum is always reported, and small transfers four
  times a payment at the most, since anyone may send them to a public address: the last says there will be no more («🔕
  …»).
- **«⚠️ خبر تازه از پول پرداختی که پشتیبانی لغو کرده بود»** — a gateway, or Telegram for Stars, says something new of the
  money of a payment that was held for support and that support cancelled. The cancel stands, and the customer is told
  nothing: check it there, and if the money is with you and the customer never had what is theirs, give it by hand.
- **«⚠️ واریز پرداخت نگه‌داشته‌شده رسید»** — a coin sent to your own wallet came for a payment that support already has:
  nothing is settled by itself. Look at the payment again before you give or refuse anything ([Payment
  methods](Payment-Methods.md#what-is-held-for-you)). One support had cancelled is back in the «نگه داشته شده» list, and
  the report says so: press «لغو پرداخت» again once you have looked.

In the main bot's group alone:

- **A server's panel** that stopped answering («🔴») and answers again («🟢»).
- **«🧹 شاید کلاینتی روی پنل سرور «…» مانده باشد»** — a client a sale, a free test or a move, in any shop, may have left on
  the panel: made without the shop knowing it, not taken back, or another client by the same name. The report names it
  and says what to do: for an order, its retry looks for the client and hands it over; else delete it on the panel if it
  is nobody's service.
- **«⚠️ کلاینت سرویس … پیدا نمی‌شود»** — a move of the service was cut short, and its client is on neither server: its
  customer has nothing that works. Told once; the service waits for you to rescue it or give its money back
  ([Servers](Servers.md#moving-its-services)).
- **A move of a server's services** starting («🚚») and ending — done («✅»), stopped because the target could take no more
  («⛔️»), or cancelled («⏹») — with its numbers ([Servers](Servers.md#moving-its-services)).
- **A scheduled task that breaks** («🔴 کار زمان‌بندی‌شده «…» با خطا روبه‌رو شد»), in any shop — told once, however many
  runs it fails, and once more when it runs clean in every shop again («🟢»). What went wrong is in the
  [log](Running-In-Production.md#health-and-logs), never in the group.
- **The exchange rates** — a rate too old («🔴 نرخ «…» به‌روز نیست») and fresh again («🟢»), a new rate held past the spike
  bound («⚠️»), a first rate waiting for you («🆕»), a source failing three readings in a row («🔴 منبع نرخ «…» جواب
  نمی‌دهد») and answering again («🟢») ([Exchange rates](Exchange-Rates.md#alerts-in-the-report-group)).

### The daily report

Once a day, from «ساعت گزارش روزانه» (under its switch; 00:00, just after midnight, unless you set another time — any
hour and minute; it goes at the first run of «گزارش روزانه» from then, every 10 minutes by default — a time late in the
day (23:55) still sends after midnight, at the first run after it), the «گزارش روزانه» topic gets the day that ended —
its calendar day on the shop's clock, midnight to midnight even on a day the clock moves; its figures are the
dashboard's for that day:

- **«درآمد»** — money that came in: card and online payments, top-ups among them, as the dashboard counts it — a payment
  asked in another currency counting what it was worth —; against
  the day before («📈 ۱۸٪ بیشتر از روز قبل (…)», «کمتر از ۱٪» for a change that rounds to none, «➖ هم‌اندازه روز قبل»
  for the same amount alone), and by payment method (the four largest, then «سایر»). A purchase paid from the wallet
  is no income — its money came in with the top-up —, so it is in the sales and not here: the two never add up.
- **«فروش»** — the orders paid that day, by kind: purchases, renewals, extra traffic, time and devices, top-ups and, in
  the main bot's group, agents' traffic — how many and their amount. An order counts the day its payment was accepted
  (a receipt approved the next morning, on that morning); one refunded since counts for nothing, one part of which went
  back with its service's delete counts what it kept (given back in full, a sale of 0 Toman), and a service given free —
  a prize, a referral's gift, support's free order — is no sale, here or below.
- **«پرفروش‌ترین پلن‌ها»** — the five plans sold most in purchases and renewals, with their amount («سرویس دلخواه یا پلن
  حذف‌شده» for services customers built and plans deleted since), and the three servers sold on most.
- **«پرداخت به ازای مصرف»** — on a day it charged anyone: the traffic used, what it took from the wallets and how many
  customers' («📶»); in the main bot's group, the agents' shops' together, a line of its own; in an agent's, the traffic
  it drew from theirs. It is in neither the income nor the sales: the money came in with the top-ups, and the month's
  order, which gathers the same charges, is left out of the sales.
- New customers, buyers and free tests of the day; the services running now; what waits on you now — receipts to
  review, stuck orders, open tickets, reviews.
- **«فروش نماینده‌ها»** — in the main bot's group alone: what each agent's bot sold its own customers that day, its
  orders and their amount, the most money first (up to ten named — fewer when long names would pass what Telegram takes
  in a message —, then how many more). An agent's group gets its own shop's day alone, with its traffic left.

Should the report still be too long for one message, the plans, the servers and the payment methods are cut short too;
the income and the sales lines never are.

A day with nothing sold says «💤 در این روز فروشی ثبت نشد.» — even when money came in, which «درآمد» still shows. The
report goes once: after a stop it comes at the next run, for the last day that ended — never the days missed. Its task,
«گزارش روزانه» in «زمان‌بندی کارها», looks every 10 minutes by default whether the time has come; a time late in the day
whose next run falls after midnight is still sent then, if that run comes within an hour of it (or the task's interval,
when longer) plus 5 minutes — an hour the clock repeats that night not counted; missed past midnight by more, that report
is not sent ([the task
schedule](Running-In-Production.md#the-task-schedule)). In the bot the hour is set on «🧵 بخش‌های گزارش» while the topic
is on.

### Who reads it

**Everyone in the group reads every report**, admin or not: customers' names, Telegram ids and phone numbers, their
balances and orders, the receipts' pictures, the daily figures — and can download the backup. Keep the group to people you
would show the panel to.

What no post carries: a service's username and password, the configs of a service, a password, a token or a gateway's key,
and your panel login. Who of support did something — handed a service on, dismissed receipts, made an order by hand, began
moving a server's services, asked a gateway about a payment that was then held («🎧 استعلام توسط پشتیبانی») — is said as
«🎧 توسط پشتیبانی» and, for an admin or an agent, their name after it; what you did carries no name.

## Acting from the group

The buttons and replies work for **whoever manages the shop from its bot** alone — the bot's admins (customers given the
role on «کاربران»), your Telegram account linked as the owner in the main bot's group, and the agent in their own bot's —,
recognised by the Telegram account that pressed; being in the group is not enough
([Customers](Customers.md#the-bots-admins)). Anyone else, or anyone banned, is told so in a popup, and nothing changes.
They do what the panel does — the same rules, the customer told the same way, whoever decided first standing; a decision
made elsewhere takes the buttons off. The group keeps its own rules for them, below; in the bot's private chat the same
admins manage much more, with the owner's access in the main bot
([Managing the shop from the bot](Bot-Management.md#the-shops-admins)).

- **A receipt** — «✅ تایید» approves it and delivers the order; a delivery that fails says why in a popup, and «خطاها»
  hears it with its retry. «❌ رد» offers «❌ رد بدون توضیح», «✍️ رد با نوشتن دلیل» and «⬅️ بازگشت»: with a reason, the bot
  asks under the receipt, and your **reply to that question** (words, 300 characters at most) is the customer's reason.
  An admin never approves their own payment: another admin does. A picture sent for another payment too is said on the
  report with that payment's number, and «✅ تایید» — on the first one's report as well, sent before the second came —
  says it in a popup and asks again: «✅ با وجود رسید تکراری تایید شود»
  ([receipts](Orders-And-Payments.md#receipts)).
- **A failed delivery** — «🔁 تلاش دوباره برای تحویل» delivers it again; failing again, the popup says why, and the new
  report takes the button over. A delivery that works later, from anywhere, is said under the failure.
- **An agency request** (the main bot's group) — «✅ تایید» offers a button per level and approves with the program's
  credit; «❌ رد» rejects it, without a note. An admin never approves their own request. An approval the shop refuses
  as the request stands — the agency would end after 17 January 2038 («۲۸ دی ۱۴۱۶»), say — says why in a popup and
  keeps the request's buttons, for another try once the program's terms are put right. Under a renewal request («🔄
  درخواست تمدید نمایندگی»), «✅ تایید» asks no level: it moves the agent's end on by the program's «مدت نمایندگی» at
  once («✅ نمایندگی تمدید شد تا …»); with no term in the program, or no end left to move on, the popup says so and the
  buttons stay, for the panel's «نمایندگان» to give an end ([Agency](Agency.md#renewing-an-agency)).
- **A ticket** — your reply to any of a ticket's reports, in words or a photo with a caption, is the answer; «🔒 بستن
  تیکت» closes it ([Support tickets](Support-Tickets.md#from-the-report-group)).
- **A customer** — see below.

### A customer's card

«⚙️ مدیریت کاربر», under every report about a customer — a newcomer, a purchase, a renewal, a top-up, a receipt, a test,
a service claimed, handed on or deleted, a failed delivery, a held payment, a ticket, a review, an agency request, a
referral alert —, posts the customer's card under it. A report about two — money or a service handed from one customer
to another — has one for each, saying whose («⚙️ مدیریت فرستنده» / «⚙️ مدیریت گیرنده», «⚙️ مدیریت مالک قبلی» /
«⚙️ مدیریت مالک جدید»). It stays when the report's other buttons go: a receipt decided, a ticket closed, a delivery
retried. For anyone else, write `/manage` and who in the group, in any topic: their Telegram id
(`/manage 123456789`), their username (`/manage @ali`) or their number in the shop (`/manage #12`), in Persian or Latin
digits. It does from the group what the panel's customer page does ([A customer's page](Customers.md#a-customers-page)).

**The front** says who they are: their phone, since when and when last seen, their wallet, their services (running, of
all) and paid orders, their own discount, their role, whether they are banned (and whether they blocked the bot), their
groups and who brought them. Its buttons open the card's sections — each rewrites the card in place, with «⬅️ بازگشت»
back to the front:

- **«🛍 سرویس‌ها»** — their services, newest first, eight a page: its state (🟢 running, 🔴 ended, ⏸ switched off, ⚫️ gone
  from its panel), the client's name, the plan, the server and its end («(حجم تمام شده)» in place of the days left once
  its traffic ran out before its date). A service opens with its usage, end, devices and link — on a server that
  delivers configs, how many were read last («📄 کانفیگ: ۳ عدد», or «هنوز خوانده نشده»), the configs themselves being the
  customer's; never a username or password, which no post of the group carries, whatever the server delivers —, and what
  its state allows ([A service's dialog](Services.md#a-services-dialog)): «🔄 همگام‌سازی»; «➕ زمان و حجم» — 7 or 30 days,
  10 or 50 GB (days alone on a server that sells packages, where its panel adds them), or «✍️ مقدار دلخواه» (reply «30
  10» for 30 days and 10 GB) —, asked first, the customer told, and given once: its «✔️ بله» pressed twice, or by two
  admins, says it was done already (in an agent's shop, their traffic is drawn once); «⏸ غیرفعال» (asked first) / «▶️
  فعال»; «🗑 حذف», asked first: the client goes off its panel too. With money paid for its current period, the question
  shows what would go back to the customer's wallet — what was paid, «حجم پرداختی باقی‌مانده» and «زمان پرداختی
  باقی‌مانده», «سهم برگشتی» with the rule, the fee, each counted order's line (its share left of its amount, and what
  that is worth), the amount (with why, when it is 0) and «🕘 آخرین خواندن مصرف» — and offers «🗑 حذف و بازگشت ۵۰٬۰۰۰
  تومان به کیف پول» and «🗑 حذف بدون بازگشت وجه», which delete at once, or «✏️ مبلغ دیگر»: reply with the amount — «۵۰
  هزار تومان» too —, up to what was paid, and the card asks once more with it, «✔️ بله». An amount chosen from a
  breakdown that changed since is refused in a popup and the choice shown afresh; for a service that ended, or with
  nothing paid, the delete is asked with a line saying why nothing goes back ([money back with a
  delete](Services.md#money-back-with-a-delete)). While an order of the service is open, the service says which one
  holds its delete.
- **«👛 کیف پول»** — the balance, an agent's credit, the ledger's latest five lines and who wrote them. «➕ افزایش
  موجودی» / «➖ کاهش موجودی» ask for the amount — any digits, «۵۰ هزار تومان» too — and, on a second line, a note the
  customer reads in their wallet's history ([The wallet](Customers.md#the-wallet)); a decrease that would leave the
  balance below zero is asked first — the debt it leaves («موجودی بعد از آن: … تومان بدهی»), «✅ تایید» / «⬅️ انصراف» —
  and written once, however often «تایید» is pressed.
- **«💳 روش‌های پرداخت»** — where support spots a fake receipt: how old their account is, and each payment method but the
  wallet with whether it is offered to them now — 🟢 روشن, ⏸ خاموش, ⏳ حساب جوان‌تر از ۳۰ روز, 🚫 مسدود, ✅ مجاز — and
  their rule's note. A method opens its rule, why and who set it when, and «✅ مجاز» (its allow list: offered even while
  it is off or their account is young), «🚫 مسدود» (its block list: never offered, nothing of theirs approved by itself)
  — asked first: «✍️ با توضیح» asks why in a reply, «🚫 بدون توضیح» blocks at once — and «↩️ پیش‌فرض», off both lists.
  Taking a customer off the block list («✅ مجاز» or «↩️ پیش‌فرض» on a blocked method) asks first too, with why they
  were blocked — «✔️ بله» —, as the panel does. Buttons drawn before another admin changed the rule never undo it
  unseen: the method is shown as it stands now. Your own account, an agent's, the agent's own account in their bot
  and a Telegram account linked as the owner are shown read only
  ([who may use a method](Payment-Methods.md#who-may-use-a-method)).
- **«➕ سرویس دستی»** — a service made for them, as the panel's «افزودن سفارش» makes one: a plan (those that can be
  delivered now), a server, how it is paid — «🎁 رایگان», «👛 از کیف پول» or «💵 پرداخت بیرون از فروشگاه» at the plan's
  price, or «✍️ مبلغ دیگر» —, then the summary and «✔️ بله، ساخته شود». It is delivered at once and the customer told; a
  delivery that fails waits for its retry in «خطاها». «بله» pressed twice makes one order
  ([Orders support makes](Orders-And-Payments.md#orders-support-makes)).
- **«🏷 تخفیف»** — their own discount: «بدون تخفیف» or 5% to 50% at a press, or «✍️ درصد دیگر»
  ([A customer's own discount](Discounts.md#a-customers-own-discount)).
- **«👥 گروه‌ها»** — a switch per customer group, ✅ for the groups they are in, «همکار» beside a group with agent
  prices; each press puts them in or takes them out at once — as the switch showed it, so a double tap, or two admins
  at once, leaves it so ([Groups](Customers.md#groups)). The front lists the first groups that fit, then how many more.
- **«🧾 سوابق»** — their latest ten orders, payments and tickets, and their referrals — who brought them, whom they
  brought and who of those bought, the commission it earned them —, each with its total. The purchases' total leaves
  wallet top-ups out and counts each order at what it kept — less what a service's delete gave back —, as loyalty and
  the daily report do; the payments' total leaves the wallet's own payments out — money is counted once — and counts
  what each was worth. A payment asked in another currency reads «ارزش ۳۰۰٬۰۰۰ تومان (3.00 USD)؛ سفارش ۵۰۰٬۰۰۰ تومان».
- **«🔐 ورود به سایت»** — how they sign in to the website: Telegram, email, a password, Google, two-factor, the devices
  signed in. «🔓 خاموش کردن ورود دو مرحله‌ای» (they are told) and «🚪 خروج از همه دستگاه‌ها» (nobody is told), each asked
  first.
- **«🎖 مدیر ربات شود» / «🎖 برداشتن نقش مدیر»** — the bot's admin role, and **«⛔️ مسدود شود» / «✅ رفع مسدودی»** — a
  ban, each asked again first — making an admin says what the role hands over (the shop's management from the bot),
  its yes red ([the bot's admins](Customers.md#the-bots-admins), [Banning](Customers.md#banning)).
- **«✉️ ارسال پیام»** — the bot asks for the message; your reply to it is sent to the customer from support, as the
  panel's «ارسال پیام» sends it ([Writing to a customer](Customers.md#writing-to-a-customer)), the front comes back,
  and what came of it is said under your reply — «✅ پیام در تلگرام به او رسید.», sent by email instead, or that they
  blocked the bot. On every card but your own.
- **«💬 باز کردن پیوی»** — opens your own private chat with them in Telegram, to write to them yourself: by their
  @username, else by their Telegram id. Telegram may refuse the id link as a plain bad request — a customer whose
  privacy settings forbid it, or one Telegram does not know —; the card then comes once more, without the button — their
  name on the card still opens their profile where Telegram allows it. On an agent's card too, which you only read, as
  it changes nothing; not for a customer without Telegram (one who signed up on the website or by SMS alone), nor on
  your own card.
- **«📱 معاف از شماره» / «📱 لغو معافیت شماره»** — excuses them from the phone number the bot asks for, or ends that,
  at a press: as the button named it, so a double tap leaves it so. The front's mobile line says «بدون نیاز به شماره»
  while it holds. No admin's card has it: the rule never asks them
  ([Excused from the phone number](Customers.md#excused-from-the-phone-number)).
- **«🔄 تازه‌سازی»** — the front again, as the account now stands.

**Typed answers** — an amount, a percent, days and traffic, a message's text — are asked by the bot in a message under
the card, naming the admin who pressed: write the answer as **a reply to that message**. A good answer rewrites the card
and the question goes; a wrong one is told why, and the question stays for another reply. Any bot admin may answer it,
once: a second reply to a question already answered — before it is gone, or by another admin — does nothing and says
so; press the card's button again for another change.

Every press rewrites the card as the account now stands, so whoever reads the group sees the same; the panel shows the
change as well, and the log keeps who made it. From the group an admin never changes **their own account**, **an
agent's**, nor an account linked as the owner or the agent's own account in their bot — the card shows them with «🔒»
and why, and only what reads: services, wallet, payment methods, history, website sign-in —, never bans an admin (take the role first), puts one in a «همکار» group, changes an admin's own discount or website
sign-in, or makes an admin of someone with their own discount or in a «همکار» group (take those off first, or make
them an admin from the panel or the bot's management): those are the panel's, and the bot's management's
([Managing the shop from the bot](Bot-Management.md#the-shops-admins)). `/manage` works in the connected report group
alone — written in another group it does nothing — and, like the buttons, for whoever manages the shop from its bot
alone. An agent's group manages that shop's customers only. Once the shop reports to another group, the buttons left in the
former one do nothing and say so. A button pressed late does nothing its message did not ask: «✅ تایید» under a receipt
rejected since leaves it rejected (approve it from the payment's own screen), and a delete, a debit into debt or a level
whose price changed is asked again as it now is.

**Write as yourself**: a message sent anonymously, as the group ("Remain anonymous"), is refused — the bot cannot tell
who wrote it.

**A busy group** never holds up an admin. A chat that sends the bot more than 20 updates in 10 seconds is flooding it,
and what it sends is left unanswered while it keeps on; in the group the bot counts only what is meant for it — a press
of its buttons, a command, a reply to one of its messages —, never the members' talk among themselves.

## Pace

While a group is connected and its topic is on, a report is kept with what it reports — a sale, a receipt and its
verdict, a delivery, a ticket's turn, a server going down or coming back, a newcomer —, in one write: the change is never
kept without its report waiting to go, and a report the database will not keep fails the change with it.

Telegram takes about 20 messages a minute in a group; the shop sends 18 at most — receipts and failed deliveries
first, then the rest, reviews last; within each, the oldest first. A burst of one ticket's messages folds into one report.
The reports go out after each update the bot handles, every minute by the scheduler, and — for what was done in the mini
app, on the website or in the panel, a receipt sent from the mini app among them — as soon as that request's answer is
out, on a host whose PHP can close a request early (PHP-FPM, LiteSpeed; elsewhere they wait for the scheduler).

**Each report is meant to be read once.** While Telegram asks to wait, or the group has a problem, the reports wait and
nothing is lost. What ends the wait:

- a report not sent within a day is given up;
- one Telegram gave no answer for may be in the group already, so it is sent three times at most, not all day: now and then
  you may see one twice;
- one the shop itself fails three times to send (a picture its files would not give) is given up, and one Telegram refuses
  outright is dropped, with a line in the shop's log.

The day and the minute are defaults, set in [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule) — as is how
long a sent report is kept (a week), so a reply to it is still known.

**A picture that cannot go with its report** holds nothing up: the report goes as text, its buttons working as ever,
with a line under it that says why, and the picture is on the panel:

| The picture | The line under the report |
|---|---|
| A receipt whose customer deleted their message, or blocked the bot | «🖼 تصویر کپی نشد؛ در پنل مدیریت دیده می‌شود.» |
| One uploaded on the website or a panel, which Telegram would not take | «🖼 تصویر فرستاده نشد؛ در پنل مدیریت دیده می‌شود.» |
| One gone from the shop's files | «🖼 فایل این تصویر روی سرور پیدا نشد.» |

## Watch out for

- **Nothing reported while no group was connected**, or a topic was off, is sent later.
- **A deleted topic** is made again with its next report; a closed one is opened again.
- **An agent's group** hears its own shop's reports alone — its sales, renewals, top-ups, receipts, newcomers, failed
  deliveries, tickets and reviews, and its own shop's backup —, never a server's, nor the agency's: those are the main
  bot's group's.
- **Everyone in the group can download a backup** ([who reads it](#who-reads-it)): keep the group to your team, or switch
  «پشتیبان‌گیری» off.

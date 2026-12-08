[فارسی](fa/Orders-And-Payments.md)

# Orders and payments

«فروش › سفارش‌ها» and «فروش › پرداخت‌ها», in both panels. An **order** is what a customer buys:

- a service («خرید») — of a plan, or one they built themselves ([Custom services](Custom-Services.md));
- a renewal («تمدید»);
- extra traffic, time or devices for a service they have («حجم اضافه», «زمان اضافه», «کاربر اضافه» —
  [Bot settings](Bot-Settings.md#extra-traffic-time-and-devices));
- a top-up of their wallet («شارژ کیف پول»);
- in the main shop, an agent's traffic («خرید حجم نمایندگی»).

A **payment** is one attempt to pay an order, by one method.

Nothing is ordered until the customer picks a way to pay. The wallet pays at once, and the order is delivered there and
then. A card transfer waits for its receipt and your review. An online gateway's payment
([Payment methods](Payment-Methods.md#every-online-gateway)) is paid on the gateway's page and settles on the gateway's
word alone. An order and its payments move on once, however many people press at the same moment — two tabs, the
report group, the timer —, and only the decision that stood tells the customer.

| Order status | Means |
|---|---|
| «در انتظار پرداخت» | Waiting to be paid — its receipt may be with you |
| «پرداخت‌شده» | Paid; its delivery has not started |
| «در حال ساخت» | Being delivered — the panel is being asked |
| «تکمیل‌شده» | Delivered |
| «ناموفق» | Paid, but its delivery failed: it waits for a retry |
| «لغوشده» | Cancelled — by you, or left unpaid ([below](#what-runs-by-itself)) |
| «بازپرداخت‌شده» | Refunded |

A payment is:

- «در انتظار پرداخت» — no receipt yet (an online one: not paid on its page yet);
- «در انتظار بررسی» — its receipt waits for you;
- «پرداخت‌شده»;
- «ناموفق» — its receipt was rejected, the wallet refused it, or an online gateway's page closed unpaid or would not
  open;
- «لغوشده» or «بازپرداخت‌شده».

## Payments

«پرداخت‌ها»: every payment customers started. The tabs are «همه», **«در انتظار بررسی»** — the receipts to review,
counted beside it and in the menu —, **«نگه داشته شده»** — the online payments [held for you](#a-payment-held-for-support)
and still waiting, counted beside it —, «پرداخت‌شده», «ناموفق» and «در انتظار پرداخت»; cancelled and refunded payments
are under «همه». Search by a payment's or an order's number or by a customer (`#12` is payment 12 alone). Filter by «تاریخ»
(the days it was started), and by a customer from their page. Sort by «مبلغ» or «زمان». The line above the list says how
many of the payments on screen were paid, and their sum.

**A payment's dialog** — «بررسی» on a receipt waiting, «جزئیات» on the rest — shows the receipt («نمایش در اندازه کامل»,
or «دانلود رسید» for one the browser cannot draw) and the payment's facts:

- the customer;
- what it pays for («بابت»): the kind of order, its amount, its plan and its server — a renewal's or an extra's server
  is its service's;
- its order (a link) and the order's service;
- the method and the card;
- the customer's caption;
- when it was started, sent and paid;
- who decided, and why — for an online payment settled by a transaction id support gave, who gave it.

A payment from the wallet, an online one, and support's record of money paid outside the shop have no receipt: the
dialog says so in its place («پرداخت خارج از فروشگاه که پشتیبانی ثبت کرده؛ رسیدی در کار نیست»). An online payment also
shows:

- its gateway, under the method: «درگاه CubePay», «درگاه زرین‌پال», «درگاه اطلس‌پی», «درگاه آبان گیت وی», «درگاه
  آقای پرداخت», «درگاه واریزا», «درگاه بلو پال», «درگاه ریالیت», «درگاه ریختم (ارز دیجیتال)», «درگاه NOWPayments»,
  «درگاه زیبال», «درگاه نکست‌پی», «درگاه بیت‌پی», «درگاه وندار» or «درگاه پی‌پینگ»;
- its id there («شناسه در درگاه»): a CubePay card payment's authority, Zarinpal's authority (then its bank reference
  once paid), AtlasPay's tracking code, AbanGateway's invoice id, AqayePardakht's transaction id, Variza's link, Bluepal's track id, Rialit's token, Rikhtam's
  invoice id, NOWPayments' invoice id (once paid, the id of its payment that was paid), Zibal's track id (then the
  bank's reference), NextPay's transaction id (then Shaparak's reference), BitPay.ir's payment id (then its
  transaction's), Vandar's token (then its transId), or PayPing's payment code (then the paid try's reference);
- while it waits, until when its page takes money («مهلت پرداخت در درگاه»);
- when the gateway was last asked («آخرین استعلام»);
- when it is [held for support](#a-payment-held-for-support), that it is and why.

Then what may be done with it now:

| Operation | Offered | What it does |
|---|---|---|
| «تایید و تحویل» («… شارژ کیف پول», «… افزودن حجم», «… افزودن زمان», «… افزودن کاربر») | A card payment not paid yet, its order still open — with a receipt, or without one («تایید دستی و …») | **At one press.** The order is paid and delivered at once: the service made or renewed, its extra traffic, time or devices added, the wallet charged, or the agent's traffic added. The order's other attempts to pay are cancelled — but not a receipt waiting for review, which stays yours to reject. A referrer's commission is paid, and the customer gets their service or word of it |
| «پیوست واریز ریختم» | What «تایید و تحویل» is offered for, while the shop's Rikhtam is connected ([Payment methods](Payment-Methods.md#through-rikhtam)) — the shop's admins: a receipt waiting for review | Lists the deposits Rikhtam holds that no payment took (the last 20 days, closest sum first; one short of the order's own price marked «کمتر از مبلغ سفارش», never picked); the one picked («پیوست و تایید») is attached to this payment at Rikhtam, which sends it back, and the payment is approved as by «تایید و تحویل» — when the deposit covers the order's own price. The toast gives Rikhtam's word and its fee. Asks for a recent sign-in, as an approval does |
| «رد کردن» | A receipt waiting for review | Asks for a reason the customer reads («دلیل رد کردن»). The payment fails; the order stays open for them to pay again |
| «لغو پرداخت» | Any payment not paid — and an online payment [held after its order closed](#a-payment-held-for-support), nobody's word on it yet | Asks for an optional note. Cancels this payment and — unless something else paid it — its order, with every other attempt to pay it; the customer is told when the order was cancelled. **But while another payment of the order may be the money** — a receipt waiting for review, or a card payment taken in [support's private chat](Bot-Settings.md#card-to-card-payments) —, this payment is cancelled alone: the order and that payment stay for you to decide, and the customer is told nothing. On an online payment [held after its order closed](#a-payment-held-for-support), it cancels nothing: it records that you settled it |
| «یادآوری به مشتری» | A card payment waiting for its receipt, or rejected, its order open | At one press: a reminder with «ارسال رسید» and «پرداخت دوباره» (a rejected one: «پرداخت دوباره» alone; one taken in support's private chat, shown no card: the way there instead of «ارسال رسید»; «پرداخت دوباره» opens the order's checkout, with its discount code while it holds), and until when it may be paid while that is within a day. A reminder is news of the order: its idle time — what «مهلت سفارش پرداخت‌نشده» counts — starts again from it. The toast says whether it reached them |
| «استعلام از درگاه» | An online payment opened on its gateway and not paid — waiting, its page closed, or cancelled (the gateway may still take money on it) —, never one [held for support](#a-payment-held-for-support) | At one press: asks the gateway what came of it, as its callback, the customer's «🔄 بررسی پرداخت» and the scheduler do. Paid, it settles as an approval does — the order delivered, the customer told once —, or, its order closed meanwhile, goes [into the wallet](#money-that-came-after-its-order-closed). Still waiting, nothing changes. Its page closed unpaid, it fails («مهلت پرداخت در درگاه تمام شد»). The toast says which — or, for a gateway asked only with what the customer's return names (BitPay.ir) and no return came, that the gateway could not be asked at all («از درگاه پرسیده نشد: …»), never that nothing was paid. An answer that does not fit the payment holds it, and a gateway that cannot be asked changes nothing: the dialog says so above its operations (the hold's note, «درگاه پرداخت الان جواب نمی‌دهد و چیزی تغییر نکرد؛ …»), and the log says why. One opened under a merchant code or key its method has changed since ([Zibal](Payment-Methods.md#zibal), or [BitPay.ir](Payment-Methods.md#bitpayir) once a transaction id is kept on it) is not asked with the one it has now, and says so in place of that: «این پرداخت با کد مرچنت یا کلید قبلی درگاه باز شده است و با کد یا کلیدی که روش پرداخت الان دارد از درگاه پرسیده نمی‌شود؛ برای استعلام، همان کد یا کلید قبلی را در روش پرداخت برگردانید، یا پرداخت را در پنل درگاه با همان کد یا کلید بررسی کنید.» |
| «ثبت شماره تراکنش» | What «استعلام از درگاه» is offered for, on a gateway that takes a transaction id by hand (BitPay.ir) | Asks for the transaction id the gateway's panel shows for this payment — found there by its invoice number, the payment's own number in the shop — and asks the gateway with it, as the customer's return would have ([Payment methods](Payment-Methods.md#bitpayir)); Persian digits are read as digits. Only the gateway's answer moves the payment, said as «استعلام از درگاه»'s: paid, the order is delivered (or the money goes to the wallet, its order closed), and the payment names who gave the id (the log says so too); paid for another amount or payment, it is held. A gateway out of reach keeps the id on the payment, and the shop asks with it again by itself («… شماره تراکنش روی پرداخت ماند و فروشگاه خودش دوباره از درگاه می‌پرسد …»); one that could not keep it either says so («… شماره تراکنش روی پرداخت نماند؛ کمی بعد دوباره ثبتش کنید.»). On a payment opened under a key its method has changed since, it says what «استعلام از درگاه» says there, then whether the id was kept («… شماره تراکنش روی پرداخت ماند.», «… شماره تراکنش روی پرداخت نماند.»): kept, it is asked with once that key is back. The newest five ids are kept on a payment, a newer one taking the oldest one's place. An id that is not the gateway's is refused under the field |
| «تلاش دوباره برای تحویل» | A paid payment whose order's delivery failed or stalled ([Orders](#orders)) | At one press: the delivery again |
| «بازپرداخت به کیف پول» («بازپرداخت شارژ» for a top-up) | A paid payment whose order is not being delivered right now — never one [gone to the wallet](#money-that-came-after-its-order-closed) | Asks first, with an optional note: [refunds](#refunds) |

An online payment is never approved, rejected or reminded by hand: it has no receipt, and only its gateway's word
settles it. «لغو پرداخت» drops one still waiting, with its order, as it drops any; should the customer pay its page after
all, the money goes to their wallet.

An approval whose delivery failed says why — the panel's words — and the dialog stays open, its retry in reach; the
order waits under «سفارش‌ها» › «نیازمند رسیدگی». A note is 300 characters at most — a refund's 190, since it is the line
the customer reads in their wallet.

**Two decisions at once.** A decision the payment no longer allows — someone decided it a moment ago, here, in the report
group or by the timer — is refused with what happened («این پرداخت تایید شده است.», «سفارش این پرداخت با پرداخت دیگری
پرداخت شده است.»), and the dialog shows the payment as it is now. A receipt rejected or cancelled at the very moment it
is approved — by you, another admin or the review window — stays rejected or cancelled: the approval is refused with
«این پرداخت همین حالا به شکل دیگری تعیین تکلیف شد.».

**«بعدی»** opens the next payment of the list as you see it, so you review receipts one after another: after a decision,
the dialog stays on the decided payment with «بعدی» ready.

**The reminder's outcome**: «یادآوری فرستاده شد», «… با ایمیل فرستاده شد» (to a customer Telegram cannot reach), or
«یادآوری فرستاده نشد» with why — they blocked the bot, Telegram or the mail server was out of reach, or the customer has
no Telegram account and no email went.

**What the customer reads** of a decision is a reply to the receipt they sent in the bot (a plain message for one
uploaded on the website; an email for a customer Telegram cannot reach), with no buttons; your note is its «توضیح
پشتیبانی: …» line. Every notice is kept on their website too.

**Who decided** is recorded on the payment: your login, an agent's «@bot», a bot admin from the report group or the
shop's website, or «تایید خودکار» for the review window. A bot admin is shown — in the list and in the payment's dialog
— by their account's first and last name where it has one, else by their handle, else by a number: «شناسه تلگرام
7123456789» (a Telegram id), «کاربر #12» (an account of the website alone) or «نماینده #3». Anyone but you reads your
login as «پشتیبانی».

**Others who decide.** The bot's admins decide receipts from the report group's «رسیدها»: «✅ تایید» and «❌ رد» — with or
without a reason — do what this dialog does ([Report group](Telegram-Group.md)). They may work this screen from the
shop's website too, while it lets them in ([Website](Website.md#the-shops-admins)): there they approve only a payment
whose receipt waits for review, and refund only when the website grants it; they ask an online payment's gateway as you
do. From the bot's private chat they work it as you do, the role being enough there
([Managing the shop from the bot](Bot-Management.md#sales)). **An admin never approves or refunds their own payment**, in
the group, the bot or on the website: another admin, or you, does. A card's review window approves a receipt sent in the bot that nobody decided in time
([Payment methods](Payment-Methods.md#approving-receipts-by-themselves)).

### Receipts

A card transfer's receipt is a picture the customer sends in the bot after the card's message — or uploads on the shop's
website. It waits for you under «در انتظار بررسی». The payment's row, its review and the report group's line name the
card it was shown — one of its method's cards, picked at random
([Payment methods](Payment-Methods.md#its-cards-and-their-rotation)) —, so you know which account to look in.

How the card is shown and receipts are taken is set in the bot settings' «پرداخت کارت به کارت»
([Bot settings](Bot-Settings.md#card-to-card-payments)):

- the card's message is protected from forwarding and screenshots, with buttons that copy the card number and the
  amount;
- **one receipt at a time**: while one of a customer's receipts is with you, they send no other and start no other card
  payment — they are told that the receipt of that order is being reviewed;
- or **no card at all**: the customer is sent to support's private chat for it. Then no receipt comes here, only the
  payment, waiting for you to approve it by hand («تایید دستی و …») once you see the money. It never expires, so cancel
  one that is never paid («لغو پرداخت»). It names no card but «کارت در پیوی پشتیبانی داده شد», since none of the
  method's cards was picked for it.

**Rejecting receipts in bulk.** Tick the receipts waiting for review — a row's box, or the header's for the whole page —
and press «رد رسیدهای انتخاب‌شده» on the bar that appears. On the «در انتظار بررسی» tab, with no search or filter, «رد همه
رسیدهای در انتظار» takes every receipt waiting, the oldest first: those that had come when you confirmed (one sent while
it runs is left for you to see). After you confirm, with an optional reason the customers read, each receipt is
rejected as «رد کردن» rejects one:

- the payment fails, and its order stays open for the customer to pay again (or to expire on its own);
- the customer is told, with your reason;
- the receipt's report in the group loses its buttons;
- a picture uploaded from the website is deleted (one sent in the bot stays Telegram's).

The group's «رسیدها» gets one line for each hundred receipts — the most one request rejects —: how many, and who. A
receipt someone else decided meanwhile is skipped; the toast says how many were rejected and how many were not. The
shop's website admins may do it only while the website grants «رسیدها و روش‌های پرداخت مشتری»
([Website](Website.md#the-shops-admins)).

### Money that came after its order closed

A customer may pay an online gateway's page after its order was paid another way, cancelled or expired — or the gateway
may take money on a page after its order closed. That money is theirs (money taken on a page while its order is still
kept, the shop still asking the gateway about it, pays the order instead: [what runs by itself](#what-runs-by-itself)):

- the payment is «پرداخت‌شده» with «به کیف پول مشتری رفت» under it — in the list, on the customer's page and among its
  order's payments;
- its dialog's «کیف پول» says «سفارش پیش از رسیدن این پرداخت بسته شده بود؛ مبلغ به کیف پول مشتری رفت»;
- its amount is in their wallet, as «پرداخت آنلاین #12 پس از بسته شدن سفارش #7»;
- the customer and the report group's «شارژ کیف پول» are told.

It paid nothing of the order — a cancelled order stays unpaid. So it is neither delivered again nor refunded here: a
refund would give the money twice. To give it back, take it out of their wallet ([Customers](Customers.md#the-wallet)).

### A payment held for support

An online payment the shop would not settle on its gateway's word is held for you: one confirmed for another order or
amount, an underpayment AtlasPay accepted, one paid another amount that the gateway would not verify, one on which the
gateway kept money unsettled for 48 hours (by default,
[«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule)), one the
gateway closed or gave back after it said money had come in on it — held at once —, one whose gateway's signed notices
named payments of its own the shop could not follow up, one whose customer's returns named transactions the gateway
could not answer about by then, one opened under a merchant code or key changed since that the shop could not ask
about, once its asks end, or one still waiting on a gateway no longer installed, once asked
about ([Payment methods](Payment-Methods.md#a-payment-held-for-you)).

- It keeps its state — «در انتظار پرداخت», as a rule; «ناموفق» for one its gateway closed —, marked «نگه داشته شده برای
  پشتیبانی» in the list, on the customer's page and among its order's payments. The tab «نگه داشته شده» lists those
  still waiting — and those held after their order closed, until you decide them (below) —, and the dashboard's
  «نیازمند توجه» counts them.
- Its dialog's «بررسی پشتیبانی» says why, and whether the gateway confirmed it: «درگاه این پرداخت را با سفارش یا مبلغ
  دیگری تایید کرد؛ …» (confirmed), «درگاه این پرداخت را تایید نکرد و پولش را به مشتری برمی‌گرداند؛ پشتیبانی نباید آن را
  دستی تایید کند» (never verified, the money going back to the payer), «درگاه این پرداخت را تایید نکرد یا روشن نگفت که
  تایید کرده است؛ پشتیبانی تا پولش را در پنل درگاه نبیند نباید آن را دستی تایید کند», «درگاه پولی را
  که برای این پرداخت رسیده بود تا پایان مهلت تسویه پس از بسته شدن صفحه هم تسویه نکرد؛ …», «درگاه این پرداخت را بست، با اینکه
  پیش‌تر گفته بود پولی برای آن رسیده است؛ …», «درگاه برای این پرداخت از پرداخت‌هایی خبر داد که فروشگاه نتوانست نتیجه‌شان را
  از آن بگیرد؛ …», «مشتری با شماره تراکنشی از درگاه به فروشگاه برگشت که فروشگاه نتوانست نتیجه‌اش را از درگاه بگیرد؛ …» or
  «درایور درگاه این پرداخت دیگر در فروشگاه نصب نیست و از درگاه پرسیده نمی‌شود؛ …», and the report
  group's «خطاها» heard of it once.
- Nothing asks its gateway about it any more: «استعلام از درگاه» and «ثبت شماره تراکنش» are not offered.
- While it still waits — pending, or failed with its page —, its order does not expire and the customer cannot pay it
  another way: they are told to message support.

What to do: look at the payment at its gateway (its «شناسه در درگاه») and settle it with the customer — what they paid,
what they are owed. Then press «لغو پرداخت», the one operation a held payment offers: it cancels the order too, unless
something else paid it. Cancelled, the payment holds nothing more: the customer's check answers as for any closed page.
Give the customer what is theirs by hand: an order you make for them ([below](#orders-support-makes)), or their wallet
([Customers](Customers.md#the-wallet)).

**Held after its order closed.** A gateway's answer may hold a payment whose order had closed already — dropped unpaid
in time, or paid another way — and that was cancelled with it, and so may the end of the shop's asks of one opened under
a merchant code or key changed since ([Payment methods](Payment-Methods.md#a-payment-held-for-you)). It is «لغوشده» and
marked held, listed under «نگه داشته شده» and counted on the dashboard until you decide it; the report group's line says
its order had closed (for one under an old code or key, that the shop never asks the gateway about it with that one and
the customer may have paid with it: look it up in the gateway's panel under it), and the customer is told that their
payment reached support's review (the bot text «پرداخت در بررسی پشتیبانی پس از بسته شدن سفارش») — not so for one under
an old code or key: its customer is told nothing unprompted, since most never paid that page. Give them what is theirs
by hand as above, then press «لغو پرداخت»: asked first («پرداخت #… تسویه‌شده ثبت شود؟», its button «ثبت تسویه»), it
cancels and moves nothing and tells nobody — your name and your note (which the customer sees beside the payment on
their account) go on it, and it leaves the held list («تسویه‌شده ثبت شد»). One whose gateway gives the money back («…
پولش را به مشتری برمی‌گرداند …») tells the customer nothing, since none of their money reached the shop, and the report
group's line says so: check it in the gateway's panel, then press «لغو پرداخت».

## Orders

«سفارش‌ها»: every order. The tabs are «همه», **«نیازمند رسیدگی»**, «در انتظار پرداخت», «تکمیل‌شده», «لغوشده» and
«بازپرداخت‌شده». Filter by «نوع», «تاریخ» (the days it was placed) and a customer; search by an order's number, a
customer, a plan or a service's name (`#12` is order 12 alone); sort by «مبلغ» or «زمان». The line above the list says how
many were sold — paid and not given back, a failed delivery waiting for its retry too — and what they kept, «(بعد از
بازپرداخت)»: an order part of which a service's delete gave back counts what is left (its row shows its whole amount, with «بازپرداخت …» under it), as
the daily report and loyalty count it.

**«نیازمند رسیدگی»** — counted beside it and in the menu — holds the orders paid and not delivered, while the payment that
paid them stands:

- **failed**: the delivery failed, and the order waits for your retry;
- **stalled**: nobody is delivering it — paid and not started for 10 minutes, or being delivered with no sign of life
  for 18 minutes. A delivery shows it is alive before each call to a panel; 18 minutes is longer than one call to the
  slowest panel can take, so a delivery that silent has stopped (the bot restarted, say). The scheduler finishes a
  stalled delivery by itself ([below](#what-runs-by-itself)), and you may retry it first.

**An order's dialog** — «رسیدگی» on one to deliver again, «جزئیات» on the rest — shows:

- what it bought: the plan, the server, the service (a link to it), and how much a service's extra traffic, time or
  devices, or an agent's traffic, comes to («حجم اضافه ۱۰ گیگابایت», «زمان اضافه ۷ روز», «کاربر اضافه ۲ کاربر»); a
  renewal's «روش تمدید», such as «ریست حجم + افزایش روز» ([renewal methods](Bot-Settings.md#renewal));
- why it failed or was cancelled; a delivered order handed over without something — configs a panel did not give
  beside the link ([what customers get](Servers.md#what-customers-get)) — says so to you alone, under «تحویل شد، ولی»;
- when it was placed, paid and delivered;
- its payments, each a link to the payments screen, where receipts, refunds and reminders are.

The list's «بابت» says the same; a service's extra shows as its amount over the service's name. Two operations belong
to the order:

- **«تلاش دوباره برای تحویل»** — at one press: the delivery again, once whatever stopped it is fixed (the server back, the
  agent's traffic bought). The customer hears of it only when it works; failing again, the dialog says why and stays. A
  delivery another process is doing right now is not started twice.
- **«لغو سفارش»** — for an order not paid yet, a receipt in review included. It asks for an optional note (the question
  counts the receipts waiting for review it will drop), cancels every attempt to pay the order, then the order. The
  customer is told when they had started paying it, nobody otherwise. An order paid at that very moment is not
  cancelled: the dialog says what came of it, and nothing of it is dropped — a receipt in review stays yours to decide.

**Why a delivery fails** is the order's «خطای تحویل»:

- a panel's failure: the full diagnosis for you (its address, its answer, in any shop), a short word for anyone else who
  reads the order (an agent, the shop's admins on its website);
- a rule's refusal: no server can sell the plan now; the agent's traffic is short (the agent is told in the main bot);
  the service would end after [the last day](Services.md#watch-out-for) the shop can keep; a renewal or an extra of a
  service [handed to another customer](Services.md#handing-a-service-to-another-customer) since it was ordered —
  nothing is added to the new customer's service, and the note asks you to give its money back («سرویس این سفارش پیش
  از تحویل به حساب دیگری منتقل شد و چیزی به آن اضافه نشد؛ …»); or an order made for a first purchase — at the
  [first-purchase price](Plans.md#first-purchase-price) or with a first-purchase-only code — paid after another
  purchase of the customer's: the note asks you to give its money back («این سفارش با قیمت خرید اول ثبت شده بود، ولی
  خرید دیگری از همین مشتری زودتر پرداخت شد؛ …»);
- on a server that sells packages: a renewal or extra days whose answer was lost, or a sale whose panel then could not
  say whether it made the client — «ممکن است پکیج روی پنل خریده شده باشد؛ پیش از تلاش دوباره، پنل را بررسی کنید.»: look
  on the panel, and retry only when it did not take it, since a retry buys again —; a renewal by a plan whose package
  there is gone or no longer the plan's, or with none there
  ([Services](Services.md#a-service-on-a-server-that-sells-packages)); or a sale or renewal the panel refused for want
  of the shop's credit («اعتبار حساب فروشگاه در پنل برای این کار کافی نیست.»): top it up on the panel, then retry;
- «تحویل با خطای داخلی برنامه متوقف شد؛ …»: a fault of the shop's own, whose details are in the log.

The report group's «خطاها» says it the same way: the diagnosis in the main bot's group, the short word in an agent's.

**The customer's own message** never shows your note. For a failed delivery it says the payment is recorded and support
will finish the order, with nothing to pay again. For the two orders that are never delivered it says why, and that
support settles the payment with them: a service handed on reads «⚠️ پرداخت سفارش #… ثبت شد، ولی سرویس … پیش از انجام آن
به حساب دیگری منتقل شد و دیگر سرویس شما نیست؛ …», a first purchase paid second «⚠️ پرداخت سفارش #… ثبت شد، ولی این سفارش
با قیمت یا کد تخفیف خرید اول ثبت شده بود …». Give such an order's money back ([refunds](#refunds)): a retry of a
handed-on one fails again. The website shows the customer the same reason
([Store API: why an order failed](Store-API-Buying.md#why-an-order-failed)).

## Orders support makes

**«افزودن سفارش»**, in the menu at the top of a customer's page ([Customers](Customers.md#a-customers-page)), makes them a
service by hand — one they paid you for in cash, a gift, a replacement — and delivers it at once. Its dialog asks:

- **what**: «پلن» — one of the shop's plans, switched on or off — or «سرویس دلخواه»: your own «حجم (گیگابایت)», «مدت
  (روز)» and «تعداد کاربر», each 0 for no limit (an unlimited, never-ending service is 0, 0, 0);
- **«سرور»**: for a plan, one of its servers that can deliver it now (picked for you when there is one) — on a server
  that sells packages, the plan's package there; for your own numbers, any server that can take a service now, never
  one that sells packages («این سرور پکیجی است؛ فقط پلنی که به یکی از پکیج‌هایش وصل است روی آن فروخته می‌شود.»). One
  that cannot says why beside it;
- **«نام کاربری سرویس»** (optional): the name its client gets on the panel, held to the rules a buyer's own name is — 3 to
  32 Latin letters, digits, `_` and `-`, one the server's panel takes and no service there has. Blank, the shop's
  pattern names it;
- **«پرداخت»**:
  - «رایگان»;
  - «از کیف پول مشتری»: the amount you set comes out of their wallet. It is refused while the wallet holds less (an
    agent's credit counting) and while the shop's wallet is switched off ([Payment methods](Payment-Methods.md#the-wallet)),
    but never for the wallet's «کمترین مبلغ» or «بیشترین مبلغ», which hold only the customers' own checkouts
    ([Payment methods](Payment-Methods.md#the-least-and-most-amount));
  - «پرداخت خارج از فروشگاه»: the amount they paid you outside the shop (cash, another card), recorded as paid;
- **«یادداشت»** (optional): kept on the order and said in the report group; the customer does not see it.

A box under the form says what it will deliver before you press **«ثبت و تحویل سفارش»**. The service is made there and
then. The customer gets it as from any purchase («✅ سرویس با موفقیت ایجاد شد» with its link, configs or username and
password, as its server delivers: [what customers get](Servers.md#what-customers-get)), and it shows on their page.
The report group's «خریدها» reports the purchase with «🎧 ثبت دستی توسط پشتیبانی» — an admin or an agent by name, you
without your login — and how it was paid. A delivery that fails (the panel refused) leaves the order paid and «ناموفق»
under «نیازمند رسیدگی»; its «تلاش دوباره برای تحویل» tells the customer once it works. Pressing again after the browser
got no answer never makes a second order.

What each way of paying counts as:

| | «رایگان» | «از کیف پول مشتری» | «پرداخت خارج از فروشگاه» |
|---|---|---|---|
| The order | «هدیه», no price | Its amount, from the wallet | Its amount, by the built-in «خارج از فروشگاه» method |
| A purchase of the customer's (first-purchase prices, a newcomers' code, a referral's first-purchase gift) | No | Yes | Yes |
| The shop's revenue, the referrer's commission | No | No — the wallet's money counted when it was topped up | Yes |
| Cashback, loyalty tiers, the nightly draw | No | Yes | Yes |

The order's row in «سفارش‌ها» says «سفارش دستی» and how it was paid; its dialog adds who made it («ثبت دستی»: an admin by
the first and last name on their account, when it shows one) and your note («یادداشت پشتیبانی»).
Refunding it is [as any order's](#refunds): its service is removed and what was paid goes to the customer's wallet. The
«خارج از فروشگاه» method is built into every shop and never offered to customers; it is not listed under «روش‌های پرداخت»
([Payment methods](Payment-Methods.md#paid-outside-the-shop)).

**In an agent's shop** the agent makes one the same way, and the service's traffic comes out of their bot's traffic like
any sale. A service with no traffic quota cannot be made there, nor one with more traffic than is left, nor one on a
server or of a plan you keep from that shop ([Agency](Agency.md#servers-and-plans-kept-from-an-agents-shop)). While its
selling is suspended none is made there — by you neither, from its page in the shop switcher: open its selling again
first. **On the shop's website** its admins make one only while the website grants «افزودن سفارش برای مشتری»
([Website](Website.md#the-shops-admins)), with a recent sign-in. **Nobody makes an order for themselves**: another
admin, or you, does.

## Refunds

«بازپرداخت» gives back what a payment paid, by what its order bought.

**A service.** The service the purchase made goes first: its client off its panel and the service off the shop, quietly
(the refund's message says so). Then the amount goes into the customer's wallet («بازگشت وجه پرداخت #12»), less the
cashback the order earned, if any ([Cashback](Loyalty-Cashback-And-Draws.md#a-refund)). In an agent's shop the traffic
the sale drew goes back into the agent's pool («بازگشت حجم سفارش بازپرداخت‌شده #12»). It is refused, with nothing
refunded, while:

- its panel does not answer. The refusal says what the panel said: delete the service from
  [its dialog](Services.md#when-the-panel-fails-a-delete) with «حذف فقط از فروشگاه», then refund;
- another order of the service holds it — a renewal, or extra traffic, time or devices, paid or still open —: it paid
  for that service too. The refusal names that order and says what to do with it first, by its state, before you refund
  the purchase again:
  - not paid yet: cancel it;
  - being delivered: wait until it is delivered, then refund it;
  - its delivery failed: refund it;
  - delivered: refund it — or delete the service yourself on the services screen
    ([Services](Services.md#a-services-dialog)). While an order of the service is still open (unpaid, being delivered
    or failed), that screen will not delete the service.

A purchase whose service is gone already (deleted, or its delivery failed) is refunded with nothing to remove.

**An order part of which went back with its service's delete** ([money back with a
delete](Services.md#money-back-with-a-delete)) is not refunded again: its payment offers no «بازپرداخت», and one asked
anyway is refused — «بخشی از این سفارش با حذف سرویسش برگردانده شده است.» Nor is any other order of that service still
standing when it was deleted with money given back — one the breakdown did not count, or counted at nothing: the delete
settled it at nothing, and a full refund of it is refused — «این سفارش با حذف سرویسش بسته شده است؛ بازپرداخت کامل آن
ممکن نیست.» A delete that gives nothing back closes no order.

**A renewal, or a service's extra traffic, time or devices.** Once delivered, what it gave the service is taken back
first, on its panel: a renewal's term and traffic as it gave them (even if its plan changed since), an extra's days,
traffic or devices. Then the amount goes into the customer's wallet, less the cashback the order earned; in an agent's
shop the traffic it drew goes back to the agent's pool. It is refused, with nothing refunded, while its panel does not
answer (refund again once it does).

**A renewal or an extra on a server that sells packages** ([Servers](Servers.md#a-server-that-sells-packages)) is not
refunded this way: the panel takes back nothing it sold, so its payment offers no «بازپرداخت», and one asked anyway is
refused — «این سرور پکیجی است؛ تمدید یا افزودنی روی آن پس گرفته نمی‌شود و چیزی بازپرداخت نشد. سرویس را در صفحه
اشتراک‌ها حذف کنید و دوباره بازپرداخت کنید، یا مبلغ را دستی به کیف پول مشتری اضافه کنید.» Instead:

- **delete the service** on «اشتراک‌ها» — giving back its share with the delete ([money back with a
  delete](Services.md#money-back-with-a-delete)), or nothing with it and then refunding the order again: a service gone
  has nothing to take back, so the refund goes through in full;
- **or give the money back yourself** through the customer's wallet («افزایش موجودی» on their page), the service left as
  it is.

A purchase on such a server is refunded as any: its service is deleted first.

What "taken back" means, in detail:

- **A reset gave only the difference.** A renewal that reset the time or the traffic gave only what it added to what it
  replaced: 30 days in place of 10 left gave 20, 30 GB in place of 10 left gave 20. One that replaced more than it gave
  gave less than nothing — a week in place of 25 days left, 10 GB in place of 40 left —, and its refund gives that back.
  Either way, the refund leaves the service as the renewal found it.
- **The service shrinks by what it gave.** The deadline moves back by the days — to now, ending the service, when that
  is past. The quota shrinks by the traffic — never to nothing: a service that used more than it keeps ends by traffic.
  The device limit shrinks by the devices bought (never below one) while their period lasts.
- **What a later order started afresh is not taken.** It is no longer there to take back: the days of an earlier renewal
  or extra time once a later renewal reset the time (or renewed a service whose time had run out), or once extra days
  bought after its time ran out started a new term; their traffic once a renewal reset the traffic count; devices once
  a renewal brought back its plan's device limit. That later order's own refund takes them back with its own.
- **Device limits.** A renewal's device limit goes back as it was — the one it set, or queued for the end of the period
  in use —, with the devices bought or refunded since still counted; while a later renewal stands, it keeps that one.
- **No end, no quota.** A renewal that gave a never-ending service its first term, or an unlimited one a quota (a service
  made by hand on its panel and added by its link), leaves it never ending, or unlimited, again. One onto a plan that
  never ends or has no quota puts back the end and the traffic left it replaced (the traffic used while it was
  unlimited is not counted). Each happens once no later renewal of the service stands. A service that never ends, is
  unlimited or has no device limit otherwise keeps that part.
- **A queued renewal** — one waiting behind the current period — loses its traffic.
- **Order does not matter.** A service's renewals and extras, refunded in any order, leave it where it was before them.
- **Once.** What it gave is taken back once: a refund refused after it (decided meanwhile) takes nothing more the next
  time. A service support switched off stays off; one its panel switched off as it ran out runs again when what the
  refund gives back — what a reset had replaced — leaves it time and traffic.
- **Nothing given, nothing taken.** One never delivered (its delivery failed) gave nothing, and nothing is taken back; a
  service gone already has nothing to take back either.

**A service handed to another customer since** ([a transfer](Services.md#handing-a-service-to-another-customer)). A
purchase, a renewal or an extra of it is refused, with nothing refunded or taken: it is someone else's now. Take it back
by hand first — delete it, or hand it back to the buyer — and refund again, or give the money back yourself through the
buyer's wallet. Two accounts merged into one stay the same customer: their orders go with their services.

**A top-up of the wallet.** Give the money back yourself, outside the shop: the refund takes the same amount out of their
wallet, and is refused once they spent it (an agent's credit counting) — or, a wallet in debt (your «کاهش موجودی» may
leave one), once it holds less than the top-up: the refusal says the debt. A top-up never delivered moves nothing in the
wallet, and the customer is told their balance did not change. The commission the top-up earned the customer's referrer
comes back out of the referrer's wallet too («برگشت پورسانت زیرمجموعه (پرداخت #12)»), and the referrer is told; a
referrer who spent it stops the refund, which says their balance ([Referrals](Referrals.md#what-earns-a-commission)).

**An agent's traffic.** The amount goes into the agent's wallet, and the traffic out of their bot's pool — refused, all
of it, once they sold from it.

A refund is refused while the order is being delivered — and when it was delivered in the moment between the refund's
check and the refund itself: refund it again, and what it gave is taken back then. The customer is told, as a reply to
their receipt — with a line saying the purchase's service was removed («🗑️ سرویس … که با این خرید ساخته شده بود حذف
شد.»), or that what the renewal or extra gave was taken back («↩️ زمان و حجمی که این سفارش به سرویس … داده بود پس گرفته
شد.»; no line when nothing of it was left to take). These are bot texts you may reword. A referrer's commission stays
paid — but a top-up's (above): every other refund's money stays in the shop, as the customer's wallet credit. A
discount code the order was made with gets its use back ([Discounts](Discounts.md#uses-and-giving-them-back)), and the
refunded purchase no longer counts as one the customer bought: for a first-purchase price, a first-purchase-only code,
the referral program's gifts and the lucky wheel's «فقط مشتری‌هایی که خرید کرده‌اند».

## What runs by itself

How often each of these runs, and the hours below, are the defaults: you set them in
[«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule).

- **Deliveries left behind** — a delivery whose process stopped (the bot restarted, say) is finished by the scheduler,
  every minute, the longest-waiting first: an order paid and not started for 10 minutes, or one being delivered with no
  sign of life for 18 minutes (these two are fixed). A failed delivery waits for you.
- **Unpaid orders expire** — an order nobody paid, with nothing done to it or its payments for **48 hours** by default
  («مهلت سفارش پرداخت‌نشده», set in minutes from 10 to 30 days: 30 minutes, say, gives a card's daily room back sooner),
  is cancelled at the next run of «کنار گذاشتن سفارش‌های رهاشده» — every ten minutes by default — after; an order made
  with a discount code sooner ([Discounts](Discounts.md#uses-and-giving-them-back)). While the moment is within a day,
  the bot's card and the mini app's pay screen say until when it may be paid
  ([Payment methods](Payment-Methods.md#card-to-card)). It goes quietly: its rows are kept, a rejected receipt's reason
  is kept, and so are the receipts uploaded for it on the website — what you refused, maybe why you blocked the
  customer — for 90 days, as long as the bank SMS they could be matched with. A receipt sent for it after is not taken: «⌛
  مهلت پرداخت این فاکتور (سفارش #…) تمام شده بود؛ اگر واریز کرده‌اید، رسید را در «پشتیبانی» بفرستید تا بررسی شود.» (a
  bot text, «رسید پس از پایان مهلت پرداخت»); a bank SMS of its sum within three days names it
  ([Payment methods](Payment-Methods.md#confirmed-by-the-banks-sms)). **These orders never expire:** one whose
  receipt is with you, one whose card payment went to support's private chat
  ([Bot settings](Bot-Settings.md#card-to-card-payments)), one whose card payment a bank deposit was held for, its
  customer on the method's block list ([Payment methods](Payment-Methods.md#who-may-use-a-method)), one whose online
  gateway's page still takes money — or closed, while the shop still asks the gateway about it (for two hours after it
  closed by default, «پرسیدن پس از بسته شدن صفحه» — for NextPay, PayPing and Vandar counted from the end of the time
  they give the shop to verify a payment —, and a payment still waiting after that until the shop's last ask
  closes it) —, one whose
  online payment has money in at its gateway, not settled yet — a part paid, a receipt in the gateway's own review,
  confirmations awaited ([Payment methods](Payment-Methods.md#every-online-gateway)): settled, it is delivered —, and one
  whose online payment is [held for you](#a-payment-held-for-support) and still waits. **So 30 minutes is safe for card
  to card**; an online order lives on past it while its gateway may still confirm the money, so money that comes late
  pays the order instead of going to the wallet.
- **Receipts approved by themselves** — a card's review window
  ([Payment methods](Payment-Methods.md#approving-receipts-by-themselves)).
- **Online payments asked about** — a payment on an online gateway that is not paid yet (failed with its page, or
  cancelled with its order, too) is asked about every few minutes while its page is open — for NextPay, PayPing and
  Vandar, until the time they give the shop to verify it has passed too —, and every quarter of an hour for two hours
  after, should its callback (or webhook) never come. Variza is not asked: its webhook's word is read instead, and
  BitPay.ir only with what the customer's return named (or the transaction id support gives). A
  payment still waiting after that is given up on — unless its gateway said money came in on it: that one is asked
  about until 48 hours after its page closed, then held for you — at once, should the gateway close it before. A held
  payment is asked about no more
  ([Payment methods](Payment-Methods.md#every-online-gateway)).

## Watch out for

- **«تایید», «یادآوری», «استعلام از درگاه» and «تلاش دوباره» run at one press**: there is no second look.
- **Cancelling a payment of an unpaid order cancels the order** — and every other attempt to pay it —, unless another of
  its payments may be the money (a receipt waiting for review, or a card payment that went to support's private chat):
  then that payment alone goes, and the other is still yours to approve or cancel. «لغو سفارش» drops everything,
  receipts in review included.
- **A failed delivery of a paid order is yours**: nothing retries it by itself. The dashboard's «نیازمند توجه» and the
  menu's count say when one waits; the report group's «خطاها» hears of each, with «🔁 تلاش دوباره برای تحویل».
- **Working an agent's shop**, their orders and payments are theirs to read too: they see your decisions as
  «پشتیبانی».

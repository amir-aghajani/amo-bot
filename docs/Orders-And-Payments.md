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
  is its service's; a renewal onto another plan names the plan the service left, then its own («A ← B»);
- its order (a link) and the order's service — and, for a renewal a newer one replaced, «جایگزین‌شده با» with that
  order (a link) and «— مبلغش برنگشت» («— مبلغش با بازپرداخت برگشت» once refunded,
  [Services](Services.md#renewals));
- the method and the card;
- for a payment asked in another currency, «مبلغ ارزی» and «ارزش» ([below](#a-payment-in-another-currency));
- the customer's caption;
- when it was started, sent and paid;
- who decided, and why — for an online payment settled by a transaction id support gave, who gave it.

A payment from the wallet, an online one, and support's record of money paid outside the shop have no receipt: the
dialog says so in its place («پرداخت خارج از فروشگاه که پشتیبانی ثبت کرده؛ رسیدی در کار نیست»). An online payment also
shows:

- its gateway, under the method («درگاه زرین‌پال», say);
- its id there («شناسه در درگاه»), to find it by in the gateway's own panel — once paid, the bank's or the gateway's
  reference of the paid transaction, where it gives one;
- while it waits, until when its page takes money («مهلت پرداخت در درگاه»);
- when the gateway was last asked («آخرین استعلام»);
- while money is in on it that is not settled yet, «پول رسیده و هنوز نهایی نشده است» beside its status: nothing is yours
  to do, the shop goes on asking. «واریزی کمتر از مبلغ پرداخت رسیده است» there, for a transfer to your own wallet on
  TON, is not one to wait for: it completes nothing, and only the whole sum sent again does;
- until it is paid, the transactions named on it by its customer's return, by the customer or by you («شماره تراکنش
  ثبت‌شده»; «هش ثبت‌شده» for a payment to your own wallet);
- when it is [held for support](#a-payment-held-for-support), that it is and why — and, to your own wallet, each transfer
  it is held for («آنچه رسیده است»): how much came, when, its hash, and whether another payment was held for the same one
  first.

A payment made [straight to your own wallet](Payment-Methods.md#straight-to-your-own-wallet) has no gateway, so it shows
what the customer was asked to send in place of an id there: «مقدار دقیق», «شبکه», «آدرس» and, on TON, «کامنت»; its
deadline is «مهلت پرداخت», and once paid «هش تراکنش» is the transfer's hash. Look a transfer up by these in your wallet
or in the network's explorer.

Then what may be done with it now:

| Operation | Offered | What it does |
|---|---|---|
| «تایید و تحویل» («… شارژ کیف پول», «… افزودن حجم», «… افزودن زمان», «… افزودن کاربر») | A card payment not paid yet, its order still open — with a receipt, or without one («تایید دستی و …») | **At one press.** The order is paid and delivered at once: the service made or renewed, its extra traffic, time or devices added, the wallet charged, or the agent's traffic added. The order's other attempts to pay are cancelled — but not a receipt waiting for review, which stays yours to reject. A referrer's commission is paid, and the customer gets their service or word of it |
| «پیوست واریز ریختم» | What «تایید و تحویل» is offered for, while the shop's Rikhtam is connected ([Payment methods](Payment-Methods.md#through-rikhtam)) — the shop's admins: a receipt waiting for review | Lists the deposits Rikhtam holds that no payment took (the last 20 days, closest sum first; one short of the order's own price marked «کمتر از مبلغ سفارش», never picked); the one picked («پیوست و تایید») is attached to this payment at Rikhtam, which sends it back, and the payment is approved as by «تایید و تحویل» — when the deposit covers the order's own price. The toast gives Rikhtam's word and its fee. Asks for a recent sign-in, as an approval does |
| «رد کردن» | A receipt waiting for review | Asks for a reason the customer reads («دلیل رد کردن»). The payment fails; the order stays open for them to pay again |
| «لغو پرداخت» | Any payment not paid — and an online payment [held after its order closed](#a-payment-held-for-support), nobody's word on it yet | Asks for an optional note. Cancels this payment and — unless something else paid it — its order, with every other attempt to pay it; the customer is told when the order was cancelled. **But while another payment of the order may be the money** — a receipt waiting for review, or a card payment taken in [support's private chat](Bot-Settings.md#card-to-card-payments) —, this payment is cancelled alone: the order and that payment stay for you to decide, and the customer is told nothing. Of a payment [held for support](#a-payment-held-for-support) it first says to look it up, and to give the customer their due by hand before you cancel, if the money is with you and theirs. On one held after its order closed, it cancels nothing: it records that you settled it |
| «یادآوری به مشتری» | A card payment waiting for its receipt, or rejected, its order open | At one press: a reminder with «ارسال رسید» and «پرداخت دوباره» (a rejected one: «پرداخت دوباره» alone; one taken in support's private chat, shown no card: the way there instead of «ارسال رسید»; «پرداخت دوباره» opens the order's checkout, with its discount code while it holds), and until when it may be paid while that is within a day. A reminder is news of the order: its idle time — what «مهلت سفارش پرداخت‌نشده» counts — starts again from it. The toast says whether it reached them |
| «استعلام از درگاه» («استعلام از شبکه» for a payment to your own wallet, «استعلام از تلگرام» for one in Telegram Stars) | An online payment opened on its gateway and not paid — waiting, its page closed, or cancelled —, never one [held for support](#a-payment-held-for-support) | At one press: [asks the gateway](#asking-the-gateway) what came of it |
| «ثبت شماره تراکنش» | What «استعلام از درگاه» is offered for, on BitPay.ir | Asks for the transaction id the gateway's panel shows for this payment, and [asks the gateway](#asking-the-gateway) with it |
| «ثبت هش تراکنش» | What «استعلام از شبکه» is offered for: a payment made straight to your own wallet | Asks for the hash of the customer's transfer, or a link to it, and [looks it up on the network](#giving-a-transactions-hash) |
| «تلاش دوباره برای تحویل» | A paid payment whose order's delivery failed or stalled ([Orders](#orders)) | At one press: the delivery again |
| «بازپرداخت به کیف پول» («بازپرداخت شارژ» for a top-up) | A paid payment whose order is not being delivered right now — never one [gone to the wallet](#money-that-came-after-its-order-closed), nor [a renewal not delivered](#a-renewal-not-delivered) | Asks first, with an optional note: [refunds](#refunds) |

An online payment is never approved, rejected or reminded by hand: it has no receipt, and only its gateway's word
settles it. «لغو پرداخت» drops one still waiting, with its order, as it drops any; should the customer pay its page after
all, the money goes to their wallet.

An approval whose delivery failed says why — the panel's words — and the dialog stays open, its retry in reach; the
order waits under «سفارش‌ها» › «نیازمند رسیدگی». A note is 300 characters at most — a refund's 190, since it is the line
the customer reads in their wallet.

**Two decisions at once.** A decision the payment no longer allows — someone decided it a moment ago, here, in the report
group or by the timer — is refused with what happened («این پرداخت تایید شده است.», «این سفارش با پرداخت دیگری
تسویه شده است.»), and the dialog shows the payment as it is now. A receipt rejected or cancelled at the very moment it
is approved — by you, another admin or the review window — stays rejected or cancelled: the approval is refused with
«این پرداخت همین حالا به شکل دیگری تعیین تکلیف شد.».

**«بعدی»** opens the next payment of the list as you see it, so you review receipts one after another: after a decision,
the dialog stays on the decided payment with «بعدی» ready.

**The reminder's outcome**: «یادآوری فرستاده شد», «… با ایمیل فرستاده شد» (to a customer Telegram cannot reach), or
«یادآوری فرستاده نشد» with why — they blocked the bot, Telegram or the mail server was out of reach, or the customer has
no Telegram account and no email went. When Telegram never answered, it may have arrived, and you are told so: ask the
customer before you send another.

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
the group, the bot or on the website: another admin, or you, does. A card's review window approves a receipt sent in the
bot that nobody decided in time ([Payment methods](Payment-Methods.md#approving-receipts-by-themselves)).

### Asking the gateway

«استعلام از درگاه» asks what the gateway's callback, the customer's «🔄 بررسی پرداخت» and the scheduler ask, and only the
gateway's answer moves the payment. The toast says which it was:

- **paid** — it settles as an approval does: the order delivered, the customer told once. Its order closed meanwhile, the
  money goes [into the wallet](#money-that-came-after-its-order-closed);
- **still waiting** — nothing changes. With money in that is not settled yet it says so: «به درگاه رسیده است ولی هنوز
  نهایی نیست», or «در شبکه پیدا شد ولی هنوز نهایی نیست». With less than the sum in, on TON, it says «کل مبلغ را نگرفته
  است»: transfers are not added up, so unless the customer sends the whole sum at once in time, it is held for you;
- **its page closed unpaid** — it fails («مهلت پرداخت در درگاه تمام شد»);
- **an answer that does not fit the payment** — another order or amount — [holds it](#a-payment-held-for-support);
- **no answer** — nothing changes: «درگاه پرداخت الان جواب نمی‌دهد و چیزی تغییر نکرد؛ …», or for a payment to your own
  wallet «نتیجه این پرداخت الان از شبکه گرفته نشد و چیزی تغییر نکرد؛ …»;
- **not asked at all** — «از درگاه پرسیده نشد: …», never that nothing was paid. BitPay.ir answers only with the transaction
  id the customer's return names, and no return came: use «ثبت شماره تراکنش».

**«ثبت شماره تراکنش»** ([BitPay.ir](Payment-Methods.md#bitpayir)): find the payment in the gateway's panel by its
invoice number, which is the payment's number in the shop, and type its transaction id. Once paid, the payment names who
gave the id. When the gateway is out of reach the id stays on the payment, and the shop asks with it again by itself
until the gateway answers, for 24 hours at most; the message says so, or that it could not be kept, for you to enter it
again later. A payment keeps its newest five ids.

**The merchant code or key changed since the payment was opened** ([Zarinpal](Payment-Methods.md#zarinpal),
[Zibal](Payment-Methods.md#zibal), and BitPay.ir once an id is kept): the shop does not ask with the new one, and says «این پرداخت با کد مرچنت یا کلید قبلی درگاه باز شده است …». Put
the old code or key back in the payment method and ask again, or look the payment up in the gateway's panel under it.

### Giving a transaction's hash

A customer paid [straight to your wallet](Payment-Methods.md#straight-to-your-own-wallet), and the shop did not find the
transfer by itself: an exchange took its fee off the amount, say, or it came after the two days the shop looks. They can
give the transfer's hash themselves, in the bot or the mini app. When they send it to you instead, open the payment on
«پرداخت‌ها», press «ثبت هش تراکنش» and paste the hash, or a link to it in an explorer; in the bot, «ثبت هش تراکنش» on
the payment asks for it.

- **The transfer is exactly this payment's**: it is paid. The order is delivered, or, once it closed, the money goes to
  the customer's wallet in the shop. The payment names who gave the hash.
- **Its amount is another, it came after the amount was kept for this payment, or it was sent [long after the payment's
  time](Payment-Methods.md#money-that-comes-late) and is worth less than the sum now**: the payment is [held for
  support](#a-payment-held-for-support), as a rule at that moment, and takes no other check and no other hash. So give
  only a hash you are sure of.
- **Nothing that fits it**: «هنوز در شبکه پیدا نشده است», or «در شبکه پیدا نشد و مهلت آن تمام شده است». The hash stays
  on the payment, and the shop looks again with it for 24 hours.
- **The network did not answer**: the message says whether the hash stayed. Should the network give no answer in those
  24 hours, the payment is held for you, still waiting or closed. If «پرسیدن پس از بسته شدن صفحه» is set above 24 hours,
  the hold waits until those hours end.
- **It is no hash**: refused, with what a hash looks like.

**A hash shows that a transfer was made, not who made it**: anyone can see every transfer to your address.
### Receipts

A card transfer's receipt is a picture the customer sends in the bot after the card's message — or uploads on the shop's
website. It waits for you under «در انتظار بررسی». The payment's row, its review and the report group's line name the
card it was shown — one of its method's cards, picked at random
([Payment methods](Payment-Methods.md#its-cards-and-their-rotation)) —, so you know which account to look in.

**One picture sent for two payments** is said to whoever reviews either — here, in the bot and in the report group —:
«همین تصویر رسید برای پرداخت #12 هم فرستاده شده است؛ مطمئن شوید که برای هر دو جدا واریز شده است.» Neither is ever
approved by itself, and in the panel's list one waiting for its review is marked «رسید تکراری». The other payment named is a paid one when there is one, whichever customer it belongs to. What the
shop can tell is the very same picture: the same Telegram photo forwarded or sent again, or the same file uploaded
twice. A copy saved again, cropped or photographed anew is another picture, one uploaded is not compared with one sent
in the bot, and receipts from before 0.13.0 are not compared — so no such line is no proof of a new transfer: look for
the money in your account.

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
رسیدهای در انتظار» takes every receipt waiting, the oldest first: those the list had when you pressed it (one sent
since is left for you to see). After you confirm, with an optional reason the customers read, each receipt is
rejected as «رد کردن» rejects one:

- the payment fails, and its order stays open for the customer to pay again (or to expire on its own);
- the customer is told, with your reason;
- the receipt's report in the group loses its buttons;
- a picture uploaded from the website is deleted (one sent in the bot stays Telegram's).

The group's «رسیدها» gets one line for each hundred receipts — the most one request rejects —: how many, and who. A
receipt someone else decided meanwhile is skipped; the toast says how many were rejected and how many were not. A
refusal part way (too many requests, the connection) stops it there: the dialog says how many had been rejected and why
it stopped, and «رد رسیدها» pressed again goes on with the rest. The
shop's website admins may do it only while the website grants «رسیدها و روش‌های پرداخت مشتری»
([Website](Website.md#the-shops-admins)).

### A payment in another currency

A payment by a method that asks in another currency ([Payment methods](Payment-Methods.md#a-method-that-asks-in-another-currency))
— NOWPayments' dollars — is the order's Toman, as every payment is, and keeps beside it what was asked. Its dialog shows:

- **«مبلغ ارزی»** — the sum asked, «5.00 USD», and under it the rate it was asked at, «به نرخ هر USD ۱۰۰٬۰۰۰ تومان»;
- **«ارزش»** — what that came to in Toman: the sum at that rate, never more than the order's Toman. Of a payment [held for
  support](#a-payment-held-for-support) it is «ارزش هنگام باز شدن»: what came may be worth another sum today.

**The worth is what the money was.** A refund gives it back, a late payment and a renewal not delivered put it in the
wallet, a top-up credits it, and cashback, a referrer's commission and the money back with a service's delete count
it — never the order's Toman. For a sum converted from Toman it is the order's Toman (the sum was rounded up). For a
price written exactly in the currency it is that price at the rate the payment was asked at — the method's own, else
the shop's without your markup ([Exchange rates](Exchange-Rates.md#a-currencys-settings)) —, never more than the order's
Toman: a plan priced in dollars brings in a little less than its Toman (your markup, the rounding), and a plan's fixed
dollar price brings in whatever it is worth at the rate — a fixed price set below the plan's Toman brings in less, and
one above it counts, and is refunded, as the plan's Toman alone ([Plans](Plans.md#fixed-prices-in-other-currencies)).

**The takings count it too**: the dashboard's «درآمد», the payments list's sum and the daily report's «درآمد» count what
each payment was worth, while the sales — the orders list's line, the daily report's «فروش», loyalty and an agent's
monthly minimum — count the orders' Toman.

An order whose price was written exactly in other currencies — its plan's currency and fixed prices, an extras list's or
the builder's currency — shows **«قیمت ارزی»** in its dialog: what it came to in each after its discounts, which take
the same share — «پرداخت با روشی به همین ارز، دقیقا همین مبلغ را می‌خواهد.».

### Money that came after its order closed

A customer may pay an online gateway's page after its order was paid another way, cancelled or expired — or the gateway
may take money on a page after its order closed. That money is theirs (money taken on a page while its order is still
kept, the shop still asking the gateway about it, pays the order instead: [what runs by itself](#what-runs-by-itself)):

- the payment is «پرداخت‌شده» with «به کیف پول مشتری رفت» under it — in the list, on the customer's page and among its
  order's payments;
- its dialog's «کیف پول» says «سفارش پیش از رسیدن این پرداخت بسته شده بود؛ مبلغ به کیف پول مشتری رفت»;
- its amount — for one asked in another currency, what it was worth ([above](#a-payment-in-another-currency)) — is in
  their wallet, as «پرداخت آنلاین #12 پس از بسته شدن سفارش #7»;
- the customer and the report group's «شارژ کیف پول» are told.

It paid nothing of the order — a cancelled order stays unpaid. So it is neither delivered again nor refunded here: a
refund would give the money twice. To give it back, take it out of their wallet ([Customers](Customers.md#the-wallet)).

### A renewal not delivered

A renewal's checkout shows what the renewal replaces — the renewals of the service delivered whose period has not begun
([Services](Services.md#renewals)) —, and its order keeps what it showed. When another renewal of the service was
delivered after that checkout opened — two checkouts open at once, both paid —, the later one is not delivered, since it
would replace a renewal its customer never saw. In its place, at once:

- the order is «لغوشده», its note — and its payment's — «پیش از تحویل این تمدید، تمدید دیگری برای این سرویس ثبت شد که
  در پیش‌فاکتور آن نبود؛ سفارش لغو شد و مبلغ به کیف پول مشتری رفت.»;
- the payment is «پرداخت‌شده» with «به کیف پول مشتری رفت» under it (its dialog's «کیف پول» saying the note above), its
  amount — what it was worth, for one in another currency — in the customer's wallet as «برگشت مبلغ سفارش تمدید #…
  (تمدید انجام نشد)» — a free renewal moves no money and
  writes no wallet line, though its payment is marked so too;
- the referral commission it earned comes back out of the referrer's wallet (left with them, once spent);
- the customer is told, to renew again if they still want to — «… مبلغ این سفارش به کیف پول شما برگشت؛ …» when the
  wallet paid it, «… به کیف پول شما واریز شد؛ …» when a card or a gateway did, and no word of money for a free one —;
  the bot's checkout, the mini app's pay screen and the gateway's return page say it in place of a delivery;
- the report group's «شارژ کیف پول» hears it («♻️ تمدید انجام نشد؛ مبلغ به کیف پول رفت», or «♻️ تمدید رایگان انجام
  نشد»).

When it is your approval that finds this — a receipt approved, a retry, a Rikhtam deposit attached, «استعلام از درگاه»
or a transaction id given —, the toast says so with why — «پرداخت #… تایید شد ولی تمدید انجام نشد», «… دوباره امتحان شد
ولی …», «… با واریز ریختم تایید شد ولی …», «… در درگاه پرداخت شده بود ولی تمدید انجام نشد» —, never that it was
delivered, and the dialog stays on it. Its money is
the customer's already, so «لغو پرداخت», «تلاش دوباره برای تحویل» and a refund are refused: «این تمدید تحویل نشد چون
سرویس تمدید دیگری داشت که در پیش‌فاکتور آن نبود؛ مبلغش به کیف پول مشتری رفت؛ نه تحویلی دارد نه بازپرداختی.» To give
it back, take it out of their wallet ([Customers](Customers.md#the-wallet)).

### A payment held for support

An online payment the shop would not settle on its gateway's word is held for you
([Payment methods](Payment-Methods.md#a-payment-held-for-you)):

- the gateway confirmed it for another order or amount, accepted too little (AtlasPay), or would not verify what was paid;
- the gateway said it was paid, or that money had come in on it, then closed it or gave it back — held at once —, or left
  it unsettled for 48 hours (by default, [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule));
- the gateway, or a customer's return, named payments or transactions the shop could never get an answer about;
- a transfer came to [your own wallet](Payment-Methods.md#what-is-held-for-you) that does not fit the payment, or that was
  sent long after its time and is worth less by now, or its network never answered about a hash;
- the shop could not ask about it: its merchant code or key was changed since, or its gateway is not installed.

What being held means:

- It keeps its state — «در انتظار پرداخت», as a rule; «ناموفق» for one its gateway closed —, marked «نگه داشته شده برای
  پشتیبانی» in the list, on the customer's page and among its order's payments. The tab «نگه داشته شده» lists those
  still waiting — and those held after their order closed, until you decide them (below) —, and the dashboard's
  «نیازمند توجه» counts them.
- Its dialog's «بررسی پشتیبانی» says why, and the report group's «خطاها» heard of it once. **Read whether the gateway
  confirmed it**:
  - «درگاه این پرداخت را با سفارش یا مبلغ دیگری تایید کرد؛ …»: the money came;
  - «درگاه این پرداخت را تایید نکرد و پولش را به مشتری برمی‌گرداند؛ …»: it goes back to the payer, and nothing is owed;
  - «واریزی با هشی که برای این پرداخت ثبت شده به کیف پول فروشگاه رسیده است، …» (your own wallet): the coin is in your
    wallet, and nobody knows whose it is (below);
  - «واریزی که برای این پرداخت پیدا شد با مبلغ یا زمان آن جور نیست؛ …» (your own wallet, on TON): a transfer with this
    payment's own comment came, short;
  - «واریز این پرداخت پس از پایان مهلت آن فرستاده شده و …» (your own wallet): the payment's own transfer came late, and the
    customer is owed [what it is worth today](Payment-Methods.md#money-that-comes-late), not the payment's sum;
  - anything else: do not count on the money until you see it in the gateway's panel — for Telegram Stars in the bot's
    Star transactions in Telegram, for your own wallet in the wallet. The note says which.
- Nothing asks its gateway about it any more: «استعلام از درگاه», «ثبت شماره تراکنش» and «ثبت هش تراکنش» are not
  offered.
- While it still waits — pending, or failed with its page —, its order does not expire and the customer cannot pay it
  another way: they are told to message support. When the shop holds it by itself, they get a message saying so.

What to do: look at the payment at its gateway (its «شناسه در درگاه») and settle it with the customer — what they paid,
what they are owed. Give the customer what is theirs by hand: an order you make for them ([below](#orders-support-makes)),
or their wallet ([Customers](Customers.md#the-wallet)). Then press «لغو پرداخت», the one operation a held payment offers,
which asks about this first: it cancels the order too, unless something else paid it. Cancelled, the payment holds nothing
more: the customer's check answers as for any closed page.

**A transfer to your own wallet that nobody's amount fits.** The report in «خطاها» says what was asked and what came («📦
آنچه رسیده است»), when, and its hash; the payment's dialog and the bot show it too. Before you give anything:

1. Compare the two amounts. Less by about an exchange's fee is the usual case.
2. Ask the customer for proof that they sent it: their wallet's or exchange's page of that transfer, with the hash and
   the time.
3. See whether the report says «⛔️ همین واریز پیش‌تر پرداخت #… را هم نگه داشته است …»: the same transfer was named on
   another payment too. Give it once, to the one who made it. The other payment may be in an agent's shop that uses the
   same wallet.
4. Then settle it as above — or, if it is not theirs, give nothing —, and press «لغو پرداخت».

**Held after its order closed.** A payment may be held whose order had closed already — dropped unpaid in time, or paid
another way. It is «لغوشده» and marked held, listed under «نگه داشته شده» and counted on the dashboard until you decide it.

1. Look it up in the gateway's panel (one opened under an old merchant code or key, under that one).
2. Give the customer what is theirs by hand, as above.
3. Press «لغو پرداخت». It asks «پرداخت #… تسویه‌شده ثبت شود؟», and its button is «ثبت تسویه»: it cancels and moves nothing and
   tells nobody. Your name and your note go on the payment — the customer sees the note beside it on their account —, and
   it leaves the held list.

The customer is told by a message when money came in, or when a transaction or a hash was named on the payment. Its words
say what the shop knows: that support has the payment, that the shop could not confirm it by itself — as for a transfer
that may be a stranger's —, or that the gateway gives the money back. Otherwise they learn of it when they ask: when the
gateway gives the money back and no transaction was named, and for one under an old code or key, since most never paid
that page.

**Back in the list.** A payment you cancelled may be held after that: its gateway having said since that money came, or —
one held before too — a transfer of its own having come to your own wallet. It is then listed under «نگه داشته شده» again:
what it is held for is new, and of the second its card says so. Settle it as above, and press «لغو پرداخت» once more. A
payment at a gateway that was held before you cancelled it does not come back ([Payment
methods](Payment-Methods.md#a-payment-held-for-you)).

## Orders

«سفارش‌ها»: every order. The tabs are «همه», **«نیازمند رسیدگی»**, «در انتظار پرداخت», «تکمیل‌شده», «لغوشده» and
«بازپرداخت‌شده». Filter by «نوع», «تاریخ» (the days it was placed) and a customer; search by an order's number, a
customer, a plan or a service's name (`#12` is order 12 alone); sort by «مبلغ» or «زمان». The line above the list says how
many were sold — paid and not given back, a failed delivery waiting for its retry too — and what they kept, «(بعد از
بازپرداخت)»: an order part of which a service's delete gave back counts what is left, as the daily report and loyalty
count it (its row shows its whole amount, with «بازپرداخت …» under it).

**«پرداخت به ازای مصرف»** among them is no order anybody placed: it gathers what one customer's wallet paid for usage in one
month of the Persian calendar, made by the shop once the month is over — or at once, when their last such service is
deleted — for the rewards to count ([Pay as you go](Pay-As-You-Go.md#the-monthly-order-and-rewards)). It is paid as it is
made, says the month's traffic, and is never refunded: each charge took its money already. Money given back for it is a
wallet increase by hand ([Customers](Customers.md#the-wallet)).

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
- for a renewal onto another plan, «پلن: A ← B» — A the plan the service left, B its own
  ([Services](Services.md#renewing-on-another-plan)); for a renewal a newer one replaced before its period began,
  «جایگزین‌شده با: سفارش #… — مبلغش برنگشت» (refunded since: «— مبلغش با بازپرداخت برگشت»), and on the newer one
  «جایگزین: سفارش #…» — each a link to that order ([Services](Services.md#renewals));
- why it failed or was cancelled; a delivered order handed over without something — configs a panel did not give
  beside the link ([what customers get](Servers.md#what-customers-get)) — says so to you alone, under «تحویل شد، ولی»;
- when it was placed, paid and delivered;
- the gifts it came with, under «هدیه»: each with its offer and what became of it, and «دوباره بده» on one that could not
  be given ([Gifts with a purchase](Purchase-Gifts.md#giving-a-gift-again)); a free service that came as a gift has an
  order of its own, which says «هدیه همراه: سفارش #…»;
- for an order priced exactly in other currencies, «قیمت ارزی» ([above](#a-payment-in-another-currency));
- its payments, each a link to the payments screen, where receipts, refunds and reminders are.

The list's «بابت» says the same; a service's extra shows as its amount over the service's name. Under the amount, «۲ هدیه»
counts the gifts of an order, and «هدیه داده‌نشده دارد» marks one with a gift waiting for you. Two operations belong
to the order:

- **«تلاش دوباره برای تحویل»** — at one press: the delivery again, once whatever stopped it is fixed (the server back, the
  agent's traffic bought). The customer hears of it only when it works; failing again, the dialog says why and stays. A
  delivery another process is doing right now is not started twice. A renewal that another renewal of the service came
  ahead of meanwhile is not delivered but cancelled, its money to the wallet («… تحویل نشد و لغو شد»,
  [above](#a-renewal-not-delivered)).
- **«لغو سفارش»** — for an order not paid yet, a receipt in review included. It asks for an optional note (the question
  counts the receipts waiting for review it will drop), cancels every attempt to pay the order, then the order. The
  customer is told when they had started paying it, nobody otherwise. An order paid at that very moment is not
  cancelled: the dialog says what came of it, and nothing of it is dropped — a receipt in review stays yours to decide.

**Why a delivery fails** is the order's «خطای تحویل»:

- a panel's failure: the full diagnosis for you (its address, its answer, in any shop), a short word for anyone else who
  reads the order (an agent, the shop's admins on its website);
- a rule's refusal: no server can sell the plan now; the agent's traffic is short (the agent is told in the main bot);
  the service would end after [the last day](Services.md#watch-out-for) the shop can keep;
- a sale whose panel cannot say whether it made the service's client — no answer came, or the shop's process died half
  way —: the reason names the client («شاید کلاینت … روی پنل ساخته شده باشد. …»). «تلاش دوباره برای تحویل» looks for it
  there first and hands over that very one, or makes it when it is not there; if you give the money back instead, delete
  it on the panel yourself;
- on a server that sells packages: a purchase that may have been made though the shop does not know it — «ممکن است پکیج
  روی پنل خریده شده باشد؛ پیش از تلاش دوباره، پنل را بررسی کنید.»: look on the panel. A sale's retry asks the panel for
  the client by its name first, hands it over when it is there, and buys only when it is not; a renewal's or extra days'
  buys again, so retry those only when the panel did not take them
  ([Servers](Servers.md#a-server-that-sells-packages)) —; a renewal by a plan whose package
  there is gone or no longer the plan's, or with none there
  ([Services](Services.md#a-service-on-a-server-that-sells-packages)); or a sale or renewal the panel refused for want
  of the shop's credit («اعتبار حساب فروشگاه در پنل برای این کار کافی نیست.»): top it up on the panel, then retry;
- «تحویل با خطای داخلی برنامه متوقف شد؛ …»: a fault of the shop's own, whose details are in the log.

The report group's «خطاها» says it the same way: the diagnosis in the main bot's group, the short word in an agent's.

**The customer's own message** never shows your note. For a failed delivery it says the payment is recorded and support
will finish the order, with nothing to pay again.

**Two paid orders are never delivered, and need nothing from you**: the shop cancels them, puts what was paid in the
customer's wallet, and tells the customer why and the report group's «شارژ کیف پول».

- A renewal or an extra of a service [handed to another customer](Services.md#handing-a-service-to-another-customer)
  since it was ordered: nothing is added to the new customer's service, and the money goes to the one who paid («⚠️ پرداخت
  سفارش #… ثبت شد، ولی سرویس … پیش از انجام آن به حساب دیگری منتقل شد و دیگر سرویس شما نیست؛ …»).
- An order made for a first purchase — at the [first-purchase price](Plans.md#first-purchase-price) or with a
  first-purchase-only code — paid after another purchase of the customer's («⚠️ پرداخت سفارش #… ثبت شد، ولی سفارش انجام
  نشد: قیمت یا کد تخفیف آن مخصوص خرید اول بود …»).

If its panel may have done it already — the shop's process died half way — such an order fails instead, and its note asks
you to give the money back ([refunds](#refunds)) once you have looked on the panel.

## Orders support makes

**«افزودن سفارش»**, in the menu at the top of a customer's page ([Customers](Customers.md#a-customers-page)), makes them a
service by hand — one they paid you for in cash, a gift, a replacement — and delivers it at once. Its dialog asks:

- **what**: «پلن» — one of the shop's plans, switched on or off, and one priced in a currency whose rate is not usable
  now too ([Exchange rates](Exchange-Rates.md#while-a-currency-cannot-be-used)): you set the amount — or «سرویس دلخواه»:
  your own «حجم (گیگابایت)», «مدت (روز)» and «تعداد کاربر», each 0 for no limit (an unlimited, never-ending service is
  0, 0, 0);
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
- **«هدیه‌های پلن هم داده شود»**, on until you switch it off, when the plan brings this customer
  [gifts](Purchase-Gifts.md) and the order is not «رایگان»: it lists exactly what they would get, for you to pick where
  they could. In the bot it is the button «🎁 بدون هدیه‌های پلن», and back. Gifts that changed meanwhile are said,
  nothing made, for you to look again;
- **«یادداشت»** (optional): kept on the order and said in the report group; the customer does not see it.

For a «پرداخت به ازای مصرف» plan the amount is its creation fee, whichever way it is paid; the usage is the customer's wallet's
to pay, and the service is made switched off while that wallet cannot ([Pay as you
go](Pay-As-You-Go.md#when-a-service-goes-off-and-comes-back)). An agent's shop makes one only while its traffic is not
used up.

A box under the form says what it will deliver before you press **«ثبت و تحویل سفارش»**. The service is made there and
then. The customer gets it as from any purchase («✅ سرویس شما آماده است» with its link, configs or username and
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

**What goes back** is what the payment was worth — its Toman; for one asked in another currency, its sum at its rate,
never the order's Toman ([above](#a-payment-in-another-currency)) — less the cashback its order earned. Its confirmation
says it in figures: «این پرداخت 3.00 USD به نرخ هر USD ۱۰۰٬۰۰۰ تومان بود: ارزش آن، ۳۰۰٬۰۰۰ تومان، منهای ۱۵٬۰۰۰ تومان
کش‌بکی که سفارش گرفته، یعنی ۲۸۵٬۰۰۰ تومان، به کیف پول مشتری برمی‌گردد …» — and that nothing goes back when the
cashback took it all. The bot's refund question says the same.

**An order never delivered** — paid, and its delivery failed or not begun — gave nothing, so nothing is taken back from
its buyer, whatever it was for: the money alone goes back (a top-up's outside the shop, its wallet untouched). The
question says so — «این سفارش تحویل نشده است، پس چیزی از مشتری پس گرفته نمی‌شود؛ بعد از بازپرداخت هم دیگر تحویل داده
نمی‌شود.» A renewal or an extra may have reached its panel all the same, though the shop could not tell. So the panel is
asked first:

- It has what the order gives: the refund is refused («تحویل این سفارش ناموفق مانده است، ولی زمان، حجم یا تعداد کاربر آن
  روی پنل به سرویس اضافه شده است؛ …»). Press «تلاش دوباره برای تحویل» first, which gives nothing twice, then
  refund: what it gave is taken back. A renewal of a service you switched off is not delivered while it is off, and the
  refusal says so: switch the service on, which delivers the renewal by itself, refund, then switch it off again.
- It does not have it: the refund goes through.
- It cannot be asked: the refund goes through all the same — a dead server keeps nobody's money —, and the shop's log says
  that the panel may still hold what was paid for. Look at the service on the panel once it is back.

**The order's gifts go back with it.** The wallet credit they gave comes off what goes back, a free service is deleted and
a code not used stops working; the question lists each one («هدیه‌های این سفارش») with what becomes of it, those that stay
included ([Gifts with a purchase](Purchase-Gifts.md#refunds-and-deletes)). Refunding a free service's own order takes the
service away and gives no money: nothing was paid for it.

**A service.** The service the purchase made goes first: its client off its panel and the service off the shop, quietly
(the refund's message says so). Then the amount goes into the customer's wallet («بازگشت وجه پرداخت #12»), less the
cashback the order earned, if any ([Cashback](Loyalty-Cashback-And-Draws.md#a-refund)). In an agent's shop the traffic
the sale drew goes back into the agent's pool («بازگشت حجم سفارش بازپرداخت‌شده #12»). It is refused, with nothing
refunded, while:

- its panel does not answer. The refusal says what the panel said: delete the service from
  [its dialog](Services.md#when-the-panel-fails-a-delete) with «حذف فقط از فروشگاه», then refund. When the panel gave no
  answer and may have done it all the same, the refusal says that instead («شاید سرویس این سفارش روی پنلش تغییر کرده
  باشد، ولی چیزی بازپرداخت نشد: …»), for a renewal and an extra too: look at the service on the panel, then refund
  again — nothing is taken twice;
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

**A «پرداخت به ازای مصرف» purchase** is refunded as a service is: what the client used last is read and charged first, then the
service is deleted and the creation fee goes back. The usage already charged does not, nor is a month's usage order ever
refunded.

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

**Renewals that replaced or were replaced** ([Services](Services.md#renewals)):

- **A renewal a newer one replaced** had its days and traffic taken off when it was replaced: its refund gives back the
  money alone and changes nothing on the service, whatever it is now — handed to another customer, its panel not
  answering. Its confirmation says so, and its order then reads «— مبلغش با بازپرداخت برگشت».
- **A renewal that replaced others** takes back what it gave; those it replaced stay replaced — their days and traffic
  do not come back, and a refund of one gives its money alone —, as its confirmation says («سفارش #… که این تمدید جایش
  را گرفت جایگزین‌شده می‌ماند: …»).
- **A renewal onto another plan** puts the plan the service left back, while no later renewal of the service stands
  and that plan is still there.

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

**A renewal that took a service from limited traffic to unlimited** is not refunded this way either while the service is
on a server whose panel holds no traffic limit ([Servers](Servers.md#a-server-whose-panel-holds-no-traffic-limit)),
since taking it back would bring the limit back: move the service to another server and refund again, or give the money
back yourself.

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
- **Order does not matter.** A service's renewals and extras, refunded in any order, leave it where it was before them
  — but for what a replaced renewal gave, which left the service as it was replaced (above).
- **Once.** What it gave is taken back once: a refund refused after it (decided meanwhile) takes nothing more the next
  time. A service support switched off stays off; one its panel switched off as it ran out runs again when what the
  refund gives back — what a reset had replaced — leaves it time and traffic.
- **Nothing given, nothing taken.** One never delivered (its delivery failed) gave nothing, and nothing is taken back —
  while its panel has it all the same, it is delivered first ([above](#refunds)); a service gone already has nothing to
  take back either.

**A service handed to another customer since** ([a transfer](Services.md#handing-a-service-to-another-customer)). A
purchase, a renewal or an extra of it is refused, with nothing refunded or taken: it is someone else's now (a renewal a
newer one replaced excepted: its money alone comes back, as above). Take it back
by hand first — delete it, or hand it back to the buyer — and refund again, or give the money back yourself through the
buyer's wallet. Two accounts merged into one stay the same customer: their orders go with their services.

**A top-up of the wallet.** Give the money back yourself, outside the shop: the refund takes what the wallet got out of it.

- It is refused once the customer spent it (an agent's credit counting), or once a wallet in debt holds less than the
  top-up; the refusal says so.
- A top-up never delivered moves nothing in the wallet, and the customer is told their balance did not change.
- **The commission it earned the customer's referrer comes back** out of the referrer's wallet («برگشت پورسانت زیرمجموعه
  (پرداخت #12)»), and the referrer is told. The refund's question, in the panel and in the bot, says how much it is
  before you confirm. A referrer who spent it stops the refund, which says their balance
  ([Referrals](Referrals.md#what-earns-a-commission)).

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
- **Unpaid orders** expire ([below](#unpaid-orders-expire)).
- **Gifts left behind** — a gift that could not be given with its order's delivery is tried again, further apart each
  time, for three days — a free service whose server's services are stopped, until they run again —; then the report
  group is told, and it waits for you ([Gifts with a purchase](Purchase-Gifts.md#when-each-gift-arrives)).
- **Receipts approved by themselves** — a card's review window
  ([Payment methods](Payment-Methods.md#approving-receipts-by-themselves)).
- **Online payments asked about** — a payment on an online gateway that is not paid yet (failed with its page, or
  cancelled with its order, too) is asked about every few minutes while its page is open — for NextPay, PayPing, PayStar
  and Vandar, until the time they give the shop to verify it has passed too —, and every quarter of an hour for two
  hours after, should its callback (or webhook) never come. Variza is not asked: its webhook's word is read instead, and
  BitPay.ir only with what the customer's return named (or the transaction id support gives). A payment still waiting
  after that is given up on — unless its gateway said money came in on it: that one is asked about until 48 hours after
  its page closed, then held for you — at once, should the gateway close it before. A held payment is asked about no
  more ([Payment methods](Payment-Methods.md#every-online-gateway)).
- **Transactions named on a payment** — by a customer's return, by its gateway's webhook (Crypto Pay, NOWPayments,
  Telegram Stars) or by you — are asked about until the gateway answers, 24 hours from the last one at most, and a
  transfer's hash for all of those 24 hours, whatever became of the order. This does not keep the order open: money
  found once it closed goes to the wallet.
- **Late transfers to your own wallet** are looked for until 48 hours after a payment's time ended, about every
  quarter of an hour even if «فاصله پرسیدن، صفحه بسته» is set longer. One sent long after that time pays only while it is
  still worth the sum, and is held for you otherwise ([Payment methods](Payment-Methods.md#money-that-comes-late)).

### Unpaid orders expire

An order nobody paid, with nothing done to it or its payments for **48 hours** by default, is cancelled at the next run of
«کنار گذاشتن سفارش‌های رهاشده», every ten minutes by default. You set the time in «مهلت سفارش پرداخت‌نشده», in minutes: 10 to
43200 (30 days). An order made with a discount code, or with a place in an offer of gifts that only so many orders may
have, goes sooner ([Discounts](Discounts.md#uses-and-giving-them-back)). Within a day of that moment, the bot's card and the
mini app's pay screen say until when it may be paid.

**These wait, since their money may be on its way:**

- one whose receipt is with you, or whose card payment went to
  [support's private chat](Bot-Settings.md#card-to-card-payments);
- one a bank deposit was held for, its customer on the method's
  [block list](Payment-Methods.md#who-may-use-a-method);
- one whose online gateway's page is open, or closed while the shop still asks the gateway about it (two hours by
  default, «پرسیدن پس از بسته شدن صفحه»; NextPay, PayPing, PayStar and Vandar have the time they give to verify a
  payment first, and a payment to your own wallet half an hour);
- one whose gateway has money in for it, not settled yet, and one whose online payment is
  [held for you](#a-payment-held-for-support).

**So 30 minutes is safe for card to card**, and gives a card's daily room back sooner; an online order lives on past it while
its gateway may still confirm the money.

It goes quietly: nobody is told, and its rows, a rejected receipt's reason and the receipts uploaded for it on the website
are kept — the pictures for 90 days. A receipt sent for it afterwards is not taken: the customer is told the time had run
out, and to send it in «پشتیبانی» if they paid (the bot text «رسید پس از پایان مهلت پرداخت»). A bank SMS of its sum within
three days names it ([Payment methods](Payment-Methods.md#confirmed-by-the-banks-sms)).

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
- **A transaction's hash is no proof of who paid.** Before you give a customer their due for a transfer to your own
  wallet, make sure that it is theirs, and that you have not given it already on another payment.

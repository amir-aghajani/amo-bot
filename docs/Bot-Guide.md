[فارسی](fa/Bot-Guide.md)

# Bot guide

What the bot offers a customer and its admins. Every shop's bot — the main one and each agent's — works the same way, in
its own shop, with its own wording: you (or the agent) reword every text a customer reads and arrange the menu ([Bot texts
and keyboards](Bot-Texts-And-Keyboards.md)). The labels below are the shop's defaults. Buttons that share a row read
right to left, as Persian does: the first one is on the right.

## Before the menu

`/start` (or `/menu`) greets the customer by their Telegram name, with the menu. On the way, in this order:

1. **A banned customer** gets one answer to everything: their account is blocked ([Customers](Customers.md#banning)).
2. **The bot switched off** — «⛔️ ربات فعلا غیرفعال است…», the menu taken away ([Bot settings](Bot-Settings.md#general)).
3. **The phone**, when the shop asks it — «📱 ارسال شماره موبایل», their own Telegram number, once.
4. **The channels**, when the shop asks them — a button per channel to join, then «✅ عضو شدم».

The bot's admins pass 2 to 4, and so does whoever manages the shop from the bot (your linked Telegram account, an agent
in their own bot), and the `/start` of your open owner's link. A first `/start` from an invite link makes the newcomer the link owner's referral, before
any of these ([Referrals](Referrals.md)). A `/start` from the test link (`?start=usertest`) that 2 to 4 hold back waits
in the chat for an hour: the test screen opens once the customer gets through — the number sent, «✅ عضو شدم», or a
`/start` or `/menu` in that hour ([a free test](#a-free-test)).

Anything the bot does not understand — a word typed, a button of a screen long gone — is answered «متوجه نشدم؛ یکی از
گزینه‌های منوی زیر را انتخاب کنید.» with the menu. A chat that sends more than 20 updates in ten seconds is not answered
while it keeps on.

Two more commands work in every shop's bot, once 1 to 4 let the customer through: **`/paysupport`** opens «پشتیبانی», as
the menu's button does ([support](#support)), and **`/terms`** answers with the shop's terms, the text «شرایط فروشگاه».
Telegram asks both of a bot that sells for Stars ([Telegram Stars](Payment-Methods.md#telegram-stars)); the bot answers
them whatever the shop is paid with. What `/terms` says at first is general: write your own terms in it ([Bot texts and
keyboards](Bot-Texts-And-Keyboards.md)).

## For customers

| Button | What it opens |
|---|---|
| «🔐 خرید اشتراک» | [Buying](#buying) |
| «📱 اپلیکیشن فروشگاه» | While the shop's mini app is on: the app, where the customer does all of this and more in their own account ([Mini app](Mini-App.md)) — with inline buttons at once; from the keyboard under the text field, a screen with «📱 باز کردن اپلیکیشن», which opens it. The button beside the message box opens it too, while the shop keeps it for the app |
| «🧪 اکانت تست» | While the shop gives tests: the servers giving one now, each with its traffic and term; a tap makes one ([a free test](#a-free-test)) |
| «🛍️ سرویس‌های من» | The services running or stopped with their server (and those waiting for their first connection), newest first, five a page, each under the name the customer gave it beside its client's, «گوشی من (amir_1)», when they gave it one in the mini app or on the website; each opens [its screen](#a-services-screen). While the shop takes services by their link, «➕ افزودن سرویس» under them ([adding a service by its link](#adding-a-service-by-its-link)) |
| «♻️ تمدید سرویس» | The services that may be renewed — running or ended, on a plan still there, or without a plan (added by their link, or built) to pick what to renew them on —, five a page; each opens its renewal ([renewing](#renewing)) |
| «💰 کیف پول + شارژ» | The balance («… تومان بدهی» for a debt; an agent's credit), the loyalty tier while the shop has tiers, the latest five lines, «➕ افزایش موجودی» ([the wallet](#the-wallet)) and, while the shop offers it, «💸 انتقال موجودی» on its left ([sending money](#sending-money-to-another-customer)) |
| «👥 زیرمجموعه‌گیری» | The invite link (a tap copies it), the terms (the start gift and the plan reward while they are on), what it brought, «📤 ارسال لینک برای دوستان» — while the program runs ([Referrals](Referrals.md)) |
| «📚 آموزش» | The shop's intro to connecting, with a button for each device («🤖 اندروید», «🍏 آیفون و آیپد»…), two a row; a device lists its apps (⭐ before the one the shop suggests), and an app sends its pictures and videos («⏳ در حال فرستادن آموزش…» meanwhile; a second tap sends nothing twice), then its steps with its install links as buttons and «⬅️ بازگشت» to the device. With no device set up, the intro alone ([Tutorials](Tutorials.md#what-customers-see)). A service's screen leads to it too: «📚 آموزش اتصال» ([below](#a-services-screen)) |
| «☎️ پشتیبانی» | Your contact, and the tickets ([support](#support)) |
| «🤝 نمایندگی» | The main bot only, while the program runs: the agency's terms and «📝 درخواست نمایندگی»; an agent's account — with their agency's end, this month's traffic bought against their monthly minimum, and why their bot sells nothing when it does not —, and «🔄 درخواست تمدید نمایندگی» while their agency has an end (one waiting says «⏳ درخواست تمدید نمایندگی شما در حال بررسی است.» in its place; a press that files nothing says why in a popup) ([Agency](Agency.md#renewing-an-agency)) |
| «🎁 کد هدیه» | While gift codes are on: a code typed is redeemed — Toman into the wallet, or a plan's service ([Gift codes](Gift-Codes-And-Lucky-Wheel.md#how-a-customer-uses-a-code)) |
| «🎡 گردونه شانس» | While the wheel is on: its prizes, what a spin costs, and «🎡 بچرخان» — or when the next spin is ([The lucky wheel](Gift-Codes-And-Lucky-Wheel.md#a-spin)) |

Prices below are written in full Toman, as the bot shows them by default. A shop may show them otherwise — «۸۸۰ ت» or
«۸۸۰ هزار تومان» for «۸۸۰٬۰۰۰ تومان», its messages in one display and its buttons in another —, while a sum to pay to
the digit (a card-to-card transfer's, a gateway's) is always full Toman ([Bot settings](Bot-Settings.md#prices)).

### Amounts typed

Wherever the bot waits for a number — the GB or days of a service the customer builds, extra traffic, time or devices,
a wallet top-up, the amount of a transfer, an agent's traffic — the customer may type it as they would say it:

- Persian or Latin digits, with or without thousands separators: «۱۵۰٬۰۰۰», «۱۵۰،۰۰۰», `150,000`, `150 000`;
- «هزار» after the number, for money and GB, and «میلیون» for money alone: «۵۰ هزار تومان» is 50,000 Toman, «۲ میلیون
  تومان» 2,000,000 Toman, «۲ هزار گیگ» 2,000 GB (an agent buys traffic by the thousand). Days and devices are digits
  alone;
- a word of the step's own unit at the end: for money Toman («تومان», «تومن», «ت») or Rial («ریال»), GB («گیگ»,
  «گیگابایت», `GB`), days («روز»), devices («کاربر», «نفر», «دستگاه»): «۵۰ هزار تومان», «۲۰ گیگ», «۷ روز», «۲ کاربر».

Money — a top-up, a transfer — is read in the unit the bot's messages show prices in (the shop's «نمایش قیمت»,
[Bot settings](Bot-Settings.md#what-customers-type)); in a shop showing full Toman, as by default, that is Toman:

- a number alone, or with the shop's own unit, counts in that unit: where prices read «۸۸۰ ت», «۸۸۰» and «۸۸۰ ت» are
  880,000 Toman, and «۱۲۰٫۵» is 120,500;
- «هزار» and «میلیون» count as themselves, and «تومان» or «ریال» after the number — where it is not the shop's own unit
  — means just that currency: «۵۰ هزار تومان» is 50,000 Toman and «۸۸۰۰۰۰ ریال» 88,000 Toman. Rial must
  come to whole Toman;
- a price copied from one of the bot's messages reads back as it was.

While the display is not full Toman, a top-up's checkout and a transfer's question say the full Toman beside the amount
— «۸۸۰ ت (۸۸۰٬۰۰۰ تومان)» —, so what was typed is confirmed before anything is paid or sent.

Any other word — «ساعت», `50k`, «ریال» where no money is awaited, or another step's unit («۲۰ روز» where GB are
awaited) — makes it no amount: the step says what it takes, and waits for another.

### Buying

1. **The categories** — when the shop has an active one; then «سایر پلن‌ها» for the rest. Otherwise the plans at once.
2. **The plans** that can be delivered today — in an agent's bot, those their traffic covers, on the servers and of the
   plans the main shop leaves to it —, each a button of its name, traffic, term and price (the text «دکمه پلن»), in the
   colour and the row width its plan's form gives it. One that brings this customer [a gift](Purchase-Gifts.md) ends with
   🎁. One of the kind «پرداخت به ازای مصرف» says «مصرفی» and its price per
   GB ([a service paid by the wallet](#a-service-paid-by-the-wallet)).
3. **A plan's details** and its locations («🌍 …»): the servers that can sell it now, each in its server's colour and
   row width. The gifts that come with it are under the details: «🎁 هدیه همراه این خرید:»
   ([what the customer sees](Purchase-Gifts.md#what-the-customer-sees)).

   A list longer than one keyboard holds — more than 90 categories, plans or locations — is paged: «بعدی» and «قبلی»
   under it, and «صفحه ۲ از ۳» under its title. «بازگشت» from a plan or a location leads to the list's first page.
4. **The checkout** — what is bought and its price, and a button per way to pay that takes that price (its least and most
   amount, a card method's cards with room left today: [Payment methods](Payment-Methods.md#the-least-and-most-amount);
   with none left, «برای این مبلغ روش پرداختی نیست…» under it). A free plan (price `0`) has one «🎁 دریافت رایگان»
   button instead, which delivers it at once, nothing taken. The plan's note comes under it all when it has one
   («📌 …», [Plans](Plans.md#a-plan)). **Nothing is ordered until a way to pay is picked**; there is no cancel — a
   checkout left alone orders nothing. A way to pay asked in another currency says under it what it asks
   ([below](#prices-in-another-currency)).

   While the shop lets buyers name their service ([Bot settings](Bot-Settings.md#service-usernames)), a line says what it
   will be called — «ترتیبی», the shop's pattern, until they choose — over a button per way: «🔢 ترتیبی», «🎲 رندوم» (a
   name drawn at random, another at each tap) and «✏️ دلخواه» (the name typed next: 3 to 32 English letters, digits, `_`
   and `-`, Persian digits fine; one refused says why, and another is awaited). The name is kept for that checkout,
   through a discount code and back from a card's screen, and the service is delivered with it — or with the pattern's,
   should a service on that server have taken it meanwhile.

   An order that brings gifts lists them on its checkout, «🎁 هدیه این سفارش:». Where the customer may pick one, each is a
   button, the one picked marked ✅ — the first until they pick. Gifts that changed since the checkout was drawn order
   nothing: a way to pay tapped answers «هدیه این سفارش تغییر کرد؛ پیش‌فاکتور تازه را ببینید و دوباره روش پرداخت را
   بزنید.», and the checkout comes again as it is now.

   «🏷 کد تخفیف دارم» asks for a code, and offers the customer's own — those they got as gifts and have not used — as
   buttons: «🎁 کد …».

   A plan whose term would end the service after 17 January 2038 («۲۸ دی ۱۴۱۶») — the last day the shop's dates hold —
   orders nothing: a way to pay tapped turns the checkout into «تاریخ پایان سرویس نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد؛ مدت
   کوتاه‌تری انتخاب کنید.» with «بازگشت».
5. **The way to pay** picked:
   - **The wallet** pays at once, and only the price the checkout showed: the checkout gives way to the service as its
     server delivers it ([a service delivered](#a-service-delivered)) — a QR card of its subscription link, or the link
     as text; its configs; or both. A checkout whose price changed since it was drawn (a sale
     over, a first purchase paid elsewhere) is drawn again at its new price first, and nothing is taken until the
     customer taps again; so is a «🎁 دریافت رایگان» whose plan has a price now, whatever way to pay its button sends. A wallet
     short of the price says how much is missing — a debt counted, which a top-up pays off first —, with «➕ افزایش موجودی».
   - **A card** — see [paying by card](#paying-by-card).
   - **In support's private chat**, while the shop takes card payments there, a card shows no card: the order's number
     and amount, «به پیوی پشتیبانی پیام بدهید: …» with «💬 پیام به پشتیبانی» (when the contact is a handle or a link),
     what comes once support approves it, and the method's note under it all. The bot waits for no receipt; support
     approves the payment in the panel. A payment reminder of such a payment sends them there too, in place of «ارسال
     رسید» — and one of a payment shown a card asks for its receipt here, whatever the shop does now.
   - **An online gateway** — see [paying online](#paying-online).

An order left unpaid expires after 48 hours of nothing, by default — «مهلت سفارش پرداخت‌نشده», in minutes
([the task schedule](Running-In-Production.md#the-task-schedule)) —, except one whose receipt is with support, whose
card payment went to support's private chat, whose card payment a bank deposit was held for (its customer blocked),
whose online page still takes money or is still asked about once it closed, whose online payment has money in at its
gateway, not settled yet, or whose online payment is held for support and still waits.

A method support put the customer on the block list of is not on their checkout; one tapped anyway — a button of a
checkout drawn before — is answered with a popup, «⛔️ این روش پرداخت برای شما فعال نیست؛ روش دیگری انتخاب کنید یا به
پشتیبانی پیام بدهید.» (the text «روش پرداخت برای مشتری بسته است»), and the checkout comes again without it. A method
asking an older account than theirs, or switched off, is not there either — unless they are on its allow list ([Payment
methods](Payment-Methods.md#who-may-use-a-method)).

### Paying by card

The card's screen comes in place of the checkout: the price in Toman, the card's number, its holder, its bank when you
named one, the amount to transfer, and your words. The card is one of the method's cards, picked at random, and always
that one for this payment ([Payment methods](Payment-Methods.md#its-cards-and-their-rotation)). The amount to transfer
is in Rial, ten to the Toman, as Iran's banks count — `1200000` for a price of 120,000 Toman —, in Latin digits without
separators, as a banking app takes it. Under the message, «📋 کپی شماره کارت» and «📋 کپی مبلغ (ریال)» copy the two
numbers; a tap on either number in the text copies it too. While the order would expire within a day, the message ends
with «⏳ مهلت پرداخت: تا ساعت ۱۴:۳۰» — «فردا ساعت …» for tomorrow —, on the shop's clock (the text «مهلت پرداخت سفارش»).

By default the message is protected — it cannot be forwarded, saved or screenshotted — and comes as a message of its own
in place of the checkout, which is deleted (one older than Telegram's 48 hours for deleting loses its buttons instead)
([Bot settings](Bot-Settings.md#card-to-card-payments)).

The customer transfers the money and **sends a picture of the receipt**:

- a photo, or a picture sent as a file (10 MB at most); its caption is their note;
- sent as an album, its first picture is the receipt and the others pass unanswered;
- words typed are answered with a reminder — «عکس رسید پرداخت را بفرستید. برای کار دیگری /menu را بفرستید.» —, and
  anything else that is no picture (a sticker, a voice, another file) with «فقط عکس رسید پذیرفته می‌شود…».

The bot says the receipt is with support — «حداکثر تا … دقیقه دیگر» when its method approves receipts by itself —, and
the verdict comes later as a reply to it ([Orders and payments](Orders-And-Payments.md#receipts)). While a receipt of
theirs waits for review, another receipt or another card payment is refused with «⏳ رسید سفارش #… هنوز در حال بررسی
پشتیبانی است» — the wallet still pays.

Two receipts are not taken, the chat back at the menu:

- one for an order that expired meanwhile: «⌛ مهلت پرداخت این فاکتور (سفارش #…) تمام شده بود؛ اگر واریز کرده‌اید، رسید
  را در «پشتیبانی» بفرستید تا بررسی شود.» (the text «رسید پس از پایان مهلت پرداخت»);
- one from a customer support put on the method's block list: «⛔️ رسید سفارش #… پذیرفته نمی‌شود؛ برای پیگیری به پشتیبانی
  پیام بدهید.» (the text «رسید از مشتری مسدود»), the payment left for support to decide.

### Paying online

An online gateway ([CubePay](Payment-Methods.md#cubepay), [Zarinpal](Payment-Methods.md#zarinpal),
[AtlasPay](Payment-Methods.md#atlaspay), [AbanGateway](Payment-Methods.md#abangateway),
[AqayePardakht](Payment-Methods.md#aqayepardakht), [Variza](Payment-Methods.md#variza),
[Bluepal](Payment-Methods.md#bluepal), [Rialit](Payment-Methods.md#rialit), [Rikhtam's
crypto](Payment-Methods.md#rikhtams-crypto-payments), [NOWPayments](Payment-Methods.md#nowpayments),
[Zibal](Payment-Methods.md#zibal), [NextPay](Payment-Methods.md#nextpay), [BitPay.ir](Payment-Methods.md#bitpayir),
[Vandar](Payment-Methods.md#vandar), [PayPing](Payment-Methods.md#payping), [PayStar](Payment-Methods.md#paystar),
[OxaPay](Payment-Methods.md#oxapay), [Crypto Pay](Payment-Methods.md#crypto-pay),
[CoinPayments](Payment-Methods.md#coinpayments), [Telegram Stars](Payment-Methods.md#telegram-stars)) shows its page in
place of the checkout:

- **«💳 پرداخت آنلاین سفارش #…»** — the exact sum the page asks (a gateway may add a few Toman to the order's, to tell
  transfers apart; the fee you pass on to customers is said apart: «(شامل … کارمزد درگاه)»), until when the page takes
  money («⏳ مهلت پرداخت: تا …», on the shop's clock) and what comes once paid. A gateway asked in another currency —
  NOWPayments, OxaPay, Crypto Pay and CoinPayments in dollars, Telegram Stars in Stars — adds the sum its page asks
  there, «💵 مبلغ به دلار آمریکا: 5.00 USD» (the text «مبلغ ارزی پرداخت آنلاین»), as the payment was made with it
  ([below](#prices-in-another-currency)). A payment in Stars also says that paying accepts the shop's terms, and where
  to read them (`/terms`). BitPay.ir, PayPing and PayStar are asked with what the customer's return from their page brings, so theirs
  asks the customer not to close it and to come back from it: «⚠️ بعد از پرداخت، صفحه درگاه را نبندید و از همان صفحه به
  فروشگاه برگردید …» (the text «بازگشت به فروشگاه بعد از پرداخت آنلاین»).
- **Its buttons** — «💳 پرداخت» (the gateway's page), «🔄 بررسی پرداخت» and «بازگشت» to the checkout. AqayePardakht's,
  Zibal's, Vandar's and PayStar's «💳 پرداخت» opens a page of the shop's first, whose «ورود به درگاه پرداخت» opens the
  gateway's; that of Telegram Stars opens Telegram's own payment sheet.
- **A card to show** — when the gateway gives one (CubePay's «🤖 نمایش کارت در ربات», AtlasPay's «نمایش مستقیم اطلاعات
  پرداخت», AbanGateway's «نمایش کارت در ربات و سایت»), the card — with its holder and its bank when the gateway gave them
  — and the exact sum in Rial come under the page («مبلغ باید دقیقا همین باشد، تا آخرین رقم»), with
  «📋 کپی مبلغ (ریال)» and «📋 کپی شماره کارت», protected as a card transfer's message is.

**No receipt is sent, and none is taken.** The order is delivered once the gateway says it was paid — when it calls the
shop back, when the customer taps «🔄 بررسی پرداخت», or when the shop asks it, every few minutes by default; Variza's
word comes by the webhook it signs, and NOWPayments' notice and Crypto Pay's webhook, which they sign, tell the shop
which payment to ask them about. The customer gets the delivery as any approved payment's notice. Zarinpal,
AqayePardakht, Variza, Bluepal, NOWPayments, Zibal, NextPay, BitPay.ir, Vandar, PayPing, PayStar, OxaPay and
CoinPayments — and AbanGateway and Rikhtam's crypto payments, on a shop at an `https://` address — send the customer's
browser back to a page of the shop's saying what came of it, with «بازگشت به ربات»; a paid invoice of Crypto Pay's shows
a button to that page; from Rialit's page the customer comes back to the bot themselves.

**«🔄 بررسی پرداخت»** answers in a popup — the gateway is asked once in five seconds per payment, and a tap sooner is told
nothing came yet (one whose gateway could not be asked, below, is never told that nothing was paid). When the gateway
answers too late for a popup, the same words come as a message:

| Answer | When |
|---|---|
| «هنوز پرداختی ثبت نشده است…» | Nothing came yet |
| «پرداخت شما رسیده و هنوز در حال بررسی است؛ دوباره پرداخت نکنید…» | Money came in that the gateway still reviews (a receipt at AtlasPay, part of a split AbanGateway sum). A gateway that does not answer just then changes nothing of it |
| «پرداخت شما رسیده و در حال بررسی است؛ دوباره پرداخت نکنید. اگر فقط بخشی از مبلغ را پرداخت کرده‌اید، بقیه را در همان صفحه پرداخت کنید. …» | The same, at a gateway whose page takes a sum in parts (AbanGateway, AtlasPay, CoinPayments), while that page is open |
| «پرداخت شما رسیده و هنوز تایید نشده است؛ دوباره پرداخت نکنید. اگر هنوز در صفحه درگاه هستید، از همان صفحه به فروشگاه برگردید؛ …» | Money came in at PayStar or PayPing, is not confirmed yet, and the customer has not come back from its page: their return lets the shop confirm it, and what is never confirmed the gateway gives back |
| «✅ پرداخت شما تایید شد…» | Paid: the delivery follows as its own message |
| «این پرداخت قبلا تایید شده است» | Paid before |
| «نتیجه پرداخت الان معلوم نشد. اگر پرداخت کرده‌اید، دوباره پرداخت نکنید؛ کمی بعد دوباره «بررسی پرداخت» را بزنید و اگر تایید نشد، به پشتیبانی پیام بدهید.» | The gateway cannot be asked now |
| «فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد؛ اگر پرداخت کرده‌اید دوباره پرداخت نکنید و به پشتیبانی پیام بدهید.» | The payment was opened under a merchant code or key its method has changed since ([Zarinpal](Payment-Methods.md#zarinpal), [Zibal](Payment-Methods.md#zibal), [BitPay.ir](Payment-Methods.md#bitpayir)): the shop does not ask its gateway about it, and holds it for support once its asks end — unless its gateway had already said, under the code or key it was opened with, that it was not paid; a tap sooner than five seconds on it gets it too |
| «این درگاه نتیجه را فقط وقتی به ما می‌دهد که بعد از پرداخت، از صفحه آن به فروشگاه برگردید؛ هنوز بازگشتی ثبت نشده است. اگر پرداخت کرده‌اید و برنگشتید، به پشتیبانی پیام بدهید.» | The page is still open, and its gateway can be asked only with what the customer's return from it brings — none came yet ([BitPay.ir](Payment-Methods.md#bitpayir)); a tap sooner than five seconds on such a payment, or on one closed so, gets it too |
| «پرداخت شما برای بررسی به پشتیبانی رسید؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.» | The payment is [held for support](Payment-Methods.md#a-payment-held-for-you) — one its gateway never verified and gives the money back reads «درگاه این پرداخت را تایید نکرد و مبلغ آن را به حساب شما برمی‌گرداند؛ …» in its place, or, where the page asked another currency (NOWPayments, OxaPay, CoinPayments), «… مبلغ آن را برمی‌گرداند. اگر در صفحه درگاه ایمیل داده‌اید، ایمیلتان را ببینید؛ …», for the money may have to be claimed from there |

**What becomes of the page:**

- Answered paid, it turns into «✅ پرداخت آنلاین سفارش #… تایید شد.», its buttons and card gone.
- Its time run out, it turns into «⌛ مهلت پرداخت سفارش #… تمام شد و پرداختی ثبت نشد…» with «بازگشت» to the order's
  checkout, where the same way to pay opens a new page. On a gateway asked only with what the customer's return brings,
  and no return came, it says instead that nobody knows whether it was paid: «⌛ مهلت پرداخت سفارش #… در صفحه درگاه تمام شد و
  معلوم نیست پرداخت شده است یا نه: …» — should they have paid, not to pay again but to write to support, who check it in
  the gateway's panel —, with «💬 پیام به پشتیبانی» and «بازگشت» (to the checkout while the order is open).
- Its order closed meanwhile (paid another way, cancelled, expired), it turns into «این سفارش دیگر قابل پرداخت نیست.» —
  for [a coin](#paying-with-a-coin), with when to give the transaction's hash and «🔎 ثبت هش تراکنش» under it.
- While money is in on it that its gateway has not settled, choosing the same way to pay again opens no other page. The
  customer reads the words above in its place. On a gateway whose page takes a sum in parts (AbanGateway, AtlasPay,
  CoinPayments), and while that page is open, «💳 پرداخت» leads back to it: «اگر فقط بخشی از مبلغ را پرداخت کرده‌اید،
  بقیه آن را با دکمه زیر در همان صفحه پرداخت کنید.» On a gateway whose page opens once (Vandar, PayStar) they read «⏳
  پرداخت سفارش #… به درگاه رسیده و در حال تایید است؛ دوباره پرداخت نکنید.»
- The checkout opens a new page whenever the old one has three minutes or less left, once the gateway has been asked
  about the old one (paid there, the order is delivered instead); until then it shows the same page again.

A gateway that will not open a page says «پرداخت انجام نشد: درگاه پرداخت الان در دسترس نیست…» with «بازگشت» — a coin's
method, or Telegram Stars, «پرداخت انجام نشد: این روش پرداخت الان در دسترس نیست…» —; nothing is paid, and its own reason
is in the shop's log. An order whose payment is held for support is paid no other way while
that payment waits: paying it again, by any way, says the same «پرداخت شما برای بررسی به پشتیبانی رسید؛ …», with «💬 پیام
به پشتیبانی» and «بازگشت», and nothing is paid. Once support cancels that payment, it holds nothing more. When the shop
holds a payment by itself, and not in answer to the customer, they get a message, with «💬 پیام به پشتیبانی» ([what the
bot tells a customer by itself](#what-the-bot-tells-a-customer-by-itself)).

### Paying with a coin

A method that takes a coin [straight to your own wallet](Payment-Methods.md#straight-to-your-own-wallet) (TON, TRON, BNB
Smart Chain) has no gateway's page. In place of the checkout the bot shows «🪙 پرداخت سفارش #…»: the order's Toman and
until when (60 minutes), then what to send — «ارز», «شبکه», «مقدار», «آدرس» and, on TON, «کامنت (Memo)». A tap copies
the amount, the address or the comment. It warns that exactly this amount must arrive, on this network alone, and to add
the exchange's fee on top should the exchange take it off the amount.

| Button | What it does |
|---|---|
| «📋 کپی مقدار», «📋 کپی آدرس», on TON «📋 کپی کامنت» | Copy each value |
| «📷 کد QR آدرس» | Opens a page of the shop's with the address's QR code and the same facts. The code holds the address alone |
| «🔄 بررسی پرداخت» | Looks for the transfer now, once in five seconds at the most |
| «🔎 ثبت هش تراکنش» | Asks for the transaction's hash, or a link to it |
| «بازگشت» | Back to the checkout |

No receipt is sent. The shop finds the transfer by itself, a few minutes after it arrives, and the delivery comes as its
own message.

**«🔄 بررسی پرداخت»** answers in a popup:

| Answer | When |
|---|---|
| «هنوز واریزی با این مقدار پیدا نشده است؛ …» | No transfer of this amount yet |
| «تراکنش شما پیدا شد و شبکه هنوز آن را تایید می‌کند؛ دوباره پرداخت نکنید. …» | Found, not final yet |
| «⚠️ واریز رسیده به اندازه کل مبلغ نیست و واریزها جمع نمی‌شوند. …» | On TON: a transfer with the payment's comment is final and less than the order's price, and the payment's time is not up ([below](#paying-with-a-coin)) |
| «⚠️ واریزی که برای سفارش #… رسید به اندازه کل مبلغ نیست و مهلت آن تمام شده است. …» | The same, its time up: nothing more is to be sent, and support has the way on |
| «الان معلوم نیست کل مبلغ رسیده است یا نه، چون شبکه جواب نمی‌دهد. …» | A transfer of less came before, its time is not up, and the network cannot be read now: one who sent the whole sum is not to send it again. The address stays |
| «شبکه الان جواب نمی‌دهد. اگر فرستاده‌اید، دوباره پرداخت نکنید؛ …» | The network cannot be read now |
| «✅ پرداخت شما تایید شد…» | Paid: the delivery follows |
| «پرداخت شما برای بررسی به پشتیبانی رسید؛ …» | [Held for support](Payment-Methods.md#what-is-held-for-you) |

Its time run out with nothing found, the message turns into «⌛ مهلت پرداخت سفارش #… تمام شد و واریزی با مقدار آن پیدا
نشد.»: one who sent the coin is not to pay again but to give its hash, by the same button; one who did not goes back and
picks a way to pay.

**A transfer of less than the price**, on TON: choosing the same way to pay again shows the page above once more — amount,
address, comment and their buttons — under the warning, with «💬 پیام به پشتیبانی». The customer sends the whole sum again,
at once and with the same comment, before the time is up, since transfers are not added up. A network that does not
answer meanwhile changes nothing of this: the address stays, and «🔄 بررسی پرداخت» says that it is not known now whether
the whole sum came, and that one who sent it is not to send it again. The address goes when a new transfer is seen on its
way, or when the time is up: the bot then sends them to support.

**The hash.** After «🔎 ثبت هش تراکنش» the bot waits for the hash (TxID), or a link with it. What is no hash is refused
with why, and the bot goes on waiting; five in ten minutes are taken at the most. Then:

- it is this payment's: «✅ پرداخت آنلاین سفارش #… تایید شد.», and the delivery;
- found, not final yet: the same words as above;
- on TON, given while less than the order's price has come and the time is not up, and the whole sum not found with it —
  be it the hash of that short transfer or of the whole sum, not seen yet —: «🔎 هش ثبت شد، ولی هنوز واریزی به اندازه کل مبلغ این پرداخت پیدا نشده است. …» One who sent the whole sum
  does not send it again and waits a few minutes; one who did not still sends it. With the time up, they are sent to support;
- nothing found with it: «🔎 هش ثبت شد، ولی هنوز واریزی با آن برای این پرداخت پیدا نشده است. دوباره پرداخت نکنید. …» —
  the shop goes on looking for 24 hours and writes if it finds the transfer; with no word by then, the customer takes
  the same hash to support, whose button is there. With the payment's time over, and the transaction one that brought
  this payment nothing: «🔎 هش ثبت شد، ولی واریزی با آن … پیدا نشد و مهلت این پرداخت تمام شده است. …»;
- the network not answering: «⏳ هش ثبت شد، ولی شبکه الان جواب نمی‌دهد. …», with the same 24 hours; after a transfer of
  less, while the time is not up, «⏳ هش ثبت شد، ولی شبکه الان جواب نمی‌دهد و معلوم نیست کل مبلغ این پرداخت رسیده است یا نه. …»: one who
  sent the whole sum does not send it again, one who did not still sends it; or, when the hash could not be kept, that
  they give it again in a few minutes;
- a transfer of another amount that is nobody's: the payment goes to support, and the customer reads so.

### An agent's bot whose selling is suspended

An agent's bot whose selling the main shop suspended
([Agency](Agency.md#the-terms-of-selling-an-end-and-a-monthly-minimum)) sells nothing new: «خرید اشتراک» says «🛑 فعلا
خرید، تمدید و اکانت تست در این ربات ممکن نیست…» (a text the agent may reword, a message's) in place of the plans. So do a
renewal, extra traffic, time or devices, a wallet top-up — whose «➕ افزایش موجودی» leaves «کیف پول» meanwhile —, a free
test and a checkout drawn before, each in place of the screen with «بازگشت». The lucky wheel draws only its Toman and
«پوچ» slices, and a gift code worth a service says it waits. Its customers' services keep working, a receipt sent for an
order made before is still reviewed, and what was paid is delivered.

### A service the customer builds

In the main bot, while «سرویس دلخواه» is on ([Custom services](Custom-Services.md)), «🛠 ساخت سرویس دلخواه» stands under
the plans (or the categories), even when no plan is on sale:

1. **The GB** — each gigabyte's price by its tiers, and a button per amount offered, two a row; any amount within the
   bounds may be typed instead ([amounts typed](#amounts-typed)). One outside them is refused, saying them, and another
   is awaited.
2. **The days** — the same, for the days; «بازگشت» to the GB.
3. **The server** — a button per server it is built on now; with only one, this step is skipped.
4. **The checkout** — the GB and their price, the days and theirs (each whole at the rate of its tier, the two added),
   the devices, the server and what is paid after the customer's discounts, with «🏷 کد تخفیف دارم» and the ways to pay.
   Then as any purchase: the service comes with no plan, named «سرویس دلخواه» where a plan's name would be.

A step tapped after the bounds changed shows that step again; once nothing may be built, the bot says so, with
«بازگشت» to the plans. A payment reminder's «پرداخت دوباره» opens the checkout of what was built, as it is priced now, with its discount code
while it holds.

### Prices in another currency

A price you write in another currency ([Exchange rates](Exchange-Rates.md)) reaches the customer in Toman, as every
price does: the plans, the extras and a service built show and charge their Toman at the rate, and nothing says what
currency they were written in. Two things more are said:

- **A way to pay asked in another currency** — NOWPayments, OxaPay, Crypto Pay and CoinPayments in dollars, Telegram
  Stars in Stars, the methods straight to your own wallet in their coin — gets a line under the checkout: «💵
  NOWPayments: 5.00 USD» (a bot text, «مبلغ روش پرداخت ارزی»), what it would ask now — a price written exactly in its
  currency as it is, after the discounts, the rest converted at the rate ([Payment
  methods](Payment-Methods.md#a-method-that-asks-in-another-currency)). Nothing for a free checkout.
- **Its pay page** says the sum again, as the payment keeps it: «💵 مبلغ به دلار آمریکا: 5.00 USD» ([paying
  online](#paying-online)).

While a currency's rate is not usable — switched off, waiting for its first rate, too old
([Exchange rates](Exchange-Rates.md#while-a-currency-cannot-be-used)) —, what is priced in it waits, in the same words
everywhere, «قیمت این مورد به … است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.»:

- its plans leave the purchase lists, and a plan's button from before says those words;
- a service on such a plan is not renewed on it — the renewal says those words, over the other plans to pick where there
  are —, and «🔁 تمدید خودکار» is not offered for it meanwhile (a tap on it from before says those words in a popup)
  nor charged: its customer is reminded of the end instead;
- its extras and the builder are not offered, a checkout of them saying those words;
- a way to pay in that currency without a rate of its own is not on the checkout; one tapped on a checkout drawn before
  says ««…» به … پرداخت می‌شود و نرخ آن فعلا در دسترس نیست؛ روش دیگری انتخاب کنید.» in a popup.

A plan whose price cannot be worked out at a rate that is usable says «قیمت این پلن الان در دسترس نیست؛ به پشتیبانی
پیام بدهید.» instead ([Plans](Plans.md#a-price-in-another-currency)).

### First-purchase prices

A plan may have a price of its own for a customer's first purchase — «قیمت خرید اول» on its form
([Plans](Plans.md#first-purchase-price)): a discount on the first one, or `0` for a free first purchase. A customer who
has never bought a service in your shop pays it. A purchase of theirs paid and not given back counts as one (delivered,
being delivered, or failed and waiting for you); one refunded since does not — its customer pays the first-purchase
price again —, and neither does an order never paid, a service given free or a wallet top-up. Every plan is offered to
everyone; only what it costs differs. Each shop counts its own: a customer of the main bot is a newcomer in an agent's
bot.

- **Until they have bought**, the plan is at that price on its button in «خرید اشتراک», in its details and at its
  checkout, and the details say under them «🎁 این قیمت ویژه اولین خرید شماست؛ قیمت عادی این پلن … است.» — a line you
  may reword, or empty to drop it ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md)). A free first purchase's
  checkout is one «🎁 دریافت رایگان» button.
- **Once they have**, every screen says the plan's price, and that is what they pay. A checkout drawn before at the
  first-purchase price is drawn again at the plan's price before the wallet pays it.
- **Two at once** — two purchases ordered at that price, or with a discount code for a first purchase only, before
  either was paid, say one by card waiting for its receipt while the wallet buys another —: the purchase paid first is
  their first purchase, however many were ordered so and however close together they were paid. The other is
  not delivered: it is cancelled and its money goes to the customer's wallet, with nothing for you to do; the report group
  hears it in «شارژ کیف پول». The customer is told why: «⚠️ پرداخت سفارش #… ثبت شد، ولی سفارش انجام نشد: قیمت یا کد تخفیف آن مخصوص خرید اول بود و
  شما خرید دیگری را زودتر پرداخت کرده بودید.» and «اگر مبلغی پرداخت کرده بودید، به کیف پول شما اضافه شد.» — a text you may reword.
  One whose delivery failed and that you retry later is still their first purchase, whatever they bought meanwhile.
- **Its service renews at the plan's price**, as any — from the bot, or by itself with «تمدید خودکار».
- **A «پرداخت به ازای مصرف» plan** has it on the creation fee alone. One with no creation fee is not a first purchase:
  its customer keeps the first-purchase price for a later plan. One whose fee that price, or a 100% code, brought to 0
  is.

The report group's sale says «🎁 قیمت خرید اول» beside what was paid, and the orders screen marks the order so.

### Agent prices

A plan may have a price for your agents and your colleagues — «قیمت نماینده» on its form
([Plans](Plans.md#agent-price)). An agent of the shop pays it, and so does every customer of a group you mark «همکار»
([Customers](Customers.md#groups)): the plan is at that price on its button, in its details — which say under them
«🤝 این قیمت ویژه نمایندگان و همکاران است؛ قیمت عادی این پلن … است.», a line you may reword or empty — and at its
checkout, and their services renew at it, by hand or by «تمدید خودکار». A colleague who has bought nothing yet and could
pay a first-purchase price too pays the lower. The report group's sale says «🤝 قیمت نماینده».

### A free test

«🧪 اکانت تست» on the menu, `/free`, or the shop's link `https://t.me/<bot>?start=usertest` (the greeting and the menu,
then the screen under them) opens the test screen: «🧪 اکانت تست رایگان», a line for each server giving a test now — its
traffic and term, «(از اولین اتصال)» when the term counts from the first connection — and a «🌍 …» button for each, in
its server's colour and row width as a purchase's locations are. More than 20 servers are paged, 20 a page, with «بعدی»
and «قبلی».

A tap makes the test at once and sends it as a bought service comes — a QR card of its link, or text; its configs; its
username and password; or the link and them ([a service delivered](#a-service-delivered)) —, with «📊 مشاهده سرویس». A
test that could not be sent still counts: the bot says so («⚠️ اکانت تست شما ساخته شد ولی پیام آن فرستاده نشد؛ …») with
the same button to open it. It is then one of their services, its plan named «اکانت تست»: no renewal, no extra traffic,
time or devices, no reminders. Once it ends, or if it is never connected, the shop removes it after a while, without a
word — its screen says when.

What a customer may take is the shop's rule — so many tests each, in all or within so many days, a cap a day, perhaps
for newcomers only ([Test accounts](Test-Accounts.md#the-quota)). A test refused says why, with «🔐 خرید اشتراک» under
it where buying is the way on; a quota used for now says when the next test is possible. A tap on a server that
stopped giving tests since the screen was drawn shows the screen again as it is now. A panel that fails to make one
says so («⚠️ اکانت تست ساخته نشد؛ …»), and nothing of the quota is spent. The bot's admins are held to the
switch alone, though their tests count toward the shop's cap a day.

### Adding a service by its link

While the main shop takes services by their link ([Services added by their link](Service-Claims.md)), a customer who
was given a service's subscription link or one of its configs — a client support made on a panel by hand — sends it to
the bot, anywhere it waits for nothing else, or taps «➕ افزودن سرویس» under «سرویس‌های من» and sends it there.

The service is added to their account at once («✅ سرویس … روی لوکیشن … به سرویس‌های شما اضافه شد.», with «📊 مشاهده
سرویس»); a link the bot does not take — one no server has, one another customer has, one theirs already — is said in
a word. A message holding no service's link is answered so only after «➕ افزودن سرویس», where the link stays awaited.
Sent at no step, only a config or a web address on one of the shop's own subscription addresses is looked for: a
channel's post forwarded, any other web address, and a link no server has are any message the bot does not
understand. A picture's caption counts. While the shop takes no links, a link sent is an unknown message.

### A service delivered

A new service — bought, a free test, a gift code's, one support made for them — comes as its server delivers it
(«تحویل سرویس», [Servers](Servers.md#what-customers-get)), and so do a service moved to another server and a new link:

- **The subscription link**: a QR card of the link with the service's text as its caption — or the text
  alone, the link in it, when the QR card is off or cannot be drawn ([Bot settings](Bot-Settings.md#the-qr-card)).
- **The configs**: the text's configs version in the card's place — «✅ سرویس شما آماده است» and the service's
  details, then its configs —, each config a tap copies, its name above it. A list too long for one message goes on in
  the messages after it, never cutting a config. Under the last, while the QR card is on, «🔳 کد QR کانفیگ‌ها» sends the
  configs' QR cards in one album, each named under it, ten at most. Configs the panel did not give at that moment leave
  the text whole, «کانفیگ‌های این سرویس الان در دسترس نیست؛ …» in their place (the text «کانفیگ‌ها در دسترس نیست»); a
  tap under an old message once the configs are no longer offered — the server switched to «لینک اشتراک» with
  «کانفیگ‌های داخل لینک» off, or a service no longer running whose configs were the ones inside its link — says they are
  not handed over apart. **A config that is a file** (a WireGuard panel's) is named in the text, «📎» and its name, and
  comes under it as a file, with the QR code of its text right after it — while the QR card is on and the text is short
  enough to scan ([Servers](Servers.md#configs-that-are-files)).
- **Both**: the link's card, then «📄 کانفیگ‌های سرویس …» with the configs.
- **The username and password**: the text's own version in the card's place — «✅ سرویس شما آماده است» and the
  service's details, then «🔐 اطلاعات ورود:» with «👤 نام کاربری» and «🔑 رمز عبور», each on its line, a tap copies it.
  A free test comes as «🧪 اکانت تست رایگان شما آماده است», a service moved as «🔄 سرویس شما به سرور دیگری منتقل شد», a
  new link as «🔄 اطلاعات ورود سرویس شما تغییر کرد». None read yet from the panel: «نام کاربری و رمز این سرویس هنوز از
  سرور خوانده نشده است؛ …» in their place (the text «نام کاربری و رمز در دسترس نیست»).
- **The link and the username and password**: the link's card, then «🔐 اطلاعات ورود سرویس …» with them.

Under the delivery of a service or a renewal that brought gifts comes «🎁 هدیه این سفارش:»: days, traffic and devices
«روی همین سرویس اعمال شد», wallet credit, a discount code to copy with its last day, a free service in the message after
it, what a lucky box gave, and a gift that could not be given at once as «به‌زودی داده می‌شود»
([when each gift arrives](Purchase-Gifts.md#when-each-gift-arrives)). A service that is itself a gift says of which order.

A delivery never puts configs, a username or a password in a picture's caption (a config's own screen does: [a
service's configs](#a-services-configs)); a wording of yours too long for one message with them gives way to them
alone, and a username or password longer than any real panel's (512 characters) is left out, never shown cut. The
copy of a delivery the shop's website keeps and an email sends carries no username or password: «نام کاربری و رمز ورود
را در صفحه همین سرویس ببینید.» in their place. Configs due but none read are said so instead: «کانفیگ‌های این سرویس الان
در دسترس نیست؛ کمی بعد دوباره از صفحه سرویس بگیرید.» Each is a bot text you may reword ([Bot texts and
keyboards](Bot-Texts-And-Keyboards.md)).

### A service's screen

Its status, name, plan, location, quota, what is used and left, when it ends — «⏳ در انتظار اولین اتصال (n روز)» until
the first connection starts its days, «(حجم تمام شده)» in place of the days left once its traffic ran out before its
date —, how many devices may connect at once (with any «کاربر اضافه» bought, «👥 تعداد
کاربر: ۳ کاربر»), its last connection and whether it is online now. They are read from its panel as the screen opens; a
panel that cannot be read shows the last numbers, said to be so. A service its panel no longer has shows as «❌ حذف
شده», with only «⬅️ بازگشت به لیست سرویس‌ها» under it.

While its server's services are stopped («توقف سرویس‌ها», [Servers](Servers.md#stopping-its-services)) it says «⏸
متوقف‌شده», that no time or traffic is taken from it until it runs again, and the reason you gave. «♻️ تمدید سرویس» then
answers in a popup; the extras and «⚙️ تغییر لینک» are not there until it runs. «🔁 تمدید خودکار» cannot be switched on
meanwhile; one that is on can be switched off.

While the shop removes ended services by itself ([Bot settings](Bot-Settings.md#ended-services)), the screen of one that
ended — and its renewal's checkout, from «♻️ تمدید سرویس» too — says when it goes: «🗑️ اگر این سرویس تا … تمدید نشود،
حذف می‌شود.». Renewed before then, it stays; removed, it is gone with its link, and a new purchase brings a new one. A
free test's screen says «🗑️ این اکانت تست … حذف می‌شود.» by the shop's own rule for tests.

While renewing it early brings a gift, the screen says so with the last moment for it: «⏰ اگر تا … تمدید کنید، این هدیه را
هم می‌گیرید:» ([an early renewal](Purchase-Gifts.md#an-early-renewal)).

Its buttons:

- «🔄 به‌روزرسانی اطلاعات» — read it again;
- «♻️ تمدید سرویس» — [its renewal](#renewing) (a free test has none; one without a plan, or whose own plan no longer
  renews it, picks what to renew on first);
- «🔗 لینک اشتراک» — while the service has a link to hand over: the link in place of the screen, as a QR card or text,
  a tap to copy — no panel asked, so it works while the panel is down;
- the username and password — while its server hands them over: «🔐 اطلاعات ورود:» on the screen itself, each a tap to
  copy, as last read (the screen read them as it opened; none read yet says so);
- «📄 کانفیگ‌ها» — while the customer can open its configs: its server hands them over
  ([Servers](Servers.md#what-customers-get)), or hands its link with «کانفیگ‌های داخل لینک» on and the service runs
  ([Servers](Servers.md#the-configs-inside-the-link)): [the list of its configs](#a-services-configs) in place of the
  screen. Beside «🔗 لینک اشتراک» where the service has both, «♻️ تمدید سرویس» then on a row of its own under them;
- «🔋 حجم اضافه», «⏳ زمان اضافه» and «👥 کاربر اضافه» — [more traffic, time or devices](#extra-traffic-time-and-devices) for
  this service, each while the shop sells it for the service (never for a free test);
- «🔁 تمدید خودکار: روشن / خاموش» — the wallet renews it days before its end on its plan (shortly before the end where
  the shop renews automatically by «ریست زمان») — while the shop offers it
  ([Bot settings](Bot-Settings.md#renewal)) and it has a plan (not one added by its link or built, until a renewal on a
  plan) — and while on, to turn it off; turned on, it says when and how much; a double tap sets what the button says
  once;
- «⚠️ ارسال گزارش اختلال» — a support ticket about this service, its first message awaited;
- «⚙️ تغییر لینک» — a new link, configs or password, asked first (every device on the old ones drops), when its server
  can; what is new comes as a delivery — and when Telegram would not take it, a word with the buttons to get it again,
  «📊 مشاهده سرویس» for the username and password; when the server gave no answer and it may have changed all the same,
  the bot says so, and the service's screen shows the right one a few minutes later;
- «📚 آموزش اتصال» — while the menu has «📚 آموزش» and the shop has a device under it
  ([Tutorials](Tutorials.md#what-customers-see)): the same devices and guides, as a new message under the screen, which
  stays where it is (tapped after the last device went: «این آموزش دیگر در دسترس نیست.», nothing sent); beside
  «⚠️ ارسال گزارش اختلال» where there is no «⚙️ تغییر لینک», else on a row of its own under the two (the bot text
  «دکمه آموزش اتصال»);
- «🔁 انتقال سرویس» — [to another customer](#handing-a-service-to-another-customer), while the shop lets customers (never
  a free test);
- «⬅️ بازگشت به لیست سرویس‌ها».

### A service's configs

«📄 کانفیگ‌ها» on a service's screen shows its configs in place of the screen: the ones its server hands over («کانفیگ»,
«لینک اشتراک و کانفیگ»), as last read — the screen read them as it opened; none kept, the panel is asked once —, or
the ones inside its link («کانفیگ‌های داخل لینک»), read from the panel at this tap and kept
([Servers](Servers.md#the-configs-inside-the-link)).

- **The list** — every config, its name above it, a tap copies it, when they all fit one message («📄 کانفیگ‌های سرویس
  …», the text «کانفیگ‌ها»); else how many there are and that a tap on one shows its link and QR code (the text «لیست
  کانفیگ‌ها», or «لیست کانفیگ‌های داخل لینک» for the ones inside the link), with «📋 همه لینک‌ها», which shows them all
  as text, going on in the messages after it. Under it a button for each config, «🔹» and its name — «کانفیگ ۲» for one
  that has none —, «🔳 کد QR کانفیگ‌ها» while the QR card is on and there is more than one (their QR cards in one album,
  each named under it, ten at most), and «بازگشت» to the screen. None to be had: «کانفیگ‌های این سرویس الان در دسترس
  نیست؛ کمی بعد دوباره از صفحه سرویس بگیرید.»
- **A config's screen**, at its button, in place of the list: its QR card — the shop's, as the link's
  ([Bot settings](Bot-Settings.md#the-qr-card)) — with its name, its place («(۲ از ۵)») and its link to copy as the
  caption, while the QR card is on and the config fits a code; else the same as text — with «🖼️ کد QR», which sends the
  card under it, when only the caption was too long. A config too long even for one message is shown alone, its link
  under its name. Under it «بعدی» and «قبلی» to the configs beside it, each only where there is one, «📄 همه کانفیگ‌ها»
  back to the list, and «بازگشت» to the screen. None of these asks the panel again: they show the list as it was read.
  Of a config that is a file, the screen has the file's text to copy in place of the link, and the file is sent under
  it; a service whose one config is a file opens straight on it.
- **A button under an old list**: a config no longer at its place says the configs changed («کانفیگ‌های این سرویس تغییر
  کرده است؛ لیست تازه را ببینید.») and shows the list as kept now — or, none kept (a new link since), that they are not
  available now. Configs no longer offered — the server's «تحویل سرویس» changed, or a service whose configs were inside
  its link stopped — bring the service's screen back.
- **A config's name** — often English, or led by a flag — keeps its own order in a right-to-left line, «(۲ از ۵)» after
  it ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md#numbers-commands-and-handles)).

Each is a bot text you may reword ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md)): «دکمه کانفیگ‌ها», «کانفیگ‌ها»,
«لیست کانفیگ‌ها», «لیست کانفیگ‌های داخل لینک», «دکمه کانفیگ», «کانفیگ بی‌نام», «دکمه همه لینک‌ها», «دکمه کد QR
کانفیگ‌ها», «کانفیگ», «دکمه کد QR کانفیگ», «دکمه همه کانفیگ‌ها», «کانفیگ‌ها تغییر کرده است» and «کانفیگ‌ها در دسترس
نیست».

### Handing a service to another customer

While the shop lets customers ([Bot settings](Bot-Settings.md#service-transfers)), «🔁 انتقال سرویس» on a service's screen
gives it to another customer of the shop, free:

1. **The recipient's numeric Telegram id** is asked for in place of the screen («بازگشت» leads back to it); Persian
   digits are fine. They must have started the bot once. An id that names nobody of the shop, the customer themselves or
   a banned account is said so in a word, and another awaited.
2. **Who that is** — their name and @handle — with «✅ تایید انتقال» and «❌ انصراف» (back to the service). Another id
   sent there asks about that one instead. A confirmation is good once: tapped again, or after the customer went
   elsewhere, it hands nothing over («این تایید دیگر معتبر نیست؛ …»).
3. **Confirmed**, the service is theirs: the question turns into «✅ سرویس … به … منتقل شد …», with the way back to
   «سرویس‌های من». The recipient gets «🎁 سرویس … به حساب شما منتقل شد …» with «📊 مشاهده سرویس».

The service goes as it is — its link, configs or username and password, end and traffic —, its «تمدید خودکار» off. The
link going with it, the previous owner's devices stay connected until the recipient taps «⚙️ تغییر لینک»: where its
server can change a link, the recipient's message says so («🔐 صاحب قبلی این سرویس هنوز لینک آن را دارد؛ …»). A checkout
of the service still on the previous owner's screen orders nothing once it is handed on: a tap on it says the service is
not theirs any more.

A service with an order the customer made still open waits for it («⚠️ این سرویس را الان نمی‌شود منتقل کرد: …») — a
renewal or an extra waiting for its payment or receipt, or being delivered. An unpaid one is dropped by itself after 48
hours by default, unless its card transfer went to support's private chat or its online payment has money in at its
gateway, not settled yet; one whose delivery failed sends the customer to support, who retries it or gives the money
back. A customer who looked up 10 ids in 10 minutes, or handed on 5 services in an hour, waits a while.

Support transfers a service from the panel whatever the switch says, and without waiting for its orders
([Services](Services.md#handing-a-service-to-another-customer)). The previous owner's unpaid renewals and extras of it
are cancelled; one whose payment is already with support — a receipt in review, say — stays, and once paid it is never
delivered. What was paid goes to the wallet of the one who paid, who is told the service is no longer theirs: «⚠️ پرداخت
سفارش #… ثبت شد، ولی سرویس … پیش از انجام آن به حساب دیگری منتقل شد و دیگر سرویس شما نیست؛ پس چیزی به آن اضافه
نشد.», then «اگر مبلغی پرداخت کرده بودید، به کیف پول شما اضافه شد.»

### Renewing

A service is renewed on its own plan — or onto another, below —, at its price today: the checkout shows the service **as
the renewal would leave it** — its new end, its traffic, what the period in use leaves, and the devices the renewal gives (from the end of the
period in use, when the devices bought for it stay until then) —, then the ways to pay. The plan's checkout note is
under it too.

- **Another plan** — while the shop lets plans change on renewal ([Bot settings](Bot-Settings.md#renewal)) and another
  plan of the service's server is sold on its inbounds ([Services](Services.md#renewing-on-another-plan)),
  «🔁 تمدید با پلن دیگر» comes under that checkout: the plans to renew on, by category when they are in more than one,
  as [buying](#buying) lists them — the service's own first, marked «(فعلی)» —, each at the customer's renewal price. A
  plan picked opens its checkout with «🔁 تغییر پلن: A ← B» under it — A the plan the service is on, B the one it renews
  onto; paid, the service is on that plan from then, and «تمدید انجام شد» says so again. A service whose own plan no
  longer renews it («در تمدید» off, [Plans](Plans.md#where-it-is-sold)) goes straight to the plans.
- **A renewal ahead** — one paid whose period has not begun — shows on the service's screen: «🔄 این سرویس تمدید شده
  است؛ دوره بعدی از … شروع می‌شود.» («… دوره بعدی بعد از پایان دوره اول شروع می‌شود.» while it waits for its first
  connection). A new renewal replaces it ([Services](Services.md#renewals)), so its checkout says so under whatever its
  wording is: «⚠️ این تمدید جایگزین تمدید قبلی می‌شود», the plans it replaces and what they gave, and that their money
  does not come back — the end and traffic shown are worked out without them. The warning is a bot text of its own,
  «هشدار جایگزینی تمدید قبلی», yours to reword but not to empty — a blank one stored anyhow is said in its default
  wording ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md)). Done, «تمدید انجام شد» names the orders it replaced
  («♻️ این تمدید جایگزین تمدید قبلی (سفارش …) شد که هنوز شروع نشده بود.»).
- **What was shown is what is paid.** A pay button carries what its checkout showed replaced: tapped once another
  renewal of the service was delivered, or the one ahead began, it orders nothing — a popup says «وضعیت تمدید این سرویس
  عوض شده است؛ پیش‌فاکتور تازه را ببینید.» and the checkout is drawn again as it is now. A renewal paid while another
  checkout of the service was paid before it (two open at once) is not delivered: its money goes to the wallet, and the
  customer reads why — paid from the wallet, «↩️ این تمدید انجام نشد و مبلغ آن به کیف پول شما برگشت: …» in place of
  the checkout; by card or a gateway, a notice that it was put in their wallet («… به کیف پول شما واریز شد؛ …»); a
  free one, no word of money. «پرداخت دوباره» on such an order says the same
  ([Orders and payments](Orders-And-Payments.md#a-renewal-not-delivered)).
- **A service without a plan** (added by its link, or built) first lists the plans offered in renewals on its server
  ([Plans](Plans.md#where-it-is-sold)), each at the customer's renewal price. When they are in more than one category, it asks for the category first, as
  [buying](#buying) does — only the categories with such a plan, «سایر پلن‌ها» last —, then lists that category's
  plans; «بازگشت» from a plan's checkout leads back to them. The plan picked is the checkout's and, once renewed, the
  service's own. While the builder is on, «🛠 تمدید با سرویس دلخواه» comes under the list — alone when no plan is sold
  there —: the builder's GB and days,
  then the renewal's checkout of that package, «سرویس دلخواه · ۵۰ گیگ · ۳۰ روز». Renewed so, the service still has no
  plan, and «تمدید خودکار» is never offered for it ([Custom services](Custom-Services.md#renewing-a-built-service)). With
  nothing to pick: «فعلا پلنی برای تمدید این سرویس نداریم …».
- **Paid**, the wallet renews it at once («📊 مشاهده سرویس» under the word); a card waits for its receipt, an online
  gateway's page for its word.
- **Its gifts**: while the shop gives [gifts with a renewal](Purchase-Gifts.md), the checkout lists and offers them as a
  purchase's does, the service shown with the gift days and traffic counted. A renewal with the builder brings none.
- **Its price**: a service bought at a [first-purchase price](#first-purchase-prices) renews at the plan's price — an
  agent's or a colleague's at its [agent price](#agent-prices).
- **Not renewed**: a service switched off by support, one without a plan while neither a plan nor the builder is there
  to pick, one whose own plan no longer renews it while no other plan is offered («این سرویس را الان نمی‌شود تمدید کرد؛
  به پشتیبانی پیام بدهید.»), or — in an agent's bot — one beyond the agent's traffic. One whose renewal is already with
  support or being delivered says so. One support switched off after its renewal was paid is not renewed: the order
  fails, as an extra's does, for support to refund. A checkout of a service that is no longer theirs (handed on, or
  gone) orders nothing and says so. A renewal that would end the service after 17 January 2038 («۲۸ دی ۱۴۱۶») is refused
  in a popup, «تاریخ پایان سرویس نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد؛ مدت کوتاه‌تری انتخاب کنید.» — and «تمدید خودکار» is
  not offered for it: its customer is reminded of its end instead.
- **Renewals closed on its server** ([Servers](Servers.md#closing-purchases-and-renewals)): «♻️ تمدید سرویس» answers «تمدید
  سرویس‌های این سرور فعلا بسته است؛ …», or that the server's services are stopped for now, and orders nothing. A checkout
  opened before is refused the same way; a renewal paid before is delivered.
- **Many plans or categories to pick from** are paged past 90, as in [buying](#buying).
- **On a server that sells packages** ([Servers](Servers.md#a-server-that-sells-packages)) the renewal buys the plan's
  package again: the checkout shows what the package gives — a service that ended starts it now, its traffic from zero;
  a running one ends the package's days later, the panel adding it at once or after the one in use — and no row of
  renewal methods. While the plan's package there is gone from the panel or no longer of the plan's terms, the service
  is not renewed, nor offered among the plans to pick; nothing is built for it, and «تمدید خودکار» buys nothing.

While the shop offers more than one renewal method ([Bot settings](Bot-Settings.md#renewal)) the checkout has a row of
them — «✅ افزایش روز و حجم», «ریست حجم + افزایش روز», «ریست زمان + انتقال حجم» —, opens on the first one on, and draws the
service's end and traffic again by the one tapped; a discount code applied stays, and the ways to pay renew by the one
marked. A shop with one method shows no choice.

A shop may hold a running service back until its period in use nears its end («آستانه مجاز تمدید», [Bot
settings](Bot-Settings.md#renewal)) — a renewal ahead counts for neither its days nor its traffic, since the next
renewal replaces it. The service is still listed in «♻️ تمدید سرویس», but a tap answers «⏳ تمدید این
سرویس از … ممکن است.» — with the date and hour, «از ۳ روز مانده به پایان آن» for one not yet connected, or «وقتی ۲۰٪ از
حجم یا کمتر مانده باشد» — and nothing more happens. An ended service may always be renewed.

### Extra traffic, time and devices

While you sell them ([Bot settings](Bot-Settings.md#extra-traffic-time-and-devices)), a service's screen offers «🔋 حجم اضافه»,
«⏳ زمان اضافه» and «👥 کاربر اضافه» (more devices at once) — each bought on its own, at the prices of the service's plan
when it has its own, else the shop's:

1. **The kind's screen** — the service's traffic left and its end (for devices, how many it has now and the days their
   price is for), and a button per amount you offer with its price, two a row. With a price per GB, day or device the
   customer may type any amount within your bounds right there instead ([amounts typed](#amounts-typed)); one you do not
   sell is said so, with what is, and another awaited. Every price there — the buttons', the price per unit for an
   amount typed, the list in a refusal — is the customer's own, less their automatic discount (a sale, their own
   percent or their loyalty tier's), as the checkout charges it. Days stop at what keeps the service's end by 17
   January 2038 («۲۸ دی ۱۴۱۶»).
2. **The checkout** — what it costs and the service **as it would leave it** — its traffic left, its end, its devices
   —, then the ways to pay. Nothing is ordered until one is picked.
3. **The wallet** adds it at once («📊 مشاهده سرویس» under the word); **a card** waits for its receipt and **an online
   gateway** shows its page, as a purchase does. A checkout of a service that is no longer theirs orders nothing and
   says so.

Devices are priced for 30 days and charged for the days left of the service's period — a service 15 days from its end
pays half the price, its screen saying «قیمت‌ها برای ۱۵ روز مانده از دوره فعلی سرویس حساب شده است» —, and last as long:
a renewal brings its plan's number of devices, and they are bought again for the new period.

Traffic brings a service whose traffic ran out back to life; days for one whose time ran out count from its next
connection, as a renewal's do (its screen says so). What is not offered:

- neither, for a service switched off by support, nor for one that ended on both counts — that is a renewal's;
- traffic, for an unlimited service; time, for one that never ends, or while its server's renewals are closed
  ([Servers](Servers.md#closing-purchases-and-renewals));
- none, while its server's services are stopped;
- devices, for a service of unlimited devices, one whose time or traffic ran out, or one on a server whose panel has no
  device limit (PasarGuard, Marzban, Hiddify Manager, S-UI, F-UI, Guard, Marzneshin, WGDashboard, wg-easy, a «پنل
  سفارشی» whose recipe keeps none);
- on a server that sells packages, traffic and devices, and time where its panel adds no days («این سرور پکیجی است؛ …»):
  days it does add come from the panel itself.

A service whose traffic or time ran out is not in «🛍️ سرویس‌های من»: the menu's «♻️ تمدید سرویس» list reaches it, and its
renewal's checkout offers the extra it may take beside the renewal. In an agent's bot no more traffic is sold than the agent still has, and what is sold comes out of it; days and devices cost
the agent nothing. A button kept from before, for a service that can no longer take it, is answered in a popup and
orders nothing.

### A service paid by the wallet

A plan of the kind «پرداخت به ازای مصرف» ([Pay as you go](Pay-As-You-Go.md)) has no traffic and no term: the wallet pays each GB
its service uses. Its details and checkout say the price per GB, how it is taken, and what is paid now — the creation
fee, or nothing, with «✅ ساخت سرویس» then in place of the ways to pay. A wallet in debt, or another such service of theirs
off for the wallet, is asked to be topped up first.

- **Its screen** says «✅ روشن», «🪫 خاموش به‌خاطر موجودی», «⏳ موقتا خاموش؛ خودکار دوباره روشن می‌شود» or «⛔️ غیرفعال», then
  what it used and cost till now, the price per GB, the last charge and the wallet's balance, with «➕ افزایش موجودی». It
  has no «♻️ تمدید سرویس», no extras, no «🔁 تمدید خودکار» and no «🔁 انتقال سرویس»; «⚙️ تغییر لینک» waits while it is off for
  the wallet.
- **Off for the wallet**, it says the least top-up that brings it back, and comes back by itself within a minute or so.
- **«🗑️ حذف سرویس»** deletes it for good, asked first with «🗑️ بله، حذف شود»: its last usage is charged, and nothing goes
  back. Refused while its panel does not answer or an order of it is open, and after ten in an hour.

What each state asks of the customer: [The customer's side](Pay-As-You-Go.md#the-customers-side).

### The wallet

«➕ افزایش موجودی» offers your amounts as buttons, two a row — then, when you ask for them, amounts drawn at random within
your range, new ones each time the screen opens ([Bot settings](Bot-Settings.md#wallet)) — and «✏️ مبلغ دلخواه». The
buttons say their amounts as the bot's messages show prices, the unit a typed amount is read in, so a button's number
typed back is the amount it charges. The customer picks one, or types any amount within your bounds right there
([amounts typed](#amounts-typed)); then the checkout, every way to pay but the wallet itself that takes that amount — the
full Toman beside it while the display is not full Toman.

Paid by card, the top-up may ask a few Toman more — the whole of it credited — while the shop adds a random sum to
card-to-card top-ups ([Payment methods](Payment-Methods.md#a-random-sum-on-card-to-card-top-ups)). An online gateway's
page may ask a few Toman of its own too (CubePay's); the top-up's amount is what is credited.

### Sending money to another customer

While the shop lets customers ([Bot settings](Bot-Settings.md#wallet-transfers)), the wallet's screen shows «💸 انتقال
موجودی» beside «➕ افزایش موجودی», which comes first (on the right):

1. The bot asks for the recipient's numeric Telegram id (they get it from a bot such as @userinfobot; Persian digits are
   fine) and says how much may go now: from your least to the most the customer may send — their own balance, never an
   agent's credit, no more than your most per transfer and what the daily cap leaves today. One who may send nothing (a
   balance below the least, the day's cap reached) is told so at once.
2. An id is answered with who it is and the amount asked for; one refused — not a number, nobody of this shop (they
   must have started the bot once), the customer themselves, a banned account — says why and waits for another.
3. The amount typed ([amounts typed](#amounts-typed)) brings the question: «💸 ۵۰٬۰۰۰ تومان به این مشتری منتقل شود؟»
   — where prices read «۸۸۰ ت», «💸 ۵۰ ت (۵۰٬۰۰۰ تومان) …», the full Toman beside it — with the recipient's name and
   the balance left after it, under it «❌ انصراف» (back to the wallet) and «✅ تایید انتقال». One out of range says
   the range again and waits; another amount typed at the question asks about that one instead. Once nothing may go (the
   balance spent, the cap reached or the shop switching it off meanwhile), an amount typed is told why and the step
   ends.
4. Confirmed, the money moves at once — every rule asked again: a balance spent meanwhile, the cap reached, the shop
   switching it off each say why —, and the answer replaces the question: «✅ ۵۰٬۰۰۰ تومان به … منتقل شد.» with the
   balance now. A second tap, or one after the chat moved on, sends nothing.

The recipient is told («💰 ۵۰٬۰۰۰ تومان از طرف … به کیف پول شما منتقل شد.») and both wallets' histories have a line
naming the other. A customer looks up at most 10 ids in 10 minutes (with service transfers' lookups) and sends at most 10
transfers an hour.

### Support

«☎️ پشتیبانی», or `/paysupport`, shows your contact ([Bot settings](Bot-Settings.md#general)), «📨 تیکت جدید» and «🗂️
تیکت‌های من»:

- **A new ticket** — which service of theirs in «🛍️ سرویس‌های من» it is about (the five newest, or «بدون سرویس مشخص»), then
  one message: words, and a picture if there is one, the picture's words as its caption. Its first line is the subject.
  A picture alone is kept until its words come. An album is one message: its first picture goes with the words (on that picture, or the
  next text), and the album's other pictures pass unanswered.
- **What follows joins the ticket** — whatever the customer sends next is added to it, until they go elsewhere, a quarter
  of an hour passes since their last message, or a notice of another of their tickets arrives.
- **«🗂️ تیکت‌های من»** — the latest activity first, five a page («🟡» waiting on support, «🟢» answered, «🔒» closed). A
  ticket's screen shows its last five messages and offers «✍️ پاسخ», «🖼️ تصویر n» for each picture, «🔒 بستن تیکت» while
  open, and «⭐ امتیاز» once closed. A message to a closed ticket opens it again.
- **Support's answer** arrives in the chat — its picture with it, when it fits —, with «✍️ پاسخ» and «🗂️ مشاهده تیکت».

### What the bot tells a customer by itself

| When | They get |
|---|---|
| A card payment approved, an online payment its gateway confirmed — or retried, or delivered after a restart | Their service (as its server delivers it: [a service delivered](#a-service-delivered)), its renewal or the traffic, time or devices it bought, the wallet charged or the agent's traffic added — or that the delivery failed and support will finish it |
| An online payment that came in after its order had closed (paid another way, cancelled, expired) | «💳 پرداخت شما برای سفارش #… بعد از بسته شدن سفارش رسید؛ …»: its money went to their wallet, with the balance now |
| An online payment the shop held for support by itself, money having come | «🎧 پرداخت شما برای سفارش #… برای بررسی به پشتیبانی رسید؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.», with «💬 پیام به پشتیبانی» — whether the order is open or closed |
| One held with nobody knowing whether money came: its gateway never answered, or it was opened under a merchant code or key changed since | «🎧 فروشگاه نتوانست پرداخت سفارش #… را خودش تایید کند و بررسی آن به پشتیبانی رسید. اگر پرداخت کرده‌اید، دوباره پرداخت نکنید …». With a coin, they are asked to give support the order's number and the transaction's hash. Where the gateway gives the money back, the message says so instead: «↩️ درگاه پرداخت سفارش #… را تایید نکرد و مبلغ آن را به حساب شما برمی‌گرداند؛ …» (the text «پول پرداخت آنلاین برمی‌گردد») — or, where it asked another currency, that they look at the email they gave on its page (the text «پول پرداخت آنلاین با ایمیل برمی‌گردد»). Nothing is sent when the order had closed before and the customer had named no transaction |
| A transfer found late, or by its hash | What any payment confirmed brings: the delivery, or the money in their wallet once the order closed. One [sent late and worth less than the sum by then](Payment-Methods.md#money-that-comes-late) is held: they get the first held message above |
| A gift of an order that could not be given with its delivery, given since | «🎁 هدیه سفارش #… رسید: …» with the credit or the code; a free service comes as its own delivery |
| A receipt rejected, an order cancelled, a payment refunded | A word, with your note, as a reply to their receipt |
| A payment reminder from the panel | A nudge, with «📎 ارسال رسید» and «🔄 پرداخت دوباره» (the order's checkout again, with its discount code while it holds) |
| A service switched off or on, deleted (while running, or with money back to the wallet), moved, given days or traffic | A word — a moved one with its new link, configs or username and password, a delete with the amount that went back |
| Their service stopped with its server, and running again ([Servers](Servers.md#stopping-its-services)), when you asked for them to be told | A word with the reason, and that no time or traffic is taken from it; then that it runs, with its new end |
| A service handed to them, by its previous customer or support — or handed on by support | A word — theirs now with «📊 مشاهده سرویس» |
| Money another customer sent to their wallet («انتقال موجودی») | A word, with the balance now (the sender's own notice is kept on the website, in Telegram only when they sent it from there) |
| A service near its end or its traffic's end (when the shop turned reminders on) | A reminder, «📊 مشاهده سرویس» — while renewals are closed on its server, one that says so |
| An automatic renewal — done, short of money (once a window), failed | A word; short, «➕ افزایش موجودی» |
| A «پرداخت به ازای مصرف» service — the wallet running low (once until the next top-up), switched off for the wallet, back on, deleted for having stayed off | A word; low or off, with the amount and «➕ افزایش موجودی» |
| A newcomer their link brought, a commission earned — or taken back, the wallet top-up that earned it refunded | A word |
| A paid order never delivered: no longer their first purchase (made at a first-purchase price or with a first-purchase-only code, another purchase paid first), or a renewal or extra of a service support [handed to another customer](#handing-a-service-to-another-customer) meanwhile | «⚠️ پرداخت سفارش #… ثبت شد، ولی …»: support settles its money with them |
| A paid renewal not delivered because another renewal of the service came first, which its checkout had not shown ([renewing](#renewing)) | «⚠️ تمدید سرویس … انجام نشد: …»: its money back in their wallet («… برگشت») or put there («… واریز شد») — no word of money for a free one —, to renew again |
| Support's answer to a ticket, its closing | The answer; the closing with «⭐ امتیاز» |
| An agent's request decided — a renewal's too, with the new end —, their terms changed, their agency ended, their traffic short for a delivery; their agency's end or a month short of their minimum near, their bot's selling suspended or resumed | A word in the main bot — a short month and a suspension for the minimum with «💾 خرید حجم», the end near and a suspension for it with «🔄 درخواست تمدید نمایندگی» (pressed while one waits, it shows their account) |
| A change of how their website account is signed in to, or wrong codes tried on it | A word — in Telegram **and** by email |

Every notice is kept for the customer's website too, and one Telegram cannot bring — no Telegram account, or the bot
blocked — goes by email when the shop's email is set up ([Store API: notifications](Store-API-Notifications.md)).

## For the bot's admins

A bot admin is a customer you, the agent or another admin made one — «کاربران», the row's menu «مدیر ربات کردن», or the
bot's «⚙️ تنظیمات › 🛡 مدیران ربات»; an agent is their own bot's admin by itself, and so is your own Telegram account once
you link it from the panel
([Customers](Customers.md#the-bots-admins)). They pass the bot's switch, phone and channels — not a ban —, and have what
answers nobody else at all:

- **«⚙️ مدیریت»** under the menu, or `/admin` — the shop managed from the private chat, the panel's sections as the
  bot's menus: for you every section in any shop, for an agent their panel's, and for the shop's admins the same as
  you in the main bot, or as the agent in an agent's bot
  ([Managing the shop from the bot](Bot-Management.md#the-shops-admins)).
- **`/broadcast`** — a message to many customers, composed in the bot: the message, then a draft card — how it goes, to
  whom, pinned or not, link buttons —, then the run's progress with its controls ([Broadcasts](Broadcasts.md)).
  «⚙️ مدیریت › 🤖 ربات › 📣 ارسال همگانی» starts the same, and follows every run.
- **`/emoji`** — premium emoji for the bot's texts and buttons: a message with them, written the way a customer should see
  it; the bot keeps their ids for the panel's picker, sends the message back as itself — whether they stay premium says
  whether the bot may use them —, and answers with a template to paste into a text ([Bot texts and
  keyboards](Bot-Texts-And-Keyboards.md#premium-emoji)).
- **The report group** — a receipt's «✅ تایید» and «❌ رد», a failed delivery's retry, an agency request's verdict, a
  ticket's answer by reply and its «🔒 بستن تیکت» ([Report group](Telegram-Group.md#acting-from-the-group)).
- **The shop's website** — the shop's daily work from their own account there, while the website lets its admins in
  ([Website](Website.md#the-shops-admins)).

An admin is a customer still: what is their own — their payment, their wallet, their service, their review, their agency
request, their own discount or «همکار» group — another admin decides.

## Watch out for

- **A relabelled keyboard button** — a customer's old keyboard sends the old label once, answered with the new menu.
- **A contact card sent at any step** — the mini app's «ثبت شماره تلفن» sends one whenever it is tapped — leaves the
  step only when the phone check takes it, the customer's number just verified: the greeting and the menu follow. Any
  other gets a word, nothing kept, the chat left at its step: «✅ شماره شما تایید شد.» for their own number already
  verified, «📱 ربات به این شماره نیازی ندارد و آن را ذخیره نکرد.» while the shop asks for no number.
- **The menu's buttons for the mini app, free tests, referrals, the agency, gift codes and the wheel** show only while the
  app is on and their programs run; a menu left with none of its buttons shows the shop's built-in menu instead ([the
  menu](Bot-Texts-And-Keyboards.md#the-menu)).

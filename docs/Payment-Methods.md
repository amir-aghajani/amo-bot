[فارسی](fa/Payment-Methods.md)

# Payment methods

«فروشگاه › روش‌های پرداخت», in both panels: the ways a customer pays. Each row is a method: a kind of payment, with a
label the checkout's button shows («کارت به کارت (ملت)»), the amounts it is offered for, and its settings. The checkout
offers every method that is switched on and takes the amount to pay, in the list's order — in the bot and on the shop's
website alike —, to every customer it may serve ([who may use a method](#who-may-use-a-method)).

## The least and most amount

Every method — the wallet too — has «کمترین مبلغ (تومان)» and «بیشترین مبلغ (تومان)»: whole Toman, blank for no bound.
The form says back what you typed («= ۵۰٬۰۰۰ تومان؛ برای مبلغ کمتر، این روش به مشتری نشان داده نمی‌شود.»). A checkout
offers the method only when the amount to pay — after its discounts — is within them, both ends included: a card for
50,000 Toman and up, say, or the wallet up to 5,000,000 Toman. Something free is not held to them: the wallet settles
it, whatever is picked.

- When the shop has methods switched on but none takes the amount, the bot says «برای این مبلغ روش پرداختی نیست…» under
  the checkout (its words are a text of the bot, «روش پرداختی برای این مبلغ نیست»), and the website's checkout gets no
  method for it.
- A customer who taps a method whose bounds changed since the checkout was drawn is shown the checkout again, nothing
  ordered; the website is refused under `method_id` in the method's own words («… برای مبلغ‌های بین ۵۰٬۰۰۰ تومان و
  ۵۰۰٬۰۰۰ تومان است؛ روش دیگری انتخاب کنید.»).
- «تمدید خودکار» renews from the wallet only a price within the wallet's bounds — the customer's own renewal price, an
  agent price or an automatic discount counted. A service whose renewal costs more (or less) than the wallet takes is
  not renewed by itself: its switch is not offered (the bot's service screen has none, the website reads it not
  offered), its customer is reminded of its end as of any service's
  ([Bot settings](Bot-Settings.md#reminders)), and it is renewed by hand.
- An order support makes for a customer by hand from their wallet («افزودن سفارش») is not held to the wallet's bounds:
  they are for the customers' own checkouts, and support's order is deliberate
  ([Orders and payments](Orders-And-Payments.md#orders-support-makes)).

## The wallet

«کیف پول» is part of every shop: one row, never added or deleted, with nothing to set but its label, its bounds and its
switch. It pays at once from the customer's balance — an agent buying from the main bot may go below zero by their
credit —, and the service is delivered there and then. It is never offered to top the wallet itself up: a top-up goes
by another method.

Switched off, nothing is paid from any wallet. The balances stay but cannot be spent, «تمدید خودکار» is no longer
offered (and stops renewing), and in the main shop agents cannot pay for traffic from their wallet or credit. Plans of
«پرداخت به ازای مصرف» leave the sale too, since the wallet pays for what they use; the one exception to «nothing is paid»
is the services of theirs already sold, which go on and are charged as before
([when customers do not see it](Pay-As-You-Go.md#when-customers-do-not-see-it)).

## Paid outside the shop

«خارج از فروشگاه» is part of every shop too, but support's alone: it records money a customer paid you outside the shop
(cash, another card) for an order you make for them by hand ([Orders and payments](Orders-And-Payments.md#orders-support-makes)).
It is never offered at checkout and not listed here; what it took counts in the shop's revenue, as a card's does.

## Who may use a method

Every method but the wallet and «خارج از فروشگاه» has a second tab in its dialog, «دسترسی»: who may pay with it, beyond
its switch. Card to card is the usual case — a card kept for the customers you know —, but any gateway takes the same
rules:

- **«حداقل عمر حساب (روز)»** — 0 to 3650, blank or 0 for none: a customer whose account is younger than this many days
  is not offered the method. An account's age counts from when the customer first came — their first /start in the
  bot, or their sign-up on the website —; a customer brought from another bot ([Importing](Importing.md)) keeps the day
  they joined it; one whose join date is unknown counts as old enough, and no age is shown for them. Saved with
  «ذخیره تغییرات», as the rest of the form.
- **«لیست سفید»** — customers who see the method even while it is switched off, or while their account is younger than
  its rule: card to card switched off for everyone but a few trusted customers, say. Its bounds, its cards' daily room
  and their [groups](#cards-for-some-customer-groups) still hold for them.
- **«لیست سیاه»** — customers who never see it: after a fake receipt, say.

Each list adds a customer with «افزودن مشتری» — the customer picker, which finds banned customers too and marks those
already on this list («الان در همین لیست است»), and an optional «چرا» note («رسید جعلی») — and shows
each with who added them — named as the payments screen names an admin — and when; «برداشتن» takes one off, and the
method's own rules hold for them again. The lists are saved the moment they change, not with «ذخیره تغییرات». A customer is on one list of a method at most: added to the
other, they move, the note replaced. One picked who is on this list already is not added again: their note is in the
field to change («ذخیره یادداشت»), and it and who added them stay as they are otherwise.

**Who sets a rule on whom**: nobody on their own account; the shop's admins on its website, not on an admin's or an
agent's account, nor the agent's own account in their bot (the panels' to change); the report group's admins, not on
an agent's nor the agent's own account in their bot; and a Telegram account linked as the owner, the owner alone. **A change drawn from a screen that showed another state** — another admin moved the
customer meanwhile — changes nothing, and says where they are now («این مشتری در این فاصله جابه‌جا شده و الان در «لیست
سیاه» این روش است؛ …»); the screen shows them as they are. So «برداشتن» takes a customer off only the list it was pressed
on: a block set meanwhile is never lifted unseen.

| The customer is | The method is |
|---|---|
| on its block list | never offered |
| on its allow list | offered, switched on or off, whatever their account's age |
| on neither | offered while it is switched on and their account is old enough |

The bot, the mini app and the website alike — every checkout, and every payment made, asks these rules of its
customer. Something free («🎁 دریافت رایگان») is taken whatever the lists and the account's age say: its checkout
lists every way switched on or allowed, and the wallet settles it. Each shop keeps its own rules — an
agent's for the methods of its shop —, and every change is logged with who made it.

**A blocked customer** finds the method gone from their checkout. One who taps it anyway — a button of a checkout drawn
before — gets a popup, «⛔️ این روش پرداخت برای شما فعال نیست؛ روش دیگری انتخاب کنید یا به پشتیبانی پیام بدهید.» (a bot
text, «روش پرداخت برای مشتری بسته است»), and the checkout again without it; the website is refused under `method_id`.
A receipt for a payment of it they still have open is not taken: «⛔️ رسید سفارش #… پذیرفته نمی‌شود؛ برای پیگیری به
پشتیبانی پیام بدهید.» (the bot text «رسید از مشتری مسدود»), the payment left for you to decide. And a customer on a
payment method's block list is never approved automatically. Their receipt never passes the review window — a block
makes their receipts for the method already in review yours to approve by hand, for good: lifting the block later does
not let the window approve them unseen. A bank SMS or Rikhtam deposit matching their payment is left unmatched and
reported to the report group, and that payment's order is kept open for you — it never expires unpaid meanwhile. Support
can still approve the payment by hand or attach the deposit to it from the panel, the bot or Rikhtam, since a person who
checked the money decides.

The same rules are set from elsewhere too:

- **The list** shows them under a method's name: «فقط برای حساب‌های بالای ۳۰ روز · ۲ در لیست سفید · ۱ در لیست سیاه». A
  method switched off whose allow list has customers says «خاموش · برای ۳ مشتری لیست سفید روشن» — wherever its switch
  shows, the bot's too.
- **A customer's page** has «روش‌های پرداخت»: how old their account is, and each method with whether it is offered to
  them now and why — «روشن», «خاموش», «حساب جوان‌تر از ۳۰ روز», «مسدود», «مجاز» — and their rule on it, set there:
  «پیش‌فرض», «مجاز», or «مسدود», which asks why ([Customers](Customers.md#a-customers-page)).
- **The bot**: «💳 روش‌های پرداخت» on the report group's customer card, where support spots a fake receipt — lifting a
  block asks first there too («✔️ بله») — ([Report group](Telegram-Group.md#a-customers-card)), and «⚙️ مدیریت»'s
  payment method screen, with «⏳ حداقل عمر حساب», «✅ لیست سفید» and «🚫 لیست سیاه»
  ([Managing the shop from the bot](Bot-Management.md#the-shop)).
- **The shop's admins on its website** set a customer's rules with the «رسیدها و روش‌های پرداخت مشتری» grant
  (`payments`); the methods' own lists stay the panels' ([Website](Website.md#the-shops-admins)).

## Card to card

«افزودن روش پرداخت» › «کارت به کارت»: the customer transfers the amount to one of your cards and sends a picture of the
receipt; support approves it, and the order is delivered. One method holds several cards; two methods are two buttons at
checkout, told apart by their labels.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says, 60 characters at most: «کارت به کارت (ملت)» |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for (above) |
| «توضیحات برای مشتری» | Optional, plain text under the card — in the bot and on the website, and under the way to support's private chat while card payments go there. The bot always adds «بعد از واریز، عکس رسید را همین‌جا بفرستید.» after a card, so do not repeat it |
| «تایید خودکار (دقیقه)» | The review window: blank or `0`, only by hand; up to 10080 (a week) — below |
| «کارت‌ها» | Its cards, one to 20 — below |
| «فعال» | Whether the checkout offers it |

### Its cards and their rotation

Each card of the method has:

| Field | What it is |
|---|---|
| «شماره کارت» | 16 digits, checked (Luhn), shown in groups of four as you type — a phone opens its number pad; pasted with spaces, dashes or Persian digits, it keeps the digits. No number twice in one method |
| «نام صاحب کارت» | As the bank shows it — the customer checks it before transferring |
| «بانک» | Optional: the card's bank («ملت»), shown to the customer under the card's number — in the bot and on the website —, in the panels and in the report group |
| «سقف روزانه (تومان)» | Optional: the most it takes in a day, on the shop's clock (its time zone); blank, no cap |
| «نمایش به» | The customer groups it is shown to; none ticked, everyone — [below](#cards-for-some-customer-groups). There once the shop has a group |
| switch | Off: no new payment is shown it |
| ▲▼ | The cards' order in the form (the pick does not follow it) |

Each new payment is shown **one of the cards at random**, among those switched on whose daily cap leaves room for its
amount (a top-up's with the few Toman it may add — [below](#a-random-sum-on-card-to-card-top-ups)) and that its
customer may be shown ([cards for some customer groups](#cards-for-some-customer-groups)). What came to a card
today is its payments made since the shop's midnight that are paid, refunded or still waiting (pending, or with a
receipt in review); a rejected or cancelled one does not count.

- With no card left that has room, the method is not offered for that amount, as with its bounds; a smaller amount may
  still fit.
- A customer's own payment still waiting for its transfer stays theirs: the method stays on their checkout of the same
  thing and shows them that payment again — even when that payment took its card's last room, or its card was switched
  off since.
- Two payments asking for a card's last room at the same moment are made one after the other: the second is held to
  what the first took.

The list says when no card is left to show: «کارتی ندارد», «همه کارت‌ها خاموش‌اند», or every card switched on full for
today — each with «به مشتری پیشنهاد نمی‌شود».

While card payments go to support's private chat ([Bot settings](Bot-Settings.md#card-to-card-payments)), no card is
picked at all: the method is offered whatever its cards' switches, caps and groups, no cap fills, and the list says «پرداخت کارت
به کارت به پیوی پشتیبانی می‌رود؛ کارت‌ها به مشتری نشان داده نمی‌شوند …» in place of the caps. Those payments name «کارت در
پیوی پشتیبانی داده شد» where a card would be.

A payment is shown **the same card every time**: tapping the method again, sending the receipt later, the website asking
again with its key — even after the card was switched off, filled its cap or was given to other groups. The payments screen, the receipt's review
and the report group's line («🏦 کارت: 6037 •••• •••• 1119 · holder · bank») name the card each payment was shown, so you
know where to look for the money.

The customer sees the amount, the card's 16 digits (a tap copies them), the holder, its bank and your words; the shop's
website shows the same. They send the receipt in the bot — a photo, or a picture sent as a file — or upload it on the
website. It waits under «فروش › پرداخت‌ها» › «در انتظار بررسی», and in the report group's «رسیدها» with «✅ تایید» and
«❌ رد» ([Orders and payments](Orders-And-Payments.md#payments)).

While the order would be dropped unpaid within a day («مهلت سفارش پرداخت‌نشده»,
[the task schedule](Running-In-Production.md#the-task-schedule)), the bot's card ends with until when it may be paid —
«⏳ مهلت پرداخت: تا ساعت ۱۴:۳۰», or «فردا ساعت …» (the shop's next calendar day), on the shop's clock (a bot text,
«مهلت پرداخت سفارش») —, and so do the mini app's pay screen and support's reminder («یادآوری به مشتری», which counts
the order's idle time afresh from then); a later deadline is not shown. A card payment in support's private chat shows
none: nothing drops it.

### Cards for some customer groups

A card's «نمایش به» limits it to some of the shop's customer groups ([Customers](Customers.md#groups)): a card for your
VIP group, another for your colleagues, the rest for everyone. Tick one group or more; with none ticked, everyone sees
it. The line under the boxes says who does («فقط مشتری‌های گروه «VIP» این کارت را می‌بینند.»). «گروه تازه» above the boxes
makes a group by its name without leaving the form, ticked for that card ([Customers](Customers.md#groups)).

- **A customer in one of a card's groups** is shown one of their groups' cards — switched on, with room for the amount
  today, at random among those as above. Only when none of those has room — all full, or all switched off — are they
  shown one of the cards for everyone.
- **Nobody outside a card's groups ever sees it**: not when the cards for everyone are full, nor when it is the only card
  with room. Where no customer is known — a visitor of the website, say —, only the cards for everyone count.
- **When every card switched on is limited to groups**, a customer in none of them is not offered card to card: the
  method leaves their checkout, as when no card has room. The form warns of it («همه کارت‌های روشن مخصوص گروه‌ها هستند؛ به
  مشتری‌ای که در هیچ‌کدام از این گروه‌ها نیست کارت به کارت پیشنهاد نمی‌شود.»), and so does the list under the cards
  («همه کارت‌های روشن مخصوص گروه‌ها هستند؛ به مشتری بیرون از این گروه‌ها پیشنهاد نمی‌شود.»). Keep one card for
  everyone to keep the method open to all.
- A customer on the method's allow list ([above](#who-may-use-a-method)) is held to the cards' groups too, as to their
  daily room.
- **A payment keeps the card it was shown** ([above](#its-cards-and-their-rotation)): a card's groups changed later, or
  the customer's, move no open payment.
- **A group a card is shown to alone is not deleted**: with no group left, the card would be shown to everyone. The
  delete is refused, naming the cards — three at most, the rest counted — («یک کارت فقط به این گروه نشان داده می‌شود و
  اگر گروه حذف شود به همه نشان داده می‌شود؛ اول گروه دیگری به آن بدهید یا آن را برای همه بگذارید: …»). Give the card
  another group, or none (for everyone), first; then delete the group. A card switched off counts too, since switched on
  again it would be everyone's; a card shown to that group and others keeps the others.
- While card payments go to support's private chat, no card is picked, so the groups change nothing: the method is
  offered to everyone ([above](#its-cards-and-their-rotation)).
- **Restoring a backup made before 0.11.2** keeps the cards' groups as they are now, and switches off a card it would
  leave in none of its groups, so it is never shown to everyone ([Backups](Backups.md#restoring)).
- The bot's «⚙️ مدیریت» sets a card's groups too, from the card's «👫 گروه‌ها». While the shop has groups, a card added
  there is made switched off and its groups open at once, to be switched on once they are picked — or for everyone
  ([Managing the shop from the bot](Bot-Management.md#the-shop)); the panel's form adds cards as before.

## Approving receipts by themselves

With a review window of, say, 30 minutes, a receipt **sent in the bot** — or uploaded in the mini app — that nobody
approved or rejected in that time is approved by itself, and its order delivered — as if support had approved it; the
payments list marks it «تایید خودکار». The customer is told only the longest wait — «حداکثر تا ۳۰ دقیقه دیگر» —, never
that it is automatic.

- A receipt **uploaded on the website is approved by itself only when the customer's account is a Telegram account**
  (they signed in with Telegram), as every mini app customer's is. One whose account only an email or a mobile number
  vouches for never is: it may have been made a minute ago. The report group's line says so under it.
- A receipt whose **picture was sent for another payment too** is never approved by itself, nor is the other one: both
  wait for you ([receipts](Orders-And-Payments.md#receipts)), and the customer is promised no longest wait.
- It approves only while the order is still waiting: a receipt whose order was paid another way meanwhile stays with
  support. And it approves only a receipt still in review: one support rejects or cancels in the same moment stays
  rejected or cancelled.
- It runs with the scheduler, every minute by default ([the task schedule](Running-In-Production.md#the-task-schedule)):
  without the cron (or the poller) nothing is approved by itself.
- The window read is the method's as it is when the scheduler looks: raising it delays receipts already waiting, and
  setting it to `0` stops approvals even for customers already told a wait.
- It applies to a method switched off too, for the receipts it already has.
- It never approves a customer on the method's block list: their receipt waits for you, and stays yours when the block
  is lifted later — so does one whose customer was blocked while the window ran
  ([who may use a method](#who-may-use-a-method)).

A window trades checking for speed: a fake receipt is approved too. Keep it for a card whose statements you watch.

## Confirmed by the bank's SMS

The bank texts you every deposit to your card. An app on the phone that gets those SMS reads them and tells the shop of
each deposit — which then approves the card payment it pays, by itself, in seconds: the customer transfers the exact
sum and is done, with no receipt to send and nobody to wait for. Unlike a review window, nothing is approved that the
bank did not say came in. Two apps do it, each its own way in, alone or together: **ForApp** («فوراپ»,
[github.com/erfjab/forapp](https://github.com/erfjab/forapp)), a free open-source Android app that forwards each SMS to
the shop, and **Rikhtam** («ریختم», rikhtam.com), a paid service whose app tells Rikhtam and Rikhtam the shop
([below](#through-rikhtam)).

**Setting up ForApp** — «روش‌های پرداخت» › the card «تایید خودکار واریز»: switch it on and save. The card «اتصال فوراپ» then
shows the steps: download ForApp («دانلود فوراپ») on the phone that receives the bank's SMS and let it read them; add a
webhook destination; paste the shop's **webhook address** and **API key** from the card (each with «کپی»); send the
app's test message. The card says when ForApp's last test and last SMS came — «هنوز پیامی نرسیده است.» until then;
Rikhtam's deposits do not count there. While ForApp's first message is awaited, the card reads it again every few
seconds, so the test shows without a reload. Each shop has its own address and key (an agent's too); «ساخت کلید تازه»
makes a new key, and the old one stops working at once — give the app the new one.

**How a payment is matched** — while it is on, every card-to-card payment (a purchase, a renewal, an extra, a top-up,
in the bot, on the website and in the mini app) asks the price plus 1 to 999 Toman at random, a sum no other card
payment of the shop may still be paid at asks: an open one, one whose receipt you refused while its order is open, and
one refused, dropped or approved by hand in the last three days (its customer may still transfer the sum shown). The
customer is told to pay exactly that sum, to the last digit, and that it is confirmed by itself, usually within a
minute. A method whose «بیشترین مبلغ (تومان)» leaves no room above the price asks the price itself, and its customer is
asked for the receipt as usual. So does a payment when every sum of its own is taken — about a thousand checkouts at
one price within three days, the abandoned ones counted —; and when another payment asks that price too, it shares the
sum: its customer is asked for the receipt, no SMS approves it, and an SMS of that sum is held unmatched for you while a
payment that shares it may still be paid. When a deposit — an SMS ForApp recognised as a bank's deposit, or one Rikhtam reports —
has the sum of exactly one open payment — waiting for the transfer, for its receipt to be reviewed, or refused while its
order is open — made before the SMS came, the payment is approved as support would: the service is delivered and the
customer told. The payments list
shows «تایید با پیامک بانک» on it, and so does its report in the report group. The few Toman are part of what the
customer paid: a top-up credits them, and a refund gives back the whole payment.

**Never on a guess** — nothing is approved when:

- **no open payment asks the sum** (a customer who rounded it, a transfer from someone else, an SMS from before the
  payment was made), or **ForApp did not recognise the SMS as a bank's deposit**: «💰 واریز بدون پرداخت» in the report
  group's «رسیدها», with the SMS and why — match it to the customer's receipt by hand. When an order of that sum was
  dropped unpaid in the last three days, its note names it: a transfer that came late;
- **more than one does** (payments made before you switched it on ask the price itself): «⚠️ واریز با چند پرداخت
  هم‌مبلغ», naming them — none is approved, you pick the right one;
- **the one that does is a blocked customer's** ([who may use a method](#who-may-use-a-method)) — its order then waits
  for you and never expires unpaid —, or **shares its sum**: marked so (above), or another card payment of that sum is
  still open or was decided in the last three days with no SMS naming it — two payments of one plain price from before
  you switched it on, say, one of them refused or approved by hand: «💰 واریز بدون پرداخت», its note saying which —
  approve it by hand, or attach the deposit;
- **the SMS is a withdrawal**, has no sum ForApp could read in Rial, or is more than three days old: kept, and nothing
  else.

A payment you or the review window approved before its SMS came is only confirmed by it: nobody is told twice — unless
another payment shared that sum in the last three days: then the SMS may be the other's, and it stays «💰 واریز بدون
پرداخت» for you. Every SMS
that came — and what came of it — is listed in «پرداخت‌ها» › «واریزهای پیامکی», with its tabs («بدون پرداخت», «چند
پرداخت», «تاییدشده», «نادیده», «آزمایشی») and its text; it is kept 90 days. The same SMS sent twice counts once.

A customer's receipt still works as before: one who sent it anyway is approved by the SMS all the same. Only a card
whose SMS reach the phone is confirmed this way — a payment to another card waits for its receipt as usual.

### Through Rikhtam

Rikhtam's app on your phone reads the bank's deposit SMS and tells Rikhtam, and Rikhtam tells the shop of each deposit
at the address the shop registered with it. Rikhtam charges a fee for every deposit it confirms (below); ForApp is
free. The two may run side by side: a transfer both tell approves its payment once, whichever tells it first — the
other's word only confirms that payment (listed «تاییدشده», nothing for support, Rikhtam told it was taken), never
another payment that asks the same sum since.

**Setting it up** — the card «اتصال ریختم», under «تایید خودکار واریز», shows the steps:

1. In Rikhtam's panel (rikhtam.com), «درگاه‌ها», make a gateway for the shop's domain — the domain of the shop's address
   («آدرس سایت», `APP_URL`, [Panel settings](Panel-Settings.md#the-app)), which the card names; a subdomain of it is
   fine — and copy its «کلید امنیتی».
2. Paste it in «کلید امنیتی درگاه ریختم» and press «اتصال». The shop registers its own address with that gateway
   (`https://<the shop's address>/webhooks/rikhtam/<the shop's number>`): there is nothing to paste back at Rikhtam.
   Connecting switches «تایید خودکار واریز» on, if it was off.
3. In Rikhtam's app, attach the bank account of the cards your customers pay to to this gateway — its account number
   as the bank's SMS writes it, not the card's number nor its Sheba.
4. Check the connection with «تست سلامت درگاه», in Rikhtam's panel or its app.

The shop's address must begin with `https://`: Rikhtam sends deposits only to an https address on the gateway's
domain, and the card says so before asking Rikhtam. Anything Rikhtam refuses is said under the key, and nothing is
kept: a key that is no gateway's at Rikhtam; a key another shop of this site has connected already — Rikhtam sends a
gateway's deposits to one address alone, so make each shop a gateway of its own —; an address on another domain than the
gateway's — make the gateway with the shop's domain, or put the address the refusal names in the gateway's «آدرس
کال‌بک» at Rikhtam —; an address that is not a public one; Rikhtam not answering just now.

Connected, the card shows the gateway's domain, its number at Rikhtam and since when, and the shop's address there (to
copy, for reference). «ثبت دوباره آدرس» registers the address again — after the shop's address changed; a refusal says
why, and when the key was changed or deleted in Rikhtam's panel, points to «تعویض کلید». **«تعویض کلید»** takes the
gateway's new key while connected: it replaces the old one, and the address is registered again with it (refused, the
old key stays). «قطع اتصال», asked first, forgets the key: what Rikhtam reports from then on approves nothing, and the
gateway stays in Rikhtam's panel. Each shop connects its own (an agent too). The same key serves Rikhtam's
[crypto payments](#rikhtams-crypto-payments).

**How its deposits are matched** — as ForApp's (above): every card payment asks a sum of its own, and a deposit with the
sum of exactly one open payment approves it, «تایید با پیامک بانک» on it. Rikhtam sends no SMS, only the money that came
in: «واریزهای پیامکی» shows its sum, the account's last four digits and its time, from «ریختم». **Rikhtam confirms no
card payment under 10,000 Toman**: set your card methods' «کمترین مبلغ (تومان)» to 10,000 or more.

- A deposit that pays no open payment, or more than one, is told back to Rikhtam as taken by none: Rikhtam offers it to
  the next gateway on the same bank account, and once none takes it, leaves it to you to attach by hand. The report
  group hears of it as of ForApp's («💰 واریز بدون پرداخت», «⚠️ واریز با چند پرداخت هم‌مبلغ»).
- While «تایید خودکار واریز» is off, Rikhtam's deposits approve nothing and are not kept here — Rikhtam keeps them, and
  one may still be attached by hand.
- One sent while the shop was out of reach comes again later: Rikhtam tries again a minute, then minutes, then hours
  apart. The same deposit sent twice counts once.

**Attaching a deposit by hand** — a customer who rounded the sum, or paid before their payment was made, is not
approved by itself. Attach their deposit to the payment:

- in Rikhtam's app or panel, naming the payment's number (the «#…» the payments screen shows); or
- here: a card payment waiting for its transfer or its receipt offers **«پیوست واریز ریختم»** in its review («فروش ›
  پرداخت‌ها») while Rikhtam is connected — the deposits of the last 20 days no payment took (40 at most), the sum closest
  to the payment's first, each one's difference said («همین مبلغ» on the exact sum); one short of the order's own price
  is marked «کمتر از مبلغ سفارش» and cannot be picked. Pick one and «پیوست و تایید». On the website it asks for a recent
  sign-in, as an approval does, and the shop's admins attach there only to a payment whose receipt is in review. The
  bot's management has it as «📎 پیوست واریز ریختم», for its admins too, as for you.

Either way Rikhtam sends that deposit to the shop again, named for the payment, and the shop approves the payment as
support would — even while «تایید خودکار واریز» is off, since you chose the deposit — when it is one of the shop's card
payments, still open, its order open, and the deposit is at least the order's own price (a customer who left out the
few Toman is paid all the same). A payment you or the review window approved already is only confirmed by it, as by a
deposit of its sum that came by itself: nothing is delivered twice. Otherwise nothing is approved, saying why: no card
payment of that number, one another deposit paid already, one cancelled or expired, or a deposit short of the order's
price. Rikhtam takes its usual fee for the deposit; the notice says how much. Should Rikhtam's answer be lost, or come
as a refusal, after the shop did approve the payment with that deposit, the notice says so — approved, Rikhtam unheard
(its panel may still show the deposit as not attached) —; and an attach that failed or got no answer reads the payment
again, so the review shows it as it now stands.

**Its fees** — Rikhtam charges for each deposit it confirms, an attached one too, and invoices you once what you owe
reaches 10,000 Toman; while its fees are unpaid it attaches nothing. Its crypto payments have a fee of their own.

**If it does not work**, check that: the shop's address begins with `https://` and is on the domain the Rikhtam gateway
was made for; «تست سلامت درگاه» passes (a wrong key fails it); the bank account is attached to this gateway in Rikhtam's
app, its number as the SMS writes it; «تایید خودکار واریز» is on; after the shop's address changed, «ثبت دوباره آدرس»
was pressed; and after the gateway's key was changed at Rikhtam, the new one was given with «تعویض کلید».

## A method that asks in another currency

A gateway may take its payments in another currency than Toman: [NOWPayments](#nowpayments), [OxaPay](#oxapay), [Crypto
Pay](#crypto-pay) and [CoinPayments](#coinpayments) ask in US dollars, and [Telegram Stars](#telegram-stars) in Stars,
at a rate worked out of the dollar's. The three methods that take a coin [straight to your own
wallet](#straight-to-your-own-wallet) ask in that coin: Tether, TRX or GRAM. The other gateways told on this page, and
card to card, ask in Toman. The order and its payment stay in Toman, and so do the method's least and most amount,
judged on the order's Toman. Such a method:

- **Asks a price written exactly in its currency as it is** — a plan priced in dollars, a plan's fixed dollar price
  («قیمت ثابت ارزی», [Plans](Plans.md#fixed-prices-in-other-currencies)), an extras list or the builder priced in
  dollars —, after the order's discounts, which take the same share: a plan of 5.00 dollars at a 20% sale asks 4.00. A
  method that asks in Tether does the same with a price written in Tether. A price in Tether is no dollars, nor one in
  dollars Tether: it is converted.
- **Converts anything else** — a Toman price, a Tether one, a wallet top-up, an agent's traffic — at the currency's
  rate: the method's own, if it has one, else the shop's in [«نرخ ارز»](Exchange-Rates.md) **without your markup** (the
  markup raises prices, never lowers what a payment asks), rounded up to the currency's decimals — a 123,456-Toman order
  at 100,000 Toman a dollar asks 1.24.
- **Is offered while it can ask** — while its currency's rate is usable, or while it has a rate of its own. Otherwise it
  is left off the checkout ([Exchange rates](Exchange-Rates.md#while-a-currency-cannot-be-used)); tapped on a checkout
  drawn before, it says ««…» به دلار آمریکا پرداخت می‌شود و نرخ آن فعلا در دسترس نیست؛ روش دیگری انتخاب کنید.».
- **Says what it asks before the customer pays** — on the checkout beside it (in the bot a line under the checkout,
  «💵 NOWPayments: 5.00 USD»; under its name in the mini app), and on its pay page
  ([Bot guide](Bot-Guide.md#paying-online), [Mini app](Mini-App.md#what-customers-do-in-it)). A converted sum follows
  the rate until the payment is made: should the rate move between the checkout and the tap, the pay page says the sum
  then asked. Once the gateway's page is open, its sum stays.

The payment keeps what it asked — the sum, the currency and the rate — and **what it was worth in Toman**: the sum at
that rate, never more than the order's Toman. Refunds, a late payment's money to the wallet, cashback, a referrer's
commission and the shop's takings count that worth ([Orders and payments](Orders-And-Payments.md#a-payment-in-another-currency)).

## Every online gateway

The online gateways are CubePay, Zarinpal, AtlasPay, AbanGateway, AqayePardakht, Variza, Bluepal, Rialit, Rikhtam's
crypto payments, NOWPayments, Zibal, NextPay, BitPay.ir, Vandar, PayPing, PayStar, OxaPay, Crypto Pay, CoinPayments and
Telegram Stars (Telegram itself in the gateway's place) — each below. The three methods [straight to your own
wallet](#straight-to-your-own-wallet) have no gateway at all: these rules hold for them too, their network in the
gateway's place, but for what that section says of them. The customer pays on the gateway's page (or to the card it
gives to show), the gateway confirms it, and the order is delivered with no receipt and nobody to approve it. What
follows holds for each of them.

**Try each one with a small real payment before your customers do.** How the shop judges a gateway's answers follows what
the gateway publishes of its API and is tested against stand-ins of it, not against live services, so a gateway may
answer something its documentation does not say. The shop is careful then: what it does not understand delivers nothing —
it asks again, or the payment is [held for you](#a-payment-held-for-you). Pay an order of your own, see it delivered,
then refund it.

**Its notes.** The method's form lists the gateway's notes under its fields — when you add the method and when you edit
it: what the gateway needs of the shop (an address on `https://`, a domain registered with it), how long its page takes
money, its least and most amount, and, for Variza, Rialit and Crypto Pay, the webhook address to give it (NOWPayments'
address, which the shop gives it with each invoice, too).

**Its secret** — the token, code or key — is kept encrypted and never shown again: a blank field keeps it, a new one
replaces it, and it is never cleared. One that can no longer be read (the shop's `APP_KEY` changed) reads as none:
type it again.

**The page.** The checkout answers with the gateway's page — «💳 پرداخت», the exact sum it asks, and until when it takes
money —, in the bot and on the website alike ([Bot guide](Bot-Guide.md#buying)). The sum may be more than the order's:
a few Toman the gateway adds to tell transfers apart, or a fee passed on to the customer, said apart («(شامل ۲٬۰۰۰
تومان کارمزد درگاه)»). The customer pays that exact sum. The order is paid, delivered and credited at its own price (a
top-up credits its own amount); the rest is the gateway's. When the gateway gives a card to show, the bot shows it under
the page with the exact sum and copy buttons, protected as a card transfer's message is, and the website gets it too.

**One page a payment.** Tapping the method again while its page has more than three minutes left shows the same page —
two taps at the same moment too: the shop keeps one page a payment. After that, the gateway is first asked about the old
page, since a bank's text can reach it minutes after the transfer. Paid there, the order is delivered and no new page
opens; otherwise a new payment opens a new page. A page is never shown again once it was opened in the other mode — test
or live — than its method is in now, or, for Zarinpal, Zibal, BitPay.ir, PayStar, OxaPay, Crypto Pay, CoinPayments and
Telegram Stars, under a merchant code, key, account or bot changed since: a new one opens.

**With money in, no second page.** Once a gateway says money came in on a payment it has not settled yet (below, "Money
in, not settled yet"), paying the order again with the same method opens no other page, so nobody pays twice:

- the customer reads that the payment is being reviewed, and not to pay again. On a gateway whose page takes a sum in
  parts — AbanGateway, AtlasPay, CoinPayments —, and while that page is open, «💳 پرداخت» leads back to it: «اگر فقط بخشی
  از مبلغ را پرداخت کرده‌اید، بقیه آن را با دکمه زیر در همان صفحه پرداخت کنید.»;
- where the page opens only once and the customer was led on to it ([Vandar](#vandar), [PayStar](#paystar)), they read
  «⏳ پرداخت سفارش #… به درگاه رسیده و در حال تایید است؛ دوباره پرداخت نکنید.»;
- where the payment was opened under a merchant code or key changed since, they are sent to support, as below.

It ends by itself: the payment is settled, closed, or [held for you](#a-payment-held-for-you). Another way to pay stays
open to the customer meanwhile.

**The gateway's word, never a call's.** A gateway may call the shop's address the moment it confirms a payment. The shop
never takes the call as proof: it asks the gateway itself, then delivers the order and tells the customer — once,
however many times it is told. Calls about one payment make it ask six times a minute at most; a call past that is
answered with what the shop already knows. Rialit's webhook, which nothing signs, and Rikhtam's word that a crypto
invoice was paid are such calls too: each only names a payment for the shop to ask about. NOWPayments' notice is
believed only signed with your IPN secret, and only that far: it names which of NOWPayments' payments the shop asks
about ([below](#nowpayments)). Crypto Pay's webhook is believed only signed with your token, and is only such a reason
to ask. A payment opened in a gateway's test mode (Zarinpal's sandbox, Zibal's test account, AbanGateway's or BitPay's
test key, AqayePardakht's `sandbox` pin, OxaPay's sandbox, Crypto Pay's testnet) is never asked once its method is live:
it is closed at once, its note «در حالت آزمایشی باز شده بود» — no money moved on it, and a test service's "paid" would
deliver its order for nothing. The shop also asks:

- when the customer taps «🔄 بررسی پرداخت» (a website can ask too);
- when support presses «استعلام از درگاه» on the payments screen;
- by itself: every few minutes while a page is open — for NextPay, PayPing, PayStar and Vandar, until the time they give
  the shop to verify a payment has passed too (below) —, then every quarter of an hour for two hours after that — the
  defaults of [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule); a payment failed or cancelled meanwhile
  too. Each run asks those still at the first pace first, and keeps two of its ten asks for the others. So a lost call
  delays nothing for long (with the cron or the poller running: [Running in
  production](Running-In-Production.md#the-scheduler)) — but for [BitPay.ir](#bitpayir), which can be asked only with
  what the customer's return brings (below).
- by itself, about a transaction named on the payment — by the customer's return (BitPay.ir, PayPing, PayStar), by a
  signed notice (Crypto Pay, NOWPayments) or Telegram's word of a payment in Stars, or given by hand —, until the gateway
  has answered about it and for 24 hours at most, counted from the last one named, whatever became of the order and
  however long ago the page closed. A hash given on a payment [straight to your wallet](#straight-to-your-own-wallet) is
  asked about for the whole 24 hours. This does not keep the order open: money found once it closed goes to the
  customer's wallet.

**Gateways that hand the money back.** NextPay, PayPing and PayStar give the customer's money back when the shop has not
verified a payment within 10 minutes, Vandar after 20 minutes — counted from when the payment was opened or from when
the customer reached the bank's page: its documentation says both. The shop verifies the moment the customer comes back;
for one who does not, the scheduler asks at «بررسی پرداخت‌های آنلاین»'s «فاصله پرسیدن، صفحه پرداخت باز» not only while
the page is open but until that window has passed for a payment made in the page's last moment: 12 minutes past the
page's end for NextPay, PayPing and PayStar, 42 minutes after the payment was opened for Vandar. So keep «فاصله پرسیدن،
صفحه پرداخت باز» at a few minutes (3 by default) — «فاصله پرسیدن، صفحه بسته» starts only once that window is over —, and
keep the cron or the poller running ([«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule)). The hours the
shop still asks after a page closed, and those its order is kept, count from the window's end too. Money a gateway
handed back never reached you: the payment closes, and the customer pays again — but one the gateway had said was paid,
or that money came in on, or one paid another amount than asked that the shop therefore never verified, is [held for
you](#a-payment-held-for-you) with a note saying the gateway gives the money back.

**A gateway asked only with what the customer's return brings.** BitPay.ir answers about a payment only by the
transaction id it writes in the address it sends the customer back to, and cannot look a payment up by the shop's id.
The shop keeps what each return names on the payment — the newest five ids; a newer one takes the oldest one's place,
which is asked about once more as it goes, and a return to a payment already paid answers paid — then «🔄 بررسی پرداخت»,
support's «استعلام از درگاه» and the scheduler ask with it too, until the gateway has answered about it, 24 hours from
the last one named at most. Should the gateway give no answer at all in that time, the payment is [held for
you](#a-payment-held-for-you), still waiting or closed. An
id a return named, or support gave, that nothing will ask about again — dropped while the shop's asks are held back, not
kept, or its gateway out of reach as it was asked once more — is named in the log and in the report group's «خطاها» («⚠️ شماره تراکنش پرداخت آنلاین از درگاه پرسیده نشد»,
saying where the id came from; three times a payment a day at most), for support to give by hand («ثبت شماره تراکنش»). A
customer who pays and closes BitPay's page without coming back leaves the shop nothing to ask with, and the shop never
takes that for "not paid": while the page is open, «🔄 بررسی پرداخت» says the gateway was not asked; once it closed, the
payment fails with a note of its own — «مهلت پرداخت در درگاه تمام شد و بازگشتی از صفحه درگاه به فروشگاه نرسید؛ این درگاه
بدون شماره تراکنشی که در بازگشت می‌دهد استعلام نمی‌شود. اگر پرداخت انجام شده است، پشتیبانی آن را در پنل درگاه بررسی و
ثبت می‌کند» —, and the customer is told to write to support rather than pay again. Support reads the transaction id in
BitPay's panel and gives it with «ثبت شماره تراکنش» ([BitPay.ir](#bitpayir)). PayPing's return names what its verify
takes too: the shop keeps it and verifies with it first, and asks PayPing's report for a customer who never comes back.
PayStar's return names what confirming its payment needs: for a customer who never comes back the shop learns that money
came in, but cannot confirm it, and PayStar gives it back ([PayStar](#paystar)).

**A gateway that answers no question.** Variza cannot be asked about a payment. Its one word is the webhook it signs with
a secret only it and the shop know, sent to the shop's one address for it ([below](#variza)). The shop believes a
webhook only when the signature is one of its methods', keeps what it said on the payment, and acts on it as on an
answer — once, however many times it is sent. A webhook no method signs is refused and changes nothing. «🔄 بررسی
پرداخت», the customer's return, support's «استعلام از درگاه» and the scheduler read what the webhook said.

**While the shop updates**, a gateway's webhook or callback and what a customer's return brings back are kept as they
came, and heard once the shop is open, checked as on any day; a customer coming back sees a page that opens the result by
itself. The time the update took is left out of the hours below, so no payment is given up on for it. One that could not
be heard after ten tries, whose kept file cannot be read, or that had no room, is said in «خطاها» ([Upgrading](Upgrading.md#from-the-panel)).

**A page that closed unpaid** fails its payment («مهلت پرداخت در درگاه تمام شد»), and the customer starts again. Two
hours after its page closed (by default, «پرسیدن پس از بسته شدن صفحه»; for NextPay, PayPing, PayStar and Vandar, after
their window above), the shop stops asking about it. **Until then its order is kept**: an order whose page still takes
money, or whose page the shop still asks its gateway about once it closed — within those hours, and a payment still
waiting after that until the shop's last ask closes it —, never expires, not by «مهلت سفارش پرداخت‌نشده» nor by a
discount code's hold — keeping what it holds meanwhile, a code's use among them —, so money the gateway confirms late
still delivers it instead of going to the wallet. An online order may so outlive a short «مهلت سفارش پرداخت‌نشده» by its
page's time and those hours; a card-to-card order follows the setting alone.

**Money in, not settled yet.** A gateway may say money came in on a payment it has not settled yet: AtlasPay with a
receipt in review, or an underpayment whose rest the customer said they would pay; AbanGateway with an invoice split
into parts and paid in part, whose page then stays open for the rest as long as AbanGateway's own; NOWPayments, OxaPay
and CoinPayments with a coin being confirmed, or on its way to you; PayPing with a paid payment it is still confirming;
PayStar with one whose customer has not come back yet; Zarinpal, Zibal, Vandar, PayPing, PayStar and AbanGateway with
one they say is paid but do not confirm — the answer to the shop's verify lost, refused or an error; Telegram Stars with
one the bot's list does not show yet; a payment straight to your wallet with a transfer its network has not made final.
The shop does not give up on such a payment: it asks every quarter of an hour until 48 hours after its page closed (by
default; for PayPing, PayStar and Vandar, after their window above), and settles it as soon as the gateway does.
Meanwhile its order never expires — not by a discount code's hold nor by the unpaid limit —, so a payment settled late
delivers it. Still unsettled then, the payment is [held for you](#a-payment-held-for-you). Should the gateway close it
unsettled before — AtlasPay rejecting the receipt, AbanGateway's invoice paid in part expiring, a gateway that had said
"paid" calling it failed, expired, cancelled or given back —, it is held for you at once, never closed as unpaid: money
may have left the customer's account.

**No money is lost.** Money a gateway takes for an order that is no longer waiting — paid another way, cancelled, or
expired, its page asked about no more — goes to the customer's wallet («پرداخت آنلاین #… پس از بسته شدن سفارش #…»); a
page paid late while its order is still kept pays the order. The customer
and the report group's «شارژ کیف پول» are told
([Orders and payments](Orders-And-Payments.md#money-that-came-after-its-order-closed)). A refund works as a card's does:
a service's money goes to the customer's wallet, a top-up comes back out of it.

**A gateway that will not open a page** — out of reach, a secret it does not take, an account not ready — refuses the
checkout. The customer reads «درگاه پرداخت الان در دسترس نیست؛ …» — for Telegram Stars and a payment straight to your
wallet, «این روش پرداخت الان در دسترس نیست؛ …» — and picks another way, the order is left open, and the log says what the
gateway said, your key masked in it. A gateway that cannot be asked about a payment — out of reach, or
answering a server's error or a page that is not its own — changes nothing: the customer is told to try again a little
later («نتیجه پرداخت الان معلوم نشد. …»), and the scheduler asks again. A payment opened under a [Zarinpal](#zarinpal) or
[Zibal](#zibal) merchant code or [BitPay.ir](#bitpayir) key changed since — or under another PayStar gateway id, OxaPay
key, Crypto Pay app, CoinPayments account or Stars bot than the shop has now — is not asked at all: the customer reads
that the shop does not get its result from the gateway by itself, and, should they have paid, not to pay again but to
write to support («فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد؛ …»; in the bot a text you may reword, «پرداخت
با کد قبلی درگاه»), and it is [held for you](#a-payment-held-for-you) once the shop's asks of it end — unless its
gateway had already said, under the code or key it was opened with, that it was not paid.

**The page a customer comes back to.** Zarinpal, AbanGateway, AqayePardakht, Variza, Bluepal, NOWPayments, Zibal,
NextPay, BitPay.ir, Vandar, PayPing, PayStar, OxaPay, Crypto Pay and CoinPayments — and Rikhtam's crypto payments, on a
shop whose address begins with `https://` — send the customer's browser back to the shop's address, by a link or by a
form their page posts (Rialit sends no one back, and a payment in Stars is made in Telegram itself: the customer returns
to the bot or the website themselves). That visit, too, only makes the shop ask the gateway (or, for Variza, read what
its webhook said; for BitPay.ir, PayPing and PayStar, keep what it names and ask with it). The browser is shown a small
page of what came of it, under the shop's name:

- «✅ پرداخت شما تایید شد» — the order paid; or «💰 مبلغ به کیف پول شما اضافه شد» — money that came once its order had
  closed, in their wallet;
- «⏳ پرداخت شما هنوز تایید نشده است» — nothing yet: once paid it is confirmed by itself within minutes; or, for BitPay.ir
  and a return that named no transaction of the payment's, that this gateway does not tell the shop by itself: should
  they have paid, they message support with the order's number; or, for a payment opened under a merchant code or key
  changed since, that the shop does not get its result from the gateway by itself: should they have paid, not to pay
  again — support checks it at the gateway;
- «⏳ پرداخت شما رسیده و در حال بررسی است» — money came in and is not settled yet: not to pay again. While a gateway's
  page is open for the rest of a sum paid in part (AbanGateway, AtlasPay, CoinPayments), it says to pay the rest there;
- «⚠️ واریز شما کامل نیست» — a coin sent to [your own wallet](#ton) came to less than the sum: the whole of it is to be
  sent again while the payment's time lasts, and after that they write to support;
- «❌ پرداخت انجام نشد» — not paid: should money have left their account, they message support with the order's
  number;
- «🎧 پرداخت شما به بررسی پشتیبانی رسید» — [held for support](#a-payment-held-for-you): not to pay again; or «↩️ مبلغ
  پرداخت به حساب شما برمی‌گردد» for one its gateway never verified and gives the money back — on a gateway asked in
  another currency (NOWPayments, OxaPay, CoinPayments) «↩️ مبلغ پرداخت برمی‌گردد», which tells them to look at the email
  they gave on the gateway's page;
- «⏳ نتیجه پرداخت هنوز معلوم نیست» — the gateway not answering now: should they have paid, not to pay again but to open
  the page again in a few minutes, and to message support with the order's number if it is still not confirmed;
  for a coin of which less than the sum came, that it is not known now whether the whole has: one who sent it is not to
  send it again, and the way back to the address stays while the time lasts;
- «🔄 صفحه تازه‌ای برای این سفارش باز شد» — the old «💳 پرداخت» of a payment whose page opens once ([Vandar](#vandar),
  [PayStar](#paystar)), replaced by a new one: they pay from the new message; paid on the old page, it is settled once
  the gateway confirms it, and the gateway gives the money back if it does not.

A customer with a Telegram account gets «بازگشت به ربات» under it, and is told the result comes in the bot (or, had they
bought on the website, to go back there). A customer of the website alone is never told of the bot: the page says to
look at their account on the shop's site.

**A gateway that did not answer to the end.** When the shop's last ask gets no answer it can read — the gateway out of
reach, its key expired or refused, a state the shop does not know —, the payment is closed all the same and the customer
may pay again, but nobody says it was not paid. Its note reads «مهلت پرداخت در درگاه تمام شد و درگاه جواب نداد؛ معلوم
نیست پرداخت انجام شده است یا نه. اگر انجام شده است، پشتیبانی آن را در پنل درگاه بررسی و ثبت می‌کند», and the report
group's «خطاها» hears of it («⚠️ درگاه نتیجه پرداخت آنلاین را نگفت») with what went wrong — the first five of a method a
day; the rest have the note alone. For Telegram Stars the report is headed «⚠️ تلگرام نتیجه پرداخت با ستاره را نگفت»,
for a payment straight to your wallet «⚠️ نتیجه پرداخت آنلاین از شبکه گرفته نشد». Look it up in the gateway's panel: if
it was paid, «استعلام از درگاه» settles it once the gateway answers. A PayPing token without the read permission brings
this for every page left unpaid ([PayPing](#payping)).

### A payment held for you

A payment the shop cannot take at its gateway's word is **held for support**: one its gateway confirmed for another
order or amount (an underpayment AtlasPay accepted, among them), one paid another amount than asked that the gateway
would not verify — or whose verify answered a code that does not say —, one on which the gateway kept money unsettled
for 48 hours (by default: [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule)), one the gateway closed or
gave back after it said it was paid or money had come in on it (above), one whose gateway's signed notices named payments
of its own the shop could not follow up — more than it follows, or still unanswered by the end of the time it asks
([NOWPayments](#nowpayments), [Crypto Pay](#crypto-pay)) —, one whose customer's returns, or support, named transactions
the gateway gave no answer about while the shop asked with them (above; [BitPay.ir](#bitpayir) after a key change, say),
one a transfer was found for in your own wallet that does not fit it ([below](#what-is-held-for-you)), or that was sent
late and is worth less by then ([below](#money-that-comes-late)), one opened under a [Zarinpal](#zarinpal) or
[Zibal](#zibal) merchant code or
BitPay.ir key — or a PayStar, OxaPay, Crypto Pay, CoinPayments or Stars credential (above) — changed since that the shop
could not ask about while asking it — whatever became of it meanwhile: waiting, failed, or cancelled as its order was
paid on a new page —, once its late hours passed (a failed or cancelled one only within a day of that; never one its
gateway had said was not paid under the code or key it was opened with — closed «مهلت پرداخت در درگاه تمام شد», or
cancelled already (its order paid on another page) when it said so —, nor one closed as opened in test mode), and one
still waiting on a gateway no longer installed, once it is asked about ([below](#a-method-no-longer-installed)). The
payments screen's note says which, and whether the gateway confirmed it:

- «درگاه این پرداخت را با سفارش یا مبلغ دیگری تایید کرد؛ پشتیبانی باید آن را در درگاه بررسی کند» — the gateway confirmed
  it: the money is at the gateway, for another order or amount;
- «درگاه این پرداخت را تایید نکرد و پولش را به مشتری برمی‌گرداند؛ پشتیبانی نباید آن را دستی تایید کند» — never verified,
  and the gateway gives the money back to the payer (Vandar paid another amount than asked, NextPay's or PayPing's
  another amount, one Zarinpal, Zibal, Vandar or PayPing had said was paid and then gave back — for Vandar, called failed
  or expired too —, PayStar's not confirmed in time or for another sum, one OxaPay is giving back, a CoinPayments invoice
  closed with money on it): nothing of it is yours to deliver;
- «درگاه این پرداخت را بست، با اینکه پیش‌تر گفته بود پولی برای آن رسیده است؛ پشتیبانی باید آن را در درگاه بررسی کند» — the
  gateway had said that it was paid or that money had come in on it, and then called it unpaid (failed, cancelled,
  expired or unknown to it): its panel shows where the money is;
- «درگاه این پرداخت را تایید نکرد یا روشن نگفت که تایید کرده است؛ پشتیبانی تا پولش را در پنل درگاه نبیند نباید آن را
  دستی تایید کند» — the shop never verified it, or the gateway would not say whether it had (Zarinpal, AqayePardakht and
  Zibal paid another amount, NextPay's «done before» and «repeated», a Zarinpal, Zibal or BitPay.ir payment opened under a
  merchant code or key changed since, as above): its panel shows what came of the money.

**Where you look.** These notes speak of the gateway's panel. For Telegram Stars the note and the report name the bot's
Star transactions in Telegram instead («تراکنش‌های ستاره ربات در تلگرام»), and for a payment straight to your wallet its
network and your wallet: there is no panel to look in.

Whatever its note:

- The shop asks its gateway about it no more; the log says what the gateway said.
- The report group's «خطاها» hears of it once: the customer, the order, the method, the gateway's id for it and why
  ([Report group](Telegram-Group.md#the-topics)) — for one opened under a merchant code or key changed since, whether
  still waiting or not, that the shop never asks the gateway about it with that code or key and the customer may have
  paid with it: look it up in the gateway's panel under the old one.
- While it still waits — pending, or failed with its page —, its order never expires by itself and is paid no other
  way: its page is no longer offered, and paying the order again — by any method — pays nothing, so the customer never
  pays twice. Where the order has another page still open that opens only once ([Vandar](#vandar), [PayStar](#paystar)),
  its «💳 پرداخت» leads nobody on either: it says that support has the payment, until you cancel it.
- The customer who asks about it or pays its order again is sent to support. The bot says «پرداخت شما برای بررسی به
  پشتیبانی رسید؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.» (a text you may reword) with «💬 پیام به
  پشتیبانی». The website and the page a gateway sends them back to say the same, naming the order («پرداخت سفارش #… برای
  بررسی به پشتیبانی رسیده است؛ …»); the website also shows it as the payment's note. One its gateway never verified and
  gives the money back (the second note above) is told so in place of «دوباره پرداخت نکنید» — «درگاه این پرداخت را تایید
  نکرد و مبلغ آن را به حساب شما برمی‌گرداند؛ …», in the bot a text of its own you may reword («پرداخت آنلاین برگشتی»),
  on the website and the page a gateway sends them back to under «↩️ مبلغ پرداخت به حساب شما برمی‌گردد». On a gateway
  asked in another currency (NOWPayments, OxaPay, CoinPayments) the words are «… مبلغ آن را برمی‌گرداند. اگر در صفحه درگاه
  ایمیل داده‌اید، ایمیلتان را ببینید؛ شاید باید پول را از آنجا پس بگیرید. …» («پرداخت آنلاین برگشتی با ایمیل» in the bot,
  «↩️ مبلغ پرداخت برمی‌گردد» on the page).
- **The customer is told by a message too**, once, when the shop holds the payment by itself — a scheduled ask, a
  gateway's call, support's «استعلام از درگاه» — and not in an answer the customer is reading. Where money came: «🎧
  پرداخت شما برای سفارش #… برای بررسی به پشتیبانی رسید؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.» (a
  bot text, «پرداخت آنلاین به بررسی پشتیبانی رسید»). Where nobody knows that it did — the gateway gave no answer, or a
  payment still waiting was opened under an old code or key —: «🎧 فروشگاه نتوانست پرداخت سفارش #… را خودش تایید کند و
  بررسی آن به پشتیبانی رسید. …» («پرداخت آنلاین تایید نشد و به پشتیبانی رسید»). Where the gateway gives the money back:
  «↩️ درگاه پرداخت سفارش #… را تایید نکرد و مبلغ آن را به حساب شما برمی‌گرداند؛ …» («پول پرداخت آنلاین
  برمی‌گردد»), or, on a gateway asked in another currency, the words above about the email («پول پرداخت آنلاین با ایمیل
  برمی‌گردد»). Each has the way to support's chat, and is kept on the website as a notice.
- The payments screen marks it and says why
  ([Orders and payments](Orders-And-Payments.md#a-payment-held-for-support)): check it at the gateway and settle it with
  the customer yourself — only «لغو پرداخت» is offered for it, which first asks you to give the customer what is theirs,
  should the money be with you. Cancelled, it holds nothing more: the customer's check answers as for any closed page.

**Held after its order closed.** A gateway's answer may hold a payment whose order had closed already — dropped unpaid
in time, or paid another way — and was cancelled with it: an underpayment AtlasPay accepts late, say. Nothing else would
tell anyone the money arrived, so:

- it is listed with the held payments — the tab «نگه داشته شده», the dashboard's count — until you decide it, and the
  report group's note says its order had closed;
- the customer gets the message above that fits, where money came, and where a transaction was named on the payment;
  otherwise they are told nothing unprompted (below);
- check it at the gateway and give the customer what is theirs by hand — their wallet, or an order you make for them —,
  then press «لغو پرداخت»: on such a payment it cancels and moves nothing and tells nobody — your name and note go on
  it («پرداخت #… تسویه‌شده ثبت شود؟», «ثبت تسویه», «تسویه‌شده ثبت شد») and it leaves the held list.

One the gateway gives the money back on (the second note above) is listed the same way, but the customer is told
nothing, unless a transaction was named on it — no money of theirs reached the shop —, and the report group's line says
the gateway is giving the money back: check it in the gateway's panel, then press «لغو پرداخت».

So is one opened under a merchant code or key changed since, cancelled with its order (paid on a new page, say) and held
as the shop's asks of it end: it may have been paid without anyone knowing, but its customer is told nothing unprompted
— most never paid that page. The report group's line says its order had closed, that the shop never asks the gateway
about it with that code or key and the customer may have paid with it: look it up in the gateway's panel under the old
one, give the customer what is theirs by hand should it have been paid, then press «لغو پرداخت».

**News of money after you cancelled it.** You may press «لغو پرداخت» on a payment, and money be heard of on it
afterwards. What the shop does depends on whether you had decided on it as a held payment already:

- **it was not held when you cancelled it**: an answer that would have held it holds it now. It comes back to «نگه داشته
  شده» and to the dashboard's count, for you to decide on what is new;
- **it was held, and you cancelled it**: your word stands. With Crypto Pay, NOWPayments and Telegram Stars the payment
  stays cancelled, its customer is told nothing, and what is new about its money is told to «خطاها» once («⚠️ خبر تازه از
  پول پرداختی که پشتیبانی لغو کرده بود»): look it up and give the customer what is theirs by hand, if you had not. Any
  other gateway is not asked about it again;
- **it was held, you cancelled it, and it was made straight to your wallet**: when a transfer of its own comes for it, it
  is held again, and its card says so: «پس از آنکه پشتیبانی این پرداخت را لغو کرد، واریز تازه‌ای برای آن رسیده و دوباره
  نگه داشته شده است؛ …».

Press «لغو پرداخت» once more on one that came back when you have settled it: until then the customer who asks is told
that support has it, and after that no more.

## CubePay

«افزودن روش پرداخت» › «CubePay»: an [online gateway](#every-online-gateway).
[CubePay](https://github.com/cubepy/cubepay-doc) confirms payments by itself — a card-to-card transfer from your bank's
text message (its app forwards them from your phone), a crypto one (USDT, TRX, TON) from the chain.

Setting it up:

1. In the bot ‎@cubepy_bot, open a merchant account and wait for it to be approved; there, add your cards («💳 مدیریت
   کارت‌ها»), connect your bank's text messages (CubePay's Android app or iPhone shortcut), and choose what it takes —
   card, crypto or both («🏪 فروشگاه من › 💳 روش‌های پرداخت»).
2. Copy your API token from «🔗 پنل من».
3. Here: «افزودن روش پرداخت» › «CubePay», a label («پرداخت آنلاین»), the token, and the bounds — set «کمترین مبلغ» to
   what CubePay takes at least (crypto has a minimum of its own).
4. The shop's address («آدرس سایت», `APP_URL` — [Panel settings](Panel-Settings.md#the-app)) must begin with
   `https://`: CubePay tells the shop about each payment there. Without it, every CubePay checkout is refused and the
   log says why.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «توکن API» | Your merchant token from ‎@cubepy_bot |
| «کارمزد درصدی بر عهده مشتری» | Optional: a percent of the amount added to every payment for the customer to pay — CubePay's percent fee passed on (below); up to two decimals, `3.1`; blank or 0, none |
| «کارمزد ثابت بر عهده مشتری (تومان)» | Optional: Toman added to every payment the same way, on top of the percent — CubePay's fixed card-to-card fee passed on; 0, none |
| «فعال» | Whether the checkout offers it |

**Passing CubePay's fee on.** CubePay takes its fee from your fee wallet there: a card-to-card payment's fee is a fixed
sum, a percent payment's (crypto's) a share of the whole sum. To have customers pay it, set the fee here. Every payment
then asks CubePay for the amount and the fee — the percent rounded up to a whole Toman, then the fixed sum —, and the
customer pays that; the order is still paid, delivered and credited at its own price.

- Pass a card payment's fixed fee on with «کارمزد ثابت بر عهده مشتری».
- A percent fee is taken of the whole sum, the fee included, so to pass one on in full set a little more: 3.1 for 3%
  (`P ÷ (100 − P) × 100`).
- The bot's page and the website say how much of the sum is the fee («(شامل ۲٬۰۰۰ تومان کارمزد درگاه)»), and the
  methods list shows it on the method («کارمزد مشتری: ۳٪ + ۵۰۰ تومان»). Say it in the label too («پرداخت آنلاین
  (+۳٪)»): the checkout's buttons show only labels.
- Set it here or in CubePay's own «سهم مشتری از کارمزد», never both: CubePay adds its share on top of what the shop
  asks.

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- The customer gets CubePay's page — a card's, a crypto one's, or a choice of the two, as your settings at CubePay say —
  for CubePay's time, half an hour to an hour. It asks the order's amount and the fee you pass on (above); a card
  payment a few Toman more, CubePay's way of telling transfers apart. With «🤖 نمایش کارت در ربات» on at CubePay, the
  bot and the website also show the card, its holder and the exact sum, so the customer can pay without leaving
  Telegram (a card payment only: with card and crypto both on, CubePay picks no card until the customer chooses).
- CubePay calls the shop the moment it sees the money, and may still take a payment shortly after its page closed — a
  late receipt you approve at CubePay —: settled all the same, or into the wallet once its order closed.
- CubePay takes its fee from your fee wallet there; when that runs short, when the token is wrong or the account not
  yet approved, CubePay opens no payment and the checkout is refused, the log saying what CubePay said.
- A payment CubePay confirms for another order or amount than it was asked is [held for you](#a-payment-held-for-you):
  check it at CubePay. A crypto payment's amount is not compared — CubePay's documents do not say in what it is given —,
  its order is.
- A crypto payment in a state the shop does not know (a coin paid in part, say) is asked about again, the log naming the
  state, and closed in the end as [one the gateway did not answer about](#every-online-gateway).

## Zarinpal

«افزودن روش پرداخت» › «زرین‌پال»: an [online gateway](#every-online-gateway) for Iran's bank cards. The customer pays
with any card on Zarinpal's page and comes back to the shop.

Setting it up:

1. Open a gateway in your Zarinpal panel and register the shop's domain for it — the domain of the shop's address
   («آدرس سایت», `APP_URL`, [Panel settings](Panel-Settings.md#the-app)): Zarinpal sends the customer back there and
   refuses any other. If you held the gateway to server IPs at Zarinpal, the shop's host must be one of them.
2. Copy its merchant code («مرچنت کد», 36 characters).
3. Here: «افزودن روش پرداخت» › «زرین‌پال», a label, the code, and the bounds — Zarinpal takes 100 to 100,000,000 Toman
   a payment.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «مرچنت کد» | Your gateway's code from the Zarinpal panel. A payment is asked only with the code it was opened with: after you change the code, those opened with the old one are not asked, and once their late hours pass they are [held for you](#a-payment-held-for-you) as never confirmed — put the old code back first to settle them |
| «حالت آزمایشی (sandbox)» | Zarinpal's test service: any code in its shape is taken and no money moves — but a payment there still delivers its order. Only for trying it out; the list says «حالت آزمایشی: پولی جابه‌جا نمی‌شود» while it is on. A payment opened live is still asked about live while you try the sandbox out; one opened in the sandbox is closed without asking once the switch is off, its note «در حالت آزمایشی باز شده بود» — an old sandbox link "paid" then would deliver for nothing. A page opened in the other mode is not shown again: a new one opens |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- The customer gets Zarinpal's page and pays there; the shop asks Zarinpal to confirm the payment with the bank by
  itself, so the money is never handed back for want of the shop's answer. The shop keeps a page for 15 minutes
  (Zarinpal says nothing of its own limit).
- Zarinpal sends the customer's browser back to the shop, paid or not: the shop asks Zarinpal (inquiry, then verify
  for the amount asked) and shows the browser [what came of it](#every-online-gateway). A customer who closes the page
  before coming back loses nothing: the scheduler asks Zarinpal too.
- Zarinpal's fee is yours by default. When you set Zarinpal to have the buyer pay it («کارمزد بر عهده خریدار» in its
  panel), the customer is shown the sum with it and the fee apart.
- A payment the bank refused, or the customer cancelled, fails at once — but one Zarinpal had said was paid, and then
  calls failed, unknown or given back, is held for you, and so is one paid another amount than asked, which Zarinpal will
  not verify ([held for you](#a-payment-held-for-you)), its note saying the gateway did not confirm it.
  A code Zarinpal does not take — a wrong code, a domain not
  registered, a gateway not active yet — refuses the checkout, the log saying what Zarinpal said.

## AtlasPay

«افزودن روش پرداخت» › «اطلس‌پی»: an [online gateway](#every-online-gateway) of card-to-card payments AtlasPay confirms
by itself from your bank's text message, paid in AtlasPay's mini app inside Telegram. AtlasPay settles the money to you
in TRX.

Setting it up:

1. Open a merchant account at AtlasPay and take its API key (from AtlasPay's bot).
2. Here: «افزودن روش پرداخت» › «اطلس‌پی», a label, the key, and the bounds.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «کلید API» | Your merchant key from AtlasPay |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens AtlasPay's mini app in Telegram — the card to pay to, and a receipt sent there should the bank's text
  not come —, for AtlasPay's 20 minutes. The order is opened at AtlasPay for the customer's own Telegram account when
  they have one; a customer of the website needs Telegram to pay too.
- AtlasPay asks a sum of its own: the order's amount, any markup of AtlasPay's, and a last digit that tells transfers
  apart; the bot and the website show it, and how much of it AtlasPay added. A sum below the order's is never taken:
  the checkout is refused.
- When AtlasPay shows you the card («نمایش مستقیم اطلاعات پرداخت», which AtlasPay's support switches on for a shop that
  asks), the bot and the website also show the card, its holder and the exact sum — and «💳 پرداخت» stays, since a
  receipt goes through the mini app. The card is kept encrypted and shown only while the page takes money.
- AtlasPay calls the shop the moment it confirms or rejects an order — when the shop's address («آدرس سایت»,
  `APP_URL`) begins with `https://`; a shop on http waits for the scheduler's asking, a few minutes at most by default.
- A receipt in review at AtlasPay, or the rest of an underpayment the customer said they would pay, is
  [money in, not settled yet](#every-online-gateway): waited for, up to 48 hours (by default) after the page closed. A
  rejected or expired order fails its payment, and the customer starts again — but one AtlasPay had said money came in on is
  [held for you](#a-payment-held-for-you) at once.
- **An underpayment AtlasPay accepted is held for you.** A customer who paid less than asked may have AtlasPay take the
  smaller sum: AtlasPay then confirms the order for less, and the shop delivers nothing by itself — the payment is
  [held](#a-payment-held-for-you), and the log says how much came of how much. The money is yours at AtlasPay; settle
  the rest with the customer.
- A key AtlasPay does not take, or AtlasPay not taking payments just now, refuses the checkout, the log saying what
  AtlasPay said.

## AbanGateway

«افزودن روش پرداخت» › «آبان گیت وی»: an [online gateway](#every-online-gateway) of card-to-card payments to your own
cards, which AbanGateway confirms by itself from your bank's text message (its app on your phone forwards them). The
money goes straight to your card.

Setting it up:

1. Open an account at abangateway.ir, register your cards there, and top up its fee wallet — AbanGateway takes each
   payment's fee from it when the payment is opened.
2. Make an API key in its panel (Settings › API keys) and copy it whole when it is shown: `ag_live_…`, or `ag_test_…`
   for its test mode.
3. Here: «افزودن روش پرداخت» › «آبان گیت وی», a label, the key, and the bounds.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «کلید API» | Your key from AbanGateway's panel. A test key (`ag_test_…`) moves no money — but an invoice paid by AbanGateway's simulation still delivers its order; the list says «حالت آزمایشی: پولی جابه‌جا نمی‌شود» while it is set. A payment opened with a test key is closed without asking once the key is live, its note «در حالت آزمایشی باز شده بود»; a page opened with the other kind of key (test or live) is not shown again after the key is switched: a new one opens |
| «نمایش کارت در ربات و سایت» | On (the default): the card, its holder and the exact sum come under the page with copy buttons, so the customer can pay without opening AbanGateway's page |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- The customer gets AbanGateway's page — your card, the exact sum and a countdown — for 30 minutes, and with the card
  on, the card and the sum in the bot and on the site too. The sum is a few Rial more than the order's (AbanGateway
  tells transfers apart by it, since the bank's text does not say whose card paid): the customer must transfer exactly
  that sum.
- AbanGateway calls the shop the moment the money comes and sends the customer's browser back to it — when the shop's
  address («آدرس سایت», `APP_URL`) begins with `https://` and the internet reaches it —, and the browser is shown
  [what came of it](#every-online-gateway); a shop on http waits for the scheduler's asking, a few minutes at most by default.
- A paid invoice is claimed once (AbanGateway's verify), so no order is ever delivered twice; one AbanGateway says was
  paid for another order or amount than asked is [held for you](#a-payment-held-for-you), and never claimed.
- A sum above a card's daily ceiling (about 15 million Toman) is split by AbanGateway into parts on its page, each
  transferred apart; the bot and the site show the card for sums up to 10 million Toman — the shop's own limit —, only
  the page above it. A split invoice paid in part is [money in, not settled yet](#every-online-gateway). AbanGateway
  gives it more time, and the shop's page then stays open until that later end (48 hours ahead at the most), so a
  customer who comes back is led to the same page to pay the rest. Not finished by then, it is waited for up to 48 hours
  (by default) after that end.
- An invoice that expired or was cancelled fails its payment, and the customer starts again — but one paid in part, or
  that AbanGateway had said was paid, is [held for you](#a-payment-held-for-you) at once.
- An empty fee wallet, a key AbanGateway does not take, no card registered there, or no distinct sum free on your cards
  just now (add another card) refuses the checkout, the log saying what AbanGateway said.

## AqayePardakht

«افزودن روش پرداخت» › «آقای پرداخت»: an [online gateway](#every-online-gateway) for Iran's bank cards, through Shaparak.
The customer pays with any card on the bank's page, comes back to the shop, and the order is delivered with no receipt
and nobody to approve it.

Setting it up:

1. In your AqayePardakht panel, open a gateway and register the shop's domain for it: the domain of the shop's address
   («آدرس سایت», `APP_URL`, [Panel settings](Panel-Settings.md#the-app)). The customer comes back to that address after
   paying, and Shaparak opens the bank's page only for a visitor who comes from that domain.
2. Copy its pin («کد پین درگاه»).
3. Here: «افزودن روش پرداخت» › «آقای پرداخت», a label, the pin, and the bounds — AqayePardakht takes 1,000 to 400,000,000
   Toman a payment.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «کد پین درگاه» | Your gateway's pin from the AqayePardakht panel; `sandbox` for its test service, where no money moves — but a payment there still delivers its order. The list says «حالت آزمایشی: پولی جابه‌جا نمی‌شود» while it is set. Switching between a live pin and `sandbox`: a payment opened on `sandbox` is closed without asking once the pin is live, its note «در حالت آزمایشی باز شده بود»; one opened live is not verified while the `sandbox` pin is set — the scheduler closes it as failed after its late hours; switched back, the customer's «🔄 بررسی پرداخت» or support's «استعلام از درگاه» settles one that was really paid —; and a page opened under the other is not shown again: a new one opens |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens a short page on the shop's own address — the order and its sum, and «ورود به درگاه پرداخت» —, and
  that button opens the bank's page. The short page is needed because Shaparak opens the bank's page only for a visitor
  who comes from the domain registered for the gateway (the shop's), and a button in Telegram or a page of the shop's
  website does not come from there. The shop keeps a page for 20 minutes (AqayePardakht says nothing
  of its own limit); tapping the method again before that shows the same page.
- The bank sends the customer's browser back to the shop; that visit — whatever its address says — only makes the shop
  ask AqayePardakht to verify the payment for the amount it was created for, and the browser is shown the page of what
  came of it ([above](#every-online-gateway)). A customer who closes the bank's page before coming back loses nothing:
  the scheduler asks too, and so can «🔄 بررسی پرداخت».
- Not paid yet is waited for while the page takes money — the customer may still be at the bank —, and closes its
  payment once the page closed; a payment paid another amount than asked, which AqayePardakht will not verify, is
  [held for you](#a-payment-held-for-you), its note saying the gateway did not confirm it.
- A pin AqayePardakht does not take, a gateway not approved yet or switched off there, or a shop address on another
  domain than the one registered for the gateway refuses the checkout, the log saying what AqayePardakht said.

## Variza

«افزودن روش پرداخت» › «واریزا»: an [online gateway](#every-online-gateway) of card-to-card payments Variza confirms by
itself. The customer transfers the exact sum Variza's page shows to one of your cards — or to Variza's —, Variza reads
the bank's text message on your phone, and the order is delivered with no receipt and nobody to approve it.

Setting it up:

1. In Variza's panel, register your cards and set up its Android app or iPhone shortcut on the phone that gets the
   bank's texts: that is how it sees a transfer.
2. In its profile, set `callback_url` to the shop's address for Variza —
   `https://<the shop's address>/payments/webhooks/variza`, the same for every Variza method. The method's form shows it
   in its notes, ready to copy, when you add the method and when you edit it. Copy the API key and the webhook secret
   from the same profile.
3. Here: «افزودن روش پرداخت» › «واریزا», a label, the API key, the webhook secret, the destination card, and the
   bounds — Variza takes 1,000 Toman a payment at least.

The shop's address («آدرس سایت», `APP_URL`, [Panel settings](Panel-Settings.md#the-app)) must start with `https://`:
Variza sends the customer back there.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «کلید API» | Your API key from Variza's profile |
| «کلید امضای وب‌هوک (webhook_secret)» | The secret Variza signs each webhook with, from its profile: the shop believes only a webhook signed with it |
| «کارت مقصد» | Where a payment goes — type one of: «تصادفی» (or `random`): of your active cards, the one with the fewest payments today (Variza's «کارت تصادفی» subscription, and two cards at least); «واریزا» (or `variza`): Variza's own cards, settled to your wallet there and on in Tether (its «کارت‌های واریزا» subscription; 2,000,000 Toman a link at most); or the last four digits of one of your cards there (Persian digits are fine). The list says which («کارت مقصد: تصادفی», «کارت مقصد: •••• 6037») |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens Variza's page, which shows the card and the exact sum — a few Toman above the order's, to tell
  transfers apart; the order is paid at its own price ([above](#every-online-gateway)). The page takes money for 30
  minutes.
- Variza answers no question about a payment: its one word is the webhook it sends once the bank's text matched the
  sum. The shop believes it only when it is signed with the webhook secret of one of its Variza methods, keeps what it
  said on the payment, and delivers the order — once, however many times Variza sends it. A webhook no method signs is
  refused and changes nothing, the log saying so: a secret mistyped here shows up there.
- The customer's browser comes back to the shop afterwards; that visit, «🔄 بررسی پرداخت» and the scheduler read what
  Variza's webhook said — paid, or nothing yet. Nothing heard is waited for while the page takes money, and closes the
  payment after; a webhook that comes later still settles it (or, its order closed by then, credits the customer's
  wallet).
- A webhook naming another sum than the payment's is [held for you](#a-payment-held-for-you).
- Two methods on one Variza account — two destination cards, say — share its secret: the payment is the one of them
  that has the link.
- Variza tries a webhook the shop does not take five times, over a few minutes. Should the shop be out of reach for all
  of them, the payment closes unpaid though the money came: Variza's panel shows the transfer, and you settle it with
  the customer yourself.
- A key Variza does not take, a card not registered or not active there, no `callback_url` in its profile, or a
  subscription's limit refuses the checkout, the log saying what Variza said.

## Bluepal

«افزودن روش پرداخت» › «بلو پال»: an [online gateway](#every-online-gateway) for Iran's bank cards. The customer goes from
Bluepal's page to the bank's, pays there with any card, and is sent back to the shop; the order is delivered with no
receipt and nobody to approve it.

Setting it up:

1. Open an account at bluepal.ir and a gateway in its dashboard. The merchant must be active there — its account
   verified — before Bluepal opens a payment.
2. Copy the gateway's merchant id («مرچنت آیدی», `merchant_id`) and its API key (`sk_live_…`) from the dashboard.
3. Here: «افزودن روش پرداخت» › «بلو پال», a label, the merchant id, the key, and the bounds — the least and most amount
   you set for the gateway in Bluepal's dashboard (its least is 1,000 Toman by default).

Nothing is copied the other way: the shop gives Bluepal each payment's return address itself, and asks Bluepal what came
of each payment, so the dashboard's callback and webhook addresses need nothing of the shop's. Two of its settings do
concern the shop:

- **«دامنه‌های مجاز»** (allowed domains): when filled, the domain of the shop's address («آدرس سایت», `APP_URL`,
  [Panel settings](Panel-Settings.md#the-app)) must be one of them.
- **The IP whitelist**: when on, the outgoing IP of the shop's server must be on it — ask your host's support for it.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «مرچنت آیدی (merchant_id)» | The gateway's id in Bluepal's dashboard: Latin letters, digits, `-` and `_` |
| «کلید API» | The gateway's key in Bluepal's dashboard (`sk_live_…`). To try it out, give the key of the gateway's sandbox — a switch on the gateway in Bluepal's dashboard, with a key of its own: no money moves, but a payment there still delivers its order. The shop cannot tell a sandbox key from a live one, so the list says nothing of it: put the live key back when you are done |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens Bluepal's page, which leads on to the bank's; it asks the order's own sum. Bluepal's page counts
  down 10 minutes; the shop keeps it 15, since a customer who paid in its last seconds may still be on the bank's page,
  or on the way back.
- The customer's browser comes back to the shop, paid or not. Whatever its address says, that visit only makes the
  shop ask Bluepal (verify, by the payment's track id — its reference on the payments screen), and the browser is
  shown [what came of it](#every-online-gateway). A customer who closes the page before coming back loses nothing: the
  scheduler asks Bluepal too, and so can «🔄 بررسی پرداخت».
- Paid — now, or verified before — for the amount asked, the order is delivered, once; a payment Bluepal verifies for
  another amount, or without saying for how much, is [held for you](#a-payment-held-for-you).
- A failed payment took nothing from the customer: they may try again while its page is open, and once it closed, the
  payment closes.
- A missing merchant id, a merchant not active at Bluepal, a wrong or revoked key, or the shop's domain or server not
  on the gateway's lists refuses the checkout; the log gives Bluepal's result and what it means.

Bluepal is young and writes little down — its developer page says nothing of what its return address carries, nor of
everything verify answers. The shop reads only what it documents, its results written as numbers or as text alike, and
believes nothing but verify's word.

## Rialit

«افزودن روش پرداخت» › «ریالیت»: an [online gateway](#every-online-gateway). The customer pays on Rialit's page, Rialit
confirms it by itself, and the order is delivered with no receipt and nobody to approve it. Rialit may add its fee for
the customer to pay, as you set in its dashboard.

Setting it up:

1. Open a merchant account at rialit.io and make an API key in its dashboard.
2. Nothing to paste for its webhook: when you save the method, the shop registers its own address with Rialit where
   the account has none (below). Putting the address — `https://<the shop's address>/payments/webhooks/rialit`, the
   same for every Rialit method, shown in the method's notes — in the dashboard's **Webhook** tab by hand still works.
   The tab's test delivery is answered and changes nothing.
3. If you set allowed IPs in the dashboard, add the outgoing IP of the shop's server to them (ask your host's support
   for it): Rialit opens no payment from any other.
4. Decide in the dashboard whether the customer pays Rialit's fee (below).
5. Here: «افزودن روش پرداخت» › «ریالیت», a label, the key, and the bounds — Rialit takes 50,000 to 10,000,000 Toman a
   payment: set «کمترین مبلغ» to 50,000 and «بیشترین مبلغ» to 10,000,000, so no checkout outside them offers it.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «کلید API» | Your API key from Rialit's dashboard |
| «فعال» | Whether the checkout offers it |

**Its webhook address.** Rialit keeps **one** webhook address for the whole merchant account, and another site of yours
may be using the same account — so the shop reads it before it changes anything, and never overwrites another site's
by itself. Each time the method is saved (added, or its form saved again — not its on/off switch), the shop asks Rialit
where its webhooks go:

- **nowhere** — the shop registers its own address. Rialit tells the account's owner of the change on Telegram and by
  email, as it does of every security change;
- **the shop's address already** — nothing changes;
- **another address** — nothing is overwritten: you are told, and may replace it yourself (below), when the account is
  this shop's alone — the other site then gets no more of Rialit's webhooks;
- **not known** — Rialit could not be read: the key refused, the shop's server not among the allowed IPs, the account
  not active or blocked, more than 20 security changes in the last hour (Rialit's limit, the dashboard's own changes
  counted), or Rialit out of reach; or registering failed — the shop's address not on `https://`, or refused by Rialit.

The method is saved whatever came of it; a notice says what did, and why when it did not. The method's dialog in the
panels keeps a **«وب‌هوک ریالیت»** block with where the webhooks go now («آدرس فروشگاه ثبت است», «ثبت نشده», «به آدرس
دیگری می‌رود» with that address, or «معلوم نیست» with why) and the way on: «ثبت آدرس فروشگاه» while there is none,
«جایگزین کردن با آدرس فروشگاه» (asked first, and only the address you were asked about: if another took its place
meanwhile, nothing changes and you see the new one) for another site's, «امتحان دوباره» when it is not known — and, until the
address is the shop's, the shop's address to copy into Rialit's Webhook tab by hand. A save that finds another site's
address opens the dialog on that block. In the bot's management the method's screen has the same line, «🔗 وب‌هوک
ریالیت» ([Managing the shop from the bot](Bot-Management.md#the-shop)).

**Its fee on the customer.** Rialit's dashboard may pass its fee on to the payer: a percent Rialit adds on top and
rounds — 113,650 Toman for a 100,000-Toman order at 12%. Rialit says the sum when the payment is made; the bot's page and
the website show it with the fee apart («(شامل ۱۳٬۶۵۰ تومان کارمزد درگاه)»), and the customer pays that on Rialit's
page. The order is paid, delivered and credited at its own price (a top-up credits its own amount); the fee is Rialit's.
Say it in the label too («ریالیت (+۱۲٪)»): the checkout's buttons show only labels. With no fee passed on, the page asks
the order's own sum.

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens Rialit's page, open 30 minutes. The payment is made at Rialit under the shop's own id for it —
  opened again, it is the same payment there — and for the customer's Telegram account: Rialit knows its payers by
  Telegram, so a customer with no Telegram account (one signed in to the website by SMS) is not offered Rialit: they
  pick another method, and nothing is ordered with it.
- Rialit sends no one back: the customer returns to the bot or the website themselves, and «🔄 بررسی پرداخت» asks.
- **Rialit's webhook is never believed.** Nothing signs it, so anyone could send one: it only makes the shop ask Rialit
  about the payment it names — an unpaid payment of one of the shop's Rialit methods, six times a minute at most;
  anything else it names asks nothing. A body that is not Rialit's is refused and logged. Without the webhook nothing
  is lost, only slower: the shop asks Rialit by itself every few minutes while the page is open, and support's
  «استعلام از درگاه» asks too.
- Paid — for the payment's own order and sum, which Rialit's answer must name —, the order is delivered, once; an
  answer naming another order or sum is [held for you](#a-payment-held-for-you). Not paid yet waits while the page
  takes money and closes the payment after; expired or cancelled closes it.
- Rialit may approve a payment late, after its page expired: it is settled all the same — while the shop still asks,
  two hours after the page closed by default, or whenever the webhook comes —, or goes to the customer's wallet once
  its order closed.
- A wrong or revoked key, the shop's server not among the allowed IPs («IP not allowed»), a merchant account not
  active, an amount outside 50,000 to 10,000,000 Toman, or too many requests refuses the checkout; the log says what
  Rialit said and what it means.

**How it was built.** Rialit's API documentation is open only to its merchants, behind a sign-in to its dashboard; the
shop's Rialit follows Rialit's own OpenAPI description there — its `send` and `status` calls, its payer's fee, its
webhook's headers and body. Rialit asks merchants to take webhooks only from the IP addresses its Webhook tab lists; the
shop asks Rialit about every webhook instead, so one from anywhere else changes nothing (and a shop behind a proxy would
not see Rialit's address anyway). Before switching the method on, pay a small order with it, and send the Webhook tab's
test delivery once (the log says when a webhook is refused as not Rialit's).

## Rikhtam's crypto payments

«افزودن روش پرداخت» › «ریختم (ارز دیجیتال)»: an [online gateway](#every-online-gateway) of crypto payments. The customer
pays on Rikhtam's page in a coin — TON's Gram (GRAM), Tether on TON, Tether on TRON (TRC20) or TRON's TRX — straight to
your own wallet; once Rikhtam sees it on its chain, the order is delivered with no receipt and nobody to approve it.
Rikhtam's other side, card to card, confirms card payments in «تایید خودکار واریز» ([above](#through-rikhtam)).

Setting it up:

1. Open an account at rikhtam.com. In its panel, «درگاه‌ها», make a gateway with a name and the shop's domain — the
   domain of the shop's address («آدرس سایت», `APP_URL`); a subdomain of it is fine — and copy its «کلید امنیتی». One
   gateway serves both of Rikhtam's sides, with the same key.
2. In the same panel, «درگاه‌ها» › «پرداخت با ارز دیجیتال», set the wallet the coins go to: a personal TON or TRON
   wallet of yours, never an exchange's deposit address. Rikhtam takes 24 hours to change it, and refuses a testnet one.
3. Here: «افزودن روش پرداخت» › «ریختم (ارز دیجیتال)», a label, the key, the coin, and the bounds.
4. For Rikhtam to tell the shop of a paid invoice the moment it is paid, connect it in «تایید خودکار واریز» with the
   same key ([above](#through-rikhtam)): the shop then registers its address with Rikhtam. Connecting switches the
   automatic approval of card payments on; switch it off afterwards if you only take crypto through Rikhtam — its word
   on crypto still comes. Without it, the shop asks Rikhtam every few minutes while the page is open, and whenever the
   customer comes back or taps «🔄 بررسی پرداخت».

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «کلید امنیتی درگاه» | The gateway's «کلید امنیتی» from Rikhtam's panel, «درگاه‌ها» — the same key you give «اتصال ریختم» |
| «ارز پرداخت» | «انتخاب مشتری در صفحه ریختم» (the default): the customer picks the coin on Rikhtam's page; or one coin — «گرام (GRAM)», «تتر روی شبکه TON», «تتر روی شبکه ترون (TRC20)» or «ترون (TRX)». The list shows it («ارز: تتر روی شبکه TON») |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens Rikhtam's page. The invoice is asked in Toman for the payment's order number, and Rikhtam prices it
  in the coin: the bot and the website show the order's price in Toman, and the coin's amount and address are on
  Rikhtam's page. A transfer on TON must carry the comment the page gives, and one on TRON the exact amount it asks:
  that is how Rikhtam tells payments apart. The page takes money until the end Rikhtam gives it — an hour, while the
  customer has not picked a coin yet.
- Opened again, a payment is its open invoice again, never a second one.
- On a shop whose address begins with `https://`, the customer's browser comes back to it after paying and is shown
  [what came of it](#every-online-gateway); otherwise they return to the bot or the website themselves.
- Rikhtam's word that an invoice was paid, to the shop's Rikhtam address, only makes the shop ask Rikhtam about it.
  Paid, the order is delivered, once; not paid yet waits while the page takes money and closes the payment after;
  expired or cancelled closes it. A coin picked late may keep its address open past the page's own end: the end Rikhtam
  gives it becomes the page's («مهلت پرداخت در درگاه»), so the shop asks on — and keeps the order — as long as Rikhtam
  takes money on it. An answer naming another order or invoice is [held for you](#a-payment-held-for-you).
- **Less than asked, or too late, is never confirmed by itself**: Rikhtam reports such a transfer in its panel, and you
  settle it with the customer there.
- Rikhtam's fee for crypto payments is apart from its card-to-card fee; its panel shows it in the same part.
- A wrong key, a Rikhtam account or gateway disabled there, its fees unpaid, an order Rikhtam says was paid already, or
  a coin it would not take refuses the checkout; the log says what Rikhtam said and what it means.

## NOWPayments

«افزودن روش پرداخت» › «NOWPayments»: an [online gateway](#every-online-gateway) of crypto payments. The customer picks
a coin on NOWPayments' page — Tether, TRON, Bitcoin and the others you switch on at NOWPayments —, or pays in the one
coin you set, and sends it; once NOWPayments confirms it on its chain, the order is delivered with no receipt and
nobody to approve it. The coins go where you set them to go at NOWPayments.

Setting it up:

1. Open an account at nowpayments.io, set up where your coins go, and switch on the coins you take.
2. In its dashboard, Settings › Payments: make an API key, and make the IPN secret — the dashboard shows it whole only
   when it is made, so copy it then.
3. In [«نرخ ارز»](Exchange-Rates.md), switch «دلار آمریکا» on and see its rate accepted — or give the method a rate of
   its own below.
4. Here: «افزودن روش پرداخت» › «NOWPayments», a label, the API key, the IPN secret and, if you wish, a dollar rate of its
   own and one coin.

The shop's address («آدرس سایت», `APP_URL`, [Panel settings](Panel-Settings.md#the-app)) must start with `https://`:
NOWPayments tells the shop of each payment by a notice (IPN) it signs with your IPN secret, sent to
`https://<the shop's address>/payments/webhooks/nowpayments`. The shop gives NOWPayments that address with each invoice,
so there is nothing to paste; the method's form shows it in its notes. If a firewall or Cloudflare stands in front of
the site, let NOWPayments' requests to that address through.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)); each coin has a least NOWPayments takes — set a least amount, so no customer is refused on its page |
| «کلید API» | Your API key from NOWPayments' dashboard, Settings › Payments |
| «کلید IPN (IPN secret)» | The secret NOWPayments signs each notice with, from Settings › Payments › Instant payment notifications: the shop believes only a notice signed with it |
| «نرخ هر دلار (تومان)» | `0` (the default): an order's Toman is asked in dollars at the shop's rate of «دلار آمریکا» in [«نرخ ارز»](Exchange-Rates.md), without your markup — which must be switched on there, or the method is not offered. Another number, 1,000 to 100,000,000: the method's own rate, Toman a dollar, kept up with the market by you (1 to 999 is refused). Either way the dollars are a cent rounded up (a 123,456-Toman order at 100,000 is $1.24), a price written exactly in dollars is asked as it is ([above](#a-method-that-asks-in-another-currency)), and NOWPayments turns the dollars into the coin the customer picks. The list shows it («هر دلار به نرخ «نرخ ارز»», «هر دلار ۱۰۰٬۰۰۰ تومان») |
| «رمزارز» | Optional: one coin, by NOWPayments' ticker (`usdttrc20` for Tether on TRON, `btc`…, any case), the only one its page asks for; blank for the customer to pick among the coins switched on at NOWPayments. The list shows it |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens NOWPayments' invoice page, which the shop keeps for 60 minutes (NOWPayments gives an invoice no end
  of its own). The customer picks a coin, sees its amount and address, and sends it; the bot, the mini app and the
  website show the order's price in Toman and the dollars NOWPayments is asked — beside the method on the checkout, and
  on the pay page —, the coin's amount is on NOWPayments' page. Their browser comes back to the shop afterwards
  ([above](#every-online-gateway)).
- The API key can ask NOWPayments about a payment only by the id NOWPayments gives it once the customer picks a coin,
  and that id reaches the shop only in NOWPayments' notice. The shop believes a notice only when it is signed with the
  IPN secret of one of its NOWPayments methods, keeps the payment's id it names, and then asks NOWPayments itself about
  that payment — never taking the notice's word for what happened. A notice no method signs is refused and changes
  nothing, the log saying so: an IPN secret mistyped here shows up there. One the shop could not keep just then (other
  notices of the same payment arriving at the same moment, each time it tried, or one about a payment already paid
  that NOWPayments could not be asked about) is answered with an error (503), the log saying so too, for NOWPayments to
  send it again: its documentation says it sends a notice again after an error, as many times as its dashboard's
  Settings › Payments › Instant payment notifications says («Number of recurrent notifications») — keep that above
  zero.
- Until a notice comes there is nothing to ask about: «🔄 بررسی پرداخت», the customer's return and the scheduler wait
  while the page is open, and the payment closes after. A notice that comes later still settles it (or, its order
  closed by then, credits the customer's wallet).
- Once a notice named it, the shop asks about the payment as about any gateway's: a coin seen on its chain, being
  confirmed or on its way to you is [money in, not settled yet](#every-online-gateway); finished — the coin's amount in
  full — is paid, once, however many notices come, and the order is credited at its own price. The payment then shows
  NOWPayments' id of that payment.
- Each payment a notice named is asked about by itself: one NOWPayments cannot answer about just then (out of reach, or
  no longer known under the key) keeps none of the others from counting — the one paid still pays the order —, and is
  asked about again. Still unanswered when the shop would close the payment (two hours after its page closed, by
  default: [every online gateway](#every-online-gateway)), it stays open and is asked about again at each late check —
  a moment's outage holds nothing —; still unanswered at «مهلت پول تسویه‌نشده» (48 hours after its page closed, by
  default), it is [held for you](#a-payment-held-for-you), never closed as if nothing came.
- A customer who goes back and picks another coin makes NOWPayments open another payment of the same invoice: its
  notice names it too, and the one paid pays the order.
- Paid short (NOWPayments' «partially paid»), marked finished though less of the coin came (or none at all), a deposit
  sent again to the same address or in the wrong coin or network — as NOWPayments' answer or any of its notices marks
  it, once it is more than waiting or being confirmed; NOWPayments itself advises never to deliver one by itself —, a payment that failed or expired with money on it, one
  in a state NOWPayments has that the shop does not know with money on it, and an answer naming another invoice, order,
  currency or fewer dollars are [held for you](#a-payment-held-for-you). Money on it is any amount paid but nothing — an
  amount the shop cannot read included. So is an invoice whose notices name more than ten of NOWPayments' payments: the
  one past them may be the one paid (a hold the customer is not told of: no money may have come at all). One that failed or expired with nothing on it, or was refunded, waits while the
  page is open — the customer may pick another coin — and closes after; a state the shop does not know with nothing on
  it is asked about again.
- Money NOWPayments has on the invoice besides what paid the order — another of its payments paid in full too, paid
  short or with money in when the order was settled, or one paid or held after it (its notice still finds the payment) —
  is never settled by the shop nor held: the report group's «خطاها» says so, and the log, for you to check at
  NOWPayments and give the customer what is theirs by hand (the wallet, or a manual order); the customer is told nothing.
  Money still being confirmed on one after is only said in the log: its last word (paid, held) is told when it comes.
- NOWPayments' fee comes out of what reaches you.
- A key NOWPayments does not take, a sum below a coin's least, a coin it does not know, a method saved without an IPN
  secret, or a shop not on `https://` refuses the checkout, the log saying what NOWPayments said.
- A method saved before 0.13.0 keeps the rate it had, and asks at it as before; set it to `0` to follow «نرخ ارز».

## Zibal

«افزودن روش پرداخت» › «زیبال»: an [online gateway](#every-online-gateway) for Iran's bank cards. The customer pays with
any card on Zibal's page, comes back to the shop, and the order is delivered with no receipt and nobody to approve it.

Setting it up:

1. In your Zibal panel, make a gateway whose website is the shop's: the domain of the shop's address («آدرس سایت»,
   `APP_URL`, [Panel settings](Panel-Settings.md#the-app)) — a subdomain of it counts. Zibal sends the customer back
   there and takes no other return address. If you held the gateway to server IPs in Zibal's panel, add the shop's
   server's IP there too.
2. Copy its merchant code («کد مرچنت»), which Zibal's panel shows once the gateway is made.
3. Here: «افزودن روش پرداخت» › «زیبال», a label, the code, and the bounds — Zibal takes 100 to 400,000,000 Toman a
   payment, or less if it set your gateway a lower limit.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «حالت آزمایشی» | Zibal's public test account (the merchant `zibal`): no merchant code needed and no money moves — but a payment there still delivers its order. Only for trying it out; the list says «حالت آزمایشی: پولی جابه‌جا نمی‌شود» while it is on. Your own code, if you typed one, is kept meanwhile. A payment opened on the test account is asked about there while the method is on it, and closed without asking once the method is live, its note «در حالت آزمایشی باز شده بود» — an old test link "paid" then would deliver for nothing; a page opened in the other mode is not shown again: a new one opens |
| «کد مرچنت» | Your gateway's merchant code from Zibal's panel, asked while «حالت آزمایشی» is off. `zibal` here is the test account too. A payment is asked only with the code it was opened with: after you change the code, those opened with the old one are not asked, and once their late hours pass they are [held for you](#a-payment-held-for-you) as never confirmed, whether still open or cancelled because its order was paid on the new page (a cancelled one only within a day after its late hours) — put the old code back first to settle them; one given up on before you changed the code, or one Zibal had said was not paid under the old code (closed «مهلت پرداخت در درگاه تمام شد», or cancelled already as its order was paid on the new page), stays as it closed. Its customer, back from such a page, reads that support checks it. A page opened under the old code is not offered again: a new one opens |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens a short page on the shop's own address — the order and its sum, and «ورود به درگاه پرداخت» —, and
  that button opens Zibal's page. The short page is needed because Zibal opens its page only for a visitor who comes
  from the gateway's website (the shop's), and a button in Telegram or a page of the shop's website does not come from
  there. The shop keeps a page for 15 minutes (Zibal says nothing of its own limit).
- Zibal sends the customer's browser back to the shop, paid or not: that visit — whatever its address says — only makes
  the shop ask Zibal (inquiry, then verify), and the browser is shown [what came of it](#every-online-gateway). A
  customer who closes the page before coming back loses nothing: the scheduler asks Zibal too, and so can «🔄 بررسی
  پرداخت». The payment's reference is Zibal's track id, then the bank's reference once paid.
- Zibal takes its fee itself (its panel says how much); the page asks the order's own sum. Not paid yet
  is waited for while the page takes money; cancelled, refused by the bank, refunded or reversed closes the payment — or,
  when Zibal had said it was paid, holds it for you. One Zibal says was paid another amount than asked is [held for you](#a-payment-held-for-you), never verified — its note
  saying the gateway did not confirm it —, and so is one Zibal verified without naming its amount anywhere.
- A merchant code Zibal does not know, a gateway not active there or its contract not signed, the shop's address not
  on the gateway's website, the shop's server not among the gateway's IPs, no return address reaching Zibal (the
  shop's address not set), or too little in the wallet Zibal takes its fee from refuses the checkout; the log says what
  Zibal said and what it means.

## NextPay

«افزودن روش پرداخت» › «نکست‌پی»: an [online gateway](#every-online-gateway) for any Shetab bank card, through Shaparak.
The customer pays on the bank's page, comes back to the shop, and the order is delivered with no receipt and nobody to
approve it.

Setting it up:

1. Open an account at nextpay.org — by its FAQ no documents are asked, your identity is checked automatically. In its
   panel, «ایجاد درگاه جدید» of the type «وب سرویس مستقیم», made for the domain of the shop's address («آدرس سایت»,
   `APP_URL`, [Panel settings](Panel-Settings.md#the-app)): the customer comes back to that address.
2. Copy its key («کلید مجوزدهی», `api_key`: 36 characters, `xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx`).
3. Here: «افزودن روش پرداخت» › «نکست‌پی», a label, the key, and the bounds. NextPay takes up to 100,000,000 Toman a day
   from each payer; it has a least amount too, which it does not publish.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «کلید مجوزدهی» | Your gateway's key from NextPay's panel. NextPay has no test service: try it with a small real payment |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens NextPay's page, which leads on to the bank's. The shop keeps a page for 20 minutes (NextPay says
  nothing of its own limit).
- The customer's browser comes back to the shop, paid or not: that visit only makes the shop ask NextPay (its verify,
  which confirms and answers at once; only an answer of HTTP 2xx is its word, anything else is asked again), and the
  browser is shown [what came of it](#every-online-gateway).
  **NextPay hands the money back to the payer when the shop has not verified it within 10 minutes**: the shop verifies
  the moment the customer comes back, and for one who does not, the scheduler asks at the open page's pace until 12
  minutes after the page's end — keep «فاصله پرسیدن، صفحه پرداخت باز» at a few minutes
  ([gateways that hand the money back](#every-online-gateway)).
- NextPay's fee is, by its FAQ, 1% under 80,000 Toman and a flat 800 Toman above; in its panel you choose who pays it.
  When the payer does, NextPay's page asks a little more than the order's sum, which the shop takes — the bot and the
  website show the order's own sum, and the order is paid at its own price. **The payer paying it is untried on a live
  account**: the shop verifies with the order's own amount, so should NextPay add the fee to the transaction's amount
  instead, every such payment is refused at its verify and held as money going back — keep the fee on yourself in
  NextPay's panel until you have tried one with the payer paying.
- Still at the bank is waited for; refused or cancelled closes the payment. One NextPay says was paid for another order,
  for less than asked, for more than its highest fee (800 Toman) above it, or without saying for how much is
  [held for you](#a-payment-held-for-you) as confirmed; one it will not verify for another amount is held too, its note saying NextPay gives the money back;
  and one whose verify answers a code its documentation does not explain («done before», «repeated») is held saying the
  gateway did not confirm it: check the transaction in NextPay's panel. The payment's reference is NextPay's
  transaction id (`trans_id`), then Shaparak's reference once paid.
- A wrong or blocked key, a merchant account or gateway not set up or approved yet, or a return address NextPay will not
  take (the shop's address not the gateway's site, or too long) refuses the checkout; the log says what NextPay said and
  what it means.

## BitPay.ir

«افزودن روش پرداخت» › «بیت‌پی»: an [online gateway](#every-online-gateway) for Iran's bank cards — the Iranian bitpay.ir,
not the crypto processor bitpay.com. The customer pays on BitPay's page and the bank's, comes back to the shop, and the
order is delivered with no receipt and nobody to approve it.

Setting it up:

1. At bitpay.ir, open a commercial account, then ask for a gateway («مدیریت درگاه › درخواست درگاه»): the site's
   address with its `http://` or `https://` — the shop's address («آدرس سایت», `APP_URL`,
   [Panel settings](Panel-Settings.md#the-app)), on the same subdomain, or BitPay opens no payment —, a Persian name,
   the gateway's type (واسط, ملت or مستقیم هوشمند), the wallet, who pays the fee, your tax code, IBAN and postal code.
   BitPay reviews it in 8 to 24 working hours (up to 72); a filtered site, a site with no cart or support page, or wrong
   tax or postal details are its usual refusals.
2. Once it is approved, copy the gateway's API key: 52 characters, at the bottom of «مدیریت درگاه».
3. Here: «افزودن روش پرداخت» › «بیت‌پی», a label, the key, and the bounds — BitPay takes 500 Toman and up a payment, and
   states no most.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «کلید API» | Your gateway's key from BitPay's panel. To try it out, BitPay's published test key, which the field's hint gives: no money moves — but a payment there still delivers its order; the list says «حالت آزمایشی: پولی جابه‌جا نمی‌شود» while it is set. Switching between it and a live key: a payment opened on the test service is closed without asking once the key is live, its note «در حالت آزمایشی باز شده بود»; one opened live is not asked about while the test key is set (put the live key back, then «استعلام از درگاه»); and a page opened under the other — or under a key changed since — is not shown again: a new one opens. A payment is asked only with the key it was opened with (the shop keeps a fingerprint of it, never the key): after you change the key, one opened with the old one whose customer's transaction was kept waits, and is [held for you](#a-payment-held-for-you) once «مهلت پول تسویه‌نشده» after its page closed has passed; one cancelled (its order paid on a new page) or failed, its transaction kept too, is held once its late hours pass, within a day of that — never one BitPay had said was not paid under the old key (closed «مهلت پرداخت در درگاه تمام شد», or cancelled already when it said so); its customer, back from BitPay, reads that support checks it — put the old key back to settle them |
| «فعال» | Whether the checkout offers it |

**Its limit: a customer who never comes back.** BitPay answers about a payment only by the transaction id it writes in
the address it sends the customer back to, and has no lookup by the shop's id. The shop keeps the id each return brings
and asks BitPay with it — at that return, and afterwards at «🔄 بررسی پرداخت», support's «استعلام از درگاه» and the
scheduler's asks. **A customer who pays and closes BitPay's page without coming back to the shop cannot be confirmed
by the shop by itself**: «🔄 بررسی پرداخت» says the gateway was not asked while the page is open; then the payment
fails with its own note («مهلت پرداخت در درگاه تمام شد و بازگشتی از صفحه درگاه به فروشگاه نرسید؛ …»), never as a
plain unpaid page, and the customer is told to write to support rather than pay again. Support's «استعلام از درگاه» on
it says BitPay could not be asked. A return that comes later still settles it (or credits their wallet, its order
closed by then).

**«ثبت شماره تراکنش».** Should such a customer write to support, find the payment in BitPay's panel: its «شماره فاکتور»
is the payment's number in the shop (the `#` of the payment, not of its order). Copy its «شماره تراکنش», open the
payment on «پرداخت‌ها» and press «ثبت شماره تراکنش» — offered beside «استعلام از درگاه», whenever that is —, and type it
(Persian digits are read as digits); in the bot, «🔢 ثبت شماره تراکنش» on the payment asks for it. The shop asks BitPay
with it, as the customer's return would have, and believes only BitPay's answer: paid for the Rial asked and this
payment's number, the order is paid and delivered and the customer told — or, its order closed meanwhile, the money goes
to their wallet —, and the payment names you as the one who gave the id (the log says so too); paid for anything else,
it is held for you. BitPay out of reach answers so, and says whether the id stayed kept on the payment — kept, the shop
asks with it again by itself; not kept, give it again a little later. An id that is not one of BitPay's (not a number)
is refused.

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens BitPay's page itself. The shop keeps a page for 20 minutes (BitPay says nothing of its own limit).
- BitPay sends the customer's browser back with the transaction's id: the shop keeps it, asks BitPay (verify), and the
  browser is shown [what came of it](#every-online-gateway). A return naming another payment's BitPay id names nothing;
  a payment keeps the newest five ids, a newer one taking the oldest one's place, which is asked about once more as it
  goes, and a return to a payment already paid answers paid. A return while the shop's asks about the payment are held
  back keeps its id all the same. An id nothing will ask about again — dropped while the asks were held back, not kept,
  or BitPay out of reach as it was asked once more — is named in the log and in the report group's «خطاها» (three times
  a payment a day at most): give it by hand with «ثبت شماره تراکنش».
- Paid — now, or verified before — for the Rial asked and this payment's own invoice number, the order is delivered,
  once; paid for anything else is [held for you](#a-payment-held-for-you). Only an answer of HTTP 200 is BitPay's word;
  anything else is asked again. The payment's reference is BitPay's id of it (`id_get`), then the transaction's
  (`trans_id`) once paid.
- BitPay's fee: 0.5% for a «واسط» gateway, at most 5,000 Toman; 1% for «ملت» and «مستقیم هوشمند», at most 10,000
  Toman. You choose who pays it; when the buyer does, they pay it on BitPay's page on top of the order's sum.
- A key BitPay does not know, a gateway not active (or its request still in review), the shop's address not the site
  the gateway was registered for, or BitPay not reaching the bank just now refuses the checkout; the log says what
  BitPay said and what it means.

## Vandar

«افزودن روش پرداخت» › «وندار»: an [online gateway](#every-online-gateway) for Iran's bank cards, through Shaparak. The
customer pays on the bank's page, comes back to the shop, and the order is delivered once Vandar confirms it, with no
receipt and nobody to approve it.

Setting it up:

1. In Vandar's dashboard, make a payment gateway with the website's address, its `https://` or `http://` exactly as the
   shop's address («آدرس سایت», `APP_URL`, [Panel settings](Panel-Settings.md#the-app)) has it, and choose who pays the
   fee; a shared gateway is active within 12 hours, a dedicated one in up to 72 (with an activation fee of its own). The
   shop's address must be on the domain the gateway was issued for, or a subdomain of it — add each subdomain to the
   gateway's settings. If Vandar asks for a server IP, give it the outgoing IP of the shop's server (ask your host's
   support for it).
2. Copy the gateway's API key from its details in the dashboard («درگاه پرداخت», its «جزییات»).
3. Here: «افزودن روش پرداخت» › «وندار», a label, the key, and the bounds — Vandar takes 100 Toman and up a payment;
   the most a payment, and how many and how much a day, come from your business's level at Vandar.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «کلید API» | Your gateway's key from Vandar's dashboard. To try it out before the gateway is approved, ask Vandar's support for a test key (of its «سند باکس» business), then put the real key in its place: a payment on it still delivers its order, and the shop cannot tell a test key from a live one, so the list says nothing of it |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens a short page on the shop's own address — the order and its sum, and «ورود به درگاه پرداخت» —, and
  that button opens the bank's page: Vandar opens it only for a visitor who comes from the gateway's domain (the
  shop's), as [AqayePardakht](#aqayepardakht) and [Zibal](#zibal) do. The shop keeps a page for 20 minutes.
- **The bank's page opens once.** Once the shop's page has sent the customer on to it, its address is spent: tapping the
  method again — or a website's checkout sent again with its key — closes that payment and opens a new one, with a new
  page. The closed one is still asked of Vandar a while, so money paid on it after all still settles the order; its note
  says so («صفحه تازه‌ای برای این سفارش باز شد؛ اگر با این صفحه پرداخت شده باشد، با تایید درگاه ثبت می‌شود و اگر تایید
  نشود، درگاه مبلغ را برمی‌گرداند»), and its old «💳 پرداخت» shows a page saying a new page was opened, to pay from the
  new message — and that one paid on the old page is settled once Vandar confirms it, its money given back if not. While
  another payment of the order is [held for you](#a-payment-held-for-you), or money is in on the old page, the new
  page's «💳 پرداخت» leads nobody on: it shows what became of that payment.
- The bank sends the customer's browser back to the shop, paid or not: that visit only makes the shop ask Vandar and
  verify the payment, and the browser is shown [what came of it](#every-online-gateway). **Vandar holds a paid payment
  for the shop's verify for 20 minutes, then gives the money back** — counted from when the payment was opened or from
  when the customer reached the bank's page, its documentation says both: the shop verifies at the customer's return,
  and otherwise the scheduler asks at the open page's pace until 42 minutes after the payment was opened — keep «فاصله
  پرسیدن، صفحه پرداخت باز» at a few minutes ([gateways that hand the money back](#every-online-gateway)).
- Vandar takes its fee itself; when its gateway has the customer pay it, the bank's page asks a little
  more than the order's sum, which the shop takes up to Vandar's fee — the bot and the website show the order's own sum.
- The amount Vandar says was paid is checked before its verify, which Vandar answers once: paid less than asked, or more
  than Vandar's fee on top, it is never verified — [held for you](#a-payment-held-for-you), its note saying Vandar gives
  the money back to the customer. Another factor number on it (the id the shop sent with the payment) is only written in
  the log: the token binds the payment. Expired or failed closes the payment at once, and the customer pays again on a new
  page — but one Vandar had said was paid is held for you, its note saying Vandar gives the money back; not paid yet is
  waited for while the page is open and closes after; any other refusal is waited for, and the hours after the page
  closed decide. The payment's reference is Vandar's token, then its `transId` once paid.
- A wrong key, the shop's server not the IP registered at Vandar, the shop's address not on the gateway's domain — or
  too long: Vandar takes a return address under 255 characters —, more than your business's level takes in one payment
  or in a day, or too many requests refuses the checkout; the log says what Vandar said and what it means.

## PayPing

«افزودن روش پرداخت» › «پی‌پینگ»: an [online gateway](#every-online-gateway) for Iran's bank cards. The customer pays with
any card on PayPing's page, comes back to the shop, and the order is delivered with no receipt and nobody to approve it.

Setting it up:

1. Open a business at payping.ir; PayPing activates it only with an enamad and an active tax file. The shop's address
   («آدرس سایت», `APP_URL`, [Panel settings](Panel-Settings.md#the-app)) must be on the domain registered for the
   business: PayPing refuses any other return address (a test token takes any).
2. Make a token in PayPing's panel: «اتصالات» › «توسعه‌دهندگان» › «ایجاد توکن», confirmed by SMS and shown once — copy it
   then. Give it access to make, verify and read payments — without read, a customer who comes back is still confirmed,
   but one who never comes back cannot be, and the log says the token lacks it; its allowed IPs, if you set any, must
   hold the shop server's outgoing IP; its expiry may be up to 50 years ahead — an expired token stops the gateway until
   a new one is set here.
3. Here: «افزودن روش پرداخت» › «پی‌پینگ», a label, the token, the server switch, and the bounds — PayPing takes 1,000 to
   400,000,000 Toman a payment (a test token at most 2,000 a payment and 50,000 in all).

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «توکن» | The token PayPing's panel showed once as it made it, without the word `Bearer`. PayPing has no test service of its own: its test token is a token like any other, so the list says nothing of it |
| «اتصال به سرور خارج» | For a shop whose server is outside Iran: the shop calls PayPing's server abroad (`api.payping.io`) instead of `api.payping.ir`, as PayPing's own guide asks of such shops. Off for a server in Iran |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens PayPing's page. The shop keeps a page for 20 minutes (PayPing says nothing of its own limit).
- The customer's browser comes back to the shop, paid or not, posting the paid try's reference: the shop keeps it on
  the payment (when it is for the payment's own code) and verifies with it first, never believing it — only PayPing's
  verify is believed —, and otherwise asks PayPing's report, then verifies the paid try; the browser is shown
  [what came of it](#every-online-gateway). **PayPing gives the money back when the shop has not verified it within 10
  minutes**: the shop verifies at the customer's return, and otherwise the scheduler asks at the open page's pace until
  12 minutes after the page's end — keep «فاصله پرسیدن، صفحه پرداخت باز» at a few minutes
  ([gateways that hand the money back](#every-online-gateway)).
- PayPing's fee, on its base plan, is 1% (at most 5,000 Toman) plus 500 Toman and VAT; who pays it is the business's
  fee setting at PayPing. When the payer does, the customer is shown the sum with it and the fee apart, as for Zarinpal.
- A paid payment PayPing is still confirming is [money in, not settled yet](#every-online-gateway); failed closes it,
  and so does given back — but one PayPing had said was paid, or that it was confirming, is held for you: given back, with
  a note saying the money goes back to the customer. One paid another amount, which PayPing will not verify, is [held for you](#a-payment-held-for-you)
  the same way, PayPing giving the money back; one verified for another amount or order, and one PayPing calls verified
  that its verify then refuses, are held as confirmed. «Verified before» is taken only with an amount — the verify's, or
  else the report's — that is the payment's. The payment's reference is PayPing's payment code, then the paid try's
  reference once paid.
- A token wrong, expired or without the payment permissions, the shop server's IP not among the token's allowed IPs,
  the shop's address off the business's domain, a business blocked or with no active gateway, a test token past its
  limits, or an amount above PayPing's refuses the checkout; the log says what PayPing said and what it means.

## PayStar

«افزودن روش پرداخت» › «پی‌استار»: an [online gateway](#every-online-gateway) for Iran's bank cards. The customer pays
with any card on PayStar's page, comes back to the shop, and the order is delivered with no receipt and nobody to
approve it.

**Try this one with a small payment before anything else.** PayStar's own documentation is closed to the network this
gateway was written from, so it was written from second-hand descriptions of PayStar's API: what a search engine shows
of the documentation, and other projects' code. No other gateway here rests on so little. If you have PayStar's payer
pay the fee, try a payment with that setting on too.

Setting it up:

1. Open an account at my.paystar.ir and, in its payment gateway section, register a gateway whose website is the shop's:
   the domain of the shop's address («آدرس سایت», `APP_URL`, [Panel settings](Panel-Settings.md#the-app)). PayStar sends
   the customer back there and takes no other return address. Wait for the gateway to be approved.
2. Copy the gateway's id and its sign key from the panel. Some of PayStar's guides call the sign key «کلید رمزنگاری».
3. Here: «افزودن روش پرداخت» › «پی‌استار», a label, the two values, and the bounds — PayStar's documentation gives
   10,000 to 50,000,000 Toman a payment, and PayStar may have set your gateway a lower limit.
4. Keep «بررسی پرداخت‌های آنلاین» running every few minutes or oftener, and its «فاصله پرسیدن، صفحه پرداخت باز» at a few
   minutes ([«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule)): PayStar gives the shop 10 minutes (below).

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «شناسه درگاه» | The payment gateway's id in PayStar's panel. A payment is asked only with the id it was opened with: after you change it, those opened with the old one are not asked until it is back, and once the shop's asks of them end they are [held for you](#a-payment-held-for-you) |
| «کلید امضا» | The key PayStar gave as the gateway was made: it signs what the shop sends. Changed alone, open payments are still asked about, but PayStar will probably refuse to confirm them until the old key is back — so let open payments finish before you change either value |
| «فعال» | Whether the checkout offers it |

PayStar documents no test service, so the method has no test mode: try it with a real payment.

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- «💳 پرداخت» opens a short page on the shop's own address — the order, the sum PayStar will ask, and «ورود به درگاه
  پرداخت» —, and that button opens PayStar's page. The shop keeps a page for 20 minutes (PayStar says nothing of its own
  limit). The page may open only once, so a customer who was led on to it and taps the method again gets a new page, as
  with [Vandar](#vandar); while another payment of the order is held for you, or money is in on the old page, the new
  one leads nobody on either.
- PayStar sends the customer's browser back to the shop. **What that return names is needed to confirm the payment**:
  the shop keeps it, never believing it, has PayStar confirm the payment with it at once, and then asks PayStar again;
  only that last answer delivers the order. The browser is shown [what came of it](#every-online-gateway).
- **A customer who pays and does not come back within 10 minutes gets the money back** — on their card, within 72 hours
  by PayStar's documentation —, and the order is not delivered. The shop sees that money came in but cannot confirm it
  without the return. It waits for a late one, and once PayStar says the money goes back the payment is [held for
  you](#a-payment-held-for-you), its note saying so, and the report group hears of it. Look the payment up in PayStar's
  panel before you give the customer a service or money.
- Meanwhile such a customer who pays the order again with this method gets no second page: the bot says «⏳ پرداخت سفارش
  #… به درگاه رسیده و در حال تایید است؛ دوباره پرداخت نکنید.» (a text you may reword, «پرداخت آنلاین رسیده و در حال
  تایید»), and to go back to the shop from PayStar's page if it is still open.
- When PayStar does not answer at the moment of the return, the scheduler tries again: until 12 minutes after the page's
  end at the open page's pace, then at «فاصله پرسیدن، صفحه بسته» ([gateways that hand the money
  back](#every-online-gateway)).
- PayStar takes its fee itself. When your setting at PayStar has the payer pay it, the customer is shown the sum with it
  and the fee apart, as for Zarinpal; the order is still credited at its own price.
- Not paid yet is waited for while the page is open and closes after; cancelled closes the payment, and so does failed
  or reversed, unless PayStar had said that money came in on it: that one is held for you. A payment PayStar names
  another sum or order for is never confirmed by the shop — held, PayStar giving the money back —, and one PayStar calls
  already paid for another sum or order is held as confirmed.
- The payment's reference is PayStar's `ref_num`, then the bank's tracking code once paid.
- A wrong id or sign key, a gateway not active, the shop's address off the gateway's domain, an amount above the
  gateway's limit, or too little in the wallet PayStar takes its fee from refuses the checkout; the log says what
  PayStar said and what it means.

## OxaPay

«افزودن روش پرداخت» › «OxaPay»: an [online gateway](#every-online-gateway) of crypto payments. The customer picks a coin
and its network on OxaPay's page and sends it; once OxaPay confirms it, the order is delivered with no receipt and
nobody to approve it. The money stays in your balance at OxaPay until you withdraw it.

Setting it up:

1. Open an account at app.oxapay.com. We could not read OxaPay's terms while writing this page: read them yourself, for
   your country and your trade, before you rely on it.
2. In its dashboard open **Merchant Service**, fill in the form — the coins you accept there are the ones a customer may
   pick —, and press **Generate Merchant API Key**. Copy that key: the Payout key and the General key are others, and do
   not work here. If you hold the key to some IPs there, add the shop's server's IP.
3. In [«نرخ ارز»](Exchange-Rates.md), switch «دلار آمریکا» on and see its rate accepted. The method has no rate of its
   own: without that one it is not offered.
4. Here: «افزودن روش پرداخت» › «OxaPay», a label, the key, and the bounds.

There is no address to enter at OxaPay: the shop sends its own with each payment. OxaPay calls only a public `https://`
address, so a shop on `http://` hears of a payment only when it asks by itself, a few minutes later.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)); each coin may have a least of its own at OxaPay |
| «کلید Merchant API» | The key from Merchant Service. A payment is asked only with the key it was opened with, a new key of the same OxaPay account counting as another: put the old one back and those payments are asked about again; otherwise they are [held for you](#a-payment-held-for-you) once the shop's asks of them end, and you look them up in OxaPay's dashboard. A payment opened in test mode is never held for a changed key. Let open payments finish before you change it |
| «حالت آزمایشی (sandbox)» | OxaPay's test pages, with the same key: no money moves — but a payment there still delivers its order. Only for trying it out; the list says «حالت آزمایشی: پولی جابه‌جا نمی‌شود» while it is on. A payment opened in test mode is closed without asking once the switch is off, its note «در حالت آزمایشی باز شده بود», and delivers nothing; one opened live is still asked about while you try the test mode out. A page opened in the other mode is not shown again: a new one opens |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- OxaPay is asked in US dollars ([a method that asks in another currency](#a-method-that-asks-in-another-currency)): a
  price written exactly in dollars as it is, anything else at the shop's rate without your markup, a cent rounded up.
  The bot, the mini app and the website show the order's Toman and the dollars; the coin's amount and its address are on
  OxaPay's page.
- «💳 پرداخت» opens OxaPay's page, which takes money for 60 minutes. After paying, the customer may come back to the shop
  from it and is shown [what came of it](#every-online-gateway); one who does not come back loses nothing: OxaPay's
  notice, «🔄 بررسی پرداخت» and the scheduler each make the shop ask OxaPay.
- A coin seen on its network and not confirmed yet is [money in, not settled yet](#every-online-gateway), even once the
  page's time is over. Paid is delivered once. Expired with nothing on it closes the payment, and so does refunded.
- **Paid short is never delivered by itself**: it is [held for you](#a-payment-held-for-you). The shop asks OxaPay for
  no shortfall at all, whatever your dashboard allows, and holds a payment OxaPay calls paid with a shortfall allowed.
- **One you accept by hand in OxaPay's dashboard** is held too, since that says nothing of the full sum: approve or
  settle it in the shop yourself.
- Held as well: a payment OxaPay is giving back (its note says so), one that expired with money on it, one with money on
  it in a state the shop does not know, and an answer naming another payment, order, currency or number of dollars.
- OxaPay's fee comes out of what reaches you, not out of the customer.
- A wrong key, the shop's server not among the key's IPs, or an amount OxaPay does not take refuses the checkout; the
  log says what OxaPay said and what it means.
- **Watch out for:** nobody has seen yet that OxaPay holds to the shop's «no shortfall» over your dashboard's setting.
  Set the underpaid cover in Merchant Service to 0 as well, then no short payment can pass for a full one.

## Crypto Pay

«افزودن روش پرداخت» › «کریپتوبات (Crypto Pay)»: an [online gateway](#every-online-gateway) of crypto payments inside
Telegram. The customer pays an invoice in the bot `@CryptoBot` from the balance they keep there, and the order is
delivered with no receipt and nobody to approve it. The money reaches your own balance in the same bot.

**Before you switch it on, weigh two of Crypto Bot's own rules:**

- **Iran is on its list of regions it does not serve.** By that rule, somebody who lives in one of those regions or is a
  citizen of one may only withdraw. Your account or a customer's may be limited, or asked for identity documents. The
  risk is to the money already gathered there too, not only to new payments.
- **It refuses deposits from some services**, and names the exchanges Nobitex, Wallex, Bitpin and Ramzinex among them.
  Tell your customers not to send coins from these to their Crypto Bot account.

Setting it up:

1. In `@CryptoBot`, open **Crypto Pay**, press **Create App**, and copy the app's **API Token**. It is not the token of
   the shop's bot, which `@BotFather` gives, though the two look alike.
2. In [«نرخ ارز»](Exchange-Rates.md), switch «دلار آمریکا» on and see its rate accepted. The method has no rate of its
   own: without that one it is not offered.
3. Here: «افزودن روش پرداخت» › «کریپتوبات (Crypto Pay)», a label, the token, the coins if you wish, and the bounds.
4. For payments to be confirmed at once, give Crypto Bot the shop's address, once: **Crypto Pay › My Apps**, your app,
   **Webhooks › Enable Webhooks**, and paste `https://<the shop's address>/payments/webhooks/cryptopay` — the method's
   form shows it in its notes. It must begin with `https://`. Without it payments are confirmed all the same, a little
   later: the shop asks by itself every few minutes, and whenever the customer taps «🔄 بررسی پرداخت».

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)); Crypto Bot has a least it does not publish, and an amount under it refuses the checkout |
| «حالت آزمایشی (testnet)» | Crypto Bot's test network, in the bot `@CryptoTestnetBot`: no money moves — but a payment there still delivers its order. Only for trying it out; the list says «حالت آزمایشی: پولی جابه‌جا نمی‌شود» while it is on. It has a token of its own, made in that bot: changing the switch asks for that network's token. A payment opened in test mode is closed without asking once the switch is off, its note «در حالت آزمایشی باز شده بود», and delivers nothing |
| «توکن API» | The app's token. A payment is asked only on the network and with the app it was opened with: with the test mode switched on, or another app's token entered, the live payments opened before are not asked, and their pages are not shown again. Put the earlier network and token back and they are asked again; otherwise they are [held for you](#a-payment-held-for-you) once the shop's asks of them end. Let open payments finish first |
| «رمزارزها» | Optional: the coins an invoice may be paid in, a comma between («USDT,TON»), among USDT, TON, BTC, ETH, LTC, BNB, TRX and USDC; blank for every coin Crypto Bot takes. The list shows them |
| «فعال» | Whether the checkout offers it |

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- Crypto Bot is asked in US dollars ([a method that asks in another currency](#a-method-that-asks-in-another-currency)):
  a price written exactly in dollars as it is, anything else at the shop's rate without your markup, a cent rounded up.
  The bot, the mini app and the website show the order's Toman and the dollars; Crypto Bot turns them into the coin the
  customer picks.
- «💳 پرداخت» opens the invoice in `@CryptoBot`. The customer needs Telegram, also when they buy on the website, and a
  balance in Crypto Bot. The invoice is open for 60 minutes and ends at Crypto Bot then too; the customer then starts
  again.
- Once paid, the bot shows the customer a button that opens the shop's page of [what came of it](#every-online-gateway).
  Pressing it is up to them: Crypto Bot's webhook, «🔄 بررسی پرداخت» and the scheduler each make the shop ask Crypto Bot.
  The webhook is taken only with your token's signature, and even then only as a reason to ask.
- Paid is final at once: coins move inside Crypto Bot, with no network to wait for, and its API knows no payment made
  in part. One Crypto Bot calls paid for another order, currency or number of dollars than asked is [held for
  you](#a-payment-held-for-you), and so is one its webhook called paid when Crypto Bot, asked for up to 24 hours after
  that, never answers about it.
- Crypto Bot sets its own fee, and you withdraw in the same bot, by its rules.
- A wrong token or the other network's, an app or an account suspended at Crypto Bot, or too small an amount refuses the
  checkout; the log says what Crypto Bot said and what it means.
- **Watch out for:** when many tries to reach the shop's webhook fail over some days, Crypto Bot switches the app's
  webhooks off: after a long test or a long outage, see in `@CryptoBot` that they are still on. And nobody has seen yet
  whether Crypto Bot still tells the shop of an invoice that ended unpaid. If the report group says «⚠️ درگاه نتیجه
  پرداخت آنلاین را نگفت» for payments customers only left, it does not: no money is lost, but look each up in
  `@CryptoBot`.

## CoinPayments

«افزودن روش پرداخت» › «CoinPayments»: an [online gateway](#every-online-gateway) of crypto payments. The customer picks
a coin on CoinPayments' page and sends it; once CoinPayments credits it to you, the order is delivered with no receipt
and nobody to approve it.

**Who can use it.** By CoinPayments' own terms, residents and citizens of a list of countries that has Iran in it cannot
have an account there, and payments are taken only with a verified **Business** account. Its site also says it serves no
clients in the EU and the EEA since July 2026. If you do not meet its terms, this method is not for you.

**Only its new platform is supported.** An account opened before 2025 is on the platform CoinPayments calls *Legacy*,
with API keys of another kind (`api.php`): those do not work here.

Setting it up:

1. In the dashboard of the new CoinPayments: **Integrations › Add Integration › API Integrations**. Allow the
   integration to create and to find invoices, and copy its **Client ID** and its **Client Secret** — the secret is
   shown once. If you fill in **Allowed IPs**, add the shop's server's IP.
2. In **Payment Settings**, switch on the coins you take; keep the payout mode at **To Balance**, since a scheduled one
   may hold deliveries back until the payout; **switch the test coin LTCT off** (below); and set the shortfall you
   accept, 0 for none.
3. In [«نرخ ارز»](Exchange-Rates.md), switch «دلار آمریکا» on and see its rate accepted. The method has no rate of its
   own: without that one it is not offered.
4. Here: «افزودن روش پرداخت» › «CoinPayments», a label, the three values, and the bounds.

The shop's address («آدرس سایت», `APP_URL`, [Panel settings](Panel-Settings.md#the-app)) must begin with `https://`, or
no page opens. There is no address to enter at CoinPayments: the shop sends its own with each payment. The clock of the
shop's server must be right too: CoinPayments refuses a request more than a minute off.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)); CoinPayments has a least it does not publish |
| «سرور حساب» | A, B or C: the first letter of your dashboard's address once you sign in. For `a-dashboard.coinpayments.net` it is A (the default) |
| «شناسه Client ID» | The integration's Client ID |
| «کلید Client Secret» | The same integration's secret |
| «فعال» | Whether the checkout offers it |

A payment is asked only under the account it was opened with, told by «سرور حساب» and the Client ID. After you change
either, the payments opened before are not asked until the old ones are back, and are [held for
you](#a-payment-held-for-you) once the shop's asks of them end: let open payments finish first. The method has no test
mode.

How a payment goes ([every online gateway](#every-online-gateway) has the rest):

- CoinPayments is asked in US dollars ([a method that asks in another
  currency](#a-method-that-asks-in-another-currency)): a price written exactly in dollars as it is, anything else at the
  shop's rate without your markup, a cent rounded up. The bot, the mini app and the website show the order's Toman and
  the dollars; the coin's amount and its address are on CoinPayments' page.
- «💳 پرداخت» opens CoinPayments' page. It asks the customer's name and e-mail, since CoinPayments gives money back by
  e-mail alone, and gives them 60 minutes from when it is opened. **The coin must be confirmed on its network within
  those 60 minutes too**, not only sent. An invoice with nothing on it that is cancelled or deleted at CoinPayments
  closes its payment at once; one whose time ran out there closes with the shop's page.
- The customer's browser comes back to the shop and is shown [what came of it](#every-online-gateway); that visit,
  CoinPayments' notices, «🔄 بررسی پرداخت» and the scheduler each make the shop ask CoinPayments. A coin seen, or
  confirmed and not credited to you yet, is [money in, not settled yet](#every-online-gateway); only credited is paid.
- **A coin that comes too late never reaches the shop**: CoinPayments gives it back to the customer, and the order is
  not delivered. The payment is [held for you](#a-payment-held-for-you), its note saying the money goes back. The
  customer has to claim it from the e-mail CoinPayments sends them, less the network's fee, and one who gave a wrong
  e-mail never hears of it. Tell a customer who asks for their money to look at their e-mail.
- **Paid short** is your setting's to judge: the shop delivers what CoinPayments calls complete, within the shortfall
  you accept there.
- CoinPayments takes a fee of its own. The shop adds nothing to the order's sum for it and tells CoinPayments nothing
  about who pays it, so what your account there is set to holds. Look at CoinPayments' own fee page before you set your
  prices.
- **The test coin LTCT is worth nothing, and while it is on anyone can pay a real invoice with it.** The shop takes it
  for no money: a payment in LTCT alone is not delivered and closes as unpaid, with a line in the log and nothing in the
  report group; beside a real coin, the payment is held for you.
- Held as well: a payment CoinPayments completed and then refunded before the shop settled it — see in its dashboard
  whether the order's sum is still there, or only what was paid over it went back —; one completed without saying in
  which coin; one with money on it in a state the shop does not know; and an answer naming another invoice, currency or
  number of dollars.
- A wrong Client ID, secret or letter, the server's clock off, a business not verified, or the server's IP left out
  refuses the checkout. CoinPayments answers all of these alike, so the log names them all.

## Telegram Stars

«افزودن روش پرداخت» › «ستاره‌های تلگرام (Telegram Stars)»: payment in Telegram's own unit, the Star, inside the shop's
own bot. The customer pays in Telegram's payment sheet, and the order is delivered with no receipt and nobody to approve
it. There is no gateway company, no account to open and no key: the shop's bot asks for the Stars itself, and nothing is
set at `@BotFather`. The rules of [every online gateway](#every-online-gateway) hold for it, Telegram in the gateway's
place.

**Read [getting the money out](#getting-stars-out-of-telegram) before you count on it**: an owner in Iran may be unable
to.

Setting it up:

1. In [«نرخ ارز»](Exchange-Rates.md), switch «دلار آمریکا» on and see its rate accepted — a manual rate will do. Without
   a usable dollar rate the method is not offered.
2. Here: «افزودن روش پرداخت» › «ستاره‌های تلگرام (Telegram Stars)», a label, the worth of a Star, and the bounds.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)). Telegram has a most it does not publish: should it refuse a large payment, the checkout is refused, the log says so, and you lower «بیشترین مبلغ» |
| «ارزش هر ستاره به دلار» | What Telegram pays a bot's owner for one Star as they withdraw, in dollars: `0.013` (the default; 1000 Stars are $13). From 0.001 to 0.1, six decimals at most. The list shows it («هر ستاره ۰٫۰۱۳ دلار به نرخ «نرخ ارز»») |
| «فعال» | Whether the checkout offers it |

**The Star's price** in Toman is that worth times the shop's rate of «دلار آمریکا», without your markup, and an order is
asked in whole Stars, rounded up. With the dollar at 100,000 Toman a Star is 1,300 Toman, and an order of 50,000 Toman
asks 39 Stars. A plan priced in dollars is asked by its Toman too: nothing is ever priced in Stars. Write a smaller
worth to ask more Stars, for the cost of withdrawing, say; change it when Telegram changes what it pays. A customer pays
Telegram more for a Star than you get for it.

How a payment goes:

- **In the bot** the checkout has a line with the Stars, «💵 …: 39 Stars», and the pay message says «💵 مبلغ به ستاره
  تلگرام: 39 Stars». «💳 پرداخت» opens Telegram's own payment sheet. The customer pays with the Stars they have or buys
  some there.
- **In the mini app** the same sheet opens over the app, and the shop looks for the payment as it closes. On an old
  Telegram it opens as a link.
- **On the website** nothing is paid: the link opens Telegram, and the customer pays there, with a Telegram account. No
  bank card is taken by the shop on this way.
- A link is open for 60 minutes, and its number of Stars does not change meanwhile. **Anyone with a Telegram account may
  pay it**; the order is still its own customer's.
- **Telegram asks the shop before it moves any Star**, and the shop refuses what should not be paid, with nothing taken:
  a link whose time is over or whose order closed («مهلت این پرداخت تمام شده یا سفارش بسته شده است؛ در فروشگاه دوباره
  سفارش بدهید.»), an order paid already («این سفارش قبلا پرداخت شده است؛ دوباره پرداخت نکنید.»), one whose payment is
  with support or was just made («پرداخت این سفارش در حال بررسی پشتیبانی است؛ دوباره پرداخت نکنید.»), and a second payer
  within a minute of the first.
- Paid, the shop looks the payment up in the bot's own list of Star transactions, and delivers by that alone. A payment
  Telegram told the bot of and the list does not show yet is [money in, not settled yet](#every-online-gateway). A lost
  message delays nothing for long: the scheduler and «🔄 بررسی پرداخت» read the list too.
- Another number of Stars than asked is [held for you](#a-payment-held-for-you). A second payment of one order is
  neither settled nor given back: the report group's «خطاها» says so with Telegram's id of it and of the account that paid
  it («⚠️ پول دیگری روی پرداخت آنلاین تسویه‌شده»), for you to settle with whoever paid, who may not be
  the order's customer. Should Telegram's word of it never reach the shop, the group may not hear of it: the bot's Star
  transactions in Telegram show every payment.
- **`/paysupport`** — Telegram asks every bot that sells for Stars to answer this command, where a buyer goes with a
  trouble over a payment. The shop's bot answers it with «پشتیبانی», as the menu's button does. Telegram's own support
  does not help with purchases made in a bot, so these complaints are yours to answer.
- **`/terms`** — Telegram asks such a bot for this one as well, and that the buyer accept the shop's terms before
  paying. Every invoice in Stars says so, and so do the pay message in the bot and the pay screen in the mini app:
  «پرداخت یعنی پذیرش شرایط فروشگاه؛ شرایط را در ربات با /terms ببینید.» A website says it only if its developer put it
  there. The bot answers `/terms` with the text «شرایط فروشگاه», in every shop and whatever it is paid with. What it
  says at first is general: write your own terms in it, in «متن‌های ربات» ([Bot texts and
  keyboards](Bot-Texts-And-Keyboards.md)). An agent words their own.
- **Refunds.** A refund in the shop puts the money in the customer's wallet in the shop, in Toman, as for every gateway.
  The shop never gives Stars back, and has no button for it.
- **Agents' shops.** Stars paid in an agent's bot are the agent's: they reach the Telegram account that owns that bot,
  never yours. An agent adds the method in their own shop, at your dollar rate.
- **Another bot.** Payments opened by the shop's earlier bot are not asked about once you put another bot's token in:
  they are held for you once the shop's asks of them end. A new token of the same bot changes nothing.

**Telegram's own rule.** Its terms for bot developers say that sales of digital goods and services inside its apps "must
be executed exclusively through the exchange of Telegram Stars".

Watch out for:

- **Money taken back.** A buyer who gets their money back from Apple or Google has the Stars taken from your bot's
  balance, even after the service was delivered, and nobody tells the shop. Look at the bot's balance and Star
  transactions in Telegram now and then, and switch such a service off.
- **Leave Topics off** in the bot's private chat: Telegram takes 15% of the Stars of a bot that has them, and its
  payments may then be held for you.
- **Set up no Affiliate Program** for the bot: the referrer's commission may come out of each payment, and one recorded
  for fewer Stars than asked is held, not delivered.
- **After the shop moved to another domain**, or once you put another bot's token in, press «ثبت دوباره Webhook» in
  «تنظیمات پنل › ربات تلگرام». The shop does not notice a move by itself: until you press it, Telegram asks the old
  address before a payment, so unless that one still leads to the shop, a link opens and cannot be paid.
- **A bot that does not hear Telegram opens no Star payment**: another bot whose webhook is not this shop's yet, one whose
  webhook you took down («برداشتن Webhook») with no `bot:poll` running, or an agent's bot whose webhook could not be
  registered. The customer reads «این روش پرداخت الان در دسترس نیست؛ …», and the log says why; the same card's «ثبت
  Webhook», which registers every bot's, puts it right.

### Getting Stars out of Telegram

Telegram, not the shop, pays you for the Stars. By its terms for bots:

- it pays through **Fragment**, in cryptocurrency, to the Telegram account that owns the bot;
- you can withdraw from **1000 Stars** up, and a Star may have to wait up to **21 days** after it came before it can be
  withdrawn;
- it may change what a Star is worth, and Stars left unused for three years are lost;
- Fragment may be unable to pay some users, or in some countries.

**For an owner in Iran**: it is reported, not confirmed by Telegram, that Fragment asks for identity verification and
takes no Iranian phone number. Make sure you can withdraw before you count on this method. Until you do, the money of
every order paid in Stars stays in Telegram.

## Straight to your own wallet

Three methods take a coin straight to a wallet of your own, with no gateway between: [TON](#ton) (Tether or GRAM),
[TRON](#tron) (Tether or TRX) and [BNB Smart Chain](#bnb-smart-chain) (Tether). The customer sends the coin to your
address. The shop reads the network, finds the transfer by itself, and delivers the order with no receipt and nobody to
approve it.

**What this is, and what it is not:**

- There is no company in between: no account to open, no approval to wait for, and no gateway's fee. The network's fee
  is the sender's.
- **So there is also no one to call.** A coin sent to a wrong address, or on another network, cannot be called back by
  anybody, and the shop cannot return it.
- The shop knows your wallet's address alone. It can look at what comes in, and can send nothing. It never asks for a
  private key or recovery words: enter them nowhere.
- What tells the shop that money came is the network's own public record, read through a public service (toncenter,
  TronGrid, the nodes of BNB Smart Chain). While that service does not answer, the shop confirms nothing.
- A refund goes to the customer's wallet in the shop, in Toman, as every refund does; never back on the network.

**None of the three has been tried on a live network or with real money.** Each was written from what its network's
services publish, and tested against stand-ins made from that. Before customers use one, make one small payment of your
own: see the coin reach your wallet, and the order delivered. Each one's form says so before anything else.

Setting one up:

1. Have a wallet of your own on that network. **Never an exchange's deposit address**: an exchange may change it, refuse
   a small deposit, or not write a transfer between its own customers on the network at all.
2. In [«نرخ ارز»](Exchange-Rates.md), switch the coin on — «تتر», «گرام» or «ترون» — and see its rate accepted. These
   methods have no rate of their own: without it, customers are not offered them.
3. Have the shop's scheduled tasks run every minute ([Running in production](Running-In-Production.md#the-scheduler)):
   it is how transfers are found when nobody taps anything.
4. «افزودن روش پرداخت» › «واریز مستقیم روی شبکه …»: a label, your address, and the bounds. Exchanges send no less than a
   least amount of their own (for Tether usually a few), so set «کمترین مبلغ (تومان)» above it.
5. Make that small payment.

### What the customer is shown

The order is asked in the coin ([a method that asks in another currency](#a-method-that-asks-in-another-currency)): a
price written exactly in it as it is, anything else at the shop's rate without your markup. The customer sees, in the
bot, in the mini app and on the shop's page:

- the order's Toman, and until when to pay: 60 minutes;
- the coin and the network by name;
- the exact amount, and your address, each with a way to copy it;
- on TON, a comment (memo) of eight digits, which the transfer must carry;
- the address's QR code. It holds the address alone, not the amount.

**Why the amount is not round.** Every customer sends to the same address, so the amount is what tells one payment from
another. The shop adds a few digits below the last decimal it asks in, different for every payment: an order of 10
Tether may ask 10.0023. That is always less than 0.01 of a Tether or a TRX, and less than 0.0001 of a GRAM; the order is
credited at its own price.

**That exact amount must arrive**, to the last digit and on that network. Some exchanges take their fee out of the
amount, so less arrives: the message tells the customer to add the fee on top. What the customer sees on each side is
told in the [Bot guide](Bot-Guide.md#paying-with-a-coin), [Mini app](Mini-App.md#what-customers-do-in-it) and
[Website](Website.md#paying-with-a-coin).

### How a payment is found

The shop reads your wallet, for all its payments at once:

- at «فاصله پرسیدن، صفحه پرداخت باز» (3 minutes by default) while the payment's 60 minutes run, and for 30 minutes more,
  since an exchange may send some time after it is asked to;
- then at «فاصله پرسیدن، صفحه بسته» (15 minutes) for «پرسیدن پس از بسته شدن صفحه» (2 hours);
- whenever the customer taps «🔄 بررسی پرداخت», or support «استعلام از شبکه».

A transfer pays a payment by itself only when all of these hold: it is of exactly the amount asked (on TON, with no other
eight-digit comment — or it carries the payment's own and is no less than the order's price), it was made after the payment
was opened, and the network says it is final. One sent long after the payment's time must also [still be
worth the sum](#money-that-comes-late). It is then taken for that payment, and pays no other.

- **Found, not final yet**: the customer reads that their transaction was found and not to pay again. The address is
  shown no more, and paying the order again with this method opens no other payment.
- **Found, and less than the sum** (TON alone, by the payment's comment): the address is shown again, for the whole sum to
  be sent anew while the payment's time lasts ([TON](#ton)).
- **Nothing found**: about an hour and a half after it was opened, the payment closes as unpaid («مهلت پرداخت تمام شد و
  واریزی برای آن پیدا نشد»), but only once the shop has read the wallet past that time. The order stays open for the
  hours above, and the customer may pay it again.
- **The network could not be read**: the shop never says that nothing was paid. Once its hours are over it closes the
  payment with a note that it does not know, and the report group hears «⚠️ نتیجه پرداخت آنلاین از شبکه گرفته نشد». Look
  at your wallet; if the coin is there, give its hash (below).

### When it is not found by itself

A transfer of another amount — an exchange took its fee off it, say — is no payment's as far as the shop can tell. The
customer then gives the transaction's **hash** (TxID), which their wallet or exchange shows in the details of the
transfer, or a link to it in a network explorer: «🔎 ثبت هش تراکنش» under the payment in the bot, «ثبت هش تراکنش» in the
mini app, and on a website that offers it. You can give it for them on the payment ([Orders and
payments](Orders-And-Payments.md#giving-a-transactions-hash)). It is taken while the payment is neither paid nor held,
even after its time is up or its order was cancelled: five in ten minutes at the most, and a payment keeps its newest
five. One hash at a time: words with two different hashes in them name none.

The shop looks that one transaction up on the network and judges it by the same rules:

| What the hash names | What happens |
|---|---|
| A transfer that fits the payment | It is paid: the order is delivered, or, once the order closed, the money goes to the customer's wallet |
| A transfer not final yet | The shop waits for it, and the customer reads not to pay again |
| A transfer to your wallet that is nobody's amount | The payment is held for you: at once, or as soon as the shop could read the whole wallet too, since the payment's own money may be in it |
| Another payment's transfer; one made before this payment was opened; a failed one; another coin's; one to another wallet | It counts for nothing: to the customer it is as if nothing was found |
| Nothing the network knows, yet | The hash stays on the payment, and the shop goes on looking: for five minutes after it is given it asks the network again no sooner than a minute later, and after that no sooner than 20 minutes later |
| Anything, while the network does not answer | The same; the customer is told that the network does not answer now |

**The shop goes on looking with a hash for 24 hours** from the moment it was given, whatever became of the order, and
sends the customer a message if it finds the transfer. The customer is told so, and to write to support with the same
hash should they hear nothing by then. If the network answered and nothing fitted, the looking simply ends, and nobody
is told. If the network gave no answer in the whole day, the payment is held for you, still waiting or closed, and the
customer is told. If you set «پرسیدن پس از بسته شدن صفحه» above 24 hours, that hold waits until those hours end.
A hash does not keep the order open.

**A hash shows that a transfer was made, never who made it.** Every transfer to an address is public, so anyone can copy
the hash of somebody else's.

### What is held for you

The rules of [a payment held for you](#a-payment-held-for-you) hold here too. These are the cases of your own wallet:

| What came | What the shop does | What you find out |
|---|---|---|
| The payment's own transfer, sent long after its time and worth less than its sum by then ([below](#money-that-comes-late)) | Holds the payment: «واریز این پرداخت پس از پایان مهلت آن فرستاده شده و ارزش امروز آن از مبلغ پرداخت کمتر است یا فروشگاه نرخی برای آن ندارد؛ …» | What it is worth today: that is the customer's due, not the payment's sum |
| A transfer named by its hash, of an amount no payment asked — or on TON of the exact amount, with another eight-digit comment | Holds the payment: «واریزی با هشی که برای این پرداخت ثبت شده به کیف پول فروشگاه رسیده است، ولی مبلغ یا زمانش با هیچ پرداختی جور نیست و معلوم نیست واریز چه کسی است؛ …» | Whether this customer made it, and what it is worth |
| On TON, a transfer with the payment's comment, less than the order's price | Waits for a whole one until an hour and a half after the payment was opened, then holds it: «واریزی که برای این پرداخت پیدا شد با مبلغ یا زمان آن جور نیست؛ …» | Whether to give the customer what came. Parts are never added up |
| The same transfer, named on two payments | Holds both. The second one's report says so: «⛔️ همین واریز پیش‌تر پرداخت #… را هم نگه داشته است …» | Whose it is. **Give it once** |
| A transfer seen, and still not final by «مهلت پول تسویه‌نشده» (48 hours) | Holds the payment | Whether it is in your wallet now |
| A hash the network gave no answer about ([above](#when-it-is-not-found-by-itself)) | Holds the payment | Whether it is in your wallet |

The report group's «خطاها» says what was asked and what arrived, its worth today («ارزش امروز») while the shop has a rate
to go by, when, and the hash. Then:

1. Look the hash up in your wallet, or in an explorer of that network, and compare the amount with the one asked.
2. Have the customer show that they sent it: their wallet's or exchange's own page of the transfer, with its hash and
   its time.
3. If it is theirs, give them their due by hand: their wallet in the shop, or an order you make for them. If it is not,
   give nothing. The due of a transfer sent after the payment's time is [what it is worth today](#money-that-comes-late),
   when that is less than the payment's sum.
4. Press «لغو پرداخت» on the payment: it is the one thing a held payment offers. It cancels the order too, when that is
   still open.

**More money on a payment already paid** — a second transfer of its amount, or more than was asked with its comment on
TON — is not given to anyone by the shop. The report group hears of it («⚠️ پول بیشتری روی پرداخت آنلاین تسویه‌شده»): of
a whole second sum always, of small transfers four times a payment at the most, the fourth report saying that the next
small ones are not reported. Up to 1% over the sum in the transfer that paid it is not told: a customer rounds up. What
came on top is due, if it is this customer's, at [what it is worth today](#money-that-comes-late), not at the payment's
rate.

**Money that comes for a payment already held.** A customer names a wrong hash, say, the payment is held, and then their
real transfer arrives. The shop settles nothing and lifts no hold, since you may have given them their due already; it
tells the report group once for each such transfer («⚠️ واریز پرداخت نگه‌داشته‌شده رسید»), but of small ones four times a
payment at the most, as above. Look its hash up, and look at the payment again, before you give or refuse anything. One
you had cancelled comes back to «نگه داشته شده», and says why ([news of money after you cancelled
it](#a-payment-held-for-you)).

### Money that comes late

A payment's amount stays its own for 48 hours after its 60 minutes, and is given to no other customer until then. In
that time the shop looks for a late transfer by itself, about every quarter of an hour even if «فاصله پرسیدن، صفحه بسته»
is set longer — somewhat later in a shop with many wallet methods whose networks answer slowly:

- the order still open: it is paid and delivered;
- the order closed meanwhile: the money goes to the customer's wallet in the shop, and they are told.

**One sent more than 30 minutes after the 60 must still be worth the sum.** A coin may fall while a payment waits, so
such a transfer does either of these only while what was sent is worth the payment's Toman at the shop's rate at that
moment, up to 3% less being taken. That is the rate of [«نرخ ارز»](Exchange-Rates.md), without your markup. A coin that
rose settles for the sum agreed, and the shop keeps the difference. A transfer sent in time pays whenever it is found.
Otherwise the payment is [held for you](#what-is-held-for-you):

- the coin is worth less by then;
- the shop has no usable rate for it;
- a lower rate of it is [held back](Exchange-Rates.md#a-rate-held) in «نرخ ارز» for your word.

The customer's due is then what the coin is worth today: the amount that came times the coin's «نرخ خوانده‌شده» in «نرخ
ارز», or times the lower rate held back there («نرخ نگه‌داشته»); if you see no fresh rate there, its price of the day at an
exchange. The shop goes by the newest rate it has: a fall none of your sources has told it of yet is not seen. The rates
are read minutes apart, and while the sources do not answer, the last one stands for up to «حداکثر عمر نرخ»
([The rules of the rates](Exchange-Rates.md#the-rules-of-the-rates)).

**After those 48 hours a transfer is not found by itself.** It is in your wallet all the same. Its amount may be another
payment's by then, and the money may settle that one: the shop gives an amount that already came to nobody else while
another is free, but it cannot know of a transfer still to come. If it settled none, the payment is held for you once the
customer or you give its hash on it.

### The limits

- **20 unpaid amounts a customer** at one wallet and coin, over those same two days. The next one is refused: «در دو روز
  گذشته پرداخت‌های زیادی با این روش باز کرده‌اید که هنوز پولی برای آن‌ها نرسیده است. یکی از همان پرداخت‌ها را انجام دهید
  یا روش دیگری را انتخاب کنید.»
- **3,000 amounts a shop** at one wallet and coin over the two days, paid or not: about 1,500 payments a day. There are
  9,999 for all the shops that share the wallet. Past either, customers read «این روش الان پرداخت تازه‌ای نمی‌پذیرد؛ روش
  دیگری را انتخاب کنید.» Room comes back as amounts end; another wallet address gives it at once.

Watch out for:

- **One address, one installation.** Your agents' shops may use the same address as yours. But never enter it in another
  AmoBot, or any other bot, installed apart: each would find the same transfer, and one payment might deliver two
  orders. Better use the wallet for nothing else.
- **The clock of the shop's server must be right.** Running more than two minutes ahead, it opens no payment on TON or
  BNB Smart Chain; on BNB Smart Chain, more than 90 seconds behind does the same. The log says so.
- **A payment that will not open.** At every opening the shop asks the network first, so that no address is shown that
  it cannot read. No answer, and the customer reads «این روش پرداخت الان در دسترس نیست؛ …», picks another way, and the log
  says why. Whether your host reaches these services at all, your own small payment shows.
- **Another address.** After you change the method's address, payments already open are followed at the old one: keep
  that wallet. The shop checks how an address is written, not whose it is.
- **What strangers send.** Anyone may send dust to a public address. It pays nothing. Rarely, something among it cannot
  be read: the shop steps over it and says so in the log, and a payment opened before that moment, if it is not found,
  needs its hash. Many such in one read, and the log says that the network's answers may have changed and that a newer
  version of the shop may be needed: look for an update then.
- **Moving the coins.** You need a little of the network's own coin in the wallet to send Tether out of it: GRAM, TRX or
  BNB.

## TON

«افزودن روش پرداخت» › «واریز مستقیم روی شبکه TON»: Tether or GRAM [straight to your own
wallet](#straight-to-your-own-wallet) on TON. GRAM is the network's own coin, the former Toncoin. The customer reads the
network as «TON (The Open Network)».

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «آدرس کیف پول» | Your address on TON, from your wallet's Receive page: 48 characters, `UQ…` or `EQ…`. One that begins with `EQ` is kept and shown in its `UQ` form: it is the same wallet. A test network's address and a `.ton` name are refused |
| «ارز» | «تتر (USDT) روی شبکه TON» (the default) or «گرام (GRAM)، همان تون‌کوین سابق». One a method: for both, make two methods. The address may be the same |
| «کلید toncenter (اختیاری)» | The shop reads TON through toncenter. Without a key it may ask once a second, which on shared hosting you probably share with your neighbours. A free key is made in Telegram's `@toncenter` bot: Manage API Keys, for Mainnet. Kept encrypted; a blank field keeps it |
| «فعال» | Whether the checkout offers it |

What is TON's own:

- **Every payment has a comment** (memo) of eight digits, and the customer must write it on the transfer. In some
  wallets the field is called Comment. A transfer with it settles the payment as long as it is no less than the order's
  price. One without it settles only when it is of the exact amount shown. One with another eight-digit comment does not
  settle it, exact as it may be: unless that comment is another payment's, it is nobody's until its hash is given, and the
  payment is then held for you. Any other words in the comment, an exchange's own say, do not matter.
- **The whole sum in one transfer, with no trial first.** Parts are not added up. After a short one, the shop waits for
  a whole one until an hour and a half after the payment was opened, then holds the payment for you. While the payment's 60
  minutes last, the customer is asked to pay again: the bot, the mini app and the shop's page show the exact amount, the
  address and the comment once more, under a warning that what came is not the whole sum. They send the whole sum at once,
  not the rest, or write to support. Once it comes, the order is delivered, and the report group is told of the first
  transfer («⚠️ پول بیشتری روی پرداخت آنلاین تسویه‌شده»), for you to give them their due by hand. If
  toncenter does not answer meanwhile, nothing changes: the address stays, and a customer who checks is told that one who
  sent the whole sum already is not to send it again. After the 60 minutes no address is shown, and they are sent to
  support.
- **An exchange's deposit address loses money here.** On TON an exchange has one address for all its customers and tells
  them apart by a comment of its own. Your customer would write the shop's comment, and the exchange would credit
  nobody.
- The shop's page and the mini app have «باز کردن در کیف پول», which opens the customer's wallet with the transfer
  filled in. It has not been tried with a real wallet.
- The network itself is done within seconds. A hash given right after sending may take the shop up to five minutes to
  judge, and up to an hour to say that it brought nothing: what the wallet got is looked for up to an hour before and
  after that transaction.
- No payment opens while toncenter's last block is more than two minutes old.
- **A transaction too large to read.** Rarely, one in your wallet's list is larger than the shop can read; anyone may send
  one. The shop looks at those after it one by one, and steps over it once anything later has come. While it is the
  newest in the wallet the reading waits there, and no payment is called unpaid: those nobody paid close, some hours
  later, as payments the network did not answer about. Any later transfer moves the reading on, a small one of your own
  too. A hash is never said to have brought nothing where one of these is in the way, and in a long row of them a
  transfer between may be stepped over as well: its hash settles it.
- Exchanges usually send no less than 1 to 5 Tether, and some do not send Tether on this network at all.

## TRON

«افزودن روش پرداخت» › «واریز مستقیم روی شبکه ترون»: Tether (USDT-TRC20) or TRX [straight to your own
wallet](#straight-to-your-own-wallet) on TRON. The customer reads the network as «TRON (TRC20)» for Tether, and «TRON»
for TRX.

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «آدرس کیف پول» | Your address on TRON, from your wallet's Receive page: 34 characters beginning with `T`. A mistyped one is refused, and so is the address of Tether's own contract |
| «ارز» | «تتر (USDT-TRC20)» (the default) or «ترون (TRX)». One a method: for both, make two methods. The address may be the same |
| «کلید TronGrid (اختیاری)» | The shop reads TRON through TronGrid. Without a key it may ask about once a second, which on shared hosting you share with your neighbours. **Beyond a few payments a day you need one**: without it confirmations fall behind, and the bot waits some seconds at each check. Sign in at trongrid.io, make a free key, leave its security settings empty, and enter it here. Kept encrypted; a blank field keeps it |
| «فعال» | Whether the checkout offers it |

What is TRON's own:

- There is no comment: the exact amount alone tells whose a transfer is, so one that differs in the last digit is not
  found by itself.
- A transfer usually takes two to three minutes to be confirmed.
- While TronGrid's own records stand still — its newest is more than 15 minutes old —, no payment opens, and none is
  closed as unpaid.
- The customer gets no button to open a wallet: they copy the amount and the address, or scan the code.

## BNB Smart Chain

«افزودن روش پرداخت» › «واریز مستقیم روی شبکه BNB Smart Chain»: Tether (USDT-BEP20) [straight to your own
wallet](#straight-to-your-own-wallet). It takes this one coin, so its form asks for none. The customer reads the network
as «BNB Smart Chain (BEP20)».

| Field | What it is |
|---|---|
| «نام روش» | What the checkout's button says |
| «کمترین مبلغ (تومان)» / «بیشترین مبلغ (تومان)» | The amounts it is offered for ([above](#the-least-and-most-amount)) |
| «آدرس کیف پول» | Your address, from your wallet's Receive page and not from a list of transactions: `0x` and 40 digits and letters. It is kept and shown in small letters: the same address. A mistyped one is refused where its capitals tell, and so is the address of Tether's own contract |
| «آدرس نود اختصاصی (اختیاری)» | In the main shop's form alone: a node of your own (below) |
| «فعال» | Whether the checkout offers it |

What is BNB Smart Chain's own:

- There is no key: the shop reads the network from public nodes, and has each transfer borne out by a node of BNB Chain
  itself.
- There is no comment: the exact amount alone tells whose a transfer is.
- **The scheduler must not stop for long.** The public nodes list only about the last hour's transfers. Should the
  shop's tasks not run for more than an hour, it does not find that time's transfers by itself: those customers give
  their hash. The shop does not call their payments unpaid.
- **That nothing came is one node's word.** A transfer settles a payment only once a node of BNB Chain bears it out, but
  a list with nothing in it comes from the one public node that gave it. Should that node leave a transfer out, the
  payment closes as unpaid; its hash still settles it.
- **The same address is yours on other networks too** (Ethereum, Polygon), but the shop sees BNB Smart Chain alone.
  Tether sent to it on another one is not found: it is yours to settle.
- Exchanges usually send no less than 5 Tether on this network.

**A node of your own** («آدرس نود اختصاصی (اختیاری)») is for a host that does not reach the public nodes, or a busy
shop. Get a **BSC Mainnet** address from a service such as NodeReal: it begins with `https://`, and must answer
`eth_getLogs` for 4,000 blocks a request. Your key is part of the address, so it is kept encrypted. What it changes:

- payments are opened by this node alone, and the wallet is read from it first, from the public nodes while it fails;
- whenever neither of the two BNB Chain nodes the shop asks answers, **it settles payments on this node's word alone**,
  and says so in the log. Enter only the address of a service you trust;
- it is not tried when you save. While it is wrong, no customer can pay with this method: make a small payment of your
  own right after.

Only you may set it. An agent's form has no such field, and their payments are read from the public nodes.

## The list

- **▲▼** — the order of the checkout's buttons.
- **«جزئیات»** — for a card method, its cards: each masked with its holder and bank, the groups it is shown to alone (a
  badge each — [cards for some customer groups](#cards-for-some-customer-groups)), «(خاموش)» when switched off, and what
  it took today against its cap («امروز ۲۵۰٬۰۰۰ تومان از ۳۰۰٬۰۰۰ تومان»; «پر شده» once full); under them, the review
  window when there is one, and the amounts it is offered for. For an online method: «پرداخت در صفحه CubePay، بدون رسید
  و با تایید خود درگاه» (with its own gateway's name; for Telegram Stars «پرداخت در خود تلگرام، بدون رسید و با تایید
  تلگرام», and for a method straight to your wallet «واریز به کیف پول خود شما، بدون رسید و با تایید شبکه»), and its
  summary — the fee passed on, the test mode, the dollar's rate, a Star's worth, the destination card or the coin, or
  the coin and your wallet's address with its middle left out.
- **«نوع»** — «تسویه آنی» (the wallet), «تایید دستی» (a card), «درگاه آنلاین» (any online gateway), or «درایور نصب
  نیست» for a method of a kind this installation no longer has. No checkout offers that one, switched on or not («به
  مشتری پیشنهاد نمی‌شود؛ درایورش نصب نیست.»), and it can only be switched off or deleted — its second line
  «فقط خاموش یا حذف می‌شود.», once off «دوباره روشن نمی‌شود.» ([below](#a-method-no-longer-installed)).
- **«پرداخت‌ها»** — how many payments were made with it, of any state.
- **«فعال»** — the switch, at once. Switched off, a method leaves the next checkout — but its allow list's, which the
  row says («خاموش · برای ۳ مشتری لیست سفید روشن») —; a customer who already has its card may still send the receipt.
- Under a method's name, its [rules](#who-may-use-a-method) on one line: «فقط برای حساب‌های بالای ۳۰ روز · ۲ در لیست
  سفید · ۱ در لیست سیاه».

## Editing and deleting

A method's label, bounds, note, window and cards can be edited at any time; the wallet's label, bounds and switch too
(its name in the list opens its form). A card a payment was shown keeps its number — the record of where that money
went — and is never removed: to change a card, add the new one and switch the old one off. A card no payment was shown
can be changed or removed (left out of the list) freely.

A method is deleted only while it has no payment at all: once a customer **picked** it at a checkout — even an order
never paid and long expired —, it is kept for the history, and switching it off is the way to retire it. Its cards go
with it. The wallet is never deleted.

## A method no longer installed

A method whose driver this installation no longer has — its gateway taken out of AmoBot — stays in «روش‌های پرداخت»,
its «نوع» «درایور نصب نیست» ([the list](#the-list)):

- No checkout offers it, switched on or not, whatever its [allow list](#who-may-use-a-method) says.
- Its form is not saved again («درایور این روش نصب نیست؛ فقط می‌شود آن را خاموش یا حذف کرد.»): switch it off, or delete
  it while it has no payment ([above](#editing-and-deleting)).
- Its switch only switches it off: once off it stays off; the list holds its switch and says «دوباره روشن نمی‌شود.», and
  the bot's «⚙️ مدیریت» offers it no «▶️ روشن کردن».
- The shop no longer asks its gateway about its payments. A payment still waiting on it keeps its order at most
  «مهلت پول تسویه‌نشده» (48 hours by default: [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule)) after
  its page closed; then the order expires as any unpaid one does.
- A customer's «🔄 بررسی پرداخت», or support's «استعلام از درگاه» on the payments screen, on a payment still waiting on
  it [holds it for support](#a-payment-held-for-you), since nothing can ask its gateway now: check it at the gateway
  itself, if you still can, and settle it with the customer.

## A random sum on card-to-card top-ups

«تنظیمات ربات › کیف پول» › «مبلغ تصادفی افزوده به شارژ کارت به کارت (تومان)» (0: off, up to 9,999): a wallet top-up
paid by card asks 1 to that many Toman more, at random. The sum is one no other waiting payment to the same card asks,
and never past the method's «بیشترین مبلغ» (a top-up of the method's most asks nothing more). So every transfer is a
different amount, and its receipt is told apart at a glance.

- The customer is shown, and pays, the whole sum («لطفا مبلغ ۱۰۰٬۰۳۷ تومان را … واریز کنید»), and the whole sum is
  credited to their wallet once approved — as a refund takes the whole sum back out.
- The order keeps the amount asked for (100,000): the same top-up asked again finds it, with its payment's sum.
- Purchases, renewals and extras are paid at their price.
- While card payments go to support's private chat, a top-up still asks its few Toman more — a sum no other waiting
  payment there asks —, so support tells the receipts sent to their chat apart the same way. Should the shop show
  cards again before it is paid, the customer tapping the method again is shown a card and keeps the same sum — unless
  another waiting payment to that card asks it: then it gets a fresh sum of its own.

## Watch out for

- **Labels are not checked for duplicates**, nor a card's number across methods: give each method a label a customer
  can tell apart.
- **A daily cap is a guard, not a bank's limit**: it counts what the shop asked for on the card today — by the day each
  payment was made, so one made before midnight and paid after it counts for the day before —, not what the bank
  received.
- **CubePay, Zarinpal, AtlasPay, AbanGateway, AqayePardakht, Variza, Bluepal, Rialit, Rikhtam's crypto payments,
  NOWPayments, Zibal, NextPay, BitPay.ir, Vandar, PayPing, PayStar, OxaPay, Crypto Pay, CoinPayments and Telegram Stars
  are the online gateways so far**, and TON, TRON and BNB Smart Chain the networks a coin is taken on [straight to your
  own wallet](#straight-to-your-own-wallet) ([Roadmap](Roadmap.md)); another way to pay is a driver
  ([Drivers](Drivers.md#a-payment-gateway)).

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

A gateway may take its payments in another currency than Toman: NOWPayments asks in US dollars ([below](#nowpayments));
every other method asks in Toman. The order and its payment stay in Toman, and so do the method's least and most amount,
judged on the order's Toman. Such a method:

- **Asks a price written exactly in its currency as it is** — a plan priced in dollars, a plan's fixed dollar price
  («قیمت ثابت ارزی», [Plans](Plans.md#fixed-prices-in-other-currencies)), an extras list or the builder priced in
  dollars —, after the order's discounts, which take the same share: a plan of 5.00 dollars at a 20% sale asks 4.00. A
  price in Tether is no dollars: it is converted.
- **Converts anything else** — a Toman price, a Tether one, a wallet top-up, an agent's traffic — at the currency's
  rate: the method's own, if it has one, else the shop's in [«نرخ ارز»](Exchange-Rates.md) **without your markup** (the
  markup raises prices, never lowers what a payment asks), rounded up to the currency's decimals — a 123,456-Toman order
  at 100,000 Toman a dollar asks 1.24.
- **Is offered while it can ask** — while its currency's rate is usable, or while it has a rate of its own. Otherwise it
  is left off the checkout ([Exchange rates](Exchange-Rates.md#while-a-currency-cannot-be-used)); tapped on a checkout
  drawn before, it says ««…» به دلار آمریکا پرداخت می‌شود و نرخ آن فعلا در دسترس نیست؛ روش دیگری انتخاب کنید.».
- **Says what it asks before the customer pays** — on the checkout beside it (in the bot a line under the checkout,
  «💵 NOWPayments: 5.00 USD»; at the end of its row in the mini app), and on its pay page
  ([Bot guide](Bot-Guide.md#paying-online), [Mini app](Mini-App.md#what-customers-do-in-it)). A converted sum follows
  the rate until the payment is made: should the rate move between the checkout and the tap, the pay page says the sum
  then asked. Once the gateway's page is open, its sum stays.

The payment keeps what it asked — the sum, the currency and the rate — and **what it was worth in Toman**: the sum at
that rate, never more than the order's Toman. Refunds, a late payment's money to the wallet, cashback, a referrer's
commission and the shop's takings count that worth ([Orders and payments](Orders-And-Payments.md#a-payment-in-another-currency)).

## Every online gateway

The online gateways are CubePay, Zarinpal, AtlasPay, AbanGateway, AqayePardakht, Variza, Bluepal, Rialit,
Rikhtam's crypto payments, NOWPayments, Zibal, NextPay, BitPay.ir, Vandar and PayPing — each below. The customer pays on the gateway's page (or to the card it gives to show), the
gateway confirms it, and the order is delivered with no receipt and nobody to approve it. What follows holds for each of
them.

**Try each one with a small real payment before your customers do.** How the shop judges a gateway's answers follows what
the gateway publishes of its API and is tested against stand-ins of it, not against live services, so a gateway may
answer something its documentation does not say. The shop is careful then: what it does not understand delivers nothing —
it asks again, or the payment is [held for you](#a-payment-held-for-you). Pay an order of your own, see it delivered,
then refund it.

**Its notes.** The method's form lists the gateway's notes under its fields — when you add the method and when you edit
it: what the gateway needs of the shop (an address on `https://`, a domain registered with it), how long its page takes
money, its least and most amount, and, for Variza and Rialit, the webhook address to give it (NOWPayments' address, which
the shop gives it with each invoice, too).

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
or live — than its method is in now, or, for Zarinpal, Zibal and BitPay.ir, under a merchant code or key changed since: a new one
opens.

**The gateway's word, never a call's.** A gateway may call the shop's address the moment it confirms a payment. The shop
never takes the call as proof: it asks the gateway itself, then delivers the order and tells the customer — once,
however many times it is told. Calls about one payment make it ask six times a minute at most; a call past that is
answered with what the shop already knows. Rialit's webhook, which nothing signs, and Rikhtam's word that a crypto
invoice was paid are such calls too: each only names a payment for the shop to ask about. NOWPayments' notice is
believed only signed with your IPN secret, and only that far: it names which of NOWPayments' payments the shop asks
about ([below](#nowpayments)). A payment opened in a gateway's test mode (Zarinpal's sandbox, Zibal's test account,
AbanGateway's or BitPay's test key, AqayePardakht's `sandbox` pin) is never asked once its method is live: it is closed
at once, its note «در حالت آزمایشی باز شده بود» — no money moved on it, and a test service's "paid" would deliver its
order for nothing. The shop also asks:

- when the customer taps «🔄 بررسی پرداخت» (a website can ask too);
- when support presses «استعلام از درگاه» on the payments screen;
- by itself: every few minutes while a page is open — for NextPay, PayPing and Vandar, until the time they give the shop
  to verify a payment has passed too (below) —, then every quarter of an hour for two hours after that — the
  defaults of [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule); a
  payment failed or cancelled meanwhile too. Each run asks those still at the first pace first, and keeps two of its ten
  asks for the others. So a lost call delays nothing for long (with the cron or the poller
  running: [Running in production](Running-In-Production.md#the-scheduler)) — but for
  [BitPay.ir](#bitpayir), which can be asked only with what the customer's return brings (below).

**Gateways that hand the money back.** NextPay and PayPing give the customer's money back when the shop has not verified
a payment within 10 minutes, Vandar after 20 minutes — counted from when the payment was opened or from when the
customer reached the bank's page: its documentation says both. The shop verifies the moment the customer comes back; for
one who does not, the scheduler asks at «بررسی پرداخت‌های آنلاین»'s «فاصله پرسیدن، صفحه پرداخت باز» not only while the
page is open but until that window has passed for a payment made in the page's last moment: 12 minutes past the page's
end for NextPay and PayPing, 42 minutes after the payment was opened for Vandar. So keep «فاصله پرسیدن، صفحه پرداخت باز»
at a few minutes (3 by default) — «فاصله پرسیدن، صفحه بسته» starts only once that window is over —, and keep the cron or
the poller running ([«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule)). The hours the shop still asks
after a page closed, and those its order is kept, count from the window's end too. Money a gateway handed back never
reached you: the payment closes, and the customer pays again — but one the gateway had said money came in on, or one
paid another amount than asked that the shop therefore never verified, is [held for you](#a-payment-held-for-you) with a
note saying the gateway gives the money back.

**A gateway asked only with what the customer's return brings.** BitPay.ir answers about a payment only by the
transaction id it writes in the address it sends the customer back to, and cannot look a payment up by the shop's id.
The shop keeps what each return names on the payment — the newest five ids; a newer one takes the oldest one's place,
which is asked about once more as it goes, and a return to a payment already paid answers paid — then «🔄 بررسی پرداخت»,
support's «استعلام از درگاه» and the scheduler ask with it too. An id a return named, or support gave, that nothing will
ask about again — dropped while the shop's asks are held back, not kept, or its gateway out of reach as it was asked
once more — is named in the log and in the report group's «خطاها» («⚠️ شماره تراکنش پرداخت آنلاین از درگاه پرسیده نشد»,
saying where the id came from; three times a payment a day at most), for support to give by hand («ثبت شماره تراکنش»). A
customer who pays and closes BitPay's page without coming back leaves the shop nothing to ask with, and the shop never
takes that for "not paid": while the page is open, «🔄 بررسی پرداخت» says the gateway was not asked; once it closed, the
payment fails with a note of its own — «مهلت پرداخت در درگاه تمام شد و بازگشتی از صفحه درگاه به فروشگاه نرسید؛ این درگاه
بدون شماره تراکنشی که در بازگشت می‌دهد استعلام نمی‌شود. اگر پرداخت انجام شده است، پشتیبانی آن را در پنل درگاه بررسی و
ثبت می‌کند» —, and the customer is told to write to support rather than pay again. Support reads the transaction id in
BitPay's panel and gives it with «ثبت شماره تراکنش» ([BitPay.ir](#bitpayir)). PayPing's return names what its verify
takes too: the shop keeps it and verifies with it first, and asks PayPing's report for a customer who never comes back.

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
hours after its page closed (by default, «پرسیدن پس از بسته شدن صفحه»; for NextPay, PayPing and Vandar, after their
window above), the shop stops asking about it. **Until then its
order is kept**: an order whose page still takes money, or whose page the shop still asks its gateway about once it
closed — within those hours, and a payment still waiting after that until the shop's last ask closes it —, never
expires, not by «مهلت سفارش پرداخت‌نشده»
nor by a discount code's hold — keeping what it holds meanwhile, a code's use among them —, so money the gateway
confirms late still delivers it instead of going to the wallet. An
online order may so outlive a short «مهلت سفارش پرداخت‌نشده» by its page's time and those hours; a card-to-card order
follows the setting alone.

**Money in, not settled yet.** A gateway may say money came in on a payment it has not settled yet: AtlasPay with a
receipt in review, or an underpayment whose rest the customer said they would pay; AbanGateway with an invoice split
into parts and paid in part; NOWPayments with a coin being confirmed, or on its way to you; PayPing with a paid payment
it is still confirming. The shop does not give
up on such a payment: it asks every quarter of an hour until 48 hours after its page closed (by default; for PayPing,
after its window above), and settles it
as soon as the gateway does. Meanwhile its order never expires — not by a discount code's hold nor by the unpaid limit
—, so a payment settled late delivers it. Still unsettled then, the payment is [held for you](#a-payment-held-for-you).
Should the gateway close it unsettled before — AtlasPay rejecting the receipt, AbanGateway's invoice paid in part
expiring —, it is held for you at once: money may have left the customer's account.

**No money is lost.** Money a gateway takes for an order that is no longer waiting — paid another way, cancelled, or
expired, its page asked about no more — goes to the customer's wallet («پرداخت آنلاین #… پس از بسته شدن سفارش #…»); a
page paid late while its order is still kept pays the order. The customer
and the report group's «شارژ کیف پول» are told
([Orders and payments](Orders-And-Payments.md#money-that-came-after-its-order-closed)). A refund works as a card's does:
a service's money goes to the customer's wallet, a top-up comes back out of it.

**A gateway that will not open a page** — out of reach, a secret it does not take, an account not ready — refuses the
checkout. The customer reads «درگاه پرداخت الان در دسترس نیست؛ …» and picks another way, the order is left open, and the
log says what the gateway said, your key masked in it. A gateway that cannot be asked about a payment — out of reach, or
answering a server's error or a page that is not its own — changes nothing: the customer is told to
try again a little later («درگاه الان جواب نمی‌دهد؛ …»), and the scheduler asks again. A payment opened under a
[Zarinpal](#zarinpal) or [Zibal](#zibal) merchant code or [BitPay.ir](#bitpayir) key changed since is not asked at all: the customer reads that
the shop does not get its result from the gateway by itself, and, should they have paid, not to pay again but to write
to support («فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد؛ …»; in the bot a text you may reword, «پرداخت با کد
قبلی درگاه»), and it is [held for you](#a-payment-held-for-you) once the shop's asks of it end — unless its gateway had
already said, under the code or key it was opened with, that it was not paid.

**The page a customer comes back to.** Zarinpal, AbanGateway, AqayePardakht, Variza, Bluepal, NOWPayments, Zibal,
NextPay, BitPay.ir, Vandar and PayPing — and
Rikhtam's crypto payments, on a shop whose address begins with `https://` — send the customer's browser back to the
shop's address, by a link or by a form their page posts (Rialit sends no one back: the customer returns to the bot or
the website themselves). That visit, too, only makes the shop ask the gateway (or, for Variza, read what its webhook
said; for BitPay.ir and PayPing, keep the id it names and ask with it). The browser is shown a small page of what came
of it, under the shop's name:

- «✅ پرداخت شما تایید شد» — the order paid; or «💰 مبلغ به کیف پول شما اضافه شد» — money that came once its order had
  closed, in their wallet;
- «⏳ پرداخت شما هنوز تایید نشده است» — nothing yet: once paid it is confirmed by itself within minutes; or, for BitPay.ir
  and a return that named no transaction of the payment's, that this gateway does not tell the shop by itself: should
  they have paid, they message support with the order's number; or, for a payment opened under a merchant code or key
  changed since, that the shop does not get its result from the gateway by itself: should they have paid, not to pay
  again — support checks it at the gateway;
- «❌ پرداخت انجام نشد» — not paid: should money have left their account, they message support with the order's
  number;
- «🎧 پرداخت شما به بررسی پشتیبانی رسید» — [held for support](#a-payment-held-for-you): not to pay again; or «↩️ مبلغ
  پرداخت به حساب شما برمی‌گردد» for one its gateway never verified and gives the money back;
- «⏳ نتیجه پرداخت هنوز معلوم نیست» — the gateway not answering now: it is asked again by itself;
- «🔄 صفحه تازه‌ای برای این سفارش باز شد» — the old «💳 پرداخت» of a payment whose page opens once ([Vandar](#vandar)),
  replaced by a new one: they pay from the new message; paid on the old page, it is settled once the gateway confirms
  it, and the gateway gives the money back if it does not.

A customer with a Telegram account gets «بازگشت به ربات» under it, and is told the result comes in the bot (or, had they
bought on the website, to go back there). A customer of the website alone is never told of the bot: the page says to
look at their account on the shop's site.

**A gateway that did not answer to the end.** When the shop's last ask gets no answer it can read — the gateway out of
reach, its key expired or refused, a state the shop does not know —, the payment is closed all the same and the customer
may pay again, but nobody says it was not paid. Its note reads «مهلت پرداخت در درگاه تمام شد و درگاه جواب نداد؛ معلوم
نیست پرداخت انجام شده است یا نه. اگر انجام شده است، پشتیبانی آن را در پنل درگاه بررسی و ثبت می‌کند», and the report group's
«خطاها» hears of it («⚠️ درگاه نتیجه پرداخت آنلاین را نگفت») with what went wrong — the first five of a method
a day; the rest have the note alone. Look it up in the gateway's panel: if it was paid, «استعلام از درگاه» settles it once
the gateway answers. A PayPing token without the read permission brings this for every page left unpaid
([PayPing](#payping)).

### A payment held for you

A payment the shop cannot take at its gateway's word is **held for support**: one its gateway confirmed for another
order or amount (an underpayment AtlasPay accepted, among them), one paid another amount than asked that the gateway
would not verify — or whose verify answered a code that does not say —, one on which the gateway kept money unsettled
for 48 hours (by default: [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule)), one the gateway closed or
gave back after it said money had come in on it (above), one whose gateway's signed notices named payments of its own
the shop could not follow up — more than it follows, or still unanswered by then ([NOWPayments](#nowpayments)) —, one
whose customer's returns named transactions the gateway still could not answer about by then ([BitPay.ir](#bitpayir)
after a key change), one opened under a [Zarinpal](#zarinpal) or [Zibal](#zibal) merchant code or BitPay.ir key changed since that the shop could
not ask about while asking it — whatever became of it meanwhile: waiting, failed, or cancelled as its order was paid on
a new page —, once its late hours passed (a failed or cancelled one only within a day of that; never one its gateway had
said was not paid under the code or key it was opened with — closed «مهلت پرداخت در درگاه تمام شد», or cancelled already
(its order paid on another page) when it said so —, nor one closed as opened in test mode), and one still waiting on a
gateway no longer installed, once it is asked about ([below](#a-method-no-longer-installed)). The payments screen's note
says which, and whether the gateway confirmed it:

- «درگاه این پرداخت را با سفارش یا مبلغ دیگری تایید کرد؛ پشتیبانی باید آن را در درگاه بررسی کند» — the gateway confirmed
  it: the money is at the gateway, for another order or amount;
- «درگاه این پرداخت را تایید نکرد و پولش را به مشتری برمی‌گرداند؛ پشتیبانی نباید آن را دستی تایید کند» — never verified,
  and the gateway gives the money back to the payer (Vandar paid another amount than asked, NextPay's or PayPing's
  another amount, PayPing giving back a payment it had said was being confirmed): nothing of it is yours to deliver;
- «درگاه این پرداخت را تایید نکرد یا روشن نگفت که تایید کرده است؛ پشتیبانی تا پولش را در پنل درگاه نبیند نباید آن را
  دستی تایید کند» — the shop never verified it, or the gateway would not say whether it had (Zarinpal, AqayePardakht and
  Zibal paid another amount, NextPay's «done before» and «repeated», a Zarinpal, Zibal or BitPay.ir payment opened under a
  merchant code or key changed since, as above): its panel shows what came of the money.

Whatever its note:

- The shop asks its gateway about it no more; the log says what the gateway said.
- The report group's «خطاها» hears of it once: the customer, the order, the method, the gateway's id for it and why
  ([Report group](Telegram-Group.md#the-topics)) — for one opened under a merchant code or key changed since, whether
  still waiting or not, that the shop never asks the gateway about it with that code or key and the customer may have
  paid with it: look it up in the gateway's panel under the old one.
- While it still waits — pending, or failed with its page —, its order never expires by itself and is paid no other
  way: its page is no longer offered, and paying the order again — by any method — pays nothing, so the customer never
  pays twice.
- The customer who asks about it or pays its order again is sent to support. The bot says «پرداخت شما برای بررسی به
  پشتیبانی رسید؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.» (a text you may reword) with «💬 پیام به
  پشتیبانی». The website and the page a gateway sends them back to say the same, naming the order («پرداخت سفارش #… برای
  بررسی به پشتیبانی رسیده است؛ …»); the website also shows it as the payment's note. One its gateway never verified and
  gives the money back (the second note above) is told so in place of «دوباره پرداخت نکنید» — «درگاه این پرداخت را تایید
  نکرد و مبلغ آن را به حساب شما برمی‌گرداند؛ …», in the bot a text of its own you may reword («پرداخت آنلاین برگشتی»),
  on the website and the page a gateway sends them back to under «↩️ مبلغ پرداخت به حساب شما برمی‌گردد».
- The payments screen marks it and says why
  ([Orders and payments](Orders-And-Payments.md#a-payment-held-for-support)): check it at the gateway and settle it with
  the customer yourself — only «لغو پرداخت» is offered for it. Cancelled, it holds nothing more: the customer's check
  answers as for any closed page.

**Held after its order closed.** A gateway's answer may hold a payment whose order had closed already — dropped unpaid
in time, or paid another way — and was cancelled with it: an underpayment AtlasPay accepts late, say. Nothing else would
tell anyone the money arrived, so:

- it is listed with the held payments — the tab «نگه داشته شده», the dashboard's count — until you decide it, and the
  report group's note says its order had closed;
- the customer is told at once that their payment reached support's review: «🎧 پرداخت شما برای سفارش #… بعد از بسته شدن
  سفارش، برای بررسی به پشتیبانی رسید؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.» (a bot text, «پرداخت در
  بررسی پشتیبانی پس از بسته شدن سفارش»), with the way to support's chat, and on the website as a notice;
- check it at the gateway and give the customer what is theirs by hand — their wallet, or an order you make for them —,
  then press «لغو پرداخت»: on such a payment it cancels and moves nothing and tells nobody — your name and note go on
  it («پرداخت #… تسویه‌شده ثبت شود؟», «ثبت تسویه», «تسویه‌شده ثبت شد») and it leaves the held list.

One the gateway gives the money back on (the second note above) is listed the same way, but the customer is told
nothing — no money of theirs reached the shop —, and the report group's line says the gateway is giving the money back:
check it in the gateway's panel, then press «لغو پرداخت».

So is one opened under a merchant code or key changed since, cancelled with its order (paid on a new page, say) and held
as the shop's asks of it end: it may have been paid without anyone knowing, but its customer is told nothing unprompted
— most never paid that page. The report group's line says its order had closed, that the shop never asks the gateway
about it with that code or key and the customer may have paid with it: look it up in the gateway's panel under the old
one, give the customer what is theirs by hand should it have been paid, then press «لغو پرداخت».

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
- A payment the bank refused, or the customer cancelled, fails at once; one paid another amount than asked, which
  Zarinpal will not verify, is [held for you](#a-payment-held-for-you), its note saying the gateway did not confirm it.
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
  the page above it. A split invoice paid in part is [money in, not settled yet](#every-online-gateway): waited for, up
  to 48 hours (by default) after its page closed, AbanGateway giving it more time.
- An invoice that expired or was cancelled fails its payment, and the customer starts again — but one paid in part is
  [held for you](#a-payment-held-for-you) at once.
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
| «ارز پرداخت» | «انتخاب مشتری در صفحه ریختم» (the default): the customer picks the coin on Rikhtam's page; or one coin — «گرم (GRAM)», «تتر روی شبکه TON», «تتر روی شبکه ترون (TRC20)» or «ترون (TRX)». The list shows it («ارز: تتر روی شبکه TON») |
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
  is waited for while the page takes money; cancelled, refused by the bank, refunded or reversed closes the payment. One
  Zibal says was paid another amount than asked is [held for you](#a-payment-held-for-you), never verified — its note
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
  new message — and that one paid on the old page is settled once Vandar confirms it, its money given back if not.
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
  the log: the token binds the payment. Expired or failed closes the payment at once, and the customer pays again on a new page; not paid yet is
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
  and so does given back — but one PayPing had said it was confirming is held for you, its note saying the money goes
  back to the customer. One paid another amount, which PayPing will not verify, is [held for you](#a-payment-held-for-you)
  the same way, PayPing giving the money back; one verified for another amount or order, and one PayPing calls verified
  that its verify then refuses, are held as confirmed. «Verified before» is taken only with an amount — the verify's, or
  else the report's — that is the payment's. The payment's reference is PayPing's payment code, then the paid try's
  reference once paid.
- A token wrong, expired or without the payment permissions, the shop server's IP not among the token's allowed IPs,
  the shop's address off the business's domain, a business blocked or with no active gateway, a test token past its
  limits, or an amount above PayPing's refuses the checkout; the log says what PayPing said and what it means.

## The list

- **▲▼** — the order of the checkout's buttons.
- **«جزئیات»** — for a card method, its cards: each masked with its holder and bank, the groups it is shown to alone (a
  badge each — [cards for some customer groups](#cards-for-some-customer-groups)), «(خاموش)» when switched off, and
  what it took today against its cap («امروز ۲۵۰٬۰۰۰ تومان از ۳۰۰٬۰۰۰ تومان»; «پر شده» once full); under them, the
  review window when there is one, and the amounts it is offered for. For an online method: «پرداخت در صفحه CubePay،
  بدون رسید و با تایید خود درگاه» (with its own gateway's name), and its summary — the fee passed on, the test mode,
  the dollar's rate, the destination card or the coin.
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
  NOWPayments, Zibal, NextPay, BitPay.ir, Vandar and PayPing are the online gateways so far** ([Roadmap](Roadmap.md));
  another way to pay is a driver ([Drivers](Drivers.md#a-payment-gateway)).

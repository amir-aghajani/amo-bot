[فارسی](fa/Customers.md)

# Customers

«فروش › کاربران», in both panels: the shop's customers, their groups, and each customer's own page.

A customer is one account in one shop, whichever way they came in: the bot (their Telegram account) or the shop's
website (an email, a Google account, or Telegram there too). One person who talks to two bots is two customers. A
customer who signed up on the website alone has no Telegram account: they are shown by their email, the bot cannot write
to them, and the shop's notices reach them by email — when the shop's email goes out — and on their website.

## The list

«کاربران» lists everyone who ever started the bot or signed up on the website, newest first; sort it by «کیف پول»,
«سرویس‌ها» (running), «سفارش‌ها», «آخرین بازدید» or «عضویت» from their headers, where the screen shows them.

- **The search** finds a first or a last name (each on its own — not «first last» together), a handle with or without
  `@`, a piece of an email, an exact Telegram id, a phone number (4 digits or more, as kept — «+98912…» — or as
  dialled — «0912…», «0098912…» —, spaces or dashes between allowed) or a customer's number; `#12` is customer 12 alone.
- **Filters**: «وضعیت» (active or banned), «نقش» — «مدیران ربات» or «مشتری‌ها» —, once you have groups, «گروه», and,
  once the shop has loyalty tiers, «سطح وفاداری»: «همه», a tier, or «بدون سطح» ([below](#loyalty-tiers-in-the-list)).
- **A row**: the name — a link to the customer's page —, and under it their @handle («بدون نام کاربری» without one), or
  a website customer's email. A customer without a name — Telegram gives none, or one of invisible characters only — is
  shown by their @handle, with their Telegram id under it, and as «بدون نام» when they have no handle either. Then their
  number, Telegram id and phone, the wallet («… تومان بدهی» in red for a debt), «n فعال از m» services, orders, groups,
  their loyalty tier, status, when they were last seen (in the bot or on the website) and when they joined. A bot admin
  carries «مدیر».

**The columns** are those the screen has room for:

| Screen | Columns |
|---|---|
| A phone | The name (its status under it), «کیف پول» and ⋮ |
| A phone held sideways (640px and wider) | Those, with «شناسه تلگرام» and «سرویس‌ها» |
| A tablet (768px and wider) | The name, «کیف پول», «سرویس‌ها», «وضعیت» and ⋮ |
| A computer (1280px and wider) | Those, with «شناسه تلگرام», «موبایل», «سفارش‌ها», «گروه‌ها», «سطح وفاداری» (in a shop with tiers), «آخرین بازدید» and «عضویت» |
| The widest screens (1536px and wider) | All of them, with the customer's number («شماره») too |

The row's menu (⋮):

- **«گفتگو در تلگرام»** — opens a chat with them in Telegram (not for a customer without Telegram).
- **«ارسال پیام»** — a message from support, sent by the shop's bot ([Writing to a customer](#writing-to-a-customer)).
- **«کیف پول»** — [the wallet](#the-wallet).
- **«گروه‌ها»** — tick the groups they are in ([groups](#groups)).
- **«مدیر ربات کردن» / «برداشتن مدیریت ربات»** — the bot's admin role, asked first; making an admin says what the role
  hands over in this shop, as the «مدیر» mark beside an admin's name does ([the bot's admins](#the-bots-admins)).
- **«مسدود کردن» / «رفع مسدودی»** — a ban, asked first; lifting it is at once.

### Loyalty tiers in the list

«سطح وفاداری» is the tier a customer stands on now, as the card of the same name on their page says
([Loyalty tiers](Loyalty-Cashback-And-Draws.md#loyalty-tiers)): the highest whose threshold what they spent reached.
The filter shows a tier's customers, or with «بدون سطح» those on none — a dash in the column:

- a customer whose spending is below the lowest tier's threshold;
- an agent, or a customer of a «همکار» group, while «همکارها فقط با قیمت همکاری بخرند» is on — they go without the
  customers' perks, a tier among them ([Discounts](Discounts.md#agents-and-colleagues)). The column's ⓘ says so: «تا
  وقتی «همکارها فقط با قیمت همکاری بخرند» روشن است، نماینده‌ها و کاربرهای گروه‌های «همکار» سطحی ندارند.» (in an
  agent's shop, which has no agents, «کاربرهای گروه‌های «همکار»» alone);
- everyone, in a shop without tiers — which shows neither the column nor the filter, but for a list still narrowed by
  a tier (its address kept from before, say).

A tier deleted while it narrows the list stays in the filter as «سطح حذف‌شده», and finds nobody. The tiers page counts
each tier's customers by the same rule. The filter counts in the list's total as the others do, and joins them: a
group's customers on one tier, say.

## Banning

A banned customer gets one answer from the bot to whatever they send — «حساب شما مسدود شده است…», a text you may
reword —, and the shop's website refuses them (their sessions stay, and work again once the ban is lifted). Their
services keep running, but they get no automatic renewal and no reminders, no broadcast, earn no referral commission and
bring no referral. **They are not told** they were banned, nor when it is lifted. A ban in the main bot does not stop
an agent's own bot or panel: to end an agency, see [Agency](Agency.md).

The shop's admins may ban and unban from its website too — a customer, never an admin nor an agent: their accounts —
a ban, the groups, two-factor sign-in, the devices — are changed from the panel or the bot's management alone. A
Telegram account linked as the owner ([Managing the shop from the bot](Bot-Management.md#your-own-telegram-account)) is
banned by you alone, since a banned account manages nothing: anyone else, a bot admin among them, is refused with «این
حساب تلگرام مالک فروشگاه است و مسدود نمی‌شود.» So is an agent's own account in their bot, banned by the agent or you
alone: «این حساب نماینده صاحب این ربات است و مسدود نمی‌شود.»

## Excused from the phone number

While the bot asks for customers' numbers («تایید شماره موبایل» — [Bot settings](Bot-Settings.md)), a customer you
excuse is never asked: not before anything, not at a purchase, a renewal, a test or a card payment, in the bot, the mini
app or on the website. For a customer who has no Telegram number to share, or one you trust without it. Set it on their
page — the card «شماره موبایل», switch «معاف از ارسال شماره موبایل», saved as you flip it —, from the report group's
card («📱 معاف از شماره» / «📱 لغو معافیت شماره» — [The report group](Telegram-Group.md#a-customers-card)), or from the
shop's website by its admins (a customer, never an admin nor an agent). It may be set before the rule is on; it is
logged with who set it. The list's «موبایل» column marks such a customer without a number «معاف». The bot's admins are
never asked anyway: on their page the switch is locked, and their card has none. Two accounts merged keep it if either
had it.

## Writing to a customer

**«ارسال پیام»**, a button in a customer's page header beside «گفتگو در تلگرام», sends them a message through the
shop's bot — you need not open their chat with your own account, nor share it. Write it in plain text (3,500
characters at most as Telegram counts them, an emoji two; line breaks kept; the dialog says whether it goes under the
heading below); it reaches them:

- **in Telegram**, from the bot they use — an agent's customer from the agent's bot —, under «📩 پیام از طرف
  پشتیبانی:» so they know who is writing. The heading is the bot text «پیام پشتیبانی به مشتری», yours to reword, and
  «عنوان پیام پشتیبانی» in the bot settings switches it off ([Bot settings](Bot-Settings.md));
- **by email** instead, to a customer without Telegram or who blocked the bot, when they have one and the shop's email
  works;
- **on their website and mini app** either way, among their notices.

You are told what came of it: delivered, emailed, or that it could not reach them (they blocked the bot, Telegram was
out of reach — send it again a little later) — or that Telegram never answered, so it may have arrived: ask them before
you send it again. The same from the report group's card («✉️ ارسال پیام»: reply to the
bot's question with the message — [The report group](Telegram-Group.md#a-customers-card)) and from the shop's website
by its admins — never there to an admin's account, their own included, nor an agent's, as no other change from the
website is. Who wrote it is logged, never shown to the customer. They cannot answer it there: to write back, they
open a ticket.

## The bot's admins

«مدیر ربات کردن» makes a customer an admin **of the bot** — nothing to do with the panel's login. A bot admin:

- may send `/broadcast` and `/emoji` in the bot ([Bot guide](Bot-Guide.md#for-the-bots-admins));
- passes the bot's gates — its switch, the phone, the channels — so they can try a bot that is switched off;
- acts in the report group: approves and rejects receipts, retries a failed delivery, answers and closes tickets,
  manages a customer from their card (`/manage`: services, wallet, a service by hand, discount, groups, role, ban) —
  and, in the main bot's group, decides agency requests
  ([Report group](Telegram-Group.md));
- works the shop's daily work on its website, while the website lets its admins in ([Website](Website.md#the-shops-admins));
- manages the shop from the bot's private chat — «⚙️ مدیریت» or `/admin` — with your access in the main bot, or the
  agent's in an agent's bot while the agency stands: no switch and no grants, the role is enough
  ([Managing the shop from the bot](Bot-Management.md#the-shops-admins)).

The role is given and taken here, or in the bot's management — a customer's page («🛡 مدیر ربات کردن») or «⚙️ تنظیمات ›
🛡 مدیران ربات» —, by you, the agent or one of the bot's admins, or by another bot admin from a customer's card in the
report group ([A customer's card](Telegram-Group.md#a-customers-card)) — never from the website. The customer is not told.
«نقش › مدیران ربات» above the list shows the admins.

- **Your own account** is made one when you link it from «تنظیمات پنل › ورود به پنل › مدیریت از ربات», and is one no more
  when you let it go there — unless it was an admin before —, or when the panel's login changes, a role set by hand too.
  Nobody but you changes a linked account's role: «نقش حساب تلگرام مالک فروشگاه را فقط خود مالک عوض می‌کند.» To make
  yourself one by hand, start the bot from your own Telegram account first, then find yourself in the list.
- **The role stays with the Telegram account you gave it to.** An admin, or an agent, cannot take that account off or
  change it on the website. One who moved to another Telegram account tells you: give the role to the new one and take
  it from the old ([Security](Security.md#accounts-that-hold-a-role)).
- **An agent** is made the admin of their own bot by itself, the first time they write to it.
- **The report group's card** never makes an admin of a customer with their own discount or in a «همکار» group: an
  admin's prices are set here or in the bot's management, so that is done there.

An admin is still a customer: **another admin decides what is theirs** — their own payment approved or refunded, their
wallet, their service changed, their review decided, their own prices (an own discount, a «همکار» group) —, in the
report group, the bot's management and on the website alike; your panel is held to none of it. That rule is about each
admin's own account: two admins can do those things for each other, so make admins only of people you trust.

## The wallet

«کیف پول» shows the balance («موجودی فعلی»; a debt as «… تومان بدهی»), the form to add to it or take from it, and the
ledger's latest 50 lines («تراکنش‌ها»): top-ups, purchases, refunds, commissions, and support's own lines, each with who
wrote it — a bot admin by their account's first and last name where it has one, as on the payments screen.

- Money back with a service's delete reads «بازگشت وجه سرویس amir_1 (از ۳۰۰٬۰۰۰ تومان پرداختی دوره فعلی)»
  ([Services](Services.md#money-back-with-a-delete)).
- A wallet transfer's line («انتقال موجودی», [Bot settings](Bot-Settings.md#wallet-transfers)) links the other customer —
  «به …» whom the money went to, «از …» whom it came from.

To change the balance:

- **«افزایش» / «کاهش»** — an amount in whole Toman, and an optional note of 190 characters at most, which the customer
  reads in their wallet's history — in the bot's «کیف پول» and on the website; without one the line reads «افزایش
  موجودی از طرف پشتیبانی» / «کاهش موجودی از طرف پشتیبانی».
- A decrease may take anyone's balance below zero — an ordinary customer's too, an agent's past their credit: a debt
  («… تومان بدهی», in red), which their next top-ups pay off first. It is no credit: the wallet pays nothing until what
  it can spend covers the price. Before it goes, a decrease past the balance says what it leaves («موجودی پس از کاهش:
  ۲۰٬۰۰۰ تومان بدهی»), so a zero too many shows. A debt deeper than 1,000,000,000 Toman is refused («بدهی کاربر از
  ۱٬۰۰۰٬۰۰۰٬۰۰۰ تومان بیشتر نمی‌شود؛ موجودی فعلی: …»). An increase always lands, a debt or not.
- The customer is not sent a message about it: the line in their history is what they see.
- Pressing «افزایش موجودی» or «کاهش موجودی» again after the panel got no answer never writes the line twice.

An agent's credit — how far below zero their wallet may go when they buy traffic — is set on the agents page
([Agency](Agency.md)), and shown on their customer page's wallet card.

## Groups

«کاربران › گروه‌ها» — the shop's own groups of customers: VIP, colleagues, a campaign. A group is a name (32 characters at
most, unique in the shop), a place in the order (▲▼) and two switches, «همکار» and «زیرمجموعه‌ها هم عضو شوند»;
«ویرایش» and «حذف» in its menu. A customer's groups are ticked from their row's «گروه‌ها», or from the «گروه‌ها» card of
their page.

**A group is made where one is picked, too** — «گروه تازه» at the top of a customer's «گروه‌ها», of a card's «نمایش به»
([Payment methods](Payment-Methods.md#cards-for-some-customer-groups)) and under a cashback rule's «گروه مشتری» asks a
name and adds the group at once, ticked or picked there; its two switches start off, for «گروه‌ها» to turn on. A name typed
there and not added yet holds up the form's save: press «افزودن» or «انصراف» first. Beside the users list's «گروه» filter,
«گروه تازه» opens the whole group form; the new group joins the filter's choices without narrowing the list to it.

**«همکار»** — the group's customers pay the plans' agent prices, as your agents do: resellers who are no agents of the
shop, a partner's staff ([Plans](Plans.md#agent-price)). The list marks such a group «همکار». A customer who leaves it
pays the plans' prices from then on.

**«زیرمجموعه‌ها هم عضو شوند»** — off by default: the members' referrals ([Referrals](Referrals.md)) join the group too.
The list marks such a group «با زیرمجموعه‌ها».

- **Whoever signs up through a member's invite link or code** joins the group as they sign up — and every other group of
  their referrer's that has the switch on.
- **A customer put in the group** — from the panel, the bot's management, the report group's card or the website —
  brings in the referrals they already have, and theirs, down the whole chain. So does **every member at once** when
  the switch is turned on for a group that has members. The switch's line says so as you turn it on («روشن کردنش با
  ذخیره، زیرمجموعه‌های ۱۲ عضو فعلی را هم به گروه می‌آورد.»), and the save asks first, on the form itself: «زیرمجموعه‌های
  ۱۲ عضو فعلی «VIP»، و زیرمجموعه‌های آن‌ها تا آخر زنجیره، همین حالا عضو گروه می‌شوند؛ خاموش کردنش بعدا کسی را بیرون
  نمی‌آورد. …» — for a «همکار» group a line more, «این گروه «همکار» است؛ آن‌ها هم قیمت نماینده می‌پردازند.» —, with
  «روشن شود» and «برگشت». Saved, it says how many came in («۵ زیرمجموعه هم به گروه آمدند.»). The bot's management asks
  the same ([Managing the shop from the bot](Bot-Management.md#the-shop)).
- **Taking someone out takes none of their referrals out**, and switching it off takes nobody out: those it brought stay
  members until you take them out.
- **The bot's admins and agents are never brought in this way**, and the chain stops at them: nobody below one comes in
  through them. One you put in a group by hand passes it on to no one — neither whoever signs up through their link nor
  the referrals they already have. Nor is the account of the admin making the change ever brought in, nor anyone through
  it. Banned customers are brought in like anyone else.
- **A referral is made only while the referral program is on**: a link opened while it is off makes nobody a referral
  ([who becomes a referral](Referrals.md#how-a-customer-brings-others)), so it brings nobody into the group either; the
  referrals made before still come in with a member.
- **An import's referral ties bring no one in**: an import brings the other bot's groups and ties as they were
  ([Importing](Importing.md#referrals)).
- **Nor does a merge of two accounts**: the account that stays keeps its groups and takes the other's, and the
  referrals it takes over stay in the groups they were in — put them in by hand, or switch the group off and on again.

**A «همکار» group with this switch on gives agent prices to every referral it brings in**, and to theirs, down the
chain. Switch both on only for a group whose members' referrals should all pay agent prices.

A broadcast may go to one group ([Broadcasts](Broadcasts.md)), and a card-to-card card may be shown to some groups alone
([Payment methods](Payment-Methods.md#cards-for-some-customer-groups)). Deleting a group takes nothing from its
customers — they leave it —, but a broadcast aimed at it then reaches nobody, and a card shown to it and other groups is
afterwards shown to the others' customers alone, as the delete's dialog says («کارتی از روش‌های کارت به کارت که برای این
گروه و گروه‌های دیگر است، بعد از حذف فقط به مشتری‌های آن گروه‌های دیگر نشان داده می‌شود؛ …»). The cashback rules for
the group's members alone are deleted with it, the dialog counting them; the cashback orders already earned stays.
**A group a card is shown
to alone is not deleted** — the card would then be shown to everyone —: the refusal names the cards («یک کارت فقط به این
گروه نشان داده می‌شود و اگر گروه حذف شود به همه نشان داده می‌شود؛ …»). Give each another group, or none (for everyone),
in «روش‌های پرداخت» first.

**From the shop's website**, its admins may work the groups too, within limits that keep agent prices out of their own
reach:

- making, changing, reordering or deleting a group needs the website's «پلن‌ها و دسته‌بندی‌ها» grant
  ([Website](Website.md#the-shops-admins)), since a «همکار» group sets prices as plans do;
- putting a customer in a «همکار» group needs that grant too: «فروشگاه گذاشتن مشتری در گروه «همکار» را به مدیران
  وب‌سایت نسپرده است.» A plain group needs none, and taking a customer out of any group needs none;
- they cannot put an admin's or an agent's account in a group (or take one out): «حساب مدیران فروشگاه فقط از پنل یا «⚙️ مدیریت» ربات تغییر
  می‌کند.» (or, for an agent, «حساب نماینده‌ها فقط از پنل یا «⚙️ مدیریت» ربات تغییر می‌کند.»);
- they cannot switch «همکار» on for a group an admin is in: «گروه «همکاران» حساب یکی از مدیران فروشگاه را دارد؛ «همکار»
  کردن آن فقط از پنل یا «⚙️ مدیریت» ربات ممکن است.», naming the group;
- a customer they put in a group that takes referrals in brings their referrals in, as from the panel — into a «همکار»
  group only with that grant.

Two accounts merged on the website never bring a «همکار» group into an admin's or an agent's account: when one side is
an admin or an agent and the other is neither, the other side's «همکار» groups are left before the two are joined (its
plain groups join as ever).

## A customer's page

`/users/<id>` — everything about one customer, and what support does for them, on one page. A name anywhere in the
panel leads here.

**The header**: their name and status, «مدیر», «نماینده» for an agent; «مشتری #12»; their handle and Telegram id (or
«بدون تلگرام»), their email, their verified phone; when they joined and were last seen. «گفتگو در تلگرام»,
[«ارسال پیام»](#writing-to-a-customer), and the ⋮ with
«افزودن سفارش» — a service made for them by hand, free, from their wallet (whatever the wallet's least and most amount)
or paid outside the shop, delivered at once ([Orders and payments](Orders-And-Payments.md#orders-support-makes)) —, the
role and the ban.

**The main column** — their latest five of each, every row opening what the list itself opens:

- **«سرویس‌ها»** — a service's dialog: its link, configs or username and password, usage, and everything
  [Services](Services.md) does to it.
- **«پرداخت‌ها»** — a payment's dialog, with «بعدی» through their payments ([Orders and payments](Orders-And-Payments.md)).
- **«سفارش‌ها»** — an order's dialog.
- **«تیکت‌ها»** — the ticket's own page ([Support tickets](Support-Tickets.md)).

«همه …» under each opens the whole list narrowed to them («مشتری … ✕»).

**The side column**:

- **«کیف پول»** — the wallet, as above.
- **«زیرمجموعه‌گیری»** — who brought them, whom they brought (a link to that list) and what it earned them
  ([Referrals](Referrals.md)).
- **«سطح وفاداری»**, while the shop has loyalty tiers — the tier they stand on with what it gives, «جمع خریدها», and how
  much is left to the next ([Loyalty tiers](Loyalty-Cashback-And-Draws.md#loyalty-tiers)).
- **«تخفیف اختصاصی»** — a percent of their own off everything they buy, with «تعیین» or «تغییر»
  ([Discounts](Discounts.md#a-customers-own-discount)).
- **«روش‌های پرداخت»** — how old their account is, and each payment method but the wallet with whether it is offered
  to them now and why — «روشن», «خاموش», «حساب جوان‌تر از ۳۰ روز», «مسدود», «مجاز» — and their rule on it, with its note
  and who set it: «پیش‌فرض», «مجاز» (the method's allow list, at once) or «مسدود» (its block list, a note asked — why: a
  fake receipt); leaving «مسدود» is asked first, with why they were blocked. A change made while another admin moved
  them meanwhile changes nothing and says where they are now
  ([who may use a method](Payment-Methods.md#who-may-use-a-method)). Nobody sets a rule on their own account.
- **«گروه‌ها»** — their groups, with «ویرایش».
- **«شماره موبایل»** — whether their number is verified (another country's is said to be asked again while «فقط
  شماره‌های ایران» is on), and «معاف از ارسال شماره موبایل» ([above](#excused-from-the-phone-number)).
- **«ورود به وب‌سایت»** — how they sign in to the shop's website: Telegram, Google, an email with or without a password,
  whether two-factor sign-in is on, how many devices are signed in, and the accounts of theirs merged into this one
  (the customer's own doing, from the website), each with its verified mobile (older merge records have none). Two
  things to do from here:
  - **«خاموش کردن ورود دو مرحله‌ای»** — for a customer who lost the phone their authenticator was on: from then on their
    email and password are enough. They are told — in Telegram and by email, whichever they have — and the notice stays
    on their website.
  - **«خروج از همه دستگاه‌ها»** — every device signed in to the website is signed out; they sign in again. The bot and
    their services are not touched, and **nobody is told**.
- **«نمایندگی»** — for an agent of the main bot: their level, bot, traffic and sales; in the owner's panel, «مدیریت
  نماینده» leads to their row on the agents page.

## Watch out for

- **Nothing tells the customer** of a ban or its end, a role, a wallet change made by hand, or «خروج از همه دستگاه‌ها».
  Say it yourself, from «گفتگو در تلگرام» or a ticket, when it matters.
- **A customer's number can change** when they merge two accounts of theirs on the website: the older account stays,
  with the other's orders, services, wallet, tickets and reviews; on the servers' VPN panels, the services' clients then
  carry the Telegram id and comment of the account that stays.
- **«آخرین بازدید»** counts the website too: a customer who never writes to the bot may still be active.

[فارسی](fa/Store-API-Admins.md)

# Store API: the shop's admins

For the developer of a shop's website who builds an admin area into it: the shop's admins — its bot's admins — work the
shop's daily work there, with their own accounts on the website, as they would in a panel. Every endpoint, with its
body and answers: the [admin API reference](Store-Admin-API-Reference.md).

## What it is

The admin API is the panels' own operations of the shop's daily work, under the website's base address and `/admin`:

```
{APP_URL}/api/store/v1/{store-key}/admin
GET {base}/admin/payments?status=awaiting_review      the panels' GET /api/{panel}/payments, the same answer
```

| Area | What the shop's admins do there |
|---|---|
| The dashboard, the queues, the change feed | `GET /admin/dashboard` (its `attention` counts what waits on support — the queues, the online payments held for support in `held_payments`, the servers whose panel failed — and then what waits on customers; its `agency_standing` always null: an agent's terms with the main shop are the agent's own), `/admin/queues`, `/admin/changes` (poll it to follow the shop live: it counts the website's own shop alone, and what every shop shares) |
| Payments | the list — its `held` tab (`?status=held`: the online payments held for support and still waiting, counted in `meta.held` whatever the filters) among the statuses — and a payment, its receipt; approve, reject, cancel, remind, retry, ask an online payment's gateway (`POST /admin/payments/{id}/check`) — refund with the `refunds` grant, reject receipts in bulk with `payments`; a card payment approved by a deposit Rikhtam holds, while the shop's Rikhtam is connected — its receipt in review, signed in recently as for an approval (`GET` and `POST /admin/payments/{id}/rikhtam`: the deposits no payment took, and the one picked attached); the bank deposits «تایید خودکار واریز» was sent, each with the card payment it approved or why none (`GET /admin/deposits`) |
| Orders | the list and an order; retry a delivery, cancel an unpaid order |
| Services | the list and a service — with its username and password as last kept (`credentials`; a gone service's too, kept for support to recognise, which its customer no longer sees) —; read it from its panel, switch it off or on, move it — days and traffic with `extend`, delete or hand to another customer with `delete` (with it, what a delete would give back, `GET /admin/subscriptions/{id}/refund-quote`; giving it back, `refund_amount` with the quote's `fingerprint` as `refund_fingerprint`, asks `refunds` too — [money back with a delete](Services.md#money-back-with-a-delete)); on a server that sells packages no move, no traffic, and days only where its panel adds them ([Services](Services.md#a-service-on-a-server-that-sells-packages)) |
| Customers | the list (by role, and by loyalty tier with `loyalty` — a tier's id or `none` —, each row's tier in `loyalty`) and a customer's page, their wallet's ledger, their groups (adding them to a «همکار» group with `catalog`; a group with «زیرمجموعه‌ها هم عضو شوند» brings their referrals in too — [groups](Customers.md#groups)), a ban, excusing them from the phone number (`PUT /admin/users/{id}/phone-exempt`), a message written to them through the shop's bot (`POST /admin/users/{id}/message`, «ارسال پیام») — never an admin's or an agent's account ([refusals](#refusals)); the wallet changed with `wallet` (never an agent's: `GET /admin/users/{id}`'s `wallet_adjustable` says whether you may); an order made for them by hand with `manual_orders`; two-factor sign-in turned off and every device signed out with `account_security`; their rule on each payment method — allowed, blocked or neither (`GET /admin/users/{id}/payment-methods`, and `PUT /admin/users/{id}/payment-methods/{method}` for one method, never on an admin's or an agent's account) — with `payments` ([who may use a method](Payment-Methods.md#who-may-use-a-method)) |
| Customer groups | the list — add, rename, reorder, delete, and switch «همکار» or «زیرمجموعه‌ها هم عضو شوند» (`with_referrals`) on or off with `catalog`; «همکار» never on for a group an admin is in, and no delete of a group a card-to-card card is shown to alone (`422` on `cards`) |
| Support tickets | the list and a ticket — each message by support with the admin who wrote it ([what the shop keeps](#what-the-shop-keeps-of-it)); answer (a picture too), close, open again |
| Reviews | the list; approve, reject, delete ([reviews](Reviews.md)) |
| Plans and categories | the lists — add, change, reorder, switch on or off, duplicate, change prices in bulk and delete with `catalog` |
| Referrals | the figures and the four lists (referrers, invitees, commissions, alerts); an alert cleared |
| Broadcasts | the runs; pause, resume, cancel, unpin (composing one stays the bot's `/broadcast`) |

Everything else is the panels' alone, and a `404` here: the shop's configuration — its payment methods and
«تایید خودکار واریز»'s switch, key and Rikhtam connection (`/deposits/settings`), the bot's settings, texts and keyboards, the report
group, the website itself, **who its admins are**, a customer's own discount, the discounts and rewards (discount codes, sales, gift codes, the wheel, loyalty, cashback, the draw), the
test accounts — and the owner's sections (the servers, the agency, the installation's settings).

The answers are the panels' very shapes: the same JSON, read the same way, the customers as the panels name them.

**A change sent again.** A wallet's credit or debit (`POST /admin/users/{id}/wallet`) and a ticket's answer
(`POST /admin/tickets/{id}/messages`) take an optional `Idempotency-Key`, as the panels send one: a key the site makes for
each change (a UUID; 1 to 64 Latin letters, digits, `-` and `_`), kept while that change is tried again and made anew
once it went through or the form was edited. Sent again with its key — the answer was lost —, the request answers with
what the key did — the wallet's line (a `200`, where the first answer was a `201`), the ticket with its answer in it
once — and never credits, debits or answers twice, nor tells the customer twice. The same key with another `type`,
`amount` or `description` (for an answer, another `body` or picture) is a `422` on `idempotency_key`
(`این Idempotency-Key پیش‌تر برای درخواست دیگری به کار رفته است؛ برای هر تغییر کلید تازه‌ای بسازید.`). Without a key,
each request is a change of its own. An order made by hand always takes one ([grants](#grants)).

## Letting admins in

The shop's owner — or the agent, for their shop — sets it up in the panel, «تنظیمات وب‌سایت › مدیران سایت»
([Website](Website.md#the-shops-admins)):

- **«کار مدیران از وب‌سایت»** — off by default: until it is on, every `/admin` request is refused.
- **«ورود امن مدیران»** — on by default: the admins must have signed in strongly ([below](#signing-in)).
- **«کارهای بیشتر»** — a switch per grant, all off by default ([grants](#grants)).

**Who is an admin** is the shop's customers whose role is admin — given on the panel's «کاربران», the row's menu
«مدیر ربات کردن» ([Customers](Customers.md#the-bots-admins)). The role is the customer's account's: an admin signs in to
the website with the very account that has it — their Telegram, or a way in added to that account
([ways in](Store-API-Account.md#ways-in-adding-and-removing)). A website account they made with an email alone is
another customer, and no admin.

**The same admins manage the shop from its bot's private chat** («⚙️ مدیریت») too, and there it is different: no
switch and no grants — the role alone gives them the owner's access in the main bot, the agent's in an agent's bot
([Managing the shop from the bot](Bot-Management.md#the-shops-admins)). Nothing of that carries over: the admin API keeps
`staff_enabled`, the strong sign-in and its grants, and limits the website alone. A ticket answered from the bot carries
the channel `manage` («مدیریت ربات»), beside `web`, `bot`, `panel`, `staff` and `group`.

## Signing in

An admin signs in as any customer does ([signing in](Store-API-Sign-In.md)), and their bearer token opens the admin API
too. `GET /me` (and `PATCH /me`) say what it lets them do, in `staff` — `null` for a customer who is no admin, while
the website lets no admin in, and for a session the mini app signed in ([below](#signing-in)):

```json
"staff": {
  "grants": ["refunds", "extend"],
  "strong_sign_in": true,
  "signed_in_strongly": true,
  "signed_in_until": "2026-10-08T23:45:00+00:00",
  "recent_until": "2026-10-08T12:00:00+00:00"
}
```

| Field | What it says |
|---|---|
| `grants` | What the website grants its admins beyond the daily work |
| `strong_sign_in` | Whether the website asks its admins a strong sign-in |
| `signed_in_strongly` | Whether this session is one: signed in with Telegram, Google, or a password or a code texted to the account's mobile with its second step |
| `signed_in_until` | Until when this session works the admin API at all — 12 hours after a way in was last proven on it; `null`: prove one again first |
| `recent_until` | Until when this session's sign-in counts as recent — what a granted operation and approving a payment ask; `null`: prove a way in again first |

- **Not the mini app's sessions.** A session the shop's Telegram mini app signed in — by its launch data; `GET /me`'s
  `session.method` is `mini_app` — is refused every admin operation, `403`
  `کار مدیریت با ورود مینی‌اپ ممکن نیست؛ در خود وب‌سایت وارد شوید.`: the mini app is the customer side alone, and its
  sessions belong to the shop, not to the door they were opened through, so its token would otherwise work here too.
  It stays refused for the session's life — a strong `method` is never replaced, whatever is proven on it since —, and
  so does a password-alone session that the mini app's launch data made strong. The admin signs in on the website
  itself.
- **A strong sign-in.** While the website asks one, a session signed in with a password or a texted code alone is
  refused every admin operation, with `WWW-Authenticate: Bearer error="insufficient_user_authentication", acr_values="telegram google password_2fa phone_2fa"`.
  A texted code is no strong way: a SIM swapped, or a number the carrier gave someone else, reads it. Proving a strong
  way on the session — `POST /me/reauthenticate` with Telegram, with Google, or with the password and the code of an
  account whose two-factor sign-in is on ([a recent sign-in](Store-API-Account.md#a-recent-sign-in)) — makes it a
  strong one for the rest of its life; so does signing in by SMS with that code (`phone_2fa`,
  [a code by SMS](Store-API-Sign-In.md#a-code-by-sms)). A password or a texted code proven again alone changes nothing;
  an admin who signs in with either should turn two-factor sign-in on, or add Telegram or Google.
- **A working day.** Every admin operation asks a way in proven on the session within the last **12 hours** — at the
  sign-in, or by `POST /me/reauthenticate` since —, else `403` `برای این کار دوباره وارد شوید.` with the challenge of a
  recent sign-in: an admin's token that leaked works for hours, not for the months a customer's session lasts.
- **A recent sign-in.** An operation that asks a grant — adding a customer to a «همکار» group among them —, and
  **approving a payment** (it delivers a service on the admin's word alone), ask the session's sign-in to be at most **15 minutes** old too, as a change of the customer's own sign-in
  does: else `403` with `WWW-Authenticate: Bearer error="insufficient_user_authentication", max_age=900`.
  `POST /me/reauthenticate` opens the next 15 minutes (and the next 12 hours); `recent_until` and `signed_in_until` say
  when they end. The [reference](Store-Admin-API-Reference.md) names each operation that asks it.
- **Keep an admin's token in memory or `sessionStorage` — never `localStorage`**, where it would outlive the tab and any
  script of the site could read it for as long as it lasts. The [minimal client](Store-API.md#a-minimal-client) keeps a
  customer's in `localStorage` and an admin's in `sessionStorage`: the admin area keeps its sign-in with
  `keepToken(token, adminTokens)` and calls `admin()`.

## Grants

| Grant | What it opens |
|---|---|
| `catalog` | The plans and their categories: add, change, reorder, switch on or off, duplicate, delete — and several plans' prices changed at once (`POST /admin/plans/prices`, previewed with `POST /admin/plans/prices/preview`; send the preview's `changes` back as `previewed` — each plan's `id` and `before` — and the change is the one previewed or none: a plan whose prices moved since is a `422` on `plan_ids`). The customer groups too: add, change, reorder, delete — and a customer added to a «همکار» group (`PUT /admin/users/{id}/groups`), whose members pay the agents' prices; the plain groups, and a «همکار» one the customer is in already, ask none |
| `wallet` | A customer's wallet credited or debited by hand — a debit past the balance leaves a debt ([the wallet](Customers.md#the-wallet)) — (with an optional `Idempotency-Key`: [a change sent again](#what-it-is)) |
| `refunds` | A payment given back — and money given back to the customer's wallet with a service's delete (`refund_amount`, beside `delete`) |
| `payments` | «رسیدها و روش‌های پرداخت مشتری»: the receipts waiting for review rejected in bulk (`POST /admin/payments/dismiss`), each as rejecting one does, an uploaded picture deleted ([receipts](Orders-And-Payments.md#receipts)) — and a customer's rules on the payment methods: put on a method's allow or block list, or taken off (`GET /admin/users/{id}/payment-methods`, `PUT /admin/users/{id}/payment-methods/{method}`; with `expected_rule`, the rule the page showed, nothing changes once another admin moved them meanwhile). Before 0.11.1 it was «رد یکجای رسیدها» and covered the bulk rejection alone: an admin who held it holds the rules too |
| `extend` | A service given days and traffic |
| `manual_orders` | «افزودن سفارش برای مشتری»: an order made for a customer by hand (`POST /admin/users/{id}/orders`, with an `Idempotency-Key`) — a plan or numbers of the admin's own, free, from the customer's wallet or paid outside the shop —, delivered at once ([orders support makes](Orders-And-Payments.md#orders-support-makes)) |
| `delete` | «حذف یا انتقال سرویس»: a service deleted for good, from its panel and the shop — or handed to another customer of the shop (`GET` and `POST …/subscriptions/{id}/transfer`, as from a service's dialog in the panels): either takes it from its customer |
| `account_security` | A customer's website account taken in hand: two-factor sign-in turned off, every device signed out |

The rest of the daily work asks none. An operation that asks one names it in the [reference](Store-Admin-API-Reference.md).

## Refusals

Every refusal is the Store API's error shape ([errors](Store-API.md#errors)). At the door, a `403`:

| Message | Why | The site |
|---|---|---|
| `این بخش فقط برای پشتیبانی فروشگاه است.` | The customer is no admin of the shop — whatever the website says | show no admin area |
| `این وب‌سایت فعلا مدیران فروشگاه را راه نمی‌دهد.` | The website lets no admin in now | say so |
| `کار مدیریت با ورود مینی‌اپ ممکن نیست؛ در خود وب‌سایت وارد شوید.` | A session the mini app signed in (`session.method` is `mini_app`) | sign in on the website, as a new session |
| `برای کار مدیریت، با تلگرام یا گوگل وارد شوید، یا با رمز عبور یا کد پیامکی همراه کد ورود دو مرحله‌ای.` | A password or a texted code alone, while a strong sign-in is asked (`acr_values` in `WWW-Authenticate`) | offer the strong ways, through `POST /me/reauthenticate` |
| `فروشگاه این کار را به مدیران وب‌سایت نسپرده است.` | An operation the website has not granted | hide the control (read `staff.grants`) |
| `برای این کار دوباره وارد شوید.` | The session's sign-in older than 12 hours — or, for a granted operation or a payment's approval, than 15 minutes (`WWW-Authenticate` with `max_age=900`) | prove a way in again, then retry |
| `حساب کاربری شما مسدود شده است.` | The admin is banned | sign out |

And past the door, what no admin decides, whatever the row's state allows — a `403` too:

| Message | Why |
|---|---|
| `پرداخت خودتان را نمی‌توانید تایید یا بازپرداخت کنید؛ این کار با مدیر دیگری است.` | Their own payment, approved or given back |
| `موجودی کیف پول خودتان را نمی‌توانید تغییر دهید؛ این کار با مدیر دیگری است.` | Their own wallet |
| `سرویس خودتان را نمی‌توانید تغییر دهید؛ این کار با مدیر دیگری است.` | Their own service: days and traffic, switched off or on, moved, deleted, handed to another customer (reading it from its panel is fine) |
| `نظر خودتان را نمی‌توانید تایید، رد یا حذف کنید؛ این کار با مدیر دیگری است.` | Their own review, approved, rejected or deleted |
| `هشدار زیرمجموعه‌گیری خودتان را نمی‌توانید رفع کنید؛ این کار با مدیر دیگری است.` | A referral alert on themselves, cleared |
| `برای خودتان نمی‌توانید سفارش ثبت کنید؛ این کار با مدیر دیگری است.` | An order made by hand for their own account |
| `حساب مدیران فروشگاه فقط از پنل یا «⚙️ مدیریت» ربات تغییر می‌کند.` | An admin's account — a ban, its groups, its excuse from the phone number, a message to it, two-factor sign-in, the devices —, theirs or another admin's; and a Telegram account linked as the owner, whatever its role, its wallet too (another admin's wallet aside: below) |
| `گروه «همکاران» حساب یکی از مدیران فروشگاه را دارد؛ «همکار» کردن آن فقط از پنل یا «⚙️ مدیریت» ربات ممکن است.` | «همکار» switched on for a group an admin is in (the message names the group): a «همکار» group's members pay the agents' prices |
| `فروشگاه گذاشتن مشتری در گروه «همکار» را به مدیران وب‌سایت نسپرده است.` | A customer added to a «همکار» group while the website does not grant `catalog` (granted, a sign-in older than 15 minutes is the `403` of a recent sign-in instead) |
| `حساب نماینده‌ها فقط از پنل یا «⚙️ مدیریت» ربات تغییر می‌کند.` | An agent's account, the same way (a ban, its groups, its excuse from the phone number, a message to it, its wallet credited or debited, two-factor sign-in, the devices), and in an agent's shop the agent's own account in their bot: the owner's partners are the panel's |
| `از وب‌سایت فقط پرداختی تایید می‌شود که رسیدش رسیده و در انتظار بررسی است.` | Approving a payment without a receipt in review |

Nor does an admin hand a customer's service to themselves: a `422` on `telegram_id` (`سرویس را به حساب خودتان نمی‌توانید
منتقل کنید؛ این کار با مدیر دیگری است.`).

**These guards stop an admin acting on their own account only: two admins can do these things for each other** — approve
each other's payments, credit each other's wallets. Give the role only to people you trust.

A reorder — `POST /admin/plans/reorder`, `POST /admin/plans/categories/reorder`, `POST /admin/customer-groups/reorder` —
sends `ids` as the rows' ids, JSON numbers: an empty list is a `422` on `ids` (`لیست شناسه‌ها خالی است.`), and so is
one that is not a row's id — a text, a boolean, a list (`یکی از شناسه‌ها درست نیست؛ صفحه را دوباره باز کنید.`).

A client is left on its panel (a service deleted from the shop alone, a move without deleting the old client) only
while that panel does not answer: a `422` on `status` otherwise (`پنل سرور «…» در دسترس است؛ …`). What the admins ask of
the VPN panels — a service read, switched, moved, given days, deleted — is held to 60 operations a minute in the shop,
theirs together (in an agent's shop, with the agent's own), then a `429` with its wait
(`درخواست زیادی به پنل سرورها فرستاده‌اید؛ …`); and a panel's failure — an operation it refused, the reason an order's
delivery failed — reads to them as a short word, never the owner's diagnosis.

## What the shop keeps of it

- **Every change an admin asks is logged** with them on the line — done or refused —, and the decisions keep who made them
  (a payment's verdict, a wallet's line, a ticket's answer): their `@handle`, else `tg:<id>`, else `user#<id>`. The
  owner's own decisions read «پشتیبانی» to the admins. Beside that `reviewer`, a payment row, a review row, a wallet's
  line, a ticket's message by support and a broadcast (`GET /admin/broadcasts`, an unpin run an admin started) carry
  `reviewer_name`: the admin's first and last name as their account has them, to show — `null` for the owner, an
  agent, an account gone or one that shows no name (only spaces or invisible characters count as none), and a handle
  no admin of the shop has now. An order support made by hand has the same beside its maker: `manual.by_name` beside
  `manual.by`. The panels show the name in place of the handle or «کاربر #12», and name admins the same way on the rows
  only the panels list (agency requests, an agent's traffic lines, grants of days or traffic, server moves).
- **The customer reads «پشتیبانی»**: an admin's answer to a ticket shows in the panels as written «مدیریت وب‌سایت», and to
  the customer as support's, like any other.

## Building the admin area

1. On sign-in, and after any `403` at the door, read `GET /me`: `staff` null hides the admin area.
2. Offer what `staff.grants` holds: a control whose grant is missing would only be refused.
3. Past `staff.signed_in_until`, ask the admin to prove a way in again before anything else; before a granted operation
   or a payment's approval, check `staff.recent_until` the same way (`POST /me/reauthenticate`).
4. Read and write with the admin's token, kept in `sessionStorage`, through the
   [minimal client](Store-API.md#a-minimal-client)'s `admin()` — `store()` with the admin's token:

   ```ts
   const queue = await admin<S['PaymentsResponse']>('/admin/payments?status=awaiting_review')
   await admin('/admin/payments/' + id + '/reject', { method: 'POST', json: { note: 'مبلغ رسید با سفارش نمی‌خواند' } })
   ```
5. A picture — a receipt, a ticket's — is asked with the token too: fetch it, and show it as a blob —
   `picture('/admin/payments/' + id + '/receipt', adminTokens)` ([the conversation](Store-API-Support-Tickets.md#the-conversation)
   has the function).
6. Poll `GET /admin/changes` every few seconds to know which lists moved — each area's number grows when its rows
   change — and read again only those. It counts the website's own shop: another shop's writes move nothing here, but
   what every shop shares (the servers) does.

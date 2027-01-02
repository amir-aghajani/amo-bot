[فارسی](fa/Store-API-Notifications.md)

# Store API: notifications

Everything the shop tells a customer on its own — a payment approved or refused, a service ending soon, a gift of days,
a renewal, support's answer to a ticket — is kept for the website for 180 days by default (the owner's [«زمان‌بندی
کارها»](Running-In-Production.md#the-task-schedule)), whether it reached them in Telegram, by email or not at all. It
goes to their Telegram chat when they have a Telegram account; a customer without one — or who blocked the bot — gets it
**by email**, from the shop's name, when they have an email and the shop's email goes out. A change of how the account
is signed in to goes to both ([a recent sign-in](Store-API-Account.md#a-recent-sign-in)). Every notice is in one
wording: the shop's own bot text, as the bot sent it (or would have) — but a service's username and password, which the
kept words replace with a pointer to the service's page («نام کاربری و رمز ورود را در صفحه همین سرویس ببینید.»): read
them there (`credentials`, [services](Store-API-After-Buying.md#services)). Its amounts are in the display of the
shop's bot messages as it was sent ([«نمایش قیمت» › «پیام‌های ربات»](Bot-Settings.md#prices)), not `GET /`'s
`price_display` — but a sum still to pay exactly, which is full Toman. What is not a notice is not in the feed: a
broadcast to many customers, and the answers of a conversation the customer is having — the bot's screens, a wallet
purchase's or renewal's own confirmation (the website's checkout answers it). Paths are under the [base
address](Store-API.md#the-base-address); every one here takes the customer's bearer token.

## The feed

`GET /notifications?unread=&page=` → `200`
```json
{
  "notifications": [
    {
      "id": 306,
      "type": "ticket_answered",
      "text": "💬 پاسخ پشتیبانی به تیکت #12\n📌 قطعی اتصال\n\nمشکل سرور برطرف شد؛ لطفا یک بار اتصال را قطع و دوباره وصل کنید.",
      "html": "💬 <b>پاسخ پشتیبانی به تیکت #12</b><br>📌 قطعی اتصال<br><br>مشکل سرور برطرف شد؛ لطفا یک بار اتصال را قطع و دوباره وصل کنید.",
      "subject": { "type": "ticket", "id": 12 },
      "read": false,
      "created_at": "2026-10-08T10:40:00+00:00"
    },
    {
      "id": 305,
      "type": "payment_rejected",
      "text": "رسید پرداخت سفارش #52 تایید نشد.\nتوضیح پشتیبانی: مبلغ واریزی با مبلغ سفارش یکی نیست.",
      "html": "رسید پرداخت سفارش #52 تایید نشد.<br>توضیح پشتیبانی: مبلغ واریزی با مبلغ سفارش یکی نیست.",
      "subject": { "type": "order", "id": 52 },
      "read": true,
      "created_at": "2026-10-07T13:10:00+00:00"
    }
  ],
  "meta": { "page": 1, "per_page": 25, "total": 2, "last_page": 1, "unread": 1 }
}
```

(The words above are illustrative: a notice's words are the shop's own bot texts, as the bot sent them.)

- `unread=true` lists only the unread ones (`1`, `on` and `yes` say the same); left out, it lists every one.
  `meta.unread` counts the unread whatever the page shows.
- `text` — plain text: no markup, line breaks as `\n` (use `white-space: pre-line`), a premium emoji as its plain emoji.
- `html` — safe HTML: only `b`/`strong`, `i`/`em`, `u`/`ins`, `s`/`strike`/`del`, `code`, `pre`, `blockquote`,
  `<span class="tg-spoiler">`, `<a href>` to an http(s) address and `<br>`; every text escaped. Put it in the page as it
  is (`dangerouslySetInnerHTML`), styling `.tg-spoiler` as a spoiler (hidden until pressed).
- `subject` — what it is about, for a link: one of their orders (`GET /orders/{id}` — a notice about a payment is about
  its order), of their services (`GET /subscriptions/{id}`) or of their tickets (`GET /tickets/{id}`); `null` for none —
  their account, a service deleted, someone else's row. Only a service may be gone since (`404`: support deleted it); an
  order stays — one nobody paid ends `cancelled` —, and so does a ticket.

## Notice types

| `type` | About | `subject` |
|---|---|---|
| `payment_settled` | a payment approved — a receipt by support, an online payment by its gateway, a coin's transfer found on its network: the service delivered, the wallet charged — or the order not delivered: a failed delivery support finishes, or one never delivered (its `failure` `first_purchase_used` or `service_changed_hands`: [why an order failed](Store-API-Buying.md#why-an-order-failed)) whose payment support settles with them | order |
| `payment_credited` | an online payment that came in once its order had closed (paid another way, cancelled or expired): its money put in the wallet — or a renewal paid and not delivered, another renewal of the service its checkout did not show having come first: its money in the wallet (a free one: no word of money) ([a renewal](Store-API-Buying.md#a-renewal)) — or an order paid that was no longer a first purchase, or whose service was handed to another customer: its money in the wallet | order |
| `payment_held` | an online payment the shop held for support by itself: not to pay again, support is checking it. Its words say that money came and is being checked, that the gateway gives it back, or that nobody can say it came — one who paid then writes to support, with the transfer's hash for a coin. Sent once; not when the customer's own request held it, which its `422` told them. For an order closed before that (dropped unpaid, or paid another way), sent only when money came or the customer's return or hash had named a transaction — never for a payment `failed` or `cancelled` that was opened under a merchant code or key changed since ([a payment held for support](Store-API-Buying.md#a-payment-held-for-support)) | order |
| `payment_rejected` | a receipt refused, with the reason | order |
| `order_cancelled` | an order cancelled by support | order |
| `payment_refunded` | a payment back in the wallet — and what came with its order as a gift, taken back with it | order |
| `topup_refunded` | a wallet top-up given back, its amount taken out of the wallet | order |
| `wallet_sent`, `wallet_received` | money they sent another customer from their wallet, or money another customer sent them («انتقال موجودی», [sending money](Store-API-After-Buying.md#sending-money-to-another-customer)) | `null` |
| `payment_reminder` | a reminder of a card payment never finished | order |
| `service_disabled`, `service_enabled` | a service switched off by support, or back on | subscription |
| `service_frozen`, `service_unfrozen` | a service stopped with its server for a while, its time and traffic kept — with the shop's reason, when it gave one —, and running again, with its new end ([a service stopped with its server](Store-API-After-Buying.md#a-service-stopped-with-its-server)). Sent only when the shop asked for its customers to be told | subscription |
| `service_deleted` | a service deleted by support — a running one, or any whose delete gave money back to the wallet, the amount in its words | `null` |
| `service_moved` | a service moved to another server — its new link | subscription |
| `service_transferred` | a service of theirs support handed to another customer ([handing a service on](Store-API-After-Buying.md#handing-a-service-to-another-customer)) | `null` |
| `service_received` | a service handed to them, by its previous owner or by support — who keeps its link until they change it | subscription |
| `service_granted` | days or traffic added to a service | subscription |
| `expiry_reminder`, `traffic_reminder` | a service ending soon — with what renewing it early brings, while something does ([renewing early](Store-API-After-Buying.md#renewing-early)) —, or its traffic running low | subscription |
| `usage_low`, `usage_off`, `usage_on` | a service paid as it is used ([there](Store-API-After-Buying.md#a-service-paid-as-it-is-used)): the wallet pays for little more of it; it was switched off; it is on again. `usage_off` covers two cases: the wallet cannot pay, or the shop paused it for a while with nothing for the customer to pay (an agent's shop out of the agent's traffic). The type does not say which: show its text, and read the service's `meter.state` (`off_for_balance` or `paused`) before offering a top-up | subscription |
| `usage_deleted` | such a service deleted by itself: its wallet kept it off for longer than the shop keeps one ([Pay as you go](Pay-As-You-Go.md#deleted-by-itself)) | `null` |
| `auto_renewed` | a service renewed from the wallet | order (the renewal) |
| `auto_renew_short` | the wallet short of an automatic renewal | subscription |
| `renewal_failed` | an automatic renewal paid but not delivered: a failed delivery support finishes — or, its service handed to another customer meanwhile (`service_changed_hands`), never delivered, support settling the payment with them | order |
| `referral_joined`, `referral_commission`, `referral_commission_back` | a newcomer by their invite code; a commission earned; a commission taken back out of their wallet, the wallet top-up that earned it given back | `null` |
| `referral_start_gift`, `referral_reward` | a start gift in their wallet (the referrer's for a newcomer, the newcomer's own); a service given free for their invitations — the service itself comes as a `payment_settled` | `null` |
| `agency_approved`, `agency_rejected`, `agency_changed`, `agency_revoked` | an agent's agency: their request approved or rejected, their terms changed, their agency ended | `null` |
| `agency_traffic_short` | an order their bot could not deliver: its traffic does not cover it | `null` |
| `agency_renewed`, `agency_renewal_rejected` | an agent's request for their agency's end to be moved on approved, with the new end, or rejected ([renewing an agency](Agency.md#renewing-an-agency)) | `null` |
| `agency_expiring`, `agency_minimum_short`, `agency_suspended`, `agency_resumed` | their agency's end is near; a month nears its end with their traffic bought below their monthly minimum; their bot's selling suspended, or open again ([the terms of selling](Agency.md#the-terms-of-selling-an-end-and-a-monthly-minimum)) | `null` |
| `way_in_added`, `way_in_removed` | a Telegram account, a Google account, an email or a mobile number added to their account, or taken off it | `null` |
| `password_changed` | their password set or changed (`PUT /me/password`), reset, or set by a merge ([the merge offer](Store-API-Account.md#the-merge-offer)); an email added with its password is told as `way_in_added` | `null` |
| `two_factor_enabled`, `two_factor_disabled` | their two-factor sign-in turned on, or off — by them, or by support | `null` |
| `account_merged` | another account of theirs made one with this one | `null` |
| `second_step_locked` | their second step failed until it waits: someone has their password | `null` |
| `email_codes_failed` | the codes emailed to their address failed until none goes for a while | `null` |
| `ticket_answered` | support answered their ticket — the words cut to what a Telegram message holds; the whole is in the ticket | ticket |
| `ticket_closed` | support closed their ticket | ticket |
| `loyalty_tier_up` | a delivered order moved them up to a higher loyalty tier, with its perks ([loyalty tiers](Loyalty-Cashback-And-Draws.md#loyalty-tiers)) | `null` |
| `cashback_earned` | a delivered order earned them cashback in their wallet ([cashback](Loyalty-Cashback-And-Draws.md#cashback)) | order |
| `purchase_gifts` | gifts that came with an order, given after its own message — a free service's comes as a `payment_settled` of its own ([what came with an order](Store-API-After-Buying.md#what-came-with-an-order)) | order |
| `lottery_won` | they won the shop's nightly draw among its buyers, and were given its prize — or it is being checked, when the server gave no answer ([the nightly draw](Loyalty-Cashback-And-Draws.md#the-nightly-draw)) | `null` |
| `wheel_won` | wallet credit or a free service they won on the lucky wheel, given some minutes later because the shop stopped half-way through their spin | `null` |
| `prize_not_added` | a prize of the wheel or the draw that was being checked is not on their service, or a spin's that was cut short could not be given: a spin's cost is back and they may spin again; a draw's is for support to add. One found there comes as a `service_granted` | `null` |
| `support_message` | a message support wrote to them by hand («ارسال پیام»), in its words — under «📩 پیام از طرف پشتیبانی:» while the shop's bot puts it there ([writing to a customer](Customers.md#writing-to-a-customer)) | `null` |

The notices of how the account is signed in to — `way_in_added`, `way_in_removed`, `password_changed`,
`two_factor_enabled`, `two_factor_disabled`, `account_merged`, `second_step_locked`, `email_codes_failed` — go to their
Telegram chat and their email both.

Link a `null`-subject notice by its type: the referral page, the security settings, the wallet. The list grows with the
shop: show a notice of a type you do not know by its text, and link it only by a subject type you know.

## Marking read

`POST /notifications/read` answers how many are left unread:

`POST /notifications/read` request
```json
{ "ids": [306] }
```

`POST /notifications/read` → `200`
```json
{ "unread": 0 }
```

- `{ "ids": […] }` marks those, 100 at most. A number that is not one of theirs marks nothing and is no error.
- `{}` marks every one.
- An empty list marks nothing. Anything but a list of numbers, or more than 100, is `422` on `ids`
  (`شناسه‌ها باید لیستی از حداکثر 100 شماره اعلان باشد.`).

A notice read before keeps when it was read. A ticket's notices are marked read with the ticket, too:
`POST /tickets/{id}/read` ([the conversation](Store-API-Support-Tickets.md#the-conversation)) — or the bot showing the
customer that ticket.

## The bell

`GET /me`'s `unread_notifications`, `meta.unread`, or the answer of `POST /notifications/read`. Read `GET /me` again
every minute or so while a dashboard page is open, and when the tab comes back into view.

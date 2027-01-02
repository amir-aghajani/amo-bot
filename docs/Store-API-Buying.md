[فارسی](fa/Store-API-Buying.md)

# Store API: buying

A purchase, a service the customer builds, a renewal, extra traffic, time or devices for a service and a wallet top-up
go through the shop's one checkout — the one the bot's purchases go through — so the same rules answer on both doors.
Paths are under the [base address](Store-API.md#the-base-address); every one here takes the customer's bearer token.

## The flow

1. The customer is signed in.
2. Read the ways to pay that kind of order at its price:
   `GET /payment-methods?for=purchase|renewal|wallet_topup|extra_traffic|extra_time|extra_devices&amount=…`.
3. When they confirm, make the attempt's `Idempotency-Key`, and keep it until an answer decides it
   ([the Idempotency-Key](#the-idempotency-key)).
4. Send the order: `POST /orders`, `POST /custom-services/orders`, `POST /subscriptions/{id}/renewal`,
   `POST /subscriptions/{id}/extra-traffic`, `POST /subscriptions/{id}/extra-time`,
   `POST /subscriptions/{id}/extra-devices` or `POST /wallet/top-up` — all but the top-up with the amount the customer
   was shown, as `expected_amount` ([the price shown](#the-price-shown)), a renewal with what it was shown it
   replaces, as `expected_replaces` ([a renewal](#a-renewal)), and a plan's purchase or renewal with the gifts shown and
   picked, as `expected_gifts` and `gift_picks` ([the gifts shown](#the-gifts-shown)).
5. Act on the outcome: delivered, a card to pay, an online gateway's page to pay on or a coin to send, or a delivery
   under way
   ([what a checkout answers](#what-a-checkout-answers)).
6. For a card transfer, upload the receipt ([card transfer and the receipt](#card-transfer-and-the-receipt)) and wait
   for the review ([the review](#the-review)) — or, while `transfer.auto_confirmed`, wait for the bank's SMS of the
   exact sum ([confirmed by the bank's SMS](#confirmed-by-the-banks-sms)); for an online gateway, send the customer to
   its page and wait for its word ([paying online](#paying-online)) — or, for a way paid straight on a blockchain, show
   them what to send ([there](#a-payment-made-straight-on-a-blockchain)).

Nothing is ordered until the way to pay is picked: browsing plans and opening a checkout cost nothing.

Every amount here is whole Toman both ways, what is sent and what is answered. Show it to the customer in the shop's
display, `GET /`'s `shop.price_display` ([showing a price](Store-API-Shop.md#showing-a-price)) — but a sum to pay to
the digit in full Toman, as the bot does: a card transfer's ([card transfer and the receipt](#card-transfer-and-the-receipt))
and a gateway's ([paying online](#paying-online)). The refusals' words already say their amounts in that display; the
examples on this page show the default, full Toman.

While the shop takes no orders — `GET /`'s `shop.taking_orders` is `false` — every ordering request is `503`, a request
made again too. There are two reasons:

- **Its bot is switched off** — `فروشگاه فعلا سفارش نمی‌گیرد؛ کمی بعد دوباره سر بزنید.` Every receipt is `503` too.
- **An agent's shop whose selling the main shop suspended**
  ([the agent's terms](Agency.md#the-terms-of-selling-an-end-and-a-monthly-minimum)) — `فروش این فروشگاه فعلا متوقف
  است؛ سرویس‌های فعلی شما مثل قبل کار می‌کنند. برای اطلاعات بیشتر به پشتیبانی پیام بدهید.` A receipt is still
  taken, so an order made before is still paid. What only prices an order says the same words as a `422` on `status`
  instead: a renewal's preview (`GET /subscriptions/{id}/renewal`), and a code's check for a renewal or an extra
  (`POST /discount-codes/check`). The catalogue offers no plan then, and a code's check for a purchase is a `422` on
  `plan_id`.

## Ways to pay

`GET /payment-methods?for=purchase&amount=120000` → `200`
```json
{
  "methods": [
    { "id": 1, "label": "کیف پول", "kind": "instant", "min_amount": null, "max_amount": "5000000.00", "currency": "IRT", "currency_amount": null },
    { "id": 2, "label": "کارت به کارت (ملت)", "kind": "manual", "min_amount": "10000.00", "max_amount": null, "currency": "IRT", "currency_amount": null },
    { "id": 3, "label": "پرداخت آنلاین", "kind": "online", "min_amount": null, "max_amount": null, "currency": "IRT", "currency_amount": null },
    { "id": 4, "label": "NOWPayments", "kind": "online", "min_amount": null, "max_amount": null, "currency": "USD", "currency_amount": "1.20" },
    { "id": 5, "label": "ستاره‌های تلگرام", "kind": "online", "min_amount": null, "max_amount": null, "currency": "XTR", "currency_amount": "93" },
    { "id": 6, "label": "تتر (TRC20)", "kind": "online", "min_amount": null, "max_amount": null, "currency": "USDT", "currency_amount": "1.20" }
  ]
}
```

In checkout order, as the bot offers them. `kind: "instant"` is the wallet — paid at once from the balance (an agent's
credit counting); `"manual"` is a card-to-card transfer and its receipt; `"online"` is an online gateway, paid on its own
page ([paying online](#paying-online)) — or a coin sent straight to the shop's own wallet, with no gateway between
([a payment made straight on a blockchain](#a-payment-made-straight-on-a-blockchain)). A way of paying whose driver is no longer installed is never offered (an earlier
payment made with one shows it in its order with `kind: null`). The wallet pays every kind of order but a top-up.
A gateway whose payer is a Telegram account (Rialit) is never listed for a customer without one — signed in by SMS
alone —, and paying with it anyway is a `422` on `method_id`, nothing ordered. `for` is required: anything but the six
kinds is `422` on `for`.

The list is this customer's: the shop may keep a way for older accounts, or for a few customers even while it is
switched off for everyone else, and never offers one to a customer it blocked
([who may use a method](Payment-Methods.md#who-may-use-a-method)). Paying with a way the customer may not use is a
`422` on `method_id`, nothing ordered, in words of its own naming the way — a blocked customer's ««کارت به کارت (ملت)»
برای حساب شما فعال نیست؛ روش دیگری انتخاب کنید یا به پشتیبانی پیام بدهید.», a way switched off ««…» فعلا در دسترس نیست؛
روش دیگری انتخاب کنید.», an account too young for it ««…» برای حساب‌های تازه فعال نیست؛ روش دیگری انتخاب کنید.»: ask the
list again and show it without that way. Something free is taken whatever these rules say.

Each way is offered for the amounts between its `min_amount` and `max_amount` (Toman; `null`: no bound).

- **With `amount`** — the price to pay after its discounts (a quote's `amount`, or `POST /discount-codes/check`'s),
  read as [money a customer types](Store-API.md#conventions) is, anything else a `422` on `amount` —, only the ways
  that take that amount are listed: within their bounds, and, for a card-to-card way, with a card this customer may be
  shown that has room for it today (the shop may cap what each card takes in a day, and may show a card to some
  [customer groups](Payment-Methods.md#cards-for-some-customer-groups) alone: their members see it, the rest only the
  cards in no group). A card-to-card way the customer already holds an unpaid payment of, for that kind and amount, is
  listed whatever its card's room, switch or groups now: paying again shows them that payment, on its card.
- **Without `amount`**, every way of the kind is listed (a card-to-card way while a card of it this customer may be
  shown is switched on, while the shop takes card payments in support's private chat, or while the customer holds an
  unpaid payment of it), whatever its bounds: check them yourself.

An empty list means the shop takes no way to pay that kind of order, or that amount, now: say so, as the bot does
(«برای این مبلغ روش پرداختی نیست؛ مبلغ دیگری انتخاب کنید یا به پشتیبانی پیام بدهید.»).

`currency` is what the way asks in, and `currency_amount` what it would ask for `amount` there (above: 120,000 Toman at
100,000 a dollar, 1,300 a Star and 100,000 a Tether); both are read as
[prices in another currency](#prices-in-another-currency) says:

- `IRT`, Toman, for most;
- `USD`, US dollars, for NOWPayments, OxaPay, Crypto Pay and CoinPayments, whose customer pays the dollars in a coin;
- `XTR`, Telegram Stars, for the way of that name: whole Stars, paid in Telegram;
- a coin — `USDT`, `TRX` or `TON` — for a way paid straight on a blockchain.

## Prices in another currency

The shop counts in Toman. A price its owner writes in another currency — a plan's «ارز قیمت» or its «قیمت ثابت ارزی»,
the extras' list or the builder's tiers in a currency ([Exchange rates](Exchange-Rates.md)) — is sold at what it comes
to in Toman at the shop's rate, so `price`, `offer_price`, a quote's `amount`, `expected_amount` and the order's
`amount` stay Toman, as everywhere on this page. Two things say the rest:

- **`priced`** — what the price on screen comes to in the currencies it is written in exactly, by code, after the same
  discounts took the same share off: decimal text at that currency's decimals, `{}` for none. A plan of 5.00 dollars
  with 5.10 Tether fixed reads `{ "USD": "4.00", "USDT": "4.08" }` under a 20% sale. A plan has it (for the reader's
  own price, `offer_price`), as do a code's check (`POST /discount-codes/check`), a built service's quote, a renewal's
  preview and its plans, an extra's offer and each of its options, and the order made (`order.priced`). The dollar and
  Tether are two currencies: a Tether price is no dollar price.
- **A way to pay in another currency** — its `currency` and, given `amount`, its `currency_amount`: that Toman
  converted at the shop's rate of the currency without the owner's markup (or the way's own rate: NOWPayments'
  «نرخ هر دلار», a Star's worked out of the dollar's), rounded up to the currency's decimals. Its order asks it `priced[currency]` when it has one, else its
  Toman converted. Show the same beside the way: `priced[currency]` of what is on screen when there is one, else
  `currency_amount` — the list knows the Toman alone, so a renewal of 500,000 Toman with 7.00 dollars fixed, under a
  20% sale, lists `4.00` where its order asks `5.60` —, as the API writes it with its code after it («5.60 USD»; the
  two whose code nobody knows them by, `XTR` and `TON`, as «93 Stars» and «1.2345 GRAM»), set
  apart left to right ([showing a price](Store-API-Shop.md#showing-a-price)). Nothing is priced in Stars: `priced` never
  has `XTR`, and an order asks its Toman converted. `currency_amount` is `null` for Toman,
  without `amount` and for 0. A way whose currency has no usable rate now, and no rate of its own, is not listed — a free
  order still lists it, asking nothing.

`expected_amount` holds the Toman alone ([the price shown](#the-price-shown)). A sum converted moves with the rate —
the same Toman, a cent more or less asked, and no `409` —; what the customer pays is what the payment keeps, the
checkout's `link.currency_amount` ([paying online](#paying-online)): show it before sending them on. One way asks a
little more than it: a coin sent straight on a blockchain, whose exact sum is `link.coin.amount`
([there](#a-payment-made-straight-on-a-blockchain)).

**While a currency has no usable rate** — switched off, no rate read or none accepted yet, or the last one older than
the owner's limit —, what is priced in it is not sold and no way asks in it; everything else goes on, and it sells again
once the rate is back. A plan priced in it leaves `GET /plans` (`GET /plans/{id}` is a `404`); a service's extras of a
list priced in it are all `null` in `GET …/extras`, and the builder's `offered` is `false`, each with `paused` saying why
(`null` otherwise). Ordering anyway is a `422` in the customer's words, the currency named in them —
`قیمت این مورد به تتر است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.` —: a purchase on `server_id`, a
code's check for a purchase before a location is picked on `plan_id`, a renewal on `status` (on `plan_id` for a plan
named), extras and a built service on `status`, and turning on automatic renewal on `auto_renew`. A plan whose currency
is usable but whose Toman cannot be worked out at its rate now is refused the same way in words of its own
(`قیمت این پلن الان در دسترس نیست؛ به پشتیبانی پیام بدهید.`). An extra whose price at the rate now would pass the
most a price may be is `null` in `GET …/extras`, the others still offered, `paused` and its order saying
`قیمت این مورد به نرخ الان بیشتر از حد مجاز می‌شود و فروخته نمی‌شود؛ به پشتیبانی پیام بدهید.`; a built service
so is refused on `status` in its quote and its order (`قیمت این سرویس به نرخ الان …`), the builder still offered. Gifts,
and orders support makes by hand, go on.

## The Idempotency-Key

Every ordering request must carry an `Idempotency-Key` header: `POST /orders`, `POST /custom-services/orders`,
`POST /subscriptions/{id}/renewal`, `POST /subscriptions/{id}/extra-traffic`, `POST /subscriptions/{id}/extra-time`,
`POST /subscriptions/{id}/extra-devices` and `POST /wallet/top-up`. A key is 1 to 64 Latin letters, digits, `-` and
`_` — a `crypto.randomUUID()`. The shop records each request's key with the order it came to and the way to pay it was
first sent with (`method_id`), for a week. (`POST /wallet/transfer` takes a key too, kept with the transfer it made:
[sending money to another customer](Store-API-After-Buying.md#sending-money-to-another-customer).)

- **Make one per checkout attempt** — when the customer presses pay.
- **Send the same key again** to retry the same request: a network error, a timeout, a `5xx`, a double click. It never
  makes a second order or a second charge.
- **Keep it until an answer says what became of the order** — a `200`, a `409` or a `422`. No answer, a `5xx` or a `429`
  does not: the first request may have paid. So keep the key for what the customer is after — this plan, this service's
  renewal, this amount —, where a closed page finds it again, and send it even when they now pay another way or type another
  code: the first request may have emptied the wallet or used the code up.
- **One at a time.** Requests with one key are served one after another. One that comes while the first is still under way
  waits up to about 5 seconds for it and gets its answer; past them it is a `429` with `Retry-After`
  (`درخواست قبلی همین سفارش هنوز در حال انجام است؛ چند ثانیه دیگر دوباره امتحان کنید.`): nothing is known of the order yet,
  so wait and send it again **with the same key** — a new one here may charge the customer twice.
- **What it answers** depends on where that order stands:
  - **no longer to be paid** — paid, being delivered, delivered, failed, refunded, or its receipt with support: the
    order as it stands, whatever changed since (a price, the plan, the wallet, the extras on sale), and whatever `method_id`,
    `discount_code`, `server_id`, name, renewal `method` or gifts the request names now;
  - **still to be paid** — a card transfer with no receipt yet, an online payment not paid yet, a wallet payment the
    wallet refused: the request is tried again on that same order, at the price it was made at (its `expected_amount`,
    when sent, is held to that price, not to today's, and its gifts to the ones the order keeps:
    [the gifts shown](#the-gifts-shown)) — an online one answers the same page while it has more than
    3 minutes left, else a new one ([paying online](#paying-online)), but never a new one while money is in on it
    ([money in, not settled yet](#money-in-not-settled-yet)) —, and
    today's rules are asked again first, so a plan switched off, a location or a way to pay no longer offered, an amount
    of extra traffic, time or devices no longer sold, or a top-up outside today's bounds is a `422` although the order
    exists (look at `GET /orders`);
  - **cancelled since** — see the next point.
- **Once that order was cancelled** — by support, or left unpaid for 48 hours by default, perhaps days ago —, a retry with its key
  is a `409` in words of its own (`این سفارش لغو شده است؛ پرداخت نشد یا پشتیبانی آن را لغو کرد. برای خرید دوباره، از نو
  شروع کنید.`), not the «همین حالا» `409` of an order closed elsewhere a moment ago
  ([refusals and what to do](#refusals-and-what-to-do)): buying it again is a new attempt, with a new key.
- **Make a new one** for a new attempt: something else to buy, or anything after an answer that settled the last — a refusal
  among them.
- **The same key for something else** — another type, plan, package, service, top-up amount, or amount of extra
  traffic, time or devices — is `422` under `errors.idempotency_key`. That field is how your code tells it: the words are
  the customer's and do not name the key (`این درخواست پیش‌تر برای سفارش دیگری فرستاده شده بود و این بار انجام نشد. …`).
  While its order is still to be paid, so is the same thing asked otherwise: another location, name, renewal `method`
  or `gift_picks` ([the gifts shown](#the-gifts-shown)) — or another `method_id`, in words of its own (`این سفارش پیش‌تر
  با روش پرداخت دیگری فرستاده شده بود و این بار پرداختی انجام نشد. …`). Nothing was paid by this request: send the
  request again under a new key, which finds that order where it is the same thing, or makes the one asked for. A key
  missing or malformed is `422` on `idempotency_key` too, before the body is read.

The shop also finds the customer's open unpaid order of the same thing — same plan, location, price and code; one
started in the bot, say —, so a new attempt does not make a duplicate either; after a price change it is a new order.

Two caps hold a customer's checkout:

- **30 ordering requests in 10 minutes** — purchases, renewals, extras and top-ups together, retries among them —, then
  `429`.
- **5 unpaid orders open** — the bot's among them. Past it, a new one is `422` with no field (`سفارش‌های پرداخت‌نشده
  شما زیاد است؛ اول آن‌ها را پرداخت کنید یا بگذارید منقضی شوند.`). Paying one, or letting it expire, makes room. One
  whose receipt is with support — or whose card payment went to support's private chat — never expires: it waits for
  support's decision.

```ts
/** The same ordering request again — same body, same key — after a failure that may not have reached the shop. */
export async function retrying<T>(send: () => Promise<T>, tries = 3): Promise<T> {
  for (let attempt = 1; ; attempt++) {
    try {
      return await send()
    } catch (e) {
      // Seconds to wait: a 429 of a few means the first is still under way; a longer one is a cap, not worth retrying.
      const pause = e instanceof StoreError && e.status === 429 ? (e.retryAfter ?? 60) : 1.5 * attempt
      const transient = !(e instanceof StoreError) || e.status >= 500 || (e.status === 429 && pause <= 10)
      if (!transient || attempt === tries) throw e // network failures, timeouts and 5xx go again
      await new Promise((r) => setTimeout(r, pause * 1000))
    }
  }
}

const key = crypto.randomUUID() // this attempt's: kept until an answer says what became of it
const { checkout } = await retrying(() =>
  store<S['StoreCheckoutResponse']>('/orders', {
    method: 'POST',
    key,
    json: {
      plan_id: plan.id,
      server_id: location.id,
      method_id: method.id,
      expected_amount: plan.offer_price, // what the page showed: the server's price decides, a 409 says it moved
      expected_gb_price: plan.gb_price, // null but for a plan paid as it is used
      gift_picks: picks,
      expected_gifts: location.gifts_key,
    },
    signal: AbortSignal.timeout(90_000), // a wallet purchase waits for the VPN server to make the service
  }),
)
```

A `503` because the shop takes no orders is a 5xx too: the retry above meets it again until the bot is switched back on
(or an agent's suspended selling resumes), so show its message rather than retrying for long. After any other 5xx,
retry with the same key, never a new one: a wallet payment may have gone through before the failure (a `500` there can
leave the order paid and `failed`, for support to deliver), and only the same key finds it.

## A purchase

`POST /orders` request
```json
{ "plan_id": 3, "server_id": 1, "method_id": 1, "discount_code": "NOWRUZ", "expected_amount": "86400.00", "gift_picks": [13], "expected_gifts": "c42e90ab" }
```

`discount_code` is optional — a code the customer typed ([discount codes](#discount-codes)).

`expected_amount` is optional, but send it every time: the amount the customer saw and confirmed
([the price shown](#the-price-shown), below).

`expected_gb_price` is required for a plan paid as it is used (`billing` `usage`), and ignored for any other: the price per
GB the customer saw ([the price per GB shown](#the-price-per-gb-shown), below).

`expected_gifts` and `gift_picks` are optional, but send them every time as well: the gifts the customer saw, and those they
picked ([the gifts shown](#the-gifts-shown), below).

`name_mode` and `client_name` are optional — how the new service is named on its panel. Left out, or `sequential`, by
the shop's pattern (`amir_3`, [Bot settings](Bot-Settings.md#service-usernames)). While the shop offers more —
`shop.name_modes` of `GET /` lists `random`, `custom` or both after `sequential` —, let the customer choose:

```json
{ "plan_id": 3, "server_id": 1, "method_id": 1, "name_mode": "custom", "client_name": "my_vpn" }
```

- `random` — a name of six letters and digits, worked out from the request's key as the order is made; the delivered
  service (`subscription.name`) says it.
- `custom` — `client_name`, the name the customer typed (Persian digits read as Latin ones): 3 to 32 English letters,
  digits, `_` and `-`, one that server's panel takes, and that no service on that server has. Panels differ ([each
  panel's rule](Bot-Settings.md#service-usernames)):
  - some take no `-` (Marzban, Zagros, Guard, Marzneshin, IBSng), PasarGuard no two of `_` and `-` side by side; Guard
    takes 30 characters at most, X-Panel 29, WGDashboard and wg-easy 15; a «پنل سفارشی» takes what its recipe's names
    rule says. `my_vpn` is taken by every one of them but, maybe, a «پنل سفارشی»;
  - the name may come back as another: Guard, Marzneshin and X-Panel make its letters lower case (`Amir` is `amir`), as
    a «پنل سفارشی» may, and on X-Panel it goes under `xp_` (`ali` is `xp_ali`); a name with `root` in it is refused
    there.

Made again with its key, the request asks the name its order was made with, and is not refused for what changed since.

A name the customer chose that a service — or a client made by hand on the panel — takes before the order is delivered
gives way to the pattern: show the delivered `subscription.name`, not the name sent.

`server_id` is one of the plan's `locations`, `method_id` one of `GET /payment-methods?for=purchase`. The checks run one
at a time, in this order, each a `422` on its field (but the `409` of steps 7 and 9):

1. `plan_id` — `این پلن الان فروخته نمی‌شود.`: switched off, gone, sold only in renewals («در خرید» off), on no location
   that can deliver it now, or — in an agent's shop — more than the agent's traffic covers, or kept from sale by the main
   shop. Read the catalogue again.
2. `server_id` — `سرور را انتخاب کنید.` when missing; or that location does not sell it now while another of its
   locations does (`سرور #2 برای پلن «یک ماهه ۵۰ گیگ» در دسترس نیست.`): read the plan again (`GET /plans/{id}`) and let
   the customer pick from its `locations`. A plan priced in a currency with no usable rate now is refused here too, in
   that refusal's words ([prices in another currency](#prices-in-another-currency)): read the catalogue again.
3. `expected_gb_price` — for a plan paid as it is used: missing, not an amount of whole Toman, or not its price per GB now
   ([the price per GB shown](#the-price-per-gb-shown)).
4. `name_mode` — a way the shop does not offer (`نام رندوم برای سرویس در این فروشگاه فعال نیست.`): read `GET /` again.
   `client_name`, for `custom` — `نام کاربری سرویس باید بین ۳ تا ۳۲ کاراکتر و فقط از حروف و رقم انگلیسی، _ و - باشد.`,
   what the server's panel does not take (`روی این سرور نام کاربری سرویس نمی‌تواند دو علامت _ یا - پشت سر هم داشته باشد.`), or
   `این نام روی این سرور گرفته شده است.`: let the customer type another.
5. `method_id` — missing (`روش پرداخت را انتخاب کنید.`), or a way that does not pay a purchase now
   (`این روش پرداخت برای این سفارش در دسترس نیست.`).
6. `discount_code` — the code does not hold for it, worded for the customer ([discount codes](#discount-codes)).
7. `expected_amount` — not an amount of whole Toman (`مبلغ نمایش‌داده‌شده (expected_amount) را به تومان و بدون اعشار
   بنویسید.`), or not the price now: a `409` ([the price shown](#the-price-shown)).
8. The way to pay, against the price now known:
   - `method_id` — outside its bounds (`«کارت به کارت (ملت)» برای مبلغ‌های بین ۱۰٬۰۰۰ تومان و ۵۰۰٬۰۰۰ تومان است؛ روش
     دیگری انتخاب کنید.`), or a card-to-card way none of whose cards this customer may be shown has room for it today
     (`«کارت به کارت (ملت)» امروز برای این مبلغ در دسترس نیست؛ روش دیگری انتخاب کنید.`): read the ways to pay for that
     amount again;
   - `status` — a card while the shop takes one receipt at a time and the customer's last receipt is still with support
     (`رسید سفارش #142 هنوز در حال بررسی پشتیبانی است؛ …`);
   - `method_id` — the wallet short of the price (`موجودی کیف پول کافی نیست؛ ۷۰٬۰۰۰ تومان کم است.`).

   Nothing is left ordered. Should no card take it after all as its payment is made, the order just made is cancelled
   at once, and the key is free for this way or another.
9. `gift_picks` and `expected_gifts` — a gift picked that is not the order's to pick, or other gifts now, a `409`
   ([the gifts shown](#the-gifts-shown)). A `gift_picks` that is no list of ids is refused before step 1.

Then a plan whose term would end the service after 17 January 2038 («۲۸ دی ۱۴۱۶») — the last day the shop's dates hold —
is a `422` with no field (`تاریخ پایان سرویس نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد؛ مدت کوتاه‌تری انتخاب کنید.`), and the
unpaid-order cap of [the Idempotency-Key](#the-idempotency-key) a `422` with no field too. So are two of a plan paid as it
is used (`billing` `usage`), whatever pays its creation fee: the customer's wallet is in debt (`کیف پول شما بدهی دارد؛ …`),
or one of their services of this kind is off for the balance already (`یکی از سرویس‌های «پرداخت به ازای مصرف» شما به‌خاطر
موجودی کیف پول خاموش است؛ …`) — a top-up comes first. A request made again with its
key whose order is no longer to be paid is answered by that order before any of these is asked (or refused on
`idempotency_key`); one whose order is still to be paid meets them again.

It is ordered at the plan's price for the customer — the lowest of `price`, its first-purchase price while they have
bought no service yet ([first-purchase prices](Store-API-Shop.md#first-purchase-prices)) and its agent price for an
agent or a colleague ([agent prices](Store-API-Shop.md#agent-prices)) —, less the customer's largest automatic
discount and then their code ([discounts](Store-API-Shop.md#discounts)), the wallet judged by what is left. Show the
checkout at the plan's `offer_price` from the customer's own read of it, with the plan's `checkout_note` under it, and
the answer's `order.amount` as what was charged — its `pricing` says which price it was, `discounts` what was taken off,
and `priced` what it came to in the currencies the plan's price is written in ([prices in another
currency](#prices-in-another-currency)).

**A free plan** (`price` `"0.00"`, or a free first purchase, `first_purchase_price` `"0.00"`; a free test account is no
plan and no order: [test accounts](Store-API-After-Buying.md#test-accounts)) is taken, not paid: whichever way to pay `method_id` names, the shop's own wallet
settles it on the spot, taking nothing — no transfer, no line in the customer's wallet — and the answer is `settled`
with its service, its payment the wallet's at `"0.00"`. Show such a plan's checkout as one button («دریافت رایگان»),
sending the first of the ways to pay.

**A plan paid as it is used** (`billing` `usage`, [Store API: the shop](Store-API-Shop.md#a-plan-paid-as-it-is-used)) is
bought the same way, at its creation fee, and one without a fee is taken as a free plan is — but only by a request that
names its price per GB ([the price per GB shown](#the-price-per-gb-shown)). With a wallet at or below the
balance the shop stops such services at, it is sold all the same and made switched off, its `meter.state`
`off_for_balance`: `usage_starts_off` of [the wallet](Store-API-After-Buying.md#the-wallet) says so before the purchase —
show it, with the top-up beside it. That answer does not count a creation fee the wallet pays, so a wallet that the fee
empties makes the service switched off too.

### The price shown

The order is made at the price of the moment the request arrives. The price may have changed since the page was drawn
— a sale ended, or a first purchase was made meanwhile in the bot. So send `expected_amount`: the amount the customer
saw and confirmed — the plan's `offer_price` (an extra's: its option's `offer_price`,
[extra traffic, time and devices](#extra-traffic-time-and-devices)), or the `amount` of [the code's check](#discount-codes)
once they typed a code. It is whole Toman: a JSON number, or text read as [money a customer types](Store-API.md#conventions) is — the
API's own form (`"86400.00"`) too —, never the figure the shop's display shows («۸۶٫۴ ت»): send the amount as the API
wrote it.

- **The same price** — the order is made and paid as usual.
- **Another price now** — a `409` on `expected_amount` that names the price now (`قیمت این سفارش تغییر کرده و الان
  ۱۲۰٬۰۰۰ تومان است؛ اگر هنوز می‌خواهید، دوباره پرداخت کنید.`). Nothing is ordered, and nothing is charged. Read the plan
  again, show the new price, and let the customer confirm it: a new attempt, with a new key.
- **Left out** — or `null`, or blank: the order is made at the price of the moment, whatever it is, by the wallet too.

A request made again with its key whose order is still to be paid is held to that order's own amount. Show
`order.amount` once the answer comes. A service built, a renewal and extra traffic, time or devices take
`expected_amount` too, with the same answers; a top-up takes none — it is paid at the `amount` it names.

A price written in another currency is held the same way, by its Toman: a pricing rate that moved its Toman since the
page was drawn is this `409`. A sum a way asks in another currency is not held: it is what the checkout's link says
([prices in another currency](#prices-in-another-currency)).

### The price per GB shown

A plan paid as it is used has `0` for its price (or a creation fee), its traffic and its days, and the customer's wallet
then pays for every GB. A site that does not know the kind would sell it as free and unlimited, so its `POST /orders` must
say what the site showed: `expected_gb_price`, the plan's `gb_price` as the API wrote it (whole Toman, read as
`expected_amount` is).

```json
{ "plan_id": 9, "server_id": 1, "method_id": 1, "expected_amount": "0.00", "expected_gb_price": "5000.00" }
```

- **The same price per GB** — the order is made as usual.
- **Left out** — or `null`, or blank: a `422` on `expected_gb_price`, in words the customer can act on (`این پلن «پرداخت به
  ازای مصرف» است و هر گیگابایت مصرفش با قیمت ۵٬۰۰۰ تومان از کیف پول شما برداشته می‌شود، ولی این صفحه آن را نشان نداده
  است. …`). Nothing is ordered. Until the site shows `gb_price`, leave the plans whose `billing` is `usage` out of its list.
- **Another price per GB now** — a `422` on it too, naming the price now (`قیمت هر گیگابایت این پلن تغییر کرده و الان ۶٬۰۰۰
  تومان است؛ پلن را دوباره ببینید و اگر هنوز می‌خواهید، دوباره سفارش دهید.`). Read the plan again, show it, and let the
  customer confirm: a new attempt, with a new key.

A request made again with its key whose order is paid or closed is answered by that order, whatever the price per GB is
now; one whose order is still to be paid is held to the price now. For a plan by the term the field is ignored. The
[code's check](#discount-codes) does not ask for it: it orders nothing, and its `amount` is the creation fee's.

### The gifts shown

What comes with a plan ([the gifts that come with a plan](Store-API-Shop.md#gifts-that-come-with-a-plan)) may change as its
price may: an offer ends, its last use is taken, a code makes the wallet credit another sum. So a plan's purchase or renewal
says what was shown and what was picked:

```json
{ "plan_id": 3, "server_id": 1, "method_id": 1, "expected_amount": "72000.00", "gift_picks": [13], "expected_gifts": "5b1f0c3e" }
```

- `expected_gifts` — the `gifts_key` of what the customer saw: the picked location's in the catalogue, [the code's
  check](#discount-codes)'s once they typed a code, or [the renewal's preview](#a-renewal)'s. Send it without a gift too: an
  offer may have begun since, and its choice is then shown before it is given.
- `gift_picks` — the `id` of the gift picked in each `choice` offer, one for each, 20 at most. An offer left out gives the
  first of its gifts; an `all` or a `random` one is never picked from.

What comes back:

- **The same gifts** — the order is made, and its `gifts` say what became of each
  ([what came with an order](Store-API-After-Buying.md#what-came-with-an-order)).
- **Other gifts now** — a `409` on `expected_gifts` (`هدیه‌های این سفارش عوض شده است؛ دوباره ببینید و ادامه دهید.`).
  Nothing is ordered, and nothing is charged. Read the plan, the code's check or the preview again, show its gifts, and let
  the customer confirm: a new attempt, with a new key.
- **A gift that is not theirs to pick** — a `422` on `gift_picks`: not one of this order's (`هدیه انتخاب‌شده برای این
  سفارش نیست؛ یکی از هدیه‌های همین صفحه را انتخاب کنید.`), or two of one offer (`از این هدیه‌ها فقط یکی را می‌شود انتخاب
  کرد.`): show the gifts again and let them pick. No list of ids at all is the site's code (`هدیه‌های انتخاب‌شده درست
  فرستاده نشده است؛ صفحه را تازه کنید.`).
- **`expected_gifts` left out** — or `null`, or blank: the order is made with the gifts of the moment, whatever they are.

**With a key sent before.** An order paid, with support or closed is the answer whatever gifts the request asks, so one whose answer was
lost never pays twice. While its order is still to be paid, the request must ask that order's own: other `gift_picks` are a
`422` on `idempotency_key`, and an `expected_gifts` other than the order's — a later checkout found the same unpaid order and
gave it the gifts it showed — the `409` above; one that sends no `expected_gifts` takes what the order keeps. So a customer
who picks another gift needs a new key: it finds their unpaid order of the same thing and gives it the new pick, never a
second order.

An unpaid order that holds a gift only so many orders may have expires as soon as one made with a discount code does: its
`pay_until` says when. A service the customer builds, a renewal with a package built, extra traffic, time or devices and a
top-up come with no gifts (`gift_picks` with a package built is a `422` on it).

## A service the customer builds

While `shop.custom_services` of `GET /` is true, a customer may build a service of the traffic and days they choose
(«سرویس دلخواه», the main shop's alone — [Custom services](Custom-Services.md)) instead of picking a plan. Read what may
be built — anyone may:

`GET /custom-services` → `200`
```json
{
  "custom_services": {
    "offered": true,
    "traffic": { "tiers": [{ "from": 1, "price": "3000.00" }, { "from": 50, "price": "2500.00" }], "min": 1, "max": 500, "options": [10, 50, 100] },
    "days": { "tiers": [{ "from": 1, "price": "2000.00" }, { "from": 30, "price": "1500.00" }], "min": 1, "max": 90, "options": [30, 60] },
    "devices": 2,
    "servers": [{ "id": 1, "name": "آلمان" }, { "id": 2, "name": "فرانسه" }],
    "paused": null
  }
}
```

While `offered` is false — switched off, none of its servers can take a client now, or its tiers are written in a
currency with no usable rate now (`paused` says so in the customer's words; `null` for anything else:
[prices in another currency](#prices-in-another-currency)) — `servers` is empty. Every `tiers` and `options` are empty
too, unless only the servers are why: a built service may still be [renewed by them](#renewing-with-a-package-built).
Tiers written in another currency are shown in Toman, each price its whole Toman at the rate, rounded up; the quote adds the
GB's and the days' prices in that currency and turns the sum into Toman once, so it may come a few Toman under what the
tiers shown multiply to — show the quote's. Offer the `options` as buttons and any whole amount from `min` to `max` typed. A quantity is
priced **whole** at the `price` of the last tier whose `from` it reaches — 49 GB at 3,000 a GB, 50 GB at 2,500 —, and
the GB's price and the days' are added; you may show that as the customer types. The customer's own price, with their
discount and — once they type one — a code, is a quote, nothing ordered:

`POST /custom-services/quote` request
```json
{ "gb": 50, "days": 30, "server_id": 1, "discount_code": "NOWRUZ" }
```

`POST /custom-services/quote` → `200`
```json
{
  "quote": {
    "gb": 50, "days": 30, "devices": 2, "server_id": 1,
    "traffic_price": "125000.00", "days_price": "45000.00", "base": "170000.00",
    "discounts": [{ "source": "personal", "label": "تخفیف اختصاصی شما ۱۰٪", "amount": "17000.00", "percent": 10 }],
    "amount": "153000.00",
    "priced": {}
  }
}
```

`server_id` and `discount_code` are optional there. A built service is a purchase of no plan: only a sale of every plan
reaches it, and a code limited to certain plans or categories never does (one limited to servers holds once `server_id`
names one of them). Then buy it — `server_id` may be left out while `servers` holds one:

`POST /custom-services/orders` request
```json
{ "gb": 50, "days": 30, "server_id": 1, "method_id": 1, "name_mode": "custom", "client_name": "my_vpn", "discount_code": "NOWRUZ", "expected_amount": "153000.00" }
```

with its `Idempotency-Key`, answered as any checkout ([what a checkout answers](#what-a-checkout-answers)). Its order
has `plan` null and carries `traffic_bytes`, `days` and `devices` — its `package_name` says them in words, «سرویس دلخواه
· ۵۰ گیگ · ۳۰ روز» —; its delivered service has `plan` null too. `name_mode` and `client_name` name it as they name [a
purchase](#a-purchase)'s, on the server it is built on. The checks, each a `422` on its field:

1. `status` — `ساخت سرویس دلخواه الان در دسترس نیست.`: switched off, no tier, or none of its servers can take a client
   now; or, its tiers written in a currency with no usable rate now, its `paused` words — or, a price past the most at
   the rate now, `قیمت این سرویس به نرخ الان بیشتر از حد مجاز می‌شود و فروخته نمی‌شود؛ به پشتیبانی پیام بدهید.`
   ([prices in another currency](#prices-in-another-currency)). Read `GET /custom-services` again.
2. `server_id` — `سرور را انتخاب کنید.` left out among several, or `این سرور برای سرویس دلخواه در دسترس نیست.` —
   `این سرور پکیجی است؛ سرویس دلخواه روی آن ساخته نمی‌شود.` for a server that sells packages, which `servers` never
   lists.
3. `gb`, `days` — no whole number (`تعداد گیگابایت را با عدد و بدون اعشار بنویسید.`), or outside the bounds
   (`حجم را عددی بین ۱ تا ۵۰۰ گیگابایت بنویسید.`, `مدت را عددی بین ۱ تا ۹۰ روز بنویسید.`).
4. `name_mode` and `client_name`, `method_id`, `discount_code`, `expected_amount` (the quote's `amount`:
   [the price shown](#the-price-shown)), then the way to pay against the price, as for [a purchase](#a-purchase).

The limits, the `409`s, the `503` and the end date's bound (days that would end the service after 17 January 2038
(«۲۸ دی ۱۴۱۶»)) are a purchase's; a request made again with its key is answered by its order.

## A renewal

A service is renewed on its own plan at that plan's price today — its agent price for an agent or a colleague
([agent prices](Store-API-Shop.md#agent-prices)) —, or on another plan of its server the customer picks (**another
plan**, below). A renewal counts the period in use and the one it buys: a renewal bought before whose period has not
begun — a renewal ahead, the service's `renewal_ahead` — is replaced by the new one, its days and traffic dropped and its
money kept by the shop (**what it replaces**, below). Show the renewal first, with the plan's `checkout_note` under it:

`GET /subscriptions/{id}/renewal` → `200`
```json
{
  "renewal": {
    "method": "extend",
    "methods": ["extend", "reset_traffic"],
    "plan": { "id": 3, "name": "یک ماهه ۵۰ گیگ", "description": null, "checkout_note": null, "price": "120000.00", "traffic_gb": 50, "duration_days": 30, "duration_hours": 720, "devices": 2, "billing": "term", "gb_price": null },
    "custom": null,
    "price": "108000.00",
    "discounts": [{ "source": "personal", "label": "تخفیف اختصاصی شما ۱۰٪", "amount": "12000.00", "percent": 10 }],
    "after": {
      "term": { "duration_days": 60, "duration_hours": 1440, "starts_at": "2026-09-20T10:00:00+00:00", "expires_at": "2026-11-19T10:00:00+00:00", "awaits_first_use": false },
      "traffic": { "limit_bytes": 107374182400, "used_bytes": 42949672960, "remaining_bytes": 64424509440 },
      "next_period": { "ends_at": "2026-10-20T10:00:00+00:00", "bytes": 53687091200 },
      "devices": 2,
      "next_devices": null
    },
    "replaces": null,
    "priced": {},
    "gifts": [
      {
        "offer_id": 6,
        "name": "تمدید زودهنگام",
        "mode": "all",
        "first_purchase": false,
        "ends_at": null,
        "renew_by": "2026-10-15T10:00:00+00:00",
        "gifts": [{ "id": 21, "kind": "wallet", "amount": "20000.00", "traffic_gb": null, "percent": false, "max_amount": null, "plan_name": null, "code_days": null, "for_friend": false, "words": "۲۰٬۰۰۰ تومان شارژ کیف پول", "picked": false, "location_ids": null }]
      }
    ],
    "gifts_key": "e07d51b2"
  }
}
```

`price` is what it costs the customer today: the plan's price for them less their largest automatic discount, which
`discounts` says (none, or one). A code is applied as it is paid. `priced` is what that comes to in the currencies the
plan's price is written in, after the same discount ([prices in another currency](#prices-in-another-currency)): a
plan of 500,000 Toman with 7.00 dollars fixed reads `{ "USD": "5.60" }` under a 20% sale, and a dollar way asks that.

`gifts` is what comes with it at that price, as [the catalogue says it](Store-API-Shop.md#gifts-that-come-with-a-plan), and
`gifts_key` its key. The one above is for renewing early, until its `renew_by`
([renewing early](Store-API-After-Buying.md#renewing-early)). Pick from a `choice` with `?gift_picks=12,45` and preview
again: `after` already counts the days, traffic and devices surely given — the picked ones, or the first — but never what a
lucky box may give. A picked one no longer offered is passed over, the first shown `picked` in its place.

`after` is the service as the renewal would leave it, in a service's own shapes
([services](Store-API-After-Buying.md#services)), worked out from the shop's last copy of its server's numbers (the
renewal itself reads the server as it is paid). The service above runs until 20 October with 10 GB left of 50.
Renewed, it ends on 19 November, and its quota grows to 100 GB at once (60 GB left). When the current period ends on
20 October, what is left is cut to at most 50 GB: the 10 GB of the old period go then (`next_period`) — unless the
shop carries unused traffic, in which case `next_period` is `null`. The days left carry over: a running service gets
the plan's days on top of its end — the period in use's, once what it replaces is dropped (below) —, one waiting for
its first connection a longer term, and an expired one a new term from its next connection (its `after.term` then has
`awaits_first_use: true`, and no `starts_at` nor `expires_at` until that connection).

**What it replaces.** `replaces` is `null` while the service holds no renewal ahead. Otherwise it says what the renewal
drops as it is delivered — the renewals bought whose period has not begun, their days and traffic taken off the service
and their money **not** given back —, and `after` is the service with them dropped:

```json
"replaces": { "count": 1, "hours": 720, "days": 30, "bytes": 53687091200, "plans": ["یک ماهه ۵۰ گیگ"], "fingerprint": "3f9a1c2e" }
```

`count` is how many (more than one only for renewals bought before 0.13.0, which stacked), `hours` the hours they take
off the end and `days` the same in whole days, rounded up, `bytes` the traffic they take off (0 when they gave none),
`plans` their plans' names, oldest first («سرویس دلخواه» for a package built), and `fingerprint` what the renewal is sent
with. So a 30-day period with 30 days bought ahead (60 in all), renewed again with 15, comes to 45 — the period in use's
30 and the 15 bought —, not 75. A service waiting for its first connection counts its first term as the period in use: renewals bought while
it waits are ahead. On a server that sells packages nothing is ever ahead and `replaces` is always `null`: the panel
queues a package itself. Say it plainly beside the price, before the customer pays — what goes, and that its money does
not come back —, as the bot and the mini app do (the mini app asks once more on the pay tap).

Send its `fingerprint` as `expected_replaces` with the renewal: required while `replaces` is not `null`, left out (or
blank) while it is. Left out, or another than what the renewal replaces now — a renewal of the service delivered since
the page was drawn (in the bot, say), or the one ahead begun —, it is a `409` under `errors.expected_replaces`
(`وضعیت تمدید این سرویس عوض شده است؛ پیش‌فاکتور تازه را ببینید و اگر هنوز می‌خواهید، دوباره پرداخت کنید.`), nothing
ordered: read the preview again, show what it replaces now, and send the renewal again as a new attempt, **under a new
`Idempotency-Key`** ([the Idempotency-Key](#the-idempotency-key)). It matters most when the key came to a renewal still
open — a card's or a gateway's not paid yet, say, when another renewal of the service was delivered meanwhile: that
order was opened with what the old page showed, so its key keeps answering this `409`. The order keeps what its checkout
showed, and its delivery replaces nothing else (**a renewal overtaken**, below).

**The renewal method.** `methods` are the ways the shop renews (its admin switches them on); `method` is the one this
preview is by — the first of them unless you ask for another with `?method=`:

| `method` | the bot calls it | the term | the traffic |
|---|---|---|---|
| `extend` | «افزایش روز و حجم» | the plan's days on top of what is left | on top of the quota; the period's unused traffic as the shop carries it (above) |
| `reset_traffic` | «ریست حجم + افزایش روز» | the plan's days on top of what is left | counted afresh from the plan's: what was left is lost |
| `reset_time` | «ریست زمان + انتقال حجم» | the plan's, starting again now (`starts_at` now): the days left are lost | the plan's on top of what is left, whatever the shop carries |

**The devices.** `plan.devices` (or `custom.devices`) is the device limit the renewal gives, whatever the service has now
— the extra devices bought for its period count no more, nor an unlimited limit of its own. By `extend` and
`reset_traffic` a running service keeps its devices until the period in use ends (its end date, the same moment as
`next_period`'s) and has the plan's from then — `after.next_devices` says from when and how many, `null` when the limit
comes at once or stays as it is (the service's `next_devices` says it again once renewed); by `reset_time`, or for a
service ended by time or traffic, it has them at once; one still waiting for its first connection has them at once with
the extra devices bought for it on top.

With more than one, let the customer pick — the price is the same by each — and preview again with `?method=` to show
the `after` it leaves; send the one picked as `method` with the renewal (and with `POST /discount-codes/check`, for a
renewal). One the shop does not offer is `422` on `method` (`این روش تمدید در این فروشگاه نیست.`). With one, there is
nothing to pick and `method` may be left out. A request made again with its `Idempotency-Key` sends the same `method` while
its order is still to be paid (another is a `422` on `idempotency_key`); once paid or closed, that order answers whichever is
sent.

**On a server that sells packages** ([Servers](Servers.md#a-server-that-sells-packages)) the renewal buys the plan's
package again on the panel, whatever the method: `methods` holds `method` alone, nothing to pick. `after` shows what the
package gives, not the shop's working out — a service that ended starts it now, its traffic from nothing and its days
from now; a running one keeps the package in use and ends the package's days later —, `next_period` and
`next_devices` `null`. While its plan's package there is gone from the panel or no longer of the plan's terms, the
service is not `renewable`, and both refuse with the first `422` below.

Then `POST /subscriptions/{id}/renewal` `{ method_id, plan_id? | gb? + days?, method?, discount_code?,
expected_amount?, expected_replaces?, gift_picks?, expected_gifts? }`, with an `Idempotency-Key` (the ways to pay: `GET /payment-methods?for=renewal`),
answers a checkout ([what a checkout answers](#what-a-checkout-answers)). Send as `expected_amount` the preview's `price`
— or, with a code, the `amount` of its check ([the price shown](#the-price-shown)) —, as `expected_replaces` its
`replaces.fingerprint` (above), and as `expected_gifts` its `gifts_key`, or that of the code's check
([the gifts shown](#the-gifts-shown)). The preview and the renewal both refuse with `422` on `status`:

- `این سرویس را الان نمی‌شود تمدید کرد؛ به پشتیبانی پیام بدهید.` — switched off by support, gone from its server,
  a free test account (one brought from another bot with a plan too), its plan renewing nothing or taken out of renewals
  («در تمدید» off) while no other plan is offered, without a plan while neither a plan sold for renewal is sold on its
  server nor the builder is offered, or — in an agent's shop — more than the agent's traffic covers;
- `برای سرویس ali_1 یک تمدید در حال بررسی یا انجام است.` — another renewal of it is with support or being delivered;
- `قیمت این مورد به تتر است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.` — the plan it renews on is priced
  in a currency with no usable rate now (on `plan_id` for a plan named): it renews again once the rate is back
  ([prices in another currency](#prices-in-another-currency)).

As it is delivered, a service support switched off since fails the order, for support to finish or give the money back.

**A renewal overtaken.** Two checkouts of one service open at once — one in the bot, one here — may both be paid: the
first delivered becomes a renewal ahead the second's checkout never showed. The second is then **not delivered**:
nothing changes on the service, its order is `cancelled`, and its money goes to the customer's wallet — its payment
`paid`, with `to_wallet` and `not_renewed` true ([orders and payments](Store-API-After-Buying.md#orders-and-payments));
a free one moves no money. The customer gets a `payment_credited` notice, the report group hears it, and support's
screens say why. Landed within the request — paid from the wallet, say — or met by a request made again with its key,
the renewal answers a `409` with no field, in words that say where the money is: paid from the wallet
`این تمدید انجام نشد: این سرویس زودتر با سفارش دیگری تمدید شد که در پیش‌فاکتور شما نیامده بود. مبلغ آن به کیف پول شما
برگشت؛ …`, by card or online `… مبلغ آن به کیف پول شما واریز شد؛ …`, a free one with no word of money (`… اگر هنوز
می‌خواهید، پیش‌فاکتور تازه را ببینید و دوباره تمدید کنید.`). Read the service and the wallet again, show the message,
and offer to renew again: the new preview shows what it would replace. A renewal paid by card or online, whose order the
site waits on, lands the same way: its order turns `cancelled` with that payment ([what a checkout
answers](#what-a-checkout-answers)).

Both refuse a renewal that would end the service after 17 January 2038 («۲۸ دی ۱۴۱۶»), the last day the shop's dates
hold, with a `422` of no field (`تاریخ پایان سرویس نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد؛ مدت کوتاه‌تری انتخاب کنید.`). The
`POST` is refused as `POST /orders` is, too ([refusals and what to do](#refusals-and-what-to-do)): in an agent's shop
whose selling is suspended, a `503`, which the preview says as a `422` on `status` in the same words. Offer renewal
while the service's `renewable` is true — or, for a service without a plan, while its `picks_plan` is true (below) —,
or while its `plan_change` is true: with `renewable` false, its own plan renews it no more and the customer picks
another (**another plan**, below).

**Not yet.** A shop may hold a running service back until its period in use nears its end («آستانه مجاز تمدید»): its
`renewal_window` ([services](Store-API-After-Buying.md#services)) says whether it is `open`, and while it is not, what
opens it — `opens_at` (the moment the end of its period in use comes near enough), `days_before` (for one whose clock
waits for its first connection: so many days before the end date it will have), `traffic_percent` (once that share of
its period in use's traffic or less is left); whichever comes first, and with none of them its end. A renewal ahead
counts for neither — the next renewal replaces it —, so a service renewed ahead may be renewed again as its period in
use nears its end. A service that never ends by time waits on its traffic
alone, and is let in at once while the shop sets no percent or it has no quota. One whose traffic never runs out, while
the shop sets no days, waits for that share of its term instead: `opens_at` is when that much of it is left (before its
first connection, `days_before`). Until the window opens, the preview, the
renewal and a code's check are `422` on `status` saying from when: `تمدید این سرویس از ۲۳ مهر ۱۴۰۵، ۱۵:۳۰ یا وقتی ۲۰٪
از حجم یا کمتر مانده باشد ممکن است.` Keep the renewal button and show the same words beside it. An ended service may
always be renewed.

**A service without a plan** — one added by its link (`claimed_at`,
[adding a service by its link](Store-API-After-Buying.md#adding-a-service-by-its-link)), one built
([a service the customer builds](#a-service-the-customer-builds)) — is renewed on a plan
the customer picks among those its server sells for renewal — switched on and «در تمدید», a plan sold only in renewals
too, which `GET /plans` never lists ([what it sells](Store-API-Shop.md#what-it-sells)) —, and that plan becomes its own:
its next renewal, and «تمدید خودکار», are on it — or [with a package they build](#renewing-with-a-package-built). List
the choices first, each plan at what renewing on it costs the customer today:

`GET /subscriptions/{id}/renewal-plans` → `200`
```json
{
  "plans": [
    { "id": 3, "name": "یک ماهه ۵۰ گیگ", "description": null, "checkout_note": null, "price": "120000.00", "renewal_price": "108000.00", "discounts": [{ "source": "personal", "label": "تخفیف اختصاصی شما ۱۰٪", "amount": "12000.00", "percent": 10 }], "traffic_gb": 50, "duration_days": 30, "duration_hours": 720, "devices": 2, "billing": "term", "gb_price": null, "category_id": 4, "current": false, "priced": {}, "gifts": [], "gifts_key": "97d170e1" }
  ],
  "custom_services": true
}
```

Each says the category it is listed under (`category_id`, as [`GET /plans`](Store-API-Shop.md#what-it-sells) groups them; null for the
group without one), and the list comes in that order: show them by category as the bot does — it asks for the category
first when they are in more than one. Each says the `gifts` a renewal onto it brings, and their `gifts_key`, as the preview
does.

Then pass the one picked as `plan_id`: `GET /subscriptions/{id}/renewal?plan_id=3` previews it, and the `POST` body
carries it too (and `POST /discount-codes/check`'s, for a renewal). Without it both are `422` on `plan_id` (`یک پلن برای
تمدید این سرویس انتخاب کنید.`), and one not in the list is `422` on it too (`این پلن برای تمدید این سرویس در دسترس
نیست.`); while no plan on sale is sold on its server the list is empty — and, the builder not offered either, the
renewal is refused on `status`, as above. While the service cannot be renewed now — not at all, not yet (its window), or
a renewal of it under way — the list is empty and `custom_services` false: the renewal would be refused. A service with
its own plan lists that plan first (`current` true; false on every other) — then, while its `plan_change` is true, the
plans it may change to (below) —, and `custom_services` is false for it; `plan_id` may be left out for it (its own plan),
and sent it must be one of the list — another is `422` on `plan_id`, so a page drawn before the service's first renewal
never pays for a plan it did not show. A request made again with its `Idempotency-Key` sends the same `plan_id`: another
one is `422` on `idempotency_key`; one with no `plan_id` renews on the plan its order was made on — the service's own
then, which a renewal onto another may have moved since.

**Another plan.** While the service's `plan_change` is true — the shop lets customers change plan as they renew («تغییر
پلن در تمدید», on by default) and another plan is offered —, a service with a plan may be renewed onto another plan of
its server **sold on the same inbounds** as its own plan there (both on the whole server, or on the same inbounds
picked): its client stays where it is, so a plan of other inbounds is another product and is not offered. On a server
without inbounds, or one that sells packages, every plan of the server sold for renewal is offered. `GET …/renewal-plans`
lists its own plan first, then the others in the catalogue's order: show its own picked to start with, as the mini app
does («پلن فعلی»), and preview and send the one picked as `plan_id`. It costs that plan's renewal price — its agent
price, the automatic discounts and a code as for that plan (`POST /discount-codes/check` with the same `plan_id`) —, and
once delivered the service is on it: its next renewals, and «تمدید خودکار», follow it. A service whose own plan renews it
no more — «در تمدید» off, or renewing nothing — while others are offered has `renewable` false and `plan_change` true: it
must pick, `plan_id` left out being `422` on it (`یک پلن برای تمدید این سرویس انتخاب کنید.`); with none offered it is
refused on `status`, as above. While the shop's switch is off, `plan_change` is false, the list holds its own plan alone,
and another `plan_id` is `422` on `plan_id` (`این پلن برای تمدید این سرویس در دسترس نیست.`). A service without a plan
keeps picking among every plan its server sells for renewal, whatever the switch.

### Renewing with a package built

While `custom_services` of `GET …/renewal-plans` is true — the service has no plan, and the shop's builder is on,
whether or not one of its servers takes a new service now (`shop.custom_services`) —, the customer may renew it with the traffic and days they choose instead, as the bot's «🛠
تمدید با سرویس دلخواه» does: read the bounds, buttons and tiers from `GET /custom-services` (its `servers` play no part —
a renewal makes no new client), then send `gb` and `days` in place of `plan_id`:
`GET /subscriptions/{id}/renewal?gb=50&days=30` previews it, and the `POST` body and `POST /discount-codes/check`'s (for
a renewal) carry them too:

```json
{
  "renewal": {
    "method": "extend",
    "methods": ["extend"],
    "plan": null,
    "custom": { "gb": 50, "days": 30, "devices": 2, "traffic_price": "125000.00", "days_price": "45000.00" },
    "price": "170000.00",
    "discounts": [],
    "after": { "…": "as above" },
    "priced": {}
  }
}
```

It is priced by the builder's tiers, discounted as a renewal of no plan — a sale for renewals of every plan, the
customer's own percent or tier, and a code not limited to certain plans or categories (one limited to servers holds on
the service's own server) —, by any of the shop's `methods`, inside its window. It adds the package and gives the builder's `devices`
(from when, as a plan's: [a renewal](#a-renewal)). Its order has `plan` null and carries `traffic_bytes`, `days` and
`devices`. The service it renews **keeps having no plan**, so `picks_plan` stays true, its next renewal is picked
again, and `auto_renew.offered` stays false ([automatic renewal](Store-API-After-Buying.md#automatic-renewal)). The
refusals, each a `422`:

1. `status` — `ساخت سرویس دلخواه الان در دسترس نیست.` while the builder is off (read `GET …/renewal-plans`
   again), or the renewal's own refusals above.
2. `gb`, `days` — the builder's: no whole number, or outside its bounds (`حجم را عددی بین ۱ تا ۵۰۰ گیگابایت بنویسید.`);
   `gb` also for a service renewed on its own plan (`این سرویس با پلن خودش تمدید می‌شود.`).
3. `plan_id` — sent beside them (`برای تمدید یا یک پلن انتخاب کنید یا حجم و مدت دلخواه را، نه هر دو.`); and, neither sent
   while either may be, `یک پلن برای تمدید این سرویس انتخاب کنید، یا حجم و مدت دلخواه را.`.

A request made again with its `Idempotency-Key` sends the same `gb` and `days`: another package is `422` on
`idempotency_key`.

## Extra traffic, time and devices

«حجم، زمان و کاربر اضافه»: more traffic (whole GB), more time (whole days) or more devices at once (whole devices, «کاربر
اضافه» — the service's IP limit) for one of the customer's services, each bought on its own, on top of what the service
has — as the bot's «🔋 حجم اضافه», «⏳ زمان اضافه» and «👥 کاربر اضافه» sell them —, at its plan's own prices when it
has some, else the shop's. Offer each while the service's `extras.traffic`, `extras.time` or `extras.devices` is true
([services](Store-API-After-Buying.md#services)), and read what may be bought when the customer opens it:

`GET /subscriptions/{id}/extras` → `200`
```json
{
  "extras": {
    "traffic": {
      "price": "2000.00",
      "offer_price": "1800.00",
      "discount": { "source": "personal", "label": "تخفیف اختصاصی شما ۱۰٪", "percent": 10, "ends_at": null },
      "options": [
        { "quantity": 10, "price": "18000.00", "offer_price": "16200.00", "priced": {} },
        { "quantity": 50, "price": "100000.00", "offer_price": "90000.00", "priced": {} }
      ],
      "custom": { "min": 1, "max": 100 },
      "days": null,
      "offer_priced": {}
    },
    "time": {
      "price": "1000.00",
      "offer_price": "900.00",
      "discount": { "source": "personal", "label": "تخفیف اختصاصی شما ۱۰٪", "percent": 10, "ends_at": null },
      "options": [
        { "quantity": 7, "price": "7000.00", "offer_price": "6300.00", "priced": {} },
        { "quantity": 30, "price": "25000.00", "offer_price": "22500.00", "priced": {} }
      ],
      "custom": { "min": 1, "max": 60 },
      "days": null,
      "offer_priced": {}
    },
    "devices": {
      "price": "18000.00",
      "offer_price": "16200.00",
      "discount": { "source": "personal", "label": "تخفیف اختصاصی شما ۱۰٪", "percent": 10, "ends_at": null },
      "options": [
        { "quantity": 1, "price": "18000.00", "offer_price": "16200.00", "priced": {} },
        { "quantity": 2, "price": "30000.00", "offer_price": "27000.00", "priced": {} }
      ],
      "custom": { "min": 1, "max": 5 },
      "days": 18,
      "offer_priced": {}
    }
  },
  "paused": null
}
```

- `traffic` is counted in GB, `time` in days, `devices` in devices; a kind is `null` while none of it may be bought for
  this service — the shop sells none (it starts with none on sale), or the service cannot take it (below).
- Every price comes twice, as a plan's does: `price`, the shop's, and `offer_price`, what the customer's order is
  charged — less their largest automatic discount, which `discount` names: a sale on the extras of the service's plan
  (for a service without a plan, a sale of every plan), their own percent or their loyalty tier's, in a plan's own
  shape ([discounts](Store-API-Shop.md#discounts)); `null` for none, and then `offer_price` is `price`. Show
  `offer_price`, with `price` beside it while they differ. A discount code comes off at checkout.
- `price` and `offer_price` at the top are one GB's, one day's or one device's; both `null` while only the `options` are
  sold.
- `options` are the amounts offered as buttons, the smallest first, each with what it costs: a price of its own, or
  `price` times it — and its `offer_price`, the amount to show and to send as `expected_amount`.
- `days` — devices alone: the shop prices them for 30 days, and a service pays its share for the days it has left — to
  its end date (whole days, a part of one counting as one, at least 1), its whole term while it waits for its first
  connection, 30 for one that never ends. Every price of `devices` is already that share, rounded up to whole Toman.
  Above, the shop sells a device at 30,000 and two at 50,000 for 30 days; the service has 18 days left, so they cost
  18,000 and 30,000 (16,200 and 27,000 to this customer, after their 10%). Say "for the 18 days left". A custom count costs its whole price prorated and rounded up once, so
  it may come a Toman or so under `price` times it — the checkout and the code check say it exactly. `null` for
  traffic and time.
- `custom`, while not `null`: any whole amount from `min` to `max` may be bought, at `price` each — show a field for it,
  and its cost as it is typed. A typed amount is charged as a whole: `price` times it (a custom count of devices
  prorated as a whole), less `discount.percent` of that (the discount rounded down to whole Toman) — so it may come a
  Toman or so under `offer_price` times it. `null`: the `options` alone.
- `offer_priced` and each option's `priced` — a list written in another currency (the plan's own extras in the plan's
  «ارز قیمت», else the shop's in its extras currency): what a unit and each option cost the customer there, after the
  same discount, by code ([prices in another currency](#prices-in-another-currency)); `{}` for a list in Toman, and
  always for devices (prorated: a way in another currency converts their Toman). Such a list's prices here are Toman:
  each unit's whole Toman at the rate, rounded up, an option's at its own. An amount typed comes to `offer_priced` times
  it, each currency at its decimals, while `discount` is `null`; under a discount the order takes the share off the
  whole written price and rounds once — 7 GB at 0.03 Tether with 10% off asks 0.19, not 7 × 0.03 less 10% rounded a
  unit at a time —, so for a typed amount under a discount name the way's currency alone, or ask
  `POST /discount-codes/check` for its exact `priced`; the checkout's link says the sum asked.
- `paused` — beside `extras`: why the extras the service could take are not offered now for their list's currency (its
  rate not usable, or a price past the most at the rate now), in the customer's words; `null` otherwise, and for a kind
  simply not sold.
- In an agent's shop, no more traffic than the agent still has to sell is offered: the amounts above it go, and
  `custom.max` comes down to it. Time, likewise, is held to the days that keep the service's end by 17 January 2038
  («۲۸ دی ۱۴۱۶»), the last day the shop's dates hold.

Which services take them: an active or ended one — not one support switched off, nor one gone from its server. Traffic
while it has a quota and its time has not run out — one whose traffic ran out runs again with it; time while it has a
term and its traffic has not run out — one whose time ran out starts again, its days counted from its next connection.
Devices while it has a device limit (its `devices` above 0) and neither its time nor its traffic has run out, on a
server whose panel enforces the limit — not on Marzban, PasarGuard, Hiddify Manager, S-UI, F-UI, Guard, Marzneshin,
WGDashboard or wg-easy, nor on a custom panel whose recipe keeps none, and on Eylandoo a service of more than 99 devices,
on IBSng of more than 254, counts as unlimited —; they last until the period in use ends (`days`), and a renewal brings
its plan's limit. One that ran out on both counts is a [renewal](#a-renewal)'s.

Then `POST /subscriptions/{id}/extra-traffic` `{ gb, method_id, discount_code?, expected_amount? }`,
`POST /subscriptions/{id}/extra-time` `{ days, method_id, discount_code?, expected_amount? }` or
`POST /subscriptions/{id}/extra-devices` `{ devices, method_id, discount_code?, expected_amount? }`, with an
`Idempotency-Key` (`GET /payment-methods?for=extra_traffic`, `for=extra_time` or `for=extra_devices`; the wallet pays
them as it pays a purchase):

`POST /subscriptions/{id}/extra-traffic` request
```json
{ "gb": 10, "method_id": 1, "expected_amount": "16200.00" }
```

The amount is a whole number: a JSON number, or the text a customer typed (`"۱۰"` is fine). The checks run one at a
time, in this order, each a `422` on its field (but the `409` of step 5):

1. `status` — the service cannot take it: `این سرویس فعال نیست؛ به پشتیبانی پیام بدهید.` (switched off by support,
   gone from its server), `حجم این سرویس نامحدود است.`, `زمان این سرویس نامحدود است.`, `زمان این سرویس تمام شده است؛
   اول زمانش را بخرید یا سرویس را تمدید کنید.` (traffic or devices for one whose time ran out), `حجم این سرویس تمام شده
   است؛ اول حجمش را بخرید یا سرویس را تمدید کنید.` (time for one whose traffic ran out), `تعداد کاربر این سرویس نامحدود
   است.`, `سرور این سرویس تعداد کاربر را محدود نمی‌کند؛ کاربر اضافه برایش فروخته نمی‌شود.` (devices on a Marzban,
   PasarGuard, Hiddify Manager, S-UI, F-UI, Guard, Marzneshin, WGDashboard or wg-easy server, or on a custom panel whose
   recipe keeps no limit).
2. `gb`, `days` or `devices` — none sold for this service now (`این فروشگاه برای این سرویس حجم اضافه نمی‌فروشد.`, or
   `زمان اضافه`, `کاربر اضافه`); no whole number (`تعداد گیگابایت را با عدد و بدون اعشار بنویسید.`, or `روز`, `کاربر`);
   or an amount not on offer, with what is, each at what the customer's order is charged for it (`این مقدار فروخته
   نمی‌شود؛ حجم اضافه بین ۱ تا ۱۰۰ گیگابایت بنویسید، یا یکی از این‌ها را بخرید: ۱۰ گیگابایت (۱۶٬۲۰۰ تومان)، ۵۰ گیگابایت
   (۹۰٬۰۰۰ تومان).`) — read the offer again.
3. `method_id` — as for a purchase.
4. `discount_code` — as for a purchase ([discount codes](#discount-codes)). What it costs is that amount's price less the
   customer's largest automatic discount (a sale that reaches the service's plan, their own percent or their loyalty
   tier's), then the code.
5. `expected_amount` — as for a purchase ([the price shown](#the-price-shown)): the price after those discounts — the
   option's `offer_price`; for an amount typed, `price` times it less `discount.percent` of that (the discount rounded
   down to whole Toman); with a code, the `amount` of its check. `price` — the shop's, before the automatic discount —
   is the `409` while a discount applies, which names the price charged.
6. The way to pay against that price — its bounds, its cards' room, one receipt at a time, the wallet short —, as for
   [a purchase](#a-purchase).

Then the unpaid-order cap of [the Idempotency-Key](#the-idempotency-key); a request made again with its key whose order
is no longer to be paid is answered by that order before any of these is asked, whatever the prices say since.

The answer is a checkout ([what a checkout answers](#what-a-checkout-answers)) of an order of type `extra_traffic`,
`extra_time` or `extra_devices`, its `traffic_bytes`, `days` or `devices` what it brings. Paid from the wallet, it is
`settled` with the service as it now stands in `subscription`: its quota grown by the GB — counted on from what it used,
where that ran past the quota —, its end moved by the days — or, its time run out, a new term from its next connection
(`awaits_first_use` true) —, or its `devices` grown by those bought. By card, the extra is added once support approves
the receipt. As it is added the server is read again: a service switched off since, or run out on the other count,
fails the order, for support to finish or give the money back.

## Discount codes

A code the customer types («کد تخفیف») goes with the ordering request as `discount_code` — any case, Persian digits too —
on a purchase, a renewal, extra traffic, time or devices (never a top-up). It is applied to what the customer's automatic
discount left ([discounts](Store-API-Shop.md#discounts)): a percent (held to its cap), a fixed number of Toman, or the
whole amount — a code that takes it all is a free order, `settled` at `"0.00"`. It holds while it is the shop's,
switched on, inside its window (an "hourly" code ends at an hour), for that kind of order, plan and server (a renewal's
and an extra's: their service's), for a customer who has bought nothing when it says so (a purchase refunded since counts
as none, as for [first-purchase prices](Store-API-Shop.md#first-purchase-prices)), for an order of at least its least,
and while it has uses left — in all, and for this customer. Each refusal is a `422` on `discount_code`, worded for
the customer: show it under the code's field. A customer the customers' perks do not reach (`GET /me`'s `perks` false)
takes no code at all (`کد تخفیف برای حساب همکارها فعال نیست.`): offer them no code field.

Quote it before the customer pays: `POST /discount-codes/check` — the same quote their order would be made at, nothing
ordered:

`POST /discount-codes/check` request
```json
{ "code": "nowruz", "for": "purchase", "plan_id": 3, "server_id": 1 }
```

`for` is `purchase` (`plan_id`, and `server_id` once a location is picked — a code for some servers alone is refused
until it is), `renewal` (`subscription_id`; the `plan_id` picked — for one without a plan, or another plan while its
`plan_change` is true —, or the `gb` and `days` of a package built) or `extra_traffic` / `extra_time` / `extra_devices` (`subscription_id` and
`gb` / `days` / `devices` — devices at their share for the days the service has left, as `GET …/extras` shows them).

`POST /discount-codes/check` → `200`
```json
{
  "quote": {
    "base": "120000.00",
    "discounts": [
      { "source": "sale", "label": "فروش ویژه نوروز ۲۰٪", "amount": "24000.00", "percent": 20 },
      { "source": "code", "label": "کد NOWRUZ", "amount": "9600.00", "percent": 10 }
    ],
    "amount": "86400.00",
    "priced": {},
    "gifts": [
      {
        "offer_id": 4,
        "name": "هدیه نوروز",
        "mode": "choice",
        "first_purchase": false,
        "ends_at": "2026-03-21T20:30:00+00:00",
        "renew_by": null,
        "gifts": [
          { "id": 12, "kind": "days", "amount": "5", "traffic_gb": null, "percent": false, "max_amount": null, "plan_name": null, "code_days": null, "for_friend": false, "words": "۵ روز زمان اضافه", "picked": true, "location_ids": null },
          { "id": 13, "kind": "wallet", "amount": "8640.00", "traffic_gb": null, "percent": false, "max_amount": null, "plan_name": null, "code_days": null, "for_friend": false, "words": "۸٬۶۴۰ تومان شارژ کیف پول", "picked": false, "location_ids": null }
        ]
      }
    ],
    "gifts_key": "c42e90ab"
  }
}
```

`priced` is what `amount` comes to in the currencies the price is written in, after the same discounts — the code's
too ([prices in another currency](#prices-in-another-currency)).

`gifts` and `gifts_key` are what comes with it at that `amount` — wallet credit that is a percent follows the code —: show
them in place of the plan's own, and send this `gifts_key` with the order that carries the code
([the gifts shown](#the-gifts-shown)). `gifts_key` is `null` for a purchase named without `server_id` while its locations
give different gifts, and for an extra, which comes with none.

A code an order gave the customer («هدیه همراه خرید») is typed as any other. List them with `GET /discount-codes` and offer
each for a tap ([codes their orders gave them](Store-API-After-Buying.md#codes-their-orders-gave-them)).

A code that does not hold is a `422` on `code`, worded for the customer; the rest of the request is refused as the
checkout's own would be (`plan_id`, `server_id`, `status`, `gb`, `days`, `devices`, a `404` for a service not theirs) —
in an agent's shop whose selling is suspended, a renewal or an extra on `status` where the checkout answers `503`.

- **Its uses.** A use is an order made with the code that is neither cancelled nor refunded. An order nobody pays gives
  its use back as it is cancelled or expires — an order made with a code expires once the shop's hold is over (60
  minutes by default, set by the shop), sooner than any other unpaid order —, and a refunded order gives its use back
  too. The customer's own order still to be paid is not counted against them while they come back to the same checkout;
  the last use is taken as the order is made, so of two customers paying at once one gets it — the other's request is
  refused on `discount_code`, nothing ordered. A new order whose use is held by the customer's own other unpaid order
  (another checkout of theirs) is refused naming that order: `این کد تخفیف روی سفارش پرداخت‌نشده دیگری از شما ثبت است
  (سفارش #53)؛ آن سفارش را پرداخت کنید، یا صبر کنید تا مهلت پرداختش تمام شود و کد آزاد شود.`
- **A first purchase only.** A code for a first purchase only is checked again as its order is delivered: one whose
  customer had another purchase paid first meanwhile is never delivered — the order is `cancelled` and its money goes to
  the customer's wallet (its payment `to_wallet`, the `note` why); a checkout paid at once is answered `409` with those
  words —, as [two at once](Store-API-Shop.md#first-purchase-prices) at the first-purchase price.
- **Guessing.** Each code that does not hold — here and on the ordering requests — costs one of the customer's 20 an
  hour; then a `429` with `Retry-After`, whatever is typed.
- **Made again.** A request made again with its `Idempotency-Key` is answered by its order, whatever the code says now.
- **What the order says.** `discount_amount` (Toman taken off), `discounts` (each line, the automatic one first) and
  `discount_code` (`{ id, code }`, `null` for none) — on the checkout's answer and every order read.

## A wallet top-up

`POST /wallet/top-up` request
```json
{ "amount": "50000.00", "method_id": 2 }
```

`amount` is whole Toman: a JSON number, the text a customer typed (`"۵۰٬۰۰۰ تومان"` and `"۵۰ هزار"` are fine:
[conventions](Store-API.md#conventions)), or an amount as this API writes one — `GET /wallet`'s presets as they are
(`"50000.00"`; a fraction other than `.00` is refused). Where the shop's display drops zeros or counts Rial, read what
the customer typed in the unit they see and send the Toman it makes — «۵۰» typed where «۵۰ ت» shows, sent as it is,
would be 50 Toman — and show the full Toman beside it before they pay
([showing a price](Store-API-Shop.md#showing-a-price)). It must be within `GET /wallet`'s `top_up.min` and
`top_up.max` (`422` on `amount`, e.g. `مبلغ شارژ باید بین ۱۰٬۰۰۰ تومان و ۵۰۰٬۰۰۰٬۰۰۰ تومان باشد.`). It is paid any
way but the wallet that takes the amount (`GET /payment-methods?for=wallet_topup&amount=…`); the wallet is `422` on
`method_id` (`کیف پول با خودش شارژ نمی‌شود؛ روش دیگری انتخاب کنید.`). Once paid, the amount lands on the balance.

Paid by card, a top-up may ask a few Toman more than `amount`, at random — while the shop adds such a sum to card-to-card
top-ups, so each transfer is a different amount and its receipt is told apart: `transfer.amount` (and the payment's
`amount`) is then, say, `"50037.00"` while `order.amount` stays `"50000.00"`. Show `transfer.amount` as what to transfer;
the whole of it lands on the balance once approved.

Paid online, the gateway's page may ask more than `amount` — a few Toman of the gateway's own, to tell its transfers
apart, and the gateway's fee the shop passes on to customers (`link.fee`): show `link.amount` as what to pay (some pages
ask in their own terms: [paying online](#paying-online)). `amount` — the order's, and its
payment's — is what lands on the balance once the gateway says it was paid; the rest is the gateway's. A way asked in
another currency asks the top-up's Toman converted (`link.currency_amount`; a top-up's `priced` is always `{}`), and
lands what those were worth at the rate it was asked at — never more than `amount`.

## What a checkout answers

Every ordering request answers `{ "checkout": { outcome, order, transfer, link, subscription } }`:

| `outcome` | `order.status` | Meaning | The site |
|---|---|---|---|
| `settled` | `fulfilled` | paid from the wallet and delivered | show `subscription` — for a purchase the new service, for a renewal the renewed one, for extra traffic, time or devices the service with it: its link and a QR code of it, or its configs, whichever its server delivers ([services](Store-API-After-Buying.md#services)) |
| `settled` | `failed` | paid, but not delivered: `order.failure` says why ([below](#why-an-order-failed)) — a failed delivery support finishes (the money is not lost), or an order never to be delivered whose payment support settles | by `order.failure`: "Paid — support is finishing your order", or that it will not be delivered and support will settle the payment; with a link to the order |
| `transfer` | `pending` | pay by card: `transfer` says where | show the card and the receipt upload for `transfer.payment_id` ([the receipt](#card-transfer-and-the-receipt)) |
| `link` | `pending` | pay on an online gateway's page: `link` says where — or, while `link.coin` is there, send that coin | send the customer to `link.url`, then wait for the gateway's word ([paying online](#paying-online)); with a `coin`, show what to send ([there](#a-payment-made-straight-on-a-blockchain)). First look at the payment in `order`: a request made again may answer one with `money_in`, not to be paid again unless the payment's own `link` is there ([money in](#money-in-not-settled-yet)) |
| `processing` | `paid` or `processing` | paid, its delivery under way | read `GET /orders/{id}` every few seconds until `fulfilled` or `failed` — or, a renewal another overtook, `cancelled` with a payment `not_renewed` ([a renewal overtaken](#a-renewal)) |

A request made again with its key answers its order as it stands now, so it may also be `settled` with a card order
since approved, or with `refunded` — or the `409` of [the Idempotency-Key](#the-idempotency-key), once the order was
cancelled, or a renewal's own `409` once it went to the wallet ([a renewal](#a-renewal)); go by `order.status`. A `transfer` whose payment already has its receipt (`awaiting_review`) means it is with
support. `transfer` and `link` are `null` for every other outcome. Support's own notes on an order are never in the
answer: `order.failure` says in a word why a `failed` one failed.

`order.gifts` says what came with a plan, gift by gift
([what came with an order](Store-API-After-Buying.md#what-came-with-an-order)). `subscription` is the order's own service
alone: a free service among its gifts is an order of its own, and the shop sends the customer its card.

### Why an order failed

Every order — here, in `GET /orders` and in `GET /orders/{id}` — has `failure`: `null` unless its `status` is `failed`,
else one of these. Word it for the customer; the bot tells them the same.

| `failure` | What happened | What the customer reads |
|---|---|---|
| `delivery` | the delivery failed — a server out of reach, say | paid; support finishes it, nothing to pay again |
| `first_purchase_used` | made at the [first-purchase price](Store-API-Shop.md#first-purchase-prices) or with a code for a first purchase only, and another purchase of theirs was paid before it: it is no longer their first purchase | paid, but never delivered; support settles the payment with them |
| `service_changed_hands` | a renewal or extras for a service that support handed to another customer after the order was made: nothing is added to that service | paid, but nothing added — the service is no longer theirs; support settles the payment with them |

Only a `delivery` failure is delivered later, once support retries it; a `first_purchase_used` or
`service_changed_hands` order is never delivered. These two are rare: such an order is normally `cancelled` instead, its
money in the wallet ([orders and payments](Store-API-After-Buying.md#orders-and-payments)); it is `failed` when the shop
cannot be sure nothing was delivered, or when it was paid before version 0.13.0.

`POST /orders` → `200`
```json
{
  "checkout": {
    "outcome": "settled",
    "order": {
      "id": 51,
      "type": "purchase",
      "status": "fulfilled",
      "failure": null,
      "amount": "120000.00",
      "pricing": "regular",
      "discount_amount": "0.00",
      "discounts": [],
      "discount_code": null,
      "created_at": "2026-10-07T12:00:00+00:00",
      "fulfilled_at": "2026-10-07T12:00:03+00:00",
      "plan": { "id": 3, "name": "یک ماهه ۵۰ گیگ" },
      "package_name": "یک ماهه ۵۰ گیگ",
      "server": { "id": 1, "name": "آلمان" },
      "subscription": { "id": 17, "name": "ali_2" },
      "traffic_bytes": null,
      "days": null,
      "devices": null,
      "pay_until": null,
      "priced": {},
      "payments": [
        {
          "id": 88,
          "method": { "id": 1, "label": "کیف پول", "kind": "instant", "min_amount": null, "max_amount": "5000000.00", "currency": "IRT", "currency_amount": null },
          "status": "paid",
          "amount": "120000.00",
          "created_at": "2026-10-07T12:00:00+00:00",
          "paid_at": "2026-10-07T12:00:00+00:00",
          "receipt": null,
          "note": null,
          "reference": null,
          "held": false,
          "money_in": false,
          "money_short": false,
          "takes_transaction": false,
          "unasked": false,
          "to_wallet": false,
          "not_renewed": false,
          "link": null,
          "currency": null,
          "currency_amount": null
        }
      ],
      "gifts": [],
      "gift_of": null
    },
    "transfer": null,
    "link": null,
    "subscription": {
      "id": 17,
      "name": "ali_2",
      "label": null,
      "status": "active",
      "is_test": false,
      "claimed_at": null,
      "plan": { "id": 3, "name": "یک ماهه ۵۰ گیگ" },
      "server": { "id": 1, "name": "آلمان" },
      "link": "https://sub.example.net/sub/8f1c2e7a9b0d",
      "configs": null,
      "configs_offered": true,
      "configs_inside_link": true,
      "credentials": null,
      "delivery": "subscription",
      "traffic": { "limit_bytes": 53687091200, "used_bytes": 0, "remaining_bytes": 53687091200 },
      "term": { "duration_days": 30, "duration_hours": 720, "starts_at": null, "expires_at": null, "awaits_first_use": true },
      "ended_at": null,
      "removes_at": null,
      "auto_renew": { "on": false, "offered": true, "days_before": 2 },
      "renewable": true,
      "picks_plan": false,
      "plan_change": true,
      "renewal_ahead": null,
      "renewal_window": { "open": true, "opens_at": null, "days_before": null, "traffic_percent": null },
      "early_renewal": null,
      "devices": 2,
      "extras": { "traffic": true, "time": true, "devices": true },
      "link_rotation": true,
      "next_period": null,
      "next_devices": null,
      "metered": false,
      "meter": null,
      "deletable": false,
      "presence": null,
      "synced_at": "2026-10-07T12:00:03+00:00",
      "created_at": "2026-10-07T12:00:03+00:00"
    }
  }
}
```

`POST /orders` → `200`
```json
{
  "checkout": {
    "outcome": "transfer",
    "order": {
      "id": 52,
      "type": "purchase",
      "status": "pending",
      "failure": null,
      "amount": "120000.00",
      "pricing": "regular",
      "discount_amount": "0.00",
      "discounts": [],
      "discount_code": null,
      "created_at": "2026-10-07T12:10:00+00:00",
      "fulfilled_at": null,
      "plan": { "id": 3, "name": "یک ماهه ۵۰ گیگ" },
      "package_name": "یک ماهه ۵۰ گیگ",
      "server": { "id": 1, "name": "آلمان" },
      "subscription": null,
      "traffic_bytes": null,
      "days": null,
      "devices": null,
      "pay_until": "2026-10-09T12:10:00+00:00",
      "priced": {},
      "payments": [
        {
          "id": 89,
          "method": { "id": 2, "label": "کارت به کارت (ملت)", "kind": "manual", "min_amount": "10000.00", "max_amount": null, "currency": "IRT", "currency_amount": null },
          "status": "pending",
          "amount": "120000.00",
          "created_at": "2026-10-07T12:10:00+00:00",
          "paid_at": null,
          "receipt": null,
          "note": null,
          "reference": null,
          "held": false,
          "money_in": false,
          "money_short": false,
          "takes_transaction": false,
          "unasked": false,
          "to_wallet": false,
          "not_renewed": false,
          "link": null,
          "currency": null,
          "currency_amount": null
        }
      ],
      "gifts": [],
      "gift_of": null
    },
    "transfer": {
      "payment_id": 89,
      "amount": "120000.00",
      "amount_rial": "1200000",
      "card": "6037997700001119",
      "holder": "محمد کریمی",
      "bank": "ملت",
      "instructions": "شماره پیگیری را نگه دارید.",
      "contact": null,
      "auto_confirmed": false
    },
    "link": null,
    "subscription": null
  }
}
```

A wallet purchase, renewal or extra made on the site sends no notice: this answer is its confirmation. A free service that
came with it has one of its own, and so has a gift given later (`purchase_gifts`:
[notice types](Store-API-Notifications.md#notice-types)).

## Refusals and what to do

| Answer | Why | The site |
|---|---|---|
| `422` on `method_id`: `موجودی کیف پول کافی نیست؛ ۷۰٬۰۰۰ تومان کم است.` | the wallet (with an agent's credit) does not cover the price; nothing was ordered | offer a top-up or the card |
| `422` on `method_id`: `«کارت به کارت (ملت)» برای حساب شما فعال نیست؛ روش دیگری انتخاب کنید یا به پشتیبانی پیام بدهید.` (the way's own name) | support put the customer on that way's block list ([who may use a method](Payment-Methods.md#who-may-use-a-method)); nothing was ordered | read the ways to pay again — it is no longer among them — and offer the others |
| `422` on `method_id`, other words | that way cannot pay this kind of order now — switched off, or asking an older account, for this customer —, or it refused the payment | read the ways to pay again |
| `422` on `method_id`: `درگاه پرداخت الان در دسترس نیست؛ کمی بعد دوباره امتحان کنید یا روش دیگری را انتخاب کنید.` | an online gateway out of reach, or it would not open the payment; nothing was paid, the order stays open. A way paid straight on a blockchain or in Telegram Stars, which has no gateway, says `این روش پرداخت الان در دسترس نیست؛ …` | offer another way, or the same a little later ([paying online](#paying-online)) |
| `422` on `method_id`: `در دو روز گذشته پرداخت‌های زیادی با این روش باز کرده‌اید که هنوز پولی برای آن‌ها نرسیده است. …` or `این روش الان پرداخت تازه‌ای نمی‌پذیرد؛ …` | a way paid [straight on a blockchain](#a-payment-made-straight-on-a-blockchain): the customer has 20 unpaid payments of the last two days at that wallet, or the shop has no amount left to give one; nothing was paid, the order stays open | show the message, offer the other ways |
| `422` on `plan_id` | not on sale now (a plan sold only in renewals never is); for a renewal, no plan picked where one must be, or one not in `GET …/renewal-plans` | read the catalogue again (`GET /plans`, with the customer's token) — for a renewal, its plans |
| `422` on `server_id` | not on that location now, while another of the plan's sells it | read the plan again (`GET /plans/{id}`) and offer its `locations` |
| `422` on `server_id`, `plan_id` or `status`: `قیمت این مورد به تتر است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.` | priced in a currency with no usable rate now — or, in words of their own, a price that cannot be worked out, or passes the most, at the rate now ([prices in another currency](#prices-in-another-currency)); nothing was ordered | show the message; read the catalogue or the offer again — it sells again once the rate is back |
| `422` on `discount_code` | the code does not hold for this order, or its last use is held by another unpaid order of theirs ([discount codes](#discount-codes)); nothing was ordered | show the message under the code's field; without the code, the price is the plan's `offer_price` again |
| `422` on `amount` | a top-up outside the bounds | show the message |
| `422` on `gb`, `days` or `devices` | extra traffic, time or devices none of which is sold for the service now, an amount that is no whole number, or one not on offer | read the offer again (`GET /subscriptions/{id}/extras`) |
| `422` on `status` | a renewal not possible now, not yet (the shop's window: the message says from when), or one under way — or extra traffic, time or devices the service cannot take | show the message; link to the orders |
| `422` on `method` | a renewal method the shop does not offer (switched off since the page was drawn) | preview the renewal again and offer its `methods` |
| `422` on `expected_amount` | not an amount of whole Toman | the site's code: send the amount shown, as a number or as the API wrote it |
| `422` on `expected_gb_price` | a plan paid as it is used, its price per GB left out, not an amount of whole Toman, or another now ([the price per GB shown](#the-price-per-gb-shown)); nothing was ordered | the first two are the site's code: show `gb_price` and send it; another price now: read the plan again, show it, and let the customer confirm |
| `422` on `gift_picks` | a gift picked that is not this order's to pick, or two of one offer ([the gifts shown](#the-gifts-shown)); nothing was ordered | show the gifts again, let the customer pick, and send it under a new key |
| `422` on `idempotency_key` | a key reused for something else; or for the same thing by another `method_id`, on another location, under another name, by another renewal `method` or with other `gift_picks`, while its order is still to be paid (nothing was paid: [the Idempotency-Key](#the-idempotency-key)); or no key, or a malformed one | the same thing asked otherwise: send it again under a new key. Something else: the site's code — a key of its own for each thing bought, and look at `GET /orders` first, the earlier attempt may have gone through |
| `422`, no field: `سفارش‌های پرداخت‌نشده شما زیاد است؛ اول آن‌ها را پرداخت کنید یا بگذارید منقضی شوند.` | 5 unpaid orders open; nothing was ordered | link to the orders: pay one, or let it expire |
| `422`, no field: `کیف پول شما بدهی دارد؛ …` or `یکی از سرویس‌های «پرداخت به ازای مصرف» شما به‌خاطر موجودی کیف پول خاموش است؛ …` | a plan paid as it is used, by a customer whose wallet is below zero, or one of whose such services is off for the balance; nothing was ordered | show the message, offer a top-up |
| `422`, no field: `تاریخ پایان سرویس نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد؛ مدت کوتاه‌تری انتخاب کنید.` | a purchase, a service built or a renewal that would end its service after 17 January 2038 («۲۸ دی ۱۴۱۶»), the last day the shop's dates hold; nothing was ordered | offer a shorter plan or package |
| `422` on `status`: `پرداخت سفارش #53 برای بررسی به پشتیبانی رسیده است؛ …` | the order's online payment is [held for support](#a-payment-held-for-support): it is paid no other way meanwhile; nothing was charged | show the message, send the customer to support with the order's number |
| `422` on `status`: `پرداخت سفارش #53 به درگاه رسیده و در حال تایید است؛ …` or `تراکنش سفارش #53 پیدا شد و شبکه هنوز آن را تایید می‌کند؛ …` | [money is in](#money-in-not-settled-yet) on an earlier payment of the order with this way, not settled yet, and what it was paid on is not shown again: a page that opens once (Vandar's, PayStar's), or a coin's address; nothing was charged, no new page opened | show the message and the order, and wait: it ends by itself. Do not offer another way to pay |
| `422` on `status`: `برای پرداخت سفارش #53 واریزی رسید که به اندازه کل مبلغ نیست و مهلت این پرداخت تمام شده است. …` | the order's payment on a blockchain got a transfer with its comment, final and [less than the sum](#money-in-not-settled-yet), and its time is over (before that, the answer is its `link`); nothing was charged | show the message, and the way to support. Do not offer another way to pay |
| `422` on `status`: `فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد؛ …` | money in as above, on a payment opened under a merchant code or key changed since: the shop does not ask about it, so no waiting ends it | show the message, send the customer to support |
| `422` on `status`: `رسید سفارش #142 هنوز در حال بررسی پشتیبانی است؛ …` | a card while the shop takes one receipt at a time and the customer's last receipt (of that order) is still with support; nothing was ordered | show the message, link to that order; the wallet still pays |
| `409` on `expected_amount`: `قیمت این سفارش تغییر کرده و الان ۱۲۰٬۰۰۰ تومان است؛ اگر هنوز می‌خواهید، دوباره پرداخت کنید.` | the price now is not the `expected_amount` sent — a sale ended, a first purchase made elsewhere ([the price shown](#the-price-shown)); nothing was ordered | read the price again, show it, and let the customer confirm: a new attempt, with a new key |
| `409` on `expected_replaces`: `وضعیت تمدید این سرویس عوض شده است؛ پیش‌فاکتور تازه را ببینید و اگر هنوز می‌خواهید، دوباره پرداخت کنید.` | a renewal sent without the `fingerprint` of what it replaces, or with another than what it replaces now — another renewal delivered since the page was drawn ([a renewal](#a-renewal)); nothing was ordered | read the preview again, show what it replaces, and let the customer confirm: a new attempt, with a new key |
| `409` on `expected_gifts`: `هدیه‌های این سفارش عوض شده است؛ دوباره ببینید و ادامه دهید.` | the gifts that come with it now are not those shown — an offer ended or began, its last use was taken —, or, with a key sent before, not those its unpaid order keeps ([the gifts shown](#the-gifts-shown)); nothing was ordered | read the plan, the code's check or the preview again, show its gifts, and let the customer confirm: a new attempt, with a new key |
| `409`, no field: `این تمدید انجام نشد: …` | a renewal paid whose service got another renewal ahead its checkout did not show: not delivered, its order `cancelled` and its money in the wallet (a free one's: none) — the words say where ([a renewal overtaken](#a-renewal)) | show the message, read the service and the wallet again, and offer to renew again |
| `409` `این سفارش همین حالا جای دیگری پرداخت یا بسته شد؛ وضعیت آن را در سفارش‌ها ببینید.` | the order was paid or closed elsewhere in the same moment; nothing was charged | show the orders |
| `409` `این سفارش لغو شده است؛ پرداخت نشد یا پشتیبانی آن را لغو کرد. برای خرید دوباره، از نو شروع کنید.` | made again with its key, its order was cancelled since — by support, or unpaid for 48 hours (by default); nothing was charged | a new attempt, with a new key |
| `429` `درخواست قبلی همین سفارش هنوز در حال انجام است؛ چند ثانیه دیگر دوباره امتحان کنید.` | the first request with this key is still under way ([the Idempotency-Key](#the-idempotency-key)); nothing is known of the order yet | keep the key, wait `Retry-After` and send it again under it, never under a new one |
| `429` `درخواست‌های پرداخت زیادی فرستاده‌اید؛ ۸ دقیقه دیگر دوباره امتحان کنید.` | 30 ordering requests in 10 minutes | hold the pay button for `Retry-After` |
| `503` `فروشگاه فعلا سفارش نمی‌گیرد؛ کمی بعد دوباره سر بزنید.` | the shop takes no orders now (its bot switched off); nothing was ordered | say so; offer it again later |
| `503` `فروش این فروشگاه فعلا متوقف است؛ …` | an agent's shop whose selling the main shop suspended; nothing was ordered (a renewal's preview and a code's check say it as a `422` on `status`) | say so; the customer's services keep working, and a receipt for an earlier order is still taken |
| `404` | a service that is not this customer's | — |

`POST /orders` → `422`
```json
{
  "message": "موجودی کیف پول کافی نیست؛ ۷۰٬۰۰۰ تومان کم است.",
  "errors": { "method_id": ["موجودی کیف پول کافی نیست؛ ۷۰٬۰۰۰ تومان کم است."] },
  "request_id": "afacdaee073feb3f"
}
```

## Card transfer and the receipt

After a `transfer` outcome, show `transfer.card` grouped and left-to-right (`6037 9977 0000 1119`, with a copy button),
`holder`, `bank` when there is one, `amount` in full Toman whatever the shop's display (the exact sum to transfer, as
the bot shows it), with a copy button that copies `amount_rial` — the same sum in
Rial, ten to the Toman, as Iran's banks count: `1200000`, the digits alone, as a banking app takes them —, and
`instructions` (the shop's note, `null` without one). The card is the payment's own: a shop with
several cards shows each payment one of them, picked at random, and the same one every time after — a request made
again with its key answers the same card, even if the shop switched it off since. Once the customer has paid, upload the
receipt for `transfer.payment_id` — while `transfer.auto_confirmed`, none is needed
([confirmed by the bank's SMS](#confirmed-by-the-banks-sms)):

```ts
const form = new FormData()
form.append('file', file) // a JPEG, PNG or WebP picture of the receipt, 10 MB at most
if (note) form.append('note', note) // the customer's words for support, 1024 characters at most
const { order } = await store<S['StoreOrderResponse']>(`/payments/${transfer.payment_id}/receipt`, { method: 'POST', form })
// Do not set Content-Type: the browser adds multipart/form-data with its boundary.
```

The answer is the order, its payment now `awaiting_review` with `receipt.sent_at`:

`POST /payments/{id}/receipt` → `200`
```json
{
  "order": {
    "id": 52,
    "type": "purchase",
    "status": "pending",
    "failure": null,
    "amount": "120000.00",
    "pricing": "regular",
    "discount_amount": "0.00",
    "discounts": [],
    "discount_code": null,
    "created_at": "2026-10-07T12:10:00+00:00",
    "fulfilled_at": null,
    "plan": { "id": 3, "name": "یک ماهه ۵۰ گیگ" },
    "package_name": "یک ماهه ۵۰ گیگ",
    "server": { "id": 1, "name": "آلمان" },
    "subscription": null,
    "traffic_bytes": null,
    "days": null,
    "devices": null,
    "pay_until": null,
    "priced": {},
    "payments": [
      {
        "id": 89,
        "method": { "id": 2, "label": "کارت به کارت (ملت)", "kind": "manual", "min_amount": "10000.00", "max_amount": null, "currency": "IRT", "currency_amount": null },
        "status": "awaiting_review",
        "amount": "120000.00",
        "created_at": "2026-10-07T12:10:00+00:00",
        "paid_at": null,
        "receipt": { "sent_at": "2026-10-07T12:16:41+00:00" },
        "note": null,
        "reference": null,
        "held": false,
        "money_in": false,
        "money_short": false,
        "takes_transaction": false,
        "unasked": false,
        "to_wallet": false,
        "not_renewed": false,
        "link": null,
        "currency": null,
        "currency_amount": null
      }
    ],
    "gifts": [],
    "gift_of": null
  }
}
```

The picture is judged by its bytes: JPEG, PNG or WebP — an iPhone's HEIC must be converted first (an `accept` of
`image/jpeg,image/png,image/webp` makes iOS do it) — and 10 MB at most. The host's PHP may cap uploads lower: a file past
its limit is `422` on `file` (`فایل بزرگ‌تر از حد مجاز سرور است.`), a form past its limit for a whole request `413`
(`درخواست بزرگ‌تر از حد مجاز است.`) — so shrink large photos before sending. Where the host's PHP has GD and can read
the picture, the shop keeps it as it writes it again: 2560 pixels on its longest side at most, turned the way the camera
held it, nothing of the file but its pixels — no EXIF, no location. Where it cannot (no GD, a picture GD does not read,
such as an animated WebP, or one too large for the memory PHP has left), the file is kept as it came, its metadata too:
take a photo's location out on the site when it matters. The kept copy is what support sees, and what a ticket's picture
comes back as ([the conversation](Store-API-Support-Tickets.md#the-conversation)): never count on getting back the exact
bytes you sent. Two pictures sent for one payment in the same moment: one is taken, the other refused in the state's
words.

The refusals, in the order they are asked:

1. `503` while the shop takes no orders (its bot switched off).
2. `404` for a payment that is not theirs.
3. `422` on `status` when the payment awaits no receipt — one sent already (`رسید این پرداخت رسیده و در انتظار بررسی
   است.`), refused (`رسید این پرداخت رد شده است.`), cancelled (`این پرداخت لغو شده است.`), paid, or not a card
   transfer —, or while the shop takes one receipt at a time and another receipt of the customer's is still with
   support (`رسید سفارش #142 هنوز در حال بررسی پشتیبانی است؛ …`, naming its order; the same refuses a new card
   checkout). Two of these say what to do next: an order dropped unpaid in time (`مهلت پرداخت این فاکتور تمام شده بود؛
   اگر واریز کرده‌اید، رسید را در «پشتیبانی» بفرستید تا بررسی شود.` — send a customer who transferred to support with
   the receipt), and a customer support put on the method's block list (`رسید سفارش #142 پذیرفته نمی‌شود؛ برای
   پیگیری به پشتیبانی پیام بدهید.`, asked before the picture is looked at; the payment stays for support).
4. `422` on `file` when there is none (`تصویر رسید را بفرستید.`).
5. `503` while the server's disk is too full to take a picture (`فضای ذخیره سرور پر شده و فعلا تصویری پذیرفته نمی‌شود؛
   کمی بعد دوباره امتحان کنید.`), or once the shop took 1 GB of pictures in a day — receipts and tickets' pictures, its
   customers' and support's (`امروز بیش از این تصویری پذیرفته نمی‌شود؛ چند ساعت دیگر دوباره بفرستید.`). These come
   before the other fields are checked, so the same request may still be refused for them later.
6. `422` on `file` (`تصویر رسید باید JPG، PNG یا WebP باشد.`, `حجم تصویر رسید حداکثر ۱۰ مگابایت می‌تواند باشد.`, or the
   host's own limit) and on `note` (`توضیح حداکثر 1024 کاراکتر است.`), together.
7. `429` past 10 pictures in an hour (`تصویرهای زیادی فرستاده‌اید؛ …`): the customer's receipts and their tickets' pictures
   together, one budget ([the tickets' limits](Store-API-Support-Tickets.md#limits)), a receipt counted once it passed
   its checks.

### Confirmed by the bank's SMS

While the shop confirms card transfers by itself («تایید خودکار واریز»: a phone app forwards the bank's deposit SMS —
`GET /`'s `shop.card_auto_confirmed`), `transfer.auto_confirmed` is `true` — but where the method's highest amount
leaves no room above the price, or every sum of its own is taken (about a thousand checkouts at one price within three
days): then it is `false`, `amount` is the order's own, and the receipt is asked for as usual — and `amount` is the order's
plus 1 to 999 Toman, a sum no other open card payment of the shop asks: its last digits are this payment's own, part of what the
customer pays (a top-up credits all of it, a refund gives it back). Show `amount` as the sum to transfer exactly, to the
last digit — `amount_rial` to copy —, and say no receipt is needed. A transfer of that very sum approves the payment,
usually within a minute, as support's approval would ([the review](#the-review)): read `GET /orders/{id}` every few
seconds while its page is open, until it is `fulfilled` or `failed`. The receipt's upload stays open for a transfer not
confirmed within a few minutes — another sum, an SMS that did not come —, and support reviews that one as any other. A
payment in support's private chat ([below](#card-payments-in-supports-private-chat)) is `auto_confirmed` too: the card
support gives, the same exact sum.

### Card payments in support's private chat

A payment made while the shop takes card payments in support's private chat (the bot setting «هدایت پرداخت کارت به
کارت به پیوی پشتیبانی») is shown no card: its `transfer` has `card`, `holder` and `bank` `null`, and `contact` says where
to go — `text`, support's contact as the shop wrote it, and `url`, it as a link to open (`https://t.me/…` for a handle,
`tel:` for a phone number; `null` when it is none of these). Show the order's number, `amount` and `instructions` (the
bot shows the same note) and send the customer there with the order's number: support gives them the card, takes the
receipt in that chat and approves the payment in its panel — no upload here. `contact` is `null` whenever a card is
shown. A request made again answers the same payment — given a card, should the shop show cards again since.

```json
"transfer": {
  "payment_id": 89,
  "amount": "120000.00",
  "amount_rial": "1200000",
  "card": null,
  "holder": null,
  "bank": null,
  "instructions": "شماره پیگیری را نگه دارید.",
  "contact": { "text": "@amo_support", "url": "https://t.me/amo_support" },
  "auto_confirmed": false
}
```

## The review

Support reviews the receipt — in the panel or in the shop's Telegram group —, unless the review window a card may have
passes first: it accepts on its own a receipt nobody looked at when it was sent in the bot or by a customer whose
account is a Telegram account (any mini app customer, a website customer who signed in with Telegram), never one only
an email or a mobile number vouches for, nor one whose very picture was sent for another payment too. A transfer the bank's SMS confirmed needs no review
([confirmed by the bank's SMS](#confirmed-by-the-banks-sms)). Then:

- **Approved** — the payment is `paid` and the order delivered: `fulfilled` (a purchase's, a renewal's or extras'
  service in `subscription`, a top-up's amount on the balance) — or `failed`, its `failure` saying why
  ([why an order failed](#why-an-order-failed)). A `payment_settled` notice either way.
- **Refused** — the payment becomes `failed` with support's reason in its `note` (`null` when they gave none); the order
  stays `pending`. "Pay again" is a new attempt with a new key — the same order is found while its price stands, and a
  new `transfer` comes with a new `payment_id`. The customer gets a `payment_rejected` notice.
- **Cancelled** by support — the order is `cancelled` (`order_cancelled` notice).
- **Left alone** — an unpaid order with nothing happening for 48 hours is cancelled soon after (the shop looks every
  10 minutes; both are the defaults of the owner's
  [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule), and the owner may set the first as short as 10
  minutes), quietly — no notice: only `GET /orders/{id}` shows it. Until then the order's `pay_until` says when: show it
  with the payment while it is within a day («⏳ مهلت پرداخت: تا ساعت ۱۴:۳۰», the bot's words); it is `null` while
  nothing drops the order (a receipt with support, a transfer taken in support's private chat, a card payment a bank
  deposit was held for, an online payment held for support, with money in at its gateway, or whose page the shop still
  asks about — open, closed within the owner's late hours, two by default, or still waiting for the shop's last ask),
  and `null` once its moment passed (the
  drop comes at the next look). Its payments' `note` reads `پرداخت در مهلت کامل نشد` unless one already had a note (a refused receipt keeps
  support's reason); a refused receipt's upload is kept 90 days. A receipt with support never expires.

To learn the outcome, read `GET /orders/{id}` while its page is open (every 15–30 seconds) until the order is
`fulfilled`, `failed` or `cancelled`, or watch `unread_notifications` in `GET /me`.

## Paying online

A way to pay of `kind: "online"` is an online gateway ([Payment methods](Payment-Methods.md)): the customer pays on the
gateway's own page, and the gateway tells the shop. (One kind has no gateway and no page of one:
[a payment made straight on a blockchain](#a-payment-made-straight-on-a-blockchain), told below with what differs.) Its
checkout answers `link`, the order `pending`:

`POST /orders` → `200`
```json
{
  "checkout": {
    "outcome": "link",
    "order": { "id": 53, "type": "purchase", "status": "pending", "amount": "120000.00", "…": "…", "payments": [{ "id": 90, "status": "pending", "amount": "120000.00", "…": "…", "link": { "…": "the same as below" } }] },
    "transfer": null,
    "link": {
      "payment_id": 90,
      "url": "https://pay.gateway.example/pay?authority=…",
      "expires_at": "2026-10-07T12:40:00+00:00",
      "amount": "120037.00",
      "amount_rial": "1200370",
      "fee": null,
      "card": null,
      "coin": null,
      "currency": null,
      "currency_amount": null
    },
    "subscription": null
  }
}
```

- `url` — where the customer pays. Open it for them in a new tab, so the order's page stays behind it. It is one of:
  - the gateway's own page (CubePay, Zarinpal, AbanGateway, Variza, Bluepal, Rialit, Rikhtam's crypto, NOWPayments,
    OxaPay, CoinPayments, NextPay, BitPay.ir, PayPing);
  - for AqayePardakht, Zibal, Vandar and PayStar, a short page on the shop's own address, whose button leads on to the
    gateway's page: such a gateway opens its page only for a visitor coming from the domain registered for it — the
    shop's —, which your site is not, or opens it only once;
  - a Telegram link (`https://t.me/…`): AtlasPay's mini app, an invoice in `@CryptoBot` (Crypto Pay) or Telegram's own
    payment sheet ([Telegram Stars](#a-payment-in-telegram-stars)). The customer pays in Telegram;
  - for a payment made straight on a blockchain, the shop's own page showing what `coin` says.

  Once they have paid (or given up), Zarinpal, AqayePardakht, Variza, Bluepal, Zibal, NextPay, BitPay.ir, Vandar,
  PayPing, PayStar, OxaPay and CoinPayments — and AbanGateway,
  NOWPayments (which takes only such a shop) and Rikhtam's crypto, on a shop served over `https://` — send the customer's browser back to the shop's own address (by
  a link or a posted form alike), never to a page of your choosing. Crypto Pay shows a button to it once paid; Rialit and
  Telegram Stars send them back nowhere: your page, behind, is where they return. That
  page shows what came of it, with the way back to the bot for a customer with a Telegram account; one without is told
  to look at their account on the site, and given no link. Your own page, behind, learns the outcome with
  `POST /payments/{id}/check` or `GET /orders/{id}`.

  BitPay.ir, PayPing and PayStar are asked with what that return brings: a customer who closes the page once they have
  paid may leave the payment waiting. The API does not tell which gateways these are, so say it beside the button of
  every gateway's page, as the mini app does: «اگر صفحه درگاه بعد از پرداخت شما را به فروشگاه برمی‌گرداند، آن را نبندید تا
  پرداخت زودتر تایید شود.»
- `amount` — what to pay, in Toman: the payment's own, or more when the gateway adds a few Toman to tell its transfers
  apart (above: 37) or passes on its fee (`fee`). Show this one as what they pay, in full Toman whatever the shop's
  display, as the bot does: the page asks exactly this. Some gateways' pages ask in their own
  terms: Variza's asks a few Toman more of its own; NextPay's, BitPay.ir's and Vandar's add their fee when the merchant
  has the payer pay it; NOWPayments', OxaPay's, CoinPayments', Crypto Pay's and Rikhtam's ask the sum in the coin the
  customer picks; and Telegram asks Stars. The order's
  `amount` is what they bought, and what a top-up adds to the wallet. `amount_rial` is the same in Rial (ten to the Toman),
  the digits a banking app takes: copy it for a transfer to `card`.
- `fee` — of `amount`, the gateway's fee the customer pays, in Toman (`null` for none): the one the shop passes on
  (CubePay), Zarinpal's, Rialit's, PayPing's or PayStar's when the merchant set the payer to pay it, or AtlasPay's
  markup on the order's amount. Say it beside the sum, in full Toman like the sum, as the bot does: «شامل ۲٬۰۰۰ تومان کارمزد درگاه».
- `expires_at` — until when the page takes money: the gateway's own end, or the time the shop keeps its page when the
  gateway gives none. A countdown may show it; take it from each answer anew, since a gateway may give more time (a sum
  paid in part on AbanGateway's page).
- `card` — `{ "number", "holder", "bank" }` when the gateway gave a card to show (CubePay's «🤖 نمایش کارت در ربات»,
  AtlasPay's «نمایش مستقیم اطلاعات پرداخت», AbanGateway's «نمایش کارت در ربات و سایت» in the shop) — `holder` and
  `bank` `null` when it did not say them —, else `null`: show it as a card transfer's
  ([the receipt](#card-transfer-and-the-receipt)), with `amount` (and `amount_rial` to copy) — the customer may transfer
  exactly that sum to it, and
  the gateway knows the transfer by the sum. No receipt is sent for it.
- `coin` — what to send, and where, for [a payment made straight on a blockchain](#a-payment-made-straight-on-a-blockchain);
  `null` for every other.
- `currency`, `currency_amount` — for a way asked in another currency than Toman (`USD` for NOWPayments, OxaPay, Crypto
  Pay and CoinPayments, `XTR` for Telegram Stars, a coin for a blockchain), what it
  asks there, as the payment keeps it: the order's `priced` amount in that currency when it has one, else its
  Toman converted when the payment was made ([prices in another currency](#prices-in-another-currency)) — `"5.60"`
  dollars, the customer then picking the coin they pay them in. Show it beside `amount`, as the API writes it with its
  code («5.60 USD», set apart left to right), as the bot's «💵 مبلغ به دلار آمریکا» line does: it is what the customer
  pays — but with a `coin`, whose own `amount` is what they send. `amount` stays the order's Toman. Both `null` for a
  gateway asked in Toman.

**The outcome.** The gateway tells the shop by itself once the customer paid; the shop then asks the gateway what came
of the payment — it never takes the call's word for it —, and asks it every few minutes too, until two hours after the
page closed (48 hours while the gateway says [money came in](#money-in-not-settled-yet) on it that it has not settled
yet: a receipt in review, a sum paid in part, a coin being confirmed; for NextPay, PayPing, PayStar and Vandar, counted
from the end of the minutes they give the shop to verify a payment, and for a payment on a blockchain from half an hour
after its page's end) — the defaults of the owner's [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule). Variza
answers no question: its word is its webhook, which the shop believes only when it is signed
with the merchant's secret; Rialit's webhook, which nothing signs, only makes the shop ask it. A payment the gateway says was paid is settled at once — the order paid and delivered, as a card
payment approved is ([the review](#the-review)) — and the customer gets a `payment_settled` notice. Meanwhile read
`GET /orders/{id}` every 15–30 seconds while the order's page is open, until it is `fulfilled`, `failed` or `cancelled`
or its payment `failed` — and go on while one of its payments has `money_in`, whatever its status. Offer a button that
asks the gateway now — the bot's is «🔄 بررسی پرداخت» —, or ask as the customer comes back:

`POST /payments/{id}/check` → `200` (no body)
```json
{
  "check": {
    "state": "paid",
    "asked": true,
    "order": { "id": 53, "type": "purchase", "status": "fulfilled", "…": "…" },
    "subscription": { "id": 18, "name": "ali_3", "…": "…" }
  }
}
```

| `state` | Meaning | The site |
|---|---|---|
| `paid` | the money came in: the order paid and delivered — `fulfilled` (`subscription` its service), `failed` (`failure` says why: [why an order failed](#why-an-order-failed)), `paid` or `processing` while under way —, or a renewal another overtook: `cancelled`, the money in the wallet (its payment `not_renewed`, [a renewal overtaken](#a-renewal)) | show the service, or the order |
| `waiting` | nothing yet, and the page still takes money — or, the payment's `money_in` true, money came in that is not settled yet. For a payment on a blockchain it may be answered after the page's end too | without `money_in`, "not paid yet": the page again while the payment has its `link`, or wait. With it, never the way to pay again: [money in, not settled yet](#money-in-not-settled-yet) |
| `closed` | the page closed with nothing paid: a payment still waiting becomes `failed` (`مهلت پرداخت در درگاه تمام شد`, and in words of their own for Stars and a blockchain) and its order, still `pending`, is paid again by a new attempt; one cancelled with its order stays `cancelled` | pay again, while the order is `pending` |

`subscription` is the order's service once delivered, as a checkout's
([what a checkout answers](#what-a-checkout-answers)). A payment already paid answers `paid` without asking the
gateway.

**`asked` false: the gateway was not asked.** BitPay.ir answers only with the transaction id its return to the shop
carries ([Payment methods](Payment-Methods.md#bitpayir)); while no return of the customer's reached the shop, there is
nothing to ask it with, and the check answers `asked: false` — `waiting` while the page is open, `closed` after —:
neither is the gateway's word that nothing was paid. Tell the customer the gateway was not asked, and send one who paid
to support rather than to pay again: support reads the transaction id in the gateway's panel and gives it to the shop,
and a payment found paid there still settles — into its order, or the wallet once the order closed. Such a page closed
fails all the same, its `note` saying why (`مهلت پرداخت در درگاه تمام شد و بازگشتی از صفحه درگاه به فروشگاه نرسید؛ …`),
and the order's payment says `unasked: true` from then on (`GET /orders/{id}`); `unasked` is false for every other
payment. A page the shop gave up on while its gateway did not answer fails too, its `note` saying that nobody knows
whether it was paid (`مهلت پرداخت در درگاه تمام شد و درگاه جواب نداد؛ معلوم نیست پرداخت انجام شده است یا نه. …`): show it, and let
the customer check again or write to support.

What the check refuses:

- `404` — a payment that is not the customer's.
- `422` on `status` — one that is no online payment (`بررسی پرداخت فقط برای پرداخت آنلاین است.`), or one
  [held for support](#a-payment-held-for-support), before or by this very ask
  (`پرداخت سفارش #53 برای بررسی به پشتیبانی رسیده است؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.`).
- `503` — the gateway cannot be asked now. Show the message, let the customer ask again later, and read the order again:
  the gateway may have said that money is in before it failed. The words tell what is known, and so does the payment:
  - nothing yet: `نتیجه پرداخت الان معلوم نشد. اگر پرداخت کرده‌اید، دوباره پرداخت نکنید؛ کمی بعد دوباره بررسی کنید و اگر تایید نشد، به پشتیبانی پیام بدهید.`;
  - on a blockchain, `money_in` or not, its network does not answer: `شبکه الان جواب نمی‌دهد. اگر فرستاده‌اید، دوباره پرداخت نکنید؛ کمی بعد
    دوباره بررسی کنید یا هش تراکنش را ثبت کنید.`;
  - the same, with `money_short` and a `link`: `الان معلوم نیست کل مبلغ رسیده است یا نه، چون شبکه جواب نمی‌دهد. اگر کل مبلغ را فرستاده‌اید دوباره نفرستید؛ چند دقیقه دیگر دوباره بررسی کنید.` Show it beside the address, which stays;
  - money is in on it (`money_in`): `الان جواب تازه‌ای نرسید و چیزی عوض نشد. دوباره پرداخت نکنید؛ فروشگاه خودش باز هم می‌پرسد و شما هم می‌توانید چند دقیقه دیگر دوباره بررسی کنید.` — and, while its page still takes the rest of a sum paid in part, `اگر فقط بخشی از مبلغ را
    پرداخت کرده‌اید، بقیه آن را در همان صفحه درگاه پرداخت کنید.` after it.
- `503` — a payment opened under a merchant code or key its method has changed since, which the shop will not ask its
  gateway about (`فروشگاه نتیجه این پرداخت را خودکار از درگاه نمی‌گیرد؛ اگر پرداخت کرده‌اید دوباره پرداخت نکنید و به پشتیبانی
  پیام بدهید.`): asking again brings nothing. Send a customer who paid to support, who checks it at the gateway; it is
  held for support once the shop's asks of it end.
- `429` with `Retry-After` — past 10 a minute per customer (`پرداخت را زیاد بررسی کرده‌اید؛ …`), hashes given
  ([below](#the-hash-of-a-transfer)) counted among them.

**Coming back to it.** While the payment waits and its page takes money, the order shows the page too: its payment's
`link` (`GET /orders`, `GET /orders/{id}`; `null` for any other payment, once `expires_at` has passed, for one held for
support, for one its checkout would not offer again — opened in the other mode, test or live, than its method is in
now, or under another credential —, for one with `money_in`, but on a page that takes [the rest of a sum paid in
part](#money-in-not-settled-yet) and for one with `money_short`, and for one whose page opens once — Vandar's, PayStar's —
or that is paid straight on a blockchain, while another payment of the order is `held`, whatever its way, or one with
the same way has `money_in` without `money_short`) — a "go on paying" button. The request made
again with its `Idempotency-Key` answers the same page while it has more than 3 minutes left; after that, the gateway is asked about the old page first — paid
there, the answer is the order as it stands (`settled` or `processing`) and no new page opens —, else a new payment and
a new page — the old one is still settled should the gateway take money on it after all. A page opened in the other mode
or under another credential is never answered again: the request gets a new one. Vandar's and PayStar's pages open once: once the
shop's page has sent the customer on to one, the request made again gets a new payment and page at once, the old one
still asked of its gateway. None of this opens a page beside one with money in on it
([money in, not settled yet](#money-in-not-settled-yet)).

**Its tracking code.** Once its page opened, the payment's `reference` is its tracking code at the gateway, as the
gateway gave it — its invoice, then what settled it once paid (Zarinpal's `ref_id`, AtlasPay's tracking code, Zibal's
bank reference, NextPay's Shaparak reference, BitPay.ir's `trans_id`, Vandar's `transId`, PayPing's paid try's
reference, PayStar's tracking code, Telegram's id of a payment in Stars) —: show it on the order, for the customer to quote to the gateway or to support. Only an online payment has one: `null` for every
other way to pay (the wallet, a card transfer), and before its page opened. A payment on a blockchain has one only once
it is paid: its transfer's hash.

**Refusals.** A gateway out of reach, or one that would not open the payment, is a `422` on `method_id` (`درگاه پرداخت
الان در دسترس نیست؛ …`; on a blockchain or in Telegram Stars `این روش پرداخت الان در دسترس نیست؛ …`): nothing paid, the order left `pending` with that payment `failed` — try again a little later,
with the same key or a new one, or another way to pay. A receipt for an online payment is a `422` on `status` (`رسید
فقط برای پرداخت کارت به کارت فرستاده می‌شود.`).

**Paid too late.** Money the gateway takes for an order that closed meanwhile — paid another way, cancelled, or expired
— is the customer's: it goes to their wallet, the payment `paid` with `to_wallet` true and the note `سفارش پیش از رسیدن
این پرداخت بسته شده بود؛ مبلغ به کیف پول شما واریز شد.`, and they get a `payment_credited` notice; a check answers
`paid`, with the order as it closed. A coin sent straight on a blockchain after the payment's time goes there only while
it is still worth the sum ([the time](#a-payment-made-straight-on-a-blockchain)).

### What to show for an online payment

An order may have several payments (`payments`, the newest first), and the one it waits on is not always the newest: an
older one may be held, or have money in. Pick it first, whatever else the order has:

```ts
// The payment an open order is waited on for: one with support, else one with money in, else the newest.
const waitsOn = (order: Order): Payment | undefined =>
  order.payments.find((payment) => payment.held) ??
  order.payments.find((payment) => payment.money_in && payment.status !== 'cancelled') ??
  order.payments[0]
```

Then, of an online payment, the first of these that is true says what its page shows:

1. `held` — it is with support: its `note`, its `reference` and the way to support. No way to pay
   ([held for support](#a-payment-held-for-support)).
2. `money_in` with `money_short` — a transfer of less than the sum. While `link` is there, the warning and the way to
   support over what 3 shows: the whole sum is to be sent again. Without `link`, support alone
   ([money in, not settled yet](#money-in-not-settled-yet)). `money_in` alone — wait. No way to pay again; the gateway's
   page alone, while `link` is there.
3. `link` with a `coin` — what to send, the check's button, and the field for the transfer's hash ([a payment made
   straight on a blockchain](#a-payment-made-straight-on-a-blockchain)).
4. `link` — the gateway's page, the sum, a countdown and the check's button.
5. no `link` — its time is over, or its page is not offered again: its `note` if it has one, the check's button while it
   is `pending`, and paying again, said to be for one who has not paid. While `takes_transaction` is true, the field for
   the transfer's hash too ([the hash of a transfer](#the-hash-of-a-transfer)).

A `cancelled` order may still wait on a payment: money that comes late is found all the same, and then it says `money_in`
or `held` until it reaches the wallet or support settles it. There, take the first payment with either, unless one of the
order's payments is `to_wallet` already. Show 1, 2 and the hash's field there too, and no way to pay the order.

### A payment in Telegram Stars

Its `currency` is `XTR` and its `currency_amount` whole Stars (`"93"`: show «93 Stars»). Its `url` is a Telegram invoice's
link, `https://t.me/$…` or `https://t.me/invoice/…`:

```json
"link": {
  "payment_id": 91,
  "url": "https://t.me/$Qm9vZ…",
  "expires_at": "2026-10-07T13:20:00+00:00",
  "amount": "120000.00",
  "amount_rial": "1200000",
  "fee": null,
  "card": null,
  "coin": null,
  "currency": "XTR",
  "currency_amount": "93"
}
```

Open it as any `url`: Telegram opens, on the phone or the computer, and the customer pays there in its own sheet, with any
Telegram account — say so beside the button, since the way is listed for a customer with no Telegram account too. Nobody
is sent back to a page: ask with `POST /payments/{id}/check` as the customer returns to yours. The shop keeps the link for
60 minutes. Everything else is as for any gateway.

Telegram asks that a buyer agree to the shop's terms before they pay. The shop cannot write on your page, so say it beside
your own pay button, as the bot and the mini app do: «پرداخت یعنی پذیرش شرایط فروشگاه؛ شرایط را در ربات با /terms ببینید.»

### A payment made straight on a blockchain

The customer sends a coin from their own wallet or exchange to the shop owner's own wallet
([Payment methods](Payment-Methods.md#straight-to-your-own-wallet)): there is no gateway and no page of one, and the shop finds the transfer on the network by itself. The checkout's outcome is `link` all the same, with
what to send in `link.coin`:

```json
"link": {
  "payment_id": 92,
  "url": "https://bot.example.com/payments/…",
  "expires_at": "2026-10-07T13:20:00+00:00",
  "amount": "120000.00",
  "amount_rial": "1200000",
  "fee": null,
  "card": null,
  "coin": {
    "currency": "USDT",
    "network": "TRON (TRC20)",
    "address": "TNXoiA…TXc32G",
    "amount": "1.2037",
    "memo": null,
    "uri": null,
    "qr": "data:image/svg+xml;base64,PHN2ZyB4…"
  },
  "currency": "USDT",
  "currency_amount": "1.20"
}
```

| `coin` | Meaning | The site |
|---|---|---|
| `currency` | the coin: `USDT`, `TRX`, or `TON` — GRAM, the coin named Toncoin before | its name and unit: «تتر (USDT)», and `TON` as «گرام (GRAM)» |
| `network` | the network it is sent on, by name: `TRON (TRC20)`, `TRON`, `TON (The Open Network)`, `BNB Smart Chain (BEP20)` | say that it is sent on this network alone: the same coin sent on another one is lost to the shop |
| `amount` | the exact sum of the coin, every decimal of it. A little more than `currency_amount`, and this payment's own: the shop tells the transfer apart by it | with a copy button, as it is written: never rounded, never `currency_amount` in its place |
| `address` | the shop's address there | whole, with a copy button |
| `memo` | the comment (memo) the transfer must carry — on TON —; `null` for none | with a copy button, said to be required |
| `uri` | a link that opens a wallet with the transfer filled in (on TON, `ton://transfer/…`); `null` for none | a button «باز کردن در کیف پول». It is no web page: open it from the customer's tap in the same tab, and only a scheme you know (`ton:`, `https:`) |
| `qr` | the QR code of the address alone, as an SVG picture in a `data:` address | `<img src>`, on white; a Content-Security-Policy must let `data:` in `img-src`. To draw your own, put the plain `address` in it, never the amount or `uri`: every wallet's scanner reads that |

Say it as the mini app does: «دقیقا همین مقدار باید به آدرس برسد، تا آخرین رقم اعشار و فقط روی همین شبکه. اگر صرافی کارمزد
را از مقدار کم می‌کند، کارمزد را به آن اضافه کنید.» A site that does not show `coin` yet may open `url`: the shop's own page
shows the same, with the QR code and a button that asks what came of it. None of this was tried yet on a live network or
with real money: make one small payment through your site before its customers do.

- **The time.** The shop shows a payment for 60 minutes (`expires_at`), then its `link` is `null`; a transfer is waited
  for half an hour more, the check still `waiting`, before the payment closes with the `note` `مهلت پرداخت تمام شد و واریزی
  برای آن پیدا نشد`. Its amount stays its own for 48 hours after the page's end, so one that comes late is found
  by the shop itself. Sent in time, it pays whenever it is found: into the order while it is open, else into the wallet
  ([paid too late](#paying-online)). Sent after the payment's time, it does so only while the coin sent is worth the
  payment's Toman at the shop's rate then (up to 3 % less is taken); worth less, or with no rate the shop can go by, it
  is [held for support](#a-payment-held-for-support), who gives the customer what it is worth.
- **The outcome** is any online payment's: read the order, and ask with `POST /payments/{id}/check`. A network takes a few
  minutes: "not found yet" is no word that nothing was sent, so never say only "not paid".
- **Once the transfer is found**, though not final yet, `link` is `null` and `money_in` true: take the address and the
  amount off the page at once, or the customer may send twice ([money in, not settled yet](#money-in-not-settled-yet)).
- **A transfer that does not fit** pays nothing by itself. One of another amount is nobody's until its hash is given; one
  that carries the payment's `memo` but less than the amount shows as `money_in` with `money_short`, its `link` given again
  while the page is open. Parts are not added up: only one transfer of the whole sum, with the same comment and in time,
  still pays it; else it is [held for support](#a-payment-held-for-support) after the payment's time.

### The hash of a transfer

The shop may not find a transfer by itself: an exchange took its fee off the amount, or the comment was forgotten. While
a payment's `takes_transaction` is true — on a blockchain, not paid and not held, its page open or closed, its order open or
cancelled — offer a field for the transfer's hash (TxID), which the customer's wallet or exchange shows in the withdrawal's
details:

`POST /payments/92/transaction`
```json
{ "transaction": "https://tronscan.org/#/transaction/7c2d4206c03a883dd9066d620335dc1be272a8dc733cfa3f6d10308faa37facc" }
```

`transaction` is what the customer pasted, up to 2000 characters: the hash, or an explorer's link with it. The shop keeps
it on the payment, asks the network with it at once and answers as the check does:

The answer, `200`:
```json
{
  "check": {
    "state": "waiting",
    "asked": true,
    "order": { "id": 54, "status": "pending", "…": "…", "payments": [{ "id": 92, "status": "pending", "…": "…", "held": false, "money_in": true, "money_short": false, "takes_transaction": true, "link": null }] },
    "subscription": null
  }
}
```

| Answer | Meaning | The site |
|---|---|---|
| `paid` | the transfer fits the payment and is final: settled, as by any check | show the service, or the order |
| `waiting`, the payment's `money_in` true | found, and it has not settled the payment: not final yet, or — its `money_short` `true` — less than the sum. With `money_short` and a `link`, the hash is kept and the whole sum is not found yet, whether it is the short transfer's hash or the whole sum's | what [`money_in` and `money_short`](#money-in-not-settled-yet) say. With `money_short` and a `link`: one who sent the whole sum waits a few minutes, one who did not still sends it — never "do not pay again" |
| `waiting`, `money_in` false | not found: the network does not know it (answered so after the payment's time too), or it did not pay this payment. The hash is kept | keep what was typed for the customer to check, the network too; not to pay again; the shop goes on looking |
| `closed` | the network knows the transaction, it brought this payment nothing, and the payment's time is over | a customer who sent it checks the hash and the network, and writes to support with the hash |
| `422` on `transaction`: `این هش تراکنش نیست. …` | not a hash (an address, a part of one, a link with none); nothing kept | the message under the field |
| `422` on `status`: `پرداخت سفارش #54 برای بررسی به پشتیبانی رسیده است؛ …` | held for support — before, or by this very hash: it names a transfer to the shop's wallet that is not this payment's by its amount or its time, or one sent after the payment's time and worth less by now | show it, and the way to support ([held for support](#a-payment-held-for-support)) |
| `422` on `status`: `برای این پرداخت هش تراکنش ثبت نمی‌شود.` or `بررسی پرداخت فقط برای پرداخت آنلاین است.` | a payment that takes none | offer the field by `takes_transaction` alone |
| `503` with `kept` `true` | the network gave no answer, or the shop could not read all of its wallet's transfers yet; the hash is kept and asked about for 24 hours | show the message as news, not as an error, with the way to support; close the field. Read the order again: `money_in` may be true now. With `money_short` and a `link` the message is another: one who sent the whole sum does not send it again, one who did not still sends it, so keep the address on screen |
| `503` with `kept` `false` | no answer, and the hash was not kept; the message is under `errors.transaction` too | show it under the field, and let the customer send it again in a few minutes |
| `503` without `kept` | another failure (the shop's database, a host's page): nothing is known of the hash | an error, the field left open; never say that the hash was kept |
| `404` | a payment that is not the customer's | — |
| `429` with `Retry-After` | past 5 hashes a payment in 10 minutes, the bot's included (`برای این پرداخت چند هش پشت هم فرستاده‌اید؛ …`), or past the check's 10 a minute | hold the button that long |

`kept` is a field of the error itself, beside `message`, and only this `503` has it. Go by it, never by the words:

```json
{
  "message": "شبکه الان جواب نمی‌دهد. هش ثبت شد و فروشگاه تا ۲۴ ساعت خودش دوباره بررسی می‌کند و اگر واریز را پیدا کند به شما پیام می‌دهد؛ دوباره پرداخت نکنید. اگر تا آن موقع خبری نشد، با همین هش به پشتیبانی پیام بدهید.",
  "kept": true,
  "request_id": "9b27c41e0fd85a36"
}
```

- **How long the shop looks.** A hash kept is asked about for 24 hours, by the shop itself; given again, they start anew.
  What it finds is told in a notice — `payment_settled`, or `payment_credited` when the order had closed, or `payment_held`
  ([notifications](Store-API-Notifications.md)) — and in the bot. A network that gave no answer in all of them leaves the
  payment held for support; one that answered, and never knew the transfer, brings no notice: tell the customer to write
  to support with the hash if they hear nothing by then.
- **It does not keep the order open.** The order expires as any other (`pay_until`), and a transfer found after that puts
  its money in the wallet — one sent late, only while it is worth the sum ([the time](#a-payment-made-straight-on-a-blockchain)).
- **A hash proves a transfer, never who made it.** Everybody can read it on the network. Never deliver, credit or show
  anything as paid because a customer has a hash, and do not look it up on your side: only the shop's answer — `paid`, the
  order `fulfilled` — says that this payment was paid.

### Money in, not settled yet

A payment's `money_in` is `true` while money came in on it that is not settled: a receipt in the gateway's review, a part
of the sum, a coin its network or the gateway is still confirming, a transfer on a blockchain that is less than the sum, a
payment PayStar or PayPing has and the shop could not confirm yet, the customer not back from its page, say. It is `true` whatever became of the payment's page, or of its order,
and `false` again once it is paid or held.

- Say that the payment came in and is being confirmed, and that they must not pay again — but for `money_short` with a
  `link`, below. Offer **no** other way to pay the order, the wallet among them: the shop refuses only the same way, and an order paid another way meanwhile has the first
  money go to the wallet as it settles.
- **`link` still there** — only on a gateway that takes a sum in parts (AbanGateway, AtlasPay and CoinPayments), while its
  page is open —: one who paid only a part of the sum pays the rest on that same page, or it never settles (AbanGateway
  splits a large sum so). The API does not tell a part from a whole sum in review, so say both, as the mini app does, and
  put the page behind a second button: «پولی برای این پرداخت به
  درگاه رسیده و هنوز نهایی نشده است. اگر همه مبلغ را پرداخته‌اید، دوباره پرداخت نکنید و منتظر بمانید؛ اگر بخشی از آن مانده
  است، باقی را در همان صفحه درگاه بپردازید.» Show neither `amount` nor `card` then: the whole sum is not what is left.
- **`link` `null`, on any other gateway** — there is nothing more to pay: only wait.
- **On a blockchain** (`takes_transaction` true) the payment's `money_short`, sent on every payment, says what came. It can
  be `true` only where the payment had a `memo` (TON), goes back to `false` once the whole sum is seen on its way, and
  is `false` whenever `money_in` is. Once it is `true`, a network that does not answer (the check's `503`)
  changes neither it nor `link`: they stay as the last answer left them. Say what the mini app says for each:
  - `false` — a transfer came and is not known to be short: as a rule it is not final yet. `link` is `null`. Only wait, and send nothing again: «تراکنش شما پیدا شد و شبکه هنوز آن را تایید می‌کند؛ دوباره پرداخت نکنید.»
  - `true` with a `link` — what came is final and less than the sum, and the page is open: the customer **does** pay again.
    It stays so when a check fails; the address goes only when a new transfer is seen on its way, or the page's time is over.
    Show what `link.coin` says to send, as for a payment not made yet, until `expires_at` — its `amount` is the whole sum,
    nothing taken off it —, under a warning, not good news, with the way to support: «واریزی برای این پرداخت رسید که به اندازه کل مبلغ نیست و واریزها با هم جمع نمی‌شوند. تا پایان مهلت، کل مقدار را یک‌جا به همان آدرس و با همان کامنت بفرستید و باقی را جدا نفرستید؛ اگر کل آن را تازه فرستاده‌اید، چند دقیقه صبر کنید. اگر نمی‌خواهید دوباره بفرستید یا درباره واریز قبلی سوالی دارید، به پشتیبانی پیام بدهید.»
  - `true` without a `link` — the page's time is over: no address, nothing more to send, and the way to support: «واریزی برای این پرداخت رسید که به اندازه کل مبلغ نیست و مهلت این پرداخت تمام شده است. دیگر چیزی برای آن نفرستید و با شماره سفارش به پشتیبانی پیام بدهید.»
- Its order does not expire meanwhile (`pay_until` `null`). Go on reading it. It ends by itself: `paid`, or held for
  support — when the gateway closes it, or keeps it unsettled for 48 hours by default, or, a transfer less than the sum,
  about half an hour after its page's end.

A checkout of such an order with the same way — the request made again with its key, or a new one for the same thing —
opens no second page. It answers the page the customer is on (`link`, however little of its time is left, or none) — send
them there only while the payment's own `link`, in `order`, is not `null`: a gateway that takes no rest answers its page
too. A payment with `money_short` answers its `link`, the same payment, while its page is open. Where the page is not shown
again, the answer is a `422` on `status`:

```json
{
  "message": "تراکنش سفارش #54 پیدا شد و شبکه هنوز آن را تایید می‌کند؛ دوباره پرداخت نکنید. وقتی نهایی شود، پرداخت خودکار ثبت می‌شود. اگر طول کشید، با شماره سفارش به پشتیبانی پیام بدهید.",
  "errors": { "status": ["تراکنش سفارش #54 پیدا شد و شبکه هنوز آن را تایید می‌کند؛ دوباره پرداخت نکنید. وقتی نهایی شود، پرداخت خودکار ثبت می‌شود. اگر طول کشید، با شماره سفارش به پشتیبانی پیام بدهید."] },
  "request_id": "5d1f0c9a7be24e63"
}
```

A `422` on `status` has several reasons ([refusals and what to do](#refusals-and-what-to-do)); do not tell them apart by
the words. Show the message, read the order and let its payment's `held`, `money_in` and `money_short` say what the page shows.

### A payment held for support

The shop does not settle a payment it cannot take at its gateway's word — one the gateway confirmed for another order or
amount, one paid another amount that the gateway would not verify, one on which it kept money unsettled for 48 hours by
default, one it closed, or gave the money of back, after saying it was paid or money came in, or one opened under a
merchant code or key changed since, once the shop's asks of it end; one whose transaction, named by the customer's
return or by its hash, the gateway or the network never answered about; on a blockchain, one a transfer of another
amount was named on by its hash, one a transfer with its comment brought less than the sum for, or one whose transfer
was sent after its time and is worth less by now, or has no rate to say what —: the payment is held
for support ([Payment methods](Payment-Methods.md#a-payment-held-for-you)), and nothing more is asked of the gateway
about it. Its `note` says so in the customer's words, whatever its `status` — `پرداخت سفارش #53 برای بررسی به پشتیبانی
رسیده است؛ …`, or, for one its gateway never verified and gives the money back, `درگاه پرداخت سفارش #53 را تایید نکرد و
مبلغ آن را به حساب شما برمی‌گرداند؛ …`, and on a gateway asked in another currency (NOWPayments, OxaPay, CoinPayments)
`درگاه پرداخت سفارش #53 را تایید نکرد و مبلغ آن را برمی‌گرداند. اگر در صفحه درگاه ایمیل داده‌اید، ایمیلتان را ببینید؛ …`
(the check's and the checkout's `422` below say the same) —, in place of the
shop's words to support on why. While it still waits — `pending`, or `failed` with its page — its `held` is `true`
(`false` for every other payment, and for this one once support cancelled it, unless the shop holds it for something
new after that), and its order stays `pending` and never
expires. Branch on `held`, not on the words. Meanwhile:

- `POST /payments/{id}/check` is a `422` on `status`: `پرداخت سفارش #53 برای بررسی به پشتیبانی رسیده است؛ دوباره
  پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.`;
- its `link` is `null`: offer no "go on paying" — nor the hash's field, its `takes_transaction` being `false`;
- the order is paid no other way: a checkout of it — the request made again with its key, or another way to pay the
  same thing — is the same `422` on `status`, nothing charged.

Show the message and send the customer to support with the order's number; support settles it at the gateway. Once
support cancelled it, it holds nothing more: its check answers as for any closed page.

The customer is told once, by a `payment_held` notice ([notifications](Store-API-Notifications.md)), when the shop held
the payment by itself — or as support asked about it. When their own request held it, its `422` is what tells them, and no
notice comes.

**Held after its order closed.** The gateway may report money on a payment whose order had closed already — dropped
unpaid, or paid another way —, so that the payment is `cancelled` with the order `cancelled` (or paid); a payment
opened under a merchant code or key changed since, which the shop never asked about, may be so too when its asks end. It
is held all the same: its `held` is `true` and its `note` the same words until support settles it. Nothing is
paid by it: show the note and send them to support. The notice comes then only when money reached the shop, or when the
customer's return or hash had named a transaction: one the gateway gives the money back on — never verified (Vandar,
NextPay, PayPing or PayStar paid another amount), or given back after it said the payment was paid or money came in —
brings none otherwise.
Nor does one opened under a merchant code or key changed since, `failed` or `cancelled` by then: most such
customers never paid that page, and support looks it up at the gateway.

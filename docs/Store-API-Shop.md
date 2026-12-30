[فارسی](fa/Store-API-Shop.md)

# Store API: the shop

What anyone may read with the store key alone: the shop itself, what it sells now, the sales running, how its servers
stand, and its tutorial. Paths are under the [base address](Store-API.md#the-base-address). Render these on your server
and cache them briefly ([calling from your server](Store-API.md#calling-from-your-server)) — but the catalogue read with
a customer's token, which is theirs ([read signed in](#read-signed-in)).

## What the site asks first

`GET /` — the shop's name and bot, what it offers now, how it shows a price, how to reach support, the ways in, the
captcha and the referral program's terms — and, through the mini app's key, how the mini app looks.

`GET /` → `200`
```json
{
  "shop": {
    "name": "Amo Shop",
    "bot": { "username": "amo_shop_bot", "url": "https://t.me/amo_shop_bot" },
    "taking_orders": true,
    "phone_required": false,
    "phone_moments": ["purchase", "test"],
    "phone_iran_only": true,
    "card_auto_confirmed": true,
    "service_claims": false,
    "service_transfers": false,
    "custom_services": true,
    "name_modes": ["sequential", "random", "custom"],
    "programs": { "test_accounts": true, "wheel": true, "lottery": false, "gift_codes": true, "loyalty": true, "cashback": false, "wallet_transfers": true, "reviews": false },
    "price_display": { "currency": "toman", "zeros": 0, "unit": "تومان" }
  },
  "support": { "url": "https://t.me/amo_support" },
  "sign_in": {
    "telegram": { "client_id": "7012345678", "redirect": true },
    "google": { "client_id": "1234567890-abc123def456.apps.googleusercontent.com" },
    "email": true,
    "phone": true,
    "mini_app": false
  },
  "captcha": { "driver": "turnstile", "site_key": "0x4AAAAAAAAbcdEfGhIjKlMn", "challenge_url": null },
  "referral": { "enabled": true, "rate": 10, "first_only": false },
  "app": null
}
```

- `shop.name` — the main shop's name, or an agent's bot's title (else its @username, else the main shop's name).
  `shop.bot` is `null` while the bot's @username is unknown.
- `shop.taking_orders` — whether the shop takes orders now: its bot switched on, and — an agent's shop — its selling
  not suspended by the main shop. While it is `false`, every ordering request is refused with a `503`
  ([the flow](Store-API-Buying.md#the-flow) says which words, and what is still taken). What it sells is still read (a
  suspended agent's shop offers no plan), and customers still sign in. Say so where the site sells.
- `shop.phone_required` — whether the shop's bot asks every customer to share their own phone number before anything
  else («تایید شماره», asked in «کل ربات»); `false` where it asks only at some moments (`phone_moments`). The bot alone
  takes the number, as a contact card: the mini app asks a Telegram customer without one (`GET /me`'s `phone` `null`) to
  share it with Telegram's `requestContact`, which sends their card to the bot. A customer support excused from it
  (`GET /me`'s `phone_exempt`) is never asked.
- `shop.phone_moments` — where the bot asks the number only at the moments the shop chose («فقط موقع این کارها»), those
  moments, in this order: `purchase` (a service bought or built), `renewal` (a renewal, or extra traffic, time or
  devices), `test` (a free test), `card` (a card-to-card payment, whatever it pays for — a wallet top-up too). Empty
  while the number is asked before everything (`phone_required`) or not at all. Through the mini app an order that is
  one of them is refused from a customer without their number (`422` on `status`), and through either key a free test
  is, at `test` ([test accounts](Store-API-After-Buying.md#test-accounts)); nothing else waits for it.
- `shop.phone_iran_only` — while the shop asks numbers (`phone_required`, or `phone_moments`): only Iranian numbers
  (`+98`) count. Another country's is refused when shared, and a customer whose number on file is one (`GET /me`
  says so: `phone_refused`) is asked again, as one with none.
- `shop.card_auto_confirmed` — whether a card-to-card payment is confirmed by itself from the bank's SMS («تایید خودکار
  واریز»): the customer transfers the exact sum it asks — its last digits its own — and sends no receipt
  ([confirmed by the bank's SMS](Store-API-Buying.md#confirmed-by-the-banks-sms)). A checkout's `transfer.auto_confirmed`
  says the same of one payment.
- `shop.service_claims` — whether a customer may add a service to their account by its link now (it stays so while
  `taking_orders` is false: adding a service is no order)
  ([adding a service by its link](Store-API-After-Buying.md#adding-a-service-by-its-link)): the main shop's alone, while
  its admin switches it on. Show «افزودن سرویس» among the customer's services while it is `true`.
- `shop.service_transfers` — whether a customer may hand one of their services to another customer of the shop now
  ([handing a service to another customer](Store-API-After-Buying.md#handing-a-service-to-another-customer)): in any
  shop, while its admin switches it on. Show «انتقال سرویس» on a service while it is `true`.
- `shop.custom_services` — whether a customer may build a service of the traffic and days they choose now
  ([a service the customer builds](Store-API-Buying.md#a-service-the-customer-builds)): the main shop's alone, while its
  admin switches it on, both price lists sell and one of its servers can take a new client; always `false` in an agent's
  shop. Show «ساخت سرویس دلخواه» beside the plans while it is `true`.
- `shop.name_modes` — the ways a buyer may name their new service on its panel: `sequential` (the shop's pattern) always
  first, then `random` and `custom` while the shop's admin offers them. With `sequential` alone, ask nothing; else let
  the customer choose at the checkout ([a purchase](Store-API-Buying.md#a-purchase)).
- `shop.programs` — which of the shop's programs run now, as its bot shows their buttons: `test_accounts`
  ([test accounts](Store-API-After-Buying.md#test-accounts)), `wheel` ([the lucky wheel](Store-API-After-Buying.md#the-lucky-wheel)),
  `lottery` ([the nightly draw](Store-API-After-Buying.md#the-nightly-draw)), `gift_codes`
  ([gift codes](Store-API-After-Buying.md#gift-codes)), `loyalty` (the shop has a loyalty tier: `GET /me`'s `loyalty`),
  `cashback`, `wallet_transfers` ([sending money](Store-API-After-Buying.md#sending-money-to-another-customer)) — and
  `reviews`, this door's own: whether the website, or the mini app, shows reviews and takes them
  ([reviews](Store-API-Reviews.md)). Show a program's way in while it is `true`.
- `shop.price_display` — how the shop shows a price on its website and in its mini app («نمایش قیمت», its place
  «مینی‌اپ و وب‌سایت»: [Bot settings](Bot-Settings.md#prices)), the same through either key: `currency` (`toman` or
  `rial`), `zeros` (the trailing zeros it drops, 0 to 6) and `unit` (the words after the number, 16 characters at most;
  blank for the number alone). Full Toman — `toman`, `0`, «تومان», as above — until the shop chooses otherwise. Show
  every price as it says ([showing a price](#showing-a-price)).
- `support.url` — the bot's «پشتیبانی» contact as a link: a `https://t.me/…` address, a web address or a `tel:` number;
  `null` when none is set or it is plain words.
- `sign_in` — [which ways in](Store-API-Sign-In.md#which-ways-in); `mini_app` is `true` through the mini app's key
  alone. `captcha` — `null`, or the captcha the website's forms ask and how to draw it
  ([the captcha](Store-API-Sign-In.md#the-captcha)).
- `referral` — `rate` percent of what a referred customer pays, or of their first payment alone with `first_only`
  ([the referral program](Store-API-After-Buying.md#the-referral-program)).
- `app` — `null` through a website's key. Through the mini app's ([two doors](Store-API.md#two-doors)), how the shop set
  it to look:

  ```json
  {
    "title": "Amo Shop",
    "accent_color": "#2481cc",
    "logo_url": "https://panel.example.com/api/store/v1/5d0c9a7e3b1f4a6c8e2d7b90/app/logo?v=1793000000",
    "announcement": { "text": "سرور آلمان امشب ساعت ۲ تا ۳ به‌روزرسانی می‌شود.", "url": "https://t.me/amo_shop" },
    "fullscreen": true,
    "time_zone": "Asia/Tehran"
  }
  ```

  `title` is the name it shows (the shop's own while it sets none); `accent_color` its colour, `#rrggbb`, `null` for the
  Telegram client's button colour; `logo_url` its logo, `null` for none — `GET /app/logo`, a picture's bytes (a PNG,
  JPEG or WebP) that any cache may keep five minutes, its `v` changed with every change of the
  mini app's settings so a replaced logo is never a phone's old copy (`404` `این مینی‌اپ لوگویی ندارد.` once it is
  gone); `announcement` a word to every customer on its home screen (plain text, line breaks kept, 500 characters at
  most) and where it leads, `null` for none; `fullscreen` whether it opens full screen on a phone; and `time_zone` the
  shop's zone (`APP_TIMEZONE`), which it shows every date in.

### Showing a price

Every amount the API gives is whole Toman, written as the API writes money (`"1250500.00"`), whatever the shop shows:
`shop.price_display` is how to show it, as the shop's bot and mini app do.

1. Round to whole Toman, half away from zero.
2. Times ten for `rial`.
3. Split the last `zeros` digits off as a fraction, its trailing zeros dropped — never rounded: 1,250,500 with three
   zeros is «۱٬۲۵۰٫۵».
4. Persian digits, the whole part grouped by three with «٬», the fraction after «٫».
5. A leading «-» below zero (never «-۰»).
6. A space and `unit`, unless it is blank. A unit with a Latin letter («T») goes inside U+2068 … U+2069 (an isolate:
   FSI before the number, PDI after the unit), so it stays after the number in right-to-left text.

```js
// `amount` as the API writes it ("1250500.00"); `display` is GET /'s shop.price_display.
function formatPrice(amount, { currency, zeros, unit }) {
  const [whole, cents = ''] = String(amount).replace('-', '').split('.')
  let digits = BigInt(whole) + (cents[0] >= '5' ? 1n : 0n) // 1. whole Toman
  if (currency === 'rial') digits *= 10n // 2.
  const text = digits.toString().padStart(zeros + 1, '0')
  const integer = text.slice(0, text.length - zeros) // 3. the last `zeros` digits split off…
  const fraction = text.slice(text.length - zeros).replace(/0+$/, '') // …never rounded
  const fa = (s) => s.replace(/[0-9]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d])
  let shown = fa(integer.replace(/\B(?=(\d{3})+$)/g, '٬')) + (fraction ? '٫' + fa(fraction) : '') // 4.
  if (String(amount).startsWith('-') && digits !== 0n) shown = '-' + shown // 5.
  if (unit === '') return shown // 6.
  return /[A-Za-z]/.test(unit) ? `\u2068${shown} ${unit}\u2069` : `${shown} ${unit}`
}
```

| `price_display` | `"880000.00"` | `"1250500.00"` | `"0.00"` |
|---|---|---|---|
| `toman`, `0`, `تومان` — the default | ۸۸۰٬۰۰۰ تومان | ۱٬۲۵۰٬۵۰۰ تومان | ۰ تومان |
| `toman`, `3`, `هزار تومان` | ۸۸۰ هزار تومان | ۱٬۲۵۰٫۵ هزار تومان | ۰ هزار تومان |
| `toman`, `3`, `ت` | ۸۸۰ ت | ۱٬۲۵۰٫۵ ت | ۰ ت |
| `rial`, `0`, `ریال` | ۸٬۸۰۰٬۰۰۰ ریال | ۱۲٬۵۰۵٬۰۰۰ ریال | ۰ ریال |
| `toman`, `3`, blank | ۸۸۰ | ۱٬۲۵۰٫۵ | ۰ |

The shop's own code — `PriceStyle` on the server, `resources/panel/src/lib/prices.ts` in the mini app — is held to
`tests/Fixtures/prices.json`, which gives each case's display, amount and what it shows: its `format` rows make a good
test for a site's own formatting.

- **What the API words for the customer is already in this display**: a checkout's refusals, the bounds of a top-up
  and of a way to pay, a discount code's least order, an extra not on offer with what is, the limits of money sent, the lucky wheel's words, a gift's and the
  draw's prize. Show them as they are. A notice's words are its bot's, in the display of the bot's messages
  ([notifications](Store-API-Notifications.md)); the admin API says every amount in full Toman
  ([the shop's admins](Store-API-Admins.md#what-it-is)).
- **A sum paid to the digit stays full Toman**, as the bot shows it: a card transfer's `amount` (and `amount_rial`, to
  copy), an online payment's `amount` and the gateway's `fee` inside it
  ([the card transfer](Store-API-Buying.md#card-transfer-and-the-receipt), [paying online](Store-API-Buying.md#paying-online)).
  Format those in the default display, whatever `price_display` says. A coin the customer sends themselves is written
  exactly as `link.coin.amount` says it, every decimal
  ([a payment made straight on a blockchain](Store-API-Buying.md#a-payment-made-straight-on-a-blockchain)).
- **An amount in another currency is never in this display**: `priced`, and a way to pay's, a payment's and a pay
  link's `currency_amount`, are decimal text at that currency's decimals (`"5.00"`, `"0.00012000"` for bitcoin). Show
  one as the API writes it — Latin digits, every decimal — with the currency's code after it, «5.00 USD», set apart
  left to right in Persian text (`<bdi dir="ltr">`), as the bot and the mini app do. Two are written by another name than
  their code: `XTR`, the Telegram Star a payment may be asked in, «250 Stars», and `TON`, «1.2345 GRAM»
  ([prices in another currency](Store-API-Buying.md#prices-in-another-currency)).
- **What a customer types is read in the unit they see, and sent as whole Toman.** The API reads every amount as whole
  Toman ([conventions](Store-API.md#conventions)), so «۸۸۰» typed in a shop that shows «۸۸۰ ت» and sent as it is would
  be 880 Toman. A number alone, or with the display's own unit, counts in what is shown — times ten to the `zeros`, of
  `currency` —, then a tenth of it for Rial (refuse one that is no whole Toman); «هزار» and «میلیون» count as themselves
  («۵۰ هزار تومان» is 50,000 Toman); «تومان» or «ریال» typed after a number, when it is not the display's unit, means
  exactly that currency («۲۰۰٬۰۰۰ تومان» is 200,000 Toman where the unit is «ت»). Before money moves, show the full Toman
  beside it — «۸۸۰ ت (۸۸۰٬۰۰۰ تومان)» —, as the bot and the mini app do, unless the display shows full Toman itself
  (`toman` with no zero dropped, or `rial` with one, under the unit «تومان»).
- **The display changes** whenever the shop saves it: read `GET /` again with what you cache, and drop an amount a
  customer typed in a display that changed meanwhile, as the mini app does.

## What it sells

`GET /plans` is exactly what the bot's «خرید اشتراک» offers now: every active category in the bot's order — an empty one
too — then the plans of no category (or of one switched off) as a last group with `"category": null`. A plan is listed
only while it can be bought and delivered: switched on, sold in purchases («در خرید» — a plan the owner sells only in
renewals is never listed, and `GET /plans/{id}` answers it `404`; its customers renew on it, and other services may
renew onto it: [a renewal](Store-API-Buying.md#a-renewal)), on a server able to sell it, and — in an agent's shop — covered by the
agent's traffic and not kept from sale by the main shop (servers it hides from the agent sell nothing new either) — and,
a plan priced in another currency, while that currency's rate is usable and its Toman is worked out at it
([prices in another currency](Store-API-Buying.md#prices-in-another-currency)). A shop without categories has this one group, or none when it sells nothing now. Read with a customer's
token, it is what the bot offers that customer ([read signed in](#read-signed-in)).

`GET /plans` → `200`
```json
{
  "groups": [
    {
      "category": { "id": 1, "name": "یک ماهه" },
      "plans": [
        {
          "id": 3,
          "name": "یک ماهه ۵۰ گیگ",
          "description": "مناسب استفاده روزانه",
          "checkout_note": "روی Happ و v2rayNG تست شده است.",
          "price": "120000.00",
          "first_purchase_price": "90000.00",
          "agent_price": null,
          "offer_price": "72000.00",
          "discount": { "source": "sale", "label": "فروش ویژه نوروز ۲۰٪", "percent": 20, "ends_at": "2026-03-21T20:30:00+00:00" },
          "traffic_gb": 50,
          "duration_days": 30,
          "duration_hours": 720,
          "devices": 2,
          "category_id": 1,
          "locations": [{ "id": 1, "name": "آلمان", "gifts_key": "5b1f0c3e" }, { "id": 2, "name": "هلند", "gifts_key": "5b1f0c3e" }],
          "badge": "bestseller",
          "priced": {},
          "billing": "term",
          "gb_price": null,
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
                { "id": 13, "kind": "wallet", "amount": "7200.00", "traffic_gb": null, "percent": false, "max_amount": null, "plan_name": null, "code_days": null, "for_friend": false, "words": "۷٬۲۰۰ تومان شارژ کیف پول", "picked": false, "location_ids": null }
              ]
            }
          ]
        }
      ]
    },
    {
      "category": null,
      "plans": [
        {
          "id": 7,
          "name": "نامحدود سه ماهه",
          "description": null,
          "checkout_note": null,
          "price": "450000.00",
          "first_purchase_price": null,
          "agent_price": null,
          "offer_price": "450000.00",
          "discount": null,
          "traffic_gb": 0,
          "duration_days": 90,
          "duration_hours": 2160,
          "devices": 0,
          "category_id": null,
          "locations": [{ "id": 2, "name": "هلند", "gifts_key": "97d170e1" }],
          "badge": null,
          "priced": {},
          "billing": "term",
          "gb_price": null,
          "gifts": []
        },
        {
          "id": 9,
          "name": "تست یک ساعته",
          "description": "برای اولین آشنایی",
          "checkout_note": null,
          "price": "5000.00",
          "first_purchase_price": "0.00",
          "agent_price": null,
          "offer_price": "0.00",
          "discount": null,
          "traffic_gb": 1,
          "duration_days": 1,
          "duration_hours": 1,
          "devices": 1,
          "category_id": null,
          "locations": [{ "id": 1, "name": "آلمان", "gifts_key": "97d170e1" }],
          "badge": null,
          "priced": {},
          "billing": "term",
          "gb_price": null,
          "gifts": []
        }
      ]
    }
  ]
}
```

| Field | Meaning |
|---|---|
| `checkout_note` | a note to show with it at checkout («یادداشت پیش‌فاکتور» — the apps it was tested on, a caveat), plain text: escape it, keep its line breaks; `null` for none |
| `price` | Toman. A `usage` plan's is its creation fee, paid once (`"0.00"` for none) |
| `first_purchase_price` | what a customer pays for it as their first purchase in the shop («قیمت خرید اول»), in Toman — below `price`, `"0.00"` a free first purchase; `null` for none, or — read with a customer's token — once they have bought a service ([first-purchase prices](#first-purchase-prices)) |
| `agent_price` | what the shop's agents and its colleagues pay for it («قیمت نماینده»), in Toman — below `price`; `null` for none, and for anyone else: a guest, a customer who is neither ([agent prices](#agent-prices)) |
| `offer_price` | what the reader pays for it today, in Toman: the lowest of its prices that is theirs, less their largest automatic discount; `price`'s own while there is none. Show this as the price ([discounts](#discounts)) |
| `discount` | the automatic discount `offer_price` took — `source` (`sale`, `personal` or `tier`), `label` (the customer's words: «فروش ویژه نوروز ۲۰٪», «تخفیف اختصاصی شما ۱۰٪», «سطح طلایی ۵٪»), `percent`, and a sale's `ends_at` (else `null`) —; `null` for none |
| `traffic_gb` | gigabytes, decimals allowed; `0` unlimited |
| `duration_hours` | the term, exactly, in hours — counted from the customer's **first connection**; `0` never ends. A plan may be sold by the hour (a one-hour test); a plan of whole days says its days × 24 |
| `duration_days` | the same term in whole days, rounded up — a one-hour plan says `1`; `0` never ends. Kept for the sites made before `duration_hours`: show the term from `duration_hours` |
| `devices` | devices at once; `0` no limit |
| `category_id` | the category it is listed under; `null` for the last group |
| `locations` | the servers it can be bought on today («لوکیشن» in the bot), in the plan's order — at least one; the customer picks one, which becomes `server_id` at checkout. Each says the `gifts_key` of what is given on it ([the gifts that come with a plan](#gifts-that-come-with-a-plan)) |
| `badge` | the label its card wears, as the shop set it on the plan: `bestseller` («پرفروش‌ترین»), `recommended` («پیشنهاد ما») or `vip` («VIP»); `null` for none. The shop chooses it — nothing is counted to make it |
| `priced` | what `offer_price` comes to in the currencies the plan's price is written in exactly — its «ارز قیمت» and its «قیمت ثابت ارزی» —, by code, after the same discount: `{ "USD": "4.00", "USDT": "4.08" }`; `{}` for a plan priced in Toman with no fixed price. Every price above is still Toman: a way to pay in one of these currencies asks this ([prices in another currency](Store-API-Buying.md#prices-in-another-currency)) |
| `billing` | `term` — its price buys its term and quota — or `usage` — the customer's wallet pays each GB as it is used ([a plan paid as it is used](#a-plan-paid-as-it-is-used)) |
| `gb_price` | what each GB costs on a `usage` plan, in Toman (`"5000.00"`); `null` on a `term` one |
| `gifts` | what comes with it today, bought at `offer_price`, offer by offer ([below](#gifts-that-come-with-a-plan)); `[]` for nothing |

`GET /plans/{id}` answers `{ "plan": … }`, one plan in the same shape, or `404` for one the shop does not sell now
(switched off, on no server able to deliver it, priced in a currency with no usable rate now, or — in an agent's shop
— more than the agent's traffic covers, or kept from sale by the main shop). Prices and locations change with
the shop: cache briefly (a minute) and read again before a checkout.

### A plan paid as it is used

A plan whose `billing` is `usage` is a «پرداخت به ازای مصرف» one ([Pay as you go](Pay-As-You-Go.md)): its service has no
quota and no end, the wallet pays each GB it uses at `gb_price`, and it is switched off while the wallet cannot pay.

- **Show it apart**: `gb_price` as its price («هر گیگابایت …»), and `offer_price` as a creation fee, paid once — nothing at
  `"0.00"`. Its `traffic_gb`, `duration_hours` and `duration_days` are `0`: do not call it unlimited. Its order must name
  the `gb_price` shown, as `expected_gb_price` ([the price per GB shown](Store-API-Buying.md#the-price-per-gb-shown)): a
  site that does not show it cannot sell the plan.
- **None is listed** while the shop's sale of them, or its «کیف پول» as a way to pay, is switched off.
- **The first-purchase price, the agent price and every discount** are the creation fee's. `gb_price` is the same for every
  reader.
- **Before the purchase**, read `GET /wallet` with the customer's token: `usage_starts_off` says that the service would be
  made switched off ([the wallet](Store-API-After-Buying.md#the-wallet)).
- **It is never listed among the plans to renew on**, and `gb_price` may change after the sale: the running services pay the
  new one from then on.
- **No gift comes with it**: its `gifts` is empty.

### Gifts that come with a plan

A shop may give something with a plan («هدیه همراه خرید», [Purchase gifts](Purchase-Gifts.md)): more days, traffic or
devices on that service, wallet credit, a free service, a discount code. A plan's `gifts` are the **offers** that hold for
the reader, in the shop's order, each with its gifts. Every sum in them is worked out for `offer_price`: another price — a
discount code's — may bring others, which the code's check answers ([discount codes](Store-API-Buying.md#discount-codes)).

| An offer's field | Meaning |
|---|---|
| `offer_id`, `name` | the offer, and the name the shop gave it, for its customers to read |
| `mode` | `all` — every gift of it —, `choice` — one, which the customer picks — or `random` — one, drawn by the shop as the service is delivered («جعبه شانس»): say «یکی از این‌ها», never which |
| `first_purchase` | it is for the customer's first purchase alone. A guest is read as a newcomer: say so beside it, since an account that has bought is not given it |
| `ends_at` | when the offer ends; `null` for no end |
| `renew_by` | on a renewal, until when a renewal is early enough for it ([early renewals](Store-API-After-Buying.md#renewing-early)); `null` for any other, as in the catalogue |
| `gifts` | its gifts |

| A gift's field | Meaning |
|---|---|
| `id` | what a `choice` is picked by: `gift_picks` of the order |
| `kind` | `days`, `traffic`, `devices`, `wallet`, `service` (a free service of another plan) or `code` (a discount code) |
| `words` | the gift in the customer's words, its money as the shop shows prices: enough to show it |
| `amount` | text: the days, the devices, the Toman of wallet credit or of a code — or, with `percent`, the code's percent —; `null` for traffic and a service |
| `traffic_gb` | a `traffic` gift's gigabytes, else `null` |
| `percent`, `max_amount` | of a `code`: `amount` is a percent, and the most it takes off, in Toman (`null` for no ceiling). Wallet credit that is a percent is already its Toman |
| `plan_name` | a `service`'s plan |
| `code_days`, `for_friend` | a `code`'s days, counted from when it is given; and whether it is for a friend's first purchase rather than the customer's own next order |
| `picked` | in a `choice`, the one given if the customer says nothing: the first. Show it chosen; always `false` elsewhere |
| `location_ids` | the locations that give it, when not all of the plan's do; `null` for all of them — a server may not hold a service to a number of devices, or sells packages nothing can be added to |

- **Read them again for the location picked**: a gift whose `location_ids` leaves it out is not given there. Of a `choice`
  whose `picked` one is not, the first that is given there takes its place.
- **Keep the `gifts_key` of that location** and send it with the order as `expected_gifts`: what was shown is then what is
  given, or nothing is ordered ([the gifts shown](Store-API-Buying.md#the-gifts-shown)). It is there without a gift too. Do
  not read anything in it, nor compare one plan's with another's.
- **They are not in `traffic_gb`, `duration_hours` or `devices`**: those are what the price buys. Show the gifts beside them.
- An agent or a colleague whose shop holds its perks back from them reads none ([the account](Store-API-Account.md#the-account)'s
  `perks`).

### Read signed in

`GET /plans` and `GET /plans/{id}` are anyone's, with or without a token. Sent with a customer's bearer token, they
answer the catalogue as that customer is offered it — as the bot offers it to them: its first-purchase prices, `null`
once they have bought, and its agent prices, `null` but for an agent or a colleague. A token that opens no session — expired, signed out, of
another shop — is the `401` of any customer endpoint (`WWW-Authenticate: Bearer`), never the guests' catalogue in its
place: forget the token, as anywhere ([tokens and sessions](Store-API-Sign-In.md#tokens-and-sessions)), and read the
catalogue again without it. A banned customer's is `403`. Cache only what you read without a token; a customer's own
read is theirs alone.

### First-purchase prices

A plan may have a price of its own for a customer's first purchase, `first_purchase_price` («قیمت خرید اول»): what a
customer who has never bought a service in the shop pays for it — a purchase of theirs paid and not given back
(delivered, being delivered, or failed and waiting for support) is one; a purchase refunded since is none, and neither is
an order never paid, one cancelled unpaid, a service given free or a wallet top-up. Every plan is sold to everyone: only what it costs differs. Each shop counts its own customers'.

- **A guest** reads it on every plan that has one: show it as the price of a first purchase, with `price` beside it —
  `"0.00"` is a free first purchase.
- **A customer who has not bought** reads it signed in, as a guest does, and `POST /orders` charges it
  ([a purchase](Store-API-Buying.md#a-purchase)); the order's `amount` is what it was made at.
- **One who has** reads `null` on every plan: they pay `price`. A request made again with its `Idempotency-Key` still
  answers the order it made, at its own amount.
- **Two at once** — both ordered at the first-purchase price, or with a code for a first purchase only, before either
  was paid —: the one paid first is their first purchase, and the other is never delivered. That order is `cancelled`
  and its money goes to the customer's wallet ([orders and payments](Store-API-After-Buying.md#orders-and-payments)); its
  `payment_credited` notice tells them why.
- **Its service renews at `price`**, by its customer or by itself ([a renewal](Store-API-Buying.md#a-renewal)) — at
  `agent_price` for an agent or a colleague.

### Agent prices

A plan may have a price for the shop's resellers, `agent_price` («قیمت نماینده»): what an agent of the shop pays for it,
and a customer of a group the shop marks «همکار» — a colleague. It is `null` but for them: a guest never reads it, and
neither does a customer who is neither.

- **Read signed in**, an agent's or a colleague's `agent_price` is what they pay: show it as the plan's price for them,
  with `price` beside it. `POST /orders` charges it, and their renewals are at it, by them or by themselves.
- **With a first-purchase price** — a colleague who has bought nothing yet reads both, and is charged the lower.
- **The order says** at which price it was made: `pricing` — `regular`, `first_purchase` or `agent`
  ([what a checkout answers](Store-API-Buying.md#what-a-checkout-answers)).

### Discounts

What a customer pays is priced in three steps, by the shop's one rule (the bot's too):

1. **The base** — the lowest of the plan's prices that is theirs (`price`, `first_purchase_price`, `agent_price`).
2. **The largest automatic discount** on it — a timed sale on the plan («فروش ویژه»), the customer's own percent
   («تخفیف اختصاصی», set by support) or their loyalty tier's —, never two added together. `offer_price` is the base less
   it, and `discount` says which it was. A guest reads the sales alone; read signed in, the customer's own and their
   tier's count too. A sale ends at `discount.ends_at`: read the catalogue again after it.
3. **A discount code** the customer types, on what step 2 left — at checkout, `discount_code`
   ([discount codes](Store-API-Buying.md#discount-codes)); `POST /discount-codes/check` quotes it before they pay.

A wallet top-up is never discounted. A renewal and extra traffic, time or devices get the same automatic discount (a sale
by the service's plan) and take a code too.

## Timed sales

`GET /sales` — the timed sales («فروش ویژه») running now, for a banner: the soonest to end first, those without an end
last. Sent with a customer's bearer token, it lists none for one the customers' perks do not reach (`GET /me`'s
`perks` false), whom no sale holds for.

`GET /sales` → `200`
```json
{
  "sales": [
    { "id": 4, "name": "فروش ویژه نوروز", "percent": 20, "ends_at": "2026-03-21T20:30:00+00:00", "plan_ids": [3, 7], "category_ids": [2], "order_types": ["purchase", "renewal"] }
  ]
}
```

`percent` is what it takes off; `ends_at` when it ends (`null`: until support stops it — a countdown needs it);
`plan_ids` the plans on sale now — switched on, not hidden by the owner, those sold only in renewals among them (which
`GET /plans` does not list) — that it holds for, those it names and those
filed under the categories it names (`null`: every plan; `[]`: none of them on sale now, though it may still reach a
renewal or an extra of a service on one); `category_ids` the categories it names, as stored (`null`: none);
`order_types` the kinds of order it holds for — `purchase`,
`renewal`, `extra_traffic`, `extra_time`, `extra_devices` — (`null`: every kind). It is for telling: what a sale takes
off a plan for its reader is already in the plan's `offer_price` and `discount` ([discounts](#discounts)), the largest
automatic discount alone.

## The tutorial

`GET /tutorial` — the shop's «آموزش» ([Tutorials](Tutorials.md)): `text`, the very intro the bot shows under its
«آموزش» button, in the shop's wording; and `platforms`, the devices offered under it — each switched on and with a
guide switched on, in the shop's order —, each with its guides switched on and their media, in order.

`GET /tutorial` → `200`
```json
{
  "text": "📚 <b>آموزش اتصال</b>\n\nدستگاهتان را انتخاب کنید تا برنامه‌های مناسب آن و آموزش قدم به قدم هر کدام را ببینید. …",
  "platforms": [
    {
      "id": 1, "name": "🤖 اندروید", "emoji_id": null, "kind": "android", "note": null,
      "guides": [
        {
          "id": 1, "title": "v2rayNG",
          "body": "۱. برنامه v2rayNG را از Google Play یا صفحه GitHub آن نصب کنید.\n۲. در «سرویس‌های من» سرویس خود را باز کنید و لینک اشتراک آن را کپی کنید.\n…",
          "links": [{ "label": "Google Play", "url": "https://play.google.com/store/apps/details?id=com.v2ray.ang" }],
          "import_url": "v2rayng://install-sub?url={link_encoded}#{name}",
          "featured": true,
          "media": [
            { "id": 7, "kind": "video", "url": "https://panel.example.com/api/store/v1/c4859b5b660377ef517299cf/tutorial/media/7", "label": null, "caption": "نصب و اتصال در یک دقیقه", "file_name": "v2rayng.mp4", "mime": "video/mp4", "size": 8388608, "in_bot_only": false },
            { "id": 8, "kind": "video", "url": null, "label": null, "caption": null, "file_name": "full-guide.mp4", "mime": "video/mp4", "size": 73400320, "in_bot_only": true },
            { "id": 9, "kind": "link", "url": "https://www.aparat.com/v/abc123", "label": "🎬 دیدن ویدیو", "caption": null, "file_name": null, "mime": null, "size": null, "in_bot_only": false }
          ]
        }
      ]
    }
  ]
}
```

- **Words** — `text`, a device's `note`, a guide's `body` and a media item's `caption` are Telegram's HTML: render only
  Telegram's tags — `<b>`, `<i>`, `<u>`, `<s>`, `<a href>`, `<code>`, `<pre>`, `<blockquote>`, `<tg-spoiler>`,
  `<tg-emoji>` (its plain emoji) — and show everything else as text: never put them into a page as HTML as they are.
  `emoji_id` is the premium emoji the bot draws for a name's leading emoji; a page shows the plain one in the name.
- **Devices** — `kind` (`android`, `ios`, `windows`, `macos`, `linux`, `tv`, `other`) is for putting the visitor's own
  device first and drawing its icon; it is never shown as text. `platforms` empty: show the text alone, as the bot does.
- **A guide** — `featured` is the one the shop suggests (⭐ «پیشنهادی»); `links` are where the app is installed from,
  each to open as a link.
- **Media** — `kind` is `photo`, `video`, `animation` (a GIF, or a silent MP4 Telegram keeps as one: play it muted, on
  a loop), `document` or `link`. A file's `url` is its address under this API (below): a picture for `<img>`, a video
  for `<video controls playsinline preload="metadata">`, a document to download; a link's `url` is its own address,
  with its button's `label`. `in_bot_only` — the file is the shop's bot's alone, `url` null: say to see it in the bot.
  An item neither the host nor the bot holds is left out.
- **«اتصال سریع»** — `import_url` hands the app a service's subscription link, a template: fill `{link}` with the
  service's `link` as it is, `{link_encoded}` with it URL-encoded (`encodeURIComponent`), `{name}` with the service's
  name URL-encoded; a template that ends in `#{name}` drops that end when the link has a `#` of its own. It starts with
  the app's own scheme in lower case (`v2rayng:`, `happ:`), never one no VPN app has — a script's, a browser's or the
  system's own pages, what starts or installs another app, the system's searches, help and settings, network shares and
  remote logins, mail, texts and calls, a proxy's own config (`vless`, `vmess`, `trojan`…; the full list:
  [Tutorials](Tutorials.md#quick-connect-addresses)), or any that starts with `ms-` or `x-apple` —, or is a web address;
  its own words hold no other address (`://`) than the link it is filled with. Check it again on your side, and open it
  only at the visitor's tap: a browser hands an app's scheme to the device itself. `null`: the app takes no such address, and the link is added in it by hand. It is for the link alone:
  offer it only for a service with a `link` — never filled with one of its `configs`, which the customer copies or
  scans ([services](Store-API-After-Buying.md#services)).

`GET /tutorial/media/{id}` — a media item's file, public under the store key, so `<img>` and `<video>` take it without
a header. A picture, a video or a GIF comes inline as its own type; any other file as `application/octet-stream` with
`Content-Disposition: attachment` (its name in `filename*`), never rendered. Every answer carries
`X-Content-Type-Options: nosniff`, `Cache-Control: public, max-age=3600` and an `ETag` (a `416` alone: `no-store`);
streamed from disk, it is never read whole. A picture comes without its metadata (no EXIF, no location); a video, a GIF
or another file byte for byte, as it was uploaded.

- **Byte ranges**, which iOS needs to play a video at all: `Accept-Ranges: bytes`, and one range in `Range` —
  `bytes=0-1023`, `bytes=1024-` (to the end) or `bytes=-500` (the last 500 bytes) — is a `206` with `Content-Range`
  and that part's `Content-Length`; a last byte past the end is the end. A range open at its end (`bytes=1024-`) of a
  picture, a video or a GIF is answered with 2 MB at most, a `206` whose `Content-Range` says the file's true size: a
  player asks the next part when it needs it. A file to download gets the whole rest. One that starts past the end, the
  last 0 bytes (`bytes=-0`) or any range of an empty file is a `416` with `Content-Range: bytes */<size>`, no body and
  `Cache-Control: no-store`; several ranges, another unit or a malformed one get the whole file, a `200`.
- **`If-None-Match`** naming its ETag is a `304` without a body.
- **A `404`** for an item `GET /tutorial` does not show (its guide or its device switched off, or the item gone), a
  link, or a file not on the host (`in_bot_only` included).

## How its servers stand

`GET /status` — the servers of the shop's plans that are switched on, in the servers' order (in an agent's shop, not
those the main shop hides from it) — never their addresses, their connectors or what their panels said. A plan switched
on that `GET /plans` leaves out (it can be delivered nowhere, an agent's traffic does not cover it, or it is sold only in
renewals — its customers use those servers) still brings its servers here.

`GET /status` → `200`
```json
{
  "servers": [
    { "id": 1, "name": "آلمان", "available": true, "checked_at": "2026-10-08T09:30:12+00:00" },
    { "id": 2, "name": "هلند", "available": true, "checked_at": "2026-10-08T09:30:09+00:00" },
    { "id": 3, "name": "فرانسه", "available": false, "checked_at": "2026-10-08T09:29:58+00:00" }
  ]
}
```

`available` — the server itself takes a new customer now (switched on, able to hand over what it delivers — checked and
serving subscription links, or giving configs or a username and password —, with room, the shop's account on its panel
not blocked); a server whose last contact failed is still available, as the bot still sells on it. It says nothing of a
plan: whether a plan can be bought on a server is its `locations` in `GET /plans`, the one word on that. `checked_at` —
when the shop last talked to it, `null` for never.

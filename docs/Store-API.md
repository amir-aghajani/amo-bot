[فارسی](fa/Store-API.md)

# Store API

For the developer of a shop's own website: a landing page and a customer dashboard, in Next.js or anything else that
speaks HTTPS and JSON. AmoBot is the shop — its Telegram bot, its panels and this API share one database and one set of
rules — so whatever a customer does on the website (signing in, buying, renewing, paying by card, reading notices,
writing to support) is what the bot and the support panel see. The site renders; AmoBot decides. The shop's own
Telegram mini app, which AmoBot ships, calls the same API under a key of its own ([two doors](#two-doors)).

The contract is [`resources/api/openapi.yaml`](https://github.com/amir-aghajani/amo-bot/blob/main/resources/api/openapi.yaml):
every operation under `/api/store/v1/{store}`, its parameters, its request body and its answers. The server's own
tests hold every request and answer to it. Where these pages and the YAML disagree, the YAML is right.

- The generated [Store API reference](Store-API-Reference.md) is every operation as the YAML describes it, and the
  [admin API reference](Store-Admin-API-Reference.md) the shop's admins' operations.
- The same description is one JSON file, the admins' paths included:
  [`docs/openapi.json`](https://github.com/amir-aghajani/amo-bot/blob/main/docs/openapi.json). The type names in the
  samples (`S['StoreSignInResponse']`) are its schema names.

The pages: this overview (the address, CORS, conventions, errors, a minimal client and the messages worth
recognising), [signing in](Store-API-Sign-In.md), [the account](Store-API-Account.md),
[the shop](Store-API-Shop.md) (public), [buying](Store-API-Buying.md), [after buying](Store-API-After-Buying.md),
[notifications](Store-API-Notifications.md), [support tickets](Store-API-Support-Tickets.md),
[reviews](Store-API-Reviews.md) and [the shop's admins](Store-API-Admins.md).

## How the shop sees it

- **One shop, many doors.** The bot, the panels, the website and the shop's Telegram mini app are surfaces over the
  same services. A business rule — who may renew, what a checkout charges, when an order is payable, what a refund
  gives back — lives in one domain service that every surface calls; no surface keeps a copy of it.
- **A customer is a customer.** One account per person per shop, whichever door they came through: a Telegram account,
  an email address, a Google account and a mobile number are all ways into the same account. Orders, services, the
  wallet, tickets and notices belong to the account, never to a way of signing in.
- **Merging, not refusing.** A person who signs up on the website and later adds the Telegram account that already has
  services gets one account: the newer merges into the older, everything it owned moving with it
  ([the merge offer](Store-API-Account.md#the-merge-offer)).
- **Every shop can have a website** — the main shop and each agent's (an agent is a reseller with a bot and a shop of
  their own). The website is set up per shop, and the store key in the address names that shop: its customers, plans,
  prices and texts are that shop's alone, and a customer of one shop is unknown to another.
- **No shell and no build step for the owner.** Everything is set up from the panel; the shop's email goes over the
  host's SMTP account, PHP's own mail or Resend's API; no queue worker is needed.

## Two doors

The store key in the address opens the API through one of two doors, each with a key of its own:

- **The shop's website** — the key of «تنظیمات وب‌سایت › اتصال» ([the base address](#the-base-address)). These pages are
  written for it.
- **The shop's Telegram mini app** — the customer side of the shop inside Telegram, which AmoBot itself ships and serves
  at `{APP_URL}/app/{its key}/`. The owner switches it on in «مینی‌اپ تلگرام»; the key is in the app's address there.

Both doors are the same shop: the same customers, sessions, catalogue, prices and rules. A token one door signed in
opens the other door's customer endpoints too. What differs:

| | The website's key | The mini app's key |
|---|---|---|
| Signing in | Telegram, Google, an email and a password, a code by SMS ([signing in](Store-API-Sign-In.md)) | Telegram's launch data alone, `POST /auth/mini-app` ([the mini app](Store-API-Sign-In.md#the-mini-app)) |
| `GET /` | `sign_in.mini_app` `false`, `app` `null` | `sign_in.mini_app` `true`, the website's ways in off, and `app`: how it looks ([what the site asks first](Store-API-Shop.md#what-the-site-asks-first)) |
| CORS | the website's origins ([calling from the browser](#calling-from-the-browser)) | none: the app is on the shop's own address |
| The captcha | while the website asks one | none |
| Reviews | the website's switch | the mini app's own switch |
| The admin API | `/admin/*`, while the website lets admins in | none: `GET /me`'s `staff` is `null` |

What only one door has is no route at all under the other's key: the router's own `404` (`صفحه مورد نظر پیدا نشد.`),
before a token is read — only a `POST`, `PUT` or `PATCH` whose body is not JSON is answered first, with the `415` every
path gives it ([messages worth recognising](#messages-worth-recognising)). The website's alone: its ways in
(`POST /auth/nonce`, `/auth/telegram*`, `/auth/google`, `/auth/register*`, `/auth/login*`, `/auth/password/*`,
`POST /auth/phone` and `/auth/phone/verify`), its captcha (`/captcha/*`), `POST /me/telegram/authorize`,
`POST /me/identities/telegram`, `POST /me/identities/google`, `POST /me/identities/phone` and `…/phone/verify`,
`POST /me/reauthenticate/phone`, and `/admin/*`. The mini app's alone: `POST /auth/mini-app`, its logo (`GET /app/logo`)
and the fingerprint secret (`PUT` and `DELETE /me/biometric`). The contract marks each of them `x-door`
([the reference](Store-API-Reference.md) says **Door**) but `/admin/*`, the website's without a mark.
`POST /me/reauthenticate` is at both doors, but its `mini_app` and `biometric` are the mini app's: through a website's
key, a `422` on `method`. A customer in the mini app adds an email to their account
([ways in](Store-API-Account.md#ways-in-adding-and-removing)), never Google — Google refuses its sign-in inside an
embedded browser —, and does not take their Telegram account off there (a `422` on `kind`): the app knows them by it.
The admin API refuses a session the mini app's launch data signed in (a `403`), though its token comes through the
website's key: the mini app is the customer side only.

## What the API covers

| Access | What |
|---|---|
| **Public** (the store key alone) | the shop (`GET /`), what it sells (`GET /plans`, `GET /plans/{id}` — a signed-in customer's token optional, read as theirs: [read signed in](Store-API-Shop.md#read-signed-in)), the timed sales running (`GET /sales`), what a customer may build (`GET /custom-services`), how its servers stand (`GET /status`), its tutorial (`GET /tutorial`), the reviews it shows and a review written, while the website takes them (`/reviews` — a signed-in customer's token optional, a guest's review behind the captcha), every way to sign in (`/auth/*`, but `POST /auth/logout`), the website's captcha (`/captcha/*`) and the mini app's logo (`GET /app/logo`) |
| **A customer's own** (their bearer token) | their account (`/me/*`); their services (`/subscriptions/*` — their own name for one, its configs one by one and its QR cards among them), one added by its link, one handed to another customer and one paid as it is used deleted among them; buying (`/payment-methods`, `/orders`, a service they build, renewals, extra traffic, time and devices, wallet top-ups, discount codes checked and those their orders gave them (`GET /discount-codes`), receipts, online payments asked about and the hash of a coin's transfer given); their orders and payments; the wallet, its ledger, money sent to another customer and gift codes; a free test account (`/test-account`), the lucky wheel (`/wheel`) and the nightly draw (`GET /lottery`); the referral program; every notice the shop sent them; and their support tickets (`/tickets/*`) |
| **The shop's admins** (an admin's bearer token, while the website lets them in) | the shop's daily work as its panels do it — receipts and payments, orders, services, customers, tickets, reviews, plans, referrals, broadcasts — under `/admin/*` ([the shop's admins](Store-API-Admins.md)) |

Not covered: the site's own content (blog, FAQ, app downloads). Every way the shop takes money goes through this API:
its wallet, card-to-card transfers with a receipt, and the online gateways its owner sets up — Telegram Stars and coins
sent straight to the owner's own wallet among them ([paying online](Store-API-Buying.md#paying-online)).

## Building a website, in order

The calls a typical shop website makes, in the order it needs them. Each step links to its page.

1. **The shop.** `GET /`, on your server: the shop's name, its bot and support link, whether it takes orders now, how
   it shows a price, the ways to sign in and the captcha
   ([what the site asks first](Store-API-Shop.md#what-the-site-asks-first)).
2. **The catalogue.** `GET /plans`, `GET /status`, `GET /reviews` and, while the shop offers it, `GET /custom-services`.
   They are public: render them on your server and cache them for a minute ([the shop](Store-API-Shop.md)).
3. **Signing in.** Telegram, Google, an email and a password, or a code by SMS, as `GET /`'s `sign_in` offers. Keep the
   token the sign-in answers, and after a sign-up with an email look at `customer.has_password`: while it is `false`, ask
   for a password there and then ([signing up with an email](Store-API-Sign-In.md#signing-up-with-an-email)).
4. **The customer.** `GET /me` for the account and the bell's count ([the account](Store-API-Account.md)). Read
   `GET /plans` again with the token: a signed-in customer may pay other prices
   ([read signed in](Store-API-Shop.md#read-signed-in)).
5. **The checkout.** The gifts that come with the plan and the one the customer picks
   ([the gifts shown](Store-API-Buying.md#the-gifts-shown)), `GET /payment-methods` for the ways to pay,
   `POST /discount-codes/check` for a code they type, then the ordering request — `POST /orders` for a plan — with a new
   `Idempotency-Key` ([buying](Store-API-Buying.md)).
6. **Paying.** The checkout's answer says what comes next: the service delivered from the wallet; a card to pay and a
   receipt to upload; an online gateway's page to open; or a coin to send, with where and how much
   ([what a checkout answers](Store-API-Buying.md#what-a-checkout-answers)).
7. **The customer's dashboard.** Their services, renewals and extras, orders, wallet and referral program
   ([after buying](Store-API-After-Buying.md)), their notices ([notifications](Store-API-Notifications.md)) and their
   support tickets ([support tickets](Store-API-Support-Tickets.md)).
8. **An admin area**, if you build one: the shop's daily work for its admins
   ([the shop's admins](Store-API-Admins.md)).

**A Telegram mini app** needs no building: the shop has its own, on the same API under its own key
([two doors](#two-doors)), and its bot opens it — from the menu button beside the message box and from the main
menu's «📱 اپلیکیشن فروشگاه». A website that wants its customers in Telegram links to the bot (`GET /`'s `shop.bot`).
The mini app's key signs nobody in but by Telegram's launch data and answers no other origin, so it is no key for a
website.

The rest of this page is what every call shares: the address, CORS, the conventions, the errors, a minimal client, and
the messages worth recognising.

## The base address

```
{APP_URL}/api/store/v1/{store-key}
https://panel.example.com/api/store/v1/c4859b5b660377ef517299cf
```

- The shop owner (or the agent, for their shop) copies it from the panel: «تنظیمات وب‌سایت › اتصال», the «آدرس API»
  card. `APP_URL` is wherever AmoBot is installed, sub-folder included.
- The store key — 24 lower-case hex characters — only names the shop. It is no secret: every browser request carries
  it. «ساخت کلید جدید» on the same card replaces it, and the old address stops answering at once.
- Paths on these pages are relative to the base: `GET /plans` is `GET {base}/plans`, and `GET /` is the base itself,
  without a trailing slash.
- A website starts switched off. Until the owner switches it on with the site's address — and after the key is
  replaced, or when an agent's shop closes — every endpoint answers `404` with `این فروشگاه فعلا در دسترس نیست.` It
  allows no origin then, so a page's `fetch` sees no answer at all (a `TypeError`, [below](#calling-from-the-browser));
  only a call from your server reads the `404`. The mini app's key answers the same while the mini app is off. An
  address that is no endpoint — a key that is not 24 lower-case hex characters, a path with a trailing slash, an
  endpoint only the other door has ([two doors](#two-doors)) — is the router's own `404` (`صفحه مورد نظر پیدا نشد.`). An endpoint called
  with a method it does not take is `405` (`این روش درخواست پشتیبانی نمی‌شود.`), its `Allow` header naming the methods
  it does take (readable from your server: CORS does not expose it).

## Calling from the browser

A page may call the API from the origin of the website's address (the address field of «اتصال») and from up to ten
more origins listed there — `http://localhost:3000` while you build. An origin is scheme, host and port:
`https://shop.example.com`, `https://www.shop.example.com` and `http://shop.example.com` are three origins, and
`http://127.0.0.1:3000` is not `http://localhost:3000`.

For an allowed origin a preflight (`OPTIONS`) is answered `204` — methods `GET, POST, PUT, PATCH, DELETE`, request
headers `Authorization, Content-Type, Idempotency-Key`, kept 600 seconds — and every answer, an error's too, carries
`Access-Control-Allow-Origin` and `Access-Control-Expose-Headers: X-Request-Id, Retry-After, WWW-Authenticate`. Every
Store API answer, whoever asked, says `Vary: Origin`, so a cache never hands one origin's answer to another. So:

- send no other custom header (`X-Requested-With`, a tracing header): the preflight refuses it and the browser never
  sends the request;
- never use `credentials: 'include'` — the API takes no cookies and allows no credentialed request;
- a page on any other origin gets no CORS headers: the browser hides the answer and `fetch` rejects with a
  `TypeError`. When every call fails that way, check «اتصال» — the switch, the address, the origins.

A body is JSON (see [Conventions](#conventions)), which a browser sends only after the preflight: a page of another
site cannot make its visitors' browsers post a sign-up, a sign-in or a reset to the shop.

## Calling from your server

A request without an `Origin` header — from a Next.js server component, a route handler, a build — is served as is.
That suits the public catalogue: render `GET /`, `/plans`, `/status` and `/reviews` on the server and cache them briefly
(`fetch(url, { next: { revalidate: 60 } })`). Every answer says `Cache-Control: no-store`, so no browser or CDN keeps one
by itself: any cache is the site's own.

Your server may also read a signed-in customer's data with their token. But `/plans` read with a token is that
customer's own ([read signed in](Store-API-Shop.md#read-signed-in)): never put it in a cache others read. And a form of
the site's own that carries the captcha is judged from your server ([the captcha](Store-API-Sign-In.md#the-captcha)).

Sign-ins are different. The API counts failed sign-ins, and what a sign-in costs it (nonces, states, emailed codes),
per client address, and records each session's device (from `User-Agent`) and address from the request that signed
in. Proxied through your server, every visitor would share your server's address: one customer's typos would lock
everyone out, and every device would read as your server. So send these from the visitor's browser: `/auth/*`,
`/me/reauthenticate`, `/me/telegram/authorize`, `/me/identities/*`, `PUT /me/password`, `POST /me/2fa/disable` — and
`POST /reviews`, whose pace is counted by address too. If you must proxy them, the shop owner has to list your server's
address in `TRUSTED_PROXIES` (the shop's [config.php](Config-Reference.md#keys-and-secrets)), and your proxy must append
the visitor's address to `X-Forwarded-For` and pass their `User-Agent` on.

## Conventions

- **JSON** both ways. Send `Content-Type: application/json` with every body: a `POST`, `PUT` or `PATCH` whose body is
  anything else — a form, text, a body that says nothing of itself — is refused with `415`
  (`بدنه این درخواست باید JSON باشد؛ آن را با Content-Type: application/json بفرستید.`). A JSON body is an object (or a
  list); one that does not parse is read as no body, so the answer is the operation's own `422` for what is missing. An
  operation that takes no body is sent with none. A JSON body is capped at 1 MiB (`413`
  `درخواست بزرگ‌تر از حد مجاز است.`).
- **A picture goes in a form** (`multipart/form-data`):
  - a receipt is a form ([the receipt](Store-API-Buying.md#card-transfer-and-the-receipt)) — sent as JSON it has no
    picture, a `422`;
  - opening a ticket (`POST /tickets`) and writing in one (`POST /tickets/{id}/messages`) take JSON or a form
    ([opening one](Store-API-Support-Tickets.md#opening-one)), and so does an admin's answer
    (`POST /admin/tickets/{id}/messages`).

  Any other body there is `415` (`بدنه این درخواست باید JSON یا فرم چندبخشی (multipart/form-data) باشد.`). A form's
  text fields are read as a JSON body's are, and must be UTF-8: one that is not is `422` on that field
  (`متن این فیلد درست نیست؛ آن را با کدگذاری UTF-8 بفرستید.`; a browser's `FormData` always is UTF-8). A form is not
  held to 1 MiB: its picture may be up to 10 MB (`422` on `file` past it). A file past what the host's PHP takes for
  one file is `422` on `file` (`فایل بزرگ‌تر از حد مجاز سرور است.`), and a form past what it takes for a whole request
  is `413` — never read as a form that sent nothing.
- **Money** is Toman as a decimal string with two places: `"120000.00"` — whole Toman, whatever the shop shows its
  customers. Never do arithmetic on floats; show an amount as the shop does, from `GET /`'s `shop.price_display` — full
  Toman («۱۲۰٬۰۰۰ تومان») until the shop chooses another display, «۱۲۰ ت» say
  ([showing a price](Store-API-Shop.md#showing-a-price)). A negative balance is a debt (an agent's credit in use, or support's debit by hand). An amount
  the API wrote is taken back as written (a top-up preset, [a wallet top-up](Store-API-Buying.md#a-wallet-top-up)).
- **Traffic** is bytes, as integers; a gigabyte is 1024³ bytes (`traffic_gb: 50` is 53 687 091 200 bytes). A traffic
  of `0` is unlimited, a term of `0` hours never ends, `0` devices is no limit.
- **A term** is `duration_hours`, exactly: a plan may be sold by the hour (a one-hour test, say). Beside it,
  `duration_days` is the same term in whole days, rounded up (a one-hour plan says `1`), kept for sites made before
  hourly plans: word a term from its hours.
- **Times** are ISO 8601 in UTC: `"2026-10-07T12:00:00+00:00"`. Show them in the shop's zone — a website's key does not say
  it (the mini app's does: `GET /`'s `app.time_zone`): ask the owner (it is `APP_TIMEZONE`, «تنظیمات پنل › برنامه») —, e.g.
  `new Intl.DateTimeFormat('fa-IR-u-ca-persian', { timeZone: 'Asia/Tehran', dateStyle: 'medium' })` for Jalali dates in
  Iran's time. A row's `created_at` or `updated_at` is null when the row was written outside AmoBot without it
  (imported, or added by hand in the database): show it as unknown.
- **What a customer types** may use Persian or Arabic digits: emailed codes (six digits and nothing else — take out a
  space or a dash before sending), authenticator codes (spaces and dashes are fine there), an invite code, a Telegram
  id, and the amounts below.
  - **Money** — a top-up, money sent to another customer, `GET /payment-methods`' `amount`, an order's
    `expected_amount` — is whole Toman, and takes
    thousands separators (`۱۵۰٬۰۰۰`, `۱۵۰،۰۰۰`, `150,000`, `150 000`), «هزار» or «میلیون» (`۵۰ هزار` is 50,000) and «تومان» after
    it. Any other word after it (`۵۰۰ ریال`) is refused, never read in the wrong unit. It is whole Toman whatever
    `shop.price_display` shows: where the shop drops zeros or counts Rial, read what the customer typed in the unit they
    see and send the Toman it makes («۸۸۰» typed where «۸۸۰ ت» shows is `880000`)
    ([showing a price](Store-API-Shop.md#showing-a-price)).
  - **Extra traffic, time or devices** are whole GB, days or devices: digits alone (separators allowed), no unit word.
- **Ids and switches**: send a row's id (`plan_id`, `server_id`, `method_id` …) as a JSON number — `true` is no id —
  and a switch as a JSON boolean.
- **Lengths** on these pages are characters as the shop counts them — Unicode code points: `😀` is one (a password's
  most, 72, is bytes). JavaScript's `.length` counts UTF-16 units, `😀` two: count a field with `[...text].length`.
  Only what the bot sends is measured Telegram's way, in UTF-16 units — why a `ticket_answered` notice may be cut
  ([notice types](Store-API-Notifications.md#notice-types)).
- **Optional fields**: leave out what does not apply (`JSON.stringify` drops `undefined`); send only the fields the
  contract describes.
- **Lists are paged**: 25 rows a page, newest first (tickets: the latest activity first). Ask for a page with `?page=`
  — from 1; a missing or unreadable one is 1, and one past the last answers the last. Each answer carries
  `meta: { page, per_page, total, last_page }`: show "page 2 of 7", and stop at `last_page`. The notices' and the
  tickets' `meta` also say `unread`, a badge's count; the reviews' say `summary`.
- **Enums** are lower-case strings (`active`, `awaiting_review`). New values may appear: show something sensible for
  one you do not know.
- **Words** the API sends — error messages, notices, method labels, plan and server names — are Persian, written for
  the customer. Show them as they are, in a right-to-left layout or with `dir="auto"`. An amount in them is in the
  shop's `price_display`; a notice's, in the display of its bot's messages, as the bot sent it
  ([notifications](Store-API-Notifications.md)); the admin API's, in full Toman.

## Errors

Every refusal and failure has one shape:

`POST /auth/register` → `422`
```json
{
  "message": "اطلاعات واردشده معتبر نیست.",
  "errors": {
    "email": ["ایمیل درست نیست؛ آن را مثل name@example.com بنویسید."],
    "password": ["رمز عبور باید دست‌کم 8 کاراکتر باشد."]
  },
  "request_id": "a47fde7a40fa8ca1"
}
```

- `message` — always there, in Persian: show it.
- `errors` — only when the refusal concerns request fields: each field's messages. Show them under their inputs. Some
  fields are not inputs the customer types — `status`, `plan_id`, `server_id`, `method_id`, `for`, `idempotency_key`,
  `expected_amount`, `expected_gb_price`, `expected_replaces`, `expected_gifts`, `gift_picks`, `panel`, `captcha`, `ids`, a provider's proof and its parts (`id_token`, `nonce`, a redirect's `code`, `state`,
  `code_verifier`, `code_challenge`, `redirect_uri`), the mini app's `init_data` and fingerprint `token`, and the
  captcha check's `token` and `action` — so show those as the
  form's message. A refusal of the request as a whole has no `errors`.
- `kept` — a boolean, only on the `503` to a transfer's hash: whether the shop kept it
  ([the hash of a transfer](Store-API-Buying.md#the-hash-of-a-transfer)). Every other answer is without it.
- `request_id` — 16 hex characters, also in the `X-Request-Id` header of every answer (readable cross-origin). With a
  5xx, show it as «کد پیگیری» so support can find the request in the shop's log.

| Status | In this API | The site |
|---|---|---|
| `200` | Done | — |
| `201` | Made: a ticket opened ([opening one](Store-API-Support-Tickets.md#opening-one)), a review written ([writing one](Store-API-Reviews.md#writing-one)), a service added by its link ([adding a service by its link](Store-API-After-Buying.md#adding-a-service-by-its-link)), or a free test account taken ([test accounts](Store-API-After-Buying.md#test-accounts)) | — |
| `202` | Taken, one more step: a code was emailed or texted, the account asks its second step, or a merge is offered | follow the answer's shape |
| `204` | Done, no body: signed out, a session ended | — |
| `401` | On a customer endpoint: no token, or its session ended — and on `GET /plans`, `GET /plans/{id}` and `POST /reviews`, a token sent whose session ended ([tokens and sessions](Store-API-Sign-In.md#tokens-and-sessions)) — the only meaning it has there, and the only `401` with `WWW-Authenticate: Bearer`. On `/auth/*`: the sign-in's proof did not hold (no such header) | forget the token and show the sign-in; on `/auth/*`, let them try again |
| `403` | The customer is banned (`حساب کاربری شما مسدود شده است.`) — or, on a change of how the account is signed in to or on handing a service or money to another customer, or deleting a service, a sign-in not recent enough: `WWW-Authenticate: Bearer error="insufficient_user_authentication", max_age=900` ([a recent sign-in](Store-API-Account.md#a-recent-sign-in)) —, or one too weak for an account that holds a role: `acr_values` in its place ([there](Store-API-Account.md#an-account-that-holds-a-role)). On `POST /reviews`: a guest's review while the website asks no captcha. On `/admin/*`: the admin API's door, or a decision no admin makes ([the shop's admins](Store-API-Admins.md#refusals)) | show the message and the support link; or prove a way in again, then retry (with `acr_values`, sign in anew) |
| `404` | The store key opens no website and no mini app (seen from a server only: a browser gets no answer); a row that is not this customer's, or no longer exists; a plan not on sale now; the reviews while the website (or the mini app) shows none; a captcha challenge asked of a website whose captcha takes none from the shop; the test accounts or the nightly draw while the shop runs none; the mini app's logo while it has none; an address no route has — one only the other door has among them ([two doors](#two-doors)) | — |
| `405` | An endpoint called with a method it does not take | — |
| `409` | Something changed in the same moment: the address took an account, the order was paid or closed elsewhere, the service is being changed — or an ordering request made again finds its order cancelled since ([the Idempotency-Key](Store-API-Buying.md#the-idempotency-key)), or an ordering request's price is no longer the `expected_amount` it was sent with ([the price shown](Store-API-Buying.md#the-price-shown)), nor its gifts those of its `expected_gifts` ([the gifts shown](Store-API-Buying.md#the-gifts-shown)), nor what a renewal replaces that of its `expected_replaces` ([a renewal](Store-API-Buying.md#a-renewal)). On `POST /auth/google`: the address is an account's that Google's word alone may not open ([Google](Store-API-Sign-In.md#google)). On `POST /subscriptions/claim`: the service is in another customer's account. On `POST /captcha/verify`: the website asks no captcha | read again, show the new state |
| `413` | A JSON body over 1 MiB, or a form over what the host's PHP takes for a whole request ([conventions](#conventions)) | a form: shrink its picture |
| `415` | A body that is not JSON — nor, where a picture goes, a form ([conventions](#conventions)) | send `Content-Type: application/json` |
| `422` | Refused: fields under `errors` — on `/me/*` a Telegram or Google proof that did not hold too, and the mini app's launch data or fingerprint secret —, a state under `errors.status`, or the request as a whole (a way in switched off, a nonce asked while neither Telegram nor Google sign-in is on) | show the messages |
| `429` | Too many tries ([limits and lifetimes](Store-API-Sign-In.md#limits-and-lifetimes)), or past one of the customer's own caps ([the Idempotency-Key](Store-API-Buying.md#the-idempotency-key), [the receipt](Store-API-Buying.md#card-transfer-and-the-receipt), [an online payment asked about](Store-API-Buying.md#paying-online), [reading a service now](Store-API-After-Buying.md#reading-a-service-now), [a service's configs](Store-API-After-Buying.md#a-services-configs-one-by-one), [a new link](Store-API-After-Buying.md#a-new-link), [the QR card](Store-API-After-Buying.md#the-qr-card), [sending money](Store-API-After-Buying.md#sending-money-to-another-customer), [the channels checked](Store-API-After-Buying.md#test-accounts), [the tickets' limits](Store-API-Support-Tickets.md#limits)) — or the admins' work on the VPN panels ([the shop's admins](Store-API-Admins.md#refusals)); wait the seconds `Retry-After` says | hold the action that long |
| `500` | The server failed (logged under `request_id`) | message and «کد پیگیری» |
| `502` | Something the shop relies on did not answer: Telegram, Google, a VPN server's panel, the mail server, the SMS provider | try again later |
| `503` | The shop's email does not go out — or its budget of sign-in emails is spent for now —, its budget of SMS is spent for now, the captcha could not be judged, an online payment's gateway — or the network of one made on a blockchain — could not be asked, the server's disk is too full to take a picture or the shop took its pictures for the day, the shop takes no orders now (its bot switched off — or, an agent's shop, its selling suspended by the main shop, where a receipt is still taken and what only prices an order answers a `422` on `status`: [buying](Store-API-Buying.md#the-flow)), the shop keeps as many sign-ins begun — or reviews waiting on support — as it takes, a service's QR card the server cannot draw ([the QR card](Store-API-After-Buying.md#the-qr-card)), the shop's database cannot be reached, or the shop is not installed | another way in, or later |

## Versioning

The `v1` in the path is the API's version and `resources/api/openapi.yaml` its contract. Within v1 an answer only gains
fields — none is removed, renamed or given another type — and a request goes on taking what it took; a change that
would break a website comes as v2, beside v1. Write the client to tolerate additions — a new field, a new enum value, a
new notice type — and to ignore what it does not know. The contract's objects are closed (`additionalProperties: false`)
for the shop's own tests: a site that validates answers against a copy of it must refresh the copy as the shop
upgrades, or an older copy refuses a newer answer.

## A minimal client

Types come from the contract — `docs/openapi.json` of the version the shop runs
(`npx openapi-typescript openapi.json -o lib/store-api.ts`) —; the rest is `fetch`:

```ts
// lib/store.ts — browser side
import type { components } from './store-api'
export type S = components['schemas']

const BASE = process.env.NEXT_PUBLIC_STORE_API! // https://panel.example.com/api/store/v1/c4859b5b660377ef517299cf

/** Where a bearer token is kept: read, written and forgotten in one place. */
export type Tokens = { get(): string | null; keep(token: string): void; clear(): void }
const keptIn = (storage: () => Storage, key: string): Tokens => ({
  get: () => storage().getItem(key),
  keep: (token) => storage().setItem(key, token),
  clear: () => storage().removeItem(key),
})
/** A customer's: in localStorage, so they stay signed in across visits. */
export const customerTokens = keptIn(() => localStorage, 'store-token')
/** An admin's: in sessionStorage, gone with the tab — never in localStorage (see the shop's admins). */
export const adminTokens = keptIn(() => sessionStorage, 'store-admin-token')

export class StoreError extends Error {
  constructor(
    readonly status: number,
    readonly body: S['ErrorResponse'],
    readonly retryAfter: number | null,
    readonly challenge: string | null, // WWW-Authenticate
  ) {
    super(body.message)
  }
  /** The first message under a request field, when the refusal names one. */
  on(field: string): string | undefined {
    return this.body.errors?.[field]?.[0]
  }
  /** The session ended: a 401 with `WWW-Authenticate: Bearer` — a sign-in's refused proof (/auth/*) has none. */
  get signedOut(): boolean {
    return this.status === 401 && /^Bearer\b/i.test(this.challenge ?? '')
  }
  /** A change of how the account is signed in to, refused for a sign-in that is not recent. */
  get needsRecentSignIn(): boolean {
    return this.status === 403 && /insufficient_user_authentication.*max_age/.test(this.challenge ?? '')
  }
  /** An admin's or an agent's session signed in too weakly: only a new sign-in, by a strong way, helps. */
  get needsStrongSignIn(): boolean {
    return this.status === 403 && /insufficient_user_authentication.*acr_values/.test(this.challenge ?? '')
  }
}

type Call = {
  method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'
  json?: unknown // a JSON body
  form?: FormData // a request with a picture: a receipt, a ticket's message
  key?: string // Idempotency-Key, for a request that orders
  signal?: AbortSignal
  tokens?: Tokens // whose token goes: the customer's, unless the call says otherwise
}

export async function store<T>(path: string, { method = 'GET', json, form, key, signal, tokens = customerTokens }: Call = {}): Promise<T> {
  const token = tokens.get()
  const headers: Record<string, string> = {}
  if (token) headers.Authorization = `Bearer ${token}`
  if (key) headers['Idempotency-Key'] = key
  if (json !== undefined) headers['Content-Type'] = 'application/json'

  const res = await fetch(BASE + path, { method, headers, body: json !== undefined ? JSON.stringify(json) : form, signal })
  if (res.status === 204) return undefined as T
  const body = await res.json().catch(() => null)
  if (res.ok) return body as T

  const wait = res.headers.get('Retry-After')
  const error = new StoreError(
    res.status,
    body ?? { message: `HTTP ${res.status}`, request_id: res.headers.get('X-Request-Id') ?? '' },
    wait === null ? null : Number(wait),
    res.headers.get('WWW-Authenticate'),
  )
  if (error.signedOut) tokens.clear() // the session ended: show the sign-in
  throw error
}

/** The admin area's calls — `/admin/*`, and `/me` as its admin — with the admin's token. */
export function admin<T>(path: string, call: Call = {}): Promise<T> {
  return store<T>(path, { ...call, tokens: adminTokens })
}

export const keepToken = (token: string, tokens: Tokens = customerTokens) => tokens.keep(token)

export async function signOut(tokens: Tokens = customerTokens) {
  await store<void>('/auth/logout', { method: 'POST', tokens }).catch(() => undefined)
  tokens.clear()
}
```

A customer signs in with `keepToken(token)` and the site calls `store()`; the admin area signs its admin in with
`keepToken(token, adminTokens)`, calls `admin()` and signs out with `signOut(adminTokens)` — an admin's token never
reaches `localStorage` ([the shop's admins](Store-API-Admins.md#signing-in)). `store()` is the browser's: it reads the
storage as it calls, so importing the module on a server is harmless, but render the public catalogue there with a plain
`fetch` ([calling from your server](#calling-from-your-server)).

## Every endpoint

Every operation — who may call it, its parameters, its body field by field, its answers — is the generated
[Store API reference](Store-API-Reference.md): the public ones first, then the signed-in customer's; the shop's admins' are
the [admin API reference](Store-Admin-API-Reference.md). Across all of them: a customer's operation answers `401` with
`WWW-Authenticate: Bearer` once the session ended, and `403` to a banned customer; one that changes how the account is
signed in to, gives a service or money to another customer, or deletes a service answers `403` with the challenge of
[a recent sign-in](Store-API-Account.md#a-recent-sign-in) unless the sign-in is at most 15 minutes old or proven again
since; an ordering request, and money sent to another customer, carries its
[Idempotency-Key](Store-API-Buying.md#the-idempotency-key) — a ticket opened, a message in it and a review may carry one
([opening one](Store-API-Support-Tickets.md#opening-one), [writing one](Store-API-Reviews.md#writing-one)), and so may an
admin's change that would add up or reach a customer twice
([a change sent again](Store-API-Admins.md#what-it-is)) —; and any of them may answer the error shape
([errors](#errors)).

## Messages worth recognising

**Never match on the Persian words.** They are for the customer, may be reworded in any release, and carry what varies —
an amount, a name, a wait («۵ دقیقه دیگر»), more than one reason for one status. Branch on the status, on the field
under `errors`, on `WWW-Authenticate` and on `Retry-After`. The table is for reading: what each answer means, and what to
do about it. An amount in them is in the shop's `price_display`: the examples show the default, full Toman.

What ordering, paying, a receipt and an online payment's check refuse is on the page that sells:
[refusals and what to do](Store-API-Buying.md#refusals-and-what-to-do),
[the receipt](Store-API-Buying.md#card-transfer-and-the-receipt), [paying online](Store-API-Buying.md#paying-online),
[the hash of a transfer](Store-API-Buying.md#the-hash-of-a-transfer).

| Status | Message | Where, and what it means |
|---|---|---|
| 404 | `این فروشگاه فعلا در دسترس نیست.` | every endpoint, read from a server: the store key opens no website — switched off, the key replaced, or an agent's shop closed — and no mini app |
| 404 | `صفحه مورد نظر پیدا نشد.` | an address that is no endpoint (a mistyped key or path, a trailing slash) |
| 405 | `این روش درخواست پشتیبانی نمی‌شود.` | an endpoint called with another method |
| 401 | `برای دسترسی باید وارد شوید.` | a customer endpoint: no token, or the session ended — the only 401 there, the only one with `WWW-Authenticate: Bearer` |
| 403 | `حساب کاربری شما مسدود شده است.` | the customer is banned |
| 403 | `برای این کار دوباره وارد شوید.` | a change of how the account is signed in to, a service or money handed to another customer, or a service deleted, the sign-in not recent (`WWW-Authenticate` says so): prove a way in again and retry |
| 403 | `این بخش فقط برای پشتیبانی فروشگاه است.` | `/admin/*`: the customer is no admin of the shop — the admin API's other refusals are [the shop's admins](Store-API-Admins.md#refusals)' |
| 409 | `این ایمیل از قبل حساب دارد؛ با روش همیشگی‌تان وارد شوید و گوگل را از تنظیمات حساب وصل کنید.` | `POST /auth/google`: the address is an account's Google may not open by itself — sign in its way, then add Google |
| 404 | `مورد درخواستی پیدا نشد؛ ممکن است حذف شده باشد.` | a row that is not theirs or no longer exists, a plan not on sale — or not theirs to buy (read signed in) |
| 415 | `بدنه این درخواست باید JSON باشد؛ آن را با Content-Type: application/json بفرستید.` | a body that is not JSON |
| 415 | `بدنه این درخواست باید JSON یا فرم چندبخشی (multipart/form-data) باشد.` | a receipt or a ticket's message in neither JSON nor a form |
| 401 | `ایمیل یا رمز عبور درست نیست.` | `POST /auth/login` |
| 401 | `این درخواست ورود منقضی شده یا قبلا استفاده شده است؛ دوباره وارد شوید.` | a nonce, a redirect's state or a second step's challenge spent, expired or another flow's — or a redirect's `code_verifier` that is not the one its challenge was made of: start again (on `/me/*` a 422 on its field) |
| 401 | `این ورود برای این وب‌سایت صادر نشده است؛ Client ID وب‌سایت را بررسی کنید.` | a token made for another Client ID — the site's configuration |
| 401 | `تلگرام شناسه حساب را نفرستاد؛ ورود باید دسترسی profile را بخواهد.` | the popup did not ask the `profile` scope — the site's code |
| 401 | `تلگرام کد ورود را نپذیرفت؛ دوباره وارد شوید.` | the redirect's code refused by Telegram: start again |
| 401 | `ورود از مینی‌اپ تایید نشد؛ مینی‌اپ را ببندید و دوباره از ربات باز کنید.` | `POST /auth/mini-app`: the launch data is not this bot's, was changed, or is over a day old — on `POST /me/reauthenticate` a 422 on `init_data`, over 15 minutes old there ([the mini app](Store-API-Sign-In.md#the-mini-app)) |
| 422 | `تایید با اثر انگشت یا چهره درست نبود؛ مینی‌اپ را ببندید و دوباره از ربات باز کنید.` | `POST /me/reauthenticate` with `biometric`: not the secret this session keeps (`errors.token`) |
| 422 | `این روش تایید فقط در مینی‌اپ فروشگاه کار می‌کند؛ با روش ورود دیگری تایید کنید.` | `POST /me/reauthenticate` with `mini_app` or `biometric` through a website's key (`errors.method`) |
| 422 | `این ورود مال حساب دیگری است؛ با یکی از روش‌های ورود همین حساب تایید کنید.` | `POST /me/reauthenticate`: a proof of another account |
| 422 | `این حساب با رمز عبور وارد نمی‌شود؛ با روش ورود دیگری تایید کنید.` | `POST /me/reauthenticate`: the account has no password |
| 422 | `ورود با تلگرام برای این وب‌سایت فعال نیست.` / `ورود با Google برای این وب‌سایت فعال نیست.` / `ثبت‌نام با ایمیل برای این وب‌سایت فعال نیست.` / `ورود با شماره موبایل برای این وب‌سایت فعال نیست.` | a way in switched off since `GET /` was read — sign-in by SMS also while no SMS goes out for the site |
| 422 | `ورود با تلگرام و Google برای این وب‌سایت فعال نیست.` | `POST /auth/nonce` while neither Telegram nor Google sign-in is on: no sign-in would take the nonce, so show neither button |
| 422 | `کد درست نیست یا منقضی شده است.` | an emailed or texted code (`errors.code`) |
| 422 | `شماره موبایل درست نیست؛ یک شماره موبایل ایران را مثل 09121234567 بنویسید.` | `POST /auth/phone` and the other phone forms: not an Iranian mobile (`errors.phone`) |
| 422 | `کد درست نیست؛ کد شش‌رقمی برنامه احراز هویت یا یکی از کدهای بازیابی را وارد کنید.` | `POST /auth/login/2fa` (`errors.code`) |
| 422 | `تایید امنیتی انجام نشد؛ دوباره تلاش کنید.` | the captcha (`errors.captcha`): reset the widget |
| 503 | `تایید امنیتی در دسترس نیست؛ کمی بعد دوباره تلاش کنید.` | the captcha could not be judged now (Cloudflare out of reach) |
| 503 | `فعلا ایمیلی از این فروشگاه فرستاده نمی‌شود؛ کمی بعد دوباره امتحان کنید یا از راه دیگری وارد شوید.` | the shop's email does not go out, or its budget of sign-in emails is spent for now: offer another way in |
| 503 | `ورود به وب‌سایت این فروشگاه الان شلوغ است؛ چند دقیقه دیگر دوباره امتحان کنید.` | the shop keeps as many sign-ins begun (nonces, redirect states) as it takes: later |
| 502 | `ایمیل فرستاده نشد؛ کمی بعد دوباره امتحان کنید.` | this email did not go |
| 502 | `پیامک فرستاده نشد؛ کمی بعد دوباره امتحان کنید.` | this SMS did not go: ask again at once ([a code by SMS](Store-API-Sign-In.md#a-code-by-sms)) |
| 503 | `فعلا پیامکی از این فروشگاه فرستاده نمی‌شود؛ کمی بعد دوباره امتحان کنید یا از راه دیگری وارد شوید.` | the shop's or the installation's budget of codes by SMS is spent for now: offer another way in |
| 502 | `تلگرام در دسترس نبود؛ چند لحظه بعد دوباره امتحان کنید.` / `Google در دسترس نبود؛ چند لحظه بعد دوباره امتحان کنید.` | the provider out of reach |
| 409 | `با این ایمیل همین حالا حسابی ساخته شد؛ با ایمیل و رمز عبور وارد شوید.` | `POST /auth/register/verify`: sign in instead |
| 429 | `تلاش‌های ناموفق زیاد بود؛ ۵ دقیقه دیگر دوباره امتحان کنید.` | too many failed sign-ins (the minutes vary; `Retry-After` has the seconds) |
| 429 | `درخواست‌ها زیاد بود؛ ۵ دقیقه دیگر دوباره امتحان کنید.` | too many nonces, states, codes or refused captcha tokens asked for |
| 429 | `درخواست‌های تایید زیادی فرستاده شد؛ …` | `POST /captcha/verify`: the website's 3,000 tokens in 10 minutes, or 120 refused ones from the visitor's network |
| 429 | `برای این ایمیل همین حالا درخواست شد؛ ۴۵ ثانیه دیگر دوباره امتحان کنید.` | a code went to this address a moment ago |
| 429 | `امروز ایمیل‌های زیادی برای این آدرس فرستاده شد؛ …` / `ایمیل‌های زیادی درخواست کرده‌اید؛ …` | the address had its emails for the day, or this network (or this customer, adding an email) asked for too many |
| 429 | `کدهای اشتباه زیادی برای این ایمیل وارد شد؛ …` | the codes emailed to this address were failed until it waits: no new code goes to it meanwhile |
| 422 | `حداقل یک روش ورود باید بماند.` | `DELETE /me/identities/{kind}`: the last way in |
| 422 | `این پیشنهاد ادغام دیگر معتبر نیست؛ دوباره تلاش کنید.` | `POST /me/merge`: start over |
| 422 | `نام حساب‌های تلگرامی از تلگرام خوانده می‌شود.` | `PATCH /me` on an account with Telegram |
| 404 | `بخش نظرات مشتریان فعلا خاموش است و نظر تازه‌ای نمی‌گیرد.` | `GET` and `POST /reviews` while the website's reviews are switched off (as a website starts) |
| 403 | `برای نوشتن نظر، اول وارد حساب خود شوید.` | `POST /reviews` from a guest while the website asks no captcha: sign in first |
| 503 | `این فروشگاه الان نظر تازه‌ای نمی‌گیرد؛ کمی بعد دوباره امتحان کنید.` | `POST /reviews` while 200 reviews wait on support: later |
| 429 | `نظرهای زیادی ثبت شده است؛ …` | `POST /reviews`: 20 reviews an hour from the network (IPv6 by its /48), 3 a day from the customer, or 20 an hour from every guest together |
| 422 | `این درخواست باید هدر Idempotency-Key داشته باشد؛ …` / `Idempotency-Key باید 1 تا 64 کاراکتر از حروف و ارقام لاتین، «-» یا «_» باشد.` | `errors.idempotency_key`: an ordering request, or money sent, without its key or with a malformed one — the site's code |
| 422 | `این درخواست پیش‌تر با اطلاعات دیگری فرستاده شده بود و این بار انجام نشد. اول نتیجه بار قبل را بررسی کنید؛ اگر این تغییر هم لازم است، فرم را ببندید و از نو بفرستید.` | `errors.idempotency_key`: a ticket, a message in it, a review, or on `/admin/*` a change, sent with a key that did another one ([a change sent again](Store-API-Admins.md#what-it-is)) |
| 409 | `همین درخواست یک بار فرستاده شده و هنوز در حال انجام است؛ چند ثانیه دیگر دوباره امتحان کنید.` | an admin's extension of a service, message or reminder sent again with its key while the first is still at work: the same request, the same key, a little later |
| 409 | `درخواست قبلی نیمه‌کاره ماند و معلوم نیست انجام شده یا نه؛ برای همین تکرار نشد. اول نتیجه را بررسی کنید؛ اگر انجام نشده بود، فرم را ببندید و از نو بفرستید.` | the same, once the first was cut short where nobody can say whether it was done (a panel that gave no answer): look first, then send it under a new key if it was not |
| 422 / 409 / 502 | `سرویسی با این لینک روی سرورهای فروشگاه پیدا نشد.`, `این سرویس در حساب مشتری دیگری است؛ …` and the like | `POST /subscriptions/claim` refused (`errors.link`; [adding a service by its link](Store-API-After-Buying.md#adding-a-service-by-its-link)) |
| 422 | `سرویس «پرداخت به ازای مصرف» تمدید نمی‌شود؛ …` / `سرویس «پرداخت به ازای مصرف» حجم، زمان یا کاربر اضافه نمی‌گیرد؛ …` / `سرویس «پرداخت به ازای مصرف» به حساب دیگری منتقل نمی‌شود.` | what a service paid as it is used does not have (`errors.status`): offer none of it when the service's `metered` is true ([such a service](Store-API-After-Buying.md#a-service-paid-as-it-is-used)) |
| 422 / 502 | `سرور الان جواب نمی‌دهد؛ کمی بعد دوباره امتحان کنید. …` | `POST /subscriptions/{id}/delete`: its last usage could not be read, so nothing was deleted — later ([deleting a service](Store-API-After-Buying.md#deleting-a-service)) |
| 429 | `درخواست‌های پرداخت زیادی فرستاده‌اید؛ …` / `پرداخت را زیاد بررسی کرده‌اید؛ …` / `برای این پرداخت چند هش پشت هم فرستاده‌اید؛ …` / `اطلاعات سرویس را زیاد به‌روز کرده‌اید؛ …` / `لینک سرویس را زیاد عوض کرده‌اید؛ …` / `برای افزودن سرویس زیاد تلاش کرده‌اید؛ …` / `درخواست‌های زیادی فرستاده‌اید؛ …` | a customer's own caps: ordering requests, online payments asked about, hashes given for one payment, a service read now, new links, links sent to add a service, requests that ask Telegram about the shop's required channels (20 a minute) |
| 429 | `تصویرهای زیادی فرستاده‌اید؛ …` | 10 pictures uploaded in an hour — receipts and tickets' pictures together, one budget |
| 503 | `فضای ذخیره سرور پر شده و فعلا تصویری پذیرفته نمی‌شود؛ کمی بعد دوباره امتحان کنید.` | a receipt or a ticket's picture while the server's disk is too full: try again later |
| 503 | `امروز بیش از این تصویری پذیرفته نمی‌شود؛ چند ساعت دیگر دوباره بفرستید.` | a receipt or a ticket's picture once the shop took 1 GB of pictures in a day: try again in a few hours |
| 502 | `اطلاعات این سرویس الان از سرور خوانده نشد؛ کمی بعد دوباره تلاش کنید.` | `POST /subscriptions/{id}/refresh` |
| 422 | `چیزی برای تغییر فرستاده نشد؛ تمدید خودکار یا نام دلخواه سرویس را بفرستید.` | `PATCH /subscriptions/{id}` with neither `auto_renew` nor `label` |
| 503 | `تصویر QR این سرویس الان ساخته نشد؛ لینک اشتراک را کپی کنید.` | `GET /subscriptions/{id}/qr`: the server cannot draw the card — show the link to copy |
| 503 | `تصویر QR این کانفیگ ساخته نشد؛ خود کانفیگ را کپی کنید.` | `GET /subscriptions/{id}/qr?config=N`: a config too long for a code (no field) — show the config to copy |
| 503 | `تصویر QR این فایل کانفیگ ساخته نشد؛ به جای آن از خود فایل یا متن آن استفاده کنید.` | `GET /subscriptions/{id}/qr?config=N`: a config that is a file, its text over 450 bytes (no field) — offer the file to download and its text, never its `conf://` line ([configs that are files](Store-API-After-Buying.md#configs-that-are-files)) |
| 503 | `این کانفیگ در کانفیگ‌های فعلی سرویس نیست؛ کانفیگ‌ها را دوباره بگیرید.` | `GET /subscriptions/{id}/qr?config=N` (`errors.config`): no config at `N` among those last read for the service — read them again (`GET …/configs`), never offer that one ([the QR card](Store-API-After-Buying.md#the-qr-card)) |
| 429 | `تصویر QR سرویس را زیاد خواسته‌اید؛ …` | `GET /subscriptions/{id}/qr`: 30 cards a minute |
| 422 | `الان نمی‌شود کانفیگ‌های این سرویس را جدا گرفت.` | `GET /subscriptions/{id}/configs` (`errors.status`): the service offers no configs to open (`configs_offered` false) — read it again |
| 503 | `کانفیگ‌های این سرویس الان در دسترس نیست؛ کمی بعد دوباره امتحان کنید.` | `GET /subscriptions/{id}/configs`: none could be had now ([a service's configs one by one](Store-API-After-Buying.md#a-services-configs-one-by-one)) — later |
| 429 | `کانفیگ‌ها و اطلاعات سرویس را زیاد از سرور خوانده‌اید؛ …` | `GET /subscriptions/{id}/configs`: 10 a minute, together with `POST …/refresh` |
| 404 | `این فروشگاه فعلا اکانت تست نمی‌دهد.` / `این فروشگاه فعلا قرعه‌کشی شبانه ندارد.` | `/test-account` or `GET /lottery` while the shop runs none (`GET /`'s `shop.programs`) |
| 404 | `این مینی‌اپ لوگویی ندارد.` | `GET /app/logo` while the mini app has none (`app.logo_url` is `null`) |
| 422 | `این بخش برای حساب‌هایی است که به تلگرام وصل‌اند؛ …` / `اول در ربات فروشگاه شماره موبایل خود را تایید کنید و بعد دوباره امتحان کنید.` / `اول در «…» عضو شوید و بعد دوباره امتحان کنید.` | `POST /test-account` and `POST /wheel/spin` (`errors.status`; `GET /test-account`'s `refusal`): what the bot asks before anything free — a Telegram account, the customer's own number, the shop's channels joined ([test accounts](Store-API-After-Buying.md#test-accounts)) |
| 422 | `حساب تلگرام از داخل مینی‌اپ جدا نمی‌شود؛ …` | `DELETE /me/identities/telegram` through the mini app's key (`errors.kind`): the website removes it |
| 409 | `این سرویس همین حالا در حال تغییر است؛ چند لحظه بعد دوباره تلاش کنید.` | the service is being changed: try again shortly |
| 422 | `این تیکت بسته شده است.` | `POST /tickets/{id}/close` on a closed ticket (`errors.status`) |
| 422 | `امتیاز را پس از بسته شدن تیکت می‌توانید ثبت کنید.` | `POST /tickets/{id}/rating` on a ticket not closed (`errors.status`) |
| 422 | `این تیکت به سقف پیام‌ها رسیده؛ تیکت تازه‌ای باز کنید.` | `POST /tickets/{id}/messages`: the ticket holds 200 messages — offer a new ticket (`errors.status`) |
| 422 | `این تیکت بیشتر از ۲۰ تصویر از شما نمی‌گیرد؛ پیام را بدون تصویر بفرستید، یا تیکت تازه‌ای باز کنید.` | `POST /tickets/{id}/messages` with a picture: the ticket keeps 20 the customer uploaded (`errors.file`) |
| 429 | `تیکت‌های زیادی باز کرده‌اید؛ …` / `پیام‌های زیادی فرستاده‌اید؛ …` / `تصویرهای زیادی خواسته‌اید؛ …` | the tickets' caps: tickets opened, messages and ratings written, pictures read |
| 404 | `این پیام تصویری ندارد.` | a ticket message's attachment address, for a message without a picture |
| 404 | `فایل این تصویر دیگر روی سرور نیست.` | a ticket message's picture no longer kept (`attachment.kept` false: do not ask for it) |
| 404 | `این تصویر دیگر در تلگرام نیست.` | a ticket message's picture sent in the bot, which Telegram no longer hands over (`kept` stays true for those) |
| 409 | `این وب‌سایت تایید امنیتی ندارد؛ آن را در پنل، تنظیمات وب‌سایت، روشن کنید.` | `POST /captcha/verify` while the website asks no captcha |
| 404 | `تایید امنیتی این وب‌سایت چالشی از فروشگاه نمی‌گیرد.` | `GET /captcha/challenge` while the website's captcha draws its own (Turnstile), or it asks none |
| 422 | `اطلاعات واردشده معتبر نیست.` | a form's fields refused: see `errors` |
| 422 | `متن این فیلد درست نیست؛ آن را با کدگذاری UTF-8 بفرستید.` | a form field that is not UTF-8 (under its field) |
| 413 | `درخواست بزرگ‌تر از حد مجاز است.` | a body over 1 MiB, or a form over what the host's PHP takes: shrink the picture |
| 503 | `دیتابیس فروشگاه در دسترس نیست؛ …` | the shop's database cannot be reached (down, out of reach, refusing the shop's credentials, or out of connections): any request, until it answers again |
| 500 | `خطایی در سرور رخ داد. لطفا بعدا دوباره تلاش کنید.` | the server failed: show `request_id` |

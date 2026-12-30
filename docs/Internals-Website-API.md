[فارسی](fa/Internals-Website-API.md)

# Internals: website API

The Store API that a shop's own website and its Telegram mini app talk to, the customers' accounts on them, the shop's
admins working from the website, and the panels' controllers — `app/Modules/{Store,Accounts,Admin}`. This page is how
they fit together and why; what a website's developer sees is in [Store API](Store-API.md) and its pages, what an owner
sees in [Website](Website.md). The mini app's own code is [Internals: mini app](Internals-Mini-App.md).

## The modules

| Module | What it owns | Open first |
| --- | --- | --- |
| Store | the Store API's two doors and CORS, the website and mini app rows and their settings, everything a signed-in customer does through them, the admins' door | `Http\StoreMiddleware`, `Contracts\Door`, `Http\StaffMiddleware`, `Services\Websites`, `Services\MiniApps`, `Services\CustomerCheckout` |
| Accounts | customers' sign-in on a website or the mini app: sessions, one-use challenges, OpenID providers, email and password, a code by SMS, two-factor, the mini app's launch data, ways in, merges | `Services\ProviderSignIn`, `Services\EmailSignIn`, `Services\PhoneSignIn`, `Services\MiniAppSignIn`, `Services\CustomerSessions`, `Services\AuthChallenges` |
| Admin | the panels' API controllers and the panel-only services (dashboard, queues, customer page, client errors, system status) | `Api\*Controller`, `Services\DashboardStats` |

**Store leans on Accounts, never the other way.** What signing in needs of a website is Accounts' own interface,
`Contracts\SignInSite`, which Store's `Contracts\Door` extends and both `Store\Models\Website` and `Store\Models\MiniApp`
implement; no Accounts file names a Store class. `tests/Unit/Core/LayersTest` holds that, and the module map as a whole.

## The rules to keep

1. **A controller has no rule of its own**: it loads the row, calls one service — the one the bot uses — and presents the
   answer. Refusals are exceptions the error handler answers, so an action catches nothing it does not word itself.
2. **What only one door has is a 404 through the other**, before a token is read.
3. **A customer's rows are read through their own query** (`where('user_id', …)`), so another customer's id is a 404 like a
   row that never existed.
4. **No answer tells whether an address or a number has an account.**
5. **A leaked token alone takes no account over and gives nothing away**: what does needs a recent sign-in.
6. **An ordering request is judged by its key first**: a retry never orders or charges twice, whatever changed since.
7. **The price shown is the price charged**: what the site lists are the quotes the order is made at, and what it showed is
   compared as it orders.
8. **A budget is counted before the attempt is judged**, so attempts sent at once cannot slip past it.

## The request path

Besides `/health`, `/api/app` and the installer's `/api/install`, routes/api.php mounts these families of routes:

```
/api/admin, /api/agent ── Session · CSRF header · PanelAuthMiddleware (owner or agent)
    $operations       the shop's daily work (lists, payments, orders, tickets, …)
    $configuration    the shop's settings (methods, bot settings, texts, the website, …)
/api/bot-admin/{owner|agent} ── the panels' routes for the bot's management, in-process only
/api/store/v1/{store} ── StoreMiddleware (the key opens a website or a mini app; the request runs in its shop) · JSON bodies
    public            GET /, the catalogue, the sales, the tutorial and its files, the reviews
    website only      WebsiteOnlyMiddleware → the website's ways in (/auth/*), its captcha
    mini app only     MiniAppOnlyMiddleware → POST /auth/mini-app, GET /app/logo
    customer          CustomerAuthMiddleware (bearer token) — and RecentSignInMiddleware on what changes the ways in
                      or gives a service or money away
    website only      … · CustomerAuthMiddleware → adding Telegram, Google or a number, proving a sign-in by SMS
    mini app only     … · CustomerAuthMiddleware → PUT and DELETE /me/biometric
    /admin            WebsiteOnlyMiddleware · CustomerAuthMiddleware · StaffMiddleware → $operations again, never $configuration
```

- **The doors.** `StoreMiddleware` reads the 24-hex store key, finds the open website (`Websites::open()`) or else the
  open mini app (`MiniApps::open()`) across shops, runs the request in that shop (`CurrentBot::run`) and in its web price
  style, and puts the door on the request (`StoreMiddleware::door()`). Any other key is the same 404, whatever the path
  under it. What only one door has is a route group whose outermost guard is `WebsiteOnlyMiddleware` or
  `MiniAppOnlyMiddleware`; the description marks those operations `x-door`
  ([API contract](API-Contract.md#what-the-description-holds)), and `ApiDescriptionTest` and `MiniAppDoorTest` hold the
  routes and the marks together.
- **JSON only.** `JsonBodiesMiddleware` answers 415 to a body that is not JSON, except multipart on the routes marked
  `UPLOAD`. A form body is a CORS "simple request" any site can make a browser send without a preflight; refusing it means
  a sign-in posted from another site always needs the preflight.
- **CORS** is `Store\Http\WebsiteCorsPolicy`: only a Store API path, only an origin the open website lists. The mini app,
  on the shop's own address, allows none — not even Telegram's web client, which frames the page, not the API —, and the
  panels' API never answers an origin.
- **Optional sign-in.** `OptionalCustomerMiddleware` lets a request without a token through as a guest, but sends one with a
  token through the customer's door whole: a bad token is a 401, never quietly a guest.

## Customers' sign-in

A website customer is the same `users` row the bot serves; a customer may have a Telegram account, an email (with a
password), a Google account, a mobile number, or any mix (`Enums\WayIn`).

- **Telegram and Google** share `ProviderSignIn`: `nonced()` checks an id_token against a nonce the shop issued — the token
  verified before the nonce is spent, so a provider outage leaves the nonce for a retry —; `prove()` runs any proof under
  the address's sign-in throttle and turns a failed one into a 422 on its field for a signed-in customer (a 401 would tell
  the site their session ended). `Oidc\Jwks` keeps each provider's keys and asks for them again at most once a minute, so
  a provider out of reach holds no sign-in for the whole timeout each time.
- **Telegram's redirect flow** is code + PKCE with the verifier kept by the browser: a code and state carried to another
  browser open nothing. A state belongs to whoever asked: a sign-in's is spent only by a sign-in, a signed-in customer's
  only by that session.
- **Google's email** is trusted only when Google is that address's authority now (`email_verified`, and @gmail.com or a
  Workspace `hd`), otherwise an address someone else owns today could take over an account.
- **Email and password** (`EmailSignIn`): sign-up and reset answer the same whether the address has an account and send a
  different email; a wrong address is checked against a hash of the same cost as a real one. **A sign-up that finds
  another waiting with a different password is contested** (`contested()`): the code in the inbox may be a stranger's, so
  the account is made without a password and with only what both typed alike. A third sign-up changes nothing of it, nor
  does a code expired (remembered six hours more) or tried out: a stranger would only wait for it. A sign-up refused while
  another is on its way to its code leaves what it would have kept (`ChallengePurpose::SignUpRefused`), which the other
  reads once its own is kept. A wrong code counts only while one waits, and one waits for an address without an account
  too, sent to nobody: otherwise the 429 would tell the two apart.
- **A code by SMS** (`PhoneSignIn`) goes to an Iranian mobile whether or not it has an account, and signs in the customer
  whose `users.phone` it is, or registers a newcomer. Of two accounts with the number it opens the one with Telegram, then
  the one seen last, and offers the other as a merge. It is weaker than a provider (a SIM swapped, a number given to
  someone else), so an account with two-factor sign-in still asks its second step, and `SignInMethod::strong()` leaves it
  out. A blind guess locks nobody out: wrong codes count only while a code waits, and never stop a code going.
- **Two-factor** (`TwoFactor`) is the second step of a password and of an SMS sign-in. A password reset leaves it on and
  keeps the new password in the second step's challenge: the email alone must not get past it. A new password ends every
  second step begun before it, with the sessions.
- **The mini app's launch data** (`MiniAppSignIn`): `Support\LaunchData::read()` checks `Telegram.WebApp.initData` as
  Telegram's documentation says, and answers who and when. A sign-in takes data up to a day old, and the session's
  `authenticated_at` is **the launch's moment, not now**: an old launch signs in, but proves nothing a recent sign-in
  guards.

**Sessions** (`CustomerSessions`): a bearer token per device, only its sha256 kept, per shop, idle after 30 days, ended
after 180. A session is the shop's, not its door's: a token either door signed in opens the other's customer routes too.

**A recent sign-in** (`RecentSignInMiddleware`, 15 minutes from `authenticated_at`) is asked for changes to the ways in, the
password, two-factor, a merge, a service or money handed to another customer, and a customer's own delete. `POST
/me/reauthenticate` proves a way in again (`Reauthentication`); the mini app has two of its own: fresh launch data, and a
secret Telegram keeps behind the device's fingerprint (`PUT /me/biometric`, only its sha256 on the session), which proves
the session's holder and not a way in.

**A strong sign-in** (`SignInMethod::strong()`, the session's `method`) is asked before that of an account that holds a role
in running a shop (`Users\Services\StaffAccounts`: an admin's, an agent's, the owner's, the agent's own in their bot), by
`StaffSignInMiddleware` on the same routes. A customer's session is made strong by a strong way proven on it; a role's
never is (`CustomerSessions::reauthenticated()`), or a stolen password would enrol its own second step and be strong. A
role sits on the account's row but was given to its Telegram account, which is whom `AdminSeats` seats: so nothing on the
website takes that account off, puts another there or merges the row from outside. The writes ask it again in their own
`UPDATE` (`StaffAccounts::none()`), for a role given while the request ran.

**Challenges** (`AuthChallenges`) are every short-lived secret: kept as a hash with an encrypted payload, spent once by one
conditional DELETE. Six-digit codes are kept as an HMAC under a key derived from APP_KEY, and each challenge counts its
tries on its row. What anyone may ask for without an account is capped per shop (`LIVE_MAX`), so strangers cannot fill the
table.

**Budgets** (`SignInThrottle`). All of the website's sign-in failures count in one way, loose per address because mobile
carriers put many customers behind one, tight per account. What a sign-in costs the shop (a nonce, an email, an SMS, a
captcha check) is held per network before anything is tried; emails and SMS have budgets of their own, given back when
none went. The website's captcha guards sign-up, password sign-in and reset.

## Ways in and merging accounts

`Identities` adds a way in only after proving it the way it signs in, then: already this account's (nothing to do), the
account has another of the kind (refused), nobody's (filled by one conditional UPDATE while the slot is empty), or
another account's — then `MergeOffers` describes that account and hands out a one-use ticket. An account reached by its
email address alone is offered no merge while it has two-factor on: a merge must not open what a reset cannot. One that
holds a role is merged from its own strong session alone. Removing a
way in never removes the last one; through the mini app Telegram is never taken off, since the app and the bot know the
customer by it.

`AccountMerger` keeps the older account and moves everything the other owned.

- **Every column that points at `users` is in `REFERENCES`**, with a foreign key or without one.
  `AccountMergerReferencesTest` reads database/schema.php and fails when a new one is missing, so a merge never leaves rows
  behind.
- **The rules are judged again under the locks** (both rows, in id order): whether the other account still holds the way in
  the offer was about, and has no second step the offer would get past. What the offer carried — a password, a Google
  account — is written in the same transaction.
- **A merge never brings a «همکار» group into an admin's or an agent's account** (`leaveAgentGroups()`): that group sets
  agent prices, and a second account merged in would be a way around [the rule below](#the-shops-admins-on-the-website).
  Nor does it bring the other account's sessions there (`endSignIns()`): they proved another account. Nor does it make a
  loop of referrals.
- After the commit each service whose client names its owner otherwise is relabelled
  ([a change of owner](Internals-Services.md#service-transfers)), as when a Telegram account is linked or taken off.

## The shop on the website

Everything a customer does on the site — or in the mini app — goes through the services the bot uses; the Store
services only add the API's shape and limits.

### Buying

`CustomerCheckout` is the bot's checkout (`Payments\Services\Checkout`) under the bot's rules. Every ordering request
carries an `Idempotency-Key`, and is judged in this order:

1. **The key's order**, when it can be paid no more (paid, with support, or closed: `CheckoutTurns::decided()`), is the
   answer, whatever way to pay, code or gifts are named now, and before any gate.
2. **A turn.** `CheckoutTurns` serves the requests of one key one at a time: judged while the first was still paying, a
   second could be refused for a price changed since, its site would try anew under a new key, and one wish would be paid
   twice. It waits some five seconds, then is a 429.
3. **The gates and the shop**: through the mini app the bot's gates (`CustomerGates::holdBackOrder()`); while the bot's
   master switch is off, or an agent's selling suspended, a 503.
4. **What was shown** is compared with what is, and nothing is ordered when they differ: `expected_replaces` (what a renewal
   replaces), `expected_gifts` and, just before the payment, `expected_amount` are a 409 with what it is now. A client that
   leaves one out is not asked. `expected_gb_price` alone must be sent (a 422): a client that does not know usage plans
   would read one as free and unlimited.

A renewal goes through `CustomerRenewal::preview()`, whose refusal `refused()` turns into the field and words the site
shows; one paid that was not delivered, another having come ahead of it, is a 409 in the customer's words (`landed()`), on
a replay of its key too.

- **Prices in another currency**: every amount stays Toman, and `priced` beside it is the core's exact prices after the same
  discounts. A way to pay says its gateway's `currency` and what it would ask (`PaymentMethods::wouldAsk()`); a payment what
  it did ask, off its own columns. What has no usable rate is refused in `SellingCurrencies`' words, under the field the
  site acts on ([Store API: buying](Store-API-Buying.md#prices-in-another-currency)).
- **Online payments** (`CustomerOnlinePayments`): a checkout answers the gateway's page as `link`, and
  `POST /payments/{id}/check` asks the gateway through `OnlinePayments::checkAsked()`, which every door's customer asks
  by. A payment held for support is a 422, and its order shows no `link`; its `note` is the customer's words, never the
  shop's to support.
  - **A coin sent straight on a blockchain**: `link.coin` is `CoinTransfers::present()` with the wallet's link and
    `Support\QrSvg`'s picture of the address alone. `POST /payments/{id}/transaction` keeps the hash its payer gives and
    asks with it (`CoinTransfers::name()`, the one rule of the bot, the website and the mini app): it is believed no more
    than a gateway's return, only looked up. Its 503 while the network is silent says in `kept`
    (`DomainRuleException::facts()`) whether the hash was kept. It counts among the customer's `CHECKS` a minute and the payment's own
    `CoinTransfers::TRIES`.
  - **Money in** (`OnlinePayments::awaitsMoney()`) is the payment's `money_in`; `money_short` beside it says that a
    transfer is final and less than the sum (`OnlinePayments::cameShort()`). `OrderPresenter::openLink()` then hides a
    coin's address and amount, which must not be sent to twice, but where the whole sum is still to be sent after a
    transfer of less (`OnlinePayments::sendsWhole()`), and a gateway's page, but where it takes the rest of a sum paid in
    part (`OnlinePayments::takesRest()`: a gateway that is a `Contracts\TakesRest`). It hides
    a page that opens once, and one of a coin sent straight on a blockchain, too, while the order waits for another of
    its payments (`OnlinePayments::awaitedBeside()`): one held for support, or one of the same method with money in that
    did not come short. A checkout that would show again what may not be shown
    is `PaymentConfirmingException`, a 422 on `status`.
  - **A gateway that cannot be asked** is a 503 in `CheckoutRefusedException`'s words, picked by what is known of the
    payment: `unreachable()` (its network's, one with money in, the rest of a sum, the whole sum still to be sent after a
    transfer of less), `moved()` and `hashUnasked()`. The status is the same for all; a client goes by the payment's own fields, and of a hash by `kept`.
- **Receipts** (`CustomerReceipts`) auto-approve as the bot's do only when the account behind them is a Telegram account
  (`Payment::selfApproving()`): one only an email or a number vouches for may be a minute old.

### Services and the rest

- **Services** (`CustomerSubscriptions`, `SubscriptionPresenter`): what each may do is judged for a whole page at once;
  reading a panel and new links are rate-limited per customer, and a panel failure is told as its summary. What a service
  hands over follows `Subscription::deliverable()`; the configs inside a link are read only by `GET …/configs`
  ([the configs inside the link](Internals-Services.md#the-configs-inside-the-link)), and a QR card by its index into the
  list last kept.
- **A service paid as it is used** adds `metered` and `meter`, whose state is `Meter::stateOf()`'s, the only reading of it.
- **The storefront and the catalogue** (`Storefront`, `StoreCatalog`) are exactly what the bot shows: its programs' switches,
  its phone gate, its «خرید اشتراک», priced for the reader in a few queries however many plans.
- **Programs**: a free test, a spin and the nightly draw run on the bot's services; the server draws, the page only shows. A
  free test and a spin first ask what the bot's gates ask (`CustomerGates`), through either door: they are free. Through the
  mini app, the bot's own door, an order, a gift code and a service claimed by its link ask them too. A program switched
  off is a 404.
- **Gifts, wallet transfers, notices, tickets, reviews, referrals** are thin layers over their modules. The recipient of money
  or of a service is shown by `Presenters\RecipientPresenter` alone: their Telegram name and handle, nothing else.

## The shop's admins on the website

Customers with the bot's admin role can work the shop from its website: `/admin/*` mounts the panels' `$operations`
again behind `StaffMiddleware`, whose checks run in a fixed order: an admin; the website lets admins in; a session that is
not the mini app's (the mini app is the customer side alone); a strong sign-in while asked; a sign-in within a working
day; the operation's grant; a recent sign-in for a granted operation or a payment approval. A leaked admin token therefore
works for hours, not months.

- **Each operation that needs a grant names it on its route** (`Auth\StaffGrant::ARGUMENT`) and in the API description
  (`x-staff`); `ApiDescriptionTest` holds the two together. A grant only some requests of an operation need is asked in the
  service by `Actor::holds()`.
- **Every change is logged** with the staff `Principal` on the line, a refused one too.
- **It is admin work**, so it runs outside the customers' web style: its amounts read in full Toman.
- **Nobody decides about themselves**: decisions carry an `Auth\Actor`, and the services refuse an admin deciding about
  their own account, another admin's or an agent's (`UserActions::mayTouch()`).
- **A «همکار» group sets agent prices**, so changing groups, and putting a customer into one, need the `catalog` grant, and
  from the website no admin's or agent's account goes into any group.

What a request sent again does is [Conventions](Conventions.md#only-once): the panels always send a key with what is not
safe to send twice, an older client may send none, and an order support makes by hand needs one. See
[Store API: admins](Store-API-Admins.md).

## Website settings

`Websites` makes a shop's row (switched off, with a random key) the first time a panel asks. Each settings card sends
only its fields: `update()` is a partial save on the field engine (`Form::checkSent()`), with the rules between fields
judged on the row as the save would leave it (`Core\Forms\Fields\Ruled`) and the captcha checked by its driver's form
(see [Drivers](Drivers.md#a-captcha-driver)). Secrets are never sent back, only whether one is kept.

## Mini app settings

`Store\Services\MiniApps` keeps a shop's mini app (`mini_apps`, one row per bot), made and saved as a website's row is.
Both panels' «مینی‌اپ تلگرام» (`Admin\Api\MiniAppController`) is part of `$configuration`: the website's admins never have
it. Switching it on needs `APP_URL` on https, since Telegram opens a mini app from no other address. `address()` is
`{APP_URL}/app/{key}/`; `url()` is that address while the app is on and secure — `Telegram\Contracts\MiniAppAddress`,
which is how the bot's buttons find it ([Internals: Telegram bot](Internals-Telegram-Bot.md#the-mini-app)).

**Every save sets the bot's menu button** as the app now stands (`applyMenuButton()`): the app's while it is on, secure and
keeps its button; otherwise Telegram's own, but only in place of a button that opens this app — under any `APP_URL` the
shop had, by its key —, so a button the shop set itself at @BotFather is left alone. Telegram refusing never undoes the
save: the answer's `menu_button_error` says why the button is not set.

The logo is a picture judged by its bytes (PNG, JPEG or WebP, 2 MB at most), kept no larger than 512 pixels a side and
written again without its metadata where the host has GD; the Store API answers it at `GET /app/logo`, through the mini
app's key alone.

### A preview

The panels' «پیش‌نمایش» (`Store\Services\MiniAppPreviews::open()`) opens the app as one of the shop's customers sees it: a
session of its own (`CustomerSessions::openPreview()`, 30 minutes and never longer), logged with who looked and as whom,
its token answered once ([the app's side](Internals-Mini-App.md#the-preview)).

- **It only reads.** `CustomerAuthMiddleware` refuses it any request but GET, HEAD or OPTIONS with `PREVIEW` before anything
  runs, but for a route marked `PREVIEW_READS`, which only works something out. A new POST that only reads needs that mark.
- **It opens through the mini app's key alone**, and works while the app is switched off (`MiniApps::previewable()`): the
  owner tries the app before customers see it.
- **Nothing of it is recorded or spent**: no visit, no device, no recent sign-in; it asks no panel (`ServiceConfigs::kept()`)
  and spends none of the customer's limits.

## The panels' controllers

`app/Modules/Admin/Api` holds both panels' controllers; the owner and an agent share most of them because their routes
are the same `$operations` and `$configuration`. The request's `Principal` (`Principal::of($request)->actor()`) is who
decides. The panel-only services:

- `DashboardStats` — figures against the period before (one query each), days in the shop's zone with UTC queries,
  revenue as money that came in, never wallet spending; and the attention counts.
- `Queues` — what waits on a human (`GET /queues`, the sidebar's badges).
- `CustomerProfile` — a customer's page, including their website account and merges.
- `ClientErrors` — a panel's own crash, logged as one redacted line with every stack line indented (no forged log
  lines) and rate-limited per principal and address.
- `SystemStatus` — the owner's system card.

## Tests

Feature tests live in `tests/Feature/Store` (the Store API) and `tests/Feature/Admin*`; every HTTP test is checked
against resources/api/openapi.yaml both ways (see [API contract](API-Contract.md)). Useful helpers: `website()`,
`webCustomer()`, `customerSession()` and `bearer()` for a signed-in customer, `loginAsStaff()` for the admin API,
`telegramLogin()`, `googleLogin()`, `turnstile()` and `mail()` for the outside services, the `WebsiteSignIns` trait for
nonces and redirect states; for the mini app `miniApp()`, `launchData()` (signed launch data) and `storeApi($door, $path)`
for either door. See [Testing](Testing.md).

| Guard | What it holds |
|---|---|
| `RouteGuardsTest`, `AnotherShopsRowsTest`, `CustomersWallTest` | Another shop's and another customer's rows, on every route |
| `MiniAppDoorTest` | Every Store API route under each door's key |
| `StoreCheckoutIdempotencyTest`, `StoreLostAnswerTest` | A key's request answered, never done twice |
| `AccountMergerReferencesTest` | A merge leaves no row behind |

## Where to start

- A new customer route: its controller in `Store\Api`, its service in `Store\Services`, the route in routes/api.php
  (inside the customer group, and the recent-sign-in group if it changes how the account is signed in to), and its
  operation in openapi.yaml. A route only one door has goes in that door's group, its operation marked `x-door`.
- A new way in: a proof method returning an account DTO through `ProviderSignIn::prove()`, a `WayIn` case (its column on
  `users`), and how a merge carries it (`AccountMerger::takeOn()`).
- A new admin-API operation: add it to `$operations` and mark it `x-staff` (with its grant when it needs one).

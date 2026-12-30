[فارسی](fa/Internals-Mini-App.md)

# Internals: mini app

The shops' Telegram mini app: the customer side of a shop inside Telegram — buying, paying, services, the wallet, the
shop's programs, support, the account. It is a third page of the panels' React project (`resources/panel`), built
apart, and it talks to PHP only through the Store API, under the mini app's own store key
([two doors](Store-API.md#two-doors)): the same services and rules as the bot and the website, nothing of its own on
the server. This page is the map of its code; the server's side — the door, the launch data's sign-in, the settings
the panels save — is [Internals: website API](Internals-Website-API.md), and the bot's buttons that open it are
[Internals: Telegram bot](Internals-Telegram-Bot.md#the-mini-app).

## The rules to keep

1. **The server decides.** Prices, gifts, what a wheel drew, what a service may do: the app draws what the API says.
2. **A request that moves money belongs to an attempt**, whose key outlives a lost answer, a reload and the app closed
   ([an attempt and its key](#an-attempt-and-its-key)).
3. **Every feature of Telegram's is asked of the client's version first**: the script throws on a method an older client
   lacks ([the bridge](#the-telegram-bridge)).
4. **Nothing is loaded from telegram.org**: the script is bundled, so a phone that cannot reach it still opens the app.
5. **What was read stays on screen** when reading it again fails.
6. **No raw HTML**: the shop's words in Telegram's HTML are built again as React elements.
7. **A preview asks nothing by itself** ([the preview](#the-preview)).

## The source tree

```
resources/panel/
  app/index.html     the mini app's page (entry: src/apps/app/main.tsx)
  app/open.html      the bridge that hands a VPN app its "add a subscription" address (plain HTML, no React)
  src/apps/app/
    config.ts        the store key, the Store API's base and the router's basename, read off the page's address
    main.tsx         Telegram's script (bundled), the page handed to Telegram, the app drawn
    app.tsx          the routes (APP_ROUTES), the sign-in gate, the shop's look
    app.css          the design tokens, from the user's Telegram theme
    lib/             the Store API client, the query client, the session, the recent sign-in, the checkout's hand-over,
                     an attempt at an order, and the words of gifts, usage, renewals, coins and prices
    telegram/        the typed bridge to Telegram.WebApp: buttons, haptics, theme, fingerprint
    ui/              the app's own kit: Screen, Section and Row, Button, MainAction, Sheet, fields, states, the tab bar,
                     the preview's mark
    parts/           what several screens share (the checkout's ways to pay, a discount code, the price, the gifts)
    screens/<area>/  a file per route, its default export the screen; its parts/ beside it
```

It shares the panels' libraries — `lib/api`, `lib/api-types`, `lib/format`, `lib/prices`, `lib/money`, `lib/statuses`,
`lib/jalali`, `lib/config-links`, `lib/import-address` — and the self-hosted Vazirmatn; it imports no panel component or
page, and the panels never import its code.

## The build

`vite build --mode app` — the second step of `pnpm build` — writes `public/app/`, with hashed files of its own in
`public/app/assets/`; it removes only `public/app` before it writes. The release zip ships it, and Git ignores it.

- **Each page has the build's Content-Security-Policy**: scripts and connections to its own origin alone. Telegram's script
  comes bundled from `@twa-dev/sdk`, imported first by `main.tsx`.
- **It writes `public/app/.htaccess`**: Telegram's web client shows a mini app in a frame, which `public/.htaccess` refuses
  every page, so the app's folder lets web.telegram.org and the shop's own site frame it (`MINI_APP_FRAME_ANCESTORS` in
  `vite.config.ts`) — its own for the panels' «پیش‌نمایش».
- **Two folders are called `app`.** Where the document root is the project folder (cPanel's `public_html`), `/app/…` first
  reaches the PHP code's folder: its `.htaccess` sends every request on to `public/app/` and refuses everything where
  rewriting is unavailable, so nothing of the code is served (`tests/Unit/Http/WebRootTest.php`).

**Where it is served**: `{APP_URL}/app/{store key}/…`. `config.ts` reads the key after `app/` (24 lower-case hex
characters), the Store API's base beside the folder, and the router's basename. An address with no key opens no shop.

### The VPN app bridge

Telegram's `openLink` opens web addresses alone, so «اتصال سریع» on a service opens `app/open.html` in Telegram's browser
with the VPN app's address after the `#`, which never reaches the server or its log. **Anyone can link to that page**, so it
trusts nothing it is given:

- **It opens only an address one of the shop's own guides makes**: it reads the shop's public «آموزش» under the key — or
  takes the four every shop starts with — and the address must be one of those templates filled in (`fits()`), as
  `lib/import-address`'s `fillImport()` fills it.
- **A scheme no VPN app has is refused whatever the shop says** (`REFUSED_SCHEMES`, `REFUSED_PREFIXES`): one that runs a
  script, reads files, starts an app, or is a proxy's config. The list has three copies — the page's, `lib/import-address`'s
  and the server's `Tutorials\Support\ImportUrl` —, held together by `lib/import-address.test` and `ImportUrlTest`.
- **Every web link the address holds must lead to the one host the page shows**, and the page opens nothing by itself, only
  from a tap: some apps add a subscription without asking ([Tutorials](Tutorials.md#quick-connect-addresses)).

## Starting up

`main.tsx` imports Telegram's script, which reads the launch data, then `startTelegram()`: the app tells Telegram it is
ready, takes the whole height, locks the swipe that would close it, and follows the theme. Then `App` draws, inside a
last-resort error boundary (`Crash`):

1. **The session** (`lib/session`) signs the customer in — below.
2. **The gate** (`Gate`): outside Telegram the app says to open it from the bot; a sign-in that failed says why.
3. **The shop's look**, once `GET /` answered: its accent colour, its time zone for every date, its title, and full screen
   on a phone.
4. **The router**: `APP_ROUTES`, each screen a lazy route.

## The Telegram bridge

`telegram/` is the one place that touches `window.Telegram.WebApp`.

- `webapp.ts` — `telegram()` (the object while the page was opened from Telegram, else `null`), `supports(version)` and
  `when(version, call)`, which also swallows a client's throw. `openLink()`, `shareToChat()`, `downloadFile()` and
  `confirmBox()` each fall back to the page's own on an older client. `openPayment(url, closed)` opens a gateway's
  page: a Telegram invoice (a payment in Stars) in Telegram's own payment sheet over the app (`openInvoice`, 6.1), any
  other address, and an invoice where there is no such sheet, as `openLink()` does. `closed` is called as the sheet
  goes, and the shop is asked then: what the sheet says came of it is the device's word.
- `buttons.ts` — `useBackButton(onBack)`: Telegram's back button held by a stack, the latest holder's handler called, so a
  `Sheet` over a `Screen` closes before the screen goes back; `useMainButton()`, put away while a sheet is open.
- `haptics.ts`, `theme.ts`, and `biometric.ts` (Telegram's `BiometricManager`: null where the device has none).
- `active.ts` — `useAppActive()`: whether the customer has the app in front, so a screen that reads something again every
  few seconds does so only then.

## Sessions and the recent sign-in

`lib/session.tsx` signs the customer in by the launch data (`POST /auth/mini-app`,
[the mini app](Store-API-Sign-In.md#the-mini-app)). The token is kept in this device's storage under the shop's key and the
Telegram account's id; the next launch checks it with `GET /me` — that it still opens a session, and of this Telegram
account — and goes on with it, so a launch does not open a session each time. One ended is let go and the launch data signs
in afresh. A sign-in that failed where trying again may help is made again as the connection is back, as a read is. One made
beneath a screen, its session ended, never takes the screen away when it fails — a draft or a picture may be on it —: the
next request refused says why, and asks for the sign-in again. There is
no sign-out: Telegram signs the customer in each time.

`lib/recent.ts` — **`withRecentSignIn(reason, run)` wraps any request that may answer the recent-sign-in `403`**: refused
for it, the customer proves it is them without leaving the app — the fingerprint first while the session keeps one, else
the launch data while it is under 15 minutes old — and the request runs once more. Past both, `RecentSignInNeeded` tells
them to open the app again or switch the fingerprint on ([a recent sign-in](Store-API-Account.md#a-recent-sign-in)).

The rest of `lib/`:

- `store.ts` — `store`, the Store API client typed by the description, the bearer token on every request; `pictureUrl()` for
  a picture only the customer may read; `problemOf()`, the customer's words for a failure.
- `query.ts` — a read is fresh for 20 seconds and read again as the app comes back into view (Telegram minimises it often).
  Offline, a read fails at once, so its screen can say so, and is made again as the connection is back; a write fails at
  once too, and is never sent again by itself. A read whose every answer costs the customer a try (a discount code
  checked) is made again on reconnect only if it got no answer (`onlyUnanswered`). `meta.quiet` as in the panels.
- `checkout.ts` — what an ordering request answered (the card, the gateway's page) is kept in the tab's storage and handed
  to `/pay/:orderId`, so going back or a reload shows it again.
- `hold.ts` — a button held after a `429` until its `Retry-After` passed. `back.ts` — where a back button leads.
- `coin.ts` — what a payment straight on a blockchain says and which payment an order waits on; `terms.ts` — the
  sentence a payment in Stars has beside its button, the same words as PHP's `StarsGateway::TERMS`.

## An attempt and its key

A request that moves money — a purchase, a built service, a renewal, an extra, a top-up, a wallet transfer — may be made and
its answer lost: the wallet emptied, the phone's connection gone. Pressed again, it must find what the first press made,
whatever the screen reads by then. So the key belongs to the **attempt**, not to the body sent:

- **Which requests are one attempt** — `attemptMark()` (`lib/attempt.ts`): the request without what the screen only showed
  (every `expected_*`) and without how it would be had (`HOW`: the way to pay, a code, the gifts picked, the name…). What
  is left, with the screen's address, is what the customer is after: this plan, this service's renewal, this amount. The
  first press may have used up the very code, gift or balance the screen offered, so none of them makes another attempt.
- **When an attempt ends** — an answer that made something, or a `409` or `422` of the shop's own (`judged()`). No answer, a
  `5xx`, a `429`, a sign-in asked again or a proxy's page says nothing of what became of it: its key is kept.
- **Where it is kept** — `useAttempt()`: this device's storage, for the shop and the Telegram account, 24 hours, so the app
  closed and opened again goes on with the same key.
- **The ordering request** — `useOrdering()` sends it. One left without an answer goes again exactly as it was until the
  customer changes something. Where the key's order turns out to be still unpaid and made otherwise, `askedAnew()` has it
  sent once more under a new key ([the shop's side](Store-API-Buying.md#the-idempotency-key)). An order paid by an earlier
  press is told once («این سفارش فقط یک بار ثبت و حساب شده است.»); a price or gifts that moved are said, read again and
  confirmed by the customer.

A change to any of this is a change to `lib/attempt.test.ts`: **a field added to an ordering request is either what the
customer is after, or belongs in `HOW` or under an `expected_` name**.

## Theming and the kit

`app.css` makes the tokens of the user's Telegram theme — the `--tg-theme-*` properties Telegram's script keeps on the
page — with a light and a dark fallback; the shop's colour, when it set one, is the accent (`--app-brand`); `--app-top` and
`--app-bottom` keep a full-screen app clear of Telegram's controls and the phone's edges. Pages are grouped sections on the
secondary background, as Telegram's own settings are.

`ui/` is the kit every screen is built from: `Screen`, `Section`, `Row` and `Fact`, `Button`, `MainAction` (one a screen,
never in a sheet), `Sheet`, the fields, the visuals, the states (`FirstRead`, `NotRefreshed`, `Empty`, `LoadingBlocks`,
`Notice`, `Refusal`), the tab bar and the toaster. What is typed is 16px on a touch screen: an iPhone zooms the page in on a
field of smaller text. A `Button` whose tap starts a write takes no other until it settles (`lib/use-press-hold`). One that
is busy or `disabled` is held by `aria-disabled`, as in the panels, so the keyboard's focus stays on it.

## The screens

`APP_ROUTES` lists them: the five tabs — home, buying, services, the wallet and the account — show the tab bar; every
other screen is pushed over them with Telegram's back button. The areas are the folders of `screens/`.

What every screen keeps to:

- **What was read stays on screen.** react-query calls a read failed when reading it *again* fails too, with its data still
  there. So the error view (`FirstRead`) stands only in place of a read that has nothing yet, and where a stale answer
  matters (a price to pay) `NotRefreshed` says so in a line over it.
- **A write done moves only the screen that made it**: the way on is `mutate()`'s own callback, which react-query leaves out
  once the screen is gone; what it changed in the cache is the mutation's, told either way.
- **A draw whose answer was lost is not made again blindly**: the wheel is read again, and its `next_spin_at` says whether
  the spin was made.
- **A picture picked is never left out**: until a large photo is drawn smaller, the form says it is being made ready and
  sends nothing.
- **Prices are in the shop's display** (`price_display`; `lib/session`'s `useShownPriceStyle()`), full Toman until the shop
  answered; a sum paid to the digit never is ([how a price is shown](Internals-Commerce.md#how-a-price-is-shown)). An
  amount field waits until the display is known and is cleared if it changes: what is typed is never read in a unit it was
  not typed in. What goes to the API is whole Toman, reckoned in decimal strings.
- **A way to pay in another currency** says what it asks (`lib/prices.ts`'s `methodAsks()`): the exact price on screen in its
  currency, else the Toman converted, else the currency's name alone while the figure is not known
  ([Store API: buying](Store-API-Buying.md#prices-in-another-currency)).
- **An area's words have one home**, with its tests: `lib/usage.ts` for a plan or service paid as it is used, `lib/gifts.ts`
  for the gifts that come with a plan, `lib/renewal.ts` for what a renewal replaces.
- **What a service hands over** follows its `delivery` and what the API sends; what is due but was never read is said as not
  available now, never as none.
- **No raw HTML**: the tutorial's text is parsed into an inert document and only Telegram's own tags are built again as React
  elements (`screens/support/parts/telegram-html`).
- **A phone number** is shared with Telegram's `requestContact`, which sends the customer's card to the bot
  ([the bot's side](Internals-Telegram-Bot.md#the-mini-app)); the account is read again until it shows.
- **An invoice kept as a picture** is drawn on a canvas and shown as a PNG to hold and save: Telegram's own download takes an
  https address only.

Three screens with a trap of their own:

- **The payment** (`/pay/:orderId`) shows the payment its order waits on, which is not always its newest (`awaitedOn()`
  in `lib/coin.ts`): on an open order one held for support, else one with money in, else the newest; on a cancelled
  one, a payment held or with money in, read on until it settles or its money is in the wallet. With `money_in` nothing
  is offered to be paid again: a gateway's page stays a tap away while the answer still gives its `link`, which it does
  where the rest of a sum may be paid there, without its card or the whole sum. The words are `moneyInWords()`'s: a
  transfer on a blockchain not final yet, or — `money_short` — final and less than the sum, a warning with support's
  button, over what to send again while the answer gives the `link` (the whole sum, never the rest). A check
  that failed changes none of it and says so (`checkFailed()`); a screen that saw it short words the next transfer as a
  new one (`seenShort`). In Telegram Stars they speak of Telegram, not a gateway (`payPlace()`). Before a gateway's page
  the customer is told to let it bring them back, should it do so (`comeBack()`): the API does not tell which gateways
  do. A payment straight on a blockchain (`link.coin`) shows what to send in the page's place (`parts/coin.tsx`), and
  takes the transfer's hash while `takes_transaction`, after its time and its order's too: `lateHashOf()` is the payment
  of a cancelled order that still does, for its pay screen (`Closed`) and its invoice. Coming back to the app asks what
  came of it, for a coin quietly — its customer goes to the wallet and back for each value to copy —, and what an ask
  came to is said while the payment stands where it stood then (`stillSaid()`).
  - **What was said of a hash** (`Said.hash`) is where that hash is: `on` the payment, `kept` on it while the network is
    silent, `unsure`, or `dropped`, surely not on it. A refusal is told by the failure's own facts, never by its words
    (`hashFailed()`): `kept`, the answer's, is news, and the form closes; `unsent` (`lib/api.ts`: the browser was offline
    as the request was made) means that nothing left the device.
  - **The last said of a hash that is on the payment, or may be**, is `given`: it outlives whatever is said over it — a
    check that found nothing (`afterCheck()`), one that failed — and the payment's closing with nothing in (`carried()`).
    «انصراف» forgets a try that kept nothing, and brings back what was `given` before it (`givenUp()`). Paying again is
    not offered to one who gave a hash, nor while the hash's form is open (`mayPayAgain()`).
- **The configs inside a link** (`LinkConfigs`) are read by a tap alone, and their query departs from `query.ts`'s rule: each
  read asks the panel and counts in the customer's 10 a minute, so it is never retried, never read again as the app comes
  back, and forgotten with the page. The list closes on every «تغییر لینک» settled, a failed one too (it may have been
  made), and when a card finds its config gone: a config that may be dead is never offered to copy.
- **A renewal that replaces others** says so in a warning, and the pay tap asks it again first (`replacesQuestion()`):
  Telegram's own pay button is on screen whether or not the warning was scrolled to. The request carries the preview's
  fingerprint (`expected_replaces`). On this screen a `409` that names no field is shown as a warning, not an error
  (`conflictWarns`): it may be a renewal paid and not made — another renewal of the service came first —, its money in
  the wallet, as the shop's message says.

## The preview

The panels' «پیش‌نمایش» opens the real app in a frame that answers as Telegram does
([Internals: panels](Internals-Panels.md#website-and-panel-settings)): no launch data, and in the address's fragment
`tgWebAppPreview`, the token of a read-only session for one of the shop's customers
([the server's side](Internals-Website-API.md#a-preview)). `previewToken()` reads it, only while there is no launch data;
`inPreview()` is whether there is one. A preview counts as inside Telegram, since its frame plays Telegram's part.

- **Signing in**: the token is the session, never kept in the device's storage, never traded for another. Its `401` is the
  preview's end, and only the panel opens another.
- **Nothing by itself**: the server refuses a preview every write, and the app asks none — no notice marked read, no service
  read again on opening, no gateway asked, no recent sign-in. **A screen that writes as it opens must ask `inPreview()`
  first.**
- **The mark** (`ui/preview-mark`) is a small «پیش‌نمایش» pill under Telegram's header; it takes no tap.

## Tests

No test renders the app: a screen is checked by looking at it, in the panel's «پیش‌نمایش». Its logic in `lib/` is tested in
the panels' Vitest suite, each file beside its own `*.test.ts`; its prices are held to PHP by `tests/Fixtures/prices.json`
([Testing](Testing.md#the-panels)).

## Where to start

- A new screen: a file under `screens/<area>/` whose default export is the screen, its lazy route in `APP_ROUTES`, built
  from `ui/`, and looked at in the panel's «پیش‌نمایش».
- A new Store API call: its operation in `resources/api/openapi.yaml`, `pnpm api:types`, then `store.get<T>()` or a
  typed write; a write that may ask a recent sign-in goes through `withRecentSignIn()`, and one that moves money through
  `useAttempt()`.

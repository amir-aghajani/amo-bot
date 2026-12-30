[فارسی](fa/Internals-Panels.md)

# Internals: panels

The owner's panel (`/admin/`) and an agent's panel (`/agent/`) are one React project in `resources/panel`: Vite,
TypeScript, Tailwind 4, shadcn/ui on Radix, react-query and react-router. They are built to static files and talk to
PHP only through the JSON API. This page is the map of the shared foundation — the build, the data layer, forms,
failures, the shell and the component kit — then of the screens built on it ([The screens](#the-screens)). What the
panels look like to an owner is in [The panels](Panels.md); the API they call is described in
[API contract](API-Contract.md). The same project builds a third page apart — the shops' Telegram mini app; its own map
is [Internals: mini app](Internals-Mini-App.md).

## The rules to keep

1. **The server decides.** A rule mirrored here only answers sooner; it is changed with its PHP twin, and one fixture or
   test holds the two ([mirrors](#what-mirrors-the-server)).
2. **Never hand-type a request or an answer**: `lib/api-types.ts` is generated from the API's description.
3. **Every write is a mutation**, which names what it refetches and whether it says its own failure
   ([reads and writes](#reads-writes-and-live-updates)).
4. **What is typed is never replaced, and never saved over someone else's change unsaid** ([forms](#forms)).
5. **What was read stays on screen**: a later read that fails is said over it, never in its place.
6. **Shared code never checks a role**: where the panels differ, the app passes the difference in.
7. **Build a screen from the kit**, never beside it ([the kit](#the-component-kit)).

## The source tree

```
resources/panel/
  admin/index.html, agent/index.html   each panel's page (entry: src/apps/<panel>/main.tsx)
  app/index.html, app/open.html        the mini app's page and its bridge to a VPN app (built apart)
  src/
    root.tsx        mount(routes): providers, router, error net — what both panels stand on
    apps/admin/     the owner's routes (app.tsx), menu (nav.ts), shell config, sign-in, owner-only pages
    apps/agent/     an agent's routes, menu, sign-in and account page
    apps/app/       the mini app: its own routes, screens, kit and Telegram bridge (Internals-Mini-App)
    pages/          the shop's pages both panels have, each its own chunk (pages/lazy.ts)
    components/     the generic kit at the top level; domain folders (plans/, orders/…) beside it
    components/shell/  sidebar, rail, drawer, topbar, the nav tree
    components/ui/  shadcn primitives, restyled
    lib/            the data layer, failures, formatting, session, small hooks
    test/           the lib tests' fake server, the API-contract checker, the hooks' providers, a row fixture
    index.css       design tokens and the few global rules
```

Open first: `root.tsx`, `apps/admin/app.tsx`, `lib/api.ts`, `lib/query-client.ts`, `lib/use-form.ts`,
`components/list-view.tsx` and `components/shell/nav.ts`.

## Two panels, one build

The two panels are two apps rather than one app hiding things by role — a deliberate choice: each app owns its route
table (`ADMIN_ROUTES`, `AGENT_ROUTES`), its menu (`nav.ts`) and its shell config (`PanelShell`). Where a shared page
differs, the app passes the difference in as props (`SubscriptionsPage({servers, serverPage})`); what depends on the shop
shown asks `useMainShop()`. The server is what keeps the panels apart: an agent's page cannot call the owner's API.

One `vite build` has both pages as inputs and writes `public/admin/index.html`, `public/agent/index.html` and the hashed
files they share in `public/assets/`. The chunks are split by how often they change — `react` and `vendor`, `app` (the
shared first-load code), `common` and one per page — and an agent's page never references the owner's own code. The build
also writes each page's Content-Security-Policy, a brotli copy beside every script and stylesheet, and
`assets/.htaccess`, which serves those copies with the right `Content-Type` (LiteSpeed would otherwise send `.js.br` as
`application/octet-stream`). Built paths are relative and each page's inline script sets `<base>` to its own folder, so
one build works from any sub-folder. The mini app is built apart (`vite build --mode app`), so a customer's phone loads
none of the panels' code.

**The shop the tab shows** is in the owner's address (`/admin/…` the main shop, `/admin/s/7/…` agent bot 7's) and goes
with every request (`X-Shop`, or the `shop` query parameter for an `<img>`: `mediaUrl()`). Opening another shop
(`useOpenShop()`) is a full page load, so nothing of the last shop survives in memory. An agent's tab names the shop its
session was opened in: once another agent's link replaced the session the tabs share, the server refuses what this tab
asks (403 on `shop`).

**A tab opened before an upgrade** asks for chunks that no longer exist: `lib/stale-build` reloads it once for the new
build; a second failure soon after is shown as incomplete files on the host, never a reload loop. It never reloads
offline, nor for a page `lib/prefetch` loaded ahead of need.

## Talking to the server

`lib/api` is the only way to PHP. `pnpm api:types` generates `lib/api-types.ts` from `resources/api/openapi.yaml`,
including one union of every write per API (`PanelWrite`), so `api.post('/plans', values)` picks the body type and the
answer type from the path: a field the server does not read is a compile error. Reads name their answer
(`api.get<PlansResponse>(…)`). A body holding a `Blob` goes as multipart. Every failure becomes an `ApiError` (status 0
when no answer came). A 401 ends the session unless the request was a sign-in, and so does a 403 on `shop`. Requests time
out after 90 seconds.

PHP serves one session's requests one at a time, so the shell's own reads (the menu's queue counts, the owner's shops)
wait until the page has asked first (`useShellReads()`).

## Reads, writes and live updates

A read is fresh for 10 seconds and kept 30 minutes once unused, so a page opened again draws at once; only reads that
got no answer at all are retried; nothing refetches on window focus. **Every write is a mutation of the cache**, and the
two things it may need are named once, on it: `meta.quiet` (the screen shows the failure itself, otherwise it is a toast)
and `meta.invalidates` (other screens' reads it changes). No screen calls `invalidateQueries` after a success by hand.
What a form's save answered goes into its screen's read with `putSaved()`: a read under way was asked before the save and
would land over it, taking the form back to the copy from before.

Query keys live in `lib/query-keys`, flat: no key is a prefix of another, except a one-row key under its `every…` family
key. Reads two screens share are defined once in `lib/queries`.

**Live updates** (`lib/use-live-updates`): every 4 seconds while the tab is visible the panel asks `/changes` which areas
of the shop moved — by anyone, the bot, a scheduled task, another tab — and invalidates the reads `AREA_QUERIES` maps each
area to. **A new table a screen shows needs its area here** ([the change feed](Architecture.md#the-change-feed)).

**Offline**, reads and the live poll wait for the connection, but **every write fails at once**
(`mutations: { networkMode: 'always' }`, and `runMutation()` for a form's save), rather than wait and go out minutes later,
once the admin has left the screen that asked for it. `ConnectionBanner` says so.

**A write that is not safe to send twice** — a wallet's credit or debit, an order, a grant, a ticket's answer, a message, a
new offer or sale — takes a `useRequestKey()`: one key for each change until it went through (`done()`), so a retry after
no answer is answered by what the first one did ([Conventions](Conventions.md#only-once)). What tells one change from
another is what was typed or picked, never what the form only showed: `requestParts()` leaves out every `expected_…`, by the
rule the mini app's attempts share (`lib/shown-field`). The keys go with the form, so its `FormActions` is `keyed`: with no
answer, it says that sending again there is safe and starting over is not.

**A long action with no key** whose answer is lost (`unanswered()`) reads its screen again and says what is not known, never
"try again" where a second one would do harm: a restore, an update's step, a service's move.

The hooks a screen is built from:

| Hook | For |
|---|---|
| `useForm` | Any form talking to the API: values, field errors from a 422, `submit()`, `dirty` |
| `useRowForm` | The form that creates or edits one row of a list, or a server |
| `useSettingsGroup`, `useOpenedSettings` | A settings card; the settings' rule over any form (the keyboard editor, the rates' forms) |
| `useRows` | An admin-ordered list: optimistic patch, reorder and delete, one request at a time per list |
| `usePagedList` | A server-paged list: search, status tab, filters, sort and page, kept in the list's address |
| `useSelection` | Rows ticked across a paged list |
| `useOpenRow`, `useNextRow` | A list's detail dialog that follows its row, and «بعدی» through a queue |
| `useReadFailure` | A failed read's «تلاش دوباره», the failure and the focus kept while it retries |
| `usePressHold` | A confirm button held from its press until the writes it started settle |
| `useRequestKey` | The `Idempotency-Key` of a write |
| `useProbe` | A "test the connection" button beside a form |

**A paged list's address holds only what the API takes**: a filter that names a row by its id is no filter when its value
is no whole number, one with a closed set of values ignores any other, and a page past the list's end becomes its last.

## Forms

- **`dirty` means "the server would read something else"**: the values are compared as the request reads them (`reads`; by
  default every text trimmed, every kind of empty equal, a number equal to the text that writes it in any digits). A form
  whose request reads its values differently passes its own `reads`, or it asks false "discard changes?" questions.
- **A refusal goes once what it names is corrected**: a field's with any change of it, one under a nested name
  (`symbols.sarfe`, `fixed_prices.USD`) once that value changed, its neighbours' staying.
- **What is typed is never replaced.** A form that follows the server's copy (`follow`) starts again from a new copy only
  while nothing is typed. Under a dirty draft the new copy is held, and `ChangedElsewhere` (`components/form-footer`) says
  so.
- **A row's form** (`useRowForm`) sends `opened`, the row's `updated_at` as it was opened: refused because someone else
  saved the row since, it reads the list again and offers the new copy («دیدن نسخه تازه»), or the draft saved over it. A
  new copy that differs in nothing the form holds leaves nothing to choose: its time is taken, and the next save goes.
- **A settings form** (`useOpenedSettings`) sends `opened`, its own request as it would have gone untouched; a change
  someone made under the draft gets three choices in `SettingsFields` — their values shown in the form's own fields and
  back, theirs kept, the draft saved over them —, and the save is held while theirs are on screen. The
  save over them names their copy as `opened`, so a third person's change since is told too. A form whose values are
  not its request names it (`request`). Both rules are the server's:
  [Conventions](Conventions.md#only-once), which also says how to give one to a new form.
- **A draft is never lost silently** (`lib/use-unsaved-guard`): `FormActions` and `SaveFooter` register while dirty, and
  then closing the tab, leaving the page, closing the modal, signing out and opening another shop ask first. A draft with
  neither footer registers itself (`useUnsavedGuard`); work that closing the tab would cut short asks there alone
  (`useUnloadGuard`). A question on screen closes by itself once nothing would be lost any more.

### What mirrors the server

What is typed is read as the server reads it ([Conventions](Conventions.md#reading-input)), so a field is refused before
it is sent. A rule changed on one side is changed on the other in the same change:

| Here | There | Held together by |
|---|---|---|
| `lib/format` (numbers, amounts, sizes) | `Support\Input`, `Telegram\Messages` | `tests/Fixtures/number-lists.json`, a test of each case |
| `lib/money` (amounts as decimal text, BigInt) | `Support\Money` | `tests/Fixtures/amounts.json` |
| `lib/prices`, `lib/price-display` | `Support\Prices\PriceStyle` | `tests/Fixtures/prices.json` |
| `lib/currencies` | `Rates\Support\Converter` | `lib/currencies.test.ts` |
| `lib/limits` (bounds a form words) | The PHP class of the same name | Its test, against the PHP source |
| `lib/statuses` | The enums' `label()` | `tests/Fixtures/labels.json`, and a type error until a new state is worded |
| `lib/bot-texts` (a wording's problems, the emoji map) | `TelegramHtml`, `EmojiMap` | `tests/Fixtures/bot-texts.json` |
| `lib/config-links` (`configFile()`: a config that is a file, its name and its text) | `Providers\Support\ConfigFile` | `lib/config-links.test.ts`, which reads the names of `ConfigFileTest` |
| `lib/quota` (why a server without a traffic limit is refused one) | The `NO_QUOTA…` texts of `ServerSelector`, `CustomServices`, `SubscriptionActions` and `TestServers` | `lib/quota.test.ts`, against the PHP source |
| `lib/online-payments` (what is said of an online payment by where its money is) | The bot's payment card (`Telegram\Admin\Sections\Sales\PaymentScreen`), `MoneyPlace`, `ShopReports::HELD_FIRST` | `lib/online-payments.test.ts`, against the PHP source |
| `lib/settings-search` | The bot's copy, `Panel\Search\PanelSettings` | `pnpm settings:index`, `SettingsParityTest` |

`lib/discount-window`, `lib/purchase-gifts`, `lib/packages`, `lib/subscriptions` and `lib/custom-panel` hold their area's
logic without its screens, each with its tests.

## Failures

Every failure is read one way and drawn one way. `lib/failure` turns any error into a `Failure`: one of fifteen kinds
(offline, unreachable, timeout, not-found, invalid, rate-limited, server, stale-build, crash…), the words — the
server's message where the refusal is meant for the admin, else the kind's own Persian description — and whether
retrying may help. `ErrorState` draws it in four variants: `screen` (outside the shell), `page`, `card` (in place of a
failed read, the default) and `inline` (a form's line, `FormError`: its words alone). A 429's wait counts down: pass the
form's `failure` beside its `formError`, and to `ConfirmModal` the `failure` alone.

`ErrorBoundary` wraps the app and, in `AppShell`, each page, so a page that throws leaves the sidebar working. Outside the
shell the router's error screen is `RouteError`. The panel's own bugs are reported to the shop's log
(`lib/error-reporting`, `POST /client-errors`), throttled, the address stripped of query values.

A read that failed keeps its failure on screen while «تلاش دوباره» asks again (`useReadFailure`, which `ListView` and every
screen's own reads use): otherwise it would go back to "loading", taking the button and the focus on it away.

## Sessions

`lib/auth` holds the session both panels share (`GET /auth/me`). Signing in goes through `enter()`, which waits for a
`/auth/me` still out (its answer would end the new session) and drops everything cached under the last one; `RequireAuth`
guards the shell and sends a visitor to `/login` with where they were. An unreachable server is a failure screen with a
retry, never "signed out".

## The shell

`AppShell` is the two-column layout: the sidebar and the page, which owns the scroll, under a topbar stuck to the top.
Below 48rem the sidebar becomes a drawer; between 48 and 64rem it starts as an icon rail. The shell is hand-written, not
shadcn's sidebar.

The navigation is data (`components/shell/nav.ts`). **A page made of sections gets a column of its own** instead of tabs:
on its pages the sidebar lists the page's sections (`areaFor()`), each with its own address; `SectionedPage` keeps every
section mounted and hidden but the current one, so searches and drafts survive switching — a section that reads while
hidden passes `subscribed: false`. One tree feeds the sidebar, the topbar's title and the document's title. A menu entry
may carry a queue's count (`QueueBadge`, from `GET /queues`).

Dialogs are native `<dialog>` elements (`Modal`, the drawer), so the browser gives the focus trap, Escape and the top
layer. While one is open the body is inert, so Radix's selects, menus and tooltips — and the toasts — portal into the
topmost dialog (`components/portal-container`).

- **On opening** the focus goes to a `[data-autofocus]` control, else the first field — on a phone, where that brings up the
  keyboard over half the sheet, to the dialog itself, unless typing is its whole point (`Modal`'s `typing`).
- **On closing** it goes back to what had it, or to the page's main column when that is gone.
- **On a phone** a `Modal` is a sheet rising from the bottom edge. A row that must stay in reach sticks to its foot
  (`SHEET_FOOT`): `FormActions` always, and `OperationsSection` given `foot`. The press of every small control is 44px
  there (`touch-target` in `index.css`).

## The component kit

| Need | Components |
|---|---|
| A page | `Page` (`wide` lists, `default` cards, `narrow` one form), `PageHeader`, `PageSection`, `SectionedPage` |
| A list | `ListView` (one state at a time), `SortableHead`, `Pagination`, `RowMenu`, `RowTitleButton`/`RowTitleLink`, `PhoneFacts` (under a row's title on a phone), `ActionsHead`, `Dash` |
| Filters | `SearchBox`, `FilterSelect`, `DateFilter` + `DateRangePicker` (Jalali), `CustomerFilter`, `ListTotal` |
| An admin-ordered list | `OrderHead`/`OrderCell`, `EditMenu`, `RemoveConfirm` (components/sortable-list), `useEditor` + `EditorModal` |
| Dialogs | `Modal`, `ConfirmModal`, `DetailModal` + `DetailFooter`, `PickerModal` (pick a driver, then its form) |
| A row's operations | `useOperations` + `OperationsSection` (components/operations) |
| Forms | `Field`, `FieldGroup`, `FormPart`, `CheckList`, `useRadioGroup` (one choice drawn as cards), `FilePick`, `FileInput`, `TimePicker`, `FormActions`, `SaveFooter`, `SectionCard`, `Disclosure`, `SwitchRow`, `SecretField`, `NoteInput`, `DriverFields`/`DriverPicker` |
| Feedback | `ReadFailure` (a read that failed), `ErrorState` (any other failure), `Callout`, `EmptyState`, `PageStrip`, `StatCard`/`StatGrid`, `StatusBadge`/`StatusDot`/`CountBadge`, `InfoTip`/`InfoBadge`, `ProgressBar`, `Rating` |
| People and links | `UserIdentity`, `CustomerFacts`, `TelegramChatLink`, `TextLink`, `BackLink`, `Reviewer`, `ApiPicture` |
| Switching | `PageTabs` — the one tab/choice control (deliberately no segmented control) |

The rules the kit enforces, and a screen must not undo:

- **Held, not disabled.** A control that cannot act right now but may have the focus is `aria-disabled`, so a press keeps
  the keyboard's focus instead of dropping it on the document. `Button` swallows the press when held.
- **What was read stays on screen** (`useReadFailure`, `ReadFailure`): ask whether there is data before asking whether there
  is an error. The exceptions are deliberate, where an old copy may not be acted on: a refund's quote, a customer's rule
  before they are added to a payment method's list.
- **A press that writes sends once.** `ConfirmModal` and `ConfirmActions` hold their confirm button from its press until the
  writes it started settle: react-query says a mutation runs only a tick later, so without it a double click sends twice.
- **A field waits while its program is off** (`useHeldWhile()`), except one changed since the last save: the save carries
  every field, and one the server refuses must be there to fix.
- **A table fits a phone.** Below `md` it keeps its title, its amount and its controls; every other column is
  `hidden md:table-cell`, and what a phone still needs of them goes in `PhoneFacts`. A tablet has little more room, so the
  columns a list can do without come back at `xl`.
- **The focus never falls to the document**: a refused form focuses its first invalid field, opening a closed `Disclosure`
  for it; operations move it to the next control that can act. A notice with buttons that goes by itself takes the `ref` of
  `useFocusReturn()` (`lib/focus`): the focus in it returns to what had it before, else to the form's first field or the
  page. `ErrorState`'s card and `ChangedElsewhere` have it.
- **Drivers are drawn from their description** (`components/driver-form`): a new driver needs nothing in the panels
  ([Drivers](Drivers.md)). A kept secret whose bound field changed is drawn as one to type again.
- `components/ui` holds shadcn primitives restyled to the design; reinstall one with `pnpm dlx shadcn@latest add -o`, then
  re-apply the `PortalContainerContext` container prop on portalled ones and run `pnpm format`.

## Design tokens and right to left

The look follows the design language of Anthropic's Claude Console (code comments say "as the Console's" where a
component copies one of its patterns). `index.css` defines every colour once per theme on `:root` and `.dark`, mapped
to Tailwind names in `@theme inline`: four near-neutral surfaces, hairlines and fills as alpha, three text inks (each at
least 4.5:1), one inverted primary, blue only for links, focus and what is selected, and green, amber and red status
families. The type scale has its own names (`text-caption` … `text-display`); `lib/utils`' `cn()` teaches tailwind-merge
that they are sizes. Dark is the default theme and there is no "system" theme; each index.html applies the saved theme
before the first paint.

The panels are Persian and right to left: logical classes (`ps-`, `ms-`, `start-`), Radix in RTL, icons flipped with
`rtl:`/`ltr:`. One typeface, Vazirmatn, self-hosted, for everything.

- **Latin in markup** is `<bdi dir="ltr">`; **in a plain string** (a toast, a title) it is wrapped in Unicode isolates by
  `lib/direction` (`isolate()`, `handleLabel()`, `idLabel()`), so «@amir» does not become «amir@». The server's own words
  carry a row's number bare, so `isolateIds()` isolates every «#12» in them. A browser's tab draws an isolate as a box:
  `lib/document-title` uses direction marks instead.
- **Numbers and dates** go through `lib/format`: Persian digits, Jalali dates in the shop's time zone, whatever the
  browser's. Identifiers keep Latin digits, and so do a hint's bounds
  ([Conventions](Conventions.md#money-time-and-numbers)).

## Frontend conventions

- Follow a prop by adjusting state during render (`if (prev !== prop) { setPrev(prop); … }`), never `setState` in an
  effect — oxlint enforces it. A lint-disable comment says why beside it; the tree has one (the preview's frame).
- A `Button` is `type="button"` unless it says `type="submit"`.
- Browser storage is for conveniences only, through `lib/storage` (it may refuse).
- `pnpm check` must be green: the API types and the settings search's index current (`pnpm settings:index`), `tsc`,
  oxlint, knip (nothing unused), Prettier, the `lib` tests.

## Tests

Tests cover the logic in `src/lib` — its functions and hooks —, each beside what it tests as `*.test.ts[x]` (Vitest,
happy-dom, shuffled, in UTC). No component or page rendering test is kept: a screen is checked by looking at it.
`src/test/setup` gives every test a fresh fake server in place of `fetch` (`src/test/server`): a test answers routes
with `server().on(method, path, answer)`, holds requests with `hold()`, and reads what was sent. A request no route
answers fails the test, and so does one the API description does not take (`src/test/contract`). `src/test/render` has
the query client and router a hook stands on, and `until()`; `src/test/rows` builds a whole API row. Time is faked, never
waited for. See [Testing](Testing.md#the-panels).

## The screens

The shop's pages that both panels have live in `src/pages`; a page only one panel has lives in `apps/<panel>/pages`, and
the parts of a page in a domain folder of `src/components`. Every screen is one of a few shapes:

- **A server-paged list** — `usePagedList` + `ListView`, status tabs (the tab that waits on a human first), a `SearchBox`
  and filter pills. Its view lives in the address, so other screens link to a filtered list (`searchLink()`,
  `customerList()`).
- **An admin-ordered list** — `useRows` + `ListView`, ▲▼, an inline `Switch`, `useEditor` + `EditorModal` and
  `RemoveConfirm`; `kept` names the rows the server would refuse to delete.
- **A row's dialog** — `useOpenRow` follows the row while it is open; `DetailModal` + `useOperations` draw the operations
  the row's `actions` allow. **What cannot be done is the server's to say**: a screen never works it out from the state.
  Each dialog names the reads its operations change elsewhere (`CHANGES`), and a refusal because the row moved on reads it
  again (`onStale`).
- **A settings card** — `SectionCard` on a settings-group hook: `useBotSettingsGroup` (one group per PUT), `useConfigGroup`
  (config.php), `useWebsiteGroup` and `useMiniAppGroup` (a PATCH of the card's own fields).

What is particular to an area is below; the rest is in the components' own comments.

### Sales and support queues

- **The dashboard's attention card counts only what waits on the admin**; «در انتظار مشتری» is listed under it uncounted. A
  server switched off is no one's to see to.
- **The payments dialog** (`ReviewModal`) words each operation by what the payment paid for, and «بعدی» walks the
  queue. The figures of a refund are the server's (`refund_amount`, `commission_back`), never worked out here. A
  payment made straight on a blockchain (`coin` not null) has no gateway to name: the dialog says the exact amount, the
  network, the address and the comment support looks the transfer up by, its `reference` is a hash, and its operations
  are «استعلام از شبکه» and «ثبت هش تراکنش». `money_in` stands beside the status as «پول رسیده و هنوز نهایی نشده است», or, with
  `money_short`, «واریزی کمتر از مبلغ پرداخت رسیده است», and an ask then never says the payment is unpaid. `description`
  comes already worded for where the money is seen; `money_place` names that place, and `money_teller` who answers about
  it: «درگاه», «شبکه» or «تلگرام» ([Internals: commerce](Internals-Commerce.md#an-online-payment)). `held_transfers` are
  the transfers a payment on a blockchain is held for — `transaction`, `amount`, `currency`, `at`, and `held_first`, the
  payment the same transfer held before —, and `named_transactions` the ids named on a payment, shown until it is paid,
  but for those already shown as such a transfer. These words are in `lib/online-payments`, and the bot's payment card
  (`PaymentScreen`) has them too: change both.
- **The subscription dialog** is one component, which the customer page opens too. A service paid as it is used
  (`SubscriptionRow.meter`) shows what it used and spent in place of its quota and end.
- **A batch move** (`useMoveBatch`) is one request per service, so each one's outcome shows; an old panel that does not
  answer pauses the batch, and no answer from the shop itself stops it at that service, whose outcome is unknown.

### The customer page

`/users/:id` is keyed on the customer, so nothing of one is left on another. Its cards of latest services, orders,
payments and tickets read the list screens' own endpoints narrowed by `user=`, under the lists' own query keys, and open
the lists' own dialogs, so an operation on a card refreshes the full list too.

### Catalogue and payment methods

- **`PlanForm`** keeps its four tabs mounted, the others `hidden`, in a dialog as tall as the screen gives, so it never
  changes height under the pointer; a refused save jumps to the first tab with an error. A plan's kind (`billing`) is held
  once something points at it. The badge's words (`PLAN_BADGE`) are `PlanBadge::label()`'s.
- **On a server that sells packages** a plan's entry is one package picked from a list; the first one picked fills the
  plan's traffic, days and devices, still editable, and a plan that does not match is the server's refusal.
- **The bulk price change** must be previewed, and applies exactly the request it previewed.
- **Prices in a currency**: every price form reads the currencies from `GET /currencies` (`use-currencies`) and draws
  `currency-picker` and `price-field`, the Toman under what is typed. `PlanForm` always sends `price_currency`; a switch of
  currency empties the prices, never converts them. «نرخ ارز» (`apps/admin/pages/rates.tsx`) is the owner's, the main
  shop's alone ([Internals: exchange rates](Internals-Rates.md#the-panels-the-bot-and-the-task)).

### Discounts and rewards

Small lists beside a bot-settings card for the program's switch and rules. A program that is off says so above its lists
(`ProgramOff`), and so does one whose menu button is missing from the saved keyboard (`MenuButtonNotice`). A window's end is
sent as `YYYY-MM-DDTHH:MM` on the shop's clock and read back in that zone to the minute, so a saved end goes back as saved.
In the "applies to" lists, «همه» means every one, now and to come (`null`). «هدیه همراه خرید» (`components/purchase-gifts`)
has its parts met elsewhere too: in a saved plan's form, in the order support makes and in an order's dialog.

### Bot configuration

- **Bot texts**: the editor draws a wording as Telegram shows it by parsing it into React elements, never `innerHTML`.
- **Keyboards**: `useKeyboardDraft` holds the rows with local ids, so a moved row keeps its element and focus. Rows are kept
  in reading order; the preview puts the first button on the right, where Telegram shows it once the server reverses the
  row.
- **Broadcasts** are composed in the bot; the panel lists the runs live and controls them.

### Servers, grants and the agency

- **`ServerForm`** draws the connector's form from its description and tests it with `useProbe`. What a server can do is read
  from its own `capabilities` — a custom server's are its recipe's, never its connector's card.
- **«پنل سفارشی»** (`components/servers/custom-recipe`, its logic in `lib/custom-panel`): the recipe's editor, the full test
  run whose pass goes with the save, the box to sell without one, and «ساخت خودکار», which builds a recipe from the panel's
  API description (`POST /servers/custom/detect`) and holds its use until every finding to confirm is ticked. What a recipe
  lacks loads blank, never as a default that reads as the panel's own ([Drivers](Drivers.md#a-vpn-panel-connector)).
- **A package panel's server** has «پکیج‌ها» in place of inbounds, in the panel's own money, never read as the shop's; its
  cards say in place of their buttons what it cannot do.
- **A grant and a server's move are worked by the open card** (`useJobRunner`), a request at a time, so they finish without
  waiting for the scheduler, which carries on otherwise. It ends when a request is refused, and waits after one that got no
  answer.
- **The agency** (`/agents`): «باز کردن فروشگاه» is a real link, so it opens the agent's shop in a new tab like any link.

### Website and panel settings

- **Each website or mini-app card saves only its own fields** with a PATCH, whose answer replaces the page's single read,
  so another card's draft is left alone.
- **The mini app's «پیش‌نمایش»** (`components/mini-app/preview`) draws Telegram around the real app: it opens a read-only
  session for a customer (`POST /mini-app/preview`) and the app's address in a frame on the same site, its fragment carrying
  what Telegram hands a launch. `use-web-app-bridge` is Telegram's half of telegram-web-app.js's frame protocol, and ignores
  a message from any other window ([Internals: mini app](Internals-Mini-App.md#the-preview)).
- **The panel settings** (`apps/admin/settings`) edit config.php's groups; the update section drives an update one step per
  request until the page reloads on the new build.
- **An import** (`components/imports`) draws `GET /imports` as it stands. `useImportRunner` asks for the next step a second
  apart while the panel's settings page is open, on another of its sections too; leaving the page leaves the run, and
  coming back resumes it. After four steps in a row without an answer it stops and says so.
- **The web installer** (`apps/admin/install`) talks to `/api/install` with the install key the owner read off the host, and
  opens on the first step still needed.

### The dashboard

Switching the range keeps the last figures on screen, dimmed, until the new ones arrive. A figure that could not be read
shows «—», never a zero, and the attention card only says "all clear" of counts that arrived. The chart is plain SVG, no
chart library.

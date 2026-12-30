[فارسی](fa/Extending.md)

# Extending

Where a new piece goes, and what comes with it. A new VPN panel, payment gateway, database, mail service or captcha is
a driver: [Drivers](Drivers.md). The rules every change keeps — code style, tests, the API contract, the Persian copy —
are in [Contributing](Contributing.md) and [Conventions](Conventions.md).

## A panel screen and its API

Every shop feature is an API endpoint and a screen:

1. The controller in `app/Modules/Admin/Api` (it extends `ApiController`: load the row, call the domain service,
   present the answer — a refusal is the service's exception, answered by the error handler), and its route in
   `routes/api.php` — the shop's screens once, for both panels: its daily work in `$operations`, its configuration in
   `$configuration`; the owner's or an agent's own in that panel's group.
2. Its operation in `resources/api/openapi.yaml` — under `/api/{panel}/…` for both panels —, its request body (or
   `x-no-body: true`) and the schema of its answer, closed. The tests refuse a request or an answer it does not describe.
   Then `pnpm api:types` regenerates the panels' types, and `php scripts/docs.php` the API's reference and
   `docs/openapi.json` (CI fails while they are stale).
   - The shop's daily work is the website's admins' too: its operation says so — `x-staff: true`, or the grant the shop
     must give for it (`x-staff: refunds`, the route's `Auth\StaffGrant::ARGUMENT` naming the same), which asks a
     sign-in of the last 15 minutes as well; one that asks that recent sign-in without a grant — approving a payment,
     which delivers on the admin's word alone — adds `x-staff-recent: true` (the route's
     `StaffMiddleware::RECENT_SIGN_IN`) — and `tests/Support/ApiDescription.php` gives it its path under
     `/api/store/v1/{store}/admin`; `ApiDescriptionTest` holds the markers to the routes, `RouteGuardsTest` walks the
     admins' routes. A decision takes the request's `Actor` — who decided, kept as the reviewer — and its rules hold
     whoever asks: an admin never decides about themselves ([the shop's admins](Store-API-Admins.md)). A grant that only
     some requests of an operation need — putting a customer into a «همکار» group needs `catalog` — is asked in the
     service with `Actor::holds()`, where what the request holds is known. Configuration stays in `$configuration`, the
     panels' alone.
3. The React page — `resources/panel/src/pages` for both panels (each its own chunk, through `pages/lazy.ts`), or an
   app's own (`src/apps/<panel>/pages`) — built from the shared components, its route in each app's `app.tsx` and its
   entry in each app's `nav.ts`. The settings search finds a page and its sections by the nav as they are; a section
   of settings needs [two entries more](#a-setting).
4. Its tests: an `HttpTestCase` for the endpoint — and a new list's reads in `ListQueriesTest`, which holds every list to
   a few queries however many rows it has — and a Vitest test beside any logic it adds to `src/lib`; the page itself is
   checked by looking at it ([Testing](Testing.md#the-panels)). A route that names a row by its id, a form of a whole row
   and a settings page have [walks that ask for their line](#the-tests-that-ask-for-what-is-new).

A table the panels show joins the change feed — its area in `ChangeFeed::AREAS` and `ChangesResponse`, and the queries
it moves in `AREA_QUERIES` (`lib/use-live-updates.ts`) —, so open screens follow it. A write counts for the shop it is
made in by itself; a table that is the installation's rather than a shop's (as the servers are) puts its area among
`ChangeFeed`'s installation areas too ([the change feed](Architecture.md#the-change-feed)).

A moment the owner types far into the future (an end date) is held to what the database keeps: refuse one past
`LocalTime::LAST_DAY` with `LocalTime::tooLate()` and `tooLateFor()`. A new way to lengthen a service goes through
`ServiceTerms`, which refuses a term past it with `TermTooLongException`
([Database](Database.md#time-and-the-2038-bound)).

## A bot command or screen

A `Handler` in `app/Modules/Telegram/Handlers`, mapped in `routes/bot.php` to its command, its keyboard label, its
callback prefix or its conversation state. Everything it says to a customer is a `BotText` the owner may reword: a case
of the enum, its entry in `TextCatalog` (its group, kind, title, where the customer meets it, its default wording and
variables), and the call through `BotTexts`. Then `php scripts/docs.php` brings the
[bot texts reference](Bot-Texts-Reference.md) up to date. A screen the main menu opens is an action of
`Keyboard\MainMenu`.

## A screen of the bot's management

The shop's management in the bot's private chat ([how it works](Internals-Telegram-Bot.md#the-shops-management)) is a
panel page as the bot's screens. A new one is a class in `app/Modules/Telegram/Admin/Sections/<Area>/` that implements
`Ui\Screen` — mostly by extending `Ui\ListScreen` (a panel list), `Ui\Settings\SettingsScreen` (a settings card) or
`Ui\BaseScreen` (a row's page, a form) —, registered by a short id of its area's letters (`plv`, `pyx`; each part
`[A-Za-z0-9_.-]`, unique) in that area's `<Area>Screens::SCREENS`, and given an entry in `Ui\Screens` — the home's or a
hub's — when a menu opens it.

1. **Read and write through the panels' API alone**: `$admin->api->get('/plans')`, `->post('/payments/12/approve')`,
   `->put()`, `->patch()`, `->delete()`, `->upload()`, `->file()` — the panels' paths, without `/api/admin`. Never call a
   service for a change, nor write a rule again: let an `ApiRefusal` out of `act()` and `input()`, and the handler shows
   it. What the panels have no route for is a panel feature first ([above](#a-panel-screen-and-its-api)), and reaches
   the bot through its route group.
2. **Permissions mirror the route**: `allows()` is every seat over the routes both panels have (`$operations`,
   `$configuration`: `BaseScreen`'s own), `$seat->isOwner()` over the owner's own groups (and `$seat->shop()->isMain()`
   where the panel's page is the main shop's), `$seat->principal->isTheOwner()` where the owner themselves alone may — not
   one of the admins working with the owner's seat. No grant is asked in the bot. The door refuses the rest anyway, and the
   services refuse an admin what is about their own account.
3. **The panel's words, the management's look**: the labels, hints, choices and warnings of the panel's page, copied —
   plain Persian, no diacritics —; whatever came from a person or the panel through `Fmt::e()`, Latin in a Persian line
   through `Fmt::ltr()` or `Fmt::code()`. The words every screen shares come from `Ui\Words` and each thing's emoji from
   `Ui\Icons`, never typed again. A row's page or a settings card says its key facts in `$view->card()`, its parts under
   `section()`, anything longer than a line in `help()` (folded); a list says how many first (`ListScreen` does). Rows
   are written in reading order; a button that confirms, saves, creates or turns on is `->success()`, one that deletes,
   turns off or rejects `->danger()`, the screen's one main action `->primary()`; a link, an address, a key or a code the
   owner pastes elsewhere is a `Button::copy(Words::copy('…'), $value)`. A fact is said once: in the card, or on a button.
   [The management's foundation](Internals-Telegram-Bot.md#the-shops-management).
4. **One window**: every view ends with `back()` to its parent — and `refresh()` where its figures move. What a screen
   keeps — a page, a filter, a draft, any text — goes in `$admin->remember()`; a button's `Nav::to()` takes ids and short
   words alone (64 bytes, or it throws). Keep a released screen's id and its actions' arguments: an older window's
   buttons still open them, and one that no longer reads lands on the home.
5. **Changes**: what cannot be undone behind `$admin->confirm()` with the panel's warning, its yes
   `Words::yes('حذف شود', '🗑')` (red by its icon, or `danger: true`); after the API answers, `$admin->notice('✅ …')` and
   the row as the panel answers it now. What a second identical request would do twice (money, days added, something sent)
   goes under an `Idempotency-Key` made of the draft's `nonce` and the values sent
   (`Sections\Customers\Customer::requestKey()`), so a retry never repeats it.
6. **Typed values**: `$admin->ask((new Prompt($question, $screen, $action, $args, hint: …))->current(…)->example(…)
   ->limits(…))`, `->clearable()` where the field may be emptied and `->resettable()` where it has a default, quick
   choices for the common answers; `input()` reads the `Answer` (`amount(Unit::Toman)` takes «۵۰ هزار تومان»).
   `anyText: true` only where any words may be the answer (a button's label, a bot text): elsewhere a menu button leaves
   the question, so its label never reaches a customer as an answer. A form keeps its draft in `remember()`, asks field by
   field (a wizard's step offers `->ways()`: «⬅️ گام قبل», «⏭ رد شدن»), sums up in a card with «✏️» per field, and saves
   once. A switch's button is `Words::turn()` and carries the value it sets, so a second tap changes nothing.
7. **Tests**: `tests/Feature/BotAdmin/<Area>*Test.php` on `BotTestCase` — the main path (list, row, action, the API's
   effect), an admin's seat where it differs (their own account: no button, and the service refusing a forged tap), a
   typed answer.

## A Store API endpoint

The controller in `app/Modules/Store/Api`, its route in the Store API's group of `routes/api.php` (public, a customer's
own behind their bearer token, or one that changes how an account is signed in to behind a recent sign-in), its
operation under `/api/store/v1/{store}` in `resources/api/openapi.yaml` — and the rule it applies lives in the domain
service the bot and the panels call too, never in the controller. Within v1 an answer only gains fields
([versioning](Store-API.md#versioning)). Then `php scripts/docs.php` brings the [reference](Store-API-Reference.md) up
to date, and the [Store API](Store-API.md) pages say how to use it.

## A setting

- One of the installation's own — the database, a token, the site's address — is a `config.php` setting: its entry in
  `Core\Config\ConfigKeys::SECTIONS` (its section, its default, the words the file says about it), its reading in
  `config/*.php`, and, when the owner's panel edits it, a field in its group in `Settings\Services\ConfigSettings` (a
  database's or a mail driver's own settings are its form: [Drivers](Drivers.md)). Then `php scripts/docs.php` brings
  the [config.php reference](Config-Reference.md) up to date.
- One of a shop's — every bot its own — is a field of a settings group (a `Core\Forms\Form`) a module declares
  (`DeclaresSettings`, with a typed getter for it), kept in the `settings` table: the module's settings class is
  registered on the bot's settings screen in `bootstrap/container.php` (`BotSettingsScreen`), its group's request in
  `resources/api/openapi.yaml`, and its card is a section of the panel's «تنظیمات ربات» (`components/bot/settings/`,
  on `useBotSettingsGroup`) — [Bot settings](Bot-Settings.md).

Either way, the settings search («جستجوی تنظیمات») has to find it, and the bot to have it:

1. **The panels' search** reads the words the section's source writes — a field's label and hint, its card and fold —
   from an index made of them: `pnpm settings:index` after adding or rewording one. A new section is added to `SECTIONS`
   in `scripts/settings-index.mjs` first: its address, and the components that draw it (`file#Export`).
2. **Commit both files it writes**: `lib/settings-search/settings.generated.ts`, and the bot's copy,
   `app/Modules/Telegram/Admin/Sections/Panel/Search/PanelSettings.php` (a release ships no panel source).
3. **Words the panel does not write itself** — a label the server sends (a driver's fields, the schedule's tasks, the
   report group's topics), the English term, the ways owners spell it («بک آپ») — go in `lib/settings-search/keywords.ts`,
   under the entry's id.
4. **The bot's card**: a `FieldDef` in the `fields()` of the bot's card of that section
   (`app/Modules/Telegram/Admin/Sections/`), whose screen the search then opens. No test can tell a field left out of a
   card the bot has: remember it.
5. **Its place in the bot's index** (`SettingsIndex`, beside `PanelSettings.php`): a new section's entry in `SECTIONS` —
   its screen, its name there, the menus it is under —; in `SETTINGS`, a setting that opens elsewhere — a part of the
   card, another screen —, or that the panel alone sets, with why.

`SettingsParityTest` fails while the bot's copy is stale, a section has no place, or a place names a screen, a field or a
part the bot does not have.

## A kind of gift

What a gift of [«هدیه همراه خرید»](Internals-Commerce.md#gifts-that-come-with-a-plan) may be is `Rewards\Enums\GiftKind`,
kept as text in `gift_items.kind` and `order_gifts.kind`, so a new case needs no column unless it keeps something new. Most
of the rules read it with a `match` that has no default: PHPStan names those a new case is missing from. The rest are listed
here, each with the question it answers:

- **What it comes to** — `GiftPromises::line()` works out an order's gift from the owner's, a percent as what it is of this
  order; `DTO\GiftLine` carries it, words it (`words()`) and keeps it on the row (`columns()`, `of()`).
- **Whether an order can take it** — `Support\GiftRoom`: `fit()`, the room it uses (`take()`: an agent's traffic, what was
  paid, days up to the last one the shop keeps), and `needless()`, where there is nothing to add it to.
- **How it is given** — on the terms of the order's own service (`GiftKind::onTerms()`), through
  `GiftPromise::terms()` and `Package::plus()`, in the delivery's one panel call; or on its own once the delivery is
  committed: a method of `GiftGiving` that `giveOne()` calls and a place in its `KINDS`, writing the gift's state in the
  very transaction that gives it.
- **What a refund does with it** — `GiftRefunds`: whether it stands, `takeBack()`, and what the quote and the notice say;
  `RefundQuotes` where it counts in a prorated refund.
- **What the owner sees** — its limits and form errors in `GiftOffers` (`readAmount()`), `GiftWarnings::takes()` and
  `GiftReport`'s figures («دوباره بده» gives the kinds of `GiftGiving::KINDS`); in the panel
  `lib/purchase-gifts.ts`, `lib/statuses.ts` and `components/purchase-gifts/`; in the bot's management `GiftItemForm` and
  `Gifts`.
- **What the customer sees** — `Telegram\Notifications\GiftLines`, and the mini app's `lib/gifts.ts` and
  `parts/gifts.tsx`.

`GiftKind` in `resources/api/openapi.yaml` gets the case too. A website already running does not know it, but every gift
comes with its `words`, which the [Store API pages](Store-API-Shop.md#gifts-that-come-with-a-plan) tell it to show.

## A scheduled job

A class implementing `App\Core\Scheduling\Task`, added in `bootstrap/schedule.php` with its default interval —
`eachBot: true` for a shop's work, run in every shop in turn. Its title and what it does, as the owner reads them, go in
`ScheduleSettings::TASKS` under its key (`Scheduler::key()`: the class's name without `Task`, in snake case), so
«زمان‌بندی کارها» lists it and the owner may set another interval there
([the task schedule](Running-In-Production.md#the-task-schedule)); a time it decides by that the owner should set too is a
`Number` of `ScheduleSettings::timingFields()`. A task that works through a queue stops at its share of the run's time
(`Core\Scheduling\Budget`).

## A console command

A Symfony command with `#[AsCommand]`, listed in `app/Console/Kernel.php` — it is made only when it runs.

## A table

Edit `database/schema.php`, ship the same change as an upgrade for the shops already installed, and say which backup holds
it and whether a merge of two accounts carries it: the steps are on [Database](Database.md#changing-a-table).

## The tests that ask for what is new

Some tests walk the live routes, the API's description or the database, and fail on a new thing until it has its line. The
failure's message says which list to add it to; the lines are what a review of the change starts from.

| You added | It asks for a line in |
|---|---|
| A route outside the guarded groups | `RouteGuardsTest`'s `OPEN`, the routes that check their caller by themselves |
| A route of the shop's screens that names a row (`{id}`) | `ROW_KINDS` of `tests/Support/RowKinds.php`, and a row of that kind in `RouteGuardsTest` and `AnotherShopsRowsTest`, which try it from another shop |
| A field of a request, or a filter, that names a shop's row | `AnotherShopsRowsTest` (the panels' API), `Store\CustomersWallTest` (the Store API) |
| An amount a client of the Store API writes | `Store\StoreAmountsSentTest` |
| A form that saves a whole row | `AdminFormsOverOthersTest` and `BotAdmin\FormsOverOthersTest`. No walk finds it: add the line yourself |
| A settings page | `AdminSettingsOverOthersTest`; in the bot, `BotAdmin\SettingsParityTest` |
| A thing the panels name | `AdminBlankNamesTest` |
| An address an owner types | `Security\TypedAddressesTest` |
| A question of the bot that asks for a secret | `BotAdmin\TypedSecretsTest` |
| A secret in a connector's form, an online gateway | `Unit\Providers\PanelSecretsTest`, `GatewayAnswersLostTest` |
| A payment gateway's driver (a [blockchain's](Drivers.md#payments-straight-on-a-blockchain) is one), one with a webhook of its own | `Unit\Payments\GatewayRegistryTest`, and `HeldRequests::WEBHOOKS` (`Updates\HeldRequestsTest`) |
| A bot text with an amount in it | `PriceLeakWalkTest` |
| A column that names a customer, a table, a change of the schema | `AccountMergerReferencesTest`, `BackupTablesTest`, `UpgradesTest` |

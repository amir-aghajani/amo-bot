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
   of settings is added to `SECTIONS` in `scripts/settings-index.mjs` too — its address, and the components that draw
   it, `file#Export` —, then `pnpm settings:index`, so its single settings are found
   ([the checks](Development.md#the-checks)); the search's tests hold every address there to one the nav has. The same
   command writes the bot's copy of the index (`Sections/Panel/Search/PanelSettings.php`), and the new section needs its
   place in the bot's management: an entry in `SettingsIndex::SECTIONS` (`app/Modules/Telegram/Admin/Sections/Panel/Search/`)
   — the bot screen that has it, its name there and the menus it is under —, or `SettingsParityTest` fails
   ([below](#a-setting)).
4. Its tests: an `HttpTestCase` for the endpoint — and a new list's reads in `ListQueriesTest`, which holds every list to
   a few queries however many rows it has; a route that takes a row's id gets its kind in `RouteGuardsTest`'s
   `ROW_KINDS`, which tries it with another shop's row — and a Vitest test beside any logic it adds to `src/lib`;
   the page itself is checked by looking at it ([Testing](Testing.md#the-panels)).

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
   the row as the panel answers it now. A change of money, or an answer, sends an `Idempotency-Key` kept in the draft until
   it succeeds, so a retry never repeats it.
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
- Either way, the panel's settings search finds the field by the words its section's source writes — its label, its
  hint, its card and fold —: after adding or rewording one, `pnpm settings:index` (`pnpm check` fails while
  `lib/settings-search/settings.generated.ts` is stale). It writes the bot's copy too,
  `app/Modules/Telegram/Admin/Sections/Panel/Search/PanelSettings.php`, which the bot's «🔎 جستجوی تنظیمات» reads (a
  release ships no panel source): commit both. **The bot must have the setting**: add it to the bot's card of its
  section (a `FieldDef` in the card's `fields()`, in `app/Modules/Telegram/Admin/Sections/`), whose screen the search
  then opens for it; where it opens otherwise — a field by its API name, a part of the card, another screen —, or the
  panel alone sets it (with why), it gets its place under its section in `SettingsIndex::SETTINGS`, and a new section its
  entry in `SettingsIndex::SECTIONS`. `SettingsParityTest` fails
  until then: while `PanelSettings.php` is not the panel's index word for word, while a section has no place, or while a
  place names a screen, a field or a part the bot does not have. It cannot tell a field left out of a card the bot
  already has, which its section's screen still opens: adding the `FieldDef` is yours to remember. Words the panel does not write itself — a label the server
  sends (a driver's fields, the schedule's tasks, the report group's topics), the English term, the ways owners spell
  it («بک آپ») — go in `lib/settings-search/keywords.ts`, under the entry's id; its tests check every id there is one a
  panel's index has.

## A scheduled job

A class implementing `App\Core\Scheduling\Task`, added in `bootstrap/schedule.php` with its default interval —
`eachBot: true` for a shop's work, run in every shop in turn. Its title and what it does, as the owner reads them, go in
`ScheduleSettings::TASKS` under its key (`Scheduler::key()`: the class's name without `Task`, in snake case), so
«زمان‌بندی کارها» lists it and the owner may set another interval there ([the task schedule](Running-In-Production.md#the-task-schedule));
a time it decides by that the owner should set too is a `Number` of `ScheduleSettings::timingFields()`, its default the
value the task ran with before. A task that works through a queue stops at its share of the run's time
(`Core\Scheduling\Budget`).

## A console command

A Symfony command with `#[AsCommand]`, listed in `app/Console/Kernel.php` — it is made only when it runs.

## A table

Edit `database/schema.php` and run `php bin/console db:rebuild` on your database — and, from the first release on, ship
the same change as an upgrade for the shops already installed: `database/upgrades/<version>.php`
([Database](Database.md#upgrades)). A test installs the first release's database, runs every upgrade on it and holds
it to a fresh install's, table by table: a change without its upgrade fails it. A column that points at a customer joins
`AccountMerger::REFERENCES`, so a merge carries it (a test fails until it does). A new table joins one of
`Backups\BackupTables`' kinds — a shop's own, a shop's by its parent, the owner's, or what is true only now —, and a
foreign key between a shop's rows and the owner's its references, so a backup holds it and a shop's restore knows what
to do with it (`BackupTablesTest` fails until they do; [Architecture](Architecture.md#backups)).

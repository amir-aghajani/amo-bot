[فارسی](fa/Testing.md)

# Testing

How the test suites are built, what each base class and helper gives you, and what keeps the code honest beyond the
tests themselves. Run everything with `composer check` and `pnpm check` before a pull request
([Development](Development.md#the-checks)).

## The PHP suite

`vendor/bin/phpunit` (or `composer test`) runs `tests/Unit` and `tests/Feature`, some 3,700 tests:

- **On its own configuration**: the app boots once per test process on a `config.php` of the suite's own
  (`TestCase::CONFIG`: an in-memory SQLite database, a fixed `APP_KEY`, UTC, no bot token, no panel login), deleted as
  soon as it is read — never this machine's. Every file the app writes (`TestCase::FILES`: the install lock and keys, the
  throttle's counts, uploads, the scheduler's state…) goes to a folder of the run's own, emptied after each test.
- **On prefixed tables**: every table is behind `TestCase::TABLE_PREFIX` (`amo_`), as on a shop that shares its database
  (`DB_PREFIX`), so SQL that names a table bare fails a test. Raw SQL names its columns through the grammar
  (`$query->getQuery()->getGrammar()->wrap('orders.created_at')`); a test that knows a statement by its table names it
  with `sqlTable('orders')` (`"amo_orders"`), and its own raw SQL adds `TABLE_PREFIX`.
- **Off the network**: every outgoing transport answers "no network" until a test hands it a fake, and nothing sleeps.
- **Strict**: random order, and a deprecation, a notice or stray output fails a test. PHPStan checks the tests too.

## The base classes

| Class | For | Gives |
|---|---|---|
| `Tests\TestCase` | a unit test that needs the app | `app()`, `service()`, `config()`, `swap()`, `logs()`, `configFile()`, `scratchDir()`, and the fakes below |
| `Tests\DatabaseTestCase` | anything that touches the database | the tables made once a process, every test in a transaction rolled back after it, the `Fixtures` |
| `Tests\HttpTestCase` | the API | `get()`, `postJson()`… (with the CSRF header), `send()` (without), `upload()`, `loginAsAdmin()`, `loginAsAgent()`, `openShop()`, `bearer()`, `loginAsStaff()`, `storeApi()`, `unchecked()`, `decode()` |
| `Tests\BotTestCase` | the Telegram bot | `send($this->message(…))`, `tap()`, `contact()`, the report group's `groupTap()`, `groupText()`, `groupReply()`, `botMembership()`; then `calls()`, `params()`, `said()`, `popup()`, `inlineKeyboard()`, `callbacks()`, `buttonsUnder()`; for the management, `owner()` (`OWNER` linked as the shop's owner), `tapAs()` and `sayAs()` (as them), `lastSaid()`, `offered()` |

A few things to know:

- **Swap a leaf, not a service.** The container is one per process. A test hands the app its double by replacing a
  transport or a file path, never a service that others hold. `swap($id, $double, ...$rebuild)` exists for the rare
  one-off double, listing the entries that hold it so they are rebuilt and restored.
- **The change feed** counts the test's transaction as the database (`ChangeFeed::countAsCommitted()`), so writes in a
  test move the panels' areas as committed writes would.
- **Leave event listeners as you found them**: a test that ends with them changed fails. Never `forget()` one by hand,
  which drops the app's own listeners too. To act at a precise moment — another process's move in a race — use
  `whileListening($event, $listener, $work)`, which puts the listeners back;
  `whileTheOrderClosesOnceRead()` is the settlement's race. `withTheTurnOver($work)` runs work as at the end of a
  scheduler's turn.
- **HTTP tests validate both ways** against the API description ([API contract](API-Contract.md)). A request no client
  sends goes through `unchecked()`.
- **The shop counts as installed** in an HTTP test; `installed(false)` plays a fresh one, `configureAdmin(null)` one
  without a login. `loginAsAdmin()` opens the session directly — signing in over HTTP is the auth tests' business.
- **Time** is moved with `Carbon::setTestNow()`; the throttle, the TOTP codes and the leases all read the shop's clock.

## Fixtures

Rows come from `Tests\Support\Fixtures`, never from `Model::create()` in a test. Each maker has the defaults a test
rarely cares about and `$overrides`, merged last, for the ones it does: `customer()`, `webCustomer()`, `admin()`,
`plan()`, `sellingServer()` (on the fake panel, ready to sell), `fakeServer()`, `panelServer()`, `cardMethod()`,
`purchaseOrder()`, `cardPayment()`, `receipt()`, `subscription()`, `agent()`, `agentBot()`, `website()`,
`customerSession()`, `ticket()`, `review()` and more. Some build a whole scenario: `buy()` (paid from the wallet),
`renew()`, `paidByCard()` (a receipt sent and approved), `reportGroup()` (connected, every topic made), the programs'
switches (`referralProgram()`, `agencyProgram()`, `extrasOnSale()`…). The mini app's: `miniApp()` (the shop's, switched
on, with a store key of its own — `storeApi($door, $path)` of `HttpTestCase` takes it or a website), and
`launchData($telegramId, $madeAt, $startParam, $token)`, the launch data Telegram would hand it, signed with the main
bot's token (`FakeTelegram::TOKEN`) or an agent's (`FakeTelegram::AGENT_TOKEN`); `Tests\Support\TelegramLaunch` makes and
signs such data field by field, for a test of what does not hold. Balances are ledgers: `wallet($user, $balance)` and
`traffic($bot, $gb)` add the one line that brings them there. A fixture builds in the current shop; wrap it in
`CurrentBot::run($bot, …)` for an agent's. `panelActor()` and `groupAdminActor()` are the actors for a test that calls a
service directly.

## Fakes

Each fake stands in for one outside party and records what the app sent it. A fake of an HTTP service is a Guzzle
handler put under the app's one outgoing client: `TestCase::outgoingFake($class)` makes it the first time a test asks
for it and puts it in place, and the client is offline again after the test. Each such fake has its helper below,
which calls `outgoingFake()`.

| Fake | Stands for | Reach it with |
|---|---|---|
| `Support\FakeTelegram` | the Bot API and bot:poll's long polls | `telegram()` — `reply()`, `fail()`, `on($method, …)`, `calls()`, `params()`, `sentTo()` |
| `Support\FakePanel` | any other outgoing HTTP: a VPN panel, Resend | `panelHttp()` — `ok()`, `fail()`, `raw()`, `refuse()`, `calls()`, `request()`, `params()`, `options()` |
| `Fakes\FakePanelDriver`, `Fakes\FakeProvider` | a VPN panel connector, for everything above the connector | `fakePanel()`, then a server with `driver: fake` |
| `Support\FakeCustomPanel` | a panel with a Marzban-like API, as `tests/Fixtures/custom-panel-marzban.json` describes it to «پنل سفارشی» | `outgoingFake(FakeCustomPanel::class)` — its `users`, `calls` and each request's `timeouts`; broken on purpose by `$ignores` (a field an update does not keep), `$refuses` (a 500), `$pages` (a web server's own HTML 404), `$breaks` (a handler that throws), `$takes` (seconds each answer takes on the app's clock — past the request's timeout it times out as cURL does), and watched by `$watch` |
| `Support\FakeCubePay`, `FakeZarinpal`, `FakeAtlasPay`, `FakeAban`, `FakeAqayePardakht`, `FakeVariza`, `FakeBluepal`, `FakeRialit`, `FakeNowPayments`, `FakeZibal`, `FakeNextPay`, `FakeBitPayIr`, `FakeVandar`, `FakePayPing` | each online gateway's API | `cubePay()`, `zarinpal()`, `atlasPay()`, `aban()`, `aqayePardakht()`, `variza()`, `bluepal()`, `rialit()`, `nowPayments()`, `zibal()`, `nextPay()`, `bitPayIr()`, `vandar()` — PayPing's by `outgoingFake(FakePayPing::class)` — each pays, closes or refuses a payment as its gateway does, `down()` takes it out of reach; `FakeVariza::webhook()` writes and signs a webhook for the test to send, `FakeRialit::webhook()` writes Rialit's unsigned one with its headers, `FakeNowPayments::ipn()` NOWPayments' signed notice of a payment (signed as its documentation's PHP or Node.js example signs it), `pick()` being the customer's coin picked on its invoice's page; `FakeRialit` passes on a payer's fee (`feePercent`), answers under `data` (`wrapped`), refuses as Rialit does (`ipAllowed`, `limited`, `failing`) and keeps the account's one webhook address (`webhookUrl`; each change counted in `changes` and `notices`, 20 an hour), and `FakeBluepal` answers as a young API may (`$loose`) |
| `Support\FakeRikhtam` | Rikhtam's one address (`rikhtam.com/api.php`) for one gateway's key: `hook`, its crypto invoices, its deposits no invoice took (`$pending`) and attaching one (`$onAttach`) | `rikhtam()` — `pay()` and `expire()` move a crypto invoice on, `down()` takes it out of reach; `deposit()`, `cryptoPaid()` and `healthTest()` write what Rikhtam posts to the shop, for the test to send |
| `Support\FakeTelegramLogin`, `FakeGoogleLogin` | the OpenID providers (keys signed by `SigningKey`) | `telegramLogin()`, `googleLogin()` |
| `Support\FakeTurnstile`, `AltchaWidget` | Cloudflare's siteverify; a visitor's browser solving ALTCHA | `turnstile()`; `AltchaWidget::solve()` |
| `Fakes\RecordingMailTransport` | the mail server | `mail()` — `sent()`, `to()`, `codeIn()`, `failing()` |
| `Fakes\ProbedDriver` | a database whose probe the test answers | `probedDatabase($key)` |
| `Support\FakeGitHub`, `FakeRelease` | GitHub's latest release and its files (`down()`, `answer()`, `storeOn()`), and a release signed for the test | the update tests' `UpdateTestCase`: `$this->gitHub` (`outgoingFake(FakeGitHub::class)`), `release()` |
| `Fakes\NullSleeper`, `RecordingSleeper` | waiting | in place from the boot; the recording one when a test asserts the waits |

`tests/Fakes` also holds small stand-ins a single test needs as a named class (a handler that throws, a task that
counts its runs, a leased table).

## Guards beyond the tests

- **Query budgets**: `tests/Feature/ListQueriesTest` reads every list of the panels and the Store API with a few rows
  and with many and fails when the second asks more queries; `BotQueryBudgetTest` holds each common bot screen to its
  queries and Telegram calls. Raising a budget says what the new query buys.
- **Layers**: `tests/Unit/Core/LayersTest` fails when Core or Support names a module, or when the modules a module
  names differ from its `MODULES` map ([Architecture](Architecture.md#modules)).
- **Routes**: `tests/Feature/RouteGuardsTest` walks every route through every guard in order, and with another shop's
  row; `tests/Feature/Store/MiniAppDoorTest` asks every Store API route under a website's key and the mini app's, and
  finds missing exactly what the description marks `x-door` for the other. `tests/Feature/BotAdmin/BotAdminDoorTest`
  holds the bot's management to its door: nothing from outside gets in, a seat never takes another's door, an admin
  works with the seat of the bot they write to, and the owner's linked Telegram accounts are the owner's alone
  ([Internals: Telegram bot](Internals-Telegram-Bot.md#the-shops-management)).
- **The bot has every setting**: `tests/Feature/BotAdmin/SettingsParityTest` holds the bot's copy of the panel's
  settings index to the panel's, and every section of it to a place in the bot's management — a screen it has, a field
  or a part of that card —, or to why the panel alone sets it ([Extending](Extending.md#a-setting)).
- **The API description**: `tests/Unit/Http/ApiDescriptionTest` holds `resources/api/openapi.yaml` to the routes, its
  objects closed, and readable by a website's own tools ([API contract](API-Contract.md#how-the-php-side-is-held-to-it)).
- **Upgrades**: `tests/Unit/Database/UpgradesTest` holds every schema change to its upgrade ([Database](Database.md#upgrades)).
- **Backups**: `tests/Feature/Backups/BackupTablesTest` holds every table to one kind of `BackupTables`, and every foreign
  key between a shop's rows and the owner's to a rule the restore knows ([Architecture](Architecture.md#backups)).
- **Drivers**: `tests/Unit/Drivers/DriverFormsTest` holds each driver's request shape to its form
  ([Drivers](Drivers.md#the-kernel)).
- **Dead code**: PHPStan's dead-code detector fails on anything nothing calls — a test is no caller.

## The panels

`pnpm test` runs the panels' Vitest suite (happy-dom). It covers the pure logic in `src/lib` — its functions and hooks:
the API client, failures, formatting and Jalali dates, the settings search, the list and form hooks —, each test beside
what it tests as `*.test.ts[x]`. No component or page rendering tests are kept: a screen — the panels' and the mini
app's — is checked by looking at the page (`pnpm dev`; the mini app in the panel's
[«پیش‌نمایش»](Mini-App.md#preview)).

Every test gets a fake server in place of `fetch` (`src/test/server`: `server().on(method, path, answer)`, `hold()`,
`sent()`); a request no route answers fails the test, and so does one the API description does not take
(`src/test/contract`, which has a test of its own). `src/test/render` has `providers()`, the query client and the
router a hook stands on, and `until()`; `src/test/rows` makes a whole API row, and time is faked — nothing waits for
real. [Internals: panels](Internals-Panels.md) has more.

## The documentation

`php scripts/docs.php --check` fails while a generated page is stale, or a link between pages leads nowhere
([Contributing](Contributing.md#documentation)).

## CI

Every push to `main` and every pull request to it runs on GitHub Actions (`.github/workflows/ci.yml`): `composer check`
and the documentation's check on PHP 8.3, 8.4 and 8.5 — every version a shop may run, each held to the whole suite —,
and the panels' `pnpm check` and a production build. The update tests need the `sodium` and `zip` extensions, and
Hiddify Manager's key tests (a new link's WireGuard and SSH keys) `sodium`, which CI has; locally,
`php -d extension=sodium -d extension=zip vendor/bin/phpunit` runs them.

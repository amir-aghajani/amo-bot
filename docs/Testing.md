[فارسی](fa/Testing.md)

# Testing

How to run the tests, how to write one of each kind, and what the suite will ask of your change. Nothing here can be
tried against a live VPN panel, a payment gateway or Telegram, so the tests are the only proof the shop works: some
14,600 in PHP, and over 1,000 for the panels' logic.

## Running them

| Command | What it runs |
|---|---|
| `vendor/bin/phpunit tests/Feature/GiftCodesTest.php` | one file; add `--filter testName` for one test |
| `composer test` | the whole PHP suite, in one process — some minutes ([in shards](#in-shards), a few times faster) |
| `composer check` | the code style, PHPStan and the PHP suite |
| `pnpm test` | the panels' tests; `pnpm check` adds the types, the linter and the rest |
| `php scripts/docs.php --check` | the documentation: a generated page that is stale, a link that leads nowhere |

The tests need PHP with `pdo_sqlite`, and nothing else: no database server, no network, no `config.php` of yours. With
`gd`, `sodium` and `zip` nothing is skipped for want of an extension
(`php -d extension=sodium -d extension=zip vendor/bin/phpunit`). Run `composer check` and `pnpm check` before a pull
request ([Development](Development.md#the-checks)).

### In shards

Every process has a database, a folder and a clock of its own, so the suite may run in several side by side — in a Bash
shell (Git Bash on Windows), eight of them:

```bash
rm -rf build/shards && mkdir -p build/shards
find tests -name '*Test.php' | awk '{ print > ("build/shards/list" NR % 8) }'
for i in 0 1 2 3 4 5 6 7; do
  php vendor/bin/phpunit --no-progress --do-not-cache-result $(cat build/shards/list$i) > build/shards/out$i.txt 2>&1 &
done; wait
grep -hE '^(OK|Tests:|[0-9]+\) |PHP Fatal)' build/shards/out*.txt
```

`--do-not-cache-result` keeps them from writing one cache file between them. A shard that says neither `OK` nor `Tests:`
did not finish: read its file.

### When one fails

- The order is random. The seed is printed: `--random-order-seed=…` repeats that very order.
- The log goes nowhere during a test. `logs()` keeps what is logged from the moment you call it: ask it at the top of the
  test to see why something failed.
- A warning, a deprecation, a notice, stray output or a test that asserts nothing fails the run too.

## What every test stands on

- **A configuration of its own** (`TestCase::CONFIG`): SQLite in memory, a fixed `APP_KEY`, no bot token, no panel login.
  Every file the app writes (`TestCase::FILES`) goes to a folder of the run, emptied after each test.
- **No network, no waiting.** Every outgoing call answers "no network" until the test asks for a [fake](#fakes), and
  nothing sleeps.
- **The same start for each test.** Every test runs in a transaction rolled back after it; the container goes back to what
  the boot left in it, no session is open, and what a test hung on the connection is taken off. No test sees another's.
- **The clock stands still** at the second the test began, until `Carbon::setTestNow()` moves it. The leases, the throttle
  and the TOTP codes read it, and so does a test: `now()`, never `time()`. (A file's age is real seconds: a
  test of it says so in a comment, and leaves a slow machine a margin. A run's time budget is real seconds too, but a
  test of a job an open page works holds it still with `Budget::setTestNow()`: one request then works it through on any
  machine.)
- **The shop is in Tehran** (`TestCase::ZONE`), three and a half hours ahead of the UTC the app keeps, so code that takes
  one for the other fails. A stored moment, and one the API answers, is written in UTC («2026-10-20T20:30:00+00:00»); what a
  customer reads, as the shop's clock says it («۲۹ مهر ۱۴۰۵، ۰۰:۰۰»). `shopTime('2026-10-10 22:30:00')` is the moment that
  clock shows; `LocalTime::use('America/Havana')` is another zone, put back by itself.
- **Every table has a prefix** (`TestCase::TABLE_PREFIX`, `amo_`), as on a shop that shares its database, so SQL that names
  a table bare fails. A test that knows a statement by its table names it with `sqlTable('orders')`.

## Writing a test

A test's name is a sentence that says what is proved — `testTheMoneyMovesWithALineInEachWalletNamingTheOther` —, its class
has a docblock saying what it covers, and its rows come from [the fixtures](#fixtures). Assert what the shop *did* —
the order, the ledger line to the Toman, the call to the panel — before what it said.

**See it fail before you trust it.** Break the line of the product it names, run it, and put the line back. A test that
passes both ways proves nothing, and is worse than none.

### The base classes

| Class | For | Gives |
|---|---|---|
| `Tests\TestCase` | a unit test that needs the app | `app()`, `service()`, `config()`, `swap()`, `logs()`, `configFile()`, `scratchDir()`, and the fakes |
| `Tests\DatabaseTestCase` | anything that touches the database | the transaction round every test, the `Fixtures`, `whileListening()` |
| `Tests\HttpTestCase` | the API | `get()`, `postJson()`… (with the CSRF header), `send()` (without), `upload()`, `loginAsAdmin()`, `loginAsAgent()`, `openShop()`, `bearer()`, `loginAsStaff()`, `storeApi()`, `unchecked()`, `decode()` |
| `Tests\BotTestCase` | the Telegram bot | `send($this->message(…))`, `tap()`, `contact()`; the report group's `groupTap()`, `groupText()`, `groupReply()`, `botMembership()`; the management's `owner()`, `tapAs()`, `sayAs()`. Then what came of it: `said()`, `lastSaid()`, `calls()`, `params()`, `popup()`, `inlineKeyboard()`, `callbacks()`, `buttonsUnder()`, `offered()`, `windowButtons()`, `windowLabels()`, `windowButton($data)` |

A class that needs neither the app nor the database extends PHPUnit's own `TestCase`.

### An endpoint

```php
public function testABatchOfNoCodesIsRefusedUnderItsCountAndMakesNone(): void
{
    $this->loginAsAdmin();

    $answer = $this->postJson('/api/admin/gift-codes', ['count' => 0, 'kind' => 'wallet', 'amount' => '50000', 'batch' => 'نوروز']);

    self::assertSame(422, $answer->getStatusCode(), (string) $answer->getBody());
    self::assertSame(['count'], array_keys($this->decode($answer)['errors']));
    self::assertSame(0, GiftCode::query()->count(), 'nothing was made');
}
```

**Every request and every answer is held to `resources/api/openapi.yaml`** ([API contract](API-Contract.md)): the path, the
query (a parameter the operation does not name fails), the headers, the body, the status, the content type and every field
— one the description lacks fails, and so does a required one that is missing. So describe a new operation first. A
request no client would send goes through `unchecked()`; its answer is still checked. What the checker cannot see is a
field inside a list no test fills: give an answer's lists a row.

Ask it as everyone who may not: another seat, another agent, a customer of another shop. The shop counts as installed;
`installed(false)` plays a fresh one.

### A screen of the bot

```php
public function testAShopThatGivesNoTestsSaysSoAndAsksNoPanel(): void
{
    $this->fakePanel();
    $this->sellingServer();

    $this->send($this->message('/free'));

    self::assertSame(self::text(BotText::TestOff), $this->lastSaid());
    self::assertSame([], $this->panelHttp()->calls());
}
```

The fake Telegram refuses what Telegram refuses — broken HTML, a text too long, a button it would not take —, and
`windowCall()` and `buttonsCall()` fail when no screen was drawn, so "the button is not there" is never true of nothing.
With the clock standing still, a chat's 21st update is a flood the bot leaves unanswered, and `send()` fails saying so:
move the clock between taps (a test of the flood itself sets `$floods`).

### A payment gateway

Its own test, `<Name>PaymentsTest`: paid, refused, closed, paid a lower amount, the callback forged, repeated or come
first. Then its lines in `GatewayAnswersLostTest`, which walks every online gateway through an answer that never came — a
timeout, an empty 200, a proxy's page, another site's JSON, an error after the work was done —: none is the gateway's word,
and the next ask settles the payment once. `answerLost($path, $instead)` plays one in any test.

A new online gateway has these lines there, all under one name, that of its maker in `Fixtures` without `Method`
(`payStar` for `payStarMethod()`): its fake in `GATEWAYS`, the credential that must never reach the log in `KEYS`, one
`yield` in `asks()` for each call its `check()` makes, one in `bareYeses()` for a yes that names no payment or no sum, and
its place in `gateway()`, where the customer pays on the fake. `testEveryOnlineGatewayTheShopHasIsAskedHere` fails until
the first and the third are there. Two more lists ask for it: `Unit\Payments\GatewayRegistryTest` (every driver's key, in
order) and, for one with a webhook, `Updates\HeldRequestsTest` (`HeldRequests::WEBHOOKS`).

A [network](Drivers.md#payments-straight-on-a-blockchain) of payments made straight on a blockchain is asked the same,
and repeats nothing of what every network does alike: that is `ChainGatewayTest`'s, on `FakeNetwork`, a chain of no
particular kind, and what must happen once `ChainBookTest`'s. Its own test, as `TronChainPaymentsTest` is, is how it
reads its wallet — a list cut short, one that stands still, a row nobody can read, a transfer that only looks like one
— and one life of a payment. `LateCoinPaymentTest` walks what comes after the shop's asks ended, over days: it moves
the clock and runs `OnlinePaymentsTask::run()`, as the scheduler would. Everything above the gateway — a screen, an
endpoint, a report — is tested with no network at all: the trait `Tests\Support\PaysOnChain` puts a driver under the
shop (`Support\ChainDriver`) whose transfer and whose network's word the test sets. A wallet read a moment ago is not
read again, and the clock stands still: move it on more than ten seconds for the next check to read it anew.

### A VPN panel's connector

Its contract test holds each call to the panel's own description (`PanelDescription`, over
`tests/Fixtures/<panel>-openapi.json`), and each operation to every way a call fails: `PanelFailures::all()` gives each
failure with whether the panel may have done the work all the same, `CatchesPanelFailures` what the connector threw. The
rule: an answer that is not understood is never "nothing there", and "maybe done" is never "not done". What the shop then
does with it is `PanelNotUnderstoodTest`'s and `LostAnswersTest`'s.

### Twice, at once, or cut short

- **The same request twice**: `RequestsDoneOnceTest` — one key, one row, the first's answer.
- **Two at once**: the trait `Tests\Support\EveryMoment` runs the second request whole between two reads of the first, at
  every moment there is (`Store\StoreTwoAtOnceTest`).
- **The process dies** between the panel's answer and the record: `PanelWritesOnceTest`; in the bot's management,
  `UnsavedChat` presses the same button again with the chat as it was.
- **A deadlock**: the trait `Tests\Support\Deadlocks` fails the next statements as MariaDB breaks one (error 1213), and
  `outermost()` tries again as the outermost transaction does.
- **A row's lock**: SQLite has none, so `ShownLocks` writes the lock a read asks for into its SQL.
- **At one precise moment**: `whileListening($event, $listener, $work)`, which puts the app's own listeners back. Never
  `forget()` one by hand. `withTheTurnOver($work)` runs work as at the end of a scheduler's turn.
- **A refusal that wrote nothing anywhere**: `WholeDatabase`, before and after.

### Doubles

Within a test the container is one, as in a request. Replace a leaf — a transport, a file path —, never a service others
hold. `swap($id, $double, ...$rebuild)` is for the rare one-off double: it lists the entries made already that hold it, so
they are made again around it.

## Fixtures

Rows come from `Tests\Support\Fixtures`, never from `Model::create()` in a test. Each maker has the defaults a test rarely
cares about, and `$overrides`, merged last, for the ones it does.

- **Rows**: `customer()`, `webCustomer()`, `admin()`, `plan()`, `sellingServer()` (on the fake panel, ready to sell),
  `fakeServer()`, `panelServer()`, `cardMethod()`, `purchaseOrder()`, `cardPayment()`, `receipt()`, `subscription()`,
  `agent()`, `agentBot()`, `website()`, `customerSession()`, `ticket()`, `review()` and more.
- **Whole scenes**: `buy()` (paid from the wallet), `renew()`, `paidByCard()` (a receipt sent and approved),
  `reportGroup()` (connected, every topic made), and the programs' switches (`referralProgram()`, `agencyProgram()`,
  `extrasOnSale()`…).
- **Balances are ledgers**: `wallet($user, $balance)` and `traffic($bot, $gb)` add the one line that brings them there.
- **An agent's shop**: wrap the fixture in `CurrentBot::run($bot, …)`; else it builds in the current one.
- **Who acts**: `panelActor()` and `groupAdminActor()` for a service called directly; `linkOwner($telegramId)` makes an
  account the owner in the bot.
- **The mini app**: `miniApp()` with its store key, and `launchData()`, signed as Telegram signs it
  (`Tests\Support\TelegramLaunch` makes it field by field, for what does not hold).
- **Traits for one area**: `Tests\Feature\Metering\MeteredServices` (pay as you go), and of `Tests\Support` `GiftRows`
  (gifts with a purchase) and `BackupFiles` (a backup made, changed and restored).
- **A picture** that need only be one: `Tests\Support\Pixel::PNG`.
- **A price in another currency**: set the rate as the owner does, through `RateUpdater::configure()`
  ([Internals: exchange rates](Internals-Rates.md#tests)).

## Fakes

Each stands in for one outside party and records what the app sent it. A fake of an HTTP service is a Guzzle handler under
the app's one outgoing client: `outgoingFake($class)` puts it in place the first time a test asks, and the client is
offline again after. The gateways' and most others have a helper that does it.

| Fake | Stands for | Reach it with |
|---|---|---|
| `Support\FakeTelegram` | the Bot API and bot:poll's long polls | `telegram()` — `reply()`, `fail()`, `on($method, …)`, `calls()`, `params()`, `sentTo()` |
| `Support\FakePanel` | any other outgoing HTTP: a VPN panel, Resend | `panelHttp()` — `ok()`, `fail()`, `raw()`, `refuse()`, `calls()`, `request()`, `params()`, `options()`; a request nothing was queued for fails the test, unless `$obliging` |
| `Fakes\FakePanelDriver`, `Fakes\FakeProvider` | a VPN panel's connector, for everything above it | `fakePanel()`, then a server with `driver: fake`; `$failing` fails before the work, `$unanswered` after it |
| `Support\FakeCustomPanel`, `FakePackagePanel` | a «پنل سفارشی» like Marzban, and a reseller's panel of fixed packages | `outgoingFake(FakeCustomPanel::class)`; each is broken on purpose by its public switches |
| `Support\FakeCubePay`, `FakeZarinpal`, `FakeAtlasPay`, `FakeAban`, `FakeAqayePardakht`, `FakeVariza`, `FakeBluepal`, `FakeRialit`, `FakeRikhtam`, `FakeNowPayments`, `FakeZibal`, `FakeNextPay`, `FakeBitPayIr`, `FakeVandar`, `FakePayPing`, `FakePayStar`, `FakeOxaPay`, `FakeCryptoPay`, `FakeCoinPayments` | each payment gateway's API | a helper of its name — `cubePay()`, `zarinpal()`, `oxaPay()`, `coinPayments()` … —, those of PayPing, PayStar and Crypto Pay by `outgoingFake(FakePayStar::class)`. Each pays, closes or refuses as its gateway does, and `down()` takes it out of reach; the ones that call the shop write their webhook for the test to send (`FakeVariza::webhook()`, `FakeCryptoPay::webhook()`, `FakeNowPayments::ipn()`, `FakeRikhtam::deposit()`), and `FakeOxaPay::notice()` and `FakeCoinPayments::notice()` the body of a notice. `FakePayStar::pay()` gives back what the customer's return carries, for `OnlinePayments::heardReturn()`; `FakeCoinPayments::clockAhead()` sets its clock off the shop's, since it refuses a signature over a minute old |
| `Support\FakeStars` | a bot's Telegram Stars: the links it made, its list of transactions | `FakeStars::under($this->telegram())` — `pay()` a link by its payload, `refund()`, `fill()` the list with other sales, `$leftOut` entries Telegram leaves out of a page. For an answer lost, `outgoingFake(FakeStars::class)` with `telegramAsOutgoing()`, which sends the Bot API's calls through the outgoing client. The fixture `starsMethod()` leaves the shop's bot polled, for a bot nobody hears asks no Stars |
| `Support\FakeTronGrid`, `FakeBscNodes`, `FakeToncenter` | what the three blockchains are read from: TronGrid, the public nodes of BNB Smart Chain with one of the owner's own, toncenter — each over a small chain of the test's own | `outgoingFake(FakeTronGrid::class)`, its method from `tronChainMethod()`, `bscChainMethod()`, `tonChainMethod()`. `pay()` sends what a payment asks, `transfer()`, `gram()` and `usdt()` anything else, final or not, failed, or of a token that only bears the name; `down()` takes it out of reach (of the nodes, `$down` one by its host), `stall()` leaves an index answering with an old list |
| `Support\FakeNetwork` | a blockchain of no particular kind, a `Network` and no HTTP: a list cut short, a gap, a transaction it is silent about | made in the test and given to a `ChainGateway` |
| `Support\FakeTelegramLogin`, `FakeGoogleLogin` | the OpenID providers | `telegramLogin()`, `googleLogin()` |
| `Support\FakeTurnstile`, `AltchaWidget` | Cloudflare's check; a browser solving ALTCHA | `turnstile()`; `AltchaWidget::solve()` |
| `Fakes\RecordingMailTransport`, `RecordingSmsSender` | the mail server, the SMS provider | `mail()`, `sms()` |
| `Support\FakeRates` | the exchange-rate sources, each with its real answer (`tests/Fixtures/rates`) | `outgoingFake(FakeRates::class)` — `edit()`, `answer()`, `restore()`, `down()` |
| `Support\FakeGitHub`, `FakeRelease` | GitHub's newest release, and one signed for the test | the update tests' `UpdateTestCase` |
| `Fakes\ProbedDriver` | a database whose probe the test answers | `probedDatabase($key)` |
| `Fakes\NullSleeper`, `RecordingSleeper` | waiting | in place from the boot; the recording one when a test asserts the waits |

A gateway's fake is written from its documentation, not from recorded answers: where the documentation is silent, the
fake's docblock says what it assumes. The three blockchains' have the shapes read off the live services, and say the
same of what those did not show.

## Guards beyond the tests

Some tests walk the live routes, the API's description, the schema or the bot's buttons rather than a list written by
hand. So a new thing fails them until it is given its case, and the message says where.
[The tests that ask for what is new](Extending.md#the-tests-that-ask-for-what-is-new) is the list to look at before you
start. What they hold:

- **Who may.** `RouteGuardsTest` walks every route through every guard, and with another shop's row.
  `AnotherShopsRowsTest` names another shop's row in every body and filter of the panels' API and the website's admin API;
  `Store\CustomersWallTest` another customer's in the Store API: each is answered as a number no row has, and nothing
  changes. `Store\MiniAppDoorTest` holds each door of the Store API to its own routes, `StaffGrantsTest` and
  `Store\StaffGrantDoorsTest` the website's admins to their grants.
- **Buttons.** `BotAdmin\DangerousButtonsTest` presses the management's irreversible buttons as people who may not;
  `CustomerCards\CardGuardTest` does so with every button of the report group's customer card. A Telegram client can send
  any button's data, so leaving one off a screen guards nothing.
- **Secrets.** `CommandSecretsTest` (no command prints one as it fails), `Unit\Providers\PanelSecretsTest` (no failure of a
  connector carries one, however the panel repeats it), `BotAdmin\TypedSecretsTest` (one typed in the bot is deleted from
  the chat and written nowhere), `Security\TypedAddressesTest` (a kept secret goes only to the address it was given for).
- **Someone else's save.** `AdminFormsOverOthersTest`, `AdminSettingsOverOthersTest` and `BotAdmin\FormsOverOthersTest`.
- **What a screen costs.** `ListQueriesTest` reads every list with a few rows and with many, and fails when the second asks
  more queries; `BotQueryBudgetTest` holds each common bot screen to its queries and Telegram calls. Raising a budget says
  what the new query buys.
- **Prices.** `PriceLeakWalkTest` gives the shop a display of its own and walks every place a customer reads a price: no
  text may still say full Toman but where the walk says why.
- **The schema.** `Unit\Database\UpgradesTest` upgrades the first release's database by every file, once, twice and cut
  short, and holds it to a fresh install's; `Backups\BackupTablesTest` and `Unit\Accounts\AccountMergerReferencesTest` ask
  what a backup and a merge do with each table.
- **The code's shape.** `Unit\Core\LayersTest` holds each module to the ones it may name ([Architecture](Architecture.md#modules)),
  `Unit\Drivers\DriverFormsTest` each driver's form to its request, `Unit\Http\ApiDescriptionTest` the description to the
  routes, and `BotAdmin\SettingsParityTest` the bot to every setting the panel has.
- **Descriptions of panels.** `CustomPanelDetectAcceptanceTest` builds a «پنل سفارشی» from each description in
  `tests/Fixtures/custom-detect` and holds the recipe to its fake panel; `Unit\Providers\Custom\Detect\FixturesShapeTest`
  holds each description to that fake.

**One list of cases for PHP and TypeScript.** What the panels compute as the server does is written once under
`tests/Fixtures`, and a test on each side reads it — a change on one side fails until the other agrees:

| Fixture | Holds |
|---|---|
| `prices.json` | how a price is shown, and how one typed is read («نمایش قیمت») |
| `number-lists.json` | a typed list of numbers |
| `amounts.json` | arithmetic on amounts |
| `labels.json` | the words of every status and kind the panels show: `Unit\EnumLabelsTest` prints the line to write |
| `bot-texts.json` | how a bot text and an emoji in it are read |
| `custom-panel-*.json` | «پنل سفارشی»'s recipes |

A bound, a pattern or a refusal's words that a PHP constant holds is read from the constant itself by the panels' tests
(`src/test/php.ts`).

**PHPStan** reads the app, the scripts and the tests at level 6, with two extensions of the project's own (`phpstan/src`):
the types Eloquent's forwarded query methods lose, and `WholeTextPatternRule`, which refuses a pattern that ends at `$`
([Conventions](Conventions.md#reading-input); the tests' own patterns are left out). Its dead-code detector fails on what
nothing calls, and **a test is no caller**; the few methods only the tests may call are listed in `phpstan.neon`, each with
why.

## What no test here can show

- **A live panel, gateway or Telegram.** The fakes are written from documentation. A change to a connector or a gateway is
  tried on a real one before anyone relies on it — say in the pull request whether it was.
- **MySQL and MariaDB.** The suite runs on SQLite, which has no row locks, no deadlocks and looser column types. What
  two processes really do to one row, and an upgrade on a full database, have to be tried on a throwaway database of
  your own (never a shop's). Only an import's database source has a test for it, run when `AMOBOT_TEST_MYSQL` names one.
  The rules that hold a payment on a blockchain to once were tried so for 0.15.0, on MariaDB 10.11 with processes racing
  each other. They held, and the trial found two faults the suite passes over: two writes that waited for each other,
  and a JSON update MariaDB refuses ([Database](Database.md#what-the-schema-must-keep)). `Unit\Database\JsonKeysTest`
  now stands for the second, by reading the SQL made for MySQL. Both cures were then tried there again and hold: no
  deadlock in 6,000 forced rounds, every kind of value written and read back, and `LateCoinPaymentTest` and
  `TronChainPaymentsTest` passing in full. The JSON statement has not been run on a real MySQL 8.
- **How a screen looks.** No test draws a page: look at it.
- **A few things on Windows** — file permissions, links, a web server's PHP — are skipped there; CI runs on Linux. Read the
  skipped count: a skipped test proves nothing.

## The panels

`pnpm test` runs the panels' Vitest suite (happy-dom). It covers the pure logic in `src/lib` — its functions and hooks:
the API client, failures, formatting and Jalali dates, the settings search, the list and form hooks —, each test beside
what it tests as `*.test.ts[x]`. No component or page rendering tests are kept: a screen — the panels' and the mini
app's — is checked by looking at the page (`pnpm dev`; the mini app in the panel's
[«پیش‌نمایش»](Mini-App.md#preview)).

Every test gets a fake server in place of `fetch` (`src/test/server`: `server().on(method, path, answer)`, `hold()`,
`sent()`). A request no route answers fails the test, and so does one the API description does not take, a query parameter
it does not name included (`src/test/contract`). `src/test/render` has `providers()`, the query client and the router a
hook stands on, and `until()`; `src/test/rows` makes a whole API row, and time is faked — nothing waits for real.
[Internals: panels](Internals-Panels.md) has more.

## CI

Every push to `main` and every pull request to it runs on GitHub Actions (`.github/workflows/ci.yml`): `composer check`
and the documentation's check on PHP 8.3, 8.4 and 8.5 — every version a shop may run, each held to the whole suite —,
and the panels' `pnpm check` and a production build. The run of a push to `main` that passed them all goes on, in that
same run, to release the commit when it is a version's ([Releasing](Releasing.md#publishing-it)); a pull request's run
ends with the checks.

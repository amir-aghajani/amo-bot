[فارسی](fa/Database.md)

# Database

The shop keeps everything in one database: MySQL or MariaDB on a live shop, SQLite for the test suite and a
developer's machine. This page covers the schema, how an installed shop's database follows a new release, the rules
the tables keep, and the database drivers. How a row is moved safely between states is on
[Conventions](Conventions.md#only-once).

## How it is wired

Eloquent (`illuminate/database`) runs outside Laravel. `Core\Database\DatabaseManager::boot()` hands it the
connection of the driver `DB_CONNECTION` names (`Core\Database\Drivers`), lazily: nothing talks to the database until
the first query. The connection speaks UTC whatever the server's zone, so a stored moment means the same everywhere;
the shop's zone (`APP_TIMEZONE`) is applied only where a time is shown.

A relation lazy-loaded row by row off a list is a bug: the test suite throws on it, a live shop logs it once per
relation and still loads the rows (`Model::preventLazyLoading()`). `tests/Feature/ListQueriesTest` reads every list
with a few rows and with many and fails when the second asks more queries.

## The schema

`database/schema.php` is the database: every table as a `Blueprint` closure, in the order they are made (a foreign key
only points at a table above it; `change_versions` first, so the feed counts the first rows too), and the rows a new shop
starts with (the main bot, its wallet and outside payment methods, the default tutorials). **Its comments say what every
table is for and what each column that is not plain holds**: read them before you add one. This page does not repeat them.

`Core\Database\Schema` applies it:

- `create()` makes the tables a database lacks — the web installer's tables step and the test suite.
- `rebuild()` — `php bin/console db:rebuild`, a developer's tool — makes every table again after an edit of the schema,
  copying the rows back by column name. A new column takes its default (so a `NOT NULL` one needs one); a dropped
  column goes with its values. A row the new shape will not take stops the rebuild with the database's error, the old
  rows waiting in `<table>__old`; the next rebuild, once the schema is fixed, finishes it. Stop the bot first.

## Changing a table

1. Edit `database/schema.php` — with the comment that says what the change is for — and run
   `php bin/console db:rebuild --force` on your own database.
2. Add the same change to `database/upgrades/<the next version>.php` (create it if the release has none yet), by
   [the rules below](#upgrades).
3. A column that points at a customer joins `AccountMerger::REFERENCES`, so a merge of two accounts carries it
   (`AccountMergerReferencesTest` fails until it does; it knows one without a foreign key by its name).
4. A new table joins one of `Backups\BackupTables`' kinds — a shop's own, a shop's by its parent, the owner's, or what is
   true only now —, and a foreign key between a shop's rows and the owner's its `OWNERS_REFERENCES` or
   `SHOP_REFERENCES`, so backups hold it rightly (`BackupTablesTest` fails until they do;
   [Architecture](Architecture.md#backups)).
5. Run `vendor/bin/phpunit tests/Unit/Database tests/Unit/Accounts tests/Feature/Backups`.

## Upgrades

An installed shop never runs `db:rebuild`. **Every change of `database/schema.php` ships the same change as an upgrade**
for the databases of the release before: `database/upgrades/<version>.php`, named by the version it brings the database
to. The file returns `static function (Builder $schema, Connection $db): void` — Laravel's schema builder and the shop's
connection — and does what the release's edit of `schema.php` did, with any data the change needs moved. Its rules:

- **It uses nothing of the app's code**, which changes from release to release while an upgrade must keep working on all
  the later ones.
- **It can be run again after it stopped half-way.** MySQL changes a table outside any transaction, so a run that died (a
  time limit, a killed request) or failed on one statement leaves part of the work done. Every step therefore asks first
  and adds one thing: `hasTable()`, `hasColumn()`, `hasIndex()`, `getForeignKeys()` — and changes a column (`->change()`)
  only while `getColumns()` shows it as it was, as `0.4.0.php` does.
- **A table is made with its columns alone, then its indexes, then its foreign keys**, each guarded on its own: Laravel
  issues them as separate statements on MySQL, so guarding the table alone would leave an index missing for ever.
  Indexes come before foreign keys because MySQL gives a foreign key without a usable index an index of its own.
- **An added column has a default or is null**, since the rows there have none, and stands `after()` the one it follows
  in `schema.php`.
- **An index that replaces another is made before the old one is dropped.** A column is dropped last of all: the code of
  the release before still writes it, and is what the shop runs again when a step fails.
- **A data step is safe to repeat**, half-way and months later: it writes only what is not there yet, or computes it from a
  column that is still there, a few hundred rows a statement. Where the rows cannot say whether they are from before it —
  a rule its owner may have chosen since, an error kept since — the step runs only while the database shows it is: before
  the upgrade's last column is added (`0.4.0.php`) or its last one dropped (`0.2.0.php`, `0.13.0.php`), or while a mark
  the upgrade leaves in `settings` is there (`0.11.1.php`). Never by the first column it adds, which a run cut short has
  added already. A restore runs the upgrades since its file on today's tables, beside other shops' rows: a step that must
  reach the file's rows tells them by the rows themselves.
- **Every try gets further than the last one**, or a host that cuts each request at the same place never lets a large
  shop open again. A step that walks a table finds what is left by its query, never from the first row anew; what
  belongs together (an order's place and its customer's) is written in one transaction; and a batch ends well within half
  a minute on a slow disk. After each piece of work that is kept — a table, a column, an index, a committed batch — the
  upgrade calls its third argument, `?Closure $rest = null`, with how far it is in percent where it knows: the run may
  end there and go on in the next request. Without the argument it is never stopped, only cut (0.12.1's updater passes
  none). `UpgradesTest` leaves `0.13.0.php` at each of its rests in turn and holds the end to a whole run's.
- **One that moves data from a column to another raises `BackupTables::OLDEST_RESTORABLE`** to its version: a restore cuts
  a file's rows to today's columns before the upgrades run, so a backup made before it would lose that data
  ([Backups](Backups.md)).

`0.2.0.php` is the plainest model — small guarded helpers and a section a feature —, `0.13.0.php` the fullest: tables,
indexes replaced, and data filled in. Each file's opening comment says what its release brings.

### How they run

`Core\Database\Upgrades` runs, in version order, the upgrades newer than the version the database is at and not newer
than the code's. The database's version lives in the installation lock (`storage/installed.lock`, `Core\Installation`):
the installer writes the code's version, and the version moves after each upgrade, so a failed upgrade is where the
next try starts — the failure (`UpgradeFailedException`) names it, and the ones before it stand. A PHP file in
`database/upgrades/` that no version names (`<major>.<minor>.<patch>.php`) stops the run, and so does one that returns
no closure: an upgrade that would never run is a mistake, not something to skip.

The owner's panel runs them as it installs a release ([Upgrading](Upgrading.md#from-the-panel)). When a release's files
were put in place by hand, the panel's update screen shows an update under way, and its «ادامه به‌روزرسانی» runs the
upgrades alone ([Upgrading](Upgrading.md#by-hand)). A fresh install makes `schema.php`'s tables as they stand and runs
none.

A request works at the upgrades for about 15 seconds (less where PHP's own limit is short), then stops at the next rest
and answers that the run is still at `install`; the screen asks again at once, so a large shop is brought along in
several requests with nobody pressing anything. From the bot they are run to their end in one: the bot is held with the
shop, so no second tap would reach it. The restore of an older backup runs them whole too.

**The installer makes the tables the same way**: as many a request as it has time for, and the one an earlier request
was cut short in is finished first — MySQL gets a table, then each of its keys, as statements of their own.
`Schema::isWhole()` is what "the tables are there" means: each with its indexes and foreign keys. Only an empty table is
finished so; one with a row in it is a shop's, whose keys are its upgrades' to add.

**While the database is behind the code, the shop is held** (`Installation::isBehind()`), however long the upgrades take
and whatever cuts them short: `Updates\Http\UpdatingMiddleware`, around every route, answers a 503 that the shop is
updating; the scheduler, `bot:poll` and `import:run` do nothing — nor before the shop is installed; a `bot:poll` running
since before the files were replaced ends once it sees them. What the payment gateways send meanwhile is kept
(`Updates\HeldRequests`: encrypted files under `storage/held-requests/`, bounded, a callback only with its payment's
secret) and handed to the same controllers by the first scheduler run after (`Updates\Tasks\HearHeldRequestsTask`), and
the hours a payment is asked about leave the hold out (`Core\Scheduling\HeldTime`). Only a route that says
`UpdatingMiddleware::ANSWERS_BEHIND` answers — `/health`, `/api/app`, the owner's sign-in, the update screen —, and what
it runs must work on the database of any older version (`tests/Feature/Updates/ShopHeldTest` signs in and upgrades on
0.12.1's). While the files themselves are swapped, `public/index.php` answers before the app is loaded, by a flag
(`Updates\Maintenance`) that holds for two minutes; every statement an upgrade sends renews it, so an upgrade's file has
nothing to do for it. So a working copy whose `Application::VERSION` was raised is held too, until its database is
brought along.

**Where the lock is no help, the tables say the version** (`Core\Database\DatabaseVersion`): missing (the installer, on a
database that is a shop's already), unreadable (the update screen says what to write; nothing is guessed), or saying more
than the database has (the update screen looks each time it is opened, and moves the lock back). Each upgrade is known by
what it adds last, listed in `DatabaseVersion::SIGNS`: a new upgrade adds its line there, and
`tests/Unit/Database/DatabaseVersionTest` fails until it does.

### What holds them

`tests/Unit/Database/UpgradesTest` installs the first release's database (`tests/Fixtures/schema-0.1.0.php`, kept exactly
as it shipped — never edit it), runs every upgrade on it twice, and again after a simulated half-way stop, and requires
the result to equal a fresh install of `schema.php` table by table: columns with their types and their order as MySQL has
them (`tests/Support/MySqlTypesGrammar`), indexes and foreign keys. A schema change without its upgrade, an upgrade that
cannot run twice, or one named by a version newer than the code's (`Application::VERSION`) fails it; so do the data steps
each upgrade has a case for. It also runs each upgrade again on a shop at the code's version that has lived with it
(`livedShop()`), where no row may change: a new data step adds there the rows it could mistake for older ones.

### What 0.13.0 changed

`database/upgrades/0.13.0.php` brings a 0.12.1 database to 0.13.0. Every column it adds is null or at the default that
keeps things as they were, and every table but `grant_shares` is made empty:

| For | Tables | Columns |
|---|---|---|
| Renewals that replace those ahead, or move the service to another plan | | `orders`: `replaces_seen`, `sending`, `plan_was`, `replaced_by` |
| Where a plan is sold | | `plans`: `for_purchase`, `for_renewal` |
| «نرخ ارز», and prices in a currency | `exchange_rates`, `exchange_rate_history` | `plans`: `price_currency`, `base_prices`, `fixed_prices`, `priced_rate`, `priced_step`; `orders.priced`; `payments`: `currency`, `currency_amount`, `currency_rate`, `worth` |
| «پرداخت به ازای مصرف» | `usage_charges` | `plans`: `billing`, `gb_price`; `subscriptions`: `metered` and ten `meter_*` |
| «هدیه همراه خرید» | `gift_offers`, `gift_items`, `order_gifts` | `orders`: `gift_picks`, `gifts_key`; `discount_codes`: `user_id`, `not_user_id`, `gifted` |
| Requests done once | `keyed_requests` | `gift_codes.request_key` |
| Gifts of days and traffic on their way to a panel | `kept_gifts` | |
| The services of a grant, each named once | `grant_shares` | `grant_parts.moved` |
| A move to another server cut short | | `subscriptions.moving` |
| The service a bulk move has in hand | | `server_migrations.carrying` |
| Which purchase was paid first | | `orders.paid_turn`, `users.last_paid_turn` |
| Forms never saved over someone else's change | | `users.agency_saved_at`, `bots.hidden_saved_at` |
| A broadcast whose worker died | | `broadcasts`: `sending_to`, `interrupted` |
| One receipt picture sent twice | | `payments.receipt_digest` |

Of the rows that were there it changes these alone:

- the purchases paid already get their `paid_turn` from their payments' first `paid_at`, and each customer the largest of
  theirs as `last_paid_turn`, 500 orders and their customers a transaction;
- `servers.last_error` (with `last_checked_at`) and `migration_leftovers.last_error` are emptied: what a panel said as it
  failed may hold its server's token in the clear. A server reads as not asked yet until its next contact. A run on a
  database already past 0.13.0 leaves them, and the restore of a whole installation's older backup empties the file's own;
- a grant under way goes on: its services are written into `grant_shares`, those its parts' cursors
  (`grant_parts.last_subscription_id`) had come to as reached, and the cursors are dropped. In a restored backup made
  before 0.13.0 the cursors are gone already, so such a grant is stopped («لغوشده») rather than begun again.

Four indexes give way to ones that also hold what is summed today — `payments_worth_index`, `payments_day_index`,
`orders_tally_index`, `orders_day_index` — and one of the agents' traffic to `traffic_transactions_balance_index`;
`payments` gets one by `payment_method_id`, `reference`, which a gateway's webhook finds its payment by.

Every table is then held to `schema.php` and given each index, unique key and foreign key it lacks: the installer of
0.12.1 and before took a table it was cut short in for whole, so a shop may have lived without the wallet's request key.
A key that rows already break is left out — a run that failed on it would keep the shop closed —, and written down in
the main shop's `settings` (`upgrade.missing_keys`) with how many rows stand in its way. `Updates\MissingKeys` says it on
the update screen for as long as the key is missing, and once in «خطاها»
([When something went wrong](Upgrading.md#when-something-went-wrong)). `DatabaseVersion::SIGNS` names no key, so such a
shop is not taken for one short of its lock. Last, `loyalty_tiers.sort`, which nothing read, is dropped.

### What 0.15.0 changed

`database/upgrades/0.15.0.php` brings a 0.14.0 database, whose tables are 0.13.0's, to 0.15.0: three new, empty tables
for the payments made straight on a blockchain — `chain_wallets`, `chain_transfers` and `chain_asks`
([below](#payments-straight-on-a-blockchain)). No row of the shop changes, and no column of another table: what such a
payment asks is in the `payments` columns every currency uses and in its `invoice`. It takes 16 steps, every one guarded
on its own: one table after another, each with its unique keys, its indexes and its foreign key before the next is made,
and last of all the column `chain_asks.looked`, by which `DatabaseVersion::SIGNS` knows the version — so a database read
as this version has every key that a transfer, or an amount, is one payment's by. A backup made before 0.15.0 is
restored as it was.

### What 0.15.1 changed

`database/upgrades/0.15.1.php` brings a 0.15.0 database to 0.15.1, for a server closed to purchases or renewals and for
services stopped with their server ([how a freeze works](Internals-Services.md#freezing-a-servers-services)):

| Table | Columns |
|---|---|
| `servers` | `sales_closed_at`, `renewals_closed_at`, `renewals_opened_at`, `frozen_at`, `freeze_reason`, `freeze_notify`, `freeze_failure` |
| `subscriptions` | `frozen_at`, `frozen_off`, `freezes`, `freeze_told_at` (indexed), `freeze_tried_at` |

Every column is empty or off, so no server is closed, no service stopped and no row changes. It takes 13 steps, each
guarded on its own; last of all `subscriptions.freeze_tried_at`, by which `DatabaseVersion::SIGNS` knows the version. A
backup made before 0.15.1 holds none of them: restored, each server and its services stay stopped and closed, or not, as
they are now ([restoring](Architecture.md#backups)).

**`starts_at`, `expires_at` and `period_ends_at` of a frozen service are as they were at its `frozen_at`.** A report that
reads them by SQL adds the time since; the model does it by itself.

## What the schema must keep

What every supported database takes, measured on MySQL and MariaDB. `tests/Unit/Database/SchemaTest` holds
`schema.php` to each, on SQLite:

- a foreign key points only at a table made before it;
- a key name fits MySQL's 64 characters after the longest table prefix (`MySqlDriver::PREFIX_MAX`, 16) — a long one gets
  a name of its own, like `payments_worth_index`;
- an indexed string is at most 191 characters (767 bytes of utf8mb4 — MySQL 5.7 makes COMPACT tables);
- no cascading foreign key on a column a stored generated column is computed from (MySQL refuses it; MariaDB does not);
- whatever copies rows whole asks `Schema::writable()` for a table's columns: a generated one takes no value;
- every timestamp that may not be null has a default.

**A key of a JSON column is written alone by `Core\Database\JsonKeys::write()`** when its value may be a list or a map,
or the column may hold nothing. Laravel's own `column->key` update writes a list as `cast(? as json)`, which MariaDB
does not know (error 1064), and on a column that is null or `[]` MySQL and MariaDB keep none of it; SQLite takes both,
so the suite is green. The marks `Services\OnlinePayments` writes on a payment's `invoice` go through it, and
`tests/Unit/Database/JsonKeysTest` compiles them for MySQL. On MariaDB 10.11 every kind of value was written so and read
back, by two processes at once too; on a real MySQL 8 the statement has not been run. A plain number or a yes on a column that holds an object may
go Laravel's way.

## Kinds of data

- **Time** is UTC in every column. `Support\LocalTime` turns it into the shop's zone for display; a query never gets a
  Carbon in another zone (bindings are written in the value's own zone): `->utc()` first. The columns are `TIMESTAMP`s,
  which end in 2038 ([below](#time-and-the-2038-bound)).
- **An order is not a time.** `orders.paid_turn` looks like one — microseconds since 1970 — but says only which of a
  customer's purchases was paid first ([Internals: commerce](Internals-Commerce.md#which-purchase-was-the-first)).
- **Money** is Toman in `decimal(14,2)` strings, handled through `Support\Money` (bcmath), never floats. A rate, and an
  amount in another currency, is decimal text in a `varchar` (`"295699"`, `"0.00012000"`), never a `decimal` column —
  SQLite keeps those as floats —, compared and shown exactly as written (`Rates\Support\Decimal`). The Toman columns stay
  what every reader uses: a price or a payment in a currency keeps its own figures beside them
  ([Internals: commerce](Internals-Commerce.md#prices-in-another-currency)).
- **Traffic** is bytes in an integer column; admins type gigabytes (`Support\Traffic`).
- **Balances** are ledgers: a wallet (`wallet_transactions`) and an agent's traffic (`traffic_transactions`) keep a line
  per change with `balance_after`, and the last line is the balance — nothing else stores it (`Core\Database\Ledger`).
  A money write is tried again when MySQL aborts it for a deadlock ([Internals: commerce](Internals-Commerce.md#ledgers)).
- **What was agreed is kept with the order**, never read again off the plan or the offer it came from: its price and
  discounts, what it delivered, the gifts it was promised (`order_gifts`), the renewals it replaces. A plan, an offer or a
  rate changed since changes no order made.
- **States** (`orders.status`, `payments.status` …) are one column each, moved by compare-and-swap, and rows worked
  through over time carry a lease (`lease_token`, `leased_until`) — see [Conventions](Conventions.md#only-once).
- **Request keys.** A request sent again under the same `Idempotency-Key` is answered by what the first one wrote, never
  done twice. The key is kept in one of three places:
  - `request_keys`: the website's orders, kept a week;
  - `request_key` on the row the request made, unique with its owner (null without a key): a balance transfer, support's
    wallet line, an agent's traffic line, a ticket's message; and on a batch's gift codes, not unique, since a batch is
    many rows;
  - `keyed_requests` (`Core\Database\KeyedRequests`): every other — a service extended, a message or a reminder to a
    customer, a grant, a batch of gift codes, an offer of gifts, a wheel's slice, a sale, a cashback rule, a ticket
    opened, a review. The key is unique in its shop with the customer who sent it (0 for support or a guest), beside a
    digest of what was asked, whether it is `doing`, `done` or `unsure`, and what it came to; kept a week, in no backup.
- **What is on its way out** is written down before it goes, so a process that dies in between leaves a trace: a change of
  a service, or the client a sale is about to make, on its order (`orders.sending`), a gift of days or traffic and every
  prize of the wheel and the draw — and a free test's client, as kind `test` with `subscription_id` 0 — in `kept_gifts`,
  whose rows no backup holds and a restore empties ([Internals: services](Internals-Services.md#gifts-on-their-way)). A
  queued period being begun is kept there too, as kind `period`, one a service: whether its counters were emptied
  already.
- **Shops**: every row of a shop carries `bot_id` and its model the `BelongsToBot` scope; servers, grants, the exchange
  rates, the agency's tables and what is kept of [the blockchains](#payments-straight-on-a-blockchain) belong to the
  installation as a whole — see [Architecture](Architecture.md#many-bots-one-database).
- **Secrets** (panel passwords, bot tokens, TOTP secrets, a website's captcha settings, a service's own username and
  password) are encrypted at rest under `APP_KEY` — by the `Encrypted` and `EncryptedArray` casts, an import's connections
  and a service's credentials by the code that owns them —; a value that no longer decrypts reads as empty and is logged.
  What only proves its holder — a customer session's bearer token, the mini app's fingerprint secret for a session — is
  kept as its sha256 alone (`customer_sessions.token_hash`, `biometric_hash`), hidden from the model's arrays.
- **Settings** a panel changes live in the `settings` table, a JSON value per key and bot (`Settings\Services\Settings`);
  the installation's own configuration is `config.php`, never the database ([Configuration](Configuration.md)). What a
  server's connector keeps of its own is `servers.meta`, JSON too.
- **Rows written outside AmoBot** — imported, or added by hand in phpMyAdmin — may lack what AmoBot always writes: a
  row's `created_at` and `updated_at` (the columns allow null), a required channel's handle and invite link. The shop
  shows such a row all the same: its times null in the API — «—» in the panels and the bot —, and a channel with no way
  in asked of no one. `tests/Feature/RowsWithoutTimesTest` calls every GET operation of the owner's panel and the
  website with every row's times taken away.

### Time and the 2038 bound

The shop's moments are `TIMESTAMP` columns, and MySQL keeps none past 2038-01-19 03:14:07 UTC: in strict mode it refuses
a later one, so the write fails. The shop therefore keeps every moment to `Support\LocalTime::LAST_DAY`, 17 January 2038
(«۲۸ دی ۱۴۱۶») — two days early, so it ends in time on any shop's clock. `LocalTime::last()` is the end of that day on
the shop's clock: the latest moment kept.

- **A moment an owner types** — a sale's or a discount code's window (`DiscountForm`), an agency's end
  (`Agency\DTO\SellingTerms`), a gift code's last day (`GiftCodes`) — is refused past it. `LocalTime::tooLate()` judges
  one, and `LocalTime::tooLateFor($what)` words the refusal under its field
  («تاریخ پایان نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد…»). A form with a new far-future moment uses the same two.
- **A service's end the shop works out** is held too (`Subscriptions\Services\ServiceTerms`). A purchase, a renewal,
  extra time, days given or a prize that would end the service past it is refused in the words of
  `TermTooLongException` — a 422, «تاریخ پایان سرویس نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد؛ مدت کوتاه‌تری انتخاب کنید.» —
  before anything is charged or sent to a panel; a term still waiting for the first connection is judged as if it began
  now. An order is judged again at its delivery, which fails with it for support to refund. Where the shop offers
  rather than asks, it offers less: extra time up to the days left (`ServiceTerms::daysLeft()`), no test on a server
  whose test would end too late, no automatic renewal (the customer is reminded of the service's end instead), and a
  gift to many services skips the ones it would carry past. An agency's end worked out from its term is refused when
  the request is approved.
- **A moment from outside** is kept as `LocalTime::last()`: a deadline a panel reports past it (a long term first
  connected late, a client extended on its panel by hand) when the sync copies it, and the end of a gateway's page.

Moving the columns to `DATETIME` is on the [Roadmap](Roadmap.md).

### Payments straight on a blockchain

Three tables hold what the shops know of the chains ([Drivers](Drivers.md#payments-straight-on-a-blockchain)), written
by `Drivers\Chain\ChainBook` and `WalletReader` (a wallet's lease and its failures) and read by nothing else. They are
the installation's, no shop's: one wallet may serve several methods and shops, and a transfer is nobody's twice.

| Table | A row is | What must hold is a unique key's to say |
|---|---|---|
| `chain_wallets` | one coin at one address of a network: where its next read begins (`cursor`), up to when its list is known whole (`read_to`), before when transfers may be missing (`gap_until`), the reads in a row that came no further, and the lease of the one reader at work | `network`, `coin`, `address`: watched once, whoever's method it is |
| `chain_transfers` | one transfer that came to a wallet: its transaction, its amount, when, its comment if it is one of the shop's, the payment it paid (`payment_id`) and the payment support was told of it for (`held_payment_id`) | `wallet_id`, `transaction`, `units`, `position`: kept once however often it is read, `position` telling apart equal ones of one transaction |
| `chain_asks` | the amount one payment asks there (`units`: the shop's ask, `asked`, and a part of its own below it, `tail`), its comment (`memo`), from when and until when they are its own, and, for each transaction named on it (`looked`), when it was last asked about (`at`), last came to nothing (`nothing`: 0 never, the largest integer for good) and was last unknown to the network (`unknown`) | `wallet_id` with each of `units`, `tail` and `memo`: no two payments' alike; and with `payment_id`, `asked`: one amount a payment however often it is opened |

- **A transfer pays one payment by one conditional update** of `payment_id`, from null: no lock taken before, no count.
  It is written by its row's id, read plainly first (`ChainBook::mark()`, support's mark `held_payment_id` too), so
  every such write locks the row before any index of it: led there by the index a payment moves the row in, two of them
  waited for each other on MariaDB; written so, they did not in 6,000 forced rounds there. It is not tried again here,
  since it may be a part of its caller's transaction; one that gives way all the same is "could not ask", and the next
  ask goes on. The end of an amount (`chain_asks.until`), moved when a payment is opened again, is written by the row's id
  alone for the same reason (`ChainBook::reserve()`).
- **An address and a transaction's id are `binary`** columns, compared by their bytes. MySQL compares text whatever its
  case, and on TON two addresses may differ in nothing else.
- **Amounts are the coin's base units, as digits in a string** (`Drivers\Chain\Units`): on a chain of 18 decimals ten
  dollars are past what an integer column, or PHP, can hold. They are never summed or ordered in SQL.
- **A payment, its shop and its customer are plain numbers, with no foreign key**, on purpose: an amount once shown and
  a transfer once spent stay so when the payment's row is gone. An ask is deleted an hour after its two days (`until`),
  at the wallet's next opening; a transfer that paid nothing after 180 days; one that paid never.
- **`opened_at`, `until`, `made_at`, `read_to` and `gap_until` are on the network's clock**, not the server's;
  `read_at`, `failing_from`, `failed_at` and the lease are on the server's.
- **Backups**: the three are `BackupTables::OWNER`. A whole installation's backup holds them and its restore puts them
  back with the payments. One shop's holds none, and its restore leaves them as they are, so what a transfer paid since
  stays spent; a payment number the restore gives out again drops the ask kept under it for the payment before
  (`ChainBook::releaseReused()`).
- **A merge of two accounts** moves `chain_asks.user_id` to the survivor (`AccountMerger::REFERENCES`): both accounts'
  unpaid amounts count against the most one customer may hold.

## Indexes

An index answers a query that was measured — with `EXPLAIN` on a shop of 50,000 customers and 150,000 orders — and the
comment above it in `schema.php` names that query. The shop's column comes first where the shop scope reads; a tally's
columns go at the end so it is counted from the index alone (`orders`: status, type, amount, refunded amount —
`tests/Feature/IndexedReadsTest` holds the payments' and the orders' sums to that); a foreign key needs no
index of its own once another index starts with its column. Searches are `LIKE '%…%'`, which no index helps, so a list
runs one search on the table searched and narrows itself by the ids it found (`Core\Database\Page::matches()`) — past 200
of them, by a subquery the database reads once: MySQL and MariaDB would merge a plain one into the list, and may then look
the searched row up for each of the list's.

## Database drivers

A database is a driver of the [driver kernel](Drivers.md): `Core\Database\Drivers\DatabaseDriver` is everything the app
asks of one — its form of connection settings, its PHP extensions, its connection, a probe (connect briefly, check the
version, count the tables), the SQL of a UTC column's local day for the dashboard, and the names a rebuild must drop.
No code outside a driver names a database.

- **MySQL / MariaDB** (`MySqlDriver`, offered by the installer): MySQL 5.7.8 or MariaDB 10.3 at least. The connection is
  utf8mb4, strict, UTC, and asks MySQL to report the rows an `UPDATE` *matched* rather than changed, so a
  compare-and-swap that writes what is already there still knows it won.
- **SQLite** (`SqliteDriver`, not offered): the test suite runs on it in memory, and a developer may use a file. It is
  not offered for a shop: PHP before 8.4 cannot begin the `IMMEDIATE` transactions that keep the bot, the panel and the
  cron from failing each other's writes with `SQLITE_BUSY`, its locking is unsafe on the network filesystems some hosts
  use, and one slow transaction holds every writer.

The installer's database step and «تنظیمات پنل › دیتابیس» (`Settings\Services\DatabaseSettings`) write the settings to
`config.php` only once the driver's probe answers, and a kept password is never sent to another host — not even for a
test. [Drivers](Drivers.md#a-database-driver) says how to add one.

## Where to start

- `database/schema.php`, `database/upgrades/`
- `app/Core/Database/Schema.php`, `Upgrades.php`, `DatabaseManager.php`, `Drivers/`
- `app/Core/Database/Transitions.php`, `Lease.php`, `Ledger.php`, `KeyedRequests.php`, `OpenedRow.php` — the patterns
  every module uses
- `app/Core/Database/Page.php`, `PageRequest.php`, `Sort.php` — paged lists
- `tests/Unit/Database/` — `SchemaTest`, `UpgradesTest` and the drivers' tests

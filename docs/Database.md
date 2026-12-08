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
only points at a table above it), and the rows a new shop starts with (the main bot, the wallet payment method).
`Core\Database\Schema` applies it:

- `create()` makes the tables a database lacks — the web installer's tables step and the test suite.
- `rebuild()` — `php bin/console db:rebuild`, a developer's tool — makes every table again after an edit of the schema,
  copying the rows back by column name. A new column takes its default (so a `NOT NULL` one needs one); a dropped
  column goes with its values. A row the new shape will not take stops the rebuild with the database's error, the old
  rows waiting in `<table>__old`; the next rebuild, once the schema is fixed, finishes it. Stop the bot first.

The comments in `schema.php` say what each table is for; read them before adding a column.

## Upgrades

An installed shop never runs `db:rebuild`. From the first release (0.1.0) on, **every change of `database/schema.php`
ships the same change as an upgrade** for the databases of the release before: `database/upgrades/<version>.php`, named
by the version it brings the database to.

An upgrade file:

- returns `static function (Builder $schema, Connection $db): void` — Laravel's schema builder and the shop's
  connection, and nothing of the app's code, which changes from release to release while an upgrade must keep working
  on all the later ones;
- does what the release's edit of `schema.php` did: a column added (with a default, or nullable — the rows there have
  none), a table, an index, a foreign key, and any data the change needs moved (a setting carried over, days turned into
  hours);
- **can be run again after it stopped half-way.** MySQL changes a table outside any transaction, so a run that died
  (a time limit, a killed request) or failed on one statement leaves part of the work done. Every step therefore asks
  first and adds one thing: `hasTable()`, `hasColumn()`, `hasIndex()`, and `getForeignKeys()` for a foreign key — and
  changes a column (`->change()`) only while `getColumns()` shows it as it was, as `0.4.0.php` makes `given_hours`
  signed on MySQL and MariaDB (SQLite keeps no sign: nothing to change there). Make a table with its columns alone,
  then add its indexes, then its foreign keys, each guarded on its own — Laravel issues them as separate statements on
  MySQL, so guarding the table alone would leave an index missing forever. Indexes come
  before foreign keys because MySQL gives a foreign key without a usable index an index of its own. A data step must be
  safe to repeat: copy only what is not there yet, compute from a column that is still there. An upgrade that moves data
  from one column to another also raises `BackupTables::OLDEST_RESTORABLE` to its version: a restore cuts a file's rows
  to today's columns before the upgrades run, so a backup made before it would lose that data ([Backups](Backups.md)).
  `database/upgrades/0.2.0.php` is the model: four small guarded helpers and a section per feature. Each file's
  comment says what its release brings — `0.8.0.php`, for one, the shops' Telegram mini apps (`mini_apps`, one row a
  bot, with its own store key), six nullable columns — a session's fingerprint secret
  (`customer_sessions.biometric_hash`), a plan's label (`plans.badge`), the premium emoji of a plan's and a category's
  name (`plans.emoji_id`, `plan_categories.emoji_id`), a customer's own name for a service (`subscriptions.label`) and
  when support last read a ticket (`tickets.support_read_at`) —, a seventh column, a website's switch for sign-in by
  SMS (`websites.phone_login`, a boolean false by default), and the index a sign-in by SMS finds a customer's mobile by
  (`users`: `bot_id`, `phone`), each added only while it is missing; `0.9.0.php` the four tables of «انتقال از ربات
  دیگر» (`imports`, `import_rows`, `import_links`, `import_problems`) — each made as `schema.php` makes it while the
  database lacks it, then each of its indexes and foreign keys added again if a run stopped before MySQL got to it, as
  `0.8.0.php` does for `mini_apps` —, the table of «تایید خودکار واریز»'s bank SMS (`deposits`), made the same way, and
  two columns of `users`: a nullable `bought_elsewhere_at`, when an import learned a customer had bought in the bot the
  shop came from, and `phone_exempt` (a boolean false by default), a customer support excused from the phone rule.

`Core\Database\Upgrades` runs, in version order, the upgrades newer than the version the database is at and not newer
than the code's. The database's version lives in the installation lock (`storage/installed.lock`, `Core\Installation`):
the installer writes the code's version, and the version moves after each upgrade, so a failed upgrade is where the
next try starts — the failure (`UpgradeFailedException`) names it, and the ones before it stand. A PHP file in
`database/upgrades/` that no version names (`<major>.<minor>.<patch>.php`) stops the run, and so does one that returns
no closure: an upgrade that would never run is a mistake, not something to skip. The owner's panel runs them as it
installs a release ([Upgrading](Upgrading.md#from-the-panel)). When a release's files were put in place by hand, the
panel's update screen shows an update under way, and its «ادامه به‌روزرسانی» runs the upgrades alone
([Upgrading](Upgrading.md#by-hand)). A fresh install makes `schema.php`'s tables as they stand and runs none.

`tests/Unit/Database/UpgradesTest` holds the rule. It installs the first release's database
(`tests/Fixtures/schema-0.1.0.php`, kept exactly as it shipped — never edit it), runs every upgrade on it twice, and
again after a simulated half-way stop, and requires the result to equal a fresh install of `schema.php` table by table:
columns, indexes and foreign keys. A schema change without its upgrade, an upgrade that cannot run twice, or one named
by a version newer than the code's (`Application::VERSION`) fails it; so do the data steps each upgrade has a case for.

To change a table:

1. Edit `database/schema.php` and run `php bin/console db:rebuild --force` on your own database.
2. Add the same change to `database/upgrades/<the next version>.php` (create it if the release has none yet).
3. A column that points at `users` joins `AccountMerger::REFERENCES`, so a merge of two accounts carries it
   (`AccountMergerReferencesTest` fails until it does).
4. A new table joins one of `Backups\BackupTables`' kinds, and a foreign key between a shop's rows and the owner's its
   `OWNERS_REFERENCES` or `SHOP_REFERENCES`, so backups hold it rightly (`BackupTablesTest` fails until they do;
   [Architecture](Architecture.md#backups)).
5. Run `vendor/bin/phpunit tests/Unit/Database tests/Feature/Backups`.

## What the schema must keep

`tests/Unit/Database/SchemaTest` holds `schema.php` to what every supported database takes, on SQLite in the suite but
measured on MySQL and MariaDB:

- a foreign key points only at a table made before it;
- a key name fits MySQL's 64 characters after the longest table prefix (`MySqlDriver::PREFIX_MAX`, 16) — a long one gets
  a name of its own, like `payments_takings_index`;
- an indexed string is at most 191 characters (767 bytes of utf8mb4 — MySQL 5.7 makes COMPACT tables);
- no cascading foreign key on a column a stored generated column is computed from (MySQL refuses it; MariaDB does not);
- every timestamp that may not be null has a default.

## Kinds of data

- **Time** is UTC in every column. `Support\LocalTime` turns it into the shop's zone for display; a query never gets a
  Carbon in another zone (bindings are written in the value's own zone): `->utc()` first. The columns are `TIMESTAMP`s,
  which end in 2038 ([below](#time-and-the-2038-bound)).
- **Money** is Toman in `decimal(14,2)` strings, handled through `Support\Money` (bcmath), never floats.
- **Traffic** is bytes in an integer column; admins type gigabytes (`Support\Traffic`).
- **Balances** are ledgers: a wallet (`wallet_transactions`) and an agent's traffic (`traffic_transactions`) keep a line
  per change with `balance_after`, and the last line is the balance — nothing else stores it (`Core\Database\Ledger`).
  A money write is tried again when MySQL aborts it for a deadlock ([Internals-Commerce](Internals-Commerce.md#ledgers)).
- **A request sent again** under the same `Idempotency-Key` is answered by what the first one wrote, never done twice:
  the website's orders through `request_keys` (kept a week), a balance transfer through its row's `request_key`, and —
  since 0.7.0 (`database/upgrades/0.7.0.php`) — support's wallet credit or debit, an agent's traffic adjustment and a
  ticket's answer through the `request_key` of the ledger line or the message they wrote. Each `request_key` is unique
  with its owner (the customer, the sender, the shop, the ticket); a row written without a key holds null, which any
  number of rows may share.
- **States** (`orders.status`, `payments.status` …) are one column each, moved by compare-and-swap, and rows worked
  through over time carry a lease (`lease_token`, `leased_until`) — see [Conventions](Conventions.md#only-once).
- **Shops**: every row of a shop carries `bot_id` and its model the `BelongsToBot` scope; servers, grants and the
  agency's tables belong to the installation as a whole — see [Architecture](Architecture.md#many-bots-one-database).
- **Secrets** (panel passwords, bot tokens, TOTP secrets, a website's captcha settings) are encrypted at rest by the
  `Encrypted` and `EncryptedArray` casts under `APP_KEY`; a value that no longer decrypts reads as empty and is logged.
  What only proves its holder — a customer session's bearer token, the mini app's fingerprint secret for a session — is
  kept as its sha256 alone (`customer_sessions.token_hash`, `biometric_hash`), hidden from the model's arrays. A
  customer's username and password for a service (`subscriptions.credentials`, since 0.12.1) are JSON encrypted the same
  way, read through `Subscription::credentials()` as a `Credentials` (null when none, or none decrypts), hidden from the
  model's arrays and kept by `ServiceCredentials::keep()` alone (a move empties it first, the previous panel's never
  kept).
- **Fixed packages** a panel sells (a «پنل سفارشی» that sells packages, since 0.12.1) are its `server_inbounds` rows,
  each package's terms in `package_bytes` (0 unlimited), `package_days` (0 never ends), `package_ip_limit` (0 none) and
  `package_price` (the panel's own words, 64 characters at most) — all null on every other panel. The shop's credit
  there is no column: the sync keeps it in `servers.meta.panel_balance` (`{available, blocked, read_at}`), which a
  panel's client ignores when it decides whether its connection changed.
- **Another bot's data** («انتقال از ربات دیگر», [Architecture](Architecture.md#imports)) is four tables: `imports` —
  an import: the bot it is from (`migrator`), how its data came (`source`), its `phase`, how far its reading got
  (`reading`) and the tables it found (`schema`), the survey, the owner's `choices`, its `stage` and `cursor`, its
  tally (`counts`) and why it failed (`error`) —; `import_rows` — its staged copy of the other bot's rows, each a JSON
  object of strings and nulls, the rows' ids their order, deleted as the import ends —; `import_links` — what imports
  brought, each thing by its kind and the other bot's own key and the row it became (unique by shop, migrator, kind and
  key; a key of anything but lower-case Latin letters, digits and a few marks, or too long, kept as `sha256:` and its
  hash, so the collation never takes two keys for one), kept for good so a later import brings nothing twice —; and `import_problems` — what an import could not bring,
  and why, for its report. An import's database connection (`connection`) and its panels' (`panels`) are encrypted with
  `APP_KEY` by the import itself (`Core\Security\Encrypter`): the connection until its reading ends, the panels' — and
  the secrets of its staged rows — until it ends. A customer an import learned had bought in the other bot carries
  `users.bought_elsewhere_at` (`User::boughtElsewhere()`): no newcomer here, whatever they bought in the shop.
- **The bank's deposit SMS** («تایید خودکار واریز», [Payment methods](Payment-Methods.md#confirmed-by-the-banks-sms))
  are `deposits`: each SMS a phone app forwarded, or deposit Rikhtam reported, once — unique by shop, its source
  (`source`: `forapp`, `rikhtam`) and the source's own id for it (`external_id`), so a retry finds it —, with its sum in
  Rial, bank, sender and words (`body`; for Rikhtam, which sends no SMS, a line of its sum, account and time), what came
  of it (`status`, and `note` when it approved nothing) and the card payment it approved (`payment_id`). They are kept
  90 days. The shop's Rikhtam key and what Rikhtam said when its address was registered are settings
  (`deposits.rikhtam_key`, encrypted, and `deposits.rikhtam_hook`).
- **Settings** a panel changes live in the `settings` table, a JSON value per key and bot (`Settings\Services\Settings`);
  the installation's own configuration is `config.php`, never the database ([Configuration](Configuration.md)).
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

## Indexes

An index answers a query that was measured — with `EXPLAIN` on a shop of 50,000 customers and 150,000 orders — and the
comment above it in `schema.php` names that query. The shop's column comes first where the shop scope reads; a tally's
columns go at the end so it is counted from the index alone (`orders`: status, type, amount); a foreign key needs no
index of its own once another index starts with its column. Searches are `LIKE '%…%'`, which no index helps, so a list
runs one search on the table searched and narrows itself by the ids it found (`Core\Database\Page::matches()`).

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
test. [Drivers](Drivers.md#a-database-driver) says how to add one; PostgreSQL would also need its sequences set after a
rebuild's copy and a case-insensitive search.

## Where to start

- `database/schema.php`, `database/upgrades/`
- `app/Core/Database/Schema.php`, `Upgrades.php`, `DatabaseManager.php`, `Drivers/`
- `app/Core/Database/Transitions.php`, `Lease.php`, `Ledger.php` — the patterns every module uses
- `app/Core/Database/Page.php`, `PageRequest.php`, `Sort.php` — paged lists
- `tests/Unit/Database/` — `SchemaTest`, `UpgradesTest` and the drivers' tests

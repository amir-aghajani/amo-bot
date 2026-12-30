[فارسی](fa/Conventions.md)

# Conventions

How the code is written, so a change reads like the code around it. The checks enforce much of it
([Development](Development.md#the-checks)); this page is the rest, and the reasons.

## Code style

- **PHP**: `declare(strict_types=1)`, PER-CS 2 (`composer fix`), ordered imports. Classes are `final` unless built to be
  extended; constructor promotion and `readonly` where they fit. PHPStan runs at level 6 over all the PHP — the app,
  the tests, the scripts — with a dead-code detector: a method, constant, enum case or property nothing uses fails it,
  and so does one only the tests use. Delete code the moment nothing calls it.
- **Models**: explicit `$fillable` and `$casts`, `@property` docblocks (PHPStan reads them), static query helpers
  (`Plan::active()`, `Order::sold()`) rather than `scopeX` magic, enum cases rather than status strings.
- **TypeScript**: two spaces, no semicolons, Prettier's import and Tailwind class order (`pnpm format`); oxlint with
  warnings as errors; knip finds unused files, exports and dependencies. See [Internals: panels](Internals-Panels.md).
- **Simple over clever.** Plain code beats a layer of indirection; one rule lives in one place, and every way in — the
  bot, the panels, the website — calls it; a helper used once that adds nothing is inlined.

## Comments

The code's comments and this wiki are the only documentation. Every class, interface, trait and enum gets a short
docblock (one to five lines): what it is for, and its key rule if it has one. A public method — and a private one that
is not obvious — gets one too: what it does, what it returns, and only what the code does not show: a race it prevents,
why its steps come in this order, what it refuses. Keep the annotations PHPStan needs (`list<…>`, array shapes,
generics, a meaningful `@throws`); drop `@param` and `@return` lines that repeat the native types.

Inside a long function, a short comment above each step that is not obvious; never a comment per line, never one that
restates the code. Write plain, short English, keep the *why* in one sentence ("Indexes come before foreign keys:
MySQL gives a foreign key without a usable index an index of its own"), and leave out history — what the code did
before belongs to git. Tests get a docblock saying what the class covers, and names that say what they check.

## Reading input

Request input is loosely typed: a JSON number or its text, Persian or Arabic digits, a thousands separator. It is
read in one place, `App\Support\Input`, never by hand:

- `text()` (trimmed; text that is not UTF-8 is a 422 on its field, never a 500 from the database), `line()` (a name, a
  subject: every run of whitespace one space), `lines()` (a message, a note: its line breaks kept, each `\n`),
  `password()` (not trimmed), `secret()` (a blank one keeps the stored secret, `clear_<field>` empties it), `note()`
  (with the one "too long" wording, `Validation::tooLong()`);
- `integer()` / `integerOf()` and `telegramIdOf()` take digits alone, no separator at all: «۱٬۰۰۰» is refused (and a JSON
  `true` is no number: never id 1);
- `wholeOf()` (a whole number an admin types) and `decimal()` / `decimalOf()` (two decimals, GB of traffic) take
  thousands set apart, as `amountOf()` below does: groups of exactly three digits after «,», «٬», «،» or any space, a
  pasted no-break one too — «10,000», «۱۰٬۰۰۰», «۱۰،۰۰۰». A separator anywhere else («۱٬۵», «۵۰،۰۰», «12,5») makes it no
  number: read without the separator, «۱٬۵» would be 15;
- `numbersOf()` splits a typed list on spaces, commas and «،» — here «،» always separates («۱۰۰،۲۰۰» is two numbers), and
  «,» groups thousands only between groups of three digits ("1,5" is 1 and 5). «٬» separates nothing: anywhere but
  between such groups («۱٬۵») it refuses the whole entry. The panels' `wholesOf()` is held to the same cases
  (`tests/Fixtures/number-lists.json`);
- every reader of numbers drops the direction marks a number copied from a message carries (`Text::undirected()`).
  `Persian::latinDigits()` only rewrites characters — «٬» becomes a comma —: never read a number from its text by hand.
  `Persian::letters()` writes an Arabic keyboard's «ي» and «ك» as «ی» and «ک»;
- amounts offered with their prices, typed in the bot (the shop's extras, a plan's): `Admin\Ui\PricedAmounts` —
  «10=30000» or «۱۰ ۴۵۰۰۰», lines or commas between; what reads two ways («10=1,5», «10=45،500», «5 10», «5-10») is asked
  again;
- `amountOf($value, Unit)` — a whole amount of the unit the caller names (`App\Support\Unit`: `Toman`, `Gigabyte`,
  `Day`, `Device`; `amount()` reads a field as Toman). After the number a customer may write that unit's own words —
  Toman («تومان», «تومن», «ت»), GB («گیگ», «گیگابایت»), days («روز»), devices («کاربر», «دستگاه», «نفر») and their
  «…ی» / «…ه» forms («۲۰ گیگی», «۲ نفره») — and, before them, a scale word of that unit (`Unit::scales()`): «هزار»
  for money and GB («۵۰ هزار تومان» is 50,000, «۵ هزار گیگ» 5,000 GB), «میلیون» for money alone; days and devices take
  none. Any other word — «ریال», «ساعت», «50k», another unit's word («۲۰ روز» where GB are read) — is refused, so a
  number is never read in the wrong unit. The bot's steps that await an amount read it through
  `Telegram\Handlers\TypedAmounts`, each in its own unit (`typedUnit()` of `CustomQuantity` and `ExtraKind`).
  `optionalAmountOf()` reads money an admin may leave blank (a bound, a cap): null for none, false for the caller to
  refuse;
- a moment the panels send («2026-03-20T18:00» on the shop's clock): `LocalTime::moment()`, in UTC; one past
  `LocalTime::LAST_DAY` is refused ([Database](Database.md#time-and-the-2038-bound));
- `isBoolean()` and `truthy()` for switches. A switch that is missing or not a boolean is refused
  (`ApiController::switch()`, the `Toggle` field), never read as "off" — but a `Toggle` added to a form saved without it
  (`required: false`, the server form's `link_configs`) keeps what it holds when it is left out;
- a list of ids to reorder: `ApiController::reorderIds()`, which refuses it (422 on `ids`) when it is empty, then when
  it is longer than a reorder takes (`Sorting::MAX_IDS`, 1,000 — before any id is read), then when one is not an id;
- a rating of 1 to 5 stars (a review, a closed ticket): `Validation::rating()`, its bounds `Validation::RATING_MIN` and
  `RATING_MAX`;
- text that must show something (a name, a bot text): `Support\Text::blank()` tells apart text that draws nothing —
  spaces of any kind, zero-width and filler characters alone —, so a Telegram name made to look empty counts as none.

The panels read what is typed by the same rules before they send it (`lib/format`, `lib/currencies`, `lib/prices`,
`lib/blank`): a rule changed here is changed there in the same change ([Internals: panels](Internals-Panels.md)).

A pattern that judges a whole text ends with `\z`, never `$`: PCRE's `$` also matches before a final line break, so
`/^\w+$/` takes "abc\n" — a key, a file name or a header with a line break in it. PHPStan reports a pattern that ends at
`$` (`phpstan/src/WholeTextPatternRule.php`; the tests' own are left out); the `D` modifier, and `m` where the end of
each line is meant, pass.

A form of several fields is checked as a whole by the field engine (below), so every refusal comes back at once, each
under its field.

## Money, time and numbers

- **Money** is Toman, the shop's one currency, in `decimal(14,2)` strings through `App\Support\Money` (bcmath:
  `add()`, `compare()`, `percentOf()` rounding down, `format()` → «۱۲۰٬۰۰۰ تومان»); the panels use `formatMoney()`.
  Never floats, never `number_format` by hand.
- **Traffic** is bytes (int); admins type gigabytes (`Support\Traffic::bytesOfGb()`).
- **Time** is stored in UTC; `Support\LocalTime` applies the shop's zone only for display, and `Support\Persian::date()`
  writes the bot's Jalali dates. A query gets `->utc()` moments. "Today" on the shop's clock (a cap a day) starts at
  `LocalTime::midnight()`, the day's first moment on a night the clock moves too; another day is asked of it
  (`midnight($moment, -6)`), never reached by adding hours, since such a day has 23 or 25. A Jalali month is
  `Support\JalaliMonth`. The tests' shop is in Tehran, so code that takes UTC for the shop's clock fails one
  ([Testing](Testing.md)).
- **Digits**: Persian digits for quantities, money and dates (`Persian::digits()`, `Persian::number()`); Latin digits
  for identifiers — ids (`#12`), ports, versions, addresses — and, in a form's hint, for its bounds («بین 5 تا 120»,
  «حداکثر 100 درصد») and for a value as the owner types it («0», «3.1»).

## Errors

A refusal the user can act on is a `Core\Exceptions\DomainRuleException` whose message is already written for them:
`status()` (422 by default: refused in this state; 409 another row holds on to it; 413 too large; 429 try later, with
`Retry-After`; 502 a panel or service failed) and `field()` for the request field it concerns. `ValidationException`
carries several fields (`ValidationException::on()` for one, `ifAny()` to throw only when there are errors). What a
program must read beside the message is `facts()`: each a field of the answer of its own, described in the API's
description (`now` of a settings form changed since, `kept` of a transfer's hash), never left to the words. A
controller never catches these to word them again: `Core\Http\ErrorHandler` answers every failure in the one JSON shape
(`Core\Http\Json::error()`), a missing row (`findOrFail()`, `ApiController::load()`) is a 404, and anything else is a
logged 500. Never hand a raw exception message to a user; a VPN panel's failure is worded by
`ProviderErrorPresenter`, in full for the owner and in one word for anyone else.

A limit on tries (a customer's tickets, a sign-in's failures) is `Core\Security\RateLimiter`: `attempt()` counts a try
in every window before it is judged, so requests sent at once never pass a limit together, and `enforce()` is that with
the usual 429 («…؛ ۵ دقیقه دیگر دوباره امتحان کنید.»).

## Only once

Two processes — a panel and the bot, a tap and the timer, two tabs — must never act twice on one row, and a request
sent again must not do its work again. When a protection looks complex, simplify how it is written, never what it
guarantees.

### Rows, locks and deadlocks

- **A state change is a compare-and-swap.** `Core\Database\Transitions::move($model, 'status', [from…], $to)` is one
  `UPDATE … WHERE id = ? AND status IN (…)`; it returns whether *this* call moved the row, and only the call that moved
  it tells anyone. `reclaim()` takes over a claim whose owner went quiet; `claim($model, 'notified_at')` marks something
  done once (a customer told), optionally again once a window has passed. The row's `updated_at` is the fence of a claim:
  the moment `move()` and `reclaim()` write is the one the model holds, and a delivery shows it again before each write
  (`ProvisioningService::touch()`) to learn whether another process took the order over.
- **A row worked through over time is leased.** A broadcast's run, a grant's part, a report being sent: whoever holds
  `Core\Database\Lease` (`lease_token` until `leased_until`) moves it on, step by step, each step a conditional write
  that also extends the hold; `renew()` before a long call; a holder that goes quiet loses it when the time runs out.
  `take()` reads the row again, so whoever takes it goes on from where the last holder stopped, not from a list's older copy.
  A cancel from outside writes its state with `Lease::FREE`; a pause (or a server's move switched to a rescue) writes
  its state alone, so the holder can still put its cursor back on an item it must come back to. Either way the holder
  stops at its next step: the lease holds while the row is in the state it was taken in. A run of one item at a time (a
  grant's part, a server's move) is `Lease::work()`'s loop: next item, its step, the end, the lease let go
  however it ended.
- **A run over things that can move is written down first.** A cursor over "the services on this server" passes one twice,
  or never, when it moves between two servers' runs. So a grant names each of its services in a row of its own
  (`grant_shares`), unique, and claims that row: whoever asks where the service is now cannot change whether it was done.
- **One that breaks stops no other.** A task that walks servers, shops or rows catches whatever one of them throws
  (`\Throwable`, not its own exceptions alone), logs it and goes on; a server whose connector is not installed is
  recorded as down (`ServerHealth::record()`), which tells the report group once. Where a run takes only so many, in the
  order they were looked at last, one that breaks is noted as looked at too, or it would come first in every run. A
  database no connection can be made to is every row's failure: `Core\Database\Unreachable::rethrow()`, first in the
  catch, ends the run on it.
- **A ledger line** is written under a lock on its owner's row, after a locking read of the last line
  (`Core\Database\Ledger`).
- **A money write is tried again on a deadlock.** The ledger's locking read also locks the index gap after the owner's
  last line, so two owners' lines at once can deadlock on MySQL, which aborts one transaction whole. The outermost
  transaction of a money write passes `Ledger::ATTEMPTS` (`$db->transaction($callback, Ledger::ATTEMPTS)`: Laravel tries
  again only on a concurrency error, and only the outermost transaction — a nested one's deadlock goes up to it). Its
  callback does database work only — a message, a panel's call, a file deleted come after the commit; a report group's
  line is a row, so it stays inside — and reads what it moves inside the callback, or moves it with `Transitions`, which
  writes its whole move whatever the model in memory still holds from the try the rollback took back.
  [Internals-Commerce](Internals-Commerce.md#ledgers) lists the transactions that are.
- **No locking read, and no delete, that may find nothing.** On MySQL and MariaDB it locks the gap where the row would be,
  and another customer's new row goes into that gap: two such transactions at once deadlock, though neither touches the
  other's rows. Find the row plainly, then lock it by its id and ask again whether it is still what was looked for; delete
  by ids read before. What must be counted exactly is counted plainly behind a lock of the row it belongs to (a code's, an
  offer's), taken before the transaction's first plain read, which fixes what the later ones see.

  The exceptions lock what may not be there because a plain read could miss what committed a moment before, and each is
  allowed only inside a transaction that is tried again on a deadlock (`Ledger::ATTEMPTS`):
  - a ledger's last line and its request key (`Ledger::append()`);
  - what a refund takes back (`Cashback::takeBack()`, `GiftRefunds::takeBack()`, `ReferralService::takeBack()`,
    `DiscountCodes::wasUsed(locking: true)`);
  - the card and the sum a card payment is opened with (`PaymentCards::pick()`, `amountFor()`);
  - an unpaid order's payments, as it expires or support cancels it (`PaymentService::expire()`, `cancel()`);
  - the cards shown to a customer group being deleted (`CustomerGroups::delete()`), and the members and referrals brought
    into a group that takes referrals in (`update()`, `assign()`, `join()`).
- **A counter** that only goes up is `Core\Database\Sequence` (a locked read-and-increment; gaps are normal).
- **A unique name** is the unique index's to decide; `Core\Database\UniqueName` turns its error into the form's.
- **Every database the shop runs on reports the rows an `UPDATE` matched**, not only those it changed (MySQL is told
  to), so writing what is already there still counts as winning.

### Requests, panels and messages

- **A request sent again is answered, never done twice.** A write that a second identical request would do a second time
  — money moved, a service extended, something sent to a person — carries an `Idempotency-Key`
  (`Core\Http\IdempotencyKey`), a key its sender makes per change: the same request again — a retry after no answer — is
  answered by what the key did, before any rule the first one changed is asked. One that sets a value, moves a state by a
  compare-and-swap or makes a row with a unique name needs none. A customer's ordering requests with one key also run one
  at a time (`Store\Services\CheckoutTurns`): judged while the first was still paying, the second could be refused, be
  made anew under another key, and be paid twice. A checkout, a balance transfer and an order support makes by hand need
  one; every other such write takes one when it is sent — an older client sends none —, and the panels, the mini app and
  the bot's management send it (`useRequestKey`; a draft's `nonce`). The same key with another request is refused
  (`KeyReusedException`, a 422 on `idempotency_key`). Where the key is kept ([Database](Database.md#kinds-of-data)):
  - on the row the write makes, under a unique index with its owner, where there is one such row (a ledger's line, a
    message, a transfer);
  - else in `Core\Database\KeyedRequests`: `record()` for database work alone, the key in the work's own transaction;
    `once()` for work on a panel or in Telegram, which takes the key first and frees it when the work fails. There a
    second request is a 409 while the first is at work (`RequestUnderWayException`), and when nobody can say whether the
    first was done — a panel that gave no answer, a process that died (`RequestUnsureException`): a person looks before
    sending it anew.
- **What leaves the shop is written down before it goes, and "maybe done" is never taken for "not done".** A change of a
  service on its panel — a renewal, an extra, a refund's take-back — is kept on its order first (`orders.sending`,
  `ProvisioningService::sendKept()`), so a try after a process that died in between looks on the panel, and records it or
  sends it ([Internals: services](Internals-Services.md#kept-before-it-is-sent)). So is the client a sale is about
  to make, by its name (`KeptClients`, [a sale](Internals-Services.md#a-sale)): every path that makes a client on a panel
  goes through it, or — a move — writes the client down in `migration_leftovers` first, and itself on the service
  (`subscriptions.moving`) before it deletes the old one. A gift of days or traffic has no
  order: it is kept by `Subscriptions\Services\KeptGifts`, and one nobody can say was given is held, not given again,
  until the panel is asked ([gifts on their way](Internals-Services.md#gifts-on-their-way)).
- **A message is sent again only when it certainly did not go** (`TelegramApiException::didNothing()`). One Telegram took
  and never answered may have arrived: it counts as sent, and whoever asked for it is told so (`Delivery::Unsure`); a
  report to the group is tried three times.
- **What is done is never told as failed.** A notice that breaks after its act was committed is logged, not thrown
  (`CustomerNotifier`'s `tell()`), and goes to the account that stays when its customer's was merged away meanwhile; in
  the bot a handler calls `Context::done()` as soon as its act returns, so whatever breaks after it is told as done
  ([Telling what was done](Internals-Telegram-Bot.md#telling-what-was-done)).

### Forms open while someone else saves

**A row's edit form is never saved over someone else's change.** A form that sends a row back whole sends the
`updated_at` the row had when it was opened, and `Core\Database\OpenedRow::save()` compares it on the locked row, in the
save's transaction: moved since, the save is refused under `updated_at` (`CHANGED_SINCE`, one sentence for every form)
and nothing changes. Left out — an older client, a shop's own tool —, it is not asked; null is a row that had none. The
row forms of both panels and of the bot's management follow it. To give it to a new one:

- **The model** uses `StampsEachSave` (two saves in one second differ). A save of its children alone `touch()`es it: a
  payment method's cards are part of its form.
- **The API**: the row's answer has `updated_at` (`SavedAt` in the description) and its update takes one (`OpenedAt`),
  both by `$ref`.
- **The service's update** runs in `OpenedRow::save()`, the form checked inside it, on the row as it is now. Where rows
  are locked in an order, the others' locks come first, in a transaction around it. Before a slow step (a panel asked),
  `OpenedRow::ask()` refuses sooner.
- **Every other write to the row** either is a save, which an open form is told of — a switch, a PATCH of one field, which
  set that field alone and ask nothing —, or is of something the form does not hold and is written without `updated_at`
  (`toBase()->update()`, `withoutTimestamps()`): its place in a list (`Sorting`), a plan's Toman as the rate moves, what
  the shop learns of a server's panel.
- **A form on a few columns of a row that much else writes** has a nullable column of its own, given to
  `OpenedRow::save()`, stamped by each save that changed something (`OpenedRow::stamp()`), and called `updated_at` in the
  API all the same: an agent's terms (`users.agency_saved_at`, on the customer's row) and what is kept from their shop
  (`bots.hidden_saved_at`).
- **The panels' form** is `useRowForm`, its body `{ ...body, ...opened }`, with `ChangedElsewhere` over its actions; **the
  bot's** draft keeps `opened`, and a bot screen that sets one value at a time sends the `updated_at` of the row it has
  just read.
- **The tests**: `AdminFormsOverOthersTest` and `BotAdmin\FormsOverOthersTest` take a line each.

**A settings form is never saved over someone else's change unsaid**; told, its reader may save over it. The form sends
`opened`: `values`, its own request as it would have been sent untouched — once its reader was shown a newer copy and chose
their own, that copy's, so a third person's change is still asked about —, and `save_over` only where they were told and
have no newer copy to name. `Core\Forms\OpenedSettings` reads those values as the save would and compares them with what is kept: saved now,
an untouched form must change nothing. A field it would change was changed by someone since, and the save is refused
under `opened` (`SettingsChangedException`), each changed field's value in the answer's `now` — unless what the form
sends is what is kept already, so a save sent again is no conflict. It compares values, not a time, so one question
serves a settings row, a column of the website's row and a line of `config.php`; only the fields the form sends are
asked about, a secret never, and nothing when `opened` is left out.

- **The save**: `Settings::save()` asks for its groups; anything else that saves settings calls `OpenedSettings::ask()`
  first, inside `Settings::inTurn()` or with its row locked (`config.php` has no such lock: of two saves in the same
  instant the later wins).
- **The panels' card** is `useSettingsGroup`. A bot screen that sets one value asks nothing, and a draft of several
  (`DraftScreen`) keeps what it was begun on.
- **A new settings page** takes `opened` in its request (`$ref: OpenedSettings`), its table an area
  (`ChangeFeed::AREAS`), and a line in `AdminSettingsOverOthersTest`.

## Lists and queries

A paged list reads its request once (`Core\Database\PageRequest`: the page, the search, each filter as what it may be,
the order from a fixed list of keys — a controller's `pageRequest()`) and answers one `Core\Database\Page` (`fetch()`
with a `Sort`, `with()` for a tab's count, `tally()` for its takings). `#12` in a search box is row 12 alone — how one screen links to another's row.
A list loads what its rows show with it (`with()`, `withCount()`, a subquery), never a query per row; a rule judged per
row has a bulk form for a page. `ListQueriesTest` and `BotQueryBudgetTest` keep it so.

## Settings and the field engine

The installation's own configuration lives in `config.php` (see [Configuration](Configuration.md)); what a shop changes
at runtime lives in the `settings` table, each bot its own (`Settings\Services\Settings`).

Both are edited through one field engine, `Core\Forms`. A `Form` is a named set of fields saved together — a settings
card, a driver's form. A field (`Toggle`, `Number`, `Amount`, `Numbers`, `Text`, `Clock` — a time of day, "HH:MM" —,
`EmailAddress`, `Url`, `Choice`, `Secret`, `PricedRows` — amounts each at a price —, and a module's own; `Ruled` wraps
one with a rule against the form's other fields) has the name a screen uses, the key it is kept under, a default, a
check (`read()`, which refuses with a message for the admin) and a reading of a kept value (`cast()`: a number, an
amount, a time, a choice, a switch or an email the field would refuse reads as its default; text, an address and a
secret read back as they are kept, so one written by hand in `config.php` is never silently dropped). `Form::check()`
refuses a save as a whole before anything is kept; `checkSent()` checks a partial save (a PATCH). A `FieldSpec` lets a
field describe itself, so a generic form in the panels can draw it, and `when` shows a field only while another holds a
value.

A module declares its settings groups (`Settings\DeclaresSettings`) and registers them on the bot settings screen in
`bootstrap/container.php`; it reads them through typed getters of its own, never by key elsewhere.

## Secrets

- **Kept** encrypted (`Encrypted`, `EncryptedArray`), or as a hash alone where it only proves its holder
  ([Database](Database.md#kinds-of-data)).
- **Never sent back to a screen**: a form's is a `Secret` field. One bound to other fields (`boundTo`: a server's address,
  its proxy, its TLS check) is asked for again when one of them changes, so a kept password never goes to a server, or by
  a way, it was not given for.
- **Never in what an outside service says.** A panel or a gateway may write back the credential it was sent, and its
  words are shown, kept, reported and logged, so they are masked first: a panel's by `Providers\Support\PanelSecrets`, as
  every `ProviderException` is made, a gateway's by `GatewayHttp` (`Core\Security\SecretMask`). A server's secret in a
  column of its own is added to `PanelSecrets::COLUMNS` (`PanelSecretsTest`).
- **Never in the log, nor in what a console command prints**: `Core\Logging\Redact` cleans every log line and every
  failure of `bin/console`; a command that catches a failure and words it itself passes it through `Redact::text()`
  (`CommandSecretsTest`).

## Persian text

Everything a user reads — the bot, the panels, the installer, API error messages — is Persian; code, comments, logs
and the CLI are English. There is no i18n layer.

- Everything the bot says to a customer is a `BotText` the admin may reword ([Bot texts](Bot-Texts-And-Keyboards.md));
  the panels' strings sit in their components; PHP error texts are constants beside the code that refuses.
- What a state or a kind is called is written once, in its enum's `label()`; the panels' copy (`lib/statuses.ts`) is held
  to it ([Testing](Testing.md)). A label takes the half-space («متوقف‌شده»), a sentence's verb a space («ارسال متوقف
  شده است»).
- No Arabic diacritics: no tanwin or harakat («لطفا», not «لطفاً»), no hamza-ezafe («نسخه ۳», not «نسخهٔ ۳»), and
  «تایید» rather than «تأیید». Keep the ZWNJ in compounds («می‌شود»).
- Customers read «پشتیبانی», never «مدیر».
- Technical words keep their Latin form or the usual transliteration («Webhook», «دیتابیس», «توکن», «لاگ»), never a
  formal calque.
- Latin content inside Persian (a handle, an id, a URL) is set apart left to right — in the panels, `<bdi dir="ltr">`
  in markup and `isolate()` (`lib/direction.ts`) in a plain string such as a toast. A PHP message that lists Latin
  words with Persian between them puts each in Unicode's isolates (U+2068 … U+2069), as `Core\Support\Picture::FORMATS`
  does, so «تصویر باید JPG، PNG یا WebP باشد.» reads in its order; a value put into a line (a name, a code, an address)
  goes through `Text::isolated()`.

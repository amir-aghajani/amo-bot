[فارسی](fa/Internals-Rates.md)

# Internals: exchange rates

«نرخ ارز» — `app/Modules/Rates`: one set of exchange rates for the whole installation, the owner's, kept with the main
shop, in Toman per unit of each currency. Everything that prices or pays in a currency other than Toman reads them; only
the task and the owner's buttons ever ask a source. What the owner sees of it is [Exchange rates](Exchange-Rates.md);
how a price written in a currency, an order and a payment use the rates is
[Internals: commerce](Internals-Commerce.md#prices-in-another-currency).

What a change here must keep:

- **Toman stays the ledger.** A currency enters at two edges only: a price written in it comes to Toman at the shop's
  rate, and a payment method whose gateway asks in it is asked the order's sum there.
- **No floats**: every rate and amount in a currency is decimal text, worked with bcmath (`Support\Decimal`,
  `Support\Converter`); a rate is kept to eight decimals, as text in the database too
  ([Database](Database.md#kinds-of-data)). A number a source or a gateway answers in JSON is a float by the time PHP has
  read it: `Decimal::of()` writes it as its shortest exact digits (8.03, never 8.0299999999999994) whatever the host's
  `serialize_precision` is, by a precision of its own. `Core\Application` sets that setting to -1 at boot as well, so the
  JSON the shop itself writes has the same digits.
- **Rounding never costs the shop**: up, to Toman and to a currency alike.
- **Only `RateUpdater` asks a source**, one run at a time under a lock; a page or a checkout never waits on one.
- **No single source is believed**: a first rate needs a second source or the owner, and one that jumps is held for the
  owner while the last accepted rate goes on selling.
- **The markup raises prices, and never what a payment is converted at**: two different questions,
  `pricingRate()` and `paymentRate()`.
- **A listener corrects itself**: it is told every rate after every run, so one missed call is made good at the next.

## The module

| Piece | What it is |
| --- | --- |
| `Enums\Currency` | the catalog: `IRT` (the Toman, the base, scale 0); fiat `USD`, `EUR`, `GBP`, `AED`, `TRY` (scale 2); crypto `USDT`, `USDC`, `TRX`, `DOGE` (2), `TON` (4), `BTC`, `ETH`, `LTC` (8); and, outside the catalog, `XTR`, the Telegram Star (0, [below](#the-telegram-star)). `title()` (its Persian name), `symbol()`, `unit()` (what follows an amount: the code, but «Stars» and «GRAM»), `scale()`, `kind()` (`CurrencyKind`: `Base`, `Fiat`, `Crypto`, `InApp`), `isBase()`, `isListed()`, `listed($code)`, `wholeDigits()`, `catalog()`, `foreign()`. The cash dollar (`USD`) and Tether (`USDT`) are two currencies. Not `Support\Prices\PriceCurrency`, which is how a Toman amount is shown (Toman or Rial) |
| `Contracts\RateSource`, `Drivers\*` | where rates are read from, the `rates.drivers` family ([below](#the-sources)) |
| `Services\RateSettings` | the owner's settings ([below](#the-settings)) |
| `Services\RateUpdater` | the only code that asks a source: the task's run, «دریافت دوباره», «تست», a save, «پذیرفتن» ([below](#a-run)) |
| `Services\ExchangeRates` | the read side every other module asks ([below](#reading-the-rates)) |
| `Support\Converter`, `Support\Decimal` | amounts between a currency and Toman, decimal text alone |
| `Contracts\PricingRateListener` | what is told a pricing rate (`rates.listeners`): `Catalog\Services\PlanRepricer` |
| `Tasks\UpdateRatesTask` | «به‌روزرسانی نرخ ارز», every 5 minutes by default, once for the installation |
| `Models\ExchangeRate`, `DTO\RateState`, `DTO\RateConfig`, `DTO\CurrencyConfig`, `DTO\RateQuote`, `Enums\RateStatus`, `Enums\RateSide` | a currency's row, where it stands, the settings read, one source's quote |
| `Exceptions\CurrencyUnavailableException` | something priced or paid in a currency that is not usable now: a 422 in the customer's words («قیمت این مورد به {currency} است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.»), the owner's reason kept in `$state->reason` |
| `Exceptions\RateRefusedException`, `RateSourceException` | the owner's refusals (409 busy, 422), a source that gave nothing |

Rates names only Bots, Settings and Telegram (its alerts); Catalog, Orders, Payments, Subscriptions, Imports, Telegram
and Admin name Rates — `tests/Unit/Core/LayersTest` holds the map. The Store module does not: the website reads a
currency's words through the services that throw them.

### The Telegram Star

`Currency::XTR` is a payment's currency only: what a method of Telegram Stars asks in
([Drivers](Drivers.md#telegram-stars)). Its kind, `CurrencyKind::InApp`, is an app's own unit, which has no market; so
it is not of the catalog (`isListed()` false), the owner never switches it on, nothing is priced in it, and
`ExchangeRates` never finds it usable (its `state()` is off, the reason saying its method works its rate out). That rate
is `StarsDriver::ownRate()`: the dollar's payment rate × the method's `star_usd`, to eight decimals; while the dollar is
not usable, null.

So a currency's code is read one of two ways:

- **a price's, or a rate's, sent by the owner: `Currency::listed($code)`** — null for `XTR` as for a code there is none of;
  the API's `CurrencyCode`;
- **a payment's: `Currency::tryFrom($code)`** — `XTR` included; the API's `PaymentCurrencyCode`.

`StarIsNeverPricedInTest` tries it at the panels' API's doors that take a price or a rate.

### The coin of TON

Its network renamed Toncoin to Gram in June 2026. **The code stays `TON`** — in the database, the settings and the API
—, while `title()` is «گرام» and `symbol()` and `unit()` are `GRAM`, so write an amount or a name with those, never with
`value`. Each source is read by the name it lists the coin by: Wallex's `GRAMTMN` and Nobitex's `gram-rls`, whose
markets of the old name are dead, and Sarfe's `TON/IRT` still — which reads `GRAM/IRT` as well, should an owner type it
because Sarfe renamed it (`SarfeSource::read()` takes a currency's code and its ticker).

## The sources

A source is a driver of the [kernel](Drivers.md#the-kernel), `Contracts\RateSource`, in the `rates.drivers` registry
(`bootstrap/container.php`): `symbols()` — the symbol it names each catalog currency by unless the owner names another
(«USDT» → «USDTTMN»); a currency it has no market for is left out — and `quotes($values, $symbols)` — one answer (one
call; Nobitex two), read as Toman per unit: a `RateQuote` (currency, its symbol, its prices by side, `via` when it was
priced in Tether or dollars and crossed, the source's own time when it gives one) per currency it priced. A price in
Tether or dollars is crossed with the same answer's Tether or dollar in Toman — always the source's own fixed market for
it, whatever symbol the owner reads Tether by. A source that priced nothing it was asked throws `RateSourceException`.

| Key | Source | What it reads |
| --- | --- | --- |
| `wallex` | Wallex, an exchange | its whole market list, `GET /v1/markets` (about 430 KB): Toman markets (`TMN`) and Tether markets crossed with `USDTTMN`; `"-"` is no price |
| `nobitex` | Nobitex, an exchange | `GET /market/stats` with `dstCurrency=rls` (Rial, divided by ten) and — only while a symbol asks one in Tether — `dstCurrency=usdt`, crossed with `usdt-rls`; a closed market is no price; `status: failed` with HTTP 200 and a `429`'s `backOff` are read as such, and the Tether call failing costs only the Tether markets |
| `tgju` | tgju-live-prices-api, a server the owner runs | `GET {base_url}/api/prices?symbols=…` (its form is the address, `base_url`): unit «تومان» as it is, «دلار» crossed with `crypto-tether-toman`; an item stale, suspicious or in error is no price, and an answer of its demo mode, or not `success`, none at all; its times read in UTC |
| `sarfe` | Sarfe | one flat object, `GET /api/prices`: «BTC/IRT» Toman, «BTC/USDT» crossed with «USDT/IRT»; money as two unnamed numbers («usd1», «usd2») read by value — the higher, the lower (`RateSide::Higher`, `Lower`) and their middle |
| `manual` | «نرخ دستی» | the owner's own number (`manual_rate`): no symbols, no quotes, no markup, no spike guard, no first-rate rule, never too old — a currency's only source when chosen |

Every request goes through `Drivers\RateHttp::get()`: 5 seconds to connect and 10 for the whole answer, no redirect
followed, an answer past 1 MB (`ANSWER_MOST`, counted on the wire) never read, a User-Agent of no one in particular — no
shop's name or address goes with it —, and a source's wait (`Retry-After`, Nobitex's `backOff`) kept, at most an hour.
Parsing is strict: positive finite decimals alone, `"-"`, `null` and `""` being no price; a `RateQuote` rounds each to eight decimals and
drops one that comes to nothing there or has more than 13 whole digits (`Converter::RATE_DIGITS`). `Drivers\Quotes::of()`
is the walk over the currencies asked, the same for every source.

A new source is a class in `app/Modules/Rates/Drivers/`, its registration in `rates.drivers`, a fixture of its real
answer in `tests/Fixtures/rates/` and its cases in `tests/Unit/Rates/RateSourcesTest` — which pins each source's unit on
the real answers, and that the three Tether quotes agree within about 1% — ([Drivers](Drivers.md#an-exchange-rate-source)).

## The settings

`Services\RateSettings` keeps them as one value, `rates.settings`, with the main shop (`Bot::MAIN`): read leniently — a
value no field would take reads as its default, a source not registered is dropped — and saved strictly, a part
at a time (the panel's `PATCH`), every refusal at once under its field (`currencies.USDT.sources`,
`sources.tgju.base_url`), never over someone else's change unsaid ([Conventions](Conventions.md#only-once)). `RateConfig`
is what it reads:

- **Per currency** (`CurrencyConfig`): `enabled`; `sources`, its chain in order — by default those of Nobitex, Wallex and
  Sarfe that price it (`RateSettings::CHAIN`), tgju only by the owner's choice, and «نرخ دستی» only alone —; `symbols`,
  the owner's own per source; `side` — `last`, `buy`, `sell`, `mid`, or Sarfe's `higher` and `lower`; a source that does
  not offer the side asked is read at its last price, else its middle —; `markup`, −50 to 100 percent; `manual_rate`.
- **For all**: `rounding_step` (1, 100, 1,000 or 10,000 Toman; 1,000 by default — a plan's Toman, never an extra's or the
  builder's), `threshold` (0 to 50 percent, 1 by default, below `spike`), `max_age_hours` (1 to 72, 6 by default, and at
  least twice the task's interval), `spike` (1 to 100, 20 by default), `agreement` (0.1 to 20, 3 by default) and each
  source's form (`sources.tgju.base_url`).

Numbers the owner types are read one way (`RateSettings::typed()`): Persian digits, «.» or «٫» before decimals, «,», «٬», «،» or
a space only between groups of three digits; any other comma is refused in words that say so, never dropped (a manual
rate «13865,1» is no 138,651). The task's interval is held the other way round too: «زمان‌بندی کارها» refuses
`update_rates` slower than half of `max_age_hours` (`Admin\Services\ScheduleScreen`). How each source fared is kept
beside them, `rates.sources` (`RateUpdater::health()`: failures in a row, its last error, when it last failed and
answered, a wait it asked for, whether the group was told).

## A run

`Services\RateUpdater` is the only code that asks a source, and one reading of the rates runs at a time: every entry
takes the lock file `rates.lock` (`storage/cache/rates.lock`, `Core\Support\FileLock`).

- `run()` — the task's: nothing while the lock is held (a «دریافت دوباره», a save).
- `refresh()` — «دریافت دوباره»: a `409` while another run holds the lock.
- `configure($input)` — every save of the settings: waits for the lock up to `LOCK_WAIT_SECONDS` (60, then a `409`),
  saves, uses a manual rate at once and tells the listeners — so no run writes back what it read before the save.
- `accept($currency, $rate)` — «پذیرفتن» of a rate held or a first rate waiting: the one the owner saw, or the one a run
  read since if it is within `agreement` of it; both the live and the pricing rate, dated when it was read (or priced, if
  earlier); a compare-and-swap on the rate under the lock. A currency switched off, nothing to accept, or one older than
  `max_age_hours` is a `422`; another rate there meanwhile, or a run at it, a `409`.
- `test($key, $values)` — «تست»: one source asked now with its settings, or with its form's values not saved yet
  (tgju's address); its quotes, or its failure in the owner's words. Nothing is kept.

A run reads the settings again (`Settings::refresh()`, `ExchangeRates::forget()`), and with no currency switched on asks
nothing at all. Each switched-on currency's **first** source is always asked — the one most currencies need first,
then the one that failed least lately (`firsts()`) —, each source once a run for every currency that reads it; a
currency's fallbacks only while `OPEN_SECONDS` (25) of the run last. A currency's rate is the first source of its chain
that priced it, on its side; a source's time ahead of the clock by more than 5 minutes is no time, and a price older than
`max_age_hours` by its own time is passed over. Then, per currency (`read()`), each step guarded on its own — one that
fails is logged and the run goes on:

- **A first rate** — none read yet, a manual rate given up, or the accepted one older than `max_age_hours`
  (`standing()`): every source of the chain is asked, and it is accepted once a second one agrees within `agreement`
  (`first()`); else it waits for the owner (`status` waiting, `held_rate`). Until then nothing priced in the currency
  sells.
- **The spike guard** — a rate further than `spike` from the live rate, or from the rate the guard's window began at
  (`anchor()`: the rate in force `max_age_hours` ago, or since an acceptance or a manual rate — so a ramp of steps each
  within the bound is held too), is held whichever source it came from (`hold()`): the accepted rate stands, its time
  not moved, until the owner accepts the new one or the rate comes back.
- **Else** it is the live rate (`live_rate`, `fetched_at`, `source_time`); and the **pricing rate** (`pricing_rate`,
  `priced_at`) follows it only once it moved `threshold` or more from it, so prices do not twitch every 5 minutes.

Bounds are inclusive and compared without division (`Decimal::compareApart()`); the markup is never stored: rates are
kept as read and the markup applied on reading ([below](#reading-the-rates)). Each change is a line of
`exchange_rate_history` (`live`, `pricing`, `held`, `waiting`, `accepted`, `manual`) in the row's transaction — the
spike guard's window reads it —, pruned after `HISTORY_DAYS` (4).

**Alerts** go to the main shop's report group, topic «خطاها» (`Topic::Errors`), through `ShopReports`: a rate too old
(`rateStale`, and `rateFresh` once it is back), a rate held (`rateHeld`), a first rate waiting (`rateWaiting`), a source
that gave nothing `FAILURES_ALERT` (3) runs in a row (`rateSourceDown`, and `rateSourceUp`). Each once an episode
(`held_alerted`, `stale_alerted`), and a hold or a source down at most once in `ALERT_COOLDOWN_HOURS` (6:
`held_alerted_at`, the source's `alerted_at`), however it flaps.

## Reading the rates

`Services\ExchangeRates` is what everything else asks, never a source. It reads the settings and the rows once and keeps
them `KEEP_SECONDS` (10) — a request's whole, and no longer in a process that serves many (the poller) —, and a
currency's state is judged against the clock at every read, so a rate grows too old between two runs.

- `state($currency)` — a `RateState`: `status` (`RateStatus`: `base`, `off`, `missing`, `waiting`, `fresh`, `held`,
  `stale` — the row keeps missing, waiting, fresh or held; off, stale and base are worked out here), the owner's
  `reason`, the live, pricing and held rates, their times and when it goes stale (`staleAt`). A first rate waiting is
  reported ahead of an older rate the row still keeps.
- `usable($currency)` — Toman always; another while switched on and `fresh` or `held` (the accepted rate stands); the
  Telegram Star never. A currency switched off is answered without reading a row.
- `pricingRate($currency)` — Toman per unit that prices written in it come to: the pricing rate **with** the owner's
  markup (`ExchangeRates::priced()`; a manual rate as it is); null while not usable.
- `paymentRate($currency)` — Toman per unit a payment asked in it is converted at, and what an exact price in it is
  worth: the pricing rate **without** the markup — the markup raises prices written in a currency, and must never lower
  what a payment in it asks —; `"1"` for Toman; null while not usable.
- `trustedRate($currency)` — `paymentRate()`, as what an amount of the currency already sent is worth today ([a coin sent
  late](Payment-Methods.md#money-that-comes-late)); null too while a lower rate is held back from a spike: the accepted
  one still sells until the owner says, but nobody knows which of the two the currency is worth.
- `states()` — every currency's state. What an amount comes to in Toman is Catalog's to ask: a plan's prices
  `PlanRepricer::inToman()` at `SellingCurrencies::now()` (the rate and `rounding_step`), an extra's or the builder's
  `SellingCurrencies::wholeToman()` — both by `Converter::toToman()`.

`Support\Converter`: `toToman($amount, $currency, $rate, $step)` — whole Toman rounded **up** to a multiple of the step;
`fromToman($toman, $currency, $rate)` — rounded **up** to the currency's scale, every place written («5.00»,
«0.00010000»; Toman: whole Toman up), so the shop is never paid less than its price; `amount($typed, $currency)` — an
amount the owner types in a currency, at most its decimals and `wholeDigits()`, or null.

## When a pricing rate moves

`Contracts\PricingRateListener::pricingRateChanged($currency, $rate, $roundingStep)` — the listeners of
`rates.listeners` are told **every usable currency's** pricing rate (markup in it) and the rounding step after every run
and every change of the owner's (a save, an acceptance), whether anything moved or not, under the lock and after the
commit (`RateUpdater::tell()`). So a listener is self-correcting: it skips a currency only while both are what it last
priced at, and a call it failed, or never got (a process killed, a restore), is made good at the next run. A currency
switched off or not usable is never told; one that throws is logged and the rest are still told. A listener is quick, and
never calls `configure()`, `accept()` or `refresh()`.

The one listener is `Catalog\Services\PlanRepricer`: it works out again, in every shop at once (agents' too), the Toman
of each plan in that currency last priced at another rate or step, stamping `priced_rate` and `priced_step`.

- **A plan sells only while stamped at the rate and step now** (`SellingCurrencies::sells()`), so one not reached yet waits
  rather than sells at an old Toman. One whose Toman would pass the most a price may be is left unstamped, and logged once
  until it fits.
- **It writes quietly** (`ChangeFeed::quietly()`, no `updated_at`), each a compare-and-swap on what was read: a rate moving
  is no save of the plan, and a save of the plan meanwhile wins ([Conventions](Conventions.md#only-once)).
- A usage plan's price per GB comes to whole Toman, never the owner's step, since a customer's GB multiply it. While its
  currency's rate is not usable the last one stands, and running services are charged at it.

## The panels, the bot and the task

- **The owner's API** — `Admin\Api\ExchangeRatesController`, main shop only (an agent's is a `404`): `GET /rates` (the
  settings, every currency's state, the sources' health and each source's description — its form, its symbols, its
  sides), `PATCH /rates/settings` (`RateUpdater::configure()`), `POST /rates/refresh`, `POST /rates/test`
  (`{ source, values? }`) and `POST /rates/accept` (`{ currency, rate }`, the held rate as shown). The panel's page is
  `apps/admin/pages/rates.tsx` ([Internals: panels](Internals-Panels.md#catalogue-and-payment-methods)).
- **What a price form offers** — `Admin\Api\CurrenciesController`, `GET /currencies` on both panels and the bot's door
  (any shop's: the owner's rates serve every shop): each currency with whether it is usable now, why not (the owner's
  words to the owner, plain words to an agent), the pricing rate, and the rounding step.
- **The bot** — «📈 نرخ ارز» under «📦 فروشگاه» (`Telegram\Admin\Sections\Owner\Rates`), the owner's seat and the main
  bot's admins, over the same routes ([Internals: Telegram bot](Internals-Telegram-Bot.md#the-shops-management)).
- **The task** — `UpdateRatesTask` in `bootstrap/schedule.php` (`everyMinutes(5, …)`, not each bot), its interval the
  owner's in «زمان‌بندی کارها» (`update_rates_minutes`).
- **Backups** — `exchange_rates` is one of the owner's tables, `exchange_rate_history` transient
  (`Backups\BackupTables`); a restore brings the settings back, and the next run tells the listeners.

## Tests

`tests/Support/FakeRates` answers every source with its real response captured on 2026-12-11 (`tests/Fixtures/rates`;
Wallex's and Nobitex's markets of Gram on 2026-12-29; tgju's built from its source code) — `edit()`, `answer()`,
`down()`, `calls()` —, and `tests/Fakes/RecordingRateListener` records what is told ([Testing](Testing.md#fakes)).
`tests/Unit/Rates/{Converter,Decimal,RateSources}Test` hold the maths and each source's unit;
`tests/Feature/Rates/{RateUpdater,RateRuns,PaymentRate}Test` the runs, the first rate, the spike guard, freshness,
alerts and the payment rate; `AdminRatesApiTest`, `AdminCurrenciesApiTest` and `BotAdmin/OwnerRates*Test` the doors. A
test of something priced in a currency usually sets a manual rate through `RateUpdater::configure()`
(`['currencies' => ['USD' => ['enabled' => true, 'sources' => ['manual'], 'manual_rate' => '100000']]]`), which tells
the repricer as the owner's save does.

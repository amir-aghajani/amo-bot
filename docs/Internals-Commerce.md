[فارسی](fa/Internals-Commerce.md)

# Internals: commerce

Plans and prices, discounts and rewards, orders, the checkout, payments and settlement, the wallet, referrals, the agency
and the customers themselves — `app/Modules/{Catalog,Orders,Payments,Discounts,Rewards,Referrals,Agency,Users}`. This
page is how they fit together and why; what an owner sees of each is on its own page ([Plans](Plans.md),
[Orders and payments](Orders-And-Payments.md), [Discounts](Discounts.md), [Referrals](Referrals.md), …).

## The modules

| Module | What it owns | Open first |
| --- | --- | --- |
| Catalog | plans, categories, what can be sold right now | `PlanService`, `ServerSelector`, `PlanCategoryService::catalogue()` |
| Orders | the order lifecycle, the one pricing, request keys | `OrderService`, `Pricing`, `DTO\Quote` |
| Payments | payment methods and gateway drivers, settlement, the checkout | `Checkout`, `PaymentService`, `PaymentActions` |
| Discounts | codes, sales, a customer's own percent, loyalty tiers | `DiscountCodes`, `Discounts`, `Loyalty` |
| Rewards | giving a prize, gift codes, the lucky wheel, cashback, the nightly draw; the gifts that come with a plan ([below](#gifts-that-come-with-a-plan)) | `Rewards::give()`, `Cashback`, `LuckyWheel`; `GiftPromises`, `OrderGifts`, `GiftGiving` |
| Referrals | invite codes, commissions, start gift, plan reward, fake-referral alerts | `ReferralService`, `ReferralGifts` |
| Agency | agent levels and requests, agents' bots, their prepaid traffic | `AgencyActions`, `TrafficPool`, `AgentBots` |
| Metering | services paid as they are used: the meter, its charges, their monthly orders ([below](#pay-as-you-go)) | `Meter`, `MeterUsageTask`, `UsageRollup` |
| Users | customers, the wallet ledger, groups, uploaded pictures | `Customers`, `WalletService`, `UserActions` |
| Rates | the exchange rates a price or a payment in another currency reads ([Internals: exchange rates](Internals-Rates.md)) | `ExchangeRates`, `Support\Converter` |

Every row of these modules belongs to one shop (`BelongsToBot`: the main bot's or an agent's), so the same services
serve every shop; servers, agency levels and the agents' traffic ledger are the installation's. Which module may name
which is an exact map in `tests/Unit/Core/LayersTest`. Two choices worth knowing:

- **The checkout lives in Payments, not Orders.** Paying is the wallet's shortfall and a gateway's next step, over
  `PaymentService`, which hands paid orders to `OrderService`. Orders calls no Payments service.
- **Loyalty lives in Discounts.** A tier's discount is one of the automatic discounts; its extra cashback is read by
  `Rewards\Services\Cashback`. Rewards depends on Discounts, never the other way. The users table shows and filters
  the tiers without Users naming Discounts: Users owns the contract `Contracts\CustomerTiers` — `tiersOf()`, each of a
  page's customers' tier in one aggregate query, and `narrow()`, a users query cut to `loyalty=<tier id>` or `none` —,
  and `Discounts\Services\LoyaltyStandings` implements it (bound in `bootstrap/container.php`), so `UserDirectory`
  gives every `UserRow` its `loyalty`. A customer who goes without the perks (`Perks`) is on none there, and in
  `LoyaltyTiers`' counts; those who spent nothing are counted on the tier the filter puts them on, the one
  `Loyalty::tierFor()` gives 0 Toman (of two from 0, which the form refuses but the table allows, the later).

## The purchase path

```
catalogue ── PlanCategoryService::catalogue() → ServerSelector::offers()     what can be sold today
price ────── Pricing::purchase() → Quote                                    base, automatic discount, code
gifts ────── GiftPromises::purchase() → GiftPromise                         what comes with it, at that price
checkout ─── Checkout::pay()                                                one for the bot and the website
  order ──── OrderService::openPurchase() → open()                          find or make, under the user's row lock
               OrderGifts::keep()                                           its gifts written with it
  payment ── PaymentService::createForOrder()                               within the method's bounds
               wallet: settle() in one transaction (debit, payment → paid, order → paid), then deliver()
               card:   a pending payment shown a card (PaymentCards::pick()); the receipt later → approve() → settle()
deliver() ── claim (paid → processing) → ReferralService::reward()
               → OrderGifts::decide() → ProvisioningService → fulfilled() in the same transaction
               then OrderRewards::delivered(): cashback, loyalty and the gifts still due, after the commit
               and ReferralService::purchased(), however the delivery ended
```

The bot (`Telegram\Handlers\CheckoutScreen`) and the website (`Store\Services\CustomerCheckout`) only render the
`CheckoutResult`; neither has rules of its own. Renewals, top-ups, an agent's traffic and extras take the same road
through their own `open*()`.

## Pricing

`Orders\Services\Pricing` is the only place a price is worked out — the bot, the website and automatic renewal all ask it:

1. **The base** — the plan's price for this customer (`Buyer`): its price, its first-purchase price while they have bought
   nothing (`Order::boughtBy()`, [below](#which-purchase-was-the-first)), its agent price for an agent or a «همکار» group,
   whichever is lowest; an extra's price as offered (with step 2, `Pricing::extraOffer()`, which is also what the bot's
   extras buttons show); a service the customer builds, its GB and its days each priced whole at its tier's rate, the two
   added (`custom()`, [below](#a-service-the-customer-builds)).
2. **The automatic discount** — the largest of a running sale, the customer's own percent and their tier's
   (`AutomaticDiscounts::best()`). Never added together — the owner's decision: one automatic discount, then a code.
3. **The code** — applied to what step 2 left (`DiscountCodes::apply()`).

Whole Toman, never below zero; an order at zero is "free" and the shop's wallet row settles it whatever method was
picked. Wallet top-ups and agents' traffic are never discounted (`OrderType::FOR_THEMSELVES` lists the kinds a discount,
loyalty, cashback and the draw care about). The resulting `Quote` is written onto the order (`pricing`, `discounts`,
`discount_amount`, `discount_code_id`), so an order keeps the price it was made at whatever changes later.

### A service the customer builds

«سرویس دلخواه» ([Custom services](Custom-Services.md)) is a purchase without a plan. `Catalog\Services\CustomServices` is
its whole rule: offered in the main shop alone while switched on, both tier lists sell and one of its servers can take a
client (`ServerSelector::wholeServer()`) and sells no fixed packages (a server that does is refused in its settings,
`Catalog\Forms\BuilderServers`, and at checkout, `CustomServices::PACKAGE`); each quantity (`Enums\CustomQuantity`:
traffic, days) within its bounds — the least never below the first tier, so whatever is in bounds is priced —, the whole
of it at its tier's rate (`DTO\PriceTiers::unitPrice()`; `quote()` → `DTO\CustomPrice`).

`Pricing::custom()` takes that as the base and treats
it as an extra of a plan-less service is treated: `AutomaticDiscounts::best(null, Purchase, …)` (a sale of every plan
only) and a code judged for `CodeTarget(Purchase, null, null, server)`. `OrderService::openCustomPurchase()` makes the order —
`plan_id` null, `server_id`, `traffic_bytes`, `days`, `client_name` in its shape, so the open one of the same is found
and a key's order must match; `devices` (the builder's) beside it, a setting rather than what the customer asked for, so
an admin changing it neither turns a request made again into another one nor leaves the open order behind (it takes the
devices now); `Order::package()` hands delivery its own GB, days and devices, and `ProvisioningService::provision()`
makes it on the server whole (`ServerSelector::builtOn()`). `Order::packageName()` is the one wording of what an order
buys wherever a plan's name is printed (the report group, the panels' payments and dashboard): the plan's name, or
«سرویس دلخواه · ۵۰ گیگ · ۳۰ روز». The bot's flow is `Telegram\Handlers\CustomServiceHandler`, the website's
`Store\Api\CustomServicesController` over `CustomerCheckout::customQuote()` and `buildService()` — a purchase named as a
plan's is (`CheckoutScreen::requestedName()`, `CustomerCheckout::clientName()`).

A service without a plan (`CustomerRenewal::picksPlan()`: built, or added by its link) renews on a plan its customer
picks or, while `CustomerRenewal::buildable()`, with a package built. `Pricing::renewal()` takes either what it renews
with — a `Plan` (its renewal price: an agent's, never a first purchase's) or a `CustomPrice` — and prices a package as
`custom()` does, but as a `Renewal`: `best(null, Renewal, …)` and `CodeTarget(Renewal, null, null, the service's server)`
(`Pricing::built()` is the path both share). `OrderService::openCustomRenewal()` is `openRenewal()`'s twin — `plan_id`
null, `traffic_bytes`, `days`, `renewal_method` in its shape, `devices` beside it —, both through `openRenewalOf()`: the
service's row locked and `renewalUnderWay()` asked in the order's transaction (its owner's renewals only: one a previous
owner left is never delivered onto it, so it holds nothing — `AutoRenewal::claim()` counts the same way). A checkout
orders what its preview shows with `openPreviewed()`, which picks the twin by what the `DTO\RenewalPreview` renews
with. `ProvisioningService::renew()` adds `Order::package()` and writes no plan onto the service, so it keeps picking;
`AutoRenewal` never offers it.

### Which purchase was the first

"Has bought" has three readings, each in one place on `Order`:

- `bought()` and `boughtBy()` — a purchase paid and not given back (`KEPT`), a free plan included, never a service
  given free nor a usage plan with no fee — decide first-purchase prices and first-purchase codes. A refund undoes the
  purchase, so a customer whose only purchase was refunded is a newcomer again.
- `keptPurchases()` — the same, with a price above zero, and a month's `usage` order of 1 GB or more
  ([below](#pay-as-you-go)) — is what money-like rewards read: a referral's first purchase
  for the start gift, the plan reward's buyers, the alert on many referrals none of whom bought, and the wheel's
  buyers-only rule. Neither a free plan nor a purchase refunded since unlocks them.
- `paidPurchases()` — the same as `keptPurchases()`, and those refunded since — makes a customer no newcomer for the free
  test accounts: their newcomers-only rule and the tests list's «خرید کرد». Both also count 1 GB of usage charges that no
  month's order gathered yet (`UsageRollup::toBill()`).

A first purchase is decided again at delivery: `OrderService::carryOut()` asks `assertFirstPurchase()` of every order
before it delivers anything. An order made at the first-purchase price, or with a code for a first purchase only (its
discount line's `DiscountLine::$firstOnly`), is not delivered when another purchase of the customer's, still kept, was
paid before it — of two ordered so before either was paid, the one paid second is closed and its money goes to the
customer's wallet (`FirstPurchaseUsedException`,
[an order refused by the shop's own rule](#an-order-refused-by-the-shops-own-rule)).

Which purchase was paid first is written down as each is paid, never worked out from the clock: `paid_at` holds whole
seconds, and one written before a lock may be older than what committed meanwhile. `OrderService::markPaid()`, inside the
settlement's transaction, gives a purchase the customer's next place in line, `orders.paid_turn` (`User::takePaidTurn()`:
the time in microseconds, or one past the last place taken, `users.last_paid_turn`), under a lock on the customer's row —
taken after the order's and the payment's, as a refund's wallet line and a commission take it —, so whichever is judged
second finds the other's place committed. A month of usage takes one as its order is made. `OrderService::boughtBefore()`
is the one question asked of it — is another purchase, kept, at an earlier place? —: by a first-purchase price and code,
by a gift for a first purchase (`OrderGifts::decide()`) and, among purchases with a price, by a referral's gifts
(`ReferralGifts::purchased()`). The place is kept, not the verdict: a refund takes the earlier purchase out of the line
and the next one is the first, with nothing to rewrite, and two accounts made one are one line by the times they paid.

### Discount codes

A use is an order made with the code that is neither cancelled nor refunded, so an unpaid order gives its use back when it expires — sooner for coded orders (`DiscountSettings::holdMinutes()`, `ExpireOrdersTask`) —
and a paid one when it is refunded. A quote counts uses leaving out the customer's own pending orders (their checkout
may be reopening one); the order that takes the use counts again under the code's row lock (`DiscountCodes::reserve()`,
inside `OrderService::open()`), so the last use goes to one customer. That lock is taken before the transaction reads
anything plainly (`DiscountCodes::lock()`), so the count itself is a plain read: a locking one would hold the gap beside an
unused code's orders, where another code's first order goes, and orders with unused codes made at once would deadlock.
When the only use left for the customer is held by another unpaid order of their own, the refusal names that order
(`DiscountCodes::HELD_BY_YOU`): paying it uses the code there, and its payment time running out frees it.

A code may be deleted while no order but a cancelled one was made with it; one whose orders were all refunded is kept for
their history, with a refusal of its own (`DiscountInUseException::refunded()`). Wrong codes are rate-limited per customer
(`DiscountCodes::tried()`).

Codes and sales share `Models\Concerns\DiscountScope` (kinds, plans, window) and `Services\DiscountForm` (their forms' common
fields, `plans()` among them: both lists sent empty is refused). Their plans are `plan_ids` and `category_ids` together
(`takesPlan()`: a plan named, or one filed under a category named as the plan is now — the category `DTO\CodeTarget`
carries for a code, and `AutomaticDiscounts::best()` is given for a sale; neither named is every plan); that part is
`Models\Concerns\PlanScope`, which the gift offers use too.

**A code that is one customer's.** A gift of an order may be a code (`DiscountCodes::gift()`, `gifted` true: `GIFT-` and six
letters, good once): for its buyer alone (`discount_codes.user_id`; anyone else reads it as no code at all), or for a
friend's first purchase (`not_user_id`; its buyer is refused in the words of `FOR_A_FRIEND`). `ownOf($user)` lists the
codes an account was given that are good still — their own first, then a friend's —, for the bot's buttons and the Store API,
each worded by `own()`. The codes list leaves them out (`page()` with `gifted=1` lists them alone), and `pruneGifted()`,
called by `ExpireOrdersTask`, deletes those that ended `GIFTED_KEEP_WEEKS` (8) ago with no order but a cancelled one: found
plainly and deleted one by one, since one delete of them all would lock the codes and the orders it reads until its end.

## How a price is shown

Prices are worked out and kept in whole Toman; how a customer reads one is the shop's display, «نمایش قیمت»
([Bot settings](Bot-Settings.md#prices)), each shop its own. **Customers read the shop's display; admins read full
Toman**, and nothing stored is ever written in a display.

- **The style** — `App\Support\Prices\PriceStyle`, pure: a currency (`PriceCurrency`: Toman, or Rial at ten to the
  Toman), the trailing zeros it drops (0 to 6) and the unit's words (16 characters at most; blank, the number alone).
  `format()` («۸۸۰ ت») and `number()` (the figure alone) work on digit strings, never a float — what the zeros leave is
  shown as a fraction, never rounded —, and isolate a Latin unit (U+2068 … U+2069); `read()` turns what a customer typed
  into whole Toman, or null; `showsFullToman()` says whether the style shows every amount as `Money::format()` does.
  `canonical()` is that full Toman: `canonical()->format(x)` is `Money::format(x)` for every x.
- **The settings** — `Settings\Services\PriceSettings` (the `prices` group): two styles, «نمایش سفارشی» (Toman, three
  zeros, «هزار تومان» by default) and «نمایش اصلی» (full Toman), and which one each place shows (`PriceSurface`: the
  bot's messages, its buttons, and the web — the mini app, websites and the Store API, one place) — «اصلی» everywhere
  by default, so nothing changes until the admin chooses. A style kept with any field the form would not take now falls
  back whole to that style's defaults (`PriceStyle::fromArray($data, $fallback)`): zeros never stand under a unit chosen
  for others.
- **The one door** — `Settings\Services\PriceDisplay`: `style(PriceSurface)`, `messages()`, `buttons()`, read through
  `Settings` each time in the shop the code runs in (`CurrentBot`), so a save shows at once and no shop's display leaks
  into another's. Code that speaks for another shop runs in it, as it does for texts.

**Where a style is chosen.** At the call site, and passed down: the bot's handlers take `PriceDisplay::messages()` for
what they say and `buttons()` for their buttons; the Store API takes `style(PriceSurface::Web)` for what it words, and
`GET /` answers that style's `toArray()` as `price_display`. A helper an admin's screen calls too takes an optional
style, full Toman without one: `Telegram\Messages::balance()` and `credit()`, `Rewards\DTO\Reward::words()`,
`AgencyTermLines`. A notice (`CustomerNotifier` — the bot, the feed and the email alike) is worded in the message style
of the recipient's shop when it is sent.

**The customer's style of the current work** — `CustomerPriceStyle`, held like `CurrentPrincipal`. The doors set it with
`run($style, $work)`: the bot's dispatcher for a customer's update (the message style), the Store API's
`StoreMiddleware` for either door (the web style). `without($work)` clears it for admin work reached inside one: a
`ForAdmins` handler (the management, `/broadcast`, `/emoji`), `StaffMiddleware`'s admin API. It is read only by
wording that is a customer's alone and is reached through code that carries no style, as
`CustomerPriceStyle::orCanonical()` (full Toman outside a customer's work) — or the style a caller passes, where the
helper takes one (`boundsInWords()`, `topUpBounds()`): a discount code's least order
(`DiscountCodes::judge()`), a way to pay's bounds (`PaymentMethods::boundsInWords()`,
`MethodUnavailableException::outOfBounds()` — its `kept()` words them in full Toman again for the order it cancels),
the top-up's bounds (`OrderService::topUpBounds()`), an extra not on offer (`CustomerExtras`), money sent
(`WalletTransfers`' refusals) and a website checkout's refusals (`Store\Exceptions\CheckoutRefusedException`). No style
is threaded through `Pricing`, `CustomerRenewal`, `Checkout` or `PaymentService`.

**Never in a customer's display:**

- what admins read — the panels, the bot's «⚙️ مدیریت», the report group, messages to admins, the website's admin API:
  `Money::format()`, as ever;
- a sum paid to the digit — a card transfer's, a gateway's and the fee inside it, a pending payment's reminder
  (`TextCatalog::EXACT_AMOUNTS`), the page a gateway returns the customer to (`Payments\Controllers\ReturnPage`), and
  `%amount_rial%`, `%amount_digits%` and «کپی مبلغ»;
- text kept for later — a refund's wallet line (`RefundQuotes`), the draw's outcome (`Lottery`), an order's notes.

**What a customer types** in the bot — a top-up, money sent — is read in the message style (`TypedAmounts::read()`
given a `PriceStyle`, which asks `PriceStyle::read()`): a number alone or with the style's unit counts in the unit shown;
«هزار» and «میلیون» count as themselves; a Toman or Rial word that is not the unit counts in its own currency. In a
style of whole Rial an amount that is no whole Toman says so (`TypedAmounts::NOT_WHOLE_TOMAN`). Before money moves, the
confirmation (`TextCatalog::MOVED_AMOUNTS`) says the full Toman beside the styled amount unless the style
`showsFullToman()` (`Messages::moved()`). The Store API reads every amount as whole Toman (`Input::amountOf()`): a website
and the mini app read what their customer types themselves.

**The mirror.** The panels and the mini app format and read with `resources/panel/src/lib/prices.ts` (`formatPrice()`,
`readPrice()`, `showsFullToman()`), and the panel reads the settings and warns of a unit that says other than its
numbers with `lib/price-display.ts` (`unitProblems()`; the bot's «💲 نمایش قیمت» card warns alike). PHP and TypeScript
are held to one file, `tests/Fixtures/prices.json`, byte for byte, and a leak walk holds every customer path to its
display ([Testing](Testing.md#guards-beyond-the-tests)).

## Prices in another currency

The ledger stays Toman: `orders.amount`, `payments.amount`, the wallet, cashback, commissions, loyalty, card caps,
refunds and reports. A currency enters at two edges — a price written in it becomes Toman at the shop's rate, and a
payment method whose gateway asks in it is asked the order's sum there — through `Rates\Services\ExchangeRates`, never a
source ([Internals: exchange rates](Internals-Rates.md)). What an owner sees is [Plans](Plans.md) and
[Exchange rates](Exchange-Rates.md).

**A plan's prices.** `plans.price_currency` («ارز قیمت», `IRT` by default) and `base_prices` — the price, first-purchase
and agent prices as written in it, decimal text at its scale (`Plan::basePrices()`, null for a Toman plan) —; the Toman
columns (`price`, `first_purchase_price`, `agent_price`) stay the **effective** prices every reader uses, what
`base_prices` come to at the pricing rate rounded up to the owner's step, with the rate and step they were worked out at
(`priced_rate`, `priced_step`). `fixed_prices` («قیمت ثابت ارزی», `Plan::fixedPrices()`) is the regular price in other
currencies, charged as written by a method in that currency. `PlanService` saves them: the amounts read in the plan's
currency (`Converter::amount()`), the Toman worked out and stamped, a special price still counting only while below the
price after rounding, a Toman past `PRICE_MAX` refused; a plan in a currency not usable now refused when it is new,
changes currency or changes its prices; a foreign plan's save that leaves `price_currency` out refused (`OUT_OF_DATE`:
an old form would send Toman read as dollars), and so is one whose written prices could not be read sending back its
Toman as them (`TOMAN_SENT_BACK`); a currency change must write the prices anew — the same numbers in a new currency are
refused (`Catalog\Forms\ListCurrency`), and its specials and own extras are sent again. The bulk price change applies a
percent to the written amounts (rounded to the currency's decimals, then the Toman worked out again), refuses a fixed
Toman change on a foreign plan, and leaves fixed prices alone. As the rate moves, `PlanRepricer` keeps the Toman
([Internals: exchange rates](Internals-Rates.md#when-a-pricing-rate-moves)).

**Extras and the builder.** The shop's extras list has one currency (`extras_currency`, `ExtrasSettings`), the builder's
tiers one (`custom_currency`, `CustomServiceSettings`) — `Catalog\Forms\CurrencyChoice`; a change to a currency not
usable refused, and one that keeps the same numbers too —; a plan's own extras are in the plan's currency. They come to
**whole Toman**, never the owner's step (`SellingCurrencies::wholeToman()`): an extra's unit — which a customer's amount
multiplies, as the mini app's `expected_amount` does —, a preset at its own price, and a built service's total, its GB
and days added in the currency and turned into Toman once (`CustomServices::quote()`). A price past `PRICE_MAX` at the
rate now refuses that quote (`CustomerExtras::TOO_MUCH`, `CustomServices::TOO_MUCH`).

**What sells.** `Catalog\Services\SellingCurrencies` judges it from the currency's state, read once a request — never a
mark on the plan: Toman always; another while usable — and a plan only while stamped at the rate and step now
(`sells()`). Its refusals are the customer's words (`refusal()`, `planRefusal()`: a `CurrencyUnavailableException`, or
`PlanUnpricedException` for a usable currency whose Toman cannot be worked out) and the owner's (`reason()`,
`planReason()`, the panels' `unsellable_reason`). Asked where something new is sold: `ServerSelector` (the lists, and
`resolve()` for a sale at the plan's price — not a paid order's delivery, nor a staff order that names its own price,
`ManualOrders`' `priced: false`), `CustomerRenewal` (the plans offered, the service's own), `AutoRenewal` (no charge,
the service reminded of its end instead; its switch refused in the currency's words), `CustomerExtras` and
`CustomServices`. `Plan::purchasable()` and `onSale()` know nothing of it. Gifts and prizes still go, and a paid order
is delivered.

**Exact prices and the order.** `Catalog\Services\ExactPrices` says what a price comes to exactly in currencies other
than Toman, before any discount — `plan($plan, $tier)` (its own currency's `base_prices` while usable, and each fixed
price whatever its currency's rate; a fixed price for a first-purchase or agent tier takes that tier's share of the regular Toman, rounded
up), `extra($kind, $quantity, $plan)` (devices none: prorated, a payment converts their Toman), `build($gb, $days)`.
`Pricing` puts it on the `Quote` (`withExact()`: `offers()`, `renewalOffers()`, `built()`, `extra()` with its
quantity); `Quote::priced()` takes the discounts' share off each — exact × `amount()` ÷ base, rounded up to the
currency's scale; empty for nothing to pay — and `attributes()` writes it as `orders.priced` (`Order::pricedText()`,
sorted JSON or null; `pricedIn()` reads it). `OrderService::open()` reuses an open order only at the same `priced` too.

**A method's currency.** `GatewayDriver::currency($settings)` — Toman for most drivers (`Drivers\InToman`), dollars for
NOWPayments, OxaPay, Crypto Pay and CoinPayments, Stars (`Currency::XTR`) for Telegram Stars; a driver may carry a rate
of its own (`Contracts\OwnRate`: NOWPayments' `usd_rate`, 0 for the shop's; Stars', worked out of the shop's dollar) —
`GatewayRegistry::currency()`, `ownRate()` ([Drivers](Drivers.md#a-payment-gateway)). `PaymentMethods`
offers such a method only while it can ask (`asksNow()`: its own rate, or its currency usable — a free order whatever),
refuses it otherwise (`MethodUnavailableException::currency()`), and `asks($method, $order)` / `asksFor($method, $toman,
$priced)` say what it asks: the exact amount in its currency when `priced` has one, else the Toman converted at its own
rate or the currency's payment rate (`ExchangeRates::paymentRate()`, **without** the markup), rounded up to the scale —
a `DTO\MethodAmount` (currency, amount, rate: what it was converted at, or what the exact price was worth). A Tether
price is no dollars: a dollar method converts it. `PaymentService::newPayment()` keeps it on the payment
(`payments.currency`, `currency_amount`, `currency_rate`, `worth`; `inCurrency()`), and a never-opened online payment
reused is asked again (`openOnline()`); `OnlineRequest` carries the payment's columns to the gateway, never worked out
again. `payments.amount` stays the order's Toman.

**What a payment was worth.** `Payment::worth()` — its `amount` for Toman; for a foreign one `worth`
(`MethodAmount::worthAt()`: the sum at its rate, rounded down to whole Toman, never above `amount`), computed for a row
that lacks it. It is what money a payment brings back counts: a late payment credited to the wallet
(`PaymentService::settleOnline()`), a renewal not delivered (`OrderService::notRenewed()`), a top-up's credit and its
refund's debit, a refund (`PaymentService::givesBack()`: worth less the cashback and the gifts' wallet credit), a prorated refund (`RefundQuotes::net()`:
the order's amount or its paying payment's worth, the lower, less cashback), cashback (`Cashback::paid()`) and a
referrer's commission (`ReferralService`). The shop's takings count it too — `Payment::takings()`,
`COALESCE(worth, amount)`: the dashboard's revenue and series (`DashboardStats`), the payments list's sums
(`PaymentDirectory`), the daily report's takings and per-method lines (`DailyReport`) —; what counts the price sold at
stays on the order: «فروش», loyalty, an agent's monthly minimum. `OrderDirectory` gives an order's `priced`,
`PaymentDirectory` a payment's `currency`, `currency_amount`, `currency_rate`, `worth`, `cashback` and `refund_amount` —
what its refund would put in the wallet, `givesBack()`'s own sum, never worked out again —, and `commission_back`, the
commission a top-up's refund takes out of the referrer's wallet (`ReferralService::takeBack()`); the panels' and the bot's
refund questions say the foreign sum, its rate and what goes back.

**Tests**: `ExactPricesTest`, `PlanCurrencyTest`, `PlanRepricerTest`, `CurrencySellabilityTest` (`tests/Feature/Catalog`),
`QuotePricedTest`, `PricingExactTest`, `OrderPricedTest`, `NowPaymentsRatesTest`, `ForeignPaymentWorthTest`,
`StoreCurrenciesTest`, `BotForeignCurrencyTest`, `StarIsNeverPricedInTest`.

## Orders and the checkout

### The open order, found or made

`OrderService::open()` finds the customer's payable order of the same shape at the same price, code and exact prices
in other currencies (`priced`, [above](#prices-in-another-currency)), or makes one,
under a lock on the customer's row — two taps make one order. The same price is the same kind of price too (`pricing`):
an order at the first-purchase price is refused at its delivery once another purchase came first, so it never answers a
checkout at the plan's own price of the same sum. One support made (`created_by`) is never the customer's. An order found
takes the discount lines this checkout showed. The shape is what the order buys: the plan and its server
or its service, an amount, a built package (its GB and days), a client name, a renewal's method (`renewal_method`: a
renewal by another method is another order; an automatic renewal's is the admin's default,
`OrderService::createRenewal()`). An extra's is its service and what it adds; the service's plan rides beside it (shown
as the order's plan), so a request made again after the service got a plan is still the same one.

A renewal or an extra is opened under its service's row lock while the service is still the customer's (`OrderService::holding()`: refused as
`ServiceTransfers::MOVED_ON`, or `SERVICE_GONE` once its row is gone), so a transfer at the same moment sees the order
(its open-order check runs under the same lock) and a screen drawn before a transfer orders nothing. Support's transfer
cancels the giver's unpaid ones (`ServiceTransfers::cancelLeftOrders()`, through `PaymentService::expire()`); one it
left open — its receipt in review — is neither paid (`PaymentService::createForOrder()`) nor delivered
(`OrderService::carryOut()`, and again under the service's hold for a delivery under way as it is handed on,
`ProvisioningService::renew()`/`addExtra()`; `ServiceChangedHandsException`: what they paid goes to their own wallet, as
a first purchase's paid second does, and they are told the service is no longer theirs) — `Order::serviceChangedHands()`.

### A request sent again

The website sends an `Idempotency-Key` with every ordering request: the order a key came to answers the same request
made again, whatever happened to it since (paid, delivered, cancelled, a new price). While that order may still be paid the
repeat must be the same request, by the way to pay the key remembers, so it is never paid another way; once it can be paid no
more — paid, its receipt with support, or closed (`CheckoutTurns::decided()`) — it is the answer for the same plan, service or
amount, whatever way to pay, code, location, name or renewal method is named now and whatever a gate of the mini app says
since; another plan or service under the key is refused all the same.

Requests with one key are served one at a time (`Store\Services\CheckoutTurns`): a second waits for the first, or is a `429` saying the first is
still under way, so it is never judged before the first has done its work. Beneath that, the `request_keys` unique row and
the order's compare-and-swap settle a race that comes all the same; the loser describes the winner's result
(`Checkout::standing()`). A keyed request makes no new order while the customer has `OrderService::UNPAID_MAX` unpaid
ones (each may hold a receipt picture on the host).

`open()` is one transaction tried again on a deadlock, and it looks for the open order plainly, then locks it by its id and
asks again whether it may still be paid: a locking search holds the gap beside the customer's orders, where another new
customer's order goes. The gifts of a plan bought or renewed are no part of the shape: an open order found takes what its
latest checkout showed, and a key's request is held to the gifts its order keeps ([below](#kept-with-the-order)).

### Statuses, and one delivery

Statuses (`OrderStatus`): pending → paid → processing → fulfilled | failed, or cancelled unpaid, or refunded. The
reading lists live on `Order`: `SOLD` (a sale), `KEPT` (paid and not given back — a sale or a failed delivery), and the
scopes `bought()`, `spending()` (what loyalty and the draw count — each order at `keptAmount()`, its amount less
`refunded_amount`, as the daily report sums it too), `payable()`, `expirable()`, `stale()`, `stuck()` (support's
queue).

**Every move is a compare-and-swap** (`Core\Database\Transitions`): one payment pays an order; only the process that
claims it (paid → processing) delivers it, so support's approval racing the auto-approve timer, or two retries, never
deliver twice. The order is marked fulfilled in the same transaction that writes what it delivered, and outcomes are
reported to the group in that transaction.

**A delivery left by a dead process** is found by the order's `updated_at` (`OrderService::isStale()`,
`Order::stale()`), and `ResumeDeliveriesTask` finishes it as a retry would — never a failed delivery, which waits for
support:

- a paid order nobody claimed for `STALE_PAID_MINUTES` (10): its process died before it began;
- a processing claim untouched for `STALE_PROCESSING_MINUTES` (18): its process died on the way. A delivery at work
  shows it is alive by its **heartbeat**: before a call to a panel, once the order has gone 60 seconds untouched,
  `ProvisioningService::beat()` touches it — quietly (`ChangeFeed::quietly()`), and only while it is still processing
  with the moment this delivery last wrote. The longest a live delivery leaves its order untouched is that minute and
  one call on the slowest panel a server may have (`ProvisioningService::LONGEST_SILENCE`, about 17½ minutes);
  `STALE_PROCESSING_MINUTES` is that in whole minutes, and one more. A delivery that went quiet longer and was taken
  over finds its beat refused: `DeliveryTakenOverException` stops it before its next panel call, `carryOut()` leaves
  the order to the process that has it, and an agent's traffic it drew stays drawn — it is that delivery's
  (`OrderService::withTraffic()`; `TrafficPool::draw()` never draws twice for one order).

**What a payment earns its customer's referrer** goes with the delivery (`OrderService::carryOutEarning()`): the
commission once the order is claimed, the first purchase's gifts once the delivery ended, delivered or failed. Whoever
finishes an order a dead process left — the task, support's retry, a change that finds its renewal on the panel — cannot
know how far that process came and asks again, so each says by itself that it was done: the commission by its row, one a
payment; the start gift by its row, one a newcomer; the plan reward by a mark on the payment (`invoice.milestone_counted`)
written in the milestone's transaction. An order that failed asked as it failed, so its retry does not.

**Whose order it is** is read again behind its row's lock as it is settled, claimed or refunded (`Order::belongsNow()`): a
list, the timer or a slow panel may hold it from before its customer's account was merged into another.

### When an unpaid order expires

Unpaid orders expire after the owner's minutes untouched (`ScheduleSettings::orderMinutes()`, «زمان‌بندی کارها»; the
default of `ScheduleSettings::ORDER_MINUTES`), at `ExpireOrdersTask`'s next run, never while one of their payments may
still settle. That is one rule, `Payment::keepsOrder($lateHours, $reviewHours)`, with its SQL twin
`Payment::whereKeepsOrder()` (a test holds the two to the same cases), asked by `Order::expirable()` (the task's list),
`PaymentService::expire()` (again, under the locks) and `PayDeadline` (no deadline then). A payment keeps its order while:

- **its money may be with support** (`Payment::isWithSupport()`): a receipt in review; a card transfer taken in support's
  private chat — shown no card, it stays support's to approve or cancel, whatever the setting says since; an online
  payment held and still waiting; a card payment a bank deposit was held for, its customer blocked
  (`Payment::DEPOSIT_HELD`, written by `Deposits::held()`);
- **its gateway holds money of it** not settled yet (`OnlinePayments::hasMoneyIn()`), kept no longer than `reviewHours()`
  after its page closed;
- **the shop still asks its gateway about its page** (`OnlinePaymentsTask`): open, or closed within
  `ScheduleSettings::lateHours()` («پرسیدن پس از بسته شدن صفحه»), or still pending — the task closes each at its first ask
  after the late hours, so one still pending has that last ask due.

A page closes, for all of this, where the task's late pace starts (`OnlinePaymentsTask::askedUntil()`): at its
gateway's `ask_until` when that is later — NextPay, PayPing, PayStar and Vandar, whose verify window outlives the page,
and a payment straight on a blockchain, waited for half an hour past it. A word named on a payment (`named_until`,
below) and money that comes late keep no order. Two gateways move the page's own end (`link_expires_at`) later, through
`Drivers\OnlinePage::openUntil()`: Rikhtam when the coin's address outlives the page (`RikhtamGateway::waiting()`),
AbanGateway when it gives an invoice paid in part more time for the rest (`AbanGateway::awaitingRest()`). A renewal or
an extra of a service that changed hands is asked with no late hours (`Order::serviceChangedHands()`;
`ExpireOrdersTask` lists them with `Order::expirable(0, 0)`): only its open page — and that window — keeps it, and
money after that goes to the wallet.

`PaymentService::expire()` leaves a refused receipt's upload in place;
`ExpireOrdersTask::pruneReceipts()` discards those of orders dropped unpaid once `Deposit::KEEP_DAYS` old. A reminder
(`PaymentActions::remind()`) touches the payment and its order, so the idle time counts from it, and carries
`PayDeadline::soon()`.

A delivery that a panel or a rule refuses fails the order with two notes: `notes`, safe for anyone reading the shop (an
agent, the website's admins), and `diagnosis`, the owner's detail of the panel (its address, its answer).
`OrderDirectory::notes()` picks by who reads. A delivery handed over without configs (a `Both` server whose panel gave
none) keeps why in `diagnosis` of the fulfilled order, its `notes` left null: the owner alone reads it, under «تحویل شد،
ولی» in the order's dialog and on the main shop's purchase report (`ShopReports::purchaseText()`).

### A renewal and what it replaces

A renewal order keeps the renewals ahead its checkout showed (`replaces_seen`, the
door's `$replacesSeen` to `OrderService::openRenewal()`/`openCustomRenewal()`/`openPreviewed()`: no part of its shape, so
an open order found takes the latest checkout's — the website's `CustomerCheckout::asSeen()` refuses a key's replay
whose open order did not see what is ahead now) and its delivery replaces those alone
([Internals: services](Internals-Services.md#the-renewals-ahead-are-replaced)). The orders it replaces are marked
`taken_back_at` and `replaced_by` in its delivery's transaction and stay fulfilled — no money moves, and
`OrderService::renewed()` gives an agent's pool back each one's traffic left (`TrafficPool::LINE_REPLACED`).

A delivery that finds another renewal ahead (`RenewalAheadUnseenException`, before anything is sent to the panel) is not
failed for support: `carryOut()` hands it to `OrderService::notRenewed()`, which in one transaction moves the order
processing → cancelled with the reason as its `notes` (`RenewalAheadUnseenException::REASON`, worded for support) and
its `sending` cleared, marks the payment that paid it as gone to the wallet — its `note` the reason, its `invoice`
`to_wallet` and `not_renewed` (`Payment::wentToWallet()`, `Payment::notRenewed()`) —, credits its amount
(`LINE_NOT_RENEWED`; nothing for a free one, its payment left at `0.00`), takes the referral commission it earned back
out of the referrer's wallet (`ReferralService::takeBack()`: left standing, and logged, once spent) and tells the report
group's wallet topic (`ShopReports::renewalNotDelivered()`); then the customer hears it
(`CustomerNotifier::renewalNotDelivered()`, a `PaymentCredited` notice worded by what paid it:
`ServiceCard::notRenewedTexts()`). An agent's traffic drawn for it was given back already (`withTraffic()`), and
automatic renewal sends no failure for it.

`Checkout::pay()` answers such a wallet renewal `CheckoutResult::cancelled()`,
as it answers a key's replay of an order cancelled since: the bot says it with `CheckoutScreen::toWallet()` (and
«پرداخت دوباره» on it too, `PurchaseHandler::reopen()`), the website with `CustomerCheckout::landed()` — a `409` in the
customer's words (`CheckoutRefusedException::notRenewedWords()`: back to the wallet, paid into it, or none), for a
replay too and for an order settled `closed` within the same request; a gateway's return page has a heading and words of
its own for such a payment (`ReturnPage`, «تمدید انجام نشد؛ مبلغ به کیف پول شما واریز شد»).

Support finds no failure to retry: `PaymentActions` refuses cancelling, retrying or refunding such a payment in words of its own («این تمدید تحویل نشد …»),
and the panels and the bot's admin screens say an approval, a retry, a Rikhtam attach, a gateway check or a typed
transaction id that landed a renewal so («… تایید شد ولی تمدید انجام نشد: …»), the dialog left open. `OrderDirectory`
says a renewal's `replaced_by`, `replaced` (`OrderDirectory::replaced()`: one query for a page through `replaced_by`'s
index, the payments screen's rows too) and `plan_was` (the plan it moved the service from, `Order::planWas()`), and
`PaymentDirectory` a payment's `not_renewed`.

### An order refused by the shop's own rule

Two refusals at delivery are certain, whatever support does later: no longer the customer's first purchase
(`FirstPurchaseUsedException`), and a service handed to someone else (`ServiceChangedHandsException`). `carryOut()` closes
such an order as it closes a renewal overtaken, by the same transaction (`OrderService::toWallet()`): cancelled with the
reason, its payment `to_wallet`, the money in the customer's wallet (`LINE_NOT_DELIVERED`), the commission taken back,
the wallet topic told (`ShopReports::orderNotDelivered()`), then the customer (`CustomerNotifier::orderNotDelivered()`, a
`PaymentCredited` notice in `ServiceCard::notDeliveredText()`'s words). The website is answered a `409` in
`CheckoutRefusedException::notDeliveredWords()`, which its payment's `note` says too.

One whose panel may have it already — a try before left `sending` on it, or the panel was found holding it — is not
certain: it fails for support, its notes the exception's `leftToSupport()`. Every other refusal (an agent short of
traffic, no server, a term too long, a sale nobody can say was made) may still be delivered by a retry, and waits for one.

### Why a paid order failed

The customer reads neither note. What they are told comes from `Orders\Enums\OrderFailure::of()`, read off the order:

- `FirstPurchaseUsed` (`first_purchase_used`) — its notes are `FirstPurchaseUsedException::leftToSupport()`'s, by the
  price or by a code's text (`failedSo()`);
- `ServiceChangedHands` (`service_changed_hands`) — its notes are `ServiceChangedHandsException::leftToSupport()`'s
  (`failedSo()`);
- `Delivery` (`delivery`) — any other failure;
- null for an order that did not fail.

The first two are orders [the shop could not close itself](#an-order-refused-by-the-shops-own-rule), or that failed in a
version before 0.13.0: support settles their payment with the customer, and a retry of the latter puts it in the wallet.
`Delivery` waits for support's retry. `Telegram\Notifications\ServiceCard::failedText()` is the customer's text, the
order type's own failure (`PayProvisionFailed`, `RenewFailed`, `ExtraFailed`, `TopupFailed`, `AgencyTrafficFailed`), and
that one text goes to the bot, the website's notifications and email alike
(`CustomerNotifier::paymentSettled()`, `renewalFailed()`; the bot's checkout, `CheckoutScreen`). The Store API sends
the value as `StoreOrder.failure` (`Store\Presenters\OrderPresenter`). A new reason a delivery may refuse for good
is closed by `toWallet()`, with an exception that has its own `says()` and a bot text.

### Orders support makes

`Orders\Services\ManualOrders::make()` is «افزودن سفارش» (`POST /users/{id}/orders`, both panels and — with the
`manual_orders` grant — the website's admins): a purchase for a customer of a plan, or of support's own numbers carried
on the order as a built one's are (`traffic_bytes`, `days`, `devices`, each 0 for no limit — `Order::isBuilt()`,
`Order::package()`), on a server checked up front (`ServerSelector::resolve()` / `builtOn()` — never one that sells
fixed packages for support's own numbers, `ServerSelector::PACKAGES_ONLY`; a plan's there is its package), in an agent's
shop against their pool (`Bot::trafficRefusal()`: no unlimited quota, nor more than is left) and never on a server or of
a plan the owner keeps from it (`Bot::hidesServer()`, `Plan::$hidden_by_owner`), named by `ClientNaming::chosen()` (a
buyer's typed-name rules, whichever ways the shop offers), refused for the actor's own account
(`ActorRefusedException::ownOrder()`), for an agent's shop whose selling is suspended (`Bot::sells()`, on `status`,
whoever asks — the owner too, who opens it again first: `SellingSuspendedException::OWNER`) and for a wallet short of
the amount (`Checkout::shortfall()`). `OrderService::openManual()` makes it anew — never an open order of the same shape
found — with `created_by` (the actor's name) and `support_note`, its `Idempotency-Key` kept in `request_keys` as a
website's is; a key that came to an order answers with it before anything stateful is asked (a suspension since, the
wallet it emptied, the name it took) — but one still pending with no payment at all, its process dead between making it
and paying it, goes on to be paid. `PaymentService::payBySupport()` then settles it at once under the actor's name,
as the wallet's checkout does — the wallet row (charging the customer — refused up front while the wallet is switched
off —; taking nothing for a free one) or the built-in **outside** row (`Drivers\Outside`, money taken outside the shop)
— and delivers it; a wallet spent in the same moment cancels the order and refuses. The customer is told once it is
fulfilled (`CustomerNotifier::paymentSettled()`); `ShopReports::purchaseText()` adds who made it — the owner's login as
«پشتیبانی» (`Reviewers::shared()`) — and how it was paid.

A plan's order brings the gifts any purchase of it does ([below](#gifts-that-come-with-a-plan)), unless it is free or
`with_gifts` is false. `ManualOrders::gifts()` (`GET /users/{id}/orders/gifts`) is what the form shows before anything is
made — `OrderService::manualGifts()`, at support's amount, with the picks so far — and answers their `gifts_key`; the
order sends it back as `expected_gifts`, with `gift_picks`, so what was shown is what is given: another promise is a 409
(`GiftsChangedException`) and nothing is made. Each gift says its `kind`: in an agent's shop `traffic` and a free `service`
come out of the agent's traffic with the order's own, and the forms say so beside it.

How it counts falls out of the existing rules, by `pricing` and the payment's method: a free one is `pricing` gift at no
price — no purchase (`Order::bought()`), nothing earned; a wallet one is `regular` at support's amount — a purchase,
spending (cashback, loyalty, the draw, a referral's first-purchase gift), but no commission and no `moneyIn()` (a wallet
payment); an outside one is the same purchase and `moneyIn()` too, earning the referrer's commission. `Order::manualPayment()`
reads which it was (free by its price, else the payment's method) for `OrderDirectory`'s `manual` and the report. The
outside row is never offered at checkout (`PaymentMethods::offers()`) nor listed among the methods or drivers
(`PaymentMethods::all()`, `drivers()`); every shop has one (database/schema.php's rows, `createBuiltins()`, the 0.5.0
upgrade).

## Payments

A payment method is a row: a gateway driver (`Payments\Drivers\*`, registered in `payment.drivers`) with its settings
and a label. The drivers that ship: the wallet (built in, one row per shop, settles at once), the outside row (built in
too, support's alone, above), card-to-card (a manual gateway: shows a card, waits for a receipt), and CubePay,
Zarinpal, AtlasPay, AbanGateway, AqayePardakht, Variza, Bluepal, Rialit, Rikhtam's crypto payments, NOWPayments, Zibal,
NextPay, BitPay.ir, Vandar, PayPing, PayStar, OxaPay, CoinPayments, Crypto Pay (@CryptoBot) and Telegram Stars (online
gateways: the customer pays on their page, and they are asked what came of it — Variza, which answers no question,
tells it by a signed webhook; NOWPayments' signed notice names the payment to ask about; Crypto Pay's signed webhook,
Rialit's unsigned one and Rikhtam's crypto word only make the shop ask; PayStar is verified with what the customer's
return names; Telegram Stars are paid in the shop's own bot and looked for in its transactions
([below](#a-payment-in-telegram-stars)); BitPay.ir is asked with what the customer's return names, or the transaction
id support types from its panel (`Contracts\NamingByHand`, `PaymentActions::transaction()`) —
[Drivers](Drivers.md#an-online-gateway)), and three with no gateway at all, where the customer sends a coin straight to
the owner's wallet on TRON, BNB Smart Chain or TON and the shop finds the transfer by itself (`Drivers\Chain`, online
too — [Drivers](Drivers.md#payments-straight-on-a-blockchain)). Adding a gateway is a driver class, its registration
and its request shapes — see [Drivers](Drivers.md#a-payment-gateway). A card payment may also be approved by a bank
deposit («تایید خودکار واریز»: `Payments\Deposits`, its sources ForApp and Rikhtam — [Payment
methods](Payment-Methods.md#confirmed-by-the-banks-sms)).

### What a method is offered for

Every method has bounds (`min_amount`, `max_amount`): `PaymentMethods::forOrder($type, $amount, $customer)` and
`payable()` offer only a method that takes the amount (`takes()`: within `within()`, and a card method with a card that
has room — `PaymentCards::offers()`, or the customer holds a pending payment of it on an open order of that type and
amount, which asking again reuses whatever its card's room or switch), a null amount meaning any (the website's list without
`amount`, the order's type checked before its price is known).

`allow()` throws the refusal (`MethodUnavailableException`, 422 on `method_id`, in the method's words). It is asked in
one place: `Checkout::pay($user, $method, $type, …)`, the bot's and the website's one checkout, before anything is
ordered (next to `ReceiptsInReview::allowCard()`), at the price — or a keyed order's own amount;
`PaymentService::createForOrder()` holds every payment to the bounds again, for its other callers — a free order is
within any. A payment that finds no card after all (the last room taken meanwhile, or the open payment `offers()`
counted another order's of the same type and amount) leaves nothing to pay: `Checkout::withdraw()` cancels the order
the request made (`OrderService::cancel()`, the refusal its notes) and forgets the key it kept. The bot's
`CheckoutScreen::show()` takes the amount from each caller, and `buy()` draws the checkout again on the refusal,
with the ways that are left; the callers ask `payable()` with no amount first (switched off, or not one for this kind
of order), as `CustomerCheckout` checks the method's type before the quote is known.

`AutoRenewal` renews from the
wallet only a price within its bounds, and `AutoRenewal::renews()` asks the same of the customer's renewal price
(`Pricing::renewalOffers()`, each customer's read once for a page): a service it does not take is not offered the
switch, and `ServiceReminders` reminds it of its end. `PaymentService::payBySupport()` asks no bounds: an order support
makes by hand is deliberate.

### Who may use a method

It is `MethodAccess` alone (`payment_methods.min_account_days`, and `payment_method_users`: one
`MethodRule` row, `allow` or `block`, per method and customer, written by `PaymentMethodRules`): `state()` reads a
customer's rule beside the methods in the same query (`withRules()`) — blocked never, allowed whatever the switch and
the account's age (`users.created_at`, an import's join date), else on and old enough; the wallet and the outside row
are `builtin()`, their switch alone. `PaymentMethods::forOrder()` and `payable()` keep only what `state()` offers,
`allow()` refuses the rest in the customer's words before the bounds (`MethodAccess::refusal()`), and
`PaymentService::createForOrder()` asks again (a free order the wallet settles excepted), so every way in holds to it —
the bot's and the website's checkouts, the top-up, the agency's traffic, all through `Checkout::pay()`; the bot's
`CheckoutScreen::method()` says a block apart (`blocks()`: the popup). A free order skips the rules in the listing and
the lookup too (`forOrder()`/`payable()` with an amount of 0, `CheckoutScreen::method(free:)`), as `refusal()` does:
the wallet settles it.

A block also stops what approves by itself: `allowReceipt()` and `submit()` throw
`ReceiptBlockedException` (422 on `status`); a block set marks the customer's receipts in review for the method «by
hand only» (`ReceiptsInReview::byHandFor()`, `Payment::BY_HAND`, left out by `Payment::whereSelfApproving()`), for
good; `AutoApproveReceiptsTask` leaves blocked ones out (`whereBlocked(not: true)`), and the settlement asks again under
the receipt's lock (`PaymentService::approve()`, `ReceiptsInReview::stillSelfApproving()`, marking one blocked meanwhile); and
`Deposits::held()` keeps a deposit unmatched, marking the payment `DEPOSIT_HELD` so its order waits for support. A
deposit attached by hand still approves. `Deposits::sharing()` counts as sharing the deposit's sum any other card
payment of it still open, or decided within `LISTENS_BACK_HOURS` and named by no deposit — marked `shared_sum` or not.

Whose rules an actor sets is `PaymentMethodRules::mayRule()` (UserActions' rule for changing an account: never their
own, from the website no admin's or agent's, from the report group no agent's, an account linked as the owner the
owner alone); a change carrying what its screen showed (`rule` of a removal, `expected_rule` of the rest) changes
nothing once that no longer holds, compared as it is written (`RuleChangedException`, 422 on that field); `set()` keeps the note and `created_by`
of an unchanged rule sent with no `note`. An import's customer joins on the other bot's day — a known customer's
`created_at` moved back to it when earlier (`CustomerWriter::earlier()`); one with no day joins today, counted in the
report (`ProblemReason::NoJoinDate`).

### The cards

A card method's cards are rows of their own (`Models\PaymentCard`, `payment_cards`), kept by the method's form as one
list (`cards`: `PaymentCards::read()` checks it whole, `keep()` saves it in the method's transaction); the driver's
form has only the note and the review window. `PaymentService::openPayment()` reuses the order's open payment of the
method — with its card, `payments.card_id`, so a payment always shows the same card — or makes one with a card
`PaymentCards::pick()` draws at random among the enabled cards whose `daily_cap` leaves room (for a top-up, room for the
most `amountFor()` may ask), under a lock on the method's cards and reading what they took with a locking read — of two
payments at once the second waits and sees the first; none: `MethodUnavailableException::noCard()`. What came to a card
today (`takenToday()`) is its payments made since the shop's midnight (`LocalTime::midnight()`) that are pending, in
review, paid or refunded — summed, as a card's payments are counted, from `payments(card_id, created_at, status,
amount)` alone, without the shop's `bot_id` filter (a card's payments are its shop's).

`PaymentMethods::update()` locks a card method's cards before `read()` judges the form, so a card a payment is being shown
at that moment keeps its number and stays. The gateway shows a payment its card: `GatewayInterface::initiate(Payment)` —
`ManualGateway` makes the `CardTransfer` from `$payment->card` and the method's note, `Checkout::awaiting()` (a request
made again) the same. A card a payment was shown keeps its number and is never deleted (`payments.card_id` restricts it).
A method without a card is offered to nobody.

A card may be limited to customer groups (`PaymentCard::groups()`, `payment_card_groups`; no row: everyone).
`PaymentCards::visible()` splits the method's enabled cards for a customer into those of a group they are in and those
of no group, never one whose groups they are in none of — with no customer, the second alone; a card is judged by its
rows there, so one in any group is never everyone's. `pick()` draws among the first with room, and among the second
only when none of those has room; `offers()` asks the same visibility, so every caller of both passes the paying
customer (the `holds` and `toSupport()` shortcuts unchanged). The form's `cards` rows carry `group_ids` (the shop's
groups, each once; left out, a kept card keeps its own and a new one is for everyone), which `keep()` syncs after
reading the groups again under a lock — one deleted meanwhile is refused, never dropped.

**A card limited to groups is never made everyone's by a side path** ("no group = everyone" with `ON DELETE CASCADE`): `CustomerGroups::delete()`
refuses a group a card is shown to alone (422 on `cards`, naming them), the restore of a file made before 0.11.2 keeps
the current rows and switches off a card it would leave in none of its groups (`Restorer::keepCardGroups()`), and an
import adds its cards for everyone, switched off, leaving the others' groups as they are. Nor at the same moment:
`delete()` locks the cards of the methods the group's cards are on — method by method, each method's by sort, then id,
the order of a method's form and of `pick()` —, then the group, and decides "shown to it alone" from locking reads —
two groups of one card deleted at once, the second waits and finds the card shown to it alone, so neither leaves it
public; a deadlock all the same is tried again (`Ledger::ATTEMPTS`). `pick()` locks the cards and their group rows as it
reads them, which may cross a form's or a delete's locks: `PaymentService::openPayment()` — database work alone — is tried again on a deadlock (`Ledger::ATTEMPTS`). The bot's
card group picker locks the method's cards around its read and its save (`Methods::locked()`), so two taps at once
never save over each other's groups.

A card-to-card top-up asks more than its order (`PaymentCards::amountFor()`): 1 to `WalletSettings::uniqueMax()` Toman,
a sum no other open payment to the card asks — held within the method's `max_amount` (`extra()`: nothing more for an
amount at its most), and a card's room judged on that held sum. The order keeps the amount asked (`OrderService::open()` finds an order by
its amount); the payment's `amount` is what is paid, credited (`OrderService::carryOut()` credits the paid payment's
amount), counted (`Payment::moneyIn()`, referral commissions) and refunded.

### Settlement, once

`PaymentService` moves payments by compare-and-swap and reports each move in the same transaction. Settling (`settle()`)
is the gateway's part (the wallet's debit), the payment's move and the order's claim in one transaction — losing either
compare-and-swap throws and rolls the debit back. The delivery runs after the commit, since it talks to a panel.

A receipt sent in the bot may be accepted by its method's review window (`AutoApproveReceiptsTask`); one uploaded from the
website always waits for support, because its account may be a throwaway email. The picture's fingerprint
(`payments.receipt_digest`: `Receipts::ofTelegram()` of the file's `file_unique_id`, `Receipts::fingerprint()` of an
upload's bytes) finds another payment it was sent for (`Payment::samePictures()`, `samePicture()`): neither is left to
the window, and the row's `same_receipt` names the other to whoever reviews.

### A refund

What a refund puts in the wallet is one sum, `PaymentService::givesBack()`: what the payment was worth, less the cashback
its order earned and the wallet credit its gifts gave, never below zero — nothing for a top-up. The refund gives it, and
every question before one shows it. A refund goes by what the order bought:

- **a service, a renewal, an extra** — what it gave is taken back first, then that sum goes to the wallet; its other gifts
  are taken back too ([below](#what-a-refund-takes-back)), and in an agent's shop the traffic it drew goes back to the
  pool (`TrafficPool::giveBack(refunded: true)`);
- **an agent's traffic** — out of their pool, refused once sold;
- **a top-up** — back out of the wallet, refused once spent.

A top-up's money leaves the shop (support returns it
outside), so its refund takes back the referral commission it earned too (`ReferralService::refundTakesBack()`,
`takeBack()`: out of the referrer's wallet, as a line of its own, in the refund's transaction), refused when the
referrer spent it (`RefundRefusedException::commissionSpent()`); the referrer is told after
(`CustomerNotifier::commissionTakenBack()`). Any other refund's money stays in the shop as wallet credit, and its
commission stands.

Taking back what an order gave a service is the services side's: Payments owns
`Contracts\RefundedOrders` and Subscriptions' `RefundedDeliveries` implements it — `takeBack()`, and `refusal()`, what
is refused whatever happens, which `PaymentActions::allowed()` asks for a delivered order's refund button and
`PaymentActions::refusal()` says when one is asked anyway: a renewal or an extra on a server that sells fixed packages
(`RefundedDeliveries::PACKAGE`), whose panel takes nothing back — support deletes the service and refunds again, or
credits the wallet by hand ([Orders and payments](Orders-And-Payments.md#refunds)).

A purchase's service goes through
the services screen's own delete (`SubscriptionActions::delete()`, no message of its own), refused while another order
of the service is unpaid or kept (`Order::KEPT`: paid, being delivered, delivered or failed —
`SubscriptionActions::orderHolding()`): `RefundRefusedException::serviceInUse()` tells support what to do first by that
order's status — cancel it, wait for its delivery, or refund it.

What a renewal or an extra gave is undone by
`ProvisioningService::undo()` (`ServiceTerms::takeBack()`): a renewal's term and traffic as `given_hours` and
`given_bytes` kept them at delivery and its device limit put back (`given_ip_limit`, `ip_limit_was`, `ip_limit_queued`,
`ip_limit_reset_was`: `ServiceTerms::limitPutBack()`), an extra's `days`, `traffic_bytes` or `devices` — as far as the
service still has them: what a later renewal started afresh, and what only the last renewal standing undoes, is handed
on to it ([the take-back](Internals-Services.md#a-refunds-take-back)); once — `taken_back_at` is written with
the row and checked under the service's hold —, its client switched on or off as the panel had it, but for one the panel
switched off as it ran out, which what is given back runs again (`ProvisioningService::onAfter()`). Only a delivered
order is taken back from, and never from a service another customer has now
(`RefundRefusedException::serviceChangedHands()`, asked first and again under the hold: a transfer since; a merge moves
the orders with the services). A refusal, or a panel that fails, leaves the payment unrefunded:
`PaymentActions::refund()` asks it before `PaymentService::refund()`, and hands that the order's state it judged by
(`$seen`) — an order delivered in between is refused under the order's lock, to be refunded again (and taken back).

### A prorated refund

It is the services screen's delete giving part back (`SubscriptionActions::delete()`, `$giveBack` with the quote's
`$fingerprint`). `Subscriptions\Services\RefundQuotes` works the amount out:

- **Which orders count** — the service's standing orders of the current period: its term from the last `reset_term`, its
  traffic count from the last `reset_traffic`; the current customer's, since it last changed hands
  (`subscriptions.owner_since`) and since an order last brought it back after it ended (`counted_from`,
  `counted_used_bytes`); not gift orders. What each paid is less the cashback it kept and the wallet credit its gifts
  gave, or are still to give (`net()`).
- **What is left of each** — the time the term has run and the traffic the count used are walked (`walk()`) over every
  paid order of the period, counted or not (`known()`: a previous owner's too), in the order the service uses them
  (`running()`: as delivered, but a renewal queued behind the period in use comes after the extras delivered while it
  waited). What came free — days added by hand, a gift order, the days and traffic of an order's gifts — is walked last.
  Traffic is as delivered (`orders.delivered_bytes`), the count's whole its quota plus what it used before the panel's
  counters started afresh (`prior_used_bytes`); extra devices go by what is left of their own period.
- **The amount** — each order's share by `RefundSettings::basis()`, added up, less `feePercent()`, rounded down once.
  `RefundReason` says why it is nothing: an ended service (`Subscription::hasEnded()`) gives nothing; a count that holds
  less than its orders delivered — or more, when one of them is read off its plan as it is now (`offPlan()`) — takes none
  of their traffic as left (`UnknownUsage`).
- **Orders from before these columns were kept** were filled in by the 0.11.1 upgrade, which a restore of an older backup
  runs too; what it cannot know is on [Services](Services.md#money-back-with-a-delete).

**What was shown is what is given.** The delete takes `refund_fingerprint`: the orders counted, what each counts, what was
paid, the rule and the fee — not the usage. One missing is refused (`QUOTE_UNSEEN`), and one that differs is refused before
the panel is asked (`QUOTE_STALE`) and again under the row lock with the orders locked (`QUOTE_CHANGED`, the service
kept).

**The money moves with the row.** `RefundQuotes::give()` runs in the transaction that removes the service: the wallet line
with the actor's reviewer; each counted order's share (`orders.refunded_amount`, `RefundQuote::shares()`: split by what
each is worth now, adding up to the amount exactly); the service's other standing orders closed at `0.00`; and, in an
agent's shop, the traffic left of each counted order back to the pool (`TrafficPool::giveBackLeft()`), unless the client
stays on its panel. An order with `refunded_amount` is never counted again, and `PaymentActions::refund()` refuses it
(`PRORATED`, or `CLOSED_WITH_SERVICE` at 0).

**It goes to whoever has the service then.** Its customer is read again under the row lock, before the panel is asked and
as the row goes (`Subscription::belongsNow()`): their account may be merged into another meanwhile, and its orders,
wallet and notices are then the account's that stays.

### Support's decisions

`PaymentActions` and `OrderActions` are support's decisions, wherever they are made (both panels, the website's admin
API, the report group's buttons, the timer). Each checks its rule (`allowed()`), who decides (an `Auth\Actor`: nobody
approves or refunds their own payment; the website's admins approve only a receipt in review), and tells the customer
only when this call decided — the loser of two decisions at once is refused with `DECIDED_MEANWHILE`. An approval of a
payment judged as a receipt in review (always so on the website and by the review window's timer) moves it only while it
is still in review (`PaymentService::approve(receiptOnly: true)`): a rejection or a cancel made in the same moment
stands, and is never approved over.

`ReceiptDismissals` rejects receipts in bulk by looping `PaymentActions::reject()`, then deletes each upload
(`Receipts::discard()`) and reports one line a request (`ShopReports::receiptsDismissed()`). With `all` (the panel's
«رد همه رسیدهای در انتظار») it takes the shop's oldest 100 a request, each round held to `receipt_at` up to the moment the
list the admin saw was read (its `meta.as_of`, by the server's clock, sent as `until`; then each answer's), so a receipt
sent since is never rejected unseen.

### An online payment

It is never approved nor rejected: `check()` asks its gateway
(`OnlinePayments::check()`, the gateway's word alone moves it), and one paid after its order closed
(`Payment::wentToWallet()`: its money in the wallet) is neither retried nor refunded — it paid nothing of the order —,
nor a renewal's that went to the wallet undelivered (`Payment::notRenewed()`, refused in words of its own). A refund of
a renewal a newer one replaced gives the money alone, the service untouched (`RefundedDeliveries`).

`transaction()` asks a `Contracts\NamingByHand` gateway with an id support read in its panel, kept on the payment as a
return's word (`OnlinePayments::heardReturn()`) — the hash of the transfer, for a payment straight on a blockchain,
which its customer may give too (`CoinTransfers::name()`) —, allowed wherever `check()` is; both answer whether the
gateway was asked at all (`OnlinePayments::checkAsked()`: false for a gateway with nothing to ask with).

`check()` and `checkAsked()` ask alike and tell differently: `checkAsked()` is somebody's own ask — the customer's, or
support's by name —, `check()` the shop's or a gateway's call for one ([who is told of a hold](#an-online-payment),
below).

**Money in, not settled yet** (`OnlinePayments::hasMoneyIn()`, the invoice's `money_in`) is a part of the sum, a
receipt in the gateway's own review, a verify it would not answer just then, or a transfer its network has not made
final. Its order waits for it, and **the customer is never offered a second page of the method beside it**
(`PaymentService::withMoneyIn()`, under the order's lock, before anything is opened):

- the same page is shown again, however little of its time is left or none, and it still takes the rest of a sum where
  the gateway takes one in parts (`OnlinePayments::takesRest()`: while it is open);
- a payment on a blockchain whose transfer is final and less than the sum (`OnlinePayments::cameShort()`, the invoice's
  `money_short`) shows its address, amount and comment again while its page is open, for the whole sum to be sent anew:
  no waiting completes it. `OnlinePayments::sendsWhole()` is that one rule, asked by the bot's checkout, the website's
  order, the shop's own page and a checkout repeated. An ask that failed is no news of it: `markMoneyIn()` gets `short`
  null then and leaves the mark as the last answer set it;
- where it cannot be shown, a `PaymentConfirmingException`, a 422 on `status`, nothing written: `atGateway()` for a
  page that opens once and whose customer was led on to it, replaced since or not; `onNetwork()` for a transfer found
  on a blockchain, whose address is not shown to be sent to twice — in other words, which send to support, when what
  came is less than the sum and the page's time is over —;
  `moved()` for one opened under a credential its method no longer has, whose result no waiting brings.

Two asks more keep an order from being paid twice. Before a new page is opened, the pages of the method the checkout
would not show again are asked about (`OnlinePayments::paidBefore()`), since one may have been paid a moment ago; once
their gateway is out of reach none of the others is, for the customer waits. And a page that opens once, or the address
of a payment on a blockchain, is shown to nobody while the order waits for another of its payments
(`OnlinePayments::awaitedBeside()`): one held for support, or one of the same method with money in that did not come
short.

A payment support cancelled is no such payment, nor one opened in test mode while its method is live.
`OnlinePayments::awaitsMoney()` — unpaid, money in, not held — is the one rule of the `money_in` in the panels' row and
the website's order, which says `cameShort()` beside it as `money_short`. The mark stays on the invoice once it is held.

**The shop goes back to a payment it gave up on** for two things, each on
[Drivers](Drivers.md#what-the-customers-return-names): a word named on it, followed until its gateway answers, 24 hours
at most — a payer's own hash for all of them — (`named_until`, `named_answered`), and money its network finds late
(`OnlinePayments::moneyCame()`), which settles an unpaid one, and of a settled or a held one is only told to the report
group.

A signed webhook about a payment settled already, or held and then decided by support, is asked about by itself
(`OnlinePayments::hear()`, `heardAfter()`): what is new of its money is told to the report group once, and the payment
stays as it is. While its gateway cannot be asked, the webhook is answered 503, to be sent again.

**One is held for support** (`OnlinePayments::isHeld()`) when its gateway answers what does not fit it, keeps money on
it unsettled past `ScheduleSettings::reviewHours()` after its page closed (the default of
`ScheduleSettings::REVIEW_HOURS`, 48), or closes it after saying money had come in on it — the last at once —, each
with its note (`PaymentService::HELD_NOTES`): `NOTE_HELD` for an answer the gateway confirmed, `NOTE_HELD_MONEY_BACK`,
`NOTE_HELD_UNCONFIRMED`, `NOTE_HELD_UNCLAIMED` and `NOTE_HELD_CAME_LATE` for one the shop never verified, or cannot
settle by itself (`Enums\UnverifiedHold`, the exception's `unverified`) — the money gone back to the payer, its fate the
gateway's panel's to show, a transfer in the shop's wallet that nothing says is this customer's, or their own, sent
[late](Payment-Methods.md#money-that-comes-late) and worth less by now. The note kept is the same whatever the gateway;
`PaymentService::noteWords()` says it in the words of where the money is seen (`Enums\MoneyPlace`), in the panels, the
bot, the reports and the website's order — as it does of a page that could not be opened: a coin's or a Stars method
says «این روش پرداخت الان در دسترس نیست؛ …», where a gateway's says «درگاه پرداخت الان در دسترس نیست؛ …». A held one is asked about no more — only `cancel()` is allowed —, and while
it still waits (pending, or failed with its page) its order neither expires (`PaymentService::expire()` keeps it) nor
is paid another way (`PaymentService::refuseHeld()`, asked by the checkout and again under the order's lock, throws
`PaymentHeldException`); cancelled, it holds nothing.

A held answer may come on a payment already cancelled: with its order — dropped unpaid, or paid another way —, or by
support, whose «لغو پرداخت» was given before the money or the hash it is held for now, or before money of its own came
(the invoice's `held_anew`, written where a reviewer is found on it; its card then says that money came after they had
cancelled it, `PaymentDirectory::HELD_AGAIN`). Both wait for support's word like one still
waiting (`OnlinePayments::awaitsDecision()`), and `cancel()` on such a one is that word: they settled it
(`PaymentService::cancel()`: their name and note on it, `held_anew` taken off, nothing else moved). The payments screen
lists the held ones still undecided under a tab of their own (`PaymentDirectory::HELD`, `Payment::whereHeld()`, the
closed ones too), and the dashboard counts them among the admin's queues.

**Who is told of a hold.** The report group always, in the hold's own transaction (`ShopReports::heldPayment()`). The
customer once (`OnlinePayments::tellHeld()`, `CustomerNotifier::paymentHeld()`, `NoticeType::PaymentHeld`):

- not when the hold was made as they asked — «بررسی پرداخت», a return, a hash given, a checkout —: the answer they are
  waiting for says it (`answering()`). Support's ask, the task's and a gateway's call are not theirs;
- while the order waits for support: always;
- once it closed: only when money came that may be the shop's, or something was named on the payment, whose customer
  was told the shop looks for it;
- never for a failed or cancelled payment held for its old credential alone (`holdMoved()`): most never paid that page,
  and the report has support look in the old credential's panel.

The words say what is known (`hold()`'s `$money`): `BotText::PaymentHeld` when money came; for money the gateway hands
back (`NOTE_HELD_MONEY_BACK`), by `Enums\HeldMoney`, `PaymentMoneyBack` — asked in Toman: it returns to their account —
or `PaymentMoneyBackEmail` — asked in another currency: they look at the email they gave on the gateway's page —; else `PaymentUnconfirmed`, or `PaymentUnconfirmedCoin` for a payment on
a blockchain — for a transfer that is nobody's, what was named and never answered about, too many things named, a driver
no longer installed, an old credential.

### A payment in Telegram Stars

It is an online payment like the others — opened, asked about, settled, held by the same code —, on a gateway that is the
shop's own bot (`Payments\Drivers\Stars`, [Drivers](Drivers.md#telegram-stars)). What is its own comes from one fact:
Telegram ends no payment link and lets anyone pay it, any number of times. So the one thing that keeps an order from being
paid twice is the bot's answer to Telegram's question before the Stars move
([how it is served](Internals-Telegram-Bot.md#a-payment-made-in-telegram)).

**Who may pay** — `StarsPayments::refusal()`, null for a yes, else the words the payer reads, in this order:

| Refused with | When |
| --- | --- |
| `UNKNOWN` | the payload is no payment in Stars of this shop, or the currency or the sum is not what it asked |
| `PAID` | the payment is settled, or its order is paid, being delivered or delivered |
| `HELD` | any payment of the order may be paid already: a receipt in review, one held for support, or one in Stars with money in or a sale Telegram told of — unless that one is closed knowing nothing was paid and has no money in |
| `CLOSED` | its page ended, it was opened by another bot than the shop has now, or its order can no longer be paid |
| `BUSY` | another payer was let through in the last `StarsGateway::APPROVAL_SECONDS` (60) |

Whoever pays may: a link is the order's, not its customer's. **The turn** is a `RateLimiter` window of one attempt
(`stars-approve|<payment>`), so of two payers at once one passes; it stands apart from the payment, whose invoice other
calls write back whole. The invoice's `approved_at`, written after it, only keeps `check()` from closing the page while
the Stars move. The turn is given back when that write fails, or when Telegram certainly did not take the yes; with
nowhere to count, nobody is let through.

**Telegram's word that it was paid** — `StarsPayments::paid()` — is kept as a word heard
(`OnlinePayments::hear(…, each: true)`, its first field the sale's `charge_id`) and makes the shop ask at once, six times a
minute at most for one payment. It is never believed: `StarsGateway::check()` delivers on the bot's list of transactions
alone, and a word the list does not have yet, or that comes while the list cannot be read, is money in. A payment whose
word never came is found by the scheduler. A second sale of a payment settled already is told to the report group
(`paidBesides()`), never settled; so is a word about it that could not be followed up. **A known limit**: a settled payment
is not asked about again, so a second sale listed only after the first settled, whose word never reached the shop, is told
to nobody; the bot's own transactions in Telegram show it.

The Stars asked are the payment's columns like any currency's: `currency` `XTR`, `currency_amount` whole Stars, rounded
up, and `currency_rate` the method's own. A refund goes to the customer's wallet, never back as Stars. Tests:
`StarsPaymentsTest`, `Unit\Payments\StarsDriverTest`.

### How card payments are taken

Their settings are `PaymentSettings` (the bot settings' `payments` group). One receipt at a time is `ReceiptsInReview`: `Checkout::pay()` asks `allowCard()` before anything is ordered (both doors; a website request made
again with its key, whose own receipt is in review, passes), the bot's `ReceiptHandler` and the website's
`CustomerReceipts` ask `allowReceipt()` before looking at the picture, and take it through `submit()` — asked again
under a lock on the customer's row, in a transaction tried again on a deadlock (`Ledger::ATTEMPTS`), so of two receipts
sent at once to two payments the second finds the first in review. Each refusal is a `ReceiptInReviewException` (422 on `status`, the bot's «رسید قبلی در حال
بررسی»). `allowCard()` takes no lock: what a race with a receipt could leave — a card payment waiting for its transfer
while a receipt is in review — a customer reaches without one, by starting two card payments before the first receipt;
the rule itself is `submit()`'s.

Card payments in support's private chat (`sendsToSupport()`: the switch on and the bot's support contact set, read by
the payment engine as `PaymentCards::toSupport()`) are payments shown **no card**: `PaymentService::openPayment()` picks
none (`payments.card_id` null), so no card's daily cap is taken, and `PaymentCards::offers()` offers the method whatever
its cards (the methods screen's `to_support`). A top-up still asks its few Toman more (`PaymentCards::amountFor()`),
unique among the method's open payments shown no card — the method's row locked first, as `pick()` locks the cards. An
open payment keeps what it was shown: a card from before the switch, or none — given a card by `openPayment()` once the
shop shows cards again, as a payment from before cards is. Given a card so, it keeps the sum it asked unless another
open payment to that card asks the same, when it gets a fresh one (`amountFor(…, keeping:)`). The display follows the
payment: `ManualGateway::initiate()` answers `CardTransfer::toSupport()` (no card, the method's note) for one shown
none, `CheckoutScreen::transfer()` then draws the order, the way to support and the note and awaits no receipt,
`CustomerCheckout::answer()` gives `contact`
instead of `card`, and `PaymentDirectory` and `ShopReports::receiptSubmitted()` say `Payment::TO_SUPPORT` where the card
would be. `CustomerNotifier::paymentReminder()` follows the payment too: one shown no card gets the way there
(`Buttons::supportChat()`, as `CheckoutScreen` draws it) instead of «ارسال رسید», whatever the switch says now. A protected
card message is sent, never edited in (`Context::resend()` with `protect_content`: the checkout deleted or, past
Telegram's 48 hours, stripped of its buttons).

## Ledgers

The wallet (`WalletService`) and an agent's traffic (`TrafficPool`) are append-only ledgers written through
`Core\Database\Ledger`: the owner's row is locked, the last line read under the lock, and each line carries the balance
after it — the last line *is* the balance (`User::balance()`, `Bot::trafficBalance()`), with no copy to drift. A debit
may go below zero only as far as the caller allows: an agent's credit when they buy; support's debit by hand
(`UserActions::adjustWallet()`) anyone's, a debt as deep as `UserActions::DEBT_MAX` (a billion Toman) — a debt, never
a credit to spend (`Checkout::shortfall()` counts it in what a top-up must bring). Lists read balances with their rows
(`User::balanceColumn()`), never a query per row.

Support's changes by hand may come with an `Idempotency-Key` (the panels send one): a wallet's credit or debit
(`WalletService::credit()`/`debit()` with `$key`) and an agent's traffic adjustment (`TrafficPool::adjust()`) keep it on
the line they write (`request_key`, unique per customer, and per shop for the traffic). The same key again — a retry
whose answer was lost, or two at once — is answered by that line, read under the ledger's lock with nothing written
(`wasRecentlyCreated` false; the wallet's API answers 200 rather than 201); the key with another type, amount or words
is `KeyReusedException`. An account merge keeps a key both ledgers hold on the survivor's line
(`WalletService::takeOver()`).

The locking read of the last line also locks the index gap after it, so two owners' lines at the same moment — two
newcomers' top-ups, two customers' transfers — can deadlock on MySQL, which aborts one transaction whole: no money moves
twice, but the request would fail. So every money write is tried again, `Ledger::ATTEMPTS` times, by the rule in
[Conventions](Conventions.md#only-once):

- **what moves money** — `Ledger::append()` on its own, a wallet transfer, the delivery of a top-up and of an agent's
  traffic, the order a manual order makes (`OrderService::openManual()`), a payment's settlement (the wallet's checkout,
  `payBySupport()`, `approve()`), a refund, cashback earned, a referrer's commission and the start gifts, a gift code's
  Toman, a spin of the wheel and a held prize settled, a charge of usage, every gift of an order
  ([below](#locks-and-retries)), and an account merge, which folds two ledgers into one and reads both accounts anew with
  each try (`AccountMerger::merge()`);
- **what must not be lost to a lock** though it moves none — an order's making (`OrderService::open()`), a delivery's
  claim, its row's writing and its failure (`claim()`, `ProvisioningService::create()`, `failed()`), and the record of what
  a panel has taken already (`ProvisioningService::recording()`: left unwritten, the order's retry would make it twice);
- **what a lock that may find nothing can deadlock** — a card payment's opening, whose card locks may cross a form's, a
  receipt taken, an unpaid order's expiry and support's cancel (`PaymentService::expire()`, `dropping()`, `OrderActions::cancel()`), a customer
  group's change;
- **a customer's notice** (`Notices::keep()`), which tells of what has happened already. It locks its customer's row before
  it writes: the meter takes the customer's row and then the shop's, and a notice's foreign keys alone would take them the
  other way round.

The order's row is locked before its customer's, everywhere. A change of `orders.status` shares the customer's row by
itself — the foreign key's index is `(user_id, bot_id, status)` —, so a delivery's claim takes the two in that order
whatever the code says. `OrderService::open()` therefore finds the checkout's open order before its transaction and locks
it first (`openLocked()`), and looks again when another request made one meanwhile. For the same reason a transaction that
moves an order's status and then credits its customer, or writes a row naming a customer and then credits them, locks the
customer's row first (`User::lockAll()`, in id order for two): two that share a row and then both want it alone deadlock.

What a referrer earned and could not be given after every try is marked on the payment (`ReferralService::owe()`), and
`GiveGiftsTask` gives it for two days (`settleOwed()`), each part once.

A deadlock that outlives its tries is answered `409` in words, and a row saved with one deleted meanwhile (error 1452)
`422`: `Core\Database\Refused`, read by `ErrorHandler`. The bot says such a deadlock in `BotText::Crossed`
(`Dispatcher::reportFailure()`). A wallet past what its column holds (`WalletService::BALANCE_MAX`)
is refused as `WalletFullException`; a top-up's receipt is refused so before anything of it is settled.

A receipt's verdict and a payment method's form (`PaymentMethods::update()`) are not tried again. Laravel counts a lock
wait timeout as a concurrency error too, so a write that waited out `innodb_lock_wait_timeout` for a lock waits again.

## Wallet transfers

«انتقال موجودی» is `Users\Services\WalletTransfers`, one rule for both doors — the bot
(`Telegram\Handlers\WalletTransferHandler`, `wsend:` and the state `wsend[.{recipient}[.{amount}]]`) and the website
(`Store\Api\WalletController`: `GET /wallet/transfer` the recipient, `POST` the transfer;
`Store\Services\CustomerWalletTransfers` what `GET /wallet` says of it). Its settings are `WalletTransferSettings` (`wallet_transfers`,
off by default).

- **The recipient** — `recipient()` asks `check()` first (both doors: a customer with nothing to send learns no other
  customer's name), then finds them through `CustomerLookup::find()`, the lookup service transfers share: the id as
  typed, a customer of the sender's shop, a customer's lookups counted together (`LOOKUPS` per `LOOKUP_WINDOW`); then
  not the sender, not banned. Refusals under `telegram_id`.
- **The amount** — whole Toman (`Input::amountOf()`) within the shop's bounds, at most the sender's own balance: the debit
  goes through `WalletService::debit()` with no credit, so an agent's credit never moves; and with what the sender sent
  since midnight on the shop's clock (`LocalTime::midnight()`) within the daily cap, when one is set. `most()` is the least of the
  three, what the bot asks for and `GET /wallet`'s `transfer.most`; `check()` refuses at the bot's first step, and before
  any lookup, one who may send less than the least. Refusals under `amount`; the shop offering none under `status`, as
  the other things a shop may switch off (`ServiceTransfers`, `CustomServices`). `TRANSFERS` per `TRANSFER_WINDOW` a customer. The daily cap
  is 0 (none) or at least the least transfer (`WalletTransferSettings`): a cap below it would leave no transfer to make.
- **The move** — `transfer()`: one transaction that locks both customers' rows in id order (as `Ledger::merge()` does,
  so two customers sending each other money at once wait in turn), sums the day's transfers behind those locks, debits
  the sender and credits the recipient (`InsufficientBalanceException` worded as `SHORT`, or `IN_DEBT` for a wallet
  below zero, as `check()` words it), each line naming the other
  (`LINE_SENT`, `LINE_RECEIVED`, `User::shownAs()`), writes the `wallet_transfers` row — the two lines' ids, what the cap
  sums and the panels show a line's other customer by (`UserDirectory::ledger()`, `WalletTransactionRow.counterpart`) —
  and `ShopReports::walletTransferred()` («شارژ کیف پول»). After the commit `CustomerNotifier::walletReceived()` tells the
  recipient, and `walletSent()` keeps the sender's notice — sent to their chat only from the website, the bot having
  answered in place.
- **The website's key** — `transferById()` answers an `Idempotency-Key` it saw (`wallet_transfers.request_key`, unique
  per sender) with the transfer it made, read again under the locks for two at the same moment, and once more before it
  refuses: the same request may have made its transfer meanwhile, and be what emptied the wallet; the key with another
  recipient or amount is `KEY_REUSED`. A merge of two accounts carries every row (`AccountMerger::REFERENCES`, `unkey`):
  what both sent counts against one daily cap, and a key both used is the survivor's — the other transfer kept, keyless.

## Rewards

`Rewards::give(user, Reward, reason)` is how every prize or gift reaches a customer — Toman as a wallet line, traffic
or days granted on their newest running service that takes them (`takes()`: on a server that sells fixed packages no
traffic, and days only with `Capabilities::$addDays`; from the agent's pool in an agent's shop), or a plan as
a free service: a purchase order at no price, `pricing` gift (so never their first purchase), settled by the wallet row.
`Eligibility` answers "can this reach them now?" before anything is spent (a wheel slice, a gift code). Both read the
shop afresh (`Bot::sellsNow()`): in an agent's shop whose selling is suspended, only Toman is given.

**A plan's free service counts as given once its order is paid**, whatever its delivery does. A delivery that a panel
refused, or that broke on a bug (`OrderService::DELIVERY_BROKEN`), leaves the order for support's retry
(«نیازمند رسیدگی»), as any paid order's failure does: `Rewards::plan()` logs it and never throws, so no caller gives the
prize again — no spin refunded, no milestone freed, no next winner drawn. Only `RewardUnavailableException` means nothing
was given: no running service takes the traffic or days (days only one whose end they keep within the database's
bound: `ServiceTerms::daysLeft()`), no server delivers the plan, the plan's term would end past that bound (in
`TermTooLongException`'s words), or the shop's selling is suspended. `Rewards::failureLevel()` logs a refusal (a panel's or a rule's) as a warning, anything else as an error.

- **Gift codes** — every try is counted before it is judged and given back when the code exists, so only wrong codes
  spend the budget; a code is taken by one conditional update, its Toman credited or its plan's free order made in the
  same transaction. That order is settled and delivered after it — by `GiveGiftsTask` (`GiftCodes::resume()`) when the
  process died in between —, and one that cannot be settled is cancelled, the code given back.
- **The lucky wheel** — cooldown, eligible slices and the cost are checked and paid in one transaction under the
  customer's row lock; the prize is given after the commit. When nothing could be given, the cost goes back and the
  spin keeps why, counting for no cooldown — both in one transaction.
- **A prize nobody can say was given** — a spin's and a winner's row is made before its prize is given, its `outcome`
  `PrizeState::Unsure`, with the prize owed in the same transaction (`Rewards::owe()`: a row of `kept_gifts`, whatever the
  prize is), and what gives the prize writes it down as given, and owed no more, with it (`GiftFor`: in the wallet line's
  transaction, or the service's record). So a panel that took the traffic or days and never answered
  (`GiftUnsureException`), or a process that died, leaves it unsure: the spin counts and its cost stays, the winner stands
  and nobody is drawn instead, an agent's traffic stays drawn. `HeldPrizes` (`GiveGiftsTask`) looks on the panel later
  ([gifts on their way](Internals-Services.md#gifts-on-their-way)) and settles it once (`SettlesOnce::settle()`, a
  conditional update): given; or not — the cost and the agent's traffic back, a winner `not_given` for support —, the
  customer and the report group told. Whether Toman or a plan was given is the shop's own to tell — the wallet's line
  settles the prize in its own transaction, and the free service's order is kept with the prize as it is opened
  (`Rewards::openKept()`) —, so one a dead process left is given then, by that same order, never a second. A giver that had
  only stalled finds its prize owed no more and gives nothing. Days a package panel may have sold stay unsure, for support
  to see, their service deleted since or not.
- **Cashback** — earned once per order (`cashbacks.order_id` unique) after the delivery's commit
  (`OrderRewards::delivered()`), so the wallet's lock never holds a delivery up and a failure there never undoes it. It
  leaves room for the order's wallet gifts: the two together never come to more than was paid. A
  refund takes it back by giving that much less.
- **The nightly draw** — the day's row is inserted first (unique per shop and day), so two runs never draw twice, and
  none is drawn for a day before one drawn already (`Lottery::drawIfDue()`: a time moved late just after midnight).
  Entries are the orders paid since the draw before it (`Lottery::window()`): from a minute before that draw to a
  minute before this one, so a payment settling at that moment enters one draw, and a late run or a moved time enters
  no order twice and skips none. A window reaches back 48 hours at most; a shop's first is the 24 hours before it. A
  customer's `usage` orders are one entry at most, and only from 1 GB on.

## Gifts that come with a plan

«هدیه همراه خرید» ([the owner's page](Purchase-Gifts.md)) gives something beside a plan bought or renewed: days, traffic or
devices on that very service, wallet credit, a free service of another plan, or a discount code. An offer (`GiftOffer`) says
for which plans, when and how its gifts go — all of them, one the customer picks, or one drawn from a lucky box
(`Enums\GiftMode`) —, its gifts (`GiftItem`) what, and an `OrderGift` is what one order was promised of it and what became of
that ([the tables](Database.md#kinds-of-data)). Three rules run through all of it: **what was shown is what is given**, **a
gift never fails its order**, and **each gift is given at most once**.

```
checkout ─── GiftPromises::purchase() / renewal() → GiftPromise     what every door shows; key() goes with the order
order ────── OrderService::open() → OrderGifts::keep()              written with the order: promised
delivery ─── OrderGifts::decide()                                   judged, a lucky box drawn: due — or void, and why
  panel ──── Order::givenPackage()                                  days, traffic and devices in the one panel call
  row ────── OrderGifts::onDelivered()                              those given; the others stay due
commit ───── OrderRewards::delivered() → GiftGiving::give()         wallet credit, then a code, then a free service
later ────── GiveGiftsTask → GiftGiving::resume()                   what is still due, tried again; given up after 3 days
refund ───── GiftRefunds::takeBack() / left()                       taken back — or it stands, and why
```

### What an order is promised

`Services\GiftPromises` is the one answer every door shows, the order keeps and a renewal's preview counts on:
`purchase()` and `renewal()` for one, `browse()`, `renewals()` and `renewalsFor()` for a page — the running offers, the
customer and an agent's pool read once for them all. While no offer runs it costs one query and answers
`GiftPromise::none()`.

- **Which offers hold** — those switched on and in their window (`GiftOffer::running()`), in the shop's order, for that
  plan (`takesPlan()`: named, or filed under a category named; neither named is every plan), for a purchase or a renewal; one
  for a first purchase only while the customer bought nothing (`Order::boughtBy()`, as the first-purchase price; a visitor is
  read as a newcomer, and a renewal is never a first purchase); one with a cap only while it has a use left for them
  ([below](#the-caps)); and one for an early renewal only while the period in use has at least `early_days` whole days left
  and no renewal is ahead of it (`daysLeft()`, `standing()`).
- **For which orders** — a plan's purchase or renewal alone: not a service the customer builds, an extra, a top-up, an
  agent's traffic, a `usage` plan, nor anything given free; and nobody who goes without the shop's perks (`Perks`).
- **Which of its gifts fit** — `Support\GiftRoom`, the room the order leaves, taken up gift by gift so that all it is
  promised fits together: nothing is added to a term, quota or device limit the plan leaves without a limit, nor on a panel that
  sells packages; devices only where the panel holds a service to them (`Capabilities::$ipLimit`); days only up to the last
  day the shop keeps; wallet credit never more, in all, than what is paid; traffic, a free service's too, no more than an
  agent's pool has left after the order's own; a code, a free service and wallet credit only with an order that costs
  something; a free service only while a server delivers its plan. A choice and a lucky box take up the most any of their
  gifts takes, so what else is promised never hangs on the pick or the draw. An offer none of whose gifts fits is not shown.

What comes back is a `DTO\GiftPromise`: a `GiftDeal` for each offer, its `GiftLine`s worked out — a percent of the plan's
traffic to 0.01 GB, of what is paid in whole Toman, rounded down and up to its ceiling — and worded (`words()`).
`certain()` is what is surely the order's: every gift of an «all», the picked one of a choice (the first until one is), none
of a lucky box.

**The key.** `GiftPromise::key()` is eight hex letters of what was shown: each offer, its mode, whether it is for a first
purchase, its end, and what each gift comes to — not which was picked, nor a weight or what a gift costs the shop, which no
checkout says. A promise of nothing has a key as well, so an offer that begins while a checkout without gifts is open is
noticed. A door sends it back with the order in a `DTO\GiftAsk`: `seen`, the key it showed (null from a place that shows no
gifts: automatic renewal), and `picks`, the ids of the gifts picked (20 at most).

### Kept with the order

`OrderGifts::keep()` writes the promise in the transaction that makes the order or finds it open:

- a promise other than the one shown is `GiftsChangedException` — a 409 on `expected_gifts`, nothing ordered — for the door
  to draw the checkout again;
- a pick no offer of a choice has, or two of one offer, is a 422 on `gift_picks`;
- a row is written for each gift surely the order's and one for each lucky box (`kind` null, what it may give in `options`),
  each with its own copy of all it needs: an offer edited or deleted since changes no order made. An open order found takes
  what its latest checkout showed, its rows written anew only when they are others;
- `orders.gift_picks` keeps the picks and `orders.gifts_key` the key.

**Asked again with its key.** An `Idempotency-Key` whose order may still be paid must ask the same gifts
(`OrderService::sameGifts()`): other picks are a 422 on `idempotency_key` (`RequestKeyReusedException`), and a promise other
than the one the order keeps a 409 on `expected_gifts` — a later checkout found that order open and took its own. An order that
can be paid no more — paid, its receipt with support, or closed — is the answer whatever gifts are asked, so a request whose
answer was lost never pays twice. A request that leaves
`expected_gifts` out is held to no promise.

### The caps

An offer may have a cap in all (`max_uses`) and one for each customer (`per_user`), counted in orders by `Support\GiftUses`:
one it gave its gifts, or is giving them, and one it is promised to while that order is neither cancelled nor refunded. There
is no counter to drift, and an order cancelled or refunded gives its use back by itself.

- **As an order is made** (`left()`), a customer's own unpaid orders are not counted against them — they may pay only one of
  them — and everyone else's are, so the last use is never promised to two customers. The offers' rows are locked first of
  all and the uses counted plainly after. For an offer with a cap for each customer alone only that customer's orders are
  read: every page of the shop asks this, and everybody's uses grow without end.
- **As its delivery begins** (`taken()`), a use is lost only to another order of the same customer, the one thing not counted
  before. A customer's orders take their uses in the turns they were promised them (the lowest `order_gifts.id`), whichever of
  theirs is paid first: so the cap is never passed, nobody loses a use to one promised later, and a cap lowered since takes
  nothing from an order whose customer has no other.
- **An unpaid order holds a use** of an offer with a cap in all no longer than a discount code's
  (`PayDeadline::holdsUse()`, `DiscountSettings::holdMinutes()`); a cap for each customer alone holds up nobody else and
  shortens nothing.

### Judged before the delivery

`OrderService::carryOut()` calls `OrderGifts::decide()` before it draws an agent's traffic and asks a panel. In one
transaction each gift promised is `due` from then on, or `void` with its reason (`Enums\GiftVoid`):

| Reason | When |
|---|---|
| `not_first` | the offer was for a first purchase, and another of the customer's was paid before this one |
| `used` | another order of the same customer took the last use of an offer with a cap |
| `needless` | days, traffic or devices for a plan without a limit of them (edited since) |
| `failed` | days, traffic or devices that no longer fit, or a gift that could not be given in days of trying |
| `gone` | what it gives is there no more: a free service's plan, or nothing left in the lucky box to draw |
| `closed` | the order was closed without its delivery, cancelled or refunded |

A lucky box is drawn here (`Support\WeightedDraw`), once, by weight among what can be given now: its row becomes the gift that
came out. A free service whose server is [frozen](Internals-Services.md#freezing-a-servers-services) is among it
(`ServerSelector::awaited()`), as it is given once the server runs again. What is surely the order's takes up its room first.

**The service is made with them.** Days, traffic and devices (`GiftKind::onTerms()`) go in the one panel call that makes or
renews it: `Order::givenPackage()` is `Order::package()` — what was paid for, and what `delivered_*` keep for refunds — with
the gifts `due` or `given` on top, and an agent's pool pays for both (`TrafficPool::bytesFor()`).

**A delivery tried again** judges only the days, traffic and devices still due, so one that no longer fits (the pool sold out,
the term too long) is dropped and the order goes with what was paid for — but not while the last try may stand
(`mayStand()`): a renewal its panel was sent and did not refuse, or a purchase whose client may be on its panel, is
recorded as it was sent ([Internals: services](Internals-Services.md#kept-before-it-is-sent)); in an agent's shop
one not found there waits until the pool covers the gift too. An error in here is logged and voids what was
not judged: it never stops the delivery.

### Given with it, or after it

`onDelivered()`, in the transaction that writes what the order delivered, marks days, traffic and devices given. The rest is
`GiftGiving`'s, after the commit — last in `OrderRewards::delivered()`, so cashback and loyalty never wait for a panel —, each
in a transaction of its own under the order's row lock and then the gift's:

- **wallet credit** — a wallet line «هدیه سفارش #…», cut to what is left of what was paid after the order's other wallet gifts
  and its cashback; nothing left, it is void;
- **a code** — `DiscountCodes::gift()`;
- **a free service** — an order of its own at no price (`OrderService::openGift()`, `pricing` gift: no purchase, no taking),
  whose id is written on the gift (`gift_order_id`) in the same transaction, then paid and delivered as any prize's
  ([above](#rewards)): whatever stops in between is taken up where it was, never a second service. The gift is given once that
  order is paid; a delivery that fails waits for support's retry like any other.

What fails stays `due`, its `tried_at` written. `GiveGiftsTask` (every minute, in each shop) takes it up from 2 minutes after
the delivery, then after waits that double, 3 hours at most, and gives up `GIVE_UP_DAYS` (3) after the delivery: void as
`failed`, and `ShopReports::giftGivenUp()` tells the report group. A free service that only waits for a frozen server of its
plan (`Rewards::awaited()`) is not given up on while the freeze lasts. In an agent's shop whose selling is suspended only wallet credit
is given; the rest waits. The delivery's own message lists the gifts (`Telegram\Notifications\GiftLines`), the free services
follow it with cards of their own (`sendServices()`, each once), and what comes later is told by
`CustomerNotifier::purchaseGifts()` (`NoticeType::PurchaseGifts`).

**Support's «دوباره بده»** (`again()`, `POST /orders/{id}/gifts/{gift}/give`) gives one still due, or given up on, now — or says
why not (`GiftNotGivenException`), leaving it as it was. It may take an offer one use past its cap.

### What a refund takes back

- **A full refund** — `GiftRefunds::quote()` is what the question before it says, item by item. Days, traffic and devices go
  with the service or the term. The free services that do not stand are deleted first, each with its own order refunded
  (`RefundedDeliveries::takeGifts()`): a panel that fails there leaves everything unrefunded. Then, in the refund's
  transaction, `takeBack()` switches the codes off, takes the wallet credit out of the money given, as cashback is, and voids
  what was not given yet (`GiftGiving::close()`). A code used stands, and so does a free service paid for since (a renewal,
  an extra) or handed to another customer.
- **A prorated refund** — a service deleted with part of its price given back — takes back none: `left()` says so in the
  quote. Free services and codes stand; what else is still due is closed, but wallet credit, which came off the amount
  and is given all the same (`GiftGiving::settle()`).

A free service's own order refunded alone marks its gift `taken_back`. A purchase refunded in full leaves the next one a first
purchase again, gifts and all.

### Locks and retries

- **The order of the locks**, the same everywhere: the rows of the offers with a cap, by id and before anything else is read
  (`OrderGifts::lock()`), the discount code's where the order has one (`DiscountCodes::lock()`), the customer's row, the
  order's, then its gifts' and what they write. Under repeatable read a transaction's first plain read fixes what it sees, so
  the uses counted after those locks are as the last order left them.
- **Every transaction here is tried again on a deadlock** (`Ledger::ATTEMPTS`) and reads what it judges inside: `keep()` may
  run twice for one order, and `onDelivered()` reads its rows afresh, since what its first try held in memory was rolled back.
- **No locking read or delete that may find nothing**: under MySQL it holds the gap where another customer's new row goes.
  So `keep()` deletes an order's gifts only when it has some, and the open order is found plainly, then locked by its id.
- `Tests\Support\Deadlocks` plays such a deadlock ([Testing](Testing.md#the-base-classes)).

### The owner's side and the report

`GiftOffers` lists, saves and words the offers for the panels and the bot (`/purchase-gifts`): its limits, its forms' errors
under `items.<place>.<field>`; a gift that stood in the offer already is never refused for what became of its plan since. An
offer's items keep their ids as it is saved, so the orders' gifts and the report still know them, and a form sends the
`updated_at` it was opened on: saved by someone else since, it is a 422 on `updated_at` (`OpenedRow`,
[Conventions](Conventions.md#only-once)). A new one goes under an `Idempotency-Key` (`create()`, `KeyedRequests`): two of
one offer would give every order its gifts twice. `GiftWarnings` says beside an
offer what reaches nobody or costs more than it looks — a word to the owner, never a refusal. `GiftReport` counts the gifts
by when they were given, those taken back left out: the orders and what they brought, the cost in Toman where it is known
(wallet credit, a free service's price, what the codes really took off), and how often each gift went; `given()` lists them
one by one, `status=failed` those support is asked to give again. `EarlyRenewals` answers what renewing a service early
brings, and until when, for a page of services in a few queries — one while no early offer runs —: the service's own
screen, the reminder of its end and the Store API's `early_renewal` say it.

## Referrals

Only a customer the shop has never seen becomes a referral (`ReferralService::attribute()`, called by
`Customers::register()` for a newcomer) — a known customer opening a link changes nothing. A commission is earned only on
money that came in (`Payment::moneyIn()`), at what it was worth (`Payment::worth()`): once per payment by a unique row, the `first_only` rule decided under a lock
on the customer and the payment read again under a lock of its own, so a refund at the same moment either comes first
(nothing earned) or finds the commission. A top-up's refund takes it back (its money leaves the shop: [Payments](#payments));
any other refund leaves it standing. `referrer_id` is kept as earned, so an account merge never moves past
earnings. A merged account is brought by the survivor's referrer, else the merged one's — never by one the survivor
brought themselves, at any remove, which would make a loop (`AccountMerger`).

`ReferralGifts` gives the start gift (on joining or on the first purchase with a price) and the plan reward, both
through `Rewards`; "bought" is `keptPurchases()`, so a purchase refunded since leaves the next one the referral's first.
The plan reward counts milestones of referrals who bought: each referral's first purchase claims the next one its count
reached — the lowest multiple of the admin's number above every milestone claimed so far — under a lock on the
referrer, by a row of its own made in one transaction with the free service's order. So two first purchases at once that
cross two milestones give both, lowering the number never pays out several at once, and a plan that cannot be given now
claims nothing: the next first purchase does. The order is settled and delivered after that transaction, as a gift code's
is (`Rewards::openPlan()`, `settleOpened()`) — by `GiveGiftsTask` (`ReferralGifts::resume()`) when the process died in
between —, and one that cannot be settled is cancelled, the milestone freed.
While a fake-referral alert stands (`ReferralAlerts`: a burst of joins, or many referrals none of whom bought) both are
withheld and recorded as decided, so clearing the alert never pays them later. A referral with `bought_elsewhere_at` (an
import's) is a buyer for the second kind, and `ReferralAlert::standing()` — what the gifts and every list read — leaves
out one raised before that was known. `ReferralService` resolves
`ReferralGifts` from the container when needed: `ReferralGifts → Rewards → PaymentService → ReferralService` would
otherwise be a constructor loop.

## Agency

An agent is a main-shop customer with a level (`users.agency_level_id`) and their own bot — a whole shop of its own. A
request is approved or rejected by compare-and-swap; approval opens the shop (bot row and wallet), ending the agency
switches the bot off and keeps its shop for a return. The agent buys traffic at their level's price per GB; every delivery
of their bot draws from that pool first, once per order — with the traffic its gifts add (`TrafficPool::bytesFor()`,
[above](#judged-before-the-delivery)) —, and gives it back if the delivery fails (`OrderService`'s `withTraffic()`) — a
usage plan's draws nothing, its service's usage drawn as it is metered ([below](#pay-as-you-go)).

Whether the pool pays for a sale is one judgement, `Bot::trafficRefusal()` — an unlimited quota, or too little left, in `TrafficShortException`'s words —: the delivery draws by it, a plan it refuses is not offered
(`ServerSelector::covers()`), and `ManualOrders` asks it before anything is made. A renewal that replaces renewals ahead
draws its own traffic as the replaced ones give back theirs left (`TakeBacks::freed()` counted when it is
offered, `dropped()`'s give-backs with its delivery, `TrafficPool::LINE_REPLACED`), and is refused before its panel is
asked when the panel's numbers would leave the pool below nothing (`poolHolds()`).

**What is on the panel already is never refused.** A sale, a renewal or extra traffic whose panel took it and did not answer
has its traffic given back with the failed delivery. Once it is found there — a renewal's or an extra's by another change of
the service (`settle()`), any by its retry, for which a pool too short has the panel asked (`hasAlready()`) — it is recorded
and drawn whatever the pool has, below zero if it must be: refused, a change would be passed over and given again by its
retry, and a sale's client would work with nobody charged for it.

The agent's "cannot sell anything" warning weighs the plans bought alone (`ServerSelector::shortage()`: its smallest plan among `Plan::purchasable()`): a
plan only renewed does not keep it quiet. The program's settings live in the main bot's rows whichever shop reads them.

### What the owner keeps from an agent's shop

It lives on the `Bot` model, which every module may name:
`bot_hidden_servers` (`Bot::hiddenServerIds()`, `hidesServer()`, read once per row) and `plans.hidden_by_owner`. There
is no global scope on `Server` — existing services, the sync, deliveries and grants need every server. The filters are
where something new is sold: `ServerSelector::choicesAmong()` skips an entry on a hidden server (a plan left without one
is `NO_CHOICE`, the entry `HIDDEN_SERVER`) — but not for a paid order's delivery (`resolve(paid: true)`,
`ProvisioningService::provision()`) —; `SubscriptionActions::move()` (anyone's but the owner's) refuses one as it does a
server that does not exist, its name unsaid; `ManualOrders` and `PlanService::validateServers()` (a server the plan was
not on already) refuse one in `HIDDEN_SERVER`'s words —
`moveTarget()` does not, so the owner's `ServerMigrations` and single moves carry an agent's services too —; and the
lists of choices read `Server::shown()`, the current shop's servers but its hidden ones: `TestServers::choices()`,
`TestAccountDirectory::servers()`, `StoreCatalog::status()`, `PlanService::options()` and `DiscountCodes`' servers.
`Plan::active()` (and `Plan::onSale()`) leave hidden plans out, and `Rewards` gives no prize of one; nothing in
`PlanService` writes the column — only `Catalog\Services\AgentRestrictions` (the owner's
`PUT /agency/agents/{id}/hidden`) — and `duplicate()` copies it. Renewals and extras of a service already on a hidden
server, or of a hidden plan, go on: they make nothing new.

### An agent's terms of selling

`Agency\Services\AgencyStanding` keeps them: `bots.agency_expires_at` and `monthly_minimum`, with
`selling_suspended_at` and `suspension_reason` (`Bots\Enums\SellingSuspension`: expired, minimum, manual) and markers
that keep each warning to once (`expiry_warned_at`, `minimum_warned_month`) and each month judged once
(`minimum_checked_month`, a Jalali `YYYY-MM` that compares as its month — `Support\JalaliMonth`, on the shop's clock).
Each reason is worded once, `SellingSuspension::words()`: the agent's notice and account line in the main bot, the
main group's report (then `remedy()`, the owner's way back) and, copied word for word, the panels' `SELLING_SUSPENSION`.
The program's minimum and an agent's own are one field (`AgencySettings::minimumOf()`): whole Toman, 0 for none —
`monthly_minimum` null.

`Bot::sells()` is the one question every door asks — true for the main bot; an end passed counts at once, before
`Agency\Tasks\AgencyStandingTask` (hourly by default) writes it down — a run cut short is gone on from by the next, from
the shop after the last it judged (the setting `agency.standing_judged`). It is never `Bot::status()`, which would stop the bot, its
webhook, panel, website and tasks. Where the answer must be the database's as it is now — a bot's polling process keeps
its shop's row for seconds, and a suspension holds from the moment it is written — the door asks `Bot::sellsNow()`,
which reads an agent's row again (without a lock: a free test locks the shop's row before its customer's):
`OrderService::open()` asks it a second time inside its transaction, under the customer's row lock, and `Rewards::give()`,
`Eligibility::givable()` and `GiftCodes::redeem()` ask it too. The doors:

- **orders** — `OrderService::open()` (every purchase, renewal, extra and top-up — never `OrderType::Traffic`, bought in the
  main shop), `openGift()`, `createRenewal()` and `AutoRenewal::due()`;
- **what is offered** — `ServerSelector::covered()` and `weigh()` (no plan), `CustomerRenewal`
  (`RenewalRefusal::SellingSuspended`), `CustomerExtras::offersFor()`/`quote()` (not `refusal()`, which the delivery of an
  extra paid before asks), `TestAccounts` (`TestRefusal::Suspended`);
- **what is given** — `Rewards::give()` and `Eligibility::givable()` before it: Toman still is (`RewardKind::isSold()`), so a
  wheel slice is drawn among Toman and «پوچ» alone, and a gift code worth a plan is refused
  (`RewardUnavailableException::SUSPENDED`);
- **support** — `SubscriptionActions::extend()` (the owner still may); the shop's staff read one wording,
  `SellingSuspendedException::STAFF`;
- **the website** — `CustomerCheckout::ordering()`: a 503 with `taking_orders` false, receipts still taken; what only prices
  an order says it as a 422 on `status` (`SellingSuspendedException::onStatus()`);
- **the bot** — `CheckoutScreen::buy()`, and `BotText::SellingPaused` in place of the screen (`CheckoutScreen::paused()`) at
  the plans, a renewal, an extra, a free test and every step of a top-up: a message's text, never a popup's, so the
  agent's HTML shows as written.

Delivery asks nothing: what was paid is delivered. With automatic renewal waiting, `ServiceReminders` reminds a service
with «تمدید خودکار» on of its end too.

Every suspension and lifting is a conditional UPDATE, so two runs, or a run and the owner, tell the
agent (`CustomerNotifier::agencySuspended()`, `agencyResumed()`) and the main group (`ShopReports::agencySuspended()`)
once. A minimum suspension is lifted by the month in progress reaching the minimum — at the traffic order's delivery
(`AgencyStanding::bought()`, after the commit, never failing it) or by the next run —, and a short month is not
suspended for at all when the month in progress reached it before the run judged it. One reason stands at a time
(manual over expired over minimum): lifting the stronger lifts all, a short month's included — except an end lifted
(`AgencyStanding::liftEnd()`): the minimum of last month, left unjudged while the end held the shop, is judged then, and
when both last month and the month in progress fell short of it, the shop stays suspended, now for the minimum, in one
conditional write (the agent and the group told so). An agency's end the program's term works out at approval is held
to the database's bound (`AgencyActions::approve()`, [Database](Database.md#time-and-the-2038-bound)).

### A renewal of the agency

A renewal request («درخواست تمدید نمایندگی») is an `agency_requests` row of `kind` renewal: `AgencyActions::requestRenewal()`
files one under a lock on the agent's row — `mayRequestRenewal()`: an agent with a shop whose agency has an end, no
renewal waiting —, from whichever shop asks (the agent's panel and their bot's «مدیریت» run in theirs), its report in
the main group. `renew()` approves it with an end (null: none; never earlier than an end still ahead): the verdict and
the end (`AgencyStanding::moveEnd()`) in one transaction that locks the agent's row first, as `revoke()` does; after the
commit the agent is told the renewal (`CustomerNotifier::agencyRenewed()`), then `AgencyStanding::settle()` settles the
end as one changed on the agents page settles (liftEnd(), the minimum's months), so their bot selling again is told
after it. `termEnd()` is the program's term on from the agent's end while it lies ahead, from now once it passed
(`AgencyStanding::renewalEnd()`), refused — no term, no end, past the bound — as a 422 on `expires_at`; the report group's
«تایید» gives it, and so does the panel when it names no end.

The agents page's own change (`AgencyActions::change()`) is one transaction too: the level locked — as its delete locks it,
so neither slips past the other —, then the agent, whose terms are written only as they were opened
(`users.agency_saved_at`, [Conventions](Conventions.md#only-once)); `settle()` and the notice follow the commit. `judge()`
writes about an end only while the row still has the end it read — the hourly task reads every shop first, and an end a
renewal moved meanwhile is neither suspended nor warned of as it was. `approve()` refuses a renewal outright
(its `assign()` would start the agent's terms afresh, a suspension and the minimum's months gone); `reject()` serves both
kinds; `revoke()` closes a renewal still waiting (`RENEWAL_CLOSED`).

## Pay as you go

«پرداخت به ازای مصرف» ([the owner's page](Pay-As-You-Go.md)) is the module `Metering`. A plan with `billing` `usage`
(`Plan::isUsage()`) makes a service with `metered` true: no quota and no end on its panel, its usage read, turned into
wallet lines, and its client switched off while nobody pays for it. `Metering\MeteredGates` holds every refusal the other
features have for one, each worded once. A plan's kind changes only while nothing points at it, and to usage only while
nothing gives it: `PlanService` asks each `Catalog\Contracts\GivesPlans` of the container's list — `Rewards\Services\PrizePlans`
(the draw, the wheel, the gift codes), `Rewards\Services\GiftPlans` (the gift offers, and the free services orders are
promised still) and `ReferralSettings` — where the plan is given, so Catalog names neither module. A new
way to give a plan implements it and joins the list. A delete asks those that keep their plan (`keepsPlan()`: `GiftPlans`
alone, whose orders were promised the service) under the plan's lock; a prize whose plan is deleted is given no more.

**The columns** are on `subscriptions` (`meter_*`), since every read of a client writes them in the statement that keeps its
answer:

- `meter_counter_bytes` — the cursor: the panel's count (upload and download) up to which usage was taken;
- `meter_unbilled_bytes` — used, not charged yet; `meter_billed_bytes` and `meter_spent` — charged in all;
- `meter_gb_price` — the price last charged at, for a service whose plan is gone; `meter_charged_at` — its last charge;
- `meter_off_at` and `meter_off_reason` (`wallet` or `pool`) — what the shop decided; `meter_panel_off` — the panel's last
  word on its switch;
- `meter_warned_at` — the low-balance reminder told.

**A reading moves the cursor** by one pure rule, `Meter::advance()`, wherever a client is read (the meter, the sync, a
refresh, a change's read back):

| The panel says | What is used | The cursor |
|---|---|---|
| nothing, or 0 | nothing | stays |
| the cursor or more | what it grew by | goes to it |
| the cursor or more, by more than a client could use since the last reading (`MOST_A_SECOND`, 10 Gbit/s) | nothing yet: held until a reading `CONFIRM_SECONDS` later or more is as high, which then counts all of it | stays |
| less than half the cursor, for the second time in a row and grown since the first (by no more than a client could use) | what it grew by since the first | goes to it |
| less, otherwise | nothing: a panel that rounds, or a dip | stays |

So no byte is charged twice and none is given back, and the gap between two readings does not matter. A count that fell to
less than half started afresh, or came back with an older backup of the panel; the two look alike, so what it said when
first read is billed to nobody — it may have been, before. After a reset that is a minute's use, normally. Not told apart: a
panel back at an older backup and, once its count was taken, at a newer one again — the jump back is growth, billed. The
write is guarded
on the cursor and the unbilled bytes it was worked out from; a charge made meanwhile makes it lose, and the next reading
brings the same bytes. Since a held count never moves the cursor, a wrong one leaves nothing behind: what the panel counts
next is ordinary growth, not a count started afresh. A service made starts its cursor at its new client's own count, as
does one moved ([Internals: services](Internals-Services.md#a-service-paid-as-it-is-used)).

**A charge** is `Meter::settle()`: one transaction of database work alone, tried again on a deadlock (`Ledger::ATTEMPTS`),
that locks the service's row, then its customer's, then — in an agent's shop — the agent's bot. Always in that order.

- What it takes is `owed()`: whole Toman, rounded down, at `priceOf()` — the plan's price per GB as last worked out
  (`Plan::gbPrice()`: a stale rate leaves the last one), or `meter_gb_price` once the plan is gone. The bytes it pays for
  (`paidBytes()`) leave the unbilled; what is worth less than a Toman waits as bytes.
- When: `due()` — the least charge reached, a day since the last (`CHARGE_EVERY_SECONDS`), or the wallet would come to the
  stop balance — or `$forced`: a delete, a switch-off, a move, or a customer whose services together left nothing.
- The debit is never refused (`UserActions::DEBT_MAX`): the traffic is used already. The next top-up pays the debt.
- It writes a wallet line (`Meter::LINE`) and a `usage_charges` row beside it.
- In an agent's shop, `TrafficPool::meter()` draws every byte metered and not drawn yet: with each charge, once they come to
  1 GB (`DRAW_EVERY_BYTES`) or to what is left, and when forced. It draws before the wallet is debited: the wallet line's
  foreign key shares the bot's row, which the draw locks for itself, and the other way round two charges deadlock. A draw
  without a charge is a `usage_charges` row of no money (`bytes` 0, `pool_bytes` above 0). The pool may go below zero by
  what was used already.

**On and off** is two steps. `Meter::decide()`, database work alone: `offFor()` decides under the service's lock from what is
**left** — of the wallet once all that the customer's metered services owe is taken (`walletsLeft()`), of the agent's pool
once every byte used in the shop is drawn (`poolsLeft()`). `Meter::follow()` then brings the client to it:
`ProvisioningService::followMeter()` switches it and reads it back — one that reads back as it was is a switch its panel
failed —, the last bytes are charged, and the customer is told. A switch whose answer was lost is charged and told by
`found()`, once a read sees it. Weighed one by one, many services on one wallet would each stay under the least charge and
all run on.
Everything the customer is shown goes by the same sum: `resumeNeed()`, the low-balance reminder, `covered_bytes`,
`startsOff()` and the state (`standsAt()` reads it only where it may tell otherwise, so a list costs no query a row). A
service off for the wallet comes back once what is left is past the stop balance by the least charge
too, so a small credit does not switch it on for a minute; one off for the pool needs no margin. `Subscription::runs()` —
neither support nor the meter has it off — is what every change sends to a panel as the client's switch. `stateOf()` is the
one reading of where a service stands (`running`, `off_for_balance`, `paused`, `disabled`) for the bot, the panels, the mini
app and the Store API.

**`MeterUsageTask`** runs every minute, once for the whole installation, last of the run and with at least 10 seconds of its
own (`LEAST_SECONDS`):

1. servers with metered services, read longest ago first, in 70% of its time (`READING_SHARE`): each read
   (`ProvisioningService::meterServer()`: one list of its clients, or each on its own for a few), then its services
   charged. A panel in backoff is not asked, and what was read before is charged all the same;
2. services gone from their panels in the last day, charged what they owed;
3. every switch decided, by what is left of the wallets and the pools, read for a batch of services at once: where nothing
   is left, all of the customer's (or the shop's) services are charged whatever they owe and off. No panel is waited for
   before all are decided;
4. the clients brought to that: those decided just now first, then those a panel was asked for before (`waits()`). The
   panels take turns, those that failed a switch, and those waited for longest in this run, last; one that fails 3 in a row
   (`GIVE_UP`), or is out of reach, is left for the next run. So a panel in trouble keeps no other panel's services on; the
   log has one warning a panel and run. Each service is decided once more right before its panel is asked, so a top-up paid
   while other panels were waited for keeps it on. The last bytes a switch-off charges may take others with them: 3 and 4
   again then, up to 3 times over (`PASSES`) — once the time is over, only for those no panel is asked for, so that a new
   reason is always told;
5. the low-balance reminders (`UsageWarnings::check()`), but for a customer this run switched off.

**A clock that was wrong** must not stop the meter: a time kept more than `Meter::CLOCK_SLACK` ahead of now
(`Meter::ahead()`) was written while the server's clock was ahead. A reading is kept over such a `last_synced_at`, a charge
is due after such a `meter_charged_at`, and such an entry of the switches asked for is forgotten.

Charges are written quietly (`ChangeFeed::quietly()`) and each shop charged moves its screens once a run. The switches asked
of the panels lately are kept between two runs (the setting `metering.switches_asked`). A client its panel keeps switching
off by itself (a cap set there by hand, say) is switched on less and less often, an hour apart at most; one its panel does
not switch off is asked for again after 1, 2, then every 3 minutes, since nobody may be paying for what it uses.

**`RollupUsageTask`** runs every 5 minutes; a few-row probe says which shops have work. `UsageRollup::due()` gathers each
customer's charges of a Jalali month that is over into one `usage` order, fulfilled as it is made
(`PaymentService::recordUsage()` writes its payment, moving no money), and claims them by `usage_charges.order_id` in the
same transaction: the unclaimed charges are the state, so a month missed is caught up and none is gathered twice. A charge
of no money makes no order by itself, and is claimed with its customer's next.
`closeFor()` does it at once when the customer's last metered service is deleted. Then the services a wallet kept off longer
than «حذف سرویس خاموش‌شده» are deleted (`removesAt()`) — one gone from its panel not while it may still be taken back.

**What the month counts as.** `Order::spending()` takes `usage` orders in (`Order::SPENDING`), so loyalty counts them all;
cashback matches one as a purchase paid by the wallet. From 1 GB on (`Order::USAGE_BUYS_FROM`) it is also one of
`keptPurchases()` — the start gift, the plan reward, the fake-referral alert, the wheel's buyers-only rule — and enters the
nightly draw, one entry at most a customer: a bill of a few Toman must not make a fake referral or a draw entry. It never
earns a referral commission, is never refunded, and is no sale of the dashboard or the daily report, which say usage by the
day it was charged. The purchase itself is a first purchase, unless its plan has no creation fee at all: one brought to 0 by
the first-purchase price or a code still is.

**A purchase** of a usage plan is refused inside `OrderService::openPurchase()` while the wallet is below zero
(`WalletInDebtException`) or another usage service of the customer's is off for it (`UsageServiceOffException`). Else it is
sold whatever the balance, and `ProvisioningService::provision()` makes the client switched off when `Meter::startsOff()` says
so. An agent's pool gives nothing at the sale; any traffic left sells one.

**Whether a shop sells them** is `MeteringSettings::sells()`: `payg_enabled`, and its «کیف پول» method switched on
(`PaymentMethod::walletOn()`). `ServerSelector` asks it for every door, once a shop: `judge()` says which of the two it is
in the owner's words (`USAGE_OFF`, `USAGE_WALLET_OFF`), `offers()` leaves the plan out and `resolve()` refuses it — but not
a paid order's delivery, nor an order support makes by hand. The meter asks neither.

## Customers

`Customers` registers every newcomer one way — the bot, or the website's Telegram, email or Google sign-in — in one
transaction with their referrer and the report; a report the database refuses takes the newcomer back. A Telegram
profile is kept as `Customers::profile()` reads it: a first or last name that shows nothing (`Support\Text::blank()`:
spaces of any kind, zero-width or filler characters alone) is no name. A visit alone is
written at most once a minute and quietly (`ChangeFeed::quietly()`), so presence does not make every open panel reload.
`UserActions` holds support's decisions about an account (the website's admins never touch an admin's or an agent's).

A customer group with `with_referrals` («زیرمجموعه‌ها هم عضو شوند») takes its members' referral chains in
(`CustomerGroups::referralsJoin()`: `users.referred_by` walked level by level, each customer once, in chunks, the banned
too, never an admin, an agent or the acting admin's own account (`Actor::is()`) — the chain stops at them, and one of
them put in a group by hand passes it on to no one): for each such group a customer newly joins (`assign()`, `join()`),
for every member as the switch goes on (`update()`), each in the same transaction as the write — tried again on a
deadlock (`Ledger::ATTEMPTS`) —, its levels read with locking reads, and for a newcomer through a member's link
(`referred()`, in `register()`'s transaction; nothing through an admin's or an agent's link). `referred()` uses plain
reads, so sign-ups never wait on each other; on MySQL or MariaDB those may see the database as it was when the sign-up
began, so a newcomer whose sign-up ran while an admin's save was walking their referrer's chain — seconds, switching on a
big group — can, rarely, be left out, to be put in by hand. Leaving cascades nothing, and an import's referral ties bring
no one in (`Imports\Writers\ReferralWriter`). The cascade rides on the grant that allowed the write.

`CustomerPictures` is the one rule for uploaded pictures (receipts, ticket pictures): judged by their bytes, re-encoded,
one budget per customer, refused with a 503 while the host's disk is nearly full.

## Tests

The feature tests are named after what they cover (`PaymentSettlementTest`, `DiscountsTest`, `CashbackTest`,
`ReferralGiftsTest`, `Admin*ApiTest` for each screen). Build rows with the `Tests\Support\Fixtures` helpers — `plan()`,
`sellingServer()`, `buy()` (paid from the wallet), `paidByCard()`, `wallet()`, `agent()`, `agentBot()`, `traffic()`,
`discountCode()`, `sale()`, `loyaltyTier()`, `cashbackOn()`, `giftCode()`, `wheelOn()`, `lotteryOn()`,
`referralProgram()`, `customServicesOn()` — and see [Testing](Testing.md) for the fakes (a fake panel, a fake Telegram).

The gifts that come with a plan are held by `GiftPromisesTest` (what is promised, and that no offer costs one query),
`OrderGiftsTest` (kept, the caps, judged and drawn, a delivery tried again), `GiftGivingTest`, `GiftRefundsTest`,
`RenewalGiftsTest`, `Unit\Rewards\GiftPromiseTest` (the key) and each door's own (`BotPurchaseGiftsTest`,
`Store\StorePurchaseGiftsTest`, `AdminPurchaseGiftsApiTest`, `AdminPurchaseGiftsReportTest`); their rows come from the trait
`Tests\Support\GiftRows`.

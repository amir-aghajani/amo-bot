[فارسی](fa/Releases.md)

# Releases

What each release brought, newest first: a change a shop's owner, its customers or a website's developer would notice.
The section of a version is its release notes — the release workflow publishes it on GitHub, and the panel's update
screen shows it to every shop before it updates ([Releasing](Releasing.md#publishing-it)).

While a version is being made its changes collect under **Unreleased**; releasing it renames that heading to
`## Version <version>`. The versions follow [Semantic Versioning](https://semver.org/).

## Unreleased

## Version 0.15.1

**For a server in trouble: stop its services with their time and traffic kept, close its renewals, or close its new
purchases.** Each is a choice of its own, on the server's page («سرورها» › the server › «فروش و توقف سرویس‌ها») and in the
bot («🖥 سرورها» › the server › «🚦 فروش و توقف»). Your servers serve every shop, so each choice holds for your agents'
customers too.

### Stop a server's services

«توقف سرویس‌ها» holds the time and the traffic of every running service on the server, from that moment until you press
«راه انداختن سرویس‌ها». A service that had 12 days left still has 12 days then
([Servers](Servers.md#stopping-its-services)).

- **The services are switched off on the panel**, one after another: with many of them it takes a while, and costs nobody
  time. What a service uses until it is off is counted. If the panel does not answer, the time is kept all the same, and
  switching off is tried again by itself.
- **Your customers can be told**: one message as their service stops, with the reason you write, and one as it runs
  again. Untick «خبر به مشتری‌ها» to tell nobody.
- **Nothing is sold or renewed on the server meanwhile.** A renewal paid before is added to the service. A new service
  paid before waits under «سفارش‌ها» › «نیازمند رسیدگی».
- **Moving a service to another server** starts it there at once, with what it had left.
- **Not on every panel**: wg-easy, a server that sells packages, and a «پنل سفارشی» whose recipe cannot switch a client off
  and on cannot stop their services. Their renewals and purchases can still be closed.

### Close a server's renewals

«بستن تمدید»: nobody renews a service on the server, and «تمدید خودکار» charges nothing. Extra time is closed with it; extra
traffic and devices are not. Ended services are not removed by themselves meanwhile, so a customer who could not renew
does not lose theirs ([Servers](Servers.md#closing-purchases-and-renewals)).

### Close a server's new purchases

«بستن خرید»: nothing new is sold on the server, free tests included. The services it has run on and are renewed, orders paid
before are delivered, and you can still move services onto it. A plan sold on other servers too stays on sale there.

### Renewing with a package built

With «سرویس دلخواه», a customer can renew their service with a package they build even while no server has room for a new
one: a renewal makes no new service ([renewing a built service](Custom-Services.md#renewing-a-built-service)).

### For website developers

- A service may have `status` `frozen`, with `frozen` saying since when and why: show it with the running ones, and do not
  count its days down ([a service stopped with its
  server](Store-API-After-Buying.md#a-service-stopped-with-its-server)).
- `renewals_closed` says that the service's server renews nothing for now.
- `GET /subscriptions?status=current` lists the running and the stopped services together. `status=active` leaves the
  stopped ones out.
- Two new notice types: `service_frozen` and `service_unfrozen`.
- **Renewing with a package built while no server can take a new service**: `custom_services` of
  `GET /subscriptions/{id}/renewal-plans` may then be true while the shop's own is false, and `GET /custom-services` gives
  its `tiers` and `options` with `offered` false: go by `custom_services` of the service, not of the shop
  ([renewing with a package built](Store-API-Buying.md#renewing-with-a-package-built)).

## Version 0.15.0

**Eight new ways to pay: five payment methods, and a coin straight to your own wallet on three networks. None of them has
been tried against a live account, a live network or with real money**: each was written from what its service publishes
(but for PayStar, below), and tested against stand-ins made from that. Before customers use one, make one small payment of
your own with it, and see the money arrive and the order delivered.

### Five new payment methods

Your customers can pay in five more ways: PayStar, for Iran's bank cards; OxaPay, Crypto Pay and CoinPayments, in
crypto; and Telegram Stars, inside your own bot. Each is added in «فروشگاه › روش‌های پرداخت» › «افزودن روش پرداخت»,
takes no receipt, and delivers the order once the payment is confirmed.

- **PayStar** («پی‌استار») — online payment with any Iranian bank card ([Payment methods](Payment-Methods.md#paystar)).
  Register a gateway for your shop's domain at my.paystar.ir, then enter its «شناسه درگاه» and «کلید امضا» here. Things
  to know:
  - **try this one first of all**: PayStar's own documentation is closed to the network we wrote it from, so it was
    written from second-hand descriptions of PayStar's API;
  - a customer who pays and does not come back to the shop within 10 minutes gets the money back from PayStar, and the
    order is not delivered. The payment is held for you, and the report group says so;
  - keep «بررسی پرداخت‌های آنلاین» and its «فاصله پرسیدن، صفحه پرداخت باز» at a few minutes.
- **OxaPay** — the customer pays in the crypto they pick on OxaPay's page ([Payment
  methods](Payment-Methods.md#oxapay)). Make a Merchant API key in OxaPay's dashboard (Merchant Service) and enter it
  here; there is no address to paste. Things to know:
  - a payment that comes short is never delivered by itself: it is held for you. Set the underpaid cover at OxaPay to 0
    all the same;
  - its test mode moves no money but does deliver the order;
  - we could not read OxaPay's terms: read them before you rely on it.
- **Crypto Pay** («کریپتوبات») — the customer pays an invoice in Telegram's `@CryptoBot` from their balance there
  ([Payment methods](Payment-Methods.md#crypto-pay)). Make an app in that bot (Crypto Pay › Create App) and enter its
  token here; give the bot your shop's webhook address too, for payments to be confirmed at once. Things to know:
  - **Crypto Bot lists Iran among the regions it does not serve**: by its rule, residents and citizens of these may only
    withdraw, and an account may be limited. Weigh that for the money gathered there;
  - it refuses deposits from some services, the exchanges Nobitex, Wallex, Bitpin and Ramzinex among them.
- **CoinPayments** — crypto again, on CoinPayments' page ([Payment methods](Payment-Methods.md#coinpayments)). It takes
  the Client ID and Client Secret of an API integration, and the letter your dashboard's address starts with. Things to
  know:
  - **by CoinPayments' terms, residents and citizens of Iran cannot have an account**, and payments need a verified
    Business account;
  - only its new platform works, not a *Legacy* account's keys;
  - switch its test coin LTCT off in Payment Settings: while it is on, anyone can pay a real invoice with it. The shop
    takes it for no money, and delivers nothing for it;
  - the coin must be confirmed within 60 minutes of the page being opened. A later one goes back to the customer, who
    claims it from CoinPayments' e-mail.
- **Telegram Stars** («ستاره‌های تلگرام») — the customer pays in Telegram itself, in your shop's own bot, with no
  gateway and no key ([Payment methods](Payment-Methods.md#telegram-stars)). An agent's bot takes its own Stars. An
  order's Stars are worked out of «ارزش هر ستاره به دلار» (0.013 dollars, what Telegram pays you for one) and your
  dollar rate. The bot answers `/paysupport`, as Telegram asks of a bot that sells for Stars, with «پشتیبانی». Things to
  know:
  - **make sure you can get the money out first**: Telegram pays through Fragment, from 1000 Stars up, a Star may have
    to wait up to 21 days before it can be withdrawn, and Fragment is reported to refuse Iranian phone numbers;
  - a customer of your website pays them in Telegram, not on the site;
  - a bot that does not hear Telegram opens no payment in Stars: with no `bot:poll` running, its webhook must be
    registered («ثبت Webhook» in «تنظیمات پنل › ربات تلگرام» registers every bot's);
  - a refund goes to the customer's wallet in the shop, never back as Stars;
  - a buyer who gets their money back from Apple or Google has the Stars taken from your bot, and the shop is not told.

**What to do first**: OxaPay, Crypto Pay, CoinPayments and Telegram Stars are priced by the dollar, so switch «دلار
آمریکا» on in «نرخ ارز» and see its rate accepted. Until then customers are not offered them. A price a plan has exactly
in dollars is asked as it is by the first three.

### Toncoin is GRAM now

- **The coin «تون‌کوین» is «گرام» (GRAM)** in «نرخ ارز», in the plans' and extras' prices and in Rikhtam's crypto
  payments, as the exchanges list it since its renaming. Its prices and its settings stay as they were, and its code in
  the API is still `TON` ([Exchange rates](Exchange-Rates.md#the-currencies)).
- **Its rate can be read from Nobitex and Wallex too**, not from Sarfe alone. If you saved its settings before, its
  sources stay as you saved them: add the two in «نرخ ارز» › «تنظیم». A symbol of the old name you typed yourself for
  Nobitex or Wallex gives no price any more: clear that field.

### Coins straight to your own wallet

Three more ways to pay need no gateway at all: the customer sends the coin to a wallet of yours, and the shop finds the
transfer on the network and delivers the order ([Payment methods](Payment-Methods.md#straight-to-your-own-wallet)).

- **«واریز مستقیم روی شبکه TON»** takes Tether or GRAM ([TON](Payment-Methods.md#ton)). Every payment has a comment the
  customer writes on the transfer.
- **«واریز مستقیم روی شبکه ترون»** takes Tether or TRX ([TRON](Payment-Methods.md#tron)). Beyond a few payments a day it
  needs TronGrid's free key.
- **«واریز مستقیم روی شبکه BNB Smart Chain»** takes Tether ([BNB Smart Chain](Payment-Methods.md#bnb-smart-chain)). It
  needs no key.

How it goes: the customer sees the exact amount, the network, the address and its QR code, in the bot, in the mini app
and on a page of the shop's. The amount is not round, since it is what tells one payment from another. If a transfer is
not found by itself, the customer or you give the transaction's hash with «ثبت هش تراکنش», and the shop looks for it for
24 hours. Things to know:

- **there is no one to call**: a coin sent to a wrong address or on another network does not come back;
- use a wallet of your own, never an exchange's deposit address, and enter the address in this one installation alone;
- a transfer of another amount, an exchange's fee taken off it say, pays nothing: once its hash is given, the payment is
  held for you. On TON alone, one with the payment's comment that is no less than the order's price does pay it. **A hash
  shows a transfer, not who made it**: have the customer show that it is theirs, and give each transfer once;
- on TON, a transfer that comes to less than the sum is not completed by the rest: while the payment's time lasts the
  customer is shown the address again and sends the whole sum once more; the first transfer is yours to settle by hand;
- a payment's amount is kept for it, and a late transfer looked for, for 48 hours after its 60 minutes. After that the
  amount may be another payment's; only the hash brings the transfer to its own, which is held for you;
- **a coin sent more than 30 minutes after those 60 must still be worth the sum** at your shop's rate then (up to 3% less
  is taken). Worth less, or with no rate the shop can go by, the payment is held for you, and you give the customer what
  the coin is worth today ([Payment methods](Payment-Methods.md#money-that-comes-late));
- the shop's tasks must run every minute, and its server's clock must be right.

**What to do first**: switch the coin on in «نرخ ارز» («تتر», «گرام» or «ترون») and see its rate accepted, and set the
method's least amount above what exchanges send at the least.

### Every online gateway

- **Customers are told when their payment goes to support.** When the shop holds an online payment by itself, its
  customer now gets a message while the order is still open too, not only when it had closed ([Payment
  methods](Payment-Methods.md#a-payment-held-for-you)). Four texts for it are new in «متن‌های ربات»: «پرداخت آنلاین
  تایید نشد و به پشتیبانی رسید», for a payment nobody knows was paid; the same for a coin; «پول پرداخت آنلاین
  برمی‌گردد», for one whose gateway gives the money back; and «پول پرداخت آنلاین با ایمیل برمی‌گردد», for one at
  NOWPayments, OxaPay or CoinPayments, whose customer may have to claim it from an email. The text that was «پرداخت در
  بررسی پشتیبانی پس از بسته شدن سفارش» is now «پرداخت آنلاین به بررسی پشتیبانی رسید» and is sent for open orders too: if
  you reworded it, read it once more.
- **At Zarinpal, Zibal, Vandar, PayPing and AbanGateway more orders wait for you than before.** When one of them says a
  payment was paid, does not confirm it, and then gives the money back or calls it unpaid, the payment is held for you
  and its order waits. Before, the customer could pay it again at once. Look the payment up in the gateway's panel, give
  the customer what is theirs if the money is with you, and press «لغو پرداخت».
- **No second page while money is in.** Once a gateway says a payment was paid, or money came in on it, and it is not
  settled yet, paying the order again with the same method opens no other page. Where the gateway takes a sum in parts
  (AbanGateway, AtlasPay, CoinPayments), the customer is led back to its open page to pay the rest. Nor does the
  «💳 پرداخت» of a page that opens once (Vandar, PayStar) lead anybody on while another payment of the order is with
  support or has money in.
- **AbanGateway: an invoice paid in part stays payable** on the same page for as long as AbanGateway gives it, not only
  for the shop's 30 minutes ([AbanGateway](Payment-Methods.md#abangateway)).
- **A transaction named on a payment is followed until the gateway answers about it, for up to 24 hours**, whatever
  became of the order: one named by the customer's return (BitPay.ir, PayPing, PayStar), by the gateway's own signed
  word (NOWPayments, Crypto Pay), or by you. If the gateway gives no answer in all that time, the payment is held for
  you.
- **The customer is asked to come back from the gateway's page.** At BitPay.ir, PayPing and PayStar the payment is
  confirmed with what their return brings, so the bot's payment message asks for it, in a text of its own («بازگشت به
  فروشگاه بعد از پرداخت آنلاین»). The mini app asks it before every gateway's page.
- **The customer is told not to pay twice** when a gateway does not answer their check: the text «درگاه پرداخت جواب
  نمی‌دهد» says so now, and to write to support if the payment is still not confirmed.
- **A payment you cancelled may come back to «نگه داشته شده»**, when its gateway says afterwards that money came. One
  that was held for you already when you cancelled it stays cancelled: at Crypto Pay, NOWPayments and Telegram Stars the
  report group tells you once what is new about its money. Only one made straight to your wallet is held again, when
  another transfer comes for it ([Payment methods](Payment-Methods.md#a-payment-held-for-you)).
- **«لغو پرداخت» on a payment held for you reminds you first**: if the money is with you and is this customer's, give
  them their due by hand before you cancel.
- **Notes and reports say where to look**: the gateway's panel, for Telegram Stars the bot's transactions in Telegram,
  and for a coin its network and your wallet. The payment shows what came for it and what was named on it, too («آنچه
  رسیده است», «شماره تراکنش ثبت‌شده»: [Orders and payments](Orders-And-Payments.md#payments)).
- **The bot answers `/terms`** with the text «شرایط فروشگاه», in every shop. Telegram asks it of a bot that sells for
  Stars, and every payment in Stars says that paying accepts these terms. Write your own in «متن‌های ربات».

### Fixed

- **Two emoji side by side in a bot text each get their premium emoji on every host.** On PHP 8.3 with an older PCRE
  library the two were read as one, and stayed plain.

### For website developers

- **A payment may be a coin sent straight to the shop's wallet**
  ([Buying](Store-API-Buying.md#a-payment-made-straight-on-a-blockchain)). The outcome is `link` as before, with a new
  field, `link.coin`: `currency`, `network`, `address`, `amount`, `memo`, `uri`, `qr`; `null` for every other payment.
  Show `coin.amount`, never `currency_amount`, as what to send. A site that changes nothing may go on opening
  `link.url`: the shop's own page shows the same.
- **`money_in` on a payment**: money came in and is not settled yet. Say so, and offer no way to pay again. Its `link` is
  `null` then, but with `money_short` (next), and on a gateway whose page takes a sum in parts (AbanGateway, AtlasPay,
  CoinPayments): there it stays, while the page is open, for the rest ([Buying](Store-API-Buying.md#money-in-not-settled-yet)).
- **`money_short` on a payment**, beside `money_in`: a transfer on a blockchain is final and less than the sum. While
  `link` is there the customer does pay again: show `link.coin` under a warning, for the whole sum. Without it, send them
  to support. `false` means only wait. Once it is `true`, a `503` of the check changes neither it nor `link`: go on
  showing what the last answer gave ([Buying](Store-API-Buying.md#money-in-not-settled-yet)).
- **`link` is `null`, too, for a page that opens once** (Vandar, PayStar) and for a coin sent straight to the shop's
  wallet, while another payment of the order is `held`, or one with the same way has `money_in` without `money_short`.
- **Say beside a gateway's button that the customer should let its page bring them back**: BitPay.ir, PayPing and PayStar
  are asked with what that return brings. The sentence is in [Buying](Store-API-Buying.md#paying-online).
- **`takes_transaction` on a payment, and `POST /payments/{id}/transaction`** with `{ "transaction": "…" }`: the
  customer gives the hash of their transfer. It is answered as `POST /payments/{id}/check` is, and the shop goes on
  looking for 24 hours. While the network is silent its `503` says in a new field, `kept`, whether the hash was kept: go by
  that, not by the words. A hash is no proof of who paid: only the shop's answer is
  ([Buying](Store-API-Buying.md#the-hash-of-a-transfer)).
- **`currency` may be `XTR`**, Telegram Stars, on a way to pay, a payment and a link. Amounts are whole; write «93
  Stars». The link opens Telegram. Show Telegram's terms sentence beside your pay button
  ([Buying](Store-API-Buying.md#a-payment-in-telegram-stars)). `TON` is written «GRAM»; its code is unchanged.
- **A checkout has new `422`s on `status`**: an earlier payment of the order with the same way has money in and cannot
  be shown again. Show the message, read the order, and go by `held`, `money_in` and `money_short`, not by the words.
- **The check's `503` has more messages**: a network that does not answer, and a payment with money in. Read the order
  again after one.
- **`payment_held` is now sent for an order still open too**, not only for one that had closed.

### For developers

- **Payment drivers** ([Drivers](Drivers.md#a-payment-gateway)): `GatewayHttp::call()` takes a last argument,
  `$secrets`, for a key that is part of the address, and masks any header whose name holds `token` as well.
  `GatewayUnavailableException` has `moneyIn` (money came in, the rest could not be said) and `oversized` (an answer too
  large to read). `Drivers\OnlinePage::openUntil()` moves a page's end later.
- **A gateway that signs its webhook or names a payment in it** must have its key in `Updates\HeldRequests::WEBHOOKS`,
  or what it sends during an update is lost; a test asks for it.
- **A method's own rate may be worked out of another currency's**: `Contracts\OwnRate`, as Telegram Stars do from the
  dollar ([Drivers](Drivers.md#telegram-stars)).
- **`Currency::XTR`, the Telegram Star, is a payment's currency only** ([Internals: exchange
  rates](Internals-Rates.md#the-telegram-star)). Read a code an owner sends with `Currency::listed()` and a payment's
  with `Currency::tryFrom()`, and write an amount with `unit()`. In the API a price takes `CurrencyCode`, and a payment
  or a method answers `PaymentCurrencyCode`.
- **The coin `TON` keeps its code**; its title is «گرام» and its symbol and unit are `GRAM`.
- **The bot hears one more kind of update, `pre_checkout_query`** ([Internals: Telegram
  bot](Internals-Telegram-Bot.md#a-payment-made-in-telegram)). Payments made in Telegram have a route of their own,
  `Dispatcher::payment()`, before any gate. A feature that needs another kind adds it to `allowed_updates` and calls
  `BotLifecycle::hearEverything()`. `BotState::webhookSet()` now takes the kinds too.
- **Payments straight on a blockchain have one base, `Payments\Drivers\Chain`**; a network is two classes
  ([Drivers](Drivers.md#payments-straight-on-a-blockchain)). Three tables of the installation's are new:
  `chain_wallets`, `chain_transfers`, `chain_asks` ([Database](Database.md#what-0150-changed)).
- **Two contracts for an online gateway**: `NamingByPayer`, whose payer may give the transaction too, and
  `FindsLateMoney` (`arrived()`, `cameFor()`), asked about every 15 minutes
  ([Drivers](Drivers.md#money-that-comes-late)). A `PayLink` may carry a `coin`.
- **A checkout may be refused with a `PaymentConfirmingException`** (422 on `status`): no second page is opened beside a
  payment with money in. A gateway whose page takes a sum in parts implements `Contracts\TakesRest`, and its customer is
  led back to that page.
- **A word named on a payment is followed until its gateway answers**, 24 hours at most (`OnlinePayments::NAMED_HOURS`): a
  gateway that knows no such transaction answers so, and never throws.
- **A gateway that says "paid" and then has to confirm it** wraps the confirming in `Drivers\OnlinePage::confirming()`,
  so what fails there leaves the money marked as in, and answers money given back with `wentBack()`
  ([Drivers](Drivers.md#a-payment-gateway)).
- **A payment's note is worded where it is shown**: `PaymentService::noteWords()` with `Enums\MoneyPlace`.
  `UnverifiedHold` has two new cases, `Unclaimed` and `CameLate`; `GatewayUnavailableException` has `seen` and `words`.
- **A payment in the panels' API** ([PaymentRow](API-Schemas.md#paymentrow)) has new fields: `coin`, `money_place`,
  `money_teller`, `money_in`, `money_short`, `held_transfers` and `named_transactions`.
- **`OnlinePayments::check()` is the shop's own ask, `checkAsked()` somebody's**: a hold made in the first is told to the
  customer by a notice.
- **A refusal may carry a fact for a program to read** beside its message: `DomainRuleException::facts()`
  ([Conventions](Conventions.md#errors)).
- **A list or a map is written into one key of a JSON column by `Core\Database\JsonKeys::write()`**: MariaDB refuses
  Laravel's own statement for it ([Database](Database.md#what-the-schema-must-keep)).
- **Floats are written with their shortest digits** whatever the host's `serialize_precision` is.

## Version 0.14.0

**If you sell traffic on a «پنل سفارشی», read the first item of «Upgrading» before you press «به‌روزرسانی»**: such a
server may stop selling and renewing plans with a traffic limit. If you have agents, this version also closes a small
leak to them, told first.

### Security

- **An agent could read the name of a server kept from their shop**, by asking to move a service to it. Such a server
  now answers an agent, and an admin of their website, as one that does not exist.
- **What a panel or a gateway answered, quoted in a report or a log**, has the shop's secrets hidden in more of the
  forms they may be written in.

### Changed

- **The import from MirzaBot and Faoxima** says of their Marzneshin, WGDashboard and IBSng panels that it does not bring
  them yet, and that you can add the server yourself in «سرورها». Their services stay behind, as before
  ([Importing](Importing.md)).
- **A second «فروش» on a server that makes each service on one inbound alone** (Rebecca, and now WGDashboard and IBSng)
  is refused in clearer words: «پنل این سرور هر سرویس را فقط روی یک اینباند می‌سازد؛ برای فروش این اینباند، اول علامت
  «فروش» اینباند دیگر این سرور را بردارید.»
- **A «پرداخت به ازای مصرف» plan on a panel that cannot carry it** is refused with the reason: «پنل این سرور سرویس را
  آن‌طور که «پرداخت به ازای مصرف» نیاز دارد خاموش و روشن نمی‌کند؛ این پلن روی آن فروخته نمی‌شود.»
- **The connection test in the bot** says what it finds in the panel's words, and shows the packages of a server that
  sells packages with their terms.

### Added

Six new connectors come first. **None of them has been tried on a live panel**: each was written from its panel's own
code or API reference, and tested against stand-ins made from it. Give a new server a test of your own before customers
buy on it.

- **Marzneshin servers** — «Marzneshin» in «افزودن سرور», for Marzneshin (مرزنشین) 0.6.0 and later: Marzban's fork whose
  users belong to services on several nodes. Its address is its dashboard's without `/dashboard`, and its one way in an
  admin's username and password — a sudo admin's where you can. Its services are what a plan sells, one or several
  together; a term may count from the first connection; «تغییر لینک» gives a new link and new configs; a customer can
  add a service by its link or one of its configs; a «پرداخت به ازای مصرف» plan may be sold on it. Know before you sell
  on it ([Servers](Servers.md#marzneshin)):
  - Marzneshin has no limit of devices or IPs, so «کاربر اضافه» is not sold there and a plan's devices are not enforced;
  - with an admin that is not sudo, a user you delete on the panel by hand stays in the shop with an error: the panel
    does not tell such an admin whether a user is gone or another admin's;
  - install 0.6.5 or later, and keep the panel's MySQL or MariaDB on UTC: on Tehran's time the panel cuts services 3.5
    hours early;
  - one user with a `-` or a dot in its name, brought from Marzban, can stop the panel from ending anyone's service:
    «تست اتصال» looks for it and refuses such a panel;
  - a user the panel itself fails to read stays in the shop with an error; the server's other services go on;
  - a host without an inbound is neither metered nor ended: do not sell it;
  - separate configs are read from `/sub` on the panel's own address: if a proxy stands in front of the panel, let that
    path through as well.
- **WGDashboard servers** — «WGDashboard» in «افزودن سرور», for WGDashboard 4.3.5 and later: the dashboard of a server's
  WireGuard tunnels. You give it the panel's address and an API key (switch *API Keys* on at the bottom of its
  *Settings*, and create one with *Never Expire*). Each of its tunnels is an inbound a plan can sell; a service is one
  peer there, and the customer gets its `.conf` file with a QR code. The panel itself ends a service at its traffic or
  its time, and a «پرداخت به ازای مصرف» plan may be sold on it. Things to know ([Servers](Servers.md#wgdashboard)):
  - one tunnel of a server can be marked «فروش» at a time: to sell two, add the panel twice;
  - set *Peer Remote Endpoint* in the panel's settings to the server's public address: it is what the customer's file
    connects to, and a tunnel with a private one is not sold on;
  - its AmneziaWG tunnels are listed switched off and not sold on: the panel loses the limits of their peers;
  - do not delete a tunnel that has services. The shop cannot tell a deleted tunnel from one the panel failed to load.
    So while the panel does not list one, its services stay as they are but cannot be read, renewed or deleted, and no
    other service of that server counts as deleted either, however often you refresh. If you did delete it, make an
    empty one with the same name on the panel and keep it: the next sync then counts its services as deleted. For a
    single service of the main shop, you can also use «حذف فقط از فروشگاه», offered once its delete failed;
  - the shop keeps what it sold in the peer's *Notes*, between brackets: do not edit that part. Where the panel loses a
    limit, the shop puts it back from there at its next sync. Until then the customer reads that the service could not
    be read just now;
  - a service may run a few minutes past its end or its traffic, and up to an hour where the server's clock may change
    for summer or winter time before the end;
  - time counts from the sale; there is no device limit and no «تغییر لینک»;
  - do not let a service back in with the panel's *Allow Access*: it runs without a limit until the shop's next sync.
- **wg-easy servers** — «wg-easy» in «افزودن سرور», for wg-easy 15.2.0 and later: the small panel of one WireGuard
  server. Its address is the one its sign-in page opens at, and its one way in is the admin's username and password,
  with two-factor sign-in off. Each service is one client, and its customer gets a WireGuard file with its QR code. What
  to know before you sell on one ([Servers](Servers.md#wg-easy)):
  - wg-easy has no traffic limit: only plans of unlimited traffic are sold on it, and no free tests, so buy a plan
    yourself to try it. «پرداخت به ازای مصرف» is not sold on it either;
  - a switch-off or a delete that fails there is undone on the panel too, so that it cannot cut the customer off later:
    the service runs on, and you ask for it again. Where that cannot be done either, the shop's log names the client;
  - the usage shown starts from zero whenever the panel or its host restarts, and whenever a service is switched off;
  - the panel's network has room for 253 clients unless you widen it: set the server's «ظرفیت» below that;
  - one file is for one device: used on two at once, it disconnects both;
  - a service's time counts from the sale, never from the first connection;
  - there is no «تغییر لینک»: wg-easy does not renew a client's keys yet;
  - Docker's `latest` tag of wg-easy still gives version 14, which the shop does not work with: run it with the tag
    `15`.
- **Eylandoo servers** — «Eylandoo» in «افزودن سرور», for the panel also known as EylanPanel and OVPN Manager: OpenVPN,
  L2TP, Cisco, WireGuard and sing-box on a main server and its nodes. Enter the panel's address and an API key; a plan
  picks any of its protocols, WireGuard instances and sing-box inbounds, and the customer gets one subscription link
  with all of them. Quota, device limit, a term from the first connection, switching off and on, a new link and
  pay-as-you-go all work. The panel is closed, so this connector was written from its API reference and its maker's
  open-source bot alone: connect your test service by each protocol you sell, and see on the panel that its time starts
  and that it ends. Good to know ([Servers](Servers.md#eylandoo)):
  - services end at midnight, never earlier than what was bought and up to a day later; set «ساعت سرور پنل» to the clock
    of the panel's server;
  - OpenVPN, L2TP and Cisco are always listed: tick only those your panel runs;
  - deliver the link; «کانفیگ» gives sing-box configs alone, and there is no «تغییر لینک» on a server that delivers
    configs;
  - a «تعداد کاربر» above 99 is no limit there: the panel has no "unlimited", so such a plan, and one without a limit,
    are both made with 100 connections. The shop still shows the number sold, and sells such a service no «کاربر اضافه»;
  - devices are counted for each protocol apart: give a plan with a device limit few protocols;
  - the panel keeps a quota to a hundredth of a MB, rounded up;
  - use the main admin's key, or a reseller of the *standard* kind: one on credit stops selling when the credit is out;
  - while the server has services, never replace its key with another account's: the panel does not show it the earlier
    account's users, and the shop would mark their services deleted for good. A new key of the same account is fine.
- **IBSng servers** — «IBSng» in «افزودن سرور», for the free IBSng A1.24: the accounting system many MikroTik, L2TP,
  PPTP and OpenVPN servers ask about their users. A customer gets a username and a password; a plan is sold on one of
  the panel's groups, while its traffic, time and number of devices are written on each user. A term counts from the
  sale, never from the first connection, and «تغییر لینک» gives a new password. Before you connect it:
  - open its API to your shop's host alone, best as an HTTPS path of the panel's web server: out of the box it listens
    only on its own server ([Servers](Servers.md#ibsng));
  - it needs an admin with GOD, whose password goes with every call and is enough to run any program on that server. The
    first sign-in, `system` / `system`, is refused until you change it;
  - one group of a server can be marked «فروش» at a time: to sell two, add the panel twice;
  - a «تعداد کاربر» above 254 is no limit there. The shop still shows the number sold, and sells such a service no
    «کاربر اضافه»;
  - use groups whose Internet charge costs nothing and says 12800 or more in *Max BW KBytes/Sec*, your line's real speed
    at the least (IBSng's own default, 8, would let customers go far past their traffic); the others are listed switched
    off, with the reason;
  - on MikroTik, switch IBSng's SNMP reading off and one-minute interim updates on, or traffic can go uncounted;
  - leave «تحویل سرویس» on «نام کاربری و رمز», and tell customers your VPN server's address in the plan's description or
    in «آموزش»: IBSng does not know it;
  - the commercial versions (C, D and E) are not supported yet.
- **X-Panel servers** — «X-Panel» in «افزودن سرور», for XPanel 3.9.7 and later, the panel that sells SSH accounts. Its
  address is the panel's with its port, without `/cp`, and its one way in an API token made in the panel. Each customer
  gets a username and password, or the `ssh://` links the panel's own page writes, with the plan's traffic, time and
  number of connections; «کاربر اضافه», «تغییر لینک» (a new password) and a term from the first connection work on it.
  **Its makers have ended the panel: it gets no more fixes, security ones included.** Things to know
  ([Servers](Servers.md#x-panel)):
  - connect to your test service yourself: the panel never says whether the account was really made on the server;
  - keep the panel's multi-user limit on: with it off, the number of connections is not held, and a term from the first
    connection may never start;
  - it has no subscription link: a new server hands over the username and password, or «کانفیگ» if you choose it; set
    «آدرس اتصال مشتری» where customers connect to another host than the panel's;
  - a service ends at midnight, up to a day after its exact end and never before it;
  - usage there is an estimate of the panel's, and a «پرداخت به ازای مصرف» plan is billed on it;
  - every account the shop makes there begins with `xp_`, so that no customer's name can be a login your server already
    has: make none of your own that begins so;
  - where Dropbear is installed, a customer connected through it stays connected after their service ends, until they
    disconnect: the panel does not end those sessions;
  - only SSH accounts are sold: the panel's sing-box users are out of its API's reach, and X-NET, its makers' new panel,
    is another product.
- **Configs that are files** — on WGDashboard and wg-easy a customer's config is a WireGuard file, always sent and saved
  as `.conf`. The bot sends it with the QR code of its text when that is at most 450 bytes: a phone cannot scan a longer
  one. The mini app has the file, its QR code and its text to copy, the panels have it to download and copy, and the
  bot's management has a button that sends it to you ([Servers](Servers.md#configs-that-are-files)). If your own website
  shows configs, it needs a small change to read these files («For website developers», below).
- **What the bot says with a config**: the texts that hand configs over now also say what to do with a file («💡 برای
  کپی، روی کانفیگ بزنید؛ اگر کانفیگ فایل است، آن را در برنامه باز کنید.»). A text you reworded stays as you wrote it.
- **The website's notice and the email of a delivery** carry neither a config file, which holds the customer's private
  key, nor an `ssh://` link, which holds their password. They name it and send the customer to the service's page; for a
  file, the words are yours to change: «فایل کانفیگ در وب‌سایت و ایمیل», among the bot's texts.
- **A new server starts with what its panel can give** — «تحویل سرویس» of a server just added is «کانفیگ» on WGDashboard
  and wg-easy and «نام کاربری و رمز» on X-Panel and IBSng, whose panels have no subscription link; on every other panel
  it is the link, as before. You may choose another as ever, and the servers you have keep theirs.
- **Servers whose panel does not limit traffic** — such a panel counts a service's traffic but never cuts it off:
  wg-easy, and a «پنل سفارشی» whose recipe does not send the limit (Upgrading, below). On such a server a plan with a
  traffic limit is neither sold nor renewed, extra traffic, free tests and «سرویس دلخواه» are not offered, and no
  service with a limit is moved to it. You are told why as you set it up. A service that already has a limit there keeps
  running, may be given days, and may be moved away
  ([Servers](Servers.md#a-server-whose-panel-holds-no-traffic-limit)).
- **«افزودن سرویس با لینک»** takes an `ssh://` link, on an X-Panel server, and finds a service by a link that has its
  name beside the token, however short the name, on Marzneshin and Eylandoo. A `.conf` file adds none.
- **«ساخت خودکار»** of a «پنل سفارشی» names the connector to use instead when the description it is given is a
  Marzneshin, Eylandoo, WGDashboard, wg-easy or X-Panel panel's, as it does for the other panels the shop has connectors
  for.

### Fixed

- **A renewal could be given twice when a panel saved it but left the service switched off** (since 0.13.0, on any kind
  of panel). The order was marked failed, and «تلاش دوباره برای تحویل» could add the renewal a second time. The same
  could happen when support gave the service days or traffic before that retry. Now what the panel saved is finished
  first, once, and the service is switched on. A service support switched off stays off.
- **An extra or a gift that a panel saved while leaving the service off** (since 0.13.0) was marked delivered, though
  the customer could not connect. Now it is sent once more and the service runs.
- **A short term that ran out while its panel had left the service off** (since 0.13.0; an hourly renewal of an ended
  service, say) was marked delivered, though the customer never had it. Now «تلاش دوباره برای تحویل» gives it.
- **A renewal waiting for the current period to end could give free traffic.** When the panel emptied the used traffic
  but did not take the new terms, every try, one each 10 minutes, emptied it again (since 0.1.0). Now it is emptied once
  for a period. One case is left: a renewal that resets the traffic, and fails after the panel emptied it but before it
  took the new terms. Press «تلاش دوباره برای تحویل» on such an order, which puts it right, rather than refund it: a
  refund leaves the customer the emptied traffic for nothing.
- **Refunding a failed renewal or extra could leave the customer with it for nothing**, when its panel had it all the
  same. The refund now asks the panel first. If the panel has it, press «تلاش دوباره برای تحویل», which gives nothing
  twice, then refund, and it is taken back. For a renewal of a service you switched off, switch the service on first,
  which delivers it, and off again after the refund. A panel that does not answer never blocks a refund
  ([Orders and payments](Orders-And-Payments.md#refunds)).
- **A renewal or an extra could be given twice after «انتقال بدون حذف از سرور قبلی»**, when the panel left behind had
  taken it already. The first «تلاش دوباره برای تحویل» of such an order now stops and asks you to compare the service's
  traffic, end and number of devices with the order. Press it again only if the order was not added yet: that delivers
  it ([Servers](Servers.md#moving-its-services)).
- **Moving several services, in the panels and in the bot, stopped at the first one the target could not take**: one on
  «پرداخت به ازای مصرف» that its panel cannot carry, or one whose plan has no inbound there. That one now stays where it
  is and says why, and the others are moved.
- **A long pattern of service names could fail a paid sale on a panel that takes short names** (30 characters on Guard,
  32 on Marzban): the number at the end of the name was cut off, so a customer's services all got one name. Now the
  number is always kept, whatever the pattern, and the rest of the name is shortened
  ([Bot settings](Bot-Settings.md#service-usernames)).

### Upgrading

- **First, if you have a «پنل سفارشی» that sells traffic and time (not packages): look at its recipe before you
  update.** Where a request that sets a user's terms does not send the traffic limit, the shop now counts the panel as
  one that does not limit traffic, and stops selling traffic on that server
  ([Custom panel](Custom-Panel.md#a-traffic-limit-on-the-panel)).
  - **Whom it may touch**: a server you sell with «بدون آزمایش کامل بفروش», and any whose recipe has the requests for a
    term that starts at the first connection, which «آزمایش کامل» never tries.
  - **What stops there**: plans with a traffic limit, free tests, extra traffic, «سرویس دلخواه», and renewals onto a
    plan with a limit — «تمدید خودکار» too, which leaves the wallet as it is and tells nobody. Your customers may first
    learn of it as their service ends: «یادآوری نزدیک شدن تاریخ پایان» is off until you switch it on. Services already
    sold keep running with the limit they have.
  - **Before you update**, in the recipe (the server's page, «تنظیمات اتصال»), see that «ساخت کاربر», «ویرایش کاربر»
    and, where the recipe has them, «ساخت کاربر با شروع از اولین اتصال» and «ویرایش کاربر با شروع از اولین اتصال» each
    send `{{traffic_bytes}}`, `{{traffic_kb}}`, `{{traffic_mb}}` or `{{traffic_gb}}`, whichever the panel takes — in
    place of a fixed number, if one stands there. All of them need it: a user made without it has no limit, and an
    update without it leaves the old one on the panel. If you changed the recipe, run «آزمایش کامل» again and save, or
    tick «بدون آزمایش کامل بفروش» again as you save: either holds only for the recipe it was given for, and without one
    the server sells nothing. The test fails when «ساخت کاربر» or «ویرایش کاربر» lacks the placeholder; the two for the
    first connection you check yourself.
  - **After updating**, the sign of such a server is a warning that begins «پنل این سرور حجم را محدود نمی‌کند», beside
    it in the form of each plan with a limit, and on its page in the bot's management. The recipe's editor names the
    requests that lack the placeholder. Put it in and save, with the test or the tick as above, and the server sells its
    plans again.
  - **If the panel really cannot limit traffic**: add a plan of unlimited traffic to the server for its services to
    renew on, or move them to another server. If the panel does limit traffic and only «ویرایش کاربر» lacks the
    placeholder, this is no way out: a service renewed onto an unlimited plan keeps its old limit on the panel, and
    stops when that traffic is used up. Put the placeholder there first.
  - **An order that failed for this meanwhile** has the reason in its note: press «تلاش دوباره برای تحویل» once the
    recipe is right, or refund it.
- **Update from «تنظیمات پنل › به‌روزرسانی»**: every other shop has nothing else to do, unless its own website shows
  configs («For website developers», below). The database does not change. The six new connectors are in «افزودن سرور»
  at once; your other servers, and what they sell and deliver, stay as they are.
- Tools of your own on the panels' API:
  - `POST /servers`, `PUT /servers/{id}` and `POST /servers/test` take six new `driver` values, each with a closed shape
    of its own, and `GET /servers/drivers` lists them:
    - `marzneshin`: `auth_mode` `password` alone, with `username`, `password` and `clear_password`; no `api_token`. Its
      inbounds' keys are the panel's service ids;
    - `eylandoo`: `auth_mode` `token` alone, with `api_token`, and an optional `panel_timezone` of `Asia/Tehran`, `UTC`,
      `Europe/Moscow` or `Asia/Shanghai`. Its inbounds' keys are `openvpn`, `l2tp`, `cisco`, `wg:<id>` and `sb:<id>`;
    - `wgdashboard`: `auth_mode` `token` alone, with `api_token`; no `subscription_url`. Its inbounds' keys are the
      names of the panel's tunnels;
    - `wg-easy`: `auth_mode` `password` alone, as `marzneshin`; no `subscription_url`;
    - `x-panel`: `auth_mode` `token` alone, with `api_token`, and an optional `customer_host`; no `subscription_url`;
    - `ibsng`: `auth_mode` `password` alone, as `marzneshin`; no `subscription_url`. Its inbounds' keys are the panel's
      group names;
  - a server left without a `delivery` as it is added gets its connector's own, which is no longer always the link:
    `GET /servers/drivers` gives it as that field's default;
  - `no_quota`, always `true`, is among a server's `capabilities`, a connector's `traits` and the plan form's servers
    (`GET /plans/options`) where the panel holds no traffic limit, and left out everywhere else. A plan with a
    `traffic_gb` above 0 is a `422` on `servers` there. A «پنل سفارشی» has it by its recipe, so a server may gain or
    lose it as its recipe is saved;
  - an entry of a service's `configs` may be a file, and the refusals of `POST /subscriptions/{id}/move` have new keys:
    both are told below, as the Store API has them too.

### For website developers

- **A config may be a file.** An entry of a service's `configs`, and of `GET /subscriptions/{id}/configs`, that starts
  with `conf://` is no link but a WireGuard `.conf` on one line: its text, then its name, which is safe to save under
  and always ends in `.conf`. Never show or copy the line itself: decode it, and offer the file, its text and its QR
  code. How to read one, with a function to copy:
  [Store API](Store-API-After-Buying.md#configs-that-are-files). Only a shop selling on WGDashboard or wg-easy has them.
- **`GET /subscriptions/{id}/qr?config=N`** draws the QR code of such a file's text. When it cannot, the text being over
  450 bytes, it answers a `503` with no field and words of its own: `تصویر QR این فایل کانفیگ ساخته نشد؛ به جای آن از
  خود فایل یا متن آن استفاده کنید.` Offer the file and its text then
  ([the QR card](Store-API-After-Buying.md#the-qr-card)).
- **`POST /subscriptions/claim`** takes an `ssh://` link as well
  ([adding a service by its link](Store-API-After-Buying.md#adding-a-service-by-its-link)). If your form checks the
  scheme itself, let this one through.
- **A typed `client_name` may come back changed**: on an X-Panel server every name begins with `xp_`, so `ali` is
  `xp_ali`. On the new servers a name may be shorter, or have fewer characters, than on others: 15 characters at most on
  WGDashboard and wg-easy, 29 on X-Panel, no `-` on Marzneshin and IBSng. Show the refusal under `client_name` as it is,
  and the delivered `subscription.name`, not the name sent
  ([every panel's rule](Bot-Settings.md#service-usernames)).
- **A server whose panel does not limit traffic** — wg-easy, or a «پنل سفارشی» by its recipe — needs nothing new of your
  site: plans with a limit are not listed on it, and extras offer no traffic there. One asked for all the same, from an
  old page say, is a `422` as you know it: a purchase on `server_id` while another server sells the plan, else on
  `plan_id`; a renewal on `plan_id`; extra traffic on `status`; «سرویس دلخواه» on `server_id`, with `این سرور برای سرویس
  دلخواه در دسترس نیست.`
- **The admin side: moving a service** (`POST /admin/subscriptions/{id}/move`) says under its keys whose trouble a `422`
  is:
  - `server_id`: the target can take no service, so stop;
  - `status`: this service alone, so go on with the others. The target being unable to take this one (its traffic limit,
    «پرداخت به ازای مصرف», its plan's inbounds) is said here; the last two were under `server_id` before;
  - `leave_previous`: the previous server answers, so it may not be left out; this was under `status` before. A delete
    still says it under `status` ([refusals](Store-API-Admins.md#refusals)).
- **The admin side: `no_quota: true`** on a server of `GET /admin/plans/options` says that a plan with a traffic limit
  is not sold on it.

## Version 0.13.2

### Added

- **A cron line for a host that takes PHP scripts alone**: «کپی خط PHP» in «تنظیمات پنل › پیشرفته», under the cron
  address and the cron line, and on the same screen in the bot; the installer's last step names it. Some hosts refuse
  the cron line in cPanel's *Cron Jobs* with *Only PHP scripts are allowed in cron jobs*. This one is the PHP that
  answers your shop, then the shop's own script, `bin/cron.php`, each by its whole path, and nothing else: paste it into
  the *Command* field with *Once Per Minute*. It needs no cron token, so it is there before one is made, and it says
  nothing while all is well, so it needs no `> /dev/null`. It is left out where the web's PHP runs as another user than
  the shop's files (Apache's `mod_php`), where a cron job's files would be closed to the web
  ([Installation](Installation.md#the-scheduler-as-a-php-command)).

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do, and the database does not change. A cron job that
  runs today stays as it is: the new line is for a host that refused the other.
- Tools of your own on the panels' API: `GET /settings/config` has a new `meta.cron_command`, that line, or null where
  it is left out.

## Version 0.13.1

### Added

- **Zagros servers** — «Zagros» in «افزودن سرور», for Zagros 1.1.6 and later: Marzban's fork that runs other cores
  beside Xray (sing-box, WireGuard, OpenVPN, SoftEther, SSH and more), one user on any of them with one traffic, one
  term and one link. Its address is its dashboard's without `/dashboard`, and its one way in an admin's username and
  password — a sudo admin's where you can; another admin sees only the users it made, must be allowed to edit users, and
  sells within whatever limit the panel set on it. Its inbounds are those of every core the panel runs, each named with
  its core, and a plan may give inbounds of several cores together. The plan's devices are held by the limit you choose
  on the server («محدودیت تعداد کاربر»): Zagros's IP limit, its device limit (HWID) — which binds only what reads the
  subscription link, not a config handed over by itself — or both; «کاربر اضافه» is sold on it; «تغییر لینک» gives a new
  link and new keys on every core that renews its own; a «پرداخت به ازای مصرف» plan may be sold on it. The connector was
  written from Zagros's own code and tested against a description of its API made from that code, not against a live
  panel: give a new server a test of your own before customers buy on it. Three things differ from Marzban
  ([Servers](Servers.md#the-connectors)):
  - a service's time counts from the sale, never from the first connection: Zagros gives a user that waits for its
    first connection nothing to connect with — no config in its link, its accounts on the other cores switched off —,
    so such a term would never start;
  - the configs the shop hands over one by one («تحویل سرویس» on «کانفیگ») are the Xray configs alone. What the other
    cores give — a sing-box link, a WireGuard or OpenVPN file, an SSH login — is in the subscription link only: a
    server that sells them should deliver the link;
  - «افزودن سرویس با لینک» takes one of the service's Xray configs there, not its subscription link: the shop could
    ask Zagros whose a link is only by opening it, as the customer's app would.
- **F-UI servers** — «F-UI» in «افزودن سرور», for F-UI 1.6.10.5 and later (install its latest release): S-UI with mieru,
  TrustTunnel, a Telegram proxy, Sudoku and two DNS tunnels. You add it as you add an S-UI — its address with the web
  base path, and an API token or an admin's username and password —, and services on it work as on S-UI. Its mieru,
  TrustTunnel and Telegram proxy (MTProto) inbounds are sold like any other, each customer with a login of their own; on
  a server that delivers configs, the Telegram proxy comes as a link that opens in Telegram. The connector was written
  from F-UI's own code, not tried on a live panel: give a new server a test of your own before customers buy on it. Four
  things to know ([Servers](Servers.md#the-connectors)):
  - Sudoku, CottenDNS and Soar inbounds are not offered for sale: one key opens them for everyone, so the panel can
    neither count a customer's traffic there nor cut them off when their service ends;
  - Hiddify and the protocols' own apps open mieru and TrustTunnel; Clash apps are not given them, and the official
    sing-box apps may refuse a whole subscription that has one: do not mix them with other inbounds in one plan where
    customers use those;
  - F-UI restarts a mieru, TrustTunnel or MTProto inbound — and, as S-UI does, a mixed, socks, http, naive or shadowtls
    one — at every sale, switch, new link, delete or end of a client on it, which cuts the others on it off, for up to a
    few seconds on TrustTunnel;
  - a mixed, socks or http inbound may be left open to anyone once its last client ends, on S-UI too: do not sell these
    on their own, and keep a client of your own, without an end, on each. Both cards say so.
- **W-UI servers** — «W-UI» in «افزودن سرور», for W-UI 3.3.0 and later: a panel that sells access to WireGuard,
  AmneziaWG, OpenVPN, L2TP, IKEv2, OpenConnect, Xray and other tunnels. Its address is the panel's with its secret path,
  and its one way in an API token: the owner's, or an admin's or a reseller's, who sells its own customers on its own
  tunnels within the limits set on it. Its inbounds are the panel's tunnels, and a plan may give several together with
  one traffic, one term and one link. A term may count from the first connection; the plan's devices are the panel's
  *Users*, so «کاربر اضافه» is sold on it; «تغییر لینک» gives a new link and new keys; a «پرداخت به ازای مصرف» plan may
  be sold on it. The connector was written from W-UI's own code and tested against a description of its API made from
  that code, not against a live panel: give a new server a test of your own before customers buy on it. Know before you
  sell ([Servers](Servers.md#the-connectors)):
  - switch the subscription service on in the panel first; it is off on a new one, and there is no link without it;
  - configs handed over by themselves are WireGuard's (as `wireguard://` links, for proxy apps) and Xray's alone. The
    other tunnels' files and logins are on the subscription link's page, so a server that sells them must deliver it —
    and so must one that sells a tunnel on a 3x-ui or Pasarguard node, whose config is ready only some seconds after
    the sale;
  - a term from the first connection is whole days there, and is given once: a renewal counts from the renewal;
  - W-UI lets two customers have one name: do not rename a customer the shop made, nor make another by its name;
  - a customer W-UI brought in from a 3x-ui or Pasarguard node has no «تغییر لینک», and is deleted in two steps:
    switched off, then deleted once its node, online, has heard of it;
  - keep the server on the same token holder: an admin or a reseller sees only its own customers, and the shop counts
    the others as deleted.
- **VPN-UI servers** — «VPN-UI» in «افزودن سرور», for Sir-MmD's VPN-UI 1.9.3 and later: a descendant of 3x-ui that runs
  WireGuard, AmneziaWG, OpenVPN, OpenConnect, L2TP, IKEv2, SSTP, SSH, MTProto and more beside Xray's protocols. A plan
  may give inbounds of several protocols together, on one traffic, one term and one subscription link. Its address is
  the panel's with its base path, and its one way in a super admin's username and password, with the TOTP secret when
  its two-factor login is on. A term may wait for the first connection; «کاربر اضافه» and «تغییر لینک» work, and a
  «پرداخت به ازای مصرف» plan may be sold on it. The connector was written from the panel's own code and tested against a
  description of its API made from that code, not against a live panel: give a new server a test of your own before
  customers buy on it. Before you sell ([Servers](Servers.md#the-connectors)):
  - switch the panel's subscription server on, which a new panel's is not, and give it a domain. Customers get the
    subscription link alone: the panel has no way for the shop to read configs one by one;
  - an ordinary admin and a reseller are refused: the panel hides other accounts from them without a word, and the shop
    would take those services for deleted;
  - set each VPN inbound's *User Limit* to your largest plan's devices: a plan's devices only lower it (a *User Limit*
    of 0 is not endless either: 16 devices, 64 on WireGuard), and they are counted on Xray's protocols and on each VPN
    inbound apart. On WireGuard, AmneziaWG, GRE and IKEv2 with a shared key or a certificate the panel does not hold a
    service to them, and «کاربر اضافه» gives nothing;
  - on this panel, making or changing a service that has a VPN protocol, switching off one that is on several Xray
    inbounds and deleting one that is switched off restart Xray, and every customer of that server reconnects. Sell a
    «پرداخت به ازای مصرف» plan, which is switched often, on one Xray inbound;
  - an inbound you switch off on the panel for one account alone may stay connected until Xray restarts;
  - do not edit an inbound on the panel while the shop sells on it: the panel does not lock its changes, and two at the
    same instant can lose one.
- **«ساخت خودکار»** of a «پنل سفارشی» names the connector to use instead when the description it is given is a Zagros,
  F-UI, W-UI or VPN-UI panel's, as it does for the other panels the shop has connectors for.

### Fixed

- **A Marzban inbound whose tag is digits alone** (`443`, say) no longer stops the server's inbounds from being read: it
  is listed, and sold, as any other.
- **A number in a panel's answer that no whole number holds** — an S-UI client's traffic counter or waiting term, the
  end of a sign-in token — no longer stops that server's sync or sign-in: it is read as the largest the shop keeps.

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do, and the database does not change. «Zagros», «F-UI»,
  «W-UI» and «VPN-UI» are in «افزودن سرور» at once; servers you have stay as they are. A Zagros already added as
  «Marzban», or an F-UI added as «S-UI», keeps that connector and what it cannot do there
  ([Servers](Servers.md#the-connectors)): a server's type cannot be changed, so add the panel again under its own
  connector for new sales.
- Tools of your own on the panels' API: `POST /servers`, `PUT /servers/{id}` and `POST /servers/test` take four new
  `driver` values, each with a closed shape of its own, and `GET /servers/drivers` lists them:
  - `zagros`: `auth_mode` `password` alone, with `username`, `password` and `clear_password`, and an optional
    `limit_devices_by` of `ip`, `hwid` or `both`; no `api_token`. Its inbounds' keys are `<core>:<tag>`
    (`xray:VLESS TCP`, `wireguard:wireguard`);
  - `f-ui`: the shape of `s-ui`, by `api_token` or by `username` and `password`;
  - `w-ui`: `auth_mode` `token` alone, with `api_token`; no `username` or `password`;
  - `vpn-ui`: `auth_mode` `password` alone, with `username`, `password` and `clear_password`, and an optional
    `totp_secret` with `clear_totp_secret`; no `api_token`.

## Version 0.13.0

What to know before you press «به‌روزرسانی»; each is told in full below. An update screen of 0.12.1 shows only the start
of these notes: the rest is on the release's page on GitHub.

- **It closes security holes**, listed first: update soon.
- **If your shop's website is on, look once at your admins and agents after updating**: «کاربران», «نقش › مدیران ربات», and each
  agent. Is the Telegram account of each the right person's? Until now someone who got into such an account on the website
  could end up with its role in the bot. This version closes that, but cannot tell whether it ever happened (Security,
  below).
- **Take two copies before you update**: the panel's backup, and your host's copy of the database (cPanel › *Backup*, or
  phpMyAdmin's *Export*) with `config.php` and `storage/installed.lock`. Only the second takes a shop back to 0.12.1
  ([Before you begin](Upgrading.md#before-you-begin)).
- **After updating, try each server with a test account and each gateway with a small real payment.** How every connector and
  every gateway judges an answer changed: one it does not understand is never taken as a verdict. Those changes were
  tested against the panels' and gateways' recorded descriptions and stand-ins, not against live services
  ([Updating to 0.13.0](Upgrading.md#updating-to-0130)).
- **Some things change for your customers at once**: a service sold by its link gains a button for the configs inside
  it (a switch on each server); a renewal bought while another waits replaces that one, the customer warned before
  paying; a service may be renewed onto another plan of its server («تغییر پلن در تمدید», a switch); and its screen
  leads to your guides while the menu has «📚 آموزش». Everything else new sells or gives nothing until you set it up.
- **A shop's own website needs a change**: until it sends what it showed, a renewal that replaces another is refused
  there, and so is a plan of «پرداخت به ازای مصرف». It should also ask for a password after some sign-ups. Send whoever
  builds it to «For website developers».
- **A broadcast's question left open in the bot** from before the update sends nothing: ask it again. And only the last
  window of «⚙️ مدیریت» acts; an older one opens its screen as it is now.
- **On a shop with very many orders the update's «نصب» takes minutes**: do it from the panel, not from the bot, and keep the
  page open. 0.12.1's own screen shows no progress; should it say that no answer came, reload it, two minutes later at
  most, sign in and press «ادامه به‌روزرسانی» once: the new panel goes on by itself from there and shows how far it is. The
  shop is closed meanwhile, but a payment a customer makes is kept, and recorded once it opens
  ([From the panel](Upgrading.md#from-the-panel)).
- **If you moved here from another bot, look at two things once**: customers with a «تخفیف اختصاصی» of 100%, and plans
  that are free or unlimited though you did not mean them to be (Upgrading, below).

### Security

- **An admin's or an agent's role stays with the Telegram account it was given to** — on a shop whose website is on,
  someone who got into such an account there with its password, or one texted code, could end up managing the shop. How it
  is signed in to now changes only after a strong sign-in (Telegram, Google, or the two-factor code beside a password or a
  texted code), and its Telegram account not at all from the website. Nor is «ورود امن مدیران» got round with a password
  alone any more, and a role given, or an agency approved, at the very moment the account's Telegram account changes is
  refused, for the admin to look again. After updating, look at your admins and agents as said above: from one whose Telegram account is not the
  right person's take the role away, and sign the account out with «خروج از همه دستگاه‌ها»
  ([accounts that hold a role](Security.md#accounts-that-hold-a-role)).
- **One first-purchase price a customer** — in rare cases a customer could get «قیمت خرید اول», a code for first
  purchases only, or «جایزه دعوت» for their referrer, more than once. The shop now keeps the order a customer's
  purchases were paid in: one is the first, and another at that price is not delivered, its money going to the wallet
  ([first-purchase price](Plans.md#first-purchase-price)).
- **A payment is settled by its gateway's own answer alone** — at a few gateways an answer that was not the gateway's, or
  was about another order, could count as paid (AqayePardakht, NextPay, CubePay's crypto payments) or close a payment that
  was paid (AbanGateway). An answer without the gateway's own fields, or a server's error, is now no answer: the shop asks
  again. A payment confirmed for another order, or by Bluepal or NextPay without saying for how much, is held for you
  ([every online gateway](Payment-Methods.md#every-online-gateway)).
- **One receipt picture for two payments is told** — the reviewer reads which other payment it was sent for, in the
  panel, the bot and the report group, and the payments list marks it «رسید تکراری»; neither is approved by the review
  window, and «✅ تایید» in the report group asks once more ([receipts](Orders-And-Payments.md#receipts)).
- **A service of another customer can no longer be added by its link** where one panel is added as two servers: the shop
  asks every server of that panel whose it is — and so do an import and the clean-up after a move
  ([services added by their link](Service-Claims.md)).
- **An account's password is its owner's** — an account opened by email could, in rare cases, keep a password its owner
  had not chosen. Such an account now opens with none, for its owner to set. And a change or a reset of a password also
  ends a sign-in still waiting at its second step
  ([Store API: signing up](Store-API-Sign-In.md#signing-up-with-an-email)).
- **Nobody keeps a customer out by guessing codes** — wrong guesses at a code nobody had asked for could keep a customer
  from resetting their password, or a newcomer from signing up: a wrong code now counts only while one is awaited. And a
  Telegram account taken off a website account is told of it in its own chat.
- **Panels' and gateways' words never carry your secrets** — the token, password or key a panel or a gateway repeated in
  its answer, whole or cut short, could be read on the server's page, in the log or in the report group, and a write the
  database refused left its values in the log, a customer's link among them. They are masked or left out everywhere, and
  what a panel had said before the update is emptied once ([Secrets](Security.md#secrets)).
- **Two agents in one browser never write in each other's shop** — a tab left open on one agent's panel, once another
  signed in there, is refused and says so ([Signing in](Panels.md#signing-in)).
- **Smaller doors closed**: a backup or an API description made to weigh a host down is refused early, and a backup is
  read only once its signature holds; the answers of the shop's outside services are read to a size; «خروج از
  مرورگرهای دیگر» also ends an agent's unopened sign-in link; an owner account let go in the panel does not come back
  from the bot; the review of an import shows a panel's address without a login or a key in it; an old copy an editor
  left of `config.php` is not served; forged gateway webhooks cannot fill the log; a config that installs a
  subscription in the customer's app is always left out; an address of the host's own inside (169.254.x.x, fe80::), where a
  cloud server's keys are served, is refused for a panel, a rate source or an import; and the buttons left in a former
  report group do nothing.
- **Dependencies patched** — Guzzle 8.8.1 and its PSR-7 3.7.0, Slim 4.16.3 and its PSR-7 1.9.0, Carbon 3.16.1, Symfony
  Mailer and Mime 7.4.27, and in the panels React Router 8.5.5 and Vite 8.4.5: the known advisories against the ones
  before are closed.

### Changed

- **Someone else's change is never overwritten unsaid** — a form or a settings card you are editing, saved meanwhile by
  another admin, in another tab or in the bot, says so before your save goes over it. A settings card lets you compare
  the two («دیدن مقدار تازه») and keep either: «نگه داشتن مقدار تازه» or «ذخیره مقدار خودم». In the bot, a form of
  several answers is refused and shown again as it stands ([The panels](Panels.md#live-and-safe-to-leave)).
- **An old window of the bot's «⚙️ مدیریت» changes nothing** — a button pressed on one opens its screen as it is now:
  «⚠️ این پنجره قدیمی بود و کاری انجام نشد؛ وضعیت فعلی را اینجا می‌بینید.» Before, it acted on whatever stood in that
  place by then ([Managing the shop from the bot](Bot-Management.md#opening-it)).
- **An order the shop's own rule refuses gives its money back at once** — one paid at the first-purchase price, or with a
  first-purchase code, after another purchase; and a renewal or an extra whose service was handed to someone else before
  it was done. It is cancelled, its money goes to the customer's wallet, and the customer is told; it used to fail and wait
  for you to settle it ([Orders](Orders-And-Payments.md#orders)).
- **Pressed again after no answer, it is still done once** — days and traffic for a service, a server or everyone,
  «ارسال پیام», a payment's reminder, a batch of gift codes, a new sale, cashback rule or wheel slice, and a customer's
  ticket or review. The form says so when no answer comes: sending it again there is safe, closing it and starting over is
  not. Where a panel gave no answer and nobody can say whether it was done, it says to look first: «درخواست قبلی نیمه‌کاره
  ماند و معلوم نیست انجام شده یا نه؛ …».
- **«نامشخص»: a prize nobody can say was given** — when a panel gives no answer to traffic or days won on the wheel or
  in the nightly draw, the prize is held, the customer told it is being checked, and the panel asked again minutes
  later: then it is given, or the spin's cost comes back — a draw's is left for you to give, and so are days on a server
  that sells packages. It was taken for not given: the cost came back, or another winner was drawn, though the first may
  have had it. A spin or a draw's prize the host cut short, whatever the prize, is settled the same way, where the
  customer's money could be gone for nothing. Five new bot texts say it
  ([A prize nobody can say was given](Gift-Codes-And-Lucky-Wheel.md#a-prize-nobody-can-say-was-given)).
- **«تغییر لینک» and a delete whose answer was lost** are looked for on the panel, and said as they are: done, not done,
  or that it may have been (a new bot text, «تغییر لینک نامشخص»). They were said to have failed, the old link already
  dead.
- **A refund says in figures what goes back** — its confirmation, in the panel and the bot: what the payment was worth,
  less the cashback its order earned, or that nothing does. A top-up's says the commission it takes back from the
  referrer, and that of an order never delivered says so in place of taking a service back. One the panel stopped says
  whether the service may have changed: then look on the panel and refund again — nothing is taken twice
  ([Refunds](Orders-And-Payments.md#refunds)).
- **A broadcast waits while Telegram takes nothing** — out of reach, or refusing the bot's token — and says why, in the
  panel and the bot, then goes on from the same customer; it used to count everyone left as «نرسید». A customer whose
  message alone keeps failing is passed by, and one a stopped run was just at is counted and named apart
  ([The runs in the panel](Broadcasts.md#the-runs-in-the-panel)).
- **«متوقف شده»: the dashboard says when the scheduler stopped** — its last run an hour and a half old — in place of
  «فعال» for ever, in the panel and the bot ([The dashboard](Panels.md#the-dashboard)).
- **An update, a restore and an import never run at once** — each waits for another at work, naming it. Of two restores
  pressed together one runs ([Upgrading](Upgrading.md#from-the-panel), [Restoring](Backups.md#restoring)).
- **A restore says what became of it** — with no answer from the host it no longer says "try again", which could wipe what
  was sold since: it says what to look at first. A row of the backup that depends on one the file does not hold is left
  out, or comes back without that reference, and the page and the bot count them for each table; a file that cannot be
  restored says which table and why, and nothing changes ([Restoring](Backups.md#restoring)).
- **The update screen shows a release's notes whole** — they stopped at 20,000 characters without a word. Notes longer
  than a screen holds, as in the bot, end with a whole paragraph and say that they go on, on the release's page
  ([Upgrading](Upgrading.md#from-the-panel)). In the panel each paragraph reads in its own direction, and «نصب» shows how far
  the database's part is.
- **A typed number is never read as another** — «۱٬۵» was read as 15 in several places of the bot and the panels, and
  «12,5» as 125 on the report group's customer card. A separator counts only before groups of three digits («۵۰٬۰۰۰»,
  «50,000», and «۵۰،۰۰۰» too now); anywhere else you are asked again. In the bot's lists of amounts and prices a price
  may follow a space, «۱۰ ۴۵۰۰۰»; one under 1,000 Toman needs its «=», «10=500», since «5 10» and «5-10» may be two
  amounts and are asked again.
- **A few saves are refused that went through** — a name that shows nothing (invisible characters alone); an end already
  past for a discount code or a sale; a bulk change of prices whose rounding alone would make a plan free. A server is not
  deleted while a service is still being moved to it, or a gift begun on it has services left to reach. An agency
  level in use says which agents are on it, and a wheel slice whose plan you hid from the agent's shop says nobody can
  win it.
- **A server's connection test passes only on the panel itself** — on 3X-UI, PasarGuard, HMPanel, Marzban, Rebecca,
  Remnawave and NX-Panel, another site's answer at a mistyped address could count as connected. And «بررسی گواهی TLS» says
  what switching it off risks.
- **Imports name what they leave out** — a plan of the other bot whose price, traffic, days or devices cannot be read
  came free or unlimited, a code without its limit, and «150» percent as a full discount for that customer. Such plans
  and codes are now left out, such a customer comes without the discount, and the report names them all — and a running
  service without a client name, a wallet that is no number and a payment method's bounds. «لغو انتقال» only cancels an
  import; deleting its report is asked apart ([The report](Importing.md#the-report)).
- **Sizes and states in one wording** — a size reads in the panels as in the bot («۱۰٫۴ گیگابایت», where it said
  «۱۰ گیگابایت»), and a state has one word everywhere («متوقف‌شده», «انجام‌شده», «لغوشده», «در انتظار بررسی»). Persian
  texts all over the product read more plainly; a bot text you reworded stays yours.
- **«آستانه مجاز تمدید» counts on the period in use** — the days to the end of the period the service is in, and the
  share of that period's traffic left. Before, renewals ahead counted too ([Bot settings](Bot-Settings.md#renewal)).
- **Two names**: a plan's own switch, «قابل خرید», is now «فعال», beside the new «فروش در»; and the renewal method
  «تمدید پلن فعلی» is «افزایش روز و حجم», now that a renewal may change the plan. Both work as before, and the settings
  search still finds the second by its old name ([Plans](Plans.md#a-plan), [Bot settings](Bot-Settings.md#renewal)).
- **NOWPayments' «نرخ هر دلار» is optional** — `0`, now its default, asks an order's Toman in dollars at the shop's
  rate of «دلار آمریکا» in «نرخ ارز» (switched on there, or the method is not offered); a method saved with a rate keeps
  it and asks as it did, and 1 to 999 is refused. So a Faoxima bot's NOWPayments now comes over in
  [«انتقال از ربات دیگر»](Importing.md), switched off like every imported method; MirzaBot's still stays behind, as it
  keeps no IPN secret ([NOWPayments](Payment-Methods.md#nowpayments)).
- **A custom panel's «تست اتصال» says what to set** — it reads a user by a made-up name, on purpose, and a panel that
  answers that name as found is now told so: what came back, and which part of the recipe to correct. The test ends
  within 45 seconds, however slow the panel ([Adding one](Custom-Panel.md#adding-one)).
- **In «آموزش‌ها»** — a device's page shows each guide at a glance, its first media and steps
  ([In the panel](Tutorials.md#in-the-panel)); a media item whose file the host could not check is shown as «وضعیت فایل
  خوانده نشد» and no longer takes the whole section down ([Media](Tutorials.md#media)); and leaving a guide's page while
  a file uploads asks first.
- **The panels keep your place on a page** — another page opens at its top, and coming back to one returns to where you
  left it.
- **Smaller ones**: «رد همه رسیدهای در انتظار» leaves alone a receipt sent after the list was read; the agents' list
  finds `#12`; «لغو انتقال» in the bot's move of services says what it does, the whole move; replacing another site's
  webhook address at Rialit replaces only the one you were asked about; the test SMS goes to Iranian mobile numbers
  alone, as the codes do.

### Added

- **«نمایش قیمت»: prices as your customers read them** — «۸۸۰ هزار تومان» or «۸۸۰ ت» for «۸۸۰٬۰۰۰ تومان», in Toman or in
  Rial, chosen apart for the bot's messages, its buttons, and the mini app with the website, each shop its own. Amounts
  are kept and paid in Toman as ever, and every place shows full Toman until you choose
  ([Prices](Bot-Settings.md#prices)).
- **«کانفیگ‌های داخل لینک»: each config of a subscription link, with its own link and QR code** — in the bot and the
  mini app, read from the panel only when the customer opens them. **It is on at once on every server that hands the
  link over and whose panel gives configs**; its switch is under «تحویل سرویس» in the server's «تنظیمات پیشرفته»
  ([The configs inside the link](Servers.md#the-configs-inside-the-link)).
- **A renewal replaces the one still waiting** — a service in a 30-day period renewed by 30 days has 60; renewed again by
  15 before those 30 began, 45 — not 75 —, and the replaced one's money stays with the shop. There is no switch for the
  old way. **The customer is warned before paying**, and only what they were shown is replaced: a renewal paid while
  another was paid first is not delivered, its money going to the wallet. «تمدید خودکار» never renews a service holding
  a renewal ahead ([Renewals](Services.md#renewals),
  [a renewal not delivered](Orders-And-Payments.md#a-renewal-not-delivered)).
- **«تغییر پلن در تمدید»: renewing onto another plan** — a customer may renew a service onto another plan of its server
  sold on the same inbounds, at that plan's price. On by default; the switch is on «تنظیمات ربات › تمدید سرویس»
  ([Renewing on another plan](Services.md#renewing-on-another-plan)).
- **«فروش در»: a plan sold in purchases, in renewals, or both** — two switches in a plan's form and on its page in the
  bot, «در خرید» and «در تمدید», on for every plan. Without the first, a plan only renews the services on it and those
  that move to it; without the second, «تمدید خودکار» stops for it and its customers renew by picking another plan
  ([Where it is sold](Plans.md#where-it-is-sold)).
- **«نرخ ارز»: exchange rates, for prices written in other currencies** — the dollar, Tether and eleven more, each
  switched on when you need it, on «فروشگاه › نرخ ارز» of the owner's panel and in the main bot: read every 5 minutes
  from the sources you put in order, or written by you. A rate that jumps by 20% waits for your «پذیرفتن», and what is
  priced in a currency without a usable rate is not sold meanwhile ([Exchange rates](Exchange-Rates.md)).
- **Prices in another currency** — a plan's «ارز قیمت» writes its prices in dollars, Tether or any currency switched on,
  and its Toman, which customers see and pay, follows the rate by itself; «قیمت ثابت ارزی» is a price asked as written by
  a payment method in that currency. The shop's extras and the builder's tiers have an «ارز قیمت» too
  ([Plans](Plans.md#a-price-in-another-currency), [Bot settings](Bot-Settings.md#extras-priced-in-another-currency),
  [Custom services](Custom-Services.md#prices-in-another-currency)).
- **A payment in another currency** — NOWPayments asks in dollars: a price written in dollars as it is, the rest at the
  rate without your markup. The customer reads the sum before paying, and the payment keeps what it was worth in Toman,
  which refunds, cashback, commissions and the takings count
  ([Orders and payments](Orders-And-Payments.md#a-payment-in-another-currency),
  [Payment methods](Payment-Methods.md#a-method-that-asks-in-another-currency)).
- **«ساخت خودکار»: a custom panel's recipe built from its API description** — from the panel's OpenAPI or Swagger file,
  uploaded or found at its address, the shop builds the recipe and says what it found, what it guessed and what you must
  confirm. Nothing is made, changed or bought on the panel
  ([Building the recipe automatically](Custom-Panel.md#building-the-recipe-automatically)).
- **«بدون آزمایش کامل بفروش»: a custom server sold without the full test run** — for a panel you would rather not have a
  test user made on. A mistake in the recipe then shows on a customer's first purchase, as the form warns
  ([Selling without the full test](Custom-Panel.md#selling-without-the-full-test)).
- **«پرداخت به ازای مصرف»: a plan paid from the wallet as it is used** — a service with no traffic limit and no end, each
  gigabyte taken from the wallet at the plan's «قیمت هر گیگابایت». When the wallet runs out the service is switched off,
  never deleted, and a top-up switches it on again by itself. Off until you switch it on in «تنظیمات ربات › پرداخت به
  ازای مصرف»; it is sold on the built-in connectors and on a «پنل سفارشی» that can switch a user off and on, not on a
  server that sells packages ([Pay as you go](Pay-As-You-Go.md)).
- **What a usage service does not have, and how it ends** — no renewal, extras, transfer, prize or part of the price
  back. Its customer deletes it at any time, and you may have one left off for so many days deleted by itself
  ([What such a service does not have](Pay-As-You-Go.md#what-such-a-service-does-not-have)).
- **A month's usage is one order** — paid already, made as a month of the Persian calendar ends; loyalty and cashback
  count it in full, and from 1 GB on it counts as a purchase
  ([The monthly order, and rewards](Pay-As-You-Go.md#the-monthly-order-and-rewards)).
- **Usage plans in agents' shops** — what their customers use comes out of the agent's traffic as it is used; when that
  runs out their usage services go off until the agent buys more ([Agents' shops](Pay-As-You-Go.md#agents-shops)).
- **«هدیه همراه خرید»: gifts that come with a plan** — more days, traffic or devices, wallet credit, a free service or a
  discount code with a purchase or a renewal of the plans you pick: all of them, one the customer picks, or one drawn
  from «جعبه شانس». In both panels and the bot, each shop its own; nothing is given until you make one
  ([Gifts with a purchase](Purchase-Gifts.md)).
- **The customer reads the gift before paying, and gets what they read** — on the plan's button, the checkout and the
  delivery, in the bot and the mini app; an offer that changes while a checkout is open orders nothing until the customer
  has seen the new one ([What the customer sees](Purchase-Gifts.md#what-the-customer-sees)).
- **What becomes of every gift** — one that cannot be given with the delivery is tried again by itself, and by you with
  «دوباره بده» on the order; a full refund takes the order's gifts back; «گزارش» says what the gifts cost and what their
  orders sold ([Refunds and deletes](Purchase-Gifts.md#refunds-and-deletes), [The report](Purchase-Gifts.md#the-report)).
- **«📚 آموزش اتصال» on a service's screen** — while the start menu has «📚 آموزش» and the shop has a device under it, a
  service's screen in the bot leads to its guides ([a service's screen](Bot-Guide.md#a-services-screen)).
- **A guide's own page** — a guide in «ربات › آموزش‌ها» opens on a page of its own, all of it in sight, in place of a
  dialog's tabs ([In the panel](Tutorials.md#in-the-panel)).
- **«کپی آموزش» and «جایگزینی فایل»** — a guide copied onto its own device or another, switched off so customers never
  see it half done ([Copying a guide](Tutorials.md#copying-a-guide)); and a file replaced in its place, its caption kept
  ([Replacing a file](Tutorials.md#replacing-a-file)).
- **«کپی از فروشگاه اصلی»: your guides in an agent's shop** — one press adds the main shop's devices and switched-on
  guides it lacks; nothing it has is changed ([Agents' shops](Tutorials.md#agents-shops)).
- **«خطاها» tells you more** — a scheduled task that starts failing, once, and once more when it runs clean again; an online
  payment closed though its gateway never said whether it was paid, whose note says so too, where it read as not paid; and
  a service whose client is on neither server after a move cut short
  ([The errors topic](Telegram-Group.md#the-errors-topic)).
- **A service made anew on its own server** — when a move of it was cut short and the new server does not answer, «انتقال بدون
  حذف از سرور قبلی» takes it to any other server, and to its own too: the way out for a shop with two servers, in the
  panels and the bot ([Moving its services](Servers.md#moving-its-services)).

### Fixed

- **A sale is never made twice, nor a service left behind on a panel, after the host cut a request short** — the order's
  next try first looks on the panel for the service it was making: there, the customer gets that very one; not there, it
  is made under the same name. On a server that sells packages the order waits for you with «ممکن است پکیج روی پنل
  خریده شده باشد؛ …», and «تلاش دوباره برای تحویل» asks the panel before it buys. What a free test or a move left on a
  panel is removed by itself (never the client of a service that was moved back there meanwhile), and a move cut short
  after its new client was made is finished on the new server, its customer sent the new link once, though the host
  stopped PHP just before the message
  ([Orders](Orders-And-Payments.md#orders), [Moving its services](Servers.md#moving-its-services)).
- **A «بله» does only what it asked about** — an old «✅ تایید» in the report group could approve a receipt another admin had
  rejected; a refund asked of an undelivered order could delete the service delivered meanwhile; the «بله» of an older
  question about a broadcast could send it to an audience changed since. In the panel, the bot's «⚙️ مدیریت» and the report
  group, a payment decided, an order delivered, a service renewed or a debit that would leave a debt nobody was shown is now
  refused, and asked again as it stands. To turn a rejection round, open the payment itself. Nor does the lucky wheel take
  a cost its screen did not show ([Acting from the group](Telegram-Group.md#acting-from-the-group)).
- **What went through never reads as a failure** — a purchase, a renewal, a free test, a transfer, a support ticket or
  an agency request whose message Telegram would not take answered «مشکلی پیش آمد؛ …», and a customer could pay or write
  twice. The customer is now told it is done, and the
  message follows once Telegram takes it, or, had they blocked the bot, after they write to it again. Nor does anything
  that breaks while telling them make a purchase that was paid for and delivered read «دوباره امتحان کنید».
- **An update never reopens the shop on a database half upgraded** — the «در حال به‌روزرسانی» answer held for two
  minutes at a time, and a long upgrade on a large shop, or one the host cut short, could outlast it: the shop then
  reopened on a database still missing columns. From the moment the new files are in place until the database is at
  their version, the bot, the website, the mini app, the agents' panels and the scheduled tasks are now held, however
  long that takes — and just the same when the files were put in place by hand, or an older backup of the whole
  installation was restored. Your own panel opens on the update screen alone, with «ادامه به‌روزرسانی»; it asks for the
  database's part a share at a time and goes on by itself ([Upgrading](Upgrading.md#from-the-panel)).
- **A payment made while the shop updates is not lost** — what the gateways and the bank's SMS send meanwhile is kept, and
  recorded once the shop opens; a customer back from a gateway sees a page that opens the result by itself; the time the
  update took is not counted in the hours a payment is asked about; and, its files half replaced, the shop never gives
  Telegram or a gateway an empty "OK".
- **An update or an installation the host cut half-way is finished** — one cut while the files are replaced goes on by
  itself two minutes later; an update whose last answer was lost ends by itself; an installation cut inside a table is made
  whole, its indexes and keys with it, and a shop that was installed so before is given by this update what it lacks. The
  installer finds an older shop in the database and leads to its upgrades; a database that
  lacks an upgrade it is said to have is found as you open the panel; and an unreadable `storage/installed.lock` closes the
  shop and says what to write, where every upgrade ran again
  ([When something went wrong](Upgrading.md#when-something-went-wrong)).
- **A backup made during a move of services or a mass gift could not be restored** — the page showed only a server's error.
  It restores now, one made with an earlier version too. And one shop's older backup no longer changes how the other shops'
  refunds are worked out.
- **What was paid for is given, and once** — a retry of a renewal, an extra or a refund looks on the panel first, and one that
  adds nothing to see there (traffic reset on a service with no end), or that met the same amount added by hand, is no
  longer called delivered without being given. Days given to a server's services, a gift for everyone and a move of services
  go on from where they stopped, where they could give twice or try again what had failed; a service moved meanwhile gets
  its gift once, on whatever server it is; a gift no longer counts a service twice, nor tells its customer twice, when the
  host had paused the run that was giving it, nor is a wheel's or a draw's prize told twice; and extra days or a renewal on
  a server that sells packages are not bought again unseen. A paid order no longer waits some eighteen minutes for its delivery when it was paid just as one second turned
  into the next. In an agent's shop, what the panel already holds is recorded though the agent's traffic ran short, which may go
  below zero by it ([Their traffic](Agency.md#their-traffic)).
- **A plan won with a gift code or as «جایزه دعوت» is never lost** — cut short, its service is made a few minutes later,
  or the code is given back and the reward left for the next referral. And what an agent's traffic paid for a prize that
  could not be given comes back once, where it could come back twice or not at all.
- **Referral money is never lost** — a commission, a start gift or the plan reward could be when several referrals paid at the
  same moment, or the delivery broke or its process died: each is now given, once.
- **Several requests at one moment** — orders or wallet payments of one customer no longer end in a server's error; a receipt,
  a refund, a delivery or a transfer decided as the customer's two accounts are merged goes to the account that stays, and
  is answered as done, where the admin could read a refusal for what had happened; a service deleted with money back at
  that moment gives the money to the account that stays, where it could go with nothing given back, and a pay-as-you-go
  service its customer deletes then is deleted, not left behind without its client; one an admin switches off or on then is
  switched in the shop as on its panel, where the admin could be told to try again with the panel already changed; and
  deleting a plan while it is being ordered says why it stays.
- **Old unpaid orders** — one made at the first-purchase price, or by support, no longer answers a later checkout of the same
  amount; and a long backlog of them is dropped over several runs, where it could hold up the scheduler and an update.
- **At the gateways** — Zarinpal: after its merchant code is changed, a payment opened under the old one is held for you, never
  closed as unpaid. CubePay: a state the shop does not know is asked again. PayPing: a failed try no longer hides the paid
  one ([Payment methods](Payment-Methods.md#a-payment-held-for-you)).
- **A service whose traffic a refund took back became unlimited** on a «پنل سفارشی» that counts in gigabytes: what was
  left rounded to 0, which such panels read as no limit ([Values](Custom-Panel.md#values)).
- **Services are never taken for gone on an answer that is not understood** — an empty or odd answer of a panel (3X-UI,
  S-UI, HMPanel, Hiddify Manager and others), or its own database's error, could read as "no such client", or as a client
  with no limit and no end, and be written onto the service; it is now a panel out of reach, asked again. Nor does an
  answer lost behind a gateway on Rebecca, or a redirect on a «پنل سفارشی», lead to a second client or a second purchase.
- **On Guard a new service is held to the traffic and end it was sold with**: one the panel made with less is taken back
  and the order waits for you, with the reason. On NX-Panel an automatic reset of traffic a client had is switched off,
  and a new link the panel took by half is told.
- **One that breaks no longer holds up the rest** — the 15-minute sync reads the servers and services waiting longest
  first, and the removal of ended services goes on past a server that never answers, which could stop it for good; and one
  service, order, payment, receipt, reminder, gift or shop that fails in a way nobody foresaw, or a server whose connector
  is not installed, no longer keeps the scheduled tasks from the others. A panel's list too large for the host's memory is
  read in parts, or the server says to raise `memory_limit`, where it ended the scheduler's run
  ([Health](Servers.md#health)).
- **Moves of services** — one cut short whose new server is then gone for good can be taken to another server; a client lost
  from both servers is told, where the service was marked deleted in silence; a service taken without its old server keeps
  the days or traffic given to it at that moment; several moved together stop when the connection goes, instead of all
  reading as failed; a move's numbers add up to its services; a move that the host had paused for minutes no longer, on
  waking, points the service back at a server it had left (it was then marked deleted though paid and working), counts it
  twice or sends its customer the new link twice; a service deleted, switched off, given days or a new link by a request
  paused that way, and moved meanwhile, is left as the move left it; and a move to a server deleted at that moment says so
  ([Moving its services](Servers.md#moving-its-services)).
- **A refund by what is left** no longer comes out too small after a renewed period that needed two tries to begin, nor
  as zero when the period had begun on the panel and the panel's answer was lost.
- **A service added by its link** whose name differs from another's in the letters' case alone is no longer called another
  customer's: the customer is asked to write to support
  ([Services added by their link](Service-Claims.md#what-the-customer-does)).
- **A server address typed wrong** (two ports, an unclosed bracket) is refused in words, not with a server error, and a
  server that already holds one says to correct it.
- **«تمدید خودکار» charges the plan's price of the moment** it renews; one whose plan was deleted during the run gets the
  usual reminder, not an error; and one whose new price the wallet does not take is cancelled at once, nothing charged.
- **In the bot**: an older button pressed while it waited for an answer no longer turns your next message into that
  answer; two messages of a customer at once open one ticket, not two, and a ticket sent at a busy moment goes through
  instead of ending in an error; `/manage #12` copied from a report finds its customer; one premium emoji whose id
  Telegram cannot read no longer switches them all off for the shop; a screen or a message full of emoji is no longer
  refused by Telegram; a service's screen no longer waits on a server known to be down; a free test that took too long to
  make is not handed over once it was removed; and the notice of a free order's refund no longer says that money came back.
- **In the bot's «⚙️ مدیریت»**: a form left half-made during an update keeps its answers in their fields; a second tap in
  the plan's questions skips none; amounts such as «10=30,500» are no longer read as two; a Jalali day typed with its
  hour is read for an agent's end; and an application for agency decided elsewhere shows as it stands.
- **In the report group**: a problem with the group (topics off, the bot out of it) goes once a report gets through; a
  report Telegram may have taken is sent three times at most, not for a day; and the nightly draw's report says the
  night it was for, not the next day's date.
- **Reports and charts keep to the shop's days** — in a time zone that moves its clock, orders after midnight could
  count on the day before, and in Cairo or Havana a day could go missing from the chart.
- **In the mini app**: opened without a connection, it says so and signs in by itself once it is back; a second quick tap
  does nothing twice; what is on screen stays when a later read fails; handing a service on by a typed id reads all that
  was typed (a handle ending in 123 was read as customer 123, someone else); links to Telegram open inside it; a lost
  answer to a transfer, a spin or a free test shows what became of it; the screen, and what was typed on it, stays when the
  sign-in cannot be renewed for a moment; and the pay button of a refused order moves the page to the reason, where it
  seemed to do nothing.
- **In the panels**: a settings card no longer goes back to its old values right after a save; what you type while a card
  saves is kept; a failed read no longer wipes a page already on screen, and says so with «تلاش دوباره»; leaving an
  import's review or closing the tab during a restore asks first; rows no longer come back ticked after another tab or
  filter cleared them; searching the payments by a name many customers have no longer takes seconds; a new group's name
  typed and not added, in a tab out of sight, is shown before the save; a wallet credit past what a wallet can hold is
  refused in words; «2359» typed as a time is 23:59; with the keyboard alone, the focus stays where you were as a notice
  goes; and on a phone, a cashback rule shows its group and a draw its prize.
- **Imports**: a database lost for a moment stops the step, not the import; a backup file cut short is refused where it
  could pass as whole; a loop of referrers is not made; and an absurd free test no longer stops it.
- **On hosts whose disk keeps no file locks** the scheduler runs, where it never did, silently; and a shop in a folder
  whose name holds square brackets works.
- **A plan with an English name no longer turns its line around in the bot** — the line stays right to left, the name in
  its own order, in the buttons and the messages alike; a category's, a location's and an «آموزش» device's name too
  ([Bot texts](Bot-Texts-And-Keyboards.md)).
- **A Persian file name's extension on the wrong side** — in a guide's «رسانه‌ها», `راهنما.mp4` was drawn as «mp4.»; it is
  now one piece at the name's end, and stays in sight when a long name is cut short.

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**, both copies taken first: the update brings the database along by itself —
  new tables and columns, new indexes for the orders and the payments, and the order each customer's past purchases were
  paid in. It changes no price, balance or service. On a very large shop the indexes take a while: keep the page open;
  cut short, «ادامه به‌روزرسانی» does only what is left. Going back to 0.12.1 afterwards takes the host's copy of the
  database: the panel's backup is no way back ([Going back](Upgrading.md#going-back)).
- **A shop in a folder whose name holds `[` or `]`** has one press more: 0.12.1's updater puts the files in place there but
  leaves the database as it was. Open the panel as soon as the update ends: it finds this, closes the shop, and «ادامه
  به‌روزرسانی» does the rest ([When something went wrong](Upgrading.md#when-something-went-wrong)).
- **Should the update screen say «بعضی محافظ‌های دیتابیس ساخته نشد»**, the shop was once installed on a host that cut the
  installation short, and rows it holds stand in the way of a key it lacked. The shop works, but until the key is there
  the database does not stop that kind of row from being written twice; the text names each table and holds no
  customer's data: write it in an Issue on the project's page on GitHub. Most shops never see it.
- **If you reworded the bot's texts** «سفارش خرید اول، پس از خرید دیگر» or «تمدید یا خرید اضافه سرویسی که منتقل شد», look at
  them: they may still tell the customer that support settles the money, which now goes to their wallet at once. An order
  that failed so before the update stays as it is until you press its «تلاش دوباره برای تحویل», which puts its money in the
  wallet. Six texts are new, for a message Telegram did not take («انجام شد، پیام در راه است» and two more), a wheel whose
  cost changed, a free order given back, and a service whose name is another's.
- **An admin or an agent changes the way they sign in to your website from a strong sign-in alone**, and never their
  Telegram account there: one who moved to another tells you, and you give the role to the new account. An account with no
  Telegram, Google or two-factor sign-in that you made an admin has no strong way in: take the role back, let them add one,
  and give it again ([the bot's admins](Customers.md#the-bots-admins)).
- **`storage/installed.lock` may hold the version alone**, `0.12.1` say, for whoever puts it back by hand
  ([Going back](Upgrading.md#going-back)).
- **After it, a server whose panel was out of reach reads «بررسی نشده»** until the shop's next contact with it, minutes
  later: what its panel had last said is emptied once ([Secrets](Security.md#secrets)).
- **Try each server with a test account, and each gateway with a small real payment**: the new way of judging their
  answers was tested against recorded descriptions and stand-ins, not against live services
  ([Updating to 0.13.0](Upgrading.md#updating-to-0130)).
- **A broadcast's «✔️ بله، ارسال شود» drawn before the update sends nothing**: press «ارسال» on its card again.
- **Prices stay in Toman** until you switch a currency on in «نرخ ارز», and a NOWPayments method keeps the dollar rate
  saved on it.
- **If you moved here from another bot, look once at what that import brought.** Earlier versions took a discount over
  100 percent there for 100, and a plan's price or traffic they could not read for none. So look for «تخفیف اختصاصی» of
  100% on the customers' pages, and in «پلن‌ها» for a plan that is free or unlimited and should not be. Most shops have
  neither; the update changes nothing there, since you may have meant it.
- **«پرداخت به ازای مصرف» and «هدیه همراه خرید» need the scheduler**: usage is read, and a gift that could not be given
  with its delivery is given, by its runs — every minute at best ([The
  scheduler](Running-In-Production.md#the-scheduler)). An unpaid order with a place in an offer of «حداکثر چند سفارش» is
  dropped after the discount codes' «مهلت (دقیقه)» ([Caps](Purchase-Gifts.md#caps)). A backup made before this version
  holds no offers: restoring it leaves yours as they are; and a mass gift, or days given to a server's services, under way
  in one comes back stopped, «لغوشده» ([Backups](Backups.md)).
- Tools of your own on the panels' API, one change to make: `DELETE /imports/{id}` only deletes an ended import's record
  (a `422` under `import` while it is under way); `POST /imports/{id}/cancel` cancels one.
- A number sent as text with a thousands mark («۱٬۰۰۰», "1,000") is refused where a plain whole number is asked.
- Edits on the panels' API, all optional: a row with a form of its own carries `updated_at` (a plan, a category, a
  discount code, a server, an agent …), and its `PUT` takes it back — another save since is a `422` on `updated_at`,
  nothing changed. A settings request takes `opened` (`OpenedSettings`: `values`, the form as it was opened, and
  `save_over`) — a setting changed since is a `422` on `opened`, what each holds now in the answer's `now`. Left out,
  neither is asked, and the last save wins as before.
- Decisions on the panels' API, held to what your screen showed, all optional: `expected_status` with a payment's approval
  or cancel (another status now is a `409` on `status`), and `refund_fingerprint`, a payment's own new field, with its
  refund (a `409` on `status` once it would do otherwise); `expected_balance` with a wallet's credit or debit (a `409` on
  it). Left out, an approval still approves a receipt another admin rejected. A service's delete is held to the
  `refund_fingerprint` it is sent with when nothing is given back too.
- Requests done once on the panels' API: an optional `Idempotency-Key` on `POST /subscriptions/{id}/extend`,
  `/users/{id}/message`, `/payments/{id}/remind`, `/servers/{id}/grants`, `/mass-grants`, `/gift-codes`, `/sales`,
  `/cashback/rules`, `/wheel/prizes` and `/purchase-gifts`, remembered for 7 days. The same request again is answered by
  what the first did; a `409` says the first is still at work, or that nobody can say whether it was done: look, then
  send a new key.
- New fields on the panels' API: a payment's `refund_amount`, `commission_back` and `same_receipt`, and the list's
  `meta.as_of` (send it as `until` of `POST /payments/dismiss`); a customer's `phone_refused`; a release's `notes_cut`; a
  broadcast's `waits` and `note`; a prize's `state` (`given`, `unsure`, `not_given`) on spins and winners, and a wheel
  slice's `plan_hidden`; the scheduler's `cron.running`; the dashboard's `average`; an import problem's `counted`;
  `name_defaults` of `GET /bot/settings`; the mini app's `logo_mark`; a plan's server's `connector_missing`; the area
  `settings` of `GET /changes`; the field kind `host`. A `delivery` may be `unsure`: Telegram took the message and never
  answered. `POST /payment-methods/{id}/webhook` takes `expected`, the address to replace. An agent's panel names its
  shop in `X-Shop`; a request without it is taken. A server carries `unsellable_code`, the reason `unsellable_reason`
  gives in words; `GET /api/app` says `updating` and the update's status `mismatch` (the files are older than the
  database, or its version cannot be read) and `missing_keys` (what the update could not add to a table); the installer's
  status says `older`, the version of a shop it found in the database; `GET /health` answers `503` with the status `updating` while the shop is held, so an uptime monitor will
  alert during an update — a gateway's webhook is answered `200` then, once kept —, and its `database` may be `not_set`:
  `config.php` names none, and none is connected to. A grant and its parts say `moved`, how many of their services were on
  another server by their turn; a service `move_cut_short`, which lets a move with `leave_previous` go to its own server;
  a restore's answer `left_out` and `unlinked`, the rows of each table that did not come back, or came back without what
  they named. A recovery key's `expires_at` ends in `+00:00`, as every other time does (it ended in `Z`).
- Renewals and plans on the panels' API: an order (`OrderRow`) carries `replaced_by`, `replaced` and `plan_was`
  (`{id, name}`); a payment (`PaymentRow`) `not_renewed`, and its `order` `replaced_by`, `replaced` and `plan_was` (the
  plan's name); a plan (`PlanRow`) `for_purchase` and `for_renewal`, which `PlanRequest` takes too — left out or `null`
  is on for a new plan and unchanged for an existing one, anything but a boolean a `422`, both `false` refused —;
  `BotSettingsData` and `BotRenewalSettingsRequest` carry `renewal_plan_change`.
- Exchange rates on the panels' API: `GET /rates`, `PATCH /rates/settings`, `POST /rates/refresh`, `POST /rates/test`
  and `POST /rates/accept` on the owner's (`/api/admin`, the main shop's), answering `RatesResponse` (the test
  `RatesTestResponse`) — a `409` while a reading is at it, or the rate offered moved —; `GET /currencies` on both
  panels' (`CurrenciesResponse`). A plan
  (`PlanRow`) carries `price_currency`, `base_prices`, `fixed_prices` and `priced_rate`, and `PlanRequest` takes
  `price_currency` and `fixed_prices`, its prices read in that currency — a plan priced in another one is refused
  without its `price_currency`; `BotSettingsData` carries `extras_currency` and, in the main shop, `custom_currency`; an
  order (`OrderRow`) `priced`; a payment (`PaymentRow`) `currency`, `currency_amount`, `currency_rate`, `worth` and
  `cashback`. NOWPayments' `usd_rate` takes `0`.
- A «پنل سفارشی» on the panels' API: `POST /servers/custom/detect`, the owner's (`CustomPanelDetectRequest`: the
  connection `POST /servers/custom/try` takes, `source` — `file` with its `document`, or `address` — and `check`),
  answers `CustomPanelDetectResponse`: one every 10 seconds an admin, its body up to 3 MiB (a host whose PHP
  `post_max_size` is lower answers a `413`). A custom server's save takes `sell_untried` (a failed check a `422` on it),
  and a server (`ServerRow`) says `sold_untried` and `recipe_passed`.
- Pay as you go on the panels' API: a plan (`PlanRow`) carries `billing` and `gb_price`, which `PlanRequest` takes too —
  `billing` left out is `term` for a new plan and unchanged for an existing one —, and `gb_price` joins the bulk change's
  `prices`; a plan's server (`PlanOptionServer`) says `switches`. A service (`SubscriptionRow`) carries `meter`
  (`SubscriptionMeter`), `null` for one sold by the term, and `GET /subscriptions/{id}/usage-charges` lists its charges
  (`UsageChargesResponse`). An order's `type`, and a line of an agent's traffic, may be `usage`; a refund quote's `reason`
  `metered`. An order made by hand of such a plan must send `expected_gb_price`. `BotSettingsData` carries the five
  `payg_*` settings (`PUT /bot/settings/payg`), and the schedule `meter_usage_minutes` and `rollup_usage_minutes`, each
  with its `_start`.
- Gifts with a purchase on the panels' API: `GET` and `POST /purchase-gifts`, `PUT`, `PATCH` and
  `DELETE /purchase-gifts/{id}`, `GET /purchase-gifts/report` and `GET /purchase-gifts/given`, and
  `POST /orders/{id}/gifts/{gift}/give`, which gives one again. An order (`OrderRow`) and a payment (`PaymentRow`) carry
  `gifts` and `gift_of`; a discount code (`DiscountCodeRow`) `gifted` and whom it is for; the schedule
  `give_gifts_minutes` and `give_gifts_start`. **An order made by hand (`ManualOrderRequest`) gets the plan's gifts unless
  `with_gifts` is `false`**; `GET /users/{id}/orders/gifts` says which, `gift_picks` picks, and its `gifts_key` sent as
  `expected_gifts` is a `409` once they changed.
- Guides on the panels' API: `POST /tutorials/guides/{id}/copy` (`TutorialGuideCopyRequest`: `platform_id`, and
  `title` — left out or blank, the first free one) answers `201` with the copy; `POST /tutorials/media/{id}/replace`
  takes a multipart `file` and answers `201` with the new item, under a new id; `POST /tutorials/copy-main`, in an
  agent's shop (a `422` on `status` in the main one), answers what it `added` and `left_out`. A `TutorialMedia` carries
  `check_failed`; `GET /tutorials` says `from_main`, and its `usage.bytes` may be `null`.
- A connector of your own says `switches` in its `Capabilities` when its panel switches a client off and on: plans of
  «پرداخت به ازای مصرف» are sold only there ([Drivers](Drivers.md)). symfony/yaml now ships with the shop.

### For website developers

**Four things an existing site does are refused until it is changed:**

1. **A renewal of a service that already has a renewal ahead**, without `expected_replaces`: always a `409` under
   `errors.expected_replaces`. It is required because the new renewal replaces the one ahead and the shop keeps that
   one's money: your page must have shown the customer that.
2. **An order of a plan of «پرداخت به ازای مصرف»**, without `expected_gb_price`: a `422` on it. Until your site shows the
   price per GB, leave the plans whose `billing` is `usage` out of its list, or it calls them free and unlimited. Only a
   shop whose owner makes such a plan has any.
3. **On the admin API**: an order made by hand of a `usage` plan (`POST /admin/users/{id}/orders`) without
   `expected_gb_price`, and an edit of a plan priced in another currency (`PUT /admin/plans/{id}`) without
   `price_currency`: a `422` on the field.
4. **Making an admin's weak session strong with `POST /me/reauthenticate`**: it still answers `200`, but makes the session
   recent alone, so the admin API's `403` with `acr_values` in its `WWW-Authenticate` comes back at once. Send the admin to
   your sign-in page with those strong ways, and use the new token. The wiki's sample client took this `403` and the one
   that asks for a recent sign-in (`max_age`) for one; it now tells them apart
   ([signing in](Store-API-Admins.md#signing-in)).

How to send the first three is below. No other field became required, and none was removed or changed its type. The answers
have new fields and new values (an order's `type` `usage`; the notices `usage_low`, `usage_off`, `usage_on`,
`usage_deleted`, `purchase_gifts`, `prize_not_added` and `wheel_won`; on the admin API a `delivery` `unsure` and a refund
quote's `reason` `metered`): a site that checks answers against a copy of the API's description must take the new one.

**What behaves differently for the same request:**

- **A renewal replaces the ones ahead** — those bought whose period has not begun, their days and traffic dropped and
  their money kept. The preview (`GET /subscriptions/{id}/renewal`) says what in `replaces` (`count`, `hours`, `days`,
  `bytes`, `plans`, `fingerprint`; `null` for nothing), its `after` worked out with them dropped: show it before the
  customer pays, and send its `fingerprint` as `expected_replaces` with `POST …/renewal`. Left out while `replaces` is
  not `null`, or another than what the renewal replaces now, it is a `409`, nothing ordered: read the preview again, show
  it, and send again under a new `Idempotency-Key` ([Store API: buying](Store-API-Buying.md#a-renewal)).
- **A renewal another overtook goes to the wallet** — a paid renewal whose service got another renewal its checkout did
  not show (two checkouts open at once) is not delivered: its order `cancelled`, its money in the wallet. Within the
  request, and for a request made again with its key, that is a `409` with no field, in words that say where the money
  is; a card's or a gateway's ends so too, so a renewal's order you wait on may turn `cancelled` after `processing`. A
  payment (`StorePayment`) says `to_wallet` — its money went to the wallet: paid after its order closed, or this — and
  `not_renewed`; the `payment_credited` notice covers this case too
  ([orders and payments](Store-API-After-Buying.md#orders-and-payments)).
- **An order the shop's own rule refuses goes to the wallet too** — one made for a first purchase once another purchase was
  paid before it (of several paid together, one is delivered), and a renewal or an extra whose service was handed to
  another customer. It used to end `failed`, with `first_purchase_used` or `service_changed_hands`, for support to give the
  money back; its order is now `cancelled`, its payment `paid` with `to_wallet`, and the payment's `note` says why. A
  checkout paid at once is answered `409` in those words. The two values stay, for an order whose panel may have done it
  already, and for those from before ([why an order failed](Store-API-Buying.md#why-an-order-failed)).
- **An admin's or an agent's own account changes its ways in from a strong sign-in alone** — a password, two-factor sign-in,
  a way in added or removed, or a merge, asked from a session signed in with a password or a texted code alone, is a `403`
  with `acr_values`: a sign-in anew, never `POST /me/reauthenticate`. Whatever the session, taking its Telegram account off
  is a `422`, and so is a merge with it from another account; without two-factor sign-in, `POST /auth/password/reset` is a
  `403`; and `POST /auth/google` that knows it by its address alone is a `409`. Merged from its own session, the other
  account's devices are signed out. Nothing of this touches a customer's account
  ([an account that holds a role](Store-API-Account.md#an-account-that-holds-a-role)).
- **A checkout sent again with its `Idempotency-Key`** — once its order is paid, with support or closed, the order is the
  answer whatever `method_id` the request names (it was a `422`); while it may still be paid, another `method_id`,
  location or name is a `422` on `idempotency_key`. One sent while the first is under way waits a few seconds, then is a
  `429` with `Retry-After`: send it again with the same key
  ([the Idempotency-Key](Store-API-Buying.md#the-idempotency-key)).
- **A sign-up may open an account with no password** — when an address's sign-ups were sent with different passwords,
  nobody knows whose is the owner's: `POST /auth/register/verify` signs the customer in with `customer.has_password`
  false, and without a name or an invite code the two did not agree on. Ask for a password then, with
  `PUT /me/password`: without one, nothing they typed signs them in the next time. And a second step begun before a
  password was changed or reset is over: start the sign-in again
  ([signing up with an email](Store-API-Sign-In.md#signing-up-with-an-email)).
- **A new link, or a delete, nobody can say was done** — a `502` as before, in words of its own («سرور جواب نداد و …»):
  show them, do not send the request again by yourself, and read the service again a few minutes later
  ([a new link](Store-API-After-Buying.md#a-new-link)).
- **`renewal_window` counts on the period in use** — a renewal ahead in neither of its numbers
  ([services](Store-API-After-Buying.md#services)).
- **Smaller ones** — an order brings the shop's gifts on an old site too, unseen; `POST …/refresh` shares its 10 a minute
  with `GET …/configs`; the QR card of a config that is gone names the field `config` in its `503`; `transfer.most`
  of `GET /wallet` may be below `balance` with no limit in sight, metered use not being charged yet; what
  could end in a `500` is now a refusal in words — a `409` with no field for a request that met another at the same moment
  (send it again a little later), or whose account was merged into another meanwhile (look first whether it was done); a
  `422` with no field for one that names something deleted that moment, and on `amount` for a top-up past what a wallet
  can hold —; and
  `POST /subscriptions/claim` has a new `422`, for a service whose name another has but for its letters' case.
- **Texts changed** — branch on the status and the field in `errors`, never on the words. About ninety were put more
  plainly; if you did match on them: the limits' refusals are in the plural («درخواست‌های زیادی فرستاده‌اید؛ …»), and
  the refusals of the wallet, the discount and gift codes, a cancelled order and the reviews switched off read otherwise
  ([messages worth recognising](Store-API.md#messages-worth-recognising)).

**What is new, and yours to use or leave out:**

- **Plans paid as they are used** — `StorePlan` says `billing`: `usage` for a plan of «پرداخت به ازای مصرف», whose
  `price` is a one-time creation fee, maybe `0`, and whose `gb_price` is the Toman the wallet pays per GB (`null` for
  `term`). Show `gb_price`, and **send it back with `POST /orders` as `expected_gb_price`**: left out, or not the price
  now, it is a `422` with nothing ordered ([the price per GB shown](Store-API-Buying.md#the-price-per-gb-shown)). Before
  the order, read `GET /wallet`: `usage_starts_off` says the service would be made switched off. While the wallet is in
  debt, or another such service of theirs is off for it, `POST /orders` is a `422` with no field
  ([a plan paid as it is used](Store-API-Shop.md#a-plan-paid-as-it-is-used)).
- **Services paid as they are used** — `StoreSubscription` says `metered` and carries `meter` (`null` otherwise): its
  `state` (`running`, `off_for_balance`, `paused`, `disabled`), what it used and spent, its price per GB and, while it is
  off for the wallet, `resume_amount`, the least top-up that switches it on. It has no quota and no end, and offers no
  renewal, extras or transfer ([a service paid as it is used](Store-API-After-Buying.md#a-service-paid-as-it-is-used)).
- **A service deleted by its customer** — `POST /subscriptions/{id}/delete`, for a service whose `deletable` is true,
  after a recent sign-in: a `204`, its last usage charged first, or a refusal in the customer's words
  ([deleting a service](Store-API-After-Buying.md#deleting-a-service)).
- **Gifts with a purchase** — `gifts` says what an order made now would bring: on `StorePlan` (each of its `locations`
  with a `gifts_key`), `StoreQuote`, `StoreRenewal` and `StoreRenewalPlan`. Show them before the customer pays, send the
  ids picked of a `choice` offer as `gift_picks`, and the `gifts_key` of what was on screen as `expected_gifts` with
  `POST /orders` and `POST …/renewal`: other gifts now are a `409` on `expected_gifts`, nothing ordered. Left out, the
  order gets what holds at that moment, the first gift of a `choice`. `StoreOrder` says what became of each in `gifts`,
  and `gift_of` on a free service's own order; `StoreSubscription`'s `early_renewal` what renewing early brings and until
  when; `GET /discount-codes` lists the customer's own codes got as gifts
  ([the gifts](Store-API-Shop.md#gifts-that-come-with-a-plan),
  [ordering with them](Store-API-Buying.md#the-gifts-shown)).
- **Renewing onto another plan** — `StoreSubscription`'s `plan_change` says a service with a plan may be renewed onto
  another plan of its server sold on the same inbounds; `GET …/renewal-plans` lists for a service with a plan too, its
  own first (`StoreRenewalPlan`'s `current`), and `plan_id` may name another of them. A service whose own plan renews it
  no more has `renewable` false and `plan_change` true: it must pick. Offer renewal while `renewable`, `picks_plan` or
  `plan_change` ([Store API: buying](Store-API-Buying.md#a-renewal)).
- **A renewal ahead is shown** — `StoreSubscription`'s `renewal_ahead` (`starts_at`, `count`, `plan_name`; `null` for
  none, and for a deleted service): say the service is renewed and from when, so the customer does not renew again by
  mistake ([services](Store-API-After-Buying.md#services)).
- **Plans sold only in renewals** — `GET /plans` and `GET /plans/{id}` leave out a plan the owner sells only in
  renewals («در خرید» off; `POST /orders` on it is a `422` on `plan_id`), which `GET …/renewal-plans` may still list;
  `GET /status` and the sales' `plan_ids` count it ([what it sells](Store-API-Shop.md#what-it-sells)).
- **Prices as the shop shows them** — `price_display` of `GET /` says how the owner has prices shown on the website
  («نمایش قیمت»): full Toman until they choose ([showing a price](Store-API-Shop.md#showing-a-price)).
- **The configs inside a service's link** — `configs_offered` and `configs_inside_link` say a running service has them,
  and `GET /subscriptions/{id}/configs` reads them, each with its own QR card
  ([a service's configs one by one](Store-API-After-Buying.md#a-services-configs-one-by-one)).
- **Prices in another currency** — every amount stays Toman. Where a price is written in another currency, a new
  `priced` says what it comes to there, by code, after the same discounts (`{}` for none): on `StorePlan`, `StoreQuote`,
  a built service's quote, `StoreRenewal`, `StoreRenewalPlan`, `StoreExtraOffer` (`offer_priced`, and each option's
  `priced`) and `StoreOrder` ([prices in another currency](Store-API-Buying.md#prices-in-another-currency)).
- **A way to pay in another currency** — `StorePaymentMethod` says `currency` (`IRT`, but NOWPayments' `USD`) and,
  for `amount`, `currency_amount` (that Toman converted); `StorePayment` and `StorePayLink` say `currency` and
  `currency_amount`, `null` for Toman: what the gateway was asked. Beside such a way show `priced[currency]` of what is
  on screen when there is one, else `currency_amount`, as the API writes it with its code («5.60 USD»), and the link's
  before sending the customer on: `expected_amount` holds the Toman alone, so a converted sum may move a cent with the
  rate without a `409` ([ways to pay](Store-API-Buying.md#ways-to-pay)).
- **Paused for a currency** — while a currency has no usable rate, what is priced in it is not sold: its plans leave
  `GET /plans`, a new `paused` on `GET …/extras` and on `GET /custom-services` says why (`null` otherwise), and ordering
  is a `422` in the customer's words — a purchase on `server_id`, a code's check before a location on `plan_id`, a
  renewal on `status` (`plan_id` for a plan named), extras and the builder on `status`, automatic renewal on
  `auto_renew`.
- **A ticket and a review take an `Idempotency-Key`** — optional on `POST /tickets` and `POST /reviews`: sent again with
  it, the request answers the ticket or the review the first wrote, told and counted once. Where a site already sent the
  header there, it was ignored; now one that is not 1 to 64 letters, digits, `-` and `_` is a `422`
  ([opening one](Store-API-Support-Tickets.md#opening-one)).
- **A spin may be `unsure`** — `POST /wheel/spin` answers `unsure`, and `words`, what came of it as the customer reads
  it: the server did not say whether it added the prize. Say it is being checked, never that it was lost; what is found
  comes as a notice, `service_granted` or the new `prize_not_added` — or `wheel_won`, for wallet credit or a free service
  given minutes after a spin that was cut short. And `expected_cost` in the request, the `cost` your page showed: another
  one now is a `409` on it, nothing spent; left out, the spin takes the cost as it is
  ([the lucky wheel](Store-API-After-Buying.md#the-lucky-wheel)).
- **`phone_refused` on `GET /me`** — the number on file is one the shop does not take now, another country's while it
  takes Iranian numbers alone: ask for another.
- **The admin API**: days and traffic, a message and a payment's reminder take an optional `Idempotency-Key` — send one:
  without it each request does the work once more —, and answer a `409` while the first is at work or when nobody can say
  whether it was done. Its edits take the row's `updated_at`, and its rows carry the new fields named under Upgrading
  ([a change sent again](Store-API-Admins.md#a-change-sent-again),
  [a form over someone else's change](Store-API-Admins.md#a-form-over-someone-elses-change)).
- **The admin API's decisions** — send what your page showed: `expected_status` with a payment's approval or cancel and
  `refund_fingerprint` with its refund (a `409` on `status` once it is no longer so, nothing done), and `expected_balance`
  with a wallet's credit or debit (a `409` on it). Left out, an approval approves a receipt another admin just rejected,
  and a refund takes back a service delivered a moment ago
  ([a decision on what your page showed](Store-API-Admins.md#a-decision-on-what-your-page-showed)).
- **The admin API's plans, orders and payments**: a plan (`PlanRow`) says its `price_currency`, `base_prices` (its prices
  as written there; its Toman ones follow the rate), `fixed_prices` and `priced_rate` — `price_currency` is asked back in
  an edit so an older client never saves Toman read as dollars —, `billing` and `gb_price`; an order (`OrderRow`)
  `priced`; a payment (`PaymentRow`) `currency`, `currency_amount`, `currency_rate`, `worth` (what it was worth in Toman,
  what money back counts) and `cashback`; a service `meter`, and `GET /admin/subscriptions/{id}/usage-charges` lists its
  charges ([Store API: the shop's admins](Store-API-Admins.md#what-it-is)).

## Version 0.12.1

### Added

- **«پنل سفارشی» for panels that sell packages** — a reseller's panel that sells fixed packages, each with its own
  traffic, days and devices, charges the shop's credit there for every one; the shop never sets a user's traffic or
  end on it. «پنل پکیج می‌فروشد», at the top of the recipe's «درخواست‌ها», makes a recipe a package panel's
  ([package panels](Custom-Panel.md#package-panels)): it reads the catalogue with «خواندن پکیج‌ها» — each package's key,
  name, traffic (words such as `Unlimited` for no limit), days, devices and price, the price shown to you alone —, makes
  a user on a package, buys it again with «تمدید با پکیج», adds days with «افزودن روز» where the panel has it, and
  switches a user off and on; «ویرایش مشخصات» changes only a user's details, where there is one. The packages are the
  server's inbounds, listed as «پکیج‌ها» on its page with their terms, several on sale at once ([a server that sells
  packages](Servers.md#a-server-that-sells-packages)). A plan picks one package on each such server, under «سرورها» in
  its form — the first picked fills the plan's traffic, duration and devices —, and a plan whose traffic, duration (the
  package's days × 24 hours: an hourly plan never pairs) or devices differ from its package's is refused as it is saved
  («پکیج «…» روی سرور «…» با حجم، زمان یا تعداد کاربر این پلن یکی نیست.»), traffic compared to the hundredth of a GB (a
  500 MB package pairs with 0.49 GB). A package the panel no longer lists, or one not ticked for sale, stops the plan
  selling there, saying which ([Plans](Plans.md#on-a-server-that-sells-packages)). The bot's «⚙️ مدیریت» lists a
  server's packages and pairs a plan with one the same way.
- **Selling, renewing and adding days on a package server** — a sale makes the user on its plan's package; a renewal, by
  that plan or another of the server's, buys the plan's package again, which the panel adds at once or queues behind the
  one in use, and the service then shows what the panel answers. There is no renewal method to pick there, and the
  checkout shows what the package gives. A service whose plan no longer pairs with a package on its server — the package
  gone from the panel, or its terms changed; unticking it for sale does not count — is offered no renewal, by its
  customer or automatically. Days — bought as «زمان اضافه», given in a grant or a prize, added by support — go through
  «افزودن روز», and are not offered on a panel without it. A package server sells no extra traffic or devices and gives
  no traffic in a grant or a prize, makes no free test, takes no manual order of support's own numbers, is left out of
  «سرویس دلخواه», and takes no service moved onto it or from it, by hand or in a server's move, nor one an import brings
  — each refused with its reason («این سرور پکیجی است؛ …»)
  ([Services](Services.md#a-service-on-a-server-that-sells-packages)).
- **A purchase on a package panel is made once** — a sale whose answer was lost is looked up by its name before anything
  else, never made twice; a renewal or days added whose answer was lost are never sent again: the order goes to support,
  its diagnosis saying the package may have been bought and to check the panel before trying again («ممکن است پکیج روی
  پنل خریده شده باشد؛ …»). The refund of a renewal or an extra on a package server takes nothing back — what the panel
  sold stays sold —, so it is refused and its button not offered: delete the service, then refund, or put the money in
  the wallet by hand ([Refunds](Orders-And-Payments.md#refunds)). A purchase's refund still deletes its service.
- **«اعتبار پنل»: the shop's credit on its panel** — an optional read-only request of any custom recipe, read with the
  15-minute sync and shown on the server's page with the time it was read. A panel that says the shop's account is
  blocked for an unpaid invoice stops the server selling («حساب فروشگاه در پنل مسدود است (صورتحساب پرداخت‌نشده).») until
  a later read says otherwise. A create or a renewal the panel refuses for credit — as the recipe's «اعتبار کافی نیست»
  reads its answer — fails with nothing bought, saying so: «اعتبار حساب فروشگاه در پنل برای این کار کافی نیست.», then
  the panel's own words; days added are never read so, a panel refusing them for reasons of its own.
- **A package panel's «آزمایش کامل» buys a real package** — pick it under «پکیج آزمایش» from those «گرفتن پکیج‌ها از
  پنل» reads (nothing is bought by that), agree to the cost, and the run reads the catalogue, makes the test user on
  that package and reads it (the package's traffic, an end the package's days away), changes its details and adds a day
  where the recipe has those, renews it once, switches it off and on, gives it a new link and lists it where the recipe
  can, and deletes it: one package and one renewal, both paid from the shop's credit on the panel ([the full test
  run](Custom-Panel.md#the-full-test-run)). Pick a limited package when the recipe adds days: some panels add none to
  an unlimited one. A run without the package or the cost agreed is refused («آزمایش کامل یک پکیج واقعی می‌خرد و یک بار
  تمدیدش می‌کند؛ …»).
- **«تحویل سرویس»: a username and password** — «نام کاربری و رمز», or «لینک اشتراک و نام کاربری و رمز», for an account
  panel (SSH, OpenVPN, a Cisco-style VPN, an app's login), whose customer signs in rather than adds a link ([what
  customers get](Servers.md#what-customers-get)). They are offered only where the server's panel gives them — today a
  custom server whose recipe reads them, under «خواندن جواب» › «نام کاربری و رمز», each a path in the user's answer (the
  username left blank is the shop's own name for the user), or has the shop make the password: «رمز کاربرها» makes
  `{{secret}}`, 4 to 64 random digits or English letters, a new one for each create and each new link, the one sent kept
  as the password unless the panel's answer has its own; a server saved to deliver them on a panel that gives none is
  refused («این اتصال نام کاربری و رمز مشتری را نمی‌دهد؛ …») ([usernames and
  passwords](Custom-Panel.md#usernames-and-passwords)). They are kept encrypted, as last read — a read without a
  password keeps the one kept —, and shown to the customer in the bot (with the delivery, a free test, a move and a new
  link, in a message of their own — after the link's card where there is one —, and on the service's screen, each a tap
  to copy), on the mini app's and the website's service page, and to support in the panels' subscription dialog and the
  bot's service card — never in the report group, and never in the website's copy of a message or its email, which say
  to see the service's page. Ten new bot texts carry them, each yours to reword, with `%credentials%` (its lines with
  `%username%` and `%password%`) ([a service delivered](Bot-Guide.md#a-service-delivered)). «تغییر لینک» gives a new
  password where the recipe's rotate sends `{{secret}}`; the mini app calls it «تغییر رمز» on a server delivering the
  username and password alone.
- **More panels a recipe can describe** — a sign-in by «نام کاربری و رمز (Basic)», sent with every request — masked in a
  run's steps —, an answer of 401 alone being the username and password refused; a request's body as «فرم چندبخشی»
  (`multipart/form-data`); a list or a catalogue asked page by page, with `{{page}}`, `{{offset}}` and `{{page_size}}`
  and its «کاربرهای هر صفحه» or «پکیج‌های هر صفحه» (1 to 500), until a short page, the total, or 100 pages
  ([paging](Custom-Panel.md#paging)); «شناسه دوم», `{{second_id}}`, a second id read from the user (a package panel's
  current plan, say) for the requests that need it; «تمام شده», values saying a user has ended now; and «تعداد کل در
  جواب», for a read answered as a list, so a list the panel cut short is known as cut. A run's steps mask every
  `{{secret}}` the shop sent, as tokens and passwords are. Every new part is optional, and left out of a recipe that
  does not use it.
- **Package and account panels have not yet been tried on a live account** — the connector's new paths are built from
  the published API of a reseller's panel that sells fixed packages — its recipe is [Custom panel's worked example of a
  package panel](Custom-Panel.md#a-worked-example-a-package-panel) — and checked against a fake of that panel in the
  tests and in a browser on a local copy, not on a live account. Three things only a real account will tell: whether its
  `subscription_link` works in ordinary VPN apps — if not, a server delivering the link hands customers one they cannot
  use: try it in the app your customers use before choosing its «تحویل سرویس»; what a user reads as after a renewal the
  panel queued — the service shows what the panel answers, which may differ from what the checkout showed; and what a
  delete gives back to the shop's credit on the panel, for a package in use or one queued. Run «آزمایش کامل», then a
  sale, a renewal and a delete of your own, and watch the panel's credit, before customers buy on it
  ([Limits](Custom-Panel.md#limits)).

### Changed

- **«تغییر لینک»'s texts speak of «لینک، کانفیگ‌ها یا رمز»** — its hint under a service, its confirmation and the
  notices after it, by default: a server may now hand over a password. A text you reworded stays yours.

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do. The update gives a server's inbounds four columns for
  a package's terms, empty on every panel but a package one, and services one for the username and password, kept
  encrypted; no row changes. Every custom server keeps its «آزمایش کامل» pass and goes on selling: its recipe is read,
  kept and fingerprinted as 0.12.0 did, so it needs no new run until you change it.
- Tools of your own on the panels' API: a server's `delivery`, and a `SubscriptionRow`'s, may be `credentials` or
  `subscription_credentials`; a `ServerRow` says its `panel_balance` (`available`, `blocked`, `read_at`, or `null`), and
  its `capabilities` — like a connector's `traits` — may carry `packages`, `add_days` and `credentials`, each sent only
  as `true`; an inbound (`ServerInboundRow`, `ProbeInbound`, `PlanInboundRef`) carries its `package` (`InboundPackage`:
  `title`, `total_bytes`, `days`, `ip_limit`, `price`), `null` on every panel but a package one; a plan's server
  (`PlanServerEntry`, `PlanOptionServer`) says `sells_packages`, and an entry on such a server takes exactly one package
  in `inbound_ids`, never `all_inbounds`; a `SubscriptionRow` carries `credentials` (`ServiceCredentials`: `username`,
  `password`, or `null`) — those kept, a gone service's too; and a payment's `actions.refund` is false for a renewal or
  an extra on a package server, whose refund is a 422 saying why.
- Tools of your own on the panels' API: a `CustomPanelRecipe` may have `secret`, `packages` and `balance`, the sign-in
  `basic`, the body `multipart`, the requests `packages`, `renew`, `add_days` and `balance`, `user.second_id`,
  `user.ended`, `user.credentials` and `user.total`, `list.page_size` and `errors.no_credit`; its `requests.update` is
  required only of a terms panel's recipe. `POST /servers/custom/trial` takes the package and the cost agreed
  (`CustomPanelTrialRequest`: `package`, `confirm_cost`), a run of a package panel's recipe without them a 422 under the
  one missing; its steps (`CustomPanelStep`) gain `packages`, `add_days`, `get_extended`, `renew` and `get_renewed`, and
  a step's `read` may carry `second_id`, `ended` and `credentials` (the password masked). `POST /servers/custom/try`
  tries `packages` and `balance` too, and a paged request at its first page.

### For website developers

- **A service may come with a username and password** — `StoreSubscription`'s `credentials` holds its `username` and
  `password` while its server hands them over, `null` otherwise, once the panel no longer has the service, and while
  none were read (`POST /subscriptions/{id}/refresh` reads its panel again); show each with a copy button. `delivery` is
  no longer one of three: it may be `credentials` — `link` and `configs` are then `null` — or
  `subscription_credentials`, the link beside them. A new link's answer carries the new password where the new link
  changed it. A delivered service's notice and email never carry them, saying to see the service's page ([Store API:
  after buying](Store-API-After-Buying.md#services)).
- **A service on a server that sells packages** — its renewal preview's `methods` holds one, nothing to pick, and its
  `after` is what the package gives: an ended service the package's traffic from nothing and its days from now, a
  running one the package in use kept and an end the package's days later (the panel decides whether the new package
  starts at once or after); a service whose plan no longer pairs with a package there is not `renewable`, and one that
  picks its plan is offered only plans that pair; `GET …/extras` offers no traffic or devices on it, and time only where
  its panel adds days ([Store API: buying](Store-API-Buying.md#a-renewal)).

## Version 0.12.0

### Security

- **A Zarinpal payment opened in the sandbox** is closed without asking once «حالت آزمایشی (sandbox)» is off, its note
  «در حالت آزمایشی باز شده بود»: an old sandbox link "paid" could deliver its order for nothing. A live payment is still
  asked about live while you try the sandbox ([Payment methods](Payment-Methods.md#zarinpal)).

### Added

- **«تحویل سرویس»: services sold as configs** — each server now says what its customers get for a service, under
  «تنظیمات پیشرفته» of its settings, in the panel and in the bot's server card: «لینک اشتراک» — every server's, as
  before —, «کانفیگ», the client's config links each on its own (`vless://`, `vmess://`, `trojan://`, `ss://`,
  `hysteria2://` …, one per inbound or host, as its panel gives them: the shop builds none), or «لینک اشتراک و کانفیگ»
  ([what customers get](Servers.md#what-customers-get)). The configs are read from the panel as a service is handed over
  — a purchase, a free test, a manual order, a gift code, a move, a new link — and again whenever the customer or
  support opens it, never by the 15-minute sync. On a server delivering configs alone, a panel that gives a new client
  none, or fails to, fails the sale as a missing link does, and the order's diagnosis says so, then the panel's own
  reason; on one delivering «لینک اشتراک و کانفیگ» the sale — and a move onto it — goes through with the link, which
  carries every config, and the configs are read when the customer first opens the service (a sale's delivered order
  says why, for you alone: under «تحویل شد، ولی» in its dialog, and on its line in the main shop's «خریدها»). A server
  delivering configs alone needs no subscription links: a 3X-UI panel with its subscription service off sells so, and a
  client without a link is added by its config, or brought by an import, onto it. A server that serves no links says it
  may deliver configs instead where its connector gives them; one delivering configs on a connector that gives none
  cannot sell («این اتصال کانفیگ نمی‌دهد؛ …»). A server switched back to «لینک اشتراک» has no link to hand over for a
  service sold there without one until the 15-minute sync reads it, or support's «به‌روزرسانی از پنل» does at once.
- **Configs in the bot, the mini app and the website** — in the bot, a configs server's delivery, free test, new link
  and move come as messages of configs in place of the QR card — each config a tap to copy, its name over it, a long
  list going on in the next messages without cutting one —, and with «لینک اشتراک و کانفیگ» after the card; under them,
  while «ساخت کد QR» is on, «🔳 کد QR کانفیگ‌ها» sends their QR cards in one album, ten at most. A service's screen has
  «📄 کانفیگ‌ها» beside, or in place of, «🔗 لینک اشتراک» ([a service delivered](Bot-Guide.md#a-service-delivered)). Ten
  new bot texts carry them, each yours to reword, with `%configs%` — one tells a customer who taps «🔳 کد QR کانفیگ‌ها»
  under an old message, on a server switched to «لینک اشتراک» since, that the configs are not handed over apart —;
  `%subscription%` is empty on a server delivering configs alone, and configs the panel did not give at that moment
  leave the text whole, the text «کانفیگ‌ها در دسترس نیست» in their place («کانفیگ‌های این سرویس الان در دسترس نیست؛
  …»). The mini app's and the website's service page list the configs, each with a copy button and its QR card, and «کپی
  همه»; «اتصال سریع» stays the link's. The panels' subscription dialog and the bot's «📡 اشتراک‌ها» show them to support,
  and the report group's customer card how many were read. «اشتراک‌ها», in the panels and the bot, finds a service by a
  config of its, pasted alone or in a sentence (a vless, trojan, hysteria2 or tuic one, by the id or password in it, an
  id in whatever case; 1024 characters of it read, in the bot as well), and a config's name shows on one line. «تست
  اتصال», in the panel and the bot's server form, reads the «تحویل سرویس» being set and whether the server it tested
  gives configs: it suggests «کانفیگ» on a panel serving no links only where it does, and says a server delivering
  configs that gives none cannot be sold. In the bot, a custom server's card names its recipe's sign-in.
- **Each connector's configs** ([the connectors](Servers.md#the-connectors)) — 3X-UI's are what the client's
  subscription serves, read through its API with the subscription service off too; S-UI's the links it keeps on the
  client; Marzban's and Rebecca's the user's own links; PasarGuard's and Remnawave's only those carrying the user's own
  credentials, for a running user (PasarGuard may give none for some 15 seconds after «تغییر لینک»), and Guard's those
  carrying the user's key, whatever their protocol; HMPanel's the nodes of the 3X-UI panel beneath it, slowly;
  NX-Panel's its share links; Hiddify's its user API's, once the shop knows where its links start — a failure there is
  said of that read alone, without marking the server down, but for a timeout, which marks it down as any timeout does,
  saying to check «آدرس اشتراک». A link that only installs a subscription in an app (`clash://install-config?url=…`,
  `hiddify://import/https://…`) is no config, and is left out. On 3X-UI and S-UI, a config of an inbound with no
  address of its own carries the host the shop reaches the panel by: give the inbound an address customers reach.
  **Remnawave wants the token's `subscriptions:read`** (Remnawave 2.8 and later) to give configs — without it reading
  configs alone fails, saying the scope to add, and the server is not marked down —, and NX-Panel and Guard a release
  with the route. «تست اتصال» does not ask the panel for configs: try a free test after switching a server.
- **Guard servers** — «Guard» in «افزودن سرور», ErfJab's panel: the new Guard, its Go rewrite — the older GuardCore
  speaks another API and is not supported. Its address is the one its dashboard opens at, and its way in the admin's API
  key, on the admin's profile in the panel, or the admin's username and password; the panel owner's account and a
  seller's both work, a seller's seeing only the services assigned to it. Its services are what a plan sells, several
  together; a term from the first connection is its on hold; it has no device limit, so no «کاربر اضافه» is sold on it;
  «تغییر لینک» revokes the access key, so a new link — not offered on a server delivering configs, whose configs carry
  the user's server key, which a revoke leaves as it was. A username and password are not signed in with on every
  request: the key or token the sign-in gives is kept encrypted, a day for a key, and renewed once if refused. Its names
  are lower case: one a buyer types — in the bot, a manual order or the website — is made so (`Amir` is `amir`), and one
  the panel refuses as taken gives way to the next. Two users by one name fail that action without marking the server
  down, and a link that matches two users claims nothing ([Service claims](Service-Claims.md)). Turn off Guard's own
  «حذف خودکار منقضی‌ها» and «حذف خودکار محدودشده‌ها» for the admin the shop uses, or give them more days than the shop
  keeps an ended service, and keep the server on that admin: another admin's key makes the next sync count the services
  made under the first as deleted. The connector is built on Guard's published API description and its dashboard's own
  code, and has not yet been tried on a live Guard panel ([Servers](Servers.md#the-connectors)). Faoxima's `guard`
  panels are the older GuardCore, so an import still leaves their services behind ([Importing from another
  bot](Importing.md#the-panels)).
- **«پنل سفارشی»: a panel none of the connectors speaks** — asked for on GitHub. «افزودن سرور» › «پنل سفارشی» connects
  the shop to any VPN panel with an HTTP API, which you describe on the server's form, in «دستورهای پنل»: how the shop
  signs in (none, an API token, or an admin's username and password traded for a token or a session cookie), the names
  the panel takes, the request for each thing the shop does — make, read, change and delete a user, and as far as the
  panel goes switch it on and off, count its traffic afresh, list the users, renew a link, read the configs, make a term
  that starts at the first connection —, where a user's values are in its answers, and how it says a user is missing or
  a name taken. The editor's seven tabs count their problems as you type; a sample answer — pasted, or fetched from the
  panel by a read-only request — is drawn as a tree whose nodes write their paths, with what the shop would read from
  it; and the recipe goes to a JSON file and back, never with a secret. **A custom server sells only once «آزمایش کامل»
  passed** for the recipe, address and «تحویل سرویس» it is saved with — a throwaway user made, read, changed, switched
  off and on, reset, given a new link, listed and deleted on the real panel, each step's request and answer shown with
  its secrets masked —; a change to any of the three needs a new run, which answers within a minute and a half, under
  the cut a proxy in front of the shop may make. It is sold whole, offers «تغییر لینک», a device limit, configs and the
  link as far as its recipe goes, and shows no status; a link does not add a service on it. Requests go to the panel's
  address alone, those that only read are a GET or a POST, and a recipe holds no code; a web page where the panel's
  answer should be (a web server's or a proxy's error page) is never taken as its word, so never as a user gone: it
  reads as the panel out of reach — save a 2xx one answering a write or «تست اتصال» that has no success test, which
  passes, as a panel of pages may answer a write. The recipe is written in the web panel only: the bot adds no custom
  server, and edits its other settings ([Custom panel](Custom-Panel.md)). The connector is checked by its tests and a
  local fake panel, and has not yet been tried on a real third-party panel: try a sale, a renewal and «تغییر لینک» on
  yours before customers buy on it.
- **Zibal** («افزودن روش پرداخت» › «زیبال», in both panels) — online payment with any Iranian bank card on Zibal's page
  ([Payment methods](Payment-Methods.md#zibal)). Its setting is the gateway's merchant code from Zibal's panel (kept
  encrypted), or «حالت آزمایشی» for Zibal's public test account, where no money moves but a payment still delivers its
  order. As for AqayePardakht, «💳 پرداخت» opens a short page on the shop's own address with «ورود به درگاه پرداخت»,
  since Zibal opens its page only for a visitor from the gateway's website (the shop's); the customer comes back to a
  page of what came of it. A payment opened under a merchant code changed since is not asked — its customer reads that
  support checks it —, and once its late hours pass it is held for you as never confirmed, whether still waiting or
  cancelled as its order was paid on a new page (a cancelled one within a day of that), and reported — never one Zibal
  had already said was not paid under the old code; its page is not offered again — a new one opens.
- **NextPay** («افزودن روش پرداخت» › «نکست‌پی») — online payment with any Shetab card through Shaparak ([Payment
  methods](Payment-Methods.md#nextpay)). Its one setting is the key («کلید مجوزدهی», kept encrypted) of a «وب سرویس
  مستقیم» gateway in NextPay's panel; it has no test service. NextPay gives the money back when the shop has not
  verified a payment within 10 minutes: the shop verifies at the customer's return, and otherwise «بررسی پرداخت‌های
  آنلاین» asks at its «فاصله پرسیدن، صفحه پرداخت باز» until 12 minutes past the page's end — keep that at a few minutes,
  3 by default ([gateways that hand the money back](Payment-Methods.md#every-online-gateway)). A fee NextPay has the
  payer pay is untried live: if NextPay adds it to the transaction's amount, such payments are held as money going back.
- **BitPay.ir** («افزودن روش پرداخت» › «بیت‌پی») — online payment with any Iranian bank card through the Iranian
  bitpay.ir, not bitpay.com ([Payment methods](Payment-Methods.md#bitpayir)). Its one setting is the gateway's
  52-character API key (kept encrypted); BitPay's published test key moves no money, but a payment there still delivers
  its order, and a payment is asked only with the key it was opened with — one opened under a key changed since is held
  for you, as Zibal's are. **BitPay can be asked about a payment only with the transaction id the customer's return
  brings**: for a customer who pays and closes its page without coming back, the bot, the mini app and the website say
  the gateway was not asked — never that nothing was paid — and send them to support, and so does the shop's page a
  return without the transaction id reaches; the payment closes with a note saying so, and two new bot texts to reword
  say it («درگاه پرسیده نشد», «مهلت پرداخت آنلاین تمام شد و درگاه پرسیده نشد»). **«ثبت شماره تراکنش»**, beside «استعلام
  از درگاه» on the payments screen and «🔢 ثبت شماره تراکنش» in the bot's «⚙️ مدیریت», takes the transaction id BitPay's
  panel shows for the payment — its «شماره فاکتور» is the payment's own number —, and the shop asks BitPay with it:
  paid, the order is delivered, or the money goes to the wallet once the order closed, and the payment names who of
  support gave the id ([Orders and payments](Orders-And-Payments.md#payments)). The newest five ids are kept on a
  payment; a gateway out of reach says whether the id was kept. An id a return named, or support gave, that nothing will
  ask about again — pushed out while the shop's asks were held back, not kept, or BitPay out of reach as it was asked
  once more — is named in the report group's «خطاها» («⚠️ شماره تراکنش پرداخت آنلاین از درگاه پرسیده نشد», with where it
  came from), three times a payment a day at most, for support to give by hand.
- **Vandar** («افزودن روش پرداخت» › «وندار») — online payment with any Iranian bank card through Shaparak, on Vandar's
  API v4 ([Payment methods](Payment-Methods.md#vandar)). Its one setting is the gateway's API key from Vandar's
  dashboard (kept encrypted); a test key from Vandar's support works as any other. As for Zibal, «💳 پرداخت» opens a
  short page on the shop's own address first; the bank's page opens once, so a customer led on to it who pays again gets
  a new page — the earlier payment is closed with a note saying so, still asked of Vandar a while: paid on it after all,
  it is settled once Vandar confirms it, its money given back if not; its old «💳 پرداخت» shows a page saying the same.
  Vandar gives a paid payment's money back when it is not verified within 20 minutes: the shop asks at the open page's
  pace until 42 minutes after the payment was opened, and one paid another amount is held unverified, its note saying
  Vandar gives the money back.
- **PayPing** («افزودن روش پرداخت» › «پی‌پینگ») — online payment with any Iranian bank card on PayPing's page, on its
  API v3 ([Payment methods](Payment-Methods.md#payping)). Its settings are a token made in PayPing's panel («اتصالات ›
  توسعه‌دهندگان › ایجاد توکن»: kept encrypted, with access to make, verify and read payments — without read, a customer
  who comes back is still confirmed) and «اتصال به سرور خارج» for a shop hosted outside Iran (`api.payping.io`). When
  PayPing has the payer pay its fee, the bot and the website show the sum with the fee apart. PayPing gives the money
  back when a payment is not verified within 10 minutes: the shop verifies with the reference the customer's return
  brings, and otherwise asks at the open page's pace until 12 minutes past the page's end.
- **The five new gateways have not yet been tried on a live merchant account**: each is built from its gateway's
  published documentation and official samples. Pay a small order with one before switching it on for customers. Each
  believes only the gateway's own answer, never what the customer's return address carries, and a payment confirmed for
  another amount or order is held for you. A held payment's note says whether the gateway confirmed it, or never
  verified it and gives the money back — then support must not approve it by hand, and its customer reads that the money
  is on its way back — in the bot (a new text to reword, «پرداخت آنلاین برگشتی»), on the website, in the mini app and on
  the page their return reaches —, while a customer whose order had closed meanwhile is told nothing ([a payment held
  for you](Payment-Methods.md#a-payment-held-for-you)). A payment opened in a gateway's test mode is closed at once,
  unasked, once its method is live, with the note «در حالت آزمایشی باز شده بود», and a checkout never offers again a
  page opened in the other mode, or under a credential changed since — the mini app then offers «پرداخت دوباره» beside
  «بررسی پرداخت». A payment opened under a merchant code or key changed since (Zibal, BitPay.ir) is never asked: its
  customer reads, in the bot (a new text to reword, «پرداخت با کد قبلی درگاه»), on the website and on the page their
  return reaches, that the shop does not get its result by itself, and not to pay again. The report of its hold says it
  was opened under the old code or key and may have been paid with it, to look it up in the gateway's panel under that
  one, and its customer is told nothing unprompted; support's «استعلام از درگاه» (on BitPay.ir, once a transaction id is
  kept on it) and «ثبت شماره تراکنش» say it is not asked until that code or key is back («این پرداخت با کد مرچنت یا کلید
  قبلی درگاه باز شده است …»). One the gateway had already said was not paid, under the code or key it was opened with,
  is never held for a change made after.

### Changed

- **«ساعت گزارش روزانه» takes any minute** — in «تنظیمات ربات › گروه گزارش‌ها» it is picked on a clock, the hour and the
  minute side by side, in place of a list of whole hours; in the bot's «⚙️ مدیریت» it is typed as a time («۹:۳۰», or
  «۲۱» on the dot). The report goes at the first run of «گزارش روزانه» from that time, every 10 minutes by default
  ([Report group](Telegram-Group.md#the-daily-report)), or later that day after a stop; a time late in the day (23:55)
  is still sent after midnight, at the first run after it, if that run comes within an hour of it, or the task's
  interval when that is longer, plus 5 minutes — an hour the clock repeats that night not counted.
- **The same clock wherever the panel asks a time of day** — «ساعت قرعه‌کشی» takes any minute too, in the panel and in
  the bot (a draw at «۲۱:۳۰»), made late in the day by the same rule as the report — never for a day before one drawn —,
  and the website's and the mini app's next draw follow it ([the nightly
  draw](Loyalty-Cashback-And-Draws.md#its-rules)); a discount code's and a sale's «شروع» and «پایان», and an agency's
  end, pick their time on it, any minute ([Discounts](Discounts.md)); and so does each task's «ساعت شروع» in «تنظیمات
  پنل › زمان‌بندی کارها», in place of a time typed ([the task schedule](Panel-Settings.md#the-task-schedule)).
- **«تغییر لینک»'s texts speak of «لینک یا کانفیگ‌ها»** — its confirmation, its hint under a service, and the notices
  after it, by default: a server may now hand configs. A text you reworded stays yours.
- **An AbanGateway or AqayePardakht payment opened in test mode** is closed at once, unasked, once the method is live,
  with the note «در حالت آزمایشی باز شده بود» — it used to stay open until its late hours passed ([Payment
  methods](Payment-Methods.md#every-online-gateway)).
- **«پرداخت در بررسی پشتیبانی پس از بسته شدن سفارش» says the payment reached support's review**, by default — it said
  the payment had reached the shop and support was checking it. A text you reworded stays
  yours ([a payment held for you](Payment-Methods.md#a-payment-held-for-you)).

### Fixed

- **A bot text with a variable that carries its own formatting inside `<code>` or `<pre>`** — `%status%`, `%note%` and
  the like — is refused as it is saved, in the panel and the bot («متغیر %…% خودش تگ دارد …»): Telegram drops any
  formatting there, so the variable's own would have been lost ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md)).
- **Lists and cards too wide for their screen** in the panels — a plan's long category name wraps in its badge, and the
  title cells of «پلن‌ها», «اشتراک‌ها» and a customer page's services wrap; a customer page's orders and payments wrap
  their «بابت»; the agents list wraps its bot and level; «نظرات» puts a review's number and time under its words on a
  tablet; the dashboard's recent orders show the plan only on a wide screen, not on a laptop beside the sidebar; the
  connector picker of «افزودن سرور» fits a phone, a long docs address breaking; «پس‌زمینه کد QR» in «تنظیمات ربات»
  puts its settings under the picture on a small phone; a dialog's title with no space in it (a service's long client
  name) wraps rather than running off the screen; and a long dialog — the custom panel's form — no longer slides out
  of sight, its title and buttons with it, when one of its switches or selects takes the focus.
- **A Zarinpal or AqayePardakht payment paid another amount** is held saying the gateway did not confirm it
  («درگاه این پرداخت را تایید نکرد یا روشن نگفت که تایید کرده است؛ …») — it said the gateway had confirmed it for
  another amount, though the gateway refused to verify it ([a payment held for you](Payment-Methods.md#a-payment-held-for-you)).

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do. The update gives services a column for the configs
  read from their panel, and lets a service be without a subscription link; every server stays on «لینک اشتراک», so
  nothing changes for a customer until you switch one. The hours you set for the daily report and the draw stay, on the
  dot, and so does either field among the «علاقه‌مندی‌ها» of «جستجوی تنظیمات».
- **A Remnawave server you switch to «کانفیگ» or «لینک اشتراک و کانفیگ»** needs an API token with `subscriptions:read`:
  a token's scopes cannot be changed, so make a new one in *Remnawave Settings → API Tokens* with `users:*`,
  `internal-squads:read`, `subscriptions:read` and `system:read`, and put it in the server's «تنظیمات اتصال» before
  switching ([Servers](Servers.md#the-connectors)). A server left on «لینک اشتراک» needs nothing new.
- Tools of your own on the panels' API: `daily_report_hour` and `lottery_hour`, a whole hour each, are now
  `daily_report_time` and `lottery_time`, "HH:MM" — in `GET /bot/settings`, `PUT /bot/settings/reports` and
  `PUT /bot/settings/lottery`, which take them as the bot does (Persian digits, a bare hour).
- Tools of your own on the panels' API: `POST /payment-methods` and `PUT /payment-methods/{id}` take the drivers
  `zibal`, `nextpay`, `bitpayir`, `vandar` and `payping` (their rows `ZibalMethodRow`, `NextPayMethodRow`,
  `BitPayIrMethodRow`, `VandarMethodRow` and `PayPingMethodRow`), and a payment's `gateway` may be any of them; a server
  may be `guard` (`ServerGuardRequest`). `POST /payments/{id}/check` answers `asked` — false when the gateway could not
  be asked at all —, and `POST /payments/{id}/transaction` `{ "transaction": "…" }` gives an online payment's gateway
  the transaction id its panel shows, offered as a payment's `actions.transaction`; it answers as the check does, a 503
  saying whether the id was kept; on a payment opened under a merchant code or key its method has changed since, both
  are a 503 (the check of a BitPay.ir one once a transaction id is kept on it) saying it is not asked until that is back
  (`این پرداخت با کد مرچنت یا کلید قبلی درگاه باز شده است …`), nothing to retry; the newest few ids are kept on a
  payment, and a payment it settles names who gave it (`reviewer`).
- Tools of your own on the panels' API: a `ServerRow` says its `delivery` (`subscription`, `configs`, `both`) and
  `capabilities` (`inbounds`, `link_rotation`, `configs`, and `no_links` where it has one), every server request takes
  `delivery`, a connector's `traits` gain `configs`, a probe answers the tested server's `capabilities` too (on a failed
  connection as well), and a `SubscriptionRow`'s `link` may be `null`, with `configs` and `delivery` beside it:
  `POST /subscriptions/{id}/sync` reads the configs again, a move onto a server delivering configs alone that gives none
  is a `502` under `target`, and `search` finds a service by a config of its, pasted alone or in a sentence (read from
  its first 1024 characters). An order's `notes` on a delivered order is null but for the owner, who reads what it was
  delivered without (configs a server delivering both did not get from its panel).
- Tools of your own on the panels' API: a server may be `custom` (`ServerCustomRequest`: its recipe as `recipe`, a
  `CustomPanelRecipe`, and a full test run's pass as `recipe_pass`); `POST /servers/custom/trial` runs a draft's full
  test run and answers its steps (`CustomPanelStep`) and, every one passed, its `pass`; `POST /servers/custom/try` sends
  one read-only request of a draft. Both are the owner's. A driver form's field may be of the new kind `panel_recipe`
  (`FieldType`): the recipe, drawn by its own editor.

### For website developers

- **A service may come without a link, and with configs** — `StoreSubscription`'s `link` is `null` when its server hands
  over configs alone; `configs` is the client's config links (`null` when its server delivers none or they were never
  read — say they are not available now: a server delivering both hands a service over with them `null` when its panel
  gave none at that moment —, `[]` when the panel gave none), and `delivery` says which the server hands over:
  `subscription`, `configs` or `both`. Show the link section, and «اتصال سریع», only with a `link`. Every delivered
  service — a checkout's, a gift code's, an online payment's, a test's — follows. `POST /subscriptions/{id}/refresh`
  reads the configs again, a new link's answer carries the new ones (`null` when they could not be read at once), and
  `GET /subscriptions/{id}/qr?config=N` draws the QR card of the config at `N`, counted from 0 — a `503`
  (`تصویر QR این کانفیگ ساخته نشد؛ …`) when there is none, or it is too long for a code; the link's card of a service
  without a link is a `404` ([Store API: after buying](Store-API-After-Buying.md#services)).
- **`asked` on a payment's check** — `POST /payments/{id}/check` answers `check.asked`: false when the shop had nothing
  to ask the gateway with (BitPay.ir, no return from its page), so `waiting` or `closed` is no word that nothing was
  paid. An order's payment says `unasked: true` once its page closed so — false again once a return from its page, or
  support, named something on it, and once its gateway was asked about it after all (its `note` then says the page
  closed as asked). Say the gateway was not asked, never that no payment was made, and send a customer who paid to
  support rather than to pay again ([Store API: buying](Store-API-Buying.md#paying-online)). A payment held because its
  gateway gives the money back says so in its `note`, and `link` is also `null` for a page its checkout would not offer
  again: opened in the other mode, test or live, or under another credential. The check of one opened under a merchant
  code or key changed since is a `503` saying the shop does not get its result by itself (`فروشگاه نتیجه این پرداخت را
  خودکار از درگاه نمی‌گیرد؛ …`): asking again brings nothing — send a customer who paid to support.
- **A name typed for a Guard server is made lower case** — `client_name` `Amir` is `amir` there, 3 to 30 letters,
  digits and `_` ([Store API: buying](Store-API-Buying.md#a-purchase)).
- **Vandar's bank page opens once** — a checkout sent again with its `Idempotency-Key` after the customer was led on to
  it gets a new payment and page; the old payment's `note` says that, paid on it, it is settled once Vandar confirms it,
  its money given back if not. The new gateways appear in a payment's `link`: Zibal's and Vandar's `url` is a page on
  the shop's address, and PayPing's fee is said in `fee`.
- **A name typed for a «پنل سفارشی» server is held to its recipe's names rule** — its length (the shortest at most 32),
  characters and case: `lowercase` makes `Amir` `amir` there ([Store API: buying](Store-API-Buying.md#a-purchase)).
- **`next_draw_at` may be a moment just past** — a draw that came due and is not made yet, today's or, just after
  midnight, the day before's, is said until it is made; else it is the draw time of the next day to come, at any minute
  now ([Store API: after buying](Store-API-After-Buying.md#the-nightly-draw)).

## Version 0.11.5

### Security

- **The release's signing key is kept from the panels' build and its packages** — the release workflow builds the
  panels in a step of its own, without the key, and the release script takes the key out of its environment before
  anything runs, so neither the build tools nor composer can read it ([Releasing](Releasing.md#publishing-it)).
- **Email and SMS sending are yours alone** — saving or testing «ایمیل» and «پیامک» under «تنظیمات پنل», in the panel
  and in the bot, is the owner's, like the database: sign-in and password-reset codes go out that way, so whoever sets
  them could receive them. The main bot's admins no longer see those cards in the bot, and a save or a test of theirs
  is refused («ارسال ایمیل را فقط خود مالک تنظیم یا تست می‌کند؛ …») ([Managing the shop from the
  bot](Bot-Management.md#what-an-admin-may-not-do)).
- **The website's admins never touch a seat of the management** — your Telegram account linked as the owner, whatever
  its role, and an agent's own account in their bot are the panels' to change, as an admin's and an agent's are, from
  the report group too; nor do the website's admins credit or debit an agent's wallet, which carries the agent's credit
  ([Store API: the shop's admins](Store-API-Admins.md#refusals)).
- **Telegram calls follow no redirect** — a Bot API address answered with a redirect could have carried every bot's
  token on to another server; it is now a failure (below, under Upgrading).
- **Outgoing answers are read to a size**: a panel's up to 64 MiB, a gateway's and IPPanel's up to 1 MiB — a wrong
  address serving a large file, or a server that never stops answering, is refused before PHP reads it whole
  ([Security](Security.md#telegram-uploads-and-outgoing-calls)).
- **A report group's connect link is spent when the group is refused** — everyone in that group could read it, and
  connect a group of their own with it: make a new link once the group is put right
  ([Report group](Telegram-Group.md#connecting-it)).
- **How long a forgotten password's answer takes no longer tells whether an address has an account**: on PHP-FPM and
  LiteSpeed its email goes after the answer.
- **An import from another bot's database cannot read the host's files** — its connection refuses `LOAD DATA LOCAL`
  and several statements at once, and gives up on a server silent for 25 seconds.
- **Smaller doors closed** — with `APP_DEBUG` on, a server failure's details no longer reach a Telegram chat through
  the bot's management; its in-process door (`/api/bot-admin`) answers any method or path it does not serve with a 404;
  the panels' session cookie goes only under the app's own path, so a shop in a folder never sends it to another app
  beside it; `LOG_FILE` is a file name only, the log always in `storage/logs`; and the sign-in limits fail closed on a
  host whose disk is full.

### Removed

- **Plisio** — its connector is gone from «افزودن روش پرداخت», in both panels: Plisio stopped paying out its merchants
  (an exit scam).

### Changed

- **The panels' pages read the same way** — each page's column is centred at its width (lists wide, cards and forms
  narrower), a page of several parts sets each apart with a hairline and its heading, and the switches when off, a
  dashboard card's long figure and the mini app's rows on a 360-pixel phone are easier to read.
- **Spending totals count what was kept** — the orders list's line («۱۲ سفارش فروخته‌شده · جمع … (بعد از بازپرداخت)»)
  and the purchases' total in a customer's «🧾 سوابق» count each order less what a service's delete gave back of it, as
  loyalty and the daily report do, an order's row saying «بازپرداخت …» under its amount; an order paid whose delivery
  failed is counted sold ([Orders and payments](Orders-And-Payments.md#orders)).
- **«تمدید خودکار» can always be switched off** — in the bot, the mini app and on the website, while it is on, even for
  a service the shop no longer offers it for: the switch shows for it, and turning it off is never refused
  ([Bot guide](Bot-Guide.md#a-services-screen)).
- **«آستانه مجاز تمدید» holds an unlimited service by its term** — with only «درصد حجم مانده» set, a service whose
  traffic never runs out waits for that share of its term: a 30-day service at 20% from its last 6 days. It could be
  renewed at any time ([Bot settings](Bot-Settings.md#renewal)).
- **The report group answers whoever manages the shop** — your Telegram account linked as the owner (in the main bot's
  group) and an agent (in their own bot's) press its buttons and use `/manage` as the bot's admins do, even without
  the admin role; and like the admins they are never asked for their phone number or to join the channels, in the bot
  or the mini app ([Report group](Telegram-Group.md#acting-from-the-group)).
- **«حجم تمام شده»** — a service whose traffic ran out before its date says so in place of the days left: in the
  panels' services list, the mini app, the bot's service screen, the report group's card and the bot's «⚙️ مدیریت»
  ([Services](Services.md#the-list)).
- **A text setting of one line refuses control characters and line breaks**, one of a few lines all but line breaks
  and tabs ([Panel settings](Panel-Settings.md)); a keyboard button's label is made one line, as the panel's dialog
  makes it.
- **A customer group's delete says how many cashback rules go with it**, in the panel and the bot; removing a premium
  emoji from the texts' list is asked first.

### Fixed

- **No second order or message from a second press in the mini app** — pressing «پرداخت» again while an order was on
  its way could place and charge it twice; a wallet transfer, a new ticket, a service handed on or added by its link, a
  rating, a review, a gift code and a new name could go twice too. A ticket message sent again after its answer was
  lost is written once.
- **A double tap in the bot does one thing** — «تمدید خودکار» no longer flips back, 🔼/🔽 moves a plan or a category once, a payment
  reminder goes once, and a mass gift starts once.
- **«پرداخت دوباره» keeps the order's discount code**, in the bot and the mini app, judged again — it was priced in full.
- **A renewal paid for a service support switched off since fails, for a refund** — it renewed the service and
  switched it back on; it now fails as an extra does, for support to refund it or retry once the service is on
  ([Bot guide](Bot-Guide.md#renewing)).
- **«لغو سفارش» that loses the race with a payment no longer drops a receipt in review**: the order paid meanwhile is
  refused as before, and its receipt stays yours to decide ([Orders and payments](Orders-And-Payments.md#orders)).
- **A discount code's limits hold when two orders use it at the same moment.**
- **A discount code typed with accents** («GÖÖD») no longer finds a code without them («GOOD»), as MySQL's comparison
  did: only the code itself, in either case, holds.
- **A free order taken through a card method in the mini app** no longer asks for the phone number a card payment
  would — nothing is paid, as in the bot.
- **Imports** read on inside a long insert statement, where a step stopped, rather than from its start again; a row
  larger than the host's database takes in one statement fails the import saying so — ask the host to raise its
  limit —, not with a server error or, reading the other bot's database, as a reading broken off; and a file of more
  than 1,000 tables — a whole host's databases — is refused
  ([Importing](Importing.md#when-it-is-refused-or-fails)).
- **A Marzban delete the panel refuses leaves the user as it was** — a user switched off for the delete is switched
  back on ([Drivers](Drivers.md)).
- **In the bot's «⚙️ مدیریت»**: a shop deleted while it was picked opens the main shop's home, saying so; a refusal too
  long for a popup is shown whole atop the screen; a row opened from a customer's list goes back to that list; an
  update's «بله» installs the version it showed; an import's buttons act on their own import; Latin plan, category and
  server names keep every section's rows right to left. In the plan form, the value now is taken back as an answer:
  «رایگان», «۱٫۵ گیگابایت», «۱ روز و ۶ ساعت». Each question gives its most, a plan under 1 GB shows its traffic in
  gigabytes, and a double tap on «📄 ساخت کپی» makes one copy.
- **In the report group**: a reply to a customer card's question in the tickets topic answers that question, not a
  ticket; a receipt with a long customer note is sent with the note cut to fit; the daily report counts tests on the
  day they were taken.
- **In the panels**: a discount code's or a sale's end with minutes (an imported code's 18:30) stays as saved when its
  form is saved; «نوع تخفیف» switched keeps each kind's own amount (20% no longer turns into 20 Toman); a secret's field
  is blank again after its save; a bot text with `%constructor%` or `&constructor;` in it no longer breaks its editor.
- **The time-zone list is up to date**: Jordan and Syria at UTC+03:00, Kazakhstan at +05:00, Paraguay at -03:00,
  Greenland's Nuuk at -02:00, and Chihuahua in central Mexico's group.

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do, and the database does not change.
- **A «آدرس API تلگرام» that redirects stops working** — Telegram calls follow no redirect any more. If yours is a
  mirror or a Bot API server of your own that sends requests on to another address, set the address that answers
  itself in «تنظیمات پنل › ربات تلگرام» › «تنظیمات پیشرفته» (`TELEGRAM_API_URL`); the default,
  `https://api.telegram.org`, needs nothing ([Panel settings](Panel-Settings.md#the-telegram-bot)).
- **A shop in a folder of its site** (`https://example.com/shop`): the panels' session cookie moves under that folder
  at the next sign-in; the one kept before still works until then.
- **A Plisio method you had** stays in «روش‌های پرداخت» as no longer installed («درایور نصب نیست»): no checkout offers
  it, switched on or not. Switch it off, or delete it while it has no payment
  ([Payment methods](Payment-Methods.md#a-method-no-longer-installed)).
- **A payment still open on it** is held for support when the customer or you check it («🔄 بررسی پرداخت», «استعلام از
  درگاه»): look at it in your Plisio account if you still can, and settle it with the customer. One nobody checks keeps
  its order until «مهلت پول تسویه‌نشده» after its page closed (48 hours by default), and the order then expires.
- Tools of your own on the panels' API: the driver `plisio` and its schemas (`PlisioMethodRow`, `PlisioGatewayConfig`,
  `PlisioMethodRequest`, `PlisioMethodCreateRequest`) are gone. `GET /payment-methods/drivers` no longer lists it, a
  Plisio method you had reads as an `UnregisteredMethodRow`, and a payment made with it still has the `gateway`
  `plisio`, its `gateway_label` and `kind` null.
- Tools of your own on the panels' API: `GET /users/{id}` has `wallet_adjustable` — whether the one asking may credit
  or debit that wallet (on the website admins' API too) —, and each of its `merges` the merged account's `phone` (null
  for a merge recorded before this version). An `OrderRow` has `refunded_amount`, what a service's delete gave back of
  it, and the orders list's `sold_amount` counts what the orders kept.

### For website developers

- **A ticket message takes an `Idempotency-Key`** — `POST /tickets/{id}/messages` sent again with the same key answers
  with the message that key wrote, never a second one, nor counted again; the same key with other words or another
  picture is a `422` on `idempotency_key` ([Store API: support tickets](Store-API-Support-Tickets.md#writing-closing-rating)).
- **Turning «تمدید خودکار» off is always taken** — `PATCH /subscriptions/{id}` `{ "auto_renew": false }`;
  `auto_renew.offered` says only whether it may be turned on. Keep the switch while `auto_renew.on` is true
  ([Store API: after buying](Store-API-After-Buying.md#automatic-renewal)).
- **An unlimited service's `renewal_window`** may now be closed with only the shop's percent set: its `opens_at` is
  when that share of its term is left (`days_before` before its first connection)
  ([Store API: buying](Store-API-Buying.md#a-renewal)).
- **Every Store API answer says `Vary: Origin`**; the channels' limit (20 a minute) counts only the requests that ask
  Telegram; reviews switched off read `نظرات مشتریان خاموش است: نظری نشان داده نمی‌شود و نظر تازه‌ای گرفته نمی‌شود.`;
  and a forgotten password's failed email is a `502` only where it goes before the answer.

## Version 0.11.4

### Added

- **NOWPayments, crypto payments** — «NOWPayments» in «افزودن روش پرداخت», in both panels: the customer pays in a coin
  of their choice on NOWPayments' page (Tether, TRON, Bitcoin… as you switch them on at NOWPayments), or the one coin you
  set, and the order is delivered once NOWPayments confirms it on its chain
  ([Payment methods](Payment-Methods.md#nowpayments)). Its settings are your API key and IPN secret (both kept
  encrypted), how many Toman a US dollar is — each order is asked of NOWPayments in dollars at your rate, which you keep
  up with the market — and, if you wish, one coin. NOWPayments tells the shop of a payment by a notice it signs with your
  IPN secret, at `/payments/webhooks/nowpayments`, which the shop gives it with each invoice, so there is nothing to
  paste; the shop believes only a signed notice, and only to learn which payment to ask NOWPayments about. A coin being
  confirmed is waited for, a customer who picks another coin is followed to the payment they made, and a payment paid
  short, a deposit sent again or in the wrong coin, or an answer for another order or fewer dollars is held for you.
  Each payment of an invoice is asked about on its own; a deposit sent again is held even when only its notice says so;
  money beyond what paid an order is reported to «خطاها»; a notice the shop could not keep is answered 503 so
  NOWPayments sends it again. The shop's address must start with https. The panels' «جستجوی تنظیمات» finds «روش‌های
  پرداخت» for «NOWPayments» or «ناوپیمنتس».
- **MirzaBot's Hiddify, Nexora and S-UI panels come over** — «انتقال از ربات دیگر» from MirzaBot now adds its Hiddify
  panels (by the admin UUID MirzaBot kept, or the one in an admin link pasted whole), its Nexora panels as
  NX-Panel servers and an old MirzaBot's S-UI panels, each through its connector, and brings their services
  ([Importing](Importing.md#hiddify-nx-panel-and-s-ui-of-mirzabots)). MirzaBot never kept a Hiddify panel's server
  clock: the server comes with Tehran's, the usual install's, and the review says to change «ساعت سرور پنل» for a
  Docker install or one for Russia or China. An NX-Panel needs 0.1.0 or later and a token with its three scopes, an
  S-UI 1.6.8 or later; one that is not is not added, and the report says why (an NX-Panel token with only those three
  scopes may not read the panel's version: the panel is added unchecked then). Customers' links that carried a Hiddify
  admin's UUID or path are not kept, and the review asks you to change that UUID; a panel MirzaBot kept no address or
  key of is named in the review, for you to add yourself.
- **Everything the other bot has a home for comes over** — «انتقال از ربات دیگر» from Faoxima and MirzaBot has a fourth
  part in «چه چیزهایی منتقل شود», «پرداخت، تنظیمات و محتوا», in the panel and the bot's «⚙️ مدیریت» alike, each switch
  shown when the other bot has some of it, and what moves money or gives access comes switched off. **«روش‌های پرداخت»**: each gateway it had switched on with its
  key, as the shop's method of that gateway with its least and most amounts, switched off; card-to-card's bounds and
  help; the customers it kept from its cards on the card method's «لیست سیاه», or those it alone showed them to on its
  «لیست سفید»; its cashback as rules, switched off ([Importing](Importing.md#payment-methods)). NOWPayments and Plisio
  never come — neither bot keeps the dollar rate —, and the review names them. **«تنظیمات ربات»**: the reminders, the
  removal of ended services, the free tests' allowance, the renewal method and service usernames when every panel
  agreed, the custom service, the extras' switch and their one price a GB and a day when every panel sold them at one
  price, the referral program, the nightly draw, the support contact, the phone rule and the newcomers' topic — each
  only while you never set it, and once; the traffic reminder comes switched off, a figure past the shop's most at its
  most, and money the shop cannot take not at all, the review saying which ([Importing](Importing.md#settings)).
  **«آموزش‌ها»**: its guides into «آموزش», switched off, without their pictures and files
  ([Importing](Importing.md#tutorials)). **«تیکت‌ها»**: its support conversations as its customers' tickets, quietly,
  none waiting on support ([Importing](Importing.md#support-tickets)). **«ایموجی‌های پرمیوم»**: Faoxima's premium emoji
  into «ایموجی پرمیوم متن‌ها» ([Importing](Importing.md#premium-emoji)). The review warns of what to settle in the
  other bot first — payments still on their way, requests to delete a service or have money back, Faoxima's queued
  renewals — and of Faoxima's prices by the dollar's rate, its panels shown to some customers alone, and a Rialit
  method's notices.
- **The free tests customers spent come too** — each free test a customer had spent in the other bot becomes a test of
  theirs here, dated the day it was taken (never later than the day before yesterday), so «تعداد اکانت تست هر مشتری»
  counts it, never more than the allowance: one who used their allowance there gets none afresh
  ([Importing](Importing.md#free-tests-spent)). A server
  added from a panel takes the free tests' terms the other bot gave there, «اکانت تست روی این سرور» switched off.
- **Imported plans keep more of what the other bot held** — the device limit it held clients to, where this shop's
  connector holds one; the plans in its order, by category while it asked for one first; and a Faoxima product hidden
  from a panel is not sold there, while what was bought there still renews from it ([Importing](Importing.md#plans)).
  They sell the extras at the shop's prices, as before: the other bot's one price a GB or a day becomes the shop's
  instead (above).
- **Services keep the reminders already sent** — a reminder the other bot sent for a service's current term, of its
  end or its traffic, counts as sent here, so the customer is not told again ([Importing](Importing.md#services)).

### Changed

- **A discount code none of whose plans, panels or kinds of order came no longer comes** — it came switched off; the
  shop's codes cannot say «none» (an empty list is every one), so it is now not made, the report names it
  («هیچ‌کدام از پلن‌ها، دسته‌ها، پنل‌ها یا نوع سفارش‌هایی که برایشان بود منتقل نشد؛ نیامد»), and a later import brings
  it once what it was for comes. Faoxima's codes for categories now hold for those categories
  ([Importing](Importing.md#discount-codes)).
- **A category an import makes is switched on only when the other bot asked for a category first** — else it stays off,
  and its plans are sold under «سایر پلن‌ها» with the rest, as the other bot listed them
  ([Importing](Importing.md#plans)).
- **The other bot's referral links keep working** — once this shop takes the same bot's token, a newcomer through a
  Faoxima or MirzaBot `/start <Telegram id>` link becomes the referral of the customer an import brought under that id,
  as through their own invite link ([Importing](Importing.md#referrals)).
- **A service the other bot believed gone from its panel is looked for there** — both bots marked a client gone
  (`disabledn`) whenever the panel answered «not found», wrongly too: the newest of a client's name is looked for —
  found, it comes; not, it is counted as ended and remembered, never read for again unless a newer backup has it live
  ([Importing](Importing.md#services)).
- **Names are compared exactly** — a category or a customer group is the shop's only under exactly its name: one that
  differs only by an emoji or a letter's case is refused, and named in the report ([Importing](Importing.md#plans));
  and a service is the shop's own already only when its client's name matches exactly.
- **The bot's import review fits one message** — in «⚙️ مدیریت», what to know first and what stays behind each open
  from a button that counts them («⚠️ پیش از شروع بدانید (N)», «📦 آنچه منتقل نمی‌شود (N)»), whole, a page at a time when
  long ([Bot management](Bot-Management.md)).

### Fixed

- **Things of the other bot whose names differ only by an emoji or a letter's case are no longer taken for one** — an
  import remembered them as one (the database's comparison of text takes them for the same), so the second was taken
  for brought already and left out without a word: plans «🔥 VIP» and «💎 VIP», codes «SALE» and «sale». Now each is
  remembered apart: the second comes, or the report says why (a code the shop has already in the other case, say); what
  earlier versions remembered is still found ([Importing](Importing.md#running-it-again)).
- **An import of a very large backup no longer stands still** — a step whose reading took all of its time wrote nothing,
  step after step; each step now writes one thing at least.
- **Reading a backup with large rows no longer stops on a database server that takes small statements** — the rows were
  kept in pieces of up to 4 MB, more than MySQL 5.7 takes in one by default (`max_allowed_packet`); now a piece is a
  quarter of a megabyte at most.

### Upgrading
- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do, and the database does not change. NOWPayments is in
  «افزودن روش پرداخت» at once.
- **An import read before the update** is not carried on: one not started yet is refused, and one still being read or
  writing across the update fails, each saying «این انتقال با نسخه قبلی فروشگاه خوانده شده و چیزهایی که این نسخه منتقل
  می‌کند در آن خوانده نشده؛ پشتیبان را با «انتقال تازه» دوباره بخوانید (اگر این انتقال هنوز باز است، اول «لغو انتقال» را
  بزنید). آنچه تا اینجا آمده دوباره نمی‌آید.» ([Importing](Importing.md#when-it-is-refused-or-fails)).
- Tools of your own on the panels' API: `POST /payment-methods` and `PUT /payment-methods/{id}` take the `driver`
  `nowpayments` (its row `NowPaymentsMethodRow`, its `config` `api_key`, `ipn_secret`, `usd_rate` and `coin`),
  `GET /payment-methods/drivers` lists it, and a payment's `gateway` may be `nowpayments`. An import's `ImportStage` has
  `test_usage`, `payment_methods`, `method_rules`, `cashback`, `settings`, `tutorials`, `tickets` and `emojis`, its
  counts and survey those kinds, its choices `payment_methods`, `settings`, `tutorials`, `tickets` and `emojis` (on when
  left out), and `ImportProblemReason` `set_already`, `method_gone`, `allow_withheld` and `no_method` (the
  card-to-card settings, with no card method for them).
- A migrator of your own (`Imports\Contracts\Migrator`) has eight more generators — `testUsage()`, `paymentMethods()`,
  `methodRules()`, `cashbackRules()`, `settings()`, `tutorials()`, `tickets()` and `emojis()` —; `use
  Contracts\GivesNothingElse` yields none of them ([Drivers](Drivers.md#a-migrator)).

## Version 0.11.3

### Added

- **NX-Panel servers** — «NX-Panel» in «افزودن سرور», for NX-Panel 0.1.0 and later (the panel once called Nexora). Its
  address is the one it opens at with its secret panel path, and its one way in an API token made in its «Access ← API
  tokens» with the scopes `users:read`, `users:write` and `templates:read` (or none); «تست اتصال» names a scope the
  token lacks. Its templates are what a plan sells, several together; the plan's devices are its IP limit, so «کاربر
  اضافه» is sold on it; «تغییر لینک» gives a new link and new credentials. A token answers 120 calls a minute unless
  made with more, and the free NX-Panel serves 50 users: a refusal for either says what to do
  ([Servers](Servers.md#the-connectors)).
- **Hiddify Manager servers** — «Hiddify Manager» in «افزودن سرور», for 10.50 and later: its address is the admin link
  up to the admin's UUID, and that UUID is its «کلید API». Hiddify has no inbounds, so a server is sold whole, and no
  device limit. Its terms are whole days on the panel's own calendar — an end rounded up to the end of its day, never
  less than was paid, so an hourly plan or a short test gets the rest of its day, or, counted from the first
  connection, the rest of the day it first connects and the whole day after it —: set «ساعت سرور پنل» under
  «تنظیمات پیشرفته» to the panel server's clock (Tehran, the default, on a usual install; UTC in Docker; Moscow or
  Shanghai for Russia or China). The links are the panel's own, on the user path it tells; a panel that does not tell
  it (to an admin who is not a super admin, before 14) sells once «آدرس اشتراک» is filled. «تغییر لینک» gives a new
  UUID with new WireGuard and SSH keys, on a host whose PHP has the sodium extension ([Servers](Servers.md#the-connectors)).
- **S-UI servers** — «S-UI» in «افزودن سرور», alireza0's sing-box panel, 1.6.8 and later: its address with its web base
  path (`/app` by default), and an API token from its «ادمین‌ها» page (made with an expiry of 0) or an admin's username
  and password. Its inbounds are what a plan sells; it has no device limit, and a term from the first connection is
  whole days there. The shop makes every client's credentials, and adds a secret tail to each client's name on the
  panel, since on S-UI the name is the subscription link — customers and the shop see the name without it. «تغییر
  لینک» gives a new tail, so a new link, and new credentials, and closes the client's open connections
  ([Servers](Servers.md#the-connectors)).
- **A customer group made where it is picked** — «گروه تازه» at the top of a customer's «گروه‌ها», of a card's «نمایش به»
  and under a cashback rule's «گروه مشتری»: a name, and the group is added at once and ticked or picked there, without
  leaving the form (its two switches off, for «گروه‌ها» to turn on); while a name typed there is not added, the form's
  save waits for «افزودن» or «انصراف». Beside the users list's «گروه» filter, «گروه تازه» opens the whole group form. «گروه‌ها» keeps its own «افزودن گروه» ([Customers](Customers.md#groups)).

### Changed

- **«No subscription link» says what to do in its connector's words** — the server's «سرور لینک اشتراک نمی‌دهد؛ …»,
  a sale refused for it, a check's result and the server's «لینک اشتراک», in the panels and in the bot: a 3X-UI panel's
  subscription service is off — turn it on in the panel —; a Hiddify panel does not say where its links are — fill the
  server's «آدرس اشتراک» under «تنظیمات پیشرفته» —; then check the server again. The server's «لینک اشتراک» says
  «ساخته نمی‌شود» rather than «در پنل فعال نیست» ([Servers](Servers.md#whether-it-can-sell)).
- **The panels' settings search knows the new panels** — «NX-Panel», «Hiddify», «S-UI», «sing-box» and «تمپلیت», in
  English or Persian, find «سرورها».
- **A server whose panel has no inbounds is offered whole** — in a plan's «سرورها», in the panels and in the bot's
  «⚙️ مدیریت», a Hiddify Manager server is always «کل سرور», without an inbound count, a warning or inbounds to pick,
  and its page says its panel has none instead of offering to read them; the servers list and a connection check say
  so («کل سرور», «کل سرور فروخته می‌شود») in place of an inbound count ([Plans](Plans.md)).
- **An import from MirzaBot says why its Hiddify, NX-Panel (Nexora) and S-UI panels stay behind** — the shop has their
  connectors now, but an import does not bring their services yet: add such a server in «سرورها» yourself — a Nexora
  panel as «NX-Panel», once it is 0.1.0 or later ([Importing](Importing.md)).

### Fixed

- **A refund whose answer never came is no longer refused when the panel took it and then switched the service off** —
  a refund that leaves a customer past the traffic or time left, timed out on its way, while the panel's own job
  switched the used-up service off before the shop asked: the refund was refused as not done, and refunding again took
  the traffic or days off a second time. It is now the refund the panel took, done once.

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do, and the database does not change. The three panels
  are in «افزودن سرور» at once; servers you have stay as they are. For «تغییر لینک» on Hiddify Manager servers the
  host's PHP needs the sodium extension — the one the panel's own updates use (cPanel › *Select PHP Version* ›
  *Extensions*).
- Tools of your own on the panels' API: `POST /servers`, `PUT /servers/{id}` and `POST /servers/test` take three new
  `driver` values, each with its own closed shape — `nxpanel` (`auth_mode` `token` alone; `api_token` the panel's
  token), `hiddify` (`auth_mode` `token` alone; `base_url` the admin link up to the admin's UUID, `api_token` that
  UUID; and `panel_timezone`, one of `Asia/Tehran` — the default, blank or left out —, `UTC`, `Europe/Moscow` and
  `Asia/Shanghai`) and `s-ui` (`token`, or `password` with `username`, `password` and `clear_password`) —, and
  `GET /servers/drivers` lists them. A Hiddify server's `subscription_url` is the users' link up to the user's UUID.
  `GET /plans/options` gives each server `sold_whole` (true: its panel has no inbounds, an entry on it is the whole
  server), and a plan's `servers` entries carry it too (the plans on the website admins' API too); a plan's save takes
  an entry on such a server only with `all_inbounds: true`.

## Version 0.11.2

### Added

- **Card-to-card cards for some customer groups** — a card's «نمایش به», in its method's form and from the card's
  «👫 گروه‌ها» in the bot's «⚙️ مدیریت»: the customer groups it is shown to, none ticked for everyone. A customer in one of a card's
  groups is shown one of their groups' cards — switched on, with room left today —, and one of the cards for everyone
  only when none of those has room; nobody outside a card's groups ever sees it, and where no customer is known only the
  cards for everyone count. A payment keeps the card it was shown. When every card switched on is limited to groups,
  customers in none of them are not offered card to card — the form and the list warn of it. A group a card is shown to
  alone is not deleted, since the card would become everyone's: give the card another group, or none, first; deleting
  a group a card shares with others leaves the card to the others, as the delete's dialog says
  ([Payment methods](Payment-Methods.md#cards-for-some-customer-groups)).
- **Referrals join their referrer's group** — a customer group's new switch «زیرمجموعه‌ها هم عضو شوند», off by default
  (the list marks such a group «با زیرمجموعه‌ها»): whoever signs up through a member's invite link joins the group, and
  a customer put in it — and every member, as it is switched on — brings in the referrals they already have, and
  theirs, down the chain. Turned on for a group with members, it asks first, then says how many came in. Taking someone
  out takes none of their referrals out; the bot's admins and agents are never brought in this way, the chain stops at
  them, and one of them put in a group by hand passes it on to no one; banned customers come in too; an import's
  referral ties, and a merge of two accounts, bring no one in. **A «همکار» group with it on gives agent prices to every referral it brings in**
  ([Customers](Customers.md#groups)). The bot's «⚙️ مدیریت» switches it too.
- **Loyalty tiers in the users list** — the column «سطح وفاداری» (its ⓘ saying who has none) and its filter — «همه»,
  each tier, «بدون سطح» — in the panels' «کاربران» of a shop with tiers, and «🏅 سطح» in the bot's «⚙️ مدیریت». On no
  tier: a customer below the lowest threshold, an agent or a «همکار» group's customer while «همکارها فقط با قیمت همکاری
  بخرند» is on, and everyone in a shop without tiers ([Customers](Customers.md#loyalty-tiers-in-the-list)).

### Changed

- **The tiers' customer counts leave out who goes without the perks** — while «همکارها فقط با قیمت همکاری بخرند» is on,
  the agents and the «همکار» groups' customers are counted on no tier, as they stand on none
  ([Loyalty tiers](Loyalty-Cashback-And-Draws.md#the-tiers)).
- **In a shop with customer groups, a card added from the bot is made switched off** — «➕ افزودن کارت» in «⚙️ مدیریت»,
  and a new card method's first card there: its «👫 گروه‌ها» opens at once, to pick its groups, then «▶️ فعال کردن کارت»
  — with none picked, «▶️ فعال کردن برای همه» —, so a card meant for a group is never shown to everyone meanwhile. A shop
  without groups, and the panel's form, add cards as before ([Managing the shop from the bot](Bot-Management.md#the-shop)).

### Fixed

- **A plan, a category, a location or an «آموزش» device named in English no longer turns the bot's line around** — a
  plan's button «Atom — ۱۵ گیگابایت / ۳۰ روز — ۲۹۵٬۰۰۰ تومان» was laid out left to right, the name on the left beside the
  price and the «۱۵» beside the name. Such a name now goes in with invisible direction marks, in the buttons and the
  messages alike, a flag before it too: the line stays right to left, the name keeps its own order, and its premium
  emoji is still the button's icon ([Bot texts](Bot-Texts-And-Keyboards.md#numbers-commands-and-handles)). A Persian
  name is sent as before.
- **A receipt sent from the mini app or the website reaches the report group at once** — it waited for the scheduler's
  next round, as did everything else done there or in the panel (a verdict, a reply, a purchase a gateway confirmed):
  only the bot sent after each update. Now what a request queued goes out as soon as its answer is out, the customer
  waiting on nothing — on a host whose PHP can close a request early, PHP-FPM or LiteSpeed (most cPanel hosts);
  elsewhere it still goes with the scheduler, every minute ([The report group](Telegram-Group.md)).

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do. No card is limited to a group, and no group takes
  referrals in, until you set them; what moves at once is the two changes above — the tiers' counts in a shop with
  «همکارها فقط با قیمت همکاری بخرند» on, and the bot's new cards in a shop with groups — and the two fixes, with nothing
  to set. The update adds a table for the cards' groups, the groups' new switch and an index on the orders, built as it
  runs — on a shop with hundreds of thousands of orders, a few seconds more. Since it changes the database, going back
  to 0.11.1 afterwards takes your backup ([Upgrading](Upgrading.md)).
- **A backup made before 0.11.2** restores keeping the cards' groups as they are now wherever both the card and the
  group come back; a card it brings back whose groups all stay out of it is switched off, so it is never shown to
  everyone; and the groups come back with «زیرمجموعه‌ها هم عضو شوند» off. Its warnings say so first
  ([Backups](Backups.md#restoring)).
- Tools of your own on the panels' API (the users and the groups on the website admins' API too): `GET /users` takes
  `loyalty` (a tier's id, or `none`) and each `UserRow` has `loyalty` (`{id, name}` or null); a customer group has
  `with_referrals`, which its saves take (left out: off for a new group, unchanged for one that exists), and
  `PUT /users/{id}/groups` and `PUT /customer-groups/{id}` bring referrals in as above, the latter answering how many it
  brought in (`brought`); `DELETE /customer-groups/{id}` is a `422` on `cards` while a card is shown to that group alone. A card method's cards have `groups` (empty: for
  everyone), and its saves take each card's `group_ids` (left out: a card kept keeps its groups, a new one is for
  everyone).

## Version 0.11.1

### Added

- **«آموزش», by device** — «ربات › آموزش‌ها», in both panels and in the bot's «⚙️ مدیریت» («🤖 ربات › 📚 آموزش‌ها»):
  the devices customers pick («🤖 اندروید»…), each with a guide for every app — its steps, its install links, the address
  that hands it a service's link («اتصال سریع») — and its pictures, videos, GIFs, files and links, uploaded in the panel
  or sent to the bot. The bot's «📚 آموزش» shows a button for each device under its text; a device lists its apps, ⭐
  on the one you suggest; an app — «⏳ در حال فرستادن آموزش…» as it goes, never twice for a second tap — sends its
  pictures and videos, then its steps with its links as buttons, one guide at a time to a chat. The mini app's
  «آموزش» shows the same, the customer's own device first, and its «اتصال سریع» opens every app your guides give an
  address — not only v2rayNG, Happ, Hiddify and Streisand —, through a page that opens only an address one of the guides
  of a shop on this installation makes, filled in for one subscription link. Every shop starts with Android, iPhone and
  iPad, Windows and Mac, each with its common apps and the steps the mini app carried; «بازگرداندن پیش‌فرض‌ها» adds back
  the ones a shop lacks, and changes nothing it has. An agent's shop has its own, its files 300 MB in all. A file sent to
  the bot is kept on the host too up to 20 MB; a larger one is shown in the bot alone. Pictures are kept without their
  metadata — no camera details, no location —, and one too long or too large for Telegram's photos goes to the bot as a
  file; videos, GIFs and other files are kept as they came, so export a video without its location
  ([Tutorials](Tutorials.md)).
- **Who may use each payment method** — every method but the wallet gets «دسترسی» in its dialog: «حداقل عمر حساب
  (روز)» (a younger account is not offered it; a customer brought from another bot counts from the day they joined
  it), a «لیست سفید» of customers who may use it even while it is switched off or their account is younger — card to
  card off for everyone but a few trusted customers, say —, and a «لیست سیاه» of customers who never may — after a fake
  receipt. A blocked customer does not see it (a button of an older checkout gets a popup, «⛔️ این روش پرداخت برای شما
  فعال نیست؛ …», and the checkout again without it), and a receipt for their open payment of it is refused; their
  receipts for it already in review become yours to approve by hand, for good. Something free is taken whatever the
  rules say. The rules are also set from a customer's page («روش‌های پرداخت»: each method's state for them, and their
  rule), the report group's customer card («💳 روش‌های پرداخت») and «⚙️ مدیریت»'s payment method screen — lifting a
  block from a customer's page, their card or a list's «برداشتن» asks first, and a change drawn from a screen that showed
  the customer elsewhere, another admin having moved them meanwhile, changes nothing; the methods' list says them
  («فقط برای حساب‌های بالای ۳۰ روز · ۲ در لیست سفید · ۱ در لیست سیاه», «خاموش · برای ۳ مشتری لیست سفید روشن»). The
  bot, the mini app and the website follow them alike ([Payment methods](Payment-Methods.md#who-may-use-a-method)). A
  customer brought from another bot that kept no join day for them joins on the day of the import, and the import's
  report counts them («مشتری بدون تاریخ عضویت در منبع؛ …»).
- **Money back when a service is deleted** — the delete, in the panel, the bot's «⚙️ مدیریت» or the report group's
  customer card, shows what of what was paid for the service's current period is left — each paid order on a line of
  its own, by what is left of what it delivered («#12 تمدید: ۴۰٪ از ۱۲۰٬۰۰۰ تومان = ۴۸٬۰۰۰ تومان»), the paid orders used
  in the order the service used them and the free days and traffic (support's extend, a grant, a prize) last, the share
  that goes back («سهم برگشتی») —, when the usage was last read, and why when it is nothing, and offers it back to the
  customer's wallet: «بازگرداندن به کیف پول», the amount yours to change from 0 to what was paid. The new card «بازگشت
  وجه» in the wallet settings sets the rule — the less of the traffic and the time left (default), or one of them alone
  — and «کسر کارمزد (٪)». The money lands with the delete, a wallet line naming the service and what was paid and who
  gave it, and the delete's notice tells the customer how much — after your own wording of «حذف سرویس» too, should it
  leave out `%note%`. In an agent's shop the unused traffic of those orders goes back to the agent's pool — unless the
  client stays on its panel, still using it. An order part of which went back is not refunded in full later, nor is any
  other order of the service the delete closed; and the customer's spending for the loyalty tiers, the nightly draw's
  entries and the daily report count each order less what went back of it. Nothing goes back for a service that ended,
  or one with nothing paid (a gift, added by its link, imported, bought by its previous owner), nor — unless you switch
  it on — when the client stays on its panel; an amount chosen from a breakdown that changed since — the orders, or your
  rule or fee — is refused, to be chosen again ([Services](Services.md#money-back-with-a-delete)).
- **Until when an unpaid order may be paid** — while the order would expire within a day, the bot's card-to-card
  invoice, support's reminder («یادآوری به مشتری», which also counts the order's idle time afresh) and the mini app's pay
  screen end with «⏳ مهلت پرداخت: تا ساعت ۱۴:۳۰». A receipt sent after it expired is
  answered «⌛ مهلت پرداخت این فاکتور … تمام شده بود؛ اگر واریز کرده‌اید، رسید را در «پشتیبانی» بفرستید …», and a bank
  SMS of its sum that came late names the order for support
  ([Orders and payments](Orders-And-Payments.md#what-runs-by-itself)).

### Changed

- **«مهلت سفارش پرداخت‌نشده» is set in minutes** — 10 minutes to 30 days, still 2880 (48 hours) by default, so nothing
  changes until you set it. Set it to 30, say, to give a card's daily room held by abandoned checkouts back sooner: that
  is safe for card to card. The order goes at the next run of «کنار گذاشتن سفارش‌های رهاشده» (every 10 minutes by
  default), so up to that much later; what kept an order before still keeps it, and **an online order is kept while
  the shop still asks its gateway** — its page open, then «پرسیدن پس از بسته شدن صفحه» (2 hours by default) —, so money
  the gateway confirms late pays the order instead of going to the wallet: an online order may outlive a short limit by
  that much. A website receipt refused before its order expired is kept 90 days, no longer deleted with the order
  ([the task schedule](Running-In-Production.md#the-task-schedule)).
- **A blocked customer is never approved automatically** — their receipt never passes the review window, not even
  after the block is lifted, and a bank SMS or Rikhtam deposit matching their payment is left unmatched and reported to
  the report group, its order kept open for you; support still approves the payment by hand, or attaches the deposit
  ([Payment methods](Payment-Methods.md#confirmed-by-the-banks-sms)).
- **No card payment is handed a sum a late SMS could name** — while «تایید خودکار واریز» is on and every sum of its own
  is taken (about a thousand checkouts at one price within three days), a payment asks the price itself and its customer
  sends the receipt; one whose sum another payment asks too is never approved by an SMS. And an SMS is held for support
  whenever another card payment of its sum may still be the one paid: one still open, or one refused, dropped or approved
  without an SMS in the last three days — two payments of one plain price from before you switched it on, say.
- **An online payment held after its order closed is followed up** — when a gateway reports money on a payment whose
  order had closed already (dropped unpaid, or paid another way), the payment is listed with the held ones and counted on
  the dashboard, the report group's line says its order had closed, and the customer is told their payment reached the
  shop and support is checking it (the new bot text «پرداخت در بررسی پشتیبانی پس از بسته شدن سفارش»). Give them what is
  theirs by hand, then «لغو پرداخت» records that you settled it — nothing else moves
  ([Orders and payments](Orders-And-Payments.md#a-payment-held-for-support)).

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do. The update makes the tutorials' tables and gives
  every shop the default devices and guides — an update stopped half-way gives the shops left theirs when it runs again
  —, this once: a shop that empties its «آموزش» later is never refilled; «بازگرداندن پیش‌فرض‌ها» adds them back by hand.
- **Look at your «آموزش» text if you reworded it**: its default is now a short intro above the device buttons, and a
  shop that reworded it — before, it was the whole tutorial — keeps its words, which now show above the buttons. Shorten
  them to an intro in «ربات › متن‌های ربات» (the steps now live in each guide), or reset the text to the new default
  (its row's «بازگشت به متن پیش‌فرض», the bot's «↩️ پیش‌فرض»).
- **Keep `storage/uploads/tutorials`**: the tutorials' pictures, videos and files are kept there, a folder for each
  shop, and like the other uploads they are not in a backup. Copy it with the rest of `storage/uploads/` when the shop
  moves to another host; without it, those items show «فایل در دسترس نیست». A backup made before 0.11.1 restores
  without touching the tutorials, and keeps the payment methods' allow and block lists and «حداقل عمر حساب» as they are
  for the customers and methods it brings back; files a restore leaves unnamed are set aside, so taking the restore back
  brings them back too ([Backups](Backups.md#restoring)).
- Tools of your own on the panels' API: the shop's «آموزش» is under `/tutorials` — `GET /tutorials` (the devices, their
  guides and media, the limits and what the files take), the devices', guides' and media's writes and reorders, a file
  as a multipart `file` or a link as JSON (`POST /tutorials/guides/{id}/media`; a `503` while the host's disk is nearly
  full), a file's preview (`GET /tutorials/media/{id}/file`, byte ranges) and `POST /tutorials/defaults`; a media row
  says `as_file` for a picture the bot sends as a file. `GET /changes` gains `tutorials`, and the bot texts gain
  `tutorial_platform`, `tutorial_sending` and `tutorial_gone`.
- **A «مهلت سفارش پرداخت‌نشده» you set keeps its length**: set in hours before, it reads as those hours in minutes —
  48 hours as 2880 minutes — until the schedule is next saved, which keeps it in minutes. A restored older backup reads
  the same way.
- **Refunds of services from before 0.11.1 rest on what could be filled in**: the update — and the restore of an older
  backup — fills in what their past orders delivered, the traffic they used before past moves and renewed periods began,
  when they last changed hands and when they were last brought back after ending. What 0.11.0 kept nowhere stays
  unknown, and the amount worked out may then be more than is fair — free traffic given before a move or a traffic
  reset, a service brought back by extra traffic or a «ریست زمان» renewal, a service handed back and forth longer ago
  than the shop keeps its website notices («نگه‌داری اعلان‌های وب‌سایت», 180 days by default) —, or count nothing of the traffic, for an order whose plan was edited since. The amount is only offered:
  look at it before you give it ([Services](Services.md#money-back-with-a-delete)).
- **Look at your website admins' grants: two now cover more.** «رد یکجای رسیدها» is now «رسیدها و روش‌های پرداخت
  مشتری»: an admin who held it also allows and blocks customers on the payment methods. «بازپرداخت» beside «حذف یا
  انتقال سرویس» now also gives money back to the wallet with a delete. Switch them off for an admin who should not
  ([Website](Website.md#the-shops-admins)).
- **Breaking for tools of your own on the panels' API**: `PUT /schedule` reads `expire_orders_after_minutes` (minutes,
  10 to 43200) in place of `expire_orders_hours`, which is no longer read — a request without the new field is refused
  (`422`), so a tool that writes the schedule must send it. New: `GET` and `POST /payment-methods/{id}/users`, `PUT`
  and `DELETE /payment-methods/{id}/users/{user}` (a method's two lists; the `DELETE` takes `rule`, and the others
  `expected_rule`, the state the screen showed: changed meanwhile, a `422` and nothing changed),
  `GET /users/{id}/payment-methods` and `PUT /users/{id}/payment-methods/{method}` (a customer's rules),
  `GET /subscriptions/{id}/refund-quote`, and `PUT /bot/settings/refunds` (`refund_basis`, `refund_fee_percent`). A
  method's row has `min_account_days` and `counts.allowed` and `counts.blocked` beside `counts.payments`, and its saves
  take `min_account_days`; `POST /subscriptions/{id}/delete` takes `refund_amount`, with `refund_fingerprint` (the
  `fingerprint` of the quote it was chosen from — required with an amount above 0, and refused once the quote, the rule
  or the fee changed), and the quote (`SubscriptionRefundQuote`) says `reason`, `synced_at`, `fingerprint` and, for each
  of its `orders`, `left` and `worth` (0 when nothing goes back). A payment held after its order closed is in the `held`
  list too. An import's `problems` gains `notes` (always present): what came with a note, `no_join_date` among them. The
  bot texts
  gain `checkout_method_blocked`, `order_deadline`, `payment_held`, `receipt_blocked`, `receipt_order_expired` and
  `service_deleted_refund`.

### For website developers

- **`GET /tutorial` keeps `text` and adds `platforms`**: the devices the bot offers under it, each with its guides —
  steps, install `links`, `import_url` for «اتصال سریع», `featured` — and their media. A file's `url` is
  `GET /tutorial/media/{id}`, public under the store key and served with byte ranges, so `<video>` plays on iPhones too
  — a range open at its end of a file shown inline (a picture, a video, a GIF) is answered 2 MB at a time —; a file only
  the bot holds comes with
  `url: null` and `in_bot_only: true` ([Store API: the shop](Store-API-Shop.md#the-tutorial)).
- **An order carries `pay_until`** (always present): an unpaid order's deadline, `null` for any other, for one nothing
  drops meanwhile, and once its moment passed. Show it with the payment while it is within a day
  ([Store API: buying](Store-API-Buying.md#the-review)).
- **`GET /payment-methods` is the customer's own list**, as the bot's checkout offers it: a way may ask an older
  account, or be kept for a few customers while it is off. Paying with one the customer may not use is a `422` on
  `method_id`, in words of its own naming the way — blocked, switched off, or asking an older account; something free
  is taken whatever the rules say. A receipt from a customer on the method's block list, and one for an order that
  expired, are `422` on `status` with what to do next ([Store API: buying](Store-API-Buying.md#ways-to-pay)).
- **A payment held after its order closed** keeps `held: true` until support settles it, and its customer gets the new
  notice `payment_held` ([Store API: buying](Store-API-Buying.md#a-payment-held-for-support)).

## Version 0.11.0

### Added

- **«💬 باز کردن پیوی» on the report group's customer card** — beside «✉️ ارسال پیام», a button that opens your own
  private chat with the customer in Telegram: by their Telegram username, else by their Telegram id. When Telegram
  refuses the id link — a customer whose privacy settings forbid it, or one Telegram does not know —, the card comes
  without it. Not on your own card, nor for a customer without Telegram
  ([Report group](Telegram-Group.md#a-customers-card)).
- **A start time for every scheduled task** — «زمان‌بندی کارها» now sets, beside how often each task runs, «ساعت شروع»:
  the time of day on the shop's clock its runs are counted from. A task runs at it every day and then every interval
  after it — every 10 minutes from 00:03 is 00:03, 00:13, 00:23… The backup goes at 00:00 by default; the heavier
  tasks start apart — the services' sync, the reminders and the clean-up of ended services at 00:05 (:05, :20, :35,
  :50), the agents' terms at 00:10, the bot updates' clean-up at 00:25, the websites' accounts' at 00:40, the tickets'
  at 00:55, the imports' at 03:00 and the release check at 03:30 —, every other at 00:00. A time is typed as `HH:MM`,
  Persian digits, a bare hour or «،» for the colon too, any space left out. In the panel and in the bot's «⚙️ مدیریت»
  ([Running in production](Running-In-Production.md#the-task-schedule)).
- **The daily report** — a new report group topic, «گزارش روزانه»: once a day, from the hour you set under its switch
  (00:00 by default), the day that ended in figures — income (as the dashboard counts it) against the day before and by
  payment method, sales by kind of order, the five plans and three servers sold most, new customers, buyers and tests,
  the services running and what waits on you; in the main bot's group also what each agent's bot sold. A service given
  free — a prize, a referral's gift, support's free order — is no sale, and a day with nothing sold says «💤 در این روز
  فروشی ثبت نشد.», its income still shown. Like every new topic it is on in every shop, an agent's too; switch it off,
  or set its hour, in «بخش‌های گزارش», in the panel or the bot ([Report group](Telegram-Group.md#the-daily-report)).
- **Discount codes and timed sales for plan categories** — the «پلن‌ها» of a discount code (under «محدودیت‌های
  بیشتر») and of a sale («فروش ویژه»), in the panel and in the bot's «⚙️ مدیریت», now list the shop's categories beside
  its plans. A category ticked covers every plan filed under it when the order is made — a plan moved there later too,
  and one in a category switched off —, and categories and plans ticked together add up; a renewal's or an extra's plan
  is their service's, as before. The lists say it («دسته «ماهانه» و پلن «ویژه»»). Deleting a category takes its plans
  out of the codes and sales held to it ([Discounts](Discounts.md#a-codes-fields)). The website's `GET /sales` lists in
  a sale's `plan_ids` the plans on sale now that it holds for — those it names and its categories' —, `[]` when none
  is, with `category_ids` beside them ([Store API: the shop](Store-API-Shop.md#timed-sales)).

### Changed

- **The main bot's admins no longer change what would hand them the main bot or your seat** — yours alone now, beside
  the webhook secret: the site's address (any change, its path too: every bot's webhook is under it), the main bot's
  token and its username (the link that makes a Telegram account yours opens in that bot), the Bot API's address (any
  change, its path on the same server too: every bot's token goes there), the database, saved or tested, and the
  panels' session settings («طول Session پنل‌ها», «کوکی Session همیشه امن»). Nor do they roll an update back: the
  version before lacks the guards that came since. In the bot those fields show with a «🔒» line and no edit button,
  «🗄 دیتابیس» is not shown to them, and «🧪 بررسی توکن» fills no username in for them; the panels' API tells them
  neither the database's settings nor the webhook secret's hint, and a change asked anyway is refused in the panel's
  words («آدرس سایت را فقط خود مالک عوض می‌کند؛ …»). Still open to them: the mail and SMS settings, the rest of the
  advanced group (the log level, the outgoing timeout, the cron token) and running an update. Since 0.10.4 they had the
  token and the database too ([Managing the shop from the bot](Bot-Management.md#what-an-admin-may-not-do)).
- **«بازگرداندن نسخه قبلی» is no longer offered once the app's files were replaced by hand** since the update — it
  would put an older version back over a newer one —, and is refused if asked ([Upgrading](Upgrading.md)).
- **A bot's webhook address is kept without its secret** (`…/webhooks/telegram/***`), so a backup made from now on
  carries no webhook secret in the clear; the backups made before still do — below, under Upgrading. So an admin
  working a bot's «⚙️ مدیریت», with your seat or an agent's, no longer sees the states kept before a restore by an
  earlier version, and cannot download or restore any file made before 0.11.0 («… دریافت و بازگردانی‌اش فقط با خود
  مالک یا خود نماینده است.»); you, and an agent for their own shop, still can. A whole installation's restore keeps
  each bot's webhook secret as it is now (a bot deleted since comes back with none), so it no longer undoes new
  secrets, and every restore masks the webhook addresses it brings back ([Backups](Backups.md#restoring)).
- **«همه پلن‌ها» unticked with nothing ticked is refused** on a discount code's and a sale's «پلن‌ها» — in the panel,
  and in the bot, whose «✔️ تایید» asks for a category or a plan, or «همه پلن‌ها» —; it was saved as every plan.
- **Scheduled tasks no longer drift**: a run that comes a little late — Cron missed a minute, a task before it took
  long — does not move the next one; a task that missed its moment (Cron stopped, or its start moved to a time already
  past today) runs once at the next tick. At a daylight-saving change the schedule follows the shop's clock: a time the
  clock skips in spring runs once, at the first minute after it, and in the hour a fall-back repeats a task every hour
  or more often keeps running, while a daily one runs once. Keep the nightly draw's and the daily report's intervals at
  an hour or less, or no run may fall between their hour and midnight.
- Tools of your own that write through the panels' API send the new fields, since each of these is saved whole: every
  task's `<task>_start` (a missing one is refused) and `daily_report_minutes` in `PUT /schedule`, whose tasks gain
  `start` (`ScheduleStart`); `report_daily` and `daily_report_hour` in `PUT /bot/settings/reports`; and a discount
  code's and a sale's `category_ids` — a form sent without it takes its categories away; both lists sent empty is a
  `422` under `plan_ids`, every plan is null. Their rows gain `categories`, and the report group's topics
  (`ReportTopicKey`) `daily`.

### Fixed

- **An order whose online payment has money in at its gateway, not settled yet, no longer expires** — a part paid, a
  receipt in the gateway's review, confirmations awaited —, not by a discount code's hold nor by the unpaid limit:
  settled, it is delivered. It was cancelled, the code given back, and the money went to the wallet later with nothing
  delivered. Still unsettled past the review hours, it is held for you as before.
- **AqayePardakht verified a payment opened on its live gateway against the sandbox** once the method's pin was
  switched to `sandbox` (and the other way round): such a payment now waits until the pin is switched back, and is
  closed after its late hours.
- **Zarinpal, AqayePardakht and AbanGateway showed again a page opened in the other mode** after «حالت آزمایشی», the
  pin or the key (test or live) was switched; a new page opens.
- **A free plan could not be taken in the bot** when a card-to-card method with all its cards off came first among the
  ways to pay (or the wallet was off): «🎁 دریافت رایگان» drew the same checkout again at every tap. It now goes through
  a way to pay that takes it.
- **The mini app priced a typed extra («مقدار دلخواه») that is also one of the offered amounts** at the unit price, not
  at that amount's own, so every «پرداخت» was refused as repriced (and extra devices were ordered without the price
  check). It is priced as the shop prices it, and taken even outside the typed amount's bounds, as the shop takes it.
- **An apostrophe in a wallet line's description broke «👛 کیف پول»** on the report group's customer card.
- **A name could turn its line around in the report group**: a customer's or an agent's name with Unicode direction
  controls in it moved the figures after it. Every report drops them now.
- **A timed sale none of whose plans is on sale now showed its banner in the mini app**, leading to the plans to buy,
  where nothing was discounted. On purchases alone it shows none now; one on renewals or extras too leads to «سرویس‌های
  من», its words naming no purchase («روی تمدید، برای برخی پلن‌ها»). A sale held to some plans reads «روی برخی پلن‌ها».

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do. The update gives discount codes and sales a column
  for the categories they name — every one before names none, so it holds as it did. The daily report starts in every
  shop with a connected group: its first report comes at the first run after the update, for the day before. The tasks
  move onto clock times — the backup goes at 00:00 shop time —, and every task whose moment came since its last run
  runs once at the first tick.
- **Make new webhook secrets if anyone else could reach your earlier backups** — an admin of the main bot, or anyone
  else in your report group, among them. The update takes the secret out of the webhook addresses the shop kept, but a
  backup made before — downloaded, kept from a restore, or sent to a report group — still holds the main bot's and
  every agent's. Make the main bot's new secret: in the panel «تنظیمات پنل › ربات تلگرام», «تنظیمات پیشرفته», «رمز
  Webhook» › «تولید رمز تازه» › «ذخیره»; in the bot, from your linked account, «🧰 تنظیمات پنل» › «🤖 ربات تلگرام» › «✏️ رمز Webhook» › «🎲 ساختن رمز تازه» › «💾 ذخیره».
  Then take the webhooks off and register them again — «برداشتن Webhook», then «ثبت Webhook» in «دریافت پیام‌ها» (the
  bot's «🛰 دریافت پیام‌ها», «⛓ برداشتن Webhook», «🔗 ثبت Webhook»): that now gives every agent's bot a new secret too
  — one that is off, at its next registration —, and puts the main bot's in place. While the webhooks are off the bots
  get no messages; Telegram keeps them and delivers them once the webhooks are registered again.

## Version 0.10.4

### Added

- **The bot's state on the management's home** — «🟢 ربات روشن است» or «🔴 ربات خاموش است», with «⏸ خاموش کردن ربات»
  (asked first) or «▶️ روشن کردن ربات» beside **«⚡️ کلیدهای اصلی»**: the switches turned on and off most, on one screen
  by section — the bot, the phone and channels rules, tests, extras, custom services, links, transfers, the reward
  programs, reminders and the removal of ended services, the website and the mini app —, each a tap, the ones that hold
  customers back asked first. It is in «⚙️ تنظیمات» too ([Managing the shop from the bot](Bot-Management.md#settings)).

### Changed

- **Every bot admin manages the shop from the bot with the owner's access** — in the main bot's «⚙️ مدیریت»
  (`/admin`), each customer you made an admin now has every section, the shop switcher and any shop, the panel's
  settings (the bot's token and the database among them), the backups and their restore, and the update; in an agent's
  bot, its admins have the agent's while the agency stands. No switch and no grants: the role is the switch, and taking
  it away (or a ban) ends it at their next message. Their decisions keep their own name, and they decide nothing about
  their own account, in whichever shop they work — their wallet, a payment or order of theirs, their own discount or
  «همکار» group, their service, their agency request or their agency itself: another admin does. Your linked Telegram
  accounts («👑 حساب تلگرام مالک») stay yours alone — nobody but you bans one or changes its role either —, your login
  reads «پشتیبانی» to them, the Bot API's address and the main bot's webhook secret are yours alone, and the panel's
  login changes in the panel alone; an agent's own account in their bot is banned by the agent or you alone. The
  website's «مدیران سایت» and its grants, and the report group, are as they were
  ([Managing the shop from the bot](Bot-Management.md#what-an-admin-may-not-do)).
- **A new panel login takes the admin role from every linked Telegram account** — a role you set by hand too, since an
  admin of the main bot has your access in the bot — as it lets them go; link yours again afterwards
  ([Managing the shop from the bot](Bot-Management.md#your-own-telegram-account)).
- **A whole installation's restore leaves your linked Telegram accounts as they are** — who is you in the bot, and the
  admin role of each of those accounts, stay as they were just before it; and an import from another bot never bans an
  account linked as you nor changes its role ([Backups](Backups.md#watch-out-for)).
- **«تنظیمات ربات › مدیران ربات» has nothing to set** — its switch and grants are gone, in both panels: the card explains
  what the bot's admins can do and links to them ([Bot settings](Bot-Settings.md#the-bots-admins)). In the bot,
  «⚙️ تنظیمات › 🛡 مدیران ربات» lists the shop's admins, searchable, and «➕ افزودن مدیر ربات» makes one by their
  number, Telegram id or username, asked first. Making an admin — there, on a customer's page in the bot or on the
  report group's card — now says what the role hands over, its yes red; the panel's «مدیر ربات کردن» and the «مدیر» mark
  beside an admin's name say it too.

### Upgrading

- **Look at who your bot admins are before you update** — «کاربران», «نقش › مدیران ربات», in your shop and each agent's:
  after the update every one of them has your access in the main bot's «⚙️ مدیریت» (an agent's, in their bot), whatever
  «کار مدیران از ربات» and the grants said. Take the role from anyone who should not have it. Then update from
  «تنظیمات پنل › به‌روزرسانی»: nothing else to do.

## Version 0.10.3

### Added

- **«درخواست تمدید نمایندگی»** — an agent whose agency has an end asks for it to be moved on: «🔄 درخواست تمدید
  نمایندگی» in the main bot's «🤝 نمایندگی» (and under the warning before their agency ends, and under the message that
  their bot stopped selling for it), and on «حساب نمایندگی» in their panel and in their own bot's «⚙️ مدیریت». One waits
  at a time. You decide it in «فروش › نمایندگان › درخواست‌ها» — approved with the program's «مدت نمایندگی» on from
  their end (from now once it passed), an end of your own (never earlier than an end still ahead), or none at all —, in
  the bot's «⚙️ مدیریت › نمایندگان», or in the report group's «نمایندگی», whose «تایید» gives the program's term at
  once; «رد» takes an optional note. The agent is told, and a bot stopped for its end sells again; ending an agency
  closes the request still waiting ([Agency](Agency.md#renewing-an-agency)).

### Changed

- **Your «کاهش موجودی» may take a customer's wallet below zero** — a debt they see as «بدهی», which their next top-ups
  pay off first; they cannot pay with the wallet until it covers the price. A debt of 1,000,000,000 Toman at most. The
  amount it leaves shows before you confirm, and in the report group a debit that leaves a debt asks «✅ تایید» first.
  An agent's shop does the same for its customers ([Customers](Customers.md#the-wallet)).
- **«تمدید خودکار» short of money says how much to top up** — the debt included: the notice's new `%missing%`; a
  wording of your own without it still goes.
- **The warning before an agency ends and the message that its bot stopped selling** point the agent at «درخواست تمدید
  نمایندگی» instead of support, and so do their panel's and their bot's dashboards; a wording of your own is kept.
- **«ایموجی پرمیوم متن‌ها» lists the emoji your texts use** — every emoji the bot's texts carry, the default wordings and
  yours alike (and the start menu's buttons while it is «دکمه‌های شیشه‌ای»), the most used first, each with how many
  texts it is in. Pick a premium emoji for any of them and it is swapped in every text; change it or take it off the same
  way. An emoji no text carries yet can still be given one with «ایموجی دیگر». A sign that is no emoji (━, ★, ✓) is not
  listed and can no longer be given a premium emoji — Telegram wants an emoji there —; one given one before stays. In both panels and in the bot's «💎
  ایموجی پرمیوم متن‌ها» ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md#premium-emoji-in-every-text)).

### Fixed

- **An emoji with a half-space typed right after it** («✅‌ثبت») is drawn premium too; before, that one stayed plain.
- **A free plan's «تمدید خودکار» renews whatever the wallet owes**; a wallet in debt (an ended agency's, an imported
  debtor's) took it for one short of money.
- **What a wallet payment says is missing** counts the wallet's debt: topping up that much is enough.
- **A debt in a message reads «… تومان بدهی»**, never with a bare minus — a manual order's refusal, a refund's, the
  wheel's, the report group's, the bot's agents list.

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do. The update gives the agency requests two columns —
  what a request asks for, and the end a renewal gave —, every request before it one to become an agent; the emoji you
  swapped in 0.10.2 stay as they are.

## Version 0.10.2

### Added

- **«ایموجی پرمیوم متن‌ها»** — give a plain emoji a premium one (❤️ your own premium heart) and every text the bot sends
  draws it premium, the default wordings and yours alike, with no text to edit. Only the shop's own words change — never
  a name, a link or what a customer typed, nor code, a link's words or a date —; a premium emoji a text carries itself
  wins, and a notice stays plain. A button's leading emoji becomes its icon, an inline menu's buttons' too where they have
  none of their own (a keyboard under the text field keeps its labels: a tap there sends the words, which a customer
  could as well type). It turns on once the bot is found able — the account
  that made it in `@BotFather` has Telegram Premium —, which «بررسی دوباره» finds out with a short test message to your
  linked Telegram account (an agent's, from their own bot), deleted at once. Up to 100 emoji, from the bot's own premium
  emoji; the texts' and keyboards' previews show them. The first card of «متن‌های ربات» in both panels, and «💎 ایموجی
  پرمیوم متن‌ها» in the bot's «📝 متن‌های ربات»
  ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md#premium-emoji-in-every-text)).

### Changed

- **A message Telegram refuses while it carries premium emoji is sent again plain**, whatever the reason, so a customer
  never loses one to an emoji; only a refusal over the emoji themselves says the bot may not send them.
- **The bot learns whether it may send premium emoji from what Telegram keeps** of the messages it sends with them: kept
  in any, to a customer or a group, it may; dropped from a new message in a private chat, messages go plain for ten
  minutes before they are tried again. A lapsed or renewed Premium is noticed without `/emoji`.
- **The keyboard editor's preview** shows the icons «ایموجی پرمیوم متن‌ها» gives an inline menu's buttons, and the
  greeting with its premium emoji.

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do, and the database does not change — the list is a
  setting of each shop's. «ایموجی پرمیوم متن‌ها» stays off until you turn it on.

## Version 0.10.1

### Added

- **A search in the bot's management** — «🔎 جستجو» on its home finds a customer, an order, a payment or a service by one
  value: a number or «#number», a `@username`, a phone number, a service's link or name; each found a tap from its page
  ([Managing the shop from the bot](Bot-Management.md#the-search)).
- **«🔎 جستجوی تنظیمات» in the bot** (the owner's and an agent's, first on «⚙️ تنظیمات») — any setting the panel has,
  found by a word or two of its name, in Persian or English however typed, and opened straight: a value asked at once, a
  choice offered, a switch shown on its card. It reads the panel's own settings index, so whatever the panel sets is
  found; what only the panel sets — its own username and password, its light or dark look — is found too, with why
  ([Managing the shop from the bot](Bot-Management.md#the-settings-search)).
- **The receipt queue** — «▶️ بررسی رسیدها یکی‌یکی» on the receipts waiting for review: «✅ تایید و تحویل، بعدی»
  approves one and opens the next, a rejection moves on the same way, «⏭ رسید بعدی» skips one — it comes round again at
  the end —, and a delivery that fails stays on its payment, its retry right there
  ([Managing the shop from the bot](Bot-Management.md#sales)).
- **Ready answers to a ticket** — «⏳ در حال بررسی», «✅ برطرف شد» and «📸 توضیح بیشتر», sent at a tap from the
  answer's question, their words shown in full first.
- **More orders for the bot's lists**, as the panel's columns have them: the services by the oldest, ending soonest or
  latest, used most or least; the agents by joining, balance, their bot's traffic or sales, each both ways; the agency
  requests oldest first; the referrers, invitees and commissions either way.
- **Copy buttons** for what you paste elsewhere: a service's link, a discount or gift code and a batch's unused codes, a
  card number, a channel's link, the report group's connect message, a server's panel address, the website's API address
  and key, the mini app's address, and the deposit approval's webhook address, key and Rikhtam address.

### Changed

- **The bot's management reads like one app** («⚙️ مدیریت»): every screen laid out the same way — its title and where it
  is, a summary card of its key facts, its sections, help folded away under «❔», a state said with the same chips
  everywhere —, a fact said once, in the card or on a button. Buttons are coloured by what they do, where the Telegram
  app draws colours: green confirms, saves, creates or turns on; red deletes, turns off, rejects or disconnects; blue is
  the screen's one main action. One row to move around ends every screen, «⬅️ بازگشت» · «🏠 خانه» («🏠 مدیریت» before),
  with «🔄 تازه‌سازی» where the figures move. A button of an older window opens the home, saying so
  ([Managing the shop from the bot](Bot-Management.md#how-the-screens-read)).
  - **The home**: today's figures in a card, and a button straight to each queue that has something waiting — receipts,
    stuck orders, tickets, reviews, held payments, servers in error —, opening its list as it was counted.
  - **Lists** say how many first and what narrows them; their rows are their buttons — a state's chip, the name, the key
    figure —; the pages' middle button says which page it is.
  - **Settings cards** list every field with its value; a switch's button says the state a tap sets («▶️ روشن کردن «…»»,
    «⏸ خاموش کردن «…»»), any other field's «✏️ …»; a long card is split into the panel's parts. A question says the
    value now, an example and the limits, and offers «🗑 خالی کردن» and «↩️ پیش‌فرض» where they apply; «✖️ انصراف» is
    the one way out of every question, confirmation and form.
  - **Making something new** in the discounts and rewards goes step by step — «گام ۳ از ۹» with a bar, «⬅️ گام قبل»,
    «⏭ رد شدن» or «⏭ همین بماند» — to a review card with «✏️» for each field, a refused one marked «⚠️», before
    «✔️ ساختن»; editing opens on that card, «💾 ذخیره» once something changed. The mass gift likewise («گام ۱ از ۴», a
    review before «✔️ شروع هدیه»); the owner's forms — a server, a payment method, a card, days and traffic for a
    server's services, an agency level — sum up on a card before their one save.
  - **A manual order** («➕ افزودن سفارش») takes four steps — the kind, the plan or your own numbers, the server (picked
    for you where there is one), the payment and its amount — then one card: the amount, the wallet's balance after or
    how much it lacks, and the service's username and a note set there rather than asked field by field.
  - **Every area** follows: a customer's page is one card with «📇 حساب», its actions grouped, a ban and a role taken
    away last, in red, a wallet change showing the balance after; a service's traffic and time as bars; the payment
    methods' list with how each settles and the deposit approval's state, the approval's steps folded; the plans, the
    servers, the agents and the channels as rows with their state; the texts as a short list of groups; «⌨️ کیبوردها» a
    list of the keyboards, a button's colours each shown as itself; the wheel's chance of winning on a spin and of each
    prize; a program switched off saying so on its list, with «▶️ روشن کردن «…»» a tap away; the dashboard's system
    section only when something needs fixing, with the button that fixes it.
- **Each section of the management is reached from one place**: «🤖 تنظیمات ربات» holds the bot's own cards alone, and a
  feature's settings live with it — the channels and the report group in «🤖 ربات», the referral rules in «🔗
  زیرمجموعه‌گیری», the test accounts', custom services', discount codes', gift codes', cashback's, wheel's and draw's on
  their own screens, the deposit approval with the payment methods, «🛡 مدیران ربات» in «⚙️ تنظیمات». Some labels moved
  with them: «🔔 بخش‌های گزارش» is «🧵 بخش‌های گزارش», renewal's «⏱ تمدید خودکار» «🔂 تمدید خودکار», and the panel
  settings' «📡 دریافت پیام‌ها», «🛠 پیشرفته» and «🔀 انتقال از ربات دیگر» are «🛰 دریافت پیام‌ها», «🔧 پیشرفته» and
  «🚚 انتقال از ربات دیگر».
- **A broadcast asks once more before it goes**: the draft card's «✅ ارسال به n نفر» says what goes, to whom and whether
  it is pinned, and «✔️ بله، ارسال شود» starts it — in the bot's management and with `/broadcast` alike
  ([Broadcasts](Broadcasts.md)).

### Fixed

- **The bot admins' grants were hidden in the bot while «کار مدیران از ربات» was off**: «➕ کارهای بیشتر» shows and sets
  them whatever its state, as the panel does, ready for when it is turned on
  ([Managing the shop from the bot](Bot-Management.md#the-shops-admins)).
- **An order made by hand in an agent's shop said nothing of the agent's traffic**: its summary now says how much the
  service takes from the bot's traffic and what is left.
- **A server's screens acted on another server**: the inbounds' «for sale» and sync buttons, and the moves' clean-up and
  «forget» of leftover clients, worked on the server whose page was opened last, rather than the one on screen; and a
  connection test's result showed on the next server's card too.
- **An old management window could act on what had changed since**: a receipt rejected meanwhile could still be approved
  from a window opened before, and «✔️ اعمال تغییر» of a bulk price change applied the chat's latest preview rather than
  the one it sat under. Both now check first and show what is current.
- **The wheel's chances counted a free service whose plan was deleted**: the panel's list and the bot gave it a share,
  though the wheel never lands on it; its share now goes to the other slices, as the draw does.
- **«🛰 دریافت پیام‌ها» in the bot never offered «🔗 ثبت Webhook» in the main shop**: it read the shop's address as empty
  and always warned that it was not https.
- **In the bot's «انتقال از ربات دیگر», a section turned off and on again failed** instead of giving back the switch
  that depends on it; and the main bot's card now says when a save reaches the bot (webhook, polling or offline), as it
  was meant to.

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do, and the database does not change. A management window
  open from before keeps working; a button whose screen has moved opens the home, saying so. What «🤖 تنظیمات ربات»
  used to list besides the bot's own cards is now with its feature, and «🔎 جستجوی تنظیمات» finds it.
- **Colours and copy buttons are Telegram's**: an older Telegram app shows every button plain and copies nothing at a tap
  — the value is still on the card.

## Version 0.10.0

### Added

- **The shop managed from its bot** («⚙️ مدیریت» under the menu, or `/admin`) — the whole panel in the bot's private
  chat, as the bot's own menus, with no web page: the dashboard; tickets and reviews; payments with their receipts, one
  after another or rejected in bulk; orders; customers — their wallet, groups, website account, a message, an order made
  by hand —; services, extended, moved, handed on or deleted; referrals and the bank texts; plans with their whole form
  and bulk prices, categories, customer groups, test accounts, custom services and payment methods; the discounts and
  rewards; broadcasts (composed from there too), mass gifts, the bot's texts (rewritten by sending them as they should
  read), keyboards, channels, the report group and every card of «تنظیمات ربات»; the servers — added through their
  connector's own form and tested —, their grants and moves, and the agency; the website, the mini app and the panel's
  own settings. Every screen reads, and every change goes through, the panel's own API: the same rules, refusals and
  notices to customers, and a log line for each change from the bot
  ([Managing the shop from the bot](Bot-Management.md)).
  - **Who manages**: you, from your own Telegram account linked in «تنظیمات پنل › ورود به پنل», card «مدیریت از ربات» —
    a link that works once, for 10 minutes, up to five accounts —, every section in any shop («🏪 فروشگاه» switches
    it); an agent, in their own bot, their panel's sections and «💼 حساب نمایندگی», their account with the main bot; and
    the shop's admins while «تنظیمات ربات › مدیران ربات» lets them in — the daily work, and the grants it gives, the
    website's «مدیران سایت» list with switches of its own, all off by default. Whoever manages passes the bot's off
    switch, phone and channels. No admin decides about their own account, nor touches an admin's or an agent's.
  - **Your accounts stay yours**: «ساخت لینک» asks the panel's password first — a wrong one counts as a failed sign-in
    —, so a panel session alone links no account; and changing the panel's username or password, or recovering it with
    the key, lets every linked account go, with the admin roles their links gave, and ends a link not opened yet.
  - **How it reads**: one message is the window, changed in place, every screen with «⬅️ بازگشت» and «🏠 مدیریت»;
    lists of 8 a page with the panel's tabs, a search and pages; a value asked as a question — its answer deleted once
    read, so a token or a password does not stay in the chat —, amounts as they are said («۵۰ هزار تومان»), a refused
    answer asking the question again with the reason; a menu button leaves a question rather than answering it; longer
    forms field by field with a summary to edit before one save; what cannot be undone asked first, in the panel's
    words, and a decision that may carry a note offered «✍️ با توضیح» or «⏭ بدون توضیح»; a switch's button sets the
    value it shows, so a second tap changes nothing; two taps at once run one after the other.
  - **Not from the bot**: the panel's username and password, and a file larger than Telegram carries (20 MB to the bot,
    50 MB from it) — a larger backup or import goes through the panel.
- **«مدیران ربات»** in «تنظیمات ربات» (both panels): whether the shop's admins manage it from the bot, and what beyond
  the daily work; and **«مدیریت از ربات»** in «تنظیمات پنل › ورود به پنل» (the owner's): the Telegram accounts linked,
  a new link, an account let go ([Bot settings](Bot-Settings.md#the-bots-admins),
  [Panel settings](Panel-Settings.md#the-panels-login)).
- **A bulk price change applies exactly what its preview showed** («تغییر گروهی قیمت»): a plan whose prices moved since
  the preview — another change meanwhile, or the same one applied twice — refuses the whole change, naming the plan, and
  the preview is to be made again ([Plans](Plans.md#changing-several-prices-at-once)). Its API takes the preview back as
  `previewed`.
- **MirzaBot, a second bot to move from** («انتقال از ربات دیگر», «تنظیمات پنل», the owner's, in the main shop) — the
  bot Faoxima grew out of, any version from its old 5.x line to 0.9.3 and later, brought over as Faoxima is: read once,
  reviewed before anything is written, with nothing changed on the VPN panels or in the old bot and nobody told
  ([Importing from another bot](Importing.md)).
  - **From its own backup, or its database**: the `backup_<date>.sql` MirzaBot sends its report group every 5 hours, in
    the topic «🤖 بکاپ ربات» — or an export of its database, or a read-only connection to it. A MirzaBot before 0.1.6
    sent its backup as a zip behind a password: open it first, and upload the `.sql` inside.
  - **What comes**: its customers with their wallet balances (a debt as a debt, «موجودی منتقل‌شده از MirzaBot»), bans,
    mobile numbers — and the excuse its admin gave some from giving one —, own discounts and referrers, and whether they
    bought there (any purchase but a free test: no newcomer here); its two agent levels as the groups «نماینده عادی» and
    «نماینده پیشرفته», paying agent prices; its full admins, if you choose; their services on its Marzban, PasarGuard,
    3X-UI and Rebecca panels, as they stand — a 3X-UI or Rebecca panel added from the API token or key MirzaBot keeps, a
    service the customer built coming without a plan —; its products as plans in their categories — an agents'
    product paired with its customers' twin as that plan's agent price, one hidden from some panels sold on the others,
    one it marked «ناموجود» switched off —; its discount codes, a percent off a purchase, a renewal or both, with their uses, uses each and end
    (one it could never take switched off); its gift codes with the uses they have left; its required channels, and its
    bank cards, switched off.
  - **What stays behind**, counted in the review: the payment history, tickets, resellers' bots and their customers'
    wallets, hand-sold configs, services on panels the shop has no connector for (Marzneshin, Hiddify, WGDashboard and
    the rest), the panels' own prices for extras, the products' newcomers-only and traffic-reset options, the codes'
    history of uses (a limit for each customer counts afresh), and the bot's settings and texts. And the
    warnings worth reading first: every advanced agent bought on credit there, below zero, which the shop does not do; a
    3X-UI panel an older MirzaBot (before 0.1.9) reached by its admin's login, the way of a panel before v3, whose
    services do not come; products it marked sold out; services that found no plan; the bot's own payments still
    waiting for approval; customers it excused from the required channels, or showed no card-to-card; panels it showed
    to one audience alone, or hid from some customers; and more.
  - **Its card in «ربات قبلی»** says which versions are read, where its backup is and which panels' services come, and
    the upload tab says where to download its backup.
- **Rebecca, a fifth VPN panel** («Rebecca» in «افزودن سرور», version 1.0 and later — Marzban's descendant, rewritten in
  Go) — reached through an admin's API key, the whole `rk_…` key made in its «حساب من ← کلیدهای API», the one way in:
  no password is typed. Give a full access or sudo admin's key; another admin sees only its own users (its server is
  then read service by service), and one not full access needs the permissions to make, delete, reset and revoke its
  users, make them on hold, and give unlimited traffic, unlimited time and IP limits — a refusal says which. **Its
  services are what a plan sells**: a Rebecca user belongs to one service, so a plan on a Rebecca server picks one, and a
  service without an active host takes no user. The plan's devices are its IP limit, and «کاربر اضافه» is sold on it;
  «تغییر لینک» revokes the link; a term from the first connection is its *on hold*, cleared whenever it is replaced; its
  status shows CPU, RAM, disk and uptime and Xray's state. A link a customer claims is a subscription link, or a VLESS or
  VMess config — a Trojan or Shadowsocks one is found by no one. An admin whose traffic mode is «حجم ساخته‌شده» with
  its users' traffic hidden sees every usage as zero: give the key of one who sees it
  ([Servers](Servers.md#the-connectors)).
- **Rebecca panels come in «انتقال از ربات دیگر»** too: the services on a Faoxima's or MirzaBot's Rebecca panels come,
  the panel added as a new server from the `rk_…` key the old bot kept, each service read on its own for the device
  limit Rebecca's user list leaves out ([Importing from another bot](Importing.md#the-panels)).
- **Remnawave, a sixth VPN panel** («Remnawave» in «افزودن سرور», version 2.1 and later, 3.x included) — reached through
  an API token made in its *Remnawave Settings → API Tokens* (with `users:*`, `internal-squads:read` and `system:read`;
  `*` works too, but opens the whole panel), the one way in: no password is typed. **Through its HTTPS reverse proxy**:
  Remnawave answers nothing else, so give the panel's https domain. Its own port over plain http works only on the
  shop's own host or its private network, where the shop adds what such a proxy would; across the internet the token
  and customers' data would travel unencrypted, so the shop adds nothing there. A panel behind an auth portal (Caddy's or TinyAuth) takes the portal's key as «کلید دروازه», under «تنظیمات پیشرفته».
  **Its internal squads are what a plan sells**, several together; a squad with no inbound cannot be sold. It has no
  term from the first connection — a service's time runs from the sale. **A plan's devices are its HWID device
  limit**, and «کاربر اضافه» is sold on it: held while «HWID Device Limit» is on in the panel's subscription settings,
  counting the apps that send a device id (Happ, v2RayTun and a few more). «تغییر لینک» revokes the subscription; a link a customer claims is a
  subscription link, or a VLESS, Trojan or Shadowsocks config; its status shows RAM and uptime
  ([Servers](Servers.md#the-connectors)).
- **Faoxima's Remnawave panels come in «انتقال از ربات دیگر»** too: their services come, the panel added as a new
  server from the API token Faoxima kept; one behind an auth portal is added in «سرورها» with its gate key, and chosen
  ([Importing from another bot](Importing.md#the-panels)).
- **Bluepal** («افزودن روش پرداخت» › «بلو پال», in both panels) — online payment with any Iranian bank card: the customer
  goes from Bluepal's page to the bank's and comes back to a page of what came of it
  ([Payment methods](Payment-Methods.md#bluepal)). Its settings are the gateway's merchant id and API key from Bluepal's
  dashboard (the key kept encrypted); there is nothing to paste back there. The shop believes only Bluepal's verify, and
  a payment verified for another amount is held for you. The gateway's sandbox key moves no money, but a payment there
  still delivers its order.
- **Rialit** («افزودن روش پرداخت» › «ریالیت») — online payment on Rialit's page, 50,000 to 10,000,000 Toman a payment
  ([Payment methods](Payment-Methods.md#rialit)). Its one setting is your API key (kept encrypted). **The shop
  registers its own webhook address with Rialit** when the method is saved, where the account has none (Rialit tells the
  account's owner on Telegram and by email); Rialit keeps one address an account, so another site's is never
  overwritten by itself — the method's dialog («وب‌هوک ریالیت») and its screen in the bot («🔗 وب‌هوک ریالیت») say where
  the webhooks go and offer to register the shop's address, to replace another one (asked first) or to try again, with
  the address to paste in Rialit's Webhook tab by hand meanwhile. In the dashboard you choose whether the customer pays
  Rialit's fee — the bot and the website then show the sum with the fee apart, and the order is still paid at its own
  price. Rialit's webhook is not signed, so the shop never believes it: it only makes the
  shop ask Rialit about an unpaid payment of its own, a few times a minute at most. A payment Rialit approves late is
  settled all the same. Rialit knows its payers by Telegram: a customer with no Telegram account (signed in to the
  website by SMS) is not offered it, and picks another method. The driver follows Rialit's own OpenAPI description, which is open only to its
  merchants — pay a small order with it before switching it on.
- **Rikhtam's crypto payments** («افزودن روش پرداخت» › «ریختم (ارز دیجیتال)») — the customer pays on Rikhtam's page in
  Gram, Tether on TON or on TRON, or TRX, straight to your own wallet, and the order is delivered once Rikhtam sees it on
  its chain ([Payment methods](Payment-Methods.md#rikhtams-crypto-payments)). Its settings are the Rikhtam gateway's
  «کلید امنیتی» (kept encrypted) and the coin — or the customer's pick on the page. The invoice is asked in Toman, and
  Rikhtam prices the coin; a transfer short of it, or late, is never confirmed by itself.
- **Rikhtam in «تایید خودکار واریز»** — a second way your bank's deposits reach the shop, beside ForApp: Rikhtam's app
  reads the bank's SMS on your phone and Rikhtam reports each deposit ([Payment methods](Payment-Methods.md#through-rikhtam)).
  - **Connecting**: paste the Rikhtam gateway's «کلید امنیتی» in the card «اتصال ریختم» and press «اتصال»; the shop
    registers its own address with Rikhtam — nothing to paste back there — and switches the automatic approval on. The
    shop's address must begin with `https://`, on the domain the gateway was made for, and a key another shop of the
    same site has connected is refused (a Rikhtam gateway sends to one address: each shop needs its own); a refusal says
    which. «ثبت دوباره آدرس» registers it again after a move — a refusal says why —, «تعویض کلید» takes the gateway's new
    key while connected and registers the address with it, and «قطع اتصال» forgets the key; the bot's management has the
    same («🔁 ثبت دوباره آدرس در ریختم», «🔑 تعویض کلید ریختم», «✂️ قطع اتصال ریختم»).
  - **Matching**: a deposit approves the one open card payment asking its sum, as an SMS does; one that pays none or
    several is handed back to Rikhtam, which offers it to the account's next gateway. Rikhtam's health test is answered,
    and a wrong key refused. With ForApp beside it, a transfer both report approves its payment once: the second word
    only confirms it — never another payment that asks the same sum since — and support hears nothing of it.
  - **Attaching by hand** a deposit that matched nothing — a sum the customer rounded —: from Rikhtam's app by the
    payment's number, or from the payment's review, «پیوست واریز ریختم» (in the bot's management «📎 پیوست واریز ریختم»):
    the deposits of the last 20 days no payment took, the closest sum first, one short of the order's own price marked
    («کمتر از مبلغ سفارش», «⚠️») and never attached. It approves the payment when the deposit covers the order's own price,
    even while the automatic approval is off; a payment you or the review window approved already it only confirms, as a
    deposit of that sum would by itself — nothing is delivered twice; only a payment another deposit paid refuses it.
    Should Rikhtam's answer be lost after the shop did approve the payment, the notice says so, and the screen reads the
    payment again.
  - Rikhtam confirms no card payment under 10,000 Toman, and charges a fee for every deposit it confirms.
  - The ForApp card's last message and last test count ForApp's alone.

### Changed

- **An owner's link makes the Telegram account that opens it the bot's admin**, as an agent is in their own bot: the
  report group's buttons answer it. The link works while the main bot is switched off, or asks for the phone or the
  channels. Letting the account go — or a sixth account linked, which ends the oldest one's link — takes back the role
  the link gave; an account that was the bot's admin before keeps it.
- **Whoever manages the shop passes the bot's conditions** — its off switch, the phone, the channels —: the bot's admins
  as before, and now the owner's linked accounts and an agent in their own bot even without the admin role.
- **A ticket answered from the bot's management** shows where it was written as «مدیریت ربات» in the panels and «از
  مدیریت ربات» in the report group; the customer reads «🎧 پشتیبانی», as always
  ([Support tickets](Support-Tickets.md#a-tickets-page)).
- **`/broadcast` and `/emoji`** answer whoever manages the shop from the bot, as well as the bot's admins.
- **The wrong bot picked is named**: Faoxima's and MirzaBot's databases look much alike, and the data of one imported
  as the other's now fails saying whose it is — «این داده‌های … است، نه …؛ …» —: start again with «انتقال تازه»,
  picking that bot. Before, it said the tables it looked for were not found
  ([Importing from another bot](Importing.md#when-it-is-refused-or-fails)).
- **A backup zip behind a password** is refused as that — «این فایل zip رمز دارد؛ …» —, with what to do: open it with
  its password and upload the `.sql` inside, or export the database from phpMyAdmin. Before, it was refused as no
  database backup at all.
- **Marzban: a service switched back on is judged at once** — limited or expired when its traffic or time is over —,
  where it had a few seconds' access until the panel's next review.
- **Marzban: the quota is once a term.** Every change of a service sets the user's traffic reset to none, so a user
  taken over from the panel with a reset of its own (each day, week or month) no longer gets its quota back every
  period; Rebecca's and PasarGuard's services likewise.
- **Marzban's card says more** («افزودن سرور»): prefer a sudo admin made in the panel's database to the `SUDO_USERNAME`
  of its `.env` file, and a failed sign-in is reported to the panel's Telegram admins with the password that was sent
  — `NOTIFY_LOGIN=false` silences every report ([Servers](Servers.md#the-connectors)).
- **PasarGuard's card says more**: an admin limited to its own users — not sudo before 5.0, a role such as *operator*
  from 5.0 — finds none of the services other admins hold, an import's among them: give one that sees every user; and
  signed in with a username and password, every sign-in of the shop's is reported to the panel's Telegram or Discord
  admins, a failed one with the password that was sent — an API key's calls are not. The key's hint suggests one
  without an expiry or a request cap ([Servers](Servers.md#the-connectors)).
- **PasarGuard's refusals say what to change on the panel**: a permission the admin's role lacks (naming those the
  shop needs), an admin out of traffic, a role that makes users from templates only, a role's limits on traffic, term
  or user count, a role's demand of an on-hold timeout or a HWID limit, a group gone; and a refused API key names every
  cause — unknown, expired, revoked, out of its *Max Requests*, or of an admin switched off. Before, with an API key
  every such refusal read as the key lacking a permission. An admin out of traffic whose role blocks all its access
  («Admin is limited — all access blocked») now puts the whole server out of use: recorded on the server, reported as
  not answering, and left alone a while, as a panel out of reach is; one whose role blocks only its writes is still
  refused call by call ([Servers](Servers.md#the-connectors)).
- **A dropped connection can carry its connector's hint**: a request Remnawave drops — it answers only what comes
  through an HTTPS reverse proxy — is said as nothing having answered, with what to give as «آدرس پنل».

### Fixed

- **A customer of the old bot itself counted as a reseller bot's** (Faoxima, and MirzaBot alike): the old bot marks a
  customer with the reseller bot they last opened and never clears it, so one who had merely opened a reseller bot —
  though they had a wallet in the old bot, an agent's level, an admin's role, a reseller bot of their own or purchases
  in the bot itself — was left out with their wallet and services unless «مشتری‌های ربات‌های نماینده» was on. Now only
  a reseller bot's own customers, whom nothing ties to the bot itself, are kept apart; their wallets, which the reseller
  bots keep in their own files and not in the database, never come, and the review counts them under «آنچه منتقل
  نمی‌شود» ([Importing from another bot](Importing.md#customers)). An import that left such customers out brings them,
  with their wallets and services, when it is run again.
- **An imported service took another panel's plan** (Faoxima, and MirzaBot alike): a service was given the plan of its
  product's name wherever that product was sold, so where the old bot sold a product of the same name on each panel —
  as it often does —, a service on one panel came with the plan of another, renewed at that plan's price. Now it is the
  product of its name sold on its own panel, as the old bot renews it, else the one plan of its traffic and days there,
  else none ([Importing from another bot](Importing.md#services)). A service already brought keeps the plan it came with.
- **Marzban 0.8.2 to 0.8.4: a deleted service went on working.** A user no admin owns — every one made by the
  `SUDO_USERNAME` admin of the panel's `.env` file, or one whose admin was removed — Marzban deleted from its database
  and then failed (an error 500, its issue #1634) before taking it off Xray: the customer's config kept working until
  the core restarted, while the shop took the panel for down, and a refund, a move or a removal failed. Such a user is
  now switched off first, which takes it off Xray, and a failure after which the user is gone counts as the delete
  done.
- **Marzban deleted the shop's ended services by itself**: its clean-up of ended users (`USERS_AUTODELETE_DAYS`)
  removed them before the shop's renewal window was over and before its own removal of ended services. The users the
  shop makes now are exempt. Marzban's API cannot exempt those made before: on a panel with `USERS_AUTODELETE_DAYS` set,
  unset it or make it negative to keep them ([Servers](Servers.md#the-connectors)).
- **Marzban: an old waiting term came back.** A service whose term from the first connection was replaced — by
  unlimited time, say — before that connection, then switched off and on, went back on hold with its old term:
  Marzban's API cannot clear a duration. An update now leaves none behind.
- **A name another admin's user holds failed the sale** on a panel where the shop's admin sees only its own users (a
  Marzban admin who is not sudo, a Rebecca admin who is standard or a reseller), with a misleading hint to sign in as a
  sudo admin. Such a name counts as taken now — when the panel's refusal says the user is another admin's —: the next
  one is tried, on every panel. A refusal for a permission the shop's admin lacks still fails the sale at once, saying
  what to give.
- **A name PasarGuard 5 refuses as taken but will not show failed the sale**: an admin limited to its own users is told
  another admin's user is not found, yet may not take its name. A panel's refusal of a name as taken (HTTP 409) now
  gives way to the next name at once, without asking the panel.
- **PasarGuard deleted the shop's ended services by itself**: its clean-up of ended users (5.6's *Expired accounts*
  retention, `USERS_AUTODELETE_DAYS` before) removed them before the shop's renewal window was over and before its own
  removal of ended services. The users the shop makes now are exempt. PasarGuard's API cannot exempt those made before
  (below) ([Servers](Servers.md#the-connectors)).
- **PasarGuard 5: a server whose admin's role reads only the groups' simple list had no inbounds** — the built-in
  *operator*'s: the panel refused the full list, so the shop read none and had nothing to sell there. Its groups now
  come from that list, by name alone. A group switched off on the panel cannot be seen with such a role and shows
  switched on: remove it from this server's plans too, or a service on it is made without configs — the card's notes
  say so ([Servers](Servers.md#the-connectors)).
- **PasarGuard: a subscription link was found by no one** on a panel whose subscription path has several folders; the
  path is now found whole.
- **A panel that reports no CPU load or no disk showed 0** in a check's status card: it shows «—» now (Remnawave's CPU
  and disk, Marzban's disk).
- **A bank page that sent the customer back by posting a form showed them the shop's raw answer**, not the page of what
  came of their payment: only a link back was taken for a browser. Any request that asks for a page now gets it — by a
  link or a posted form alike —; the payment was asked about and settled all the same
  ([Payment methods](Payment-Methods.md#every-online-gateway)).

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do, and the database does not change. On a Marzban
  panel with `USERS_AUTODELETE_DAYS` set, the services made before this version are still the panel's to delete: unset
  it, or make it negative. Likewise on a PasarGuard panel that deletes ended users — the users made before this version
  keep no protection from it, which its API cannot give them later: turn its rule for expired accounts off (*Cleanup →
  Automatic retention → Expired accounts*, *Keep forever*, in 5.6), or before 5.6 unset `USERS_AUTODELETE_DAYS` or make
  it negative.
- **The bot's admins get «⚙️ مدیریت» at once**: «کار مدیران از ربات» is on by default, giving them the daily work they
  already do in the report group and on the website — turn it off in «تنظیمات ربات › مدیران ربات» if they should not
  have it in the bot. No grant is on until you give it. To manage the shop from the bot yourself, link your Telegram
  account in «تنظیمات پنل › ورود به پنل › مدیریت از ربات»; an agent needs nothing.
- **The new gateways ask a few things of their own side**: Rialit's webhook goes to
  `https://<the shop's address>/payments/webhooks/rialit` — the shop registers it when you save the method, where the
  account has none; an account another site uses keeps its address until you replace it —, and with allowed IPs set
  there, the outgoing IP of the shop's server must be among them; Bluepal's «دامنه‌های مجاز» and IP whitelist, when set, must hold the shop's domain and that
  IP; Rikhtam reaches only a shop whose address begins with `https://`, on the domain its gateway was made for — and
  confirms no card payment under 10,000 Toman, so set your card methods' «کمترین مبلغ» to that or more when you connect
  it. Nothing changes for a shop that adds none of them.
- New on the panels' API: the owner's `GET /settings/owner-telegram` (`OwnerTelegramResponse`: the
  accounts linked and `link_open_until`), `POST /settings/owner-telegram/link` (`{current_password}`,
  `OwnerTelegramLinkRequest`: blank or wrong is a `422` under `current_password`, a wrong one a failed sign-in;
  `OwnerTelegramLinkResponse`, with the link's `url` and `expires_at`; a `422` under `link` while the main bot's
  username is not known) and `DELETE /settings/owner-telegram/{telegram_id}` — `PUT /auth/credentials` and
  `POST /auth/recovery` now let every linked account go —; the bot settings group `bot_admins` (`PUT /bot/settings/bot_admins`,
  `BotBotAdminsSettingsRequest`) and its fields `bot_admins_enabled` and `bot_admins_grant_<grant>` in
  `BotSettingsData`; and a ticket message's `channel` may be `manage` — in the panels' API and the website's admin API
  alike: a client that names the channels should take it.
- **A website's admin area, and tools on the panels' API, that change several plans' prices** (`POST /plans/prices`,
  `POST /admin/plans/prices` under the store): send the preview back as `previewed` — each plan's `id` and `before`
  from the preview's `changes` (`PlanPricesChangeRequest`) — to apply the change previewed or none: a plan whose prices
  moved since is a `422` on `plan_ids` naming it. Left out, the change applies to the prices as they are, as before;
  the panels send it ([Store API: the shop's admins](Store-API-Admins.md#grants)).
- For developers: the management is `app/Modules/Telegram/Admin` — its door `/api/bot-admin/{owner,agent,staff}` over
  the panels' own route groups (`routes/api.php` now names `$system`, `$everywhere`, `$main` and `$agentAccount` beside
  `$operations` and `$configuration`), `PanelBridge` calling them in-process, and the screens' framework
  ([Internals: Telegram bot](Internals-Telegram-Bot.md#the-shops-management),
  [Extending](Extending.md#a-screen-of-the-bots-management)). A principal and an actor say whether they work from the
  bot (`Principal::$inBot`, `Actor::$inBot`: a ticket's answer is then `TicketChannel::Manage`); a conversation step
  may capture any message, a keyboard's label too (`Dispatcher::state(…, captures: true)`); `/broadcast` and `/emoji`
  are no longer admin-only routes — their handlers ask, a role admin or a seat —, and the gates let every seat through
  (`AdminSeats::exempt()`), with the `/start` of the owner's open link (`AdminSeats::passGates()`).
- Tools of your own on the panels' API: `GET /imports` lists `mirzabot` beside `faoxima` (`ImportsResponse.migrators`),
  and `POST /imports` and `POST /imports/database` take it as `migrator`; `POST /imports` refuses a zip whose dump has a
  password with a `422` under `file`. A server's request and its test take `driver: rebecca` (`ServerRebeccaRequest`:
  `auth_mode: token` alone, the `rk_…` key as `api_token`, no username or password) and `driver: remnawave`
  (`ServerRemnawaveRequest`: `auth_mode: token` alone, the API token as `api_token`, and the optional `gate_key` with
  its `clear_gate_key`). A probe's status (`PanelStatusInfo`) has `cpu_percent` null, and `disk_used` and `disk_total`
  0, for a panel that reports none.
- A migrator of another fork of MirzaBot can reuse what MirzaBot's and Faoxima's now share in `Migrators/MirzaBot` —
  `Cell`, `Line`, `People` with its `Census`, `Twins`, `Sold`, `LinePanels` and `Notes` —, and an imported plan says
  whether the other bot still sold it (`ImportedPlan::$selling`: one it did not comes switched off)
  ([Drivers](Drivers.md#a-migrator)). A connector's
  `findClient()` refused as another admin's user is a name taken to the shop — `PanelApiException::hidesAnothersClient()`,
  any 403 by default: override it when your panel also answers 403 for a permission its admin lacks, as PasarGuard's and
  Rebecca's do —, and a panel's listing may leave
  a client's device limit unsaid (`ClientInfo::$ipLimit` null), which an import then reads client by client
  ([Drivers](Drivers.md#a-vpn-panel-connector)). A connector's `createClient()` refused with a 409 is a name taken too,
  without a look at the panel; a `ConnectionException` may carry the connector's own `hint` (`withHint()`); and
  `PanelStatus::$cpuPercent` is null for a panel that reports no CPU load.
- Tools of your own that write through the panels' API: a payment method's request may be a Bluepal one
  (`BluepalMethodRequest`: `merchant_id`, `api_key`), a Rialit one (the AtlasPay form, `api_key`) or a Rikhtam one
  (`RikhtamMethodRequest`: `secret`, `coin` — `any`, `gram`, `usdt_ton`, `usdt_trc20` or `trx`), and a row never returns
  a key; a payment row's `gateway` may be `bluepal`, `rialit` or `rikhtam`, and its `actions` gain `rikhtam`. **Adding
  or saving a payment method (`POST /payment-methods`, `PUT /payment-methods/{id}`) answers
  `PaymentMethodSavedResponse`** — the method under `method`, as before, and beside it `webhook`: what came of the
  shop's webhook address for a gateway that takes it from the shop (`GatewayWebhookState`: `state` `ours`, `none`,
  `elsewhere` or `unknown`, `url`, `ours`, `message`), else `null`; generated types name it anew. A method row
  gains `registers_webhook` (Rialit's), and `GET` and `POST /payment-methods/{id}/webhook` (`replace` to put the shop's
  address in place of another; a `422` on `driver` for a gateway that takes none) read and register it. New:
  `GET` and `POST /payments/{id}/rikhtam` (`PaymentRikhtamResponse`, each deposit a `RikhtamDeposit` whose `covers`
  says whether it covers the order's own price — only such a one may be attached —; `PaymentRikhtamRequest` with the
  deposit's `uid`, answered `PaymentRikhtamAttachResponse`, whose `message` is the shop's own when Rikhtam's answer was
  lost though the deposit approved the payment), asking a recent sign-in as an approval does — on the website's admin
  API too, under `/admin` —; `PUT /deposits/settings/rikhtam` (`RikhtamConnectRequest`: `secret`), `POST
  /deposits/settings/rikhtam/hook` and `DELETE /deposits/settings/rikhtam`; `GET /deposits/settings` gains `rikhtam`
  (`DepositRikhtam`: `connected`, `domain`, `project_id`, `callback_url`, `connected_at`), and a deposit's `source` may
  be `rikhtam`. The database does not change: Rikhtam's key and registration are settings.
- A gateway whose webhook only names a payment implements `Payments\Contracts\NamingWebhook` (`reference()`): its
  webhook, at `/payments/webhooks/{driver}` beside the signed ones, only makes the shop check the unpaid payment it names
  ([Drivers](Drivers.md#an-online-gateway)). One whose webhook address the shop sets through its API implements
  `Payments\Contracts\RegistersWebhook` (`webhook()`, `hook()`, refusals as `Enums\GatewayRefusal`), and
  `Services\GatewayWebhooks` reads, registers and never silently replaces it. One whose payer is a Telegram account
  implements `Payments\Contracts\TelegramPayer`: it is never offered to a customer without one, and paying with it
  anyway is refused before the gateway is called. Rikhtam's one address is `Drivers\Rikhtam\RikhtamApi`, its webhook
  `/webhooks/rikhtam/{bot}` (`Urls::rikhtamWebhook()`); a deposit source says why it cannot vouch for a deposit as
  `IncomingDeposit::$doubt`, `Deposits::attach()` takes a deposit attached by hand to the payment it names, and
  `DepositSources::find()` and `all()` list only the apps the shared deposit webhook takes (ForApp). New fakes:
  `FakeBluepal`, `FakeRialit` and `FakeRikhtam` ([Testing](Testing.md#fakes)).

### For website developers

- **Three more online gateways at checkout**: Bluepal, Rialit and Rikhtam's crypto, offered as `kind: "online"` and paid
  on their own page through the checkout's `link`, as the others are. Rialit's fee, where its merchant puts it on the
  payer, is `link.fee`, within `link.amount`; Rikhtam's page asks the sum in the coin set or picked there; and Rialit
  sends the customer back nowhere — your page, behind, is where they return
  ([Store API: buying](Store-API-Buying.md#paying-online)).
- **Rialit's payer is a Telegram account**: `GET /payment-methods` never lists it for a customer without one (signed in
  by SMS alone), and paying with it anyway is a `422` on `method_id`, nothing ordered
  ([Store API: buying](Store-API-Buying.md#ways-to-pay)).
- **The admin API**: `GET` and `POST /admin/payments/{id}/rikhtam` list the Rikhtam deposits no payment took and attach
  the one picked (`uid`) to a card payment, signed in recently as for an approval, while the shop's Rikhtam is
  connected; a payment row's `gateway` may be `bluepal`, `rialit` or `rikhtam`, and its `actions` gain `rikhtam`; a
  deposit's `source` in `GET /admin/deposits` may be `rikhtam`; a ticket message's `channel` may be `manage` (answered
  from the bot's management); and `POST /admin/plans/prices` takes the preview back as `previewed`, applying the change
  previewed or none ([Store API: the shop's admins](Store-API-Admins.md#grants)).

## Version 0.9.0

### Added

- **«انتقال از ربات دیگر»** («تنظیمات پنل», the owner's, in the main shop) — a shop moving from another Telegram bot
  that sells VPN services brings it over: its customers with their wallet balances, agent levels, mobile numbers, bans,
  own discounts and referrers, their services — still on the same VPN panels, taken as they stand: the same link,
  traffic used and end —, its plans with their agent prices, its discount and gift codes, required channels and bank
  cards ([Importing from another bot](Importing.md)). **Faoxima** is the first bot it reads.
  - **From its backup, or its database**: Faoxima's own `backup.zip` — the one it sends its report channel every few
    hours —, an export of its database (phpMyAdmin, `mysqldump`) as a `.sql`, zipped or gzipped, or a read-only
    connection to its MySQL database. It is read once into a copy inside the shop, so the old bot may be gone already;
    the file and the connection are deleted once it is read. **Stop the old bot before the backup you import for good**:
    what changes there after it — a code redeemed, a purchase, a balance — does not come, and the screen says so.
  - **Reviewed before anything is written**: what was found; each of the old bot's panels mapped to one of your servers
    of the same kind (the one at its address suggested), added as a new server from the old bot's own connection —
    with its capacity, and switched off when the old bot had closed it to sales —, or left behind; a switch for each
    kind of thing to bring; what stays behind — payment history, tickets, resellers' bots, the panels' own prices, the
    bot's settings — and the warnings worth reading first: card payments still waiting for approval, agencies with an
    end date ahead, services that found no plan, a 3X-UI panel reached by its old login, cards shown to some customers
    only, and more.
  - **Quiet, and read-only toward the outside**: nothing changes on the VPN panels or in the old bot, no report goes to
    the group, no referral gift is given and no customer is told. A balance comes as one wallet line, «موجودی منتقل‌شده
    از Faoxima» (a debt as a debt); Faoxima's agents join two groups paying agent prices; plans come switched off unless
    you choose otherwise, and a plan without a server stays off; every bank card comes switched off, for you to check;
    gift codes keep one use, as the shop's do.
  - **No newcomers twice**: a customer who bought in the old bot is no newcomer here — no first-purchase price, no
    first-purchase-only code, no test kept for newcomers, no referral start gift for a first purchase. Imported
    referrals count their start gift as decided, and a referral who bought there counts toward no milestone here.
  - **Once, however often**: an import may be run again — on the day you switch, from the stopped bot's last backup —
    and brings only what is new: what came is brought once, never again — what you edited or deleted since stays as you
    left it (a deleted customer's services counted as removed), and a balance is credited once. A customer who merged
    two accounts on the website since is found in the account that stayed. An agent brought while «گروه‌ها» was off
    joins their group when it runs again with it on — once: one you take out stays out. The services of a panel that
    did not answer, asked again for three steps, come with the next run — and what stays behind today can come with a
    later version, from the old bot's last backup: keep that file.
  - **Excused numbers too**: customers Faoxima's admin excused from giving a number come excused from the phone rule,
    with «شماره موبایل‌ها» on.
  - **Step by step in the panel, no console**: the reading and the writing go on while the page is open, and resume
    where they stopped when you come back. Its report counts what came of each kind — new, found in the shop already,
    left out — and lists what did not come and why. The old bot's copy and its panels' passwords are deleted as an
    import ends; one left open a week is cancelled by a new daily task of «زمان‌بندی کارها», «پاک‌سازی انتقال‌ها», which
    also deletes the files of an import a restore took away.
- **Marzban, a fourth VPN panel** («Marzban» in «افزودن سرور», version 0.8 and later) — an admin's username and password,
  the one way in (Marzban has no API keys), traded for a token the shop keeps across requests until shortly before it
  ends, so Marzban's notices of each sign-in to its Telegram admins come seldom — never, with the shop's IP in its
  `LOGIN_NOTIFY_WHITE_LIST`. Give it a sudo admin: another sees only its own users, and its server is read a service at
  a time. The inbounds of its Xray config are sold, by their tags; a term from the first connection is its *on hold*;
  a change keeps the user's next plan, and a traffic reset keeps a switched-off service off and a waiting one waiting;
  «تغییر لینک» revokes the link; it has no IP limit, so no device count and no «کاربر اضافه» on it
  ([Servers](Servers.md#the-connectors)). Rebecca, its fork, is not supported.
- **«⚙️ مدیریت کاربر» under every report about a customer** in the report group — a purchase, a renewal, a top-up, a
  receipt, a test, a service claimed, handed on or deleted, a failed delivery, a held payment, a ticket, a review, an
  agency request, an agent's selling suspended or opened again, a referral alert — not only a newcomer's: their card,
  the one `/manage` opens, right under it. A transfer between two customers has a button for each, and a customer gone
  since takes only their own off. It stays when the report's other buttons go — a receipt decided, a ticket closed
  ([The report group](Telegram-Group.md#a-customers-card)).
- **«همکارها فقط با قیمت همکاری بخرند»** («کدهای تخفیف» › «تنظیمات», each shop its own, off by default) — switched on,
  whoever pays agent prices (an agent, a «همکار» group's customer) gets none of the customers' perks, whatever they buy:
  no sale, loyalty tier, discount code or first-purchase price, no cashback, no lucky wheel, no nightly draw. A plan's
  agent price is what they pay for it; where none applies (a plan without one, extra traffic, time or devices, a service
  they build) they pay the regular price. The bot and the mini app show them none of it (no tier on the wallet screen,
  no wheel button, no sale banner, no «🏷 کد تخفیف دارم» at the checkout). A customer's own discount, which you gave
  that one person, stays ([Discounts](Discounts.md#agents-and-colleagues)).
- **The phone number, asked only where it matters** — «تایید شماره موبایل» gains «کجا پرسیده شود»: **«کل ربات»** (as
  before: nothing works until the number is in) or **«فقط موقع این کارها»** — the bot works as usual and asks for the
  number only before the moments ticked: a purchase, a renewal (and extra traffic, time or devices), a free test, a
  payment by the shop's own card-to-card method (an online gateway asks no number). The mini app asks at the same
  moments ([Bot settings](Bot-Settings.md)). And **«فقط شماره‌های ایران (‎+98)»**, switched on, refuses another
  country's number; a customer verified earlier with one is asked again, and their page in the panel says so.
- **Customers excused from the phone number** — «معاف از ارسال شماره موبایل» on a customer's page (card «شماره موبایل»),
  «📱 معاف از شماره» on the report group's card, and the website's admin side: an excused customer is never asked for
  their number, anywhere — nor are the bot's admins, and the mini app offers them no «ثبت شماره تلفن»
  ([Customers](Customers.md#excused-from-the-phone-number)).
- **Card-to-card confirmed by the bank's SMS («تایید خودکار واریز»)** — with ForApp, a free Android app that forwards the
  bank's deposit SMS from your phone, a card payment is approved by itself in seconds: each card payment asks a sum of
  its own (a few Toman, at most 999, above the price), the customer transfers it exactly, needs send no receipt, and is
  delivered the moment the SMS comes — in the bot, on the website and in the mini app. A sum a customer may still
  transfer — a refused payment's on an open order, or one refused, dropped or approved by hand in the last three days —
  is never given to another payment, and a late transfer of a refused payment's sum approves that payment. A sum no
  payment asks, or two do, or an SMS ForApp did not take for a bank's deposit, approves nothing and is said in the
  report group («واریز بدون پرداخت», with why); every SMS is listed under «پرداخت‌ها» › «واریزهای پیامکی» and kept 90
  days. A card payment whose method's «بیشترین مبلغ» leaves no room above the price asks for its receipt as usual.
  Switched on, and ForApp connected, on «روش‌های پرداخت»
  ([Payment methods](Payment-Methods.md#confirmed-by-the-banks-sms)).
- **«ارسال پیام» — writing to a customer through the bot** — from their page in the panel, their card in the report
  group («✉️ ارسال پیام») or the website's admin side, without opening their chat with your own account: the shop's
  bot sends it — under «📩 پیام از طرف پشتیبانی:», which «عنوان پیام پشتیبانی» in the bot settings switches off —, by
  email to one without Telegram or who blocked the bot, and it stays on their website. You are told what came of it. A
  message holds 3,500 characters as Telegram counts them (an emoji is two), cut to fit one message under a long
  reworded heading. The website's admin side never writes to an admin's account, its own included, or an agent's: those
  are written to from a panel ([Customers](Customers.md#writing-to-a-customer)).

### Fixed

- **PasarGuard: a service with a fixed end that once waited for its first connection** went back on hold when switched
  off and on — PasarGuard 5 does that to any switched-off user still carrying a duration, which its API cannot clear —,
  and then started its old term over its end at its next connection. It now comes back active, as it should; so does an
  unlimited service the shop updates with its term ([Servers](Servers.md#the-connectors)).
- **A card receipt sent from the mini app was never approved by itself**, whatever the method's «تایید خودکار (دقیقه)»:
  it was taken as a website upload, and those always waited for support — their account might be an email made a minute
  ago. The mini app's customers are Telegram accounts, as the bot's are: their receipts now approve by themselves like
  the bot's — and so do those of website customers who signed in with Telegram. One only an email or a mobile number
  vouches for still waits for support ([Payment methods](Payment-Methods.md#approving-receipts-by-themselves)).
- **A backup taken while the shop writes** — a purchase, an import — could hold half of a write. It now reads every
  table at one moment of the database ([Backups](Backups.md)).
- **The address hints of PasarGuard and HMPanel** in «افزودن سرور» showed `/dashboard` (and HMPanel's `/api`) the wrong
  way round in the right-to-left panel, as `dashboard/`.

### Upgrading

- **The database gains five tables** — four for the imports: `imports`, `import_rows` (an import's copy of the other
  bot's data, deleted as it ends), `import_links` (what imports brought, so nothing comes twice) and `import_problems`
  (their reports); and `deposits`, the bank SMS «تایید خودکار واریز» was sent (kept 90 days) — and two columns of
  `users`: `bought_elsewhere_at` (a customer an import learned had bought in the old bot) and `phone_exempt` (a customer
  excused from the phone number). The panel's update runs this upgrade by itself (after an upgrade by hand, «ادامه
  به‌روزرسانی» does). Since it changes the database, going back to 0.8.1 afterwards takes your backup
  ([Upgrading](Upgrading.md)).
- **Backups**: the whole installation's holds the imports' reports, and the main shop's rows what they brought — never an
  import's copy of the other bot's data ([Backups](Backups.md#what-a-backup-holds)).
- Another bot to import from is a driver of a new family, the migrators (`Imports\Contracts\Migrator`, registered in
  `import.migrators`): a folder, its registration and its tests ([Drivers](Drivers.md#a-migrator)). A phone app that
  forwards the bank's SMS is a `Payments\Deposits\Contracts\DepositSource` beside the drivers, listed in
  `Payments\Deposits\DepositSources` — ForApp the first ([Drivers](Drivers.md)).
- Tools of your own that write through the panels' API: the owner's `GET` and `POST /imports` (multipart `migrator` and
  `file`), `POST /imports/database`, `GET` and `DELETE /imports/{id}`, `POST /imports/{id}/continue` (with `stepped`,
  false when another step held the import), `PUT /imports/{id}/choices`, `POST /imports/{id}/start` and
  `GET /imports/{id}/problems` (optional `reason` and `kind`, 50 a page) are new (`ImportsResponse` with
  `upload_max_bytes`, `ImportResponse`, `ImportStepResponse`, `ImportState`, `ImportChoicesRequest`,
  `ImportProblemsResponse`), in the main shop only; a server's request and its test take `driver: marzban`
  (`ServerMarzbanRequest`: `auth_mode: password` alone, `username` and `password`); `ScheduleRequest` gains
  `prune_imports_minutes`. **`PUT /bot/settings/general` now requires** `phone_scope` (`everywhere` or `moments`),
  `phone_on_purchase`, `phone_on_renewal`, `phone_on_test`, `phone_on_card`, `phone_iran_only` and `support_header`
  beside `enabled` and `phone_required`: a tool of 0.8 that sends those two alone gets a `422` — read
  `GET /bot/settings` and send the group back whole. The bot's settings
  (`BotSettingsData`) answer them, and `agents_without_perks`, saved by a new group, `agent_perks`
  (`PUT /bot/settings/agent_perks`, `BotAgentPerksSettingsRequest`). `UserRow` gains `phone_exempt`;
  `PUT /users/{id}/phone-exempt` (`UserPhoneExemptRequest`) and `POST /users/{id}/message` (`UserMessageRequest`:
  `text`, at most 3,500 characters as Telegram counts them; answered with its `delivery`) are new, and so is
  `GET /deposits` (the bank SMS and what came of each: `DepositsResponse`, `DepositRow`, `DepositStatus`; by `status`,
  searched by sum or words) — the three on the website's admin API too —, with `GET` and `PUT /deposits/settings`
  (`DepositSettingsRequest`, `DepositSettingsResponse`: the switch, the key and each phone app's `webhook_url`) and
  `POST /deposits/settings/key` (a new key; the old one stops working at once). A payment method's
  `auto_approve_after` covers a receipt uploaded by a Telegram account too. A phone app posts the bank's SMS to
  `POST /webhooks/deposits/{source}/{bot}` (`forapp`), with the shop's key in `X-API-Key`: a wrong key, or a shop that
  is none, is a `401`; a shop not listening a `403`, said only to the right key.

### For website developers

- **Breaking for a tool of 0.8 that saves the bot's general settings**: `PUT /api/{panel}/bot/settings/general` requires
  `phone_scope`, `phone_on_purchase`, `phone_on_renewal`, `phone_on_test`, `phone_on_card`, `phone_iran_only` and
  `support_header` too; `enabled` and `phone_required` alone are a `422`.
- **`shop.phone_required` means less**: `GET /`'s `shop.phone_required` is `true` only while the bot asks every
  customer's number before anything at all («کل ربات»). Where it asks only at some moments («فقط موقع این کارها») it is
  `false`, and the new `shop.phone_moments` lists them — `purchase`, `renewal`, `test`, `card` (`PhoneMoment`) —, empty
  while the number is asked before everything or not at all: a site that read `phone_required` as "the shop wants
  numbers" reads both now. Through the mini app an order that is one of the moments is a `422` on `status` from a
  customer without their number; through either key `POST /test-account` is, at `test`, and `GET /test-account`'s
  `refusal` says so ([Store API: the shop](Store-API-Shop.md#what-the-site-asks-first)).
- **`GET /`** gains `shop.phone_iran_only` (only Iranian numbers count: a customer with another country's on file is
  asked again, and a free test's refusal says so) and `shop.card_auto_confirmed` (card transfers confirmed by the bank's
  SMS).
- **`phone_exempt`** on `GET /me`'s customer (`StoreCustomer`): the phone rule never asks this customer — support
  excused them, or they are the bot's admin.
- **`perks`** on `GET /me`: `false` for a customer the customers' perks do not reach (agent prices while
  «همکارها فقط با قیمت همکاری بخرند» is on) — hide the code field, the wheel, the draw and cashback; a discount code
  is a `422` for them, and `GET /sales`, sent with their token, lists no sale
  ([Store API: the account](Store-API-Account.md#the-account)).
- **A card transfer confirmed by the bank's SMS**: a checkout's `transfer` gains `auto_confirmed`. While it is `true`,
  `transfer.amount` is the order's plus 1 to 999 Toman, a sum no other open card payment of the shop asks: show it as
  the exact sum to transfer, say no receipt is needed, and read `GET /orders/{id}` every few seconds until the order is
  delivered; the receipt's upload stays open for a transfer not confirmed. It is `false` — the receipt asked as usual —
  for a payment whose method's highest amount leaves no room above the price
  ([Store API: buying](Store-API-Buying.md#confirmed-by-the-banks-sms)).
- **A new notice type, `support_message`** (`StoreNoticeType`): a message support wrote to the customer by hand
  («ارسال پیام»), its `subject` `null` ([Store API: notifications](Store-API-Notifications.md#notice-types)).
- **The admin API**: `PUT /admin/users/{id}/phone-exempt` excuses a customer from the phone number and
  `POST /admin/users/{id}/message` writes to them through the shop's bot (`text`; answered with its `delivery`) — never
  an admin's account, the admin's own included, or an agent's (a `403`) —, `GET /admin/deposits` lists the bank SMS
  with what came of each, and `UserRow` gains `phone_exempt`
  ([Store API: the shop's admins](Store-API-Admins.md#what-it-is)).

## Version 0.8.1

### Fixed

- **The mini app on a host whose document root is the project folder** (the release's contents in cPanel's
  `public_html`, as on most shared hosts) answered *403 Forbidden* — in Telegram and in the panels' «پیش‌نمایش» alike.
  Its address, `/app/<key>/`, is also the name of the PHP code's folder, `app/`, whose `.htaccess` refused every
  request; it now sends them on to the mini app, and still serves nothing of the code
  ([Installation](Installation.md#the-mini-app-answers-403-forbidden)). The mini app's own folder carries the rule for
  its pages as well, so it holds whichever folder's rules the server reads.
- **A long address or email on a phone** pushed the panel's page wider than the screen: the mini app's address in the
  `@BotFather` steps of «مینی‌اپ تلگرام», the cron address in «تنظیمات پنل › پیشرفته», the group's connect message, a
  customer's email on their page. They wrap now, and so does anything long in the panels' note boxes. In the mini app,
  a long email or link wraps too.

### Upgrading

- **Update from «تنظیمات پنل › به‌روزرسانی»**: nothing else to do, and the database does not change. After an upload
  by hand, take the release's `app/` and `public/` whole.

## Version 0.8.0

### Security

- **Symfony's mail parts patched**: symfony/mime 7.4.22, which the shop's emails are built with, closes a header
  injection through a parameter's name (CVE-2026-45070). The build tools' symfony/filesystem and symfony/yaml 7.4.23
  (their own advisories of 4 November 2026) never reach a shop.

### Added

- **The shop's Telegram mini app** («مینی‌اپ تلگرام», in both panels, after «تنظیمات وب‌سایت») — the customer side of the
  shop inside Telegram: the same account, services, wallet, prices and rules as the bot and the website, opened from the
  bot without leaving Telegram ([Mini app](Mini-App.md)). AmoBot ships it ready, on the shop's own address
  (`<APP_URL>/app/<key>/`); every shop has its own, each agent's too. It needs «آدرس سایت» (`APP_URL`) on `https://`,
  the one kind of address Telegram opens.
  - **What customers do in it**: a home of their services, wallet, the shop's banners — timed sales with the time left,
    your announcement, the lucky wheel, the nightly draw, invitations — and shortcuts; buying by category and location,
    with each plan's label and the customer's own price, discount codes, the custom builder and the free test; paying by
    the wallet, card-to-card with the receipt photographed on the phone, or the shop's online gateways — no new way to
    pay; each service's page with its QR card, its link and «اتصال سریع», which adds it to v2rayNG, Happ, Hiddify or
    Streisand with a tap (v2rayN by its steps and the link to copy), renewing — early too —, extras, a new link, a name
    of their own, handing it over, and adding a service by its link; the wallet's top-up, history, invoices saved as a
    picture, gift codes and transfers; «باشگاه مشتریان» — the loyalty tier, cashback, the wheel, the nightly draw and
    the invite link shared through Telegram; support as a chat; the bot's «آموزش» and the app's own guides to the VPN
    apps; reviews; and «حساب من» — an email added, the fingerprint or face, the devices signed in, and the phone number
    while the shop asks for it.
  - **Signed in by Telegram**, no password: Telegram hands the app a proof of the customer signed with the bot's token.
    What moves a service or money away, or changes how the account signs in, asks a recent sign-in: the app's first 15
    minutes after it opened, then the customer's fingerprint or face once they switch it on, else reopening the app.
  - **The page**: «اتصال» — «مینی‌اپ روشن باشد», «دکمه منوی ربات» and «متن دکمه منو», the app's address, and how to make
    it the bot's main mini app in `@BotFather`; «ظاهر» — its name, colour, logo, full screen, an announcement with its
    link, and «نظرات در مینی‌اپ».
  - **«پیش‌نمایش»**, the page's third part: the app inside a phone drawn as Telegram draws one — its header and back
    button, the main button, full screen with Telegram's floating controls, its popups, the fingerprint prompt —, as a
    customer you pick sees it, in a light or dark Telegram theme and two phone sizes, opened afresh when you save the
    other parts. It only shows: nothing in it buys, pays, sends, spins or changes anything, nor counts as the customer's
    visit or tells them anything; it lasts 30 minutes, and it opens while the app is still off — to see it before
    customers do.
  - **The bot's menu button**, beside the message box, opens the app while it is on. Saving the app off, or the button
    off, gives Telegram's own button back — only in place of one that opens this app: a button you set in `@BotFather`
    stays. When Telegram does not take the button, the save stands and the page says why. «تنظیم دوباره دکمه منو», on
    the «آدرس مینی‌اپ» card, sets it again as the app stands.
  - **Everything loads from the shop's address** — the app's code bundled, Telegram's script and the fonts included —,
    so a customer whose network does not reach telegram.org still opens it. Only the customer's Telegram profile photo
    comes from t.me; where it does not load, their initials show in its place.
- **«📱 اپلیکیشن فروشگاه» in the bot's menu** — the action «اپلیکیشن» of «ربات › کیبوردها», shown while the mini app is on
  and on https. As inline buttons it opens the app at once; on the keyboard under the text field, it answers a screen
  with «📱 باز کردن اپلیکیشن», since Telegram signs no one in to an app opened from a keyboard's button. Three new texts
  in «متن‌های ربات»: «اپلیکیشن فروشگاه», «دکمه باز کردن اپلیکیشن» and «اپلیکیشن در دسترس نیست»
  ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md#the-mini-apps-button)).
- **A plan's label** («برچسب», on the plan's «مشخصات») — «پرفروش‌ترین», «پیشنهاد ما» or «VIP» on the plan's card in the
  mini app and on the website, and beside its name on the plans list; you set it, nothing does by itself
  ([Plans](Plans.md#a-plan)).
- **A customer's own name for a service** («نام دلخواه», 32 characters), given in the mini app or on the website. The
  bot shows it beside the client's name — «گوشی من (amir_1)» — in «سرویس‌های من», the questions and confirmations about
  the service and the short notices about it; the texts with the service's details (its screen, its delivery, the
  reminders) keep the client's name, the username to copy. A service that changes hands leaves it behind
  ([Services](Services.md#a-customers-own-name-for-a-service)).
- **Read ticks on tickets** — the mini app shows each of the customer's messages with one tick once sent and two once
  support has read it: the ticket's page opened in a panel (or by a bot admin on the website), or an answer from
  anywhere ([Support tickets](Support-Tickets.md#read-ticks)).
- **A new text, «شماره لازم نیست»** — the bot's word to a contact card it did not ask for (the mini app's «ثبت شماره
  تلفن» while the shop asks for no number, or someone else's card): nothing is kept.
- **Premium emoji in buttons' and notices' texts** («دکمه» and «اعلان» in «متن‌های ربات»), which refused every tag. A
  button's editor has «آیکون دکمه», as the keyboards' buttons have: the premium emoji goes at the start of the label and
  the bot sends it as the button's icon. A notice takes them anywhere; Telegram draws none on a notice, so each shows its
  plain emoji there, and the premium one where the same words go as a message
  ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md#premium-emoji)).
- **A premium emoji for a plan's, a category's or a server's name** («ایموجی پرمیوم نام», under the name on its form):
  its plain emoji leads the name, and the bot draws it premium — the button's icon in «خرید اشتراک» and among a plan's
  locations (there in place of the button's «🌍»), in its place in the texts that name it. Everywhere else the name shows
  its plain emoji ([Plans](Plans.md#a-plan), [Servers](Servers.md)).
- **«زمان‌بندی کارها»** («تنظیمات پنل», the owner's): how often each scheduled task runs — the sync of the services, the
  reminders, the automatic renewals and removals, the online payments' checks, the report group, the housekeeping… —
  and the times the tasks decide by: when an unpaid order is dropped (48 hours), how often and how long the online
  gateways are asked about a payment, and how long the website's notices, the tickets' pictures and the report group's
  messages are kept. Each has its default — what the shop ran with until now —, its bounds and when it last ran; one
  for the whole installation. What keeps the shop safe stays fixed
  ([Running in production](Running-In-Production.md#the-scheduler)).
- **Backups and restore** («تنظیمات پنل › پشتیبان‌گیری», in both panels): a backup file downloaded with one press, and
  one uploaded to put the shop back as it was — checked first (made by this shop and unchanged, by this version or an
  older one), described (when, of what, each table's rows, what a restore would leave out), then restored on your yes,
  all of it or nothing, the state just before kept to download. The owner in the main shop backs up the whole
  installation — every shop, the servers, the agents' terms —; an agent, or the owner working an agent's shop, that
  shop's own rows alone: its customers, plans, services, orders, payments, wallets, tickets and settings, nothing of the
  owner's or of another shop, and its restore touches nothing else (its customers sign in again on its website and
  mini app; the whole installation's signs every shop's customers out, and the panels stay signed in). Each file is
  signed with the installation's key (`APP_KEY`): one changed, cut short or made by another installation is refused,
  and so is another shop's ([Backups](Backups.md)).
  - **To the report group**: a new topic, «پشتیبان‌گیری», gets the backup once a day (the owner's «زمان‌بندی کارها» says
    how often) — the main shop's group the whole installation's, an agent's group their shop's alone. A file larger
    than Telegram takes from a bot (50 MB) is said in a line instead, to download from the panel. The page shows when it
    last went, or what kept it.
- **«جستجوی تنظیمات»**, in both panels — Ctrl+K (⌘+K on a Mac) on any page, «/» outside a field, the top bar or the top
  of the settings' column: every page, section and single setting by its words — its label, its hint, where it sits,
  and the words owners use («بک آپ», «کرون», `smtp`) —, whatever ی or ک, half-space or digits were typed, a word typed
  with the keyboard in the other language, or one with a letter wrong. Choosing a setting opens its section, unfolds
  the fold it sits in, puts the cursor in it and marks it. «اخیر» keeps what you opened last, in this browser; the star
  puts a row in «علاقه‌مندی‌ها», in your order — kept on the server, so on every browser and phone: the owner's one list
  for every shop, each agent their own ([Panels](Panels.md#searching-the-settings)).
- **Two report group topics: «اکانت‌های تست» and «حذف سرویس‌ها»** (each with its switch in «بخش‌های گزارش», on). The first
  hears of every free test taken — on the bot, the website or the mini app —: the customer, the service, its location,
  traffic and end, and how many tests the customer has taken. The second hears of every service support deletes — what
  it still had, who of support and their note, a client left on its panel —, a purchase's service a refund takes back,
  and, in one report a run, the ended services «حذف خودکار سرویس‌های منقضی‌شده» removes; a test the clean-up removes is
  not reported ([Telegram group](Telegram-Group.md#the-topics)).
- **A customer's card in the report group** — «⚙️ مدیریت کاربر» under every newcomer's report, and `/manage` with a
  Telegram id, a username or a number in the shop (`/manage #12`) for anyone else: the panel's customer page, from the
  group. Their services (sync, days and traffic, switch off and on, delete), their wallet (increase and decrease with a
  note), a service made for them by hand (plan, server, free, from the wallet or paid outside), their own discount,
  their groups, their latest orders, payments, tickets and referrals, their website sign-in (two-factor off, every
  device signed out), their role and ban — what is typed (an amount, a percent) as a reply to the bot's question. For
  the bot's admins, in the report group alone; never their own account nor an agent's, never an admin banned, put in a
  «همکار» group, or their discount or website sign-in changed ([Telegram group](Telegram-Group.md#a-customers-card)).
- **HMPanel, a third VPN panel** («HMPanel (HMray)» in «افزودن سرور», version 2.5 and later) — a panel that runs several
  3X-UI panels beneath it, reached through its API key: the whole `hmp_…` key made in its «تنظیمات ← API» with the
  scope `*` (or `clients.read`, `clients.write`, `clients.renew` and `inbounds.read`), the one way in. «تست اتصال» reads
  the key and names a scope it lacks. The inbounds of its 3X-UI panels are sold, each named after its panel, a service
  on one panel's inbounds; its term from the first connection, IP limit and link are those of the 3X-UI beneath, the
  link HMPanel's own (`/s/…`) or «آدرس اشتراک». No «تغییر لینک» and no CPU, RAM or disk on it. A key answers 60 calls
  a minute unless made with more: past that the server waits a few minutes, and says why
  ([Servers](Servers.md#the-connectors)).
- **SMS, for a website's sign-in by phone number** («تنظیمات پنل › پیامک», the owner's) — the shop's one-time codes go
  out by SMS through **IPPanel** (ippanel.com), the first SMS provider: its access key, one of the account's lines, and
  a pattern approved in IPPanel's panel whose one variable is the code — the words are the pattern's, the shop sends the
  code alone. «ارسال پیامک آزمایشی» sends a test code to a number you type and shows it; «اعتبار حساب» shows the
  account's credit, in Rial, as IPPanel tells it — and so whether the key works. Off at first; agents' websites send
  codes only once you switch «سایت نماینده‌ها هم بتوانند کد ورود پیامکی بفرستند» on — every SMS is paid from your
  account ([SMS](Sms.md)).
- **Signing in to the website by phone number** («تنظیمات وب‌سایت › ورود با موبایل», «ورود با شماره موبایل (پیامک)»,
  off at first) — the customer types their mobile number (an Iranian one), gets a six-digit code by SMS and types it
  back: a customer who shared that number with the bot signs in to that very account, with their services and wallet,
  and a new number makes a new account. On their account, customers add a number, take it off and prove it again by a
  code. It needs SMS set up; an agent's website texts codes only while you let agents' websites, and the card says why
  it cannot be switched on until then. A code lives five minutes and takes five tries; a number gets a code a minute,
  five an hour and ten a day; a shop's website sends at most 60 an hour and 300 a day
  ([Website](Website.md#signing-in-by-sms)).

### Changed

- **A contact card sent at any step** leaves the step only when the bot's phone check takes it — the customer's number
  verified just now, the greeting and the menu after it. Any other card gets a word («تایید شماره» for their own number
  already verified, else «شماره لازم نیست») and the chat stays where it was; before, every card went to the menu.
- **`%client%` in the bot's texts** names the service as its customer knows it — their own name for it and, beside it,
  the client's name; the client's name alone while they gave it none — in the services list, the questions and
  confirmations and the short notices. The texts that carry the service's details — its screen, its delivery, a new
  link, a renewal or an extra done, the reminders, a service moved to another server, handed to the customer or given
  time — keep the client's name alone: the username the customer copies and support asks for.
- **Reviews come from the mini app too**, while its «نظرات در مینی‌اپ» is on — a switch of its own, off at first. They
  wait on «نظرات» as the website's do, and one approved shows through both ([Reviews](Reviews.md)).
- **Opening a ticket in a panel** — or a bot admin opening it on the website — now counts as support reading it: the
  customer's messages so far show two ticks in the mini app. They are still told nothing until you answer.
- **A renewal not open yet** names its traffic share as every other percent is written: «وقتی ۲۰٪ از حجم یا کمتر مانده
  باشد» (was «٪۲۰»), in the bot, its `%opens%` and the Store API's refusal.

### Upgrading

- **The database gains the mini apps** (a table, `mini_apps`, a row a shop, made switched off the first time its page
  opens), the fingerprint secret of a customer's session, a plan's label, the premium emoji of a plan's and a category's
  name (`plans.emoji_id`, `plan_categories.emoji_id`), a customer's name for a service, when support last read a ticket,
  a website's switch for signing in by SMS (`websites.phone_login`), and an index on `users (bot_id, phone)` that finds
  a customer by their mobile. The panel's update runs this upgrade by itself (after an upgrade by hand, «ادامه
  به‌روزرسانی» does). Since it changes the database, going back to 0.7.2 afterwards takes your backup
  ([Upgrading](Upgrading.md)).
- **A daily backup goes to your report group** from this version on: the «پشتیبان‌گیری» topic is on in every shop whose
  report group is connected — the main shop's group gets the whole installation's file, each agent's group their own
  shop's. It holds your customers' data: switch it off on «پشتیبان‌گیری», or among the report group's topics, if the
  group's members should not have it. A backup is restored by the installation that made it: keep `config.php` (its
  `APP_KEY`) safe beside your backups — a new install with another key refuses them.
- **A menu you saved yourself** in «ربات › کیبوردها» has no «📱 اپلیکیشن فروشگاه»: add it once the mini app is on. A
  menu left at the shop's layout gets it in its second row.
- **The mini app needs `APP_URL` on `https://`.** The bot's menu button keeps the address it was last set with: after
  the shop moves to another address, or the bot gets a new token, press «تنظیم دوباره دکمه منو» on the «آدرس مینی‌اپ»
  card, and give `@BotFather` the new address if the app is the bot's main mini app.
- Tools of your own that write through the panels' API: `GET` and `PATCH /mini-app` (the app's settings, answered with
  `menu_button_error`: why Telegram did not take the menu button, `null` when it did), `GET`, `POST` and
  `DELETE /mini-app/logo`, and `POST /mini-app/preview` (`user_id`: a read-only preview session as that customer, its
  token given once); a plan row and request gain `badge` (`bestseller`, `recommended`, `vip` or `null`), and a plan's
  and a category's row and request `emoji_id` (the premium emoji of the name, `null` for none) — a server's form takes
  it as a field of the new `FieldType` `premium_emoji`, whose `bound_to` names the name field it is for; a keyboard's
  actions gain `app`; `GET /tickets/{id}` now records that support read the ticket; `GET /backups`,
  `PUT /backups/auto`, `GET /backups/download`, `POST /backups/inspect`, `POST /backups/restore` and
  `GET /backups/kept/{name}` are new, and so are `GET /preferences` and `PUT /preferences/favorites` (the settings
  search's favorites) and the owner's `GET` and `PUT /api/admin/schedule` («زمان‌بندی کارها»: `ScheduleResponse`,
  `ScheduleRequest`); the bot's settings gain `report_backups`, `report_tests` and `report_deletions`; the report
  group's topics (`ReportTopicKey`) gain `tests`, `deletions` and `backups`; a website's settings gain `phone`
  (`WebsiteResponse`: whether it signs in by SMS, and whether SMS goes out for it) and `phone_login`
  (`WebsiteRequest`); a server's request and its test take
  `driver: hmpanel` (`ServerHmPanelRequest`: `auth_mode: token` alone, the `hmp_…` key as `api_token`, no username or
  password); `GET /settings/config` gains `groups.sms`, `PUT /settings/config/sms` saves it (`SmsNoneRequest`,
  `SmsIppanelRequest`), and `POST /settings/config/sms/test` and `GET /settings/config/sms/credit` are new.

### For website developers

- **A second door.** The shop's mini app opens the Store API under a store key of its own, on the shop's own address:
  the same customers, sessions, catalogue and rules. A token signed in through one door opens the other's customer
  endpoints. What one door alone has is marked `x-door` in the API description — `website` (its ways in, the phone's
  `POST /auth/phone` and `/auth/phone/verify` among them, its captcha, `POST /me/telegram/authorize`,
  `POST /me/identities/telegram`, `/google`, `/phone` and `…/phone/verify`, `POST /me/reauthenticate/phone`) or
  `mini_app` (`POST /auth/mini-app`, `GET /app/logo`, `PUT` and `DELETE /me/biometric`) — and is the router's `404`
  under the other key; `/admin/*` is the website's too, without the mark
  ([Store API: two doors](Store-API.md#two-doors)). Through the mini app's key, `DELETE /me/identities/telegram` is a
  `422` on `kind`: the Telegram account the app signs in with stays. `/admin/*` refuses a session the mini app's launch
  data signed in (a `403`), though its token comes through the website's key: the mini app is the customer side only.
- **Signing in by launch data**: `POST /auth/mini-app` takes `init_data` — `Telegram.WebApp.initData` as Telegram handed
  it, signed with the bot's token, at most a day old — and an optional `referral_code`. The session's `method` is
  `mini_app`, a strong way in, counted as proven when Telegram made the data
  ([Store API: signing in](Store-API-Sign-In.md#the-mini-app)).
- **A recent sign-in in the mini app**: `POST /me/reauthenticate` takes `{method: "mini_app", init_data}` (data at most
  15 minutes old) and `{method: "biometric", token}` — the secret `PUT /me/biometric` makes for the session (it needs a
  recent sign-in and a session the mini app signed in, a `422` otherwise; shown once, kept as a hash) and
  `DELETE /me/biometric` forgets —, both through the mini app's key only: through a website's they are a `422` on
  `method`. `GET /me` gains `session`: its `method`, whether it keeps a fingerprint secret (`biometric`) and
  `recent_until`; its `staff` is `null` through the mini app. A `method` of `preview` is a panel's look at the mini app
  as one of its customers (`POST /api/{panel}/mini-app/preview`): read only — a `403` on anything but `GET` or `HEAD` —,
  through the mini app's key alone, for 30 minutes; a website never sees one.
- **`GET /`** gains `shop.programs` (which of `test_accounts`, `wheel`, `lottery`, `gift_codes`, `loyalty`, `cashback`
  and `wallet_transfers` run now, and `reviews`: whether this door shows the reviews), `shop.phone_required`,
  `sign_in.mini_app`, and `app` — the mini app's title, colour, logo address, announcement, full screen and the shop's
  time zone; `null` through a website.
- **New endpoints**: `GET /sales` (the timed sales running, the soonest to end first), `GET /tutorial` (the bot's
  «آموزش», in Telegram's HTML), `GET` and `POST /test-account` (a free test, `404` while the shop gives none),
  `GET /wheel` and `POST /wheel/spin` (the shop draws the slice: `landed` is for the animation), `GET /lottery` (the
  nightly draw, `404` while it does not run), and `GET /subscriptions/{id}/qr` (the service's QR card as a JPEG; `503`
  when the server cannot draw it, `429` past 30 a minute). A free test and a spin first ask what the bot asks: a
  Telegram account linked to the customer's, their verified number while the shop requires one, and the shop's channels
  joined — `POST /test-account` and `POST /wheel/spin` are a `422` on `status` until then, and `GET /test-account` gives
  the same words as its `refusal`.
- **`PATCH /subscriptions/{id}`** takes `label` beside `auto_renew` — at least one of them; `null` or blank clears it —,
  and `StoreSubscription` gains `label`.
- **`badge`** on each plan (`StorePlan`): `bestseller`, `recommended`, `vip`, or `null`.
- **`seen`** on each of the customer's ticket messages (`StoreTicketMessage`): support has read it; `null` on support's.
- **`reference` and `held`** on each payment (`StorePayment`): `reference` is an online payment's tracking code at its
  gateway, as the gateway gave it — what the customer quotes to the gateway or to support —, `null` for every other way
  to pay and before its page opened; `held` is `true` while an online payment is held for support and still waiting
  (its order is paid no more meanwhile: send the customer to support), else `false`.
- **A store key that opens nothing** — its website or mini app switched off, the key replaced, an agent's shop closed —
  now answers its `404` with «این فروشگاه فعلا در دسترس نیست.» (it read «این فروشگاه وب‌سایت فعالی ندارد.»).
- **Reviews follow the door**: `/reviews` answers under the mini app's key while its own switch is on, and is a `404`
  while it is off, as under a website's.
- **Signing in by a code texted to a mobile**, while `GET /`'s new `sign_in.phone` is true: `POST /auth/phone`
  `{phone, captcha?}` (its captcha action `phone_sign_in`) answers `202` `{sent, expires_in, resend_in}` whether or not
  the number has an account, and `POST /auth/phone/verify` `{phone, code, referral_code?}` signs in as the other ways do
  — the session's `method` is `phone`, a strong way in. A signed-in customer adds a number with
  `POST /me/identities/phone` and `…/phone/verify` (another account's number is a merge offer, whose `account` gains
  `phone`), removes it with `DELETE /me/identities/phone`, and proves it again with `POST /me/reauthenticate/phone`,
  then `POST /me/reauthenticate` `{method: "phone", code}` — all but the removal the website's (`x-door: website`).
  `StoreCustomer`'s `phone` is now any verified mobile, a way in while the website signs in by SMS. The admin API's
  strong sign-in takes `phone` too: its `WWW-Authenticate` names `acr_values="telegram google phone password_2fa"`
  ([Store API: signing in](Store-API-Sign-In.md#a-code-by-sms)).

## Version 0.7.2

### Fixed

- **A shop whose tables have a prefix** (`DB_PREFIX`, «پیشوند جدول‌ها») can open «اکانت تست» and the referral
  program's lists of referrers and of the customers they brought again: each stopped with a server error, its database
  query naming a table without the prefix.
- **The release notes' links** on GitHub's release page lead to the pages they name, as the release has them.

## Version 0.7.1

### Security

- **PHP with known security holes is refused.** The shop needs PHP 8.3.36, 8.4.27 or 8.5.12, or a later release of
  the same branch: the releases that closed two critical holes through which anyone who can reach a site could run
  their own code there (CVE-2026-109618 and CVE-2026-109619, 21 October 2026). On an older release
  ([what you need](Installation.md#what-you-need)):
  - the installer stops and names the release to move to;
  - the panel's update installs no release;
  - a strip over every page of the owner's panel says so while the shop runs on it («PHP این هاست … حفره امنیتی جدی
    دارد…»);
  - below 8.3.36, the shop does not start at all.
- **PHP 8.2 is no longer supported**, though PHP still patches it until the end of 2026: a shop on it moves to PHP
  8.3.36 or later before this release. CI runs the suite on PHP 8.3, 8.4 and 8.5.
- **Every dependency on its latest patch.** The PHP packages — Illuminate 12.70, Guzzle 8.3, Symfony 7.4.21, Carbon
  3.15, Monolog 3.12.1 and the rest — have no known advisory against them. The tools that build the panels and run
  their tests never reach a shop: Vite 8.3.5 (GHSA-rq7h-c2jc-7f22, GHSA-vfpm-58rq-9qcg, GHSA-9jrq-w75r-8gcw, and
  launch-editor's GHSA-587h-7wmj-h5pm, GHSA-r825-w8mm-5pxw and GHSA-698v-4r3x-3vcv), happy-dom 21.0.4
  (GHSA-834v-8h66-3h79), source-map-js (GHSA-68fv-2mgg-jv7q) and zod (GHSA-mrhx-c7xc-m3w5).

### Changed

- **The amount to transfer to a card is in Rial**, ten to the Toman, as Iran's banks count. The card's message still
  reads the price in Toman, and gives the amount to transfer in Rial — «💰 مبلغ: 1200000 ریال» for a price of 120,000
  Toman —; «📋 کپی مبلغ (ریال)» and a tap on it copy `1200000`. The same goes for an online payment's card. In
  «متن‌های ربات», `%amount_rial%` is that amount; `%amount_digits%` is still the Toman.

### Fixed

- **Rows written outside AmoBot without a time** — imported, or added by hand in phpMyAdmin, with no `created_at` or
  `updated_at` — no longer stop a page of the panels with a server error. The customers, orders, payments, services,
  tickets, plans, the dashboard and the rest list them, the missing time as «—»; so do the bot's wallet history and
  ticket messages. The shop's website gets such a time as null.
- **A required channel with no way in** — its handle and invite link taken out by hand — no longer stops the channels
  list. The list says it has no link to join by, and the bot asks no one to join it. «بررسی دوباره» gets a public
  channel's handle back, or a private one's invite link once the bot is an admin there.
- **A broadcast run edited by hand** to name no message or no audience is cancelled at its next batch, as one whose
  admin is gone already was, instead of failing every minute; its progress message reads «—» for the audience. Such a
  run — or an unpin run left without its source — no longer stops «پیام همگانی»'s list, which shows what is unknown as
  «—».
- **A database the shop cannot reach** — stopped, out of reach, refusing `config.php`'s credentials, or out of
  connections — no longer gives a bare server error: every page of the panels says «دیتابیس فروشگاه در دسترس نیست…»
  (a `503`). Its log line holds the database's own words, without a trace.
- **On PHP 8.5**, drawing a service's QR card or shrinking an uploaded picture no longer writes a deprecation notice to
  the log.
- **Renewing a service without a plan** — added by its link, or built — offers its plans by category, as «خرید اشتراک»
  does, instead of every plan on its server in one list. When they are in more than one category, a button per category
  comes first — only those with such a plan, «سایر پلن‌ها» last —, then that category's plans; «بازگشت» from a plan's
  checkout leads back to them. A new text in «متن‌های ربات», «انتخاب پلن تمدید در دسته», heads a category's plans.
- **A plan's dialog** scrolls only as far as the tab shown: every tab was as long as the longest, so a short one ended
  in blank space. The dialog keeps its height as the tabs change, its buttons at its foot.

### Upgrading

- **Check the host's PHP first**, in cPanel › *MultiPHP Manager* or *Select PHP Version*: at least 8.3.36, 8.4.27 or
  8.5.12 on its branch. From 0.7.0, the panel's update refuses a PHP older than 8.3.36 — PHP 8.2 among them —, and a
  release put in place by hand does not start on one. On an older 8.4 or 8.5 release, 0.7.0's update still installs
  0.7.1; its strip then names the release to move to, and no later release installs until you do.
- **An owner's own card texts** — «راهنمای کارت به کارت» or «کارت پرداخت آنلاین» reworded in «متن‌های ربات» — that show
  the amount as the default did, `<code>%amount_digits%</code> تومان`, are changed to `<code>%amount_rial%</code> ریال`
  by the upgrade, in every shop; the rest of their wording stays. Any other `%amount_digits%` there is left as written:
  it is still the Toman, which a banking app does not take.

### For website developers

- **`amount_rial`** beside `amount` in a checkout's `transfer` and `link`: the same sum in Rial, ten to the Toman — the
  digits a banking app takes. Copy it for a transfer; show `amount` as the price.
- **`created_at` and `updated_at` may be null** wherever the Store API sends them, for a row written outside AmoBot
  without them: show such a time as unknown.
- **A broadcast's `mode` and `audience` may be null** in the admin API's `GET /admin/broadcasts`, for a run edited by
  hand to name no audience, or an unpin run left without its source.
- **A `503` with «دیتابیس فروشگاه در دسترس نیست؛ …»** answers any request while the shop's database cannot be reached.
- **`category_id`** on each plan of `GET …/renewal-plans`: the category it is listed under, as `GET /plans` groups the
  catalogue (null for «سایر پلن‌ها»), and the list now comes in that order. Show a service's plans by category, as the
  bot does.

## Version 0.7.0

### Added

- **Plisio, crypto payments** («افزودن روش پرداخت» › «Plisio», in both panels) — the customer pays a coin of their
  choice on Plisio's page (Tether, TRON, Bitcoin, TON… as you switch them on at Plisio), and the order is delivered
  once Plisio confirms it on its chain ([Payment methods](Payment-Methods.md#a-method-no-longer-installed)). Its settings are your secret key
  (kept encrypted), how many Toman a US dollar is — each order is asked of Plisio in dollars at your rate, which you keep
  up with the market — and, if you wish, the coins offered. A coin seen on the chain and awaiting its confirmations is
  waited for; a payment the customer switched to another coin is found all the same; an invoice that expired with money
  on it is held for you. Plisio calls a shop on https at once and sends its customers back to it.
- **AqayePardakht** («افزودن روش پرداخت» › «آقای پرداخت») — online payment with any Iranian bank card through Shaparak.
  Its one setting is the gateway's pin (kept encrypted; `sandbox` is its test service, where no money moves but a
  payment still delivers its order) ([Payment methods](Payment-Methods.md#aqayepardakht)). «💳 پرداخت» opens a short
  page on the shop's own address with «ورود به درگاه پرداخت», since Shaparak opens the bank's page only for a visitor
  from the domain registered for the gateway (the shop's); the customer comes back to a page of what came of it, and
  the order is delivered and they are told once.
- **Variza** («افزودن روش پرداخت» › «واریزا») — card-to-card that Variza confirms by itself from your bank's text
  message ([Payment methods](Payment-Methods.md#variza)). Its settings are your API key and webhook secret (both kept
  encrypted) and the destination card, typed as «تصادفی» (one of your cards), a card's last four digits, or «واریزا»
  (Variza's own cards, paid out to you in Tether) — or as Variza names them, `random` and `variza`. Variza answers no
  question about a payment: the shop believes only the webhook it signs with your secret, at `/payments/webhooks/variza` (the method's form shows the address), and a webhook naming
  another sum is held for you.
- **Dates in the bot's texts** — «متن‌های ربات» takes Telegram's `<tg-time unix="…" format="…">…</tg-time>`: a moment
  the customer's own app writes in their language and time zone, relative to now or as a weekday, a date and a time,
  as `format` says; its words show where a date cannot. The editor and its preview read it as Telegram does
  ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md#what-telegram-refuses)).
- **«نگه داشته شده» on the payments screen** — a tab of the online payments held for support and still waiting, after
  the receipts to review ([Payment methods](Payment-Methods.md#a-payment-held-for-you)).

### Changed

- **«حذف سرویس» waits for the service's open order**: while an order of the service is unpaid, being delivered, or
  failed and waiting for a retry, the panels do not offer it and the shop refuses it, naming the order («سفارش #… این
  سرویس هنوز تمام نشده است …»). Deliver, cancel or refund that order first.
- **A service with no end date can be renewed at any time**: of «آستانه مجاز تمدید», only «درصد حجم مانده» holds it
  back, when it is set and the service has a traffic limit. Before, a threshold of days alone kept it from renewing.
- **The panels while the browser is offline**: every change fails at once, and the strip at the top says «اتصال اینترنت
  قطع است؛ تا برگشتن آن صفحه‌ها به‌روز نمی‌شوند و تغییرها ذخیره نمی‌شوند.». Before, some changes waited and were
  sent minutes later, when the connection came back.
- **What you type in a settings card or a server's «تنظیمات اتصال» stays** when the same card or server is saved
  somewhere else (another tab, another browser): the card says so, saving puts your version in place of the new one,
  and «دیدن نسخه تازه» drops yours for it. Before, the new copy replaced what you had typed.
- **The cron line for cPanel, ready to copy**: «تنظیمات پنل › پیشرفته» shows it beside the cron address («کپی خط
  Cron», `curl -fsS <the cron address> > /dev/null`), for cPanel's Cron Jobs form at once per minute; the installer's
  last step points to it.
- **Agents read «پشتیبانی فروشگاه اصلی»** where their panel said «مدیر فروشگاه اصلی», and a plan kept from their shop
  reads «پنهان‌شده توسط پشتیبانی».
- The panels' hints say a customer is told «در تلگرام یا با ایمیل» where they said in the bot: a customer of the website
  alone gets an email.
- The default text «منتظر رسید» tells the customer to send /menu for anything else («لطفا عکس رسید پرداخت را بفرستید.
  برای کار دیگری /menu را بفرستید.»), since no menu is shown under it. A text you changed stays as you wrote it.
- Removing the bots' webhook («تنظیمات پنل › ربات تلگرام») now says to press «ثبت Webhook» to receive messages again,
  not to run a command on the server.
- An agent's end date typed in a form that had none ends at 23:00 of that day, as a discount code's or a sale's end
  does (it was the day's first hour).
- On a phone, a dialog no longer opens the keyboard by itself unless typing is what it is for, and its ✕ is larger.
- Ratings are drawn as five stars everywhere in the panels, the reviews and the tickets alike.
- The installer's requirements list gd as optional: without it a service's link goes as text, with no QR card.
- The logs no longer show a key an address carries in its query (`…?api_key=…`).
- **The panels on a phone**: a list keeps its title, its amount and its controls, and what else a row needs (its status
  first) goes under its title; fields are 16px, so the phone does not zoom in as you type; buttons, menu items, tabs,
  filter pills, switches, «تنظیمات پیشرفته», the dashboard's «نیازمند توجه» rows, fields and selects are a finger's
  44px, and the ▲▼ arrows 32px and 12px apart; on a sheet, only the title and ✕ stay at the top — the description
  scrolls with the rest —, and the save, like a receipt review's decisions, stays in sight at its very foot, nothing
  scrolling by beneath it; the dashboard's figures go two to a row; and the screens fit a phone 320px wide.
- **The panels on a tablet**: the long lists — customers, payments, orders, services, tickets, plans — keep to the
  columns that matter and fit without scrolling sideways; their other columns come back on a computer's wider screen.
- **The dark theme**: form fields' borders and the filters are easier to see, and so is a refused field's red border.
- **The dashboard's words**: «وضعیت سیستم» names the scheduler «کارهای زمان‌بندی‌شده» (it said «Scheduler») and a bot
  that polls «پولینگ» (it said «bot:poll»); a bot without a token reads «وصل نشده» and one that gets no messages «مشکل
  دارد», as the agents list says of an agent's bot (they read «راه‌اندازی نشده» and «خاموش»; «دریافت پیام‌ها» in
  «تنظیمات پنل» says «مشکل دارد» too); a figure with nothing to compare against says «دوره قبل رقمی برای مقایسه نداشت».
- **Who decided** a payment, a review or an agency request, wrote a wallet's line or an agent's traffic line, answered a
  ticket, made an order by hand, or started a broadcast, a grant of days or traffic or a move of a server's services
  reads as the admin's name — their first and last name, as their account has them —, in your panel and in an agent's;
  for an admin whose account shows no name, their `@handle`, else «کاربر #12», «نماینده #3» or «شناسه تلگرام …» instead
  of `user#12` or `tg:…`. A Telegram first name of nothing but invisible characters counts as no name.
- **A customer without a name** is shown by their `@handle`, with their Telegram id under it, where the panels said «بدون
  نام» (it stays for a customer with no handle either).
- **Digits in the panels' hints**: a bound or a value as you would type it is in Latin digits («حداکثر 100 درصد», «0»,
  «3.1»), a quantity in Persian ones («قیمت هر کاربر برای ۳۰ روز»).
- The search boxes say what they find in fewer words — the users list's «نام، نام کاربری، ایمیل، موبایل یا شناسه», the
  payments' «شماره پرداخت، سفارش یا مشتری», the referred customers' «زیرمجموعه یا معرف: نام یا شناسه» —, with no stray
  comma («کد یا یادداشت آن») and no browser spelling marks under what you type; a search box is right to left while
  empty; a website's stored secret shows as «••••••••».
- **A wallet top-up's refund takes back the referral commission it earned**: out of the referrer's wallet, with a line
  of its own in their history («برگشت پورسانت زیرمجموعه (پرداخت #…)») and a word to them; while the referrer's wallet
  no longer holds it, the refund is refused («پورسانتی که این شارژ برای معرف مشتری آورد خرج شده است: …»). A purchase's,
  a renewal's or an extra's refund leaves the commission: that money stays in the shop, as the customer's wallet credit
  ([Referrals](Referrals.md)).
- **A refunded order gives its discount code's use back.** A code used only in refunded orders still cannot be deleted
  — switch it off instead. «حذف» on a code an order keeps, used or refunded, now says at once that it is kept and why
  («این کد ۳ بار در سفارش‌ها استفاده شده و برای سابقه می‌ماند؛ …», «این کد فقط در سفارش‌هایی آمده که بازپرداخت
  شده‌اند؛ …»), with «بستن» alone, where it asked first and was then refused.
- **A refunded purchase no longer counts as bought**: its customer pays the first-purchase price again and may use a
  first-purchase-only code, and it counts for no referral gift or plan reward, nor for the fake-referral alert or the
  lucky wheel's rule of buyers only. Free test accounts still count it: a customer who once had a paid service is no
  newcomer there.
- **A discount code whose use the customer's own unpaid order holds** is refused saying so — «این کد تخفیف روی سفارش
  پرداخت‌نشده دیگری از شما ثبت است (سفارش #…)؛ آن سفارش را پرداخت کنید، یا صبر کنید تا مهلت پرداختش تمام شود و کد آزاد
  شود.» — where it said the code's uses were spent.
- **An online payment its gateway closes after saying money had come in on it is held for support at once**; the shop
  went on asking about it for 48 hours first ([Payment methods](Payment-Methods.md#a-payment-held-for-you)).
- **The dashboard's «نیازمند توجه»** counts only what waits on you — receipts, held payments, failed deliveries, tickets
  and reviews waiting, failing servers, an agent's selling or traffic notice —: «… مورد منتظر اقدام شماست», and with
  nothing waiting «همه‌چیز مرتب است» alone. What waits on customers — services ending soon, unpaid orders — is listed
  under «در انتظار مشتری», uncounted. A server you switched off is no longer among «سرورهای دارای خطا».
- **Lifting an agent's passed end date** no longer reopens a shop that missed last month's minimum and is short of it
  this month too: it stays suspended, now for the minimum, and the agent and the report group are told so
  ([Agency](Agency.md)).
- **The shop's admins on the website need «پلن‌ها و دسته‌بندی‌ها»** (the `catalog` grant) to add, change, reorder or
  delete a customer group, and to add a customer to a «همکار» group, whose members pay the agents' prices; the plain
  groups ask none ([Website](Website.md#the-shops-admins)).
- **A server's stored panel secret is tied to its proxy and its TLS check** as to its address: changing the proxy's host
  or port, or «بررسی گواهی TLS», asks for the password, token or TOTP key again («آدرس پنل، پراکسی یا بررسی گواهی TLS
  عوض شده است؛ … را دوباره وارد کنید.»); switching the proxy off keeps it, and a proxy host typed again in other letter
  case asks nothing. Likewise the main bot's token is asked again when «آدرس API تلگرام» moves to another address: a
  kept token never goes to an address it was not saved for.
- **A stored secret's hint** shows its last four characters only for a secret of 12 characters or more; a shorter one
  shows «••••••••».
- **The wallet's buttons**: «➕ افزایش موجودی» comes first, on the right, and «💸 انتقال موجودی» beside it.
- **The test account screen's servers** take their colour and row width, as a purchase's locations do.
- **A server's last error** reads as what to fix, with the technical detail — the panel's own words, or cURL's — on a
  line of its own under it, left to right: beside «خطا در اتصال» (ⓘ) on the servers list and on the server's «وضعیت».
  On one line, each scrambled the other.
- The lucky wheel's, the extras' and custom services' settings hold their fields while switched off, as the other
  programs' do.
- The light theme's red border is darker: a refused field and a danger button stand out on every surface.

### Fixed

- **In the bot**
  - **A checkout takes only the price it showed**: the wallet and «🎁 دریافت رایگان» pay the price on screen; a price
    that changed since (a sale ended, a first purchase paid elsewhere) draws the checkout again, at the new price, first.
    So does a tap on an older checkout's message while another checkout is on screen.
  - **Amounts typed with words**: «۵۰ هزار» is 50,000 Toman (it read 50), «۲ میلیون» 2,000,000, and «۲ هزار گیگ» 2,000
    GB. Each step takes its own unit after the number — «تومان», «گیگ», «روز» or «کاربر», and forms like «۲۰ گیگی» or
    «۲ نفره» —; any other word («۵۰۰ ریال», «۲ ساعت», «۲۰ روز» where GB are asked) is refused instead of being read in
    the wrong unit. «میلیون» is for money alone, and days and devices take no «هزار».
  - **A service that is no longer the customer's**: «تغییر لینک», «تمدید خودکار», a renewal or an extra pressed on a
    service just handed to another account is refused, and nothing of the new owner's service changes — «تغییر لینک»,
    a renewal or an extra says «این سرویس همین حالا به حساب دیگری منتقل شد.» where the bot said something went wrong.
    A service its panel lost shows only «⬅️ بازگشت به لیست سرویس‌ها».
  - **Rows of buttons read from the right**, the first on the right: the top-up amounts, the extras' and the custom
    builder's amounts, an agent's traffic amounts, and the ways to name the service and the renewal methods at checkout.
  - **The QR card**: a small background is drawn larger so the code stays readable; a link too long for a code, or a
    card Telegram will not take, sends the service as text. The customer always gets their link.
  - A receipt sent as several pictures at once (an album) is its first picture, the others passing without a reply; a
    ticket message sent as an album with words is one message; a ticket whose last message is long now opens.
  - A menu whose buttons all belong to programs switched off shows the built-in menu instead of none.
  - A required channel is no longer marked broken because Telegram could not answer for one customer: that customer is
    let through.
  - A client name the customer types with Persian digits is accepted.
  - **A number, a command or a handle in a Persian line reads the right way round** in Telegram: an order's, a
    ticket's or a broadcast's number after Persian words («سفارش #12», «تیکت #37»…) in the default texts, the report
    group, the broadcasts' progress and the wallet history; /menu, /newbot, `@BotFather` and `@userinfobot` in the default
    texts and the bot's own messages about a token or /broadcast; and a handle after Persian words — the other customer
    of a transfer, an agent's bot, support's contact, and a customer or an admin in the report group. A text you changed
    keeps your wording, and a handle or a number the bot fills into it (`%name%`, `%bot%`, `%contact%`) reads right there
    too ([numbers, commands and handles](Bot-Texts-And-Keyboards.md#numbers-commands-and-handles)).
  - **A list too long for one keyboard is paged** with «بعدی» and «قبلی» — more than 90 categories, plans, a plan's
    locations or plans to renew on, more than 20 test servers: Telegram takes no keyboard of more than 100 buttons.
  - **An order that is no longer the customer's first purchase** — made at a first-purchase price or with a
    first-purchase-only code, another purchase of theirs paid before it — fails as it is delivered (the code is checked
    again then too), and its customer is told why: «⚠️ پرداخت سفارش #… ثبت شد، ولی این سفارش با قیمت یا کد تخفیف خرید
    اول ثبت شده بود و خرید دیگری از شما زودتر پرداخت شد؛ پس دیگر خرید اول شما نبود و انجام نشد.» — where they were told
    support would finish it.
  - **A renewal or an extra paid for a service support handed to another customer meanwhile** is never delivered, and
    its customer is now told so, and that support settles the payment with them: «⚠️ پرداخت سفارش #… ثبت شد، ولی
    سرویس … پیش از انجام آن به حساب دیگری منتقل شد و دیگر سرویس شما نیست؛ پس چیزی به آن اضافه نشد.» — in the bot and
    among their website notices, by email when Telegram cannot bring it —, where they were told support would finish it.
  - The extras' price per unit for an amount typed, and the amounts a refusal lists, are the customer's own after their
    automatic discount, as the buttons are.
- **The report group and broadcasts**
  - **An admin's press or reply in a busy group is no longer ignored**: the bot's flood guard (more than 20 updates in 10
    seconds) counts only what is meant for it there — a press, a command, a reply to it —, not the members' talk.
  - An agency request whose approval is refused (its end past the last day the shop keeps) keeps its buttons, the
    reason in a popup.
  - A receipt from a customer who blocked the bot no longer stops the report group's queue: it arrives as text, with
    «🖼 تصویر کپی نشد؛ در پنل مدیریت دیده می‌شود.».
  - A broadcast whose admin's account is gone, or has no Telegram any more, ends «لغوشده» instead of staying «در حال
    ارسال».
- **Payments and orders**
  - **A receipt rejected at the moment it is approved stays rejected**: the approval — from a panel, the report group or
    the review window — is refused with «این پرداخت همین حالا به شکل دیگری تعیین تکلیف شد.».
  - **A slow delivery is never delivered twice**: a delivery still at work on a slow panel was taken for a dead one
    after 10 minutes and started again. A delivery now keeps its order fresh as it works; one whose process died is
    resumed after 18 minutes of silence, and a paid order nobody started delivering after 10.
  - **A prize's service whose delivery broke counts as given** (the lucky wheel, the nightly draw, a gift code, a
    referral plan reward): it waits for support's retry in «نیازمند رسیدگی» and is never given a second time.
  - An automatic renewal never charges a customer for a service they handed to someone else a moment before.
  - A refund refused because another order holds the service says what to do with that order: cancel it, wait for its
    delivery, or refund it first.
  - The payments screen names a renewal's or an extra's server (its service's).
  - A card payment first sent to support's private chat and later shown a card gets a new random sum when its own has
    become another payment's, so their receipts are told apart.
  - The page a gateway sends the customer back to, and the shop's page that leads on to the bank's, read the order's
    number the right way round («سفارش #12»), and so does the order's description on the gateway's own page.
- **Discounts and rewards**
  - **The nightly draw** enters the purchases since the previous draw (at most 48 hours; the first draw, the last 24),
    so moving its hour never enters a purchase twice nor leaves one out; its settings say so.
  - **The plan reward** («جایزه دعوت») counts each newcomer's purchase at its place: two at the same moment no longer
    share or skip a milestone, and a milestone whose service could not be given comes with the next purchase.
- **Services and VPN panels**
  - **No service ends after 17 January 2038 («۲۸ دی ۱۴۱۶»)**, the last day the shop's dates hold: a purchase, a service
    built, a renewal, days given by support or an agent's term that would end later is refused before anything is
    charged («تاریخ پایان سرویس نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد؛ مدت کوتاه‌تری انتخاب کنید.»), where it failed with a
    server error. Extra time offers no more days than that; a mass gift skips a service it would carry past it; a prize
    of such a plan, or a test on such a server, is not given; automatic renewal is not offered for such a service,
    whose customer is reminded of its end instead; and an online payment page a gateway dates past it no longer fails.
  - **A change the panel made but whose answer was lost** — it timed out, or reading it back failed — is found on the
    panel and counted once: a purchase, a renewal, an extra, support's extension, a grant or a refund is no longer
    counted failed, nor given twice on a retry.
  - A switched-off service moved to another server stays switched off: its new client was made switched on.
  - The periodic sync goes on past a client its panel answers badly for; before, that client stopped its server's sync.
  - 3X-UI: a change after the panel's session expired signs in again once instead of failing; a subscription path of
    `/` gives working links; a panel address that is redirected (http for an https panel) is said so, with where it
    leads, instead of as an answer the shop cannot read.
  - PasarGuard: a deadline the panel writes as a number is read, `expire: 0` is no deadline, and users are read past
    the first page when the panel gives no total.
  - An inbound with a very long name or tag is kept, cut short; a proxy's address and a panel's address and port typed
    in Persian digits are read; a plan's inbound that is no id is refused («شناسه اینباند انتخاب‌شده درست نیست»).
- **The panels**
  - **A credit, an adjustment or an answer sent again is made once**: pressing «افزایش موجودی»/«کاهش موجودی», «افزایش
    حجم»/«کاهش حجم» or «ارسال پاسخ» again after the panel got no answer no longer credits, adjusts or answers twice —
    each change goes with a key the shop remembers.
  - **A confirmation pressed twice sends once** — a delete, an agent suspended or revoked, receipts rejected in bulk, an
    update, the webhook: it is held until its change is done.
  - **A server's page never takes on another server's form**: going from one server's page to another's kept the first
    one's unsaved connection settings, which saving then wrote onto the second.
  - «انتقال به مشتری دیگر» refuses a handle typed by mistake («`@sara1990`») instead of reading the digits in it as the
    id 1990.
  - Ticked payments that leave the list (another filter, decided elsewhere) are unticked, so a bulk action acts only on
    what is shown; «ساخت کپی» pressed twice makes one copy, shown right after its plan.
  - The bot texts editor reads a wording as Telegram does: an attribute name in capitals, or an entity Telegram does not
    read (`&nbsp;`), is refused with why, since Telegram would show it as typed; the preview draws the parts filled
    with other texts as the bot sends them. A wording that would show nothing — only spaces or invisible characters,
    such as a no-break space — is refused as empty («متن نمی‌تواند خالی باشد.»), and its counter says 0.
  - A bot-settings field you changed while its program is switched off no longer locks under your typing — even typed
    back to what it was — until you switch the program on, save or revert.
  - A row's number («#12»), a slash command, a handle or another Latin word inside a Persian line keeps its place — in
    a wallet's or an agent's traffic history, the shop's refusals and the shop picker's «نماینده: #3» too —, and a
    typed price's preview («۵۰ هزار») reads it as the shop will. The browser tab's title reads them the right way round
    too, with no stray box or gap. A search with a number pasted from a bot message — which carries an invisible mark
    before its «#» — finds its row, and the bot texts' search finds «سفارش #» or «/menu» in the default texts.
  - «ادامه با حالت نجات» is offered only while a move waits for the old server's panel: a rescue cannot help when the
    new server's is down.
  - A gift code's last day, a discount code's or a sale's start and end, and an agent's end date after 17 January 2038
    («۲۸ دی ۱۴۱۶») are refused, naming that day; before, the database refused them with a server error.
  - A failed «تلاش دوباره» keeps its message and spins while it tries again; a refresh that fails keeps the page and
    what you typed; a page that could not load offline offers to try again; and the panel no longer reloads itself over
    and over after an update while offline or when the browser blocks its storage.
  - A payment method's form shows its gateway's notes — Variza's webhook address among them — when adding it, as when
    editing it.
  - Smaller ones: «متن پیش‌فرض» and resetting the QR background ask first; «باز کردن فروشگاه» on «نمایندگان» closes
    its menu before asking about unsaved changes, a question that could not be answered under it; the review dialog no
    longer calls a payment made outside the shop the wallet's; «−۰» reads «۰», and 1,024 of a unit reads as one of the
    next; a list asked for a page past its last shows the last; the users list's filter by a deleted group reads «گروه
    حذف‌شده»; a customer's services list drops the one they just handed away.
  - A picture refused for its format says «تصویر باید JPG، PNG یا WebP باشد.» with the formats in order in a
    right-to-left line.
- **Agents**
  - An agent's shop refuses new orders and gifts from the moment its selling is suspended; a bot no longer sells on for
    a few seconds.
  - A traffic purchase refused for its amount names both bounds («حجم باید بین ۱۰ و ۱۰۰٬۰۰۰ گیگابایت باشد.»), where it
    named the least alone.
  - A traffic purchase that reaches the month's minimum lifts the suspension at once, even when the shop was suspended
    while it was being delivered.
  - An agent's panel no longer reloads its screens when another shop changes something.
  - A line of an agent's terms in the bot («پایان نمایندگی», «کف خرید ماهانه»…) whose text you emptied no longer
    leaves a blank line.
- **The website**
  - **Security**: the shop's admins on the website can no longer change an admin's or an agent's customer groups, their
    own included, nor switch «همکار» on for a group an admin is in — either would set an admin's prices. The panels
    still can. The second is refused naming the group («گروه «…» حساب یکی از مدیران فروشگاه را دارد؛ «همکار» کردن آن
    فقط از پنل ممکن است.»).
  - **Security**: merging two accounts no longer brings a «همکار» group into an admin's or an agent's account — the
    other side's «همکار» groups are left behind.
  - An invite code typed with Persian digits at sign-up is read.
- **Running the shop**
  - **Security**: a `TRUSTED_PROXIES` range whose length was missing or mistyped trusted every address; an entry the
    shop cannot read now trusts nobody.
  - Signing in at the address of a shop that was deleted (an old tab) no longer counts as a failed sign-in towards the
    login's lockout.
  - A `config.php` written by hand gets its `APP_KEY` when the installer finishes, if it had none.
  - The cron address's answer lists a shop's task as run only when it went through in at least one shop.

### Upgrading

- **The database gains a request key** on each wallet line, each agent's traffic line and each ticket message — what the
  panels send with a credit or debit, a traffic adjustment or a ticket's answer, so one sent again after a lost answer
  is made once. The panel's update runs this upgrade by itself (after an upgrade by hand, «ادامه به‌روزرسانی» does);
  the lines written before keep no key. Since it changes the database, going back to 0.6.0 afterwards takes your backup
  ([Upgrading](Upgrading.md)).
- **The shop's admins on the website** get a 403 for an admin's or an agent's groups and for switching «همکار» on for a
  group an admin is in; what they set before stays. Look over who is in your «همکار» groups on the users page. The
  customer groups — and adding a customer to a «همکار» group — now ask «پلن‌ها و دسته‌بندی‌ها» under «مدیران سایت ›
  کارهای بیشتر»: switch it on for admins who manage them.
- A server whose proxy or «بررسی گواهی TLS» you change asks for its panel's secret again; a stored secret shorter than
  12 characters shows only «••••••••».
- A gift code, a discount code, a sale or an agent's end date can end no later than 17 January 2038 («۲۸ دی ۱۴۱۶»),
  the last day the database's dates hold — and so can a service: a plan, a renewal or a gift that would end one later
  is refused.
- A QR background already uploaded that is a banner (its long side more than 20 times its short side) makes no card:
  services go as text until you upload another. Such a picture is refused from now on.
- A bot text saved before with an attribute name in capitals or an entity Telegram does not read (`&nbsp;`) is sent as
  before, Telegram showing it as typed; the editor refuses it the next time you save that text.
- Plisio answers only a shop whose domain is verified there and whose host's IP is in its «Request IP»; it calls the
  shop back at an `https://` address.
- AqayePardakht's gateway must be registered for the domain of the shop's address («آدرس سایت», `APP_URL`).
- Variza sends its webhooks to the `callback_url` in its profile: set it to the address the method's form shows
  (`https://<the shop's address>/payments/webhooks/variza`); the shop's address must start with `https://`.
- Tools of your own that write through the panels' API: a Plisio method's request is `api_key`, `usd_rate` and
  `currencies`, an AqayePardakht method's `pin`, a Variza method's `api_key`, `webhook_secret` and `card` (each with
  `label`, the bounds and `enabled`), and a row never returns a key, a pin or a secret. A payment row's `gateway` may be
  `plisio`, `aqayepardakht` or `variza`. An id sent as `true` is a 422, no longer read as 1, and so is a reorder's
  `ids` entry that is not an id; deleting a service while an order of it is open is a 422 on `status`. A move of a
  server's services gains `waiting_on`, a bot text's variable `html`; `CustomerGroupRef`, `RewardPlanRef` and
  `RewardServiceRef` are one schema, `NamedRef` — the JSON is the same, but generated types change their name. A
  server row's `last_error` is the diagnosis alone, and its technical detail is apart in a new `last_error_detail`
  (`null` when there is none). A
  wallet's credit or debit (`POST /users/{id}/wallet`), an agent's traffic adjustment
  (`POST /agency/agents/{id}/traffic`) and a ticket's answer (`POST /tickets/{id}/messages`) take an optional
  `Idempotency-Key`: sent again with it, the request answers with what the key did — the wallet's `200` where the
  first was a `201` — and changes nothing twice; the same key with another request is a 422 on `idempotency_key`. A
  payment row, a review row, a wallet line, a ticket's message, an agency request, an agent's traffic line, a
  broadcast, a server's grant, a mass grant and a move of a server's services gain `reviewer_name`, and an order made
  by hand `manual.by_name`; a discount code row gains `deletable` (false while an order but a cancelled one names it:
  its delete would be a 409); the payments list takes `status=held` and its `meta` counts `held`; the dashboard's
  `attention` gains `held_payments`.

### For website developers

- **`expected_amount`**, an optional field of every ordering request but a top-up (`POST /orders`,
  `POST /custom-services/orders`, a renewal, extra traffic, time or devices): the amount the customer was shown, in
  whole Toman. When the price is another by the time the request arrives — a sale ended, a first purchase paid in the
  bot meanwhile —, the request is a `409` on `expected_amount` that names the price now («قیمت این سفارش تغییر کرده و
  الان … است؛ اگر هنوز می‌خواهید، دوباره پرداخت کنید.»), and nothing is ordered. Send it with every order
  ([the price shown](Store-API-Buying.md#the-price-shown)); left out, the order is made at the price of the moment, as
  before.
- A checkout's `link.url` may be a page on the shop's own address that leads on to the gateway's (AqayePardakht's: the
  bank's page opens only for a visitor from the domain registered for the gateway, the shop's). Open it as any `url`.
- `POST /auth/nonce` is a 422 while neither Telegram nor Google sign-in is on for the website («ورود با تلگرام و Google
  برای این وب‌سایت فعال نیست.»): no sign-in would take its nonce.
- A JSON `true` sent where a number belongs (an id, an amount) is a 422 on its field, no longer read as 1.
- **An invisible left-to-right mark** (U+200E, `‎` in raw JSON) now comes before an «#N» or an «`@handle`» that
  follows Persian words in some of the shop's words, so they read the right way round on a right-to-left page: refusals
  that name an order or a location (an order no longer open, a payment held for support, a discount code another order
  of the customer's holds, a location not available), an order's `note` while its payment is held, the notices' `text`
  (worded as the bot's texts), and a wallet transfer's line («انتقال موجودی به …», before the other customer). Show
  them as they are; where you compare or search such words, drop the mark first.
- A request with a method its address does not take is a 405 with an `Allow` header naming the methods it does take.
- A `referral_code` in Persian digits is read.
- **The extras' prices as the order charges them**: `GET /subscriptions/{id}/extras` gives each kind an `offer_price`
  (one unit's, after the customer's automatic discount) and a `discount` (in a plan's shape), and each option an
  `offer_price` — what its order charges: show it, and send it as `expected_amount`
  ([extra traffic, time and devices](Store-API-Buying.md#extra-traffic-time-and-devices)). The listed prices were the
  shop's, so a customer with an automatic discount sending them met the `409`. An amount not on offer is refused
  listing the customer's own prices.
- A purchase, a service built or a renewal that would end its service after 17 January 2038 («۲۸ دی ۱۴۱۶») is a `422`
  with no field («تاریخ پایان سرویس نمی‌تواند بعد از ۲۸ دی ۱۴۱۶ باشد؛ مدت کوتاه‌تری انتخاب کنید.»); extra time offers no
  more days than that, and `auto_renew.offered` is false for a service whose renewal would end it later.
- A refunded purchase no longer counts as bought: `first_purchase_price` comes back for its customer, and a code for a
  first purchase only holds for them again. Such a code is checked again as its order is delivered (the order
  `failed`, its `failure` `first_purchase_used`, its `payment_settled` notice saying why). A refunded order gives its
  code's use back; a code whose use the customer's own unpaid order holds is a `422` on `discount_code` naming that order.
- **`failure` on every order** — `GET /orders`, `GET /orders/{id}` and a checkout's `order`: why a `failed` order
  failed, for the site to word it — `delivery` (support finishes it), or `first_purchase_used` or
  `service_changed_hands` (never delivered: support settles the payment with the customer); `null` for any other order
  ([why an order failed](Store-API-Buying.md#why-an-order-failed)).
- A new notice type, `referral_commission_back`: a commission taken back out of the referrer's wallet, the wallet top-up
  that earned it refunded ([notifications](Store-API-Notifications.md#notice-types)).
- For a shop's admins on the website:
  - `POST /admin/users/{id}/wallet` and `POST /admin/tickets/{id}/messages` take an optional `Idempotency-Key`: sent
    again with it, the request answers with what the key did (the wallet's `200` where the first was a `201`) and
    changes nothing twice; the same key with another request is a `422` on `idempotency_key`
    ([a change sent again](Store-API-Admins.md#what-it-is)).
  - The customer groups' writes — `POST`, `PUT` and `DELETE /admin/customer-groups…`, the reorder — ask the `catalog`
    grant, and so does `PUT /admin/users/{id}/groups` adding a customer to a «همکار» group (a 403, «فروشگاه گذاشتن
    مشتری در گروه «همکار» را به مدیران وب‌سایت نسپرده است.»); each asks a recent sign-in, as a granted operation does.
  - `reviewer_name` beside `reviewer` on a payment row (`PaymentRow`), a review row (`ReviewRow`), a wallet line
    (`WalletTransactionRow`), a ticket's message and a broadcast (`BroadcastRow`), and `manual.by_name` beside
    `manual.by` on an order made by hand: the admin's first and last name, `null` for the owner, an agent or an account
    that shows none.
  - The payments list's `held` tab (`?status=held`: online payments held for support and still waiting), counted in
    `meta.held`, and the dashboard's `attention.held_payments`.
  - `GET /admin/changes` counts their own shop's writes and what is written for every shop, no longer every shop's: a
    site that reloads on it reloads less.
  - `PUT /admin/users/{id}/groups` is a 403 for an admin's account (their own included) or an agent's, and
    `PUT /admin/customer-groups/{id}` a 403 when it would switch «همکار» (`agent_pricing`) on for a group one of the
    shop's admins is in, its message naming the group.
  - The reorders (`POST /admin/plans/reorder`, `/admin/plans/categories/reorder`, `/admin/customer-groups/reorder`) are
    a 422 on `ids` for an entry that is not an id («یکی از شناسه‌ها درست نیست؛ صفحه را دوباره باز کنید.»), where
    «2abc» was read as 2; a list of more than 1,000 ids is refused for its length first («لیست شناسه‌ها بلندتر از حد
    است؛ حداکثر ۱٬۰۰۰ شناسه.»).
  - `POST /admin/subscriptions/{id}/delete` is a 422 on `status` while an order of the service is unpaid, being
    delivered or failed, naming it; a service row's `actions.delete` is false meanwhile.
  - A payment row's `order.server` names a renewal's or an extra's server (its service's); `CustomerGroupRef`, a user
    row's groups, is now `NamedRef` (the same JSON).
- The API description says more: each list's filters and their values, each operation's refusals (403, 409, 422,
  502…), and which fields may be null and why — a service's or an order's `plan` is null only when it has none, since
  the shop never deletes a plan one of them names.

## Version 0.6.0

### Added

- **CubePay, the first online payment gateway** («افزودن روش پرداخت» › «CubePay», in both panels) — card-to-card and
  crypto payments CubePay confirms by itself: a card transfer from your bank's text message, a crypto one from the
  chain. Its settings are your API token from `@cubepy_bot`, kept encrypted, and the fee you pass on to customers
  ([Payment methods](Payment-Methods.md#cubepay)).
  - The customer gets CubePay's page — «💳 پرداخت», the exact sum it asks and until when — and the order is delivered as
    soon as CubePay says it was paid: no receipt, nobody to approve it. With «🤖 نمایش کارت در ربات» on at CubePay, the
    bot also shows the card, its holder and the exact sum with copy buttons, protected like a card-to-card payment's.
    A page answered paid turns into a short line saying so, its buttons gone.
  - The shop never takes a call to its address as CubePay's word: it asks CubePay itself — when CubePay calls (a few
    times a minute at most for one payment; a call past that is answered with what the shop knows), when the customer
    taps «🔄 بررسی پرداخت» (once every few seconds at most), when support taps «استعلام از درگاه» on the payments
    screen, and on its own every few minutes while a page is open and every quarter of an hour for two hours after it
    closed —, so a payment is settled and its customer told once, even when a call is lost or CubePay takes the money
    late. While CubePay cannot be asked, the customer's check says to try again a little later («الان نمی‌شود از درگاه
    پرسید؛ …», a text you may reword).
  - A page whose time ran out unpaid fails its payment («مهلت پرداخت در درگاه تمام شد»); a payment has one page — the
    same page is shown again while it has a few minutes left, two taps at once included —, and before a new one opens
    CubePay is asked about the old one — a bank's text can reach it minutes late —: paid there, the order is delivered
    and nobody pays twice. An order whose page still takes money never expires, a discount code's hold included.
  - **CubePay's fee passed on to customers**: «کارمزد درصدی بر عهده مشتری» and «کارمزد ثابت بر عهده مشتری» on the
    method add the fee to what each payment asks — said apart on the bot's page and the website («(شامل … کارمزد
    درگاه)»), and on the method's line in the list —, as CubePay's guide for shops has it: a card payment's fixed fee
    in the fixed field, a percent one a little higher than CubePay's (3.1 for its 3%), since it is taken of the whole
    sum.
  - The order is paid at its price — a top-up credits its amount —, as CubePay advises: the fee and the few Toman
    CubePay adds to tell transfers apart are CubePay's.
  - **No money is lost**: what CubePay takes for an order that is no longer waiting — paid another way, cancelled,
    expired — goes to the customer's wallet («پرداخت آنلاین #… پس از بسته شدن سفارش #…»), they and the report group's
    «شارژ کیف پول» told; such a payment is never refunded or delivered again from the panels.
  - **A payment the shop cannot take at its gateway's word is held for you** — one confirmed for another order or
    amount, or one on which a gateway kept money unsettled for 48 hours
    ([Payment methods](Payment-Methods.md#a-payment-held-for-you)). It is asked about no more, the report group's
    «خطاها» hears of it once, and the payments screen marks it with why («لغو پرداخت» the one thing offered). While it
    still waits — pending, or failed with its page —, its order never expires and is paid no other way, and the
    customer who asks — in the bot, on the website, on the page a gateway sends them back to — is told it is with
    support and not to pay again («پرداخت شما برای بررسی به پشتیبانی رسید؛ …»); once you cancel it, it holds nothing.
  - CubePay refusing to open a payment — a wrong token, an account not approved yet, a fee wallet short at CubePay —
    is the checkout's «درگاه پرداخت الان در دسترس نیست؛ …», and the log says what CubePay said.
- **Zarinpal** («افزودن روش پرداخت» › «زرین‌پال») — online payment with any Iranian bank card. Its settings are your
  merchant code («مرچنت کد», kept encrypted) and «حالت آزمایشی (sandbox)», Zarinpal's test service
  ([Payment methods](Payment-Methods.md#zarinpal)). The customer pays on Zarinpal's page and is sent back to a page of
  the shop's saying what came of it — the order paid, the money gone to their wallet, not paid yet, or not paid (then
  to message support should money have left their account) —, with «بازگشت به ربات» for a customer with a Telegram
  account (one of the website alone is told to look at their account on the site); the order is delivered and they are
  told once.
  The shop asks Zarinpal to confirm every payment with the bank by itself, so nothing is handed back for want of the
  shop's answer, and asks about every unpaid one as it does CubePay's. Zarinpal's fee, when you set the buyer to pay it
  there, is shown apart in the sum the page asks; the order is paid at its price.
- **AtlasPay** («افزودن روش پرداخت» › «اطلس‌پی») — card-to-card payments AtlasPay confirms from your bank's text
  message, paid in its mini app inside Telegram. Its one setting is your API key, kept encrypted
  ([Payment methods](Payment-Methods.md#atlaspay)). The customer pays the exact sum AtlasPay asks — its markup and last
  digit said apart — and the order is delivered and credited at its price; with AtlasPay's «نمایش مستقیم اطلاعات
  پرداخت», the bot also shows the card with copy buttons. AtlasPay calls a shop on https at once, and the shop asks
  about every unpaid payment as it does CubePay's — one with a receipt in review at AtlasPay, or the rest of an
  underpayment to come, for up to 48 hours after its page closed. An underpayment AtlasPay accepted is never delivered
  by itself: it is held for you.
- **AbanGateway** («افزودن روش پرداخت» › «آبان گیت وی») — card-to-card payments to your own cards, confirmed by
  AbanGateway from your bank's text message. Its settings are your API key (kept encrypted; a `ag_test_` key is its
  test mode) and «نمایش کارت در ربات و سایت» ([Payment methods](Payment-Methods.md#abangateway)). The customer pays the
  exact sum AbanGateway asks — a few Rial more than the order's —, on its page or to the card shown in the bot; a shop
  on https is called at once and the customer's browser sent back to it, and a paid invoice is claimed once, so nothing
  is delivered twice; a large sum split into parts and paid in part is waited for, up to 48 hours after its page
  closed. The order is credited at its price.

### Changed

- **A secret a connection needs** — a panel's token or password, a payment gateway's token, an email service's or a
  captcha's key — can no longer be cleared from the panels' forms (the server always refused it), only replaced.

### For website developers

- A checkout may answer `outcome: "link"` with a `link`: `payment_id`, `url` (open it for the customer), `expires_at`,
  `amount` (the exact sum the page asks — a few Toman more than the order's for a card payment: show this one),
  `fee` (of `amount`, the gateway's fee the customer pays — the one the shop passes on, Zarinpal's when the payer is
  set to pay it, AtlasPay's markup —; `null` for none) and `card` (`{number, holder, bank}` when the gateway gave one
  to show — `holder` and `bank` `null` when it did not say —, else `null`). A request made again with its
  Idempotency-Key answers the same page while it has a few minutes left; after that, should the old page turn out
  paid, the order as it stands (`settled` or `processing`) and no new page.
- `POST /payments/{id}/check` asks the gateway about the customer's own online payment: `{check: {state, order,
  subscription}}`, `state` being `paid`, `waiting` or `closed`; 404 another's, 422 on `status` for a card or wallet
  payment — or one held for support (send the customer to support) —, 429 past 10 a minute, 503 while the gateway
  cannot be asked. The gateway tells the shop by itself; the site may ask when the customer comes back, and watch
  `GET /orders/{id}`.
- A payment in `GET /orders` carries `link` while its page is open (never one held for support); a method's `kind` may
  be `online`; an online payment takes no receipt (the receipt upload refuses it).
- A gateway that will not open the payment is the refused checkout (422 on `method_id`), the order left open. An order
  whose online payment is held for support is paid no other way meanwhile: its checkout is a 422 on `status`, whatever
  the way to pay ([a payment held for support](Store-API-Buying.md#a-payment-held-for-support)).
- A gateway may send the customer back to the shop's own address after paying (Zarinpal and AbanGateway do): a page
  there says what came of it and leads a customer with a Telegram account back to the bot; one without is told to look
  at their account on the site, with no link — open `link.url` in a new tab and learn the outcome with
  `POST /payments/{id}/check` or `GET /orders/{id}`.
- `link.url` may be a Telegram link (AtlasPay's mini app): the customer pays in Telegram.
- The notice `payment_credited`: an online payment that came after its order closed went to the wallet.
- For a shop's admins on the website: `POST /admin/payments/{id}/check` («استعلام از درگاه»), no grant needed — a 422
  on `status` when the gateway's answer holds the payment for support; payment rows gain `gateway_label`,
  `link_expires_at`, `checked_at`, `to_wallet` and `held`, an order's payments `to_wallet` and `held`, and the
  actions `check`.

### Upgrading

- The database gains each payment's online page: its address, until when it takes money, the gateway's details of it
  and when the shop last asked about it. The panel's update runs this upgrade by itself.
- CubePay calls the shop back at its address («آدرس سایت», `APP_URL`), which must begin with `https://`, and needs the
  scheduler (the cron or the poller) to ask about payments whose call was lost. Zarinpal sends customers back to that
  address too: its domain must be the one registered for your gateway at Zarinpal. AtlasPay and AbanGateway call a
  shop on `https://` only — AbanGateway one the internet reaches —; on http the scheduler's asking is all they have.
- A payment gateway driver of your own: a `Secret` field of its form is now kept encrypted with `APP_KEY` and handed to
  the driver readable (one that no longer decrypts reads as empty); an online gateway is a kind of its own (`online`,
  `Contracts\OnlineGateway`) — [Drivers](Drivers.md#an-online-gateway).
- Tools of your own that write through the panels' API: a CubePay method's request is `token`, `fee_percent` and
  `fee_fixed`, a Zarinpal method's `merchant_id` and `sandbox`, an AtlasPay method's `api_key`, an AbanGateway method's
  `api_key` and `show_card` (each with `label`, the bounds and `enabled`), and a row never returns the token, the code
  or the key. A payment row's `gateway` may be `cubepay`, `zarinpal`, `atlaspay` or `abangateway`.

## Version 0.5.0

### Added

- **A SOCKS5 proxy per server** («اتصال از طریق پراکسی SOCKS5» under the server's «تنظیمات پیشرفته») — for a panel the
  shop's host cannot reach directly. Only that panel's requests go through it, and the proxy looks the panel's name up;
  Telegram, mail and everything else go straight as before. Its password is kept encrypted, and a failure at the proxy —
  its name not found, down, refusing the login or unable to reach the panel — is reported as the proxy's, the panel left
  alone for ten minutes. `panel:probe --proxy` tries one from a shell.
- **Moving a server's services** («انتقال سرویس‌ها» on a server's page) — every shop's services on a server go to another
  server in the background: by **migration** while its panel answers (each client read, made on the target with what it
  has left, deleted from the old one), or by **rescue** when it is down (each rebuilt from the shop's last copy, the old
  clients removed by themselves once that panel answers again). A preview says how many services and which shops; a
  filter by plan and the switched-off services are yours to choose; it pauses, resumes and cancels, and a migration
  waiting on a panel that no longer answers goes on as a rescue with «ادامه با حالت نجات». Each customer gets the new
  link in their own shop's bot; the report group hears the start and the end. A service keeps its plan, end, device
  limit, queued renewal and orders; its link changes and its traffic is counted afresh on what was left.
- **Wallet transfers** («انتقال موجودی») — a customer sends money from their wallet to another customer of the shop by
  their numeric Telegram id: «💸 انتقال موجودی» beside «➕ افزایش موجودی», the id, the amount, then a confirmation of
  whom and how much; on the website too. No fee; only the wallet's own money, never an agent's credit; your least, most
  and daily cap. Both are told, each wallet's history names the other, and the report group's «شارژ کیف پول» hears of
  it. Off until switched on in «تنظیمات ربات › انتقال موجودی».
- **Payment methods' bounds and cards** — each way to pay, the wallet too, can have a least and a most amount: a
  checkout offers only those that take its price, and says so when none does. The wallet's row opens a form of its own
  now — its label, its bounds and its switch —, so what customers see it called is yours to change too. A service whose
  renewal price the wallet does not take is not offered «تمدید خودکار»: it is reminded and renewed by hand. The orders
  support makes from a customer's wallet are not held to its bounds — they are for the customers' own checkouts. A
  card-to-card method holds several cards, each with its bank and an optional daily cap: every payment is shown one at
  random among those with room today, and always that one; the receipts, the payments screen and the report group name
  it, and the customer's message shows its bank.
- **Card-to-card payments** («تنظیمات ربات › پرداخت کارت به کارت»):
  - buttons that copy the card number and the amount, in the digits a banking app takes;
  - the card's message protected from forwarding and saving (on by default);
  - one receipt at a time (on by default): while a customer's receipt waits for review, no other receipt or card
    payment is taken from them, in the bot or on the website;
  - «پرداخت‌ها» rejects waiting receipts in bulk — those ticked, or every one that had come when you confirmed —, each
    customer told, the report group's «رسیدها» hearing one line for each hundred;
  - support's private chat instead of a card: the customer is sent to support's chat with the order's number and
    amount, and support approves the payment in the panel; such a payment never expires by itself — not even after the
    option is switched off —, support approves it or cancels it with «لغو پرداخت».
- **Top-up amounts** — beside the buttons you set, buttons of amounts drawn at random within a range; and a few Toman
  added at random to each card-to-card top-up, so every transfer is a different sum and its receipt is found at a glance
  — the whole sum is paid and credited.
- **Orders support makes** («افزودن سفارش» on a customer's page) — support makes a customer a service by hand, on a plan
  or of its own traffic, days and devices, on the server it picks, with an optional name: free, charged to the
  customer's wallet, or paid outside the shop (counted in the revenue). It is delivered at once and the customer told;
  the report group says support made it. An agent makes them in their own shop from their traffic; a website's admins
  with the new «افزودن سفارش برای مشتری» grant.
- **What an agent may sell, and for how long** — on «نمایندگان» you hide servers and plans from an agent's shop (their
  existing services on them keep working), and set an end date and a monthly minimum purchase of traffic (by the
  Persian calendar month) — on «تنظیمات نمایندگی», the ones every agent approved from then on starts with. The agent is
  warned days ahead; then their shop's selling — never their bot — is suspended: new purchases, renewals, extras,
  top-ups and free tests are refused politely, and so are gifts of a service, traffic or days (the wheel, gift codes,
  the draw, referral rewards; Toman still reaches the wallet), a service extended by the agent or their website's
  admins (yours still is), and every order made by hand, yours too; automatic renewals wait until it sells again. Their
  customers' services keep working, and their panel says why. It opens again when you extend it or resume it, or as
  soon as the month's purchases reach the minimum; you can also suspend a shop yourself.

### Changed

- **The report group never shows your panel login**: who of support did something reads «🎧 توسط پشتیبانی», naming an
  admin or an agent and you as plain «پشتیبانی».
- **A grant is ended with «لغو»** («لغوشده»), so «متوقف» always means a pause.
- **A move, a purchase or a free test whose panel stops answering half-way** is asked again before anything is undone or
  made twice: an old client it deleted without saying so leaves the service moved, a client it made without saying so is
  the one delivered — a customer is never left without a service nor given two. A client a move leaves on a panel — the
  old one it could not delete, or one the new panel may have made — is listed on that server's page and removed by
  itself once that panel answers; and when a move cannot be written down after the old client is gone, the new client is
  kept. A grant whose update met an error page from something in front of the panel is counted failed, never given
  twice. A server is not deleted while a move from or to it is under way.
- **Money is written once even when MySQL aborts a write for a deadlock**: wallet transfers, top-ups, checkouts,
  approvals, refunds, orders by support, cashback, referral money, gift codes and the wheel are tried again.
- **You can move one service of an agent's shop onto a server hidden from that shop**; the agent cannot.
- **«انتقال بدون حذف از سرور قبلی»** no longer leaves the old client for you to remove: it is listed on that server's
  page and removed by itself once its panel answers again.

### For website developers

- Wallet transfers: `GET /wallet/transfer?telegram_id=` (who an id is) and `POST /wallet/transfer` (after a recent
  sign-in, with an `Idempotency-Key`); `GET /wallet` gains `transfer` (null while off) and `top_up.random`; the notices
  `wallet_sent` and `wallet_received`. The recipient of a service or a wallet transfer is one `StoreRecipient` shape.
  Looking a recipient up — each `GET` or `POST` of `/wallet/transfer` and of `/subscriptions/{id}/transfer` — draws on
  one budget a customer has, 10 in 10 minutes, wallet and service transfers together. While the customer can send
  nothing — less than the least in their wallet, or the day's cap used up —, `GET /wallet/transfer` is a 422 on `amount`
  before any id is looked up.
- `GET /payment-methods?amount=` lists the ways that take that amount, each with its `min_amount` and `max_amount`; an
  order whose price a method does not take is a 422 on `method_id`, and so is a card payment that finds no card with
  room after all — the order just made is cancelled at once and the `Idempotency-Key` left free to send again.
- A service's `auto_renew.offered` is also false while the wallet does not take its renewal price; a `PATCH` of
  `auto_renew` then is a 422.
- A card payment's `transfer` names the card's `bank`; while the shop sends card payments to support's chat its `card`
  and `holder` are null and `contact` says where to send the receipt. A card top-up's `transfer.amount` may be a few
  Toman more than its order's `amount` (the shop's random sum): show the customer `transfer.amount`. An order paid in
  support's chat never expires; it counts among the customer's unpaid orders until support approves or cancels it.
- While a customer's receipt waits for review — on by default after the update —, another receipt or card payment is a
  422 on `status`.
- An agent's shop whose selling is suspended answers ordering with a 503 (`shop.taking_orders` false), a renewal
  preview, or a discount-code check for a renewal or an extra, with a 422 on `status`, and a discount-code check for a
  purchase with a 422 on `plan_id`; a gift code worth a service is a 422 on `code` in the suspension's words; the
  receipt of an order made before is still taken. The main shop's notices to an agent may now be `agency_expiring`,
  `agency_minimum_short`, `agency_suspended` and `agency_resumed`.
- A card method whose cards are all switched off, or have no room left today, is not listed.
- The missing-`Idempotency-Key` message is worded for any request that needs one.
- For a shop's admins on the website: `POST /admin/payments/dismiss` under the new `payments` grant, and `POST
  /admin/users/{id}/orders` (with an `Idempotency-Key`), an order made for a customer, under the new `manual_orders`
  grant (both after a recent sign-in); in an agent's shop, extending a service while its selling is suspended is a 422
  on `status`, and a plan or a move onto a server hidden from the shop a 422. Rows gain `manual` (orders), `counterpart`
  (wallet lines), `hidden_by_owner` (plans) and the dashboard `agency_standing` (the agent's panel only). A payment's
  `gateway` may be `outside` (money support took outside the shop for an order it made), and its `summary` names the
  card it was shown — or says «کارت در پیوی پشتیبانی داده شد» for one paid in support's chat. A move with
  `leave_previous` (`POST /admin/subscriptions/{id}/move`) has the old client removed by itself once that panel answers.

### Upgrading

- The database gains each server's proxy, the moves of a server's services and the clients they left behind, wallet
  transfers, each payment method's bounds, the card-to-card cards and the card each payment was shown, who made an order
  by hand and their note, the servers and plans hidden from an agent's shop, and each agent's end date, monthly minimum
  and suspension. The panel's update runs this upgrade by itself; a shop updated by hand runs it from «تنظیمات پنل ›
  به‌روزرسانی».
- Each card-to-card method's card moves into its list of cards, and the payments made with it keep it. A method whose
  card number was not a valid card has no card after the upgrade and is offered to nobody until you add one; the
  methods screen says «کارتی ندارد».
- Every shop gets a built-in way to pay «خارج از فروشگاه», used only by the orders support makes — never offered to a
  customer, never listed among the ways to pay.
- Agents start with no end date and no monthly minimum, until you set them.
- Every shop takes one receipt at a time and sends the card's message protected from the update on — both on by
  default; «تنظیمات ربات › پرداخت کارت به کارت» switches them off.
- A payment gateway driver of your own receives the payment in `initiate()`, and its `settle()` may run more than once
  for one payment — the settlement's transaction is tried again when MySQL aborts it for a deadlock —, so it does
  nothing but database work; a panel connector of your own reaches its panel through `PanelHttp` to go through the
  server's proxy ([Drivers](Drivers.md)).
- Tools of your own that write through the panels' API send the new fields: `proxy_enabled` on a server
  (`POST`/`PUT /servers`, `POST /servers/test`), a card method's `cards` list in place of its `card_number` and
  `card_holder`, the wallet settings' `topup_random_count`, `topup_random_min`, `topup_random_max`,
  `topup_random_round` and `topup_unique_max`, and the agency settings' `term_days`, `monthly_minimum` and `warn_days`;
  the «خارج از فروشگاه» method is never listed and cannot be changed.

## Version 0.4.0

### Added

- **Services added by their link** («افزودن سرویس با لینک») — a customer adds a client you made by hand on a panel to
  their account by sending the bot its subscription link or one of its configs (`vless://`, `vmess://`, `trojan://`,
  `ss://`, `hysteria2://`, `tuic://`): anywhere the bot waits for nothing else, or after «➕ افزودن سرویس» under
  «سرویس‌های من». The shop finds which of its panels has the client and adds it as its panel has it — traffic, term, IP
  limit, switched off or not —, and the client takes the customer's Telegram id there. The first customer to send it
  gets it; a client the shop keeps already is never taken from its customer, every claim is reported in the report
  group's «خریدها», and a service's dialog can delete a claimed one from the shop alone, its client left working, so the
  right customer sends the link again. Such a service has no plan until its first renewal, when the customer picks one
  of the plans sold on its server — or builds one, where the shop sells custom services —; from then on it renews on
  that plan, «تمدید خودکار» included (refunded, that first renewal takes the plan back). The panels file them under
  «نوع › افزوده‌شده با لینک». The main shop's alone, off until it is switched on in «تنظیمات ربات › افزودن سرویس با
  لینک».
- **Custom services** («سرویس دلخواه») — a customer builds a service of the traffic and days they choose: «🛠 ساخت سرویس
  دلخواه» under the plans, then the gigabytes and the days — a button, or any amount typed within the bounds —, the
  server when more than one sells it, and the checkout as for a plan, discount codes included. Each amount is priced by
  its tiers: the whole amount at the rate of the tier it falls into (60 GB at the rate from 50 GB on), the traffic's
  price and the days' added. The new «فروشگاه › سرویس دلخواه» page holds it all: the switch, a tier list for the
  gigabytes and one for the days, their bounds and buttons, how many devices a built service takes, the servers it is
  sold on, and a calculator that prices an amount as the customer sees it. A built service has every inbound its server
  sells and no plan: the services call it «سرویس دلخواه», its orders and the reports «سرویس دلخواه · ۵۰ گیگ · ۳۰ روز». It
  renews on a plan
  sold on its server, or built again with «🛠 تمدید با سرویس دلخواه» beside the plans; «تمدید خودکار» never renews
  it. The main shop's alone, off until it is switched on.
- **Extra devices** («کاربر اضافه») — a third extra beside «حجم اضافه» and «زمان اضافه»: «👥 کاربر اضافه» raises how
  many devices may use a service at once. A device is priced for 30 days and charged for the days the service has left
  (rounded up to the Toman): its whole term while it waits for its first connection, 30 days when it never ends. It is
  offered for a service with a device limit on a panel that enforces one — 3x-ui; PasarGuard does not —, never for a
  free test or a service whose time or traffic ran out. Its prices sit beside the other extras' on «تنظیمات ربات › خرید اضافه»
  and on a plan's own price list. The devices last until the end of the term they were bought for: a renewal gives
  the plan's limit — from the end of the term in use, when it extends a running service —, and the customer buys them
  again for the new term. A refund takes them back, and in an agent's shop they draw nothing from the agent's traffic.
  The bot's service screen says how many devices a service takes.
- **Service usernames** («نام کاربری سرویس») — how the shop names its clients on the panels is yours to set, on
  «تنظیمات ربات › نام کاربری سرویس»: a pattern of `{username}`, `{seq}` (the customer's own count), `{tg_id}`,
  `{user_id}`, `{n}` (the shop's count), `{random}` and `{date}`, and one for free tests, each shown as an example while
  it is typed. The defaults name clients as before. A pattern makes a different name every time — `{n}`, `{random}`, or
  `{seq}` with something of the customer's —, and a name is always made to fit the panel it goes to. A buyer may choose
  the name at the checkout, in the bot and on the website — «🔢 ترتیبی» (the pattern), «🎲 رندوم», «✏️ دلخواه» typed —
  where the shop offers the last two; a name taken by the time it is delivered falls back to the pattern. A name the
  panel already has — a client made there by hand — gives way to the pattern's next, for purchases and free tests
  alike, where a purchase used to fail.
- **Service transfers** («انتقال سرویس») — a customer gives a service to another customer of the shop by their numeric
  Telegram id: «🔁 انتقال سرویس» on the service's screen, the id, then a confirmation that shows who it goes to. Free.
  Support transfers from a service's dialog («انتقال به مشتری دیگر»), and a website's admins with the «حذف یا انتقال
  سرویس» grant. A free test, a service gone from its panel, and — for a customer — a service with an order of theirs
  still open are refused, as is a recipient unknown to the shop, banned, or the owner. The new owner gets it with
  «تمدید خودکار» off and is told — with how «تغییر لینک» cuts off the devices of the previous owner, who keeps the
  link —, its client on the panel takes their Telegram id, and the report group's «خریدها» says so. A service being
  changed on its panel at that moment is refused for a moment («چند لحظه بعد دوباره امتحان کنید»). Transferred by
  support, the previous owner's unpaid orders of it are cancelled, an order of theirs paid later is never delivered
  onto it, and a refund of what they bought for it is refused until support settles the service by hand. The service
  keeps its username, which may name the previous owner (`{username}` of the pattern). Customers' transfers are off
  until switched on in «تنظیمات ربات › انتقال سرویس»; support's always work.
- **The renewal window** («آستانه مجاز تمدید») — a shop may let customers renew a running service only near its end:
  within so many days of its deadline, or once at most so many percent of its traffic is left, on «تنظیمات ربات ›
  تمدید سرویس». Before then the bot says from when, and the website refuses with the same words; an ended service renews
  any time, and automatic renewal keeps its own days. Off by default.
- **Renewal methods** («روش‌های تمدید») — beside «تمدید پلن فعلی» (the plan's term and traffic added, as before), a shop
  may offer «ریست حجم + افزایش روز» (the traffic starts over at the plan's, the days are added) and «ریست زمان + انتقال
  حجم» (the term starts over now, the traffic left carried into the new one), on «تنظیمات ربات › تمدید سرویس». With
  more than one on, the customer picks at the renewal's checkout, in the bot and on the website; automatic renewal uses
  «روش تمدید خودکار». An order says the method it renewed by, and the report group's «تمدیدها» names a reset. A refund
  of a reset takes back what it added beyond what the service had, and gives back what it replaced beyond what it gave
  (a week in place of 25 days left, 10 GB in place of 40). Automatic renewal by «ریست زمان» waits for the
  last half hour before the service's end, so it throws away no more of the paid term, while a wallet short of the
  price is still told days ahead; whatever the method, a service's end is renewed automatically once.
- **For website developers** — `POST /subscriptions/claim` adds a service by its link, offered while
  `shop.service_claims` of `GET /` is true. A service gains `claimed_at` and `picks_plan`: a service without a plan is
  renewed on what the customer picks — `GET /subscriptions/{id}/renewal-plans`, then `plan_id` on `…/renewal` (and on
  `POST /discount-codes/check` for a renewal), or `gb` and `days` when its `custom_services` is true. `renewable` keeps
  its meaning (renewed on its own plan), so a site that knows nothing of `picks_plan` offers nothing it cannot finish;
  for a service with its own plan a `plan_id` sent must be that plan. Also new:
  - custom services: `GET /custom-services` (its tiers and buttons empty while it is not offered),
    `POST /custom-services/quote` and `POST /custom-services/orders`, offered while `shop.custom_services` is true;
  - extra devices: `POST /subscriptions/{id}/extra-devices`, a `devices` offer in `GET …/extras` (each offer with its
    `days`), `devices` on a service (its device limit) and on an order, and `extra_devices` among the order kinds of
    the payment methods and the discount check;
  - client names: `name_mode` and `client_name` on `POST /orders` and `POST /custom-services/orders`, the modes
    offered in `shop.name_modes`;
  - transfers: `GET` (who an id is) and `POST /subscriptions/{id}/transfer` (after a recent sign-in, as a change of
    credentials), offered while `shop.service_transfers` is true, and the notices `service_transferred` and
    `service_received`;
  - renewals: `method` on `…/renewal` and the discount check, the preview's `method` and `methods`, a service's
    `renewal_window` (`open`, `opens_at`, …) — before it opens a renewal is a 422 on `status` —, and its
    `next_devices` (from when the device limit a renewal queued holds); `GET …/renewal-plans` lists nothing while the
    service cannot be renewed;
  - an order's `package_name`: what it buys in words, a plan's name or a built package;
  - the API description's `DiscountKind` and `CashbackOrderType` are one schema, `OwnOrderType`: the JSON is the same,
    but types generated from the description change their name;
  - for the shop's admins on the website: `GET` and `POST /admin/subscriptions/{id}/transfer` under the «حذف یا انتقال
    سرویس» grant (`delete`), services with `claimed_at`, the kind `claimed` and the action `transfer`, and orders with
    `package_name`, `devices`, `renewal_method` and the kind `extra_devices`. A plan's own extra prices sent without the
    devices' fields save as before and sell no devices.

### Changed

- **One word for a service's device limit**: plans, services, the extras and custom services say «کاربر» («۲ کاربر»)
  where some said «دستگاه», and the extras are «حجم، زمان و کاربر اضافه» («خرید اضافه» in the settings menu). The
  bot's default texts say it too; a text you changed stays as you wrote it.
- **A renewal's device limit waits for the period in use**: a running service renewed by «تمدید پلن فعلی» or «ریست حجم
  + افزایش روز» keeps its device limit until the end of its current period, then takes its plan's — before, a renewal
  set it at once. Any other renewal sets it at once, as before.
- **A device limit set on the panel is the shop's**: syncing reads it back from 3x-ui as it does the traffic and term,
  so the next extra builds on it instead of overwriting it (a renewal still brings its plan's).
- **An update of a client on its panel never switches it on by itself**: a renewal and an extra switch a service on, as
  before, but support's extension of a service support switched off, a refund, and a service changing owner leave it as
  it was. A refund of a renewal or an extra of a switched-off service is no longer refused: it takes back what it gave,
  and the service stays off.
- **A service's client follows its owner's Telegram account**: when two accounts are merged, or a Telegram account is
  linked to a website account or taken off it, the services' clients on their panels take the owner's Telegram id and
  comment.
- **A refund takes back what its order gave, as far as the service still has it**: what a later order started afresh
  — a reset of the time or the traffic, a renewal after the service ran out, its plan's device limit, days bought after
  the service's time ran out — is taken back by that order's own refund, and a reset that replaced more than it gave
  gives the rest back, so a service's renewals and extras, refunded in any order, leave it exactly where it was. A
  renewal's refund puts back the device limit it replaced, the term or quota it replaced where it gave the first or an
  endless one, and the end and traffic left it replaced where it put the service on a plan that never ends or has no
  quota; a refund of devices already gone with their period no longer says they were taken back.

### Fixed

- **Moving a service to a server whose panel has a client by its name** — one made there by hand — failed with the
  panel's refusal; the moved service now takes the customer's next name, as a purchase does.

### Upgrading

- The database gains when a service was added by its link, the device limit a renewal queued behind the period in use
  (and when a service's limit last went back to its plan's), what an order brings in devices, the client name a buyer
  asked for, its renewal method, and what a renewal or an extra started afresh or replaced — term, traffic, device
  limit — for its refund to put back; the renewals so far are recorded as
  «تمدید پلن فعلی», and what a renewal gave may now be less than nothing (on MySQL and MariaDB two columns of `orders`
  become signed). The panel's update runs this upgrade by itself; a shop updated by hand runs it from «تنظیمات پنل ›
  به‌روزرسانی».
- A plan with its own extra prices sells no extra devices until they are priced on it, and a discount code or a sale
  that lists its order kinds leaves out «کاربر اضافه» until it is added; a cashback rule that covered every kind of
  order covers it after the upgrade.
- A panel connector of your own implements one more method, `findClientByLink()`, says in its capabilities whether its
  panel enforces a device limit and what client names it takes, and keeps a client switched on or off as the update
  asks ([Drivers](Drivers.md#a-vpn-panel-connector)).

## Version 0.3.0

### Added

- **Free test accounts** («اکانت تست») — a customer takes a free test in the bot to try the shop before buying: from
  the menu's «🧪 اکانت تست», with `/free`, or from the link `https://t.me/<bot>?start=usertest`, which opens the test
  screen even for a newcomer the phone or the required channels held back first. The screen lists the servers that give
  a test now; a tap makes one at once and sends it like a bought service. Each server has its own terms, which the owner
  sets on its page: whether it gives tests, their traffic and hours, and whether the hours count from the first
  connection or from the moment the test is made. Each shop has its own rules on the new «فروشگاه › اکانت تست» page:
  the switch, how many tests a customer gets — for good or within so many days —, a cap a day, and newcomers only. A
  test is no purchase: it is never renewed and takes no extras, reminders or gifts. The tests that ended, or were never
  connected, are removed from their panels by themselves after a while — each read from its panel again first —,
  quietly, and still count in the quota. In an agent's shop each test's traffic comes out of the agent's pool. The page
  lists every test given, with whether the customer bought after it, and the services list marks the tests and filters
  by them; «رو به انقضا» and the dashboard's counts leave them out. The website's services say `is_test`. Off until a
  shop switches it on and the owner switches a server on for tests.
- **Automatic removal of ended services** («حذف خودکار سرویس‌های منقضی‌شده») — a shop may have its ended services —
  their time or traffic ran out, or their panel no longer has them — removed from their panels and the shop by
  themselves, quietly, so many hours after they ended: «فاصله حذف (ساعت)», 0 to 8760, 24 by default, `0` at once, on the
  new «تنظیمات ربات › سرویس‌های منقضی‌شده». The orders that sold one keep their record. Never removed: a service
  switched off by support, one with an order still open (a renewal waiting for its receipt, a delivery waiting for
  support's retry), and one renewed or extended in time — each is read from its panel again just before. The bot's
  service screen tells the customer when it goes unless renewed («🗑️ اگر این سرویس تا … تمدید نشود، حذف می‌شود.»), the
  panels' service dialog shows it, and the website's services say `ended_at` and `removes_at`. Off until a shop switches
  it on. The bot says it on a renewal's checkout too, where renewing keeps the service.

### Changed

- **The panels' top bar is on every screen**, desktop too, and stays at the top while the page scrolls: the page's
  name and the dark/light switch. The sign-in screens and the installer have the switch as well.
- **A refund takes back what its order gave**: «بازپرداخت» of a purchase removes the service it made — its client off
  its panel, the service off the shop —, and of a renewal or extra traffic or time takes its days and traffic back off
  the service (a renewal's as it gave them), before the money goes back; the customer's message says so, and in an
  agent's shop the traffic it drew goes back to the agent. A refund is refused, with nothing refunded, while the panel
  does not answer, another paid or open order holds a purchase's service, or a renewal's or an extra's service is
  switched off.

### Upgrading

- The database gains each server's test terms, the mark on a test's service, and the table of the tests given. The
  panel's update runs this upgrade by itself; a shop updated by hand runs it from «تنظیمات پنل › به‌روزرسانی». A menu
  saved before this release needs the «اکانت تست» button added on «کیبوردها»: the tests page says so while the switch
  is on.
- The database keeps when each service ended. The services already ended are given theirs as it upgrades — the deadline
  they passed, else when the shop last read them from their panel —, so a shop that switches the removal on counts its
  hours from then.
- A renewal delivered from this release on keeps what it gave its service, which its refund takes back. A renewal
  delivered before has nothing kept: its refund takes back its plan's term and traffic as the plan is then.

## Version 0.2.0

### Added

- **Extra traffic and time** («حجم و زمان اضافه») — a customer buys more traffic or more days for one of their
  services, each on its own, from the service's screen in the bot or on the shop's website, paid any way the checkout
  offers. The owner prices them in the bot settings: traffic per GB, time per day, the amounts offered as buttons, each
  at a price of its own or the unit price, and the least and the most a customer may type. A plan may have prices of its
  own instead. Traffic brings a service whose traffic ran out back to life. Days for one whose time ran out start its
  term again from its next connection. An agent's shop sells no more traffic than its pool holds. Off until the owner
  turns it on.
- **Hourly plans** — a plan's term may be hours as well as days («مدت اعتبار»: a number and its unit, «روز» or
  «ساعت»): a one-hour test, a six-hour plan. The hours count from the customer's first connection, as days do. The bot
  and the panels word a term in days, hours or both («۱ روز و ۶ ساعت»), and less than a day before its end they give its
  hour and the hours left. A service renews itself («تمدید خودکار») only on a plan whose term is at least the days it
  renews within, and is reminded of its end only when its term is longer than the reminder's days. The APIs add
  `duration_hours` beside `duration_days`, which rounds a part of a day up; a plan is saved with either.
- **First-purchase prices** («قیمت خرید اول») — a plan may have a price of its own for a customer's first purchase: a
  customer who has never bought a service in the shop pays it, then the plan's price; `0` makes the first purchase free.
  The bot shows a newcomer the plan at that price, its details saying the plan's own price beside it; the website's
  catalogue gives it as `first_purchase_price` (`null`, read with the customer's token, once they have bought); and both
  checkouts charge it. Every plan is offered to everyone, and its services renew at the plan's price. If two orders were
  made at it before either was paid, the one paid first is the customer's first purchase, and the other is not
  delivered, for support to give the money back. The orders screen and the report group mark an order made at it.
- **Agent prices** («قیمت نماینده») — a plan may have a lower price for the shop's agents and for its colleagues: the
  customers of a group the owner marks «همکار» on the users page (an agent's shop marks its own groups). They pay it for
  the plan's purchases and its renewals, by hand or by «تمدید خودکار»; one who could pay a first-purchase price too pays
  the lower. The bot shows them the plan at that price with its own price beside it, the website's catalogue gives it
  as `agent_price` to them alone, and the orders screen and the report group mark an order made at it (the APIs'
  `pricing`: `regular`, `first_purchase` or `agent`).
- **Several plans' prices at once** — «تغییر گروهی قیمت» on the plans screen raises or lowers the plans picked by a
  percent or by a number of Toman, rounded to the nearest 100, 1,000 or 10,000 Toman if asked, on their prices, their
  first-purchase prices, their agent prices or any of them. It shows every plan's prices before and after first, and
  changes none while one of them cannot take it (a price below zero, a first-purchase or agent price no longer below the
  price).
- **Plan and location buttons in the bot** — each plan's button in «خرید اشتراک», and each server's button among a
  plan's locations, may be blue, green or red, and may share its row with its neighbours: two or three to a row.
- **A plan's checkout note** («یادداشت پیش‌فاکتور») — a few lines the bot says under the plan's checkout, a purchase's
  and a renewal's: the apps it was tested on, a caveat. The website reads it as `checkout_note`.
- **Discount codes** («کدهای تخفیف») — a percent off (with a ceiling if wanted), a number of Toman off, or the whole
  price. A code may be held to purchases, renewals, extra traffic or extra time, to some plans or servers, and to a
  customer's first purchase. It can have a least amount, a start and an end to the hour, a number of uses in all and
  for each customer. The bot's checkout offers «🏷 کد تخفیف دارم» while the shop has a code, and the website sends
  `discount_code` with an order (`POST /discount-codes/check` prices one first). A use is held by an unpaid order for
  as long as the owner sets (an hour by default), then the order is dropped and the use given back; a cancelled order
  gives its use back at once.
- **Sales** («فروش ویژه») — a percent off the shop's plans, or some of them, between two moments. The bot and the
  website show the plan at its sale price beside its own.
- **A customer's own discount** («تخفیف اختصاصی») — a percent off everything a customer buys, set on their page.
  A sale, a customer's own discount and their loyalty tier's are never added together: the largest applies, then a
  discount code on what it left. Top-ups and an agent's traffic are never discounted.
- **Gift codes** («کدهای هدیه») — codes made in batches, each worth Toman for the wallet or a plan's service given
  free, used once, until a day or for ever. A customer types one in the bot («🎁 کد هدیه») or on the website
  (`POST /gift-codes/redeem`).
- **The lucky wheel** («گردونه شانس») — a spin in the bot every so many hours, for buyers alone if the owner wants (a
  purchase with a price — a free trial does not count) and for a price from the wallet if set. Its prizes are Toman, traffic, days, a plan's service or nothing, each with its
  chance.
- **Cashback** («کش‌بک») — a percent of a purchase, a renewal or an extra paid back to the wallet once it is delivered,
  by rules the owner sets for a customer group and a way to pay. Giving the payment back takes the cashback back with
  it.
- **Loyalty tiers** («سطوح وفاداری») — Bronze, Silver, Gold or as the owner names them: a customer reaches a tier by
  what they spent, and each tier gives a discount and extra cashback. The bot's wallet, the customer's page and the
  website (`loyalty` in `GET /me`) say where a customer stands and what is left to the next one.
- **The nightly draw** («قرعه‌کشی شبانه») — at an hour the owner picks, the day's buyers (one entry an order, or one
  a buyer) are drawn and the winners given Toman, traffic, days or a plan's service. The shop's admins never enter,
  and its agents only if the owner wants.
- **Referral upgrades** («زیرمجموعه‌گیری») — a commission on renewals at a rate of its own, a gift in Toman to both the
  referrer and the newcomer (on joining, or on the newcomer's first paid purchase), a plan's service given to a referrer
  for every so many referrals who bought, and an alert when a link brings many newcomers at once or many who never buy.
  Only a purchase with a price counts for these: a free trial unlocks none of them. While an alert stands, the gifts
  are held back, and «رفع هشدار» on the referrals page clears it.
- **A mass gift to one customer group** — «هدیه همگانی» can now go to the services of one customer group.

### Changed

- For contributors: the documentation is one wiki, `docs/` — the developers' handbook became its developer pages
  (Architecture, Conventions and the internals of each area), the changelog
  became this page, and the code says what each class and function does in short comments.

### Fixed

- A plan at no price could not be taken: the wallet refused to charge nothing (the bot said something went wrong, the
  website answered a 500), and a card transfer of nothing made no sense. Its checkout now offers one «🎁 دریافت رایگان»,
  and the service comes at once with nothing taken, whichever way to pay the website sends. Giving one back gives back
  nothing.

### Upgrading

- The database gains columns — a plan's own prices, its first-purchase and agent prices, its checkout note and its
  button in the bot; the days an order brings and the price it was made at; whether a customer group pays agent prices
  — and keeps a plan's and a service's term in hours: the upgrade turns every term's days into hours. It also adds the
  tables of the discount codes, the sales, the loyalty tiers, the cashback, the gift codes, the lucky wheel, the nightly
  draw and the referral gifts and alerts. Renewals keep earning referrers the rate they earn today: the upgrade copies
  each shop's referral rate to its new renewal rate. The panel's update runs this upgrade by itself; a shop updated by
  hand runs it from «تنظیمات پنل › به‌روزرسانی».

## Version 0.1.1

### Fixed

- The panels stayed on their loading screen on LiteSpeed servers (most Iranian shared hosts): their compressed scripts
  and stylesheets were sent as `application/octet-stream`, which a browser refuses to run. `public/assets/.htaccess` now
  names their types; a shop on 0.1.0 can take that file from this release by hand
  ([the panel stays on its loading screen](Installation.md#the-panel-stays-on-its-loading-screen)).

## Version 0.1.0

The first release: an open-source shop for VPN services — a Telegram bot customers buy from, the owner's panel, a panel
for each reseller and an API for the shop's own website — over the VPN panels it connects to, on shared hosting.
Everything a customer or an owner sees is Persian, right to left.

### Added

- **Hosting and installation** — shared hosting (cPanel, DirectAdmin…) as the one supported way: a release zip, a web
  installer opened by a key only the host's files hold, the configuration in one `config.php`, the host's cron (or a
  cron address) for the scheduler, Telegram's webhooks for every bot, and a lost panel login recovered the same way.
- **The bot** — plans by category and location, a checkout that pays from the wallet or by card-to-card with a receipt,
  the subscription link as a QR card, each service's usage and a new link on request, renewals by hand and automatic,
  reminders, the wallet, referrals, a short guide and support tickets; required channels, a verified phone and a master
  switch; broadcasts. Every word it says and its whole menu are the owner's to reword.
- **The panels** — the owner's (`/admin/`) and each agent's (`/agent/`), live as the shop changes, light and dark, on a
  phone too: the dashboard; servers, plans, categories and payment methods; customers with their page, groups, wallet and
  website account; orders, payments (receipts reviewed one after another) and services (synced, extended, switched,
  moved between servers); support tickets and reviews; referrals; broadcasts and gifts of days and traffic; the bot's
  texts, keyboards and settings; the website's settings; and the installation's own settings, email included.
- **VPN panels** — 3X-UI v3 and PasarGuard 3.1+ through connectors: one subscription link a service, its term counted
  from the first connection, every running service read from its panel every 15 minutes. A new panel is a driver.
- **Payments** — the wallet and card-to-card, one checkout for the bot and the website, every payment settled and every
  order delivered once, refunds, unpaid orders expired; receipts approved from the panels or the report group, or by
  themselves after a method's window. A payment gateway is a driver.
- **Agency** — resellers with a bot, a shop and a panel of their own on the shop's servers: requests reviewed, levels
  priced per GB, traffic bought from the main bot with a credit, and the owner able to open any agent's shop.
- **Report group** — a Telegram group whose topics carry the sales, receipts with approve and reject buttons, failed
  deliveries with a retry, agency requests, support tickets answered by a reply, and new reviews.
- **The Store API** — every shop's website on one versioned API described in OpenAPI: sign-in by Telegram, Google or
  an email and password, two-factor sign-in, accounts merged, a captcha (Cloudflare Turnstile or ALTCHA); the catalogue,
  the checkout with receipts uploaded from the site, services, orders, the wallet, referrals and notices — emailed to a
  customer Telegram cannot reach —; and an admin side where the shop's admins do its daily work.
- **Support tickets** — opened from the bot or the website, answered from either panel or the report group, with
  pictures and a rating, the customer told wherever they can be reached.
- **Reviews** — written on the shop's website by a customer, or by a guest behind the captcha, decided by support, the
  approved ones shown with their average.
- **The updater** — a new release installed from the owner's panel in one press, a step a request within a shared
  host's limits: only a release signed with the key built into the shop, its zip checked against the signed manifest,
  the shop held a moment while its folders are swapped and its database upgraded, the swap taken back by itself when
  anything fails, and the previous version kept for a rollback; the dashboard says when a new version is out. From this
  release on, every change of the database ships as an upgrade.
- **Documentation** — one `docs/` tree, read in the repository, as its wiki and on GitHub Pages: installing and
  running a shop, the owner's and the bot's guides, the Store API's guides and reference, the `config.php` and bot texts
  references, and the developers' pages.

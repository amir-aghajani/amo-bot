[فارسی](fa/Drivers.md)

# Drivers

What the shop does through someone else is a **driver** of a family: a VPN panel it sells on, a way it takes money, the
database it runs on, the way its email goes out, the way its sign-in codes go out by SMS, the captcha a website's
forms ask, the other bot an import brings a shop over from, the places «نرخ ارز» reads exchange rates from. Every
family stands on one small kernel, so a new driver is a class, its registration and its request shape — the panels draw its form from its
description, with no code of their own but where a family says so below.

| Family | The interface | Registry (`bootstrap/container.php`) | Lives in | Today | Panel code for a new one |
|---|---|---|---|---|---|
| VPN panels | `Providers\Contracts\PanelDriver` (and its client, `ProviderInterface`) | `panel.drivers` | `app/Modules/Providers/Drivers/<Name>/` | `3x-ui`, `pasarguard`, `hmpanel`, `marzban`, `rebecca`, `remnawave`, `nxpanel`, `hiddify`, `s-ui`, `guard`, `zagros`, `f-ui`, `w-ui`, `vpn-ui`, `marzneshin`, `eylandoo`, `wgdashboard`, `wg-easy`, `x-panel`, `ibsng`, `custom` | none |
| Payment gateways | `Payments\Contracts\GatewayDriver` (and its gateway, `GatewayInterface`) | `payment.drivers` | `app/Modules/Payments/Drivers/<Name>/` | `wallet`, `outside` (paid outside the shop), `manual` (card to card), `cubepay`, `zarinpal`, `atlaspay`, `abangateway`, `aqayepardakht`, `variza`, `bluepal`, `rialit`, `rikhtam`, `nowpayments`, `zibal`, `nextpay`, `bitpayir`, `vandar`, `payping`, `cryptopay`, `paystar`, `oxapay`, `coinpayments`, `stars`, `tronchain`, `bscchain`, `tonchain` | an icon |
| Databases | `Core\Database\Drivers\DatabaseDriver` | `database.drivers` | `app/Core/Database/Drivers/` | `mysql`, `sqlite` | none |
| Mail | `Core\Mail\MailDriver` | `mail.drivers` | `app/Core/Mail/Drivers/` | `smtp`, `native`, `resend` | none |
| SMS | `Core\Sms\SmsDriver` | `sms.drivers` | `app/Core/Sms/Drivers/` | `ippanel` | none |
| Captchas | `Core\Captcha\CaptchaDriver` | `captcha.drivers` | `app/Core/Captcha/Drivers/` | `turnstile`, `altcha` | none |
| Migrators | `Imports\Contracts\Migrator` | `import.migrators` | `app/Modules/Imports/Migrators/<Name>/` | `faoxima`, `mirzabot` | none |
| Exchange-rate sources | `Rates\Contracts\RateSource` | `rates.drivers` | `app/Modules/Rates/Drivers/` | `wallex`, `nobitex`, `tgju`, `sarfe`, `manual` | none |

Beside the kernel, with no form or registry: where a bank's deposits reach the shop from («تایید خودکار واریز»), each a
`Payments\Deposits\Contracts\DepositSource` that reads its sender's body (`app/Modules/Payments/Deposits/Sources/`,
`forapp` and `rikhtam` today) and is listed in `Payments\Deposits\DepositSources` — a phone app that forwards the SMS to
the shared deposit webhook with the shop's key (ForApp's, `find()` and `all()`), or Rikhtam, which posts to an address
of its own with a key of its own (`Controllers\RikhtamWebhookController`, the shop's side in
`Deposits\Services\RikhtamDeposits`).

## The kernel

**`App\Core\Drivers`** — a driver is a `Driver`: its `key()` (what `config.php`, a row or a request names it by) and
`describe()`, a `Descriptor`: its key, a Persian `label` and `description`, short `notes` (the versions it needs, its
caveats), the `form` it asks the admin to fill in, and `traits` — what its family says of it beyond that (a database's
`installable`, a mail driver's `sender`, a gateway's `kind` and `builtin`, a panel connector's `mark`, `vendor`,
`docs_url` and capabilities, a migrator's `mark` and `vendor`). A family's drivers are one `Registry`, by key, in the
order they are registered: two drivers of one key are a `LogicException` as the container builds it, and a key no driver has is an
`UnknownDriverException` — the code's mistake, or a hand-edited `config.php`'s, never a request's.

**`App\Core\Forms`** — a driver's form is a `Form` of typed fields: `Text` (a line, a path or a few lines), `Number`,
`Amount`, `Numbers` (a short list typed as text), `Toggle`, `Choice`, `Secret`, `EmailAddress` and `Url`. Each field has
the name a screen sends it under, the **key it is kept under** — a `config.php` setting (`DB_HOST`), a column or a JSON
key of a row — its default, and a `FieldSpec` saying how a generic form draws it: its label, hint, placeholder, unit,
whether it is Latin (drawn left to right), whether it sits under «تنظیمات پیشرفته», a choice's options, and `when` — shown,
read and required only while a field before it holds one of the values listed. A driver may bring a field of its own —
the card-to-card driver's `CardNumber` — whose type is one of `Core\Forms\FieldType`'s, each of which the panels know
how to draw (`card`: in groups of four, on a phone's number pad; `host`: a host name or an IP, compared as the server
keeps it; `panel_recipe`: «پنل سفارشی»'s recipe, in its own editor — the bot draws none). Then:

- `Form::check()` reads a whole save: every field checked, every refusal at once under its field's name, in the admin's
  words, before anything is kept; `checkSent()` does the same for a partial save (a `PATCH`). `values()` is what a
  driver works with — each field's value read off what is kept, one the field would refuse at its default — and
  `present()` what a screen shows.
- A `Secret` is never shown back: a screen gets whether one is kept and a hint that gives little away — its last 4
  characters for a secret of at least 12, else only dots (`Secret::KEPT`), and only dots whatever its length with
  `hint: Secret::hidden()` (a password, a two-factor secret). Left blank, it keeps the one kept, and
  `clear_<name>: true` empties it. With `missing` a form left without one is refused. With `boundTo`, it belongs with
  other fields — a server's address, the way a request takes there, the account on it — and while one of them changes,
  a blank one no longer keeps the stored secret: the save is refused in `moved`'s words, so a kept password is never
  sent somewhere, or by a way, it was not given for.
- `describe()` writes every field out for the panels (`DriverDescription.fields` in the API: its type, words, whether it
  is required, a secret, bound to which fields, advanced, its options, `when`, bounds and default).

**The panels** draw any driver from that description alone: `resources/panel/src/components/driver-form` —
`DriverFields` (every field by its type, the `when` rules, the advanced fold, and for a secret kept for an address that
moved the server's own "type it again" words before anything is sent), `DriverPicker` (a family's drivers by name, the
one picked described under it) and `draft.ts` (the draft a form starts from, and what it sends).

**The API** describes each family's request as a `oneOf`, one closed shape per driver, in
`resources/api/openapi.yaml` — so a request is checked against exactly its driver's fields — and
`tests/Unit/Drivers/DriverFormsTest` holds each shape to its driver's form, both ways: the same fields, the same ones
required, a shape for every driver registered and for nothing else. It covers the database, mail, SMS, panel connector,
payment method and captcha requests, and holds the description's list of field types and of captchas to the code's.
After an edit to the description, `pnpm api:types` regenerates the panels' types.

**Words** — a driver's label, description, notes, hints and refusals — are Persian, written as the codebase writes the
rest ([Contributing](Contributing.md#language)): the panels show them as they are.

## A VPN panel connector

A panel the shop sells on. The contract is panel-agnostic on purpose: a new connector needs no edit outside its own
folder but its registration and its request shape.

1. **The driver** — `app/Modules/Providers/Drivers/<Name>/<Name>Driver.php`, implementing `PanelDriver`, a stateless
   definition:
   - `key()` — what `servers.driver` holds (`3x-ui`, `pasarguard`);
   - `describe()` — the add-server picker's card: the label, a description, `notes` (the versions it supports), and
     `traits`: `PanelDriver::MARK` (the two letters the card is drawn with), `VENDOR`, `DOCS`, plus
     `$this->capabilities()->traits()`. Its form is the server's connection, built from the lists every connector
     shares: `Support\PanelConnection::address(hint, placeholder, pages, pagesRefusal)` (the panel's address, refusing
     the panel's own pages your connector names — 3X-UI's `/panel`, PasarGuard's `/dashboard`), then
     `...Support\PanelCredentials::fields(token, tokenHint, tokenPattern, tokenMismatch, loginHint)` (an API token, or
     an admin's username and password — a `loginHint` of `null` offers the token alone, as W-UI's, and
     `PanelCredentials::loginAlone(loginHint)` the username and password alone, as Marzban's, Zagros's, VPN-UI's,
     Marzneshin's, wg-easy's and IBSng's), then fields of its own — one for the password way only takes
     `when: PanelCredentials::WITH_PASSWORD`, a secret `boundTo: PanelConnection::bound()` (the panel's address by its
     origin, the proxy's host and port, and the TLS check; a proxy switched off changes nothing) with `moved` starting
     `PanelConnection::MOVED` —, then `...PanelConnection::options(subscriptionHint, subscriptionPlaceholder)` (TLS, the
     timeout, another address for subscription links, and the SOCKS5 proxy the panel may be reached through, under
     «تنظیمات پیشرفته»); a connector whose panel has no such links passes a null hint, `PanelConnection::options(null)`,
     and the form then has no `subscription_url` (WGDashboard's, wg-easy's, X-Panel's, IBSng's). A field is kept under
     its key: a column of `servers` (`api_token`, `username`, `password`, `totp_secret`, `proxy_*` …), or `meta.<name>`
     for one that has none — a connector needs no column of its own. The server's own fields (its name, what its
     customers get — «تحویل سرویس», `meta.delivery` —, capacity, notes and switch) are `ServerService`'s, around yours;
   - `capabilities()` — a `DTO\Capabilities`: what the panel can do beyond the contract's minimum
     ([below](#what-a-connector-claims));
   - `connect(Server, PanelHttp)` — the client of one server's panel, built on `PanelConnection::of($server)` and
     `PanelCredentials::of($server)`. `ProviderRegistry::forServer()` keeps it five minutes while the server's connection
     stays the same, so a session or token it signed in for serves the calls that follow.
2. **The client** — `<Name>Provider.php`, implementing `Providers\Contracts\ProviderInterface`, whose docblocks say what
   each method answers and throws. Clients go in as a `ClientSpec` and come out as a `ClientInfo`
   ([below](#clients-in-and-out)); inbounds are `InboundInfo` with an opaque `key` your connector understands. Every
   answer is read as [below](#reading-an-answer), so that what was not understood is never "nothing there".
3. **Its failures** — the typed exceptions of `Providers\Exceptions`, each telling whether a write may have been done
   ([below](#failures-and-writes-that-may-have-been-done)), and a `PanelApiException` subclass of your own.
4. **Register it** in `bootstrap/container.php`: add `$c->get(<Name>Driver::class)` to `panel.drivers`.
5. **Describe its requests** in `resources/api/openapi.yaml`: a `Server<Name>Request` in `ServerRequest`'s `oneOf` —
   `driver` with your key as its one value, `<<: *serverFormProperties`, and your own fields, each secret with its
   `clear_<name>` — and a `Server<Name>TestRequest` (the same, with `id`) in `ServerTestRequest`'s. Then
   `pnpm api:types`.
6. **The panels** need nothing: the picker's card comes from your description and traits, the form from
   `DriverFields`.
7. **Tests**:
   - `tests/Unit/Providers/<Name>/<Name>DriverTest.php` — its card, every refused field reported at once, the address
     rule, a stored secret kept while the address stays on its host and refused once it moves to another, a proxy is
     switched on or the TLS check changes (as `PasarGuardDriverTest`);
   - client and provider tests against the fake panel — `$this->panelHttp()` (`tests/Support/FakePanel`: queue answers
     with `ok()`, `fail()`, `raw()`, `refuse()`; read what was sent with `calls()`, `request(i)`, `params(i)`,
     `options(i)`) —, and, when the panel publishes a description of its API, a contract test that holds every request
     your client sends to it (as `ThreeXuiContractTest` does with `tests/Fixtures/3x-ui-openapi.json`, through
     `tests/Support/PanelDescription`), `configsOf()`'s route among them, with a pseudo-config, an empty answer and a
     client not found;
   - every operation against the ways a call fails, `tests/Support/PanelFailures::all()`, each with whether a write that
     met it may have been done; and a success without what was asked for, which is a failure too;
   - a feature test through the servers API and a sale (as `PasarGuardConnectorTest`);
   - `DriverFormsTest` then holds your request shapes to your form by itself, and `PanelSecretsTest` asks for a case of
     each secret your form keeps; `AnswerNotUnderstoodTest`, `ReadBeforeWriteTest`, `WriteMaybeDoneTest` and
     `PanelNotUnderstoodTest` fail until each has your connector's line, or says by name why it has none.
8. **Try it** on a real panel from a shell: `php bin/console panel:probe <key> <url> -t <token>`
   ([Console commands](Console-Commands.md)).

### What a connector claims

What a connector does not claim, the shop does not offer. Each part of `DTO\Capabilities` is false, null or "any" until
the connector says otherwise:

| Claim | The panel | The shop then |
|---|---|---|
| `inbounds` | seats clients on inbounds the owner picks | sells from those; without it a server is sold whole |
| `oneInbound` | keeps a client in one inbound only (Rebecca's services, WGDashboard's configurations, IBSng's groups) | sells from one at a time |
| `names` | takes these lengths, characters and separators in a client's name (a `DTO\ClientNameRule`) | makes its own names fit, and refuses a typed one that does not ([a name's rule](#clients-in-and-out)) |
| `ipLimit` | holds a client to `ClientSpec::$ipLimit` | sells «کاربر اضافه» |
| `linkRotation` | renews a client's credentials, and so its link | offers «تغییر لینک» |
| `noLinks` | may serve no subscription links (`servesSubscriptions()` false; 3X-UI, W-UI and VPN-UI with that service off; WGDashboard, wg-easy, X-Panel and IBSng always): one sentence, why and what the owner does then | says it wherever it says so: the server's reason, a refused sale, a check, the bot |
| `configs` | gives a client's config links (`configsOf()`) | lets a server deliver configs ([what customers get](Servers.md#what-customers-get)); else `ServerReadiness::noConfigs()` says what to deliver instead: the link, or on a panel without links what it does give |
| `credentials` | gives a client's username and password (`ClientInfo::$credentials`, either part null when unknown) | lets a server hand them over (`Enums\Delivery`), else `ServerReadiness::noCredentials()` says what to deliver instead; keeps the last read, encrypted (`ServiceCredentials::keep()`: a read without a password keeps the one kept) |
| `switches` | switches a client off and on again and keeps it so (`setClientEnabled()`) | sells a «پرداخت به ازای مصرف» plan on it, or moves such a service there ([the meter](Internals-Commerce.md#pay-as-you-go)); stops a server's services, «توقف سرویس‌ها» ([freezing](Internals-Services.md#freezing-a-servers-services)) |
| `wholeDayTerms` | keeps a term waiting for the first connection in whole days, rounded up (S-UI, F-UI, W-UI) | allows for that day as it looks for an update whose answer never came (`ProvisioningService::tookTerm()`) |
| `wholeDays` | keeps deadlines in whole days too (Hiddify, Eylandoo, X-Panel); implies `wholeDayTerms` | allows a deadline less than a day later as well |
| `packages`, `addDays` | sells fixed packages (a reseller's plans); adds whole days to a term | below |
| `delivery` | is best handed over so (a `Delivery`; the subscription link unless said): `Configs` on WGDashboard and wg-easy, `Credentials` on X-Panel and IBSng, whose panels have no link | starts a new server's «تحویل سرویس» on it, so that a server just added can sell; the owner may choose another, and a server saved before keeps its own |
| `quota` | holds a client to `ClientSpec::$totalBytes`; true unless a connector says false: wg-easy, whose panel counts traffic and cuts nobody off, and a «پنل سفارشی» whose recipe does not send the limit in every request that sets a user's terms ([Custom panel](Custom-Panel.md#a-traffic-limit-on-the-panel)) | where it is false, sells, renews, gives and moves there only services of unlimited traffic, and refuses the rest before anyone pays ([on a panel that holds no traffic limit](Internals-Services.md#on-a-panel-that-holds-no-traffic-limit)). wg-easy's connector refuses a limit before it writes all the same, as the last line; a custom panel's does not |
| `quotaStep` | keeps a quota in steps of so many bytes, rounded up, so it reads back less than one step above the one sent (Eylandoo, a hundredth of a MB); 0, unless a connector says otherwise, is to the byte | takes such a quota for the one it sent as it looks for a sale or an update whose answer never came |
| `mostDevices` | holds a device limit up to this one, a larger one being no limit there: sent so, and read back as none (Eylandoo 99, IBSng 254); 0, unless a connector says otherwise, is any number | takes "none" for a larger limit it sent, as it looks for a sale or an update whose answer never came, and sells no «کاربر اضافه» for a service past it (`devicesHeld()`) |

**A package panel**'s client implements `Contracts\PackagePanel` beside `ProviderInterface`:

- Its inbounds are its packages, each `InboundInfo` with a `DTO\PackageTerms`: the title, `totalBytes` (0 unlimited), whole
  `days` (0 never ends), `ipLimit` (0 none) and the panel's own `price`, shown to the owner and never compared.
- `createClient()` gets exactly one of their keys and leaves the terms to the package; `renewClient($name, $packageKey)`
  buys it again (the panel adds it at once or queues it); `addDays($name, $days)` adds days where `addDays` is claimed,
  else throws `UnsupportedOperationException`. Each answers the client as read after.
- Each of the three costs the owner's credit there: a lost answer is `mayHaveBeenDone()`, and the shop never sends it
  again.
- `ProviderRegistry::sellsPackages($server)` is the one question the shop asks: it then pairs each plan with one package
  of the same traffic, days and devices, renews by buying it again, and offers nothing that sets a service's traffic or
  end there.

More contracts, each only where the panel calls for it:

- `Contracts\HasBalance` (the client's): `balance()`, what the shop's own account there has left and whether it is
  blocked. The sync keeps it on the server, and a blocked one sells nothing.
- `Contracts\EndsInTime` (the client's): `within()` and `ranOutOfTime()`, for one whose single question may take many
  requests; the connection test gives them one time together.
- `Contracts\SoldOnceTried` (the driver's): `passed()` and `soldUntriedSince()`, for one whose servers sell only once a
  test run passed or the owner chose to sell without one.
- `Contracts\ShapedPerServer` (the driver's): `capabilitiesOf(Server)`, for abilities that depend on the server's own
  settings — `capabilities()` stays the most any can, for the add-server picker —, and `problemOf(Server)`, why it cannot
  sell yet in the owner's words, or null. Hiddify Manager is one (its configs come from under where its users' links
  start: only once the shop knows where), Guard (its revoke renews the link, not the key its configs carry: no rotation
  on a server delivering configs), Eylandoo (whether its revoke renews what the configs carry is not documented: the
  same) and «پنل سفارشی» (what its recipe says). So ask `ProviderRegistry::capabilities($server)` wherever you have the
  server; a key alone (`capabilities('3x-ui')`) answers the connector's most. Read the server's own attributes alone in
  `capabilitiesOf()`, never a clock, a shop setting or another row: the registry keeps its answer while those attributes
  stay as they are.

### Clients in and out

- **`ClientSpec`**: the name, quota, an `Expiry` — counted from the first connection, fixed, or never —, an IP limit, the
  Telegram id or none, a comment, and `enabled`. Both `createClient()` and `updateClient()` leave the client on or off as
  `enabled` says: a service moved while switched off is made switched off on its new server. A panel that makes users
  switched on only, as PasarGuard does, switches the new one off at once, and takes it back if that is refused. A panel
  with no term from the first connection starts one at once: `Expiry::endFrom($now)` is its end.
- **`ClientInfo`**: the name, whether it is on, counters, quota, expiry, the subscription link, presence, the IP limit the
  panel keeps or none (the sync copies it onto the service), and the username and password where claimed.
- **A name's rule** (`Capabilities::$names`, a `ClientNameRule`): its lengths, its characters, whether two separators
  may stand side by side, and lower case alone (`$lowercase`). Two parts are for a panel that makes an account of its
  server out of the name (X-Panel): `$prefix`, what every name the shop makes there begins with — in the panel's own
  characters and case —, and `$without`, words no name may hold, in any case. `fit()` makes the shop's own names so, and
  `problem()` refuses one that is not; `led()` puts a name under the prefix, `bare()` is a name without it, and `room()`
  how many characters are left for the shop or the buyer to fill. `ClientNaming` renders the shop's names to `room()`,
  so the prefix never costs one its number. A name a buyer types is lowered and put under the prefix (`asTyped()`: "ali"
  is "xp_ali"), but what is judged a name of their own is what they typed, without the prefix, and the lengths a refusal
  says are of that too. A client the panel has already keeps the name it has.
- **What a panel cannot answer** is a `null` there, or an `UnsupportedOperationException`: `status()`, `listClients()` (the
  sync then asks client by client), `rotateClientCredentials()`, `configsOf()`.
- **`findClientByLink()`** says whose a `DTO\ClientLink` is — a subscription link's tokens, or a config's credentials —
  for a customer claiming a client made by hand ([Services added by their link](Service-Claims.md)). A link's last two
  path parts are kept together too, in the link's order (`ClientLink::$pairs`), for a panel whose link names its client
  beside the token (Marzneshin's `/sub/{username}/{key}`, Eylandoo's `/sub/{token}/{username}`): there the name may be
  short, and one of the two must be long enough to be a token. An `ssh://` link gives its username and password, whole
  and each alone. Match whatever your panel's links carry, and never trust a token you cannot verify: PasarGuard signs
  its tokens, so its connector asks the panel's own subscription route (`…/{token}/info`, found with
  `Support\SubscriptionPath`) whose user a token is. A claim that met the panel's limit of calls throws its failure
  `->quiet()`: a customer's try puts no server in backoff.
- **`configsOf()`** gives the client's config links as its panel gives them now, one per inbound or host it has, in any
  scheme, or the line of a config that is a file ([below](#configs-that-are-files)). The shop makes up none of its own
  (X-Panel's `ssh://` links, whose parts alone its API gives, are written as its own page does), and asks only for a
  running service, never by the sync (`ServiceConfigs`).
  - Ask an admin route, or where the panel has none for them a route of the user's beside it (Hiddify's, Marzneshin's; a
    custom panel's is its recipe's) — never the address the customer's own app reads, which counts a device, records the
    read or changes its answer by the app asking.
  - Pass what it gives through `Support\ConfigLinks::clean()` — `fromBody()` for a subscription's body, base64 or plain
    lines —: it drops what is no config (a web address, a link that only installs a subscription in an app, a remark-only
    pseudo-config, a duplicate) and keeps `MOST` (30) of at most `MAX_LENGTH` (4000) characters each.
    `ConfigLinks::carrying()` keeps those with the client's own credentials, for a panel that may answer stale configs or
    ones of no client.
  - A client the panel answers with placeholders (ended, limited) has an empty list; one it does not have is a
    `NotFoundException`; a release of the panel without the route, an `UnsupportedOperationException`.
  - A panel draws random parts on every read (Reality's sni and short id, host pools): never compare whole links.

### Configs that are files

A WireGuard panel gives a `.conf`, not a link. `Support\ConfigFile` carries such a file as one line among a client's
configs: `conf://<the text in URL-safe base64>#<the file's name>`. Everything that keeps, counts and refreshes configs
treats it as any other line, so a connector that has one gives `ConfigFile::line($name, $text)` from `configsOf()`
(WGDashboard's and wg-easy's) and claims `configs`, with `delivery: Delivery::Configs` where the panel has no link at
all.

- **`line()` is null for a text it will not carry**: an empty one, one that is no UTF-8 text or holds a NUL, one over
  `TEXT_MOST` (2800 bytes, so that its line stays within `ConfigLinks::MAX_LENGTH`). Fail then, saying so: half a file
  is never handed over. The text is the panel's own; the name always ends in `.conf` (`update.bat` is
  `update.bat.conf`), cut before it to the 15 characters WireGuard's apps take, its start and its end kept.
- **Only `line()` makes such a line**: `ConfigLinks::clean()` drops a `conf://` line a panel lists among its links, or a
  hijacked panel could have the shop's bot send its customers a file of its own.
- **`is()` says that a line is a file's**, by its scheme in either case; **`read()` gives its name and text**, null for
  a line that holds no whole file, which is said to be unavailable wherever it would be shown. **The line itself is
  never shown to anyone**: only what shows a config to a person tells a file apart.
- **The customer's bot** (`ServiceCard`): `block()` puts the file's name in `%configs%`, `delivery()` lists the files in
  `ServiceDelivery::$files`, and `deliver()` sends them after the messages (`sendFiles()`): a document, then the QR card
  of its text. Nothing thrown there reaches the caller, since the first message has gone: a file Telegram refuses is
  logged, the next is tried, and the customer is told once (`ConfigsUnavailable`). After a second outage or flood wait
  the rest are left. When a file certainly did not go (`TelegramApiException::didNothing()`), nothing is said into the
  outage: the same `ConfigsUnavailable` is owed through `OwedMessages`, never with the file's text. `showConfig()` shows
  the text and its code and sends the document under them; a service whose only config is a file opens straight on it
  (`SubscriptionHandler::configs()`).
- **`QrCard::renderFile()`** draws a file's text at 8 pixels a module or more, and none longer than `FILE_TEXT_MOST`
  (450 bytes): Telegram shows a photo at most 1280 pixels a side, the plate is 0.57 of that, and a code of 81 modules,
  the largest that fits so, holds 450 bytes at level M. Its card is the middle square of the shop's background, 1280 a
  side at most, so nothing is scaled down. The bot and the Store API's `qr?config=N`
  (`CustomerSubscriptions::qrCard()`) both use it.
- **What is kept of a delivery** (`ServiceDelivery::$words`: the website's notice, and the email) has the file's name
  and where to get it (`ConfigFileKeptElsewhere`), never its text, which holds the customer's private key. An `ssh://`
  link, which holds the password, is kept so too (`ClientLink::isAccount()`, `CredentialsKeptElsewhere`).
- **Staff's bot** (`SubscriptionScreen`): the name, and a button (`cf`) that sends the file, marked with the config and
  the customer it was drawn for: nothing is sent once either changed or the service is gone.
- **The panels and the mini app** read the line in `lib/config-links.ts` — `isConfigFile()`, and `configFile()`, which
  gives the name and the text exactly as `ConfigFile::read()` does: change the two together —, and `configsText()`
  leaves files out of «کپی همه». `ConfigFileRow` is the panels' row, with no QR code; `KeepFile` the mini app's way to
  save one.

### Reading an answer

Talk to the panel through `Support\PanelHttp` alone: the shop's one outgoing client with the connection's TLS rule,
timeouts and SOCKS5 proxy, no redirect followed. An answer is read to what the memory PHP has left can decode
(`PanelHttp::most()`: a twelfth of it, 64 MiB at most), and one past that is a `ResponseTooLargeException`. A list the
panel does not page is then an `UnsupportedOperationException` from `listClients()`, so the shop asks for each client on
its own; `UserPages::each()` asks for smaller pages by itself. A panel whose clients are found in that list alone marks
the failure `findsClients()`: every call about a client fails so, and the server is recorded out of reach. Another client would pass the server's proxy by. Read the
answer with it too. **An answer that was not understood is a failure, never "nothing there"**: read as none, it would
tell the shop that a client, or every one, is gone.

**"Gone" is final**: the service is marked deleted, and no later sync reads it. So answer null, or `NotFoundException`,
only on the panel's own words for a missing client, matched whole — never on a word they hold ("no such" is in SQLite's
"no such table" too) —, or on a list that shows it is whole: a total no larger than what was read. Where the words do
not say which row is missing (gorm's "record not found" to a write), read the client before you call it gone.

- `PanelHttp::json($response, $write, $hints, $hide)` gives an answer's JSON object or list — a refusal's too, which you
  then read by its status and words. A redirect, a page, JSON cut short and, to a read, a success without a body or with a
  bare value are an `UnexpectedResponseException`. To a write (`$write`) such a success is the write done, `[]`, and a
  2xx with JSON cut short, or of another shape than the panel's (`unreadable()`), is a failure `afterWrite()`.
- `$hints` is a `Support\AnswerHints`, your guesses at the cause in the panel's terms: a redirect, an unknown route, another
  site's page, a status that says more.
- A panel with an envelope of its own (3X-UI, S-UI, VPN-UI) checks it first, and throws `PanelHttp::unreadable()` for
  anything else.
- `PanelHttp::rows($answer, 'users')` gives a list an answer holds under a key: without the key it is a failure, with
  `null` (Go's empty list) it is empty. `PanelHttp::strings()` does so for a list of words — a client's links — and
  `Support\UserPages::each()` for a list read page after page.
- A client asked for by name is held to that name: a success that does not name it is an `UnexpectedResponseException`,
  never a client without limits — to a write, `afterWrite()`.
- **A connection test is held to what it must find** — the panel's inbounds, its version, the admin's scopes —: one that
  passes on any JSON says yes to another site.
- `Support\Raw` reads loosely typed JSON, `PanelConnection::origin()` is the address without its path,
  `Support\WireGuardKey` makes a private key, and `Support\MarzbanFamily` holds what Marzban's descendants share (a user's
  term, note and shape, a refusal's `detail`, a new user switched off or taken back).

**An admin's sign-in** goes through `Support\PanelSignIn`: you give it the sign-in (`$trade`: the username and password for
a token, or for a session's cookie, as VPN-UI's) and each call as a closure of the token. It signs in once, keeps
the token for the client's life and — given
`Support\PanelTokens` and the saved server's id — across requests, drops one the panel answers with a 401 and signs in
once more, and marks a sign-in's failure `beforeWrite()`. A connector that keeps a session of its own (3X-UI, S-UI:
cookies) wraps its sign-in in `ProviderException::readBefore()`.

**No secret in a failure.** A panel may write back what it was sent, and its words are shown, kept, reported and logged.
The server's own secrets — its form's, its address's path, what the request signed in with — are masked for you:
`PanelHttp::send()` tells `Support\PanelSecrets` whose panel is asked, and every `ProviderException` is masked as it is
made. Three things are yours:

- a form's secret kept in a column of its own joins `PanelSecrets::COLUMNS`;
- a sign-in's header is known by its name, which must hold "auth", "key", "token" or "cookie";
- a customer's secret the call carries is named to `send()` in the option `PanelHttp::CARRIES` (a link's token in a path
  or a query), or masked by the `$hide` you give (new credentials).

Nothing of a body that begins as JSON is ever quoted. Words are masked **before** they are cut — a cut through a secret
leaves a part no mask finds —, and your rules read them **before** they are masked: a panel whose password is «admin»
says "•••• is limited" in `panelMessage`. So an exception works out what its rules need as it is made.

### Failures, and writes that may have been done

| Exception | For |
|---|---|
| `ConnectionException` | nothing answered: built by `PanelHttp`; `withHint()` adds a remedy only your panel knows (Remnawave's, for a request it drops) |
| `AuthenticationException` | the shop's credentials: a missing or refused token (`rejectedToken($httpStatus, $hint, $said)`), a missing scope, a refused login, a two-factor code, a session, a CSRF token |
| `UnexpectedResponseException` | an answer that is not the API's |
| `NotFoundException` | a client the panel does not have — never a route it does not have |
| `UnsupportedOperationException` | what the panel, or this release of it, cannot do |
| your `PanelApiException` | the panel said no, and why; a `hint` in the panel's own words (its menus, its pages) where the owner can fix it |

`ProviderErrorPresenter` words each for the owner, who runs the servers, and in one plain word for anyone else. Two
statuses of your `PanelApiException` mean something to a sale: a **409** from `createClient()` is a name taken, and so
is a **403** that hides another admin's user (`hidesAnothersClient()`: any 403 by default — override it when your panel
also answers 403 for a permission its admin lacks, as PasarGuard, Rebecca, Zagros and W-UI do). The shop then tries
the next name. A refusal that leaves the whole server out of use says so with `unavailable()` (HMPanel's 429,
PasarGuard's admin with all access blocked): it is recorded on the server, which backs off.

**Whether a write was done** is what the shop asks of every failure, `mayHaveBeenDone()`: true, and it looks on the panel
before it does anything again; false, and it takes the write for one never made. A failure answers by itself:

| It may have been done | It was not |
|---|---|
| A timeout, or a connection cut, once the request was sent | A connection never made, a timeout while connecting among them |
| A 5xx page (a proxy that gave up waiting) | Any other page or refusal |
| A 5xx to a write, in JSON: build your exception with `write: $method !== 'GET'` | A 5xx in the own words of a panel known to roll a failed write back (Rebecca's `detail`), or whose envelope is its verdict (3X-UI's `msg`): say so in its exception. Without those words it is a gateway's |
| A success in JSON of another shape, or cut short | A page with a success (but for NX-Panel's), or a redirect |

What it cannot know, your connector marks:

- `->afterWrite()` — the panel took the write and a later step failed: the read of the client that follows it, say (wrap
  that rest in `ProviderException::afterwards()`).
- `->beforeWrite()` — nothing of the write is on the panel: a read made before it failed (a name check, the client looked
  up: wrap it in `ProviderException::readBefore()`), or the connector took the write back (a client made and deleted
  again). Otherwise a client of that name already there would be taken for the shop's.
- `->inPart()` — a change of several writes, of which some may be there and not the others (NX-Panel's new link,
  W-UI's, VPN-UI's): the shop then never takes the new link it finds for the whole change.

The last mark put on a failure counts: a sign-in that failed between two writes of one change is `beforeWrite()` for the
second and, thrown on, `afterWrite()` for the change.

### The connectors

What each panel does its own way, and what its connector does about it: twenty for a panel of their own, and
[«پنل سفارشی»](#the-custom-panel) for any other.

- **3X-UI** (`Drivers/ThreeXui`) targets the v3 panel API: `ThreeXuiClient` (an API token as a bearer, or a cookie
  login — the CSRF token replayed, a TOTP code when a secret is kept — signed in again once on a refusal), `ThreeXuiApi`
  (one method per endpoint the shop calls), `ThreeXuiProvider`. A term from the first connection is the panel's own
  "expire on first use". Its envelope, `{success, msg, obj}`, is one other products answer in too, so each read's `obj` is
  held to what was asked: `testConnection()` to the panel's inbounds (each with its id and protocol; none on a new
  panel), a list to being one, the settings to `subEnable`, a client's traffic to `up` and `down`. A client is gone on
  its "client not found" alone (`ThreeXuiApiException::$missing`); a write that missed a "record", or the client's
  counters, has the client read first.
- **PasarGuard** (`Drivers/PasarGuard`, 3.1+): `PasarGuardClient` (an API key, 5.1+, or an admin's username and
  password traded for a token it keeps) and `PasarGuardProvider`. Its **groups** are what a server sells (a user reaches
  inbounds only through groups), a term from the first connection is its *on hold*, and it has no per-user IP limit, so
  a plan's device count is not enforced there.

  A username is 3 to 128 letters, digits and `_ - . @`, never two of
  those side by side; a user kept switched off by an update is `disabled` with its term (one still on hold keeps its
  duration for the switch back on). Its API cannot clear that duration either (0 is "no change", a negative one is
  refused), and PasarGuard 5.1 and later puts any switched-off user carrying one on hold when it is switched on: a
  service the shop knows is not waiting — a fixed end, or none — is put back active, so it never starts its old term
  over its end at its next connection. A user is made with `auto_delete_in_days: -1`, so the panel's clean-up of ended
  users (5.6's cleanup setting, `USERS_AUTODELETE_DAYS` before) never deletes it — PasarGuard sets a user's own days
  only as it is made —, and every update sends `data_limit_reset_strategy: no_reset`. A traffic reset is the panel's
  own `POST …/reset` (before 5.1 it makes a user on hold active; the update the shop sends right after a reset —
  `ProvisioningService::applyTerms()` — puts the waiting term back). The note is cut to PasarGuard's 500 characters.

  A 403 is a missing right (`AuthenticationException::insufficientScope()`) only when the panel says "Permission denied…" to an API key; "your account has been disabled" is a refused login;
  a 5xx in JSON to a write is `mayHaveBeenDone()`, as Marzban's; every other is `PasarGuardApiException::refused()`, with
  a hint for what PasarGuard's words name — another admin's user (3.x–4.x's "You're not allowed", the one 403 whose
  `hidesAnothersClient()` is true: a taken name to the shop), a role's missing permission, an admin out of traffic, *Require template*, a role's limits, demands the shop never meets
  (an on-hold timeout, a HWID limit), a group gone. "Admin is limited — all access blocked" is `unavailable()`: the
  server out of use until the admin gets traffic; "write actions blocked" refuses the call alone. From 5.0 an admin
  whose role reads only its own users (the built-in operator) is told "User not found" for another admin's: it reads
  as no client, and a name refused with a 409 is taken all the same (above). Such a role may read only
  `GET /api/groups/simple`: `listInbounds()` falls back to it on "Permission denied" (ids and names, each group on — a
  group switched off on the panel cannot be seen, and the card's notes say to take it off the server's plans, or a
  service on it is made without configs).

  A link claimed is shown to the panel's own `…/{token}/info` under the subscription path read off a user's link — of
  more than one folder, the last three are tried, longest first, by asking that user's own token. 5.6 marks
  the routes by username for removal in 6.0 (`/api/user/by-id` is the one that stays); the connector still uses them.

  **Its API is assumed, not recorded**: it was written from PasarGuard's source, and the project has no description of it
  and no answer of a real panel, so no contract test holds this connector to one. With such a panel at hand, check these
  and report what differs:
  - `POST /api/admin/token`, a form of `grant_type` (`password`), `username` and `password`, answers `access_token`, sent
    as the bearer from then on; an API key goes as `X-Api-Key`;
  - `GET /api/system` answers `cpu_usage`, `mem_used`, `mem_total`, `disk_used`, `disk_total` and `uptime_seconds`;
  - `GET /api/groups` answers `groups`: `id`, `name`, `inbound_tags`, `is_disabled` and `total_users`;
    `GET /api/groups/simple` the same list with `id` and `name` alone;
  - `GET /api/users`, by `offset`, `limit`, `sort` (`username`) and `load_sub`, answers `users` and `total`;
  - `POST /api/user` is sent `username`, `group_ids`, `data_limit` (bytes, 0 unlimited), `data_limit_reset_strategy`
    (`no_reset`), `auto_delete_in_days` (-1), `status` (`active` or `on_hold`), `expire` (unix seconds, 0 for none),
    `on_hold_expire_duration` (seconds) and `note`, and answers the user;
  - `/api/user/by-username/{username}` answers the user to a `GET`; to a `PUT` of the same fields but `username`,
    `group_ids` and `auto_delete_in_days` — a switch, `status`, with `on_hold_expire_duration` for a term still waiting — the
    user as changed; `DELETE` deletes it; `POST …/revoke_sub` answers the user with a new link, `POST …/reset` sets its
    usage to zero;
  - `GET /api/user/{id}/subscription/links` answers plain text, a config a line;
  - `GET {subscription path}/{token}/info`, without credentials, answers the user's `username`;
  - a user is `id`, `username`, `status` (`active`, `on_hold`, `disabled`, `limited` or `expired`), `used_traffic`,
    `data_limit`, `expire` (ISO 8601 or unix seconds), `on_hold_expire_duration`, `online_at`, `subscription_url` and
    `proxy_settings`, by protocol: an `id`, a `password`, an `auth`, WireGuard's `private_key`;
  - a refusal says why in `detail`: a 404 "User not found" is no such client, "Not Found" a route the panel lacks, a 409 a
    name taken, and a 403 as above.
- **HMPanel** (`Drivers/HmPanel`, 2.5+), a panel over several 3x-ui panels: `HmPanelClient` (its key API under
  `/api/v1`, an `hmp_…` key as the bearer — the one way in: `PanelCredentials::fields()` with no `loginHint` offers the
  token alone) and `HmPanelProvider`. A client is found by name through `/v1/clients/lookup` and then called by
  HMPanel's own id, which the client keeps; inbounds are those of its 3x-ui panels, keyed `<panel id>:<inbound id>`, and
  a sale on two panels' inbounds is refused before it is sent (a client lives on one). Its term and device limit are
  3x-ui's, passed on (`ThreeXui\Support\ExpiryTime`). No status (its key API has no host statistics) and no rotation; a
  link claimed is looked up by the panel and counts only by one of the client's secrets — its token, subscription id
  or UUID —, never its name. The key answers 60 calls a minute by default: a 429 is an `HmPanelApiException` that
  counts as the panel out of reach, so the server backs off — but met by a customer's link claim, it fails that claim
  alone, quietly: a claim puts no server in backoff. Another admin's client is a 404 to the key, never a 403, so
  `hidesAnothersClient()` is false. A client's id looked up before a change is `readBefore()`'s.

  **Its API is assumed, not recorded**: the project has no description of it and no answer of a real panel, so no
  contract test holds this connector to one; its tests prove only that it does what it assumes. With such a panel at
  hand, check these — each address under `/api` — and report what differs:
  - `GET /v1/me` answers `scopes`, a list of words: `*`, or `clients.read`, `clients.write`, `clients.renew` and
    `inbounds.read`;
  - `GET /v1/inbounds` answers `data`, a list: `id`, `tag`, `remark`, `protocol`, `port`, `panel.id`, `panel.name` and
    `panel.panelType` (`3x-ui`);
  - `POST /v1/clients` is sent `email`, `inboundIds`, `total` (bytes, 0 unlimited), `expiryTime`, `limitIp` and `remark`,
    and answers the new client's `id`;
  - `GET /v1/clients/{id}` answers a client; `PATCH` there is sent `enable`, `total`, `expiryTime`, `limitIp` and `remark`
    — a switch, `enable` alone —, and the client is read again; `DELETE` there deletes it;
  - `POST /v1/clients/{id}/reset-usage`, without a body, sets its usage to zero;
  - `GET /v1/clients/lookup?key=…` answers the client of a name, a token, a subscription id or a UUID;
  - `GET /v1/clients/search`, by `page` (from 1), `search` and `limit` (200), answers `data`, a list of clients, the
    newest first, and `total` (a name is searched for to the end of its matches, 5 pages at most: past them, or on a
    search that does not page, the client is not known to be gone);
  - `GET /subscriptions/{token}/nodes`, by the client's token or its `id`, answers a list, the config in each item's
    `link`;
  - a client is `id`, `email` (its name), `enable` (without it, a `status` other than `disabled`), `upBytes`,
    `downBytes`, `totalBytes`, `expiryTime` (milliseconds; negative, a term from the first connection), `limitIp`,
    `subscriptionUrl`, `subToken`, `subId` and `panel.type` (`3x-ui`);
  - a refusal says why in `message`, or `error`: a 404 "Client not found" or "Subscription not found" is no such client,
    one starting "Cannot GET /" a route the panel lacks, a 403 "Missing scope: …" names the scope, and a 429 is the key's
    calls a minute run out.
- **Marzban** (`Drivers/Marzban`, 0.8+): `MarzbanClient` (an admin's username and password, the one way in — Marzban's
  API has no keys, so its form is `PanelCredentials::loginAlone()` —, traded at `POST /api/admin/token` for a bearer
  token, `Support\PanelSignIn`) and `MarzbanProvider`.

  The token outlives a request: `Support\PanelTokens` keeps it in `storage/cache/panel-tokens` (the container's
  `panel.tokens`), encrypted with `APP_KEY`, in a file named by a keyed hash (`Encrypter::mac()`) of everything it was
  issued for — the saved server, the panel's address, the proxy and the TLS check, the username and password —, until a
  margin before the `exp` its JWT names: 10 minutes, or a tenth of its life when that is shorter (a day's life when it
  names none); a 401 drops it and signs in once again. Marzban reports every sign-in to its Telegram admins, so the shop
  signs in seldom; a server being tried before it is saved keeps its token for the client's life alone. The same store
  keeps Guard's, Zagros's, VPN-UI's and Marzneshin's sign-ins (below).

  Inbounds are the Xray config's, keyed by their tag (`GET /api/inbounds` lists them by protocol): a user is made with a proxy of each protocol its inbounds speak, its
  settings left for the panel to mint, and the tags by protocol (which Marzban keeps as the inbounds of those protocols
  the user is left out of, so one added later reaches it) — a tag the panel lacks is a `MarzbanApiException` before
  anything is sent, and the panel's own refusal of an inbound gone or a protocol disabled carries the «Core Settings»
  hint (`MarzbanApiException::refused()`). A user is made with `auto_delete_in_days: -1`, so the panel's own clean-up
  of ended users (`USERS_AUTODELETE_DAYS`) never deletes it — the API sets that only as a user is made. A term from the
  first connection is its *on hold* (`on_hold_expire_duration`), a deadline its `expire` (0 for none); a user is made
  active or on hold only, so one wanted off is made, then disabled — deleted again when that is refused.

  Every update and switch reads the user first and sends its `next_plan` back (Marzban's update drops one it is not sent); an update
  sends `data_limit_reset_strategy: no_reset` (the quota is once a term, whatever reset an adopted user had), and a
  switch back on that is no return to on hold sends the user's `data_limit` and `expire` too, which `update_user`
  judges at once (limited or expired) where a bare `active` would wait for the panel's next review. Marzban's API
  cannot clear an on-hold duration (it reads 0 as "no change"), so an update replacing a waiting term overwrites a
  duration left on the user with `-1`, which Marzban reads as none; a duration on a switched-off user without a
  deadline is read as waiting, as the panel reads it.

  A delete reads the user first: one no admin owns (`admin` null —
  made by the `.env` sudo admin, or its admin removed) is switched off before it is deleted, since Marzban 0.8.2–0.8.4
  deletes such a user from its database and then fails with a 5xx (its issue #1634) before taking it off Xray; a 5xx
  after which the user is gone (a `NotFoundException` on reading it again) is the delete done. If the delete is
  refused, or fails with a 5xx while the user is still there, a user switched off for it is switched back on as it was;
  one the panel will not switch back on stays off, the refusal then a failure after the write
  (`ProviderException::afterWrite()`). A traffic reset puts a user's status back as it was — Marzban's own reset makes
  one on hold active with no end, and in 0.8.x a switched-off one active too (a misread status test, fixed in its
  unreleased development line); a status it cannot put back is a failure after the write.

  No per-user IP limit; a username of 3 to 32 `A-Za-z0-9_` (Marzban takes `- . @` after three of those, which the shop's
  names do without); rotation is `revoke_sub`. The link is `subscription_url`, made absolute on the panel's address; a link claimed is shown to the panel's own `…/{token}/info` — the subscription path found off a
  user's link, the last three folders before its token tried when there are more —, three parts of the link at most,
  each of 15 characters or more; a config's credentials are matched against the users' proxies. Status from
  `/api/system` and `/api/core`, without disk or uptime. A sudo admin's panel is listed 500 users a page, 100 pages at
  most (beyond, `UnsupportedOperationException`: the sync asks client by client); another admin's never is — it sees
  only the users it made —, so its sync and an import ask service by service, and another admin's user is a 403 with a
  hint to sign in as a sudo admin. Its contract test holds every request to `tests/Fixtures/marzban-openapi.json`.
- **Rebecca** (`Drivers/Rebecca`, 1.0+, Marzban's descendant rewritten in Go): `RebeccaClient` (an admin's `rk_…` API key
  as the bearer — the one way Rebecca asks bots in: `PanelCredentials::fields()` with no `loginHint`; its `{"detail": …}`
  refusals become a `RebeccaApiException`, with hints for another admin's user, a permission the key's admin lacks and
  a service gone or without hosts; one with a 5xx to a write is a refusal all the same — Rebecca rolls the change back —,
  but a 5xx without `detail` is a gateway's, and the write maybe done)
  and `RebeccaProvider`.

  A user belongs to exactly one **service**, so the services
  are the inbounds (`GET /api/v2/services`, keyed by id; one without an active host or marked broken is disabled), and
  a sale naming several is refused before anything is sent (`RebeccaApiException::severalServices()`). A term from the
  first connection is its *on hold*; a user is made active or on hold only, so one wanted off is made, then disabled —
  deleted again when that is refused. Every update and switch reads the user first and sends one `PUT` of the fields
  it sets — Rebecca keeps what is absent, the service, link and next plans among it; an update sets
  `data_limit_reset_strategy: no_reset` —, `expire` only to set a deadline
  or, as `0`, to take off one the user had: a non-full-access admin needs a permission for unlimited validity, on hold
  or not (`term()`); `on_hold_expire_duration: 0` clears a waiting term, which Marzban's API cannot. A traffic reset
  is the panel's own (a limited user back to active, any other kept); rotation is `revoke_sub`; delete is the panel's
  soft delete.

  The IP limit is held per user, but the user list leaves it (and a waiting term) out: `listClients()`
  reads a user on hold, or switched off without a deadline, on its own, and says the rest's IP limit is unknown
  (`ClientInfo::$ipLimit` null — the import then reads each such client on its own). Only a `sudo` or `full_access`
  admin's panel is listed (`GET /api/admin`'s role), 500 users a page, 100 pages at most; a standard or reseller admin
  sees its own users, so its sync and an import ask service by service. Presence is `GET /api/users/onlines`; status is
  `/api/system`. A link claimed shows its tokens, and a VLESS or VMess config's id written as the credential key, to
  the panel's own `…/{identifier}/info` (the username under `user`) under the subscription path read off a user's token
  link — four parts at most, each of 15 characters or more; Trojan and Shadowsocks passwords are hashes of the key and
  match no one. A username is 3 to 32 `A-Za-z0-9_.@-`.
- **Remnawave** (`Drivers/Remnawave`, 2.1+, 3.x included): `RemnawaveClient` (its NestJS API under `/api`, every answer
  inside `{"response": …}`; an API token made in the panel — an HS256 JWT, `eyJ…` — as the bearer, the one way in:
  Remnawave refuses an admin's own sign-in token for API calls, and its password sign-in wants a browser, so
  `PanelCredentials::fields()` has no `loginHint`) and `RemnawaveProvider`.

  Remnawave drops, with no answer, a request
  that came through no HTTPS reverse proxy (no `X-Forwarded-For`, or an `X-Forwarded-Proto` other than https): to a
  plain `http://` address on the shop's host or its private network (`localhost`, a loopback, private or shared
  `100.64.0.0/10` IP, a host name of one word — a Docker service's —, or one under a private suffix such as `.lan`,
  `.local`, `.internal`) the client adds `X-Forwarded-For: 127.0.0.1` and `X-Forwarded-Proto: https`
  itself; across the internet, or to an https address, nothing — the token and customers' secrets must not travel
  unencrypted. A connection cut off with no answer, or a failed TLS handshake (cURL 35) on an https address naming a
  port other than 443, carries that rule as its hint (`ConnectionException::withHint()`); a proxy's 502 page says the
  panel is down or the proxy sends no forwarded headers.

  For a panel behind an auth portal (Caddy's, TinyAuth) the form's optional **gate key** (`gate_key`, a `Secret` bound like the token, kept encrypted in
  `servers.password`, which a token-only connector has no other use for) goes as `X-Api-Key` on every call; a 401 or
  403 that is not Remnawave's — not JSON, or JSON with neither Nest's `statusCode` nor Remnawave's `errorCode`, as
  TinyAuth answers a caller that asks for JSON — is the portal's (`UnexpectedResponseException` with the gate-key
  hint).

  Its refusals are typed: 401 a token refused, every 403 `AuthenticationException::insufficientScope()` (a scope missing, a token deleted, an
  admin's sign-in token — Remnawave has one kind of admin, so a 403 is never another admin's user nor a taken name),
  404 with `A025`/`A063` the `NotFoundException`, Nest's "Cannot GET …" a route it lacks (a wrong address, a panel
  before 2.1), the rest a `RemnawaveApiException` with its `errorCode`, `mayHaveBeenDone()` for a 5xx to a write (its
  create reads the new user back, and fails so when that read does). Every action reads the user by username first
  (`/api/users/by-username/{name}`, matched as written) and then addresses it by its `uuid` on 2.x or its numeric `id`
  on 3.x — in the action paths and the `PATCH /api/users` body. The inbounds are its **internal squads**
  (`GET /api/internal-squads`, keyed by uuid, tagged with their inbounds' tags, members as clients; one without an
  inbound disabled), several per client, kept by an update.

  Remnawave keeps a deadline (`expireAt`, required) and no
  term from the first connection: such a term starts at the sale (now + its seconds) and reads back as a deadline the
  shop mirrors; "never" is `2099-12-31T00:00:00.000Z`, and any `expireAt` from 2099 on reads as never. It refuses a
  deadline not in the future. A create never has one: the shop sells terms that begin, and moves no service that ended
  ([Servers](Servers.md)). An update ending a term now cuts the user's own later deadline to now + 60 s, and sends
  none when the user's already passed or ends sooner. An update whose answer never came is recognised on the panel by
  either shape (`ProvisioningService::tookTerm()`): a term from the first connection read back as a deadline that far
  from a moment while the call was out, a deadline gone by as the soonest the panel takes, or left as it was.

  Create is one `POST /api/users`, `ACTIVE` or `DISABLED` directly, `trafficLimitStrategy: NO_RESET`; an update is one
  `PATCH` with `NO_RESET` too, the squads left alone — kept off, an `EXPIRED` or `LIMITED` user is disabled by its action
  first (a `PATCH` of `DISABLED` switches off only an `ACTIVE` one, and a higher limit would turn a `LIMITED` one on); kept on, a `DISABLED` one is sent
  `ACTIVE`, an `EXPIRED` or `LIMITED` one only when the new term runs (traffic below the limit, a deadline 60 s away or
  more). `setClientEnabled()` is the enable and disable actions, "already so" (`A029`, `A030`) counting as done. The
  comment is the `description`, the Telegram id `telegramId` — sent as `null` for a customer without one, so a service
  handed to another customer keeps no trace of the previous owner's. `ClientSpec::$ipLimit` is the user's `hwidDeviceLimit` on
  create and update (0 for none; `ipLimit` capability), read back as `ClientInfo::$ipLimit` — null, the panel's fallback,
  as unsaid; usage is `userTraffic.usedTrafficBytes` (on the user
  itself on 2.1–2.2), as download; rotation is `actions/revoke` (a new short id, uuid and passwords); a reset is the
  panel's own (a `LIMITED` user back to active); delete is for good.

  The link is `subscriptionUrl`, or the server's own
  prefix before the `shortUuid`. A link claimed asks up to four of its parts as a short id
  (`GET /api/users/by-short-uuid/{id}`, masked in the log and in whatever of an answer a failure quotes — a portal's
  redirect may repeat the path), else matches a config's credentials against the users
  listing — the VLESS uuid without its third group (which a host's route id may replace), the Trojan password, the
  Shadowsocks password and its base64 (SS2022). The listing is `GET /api/users` 1,000 a page, 50 pages at most
  (beyond, `UnsupportedOperationException`); presence is `userTraffic.onlineAt` within 30 seconds (its dashboard's
  window); status is `/api/system/stats` — memory and uptime, no CPU load (`PanelStatus::$cpuPercent` null) or disk,
  the core `Unknown`. The address refuses `/api`, `/auth` and `/dashboard`; a portal's secret sign-in path does not
  belong in it. A username is 3 to 36 `A-Za-z0-9_-`.
- **NX-Panel** (`Drivers/NxPanel`, 0.1.0+ — Nexora before it): `NxPanelClient` (its API's frozen contract under
  `/api/v1`, at the panel's address with its secret path; an API token made in the panel as the bearer, the one way in
  — its own sign-in wants a browser and a second factor, so `PanelCredentials::fields()` has no `loginHint`) and
  `NxPanelProvider`. A token acts as its admin, within its scopes: a reseller's sees its own users and gets a 404 for
  another's, never a 403, so `hidesAnothersClient()` is false (a 403 is a role or a scope it lacks).
  `testConnection()` reads `/me` and names whichever of `users:read`, `users:write` and `templates:read` its scopes
  lack (none at all is unrestricted within its role; a `:write` covers its `:read`), then holds `/panel/info`'s version
  to 0.1.0 — a token that may not read it is let through unchecked, and its `status()` is then unsupported (memory,
  disk and uptime; a load average, so no CPU load; the core `Unknown`).

  Its failures are typed: 401 a token refused, a
  403 that names a scope `insufficientScope()`, a 404 of `/users/{id}` with the panel's `error` the `NotFoundException`
  (of any other route, or a gateway's, a wrong address), a list whose `items` is null an empty one only beside a `total`
  of 0, a name taken a 409 whichever version said it (0.1's unique-constraint 400 among them), a 409 with
  `inProgress` an `Idempotency-Key` whose first request still runs (maybe done, never a name taken), 402 the licence's
  or a reseller's cap of users with its hint, 429 the token's calls a minute (120 unless made with more) — `unavailable()`,
  as is a panel before the floor —, a 5xx to a write `mayHaveBeenDone()`, as is a 2xx to a write that is no JSON (an
  answer cut short: an `UnexpectedResponseException` `afterWrite()`); the token, a lookup's `q` and a rotation's
  new credentials are masked in whatever a failure quotes.

  A client is a user by `name`, its routes taking the panel's
  integer id: found by a search (`q`, read sorted by name until the exact name or a name it begins, three pages at
  most — every page, 50 at most, when the first page's `total` shows they end within them: a short name matches most
  users' notes), kept while the client lives, read again before each write and held to the name. The inbounds are its
  **templates** (keyed by id, tagged with their inbounds' tags; one without an inbound or endpoint disabled), named on create (`allTemplates: false`,
  `templateIds`: left out, NX-Panel would put the user on all of them), several per user, kept by an update.

  Create is one `POST /users` under a fresh `Idempotency-Key`; an update reads the user and sends one `PATCH` — never a `PUT`,
  which wipes what it leaves out — of the switch, `volume`, `ipLimit` (the `ipLimit` capability: source addresses at
  once, across nodes), the term, `desc` (the comment; `remark` would go before every config's name) and
  `contact.telegram_id` beside the user's other contacts (dropped for a customer without one), and `autoReset: false`
  when the user had an automatic reset (an adopted one's: the quota is once a term). The term is a deadline
  (`expiry`, unix seconds), a length from the first connection (`duration`, while `activatedAt` is 0), or neither; a
  waiting term sent to a user that had started is re-armed with `activatedAt: 0`.

  "Enabled" is anything but a person's
  off: NX-Panel switches a user off itself (`enable` false with a `disabledReason` of its own — expiry, volume,
  resale…) and back on when a write puts it within its limits, so that off reads as on, and a user kept off that the
  panel had switched off itself is switched on first, so the off is `manual`; an update keeping a user on leaves the
  switch out for one the panel switched off itself that the new quota and term still leave outside its limits (a
  reseller's allowance run out, `resale-…`, always does), so a change that is no switch never turns it on.

  Rotation sets a new `subId` and holds the link the panel answers to it — one that does not carry it puts the old id back and throws
  `UnsupportedOperationException` —, then new credentials (a UUID, a password, Shadowsocks 2022 keys of 16 and 32
  bytes, and a WireGuard private key, from which the panel derives the peer's public key) over the rest of the user's
  `config`, its flow and method kept — refused (no `mayHaveBeenDone()`, the user still there), the old id is put back
  too, so the refusal changed nothing. Either write whose answer was lost is looked for on the user, once: there, the
  rotation goes on; not there, it is a refusal like any other; and where nobody can say, or the old id is not taken back,
  the new link may stand over the old configs, which `inPart()` tells the shop.

  A traffic reset is the bulk reset on that user alone (the current cycle; `matched` 0 is a user gone); delete is for good. The link is `subUrl` —
  one written as a path made absolute on the address's scheme, host and port, never its secret path — or the server's
  prefix before the `subId`. A link claimed searches up to four of its parts (`q`, which matches subscription ids),
  each answer held to the user's own `subId` or `subToken` (`ClientLink::hasToken()`); a config's credentials alone are
  matched against the UUID, password and Shadowsocks keys of the first three pages of users (3,000) — a web link of any
  site has parts shaped like a token, and a listing of the whole panel for each would spend the token's calls (a value
  that is the user's own name matches nothing). A 429 within `findClientByLink()` is rethrown as a plain
  `ProviderException`, `quiet()`. The listing is 1,000 a page by offset, 50 pages at most (beyond,
  `UnsupportedOperationException`); presence is `onlineAt` within 90 seconds. A name is 3 to 64 `A-Za-z0-9_.@-`, a
  shorter one padded with zeros. Its contract test holds every request and answer to
  `tests/Fixtures/nxpanel-openapi.json`.
- **Hiddify Manager** (`Drivers/Hiddify`, 10.50+): `HiddifyClient` (its Flask API v2 under the admin path — the
  server's address: the admin API at `/api/v2/admin`, the panel's version at `/api/v2/panel` —, every route ending in a
  slash; an admin's UUID as `Hiddify-API-Key`, sent in lower case, the one way in, so `PanelCredentials::fields()` has
  no `loginHint`; every call says `User-Agent: Amo-Connector/<version>`, since Hiddify refuses with a 400 «invalid» an
  agent its bot list knows, the shop's own «AmoBot/…» among them) and `HiddifyProvider`, with `HiddifyTerm` and
  `HiddifyKeys`. The address keeps the admin path (any other reaches Hiddify's decoy site behind its HAProxy: a page,
  not JSON) and stops before the admin's UUID.

  Its failures: a 401 (14.x) or a 403 «Unathorized» (sic, before 14) a key
  refused; any other 403 another admin's user (`hidesAnothersClient()`); only Hiddify's «User not found» a
  `NotFoundException`; a route it lacks (11.x answers one with a 500 quoting Werkzeug's 404) a wrong address; a 400
  «invalid request» (a path not the admin's) or «invalid» (the User-Agent) `unavailable()`, as are a 14.x child node's
  403s (users are managed on the parent panel, with a hint to give it) and a panel before 10.50;
  «The user exists», or the database's duplicate key, a clash that made nothing; an admin's limit reached with its
  hint; a 5xx to any other write `mayHaveBeenDone()`, its words kept only when they are a short sentence of Hiddify's
  own (no statement, values or trace). No answer's body enters a failure — a listing carries every user's private keys
  —, and a UUID in a path or a message is masked: it is the customer's credential.

  There are no inbounds (`listInbounds()` is empty, so a server is sold whole) and no IP limit. A client is made under a fresh random UUID
  every time, so a name freed and made again never brings back an earlier client's link (13 and
  later drop a deleted user kept aside when its UUID is sent again) and no link is worked out from a name; and only
  while no user of the key's admin has its name — Hiddify takes any number by one name —: one that has it is refused
  before anything is sent, with the 409 the shop reads as a name taken (`HiddifyApiException::nameTaken()`). The UUID
  is kept from before the POST, so a create that got no answer is found at it, and only there: a user of its name in the
  list is not it (the name was free before the POST), so neither a look nor a take-back reaches one; a read before the
  POST that fails sent nothing (`beforeWrite()`). The list keeps the UUID of every name on it, so the next names cost
  one GET each. The client by a name is the user at the
  UUID kept for it while it has that name, else the one by that name in the key's admin's list — of several, the oldest
  by id (made before any other by that name: the shop's own), never one whose UUID is not a UUID's shape (it goes into
  the path of every call by that name).

  The quota is GiB as a float, Hiddify's cap of 1,000,000 GiB standing for none, `mode: no_reset`; usage is one total, as
  download. The term is whole days on the panel's calendar (`HiddifyTerm`): `package_days` from `start_date` (null until the first
  traffic), the user active through `start_date + package_days`, "today" the date in the server's
  `meta.panel_timezone` («ساعت سرور پنل»: `Asia/Tehran` by default, `UTC`, `Europe/Moscow` or `Asia/Shanghai`); a
  deadline is rounded up to the end of its day and reads back as the midnight after it — written again, the same day,
  so a renewal on it stays exact —, a term from the first connection is whole days rounded up, counted from the end
  of the day of the first traffic (the `start_date` Hiddify sets then: a term of a day or less runs 24 to 48 hours),
  "never" 10,000 days from today, and both fields always go together (before 13, `start_date` applies only with
  `package_days`). A last traffic over a minute ahead of now is a zone set otherwise: unknown.

  Rotation is a fresh random UUID with fresh
  WireGuard keys (`wg_pk`, `wg_pub`, `wg_psk`) and SSH keys (`ed25519_private_key` in OpenSSH's container,
  `ed25519_public_key`), minted as Hiddify mints them (`HiddifyKeys`, with PHP's sodium extension): Hiddify makes those
  only as a user is first stored, so without them the old WireGuard and SSH configs would keep working; without
  sodium, `linkRotation` is off. The comment and the Telegram id go each when there is one (Hiddify keeps what is
  absent, and cannot empty it). A traffic reset is `current_usage_GB: 0`; delete is Hiddify's own (13 and later keep the
  user aside, its UUID taken).

  The link is `<domain>/<user path>/<UUID>/`: the server's prefix before the UUID, else
  the address's origin with the user path the panel tells — 14.x on its users page to any admin (its first link
  domain's path), earlier ones a super admin in all-configs (`proxy_path_client`) —, answers that carry every user, so
  the path is kept a day across requests (`HiddifyPaths`: a file under `storage/cache/panel-tokens`, named by a keyed
  hash of the server, the address and the key; `testConnection()` asks afresh), and one of those pages that did not
  come in time (a timeout, a connection cut, a 5xx) is kept five minutes, so the sales meanwhile do not each wait for
  it: the path told before is served till then if it was told within a week past its day, else the failure is thrown as
  it came and the sales find no link at once; a panel that tells neither has
  `servesSubscriptions()` false until the server's prefix is set, and a new link (rotation) is refused before anything
  changes while no link is known.

  A link claimed is the UUIDs its parts carry — a subscription path, a config's id or password, a Shadowsocks 2022 key (base64 of the 16 bytes or of the 32
  hex digits) —, four at most, each read as a user; another admin's is passed by, and one found counts only when it is
  the user its name finds (`named()`), since every later call by that name would reach that one. The listing is one GET of the
  admin's branch (Hiddify does not page); presence is `last_online` within two minutes; status is `/server_status/`
  (the CPU share multiplied back by the cores Hiddify divided it by; the core `Unknown`). A name is 1 to 64
  `A-Za-z0-9_.@-`. Its contract test holds every request to the routes and fields both 10.50's and 14's schemas
  describe.
- **S-UI** (`Drivers/Sui`, 1.6.8+, alireza0's sing-box panel): `SuiClient` (under the panel's web base path:
  `/apiv2/<action>` with an API token in the `Token` header, or the same actions at `/api/<action>` on the session an
  admin's username and password open — `POST /api/login`, cookie `s-ui`, signed in again once when it expired —; every
  request marked XHR, with no Origin or Referer, as S-UI's same-origin guard wants; reads are GETs with a query, writes
  POSTs of a `save` form) and `SuiProvider`, with `SuiConfig` and `SuiName`. What another panel built on S-UI does
  otherwise is a `SuiVariant`: F-UI's connector extends it (below).

  Every answer is the envelope `{success, msg, obj}` with HTTP 200, a refused token's too («invalid token»): a name in use is a `SuiApiException`
  with 409 (a name taken), a save's «record not found» the `NotFoundException` once the panel shows no client by that id, an empty 403 the panel's domain setting, an
  empty 404 a path outside its base path; no answer's rows reach a message or the log. `testConnection()` holds
  `status?r=sys`'s `appVersion` to 1.6.8 (before it, a client saved on several inbounds failed) and refuses a panel that
  does not say it.

  The inbounds are S-UI's by id, tagged with their tag: those it lists `users` on (an empty list too), so not a tun, direct or cloudflared one, a shadowtls before version 3 nor a managed Shadowsocks; a create asks them first, and
  one not among them is `SuiApiException::missingInbound()` before anything is sent (S-UI would save the client on it
  all the same, with an empty subscription).

  **A client's S-UI name is the shop's name with a secret tail** (`SuiName`: a `~` and 12 lower-case letters and digits,
  some 62 bits — no name of the shop's has a `~`, so the tail is never mistaken): S-UI's name is also its subscription id
  and its sing-box user, so the tail keeps links unguessable and a new tail is a new link; every answer reports the shop's name, the tail dropped.
  Calls take S-UI's numeric id, found in the client list — the tailed one, else the shop's name as it is (an older or
  claimed client), then the newest — and kept while the client lives, held to the name at every read.

  S-UI makes no credentials: a new client is sent all 15 sets (`SuiConfig`, as its own page makes them). A save writes the whole row
  — a column left out is zeroed —, so every change reads the full row and sends it back with only what it changes,
  never both counters 0 but for a reset; S-UI answers a save its database failed to commit as done, so the client is
  read back after every write and held to what was sent (`SuiApiException::notKept()`). `apiv2/resetTraffic` is never
  called — it resets and switches on every client —: a traffic reset is the row sent back with `up` and `down` 0 (S-UI
  1.6.3+). A deadline is `expiry` (unix seconds); a term from the first connection is `delayStart` with `resetDays`, whole
  days rounded up (its deadlines exact, it claims no `wholeDays`), which S-UI's minute job turns into a deadline at the
  first traffic, keeping its days (a read-back takes a term started so only with the days sent); the client list
  leaves both out, so a client without a deadline is read in full (100 rows a request). No IP limit. Rotation is a new
  tail and new secrets in every set (`SuiConfig::renewed()`: what an admin set beside them, a flow cleared say, stays)
  in one save, read back, then `closeSessions` for the old name — one that fails is only logged, since the save already
  drops the old name from the inbounds. The comment is `desc`;
  `remark` and `group` stay the admin's. The link is the server's prefix, else S-UI's `subURI`, else the scheme (https
  once the subscription server has a certificate), its subscription domain or the panel's host, its port and path,
  before the client's S-UI name; `servesSubscriptions()` is always true. A link claimed finds a client by its tailed S-UI
  name among the link's parts (when the subscription folder is 8 characters or more, the folder must be there too) — an
  untailed name, a client made by hand, is no secret, so such a client is found by a config alone —, else matches a
  config's credentials against the first 2,000 clients'; the client found counts only when it is the one its shop's name
  stands for, since every later call by that name would reach that one (else the link claims nothing).

  Presence is S-UI's `onlines`; status is CPU, memory, disk, uptime since boot and sing-box's state and version. A name is 1 to 51 `A-Za-z0-9._-` (with its tail, S-UI's
  64). Its contract test holds every request to what S-UI 1.6.9's source takes.
- **Guard** (`Drivers/Guard`, ErfJab's Go rewrite of GuardCore — the new Guard alone): its client (the Management API
  under `/api`; an admin's API key as `X-API-Key`, or the admin's username and password at `POST /api/admins/token`)
  and `GuardProvider`. A sign-in by password gives the admin's API key — or, when its answer carries none, a token sent
  as the bearer —, which `PanelSignIn` keeps for the client's life and, for a saved server, in the store Marzban's tokens
  are in (`PanelTokens`, `panel.tokens`; Guard's own panel kind among what it was issued for): a key for a day, a JWT until
  shortly before its end; one the panel refuses is dropped and the sign-in made once again.

  The older GuardCore's routes (`/api/subscriptions/{username}`, `service_ids`) are not this API, and Guard answers a path it does not have with its dashboard's page and a 200: an answer that is not JSON is no data.
  Its admins are an `owner` or a `seller`, and either works: a seller sees its own subscriptions and the services
  assigned to it.

  The inbounds are its **services** (`GET /api/services`, keyed by id), several per client (a
  subscription's `services`). A client is a subscription by `username`, read through
  `GET /api/subscriptions?usernames=…` and held to the exact name — two rows by the name, or a filter that matched
  more than a page without it, fail that call as a `GuardApiException`, which marks no server down —; the list is read
  oldest first (`sort_by=created_at`), to the total it reports, a page with no rows ending it; it is made by
  `POST /api/subscriptions` — a refusal naming the username as taken, in Guard's words or on its field, is the 409 the
  shop takes for a name taken, so it tries its next name —, changed by
  one `PUT /api/subscriptions` of its `usernames` and only the fields it changes — each held to the quota and the term it
  sent: a new one the panel made with others (a seller's cap) is deleted again and the sale fails with a hint at the
  cap —, reset and revoked by Guard's own
  bulk actions, and deleted by `DELETE /api/subscriptions`. A term from the first connection is Guard's on
  hold (a negative `limit_expire`, its seconds counted from the first use). Rotation is `revoke`: a new access key, so
  a new link. No IP limit, and no status (Guard has no route for the host's figures). Usage is `total_usage` less
  `reset_usage` (Guard splits no upload from download); presence is `last_online_at` within two minutes. A name is 3 to 30 `a-z0-9_`,
  lower case alone (`ClientNameRule::$lowercase`: the shop's names are lowered before they are fitted, a typed one by
  `ClientNaming::asTyped()` before it is judged). A link claim matches a link's access key or a config's server key
  against every subscription: an access key's match wins over a server key's, and two at the same strength claim
  nothing.

- **Zagros** (`Drivers/Zagros`, 1.1.6+, ZagrosGM's hard fork of Marzban that runs other cores beside Xray — sing-box,
  WireGuard, OpenVPN, SoftEther, SSH … — one user on any of them under one quota, one term and one link):
  `ZagrosClient` (the routes it keeps from Marzban under `/api` and its own under `/api/zagros`; an admin's username
  and password, the one way in — its API has no keys, so its form is `PanelCredentials::loginAlone()` —, traded at
  `POST /api/admin/token` for a bearer token, `Support\PanelSignIn`, kept across requests in `PanelTokens` under a kind
  of its own, so never a token Marzban's connector kept for the same server) and `ZagrosProvider`, on what
  `Support\MarzbanFamily` holds for the line.

  The inbounds are those of every core, as the panel's grant picker lists them for the admin signed in with
  (`GET /api/zagros/access-catalog`: by its «users» permission, filtered to the inbounds its permissions let it give),
  each keyed `<core>:<tag>` — a core's id has no colon, a tag may. Xray's rows are those of the running config
  (`GET /api/inbounds`, which says port, transport and security) that the catalog lists too: one the studio made and
  the config does not run yet, or of a protocol no user speaks, carries no user and is left out. Another core's is
  what the catalog says of it, named with its core.

  A user is made with a proxy of each protocol its Xray inbounds speak and their tags by protocol, as Marzban's, and
  with `core_access` — its tags on the other cores, core by core. **Each of the three maps goes as an object, an empty
  one too**: `core_access` left out makes Zagros add its own default (every inbound of every other core, its *API
  defaults*), and a list where it reads a map is refused. An inbound the catalog no longer has is a
  `ZagrosApiException` before anything is sent (`missingInbound()`, in the panel's own words for it): Zagros itself
  drops a tag its core no longer has and makes the user without it, saying nothing. A tag or a core written in digits
  alone is a number as an array's key, and is cast back.

  **No term is left on hold** (`term()`). Zagros has Marzban's `on_hold`, but a user on hold is given nothing to connect
  with: its provisioning marks every account of a user that is not `active` as switched off — the Xray one too —, and
  its subscription leaves such accounts out of what it lists to an app; the accounts on the other cores are switched off
  on their cores as well. So a term from the first connection is written as the deadline that far from now — as made, as
  updated, and as switched back on (`switchedOn()`) —, which the shop mirrors as Remnawave's
  (`ProvisioningService::tookTerm()`): the shop takes a term as its panel answers it, so the connector declares no
  capability for this. A user the panel's owner left waiting is read as waiting (`MarzbanFamily::waitingTerm()`), and
  started by the next write, the duration it had overwritten with `-1` (`noDuration()`: the API cannot clear one). A
  switch back on otherwise sends `status` alone, and the user's own `data_limit` or `expire` only where the traffic is
  used up or the deadline come, for the panel to judge at once: `crud.update_user` holds each one it is sent, an
  unchanged one too, to the admin's limits — `clamp_user_expiry` cuts the deadline, `max_user_duration_days` and the
  traffic budget refuse. The rest of a term is Marzban's: `expire` (0 for none), a user made active — the panel makes
  none switched off: one wanted off is made, then disabled, and deleted again when that is refused —, every update and
  switch reading the user first and sending its `next_plan` back, `data_limit_reset_strategy: no_reset`,
  `auto_delete_in_days: -1`.

  **The end a write sent is the end the answer must have** (`keeps()`): an admin whose own account ends may have its
  users' ends cut to that day (`clamp_user_expiry`), silently. A new user answered with another end is deleted again,
  and its failure is one before the write — nothing of it is left (`cutShort()`,
  `ZagrosApiException::notKept(deleted: true)`) —, or one after the write when the panel will not delete it; an update
  answered so is a failure after the write. Nothing else of a user is cut: its other limits on an admin are 403s.

  **A write that makes a user active again sends back its `core_access`** (`grants()`), as it was read: an update of a
  user that was not `active`, a switch back on, and — in a `PUT` of its own, right after, tried twice since nothing
  sends it later — the panel's reset of a `limited` user. Left out there, Zagros switches each account on the other
  cores back on by itself, handing its core the account without its settings: sing-box then fails to render its users —
  at the write that made the user active, and at every later change of any user, until that account is written whole
  again —, and WireGuard mints the peer keys its customer does not have. Sent, the map is the whole of what the user
  reaches on the other cores — a core left out of it loses its accounts —, which is what the panel's own dashboard sends
  as a user is saved; so it is never sent as none for a user whose grants the panel could not read
  (`core_access_error`), nor with any other write. A user's proxies and inbounds are never sent with a change: left out,
  Zagros keeps them. **A core that is off goes last, and the write goes again without the map.** `disable_core` keeps
  the accounts, so `core_access` still names the core, and sent back it is a 502 ("core 'x' is not available") — after
  `modify_user` committed the user as active and before it told Xray. Zagros's `apply_grants()` takes the cores in the
  order sent and commits each account before the next core, so `grants()` reads the catalog before such a write and puts
  the cores it does not list last; `write()` then sends the write once more without the map, which tells Xray and
  switches on only the accounts not enabled yet. So the accounts on the cores that are on are written whole, and only
  the one on the core that is off is resumed without its settings. That core is never taken out of the map, or the panel
  would delete the account there. An enabled core without inbounds is not listed either, but refuses nothing: no second
  write. Where a core is missing and the answer is lost — none came, it is unreadable, or it is a 5xx that names no core
  —, the same map goes once more first: the write may never have arrived, and without the map the accounts on the cores
  that are on would be resumed without their settings too. Whatever comes then but the change taken is followed by the
  write without the map: three writes at most. A 4xx, or no connection, wrote nothing and fails as it is. The catalog of
  an admin limited to some inbounds (`restricted`) leaves out cores that are on too, so nothing is expected from it: the
  map goes as it was read, and a lost answer is any write's. A write stopped at a core the catalog does list, or by the
  speed limiter's 503 (raised at the same point, with or without grants), goes twice as well
  (`ZagrosApiException::failedCore()`). The failure of the write without the map is one after the write, logged with
  what to do, since the shop will read the user back as changed. After a reset, which told Xray itself, there is no
  write without the map: the refusal of the missing core ends it, any other failure is tried once more.

  `ClientSpec::$ipLimit` (the `ipLimit` capability) is held by the limit the server chose — `DeviceLimit`, kept in
  `meta.limit_devices_by` («محدودیت تعداد کاربر»: `ip`, the default and what a server without the value is, `hwid` or
  `both`) —: the user's `ip_limit` (source addresses at once, across every core and node), its `device_limit` (the
  devices enrolled to read the subscription: asked at the subscription route alone, so the user's own configs are not
  bound by it), or both. Every create and update writes the two, the one not chosen 0 (`DeviceLimit::fields()`; Zagros
  keeps a limit left out, and answers 0 as null); a switch and a reset write neither. `ClientInfo::$ipLimit` is the
  chosen one read back, else the other where only that is set, the smaller of two that differ under `both`
  (`DeviceLimit::of()`): a limit that is there is never hidden, or a claim, an import or a sync after the owner changes
  the choice would lose it. Null — the panel does not say — only for an answer that names neither. The version a panel
  reports is masked (`PanelSecrets`) and cut to 40 characters before it goes into a hint. Usage is `used_traffic`, one
  total over every core, as download; presence is `online_at` within 90 seconds (its dashboard's window, touched by any
  core). Rotation is `revoke_sub`, which from 1.1.6 renews the Xray credentials too and every other core's that can
  (before it, the link alone: the floor) — a core whose renewal fails just then keeps its account, said in the panel's
  log alone —; a delete is one `DELETE` (Zagros has no ownerless-user fault to work round); a reset is the panel's own,
  the user read before it and its answer held to the user (it drops the user's `next_plan`, as the panel means).

  Its failures: only its "User not found" a `NotFoundException`; a 404 "Not Found", or "subscription not found" — its
  subscription route takes any GET of two folders or more that nothing else does, a route of a later release among
  them —, a wrong address (a Marzban panel, a Zagros too old); a 5xx in JSON to a write `mayHaveBeenDone()` — a core
  that will not take an account is a 502 after the panel wrote its own row, taken back only when it can. **Its 403
  "You're not allowed" is two things**: another admin's user, and a section the admin's permissions keep from it. Only
  to a read of a user by its name can it only be the first, so only there is `hidesAnothersClient()` true — the name
  taken; to a new user a 403 is a limit set on the admin (`refused()` hints at its user cap, traffic budget, longest
  term or templates) or a permission, never a name to pass by, and a name taken is a 409 whoever holds it.
  `testConnection()` is held to what only Zagros answers (the catalog: a Marzban panel signs the admin in and answers
  every route Zagros kept), to the floor (`/api/system`'s `version`, `tooOld()`, `unavailable()`; a version in words
  it does not read is not known to be new enough), and to an admin that can sell (`GET /api/admin`): one that may
  edit users (`permissions`) and is not held to templates (`allowed_template_ids`, which the shop never names) — else
  an `AuthenticationException::insufficientScope()` now, not at a sale.

  The link is `subscription_url`, as the panel's «Subscriptions» settings shape it, made absolute on the panel's address
  when it is a path. **A link claimed finds no client by a subscription token**: the token names a user but only the
  panel's secret tells one it signed from one written by hand, and Zagros has no `…/{token}/info` an admin can ask —
  nothing but the subscription itself, which records the read as the customer's app and enrols a device —, so nothing is
  asked of it, and a new link whose answer was lost is unsure (`ProvisioningService::foundRotated()`). A config's
  credentials are matched against the users' Xray proxies. `configsOf()` is the user's `links`, its Xray configs alone:
  what the other cores give is in the subscription only. Status from `/api/system` and `/api/core`, without disk or
  uptime, the built-in Xray as its core. A sudo admin's panel is listed 250 users a page (Zagros reads each one's grants
  on its own), 200 pages at most; another admin's never is. A username is 3 to 32 `A-Za-z0-9_`. Its contract test holds
  every request, and every answer the cases queue, to `tests/Fixtures/zagros-openapi.json`, written from 1.1.6's source.

- **F-UI** (`Drivers/Fui`, 1.6.10.5+, rahaanet2025's S-UI with patches): S-UI's connector, told what F-UI does
  otherwise. F-UI is an S-UI release (its `UPSTREAM` file pins the commit) assembled with patches that leave the API's
  routes, the token, the session, the envelope and the rules of a save as they are, so `FuiDriver` builds `SuiProvider`
  on `SuiClient` with a `FuiVariant`; a `SuiVariant` as it stands is S-UI itself. A variant says the panel's name (in
  messages, hints and the log), its floor, how it is told from its siblings, the credentials of a new client, which
  inbounds take clients, and how a link is given. The form is `SuiDriver::form()`, the capabilities S-UI's.

  `testConnection()` reads `settings` first: only F-UI's code answers it with `fuiIranDomains` (the panel leaves out
  every key its own code does not know, so a database brought back from F-UI to S-UI does not pass), then holds
  `appVersion` to 1.6.10.5 (four parts): 1.6.10.4 gives Hiddify plain links, without TrustTunnel, and an early build of
  it may lack the setting. Its hints say to install the latest release, not only a number: F-UI's releases are built
  over under the same one. The S-UI connector asks no such thing and accepts an F-UI; its card says to add one as
  «F-UI».

  A client is sent 18 sets: S-UI's 15 and, as F-UI's page makes them, `mieru` and `trusttunnel` (`username`, a password
  of 16) and `mtproto` (`name`, a `secret` of 32 hex digits); without its set a client is silently left out of such an
  inbound until the panel's next start adds it. A new link renews all of them — an mtproto secret opens the proxy
  whatever the client's name — and adds the sets a client lacks; so does every other change that sends the row, its F-UI
  sets alone and those it has left as they are (`SuiVariant::completed()`); a set that is null counts as lacking, since
  F-UI's start takes the key for a set and its inbounds skip it. S-UI's connector sends the credentials back as they
  were read. The row's one new column, `iranRule` (the client's own Iran routing), goes back with the whole row as every
  column does.

  F-UI lists `users` on sudoku, cottendns and soar too, but only so that a client's subscription carries them
  (`isAttachable()`, not `hasUser()`): their one key is everyone's, their traffic is counted for no one and nothing cuts
  a client off, so `takesClients()` leaves them out and a sale on one is `missingInbound()` before anything is sent. A
  client an admin put there by hand stays, and its links are among its configs.

  F-UI's core changes no mieru, trusttunnel or mtproto inbound's users in place (`UpdateInboundUsers()` knows S-UI's
  types but mixed, socks, http, naive and shadowtls): each save that changes who is on one restarts it, and answers once
  it is up — a trusttunnel one after a shutdown of 5 seconds at most.

  Configs are the row's links (`mierus://`, `tt://`, `masterdns://`, `soar://` beside S-UI's); a Telegram proxy's
  `https://t.me/proxy?…` is given as `tg://proxy?…`, as F-UI's page opens it, since `ConfigLinks::clean()` takes no web
  address for a config. The subscription link is S-UI's: apps get the subscription, a browser the client's page, and its
  `?iran=` and `?format=` forms are claimed as the link itself. `ClientLink` reads none of F-UI's own schemes, so such a
  config claims nothing.

  Both connectors bound a number no one set before they reckon with it: a term waiting for the first connection is read
  as 2,932,896 days at most (some 8,000 years), and a counter as half of what an integer holds, so that one corrupt row
  does not break a listing or a claim.

- **W-UI** (`Drivers/Wui`, key `w-ui`, 3.3.0+, AbolfazlTafakori's Go panel of WireGuard, AmneziaWG, OpenVPN and other
  tunnels): `WuiClient` (its API under the panel's secret path and `/api`; an API token as the bearer, the owner's
  `wui_…` or an operator's `wuo_…`, the one way in — a session wants a cookie beside its token —, so
  `PanelCredentials::fields()` has no `loginHint`) and `WuiProvider`. Written from the source of v3.4.3.

  **A name is not unique, and no route takes one.** `byName()` searches (`GET /api/clients?search=`, a part of a name or
  a note, case folded) and holds every row to the name asked; `named()` — every read and change — answers none as null
  and two as a `WuiApiException::twoByName()`, never a guess, and remembers the id for the client's life: the next call
  of a change is `GET /api/clients/{id}`, and a 404 or another name there has the name searched for again.
  `createClient()` looks first and throws the 409 itself (`taken()`) for one or several, as the panel would make
  another; after the create it looks once more (`alone()`): of two made at once the lower id keeps the name, the other
  is deleted by its id. `listClients()` leaves shared names out, so the sync asks for each and is told. The name rule is
  Latin alone: on SQLite the search folds no other script's case. A list is paged by `UserPages`, 200 a page (more is
  read as 25), its rows given a `username` of their id.

  The inbounds are the tunnels (`GET /api/interfaces`), keyed by id; for an operator's token narrowed by
  `GET /api/operator/servers`, since an admin who sees every customer is listed every tunnel. An `xray` tunnel (a 3x-ui
  or Pasarguard node's inbound) with `customers` false or `gone` is left out.

  **The term** (`term()`): a term from the first connection is `startOnFirstUse` with `durationDays` — whole days, so
  `wholeDayTerms` —: while it waits the customer is served (`status` active), and `internal/reconciler/activation.go`
  starts the clock at the first handshake; a deadline is `expiresAt`. A customer with an `activatedAt` never waits
  again: the panel drops the two fields without a word, so it is sent a deadline those days from now. A new customer's
  deadline gone by is refused, so it is put two minutes ahead.

  `deviceLimit` is `ClientSpec::$ipLimit`: the panel makes or deletes files to fit it whenever it is sent, so an update
  sends it only where it changes. `status` is a person's switch only as `disabled`; `expired` and `exhausted` count as
  on. An update sends `active` where the new limits let the customer run (the panel itself does not start an exhausted
  one given no limit), and nothing where they do not. Answers are held to the quota, term and limit sent (`keeps()`): a
  new customer otherwise is taken back, an update is a failure after the write — the one seen cause is a first
  connection between the read and the write.

  **A new link** is `POST …/rotate-keys {subToken: true}`, one transaction, renewing WireGuard keys and the passwords of
  files with a username; then, as a second step, what that leaves working (`madeAnew()`). A file with neither
  `publicKey` nor `username` (Xray, sing-box, MASQUE) keeps its secret; one on an `ikev2` tunnel keeps the device's
  certificate, which signs in without the password and is made anew for another username alone
  (`internal/service/ikev2.go`) — a file does not say what it speaks, so `GET /api/interfaces` is read before the first
  write where one is no WireGuard file. A new file goes on every tunnel of the customer's, so one it cannot go on is
  refused there too, before the panel would refuse it after the new link (`tunnelTakenBack()`, `inboundClosed()`): a
  tunnel the token is not given — for an admin listed every tunnel, by `GET /api/operator/servers` —, a node's inbound
  `gone` or without `customers`; a narrowed operator is not told those two (the list leaves `xui` out), and there the
  failure is `inPart()` still. For either, `replaceFiles()` adds a device for each user (`POST …/devices`) and deletes
  the old files, no more users than `deviceLimit` (one beyond them is what a try stopped half way left); else each
  user's own link is renewed (`…/subscription/users/{n}/rotate`), the one user's of a plan for one too. **Every failure
  that may have been done is `inPart()`, the first step's too**: the new link found on the panel says nothing of the
  second step. The link's prefix is read before the first write, so nothing is read after the last. No files:
  `…/subscription/rotate` alone, whose lost answer the link settles. The requests are not counted but timed
  (`inTime()`): none is begun once seven of the connection's timeouts have gone, as `ProvisioningService::holdSeconds()`
  holds a service for eight.

  **A file with `adopted`** is a user W-UI found on a 3x-ui or Pasarguard node (`internal/nodes/adopt.go`): it clears
  the user's limits there, switches it, and never makes it again nor sweeps it away. A new link is refused before any
  write (`broughtIn()`). A delete of one still `active` sends `status: disabled` and throws
  `notYetDeleted()->afterWrite()`: `mayHaveBeenDone()`, so `ProvisioningService::remove()` looks, finds the client there
  and off, and keeps the row (`ChangeUnsureException`); a `WuiApiException`, so neither `NotFoundException` (gone) nor
  `unavailable()`. One off is deleted once its node has had the time to hear (`nodesHeard()`): by the owner's token, the
  node is `enabled` and `reachable` in `GET /api/nodes` and its `lastSeenAt` is 50 seconds (a sync round and the most
  one takes) past the customer's `updatedAt` — both by the panel's clock; not by a tunnel's `nodeUp`, which a node
  switched off since keeps from its last probe. An operator's token may not ask: `updatedAt` is held to the shop's
  clock, up to an hour ahead of it counting as just now. The API does not say when a node was last told, so one just
  back may not have been: the hint asks for a minute.

  The link is a prefix and the customer's `subId`: the prefix is read once for the client's life off one customer's
  `GET …/subscription`, whose `enabled` an operator learns from too (`servesSubscriptions()`; the owner's token reads
  `GET /api/subscription`; a yes is kept 60 seconds, a no never). W-UI writes `http://` before the request's own host
  whatever it is served on: `reachable()` puts the panel's own origin right, no other. `findClientByLink()` matches
  `subId` over every customer, but for one that is the customer's own name (an operator may type it); the panel lists no
  file's secret. `configsOf()` reads `GET …/configs?format=links`, base64
  text and the one answer that is no JSON (`WuiClient::links()`); its 404 "Nothing on this subscription has a link…" is
  an empty list, and its 500 a `noConfigYet()`: a node's inbound has no link until the node's next round, and the panel
  fails when it is all the customer has.

  Refusals are `{error, code, field}`. A 401 is the token, or an operator paused (told by its words); a 403 a right; a
  404 is a missing customer only on the two whole sentences of `NO_CLIENT` — "No client 7", of the routes of a link, is
  said of any error of the panel's database (`EnsureToken()`), so it is a failure (`saysNoToken()`). A 5xx in JSON to a
  write is `mayHaveBeenDone()`, but for the 503 with `database.busy`, in which the panel says that nothing was changed.
  `testConnection()` reads `/api/meta` (what only W-UI answers, open to a stranger, its `version` only to a caller let
  in), then one page of the customers (which proves the token and, for an admin's, that it may open that page), then
  holds the version to the floor: 3.3.0 is the first with operators' tokens, `subToken` and `enabled` beside a link.
  Presence is `onlineNow`, or a handshake within 180 seconds: the panel's own Xray, sing-box and MASQUE drivers report
  no bytes to its connection count (`Stats()` without `RX`), so it counts none there — nor, for the same reason, holds
  one of their files to one device.

- **VPN-UI** (`Drivers/VpnUi`, 1.9.3+, Sir-MmD's descendant of 3x-ui v2 with other protocols beside Xray's and
  accounts above its inbounds): `VpnUiClient` (form fields in, 3x-ui's envelope `{success, msg, obj}` out, HTTP 200 for
  a refusal too) and `VpnUiProvider`, with `Protocol` (what its protocols differ in) and `Secrets` (the credentials the
  shop makes).

  **The way in is a session**: the panel has no API tokens. `POST /login` sets the cookie `vpn-ui`, kept through
  `Support\PanelSignIn` and `PanelTokens` (kind `vpn-ui`; the panel's bot reports sign-ins). A lost session is a 401
  under `/panel`, but **a bare 404 under `/panel/api`, as an unknown route is**: the client hands `PanelSignIn` that 404
  as a 401, so it signs in once more, and a bare 404 to the fresh session is the unknown route
  (`UnexpectedResponseException`). The panel refuses it before any handler, so no write is sent twice. A sign-in that
  sets a cookie of another name (3x-ui v2), or answers 403 (3x-ui v3's CSRF guard, or a host other than the panel's
  *Listen Domain*), is another panel or address, said so.

  **Only a super admin will do** (`superAdmin()`: `GET /panel/admins/permissions`, answered to no one else). The panel
  scopes `/panel/api/clients/list` to its caller in silence, and says "not found" on purpose for what is another's; so a
  client not found, and every listing, is held to it before it is believed. The rules the panel has for a reseller alone
  (its balance, and what it may not do once that is spent) never come up.

  A client is an **account** (`email`, compared without case), read from `/panel/api/clients/list` (500 a page; a total
  that changes between pages is an `UnsupportedOperationException`, as one row may have been passed over). It is written
  through its inbounds: `updateClient/{identity}` names one inbound and carries the account's **whole entry** there,
  which replaces the one kept, so a change starts from `GET /inbounds/get/{id}` (`entryOn()`: a WireGuard entry sent
  without its `devices` loses its customers' keys). The panel then copies what is the account's onto its other inbounds.
  `{identity}` is the protocol's (`Protocol::identityKey()`: an id, a password, `auth`, the email), a customer's secret
  the client keeps out of every message; one with a slash cannot be written in a path (`anchors()`, `unaddressed()`).
  Credentials an entry carries for other protocols (`uuid`, `password`, `auth` …) are lifted onto the account at every
  write, so a stale one would undo a rotation: `Protocol::own()` strips them.

  **What the panel leaves undone, the connector does.** The two client writes tell Xray's process of the inbound they
  name and no other, and `needRestart` stays false: on the account's other Xray inbounds a new, renewed or rotated
  client works only after Xray's next restart. So `createClient()`, an update or switch that turns an account on, and
  `rotateClientCredentials()` write each other Xray inbound on its own (`push()`, the entry as the panel keeps it). Nor
  does it give that process a VLESS inbound's flow, which it adds to the entry it stores alone: Vision's flow is read
  off the inbound and sent (`flowOf()`, the panel's own rule). With a VPN protocol among a new account's inbounds the
  panel restarts Xray by itself.

  **Switching off** (`stop()`). `updateClient` calls Xray's `RemoveUser` on the inbound it names when the entry kept
  there says on, and copies "off" onto the others: a second one would then remove nothing. `bulkUpdateClients` removes
  no one: it asks for `RestartXray(false)`, which is passed over when the config equals the one Xray started with — and
  it does equal it when the account was made after Xray last started and is now off again. So an account on one Xray
  inbound is switched off by that one write, and one on several by the bulk route (or that write, with other limits) and
  `restartXrayService`, `RestartXray(true)`: Xray is built anew from the database. One on a single Xray inbound that no
  path can name goes the same way (`stopsByRestart()`). The bulk route passes over an entry that says off already, and
  the account with it (`applyBulkClientOp()`), so where an admin switched off every inbound one by one the switch is a
  write of an entry. A first write whose answer was lost is looked for, and the restart follows when the account is off.
  VPN connections end with the write (each daemon's `KillDisabledSessions()`, or its peers built anew).

  **A restart that is refused or never reached is undone** (`putBack()`). The panel stops Xray before it starts it, so a
  refusal may have left Xray down until the panel's own watch starts it from the database, or running with the client in
  it; the undo makes a switch that might have been finished by that start into one not made, which is what the shop
  reports. The entry of an inbound that said on, read before the write, is written back by `updateClient`, which
  switches the account on and leaves off an inbound an admin had switched off for it (the bulk `enable` would not), and
  its other Xray inbounds are written as at any switch-on. A retry, a sync and the meter then see a service that is on.
  The restart's failure is thrown with its own class; one whose answer was lost undoes nothing. Where the account cannot
  be put back — the write fails, or no path can name it — the restart is tried once more: failing again, the account
  reads off and the meter does not ask again; an update that wrote limits besides is then `afterWrite()`. Asked by
  `setClientEnabled()` to switch off an account that is off already there, the connector restarts Xray again; an update
  that leaves an account off restarts nothing.

  **The shop holds a service for eight of the server's timeouts**, and an account on many inbounds takes many requests,
  so a loop over them begins none after seven (`inTime()`, by `Budget::now()`) — but only in a loop where stopping
  leaves a state the shop is told truthfully and can put right by asking again. A new link stops as `inPart()`. **What
  is left of a sale or a switch-on by then only tells Xray**: `ApplyMembershipsFrom` wrote the account's entry on every
  inbound in the first write's transaction, and `GetXrayConfig()` builds Xray from those, so one `restartXrayService`
  does for all the writes left (`afterWrite()` when it fails). A switch-on that has found no entry on yet stops as
  `afterWrite()`: its write may have been on an inbound an admin had switched off. A switch-off and a delete are not
  begun without time for the requests that leave them in order; a delete that has begun, and every undo (`takenBack()`,
  `putBack()`), is never stopped.

  **A delete** is `RemoveUser` where the entry says on. Each Xray inbound's entry is read first; where one says off the
  client may be running all the same, so Xray is restarted first, and a failure of that is one before the delete: the
  account is there to try again. Nothing is switched on for it. An account on a VPN is switched off by the bulk route on
  its VPN inbounds alone, which leaves Xray's entries saying on. `remove()` tries every inbound whichever fails: the
  first takes the account's counters and limits with it.

  **An inbound switched off for one account** (`setMembershipEnable`) is an entry that says off while the account is on.
  A write of it would switch the whole account off (`UpdateClientStat`), so `held()` picks an inbound that has it on,
  and a rotation finishes on one. An account that is off says off everywhere: when none is on after a switch-on, that
  write was on such an inbound: the next is written, and Xray restarted without the first.

  `addClient` checks one inbound, the one it is addressed to (`Protocol::precedence()` puts first the one with most to
  check: an IKEv2 shared key, a login's uniqueness, a pool); the pools of the others are asked for room first
  (`/{id}/addressing`). **A failure to make the account is a success with a line in the panel's log**:
  `ApplyMembershipsFrom` is one transaction, so the client is left in the settings of the inbound addressed and in Xray,
  with no account, and `/clients/list` does not have it. The account is read back, and such a client is taken off by
  `delClientByEmail`, which works from the settings (`unlisted()`). "Duplicate email" and "Duplicate username" (another
  account's login) are the 409 of a name taken. Refusals are read by their English reason in parentheses alone: the
  sentence before it is in the language of whichever browser asked last (a global of the panel's).

  A term from the first connection is the negative `expiryTime` of `ThreeXui\Support\ExpiryTime`: such an account is on
  for every protocol, and the traffic job makes it a deadline at its first record, wherever it came from: Xray's of zero
  bytes too, so at the first connection. `-1` on an account that is off is the panel's *frozen* mark for one without an
  end. `ClientSpec::$ipLimit` goes to `limitIp` (held in Xray, by source address, Xray's protocols alone) and
  `userLimitOverride` (RADIUS's, SSH's and MTProto's device cap, each inbound counted apart, which only lowers the
  inbound's `userLimit`; no limit is 16 on an address pool); wg-c, awg, gre and IKEv2's `psk` and `eap-tls` hold to
  neither (`userLimitOverrideApplies()`). `ClientInfo::$ipLimit` is `limitIp` alone. The counters are what the panel
  bills, an inbound's `trafficMultiplier` in them. `reset`, the panel's own renewal, is written 0.

  A traffic reset is `updateClientTraffic` (JSON, the one body that is), not `resetClientTraffic`, which switches on
  what someone switched off, on that inbound's process alone, and restarts Xray and ten daemons. After it, an account
  that is off while its entry says on was switched off by the panel for its traffic, and is switched on (`change()`);
  one past its end is not. A delete is one `delClientByEmail` for each inbound, or `delAccount` for an account on none.

  Rotation renews the account's shared credentials and `subId` in every write: the first renews them on the account,
  then each other Xray inbound (a Shadowsocks 2022 one has a key of its own), and WireGuard's and AmneziaWG's without
  their keys, which the panel makes anew. An entry that carries other protocols' credentials is written too, a VPN's of
  a new account say (`Protocol::carriesOthers()`): the panel lifts them back onto the account whenever it copies a
  change onto that inbound. A failure between is `inPart()`, and so is an account that lists its old `subId` after. The
  link is `subURI` of `POST /panel/setting/defaultSettings` with the `subId`, none with `subEnable` false (`noLinks`). A
  link claimed is looked for by `subId` with the panel's search, which looks in an inbound's name and protocol too: at
  most three parts of sixteen characters or more, a page each. A config is looked for by the identities the list gives
  (none for Shadowsocks); two accounts of one id are no one's. **No `configs`**: no admin route gives them; the panel's
  pages build them in the browser. `testConnection()` is held to `/panel/api/clients/assignable` (no 3x-ui's), a super
  admin, and the floor (`checkUpdate`'s `current`; the panel may ask GitHub first, ten seconds at most). Its contract
  test holds every request and queued answer to `tests/Fixtures/vpn-ui-openapi.json`, written from 1.9.4's reference and
  controllers (`info.x-source` says where the two disagree).

  The panel's client writes read an inbound's whole settings and save them back without a lock: two at once on one
  inbound can lose one's entry.

- **Marzneshin** (`Drivers/Marzneshin`, 0.6.0+, Marzban's fork with users in *services* on separate nodes; written from
  v0.7.4 and master, not tried on a live panel): `MarzneshinClient` (an admin's username and password, the one way in,
  so `PanelCredentials::loginAlone()`, traded as a form at `POST /api/admins/token` through `Support\PanelSignIn`, kept
  in `PanelTokens` under a kind of its own; a token refused right after its sign-in is an admin switched off, said so)
  and `MarzneshinProvider`. Marzban's routes are not here (all are plural: `/api/users/{username}`), nor its `status`,
  `on_hold_expire_duration` and `links`: of `Support\MarzbanFamily` it uses `held()`, `written()`, `switchedOff()`,
  `note()` and `detail()`, and reads a user's shape itself.

  The connection test reads `/api/users` first: Guard answers at `/api/admins/token`, `/api/admins/current` and
  `/api/services` too, but not there. The panel says "0.1.0" for a version in every release, so the floor is a field:
  `sub_revoked_at`, of a user or — on a panel without any — of `UserResponse` in its public `/openapi.json`. Before
  0.6.0 a change of term leaves the earlier one's fields behind.

  The inbounds are the services (`GET /api/services`, keyed by id, several to a user; one without an inbound disabled).
  The panel drops an unknown or forbidden `service_ids` entry and makes the user without it, so a new user's answer is
  held to the services, quota and term sent (`reaches()`, `keeps()`), and one that differs is deleted again
  (`takenBack()`). An update sends no `service_ids`, which keeps them, so none can be dropped there; its answer is held
  to the quota and term (`notKept()`, after the write).

  A term from the first connection is the panel's `start_on_first_use` with `usage_duration`: such a user counts as
  active, is on its nodes and can connect; the panel's review starts the term at the first traffic since the user's last
  edit. A deadline is `fixed_date` with `expire_date`, a moment without a zone, in UTC. Every PUT carries `username` and
  the whole term, unused parts null: 0.6.0 to 0.6.2 require the strategy, and on master `usage_duration` left out is a
  tuple. An `activation_deadline` an earlier term left is hidden while the user has a fixed end, shows again once it
  waits, and would start the new term; null does not clear it, so a second PUT moves it to 9999 (`activates()`). A
  strategy that is not understood is a failure, never "no end".

  The panel's review picks ended users in SQL (`func.now()`) and everything else goes by `utcnow()`: with its database
  off UTC, a user may be `is_active` and yet not `activated`, off its nodes, where no PUT sends it back. So an update
  that is to leave a user running reads it first and makes it so before the PUT (`running()`): one switched off is
  switched on, one off its nodes switched off and on (`served()`: the switch on asked for whatever became of the switch
  off, three tries over three seconds). What fails there is `beforeWrite()`: the terms were not sent, so an order's
  retry sends them once. A create, a reset and a switch on end in `served()` too, and so does the PUT of a user that is
  to run, for a review that came between the read and it: should every switch on fail there, an extra's update and a
  renewal's alike fail as `afterWrite()`, the terms on the panel and the user off. Each such switch is logged as a
  warning, being proof of the clock; a user left off, as an error.

  `/enable` and `/disable` answer a 409 when the user is so already: done (`alreadySo()`). A PUT leaves the switch
  alone, so `updateClient()` switches a user off after it when it is wanted off. `createClient()` refuses the name
  `expired` with a 409 of its own before anything is sent: `DELETE /api/users/expired` is another route.

  A non-sudo admin gets one 403 for a user that is gone and for another admin's (`get_user()`): always
  `hidesAnothersClient()`, never a `NotFoundException`. The one exception is a new user the client itself made and
  deleted again (`withdraw()`): known to be gone, so a sale taken back is not made anew under ten names. Its panel is
  not listed at once. A sudo admin's is, 100 users a page (the most the panel takes), 500 pages; a page the panel fails
  at with its plain 500 — one user its answer model refuses is enough — is an `UnsupportedOperationException`, logged,
  so the sync asks one by one and the server stays in use. That 500 has the same words for one user and for a database
  that is gone, so after one the client asks `/api/admins/current`, which is about no user (`answers()`): answered, the
  crash is a `MarzneshinApiException` about the one thing asked (`isCrash()`); not answered, it is an
  `UnexpectedResponseException` and the server backs off, as for a proxy's own error page. A user the answer model refuses
  also stops, once ended, the panel's review for everyone after it (`User.model_validate()` raises in
  `marznode/operations.py` before the row is saved), so the connection test refuses such a panel (`listable()`): it
  reads a full page and, on a panel with more, asks for names with `-`, `.` and `@`.

  The link is `/sub/{username}/{key}`, built by `linkOf()`: `PanelConnection::subscriptionLink()` keeps a link's last
  part alone. Rotation is `revoke_sub`, a new key, from which the panel makes the ids and passwords too: a pasted config
  is matched by `hash('xxh128', $key)` or, for `AUTH_GENERATION_ALGORITHM=plain`, the key itself; a link by the user it
  names (`ClientLink::$pairs`), only when the link's key is that user's, else by its key among all. `configsOf()` reads
  `GET /sub/{username}/{key}/v2ray` on the panel's own address, the exception to asking an admin route: no admin route
  has them, and this handler records nothing (`update_user_sub()` is called by the bare link's alone). An address that
  does not serve it is a `MarzneshinApiException` that does not put the server out of use. No device limit; `status()`
  is unsupported.

- **Eylandoo** (`Drivers/Eylandoo`; EylanPanel, OVPN Manager: a closed panel of OpenVPN, L2TP, Cisco, WireGuard and
  sing-box): `EylandooClient` (`/api/v1` at the panel's root, an API key in `X-API-KEY`, the one way in) and
  `EylandooProvider`, with `EylandooTerm` and `EylandooQuota` for how the panel keeps an end and a quota. Written from
  the API reference (eylandoo.github.io, commit `3c3cb944`, and its revisions `53f4cb40` and `bdcd0c2d`, the only ones
  that show refusals) and the maker's bot (`eylandoo/eylanpanel-bot`, `449479ab`), never tried live;
  `tests/Fixtures/eylandoo-openapi.json` says what came from where.

  Every answer is an envelope whose `success` decides. The reference names no HTTP status for a refusal, so one is
  classed by its status alone and by the few sentences the reference shows, matched whole: the key's two, the main
  admin's, and "User not found or permission denied", a `NotFoundException` — for another account's user too, which no
  answer tells apart, nor whose a key is: the card warns not to replace the key with another account's. A 404 with any
  other wording is a missing user only once the panel's list, whole, says so (`user()`, `isUnlisted()`). A create
  refused is never guessed to be a name taken: the shop looks for the name.

  A row without its `username`, `id` or name (`listed()`, `byId()`), a list with something else in it (`rows()`), an
  empty list beside `total_users` and a number out of range are an `UnexpectedResponseException`, never left out or read
  as none: left out, they would say that a user or an inbound is gone. The days of a waiting term must be told; null is
  not 0 (`EylandooTerm::isTold()`).

  The floor is `GET users/stats` answering `allowed_resources`: what the key may give (`allowed()`). An older panel
  reads "stats" as a username. The inbounds are `openvpn`, `l2tp` and `cisco`, always listed, then `wg:<id>` and
  `sb:<id>`; a create turns the ids into the names the panel takes, sends every switch (`enable_openvpn` is on when left
  out) and every node. To a reseller's key a name taken is a success under another name: `created_users` is held to the
  name sent, the other user deleted, and the failure a 409 (`taken()`), or, when that delete fails, one after the write
  whose hint names the user left (`stray()`; a sale's own `maybeLeft()` is about the name it asked for). A user named
  `stats` or `list_all` could not be read: refused as taken.

  **A write is not taken for done on the panel's yes**: the user is read after a create or an update and held to its
  quota, device limit, end and switch (`differs()`), and a new one to the protocols asked for (`withheld()`); otherwise
  it is deleted again, or the update fails after the write. After a reset its traffic must be less than before, after a
  revoke its link another; a delete alone is not looked at after. `max_clients` takes no 0 and the panel does not say its
  most: no limit is 100, and 100 or more is read as none. A device limit above 99 (`mostDevices`) is therefore no limit
  there: sent as 100 (`devicesOf()`), the panel's own "none", and read back as none, rather than refused. A fixed end is
  a date: the first midnight at or after the deadline in `meta.panel_timezone`, read back as that midnight
  (`wholeDays`). A term that waits again needs `reset_activation` once the user has connected, which empties its
  traffic: sent only where none was used, and otherwise the term is written as a deadline that many days from now
  (`EylandooTerm::startedNow()`), which `tookTerm()` takes for a waiting term on a `wholeDays` panel. An end with an
  hour of its own is read with it. A quota that is no whole number of GB is MB rounded up to a hundredth, so an odd byte
  count reads back a little larger: `Capabilities::$quotaStep` (`EylandooQuota::STEP`) says by how much at most, and the
  shop recognises a sale or an update whose answer was lost by it.

  An update sends `is_disabled` only where the spec's switch is another than the user read with, so `relabel()`, which
  sends a run-out user back as read, never turns the panel's cut into a hand's. An end written 23:59 is the next
  midnight, and the date before one is sent back to such a user (`namesDayEnds()`).

  What a write did not send is held too: protocols, instances, inbounds and nodes against the read before it
  (`reachChanged()`), and for a switch, sent alone, the limits as well. A new user's nodes are held to those sent, an
  empty list being every node, as the maker's bot shows it.

  **`is_disabled` is documented only as a field that is sent.** Without it in an answer, `ClientInfo::$enabled` is
  `is_active`: true for a user on; false for one switched off by hand; and for one used up or ended whatever `is_active`
  says, so false wherever the panel stops it. **Whether such a user was switched off by hand as well cannot be told**:
  it reads as off, never as on. The shop's own status keeps what support did (`onAfter()`); a hand's switch on the panel
  alone is lost on a renewal or an extra, which send it on. `switchOf()` keeps the difference (null) for the checks
  after a write.

  The link has a route of its own: `findClient()` is two calls; the list and an update carry none (null keeps the
  shop's). `list_all` is read in its three shapes; a row that does not say a user's limits, or a list larger than the
  host reads, makes `listClients()` unsupported. A subscription link is `/sub/<token>/<username>` (`ClientLink::$pairs`):
  a claim asks for the named user's link and compares the whole token; a link with its token in the query, or a folder
  where the token stands, claims nothing. In another panel's link the last part may be its customer's secret: a name the
  panel could not take, a UUID, or one that looks drawn beside a token that does not is not asked about (`mayBeOwn()`),
  and what is asked is masked in a failure (`CARRIES`). A config is looked for by the `singbox_uuid` and
  `singbox_password` of the list; one that says neither of anyone makes that claim unsupported, not "not found".
  `configsOf()` is the sing-box `share_link`s. Whether a revoke renews what configs carry is not documented, so a server
  delivering them renews no link (`ShapedPerServer`). `testConnection()` reads the key's first user, limits, term and
  link, so a changed API fails there.

- **WGDashboard** (`Drivers/WgDashboard`, key `wgdashboard`, 4.3.5+, the Python dashboard of one host's WireGuard
  tunnels): `WgDashboardClient` (its API under `/api`; an API key in the `wg-dashboard-apikey` header, the one way in,
  so `PanelCredentials::fields()` has no `loginHint`) and `WgDashboardProvider`, with `Peer` (a peer as listed),
  `PeerJob`, `PeerRecord`, `PanelClock` and `Unsellable`. Written from the source of v4.3.5 (7e550c9e7a), not tried on a
  live panel. Its floor is a security fix: before it, a panel that takes keys could hand a stranger an admin's session
  (`tooOld()`, `unavailable()`).

  The envelope is `{status, message, data}`, and most refusals are an HTTP 200 with `status` false. A 401 is a wrong key
  («API Key does not exist») or a panel that takes none («Unauthorized access.»), each with its own hint. Flask's own
  500 page is a fault of the panel's code, so a `WgDashboardApiException` and no wrong address. A write the panel calls
  an «Internal server error» `mayHaveBeenDone()`: it writes its row, then the tunnel, and undoes neither.

  The inbounds are the configurations, keyed by name; a client is one peer in one of them (`oneInbound`). One nothing
  can be sold on is listed off with the reason in its remark (`Unsellable`), and `testConnection()` refuses only a panel
  that has no other: an AmneziaWG one, one whose files would carry an inside address (a name is never judged), one whose
  peers the panel makes and then refuses to change (an MTU over 1460, empty *Endpoint Allowed IPs*). `createClient()`
  asks the same again before a sale. **AmneziaWG is never read for clients either**: `AmneziaConfiguration.getPeers()`
  empties the list and fills it again every ten seconds, while `PeerJobs.runJob()` counts each peer it misses against
  its job for good (`getFailingJobs()`: past ten it is dropped) and `getAvailableIP()` picks a new peer's address from
  the same list. **No route takes a name, nor tells of one peer**: every read is `getWireguardConfigurationInfo` of a
  whole configuration, and `named()` remembers where a client was found. Names are not unique: `createClient()` throws
  the 409 itself, and of several by one name the client is the one with the shop's record (`shops()`); two of those, or
  none, is `twoByName()`. One alone is taken without a record too.

  **"Gone" is read from a whole list alone** (`gone()`), and three things hide a peer that is there:

  - The panel lists a configuration only once it loaded its file. So the provider is told which tunnels the shop knows
    (`WgDashboardDriver::knownTunnels()`, from `server_inbounds`), and a name that is not found while one of them is
    missing is `notLoaded()`, naming it. A panel that lists none at all is `noneLoaded()`, `unavailable()`, to
    `listInbounds()` too. **A tunnel once known is never let go of**: no route tells one that was deleted from one that
    was not loaded — each looks the name up in the list in memory and answers the same 404 —, and how often the shop read
    the inbounds proves neither. The price is that no name counts as gone on that server while one is missing. Its owner
    ends that with an empty configuration by the old name, which says that the peers are not there.
  - The panel empties its list of restricted peers and fills it again while others read it, so a missing peer is asked for
    again, half a second later, until two reads running list the same peers — four at most, then `notWhole()`.
  - It keeps its list of the others for up to ten seconds, one an error of its database cut short too, and two reads then
    agree. So the configurations' own files (`getWireguardConfigurationRawFile`, read from the disk at each call) may name
    no peer that the list lacks. What that does not catch is a peer missing from both, as after an old file was put back
    by hand.

  **A read of this connector writes** (`mend()`, from `listClients()` and `findClient()`), as no other's does — but one
  for a customer's screen (`$presence`), which neither writes nor waits: a peer it does not see is `notSeen()`, for the
  sync to look at twice. A configuration that does not load for some 33 minutes loses every job of its peers, for each
  run that misses a peer counts against its job and past ten the job is dropped (`getFailingJobs()`); nothing then ends
  them, and only a read can notice. A peer that is in, has a finished record (`on` or `off`) and lacks a job of it is
  given it back, and the shop's jobs the record does not name are deleted once they are older than any change at work (a
  job's id begins with the time it was made). **Until its jobs are back it is no client to any reader**
  (`limitsLost()`, about that peer alone; left out of `listClients()`): told as used up or ended, its service would no
  longer be active, a server without an active service is not synced, and nothing would ever end the peer. A job put back
  names the one it stands for (`shop-<mark>-<time>-<sum>-<random>`), so the notes are not touched: the panel keeps the
  row of a job it dropped and takes no other by its id. An end put back before the panel's clock was measured is first
  written under an id of its own (`putEndBack()`), so a repair that breaks off leaves no late end in the lost one's
  place. A change lets a peer in a moment before it makes its jobs, so the peers are looked at again two seconds later,
  and only those that are still as they were are touched. That is shorter than the panel keeps a list, and one it built
  while its jobs were being read shows peers without theirs for up to ten seconds: such a peer gets a second set of the
  same jobs and a needless warning, and a later read deletes the extra ones.

  **The sync's read holds no service, so a renewal may run beside it.** The panel's word on a peer is at most a second
  old as it is mended (only the whole configuration's list says it), and every look, the last after everything, holds the
  peers mended before it to the record they were mended by (`undo()`): where that has changed, the jobs put back are
  deleted by their ids — but for one the record names now, as a renewal of the same quota keeps the job it finds —, and a
  peer they shut out already is let in first. A renewal whose record comes after that look reads its peer back later
  still, and deletes every job but its own. The repair goes on for ten seconds (`MEND_SECONDS`: less than the fifteen a
  turn of the scheduler begins with), those past their end or traffic first, the rest shuffled so that one that keeps
  failing starves nobody, and stops at a call that found no panel. A repair that fails is logged, and fails the read of
  that peer alone. A process killed between a repair and the last look is the one gap left. Peers without a record are
  listed by what holds them now and never mended; a list logs how many there are.

  **Quota and end are jobs** (`PeerJob`: `total_data` in GiB, `date` by the host's clock, both `lgt` … `restrict`), run
  by the panel's thread every 180 seconds and gone once they ran; a restricted peer's are dropped after half an hour. So
  the same is kept in the peer's notes (`PeerRecord`): `[shop:1 quota=… end=… until=… jobs=…,… state=on|off|new]`, on
  one line, since the panel's field for notes joins several. `sold()` reads both: a job the record names wins where it
  says otherwise — only the panel's owner can have changed it —, and where that job is gone the record stands, so a
  used-up service never reads as unlimited. A record that is broken, and a peer without one that is restricted or has a
  date job, are failures about that peer alone, left out of `listClients()`; the next `updateClient()` writes it anew.

  **A job's value is checked before it is sent** (`PeerJob::checked()`): the panel checks none, and one its `float()` or
  `strptime()` cannot read stops every job on the panel.

  **The clock** (`PanelClock`): a new job's answer has its `CreationDate` in the host's local time, which against the
  answer's `Date` header gives the offset. A date job is written by the clock last measured, and put right with a `PUT`
  when its own answer measures another. For an end past today the largest offset is taken that any zone with today's
  offset has by then, an hour more at most: never early, up to an hour late. A host whose `Date` is over three minutes
  ahead of the shop's clock has its ends written that much later; one behind is left, and ends late, either said in the
  log: a correction the other way would cut services short once somebody sets the clock right. The record keeps the end
  as sold beside the local time written, so an end reads back exactly and a renewal does not drift; the lateness is not
  in it.

  **A change is several writes** (`settle()`): the peer let in if it is restricted, its new jobs, the notes, the old
  jobs deleted, then the peer read back and held to what was sent (`keeps()`). One that is not to run — switched off, or
  over by its numbers — gets no new jobs: its notes are written and it is restricted, and its old jobs are left alone,
  for the panel to drop as it does a restricted peer's. A change that broke off before the notes reads as not made, the
  old jobs still holding it, and is made again whole. An old job still listed is deleted once more, then a failure after
  the write: the panel says «Job does not exist» of a live one while another thread fills its list. The old jobs are in
  force until then, and one that is due may shut the peer out in the middle of its renewal: such a peer is let in and
  settled once more (`shutOutMeanwhile()`). A peer let in for a change that fails is shut out again. No write begins
  past seven of the server's timeouts (`tooSlow()`). A new peer's notes say `state=new`, which reads as
  switched off, so one whose making was cut off is never taken for a sale; any failure after `addPeers` takes the peer
  back. One the panel broke off itself is in its database but in no list for up to ten seconds, so it is looked for over
  twelve, by its name and its notes (`swept()`). After it, `alone()` looks for a peer of the same name or address: the
  panel picks the address before it writes the row, two requests at a time, and the later peer takes it from the
  earlier. The panel gives no order of the two, so each that sees it gives way: `addressClash()`, `beforeWrite()`, no
  409.

  **A restricted peer is known to no route but `allowAccessPeers`** (`deletePeers` answers a 500 and deletes nothing),
  so it is let in first for a change, a reset and a delete. One ended by its numbers stays `enabled`; one the shop
  switched off says so in its record. Switching off works whatever the record says, and though the panel refuses the
  notes (`switchOff()`). A reset lets a peer that had only used up its traffic run again.

  `configsOf()` is `downloadPeer`'s text as a `Support\ConfigFile`; none for a restricted peer or one without its
  private key, `fileNotCarried()` for one too long. `servesSubscriptions()` is false (`noLinks`, `delivery: Configs`),
  and no share link is made: on a MySQL dashboard one that is active looks to keep its peer from being deleted. No
  rotation, no device limit; `findClientByLink()` asks nothing. Its tests run against a panel played from its source
  (`FakeDashboard`), and its contract test holds every request, and each of that panel's answers, to
  `tests/Fixtures/wgdashboard-openapi.json`.

- **wg-easy** (`Drivers/WgEasy`, key `wg-easy`, 15.2.0+, a Nuxt panel of one WireGuard interface): `WgEasyClient` (its
  server routes under `/api`; HTTP Basic with an admin's username and password on every call, so its form is
  `PanelCredentials::loginAlone()` and it signs in to nothing) and `WgEasyProvider`. Written from the source of v15.5.0,
  held against v15.2.0–v15.4.0 and the unreleased master, not tried on a live panel. The panel publishes no description
  of its API: `tests/Fixtures/wg-easy-openapi.json` was written from its code.

  **A server is sold whole**, and a client is a key pair with an end date. No traffic limit: `quota: false`, by which
  the shop refuses one before anyone pays, and as the last line a `ClientSpec` with one is
  `WgEasyApiException::noQuota()` before anything is sent, a new client's and an update's. No subscription link
  (`noLinks`; a new server hands over configs, `delivery`; the form leaves out `subscription_url`), and no device limit
  (`ipLimit` reads null).

  **The panel's row is not WireGuard's word.** Every write is saved in SQLite and then handed over by `saveConfig()`;
  when that fails (one client's bad `serverAllowedIps` fails `wg syncconf` for all) the answer is a 500 and the row
  stays. The list fills `transferRx` from `wg show dump` alone, so null is a client WireGuard has not and a number one
  it has: that is `ClientInfo::$enabled` (`connected()`), and `keeps()` wants the row and WireGuard both as sent
  (`notApplied()` otherwise). `setClientEnabled()` skips a switch only when both agree. An update of a client that is on
  in the row and not in WireGuard keeps it on, though the shop, which read it as off, asks for off. A client ended while
  `cronJob()` failed to sync reads as on. A deleted row could show nothing, so `deleteClient()` switches a client
  WireGuard has off first, reads it back, and deletes it only once it is gone from there; one without a peer is deleted
  at once. A switch that fails, a delete's too, stays in the row and would take effect with the next change that gets
  through, after the shop said that nothing changed: `switchTo()` reads the list whatever the panel answered, and puts
  the row back as it was, once, where the switch was not made (never on a client that ended); a client that is not back
  then, in its row and in WireGuard both, is logged as an error. `findClient()` and `listClients()` log a warning naming
  the clients whose row and peer disagree.

  **A name is not unique, and no route takes one**, as W-UI's: `byName()` asks the list with `?filter=` (a SQL LIKE over
  names and addresses, Latin case folded — a name in another script is looked for among them all) and holds every row to
  the name asked. `createClient()` looks first and throws the 409 itself (`taken()`), refuses the three names the panel
  takes for none (`RESERVED`), counts the clients against the interface's networks (`withRoom()`: v15 answers a full one
  with a bare 500; a list too large for this host's memory is not counted, and stops no sale) and `alone()` looks again
  after: of two made at once the lower id keeps the name. Two by one name are `twoByName()`, and `listClients()` leaves
  them out.

  **A write's answer proves nothing.** It is `{"success": true}` alone, and on v15 an admin gets it for an id that does
  not exist too (the permission is a plain `true`, and nothing looks for the row). So every write is made on a client
  just read; a create, an update and a switch are then read back from the list (`readBack()`) and held to the end and
  switch sent (`keeps()`). Gone by then is a `NotFoundException`. A delete is read after only when it failed and may have
  been done (`drop()`): v15 deletes the row and then answers a 500 while WireGuard takes no change, so a client gone from
  the list was deleted.

  **An update is the whole client** (`POST /api/client/{id}`, 31 required fields on v15.5.0, a set that grew in 15.2,
  15.3 and 15.5): `GET /api/client/{id}`, `expiresAt` and `enabled` changed, and all of it back, unknown fields included
  — the panel drops what it does not name. `privateKey` and `preSharedKey`, which that route still shows on 15.2 and
  15.3, are taken out.

  **The term** is `expiresAt`, a text; a term from the first connection is written as the deadline that far from now.
  The panel's own job switches a client that ended off within a minute (`enabled: false`, never deleted), so a client
  read off past its end is as usual, and an update sends `enabled` itself. From 15.3 the panel refuses to switch on one
  that ended: `setClientEnabled(true)` sends nothing there. Master refuses an update that has one on past its end, so it
  is sent off, and a new client's deadline gone by is put two minutes ahead.

  **Its count is the kernel's** (`wg show … dump`), in the list alone, kept nowhere: back to zero with the container,
  the interface or a switch-off, null for a client that is off. Hence no `switches`: pay as you go could not be billed.
  `resetClientTraffic()` reads the client and does nothing else: the panel has no route for it, the count holds nobody
  to anything, and off-and-on would cut the customer off. It must not refuse, since a renewal of an ended service
  resets.

  `configsOf()` is `GET …/configuration`, a file, as `ConfigFile::line()`. A file without a private key (master's
  template for a key made on the device) and one too long to carry (AmneziaWG's I1–I5) are failures, each with its hint.

  `testConnection()` reads `GET /api/admin/interface`: only wg-easy answers so, and only its admin may ask. `jC` in it
  came with 15.2.0, which is how the floor is held: the version is told by `/api/information` alone, a 500 on v15 while
  the panel cannot reach GitHub, so the test does not depend on it. It asks for the list with a filter no client matches:
  v15 gives every match, whatever page is asked. It ends with `GET /api/admin/userconfig`: defaults that make each file
  longer than `ConfigFile::TEXT_MOST` are refused there (`fileLength()`), not at every sale; only when they are too long
  is `/api/information` asked whether the panel runs plain WireGuard (`isAwg`): there AmneziaWG's values (I1–I5 among
  them) go into no file and are not counted; on an AmneziaWG panel, or when that route gives no answer, they are.
  wg-easy 14 is known by its 401 with `error` alone (`tooOld()`). A 401 is a wrong password or a two-factor sign-in,
  which the panel does not tell apart. A 5xx to a write is `mayHaveBeenDone()`: the database has the client before
  WireGuard does. So is a 422 to a write but «Client is expired…»: master says 422 of an interface that is down, once it
  has saved the client.

  **Master's changes are taken already**: the list in pages (`{clients, total, page, pageSize}`, 100 at most; `page`,
  `pageSize` and `sortBy` go always, dropped by v15), its refusals' `status`/`statusText`, and `Origin` on every write,
  which it holds to the panel's own address where `TRUSTED_PROXIES` is set and later everywhere (v15 reads no `Origin`;
  a mismatch is `wrongOrigin()`, the server out of use). Its `POST /api/client/{id}/rotateKeyPair` is the route to build
  `rotateClientCredentials()` on once it is released.

- **X-Panel** (`Drivers/XPanel`, 3.9.7+; xpanel-cp's XPanel, SSH accounts, no longer maintained — its makers' X-NET is
  another product with another API): `XPanelClient` (an API token, the one way in, so `PanelCredentials::fields()` has
  no `loginHint`: in the path of a GET, `/api/{token}/…`, and in the form of a POST; messages name the route with
  `{token}` in its place) and `XPanelProvider`. Read at `master` of 2026-12-28 (`version.json` 400), the API the same
  since tag `v3-9-7`; not tried on a live panel.

  **It says nearly everything with a 200.** A write is done on its handler's one message alone (`User Updated` …);
  `Not Exist User` is a `NotFoundException`, `User Exist` a 409, a page headed «Limit Access» a refused token or
  address; other words are `afterWrite()`. An empty 200 is its delete of a user that is not active: read again.

  **Names go into its root shell unescaped**, so `XPanelNames` holds every call that carries one before it is sent:
  `[a-z][a-z0-9_-]{0,31}`, none of the server's known accounts and groups. **Makes** only under `XPanelNames::PREFIX`
  (`xp_`, the rule's `prefix`): `add_user()` looks in its own table alone, then runs `passwd` on whatever account has
  the name, and the service's end `userdel -r`. Either refusal is a 422 with `hidesAnothersClient()`, nothing sent. A
  user already there needs no prefix.

  No inbounds, no subscription link (`noLinks`), no host statistics. `credentials` are the user's own, what a new server
  hands over (`delivery`); `configs` are the `ssh://` links of the panel's page, rebuilt from its template
  (`users/home.blade.php`, lines 427 to 439) and the API's ports, the host being `meta.customer_host` (`CustomerHost`)
  or the address's: the one place a connector writes a link, as the panel does and its API does not. A pasted one names
  its user, read by that name and proved by its password.

  An edit replaces the whole user, a missing `expdate` being no end: `put()` reads, sends all, and reads again, held to
  what was sent (`kept()`), as the answer is one sentence. What an edit cannot do goes by `/renewal`: starting the clock
  of a waiting user first (its first connection would overwrite the end), and an end gone by.

  `XPanelTerm`: `end_date` is a date the user ends at the start of, on Tehran's calendar or UTC's, unsaid; the shop
  writes and reads Tehran's midnight (`wholeDays`). A wait is sent a day longer than sold, as the day of the connection
  counts whole, and read a day shorter. A name with `root` in it is never seen connected (`grep -v root`): none is made
  so (the rule's `without`), and one there does not wait.

  The quota is MB as text, sent with its fraction, so bytes come back exact. Usage is whole MB, sampled. A reset leaves
  a user stopped for its traffic stopped: it is read after, and switched on. A rotation is a new password, then
  `/kill/user/…` (`inPart()` when that fails).

  Its commands' results are never looked at. `delete_user()` of an active user ends its sessions and runs `userdel`
  once; of any other it runs none, so a `/deactive` before it is no second try. So `deleteClient()` first edits in a
  password nobody knows (`lockOut()`; not for a user the panel stopped, whose account it saw go), and a switch-off is
  sent twice: `deactive_user()` runs `userdel` each time. `killall -u` does not reach Dropbear's processes, which are
  root's.

  An edit of a waiting user sends no end; a first connection between the read and the edit has its end emptied by it,
  and the panel writes none again: `withItsEnd()` writes it, from `start_date`. Only for a user that waited as it was
  read: the panel never clears `date_one_connect`, so one renewed without an end looks the same after.

  A user stopped by the panel (`expired`, `traffic`) whose numbers do not say why is off, and `/active` is sent for any
  status but `active`. A user whose end is no date, or with a number that is none or past counting (`XPanelNumber`), is
  refused by name and left out of `listClients()`, with a warning, as are two by one name.

- **IBSng** (`Drivers/Ibsng`, key `ibsng`, the free A1.24, ParsPooyesh's RADIUS accounting system; written from the
  public mirror github.com/AfazTech/IBSng at commit `3a3d56c`, not tried on a live panel): `IbsngClient` (XML-RPC, every
  call a POST of one struct to the address itself, an admin's username and password in each — no session, no key, so no
  `PanelSignIn`; its form is `PanelCredentials::loginAlone()` with the factory sign-in refused, and the shared options
  without `subscription_url`), `Method` (the thirteen methods it can call, an enum, since a GOD admin may do anything
  there; a test holds the list), `XmlRpc` (the protocol by hand: no extension the project requires reads XML) and
  `IbsngProvider`. `IbsngClient::call()` is all that knows the transport: a JSON-RPC dialect for the commercial versions
  would stand beside it.

  **Reading.** `XmlRpc::answer()` knows the protocol's own elements and nothing more of XML: a document type, a comment,
  an attribute or any entity but XML's five and characters by number refuses the whole answer, so nothing is expanded or
  fetched. An answer cut short is never quoted: it holds passwords. IBSng answers every refusal with HTTP 200 and fault
  code 1; the words begin with a key (`NORMAL_USERNAME_EXISTS|…`), by which `IbsngApiException::refused()` makes a 409,
  a 403 or a 422. A fault **without** a key is Python's or the database's, which may come after the change was kept
  (IBSng reloads running sessions after its transaction): a 500, `mayHaveBeenDone()` to a write. "Handler … has not
  method …" is a 404, since the method is looked up first — by which `testConnection()` tells the free IBSng: it alone
  has no `util.version`.

  **A client** is a user, asked for by `normal_username` and changed by its number. `createClient()` reads the group,
  its charge's rules and the name, then sends two writes: `addNewUsers` (nameless, 1 credit) and one `updateUserAttrs`
  with everything, `lock` included when it is wanted off. A refusal of the second deletes the user again
  (`beforeWrite()`). Every change is one `updateUserAttrs`, which is one transaction, read back and held to what was
  sent (`settled()`).

  - Quota: `traffic_periodic_accounting_daily` (days) and `…_limit` (bytes, as text: XML-RPC's integers are 32-bit).
    3650 days make it once for all; unlimited is 1 PiB, so usage is still counted. A limit of 0 or less lets nobody in
    there, so it is read as one byte, never as the contract's 0 (`quotaOf()`). A changed number of days makes IBSng
    drop the usage, that of a session under way too: `resetClientTraffic()` writes 3650 or 3651, whichever the user has
    not (writing `…_usage` *adds*). For a connected user the reset takes two writes: IBSng deletes only the rows it has
    in memory, which a session that ended beside another did not put there, so what the user has is written first,
    unchanged, to have it read from the table. Left there, the old usage would come back, and the next session could not
    end (`insert` on a key that exists). `updateClient()` sends back the number the user has.
  - Deadline: `abs_exp_date`, read in the server's own zone, which no call tells. The first is sent as `minutes` from
    now; the answer gives the end both locally and as an epoch, so the zone is learnt (`learnZone()`), and an end not
    exact is written again (`endingAt()`). Kept to the second whatever the panel's zone or clock — but in the hour
    a clock set back goes through twice: there one local time names two moments, IBSng takes the one its system picks,
    and an end meant for the other may come an hour later. Past 2^31 it is refused.
  - From the first connection: sent as a deadline from now, always. IBSng's own (`rel_exp_date`) loses its `first_login`
    when a second session begins before the first ends (`rel_exp.py`: each login clears the mark that has it written),
    and then waits for ever. One set by hand is read as waiting, and dropped at the shop's first change.
  - Devices: `multi_login`; missing it means the group's or 1 (so null when read), no limit is 255, the most the
    panel takes (`mostDevices` 254: a larger limit is sent as 255 and read back as none), and 0, which lets nobody in,
    is read as 1.
  - A number or a date no IBSng could keep is an `IbsngApiException::unreadable()` of that user alone, never a 0.
  - Cutting (`cut()`): `report.getOnlineUsers`, then `user.killUser` for each session. Best effort, logged: the lock or
    the new password holds at the next sign-in. `deleteClient()` also strikes the session off the panel's list
    (`kill: false`), since IBSng refuses to delete who is online; a failure after the lock is `afterWrite()`.

  **Inbounds** are the groups, keyed by name; `judged()` says why one is off, and gives its charge's `assumed_kps`,
  shown beside the name (under `LEAST_SPEED`, 12800, or unsaid, it is off: without one IBSng's sum fails, and a time
  left of 0 is never to look again). `listClients()` pages numbers by 3000, each page starting with the last number of
  the one before, so that a user deleted meanwhile hides no other, then reads 100 users a call, one call after another.
  A user IBSng answers HTTP 500 for (an epoch past 2^31: Python's writer refuses the number; an empty 500 is IBSng's
  own, `IbsngApiException::brokeDown()`, no `unavailable()`) fails its whole batch: the batch is halved until it stands
  alone, and it is left out and logged, as one with an unreadable number is — up to ten; past that
  `UnsupportedOperationException`, by which the shop reads one by one. The shop then asks for it by name, and takes that
  answer for no "gone". One listing's calls are bounded whatever the panel answers: a page shorter than asked that does
  not end the list fails it. It is `UnsupportedOperationException` at the 201st call beyond one a page
  (`MOST_ASKED_AGAIN`: many users deleted meanwhile, too), for an admin no longer GOD (it may be shown its own users
  alone, silently) and past 50,000. No status, links, configs or claims; a new server's delivery is
  `Delivery::Credentials`.

  There is **no contract test**: A1.24 has no description of its API. `IbsngPanel`, the tests' panel, keeps state by the
  rules of IBSng's own code instead, and `XmlRpcTest`'s answers are laid out as Python's `xmlrpclib` lays them out.

### The custom panel

«پنل سفارشی» — `Drivers/Custom`, key `custom`, registered last: no panel of its own, but the panel's HTTP API as the owner describes it in
a **recipe**. [Custom panel](Custom-Panel.md) is the owner's page — what a recipe holds, the test run, selling without
one —; the classes' docblocks say the rest. What a contributor needs to know of it:

- **The recipe** (`Recipe\Recipe`, the API's `CustomPanelRecipe`) is kept under the server's `meta.recipe`.
  `Recipe::parse()` reads it strictly into typed parts and refuses every problem at once in the owner's words
  (`RecipeRefused`). `canonical()` is the one form it is kept, compared and fingerprinted in: a part it does not use is
  left out, so **a part you add must be left out while unused**, or every kept recipe loses its pass
  (`RecipeCompatTest`). One with a `packages` part is a package panel's.
- **Its abilities are its recipe's** (`CustomDriver::capabilitiesOf()`), while `capabilities()` — the picker's card —
  claims little: ask a custom server's own. A save that would lose the switch is refused while the server has services
  paid as they are used (`SWITCH_KEPT`), and while its services are frozen or one is still to be switched on after a
  freeze (`SWITCH_FROZEN`).
- **The client** (`CustomClient`) writes a request with its values (`Templates`, `Vars`) and sends it to the server's
  address alone. A request a value would break — an id `get` read none for, a path left empty — is never sent. A write
  answered with a redirect is never sent again, whatever the sign-in, and is `afterWrite()`, as is one whose 2xx the
  `ok` test cannot be held to. A web page
  where an answer should be matches none of the recipe's `errors`: it is an unexpected answer, never "user not found".
- **The contract over it** (`CustomProvider`): every write reads the user first with `get` (`readBefore()`), and create,
  update, rotation, renewal and days added are read back (`afterWrite()`), their own answers not trusted. What the recipe
  lacks is an `UnsupportedOperationException`. A link finds no client on it.
- **It sells only once tried** (`problemOf()`): with a pass or a waiver of exactly what it holds. A full test run
  (`Trial\CustomTrial`) gives a pass, `CustomPass`: the fingerprint of the recipe, the address and the delivery, signed
  with `APP_KEY`. The save that sends it as `recipe_pass` keeps the fingerprint beside the form (`KeepsBesideItsForm`,
  `meta.recipe_pass`). The owner may choose to sell without one (`sell_untried`, `CustomWaiver`), once the read-only
  checks pass; a save of another recipe, address or delivery drops either.
- **A test run cleans up after itself**: it goes on even when its caller hangs up (`LongRunning`), so its test user is
  deleted. On a package panel it buys a package and renews it once, so it wants `confirm_cost`.
- **The connection test** asks for a name no user has, and passes on the recipe's own "not found"; what it says of
  anything else is an answer's shape, never a value. Its requests end within `ServerService::PROBE_SECONDS` (45) together.
- **The panel's credit** (`balance()`, `Services\PanelBalances`) is read after each sync and kept under
  `meta.panel_balance`; `ProviderRegistry` leaves it out of what tells a changed connection.
- **The editor** is `components/servers/custom-recipe/` over `lib/custom-panel/`, whose hints and placeholders mirror the
  server's checks (`Templates::allowed()`): change both together. The bot draws no recipe: a custom server is added in
  the web panel.
- **Its tests**: `tests/Unit/Providers/Custom/`, `tests/Feature/CustomPanelConnectorTest`, and two recipes that pass a run
  against a fake panel, `tests/Fixtures/custom-panel-marzban.json` and `custom-panel-package.json`
  ([Testing](Testing.md#fakes)).

**Building a recipe from the panel's API description** («ساخت خودکار», `Drivers/Custom/Detect/`) goes through five parts,
which `CustomDetect` puts together behind `POST /servers/custom/detect`:

1. `DescriptionFinder` looks for a description at the usual places of the panel's address, without any credential,
   following a redirect only within the same host; or the owner uploads the file.
2. `ApiDescription` reads it — OpenAPI 3.0, 3.1 or Swagger 2.0, JSON or YAML — into one OpenAPI 3.0 shape. **The text is
   untrusted**: its size, collections and nesting are capped before a parser sees them (`DescriptionText`) and its nodes,
   operations and memory while it is read (`DescriptionDocument`). YAML is read without objects, tags or merge keys, which
   the parser would copy at every use.
3. `RecipeBuilder` makes the recipe (`Roles`, `Access`, `Requests`, `Answers`, `Units`), with a `Finding` for each part:
   `found`, `guessed`, `confirm` (the owner must) or `missing`. **Its rules key on words, shapes, formats and HTTP alone,
   never on a panel's own names.** An operation is a read only when its own words say so (`Lexicon::notRead()`), and a
   sign-in only when its path or id names one (`Lexicon::signsIn()`): a credential never goes to a guess. A required value
   it has nothing for is written `{{fill_in}}`, which `Recipe::parse()` refuses until the owner replaces it.
4. `ServerAddress` suggests «آدرس پنل», always on the origin given; `KnownPanels` names a connector the shop has for that
   panel, for the owner to use instead.
5. `LiveChecks` tries the recipe on the panel, **reads alone**: a GET whose operation is named as a read and shares its
   path with no write, within 30 seconds — and nothing while the built sign-in is not sure.

Its route takes a body of 3 MiB where others take 1 (`JsonBodyMiddleware::MOST_ARGUMENT`), decoded only once the request is
signed in (`LargeJsonBodyMiddleware`). Its tests are `tests/Unit/Providers/Custom/Detect/`,
`tests/Feature/CustomPanelDetectTest` and `CustomPanelDetectAcceptanceTest`.

## A payment gateway

A way the shop takes money. A payment method of a shop («روش‌های پرداخت») is a row of `payment_methods`: one gateway
driver, the label the checkout's button shows, and the driver's settings in the row's `config`.

1. **The driver** — `app/Modules/Payments/Drivers/<Name>/<Name>Driver.php`, implementing `GatewayDriver`:
   - `key()` — what `payment_methods.driver` holds;
   - `describe()` — the label and description the «افزودن روش پرداخت» picker shows, notes, and the form of a method's
     settings (each field kept in the row's `config` under its key; a secret a `Secret`, which a blank field keeps and
     the row keeps encrypted with `APP_KEY` — `Payments\MethodSettings` —, handed to the driver readable). Its traits:
     `GatewayDriver::KIND` — a `Enums\GatewayKind`: `instant` (it settles the moment the customer confirms, as the
     wallet does), `manual` (the customer pays outside the shop and a receipt is accepted, as a card transfer is) or
     `online` (the customer pays on the gateway's page and the gateway says so, as CubePay's do — below) — and
     `GatewayDriver::BUILTIN` (`true` only for a driver that is part of every shop: never added, never deleted);
   - `summary(settings)` — the one line the methods list shows about it from its settings, or `null` (the wallet; card
     to card, whose cards are rows of their own — the list shows them, and each payment the card it was shown). A
     method set to its gateway's test service, where no money moves, says `GatewayDriver::TEST_MODE`
     («حالت آزمایشی: پولی جابه‌جا نمی‌شود») — a payment opened so is closed unasked by the shop once its method is
     live ([below](#an-online-gateway));
   - `currency(settings)` — the currency its gateway is asked in (`Rates\Enums\Currency`): Toman for nearly every one —
     `use Drivers\InToman;` says so —; a driver in another currency (the US dollars of NOWPayments, OxaPay, Crypto Pay
     and CoinPayments, Telegram's Stars, the coin of a payment [straight on a
     blockchain](#payments-straight-on-a-blockchain)) has each order asked its exact price there or its Toman converted
     (`PaymentMethods::asks()`), offered only while that currency's rate is usable — or while the method has a rate of
     its own: such a driver also implements `Contracts\OwnRate`, `ownRate(settings)` its Toman per unit or null for the
     shop's — one the owner types (NOWPayments' `usd_rate`, 0 for none), or one worked out of another currency's
     ([Stars](#telegram-stars), whose currency has no rate in the shop: null there leaves the method out). Neither reads
     a secret. Its gateway receives what to ask in `OnlineRequest`'s `currency`, `currencyAmount` and `currencyRate`,
     the payment's own columns, never worked out again ([Internals:
     commerce](Internals-Commerce.md#prices-in-another-currency));
   - `gateway(settings)` — the gateway of one method row, implementing `GatewayInterface`: `initiate($payment)` says what
     the customer does next to pay that payment (`PaymentInitiation::instant()`, or `transfer()` with the card it was
     shown), and `settle()` is its part of a payment's settlement, inside the settlement's transaction — database work
     only: that transaction is tried again when MySQL aborts it for a deadlock, so `settle()` may run more than once for
     one payment. A method's bounds (`min_amount`, `max_amount`) are the shop's, not the driver's: every method has them.
2. **Register it** in `bootstrap/container.php`: add `$c->get(<Name>Driver::class)` to `payment.drivers`. One whose
   gateway has a webhook of its own (`SignedWebhook` or `NamingWebhook`, below) also gets its key in
   `Updates\HeldRequests::WEBHOOKS`, in alphabetical order, so what the gateway sends while the shop is updating is kept;
   `Updates\HeldRequestsTest` fails until it has.
3. **Describe it** in `resources/api/openapi.yaml`: a `<Name>MethodRow` (with its `<Name>GatewayConfig`) in
   `PaymentMethodRow`'s `oneOf`, a `<Name>MethodRequest` in `PaymentMethodUpdateRequest`'s, and — unless it is built
   in — a `<Name>MethodCreateRequest` in `PaymentMethodCreateRequest`'s. A form whose fields are all optional on an
   edit (secrets kept when blank, as AtlasPay's key is) would also fit the wallet's update: its `<Name>MethodRequest`
   says `not: { $ref: '#/components/schemas/WalletMethodRequest' }`, so the `oneOf` stays one — a form with a field
   every save sends (CubePay's `fee_fixed`) needs none. Then `pnpm api:types`.
4. **The panels**: give it an entry in `GATEWAYS` (`resources/panel/src/components/payments/gateways/index.tsx`) — its
   icon and, if the list should say something beside its summary, a `Note`; the type checker asks for it once the row
   type exists. The picker and the method's form (`gateways/method-form.tsx`) are drawn from the description — a
   required secret offers no «پاک کردن مقدار ذخیره‌شده». Add the names an owner may search it by to
   `page:/payment-methods` in `resources/panel/src/lib/settings-search/keywords.ts`.
5. **Tests**: a unit test like `tests/Unit/Payments/ManualDriverTest.php` — its description and traits, its form's
   refusals at once, a kept setting the form would refuse read back as its default, its summary, and its gateway's
   `initiate()` and `settle()`; `DriverFormsTest` holds the create and update requests and the row to its form by
   itself; its key in the list of `tests/Unit/Payments/GatewayRegistryTest.php`, in the order registered; a case in
   `tests/Feature/AdminPaymentMethodsApiTest.php` for adding and editing one through the panels' API. An online one also
   has a fake, a maker in `Tests\Support\Fixtures` and its lines in `GatewayAnswersLostTest`
   ([Testing](Testing.md#a-payment-gateway)).

A driver of one of the three kinds fits the checkout as it is: the bot and the website render "settled", "pay to this
card" and "pay on this page" alike.

### An online gateway

The customer pays on the gateway's page — CubePay's (`Drivers\CubePay`), Zarinpal's (`Drivers\Zarinpal`), AtlasPay's
mini app in Telegram (`Drivers\AtlasPay`), AbanGateway's (`Drivers\Aban`), AqayePardakht's (`Drivers\AqayePardakht`),
Variza's (`Drivers\Variza`), Bluepal's (`Drivers\Bluepal`), Rialit's (`Drivers\Rialit`), Rikhtam's crypto invoice
(`Drivers\Rikhtam`), NOWPayments' (`Drivers\NowPayments`), Zibal's (`Drivers\Zibal`), NextPay's (`Drivers\NextPay`),
BitPay.ir's (`Drivers\BitPayIr`), Vandar's (`Drivers\Vandar`), PayPing's (`Drivers\PayPing`), PayStar's
(`Drivers\PayStar`), OxaPay's (`Drivers\OxaPay`), CoinPayments' (`Drivers\CoinPayments`), an invoice of Crypto Pay's in
@CryptoBot (`Drivers\CryptoPay`), Telegram's own payment sheet for [Telegram Stars](#telegram-stars) (`Drivers\Stars`),
or, for a coin sent [straight to the owner's wallet](#payments-straight-on-a-blockchain) (`Drivers\Chain`: TRON, BNB
Smart Chain, TON), the shop's own page — and the gateway, or the coin's network, says what came of it. Its gateway
implements `Contracts\OnlineGateway` (the kind `online`), and beside it what its own way calls for:

| The gateway | Its class implements too |
|---|---|
| signs its webhook (Variza, NOWPayments, Crypto Pay) | `SignedWebhook` ([below](#a-gateways-webhook)) |
| sends a webhook nothing signs, naming a payment (Rialit) | `NamingWebhook`; `RegistersWebhook` when the shop sets its address through the gateway's API |
| can be asked only with what the customer's return names (BitPay.ir), can be verified only with it (PayStar), or is helped by it (PayPing) | `NamingReturn` ([below](#what-the-customers-return-names)); `NamingByHand` when support may give that id |
| may be asked with an id its payer knows, not support alone: the hash of the transfer they made on a blockchain | `NamingByPayer`, a marker on `NamingByHand` ([below](#what-the-customers-return-names)) |
| may learn of money for a payment the shop asks about no more (a blockchain's) | `FindsLateMoney` ([below](#money-that-comes-late)) |
| may be asked only with the credential the payment was opened under (Zarinpal, Zibal, BitPay.ir, PayStar, OxaPay, Crypto Pay, CoinPayments, Telegram Stars) | `CredentialBound` ([below](#a-method-changed-since-its-payment-was-opened)) |
| has a page that opens once (Vandar, PayStar) | `SingleUsePage` ([below](#the-customers-return-and-the-page)) |
| has a page that takes a sum in parts (AbanGateway, AtlasPay, CoinPayments) | `TakesRest`, a marker ([below](#what-the-shop-does-for-every-gateway)) |
| takes only a payer with a Telegram account (Rialit) | `TelegramPayer` |

The two methods every online gateway writes, and the two it does not:

- `open($payment, $request)` opens the payment on the gateway — the payment's id there (`$request->orderId`, the same
  every time for one payment, never another installation's), the amount in whole Toman, the address it calls back, a
  line saying what it pays, the customer's Telegram id and username — and answers an `OnlineInvoice`: the page, until
  when it takes money (`OnlineInvoice::until()` reads the gateway's end, else a time of the driver's own; `null` for
  none: the shop keeps the page an hour), the gateway's id of it, and the details it will read back (kept on the
  payment as `invoice`). The shop opens a payment once (`Services\OnlineInvoices`), outside any transaction, and keeps
  **one page a payment**: what `open()` answered is kept only while the payment has none yet, so of two opened at the
  same moment both show the one kept — the other's invoice is left unused at the gateway, and `open()` never needs to
  answer the same page twice. Tapped again while its page has a few minutes left, the same page is shown, else a new
  payment is opened;
- `check($payment)` asks the gateway what came of it — `OnlineVerdict::paid()` (with its reference), `waiting()` or
  `closed()` — never believing what a callback said. `waiting(moneyIn: true)` says the gateway took money on it that it
  has not settled yet (a receipt in review, a sum paid in part): the shop marks the payment (`invoice.money_in`) and
  asks about it past the usual two hours, up to 48 after its page closed — then it holds it for support (both the
  defaults of the owner's [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule)). A payment so marked that the
  gateway then answers `closed()` is held for support at once. A gateway that says money came in and, in the same ask,
  cannot say the rest throws with `moneyIn: true` (`GatewayUnavailableException::$moneyIn`): the payment is marked the
  same, and asked again. So it is where the gateway says "paid" and its verify is then refused or unanswered — the
  trait's `confirming()` around the verify does it for AbanGateway, PayPing, PayStar, Vandar, Zarinpal and Zibal —, and
  where Telegram told of a sale in Stars and its list cannot be read. One that says it gave the money back answers with
  the trait's `wentBack()`: held as `MoneyBack` ([below](#a-payment-held-for-support)) where money was in, closed where
  none was. `waiting(unasked: true)` and `closed(unasked: true)` say the gateway was
  not asked at all — nothing to ask it with (below: a return that never came) —, never its word that nothing was paid: a
  page so closed fails with its own note (`PaymentService::NOTE_UNASKED`), and every check says `asked` false
  (`OnlinePayments::checkAsked()`) — `OnlinePayments::closedUnasked()`, that note with nothing a return named kept
  since, is what the bot and the Store API's `unasked` read; an ask that later gets an answer notes it closed as asked
  (`PaymentService::askedAfterAll()`, failed or cancelled since). A payment the shop gives up on while `check()` threw
  is closed with a note that says so (`NOTE_UNANSWERED`, `OnlinePayments::close()`) and reported
  (`ShopReports::unansweredPayment()`), so a state the driver does not know is thrown, naming it, never `waiting()`; an
  ask that fails within five minutes of the payment's end is not taken for its last, whatever the owner's late hours
  (`OnlinePaymentsTask::ONCE_MORE`). A gateway that hands back money not verified within minutes keeps `ask_until`
  (`Tasks\OnlinePaymentsTask::ASK_UNTIL`, a Unix time) among the invoice's details: the task asks the payment at the
  open page's pace until then (NextPay, PayPing and PayStar: the page's end and 12 minutes; Vandar: 42 minutes from the
  send — its page's 20, its verify's 20 and 2 to spare; a payment straight on a blockchain: the page's hour and 30
  minutes, since an exchange sends some time after it is asked to), each run taking those first and keeping `LATE_SHARE`
  of its `BATCH` for the late ones, and the late hours, the review hours and an order's keeping
  (`Payment::keepsOrder()`, `PayDeadline`) count from where that ends (`OnlinePaymentsTask::askedUntil()`). A gateway
  that gives the page itself a later end once it is open — Rikhtam, whose coin's address outlives it; AbanGateway, for
  the rest of a sum paid in part, 48 hours ahead at most (`AbanGateway::REST_MOST_HOURS`) — moves it from `check()` by
  the trait's `openUntil($payment, $end)`: `link_expires_at` written alone, `updated_at` as it was, never to an earlier
  moment, so the customer is led back to that page and everything above counts from its new end;
- `initiate($payment)` and `settle()` are the same for every online gateway, so they come from one trait,
  `Drivers\OnlinePage`: `initiate()` reads what `open()` kept and calls nothing — `PaymentInitiation::link()` with a
  `PayLink`: the page, until when, the exact sum it asks (a gateway may add a few Toman of its own, through the trait's
  `page()`) and, if the gateway gave one to show in the bot, a card; for a payment straight on a blockchain, `coin`, a
  `DTO\CoinTransfer`: the coin and its network as the customer reads them, the address, the exact amount, the comment
  the transfer must carry and a link that opens a wallet with all of it (null for none) —; `settle()` answers yes with
  the payment's reference (the gateway said paid before it runs).

#### Asking the gateway

`open()` and `check()` talk to the gateway through `Drivers\GatewayHttp::call()` — no redirect followed, JSON asked for,
an answer past 1 MiB (`ANSWER_MOST`) never read, its status and JSON object back. (Stars alone does not: it speaks to
Telegram, through `BotApi`.) What it answers is read by these rules:

- **An answer without the gateway's own fields is no verdict.** A bare 404 or `{"status": "ok"}` may be any site's, so an
  HTTP status alone never says paid, closed or waiting, and neither does a server's error (HTTP 5xx). Such an answer, a
  refusal, a gateway out of reach and an address no request can be made of are a `GatewayUnavailableException`: the shop
  asks again. One thrown for an answer past the size has `oversized` true, for a caller that can ask for less at a time —
  a list's shorter page — to do so; any other failure is asked the same way again.
- **A "paid" is held to the payment**: another order or amount than asked, or no amount where the gateway's answers name
  one, throws it with `held: true`.
- Its sums, codes, ids and page are read by `GatewayHttp::whole()`, `code()`, `id()` and `page()`, which take a number or
  its digits alike and nothing else.
- What the gateway said goes into the exception's detail, for the log, through `said()`; the customer reads the
  exception's own words: `UNAVAILABLE`, or the `words` given with a refusal to open they can do something about
  (`ChainGateway::TOO_MANY`: pay one of those opened already). The credentials the request carried are masked in it, as
  in what the HTTP client says of a failed call: the value of every header whose name holds `auth`, `key` or `token`
  (`SECRET_HEADERS`), and of the body's fields named in `SECRET_FIELDS` — a key sent in a field of a new name joins
  them. A key anywhere else, one that is part of the address, is named by the caller: `call()`'s last argument,
  `$secrets`. One that only signs the request, as PayStar's sign key and CoinPayments' client secret do, is never sent,
  so there is nothing to mask.

#### A payment held for support

A hold says whether the gateway confirmed the money, by the exception's `unverified` (`Enums\UnverifiedHold`):

- none — the gateway confirmed it (`PaymentService::NOTE_HELD`): among them OxaPay's `underpaid`, and its
  `manual_accept`, the merchant's own yes, which may follow a payment that came short; an invoice of Crypto Pay's paid
  for another order or sum; other Stars than asked;
- `MoneyBack` — the gateway hands it back (`NOTE_HELD_MONEY_BACK`: Vandar's amount before its once-only verify,
  NextPay's -24, PayPing's 137 before a verify; what Zarinpal, Zibal, PayPing or Vandar gives back — at Vandar an expired
  or failed payment too — after saying it was paid, or was being confirmed; PayStar's `UNVERIFIED`, its `REVERSED` or
  `FAILED` after money came in, and a sum or an order that is not the payment's before its verify; OxaPay's `refunding`; CoinPayments' invoice timed out, cancelled or deleted with money on it, or completed
  with every payment on it going back). The customer of an order closed meanwhile is told nothing — unless its return
  had named something —, and the report group's line says to check the gateway and cancel it;
- `Unknown` — the gateway would not say (`NOTE_HELD_UNCONFIRMED`: NextPay's -25 and -49, Zibal's amount before its
  verify, Zarinpal's -50, AqayePardakht's -10; money on a NOWPayments payment in any state but `finished` and
  `partially_paid`; an OxaPay invoice expired with money no longer being confirmed; a CoinPayments invoice completed but
  refunded, paid partly in its test coin (LTCT) or in a coin it does not name; and at OxaPay and CoinPayments, money on
  one in a state the shop does not know);
- `Unclaimed` — a transfer named on a payment made straight on a blockchain is in the shop's wallet, final, and fits no
  payment by its amount or its time (`NOTE_HELD_UNCLAIMED`): the money is real, and nothing says whose it is;
- `CameLate` — the payment's own transfer on a blockchain, sent after its time and worth less by now than its sum, or the
  shop has no rate to say what it is worth (`NOTE_HELD_CAME_LATE`; [below](#what-the-base-does-with-it)): support gives
  the customer today's worth.

NOWPayments', OxaPay's and CoinPayments' answers about another payment than asked, with money on it, are held the same
way, as their state says; PayStar's about another `ref_num` only once it says `SUCCEED`.

The shop then **holds the payment** (`OnlinePayments::isHeld()`): asked about no
more, the report group's «خطاها» told once, and — while it still waits, pending or failed with its page — its order
neither expiring nor paid another way (`Checkout::pay()` throws `PaymentHeldException`).

What its customer reads says where the money is, by `Enums\HeldMoney::of($payment)`: `WithSupport`, or, of a `MoneyBack`
hold, `ToAccount` — a payment asked in Toman, paid with a bank card: it goes back to the account by itself — or `ByEmail`
— one asked in another currency, paid in a coin: the payer may have to claim it from an email of the gateway's. The
exception's `words()` (`MESSAGE`, `MONEY_BACK`, `MONEY_BACK_BY_EMAIL`), the return page's headings, the bot's
`BotText::PayOnlineHeldMoneyBack` and `PayOnlineHeldMoneyBackEmail`, and the notice all ask it.

Its customer is told once by a notice when nobody of theirs was waiting for the answer that held it ([who is told of a
hold](Internals-Commerce.md#an-online-payment)).

**What support reads of a payment is worded by where its money is seen**, since not every gateway is a company with a
panel: `Enums\MoneyPlace` — `Panel`, `Network` (one whose payer names the transfer) or `Telegram` (Stars), as
`MoneyPlace::of($driver, $registry)` says. The note kept is the same constant for every gateway, because code tells
payments apart by it; `PaymentService::noteWords($note, $place)` words it where it is shown, and the reports and
`PaymentActions`' refusals ask the same place. A gateway whose money is seen anywhere else needs a case there. A hold
for a transfer on a blockchain carries it as the exception's `seen` (`DTO\SeenTransfer`: the coin, the amount, when, the
transaction's id, as `heldFirst` the first payment the same transfer held, as `worthNow` what it is worth today — null
without a rate to trust — and, of a `CameLate` one, as `worthThen` the payment's own sum), which the report says in
Persian: `detail` is the log's, in English, and a report cuts it at 300 characters. The transfer is kept on the payment
too (the invoice's `held_transfers`), for its dialog and the bot.

#### What the shop does for every gateway

Everything else is the shop's (`Services\OnlinePayments`, `PaymentService::settleOnline()`):

- **The asks about one payment take turns** — a lock file of 32, picked by the payment's id —, and the payment is read
  afresh at each turn, so `check()` and what the shop does with its answer are one step.
- **The callback address** `/payments/callback/{payment}/{secret}` has a secret of the payment's own. A call there only
  makes the shop ask the gateway, a few times a minute at most for one payment; one past that is answered from the payment
  as it stands.
- **The scheduler** asks about every one not paid yet (`Tasks\OnlinePaymentsTask`) until two hours after its page closed
  by default, since a gateway may take money late; the customer and support may ask at any time. Two things bring back
  one it gave up on: [a word named on it](#what-the-customers-return-names), and [money its network finds
  late](#money-that-comes-late).
- A paid one settles its order once and tells the customer once; money the gateway took after its order closed goes to the
  customer's wallet. More money than that — what `OnlineVerdict::paid()` says in `besides`, or what a later word or find
  brings — is told to the report group (`paidBesides()`, `ShopReports::paidBesides()`), the same news once however often
  it is sent again (the invoice's `told_besides`), and settled nowhere.
- **No second page beside money.** An order whose payment with the method has money in, not settled yet, gets no new
  page of it (`PaymentService::withMoneyIn()`, under the order's lock), or its customer would pay twice. The same page
  is shown again, however little time it has left, for the rest of a sum where the gateway takes one in parts
  (`Contracts\TakesRest`, a marker: AbanGateway, AtlasPay, CoinPayments — `OnlinePayments::takesRest()`); where it
  cannot be — it opens once, its method would not show it again, or it was a transfer on a blockchain — the checkout is
  refused with a `PaymentConfirmingException`, a 422 on `status`.

A test puts a fake of the gateway's API under the shop's outgoing client, as `Tests\Support\FakeCubePay` and its like do
([Testing](Testing.md#fakes)); `GatewayAnswersLostTest` fails until a new gateway has its line there, for an answer lost,
unreadable or another site's.

#### The customer's return, and the page

A gateway that sends the customer's browser back to that address (Zarinpal, AbanGateway, AqayePardakht, Variza, Bluepal,
NOWPayments, Zibal, NextPay, BitPay.ir, Vandar, PayPing, PayStar, OxaPay, CoinPayments, Crypto Pay by the button under a
paid invoice; Rikhtam's on a shop whose address is `https://`, the only one it takes; CoinPayments opens no payment at
all on another) gets the browser a page of what came of it (`Controllers\ReturnPage`, the one page PHP answers, with a
policy that runs no script) — by a link or by a form the bank's page posts: any request that asks for HTML is a browser
—; its server calls are answered JSON.

One whose page opens only for a visitor from the shop's domain (AqayePardakht: Shaparak checks the referrer; Zibal and
Vandar check it themselves), or opens once (PayStar), answers `$request->viaShop()` as its page and keeps its own in the
invoice's details as `page`: the callback address with `?go=1` shows the customer a page leading on to it
(`ReturnPage::go()`, whose button sends the shop's origin as the referrer) while it takes money, and what came of it
after. It leads on only where the shop can ask what came of a payment made there (`CallbackController::gatewayPage()`):
not to a payment held for support, nor to one whose driver is no longer installed or whose method has another credential
or mode by now ([`offersAgain()`](#a-method-changed-since-its-payment-was-opened)). `go()`'s last argument, `$return`
(`GatewayRegistry::namedByReturn()`: BitPay.ir, PayPing, PayStar), has the page ask the customer to come back from the
gateway's after paying, since what their return names is what the shop asks with.

One whose own page opens once (Vandar: its bank's address is used once; PayStar: its token is) implements
`Contracts\SingleUsePage`, a marker: serving the `?go=1` page marks the payment's invoice `led`, and the order's next
payment with the method — a tap in the bot, a keyed checkout sent again — closes that one
(`PaymentService::openOnline()`, `NOTE_REPLACED`) and opens a new page. The closed one is still asked of its gateway a
while — at the open page's pace until its `ask_until` —, which settles money paid on it; a gateway of such pages gives
back what it never confirmed, so the note, worded to hold once the asking ends, says that it is settled if the gateway
confirms it and given back if not. The old `?go=1` then answers `ReturnPage::REPLACED`, a page saying a new one was
opened, in the same words.

Once money is in on such a page (`OnlinePayments::hasMoneyIn()`) nothing of this happens: the checkout opens no new one
(`PaymentConfirmingException::atGateway()`), `?go=1` leads nobody on to it, and the address of one replaced already says
what came of it (`ReturnPage::MONEY_IN`), never `REPLACED`. Nor does `?go=1` lead anybody on to the new page once money
is found on the one it replaced, or while any payment of the order is held for support
(`OnlinePayments::awaitedBeside()`): its message may still be in the chat, and it shows what became of that other one.
The same goes for a payment straight on a blockchain, whose address is shown no more meanwhile — but for another one
whose transfer came short, which keeps nobody from sending the whole sum.

#### A method changed since its payment was opened

A gateway with a test mode does two things: its driver's `summary()` says `GatewayDriver::TEST_MODE` while the method is
in it, and its `open()` keeps the mode on the invoice as a boolean, `sandbox` (Zarinpal, AqayePardakht, Zibal,
BitPay.ir, OxaPay) or `test` (AbanGateway, Crypto Pay), which `GatewayRegistry::openedInTest()` reads — null for a
gateway that keeps none. A payment opened in test mode is closed unasked once its method is live
(`OnlinePayments::askNow()`, `PaymentService::NOTE_OPENED_IN_TEST`): no money moved on it. Where the two modes are two
services, `check()` refuses to ask one about the other's payment too (Crypto Pay, whose two networks number their
invoices alike). CoinPayments has no such mode but a free test coin, LTCT, that completes a live account's invoice: one
paid in it alone is taken as nothing paid — closed once the invoice completes, with a warning in the log
(`CoinPaymentsGateway::paidInTestCoin()`) —, and one paid in it beside a real coin is held.

A gateway that may be asked only with the credential a payment was opened under implements `Contracts\CredentialBound`
(Zarinpal, Zibal, BitPay.ir, PayStar, OxaPay, Crypto Pay, CoinPayments, Telegram Stars): its `open()` keeps a fingerprint
of the credential (`GatewayHttp::fingerprint()`, keyed from `APP_KEY`, the invoice's `credential_print`, the contract's
`PRINT`; `credentialPrint()` makes the one the method has now, which `GatewayRegistry::credentialPrint()` reads) and
`check()` leaves a payment of another credential unasked (`GatewayHttp::otherCredential()`), throwing
`GatewayUnavailableException`. The fingerprint is of what names the account, so what may change without changing the
account stays out of it where the two can be told apart: PayStar's gateway id, not its sign key; CoinPayments' instance
and client id, not its secret; Crypto Pay's network and the part of its token before the `:`; the bot's Telegram id for
Stars, whatever its token. An OxaPay key names no merchant, so any other key counts as another's. A payment opened on
Crypto Pay's test network or in OxaPay's sandbox keeps none: it is closed, never held.

An ask that finds so while the shop's asks of the payment
still run (`OnlinePayments::stillAsked()`: its late hours not past) marks its invoice `credential_moved`
(`OnlinePayments::MOVED`, read by `foundMoved()`) — never one closed knowing nothing was paid
(`OnlinePayments::closedKnownUnpaid()`: its note one of `PaymentService::CLOSED_KNOWN_UNPAID` — its gateway's own word
under the credential it was opened with, `NOTE_LINK_CLOSED`, `askedAfterAll()`'s included, or `NOTE_OPENED_IN_TEST`,
kept when it is cancelled after —, or its invoice marked `closed_unpaid`, `OnlinePayments::CLOSED_UNPAID`: failed or
cancelled already under a note of its own, its order paid another way say, when its gateway answered it closed under
that credential) —, and an answer under the credential it was opened with — one that holds it included, so the hold's
report is no old credential's — takes the mark off (`unmarkMoved()`: that one key written, its `updated_at` as it was).

`Tasks\OnlinePaymentsTask`'s late query takes such a payment past its late hours too — whatever its status, while its
method still has another credential (the invoice's `credential_print` compared with each method's now, in SQL), support
did not cancel it, and its asks ended within `OnlinePaymentsTask::MOVED_HOURS` (24) past its late hours (`moved()`: one
given up on longer ago stays so) —, and `OnlinePayments::close()` holds it for support as never confirmed
(`NOTE_HELD_UNCONFIRMED`, `holdMoved()`, which writes the mark with the hold, `hold()`'s `$marks`): a pending one with
nothing a return named on it, or a failed or cancelled one so marked (its order paid on a new page meanwhile); one given
up on before the change, one closed knowing nothing was paid, and one whose old credential is back, are left alone. The
report says it was opened under another credential and may have been paid with the old code or key, whatever its order's
state (`ShopReports::heldPayment()`, `OLD_CREDENTIAL`); the customer of a failed or cancelled one is told nothing, since
most never paid that page; of a pending one, whose order waits, that the shop could not confirm the payment by itself
(`BotText::PaymentUnconfirmed`: `holdMoved()` says no money is known, `hold()`'s `$money`). A BitPay.ir payment still
pending with ids its returns named is held as below.

Meanwhile the customer reads that the shop
does not get its result by itself: the return page's `ReturnPage::MOVED`, the bot's `BotText::PayOnlineCredentialMoved`
at «بررسی پرداخت», and the Store API's check a 503 (`CheckoutRefusedException::MOVED`). A checkout, and the website's
order, show a page again only while `GatewayRegistry::offersAgain()` holds: opened in the mode its method is in now, and
under the credential it has now (`credentialMoved()`).

#### A gateway's webhook

One that answers no question about a payment and signs its word instead (Variza) implements `Contracts\SignedWebhook`
too: `hear($body, $headers)` answers a `WebhookWord` when the signature is its method's — the gateway's reference for
the payment (`null` for an event that names none) and what it said —, `null` when it is not. Its webhook comes to one
address for its driver, `/payments/webhooks/{driver}` (`Controllers\GatewayWebhookController`; `Urls::paymentWebhook()`
for the form's note): each of that driver's methods, in every shop, is asked to hear it; the payment of the one that
signs it, found by its reference, keeps the word as its invoice's `heard` — once, while it is unpaid
(`OnlinePayments::hear()`) — and is checked at once, its gateway's `check()` reading that word as the answer. The
answers:

- **404** («هیچ روش پرداختی وب‌هوک این آدرس را نمی‌گیرد.») — the driver is not installed, or no method of it takes a
  signed webhook (no such method in any shop, or a gateway that is asked instead, as every other online one is);
- **400** («امضای این درخواست با هیچ روش پرداختی جور نیست.») — no method signs it: nothing changes, and the log says so;
- **200** — signed, whatever it came to (a payment it names not found, held for support, or paid already), so the
  gateway stops sending it;
- **503** («این وب‌هوک الان ثبت نشد؛ کمی بعد دوباره بفرستید.») — signed, but not kept now, or about a payment settled or
  decided by support while its gateway cannot be asked (`OnlinePayments::hear()` answered `null`), said in the log, for
  the gateway to send it again (NOWPayments does after an error, as many times as its dashboard's recurrent
  notifications say).

`FakeVariza::webhook()` writes and signs one for a test.

`WebhookWord` has a third field, `each`: false, the first word heard is kept and stays the only one; true, the word
names a thing of the gateway's own that it answers about by itself, so each different one is kept, in a list, and
[followed](#what-the-customers-return-names) whatever the payment's status is by then, and a payment that has one is
asked about once more before the shop gives up on it. Three use it: [Telegram Stars](#telegram-stars), whose word is
Telegram's own update, and the two that follow.

A gateway that signs its word but answers questions too (NOWPayments) implements `Contracts\SignedWebhook` the same
way, its word only what it takes to ask: its API key asks about a payment only by an id the gateway makes once the
customer picks a coin, which comes only in its notice (IPN, HMAC-SHA512 of the notice's keys sorted, in
`x-nowpayments-sig`). `open()` gives the gateway the driver's address as the notice's (`ipn_callback_url`), so nothing
is pasted; `hear()` answers a `WebhookWord` with `each` set — one invoice may have several of the gateway's payments (a
coin picked again, a deposit sent again) —, so `OnlinePayments::hear()` keeps each different word, in a list, not the
first alone — told apart by the word's first field (the payment's id), a word that says more of one heard (a notice's
mark of a deposit sent again) kept beside it, so the list only grows and a write over it is guarded by its length; one
not kept after `OnlinePayments::TRIES` (other calls keeping theirs meanwhile) is the 503 above —; and `check()` asks the
gateway about each payment heard by itself, never believing the word, one it cannot answer about keeping none of the
others from counting, waiting while the page is open when none is. Paid, it answers what else the gateway has on the
invoice (`OnlineVerdict::paid($reference, besides: …)`), which `OnlinePayments` tells the report group
(`ShopReports::paidBesides()`); the payment's reference becomes the paid payment's id, so a later word naming the
invoice finds it by `invoice.invoice_id`, and `OnlinePayments::hear()` asks the gateway about that word alone — paid or
held, told the same way, never settled nor held. `OnlinePayments::close()` asks once more about a payment with such
words heard before closing it (`check()`: settled there, the customer is told); one the gateway still cannot answer about
stays pending, asked again at each late check, and is held (`PaymentService::NOTE_UNFOLLOWED`) once its page closed
`ScheduleSettings::reviewHours()` ago and no word named since is still followed.
A payment of the invoice the gateway could not answer about is no money known: `besides` leaves it out. `FakeNowPayments::ipn()` writes
and signs one for a test, as the gateway's documentation's PHP or Node.js example signs it.

One that can be asked about its payment with no webhook at all (Crypto Pay: `getInvoices` by the invoice's id) signs a
word that only makes the shop ask sooner. `CryptoPayGateway::hear()` holds the body to its signature
(`crypto-pay-api-signature`: HMAC-SHA256 of the body as it came, keyed with the token's own SHA-256; no token believes
nothing) and answers the invoice's id for an `invoice_paid` event, a word of no payment for any other. An invoice has one
such word, yet it is given with `each`, so a payment Crypto Pay said was paid and then never answers about is held for
support, not closed as unpaid. `check()` never reads the word. The address is the owner's to set once in @CryptoBot — the
form's note shows it —; without it the scheduler and «بررسی پرداخت» find the payment a little later.
`FakeCryptoPay::webhook()` writes and signs one for a test.

One whose webhook nothing signs and only names a payment (Rialit, which takes no callback address at all) implements
`Contracts\NamingWebhook`, an `OnlineGateway` with one more method: `reference($body, $headers)` answers the gateway's
reference for the payment the webhook is about — the one `open()` gave —, `null` for an event about none (its
dashboard's test, an event of no payment), and throws `InvalidArgumentException` for a body that is not one of the
gateway's webhooks at all. Its webhook comes to the same address, `/payments/webhooks/{driver}`, and is never believed:
the controller asks the driver's first method's gateway to read it (a driver's gateways read alike), finds the payment
of that reference among the driver's methods in every shop — only one opened on its page, unpaid (pending, failed or
cancelled: money taken late still settles it) and not held for support —, and checks it at once in its shop
(`OnlinePayments::check()`), at most six times a minute for one payment (`online-webhook|<payment>` on the rate limiter),
so a burst of forged webhooks asks the gateway nothing. A gateway out of reach changes nothing — the scheduler asks on
by itself. It answers **404** as above, **400** («این درخواست وب‌هوک این درگاه نیست.») for a body that is not the
gateway's, and **200** for anything of its shape, whatever it came to. `FakeRialit::webhook()` writes one with its
headers for a test.

#### What the customer's return names

One whose own question about a payment needs what the customer's return names (BitPay.ir: its verify takes the
transaction's id, which only the address it sends the customer back to carries, and it has no lookup by the shop's id;
PayStar: its inquiry says money is in, but its verify is signed with the tracking code and the masked card the return
carries, and PayStar gives back what is not verified in 10 minutes), or is helped by it (PayPing: verify's
`paymentRefId`, which its report may name too), implements `Contracts\NamingReturn`, an `OnlineGateway` with one more
method: `named($payment, $params)` reads the return's query and posted form and answers the word to keep — its first
field the gateway's id to ask about —, `null` for a return that names nothing of the payment's (another payment's id at
the gateway). The callback keeps that word on the payment, each different one apart (`OnlinePayments::heardReturn()`,
through `keep()` with `returned`), before it asks, so the shop's later asks — its task, «بررسی پرداخت», support's — have
it too; the newest `OnlinePayments::RETURNS_MOST` (5) are kept, a newer one taking the oldest one's place — the one
dropped asked about once more beside them (`checkBeside()`), counted in the invoice's `heard_dropped` —, a return to a
payment already paid answers paid, and one that comes while the payment's asks are throttled is kept unasked
(`keepReturn()`), the one it drops not asked again. An id nothing will ask about again — dropped while throttled, not
kept (other calls keeping theirs each time), or its gateway out of reach as it was asked beside the others — is said in
the log and to the report group's «خطاها» (`OnlinePayments::unaskedReturn()`, `ShopReports::unaskedReturn()`: its id at
the gateway, the transaction id named, why and where it came from — a return, support, or kept and dropped for a newer
one), three times a payment a day at most on the rate limiter, for support to give by hand where the gateway takes it.

**A word named is followed until the gateway answers, for a day at most**, whatever the payment's status and the owner's
late hours: `OnlinePayments::NAMED_HOURS` (24) from when it was named, begun anew by each word after it, the same one
given again too. A return's word is followed so, support's, a payer's, and a signed webhook's kept with `each`. The
invoice's `named_until` is the moment those hours end, a Unix time; it is no `ask_until`, and keeps no order from
expiring. The task asks about such a payment at its late pace meanwhile, and one whose word came after its asks at the
open pace had ended is neither given up on nor held as unsettled (`stillFollowed()`).

`endNamed()` ends those asks, once the owner's late hours are over too: as soon as the gateway has answered at all since
the last word (`named_answered`), and nothing more happens then — "no such transaction" is an answer, so a gateway that
knows of none says `waiting()` or `closed()` and never throws. A payment whose payer named a transfer on a blockchain
(`NamingByPayer`) is asked about to the end of the day all the same, since a network may list it some time after. One
whose gateway never answered in that day is held for support: as `NOTE_UNFOLLOWED_RETURNS`, pending or not, or, of a
signed webhook's word, as `NOTE_UNFOLLOWED` (a pending one at the end of the review hours); one with money in is held as
unsettled instead, once the review hours have passed. Money found so goes where late money goes: to the order while it is
open, else to the wallet.

The return is the customer's browser and anyone may write its address, so the word is never believed: `check()` only
asks the gateway with each word kept and takes an answer only when it names this payment. With none kept, BitPay.ir
answers `waiting(unasked: true)` while the page is open and `closed(unasked: true)` after; PayPing asks its report
instead, and PayStar its inquiry: money in with no return kept is `waiting(moneyIn: true)`, and with one the verify's
yes only makes it ask the inquiry again, whose `SUCCEED` alone is paid. A payment whose words the gateway never answers
about is held as the day above ends — BitPay.ir's opened under another key than the method's now among them, which its
key's fingerprint (`credential_print`) keeps unasked; the review hours hold a pending one all the same
(`OnlinePayments::close()`), should they pass first with no word still followed.

One whose return's word support may give by hand implements `Contracts\NamingByHand`, a `NamingReturn` with
`typed($payment, $id)`: the word a return naming `$id` would have kept, `null` for what is no such id (BitPay.ir: the
transaction id its panel shows, «شماره تراکنش»). `GatewayRegistry::namedByHand()` tells such a driver;
`PaymentActions::transaction()` reads the id (Persian digits as Latin), keeps it as a return's word and asks with it —
`POST /payments/{id}/transaction`, offered as `actions.transaction` wherever `check` is, a 503 saying whether the id was
kept (`PaymentsController::GATEWAY_DOWN_KEPT`, or `GATEWAY_DOWN_UNKEPT` when it could not be:
`GatewayUnavailableException::$lost`; for a payment opened under a credential its method no longer has,
`GatewayRegistry::credentialMoved()`, `GATEWAY_MOVED_KEPT` or `GATEWAY_MOVED_UNKEPT`, as `POST …/check` answers
`GATEWAY_MOVED` in place of `GATEWAY_DOWN`, or `BOT_MOVED` for Stars another bot opened), a payment it settles naming
who gave it (`settleOnline()`'s reviewer, logged) —, the panels' «ثبت شماره تراکنش» and the bot's «🔢 ثبت شماره تراکنش».

One whose word the payer may give as well implements `Contracts\NamingByPayer`, a marker with no method of its own on
`NamingByHand`: the hash of the transfer they made straight on a blockchain, bare or in an explorer's link.
`GatewayRegistry::namedByPayer()` tells such a driver, and it changes three things:

- **The payer's field.** `Services\CoinTransfers::name()` is the one rule of the bot's, the Store API's and the mini
  app's: a hash is taken while the payment is opened, unpaid and not held (`takesHash()`), its page and its order closed
  or not; at most `TRIES` (5) in ten minutes a payment; kept and asked with as a return's word is, and believed no more.
- **It is asked with nothing named, too.** `GatewayRegistry::asksOnlyNamed()` is false for it, where it is true of
  BitPay.ir: with no word kept it reads its network all the same, so its payments are never "not asked".
- **Support reads the network's words**: «استعلام از شبکه», «ثبت هش تراکنش», and the 503s
  `PaymentsController::NETWORK_DOWN`, `NETWORK_DOWN_KEPT` and `NETWORK_DOWN_UNKEPT` in place of `GATEWAY_DOWN` and its
  two.

#### Money that comes late

A payment made straight on a blockchain keeps its amount its own for two days, long after the shop has stopped asking
about it. A gateway that may learn of money in that time implements `Contracts\FindsLateMoney`:

- `arrived()` answers the ids of the payments money may have come for since — of any shop's, the caller keeps to its own
  —, and may read its network to find out. It says only where to look. An id must go on being answered until its money
  was dealt with, and no longer: settled, held, or told of. So a payment whose transfer was taken for it, the process
  dying before it settled, is answered too.
- `cameFor($payment)` answers what came for one held for support, on which the shop settles nothing: the transfers that
  are its own, each once — marked told as it is answered, never taken for the payment —, ten an answer at most and the
  rest at the next, from what `arrived()` read, with no call of its own: it is the list's word, which `find()` has not
  borne out.

`Tasks\OnlinePaymentsTask::findLate()` looks before the run's usual round, or a busy round would leave it no time: it
asks the methods whose turn has come, the longest unlooked first, at the owner's pace for closed pages but due no further
apart than `FindsLateMoney::PACE_MOST_MINUTES` (15) — a network lists only so far back, and what came between two looks
too far apart is seen by nobody —, beginning no look but the first once half of the run's time is gone; a look that ran
past that half leaves the whole of the next run to the round. So a turn is due after 15 minutes at the most, and is taken
later where many methods look slowly: by reckoning, about every 24 minutes with twelve. Of the ids it keeps the shop's own online payments, ten a
method at most, the longest unasked first, and hands each to `OnlinePayments::moneyCame()`:

- an unpaid one is asked about as any is, `check()` deciding what the money is;
- a settled one is asked with nothing named on it, and what is found is told to the report group (`paidBesides()`),
  never settled twice;
- of one held, decided by support or not, support is told what came (`cameFor()`, `ShopReports::heldMoneyCame()`), and
  it is kept on the payment beside what it was held for (`held_transfers`): nothing is settled, the hold stands, the
  customer hears nothing more, and one support had cancelled waits for their word again (`held_anew`), its card saying
  why (`PaymentDirectory::HELD_AGAIN`).

Each transfer is told once. One of the whole sum always is; of those that are less, which anybody who sees a comment on
the chain may send by the thousand, four a payment (the invoice's `told_small`), the last saying there will be no more.
A method whose network fails is logged, and stops neither the others nor the round.

#### Rialit's payer and address, and Rikhtam

A gateway that takes only a payer with a Telegram account (Rialit, which knows its payers by their Telegram id)
implements `Contracts\TelegramPayer`, a marker with no methods: `GatewayRegistry::lacksPayer()` reads it, the
checkout's method list leaves such a method out for a customer with no Telegram account (one signed in to a website by
SMS), and paying with it anyway is refused before an order is made (**422** on `method_id`). The gateway refuses such a
payment itself too, should one reach it. Telegram Stars are paid inside Telegram and yet do not have it: any Telegram
account may pay a link, not only the customer's, so the shop needs to know none.

One whose webhook address the shop sets itself, through the gateway's own API (Rialit), implements
`Contracts\RegistersWebhook` too: `webhook()` says where the gateway sends its webhooks now (`null` for nowhere), and
`hook($url)` sends them to `$url` — both throwing `GatewayUnavailableException` with its `refusal`
(`Enums\GatewayRefusal`: `Key`, `Ip`, `Blocked`, `Limited`, `Invalid`, `Trouble`) when the gateway's answer says why.
`GatewayRegistry::registersWebhook()` tells such a driver (asking a gateway made of no settings), and the methods list
says it as the row's `registers_webhook`. The rest is the shop's (`Services\GatewayWebhooks`): the gateway's address
read beside the shop's own (`Urls::paymentWebhook()`) as `ours`, `none`, `elsewhere` or `unknown`; the shop's
registered where there is none — after every save of the method (`afterSave()`, never replacing another), or on
request (`register()`, replacing another only with `$replace`) —; and what the gateway would not do said in the owner's
words, never failing the save. `GET` and `POST /payment-methods/{id}/webhook` are its doors; the panels' webhook block
(`components/payments/gateways/webhook.tsx`) and the bot's method screen draw it.

Rikhtam's crypto payments (`Drivers\Rikhtam`) are asked as every online gateway is, on Rikhtam's one address
(`RikhtamApi`, each action named by its `a` field: `crypto_create`, `crypto_status`, and the deposit side's `hook`,
`bg_pending` and `bg_attach`), with the gateway's «کلید امنیتی» — the same key the shop's Rikhtam deposits are heard
with. Rikhtam's word that an invoice was paid comes to the shop's Rikhtam address (`/webhooks/rikhtam/{bot}`,
`Controllers\RikhtamWebhookController`, beside its deposits): the key in its body must be the deposits' or a crypto
method's (`RikhtamGateway::accepts()`, in constant time), and it only makes the shop check the payment whose reference
the invoice is, among the methods that key opens.

#### Telegram Stars

`Drivers\Stars` is an online gateway with no company, key or page of its own: the current shop's bot asks for the Stars,
and they are its owner's — an agent's bot earns for the agent. What the bot does with Telegram's updates is
[its own page's](Internals-Telegram-Bot.md#a-payment-made-in-telegram), and who may pay
[commerce's](Internals-Commerce.md#a-payment-in-telegram-stars). What it shows a driver's author:

- **A currency with no rate, and a rate worked out.** `currency()` is `Currency::XTR`, which the owner never switches on
  nor prices in ([Internals: exchange rates](Internals-Rates.md#the-telegram-star)). `StarsDriver::ownRate()` is the shop's
  payment rate for the dollar times `star_usd`, the method's one setting (what Telegram pays a bot's owner for a Star,
  0.013 dollars by default, 0.001 to 0.1); null while the dollar is not usable, so the method is not offered. The driver
  is given the rates as a closure (`bootstrap/container.php`): `ExchangeRates` is made of services that are made of the
  gateways.
- **`open()`** first makes sure the shop hears the bot's payment updates (`BotLifecycle::hearEverything()`; false: no
  link is made — nothing brings them, neither a webhook of this shop's at Telegram nor a poller seen within the hour:
  [Internals: the Telegram bot](Internals-Telegram-Bot.md#a-payment-made-in-telegram)), notes where the bot's list of
  transactions ends (`since`), then makes the link (`BotApi::createInvoiceLink()`), the shop's id of the payment its payload. Telegram ends no such link and lets anyone
  pay it, any number of times; the shop keeps it for `PAGE_MINUTES` (60).
- **`check()`** believes one thing, the bot's own list (`getStarTransactions`), which takes no filter: it reads what came
  after `since`, up to 100 pages, to the first **empty** page, since Telegram may leave an entry out of a page. A sale of
  the payload for the Stars asked, not given back, is paid, any other of it said in `besides`; one for other Stars is
  held; one Telegram told of that the list lacks is money in. On a payment settled already it answers about the sale
  heard alone: a second sale is told to support with who paid it, since anybody may pay a link, and one given back is
  nothing.
- **Its invoice** keeps `payload`, `stars`, `since`, `credential_print` (of the bot's Telegram id), and two keys written
  alone, with no news of the payment: `approved_at`, when a payer was last let through, for which `check()` does not close
  the page for a minute, and `given_back`, how many of the sales heard the list has shown refunded.

### Payments straight on a blockchain

The customer sends a coin to the shop owner's own address, and the shop finds the transfer by itself: no gateway, no
page but the shop's, nobody to ask but the network. `app/Modules/Payments/Drivers/Chain/` has one base for every such
method and a folder a network — `Tron` (USDT and TRX), `Bsc` (USDT) and `Ton` (USDT and GRAM):

- `ChainGateway`, the one `OnlineGateway` of them all, decides everything about payments: what each asks, which transfer
  pays it, what is held, when one is closed.
- `ChainBook` keeps what it knows in three tables of the installation's
  ([Database](Database.md#payments-straight-on-a-blockchain)), and `WalletReader` reads a wallet once for all its
  payments.
- A `Network` knows a chain and nothing of payments: how it writes an address, what came to a wallet, what one
  transaction did.

So a fourth network is two classes, and most of what can go wrong is in the first. The three were written from their
services' documents and answers read off the live services; none has been tried with real money.

#### Adding a network

1. **`Chain/<Name>/<Name>Network.php`**, implementing `Network` ([below](#what-a-network-answers));
   `Tron/TronNetwork.php` is the model.
2. **`Chain/<Name>/<Name>ChainDriver.php`**, a `GatewayDriver` with `use ChainDriver;`, which gives it `summary()`,
   `currency()`, `gateway()`, the address's field (`addressField()`), the coin's (`coinField()`, for more than one) and
   the notes every such form carries (`TRY_FIRST`, the first on each: a small payment of the owner's own, `ONE_SHOP`,
   `timesNote()`, `lateNote()`). It brings `key()`, `describe()`, the constant `COINS` (the default first), the
   properties `$book` and `$container` — the shop's rates are asked of the container as they are needed, since they are
   made of services that are made of the gateways — and `network($settings)`, which is called with no settings too, so a
   network's constructor neither throws nor calls anything.
3. **The rest is [any online gateway's](#a-payment-gateway)**: registered, described in `openapi.yaml`, drawn in
   `GATEWAYS`, with a fake, a maker and its lines in `GatewayAnswersLostTest` ([Testing](Testing.md#a-payment-gateway)).
   There is no webhook, and no line in `HeldRequests`.

A coin is a case of `Rates\Enums\Currency` that the owner switches on in «نرخ ارز». Its base unit on the network must
have more decimals than the shop asks it in (`Currency::scale()`): what tells two payments apart is written below that.

#### What a network answers

Only `account()`, `start()`, `read()` and `find()` call the network, through `GatewayHttp`. Each throws a
`GatewayUnavailableException` for anything but an answer it can read whole — never an empty list, never "nothing came"
—, and never sets `held`: holds are the gateway's.

| Method | What it says |
|---|---|
| `key()` | what `chain_wallets.network` holds, 16 characters at most; never changed |
| `title($coin)` | the network by the name wallets and exchanges have for it: «TRON (TRC20)» |
| `decimals($coin)` | the decimals of the coin's base unit there, a constant of the code; null for a coin it does not take |
| `address($typed)` | the owner's text in the one form the address is kept, compared and shown in, 128 characters at most, its checksum verified; null for none. The coin's own contract is refused: people copy it, and money sent there is lost |
| `transaction($pasted)` | the transaction's id in a pasted text, an explorer's link among them, which is never opened; null for none, or for more than one. 128 printable ASCII characters at most, no space. Given its own answer it answers the same |
| `hasMemo()` | whether a transfer may carry a comment: each payment is then given one of its own, 8 digits |
| `link($wallet, $units, $memo)` | a link that opens a wallet with the transfer filled in; null where there is none every wallet reads rightly |
| `account($coin, $address)` | where the network keeps the coin's transfers to the address: the address itself, or, for USDT on TON, the owner's jetton wallet. Asked once a wallet, then kept |
| `start($wallet)` | where the network is now: its clock (`at`) and the cursor a wallet watched from this moment begins at |
| `read($wallet, $cursor, $time)` | what came to the wallet past the cursor ([a reading](#a-reading)) |
| `find($wallet, $id)` | what one transaction moved to this wallet, by the source that decides: a `Look` |

- **`start()` is asked at every opening**, so no customer is shown an address the shop cannot read just then: it really
  asks the list the reads ask, and refuses an answer without its fields. `at` is the network's own time, never the
  server's, because a payment takes only transfers made after it. Where the only clock is the newest block's, a block
  more than two minutes old is refused, or a payment opened by it would be paid by a transfer somebody made before.
  Every transfer made after this call must be past the cursor: TRON's and BNB Smart Chain's begin ten minutes back.
- **A `Look` is `Unknown`** (the network answers that it knows no such id), **`Pending`** (in a block that may still be
  undone, given with its transfers), **`Final`** (done, with every sum of the coin it moved to the wallet; none is an
  answer too) or **`Failed`** (it moved nothing). `find()` runs for every transfer just before it pays, and for each id
  a payer gives, which may be another than the transfer's own: on TON any transaction of its trace leads to it.
  **`Final` with no transfers is for good**, since such an id is never asked about again: it is said only when nothing
  can come any more — on TON, once the wallet's own transaction is final, an hour after another of its trace, or once a
  signed message's trace is complete —, and `Unknown` until then. Nor is it said where a row that may be what came could
  not be read: that is thrown.
- **A `Transfer`** has the id of the transaction on the wallet's side in one spelling, 80 characters at most; the amount
  in base units, as digits (`Units`, never a PHP number); the block's time; and the comment as it was written, which the
  base reads. `read()` and `find()` must name and count the same transfer alike: that is how it is known again.

#### A reading

`Reading` is what one `read()` found: `transfers`, final and done, oldest first; `cursor`, where the next begins, the
network's own text of 64 characters at most; and three words on how far they can be trusted.

- **`upTo` — the list is complete up to this moment.** A payment is closed as unpaid on this word alone, once it is two
  minutes past the payment's own end. It is a Unix time on the network's clock: how far the source had come, asked
  **before** the list, so that whatever was made by then is in it. Never "now": an index that stands still goes on
  answering, with an old list and no error, and "now" would close paid payments. TRON's lists have no such sign of their
  own, so the newest event of USDT's contract, which has one in nearly every block, stands for it. **It is null for a
  list not read to its end**, whatever the reason, and for one of a source that is behind the cursor; the next read goes
  on, and nothing is closed meanwhile.
- **`cursor` moves past what was read and nothing else.** It is kept with the transfers in one transaction. At a list's
  end it goes back a little (TRON ten minutes, BNB Smart Chain 200 blocks) for rows the index takes in late: a transfer
  given again is kept once, so an overlap is free, and a cursor too far on loses money silently. A list cut short goes
  on from the first thing not read whole. Where a page may end inside a block, as TRON's may, that is the last block
  read, not the one after it — so a read must come past the block it began at, or it would begin there for ever: TRON
  spends more calls on that, then steps over the block and tells the gap.
- **`gapUntil` — transfers before this moment may be missing**: the network lists them no more, or a block or row there
  could not be read. The cursor then moves on. A payment opened at or before it is never closed as unpaid: it is "could
  not ask" until its transaction's id settles it. A gap not told is a customer who paid and is told they did not.
  Neither this nor `upTo` ever goes back: of what is kept and what a reading says, the base keeps the later.
- **What strangers send never stops a wallet.** Anybody may send worthless transfers by the thousand, or one transaction
  larger than the shop reads. What is too much is asked for in smaller pieces, down to one block or row; what still
  cannot be read, or is not written as the shop knows it, is stepped past, told as a gap and logged; from ten such rows
  in one read (`Reading::ODD_MANY`) as an error, since the service's answers may have changed. It is not thrown: a throw
  would shut the wallet for the price of one transaction. (A row without its time is, since nobody could say where the
  gap ends; and so is a log on BNB Smart Chain that is not as the chain writes one, since only the token's contract
  writes them.)
- **A failure never loses what was read.** With nothing read it is thrown; after that it only cuts the reading there.
  Where a wallet has several lists and one fails where it began while another gave something, the failure goes along as
  `failed`: what was read is kept, and the read still counts as one that failed.
- **No call begins once `$time` is over** (`ReadTime::isOver()`, a minute): the reading is cut short there. One that
  outlives its hold of the wallet is thrown away whole.
- **Every transfer of one transaction is in the same reading.** Two equal ones are told apart by their place among
  equals, so half of them read now and half later would be one.

#### What a network must never do

- **Take a transfer for the coin's by its name.** Anyone may issue a token called USDT: only the contract's address
  counts, wherever the answer names one, and a sum of another token in the same transaction is not the coin's.
- **Take an intention for a transfer.** A failed transaction still names whom it was to pay and how much; an approval
  names an amount and an address, and moves nothing; an inner call may have been undone. What pays says it was done, and
  moved the coin **to** this wallet, from another, more than nothing.
- **Believe a source further than it goes.** A list is what finds a transfer; `find()` asks what decides — a node's
  final state, its receipt, on BNB Smart Chain another operator than the one that listed it. A source that decides is
  one every shop trusts: a wallet's reading is shared by shops, so an address only one owner chose must not move it
  unasked.
- **Read silence as an answer.** An empty answer without the service's own fields is another site's. "No such
  transaction" is only what the service says for exactly that (TronGrid's `{}`), and an id not asked about, a limit
  reached say, is thrown, never `Unknown`.
- **Follow an address an answer gives**, for its next page say: it would choose where the key is sent.
- **Wait long.** A customer may be waiting for the ask. A call to TronGrid or toncenter waits 15 seconds at most, 5 of
  them to connect; one to a node of BNB Smart Chain 10 and 5. Without a key a network paces its calls (`KeylessPace`) and
  makes few; the next ask goes on.

A refusal that is the method's own says so in the exception's `refusal` — `Key`, `Blocked` or `Limited` —: it goes to
that method and never counts against the wallet, which other shops may share. A public node's limit on the server's
address, which no key of the method's would lift, is everybody's: `Trouble`. A key that is part of an address is passed
as `GatewayHttp::call()`'s `$secrets`.

#### What the base does with it

- **An amount of its own.** `open()` asks `start()`, then reserves the payment an amount no other of the wallet asks
  (`ChainBook::reserve()`): the shop's ask and 1 to 9,999 of the fourth decimal below the coin's scale, two digits first
  — 10.00 USDT is asked as 10.0023 —, each unlike every other in those digits, so an amount a round fee was taken off is
  nobody else's. One that came to the wallet already is not given while another is free, and then the one that came
  longest ago is: whoever sends last month's amount again pays nobody's order. It is the payment's for 48 hours after its
  page's hour, and freed an hour later. A customer has 20
  unpaid ones at most at a wallet and a shop 3,000; past that nothing is opened, in the exception's own `words`.
- **What pays.** A transfer of exactly that amount and no other eight-digit comment, or with the payment's own comment and
  no less than the shop's ask, made between the payment's opening (15 seconds of grace) and the end of its 48 hours
  (`Ask::isPaidBy()`), which `find()` says is final as it is about to pay. It is then taken in one conditional update
  (`claim()`). More than was asked, but for a surplus of 1 % or less, or a second transfer, is told to support
  (`besides`). Parts are not added up.
- **What comes late.** One made more than 30 minutes after the page's end (`Ask::isLate()`) pays only while it is worth
  the payment's Toman at the shop's rate then, up to 3 % less taken (`FELL_MOST_PERCENT`), or whoever opens a payment and
  sends the coin only once it has fallen would pay the old price. The rate is `ExchangeRates::trustedRate()`
  ([Internals: exchange rates](Internals-Rates.md)), given as a closure. Worth less, or no rate to go by, it is held as
  `CameLate` — once the wallet was read whole past the payment's end, since one sent in time may lie there and pays
  whatever the coin fell since.
- **What waits as money in**: its own transfer not final yet, or listed and not borne out just now; one with its comment
  and less than the ask, until `ask_until`, since a small trial is often sent first; one named that is not final. The
  short one is `waiting(moneyIn: true, short: true)`, so its customer reads that it is less than the sum, not that the
  network is still at it — but only when the whole sum can be in nothing the shop did not see: the wallet read just
  then, no gap in the payment's time, every id named answered about and none still to be final. Told so wrongly, they
  might send it all again. `short: false` is said only of a transfer seen on its way and not final. Where something could
  not be read it is no answer: a `GatewayUnavailableException` with `moneyIn`, and what the shop said before stands. The payment's page then shows the address again while it is open
  (`OnlinePayments::sendsWhole()`): the whole sum sent anew is what settles it. Its own money on its way comes before any hold, because a held payment is asked about no
  more.
- **What is held**: a short one with its comment once its time is over and its wallet was read past it, confirmed; one
  named that is nobody's by its amount or its time, `Unclaimed` — only when the wallet was read just then, to its end or
  as far as it can be read, or its own money might lie unread: until then it is "could not ask", money in. The same
  transfer named on a second payment says which it held first.
- **What is closed**: a payment whose time is over, whose wallet was read whole two minutes past its end, with no gap
  since its opening. Anything less is thrown, and the shop asks again. An id named that the network does not know keeps
  it waiting.
- **Named ids** are asked about ten seconds an ask, the longest unasked first; one that is final and moved nothing here
  never again, and one the network does not know rests 20 minutes — the one named last a minute, in the first five
  minutes after it — (`chain_asks.looked`). Nothing is closed while one was not reached.
- **Reading.** A wallet read in the last ten seconds is not read again, one ask reads it at a time under a lease of two
  minutes, and the others go by what it kept. A list that stands where it began, with no word of how far it is whole, may
  only have come to a transaction not final yet: it counts as read once it stands there again, ten seconds later at the
  least. After two failures in a row it rests half a minute. One that came no
  further in ten reads over three hours, while `start()` answers, is watched from now on, with a gap up to then: a
  network must therefore let `start()` fail when it is out of reach, or an outage would be taken for a wallet that is
  stuck. `start()` is asked from the second failure on; when it fails, or the last failure is over an hour old
  (`failed_at`), the run of failures begins anew.
- **Late money.** `arrived()` reads each wallet the shop's payments still have an amount at, the address of an earlier
  day among them, unless it was read in the last ten minutes, and answers the payments a transfer came for that nobody
  was told of, or was taken for and never settled (`ChainBook::owed()`).

A payment keeps its network, coin, address and amounts in its invoice (`Ask`), so one opened before the owner changed
the address is followed at the old one.

#### The three networks

| | TRON | BNB Smart Chain | TON |
|---|---|---|---|
| Read from | TronGrid, with a key or slowly without | public nodes over JSON-RPC; before them, where the main shop's owner has one, their own node, asked first which chain it is of | toncenter's index, with a key or slowly without |
| Coins (decimals) | USDT, TRX (6) | USDT (18) | USDT (6), GRAM (9: `Currency::TON`) |
| Cursor | the block's time in milliseconds, one a list: TRX has two, for what contracts send is in a list of its own | the number of the next block | the logical time of the account's last transaction, each of which names the one before it: a list that passes one over is told |
| `upTo` | the newest confirmed event of USDT's contract; that TRX's two lists keep pace with it is assumed | the time of a finalized block that one of BNB Chain's own nodes bears out — a block or a log dated as the chain cannot have dated it is refused —; that the list up to it is empty is the word of the one node that gave it | the last block's time, asked before the list |
| `find()` | the solidified node, by what the transaction did; then the head, for one not final | its receipt and the finalized block from BNB Chain's own nodes: a transaction is unknown on the word of two, or of the only one that answered. The owner's node decides alone only when neither of the first two answers, and the log says so | the transaction itself, or, from another of its trace or the signed message's hash, what the trace brought the wallet, looked for among its rows up to an hour before and after |
| A gap comes from | a block with more rows than a read takes, a row too large or not understood | a block with more logs than the shop reads of an answer, blocks older than some 70 minutes, which the public nodes list no more, and a cursor ahead of the chain, left by a node's false word | a transaction not understood, and one too large to read, once another after it can be read: until then the wallet waits before it |
| Nothing is opened when | the index is 15 minutes behind TronGrid's clock | the finalized block is over 2 minutes behind the server's clock, or over 90 seconds ahead of it; where the owner has a node, it alone is asked then | the last block is over 2 minutes behind the server's clock |
| Comment | none | none | yes: the comment says whose it is, before the amount does |

## A database driver

A database the shop runs on: MySQL / MariaDB for a shop, SQLite for the tests and a developer's machine.

1. **The driver** — `app/Core/Database/Drivers/<Name>Driver.php`, implementing `DatabaseDriver`:
   - `key()` — what `DB_CONNECTION` holds;
   - `describe()` — its label, description and notes (the versions it needs), its form (its connection settings, each
     kept under its own `config.php` setting — `DB_HOST`, `DB_PORT` …; `DB_DATABASE` (`DatabaseDriver::DATABASE`) is
     shared, MySQL's name and SQLite's file, and until it is set nothing is connected to, whatever default its field
     suggests —, the password a `Secret` bound to the fields that say where the database is), and the
     `DatabaseDriver::INSTALLABLE` trait: whether the web installer offers it;
   - `extensions()` — the PHP extensions it needs: the requirements list them, and a probe without one is refused;
   - `connection(config)` — the illuminate/database connection for those settings: charset, a UTC session, strict mode,
     its PDO options — the one description of it, for the shop and for a probe;
   - `probe(config)` — connect briefly and say what answered (`ProbeResult::probe($connection, $minimum)`: the version,
     refused below your floor, and the tables of the current schema), or why the shop cannot run on it, in the admin's
     words (`ProbeFailedException`) — nothing is written to `config.php` before it says yes;
   - `localDate(column, offset)` — the SQL of a UTC column's day in the shop's zone, for the dashboard;
   - `releaseNames(schema, table)` — what `db:rebuild` drops before a table steps aside: the names that are the
     database's rather than the table's (MySQL's foreign keys, SQLite's indexes);
   - `keys(connection)` — every table's indexes and foreign keys, read at once: what a table an installation was cut
     short in still lacks.
2. **Register it** in `bootstrap/container.php`: add it to `database.drivers`. Add its PDO extension to `composer.json`'s
   `suggest`.
3. **Describe its request**: a `Database<Name>Request` in `DatabaseRequest`'s `oneOf` (`driver` with your key, and your
   fields, a secret with its `clear_<name>`), then `pnpm api:types`. The installer's database step and «تنظیمات پنل ›
   دیتابیس» draw it from its description.
4. **Tests**: a unit test like `tests/Unit/Database/Drivers/MySqlDriverTest.php` — its description and fields in order,
   every field refused in Persian under its own name, a secret kept, replaced or cleared, the connection it describes,
   the dashboard's day, a rebuild's names, a refusal worded from the server's error. `DriverFormsTest` holds its request
   to its form by itself; `tests/Unit/Database/SchemaTest.php` keeps `database/schema.php` within what every database
   takes; `Tests\Fakes\ProbedDriver` (`probedDatabase()`) plays a driver whose probe a test answers.
5. **Regenerate the reference**: `php scripts/docs.php` adds its settings to the
   [config.php reference](Config-Reference.md#database).

PostgreSQL will also need what the contract does not cover yet: its sequences set after a rebuild's copy (the copied
ids leave them behind), and a case-insensitive search (`Page::whereContains()` leans on MySQL's collation).

## A mail driver

A way the shop's email goes out — a website's sign-up codes and password resets, and the notices of a customer
Telegram cannot reach.

1. **The driver** — `app/Core/Mail/Drivers/<Name>.php`, implementing `MailDriver`:
   - `key()` — what `MAIL_TRANSPORT` holds (`none` is no driver: no email);
   - `describe()` — its label and description, its form (its own `MAIL_*` settings, each kept under its `config.php`
     setting; a password or a key a `Secret` — bound to the fields of the account it belongs to, when there are any —,
     with `missing` when it cannot go without one), and the `MailDriver::SENDER` trait: which address its emails may
     come from, worded for the owner;
   - `transport(values)` — the symfony/mailer transport those settings make, or a `MailSettingsException` when they
     make none (the log says why, and no email goes out). An email API is a transport of the app's own over the shop's
     one outgoing client, `GuzzleHttp\ClientInterface` (as `Core\Mail\ResendTransport` is), so the tests answer it as
     every other call.
2. **Register it** in `bootstrap/container.php`: add it to `mail.drivers`. `Core\Mail\Mailer` takes every mail driver's
   secrets out of what a mail server says by itself.
3. **Describe its request**: its key in `MailTransport`'s enum, and a `Mail<Name>Request` in `ConfigMailRequest`'s
   `oneOf` (`transport`, its fields, `from_address` and `from_name`), then `pnpm api:types`. «تنظیمات پنل › ایمیل» draws
   it from its description.
4. **Tests**: its transport in `tests/Unit/Core/MailTransportTest.php` (and a test of its own for a transport of the
   app's, as `ResendTransportTest`); a save in `tests/Feature/MailSettingsApiTest.php`. `DriverFormsTest` holds its
   request to its form by itself.
5. **Regenerate the reference**: `php scripts/docs.php` adds its settings to the
   [config.php reference](Config-Reference.md#mail).

## An SMS driver

A way the shop's one-time codes go out by SMS — a website's sign-in by phone number ([SMS](Sms.md)).

1. **The driver** — `app/Core/Sms/Drivers/<Name>.php`, implementing `SmsDriver`:
   - `key()` — what `SMS_DRIVER` holds (`none` is no driver: no SMS);
   - `describe()` — its label, description and notes, and its form: its own `SMS_*` settings, each kept under its
     `config.php` setting — a key a `Secret` with `missing`, bound to the API's address when the form has one (as
     IPPanel's is, `Secret::byOrigin()`);
   - `sender(values)` — the `SmsSender` those settings make, or an `SmsSettingsException` when they make none (the log
     says why, and no code goes out). Its `sendCode($to, $code)` sends the code alone — the words around it are the
     provider's approved pattern, `$to` in E.164 — over the shop's one outgoing client, `GuzzleHttp\ClientInterface`
     (as `Core\Sms\IpPanelSender` does: no redirect followed, a timeout a visitor can wait out), and throws
     `SmsFailedException::because($reason)` when the provider does not take it: its words, short, never the key — nor
     the client's exception, which carries the request and so the key. A sender whose provider tells the account's
     credit implements `ReportsCredit` too (`credit()`, an `SmsCredit` in the provider's unit), which «تنظیمات پنل ›
     پیامک» shows.
2. **Register it** in `bootstrap/container.php`: add it to `sms.drivers`. `SmsSenders::fromConfig()` builds the sender
   `config.php` names, once a process: the container's `sms.sender`, which `Core\Sms\Sms` sends through.
3. **Describe its request**: its key in `SmsDriver`'s enum, and a `Sms<Name>Request` in `ConfigSmsRequest`'s `oneOf`
   (`driver`, its fields and `agents`), then `pnpm api:types`. «تنظیمات پنل › پیامک» draws it from its description.
4. **Tests**: a unit test like `tests/Unit/Core/Sms/IpPanelTest.php` — its card and form, the request it sends (its
   address, its headers, its body), the provider's answers and refusals, out of reach, the key in no failure —, its
   sender built from `config.php` in `tests/Unit/Core/Sms/SmsSendersTest.php`, and a save in
   `tests/Feature/SmsSettingsApiTest.php`. Everywhere else the tests send through `Tests\Fakes\RecordingSmsSender`, the
   container's `sms.sender` in every test (`TestCase::sms()`). `DriverFormsTest` holds its request to its form by
   itself.
5. **Regenerate the reference**: `php scripts/docs.php` adds its settings to the
   [config.php reference](Config-Reference.md#sms).

## A captcha driver

A captcha a shop's website may ask of its forms — a sign-up, a password sign-in, a password reset, a review, and any
form of the site's own whose token its backend has the shop judge ([the captcha](Store-API-Sign-In.md#the-captcha)).

1. **The driver** — `app/Core/Captcha/Drivers/<Name>.php`, implementing `CaptchaDriver`:
   - `key()` — what the website keeps (`websites.captcha_driver`) and `GET /`'s `captcha.driver` says;
   - `describe()` — its label, description and notes, and its form: its fields kept in the website's encrypted
     `captcha_config` under their keys — a secret bound to the public key it belongs with;
   - `siteKey(values)` — the public key a page draws the widget with, `null` for one without;
   - `verify(values, CaptchaAttempt)` — a token judged: a `CaptchaVerdict` (whether it passed, the action and the host
     it was solved for, and why not, in the reason codes of [the captcha](Store-API-Sign-In.md#the-captcha)); the
     `Verifier` holds it to the form's action and the website's hosts. The attempt carries the token, the action, the
     website's hosts and the visitor's address when known (`visitor`: a sign-in form's sender, or the `remoteip` a site's
     backend names) — Turnstile hands it to Cloudflare. A `CaptchaUnavailableException` when it could not be judged — its
     provider out of reach — is a `503`, never a refusal.
   - A captcha whose widget fetches its challenge from the shop implements `IssuesChallenges` too: `challenge(values,
     action)`, served at `GET /captcha/challenge`.
2. **Register it** in `bootstrap/container.php`: add it to `captcha.drivers`.
3. **Describe it**: its key in `CaptchaDriver`'s enum and in the website's `captcha.driver` enum, and a
   `Website<Name>Request` in `WebsiteCaptchaRequest`'s `oneOf`, then `pnpm api:types`. «تنظیمات وب‌سایت» draws its
   form from its description.
4. **Tests**: a unit test like `tests/Unit/Core/Captcha/TurnstileTest.php` or `AltchaTest.php` — a token solved on the
   site's host for the form's action passes, one solved elsewhere or for another action does not, the provider's
   refusals, the provider out of reach; a fake of its provider in `tests/Support` when it calls one (as
   `FakeTurnstile`); the website's forms with it in `tests/Feature/Store/CaptchaTest.php`; and `DriverFormsTest`, which
   holds its request shape to its form and the description's list of captchas to the registered ones.
5. **Tell the websites' developers**: how a page draws it, in [the captcha](Store-API-Sign-In.md#the-captcha).

## A migrator

Another bot a shop is brought over from («انتقال از ربات دیگر», [Importing from another bot](Importing.md)): a migrator
knows one bot's database and translates it into the import's own records. It writes nothing, calls nothing and runs
nothing of the other bot's: the core reads the data — the bot's backup file or its database (`Imports\Sources`) —,
stages it, keeps the owner's choices and writes everything with the shop's own services, once however many times an
import is run ([Architecture](Architecture.md#imports)). A new migrator is its folder, its registration and its tests.

1. **The driver** — `app/Modules/Imports/Migrators/<Name>/<Name>Migrator.php`, implementing `Imports\Contracts\Migrator`
   (a `Driver`):
   - `key()` — what `imports.migrator` holds (`faoxima`, `mirzabot`), and what the links of what imports brought
     (`import_links`) are kept under: once released it never changes, or a later import no longer knows what an earlier
     one brought;
   - `describe()` — the card «ربات قبلی» shows: the bot's name as its label, a Persian description of what comes over,
     `notes` (the versions it reads, what stays behind), the traits `Migrator::MARK` (the two letters the card is drawn
     with) and `Migrator::VENDOR` (the bot's project page), and an empty `Form` — where the data comes from is the
     core's;
   - `tables()` — the tables it reads, by name, each a `Staging\Table`: the columns staged of it (`null` for all) and
     those that are secrets — a panel's password, a bot's token —, staged encrypted with `APP_KEY` and read back plain.
     Nothing else is staged: name only what you use, a table counted for «آنچه منتقل نمی‌شود» by its id alone. A
     source's name is matched as you write it, then without case (MySQL on Windows keeps names in lower case);
   - `recognize(Schema)` — whether a database is that bot's, from its tables and columns alone: `Recognition::yes()`
     (with the version, when the schema tells it), or `no($missing)` — the tables or `table.column` it looked for, which
     the owner reads in the failure. Tell the bot from its kin, whose databases may have every table it looks for: one
     with your bot's tables and a relative's marks is `no([])`, missing nothing — MirzaBot's refuses a database with
     Faoxima's `wallet_ledger` or its panels' sign-in modes (`pasarguard_auth_mode`, `xui_api_mode`), one of which
     Faoxima's own needs. When the migrator picked refuses the data, the core asks every other one (`Imports::read()`):
     one that takes it is named to the owner («این داده‌های … است، نه …؛ …», `ImportRefusals::ANOTHER_BOT`); with
     none, `no([])` says only that the data is not that bot's (`NOT_ITS`) and `no($missing)` names what is missing
     (`NOT_THIS_BOT`). So a migrator of a relative of a bot read already teaches that bot's `recognize()` its own marks
     too;
   - `survey(Staged)` — the review's `Survey\Survey`, every word in the owner's: the counts of `Survey::KINDS` as the
     generators will yield them, the balances' total, the panels — `Records\ImportedPanel`: its key, name, kind,
     address, the connector that speaks to it (`PanelDriver::key()`, or `null` with why) and `connection`, the values
     that connector's server form takes, secrets and all (the core keeps it encrypted apart from the survey, and no
     screen gets it) —, the customer groups (`SurveyGroup`), the admins (`SurveyAdmin`), what stays behind (`LeftBehind`)
     and the warnings;
   - the generators — `customers()`, `plans()`, `services()`, `discountCodes()`, `giftCodes()`, `channels()`,
     `cards()`, `testUsage()`, `paymentMethods()`, `methodRules()`, `cashbackRules()`, `settings()`, `tutorials()`,
     `tickets()` and `emojis()`, each `(Staged $staged, int $after = 0)` — yield the records of `Imports\Records` under
     keys strictly increasing, from after `$after` (a bot with nothing of the last eight kinds uses
     `Contracts\GivesNothingElse`, which yields none of each until the migrator has its own): the core stops when its
     step's time is up and goes on later from the last key it wrote. A key is the staged row the record comes from (`Staged::rows()`' seq), or — for a small table read whole
     (`Staged::all()`) and put in an order of its own, as Faoxima's and MirzaBot's plans are — its place in that order,
     from 1: the staged copy never changes, so either resumes alike. **A row it cannot read is yielded as unreadable**,
     never as zero or none, which would come free or without its limit: `ImportedPlan::$readable`,
     `ImportedDiscountCode::$readable` and `ImportedGiftCode::$readable` false, `ImportedCustomer::$balanceRefused`, an
     empty client name — the report then names it «خوانده نشد». Never a reason to stop.

   Each record carries the other bot's own key for the thing (`$key`), which the core remembers with what it became: a
   later import of the same bot recognises it and brings it no more (nor brings it back once the owner deleted it) — so a
   key is what the thing is known by and keeps: the bot's id for a customer or a service, a code's own code, a card's
   number, a channel's chat; never a place that moves. A record says what the bot had — a customer who bought there
   (`ImportedCustomer::$boughtBefore`: no newcomer here), a panel closed to new sales and its capacity
   (`ImportedPanel::$active`, `$capacity`), a plan only its agents saw or one it no longer sold
   (`ImportedPlan::$agentsOnly`, `$selling`: either comes switched off, whatever the owner says) — and the core decides
   what of it comes (the owner's switches, the shop's forms and rules: a card always comes switched off), counting and
   reporting the rest (`Enums\ProblemReason`). An exception out of `survey()` or a generator fails the whole import (`Imports::BROKEN`, logged),
   since every step would stop at the same row.
2. **Register it** in `bootstrap/container.php`: add `$c->get(<Name>Migrator::class)` to `import.migrators`.
3. **The panels** need nothing: its card comes from your description. Where the bot's own backup is found may be said
   under the upload, by its key, in `BACKUP_FROM` (`resources/panel/src/components/imports/start-card.tsx`).
4. **Tests**:
   - `tests/Unit/Imports/<Name>/` — on `Tests\Fakes\ArrayStaged`, an in-memory `Staged` of the rows you give it: the
     recognition (the bot's database yes, its relatives' no — and theirs no to it), the survey (its counts, panels with
     their connectors and connections — each connection held to its connector's server form —, groups, admins, what
     stays behind, warnings), every generator's mapping and its edge cases, and resuming after a key;
   - fixture dumps of the bot's real schema with invented rows, in `tests/Fixtures/imports/<name>/` — its own backup's
     format and a `mysqldump` one, as Faoxima's `backup-php.sql` and `backup-mysqldump.sql` — read end to end through
     the sources and written (`tests/Feature/Imports/FaoximaEndToEndTest.php`);
   - the core's and the API's tests use `Tests\Fakes\FakeMigrator`, a migrator yielding the records it is given.

Today's are **MirzaBot** and **Faoxima**, of one line: Faoxima grew out of MirzaBot, and a bot of that line keeps its
customers, its values and its agents' prices alike, and has much the same to tell the owner. What they share is in
`Migrators/MirzaBot`, for a migrator of any fork of MirzaBot to reuse:

- `Cell` — a value as the line writes it, read: placeholders («none», «null») as nothing, numbers kept as text
  (Persian digits, thousands separators), unix times, comma-separated lists, and `chat()`, the chat a required channel
  was checked in;
- `Line` — the core tables every database of the line has (`missing()`, what each `recognize()` starts from), and its
  required channels and bank cards, read alike;
- `People` — the customers (`user`) with their wallets, agent levels (`n` and `n2`, the groups «نماینده عادی» and
  «نماینده پیشرفته») and excused phones, and the admins (`admin`) with their roles. A customer is a reseller bot's
  (`botsaz`) only when nothing ties them to the bot itself — a balance, an agent's level, an admin's row, a reseller bot
  of their own, an invoice of the bot's own —: `user.bottype` names the reseller bot they last opened, never cleared,
  and a reseller bot's customers keep their wallets in its files. Its `census()` counts them into a `Census` — the
  review's numbers, groups and admins, and the warnings every bot of the line words alike, each bot's own words on its
  agents' credit and its customers' own discounts in their places (`warnings($credit, $personal)`);
- `Twins` — an agents' product paired with its customers' twin of the same traffic, days and panels, as that plan's
  agent price;
- `Sold` — which plan a product, or a service, was sold under: a service by its product's name on its panel, else by
  its traffic and days there;
- `LinePanels` — what a bot's `Panels` answers alike of its `marzban_panel` rows: the panels with clients and those
  that sold by hand, a panel by its code, each kind's connector (the class's `DRIVERS`), and the panels as the import
  takes them, with the server form's values; the bot's own class says its way in to a panel (`way()`), whether it was
  open to new sales (`open()`), whether it sold an extra there (`sells()`) and the free tests it gave (`test()`). From
  those come a panel's customers' price of an extra (`extraPrice()`), the panels whose extras' prices do not come
  (`extrasLeft()`), the panels shown to some customers alone (`hiding()`) and the Hiddify panels whose links carried the
  admin's key (`adminKeyInLinks()`);
- `Notes` — the rest told alike: the advanced agents' prices, payments awaiting approval, the requests to delete a
  service or have money back left pending (`refunds()`), and the panels (links through the bot, Hiddify links that
  carried the admin's key, 3X-UI on its old login, certificates never checked, Hiddify's clock, the versions NX-Panel and
  S-UI need, and the panels a connector would speak to that cannot be added, the bot having kept no address or key);
- `Config` — the bot's settings, one map a scope (`setting`, `pay`, `shop`, `topic`), whichever tables its version keeps
  them in;
- `Payments` (with `Gateway`, one way of paying as the bot names it) — the online gateways it had switched on with their
  keys, as the shop's methods or what stays behind, its card-to-card method's bounds and help, the customers it kept
  from its cards or alone showed them, and its cashback;
- `PlanTerms` — what a plan keeps beyond its product's traffic, days and price: its devices, and its categories' order;
- `ShopSettings` — the shop-wide settings the shop has a home for, each group of «تنظیمات ربات» a record, with the
  warnings of what came switched off, at the nearest bound or not at all;
- `Tutorials` — its «📚 آموزش» guides (and MirzaBot's app links), without their files;
- `Tickets` — its support conversations (`support_message`), a customer's tracking code each, with how many still wait
  on support.

Each keeps its migrator, `Panels` (its `marzban_panel` rows, through `LinePanels`: each kind's connector and its way in)
and `Catalog` (its products as plans, through `Twins`, and what was sold under each, a `Sold`) of its own: **MirzaBot**
(`Migrators/MirzaBot`, every version from its old 5.x line to 0.9.3 and later — its tables lost their capitals in
0.9.3, and `Names` reads a name either way —, keeping no version in its database) and **Faoxima** (`Migrators/Faoxima`,
its 1.x, which keeps none either). A migrator of another fork writes those three and its tests, and teaches its
relatives' `recognize()` its marks.

## An exchange-rate source

A place «نرخ ارز» reads exchange rates from ([Internals: exchange rates](Internals-Rates.md#the-sources)): an exchange's
or a price site's public API, or the owner's own number (`manual`). Only `Rates\Services\RateUpdater` asks one — the
task «به‌روزرسانی نرخ ارز», the owner's «دریافت دوباره» and «تست» —, never a customer's request.

1. **The driver** — `app/Modules/Rates/Drivers/<Name>Source.php`, implementing `Rates\Contracts\RateSource`:
   - `key()` — what a currency's chain (`currencies.<CODE>.sources`) and the source's health name it by;
   - `describe()` — its Persian label and description, notes, its form (an address it is asked at, as tgju's `base_url`;
     most have none) and the trait `sides`: the `RateSide`s it offers;
   - `symbols()` — the symbol it names each catalog currency by unless the owner names another (`USDT` → `USDTTMN`),
     only the currencies it has a market for;
   - `quotes($values, $symbols)` — one answer, its requests made with `Drivers\RateHttp::get()` (short timeouts, no
     redirect, the answer capped, a generic User-Agent): a `RateQuote` per currency of `$symbols` it priced, **in Toman
     per unit** — Rial divided by ten at this boundary, a price in Tether or dollars crossed with the same answer's
     Tether or dollar in Toman (its own fixed market for it, `via` set) —, each side it gave as a positive decimal
     string; a currency it priced in a unit it does not know left out; `RateSourceException` when it priced nothing
     asked, could not be reached, or answered past the cap. A rate limit it states (`Retry-After`) is kept for the next
     runs.
2. **Register it** in `bootstrap/container.php`: add `$c->get(<Name>Source::class)` to `rates.drivers`. To be in a
   currency's default chain, name it in `RateSettings::CHAIN` (by default Nobitex, Wallex and Sarfe, those with a
   market for the currency).
3. **The panels** draw its form from its description (`DriverFields` on the rates page's sources card); the bot's
   sources screen asks its fields one by one. The settings' API takes its values as a map by field name
   (`sources.<key>`), so no request shape is added; say its form in `RatesSettingsRequest`'s `sources` description.
4. **Tests**: its real answer in `tests/Fixtures/rates/`, served by `tests/Support/FakeRates`, and its cases in
   `tests/Unit/Rates/RateSourcesTest` — the unit of each price on the real answer, a missing or closed market, a
   failure, the cap —; `DriverFormsTest` does not cover this family.

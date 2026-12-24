[فارسی](fa/Drivers.md)

# Drivers

What the shop does through someone else is a **driver** of a family: a VPN panel it sells on, a way it takes money, the
database it runs on, the way its email goes out, the way its sign-in codes go out by SMS, the captcha a website's
forms ask, the other bot an import brings a shop over from, the places «نرخ ارز» reads exchange rates from. Every
family stands on one small kernel, so a new driver is a class, its registration and its request shape — the panels draw its form from its
description, with no code of their own but where a family says so below.

| Family | The interface | Registry (`bootstrap/container.php`) | Lives in | Today | Panel code for a new one |
|---|---|---|---|---|---|
| VPN panels | `Providers\Contracts\PanelDriver` (and its client, `ProviderInterface`) | `panel.drivers` | `app/Modules/Providers/Drivers/<Name>/` | `3x-ui`, `pasarguard`, `hmpanel`, `marzban`, `rebecca`, `remnawave`, `nxpanel`, `hiddify`, `s-ui`, `guard`, `zagros`, `f-ui`, `w-ui`, `vpn-ui`, `custom` | none |
| Payment gateways | `Payments\Contracts\GatewayDriver` (and its gateway, `GatewayInterface`) | `payment.drivers` | `app/Modules/Payments/Drivers/<Name>/` | `wallet`, `outside` (paid outside the shop), `manual` (card to card), `cubepay`, `zarinpal`, `atlaspay`, `abangateway`, `aqayepardakht`, `variza`, `bluepal`, `rialit`, `rikhtam`, `nowpayments`, `zibal`, `nextpay`, `bitpayir`, `vandar`, `payping` | an icon |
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
     `PanelCredentials::loginAlone(loginHint)` the username and password alone, as Marzban's, Zagros's and VPN-UI's),
     then fields of its own — one for the password way only takes
     `when: PanelCredentials::WITH_PASSWORD`, a secret `boundTo: PanelConnection::bound()` (the panel's address by its
     origin, the proxy's host and port, and the TLS check; a proxy switched off changes nothing) with `moved` starting
     `PanelConnection::MOVED` —, then
     `...PanelConnection::options(subscriptionHint, subscriptionPlaceholder)` (TLS, the timeout, another address for
     subscription links, and the SOCKS5 proxy the panel may be reached through, under «تنظیمات پیشرفته»). A field is kept
     under its key: a column of `servers` (`api_token`, `username`, `password`, `totp_secret`, `proxy_*` …), or
     `meta.<name>` for one that has none — a connector needs no column of its own. The server's own fields (its name,
     what its customers get — «تحویل سرویس», `meta.delivery` —, capacity, notes and switch) are `ServerService`'s,
     around yours;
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
     each secret your form keeps.
8. **Try it** on a real panel from a shell: `php bin/console panel:probe <key> <url> -t <token>`
   ([Console commands](Console-Commands.md)).

### What a connector claims

What a connector does not claim, the shop does not offer. Each part of `DTO\Capabilities` is false, null or "any" until
the connector says otherwise:

| Claim | The panel | The shop then |
|---|---|---|
| `inbounds` | seats clients on inbounds the owner picks | sells from those; without it a server is sold whole |
| `oneInbound` | keeps a client in one inbound only (Rebecca's services) | sells from one at a time |
| `names` | takes these lengths, characters and separators in a client's name (a `DTO\ClientNameRule`) | makes its own names fit, and refuses a typed one that does not |
| `ipLimit` | holds a client to `ClientSpec::$ipLimit` | sells «کاربر اضافه» |
| `linkRotation` | renews a client's credentials, and so its link | offers «تغییر لینک» |
| `noLinks` | may serve no subscription links (`servesSubscriptions()` false; 3X-UI, W-UI and VPN-UI with that service off): one sentence, why and what the owner does then | says it wherever it says so: the server's reason, a refused sale, a check, the bot |
| `configs` | gives a client's config links (`configsOf()`) | lets a server deliver configs ([what customers get](Servers.md#what-customers-get)); else `ServerReadiness::NO_CONFIGS` |
| `credentials` | gives a client's username and password (`ClientInfo::$credentials`, either part null when unknown) | lets a server hand them over (`Enums\Delivery`), else `ServerService::NO_CREDENTIALS`; keeps the last read, encrypted (`ServiceCredentials::keep()`: a read without a password keeps the one kept) |
| `switches` | switches a client off and on again and keeps it so (`setClientEnabled()`) | sells a «پرداخت به ازای مصرف» plan on it, or moves such a service there ([the meter](Internals-Commerce.md#pay-as-you-go)) |
| `wholeDayTerms` | keeps a term waiting for the first connection in whole days, rounded up (S-UI, F-UI, W-UI) | allows for that day as it looks for an update whose answer never came (`ProvisioningService::tookTerm()`) |
| `wholeDays` | keeps deadlines in whole days too (Hiddify); implies `wholeDayTerms` | allows a deadline less than a day later as well |
| `packages`, `addDays` | sells fixed packages (a reseller's plans); adds whole days to a term | below |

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
  on a server delivering configs) and «پنل سفارشی» (what its recipe says). So ask `ProviderRegistry::capabilities($server)`
  wherever you have the server; a key alone (`capabilities('3x-ui')`) answers the connector's most.

### Clients in and out

- **`ClientSpec`**: the name, quota, an `Expiry` — counted from the first connection, fixed, or never —, an IP limit, the
  Telegram id or none, a comment, and `enabled`. Both `createClient()` and `updateClient()` leave the client on or off as
  `enabled` says: a service moved while switched off is made switched off on its new server. A panel that makes users
  switched on only, as PasarGuard does, switches the new one off at once, and takes it back if that is refused.
- **`ClientInfo`**: the name, whether it is on, counters, quota, expiry, the subscription link, presence, the IP limit the
  panel keeps or none (the sync copies it onto the service), and the username and password where claimed.
- **What a panel cannot answer** is a `null` there, or an `UnsupportedOperationException`: `status()`, `listClients()` (the
  sync then asks client by client), `rotateClientCredentials()`, `configsOf()`.
- **`findClientByLink()`** says whose a `DTO\ClientLink` is — a subscription link's tokens, or a config's credentials —
  for a customer claiming a client made by hand ([Services added by their link](Service-Claims.md)). Match whatever your
  panel's links carry, and never trust a token you cannot verify: PasarGuard signs its tokens, so its connector asks the
  panel's own subscription route (`…/{token}/info`, found with `Support\SubscriptionPath`) whose user a token is. A
  claim that met the panel's limit of calls throws its failure `->quiet()`: a customer's try puts no server in backoff.
- **`configsOf()`** gives the client's config links as its panel gives them now, one per inbound or host it reaches, in any
  scheme; the shop builds none itself, and asks only for a running service, never by the sync (`ServiceConfigs`).
  - Ask an admin route, never the customer's public subscription address, which counts a device, records the read or
    changes its answer by the app asking.
  - Pass what it gives through `Support\ConfigLinks::clean()` — `fromBody()` for a subscription's body, base64 or plain
    lines —: it drops what is no config (a web address, a link that only installs a subscription in an app, a remark-only
    pseudo-config, a duplicate) and keeps `MOST` (30) of at most `MAX_LENGTH` (4000) characters each.
    `ConfigLinks::carrying()` keeps those with the client's own credentials, for a panel that may answer stale configs or
    ones of no client.
  - A client the panel answers with placeholders (ended, limited) has an empty list; one it does not have is a
    `NotFoundException`; a release of the panel without the route, an `UnsupportedOperationException`.
  - A panel draws random parts on every read (Reality's sni and short id, host pools): never compare whole links.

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

- `->afterWrite()` — the panel took the write and a later step failed: the read of the client that follows it, say.
- `->beforeWrite()` — nothing of the write is on the panel: a read made before it failed (a name check, the client looked
  up: wrap it in `ProviderException::readBefore()`), or the connector took the write back (a client made and deleted
  again). Otherwise a client of that name already there would be taken for the shop's.
- `->inPart()` — a change of several writes, of which some may be there and not the others (NX-Panel's new link,
  W-UI's, VPN-UI's): the shop then never takes the new link it finds for the whole change.

The last mark put on a failure counts: a sign-in that failed between two writes of one change is `beforeWrite()` for the
second and, thrown on, `afterWrite()` for the change.

### The connectors

What each panel does its own way, and what its connector does about it: fourteen for a panel of their own, and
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
  `panel.tokens`), encrypted with `APP_KEY`, in a file named by a keyed hash (`Encrypter::mac()`) of everything it was issued for — the saved server, the panel's
  address, the proxy and the TLS check, the username and password —, until a margin before the `exp` its JWT names: 10
  minutes, or a tenth of its life when that is shorter (a day's life when it names none); a 401 drops it and signs in
  once again. Marzban reports every sign-in to its Telegram admins, so the shop signs in seldom; a server being tried
  before it is saved keeps its token for the client's life alone. The same store keeps Guard's, Zagros's
  and VPN-UI's sign-ins (below).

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
  claims little: ask a custom server's own. A save that would lose the switch while the server has services paid as they
  are used is refused (`SWITCH_KEPT`).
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
     `use Drivers\InToman;` says so —; a driver in another currency (NOWPayments' US dollars) has each order asked its
     exact price there or its Toman converted (`PaymentMethods::asks()`), offered only while that currency's rate is
     usable — or while the method has a rate of its own: such a driver also implements `Contracts\OwnRate`,
     `ownRate(settings)` its Toman per unit or null for the shop's (NOWPayments' `usd_rate`, 0 for none). Neither reads
     a secret. Its gateway receives what to ask in `OnlineRequest`'s `currency`, `currencyAmount` and `currencyRate`, the
     payment's own columns, never worked out again ([Internals: commerce](Internals-Commerce.md#prices-in-another-currency));
   - `gateway(settings)` — the gateway of one method row, implementing `GatewayInterface`: `initiate($payment)` says what
     the customer does next to pay that payment (`PaymentInitiation::instant()`, or `transfer()` with the card it was
     shown), and `settle()` is its part of a payment's settlement, inside the settlement's transaction — database work
     only: that transaction is tried again when MySQL aborts it for a deadlock, so `settle()` may run more than once for
     one payment. A method's bounds (`min_amount`, `max_amount`) are the shop's, not the driver's: every method has them.
2. **Register it** in `bootstrap/container.php`: add `$c->get(<Name>Driver::class)` to `payment.drivers`.
3. **Describe it** in `resources/api/openapi.yaml`: a `<Name>MethodRow` (with its `<Name>GatewayConfig`) in
   `PaymentMethodRow`'s `oneOf`, a `<Name>MethodRequest` in `PaymentMethodUpdateRequest`'s, and — unless it is built
   in — a `<Name>MethodCreateRequest` in `PaymentMethodCreateRequest`'s. A form whose fields are all optional on an
   edit (secrets kept when blank, as AtlasPay's key is) would also fit the wallet's update: its `<Name>MethodRequest`
   says `not: { $ref: '#/components/schemas/WalletMethodRequest' }`, so the `oneOf` stays one — a form with a field
   every save sends (CubePay's `fee_fixed`) needs none. Then `pnpm api:types`.
4. **The panels**: give it an entry in `GATEWAYS` (`resources/panel/src/components/payments/gateways/index.tsx`) — its
   icon and, if the list should say something beside its summary, a `Note`; the type checker asks for it once the row
   type exists. The picker and the method's form (`gateways/method-form.tsx`) are drawn from the description — a
   required secret offers no «پاک کردن مقدار ذخیره‌شده».
5. **Tests**: a unit test like `tests/Unit/Payments/ManualDriverTest.php` — its description and traits, its form's
   refusals at once, a kept setting the form would refuse read back as its default, its summary, and its gateway's
   `initiate()` and `settle()`; `DriverFormsTest` holds the create and update requests and the row to its form by
   itself; a case in `tests/Feature/AdminPaymentMethodsApiTest.php` for adding and editing one through the panels' API.

A driver of one of the three kinds fits the checkout as it is: the bot and the website render "settled", "pay to this
card" and "pay on this page" alike.

### An online gateway

The customer pays on the gateway's page — CubePay's (`Drivers\CubePay`), Zarinpal's (`Drivers\Zarinpal`), AtlasPay's
mini app in Telegram (`Drivers\AtlasPay`), AbanGateway's (`Drivers\Aban`), AqayePardakht's
(`Drivers\AqayePardakht`), Variza's (`Drivers\Variza`), Bluepal's (`Drivers\Bluepal`), Rialit's (`Drivers\Rialit`),
Rikhtam's crypto invoice (`Drivers\Rikhtam`), NOWPayments' (`Drivers\NowPayments`), Zibal's (`Drivers\Zibal`),
NextPay's (`Drivers\NextPay`), BitPay.ir's (`Drivers\BitPayIr`), Vandar's (`Drivers\Vandar`), PayPing's
(`Drivers\PayPing`), the fifteen in the box — and the gateway says what came of it. Its gateway implements
`Contracts\OnlineGateway` (the kind `online`), and beside it what its own way calls for:

| The gateway | Its class implements too |
|---|---|
| signs its webhook (Variza, NOWPayments) | `SignedWebhook` ([below](#a-gateways-webhook)) |
| sends a webhook nothing signs, naming a payment (Rialit) | `NamingWebhook`; `RegistersWebhook` when the shop sets its address through the gateway's API |
| can be asked only with what the customer's return names (BitPay.ir), or is helped by it (PayPing) | `NamingReturn` ([below](#what-the-customers-return-names)); `NamingByHand` when support may give that id |
| may be asked only with the credential the payment was opened under (Zarinpal, Zibal, BitPay.ir) | `CredentialBound` ([below](#a-method-changed-since-its-payment-was-opened)) |
| has a page that opens once (Vandar) | `SingleUsePage` ([below](#the-customers-return-and-the-page)) |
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
  gateway then answers `closed()` is held for support at once. `waiting(unasked: true)` and `closed(unasked: true)` say
  the gateway was not asked at all — nothing to ask it with (below: a return that never came) —, never its word that
  nothing was paid: a page so closed fails with its own note (`PaymentService::NOTE_UNASKED`), and every check says
  `asked` false (`OnlinePayments::checkAsked()`) — `OnlinePayments::closedUnasked()`, that note with nothing a return
  named kept since, is what the bot and the Store API's `unasked` read; an ask that later gets an answer notes it closed
  as asked (`PaymentService::askedAfterAll()`, failed or cancelled since). A payment the shop gives up on while `check()`
  threw is closed with a note that says so (`NOTE_UNANSWERED`, `OnlinePayments::close()`) and reported
  (`ShopReports::unansweredPayment()`), so a state the driver does not know is thrown, naming it, never `waiting()`. A gateway that hands back money not verified
  within minutes keeps `ask_until` (`Tasks\OnlinePaymentsTask::ASK_UNTIL`, a Unix time) among the invoice's details: the
  task asks the payment at the open page's pace until then (NextPay and PayPing: the page's end and 12 minutes; Vandar:
  42 minutes from the send — its page's 20, its verify's 20 and 2 to spare), each run taking those first and keeping
  `LATE_SHARE` of its `BATCH` for the late ones, and the late hours, the review hours and an order's keeping
  (`Payment::keepsOrder()`, `PayDeadline`) count from where that ends (`OnlinePaymentsTask::askedUntil()`);
- `initiate($payment)` and `settle()` are the same for every online gateway, so they come from one trait,
  `Drivers\OnlinePage`: `initiate()` reads what `open()` kept and calls nothing — `PaymentInitiation::link()` with a
  `PayLink`: the page, until when, the exact sum it asks (a gateway may add a few Toman of its own, through the trait's
  `page()`) and, if the gateway gave one to show in the bot, a card —; `settle()` answers yes with the payment's
  reference (the gateway said paid before it runs).

#### Asking the gateway

`open()` and `check()` talk to the gateway through `Drivers\GatewayHttp::call()` — no redirect followed, JSON asked for,
an answer past 1 MiB never read, its status and JSON object back. What it answers is read by these rules:

- **An answer without the gateway's own fields is no verdict.** A bare 404 or `{"status": "ok"}` may be any site's, so an
  HTTP status alone never says paid, closed or waiting, and neither does a server's error (HTTP 5xx). Such an answer, a
  refusal and a gateway out of reach are a `GatewayUnavailableException`: the shop asks again.
- **A "paid" is held to the payment**: another order or amount than asked, or no amount where the gateway's answers name
  one, throws it with `held: true`.
- Its sums, codes, ids and page are read by `GatewayHttp::whole()`, `code()`, `id()` and `page()`, which take a number or
  its digits alike and nothing else.
- What the gateway said goes into the exception's detail, for the log, through `said()`; the customer reads the
  exception's own words. The key the request carried is masked in it: a key sent in a field of a new name joins
  `SECRET_FIELDS`.

#### A payment held for support

A hold says whether the gateway confirmed the money, by the exception's `unverified` (`Enums\UnverifiedHold`):

- none — the gateway confirmed it (`PaymentService::NOTE_HELD`);
- `MoneyBack` — the gateway hands it back (`NOTE_HELD_MONEY_BACK`: Vandar's amount before its once-only verify, NextPay's
  -24, PayPing's 137 before a verify, PayPing giving back what it had said was being confirmed). The customer of an order
  closed meanwhile is told nothing, and the report group's line says to check the gateway and cancel it;
- `Unknown` — the gateway would not say (`NOTE_HELD_UNCONFIRMED`: NextPay's -25 and -49, Zibal's amount before its verify,
  Zarinpal's -50, AqayePardakht's -10).

The shop then **holds the payment** (`OnlinePayments::isHeld()`): asked about no
more, the report group's «خطاها» told once, and — while it still waits, pending or failed with its page — its order
neither expiring nor paid another way (`Checkout::pay()` throws `PaymentHeldException`, whose words — `words()` — tell
the customer of a `MoneyBack` hold that the money is on its way back: `MONEY_BACK`, the bot's
`BotText::PayOnlineHeldMoneyBack`, the return page's own heading).

#### What the shop does for every gateway

Everything else is the shop's (`Services\OnlinePayments`, `PaymentService::settleOnline()`):

- **The asks about one payment take turns** — a lock file of 32, picked by the payment's id —, and the payment is read
  afresh at each turn, so `check()` and what the shop does with its answer are one step.
- **The callback address** `/payments/callback/{payment}/{secret}` has a secret of the payment's own. A call there only
  makes the shop ask the gateway, a few times a minute at most for one payment; one past that is answered from the payment
  as it stands.
- **The scheduler** asks about every one not paid yet (`Tasks\OnlinePaymentsTask`) until two hours after its page closed by
  default, since a gateway may take money late; the customer and support may ask at any time.
- A paid one settles its order once and tells the customer once; money the gateway took after its order closed goes to the
  customer's wallet.

A test puts a fake of the gateway's API under the shop's outgoing client, as `Tests\Support\FakeCubePay` and its like do
([Testing](Testing.md#fakes)); `GatewayAnswersLostTest` fails until a new gateway has its line there, for an answer lost,
unreadable or another site's.

#### The customer's return, and the page

A gateway that sends the customer's browser back to that address (Zarinpal, AbanGateway,
AqayePardakht, Variza, Bluepal, NOWPayments, Zibal, NextPay, BitPay.ir, Vandar, PayPing; Rikhtam's on a shop whose
address is `https://`, the only one it takes) gets the browser a page of what came of it (`Controllers\ReturnPage`, the
one page PHP answers, with a policy that runs no script) — by a link or by a form the bank's page posts: any request
that asks for HTML is a browser —; its server calls are answered JSON.

One whose page opens only for a visitor from the
shop's domain (AqayePardakht: Shaparak checks the referrer; Zibal and Vandar check it themselves) answers
`$request->viaShop()` as its page and keeps its own in the invoice's details as `page`: the callback address with
`?go=1` shows the customer a page leading on to it (`ReturnPage::go()`, whose button sends the shop's origin as the
referrer) while it takes money, and what came of it after.

One whose own page opens once (Vandar: its bank's address is
used once) implements `Contracts\SingleUsePage`, a marker: serving the `?go=1` page marks the payment's invoice `led`,
and the order's next payment with the method — a tap in the bot, a keyed checkout sent again — closes that one
(`PaymentService::openOnline()`, `NOTE_REPLACED`) and opens a new page. The closed one is still asked of its gateway a
while — at the open page's pace until its `ask_until` —, which settles money paid on it; a gateway of such pages gives
back what it never confirmed, so the note, worded to hold once the asking ends, says that it is settled if the gateway
confirms it and given back if not. The old `?go=1` then answers `ReturnPage::REPLACED`, a page saying a new one was
opened, in the same words.

#### A method changed since its payment was opened

A payment opened in its gateway's test mode (`GatewayRegistry::openedInTest()`: the invoice's
`sandbox` or `test`) is closed unasked once its method is live (`OnlinePayments::askNow()`,
`PaymentService::NOTE_OPENED_IN_TEST`).

A gateway that may be asked only with the credential a payment was opened under implements `Contracts\CredentialBound` (Zarinpal, Zibal, BitPay.ir): its `open()` keeps a fingerprint of the credential
(`GatewayHttp::fingerprint()`, keyed from `APP_KEY`, the invoice's `credential_print`; `credentialPrint()` makes the one
the method has now, which `GatewayRegistry::credentialPrint()` reads) and `check()` leaves a payment of another
credential unasked, throwing `GatewayUnavailableException`.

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
state (`ShopReports::heldPayment()`, `OLD_CREDENTIAL`); its customer is told nothing unprompted — `hold()`'s `$money` is
false for a failed or cancelled one, and a pending one still waits (`awaitsSupport()`), which brings no notice. A
BitPay.ir payment still pending with ids its returns named is held as below.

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
- **503** («این وب‌هوک الان ثبت نشد؛ کمی بعد دوباره بفرستید.») — signed, but not kept now (`OnlinePayments::hear()`
  answered `null`), said in the log, for the gateway to send it again (NOWPayments does after an error, as many times
  as its dashboard's recurrent notifications say).

`FakeVariza::webhook()` writes and signs one for a test.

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
stays pending, asked again at each late check, and is held once its page closed `ScheduleSettings::reviewHours()` ago.
A payment of the invoice the gateway could not answer about is no money known: `besides` leaves it out. `FakeNowPayments::ipn()` writes
and signs one for a test, as the gateway's documentation's PHP or Node.js example signs it.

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
transaction's id, which only the address it sends the customer back to carries, and it has no lookup by the shop's id),
or is helped by it (PayPing: verify's `paymentRefId`, which its report may name too), implements
`Contracts\NamingReturn`, an `OnlineGateway` with one more method: `named($payment, $params)` reads the return's query
and posted form and answers the word to keep — its first field the gateway's id to ask about —, `null` for a return that
names nothing of the payment's (another payment's id at the gateway). The callback keeps that word on the payment, each
different one apart (`OnlinePayments::heardReturn()`, through `keep()` with `returned`), before it asks, so the shop's
later asks — its task, «بررسی پرداخت», support's — have it too; the newest `OnlinePayments::RETURNS_MOST` (5) are kept,
a newer one taking the oldest one's place — the one dropped asked about once more beside them (`checkBeside()`), counted
in the invoice's `heard_dropped` —, a return to a payment already paid answers paid, and one that comes while the
payment's asks are throttled is kept unasked (`keepReturn()`), the one it drops not asked again. An id nothing will ask
about again — dropped while throttled, not kept (other calls keeping theirs each time), or its gateway out of reach as
it was asked beside the others — is said in the log and to the report group's «خطاها» (`OnlinePayments::unaskedReturn()`,
`ShopReports::unaskedReturn()`: its id at the gateway, the transaction id named, why and where it came from — a return,
support, or kept and dropped for a newer one), three times a payment a day at most on the rate limiter, for support to
give by hand where the gateway takes it.

The return is the customer's browser and anyone may write its address, so the word is never believed: `check()` only asks
the gateway with each word kept and takes an answer only when it names this payment. With none kept, BitPay.ir answers
`waiting(unasked: true)` while the page is open and `closed(unasked: true)` after; PayPing asks its report instead.
Words kept that the gateway still cannot answer about once the review hours have passed hold the payment
(`NOTE_UNFOLLOWED_RETURNS`, `OnlinePayments::close()`) — BitPay.ir's pending payments opened under another key than the
method's now, which its key's fingerprint (`credential_print`) keeps unasked; a failed or cancelled one so is held once
its late hours pass, within `MOVED_HOURS` of that, as above.

One whose return's word support may give by hand implements `Contracts\NamingByHand`, a `NamingReturn` with
`typed($payment, $id)`: the word a return naming `$id` would have kept, `null` for what is no such id (BitPay.ir: the
transaction id its panel shows, «شماره تراکنش»). `GatewayRegistry::namedByHand()` tells such a driver;
`PaymentActions::transaction()` reads the id (Persian digits as Latin), keeps it as a return's word and asks with it —
`POST /payments/{id}/transaction`, offered as `actions.transaction` wherever `check` is, a 503 saying whether the id was
kept (`PaymentsController::GATEWAY_DOWN_KEPT`, or `GATEWAY_DOWN_UNKEPT` when it could not be:
`GatewayUnavailableException::$lost`; for a payment opened under a credential its method no longer has,
`GatewayRegistry::credentialMoved()`, `GATEWAY_MOVED_KEPT` or `GATEWAY_MOVED_UNKEPT`, as `POST …/check` answers
`GATEWAY_MOVED` in place of `GATEWAY_DOWN`), a payment it settles naming who gave it (`settleOnline()`'s reviewer,
logged) —, the panels' «ثبت شماره تراکنش» and the bot's «🔢 ثبت شماره تراکنش».

#### Rialit's payer and address, and Rikhtam

A gateway that takes only a payer with a Telegram account (Rialit, which knows its payers by their Telegram id)
implements `Contracts\TelegramPayer`, a marker with no methods: `GatewayRegistry::lacksPayer()` reads it, the
checkout's method list leaves such a method out for a customer with no Telegram account (one signed in to a website by
SMS), and paying with it anyway is refused before an order is made (**422** on `method_id`). The gateway refuses such a
payment itself too, should one reach it.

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

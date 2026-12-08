[فارسی](fa/Internals-Services.md)

# Internals: services

How the shop's services live on the VPN panels, and the pieces around them: the panel connectors, provisioning and
every later change of a service, grants, renewals and reminders, free test accounts, the automatic removal of what is
done with, the shops of the agent bots, the notices a customer gets, support tickets and reviews. What an owner sees
of them is in [Servers](Servers.md), [Services](Services.md), [Test accounts](Test-Accounts.md),
[Support tickets](Support-Tickets.md) and [Reviews](Reviews.md); how to add a panel connector is in
[Drivers](Drivers.md#a-vpn-panel-connector).

| Module | Holds |
|---|---|
| `app/Modules/Providers` | Servers, the connector contract, the 3X-UI, PasarGuard, HMPanel, Marzban, Rebecca, Remnawave, NX-Panel, Hiddify Manager, S-UI and Guard connectors, «پنل سفارشی» (the owner's recipe), panel health |
| `app/Modules/Subscriptions` | Services, provisioning, the operations, grants, renewals, extras, reminders, free test accounts, the automatic removal, the sync |
| `app/Modules/Bots` | The bots, `CurrentBot` and the shop scope |
| `app/Modules/Notifications` | Every notice a customer gets, kept for their website and sent by Telegram or email |
| `app/Modules/Support` | Support tickets and their pictures |
| `app/Modules/Reviews` | Customers' reviews and their moderation |

Open first: `Subscriptions/Services/ProvisioningService.php`, `Subscriptions/Services/ServiceTerms.php`,
`Providers/Contracts/ProviderInterface.php`, `Bots/CurrentBot.php` and `Notifications/Services/CustomerNotifier.php`.

## Servers and connectors

A **server** (`Providers\Models\Server`) is one panel installation. Servers belong to the installation, not to a shop:
every bot sells on them, and a server's services are every shop's (`Server::subscriptions()` drops the shop scope).

A **connector** is a driver of the kernel ([Drivers](Drivers.md)): `Contracts\PanelDriver` describes itself (its card
and the form of a server's connection) and builds a client, `Contracts\ProviderInterface`, for one server. The contract
is panel-agnostic on purpose: clients go in as a `ClientSpec` and come out as a `ClientInfo`, a term is an `Expiry`
(never, a fixed deadline, or a term counted from the first connection), inbounds are `InboundInfo` with an opaque key
only the connector understands. What a panel cannot answer is a `null` on the DTO or an
`UnsupportedOperationException`; the generic code branches only on `Capabilities` (inbounds, link rotation, an IP
limit the panel enforces, configs, fixed packages, days a package panel adds, a username and password —
[on a panel that sells packages](#on-a-panel-that-sells-packages)).

- **3X-UI** (`Drivers/ThreeXui`, v3+): `ThreeXuiClient` (token, or a cookie session behind the panel's CSRF guard with a
  TOTP code) → `ThreeXuiApi` (one method per endpoint, held to the panel's own OpenAPI file by `ThreeXuiContractTest`)
  → `ThreeXuiProvider`. A term from the first connection is a negative `expiryTime`.
- **PasarGuard** (`Drivers/PasarGuard`, 3.1+): `PasarGuardClient` (API key, or a password traded for a kept token) →
  `PasarGuardProvider`. Its groups are the shop's inbounds (their simple list for a role that may read only that); a
  term from the first connection is "on hold"; it has no IP limit; users are made exempt from the panel's own
  auto-delete and every update sets no traffic reset; only "Permission denied" to a key is a missing scope, its other
  refusals carry hints in its own words, and an admin with all access blocked puts the server out of use.
- **HMPanel** (`Drivers/HmPanel`, 2.5+): `HmPanelClient` (its `hmp_…` API key, the one way in) → `HmPanelProvider`. The
  inbounds of the 3x-ui panels beneath it, one panel a client; clients found by name through lookup, then called by
  HMPanel's id; 3x-ui's term and IP limit passed on; no status, no rotation; a key's calls per minute kept few.
- **Marzban** (`Drivers/Marzban`, 0.8+): `MarzbanClient` (an admin's login traded for a bearer token, kept across
  requests by `MarzbanTokens`) → `MarzbanProvider`. The Xray config's inbounds by tag; a term from the first connection
  is "on hold"; every update reads the user and sends its next plan back, and a traffic reset puts its status back; no
  IP limit; rotation by revoking the subscription; a link claimed is asked of the panel's own subscription route; a
  non-sudo admin's server is read client by client (`listClients()` unsupported); users are made exempt from the
  panel's own auto-delete, every update sets no traffic reset, and a user no admin owns is switched off before it is
  deleted (Marzban 0.8.2–0.8.4 fails such a delete before taking it off Xray). Marzban and PasarGuard cannot clear an
  on-hold duration through their APIs: Marzban's connector overwrites one a replaced term left with `-1`, which Marzban
  reads as none; a switched-off client without a deadline that carries one reads as waiting, as the panels read it, and
  PasarGuard's connector puts back active one it put on hold that is not waiting.
- **Rebecca** (`Drivers/Rebecca`, 1.0+): `RebeccaClient` (an admin's `rk_…` API key, the one way in) →
  `RebeccaProvider`. Its services are the shop's inbounds, one a client (a sale naming two is refused before it is
  sent); a term from the first connection is "on hold", cleared when replaced; every update reads the user and sends
  one `PUT` of what it sets, `expire` only to set or take off a deadline; the IP limit is held, but its user list
  leaves it out, so a client whose term may wait is read on its own and an import reads each listed client again;
  rotation by revoking the subscription; a link claimed (a token, or a VLESS or VMess id) is asked of the panel's own
  subscription route; a standard or reseller admin's server is read client by client (`listClients()` unsupported).
- **Remnawave** (`Drivers/Remnawave`, 2.1+): `RemnawaveClient` (an API token made in the panel, the one way in; the
  forwarded headers an HTTPS proxy would add, on a plain http address on the shop's host or its private network; an
  auth portal's gate key as `X-Api-Key`) →
  `RemnawaveProvider`. Its internal squads are the shop's inbounds, several a client; a user is read by username, then
  addressed by its uuid (2.x) or id (3.x); no term from the first connection — one starts at the sale —, "never" a
  deadline in 2099; every update sets no traffic reset and keeps the squads; the device limit is its HWID device
  limit; rotation by revoking the subscription; a link claimed is asked as a short id, or its config's credentials
  matched against the listing; no CPU load in its status.
- **NX-Panel** (`Drivers/NxPanel`, 0.1.0+): `NxPanelClient` (an API token made in the panel, the one way in, under
  `/api/v1` at the address with its secret path) → `NxPanelProvider`. The token's scopes are checked at the connection
  test, and the panel's version when the token may read it; its templates are the shop's inbounds, several a client,
  named as a user is made; a user is found by name, then called by NX-Panel's id; a term is a deadline or a length from
  the first connection, re-armed with `activatedAt` 0; the IP limit is held; "enabled" is anything but a person's off
  (the panel's own switch-offs for time or traffic are not read as one); rotation is a new subscription id, held to the
  link the panel answers (else put back and refused), then new credentials; a token's 120 calls a minute and the free
  tier's cap of users are refusals with their hints.
- **Hiddify Manager** (`Drivers/Hiddify`, 10.50+): `HiddifyClient` (an admin's UUID as `Hiddify-API-Key`, the one way
  in, under the admin path; a User-Agent of its own, since Hiddify refuses a bot's) → `HiddifyProvider`, with
  `HiddifyTerm` (whole days on the panel's calendar, in the server's `panel_timezone`, a deadline rounded up to its
  day) and `HiddifyKeys` (a new link's UUID, WireGuard and SSH keys, minted with sodium). No inbounds (a server is
  sold whole) and no IP limit; a client is made under a fresh random UUID every time, and only while no user has its
  name (Hiddify takes any number by one: one that has it is refused as a name taken), a client by its name the oldest
  of that name, one made by hand found so too; unlimited is Hiddify's 1,000,000 GiB cap; the link is the panel's client path, read off
  the panel, or the server's prefix — without either the server serves no links; delete is the panel's soft delete
  from 13.
- **S-UI** (`Drivers/Sui`, 1.6.8+): `SuiClient` (an API token in the `Token` header, or an admin's login on the
  panel's session API, under its web base path) → `SuiProvider`, with `SuiConfig` (the 15 credential sets the shop
  makes for each client) and `SuiName` (a client's S-UI name: the shop's name and a secret tail, which is its link).
  Its inbounds by id; no IP limit; every change a read-modify-write of the client's whole row, read back after; a term
  from the first connection in whole days; rotation is a new tail, new credentials and its sessions closed; a traffic
  reset is the client's own, never S-UI's global one.
- **Guard** (`Drivers/Guard`, the new Guard, not GuardCore): its client (an admin's API key as `X-API-Key`, or the
  admin's login, what it gives kept across requests by `MarzbanTokens`) → `GuardProvider`. The panel owner's account or
  a seller's, a seller's seeing only its own users and the services assigned to it; its services are the shop's
  inbounds, several a client; a client is a subscription found by its exact username, lower case alone (a typed name is
  lowered), two by one name failing the call without marking the server down; a name refused as taken gives way to the
  next; a term from the first connection is its on hold; no IP limit and no status; rotation revokes the
  access key, so a new link; usage is the total less what resets wiped, presence the last time seen within two
  minutes.
- **«پنل سفارشی»** (`Drivers/Custom`): the owner's recipe of a panel's HTTP API — `CustomClient` (each request written
  from the recipe and sent to the panel's address alone, signed in as it says) → `CustomProvider`, which reads a user
  with get before every change, and back after a create, an update or a rotation. Each server can do what its recipe says (`ShapedPerServer`),
  sold whole — or, for a recipe that sells packages, by its packages: its catalogue is its inbounds (each
  `InboundInfo::$package`, a `DTO\PackageTerms`) and `CustomProvider` is a `Contracts\PackagePanel` —, a username and
  password where the recipe reads them or makes the password (`ClientInfo::$credentials`), the shop's credit where it
  reads it (`balance()`), and sells only with the pass of a full test run for its recipe, address and delivery
  ([Drivers](Drivers.md#a-vpn-panel-connector), [Custom panel](Custom-Panel.md), [Internals: panels](Internals-Panels.md)).
- **Shared** (`Providers/Support`): `PanelConnection` and `PanelCredentials` (the fields every connector's form shares,
  and how a stored server reads them back), `PanelHttp` (the one request shape — the connection's TLS rule and
  timeouts, redirects never followed, an answer past 64 MiB (`ANSWER_MOST`) never read but refused,
  `ResponseTooLargeException` — and the readings of an answer that is not the API; `anonymous()` reads a
  panel's subscription route as a customer's app would), `Raw` (defensive readers for loosely typed panel JSON, its
  moments and seconds among them), `SubscriptionPath` (which folders of a link are the panel's subscription path, so a
  link pasted in is matched to its client).

**A server's SOCKS5 proxy** (`servers.proxy_*`, its password encrypted) is a request option of its panel's requests
alone: `PanelConnection::requestOptions()` adds `proxy => socks5h://[user:password@]host:port` (the login URL-encoded,
the panel's name looked up by the proxy) and `PanelHttp::send()` merges it into each request — never into the shop's
Guzzle client or its transport, which Telegram, mail, the captchas, OIDC and the update check share. A transport
failure of a proxied request is classified with that in mind (`ConnectionFailure::of($message, proxied: true)`):
cURL's 5 and 97, a name not found (6: cURL looks a SOCKS proxy's name up as its host) or a connection that could not be
made (7, a timeout while connecting) — cURL connects to nothing but the proxy —, are `ConnectionFailure::Proxy`, said
as the proxy's and counted as a panel out of reach (`ProviderException::unavailable()`, the backoff); a timeout once
connected, or the panel's certificate, stay the panel's. `ConnectionException::tidy()` takes every address out of
cURL's words, a proxy's with its login, and `Core\Logging\Redact` takes any address's login out of a log line. The proxy
is part of the server's connection fingerprint, so a changed proxy gets a fresh client. `PanelConnection::of()` takes a
whole row — a row without the proxy's columns would reach the panel straight —; what needs only the panel's address and
its links' prefix reads them with `addresses()` from `base_url` and `meta` alone.

`ProviderRegistry::forServer()` reuses a server's client for five minutes while its connection is unchanged, so one
sign-in serves many calls; a 3X-UI session or a PasarGuard token is not renewed per call (PasarGuard notifies its admins
of every sign-in). A Marzban token outlives even that: `MarzbanTokens` keeps it encrypted in `storage/cache/panel-tokens`
until shortly before it ends, for that server, its way in and its login alone, so every PHP request — the bot's steps,
a sync, an import — does not sign in afresh (Marzban, too, tells its admins of each sign-in); it keeps what a Guard
panel's password sign-in gave the same way — the admin's API key for a day, or a token until shortly before it ends.
So does the user path a
Hiddify panel tells for its links (`HiddifyPaths`, a day, for that server, address and key; a connection test asks
again), which the panel tells in an answer that carries every user — one that did not come in time is kept five
minutes, the path told before served meanwhile (within a week past its day), else none. A server not stored yet —
a probe of the add-server form — gets a client of its own.

`ServerService` is everything the owner does with a server: one form for every connector (the server's own fields around
the connector's form, checked as one, every refusal at once), the probe (each question asked on its own once the
connection is good, so one flaky endpoint loses only its answer; and what the tested server's panel can do, its
`capabilities` — `ProviderRegistry::capabilities()` on a copy of the draft holding the links' answer the probe just got,
on a failed connection too), the inbound copy, and the presentation without
secrets. **A kept secret is bound to the panel's way in** (`PanelConnection::bound()`): the panel's origin (scheme,
host, port), the proxy's host and port, and the TLS check. When one of them changes, the secret is never sent the new
way and must be typed again — the save is refused in words starting `PanelConnection::MOVED` («آدرس پنل، پراکسی یا
بررسی گواهی TLS عوض شده است؛ …»); a proxy switched off sends it straight to the panel it was given for, and asks
nothing.

### Failures and health

Every connector failure is a typed `ProviderException`: `ConnectionException` (cURL's words with any address scrubbed,
since a panel's path can be its secret), `AuthenticationException`, `UnexpectedResponseException` (a wrong base path, a
redirect, a web page), `NotFoundException` (a client the panel does not have — never a route it does not have), and a
`PanelApiException` per connector for "the panel said no". The fixable ones carry a `hint` in the panel's own terms.

`ProviderErrorPresenter` words a failure **for two audiences**: the owner, who runs the servers, gets the diagnosis
(`describe()`, `explain()`); anyone else — an agent, a website admin, an agent's report group — gets `summary()`, a word
that names nothing of the panel. The caller decides by who reads it (`SubscriptionActions::panelWords()`, a failed
order's `notes` versus `diagnosis`).

`ServerHealth` records every contact (`last_checked_at`, `last_error`). A failure that means the panel cannot be worked
with at all (`ProviderException::unavailable()`) puts the server in **backoff** for ten minutes
(`Server::isBackingOff()`): the sync, grants, renewal periods and automatic renewals skip it and a customer's screen is
told the service could not be read — every try would cost a connect timeout, and under `bot:poll` the bot waits it out.
The owner's own buttons, sales and deliveries never wait. A panel that stops or starts answering is reported to the
main bot's report group once, by a compare-and-swap on the row in the same transaction as the report.

`ServerReadiness::problem()` is the one word on whether a server can take a new client: connector installed, nothing
against it from a connector shaped per server (`ShapedPerServer::problemOf()`), switched on, able to hand over what
it delivers (`Server::delivery()`), room left. A delivery with the link (`Delivery::link()`) needs a panel known to
serve links — a server never checked is not sellable, the customer would get no link —, its reason ending with
`noLinks()`, the connector's words and, where the connector gives configs, that the server may deliver them instead;
a delivery with configs (`Delivery::configs()`) needs `ProviderRegistry::capabilities($server)->configs`
(`ServerReadiness::NO_CONFIGS` otherwise). A server delivering configs alone is never held to the link's gates.

## Provisioning and the panel as the truth

A **service** (`Subscriptions\Models\Subscription`) is one client on a panel, with its subscription link
(`subscription_url`, nullable: a panel may serve none to a server delivering configs alone), its config links as
last read (`configs`, a JSON list; null until read) and the username and password its customer signs in with
(`credentials`, encrypted; null until read). What the customer is handed follows its server's «تحویل سرویس»
([what a service hands over](#what-a-service-hands-over)). The panel is the truth: `ProvisioningService` maps every
answer onto the row through one function (`values()` → `mirror()`), stamped
with when the panel was asked (`last_synced_at`), and works out the status from the result — a service whose time or
traffic ran out ends, one the panel extended runs again; support's switch and a deleted row stay. With the status it
keeps when the service ended (`ended_at`, `endedAt()`), on every read and every change: null while it runs, so a
renewal or an extension clears it; once ended, the deadline it passed, else the moment the panel said its traffic was
used up or its client gone — an end already kept stays; support's switch leaves it as it was. The automatic removal
counts from it ([below](#the-automatic-removal)).

**The term starts at the first connection**: a new client gets `Expiry::afterFirstUse()`, and `expires_at`
stays null until the panel starts the clock (`Subscription::awaitsFirstUse()`). A term is counted in hours everywhere
(`duration_hours`), so hourly plans and daily ones share every rule; days given (a grant, an extension, extra time) are
turned into hours in `ServiceTerms`. The APIs also say `duration_days`, rounded up, for older clients.

**No term ends past the last day the shop keeps** (`LocalTime::LAST_DAY`, 17 January 2038 («۲۸ دی ۱۴۱۶»): the database's
`TIMESTAMP` columns end two days later — [Database](Database.md#time-and-the-2038-bound)). What lengthens a service — a
purchase (`ServiceTerms::newTerm()`), a renewal, a grant, extra time — is refused with `TermTooLongException` when it
would end it later, before anything is charged or sent to a panel; a term still waiting for the first connection is
judged as if it began now. `ServiceTerms::daysLeft()` is the most whole days a service may still be given (null for one
that never ends): extra time is offered up to it, and a grant or a prize of more days passes the service by. A deadline
a panel reports past that day — a long term first connected late, a client extended on its panel by hand — is kept as
the last moment (`LocalTime::last()`) when `mirror()` copies it, and the shop gives that service no more time.

Three rules keep concurrent work safe — keep them in any change here:

1. **A change holds the service.** Renew, grant, extra, the next period, rotate, switch, move and delete run inside
   `holding()`: a `Core\Database\Lease` on the row, as long as one panel call may take (`holdSeconds()`: the server's
   timeout × the requests one call makes, plus a margin), renewed before every call (`held()`). A second change waits a
   few seconds, then is refused with `ServiceBusyException` (409), which always means nothing was done.
2. **A read only writes over what it read.** The sync and `inspect()` write through `apply()`: only if the row still has
   the same server, client and status, nobody holds it, and its copy is not fresher than this answer. So a list read
   before a renewal never puts older numbers back, and never marks deleted a service that moved meanwhile.
3. **What the panel took is always recorded.** A change that lost its lease after the panel accepted it (it stalled
   past its time) still writes the answer by the row's key and logs it (`record()`): undoing or retrying would apply
   it twice. A change whose answer never came, or whose read-back failed (`ProviderException::mayHaveBeenDone()`,
   below), has the panel asked: a client there just as it was sent — its quota, term, switch (or off though sent on,
   used up by its own numbers: a panel switches such a client off by itself) and, where the panel keeps one, device
   limit (`took()`) — took it, and that answer is recorded (`update()`). A term may come back as a panel
   words it (`tookTerm()`, Remnawave's): one from the first connection as a deadline that far from a moment while the
   call was out, a deadline gone by as the soonest the panel takes or as the one it had; from a panel that keeps a
   waiting term in whole days (`Capabilities::$wholeDayTerms`: S-UI, and Hiddify), that term rounded up to its days —
   still waiting, up to a day longer; started while the call was out, a deadline that many days from a moment while it
   was out —; and from one that keeps deadlines in whole days too (`Capabilities::$wholeDays`: Hiddify), a deadline
   less than a day later than the one sent (a whole day later is what a one-day take-back that never landed leaves),
   and a started term up to a day later still (its days counted from its first connection's day) — a deadline within
   `TERM_SLACK` (5 minutes) for the panel's clock. So a retry never adds the same
   renewal, extra or grant on top of what the panel has, nor does a refund take it back twice. A panel that cannot be
   asked, or has the client otherwise, leaves the failure as it came. A move that loses its lease before deleting the
   old client takes the new one back.

The arithmetic of what a service gets is `ServiceTerms`: pure functions of the row and the plan — `renewal()`,
`grant()`, `extra()`, `nextPeriod()`, and `preview()` for a checkout — with no panel and no database, so every rule is
unit-tested in one place. `ProvisioningService::applyTerms()` sends them and records the answer with what the change
decides itself (`ServiceTerms::columns()`: the term and the queued period; a renewal adds its plan and IP limit). Each
change says whether the client ends up switched on (`ClientSpec::$enabled`): a renewal and an extra switch it on (the
service runs again; a service support switched off refuses both, `CustomerExtras::NOT_RUNNING` —
`RenewalUnavailableException`, `ExtraUnavailableException`: the order fails —, for support to retry once it is on or
refund), a grant unless support switched the service off, and the next period and a relabel leave it
as the panel had it; so does a refund's take-back — but a client the panel switched off by itself as it ran out
(`usedUp()`) is switched on again when what is given back runs it again (`onAfter()`) — no change but `setEnabled()`
ever undoes support's switch.

`provision()` makes **one client on every inbound** of the plan entry, so the customer has one link for all of them,
named by `ClientNaming` (below). A panel that answers without a link where the server hands one over, one that gives
no configs where it hands those over (`madeConfigs()`), or a transaction that fails after the panel call, takes the
client back off the panel. A create that may have been done though no answer came, or whose read of the new
client failed (`ProviderException::mayHaveBeenDone()`, below), has the panel asked at once (`makeOn()`, as a move's is):
a client by that name with the quota asked, switched as asked and nothing used is the one made, and the service is
delivered on it — a retry would draw the pattern's next name and leave that one behind; one made but not switched as
asked is taken back; a panel that cannot say leaves the delivery failed and a warning in the log to look for it.

### What a service hands over

`Server::delivery()` (`Providers\Enums\Delivery`, the server form's «تحویل سرویس», kept in `meta.delivery`) says what a
customer gets: `Subscription` the link — every server that says nothing —, `Configs` the client's config links alone,
`Both`, `Credentials` the username and password alone, `SubscriptionCredentials` the link and them; `link()`,
`configs()` and `credentials()` say which parts (explicit matches: a new case must be placed in each).
`Subscription::deliverable()` is the one answer to what the customer is handed now (`Subscriptions\DTO\Deliverable`):
`link` while the delivery has one and the row knows it, `configs` while the delivery has them — null when never read,
`[]` when the panel gave none —, `credentials` while the delivery has them and some were read, none for a deleted
service. The bot's deliveries and buttons, the Store's `StoreSubscription` (`link`, `configs`, `credentials`,
`delivery`) and its QR cards all read it, so a server switched to another delivery changes what every service on it
shows at once.

The username and password (`Providers\DTO\Credentials`, `ClientInfo::$credentials`) are kept in one place,
`Services\ServiceCredentials::keep()`, on every answer a change records (`record()`, a sale's `create()`, an adoption)
and every read written (`apply()`: the sync, `inspect()`, support's sync): a half read as null or blank keeps the one
kept — a panel that never shows a password keeps the one the shop made and sent (`{{secret}}`, which the custom
connector hands back in that call's answer) —, a read of none (another connector, a client gone) leaves what is kept,
and an unchanged read writes nothing (each encryption is a new ciphertext); it writes the column alone by the row's
key, never logs. `Subscription::credentials()` decrypts it (`Core\Database\Casts\Encrypted`, no object caching), and
the model hides it from its arrays. Only a connector whose `Capabilities::$credentials` says so may serve such a server:
`ServerService::delivered()` refuses the form (`NO_CREDENTIALS`), `ServerReadiness` refuses a server saved before its
recipe lost them. A sale whose client comes back without them is taken back (`ProvisioningService::NO_CREDENTIALS`), as
is a move's on such a target; a move writes `credentials` null first, the previous panel's never kept. Staff rows
(`SubscriptionDirectory::credentials()`) show what is kept, a gone service's too; customers see them only through
`deliverable()`; notices the website keeps, emails and report-group posts carry none (the bot's own wording,
[Internals: the Telegram bot](Internals-Telegram-Bot.md)).

Configs are read in one place, `Services\ServiceConfigs`:

- `required(Server, name)` — the configs a delivery hands over now, the panel's failure thrown (the server's health
  recorded as for any contact): a new client (`create()` through `madeConfigs()`, which answers the list or the panel's
  exception: on a server delivering configs alone a failure or an empty list takes the client back with `NO_CONFIGS`,
  the panel's exception carried as the `NoServerAvailableException`'s previous one, which `OrderService` words into the
  order's diagnosis after the reason (`ProviderErrorPresenter::describe()`); a `Both` server keeps `configs` null and
  delivers the link, passing `$complete` its `ProvisioningService::NO_CONFIGS_YET` line with the panel's reason, which
  a sale's `OrderService::fulfilled()` keeps as the delivered order's diagnosis),
  a move's target (the same, as `MoveException::targetServer()` carrying the panel's failure, worded for its reader —
  one out of reach holds a batch move (`ServerMigrations`) —; a `Both` target takes the service without them; a service
  moved switched off has none read until it runs), a new link (`rotateLink()`: its lease renewed before the read; a
  failure, or a server delivering none now, leaves `configs` null — the old ones died with the credentials —, and the
  rotation stands).
- `refresh(Subscription)` — the configs read again while that is due: the server delivers them, its connector gives them
  (`capabilities($server)->configs`), its panel is not backing off, and the service is Active (a panel may give an ended
  or switched-off client notice configs). They are kept only while the row is still the one the read started from — its
  `updated_at` as the database has it before the panel is asked, the same client on the same server, still Active, and
  held by no change (`Lease::whereFree()`) —, so a rotation or a move that wrote its own meanwhile wins; they are
  written as the model's cast writes the column; a failure is logged and the row's stay. Called by the customer's live
  look (`look()`: the bot's service screen, the Store's refresh), support's sync (`SubscriptionActions::sync()`), a
  claim (`ServiceClaims`), and the bot's «📄 کانفیگ‌ها» when none are kept — never by `SyncSubscriptionsTask`, which
  would ask every panel for every client.

A delivery without the link never asks `servesSubscriptions()` and keeps whatever link the panel gave, none included;
`mirror()` keeps the row's link when an answer carries none. A claim (`ClaimRefusal::NoLink`) and an import
(`ProblemReason::NoLink`) refuse a client without a link only where the server hands one over.

### On a panel that sells packages

`ProviderRegistry::sellsPackages($server)` (= `capabilities($server)->packages`) is the one question every surface asks;
such a provider is a `Contracts\PackagePanel`. Its inbounds are its packages: `ServerService::storeInbounds()` writes
each `InboundInfo::$package` into `server_inbounds.package_*` (`ServerInbound::packageTerms()` reads them back).

- **Plans** (`PlanService::validateServers()`): an entry on such a server is exactly one package (never `all_inbounds`),
  enabled and selectable, whose terms `ServerSelector::matches()` the plan's — traffic compared as a plan keeps it, at
  hundredths of a gigabyte (`round(bytes / GiB, 2)` on both sides: 500 MB pairs with 0.49 GB), hours = days × 24, the
  same devices —, judged only once the plan's own numbers pass. `ServerSelector::offered()` → `packageOf()` answers the
  package or the reason (`PACKAGE_ONE`, `PACKAGE_GONE`, `PACKAGE_UNSELECTED`, `PACKAGE_MISMATCH`); a server sold whole
  (`wholeServer()`, `builtOn()`) is `PACKAGES_ONLY`, and `moveTarget()` refuses it (`NO_MOVE_TO_PACKAGES`).
- **A sale** (`provision()` → `makeOn()`) makes the client with the entry's one key; the provider ignores the spec's
  terms. A create whose answer was lost looks the client up by name: there and switched as asked is the one made,
  whatever its numbers; a panel that cannot say fails with `NoServerAvailableException(PACKAGE_MAYBE_BOUGHT)`, never a
  second create.
- **A renewal** (`renew()` → `renewPackage()`) takes the package of the order's plan on the service's server
  (`ServerSelector::package()`: the plan's entry there, still on the panel and still the plan's, selectable or not —
  else `NoServerAvailableException`, `NO_PACKAGE` for a plan with no entry there; an order with no plan,
  `PACKAGE_NO_PLAN`), reads the client first, then `PackagePanel::renewClient()` once. The row takes what the panel
  answers through `record()`, compared with nothing; `ServiceTerms::packageRenewal()` gives a service that had ended
  the package's term counted back from the panel's deadline, and nothing is queued (`period_ends_at`, `next_period_*`).
  The order keeps `delivered_bytes`, `delivered_hours` and `gave_plan` for a prorated delete's refund; `given_*`,
  `reset_*` and `used_before_bytes` stay null.
- **Days** — a grant's, support's extension, extra time — go through `packageDays()` → `PackagePanel::addDays()`,
  refused before the panel is asked without `Capabilities::$addDays` (`UnsupportedOperationException`) or past
  `ServiceTerms::daysLeft()`. Traffic on top is `UnsupportedOperationException`; `applyTerms()` never resets such a
  panel's counters, and `took()` compares the switch alone.
- **Purchases are never resent.** `bought()` runs each under the service's hold; a failure that
  `mayHaveBeenDone()` is logged and thrown as the caller's refusal with `PACKAGE_MAYBE_BOUGHT` — a renewal's
  `RenewalUnavailableException`, an extra's `ExtraUnavailableException`, so `OrderService` fails the order for support
  with that diagnosis —, or as it came for a grant, which counts it failed (`Grants::failure()` words it so) and
  support's extension, which `SubscriptionActions::extend()` turns into a 502 saying it.
- **The doors** — `CustomerRenewal` (`plansFor()`, `pickable()`, `onSale()`, `preview()`: no plan whose
  `ServerSelector::renewalProblem()` speaks, nothing built (`buildable()`), `ServiceTerms::packagePreview()` and one
  method), `AutoRenewal` (`renews()`, `renew()`: logs and buys nothing), `CustomerExtras::refusal()`
  (`PACKAGE_TRAFFIC`, `PACKAGE_DEVICES`, `PACKAGE_TIME` without add days), `SubscriptionActions` (`allowed()`,
  `allow()`, `fits()`, `move()`: `PACKAGE_MOVE_FROM`, `PACKAGE_MOVE_TO`, `PACKAGE_TRAFFIC`, `PACKAGE_DAYS`,
  `PACKAGE_EXTEND`), `Grants::takes()`, `ServerMigrations::packages()`, `TestServers::PACKAGE`,
  `CustomServices::PACKAGE` (and `Catalog\Forms\BuilderServers` in its settings), `Imports\Choices::check()` and
  `ServiceWriter::PACKAGE`, `RefundedDeliveries::PACKAGE` (`refusal()`, which `PaymentActions::allowed()` asks for the
  refund button), and `Rewards::takes()`.
- **The shop's credit** (`Services\PanelBalances`): `SyncSubscriptionsTask` reads every «پنل سفارشی» server's
  `balance()` after its sync (services or not) into `meta.panel_balance` `{available, blocked, read_at}` under the
  row's lock — a failed read keeps the last, a recipe without the request drops it —; `ServerReadiness` refuses a
  blocked one (`BLOCKED`), `ServerService::update()` keeps it across a save, and `ProviderRegistry::fingerprint()`
  leaves it out, so its writes never cost a new sign-in.

### Client names

`ClientNaming` names a client by the shop's pattern (`ClientNameSettings`, the `client_names` group: `pattern()`,
`testPattern()`; `DTO\ClientNamePattern` holds the variables — one list for the setting's check (`problem()`: `{n}` or
`{random}`, or `{seq}` beside `{username}`, `{tg_id}` or `{user_id}`, so no two services are named alike), the naming
and the panels' hint, `BotSettingsResponse.name_variables` from `variables()`, each with a sample customer's `example`
the panel's example name is drawn from). `render()` takes a closure per variable and calls only those the pattern
holds, so a counter moves only for a pattern that uses it; each closure is worked out once per name, so a name over
`NAME_MAX` (64) is rendered again with its username shortened — never the part that tells names apart — and cut there
at worst. The counters are `sequences` rows: `{seq}` is `clients.user.<user id>` for a customer with a username
and `clients.anonymous` for every one without (the keys every shop's names had before the pattern, so the defaults
`{username}_{seq}` and `test_{username}_{seq}` go on where they were), `{n}` `clients.shop.<bot id>`; `{random}` is
`ReadableCode` lowercased, `{date}` `ClientNamePattern::date()` (`ymd` on the shop's clock). A name any bot's service
on that server carries is skipped for the next, `TRIES` (100) times at most, then `NoServerAvailableException` — a
delivery failure saying to check the pattern. `nameOn()` keeps a moving service's name unless taken on the target, or
one the target's panel would refuse (a name a client claimed by its link came with), then names it as `next()` would
(a test's by the test pattern) — and a client made by hand on the target under it is met as below (`named()`).

**The panel's own rule.** Every name is one the server's panel takes: its connector says what that is
(`Capabilities::$names`, a `Providers\DTO\ClientNameRule` — any name by default; PasarGuard's 3 to 128 letters, digits
and `_ - . @`, never two of those side by side). The shop's own names — the pattern's, a random one — are
`fit()` to it (characters it does not take dropped, a run of separators cut to its first, cut to its longest, too short
padded with leading zeros: `{n}` → `001`), and `render()` shortens a username to its longest when that is under
`NAME_MAX`. A typed name it would refuse is refused at the checkout under `client_name` (`PANEL_LENGTH`, `PANEL_RUNS`,
`PANEL_REFUSES`), and an order's name it would refuse — asked for on another server — gives way to the pattern.

A buyer's own name is one domain rule for every door — the bot's checkout (`CheckoutScreen`, `ClientNameHandler`), the
Store API's `POST /orders` (`CustomerCheckout::clientName()`) and the custom builder: `requested(ClientNameMode,
?typed, Server, ?seed)` is null for the pattern, a random name free on the server, or the typed one (trimmed, its
Persian digits read as Latin, then `[A-Za-z0-9_-]{3,32}`, free there), each way refused on `name_mode` while
`ClientNameSettings::modes()` does not offer it, a typed name on `client_name`. The order keeps it (`orders.client_name`, part of the order's shape: the same
purchase with another name is another order, and an Idempotency-Key's request must name the same —
`OrderService::same()` compares each shape column as the database keeps it, as `open()` finds an order by it). So the
website's random name is worked out from the customer and the key (the seed: two requests sent with one key at once
ask the same name), and a request made again with its key asks what its order was made with, judged no more.
`provision()` asks `forPurchase()`: the order's name while the panel takes it, no service on the server carries it and
the panel — one `findClient()` through `onPanel()`, asked only for an order with a name — has no client by it (one made
by hand); else the pattern's. The shop knows only the names of the services it keeps, so `ProvisioningService::named()`
makes every new client — a purchase's, a test's, a moved service's on its target — and, whenever the panel refuses its
name with a 409 (its "already exists", taken without a look: PasarGuard 5 hides another admin's user from an admin
limited to its own), or refuses it otherwise (`PanelApiException`) and has a client by it (one `findClient()`, asked
only then — `taken()`; a refusal to show it counts when it means another admin's user,
`PanelApiException::hidesAnothersClient()`, while one for a permission the admin lacks fails the call) — made there by
hand with the pattern's next name or the moved service's own, or another order's asking the same name delivered at the
same moment —, tries the pattern's next (`next()`, a test's by the test pattern, each name drawn once), `NAME_TRIES` (10) names in
all; a refusal for another reason fails the delivery (or the move) as it came. The bot keeps a name per checkout in
the chat's session (`_client_name`, as a discount code is kept), and `requestedName()` hands it to the order while its
way is still offered.

## Operations from the screens

`SubscriptionActions` is the subscriptions screen's operations, for both panels and the website's admins: sync, extend,
switch off and on, move, delete. `allowed()` says what the state allows; the same rules then refuse a request made
anyway, worded by the state found. Who asks matters:

- a panel failure is worded for the reader (the owner the diagnosis, anyone else the summary);
- **leaving a client on its panel** (a delete or move that does not contact an unreachable panel) is the owner's call
  in the main shop; anyone else may do it only while that panel is in backoff — a client left on a working panel would
  be a second service nobody paid for (a move's is written down and removed once that panel answers, below);
- panel work asked from an agent's shop or by the website's admins is rate-limited per shop (60 a minute), so no
  shop's batch floods a panel every shop depends on; the owner in the main shop is not limited;
- traffic added to an agent's customer's service comes out of the agent's pool (`TrafficPool::extending()`);
- a shop admin never changes their own service;
- days given to one service (`extend()`, «افزایش زمان و حجم») that would end it past the last day the shop keeps are
  refused under `days` ([above](#provisioning-and-the-panel-as-the-truth)).

**A delete waits for the service's orders.** `delete()` is refused (422 on `status`, `OPEN_ORDER`, naming the order)
while an order of the service is not finished with (`Order::OPEN`: unpaid, being delivered, or failed and waiting for
support): it would have no service left to deliver to. It asks under the service's row lock — the lock an order for it
is opened under (`OrderService::holding()`) — before the panel is touched, and again as `ProvisioningService::remove()`
removes the row under the same lock: an order opened while the panel deleted the client keeps the row (marked deleted,
its client gone) and the refusal names it. The panels' `actions.delete` is false while such an order is open. A
refund's removal of a purchase's service asks the same of the service's other orders
([Internals: commerce](Internals-Commerce.md#payments)).

A move creates the new client first and deletes the old one second, so a failure at any step leaves the service where
it was (`MoveException` names the step; `errors.previous` is the screen's cue to offer leaving the old panel out). The
target's delivery decides what the new client must give before the old one goes — its link, its configs
(`ServiceConfigs::required()`), or both —, and the moved row takes the target's link and configs. A
call that may have been done though no answer came (`ProviderException::mayHaveBeenDone()`: a timeout or a cut
connection once the request was on its way — `ConnectionFailure::beforeRequest()` false —, an HTTP 5xx page something
in front of the panel answered for it, `UnexpectedResponseException`, or any failure of the read after a write the
panel took, marked by the connector with `afterWrite()`; never the panel's own refusal) is asked about on its panel
before anything is undone: the old client's delete — gone, the move stands; still there, the new client is
taken back; no answer, the move stands and the old client is left behind (taking the new one back could leave the
customer with neither) —, and the new client's create (`makeOn()`: a client by that name with the quota asked and
nothing used is the one made, and kept, so the next name never makes a second; no answer, it is left behind).
Every client a move leaves on a panel — the old one it did not delete (the previous panel left out, or silent), a new
one the target did not say it made or would not take back — is written to `migration_leftovers` (`leave()`; the old one
in the transaction that points the row at the new client, so its record stands or falls with the move) and removed once
that panel answers ([below](#moving-a-servers-services)): the customer still has the old one's link. A failure to point
the row at the new client takes it back only while it is nobody's (the service was deleted meanwhile) or the old one is
still the customer's (`leavePrevious`); once the old one is gone, or may be, the new one is kept and the error logged.
`ProvisioningService::move()` takes three more arguments for a server's bulk move ([below](#moving-a-servers-services)),
each off for a single move: `switchedOff` (a service support switched off moves too: its new client is made switched
off in the one create — `ClientSpec::$enabled`, which every connector honours —, so it never works on the target),
`from` (only while the service is still on that server, asked under its hold) and `by` (the job its leftovers are
written down as).

## Service transfers

«انتقال سرویس» is `Subscriptions\Services\ServiceTransfers`, one rule for every door — the bot
(`Telegram\Handlers\ServiceTransferHandler`), the website (`POST /subscriptions/{id}/transfer`, its `GET` the
recipient), the panels and the website's admins (`Admin\Api\SubscriptionsController::transfer()`, the delete's grant):

- **Who asks** is an `Actor`: a customer is `Actor::customer()` (`ActorKind::Customer`), support any other. A customer
  needs `ServiceTransferSettings` (`service_transfers`, off by default) on, gives only their own service, never while an
  order of it they made is open (`Order::OPEN`, `refuseOpenOrder()`: a failed one is support's to settle —
  `FAILED_ORDER` sends the customer there —, since once the service changed hands it could never be delivered and a
  failed renewal would hold the new owner's renewals; a previous owner's left from support's transfer holds nobody), and
  is rate-limited: `Users\Services\CustomerLookup::LOOKUPS` recipients per `LOOKUP_WINDOW` (counted with the money they
  send, [wallet transfers](Internals-Commerce.md#wallet-transfers)), `TRANSFERS` per `TRANSFER_WINDOW`. Support is refused only
  its own service (`ActorRefusedException::ownService()`) and taking one itself.
- **What may go** — `transferable()`: no free test, its client still on its panel; the panels' `actions.transfer`.
- **The recipient** — `recipient()` finds the customer of that Telegram id in the service's shop through
  `Users\Services\CustomerLookup::find()`, the one lookup wallet transfers share (the id as typed — Persian digits too, up
  to 16 digits —, `CurrentBot::run()`, a customer's lookups counted): not its owner, not banned. Refusals are
  `ValidationException`s — the service under `status`, the recipient under `telegram_id` —, which the bot shows in its
  own texts (`%reason%`).
- **The change** — `transfer()`: holding the service's lease as a change on its panel does (`Lease::take()`, for
  `HOLD_SECONDS`, let go at the end): a change under way there — a renewal's or an extra's delivery, which checked the
  owner as it began (`ProvisioningService::renew()`, `addExtra()`) — makes it refuse with `BUSY` («این سرویس همین
  حالا روی سرور در حال تغییر است؛ چند لحظه بعد دوباره امتحان کنید.»), so a paid order of the giver's never lands on the
  new owner's service; one that begins after finds the new owner. Then, under the service's row lock (the one `AutoRenewal` and `OrderService::holding()`
  make a renewal or an extra order under), its owner, status and open orders checked again, then the new owner's columns
  (`ProvisioningService::newOwner()`) with `ShopReports::serviceTransferred()` («خریدها») in the same transaction. After
  the commit `cancelLeftOrders()` cancels the previous owner's unpaid orders of it at once, as an idle one expires
  (`PaymentService::expire()`, its locks and receipts discarded; `NOTE_CANCELLED`): they could no longer be paid or
  delivered (`Order::serviceChangedHands()`), and a renewal of them would hold the new owner's `AutoRenewal` back. One
  whose money may be with support (`Payment::isWithSupport()`: its receipt in review, or its card transfer taken in
  support's private chat) stays — it may be the money — and fails at its delivery for support to give it back. Only
  support's transfer leaves any. Then `CustomerNotifier::serviceReceived()` tells the new owner (with «📊 مشاهده
  سرویس» and, where the panel can change the link — `ProvisioningService::rotates()` —, that the previous owner keeps it
  until «تغییر لینک») and, when support did it, `serviceTransferred()` the previous one, with the orders cancelled
  (`%cancelled%`) — a customer's own change is answered at its door, as a new link is.
- **A change of owner** is one path for a transfer and a claim by its link: `newOwner()` is what the row takes — the
  owner, `auto_renew` off, `renewal_notified_at`, `expiry_reminded_at` and `traffic_reminded_at` cleared (a claim's new
  row keeps a stale record's `auto_renew`, the same customer's) —, then `ProvisioningService::relabel()` after the
  commit: it holds the service, reads it, and sends the client back with its quota, term, IP limit and switch as the
  panel had them and the owner's `ClientSpec` (Telegram id, `ClientNaming::comment()`) — one update, never a switch on.
  A merge of two accounts (`Accounts\Services\AccountMerger`) relabels too, after its transaction: each service whose
  owner's comment before the merge is not the survivor's now — the merged account's, unless the survivor took its
  Telegram account, and the survivor's own once it did —, and so does a Telegram account linked to an account or taken
  off it (`Accounts\Services\Identities`): every service of the account (`relabelServicesOf()`). It never fails the
  change: a panel in backoff (not asked), a
  failure (`ProviderException`, `ServiceBusyException`, the service gone) is logged, and the next change of the service
  on its panel writes the owner anyway, since every `spec()` reads the service's customer. The client's name stays.

## Renewals, extras and reminders

- **Renewal** (`CustomerRenewal`, the bot's and the website's): the service's own plan at today's price
  (`Orders\Services\Pricing`), delivered by `renew()`, by a `RenewalMethod` (`ServiceTerms::renewal()` is the rule of
  each): `Extend` carries the days left, and the traffic left only when the admin says so (`RenewalSettings`) — not
  carried, the renewal adds the plan's traffic at once and queues the end of the paid period (`period_ends_at`,
  `next_period_bytes`), which `NextPeriodTask` caps then; `ResetTraffic` carries the days and counts the traffic afresh;
  `ResetTime` starts the term again (`starts_at` now for a running service) and carries the traffic. Neither reset
  queues traffic, and either drops what was queued before. The order keeps its method (`orders.renewal_method`, part of
  its shape in `OrderService::openRenewal()` and `openCustomRenewal()`: an open renewal by another method is another
  order, and a key's request must name the same), so the delivery adds what the checkout showed. `renew()` adds the
  order's package (`Order::package()`): its plan's, or a built one's own GB, days and devices. On a panel that sells
  packages none of this arithmetic applies: the plan's package is bought again
  ([on a panel that sells packages](#on-a-panel-that-sells-packages)).
- **A renewal's devices** are its package's, whatever the service had: extra devices last as long as the period they
  were bought for. A running service renewed by `Extend` or `ResetTraffic` goes on with the period in use, so the
  package's limit is queued behind it (`next_period_ip_limit` at `period_ends_at` — the period queued already, else the
  deadline; always, so its end is known) and `NextPeriodTask` brings it then (`ServiceTerms::nextPeriod()`,
  `periodOver()`; a period queued for its devices alone asks the panel only when the limit changes on a panel that
  keeps one). Any other takes it at once and stamps `ip_limit_reset_at` — a period over by time or traffic, a
  `ResetTime`, a service that never ends —, except one waiting for its first connection: it takes the package's with
  the devices bought for its term on top (`CustomerExtras::devicesBought()`: delivered since the last reset, not taken
  back — its checkout's preview counts them too), since they were charged for all of it and its term runs on. Extra
  devices bought while a period is queued are priced to `period_ends_at` and end with it (`ServiceTerms::extra()` keeps
  the next period's limit as it was to be; one whose end passed has begun, and they go onto it — a renewal then goes
  on from that period as begun, `ServiceTerms::begun()`: its limit, its traffic capped, queued behind the deadline).
  Days given or bought move the queued period with them. The order keeps what the renewal gave for its refund and the
  refunds of the orders before it (`ServiceTerms::given()`): `given_hours` and `given_bytes` (signed) — a reset's beyond
  what it replaced: `ResetTime` the term less the hours left to the deadline (or the term still waiting), `ResetTraffic`
  on a quota whose period has not passed the package's traffic less what was left; less than nothing when it replaced
  more (a week in place of 25 days left, 10 GB in place of 40), which its refund gives back —; what it gave where there
  was none, `gave_plan`, `gave_term` (a term to a service that never ended), `gave_quota` (a quota to an unlimited
  one); what a package without a term or a quota replaced, `term_was` and `expires_was` (the term in hours and its
  deadline, null while it waited for the first connection) and `quota_was` (the traffic left); what it started afresh,
  `reset_term` (`ResetTime`, a service whose time ran out or that never ended, or a term it ended), `reset_traffic`
  (`ResetTraffic`, a fresh count with nothing carried, or a quota it ended), `reset_ip_limit` (its package's limit at
  once, the devices bought before gone); and `given_ip_limit`, `ip_limit_was`, `ip_limit_queued`, `ip_limit_reset_was`
  (set at once: the service's `ip_limit_reset_at` before it). `given_hours` and `given_bytes` became signed in 0.4.0:
  the upgrade changes the two columns on MySQL and MariaDB while they are still unsigned (SQLite keeps no sign).
- **A refund's take-back** (`ProvisioningService::undo()`, `undone()`; `ServiceTerms::takeBack()`, `limitPutBack()`)
  takes what a renewal or an extra gave as far as the service still has it, and gives back what a reset replaced
  beyond what it gave, so a service's renewals and extras, refunded in any order, leave it exactly where it was
  (`tests/Feature/RefundsInEveryOrderTest` refunds them in every order):
  - what an order delivered after it, still standing, started afresh is no longer there to give back: nothing of it
    is taken, and it is handed on to the first such order — a renewal, or extra days that started a new term for a
    service whose time ran out (`ServiceTerms::extra()`; `addExtra()` keeps that restart on the order, `reset_term`
    and `given_hours`) —, its hours added to `given_hours`, its traffic to `given_bytes`, extra devices gone with a
    renewal's reset (`ServiceTerms::devicesGone()`) taken off its `ip_limit_was`, so its own refund takes it with its
    own;
  - what only the last renewal standing may undo goes back once none delivered after it stands, and passes to the next
    one until then, in place of what that one would undo of it: the plan, a term or a quota given where there was none
    (no plan, never ending, unlimited again); a term or a quota a package without them ended, put back whole
    (`term_was`, `expires_was`, `quota_was`) — less what was handed on to it, with the days and traffic of the extras
    delivered after it and still standing on top (`extrasAfter()`), which their own refunds take later; passed on, the
    next one keeps what was handed on to it less the extras between the two —; and a device limit set at once —
    undone on the limit as it is now (`ServiceTerms::limitUndone()`: devices bought or taken back since, and the
    panel's change, stay on top), with `ip_limit_reset_at` back to `ip_limit_reset_was` when it had reset it, so the
    devices bought before it count again; the next renewal set at once takes it over as what it replaced
    (`ip_limit_was`, `ip_limit_reset_was`), and a queued period that began since (a reset after the order) leaves it as
    it is. A limit queued behind the period in use goes back while no other was queued after it, else the next one
    replaces what it did;
  - with nothing taken — all of it gone or handed on — the panel is not asked and `undo()` answers false, so the
    refund's message names no service (`RefundedDeliveries`); the order is marked taken back all the same, with what
    it handed on, in one transaction.

  What a refund leaves as it finds it: a `ResetTime`'s refund does not bring back the period queued that it dropped
  (in the customer's favour), and leaves `starts_at` and `duration_hours` as the reset set them (cosmetic: the deadline
  is the panel's truth); traffic given back is the period in use's (a queued period's cap stays); the traffic left of a
  period whose time ran out, which a renewal not carrying it dropped, is not given back (it went with that period); a
  quota put back whole leaves out what was used while the service was unlimited, and a term put back whole the days
  support gave since (a grant is no order to refund); and hours given back to a term still waiting for its first
  connection wait with it.
- **The renewal's doors** — `CustomerRenewal::preview()` is the one every checkout goes through: the bot's
  (`RenewalHandler`), the website's (`Store\Services\CustomerCheckout`: the preview, the renewal and a code's check), a
  reminder's «پرداخت دوباره». It takes what the renewal is with — its own plan (null), a plan picked (its id) or a
  package built (a `CustomPrice`) — and answers a `DTO\RenewalPreview` whose `with` is the `Plan` or the `CustomPrice`
  and `package` what it gives, its `quote` today's price. It refuses (null) a method the shop does not offer
  (`resolveMethod()` against `methods()`: the admin's switches, one at least — `Core\Forms\Fields\Ruled` holds the form
  to that and the default to one of them), a service whose window is closed (`window()` → `DTO\RenewalWindow`:
  `windowDays()` before the deadline, or `windowPercent()` of the traffic left; an ended service always open; one
  whose clock has not started only by its traffic; one that never ends by time only by its traffic, and open at once
  when there is no percent rule for it (none set, or no quota); `when()` words from when for the bot's popup and the
  website's `422`), and one whose renewal is under way; a renewal that would end the service past the last day the shop
  keeps throws `TermTooLongException` (the bot's popup, the website's 422). `refusal()` says why in an `Enums\RenewalRefusal`, asked in one order for both doors,
  which only put it in their words; `picks()` is what the service may be renewed on now (the website's
  `…/renewal-plans`, empty while it is refused), `priced()` the preview with a code typed. The three share their
  questions (`renewsWith()`) and only `preview()` prices, so a picker prices each plan once (`Pricing::renewalOffers()`).
  The lists (the bot's «♻️ تمدید سرویس», the website's `renewable`/`picks_plan`) do not ask the window: the tap
  explains, and the website gets `renewal_window`. The bot carries the method a checkout
  is drawn by in its callbacks (`renew:{s}:{f}:{pay}:{plan}:{method}`, the method's place among the cases, left out for
  `Extend`: `RenewalHandler::methodArg()`), so a pay button renews by what its checkout showed; the discount code stays
  kept for the checkout without its method, so switching keeps it. A package built has the builder's callbacks
  (`custom:r:{s}:{f}:{gb}:{days}[:{method}[:{pay}]]`, `CustomServiceHandler`), whose GB and days steps are the
  purchase's, parameterised by the service; once its amounts hold, it hands the checkout and the payment to
  `RenewalHandler::checkout()` and `pay()` with the `CustomPrice` — so the window, the methods, the code and the
  under-way popup are the plan's.
- **Automatic renewal** (`AutoRenewal`, at the owner's interval — «زمان‌بندی کارها», `AutoRenewTask::INTERVAL_MINUTES`,
  30, by default): the customer's switch, renewed
  from the wallet within the admin's days of the deadline, by the admin's default method
  (`RenewalSettings::defaultMethod()`, passed to `OrderService::createRenewal()`); the customer's window does not hold
  it back. The panel is read first (its deadline is the truth). By ResetTime, which starts the term afresh from the
  renewal and drops what was left of it, it waits for the last run before the deadline (`lastRunMinutes()`: the
  owner's interval and `LATE_RUN_MINUTES`, 5, for a late run — `opensAt()`, `renewsNow()`), its panel not read meanwhile, so it loses that
  much at most; a short wallet is still told from the window's start, whatever the method. `claim()` makes the order
  under a lock on the service row, only while the switch is still on, the service is still the customer's the run read
  (one handed to another since would be paid from the wrong wallet), the row is still due by the method (another
  renewal may have moved its deadline meanwhile) and no renewal of it by its owner is open or has `fulfilled_at` since
  that deadline's renewal could begin (`opensAt()`, refunded since or not, the customer's own too): two runs never
  charge twice, and a deadline a renewal left where it was (a panel that kept its own) is never renewed again — no
  loop, whatever the method. A short wallet is told once per window (`Transitions::claim()` on `renewal_notified_at`)
  — only while its row, read again, is still due as `claim()` asks (`stillDue()`) and its shop sells now
  (`Bot::sellsNow()`).
  A plan whose term is shorter than the window never renews itself: it would be due again at once. Nor does a renewal
  that would end the service past the last day the shop keeps (`endsInTime()`, asked again once the panel is read): its
  switch is not offered (`renews()`), and its customer is reminded of the end instead. The customer's
  switch (`AutoRenewal::set()`) is written only while the service is still theirs, and «تغییر لینک»
  (`ProvisioningService::rotateLink()`) rotates only a running service still the reader's: either refuses one handed
  to another customer since the screen was drawn.
- **Extras** (`CustomerExtras`, «حجم، زمان و کاربر اضافه»): traffic, days or devices (`Enums\ExtraKind`; each its own
  `OrderType`) bought for a service at the plan's or the shop's price list (`ExtrasSettings`, `DTO\ExtraPrices` of
  `DTO\ExtraOffer`s). `refusal()` is the one rule of what a service can take, asked at checkout and again at delivery
  (`ProvisioningService::addExtra()`) against the panel's numbers; devices also need a panel that enforces an IP limit
  (`Capabilities::$ipLimit`: 3X-UI yes, PasarGuard no), and time and traffic left (a renewal of a service ended on
  either count replaces its period at once). Days are offered no further than `ServiceTerms::daysLeft()`, so the
  service's end stays within the last day the shop keeps. Devices are priced for 30 days (`ExtraOffer::PERIOD_DAYS`) and charged
  `prorated()` to `deviceDays()` — the whole days left of the period in use (at least 1): to `period_ends_at` while a
  renewal is queued, else to the deadline; its whole term while it waits for its first connection, 30 for one that
  never ends —, rounded up once to whole Toman (`Money::shareOf()`), so the bot, the website and a code's check all
  quote the same price. `ServiceTerms::extra()` raises the IP limit, `takeBack()` lowers it again — never below 1, and
  not at all once the limit went back to a package's since they were delivered (`devicesGone()`: `ip_limit_reset_at`
  after the order's `fulfilled_at`; they went with their period — a refund's take-back, above, hands them to the
  renewal that reset it). Days for a service whose time ran out start a new term from its next connection, which the
  order keeps as a renewal's restart (`reset_term`, `given_hours`): an earlier order's refund takes nothing of it. The
  order keeps the amount under the kind's column (`ExtraKind::columns()`, read back by `quantityOf()`). An agent's pool
  pays for traffic alone.
- **Reminders** (`ServiceReminders`): a mark on the row (`expiry_reminded_at`, `traffic_reminded_at`) is claimed
  before a reminder goes and cleared once the service is back under its threshold, so each goes once per approach.

## Grants

`Grants` gives days and traffic to many services: a server's «افزودن زمان و حجم» or the [mass gift](Broadcasts.md#the-mass-gift).
A grant is split into one `GrantPart` per server, each worked through **one service at a time past a cursor** by
whoever holds the part's lease — the open screen a few seconds a request (`run()`, `runPart()`, until
`Core\Scheduling\Budget::screen()`), or `GrantsTask` every minute by default — so it finishes however many services there are, and an
unreachable panel holds up only its own server (`waiting_reason`). The loop is `Core\Database\Lease::work()`: the service
past the cursor (`next`), its turn (`step`, false when the part must wait or is no longer this call's), the end
(`finish`), the lease let go however it ended. Each service is claimed (the cursor moved) before its panel is touched,
so none is given twice. A grant whose answer never came is asked about on the panel, as every change's is (rule 3
above): found there as it was sent, it is recorded and counted given. A failure that may still have reached the panel
(`ProviderException::mayHaveBeenDone()`, the panel unable to say) is counted failed, not retried, as a refusal is — only
a panel out of reach before the request went waits. A service gone meanwhile, from its panel or from the shop, is
passed by.
The database allows one running part per server (`running_server_id`, a generated unique column); MySQL cannot cascade
on such a column, so `ServerService::delete()` removes a server's parts itself. Who gets it is decided per service at
its turn, by the panel's word: running, not switched off, not still waiting for the first connection (unless ticked),
and not one the grant's days would carry past the last day the shop keeps (`ServiceTerms::daysLeft()`): that service is
passed by whole. A server that sells packages takes no traffic and days only with `Capabilities::$addDays`
(`takes()`): a grant to it alone of what it takes none of is refused under the amount (`fitsOn()`), a mass grant leaves
it out (`gives()`), and `audience()` and `reach()` count none of a server that takes nothing (`closed()`).

## Moving a server's services

`ServerMigrations` is a server's «انتقال سرویس‌ها»: every shop's services on it (`Subscription::acrossShops()`) moved to
another server, each by `ProvisioningService::move()`. A job (`ServerMigration`) covers the services on the source when it
was started (`upto_subscription_id`) — active ones, those switched off with `include_disabled`, of `plan_ids` when given —
and is worked through like a grant's part (`Lease::work()`, its `start` turning a queued job running): one service at a
time past a cursor, by whoever holds the job's lease (the page's `run()` a few seconds a request, `MigrationsTask` every
minute by default), each service claimed before any panel is touched. Nothing moves from or onto a server that sells
packages (`packages()`): `preview()` says why, `start()` refuses it, and a job whose source or target took to selling
packages since fails at its next turn, before any panel is asked.
Its status is queued (until its first turn), running, paused, then done, cancelled or failed; the database allows one open
job (queued, running, paused) per source (`open_source_id`, a generated unique column — `ServerService::delete()` removes
a server's jobs itself, as for grant parts, and refuses a server an open job is from or to). The lease holds while the
job is workable in the mode it was taken in: `pause()` and `toRescue()` write the status or mode alone — the holder stops
at its next step yet still puts the cursor back on a service it must come back to —, `cancel()` frees the lease too.

- **migrate** reads each client on the source (`move(leavePrevious: false)`): a source in backoff holds the job at that
  service (`waiting_reason`), as a target in backoff does in either mode. `toRescue()` switches an open migration to a
  rescue.
- **rescue** never asks the source (`move(leavePrevious: true)`): the row's last synced numbers are carried, and each old
  client is written to `migration_leftovers` in the transaction that moves the row (`move()`'s `leave()`, the job's
  `migration_id`) — as, in either mode, a client a panel did not say it deleted or made.
  `runAll()` then removes the leftovers of every server not in backoff — a single move's (no `migration_id`) too —
  (`ProvisioningService::removeLeftover()`, which holds the leftover's service meanwhile — a busy one waits for the next
  try — so a move of it back there cannot slip between the look and the delete), one gone already counting as removed
  and one by a name a service of any shop has there again only forgotten; `cleanNow()` is the owner's button, asking
  even a panel in backoff until it cannot be reached. A leftover outlives its job (`migration_id` set null when a deleted
  server takes the job).

The owner's job moves an agent's services onto a server kept from that agent's shop too: `Bot::hidesServer()` binds the
single moves of anyone but the owner (`SubscriptionActions::move()`), not `ServerSelector::moveTarget()`. Per service: a target that can take no
more by `ServerReadiness` (asked afresh before each service, and again when `moveTarget()` refuses) fails the job with the
reason; another `NoServerAvailableException` (the plan's inbounds there) fails the service alone. `MoveException`: the
service's own state passes it by (`skipped`); a panel that could not be worked with (`unavailable()`) puts the cursor back
and holds the job — a move takes back what it made and writes down what it could not be sure of, so trying again is
safe —; anything else is a failure, kept with why in `migration_failures`.
`ServiceBusyException` puts the cursor back for the next turn. A moved service's customer gets
`CustomerNotifier::serviceMoved()` in their shop's bot at the bulk pace (`Telegram\Api\Pacer`); `ShopReports` tells the
main bot's «خطاها» when a job starts and ends. The report and the card count a job's clients left on a panel alike:
`ServerMigration::leftovers()`, those not removed yet. The panels follow it in the change feed's own `migrations` area.

## Test accounts

A free test account («اکانت تست», [Test accounts](Test-Accounts.md)) is a service with `is_test` set and no plan.
`Subscriptions\Services\TestAccounts` gives them: `offer()` lists the servers a customer may take one on now, `issue()`
takes one. A server that sells packages gives none (`TestServers::among()` leaves it out, `update()` refuses its switch:
`TestServers::PACKAGE`).

- **The quota** (`TestAccountSettings`, the `test_accounts` settings group) is judged by `admit()`: the switch; then,
  for anyone but a bot admin, newcomers only (`Order::paidPurchases()`), the customer's tests for good or within a
  window (the refusal carries when the next one is possible), and the shop's cap a day of its clock — which counts
  every `test_accounts` row of the day, an admin's too. Each refusal is a `TestAccountRefusedException` with its
  `Enums\TestRefusal`.
- **Judged under a lock, claimed before the panel is asked.** `claim()` locks the shop's `bots` row while there is a cap
  a day (else the customer's `users` row), judges the quota again and writes the `test_accounts` row with `issued_at`
  null; so of two taps at once one is refused. The provisioning's transaction links the service and stamps
  `issued_at`; a failure deletes the claim (only while still unissued) and goes up as it came. A claim whose process
  died is deleted by the clean-up's first run 30 minutes after it was made.
- **The terms are the server's.** `TestServers` holds the owner's form for `servers.test_*` (read as `DTO\TestTerms`)
  and `choices()`: switched on for tests, a test that ends by the last day the shop keeps
  (`ServiceTerms::startsInTime()`), able to take a client (`ServerSelector::wholeServer()` — `ServerReadiness`, then
  every inbound for sale), and in an agent's shop a pool holding the test's traffic.
- **Made like a sale.** `ProvisioningService::provisionTest()` goes through the same `create()` as `provision()` — one
  client on every inbound, the panel's link, configs or username and password required as the server delivers, the
  client taken back if the row's transaction fails —, named by `ClientNaming` by the shop's test pattern (`test_amir_3`
  by default; a move that must rename it keeps to it), with no IP limit and `TestTerms::expiry()`: from the first
  connection, or a deadline from now.
- **An agent's pool** is drawn in the transaction that writes the service row and issues the claim (the closure
  `issue()` hands `provisionTest()`): `TrafficPool::drawTest()` writes one `sale` line «اکانت تست · سرویس …», so a test
  that falls through draws nothing and nothing is given back. A pool short at that moment (`TrafficShortException`)
  rolls the row back, takes the client off the panel and is the no-server refusal; the bot's tap then redraws the
  screen.
- **What a test never gets** is decided where each feature picks its services: renewals and «تمدید خودکار» need a plan,
  `CustomerExtras::refusal()` refuses it, and `ServiceReminders`, `Grants::services()` and `Rewards::takes()` leave
  `is_test` out. `Subscription::expiringWithin()` (and `isExpiringWithin()`) leaves tests out, so automatic renewal,
  the end reminders, the services list's «رو به انقضا» and the dashboard's count never see one; the dashboard's active
  services leave them out too. `Server::activeServices()` counts them: a test takes room in the server's capacity. A
  test makes no order, so it is never a purchase.
- **The panels' page** is `TestAccountDirectory`: the shop's tests with where each stands (`Enums\TestState`, worked out
  from the service as last seen, and asked of the database the same way for the filter) and whether the customer bought
  after it (one subquery for the page); every server with its terms and whether it gives a test now in this shop.
- **The clean-up** is [the automatic removal](#the-automatic-removal)'s: `Tasks\CleanupServicesTask` deletes the
  claims a dead process left, and — while the shop's clean-up is on (`TestAccountSettings::cleansUp()`) — removes the
  tests that ended, after the shop's hours from their end, and the ones on hold never connected, after its days.

The `test_accounts` row outlives its service (`subscription_id` is set null by `delete()`, which the change feed sees),
so the quota still counts a removed test; `AccountMerger` moves the rows to the account that stays.

## Services added by their link

A customer claims a client made by hand on a panel by sending its link ([Services added by their link](Service-Claims.md)).

- **The link** is `Providers\DTO\ClientLink`: `find()` reads the links in a text together, five at most — a
  subscription link's path parts (its `tokens`, the last first), or a config's credentials: a vless, vmess or tuic id, a
  trojan, Shadowsocks (a 2022 key whole and in its halves) or hysteria password. A web address stops at the first
  character no address is written in, and punctuation after a link (Persian too) is dropped. Values under eight
  characters are dropped, ids lower-cased.
- **Whose client it is** is each connector's to say: `ProviderInterface::findClientByLink()`. 3X-UI reads
  `/clients/list` once and matches a row's `subId` among the tokens, or its `uuid`, `password` or `auth` among the
  credentials — a `subId`, password or auth equal to the client's own name is no secret and matches nothing. PasarGuard
  first shows at most three parts of the links that can be its tokens (16 characters and more) to the panel's own public
  route `{path}/{token}/info`, without the API's credentials — its tokens are signed with a secret the shop does not
  have, so only the panel can say whose one is —, under the folder its links use (read off one user's
  `subscription_url`); any answer but a JSON object is no match, never a failure of the panel nor a message holding the
  token. Then it pages its users without their links for a config's credentials (`proxy_settings`' ids and passwords)
  and reads the one that matches.
- **The claim** is `Subscriptions\Services\ServiceClaims::claim()`: the main shop's, while `ServiceClaimSettings`
  (`service_claims`) is on; `RateLimiter` allows `TRIES` links within `WINDOW_SECONDS` per customer. The servers are
  asked in their order through `ProvisioningService::findByLink()` (each contact recorded by `ServerHealth`), a panel
  in backoff passed over and a failing one logged: not found is said only when every panel answered, else "try later".
  A client the shop keeps — any `subscriptions` row of that server and name, in any shop — is the customer's own
  already or someone else's, except the customer's own row marked `deleted` (its client gone, now back): that stale row
  is deleted, the panel untouched, and the client claimed afresh. One without a subscription link is refused where its
  server hands the link over (`ClaimRefusal::NoLink`); a claimed service on a server delivering configs has them read
  at once (`ServiceConfigs::refresh()`).
- **The row** is `ProvisioningService::adopt()`: through `values()`, as a sync would write it, with `claimed_at`, no
  plan — unless it replaces the customer's own stale record of the client, whose plan and «تمدید خودکار» carry over, or
  an import of another bot brings it with its plan (`claimed_at` null: sold from that plan, no claim), whether it is a
  test and the customer's name for it ([Architecture](Architecture.md#imports)) —,
  the panel's IP limit (`ClientInfo::$ipLimit`, so a later update does not wipe
  it) and, for a deadline still ahead, the hours left to it as its term — `starts_at` left null, since the panel does
  not say when its clock started (`ServiceTerms::startedAt()` keeps a start unknown while the clock runs). A client
  that ended comes `expired` — 3X-UI
  switches a used-up client off by itself — with `ended_at` the claim, so the automatic removal counts from it; one
  switched off while it runs comes `disabled`. The `(server_id, remote_name)` unique key settles two claims at once; the
  report (`ShopReports::serviceClaimed()`, «خریدها») is written in the row's transaction. The customer is its owner
  as a transferred service's new one is ([a change of owner](#service-transfers): `newOwner()`, then `relabel()`).
- **A refund of the renewal that gave it its plan** (`ProvisioningService::undo()`, `gave_plan`: a claimed service on
  the order's plan, no renewal delivered after it standing — while one does, that one takes it over) takes the plan and
  «تمدید خودکار» back with the time and traffic; one made by hand without an end or a quota never ends, or is
  unlimited, again (`gave_term`, `gave_quota`), so nothing ends it and the automatic removal leaves it.
- **Its renewal** — `CustomerRenewal::picksPlan()`: no plan, no test, active or ended. `choices()` are the active plans
  whose entries list its server — not `ServerSelector::offers()`: a server full or switched off for sales still renews
  what is on it — and, in an agent's shop, that the agent's traffic covers; `preview($service, $planId)` takes one of
  them, `buildable()` says whether a package built may renew it instead (the builder offered,
  `CustomServices::offered()`), `pickable()` says either for a page with the plans and the builder read once (the
  website's `picks_plan`, beside `renewable` on the own plan), and `candidates()` lists such services. The renewal order
  carries the plan picked, and `ProvisioningService::renew()` writes the order's plan onto the service, which then
  renews on it; a renewal with a package carries none, so the service keeps picking and `AutoRenewal::renews()` (a plan
  needed) never takes it.

## The automatic removal

`ServiceCleanup` is the one rule of when the shop removes a service by itself, by two settings groups:
`ExpiredServicesSettings` (`expired_services`, off by default: a service that ended, so many hours after its end, 0 to
8760) and `TestAccountSettings` (a free test so many hours after it ended, or so many days after it was made while it
still waits for its first connection). A service is over by `Subscription::isOver()` — `over()` asks the database the
same: ended, gone from its panel, or active past its deadline before a sync said so; a switched-off one never is. The
hours count from `ended_at`, else that passed deadline, else the row's last change.

- `removesAt()` — when it goes by the rules now, or null: what the bot's service screen (`SubscriptionHandler`), the
  panels' rows (`SubscriptionDirectory`) and the Store API (`SubscriptionPresenter`) show as `removes_at`. Open orders
  are left out of it: the removal itself waits for them.
- `due()` — the current shop's services whose time came, at most 100 of each rule (the ended tests, the tests never
  connected, the ended services), the lowest id first, none with an order about it in `Order::OPEN` (pending, paid,
  processing, or failed and waiting for support's retry — the list that also keeps `AutoRenewal` from ordering a
  second renewal).
- `stillDue()` — `removesAt()` passed and still no open order, judged on the row as its panel has it now.

`Tasks\CleanupServicesTask` (every 15 minutes by default, right after the sync) is no `eachBot` task: it finds the shops with
services over, test services or unissued test claims across every bot (`Subscription::acrossShops()`) — an agent's bot
that stopped running too, since its services sit on the installation's panels — and works each in its own shop
(`CurrentBot::run()`), within the run's share of the scheduler's time. In each it deletes the test claims a dead
process left, then takes `due()` one by one through `ProvisioningService::deleteIf()`: the service held, read from its
panel again (unless already gone from it), judged by `stillDue()`, and only then deleted as `delete()` does — so a
renewal, an extension or a first connection since the sync is never lost. A server in backoff waits unless the service
is already gone from its panel; a busy service or a panel failure waits for a later run, logged; one that breaks stops
no other. Nobody is told. The orders and the `test_accounts` rows lose their link to the service and stay.

## The sync and the tasks

`SyncSubscriptionsTask` reads every running service from its panel every 15 minutes by default: one `listClients()` per
server — and every «پنل سفارشی» server, with services or not, whose balance it then reads (`PanelBalances`, unless that
server's sync failed) —, then `apply()` per row — counters, quota, term, link, a username and password and the IP limit
where the panel keeps one (`ClientInfo::$ipLimit`; PasarGuard's null leaves the shop's), so what was changed by hand on
the panel is what the next renewal, extra or grant builds on. A client missing from the list is asked for on its own;
only that answer marks a service deleted, never a list that came back short. Every task that talks to panels skips
servers in backoff and stops at its share of the scheduler's time (`Core\Scheduling\Budget`); one service that breaks is
logged and stops no other.

## Shops: the Bots module

Every bot has a shop of its own in the one database ([Architecture](Architecture.md)).
`CurrentBot` is whose shop the code works in — static and per process, so `run()` and `everywhere()` always put it
back. Models with `BelongsToBot` get a global scope on `bot_id` and fill it on create; `everywhere()` lifts the scope
for installation-wide work and then refuses a new row that does not say whose it is. Relations that must reach across
shops say so explicitly (`Subscription::user()`, `Server::subscriptions()`, `Bot::agent()`).
`Bots\Services\Bots` knows which bots run (`serving()`, read afresh each time) and which shops the scheduler goes
through (`shops()`, behind `Scheduling\BotShops` so Core names no module).

## Notifications

`CustomerNotifier` has a method per notice. **Each notice is composed inside the recipient's shop** (`tell()` runs in
`CurrentBot::run()` of the customer's shop): an agent's customer hears from the agent's bot, in the agent's wording,
with balances read in that shop. That is why every method hands `tell()` a closure instead of finished words — the
words and the values (a balance, support's note as a bot-text part) must be worked out inside that shop.

`Notices::deliver()` keeps every notice for the customer's website feed (`notifications`, `ScheduleSettings::noticeDays()`:
the default `ScheduleSettings::NOTICE_DAYS`, 180), linked to the
order, service or ticket it is about, then sends it: Telegram through `CustomerChats` (which remembers a customer who
blocked the bot and stops writing to them), else email when the customer has an address and the shop's email works.
Changes of how an account is signed in to go to Telegram **and** email (`everyDoor`), since whoever made the change may
control one of them. The answer is a `Delivery`, which the screens report where telling was the point (a payment
reminder). The same words everywhere: the bot text, rendered for the web and email by `Telegram\Texts\WebText`.

## Support tickets

`Support\Services\Tickets` is one service for every channel — the website, the bot, both panels, the website's admins
and the report group — so they keep the same rules. Every status change is one conditional update (`Transitions`), and
a message is written with the status change it causes in one transaction **under the ticket's row lock**, so a close
arriving at the same moment lands before or after it, never between. Reopening drops the rating. Support's answer from
a panel or the website's admin API may carry an `Idempotency-Key` (the panels send one): `answer()` keeps it on the
message (`ticket_messages.request_key`, unique per ticket), and the same answer again — the same words, the same
picture by its file name — finds the message the key wrote, with nothing written, uploaded, told or reported twice;
the key with another answer is `KeyReusedException`. A message support wrote names its writer to the panels and the
website's admins: `reviewer`, and `reviewer_name` — the shop admin's own first and last name
(`Auth\Services\Reviewers::names()`), none for the owner or a name that shows nothing (`Support\Text::blank()`). The report group
hears every change except what was written in it, inside the change's transaction. A customer's tries are counted
against their windows (tickets an hour, messages per ten minutes, and uploads in the shop's one picture budget shared
with receipts) only once the request passed its checks.

`TicketAttachments` keeps a message's picture: an upload judged by its bytes and kept until its ticket has been closed
`ScheduleSettings::pictureDays()` (the default `ScheduleSettings::PICTURE_DAYS`, 30; then deleted, the message keeping its
name), or a Telegram file id, which Telegram keeps.

## Reviews

`Reviews\Services\Reviews` takes a review from the website and moves it between pending, approved and rejected with
conditional updates. What a review may cost the shop is held: a guest's only while the website asks a captcha, at most
200 waiting, and per-window limits by address network (IPv6 by its /48), signed-in customer and all guests together.
The windows are counted before the captcha is judged: a refused token keeps its network's count but gives the guests'
count back, so a bot cannot spend it for every guest. These are the reviews' own windows, never the sign-ins', so a
review bot behind a carrier's shared address locks nobody out of signing in.

## Tests

Above the connectors, `TestCase::fakePanel()` registers a fake connector (`Tests\Fakes\FakePanelDriver`) whose client
`Tests\Fakes\FakeProvider` keeps one panel per server and can be told to be out of reach (`$unreachable`, `$down`), to
refuse a call (`$refusing`), to fail its connection (`$failing`), to carry a call out without answering
(`$unanswered`) or to refuse the read after a write (`$unread`), to race a change (`$onCall`, `$whileListing`) or to
stop listing (`$lists`).
The connectors themselves are tested against `Tests\Support\FakePanel` on the outgoing HTTP client. `ServiceTermsTest`
holds the term arithmetic; `ServiceHoldTest`, `SubscriptionSyncTest` and `ServerGrantsTest` hold the concurrency rules
above. See [Testing](Testing.md).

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
| `app/Modules/Providers` | Servers, the connector contract, the connectors, «پنل سفارشی» (the owner's recipe), panel health |
| `app/Modules/Subscriptions` | Services, provisioning, the operations, grants, renewals, extras, reminders, free test accounts, the automatic removal, the sync |
| `app/Modules/Bots` | The bots, `CurrentBot` and the shop scope |
| `app/Modules/Notifications` | Every notice a customer gets, kept for their website and sent by Telegram or email |
| `app/Modules/Support` | Support tickets and their pictures |
| `app/Modules/Reviews` | Customers' reviews and their moderation |

Open first: `Subscriptions/Services/ProvisioningService.php`, `Subscriptions/Services/ServiceTerms.php`,
`Providers/Contracts/ProviderInterface.php`, `Bots/CurrentBot.php` and `Notifications/Services/CustomerNotifier.php`.

## The rules to keep

What a change here must not break. Each has its section below.

1. **The panel is the truth.** Every answer reaches the row through one mapping; the shop never keeps a number the panel
   contradicts ([the mapping](#provisioning-and-the-panel-as-the-truth)).
2. **A change holds the service, and a read writes only over what it read**
   ([three rules](#three-rules-for-work-at-once)).
3. **"Nobody can say" is never "not done".** A call whose answer was lost is looked for on the panel before anything is
   said, retried or undone ([an answer that never came](#an-answer-that-never-came)).
4. **What is sent is written down first** — on its order, or beside it —, so a process that dies in between leaves
   something to settle ([a sale](#a-sale), [a change](#kept-before-it-is-sent), [a gift](#gifts-on-their-way)).
5. **A purchase on a panel that sells packages is never sent twice**: each costs the owner's credit
   ([packages](#on-a-panel-that-sells-packages)).
6. **What a service gets is worked out in one place**, `ServiceTerms`, with no panel and no database; the checkout's
   preview and the delivery run the same functions.
7. **No term ends past the last day the shop keeps** ([the last day](#provisioning-and-the-panel-as-the-truth)).
8. **Only `setEnabled()` undoes support's switch**; a paid change of a service support switched off fails, for support to
   settle.
9. **No client is left on a panel unrecorded**: a client the shop could not delete, or is not sure it made, is taken
   back, written down, or named to the owner.
10. **A panel's words are for the owner alone**: anyone else gets `summary()` ([failures](#failures-and-health)).

## Servers and connectors

A **server** (`Providers\Models\Server`) is one panel installation. Servers belong to the installation, not to a shop:
every bot sells on them, and a server's services are every shop's (`Server::subscriptions()` drops the shop scope).

A **connector** is a driver of the kernel ([Drivers](Drivers.md)): `Contracts\PanelDriver` describes itself (its card
and the form of a server's connection) and builds a client, `Contracts\ProviderInterface`, for one server. The contract
is panel-agnostic on purpose: clients go in as a `ClientSpec` and come out as a `ClientInfo`, a term is an `Expiry`
(never, a fixed deadline, or a term counted from the first connection), inbounds are `InboundInfo` with an opaque key
only the connector understands. What a panel cannot answer is a `null` on the DTO or an
`UnsupportedOperationException`. **The generic code never names a panel; it branches on `Capabilities` alone**, always
asked of the server (`ProviderRegistry::capabilities($server)`), since a custom panel's are its recipe's
(`ShapedPerServer`).

| Connector | The shop's "inbounds" | IP limit | A new link | Worth knowing |
|---|---|---|---|---|
| 3X-UI | Its inbounds | Yes | Yes | Links only while its Subscription server is on |
| PasarGuard | Its groups | No | Yes | Signs a new link into every answer |
| HMPanel | The inbounds of the 3x-ui panels beneath it, one panel a client | Yes | No | Few calls a minute |
| Marzban | The Xray config's, by tag | No | Yes | Signs a new link into every answer |
| Rebecca | Its services, one a client | Yes | Yes | |
| Remnawave | Its internal squads | Yes (HWID devices) | Yes | No term from the first connection: one starts at the sale |
| NX-Panel | Its templates | Yes | Yes | A new link takes two writes |
| Hiddify Manager | None: sold whole | No | With PHP's sodium | Keeps every term in whole days |
| S-UI | Its inbounds, by id | No | Yes | Keeps a waiting term in whole days |
| Guard | Its services | No | Yes, but its configs stay | |
| Zagros | Every core's inbounds, keyed by core | Yes (IP, HWID devices or both, by the server's choice) | Yes | Signs a new link into every answer, and finds no client by one; no term from the first connection: one starts at the sale |
| F-UI | Its inbounds, by id, but those with one key for everyone | No | Yes | S-UI's client with a `FuiVariant`; keeps a waiting term in whole days |
| W-UI | Its tunnels, by id | Yes (its *Users*, a file each) | Yes, but for a customer brought in from a node | Two customers may share a name; a new link may take several writes; a term waits for the first connection once, in whole days; links only while its subscription service is on |
| VPN-UI | Its inbounds of every protocol but Xray's WireGuard | Yes, but some VPN protocols hold no one to it | Yes | Gives no configs; a super admin's sign-in alone; a new link may take several writes; links only while its subscription server is on |
| Marzneshin | Its services, by id | No | Yes | Reads its configs by the user's own `/sub` route; gives a non-sudo admin one refusal for a user gone and for another admin's |
| Eylandoo | Its protocols, WireGuard instances and sing-box inbounds, by id | Yes, each protocol apart | Yes, but on a server delivering configs | Keeps every term in whole days; gives sing-box configs alone |
| WGDashboard | Its configurations, by name, one a client | No | No | No links: configs are files; no term from the first connection: one starts at the sale; the sync puts back limits the panel lost |
| wg-easy | None: sold whole | No | No | No links: configs are files; holds no traffic limit (`quota` false) and carries no metered service; no term from the first connection: one starts at the sale |
| X-Panel | None: sold whole | Yes | Yes: a new password | No links: a username and password, or `ssh://` links; keeps every term in whole days; every name the shop makes begins with `xp_` |
| IBSng | Its groups, by name, one a client | Yes | Yes: a new password | No links and no configs: a username and password; no term from the first connection: one starts at the sale |
| «پنل سفارشی» | None, or its packages | By the recipe | By the recipe | [Custom panel](Custom-Panel.md) |

How each connector talks to its panel, and why, is in [Drivers](Drivers.md#a-vpn-panel-connector). What they share is in
`Providers/Support`: `PanelConnection` and `PanelCredentials` (the form's fields and how a stored server reads them),
`PanelHttp` (one request shape, one reading of an answer: what was not understood is never "nothing there"),
`PanelTokens` (a sign-in's token or session, kept), `UserPages`, `MarzbanFamily`, `Raw`, `ConfigLinks`, `ConfigFile`
([a config that is a file](Drivers.md#configs-that-are-files)), `SubscriptionPath` and `PanelSecrets` (a server's
secrets taken out of any words that leave it).

**One client per server, reused.** `ProviderRegistry::forServer()` keeps a server's client for five minutes while its
connection is unchanged, so one sign-in serves many calls: PasarGuard, Marzban, Zagros and VPN-UI tell their admins of
every sign-in. `PanelTokens` keeps Marzban's, Zagros's, Marzneshin's, Guard's and VPN-UI's sign-ins longer, encrypted in
`storage/cache/panel-tokens`, across requests. A server not stored yet — the add-server form's probe — gets a
client of its own.

**A server's SOCKS5 proxy** (`servers.proxy_*`) is an option of its panel's requests alone
(`PanelConnection::requestOptions()`), never of the shop's Guzzle client, which Telegram, mail and the gateways share. A
failure to reach the proxy is the proxy's (`ConnectionFailure::Proxy`) and counts as a panel out of reach; a timeout once
connected, or the panel's certificate, stays the panel's. `PanelConnection::of()` takes a whole row: one read without the
proxy's columns would reach the panel straight.

`ServerService` is everything the owner does with a server: one form for every connector, checked as one; the probe, each
question asked on its own so one flaky endpoint loses only its answer; the inbound copy; the presentation without
secrets. **A kept secret is bound to the panel's way in** (`PanelConnection::bound()`): the panel's origin, the proxy's
host and port, and the TLS check. When one of them changes, the secret is never sent the new way and must be typed again
— the refusal starts with `PanelConnection::MOVED` («آدرس پنل، پراکسی یا بررسی گواهی TLS عوض شده است؛ …»). A proxy
switched off sends it straight to the panel it was given for, and asks nothing.

### Failures and health

Every connector failure is a typed `ProviderException`: `ConnectionException`, `AuthenticationException`,
`UnexpectedResponseException` (a wrong base path, a redirect, a web page), `NotFoundException` (a client the panel does
not have — never a route it does not have), and a `PanelApiException` per connector for "the panel said no". The fixable
ones carry a `hint` in the panel's own terms. Two questions are asked of any of them:

- **`mayHaveBeenDone()`** — may the panel have carried it out? True for a timeout or a cut connection once the request was
  on its way, a 5xx page something in front of the panel answered, and any failure of the read after a write the panel
  took (`afterWrite()`); false for the panel's own refusal, and for a timeout while still connecting, which sent nothing.
  What follows is [below](#an-answer-that-never-came).
- **`unavailable()`** — can the panel not be worked with at all? Then `ServerHealth` puts the server in **backoff** for ten
  minutes (`Server::isBackingOff()`): the sync, grants, renewal periods and automatic renewals skip it, and a customer's
  screen says the service could not be read. Every try would cost a connect timeout, and under `bot:poll` the whole bot
  waits it out. The owner's own buttons, sales and deliveries never wait.

`ServerHealth` records every contact without moving the server's `updated_at`, which is its form's last save
([Conventions](Conventions.md#only-once)). A panel that stops or starts answering is reported to the main bot's report
group once, by a compare-and-swap in the report's transaction.

`ProviderErrorPresenter` words a failure **for two audiences**: the owner gets the diagnosis (`describe()`, `explain()`);
anyone else — an agent, a website admin, an agent's report group — gets `summary()`, a word that names nothing of the
panel. The caller decides by who reads it (`SubscriptionActions::panelWords()`, an order's `notes` against its
`diagnosis`).

`ServerReadiness::problem()` is the one word on whether a server can take a new client: its connector installed, nothing
against it from a connector shaped per server (`ShapedPerServer::problemOf()`), switched on, able to hand over what it
delivers (`Server::delivery()`), its credit not blocked, room left. A delivery with the link needs a panel known to serve
links — a server never checked is not sellable —; one with configs alone is never held to the link's gates.

## Provisioning and the panel as the truth

A **service** (`Subscriptions\Models\Subscription`) is one client on a panel, with its subscription link
(`subscription_url`, null where the panel serves none), its config links as last read (`configs`) and the username and
password its customer signs in with (`credentials`, encrypted). `ProvisioningService` is every change and every read of
it. An answer is mapped onto the row by one function (`values()` → `mirror()`), stamped with when the panel was asked
(`last_synced_at`), and the status is worked out from the result: a service whose time or traffic ran out ends, one the
panel extended runs again; support's switch and a deleted row stay. `ended_at` is kept with it — the deadline it passed,
else the moment the panel said its traffic was used up or its client gone; null while it runs — for
[the automatic removal](#the-automatic-removal) to count from.

**The term starts at the first connection**: a new client gets `Expiry::afterFirstUse()`, and `expires_at` stays null
until the panel starts the clock (`Subscription::awaitsFirstUse()`). A term is counted in hours everywhere
(`duration_hours`), so hourly plans and daily ones share every rule; the APIs also say `duration_days`, rounded up, for
older clients.

**No term ends past the last day the shop keeps** (`LocalTime::LAST_DAY`, 17 January 2038, «۲۸ دی ۱۴۱۶»:
[Database](Database.md#time-and-the-2038-bound)). What lengthens a service is refused with `TermTooLongException` before
anything is charged or sent; a term still waiting for the first connection is judged as if it began now.
`ServiceTerms::daysLeft()` is the most whole days a service may still be given: extra time is offered up to it, and a
grant or a prize of more days passes the service by. A later deadline a panel reports is kept as the last moment
(`LocalTime::last()`), and the shop gives that service no more time.

**What a service gets** is `ServiceTerms`: pure functions of the row and the plan — `renewal()`, `grant()`, `extra()`,
`nextPeriod()`, `takeBack()`, and `preview()` for a checkout. `applyTerms()` sends them and records the answer with what
the change decides itself (`columns()`). Each change says whether its client ends up on: a renewal and an extra switch it
on; a grant too, unless support switched the service off; a new period, a relabel and a refund's take-back leave it as
the panel had it — but a client the panel switched off by itself as it ran out is switched on again when what is given
back runs it again (`onAfter()`).

### Three rules for work at once

1. **A change holds the service.** Renew, grant, extra, the next period, rotate, switch, move and delete run inside
   `holding()`: a `Core\Database\Lease` on the row, as long as one panel call may take (`holdSeconds()`), renewed before
   every call (`held()`). A second change waits a few seconds, then is refused with `ServiceBusyException` (409), which
   always means nothing is left half done: nothing was, or whoever has the service finishes it (a move). What a look on
   the panel says is worked on only while the service is still held once it answered (`read()`, `clientOn()`).
2. **A read only writes over what it read.** The sync and `inspect()` write through `apply()`: only if the row still has
   the same server, client and status, nobody holds it, and its copy is not fresher than this answer. So a list read
   before a renewal never puts older numbers back, and never marks deleted a service that moved meanwhile.
3. **What the panel took is always recorded.** A change that lost its lease after the panel accepted it (it stalled past
   its time) still writes the answer by the row's key and logs it (`record()`): undoing or retrying would apply it twice.
   Not over a service moved meanwhile, whose client is another one: that answer is dropped, and logged. A switch and a
   delete, which can be asked again, write nothing then (`heldYet()`): `ChangeUnsureException`.

### An answer that never came

A change that may have been done (`mayHaveBeenDone()`) is looked for on the panel, once, before anything else happens.
Which way it goes:

| The change | It is there when | Then | When the panel cannot say |
|---|---|---|---|
| Terms sent (a renewal, an extra, a grant, a take-back) | The client has them as sent (`took()`) | Recorded, as if answered | The failure as it came; the change stays [kept](#kept-before-it-is-sent) |
| A new client (`makeOn()`) | A client by that name has the quota, term and switch asked, nothing used | The sale is delivered on it: a retry would draw another name and leave this one behind | The delivery fails, its client's name [kept](#a-sale) for the next try, and told to the owner: the order's diagnosis, the main bot's «خطاها» (`ShopReports::clientMaybeLeft()`), the log |
| A move's delete of the old client | It is gone | The move stands; still there, the new client is taken back | The move stands and the old client is written down: taking the new one back could leave the customer with neither |
| A new link (`foundRotated()`) | The old link is no longer the client's, and the new one is | Recorded, answered as a success | `ChangeUnsureException` |
| A switch | The client is as asked | Recorded | `ChangeUnsureException`; asked again, it is made once |
| A delete | The client is gone | The row goes | `ChangeUnsureException`; the row stays |
| A counters' reset, a renewal's first step | The counters are reset | The renewal goes on: stopped there, the next try would count the emptied traffic as never used | It stops; the counters it was worked out on are kept with it |

Three traps:

- **A term comes back in the panel's words** (`tookTerm()`), so it is never compared for equality: a deadline within
  `TERM_SLACK` (5 minutes) for the panel's clock; from a panel that keeps whole days (`Capabilities::$wholeDays`,
  `$wholeDayTerms`), rounded up to its days; one started while the call was out, as a deadline. So does a quota from a
  panel that keeps it in steps (`Capabilities::$quotaStep`): `tookQuota()` takes one less than a step above the one sent
  for it — never one below, nor a limit for none —, and the row keeps the panel's number. A device limit above the most
  its panel holds (`Capabilities::$mostDevices`) comes back as none (`devicesHeld()`), and there the row keeps the number
  sold (`devicesOf()`), for a refund to take off and a move to carry.
- **Another link is no proof of a new link**: Marzban, PasarGuard and Zagros sign a new one into every answer. The panel
  is asked whose each link is (`findClientByLink()`); a panel that serves no link, or finds no client by one («پنل
  سفارشی», Zagros), cannot say, and neither can a connector whose rotation takes several writes and may have made some
  (`inPart()`: NX-Panel, W-UI, VPN-UI).
- **`ChangeUnsureException` is worded as "it may have been done"** by every door: the bot's `ServiceRotateUnsure`, the
  website's and the mini app's `CustomerSubscriptions::MAYBE_ROTATED`, support's `SubscriptionActions::MAYBE_DONE`, a
  customer's own delete's `MeteredGates::DELETE_UNSURE_CUSTOMER`. A new such change needs its words in all of them.

### A sale

`provision()` makes **one client on every inbound** of the plan's entry, so the customer has one link for all of them,
with the days, traffic and devices the order's gifts add in the same call (`Order::givenPackage()`); the order keeps as
delivered what was paid for (`delivered_bytes`, `delivered_hours`), which a prorated refund counts. The client is taken
back off the panel when it comes without what the server hands over ([below](#what-a-service-hands-over)), or when the
transaction that writes the row and completes the order fails. That transaction is tried again on a deadlock
(`Ledger::ATTEMPTS`) with the order read afresh each time, never with a second client.

**The client is written down before its panel is asked** (`KeptClients`: a sale's on its order, a free test's beside the
[gifts](#gifts-on-their-way)), so a process that dies in between leaves its name behind. The order's next try looks for it
and hands over the one it finds as it was asked, unused; when there is none, it makes it under the same name. A test has
no next try, and the clean-up takes its client off the panel. On a panel that sells packages the first try after such a
death stops without asking the panel (`SaleUnsureException`): the package may have been bought, so someone looks before
another is. The next, support's, asks the panel by the name, and buys only when the client is not there.

- What is kept goes only once the panel certainly has no such client (`forget()`): refused, or taken back. A panel that
  cannot be asked leaves the order failed, the client named to the owner once.
- What is found is handed over **as it was sold**, from what was kept — the plan may have changed since. A client there
  by the name but not as asked, or used, is another's: neither sold nor deleted, the owner told, and the pattern's next
  name taken. One a service of the shop has is left alone.
- **A process only slow, not dead, must not delete what the next one handed over**, both knowing the client by one name:
  `undelivered()` takes a client back only while the order is still as this delivery last wrote it.

### What a service hands over

`Server::delivery()` (`Providers\Enums\Delivery`, the server form's «تحویل سرویس») says what a customer gets: the link
(`Subscription`, what a server that says nothing gives), its configs alone (`Configs`), both (`Both`), the username and
password alone (`Credentials`), or the link and them (`SubscriptionCredentials`). `link()`, `configs()` and
`credentials()` say which parts, by explicit matches: a new case must be placed in each.

**`Subscription::deliverable()` is the one answer to what the customer is handed now** (`DTO\Deliverable`): the bot's
deliveries and its link button, the Store's `StoreSubscription` and the link's QR card all read it, so a server switched
to another delivery changes what every service on it shows at once. Its `configs` is null when never read and `[]` when
the panel gave none — two different sentences to the customer.

- **What a sale must bring.** On a server delivering configs alone, or a username and password, a client that comes
  without them is taken back (`NO_CONFIGS`, `NO_CREDENTIALS`). On a `Both` server the link carries every config, so the
  sale stands without them, and the owner is told on the order (`NO_CONFIGS_YET`, its diagnosis). A move holds its target
  to the same.
- **Configs are read in one place**, `ServiceConfigs`: `required()` for a new client, a move's target and a new link;
  `refresh()` for the customer's live look, support's sync and a claim, kept only while the row is still the one the read
  started from, so a new link that wrote its own meanwhile wins. `SyncSubscriptionsTask` never reads them: it would ask
  every panel for every client. An ended or switched-off service is not read either: its panel may give notice configs.
- **Credentials are kept in one place**, `ServiceCredentials::keep()`: a half read as blank keeps the one kept, since many
  panels never show a password again; an unchanged read writes nothing, each encryption being a new ciphertext. A move
  writes them null first: the previous panel's are never kept. Notices, emails and the report group never carry them.

#### The configs inside the link

A server that hands the link and no configs lets its customers open the configs inside it, each with its own link and QR
card («کانفیگ‌های داخل لینک», the owner's side in [Servers](Servers.md#the-configs-inside-the-link)), while
`Server::linkConfigs()` holds: `meta.link_configs`, on when absent. `ServerService::update()` carries it over while
another delivery hides its field, so one switched off stays off through another delivery and back.

`ServiceConfigs` decides, and every door asks it:

- `offered()` — may the customer open configs one by one, handed over or inside the link; `insideLink()` — are they the
  ones inside the link: the service Active and its link known.
- `opened()` — the configs the customer opens now. Handed ones as kept, read first when none are; the ones inside the link
  **read from the panel now, here alone** — never by a look, the sync or `refresh()`, so opening a service's screen asks
  its panel nothing for them. It answers the list as the row holds it afterwards, so what a customer picks from is what a
  tap finds.
- `kept()` — the same list as last kept, no panel asked, for whatever is drawn from a list already shown.

They are never part of `Deliverable`, whose `configs` means handed over; purchase messages and the deliveries of a move
or a new link never carry them.

### On a panel that sells packages

`ProviderRegistry::sellsPackages($server)` is the one question every surface asks; such a provider is a
`Contracts\PackagePanel`, and its inbounds are its packages (`InboundInfo::$package`, kept in `server_inbounds.package_*`).
The shop never sets a client's traffic or end there: the row takes what the panel answers, compared with nothing.

- **A plan's entry is exactly one package** whose terms are the plan's (`ServerSelector::matches()`: traffic at hundredths
  of a gigabyte, hours as days × 24, the same devices). `ServerSelector::package()` answers it, or the reason.
- **A sale** makes the client on that package; **a renewal** buys the package of the order's plan again
  (`renewPackage()`), with nothing queued and nothing to replace; **days** are the panel's to add
  (`PackagePanel::addDays()`, with `Capabilities::$addDays`). Traffic on top is refused, and a refund takes nothing back
  ([Internals: commerce](Internals-Commerce.md#payments)).
- **What may have been bought is never bought again unseen**: the order fails for support with `PACKAGE_MAYBE_BOUGHT`.
  - *A sale* has a client to look for, by its name alone, whatever its numbers: at once when the answer was lost, and
    again by the try support starts ([a sale](#a-sale)).
  - *A renewal or days added* have none: what they bought is the panel's to say (`bought()`). They are marked on the
    order before they are sent (`sending.package`); the mark found by a later try is a process that died before it
    recorded the answer, so that try fails the same way, and the next one buys.
- **Every door that sells, moves or gives asks first**, each with its own sentence: the plans, custom services, test
  accounts, extras, grants, prizes, moves, imports and refunds. A new way of changing a service must ask too.
- **The shop's credit** (`Services\PanelBalances`) is read after each sync into `meta.panel_balance`; a blocked one stops
  sales (`ServerReadiness::BLOCKED`). `ProviderRegistry::fingerprint()` leaves it out, so its writes cost no new sign-in.

### On a panel that holds no traffic limit

`Capabilities::$quota` is false for a connector whose panel cuts no client off at an amount of traffic (wg-easy), and for
a custom server whose recipe has a request that sets a user's terms without the limit (`CustomDriver::limitsTraffic()`),
so a server may become one, or stop being one, as its recipe is saved; `ProviderRegistry::holdsQuota($server)` asks it.
The shop switches no ordinary service off for its traffic itself, so only services of unlimited traffic live there. The
panels see it as `no_quota: true`, sent only where it is so: among a server's capabilities, in the connector's traits
and on the plan form's servers.

| What | Where it is refused | Words |
|---|---|---|
| A plan meeting a server (every sale, gift and prize of a plan) | `ServerSelector::sold()`, behind `choices()`, `offers()`, `resolve()` and `problem()` | `NO_QUOTA` |
| The plan's form | `PlanService::validateServers()`, the bot's `PlanServersScreen::unfit()`, the panels' `server-entries.tsx` | `NO_QUOTA` |
| A renewal by a plan | `ServerSelector::renewalProblem()`; `ProvisioningService::renew()` for an order paid all the same | `NO_QUOTA_RENEWAL` |
| Support's own numbers, and the delivery of any service built without a plan | `ServerSelector::builtOn($server, $bytes)` | `NO_QUOTA_BUILT` |
| A service its customer builds, bought or as a renewal | `CustomServices::never()` | `CustomServices::NO_QUOTA` in the owner's form; the customer reads `SERVER_UNAVAILABLE` |
| A free test | `TestServers::never()` | `TestServers::NO_QUOTA` |
| A move | `SubscriptionActions::unheld()`: the service's own limit, or an open renewal that brings one (`limitedRenewals()`); `ProvisioningService::moveHeld()` again once the old panel was read; `ServerSelector::moveTarget(limited:)` | `NO_QUOTA_MOVE`, `NO_QUOTA_OPEN_RENEWAL` |
| A whole server's move | `ServerMigrations::unheld()` before it starts; `SubscriptionActions::unheld()` for each service | `ServerMigrations::NO_QUOTA` |
| An imported plan | `PlanWriter`, which leaves the server off it and says so in the report | `NO_QUOTA` |
| Traffic on top | `CustomerExtras::refusal()`, `Grants::takes()`, `Rewards::takes()`, `SubscriptionActions::fits()` | `CustomerExtras::NO_QUOTA`, `NO_QUOTA_TRAFFIC` |
| A refund that would put a limit back | `RefundedDeliveries::untakable()`, before the order's gifts are taken and for the refund's button; `ProvisioningService::undoHeld()` as the last line | `RefundedDeliveries::NO_QUOTA` |

- **A sale and a renewal are judged by the plan's traffic**, a move by the service's own `traffic_limit_bytes`, whatever
  its plan says now. A metered service is sent to its panel with no limit, so it asks only for
  `Capabilities::$switches`.
- **A new door asks too**: anything that can end in a `ClientSpec::$totalBytes` above zero asks `holdsQuota()` before
  money moves, and says why in a constant of its own beside the package one. wg-easy's connector refuses a limit before
  it writes, as the last line. `QuotalessServerGatesTest` holds the doors above and the last lines behind them —
  `provision()` for a built order, `undoHeld()` for a service moved there while its refund was at work —, but for two:
  an imported plan (`CatalogStageTest`) and the website's (`QuotalessServerStoreTest`). Its fake panel would accept a
  limit, so each refusal it sees is the shop's.
- **Only a new limit is refused.** A server may come to hold none with limited services on it (a custom server's recipe
  changed): a take-back that leaves such a service on a limit, days, a queued period and a remake on its own server after
  a move cut short all send the limit it has. `ServerBecameQuotalessTest` holds them.
- **A paid renewal may still fail with `NO_QUOTA_RENEWAL`**, to be refunded, or retried once the service is on a server
  that holds a limit: a new order does not take the service's hold, so a renewal by a plan with a limit can be ordered
  while a move's panels are being called; and an order gives its plan's package as it is at delivery, so one that waited
  for its receipt fails when the owner gave its plan a limit meanwhile.

### Client names

`ClientNaming` names a client by the shop's pattern (`ClientNameSettings`; `DTO\ClientNamePattern` holds the variables,
one list for the setting's check, the naming and the panels' hint). A pattern must tell services apart: `{n}` or
`{random}`, or `{seq}` beside a customer's own variable. A counter moves only for a pattern that uses it; a name too long
is rendered again with its username shortened, then loses the rest of the pattern from its end, never the values of
`{seq}`, `{n}` and `{random}`, which tell names apart. A name so cut may be another customer's too, so once it is taken
its `{seq}` is drawn from the count that customers without a username share (`next()`).

- **The panel's own rule** (`Capabilities::$names`, a `ClientNameRule`) holds for every name: the shop's own are `fit()`
  to it, a typed one it would refuse is refused at the checkout, and an order's name it would refuse — the order
  delivered on another server — gives way to the pattern. A panel may want a prefix before every name (X-Panel's `xp_`):
  the shop's own are cut to the room it leaves (`room()`), and a typed one is put under it as it is read (`asTyped()`).
- **A buyer's own name** is one rule for every door: `requested()` — the pattern, a random name, or the typed one
  (`[A-Za-z0-9_-]{3,32}`, free on that server). It is part of the order's shape: the same purchase with another name is
  another order. A website's random name is worked out from the customer and the request's key, so two requests with one
  key ask the same name.
- **The shop knows only the names of the services it keeps**, so a panel may refuse one for a client made there by hand.
  `ProvisioningService::named()` then tries the pattern's next, `NAME_TRIES` (10) in all. A 409 is a taken name without a
  look: PasarGuard 5 hides another admin's user from an admin limited to its own, so a look would find nothing. For a
  name that was cut the next is drawn from the shared count at once (`next()`'s `$takenOnPanel`): many sales at one
  moment, cut alike, would else ask `_1`, then `_2` in step until the ten names ran out.

## Operations from the screens

`SubscriptionActions` is the subscriptions screen's operations, for both panels, the bot's management and the website's
admins: sync, extend, switch off and on, move, delete. `allowed()` says what the state allows; the same rules then refuse
a request made anyway. Who asks matters:

- **Leaving a client on its panel** (a delete or a move that does not contact an unreachable panel) is the owner's call in
  the main shop; anyone else may do it only while that panel is in backoff — a client left on a working panel would be a
  second service nobody paid for. For a move, the server an earlier one was cut short on the way to counts too
  (`waitsForSilentServer()`): the clients left then are removed by themselves.
- Panel work asked from an agent's shop or by the website's admins is rate-limited per shop (60 a minute), so no shop
  floods a panel every shop depends on.
- Traffic added to an agent's customer's service comes out of the agent's pool (`TrafficPool::extending()`).
- A shop admin never changes their own service.

**A delete waits for the service's orders.** `delete()` is refused (`OPEN_ORDER`, naming the order) while an order of the
service is not finished with (`Order::OPEN`: unpaid, being delivered, or failed and waiting for support): it would have
no service left to deliver to. It asks under the service's row lock — the lock an order for it is opened under —, before
the panel is touched and again as the row is removed; an order opened in between keeps the row, marked deleted.

**A move creates the new client first and deletes the old one second**, so a failure at any step leaves the service where
it was (`MoveException` names the step; `errors.previous` is the screen's cue to offer leaving the old panel out). Every
client a move leaves on a panel — the old one it did not delete, a new one the target would not take back — is written to
`migration_leftovers`, the old one in the transaction that points the row at the new client, and removed once that panel
answers ([below](#moving-a-servers-services)): the customer still has its link.

### A service paid as it is used

A service with `metered` true ([the meter](Internals-Commerce.md#pay-as-you-go)) is metered in `ProvisioningService`,
where its usage is learnt:

- **Every read** of its client moves its meter on in the statement that keeps the answer. A change that lost its hold
  leaves the meter alone, for the next read to go on from.
- **Gone and there again**: a panel put back from an old backup loses a client, a newer one brings it back. A row whose
  panel said "not found" stays in the meter's read for `BACK_WITHIN_SECONDS` (3 days) and is taken back as soon as the
  panel shows its client. Until `backUntil()` no timer removes the row: a client there again after that would run for
  nobody. A row the shop itself took off its panel has no `last_synced_at`, and never comes back.
- **Its switch** is `Subscription::runs()` wherever one is sent: support's switch and the meter's are apart, and either
  keeps the client off. Switched on, it is sent with no cap and no end: one set there by hand would cut it off again.
- **Its delete** reads its last usage and charges it first, so a panel that does not answer refuses the delete
  (`MeteredGates::PANEL_DOWN`), and its client is never left on the panel. A customer deletes their own through
  `deleteOwn()`.
- **A move** charges what the old client used before the new one is made; a rescue does not charge what it could not
  read. The target must switch clients (`Capabilities::$switches`).
- **Passed by**: grants and mass gifts, prizes, reminders, automatic renewal, transfers, and the removal of ended services
  — but for one whose client is gone from its panel.

## Service transfers

«انتقال سرویس» is `ServiceTransfers`, one rule for the bot, the website, the mini app, the panels and the website's
admins.

- **What may go** (`transferable()`): no free test, none paid as it is used, its client still on its panel.
- **A customer** gives only their own service, while the shop allows it, never while an order of it they made is open —
  a failed one included: once the service changed hands it could never be delivered —, and is rate-limited. Support is
  refused only its own service and taking one itself.
- **The recipient** is found by `Users\Services\CustomerLookup::find()`, the lookup wallet transfers share. A refusal about
  the service is under `status`, one about the recipient under `telegram_id`.
- **The change** takes the service's lease as a change on its panel does: a delivery under way, which checked the owner as
  it began, makes it refuse with `BUSY`, so a paid order of the giver's never lands on the new owner's service. Owner,
  status and open orders are checked again under the row lock, and the owner's columns written with the report.
- **After the commit** the previous owner's unpaid orders of it are cancelled: they could no longer be delivered. One
  whose money may be with support stays, and fails at its delivery for support to give it back.

**A change of owner is one path**, for a transfer and a claim by its link: `ProvisioningService::newOwner()` is what the
row takes (the owner, «تمدید خودکار» off, the customer's own name for it and the reminders' marks cleared), then
`relabel()` puts the new owner's Telegram id and comment on the client, everything else as the panel had it. `relabel()`
never fails the change: a failure is logged, and the next change of the service writes the owner anyway. A merge of two
accounts and a Telegram account linked or taken off relabel too.

## Renewals, extras and reminders

### A renewal

A renewal is of the service's own plan, another of its server, or a package its customer builds, at today's price, by a
`RenewalMethod`. `ServiceTerms::renewal()` is the arithmetic:

| Method | Time | Traffic |
|---|---|---|
| `Extend` | Carries the days left | Carries what is left only when the admin says so (`RenewalSettings`); else the plan's traffic is added at once and its cap queued for the end of the paid period |
| `ResetTraffic` | Carries the days left | Counted afresh |
| `ResetTime` | Starts again now | Carries what is left |

- **A queued period** (`period_ends_at`, `next_period_bytes`, `next_period_ip_limit`) is what a running service's renewal
  brings later; `NextPeriodTask` begins it. Neither reset queues traffic, and either drops what was queued. Days given or
  bought, and a deadline moved on the panel, move it with them (`ServiceTerms::grant()`, `extra()`;
  `ProvisioningService::mirror()`) — never on a renewal's own read, where the move may be that very renewal. One whose
  end has passed has begun, though the task has yet to start it: it is begun before anything is added (`begun()`).
  Beginning one takes two writes to the panel, the counters emptied and then the terms, and what was used is counted once
  wherever a try stops: the row's counters go to nothing before the panel's do, and a quota the panel took unrecorded is
  known by being the one queued (`periodUnseen()`). The counters are emptied once, whatever refuses the terms after it: the
  period is kept before its reset is sent (`KeptGifts::keepPeriod()`), and a later try that finds them emptied — it is
  kept so, or the panel's count is below what it was (`periodEmptied()`) — sends the terms alone, what was used since
  being the new period's.
- **A renewal's devices are its package's, whatever the service had**: extra devices last as long as the period they were
  bought for. A running service goes on with the period in use, so the package's limit is queued behind it; any other
  service takes it at once and stamps `ip_limit_reset_at` — but one waiting for its first connection keeps the devices
  bought for its term on top, since its term runs on.
- **The method is part of the order's shape**: a renewal by another method is another order.
- **The first connection** of a service renewed while it waited sets `period_ends_at` before the deadline by those
  renewals' hours (`firstPeriod()`), so they are ahead of the first period until it ends.

### The renewals ahead are replaced

A renewal counts the period in use and the one it buys, so the renewals of the service already delivered whose period has
not begun are taken off by it, and their money stays the shop's.

- **What is ahead** is `CustomerRenewal::ahead()`, worked out from the row and the orders as they stand, never kept: a
  running service's renewals queued behind the period in use; for one still waiting for its first connection, every
  renewal since its term started. None for a service that ended or never ends, nor on a panel that sells packages.
- **The customer sees it first.** A door shows `replaces()` with its `fingerprint`, carries the fingerprint on its pay
  button or in its request, and compares it as the order is opened; the order keeps the ids shown (`replaces_seen`).
- **The preview and the delivery are one composition**, `TakeBacks::renewed()`: each renewal ahead taken back as
  its refund would, the latest first (`dropped()`), then `ServiceTerms::renewal()` on the row they leave.
- **The delivery** asks `ahead()` again under the service's hold. One not in `replaces_seen` — two checkouts open at
  once — is `RenewalAheadUnseenException`, before any panel write: nothing is renewed, and `OrderService` puts the payment
  in the wallet ([Internals: commerce](Internals-Commerce.md#orders-and-the-checkout)). Else there is one panel write, and
  in one transaction each replaced order gets `taken_back_at` and `replaced_by`. A replaced order stays fulfilled: no
  wallet line, no cashback, loyalty or commission taken back. In an agent's shop the replaced renewals give the traffic
  they had left back to the agent's pool in that transaction, and a renewal the pool would not then cover is refused
  before the panel is asked (`poolHolds()`; [Internals: commerce](Internals-Commerce.md#agency)).

### Kept before it is sent

A renewal, an extra and a refund's take-back go through `sendKept()`: the whole change is saved on the order before the
panel is asked (`orders.sending`: the terms, the counters it was worked out on, what it writes on the row and on other
orders).

- **A try after a dead process** looks on the panel (`holds()`). There: it is recorded as kept, nothing worked out again
  (`recordKept()`). Not there: worked out afresh, from the counters as they were before a half-made try reset them
  (`uncounted()`).
- **The terms there, the client left off** (`leftOff()`: a renewal's or an extra's terms are on the panel, but its
  client is off, with nothing used up, and support did not switch the service off): the panel took the terms and not the
  switch. Worked out afresh they would be given twice, so the try sends the kept terms once more as they are, switched
  on and with no counter reset (`landKept()`, `sendAgain()`), then records them. A resend that fails leaves the order
  what it kept, and never marks it `refused`: the next try would add the change on top of itself. A term that a panel
  starts as it is given, and that went by meanwhile with not a byte used, was never the customer's: it is sent again
  too (`lapsedUnused()`).
- **What the client would look like anyway proves nothing.** A change that leaves the terms as they were is kept as `same`:
  the traffic reset of a service that never ends, its quota the same again. Then only counters started afresh say it was
  made, and one that resets none is taken for not there: sent again, it adds nothing.
- **Kept only while it is this process's to send** (`mark()`; a sale's client too, `markDelivery()`): one statement asks and
  writes. A process asleep past every limit writes nothing over what the one that took its order is sending, nor does that
  one send again what a process only slow delivered after all: it stops with `DeliveryTakenOverException`.
- **The customer is whoever the order says once the panel answered** (`Order::belongsNow()`, `ownerOf()`): their account may
  be merged into another while the panel is asked.
- **Every other change of the service settles it first** (`settle()`): one the panel holds is recorded; one it does not is
  left to its retry and marked `passed`, so the same amount added by hand is never taken for it; one still being worked is
  `ServiceBusyException`. A rescue, and a delete that leaves the client on its panel, must not ask that panel and skip
  this; a move drops what was kept, of a client no longer the service's.
- **A change left off is finished first too** (`made()`), a gift's as an order's: the change at hand sends the kept terms
  again before its own, and when that fails it fails itself, marked `beforeWrite()`, the earlier one still kept. Three
  send nothing: a switch-off, which records it once the switch is made, the service staying off, and is told as made
  whatever breaks after it; a delete, which leaves an order failed, its money to be given back whole; and any change of a
  service support switched off, where the terms are recorded and support's switch stays.
- **A refund of a failed renewal or extra asks the panel first** (`hasUndelivered()`, through
  `RefundedOrders::undelivered()`), and is refused with `RefundedDeliveries::HELD` while it holds the terms: delivered by
  its retry, the order's refund takes them back. A renewal on a service support switched off is refused with `HELD_OFF`:
  its retry is refused while the service is off, and switching the service on delivers it. A panel that cannot be asked
  never holds the money back: the log says so.
- **What is kept is read under the hold** (`keptNow()`), never from the order as it was before the wait for it: the change
  waited for may have marked it `passed`, or a move let go of it. One certainly not made is `refused`, and is never looked
  for either (`maybeSent()`).
- **Reads leave the queued period alone** while one is pending.

A take-back's switch is not compared, nor that of an extra on a service support switched off: the client may be off on
purpose. So a take-back that the panel took while leaving the client off is recorded with nothing sent again, and the row
looks healthy; switching the service off and on in the shop puts it right. Four cases the panel cannot settle:

- Days bought for a service waiting for its first connection count as there when the client connected later, after the
  first try, than as many days as were bought.
- A traffic reset that was made, then used as much again before the retry, is made once more.
- A term started as it was given is given once more when its client was on after all and its customer used nothing in all
  of it.
- A running service's renewal or extra days, kept as an end date, have nothing left to send once that date is past: they
  are recorded, though a client left off had nothing of them. Support refunds the order, or gives the days again.

**After a rescue a person decides.** A move that leaves the old panel out asks it nothing. Where that panel had taken a
failed order's terms and a sync had already copied them to the row, the new client is made with them, and the order's
retry would add them again. The row is no proof that the panel took them — a first connection, or a change made by hand
on the panel, can look the same. So the move marks such an order (`rescued`, `forgetPending()`), and its first retry
stops with `RESCUED_MAYBE_GIVEN`, asking no panel (`askFirst()`). Support looks at whether the
service's traffic, end and number of devices already hold what the order gives, and presses «تلاش دوباره برای تحویل»
again only when they do not: that retry delivers ([Servers](Servers.md#moving-its-services)). A refund of such an order
is not stopped: it goes through with a warning in the log (`maybeCameAlong()`), so support looks before it too.

### A refund's take-back

`ProvisioningService::undo()` takes what a renewal or an extra gave, as far as the service still has it, and gives back
what a reset replaced beyond what it gave; what that is, `TakeBacks` works out from the rows alone. **A service's renewals and extras, refunded in any order, leave it exactly
where it was**: `RefundsInEveryOrderTest` refunds them in every order, and is the first test to run after a change here.

What an order gave is kept on it as it is delivered ([the columns](Database.md#kinds-of-data)), since the plan may change
later:

| Columns | What they say |
|---|---|
| `given_hours`, `given_bytes` | What it added, signed: a reset that replaced more than it gave (a week in place of 25 days left) gave less than nothing, and its refund gives that back |
| `gave_plan`, `gave_term`, `gave_quota`, `plan_was` | It gave a plan, a term or a quota to a service that had none; the plan it replaced |
| `term_was`, `expires_was`, `quota_was` | What a package without a term or a quota ended |
| `reset_term`, `reset_traffic`, `reset_ip_limit` | What it started afresh |
| `given_ip_limit`, `ip_limit_was`, `ip_limit_queued`, `ip_limit_reset_was` | The device limit it set, at once or queued, and what stood before |

- **What a later order started afresh is not there to take**: it is handed on to the first such order still standing,
  whose own refund takes it with its own.
- **What only the last renewal standing may undo** — the plan, a term or a quota given or ended, a device limit set at
  once — goes back once none delivered after it stands, and passes to the next one until then.
- **Nothing left to take**: the panel is not asked, `undo()` answers false, and the refund's message names no service.
- **A renewal a newer one replaced** was taken off by that one: its refund is the money alone, whatever the service is now.

What a refund leaves as it finds it: the queued period a `ResetTime` dropped, the traffic left of a period whose time ran
out, and days support gave since (a grant is no order to refund). A claimed service that a renewal gave its plan goes back
to having none, so it never ends, or is unlimited, again.

### The renewal's doors

`CustomerRenewal::preview()` is the one every checkout goes through: the bot's, the website's, the mini app's, a
reminder's «پرداخت دوباره». It answers a `DTO\RenewalPreview` — what it renews with, today's price, what it replaces, the
service afterwards —, or null; `refusal()` then says why, in `Enums\RenewalRefusal`'s order, and the doors only put it in
their words.

- **The window** (`window()`) is asked of the period in use: so many days before its end, or so much of its traffic left,
  what the renewals ahead gave left out. An ended service is always open. The lists do not ask it: the tap explains.
- **Another plan** («تغییر پلن در تمدید», on by default) is one sold on the same server on the same inbounds as the
  service's own plan, or any on a server sold whole: its client stays where it is. A service without a plan picks one, or
  builds a package.
- **A page of services** asks each question once for all of them (`aheadFor()`, `replacesFor()`, `plansFor()`,
  `planChanges()`, `pickable()`). A new question of the single service needs its page form: `RenewalBatchFormsTest` holds
  the two to the same answers.

### Automatic renewal

`AutoRenewal` renews from the wallet, within the admin's days of the deadline, a service whose customer switched it on, by
the admin's default method; the customer's window does not hold it back.

- **A deadline is renewed once.** `claim()` makes the order under a lock on the service's row, only while the switch is
  on, the customer the same, the row still due, no renewal of it open or delivered since this deadline's renewal could
  begin, and none ahead. So two runs never charge twice, and a panel that kept its own deadline starts no loop.
- **The panel is read first**: its deadline is the truth. By `ResetTime`, which throws away the term left, it waits for the
  last run before the deadline (`lastRunMinutes()`: the task's interval and 5 minutes).
- **What renews itself** (`renews()`): a plan offered in renewals, with a term of at least the window — a shorter one would
  be due again at once —, its currency's rate usable, its price within the wallet's bounds. The switch of any other is not
  offered, and its customer is reminded of the end instead.
- The plan is read again at each service's turn, so a run charges its price at that moment. A short wallet is told once a
  window (`renewal_notified_at`). A capped gift's row is locked before the service's, the order every ordering takes.

### Extras

`CustomerExtras` sells traffic, days or devices (`Enums\ExtraKind`, each its own `OrderType`) at the plan's or the shop's
price list. `refusal()` is the one rule of what a service can take, asked at checkout and again at delivery against the
panel's numbers. Devices need a panel that holds an IP limit; they are priced for 30 days (`ExtraOffer::PERIOD_DAYS`) and
charged for the whole days left of the period in use, rounded up once to whole Toman, so every door quotes one price. Days
for a service whose time ran out start a new term from its next connection, which the order keeps as a renewal's restart.
An agent's pool pays for traffic alone.

### Reminders

A mark on the row (`expiry_reminded_at`, `traffic_reminded_at`) is claimed before a reminder goes and cleared once the
service is back under its threshold, so each goes once per approach (`ServiceReminders`). What renewing early brings
(`Rewards\Services\EarlyRenewals`) is said in the reminder, on the bot's screen and in the Store API's `early_renewal`,
judged by what the checkout is judged by (`GiftPromises`): nothing is told that an order would not give.

## Grants

`Grants` gives days and traffic to many services: a server's «افزودن زمان و حجم» or the [mass gift](Broadcasts.md#the-mass-gift).
When it is issued, each service in its audience is written down once — a row of `grant_shares`, unique by grant and
service — in the `GrantPart` of the server it is on. A part is worked **one service at a time** by whoever holds its lease
(`Core\Database\Lease::work()`): the open screen, a few seconds a request, or `GrantsTask`. Each service is claimed
(`reached_at`) before its panel is touched, so none is given twice.

- **A service that moves meanwhile stays in its part**, and is given on whatever server it is on when its turn comes: a
  part reads its own rows, never "who is on this server now", so nobody is given twice or missed for having moved, and
  granted, skipped and failed add up to `total`. `moved` says how many were on another server by their turn. One being
  moved at that very moment (held, or its client gone while its row stands) is come back to.
- **What is out of reach waits by itself** (`GrantTurn`): the services on a silent panel are left for a later turn and the
  part goes on with those on other servers; a cut move whose target is silent leaves that one service. The part says why
  in `waiting_reason`, naming the server when it is not its own, and stays running until each had its turn.
- **Who gets it** is decided at each service's turn, by the audience as it is then and the panel's word: running, not
  switched off, not waiting for the first connection unless ticked, not one the days would carry past the last day, no
  free test, none paid as it is used. A service that existed then and came into the audience since — a customer put in
  the group — is written down as its server's part runs out (`joined()`); not for a grant to one server.
- **A failure is counted, not retried**: only a panel out of reach before the request went waits. One nobody can say of is
  counted failed and settled later (below); found on the panel, it is counted given after all and its customer told.
- **One running part per server** is the database's rule (`running_server_id`, a generated unique column). MySQL cannot
  cascade on such a column, so `ServerService::delete()` removes a server's parts itself.

### Gifts on their way

A paid change is kept on its order while it is sent; days and traffic given as a gift — a spin's prize, a draw winner's, a
service's share of a grant — have no order, so `KeptGifts` keeps each until it is known what became of it: a row of
`kept_gifts`, in no backup and gone once it is known (that a grant has reached a service is its share's to keep, for
good). What it is of is a `DTO\GiftFor` (its kind and id, and what writes it down as given).

- **Begun** (`begin()`) before anything is spent on it: with a grant's claim of the service, or in the transaction that
  makes the spin or the winner (`Rewards::owe()`). So no moment leaves a prize nobody looks at. A prize that goes to no
  service — Toman, a plan — is kept there too, with `subscription_id` 0
  ([a prize nobody can say was given](Internals-Commerce.md#rewards)).
- **Sent** by `ProvisioningService::grant(…, $for)`: the terms are kept with it first, and the transaction that records the
  panel's answer takes it and runs `GiftFor::$given`. Once it was sent, a failure that may have been done is a
  `GiftUnsureException`: the gift stays, `unsure`.
- **Whoever takes it counts it and tells its customer** (`KeptGifts::take()`, in the transaction that writes what became
  of it). A process asleep at the panel while the task settled its gift still records the panel's answer on the service,
  but `grant()` answers false: a grant counts nothing more, a prize is said as it was settled, and nobody is told twice.
- **Settled** later by its giver's task — `GrantsTask` for grants, `GiveGiftsTask` for prizes
  (`Rewards\Services\HeldPrizes`) —: `fateOf()` looks on the panel and answers given, not given, or null for days a
  package panel may have sold, which cannot be looked for and are support's. An unsure one is asked about 5 minutes
  after its panel fell silent (`created_at` is that moment then); one whose process said nothing more, `LONGEST_SILENCE`
  after it began. A process that had only stalled finds its gift gone and sends nothing. What an agent's pool gave is
  kept with the gift in the draw's own transaction, and goes back once, by whoever took the row (`take()`), with the
  spin's cost. **No days or traffic are ever added anew here**: a gift whose terms the panel took while leaving a
  running service's client off is sent once more as it was kept, switched on, as an order's is
  ([above](#kept-before-it-is-sent)).
- **Another change of the service meanwhile** settles it first, and marks one the panel does not have `passed`, as it does
  for an order's change.

The limits of the look: days for a service still waiting for its first connection, and a client edited on its panel by
hand in between, may be judged wrongly.

## Moving a server's services

`ServerMigrations` is a server's «انتقال سرویس‌ها»: every shop's services on it moved to another server, each by
`ProvisioningService::move()`. A job covers the services on the source when it was started (`upto_subscription_id`) and is
worked one at a time past a cursor, by the open page or `MigrationsTask`. The database allows one open job per source
(`open_source_id`, a generated unique column). Nothing moves from or onto a server that sells packages.

- **migrate** reads each client on the source; a source or a target in backoff holds the job at that service
  (`waiting_reason`).
- **rescue** never asks the source: the row's last synced numbers are carried, and each old client is written to
  `migration_leftovers` in the transaction that moves the row.
- **The leftovers** — a single move's too — are removed once their server answers (`removeLeftover()`, which holds the
  leftover's service meanwhile). A move's new client is one of them from before the target is asked for it until the
  service is pointed at it (`makeMoved()`), so a process that dies in between leaves it to be removed; the hold keeps a
  move at work from losing its own. A client by a name some service has there again is only forgotten, on any server of
  that panel (`Server::ofItsPanel()`: a panel added twice). Those not tried yet go first, so clients a panel keeps
  refusing to delete hold up no other. The hold is renewed after that look, right before the delete, so a clean-up that
  stalled past it deletes no client of a service that moved back meanwhile.
- **A move is past undoing once the old client is about to go**: from there the new one may be all the customer has. So
  it is written down on the service first (`subscriptions.moving`, `DTO\KeptMove`: the new client, and what its panel may
  not show again — encrypted). A process that dies before the row is written leaves it for whatever comes to the service
  next — a change, its screen, its server's sync, the clean-up of the leftovers, the job's next worker —, which finishes
  the move before anything else (`settleMove()`): the target is asked for the new client, the row pointed at it, the old
  client written down to be removed or found gone, and the customer sent the new link. A target that does not answer
  stops the change, and the service is never marked deleted meanwhile (`written()`); a new client that is not there any
  more leaves the service where it was, when its own panel still has its client. On neither (`goneFromTarget()`), the owner
  is told once and the service takes no change but its rescue and its delete, until it ends.
- **A move is landed only by whoever holds the service** (`land()` asks in the transaction that writes it). A mover that
  slept past its hold at the old client's delete stops with `ServiceBusyException`: another finished its move, and may
  have moved the service on.
- **A rescue is the way out** of a target gone for good, and of a client on neither server (`settleOrLeave()`): it goes on
  from the row's last numbers, and the cut move is let go only as the rescue lands, its client left among those to remove.
  Then alone may it be to the service's own server, for a shop that has no third: its client is made anew there under the
  next name. The rows say when to offer it (`isCutShort()`, the API's `move_cut_short`); a move that landed, its customer
  still to be told, is no such case, and a client made beside that one would be a second service. A server a service is still moving to is not deleted (`movingOnto()`). A kept move that no longer
  decrypts is known by the leftover it made: it is finished only once the service's own client is gone from its panel.
- **The customer is told, once.** The transaction that lands a move keeps in the same column that they are still to be
  (`KeptMove::landed()`), and `CustomerNotifier::serviceMoved()` clears it once they were. The next to come to the
  service tells them when five minutes went by without it (`TOLD_WITHIN`): whoever moved it died in between. Whoever calls
  `move()` and tells the customer says so (`$tells`; a job's `notify`). The next move before that carries it on
  (`KeptMove::owed()`), whether it lands or not.
- **`pause()` and `toRescue()` write the status or mode alone**: the holder stops at its next step, yet still puts the
  cursor back on a service it must come back to. `cancel()` frees the lease too.
- **What a failure does**: a target that can take no more fails the job; the plan's inbounds missing there fails the
  service alone; a panel that could not be worked with holds the job; a service whose own state passes it by is `skipped`;
  one whose process was killed is counted failed by whoever takes the job over (`cutShort()`), never tried again unasked —
  or, past undoing, finished then and counted moved.
- **Each service is counted once.** The job keeps the one it has in hand (`carrying`, from its claim): counting it passed
  by or failed lets it go in the same statement, so a worker taken for dead that comes back counts nothing, and
  `cutShort()` looks only at one still in hand.
- The owner's job moves an agent's services onto a server kept from that agent's shop too: that list binds the single
  moves of anyone but the owner.

## Test accounts

A free test account («اکانت تست», [Test accounts](Test-Accounts.md)) is a service with `is_test` set and no plan, given by
`TestAccounts`.

- **The quota** (`TestAccountSettings`) is judged by `admit()`: newcomers only, a customer's tests for good or within a
  window, the shop's cap a day of its clock. A bot admin passes all three, though their tests count towards the cap. Each
  refusal is a `TestAccountRefusedException` with its `Enums\TestRefusal`.
- **Judged under a lock, claimed before the panel is asked.** `claim()` locks the shop's row while there is a cap a day
  (else the customer's), judges again and writes the `test_accounts` row with `issued_at` null, so of two taps one is
  refused. A failure deletes the claim; one whose process died is deleted by the clean-up after 30 minutes, and its
  client, kept in `kept_gifts` as kind `test` with no service (`KeptGifts::keepTest()`), is taken off its panel once that
  process is surely dead (`dropUnmadeTest()`). One that had only stalled, longer than `LONGEST_SILENCE`, hands nothing over
  when it wakes: the claim is issued by an update that asks both (`stillClaimed()`), else the client is taken back.
- **The terms are the server's** (`TestServers`, `servers.test_*`), and it is **made like a sale**: `provisionTest()` goes
  through the same `create()`, with no IP limit.
- **An agent's pool** is drawn in the transaction that writes the service row, so a test that falls through draws nothing.
- **What a test never gets is decided where each feature picks its services**: renewals, extras, reminders, grants, prizes
  and transfers each leave `is_test` out, and a new feature must too. It does take room in the server's capacity, and it
  is never a purchase.

The `test_accounts` row outlives its service, so the quota still counts a removed test; `AccountMerger` moves the rows to
the account that stays.

## Services added by their link

A customer claims a client made by hand on a panel by sending its link ([Services added by their link](Service-Claims.md)):
`ServiceClaims::claim()`, in the main shop.

- **The link** is read by `Providers\DTO\ClientLink`: a subscription link's path parts, or a config's credentials. **Whose
  client it is** is each connector's to say (`ProviderInterface::findClientByLink()`). Something equal to the client's own
  name is no secret and matches nothing.
- **"Not found" is said only when every panel answered**; with one in backoff or failing, the customer is told to try
  later. A client of any `subscriptions` row — of any server of that panel, in any shop — is someone's already; the
  customer's own row marked `deleted` is replaced, its plan and «تمدید خودکار» carried over.
- **What a claim must never do is make a second service of one paid for**: a client a move left behind is refused as the
  service it was, and a client of the customer's own that was paid as it is used never comes back as a free one.
- **The row** is `ProvisioningService::adopt()`: as a sync would write it, no plan, the panel's IP limit kept so a later
  update does not wipe it, `starts_at` null since the panel does not say when its clock started. One that ended comes
  `expired` with `ended_at` the claim, so the automatic removal counts from it. An import of another bot adopts through the
  same function ([Architecture](Architecture.md#imports)).
- **It renews on a plan its customer picks** (`CustomerRenewal::picksPlan()`), on a server full or switched off for sales
  too: a renewal makes no new client.

## Freezing a server's services

`ServerFreezes` is «توقف سرویس‌ها». The freeze is the server's (`servers.frozen_at`), and its services follow it. What the
code calls frozen, the screens call «متوقف‌شده».

**Time.** A service is `SubscriptionStatus::Frozen` from the moment its server is, and `subscriptions.frozen_at` says since
when. `starts_at`, `expires_at` and `period_ends_at` stay in the database as they were at that moment, and the model reads
each moved on by the time since (`Subscription::at()`). So what is left is the same whenever it is asked, and no task has
to write it forward. A change that writes those dates writes `frozen_at` with them, to the moment they are of
(`termAt()`, `ProvisioningService::frozenFrom()`).

Once it runs again its dates are later by the time it stood still, and the moments kept beside them are not: when an order
was delivered, the end a renewal replaced (`orders.expires_was`), when the device limit was last set. So each freeze is kept
in `subscriptions.freezes`, and `Subscription::frozenSeconds()` says how long the service stood still since a moment. Code
that puts such a moment on the term adds it, as `RefundQuotes::onTerm()` and `TakeBacks` do. `Subscription::momentOf()` is
the other way round: when a date of the term, as it stands now, came. Code that compares a stored moment with such a date in
a query asks it — whether a deadline was renewed already, or its short wallet told of (`AutoRenewal`) —, and so does code
that keeps one: the end of a period as its mark (`countPeriodAfresh()`), and as the moment its devices went with it
(`ServiceTerms::periodOver()`). Two stored moments are compared with each other as they are.

A panel that keeps an end as a day (`Capabilities::$wholeDays`) rounds it up as the service runs again, so its dates move
on by up to a day more than it stood still. That is kept with the freeze (`Subscription::roundedUp()`), and both methods
count it.

**Which services a query means:**

| Ask | For |
|---|---|
| `Subscription::active()` | Work on a service that runs: the sync, renewals, reminders. Frozen ones are left out |
| `Meter::services()` | What the wallet pays for: every metered one still on its panel, frozen ones too, whose use until they are off is counted |
| `Subscription::inForce()`, `isInForce()` | What a customer has: counts, lists, a server's capacity. Active and frozen |
| `runs()` | Whether a change sends its client switched on |
| `runsElsewhere()` | The same on another server, which has no freeze of this one: a move asks it |

**The work** (`run()`, by the server's open page or `ServerFreezesTask`):

1. `mark()` marks every running service of a frozen server in one conditional `UPDATE` a batch. One that a change holds, or
   that is being moved, is left for the next run; so is one sold in the same moment.
2. `work()` asks each panel for its services in turn, those never asked for first. Each is claimed by `freeze_tried_at`
   before the panel is asked. A service the panel refuses waits ten minutes, named in `servers.freeze_failure`. When an
   answer never comes, one more service is asked for: if the panel answers about that one, the first waits as a refused one
   does; if not, or if the panel was never reached, the server's turn ends.
3. `tell()` tells the customers, claimed by `freeze_told_at`, so nobody is told twice. Who was not told of the freeze is
   not told of its end.

**On the panel** (`ProvisioningService`):

- `freeze()` reads the client, switches it off and reads it again, so what was used until then is counted
  (`frozen_off`). A server frozen again before all of its services ran has each of them looked at again: the panel may have
  switched one on, its answer lost.
- `thaw()` sends the service's own terms as they stand now (`ServiceTerms::standing()`) with the client switched on, and
  writes the dates with the panel's answer. Until then the service stays frozen and loses nothing, however long the panel
  takes. A panel that answers with the client off still is one that refused it.
- `syncFrozen()`, in the sync, finds the clients that are on again in the panel's list — the panel put back from a backup,
  or switched there by hand — and has them switched off anew. A panel that lists no clients is not asked.
- In between, the panel still counts down to the end it was last sent. So a read takes its traffic and never its dates
  (`mirrorFrozen()`), except for a service whose first connection came before it was off.
- A renewal, an extra, a gift or a take-back delivered meanwhile works on what is left now and leaves the client off. A
  service that had ended runs again by such a renewal until the next `mark()`.
- A service whose client is gone from its panel leaves the freeze as deleted, with what was left of it on its dates.
- A metered service its wallet keeps off stays off, its days off counted from then; its customer is told so if the wallet
  ran out during the freeze (`thawed()`).
- A move ends the freeze for that service: its new client is made running, and the row leaves the freeze in the same
  transaction.

**What is refused, and where.** `ServerReadiness::verdict()` — can the server take a client — has the freeze;
`saleVerdict()` adds «بستن خرید». Every door that sells asks `saleVerdict()`; a delivery of what was paid, and a move, ask
`verdict()`. So closed purchases never hold up a paid order, and a frozen server takes no client at all. Renewals ask
`CustomerRenewal::heldBack()`, over `Server::renews()`. Extras ask `CustomerExtras::refusal()` at the door and
`undeliverable()` at the delivery, which a freeze does not stop.

**Where it is refused**: a panel without `Capabilities::$switches`, and one that sells packages (`refusal()`).

**Known limit.** A client switched off by hand on its panel is switched on with the rest: the panel does not say who switched
it off.

## The automatic removal

`ServiceCleanup` is the one rule of when the shop removes a service by itself: `ExpiredServicesSettings` (off by default:
so many hours after a service ended) and `TestAccountSettings` (so many hours after a test ended, or so many days after
one was made and never connected, not counting those it stood frozen). A service support switched off is never removed.

- `removesAt()` says when a service goes, for every screen; open orders are left out of it, and the removal itself waits
  for them.
- `due()` lists the current shop's, at most 100 of each rule, none with an open order; those on a server whose last contact
  failed come last, so one down for good never fills the batch.
- An ended service whose server does not renew — its renewals closed, or its services frozen (`Server::renews()`) — is not
  due, and its hours count from `servers.renewals_opened_at` at the earliest. A free test goes at its time all the same.
- **`CleanupServicesTask` reads each from its panel again before deleting it** (`deleteIf()`, `stillDue()`), under the
  service's hold, so a renewal or a first connection since the sync is never lost. It goes through every bot's shop, one
  that stopped running too: its services sit on the installation's panels.
- A service paid as it is used is taken only once gone from its panel for longer than `backUntil()`; the ones a wallet kept
  off too long are `RollupUsageTask`'s ([the meter](Internals-Commerce.md#pay-as-you-go)).

## The sync and the tasks

`SyncSubscriptionsTask` reads every running service from its panel every 15 minutes by default: one `listClients()` per
server, then `apply()` per row — counters, quota, term, link, credentials, and the IP limit where the panel keeps one —,
so what was changed by hand on the panel is what the next renewal builds on. On a server whose services are frozen it looks
for clients that are on all the same ([`syncFrozen()`](#freezing-a-servers-services)). `MeterUsageTask` reads the services
paid as they are used by the same rules, every minute.

- **A list that came back short never marks a service deleted**: a client missing from it is asked for on its own, and only
  that answer counts.
- **Nobody is left out for good**: servers, and a server's services on a panel asked for each client, are taken looked at
  longest ago first. A service that could not be read, whatever broke, holds up no other and had its turn too
  (`looked()`: its `updated_at` moves, never `last_synced_at`, when it was read). On such a panel one read without an answer does not end the turn: another service is asked about, and
  only a second silence means the panel is out of reach.
- **Every task that talks to panels** skips servers in backoff, stops at its share of the scheduler's time
  (`Core\Scheduling\Budget`), and logs one service that breaks without stopping the others. The clean-up, the renewed
  periods and the metered services kept off go through theirs with `PanelRound::each()`: a panel that failed once in a
  round is not asked again in it.

## Shops: the Bots module

Every bot has a shop of its own in the one database ([Architecture](Architecture.md#many-bots-one-database)).
`CurrentBot` is whose shop the code works in — static and per process, so `run()` and `everywhere()` always put it
back. Models with `BelongsToBot` get a global scope on `bot_id` and fill it on create; `everywhere()` lifts the scope
for installation-wide work and then refuses a new row that does not say whose it is. Relations that must reach across
shops say so explicitly (`Subscription::user()`, `Server::subscriptions()`, `Bot::agent()`).
`Bots\Services\Bots` knows which bots run (`serving()`, read afresh each time) and which shops the scheduler goes
through (`shops()`, behind `Scheduling\BotShops` so Core names no module).

## Notifications

`CustomerNotifier` has a method per notice. **Each notice is composed inside the recipient's shop** (`tell()` runs in
`CurrentBot::run()` of the customer's shop): an agent's customer hears from the agent's bot, in the agent's wording,
with balances read in that shop. That is why every method hands `tell()` a closure instead of finished words.

`Notices::deliver()` keeps every notice for the customer's website feed (`notifications`, 180 days by default), linked to
the order, service or ticket it is about, then sends it: Telegram through `CustomerChats` (which remembers a customer who
blocked the bot and stops writing to them), else email when the customer has an address and the shop's email works.
Changes of how an account is signed in to go to Telegram **and** email (`everyDoor`), since whoever made the change may
control one of them. The answer is a `Delivery`, which the screens report where telling was the point (a payment
reminder). The same words everywhere: the bot text, rendered for the web and email by `Telegram\Texts\WebText`.

## Support tickets

`Support\Services\Tickets` is one service for every channel — the website, the bot, both panels, the website's admins
and the report group — so they keep the same rules. Every status change is one conditional update (`Transitions`), and
a message is written with the status change it causes in one transaction **under the ticket's row lock**, so a close
arriving at the same moment lands before or after it, never between. Reopening drops the rating.

- **A message sent again is found, not repeated**: its `Idempotency-Key` is kept on the message (`request_key`, unique per
  ticket), an opened ticket's in `Core\Database\KeyedRequests` ([Conventions](Conventions.md#only-once)).
- **Support's writer is named to support alone**: `reviewer_name` (`Auth\Services\Reviewers::names()`) goes to the panels
  and the website's admins; a customer reads «پشتیبانی».
- The report group hears every change but what was written in it, inside the change's transaction. A customer's tries count
  against their windows only once the request passed its checks.

`TicketAttachments` keeps a message's picture: an upload judged by its bytes and kept until its ticket has been closed
30 days by default (the message keeps its name), or a Telegram file id, which Telegram keeps.

## Reviews

`Reviews\Services\Reviews` takes a review from the website or the mini app and moves it between pending, approved and
rejected with conditional updates. What a review may cost the shop is held: a guest's only while the website asks a
captcha, at most 200 waiting, and per-window limits by address network (IPv6 by its /48), signed-in customer and all
guests together. The windows are counted before the captcha is judged: a refused token keeps its network's count but gives
the guests' count back, so a bot cannot spend it for every guest. They are the reviews' own, never the sign-ins': a review
bot behind a carrier's shared address locks nobody out of signing in.

## Tests

Above the connectors, `TestCase::fakePanel()` registers a fake connector (`Tests\Fakes\FakePanelDriver`) whose client
`Tests\Fakes\FakeProvider` keeps one panel per server and can be told to be out of reach (`$unreachable`, `$down`), to
refuse a call (`$refusing`), to fail its connection (`$failing`), to carry a call out without answering
(`$unanswered`), to refuse the read after a write (`$unread`), to race a change (`$onCall`, `$whileListing`) or to
stop listing (`$lists`). The connectors themselves are tested against `Tests\Support\FakePanel` on the outgoing HTTP
client. See [Testing](Testing.md).

| After a change of | Run |
|---|---|
| The arithmetic of a term | `ServiceTermsTest`, `RefundsInEveryOrderTest`, `RenewalGiftsTest` |
| Holds, reads and lost answers | `ServiceHoldTest`, `SubscriptionSyncTest`, `ServerGrantsTest`, `PanelWritesOnceTest` |
| Sales | `PurchaseProvisioningTest`, `TestAccountsTest`, `PackageServersTest` |
| Renewals and what they replace | `RenewalReplaceTest`, `RenewalPlanChangeTest`, `CustomerRenewalChoicesTest`, `RenewalBatchFormsTest` |
| Configs and what is handed over | `LinkConfigsTest`, `ConfigDeliveryTest` |

[فارسی](fa/Store-API-After-Buying.md)

# Store API: after buying

A signed-in customer's services, orders and payments, wallet and referral program, and the shop's programs — free test
accounts, the lucky wheel, the nightly draw — the customer's own alone: another
customer's service or order is a `404`, as one that never was. Paths are under the
[base address](Store-API.md#the-base-address); every one here takes the customer's bearer token.

**When an answer is lost**, do not repeat a write by yourself: read first. Only a transfer of money takes an
`Idempotency-Key` here, and is safe to send again with it ([sending money](#sending-money-to-another-customer)). After a
new link, a delete, a service handed on or added by its link, read the service; after a gift code, a spin or a free test,
read the wallet, the wheel or the services.

## Services

`GET /subscriptions?status=&page=` lists the customer's services, newest first (`status`: `active`, `frozen`,
`expired`, `disabled`, `deleted`, or `current` for the active and the frozen together — what the customer has now;
anything else is every one); `GET /subscriptions/{id}` answers `{ "subscription": … }`. Both
show the service as the shop last read it from its server (`synced_at`; the shop reads every running service about
every 15 minutes by default — the owner's [«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule)).

`GET /subscriptions/{id}` → `200`
```json
{
  "subscription": {
    "id": 9,
    "name": "ali_1",
    "label": "گوشی من",
    "status": "active",
    "frozen": null,
    "is_test": false,
    "claimed_at": null,
    "plan": { "id": 3, "name": "یک ماهه ۵۰ گیگ" },
    "server": { "id": 2, "name": "هلند" },
    "link": "https://sub.example.net/sub/3d9e6b1f0a72",
    "configs": null,
    "configs_offered": true,
    "configs_inside_link": true,
    "credentials": null,
    "delivery": "subscription",
    "traffic": { "limit_bytes": 107374182400, "used_bytes": 42949672960, "remaining_bytes": 64424509440 },
    "term": { "duration_days": 60, "duration_hours": 1440, "starts_at": "2026-09-20T10:00:00+00:00", "expires_at": "2026-11-19T10:00:00+00:00", "awaits_first_use": false },
    "ended_at": null,
    "removes_at": null,
    "auto_renew": { "on": true, "offered": true, "days_before": 2 },
    "renewable": true,
    "renewals_closed": false,
    "picks_plan": false,
    "plan_change": true,
    "renewal_ahead": { "starts_at": "2026-10-20T10:00:00+00:00", "count": 1, "plan_name": "یک ماهه ۵۰ گیگ" },
    "renewal_window": { "open": true, "opens_at": null, "days_before": null, "traffic_percent": null },
    "early_renewal": null,
    "devices": 2,
    "extras": { "traffic": true, "time": true, "devices": true },
    "link_rotation": true,
    "next_period": { "ends_at": "2026-10-20T10:00:00+00:00", "bytes": 53687091200 },
    "next_devices": null,
    "metered": false,
    "meter": null,
    "deletable": false,
    "presence": null,
    "synced_at": "2026-10-08T09:30:12+00:00",
    "created_at": "2026-09-20T09:58:40+00:00"
  }
}
```

| Field | Meaning |
|---|---|
| `name` | its name on the server (`ali_1`, `USER_7`) — what the customer quotes to support |
| `label` | the customer's own name for it («نام دلخواه»), `null` for none ([a name of their own](#a-name-of-their-own)) — show it beside `name`, as the bot does |
| `status` | `active` running (or waiting for its first connection); `frozen` stopped with its server for a while, its time and traffic kept (`frozen`); `expired` its time or traffic ran out; `disabled` switched off by support; `deleted` gone from its server |
| `is_test` | a free test account the customer took, in the bot or here ([test accounts](#test-accounts), [Test accounts](Test-Accounts.md)): no plan (one brought from another bot may have one), never renewed — `renewable`, `picks_plan` and `plan_change` false —, every `extras` false, `auto_renew.offered` false (the field is there) — and once it ends, or if it is never connected, the shop may remove it, quietly (`removes_at`) |
| `claimed_at` | when the customer added it to their account by its link ([adding a service by its link](#adding-a-service-by-its-link)): a service support made on its server by hand. `null` for every other service |
| `plan` | the plan it was sold or last renewed on — a renewal onto another plan puts it on that one; `null` for a free test, for one added by its link or built by the customer until it is renewed on a plan |
| `server` | where it is («لوکیشن») |
| `link` | the subscription link the customer adds to their app — show it with a copy button and a QR code, the site's own or the shop's card ([the QR card](#the-qr-card)); `null` when its server hands over no link (`delivery` `configs` or `credentials`), none is known, or once `deleted` — show no link section then |
| `configs` | the client's configs its server hands over, each a link of its own (`vless://…`, `vmess://…`, `trojan://…` …) as its server's panel gave them when last read — or, one that starts with `conf://`, a file ([configs that are files](#configs-that-are-files)) — show each link with a copy button, its name (the decoded `#…` after it, or a vmess config's `ps`) over it, and its QR card ([the QR card](#the-qr-card)); `null` when its server hands over none (`delivery` `subscription`, `credentials` or `subscription_credentials` — the configs inside a link are never here: `configs_inside_link`), when they were never read, or once `deleted` — handed over (`configs_offered` true, `configs_inside_link` false) and `null`, say they are not available now, and read the service again ([reading a service now](#reading-a-service-now)); `[]` when the panel gave none |
| `configs_offered` | whether the customer can open the service's configs one by one, each with its own link and QR card ([a service's configs one by one](#a-services-configs-one-by-one)): the ones its server hands over (`configs`), or the ones inside its link (`configs_inside_link`). False for a service whose server hands over only a username and password, or a link whose configs are not opened — the owner switched «کانفیگ‌های داخل لینک» off, its panel gives no configs, or the service does not run (`active` alone opens them) —, and once `deleted` |
| `configs_inside_link` | whether those are the configs inside its subscription link: its server hands over the link and no configs with «کانفیگ‌های داخل لینک» on ([the configs inside the link](Servers.md#the-configs-inside-the-link)), its panel gives configs, and the service is `active` with its `link` known (never true while `configs_offered` is false). They are not in `configs`: `GET …/configs` reads them from its server when the customer asks — show a button for them, never load them with the page |
| `credentials` | the `username` and `password` the customer signs in with — an SSH or OpenVPN account, an app's login — as last read from its server: show each with a copy button on the service's page alone, never in a notice or a log; `null` when its server hands over none (`delivery` neither `credentials` nor `subscription_credentials`), none was read yet — say they are not available now, and read the service again ([reading a service now](#reading-a-service-now)) —, or once `deleted`. A half the panel does not give is `null` |
| `delivery` | what its server hands its customers ([what customers get](Servers.md#what-customers-get)): `subscription` the link, `configs` the configs alone, `both` the link and the configs, `credentials` the username and password alone, `subscription_credentials` the link and the username and password |
| `traffic` | `limit_bytes` (`0` unlimited), `used_bytes`, `remaining_bytes` (`null` when unlimited) |
| `term` | `duration_hours` the term exactly, in hours (`0` never ends — a one-hour test says `1`, a month `720`), `duration_days` the same in whole days, rounded up (kept for the sites made before `duration_hours`), `starts_at` (the first connection), `expires_at`, `awaits_first_use` |
| `frozen` | of a `frozen` service, `at` since when and `reason` the shop's words for its customers (`null` for none); `null` for any other ([a service stopped with its server](#a-service-stopped-with-its-server)) |
| `ended_at` | when it ended — the deadline it passed, else when its server said its traffic was used up or it was gone; `null` while it runs (a renewal or an extra that brings it back clears it) |
| `removes_at` | when the shop removes it by itself, from its server and the shop: an ended service while the shop's automatic removal is on, a free test by the shop's rules for tests; `null` when it does not. Show it on an ended service — "renew before … to keep it" — and drop the service from your screens once it is gone (`404`). A moment already passed means it goes at the shop's next check (every 15 minutes by default); an order about it still open makes it wait. For a service paid as it is used, see [there](#a-service-paid-as-it-is-used) |
| `auto_renew` | `on` the customer's switch, `offered` whether it may be set, `days_before` how many days before its end the wallet renews it — the shop's rule, one for every service ([automatic renewal](#automatic-renewal)) |
| `renewable` | it may be renewed now on its own plan ([a renewal](Store-API-Buying.md#a-renewal)): active or ended, no free test, its plan still there, sold for renewal («در تمدید») and renewing something — in an agent's shop covered by their traffic; on a server that sells packages, while its plan's package there is still the plan's ([Services](Services.md#a-service-on-a-server-that-sells-packages)). False for a service without a plan. False with `plan_change` true: its own plan renews it no more, and the customer picks another |
| `renewals_closed` | it is not renewed for now: the shop closed its server's renewals, or stopped its services (true until this one runs again). `renewable`, `picks_plan`, `plan_change`, `extras.time` and `auto_renew.offered` are false meanwhile, and a renewal is refused on `status`. Say so in place of the renew button: it is for a while, and nothing the customer can change |
| `picks_plan` | it may be renewed now on what the customer picks: it has no plan (added by its link, or built; never a free test), it is active or ended, and a plan on sale is sold on its server or the shop's builder is offered — list the choices with `GET …/renewal-plans`, send the plan picked as `plan_id` ([a renewal](Store-API-Buying.md#a-renewal)), or a package built as `gb` and `days` ([renewing with a package built](Store-API-Buying.md#renewing-with-a-package-built)). Renewed on a plan it has that plan, and `renewable` holds instead; renewed with a package it still picks |
| `plan_change` | it may be renewed now onto another plan of its server: it has a plan, the shop lets customers change plan as they renew («تغییر پلن در تمدید», on by default) and another plan sold for renewal is sold on the same inbounds as its own (any plan, on a server without inbounds or one that sells packages) — list them with `GET …/renewal-plans`, its own first (`current`), and send the one picked as `plan_id` ([a renewal](Store-API-Buying.md#a-renewal)); once delivered it is the service's plan. False for a free test and a service without a plan (`picks_plan` covers it) |
| `renewal_ahead` | a renewal already bought whose period has not begun: `starts_at` when that period begins — the end of the period in use; `null` while the service waits for its first connection (it begins after the first term, counted from then) —, `count` how many (more than one only for renewals bought before 0.13.0, which stacked), `plan_name` the latest one's plan (`null` for a package built). `null` when there is none, on a server that sells packages (the panel queues a package itself), and once `deleted`. Show it — "renewed; the next period starts on …" — so the customer does not renew again by mistake: a new renewal replaces it, and its money does not come back ([what it replaces](Store-API-Buying.md#a-renewal)) |
| `renewal_window` | whether the shop lets it be renewed yet («آستانه مجاز تمدید»): `open`, and while it is not, what opens it — `opens_at`, `days_before` (a service whose clock waits for its first connection), `traffic_percent` — whichever comes first; none of them, its end. It counts on the period in use — the days to its end, the share of its traffic left —; a renewal ahead counts for neither. Keep the renewal button and say from when ([a renewal](Store-API-Buying.md#a-renewal)) |
| `early_renewal` | what renewing it early brings, and until when — `{ until, gifts }`, `null` for nothing ([renewing early](#renewing-early)) |
| `devices` | how many devices may use it at once (its IP limit); `0` no limit. Extra devices raise it until the period in use ends; a renewal brings its plan's limit — once that period ends, for a running service renewed by `extend` or `reset_traffic`, else at once ([the renewal's `devices`](Store-API-Buying.md#a-renewal)) |
| `extras` | `traffic`, `time` and `devices`: whether extra traffic, extra time, and extra devices may be bought for it now ([extra traffic, time and devices](Store-API-Buying.md#extra-traffic-time-and-devices)) — the shop sells it, and the service can take it: traffic while it has a quota and its time has not run out, time while it has a term and its traffic has not run out, devices while it has a device limit, neither its time nor its traffic has run out and its server enforces the limit (not on Marzban, PasarGuard, Hiddify Manager, S-UI, F-UI, Guard, Marzneshin, WGDashboard or wg-easy, nor on a custom panel whose recipe keeps none; on Eylandoo a limit above 99, and on IBSng one above 254, is no limit). On a server that sells packages never traffic or devices, and time only where its panel adds days |
| `link_rotation` | its link may be changed now ([a new link](#a-new-link)): it runs, and its server can give it a new one |
| `next_period` | a renewal's traffic queued behind the period in use: when that period ends, and the most that is left then ([a renewal](Store-API-Buying.md#a-renewal)); `null` for none — a renewal whose traffic counted at once (the shop carries unused traffic over, `reset_traffic`) queues none |
| `next_devices` | a renewal's device limit queued behind the period in use: `from` when (that period's end) and how many `devices` then (`0` no limit) — say "from … N devices" beside `devices`; `null` while the limit stays as it is |
| `metered` | whether the customer's wallet pays it as it is used — «پرداخت به ازای مصرف» ([a service paid as it is used](#a-service-paid-as-it-is-used)) |
| `meter` | a `metered` service's meter, below; `null` for any other |
| `deletable` | whether the customer may delete it now ([deleting a service](#deleting-a-service)): it is `metered` and no order of it is open. Always false for any other — support deletes those |
| `presence` | whether it is connected — only in `POST …/refresh`'s answer, else `null` |

**The term starts at the first connection.** A new service has `awaits_first_use: true`, `starts_at` and `expires_at`
`null`: show "starts on first connection — 30 days" (or "— 1 hour" for an hourly plan's service: word the term from
`duration_hours`). Once it connects, `expires_at` is its end.

### A service stopped with its server

When a server is in trouble its owner may stop its services for a while («توقف سرویس‌ها»,
[Servers](Servers.md#stopping-its-services)). Such a service has `status` `frozen`:

```json
"status": "frozen",
"frozen": { "at": "2026-10-12T08:30:00+00:00", "reason": "اختلال در شبکه سرور" }
```

- It does not connect, and loses nothing: `term.expires_at` moves on with the clock, so the days left stay the same. Show
  them as they are; do not count them down.
- It runs again by itself. There is nothing for the customer to do or buy: `renewals_closed` is true, every `extras`,
  `link_rotation` and `auto_renew.offered` false.
- List it with the running ones: `GET /subscriptions?status=current` answers both.
- A usage service's `meter.state` is `frozen` then, and nothing is charged. One the wallet does not pay for either
  (`resume_amount` set) comes on afterwards only once the wallet is topped up: say so, with a top-up.
- The customer hears of it by `service_frozen` and `service_unfrozen`, when the shop asked for that
  ([notice types](Store-API-Notifications.md#notice-types)).

### Renewing early

A shop may give something to who renews early («تمدید زودهنگام», [Purchase gifts](Purchase-Gifts.md#an-early-renewal)). While
renewing the service now would bring such a gift, its `early_renewal` says what and until when, else it is `null`:

```json
"early_renewal": {
  "until": "2026-11-06T12:00:00+00:00",
  "gifts": [
    {
      "offer_id": 6,
      "name": "تمدید زودهنگام",
      "mode": "all",
      "first_purchase": false,
      "ends_at": null,
      "renew_by": "2026-11-06T12:00:00+00:00",
      "gifts": [{ "id": 20, "kind": "days", "amount": "5", "traffic_gb": null, "percent": false, "max_amount": null, "plan_name": null, "code_days": null, "for_friend": false, "words": "۵ روز زمان اضافه", "picked": false, "location_ids": null }]
    }
  ]
}
```

- `gifts` are offers in [the catalogue's shape](Store-API-Shop.md#gifts-that-come-with-a-plan), those for early renewals
  alone: what any renewal brings is no reason to hurry, and its preview says it.
- Say it on the service, beside its renewal button — «اگر تا … تمدید کنید: ۵ روز زمان اضافه» —, as the bot and the mini app
  do, and in no list of offers: it is this service's alone. After `until` it is `null`.
- It is `null` too while the renewal would be refused, a renewal is ahead or under way, or the service has no plan and its
  customer may build its package. One that picks among plans is told only what all of them bring.
- What is given is what [the renewal's preview](Store-API-Buying.md#a-renewal) shows, held by its `gifts_key`.

### A service paid as it is used

A service sold on a plan whose `billing` is `usage` ([Pay as you go](Pay-As-You-Go.md)) has `metered: true`, no quota and no
end: `traffic.limit_bytes` and `term.duration_hours` are `0`, and `renewable`, `picks_plan`, `plan_change`,
`auto_renew.offered` and every `extras` are false. Do not call it unlimited: show its `meter` in place of its traffic and
its end.

```json
"metered": true,
"meter": {
  "state": "running",
  "used_bytes": 13421772800,
  "unbilled_bytes": 107374180,
  "spent": "62000.00",
  "gb_price": "5000.00",
  "last_charge": { "amount": "1000.00", "bytes": 214748365, "at": "2026-12-20T09:41:00+00:00" },
  "off_at": null,
  "covered_bytes": 8589934592,
  "low": false,
  "resume_amount": null
},
"deletable": true
```

| Field of `meter` | Meaning |
|---|---|
| `state` | `running` («روشن»); `frozen` («متوقف‌شده») — stopped with its server, nothing charged; it comes back by itself, unless the wallet is empty too (`resume_amount` set): then it needs a top-up as well; `off_for_balance` («خاموش به‌خاطر موجودی») — the wallet pays for it no more, and a top-up of `resume_amount` switches it on by itself, within a minute or so; `paused` («موقتا خاموش») — off while the wallet would pay for it: just topped up, or the agent's shop is out of traffic; it comes back by itself, and no top-up helps; `disabled` («غیرفعال») — switched off by support. Read `status` first: `deleted` is gone from its server, whatever the meter says |
| `used_bytes` | «مصرف تا الان»: what it used since it was made. Show this, not `traffic.used_bytes`, which is its panel's own count and may start afresh |
| `unbilled_bytes` | of that, what is not charged yet |
| `spent` | «هزینه تا الان»: the Toman taken from the wallet for it in all |
| `gb_price` | what each GB costs now, in Toman; `null` when it is not known (nothing is charged then) |
| `last_charge` | its last charge — `amount`, `bytes`, `at` —; `null` before the first |
| `off_at` | since when it is off for the wallet, or paused — kept while it is `frozen` or `disabled` —; else `null` |
| `covered_bytes` | about how much more traffic the wallet pays for before it goes off, once what all the customer's services of this kind owe is paid. They draw on the same wallet |
| `low` | the wallet pays for less than the shop warns at («یادآوری کم شدن موجودی»): show a warning, with a top-up |
| `resume_amount` | while `off_for_balance` — or `frozen`, with the wallet empty too —, the least top-up that switches it on, in whole Toman; else `null` |

- **While it is off**, its `status` stays `active` and its `link` stands; a new link is not given (`link_rotation` false),
  nor are the configs inside its link opened.
- **`removes_at`** is set while it is `off_for_balance` in a shop that deletes such services after some days: that many
  days after its wallet switched it off. A top-up that switches it on keeps it. Past, it goes at the shop's next check of
  those, every 5 minutes by default.
- **Its charges** are lines of the wallet («مصرف سرویس …», `GET /wallet/transactions`), and each month's are gathered into
  one order of type `usage` ([orders and payments](#orders-and-payments)).
- **It is refused** a renewal, a preview of one, automatic renewal, extras and being handed to another customer, each a
  `422` in words to show.

## Reading a service now

`POST /subscriptions/{id}/refresh` reads the service from its server now (no body) and answers it with `presence`, e.g.
`"presence": { "online": true, "last_online_at": "2026-10-08T09:41:02+00:00" }` (`online` is `null` when the server
cannot tell). Where its server delivers configs, they are read again too — a panel that fails them leaves the ones
kept, the answer still `200` —, and so are a username and password where its panel gives them; the configs inside a
link are not (they are read when the customer opens them: [a service's configs one by one](#a-services-configs-one-by-one)). A service the server no
longer has comes back `deleted`, its `link`, `configs` and `credentials` `null`. `502` `اطلاعات این سرویس الان
از سرور خوانده نشد؛ کمی بعد دوباره تلاش کنید.` means the server cannot be read right now — out of reach, or left alone
for a few minutes after it failed: keep showing the copy you have with its `synced_at`. Call it when the service's page
opens or on a button — not in a loop: a customer makes 10 such requests a minute at most, together with their
configs opened (`GET …/configs`), a refused or failed one counted too, then `429`
(`اطلاعات سرویس را زیاد به‌روز کرده‌اید؛ …`).

## Automatic renewal

`PATCH /subscriptions/{id}` `{ "auto_renew": true }` or `false` (a JSON boolean) answers `{ "subscription": … }`. Offered
(`auto_renew.offered`) while the service runs, ends some day, still has its plan — one sold for renewal («در تمدید»), whose
term is at least the `days_before` it is renewed in: a plan of a few hours is not —, and the shop takes the wallet, at the customer's renewal
price: within the wallet's least and most amount (a service whose renewal it does not take is renewed by hand, and
reminded of its end) — and while that renewal would end it by 17 January 2038 («۲۸ دی ۱۴۱۶»), the last day the shop's
dates hold (one that would end later is not offered the switch, and its customer is reminded of its end). A service
without a plan — added by its link, or built and renewed with packages built — is never renewed by itself until a
renewal on a plan gives it one. While it is not offered, the switch cannot be turned on: `422` on `auto_renew`
(`تمدید خودکار برای این سرویس در دسترس نیست.`); turning it off is always taken. Anything but a boolean is `422` on it
as well. With it on, the shop renews the service from the wallet `auto_renew.days_before` days before its end, on its
plan at that plan's price — the plan a renewal onto another left it on —, but never while it holds a renewal ahead
(`renewal_ahead`: renewing would replace a renewal paid for), and not once its plan is taken out of renewals (it is
reminded of its end instead). The customer hears of it: `auto_renewed`, `auto_renew_short` (the wallet does not cover it —
said once, and tried again until it does), or `renewal_failed`. While its plan is priced in a currency with no usable
rate now, it is not offered: turning it on is a `422` on `auto_renew` in that currency's words
(`قیمت این مورد به تتر است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.`,
[prices in another currency](Store-API-Buying.md#prices-in-another-currency)), and a service with it on is not renewed
meanwhile — it is reminded of its end instead.

While its server renews nothing (`renewals_closed`) it is not offered either. One that is on stays on, nothing is charged,
and the service is renewed once renewals open again, if it is still due.

## A name of their own

`PATCH /subscriptions/{id}` `{ "label": "گوشی من" }` gives the service the customer's own name («نام دلخواه») and
answers `{ "subscription": … }`. Its name on the server (`name`) stays as it is; the bot shows the label beside it in
the screens the customer opens and on their buttons — «گوشی من (ali_1)» —, while a service's card keeps the client name
alone on its line to copy. The same request may switch `auto_renew` too: send
either or both, and both are judged before either changes ([automatic renewal](#automatic-renewal)).

- The label is trimmed, 32 characters at most, one line: a line break, a tab, another control character or a mark that
  turns the text's direction is refused (the zero-width non-joiner Persian is written with is fine).
- `null`, `""`, or text that shows nothing clears it.
- It is the customer's alone: a service handed to another customer loses it
  ([handing a service to another customer](#handing-a-service-to-another-customer)).

Refused, a `422`: neither field sent (`چیزی برای تغییر فرستاده نشد؛ تمدید خودکار یا نام دلخواه سرویس را بفرستید.`,
no field); on `label`, anything but text (`نام دلخواه را به صورت متن بفرستید.`), too long, or a control character
(`نام دلخواه باید یک خط متن باشد، بدون کاراکترهای کنترلی.`). A service handed on in that very moment is a `404`.

## A new link

`POST /subscriptions/{id}/rotate-link` gives the service a new link (no body) and answers it; every device on the old
link is cut off — ask the customer to confirm first. Offer it while `link_rotation` is true. `422` on `status` (`لینک
فقط برای سرویس فعال عوض می‌شود.`, `سرور این سرویس از تغییر لینک پشتیبانی نمی‌کند.`); `409` `این سرویس همین حالا در حال
تغییر است؛ چند لحظه بعد دوباره تلاش کنید.` — try again in a moment; `502` (`لینک این سرویس عوض نشد: …`, under
`errors.panel` too) when its server failed it — or, when the server gave no answer and may have changed it all the same,
`سرور جواب نداد و شاید لینک، کانفیگ‌ها یا رمز سرویس عوض شده باشد. …`: show the message, do not send the request again by
yourself, and [read the service](#reading-a-service-now) a few minutes later for the right link —; `429` past 5 requests an
hour, the refused and the failed ones counted too (`لینک سرویس را زیاد عوض کرده‌اید؛ …`). The bot does not announce a
new link. Where its server delivers configs, the old ones stop working too, and the answer carries the new ones —
`configs` `null` when they could not be read at once (the new link stands all the same): say so, and read the service
again a little later ([reading a service now](#reading-a-service-now)). Where the customer opens the configs inside
the link (`configs_inside_link`), the ones read before go with the old link — a card of one is a `503` under `config`:
drop the list shown, after a failed change too (it may have been made), and let the customer open them again
([a service's configs one by one](#a-services-configs-one-by-one)). A service whose server hands over configs alone
may have `link` `null` before and after. Where its server hands over a username and password, the answer carries what
its panel gives after the change — a new password where the shop makes one with it.

## A service's configs one by one

While `configs_offered`, the customer can open the service's configs, each to add on its own with its own QR card
([the QR card](#the-qr-card)) — as the bot's «📄 کانفیگ‌ها» does. `GET /subscriptions/{id}/configs` answers them:

```json
{
  "configs": ["vless://…#🇩🇪 Germany", "trojan://…#🇳🇱 Netherlands"],
  "inside_link": true
}
```

- **The configs inside its link** (`inside_link` true, the service's `configs_inside_link`): read from its server now,
  on this request alone — never with `GET /subscriptions/{id}` or `POST …/refresh` — and kept, so a card asked for next
  is drawn from this very list. A server out of reach answers the ones last read. Ask on the customer's tap (the mini
  app's «نمایش کانفیگ‌ها»), never as the page opens, and do not ask again by yourself on a failure: each request asks
  the panel.
- **Configs its server hands over** (`inside_link` false): the ones kept, as `configs` has them — read from its server
  first when none are kept yet.

At most 30, in the panel's order; a config's name is its `#…` decoded, or a vmess config's `ps`. Refusals:

| Status | When |
|---|---|
| `404` | another customer's service, or one gone from its server — also when it went during the read |
| `422` | on `status`, `الان نمی‌شود کانفیگ‌های این سرویس را جدا گرفت.`: it offers none (`configs_offered` false; the configs inside a link only while the service is `active`) — also when it stopped offering them during the read (it stopped, or moved): read the service again |
| `503` | `کانفیگ‌های این سرویس الان در دسترس نیست؛ کمی بعد دوباره امتحان کنید.`: none to be had now — its server gave none, or is out of reach with none read before: say so, and let the customer try again later. Configs handed over of a service that no longer runs are not read again, so there the `503` stands until it runs |
| `429` | past 10 a minute together with the customer's service reads ([reading a service now](#reading-a-service-now)) — one answered `503` counted too —, with `Retry-After` (`کانفیگ‌ها و اطلاعات سرویس را زیاد از سرور خوانده‌اید؛ …`) |

The list is the service's, whichever door read it last — the bot's «📄 کانفیگ‌ها» reads and keeps the same one —, so
read it again before drawing a card when the customer may have opened it there since ([the QR card](#the-qr-card)),
and after a new link ([a new link](#a-new-link)). The mini app's preview, which the owner opens as one of their
customers ([Preview](Mini-App.md#preview)), gets the list last read: it asks no server and spends none of the
customer's reads.

### Configs that are files

An entry of a service's `configs` (in the service itself and in `GET /subscriptions/{id}/configs`) is usually a link to
copy. One that starts with `conf://` is a file, a WireGuard or AmneziaWG `.conf`, on one line: `conf://<the file's
text>#<the file's name>`. The text is UTF-8 in URL-safe base64 without padding; the name is percent-encoded and safe to
save under: Latin letters, digits and `_ . = + -`, at most 15 of them, then always `.conf`, as WireGuard's apps take it.
Read the scheme in either case. Never show or copy the line itself. Decode it and offer the text as a download under
that name, the QR code of the text, and the text to copy: `GET /subscriptions/{id}/qr?config=N` already draws the text's
QR code for such an entry, and answers `503` when the text is longer than 450 bytes: a phone could not read its code, so
offer the download and the text alone. Leave these entries out of anything that copies all the configs at once. The text
holds the customer's private key, so do not log it or put it in an address.

```js
function configFile(config) {
  const parts = /^conf:\/\/([A-Za-z0-9_-]+)(?:#(\S*))?$/i.exec(config)
  if (!parts) return null // a link
  const base64 = parts[1].replace(/-/g, '+').replace(/_/g, '/')
  const bytes = Uint8Array.from(atob(base64.padEnd(Math.ceil(base64.length / 4) * 4, '=')), (c) => c.charCodeAt(0))
  return { name: decodeURIComponent(parts[2] || 'config.conf'), text: new TextDecoder().decode(bytes) }
}
```

## The QR card

`GET /subscriptions/{id}/qr` answers the service's QR card — its link as a QR code on the shop's background picture, the
card the bot sends with a delivery — as a JPEG, with `Cache-Control: private, no-cache` (a new link draws a new card),
whether or not the bot sends cards (that switch is the bot's alone).
It needs the bearer token, which an `<img src>` cannot send: fetch it and show an object URL, as a ticket's picture
([the conversation](Store-API-Support-Tickets.md#the-conversation)). A `404` for a service without a link (`deleted`,
or `link` `null`); a `503` (`تصویر QR این سرویس الان ساخته نشد؛ لینک اشتراک را کپی کنید.`) when the server cannot draw
it — no GD, or a background it cannot read —: show the link to copy instead.

`GET /subscriptions/{id}/qr?config=N` draws the card of one of the service's configs in place of the link's: `N` is its
place, counted from 0, in the configs the customer opened — `configs` where its server hands them over, else the list
last read for the service ([a service's configs one by one](#a-services-configs-one-by-one)) —, a card per config,
drawn only when asked. Its `503`s are of two kinds:

- under `config` (`errors.config`), `این کانفیگ در کانفیگ‌های فعلی سرویس نیست؛ کانفیگ‌ها را دوباره بگیرید.`: no
  config at `N` now — the list read again since (in the bot too), a new link, configs the service offers no more, or
  `N` no whole number: read the configs again, and never offer the one shown, which may no longer work;
- with no field, `تصویر QR این کانفیگ ساخته نشد؛ خود کانفیگ را کپی کنید.`: the server cannot draw it — a config too long
  for a QR code —: show the config to copy instead. For a config that is a file, its text over 450 bytes, it is
  `تصویر QR این فایل کانفیگ ساخته نشد؛ به جای آن از خود فایل یا متن آن استفاده کنید.`: offer the file to download and
  its text to copy, never the `conf://` line ([configs that are files](#configs-that-are-files)).

A `404` once the service is `deleted`.

A customer draws 30 cards a minute at most, the links' and the configs' together — a config asked for that is not
there counted too —, then a `429` (`تصویر QR سرویس را زیاد خواسته‌اید؛ …`); the mini app's preview draws in a window of
its own.

## Handing a service to another customer

«انتقال سرویس»: a customer gives one of their services to another customer of the shop, found by their numeric Telegram
id, free — as in the bot. Offer it while `shop.service_transfers` of `GET /` is true
([what the site asks first](Store-API-Shop.md#what-the-site-asks-first)): off until the shop's admin switches it on, in
any shop. The recipient must have started the bot once.

1. **Who it goes to** — `GET /subscriptions/{id}/transfer?telegram_id=7070` → `200`
   `{ "recipient": { "name": "Sara", "username": "sara" } }` (either may be `null`): show it and ask the customer to
   confirm. Nothing changes.
2. **Hand it over** — `POST /subscriptions/{id}/transfer` `{ "telegram_id": "7070" }` (a number, or its digits as typed;
   Persian digits are read too), with a recent sign-in ([a recent sign-in](Store-API-Account.md#a-recent-sign-in): a
   token that leaked gives no service away; a `403` asks for `POST /me/reauthenticate` first) → `200` with the same
   `recipient`. The service is theirs from now on: the customer's `GET /subscriptions/{id}` is a `404` after it, so drop
   it from the page. It keeps its link, configs or username and password, end and traffic, and its `name` on the server
   — by the shop's default pattern the giver's Telegram username and a number (`ali_1`), with `{tg_id}` the giver's id
   ([service usernames](Bot-Settings.md#service-usernames)): a client is not renamed on its server. Its «تمدید خودکار»
   goes off, and the giver's own name for it (`label`) goes. The recipient is told in the bot and among their notices
   (`service_received`); the customer is not — the answer is theirs. The report group hears of every one.

The link, configs and username and password go with the service, so the giver's devices stay connected until the
recipient changes them ([a new link](#a-new-link)): tell the giver so before they confirm. Where its server can change a
link (`link_rotation`), the recipient's notice says it.

Every refusal is a `422`, in words to show as they are:

| Under | When |
|---|---|
| `errors.status` | the shop does not offer it now (`انتقال سرویس در این فروشگاه فعال نیست.`); a free test; a service gone from its server; one with an order the customer made still open — a renewal or an extra waiting for its payment or receipt, or being delivered (`سفارشی از این سرویس هنوز باز است …`; an unpaid one is dropped by itself after 48 hours by default); one whose delivery failed, which support settles — a retry or the money back (`تحویل سفارشی از این سرویس ناموفق بوده و منتظر پشتیبانی است؛ …`) |
| `errors.telegram_id` | no number (`شناسه عددی تلگرام را وارد کنید: …`); no customer of this shop has it (`مشتری‌ای با این شناسه تلگرام در این فروشگاه نیست؛ …`); the customer themselves; a banned account |

Each `GET` — and each `POST`, which looks the recipient up again — counts: at most 10 in 10 minutes per customer,
together with [sending money's](#sending-money-to-another-customer); and at most 5 services handed on an hour. Past either, a `429` with `Retry-After`. Another customer's service is a `404`, as
everywhere.

## Deleting a service

`POST /subscriptions/{id}/delete` (no body) → `204`: the customer deletes a service paid as it is used, as «🗑 حذف سرویس»
in the bot. Offer it while `deletable`, and ask first: it is for good, and nothing comes back to the wallet. What it used
since its last reading is read from its server and charged first — so the wallet may go below zero by it —, then it goes
off its server and out of the shop: its `GET` is a `404` after it. The report group hears of it; the customer gets no
notice — the answer is theirs.

| Answer | When | The site |
|---|---|---|
| `403` | the session's sign-in is not recent ([a recent sign-in](Store-API-Account.md#a-recent-sign-in)) | `POST /me/reauthenticate`, then again |
| `404` | not this customer's, or gone already | drop it from the page |
| `409` | another change to it is running | again a little later |
| `422` on `status` | the wallet does not pay it as it is used (support deletes it); an order of it is not finished with; or its server does not answer the reading of its last usage — it stays, and is charged as before | show the message |
| `429` | 10 an hour per customer; one that failed does not count | wait `Retry-After` |
| `502` | its server failed the delete itself, and the service stays — or gave no answer and may have made it, which the message says | show the message, again later |

## Adding a service by its link

«افزودن سرویس با لینک» ([Services added by their link](Service-Claims.md)): a customer adds to their account a service
support made on a server by hand, by sending its link — as in the bot. Offer it while `shop.service_claims` of `GET /`
is true ([what the site asks first](Store-API-Shop.md#what-the-site-asks-first)): the main shop's alone, off until its
admin switches it on.

`POST /subscriptions/claim` request
```json
{ "link": "سرویسم این است: https://sub.example.net/sub/5b7d2c9e1f04" }
```

`link` is what the customer pasted, up to 2000 characters: a subscription link (`https://…/sub/…`, through any domain)
or one of the service's configs (`vless://`, `vmess://`, `trojan://`, `ss://`, `hysteria2://` or `hy2://`,
`tuic://`, `ssh://`), alone or among other words. Its links are read together, five at most.

The answer is `201` with `{ "subscription": … }`, the service as [services](#services) shows it: `claimed_at` set,
`plan` `null`, and on a server that delivers configs, the configs read as it was added. The first customer to send it
gets it; the report group hears of every one. It takes no
`Idempotency-Key`: sent again, it is refused as theirs already.

Every refusal is under `errors.link`, in words to show as they are:

| Status | When |
|---|---|
| `422` | the shop takes none now (`افزودن سرویس با لینک فعلا فعال نیست.`); no link in the text, or the text is too long; none of the servers has it; it is the customer's own already; its server hands over the link and serves it none (one delivering configs alone takes it all the same); it was their own service paid as it is used, gone from its server once: support brings that back; another service of its server has the same name but for its letters' case |
| `409` | it is in another customer's account (`… اگر سرویس شماست به پشتیبانی پیام بدهید.`) |
| `502` | a server that might have it did not answer — try again a little later |
| `429` | past 10 links in 10 minutes, with `Retry-After`: each link asks every server |

A service added this way has no plan: its first renewal is on one the customer picks (`picks_plan`,
[a renewal](Store-API-Buying.md#a-renewal)), which then becomes its plan. Until then, extra traffic, time and devices
are sold for it at the shop's own prices, while the shop sells them.

## Orders and payments

`GET /orders?status=&type=&page=` lists the customer's orders, newest first, each with its payments (newest first) — the
order shape of [what a checkout answers](Store-API-Buying.md#what-a-checkout-answers). `status` and `type` narrow it to
one of the values below; anything else is every one. `GET /orders/{id}` answers `{ "order": … }`. An order's `subscription` is the service it delivered, renews or adds extras to, as `{ id, name }` — its
name on the server, as a ticket names its service ([the list](Store-API-Support-Tickets.md#the-list)): a purchase's once
delivered, a renewal's and extras' from the start; `null` for none, or once that service was deleted. Link it to
`GET /subscriptions/{id}`. `package_name` is what a purchase or a renewal buys in words — its plan's name, or a service
the customer built as «سرویس دلخواه · ۵۰ گیگ · ۳۰ روز» —, `null` for the rest. `traffic_bytes`, `days` and `devices` are
what an order of extras brings its service — extra traffic in bytes, extra time in days, extra devices — or a built
service's own, `null` for the rest (an agent's `traffic` order says its traffic in `traffic_bytes` too).

| `type` | |
|---|---|
| `purchase` | a new service |
| `renewal` | a service's renewal (`subscription` is that service, `server` where it is) |
| `extra_traffic` | extra traffic for a service (`traffic_bytes`; `subscription` is that service, `plan` its plan, `server` where it is) |
| `extra_time` | extra time for a service (`days`; `subscription`, `plan` and `server` as for extra traffic) |
| `extra_devices` | extra devices for a service (`devices`; `subscription`, `plan` and `server` as for extra traffic) |
| `wallet_topup` | money into the wallet (`plan`, `server` and `subscription` are `null`) |
| `traffic` | an agent's traffic for their bot, bought in the bot |
| `usage` | a month of «پرداخت به ازای مصرف»: what the wallet paid that month for the services paid as they are used, gathered into one order once the month is over — or at once, when the last of them is deleted. `fulfilled` from the start, paid by the wallet with nothing taken again; `traffic_bytes` is the month's traffic; `plan`, `server` and `subscription` are `null`. Never refunded |

| Order `status` | |
|---|---|
| `pending` | waiting to be paid — a card's receipt to come, refused, or with support; an online gateway's page to pay on (its payment says which); `pay_until` is its deadline, when it has one (none while one of its payments may still settle) |
| `paid` | paid; the delivery has not started |
| `processing` | paid; the delivery is under way |
| `fulfilled` | delivered (`fulfilled_at`; `subscription` the service delivered, renewed or given its extras) — a renewal a newer one replaced before its period began stays `fulfilled` too, its money kept: nothing on the order says it was replaced |
| `failed` | paid, but not delivered — `failure` says why: `delivery` (support delivers it), `first_purchase_used` or `service_changed_hands` (never delivered: support settles the payment with the customer) — [why an order failed](Store-API-Buying.md#why-an-order-failed) |
| `cancelled` | cancelled by support, or left unpaid for 48 hours (by default) — or a renewal paid and not delivered, another renewal of the service having come first: its payment `paid` with `not_renewed`, the money in the wallet ([a renewal overtaken](Store-API-Buying.md#a-renewal)) — or an order paid that was no longer a first purchase, or whose service was handed to another customer: its payment `paid` with `to_wallet`, its `note` why |
| `refunded` | the money went back — a purchase's, a renewal's or extras' into the wallet, a delivered top-up's out of it again |

| Payment `status` | |
|---|---|
| `pending` | a card transfer waiting for its receipt, or an online payment waiting for its gateway's word (`link`: its page, or the coin to send, while it takes money — [paying online](Store-API-Buying.md#paying-online)) |
| `awaiting_review` | its receipt is with support (`receipt.sent_at`) |
| `paid` | accepted (`paid_at`) |
| `failed` | its receipt was refused, the payment was turned down, or an online payment's page closed unpaid |
| `cancelled` | cancelled by support, the order expired, it was paid another way, or its service went to another customer |
| `refunded` | given back |

A payment's `note` is the word on its latest verdict, for the customer: support's reason for a refusal, their note on a
cancellation or a refund, or the shop's own (`سفارش با روش دیگری پرداخت شد`, `پرداخت در مهلت کامل نشد`,
`سرویس این سفارش به حساب دیگری منتقل شد`, `مهلت پرداخت در درگاه تمام شد` — for a payment made straight on a
blockchain `مهلت پرداخت تمام شد و واریزی برای آن پیدا نشد`, for one in Telegram Stars `مهلت پرداخت تمام شد و ستاره‌ای برای
آن پرداخت نشد` —, and — in place of the shop's words to support
on why — for a payment that reached its order after it closed `سفارش پیش از رسیدن این پرداخت بسته شده بود؛ مبلغ به کیف
پول شما واریز شد.`, for a renewal not delivered the words of its checkout's `409` (`این تمدید انجام نشد: …`, saying
where its money is: [a renewal overtaken](Store-API-Buying.md#a-renewal)), and for an online payment
[held for support](Store-API-Buying.md#a-payment-held-for-support), whatever its status, `پرداخت سفارش #53 برای بررسی به
پشتیبانی رسیده است؛ …`). Show it under the payment. Support's internal notes on an order are never in the API: a `failed`
order's `failure` says why in a word.

A payment's `to_wallet` is `true` when its money went to the customer's wallet instead of its order — paid after the
order had closed (paid another way, cancelled or left unpaid), a renewal not delivered, or an order refused at its
delivery (no longer a first purchase, or its service handed to another customer), its `note` saying why —: it paid
nothing of the order, and the wallet holds the money (`0.00` for a free one, which moved none). `not_renewed` is `true`
for the second case alone: a renewal paid whose service got another renewal its checkout did not show, so it was not delivered and its order
is `cancelled` — offer to renew again; the new preview shows what it would replace. Both are `false` for every other
payment.

A payment's `held` is `true` while it is an online payment held for support and still waiting — its order paid no
other way meanwhile: send the customer to support ([a payment held for support](Store-API-Buying.md#a-payment-held-for-support)) —,
else `false`. Its `reference` is an online payment's tracking code at its gateway, from when its page opened — the
customer quotes it to the gateway or to support ([paying online](Store-API-Buying.md#paying-online)); for a payment made
straight on a blockchain its transfer's hash, once paid —, `null` where there is none.

A payment's `money_in` is `true` while money came in on an online payment and is not settled yet — a receipt in the
gateway's review, a part of the sum, a transfer on a blockchain that is not final yet, or is less than the sum —, whatever became of its order, a
`cancelled` one included: tell the customer to wait and not to pay again, and offer no way to pay
([money in, not settled yet](Store-API-Buying.md#money-in-not-settled-yet)). Its `money_short` is `true` with it when a
transfer on a blockchain is final and less than the sum: while the payment has its `link` the customer does pay again, the
whole sum, and without it they write to support. Its
`takes_transaction` is `true` for a
payment made straight on a blockchain that is not paid nor held: the customer may give the hash of the transfer they made
(`POST /payments/{id}/transaction`: [the hash of a transfer](Store-API-Buying.md#the-hash-of-a-transfer)), also once its
page closed or its order was cancelled. Which of an order's payments to show, and what, is told
[there](Store-API-Buying.md#what-to-show-for-an-online-payment).

An order's `priced` is what it came to in the currencies its price was written in exactly — its plan's «ارز قیمت» and
«قیمت ثابت ارزی», the extras' or the builder's currency —, by code, after its discounts (`{}` for none); its `amount`
is the Toman it was sold at ([prices in another currency](Store-API-Buying.md#prices-in-another-currency)). A
payment's `currency` and `currency_amount` say what its gateway was asked in another currency than Toman (NOWPayments'
`USD` and `"5.60"`, Telegram Stars' `XTR` and `"93"`, a coin's `USDT` and `"1.20"`) — the order's `priced` amount in it, or its Toman converted as the payment was made —, `null` for
Toman; its `amount` stays the order's Toman. Show both on the order, the foreign sum as the API writes it with its code
(«۴۰۰٬۰۰۰ تومان (5.60 USD)», as the mini app's invoice does; `XTR` is written «Stars» and `TON` «GRAM»). Money such a payment brings back — a refund, a payment paid after its
order closed, a renewal not delivered — is what it was worth at the rate it was asked at, never more than its `amount`:
the wallet's line says the Toman.

### What came with an order

An order's `gifts` are what it was promised with its plan
([the gifts that come with a plan](Store-API-Shop.md#gifts-that-come-with-a-plan)) and what became of each, kept as they were
when it was made — `[]` for none:

```json
"gifts": [
  { "id": 71, "offer_name": "هدیه نوروز", "mode": "choice", "kind": "wallet", "words": "۷٬۲۰۰ تومان شارژ کیف پول", "amount": "7200.00", "traffic_gb": null, "percent": false, "max_amount": null, "plan_name": null, "code_days": null, "for_friend": false, "options": [], "status": "given", "reason": null, "given_at": "2026-03-20T10:00:05+00:00", "code": null, "code_ends_at": null, "order_id": null, "pick": { "offer_id": 4, "gift_id": 13 }, "code_used": false, "subscription": null },
  { "id": 72, "offer_name": "همراه خرید", "mode": "all", "kind": "code", "words": "کد ۲۰٪ تخفیف تا سقف ۵۰٬۰۰۰ تومان برای خرید یا تمدید بعدی", "amount": "20", "traffic_gb": null, "percent": true, "max_amount": "50000.00", "plan_name": null, "code_days": 14, "for_friend": false, "options": [], "status": "given", "reason": null, "given_at": "2026-03-20T10:00:05+00:00", "code": "GIFT-7K3M9Q", "code_ends_at": "2026-04-03T10:00:05+00:00", "order_id": null, "pick": null, "code_used": false, "subscription": null },
  { "id": 73, "offer_name": "همراه خرید", "mode": "all", "kind": "service", "words": "سرویس رایگان «یک‌هفته‌ای»", "amount": null, "traffic_gb": null, "percent": false, "max_amount": null, "plan_name": "یک‌هفته‌ای", "code_days": null, "for_friend": false, "options": [], "status": "given", "reason": null, "given_at": "2026-03-20T10:00:06+00:00", "code": null, "code_ends_at": null, "order_id": 58, "pick": null, "code_used": false, "subscription": { "id": 31, "name": "ali_3" } }
]
```

| Field | Meaning |
|---|---|
| `offer_name`, `mode` | the offer it came from, as it was then |
| `kind`, `words`, `amount`, `traffic_gb`, `percent`, `max_amount`, `plan_name`, `code_days`, `for_friend` | the gift, as in the catalogue. A lucky box not drawn yet has `kind` `null`, `words` «یکی از این‌ها: …» and its gifts, each in words, in `options` (`[]` for every other) |
| `status` | `promised` — given with the delivery —, `due` — on its way: the delivery has begun, or a gift that failed is tried again by itself, for three days, or for as long as the services of a free service's server are stopped —, `given` (`given_at`), `void` — not given, for the `reason` — or `taken_back` with the order's refund |
| `reason` | why a `void` one was not given, in the customer's words (`این هدیه برای خرید اول بود.`, `این هدیه با سفارش دیگر شما داده شد.`), else `null` |
| `code`, `code_ends_at`, `code_used` | a discount code given, when it ends, and whether an order was paid with it: show it with a copy button, struck out once used or ended; `code` is null once the shop forgot it, 8 weeks after an unused code ended |
| `order_id`, `subscription` | a free service's own order, and — once delivered — its service as `{ id, name }`: link to it |
| `pick` | of a `choice`, which gift it is, as `{ offer_id, gift_id }`: keep the `gift_id` as the pick when the customer takes the same checkout up again. `null` for the rest, and once the offer is gone |

- **They are beside what was bought**: an order's `traffic_bytes`, `days` and `devices` never count them, the service's
  `traffic`, `term` and `devices` do.
- **A free service is an order of its own**, `pricing` `gift` and `"0.00"`, listed with the rest: its `gift_of` is the order it
  came with (`null` for every other order). One whose delivery failed is `failed`, as any order's, and support retries it.
- **What comes later is told** by a notice, `purchase_gifts`
  ([notice types](Store-API-Notifications.md#notice-types)); read the order again then.
- **A refund of the order takes its gifts back** — but a code used already, and a free service the customer has paid for since
  or handed on — and wallet credit comes off the money given back.

## The wallet

`GET /wallet` → `200`
```json
{
  "balance": "380000.00",
  "credit": "0.00",
  "spendable": "380000.00",
  "usage_starts_off": false,
  "top_up": { "min": "10000.00", "max": "500000000.00", "presets": ["50000.00", "100000.00", "200000.00", "500000.00"], "random": ["73000.00", "128000.00"] },
  "transfer": { "min": "10000.00", "max": "5000000.00", "daily_cap": "10000000.00", "left_today": "9950000.00", "most": "380000.00" }
}
```

`balance` is the ledger's last line — below zero a debt (an agent's credit in use, or support's debit by hand), which a
top-up pays off first; `credit` is how far below zero an agent's buying may take their wallet (`"0.00"` for anyone
else); `spendable` is what the wallet can pay now, below zero while a debt is past the credit. `usage_starts_off` says
whether a service paid as it is used, bought now, would be made switched off: `spendable` is at or below the balance the
shop stops such services at (0, unless the shop set another). Show it before such a purchase, on every way to pay; a
creation fee the wallet pays is not counted in it ([a purchase](Store-API-Buying.md#a-purchase)). `top_up` is what the bot's «افزایش موجودی» offers: the smallest and the
largest top-up, the amounts shown as buttons, ascending, and — while the shop asks for them (none by default) — amounts
drawn at random within its range, shown after the presets, ascending, none a preset; each answer draws them anew. Send
any of them back as it is ([a wallet top-up](Store-API-Buying.md#a-wallet-top-up)). `transfer` is what the customer may
send another customer ([sending money to another customer](#sending-money-to-another-customer)); `null` while the shop
offers none.

`GET /wallet/transactions?page=` → `200`
```json
{
  "transactions": [
    { "id": 31, "type": "debit", "amount": "120000.00", "balance_after": "380000.00", "description": "پرداخت سفارش #51 (خرید)", "created_at": "2026-10-07T12:00:00+00:00" },
    { "id": 30, "type": "credit", "amount": "500000.00", "balance_after": "500000.00", "description": "شارژ کیف پول (سفارش #50)", "created_at": "2026-10-07T11:40:21+00:00" }
  ],
  "meta": { "page": 1, "per_page": 25, "total": 2, "last_page": 1 }
}
```

Newest line first, the lines the bot's «کیف پول» shows; `description` is Persian, ready to show — as it was kept, so
an amount in it (a refund's line) is in full Toman whatever the shop's display.

## Sending money to another customer

«انتقال موجودی»: a customer sends money from their wallet to another customer of the shop, found by their numeric
Telegram id, with no fee — as in the bot ([Bot settings](Bot-Settings.md#wallet-transfers)). Offer it while `transfer`
of `GET /wallet` is not `null`: off until the shop's admin switches it on, in any shop. Its numbers bound the amount:
from `min` to `most` — the least of the shop's `max`, the wallet's own balance (never an agent's credit) and what the
daily cap leaves today (`left_today`; with `daily_cap`, `null` when the shop sets none, counted from midnight on the
shop's clock). What their «پرداخت به ازای مصرف» services used and are not charged for yet is taken off the balance
first, and charged as the transfer is made: `most` may be a little under `balance` with no other limit in sight. With
`most` below `min` the customer can send nothing now: say so instead of the form — nor is anyone looked up for them then: `GET /wallet/transfer` answers a `422` under `errors.amount` that says why.

1. **Who it goes to** — `GET /wallet/transfer?telegram_id=7070` → `200`
   `{ "recipient": { "name": "Sara", "username": "sara" } }` (either may be `null`): show it, then ask the amount and
   for a confirmation of both. Nothing changes.
2. **Send it** — `POST /wallet/transfer`, with an `Idempotency-Key` header (a new UUID for each transfer the customer
   confirms) and a recent sign-in ([a recent sign-in](Store-API-Account.md#a-recent-sign-in): a token that leaked
   gives no money away; a `403` asks for `POST /me/reauthenticate` first). The money moves at once.

`POST /wallet/transfer` request
```json
{ "telegram_id": "7070", "amount": "50000" }
```

`POST /wallet/transfer` → `200`
```json
{
  "transfer": { "id": 9, "amount": "50000.00", "recipient": { "name": "Sara", "username": "sara" }, "created_at": "2026-10-14T12:00:00+00:00" },
  "wallet": {
    "balance": "330000.00",
    "credit": "0.00",
    "spendable": "330000.00",
    "usage_starts_off": false,
    "top_up": { "min": "10000.00", "max": "500000000.00", "presets": ["50000.00", "100000.00", "200000.00", "500000.00"], "random": [] },
    "transfer": { "min": "10000.00", "max": "5000000.00", "daily_cap": "10000000.00", "left_today": "9950000.00", "most": "330000.00" }
  }
}
```

`telegram_id` and `amount` go as a customer types them (numbers, or text with Persian digits, separators, «هزار» and
«تومان»: [conventions](Store-API.md#conventions)), or `amount` in the API's format (`"50000.00"`). `amount` is whole
Toman whatever the shop's display: where it drops zeros or counts Rial, read what the customer typed in the unit they see,
send the Toman it makes, and confirm it with the full Toman beside it
([showing a price](Store-API-Shop.md#showing-a-price)). `wallet` is the
customer's wallet as it is now. Each wallet's history gets a line naming the other customer (`انتقال موجودی به Sara
(@sara)`, `دریافت موجودی از Ali (@ali)`). The recipient is told in the bot and among their notices (`wallet_received`),
the customer among their notices and in Telegram (`wallet_sent`). The report group hears of every one.

Sent again with the same `Idempotency-Key` — a network retry —, the answer is the transfer that key made and the wallet
as it is now: never a second transfer, even for two at the same moment. The same key with another `telegram_id` or
`amount` is a `422` under `errors.idempotency_key` (`این درخواست پیش‌تر با مبلغ یا گیرنده دیگری فرستاده شده بود و این بار چیزی منتقل نشد. …`: the customer's words; the
field tells your code), as is a missing or malformed one.

Every refusal is a `422`, in words to show as they are — an amount in them in the shop's `price_display` (the examples
show the default, full Toman):

| Under | When |
|---|---|
| `errors.status` | the shop does not offer it now (`انتقال موجودی در این فروشگاه فعال نیست.`) |
| `errors.telegram_id` | no number (`شناسه عددی تلگرام را وارد کنید: …`); no customer of this shop has it (`مشتری‌ای با این شناسه تلگرام در این فروشگاه نیست؛ …`); the customer themselves; a banned account |
| `errors.amount` | the customer can send nothing now, `GET` too: less than the least in the wallet (`برای انتقال، دست‌کم ۱۰٬۰۰۰ تومان موجودی در کیف پول لازم است.`), a wallet below zero (`کیف پول شما … بدهی دارد؛ تا بدهی صاف نشود، چیزی منتقل نمی‌شود.`) or the daily cap used up (`… امروز پر شده است؛ …`); no whole number of Toman (`مبلغ را به تومان و بدون اعشار بنویسید.`); below the least (`کمترین مبلغ انتقال ۱۰٬۰۰۰ تومان است.`) or above the most (`بیشترین مبلغ هر انتقال … است.`); more than the balance (`موجودی کیف پول شما (…) برای این انتقال کافی نیست.`, with `اعتبار نمایندگی منتقل نمی‌شود.` for an agent); past the daily cap (`سقف انتقال روزانه … است و امروز تا … دیگر می‌توانید منتقل کنید.`, or `… امروز پر شده است؛ …`) |

Each `GET` — and each `POST`, which looks the recipient up again — counts: at most 10 in 10 minutes per customer,
together with [service transfers'](#handing-a-service-to-another-customer); and at most 10 transfers an hour. Past
either, a `429` with `Retry-After`.

## The referral program

`GET /referral` → `200`
```json
{
  "enabled": true,
  "rate": 10,
  "renewal_rate": 5,
  "first_only": false,
  "start_gift": { "referrer": "20000.00", "invitee": "10000.00", "trigger": "purchase" },
  "reward": { "every": 5, "plan": { "id": 4, "name": "یک‌ماهه" } },
  "code": "k7m2xq9p",
  "bot_link": "https://t.me/amo_shop_bot?start=ref_k7m2xq9p",
  "invited": 3,
  "earned": "36000.00",
  "rewards": 0
}
```

- `code` — the customer's invite code, made the first time it is asked for, program on or not.
- `bot_link` — the bot's invite link with it; `null` while the bot's @username is unknown.
- The site's own invite link is yours to build — `https://shop.example.com/?ref=k7m2xq9p` — and to honour: keep the
  code the visitor arrives with and send it as `referral_code` with their sign-in
  ([invite codes at sign-up](Store-API-Sign-In.md#invite-codes-at-sign-up)).
- `invited` — the customers their code brought; `earned` — what those brought them, in Toman.
- While `enabled`, a referred customer's payment that brings money in — a card transfer, for anything; not a wallet
  payment — earns the referrer `rate` percent (whole Toman, rounded down) into their wallet — a renewal's
  `renewal_rate` instead (0: renewals earn nothing) —; with `first_only`, only that customer's first. One level: a
  referral's referrals earn the referrer nothing. A wallet top-up given back (its money out of the shop) takes its
  commission back out of the referrer's wallet (a `referral_commission_back` notice); a purchase's, a renewal's or an
  extra's refund, whose money stays in the shop as wallet credit, leaves it.
- `start_gift` («هدیه شروع», `null` while there is none) — Toman to the referrer's wallet (`referrer`) and to the
  newcomer's own (`invitee`), once a newcomer: as they join (`trigger` `join`) or as their first purchase is paid
  (`purchase` — any way to pay; a service given free is no purchase). Both are told (`referral_start_gift` notices).
- `reward` («جایزه دعوت», `null` while there is none) — each time `every` more of the newcomers their code brought
  have bought (a purchase with a price, not refunded since), a service of `plan` is given to them free (a `referral_reward` notice, then the service as any
  order's); `rewards` — how many they were given.
- While an alert on their referrals stands — support's, when they look made up —, no start gift and no reward is given,
  and none of what was held back later; commissions are as ever.

## Gift codes

A gift code («کد هدیه») is worth Toman in the wallet or a plan's service given free, and is taken once — by one
customer of the shop, the bot's «🎁 کد هدیه» and the website alike ([gift codes](Gift-Codes-And-Lucky-Wheel.md#gift-codes)).

`POST /gift-codes/redeem` `{ "code": "nowruz-7k3m 9qxapt" }` → `200`
```json
{
  "gift": {
    "kind": "wallet",
    "words": "۵۰٬۰۰۰ تومان شارژ کیف پول",
    "balance": "430000.00",
    "order": null,
    "subscription": null
  }
}
```

- Send the code as the customer typed it: any case, dashes and spaces anywhere, Persian digits — the shop reads it as
  it keeps it (capital Latin letters and digits).
- `words` is what it gave, ready to show — a wallet code's Toman in the shop's `price_display`. A wallet code answers the `balance` it brought the wallet to; a plan's code the
  `order` its service was given by — `fulfilled`, or `failed` and waiting for support's retry, as any order — and, once
  delivered, its `subscription` ([services](#services)); `balance` is then `null`. Nothing is sent in Telegram: your
  site shows it.
- Refused, a `422` with the reason under `code`, worded for the customer: the shop takes no codes now (its switch is
  off), no such code, taken — by this customer or another —, past its last day, or its service cannot be delivered right
  now (no server delivers the plan: the code stays the customer's to try again later).
- Every try counts against the customer and the address network it came from until it names one of the shop's codes:
  10 wrong ones an hour for a customer, 30 for a network, then a `429` whose `Retry-After` says the wait — so codes are
  not guessed.

## Codes their orders gave them

A gift that comes with a plan may be a discount code — for the customer's own next order, or for a friend's first purchase
([Purchase gifts](Purchase-Gifts.md#discount-codes-as-gifts)). It is no gift code: it goes with an order as `discount_code`
([discount codes](Store-API-Buying.md#discount-codes)). `GET /discount-codes` lists the ones still good for something:

`GET /discount-codes` → `200`
```json
{
  "codes": [
    { "code": "GIFT-7K3M9Q", "words": "۲۰٪ تا سقف ۵۰٬۰۰۰ تومان", "type": "percent", "value": "20.00", "max_discount": "50000.00", "for_friend": false, "ends_at": "2026-11-15T12:00:00+00:00" },
    { "code": "GIFT-R4TW8B", "words": "۱۰٪", "type": "percent", "value": "10.00", "max_discount": null, "for_friend": true, "ends_at": "2026-11-05T12:00:00+00:00" }
  ]
}
```

- Their own come first, then a friend's, the soonest to end first. One used, ended or taken back with its order's refund is
  not listed; one held by their own unpaid order still is, as that order may be paid without it.
- **`for_friend` false** — at the checkout, offer it for a tap in place of typing: check it as any code. Anyone else who types
  it is told there is no such code.
- **`for_friend` true** — show it with a copy or a share button, never at their own checkout: they are refused it (`این کد را
  برای دوستتان گرفته‌اید؛ خودتان نمی‌توانید از آن استفاده کنید.`).
- `words` is what it takes off, ready to show; `type` is `percent` or `fixed`, `value` its percent or its Toman, `max_discount`
  a percent's ceiling.
- Its own codes are left out for a customer the perks do not reach (`GET /me`'s `perks` false): no code holds for them.

## Test accounts

A free test account («اکانت تست») is a short service of a server's terms, taken once in a while — the bot's
«🧪 اکانت تست» and this API alike, under one quota ([Test accounts](Test-Accounts.md)). Offer it while
`shop.programs.test_accounts` of `GET /` is true; while it is not, both requests are a `404`
(`این فروشگاه فعلا اکانت تست نمی‌دهد.`).

`GET /test-account` → `200`
```json
{
  "offers": [
    { "server": { "id": 1, "name": "آلمان" }, "traffic_mb": 500, "duration_hours": 24, "on_hold": true }
  ],
  "refusal": null
}
```

`offers` are the servers giving the customer a test now, in the shop's order: `traffic_mb` megabytes (`0` no limit),
`duration_hours` hours (`0` no limit), counted from the first connection while `on_hold`, else from when it is taken.
When they can take none, `offers` is empty and `refusal` says why in the bot's words — their quota spent (and from when
the next one is theirs), the day's tests given out, tests for newcomers alone.

First, as the bot asks before it gives anything for free, the account must have a Telegram account (the bot's quotas
count people by it: `این بخش برای حساب‌هایی است که به تلگرام وصل‌اند؛ …`), its own phone number while the shop asks
one before everything or before a free test (`shop.phone_required`, or `shop.phone_moments` has `test`:
`اول در ربات فروشگاه شماره موبایل خود را تایید کنید و بعد دوباره امتحان کنید.`) — an Iranian one while the shop takes
those alone (`shop.phone_iran_only`; another country's on file: `این فروشگاه فقط شماره‌های ایران (‎+98) را می‌پذیرد؛ …`)
— and the shop's required channels joined, as Telegram says now (`اول در «…» عضو شوید و بعد دوباره امتحان کنید.`).
The shop's admins pass, and whoever manages the shop from the bot (the owner's linked account, an agent in their own
bot), and a customer support excused from the number (`GET /me`'s `phone_exempt`) is not asked it.
Short of any, `GET` answers it as `refusal` with no offers, and `POST` as a `422` on `status` in the same words.
While the shop asks for its channels, a customer's requests that check them — these, a spin of the wheel and, in the
mini app, an order, a gift code or a service added by its link — are held to 20 a minute, counted only as Telegram is
asked (a membership confirmed a few minutes ago asks it nothing): past them, a `429` (`درخواست‌های زیادی فرستاده‌اید؛ …`) with `Retry-After`.

`POST /test-account` `{ "server_id": 1 }` takes one there: `201` with `{ "subscription": … }`, the service as
[services](#services) shows it, `is_test` true, made at once and counted against the quota. Nothing is sent in
Telegram: show it. Refused: a `422` on `server_id` for a server that gives none now
(`این سرور الان اکانت تست نمی‌دهد؛ صفحه را دوباره باز کنید.`) or cannot make one now; a `422` on `status` when the
bot's first questions or the quota refuse, in their words; a `502` when the server's panel failed (`اکانت تست ساخته نشد: …`) — nothing of the quota
spent.

## The lucky wheel

The lucky wheel («گردونه شانس») is the bot's «🎡 گردونه شانس», spun from here
([the lucky wheel](Gift-Codes-And-Lucky-Wheel.md#the-lucky-wheel)): one cooldown and one wallet for both. Offer it while
`shop.programs.wheel` is true.

`GET /wheel` → `200`
```json
{
  "slices": [
    { "label": "۵۰ هزار تومان", "kind": "wallet" },
    { "label": "پوچ", "kind": "nothing" },
    { "label": "۵ گیگ حجم", "kind": "traffic" }
  ],
  "cost": "10000.00",
  "cooldown_hours": 24,
  "next_spin_at": null
}
```

`slices` are the wheel's slices in order, each its words (the shop's own, as written: «۵۰ هزار تومان» is a label, not an
amount the display shows) and its `kind` — `nothing` («پوچ»), `wallet`, `traffic`,
`days` (on one of the customer's running services) or `plan` (a free service); `cost` a spin's price from the wallet
(`"0.00"` free); `next_spin_at` when they may spin next, `null` now.

`POST /wheel/spin` spins it: the cost comes off the wallet, the shop draws a slice among those that can reach the
customer now, and gives its prize at once. Send the cost your page shows, `{ "expected_cost": "5000.00" }` (`cost` as
`GET /wheel` gave it): when the shop changed it since, nothing is spent and the answer is a `409` on `expected_cost` that
names the cost now — read the wheel again and let them decide. Without a body the spin takes the cost as it is.

`POST /wheel/spin` → `200`
```json
{
  "slices": [
    { "label": "۵۰ هزار تومان", "kind": "wallet" },
    { "label": "پوچ", "kind": "nothing" },
    { "label": "۵ گیگ حجم", "kind": "traffic" }
  ],
  "landed": 0,
  "given": true,
  "unsure": false,
  "words": "بردید: ۵۰ هزار تومان. ۵۰٬۰۰۰ تومان به کیف پول شما اضافه شد؛ موجودی: ۹۰٬۰۰۰ تومان.",
  "failure": null,
  "refunded": false,
  "next_spin_at": "2026-10-09T09:30:00+00:00",
  "balance": "90000.00"
}
```

- `landed` is the index in `slices` the wheel stopped at: turn the wheel to it, then show `words` — the slice's label,
  then what was given, its amounts in the shop's `price_display`. The shop decides; the page only draws what it decided.
- `given` — the prize was given (a `nothing` slice gives nothing and says so). A plan's service is delivered as any
  order; once it is, it is among their services.
- A prize that could not be given gives the cost back (`refunded`) and starts no cooldown: `failure` says why, and
  `words` that they may spin again.
- `unsure` — the server did not say whether it added the traffic or days. The prize is being checked, not lost: do not
  show it as one not given. The spin counts, nothing is refunded, and what is found comes as a notice (`service_granted`,
  or `prize_not_added`).
- `balance` is the wallet after it. Nothing is sent in Telegram: show `words`.

Refused before anything is spent, a `422` on `status` in the bot's words — `GET /wheel` too for the second and the
third: what the bot asks before a free spin, as it does before a free test ([test accounts](#test-accounts)) — the
number only while the shop asks it before everything (`shop.phone_required`); the wheel
switched off; for buyers only, and they have bought nothing; too soon (and from when they may spin); no slice that can
reach them now; the wallet short of the cost (what a spin costs, and how much is missing, in the shop's
`price_display`).

## The nightly draw

The nightly draw («قرعه‌کشی شبانه») picks its winners once a day, at the shop's draw time, among those who paid since the
last draw ([nightly draws](Loyalty-Cashback-And-Draws.md#the-nightly-draw)). `GET /lottery` is the customer's view of it,
while `shop.programs.lottery` is true (else a `404`, `این فروشگاه فعلا قرعه‌کشی شبانه ندارد.`):

`GET /lottery` → `200`
```json
{
  "next_draw_at": "2026-10-08T18:30:00+00:00",
  "winners": 3,
  "prize": "۵۰٬۰۰۰ تومان شارژ کیف پول",
  "per_buyer": false,
  "entries": 2,
  "last_draw": {
    "drawn_at": "2026-10-07T18:30:05+00:00",
    "winners": [{ "name": "علی ر***", "me": false }, { "name": "کاربر ***", "me": true }]
  }
}
```

`next_draw_at` is when the next draw is: the time a draw came due while it is not made yet — today's, or just after
midnight the day before's, so it may be a moment just past —, else the draw time of the next day to come (today's while
it is ahead, tomorrow's once today's is drawn); `winners` how many each draw picks; `prize` each winner's, in words —
a wallet prize's Toman in the shop's `price_display` — (`null` while none is set); `entries` the customer's entries in the next draw so far, counted as the draw will count
them — one per paid order, or one in all with `per_buyer` (none for a shop admin, or an agent while the draw leaves
agents out); `last_draw` the last draw's winners — a first name and the next name's first letter, the rest hidden, `me`
the customer themselves — `null` before the first.

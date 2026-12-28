[فارسی](fa/Service-Claims.md)

# Services added by their link

A customer adds a service you made by hand on a panel to their account by sending the bot its link: its subscription
link, or one of its configs. «افزودن سرویس با لینک» is for the clients you make on the panel itself — for a customer
who paid you some other way, a friend, a replacement — so they still see them in «سرویس‌های من», renew them and buy
extras for them like any service the shop sold. The main shop's alone, and off until you switch it on.

## Switching it on

«تنظیمات ربات › افزودن سرویس با لینک» ([Bot settings](Bot-Settings.md#services-added-by-their-link)), in the main shop:

- **«مشتری‌ها بتوانند سرویس را با لینکش اضافه کنند»** (off) — on, a customer may send a service's link to add it to
  their account; off, a link sent to the bot is a message it does not understand, and the services added already
  stay. Its notes link to the report group and to the services added this way.

An agent's shop never takes one: its services are sold from the agent's traffic, and the clients made by hand are on
your panels.

## What the customer does

They send the link to the bot — anywhere the bot waits for nothing else —, or tap «➕ افزودن سرویس» under
«سرویس‌های من» and send it there. The bot takes:

- a **subscription link** — `https://…/sub/…` as the panel gives it, through another domain or path too: the part of
  it that names the client is what counts;
- a **config** — `vless://`, `vmess://`, `trojan://`, `ss://`, `hysteria2://` (`hy2://`) or `tuic://`: its id or
  password is what counts. On a Rebecca server only a VLESS or VMess config does: its Trojan and Shadowsocks passwords
  are hashes the panel looks nothing up by, so send the subscription link there. On a Remnawave server a VLESS, Trojan
  or Shadowsocks config does. On an NX-Panel server a config counts by its UUID, password or Shadowsocks key, matched
  against the panel's 3,000 oldest users; on a Hiddify Manager server by the user's UUID, which every config carries as
  its id, its password or its Shadowsocks 2022 key; on an S-UI or F-UI server by its UUID, password or key, matched
  against the panel's first 2,000 clients; on a VPN-UI server by a config of an Xray protocol but Shadowsocks; on a
  Guard server by its UUID or password, matched against every user's server key — a link's access key matching one user
  wins over a config matching another, and two users matched alike claim nothing; on a Zagros server by a VLESS, VMess,
  Trojan or Shadowsocks config of its Xray inbounds alone — its subscription link claims nothing there, since the shop
  could ask the panel whose a link is only by opening it ([Servers](Servers.md#zagros)). On a W-UI server no config
  does: send the customer's subscription link. On a Marzneshin server a config counts by its id or password, but not one
  of a host with a fixed id or password, which is everyone's; on an Eylandoo server, of the configs, only a sing-box one
  counts, by its id or password (the user's in the panel's list);
- an **SSH link** — `ssh://user:password@host:port`, on an X-Panel server, which has no subscription links: its username
  names the user, and its password must be that user's.

On a WGDashboard, wg-easy or IBSng server nothing is claimed by a link: the first two give a customer a file, and a
`.conf` pasted or sent claims nothing; IBSng gives a username and password alone.

A subscription link names its client by a part the panel put in it: NX-Panel's user's or VPN-UI's account's subscription
id, Hiddify's user's UUID, Guard's user's 32-character access key, W-UI's customer's token — not that of the link one
user of several may have —, S-UI's and F-UI's client's name on the panel — for a client the shop made, which ends in a
secret tail; a client made by hand on either has no tail, so its name is no secret: it is found by a config alone.
Marzneshin's and Eylandoo's links hold the user's name beside its key or token: the name may be short, and the whole key
or token beside it must be that user's. A «پنل سفارشی» server's users are not found by a link at all: a link or a config
of theirs claims nothing, and its panel is never asked, so one out of reach never makes the answer "try again" ([Custom
panel](Custom-Panel.md#limits)).

A message may hold the link among other words, or several of a service's configs: its links are read together, five
at most, so an unrelated address beside them does no harm.

Sent at no step — not after «➕ افزودن سرویس» —, a subscription link counts only on an address the shop's own links
are on: a server's panel address, its «آدرس اشتراک», or the address of its newest service's link. Any other web
address — a channel's post forwarded, a website — is a message the bot does not understand, and asks no panel. After
the button, any link is looked for.

The shop asks its panels whose client it is, in the servers' order, and adds it to the customer's account at once:
«✅ سرویس … روی لوکیشن … به سرویس‌های شما اضافه شد.», with «📊 مشاهده سرویس» under it. From then on it is one of their
services, as its panel has it: its traffic, its term (a deadline — what is left of it counts as its term —, or one
waiting for the first connection), its IP limit. One you switched off on the panel while it still runs comes switched
off, as if support had switched it off here ([Services](Services.md#a-services-dialog)); one that ended — its time or
traffic used up, switched off by the panel or not — comes ended, to renew, and while the shop removes ended services
([Bot settings](Bot-Settings.md#ended-services)) their hours count from the claim, not from an end long past. On a
server that delivers configs ([what customers get](Servers.md#what-customers-get)), its configs are read as it is
added, and a client its panel serves no subscription link for comes all the same when the server hands over configs
alone.

A link the bot does not take is said in a word, every one a bot text you may reword
([Bot texts reference](Bot-Texts-Reference.md)):

| What happened | The bot says |
|---|---|
| No service's link in the message | after «➕ افزودن سرویس»: that it is no service's link, and what to send — the link is still awaited; sent at no step, it is any message the bot does not understand («متوجه نشدم») |
| None of the panels has the client | after «➕ افزودن سرویس»: no service was found with this link; sent at no step, it is any message the bot does not understand |
| Another customer has it already | it is in another account; if it is theirs, they contact support |
| It is the customer's own already | it is in their services already, with «📊 مشاهده سرویس» |
| Another service of that server has the same name but for its letters' case («Reza_1» and «reza_1»), which the shop's database takes for one | to contact support: rename one of them on the panel, or, when the other is gone from its panel («حذف‌شده»), delete it from the shop |
| The panel serves no subscription link for it, on a server that hands over the link | to contact support: a customer there gets the subscription link ([Servers](Servers.md#what-customers-get)) |
| A panel that might have it did not answer, or could not look through all its users | to try again a little later |
| More than 10 links in 10 minutes | to try again in so many minutes: each link sent asks every panel |

A link sent while the customer is in the middle of something else — writing a ticket, typing an amount — is part of
that, not a claim.

On the shop's website the same is `POST /subscriptions/claim`
([Store API: after buying](Store-API-After-Buying.md#adding-a-service-by-its-link)).

## Who gets it

**The first customer to send it.** A client the shop keeps already — any customer's service, in any shop, a free test
too — is never taken from them. So send a link only to the customer it is for, and ask them to add it soon. One
exception: a customer's own service the shop lists as gone from its panel («حذف‌شده»), whose client is on the panel
again, comes back to them as a service added now, with its plan and «تمدید خودکار» — unless an order of it is still
open (a renewal whose delivery failed, waiting for your retry or refund): then the record stays, and the link says the
service is theirs already. Anyone else's such record refuses the link, for you to look into. Nor is the old client a
move left on a panel, to be removed once that panel answers ([Services](Services.md#moving-services)), ever added: its
service is on its new server, and the link is refused as that service's — the customer's own already, or another's —,
or, that service deleted since, as found on no server.

A panel added twice, to sell two locations, is one panel here: a client sold on either of its servers is kept already.
**Only the address tells**, so give both servers the same one: a panel added under two addresses (its name and its IP,
say) is taken for two, and a customer's service on one could then be added by whoever has its link through the other
([one panel as two servers](Servers.md#one-panel-as-two-servers)).

**A «پرداخت به ازای مصرف» service** whose client is on its panel again is not added back by its link: the bot says it was
such a service, and to contact support. Nor is any client added by its link ever put on such a plan.

Every service added this way is reported in the report group's «خریدها» topic: who, which client, which server
([Report group](Telegram-Group.md#the-topics)). A service in the wrong account is put right from its dialog in the
panels: «حذف فقط از فروشگاه (کلاینت روی پنل می‌ماند)» removes it from the shop and leaves its client working on the
panel; the right customer then sends the link again. The list of services finds them under «افزوده‌شده با لینک»
([Services](Services.md#services-added-by-their-link)).

## Renewing one

A service added by its link has no plan. Its first renewal — «تمدید» on its screen, or «♻️ تمدید سرویس» in the menu —
asks the customer to pick one among the plans offered in renewals on its server («در تمدید», a plan only renewed too:
[Plans](Plans.md#where-it-is-sold)) — whether or not the server takes new sales now: a renewal makes no new client —,
each at their renewal price, their category asked first when they are in more than
one ([Bot guide](Bot-Guide.md#renewing)). The renewal then goes as any other, and **the plan they paid for becomes the
service's plan**: its next renewal is on it, and «تمدید خودکار» may renew it. While the builder
is on, the customer may renew it with a package they build instead, and it keeps having no plan
([Custom services](Custom-Services.md#renewing-a-built-service)). With neither such a plan on its server nor the
builder, it cannot be renewed («فعلا پلنی برای تمدید این سرویس نداریم …»). A refund of that
first renewal ([Orders and payments](Orders-And-Payments.md#refunds)) takes the plan back with the time and traffic it
gave: the service has no plan again, to pick at its next renewal. Extra traffic, time and devices work from the start, at the shop's prices ([Bot settings](Bot-Settings.md#extra-traffic-time-and-devices)).

## Watch out for

- **A link is a key.** Whoever has it can use the service, and — while it is in nobody's account — add it to theirs.
  Send it to its customer alone, and keep the subscription ids and passwords the panel makes: one you type by hand can be
  guessed (one set to the client's own name is never matched at all, so such a client is added by a config).
- **Your own clients on the panel** can be claimed too, by anyone with their link: keep the switch off if you hand
  links around, or keep such clients on a server the shop does not know.
- **A client's name stays as you made it.** The shop does not rename it; its comment and Telegram id on the panel
  become the customer's as it is added, as for a service [handed to another customer](Services.md#handing-a-service-to-another-customer)
  (a panel that does not answer then gets them at the shop's next change of it: a renewal, extras).
- **Each link sent asks every panel** for its whole list of clients, which is why a customer has 10 tries in 10
  minutes. A panel the shop leaves alone after a failure is not asked: for a link it holds, the bot says to try again
  later, until the panel answers again.

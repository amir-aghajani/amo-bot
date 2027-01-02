[فارسی](fa/Servers.md)

# Servers

«سرورها», the owner's alone: the VPN panels the shop sells on — 3X-UI v3, PasarGuard 3.1+, HMPanel 2.5+, Marzban 0.8+,
Rebecca 1.0+, Remnawave 2.1+, NX-Panel 0.1+, Hiddify Manager 10.50+, S-UI 1.6.8+, Guard (the new Guard, not GuardCore),
Zagros 1.1.6+, F-UI 1.6.10.5+, W-UI 3.3.0+, VPN-UI 1.9.3+, Marzneshin 0.6.0+, Eylandoo (EylanPanel, as of August 2026),
WGDashboard 4.3.5+, wg-easy 15.2.0+, X-Panel 3.9.7+ or IBSng A1.24 — or another panel with an HTTP API, as a «پنل
سفارشی» you describe ([Custom panel](Custom-Panel.md)): one that sets each user's terms, one whose customers sign in
with a username and password, or a reseller's that sells fixed packages ([below](#a-server-that-sells-packages)). Every
shop sells on the same servers: an agent's plans are built on them too, and a server's services are every shop's. An
agent's panel has no servers page.

**Try each server before customers buy on it.** A connector never takes an answer it does not understand as a verdict.
How each judges its panel's answers is tested against the panels' recorded descriptions and stand-ins of them, not
against live panels, and for HMPanel and PasarGuard there is no recorded description: [Drivers](Drivers.md) lists what
those two assume. Marzneshin, Eylandoo, WGDashboard, wg-easy, X-Panel and IBSng were not tried on a live panel at all:
their connectors were written from the panels' own code, Eylandoo's from its API reference. So give a new server a free
test of your own first ([test accounts](#test-accounts)) — make it, connect with what the customer gets, use some
traffic, press «به‌روزرسانی از پنل», see on the panel that it ends at its traffic and at its time, delete it — or, on a
server that gives no tests, one cheap plan bought by yourself. What to look at on one panel above all is in
[its section](#the-connectors).

## The list

Every server, in the order it was added: its name — a link to [its page](#a-servers-page) —, its connector and panel
address, and in amber why it cannot sell, when it cannot; then «وضعیت», «اینباندها» («۳ از ۵ برای فروش»; «۳ از ۵ پکیج
برای فروش» on a server that sells packages), «اشتراک‌های فعال» — every shop's, with « / 200» when it has a capacity —
and «آخرین بررسی».

| «وضعیت» | Means |
|---|---|
| «غیرفعال» | You switched it off — whatever else is true of it |
| «خطا در اتصال» | The last contact with its panel failed; the ⓘ beside it says why: what to fix, and under it, on a line of its own, the technical detail (the panel's own words, or cURL's) |
| «متصل» | The last contact worked |
| «بررسی نشده» | Never contacted |

## Adding a server

«افزودن سرور» asks which software runs the panel — «3X-UI», «PasarGuard», «HMPanel (HMray)», «Marzban», «Rebecca»,
«Remnawave», «NX-Panel», «Hiddify Manager», «S-UI», «Guard», «Zagros», «F-UI», «W-UI», «VPN-UI», «Marzneshin»,
«Eylandoo», «WGDashboard», «wg-easy», «X-Panel», «IBSng» or «پنل سفارشی», each with its notes and, but the last, a link
to its project —, then its form («پنل سفارشی»'s: [Custom panel](Custom-Panel.md#adding-one)):

| Field | What it takes |
|---|---|
| «نام سرور» | 100 characters at most. **Customers see it**: it is the server's «لوکیشن» in the bot, on the shop's website and its status page — name it as a customer should read it («آلمان ۱») |
| «ایموجی پرمیوم نام» | Optional: a premium emoji from the bot's list ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md#premium-emoji)). Picked, its plain emoji becomes the name's first, and the bot draws that one premium: the location's button gets it as its icon — in place of the «🌍» its wording starts with —, and the texts that name the location (`%server%`) show it in its place. The website, the status page and the panels show the plain one. While it is chosen the name must start with an emoji |
| «آدرس پنل» | The panel's own address, 255 characters at most, http or https, with its secret path where it has one and without any page of it after that: [each panel's address](#what-each-panel-asks-for). No `user:pass@`, `?` or `#` |
| «احراز هویت» | «توکن API» (3X-UI, Remnawave, NX-Panel, S-UI, F-UI, W-UI, X-Panel) or «کلید API» (PasarGuard, HMPanel, Rebecca, Hiddify Manager, Guard, Eylandoo, WGDashboard) — recommended —, or «نام کاربری و رمز». HMPanel, Rebecca, Remnawave, NX-Panel, Hiddify Manager, W-UI, Eylandoo, WGDashboard and X-Panel offer their key or token alone: the shop signs in to them no other way. Marzban, Zagros, VPN-UI, Marzneshin, wg-easy and IBSng offer «نام کاربری و رمز» alone: their APIs have no keys. To wg-easy and IBSng the username and password go with every call, and X-Panel's token stands in the address of its calls: give these three an `https` address |
| «توکن API» / «کلید API» | The whole token or key, made on the panel: [where, and with which rights](#what-each-panel-asks-for) |
| «نام کاربری» / «رمز عبور» | The panel admin the shop signs in as: [which one, on each panel](#what-each-panel-asks-for) |
| «محدودیت تعداد کاربر» | Zagros only: which of the panel's limits holds a service to its plan's devices — «محدودیت IP», the default, «محدودیت دستگاه (HWID)» or «هر دو» ([Zagros](#zagros)) |
| «آدرس اتصال مشتری» | X-Panel only: the host customers connect to, where it is not the host of «آدرس پنل» — a host name or an IP, without `http://` and without a port. Blank: the panel address's host ([X-Panel](#x-panel)) |
| «کلید TOTP» | 3X-UI and VPN-UI only, when the two-factor login of the admin the shop signs in as is on: the Base32 secret the panel showed as you turned it on. The shop makes each sign-in's code from it |

Under «تنظیمات پیشرفته»:

| Field | What it takes |
|---|---|
| «کلید دروازه» | Remnawave only, for a panel behind an auth portal (Caddy's or TinyAuth): the portal's API key — TinyAuth's whole `Basic …` value —, sent with every call. Blank for a panel without one ([Remnawave](#remnawave)) |
| «ساعت سرور پنل» | Hiddify Manager and Eylandoo only: the zone of the panel server's clock. Hiddify writes a service's last day and last connection in it — «تهران (نصب معمولی)», the default, «UTC (نصب Docker)», «مسکو (نصب برای روسیه)» or «شانگهای (نصب برای چین)» ([Hiddify Manager](#hiddify-manager)) —, and Eylandoo a service's last day: «تهران», the default, «UTC», «مسکو» or «شانگهای»; many servers abroad run on UTC ([Eylandoo](#eylandoo)) |
| «بررسی گواهی TLS» | On. Off for a panel with a self-signed certificate: anyone on the way to the panel can then read its token or password |
| «تایم‌اوت اتصال (ثانیه)» | 5 to 120, 30 by default: how long a call to the panel may take (connecting gives up after 10 seconds at most) |
| «آدرس اشتراک» | Blank: the subscription links are the panel's own. Set, the full prefix before the link's token, when the links must come from another address (a reverse proxy): `https://sub.example.com/sub` (HMPanel's links: `https://sub.example.com/s`; Remnawave's, the prefix before the user's short id: `https://sub.example.com`; NX-Panel's, the prefix before the user's subscription id; S-UI's and F-UI's, the prefix before the client's name; W-UI's, the prefix before the link's token: `https://sub.example.com/subscribe`; VPN-UI's, the prefix before the subscription id; Guard's, the prefix before the user's access key, its link tag included; Zagros's, the prefix before the link's token, in place of what its «Subscriptions» page gives; Marzneshin's, the prefix before the user's name, its `/sub` included; Eylandoo's, the prefix before the link's token and the user's name). WGDashboard, wg-easy, X-Panel and IBSng have no such field, for they have no subscription links. Hiddify Manager's is the users' link up to the user's UUID — its domain and user path (`https://sub.example.com/UserPath`) —, and is required where the panel does not tell the shop its user path ([Hiddify Manager](#hiddify-manager)) |
| «اتصال از طریق پراکسی SOCKS5» | Off: the shop talks to the panel directly. On, every request the shop makes to this panel goes through a SOCKS5 proxy ([below](#a-panel-behind-a-socks5-proxy)), and these appear: |
| «آدرس پراکسی» | The proxy's host name or IP address, without `socks5://` and without a port: `proxy.example.com`, `203.0.113.10` (an IP typed in Persian digits is read as the same IP) |
| «پورت پراکسی» | 1 to 65535, 1080 by default |
| «نام کاربری پراکسی» / «رمز پراکسی» | Blank for a proxy without a login. A password only with a username |
| «تحویل سرویس» | What a customer gets for a service on it: «لینک اشتراک» — the default, but on a panel that has no links: a new WGDashboard or wg-easy server starts with «کانفیگ», a new X-Panel or IBSng one with «نام کاربری و رمز» —, «کانفیگ», «لینک اشتراک و کانفیگ», «نام کاربری و رمز» or «لینک اشتراک و نام کاربری و رمز» — the last two offered only where the server's panel gives them ([what customers get](#what-customers-get)) |
| «کانفیگ‌های داخل لینک» | Shown while «تحویل سرویس» is «لینک اشتراک» or «لینک اشتراک و نام کاربری و رمز». On — the default —, customers may open the configs inside the link, each with its own link and QR code ([the configs inside the link](#the-configs-inside-the-link)); off, they get what «تحویل سرویس» hands, nothing more. Switched off, it stays off through another «تحویل سرویس» and back |
| «ظرفیت» | How many **active** services it may hold — every shop's together, free tests too. Blank is unlimited; **`0` is full** |
| «یادداشت» | Your own note, 1000 characters at most; shown nowhere but this form |
| «فعال» | Off, nothing new is sold on it or moved to it |
| «رنگ دکمه در ربات» | Its button among a plan's locations in the bot: blue, green, red, or «پیش‌فرض تلگرام». Every shop's bot shows it so |
| «جای دکمه در ربات» | A row of its own, or two or three to a row: locations of the same width that follow each other in a plan's order share rows |

**«تست اتصال»** tries the form as it is and stores nothing: whether the panel answers and accepts the credentials, its
status (the core, CPU, RAM, disk), its inbounds — a package panel's packages, each with its traffic, days and devices
—, whether it serves subscription links — for a server whose customers get configs or a username and password alone,
that none are needed —, and whether the server as the form holds it gives configs (a VPN-UI panel, a Hiddify panel that
tells no user path, with no «آدرس اشتراک» set, an IBSng, or a custom recipe reading none, gives none) and a username and
password (X-Panel, IBSng and a custom recipe that reads or makes them do). One delivering configs that gives none is
said to be unsellable («پنل این سرور کانفیگ نمی‌دهد و با «تحویل سرویس» «…» قابل فروش نیست.»), one delivering a username
and password that gives none likewise («پنل این سرور نام کاربری و رمز مشتری را نمی‌دهد و …»); where links are not
served, «کانفیگ» and «نام کاربری و رمز» are suggested only where it gives them. That is what its connector can do: it
asks the panel for no client's configs, and the first sale is the first time ([what customers
get](#what-customers-get)). It needs the whole form filled in right, the name too. A failure says what to fix in plain
words — the address, the domain, the port or firewall, a timeout, the certificate, the token or password refused, a
redirect to follow — and the panel's own answer under it, the shop's own secrets in it shown as dots.

**An address that answers but is not the panel** is refused too, whatever it answers: a web page, or JSON of something
else — another site's, a health check's, the panel's own without its path. The refusal reads «پاسخ پنل قابل خواندن
نبود (HTTP 200)؛ به جای API یک صفحه وب برگشت.», «پنل این مسیر را نمی‌شناسد (HTTP 404).» or that the token was not
accepted, then the likely cause in the connector's words («احتمالا آدرس پنل اشتباه است، …»). Check «آدرس پنل» against
[the panel's row below](#what-each-panel-asks-for): the domain, the port, and above all the path — the panel's secret
path there where it has one, no page of the panel (`/dashboard`, `/login`) after it, and not the subscription's address.
If the address is right, the panel may be older than the version the connector takes.

**«افزودن سرور»** saves it, then checks it at once — tested or not — and opens its page with what the check found. **It
is saved even when that check fails**: fix the connection on its page. The check lists its inbounds, **all of them not
for sale** until you mark them ([inbounds](#inbounds)).

**The secrets** — the token or key, the password, the TOTP secret, Remnawave's gate key, the proxy's password — are kept
encrypted and never shown again: a kept one shows as dots — a token of 12 characters or more with its last four; a
password, the TOTP secret, the gate key and the proxy's password with none. Left blank on an edit, it stays; «پاک کردن مقدار ذخیره‌شده» removes one the
connection can do without — one it needs (a panel's token or password) has no such button: type the new one. **A secret
stays only while the way to the panel stays**: the address's origin — the same http or https, host and port (a path
may change) —, the proxy's address and port, and «بررسی گواهی TLS». Change one, and the kept token, password or gate key
is never sent the new way, not even by «تست اتصال»: the form asks for it again («آدرس پنل، پراکسی یا بررسی گواهی TLS عوض شده
است؛ … را دوباره وارد کنید.»). Switching the proxy off keeps it — it then goes straight to the panel it was given for.
The proxy's password likewise stays only while the proxy's address and port do. Saving another way in removes the
other way's credentials.

### What each panel asks for

The name leads to the panel's own section, which says more.

| Panel | «آدرس پنل» | What the shop signs in with |
|---|---|---|
| [3X-UI](#the-3x-ui-panel) | With its web base path (`https://host:2053/AbCdEf`), without the `/panel` or `/login` of its pages | A token from *Settings → Security → API Token*: an **Admin** one (a Monitor or Node one only reads the status). Or the panel admin's username and password |
| [PasarGuard](#pasarguard) | The dashboard's without `/dashboard` (`https://panel.example.com:8000`), no `/api` either | A key from *API Keys* (version 5.1 and later): the whole `pg_key_…` key, which the panel shows once, made with *Inherit admin permissions* — or with the users' permissions (create, view, edit, delete, reset usage, revoke) and viewing groups (their simple list is enough) and the system —, best without an expiry or a request cap. Or the username and password of an admin made in the dashboard who sees every user: the one of its env file signs in only in debug mode |
| [HMPanel](#hmpanel-hmray) | The one its sign-in page opens at (`https://panel.example.com`), without `/api`, `/dashboard`, `/clients` or any page of it | A key from «تنظیمات ← API» (*Settings → API*): the whole `hmp_…` key, which the panel shows once, made with the scope `*` — or with `clients.read`, `clients.write`, `clients.renew` and `inbounds.read` |
| [Marzban](#marzban) | The dashboard's without `/dashboard` (`https://panel.example.com:8000`), no `/api` or `/docs` either | The username and password of a sudo admin, who sees every user: another sees only the users it made |
| [Rebecca](#rebecca) | As Marzban's | A key from «حساب من ← کلیدهای API» (*My Account → API keys*): the whole `rk_…` key, which the panel shows once — a full access or sudo admin's |
| [Remnawave](#remnawave) | The https address of its reverse proxy, the domain its dashboard opens at (`https://panel.example.com`), without `/dashboard`, `/auth` or `/api` — its own port over plain http only on the shop's own host or its private network | A token from *Remnawave Settings → API Tokens*: the whole token — `eyJ…`, three parts joined by dots —, which the panel shows once, made with the scopes `users:*`, `internal-squads:read`, `subscriptions:read` (for configs: [what customers get](#what-customers-get)) and `system:read` (`*` works too, but opens the whole panel) |
| [NX-Panel](#nx-panel) | The one it opens at with its secret panel path (`https://panel.example.com:28431/secret-path`), without `/api`, `/sub`, `/users` or any page of it — or, when its API has a path of its own under «Settings ← Addresses» (*Settings → Addresses*), that path's address | A token from «Access ← API tokens» (*Access → API tokens*): the whole token, which the panel shows once, made with the scopes `users:read`, `users:write` and `templates:read` — or none, for the whole of its admin's role |
| [Hiddify Manager](#hiddify-manager) | The admin link up to the admin's UUID — its domain and admin path (`https://panel.example.com/AdminPath`) —, never the bare domain, the UUID, `/admin` or `/api` | The UUID at the end of the admin link (`…/AdminPath/<UUID>`): a super admin's, or the admin's whose branch the shop's users are made in |
| [S-UI](#s-ui) and [F-UI](#f-ui) | With its web base path (`https://panel.example.com:2095/app`; `/app` unless the panel was set otherwise), without `/apiv2`, `/api` or a page after it | A token from the panel's «ادمین‌ها» (*Admins*) page, under «توکن‌های API»: exactly 32 letters and digits, which the panel shows once, made with an expiry of 0 (none) — a token with an expiry stops the shop when it runs out. Or the username and password of the admin you sign in to the panel with |
| [Guard](#guard) | The one its dashboard opens at (`https://panel.example.com`) | The admin's own API key, on the admin's profile in its dashboard, or that admin's username and password — the panel's owner's or a seller's |
| [Zagros](#zagros) | The dashboard's without `/dashboard` (`https://panel.example.com:8000`), no `/api`, `/docs` or `/redoc` either | The username and password of a sudo admin, who sees every user: another sees only the users it made, and must be allowed to edit users |
| [W-UI](#w-ui) | With its secret path (`https://vpn.example.com:2053/k3x9`), without `/api`, `/login`, `/clients`, `/interfaces` or `/settings` after it | The whole token, which the panel shows once: the owner's `wui_…`, from *Settings › Authentication › API Token*, or an admin's or a reseller's `wuo_…`, which lasts 90 days unless its maker says otherwise |
| [VPN-UI](#vpn-ui) | With its base path (`https://host:2083/aX9k2m`), without the `/panel` or `/login` of its pages after it | The username and password of a super admin: an ordinary admin and a reseller are refused |
| [Marzneshin](#marzneshin) | The dashboard's without `/dashboard` (`https://panel.example.com:8000`), no `/api`, `/docs` or `/redoc` either | The username and password of a sudo admin, who sees every user: another sees only the users it made, and must be allowed to change users |
| [Eylandoo](#eylandoo) | Host and port alone (`https://panel.example.com:5000`), without the path you sign in at, `/api` or `/sub` | A key from the panel's *API Keys*: the main admin's (best), or a reseller's |
| [WGDashboard](#wgdashboard) | The one it opens at, with its prefix if it has one (`https://vpn.example.com:10086`), without `/api`, `/client` or the `#` and what follows it | A key from *API Keys* at the bottom of its *Settings*, where they are switched on first: the whole key, 43 characters, made with *Never Expire* — the panel's own choice stops after 7 days |
| [wg-easy](#wg-easy) | The one its sign-in page opens at (`https://vpn.example.com`; its own port is 51821), without `/login`, `/admin` or any page of it | Its admin's username and password, with two-factor sign-in off |
| [X-Panel](#x-panel) | With its port (`https://panel.example.com:8082`), without `/cp`, `/api` or any page of it | A token from the panel's «تنظیمات» › *API*, made with your shop's host's IP as its allowed IP: letters and digits alone |
| [IBSng](#ibsng) | That of its API, never of its `/IBSng` pages: a path of its web server (`https://ibs.example.com/shop-rpc`), or the port itself (`http://203.0.113.9:1235`), which you open first | The username and password of an admin with GOD, not the first sign-in `system` / `system`, which is refused |

### One panel as two servers

A server is one «لوکیشن» to a customer, so a panel that serves two countries is added twice — once for each, each
server selling its own inbounds. An HMPanel, whose client lives on one of its 3X-UI panels, a Rebecca, whose user is in
one service, a WGDashboard, whose peer is in one configuration, and an IBSng, whose user is in one group, need it; on
any other panel it is a choice.

**Write the same «آدرس پنل» in both.** That is how the shop knows they are one panel: that a
client sold on one is not anybody's to add by its link through the other ([Services added by their
link](Service-Claims.md#who-gets-it)), nor to be brought twice by an import, nor to be removed as a leftover while its
service lives. Under two addresses — the name and the IP, http and https, another path of a proxy — they are two panels
to it, and it cannot tell. The other way round, two different panels never share one address.

### A panel behind a SOCKS5 proxy

Some hosts cannot reach a panel at all — a shared host abroad whose network the panel's country filters, a panel that
answers only from inside its own network. Switch on «اتصال از طریق پراکسی SOCKS5» under «تنظیمات پیشرفته» and give a
SOCKS5 proxy the shop's host can reach and that can reach the panel (one on the panel's own server, or a server in its
network, is the usual choice):

- **Only this panel goes through it.** Telegram, mail, the captcha, sign-in with Google, the update check and every
  other server talk to the internet directly; each server has a proxy of its own, or none.
- **The proxy looks the panel's name up** (SOCKS5 with remote DNS), so a name only the proxy's network resolves works.
  «آدرس پنل» stays the panel's own address, as the proxy sees it.
- **«تست اتصال», «بررسی اتصال» and every sale, renewal, sync, gift, move and claimed link** go through it alike: try
  it with «تست اتصال» before saving.
- **A failure at the proxy is said as the proxy's**: «اتصال از طریق پراکسی SOCKS5 سرور برقرار نشد؛ …» — its address
  or port wrong, the proxy down, its username or password refused, or the proxy unable to reach the panel —, cURL's
  words under it, never the proxy's password. The panel is then left alone for 10 minutes like any panel out of reach
  ([Health](#health)).
- Switched off, the proxy's address, port, username and password are forgotten.

The server's page shows «پراکسی SOCKS5» — the proxy's address and username — among its connection's facts.

## What customers get

«تحویل سرویس», under «تنظیمات پیشرفته», says what a customer is handed for a service on this server — in the bot, the
mini app and on the website alike:

| «تحویل سرویس» | The customer gets |
|---|---|
| «لینک اشتراک» (the default) | The service's subscription link: one link that carries every config and follows the panel's changes |
| «کانفیگ» | The client's configs, each on its own — `vless://`, `vmess://`, `trojan://`, `ss://`, `hysteria2://` and the rest, one for each inbound or host the client has —, and no subscription link; on WGDashboard and wg-easy a WireGuard file ([configs that are files](#configs-that-are-files)) |
| «لینک اشتراک و کانفیگ» | The link, and the configs after it |
| «نام کاربری و رمز» | The username and password they sign in with — an SSH or OpenVPN account, an app's login —, and no subscription link |
| «لینک اشتراک و نام کاربری و رمز» | The link, and the username and password after it |

- **A config is the panel's own.** The shop asks the panel for the client's config links and hands them over as the
  panel gives them; it builds none itself (X-Panel's `ssh://` links, whose parts alone its API gives, it writes as the
  panel's own page does). What is no config is left out — a web address (a subscription's), a link that only installs a
  subscription in an app (`clash://install-config?url=…`, `sing-box://import-remote-profile?url=…`, or with a web
  address after `import/` or `install-config/` in its path: `hiddify://import/https://…`), a comment line, a line that
  is no UTF-8 text, and the configs panels add only to show a note (a host such as `x`, `127.0.0.1`, `0.0.0.0` or
  `192.0.2.1`, port 0 or 1) —; a name written with spaces after `#` is kept, its spaces written `%20`; a client keeps at
  most 30, each at most 4000 characters. Where each connector's come from, and what to watch for, is in [its
  section](#the-connectors).
- **Read as they are handed over**: right after the client is made — a purchase, a free test, a manual order, a gift
  code — and on a move's target. On a server delivering «کانفیگ» alone, a panel that gives none then, or fails to, has
  the client taken back, and the sale fails as a missing link does: «پنل «…» برای کلاینت کانفیگی نداد؛ سرور را دوباره
  بررسی کنید.» — the failed order's diagnosis (yours alone) gives that reason, then the panel's own. On a server
  delivering «لینک اشتراک و کانفیگ», the sale, or a move onto it, goes through with the link, which carries every
  config, and the configs are read when the customer first opens the service; a sale's delivered order says so to you
  alone — «پنل «…» برای کلاینت کانفیگی نداد؛ لینک اشتراک تحویل شد و …», then the panel's reason —, under «تحویل شد، ولی»
  in the order's dialog and on its line in the report group's «خریدها». «تغییر لینک» reads the new ones at once — the old ones stopped
  working —; new ones that could not be read leave the service none until its customer opens it again, and the change
  stands.
- **Kept, and read again** when the customer opens the service — its screen in the bot, its page in the mini app or on
  the website — and on support's «به‌روزرسانی از پنل», never by the 15-minute sync. Only a running service's are
  read: a panel may give an ended or switched-off client notice configs in place of its own. A panel that does not
  answer leaves the ones kept.
- **A server delivering configs alone needs no subscription links**: the checks do not ask whether its panel serves
  any — a 3X-UI panel whose subscription service is off sells so —, and a link the panel gives all the same is kept for
  support, never handed to the customer.
- **The choice holds for every service on the server at once**, as each is next shown: switched to configs, a service
  whose configs were never read gets them when its customer first opens it. Switched back to «لینک اشتراک», a service
  whose link was never kept has none to hand over until the next 15-minute sync reads it, or support's «به‌روزرسانی از
  پنل» does at once.
- **A server can deliver configs only while its connector gives them** — every connector on this page but VPN-UI and
  IBSng does; Hiddify Manager only while the shop knows where its links start, W-UI those of its WireGuard and Xray
  tunnels alone, Zagros its Xray configs alone, Eylandoo those of its sing-box inbounds alone, and a «پنل سفارشی» only
  when its recipe says where they are ([Custom panel](Custom-Panel.md#what-a-custom-server-offers)). «تست اتصال» does
  not ask the panel for configs, so try a purchase or a free test on the server after switching it.

The username and password:

- **X-Panel, IBSng and a «پنل سفارشی» give them**, the last where its recipe reads them from the panel's answer or has
  the shop make the password («رمز کاربرها», sent as the client is made) ([Custom panel](Custom-Panel.md)). The two
  choices are offered only on such a server, and saving one elsewhere is refused («این اتصال نام کاربری و رمز مشتری را
  نمی‌دهد؛ «تحویل سرویس» را «لینک اشتراک» یا «کانفیگ» انتخاب کنید.»; on WGDashboard and wg-easy it names «کانفیگ» alone,
  for they have no link); a server that keeps one after its recipe stopped giving them shows it still, and stops selling
  with that reason ([whether it can sell](#whether-it-can-sell)).
- **Read as the client is made**: a panel that answers a sale without them has the client taken back, and the sale fails
  — «پنل «…» برای کلاینت نام کاربری و رمز نداد؛ دستورهای پنل را بررسی کنید.» in the failed order's diagnosis. A move
  onto such a server likewise needs them from the target, or the service stays where it was; the previous panel's are
  never kept.
- **Kept as last read**, encrypted, on every read of the client — a sale, a renewal, the service's screen, support's
  «به‌روزرسانی از پنل», the 15-minute sync: a read that shows no password keeps the one kept (the one the shop made),
  and a service gone from its panel keeps what it had.
- **Shown** to the customer — each on its line, copied with a tap: in the bot in a message of their own, never in a
  picture's caption (after the link's message for «لینک اشتراک و نام کاربری و رمز»), on the service's screen in the bot,
  its page in the mini app and on the website — while the server hands them over and the service is on its panel; to
  you on the service's dialog, a gone service's too. **Never** in the report group, the logs, or the copy of a delivery
  the website keeps and an email sends: that copy says to look on the service's page, and says it in place of an
  `ssh://` link too, which has the password in it.
- **«تغییر لینک»** on such a server, where the recipe has its request, hands the customer the username and password the
  panel gives after it — a new password when the request sends one the shop made. On X-Panel and IBSng it is a new
  password, the username staying.

### Configs that are files

Most panels give a customer config links (`vless://…`, `trojan://…`). WGDashboard and wg-easy give a **file** instead: a
WireGuard `.conf`, which the customer's app imports as a file, or by scanning the QR code of the file's text. A server
on either starts with «تحویل سرویس» on «کانفیگ», and the shop hands the file over as a file:

- **In the bot**, the delivery text comes first, with the file's name where the configs go. Under it comes the file, and
  right after it the QR code of its text, while the QR card is on ([Bot settings](Bot-Settings.md#the-qr-card)). «📄
  کانفیگ‌ها» on the service's screen sends the file again: a service with one config opens straight on it.
- **In the mini app**, the config has its text to copy and its QR code. A computer also has «دانلود فایل». A phone has
  «ذخیره یا باز کردن فایل» where the phone allows it; where it does not, the page tells the customer to take the file
  from the bot's chat.
- **In your panel and your agents' panels**, the service's window shows the file's name with «دانلود فایل» and «کپی
  متن»; the QR code is the customer's, in the bot and the mini app.
- **In the bot's management**, the service's screen names the file, and «📎 دریافت فایل …» sends it to you.

What to know of them:

- **The QR code comes with a file of at most 450 bytes**, which an ordinary WireGuard config fits. The code of a longer
  text (an AmneziaWG config with long junk packets, say) is too fine for a phone to read, so that file comes without
  one: the customer imports the file itself.
- **A file of more than 2,800 bytes cannot be handed over at all**: the shop never gives half a file, so such a sale
  fails as one without a config does.
- **A file's name** has at most 15 characters before `.conf`, as WireGuard's apps take it. The shop shortens a longer
  one to its first 7 and its last 8, so the files of two services of one customer still have different names. No file
  goes out under another extension, and one that any other panel lists among its links is left out.
- «کپی همه» copies links alone: a file cannot be pasted into an app's list of links.
- **If Telegram stops answering while files are being sent**, the bot tells the customer, once it answers again, to take
  the configs from the service's screen.
- **The file holds the customer's private key.** The copy of a delivery the website keeps, and the email made from it,
  have only its name and say to take it from the service's page.
- **No service is added by a file**: a `.conf` pasted or sent to the bot claims nothing ([Services added by their
  link](Service-Claims.md)).

### The configs inside the link

A subscription link carries every config of the client. «کانفیگ‌های داخل لینک», under «تنظیمات پیشرفته» right after
«تحویل سرویس» — in the panel and in the bot's «✏️ تنظیمات اتصال» alike —, lets the customer open them one by one, each
with its own link to copy and its own QR card, beside the link they were handed. It shows while the server hands the
link without configs («لینک اشتراک», «لینک اشتراک و نام کاربری و رمز»), and is on by default.

- **Where customers see them**: in the bot, «📄 کانفیگ‌ها» on the service's screen, beside «🔗 لینک اشتراک» ([Bot
  guide](Bot-Guide.md#a-services-configs)); in the mini app, «کانفیگ‌های داخل لینک» on the service's page ([Mini
  app](Mini-App.md#what-customers-do-in-it)); a website opens them through the Store API ([Store API: after
  buying](Store-API-After-Buying.md#a-services-configs-one-by-one)).
- **Only a running service's, whose customer holds its link**: a switched-off or ended service shows no button — its
  panel may give such a client notice configs in place of its own —, nor does one whose panel served no link.
- **Read when the customer opens them** — as they tap «📄 کانفیگ‌ها» in the bot or «نمایش کانفیگ‌ها» in the mini app —,
  never when they only open the service, and never by the 15-minute sync. The list is kept: a config picked from it,
  its QR card and «📋 همه لینک‌ها» show the list as read, without asking the panel again. A panel that does not answer,
  or is left alone after a failure ([Health](#health)), gives the ones last kept; none ever kept is said to be not
  available now. In the mini app and on a website, each opening counts with the service's refresh: 10 a minute for
  each customer.
- **The panel's own configs**, cleaned as handed ones are ([above](#what-customers-get)), 30 at most. A service moved
  or given a new link leaves the list read before it, and its customer opens the new ones.
- **Only where the connector gives configs** — every connector on this page but VPN-UI and IBSng does; Hiddify Manager
  only while the shop knows where its links start, W-UI those of its WireGuard and Xray tunnels alone, Zagros its Xray
  configs alone, Eylandoo those of its sing-box inbounds alone, and a «پنل سفارشی» only when its recipe says where they
  are ([Custom panel](Custom-Panel.md#what-a-custom-server-offers)). Elsewhere the switch may be on, but customers see
  no button. A panel that gives none all the same — a Remnawave token without `subscriptions:read`, an NX-Panel or Guard
  too old for the route, a W-UI service on other tunnels alone — leaves the button saying the configs are not available
  now: fix the panel, or switch it off.
- **Not elsewhere**: the purchase message, support's service dialog and the report group's customer card show none of
  these configs.
- **Off**, customers get what «تحویل سرویس» hands and nothing more. Switched off, it stays off when «تحویل سرویس»
  changes to another choice and back to the link.

## Whether it can sell

A server is offered to customers — in the bot, on the website, as a move's target — only when nothing of these stands
against it; the list and its page say the first that does:

1. «کانکتور این سرور در این نصب وجود ندارد.» — its software's connector is not in this installation.
2. A reason of its connector's own: a Hiddify Manager server delivering configs alone while the shop does not know
   where its links start ([Hiddify Manager](#hiddify-manager)); a «پنل سفارشی» server without a recipe the shop can take
   («دستورهای پنل سفارشی کامل نیست؛ …»), or with neither a full test run passed for the recipe, address and «تحویل
   سرویس» it holds, nor the choice to sell it without one («آزمایش کامل این پنل با دستورها، آدرس پنل و تحویل سرویس
   فعلی هنوز موفق نشده و فروش بدون آن هم انتخاب نشده؛ …») ([Custom panel](Custom-Panel.md#when-it-can-sell)).
3. «سرویس‌های این سرور متوقف شده‌اند؛ …» — its services are [stopped](#stopping-its-services): nothing new is made on it
   until they run again.
4. «سرور غیرفعال است.»
5. «سرور هنوز بررسی نشده است؛ …» — for a server that hands over the subscription link («لینک اشتراک», «لینک اشتراک
   و کانفیگ» or «لینک اشتراک و نام کاربری و رمز»): no check has learned yet whether it serves subscription links (a new
   server whose first check could not connect says this too).
6. «سرور لینک اشتراک نمی‌دهد؛ …» — likewise: its services get the subscription link, so a panel that serves none cannot
   sell them. Five connectors may find a panel so, and the reason goes on with what to do in that connector's
   words — the same sentence a check, a refused sale and the bot say: a 3X-UI, W-UI or VPN-UI panel whose subscription
   service is off, as it is on a new W-UI or VPN-UI (its «آدرس اشتراک» changes where the links point, never whether
   there are any: turn the service on in the panel), and a Hiddify panel that does not tell the shop where its links are
   (to an admin who is not a super admin, before 14: fill the server's «آدرس اشتراک» under «تنظیمات پیشرفته» — it has no
   subscription service to turn on) — for these four, then «بررسی اتصال» —, and a «پنل سفارشی» whose recipe does not say
   where a user's link is (give its place in «دستورهای پنل»: the save itself settles it). WGDashboard, wg-easy, X-Panel
   and IBSng have no subscription links at all: a server there saved with «تحویل سرویس» on the link says so, and which
   choice to make instead, in one sentence of its connector's. For the five, where the server can hand over something
   else, it ends by offering that — «به جای آن می‌توانید «تحویل سرویس» سرور را «کانفیگ» کنید.», and on a «پنل سفارشی»
   «نام کاربری و رمز», or either of the two, by what its recipe gives ([what customers get](#what-customers-get)).
7. «این اتصال کانفیگ نمی‌دهد؛ «تحویل سرویس» سرور را «لینک اشتراک» کنید.» — it hands over configs, and its connector
   gives none. IBSng has no link either, so there it says «نام کاربری و رمز» in the link's place.
8. «این اتصال نام کاربری و رمز مشتری را نمی‌دهد؛ …» — it hands over the username and password, and its panel gives
   none (the form refuses to save so: this is for a server saved before its recipe stopped giving them).
9. «حساب فروشگاه در پنل مسدود است (صورتحساب پرداخت‌نشده).» — the panel last said an unpaid invoice blocks the shop's
   account there («اعتبار پنل», [below](#a-server-that-sells-packages)); the next 15-minute sync after you pay it sells
   again.
10. «ظرفیت سرور پر است.»
11. «خرید تازه روی این سرور بسته است.» — you [closed its new purchases](#closing-purchases-and-renewals). Services are
    still moved onto it, and what was paid before is delivered.

A server delivering configs, or a username and password, alone is held to neither 5 nor 6: whether its panel serves
links does not matter.

A plan sold on a server that cannot sell is simply not offered there; one with nowhere left to sell leaves the bot
([Plans](Plans.md)).

A plan of the kind «پرداخت به ازای مصرف» asks one thing more: a panel that switches a client off and on, since that is how
its service stops when the wallet is empty. Every built-in connector does but wg-easy, whose count of the traffic starts
from zero at each switch; a «پنل سفارشی» when its recipe can ([Custom
panel](Custom-Panel.md#plans-paid-as-they-are-used)); a server that sells packages never carries one ([Pay as you
go](Pay-As-You-Go.md#where-it-can-be-sold)).

A plan with a traffic limit asks that the panel hold a client to it: wg-easy does not, nor a «پنل سفارشی» whose recipe
does not send the limit, and they take plans of unlimited traffic alone ([a server whose panel holds no traffic
limit](#a-server-whose-panel-holds-no-traffic-limit)).

## A server that sells packages

A reseller's panel may sell fixed packages: each with the traffic, days and devices the panel sets, and
each user made or renewed there spends the shop's credit on it. A «پنل سفارشی» whose recipe says so («پنل پکیج
می‌فروشد», [Custom panel](Custom-Panel.md)) sells on such a panel, and the shop never sets a client's traffic or end
there itself:

- **Its packages are its inbounds**: «پکیج‌ها» on its page, in place of «اینباندها» ([below](#inbounds)) — each with its
  title, traffic, days and devices, the panel's price in the panel's own words («قیمت در پنل»: for you alone, never
  compared with a plan's) and the «فروش» switch. Many may be for sale at once.
- **A plan sells exactly one of them**, whose traffic, days and devices are the plan's own; picking it fills the plan's
  ([Plans](Plans.md#on-a-server-that-sells-packages)). A sale makes the client on that package — the panel then sets its
  traffic and end —, and every renewal buys the plan's package again, which the panel adds at once or queues behind the
  one in use ([Services](Services.md#a-service-on-a-server-that-sells-packages)). The service shows what the panel
  answers.
- **A purchase whose answer was lost is never sent again by itself** — it may have been made, and paid for with the
  shop's credit. A sale has the panel asked at once whether it made the client; one it cannot be asked about, one whose
  process died, a renewal and days added go to «سفارش‌ها» › «نیازمند رسیدگی» with «ممکن است پکیج روی پنل خریده شده باشد؛
  پیش از تلاش دوباره، پنل را بررسی کنید.» Look on the panel, then:
  - **a sale**: the order's reason names the client to look for. «تلاش دوباره برای تحویل» asks the panel for it first:
    when it is there, that very client is handed to the customer and nothing is bought again; when it is not, the
    package is bought. If you give the money back instead, delete the client on the panel yourself;
  - **a renewal, or days added**: retry only when the panel shows it did not take it — a retry buys again.
- **Its credit**, where the recipe reads it («اعتبار پنل»): the 15-minute sync reads what is left, in the panel's own
  words and currency, and whether an unpaid invoice blocks the shop's account; its page shows both with when they were
  read («نامشخص» for a panel that tells no amount). A blocked account sells nothing new until a sync reads it paid
  ([whether it can sell](#whether-it-can-sell)). A sale or renewal the panel refuses for want of credit (the recipe's
  «اعتبار کافی نیست») fails «اعتبار حساب فروشگاه در پنل برای این کار کافی نیست.», the panel's words after it.
- **What it takes no part in**, each refused or not offered with a sentence starting «این سرور پکیجی است؛ …»: free tests
  ([test accounts](#test-accounts)), moving services to or from it, alone or all at once ([moving its
  services](#moving-its-services)), extra traffic and devices, traffic given ([adding days and
  traffic](#adding-days-and-traffic)), a service the customer builds ([Custom services](Custom-Services.md)), a manual
  order of support's own numbers ([Orders and payments](Orders-And-Payments.md)), the services of an imported bot
  ([Importing](Importing.md)), and taking back what a refunded renewal or extra gave ([Orders and
  payments](Orders-And-Payments.md#refunds)). Days — extra time bought, days given, prizes of days — only where the
  recipe has «افزودن روز». Nor does it carry a «پرداخت به ازای مصرف» plan: its panel sells a fixed quota for a fixed
  price, not traffic as it is used.
- Deleting a service, switching it off and on, «تغییر لینک», handing it to another customer and the sync work as on any
  server.

## A server whose panel holds no traffic limit

A panel may count what a service uses and yet cut nobody off at an amount: of the panels here, wg-easy — and a «پنل
سفارشی» whose recipe does not send the limit ([Custom panel](Custom-Panel.md#a-traffic-limit-on-the-panel)). The shop
does not itself switch off an ordinary service whose traffic is used up, so a service with a traffic limit would go on
for ever there. So **only services of unlimited traffic live on such a server**; a time limit works as on any other. Its
card in the bot's management says so: «پنل این سرور حجم را محدود نمی‌کند: فقط پلن با حجم نامحدود روی آن فروخته و
تمدید می‌شود و فقط سرویس با حجم نامحدود به آن منتقل می‌شود. …».

It takes plans whose traffic is `0` (unlimited) — bought, given as a gift or a prize, or ordered by support —, renewals
by such a plan, extra days and days given, and services of unlimited traffic moved to it. Any of its services may move
away. The rest is refused before anyone pays:

- **A plan with a traffic limit**: the plan's form, in the panel and in the bot, does not take the server and says why
  («پنل این سرور حجم را محدود نمی‌کند و فقط پلن حجم نامحدود روی آن فروخته می‌شود؛ …»). A plan on the server that is then
  given a limit is not saved until its traffic is unlimited or the server is taken off it. Customers are never offered
  such a plan there.
- **«سرویس دلخواه» and free tests**, which always have a traffic limit: the server cannot be ticked for the first, and
  its card «اکانت تست» says that it gives none.
- **A renewal by a plan with a limit**: such plans are not among those a service there may be renewed on, and «تمدید
  خودکار» does not buy them. When a service's own plan was given a limit, its customer picks another.
- **Traffic on top**: extra traffic, a gift or a prize of traffic, support's «افزایش زمان و حجم». [A gift to the
  server's services](#adding-days-and-traffic) is days alone.
- **Moving a service with a traffic limit to it**, or one whose renewal by a plan with a limit is not finished yet (its
  receipt waits, say): the refusal gives the order's number; finish or cancel it first. Of several moved together, those
  stay where they are and say why; «انتقال سرویس‌ها» does not start while the services chosen include one: pick another
  target, or only the unlimited plans.
- **Refunding a renewal that made a limited service unlimited**, once the service lives there: the refund would bring
  the limit back, so its payment offers no «بازپرداخت», and one asked anyway is refused before anything is taken back.
  Move the service to another server and refund again, or credit the customer's wallet by hand.

A service sold with a limit before its server came to hold none (a «پنل سفارشی» whose recipe changed) keeps the limit it
has, and that stands in nobody's way: it takes days and devices, is switched off and on, moved away, deleted, and its
renewals and extras are refunded as anywhere. It renews on a plan of unlimited traffic alone, and takes no extra traffic.

A plan with a limit that an [import](Importing.md) brings comes without such a server, and the report says so. A paid
purchase that meets one all the same fails, the reason in its order's note. A paid renewal may still fail for this in
rare cases, a plan given a limit while its receipt waited among them: refund it, or move the service to another server
and press «تلاش دوباره برای تحویل».

An agent's shop sells no unlimited plans, so it has nothing to sell on such a server. A «پرداخت به ازای مصرف» plan has
no traffic limit and asks something else of a panel ([whether it can sell](#whether-it-can-sell)): wg-easy cannot carry
one, since its count starts from zero at every switch.

## A server's page

The header's **«بررسی اتصال»** checks the saved server and keeps what it learned: its health, whether it serves
subscription links, its inbounds. Press it after changing anything on the panel or in the server's settings. A server
whose connector this installation no longer has is not checked: «کانکتور این سرور در این نصب وجود ندارد.» The sync and
the other scheduled jobs pass it by, its services left as they are, and the report group is told once («خطاها»).

- **«وضعیت»** — when it was last checked, its status, why its last contact failed, if it did — what to fix, and under
  it, on a line of its own, the technical detail (the panel's own words, or cURL's) —, and why it cannot sell, if it
  cannot. A check made on this page shows its own result in the failure's place. The panel's CPU, RAM, disk
  and uptime are shown only for a check made on this page now (or just after adding it): nothing of them is kept. Then
  how the shop signs in, what its customers get («تحویل سرویس»), where the links come from («از تنظیمات پنل», or your
  prefix — «ساخته نمی‌شود» for a panel that serves none, with what to do unless the reason it cannot sell says it
  already; not shown for a server delivering configs or a username and password alone, which needs none), the shop's
  credit on a panel that tells it («اعتبار پنل», [above](#a-server-that-sells-packages)), the SOCKS5 proxy when the
  panel is reached through one, the TLS check, the timeout, and
  its active services: every shop's — what its capacity counts —, and, when agents' customers have services here too,
  how many of them are the open shop's (a link to them on «اشتراک‌ها», which lists the open shop's alone).
- **«اینباندها»** — «پکیج‌ها» on a server that sells packages; [below](#inbounds).
- **«اکانت تست»** — the free tests customers may take on it ([below](#test-accounts)).
- **«تنظیمات اتصال»** — the form again, with «تست اتصال», «بازگردانی تغییرات» and «ذخیره تغییرات» (both held until a
  field differs from what is saved). Every field but the
  connector changes here (another kind of panel is another server). **Saving does not check it again**: press «بررسی
  اتصال» after (only whether a «پنل سفارشی» serves links follows its recipe as it is saved). The switch «فعال» is here,
  under «تنظیمات پیشرفته». When the server is saved elsewhere meanwhile (another tab), what you typed stays and the form
  says so; «دیدن نسخه تازه» shows the saved one instead. What the shop itself learns of the panel meanwhile — a check, a
  sync — is no such save, and never holds yours back.
- **«فروش و توقف سرویس‌ها»** — its new purchases and its renewals, each [closed or open](#closing-purchases-and-renewals),
  and its services [stopped](#stopping-its-services) with their time and traffic kept.
- **«افزودن زمان و حجم»** — days and traffic for its services ([below](#adding-days-and-traffic)).
- **«انتقال سرویس‌ها»** — every shop's services on it moved to another server, to empty it or to rescue them from a
  panel that is gone ([below](#moving-its-services)).
- **«حذف سرور»** — [below](#deleting-a-server).

### Inbounds

The panel's inbounds as the shop last read them — PasarGuard's groups play their part; HMPanel's are the inbounds of
the 3X-UI panels beneath it, each named after its panel («Germany · DE»); Marzban's are those of its Xray config, each
by its tag; Rebecca's are its services, a plan picking one; Remnawave's are its internal squads, a client in several at
once; NX-Panel's are its templates, a client on several at once; S-UI's are its inbounds that take clients, each by its
tag, and F-UI's likewise, but those with one key for everyone (Sudoku, CottenDNS, Soar); Guard's are its services, a
client on several at once; Zagros's are the inbounds of every core it runs, each named with its core, a client on
several at once; W-UI's are its tunnels (*Interfaces*), each by name with its node, a customer on several at once;
VPN-UI's are its inbounds of every protocol but Xray's own WireGuard, an account on several at once; Marzneshin's are
its services, a user in several at once; Eylandoo's are OpenVPN, L2TP, Cisco, each WireGuard instance and each sing-box
inbound, a user on several at once; WGDashboard's are its configurations, a plan picking one, each named with what it
speaks; IBSng's are its groups, a plan picking one; a «پنل سفارشی» that sells packages has its packages, a plan picking
one ([above](#a-server-that-sells-packages)); Hiddify Manager, wg-easy, X-Panel and any other «پنل سفارشی» have none,
and a plan on any of them sells the whole server —, each with its protocol, port, clients and the «فروش» switch (a
package with its traffic, days, devices and the panel's price). A plan sold on the whole server uses every inbound
marked «فروش» and enabled on the panel, at the moment of each purchase; a plan that pins its inbounds uses those
whatever the switch says ([Plans](Plans.md)); a service moved here, on a plan without this server, gets the inbounds
marked. Every service is one client on the panel, attached to its inbounds.

The shop reads them only on «به‌روزرسانی از پنل», «بررسی اتصال» and the check of a new server — never by itself. New
ones come not for sale. One the panel no longer lists is switched off and kept with your choice, for when it comes back;
it cannot be switched on meanwhile, nor can an inbound disabled on the panel, or one the shop lists switched off with
the reason beside its name (on WGDashboard and IBSng: nothing can be sold on it as it is set there). A very long remark
or tag is kept cut short (255 characters of a remark, 128 of a tag).

### Test accounts

The card «اکانت تست» sets what a free test on this server gets, in every shop — the main bot's and each agent's —, and
is saved on its own: whether the server gives tests at all («اکانت تست روی این سرور», off at first), a test's traffic
and hours, and whether the hours count from the customer's first connection. Each field is described on
[Test accounts](Test-Accounts.md#what-a-test-gets-each-servers-terms).

A test is one client — on a panel with inbounds, on every inbound marked «فروش» —, made only while the server can sell.
It takes room in the server's «ظرفیت» as any active service. A change holds for the tests made from then on. Agents
see these terms on their tests page and cannot change them. The shop's own rules — the switch, the quota, the
clean-up — are on «فروشگاه › اکانت تست» ([Test accounts](Test-Accounts.md#the-shops-rules)).

A server that sells packages gives no tests — a test's terms are the shop's, which its panel never takes: the card says
«این سرور پکیجی است؛ اکانت تست روی آن ساخته نمی‌شود.», and tests switched on there before give none. Nor does a server
[whose panel holds no traffic limit](#a-server-whose-panel-holds-no-traffic-limit), since a test always has one: «پنل
این سرور حجم را محدود نمی‌کند؛ اکانت تست همیشه حجم محدود دارد، پس روی آن ساخته نمی‌شود.»

### Closing purchases and renewals

Two switches on the card «فروش و توقف سرویس‌ها», each saved as you turn it. They hold in every shop, your agents' too,
and for everybody, support included.

| Switch | What stops | What goes on |
|---|---|---|
| **«بستن خرید»** | Anything new on the server: purchases, built services, free tests, a service made by hand or given as a gift | Its services run, and are renewed. Orders paid before are delivered, with the free services promised with them. Services may be moved onto it |
| **«بستن تمدید»** | Renewals of its services, by hand and by «تمدید خودکار», and extra time | Its services run to their end. Renewals and extra time paid before are delivered. Extra traffic and devices are sold; a service may be moved to another server, and renewed there |

- **A plan sold on other servers too** stays on sale there; one sold on this server alone is not offered while its
  purchases are closed.
- **The customer is told why**: on a closed renewal they read «تمدید سرویس‌های این سرور فعلا بسته است؛ …», and a reminder
  of the end, or of traffic running low, says that it can be renewed once renewals open, in place of asking for it.
- **«تمدید خودکار» keeps its switch.** Nothing is charged while renewals are closed; once they open, a service still due
  is renewed.
- **Ended services are not removed by themselves** while renewals are closed, and «فاصله حذف» counts from when you open
  them: whoever could not renew gets the whole of it.

### Stopping its services

For a server in trouble — its network is down, its panel is being moved — «توقف سرویس‌ها» holds the time and the traffic of
every running service on it, in every shop, until you let them run again. Nobody loses a day to the outage.

**Stopping.** «توقف سرویس‌ها» opens a dialog with two fields:

- «دلیل» — optional, 300 characters at most: the customers read it in the message and on their service's page;
- «خبر به مشتری‌ها» — on: each customer is told that their service stopped for now and nothing is taken from it, and told
  again when it runs. By their shop's bot, or by email when Telegram cannot reach them; the notice is kept on their
  website too.

From that moment every running service is «متوقف‌شده» and its time stands still. Then each is switched off on the panel,
one at a time: by the card while the page is open, else by the scheduler, every minute by default. The card says how many
are off. On a server with many services that takes a while — some tens of them a minute, by how fast its panel answers —
and costs nobody time.

- **What a service uses until the panel has it off is counted**: nothing else can hold traffic that flows.
- **A panel that does not answer** holds nothing up but the switching off: the time is kept from the moment you stopped.
  The card says what the panel said, and it is tried again by itself.
- **A service the panel refused to switch**, or gave no answer about while it answers about the others, is tried again ten
  minutes later; the card names the last one.
- **Services that ended, or that support switched off,** stay as they are. One that ended and gets a renewal paid before
  is stopped with the rest within a minute.

**While it is stopped:**

- nothing new is made on the server, and nothing there is renewed — as with both switches above, whatever they say;
- no extras are bought and no link is changed. A renewal or an extra paid before is added to the service, and it stays
  off; a **new service** paid before waits for a retry under «سفارش‌ها» › «نیازمند رسیدگی». A free service promised with an
  order waits for the server, and is given within a few hours of its running again;
- days and traffic you give ([below](#adding-days-and-traffic)) are added, and a service may be deleted;
- **a service moved to another server runs there at once**, with what was left of it: so you can empty the server
  meanwhile ([below](#moving-its-services));
- «پرداخت به ازای مصرف» services are off too, and nothing is charged;
- «دلیل و خبر» changes the reason, and whether those not told yet are told.

**Running again.** «راه انداختن سرویس‌ها», asked first. Each service is switched on with the time and the traffic it had: one
that had 12 days left has 12 days from then. A service the panel has not switched on yet stays stopped and loses nothing.
Who was told of the stop is told it runs again, with its new end — but not of a service that is over by then, its traffic
used up before the panel had it off. «بستن خرید» and «بستن تمدید» stay as you left them.

**A client you had switched off on the panel itself comes on with the rest**: the panel does not say who switched it off. To
keep a service off, switch it off in the shop.

**A client that comes on again on the panel meanwhile** — switched on there by hand, or the panel put back from a backup of
its own — is switched off again within some minutes: the sync, every 15 minutes by default, sees it in the panel's list.
What it used counts. A panel the shop must ask for each client — a «پنل سفارشی», and a panel signed in to as an admin who
sees only their own users — shows no such list: look yourself after you restore one.

**Where it is not offered**: a server whose panel cannot switch a client off and on with its traffic kept — wg-easy, and a
«پنل سفارشی» whose recipe has no such requests —, and one that [sells packages](#a-server-that-sells-packages), whose panel
counts the days itself. The card says so; purchases and renewals can still be closed there.

### Adding days and traffic

«افزودن زمان و حجم» › «افزودن به سرویس‌ها» gives the services on this server days and traffic — an outage made good, a
gift:

- «تعداد روز» (0 to 365) — onto each service's end, or a longer term for one not started yet; «حجم (گیگابایت)» (0 to
  10000) — on top of its quota. At least one above zero.
- «دلیل» — optional, 300 characters at most: the customers read it under the gift («توضیح پشتیبانی: …»).
- «سرویس‌های در انتظار اولین اتصال هم شامل شوند» — off: an outage cost a service whose clock has not started nothing.
- «پیام به مشتری‌ها» — on: each customer is told by their shop's bot, or by email when Telegram cannot reach them, and
  the notice is kept on their website.

**Who gets it**: the services of every shop that were on this server when you gave it — none bought afterwards, and no
free test — and running, or [stopped with it](#stopping-its-services). Running is the panel's word, asked at each service's turn: one that ended by time or traffic,
or was switched off — by support or on the panel — is passed by; days go only to a service that ends some day, traffic
only to one with a quota — so a «پرداخت به ازای مصرف» service, which has neither, gets nothing. A service the days would end after [the last day](Services.md#watch-out-for) the shop can keep
is passed by whole, its traffic too. The dialog counts whom it reaches from the shop's copy now; the card's progress says how many
were checked, given, passed by and failed.

**On a server that sells packages** only days are given, and only where its recipe has «افزودن روز» — the panel adds
them itself: the dialog's traffic is held off («این سرور پکیجی است؛ حجم به سرویس‌هایش اضافه نمی‌شود.»). Without
that request the card offers no gift at all («این سرور پکیجی است؛ زمان و حجم به سرویس‌هایش اضافه نمی‌شود.»).
On a server whose panel holds no traffic limit only days are given too: traffic added there would limit nothing.

**How it runs**: one service at a time, by the card while the page is open, else by the scheduler every minute by default. One
gift runs on a server at a time — a [mass gift](Broadcasts.md#the-mass-gift)'s part on it too.

- **A service moved to another server meanwhile** — by itself or with all of this server's — still gets the gift, once, on
  the server it is on when its turn comes, and is counted here; the card says how many had moved («از این‌ها … سرویس به سرور
  دیگری منتقل شده بود»). So a server in trouble can be emptied and its customers given days at the same time.
- **A panel out of reach** holds the gift for the services on it, with an amber note saying why, and it goes on once the
  panel answers; services that have moved to a server that answers are given meanwhile.
- **An update that got no clear answer** — it timed out, the connection broke, or a proxy in front of the panel sent an
  error page — has the panel asked what it now holds. When the panel has the gift, the service counts as given (and its
  customer is told). Otherwise, or when the panel cannot be asked, it is counted failed and not tried again: the panel
  may still have taken it, and a service is never given twice. The card says so, and the panel is asked again some minutes
  later: when it has the gift, the service moves from failed to given and its customer is told; when it has not, it stays
  failed, named, for you to add from its page. A service the host stopped PHP half-way through is settled the same way. On
  a server that sells packages the panel is not asked: the service counts failed with «ممکن است پکیج روی پنل خریده شده
  باشد؛ …» — days it may have sold the shop.
- **A service the panel refused** is counted failed.
- **«لغو»** stops it there («لغوشده») — what was given stays given.

The card lists the latest ten.

### Moving its services

«انتقال سرویس‌ها» › «انتقال سرویس‌ها» moves the services on this server — every shop's, the agents' customers' too — to
another server in one go: to empty a server you are retiring, or to rescue your customers when its panel is gone. One
service at a time, so it is the batch of [moving services](Services.md#moving-services) without the tab kept open.
Nothing moves from or to a server that sells packages — a package is its panel's to make, never carried over: on such a
server the card says «این سرور پکیجی است؛ سرویسی از آن منتقل نمی‌شود.» in place of the button.

- «سرور مقصد» — any other server that can take a service now, one closed to purchases too; one that cannot shows why (switched off, full, no subscription links,
  never checked, no configs or username and password from its connector, one that sells packages, one whose panel holds
  no traffic limit while a service chosen has one). What it delivers («تحویل سرویس») is what the moved services get.
- «روش»:
  - **«مهاجرت»** (migrate) — this server's panel answers. Each client is read there, made on the target with what it has
    left, then deleted here.
  - **«نجات»** (rescue) — the panel is gone. Each service is made on the target from what the shop last read of it (the
    15-minute sync), and this panel is never asked. Its old clients stay on it — they would work again if it came back —,
    so the shop keeps a list of them and removes them once the panel answers ([below](#the-clients-a-rescue-left)). The
    dialog starts on it when the server's last contact failed.
- «سرویس‌های غیرفعال‌شده هم منتقل شوند» — off: the services support switched off stay here. On, they move too: each is
  made switched off on the target, and stays so until support switches it on.
- «پیام به مشتری‌ها» — on: each customer is sent the new link, configs or username and password, whichever the target
  delivers.
- «فقط سرویس‌های این پلن‌ها» — shown when the services here are of more than one plan; none ticked moves them all. A
  service with no plan (a free test, one added by its link) moves only when none is ticked.

The dialog counts, from the shop's copy, how many services it would move and of which shops, and warns when the target's
«ظرفیت» has room for fewer.

**What moves**: the services that were on this server when you pressed «شروع انتقال» — active ones, running or waiting for
their first connection, free tests too —, still here when their turn comes. Ended services stay (nothing is left to carry;
the shop's [automatic removal](Services.md#what-runs-by-itself) takes them). One found ended at its turn — its panel says
its time or traffic ran out — is passed by («رد شد»). One bought here after you pressed it stays: to empty the server,
switch «فعال» off first, so nothing new is sold on it. An agent's customers' services go to the target even when you keep
that server from the agent's shop: that list keeps the shop's sales, free tests and single moves off it, not this.

**What each service keeps, and what changes**: it keeps its customer, plan, end date (or its term still waiting for the
first connection), device limit, a renewal queued behind its period, its orders and «تمدید خودکار». **Its link,
configs and username and password change** — it is a new client on another panel, handed over as the target delivers
([what customers get](#what-customers-get)) —, and its traffic starts again from zero on a quota of what was left: 30
GB with 12 used becomes 18 GB with none used. A service moved switched off has its configs read once it runs again. In
a rescue, what was left is what the shop last read, so traffic used since the last sync is not counted. A «پرداخت به
ازای مصرف» service is charged for what this panel says it used, then counted on from the new client; it moves only to a
server that may carry such a plan ([whether it can sell](#whether-it-can-sell)).

**What customers see**: «🔄 سرویس شما به سرور دیگری منتقل شد» with what the target delivers — the new link (and its QR
card, when the bot sends one), its configs, its username and password, or the link and then the configs or them —, in
their own shop's bot — an agent's
customer from the agent's bot —, as a single move tells it ([Bot texts
reference](Bot-Texts-Reference.md)). Without «پیام به مشتری‌ها» nobody is told; the service's screen shows the new link,
configs and username and password either way. The main bot's report group hears in «خطاها» when a move starts and when
it ends, with its numbers.

**How it runs**: as [adding days and traffic](#adding-days-and-traffic) does — by the card while the page is open, else by
the scheduler every minute by default. The card shows how far it got: services checked, moved, passed by and failed, and the
clients it left on a panel that are still there («کلاینت روی پنل مانده است»; [below](#the-clients-a-rescue-left)).

- **A panel out of reach** — the target's, or this one's in a migration — holds the move at that service with an amber
  note saying why and naming the service («… — نوبت سرویس ali_1»), and it goes on once the panel answers. One the panel
  never answers about holds the whole move: look at that client on the panel. When it is this server's panel that does not answer, the card
  offers «ادامه با حالت نجات»: the migration goes on as a rescue. A target out of reach holds a rescue too, so the
  button is not offered then.
- **A panel that stops answering half-way through a service** is asked again before anything is undone: an old client
  it deleted without saying so leaves the service moved, and a client the target made without saying so is kept — a
  customer is never left without a service, nor given two. An old client this panel switched off but refused to delete
  leaves the service moved too, the old one left behind. When the panel cannot be asked either, the client it may
  still have is listed with [the clients left behind](#the-clients-a-rescue-left) and removed once it answers.
- **A service the target refused** is counted failed and the move goes on; «سرویس‌های ناموفق» lists each with why. Move
  those one at a time from «اشتراک‌ها» once the cause is fixed. So is one whose new client a target delivering configs
  alone gave none for, or refused them for («… برای کلاینت کانفیگی نداد؛ …», then the panel's reason): that client is
  taken back, and the service stays here. A target that does not answer when the configs are read holds the move as a
  panel out of reach does. A target delivering «لینک اشتراک و کانفیگ» takes the service without them, and they are read
  when the customer opens it. A target delivering a username and password that gives none for the new client has it
  taken back likewise («… برای کلاینت نام کاربری و رمز نداد؛ …»).
- **A service whose move was cut short** — the host stopped PHP half-way through it — is finished by itself once its new
  client was made and the old one was about to go, and its customer gets the new link. Cut before that, it is counted
  failed too, listed with «انتقال این سرویس نیمه‌کاره ماند. …»: look at it on both panels, and move it from its own page if
  it is still here. When the new server never answers again, move the service from its own page with «انتقال بدون حذف از
  سرور قبلی»: to any other server, or — offered in this case alone — to the server it is on, where it is made anew. Its
  link changes, and what was used since the shop last read it is not counted.
- **After a rescue, look before you retry or refund a failed renewal or extra** of a service it moved. The old panel may
  have taken it without saying so, and the service may have come here with it already: compare its traffic, its end
  and its devices with what the order was to give. The first «تلاش دوباره برای تحویل» of such an order sends nothing and
  says just that; the next one delivers it. So when they include it, do not press it again, which would give it twice;
  when they do not, press it once more. A refund goes through without asking, with a line in the shop's log: when they
  include it, the customer would keep it for nothing.
- **A client on neither server** — the new one's panel was rebuilt after such a move — is told in the main bot's group
  («⚠️ کلاینت سرویس … پیدا نمی‌شود»). The service waits, unchanged, for you to move it the same way or delete it.
- **A target that can take no more** — full, switched off, without the subscription links, configs or username and
  password it must hand over, or one that took to selling packages since — ends the move as «ناتمام», saying why; the
  rest stay here. Raise its capacity or pick another target, and start a new move for them.
- **A service another change is working on** (a renewal, a support action) is come back to a moment later.
- «توقف موقت» and «ادامه» pause and resume it; «لغو» ends it — what moved stays moved, the rest stay here. A service
  under way when you pause it, or switch to «ادامه با حالت نجات», finishes or is come back to: none is passed by.

One move from a server at a time, and a server that is receiving one cannot send its own meanwhile. The card lists the
latest ten.

#### The clients a rescue left

The card says how many clients moves left on this server's panel — a rescue's old ones, those of services moved one at a
time with «انتقال بدون حذف از سرور قبلی» ([Services](Services.md#moving-services)), and any a panel did not say it
deleted or made, switched off without deleting, or would not take back. With them are the clients of the
«پرداخت به ازای مصرف» services a restore of a shop's backup left out ([Backups](Backups.md#services-paid-by-usage)). The
scheduler removes them by itself once the panel answers again — tried each time the [ten minutes](#health) of leaving it
alone are over —, so a customer never has two working services, or one nobody pays for.
«حذف همین حالا» tries at once, even while the panel is left alone; «فراموش کردن» drops the list, for a panel that is
gone for good — if it ever came back, those clients would work. A client by a name a service of any shop has on this server again (moved back here,
say) is not touched, and one whose service is being changed at that moment waits for the next try.

### Deleting a server

«حذف سرور» is refused while **any** service of any shop is on it, in whatever state — ended, switched off, gone from
the panel: move them or delete them from «اشتراک‌ها» first ([Services](Services.md)) — an agent's customers' from that
agent's shop —, or switch the server off instead (or [move them all](#moving-its-services)). It is refused too while a
move of services from or to it is under way or paused («سرویس‌های این سرور در حال انتقال به سرور «…» است؛ …»): let it
finish, or cancel it. So it is while one service's move to it is not finished («انتقال سرویس … به این سرور هنوز تمام نشده
است …»): its customer may have a client here alone. It finishes by itself once this panel answers; when the panel is gone
for good, move that service with «انتقال بدون حذف از سرور قبلی» first, to another server or anew where it is. And so it is while a gift that began on it has services still to reach, even those
that moved to another server since («هدیه‌ای که روی این سرور شروع شده هنوز به … سرویس نرسیده است، …»): let it finish, or
cancel it in «افزودن زمان و حجم».

Deleting removes its inbounds, its place on every plan, its gifts' history and its moves' — with the list of clients left
on its panel; those its moves left on another server's panel stay listed there —; orders keep their record. The panel
itself is not touched.

## Health

«آخرین بررسی» moves with every check, and with every refresh of the inbounds and 15-minute sync of the services that
worked. Everything else that talks to the panel — a sale, a renewal, a gift, a customer's screen — changes the server's
status only when the panel stops answering (it cannot be reached, refuses the credentials, or is not the API) and when
it answers again.

A panel whose last contact failed is left alone for **10 minutes**: the sync, gifts, renewal periods and automatic
renewals wait for it (nothing is charged meanwhile), and a customer's own service screen shows the last numbers — the
bot says they may be old; the website's refresh says the panel did not answer. Then it is tried again. Your own
buttons, sales and deliveries do not wait.

**An answer the shop does not understand is a failure, never "nothing there".** A page in place of the API, JSON cut
short, a list missing from its answer: the sync marks no service as gone for it, and the automatic removal deletes
nothing — a service is «حذف‌شده» only when its panel answers, in its own words, that it has no such client.

**A list too large for the host.** The shop reads of an answer what PHP's memory has room for: about 4 MB with a
`memory_limit` of 64M, some 10,000 clients, and more with more memory. Most panels give their list in pages, and are not
held to it. A 3X-UI, X-Panel or Eylandoo panel past it, or a custom one that does not page, is read client by client,
which takes longer. S-UI, F-UI and Hiddify find a client only in their whole list, and WGDashboard in a
configuration's, so there the server's error asks you to raise `memory_limit` in the host's PHP settings.

The main shop's dashboard counts the switched-on servers whose last contact failed («سرورهای دارای خطا»; one you
switched off is not counted), and the main bot's
report group hears it in «خطاها»: «🔴 پنل سرور «…» جواب نمی‌دهد», with the reason, when a panel that answered stops,
and «🟢 پنل سرور «…» دوباره جواب می‌دهد» when it answers again ([Report group](Telegram-Group.md)).

## The connectors

### The 3X-UI panel

**3X-UI** (v3 and later, MHSanaei's):

- The **subscription service must be on** in the panel's settings while the server hands over the link: the shop
  builds each link the way the panel does (its sub domain, port and path — a path of just `/` too), or from «آدرس
  اشتراک».
- **Configs** are what the client's subscription serves — its inbounds switched on and not left out of subscriptions,
  and the outside links an admin added —, read through the panel's API even with the subscription service off, so a
  server delivering configs alone sells on a panel whose subscription service is off. A client without a subscription
  id gets those of every inbound it is on. **A config of an inbound with no address of its own** carries the host the
  shop reaches the panel by: set the inbound's address or *External Proxy*, or the panel's subscription or web domain,
  to one customers reach — or give «آدرس پنل» on such a domain.
- A service's term starts at its first connection; the plan's devices are its IP limit; the comment names the
  customer's Telegram id.
- «تغییر لینک» gives the client new credentials and a new subscription id.
- Signed in with «نام کاربری و رمز», the shop signs in again by itself when the panel's session has expired — whether
  it was reading or changing something.

### PasarGuard

**PasarGuard** (3.1 and later):

- **Its groups are the inbounds**: a plan sells groups, and a group disabled on the panel cannot be sold.
- Every answer carries a freshly signed link, so a service's kept link changes with each sync — every one keeps working.
- It has no IP limit: **a plan's device count is not applied** here.
- Its status shows CPU, RAM, disk and uptime of the panel's host; the cores run on its nodes, so their state reads
  «نامشخص».
- «تغییر لینک» revokes the link: every earlier one stops working.
- **Give a key or an admin that sees every user.** An admin limited to its own users — before 5.0 one that is not sudo;
  from 5.0 one whose role reads only its own users, as the built-in *operator* does — sees only the users it made:
  another admin's user is refused (before 5.0, with a hint to sign in as a sudo admin) or not found (5.0 and later), a
  service moved on the panel to another admin is taken for deleted at the next sync, and an
  [import](Importing.md) finds no other admin's services. A name another admin's user holds is taken all the same: a
  sale gives way to the next name — also when PasarGuard 5 refuses a name as taken but will not show its user. The
  card's notes say so.
- **A role's rules are named**: a refusal for a permission the admin's role lacks says what it needs — the users'
  permissions (create, view, edit, delete, reset usage, revoke), viewing groups and the system, as the *administrator*
  role has —, and so do the refusals of an admin out of traffic, a role that makes users from templates only (*Require
  template*), a role's limits on traffic, term or user count, a role that demands an on-hold timeout or a HWID limit of
  every user (the shop sends neither), and a group the panel or the role does not have. Such a refusal fails the sale
  at once — a permission the admin lacks is no taken name. An admin out of traffic whose role blocks all its access
  («Admin is limited — all access blocked») leaves the whole server out of use until it is given traffic: recorded on
  the server, reported as not answering, and left alone a while like a panel out of reach ([Health](#health)); one
  whose role blocks only its writes is refused call by call.
- **An admin whose role may read only the groups' simple list** — the built-in *operator* from 5.0 — gets them by id
  and name alone: a group switched off on the panel cannot be seen there and shows switched on. Remove a group you
  switch off on the panel from this server's plans too, or a service on it is made without configs. The card's notes
  say so.
- **An API key** (5.1 and later) acts as its admin. One refused — unknown, expired, revoked, out of its *Max Requests*,
  or of an admin switched off — says so, with what to do: give a key without an expiry or a request cap. One without
  the right says to make it with *Inherit admin permissions*, or with the permissions above (the groups' simple list is
  enough). Signed in with a username and password instead, the panel reports every sign-in of the shop's to its
  Telegram or Discord admins (when its admin-login notice is on), a failed one with the password that was sent; a
  key's calls are not reported.
- **The panel's own clean-up of ended users** — 5.6's *Cleanup → Automatic retention → Expired accounts* in its
  settings, `USERS_AUTODELETE_DAYS` before — would delete the shop's ended services before the shop's renewal window
  and its own removal of ended services. The users the shop makes are exempt from it. Those made by an earlier AmoBot
  cannot be changed so — PasarGuard sets a user's own days only as it is made —: on a panel with that clean-up on,
  turn its rule for expired accounts off (*Keep forever*), or before 5.6 unset `USERS_AUTODELETE_DAYS` or make it
  negative, to keep them.
- **The quota is once a term**: every update sets the user's traffic reset to none, so a user taken over from the
  panel with a reset of its own (each day, week or month) loses it at the shop's first update.
- **A term from the first connection cannot be cleared** from a service through PasarGuard's API, and PasarGuard 5.1
  and later puts any switched-off service still carrying one on hold when it is switched on. When the shop switches on or updates
  a service it knows is not waiting — one with a fixed end, or with none —, it puts it back active, so it never starts
  its old term over its end at its next connection; a switched-off service with no end that still carries a duration is read as waiting, as the
  panel reads it.
- Before 5.1 the panel's own traffic reset makes a service waiting for its first connection active; the update the
  shop sends right after a reset puts its waiting term back. A *next plan* set on the panel survives an update from
  PasarGuard 5.5; earlier versions drop it.
- The comment, naming the customer's Telegram id, is the user's note, cut to PasarGuard's 500 characters. A link a
  customer claims is checked by asking the panel's own subscription route whose it is — a route of several folders too
  ([Services added by their link](Service-Claims.md)).
- **Configs** are the user's subscription as the admin API gives it, line by line — never its public route, which
  would count a device —, only for a user that is active or on hold: an admin can show a host to users of some statuses
  alone (a "service ended" notice config), so another status gets none. Only the configs carrying the user's credentials
  as the panel has them now are kept, which leaves out the panel's `EXTERNAL_CONFIG`. For about 15 seconds after
  «تغییر لینک», PasarGuard 5.4 and later may still answer the old credentials' configs: the customer then gets none
  with the new link, and gets them when they open the service again.

### HMPanel (HMray)

**HMPanel** («HMPanel (HMray)» in «افزودن سرور», 2.5 and later) — a panel that runs several 3X-UI panels beneath it:

- **Its key is the one way in**: made in its «تنظیمات ← API» (*Settings → API*, or `/api-keys`), shown once, with the
  scope `*` — or `clients.read`, `clients.write`, `clients.renew` and `inbounds.read`. The key acts as the HMPanel admin
  it was made for: a reseller's reaches only that reseller's clients, and a disabled or expired admin takes its keys
  with it. «تست اتصال» reads the key and names a scope it lacks.
- **Only the inbounds of its 3X-UI panels are offered**, each named after its panel; a PasarGuard or Eylan panel
  beneath it goes another way inside HMPanel. A client lives on **one** panel: a plan on this server — or the inbounds
  marked «فروش», for a plan sold on the whole server — must keep to one panel's inbounds, or its sales are refused.
  To sell two of its panels as two locations, add the HMPanel twice, each server selling one panel's inbounds
  ([one panel as two servers](#one-panel-as-two-servers)).
- A service's term starts at its first connection and the plan's devices are its IP limit — 3X-UI's, as HMPanel passes
  them on —; the comment names the customer's Telegram id. The numbers are HMPanel's copy of 3X-UI's, as fresh as its
  own sync.
- The link is HMPanel's own (`https://panel.example.com/s/…`), or «آدرس اشتراک» in front of the client's token
  (`https://sub.example.com/s`).
- **Configs** are the nodes HMPanel lists for the client's subscription, which it reads off the 3X-UI panel beneath it:
  slow — each of the 3X-UI panel's subscription addresses that does not answer costs HMPanel two tries of 12 seconds, so
  half a minute or more: raise «تایم‌اوت اتصال» if configs reads time out, as a timeout counts the server down —, and a
  3X-UI panel that does not answer gives none, so a sale on a server delivering configs then fails.
- There is no «تغییر لینک» (its key API renews no credentials), and no status card of CPU, RAM and disk: the key API
  reports none.
- **A key answers 60 calls a minute** unless it was made with more; past that HMPanel refuses every call until the
  minute is over, and the shop leaves the server alone a few minutes («خطا در اتصال», with what to do). A customer's
  service link sent to be added at that moment only fails that once — they try again a little later —: it leaves the
  server alone for nobody. The shop keeps its calls few — the sync lists 200 clients a call —, but a busy shop wants a
  key with a higher limit.
- **An error of HMPanel's own** (an answer of 500 or more) to a change counts as no clear answer: HMPanel may have made
  the change before it failed, so the shop asks the panel before doing it again — a service is never made twice, under
  another name.

### Marzban

**Marzban** (0.8 and later, Gozargah's):

- **An admin's username and password, the one way in**: Marzban's API has no keys. The shop trades them for a token —
  a day long by default — and keeps it across requests, encrypted, for this server, its address, its way there and
  that login, until shortly before it ends (10 minutes, or a tenth of its life when that is shorter): it signs in again
  only then, or when the panel refuses the token (a password changed, say). Marzban tells its Telegram admins of every
  sign-in: to hear none of the shop's, put the shop's host's IP in `LOGIN_NOTIFY_WHITE_LIST`, in Marzban's settings, as
  the card's note says. A failed sign-in is reported all the same, with the password that was sent; `NOTIFY_LOGIN=false`
  silences every report.
- **Give a sudo admin**, one made in the panel's database rather than the `SUDO_USERNAME` of its `.env` file: the users
  that one makes belong to no admin, which Marzban 0.8.2 to 0.8.4 fails to delete cleanly (below).
  Another admin sees only the users it made: its server is never read whole — the sync, and an [import](Importing.md),
  ask for its services one at a time —, and another admin's user is refused with a hint to sign in as a sudo admin. A
  name another admin's user holds is taken all the same: a sale gives way to the next name.
- **Its inbounds** are those of the panel's Xray config («Core Settings» in its dashboard), each by its tag, with its
  protocol, port, transport and security; none of them is switched off on the panel. A service is made on its plan's
  inbounds, with a proxy of each protocol they speak (the panel makes their ids and passwords). Marzban keeps a user's
  inbounds as the inbounds of its protocols it is left out of: an inbound added to the panel later, of a protocol a
  service has, reaches that service too. An inbound the panel no longer has is refused before anything is sent, saying
  to read the inbounds again; one the panel refuses — an inbound gone, a protocol disabled on it — says to look at
  «Core Settings».
- A service's term starts at its first connection (Marzban's *on hold*) or ends on its day; one made switched off is
  made, then switched off — taken back when the panel refuses that. The comment, naming the customer's Telegram id, is
  the user's note (500 characters at most). Every change reads the user first and keeps a *next plan* set on the panel.
  A service switched back on is judged by the panel at once — limited or expired when its traffic or time is over —,
  never given a few seconds' access first.
- **A term replaced leaves no waiting behind**: Marzban's API cannot clear a service's on-hold duration (0 means "no
  change"), and the panel reads a switched-off service with no end that still carries one as waiting. So an update
  that replaces a waiting term overwrites the duration with one Marzban reads as none: a service once waiting, later
  given unlimited time, then switched off and on, does not come back on hold with its old term.
- **The quota is once a term**: every update sets the user's traffic reset to none, so a user taken over from the
  panel with a reset of its own (each day, week or month) loses it at the shop's first update.
- **The panel's own clean-up of ended users** (`USERS_AUTODELETE_DAYS`) would delete the shop's ended services before
  the shop's renewal window and its own removal of ended services. The users the shop makes are exempt from it. Those
  made by an earlier AmoBot cannot be changed so — Marzban's API sets that only as a user is made —: on a panel with
  `USERS_AUTODELETE_DAYS` set, unset it or make it negative to keep them.
- **Deleting a service whose user belongs to no admin** — made by the `.env` file's `SUDO_USERNAME`, or whose admin was
  removed — on Marzban 0.8.2 to 0.8.4: Marzban deletes it from its database, then fails (an error 500, its issue
  #1634) before taking it off Xray, where the customer's config would go on working until the core restarts. The shop
  switches such a user off first, which takes it off Xray, and counts a failure after which the user is gone as the
  delete done — a refund, a move or a removal goes through.
- A traffic reset leaves a switched-off service off and one waiting for its first connection on hold — Marzban's own
  reset would switch both on: in 0.8.x it misreads a status and makes a switched-off user active (fixed in its
  unreleased development line), and in every version it makes one on hold active with no end.
- **It has no IP limit**: a plan's device count is not applied, and no «کاربر اضافه» is sold on it.
- A client's name is 3 to 32 English letters, digits and `_` ([Bot settings](Bot-Settings.md#service-usernames)).
- «تغییر لینک» revokes the link (Marzban's *revoke_sub*): new proxy credentials, and every earlier link stops working.
- The link is the user's subscription link — on the panel's own address when Marzban gives only its path —, or «آدرس
  اشتراک» in front of its token. Every answer carries a freshly signed link, so a service's kept link changes with each
  sync — every one keeps working until the link is revoked. A link a customer claims is checked by asking the panel's
  own subscription route whose it is — a route of several folders too ([Services added by their link](Service-Claims.md)).
- **Configs** are the user's own links, one per inbound and host it reaches, as its subscription would serve them —
  never read through the subscription route, which would record the shop as the customer's app —, the panel's
  `EXTERNAL_CONFIG` among them unless it is a web address.
- Its status shows the panel host's CPU and RAM and Xray's state and version — no disk or uptime. A user counts as
  online when Marzban saw it in the last minute.
- The sync reads a sudo admin's users 500 at a time; a panel of more than 50,000 is asked service by service instead.
- **Add a Zagros panel as «Zagros»**, not as «Marzban». It answers Marzban's API, so «تست اتصال» lets it through there,
  and a server's type cannot be changed once it is saved; but under «Marzban» a term from the first connection would
  never start — Zagros gives a user that waits nothing to connect with —, and each user would also get the panel's
  default inbounds on its other cores.

### Rebecca

**Rebecca** (1.0 and later, rebeccapanel's — Marzban's descendant, rewritten in Go):

- **Its API key is the one way in**: an admin's personal key, made in its dashboard under «حساب من ← کلیدهای API» (*My
  Account → API keys*, a tab an admin allowed «مدیریت کلیدهای API خود» has; one who manages admins makes another's
  under «کلیدهای API» on the admins page), the whole `rk_…` key, which the panel shows once. Rebecca asks bots in so:
  no admin's password is typed here. The key acts as its admin, with that admin's role, permissions and services.
- **Give a full access or sudo admin's key.** Those see every user of the panel. A standard admin — or a reseller —
  sees only the users it made: its server is never read whole — the sync, and an [import](Importing.md), ask for its
  services one at a time —, and another admin's user is refused with a hint to give a sudo or full access admin's key.
  A name another admin's user holds is taken all the same: a sale gives way to the next name. An admin who is not full
  access needs these permissions for its users: «ساخت کاربر», «حذف کاربر», «ریست مصرف», «لغو دسترسی» (a link changed),
  «ساخت کاربر در حالت تعلیق» (a term from the first connection), «اجازه حجم نامحدود», «اجازه تاریخ انقضا نامحدود» and «مدیریت محدودیت IP کاربران»; a refusal for want of one says so, with what to give.
- **Its services are the inbounds**: a Rebecca user belongs to exactly one service and takes that service's hosts, so
  «اینباندها» lists the services the key's admin may put users in, each by its name. **A plan on this server picks one
  service** — and a plan sold on the whole server, a free test and a service a customer builds take every service
  marked «فروش», so the shop lets one be marked at a time: marking a second asks you to take the mark off the first —:
  a sale naming two is refused before anything is sent. A service without an active host takes no user: it shows
  switched off and cannot be sold. To sell two services as two locations, add the panel twice, each server selling one
  ([one panel as two servers](#one-panel-as-two-servers)).
- A service's term starts at its first connection (Rebecca's *on hold*) or ends on its day; one made switched off is
  made, then switched off — taken back when the panel refuses that. Every change reads the user first: it keeps the
  user's service, link and the *next plans* set on the panel, a term replaced is replaced whole — a waiting one is
  cleared with a deadline —, and the traffic reset is set to none, so the quota is once a term. The comment, naming
  the customer's Telegram id, is the user's note (500 characters at most).
- **The plan's devices are its IP limit**, and «کاربر اضافه» is sold on it.
- «تغییر لینک» revokes the link (Rebecca's *revoke_sub*): a new key for the user, so new configs and a new link, and
  every earlier one stops working. A traffic reset puts a user Rebecca had limited for its traffic back on, and leaves
  any other as it was. A deleted service's name is free on the panel again.
- A client's name is 3 to 32 English letters, digits and `_ . @ -` ([Bot settings](Bot-Settings.md#service-usernames)).
- The link is the user's subscription link — on the panel's own address when Rebecca gives only its path —, or
  «آدرس اشتراک» in front of its token. A link signed afresh in an answer changes the service's kept link at a sync —
  every one keeps working until the link is revoked.
- **Configs** are the user's own links, one per host of its service; the configs Rebecca adds only to carry the
  user's status and usage notes (host `x`) are left out. One host the panel cannot build fails the whole read.
- **A link a customer claims** ([Services added by their link](Service-Claims.md)) is a subscription link — its token or
  key shown to the panel's own subscription route, a route of several folders too —, or a **VLESS or VMess** config,
  whose id is the user's key. A Trojan or Shadowsocks config is found by no one: its password is a hash of the key that
  nothing on the panel looks up — such a customer sends the subscription link. (A user made before Rebecca changed its
  configs' ids, in its early versions, may be found by its subscription link alone.)
- **Usage hidden**: an admin whose traffic mode is «حجم ساخته‌شده» with «نمایش ترافیک کاربران» off sees every user's
  usage as zero — so would the shop, which could then never end a service by its traffic. Give the key of an admin who
  sees its users' usage.
- Its status shows the panel host's CPU, RAM, disk and uptime, and Xray's state, version and last error. A user counts
  as online when Rebecca saw it in its last 20 seconds.
- The sync reads a full access or sudo admin's users 500 at a time; a panel of more than 50,000 is asked service by
  service instead.

### Remnawave

**Remnawave** (2.1 and later, 3.x included — a panel of Xray nodes, its users reaching them through squads):

- **Its API token is the one way in**: made in its *Remnawave Settings → API Tokens*, the whole token — `eyJ…`, three
  parts joined by dots —, which the panel shows once, with the scopes `users:*`, `internal-squads:read`,
  `subscriptions:read` (for configs, below) and `system:read` (the scope `*` works too, but opens the whole panel).
  Remnawave takes no admin's password for API calls, nor an admin's own sign-in token: given in its
  place, one is refused, saying to make an API token. Every token has a lifetime: make a new one before it ends, and
  put it here. A refused token says it is wrong, of another panel or past its time; one without a scope a call needs,
  or deleted on the panel, says which scopes to give.
- **Only through an HTTPS reverse proxy**: Remnawave drops — with no answer — every request that did not come through
  one. Give the https address of the panel's domain, where its dashboard opens. The panel's own port over plain http
  works only when the panel is on the shop's own host or its private network — `localhost`, a loopback, private or
  Tailscale-style (`100.64.0.0/10`) IP address, a host name of one word, as a Docker service's, or one under `.lan`,
  `.local`, `.internal` or `.home.arpa` —: the shop then adds what such a proxy would. Across
  the internet it adds nothing, so Remnawave drops the request: the token and the customers' data would travel
  unencrypted. A connection cut off with no answer — or a failed TLS handshake on an https address that names a port
  other than 443, the panel's plain port (a certificate refused is the certificate's) — is said as nothing having
  answered, with that rule and what to give; a proxy in front
  of the panel that got no answer says the panel is down, or the proxy does not send `X-Forwarded-For` and
  `X-Forwarded-Proto`.
- **A panel behind an auth portal** — Caddy's or TinyAuth, as Remnawave's own security guides set up — lets the shop's
  calls through only with the portal's key: give it as «کلید دروازه» under «تنظیمات پیشرفته» (the portal's API key, or
  TinyAuth's whole `Basic …` value); the shop sends it with every call. «آدرس پنل» stays the panel's own address,
  without the portal's secret sign-in path. A portal that turns the shop away — its page, or a redirect, in place of
  the API — says to give the gate key.
- **Its internal squads are the inbounds**: «اینباندها» lists them by name, each with its inbounds' tags and its
  members. A squad with no inbound gives a user nothing: it shows switched off and cannot be sold. A user may be in
  several squads, so a plan on this server may sell several together. An update leaves a user's squads as they are.
- **No term from the first connection**: Remnawave has none, so a service's time runs from the sale — a term counted
  from the first connection, a plan's or a free test's, starts as the service is made, and the shop keeps the end the
  panel then has.
- A service is made switched on or off in one step. One switched off stays off whatever its time and traffic. One
  renewed, or updated while on, runs again when its new term has time and traffic left; otherwise the panel keeps it
  ended. One switched back on runs until the panel's next review — every 30 seconds for time, 45 for traffic — ends it
  again if its time or traffic is over. A term cut to end now ends a minute or so later: Remnawave takes no end that is
  not in the future. A renewal whose answer never came (a timeout) is asked about on the panel, which shows a term from
  the first connection as the deadline it started — or a deadline gone by as the soonest it takes —: the shop knows it
  there, and delivers it once, never twice.
- **The quota is once a term**: a user is made and updated with no traffic reset.
- The comment, naming the customer's Telegram id, is the user's description, and the Telegram id also goes in
  Remnawave's own field for it (Remnawave sends nothing to users through it); a service handed to another customer
  clears the previous owner's id there.
- **A plan's devices are its HWID device limit** (0 for none), and «کاربر اضافه» is sold on it. Remnawave holds it
  only while «HWID Device Limit» is on in its subscription settings (off by default), and counts only the apps that send
  a device id when they fetch the link (Happ, v2RayTun and a few more); while it is on, an app that sends none gets no
  subscription. With it off, the device count is the shop's word alone.
- A client's name is 3 to 36 English letters, digits, `_` and `-`, matched as it is written
  ([Bot settings](Bot-Settings.md#service-usernames)).
- «تغییر لینک» revokes the subscription: a new short id — so a new link — and new credentials; every link and config
  handed out before stops working. A traffic reset puts a user Remnawave had limited for its traffic back on, and leaves
  any other as it was. A deleted service is deleted for good: its name is free on the panel again.
- The link is the user's subscription link — Remnawave's subscription domain and the user's short id —, or «آدرس
  اشتراک» in front of the short id.
- **Configs need the token's `subscriptions:read`** (Remnawave 2.8 and later), a scope a token made for an earlier
  AmoBot lacks: without it reading configs is refused — that read alone; the server is not marked down —, and an order
  that could not be delivered says the scope to add. A token's scopes cannot be changed once it is made — make a new one
  with `users:*`, `internal-squads:read`, `subscriptions:read` and `system:read`, and put it in place of the old. A
  server delivering configs needs it, and so does one handing the link with «کانفیگ‌های داخل لینک» on ([the configs
  inside the link](#the-configs-inside-the-link)). They are the user's subscription as the admin API gives it — never its public
  route, which checks devices —, only while the user is active (Remnawave gives another status, and a user without
  hosts, placeholder configs), and of those only the ones carrying the user's own credentials.
- **A link a customer claims** ([Services added by their link](Service-Claims.md)) is a subscription link — up to four
  of its parts asked of the panel as a short id —, or a VLESS, Trojan or Shadowsocks config, matched against every
  user's credentials (a VLESS id even when a host's route replaced its third group). A short id looked up is masked in
  the log and in any error that would quote it.
- Its status shows the panel host's RAM and uptime: Remnawave reports no CPU load or disk («—»), and its Xray cores run
  on its nodes, so their state reads «نامشخص». A user counts as online when Remnawave saw its traffic in the last 30
  seconds.
- The sync reads the users 1,000 at a time; a panel of more than 50,000 is asked service by service instead.
- **An error of Remnawave's own** (an answer of 500 or more) to a change counts as no clear answer: the panel may have
  made the change before it failed, so the shop asks the panel before doing it again. An end the panel refuses as past
  says to check that the shop's host and the panel's server keep the same time.

### NX-Panel

**NX-Panel** (0.1.0 and later — before it the panel was called Nexora —, a panel of nodes whose users are served through
templates):

- **Its API token is the one way in**: made in its «Access ← API tokens» (*Access → API tokens*), the whole token,
  which the panel shows once, with the scopes `users:read`, `users:write` and `templates:read` — or with none, which
  leaves it the whole of its admin's role. NX-Panel's own sign-in wants a browser and its second factor, so no admin's
  password is typed here. The token acts as the admin it was made for: a reseller's reaches only that reseller's users.
  «تست اتصال» reads the token and names a scope it lacks; a refused token says it is wrong, deleted or past its time (a
  token may be made with a lifetime).
- **Its version is checked when the token may read the panel's own information**: «تست اتصال» then holds the panel to
  0.1.0, and the server's status shows the host's RAM, disk and uptime — NX-Panel reports a load average, not a CPU
  load («—»), and its cores run on its nodes, so their state reads «نامشخص». A token that may not read it is let
  through unchecked, and the server shows no status.
- **Its templates are the inbounds**: «اینباندها» lists them by name, each with its inbounds' tags. A user is served on
  every node of the templates its plan gives, each named as the user is made; a template with no inbound or endpoint
  gives a user nothing: it shows switched off and cannot be sold. A plan on this server may sell several templates
  together, and an update leaves a user's templates as they are.
- A service's term is NX-Panel's own: a deadline, or a length counted from the first connection — exact, to the
  second. A term from the first connection given to a user that had started (a renewal of an ended service) waits for
  its next connection again.
- **The plan's devices are its IP limit** — addresses at once, across its nodes; 0 for none —, and «کاربر اضافه» is
  sold on it.
- **Switched off is a person's off**: NX-Panel switches a user off itself when its time or traffic runs out, and back on
  once a renewal or a gift puts it within them again — to the shop that is no switch-off, and the sync never copies it
  as one. A renewal or gift that still leaves such a user out of time or traffic does not switch it on, and a
  reseller's allowance run out stays the reseller's to lift. A user the panel switched off so, which the shop then
  switches off, is switched on first, so the off is a person's and the panel never lifts it.
- «تغییر لینک» gives the user a new subscription id — so a new link — and new credentials (its UUID, password,
  Shadowsocks keys and WireGuard key), only once the panel shows that its link carries the new id: on a panel whose
  links do not, the old id is put back, nothing changes, and the change is refused; new credentials the panel refuses
  have the old id put back too. A traffic reset zeroes the current cycle's usage (the lifetime totals stay). A deleted
  service is deleted for good: its name is free on the panel again.
- A client's name is 3 to 64 English letters, digits and `_ . @ -`, a shorter one with leading zeros (`{n}` gives
  `007`): NX-Panel finds a user by a search that also reads notes and subscription ids, which a name of a digit or two
  would match by the thousand ([Bot settings](Bot-Settings.md#service-usernames)). A shorter name already on the panel
  is still found on a panel of up to 50,000 users.
- The comment, naming the customer's Telegram id, is the user's description, and the Telegram id also goes in its
  Telegram contact; a service handed to another customer clears the previous owner's id there.
- The link is the user's subscription link — one the panel gives as a path is made whole on the panel's scheme, host
  and port, never its secret path —, or «آدرس اشتراک» in front of the user's subscription id
  (`https://sub.example.com/sub`).
- **A link a customer claims** ([Services added by their link](Service-Claims.md)) is a subscription link — up to four
  of its parts looked up as a user's subscription id —, or a config, whose UUID, password or Shadowsocks key is matched
  against the panel's 3,000 oldest users'.
- **Configs** are the user's share links, one for each node its templates reach (none when they reach none), one call
  a user counted among the token's calls a minute. A release of NX-Panel without that route gives none: a sale on a
  server delivering configs fails there, and the configs inside a link are not available, until NX-Panel is updated.
- **A token answers 120 calls a minute** unless it was made with more («Requests per minute»); past that NX-Panel
  refuses every call until the minute is over, and the shop leaves the server alone a while («خطا در اتصال», with what
  to do) — but a claim by a link that meets the limit fails alone, and the server stays in use. The sync lists 1,000
  users a call — a panel of more than 50,000 is asked service by service instead —, but a busy shop wants a token with
  a higher limit.
- **The free NX-Panel serves a limited number of users (50)**: past that it makes no new user until its licence is
  activated or old users are deleted, and a sale it refuses so says that; a reseller's own cap of users is refused the
  same way.
- A user counts as online when NX-Panel saw its traffic in the last 90 seconds. **An error of NX-Panel's own** (an
  answer of 500 or more) to a change counts as no clear answer: the shop asks the panel before doing it again.

### Hiddify Manager

**Hiddify Manager** (10.50 and later — a multi-protocol panel that gives each user every protocol its server has on):

- **An admin's UUID is the key, the one way in**: Hiddify's API takes an admin's UUID and no password. «آدرس پنل» is
  the admin link up to the UUID — its domain and admin path (`https://panel.example.com/AdminPath`) —, and «کلید API»
  the UUID at its end (`…/AdminPath/<UUID>`): a super admin's, or the admin's whose branch the shop's users are made
  in. That admin sees its own branch alone: another admin's user is no client of the shop's. An admin's limit of users,
  active users or traffic refuses a sale — or a service switched back on — with what to do. The address must keep the
  admin path — at any other Hiddify shows its decoy website — and never reach the UUID, `/admin` or `/api`. A Hiddify 14
  child node manages no users of its own: give the parent panel's address and key, as the refusal says.
- **Hiddify refuses a request it takes for a bot's**, so the shop calls it under a name of its own; a proxy or CDN in
  front of the panel that changes a request's User-Agent makes it refuse every call, and the refusal says so.
- **No inbounds**: every user gets every protocol the server has on, so the server is sold whole. The plan form adds it
  only as «کل سرور», with no inbounds to count or pick, and says the panel has none; the server's «اینباندها» says the
  same, with nothing to read from the panel. The servers list and a check's result say «کل سرور فروخته می‌شود» in
  place of an inbound count; in the bot, its row says «کل سرور» and its page drops the inbounds' count and buttons.
- **No device limit**: a plan's device count is not applied, and no «کاربر اضافه» is sold on it.
- **Terms are whole days on the panel's calendar**: an end is rounded up to the end of its day — never less than was
  paid —, and a term from the first connection is whole days, rounded up, counted from the end of the day it first
  connects. So an hourly plan or a test of a few hours gets the rest of its last day — or, counted from the first
  connection, the rest of the day it first connects and the whole day after it. The shop shows the end the panel
  keeps. The day is the panel server's: set «ساعت سرور پنل» under «تنظیمات پیشرفته» to its clock — Tehran on a usual
  install (the default), Moscow or Shanghai on one for Russia or China, UTC on a Docker install. Set otherwise, the
  shop reads the panel's days and times in the wrong zone; a last connection that would read as later than now reads
  unknown.
- **Unlimited traffic** is Hiddify's largest quota, 1,000,000 GB (it has no unlimited one), and a user's quota never
  resets on a schedule. Its usage is one total.
- **Every new client gets a fresh random UUID**: Hiddify knows a user by its UUID — every config's credential and its
  link's path —, its name being free text two users may share. So a name used again — a deleted service's, a typed
  one — never brings back an earlier client's link, and no link is guessed from a name. A name a user on the panel has
  already (one made by hand, another bot's) is taken: the shop makes its client under the next name. A client made by
  hand is found by its name. A client's name is 1 to 64 English letters, digits and `_ . @ -`
  ([Bot settings](Bot-Settings.md#service-usernames)).
- «تغییر لینک» gives the user a new UUID — so a new link and new configs — with new WireGuard and SSH keys, which the
  shop makes with PHP's sodium extension: on a host without it (cPanel › *Select PHP Version* › *Extensions*) Hiddify
  servers offer no «تغییر لینک», as the connector's notes say.
- The comment, naming the customer's Telegram id, and the Telegram id go to the user each when there is one: Hiddify
  keeps what is left out, so a service handed to a customer without a Telegram id keeps the previous owner's there.
- **The link** is `<domain>/<user path>/<UUID>/`: «آدرس اشتراک» in front of the UUID when it is set
  (`https://sub.example.com/UserPath`), else the panel's own domain with the user path the panel tells — Hiddify 14
  tells any admin, earlier versions a super admin alone; the shop keeps it a day, and «بررسی اتصال» asks again (press
  it after changing the panel's user path). A panel that tells none, or links meant to come from a domain of their own,
  want «آدرس اشتراک»: until it is set, the server serves no subscription link and cannot sell. A panel tells the path
  on a page that lists every user: one with very many users may not answer it in time, and is then not asked again for
  five minutes — sales meanwhile use the path it told before, up to a week past its day, or find no link when it told
  none —, so set «آدرس اشتراک» there too.
- **Configs** come from Hiddify's user API, under where the user's links start — «آدرس اشتراک», or the user path the
  panel told —, so a server delivering configs alone needs one of them too: until then it cannot sell, and says so in
  its own words («کانفیگ‌ها از مسیر لینک کاربران پنل گرفته می‌شوند؛ …»). Only an enabled, active user's are given:
  Hiddify gives a switched-off or used-up user its real configs all the same. A failure there — that address reaching no
  user API of this panel's, a redirect, nothing taking the connection — is said about that read alone; the server is not
  marked down for it. One that times out counts the server down as any timeout does, saying to check «آدرس اشتراک», so
  no look waits it out again for a while ([Health](#health)). A row of an older Hiddify that names no category counts as
  a config only with a protocol.
- **A link a customer claims** ([Services added by their link](Service-Claims.md)) carries the user's UUID — a
  subscription link's path, a config's id or password, a Shadowsocks 2022 key —; up to four are looked up, and another
  admin's user is passed by. Since two users may share a name, a user found counts only when it is the one the shop
  counts by that name — its own client, else the oldest of that name.
- A deleted service: Hiddify 13 and later keep a deleted user aside, its UUID still taken; earlier versions delete it
  for good.
- Its status shows the host's CPU, RAM, disk and connections; Hiddify says nothing of its cores, whose state reads
  «نامشخص». A user counts as online when Hiddify counted its traffic in the last two minutes. The sync reads the admin's
  whole branch in one call.
- **An error of Hiddify's own** (an answer of 500 or more) to a change counts as no clear answer: the shop asks the
  panel before doing it again.

### S-UI

**S-UI** (1.6.8 and later, alireza0's sing-box panel):

- **An API token, or an admin's username and password**: the token is made on the panel's «ادمین‌ها» (*Admins*) page,
  under «توکن‌های API», with an expiry of 0 (none) — a token with an expiry stops the shop when it runs out —: exactly
  32 letters and digits, which the panel shows once. Recommended. With a username and password the shop signs in to the
  panel's own session, and again by itself when it has expired; S-UI shuts the sign-in to an IP for 10 minutes after 10
  failures from it.
- «آدرس پنل» carries the panel's web base path (`/app` unless it was set otherwise:
  `https://panel.example.com:2095/app`). A panel bound to a domain in its settings answers on that domain alone: give
  the address on it.
- «تست اتصال» holds the panel to 1.6.8 — before it, a client saved on several inbounds failed —, and refuses one that
  does not say its version.
- **Its inbounds** are those that take clients — those S-UI lists clients on: not a tun, direct or cloudflared one, a
  ShadowTLS one before its version 3, nor a managed Shadowsocks one —, each by its tag, with its protocol, port, TLS
  and clients. A sale on an inbound the panel no longer has, or that takes no clients, is refused before anything is
  sent, saying to read the server's inbounds again.
- **The shop makes every client's credentials**: S-UI makes none, so a new client is sent a set for each of the
  panel's 15 protocols. **Each client's name on S-UI is the shop's name with a secret tail** of 12 letters and digits
  (`amir_1~…`): on S-UI the name is the subscription link, so the tail keeps links unguessable. The shop shows its own
  name everywhere; on the panel the client carries the tail.
- S-UI writes the host the shop reaches it at into the configs of inbounds that have no address: give «آدرس پنل» on a
  domain customers can reach too, or set the inbounds' addresses in the panel — a server delivering configs hands
  them over as S-UI wrote them.
- **Configs** are the links S-UI keeps on the client's row: its own, one per address of each inbound, but those of an
  inbound switched off, then the links an admin added; an outside subscription's address is none.
- **Every change reads the client's whole row** and sends it back with only what it changes — S-UI empties a column
  left out —, then reads it back: a save S-UI answered as done but its database did not keep (a full disk, say) is said
  so, with a hint to look at the panel's log.
- A service's end is exact; **a term from the first connection is whole days in S-UI**, so one of a few hours (an
  hourly plan, a test) is rounded up to a whole day. The comment, naming the customer's Telegram id, is the client's
  description; its remark and group stay as you set them.
- **No device limit**: a plan's device count is not applied, and no «کاربر اضافه» is sold on it.
- A client's name is 1 to 51 English letters, digits and `. _ -` — with its tail, S-UI's 64
  ([Bot settings](Bot-Settings.md#service-usernames)).
- «تغییر لینک» gives the client a new tail — so a new link — and new credentials for every protocol, and closes its
  open connections; a client made by hand and claimed gets its tail then. A traffic reset zeroes that client's usage
  alone: S-UI's own reset, which resets and switches on every client of the panel, is never used.
- The link is S-UI's own — its subscription address (its «Sub URI», else its subscription domain or the panel's host,
  its port and path) and the client's name on S-UI —, or «آدرس اشتراک» in front of that name. S-UI's subscription
  server has no switch: it always serves.
- **A link a customer claims** ([Services added by their link](Service-Claims.md)) is a subscription link — its last
  part, the client's name on S-UI with its secret tail — or a config, whose UUID, password or key is matched against
  the first 2,000 clients. A client made by hand has no tail, so its name is no secret: it is found by a config alone.
  Of two clients with one name, only the one the shop would work with (the tailed one, then the newest) is claimed.
- Its status shows the host's CPU, RAM, disk and uptime, and sing-box's state and version. A user counts as online
  while S-UI lists it as connected (traffic in its last ten seconds).
- **A mixed, socks or http inbound may be left open to anyone.** By the panel's code, when the last enabled client on
  one ends, the inbound is started again with no users, and sing-box then asks for no login at all: an open proxy. Do
  not sell these three on their own; keep a client of your own, without an end, on each.
- **Add an F-UI panel as «F-UI»**, not as «S-UI». It answers the same API, so «تست اتصال» lets it through, and a
  server's type cannot be changed once it is saved; but under «S-UI» the shop offers F-UI's inbounds with one key for
  everyone (Sudoku, CottenDNS, Soar), and the clients it makes have no login for mieru, TrustTunnel and MTProto until
  the panel restarts.

### Guard

**Guard** (ErfJab's — the Go rewrite of GuardCore; the new Guard alone):

- **An API key, or an admin's username and password**: the key is the admin's own, on the admin's profile in Guard's
  dashboard. Recommended. A username and password are not signed in with on every request: what the sign-in gives —
  the admin's API key, or else a token — is kept encrypted for later requests, a key for a day and a token until shortly
  before it ends, and renewed once should the panel refuse it.
- **The panel owner's account or a seller's** both work. A seller sees only its own users and only the services assigned to
  it, so «اینباندها» lists those alone. A seller's cap that would give a new service less traffic or time than was sold
  fails its delivery, saying so, and leaves nothing on the panel: raise the cap, then try again.
- **The new Guard only**: the older GuardCore, the panel Guard was rewritten from, speaks another API, and the shop does
  not speak to it.
- **Its services are the inbounds**: «اینباندها» lists them by name. A user may be on several services at once, so a
  plan on this server may sell several together.
- A service's term starts at its first connection (Guard's *on hold*) or ends on its day.
- **No device limit**: a plan's device count is not applied, and no «کاربر اضافه» is sold on it.
- A client's name is 3 to 30 lowercase English letters, digits and `_`
  ([Bot settings](Bot-Settings.md#service-usernames)); a name a buyer types is made lower case (`Amir` is `amir`). A name
  the panel refuses as taken makes the shop try its next name.
- A user is found by its exact name. Should the panel show two users by one name, or not narrow its list to the name
  asked, that action fails saying so — the server is not marked down for it. Its users are read oldest first, to the
  count the panel gives.
- «تغییر لینک» revokes the user's access key: a new subscription link, and the earlier one stops working. Its configs
  carry the user's server key, which no revoke renews, so on a server whose «تحویل سرویس» hands configs («کانفیگ» or
  «لینک اشتراک و کانفیگ») «تغییر لینک» is not offered.
- The link is the panel's own — made whole with the panel's address when Guard gives only its path —, or «آدرس اشتراک»
  in front of the user's access key.
- A service's used traffic is Guard's total for the user less what its traffic resets wiped. A user counts as online
  when Guard saw it in the last two minutes.
- **Configs** are the subscription's links as the admin API gives them, only those carrying its key, of any protocol —
  the key found in the link, in a VMess config's settings, or as a Shadowsocks password —: an owner's statistic configs,
  notices on an address no one connects to, are left out. A Guard without that route gives none: a sale on a server
  delivering configs fails there, and the configs inside a link are not available, until Guard is updated.
- **Guard's own clean-up of ended subscriptions** — «اتوماسیون‌ها» (*Automations*) › «حذف خودکار منقضی‌ها» / «حذف خودکار
  محدودشده‌ها» (*Auto Delete Expired* / *Auto Delete Limited*), set for each admin's own subscriptions — would delete
  the shop's ended services before the shop's renewal window and its own removal of ended services: turn them off for
  the admin the shop uses, or set more days than the shop keeps an ended service. «فعال‌سازی خودکار کاربران در انتظار»
  (*Auto Activate On Hold*) starts a service still waiting for its first connection after the days set there.
- **Keep the server on the same admin**: a seller sees only its own users, so changing the key or sign-in to another
  seller's (or from the owner's to a seller's) makes the next sync count the services made under the first as deleted.
- There is no status card of CPU, RAM and disk: Guard reports none.

### Zagros

**Zagros** (1.1.6 and later, ZagrosGM's — Marzban's fork that runs other cores beside Xray: sing-box, WireGuard,
OpenVPN, SoftEther, SSH and more, one user on any of them under one quota, one term and one link):

- **An admin's username and password, the one way in**: Zagros's API has no keys. The shop trades them for a token —
  a day long unless the panel's «Security» settings say otherwise — and keeps it across requests, encrypted, for this
  server, its address, its way there and that login, until shortly before it ends: it signs in again only then, or when
  the panel refuses the token (a password changed, say). Zagros tells its admins of every sign-in: to hear none of the
  shop's, put the shop's host's IP in `LOGIN_NOTIFY_WHITE_LIST`, in the panel's `.env` file, as the card's note says. A
  failed sign-in is reported all the same, with the password that was sent; `NOTIFY_LOGIN=false` silences every report.
- **Give a sudo admin** where you can: it sees every user of the panel. Another admin sees only the users it made: its
  server is never read whole — the sync asks for its services one at a time —, and another admin's user is refused with
  a hint to sign in as a sudo admin. Such an admin needs «کاربران» (*users*) at «مشاهده + ویرایش» (*edit*) in its
  permissions, on the panel's «مدیران» (*Admins*) page: «تست اتصال» refuses one that may only view them. A name another
  user holds is taken, whoever made that user: a sale gives way to the next name.
- **A limit set on the admin is the server's too**: Zagros may cap an admin's users, the traffic of them all together or
  each user's longest term, or have it make users from its templates alone. A sale past such a limit fails, saying
  which limit and where to raise it. An admin with a cap on its users' traffic together makes no unlimited service; one
  held to templates is refused by «تست اتصال», since the shop sends no template; and one whose own account ended is
  refused its sign-in, said so. Two limits are no refusal of the panel's. An admin whose account has an end may have
  its users' ends cut to that day, without a word: a sale the panel made shorter than its plan is taken back and fails,
  saying where to look, and a renewal cut so is reported as failed after the change, for you to look at the service on
  the panel. And once an admin's users have used the traffic it may consume, the panel switches every one of them off,
  and back on when the cap is raised or removed.
- **Its inbounds are those of every core it runs**, as the panel's own picker lists them for that admin: Xray's by tag,
  with protocol, port, transport and security; another core's with its protocol, named with its core («hy2-main
  (sing-box)», «WireGuard»). An admin the panel lets give only some inbounds is shown those alone. A service gets
  exactly its plan's inbounds: on Xray as on Marzban — a proxy of each protocol they speak, the panel making their ids
  and passwords, and an inbound added to the panel later, of a protocol the service has, reaching it too —; on the
  other cores, a grant for each. The panel's own default for users a bot makes (every inbound of every other core, its
  *API defaults*) is never applied: the shop always says which. An inbound the panel no longer has, or a core switched
  off, is refused before anything is sent, saying to read the inbounds again. An Xray inbound made in the panel's
  studio is listed once the running config has it.
- **A term counts from the sale, never from the first connection.** Zagros has Marzban's *on hold*, but gives a user
  on hold nothing to connect with: its subscription lists no config to an app, and its accounts on the other cores stay
  switched off — so a term that waited for a connection would wait for ever. A service's time therefore counts from
  the moment it is made or renewed, whatever its inbounds, and it shows its end at once. A user you made on the panel
  yourself to wait is read as waiting, and its term starts at the shop's next change of it.
- A service made switched off is made, then switched off — taken back when the panel refuses that. The comment, naming
  the customer's Telegram id, is the user's note (500 characters at most). An update and a switch read the user first
  and send back a *next plan* set on the panel; a traffic reset is the panel's own, and drops that plan as the panel
  means it to. A service switched back on is judged by the panel at once — limited or expired when its traffic or time
  is over —; one with both left is switched on with nothing else sent, so a limit you set on the admin since neither
  shortens it nor refuses it.
- **What a service reaches is left as it is**: a change never sends its Xray inbounds, and the panel keeps them. Its
  grants on the other cores are sent back, just as they were read, only when a change makes the service active again —
  renewed after its time or traffic ran out, switched back on, or its traffic reset. Left out there, Zagros switches
  those accounts on without their settings: a sing-box account that stops that core taking any later change, and a
  WireGuard one with keys the customer's file does not have. An inbound the panel no longer lets this admin give refuses
  such a change, saying which list to look at. While one of those cores is switched off, or will not take the account,
  the panel stops halfway, the service shown active and not connecting on Xray: the shop then sends the change once more
  without the grants, and logs it. The service works on its Xray inbounds, where it has any, and on the cores that are
  on: a core the panel does not list as running is sent last, so the others' accounts are written first. The account on
  the core that is off comes back without its settings, as above — and so may others when a core that is on fails —, so
  once every core works again, save the user once in the panel's dashboard, which writes them whole. Should the second
  try fail too, the shop may show the change as done while Xray was not told: the log names the user, and switching the
  service off and on once the panel answers puts it right.
- **A waiting term left on a user is overwritten**, as on Marzban: Zagros's API cannot clear a user's on-hold
  duration, so the shop's first update of a user that had one overwrites it with one the panel reads as none.
- **The quota is once a term**: every update sets the user's traffic reset to none, so a user taken over from the panel
  with a reset of its own loses it at the shop's first update.
- **The panel's own clean-up of ended users** (`USERS_AUTODELETE_DAYS`) never deletes the users the shop makes.
- **The plan's devices are held by the limit you choose**, «محدودیت تعداد کاربر» on the server's form; «کاربر اضافه» is
  sold on it whichever it is:
  - «محدودیت IP», the default: the addresses a service may connect from at once, across every core and node. Past it
    Zagros blocks the newest address for a while (15 minutes unless its «Security» settings say otherwise) and leaves
    the service on. It holds whatever the customer connects with; but a customer who moves from Wi-Fi to mobile data
    comes from a new address, which may be blocked, and several devices behind one address count as one.
  - «محدودیت دستگاه (HWID)»: the devices enrolled to read the service's subscription link (Zagros's *device limit*). It
    counts real devices, each enrolled the first time its app reads the link; one too many is refused the link. An app
    that sends no device id is refused too, and so is a browser: the link's page does not open.
  - «هر دو»: both, each with the plan's devices.
- **The device limit is asked at the subscription link alone.** A config a customer holds on its own connects from any
  number of devices. So choose it only where «تحویل سرویس» is «لینک اشتراک», and switch «کانفیگ‌های داخل لینک» off there
  (it is on by default, and hands the same configs one by one): on «کانفیگ» it limits nothing.
- **An enrolled device keeps its place**: neither «تغییر لینک», a renewal nor a traffic reset clears it, and a smaller
  limit keeps the devices enrolled first. A customer who changes phones needs the old one removed on the panel (the
  user's devices there); the shop does not do it.
- **Both limits are the shop's to write**: every sale and every change of a service writes the two, the one not chosen
  as none. A service's devices are read from the chosen limit, or from the other where only that is set (with «هر دو»,
  the smaller of two that differ): so a service sold before you change the choice, or one made on the panel and claimed
  or imported, keeps its device count, and the shop's next change of it (a renewal, an extra, the claim itself) moves it
  to the limit you chose. Switching a service off and on, or a traffic reset, does not.
- A client's name is 3 to 32 English letters, digits and `_` ([Bot settings](Bot-Settings.md#service-usernames)).
- «تغییر لینک» revokes the link (Zagros's *revoke_sub*): a new link, new Xray credentials, and new keys on every other
  core that renews its own — one that cannot, or fails to just then, keeps the account it had. Should the panel's
  answer be lost, the shop cannot say whether the old link still opens — it could ask Zagros whose a link is only by
  opening it as the customer's app would —: the service keeps the link the panel has now, and the change is told as
  unsure.
- The link is the user's subscription link as the panel's «Subscriptions» page shapes it — its domain, port and path;
  on the panel's own address when Zagros gives only its path —, or «آدرس اشتراک» in front of its token. Every answer
  carries a freshly signed link, so a service's kept link changes with each sync — every one keeps working until the
  link is revoked. A panel whose owner set the link to open Zagros's own app with a sign-in, rather than to list
  configs, gives a link without configs: that is the panel's choice, and the shop cannot see it.
- **Configs are the Xray configs alone**: the user's own links, one per Xray inbound and host it reaches — never read
  through the subscription route, which would record the shop as the customer's app. What another core gives — a
  sing-box link, a WireGuard or OpenVPN file, an SSH login — is in the subscription only. So a server that sells an
  inbound of another core should hand over the link («لینک اشتراک» or «لینک اشتراک و کانفیگ»): on «کانفیگ» alone a
  service with no Xray inbound has nothing to show.
- **A link a customer claims** ([Services added by their link](Service-Claims.md)) is one of the service's Xray
  configs, matched by its id or password. A subscription link claims nothing here: the shop could ask Zagros whose a
  link is only by opening it, as the customer's app would.
- Its status shows the panel host's CPU and RAM and the built-in Xray's state and version — no disk or uptime, and
  nothing of the other cores. A user counts as online when Zagros saw it on any core in the last 90 seconds.
- The sync reads a sudo admin's users 250 at a time; a panel of more than 50,000 is asked service by service instead.
- **An error of Zagros's own** (an answer of 500 or more) to a change counts as no clear answer: a core that will not
  take a new user's account is answered so after the panel made the user, which it takes back when it can — the shop
  asks the panel before doing anything again.
- **Add a Zagros panel as «Zagros»**, not as «Marzban». It answers Marzban's API, so «تست اتصال» lets it through there,
  and a server's type cannot be changed once it is saved; but under «Marzban» a term from the first connection would
  never start — Zagros gives a user that waits nothing to connect with —, and each user would also get the panel's
  default inbounds on its other cores.

### F-UI

**F-UI** (1.6.10.5 and later, rahaanet2025's panel: S-UI with mieru, TrustTunnel, a Telegram proxy, Sudoku and two DNS
tunnels):

- **Everything said of S-UI above holds for F-UI too**: the API token (32 letters and digits, with an expiry of 0) or an
  admin's username and password, the address with the web base path (`/app` unless it was set otherwise), the secret
  tail on every client's name, whole days from the first connection, no device limit, links and configs, claims, «تغییر
  لینک» and the traffic reset. What follows is what differs.
- «تست اتصال» tells the two apart: a plain S-UI is refused under «F-UI», with a word to add it as «S-UI». It also holds
  the panel to 1.6.10.5. Install F-UI's latest release: its releases are sometimes built over under the same number, so
  the number alone does not say that a panel is up to date.
- **Do not add an F-UI as «S-UI»**: that connector does not refuse it, and a server's type cannot be changed once it is
  saved. Yet the clients it makes have no login for mieru, TrustTunnel and the Telegram proxy — they connect to none of
  them until the panel's next start gives them one —, «تغییر لینک» leaves its
  Telegram proxy's old link working, and the inbounds with one key for everyone (below) are offered for sale.
- **Its inbounds** are S-UI's and those of mieru, TrustTunnel and MTProto (the Telegram proxy): each client has a login
  of its own on them, and its traffic is counted. A client that has none — one made before the panel was an F-UI's, say
  — is given one by the shop's next change of it.
- **Sudoku, CottenDNS and Soar inbounds are not offered for sale.** One key opens such an inbound for everyone: the
  panel counts nobody's traffic there, and cannot cut off a client whose service ended, was switched off or was deleted.
  You may still put a client on one by hand in the panel; the shop leaves it there, and hands over its CottenDNS and
  Soar links with the client's other configs (Sudoku has no link: it is in the panel's JSON subscription alone).
- **Not every app opens what F-UI adds.** Look at what your customers use before you sell it:
  - Hiddify gets mieru and TrustTunnel from the subscription link, and the protocols' own apps open their links: the
    mieru app `mierus://`, the TrustTunnel apps `tt://` (Hiddify does not read that one);
  - apps that ask for a Clash subscription get neither mieru, TrustTunnel nor MTProto: a plan of those alone is empty
    there;
  - the official sing-box apps are sent mieru and TrustTunnel though sing-box knows neither, and may refuse the whole
    profile for it, its VLESS part too (read in the panel's code, not tried). Where customers use them, do not put these
    inbounds in one plan with others.
- **The Telegram proxy's link is not in the subscription apps read.** The customer finds it on the page F-UI shows when
  the subscription link is opened in a browser, with its QR code. A server that delivers configs gives it as
  `tg://proxy?…`, which opens in Telegram itself. A plan on MTProto alone should be delivered so, or told to open the
  link in a browser: an app given that link finds nothing in it.
- **A sale restarts some inbounds, and cuts off everyone on them.** F-UI changes the users of VLESS, VMess, Trojan,
  TUIC, Hysteria, Hysteria2, AnyTLS, Snell and Shadowsocks inbounds in place (Snell and Shadowsocks but for the last
  user leaving). A mieru, TrustTunnel or MTProto inbound, and as in S-UI a mixed, socks, http, naive or shadowtls one,
  is restarted instead: at every sale, switch on or off, new link and delete of a client on it, and when a client's
  traffic or time runs out. A TrustTunnel one waits up to about five seconds for what is under way before it drops
  everyone, and the shop's change waits with it: up to a few seconds. Leave the server's «تایم‌اوت اتصال» at 30 seconds.
- **A mixed, socks or http inbound may be left open to anyone.** By the panel's code, when the last enabled client on
  one ends, the inbound is started again with no users, and sing-box then asks for no login at all: an open proxy. Do
  not sell these three on their own; keep a client of your own, without an end, on each.
- **A client's own Iran routing** (*Iranian sites* on the client's page in the panel) stays as you set it through every
  change of the shop's. For a client that has one, «تغییر لینک» and a delete restart the panel's whole core, for a few
  seconds.
- «افزودن سرویس با لینک» takes the subscription link in any form the client's page gives it (with `?iran=…` or
  `?format=…`), or a VLESS, VMess, Trojan, Shadowsocks, Hysteria2 or TUIC config; not a mieru, TrustTunnel or
  Telegram-proxy link.

### W-UI

**W-UI** (3.3.0 and later, AbolfazlTafakori's — a panel that sells access to tunnels: WireGuard, AmneziaWG, OpenVPN,
L2TP, PPTP, IKEv2, OpenConnect, Xray's protocols and sing-box's, on its own server and its nodes):

- **The address carries the panel's secret path**: `https://vpn.example.com:2053/k3x9`, as the panel opens, without a
  page's name. A panel whose owner has a port of their own takes the owner's token on that port alone.
- **An API token, the one way in.** The owner's (`wui_…`) is made in the panel under *Settings › Authentication › API
  Token*, shown once, and reaches every customer and tunnel. An admin's or a reseller's (`wuo_…`, an *operator's*) is
  issued by the owner or their admin; it sees its own customers and the tunnels given to it, and lasts 90 days unless
  its maker says otherwise (0: for good). No token is read-only. An admin must have the *Customers* page.
- **Keep the server on the same token holder**: an admin or a reseller sees only its own customers, so changing the
  owner's token to one of theirs, or one operator's to another's, makes the next sync count the other services as
  deleted, for good. So does handing a customer of the shop's to another operator on the panel (*Move to operator*). A
  new token of the same holder changes nothing.
- **A limit set on an operator is the server's too**: users, traffic, the account's own term, and the *Sales rules* (the
  longest term and the most traffic of one sale; with one, no unlimited plan of that kind). A sale past one fails,
  saying which. An operator with a user ceiling makes no customer without a number of users: give the plan 1 or more.
  While an operator is paused — switched off, its term over, its traffic used, or its admin paused — every customer of
  its is off, and the server is out of use.
- **Where an operator's users are counted as *Units spent*, a renewal may cost twice**: once for the traffic reset and
  once for the new term, which W-UI counts as two extensions. A new link costs too, more than once — the customer's
  link and each user's own, or its new files, are changes of their own —, unless the owner lets the operator off it.
  *Seats at once* costs nothing.
- **Its inbounds are the panel's tunnels** (*Interfaces*), each by name, with its node where it is on one; a plan may
  give several, under one traffic, one term and one link. A tunnel switched off, or ended by its own traffic or date,
  is shown off. An inbound of a 3x-ui node that takes no W-UI customers is not listed.
- **Names are not unique on W-UI**, and the shop finds a customer by its name. It never makes a second by a name that is
  there — of two sales of one name at the same moment, the customer made first keeps it and the other gets the next
  name —; but do not rename a customer it made, nor make another with the same name by hand: the shop then changes
  neither and says so. A name is up to 64 English letters, digits and `_ - . @`.
- **A term from the first connection waits on the panel** (*On hold*), in whole days, rounded up: an hour's test is a
  day. The customer can connect meanwhile. W-UI lets a customer wait once: after the first connection a renewal's
  term counts from the renewal, to the same whole days. Deadlines are kept to the second.
- **The plan's devices are the customer's *Users***, 50 at most: one file for each on every tunnel, each file for one
  device at a time; «کاربر اضافه» is sold on it. The panel holds a device too many off for two minutes. Raising the
  number adds files; lowering it removes the newest; the shop sends it only when it changes, so files you added by hand
  stay. **On the panel's own Xray, sing-box and MASQUE tunnels** the number of files is held to, but by W-UI's code one
  link used on several devices at once is not cut off. 0 is one file without a limit.
- **Switch the subscription service on** (*Settings › Subscription*): it is off on a new panel, and without it there is
  no link to deliver. Set its *Listen Domain* or *Reverse Proxy URI* too: without either W-UI writes the address the
  shop reaches it at. It writes `http://` there even on a panel served over HTTPS; for the panel's own address the shop
  puts that right, any other address is given as the panel says it.
- **Configs handed over by themselves are WireGuard's and Xray's alone**: a WireGuard file as a `wireguard://` link,
  which proxy apps take and the official WireGuard app does not. AmneziaWG, OpenVPN, L2TP, PPTP, IKEv2, OpenConnect and
  sing-box's protocols have no link there; their files and logins are on the subscription link's page. A server
  that sells them must deliver the link.
- **A tunnel on a 3x-ui or Pasarguard node needs «تحویل سرویس» on the link**: W-UI learns such a file's config from the
  node at its next round, some 20 seconds after the sale (longer while the node does not answer). A sale that must hand
  over the configs finds none, or, where the plan has a WireGuard tunnel too, that one alone.
- «تغییر لینک» gives a new link, new WireGuard keys and new passwords in one change, then renews the link each user of
  the plan may have of its own. W-UI has no new keys for Xray, sing-box and MASQUE files, and on IKEv2 it changes the
  password but not the certificate a device may sign in with instead; so on a service with such a file the shop makes
  each user a new file on every tunnel — a new username and certificate on IKEv2 — and deletes the old — as many users
  as the plan has: on such a service, files you added by hand beyond them go. Should any step's answer be lost, or the
  panel be too slow to finish, the change is told as unsure and the new link is kept: do it again, as an old config may
  still work. It is refused, with nothing changed, where a file is on a tunnel the owner took back from the operator
  whose token this is, or on a node's inbound that is gone or takes no customers: the owner gives the tunnel back
  (*Admins* or *Resellers* › *Access* › *Servers*), or takes it off the customer (*Clients*, *Servers this customer can
  use*).
- **A customer W-UI brought in from a 3x-ui or Pasarguard node** (*import users*) is held there by switching alone: W-UI
  takes its limits off on the node, and never renews or removes it there. So «تغییر لینک» is refused for it, saying to
  change its key on the node; and a delete takes two steps: the first switches it off and tells the change as unsure,
  one asked again deletes it, and only while the node is online and switched on in the panel, long enough after the
  switch-off to have heard of it. If the node was down, wait at least one minute after it is back before you delete
  again: the panel does not say when it last told a node anything. With an operator's token, which is not allowed to see
  the nodes, the shop can only wait a minute: see for yourself that the node is online. Deleted too early, its config
  works on the node without a limit, for good.
- «افزودن سرویس با لینک» takes the customer's subscription link, not a config, nor the link of one user of several — nor
  one whose *Subscription ID* you typed as the customer's own name: anyone who knows the name could send it.
- The comment is the customer's note (512 characters), and the Telegram id is written on it: with W-UI's own bot on,
  that customer can ask the bot for its links. The panel's traffic renewal (*Renews*) is set to never by the shop's
  first change.
- A speed limit, groups and tunnels you set on a customer by hand are left as they are.
- The host's statistics are shown with the owner's token only.

### VPN-UI

**VPN-UI** (1.9.3 and later, Sir-MmD's — a descendant of 3x-ui that adds WireGuard, AmneziaWG, OpenVPN, OpenConnect,
L2TP, PPTP, IKEv2, SSTP, GRE, SSH and MTProto beside Xray's protocols, one account on inbounds of any of them under one
quota, one end and one subscription link). A plain 3x-ui panel wants the 3X-UI connector: «تست اتصال» refuses it here,
and a VPN-UI panel there.

- **The address is the panel's with its base path**, `https://host:2083/aX9k2m`, without the `/panel` or `/login` of its
  pages. When the panel's settings name a *Listen Domain*, give the address with that domain: the panel refuses any
  other.
- **A super admin's username and password, the one way in**: VPN-UI has no API tokens. An ordinary admin and a reseller
  are refused by «تست اتصال». The panel leaves every account such an admin has no claim to out of its answers, saying
  nothing, and the shop would take those services for deleted; so each time an account is missing, the shop asks the
  panel whether its sign-in is still a super admin's before it believes it. A super admin can do anything on the panel:
  make one for the shop alone. With two-factor login on, give its TOTP secret too («کلید TOTP»), as for 3X-UI.
- **The shop stays signed in**: it keeps the session across requests, encrypted, and signs in again only when the panel
  no longer knows it. The panel's Telegram bot, when it is on, reports each sign-in.
- **Switch the panel's subscription server on** (its *Subscription* settings): on a new panel it is off, and a server
  without it sells nothing. Give it a domain there: without one, links are made with the host the shop reaches the
  panel by. «آدرس اشتراک» replaces whatever comes before the subscription id.
- **Its customers get the subscription link, never configs apart.** The panel has no way for the shop to read an
  account's configs, so a server saved with «کانفیگ» or «لینک اشتراک و کانفیگ» as its «تحویل سرویس» is refused. Opened
  in a browser, the link shows the usage, the configs, the OpenVPN and WireGuard files to download, and the username and
  password of the other VPN protocols (the username is the service's name).
- **Its inbounds are those of every protocol**, by name, protocol and port, and a plan may give several together. Xray's
  own WireGuard inbounds are left out: the panel's subscription gives nothing for them (its *WireGuard* and *AmneziaWG*
  inbounds are listed). The panel does not take an account on two L2TP inbounds, two PPTP or two IKEv2, nor a second
  account on an IKEv2 inbound with a shared key: such a sale fails, saying which.
- **An inbound with no room fails the sale**: the VPN inbounds but SSH and MTProto have a pool of addresses; one that is
  full fails the sale before an account is left on it. The panel says nothing when it could not make a new account: it
  leaves the client on one inbound, in no list of accounts and with no limit. The shop reads the account back, and takes
  such a client off again: the sale fails.
- **A term may wait for the first connection**: the panel keeps it, the account works meanwhile, and its first
  connection, on any protocol, starts the clock — before any traffic is counted.
- **The plan's devices are written to both of an account's limits**, and «کاربر اضافه» is sold. The panel holds a
  service to them unevenly:
  - its *IP limit*, for Xray's protocols: the addresses it may connect from at once. Whether a new one past it is
    refused or takes the oldest one's place is the inbound's choice.
  - its device limit, for OpenVPN, OpenConnect, L2TP, PPTP, SSTP, SSH, MTProto and IKEv2 with a username and password.
    It only lowers the inbound's own *User Limit*: with a *User Limit* of 1, a plan of three devices gives one. Set it
    to your largest plan's. A *User Limit* of 0 is 16 devices, not endless, on the protocols with an address pool.
  - **Each is counted on its own**, Xray's addresses together and every VPN inbound by itself: a plan of two devices on
    VLESS and OpenVPN lets two connect on each, four in all.
  - WireGuard, AmneziaWG, GRE, and IKEv2 with a shared key or a certificate hold a service to neither: there the
    inbound's *User Limit* (0 is 64 on WireGuard) says how many devices each account may have, whatever its plan, and
    «کاربر اضافه» gives its buyer nothing.
  - A plan without a limit on devices takes the inbound's own *User Limit*, 64 at most. The panel's speed limits are
    left as they are.
- **An inbound's traffic multiplier bills more, or less, than the real bytes**: the panel takes the multiplied traffic
  off the service's quota, and it is what the shop shows and what a «پرداخت به ازای مصرف» plan charges for.
- **What restarts Xray**, so that everyone on that server reconnects:
  - making or changing an account that has a VPN protocol: the panel does it by itself;
  - switching off a service that is on several Xray inbounds, or on one with a password you made with a `/` in it: the
    panel takes a customer out of its running Xray on one inbound alone, so the shop restarts it;
  - deleting a service that is switched off and has an Xray inbound, each one deleted: several deleted are several
    restarts.

  That restart also starts an Xray you had stopped on purpose. When the panel refuses it or cannot be reached for it,
  the switch or the delete was not made, and the shop says so: a service that was being switched off is put back on, on
  the panel too, and is asked again — by you, or by the shop itself for a «پرداخت به ازای مصرف» service. When even that
  cannot be written, the shop tries the restart once more; if it fails again, the panel shows the service off while its
  customer may still be connected, and the shop does not ask again by itself. When the panel gives no answer to the
  restart, the service is recorded as switched off, but its customer may still be connected. In both, and whenever the
  server's log in the shop shows a failed Xray restart, restart Xray on the panel.

  Changing a service that is switched off — its traffic, its end, its owner — restarts nothing, but where it has a VPN
  protocol. A service on Xray's protocols alone is made, renewed and switched on without it, and switched off too when
  it is on one Xray inbound and its password has no `/` in it. A «پرداخت به ازای مصرف» plan is switched off and on
  often: sell it on one Xray inbound.
- **An account you switched off on one inbound** (its switch in the panel's list of an inbound's clients) stays off
  there, and on elsewhere, whatever the shop changes. The panel may leave it connected on that inbound until Xray
  restarts.
- **Two changes at the same instant can lose one.** The panel does not make one change to an inbound wait for another:
  if you edit an inbound or its clients on the panel just as the shop sells or renews on it, one of the two may be gone.
  When a service is not on the panel as the shop has it, look there first.
- **A renewal's traffic reset** sets the account's counters to zero and switches it on when the panel had switched it
  off for its traffic; one you switched off by hand stays off. The panel's own reset button would switch it on and
  restart Xray and every VPN service. The usage *per inbound* on the panel's pages is not cleared by it, only the
  account's.
- **The panel's own renewal of an account** (its *reset* days) is dropped at the shop's first change of it: it would
  give the customer the traffic, and more time, again for nothing.
- **«تغییر لینک» renews** the subscription id, the ids and passwords, and the WireGuard and AmneziaWG keys, on every
  inbound of the account. The username stays, and GRE has nothing to renew.
- **An account deleted while connected through a VPN protocol** is switched off there first, which ends its connection.
  A delete that failed on one inbound is still made on the others, and says that it failed: try it again.
- **An account on no inbound** (*No inbounds* on the panel's *Clients* page) serves nothing: the shop reads and deletes
  it, and refuses to renew it, saying to choose an inbound for it there. One whose password you made with a `/` in it
  may be refused a renewal or a new link too, for the panel cannot be asked about it (it is switched off and deleted all
  the same): give it another password.
- **«افزودن سرویس با لینک»** takes the subscription link, or one of the account's Xray configs, but not a Shadowsocks
  one. A link is known by its subscription id, of 16 characters or more, which every id the panel makes has: 16 letters
  and digits, or a UUID for a client copied without one. An id you typed yourself that is shorter, or has anything but
  Latin letters, digits and `. _ ~ -` in it, is not found by its link; a config of the account still is.
- A name is 3 characters or more, of `A-Z a-z 0-9 _ . @ -`; the panel does not tell upper case from lower.
- An inbound's every account crosses the wire each time the shop changes one: on an inbound with many thousands, give
  the server a longer «تایم‌اوت اتصال».
- **On a slow panel a change may stop half way.** A service on many inbounds takes many requests, and the shop begins no
  more of them after seven times the server's «تایم‌اوت اتصال». A sale or a switch-on is then finished by one restart of
  Xray, and everyone on that server reconnects; a new link is said to be made in part: ask for it again. A delete that
  has begun is always made on every inbound.

### Marzneshin

**Marzneshin** (0.6.0 and later, marzneshin's: Marzban's fork whose users belong to *services*, each a set of inbounds
on any of the panel's nodes):

- **Install 0.6.5 or later.** The shop works with 0.6.0 on, but before 0.6.5 a node whose usage coefficient is a
  fraction (1.5, say) may make the panel answer an error for every user with traffic on it (seen in its code for
  SQLite): their services are neither read nor renewed until the panel is updated.
- **The panel's database must run on UTC** (MySQL, MariaDB). The panel looks for ended users by the database's clock and
  does everything else by UTC. With a database on Tehran's time, every service is cut 3.5 hours before its end, and one
  shorter than that — an hourly plan, a test account — within about half a minute of its start. What you see: the
  service is active in the shop and on the panel, and does not connect. Before a renewal or an extra (and after a
  traffic reset, or a service switched on) the shop switches such a user off and on by itself, which puts it back, and
  writes a warning naming the user and the clock in its log each time. If the panel stops answering in between, the
  order fails with nothing of it sent: «تلاش دوباره برای تحویل» switches the user on and delivers it. When it was a
  refund being taken back, trying again leaves the user off: the shop's log has an error naming the user; switch that
  service off and on in the shop.
- **One user with a wrong name can stop the panel from ending services.** Marzneshin takes letters, digits and `_` in a
  name. A user brought from Marzban with a `-`, a dot or an `@` makes it fail at its list of users, its dashboard's too;
  and once that user's time or traffic is over, the panel stops there each time it looks for ended users: other
  customers' services then go on past their end and quota, and terms that wait for a first connection do not start. «تست
  اتصال» refuses such a panel, saying so; correct that user's name in the panel's database and test again — deleting it
  on the panel's dashboard fails with the same error. With an admin that is not sudo the test sees that admin's users
  alone. On a server added already the sync goes on, service by service, and writes a warning in the shop's log.
- **Do not put a host without an inbound in a service you sell** (a *universal* host, or one bound to services only;
  from 0.7). Every customer gets it with the host's own fixed id or password: its traffic is not counted, and whoever
  saved that config keeps using it after the service ends, is switched off or is deleted, and after «تغییر لینک».
- **An admin's username and password, the one way in**: Marzneshin's API has no keys. The shop trades them for a token —
  a day long unless the panel's `JWT_ACCESS_TOKEN_EXPIRE_MINUTES` says otherwise — and keeps it across requests,
  encrypted, for this server, its address, its way there and that login, until shortly before it ends, or until the
  panel refuses it (a password changed, say). The panel does not tell its admins of the shop's sign-ins. An admin
  switched off on the panel is refused with a hint that says so.
- **Give a sudo admin** where you can: it sees every user of the panel. Another admin is taken too, if the panel lets it
  change users (*modify_users_access*; «تست اتصال» refuses one that may not), but it costs you: it sees only the users
  it made and the services given to it, its server is never read whole — the sync asks for its services one at a time —,
  and the panel gives it one and the same answer for a user that was deleted and for another admin's. So the shop never
  takes that answer for «gone»: a user you delete on the panel by hand stays a service in the shop, with an error at
  each read, until you delete it in the shop: the panel refuses that delete too, and the shop then offers «حذف فقط از
  فروشگاه».
- **The address** is the dashboard's without `/dashboard`. A panel older than 0.6.0 is refused: a renewal there leaves
  the user's old end or term behind. Marzneshin does not say its version, so the shop tells it by what its users carry;
  on a panel without any user it reads the panel's `/openapi.json`, and where a proxy hides that, «تست اتصال» asks you
  to make one user on the panel and test again.
- **Its inbounds are the panel's services**, each by its name with the number of its users; a plan may give several
  together. A service without an inbound is shown switched off. The panel itself drops a service it no longer has, or
  one the admin may not give, and makes the user without it, saying nothing; the shop compares, deletes such a user at
  once and fails the sale, saying to read the inbounds again. A renewal or any other change leaves a user's services as
  they are.
- **A term from the first connection is the panel's own** (*start on first use*): the customer connects while it waits,
  and it starts within about 30 seconds of the first traffic. Ends are kept to the second. On a user made elsewhere with
  an *activation deadline* — a day the term starts by itself —, the shop's next change that leaves its term waiting
  moves that day to the year 9999, which is what the panel then shows: its API cannot clear one, and an old one would
  start the new term at once.
- The quota is the panel's own, checked about every 30 seconds, traffic counted with each node's usage coefficient. A
  schedule that reset an adopted user's traffic is dropped at the shop's first renewal or change: the quota is once a
  term.
- **No limit of devices or IPs**: Marzneshin has none, so «کاربر اضافه» is not sold on it and a plan's number of devices
  is not enforced.
- A user's name is 3 to 32 lower-case letters, digits and `_`. The name `expired` is never used: the panel could not
  delete such a user.
- A service made switched off is made, then switched off — taken back when the panel refuses that. The comment, naming
  the customer's Telegram id, is the user's note (500 characters at most).
- «تغییر لینک» gives the user a new key: the old link and every config of the panel's inbounds stop working. A host
  without an inbound keeps its own (above). If the new configs fail on one node alone, that node may have missed the
  change and hold the old key: restart its marznode.
- **The link** is the panel's own — its `SUBSCRIPTION_URL_PREFIX`, or the prefix set on the user's admin —, on the
  panel's address when it gives only a path. «آدرس اشتراک» is the full prefix before the user's name, its `/sub`
  included (`https://sub.example.com/sub`): the name and the key follow it. A prefix with a `*` draws a new subdomain at
  each read, so a service's kept link changes with each sync; every one works.
- **Configs** («تحویل سرویس» on «کانفیگ», and «کانفیگ‌های داخل لینک») are read from the panel's `/sub` path, on the
  panel's address whatever «آدرس اشتراک» says; the panel's API has them nowhere else, and this read leaves no mark on
  the user. If a proxy in front of the panel lets only the dashboard and `/api` through, open `/sub` there too:
  otherwise customers see no configs, though sales go on. A host reached through others (*chain*) has no config of its
  own there.
- **A link a customer claims** ([Services added by their link](Service-Claims.md)) is the service's subscription link or
  one of its configs. A config of a host with a fixed id or password is everyone's, and claims nothing.
- It shows no CPU, RAM or version: the panel reports none. A user counts as online when it had traffic in the last
  minute.
- The sync reads a sudo admin's users 100 at a time (the most the panel gives); a panel of more than 50,000 is asked
  service by service instead.

### Eylandoo

**Eylandoo** (the panel its maker calls EylanPanel, and OVPN Manager before: OpenVPN, L2TP, Cisco, WireGuard and
sing-box on a main server and its nodes, one subscription link per user; its API as documented on 23 August 2026 and
later):

- **Try it closely before you sell.** The panel is closed: this connector was written from its API reference and its
  maker's open-source bot. Connect one test service with every protocol and watch its time start, its traffic, its end
  and its device limit on the panel; renew it, switch it off and delete it.
- **What to enter**: the panel's address alone — host and port, `https://panel.example.com:5000` —, without the path you
  sign in at, and an API key from the panel's «API Keys». A key is the one way in. «تست اتصال» refuses a panel too old
  to say what a key may give. Where the key has a user, it reads the first one as a sale would and refuses a panel whose
  answer no longer says its limits, its term or its link. It cannot tell whether the key may write: the panel documents
  no rights of a key.
- **Give the main admin's key** where you can. A reseller's key works too: it sees its own users only, and its limits
  (users, traffic, end, protocols, servers) are the server's. Make that reseller a *standard* one. With one on *credit*,
  sales are refused once the credit is out, and the shop cannot warn you: the panel does not tell a key its credit.
- **Never replace the key with another account's while the server has services.** The panel answers of a user the new
  key may not see as of one that is gone, so the next sync would mark those services deleted, for good. A new key of the
  same account is fine.
- **Its inbounds are what a user is let into**: OpenVPN, L2TP and Cisco, one each, then every WireGuard instance and
  every sing-box inbound the key may give. OpenVPN, L2TP and Cisco are always listed, because the panel does not say
  which it runs: tick for sale only those installed on it. A service gets exactly its plan's; the rest are switched off
  by name. Renaming one on the panel changes nothing; an inbound deleted there is refused before a sale, saying to read
  the inbounds again. A change of a service leaves its inbounds as they are.
- **Every node the key may give**: a service is made on all of them. A node you add later does not reach services made
  before it; add it to them on the panel.
- **Deliver the link.** The subscription link's page has every protocol: files, logins, QR codes. «کانفیگ» gives
  sing-box share links alone, so a server that sells OpenVPN, L2TP, Cisco or WireGuard must deliver the link. The L2TP
  and Cisco passwords are made by the panel, and the shop does not show them.
- **Services end at midnight.** The panel keeps an end as a date. The shop sends the first midnight at or after the end
  bought, on the clock you choose in «ساعت سرور پنل» (Tehran unless you change it): never less than was paid for, up to
  a day more. Many servers abroad run on UTC: choose what the panel's own server uses. Should the panel let a user work
  through the date itself, which its reference does not say, that is a day more again. A term from the first connection
  is whole days, rounded up, so an hourly plan or a three-hour test gets a full day.
- **See that a connection starts the term, for each protocol.** The reference does not say which connections count as
  the first. Connect a test service once by each protocol you sell and look at the panel: if a WireGuard or sing-box
  connection did not start the term, a service used that way alone would never end, and the shop could not see it.
- **Devices are counted for each protocol apart.** A one-device plan with five protocols may allow five devices at once,
  and nothing documented shows that WireGuard is held to the limit at all: give a plan with a device limit few
  protocols.
- **A «تعداد کاربر» above 99 is no limit here.** The panel has no word for "no limit": a plan without one, and one of 100
  or more, are both made with 100, and 100 or more on the panel is read as no limit. So a plan of 150 devices sold on
  this server has no device limit, and a service past 99 is sold no more «کاربر اضافه».
- **A sing-box device stays registered.** The panel records each device that reads the link, up to the plan's devices,
  and keeps it. A customer who changes phone may be locked out until you remove the old one on the panel, in that user's
  list of devices (HWID); «حذف همه» there removes them all. The shop has no button for it.
- **Traffic** goes as whole GB, or MB rounded up to a hundredth, about 10 KB more at most.
- **What the panel kept is checked after every write but a delete**, which is taken at the panel's word. A new service
  made with other traffic, end, devices or protocols than were sent is deleted again and the sale fails, saying where to
  look; a renewal kept otherwise, a traffic reset that left the traffic as it was, or a new link that is the old one is
  reported as failed after the change. An update or a traffic reset can switch a user back on by itself: one you had
  switched off is switched off again. A service made to be off is made, then switched off, and taken back when the panel
  refuses that.
- A client's name is English letters, digits, `_` and `-` ([Bot settings](Bot-Settings.md#service-usernames)); the panel
  takes 80 of them, more than any name the shop makes.
- **A name already taken**: to a reseller's key the panel makes the user under another name without a refusal. The shop
  deletes that one and tries its next name. When the delete fails, the sale fails and the order's explanation, which
  only you see, names the stray user for you to delete.
- **After a service's time ran out**, a renewal waits for the next connection, as its traffic starts afresh. Days bought
  alone keep the traffic already used, and the panel can make such a user wait again only by emptying it: so those days
  start at once, to the midnight after their end.
- **A change that altered what it did not send** (a protocol, a WireGuard instance, a sing-box inbound or a node of the
  user) is reported as failed after the change, naming what changed.
- **Off on the panel**: for a service that is out of time or traffic, the panel may not say whether someone switched it
  off by hand as well. The shop reads it as off; a renewal or an extra switches it on, as on every panel.
- «تغییر لینک» gives a new subscription link, and the old one stops. Whether the secrets inside the configs change with
  it is not documented, so it is not offered on a server delivering configs: the old ones might go on working.
- **A service claimed by its link** is found by the username in the link, whatever its length, and only with the whole
  token beside it; one of its sing-box configs finds it too, unless the panel's user list leaves out the users' sing-box
  ids and passwords: the customer then hears that the link cannot be checked now, and their subscription link works. A
  link of an older panel, with its token after a question mark, is not found.
- **A sale or a renewal whose answer was lost** is found on the panel and not given twice, though the panel keeps the
  traffic a little rounded up.
- The panel reports no CPU, memory or version. If its user list does not say every user's limits, the sync asks for each
  service on its own.

### WGDashboard

**WGDashboard** (4.3.5 and later, the dashboard of the WireGuard tunnels of one server):

- **An API key, the one way in.** Keys are off on a new panel: at the bottom of its *Settings* page switch *API Keys* on
  and create one with *Never Expire* — the panel's own choice is a key that stops after 7 days. The address is the
  panel's, with its prefix if it has one (`https://vpn.example.com:10086`). The key opens the whole panel, past its
  password and two-factor code, and the panel writes it in plain text in its own log with every call: keep the panel
  behind HTTPS and its log to yourself.
- **Older versions are refused**: before 4.3.5 a panel that takes API keys could give a stranger an admin's session
  without the password.
- **Its inbounds are its configurations**, each named with what it speaks: «wg0 (WireGuard)», «Germany (wg1,
  WireGuard)». One that cannot be sold on is listed switched off, with the reason after its name, and the check refuses
  a panel only when none is left. A service is one peer in one of them, so a plan picks one, and the shop lets one at a
  time be marked «فروش», as on Rebecca. To sell two as two locations, add the panel twice ([one panel as two
  servers](#one-panel-as-two-servers)). The panel makes the peer's keys and picks its address; a configuration with no
  address left refuses the sale, saying so.
- **Customers get a file**: the peer's `.conf`, with its QR code while it is short enough ([configs that are
  files](#configs-that-are-files)). The panel has no subscription link, so «تحویل سرویس» is «کانفیگ» from the start, and
  a server set to the link cannot sell. A peer whose private key the panel does not have (made outside it) has no file
  to give, and a service that is switched off or ended has none until it runs again.
- **Check the address in the files**: *Settings › Peers Settings › Peer Remote Endpoint*. By default it is the address
  of the server's network card, which behind a NAT is a private one nobody outside reaches. Give the public address or a
  name, without a port. A configuration whose files would carry a private, loopback, link-local or carrier-NAT
  (`100.64.0.0/10`) address is not sold on, from the moment it is so. A name you type there is not checked: see
  for yourself that it leads to the server.
- **AmneziaWG is not sold on this panel**: such a configuration is listed switched off. The panel loses count of its
  peers as it reads them, drops the jobs that hold them to their limits, and may give a new peer an address already
  sold. Sell AmneziaWG through a panel whose connector does.
- **An MTU above 1460, or empty *Endpoint Allowed IPs***, as the default for peers, switches a configuration off too:
  the panel makes a peer with them and then refuses every change of it.
- **The panel holds the traffic and the end itself**, with *Schedule Jobs* the shop puts on the peer. It runs them every
  three minutes, so a service may go on a few minutes past its end or its traffic.
- **The shop writes what it sold in the peer's *Notes***, between brackets (`[shop:1 quota=… state=on]`), with the
  service's comment after it. The panel forgets a job once it ran, so this is where a service's traffic and end are
  kept: do not edit it. Your own words beside it stay until the shop next writes a comment. If it is broken, the
  service's usage cannot be read; renewing the service, or changing its traffic or time, writes it anew. Such a service
  can still be switched off. One whose record was wiped out is read by the jobs it has — without any, as unlimited —,
  and the log says at every sync how many peers have none, your own among them.
- **You may change a job** the shop made (more traffic, a later end) in the panel: the shop reads the new one. Jobs you
  add yourself that restrict the peer by total traffic or by date go at the service's next change; any other stays.
- **A configuration the panel does not list is not taken for a deleted one.** The panel lists one only once it could read
  its file, and says the same of one it could not read as of one you deleted. So while one is missing, its services stay
  as they were in the shop, however long and whatever you press: they cannot be read, renewed or deleted, and are read
  again once it is back. Nor does any other service of that server count as deleted meanwhile. A panel that lists none
  at all is out of reach, and you are told.
- **Do not delete a configuration that has services.** If you did, or renamed one, create an empty one with the old name
  in the panel and keep it (it may stay switched off): the next sync then counts the services the panel no longer has as
  deleted. A renamed one's services are found under its new name and go on as they are. After renaming one, also press
  «به‌روزرسانی از پنل» on the server's inbounds once, so that the shop knows the new name. You, the owner, can also delete
  a single service of the main shop in the shop alone, with «حذف فقط از فروشگاه» once its delete failed; an agent's
  customers' services, and «پرداخت به ازای مصرف» ones, need the empty configuration.
- **Lost limits are put back by the sync.** The panel drops a job for good once it could not find the peer more than ten
  times in all — a configuration that does not load for half an hour is enough —, and the peer then runs without a limit.
  A sync that meets one puts its jobs back from the record, those past their end or traffic first, and writes a warning
  with its name in the log; the panel then ends those that are over within three minutes. Until its limits are back, the
  service stays active in the shop and cannot be read: its customer is told that it could not be read just now, and may
  use more than was sold.
- **How soon that is**: at the next sync that reaches the panel, every 15 minutes unless you changed that; a panel that
  did not answer is left alone for 10 minutes first. A sync gives this ten seconds, so after a long outage of a large
  panel it takes several, and one whose repair fails is tried again at the next. Only a server with an active service is
  synced: on one without, a service that was off or over and that you let in in the panel runs without its limits until
  the server has an active service again. A customer who renews meanwhile keeps the renewed terms.
- **Now and then the panel shows a peer without its jobs** for a few seconds: you may then see the same warning and each
  job twice, and a later sync deletes the extra ones.
- **A job you delete, or give another action, is put back too**, on any service the shop sold: the shop cannot tell it
  from one the panel lost. To end or free a service, do it in the shop. A value you change in a job is respected.
- **The server's clock**: the panel ends a peer by its server's local time, which the shop measures. Where that clock
  may change for summer or winter time before a service ends, the service runs up to an hour longer, never less. That is
  so on a server set to UTC too, since the shop cannot tell it from one in London. A server whose clock is simply wrong
  ends services late, never early; the log warns of it, and the clock should be set right.
- **Usage on a MySQL dashboard may be off by some kilobytes**: the panel keeps its counters there in single precision.
- **A term counts from the sale**, never from the first connection. There is no device limit and no «تغییر لینک»: a peer
  is known by its key, and one file works well on one device at a time.
- **Do not let a service in with the panel's *Allow Access***: half an hour after it was switched off its jobs are gone,
  and it runs without a limit until the next sync puts them back. Switch it on, or renew it, in the shop.
- **A service that is off is let in for a few seconds** when the shop changes or deletes it: the panel changes no peer
  that is restricted. And any change of a peer switches its configuration on, if you had switched that off.
- **Names** are at most 15 Latin letters, digits and `_ = + . -`, as the WireGuard app on Android takes them. The panel
  lets two peers share a name: do not rename the shop's, nor give another the same.
- Every read lists a whole configuration, and the panel is slow at that with thousands of peers: spread them over
  several configurations, and raise «تایم‌اوت اتصال» if reads time out.
- «افزودن سرویس با لینک» finds no service here: a file is no link.

### wg-easy

**wg-easy** (15.2.0 and later, the small panel of one WireGuard server; each service is one client with its own key):

- **Buy one cheap plan yourself before customers do**: a server on it gives no free tests.
- **The admin's username and password, the one way in**: wg-easy has no API tokens. They go with every request, so put
  the panel on `https`. **Two-factor sign-in must be off** for that user (*Account* in the panel): wg-easy lets no
  program in with it, and answers a wrong password and a two-factor sign-in with the same words. A panel with
  `DISABLE_PASSWORD_AUTH` on cannot be connected.
- **Version**: Docker's `latest` tag of wg-easy still gives version 14, which has another API and no end dates; the shop
  says so and refuses it. Run the panel with the tag `15`.
- **No traffic limit, so sell plans of unlimited traffic only.** wg-easy holds a client to an end date and to nothing
  else; the shop refuses a plan with a traffic limit where you add the server to it, and offers no free tests, extra
  traffic or «سرویس دلخواه» there ([a server whose panel holds no traffic
  limit](#a-server-whose-panel-holds-no-traffic-limit)). «پرداخت به ازای مصرف» is not sold on it either: its count
  starts from zero each time a service is switched off.
- **The usage shown is the server's own count**: it starts from zero whenever the panel or its host restarts and
  whenever a service is switched off, and a service that is off or ended shows none. A renewal does not zero it.
- **The customer gets a file**, not a link: «تحویل سرویس» starts on «کانفیگ», and each service is handed over as a
  `.conf` file, with its QR code while it is short enough ([configs that are files](#configs-that-are-files)). On a
  panel that runs AmneziaWG (experimental in 15) the file needs the AmneziaWG app. The panel's one-time links are not
  used: they live five minutes.
- **One file is one device.** wg-easy limits no devices, but one file used on two at once disconnects both, over and
  over. Sell one service for each device.
- **Before the first sale, in the panel**: *Admin Panel › Config* has the host and port written into every file;
  changing them later breaks the files already given. *Admin Panel › Interface* has the network, room for 253 clients at
  first (one switched off or ended keeps its address until it is deleted): widen it before you sell, as a later change
  gives every client a new address and breaks its file.
- **Set the server's «ظرفیت»** (the server form's advanced settings) below that number: 253 on the panel's own network,
  less the clients you made by hand and room for ended services not yet deleted. The shop refuses a sale on a full
  network before it sends anything, but by then its customer has paid.
- **A service's time counts from the sale or the renewal**, never from the first connection. The panel switches an ended
  service off by itself within a minute, as long as its own changes reach WireGuard; a renewal switches it on again with
  the same file. Support cannot switch on a service that has ended before it is renewed.
- **No «تغییر لینک»**: the released versions do not renew a client's keys. To cut off a file that got around, delete the
  service and make a new one.
- **When a change does not reach WireGuard**: wg-easy writes each change down first and hands it to WireGuard after. One
  client with a wrong value in *Server Allowed IPs* (on the client's page) stops that for every client: put it right or
  switch that client off; the log of the panel's container says what is wrong. The shop does not count such a sale or
  renewal as done, does not show a service still connected as switched off, does not delete one before WireGuard has let
  it go, and names in its log the clients the panel and WireGuard disagree about. A switch-off, a delete or a move that
  failed so is undone in the panel too: the service runs on, and is not cut off once the panel works again; ask for it
  again then. Where the panel does not take that either, the shop's log names the client: look at its switch in the
  panel. One case the shop does not show: a service whose time ends meanwhile is ended in the shop by its date, while
  its customer may stay connected until the panel's next change that works.
- **Long AmneziaWG values**: *I1* to *I5* (and a long *Allowed IPs* list) go into every file, and may make it too long for
  a QR code, or too long to hand over ([configs that are files](#configs-that-are-files)). The server check refuses a
  panel whose defaults make files too long to hand over. Where the panel runs plain WireGuard, old *I1* to *I5* values
  do not matter, as long as the panel can tell the shop that it is plain WireGuard it runs (for that it must reach
  GitHub, or have `DISABLE_VERSION_CHECK=true`).
- **Names**: a client's name is its tunnel's in the WireGuard app, so 15 characters at most: the shop shortens the
  username and keeps the number. wg-easy lets two clients share a name, and the shop finds a client by its name. Do not
  rename a client the shop made, nor make another by the same name: the shop then says that it cannot tell the two
  apart.
- Everything else you set on a client in the panel (DNS, Allowed IPs, MTU, the firewall's addresses) stays through a
  renewal. The server's status shows no CPU or memory: the panel does not report them. Services cannot be added by their
  link here.

### X-Panel

**X-Panel** (3.9.7 and later, xpanel-cp's XPanel — a panel that sells SSH accounts, each a username and password with a
quota, an end and a number of connections):

- **Connect to a test service yourself before you sell**, and again after changing the server: the panel never says
  whether the Linux account was really made, or removed. It answers a success either way.
- **Its makers ended it.** The panel gets no more fixes, security ones included; the X-NET they point to is another
  product, which this connector does not speak to. Its API hands every user's password to whoever has the token: give
  the panel's `https` address where it has one, and set the token's allowed IP to the shop's host.
- **An API token, the one way in**: made in the panel's «تنظیمات» › *API*, with one allowed IP address or `0.0.0.0/0`
  for any. A wrong token and an address that is not allowed look the same to the shop, and «تست اتصال» names both. The
  address is the panel's with its port, without `/cp`.
- **«آدرس اتصال مشتری»**: the host customers connect to, a name or an IP without a port, where it is not the host of the
  panel's address. Blank: that host. It is what the `ssh://` links carry.
- **There is no subscription link**: a new server starts with «تحویل سرویس» on «نام کاربری و رمز»; «کانفیگ» is the other
  way. «کانفیگ» gives the links the panel's own page writes, `ssh://user:password@host:port/#user`, for the direct port,
  TLS and Dropbear — all three, whether or not the server runs that service: one whose port is closed does not connect.
  With the username and password alone, tell customers the host and port yourself (in «آموزش», say).
- **SSH accounts only**: the panel's sing-box users (VLESS, Hysteria2, TUIC …) are out of its API's reach. There are no
  inbounds: a server is sold whole. It says nothing of its host either: no CPU, memory or version.
- **A service ends at midnight.** The panel keeps a date without a time. The shop sends the first midnight in Tehran at
  or after the exact end, so a service ends up to a day late and never early; on a panel whose language is not Persian,
  which runs on UTC, 3.5 hours later still.
- **A term from the first connection is held by the panel**, in whole days: an hour is a day. **It starts only while the
  panel sees connections**: with its multi-user limit and its traffic count both off, such a term never starts, and so
  never ends; with only the multi-user limit off, it never starts for a customer who connects through Dropbear alone.
  Keep the multi-user limit on, as it is on a new panel. Its length is set as the service is made and never after: a
  renewal or extra time that gives a service still waiting another length starts its clock at once. On a panel on UTC, a
  customer who first connects in the last 3.5 hours of its day is shown an end up to 3.5 hours short of the term; the
  panel itself cuts no one off early.
- **The plan's devices are the panel's `multiuser`**, simultaneous connections: with one too many the panel ends all of
  that customer's sessions, within seconds. It does so only while the limit is on in the panel's settings, as it is on a
  new panel; the API does not say whether it is.
- **Usage is an estimate.** The panel samples traffic rather than counting it, so the numbers differ from what was used,
  and a «پرداخت به ازای مصرف» plan is billed on that estimate. With the panel's traffic count off, usage stays zero and
  no quota ends.
- **Every account the shop makes begins with `xp_`** («xp_amir_1»), whatever the pattern or a buyer's own name says. A
  service's name is a Linux account on your server, and the panel does not look whether the server has one by it: it
  would give your own login «ali» the buyer's password, and delete that login with its files when the service ends.
  **Make no account of your own that begins with `xp_`.** The rest is small letters, digits, `_` and `-`, 32 characters
  in all: a name a customer types has 29 at most, and may not hold «root», whose connections the panel does not count
  (the shop's pattern has it taken out: «groot» is sold as «xp_g_1»). A service moved here from another server gets a
  new name so. A user the panel has already keeps its name, and is read, renewed and claimed as it is — but for one with
  capitals, or named as one of the server's own accounts (`root`, `mysql`, `ubuntu` …), which the shop does not manage.
  One of them with «root» in its name is held to no number of devices.
- **«افزودن سرویس با لینک»** takes the service's `ssh://` link: its username names the user, and its password must be
  that user's.
- **Where Dropbear is installed on the server, a session open through it outlives every cut.** The panel ends the
  sessions of its own SSH, not Dropbear's: a customer connected that way stays connected after the traffic or the time
  is over, a switch-off, a delete or «تغییر لینک», until they disconnect; they cannot sign in again. Only the multi-user
  limit ends such sessions. The `ssh://` link of the Dropbear port is given all the same, as the panel gives it.
- **«تغییر لینک» is a new password**, and the open sessions but Dropbear's are ended; the username stays. A service
  whose time is over must be renewed first.
- **A delete makes the login useless first**, with a password nobody knows, then deletes: the panel tries once to delete
  the Linux account and forgets the user whatever came of it. A switch-off is sent twice for the same reason. In the
  rare case the panel fails to remove the account both times, the old password still works, though the service shows
  off, until the service is deleted: a delete is the sure cut.
- A change reads the user and sends all of it back, its e-mail, mobile and note among it: the panel empties what it is
  not sent. A service made switched off, or already ended, is on for a moment first.

### IBSng

**IBSng** (the free A1.24, ParsPooyesh's — an accounting system, not a VPN server: your MikroTik, Linux or Cisco VPN
server asks it by RADIUS who may connect):

- **Connect with a test service before you sell**, and see on the panel that its traffic is counted and that it is cut:
  both hang on settings of yours (*Traffic* below).
- **The free version alone.** The commercial ones, C, D and E, speak another API and are not supported yet: «تست اتصال»
  refuses a panel that says it is one of them.
- **Its API must be opened first.** It listens on the panel's own server alone (`127.0.0.1`, port 1235). Two ways, both
  settings of that server:
  - *Recommended: an HTTPS path of its web server.* In a file of Apache's configuration there (on CentOS 7,
    `/etc/httpd/conf.d/shop-rpc.conf`; with `mod_proxy_http`, on a site that has a certificate), with your shop's host's
    IP in place of `203.0.113.10`:

    ```apache
    <Location /shop-rpc/>
        ProxyPass http://127.0.0.1:1235/
        Require ip 203.0.113.10
    </Location>
    ```

    Reload Apache, and give the shop `https://ibs.example.com/shop-rpc`. If Apache answers 503 while IBSng runs, SELinux
    may be keeping it from the port (`httpd_can_network_connect`).
  - *The port itself.* In IBSng's own settings (the definitions page) set `IBS_SERVER_IP` to `0.0.0.0`, restart IBSng,
    and open port 1235 in the server's firewall **for the shop's host's IP alone**. The address is then
    `http://203.0.113.9:1235`, and the password crosses the network in clear.
- **A GOD admin's username and password.** IBSng has no keys and no sessions: the password goes with every call, which
  is why the address should be HTTPS. It has to be GOD because A1.24 checks a permission for a user's traffic that it
  lets nobody else have. Know what that means: **whoever has a GOD admin's password and reaches this API can run any
  program on that server.** The shop itself calls thirteen methods and no other. The sign-in every new IBSng comes with,
  `system` / `system`, is refused: change that password first. Better still, make an admin for the shop, with GOD, so
  that the panel's logs tell its changes from yours.
- **Customers get a username and a password**: a new server's «تحویل سرویس» is «نام کاربری و رمز», and should stay so.
  IBSng has no links and no configs, and does not know your VPN server's address, its protocol or its shared key. Write
  those yourself, in the plan's description or the shop's «آموزش». A service made by hand cannot be claimed by a link
  either.
- **A plan is sold on one group**, and the shop lets one group at a time be marked «فروش», as on Rebecca; to sell two as
  two locations, add the panel twice ([one panel as two servers](#one-panel-as-two-servers)). The group gives the user
  its charge, its IP pool and its speed; traffic, term and devices are the shop's, written on each user. A group is
  listed switched off, with the reason beside its name, when no service can run on it:
  - its Internet charge has a price. IBSng takes a price from the user's credit, which is money the shop does not
    manage. Use a charge whose every rule has 0 per minute and 0 per kilobyte;
  - its charge says no speed, or one under 12800 KB/s (see *Traffic* below): the form's own default is 8;
  - it has no Internet charge, or a charge without a rule: IBSng lets nobody in;
  - it has a lock, an expiry date or a periodic limit of its own (monthly traffic, or time): these would hold every
    service on it too.

  Groups are known by name: rename one on the panel, and it has to be picked again. Later changes to a group reach every
  service on it.
- A client's name is 3 to 32 English letters, digits and `_` ([Bot settings](Bot-Settings.md#service-usernames)).
- **Credit**: each new user is given 1 unit, since IBSng lets in nobody who has none. It comes out of the admin's
  deposit and goes back when the user is deleted. The shop never changes it after that.
- **Traffic** is counted by IBSng, up and down together, and no sign-in is accepted past the quota. **What it counts,
  and when it looks, depends on settings of yours; set these before you sell by traffic:**
  - *The charge's speed.* In every rule of the group's charge, set **Max BW KBytes/Sec** (the rules' list calls it
    *Assumed KPS*) to your line's real top speed, and to 12800 (100 Mbps) at the least. During a session IBSng looks at
    the traffic again only when the rest of the quota could have gone by at that speed, or after about 12 hours. The
    form starts at 8 KB/s, with which a customer on a 100 Mbps line could take hundreds of gigabytes past the quota in
    one session. A number too high does no harm: it only makes IBSng look sooner. The shop shows it beside each group's
    name («Max BW: 12800 KB/s») and lists a group under 12800 switched off. **A faster line, or several devices at full
    speed together, can still go past the quota**: for a 1 Gbps line set 128000.
  - *MikroTik.* On the RAS's page in IBSng set `mikrotik_snmp_enabled` to 0, and turn on interim updates every minute on
    the MikroTik itself (PPP › AAA, *Interim Update* 00:01:00; for a hotspot, in its server profile's RADIUS tab). With
    SNMP on, which is IBSng's default, it reads 32-bit counters, and every 4 GB in either direction within one session
    can vanish from the count.
  - *Linux servers (pppd).* IBSng reads only the 32-bit part of what they report, and has no setting for it: in one
    session it counts right up to 4 GB in each direction. Limit the length of a session, or do not sell large quotas
    there.
- **Several sessions at once** can be counted *against* the customer: when one of them has ended and the service is
  changed while another is open (extra traffic, a longer time, a new comment), IBSng may count the ended one twice. The
  shop cannot see it. A renewal that starts the traffic afresh clears it; otherwise give the customer the difference.
- **Old usage right after a renewal** is very unlikely, but possible: one of a customer's two sessions ended in the
  moment between the two steps of the reset. Clear the stuck session on the panel's *Online Users* page and reset the
  service's traffic again, or the customer pays for traffic they never used.
- **A term counts from the sale, never from the first connection.** IBSng has a term of its own that starts at the first
  connection, but forgets it when a customer opens a second session before closing the first, and the service would
  never end. A user you gave such a term by hand is read as it is, until the shop first changes it. An end after January
  2038 is refused; one that falls in the hour a clock set back goes through twice may be up to an hour later.
- **Devices** are sessions at once, 254 at most: a plan's «تعداد کاربر» above that is no limit here, as 0 is (IBSng
  itself stops at 255 sessions), and a service past it is sold no more «کاربر اضافه».
- **Switching a service off, and «تغییر لینک»** — here a new password, the username staying — also ask for the open
  session to be ended. The VPN server does that, and IBSng does not say whether it worked (on MikroTik it needs the SSH
  sign-in set on that RAS). If it did not, the session may last until it ends by itself; the next one is refused. On a
  pay-as-you-go plan that session is still charged, so the wallet can go below zero: make sure ending a session from
  IBSng's own *Online Users* page works before you sell one.
- **Deleting a connected user**: IBSng refuses that, so the shop locks the user, ends the session, takes it off the
  panel's list of online users and deletes it. If that stops halfway, the user stays, locked, and deleting again
  finishes it. A VPN session your server did not end may go on until it closes. Connection logs stay on the panel.
- **Users made by hand** keep a shorter traffic period, and any monthly limit, until the shop first counts their traffic
  afresh (at a renewal); from then on theirs is a service's like any other.
- A sale the panel stops halfway may leave a user without a name in IBSng. Nobody can sign in with it. The shop's log
  gives its number where it is known; delete it there.
- **A user IBSng cannot tell of** — one you gave a term from the first connection that ends after January 2038 is the
  known case — is left out of the sync, with its number in the shop's log; its service stays as it was last read.
  Shorten its expiry date on the panel. Up to ten such users cost the sync nothing; with more, it reads your services
  one at a time, which is slower.
- **An admin held to addresses** (*LIMIT LOGIN ADDR*): through the Apache path, IBSng sees `127.0.0.1`, not your shop's
  host. Allow that one, and let Apache's `Require ip` do the rest.

### The custom panel

**«پنل سفارشی»** (another panel with an HTTP API, one you describe yourself — the whole of it on
[Custom panel](Custom-Panel.md)):

- **Its recipe is its connector**: how the shop signs in, the request for each thing it does, and where a user's
  values are in the panel's answers, written in «دستورهای پنل» — in the web panel alone, never in the bot —, or built
  for you from the panel's API description, where it publishes one («ساخت خودکار»,
  [Custom panel](Custom-Panel.md#building-the-recipe-automatically)).
- **It sells once «آزمایش کامل» passed** on the real panel for the recipe, address and «تحویل سرویس» it is saved
  with — or once you chose «بدون آزمایش کامل بفروش» for them and its read-only checks passed
  ([selling without the full test](Custom-Panel.md#selling-without-the-full-test)); a change to any of the three needs
  a new run, or that choice again.
- Sold whole — or by its packages, for a recipe that sells them ([above](#a-server-that-sells-packages)); «تغییر لینک»,
  a device limit, configs, the subscription link and a username and password only as far as its recipe goes. No status
  card, and no service added by its link.
- A panel one of the connectors above speaks belongs on that connector.

A panel none of these speaks is a «پنل سفارشی», or a new connector ([Drivers](Drivers.md#a-vpn-panel-connector)). For developers, `panel:probe` tries a panel
from a console as «تست اتصال» does — any but a «پنل سفارشی», whose recipe is the web panel's
([Console commands](Console-Commands.md)); a shop never needs it.

## Watch out for

- **A server whose panel is down still sells**: its purchases are paid, then wait under «سفارش‌ها» › «نیازمند رسیدگی»
  for a retry. For an outage that lasts, [stop its services](#stopping-its-services): nothing is sold there meanwhile, and
  the customers it has lose no time. To stop selling alone, turn «بستن خرید» on.
- **While a server is stopped, leave its clients alone on the panel**: one you switch on there by hand runs until the
  shop sees it and switches it off again, its traffic counted.
- **After changing the panel, press «بررسی اتصال»**: the subscription service turned off on 3X-UI, W-UI or VPN-UI is
  noticed only by a check — until then sales are offered and fail («… لینک اشتراک نساخت …») —, and inbounds
  added or deleted there are unknown until a check or «به‌روزرسانی از پنل».
- **A client nobody can say was made**: when a panel took a sale and never answered, and cannot be asked, the failed
  order's reason and the main bot's report group («خطاها», «🧹 شاید کلاینتی روی پنل سرور «…» مانده باشد») name the
  client to look for. «تلاش دوباره برای تحویل» hands that client over when it is there, and makes no second one; if you refund
  the order instead, delete the client on the panel yourself.
- **Two buttons**: «تست اتصال» tries what the form holds and keeps nothing; «بررسی اتصال» checks the saved server and
  keeps what it learns.
- **After switching «تحویل سرویس» to configs, try a purchase or a free test there**: neither button asks the panel for
  configs, so a panel that gives none — a Remnawave token without `subscriptions:read`, an NX-Panel or Guard too old
  for the route, a W-UI whose tunnels have no link of their own — fails its first sale. Look at a config's address too:
  a 3X-UI, S-UI or F-UI inbound without an address of its own carries the host the shop reaches the panel by.
  In a WireGuard file it is the panel's own setting (WGDashboard's *Peer Remote Endpoint*, wg-easy's *Host* and *Port*):
  put it right before the first sale, since files already given keep the old one.
- **«کانفیگ‌های داخل لینک» is on for every server handing the link**: their running services show «📄 کانفیگ‌ها» beside
  the link, but on VPN-UI, which gives none. Try it on such a server — a free test of your own does —: where its panel
  gives no configs the button says they are not available — fix the panel, or switch the option off ([the configs inside the
  link](#the-configs-inside-the-link)).
- **On a server that sells packages, keep the shop's credit up**: every sale and renewal spends it, and a panel that
  blocks the account for an unpaid invoice stops the server selling until a sync reads it paid.
- **Secrets are trimmed**: a panel password that starts or ends with a space will not sign in.

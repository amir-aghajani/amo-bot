[فارسی](fa/Importing.md)

# Importing from another bot

«تنظیمات پنل › انتقال از ربات دیگر», the owner's, in the main shop: a shop moving from another Telegram bot that sells
VPN services brings it over — its customers and their wallet balances, their services (still on the same VPN panels),
its plans, discount and gift codes, required channels and bank cards, and whatever else of it the shop has a home for:
its payment gateways, its settings, its tutorials, its support tickets and its premium emoji. The other bot's data is
read once; you see what it holds and choose what comes; then it is written into the main shop. **Nothing changes on the
VPN panels or in the other bot, and no customer is told anything.** AmoBot reads **Faoxima**
(https://github.com/Mmd-Amir/Faoxima), its 1.x, and **MirzaBot** (https://github.com/mahdiMGF2/mirzabot), the bot Faoxima grew out of — any version, from its
old 5.x line to 0.9.3 and later; another bot is a driver of its own ([for developers](#for-developers)).

## Before you start

- **It is the owner's, in the main shop.** The section comes after «پشتیبان‌گیری» in «تنظیمات پنل», while the main shop
  is open — with an agent's shop open it is not in the list —, and agents' panels do not have it. Everything comes into
  the main shop.
- **Stop the other bot before the backup you import for good.** What changes there after its backup — or after its
  database is read — does not come: a code redeemed, a purchase, a balance topped up or spent. A balance is credited
  once, so a later import of a newer backup does not correct it ([running it again](#running-it-again)). An import
  while the other bot still sells is a rehearsal; the last one is taken from the bot switched off.
- **The servers.** A service comes over only from a panel the shop has a connector for — for Faoxima's and MirzaBot's,
  3X-UI, PasarGuard, Marzban and Rebecca, Faoxima's Remnawave, and MirzaBot's Hiddify, Nexora (NX-Panel) and S-UI
  ([the panels](#the-panels)) —, onto one of the shop's servers. Add the other
  bot's panels as servers first ([Servers](Servers.md)), or let the import add them from the other bot's own connection.
- **Back the shop up first** when it sells already: an import writes many rows, and a restore is the way back
  ([Backups](Backups.md)).
- **One import at a time**: one reading, in review or importing holds a new one off until it ends or is cancelled.
- **Not beside a restore or an update's install**: while a backup is restored or a new version is installed, an import
  neither starts nor goes on, and its page says which it waits for. It asks again by itself a few times; after that,
  press its retry once the other is done.
- **No console**: the panel does every step. Keep the page open while it reads and writes; closed, the import waits,
  and goes on when you come back.

## Starting an import

The card «انتقال تازه» asks two things. First **«ربات قبلی»** — the bot the data is of, a card each: its mark, name,
project, what comes over and its notes (today «Faoxima» and «MirzaBot»). Pick the one the data is of: Faoxima grew out
of MirzaBot and their databases look much alike, but the import tells them apart, and names the right one when the
other was picked ([when it fails](#when-it-is-refused-or-fails)). Then where its data is read from, one of two tabs.
Both say it again: «برای انتقال نهایی، اول ربات قبلی را خاموش کنید و بعد پشتیبانش را بگیرید؛ …».

### Its backup file

«فایل پشتیبان» — the way to prefer: nothing has to reach the other bot's database, which may be gone already.

- **Faoxima's own backup**: `backup.zip`, which Faoxima sends to its report channel every 5 hours by default (its admin
  menu «🕚 تنظیمات کرون جاب» sets how often). Download the latest from that channel. It holds `backup.sql` and a
  `vpnbot/` folder of the bot's files, which is ignored.
- **MirzaBot's own backup**: `backup_<date>.sql` (`backup_2026-11-14.sql`, say), which MirzaBot sends to its report
  group every 5 hours, in the topic «🤖 بکاپ ربات», captioned «📌 خروجی دیتابیس ربات اصلی». Download the latest from
  there; the zips beside it, each captioned with a reseller bot's username, are its resellers' bots' files, not its
  database. A MirzaBot before 0.1.6 (May 2026) sent `backup_<date>.zip` instead, its `.sql` behind a password its
  caption sends you to MirzaBot's support for: open it with that password and upload the `.sql` inside — the shop never
  guesses one —, or export the database.
- **An export of the bot's database** — phpMyAdmin's *Export* in the SQL format, with the tables' structure and their
  data («ساختار و داده», *Structure and data*), `mysqldump`, Adminer or the like — as a `.sql` file, or that file zipped
  (`.zip`) or gzipped (`.gz`). In a zip, `backup.sql` is read, else its largest `.sql` file. A `.tar` or `.bz2` is not
  taken.

«انتخاب فایل», then «بارگذاری و خواندن». The file is told by its bytes, never its name. It may be as large as the host
takes in one upload — the smaller of PHP's `upload_max_filesize` and `post_max_size` ([Backups](Backups.md#limits)) —,
which the tab says under its words; a larger one is refused before it is sent («حجم این فایل … است؛ هاست فایل بزرگ‌تر
از … را نمی‌پذیرد. …»): zipped, a dump is a fraction of its size. A large file takes a while to go up («فایل در حال
بارگذاری است؛ فایل بزرگ ممکن است چند دقیقه طول بکشد.»). Unpacked, it may be 1 GB at most, and keeping and unpacking it
must leave 256 MB of the host's disk free. It is kept in `storage/imports/`, which the web never reaches, until it is
read.

### Its database

«اتصال به دیتابیس» — the other bot's MySQL database, read and never written: «هاست», «پورت» (3306), «نام دیتابیس»,
«نام کاربری» and «رمز عبور», then «اتصال و خواندن». The connection is tried at once — 5 seconds to reach the server, 25 for it to
answer —, and a refusal is said under the field at fault ([when it fails](#when-it-is-refused-or-fails)).

- Faoxima and MirzaBot keep them in their `config.php`: `$dbhost`, `$dbname`, `$usernamedb` and `$passworddb` (a
  Docker install of Faoxima, in its `.env`).
- On the same host, the host is usually `localhost`. A database on another host must take connections from this shop's
  host: in that host's cPanel, *Remote MySQL*, allow this shop's server. Faoxima's Docker install publishes no port for
  its database: upload its backup instead.
- Each query may take 20 seconds, and a server silent for 25 seconds (an address that is no MySQL server's, say) is given
  up on; a database too slow for that breaks the reading off ([when it fails](#when-it-is-refused-or-fails)).

The connection is kept encrypted with `APP_KEY` until the reading ends.

## Reading

«در حال خواندن داده‌ها»: the file (its bytes) or the database (its rows) is read into a copy of its own inside the shop
— only the tables and columns the import uses, the panels' passwords and the gateways' keys encrypted —, a step at a
time: the panel asks for the next step, some 15 seconds each, until it is through. A zipped or gzipped file is unpacked
first, a step at a time too. Nothing is written into the shop yet.

- **Leave the page, and it waits**: back on «انتقال از ربات دیگر», it goes on where it stopped. A step another tab is
  taking meanwhile is waited for.
- **A step that got no answer** — the network, the host — is tried again by itself, after a wait that doubles each time:
  «آخرین قدم انجام نشد؛ کمی بعد خودکار دوباره تلاش می‌شود.», with «تلاش دوباره» to try at once. After a few failures in a
  row, or at once for a step the shop refused, the page stops asking and says why — «انتقال متوقف ماند» —, until you
  press «تلاش دوباره».
- **«لغو انتقال»** asks first, then stops it, and the file and what was read of it are deleted. It is how an import
  still open ends; «حذف گزارش», on one that ended, deletes its report ([the report](#the-report)).

Read whole, the data is recognised as that bot's — or the import fails, saying which of the bot's tables it did not
find, or, for the data of another bot AmoBot reads, whose it is ([when it fails](#when-it-is-refused-or-fails)) —, and
the review opens. The uploaded file, its unpacked dump and the database's connection are deleted then: only the copy
read stays, until the import ends.

## The review

Before anything is written: what the other bot holds, where its services go, and what to bring.

**«آنچه در ربات قبلی پیدا شد»** — its customers (and how many are its resellers' bots' alone), live services (and the
free tests still on their panels), the customers' wallet balances together and how many have one, plans, discount
codes, gift codes, required channels and bank cards — and, when it has any, its payment methods, cashback, settings,
tutorials, tickets and premium emoji —; the bot's version too, when it can be told (neither Faoxima nor MirzaBot keeps
one).

### The panels

«پنل‌ها» lists each panel of the other bot: its name, its kind in the other bot's word (`marzban`, `x-ui_single` …), its
address (without a login or a key written in it) and its services. A panel's services are found on one of the shop's servers by their client names, and the
plans that sold on it are sold there. For each, «سرویس‌های «…» کجا بروند»:

- **«سرور «…»»** — one of the shop's servers of the same connector. The one at the panel's own address (its scheme,
  host and port) is marked «پیشنهادی: همان آدرس پنل» and chosen to start with. Never a server that sells packages
  ([Servers](Servers.md#a-server-that-sells-packages)): the shop takes in only what it sold there itself, each service
  paired with a plan's package, so such a server is neither offered nor suggested, and the review refuses one chosen
  before it took to selling packages («این سرور پکیجی است؛ سرویس ربات قبلی روی آن آورده نمی‌شود.»); a server that turns
  to selling packages while the import runs leaves its services behind with the same words in [the report](#the-report).
- **«افزودن به‌عنوان سرور تازه»** — the panel becomes a new server, named as the other bot named it, from the other
  bot's own connection: its address, and the API token or the admin's username and password it signed in with; the TLS
  check on, the timeout at its default, no proxy, and — for a 3X-UI panel whose links the other bot built on another
  address — that address as «آدرس اشتراک», so customers' links stay the ones they have. Its capacity is the other bot's
  sales limit for the panel, and a panel the other bot had closed to new sales comes switched off. Its «اکانت تست»
  card takes the free tests' terms the other bot gave there — traffic, hours, and whether they count from the first
  connection —, **«اکانت تست روی این سرور» switched off** as on any new server ([Test accounts](Test-Accounts.md#what-a-test-gets-each-servers-terms));
  terms no server here holds — unlimited, more than 30 days or 100 GB — leave the card's defaults, and the review says
  so. It is checked as a
  new server is: one that does not answer is not kept, and its services stay behind (named in [the report](#the-report)).
  Offered when the shop's connector speaks to the panel and the other bot kept a way in.
- **«منتقل نشود»** — its services stay behind; its customers and their balances still come.

A panel of a kind that does not come says why in amber, and its services stay behind: no connector of the shop speaks to
it, or the import does not bring that kind yet though the shop has a connector for it — Marzneshin, WGDashboard and
IBSng: to sell on such a panel, add it yourself in «سرورها» ([Servers](Servers.md)). Faoxima's kinds become:
`marzban` Marzban (or PasarGuard, for a Marzban panel Faoxima marks as speaking PasarGuard's API), `pasarguard`
PasarGuard, `x-ui_single` 3X-UI — v3 and later: a panel Faoxima reached by its old login may be older, and the review
warns of it —, `rebecca` Rebecca, from the `rk_…` API key Faoxima kept for it, `remnawave` Remnawave, from the API
token Faoxima kept for it. `WGDashboard` is not brought yet; `jovadpanel` has no connector
([Servers](Servers.md#the-connectors)), nor has `guard`, the older GuardCore, whose API the shop's Guard connector does
not speak — it speaks to the new Guard alone ([Guard](Servers.md#guard)). Its «فروش دستی» panels hold configs sold by
hand, no clients: they are not listed.

MirzaBot's become: `marzban` Marzban (or PasarGuard, for a panel MirzaBot added as PasarGuard — its «نسخه پنل» 1),
`x-ui_single` 3X-UI — from the API token MirzaBot keeps: every panel of a MirzaBot later than 0.1.9 (its tables tell),
and any added without a username. An older MirzaBot reached a 3X-UI panel by the admin's login, the way of a panel
before v3, whose services do not come: the review names such a panel —, `rebecca` Rebecca, from the `rk_…` API key
MirzaBot kept for it, `hiddify` Hiddify Manager, `nexora` NX-Panel (Nexora is its name before 0.1.0) and an old
MirzaBot's `s_ui` S-UI ([below](#hiddify-nx-panel-and-s-ui-of-mirzabots)). `marzneshin`, `WGDashboard` and `ibsng` are
not brought yet; `mikrotik`, `mirza_agent` and `wg_mate` (and the `alireza_single` an old MirzaBot may still have) have
no connector yet. Its «فروش دستی» panels (`Manualsale`) are not listed either.

A Rebecca panel is added as a new server with the key the old bot kept — an admin's key, whose admin should see every
user (full access or sudo) and its usage ([Servers](Servers.md#rebecca)); one Faoxima reached another way, an
older Rebecca's login say, has no key to add it with: add it in «سرورها» with a key of yours, and choose it. MirzaBot
keeps a Rebecca panel's key where it keeps a password: one the panel refuses is not added, the report saying why. Its
services are found by name, each read on its own for the device limit Rebecca's list leaves out.

#### Hiddify, NX-Panel and S-UI of MirzaBot's

Each comes on the key MirzaBot reached it with: a **Hiddify** panel at its admin link up to the admin's UUID (MirzaBot's
address for it — one pasted with the UUID anywhere in its path, whole or a page under it (`…/AdminPath/<uuid>/admin/`),
is cut at the UUID, and the review shows it without), with the admin's UUID as its «کلید API» — the one MirzaBot keeps
apart, else the one in that address's path —, and the links
MirzaBot gave (its «لینک ساب») as the server's «آدرس اشتراک», so a customer's link stays the one they have — none when
MirzaBot left it at the panel's address, and the panel then tells its user path. Links that carried the admin's UUID or
the admin's path are not kept either: whoever has one could manage the panel, and a warning asks you to change the
admin's UUID on the panel and give the new one to its server in «سرورها». A **Nexora** panel comes as «NX-Panel», and an
**S-UI** panel, each on the API token MirzaBot kept. One without its key — a Hiddify panel MirzaBot was never given the
admin's UUID for, an S-UI one it kept no token for — is not offered as a new server, and a warning names it: add it in
«سرورها» and choose it. Their services are found by name, as MirzaBot named its clients there, and their plans come
on every template (NX-Panel) or inbound (S-UI) of the server, or the whole server (Hiddify), as any panel's plans do.
An S-UI service's link is the one S-UI itself serves — on its subscription address or domain, when the panel sets one
—, while an old MirzaBot may have built its links on the panel's own address: a customer's link may change then, and
they find it in this bot.

The review says what to check:

- **Hiddify's clock**: MirzaBot never kept the zone of the panel server's clock, so the server comes with «ساعت سرور
  پنل» on Tehran, a usual install's — change it under «تنظیمات پیشرفته» for a Docker install (UTC) or one for Russia or
  China, or the services' ends read wrong.
- **NX-Panel 0.1.0 or later, S-UI 1.6.8 or later**: an older panel is not added, the connector's reason in the report.
  NX-Panel's token wants the scopes `users:read`, `users:write` and `templates:read` (or none); one with those three
  alone may not read the panel's version, and the panel is added with its version unchecked then.
- **Hiddify's admin UUID in customers' links**: change it on the panel, then on its server (above).
- **Panels without their key**, named: add them in «سرورها» yourself.

Know too, though the review does not say it: **«Unlimited» services on Hiddify** — MirzaBot made them with 0 GB, which
Hiddify counts as no traffic at all (a client past its quota once it uses a byte). They come as they stand on the panel:
give them their traffic in the shop if they are meant to work.

A Remnawave panel of Faoxima's is added as a new server with the API token Faoxima kept — Remnawave takes no admin's
password, so one without a token is not offered as a new server, and a warning names it
([Servers](Servers.md#remnawave)). A panel behind an auth portal wants its gate key too, which Faoxima does not keep:
add it in «سرورها» with its token and gate key, and choose it. Its services are found by name, as written, with their
squads as they are.

### What to bring

«چه چیزهایی منتقل شود», in four parts, each switch with what it would bring counted under it. The fourth, «پرداخت،
تنظیمات و محتوا», says «آنچه پول جابه‌جا می‌کند یا دسترسی می‌دهد خاموش می‌آید؛ تنظیمی که در این فروشگاه گذاشته‌اید
عوض نمی‌شود.», and each of its switches is shown only when the other bot has some of it — with none, the part is left
out, in the panel and the bot's «⚙️ مدیریت» alike:

| Switch | At first | Brings |
|---|---|---|
| «موجودی کیف پول» | on | Each customer's balance onto their wallet; a debt stays a debt ([balances](#balances)) |
| «مسدودی‌ها» | on | The customers the other bot banned, banned here too |
| «شماره موبایل‌ها» | on | The mobile number a customer gave the other bot — an Iranian mobile; anything else is left out —, or that its admin excused them from giving one ([customers](#customers)) |
| «معرف‌ها» | on | Each customer under the one who brought them there; no referral gift is given |
| «تخفیف شخصی» | on | A customer's own discount percent, 1 to 100. Anything else kept there («150») is no percent: the customer comes without one, and the report names them |
| «گروه‌ها» | on | The customer groups — the other bot's agents ([groups](#groups)) — listed with their customers; one the shop lacks is made. Shown when there are any |
| «مدیرها» | off | Those who would become the bot's admins here, listed — the other bot's full admins ([admins](#admins)). Shown when there are any |
| «مشتری‌های ربات‌های نماینده» | off | The customers of the other bot's resellers' bots alone ([customers](#customers)) — without their wallets, which those bots keep —, and the services sold through those bots. Shown when there are any |
| «سرویس‌ها» | on | Every live service, as it stands on its panel |
| «اکانت‌های تست» | on | The free tests still on their panels; held off while «سرویس‌ها» is |
| «پلن‌ها» | on | The plans with their categories, on the servers their panels map to |
| «پلن‌ها روشن بیایند» | off | The plans switched on. Off, they come switched off, for you to check their prices and servers first |
| «کدهای تخفیف» | on | The discount codes with uses and days left |
| «کدهای هدیه» | on | The wallet gift codes with a use and days left |
| «کانال‌های اجباری» | off | The channels customers had to join — this shop's bot must be an admin of each |
| «کارت‌های بانکی» | on | The bank cards, into the card-to-card method, switched off for you to check |
| «روش‌های پرداخت» | on | The gateways the other bot had switched on with their keys, each a payment method of the shop's, switched off; card-to-card's bounds and help; the customers it kept from its cards, or alone showed them; its cashback, switched off ([payment methods](#payment-methods)). Shown when there are any |
| «تنظیمات ربات» | on | The other bot's settings the shop has a home for — counted by section («بخش»), a card of «تنظیمات ربات» each —, each only while you never set it ([settings](#settings)). Shown when there are any |
| «آموزش‌ها» | on | Its guides, into «آموزش», switched off ([tutorials](#tutorials)). Shown when there are any |
| «تیکت‌ها» | on | Its support conversations, as its customers' tickets ([support tickets](#support-tickets)). Shown when there are any |
| «ایموجی‌های پرمیوم» | on | Faoxima's premium emoji of its texts, into «ایموجی پرمیوم متن‌ها» ([premium emoji](#premium-emoji)). Shown when there are any |

Every customer comes whatever the switches — the first part's say what of theirs —, and so do the free tests each had
spent there ([free tests spent](#free-tests-spent)). How each thing comes: [below](#what-comes-over-and-how).

### What stays behind, and warnings

«آنچه منتقل نمی‌شود» counts what the other bot has that never comes ([what stays behind](#what-stays-behind)), and
«پیش از شروع بدانید:» says what to know first, each as the other bot's data calls for it. In the bot's «مدیریت», each
opens from a button of the review that counts it — «⚠️ پیش از شروع بدانید (N)» and «📦 آنچه منتقل نمی‌شود (N)» — onto a
screen of its own that lists it whole, a page at a time when it is long, with «⬅️ بازگشت» to the review. For both bots:

- customers in debt (their wallets come below zero), and admins who were its support or sellers (no admins here);
- agencies ending on a day still to come — that day is not carried: they stay agents here until you change it —, and
  the advanced agents' prices of their own (a plan keeps one agent price);
- services that found no plan — their product renamed or deleted, or, in MirzaBot, a service the customer built
  themselves;
- the bot's own payments that have not reached a wallet yet — card receipts waiting for approval, and in Faoxima a
  crypto payment still being checked or one held for review (a reseller bot's credit the wallets in its files) —, and
  the customers' requests to delete a service or have their money back that it never settled: settle them in the other
  bot, then take a fresh backup — neither comes, and that money never reaches those wallets;
- customers' links that went through the other bot, panels it reached by 3X-UI's old login, and panels whose
  certificate it never checked;
- panels it showed to one audience alone (its customers, or one agent level), or hid from some customers: here the
  plans sold on them reach everyone;
- a panel to be added whose free tests had terms no server here holds: its server comes with the default test terms,
  for you to set before you switch its tests on ([the panels](#the-panels));
- customers it kept from card-to-card, while the cards come: with «روش‌های پرداخت» they come on the card method's
  «لیست سیاه», else every card switched on is shown to them too; when newcomers saw no card, those it showed cards to
  come on its «لیست سفید» instead, the method left switched off — switched on, it is shown to everyone —; card-to-card
  it hid until a customer's first payment: the shop has no such rule — give the method a «حداقل عمر حساب» if you want
  one ([payment methods](#payment-methods)) —, and while newcomers saw no card then, only the customers who had paid
  come on its «لیست سفید», one who first pays here never added;
- a step where customers confirmed their own bank card before card-to-card: the shop has none, and whoever sees the
  card method pays with it; card-to-card that took customers to support's private chat without showing a card: here the
  cards are shown unless you switch on «هدایت پرداخت کارت به کارت به پیوی پشتیبانی» in «تنظیمات ربات › پرداخت کارت به
  کارت»;
- a gateway's payment bounds that took no amount in the other bot (its least above its most, say), and a bound or
  CubePay's fee that is no number: they stay behind, named ([payment methods](#payment-methods));
- cashback it paid on every payment by a way of paying: here only an order paid with that very method earns it, never
  a wallet top-up nor a purchase from the wallet; the rules come switched off;
- the settings: what came switched off, with its figures — free tests, the removal of ended services, the custom
  service, the referral program (and whether it was off there too), the nightly draw —; the phone rule, ready but off;
  the traffic reminder, which here counts a percent used, not GB left, and comes switched off; figures past the shop's
  most, which come at its most («به جای … ربات قبلی»), and money the shop cannot take, which does not come; panels that
  renewed, named their clients, built custom services or priced the extras differently (the shop keeps one for all,
  and none of it came); panels it had closed to renewals; its lucky wheel's prize and odds; and its report group, which
  never comes ([settings](#settings));
- panels its connector here would speak to but whose address or key the other bot never kept: they are not added as new
  servers — add them in «سرورها» yourself ([the panels](#the-panels));
- the guides, which come switched off, and how many leave their picture, video or file behind ([tutorials](#tutorials));
- tickets still waiting for support's answer: they come closed ([support tickets](#support-tickets)).

Faoxima's alone:

- agents' credit limits;
- customers with a discount of their own while codes come: Faoxima refused them codes, the shop takes them;
- renewals paid for and queued but not applied yet: they do not come — let them apply there, or give their money back
  to the wallets, then take a fresh backup;
- panels it priced by the dollar's rate: prices here are fixed Toman — the plans and the extras' prices come at their
  base price, without the rate or the profit percent —: check them before you switch the plans on;
- a Rebecca panel, whose users Faoxima made in one Rebecca service («سرویس شماره …», or «اولین سرویس»): here each
  Rebecca service is an inbound, and plans and tests are made on every inbound marked «فروش» — mark that one alone
  ([inbounds](Servers.md#inbounds));
- cards it showed to some customers only: here they come for everyone — limit them to customer groups with «نمایش به»
  before you switch them on;
- a Rialit method: its account still sends its notices to the other bot ([payment methods](#payment-methods));
- its premium emoji switched on there: here switching them on is yours ([premium emoji](#premium-emoji)).

MirzaBot's alone:

- its advanced agents, every one of whom bought on credit, below a zero balance — without a floor unless MirzaBot was
  given one —: the shop has no such buying;
- products MirzaBot marked «ناموجود» (sold out): their plans come switched off, whatever «پلن‌ها روشن بیایند» says;
- customers it excused from the required channels, while the channels come: here nobody is excused;
- Hiddify's clock, and the versions NX-Panel and S-UI need, for the panels to be added; a Hiddify panel whose
  customers' links carried the admin's UUID ([above](#hiddify-nx-panel-and-s-ui-of-mirzabots)).

Customers with a discount of their own bring no warning for MirzaBot: it took a code and the customer's own percent on
top of it, as the shop does.

### Starting

Above «شروع انتقال», the review says once more that a final import's backup is taken with the other bot switched off (or
its database read so). «شروع انتقال» asks first («داده‌های انتخاب‌شده در این فروشگاه نوشته می‌شود.»), then saves the
choices as the screen shows them and starts. A choice refused — a server deleted meanwhile, one of another connector —
is said beside it, and nothing starts. «لغو انتقال» drops the import: nothing was written.

## Importing

«در حال انتقال»: the stages in order — «سرورها», «گروه‌های مشتری», «مشتری‌ها», «معرفی‌ها», «پلن‌ها», «سرویس‌ها»,
«تست‌های گرفته‌شده», «کدهای تخفیف», «کدهای هدیه», «کانال‌های اجباری», «کارت‌های بانکی», «روش‌های پرداخت», «دسترسی به
روش‌های پرداخت», «کش‌بک», «تنظیمات ربات», «آموزش‌ها», «تیکت‌ها» and «ایموجی‌های پرمیوم», each thing after what it names
—, the stage under way with how far it got. Like the reading, it goes a step at a time while the page is open, and on from where it stopped when you
come back; a step cut short — the page closed, the host's time limit — writes nothing twice. A panel that does not
answer is asked again for up to three steps before its services are reported. «لغو انتقال» stops it: what was written
stays, and the rest comes when you run the import again ([running it again](#running-it-again)).

After its last stage the import is done, and its report opens. Should the other bot's data turn out unreadable half-way,
the import fails in plain words («داده‌های ربات قبلی در این مرحله خوانده نشد …»), keeping what it wrote.

## What comes over, and how

### Customers

By their Telegram account:

- **A customer the shop has already** — they started this bot before — keeps what they have, and gains only what they
  lack: a username, a name, a mobile number, a discount of their own (while theirs is 0); a ban, or an admin's role,
  when the other bot gave it and its switch is on. The day they joined the other bot becomes theirs here when it is
  earlier — what a payment method's «حداقل عمر حساب» counts ([Payment methods](Payment-Methods.md#who-may-use-a-method)).
- **Anyone else** becomes a customer quietly, as though they had always been here: no newcomer report to the group, no
  referral gift, joined on the day they joined the other bot. One the other bot kept no join day for joins today, and
  the report counts them («مشتری بدون تاریخ عضویت در منبع؛ …»): their account is as young as a newcomer's.
- **Your own Telegram accounts** — linked from «مدیریت از ربات» — never come banned nor admins, whatever the other bot
  says: the rest of them comes, and the report lists each under «فروشگاه آن را نپذیرفت».
- **One who bought in the other bot is no newcomer here**: no plan's first-purchase price
  ([Plans](Plans.md#first-purchase-price)), no code «فقط برای خرید اول», no free test while «اکانت تست فقط برای کاربران
  جدید» is on, and no referral «هدیه شروع» for a first purchase — whatever they buy here. For Faoxima, a paid purchase it
  delivered counts; for MirzaBot, any it delivered but a free test, at any price, as MirzaBot told its own newcomers.
- **One the other bot's admin excused from giving a mobile number** — Faoxima writes `confirm number by admin` in place
  of it, MirzaBot `confrim number by admin` — comes excused from the phone number here
  ([Customers](Customers.md#excused-from-the-phone-number)), with «شماره موبایل‌ها» on; a customer the shop has already
  gains the excuse too, and never loses one.
- A customer the other bot kept without a Telegram id is left out, and named in the report.
- **A customer of one of the other bot's resellers' bots** comes only with «مشتری‌های ربات‌های نماینده», and without a
  wallet: a reseller bot keeps its customers' wallets in its own files, never in the database the import reads (the
  review counts them under what stays behind). Faoxima and MirzaBot mark a customer with the reseller bot they last
  opened, and never clear it; so one is a reseller bot's customer only when nothing ties them to the bot itself — a
  balance there, an agent's level, an admin's role of any kind, a reseller bot of their own, or a purchase in the bot
  itself. Anyone else comes as the bot's own. A service sold through a reseller bot comes only with that switch,
  whoever's it is.

### Balances

Each customer's balance comes as one wallet line, «موجودی منتقل‌شده از Faoxima» (or «… از MirzaBot»): a credit, or for
a debt a line that takes the wallet below zero. **A balance is credited once**, however many times an import is run: a
later change of it in the other bot does not come. One that is no number («12x») does not come: the customer comes with
an empty wallet, and the report names them. What comes is the bot's balance itself — Faoxima's own wallet
history is incomplete, and MirzaBot keeps none.

### Groups

Faoxima's and MirzaBot's agents become two customer groups, «نماینده عادی» (their level `n`) and «نماینده پیشرفته»
(`n2`), both paying the plans' agent prices («همکار», [Customers](Customers.md#groups)); a group of exactly that name
the shop has already is used as it is, while one the shop holds in another form alone (another emoji, say) is not taken
for it: the group is refused («فروشگاه آن را نپذیرفت»). An agency whose end date has passed comes as a customer; one
ending later stays an agent here, its end not carried. A plan keeps one agent price ([plans](#plans)), and the advanced agents' buying on credit —
below zero, down to a limit in Faoxima, and in MirzaBot without one unless it was set — is not carried.

### Admins

Only with «مدیرها», and only the other bot's full admins (Faoxima's and MirzaBot's `administrator` role) become the
bot's admins here ([Customers](Customers.md#the-bots-admins)); the review lists them alone, and warns of its sellers
and support staff, who become nothing. An admin of the main bot manages the whole shop from its «⚙️ مدیریت», with your
access ([Managing the shop from the bot](Bot-Management.md#the-shops-admins)): look at who they are before you bring
them, and take the role from anyone who should not have it.

### Referrals

Once every customer is in: who brought whom, set on a customer the shop knows no referrer of yet — never one they brought
themselves, however far down. What the other bot paid for it stays there: nothing is credited, and the referral's
«هدیه شروع» counts as decided — neither side gets one for a first purchase here. A referral who bought in the other bot does not count toward their referrer's «جایزه دعوت»
here, but does count as a buyer for the alert on referrals who never buy ([Referrals](Referrals.md)). Nor does a tie bring anyone into a group whose «زیرمجموعه‌ها هم عضو شوند» is on
([Customers](Customers.md#groups)): the import brings the other bot's groups and ties as they were — that switch acts on
sign-ups here and on what you change.

**The other bot's referral links keep working.** Faoxima and MirzaBot give a customer the link `/start <their Telegram
id>`, which the same bot's token brings to this shop once it takes the other bot's place
([after the import](#after-the-import)). A newcomer who arrives through one becomes the referral of the customer an
import brought under that Telegram id — or found in the shop already, the same person —, whose account it still is, as
though they had come through that customer's own invite link: under every rule of the referral program, and only while
it is on ([Referrals](Referrals.md#how-a-customer-brings-others)). The shop never made a link of a bare id, so no other
customer is reached by one; a customer the shop has already gains no referrer by it.

### Plans

Each plan comes **switched off** unless «پلن‌ها روشن بیایند» is on — and a plan with no server stays off even then —,
in its category by name — as the other bot spells it among its categories —: the shop's of exactly that name as you
keep it, or a new one. A name the shop holds in another form alone (another emoji, other letter case) is not taken for
it: the category is refused («فروشگاه آن را نپذیرفت»), and its plans come filed under none.
A new category is switched on once one of its plans comes switched on — and only while the other bot asked its
customers for a category first (MirzaBot's setting for it is off by default, and MirzaBot asked for a duration first
instead while its other setting for that was on; Faoxima's may be a panel's own, else the shop's); else it stays off,
and its plans are sold under «سایر پلن‌ها» with the rest, as the other bot listed them
([categories](Plans.md#categories)). The plans come in the other bot's order — while it asked for a category first,
its categories' order, and theirs within each —, and the new categories in the order of their first plans.

A plan is sold on the servers its panels map to, on every inbound marked «فروش» there
([inbounds](Servers.md#inbounds)), with its price, traffic (GB; 0 unlimited), days (0 no end) and note («یادداشت
پیش‌فاکتور»). A plan switched off still renews the services it sold ([Plans](Plans.md)).

- **Its devices** («تعداد کاربر») are the limit the other bot held its clients to, where this shop's connector holds a
  client to one (3X-UI, Rebecca, Remnawave, NX-Panel): MirzaBot's product limit, which it sent to 3X-UI alone; Faoxima's
  IP limit on 3X-UI and Rebecca and its HWID limit on Remnawave. A plan whose panels held its clients to different
  limits — or a Faoxima product's HWID limit on 3X-UI or PasarGuard, which this shop's connectors never send — comes
  with none, counted under what stays behind.
- **Its prices of extra traffic and time** («خرید اضافه»): no price list of its own — it sells the extras at the shop's
  prices as they stand, devices included ([Plans](Plans.md#extra-traffic-time-and-devices)), as a plan you make does.
  The other bot kept them a panel: its one price a GB or a day becomes the shop's when every panel that sold that kind
  agreed — one of a kind that does not come too —, every other panel that comes sold it as well, and you never set it
  ([settings](#settings)); the prices of panels that disagreed, and the agents' own prices of a panel, are counted under
  what stays behind.

Faoxima and MirzaBot price their agents in products of their own: one only agents saw, of the same traffic, days and
panels as a customers' product, becomes that plan's agent price — «نماینده عادی»'s over «نماینده پیشرفته»'s —, and the
services bought under it that plan's. An agents' product with no such twin comes as a plan of its own, always switched
off, and named in the report. A plan none of whose panels came over comes without a server, named in the report: give
it one before switching it on. One with a traffic limit is left off a server whose panel holds none
([Servers](Servers.md#a-server-whose-panel-holds-no-traffic-limit)), which the report names too.

A MirzaBot product is sold on one panel, or on every one but those it was hidden from, and its plan on the servers
those map to. One MirzaBot marked «ناموجود» (sold out) comes switched off, even with «پلن‌ها روشن بیایند» on — and
still renews what it sold. A Faoxima product hidden from a panel is not sold there either, while the services bought
there before still find it and renew from it, as Faoxima renewed them.

### Services

Each live service — for Faoxima, one not removed, no stock or hand-sold config, and no test whose time is up; for
MirzaBot, one not removed, no hand-sold config, and none it marked `disabled` (a test whose time was up, its client
taken off the panel); for both, one they believed gone from its panel only once it is found there (below) — on a panel
chosen in the review is found on its server by its client's name,
and **taken as it stands on the panel**: its subscription link, the traffic it used, its end and its switch. **Nothing
on the panel changes**, not even its comment. On a server that delivers configs ([what customers
get](Servers.md#what-customers-get)), its configs are read the first time its customer opens it. Then:

- with the plan it was bought from, when that plan came — found by its product's name among the products sold on its
  panel (a name may repeat, a product for each panel), or, for a product renamed or deleted since, by its traffic, days
  and panel when exactly one plan fits: renewed from it as any other;
- without one, as a [service added by its link](Service-Claims.md#renewing-one) is: its first renewal gives it a plan
  (the review counts such services). A service a MirzaBot customer built themselves («⚙️ سرویس دلخواه») always comes
  so: MirzaBot renewed it at its own prices, never a plan's;
- a free test stays a test, and the customer's own name for it comes as «نام دلخواه»;
- the reminders the other bot sent for the term it is in — of its end, of its traffic — count as sent: a customer it
  told is not told again;
- one that had ended by time or traffic comes ended, to renew, and its automatic removal counts from the import
  ([Services](Services.md#what-runs-by-itself)).

The link is the panel's own, or the server's «آدرس اشتراک» in front of its token. Where the other bot gave its customers
links through its own address (Faoxima's and MirzaBot's «لینک ساب اختصاصی»), those stop with it: the review warns of
it, and customers find the new link in this bot.

A service is left out, and named in the report, when its client is not on its panel (on a «پنل سفارشی» server, whose
list of users may come back short, a client the list does not show is read on its own before it counts as not there),
the panel gives no link for it where its server hands over the link (a server delivering configs alone takes it without
one), its customer did not come, or the shop keeps that client already for someone else (its name compared exactly; one
this customer has is linked to it). **A panel that did not answer** for three steps leaves its services for later: run
the import again once it answers.

**One the other bot believed gone from its panel** (`disabledn`: both bots set it whenever the panel answered «not
found», wrongly too, for a client's name they asked for unencoded) is looked for there all the same — only the newest
of a client's name, and none while a live service carries that name; the review counts them with the services, and
with their panel's: found, it comes as any other; not found, it is gone — counted as «تمام شده بود», with no row to
look into, and remembered so: a later import does not read the panel for it again, unless a newer backup has it live.
On a panel that does not answer, or one that does not come, it is counted as ended too, with no row, and a later
import looks for it again.

### Free tests spent

Whatever the switches, as the customers come: each free test a customer had spent there becomes a test of theirs here
— what «تعداد اکانت تست هر مشتری» counts ([the quota](Test-Accounts.md#the-quota)) —, so one who had used their
allowance gets none afresh, and one with tests left keeps as many while the shop's allowance is the other bot's (the
[settings](#settings) bring it when you never set it). MirzaBot's are its allowance less what the customer had left;
Faoxima's, those of its shop-wide allowance (while a panel gives tests on its old terms) and of each panel's own
allowance since its last reset — the panels' none while an admin gave the customer tests of their own still left. Never
more than the allowance: the tests an admin took past it, their count gone below zero there, do not count.

- Each is dated the day the test was taken, when the other bot kept it, and never later than the day before yesterday
  by the calendar, whatever the clock changes: none counts toward «سقف روزانه فروشگاه» or a daily report.
- On its panel's server, with its traffic and hours, and with its service while that lives.
- At most 100 a customer — the most the allowance may be. A reseller bot's customer's come only with «مشتری‌های
  ربات‌های نماینده».
- The report counts them under «تست‌های گرفته‌شده», a customer a line. Brought once: a later import adds none.

### Discount codes

Each code with uses and days left, its cap the uses it has left, with its limit for one customer, «فقط برای خرید
اول», its end and its note; codes are kept in capitals ([Discounts](Discounts.md#discount-codes)). A code of a name
the shop has already is left as it is, and named in the report. What it was for comes as the shop's plans, categories
and servers it maps to. One the shop's codes cannot hold as it was comes **switched off**, a note saying why: one only
for agents, only for regular customers or for some of the bot's audiences, or for one customer; one only for wallet
top-ups (the shop's codes are not taken for them); and one the other bot could never take — so it never holds for more
customers than it did. Its limit for one customer counts afresh here: the history of its uses stays behind. One whose
limits or uses are no whole number from 0 up («1,5», «0.5», «-1»), or whose end cannot be read, does not come, never
without the limit: the report names it («خوانده نشد»).

**A code none of whose plans (or categories), panels or kinds of order came does not come**: the shop's codes cannot
say «none» — an empty list is every one —, so it would hold for the whole shop the moment it was switched on. The
report names it («هیچ‌کدام از پلن‌ها، دسته‌ها، پنل‌ها یا نوع سفارش‌هایی که برایشان بود منتقل نشد؛ نیامد»), and a later
import brings it once what it was for comes.

Faoxima's codes for categories hold for those categories here — the plans filed under them, now and later — and for
the plans Faoxima listed under them beside another category first (a plan here has one category).

MirzaBot's codes are a percent off a purchase, a renewal or both — the two it asked for a code at —, of one product or
every one, on one panel or every one, each for everyone or for one audience (its customers, or one agent level). One
whose audience or kind of order it does not know — or that names no product or panel, as a column an old MirzaBot
added later leaves it, which MirzaBot never matched — it could never take: it comes switched off. One for a product or
panel it no longer has held for none, and does not come (above). It held every code to its uses and to its uses for
each customer: one whose uses are spent, or that allowed none (or none for each customer), it never took either —
counted as used up, it does not come.

### Gift codes

The shop's gift codes are spent once, by whoever has them ([Gift codes](Gift-Codes-And-Lucky-Wheel.md#gift-codes)). A
wallet code with **one use left**, switched on and not past its day comes as one of them, with its amount and last day,
under the batch «منتقل‌شده از Faoxima» (or «… از MirzaBot»). One with more uses left (or no limit), or one the other
bot kept for one customer, is named in the report — with its amount and the uses it had left, or whose it was — for you
to give by hand; so is one whose uses are no whole number from 0 up, or whose last day cannot be read. MirzaBot's have no last day, and always a limit: one with no use left is used up, never unlimited.
A code is kept as the shop keeps its own: in capitals, its hyphens dropped (`GIFT-WELCOME` comes as `GIFTWELCOME`) —
the shop drops them from what customers type too, so the code they have still redeems. It must then be Latin letters
and digits, 32 at most, and its amount within the wallet's bounds: any other is refused.

### Required channels

Only with «کانال‌های اجباری»: each channel is added as «تنظیمات ربات» adds one ([Bot settings](Bot-Settings.md#channels))
— by the chat the other bot checked membership in; Telegram is asked which chat it is, and the bot must be an admin
there. One Telegram refuses is named in the report in its words: add it by hand once the bot is an admin. One the shop
requires already is left as it is.

### Bank cards

Into the shop's card-to-card method — its first, or one made for them switched off, «کارت به کارت» —, **each card
switched off**, even in a method that is on: a card the other bot showed may be one nobody checks any more, or one it
showed to a few customers alone (as Faoxima could; the review names those). Each comes for whoever the method is
offered to: check each, give it «نمایش به» groups if it should be shown to some alone ([cards for some customer groups](Payment-Methods.md#cards-for-some-customer-groups)),
then switch it on ([Payment methods](Payment-Methods.md#card-to-card)). The shop's own cards keep their groups. Who the
method itself is offered to comes with «روش‌های پرداخت»: the customers the other bot kept from its cards on its «لیست
سیاه», or — when newcomers saw none — those it showed cards to on its «لیست سفید» ([payment methods](#payment-methods)). A number that is no
valid card's — not 16 digits, or failing the card-number check — is named in the report; a card the shop shows already
is left as it is.

### Payment methods

Only with «روش‌های پرداخت», in three stages after the cards: the methods, who may use them, and their cashback.

- **Each online gateway the other bot had switched on with its key** comes as the shop's method of that gateway, made
  through its own form ([every online gateway](Payment-Methods.md#every-online-gateway)) — **switched off**, under the
  gateway's name, its least and most amounts the other bot's, every other setting the form's default (CubePay's fee as
  the bot added it). A fraction of a Toman in a bound is rounded inward, so every whole amount the bot took is still
  taken; bounds that took no amount at all — the least above the most, a most under 1, a least over 1,000,000,000 —
  stay behind, named («حد مبلغ پرداخت با …، که در ربات قبلی هیچ مبلغی را نمی‌پذیرفت»), and the method comes without
  them; so does a least, a most or CubePay's fee that is no number («حداقل مبلغ پرداخت با …، که عدد درستی در ربات قبلی
  نداشت؛ …»): set it yourself. A method of that gateway the shop has already is linked and left as it is. From Faoxima:
  AbanGateway, AtlasPay, CubePay, Rialit, Variza and Zarinpal; from MirzaBot: AbanGateway, AqayePardakht, CubePay, Variza
  and Zarinpal. An AbanGateway comes only when the bot reached it at `abangateway.ir`, a Variza only with its webhook's
  secret, and MirzaBot's CubePay only from a MirzaBot that keeps its settings in `config` (0.9.3 and later) — before it,
  that slot held a Tronado key as well, and the review says to add CubePay yourself if the key is its.
- **Rialit** still sends its notices to the other bot: press «جایگزین کردن با آدرس فروشگاه» in its dialog before you
  switch it on ([Rialit](Payment-Methods.md#rialit)).
- **NOWPayments** comes only from a bot that keeps its IPN secret — Faoxima does; from MirzaBot, which keeps none, the
  review names the IPN secret as missing, and you add the method in «روش‌های پرداخت». It comes without a rate of its own
  (`0`: the dollar's rate in «نرخ ارز», [NOWPayments](Payment-Methods.md#nowpayments)): switch «دلار آمریکا» on before
  the method.
- **A gateway the shop has no driver for** is named under what stays behind: either bot's Plisio; MirzaBot's Tetra98,
  its rial gateway (melorinabeauty) and direct TRX payments; Faoxima's Tronado, TonPay, Tetraminator, BluPal
  (`blupal.net`, another service than the shop's Bluepal), and TRX deposits; either bot's «ریالی بدون تایید», a rial
  gateway nothing verifies.
- **Telegram Stars** are named there too: the shop has the method, but its settings do not come. Add it yourself in
  «روش‌های پرداخت» ([Telegram Stars](Payment-Methods.md#telegram-stars)).
- **TRX sent straight to a wallet** (MirzaBot's direct TRX payments, Faoxima's TRX deposits) does not come either. The
  shop has a method of its own for it, with other rules: add it yourself, with your address
  ([TRON](Payment-Methods.md#tron)).
- **Card to card**: the method the cards stage made ([bank cards](#bank-cards)) takes the other bot's least and most
  amounts and its help in words («توضیحات برای مشتری»), each where it has none; the shop's own card method is left as it
  is. A help in a picture or video, or longer than 1000 characters, stays behind, and so does an automatic approval of
  receipts: «تایید خودکار» stays blank. Settings the method's form refuses are named in the report; the method still
  takes its customers' rules and its cashback. When every card fails the card-number check, no card method is made, so
  no card rule, setting or cashback comes either; with «کارت‌های بانکی» off, none of them comes — not onto the shop's own
  card method either.
- **Who may use it** («دسترسی به روش‌های پرداخت», [who may use a method](Payment-Methods.md#who-may-use-a-method)):
  while the other bot showed its cards to newcomers, a customer it kept from them goes on the card method's «لیست سیاه»;
  while it showed newcomers none, those it showed cards to — its card-to-card on — go on the method's «لیست سفید»
  instead: only on a card method this import made, still switched off, and not while this shop sends card payments to
  support's private chat — an allow opens a switched-off method to them; else they are counted as «لیست سفید فقط روی روش
  کارت به کارتی می‌آید که خود انتقال ساخته، آن هم وقتی پرداخت‌ها به پیوی پشتیبانی نمی‌رود». A block goes onto the card
  method whichever it is, the shop's own too: a customer the other bot kept from its cards is kept from the shop's. A
  Faoxima customer it kept from every card it could have shown them goes on the «لیست سیاه» either way; one kept from some
  cards alone stays behind. Each rule's note says why («در Faoxima این روش پرداخت به او نشان داده نمی‌شد»), and a customer on a
  list of the method already keeps their place. With «روش‌های پرداخت» off none of it comes, and every card switched on
  is shown to them too.
- **Cashback** («کش‌بک», [Cashback](Loyalty-Cashback-And-Draws.md#cashback)): each way of paying's percent comes as a
  rule on its method — **switched off** — for purchases, renewals and extra traffic and time (Faoxima's for those its
  scope named); the renewals' as a rule for everyone on renewals, and an agent level's above it as a rule of its group
  (with «گروه‌ها»). Here a rule on a method is earned only by an order paid with that method itself — never a wallet
  top-up nor a purchase from the wallet, as the old bots paid it. Their top-up cashback stays behind, as does one only
  for a first payment or for newcomers, and the customers' renewal cashback while an agent level had less (a rule for
  everyone reaches agents too); and a percent that is no number is named («درصد کش‌بک …، که عدد درستی در ربات قبلی نداشت؛
  …»): make its rule yourself. The shop's own cashback switch is never touched; a rule alike in all of it is linked.
- **A rule whose method is not in the shop** — it did not come, or you deleted it after an import — is counted as «روش
  پرداختش در فروشگاه نیست (نیامد، یا بعد از انتقال حذف شد)», a customer's rule and a cashback rule alike.

### Settings

Only with «تنظیمات ربات»: the other bot's settings the shop has a home for, each through its own card's form in
«تنظیمات ربات», the card's other fields as you have them — and **only while you never set it**. One you saved (a card's
save keeps every field of it), or any of a feature you run already (its switch on), is yours: counted as «در فروشگاه از
قبل تنظیم شده بود؛ عوض نشد», never changed — and so is a field your own choice on the card hides. Your settings are read
afresh as each card is written: a card you save while the import runs is never replaced. A setting still at its
default counts as never set, in a shop already running too — its renewal methods, the newcomers' topic, the removal of
ended tests, the service usernames' pattern —: none of these gives money or access. One the card
refuses is named in the report with its words, and holds back only the fields tied to it; the rest of the card still
comes. **A switch that gives money or access is never switched on**: the tests', the removal of ended services', the
custom service's, the referral program's, the draw's and the phone rule's stay as you have them, their figures brought
for you to switch them on, and the review lists them. A figure past the shop's most — the days of a reminder or of a
removal, the tests' allowance, the custom service's least and most — comes at the nearest the shop takes, the review
saying «به جای … ربات قبلی» where it lists it; money the shop cannot take does not come, and a warning lists it: a
commission over 100%, a referrer's gift over 10,000,000, a draw's prize outside 1,000 to 100,000,000 (the whole draw
stays behind then), a custom service's prices outside 1 to 100,000,000 or its least above its most, an extra's price
over 100,000,000.

- **Reminders** ([Bot settings](Bot-Settings.md#reminders)): the days before an end; the traffic reminder comes switched
  off, so the services brought are not all told at once — the other bot reminded at so many GB left, which does not
  come: set its percent («بعد از مصرف چند درصد حجم»), then switch it on.
- **Ended services** ([ended services](Bot-Settings.md#ended-services)): how long after its end a service is removed,
  its days as hours.
- **Free tests** ([Test accounts](Test-Accounts.md#the-shops-rules)): «تعداد اکانت تست هر مشتری», the allowance a
  newcomer had there — Faoxima's only while a panel gave tests on its shop-wide allowance —, and whether ended tests
  were removed.
- **Renewal** ([renewal](Bot-Settings.md#renewal)): the one method every panel renewed by, offered alone and as the
  default; panels that disagreed bring none, and the review says which.
- **Service usernames** ([service usernames](Bot-Settings.md#service-usernames)): the pattern every panel open to sales
  named its clients by, or the name the customer types; panels that disagreed bring none, nor does Faoxima's «آیدی
  عددی», which names every service of a customer alike.
- **Custom service** ([Custom services](Custom-Services.md#setting-it-up)): a price a GB and a day, and the least and
  most of each, on the servers of the panels that sold it — when every one of them agreed, in plain Toman (Faoxima's
  prices by the duration's tariff or the dollar's rate do not come).
- **Extras** ([extras](Bot-Settings.md#extra-traffic-time-and-devices)): whether extra traffic and time were sold — the
  shop's one switch for them, on when any panel sold either (with no panel, as the other bot's switches said) —, and what
  customers paid for one GB («قیمت هر گیگابایت (تومان)») and one day («قیمت هر روز (تومان)»). The shop keeps one price
  of each for every plan, so a kind's price comes only when every panel that sold it charged the same and every other
  panel that comes sold it too: one price here would sell it on that panel's plans and services as well. A
  panel sold it when its switch was on (Faoxima's own switch for that panel first, else the shop's), the panel was not
  closed to renewals and extras, and its price was above 0; a panel that does not come and did not sell it is left
  out. Panels that disagreed bring no price of that kind: the review names them with their prices — «نمی‌فروخت» for one
  that did not sell it — and points to «تنظیمات ربات › خرید اضافه». A price over 100,000,000, the shop's most, does not
  come either, listed with the settings outside the shop's bounds. In MirzaBot, an extra-days switch it never saved
  reads as on, an extra-traffic one as off. Like every setting, the switch and the prices come only while you never
  set the extras: then they hold for every plan without a price list of its own — the plans you made yourself too.
- **In Toman**: the custom service's and the extras' prices come with their list's «ارز قیمت» set to Toman. While the
  shop keeps that list in another currency ([Exchange rates](Exchange-Rates.md)), its prices do not come — they would be
  read in that currency —, and the report names each: «این قیمت به تومان است و «ارز قیمت» همین بخش در فروشگاه دلار آمریکا
  است؛ منتقل نشد تا با ارز دیگری خوانده نشود.». Plans come priced in Toman too.
- **Referrals** ([Referrals](Referrals.md)): the commission's percent of a purchase while it paid one — on the first
  alone when it did so, none on a renewal —, and the referrer's gift as someone joins.
- **The nightly draw** ([the nightly draw](Loyalty-Cashback-And-Draws.md#the-nightly-draw)): as many winners as it gave
  prizes, each the first one's prize to the wallet — here every winner gets the same —, agents left out unless it let
  them in. Its hour does not come, nor the customers' points.
- **Support** ([general](Bot-Settings.md#general)): the @username customers were sent to, while it showed it them.
- **The phone number** ([general](Bot-Settings.md#general)): when it asked for one, «تایید شماره موبایل» comes ready —
  at a purchase, a free test and a card-to-card payment, Iranian numbers alone when it took no other — but off: here it
  is asked on the website and in the mini app too, and a customer whose number did not come (a foreign one, or with
  «شماره موبایل‌ها» off) would have to send it again. Switch it on in «تنظیمات ربات › عمومی» once you have looked.
- **Reports** ([Report group](Telegram-Group.md#the-topics)): whether the report group heard of each newcomer — the
  topic «کاربران جدید».

Never: the bot's own switch, its texts, keyboards and languages, its report group — connect this bot to the same group
(or a new one) yourself ([Report group](Telegram-Group.md#connecting-it)) —, its lucky wheel — the review gives its
prize and odds; the shop's wheel has cells you make ([the lucky wheel](Gift-Codes-And-Lucky-Wheel.md#the-lucky-wheel)) —, and the switches
of features the shop has no match for, which the review names (rules to accept before use, an admin's approval of
newcomers, bulk buying, changing a service's location, debt settlement, Faoxima's limits on referrals and the like).
Each setting comes once: a later import leaves your change of it alone.

### Tutorials

Only with «آموزش‌ها»: each guide of the other bot's «📚 آموزش» becomes a guide of «آموزش» ([Tutorials](Tutorials.md)),
through its own editor, **switched off** — check it in «ربات › آموزش‌ها», then switch it on.

- **Its device** is its category while the other bot listed guides by category, else «📚 آموزش‌ها»; a device of exactly
  that name the shop has is used as it is, any other is made (it shows once one of its guides is switched on; a guide
  the editor refuses takes back a device made for it). A guide of exactly that title on that device is the shop's, left
  as it is; a second guide of the other bot's with one title on one device (or one only after the 64-character cut), or
  a name the shop holds in another form (another emoji, other letter case), comes numbered «(۲)» with its own words.
- **Its steps** are the other bot's description — in plain words where Telegram would refuse its HTML. Faoxima's app
  link comes as an install link; MirzaBot's app links («🔗 لینک دانلود برنامه») come as a guide each, on a device of
  that name. An install link the editor refuses is named in the report.
- **A guide's picture, video or file stays behind**: only the other bot could send it — a Telegram file belongs to the
  bot that has it, and its database never says which bot that was. The review counts them: add each again in the
  guide's «رسانه‌ها».

### Support tickets

Only with «تیکت‌ها»: each conversation of the other bot's support — one customer's tracking code (two customers whose
codes match are two tickets) — becomes its customer's ticket
([Support tickets](Support-Tickets.md)), as history, quietly: **nobody is told**, the report group hears nothing, and
nothing lands in «در انتظار پاسخ».

- It comes «پاسخ‌داده‌شده» when support wrote last in it and the other bot left it answered, else closed; one still
  waiting for an answer comes closed too — the review counts them, with one the other bot marked answered though the
  customer wrote last — and «باز کردن دوباره» reopens it.
- A conversation longer than a ticket holds (200 messages) brings its latest 200; the report names the cut.
- Its messages keep their times; its subject is Faoxima's own, else the customer's first message, else its department's
  name. Departments themselves do not come.
- Faoxima's pictures and videos are «[تصویر]» and «[ویدیو]» in their place: their files stay behind.
- A conversation whose customer did not come is named in the report («مشتری‌اش منتقل نشده بود»), unless the customer
  was deleted from the shop since, or is a reseller bot's customer you left out: those two are only counted.

### Premium emoji

Only with «ایموجی‌های پرمیوم», and only from Faoxima — MirzaBot keeps no such list: Faoxima's premium emoji of its texts
join «ایموجی پرمیوم متن‌ها» ([premium emoji in every text](Bot-Texts-And-Keyboards.md#premium-emoji-in-every-text)) and
the editors' picker. Its switch stays as you keep it — the review says when Faoxima had it on —, and a plain emoji you
gave a premium one already keeps yours, even one you set while the import was running.

### Things deleted since

Codes, gift codes, cards and channels are known by their code, number or link; servers by the panel's address, whatever
the other bot called it. Whatever an import brought is brought once: a customer, a service, a plan, a group, a code, a
card, a channel, a payment method, a customer's rule on one, a cashback rule, a guide, a ticket or a premium emoji you
deleted from the shop since stays deleted — a later import counts it as «بعد از انتقال قبلی از فروشگاه حذف شده بود؛
دوباره آورده نشد» and brings nothing of it, a deleted customer's balance, services, tests, rules on the payment methods and tickets included. A
setting, too, comes once: your change of it since stays, and so does a premium emoji you gave another. The exceptions
are what something new needs to sit in — a category or a tutorials' device is made again for a plan or a guide that
comes, and the card-to-card method for a card not brought before, the shop having none — and a server: choose
«افزودن به‌عنوان سرور تازه» for its panel again and it is added again.

## What stays behind

- The payment history, the history of the wallets (Faoxima's), of the services' renewals and extras and of the codes'
  uses — a code's limit for one customer counts afresh here.
- The other bot's resellers' bots — and, unless chosen, their customers —, and those customers' wallets, which the
  resellers' bots keep in their own files, not in the database.
- Stock and hand-sold configs, and services on panels the other bot no longer has.
- Services on panels the import brings none from — Faoxima's Guard (the older GuardCore), WGDashboard and JovadPanel panels, MirzaBot's
  Marzneshin, WGDashboard, IBSng, MikroTik and the rest —: their customers and balances still come.
- Payments still on their way, requests to delete a service or have money back, and Faoxima's queued renewals: settle
  them there before the last backup ([warnings](#what-stays-behind-and-warnings)).
- The panels' prices of the extras that do not become the shop's — every panel that sold a kind, when the panels
  disagreed (one that comes not selling it among them), and the agents' own prices of a panel —, and the
  products' options no plan keeps: a device limit its panels held apart (or Faoxima's HWID limit on 3X-UI or PasarGuard),
  one purchase each, only for customers who never bought (MirzaBot's), traffic reset on a schedule.
- Gateways the shop has no driver for (Plisio and the unverified «ریالی بدون تایید» among them), MirzaBot's NOWPayments, a
  gateway without a value its form needs, payment bounds that took no amount or are no number, a CubePay fee that is no
  number, card-to-card's automatic approval and a help in pictures, AbanGateway's daily cap, cashback on top-ups or only for a first payment or newcomers, the regular
  customers' renewal cashback while an agent level had less, and Faoxima's cards shown to chosen customers alone or
  kept from some customers ([payment methods](#payment-methods)).
- The bot's texts, keyboards and languages, its report group and lucky wheel, the customers' points, and the settings
  of features the shop has no match for ([settings](#settings)).
- The guides' pictures, videos and files ([tutorials](#tutorials)), and the support departments.

Keep a copy of the other bot's database for any of it.

## The report

When an import ends — done, failed or cancelled — its report opens: «انتقال تمام شد», «انتقال انجام نشد» or «انتقال
لغو شد», from what and when, and who started it. A failure says why, and whether anything was written before it.

- **What each kind came to** — customers, wallet balances, customer groups, servers, categories, plans, services,
  discount codes, gift codes, channels, cards, and «تست‌های گرفته‌شده», «روش‌های پرداخت», «دسترسی به روش‌های پرداخت»,
  «کش‌بک», «تنظیمات ربات», «آموزش‌ها», «تیکت‌ها» and «ایموجی‌های پرمیوم» —: «تازه» (made), «از قبل بود» (found in the
  shop — the shop's own, or brought by an earlier import — and left as it is) and «نیامد» (left out).
- **«آنچه نیامد»** — the reasons with how many each, then the things themselves, 50 a page, narrowed to a reason with
  «دلیل»: which thing (the other bot's own key for it — for a setting, its own name in the other bot) and what finds it
  — a client's name and its server, a code, a card, the panel's or Telegram's words.

Some reasons are only counted, with no list, since there is nothing to do about them:

- your own choice: «انتخاب نشده بود», «پنلش منتقل نشد», «از ربات‌های نماینده؛ انتخاب نشده بود», and «بعد از انتقال قبلی
  از فروشگاه حذف شده بود؛ دوباره آورده نشد» for what you deleted since;
- yours already: «در فروشگاه از قبل تنظیم شده بود؛ عوض نشد» — a setting you set, a premium emoji you gave another;
- over in the other bot: «استفاده‌هایش تمام شده بود», «مهلتش گذشته بود», «تمام شده بود»;
- a customer's rule or a cashback rule without its method: «روش پرداختش در فروشگاه نیست (نیامد، یا بعد از انتقال حذف
  شد)»; and a «لیست سفید» left to you: «لیست سفید فقط روی روش کارت به کارتی می‌آید که خود انتقال ساخته، آن هم وقتی
  پرداخت‌ها به پیوی پشتیبانی نمی‌رود».

The rest, each thing named:

| The report says | Why, and what to do |
|---|---|
| «روی پنلش پیدا نشد» | Its client is not on the panel: deleted there, or on another panel |
| «پنلش جواب نداد» | The panel did not answer for three steps, or refused (why, in the detail — on a non-sudo Marzban admin's server, another admin's users are refused with what to do): run the import again once it answers |
| «پنل لینک اشتراکی برایش نمی‌دهد» | The panel gave no subscription link for the client, on a server that hands over the link. Turn its subscription service on, or make the server's «تحویل سرویس» «کانفیگ» ([what customers get](Servers.md#what-customers-get)), then run the import again |
| «این سرویس از قبل برای مشتری دیگری در فروشگاه هست» | The shop keeps that client already, for another customer — on this server or another of the same panel (the same address); its service's number in the detail |
| «مشتری‌اش منتقل نشده بود» | Its customer did not come (no Telegram id, say) — a service, a customer's tests or rule, a ticket |
| «پنلش به‌عنوان سرور اضافه نشد» | Adding the panel was refused, or it did not answer (why, in the detail); its services stayed behind. Add it in «سرورها» — a self-signed certificate with «بررسی گواهی TLS» off —, then run the import again choosing it |
| «هیچ‌کدام از پنل‌هایش منتقل نشد؛ پلن بدون سرور آمد» | The plan came without a server, switched off: give it one |
| «فقط برای نماینده‌ها بود؛ خاموش آمد» | A plan only the other bot's agents saw, switched off |
| «کدی با همین نام از قبل در فروشگاه هست» | A discount or gift code of that name is the shop's already |
| «هیچ‌کدام از پلن‌ها، دسته‌ها، پنل‌ها یا نوع سفارش‌هایی که برایشان بود منتقل نشد؛ نیامد» | A discount code not made: none of its plans (or categories), panels or kinds of order came, and the shop's codes cannot hold «none» ([discount codes](#discount-codes)). A later import brings it once they come |
| «کد هدیه چندبارمصرف است و کدهای هدیه اینجا یک‌بارمصرف‌اند» | Give it by hand — the uses it had left are in the detail |
| «فقط برای یک مشتری بود و کدهای هدیه اینجا مال هر کسی است که کد را دارد» | Give it to that customer by hand — whom, in the detail |
| «کانال اضافه نشد» | Telegram's words in the detail: make the bot an admin of the channel, then add it in «تنظیمات ربات» |
| «شماره کارت معتبر نیست» | Not 16 digits, or failing the card-number check: add the right number by hand |
| «روش پرداختش منتقل نشد» | The card-to-card settings, while the shop has no card method for them (the one an earlier import made, deleted since, say): add the method and its cards, then the settings, by hand |
| «شناسه تلگرام معتبر ندارد» | A customer the other bot kept without a Telegram id |
| «فروشگاه آن را نپذیرفت» | The shop's own form refused it — a plan's, a category's or a group's (a name the shop holds in another form among them), a code's, a card's, a payment method's, a cashback rule's, a setting's card, the tutorials' editor (an install link, the shop's devices full), the premium emoji's —: its words in the detail. Or a part of it alone was left out: a customer's own discount that is no percent from 1 to 100, the ban or the admin's role of your own Telegram account, a ticket's messages before its latest 200 |
| «خوانده نشد» | What the other bot kept there makes no sense, so it is never guessed at: [below](#rows-that-could-not-be-read) |
| «نوشتنش ناموفق بود؛ جزئیات در لاگ برنامه است» | Something the shop did not expect: the app's log has it ([Running in production](Running-In-Production.md#health-and-logs)) |

### Rows that could not be read

«خوانده نشد» names what the other bot kept in a way no one can tell the meaning of. Guessed at, a plan would come free or
unlimited, and a code would hold for ever: so it is left out for you to make by hand, except where the table says more.

| What | It could not be read when |
|---|---|
| A plan | Its price, traffic, days or device limit is no number («1,5», «2x»), is below zero, or is above zero and under the least a plan keeps: 1 Toman, 0.01 GB, 1 day, 1 device |
| A discount or gift code | It has no code — it is then named by its row's number there («#12») —, a limit or a count of its uses is no whole number from 0 up («0.5», «-1»), or its end is no date |
| A service | It has no client name to look for on the panel |
| A customer's wallet | The balance is no number («12x»). The customer comes, with an empty wallet: add the balance on their page |

«حذف گزارش» deletes the report alone: what came stays, and a later import still knows it. «انتقال تازه» goes back to
the start, where «انتقال‌های قبلی» lists the imports that ended — when, from which bot, how — each with its «گزارش».

## Running it again

An import can be run again — from a newer backup, or the same — and brings only what is new: whatever an earlier import
brought is known by the other bot's own key for it, and not brought twice — nor brought back once you deleted it
([things deleted since](#things-deleted-since)). So, while the other bot still sells, import once to look the shop over,
then stop the other bot, take its last backup and import again. A balance is credited once, and a thing that came is
not updated (a customer's later balance, a plan's new price, a code's uses since); a balance that did not come the
first time, its switch off, comes once it is on, and so does what was learnt of a customer since — that they bought
there. Likewise an agent who came while «گروه‌ها» was off joins their group once it is on — once: one you take out of
it stays out. A customer who merged two accounts of theirs on the website since is the account that stayed: their
balance, services and referrals come to it. The services of a panel that did not answer, or of one added since, come
with the next run, and so does a discount code whose plans or panels come then. A setting comes once: a later run
leaves it as you have it, and brings only those you have still never set.

**Keep the other bot's last backup file** — on your computer, not only in its report channel. What stays behind today
(services on a panel AmoBot cannot reach yet, say) can come with a later version of AmoBot, but only from that file: the
import deletes its own copy of the old bot's data, and the panels' passwords and the gateways' keys in it, once it ends.
Run it again from that file then, and only what is new comes.

## After the import

1. **Mark the inbounds** «فروش» on each server the import added ([inbounds](Servers.md#inbounds)): a new server's
   inbounds come not for sale, and its plans sell on the marked ones. A server of a panel the other bot had closed to
   sales comes switched off: switch it on when it should sell. Its free tests' terms came switched off: switch
   «اکانت تست روی این سرور» on where tests should be given.
2. **Check the plans** — prices, servers, categories — and switch them on («فروشگاه ›
   پلن‌ها»), giving a server to the ones that came without.
3. **Check the payment methods** («فروشگاه › روش‌های پرداخت»): the bank cards the import brought, switching on those
   customers should see; the card-to-card method itself, when the import made it — while its «لیست سفید» holds the
   customers the other bot alone showed cards to, switching it on shows it to everyone —; each gateway's keys and fee,
   Rialit's «جایگزین کردن با آدرس فروشگاه» first, then its switch; and the cashback rules, switched off.
4. **Switch on what came off** once you have looked at it: free tests, the removal of ended services, the custom
   service, the referral program, the nightly draw, «تایید شماره موبایل» and the traffic reminder, its percent set
   first ([settings](#settings)); the guides in
   «ربات › آموزش‌ها», with their pictures and videos added again ([tutorials](#tutorials)); «ایموجی پرمیوم متن‌ها».
5. **Go through «آنچه نیامد»** in the report: the codes and channels to add by hand, the services to look for — and,
   in «پشتیبانی», the tickets that were still waiting for an answer, which came closed.
6. **Keep the customers' chat**: once the other bot is off, give AmoBot the same bot's token
   («تنظیمات پنل › ربات تلگرام») and press «ثبت Webhook» — customers find this shop where the other bot was, the other
   bot gets nothing more, and its referral links bring referrals here ([referrals](#referrals)). Another bot is a new
   chat: tell the customers of it. Connect the report group to this bot too ([Report group](Telegram-Group.md#connecting-it)).

The sync reads every service from its panel within a quarter of an hour («همگام‌سازی سرویس‌ها»,
[the task schedule](Running-In-Production.md#the-task-schedule)).

## The import's own data

The uploaded file, its unpacked dump and the database's connection are deleted once the reading ends; the copy read and
the panels' connections — the other bot's passwords and keys among them — as the import ends, done, failed or
cancelled. An import left open and untouched for 7 days is cancelled, and deleted with them, by «پاک‌سازی انتقال‌ها», a daily task of
«زمان‌بندی کارها» ([the task schedule](Running-In-Production.md#the-task-schedule)), which also deletes the files left in
`storage/imports/` by an import a restore took away. The report stays until you delete it, and what the imports brought
is remembered for good. The whole installation's backup holds the reports and what imports brought, never the copy of
the other bot's data; an import still open comes in it as it is stored — its panels' connections and the database it
reads among it, encrypted ([Backups](Backups.md#what-a-backup-holds)).

An owner whose host has a shell may also work an import's steps from it: `php bin/console import:run <id>`
([Console commands](Console-Commands.md)) — never needed.

## When it is refused or fails

| The page says | Why |
|---|---|
| «فایل پشتیبان ربات قبلی را انتخاب کنید.» | No file came with the request: choose it again |
| «حجم این فایل … است؛ هاست فایل بزرگ‌تر از … را نمی‌پذیرد. …» | Larger than the host takes in one upload: the page did not send it. Zip it, or raise the host's PHP limits ([Backups](Backups.md#limits)) |
| «فایل بزرگ‌تر از چیزی است که هاست می‌پذیرد (…)؛ …» | The same, said by the host where PHP does not tell its limit |
| «این فایل، پشتیبان دیتابیس نیست؛ …» | No SQL dump, nor a zip or a gzip of one |
| «در این فایل zip هیچ فایل .sql پیدا نشد.» | A zip without a `.sql` in it |
| «این فایل zip رمز دارد؛ …» | Its `.sql` is behind a password — a backup of a MirzaBot before 0.1.6, say: open it with its password and upload the `.sql` inside, or export the database |
| «افزونه zip روی این هاست فعال نیست؛ …» | The host's PHP cannot open a zip: upload the `.sql` inside it, or a `.gz` of it |
| «این فایل فشرده باز که شود از … بزرگ‌تر است؛ …» | It unpacks to more than 1 GB — far more than a bot's database |
| «فضای خالی هاست برای نگه داشتن و باز کردن این فایل کافی نیست؛ …» | Keeping and unpacking it would leave less than 256 MB of the host's disk free |
| «این فایل ناقص است یا خراب شده و تا آخر خوانده نشد؛ …» | Cut short or damaged — an upload broken off, a dump that ends half-way through a statement, a row of more than 16 MB: take the backup again. |
| «یک ردیف داده‌های ربات قبلی از سقفی که دیتابیس این هاست در یک دستور می‌پذیرد (max_allowed_packet) بزرگ‌تر است؛ …» | A row — of the backup or of the other bot's database — larger than this host's database takes in one statement (its `max_allowed_packet`), which a new backup does not mend: ask your host to raise it, then try again |
| «این فایل بیش از ۱٬۰۰۰ جدول دارد؛ فقط پشتیبان دیتابیس ربات قبلی را بارگذاری کنید، نه همه دیتابیس‌های هاست.» | A dump of more than 1,000 tables — a whole host's databases: upload the bot's own database alone |
| «این فایل فقط داده‌های جدول‌ها را دارد، بدون ساختارشان (…)؛ …» | An export of the data alone: export again with the tables' structure, or upload the bot's own backup |
| «این داده‌ها مال … نیست؛ جدول‌هایی که این ربات دارد پیدا نشد (…).» | Not that bot's database, nor another's AmoBot reads, or not the whole of it: the tables looked for are named |
| «این داده‌های … است، نه …؛ …» | Another bot's data, one AmoBot reads too — Faoxima's with MirzaBot picked, say, or MirzaBot's with Faoxima: the import fails; start again with «انتقال تازه», picking the bot it names |
| «این داده‌ها مال … نیست.» | The bot's tables, with the marks of a relative of it AmoBot does not read — another fork of MirzaBot, say |
| «آدرس سرور دیتابیس ربات قبلی را وارد کنید.» · «آدرس سرور دیتابیس درست نیست؛ …» | «هاست» empty, or not a host's name or IP alone |
| «پورت باید عددی بین 1 تا 65535 باشد.» | — |
| «نام دیتابیس ربات قبلی را وارد کنید.» · «نام کاربری دیتابیس را وارد کنید.» | — |
| «افزونه pdo_mysql روی این هاست فعال نیست …» | The host's PHP cannot speak to MySQL: upload a backup instead |
| «اتصال به سرور دیتابیس برقرار نشد؛ …» | The address or port is wrong, or the database's server is out of reach or refuses this host (*Remote MySQL*) |
| «نام کاربری یا رمز دیتابیس پذیرفته نشد.» | — |
| «این کاربر به این دیتابیس دسترسی ندارد.» | The user has no rights on that database |
| «دیتابیسی با این نام روی این سرور نیست.» | — |
| «این دیتابیس هیچ جدولی ندارد.» | — |
| «خواندن دیتابیس ربات قبلی نیمه‌کاره ماند (…)؛ …» | The connection broke off while it was read, or a query took more than 20 seconds: start again |
| «ربات قبلی را از فهرست انتخاب کنید.» | No bot of the list was chosen |
| «یک انتقال دیگر در جریان است؛ اول آن را تمام یا لغو کنید.» | Another import is open — another tab's, say: the page shows it |
| «نسخه تازه همین حالا در حال نصب است؛ …» · «یک بازگردانی همین حالا در جریان است؛ …» | An update is being installed or a backup restored: the import waits for it, and goes on from where it stopped |
| «این انتقال دیگر در این مرحله نیست؛ …» | It moved on meanwhile — started, cancelled or ended, in another tab, say: the page reads it again. A cancel that comes too late changes nothing, and the report stays |
| «این انتقال هنوز تمام نشده و گزارشش حذف نمی‌شود؛ …» | Only the report of an import that ended is deleted: cancel this one first |
| «آنچه این انتقال از آن خوانده می‌شد دیگر در دسترس نیست؛ …» | The uploaded file is gone before it was read: cancel the import and start again |
| «داده‌های خوانده‌شده ربات قبلی دیگر در دسترس نیست؛ انتقال را از نو شروع کنید.» | The import's copy of the other bot's data is gone — a restore of the whole installation's backup empties it |
| «داده‌های ربات قبلی در این مرحله خوانده نشد و انتقال نمی‌تواند ادامه پیدا کند؛ …» | The other bot's data is not as AmoBot expects it: the app's log has why ([Running in production](Running-In-Production.md#health-and-logs)) |
| «این نسخه دیگر انتقال از این ربات را ندارد.» | This version of AmoBot no longer reads that bot |
| «این انتقال با نسخه قبلی فروشگاه خوانده شده و چیزهایی که این نسخه منتقل می‌کند در آن خوانده نشده؛ پشتیبان را با «انتقال تازه» دوباره بخوانید (اگر این انتقال هنوز باز است، اول «لغو انتقال» را بزنید). آنچه تا اینجا آمده دوباره نمی‌آید.» | The import was read, or was still being read, before AmoBot was updated, so what this version brings was never read: refused at its start, or failed if it was reading or writing across the update. Cancel it if it is still open, then read the backup again with «انتقال تازه» — what came stays, and does not come twice |
| «برای سرویس‌های این پنل انتخاب کنید: …» | A panel with services and no choice |
| «این پنل را نمی‌شود به‌عنوان سرور تازه اضافه کرد؛ …» | The other bot kept no way into it: choose a server, or leave it |
| «سرور انتخاب‌شده دیگر نیست؛ …» | The server chosen was deleted meanwhile |
| «این سرور با کانکتور دیگری کار می‌کند؛ …» | A server of another kind of panel |

## Watch out for

- **Customers are told nothing.** Tell them yourself — the new bot, if it is one, and that their services go on.
- **Stop the other bot first.** What customers do there after the backup you import — a top-up, a code redeemed, a new
  service — comes only with an import of a newer backup, and a balance that came never changes again.
- **A Marzban panel wants a sudo admin**: another admin sees only the users it made, and the import reports the rest
  ([Servers](Servers.md#marzban)).
- **A panel with a self-signed certificate** is not added by the import, which checks the certificate: add it in
  «سرورها» with «بررسی گواهی TLS» off, and choose it in the review.
- **Keep a copy of the other bot's database**: its history stays behind.

## For developers

A bot AmoBot reads is a migrator, a driver of a family of its own: it reads the other bot's tables and translates them
into the import's records, and the core writes everything ([Drivers](Drivers.md#a-migrator)). How an import is read,
reviewed and written: [Architecture](Architecture.md#imports).

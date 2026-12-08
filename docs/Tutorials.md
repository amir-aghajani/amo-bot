[فارسی](fa/Tutorials.md)

# Tutorials

«ربات › آموزش‌ها», in both panels, and «⚙️ مدیریت › 🤖 ربات › 📚 آموزش‌ها» in the bot: how customers connect, device by
device — the apps to install on each, every app's steps, where it is downloaded, the address that hands it a service's
link (the mini app's «اتصال سریع»), and pictures, videos and files to show it. The bot's «📚 آموزش», the mini app's
«آموزش» and the shop's website all show the same. Every shop has its own — the main one and each agent's —, and every
shop starts with [the defaults](#the-defaults).

## What customers see

- **In the bot**, «📚 آموزش» shows the intro — the bot text «آموزش» ([Bot texts and keyboards](Bot-Texts-And-Keyboards.md))
  — with a button for every device customers can see (switched on, with a guide switched on), two a row, in your order;
  a device's premium emoji is its button's icon. A device opens its name, its note and «یک برنامه انتخاب کنید تا آموزش
  نصب و اتصال آن را ببینید:» (the text «برنامه‌های یک دستگاه») with a button for each of its guides switched on — ⭐
  before the featured one — and «⬅️ بازگشت». A guide's tap is answered «⏳ در حال فرستادن آموزش…» (a bot text you may
  reword), and a second tap — of it or of another guide — while it is still being sent with the same popup, nothing
  sent: one guide at a time to a chat. A guide comes as its
  pictures and videos first (two to ten go as one album), its GIFs and files one by one, then one message: its title in bold, its steps, a button for each install link
  and each link item, and «⬅️ بازگشت», which turns that message back into the device's screen. The device's screen gives
  way to the guide, so the chat keeps one screen to move through. An item that fails to go is left out and the rest
  still come — so is a file the bot is uploading for another chat at that very moment, which goes by its Telegram file
  id from then on —; should Telegram turn a link button down, the steps still come, with «⬅️ بازگشت» alone. Before a
  guide's first upload the chat sees Telegram's «sending a photo…» (or video, or file); a chat that blocked the bot gets
  nothing uploaded. A button of an old screen whose device or guide was
  deleted or switched off since says «این آموزش دیگر در دسترس نیست.» and shows the list as it is now. With no device to
  show, «📚 آموزش» is the intro alone, as it was before 0.11.1.
- **In the [mini app](Mini-App.md)**, «آموزش» (on the home's shortcuts, in «حساب من» and in «پشتیبانی») shows the intro,
  then the devices as tabs — the customer's own device first and open (one device is a heading) —, the device's note and
  its guides as cards: ⭐ «پیشنهادی», the steps, the pictures in a row (a tap shows one whole), each video with its player,
  GIFs playing silently on a loop, files saved through Telegram's download, link rows, the install links, and the way to
  «اتصال سریع» in «سرویس‌های من». A file only the bot holds is a row saying to see it in the bot («این ویدیو را در ربات
  ببینید»).
- **«اتصال سریع»**, on a service's page in the mini app, is a tile for every app whose guide has
  [an import address](#quick-connect-addresses) — the apps of the customer's device first, each app once, with the
  devices it runs on. A tap opens a small page of the shop's in Telegram's browser ([below](#quick-connect-addresses)),
  whose button hands the service's link to the app; when the app did not open, the page says to install it and tap
  again. While no guide has an address, the page says to copy the link above and add it in the app, with
  «آموزش اتصال».
- **On the website**, what its developer builds from `GET /tutorial` ([Store API: the shop](Store-API-Shop.md#the-tutorial)).

Each shows what it can: a link item's caption only in the mini app and on the website (in the bot a link is a button),
a file only the bot holds only in the bot.

## Devices, guides and media

| Level | What it is | What it has |
|---|---|---|
| Device («دستگاه») | A button under «📚 آموزش»: «🤖 اندروید» | A name, 64 characters — a plain emoji may lead it, and a premium emoji may stand for that emoji —; its kind (Android, iPhone and iPad, Windows, Mac, Linux, TV or another), which the mini app puts the customer's own device first by and draws its icon from, never shown as text; a note above its guides (formatted, 1024 characters as shown); its switch and place |
| Guide («آموزش») | Usually one app on that device: v2rayNG | A title, 64 characters, one of its kind on its device, with a premium emoji as the device's; its steps (formatted, 4096 characters as shown); up to 6 install links (a button's label of 32 characters and a web address, below); its [import address](#quick-connect-addresses); ⭐ «پیشنهادی»; its switch and place |
| Media («رسانه») | A guide's pictures, videos, GIFs, files and links ([below](#media)) | Up to 10 a guide, in order; a caption (formatted, 1024 characters as shown); a link's web address and button label (64 characters; «🎬 دیدن ویدیو» when left blank) |

The note, the steps and the captions are written as the bot texts are: as a customer should see them — bold, italics,
links, premium emoji — or as Telegram's HTML. A shop has 20 devices at most, a device 30 guides.

**Web addresses** — an install link's and a link item's — are written whole, with `https://` or `http://`, go to a
domain (`example.com`; not `localhost`, not an IP address), carry no name and password, and hold no space or invisible
character (a Persian word's half-space in the path is fine): Telegram refuses a button with anything else. The panel
says what is wrong as you type.

**Customers see a device while it is switched on and has a guide switched on.** One switched on with none is marked —
a warning on its card in the panel, ⚠️ in the bot. Switching a device off hides it with its guides, which stay as they
are; deleting one deletes its guides and their files, and deleting a guide its media — asked first, never undone.

## The defaults

| Device | Guides (⭐ the featured one) |
|---|---|
| «🤖 اندروید» (Android) | ⭐ v2rayNG — Google Play and GitHub as its install links —, Happ, Hiddify |
| «🍏 آیفون و آیپد» (iPhone and iPad) | ⭐ Streisand, Happ, Hiddify |
| «💻 ویندوز» (Windows) | ⭐ v2rayN — GitHub —, Happ, Hiddify |
| «🍎 مک» (Mac) | ⭐ Streisand, Happ, Hiddify |

Each guide's steps go install the app, copy the subscription link from the service in «سرویس‌های من», add it the app's
own way, connect — worded for the bot and the mini app alike; on servers that deliver configs, reword them for the
configs, copied one by one. Every app but v2rayN has its import address. No guide has
media: add your own pictures and videos. A new installation's shop has the defaults, an agent's shop gets them as it
opens, and the update to 0.11.1 gave them to every shop then — that once: a shop that empties its «آموزش» stays empty,
and «بازگرداندن پیش‌فرض‌ها» brings them back by hand.

**«بازگرداندن پیش‌فرض‌ها»** («↩️ بازگرداندن پیش‌فرض‌ها» in the bot), asked first, adds what of the defaults the shop
lacks: a default device it has no device of that name for, and a default guide its device of that name has no guide of
that title for — switched on, after the shop's own. It changes, moves and deletes nothing: a device or guide of a
default's name keeps your words, switch and place, and one you renamed stays beside the default added back. What would
pass the limits is left out. To have a default as it came, delete yours first.

The intro above the devices is the bot text «آموزش» (group «عمومی» of «ربات › متن‌های ربات»): its default since 0.11.1
says to pick a device. A shop that had reworded it — before 0.11.1 it was the whole tutorial — keeps its words, which
now show above the device buttons: shorten them to a short intro in «ربات › متن‌های ربات» (the steps now live in each
guide), or reset the text to the new default (its row's «بازگشت به متن پیش‌فرض», the bot's «↩️ پیش‌فرض»).

## In the panel

**«ربات › آموزش‌ها»** shows the devices as cards, in the order customers see them: the kind's icon, the name as the bot
shows it, its kind and how many guides (and how many switched on), its first guides by title — ⭐ on the featured one, a
switched off one struck through —, its switch, ▲▼ to move it, «آموزش‌ها» to its page and its menu: «ویرایش دستگاه» —
«نام دستگاه», «نوع دستگاه», «یادداشت بالای آموزش‌ها», «فعال» — and «حذف», which says how many guides go with it. Above
them, what the shop's files take of the host (an agent's against the quota, as a bar), «بازگرداندن پیش‌فرض‌ها» and
«افزودن دستگاه».

**A device's page** shows its note and switch, then its guides as cards: the title (a tap opens its editor), ⭐, what it
holds (media, install links, «اتصال سریع»), the start of its steps, its switch, ▲▼, «پیشنهادی کردن» or «برداشتن از
پیشنهادی», and «حذف», which says how many media go with it.

**The guide's editor** has three tabs:

- **«آموزش»** — «نام آموزش»; «دستگاه» (another moves the guide there); «فعال»; «⭐ پیشنهادی»; «مراحل», in the editor the
  bot texts use, with «پیش‌نمایش در ربات» beside it.
- **«نصب و اتصال سریع»** — «لینک‌های نصب» (each a button under the guide's text in the bot), and «اتصال سریع»: the
  address of v2rayNG, Happ, Hiddify or Streisand at a tap, or one of your own, its placeholders explained, the address
  shown filled for a sample link, and what the shop would refuse said as you type.
- **«رسانه‌ها»**, once the guide is saved — «آپلود عکس، ویدیو یا فایل» (several at once, or dropped on the box, each with
  its progress; one the shop would refuse is said before it is sent) and «افزودن لینک»; each item a card that shows it —
  the picture, the video, the file's name and size, the link — with its caption, ▲▼, a pencil to edit it and a bin to
  delete it (asked first), and
  «فقط در ربات» or «فایل در دسترس نیست» where they fit ([below](#media)). Each change is saved at once.

The page follows what changes elsewhere — in the bot, in another tab — without a reload. «جستجوی تنظیمات» finds it by
«آموزش», «راهنما», an app's name and the like.

## In the bot

**«⚙️ مدیریت › 🤖 ربات › 📚 آموزش‌ها»** is the same, a screen at a time
([Managing the shop from the bot](Bot-Management.md#the-bot)): the devices, «➕ افزودن دستگاه» (its name, its kind,
then a note or none; refused at once while the shop has 20) and «↩️ بازگرداندن پیش‌فرض‌ها»; a device's page; and a
guide's page, with «📄 متن آموزش», «🔗 لینک‌های نصب», «⚡️ اتصال سریع» (the four apps at a tap, «🚫 بدون اتصال سریع», or
«✏️ نوشتن آدرس»), «👁 پیش‌نمایش» — the guide sent to you as customers get it, saying how many media did not go, or
that a guide is still on its way to your chat («⏳ آموزشی هنوز به همین گفتگو در حال فرستادن است؛ …») — and
«➕ افزودن رسانه»: send photos, videos, GIFs or files — each its own item, an album's pictures too; a photo or a video
sent the usual way, not «as a file», which customers would get as a file to download; a script or a web page refused,
as in the panel — or a web address, then its button's label (a file sent meanwhile is added, the link keeping
«🎬 دیدن ویدیو»), until «✔️ تمام». A file that stays «🤖 فقط در ربات» says why as it is added.

**A file sent to the bot belongs to that bot**: Telegram gives each bot its own file ids. So while the owner works an
agent's shop from the main bot, the files and «👁 پیش‌نمایش» are refused there — links and everything else work: the
agent sends the files from their own bot, or anyone uploads them in the panel.

## Media

A media item comes from one of three places:

| From | How | Shown |
|---|---|---|
| A file uploaded in a panel | «آپلود عکس، ویدیو یا فایل» | Everywhere. The bot uploads it the first time it sends it, and from then on sends it by the file id Telegram gave back |
| A file sent to the bot | «➕ افزودن رسانه» in the bot's «⚙️ مدیریت» | In the bot, by its file id. When Telegram hands the file over to the shop — 20 MB at most — it is kept on the host too and shown everywhere; else it is «🤖 فقط در ربات» |
| A link | «افزودن لینک», or an address sent to the bot | In the bot, a button under the guide's text; in the mini app and on the website, a row with its caption. A video on YouTube or Aparat, a channel's post, a file elsewhere |

A file is told by its content, never by its name:

- **A picture** — JPEG, PNG or WebP — up to 10 MB. **It is kept without its metadata**: written again with nothing of
  the file but its pixels — no camera details, no location —, turned upright as the camera said, at its own size (a long
  screenshot stays legible); where the host cannot write it again, the metadata is cut out of the file instead. A
  picture Telegram takes as no photo — width and height together over 10,000 pixels, or one side over 20 times the
  other — the bot sends on its own, as a file; the media tab marks it «در ربات به صورت فایل» («📎 در ربات به صورت فایل»
  in the bot), and the mini app and the website show it as a picture.
- **A video** — MP4 — up to 50 MB.
- **A GIF** — a GIF, or the silent MP4 Telegram makes of one — up to 50 MB.
- **Any other file** — an app's installer (apk, ipa, exe, msi, dmg), an archive, a PDF — up to 50 MB, always handed over
  as a download, never opened in the browser. A script or a web page (php, html, svg, js and the like) is refused.

Videos, GIFs and other files are kept byte for byte, as they came — the shop cannot write a video again —, and served
to anyone who has the shop's public tutorial: a phone's video may carry where it was filmed. Export a video without its
location, or film the screen, before you upload it.

The host's own upload limit may be lower: the media tab says so, and refuses a larger file before sending it («هاست فایل
بزرگ‌تر از … را نمی‌پذیرد») — raise it as for a backup ([Backups](Backups.md#limits)). An agent's shop holds 300 MB of
files in all; the main shop has no quota. A file that would leave the host's disk less than 200 MB free is refused
(«فضای ذخیره سرور پر شده و فعلا فایلی پذیرفته نمی‌شود؛ …»). **A video
larger than 50 MB** goes to the bot — kept in Telegram alone, shown in the bot only — or onto YouTube, Aparat or a
channel, with its link here.

Two marks say where a file is:

- **«فقط در ربات»** («🤖 فقط در ربات» in the bot) — Telegram holds it and the host does not: more than 20 MB, an
  agent's quota full, the host's disk full, its content not the kind it was sent as (a video that is no MP4), a download
  that did not go — or its file on the host gone while the bot still holds it. The bot sends it; the mini app and the website say to see it in the bot. To show it everywhere, upload it
  in the panel and delete this one.
- **«فایل در دسترس نیست»** («⚠️ فایل در دسترس نیست» in the bot) — neither the host nor the bot holds it: the host's file
  is gone (a restore, a move to another host without the folder) and the bot never sent it, or only Telegram held it
  and the bot's token changed to another bot. It is skipped wherever it would show — a customer never sees an error for
  it. Delete it and add it again.

## Quick connect addresses

A guide's «اتصال سریع» address hands the app a service's subscription link: the mini app fills it in at the customer's
tap. It is for the link alone: a service whose server delivers configs, or a username and password, alone has no «اتصال
سریع» — its customer copies each config, or scans its QR card, into the app, or signs in there ([what customers
get](Servers.md#what-customers-get)). Three placeholders, and no other: `{link}` — the link as it is; `{link_encoded}` —
the link encoded to sit inside an address; `{name}` — the service's name, encoded; one of the first two must be there.
An address that ends in `#{name}` drops that end when the link carries a `#` of its own. The four the shop knows, as the
mini app always opened them:

| App | Address |
|---|---|
| v2rayNG | `v2rayng://install-sub?url={link_encoded}#{name}` |
| Happ | `happ://add/{link}` |
| Hiddify | `hiddify://import/{link}#{name}` |
| Streisand | `streisand://import/{link}#{name}` |

v2rayN takes none: its guide has no «اتصال سریع», and its link is added by hand. For another app, its address is in the
app's own documentation (often called a deep link or an import link). An address starts with the app's own name in
small letters and a colon (`v2rayng:`), has no space or invisible character, and is 512 characters at most. It is never
one of the schemes no VPN app has:

- what runs a script, reads the device's files or is a browser's or the system's own page: `javascript`, `data`,
  `vbscript`, `file`, `blob`, `about`, `view-source`, `chrome`, `chrome-extension`, `edge`, `microsoft-edge`,
  `moz-extension`, `resource`, `res`, `jar`, `mhtml`, `mk`, `its`, `content`;
- what starts or installs another app: `intent`, `android-app`, `itms`, `itms-apps`, `itms-services`, `shortcuts`,
  `workflow`, `jnlp`, `shell`;
- the system's searches, help, manual pages and settings: `search`, `search-ms`, `help`, `x-man-page`, `app-settings`,
  `prefs`;
- network shares, file servers and remote logins: `smb`, `afp`, `nfs`, `ftp`, `ftps`, `sftp`, `ssh`, `telnet`, `vnc`,
  `rdp`;
- the system's own handlers: `mailto`, `sms`, `tel`, `callto`, `facetime`, `facetime-audio`, `sip`, `webcal`, `tg`,
  `market`;
- a proxy's own config, which is no app's address but the server it would connect to: `vless`, `vmess`, `ss`, `ssr`,
  `trojan`, `tuic`, `hysteria`, `hysteria2`, `hy2`, `wireguard`, `wg`, `socks`, `socks4`, `socks5`, `juicity`, `naive`,
  `naive+https`, `naive+quic`, `anytls`, `shadowtls`, `brook`, `mieru`;
- and any that starts with `ms-` (Windows' own: `ms-settings`, `ms-appinstaller`…) or `x-apple` (Apple's).

Nor may its own words hold another address — `://` beyond its own start, a proxy's config or another link, written
plainly or encoded: the subscription link is the one address it hands over («آدرس اتصال سریع جز لینک اشتراک آدرس دیگری
(مثل vless:// یا https://) ندارد؛ …»). The panel says what is wrong as you type, the bot when you send it, by the same
rules; a guide saved with such an address before is left out by the page below. A web address
(`https://…`) is taken too, and opens in Telegram's browser as it is.

Telegram opens only web addresses from a mini app, so a tile goes through a small page of the shop's, which shows whose
server the subscription link is on and opens the app only at the customer's tap on its button — anyone could send a
customer a link to that page, and some apps add a subscription without asking. **The page opens only an address one of
your guides makes**: it reads the shop's «آموزش» and takes the import addresses of its guides switched on — with no
address among them, or when it cannot read them (the mini app switched off, no answer within 8 seconds), the four
above —, and the address it is handed must be one of them filled in as the mini app fills it: the address's own words as
they are, one web link (`http` or `https`, two slashes, no name or password before its host) where it holds `{link}`
or `{link_encoded}`, and a name where it holds `{name}`. Any other address, or a scheme in the list above, is refused.
Every web link in the address must lead to that one host, the one the page shows — so a subscription link that itself
holds another web address is refused too; a link with a space or a control character is refused. The page is the
installation's: a link to it names the shop whose guides it reads, so it opens the addresses of guides of any shop on
this installation, an agent's too. The bot does not use the address.

## Agents' shops

Each agent's shop has its own tutorials, with the defaults from the day it opens: the agent manages them in their panel's
«ربات › آموزش‌ها» and in their bot's «⚙️ مدیریت», and you, in their shop opened in your panel
([Agency](Agency.md#the-agents-side)). Their files on the host take 300 MB at most, all together — the page shows how much
is left, the bot's «📚 آموزش‌ها» too —; past it, a file is refused («… برای این فایل جا نیست؛ چند فایل دیگر را پاک کنید، یا
ویدیو را به صورت لینک بگذارید.»), and one sent to their bot stays «فقط در ربات». The main shop's tutorials are not
shared with agents' shops: each has its own.

## Files and backups

The files live in `storage/uploads/tutorials`, a folder for each shop. **They are not in a backup** — the devices,
guides and media are, as receipts' and tickets' pictures are not ([Backups](Backups.md#what-a-backup-leaves-out)):
keep a copy of `storage/uploads/` (the host's File Manager compresses it), and bring it along when the shop moves to
another host. A file goes from the host when its item, guide or device is deleted.

A backup made before 0.11.1 holds no «آموزش»: restoring it leaves each shop's devices, guides, media and their files
exactly as they are now (a shop the backup does not bring back loses them with it). A backup made since 0.11.1 holds
them, even when empty, and its restore replaces them. Their pictures and videos are never in a backup: **files no
restored item names any more are set aside** after the restore, in the shop's folder (`.swept`), not deleted — so
taking the restore back with its state kept in «پیش از بازگردانی‌ها» brings back the items and their files with them.
Files set aside are deleted once they are older than the oldest state kept from before a restore — the shop's or the
whole installation's —, the only states that could name them (with none kept, at the next run), and after 30 days
whatever may name them, by each run of «ارسال پشتیبان به گروه» (once a day by default) in the main shop, which also sets
aside a file no item has named for an hour and deletes what an upload that died left behind. Until then a file set
aside counts in an agent's 300 MB. An item
restored whose file is not on the host shows «فقط در ربات» while the shop's bot still holds it, else «فایل در دسترس
نیست».

## When something is wrong

- **A video does not play in the mini app or on the website** — an MP4 with H.264 video (and AAC sound) plays on every
  phone. The shop checks only that a file is an MP4: one of another codec (HEVC, H.265) is taken, and may not play on
  every device — export it again as H.264. A `.mov` is no MP4: uploaded, it is a file to download; sent to the bot as a
  video, it is shown in the bot only.
- **A file is refused for its size** — «حجم ویدیو حداکثر ۵۰ مگابایت می‌تواند باشد.», or the host's limit: make it smaller,
  raise the host's limit, send it to the bot, or put it elsewhere and add its link.
- **«فایل در دسترس نیست» after a move or a restore** — put `storage/uploads/tutorials` back with the host's File
  Manager; items whose files are back show again. After taking a restore back, its files come back from `.swept` at
  once, as long as they were not deleted yet. One whose file is lost: delete it and add it again.
- **A file is refused with «فضای ذخیره سرور پر شده و فعلا فایلی پذیرفته نمی‌شود؛ …»** — the host's disk has less than
  200 MB free (receipts and tickets' pictures are refused then too): make room on it, then send it again.
- **A file sent to the bot is «فقط در ربات»** — Telegram hands the shop 20 MB at most: upload it in the panel to show it in
  the mini app and on the website too.
- **A device is not under «📚 آموزش»** — it is switched off, or none of its guides is switched on (⚠️).
- **An app has no «اتصال سریع» tile** — its guide has no import address, or it or its device is switched off.
- **The page of «اتصال سریع» says «این لینک برنامه‌ای را باز نمی‌کند.»** — the address is not one of your guides'
  switched on, filled in for the service (while the page cannot read them, not one of the four), or the subscription
  link is not one web address to one host.
- **«📚 آموزش» shows a long text above the devices** — your own wording of the «آموزش» text from before 0.11.1: shorten
  it to an intro, or reset it to the new default ([above](#the-defaults)).
- **A guide's first sending is slow** — the first time the bot sends a large video it uploads it from the host; then it
  goes by its Telegram file id, at once.

What a website's developer builds from it: [Store API: the shop](Store-API-Shop.md#the-tutorial).

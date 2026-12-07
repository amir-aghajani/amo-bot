[فارسی](fa/Custom-Panel.md)

# Custom panel

«پنل سفارشی» connects the shop to a VPN panel none of the connectors speaks, as long as it has an HTTP API: you describe
that API in the owner's web panel — how the shop signs in, the request for each thing it does, and where it finds a
user's values in the panel's answers —, and the shop then sells on it as it does on any server. A full test run on the
real panel must pass before the server sells.

## When to use it

- **A panel with an HTTP API that answers JSON**: its users made, read, changed and deleted over HTTP or HTTPS, each
  by its name, and a way in the shop can follow — none, an API token, or an admin's username and password traded for a
  token or a session cookie.
- **Only when no connector speaks it.** A connector made for a panel knows what a recipe cannot say — its inbounds, its
  status, its links when a customer adds a service by one, its quirks — and was built against that panel: the panels on
  [Servers](Servers.md#the-connectors) belong on their own connectors, even where a recipe could reach them. For a panel
  many shops run, ask for a connector on [GitHub](https://github.com/amir-aghajani/amo-bot/issues); a recipe is what
  stands in until there is one.
- Not for a panel without an API, one that answers only web pages, or one that needs more than one request to make or
  change a user ([limits](#limits)).

## Adding one

«سرورها» › «افزودن سرور» › «پنل سفارشی» (marked CP, «تعریف‌شده توسط شما»). The server's own fields — «نام سرور»,
«تحویل سرویس», «ظرفیت» and the rest — are every server's ([Adding a server](Servers.md#adding-a-server)); its
connection is:

| Field | What it takes |
|---|---|
| «آدرس پنل» | The address every request's path is joined to — `https://panel.example.com`, or with a path when the API sits under one (`https://panel.example.com/api`). No request goes anywhere else |
| «توکن API» | When the recipe signs in with a token: the panel's token or API key, which `{{token}}` stands for. One line; kept encrypted |
| «نام کاربری» / «رمز عبور» | When the recipe signs in with a username and password: a panel admin's, which `{{username}}` and `{{password}}` stand for in the sign-in request. The password is kept encrypted |
| «دستورهای پنل» | The recipe, in its editor ([below](#the-recipe-editor)) |

Under «تنظیمات پیشرفته», as on every server: «بررسی گواهی TLS», «تایم‌اوت اتصال (ثانیه)», the SOCKS5 proxy, and «آدرس
اشتراک» — blank, the link is the one the recipe reads; set, the full prefix before the link's last part, for links that
must come from another address.

Each credential is optional, but a recipe whose sign-in needs one the form does not keep is refused: «دستورها ورود با
توکن دارند، اما توکن API داده نشده است.», «دستورها ورود با نام کاربری و رمز دارند، اما نام کاربری یا رمز داده نشده
است.». As on every server, a kept secret stays only while the way to the panel stays
([the secrets](Servers.md#adding-a-server)).

**«تست اتصال»** sends the recipe's «تست اتصال» request, or without one reads a user that cannot exist and expects the
recipe's «کاربر پیدا نشد» — or, where «خواندن کاربر» answers a list, a list without that name: it proves the address,
the sign-in and the read request. It shows no status — the shop reads none from a custom panel — and no inbounds. It
holds the «تحویل سرویس» being set to the recipe as the form holds it: handing over the link, a recipe that reads no
link is said to leave the server unsellable, and handing over configs, so is one that reads none — no «کانفیگ‌ها»
place, no «خواندن کانفیگ‌ها» request —; «کانفیگ» is suggested in the link's place only where the recipe reads configs.

**«افزودن سرور»** saves it whether or not a test run passed; without one it is kept but cannot sell, and the form says
so: «سرور اضافه شد، ولی هنوز قابل فروش نیست», with the reason ([when it can sell](#when-it-can-sell)). Its page is then
any server's, and its «تنظیمات اتصال» hold the same form and editor.

## The recipe editor

«دستورهای پنل» is edited in seven tabs, in this order — on a phone, a «بخش» pick of the same seven. Each tab counts the problems it sees in its part — a hint: the
server's own check, when the form is saved or a test run starts, is the one that counts, and its refusal stands over the
tabs, every problem at once, naming the request and the field. Beside the problems stand notes, which no tab counts:
what the shop will not do with the recipe as it is — no link or configs to hand over, no device limit kept, an update
that leaves a key out ([values](#values)) —, and a credential written into the recipe itself, which would travel with
its file: a literal value of a header such as `Authorization`, or of a parameter, a form field or a JSON key named
`key`, `token`, `api_key`, `secret`, `password` and the like, and a sign-in request that does not send `{{password}}`.
Beside the tabs, «خواندن از فایل» and «ذخیره در فایل» ([the recipe as a file](#the-recipe-as-a-file)). A new recipe
starts as a common REST panel's — a bearer token, a user at `/api/user/{{username}}`, its values at the answer's top, no
such user a 404 whose `detail` holds `user not found` — for you to change to your panel's own.

### Signing in

«ورود به پنل» › «راه ورود»:

- **«بدون ورود»** — requests go as they are.
- **«توکن API»** — the form's «توکن API» goes with every request: «هدر», a header's name and a value that holds
  `{{token}}` (`Authorization` and `Bearer {{token}}`), or «پارامتر query», a query parameter whose value is the token
  itself — kept as `{{token}}`, whatever a recipe's file says.
- **«نام کاربری و رمز»** — a sign-in request, edited as the requests are, sends the form's username and password as
  `{{username}}` and `{{password}}`. «جای توکن در جواب» is where the token is in its answer (`access_token`); blank, the
  panel signs in with a session cookie, and its cookies are kept and sent. «توکن کجا فرستاده شود» says how later
  requests carry the token — «هدر» or «کوکی», with a name and a value holding `{{token}}`, or «پارامتر query», whose value
  is the token itself —, and «مدت نگه داشتن ورود (دقیقه)» how long a sign-in is kept, 1 to 1440 minutes. The sign-in
  request's «آزمون موفقیت روی جواب ۲xx» holds its answer too: a 2xx that fails it is a username and password refused, as
  a 4xx in the panel's words is; a 404, a 5xx or a web page answered to the sign-in is reported as a wrong address or
  sign-in path, not a wrong password.

The name the token goes under — a header's, a parameter's or a cookie's — is English letters, digits and `_ . -`.

A sign-in is kept, encrypted, across requests for a saved server — those minutes, or until shortly before the end a
JWT token names when that is sooner —, so the panel sees few sign-ins. An answer of 401 or 403 to a kept sign-in
forgets it, signs in once more and sends the request again; so does a redirect answered to a kept session of cookies,
which is how a panel of pages sends you to its sign-in page once a session ends. The token, username and password are
never part of the recipe: they stay in the form's fields. What the sign-in's answer gives beside the token — a refresh
token, a session id: a value under a key named like `token`, `session`, `key` or `secret` — is shown as `••••` in the
sign-in's request and answer that a test run or a fetch shows, as the token is; and every request and answer shown, and
a failure that quotes the panel's words, a page's start or where a redirect points, masks the token, the password and
the sign-in held.

### Names

«نام کاربرها» — what the panel takes as a user's name: «کوتاه‌ترین نام (حرف)» (1 to 32, so a name a buyer types for a
service fits), «بلندترین نام (حرف)» (up to 128), «حرف‌های مجاز» — lowercase English letters, digits and `_`; letters
of both cases, digits and `_`; the same with `-`; or with `-` and `.` too — and «فقط حروف کوچک». The names the shop makes are fitted to it
([service usernames](Bot-Settings.md#service-usernames)), and a name a buyer types that does not fit is refused, so the
panel never turns one down for its form.

### Values

«مقدارها»:

- **«حجم نامحدود فرستاده شود به شکل»** and **«بدون تاریخ پایان فرستاده شود به شکل»** — how a service without a traffic
  limit, or one that never ends, is sent: «صفر (0)», `null`, or «کلید فرستاده نشود» — the JSON key whose value holds
  that placeholder left out, and so a query or form row that is that placeholder alone. Left out of «ویرایش کاربر»,
  the key leaves the panel's old limit or end as it was — a service made unlimited, or never-ending, keeps its old one
  there —, and the editor notes it under «مقدارها».
- **«وضعیت روشن»** and **«وضعیت خاموش»** — the words `{{status}}` becomes for a user switched on and off (`active`,
  `disabled`). `true`, `false` and digits go typed in a JSON body.

In answers, a limit of 0, `null` or none at all reads as no limit, and an end of 0, `null` or empty as never, whatever
these say — and so does a number too large to keep (traffic of 2^62 bytes or more, a device limit past 2^31 − 1, an end
past the year 9999), which is how some panels write "no limit"; an end at or before 1970 is never too. Whether a user is
switched on is read by «روشن بودن» ([reading the answers](#reading-the-answers)).

### Requests

«درخواست‌ها» — a card a request: the four required first, «ساخت کاربر», «خواندن کاربر», «ویرایش کاربر» and «حذف کاربر»;
then the optional ones you add from «افزودن درخواست اختیاری», each removed again from its card:

| Request | What it is for | Without it |
|---|---|---|
| «روشن کردن کاربر» / «خاموش کردن کاربر» | Switching a service on and off | «ویرایش کاربر» is sent with the user's terms as «خواندن کاربر» read them and the switch changed. The comment and the Telegram id are not read from the panel, so `{{comment}}` and `{{telegram_id}}` are left out then — a JSON key holding one alone, a query or form row that is one alone —, never sent blank; so is `{{ip_limit}}` while the device limit is not read |
| «صفر کردن مصرف» | A user's traffic counted afresh | A renewal that counts the traffic afresh — of a service that ended, by «ریست حجم + افزایش روز», or a renewed period beginning ([renewal](Bot-Settings.md#renewal)) — fails on this server |
| «لیست کاربرها» | The 15-minute sync reads every user at once | The sync asks for each service on its own |
| «تغییر لینک» | «تغییر لینک»: the user's link or configs renewed | No «تغییر لینک» on this server |
| «خواندن کانفیگ‌ها» | Configs, for a panel whose «خواندن کاربر» answer has none | Configs only from «خواندن کاربر»'s answer |
| «تست اتصال» | «تست اتصال» and «بررسی اتصال» | They read a user that cannot exist and expect «کاربر پیدا نشد» |
| «ساخت کاربر با شروع از اولین اتصال» / «ویرایش کاربر با شروع از اولین اتصال» | A service whose term starts at its first connection, sent as the panel takes such a term | Such a term is sent as an end that far from now |

Each request has:

- **«متد»** — GET, POST, PUT, PATCH or DELETE; «خواندن کاربر», «لیست کاربرها», «خواندن کانفیگ‌ها» and «تست اتصال» only
  read, so they are GET or POST alone. **«مسیر»** — from `/`, joined to «آدرس پنل» ([paths](#paths)).
- **«پارامترهای query»** and **«هدرها»** — rows of a name and a value, 30 at most; a value may hold placeholders, a name
  never. `Host`, `Content-Length`, `Transfer-Encoding` and `Connection` are the shop's to send.
- **«بدنه درخواست»** — «بدون بدنه», «JSON» or «فرم» (rows). A JSON body is checked as it is typed — 20,000 characters
  at most —, and «مرتب کردن» lays it out.
- **«آزمون موفقیت روی جواب ۲xx»** — for a panel that answers a refusal with 200 and says so in its body: a path in the
  answer and the value it must equal there (`success` and `true`; `1` and `"1"`, `true` and `"true"` count as the
  same). «برابر با», the value, is required: one a recipe file lacks is read in blank, never guessed, and the editor
  counts it as a problem — the server refuses the recipe, at a save or a test run, until it is given.

«جای‌نما», beside a path or a JSON body, puts in at the caret one of the placeholders that request may hold, each with
what it becomes — quoted when the caret is outside a string ([placeholders](#placeholders)).

Around the requests, the shop:

- **holds every answer to a 2xx** (and the success test): any other is a failure, worded with the panel's own words
  from «جای متن خطای پنل»; a web page where the panel's answer should be — a web server's or a proxy's error page — is
  no word of the panel's: it reads as the panel out of reach, and the server backs off a while — but a 2xx one passes a
  request whose answer is not read, a write or «تست اتصال», when it has no success test, since a panel of pages may
  answer a write so; a redirect is followed nowhere;
- **reads a user before it changes it**, with «خواندن کاربر» — which is how `{{id}}` is known —, and back after
  «ساخت کاربر», «ویرایش کاربر» and «تغییر لینک», whose own answers it does not read: «خواندن کاربر» must find a user
  right after it is made;
- **never sends a request it cannot write**: one that holds `{{id}}` while «شناسه کاربر» read none, or one a value
  would break — a path part left empty or only dots, a header with a line break —; the failure names the request and
  its part, and nothing went to the panel;
- **checks a change whose answer never came** by reading the user back, as on every server;
- **switches at once** a user the panel left otherwise than asked after «ساخت کاربر» or «ویرایش کاربر» — on when it was
  to be off, or off when it was to be on —, and reads it again.

### Reading the answers

«خواندن جواب» — where the shop finds things in the panel's answers. «جواب کدام درخواست» picks the answer you map:
«خواندن کاربر», and «لیست کاربرها», «کانفیگ‌ها» or «ورود» when the recipe has those requests.

- **A sample** — paste one into «جواب نمونه», or fetch a real one: «گرفتن جواب از پنل» sends one read-only request
  with the form's recipe and connection as they are — «خواندن کاربر» or «خواندن کانفیگ‌ها» of the user you name in «نام
  یک کاربر موجود در پنل», «لیست کاربرها», or the sign-in —, never one of the recipe's writes; the reads are GET or POST
  alone. The request and the answer are shown, the secrets masked; a fetch ends within 60 seconds, its sign-in
  included, and an admin fetches 30 a minute at most.
- **The tree** — a JSON sample is drawn as a tree. Pressing a node offers the places it can fill — «خود کاربر
  اینجاست», «نام کاربر», «مصرف», «حجم», «انقضا», «لینک اشتراک», «کانفیگ‌ها» … — and writes its path into the one you
  pick.
- **The places** — each a path ([paths](#paths)) with its unit beside it, typed in or filled from the tree:

| Place | Its unit, and how it reads |
|---|---|
| «جای کاربر در جواب» | Blank: the whole answer is the user. With «در این جا لیستی از کاربرهاست؛ کاربر با نامش پیدا می‌شود», a list in which the user is the item of its name — two by one name fail that action, without marking the server down |
| «نام کاربر» | Required. A user read must be the one asked for |
| «شناسه کاربر» | What `{{id}}` stands for |
| «مصرف», or «آپلود» and «دانلود» | One of the two ways is required: «بایت», «کیلوبایت», «مگابایت» or «گیگابایت» (1024 to the next) |
| «حجم» | Required, in the same units |
| «انقضا» | Required: «ثانیه یونیکس», «میلی‌ثانیه یونیکس», «تاریخ ISO» or «روز باقی‌مانده». In days left, 0 is never, as `null` and empty are, and a count below 0 an end gone by — which a switch through «ویرایش کاربر» sends back as a whole day, `{{expire_days}}` being never 0. A panel that counts a user down to 0 as it ends has its ended users read as never ending: on such a panel, read the end as a moment where its answer has one; one that can say "never" as `null` or empty should |
| «مدت در انتظار اولین اتصال» | «ثانیه» or «روز»: a term waiting for the first connection, read while there is no end. Required with the on-hold requests — a waiting user would read as one that never ends —: a recipe with one and without this is refused |
| «روشن بودن» | Required, with «مقدارهای روشن»: the values that mean switched on, separated by commas (`active, on_hold`), 20 at most |
| «لینک اشتراک» | With «پیشوند لینک نسبی» for a relative link — without it, a relative link goes after «آدرس پنل»'s scheme, host and port |
| «کانفیگ‌ها» | A list of links, or one text of lines (or base64 of them) |
| «آنلاین بودن» | «true یا false», or the last connection in unix seconds, milliseconds or ISO — online when seen in the last two minutes |
| «تعداد کاربر هم‌زمان» | 0 is no limit |

- **«لیست کاربرها»'s answer** — «جای کاربرها», the list — blank, the answer is the list itself —, each item read by the
  places above; and «تعداد کل کاربرها»: larger than the users given — a number too large to count is more than any list
  gives —, and the sync asks for each service on its own. An
  [import from another bot](Importing.md) onto a custom server reads on its own any user its list does not show, never
  taking it for one not on the panel.
- **«کانفیگ‌ها»' answer** (of «خواندن کانفیگ‌ها») — «جای کانفیگ‌ها در جواب», and «نوع جواب»: «JSON», or «متن خط‌به‌خط یا
  base64» — the whole body: choosing it empties the path.
- **The sign-in's answer** — pressing the token writes «جای توکن در جواب».

Under a «خواندن کاربر» or «لیست کاربرها» sample, **«آنچه فروشگاه از این جواب می‌خواند»** shows what the shop reads of
the user — of the list, its first —: the name, usage, limit, end, state, link, configs and the rest, or why one is not
read. It reads them as the shop does: the link after «آدرس اشتراک» when the form has one, a term waiting for the first
connection only while there is no end, a number too large to keep as no limit or never ([values](#values)), and the
configs as the shop keeps them — the spaces of a name after `#` as `%20`, a link that only installs a subscription in
an app left out.

### Errors

«خطاها» — each a match of «کدهای وضعیت» (`404`, or several), of «مسیر در جواب» with «که این متن را دارد» (any case), or
of both, which must then both hold: a status listed and the words at the path. A blank path is the whole answer — the
text of one that is no JSON too —, and words given without a path are looked for there. A status alone takes any
answer of that code; give the panel's words beside it, so another answer of the same code — a path the panel does not
have — is not taken for it. A web page (a body whose first non-blank character is `<`: a web server's or a proxy's
error page, a sign-in page) is never the panel's word: it matches no status and no words, and, save a 2xx one that
passes ([requests](#requests)), reads as the panel out of reach — never as a user gone:

- **«کاربر پیدا نشد»** (required) — how «خواندن کاربر» says there is no such user: by it the shop knows a service's user
  is gone, and a delete answered so is a user gone already.
- **«نام تکراری است»** — how «ساخت کاربر» says the name is taken: the shop then tries its next name, as on every server.
  Without it, such an answer is a failure.
- **«جای متن خطای پنل»** — where the panel's own words of a refusal are, shown cut short in the failure.

### The full test run

«آزمایش کامل» › «اجرای آزمایش کامل» runs the recipe on the real panel, as the form holds it, with a throwaway user —
`amotest` and six random characters, fitted to the name rule; under a short «بلندترین نام (حرف)» the prefix is cut,
never the random part —, one request a step:

1. «ورود به پنل», for a username-and-password sign-in.
2. «ساخت کاربر آزمایشی»: 1 GB, ending a day from now, a device limit of 1 when the recipe keeps one
   ([what a custom server offers](#what-a-custom-server-offers)).
3. «خواندن کاربر»: every value mapped is read — «شناسه کاربر» too, when it is mapped; the limit and the end as sent
   (the end within a day, for a panel that keeps whole days); switched on; the link when «تحویل سرویس» gives the link,
   configs when it gives configs; the device limit 1, when it was sent.
4. «خواندن کانفیگ‌ها», when the server delivers configs and they come from that request.
5. «ویرایش کاربر» (2 GB, two days, a device limit of 2 when the recipe keeps one) and «خواندن بعد از ویرایش», which reads
   them back, switched on.
6. «خاموش کردن» and «خواندن بعد از خاموش کردن», «روشن کردن» and «خواندن بعد از روشن کردن».
7. «صفر کردن مصرف»; «تغییر لینک» and «خواندن بعد از تغییر لینک» — the link, or without one the configs, must have
   changed: configs by the ids and passwords in them, since a panel may draw their other parts afresh at every read, and
   those of «خواندن کانفیگ‌ها» read again —; «لیست کاربرها», the test user among them — unless «تعداد کل کاربرها» says
   more users than it gave, when the sync asks one by one —: each when the recipe has the request.
8. «حذف کاربر آزمایشی» and «خواندن بعد از حذف (نباید پیدا شود)».

Each step is listed «موفق», «ناموفق» or «انجام نشد», its request and answer behind «درخواست و جواب» — every secret, and
what a sign-in gave, as `••••`; an answer cut to 16 KB, a JSON one still JSON (its lists cut to their first items, its
objects to their first keys, its long strings to their start), and no part of a secret shown. A failed step stops the
run and says why, naming the place to check. The test user, once made, is deleted whatever happened — so is one a create
may have made though it failed: answered with a 2xx that fails its success test or is no JSON to hold to it, with a
redirect, or not at all; that one is looked for first and deleted only when it is there —, and it is deleted too when
something unexpected breaks the run. A create that failed because signing in again on the way failed made none: the
panel had refused it for its sign-in, and it was not sent again. A delete that failed says to remove it on the panel by
hand.

A run's steps share 60 seconds, and the test user's delete has another 25 of its own: a run ends within about 85
seconds, however slow the panel — under the cut of about 100 seconds a proxy in front of the shop may make, so the
run's outcome reaches you. A request is given what time is left as its timeout, and none is sent once it is gone. An
admin starts one every 10 seconds at most. Nothing is saved by it. «اجرای آزمایش کامل» waits while «تست اتصال», a save
or a fetch of an answer is under way, and «گرفتن جواب از پنل», «تست اتصال» and the save wait while a run is.

Every step passed: «همه مرحله‌ها موفق بود. با ذخیره، این سرور قابل فروش می‌شود.» — the run's pass goes with the save.
Change the recipe, «آدرس پنل» or «تحویل سرویس» after it, and the editor says the run no longer stands: «آزمایش موفق
بود، ولی دستورها، آدرس پنل یا تحویل سرویس بعد از آن عوض شده؛ دوباره آزمایش کنید.»

## Placeholders

A request is a template: `{{name}}` stands for a value the shop fills in for that request. Only these exist, each where
it is allowed — an unknown or misplaced one is refused as the recipe is saved, naming the request and the field:

| Placeholder | It is | Allowed in |
|---|---|---|
| `{{username}}` | The user's name on the panel; in the sign-in request, the form's «نام کاربری» | Every request but the list and the test |
| `{{id}}` | The user's id on the panel, as «شناسه کاربر» reads it from «خواندن کاربر»: a request that holds it is never sent while none was read | Update, delete, enable, disable, reset, rotate, configs — not create or get |
| `{{traffic_bytes}}`, `{{traffic_kb}}`, `{{traffic_mb}}`, `{{traffic_gb}}` | The traffic limit, 1024 to the next unit: whole where it divides, else to six places | Create and update |
| `{{expire_unix}}`, `{{expire_unix_ms}}`, `{{expire_iso}}`, `{{expire_date}}` | The end: unix seconds, unix milliseconds, ISO 8601 in UTC, `Y-m-d` | Create and update |
| `{{expire_days}}` | Whole days left, rounded up — never 0 | Create and update |
| `{{on_hold_seconds}}`, `{{on_hold_days}}` | A term waiting for the first connection (days rounded up) in the on-hold requests; 0 elsewhere | Create and update |
| `{{ip_limit}}` | The device limit, 0 for none | Create and update |
| `{{telegram_id}}` | The customer's Telegram id; for one without, empty (`null` alone in a JSON body) | Create and update |
| `{{comment}}` | The note the shop gives every client: whose it is (the customer's Telegram id and username) | Create and update |
| `{{enabled}}` | `true` or `false` | Create and update |
| `{{status}}` | «وضعیت روشن» or «وضعیت خاموش» | Create and update |
| `{{uuid}}` | A new random UUID, every request | Every request but the list and the test |
| `{{random}}` | 16 random hex letters | Every request |
| `{{now_unix}}` | Now, in unix seconds | Every request |
| `{{password}}` | The form's «رمز عبور» | The sign-in request alone |
| `{{token}}` | The token | The way the token is sent («ورود به پنل») alone |

"Create and update" includes their on-hold forms. A service without a traffic limit or an end has these as
«مقدارها» says.

- **In a JSON body**, a string that is one placeholder alone goes as its value's type — a number, `true` or `false`,
  `null`, or text: `"data_limit": "{{traffic_bytes}}"` is sent as `"data_limit": 1073741824`. Inside a longer string
  it is written as text (`"Bearer {{token}}"`). Placeholders go inside strings only — never a key, never bare.
- **Everywhere else** — a path, a query, a header, a form — values are text: `true` and `false` spelled, no limit as 0
  or empty. A path's values are URL-encoded, and one that comes out empty or only dots fails the request before it is
  sent; a header's may hold no line break.

## Paths

- **A request's «مسیر»** starts with `/` and is joined to «آدرس پنل» as it is: `https://panel.example.com/api` and
  `/user/{{username}}` make `https://panel.example.com/api/user/ali`. Never a scheme or a host, `//`, a `.` or `..`
  part (written `%2e` or not), `?` or `#` (the query has rows of its own), or a space; 1000 characters at most. A value
  put into it is URL-encoded, and one that comes out empty or only dots — a `{{id}}` not read — fails the request
  before it is sent, so no request leaves the panel's address or lands on another of its paths.
- **A path in an answer** — in «خواندن جواب», «خطاها», «جای توکن در جواب» or a success test — is the keys down to the
  value, joined by dots: `data.user.used_traffic`. A part of digits is an item of a list, from 0
  (`data.users.0.username`); blank is the whole answer. Nothing else: no wildcards, no expressions — a recipe holds no
  code.

## What a custom server offers

**It is sold whole**: no inbounds to pick, and a plan's entry on it is «کل سرور». The rest follows the recipe:

| The shop offers | When the recipe has |
|---|---|
| «تغییر لینک» | The «تغییر لینک» request |
| A device limit kept on the panel, and «کاربر اضافه» | «تعداد کاربر هم‌زمان» read, and `{{ip_limit}}` sent by «ساخت کاربر» and «ویرایش کاربر» — and by their on-hold forms when the recipe has them —, since «کاربر اضافه» goes by an update |
| «تحویل سرویس» with configs | «کانفیگ‌ها» read from «خواندن کاربر», or the «خواندن کانفیگ‌ها» request |
| «تحویل سرویس» with the subscription link | «لینک اشتراک» read |
| A term waiting on the panel for the first connection | The on-hold requests — without them, an end that far from now |
| Renewals that count the traffic afresh | The «صفر کردن مصرف» request |
| Switching on and off | Always: through «ویرایش کاربر» without the enable and disable requests |
| The sync reading every user at once | The «لیست کاربرها» request |
| Who is online | «آنلاین بودن» read |

## When it can sell

A custom server sells only once a full test run passed **for the recipe, «آدرس پنل» and «تحویل سرویس» it is saved
with**, and the save carried that run's pass. Until then, the servers list and its page say why
([whether it can sell](Servers.md#whether-it-can-sell)):

- «دستورهای پنل سفارشی کامل نیست؛ در پنل وب، تنظیمات اتصال سرور.» — it has no recipe the shop can take.
- «آزمایش کامل این پنل با دستورهای فعلی هنوز موفق نشده؛ در پنل وب، تنظیمات اتصال سرور › آزمایش کامل.» — no run passed
  for what it holds now.

Any change to the recipe, the address or «تحویل سرویس» — in the panel or in the bot — takes the pass away until a new run
passes and is saved with the server. A save sent with a pass of something else is refused: «این آزمایش کامل برای همین
دستورها، آدرس پنل و تحویل سرویس نبود؛ آزمایش کامل را دوباره اجرا کنید یا بدون آن ذخیره کنید.» Its name, credentials,
TLS check, timeout, proxy, «آدرس اشتراک», capacity and the rest change nothing of it.

Then the rules of every server hold: switched on, room left, and — handing over the link — known to serve links. On
this connector that is whether the recipe reads a link, and a save keeps it at once: no «بررسی اتصال» is needed for it.

## The recipe as a file

«ذخیره در فایل» saves the recipe as a JSON file, as it is sent (`custom-panel.json`, with the server's name in it when the
name has English letters); «خواندن از فایل» reads one into the editor — to keep a recipe, take it to another server or
shop, or share one for a panel. **The file never holds a secret**: the token, username and password stay in the form's
fields, the recipe holding only `{{token}}`, `{{username}}` and `{{password}}` in their places. A file that is no JSON,
no recipe, or of a version this shop does not read is refused. What is read stands only once a test run passes and the
form is saved: «برای ماندن، آزمایش کامل را اجرا و فرم را ذخیره کنید.» A recipe is 64 KB at most.

## In the bot

The bot's «⚙️ مدیریت» › «🖥 سرورها» lists custom servers with the others, sold whole («کل سرور»). «➕ افزودن سرور» lists
«پنل سفارشی» as «از پنل وب اضافه می‌شود»: its recipe is written and tested in the web panel alone, so a custom server is
added there. Once it is, its «✏️ تنظیمات اتصال» in the bot edit everything but the recipe, which stays as it is, and its
card says so; a changed address or «تحویل سرویس» needs a new run in the web panel, and a save, before the server sells
again ([Managing the shop from the bot](Bot-Management.md#servers-and-agents)).

## Security

- **Requests go to the panel's address alone.** A recipe gives paths, never addresses: a path is joined to «آدرس پنل»,
  and neither it nor a value put into it can name another host or climb out of it. Every request goes through the
  shop's one outgoing client for panels, as every connector's: the server's TLS check, timeout and SOCKS5 proxy, no
  redirect followed, an answer read to 64 MiB.
- **No scripting.** A recipe is paths, units and fixed values: no code, no expression the shop runs.
- **Secrets stay secret.** The token, username and password are the form's encrypted fields — never in the recipe or its
  file — and go only to the panel they were given for; a test run and a fetched answer show them, and what a sign-in
  gave — in the sign-in's own step, a refresh token or a session id beside the token too —, as `••••`, and a failure
  quoting the panel's words masks the token, the password and the sign-in held. A kept sign-in is encrypted too.
- **The owner's alone**: only the owner adds a custom server, runs its test or fetches an answer.

## Limits

- **One request an action.** Each thing the shop does is one request, around the reads that find the user: a panel that
  needs two calls to make a user — one to make it, another to give it traffic — cannot be described.
- **Sold whole**: no inbounds, groups or services of the panel to pick from.
- **No services added by their link**: a link of a custom server's user claims nothing, and its panel is never asked —
  one out of reach never has the bot say to try again later ([Services added by their link](Service-Claims.md)).
- **No status**: no CPU, RAM, disk or uptime, on its page or in «تست اتصال».
- **JSON answers**: «خواندن کاربر»'s, «لیست کاربرها»' and the sign-in's (or its cookies) must be JSON; «خواندن
  کانفیگ‌ها»' may be text.
- **What the test run does not send**: the on-hold requests and «تست اتصال» are no steps of it, and «خواندن کانفیگ‌ها» is
  one only when the server delivers configs from it. After a pass, press «تست اتصال», and where the recipe has on-hold
  requests, take a free test whose hours count from the first connection ([Test accounts](Test-Accounts.md)).
- **Tried on no third-party panel yet**: the connector is checked by its tests and a local fake panel. Run the whole round
  on yours — a sale, a renewal, «تغییر لینک», a switch off and on — before customers buy on it.

## A worked example

A recipe for a panel with a Marzban-like API, shortened from the one the shop's tests use — that one passed a full test
run against a local fake panel. A real Marzban panel belongs on its own connector ([Servers](Servers.md#the-connectors)):
this shows only how a recipe reads. Saved as a file, «خواندن از فایل» takes it as it is.

```json
{
  "version": 1,
  "auth": {
    "mode": "login",
    "login": {
      "request": {
        "method": "POST",
        "path": "/api/admin/token",
        "query": [],
        "headers": [],
        "body": { "type": "form", "json": "", "form": [["username", "{{username}}"], ["password", "{{password}}"]] }
      },
      "token_path": "access_token",
      "send": { "in": "header", "name": "Authorization", "value": "Bearer {{token}}" },
      "minutes": 60
    }
  },
  "names": { "min": 3, "max": 32, "chars": "a-zA-Z0-9_", "lowercase": false },
  "values": { "unlimited_traffic": "zero", "never_expires": "zero", "on": "active", "off": "disabled" },
  "requests": {
    "create": {
      "method": "POST",
      "path": "/api/user",
      "query": [],
      "headers": [],
      "body": {
        "type": "json",
        "json": "{\"username\": \"{{username}}\", \"proxies\": {\"vless\": {}}, \"inbounds\": {}, \"expire\": \"{{expire_unix}}\", \"data_limit\": \"{{traffic_bytes}}\", \"data_limit_reset_strategy\": \"no_reset\", \"status\": \"{{status}}\", \"note\": \"{{comment}}\"}",
        "form": []
      }
    },
    "get": { "method": "GET", "path": "/api/user/{{username}}", "query": [], "headers": [], "body": { "type": "none", "json": "", "form": [] } },
    "update": {
      "method": "PUT",
      "path": "/api/user/{{username}}",
      "query": [],
      "headers": [],
      "body": {
        "type": "json",
        "json": "{\"expire\": \"{{expire_unix}}\", \"data_limit\": \"{{traffic_bytes}}\", \"data_limit_reset_strategy\": \"no_reset\", \"status\": \"{{status}}\", \"note\": \"{{comment}}\"}",
        "form": []
      }
    },
    "delete": { "method": "DELETE", "path": "/api/user/{{username}}", "query": [], "headers": [], "body": { "type": "none", "json": "", "form": [] } },
    "reset": { "method": "POST", "path": "/api/user/{{username}}/reset", "query": [], "headers": [], "body": { "type": "none", "json": "", "form": [] } },
    "rotate": { "method": "POST", "path": "/api/user/{{username}}/revoke_sub", "query": [], "headers": [], "body": { "type": "none", "json": "", "form": [] } }
  },
  "user": {
    "root": "",
    "many": false,
    "name": "username",
    "used": { "path": "used_traffic", "unit": "bytes" },
    "limit": { "path": "data_limit", "unit": "bytes" },
    "expire": { "path": "expire", "unit": "unix" },
    "enabled": { "path": "status", "on": ["active", "on_hold"] },
    "link": { "path": "subscription_url" },
    "configs": { "path": "links" },
    "online": { "path": "online_at", "unit": "iso" }
  },
  "errors": {
    "not_found": { "status": [404], "path": "detail", "contains": "user not found" },
    "taken": { "status": [409] },
    "message": "detail"
  }
}
```

Tab by tab:

1. **«ورود به پنل»** — «نام کاربری و رمز». The sign-in request posts a form, `username` and `password`, to
   `/api/admin/token`; the token is at `access_token` in its answer, sent as the header `Authorization` with
   `Bearer {{token}}`, and kept 60 minutes. The form's «نام کاربری» and «رمز عبور» are a panel admin's.
2. **«نام کاربرها»** — 3 to 32 letters of both cases, digits and `_`.
3. **«مقدارها»** — no limit and no end are sent as 0; `{{status}}` is `active` or `disabled`.
4. **«درخواست‌ها»**:
   - «ساخت کاربر» — `POST /api/user` with a JSON body. `"{{expire_unix}}"` and `"{{traffic_bytes}}"` stand alone in
     their strings, so they go as numbers; `"{{status}}"` goes as `"active"`, or `"disabled"` for a service made
     switched off; `note` says whose the service is. `proxies`, `inbounds` and `data_limit_reset_strategy` are the
     panel's own fields, sent as they are written.
   - «خواندن کاربر» and «حذف کاربر» — `GET` and `DELETE` of `/api/user/{{username}}`, the name URL-encoded into the
     path. «ویرایش کاربر» — `PUT` of the same path with the terms; the name is in the path, so not in the body.
   - «صفر کردن مصرف» and «تغییر لینک» — `POST` to `…/reset` and `…/revoke_sub`, without a body: with them, renewals that
     count the traffic afresh and «تغییر لینک» work on this server.
   - No enable or disable request: a switch sends «ویرایش کاربر» with `status` changed — and `note` left out, since the
     comment is not read back: the panel keeps it.
5. **«خواندن جواب»** — the user is the whole answer of «خواندن کاربر» («جای کاربر در جواب» blank): its name at
   `username`; its usage at `used_traffic` and its limit at `data_limit`, in bytes; its end at `expire`, in unix
   seconds; switched on while `status` is `active` or `on_hold`; its link at `subscription_url` — a relative
   `/sub/…` is put after «آدرس پنل»'s scheme, host and port —; its configs at `links`; online by `online_at`, an ISO
   moment.
6. **«خطاها»** — no such user is a 404 whose `detail` holds `user not found` — both must hold, so another 404 of the
   panel's, as a path it does not have, is not taken for a user gone —, a name taken a 409, and the panel's own words
   are at `detail`.
7. **«آزمایش کامل»** — sign in, make, read, change, switch off and on, reset, a new link, delete: «خواندن کانفیگ‌ها»
   and «لیست کاربرها» are «انجام نشد», since its configs come with «خواندن کاربر» and it has no list request. Pass,
   save, and the server sells — its customers getting the link, the configs or both, as «تحویل سرویس» says: this
   recipe reads both.

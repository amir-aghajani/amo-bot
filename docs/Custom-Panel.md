[فارسی](fa/Custom-Panel.md)

# Custom panel

«پنل سفارشی» connects the shop to a VPN panel none of the connectors speaks, as long as it has an HTTP API: you describe
that API in the owner's web panel — how the shop signs in, the request for each thing it does, and where it finds a
user's values in the panel's answers —, and the shop then sells on it as it does on any server. You need not type it
yourself: from the panel's API description, the file in which many panels describe their own API, the shop builds the
recipe for you to look over ([building the recipe automatically](#building-the-recipe-automatically)). A full test run
on the real panel lets the server sell — or, at your word, a few read-only checks of it do
([selling without the full test](#selling-without-the-full-test)).

It reaches three kinds of panel:

- **Terms panels** — the shop sets each user's traffic, end and device limit, and hands over a subscription link,
  configs or both: most VPN panels.
- **Account panels** — SSH, OpenVPN, Cisco-style, an app's own login: a terms panel whose customers get a **username
  and password**, which the panel shows or the shop makes ([usernames and passwords](#usernames-and-passwords)).
- **Package panels** — resellers' panels that sell **fixed packages** of their own: a plan sells one
  package, a sale buys it, a renewal buys it again, days may be added, and the shop never sets a user's traffic or end;
  each purchase is paid from the shop's credit on the panel ([package panels](#package-panels)).

## When to use it

- **A panel with an HTTP API that answers JSON**: its users made, read and deleted over HTTP or HTTPS, each by its
  name, and a way in the shop can follow — none, an API token, or an admin's username and password sent with every
  request (HTTP Basic) or traded for a token or a session cookie.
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
| «نام کاربری» / «رمز عبور» | When the recipe signs in with a username and password, or sends them with every request as HTTP Basic: a panel admin's — a reseller's account, on a package panel —, which `{{username}}` and `{{password}}` stand for in the sign-in request. The password is kept encrypted |
| «دستورهای پنل» | The recipe, in its editor ([below](#the-recipe-editor)) |

Under «تنظیمات پیشرفته», as on every server: «بررسی گواهی TLS», «تایم‌اوت اتصال (ثانیه)», the SOCKS5 proxy, and «آدرس
اشتراک» — blank, the link is the one the recipe reads; set, the full prefix before the link's last part, for links that
must come from another address.

Each credential is optional, but a recipe whose sign-in needs one the form does not keep is refused: «دستورها ورود با
توکن دارند، اما توکن API داده نشده است.», «دستورها ورود با نام کاربری و رمز دارند، اما نام کاربری یا رمز داده نشده
است.» — the second for HTTP Basic too. As on every server, a kept secret stays only while the way to the panel stays
([the secrets](Servers.md#adding-a-server)).

«تحویل سرویس» offers «نام کاربری و رمز» and «لینک اشتراک و نام کاربری و رمز» only while the recipe in the editor gives
a username and password ([usernames and passwords](#usernames-and-passwords)); one saved before stays shown.

**«تست اتصال»** sends the recipe's «تست اتصال» request, or without one reads a user that cannot exist and expects the
recipe's «کاربر پیدا نشد» — or, where «خواندن کاربر» answers a list, a list without that name: it proves the address,
the sign-in and the read request. The name is made up on purpose, and a panel that answers it with a 2xx otherwise
fails the test saying so — «برای آزمایش اتصال، عمدا نامی ساختگی با «خواندن کاربر» خوانده شد و پنل به جای «کاربر پیدا
نشد» جواب موفق داد؛ «خطاها › کاربر پیدا نشد» را مطابق جواب پنل برای نامی که وجود ندارد تنظیم کنید. …» —, with what came
back where the panel said nothing in words: its status, and a list and how many items it held, or an object and its
first keys — only how many, where they read as ids —, never their values. Where that answer is a list — the read is a
search of users —, the test says to turn on «در این جا لیستی از کاربرهاست؛ کاربر با نامش پیدا می‌شود» in «خواندن
جواب», and where the list sits deeper in the answer, to give its path as «جای کاربر در جواب» too; an empty list gets
both pieces of advice: that switch, or else «خطاها › کاربر پیدا نشد» set to match that answer. The test ends within 45
seconds, however slow the panel — «زمان بررسی اتصال تمام شد: …» when that time ran out. It shows no status — the shop reads none from a custom panel. A package panel's
recipe also reads its packages with «خواندن پکیج‌ها» and lists them with their traffic, days and devices; a terms
panel's shows no inbounds. It holds the «تحویل سرویس» being set to the recipe as the form holds it: handing over the
link, a recipe that reads no link is said to leave the server unsellable; handing over configs, so is one that reads
none — no «کانفیگ‌ها» place, no «خواندن کانفیگ‌ها» request —; and handing over the username and password, so is one
that gives none. In the link's place, «کانفیگ» or «نام کاربری و رمز» is suggested only where the recipe gives it.

**«افزودن سرور»** saves it whether or not a test run passed; without one it is kept but cannot sell — unless
«بدون آزمایش کامل بفروش» is ticked and its checks pass ([selling without the full test](#selling-without-the-full-test))
—, and the form says so: «سرور اضافه شد، ولی هنوز قابل فروش نیست», with the reason ([when it can sell](#when-it-can-sell)).
Its page is then any server's, and its «تنظیمات اتصال» hold the same form and editor.

## Building the recipe automatically

Many panels describe their own HTTP API in a file of the standard for it — an **API description**: OpenAPI (3.0 or
3.1), or Swagger (2.0) as its older version is called, written as JSON or YAML. It lists every request the panel
takes, what each one sends and what it answers. «ساخت خودکار», over the editor beside «خواندن از فایل», builds the
recipe from it, so you look over and confirm a few things rather than type requests. «ساخت خودکار دستورها» asks where
to read it:

- **«فایل توضیح API»** — a `.json`, `.yaml` or `.yml` file of 2 MB at most, from your device. A panel's documentation
  page often offers it (a link named `openapi.json` or `swagger.json`, say); else its seller, or whoever runs it, can
  give it to you.
- **«پیدا کردن در آدرس پنل»** — the form's «آدرس پنل», written first: the shop asks the places where panels, and the
  web frameworks they are built on, usually serve their description — `/openapi.json`, `/swagger.json`, `/docs`,
  `/v3/api-docs` and the like, 13 places —, first under the address's own path, then at its host's root, and reads the
  first that is one. Nothing goes with them — no token, password or cookie —; a redirect is followed only to the same
  scheme, host and port (or from plain http on its usual port to https on that host), an answer past 2 MB is not
  read, and the search ends within 25 seconds. Found nowhere, it says how many places it asked, how many wanted a sign-in and how many did not
  answer in time, and to upload the file instead; a panel that does not answer the first place asked ends the search at
  once.

A file is refused, in a line saying why, when it is not UTF-8 — the panel says so of a UTF-16 file before sending it:
save it as UTF-8 —, neither JSON nor YAML, no OpenAPI or Swagger description, of another version (OpenAPI 3.0 and 3.1
and Swagger 2.0 are read), without requests (`paths`), with more than 2,000 requests, or nested — or grown by its
references — past what is read. A YAML file with merge keys (`<<`), or one nested too deeply for its YAML to be read,
is refused with the advice to upload the same description as JSON. A host that takes less in one request than such a
file needs refuses it before the shop sees it: «فایل به فروشگاه نرسید: از حد بارگذاری هاست بزرگ‌تر است. «پیدا کردن در
آدرس پنل» را امتحان کنید، یا از پشتیبانی هاست بخواهید این حد را بالا ببرد.» **«امتحان روی خود پنل»**, ticked as
the dialog opens, also tries the built recipe's reads on the panel ([the checks](#the-checks-on-the-panel)). The dialog
waits up to two minutes for the search and the checks, «انصراف» giving it up; an admin builds one every 10
seconds at most, a file that is no description counting for none. Nothing is saved by it.

### What comes back

- **The panel** — its title, version and standard, and where its description was found.
- **A connector of the shop's own** — a panel one of the connectors speaks, known by paths of that panel's own (its
  title only tells a fork from the panel it came from), is named: «این پنل در فروشگاه کانکتور خودش را دارد: «…». این
  فرم کانکتور را عوض نمی‌کند؛ بهتر است سرور تازه‌ای با کانکتور «…» اضافه کنید، که نوشتن دستورها را لازم ندارد.» The
  recipe is built and checked all the same, and the form stays «پنل سفارشی» ([when to use it](#when-to-use-it)).
- **The address** — the recipe's paths are the description's, so «آدرس پنل» must be the address the description gives
  its server, often your panel's host with a path (`/api/v1`, say). Where the form's differs, the address it should be
  is shown with why, and «استفاده از این آدرس» puts it in the form; where none is suggested, a line says why. Your
  address's scheme, host and port always stay — a description naming another host, plain http or another port only
  adds its path —, and so does a path you typed yourself, unless the description's paths still run under it: a panel
  behind a proxy may sit under a path its description never names. With no «آدرس پنل» in the form, the description's
  own server is suggested; a description with no server, with a variable in it, or only with the address of the
  computer it was written on, leaves «آدرس پنل» to you, and says so.
- **What it found**, in four groups, each item a place of the recipe in the editor's words, why, and the part of the
  description it came from:
  - **«باید تایید کنید»** — what the description does not say, so the shop chose: the unit of each traffic and the form
    of each time it does not state (in words, in a format such as `date-time`, or in a name such as `traffic_gb`) —
    or where a name's unit and the words disagree —, a date written otherwise (`YYYY/MM/DD`, the Jalali calendar),
    which the recipe can neither send nor read, how "no limit" and "never" are sent — read from the value the
    description puts beside those words —, which values of a user's state mean switched on, the rule of names, and how
    the panel answers for no such user where the description shows no text for it (a 404 alone, which a wrong path
    gives too). Each has a box: compare it with your panel, and tick it — a wrong one you change in the editor
    afterwards.
  - **«پیدا نشد»** — what the description gives nothing for, among them:
    - a value a request requires and the shop has none for — never made up: it is written `{{fill_in}}`, a
      placeholder that does not exist, so neither the editor nor the server takes the recipe until you put the
      panel's own value there;
    - a sign-in the shop cannot trust — one whose address or name does not say token, login, sign-in, auth or session,
      or says register, sign-up, log-out, revoke, reset, password or delete; one on another host; one that answers no
      token —: its path is left blank, so no username or password can reach it until you write it;
    - a request the description has only under a name that is no read's: a request counts as a read — a user read,
      the list, the packages, the credit — only when its name or summary begins with a read's verb (get, list, show,
      find, search …, in Persian too: «دریافت», «نمایش», «لیست» …) or names only the description's own things
      (`Users`, `Seller balance`); any other is never used as one, and the finding names the word that kept it out.
  - **«حدس زده شد»** — chosen by names and shapes: which request makes a user, where the user is in an answer, which
    field is the usage. The full test run shows whether each is right. A user list is used only when its items carry
    what «خواندن کاربر» reads — the name, usage, limit, end and switch —; otherwise it is left out, said here, and the
    shop reads each user on its own.
  - **«پیدا شد»** — what the description says plainly: a token's header and its prefix (`Bearer`, `Token`) among them.
- **The checks** on the panel, where they ran ([below](#the-checks-on-the-panel)), and **«یادداشت‌ها»**: what of the
  description was left out — a reference to another file, say — and why a check did not run.

**Why units are yours to confirm**: the shop sends a traffic and reads it back in the same unit, so a wrong unit is
wrong both ways and what the panel answers agrees with what was sent — a full test run passes all the same. A panel
that keeps gigabytes, sent `1073741824` for 1 GB as if it kept bytes, gives the user a billion gigabytes, and reads
back the number it was sent. Only you can tell, from the panel's own screens or its documentation.

### The checks on the panel

With «امتحان روی خود پنل», the shop sends a few requests of the built recipe to the panel with the form's credentials
— reads alone: nothing is made, changed or bought there. Each is a line of «امتحان روی پنل», «موفق» or «ناموفق», with
its status and «درخواست و جواب» (the request, and the start of the answer, every secret as `••••`):

1. «ورود به پنل», when the recipe signs in with a username and password — refused, nothing else is tried.
2. «تست اتصال» — the recipe's own «تست اتصال» request, or «خواندن کاربر» of a made-up name, as the form's «تست اتصال»
   sends it ([adding one](#adding-one)).
3. «لیست کاربرها» — its first page: how many users, and the total it says.
4. «خواندن پکیج‌ها» — a package panel's catalogue, its first page: how many packages, and the first of their titles.
5. «اعتبار پنل» — what is left, and whether the account is blocked.

Only GET requests go, beside the sign-in, and by the same rule the recipe was built by: a read the recipe sends as a
POST, one whose path or query names something done (`create`, `delete`, `renew`, `reset`, `recharge` …), or one the
description does not name as a read (its name or summary beginning with no read's verb nor its own things) is passed
over — the notes say so, for you to send it with «گرفتن جواب از پنل» in the editor —, and so is a part the recipe does
not have whole yet; a sign-in goes only where its address or name says it is one. A real answer may correct where the recipe guessed a list is — the users, the
packages, a list's total —, but only to a list with items whose first holds the user's name or the package's key: the
recipe is corrected, and a «حدس زده شد» finding says it came from the panel's real answer. The checks go to the form's address, or to the suggested one
when it has the same scheme, host and port — the credentials go nowhere else —, and end within 30 seconds. None runs,
and a note says why, without «آدرس پنل» (a file built alone), with a suggested address elsewhere (put it in «آدرس پنل»
and build again), without the credentials the recipe's sign-in needs, or while the sign-in it built is not sure — not
found, to confirm, or a sign-in request guessed —: no username, password or token is sent then (a guess that the panel
needs no sign-in is still tried). What the checks and the notes show of the panel's answers has every secret masked.

### Taking it into the editor

«استفاده از این دستورها» takes the recipe into the editor once every «باید تایید کنید» is ticked — until then, beside
it, how many are left; where a check on the panel failed, it says how many, a warning that holds nothing back (the
form's credentials may be what failed). It asks first when the editor holds a recipe («جایگزین کردن»), and when the
suggested address is not in the form yet: «دستورها با این آدرس» or «فقط دستورها». Closing the dialog once something is
ticked asks first too. What was not found is listed over the editor's sections until you fill it in, and stays blank
there — a request without a path says «مسیر خالی است.» —, a problem the editor counts and the server refuses, never a
guess that reads as written. From there it is a recipe like any: «تست اتصال», «آزمایش کامل» — or «بدون آزمایش کامل
بفروش» — and the save. «از نو» starts again.

The rules it builds by are general — words, shapes, formats and what HTTP itself says, never the names of one panel —,
so they work on a panel the shop has never seen, and may still guess wrong on one: the checks, the full test run and
your eye are what holds it.

### A panel without a description

A panel that publishes none, or whose description has no requests for users («در این توضیح، درخواستی برای کاربرها
پیدا نشد؛ دستورهای این پنل را باید دستی نوشت.»), is written in the editor by hand: «گرفتن جواب از پنل» fetches its
real answers to map ([reading the answers](#reading-the-answers)), and the worked examples show two recipes whole — a
terms panel's ([a worked example](#a-worked-example)) and a package panel's
([a package panel](#a-worked-example-a-package-panel)). A description that leaves much out is used the same way: build
what it gives, then fill in the rest.

## The recipe editor

«دستورهای پنل» is edited in seven tabs, in this order — on a phone, a «بخش» pick of the same seven. Each tab counts the
problems it sees in its part — a hint: the server's own check, when the form is saved or a test run starts, is the one
that counts, and its refusal stands over the tabs, every problem at once, naming the request and the field. Beside the
problems stand notes, which no tab counts: what the shop will not do with the recipe as it is — no link, configs or
username and password to hand over, a password read from nowhere (no place for it, and no request sending
`{{secret}}`), a new link's password that no read says ([usernames and passwords](#usernames-and-passwords)), no
traffic limit sent ([below](#a-traffic-limit-on-the-panel)), no device limit kept, an update that leaves a key out
([values](#values)) —, and a credential written into the recipe itself, which would travel with its file: a literal
value of a header such as `Authorization`, or of a parameter, a form field or a JSON key named `key`, `token`,
`api_key`, `secret`, `password` and the like, and a sign-in request that does not send `{{password}}`. Beside the tabs,
«ساخت خودکار» ([building the recipe automatically](#building-the-recipe-automatically)), «خواندن از فایل» and «ذخیره در
فایل» ([the recipe as a file](#the-recipe-as-a-file)). A new recipe starts as a common REST panel's — a bearer token, a
user at `/api/user/{{username}}`, its values at the answer's top, no such user a 404 whose `detail` holds
`user not found` — for you to change to your panel's own. A package panel's recipe starts from the same, turned by «پنل
پکیج می‌فروشد» ([requests](#requests)).

### Signing in

«ورود به پنل» › «راه ورود»:

- **«بدون ورود»** — requests go as they are.
- **«توکن API»** — the form's «توکن API» goes with every request: «هدر», a header's name and a value that holds
  `{{token}}` (`Authorization` and `Bearer {{token}}`), or «پارامتر query», a query parameter whose value is the token
  itself — kept as `{{token}}`, whatever a recipe's file says.
- **«نام کاربری و رمز (Basic)»** — the form's «نام کاربری» and «رمز عبور» go with every request as HTTP Basic
  (`Authorization: Basic …`, the two in base64), with no sign-in request: an answer of 401 is the username and password
  refused. A blank one fails before anything is sent, and a test run or a fetch shows the header as `Basic ••••`.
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
forgets it, signs in once more and sends the request again; so does a redirect answered to a read on a kept session of
cookies, which is how a panel of pages sends you to its sign-in page once a session ends. A request that changes
something — a create, a renewal, a delete — is not sent again for a redirect: such a panel may answer one it did so too.
The token, username and password are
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
- **«رمز کاربرها»** — switched on, the shop makes each user's secret, what `{{secret}}` stands for: «طول رمز (حرف)»
  random characters, 4 to 64, of «حرف‌های مجاز» — «فقط عدد», «حروف کوچک انگلیسی و عدد» or «حروف کوچک و بزرگ انگلیسی و
  عدد» (8 of the last, as it starts). A new one for every request that sends it — «ساخت کاربر», «تغییر لینک» —, and the
  one sent is kept as the user's password ([usernames and passwords](#usernames-and-passwords)). A recipe that uses
  `{{secret}}` without it is refused.

A package panel's recipe sends no terms: its «مقدارها» holds the two words of the switch and «رمز کاربرها» alone.

In answers, a limit of 0, `null` or none at all reads as no limit, and an end of 0, `null` or empty as never, whatever
these say — and so does a number too large to keep (traffic of 2^62 bytes or more, a device limit past 2^31 − 1, an end
past the year 9999), which is how some panels write "no limit"; an end at or before 1970 is never too. Whether a user is
switched on is read by «روشن بودن» ([reading the answers](#reading-the-answers)).

### Requests

«درخواست‌ها» — a card a request: the required ones first — for a terms panel «ساخت کاربر», «خواندن کاربر», «ویرایش
کاربر» and «حذف کاربر» —, then the optional ones you add from «افزودن درخواست اختیاری», each removed again from its
card — asked first once something is written in it. An added one starts with its usual method and a blank path for you to write — a problem the editor counts until
you do —, the on-hold ones as a copy of their twin.

Above them, **«پنل پکیج می‌فروشد»** makes the recipe a package panel's ([package panels](#package-panels)). Its required
requests are then «ساخت کاربر», «خواندن کاربر», «حذف کاربر», «روشن کردن کاربر», «خاموش کردن کاربر», «خواندن پکیج‌ها» and
«تمدید با پکیج»; its «ویرایش کاربر» is the optional «ویرایش مشخصات», which changes a user's details alone — the note,
the Telegram id, the switch —, never its terms; «صفر کردن مصرف» and the two on-hold requests are refused there, as are
the package panel's own requests in a terms panel's recipe. Switched on, it adds the requests a package panel needs as
they start, and the «پکیج‌ها» answer of «خواندن جواب», and drops the ones refused; switched off, it takes the package
panel's away again. Where that drops something you wrote, it names what and asks first.

| Request | What it is for | Without it |
|---|---|---|
| «روشن کردن کاربر» / «خاموش کردن کاربر» | Switching a service on and off. Required in a package panel's recipe | «ویرایش کاربر» is sent with the user's terms as «خواندن کاربر» read them and the switch changed. The comment and the Telegram id are not read from the panel, so `{{comment}}` and `{{telegram_id}}` are left out then — a JSON key holding one alone, a query or form row that is one alone —, never sent blank; so is `{{ip_limit}}` while the device limit is not read |
| «صفر کردن مصرف» | A user's traffic counted afresh. A terms panel's alone | A renewal that counts the traffic afresh — of a service that ended, by «ریست حجم + افزایش روز», or a renewed period beginning ([renewal](Bot-Settings.md#renewal)) — fails on this server |
| «لیست کاربرها» | The 15-minute sync reads every user at once — page after page when it pages ([paging](#paging)) | The sync asks for each service on its own |
| «تغییر لینک» | «تغییر لینک»: the user's link, configs or password renewed | No «تغییر لینک» on this server |
| «خواندن کانفیگ‌ها» | Configs, for a panel whose «خواندن کاربر» answer has none | Configs only from «خواندن کاربر»'s answer |
| «تست اتصال» | «تست اتصال» and «بررسی اتصال» | They read a user that cannot exist and expect «کاربر پیدا نشد» |
| «ساخت کاربر با شروع از اولین اتصال» / «ویرایش کاربر با شروع از اولین اتصال» | A service whose term starts at its first connection, sent as the panel takes such a term. A terms panel's alone | Such a term is sent as an end that far from now |
| «خواندن پکیج‌ها» | A package panel's: the packages it sells the shop — the server's inbounds, each one a plan may sell. Required there | — |
| «تمدید با پکیج» | A package panel's: a user's package bought again — the panel adds it at once or queues it behind the one in use. Required there | — |
| «افزودن روز» | A package panel's: `{{add_days}}` whole days added to a user — extra days, and grants of days | No days are added on this server: neither is offered |
| «اعتبار پنل» | The shop's credit on the panel, read every 15 minutes and shown on the server's page; an account the panel says is blocked stops the server's sales ([package panels](#package-panels)) | No credit is shown or held |

Each request has:

- **«متد»** — GET, POST, PUT, PATCH or DELETE; «خواندن کاربر», «لیست کاربرها», «خواندن کانفیگ‌ها», «تست اتصال»,
  «خواندن پکیج‌ها» and «اعتبار پنل» only read, so they are GET or POST alone. **«مسیر»** — from `/`, joined to «آدرس
  پنل» ([paths](#paths)).
- **«پارامترهای query»** and **«هدرها»** — rows of a name and a value, 30 at most; a value may hold placeholders, a name
  never. `Host`, `Content-Length`, `Transfer-Encoding` and `Connection` are the shop's to send.
- **«بدنه درخواست»** — «بدون بدنه», «JSON», «فرم» (rows, sent URL-encoded) or «فرم چندبخشی» (rows sent as
  `multipart/form-data`: text fields, no files; its boundary the shop's, over any `Content-Type` the recipe gives). A
  JSON body is checked as it is typed — 20,000 characters at most —, and «مرتب کردن» lays it out.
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
- **never takes a change it is not sure of for one not made**: answered with a redirect, or with a 2xx the success test
  cannot be held to (no JSON, or JSON with neither what the test looks for nor the panel's own words), it may have been
  done. The shop looks for the user before it does anything else, and never buys a package again by itself;
- **reads a user before it changes it**, with «خواندن کاربر» — which is how `{{id}}` and `{{second_id}}` are known —,
  and back after «ساخت کاربر», «ویرایش کاربر», «تغییر لینک», «تمدید با پکیج» and «افزودن روز», whose own answers it
  does not read: «خواندن کاربر» must find a user right after it is made;
- **never sends a request it cannot write**: one that holds `{{id}}` while «شناسه کاربر» read none, or `{{second_id}}`
  while «شناسه دوم» read none, or one a value would break — a path part left empty or only dots, a header with a line
  break —; the failure names the request and its part, and nothing went to the panel;
- **checks a change whose answer never came** by reading the user back, as on every server — but never sends again a
  «تمدید با پکیج» or «افزودن روز» whose answer never came, or came as an error of the panel's own (a 5xx): it may have
  been done, so it goes to support to check on the panel first ([package panels](#package-panels));
- **reads a refusal as no credit** where «خطاها» › «اعتبار کافی نیست» says so — of «ساخت کاربر» and «تمدید با پکیج»
  alone, the requests that buy ([errors](#errors));
- **switches at once** a user the panel left otherwise than asked after «ساخت کاربر» or «ویرایش کاربر» — on when it was
  to be off, or off when it was to be on —, and reads it again.

### Reading the answers

«خواندن جواب» — where the shop finds things in the panel's answers. «جواب کدام درخواست» picks the answer you map:
«خواندن کاربر», and «لیست کاربرها», «کانفیگ‌ها», «پکیج‌ها», «اعتبار پنل» or «ورود» when the recipe has those requests.

- **A sample** — paste one into «جواب نمونه», or fetch a real one: «گرفتن جواب از پنل» sends one read-only request
  with the form's recipe and connection as they are — «خواندن کاربر» or «خواندن کانفیگ‌ها» of the user you name in «نام
  یک کاربر موجود در پنل», «لیست کاربرها», «خواندن پکیج‌ها», «اعتبار پنل», or the sign-in —, never one of the recipe's
  writes; the reads are GET or POST alone. A list or a catalogue that pages is fetched at its first page, of the page
  size its answer gives — without one, the fetch is refused ([paging](#paging)). The request and the answer are shown,
  the secrets masked; a fetch ends within 60 seconds, its sign-in included, and an admin fetches 30 a minute at most.
- **The tree** — a JSON sample is drawn as a tree. Pressing a node offers the places it can fill — «خود کاربر
  اینجاست», «نام کاربر», «مصرف», «حجم», «انقضا», «لینک اشتراک», «کانفیگ‌ها», «شناسه دوم» …, and a package's or the
  credit's places on those answers — and writes its path into the one you pick.
- **The places** — each a path ([paths](#paths)) with its unit beside it, typed in or filled from the tree:

| Place | Its unit, and how it reads |
|---|---|
| «جای کاربر در جواب» | Blank: the whole answer is the user. With «در این جا لیستی از کاربرهاست؛ کاربر با نامش پیدا می‌شود», a list in which the user is the item of its name — as written, else in any case; two by one name fail that action, without marking the server down |
| «تعداد کل در جواب» | With the list option alone: where the answer says how many users match in all, for a panel whose answer to a search is cut short. A user missing from a list shorter than that is no user gone: the action fails, without marking the server down |
| «نام کاربر» | Required. A user read must be the one asked for |
| «شناسه کاربر» | What `{{id}}` stands for |
| «شناسه دوم» | What `{{second_id}}` stands for — a package panel's plan in use, say (`active_plan.id`) |
| «مصرف», or «آپلود» and «دانلود» | One of the two ways is required: «بایت», «کیلوبایت», «مگابایت» or «گیگابایت» (1024 to the next) |
| «حجم» | Required, in the same units |
| «انقضا» | Required: «ثانیه یونیکس», «میلی‌ثانیه یونیکس», «تاریخ ISO» or «روز باقی‌مانده». In days left, 0 is never, as `null` and empty are, and a count below 0 an end gone by — which a switch through «ویرایش کاربر» sends back as a whole day, `{{expire_days}}` being never 0. A panel that counts a user down to 0 as it ends has its ended users read as never ending: on such a panel, read the end as a moment where its answer has one; one that can say "never" as `null` or empty should |
| «مدت در انتظار اولین اتصال» | «ثانیه» or «روز»: a term waiting for the first connection, read while there is no end. Required with the on-hold requests — a waiting user would read as one that never ends —: a recipe with one and without this is refused |
| «روشن بودن» | Required, with «مقدارهای روشن»: the values that mean switched on, separated by commas (`active, on_hold`), 20 at most |
| «تمام شده» | With «مقدارهای تمام شده», as «روشن بودن» has its values: matched, the user reads as ended now — an end already gone by kept as it is —, for a panel that says so beside an end it may not show |
| «لینک اشتراک» | With «پیشوند لینک نسبی» for a relative link — without it, a relative link goes after «آدرس پنل»'s scheme, host and port |
| «کانفیگ‌ها» | A list of links, or one text of lines (or base64 of them) |
| «آنلاین بودن» | «true یا false», or the last connection in unix seconds, milliseconds or ISO — online when seen in the last two minutes |
| «تعداد کاربر هم‌زمان» | 0 is no limit |
| «نام کاربری و رمز» | Ticked, the username and password a customer signs in with: «نام کاربری» and «رمز», each a path, or blank — the username then the shop's own name for the user, the password the secret the shop last sent ([usernames and passwords](#usernames-and-passwords)) |

- **«لیست کاربرها»'s answer** — «جای کاربرها», the list — blank, the answer is the list itself —, each item read by the
  places above; «تعداد کل کاربرها»: larger than the users given — a number too large to count is more than any list
  gives —, and the sync asks for each service on its own; and «کاربرهای هر صفحه», when the request pages
  ([paging](#paging)). An [import from another bot](Importing.md) onto a custom server reads on its own any user its
  list does not show, never taking it for one not on the panel.
- **«پکیج‌ها»' answer** (of «خواندن پکیج‌ها») — «جای پکیج‌ها», the list — blank, the answer is the list itself —, and in
  each item: «شناسه پکیج» (required: what `{{package}}` stands for; an item without one is left out, a key given twice
  read once), «نام پکیج» (required), «حجم پکیج» (required, in a unit as «حجم»: 0, `null` or none is unlimited, and so
  are the words of «مقدارهای حجم نامحدود», `Unlimited` say, in any case), «روزهای پکیج» (required: its whole days; 0 or
  none, a package that never ends), «تعداد کاربر پکیج» (0 or none, no limit) and «قیمت پکیج» (shown to you alone, in
  the panel's own money, never compared with the shop's prices); «پکیج‌های هر صفحه» when the request pages.
- **«اعتبار پنل»'s answer** — «اعتبار مانده», what the shop has left to spend there, shown as the panel writes it (64
  characters at most), and «مسدود بودن» with «مقدارهای مسدود»: matched, the panel blocks the shop's account. One of
  the two at least.
- **«کانفیگ‌ها»' answer** (of «خواندن کانفیگ‌ها») — «جای کانفیگ‌ها در جواب», and «نوع جواب»: «JSON», or «متن خط‌به‌خط یا
  base64» — the whole body: choosing it empties the path.
- **The sign-in's answer** — pressing the token writes «جای توکن در جواب».

Under a «خواندن کاربر» or «لیست کاربرها» sample, **«آنچه فروشگاه از این جواب می‌خواند»** shows what the shop reads of
the user — of the list, its first —: the name, usage, limit, end, state, link, configs, second id, whether it ended, its
username (the shop's own name where no path is given) and whether a password is read — never the password itself —, or
why one is not read. Under a «پکیج‌ها» sample it lists the packages as the shop reads them, and under an «اعتبار پنل»
sample the credit and whether the account is blocked. It reads them as the shop does: the link after «آدرس اشتراک» when
the form has one, a term waiting for the first connection only while there is no end, a number too large to keep as no
limit or never ([values](#values)), and the configs as the shop keeps them — the spaces of a name after `#` as `%20`, a
link that only installs a subscription in an app left out.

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
- **«اعتبار کافی نیست»** (403, as it starts) — how «ساخت کاربر» or «تمدید با پکیج» says the shop's credit on the panel
  does not cover it: the sale or renewal then fails as «اعتبار حساب فروشگاه در پنل برای این کار کافی نیست.», the
  panel's words after it, and nothing was bought — never a failure that may have been done. «افزودن روز» buys nothing:
  its refusals are the panel's own, in its words, whatever this says.
- **«جای متن خطای پنل»** — where the panel's own words of a refusal are, shown cut short in the failure.

### The full test run

«آزمایش کامل» › «اجرای آزمایش کامل» runs the recipe on the real panel, as the form holds it, with a throwaway user —
`amotest` and six random characters, fitted to the name rule; under a short «بلندترین نام (حرف)» the prefix is cut,
never the random part —, one request a step:

1. «ورود به پنل», for a username-and-password sign-in.
2. «ساخت کاربر آزمایشی»: 1 GB, ending a day from now, a device limit of 1 when the recipe keeps one
   ([what a custom server offers](#what-a-custom-server-offers)).
3. «خواندن کاربر»: every value mapped is read — «شناسه کاربر» and «شناسه دوم» too, when they are mapped; not ended;
   the limit and the end as sent (the end within a day, for a panel that keeps whole days); switched on; the link when
   «تحویل سرویس» gives the link, configs when it gives configs, a username and password when it gives them; the device
   limit 1, when it was sent.
4. «خواندن کانفیگ‌ها», when the server delivers configs and they come from that request.
5. «ویرایش کاربر» (2 GB, two days, a device limit of 2 when the recipe keeps one) and «خواندن بعد از ویرایش», which reads
   them back, switched on, the end moved on from where the first read found it.
6. «خاموش کردن» and «خواندن بعد از خاموش کردن», «روشن کردن» and «خواندن بعد از روشن کردن».
7. «صفر کردن مصرف»; «تغییر لینک» and «خواندن بعد از تغییر لینک» — the link, or without one the configs, must have
   changed: configs by the ids and passwords in them, since a panel may draw their other parts afresh at every read, and
   those of «خواندن کانفیگ‌ها» read again; where «تحویل سرویس» gives the username and password, that or the username
   and password — one of the two changed is enough, and with neither a link nor configs read, the username and password
   must have —; «لیست کاربرها», read page by page when it pages, the test user among them — unless «تعداد کل کاربرها»
   says more users than it gave, when the sync asks one by one —: each when the recipe has the request.
8. «حذف کاربر آزمایشی» and «خواندن بعد از حذف (نباید پیدا شود)».

**A package panel's run buys**: its test user is made on a real package and renewed once, both paid from the shop's
credit on the panel. Above «اجرای آزمایش کامل», «گرفتن پکیج‌ها از پنل» reads the catalogue with «خواندن پکیج‌ها» —
nothing bought; its first page alone, when it pages —, «پکیج آزمایش» picks the package — where the recipe adds days,
the first of limited traffic is picked for you, since some panels add no days to an unlimited one —, and
a box agrees to the cost: «این آزمایش یک بار پکیج «…» را می‌خرد و یک بار تمدیدش می‌کند؛ هزینه هر دو از اعتبار فروشگاه در
پنل کم می‌شود.» The run waits for both («پکیج را انتخاب و هزینه را تایید کنید.»), and the box clears after each run and
each new pick; a run sent without them is refused, «آزمایش کامل یک پکیج واقعی می‌خرد و یک بار تمدیدش می‌کند؛ پکیج را
انتخاب و هزینه را تایید کنید.», before anything is sent. Its steps:

1. «ورود به پنل», for a username-and-password sign-in.
2. «خواندن پکیج‌ها»: every package read, each with its title, the one picked among them.
3. «ساخت کاربر آزمایشی» on that package: only the name and the note go — the terms are the package's —, and a new
   secret where the request sends `{{secret}}`.
4. «خواندن کاربر»: as above, but the limit is the package's traffic and the end its days from now, within a day — none,
   for a package that never ends.
5. «خواندن کانفیگ‌ها», when the server delivers configs from that request.
6. «ویرایش مشخصات» and «خواندن بعد از ویرایش» — the user there, switched on —, when the recipe has the request.
7. «افزودن روز», one day, and «خواندن بعد از افزودن روز» — the end a day later, give or take a day —, when the recipe
   has the request.
8. «تمدید با پکیج» and «خواندن بعد از تمدید»: the user there and switched on — its terms are not held, since the panel
   may queue the package behind the one in use.
9. «خاموش کردن» and «خواندن بعد از خاموش کردن», «روشن کردن» and «خواندن بعد از روشن کردن».
10. «تغییر لینک», «خواندن بعد از تغییر لینک» and «لیست کاربرها», as above — no «صفر کردن مصرف».
11. «حذف کاربر آزمایشی» and «خواندن بعد از حذف (نباید پیدا شود)».

One create and one renewal are bought, never more: a create whose answer never came is looked for before it is
deleted, and a renewal is never sent again.

Each step is listed «موفق», «ناموفق» or «انجام نشد», its request and answer behind «درخواست و جواب» — every secret, what
a sign-in gave and a password the shop made, as `••••`, and so a password among what a step read; an answer cut to
16 KB, a JSON one still JSON (its lists cut to their first items, its objects to their first keys, its long strings to
their start), and no part of a secret shown. A failed step stops the run and says why, naming the place to check — with
what it read all the same, where it read something (a catalogue without the package picked). The test user, once made,
is deleted whatever happened — so is one a create may have made though it failed: answered with a 2xx that fails its
success test or is no JSON to hold to it, with a redirect, or not at all; that one is looked for first and deleted only
when it is there —, and it is deleted too when something unexpected breaks the run. A create that failed because
signing in again on the way failed made none: the panel had refused it for its sign-in, and it was not sent again. A
delete that failed says to remove it on the panel by hand.

A run's steps share 60 seconds, and the test user's delete has another 25 of its own: a run ends within about 85
seconds, however slow the panel — under the cut of about 100 seconds a proxy in front of the shop may make, so the
run's outcome reaches you. A request is given what time is left as its timeout, and none is sent once it is gone. An
admin starts one every 10 seconds at most. Nothing is saved by it. «اجرای آزمایش کامل» waits while «تست اتصال», a save
or a fetch of an answer is under way, and «گرفتن جواب از پنل», «تست اتصال» and the save wait while a run is.

Every step passed: «همه مرحله‌ها موفق بود. با ذخیره، این سرور قابل فروش می‌شود.» — the run's pass goes with the save.
Change the recipe, «آدرس پنل» or «تحویل سرویس» after it, and the editor says the run no longer stands: «آزمایش موفق
بود، ولی دستورها، آدرس پنل یا تحویل سرویس بعد از آن عوض شده؛ دوباره آزمایش کنید.» Under «اجرای آزمایش کامل» is
«بدون آزمایش کامل بفروش», for a server you sell without a run ([selling without the full
test](#selling-without-the-full-test)).

## Placeholders

A request is a template: `{{name}}` stands for a value the shop fills in for that request. Only these exist, each where
it is allowed — an unknown or misplaced one is refused as the recipe is saved, naming the request and the field (so is
`{{fill_in}}`, which «ساخت خودکار» writes where a value is required and it has none):

| Placeholder | It is | Allowed in |
|---|---|---|
| `{{username}}` | The user's name on the panel; in the sign-in request, the form's «نام کاربری» | Every request but the list, the test, the packages and the credit |
| `{{id}}` | The user's id on the panel, as «شناسه کاربر» reads it from «خواندن کاربر»: a request that holds it is never sent while none was read | Update, delete, enable, disable, reset, rotate, configs, renewal, days added — not create or get |
| `{{second_id}}` | The user's second id, as «شناسه دوم» reads it from «خواندن کاربر»: a request that holds it is never sent while none was read | Update, delete, enable, disable, reset, rotate, configs, renewal, days added — not create or get |
| `{{traffic_bytes}}`, `{{traffic_kb}}`, `{{traffic_mb}}`, `{{traffic_gb}}` | The traffic limit, 1024 to the next unit: whole where it divides, else to six places. A limit never comes out as 0, however little is left of it: a used-up service is not read as an unlimited one | A terms panel's create and update |
| `{{expire_unix}}`, `{{expire_unix_ms}}`, `{{expire_iso}}`, `{{expire_date}}` | The end: unix seconds, unix milliseconds, ISO 8601 in UTC, `Y-m-d` | A terms panel's create and update |
| `{{expire_days}}` | Whole days left, rounded up — never 0 | A terms panel's create and update |
| `{{on_hold_seconds}}`, `{{on_hold_days}}` | A term waiting for the first connection (days rounded up) in the on-hold requests; 0 elsewhere | A terms panel's create and update |
| `{{ip_limit}}` | The device limit, 0 for none | A terms panel's create and update |
| `{{telegram_id}}` | The customer's Telegram id; for one without, empty (`null` alone in a JSON body) | Create and update |
| `{{comment}}` | The note the shop gives every client: whose it is (the customer's Telegram id and username) | Create and update |
| `{{enabled}}` | `true` or `false` | Create and update |
| `{{status}}` | «وضعیت روشن» or «وضعیت خاموش» | Create and update |
| `{{secret}}` | A new random secret by «رمز کاربرها», every request; the one sent is kept as the user's password | Create and rotate — only with «رمز کاربرها» |
| `{{package}}` | The package's key, as «شناسه پکیج» reads it from «خواندن پکیج‌ها»: the package the plan sells | A package panel's create and renewal — required in both |
| `{{add_days}}` | The whole days to add, 1 or more | Days added |
| `{{page}}`, `{{offset}}`, `{{page_size}}` | The page from 1, its first item from 0, the items a page ([paging](#paging)) | The list and the packages — `{{page_size}}` only beside one of the other two |
| `{{uuid}}` | A new random UUID, every request | Every request but the list, the test, the packages and the credit |
| `{{random}}` | 16 random hex letters | Every request |
| `{{now_unix}}` | Now, in unix seconds | Every request |
| `{{password}}` | The form's «رمز عبور» | The sign-in request alone |
| `{{token}}` | The token | The way the token is sent («ورود به پنل») alone |

"Create and update" includes their on-hold forms. A service without a traffic limit or an end has these as
«مقدارها» says. A package panel's create and «ویرایش مشخصات» say nothing of a user's terms — its package sets them —:
a traffic, end, on-hold or device placeholder there is refused, «… در دستورهای پنل پکیجی به کار نمی‌رود: حجم، زمان و
تعداد کاربر را پکیج تعیین می‌کند.»

- **In a JSON body**, a string that is one placeholder alone goes as its value's type — a number, `true` or `false`,
  `null`, or text: `"data_limit": "{{traffic_bytes}}"` is sent as `"data_limit": 1073741824`. Inside a longer string
  it is written as text (`"Bearer {{token}}"`). Placeholders go inside strings only — never a key, never bare.
- **Everywhere else** — a path, a query, a header, a form — values are text: `true` and `false` spelled, no limit as 0
  or empty. A path's values are URL-encoded, and one that comes out empty or only dots fails the request before it is
  sent; a header's may hold no line break.

## Paths

- **A request's «مسیر»** starts with `/` and is joined to «آدرس پنل» as it is: `https://panel.example.com/api` and
  `/user/{{username}}` make `https://panel.example.com/api/user/ali`. Never a scheme or a host, `//`, a `.` or `..`
  part (written `%2e` or not, and between backslashes or encoded slashes too), `?` or `#` (the query has rows of its
  own), or a space; 1000 characters at most. A value
  put into it is URL-encoded, and one that comes out empty or only dots — a `{{id}}` not read — fails the request
  before it is sent, so no request leaves the panel's address or lands on another of its paths.
- **A path in an answer** — in «خواندن جواب», «خطاها», «جای توکن در جواب» or a success test — is the keys down to the
  value, joined by dots: `data.user.used_traffic`. A part of digits is an item of a list, from 0
  (`data.users.0.username`); blank is the whole answer. Nothing else: no wildcards, no expressions — a recipe holds no
  code.

## Paging

For a panel that gives its users, or its packages, a page at a time: «لیست کاربرها» or «خواندن پکیج‌ها» holds `{{page}}`
(from 1) or `{{offset}}` (from 0) — with `{{page_size}}` where the panel takes the page's size, never `{{page_size}}`
alone —, and its answer gives the page's size, «کاربرهای هر صفحه» or «پکیج‌های هر صفحه», 1 to 500. A request that pages
without a size is refused; a size given to one that does not page is dropped. The shop then asks page after page until
a page gives fewer items than that size, or none, the total «تعداد کل کاربرها» says is reached, or 100 pages were asked.
Past 100 pages a list is more than the shop reads at once — the sync asks for each service on its own —, while a
catalogue fails whole, never taken in part: «پنل بیش از ۱۰۰ صفحه پکیج نشان داد؛ «پکیج‌های هر صفحه» را در دستورها
بزرگ‌تر کنید.» Keep the size within what the panel gives a page: a page shorter than the size is taken for the last.
Without a paging placeholder the request is sent once. A fetch of an answer, and «گرفتن پکیج‌ها از پنل», ask the first
page alone.

## Usernames and passwords

On an account panel — SSH, OpenVPN, Cisco-style, an app's own login — the customer gets a username and password: alone,
with «تحویل سرویس» «نام کاربری و رمز», or beside the subscription link, with «لینک اشتراک و نام کاربری و رمز». A recipe
gives them one way or both:

- **The panel shows them**: «خواندن جواب» › «نام کاربری و رمز» says where they are in «خواندن کاربر»'s answer. A
  username without a path is the shop's own name for the user.
- **The shop makes the password**: with «مقدارها» › «رمز کاربرها», «ساخت کاربر» sends `{{secret}}` — a new random
  secret, the user's password from then on —, and «تغییر لینک» may send a new one, which replaces it. A password the
  panel shows stands over the one the shop sent.

The shop keeps on the service, encrypted, the last it read of them: a read without a password keeps the one kept, and a
create or rotation that sent `{{secret}}` keeps that one. The customer finds them on the service in the bot, the mini
app and a website's own pages, and support on the service in the panels and the bot; they never go into the report
group's posts or the logs ([Services](Services.md)). «تحویل سرویس» with them needs a recipe that gives them: the form
offers them only then, a save without one is refused — «این اتصال نام کاربری و رمز مشتری را نمی‌دهد؛ «تحویل سرویس» را
«لینک اشتراک» یا «کانفیگ» انتخاب کنید.» —, and a server whose recipe no longer gives them does not sell. «تغییر لینک» is
a new password where the rotate request sends `{{secret}}`; the test run's rotation passes when the link, the configs or
the username and password changed ([the full test run](#the-full-test-run)).

**A new link that sends `{{secret}}` needs the password read back.** The shop makes the new password for that one request
and keeps it only once the panel has answered. When the answer never comes — a timeout, a proxy that gave up — the panel
may have set the new password all the same, and the shop has only the old one: the customer is told the change may have
been made, and the password they have no longer works. Where «خواندن کاربر» shows the password, give its place in «نام
کاربری و رمز» › «رمز»: the next read brings the new one. Where the panel never shows it, nothing can: the
customer changes the link once more, which sends another password. The editor notes a recipe that is so.

## Package panels

A reseller's panel may sell the shop **fixed packages** — so much traffic, so many days and devices, at its own
price —, which the shop sells on: «پنل پکیج می‌فروشد» in «درخواست‌ها» ([requests](#requests)). Then:

- **Its packages are the server's inbounds.** «خواندن پکیج‌ها» reads them — at «تست اتصال» and «به‌روزرسانی از پنل», as
  any server's inbounds are read —, and the server's page lists them as «پکیج‌ها», each with its traffic, days, devices
  and price, ticked for sale as inbounds are ([Servers](Servers.md)).
- **A plan sells one package.** Its entry on such a server is exactly one package on sale, and the plan's traffic, days
  and device limit must be the package's, or the plan is refused as it is saved; a package changed on the panel stops
  the plan's sale there until they match again. Many packages of one server may be on sale at once, each on plans of
  its own ([Plans](Plans.md)).
- **A sale buys the package**: «ساخت کاربر» with `{{package}}`, paid from the shop's credit on the panel. The service's
  traffic and end are what the panel then shows.
- **A renewal buys it again**: «تمدید با پکیج», with the package of the plan renewing on the service's server. The panel
  adds it at once or queues it behind the one in use, and the service takes what the panel shows after.
- **Days only as the panel adds them**: extra days and grants of days go by «افزودن روز» where the recipe has it, and
  are not offered where it has not. Extra traffic, extra devices, grants of traffic, a custom-built service, free test
  accounts, moves to or from such a server and imports onto it are never offered there.
- **A purchase is never sent twice.** A create whose answer never came is looked for by its name before anything else;
  a renewal or days added whose answer never came, or came as an error of the panel's own (a 5xx), go to support — «ممکن
  است پکیج روی پنل خریده شده باشد؛ پیش از تلاش دوباره، پنل را بررسی کنید.» —, never sent again. A refusal «خطاها» ›
  «اعتبار کافی نیست» matches says the shop's credit does not cover it ([errors](#errors)).
- **The credit**: with the «اعتبار پنل» request, the 15-minute sync reads what the shop has left on the panel and
  whether the panel blocks its account (a panel in backoff is skipped). The server's page shows it as «اعتبار پنل», with
  when it was read, and a blocked account stops the server's sales — «حساب فروشگاه در پنل مسدود است (صورتحساب
  پرداخت‌نشده).» — until a read says otherwise; a read that fails keeps the last one.

Deleting a service, switching it off and on, «تغییر لینک» (with the request), the sync and the clean-up of ended
services go as on any server.

## What a custom server offers

**A terms panel's is sold whole**: no inbounds to pick, and a plan's entry on it is «کل سرور». **A package panel's sells
its packages** ([package panels](#package-panels)). The rest follows the recipe:

| The shop offers | When the recipe has |
|---|---|
| «تغییر لینک» | The «تغییر لینک» request |
| Plans, free tests, extra traffic and «سرویس دلخواه» with a traffic limit | A terms panel's: a traffic placeholder in «ساخت کاربر», «ویرایش کاربر» and their on-hold forms ([below](#a-traffic-limit-on-the-panel)). A package panel's packages set their own |
| A device limit kept on the panel, and «کاربر اضافه» | A terms panel's: «تعداد کاربر هم‌زمان» read, and `{{ip_limit}}` sent by «ساخت کاربر» and «ویرایش کاربر» — and by their on-hold forms when the recipe has them —, since «کاربر اضافه» goes by an update |
| «تحویل سرویس» with configs, and [the configs inside the link](Servers.md#the-configs-inside-the-link) | «کانفیگ‌ها» read from «خواندن کاربر», or the «خواندن کانفیگ‌ها» request |
| «تحویل سرویس» with the subscription link | «لینک اشتراک» read |
| «تحویل سرویس» with the username and password | «نام کاربری و رمز» read, or «رمز کاربرها» ([usernames and passwords](#usernames-and-passwords)) |
| A term waiting on the panel for the first connection | A terms panel's on-hold requests — without them, an end that far from now |
| Renewals that count the traffic afresh | A terms panel's «صفر کردن مصرف» request |
| Its packages, a plan selling one, renewals that buy it again | «پنل پکیج می‌فروشد» |
| Extra days and grants of days on a package panel | The «افزودن روز» request |
| The credit shown, and no sales while the account is blocked | The «اعتبار پنل» request |
| Switching on and off | Always: through «ویرایش کاربر» without the enable and disable requests, which a package panel's recipe has |
| «پرداخت به ازای مصرف» plans | A terms panel's whose switch really reaches it: both «روشن کردن کاربر» and «خاموش کردن کاربر», or a «ویرایش کاربر» that sends `{{status}}` or `{{enabled}}` ([below](#plans-paid-as-they-are-used)) |
| «توقف سرویس‌ها», [stopping its services](Servers.md#stopping-its-services) | The same switch, on a terms panel |
| The sync reading every user at once | The «لیست کاربرها» request |
| Who is online | «آنلاین بودن» read |

### A traffic limit on the panel

The shop switches no ordinary service off for its traffic itself: the panel has to. So a terms panel's server counts as
holding a traffic limit only when **every request that sets a user's terms sends it** — «ساخت کاربر», «ویرایش کاربر»,
and «ساخت کاربر با شروع از اولین اتصال» and «ویرایش کاربر با شروع از اولین اتصال» when the recipe has them —, each with
`{{traffic_bytes}}`, `{{traffic_kb}}`, `{{traffic_mb}}` or `{{traffic_gb}}`, in its path, a query or header row, or the
body. One request without it is enough to break the limit: a «ساخت کاربر» without it makes a user with none, and a
«ویرایش کاربر» without it leaves the old one, whatever was renewed or added. Such a recipe is no error: it is saved, and
the server carries **only services of unlimited traffic**, as any [server whose panel holds no traffic
limit](Servers.md#a-server-whose-panel-holds-no-traffic-limit) — plans with a limit are not sold on it, and each place
that refuses one says why. The editor's note names the requests that do not send it («این درخواست‌ها سقف حجم را به پنل
نمی‌فرستند: …») and the placeholders to put there. The full test run, which gives its test user 1 GB, then 2 GB, and
reads each back, does not pass while «ساخت کاربر» or «ویرایش کاربر» lacks it: such a server is sold with [«بدون آزمایش
کامل بفروش»](#selling-without-the-full-test). The run does not try the on-hold forms: check those yourself.

Services sold with a limit there before go on as they are; they take no extra traffic, and renew only on a plan of
unlimited traffic. Where it is «ویرایش کاربر» that lacks the placeholder, even that renewal leaves the old limit on the
panel, and the service stops when it is used up: put the placeholder there first. If the panel can limit traffic, put
the placeholder in the requests that lack it and save: the server sells every plan again once [it can
sell](#when-it-can-sell).

### Plans paid as they are used

A «پرداخت به ازای مصرف» plan ([Pay as you go](Pay-As-You-Go.md)) lives by the switch: the shop turns the client off when the
wallet is empty and on again after a top-up, with no limit on the panel to fall back on. So a custom server may carry
such a plan only when its recipe does one of these:

- it has both «روشن کردن کاربر» and «خاموش کردن کاربر»; one of them alone is not enough;
- its «ویرایش کاربر» sends the user's state — `{{status}}` or `{{enabled}}`, in its path, a query or header row, or the
  body. A JSON value that mixes it with a comment, Telegram id or device limit does not count: a switch leaves that
  value out.

Without either, the plan's form refuses the server («پنل این سرور سرویس را آن‌طور که «پرداخت به ازای مصرف» نیاز دارد
خاموش و روشن نمی‌کند؛ …»). And while such services are on the server, a save whose recipe could no longer switch them is
refused, in the panel and in the bot: put the requests back, or delete or move those services first. A package panel's
server never carries one: it sells its packages. The full test run tries the switch both ways, so run it before selling
such a plan.

«توقف سرویس‌ها» ([stopping a server's services](Servers.md#stopping-its-services)) needs the same switch: without it the
server's page says that they cannot be stopped. And while they are stopped, or some are still to be switched on again, a
save whose recipe could no longer switch them is refused: put the requests back, or wait until every service runs again.

## When it can sell

A custom server sells once a full test run passed **for the recipe, «آدرس پنل» and «تحویل سرویس» it is saved with**,
and the save carried that run's pass — or once it was saved, with those same three, to sell without one, its read-only
checks passed ([selling without the full test](#selling-without-the-full-test)). Until then, the servers list and its
page say why ([whether it can sell](Servers.md#whether-it-can-sell)):

- «دستورهای پنل سفارشی کامل نیست؛ در پنل وب، تنظیمات اتصال سرور.» — it has no recipe the shop can take.
- «آزمایش کامل این پنل با دستورها، آدرس پنل و تحویل سرویس فعلی هنوز موفق نشده و فروش بدون آن هم انتخاب نشده؛ در پنل
  وب، تنظیمات اتصال سرور › آزمایش کامل (یا «بدون آزمایش کامل بفروش»).» — no run passed for what it holds now, nor was
  it saved to sell without one.

Any change to the recipe, the address or «تحویل سرویس» — in the panel or in the bot — takes the pass away until a new run
passes and is saved with the server; it takes the choice to sell without one away too, unless the save keeps
«بدون آزمایش کامل بفروش» ticked and its checks pass again. A save sent with a pass of something else is refused: «این آزمایش کامل برای همین
دستورها، آدرس پنل و تحویل سرویس نبود؛ آزمایش کامل را دوباره اجرا کنید یا بدون آن ذخیره کنید.» Its name, credentials,
TLS check, timeout, proxy, «آدرس اشتراک», capacity and the rest change nothing of it.

Then the rules of every server hold: switched on, room left, and — handing over the link — known to serve links. On
this connector that is whether the recipe reads a link, and a save keeps it at once: no «بررسی اتصال» is needed for it.
Handing over the username and password, the recipe must give them («این اتصال نام کاربری و رمز مشتری را نمی‌دهد؛ …»);
and the shop's account on the panel must not be blocked, as the last read of «اعتبار پنل» says («حساب فروشگاه در پنل
مسدود است (صورتحساب پرداخت‌نشده).»).

### Selling without the full test

A full test run makes, changes and deletes a user on the real panel — on a package panel it buys a package and renews it
once. Where you would rather not, tick **«بدون آزمایش کامل بفروش»**, under «اجرای آزمایش کامل» in the editor's
«آزمایش کامل», and save. Ticked, the form warns: «بدون آزمایش کامل، اگر دستورها اشتباهی داشته باشند، در اولین خرید یا
تمدید یک مشتری معلوم می‌شود. پیش از ذخیره، … بررسی می‌شود (چیزی روی پنل ساخته یا خریده نمی‌شود)؛ اگر ناموفق باشد،
ذخیره انجام نمی‌شود.» — and, where the recipe reads the credit, «اگر حساب فروشگاه در پنل مسدود باشد، سرور ذخیره می‌شود
ولی تا پرداخت صورتحساب فروخته نمی‌شود.» A mistake the run would have found shows on a customer's first purchase or
renewal instead. Where a passed full test already sells the server as the form holds it, the box gives way to a note:
«آزمایش کامل با همین دستورها، آدرس پنل و تحویل سرویس موفق بوده و سرور با همان فروخته می‌شود؛ «بدون آزمایش کامل بفروش»
لازم نیست.»

**What the save checks first**, read-only, with the form's credentials — within 60 seconds, the form saying «در حال
بررسی …؛ ممکن است تا یک دقیقه و نیم طول بکشد.» the while:

- **the connection**, as «تست اتصال» does ([adding one](#adding-one));
- **the packages**, on a recipe that sells them: one at least must be read from «خواندن پکیج‌ها»' answer;
- **the credit**, where the recipe reads «اعتبار پنل» — kept as the sync keeps it: a blocked account does not stop the
  save, but the server sells nothing until it is paid ([package panels](#package-panels));
- **a page of users**, where nothing above proves the panel is at «آدرس پنل» — no «تست اتصال» request, no packages
  or credit read, and «خطاها › کاربر پیدا نشد» a status code alone, which a wrong address gives too —: the first page
  of «لیست کاربرها» must answer. A recipe with neither that list nor a «تست اتصال» request is refused: «پیش از فروش
  بدون آزمایش کامل باید معلوم شود که آدرس پنل درست است، اما در «خطاها › کاربر پیدا نشد» فقط کد وضعیت آمده و آدرس
  اشتباه هم همین کد را می‌دهد. …» — give the panel's words for no such user in «خطاها», or add one of those requests.

One failing refuses the save, beside the box, in a server check's words: «تست اتصال پیش از فروش بدون آزمایش کامل
ناموفق بود: …», «خواندن پکیج‌ها پیش از فروش بدون آزمایش کامل ناموفق بود: …», «خواندن اعتبار پنل پیش از فروش بدون
آزمایش کامل ناموفق بود: …» or «خواندن لیست کاربرها پیش از فروش بدون آزمایش کامل ناموفق بود: …»; «پیش از فروش بدون
آزمایش کامل، از جواب «خواندن پکیج‌ها» هیچ پکیجی خوانده نشد؛ … یا پنل الان پکیجی برای فروش ندارد.» for a catalogue that
gave none; and «زمان بررسی تمام شد: …» when the 60 seconds ran out before the panel answered. All passed, the server
sells — «بدون آزمایش کامل فروخته می‌شود.» — and the shop keeps who chose it and when, for the recipe, «آدرس پنل» and
«تحویل سرویس» saved. A new server is then checked as any is, the whole save ending within about 85 seconds.

**What ends it**:

- a save of another recipe, address or «تحویل سرویس» without the box — in the panel or in the bot —: it is gone for
  good, and putting the three back as they were does not bring it back;
- a save with the box unticked;
- a full test run that passes and is saved with the server, whose pass then sells it in its place — and a server a pass
  sells takes no such choice.

**The box in the form** starts ticked while the server sells so and its recipe, «آدرس پنل» and «تحویل سرویس» are as
saved. Change any of the three and it unticks — the change needs your choice again, as a pass needs a new run —: tick
it once more and the save checks the panel again, and sells on what passed. Saved again with the three unchanged, it
checks nothing again — unless the token, username, password, TLS check, timeout or proxy changed, when the checks run
again on them.

**Where it shows**: in the panel's servers list, such a server says «بدون آزمایش کامل» where an unsellable one says
why, and its page over its status: «بدون آزمایش کامل: این سرور بدون آزمایش کامل فروخته می‌شود؛ اگر دستورها اشتباهی داشته
باشند، در اولین خرید یا تمدید یک مشتری معلوم می‌شود. آزمایش کامل موفقی که با سرور ذخیره شود جای آن را می‌گیرد.», with
since when. The bot's «🖥 سرورها» says «ℹ️ …: بدون آزمایش کامل» over its list, and the server's card the same as the
page, with since when ([in the bot](#in-the-bot)).

## The recipe as a file

«ذخیره در فایل» saves the recipe as a JSON file, as it is sent — its parts in the order the server keeps them, a part
not used left out — (`custom-panel.json`, with the server's name in it when the name has English letters); «خواندن از
فایل» reads one into the editor — to keep a recipe, take it to another server or shop, or share one for a panel —, asking
first when the editor holds a recipe («جایگزین کردن»). **The
file never holds a secret**: the token, username and password stay in the form's fields, the recipe holding only
`{{token}}`, `{{username}}` and `{{password}}` in their places. A file that is no JSON, no recipe, or of a version this
shop does not read is refused. What is read is kept once the form is saved, and sells once a test run passes or the
server is saved to sell without one: «برای ماندن، آزمایش کامل را اجرا و فرم را ذخیره کنید.» A recipe is 64 KB at most.
A panel's API description is no recipe file: «ساخت خودکار» reads that
([building the recipe automatically](#building-the-recipe-automatically)).

## In the bot

The bot's «⚙️ مدیریت» › «🖥 سرورها» lists custom servers with the others: a terms panel's sold whole («کل سرور»), a
package panel's with «پکیج‌های فروش» — «🔄 خواندن پکیج‌ها از پنل» reads them again — and «اعتبار پنل». «➕ افزودن سرور»
lists «پنل سفارشی» as «از پنل وب اضافه می‌شود»: its recipe is written and tested in the web panel alone, so a custom
server is added there. Once it is, its «✏️ تنظیمات اتصال» in the bot edit everything but the recipe, which stays as it
is, and its card says so; a changed address or «تحویل سرویس» needs a new run in the web panel — or «بدون آزمایش کامل
بفروش» ticked there —, and a save, before the server sells again. A save of its other settings in the bot keeps a
server's pass, and its choice to sell without one. A server sold without a full test says so over the list («ℹ️ …:
بدون آزمایش کامل») and on its card, with since when ([selling without the full test](#selling-without-the-full-test),
[Managing the shop from the bot](Bot-Management.md#servers-and-agents)).

## Security

- **Requests go to the panel's address alone.** A recipe gives paths, never addresses: a path is joined to «آدرس پنل»,
  and neither it nor a value put into it can name another host or climb out of it. Every request goes through the
  shop's one outgoing client for panels, as every connector's: the server's TLS check, timeout and SOCKS5 proxy, no
  redirect followed, an answer read to 64 MiB at most (less on a host with less memory).
- **No scripting.** A recipe is paths, units and fixed values: no code, no expression the shop runs.
- **Secrets stay secret.** The token, username and password are the form's encrypted fields — never in the recipe or its
  file — and go only to the panel they were given for; a test run and a fetched answer show them, and what a sign-in
  gave — in the sign-in's own step, a refresh token or a session id beside the token too —, as `••••`, and a failure
  quoting the panel's words masks the token, the password and the sign-in held — as written, URL-encoded,
  JSON-escaped, HTML-escaped or in base64 (a `Basic` header echoed back included), and where a panel echoes one as a
  key's name —, as do the checks of «ساخت خودکار». A kept sign-in is
  encrypted too. A
  password the shop makes for a user (`{{secret}}`) is masked as the form's are from the moment it is sent, in every
  request and answer shown and every failure; the usernames and passwords customers get are kept encrypted, and never
  go into the report group's posts or the logs.
- **Building a recipe sends nothing secret to look.** «پیدا کردن در آدرس پنل» asks the host of «آدرس پنل» alone —
  under its path, then at its root — with no token, password or cookie, follows a redirect only to the same scheme,
  host and port (or from http's port 80 to https), reads an answer to 2 MB, and takes a description as data: a file never runs
  anything. The checks of a built recipe send its reads alone (GET, beside the sign-in), only what the description
  names as a read, with the form's credentials, to the form's address or one of the same scheme, host and port
  — and none at all while the sign-in it built is not sure.
- **The owner's alone**: only the owner adds a custom server, builds its recipe from a description, runs its test or
  fetches an answer.

## Limits

- **One request an action.** Each thing the shop does is one request, around the reads that find the user: a panel that
  needs two calls to make a user — one to make it, another to give it traffic — cannot be described.
- **Whole terms, no deltas**: a terms panel is sent a user's whole limit and end with every create and update; a panel
  that only adds traffic or days to what a user has cannot be described as one. Days added by a request of their own
  are a package panel's alone («افزودن روز»).
- **No signed requests**: a request carries the form's token, a sign-in's token or cookies, or HTTP Basic — a panel that
  wants each request signed (an HMAC of its body or its time) cannot be described.
- **A terms panel's is sold whole**: no inbounds, groups or services of the panel to pick from; a package panel offers
  its packages alone.
- **No services added by their link**: a link of a custom server's user claims nothing, and its panel is never asked —
  one out of reach never has the bot say to try again later ([Services added by their link](Service-Claims.md)).
- **No status**: no CPU, RAM, disk or uptime, on its page or in «تست اتصال».
- **JSON answers**: «خواندن کاربر»'s, «لیست کاربرها»', «خواندن پکیج‌ها»', «اعتبار پنل»'s and the sign-in's (or its
  cookies) must be JSON; «خواندن کانفیگ‌ها»' may be text.
- **What the test run does not send**: the on-hold requests, «تست اتصال» and «اعتبار پنل» are no steps of it, and
  «خواندن کانفیگ‌ها» is one only when the server delivers configs from it. After a pass, press «تست اتصال», fetch
  «اعتبار پنل»'s answer in «خواندن جواب» to see the credit read, and where the recipe has on-hold requests, take a free
  test whose hours count from the first connection ([Test accounts](Test-Accounts.md)).
- **Tried on no third-party panel yet**: the connector is checked by its tests and local fake panels — a Marzban-like
  one, and one built from a reseller's published API description —; no account panel or package panel has been tried on
  a live account. «ساخت خودکار» is checked on descriptions written for the tests — a package panel's in YAML, a terms
  panel's in OpenAPI 3.1 and again in Swagger 2.0 —, each recipe it builds passing, its items confirmed, a full test run
  on its fake panel; and it reads the descriptions of fourteen panels the shop has connectors for — six as the panels
  publish them, eight written from the panels' code or API reference —, naming each one's connector. Run the whole round
  on yours — a sale, a renewal, «تغییر لینک», a switch off and on, a delete — before customers buy on it, above all on a
  server sold without a full test.
- **What only a live account on the example's panel tells**: whether the `subscription_link` it shows works in the
  usual VPN apps; what it shows of a user right after a renewal it queued behind the package in use; whether a create
  past the credit is refused with a 403, as a renewal is; and what deleting a user gives back — its description says a
  user's packages, in use and queued, are refunded by the panel's own rules, which it does not spell out (the fake gives
  back the queued ones). Until one has, renew and delete one service of your own before selling ([a package panel
  example](#a-worked-example-a-package-panel)).

## A worked example

A recipe for a panel with a Marzban-like API, shortened from the one the shop's tests use — that one passed a full test
run against a local fake panel. A real Marzban panel belongs on its own connector ([Servers](Servers.md#marzban)):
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

## A worked example: a package panel

The recipe of a reseller's panel that sells fixed packages, as the shop's tests use it: it passes a full test run
against a local fake built from that panel's published API description, and no live account has run it yet
([limits](#limits)). Saved as a file, «خواندن از فایل» takes it as it is. «آدرس پنل» is the reseller API's address
with its path — `/api/v1`, say —, and «توکن API» the seller's token.

```json
{
  "version": 1,
  "auth": { "mode": "token", "token": { "in": "header", "name": "Authorization", "value": "Bearer {{token}}" } },
  "names": { "min": 3, "max": 32, "chars": "a-z0-9_", "lowercase": true },
  "values": { "unlimited_traffic": "zero", "never_expires": "zero", "on": "active", "off": "disabled" },
  "secret": { "length": 8, "chars": "a-z0-9" },
  "requests": {
    "create": {
      "method": "POST",
      "path": "/clients/store",
      "query": [],
      "headers": [],
      "body": { "type": "multipart", "json": "", "form": [["password", "{{secret}}"], ["plan_id", "{{package}}"], ["name", "{{username}}"]] }
    },
    "get": {
      "method": "GET",
      "path": "/clients",
      "query": [["name", "{{username}}"], ["recordPerPage", "100"]],
      "headers": [],
      "body": { "type": "none", "json": "", "form": [] }
    },
    "update": {
      "method": "POST",
      "path": "/clients/update",
      "query": [],
      "headers": [],
      "body": { "type": "json", "json": "{\"id\": \"{{id}}\", \"notes\": \"{{comment}}\"}", "form": [] }
    },
    "delete": {
      "method": "POST",
      "path": "/clients/delete",
      "query": [],
      "headers": [],
      "body": { "type": "json", "json": "{\"id\": \"{{id}}\"}", "form": [] }
    },
    "enable": {
      "method": "POST",
      "path": "/clients/update-is-active",
      "query": [],
      "headers": [],
      "body": { "type": "json", "json": "{\"id\": \"{{id}}\", \"is_active\": true}", "form": [] }
    },
    "disable": {
      "method": "POST",
      "path": "/clients/update-is-active",
      "query": [],
      "headers": [],
      "body": { "type": "json", "json": "{\"id\": \"{{id}}\", \"is_active\": false}", "form": [] }
    },
    "list": {
      "method": "GET",
      "path": "/clients",
      "query": [["page", "{{page}}"], ["recordPerPage", "{{page_size}}"]],
      "headers": [],
      "body": { "type": "none", "json": "", "form": [] }
    },
    "packages": {
      "method": "GET",
      "path": "/clients/get-enabled-plans",
      "query": [],
      "headers": [],
      "body": { "type": "none", "json": "", "form": [] }
    },
    "renew": {
      "method": "POST",
      "path": "/clients/add-plan",
      "query": [],
      "headers": [],
      "body": { "type": "json", "json": "{\"id\": \"{{id}}\", \"plan_id\": \"{{package}}\"}", "form": [] }
    },
    "add_days": {
      "method": "POST",
      "path": "/clients/extend-plan",
      "query": [],
      "headers": [],
      "body": { "type": "json", "json": "{\"id\": \"{{id}}\", \"client_plan_id\": \"{{second_id}}\", \"extend_days\": \"{{add_days}}\"}", "form": [] }
    },
    "balance": {
      "method": "GET",
      "path": "/seller/balance",
      "query": [],
      "headers": [],
      "body": { "type": "none", "json": "", "form": [] }
    }
  },
  "user": {
    "root": "clients.data",
    "many": true,
    "total": "clients.total",
    "name": "name",
    "id": "id",
    "second_id": "active_plan.id",
    "used": { "path": "active_plan.used_traffic", "unit": "gb" },
    "limit": { "path": "active_plan.traffic_amount", "unit": "gb" },
    "expire": { "path": "expire_date", "unit": "iso" },
    "enabled": { "path": "is_active", "on": [true] },
    "ended": { "path": "is_expired", "values": [true] },
    "link": { "path": "subscription_link" },
    "credentials": { "username": "username", "password": "password" }
  },
  "list": { "items": "clients.data", "total": "total_clients", "page_size": 100 },
  "packages": {
    "items": "plans",
    "key": "id",
    "title": "title",
    "traffic": { "path": "traffic_amount", "unit": "gb" },
    "unlimited": ["Unlimited"],
    "days": "full_period_days",
    "devices": "count_of_devices",
    "price": "sell_price"
  },
  "balance": {
    "available": "available_credit",
    "blocked": { "path": "is_blocked_by_unpaid_invoice", "values": [true] }
  },
  "errors": {
    "not_found": { "status": [404] },
    "no_credit": { "status": [403] },
    "message": "message"
  }
}
```

Tab by tab:

1. **«ورود به پنل»** — «توکن API»: the form's token goes with every request as the header `Authorization`, with
   `Bearer {{token}}`.
2. **«نام کاربرها»** — 3 to 32 lowercase letters, digits and `_`: the shop's names for its users, which go to
   the panel's `name`. The username a customer signs in with is the panel's own — it makes one for every user, the
   seller's prefix and random letters.
3. **«مقدارها»** — the switch's words are kept, though no request here sends `{{status}}`; «رمز کاربرها» makes 8
   lowercase letters and digits, within the 5 to 8 characters the panel takes as a password.
4. **«درخواست‌ها»** — «پنل پکیج می‌فروشد» on:
   - «ساخت کاربر» — `POST /clients/store` with a «فرم چندبخشی»: `password` the new `{{secret}}`, `plan_id` the package,
     `{{package}}`, and `name` the shop's name for the user. No traffic, end or devices: the package sets them.
   - «خواندن کاربر» — `GET /clients` with `name` and `recordPerPage` 100: the panel reads no user by its name, so this
     is a search — in part, newest first, 100 at most ([«خواندن جواب»](#reading-the-answers) picks the user out).
   - «ویرایش مشخصات» — `POST /clients/update` with the user's `id` and the shop's note as `notes`; «حذف کاربر» — `POST
     /clients/delete` with the `id`; «روشن کردن کاربر» and «خاموش کردن کاربر» — `POST /clients/update-is-active` with
     `is_active` `true` or `false`. Each holds `{{id}}`, which «خواندن کاربر» reads first.
   - «لیست کاربرها» — `GET /clients` with `page` and `recordPerPage`, 100 users a page ([paging](#paging)).
   - «خواندن پکیج‌ها» — `GET /clients/get-enabled-plans`: the plans the panel lists as enabled for the seller.
   - «تمدید با پکیج» — `POST /clients/add-plan` with the `id` and the `plan_id`: the package bought again. The panel
     starts it at once on a user with no package in use, else queues it behind the one in use, which stays as it is
     until it ends.
   - «افزودن روز» — `POST /clients/extend-plan` with the `id`, the package in use as `client_plan_id`
     (`{{second_id}}`) and `extend_days` (`{{add_days}}`; the panel takes 1 to 100).
   - «اعتبار پنل» — `GET /seller/balance`.
5. **«خواندن جواب»**:
   - «خواندن کاربر» — the users at `clients.data`, a list in which the user is the one whose `name` is the shop's name
     exactly, since the panel matches in part; «تعداد کل در جواب» at `clients.total` says how many match, so a user left
     out of a list cut at 100 is never taken for one gone. Its id at `id`; «شناسه دوم» the package in use,
     `active_plan.id`; its usage and limit at `active_plan.used_traffic` and `active_plan.traffic_amount`, in
     gigabytes; its end at `expire_date`, ISO; switched on while `is_active` is `true`; ended while `is_expired` is
     `true`; its link at `subscription_link`; «نام کاربری و رمز» its `username` and `password`, as the panel shows them.
   - «لیست کاربرها» — the same items at `clients.data`, «تعداد کل کاربرها» at `total_clients`, 100 a page.
   - «پکیج‌ها» — the list at `plans`: each one's key at `id`, its title at `title`, its traffic at `traffic_amount` in
     gigabytes — or the word `Unlimited` —, its whole days at `full_period_days`, its devices at `count_of_devices` and
     its price at `sell_price`, in the panel's own money.
   - «اعتبار پنل» — what is left at `available_credit`; blocked while `is_blocked_by_unpaid_invoice` is `true`.
6. **«خطاها»** — no such user is a 404 alone, as the panel answers an id it does not know (a search that finds no one is
   a list without the name); «اعتبار کافی نیست» is a 403 — the description names it for a package bought again, a
   billing refusal, and no 403 for a create: that a create past the credit is refused the same way is assumed —; the
   panel's own words are at `message`. A 403 to «افزودن روز» — a package queued, unlimited or used
   up — is the panel's own refusal, shown in its words: days buy nothing.
7. **«آزمایش کامل»** — «گرفتن پکیج‌ها از پنل», then a package of limited traffic — the panel adds no days to an
   unlimited one —, and the cost agreed: the run buys it once and renews it once. «ویرایش مشخصات», «افزودن روز» and
   «لیست کاربرها» run; «ورود به پنل», «خواندن کانفیگ‌ها» and «تغییر لینک» are «انجام نشد». Pass, save, and the server
   sells, its customers getting the link, the username and password, or both, as «تحویل سرویس» says.

By its description, a user of this panel whose package ended has none in use: the shop reads it as ended, its limit
as none and its package in use as gone — no days can be added to it then, and a renewal buys the package again.

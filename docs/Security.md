[فارسی](fa/Security.md)

# Security

What to do about a weakness, what the shop does by itself to keep its data, money and customers safe — and, as plainly,
[what it does not defend against](#what-it-does-not-defend-against). What an owner must do is the
[checklist](Running-In-Production.md#checklist) of running in production.

## Reporting a vulnerability

Please do not open a public issue for a weakness that could hurt a shop or its customers. Report it privately through
GitHub's private vulnerability reporting: the repository's **Security** tab › **Report a vulnerability**
([github.com/amir-aghajani/amo-bot/security/advisories/new](https://github.com/amir-aghajani/amo-bot/security/advisories/new)).
Say:

- what it is and where — the panels' API, a panel, a bot, the Store API, the installer, the webhooks, the cron
  address or a payment gateway's callback, the release zip;
- the version (`Application::VERSION`, or the commit);
- how to reproduce it, and what an attacker gains.

The report stays private while it is fixed; the fix goes into a release, and the report is published once shops can
upgrade to it.

## What is in scope

The code of this repository and the release zip built from it. Not in scope: a shop's own host and how it is set up (a
web server that ignores the shipped `.htaccess` files, a `config.php` shared or left writable to everyone), the VPN
panels, Telegram, Google and the other services AmoBot talks to, and social engineering.

## Supported versions

AmoBot is pre-release: fixes land on the main branch and in the next release; there are no older release lines to
patch yet.

### PHP itself

A shop runs only on a PHP release without PHP's known security holes: on each branch it supports, the release that
closed the latest ones, or a later one. The list is `Support\PhpVersion::MINIMUMS`: 8.3.36, 8.4.27 and 8.5.12 since
21 October 2026, when PHP closed two critical holes that let anyone who can reach a site run their own code there
(CVE-2026-109618 and CVE-2026-109619). PHP 8.2 is not on it. On an older release:

- the installer stops;
- the panel's update installs no release, going by the list each release carries in its signed `release.json`;
- a shop already running on one says so in a strip over every page of the owner's panel;
- below 8.3.36, the shop does not start at all.

When PHP announces a security release, the next AmoBot release raises the list
([Releasing](Releasing.md#php-security-releases)).

## How a shop is kept safe

What the code does by itself. [Architecture](Architecture.md#failures-and-hardening) says how, and
[the tests](#the-tests-that-hold-it) at the end name what holds each promise.

### What PHP answers

- PHP answers JSON, the files it keeps as their bytes, and one small page where an online gateway sends a customer's
  browser back. Every answer has a sandboxing Content-Security-Policy, `nosniff`, no framing and no caching (a picture
  the panels show is kept a few minutes, in the viewer's browser alone); the gateway's return page has a policy of its
  own, which loads nothing and runs no script. The panels' and the mini app's pages are static files with a policy from
  the build.
- A failure's details never reach a visitor: they are in the log, under the id every answer carries. `APP_DEBUG` shows
  them only to a request made on the server itself, never through a proxy.
- A JSON body is read to 1 MiB — the owner's «ساخت خودکار» of a custom panel's recipe, which carries a panel's API
  description, to 3 MiB, and decoded only once the request is signed in —, an upload to its own limit.
- Every guard belongs to its route group, so an address spelled another way is the same route behind the same guards.
- A write to the panels' API needs a header a page of another site cannot send. The websites' API takes a bearer token
  and no cookie, and answers CORS for the website's own origins alone.

### The web root

Only `public/` is meant for the web. Where a host cannot point the domain at it and the whole project sits in
`public_html`, the shipped `.htaccess` files keep the rest shut: the root's sends every request into `public/`, refuses
`config.php` with any copy an editor left beside it (`config.php.bak`, `config.php~`, `#config.php#`), the composer
files, version control and every other dot file, even without mod_rewrite; and every other folder — `storage/`,
`vendor/`, `database/` … — refuses everything. **A web server that does not read `.htaccess` applies none of it**: there
the document root must be `public/` ([the web server](Running-In-Production.md#the-web-server) has the check to make).

### Signing in to the panels

- Failed sign-ins are limited per address (an IPv6 network of /64 counts as one) and, for a password, per account, and
  a sign-in fails closed when the limit cannot be counted. A forwarded address is believed only from the proxies in
  `TRUSTED_PROXIES`. What can be guessed — a password, a code — is counted before it is judged, so requests sent at once
  never pass a limit together; what no guess finds — a login link's code, the recovery key — is refused while its
  address must wait, and counted once it failed.
- The owner's password is kept as a bcrypt hash. A new login — changed, or recovered — ends every other session of the
  owner's and lets every Telegram account linked as the owner go. Moving the Bot API's address, where every bot's token
  goes, and linking a Telegram account ask for the current password again, a wrong one counted as a failed sign-in.
- An agent signs in with a link from the main bot, good once. The owner's session and an agent's are apart, each good
  in its own panel alone.
- The session cookie is `HttpOnly`, `SameSite=Lax`, secure over https, and goes only under the app's own path; an idle
  session ends after `SESSION_LIFETIME`. A request lets go of the session as soon as who sent it is known, so a slow
  VPN panel holds up no other request of that browser.
- One browser holds one agent's session, shared by its tabs. An agent's panel names its shop on every request, so a tab
  left open when another agent signed in is refused before anything runs, and says that another agent signed in.
- A fresh upload's installer asks for a key only the host's files hold, and a lost login comes back through a key
  written to the host's files — never through the web alone.

### Signing in on the website

- A customer's ways in — a password, a code, Telegram, Google — share the limits above, with budgets of their own for
  codes, emails and SMS ([limits and lifetimes](Store-API-Sign-In.md#limits-and-lifetimes)). A refusal does not say
  whether an address has an account. A code by email or SMS is counted against its address or number only while one
  waits for it, so a stranger guessing where none was asked for costs its owner nothing. Wrong codes spent stop a
  number's codes being tried, never a new one going; an address gets no new code either until there is room.
- **Nobody chooses the password of an account someone else opens.** A sign-up's code goes to the address whoever asked
  for it, so a stranger may send a sign-up of an address, with a password of their own, while its owner is signing up.
  Once two sign-ups of one address differ in their password, the code opens the account without any password — and
  without a name or an invite code the two did not agree on: the owner of the address is signed in by the code, and
  sets a password then or later. A sign-up by SMS keeps nothing with its code, a new password goes with the reset's own
  code, and an email added to an account is proven by that account alone.
- A session is a random token, kept as its sha256. It ends 30 days after its last use and 180 days after its sign-in
  at the latest. **A password changed ends every other session, and a password reset every one — with them any sign-in
  still waiting at its second step**; so does support's «خروج از همه دستگاه‌ها».
- A change to how an account is signed in to asks for a sign-in of the last 15 minutes and is told on every channel the
  account had before it: a Telegram account taken off hears of it in its own chat, an address at its own mailbox. Giving a service or money to another customer, deleting a service and setting up the mini app's
  fingerprint ask for one too, so a token that leaked does none of it.
- A code by SMS is weaker than Telegram or Google — a SIM swapped, or a number the carrier gave someone else, reads
  it —: an account with two-factor sign-in is asked its second step after it too, and a sign-in by it alone is no strong
  one. Of two accounts holding one number it signs in to one and offers the other as a merge, never merging unasked.

### Accounts that hold a role

An admin of a shop, an agent (one whose agency ended too), an account linked as the owner and an agent's own account in
their bot can all sign in on the website as customers do. One SMS read or one password stolen must not be worth a
shop, so for them:

- **Their ways in change only from a session signed in strongly** — with Telegram, Google or the mini app, or with a
  password or a texted code and its second step —: a Telegram account, a Google account, an email or a number added or
  removed, a password set, two-factor sign-in turned on or off, a merge. What is proven on a weaker session afterwards
  makes it recent, never strong: they sign in anew. Google's word for their address adds no Google account, and the
  code in their mailbox alone resets no password.
- **The role stays with the Telegram account it was given to.** The website never takes that account off nor puts
  another in its place: only the owner's side, a panel or the bot, gives the role to another. A role given (an agency
  approved too) at the very moment that account changes is refused, with a 409, or a 404 when the account was merged
  into another: the admin looks again and decides on the account as it is.
- **They are merged from their own session alone**, never from the other account's; the other's sessions then end.

An account given a role without a Telegram account — a website customer made an admin — has no strong way in unless it has
Google or two-factor sign-in on: take the role back, let them add one, and give it again
([the bot's admins](Customers.md#the-bots-admins)). With Google or two-factor on, such an account may add a Telegram account
from a strong session, and that Telegram account then holds the role in the bot: give a role to an account without Telegram
only when that is what you mean.

### Between shops and between customers

- Every shop of an installation — the main one and each agent's — sees its own rows alone. Another shop's row named in
  an address, a body, a filter or a reorder is answered as one that does not exist, and nothing is written. An agent's
  panel has none of the owner's sections, and reads a panel's failure in a word, never the server's address or the
  owner's login.
- A customer finds only their own: another customer's service, order, payment, ticket, picture, notice or device is the
  same `404` as a number nobody has.
- What belongs to the installation is shared: the servers (each shop sells on them), and the agents' levels, which are
  the owner's.

### The shop's admins on its website

The shop's admins on its website ([the shop's admins](Store-API-Admins.md)) are shut out until the shop lets them in.
They are asked for a strong sign-in (not a password, nor a code by SMS, alone) by default, which a weak session cannot
make of itself ([above](#accounts-that-hold-a-role)), and for a sign-in of the last 12 hours always.

- They get nothing beyond the daily work but what the shop grants, and each grant, like approving a payment, asks for a
  sign-in of the last 15 minutes. Making or changing the customer groups, and putting a customer in a «همکار» group,
  whose members buy at the agents' prices, need the catalogue's grant, as the plans do.
- They never decide about themselves, and never touch an admin's or an agent's account, nor an account linked as the
  owner or the agent's own account in their bot, nor an agent's wallet: they cannot put one in a customer group, nor
  switch a group an admin is in to «همکار»; and two accounts merged never bring a «همکار» group into an admin's or an
  agent's account.
- Every change they ask for is logged with them on the line. The shop's configuration is not on the website.

These guards are each admin's own — two admins can act for each other —, so the role is for people the owner trusts.

### Managing from the bot

The shop's management in its bot's private chat ([Managing the shop from the bot](Bot-Management.md)) is the panels'
own API, handled inside the application: every address of its door is a `404` to a request from the internet, and a
request gets in only with the seat the bot gave it, asked again on every message — the owner's (a linked account, or any
admin of the main bot) or an agent's (the agent, or any admin of their bot, while the agency stands).

- **An admin there has that whole seat, with no grants**, so the role is for people the owner trusts with the shop.
  Taking it away, or a ban, ends it at once.
- **Never about themselves**: no decision about their own account in any shop, no prices of their own, no change of
  their own agency.
- **What stays the owner's alone** ([the list, with why](Bot-Management.md#what-an-admin-may-not-do)): the linked
  Telegram accounts, their ban and their role; the site's address; the main bot's token, username and webhook secret;
  the Bot API's address; the database, email and SMS settings, saved or tested; the panels' session settings; rolling an
  update back; a backup made before 0.11.0. The panel's login changes in the panel alone, and an agent's own account in
  their bot is banned by the agent or the owner alone. The cron address, its token in it, an admin of the main bot may
  read, and its token change: the address starts a scheduled run and opens nothing — but once the token is another, the
  address the host calls no longer works, and nothing scheduled runs until the host's cron job is given the new one.
- **The owner's account is linked** by a link that works once, for ten minutes, from the main bot alone; the shop keeps
  only a hash of its code.
- **A secret typed into the chat** — a token, a password, a card number — is deleted from it once read, and one typed
  into a half-made form waits encrypted until it is saved. Telegram had it all the same: the panel is the better place
  for one.
- Every change asked from the bot is logged with who asked it.

### The report group

The buttons and replies in a report group work for whoever manages the shop from its bot alone, by the Telegram account
that pressed: being in the group is not enough. **Reading is another matter: everyone in the group reads what is
posted** — customers' names and numbers, receipts, a service's link, and once a day the shop's backup, which anyone
there can download. So keep the group to the team ([Report group](Telegram-Group.md)). Never posted there: a service's
username or password, a panel's, bot's or gateway's secret, and the owner's login — nor, in an agent's group, a
server's address or a panel's own words.

### Secrets

- **At rest**, what the shop keeps secret in its database is encrypted (AES-256-GCM) with `APP_KEY`, which is in
  `config.php`: the servers' panel credentials and their SOCKS5 proxies' passwords, the agents' bots' tokens and webhook
  secrets, the payment methods' tokens and keys, the websites' secrets, customers' two-factor secrets, and the usernames
  and passwords their services sign in with. Short codes are kept as keyed hashes, passwords as bcrypt hashes. What
  `config.php` itself holds — the database's password, the main bot's token, the mail and SMS keys — is there as it is:
  whoever reads that file has the shop.
- **Never shown back.** A form shows a kept secret as dots: a token or key of 12 characters or more with its last four
  (a bot's token with its bot's id too), a shorter one and every password with none. A service's username and password
  are shown to its customer and to staff, never in a log, a notice the website keeps, an email or the report group.
- **Kept to the address they were given for.** A panel's secret goes only to that panel's scheme, host and port, through
  the same proxy and with the same TLS check; a proxy's password only to the same proxy; the database's, the mail
  server's, IPPanel's and the main bot's likewise. Any of these changed, the secret must be typed again — for a test too.
- **Masked in what others say.** A panel may write the shop's own secrets back — an error page that prints the request,
  «bad token …», a redirect with the token in it. Before a panel's words are shown, kept, reported or logged, that
  server's token, passwords, two-factor secret and secret path, and the token or cookie of the request, are replaced
  with dots, whether written plainly, URL-encoded, escaped or in base64. A payment gateway that writes back the key it
  was sent is treated alike. The mask has [limits](#what-it-does-not-defend-against).
- **Out of the log.** The app takes secrets out of every line it writes: bot tokens, the secret part of the machine
  addresses (the webhooks, the cron, the payment callbacks), a login written into an address, a key in an address's
  query, and the values of a statement the database refused (a customer's link may be among them). What a console command prints of a failure goes through the same, and an email that did not go is logged with
  its address masked (`s***@example.com`). PHP's own warnings and fatal errors, which PHP itself writes to
  `storage/logs/php-errors.log`, are not cleaned: read that file before you share it.

### Files, backups and updates

- Every file the app writes — `config.php`, the install and recovery keys, the pictures it keeps, the log, the
  sessions — is its owner's alone (`0600`, its folders `0700`) where PHP runs as the account that owns the app. Under a
  server-wide user (Apache's `mod_php`) they are `0644` and `0755`, and the other accounts of the host can read them
  ([file ownership](Running-In-Production.md#file-ownership)).
- **A backup is signed** with a key drawn from `APP_KEY`, over every line: only a file this installation made, unchanged,
  is restored, and a shop's file only in that shop — so an agent with their own shop's file writes into no row of
  another shop's or of the owner's. The owner, and an admin of the main bot, back up and restore the whole installation;
  an agent, and an admin of their bot, their own shop; the website's admins nothing. A restore is all or nothing.
- **A backup is not encrypted** beyond the columns that are: whoever holds the file reads the customers' names, numbers
  and orders. It is kept in `storage/backups/`, which the web never reaches, and leaves the host only by a download or to
  the report group ([Backups](Backups.md)).
- A bot's webhook address is kept in the settings without its secret, so a backup holds none in the clear; one made
  before 0.11.0 does, and a new webhook secret is the way out ([Releases](Releases.md)). A restore brings no old secret
  back.
- **An update is installed only when the key built into the shop signed it.** The manifest's signature vouches for the
  version, the size and the sha256 of the zip; files are fetched over https from GitHub alone, three redirects at most,
  each to GitHub's own hosts. Refused: another key's signature, a manifest of another version, a zip of another size or
  hash, an entry that lands outside the app's own folders, a release that names `config.php` or `storage/`. A refused
  update leaves every file of the shop as it was, and an install that fails takes itself back
  ([Upgrading](Upgrading.md#from-the-panel)).

### Payments

Each gateway's own rules are on [Payment methods](Payment-Methods.md#every-online-gateway); what holds for all:

- **A payment is settled on what the gateway says when the shop asks it**, never on what arrives. Each payment has a
  callback address of its own with a secret in it (kept out of the log), and a call there only makes the shop ask, six
  times a minute at most for one payment. An answer that does not fit — another order, a lower amount, or none where the
  gateway names one — is held for support, never settled; an answer without the gateway's own fields is no answer, and
  is asked again.
- **A webhook is believed only signed**, compared in constant time over the raw body or the sorted notice: Variza's,
  which is its only word, and NOWPayments' and Crypto Pay's, which only name the payment the shop then asks about. One
  that nothing signs (Rialit's) is never believed: it makes the shop ask about an unpaid payment, six times a minute at
  most.
- **Telegram's word that Stars were paid is not believed either**, since an agent, who knows their bot's webhook secret,
  could post one: the shop reads the bot's own list of transactions with its token, and delivers on that alone. What a
  forged word can write in the log is bounded.
- **What a customer's return names is not believed** (BitPay.ir's transaction id, PayStar's tracking code and card): it
  is kept, five at most a payment, and asked about; the answer counts only for that payment's sum and invoice. So is an
  id support types.
- **A transaction's hash proves a transfer, never who made it.** Every transfer to an address is public, so anybody can
  name one. A hash a customer or support gives for a payment straight on a blockchain therefore pays only by the rule
  any transfer pays by: the payment's own exact amount — or its own comment, and no less than it asks —, made after the
  payment was opened, no other payment's, and borne out by the network's authoritative source just then. One that fits
  nobody's payment holds it for support, whose report says that the hash does not show the sender, and which payment
  the same transfer held first.
- **Shops that share a wallet share its record.** An amount is one payment's of all the shops of the installation, and
  a transfer pays one payment of them all, by one conditional update. So that nobody uses up the amounts there are, a
  customer has at most 20 unpaid at one wallet and a shop 3,000, over the two days each is kept; and a key refused,
  blocked or used up stops the method it is of, never the others at the same wallet.
- **Deposits told by a phone or by Rikhtam** are taken only with the shop's own key: ForApp's 32 random bytes, made anew
  from the panel at will, or the Rikhtam gateway's «کلید امنیتی», each kept encrypted. A deposit approves a card payment
  only when exactly one open payment asks its sum, and approves one at most.
- **A picture proves nothing.** The same receipt sent for two payments is said to whoever reviews it, and no review
  window approves it; other pictures are not recognised ([below](#what-it-does-not-defend-against)).
- **Money moves once.** A checkout, a wallet's change, a transfer, a grant, a gift and the like carry a request key, so
  one sent again after a lost answer changes nothing more ([Conventions](Conventions.md#only-once)).
- **"Maybe done" is never read as "not done".** A panel that gave no clear answer is asked what it holds before
  anything is sent again; where it cannot say, the shop stops and says so — a package that may have been bought, a
  link that may have changed, a gift still to be checked — and a person looks before it is tried again. The money is
  neither taken twice nor given back meanwhile.

### Telegram, uploads and outgoing calls

- **The Telegram webhooks** are each bot's own secret address, the secret compared in constant time before anything
  else, a wrong one answered the same whether or not the bot exists. An agent's bot takes 600 updates a minute at most,
  and a chat that floods a bot is left unanswered while it keeps on.
- **Uploads** are judged by their bytes, held to a size, written again with nothing of the sender's file but its pixels
  (where PHP has `gd`), kept outside the web root, and handed back as attachments unless they are pictures the panels
  show. A shop's uploads have [a quota a day](Running-In-Production.md#uploads-and-the-hosts-disk).
- **The tutorials' files** ([Tutorials](Tutorials.md#media)) are served to anyone who has the shop's store key. Their
  pictures are kept without metadata; videos, GIFs and other files are kept byte for byte (a phone's MP4 may carry where
  it was filmed). Pictures and videos are shown inline, every other file is a download, and a script or a web page is
  refused by its content, whatever its name.
- **An address an admin types that the server then calls** — a VPN panel's, the Bot API's, IPPanel's, an exchange-rate
  source's — must be http or https with a host the client can call: no login in it, no `?` or `#`, no second port. No
  redirect of theirs is followed. The database an import reads («انتقال از ربات دیگر») is a host's name or address alone,
  and what answers there is only read. **Link-local addresses are refused** (`169.254.0.0/16`, `fe80::/10`), where a
  cloud host's metadata answers, its keys among it: typed in any form, or led to by a name, whose answer is then never
  read. **Private and local addresses are not refused**, since panels live on them: whoever may add a server or start an
  import can have the shop call an address of its own network. That is the owner and the main bot's admins, never an
  agent.
- **A node of one's own on BNB Smart Chain** is held closer: `https://` alone, no login in it. Its word helps decide
  what was paid at a wallet the shops may share, so it is the main shop's alone: an agent's shop is offered no field
  for it, a save that sends one is refused, and one kept on its method all the same is never asked. The provider's key
  is in the address, so all of it is a secret: encrypted, never shown again, and masked, whole and in its parts, in
  whatever the node or the HTTP client says.
- **An answer is read to a size**: a panel's 64 MiB at most, less where PHP's `memory_limit` leaves less, a gateway's, IPPanel's and a rate source's 1 MiB, GitHub's release
  list 1 MiB, the sign-in providers' keys 256 KiB.
- A server's SOCKS5 proxy carries that panel's requests alone.
- **A «پنل سفارشی»** is held to its panel's address: its recipe gives paths, never addresses, and neither a path nor a
  value put into it can leave that address; it holds no code and no secret, and a test run shows the secrets masked.
  Looking for a panel's API description asks that host alone, with no credential, and the checks of a recipe built from
  one send reads alone ([Custom panel](Custom-Panel.md#security)).

### The Telegram mini app

- A customer is signed in by the launch data Telegram hands the app, checked as Telegram's documentation says: an
  HMAC-SHA256 over its fields under a key made of the bot's token, compared in constant time. It signs in for a day, but
  the session counts as recent only from when Telegram made it, so an old launch changes nothing a recent sign-in
  guards.
- A fingerprint or face proves a way in again through a secret the shop gives one session and Telegram keeps behind the
  device's biometrics: made only on a recent sign-in, kept as its sha256, good for that session alone. The shop never
  sees a fingerprint or a face. It is the mini app's alone: a website would keep the secret beside the bearer token, a
  pair that keeps the session recent for as long as it lasts.
- Under the mini app's store key no other site may call the API (no CORS), and there is no captcha or admin API. The
  website's admin API refuses a session the mini app signed in, for its whole life: the mini app is the customer side
  alone.
- The server holds it to the bot's gates: while the shop asks every customer for their number, or to join its channels,
  an order, a gift code and a service added by its link are refused to one who has not — whatever the app shows. Money
  and services handed to another customer do not ask the gates.
- Its pages load no third-party script (Telegram's own is in the build) and talk to the shop's own address alone. They
  may be framed by Telegram's web client and by the site itself — the panels' «پیش‌نمایش» — and by nobody else.

### Dependencies

The PHP and JavaScript packages are pinned by `composer.lock` and `pnpm-lock.yaml`, and a release is built from those
alone, downloaded anew by the release workflow, which gives the signing key to the one step that signs. A shop's host
installs nothing: the release zip carries every package. No automatic check of the packages' security advisories runs
yet: one that matters is a reason for a release, as PHP's are.

## What it does not defend against

Known limits, so nobody counts on more:

- **Whoever has the host's files has the shop**: `config.php` holds the key to everything encrypted. On a host whose PHP
  runs as one user for every account, that is every other account.
- **An admin of the main bot is nearly the owner**, and two admins can do for each other what neither may do for
  themselves.
- **A forged or re-saved receipt.** The shop knows the same picture sent twice: the same Telegram file, or an upload with
  the same content. A copy cropped or saved again, or one sent once in the bot and once on the website, is another
  picture to it. Look for the money in the bank, not at the picture.
- **One person with two Telegram accounts** is two customers: a free test, a first-purchase price and an invite count for
  each. Asking for a phone number makes it harder, no more ([Test accounts](Test-Accounts.md)).
- **One panel under two addresses** — its name and its IP, http and https — is two panels to the shop, which then cannot
  tell that a client sold through one is the other's too
  ([one panel as two servers](Servers.md#one-panel-as-two-servers)).
- **A leaked subscription link.** Whoever has it uses the service, until its customer takes «تغییر لینک».
- **Who sent a coin.** The network shows a transfer and no name. A payment held for a transfer that is nobody's is
  support's to judge, and a hash alone is no evidence that its bearer sent it.
- **One wallet address in two installations.** Each keeps its own record of the amounts asked and the transfers spent,
  so one transfer could be accepted in both. An address belongs in one installation, its agents' shops included.
- **The mask on a panel's or a gateway's words** does not look for a panel's secret under four characters or a gateway's
  under eight, and does not find one the other side shortened or broke across lines. Words kept by a version before
  0.13.0 — an order's diagnosis, a move's or a gift's failure, a line of the log — stay as they were written; only the
  servers' last errors are cleared by the update.
- **An address on the shop's own network**, typed by someone who may add servers or start an import
  ([above](#telegram-uploads-and-outgoing-calls)).
- **Someone set on keeping you out.** The limits on tries are counted per account too, so whoever knows the owner's
  username and guesses from five addresses or more keeps the panel's sign-in shut for as long as they go on: the right
  password waits with the wrong ones. A session already open goes on, the bot's management too, and the recovery key,
  read in the host's files, sets a new login all the same — with another username, the guesser starts from nothing. On
  the website likewise: a customer's password sign-in, and the codes of an address or a number a stranger keeps asking
  codes for; Telegram and Google are not held up.
- **A flood of requests.** The limits protect sign-ins, money, uploads and the panels, not the host: that is the host's,
  or a CDN's in front of it.

## The tests that hold it

For a contributor: a change that breaks one of these promises fails here. All are under `tests/`
([Testing](Testing.md)).

| Promise | Held by |
|---|---|
| Every route behind its guards | `Feature/RouteGuardsTest`, `Feature/BotAdmin/BotAdminDoorTest`, `Feature/Store/MiniAppDoorTest` |
| One shop's rows, one customer's rows | `Feature/AnotherShopsRowsTest`, `Feature/Store/CustomersWallTest`, `Feature/Security/GroupButtonsAcrossShopsTest` |
| Headers, bodies, failures, CSRF | `Feature/SecurityHeadersTest`, `Feature/Security/RequestBodyLimitTest`, `ErrorDetailsTest` and `WritesFromElsewhereTest` beside it |
| The web root | `Unit/Http/WebRootTest` (it reads the rules as text; no test runs a web server) |
| Sign-in limits | `Feature/Security/PasswordTriesTest` and `SignInThrottleAddressesTest`, `Feature/Store/SecondStepBudgetTest`, `EmailedCodesBudgetTest`, `PhoneSignInTest` |
| Sign-up (nobody chooses another's password), second step, sessions | `Feature/Store/EmailSignUpTest`, `TwoFactorTest`, `CustomerSessionsTest`, `RecentSignInTest`; `Feature/SessionTest`, `Feature/AdminCredentialsApiTest`, `Feature/AgentPanelTest` |
| A changed way in told on every channel | `Feature/Store/AccountNoticesTest` |
| Accounts that hold a role: who can become a manager, a strong sign-in | `Feature/Security/StaffAccountWaysInTest`, `Feature/Store/StaffApiTest` |
| The mini app's launch data | `Unit/Accounts/LaunchDataTest`, `Feature/Store/MiniAppSignInTest`, `MiniAppReauthenticationTest` |
| The Telegram webhooks | `Feature/TelegramWebhookTest`, `Feature/Security/BotFloodTest` |
| Files the app writes are its owner's alone | `Unit/Core/FilesTest` |
| Admins: grants and what is the owner's | `Feature/StaffGrantsTest`, `Feature/Store/StaffGrantDoorsTest`, `Feature/BotAdmin/OwnerOnlyConfigTest`, `DangerousButtonsTest`, `Feature/CustomerCards/CardGuardTest` |
| Secrets masked, redacted, never echoed | `Unit/Providers/PanelSecretsTest`, `Feature/GatewayAnswersLostTest`, `Unit/Logging/RedactTest`, `Feature/CommandSecretsTest`, `Feature/BotAdmin/TypedSecretsTest`, `Feature/Security/OwnerLoginHiddenFromAgentsTest` |
| The report group: who may press, what is not posted | `Feature/CustomerCards/CardGuardTest`, `Feature/Security/GroupButtonsAcrossShopsTest`, `Feature/Security/ReportsKeepSecretsTest` (every report there is) |
| Typed addresses, redirects, kept secrets | `Feature/Security/TypedAddressesTest`, `DatabaseSecretAddressTest`, `Unit/Http/OriginTest`, `LinkLocalTest`, `AnswerCapTest`, `Unit/Imports/Sources/DatabaseStagingTest` |
| Backups and updates | `Feature/Backups/BackupsTest`, `Feature/Updates/UpdateApiTest`, `OneShopWorkAtATimeTest` |
| Gateways' and networks' words | `Feature/GatewayAnswersLostTest`, `Feature/OnlinePaymentsTest`, and each gateway's own `…PaymentsTest` (Telegram's of Stars: `Feature/StarsPaymentsTest`) |
| A coin's transfer: whose it is, once, and what a hash may do | `Feature/ChainGatewayTest`, `Feature/ChainBookTest`, `Feature/BscOwnNodeTest`, and each network's own `…ChainPaymentsTest` |
| Done once | `Feature/RequestsDoneOnceTest`, `Feature/PanelWritesOnceTest`, `Feature/LostAnswersTest`, `Feature/Store/StoreTwoAtOnceTest` |
| Uploads | `Feature/CustomerPicturesTest`, `Feature/SameReceiptPictureTest`, `Feature/Tutorials/TutorialMediaApiTest` |

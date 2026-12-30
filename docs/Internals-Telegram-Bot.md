[فارسی](fa/Internals-Telegram-Bot.md)

# Internals: Telegram bot

How the bot serves its customers and its admins: the dispatcher and its routes, the conversation state, the handlers
and their shared screens, the texts and keyboards the admin rewords, the gates, the report group, broadcasts and the
shop's management in the private chat. What an owner and a customer see of it is in the [Bot guide](Bot-Guide.md),
[Bot settings](Bot-Settings.md), [Bot texts and keyboards](Bot-Texts-And-Keyboards.md), [Report group](Telegram-Group.md),
[Broadcasts](Broadcasts.md) and [Managing the shop from the bot](Bot-Management.md).

Everything lives in `app/Modules/Telegram`, the routes in `routes/bot.php`.

| Folder | Holds |
|---|---|
| `Update/` | `Dispatcher` (the router), `Update` (a raw update, read), `PaymentHandler` (what a payment's route implements), `CallbackData`, `ReceivedUpdates`, `AgentWebhookBudget` |
| `Session/`, `Context.php` | A chat's conversation state, and what a handler gets for one update |
| `Handlers/` | One handler per feature, and the shared pieces: `CheckoutScreen`, `Checkouts`, `CustomerServices`, `TypedAmounts`, `TypedRecipients` |
| `Keyboard/` | The admin's main menu (`MainMenu`, `KeyboardLayout(s)`), the shared `Buttons`, the keyboard builders |
| `Texts/` | `BotText` and `TextCatalog` (every reworded text), `BotTexts` (the admin's wording, rendered), `TelegramHtml`, `WebText` |
| `Gates/`, `Channels/` | The checks before any handler: master switch, phone, required channels |
| `Reports/` | The admins' report group: queueing (`ShopReports`), sending (`ReportSender`), the group's buttons and replies |
| `Broadcasts/` | `/broadcast` runs: audiences, the paced sender, the panel's view |
| `Api/` | `BotApi`, `Refusal` (the one reading of Telegram's errors), `Limits`, `Pacer`, `BotToken` |
| `Polling/`, `Controllers/`, `Services/` | `bot:poll`'s loop, the webhook endpoint, webhook and identity management |
| `Notifications/`, `Qr/`, `Emoji/` | `ServiceCard` (a service as a QR card or text, its configs as messages), the QR picture, premium emoji |
| `Contracts/` | What the bot asks of another module through an interface of its own: `MiniAppAddress`, the shop's mini app's address |
| `Admin/` | The shop's management in the private chat ([below](#the-shops-management)) |

Open first: `routes/bot.php`, `Update/Dispatcher.php`, `Context.php`, `Handlers/CheckoutScreen.php`,
`Texts/BotTexts.php` and `Reports/ShopReports.php`.

## The rules to keep

1. **An update is served at most once**, even if its serving died: a second purchase is worse than a lost tap.
2. **A handler only renders.** Rules live in the services it calls, which the website calls too.
3. **A button may be pressed at any time**: twice, days later, after its subject changed. What costs something claims its
   step first, and what was shown is compared with what is ([the last step](#a-last-step-that-must-run-once)).
4. **Nothing is ordered until a way to pay is picked**, and nothing the customer did not see is taken from their wallet.
5. **Everything a customer reads is a `BotText`**, rendered by `BotTexts`, which alone escapes what goes into it.
6. **A handler never sleeps**: under `bot:poll` every other chat would wait.
7. **A report stands or falls with what it reports**: it is a row in the caller's transaction, sent later.
8. **The management has no rules of its own**: every read and write goes through the panels' API.

## How an update is served

An update arrives by webhook (`Controllers\WebhookController`) or by `bot:poll` (`Polling\Poller`). Either way it is
served in its bot's shop (`CurrentBot::run()`), then the reports that bot's group has queued are sent
(`ReportSender::flush()`).

`Dispatcher::dispatch()` first sets aside what is about a payment made in Telegram
([below](#a-payment-made-in-telegram)), then:

1. **Sorts it by chat.** A group's update goes to the group routes (`groupCallback`, `groupCommand`, `group`) after
   steps 2 and 3: no user, no session, no gates. Customers are served in private chats only, and a private chat whose
   id is not its sender's is ignored (an agent's webhook can be posted anything).
2. **Claims the update** (`ReceivedUpdates::claim()`): its id is recorded before anything is served, so a copy Telegram
   sends again is ignored.
3. **Ignores a flooding chat** — more than 20 updates in 10 seconds. In a report group only what is meant for the bot
   counts (`Update::isForBot()`), so the group's own talk never holds back an admin's press; nor does an update Telegram
   held back while the bot was away.
4. **Resolves the customer** (`UserResolver`), refuses a banned one, runs the [gates](#keyboards-and-gates), then the
   first route that matches: a command, a reply-keyboard label, a contact card, a callback prefix (longest wins), the
   conversation state (longest prefix), a text pattern (a link to a service: after the state, so a link written in a
   ticket stays the ticket's), else the fallback (the menu).

**A route marked navigation clears the flow the chat was in**, so what the customer types next is never taken as an old
step's answer, even when the handler fails. Navigation is commands, labels, the text pattern, the fallback, and a button
that opens a screen of its own and reads nothing of the chat's step. A button on a step's own screen is not; a handler
whose buttons are of both kinds leaves the step itself for its other screens (`ChatSession::leave()`). An
**admin-only** route answers anyone else nothing at all. A step marked **captures** takes any message as its answer, a
reply keyboard's label too; only a command leaves it.

**The style of a price** is set around the handler: a customer's runs in the shop's message style
(`Dispatcher::asCustomer()`), so a refusal worded deep in a service says its amount as the bot does; one that is
`ForAdmins` runs in full Toman ([how a price is shown](Internals-Commerce.md#how-a-price-is-shown)).

**Telegram takes one answer per tap**: `Context::answer()` sends only the first, and the dispatcher stops the spinner of
a tap nobody answered. A popup only shows for a tap, so a refusal that may answer something typed as well goes through
`Context::alert()`. `answer()` returns whether the popup was taken: Telegram takes none for a tap too old, so what a
payment's check found, whose gateway may answer late, is then sent as a message (`OnlinePaymentHandler::say()`). A
handler that throws is logged and the customer told.

### A payment made in Telegram

Telegram Stars are paid in the bot itself, and Telegram says two things of such a payment: a question before it moves the
Stars (`pre_checkout_query`), and its word that they moved (a message with `successful_payment`). `Update::isPayment()`
tells either, and `Dispatcher::servePayment()` hands it to the one payment route — `$bot->payment(StarsHandler::class)` in
`routes/bot.php`, an `Update\PaymentHandler` — **before the chat is looked for**, since the question names none:

- **No user, session, gate, ban or flood limit applies**: the payer may be nobody the shop knows, and money waits on the
  answer or has moved. The chat's step stays as it is, and nothing is sent to it: the customer hears of the order as of
  any other paid online.
- **It is served once** (`ReceivedUpdates::claim()`), with one exception: a question whose claim fails is logged and
  answered all the same.

`Handlers\StarsHandler` answers the question, always, and in time: Telegram drops a payment ten seconds after it asked.

- `StarsPayments::refusal()` judges it from the database and a file of the shop's alone
  ([who may pay](Internals-Commerce.md#a-payment-in-telegram-stars)); null is a yes, and anything thrown is a no in
  `StarsHandler::TROUBLE`'s words.
- `BotApi::answerPreCheckoutQuery()` is one request of `PRE_CHECKOUT_TIMEOUT` (4 seconds) at most: told to wait by flood
  control, it does not.
- A yes Telegram certainly did not take (a 400, or `TelegramApiException::didNothing()`) gives the payer's turn back
  (`giveBack()`); one that may have arrived keeps it.
- `bot:poll` answers a batch's questions before its other updates (`Poller`), the offset still passing each in its place.

The word that the Stars moved goes to `StarsPayments::paid()`, which believes nothing of it: an agent knows their
webhook's secret and may post one. What such a sender can put in the log goes through `Drivers\Stars\StarsLog`: ten lines
of a kind a bot in ten minutes, then one that says the rest are not written.

`/paysupport`, which Telegram asks of every bot that sells for Stars, opens «پشتیبانی» (`TicketHandler::PAY_SUPPORT`).

`/terms`, which it asks of them too, answers «شرایط فروشگاه» (`TermsHandler`, `BotText::Terms`), each shop's own to
word. Both are commands like any other, answered in every shop whatever it is paid with, after the gates. That paying
in Stars accepts those terms is the code's to say, not a wording an admin could empty: one sentence,
`StarsGateway::TERMS`, in the invoice Telegram shows, last on the bot's page of the payment (`CheckoutScreen::link()`)
and beside the mini app's button.

### Conversation state

`Session\ChatSession` holds the step a chat is at (`state`, e.g. `topup.amount`, `receipt:12`) and that step's scratch.
`enter()` moves to a step, `clear()` leaves the flow. Keys starting with `_` are the chat's own facts — a kept discount
code, a `/start` link a gate held back — and survive every flow. The dispatcher saves the session once, after the update.

### A last step that must run once

A step that costs something — a wallet payment, a link changed, a service handed on, money sent, a broadcast — waits on a
state that names what it confirms (`transfer.{id}.{recipient}`, `wsend.{recipient}.{amount}`, `wheel.spin.{cost}`) and is claimed before
anything is done (`ChatSession::claim()`, one conditional update): of two taps at the same moment only one acts, and a tap
after the chat moved on does nothing.

### Telling what was done

Done never reads as a failure: a customer told «try again» after an order was paid pays twice. So the message of what was
done goes through `OwedMessages::tell()`, after the act, and a message Telegram does not take is not the act's failure.
One that certainly did not go is *owed*: kept in the chat's own facts (`ChatSession::OWED`, written by `OwedMessages` alone,
under a lock on the chat's row) as what it is about, never its link or password, and sent once — by `ResumeDeliveriesTask`
when Telegram allows (its `retry_after`, a minute without one, for a day at most), or after the customer's next message
when they had blocked the bot. One Telegram refuses as it is is followed by a short line; one that may have arrived is
never sent again. `CustomerNotifier` owes a paid order's notice the same way when no channel took it.

Nothing else that breaks after the act reads as a failure either. `tell()` logs what goes wrong in making, sending or
keeping the message and says the short line. A handler calls `Context::done()` as soon as its act returns: from there on
the dispatcher tells whatever escapes (the words, the chat's row saved) as done, never as «try again». A wallet payment
whose delivery broke on a bug is told as any paid order: with support, or still on its way.

### Callback data

`Update\CallbackData` is the one format: a prefix and `:`-separated arguments, 64 bytes at most (`plan:12:srv:3`).
Every prefix is a constant on its handler, with static builders; handlers read arguments with
`$ctx->update->callbackArgs(PREFIX)` and never build or split the string by hand.

- An enum's case goes in as its place among the cases (`CallbackData::place()`, `caseAt()`): **a new case is only ever
  added at the end**.
- **A format once released keeps being read**: buttons stay in the chat for good. One the handler no longer draws is
  answered through `Context::notUnderstood()`.
- A «بله» whose subject its ids do not say whole ends in `mark()`, a short hash of it, held to it when tapped
  (`isAbout()`).

## Every bot is its own shop

The main bot and every agent's bot run on one code base. `CurrentBot` says whose shop the code is in; `BotApi` speaks
with that bot's token, and the settings, texts, keyboards, sessions and report group are per bot. An agent's webhook
secret is readable by the agent with their own token, so `AgentWebhookBudget` rate-limits what arrives there. An agent's
bot has no agency of its own: no «نمایندگی» button (`MainMenu::absent()`), no agency texts or report topic. See
[Internals: services](Internals-Services.md#shops-the-bots-module) for `CurrentBot`.

## Handlers and their shared screens

A handler is one feature (`PurchaseHandler`, `RenewalHandler`, `TopUpHandler`, `TicketHandler`…); its class comment lists
its callbacks and states. A screen is drawn in place of the tapped message (`Context::edit()`); the end of a flow arrives
as a fresh message (`Context::replace()`), like the notification it is.

The pieces several of them share, before you write one again:

| Piece | What it is for |
|---|---|
| `MainMenu` | The menu, as a reply keyboard or inline: `show()` sends a text with it, `screen()` draws a screen it opens. Buttons switched off with their program are hidden but stay on the admin's layout |
| `CheckoutScreen` | The one checkout of every purchase ([below](#the-checkout)) |
| `Checkouts` | A checkout drawn again from its callback data (`RedrawableCheckout`), for the steps under it: a discount code, a name, a gift picked |
| `TypedAmounts` | A number typed at a step that awaits one, in its own unit; Toman in the unit the bot's messages show it |
| `TypedRecipients` | The recipient of a service or money, by numeric Telegram id |
| `CustomerServices` | Which service a customer's button may open: their own, not gone from its panel. An order refused because the service is no longer theirs is said in place of the screen (`movedOn()`) |
| `ServiceCard` | A service sent to its customer ([below](#delivering-a-service)) |
| `Buttons` | The shared rows: `confirm()` («انصراف» and a red «تایید»), a list's pages, an agent's renewal request |

**Pictures.** A receipt or a ticket's picture is a photo or a file judged by its bytes. Telegram sends an album one picture
at a time, each an update of its own, and `Context::album()` names the album a message came in: a message takes the first
picture, and the album's others pass unanswered.

**A ticket is like a chat**: after a message the chat stays on it until the customer goes elsewhere, `REPLY_SECONDS` pass,
or a notice of another ticket arrives. A chat's messages in a ticket take turns, by a lock file: of an album's pictures a
webhook delivers together, the second waits, then joins the ticket the first opened.

**Adding a screen**: a handler with its prefix constant and builders, its line in `routes/bot.php` (with
`navigation: true` when it should leave the flow), its texts as `BotText` cases, and a feature test on `BotTestCase`.

### The checkout

`CheckoutScreen::show()` draws what is bought with a button per way to pay; `buy()` runs the shop's checkout
(`Payments\Services\Checkout`, the website's too) and renders the outcome.

- **While a checkout is on screen the chat's state is `checkout.{amount}.{checkout}`**: the amount it showed and its own
  callback data. The wallet, and a free order, claim that state and pay only that checkout at that amount: one priced
  otherwise since, or a tap on an older checkout's message, is drawn again first. A card or an online gateway needs no
  such guard: the amount is shown before anything is paid.
- **What the customer chose under it** — a discount code, the service's name, a gift — is kept in the session for that
  checkout alone (`keep()`) and judged again as it is paid (`pay()`). «پرداخت دوباره» starts from what its order was made
  with.
- **The gifts it promised are held as its amount is** ([what is promised](Internals-Commerce.md#what-an-order-is-promised)):
  every pay button carries what its screen showed (`giftsArg()`); another promise or pick by then is a
  `GiftsChangedException`, nothing ordered, the checkout drawn again. The plans list marks a plan only when every server it
  can be picked on brings the customer a gift.
- **An online gateway's outcome** is its page: the exact sum, until when, «💳 پرداخت» and «🔄 بررسی پرداخت»
  (`OnlinePaymentHandler`, through `OnlinePayments::check()`). A gateway the shop could not ask is never reported as "not
  paid": a payment held for support, a gateway out of reach, one opened under a merchant code or key changed since, and one
  with nothing to ask with each have words of their own. A payment in Stars has the same page: its «💳 پرداخت» is the link
  that opens Telegram's payment sheet. Where the gateway is asked with what the customer's return names
  (`GatewayRegistry::namedByReturn()`), the page says that they are to come back once they paid (`PayOnlineReturn`).
- **An online payment with money in** (`OnlinePayments::hasMoneyIn()`) is never drawn as one to pay. Its page shown
  again is `reviewing()`: that the payment is under review (`PayOnlineReviewing`), or — a gateway asked with the
  customer's return, none kept yet — to come back from its page (`PayOnlineReviewingReturn`); «💳 پرداخت» stays under it only
  where the gateway takes a sum in parts and its page is open, for the rest (`PayOnlineRest`,
  `OnlinePayments::takesRest()`); there the check answers `PayOnlineReviewingRest`. Where the checkout refuses a page instead
  ([when](Internals-Commerce.md#an-online-payment)), the bot has words of its own for `PaymentConfirmingException`:
  `PayOnlineConfirming`; `PayCoinConfirming`, or `PayCoinShortOver` with support's button when what came is less than
  the sum and the page's time is over; and `PayOnlineCredentialMoved` with the way to support.
- **A coin sent straight to the shop's wallet** has no gateway's page: `coin()` draws it whole (`PayCoin`) — the coin
  and its network, the exact amount, the address and the comment where there is one, each with a button that copies it,
  all of them the payment's own (`DTO\CoinTransfer`), never the rounder sum its order comes to. Under it are the shop's
  page with the address's QR code (`PayCoinPage`), «🔄 بررسی پرداخت», in words of the network, and «🔎 ثبت هش تراکنش»
  ([below](#a-transactions-hash)). Nothing is awaited in the chat until that is tapped. A transfer of less than the sum
  brings the same page back while it is open (`OnlinePayments::sendsWhole()`), `PayCoinShort` above it and support's
  button below.
- **A way to pay in another currency** gets a line under the text, what it would ask for the price shown
  (`PaymentMethods::wouldAsk()`); an online payment's page says what its own columns keep, never worked out again. What is
  priced in a currency with no usable rate is refused in `CurrencyUnavailableException`'s words wherever it would be sold
  ([Internals: commerce](Internals-Commerce.md#prices-in-another-currency)).

### A transaction's hash

`TransactionHashHandler` takes the hash of a transfer the customer made on a blockchain, for a payment the shop did not
find by itself. `txhash:{payment}` is both the button's callback and the state that awaits what is typed: a hash, or an
explorer's link with one in it. The rule is `Payments\Services\CoinTransfers`', the Store API's too: `takesHash()` for
whether the field is offered — also under a page that closed, and an order that did —, `name()` for what is given,
which believes nothing typed.

- **What came of it is a message**: paid (the notice of what it brought comes on its own), found and not final, not found
  yet, no longer open, or held for support. While the whole sum is still to be sent (`sendsWhole()`) it is
  `PayCoinHashShort`, whichever transfer the hash names, or `PayCoinHashShortKept` with the network silent (the check's
  popup is `PayCoinShortUnread` then): only one who sent the whole sum is told not to send it again. That time over, it
  is `PayCoinShortOver`. Not found, or the network silent, the shop
  [asks on for a day](Drivers.md#what-the-customers-return-names) and tells what it finds; both messages have support's
  button, for a day that brings nothing.
- **What is no hash, or one too many**, is refused with why and another is awaited; a hash taken ends the step — that
  step alone (`ChatSession::claim()`), never one the customer began while the network was asked.
- The payment's own message stays above, its address to be read again, and a chat that leaves the step loses nothing.

### A renewal's checkout

`RenewalHandler` draws «♻️ تمدید سرویس» from `CustomerRenewal::preview()`, the website's too
([Internals: services](Internals-Services.md#the-renewals-doors)). Its pay button is
`renew:{s}:{f}:{pay}:{plan}:{method}:{seen}[:{gifts}]`, a built package's `custom:r:…` (`CustomServiceHandler`, which hands
the checkout back to `RenewalHandler::checkout()` and `pay()`), so it renews by what its checkout showed.

- **What it replaces is said by code, never by a variable.** Under whatever `RenewCheckout`'s wording says, `checkout()`
  appends `BotText::RenewalReplaces` whenever the preview's `replaces` is not empty: a wording that leaves a variable out
  never hides it.
- **`{seen}` is the fingerprint of the renewals its checkout showed replaced** (`-` for nothing). `pay()` compares it as the
  order is opened, after the wallet's claim: another one by then is `RenewalChangedException` — nothing ordered, the
  checkout drawn again.
- **A renewal that went to the wallet** — another came ahead of it — is told apart from any other cancelled order
  (`toWallet()`) and worded by what paid it: `RenewalToWallet`, `RenewalToWalletCredited`, `RenewalToWalletFree`.

## Texts

Everything a customer reads is a `Texts\BotText` the admin may reword. **The enum's values are stored** (settings
`bot.text.<value>`): never rename one. `TextCatalog` describes each — group, kind, title, default wording, variables —
through the kind helpers (`message()`, `caption()`, `popup()`, `button()`, `part()`). A variable means the same
everywhere, and `required` ones cannot be removed (a delivery without its link). The generated
[Bot texts reference](Bot-Texts-Reference.md) is built from it. `Messages` keeps what the admin does not reword: units,
default labels, the admins' own words. `WebText` turns a text into plain text or safe HTML for the website and emails.

`BotTexts` renders them: `get()` (no variables), `render()` (exactly the declared variables — a mismatch is a
`LogicException`), and `part()` for a piece another text takes in.

- **Escaping happens there alone**: a value is plain text, escaped into an HTML text and left as it is in a popup or a
  button; a part is an `Html` and goes in as it is.
- **A wording is checked before it is stored** (`BotTexts::problem()`), because a text Telegram refuses would leave the
  customer with nothing. One equal to the default is not stored, so an improved default still reaches every shop; one that
  would show nothing is read as the default.
- **An amount** is filled in by the handler in the display of where it shows; a sum to pay to the digit is full Toman
  (`TextCatalog::EXACT_AMOUNTS`), and money about to move has the full Toman beside it (`MOVED_AMOUNTS`). An amount in
  another currency is `Texts\ForeignAmount`'s: Latin digits and the currency's unit (`Currency::unit()`: «5.00 USD»,
  «250 Stars»), never the shop's display.
- **Lengths are counted as Telegram counts them**: UTF-16 units of what is shown (`Api\Limits`,
  `TelegramHtml::visibleLength()`).

**Adding a text**: a `BotText` case, its spec in `TextCatalog` (`TextCatalogTest` checks every default is savable), the
call through `BotTexts` with exactly its variables (`TextCallersTest` holds every call to them), then
`php scripts/docs.php`.

### Direction marks

Right to left, «#12» after Persian words reads «12#», and «@sara» «sara@». `TextCatalogTest` and `BotCustomTextsTest` hold
every default to these rules:

- **A number, a command or a handle after Persian words has a left-to-right mark (U+200E) before it** — never at the start
  of a line, which takes the direction of its first letter. The defaults write it (`TextCatalog::LRM`);
  `BotTexts::marked()` puts it before a filled-in value; words composed in code (`ShopReports`, refusals that name an
  order) write it themselves, as `"\u{200E}"`, never the invisible character (`DirectionMarksTest`).
- **A line that starts with a flag starts with a right-to-left mark** (`TextCatalog::RLM`): a flag's letters are left to
  right.
- **A name of the shop's with Latin letters** (a `PremiumText`: a plan, a category, a location) goes into an isolate as it
  is filled in (`PremiumText::inLine()`): bare, «Atom — ۱۵ گیگابایت» is laid out left to right.
- **Never two marks side by side**: Telegram turns all but the last into a zero-width non-joiner, and drops the embeddings
  (U+202A–U+202E). The suite's fake Telegram fails any test whose sent text holds either (`FakeTelegram::MANGLED`).

### Telegram's HTML

`TelegramHtml` reads a wording as Telegram's own parser does. `problem()` is the first thing Telegram would not take, in
the admin's words — and what it would silently drop or show as typed: formatting inside `<code>`, a link in a link, an
entity it does not read (only `&lt;`, `&gt;`, `&amp;`, `&quot;` and numeric ones). `visible()` is what the customer sees.
The tags beyond formatting are a premium emoji (`<tg-emoji emoji-id="…">😀</tg-emoji>`) and a date
(`<tg-time unix="…" format="…">…</tg-time>`), whose words inside are required: they are what a reader sees where it cannot
be shown. The panel's own check (`lib/bot-texts/wording-problem.ts`) mirrors these rules and is held to the server's
cases: change both.

### Premium emoji

Premium emoji go only while the bot's owner has Telegram Premium, which no call tells: `BotApi` finds it out from what
Telegram does with them (`PremiumEmojiStatus`), sends a call it refused plain once — a customer never loses a message to an
emoji —, and goes plain from the start for ten minutes after a "no". Only a new message to a private chat that came back
without them records a "no": an edit or a caption that drops them proves nothing.

- **In names.** A plan's, a category's or a server's name stays plain everywhere; the premium emoji picked for its leading
  emoji is kept beside it (`emoji_id`), and `Texts\PremiumText` is such a name as a text's value.
- **In a button or a popup**, which read no tag, `Texts\PlainWording` turns one into what they can show: a button's icon
  when it is at the start of the label, else the plain emoji.
- **In every text** («ایموجی پرمیوم متن‌ها»): `Emoji\EmojiMap` gives a plain emoji a premium one, per shop, and
  `BotTexts::compose()` draws it in the wording **before** the values go in, so a filled-in value is never mapped. It turns
  on only once `Emoji\PremiumCheck` found the bot able. The panel's preview mirrors it (`lib/bot-texts/emoji-map.ts`).

## Keyboards and gates

The main menu's layout is the admin's (`KeyboardLayouts`, settings `bot.keyboard.start`). A stored layout is read back
through the same checks as a save; one that fails them shows the built-in menu, so a bad row never takes the menu away.
A reply keyboard's tap arrives as its label, so labels are unique and double as routes.

- **Rows are written in reading order** — the first button the rightmost on a Persian screen — and reversed when rendered,
  since Telegram lays a row out left to right. `InlineKeyboard::row()` alone takes its buttons as Telegram does; `grid()`
  and `flow()` keep the reading order.
- **The premium emoji map gives an inline menu its icons.** A reply keyboard is left as it is: its tap sends the label
  without its icon, and those words alone would be taken for the button wherever a customer typed them.
- **A list the shop makes as long as it likes is paged**: Telegram refuses a message of more than 100 buttons whole, so a
  page holds `Buttons::LIST_PAGE` (90). `Buttons::page()`, `slice()` and `paged()` do it; a page past either end is the
  first or the last.

The **gates** (`MaintenanceGate`, `PhoneGate`, `ChannelGate`, in that order) run before any handler; a gate that holds an
update back answers it itself.

- Whoever manages the shop passes them all (`AdminSeats::exempt()`), and so does the `/start` of the owner's open link: an
  admin is never locked out.
- A `/start` link a gate held back is kept as the chat fact `_start` and taken by the update that gets through within the
  hour, so a newcomer still lands where the link leads.
- `ChannelMembership` trusts a confirmed membership for a few minutes, in the chat and through the Store API alike. A
  channel Telegram cannot answer for counts as joined, because a broken channel must not lock the shop; it is flagged for
  the admin only when the channel itself is the reason.

## The mini app

The shop's Telegram mini app is the Store module's ([Internals: website API](Internals-Website-API.md#mini-app-settings),
[Internals: mini app](Internals-Mini-App.md)); the bot only opens it. It learns where through its own interface,
`Contracts\MiniAppAddress` — `url()`, the app's address while it is switched on and on https, else `null` —, which
`Store\Services\MiniApps` implements, so no Telegram file names a Store class.

- **The menu button** beside the message box is set by the Store module as the owner saves the mini app, never by a
  handler.
- **The main menu's `app` action** («📱 اپلیکیشن فروشگاه», `MainMenu::APP`) is left out while `url()` gives none. In an
  inline menu it is a `web_app` button, which opens the app with the customer's launch data. On a reply keyboard it is a
  label like any other — Telegram hands an app opened from there no launch data to sign in with —, so its tap draws a screen
  with that inline button under it.
- **A contact card** at any step may be the mini app's: Telegram's `requestContact` sends the customer's own card. Only the
  phone gate stores a number; any other card gets a word alone (`ContactHandler`), the chat left at its step.

## Delivering a service

`Notifications\ServiceCard` is the one place a service goes out (a delivery, a new link, a move, a test). What it hands
over follows its server's «تحویل سرویس» (`Subscription::deliverable()`,
[Internals: services](Internals-Services.md#what-a-service-hands-over)): `delivery()` makes it once, a `ServiceDelivery`,
and `deliver()` sends it.

| Delivery | What goes |
|---|---|
| The link | The QR card with the service's text as caption |
| The configs | The text's configs counterpart (`PaySuccessConfigs`…), no card; what does not fit goes on in messages of `<code>` blocks, never cutting a config |
| Both | The card, then `ConfigsFollowUp` |
| The username and password | The text's own counterpart (`PaySuccessCredentials`…), no card |
| The link and them | The card, then `CredentialsFollowUp` |

- **A missing picture never costs the customer the link**: the text goes alone when the card is switched off, cannot be
  drawn, or is refused by Telegram; out of reach or a flood wait goes up to the caller, whose retry sends the card again.
- **A delivery reads the row alone**: it never waits on a panel, and never carries the configs inside a link. Configs due
  but none kept leave the text whole, with `ConfigsUnavailable` in their place.
- **A config that is a file** is named in the text and sent after the messages, with the QR code of its text
  (`sendFiles()`, [Drivers](Drivers.md#configs-that-are-files)): the line that carries it is never shown.
- **Once the first message went, one after it that Telegram refuses is only logged**: telling it again would send the
  first anew.
- **Credentials** never go in a caption, a report or a kept notice (which says `CredentialsKeptElsewhere`), an account's
  `ssh://` link among the configs neither (`ClientLink::isAccount()`); a config file's stand-in there is
  `ConfigFileKeptElsewhere`.
- **A service paid as it is used** has no quota and no end: the same texts say so, with `UsageStartedOff` after one made
  switched off. A renewal, extras or auto-renewal button drawn before is answered by `UsageRenewRefused`,
  `UsageExtrasRefused` or `UsageAutoRenewRefused`.
- **The gifts an order came with** are said under its delivery (`Notifications\GiftLines`), which counts what it left out:
  a message over Telegram's length would not go at all. A free service comes by its own card.
- **A service's name** in the screens its customer opens is `Subscription::shownAs()`: their own name for it beside its
  client name, or that alone. A card's `%client%` is the client name alone, and so is what the panels and the report group
  say.

Notices the shop sends on its own (`CustomerNotifier`) deliver the same way, through
[the Notifications module](Internals-Services.md#notifications).

### A service's configs

«📄 کانفیگ‌ها» is on the service's screen while `ServiceConfigs::offered()` says the customer can open its configs —
handed over by its server, or inside the link it hands
([the configs inside the link](Internals-Services.md#the-configs-inside-the-link)).

| Callback | What |
|---|---|
| `sub:{id}:configs` | The list, `opened()`: the configs inside the link read from the panel now, handed ones as kept |
| `sub:{id}:cfglist` | The same list as kept, no panel asked: the way back from what was drawn from it |
| `sub:{id}:cfg:{i}:{h}` | One config: its place from 0 and the first 8 hex of its sha1 |
| `sub:{id}:cfgqr:{i}:{h}` | A config's card, when its words are too long for a caption |
| `sub:{id}:cfglinks` | «📋 همه لینک‌ها»: every config as text |
| `sub:{id}:qr` | «کد QR کانفیگ‌ها»: every config's card in one album |

**Only `configs` reads the panel**: whatever is drawn from a list reads `kept()`, the list as the row holds it, so what a
button was drawn for is what it finds. A config whose place or fingerprint no longer holds pops `ConfigChanged` and redraws
the list. The list is one message while it fits, else a button per config, 30 at most.

## The report group

A supergroup with topics, one per `Reports\Topic`, handed to the bot by a one-time link (`ReportGroup`,
`ReportGroupConnect`); its state is `ReportGroupState` (`report_chats`, read fresh every time), its topics `ReportTopics`
(each made under a lease, so two processes never make one twice).

- **Queueing** — `ShopReports` writes a `report_messages` row **in a savepoint of the caller's transaction**: a report
  stands or falls with what it reports. Words that cannot be composed are logged and the report dropped; a database error
  goes up.
- **Sending** — `ReportSender` sends the lowest `Topic::priority()` first (receipts and failed deliveries: a customer
  waits on them), at most `PER_MINUTE` a minute per group, each row leased while it is sent. A flood limit, an unreachable
  Telegram or trouble with the group pauses everything (`ReportGroup::hold()`); nothing is lost. A report whose send ends
  without Telegram's word three times (`MAX_ATTEMPTS`) is given up on, so it never holds up those behind it for good; one
  that certainly did not go is tried for as long as it waits.
- **A picture never holds the group back**: one Telegram refuses for its own sake lets the report go as text, saying so.
- **When** — after each update, every minute (`SendReportsTask`), and after a web request that queued one, once its answer
  is out — only where PHP can close the request early (`Core\Http\AfterResponse`), so no answer ever waits on Telegram.
- **Acting** — the buttons and replies work only for whoever manages the shop from its bot, **judged by the account that
  pressed**, never by being in the group or by the button's data (`GroupButtons::admin()`). They act through the same
  services as the panel, with the admin as `Actor::groupAdmin()`. A reply is matched to what it answers by the message id
  the bot recorded, never by that message's words, which may be a customer's.
- **A payment in another currency** — every line that names a payment's sum says what came in, what it was worth first
  (`ForeignAmount::paymentSum()`), so support gives back by hand what came in, never the order's Toman.
- **The daily report** — `Reports\DailyReport` reads the day before the due day whole, from `LocalTime`'s midnights, and
  queues it with `ref` `daily:<Y-m-d>`: that row is what makes it once. A time just before midnight is still due just after
  it (`Scheduler::dailyDue()`).
- **The backup's topic has no queued report**: `Backups\Tasks\SendBackupsTask` sends the file itself
  ([Architecture](Architecture.md#backups)).

### A customer's card

The panel's customer page, in the group. `Reports\UserManagement` is its front — «⚙️ مدیریت کاربر» under every report about
a customer posts one, and `/manage <who>` anywhere in the group answers with one — and opens the sections, each a handler of
its own callback prefix under `Reports\Customers` that rewrites the card in place.

- **What every section shares** is `Customers\CustomerCards`: `press()` checks a press once for all — in the shop's
  connected group, by one who manages it, about a customer of the shop — and hands the section a `CardPress`.
  `mayChange()` is the group's own rule: never the admin's own account nor an agent's, nor a seat of the management.
- **Typed input is a question**: `ask()` posts it under the card as a ForceReply and records it as a `report_messages` row;
  `ReportGroupUpdates` routes the reply back by the message id it answers, as a `CardReply`, which the section ends with
  `done()` or `retry()`.
- **What a yes acts on is recorded on the card, never read from the button**: a decrease into debt, an order made by hand
  carry a nonce as their key (`CustomerCards::replyNonce()`), so a second press acts once.
- **Every change** goes through the service the panel uses, under the admin's name.
- Telegram refuses a message whose `tg://user` button it will not link, for the user's privacy, so the card goes again once
  without it (`GroupButtons::withoutUserLinks()`).

## Broadcasts

`/broadcast` (`Handlers\BroadcastHandler`) builds a draft card in the session; the «بله» of its question carries a mark of
the draft whole, so a draft changed since sends nothing. It claims the draft once and starts a run
(`Broadcasts\BroadcastService`), worked by whoever holds its lease — the bot for the first `INLINE_LIMIT`, then
`SendBroadcastsTask` — past a cursor, **each customer claimed before their message goes**, so nobody gets it twice.

- **A call that certainly did nothing** (`TelegramApiException::didNothing()`) puts the customer back and ends the batch,
  for the next one to try again; `BroadcastWait` keeps why, for the panel and the bot to say on the run. When Telegram
  itself answers, the failure is that customer's alone: the third batch they stop counts them failed and goes on.
- **A call that may have been carried out is never made again**: its customer counts as failed, and so does one a worker
  died at, which the run then says.
- Pause, resume and cancel are a compare-and-swap on the status. An audience whose group or server is gone reaches nobody,
  never everyone (`Audience`). A run whose admin has no Telegram chat any more has nothing to copy, and ends cancelled.

## The shop's management

`Admin/` runs the shop from the bot's private chat ([Managing the shop from the bot](Bot-Management.md)): the panels'
sections as the bot's own screens, **every read and every write through the panels' own API**, so no rule lives twice.

### Who manages, and the door

`AdminSeats::of()`, asked on every update, gives an `AdminSeat`: its kind (`SeatKind`: `Owner` or `Agent`), the
`Principal` its requests run as, and the account.

- **In the main bot** the owner's seat is a Telegram account linked by the one-time link (`OwnerLinks`) and every role
  admin; **in an agent's bot**, while their agency stands, the agent's seat is the agent's own account and every role admin.
  There is no third seat and no list of grants. A ban ends any of them.
- **An admin is not the owner.** `AdminSeat::isAdmin()` (a `customer` on the principal) marks one: services refuse them a
  decision about their own account. What is the owner's own asks `Principal::isTheOwner()`: the linked accounts and a linked
  account's ban and role, whatever would hand over the main bot or the owner's seat in the configuration
  (`ConfigSettings::refuseOwnersOnly()`: the site's address, tokens, the database, email and SMS), and the update's
  rollback. A new setting of that kind must ask it too.
- **The door** — `Door\BotAdminDoor`, at `/api/bot-admin/{owner|agent}` over the panels' own route groups. It has no
  session, cookie or CSRF header: a request gets in only with an `AdminSeat` in its `SEAT` attribute, which only the
  process can set. From outside every path is a 404. A change is logged with the seat, the path and the status.
- **The bridge** — `Door\PanelBridge::for($seat)` builds each request and hands it to the app's own HTTP kernel in-process:
  the panels' validation, refusals, change feed and log lines. Anything but a 2xx is a `Door\ApiRefusal` with the Persian
  message and the field errors. Its requests come from 192.0.2.1, never a loopback address, so debug details never reach a
  chat.

**Permissions mirror the door**: a screen allows every seat (`BaseScreen::allows()`) unless it says otherwise —
`$seat->isOwner()`, `$seat->shop()->isMain()`, `Access::main()`, `Access::system()`, `Access::theOwner()`. Hiding is the
screens' courtesy: the door and the services refuse anything else.

### The window

`Ui\AdminHandler` takes `/admin`, `/panel`, the «⚙️ مدیریت» label, the `Nav::PREFIX` taps and the chat's answers. One message
is the window: a tap edits it, a command or a typed answer sends it anew and deletes the last; a typed answer is deleted
once read. A chat's updates take turns, by a lock file. Three rules keep an old message from acting:

- **Only the live window acts.** Telegram keeps every message, and lets a bot delete one only for two days. The chat's fact
  `_adm` keeps the live window's id; a tap from any other message may only move around (`Nav::moves()`: `show` and `page`).
  Every other action does nothing and opens its screen as it now stands, `Words::OLD_WINDOW` over it. So `page` may do
  nothing but show a page, in every screen.
- **A yes is to exactly what was asked.** What it asked of may change under a live window too. A yes whose row's id does not
  say its subject whole carries a mark — `Button::to(Words::yes('…'), self::ID, 'rekey')->about($key)` — and the action
  starts with `if (!$admin->stillAbout($args, $key))`, asking again with things as they now are. A yes with a note carries
  the mark into its question and checks it once more when the note comes. What the API can hold itself it does, for the
  panel too: a payment's `expected_status`, a refund's `refund_fingerprint`. The report group's buttons follow the same
  rule, and act in the group connected now alone (`GroupButtons::presser()`). `EveryYesTest` reads every confirmation off
  the source: a new one carries a mark, or is listed there with why its button says it whole. Never a third way.
- **A screen or a button that is gone lands on the home**, `Words::OLD_BUTTON` over it, never an error. Screen ids and
  callback formats stay as they are once released, so the window an update finds open keeps working.

### Screens

A `Ui\Screen` (`allows()`, `show()`, `act()`, `input()`, each answering a `Ui\View`) is registered by a short id in
`Ui\Screens` or its area's `Sections\<Area>\<Area>Screens::SCREENS`; the home and the hubs are lists of ids. **Each section
has one entry**: a feature's settings card is reached from the feature's own screen.

| Base | For |
|---|---|
| `BaseScreen` | Any screen: an action it does not know shows it again. `stillAt()` moves a row only while it is still where its button says; `movers()` draws 🔼/🔽 |
| `ListScreen` | A panel list route (`endpoint()`), 8 rows a page: how many and what narrows them first, the rows, the filters as chips, the search. `keptRow()` gives a row's screen its row where no route reads one |
| `Settings\SettingsScreen` | A settings card of the panel's, as `FieldDef`s over a source, saved a field at a time |
| `HubScreen` | A menu of screens, with the queue each counts |
| `Owner\Forms\FormScreen`, `Panel\Forms\DraftScreen`, `Marketing\Form\FormScreen` | A draft edited a field at a time and sent whole: the first two draw the API's described fields, the first holding every value and the second only what the draft changes; the third has fields of its own |

- **A `View` is written in reading order**: `row()`, `grid()` and `tiles()` are reversed as they are drawn. `back()` is the one
  way around, drawn last whatever was added after it. It cuts a text past 4,000 characters between lines.
- **A button's data is `Nav::to()`'s `a:<screen>:<action>:<args>`**, 64 bytes at most, never text in it. A button names a
  field by its API name (`DescribedFields::place()`, `SettingsScreen::named()`), never by its place, which an update may
  move. `Button::copy()` leaves out a value Telegram would copy cut short.
- **A question** is a `Ui\Prompt` (the value now, an example, the limits, quick picks); its answer reaches the asking
  screen's `input()` as an `Answer`, and a refused one is asked again with the reason over it. It waits at `Admin::INPUT`,
  which a menu label leaves; only a question whose answer may be any words (`Prompt::$anyText`) waits at
  `Admin::INPUT_ANY`, which takes a label as the answer too. `Admin::confirm()` asks before a change that is not undone;
  its yes is red where it destroys.
- **Words and icons are shared**: `Ui\Words` holds every word the management repeats, `Ui\Icons` gives each thing one emoji,
  `Ui\Fmt` formats what a screen shows (`e()` for whatever came from a person or the panel). An area's own words live beside
  it.
- **One home each**, before writing one again: `Admin::link()` (a button to another section, null where the seat may not
  open it), `Customers\CustomerLookup`, `Ui\Moment` (a Jalali day typed), `Ui\NameEmoji`, `Ui\PricedAmounts`,
  `Ui\Currencies`, `Settings\PricedInCurrency`, `Owner\Agency\AgencyEnd`, `Owner\Servers\ServerWords` (what a server's own
  capabilities allow).

**A row's form saves on the row as it was opened**: the form keeps the row's `updated_at` beside the draft and sends it;
refused under it, the review says so and `Words::SEE_FRESH` takes the save's place. A screen that sets one value of a row at
a time sends back the rest from the row it has just read, with that row's `updated_at`
([Conventions](Conventions.md#only-once)).

### The settings search

«🔎 جستجوی تنظیمات» searches the panel's own settings index: `Panel\Search\PanelSettings` is a copy of the panel's
`settings.generated.ts` that `pnpm settings:index` writes beside it, never edited by hand. `Panel\Search\SettingsIndex` maps
it onto the bot: `SECTIONS`, each panel address → the bot screen; `SETTINGS`, the settings opened otherwise than their
section. **`SettingsParityTest`** holds the two together: a setting the panel adds fails it until the bot has a place for it,
or says why the panel alone sets it ([Extending](Extending.md#a-setting)).

## Telegram's API

`Api\BotApi` is a thin client: one method per call, refusals as `TelegramApiException`, whose `refusal()` (`Api\Refusal`)
is the one place Telegram's codes and descriptions are read. A short flood wait is honoured once. Answering a tap and
deleting a message never throw. `BotApi::longestCall()` sizes every lease on work that calls Telegram.

Telegram Stars have three calls of their own: `createInvoiceLink()`, `answerPreCheckoutQuery()` and
`getStarTransactions()`, which reads `STAR_TRANSACTIONS` (100) at once from an offset, the oldest first.

**The kinds of update the bot hears** are `allowed_updates` of `config/telegram.php`: `message`, `callback_query`,
`my_chat_member` and, since 0.15.0, `pre_checkout_query`, without which no payment in Stars goes through. A poll names
them each time. A webhook keeps the list it was registered with, and an update of the shop does not register it again; so
a bot already on a webhook comes to hear a new kind by `BotLifecycle::hearEverything()`:

- `BotState` keeps what the webhook was registered for, with the Telegram id of the bot (`telegram.webhook_updates`:
  `{bot, kinds}`). The same list, for the same bot, asks Telegram nothing; nor does a bot with no webhook that a poller
  has served within the hour (its heartbeat, `POLLED_MINUTES`).
- Anything else — a webhook from before the list was kept, another bot's token, a bot with neither a webhook nor a
  poller — has Telegram asked for the webhook's address (`getWebhookInfo`): it has one when its answer to the
  registration was lost on the way. One that ends in this bot's secret is registered again where it is, nothing queued
  dropped; one that does not, or none, answers false: the updates do not come here.
- Its one caller is `StarsGateway::open()`: a bot is registered again as its first payment in Stars is opened, and no link
  is made while it answers false. **A feature that needs a new kind of update adds it to the list and calls this first.**
- Only the secret at the address's end is compared, so a shop moved to another domain with its `config.php` still takes
  the old address for its own: there the owner presses «ثبت دوباره Webhook».

`Polling\Poller` keeps one long poll open per bot at once (`LongPolls`) and runs the scheduler in a process of its own,
because the polls only move while the poller waits on them. **The settings are cached per process**: the poller re-reads
them every few seconds, so a long-lived reader must too. An agent's bot given a new token counts as a new bot; the main
bot's token change restarts the worker. `Services\BotLifecycle` and `BotWebhooks` move bots between webhooks and polling;
`BotHealth` keeps why an agent's bot cannot run on its row, until it answers again.

## Tests

Bot flows extend `Tests\BotTestCase`: `send($this->message(...)|tap(...)|contact(...))` drives the real dispatcher
against the fake Telegram, and `said()`, `popup()`, `calls()`, `inlineKeyboard()` read what the bot did; the report
group has `groupTap()`, `groupReply()` and `botMembership()`. `miniApp()` switches the shop's mini app on. A tap is on the
live window unless given another `message_id`; `marked()` is the offered button with its mark. Unit tests of the API, texts
and keyboards are in `tests/Unit/Telegram`.

| Guard | What it holds |
|---|---|
| `BotQueryBudgetTest` | Each common screen to a fixed budget of queries and Telegram calls: a budget raised says what the new query buys |
| `TextCatalogTest`, `TextCallersTest`, `BotCustomTextsTest` | Every default savable, every call with its variables, the direction marks |
| `PremiumEmojiTest`, `PremiumTextsTest` | What `BotApi` learns of premium emoji; the map in texts, buttons and the menu |
| `StarsPaymentsTest` | Every question before a payment answered, whatever breaks; the webhook registered again for it |
| `BotAdmin\BotAdminDoorTest` | The door's guards |
| `BotAdmin\BotAdminFoundationTest` | The `Ui` layer as every screen uses it |
| `BotAdmin\OldWindowsTest` | What a message left in the chat may still do |
| `BotAdmin\FormsOverOthersTest` | A form never saved over someone else's change |
| `BotAdmin\SettingsParityTest` | Every panel setting has its place in the bot |

The management's areas have a file or more each in `tests/Feature/BotAdmin`, named by its folder, walking list → row →
action → the API's effect. See [Testing](Testing.md).

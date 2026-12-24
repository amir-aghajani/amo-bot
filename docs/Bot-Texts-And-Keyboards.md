[فارسی](fa/Bot-Texts-And-Keyboards.md)

# Bot texts and keyboards

«ربات › متن‌های ربات» and «ربات › کیبوردها», in both panels: everything the bot says to a customer, and its menu — every
shop its own. Both are in the bot's management too, «⚙️ مدیریت › 🤖 ربات»: a text rewritten by sending it as it should
read, a keyboard edited button by button ([Managing the shop from the bot](Bot-Management.md#the-bot)). The words and
the screens of the management itself are fixed, as the panels' are.

## The bot's texts

Everything the bot says to a customer is a text you may reword — over 400 of them in the main shop (an agent's has
fewer: no agency texts, none of the custom builder's or of services added by their link) —, listed by group, each with
its kind, its title and where the customer meets it. Search by a title or a piece of the wording; «تغییریافته» lists
the ones you changed. Every text, its kind and its variables: [the bot texts reference](Bot-Texts-Reference.md). The
words of `/broadcast`, `/emoji` and the report group are fixed: only those who manage the shop read them.

The words of [gifts with a purchase](Purchase-Gifts.md) are found by searching «هدیه»: the mark on a plan's button («نشان
هدیه روی دکمه پلن» — emptied, the buttons have none), the lines under a plan, on the checkout and under a delivery, and
the early renewal's.

| Kind | Where it ends up | Formatting | At most |
|---|---|---|---|
| «پیام» | A message | Telegram's HTML | 3500 characters |
| «کپشن عکس» | The QR card's caption — a longer one goes as a message without the picture | Telegram's HTML | 850 |
| «بخشی از پیام» | A piece another text takes in (a status, a note, a hint); its leading empty lines are its distance from what is above it, and emptied, it is left out | Telegram's HTML | 500 |
| «اعلان» | The short notice on a tapped button | None — shown as written; a premium emoji shows as its plain one | 190 |
| «دکمه» | A button's label | None, one line; a premium emoji at its start is its icon | 60 |

### Editing a text

A text's title opens its editor:

- **The toolbar** wraps the selection in Telegram's tags: «پررنگ», «کج», «زیرخط», «خط‌خورده», «کد» (a tap copies it),
  «مخفی» (a tap shows it), «نقل‌قول» and «لینک» — type the address into its `href=""`. To write a `<` itself, write
  `&lt;`.
- **«آیکون دکمه»**, in a button's editor: a premium emoji the bot shows before the label — the button's icon, as on the
  [keyboards](#the-menu) —, in place of the label's own emoji; «برداشتن» puts that plain emoji back. A popup's editor
  has «ایموجی پرمیوم» instead, at the caret ([below](#premium-emoji)).
- **«متغیرها»**: a tap puts `%name%`, `%plan%`, `%subscription%`… at the caret; the bot fills them as it sends. One
  marked «لازم» cannot be left out — a delivery without its link would be no delivery. The configs of a server that
  delivers them ([what customers get](Servers.md#what-customers-get)) go in texts of their own, by `%configs%`: each
  config a tap copies, its name above it, a long list going on in further messages — never in a picture's caption,
  but for one config's own screen («کانفیگ»: `%config%` under its QR card, with `%config_name%`, [Bot
  guide](Bot-Guide.md#a-services-configs)). So
  do a username and password, by `%credentials%`: a line each, a tap copies it («نام کاربری و رمز در دسترس نیست» when
  none were read). On a server delivering configs, or a username and password, alone, `%subscription%` is empty.
- **The counter** counts as Telegram does — what the customer sees: tags cost nothing, `&lt;` is one character, and an
  emoji may count two. It counts the wording as it will be saved, without spaces at its ends (a part keeps its leading
  empty lines), and turns red past the limit. A wording the customer would see nothing of counts 0.
- **Under the field**, as you type, comes the first thing a save would refuse (the save still checks the wording
  itself, and refuses with the same words). [What Telegram refuses](#what-telegram-refuses) lists them.
- **«پیش‌نمایش»** shows the text in Telegram's dark look, the variables filled with examples — their amounts as
  customers read them ([below](#amounts-in-a-text)) — and, while «ایموجی پرمیوم متن‌ها» is on, its emoji premium
  ([below](#premium-emoji-in-every-text)).
- **«متن پیش‌فرض»** puts the shop's own wording in the editor — asking first when you typed something unsaved, which it
  would replace —, and **«ذخیره متن»** keeps it.

A text left at its default — or reset from its row's menu («بازگشت به متن پیش‌فرض», which asks first and cannot be undone)
— follows the shop's wording as later versions improve it.

### Numbers, commands and handles

In a right-to-left line, after Persian words, Telegram would show «#12» as «12#», «/menu» as «menu/» and «@sara» as
«sara@». So the default texts carry an invisible left-to-right mark (U+200E) right before each `#`, `/` or `@` that has
words before it on its line. The bot also puts one before a value it fills in that starts with a handle or a number —
the other customer of a transfer (`%name%`), the agent's bot (`%bot%`), support's contact (`%contact%`) — wherever words
come before the variable on its line, in your own wording too. No mark goes where no word comes before it on its line —
a ticket's button «🟡 #37 · …», a transfer question's line «👤 %name%» —: the line takes the direction of its first
letter, and the mark would be it.

A number, a command or a handle you type yourself after Persian words needs the same mark. The simplest way is to copy
it from a default text, where it stands before `#%order%`, `/menu` or `@BotFather`; «متن پیش‌فرض» puts the default
wording back with its marks. The search ignores the marks: «سفارش #» finds the texts with an order's number.

A name in English — a plan's, a category's, a location's, an «آموزش» device's or a config's — would turn a line around
the same way: a line that starts with «Atom» is laid out left to right, and the digits after it join the name — its size
shows after the price. So the bot sets such a name apart with invisible direction marks wherever it fills one in, in your own
wording too: the line stays right to left and the name keeps its own order. A flag before a Persian name gets a mark as
well, since a flag's letters are left to right. A name's premium emoji stays the button's icon. Any other Persian name
goes in as it is.

### Amounts in a text

An amount the bot fills in — `%price%`, `%amount%`, `%balance%`, `%min%`… — brings its own unit, written as the shop's
«نمایش قیمت» says ([Bot settings](Bot-Settings.md#prices)): a button's («دکمه» texts) in the display of «دکمه‌های
ربات», any other text's in that of «پیام‌های ربات». Two kinds say the full Toman whatever is set: **a sum to pay to the
digit** — a card-to-card transfer's, a gateway's and its fee, a payment reminder's — is written in full Toman alone, and
**an amount about to move** — a top-up's checkout, a transfer's question — has the full Toman beside it while the
display is not full Toman. The previews, in the panel and in the bot, fill their examples the same way, so they show
what customers read; saving «نمایش قیمت» shows them anew.

So a text needs no unit of its own beside an amount, and a prompt for one names no currency. While the bot's messages or
buttons show other than full Toman, «نمایش قیمت» lists under «متن‌هایی که شاید باید عوض شوند» each text you reworded that
says «تومان», «تومن» or «ریال» where that display shows, a link to its editor: the unit may be said twice, or wrongly.

### What Telegram refuses

A message Telegram cannot read is not sent at all, so a wording is checked before it is saved. The checks run in this
order, and the first that fails is the one said:

1. **An empty wording**: «متن نمی‌تواند خالی باشد.» A part («بخشی از پیام») may be empty.
2. **Too long** — past its kind's limit (the table above), counted as the counter counts.
3. **A button on two lines.**
4. **A variable the text does not have**, or a required one left out.
5. **A tag in a notice or a button**, which show the text as it is — but a premium emoji, written as the picker writes
   it: `<tg-emoji emoji-id="…">👍</tg-emoji>`, around one plain emoji. A button takes one, at the start of its label and
   with words beside it. In a text with formatting:
   - **a tag Telegram does not know** — only `b`, `i`, `u`, `s`, `code`, `pre`, `a`, `blockquote`, `tg-spoiler`,
     `tg-emoji`, `tg-time` and their other names (`strong`, `em`, `ins`, `strike`, `del`, `<span class="tg-spoiler">`)
     are read; `<br>` is none: press Enter for a new line;
   - **a tag left open, or closed out of order**; a tag inside `<code>` or `<pre>` — or a variable there whose value
     carries tags of its own (`%configs%`, `%status%`, `%note%` and the like: «متغیر %…% خودش تگ دارد …»); anything but
     formatting inside a link or a date — a link, code, a quote, a premium emoji or a date in it; a quote inside a quote;
   - **an attribute name in capitals**: Telegram reads `href`, `class`, `emoji-id`, `expandable`, `unix` and `format`
     only in lowercase (a tag's own name may be in any case);
   - **a date that will not show** — a date and time is
     `<tg-time unix="1767225600" format="wDT">۱۱ دی ۱۴۰۴</tg-time>`: the customer's own app writes the moment `unix`
     names (seconds since 1970, up to 2147483647) in their language and time zone, as `format` says — `r` for relative
     to now (in 2 hours, 3 days ago), or a weekday `w`, then a short `d` or long `D` date, then a short `t` or long `T`
     time, each at most once and in that order; without a `format`, the words show as they are. The words inside are
     what is shown where the date cannot be, and cannot be empty; a `format` with capitals must be in quotes (bare,
     Telegram reads it in lowercase);
   - **an entity Telegram does not read**: only `&lt;`, `&gt;`, `&amp;`, `&quot;` and numbers such as `&#128512;` or
     `&#x1F600;` are read — `&nbsp;` or `&copy;` would reach the customer as typed. For `&` itself, write `&amp;`.
6. **A wording that shows nothing** — only spaces, line breaks or invisible characters (a no-break space, a zero-width
   one, a Hangul filler), once its tags are dropped and its entities read: refused as empty, in the same words. A part
   is exempt. This comes after the tags, so an unfinished tag is told as what it is.

### Premium emoji

Telegram's premium emoji show in what a bot sends **only while the account that made the bot in @BotFather has Telegram
Premium**. To use them:

1. A bot admin sends `/emoji` to the bot, then a message composed as the customer should see it — the premium emoji,
   formatting, `%variables%` typed in.
2. The bot keeps the emoji for the panel, sends the message back as itself — which shows whether it may use them — and
   answers with the message as a ready template («متن آماده برای «متن‌های ربات»», a tap copies it).
3. In a text's editor, «ایموجی پرمیوم» lists the latest 200; a tap puts one at the caret, and an emoji's ✕ takes it off
   the list, asked first (on a touch screen the ✕ stands beside each emoji).

**In a button's label** («دکمه» texts), a premium emoji at its start goes as the button's icon — Telegram draws icons
before the label and reads no tag in it, so a button takes one, there. A plan's, a category's or a server's name with a
premium emoji ([Plans](Plans.md#a-plan), [Servers](Servers.md)) brings its own: at the label's start — or right after
the label's own leading emoji and a space, «🌍 %server%», whose place it then takes — it is the icon; anywhere else in
the label, its plain emoji. **In a notice** («اعلان»), Telegram draws no
premium emoji: each shows its plain emoji, and the premium one where the same words go as a message (a refusal to
something typed, the bot switched off).

Nothing is lost when Telegram turns them away: a message refused while it carries premium emoji — over them, or for any
other reason — goes again once with their plain emoji (and buttons without their icons, a label's plain emoji back in
its place). The bot also learns from what Telegram keeps: a message it sends with premium emoji comes back with them, or
with them dropped, which is how Telegram treats a bot that may not send them. Kept in any — to a customer or a group —,
it is able. A refusal over the emoji, or emoji dropped from a new message in a private chat, says the bot is not able:
for ten minutes every message goes plain from the start, then they are tried again. The picker and «ایموجی پرمیوم
متن‌ها» warn while the bot was last found not able — by `/emoji`, by «بررسی دوباره» or by a message.

#### Premium emoji in every text

«ایموجی پرمیوم متن‌ها», the first card of «متن‌های ربات» in both panels: plain emoji you give a premium emoji each —
❤️ your own premium heart, 🛒 a premium cart. While it is on, every ❤️ in every text the bot sends goes as that premium
heart: the default wordings and the ones you reworded alike, without a text to edit.

- **Only the shop's own words.** What the bot fills into a variable — a plan's or a customer's name, a link, what a
  customer typed — stays as it is. So do code, a link's words and a date (`<code>`, `<a>`, `<tg-time>`), and a premium
  emoji a text carries itself: it is the text's own, and wins. A notice («اعلان») shows the plain emoji: Telegram draws
  no premium emoji there.
- **Buttons.** A «دکمه» text whose label starts with a mapped emoji gets that premium emoji as its icon — unless the
  label has its own («آیکون دکمه»), or a plan's, a category's or a server's name brings its own premium emoji right after
  it, which is the icon then ([above](#premium-emoji)). A menu laid out as «دکمه‌های شیشه‌ای» ([below](#the-menu)) gets
  icons the same way where a button has no «آیکون دکمه» of their own. A button of the emoji alone stays as it is:
  Telegram takes no button without words. A «کیبورد پایین صفحه» keeps its labels as they are: its tap would arrive as the
  words without the icon, which a customer may as well type at any question — there a button shows a premium icon with
  its own «آیکون دکمه» alone.
- **Turning it on** waits until the bot is found able: the account that made the bot in @BotFather has Telegram
  Premium. Until then the switch «ایموجی پرمیوم متن‌ها روشن باشد» holds, saying why; the list may be laid out meanwhile.
- **Is the bot able?** The card says it — «ربات می‌تواند ایموجی پرمیوم بفرستد», «ربات هنوز نمی‌تواند ایموجی پرمیوم
  بفرستد», or not checked yet — and when it was last found. **«بررسی دوباره»** finds out now: the bot sends a short test
  message with a premium emoji to your Telegram account linked to the panel («تنظیمات پنل › ورود به پنل») — an agent's
  bot to the agent —, reads whether Telegram kept the premium emoji, and deletes the message; where it cannot, it says
  why. `/emoji` finds it out too,
  and so does every message the bot sends with premium emoji. An agent's shop is checked from the agent's own panel or
  bot: the owner's panel cannot, as the agent's bot has no chat with the owner.
- **«ایموجی‌های متن‌ها»** — every emoji the bot's texts carry, the default wordings and yours alike (and the start
  menu's buttons while it is «دکمه‌های شیشه‌ای»), the most used first: each with the premium emoji swapped in — an empty
  box while none — and where it is («در ۲۹ متن», «در ۲ متن و ۱ دکمه منو»); a sign that is no emoji (━, ★, ✓) is not one. «انتخاب ایموجی پرمیوم» («انتخاب» on a phone)
  opens the bot's own premium emoji — the ones it knows, shown it with `/emoji` ([above](#premium-emoji)), less those
  standing for another emoji —, and the one you pick is swapped in; «تغییر» picks another, ✕ takes it off. «همه»,
  «عوض‌شده» and «عوض‌نشده» narrow the list, which shows its first 12 until «نمایش همه». ❤ and ❤️ are one. An emoji no
  text carries yet — for a text you are about to write — is swapped with «ایموجی دیگر»: pick the premium emoji, keep its
  own plain emoji or write the one it stands for, then «افزودن». «ذخیره» keeps the card. At most 100 emoji are swapped.
  Telegram draws at most 100 premium emoji in one message; any past that show plain.
- **The previews show them**: a text's «پیش‌نمایش» draws the mapped emoji premium and says so under it, and the
  keyboard's preview gives the menu's buttons their icons.
- **When the owner's Premium lapses**, Telegram stops drawing them: messages go with their plain emoji and nothing is
  lost — the switch and the list stay as they are, and the premium emoji come back with Premium.

In the bot: «💎 ایموجی پرمیوم متن‌ها» ([Managing the shop from the bot](Bot-Management.md#the-bot)).

## The menu

«کیبوردها» › «منوی شروع» — the menu `/start` shows:

- **The type**: «کیبورد پایین صفحه» — a keyboard under the text field, always there; a tap sends its label — or «دکمه‌های
  شیشه‌ای» — buttons under the greeting; every screen they open gets «بازگشت» to it.
- **Rows** — 12 at most, 8 buttons a row; the first row is the top one, a row's first button its rightmost. Drag a button
  anywhere — under the last row to make a new one —, or use its dialog. ▲▼ moves a row; its bin removes it.
- **A button** — «افزودن دکمه», or a tap on one:
  - «دکمه» — what it does: «خرید اشتراک», «اپلیکیشن» (the shop's mini app, [below](#the-mini-apps-button)), «اکانت
    تست», «سرویس‌های من», «تمدید سرویس», «کیف پول + شارژ», «زیرمجموعه‌گیری», «نمایندگی», «آموزش» (the text «آموزش»
    above the shop's devices and their guides, [Tutorials](Tutorials.md)), «پشتیبانی», «کد هدیه» or «گردونه شانس». Each once.
  - «متن دکمه» — its label, 64 characters, an emoji welcome; one line: a line break or a control character becomes a
    space. No two alike (a keyboard's tap arrives as its label).
  - «آیکون دکمه» — a premium emoji before the label (seen only as [above](#premium-emoji)). A premium emoji's tag pasted
    into the label is offered «انتقال به آیکون دکمه». Without one, «ایموجی پرمیوم متن‌ها» may give the button its icon
    ([above](#premium-emoji-in-every-text)).
  - «رنگ دکمه» — «پیش‌فرض», «اصلی» (blue), «موفقیت» (green) or «خطر» (red), Telegram's own.
  - «جای دکمه» — «به راست», «به چپ», «ردیف بالا», «ردیف پایین».
  - «حذف دکمه» takes it off the keyboard.

The preview shows the menu under your greeting, each button with the icon it goes with — «ایموجی پرمیوم متن‌ها»'s
too. «ذخیره» checks the keyboard as a whole and says what is wrong under its
row; «بازگشت به پیش‌فرض» brings the shop's own layout back — saved at once, asked first, no way back.

The shop's layout: «خرید اشتراک»; «اپلیکیشن»; «اکانت تست»; «سرویس‌های من» | «تمدید سرویس»; «آموزش» | «کیف پول + شارژ»;
«پشتیبانی» | «زیرمجموعه‌گیری»; «نمایندگی»; «کد هدیه» | «گردونه شانس». An agent's bot has no «نمایندگی».

**«اکانت تست», «زیرمجموعه‌گیری», «نمایندگی», «کد هدیه» and «گردونه شانس» show only while their programs run — and
«اپلیکیشن» while the shop's mini app is on and on https —**, so they can stay on the layout; in the main bot an agent
keeps «نمایندگی», their account. A layout without one of the programs' buttons is
pointed out on its program's page while the program runs. A layout made of nothing but these buttons, with every one
of their programs off, would leave no menu at all: the bot shows the shop's built-in menu instead, in your layout's
type, until one of them comes back.

### The mini app's button

«اپلیکیشن» — «📱 اپلیکیشن فروشگاه» — opens the shop's [mini app](Mini-App.md). With «دکمه‌های شیشه‌ای» its button opens
the app itself. On «کیبورد پایین صفحه» its tap opens a screen, the text «اپلیکیشن فروشگاه», with «📱 باز کردن اپلیکیشن»
(«دکمه باز کردن اپلیکیشن») under it, which opens the app: Telegram signs no one in to an app opened from a keyboard's own
button. A tap after the app was switched off gets «اپلیکیشن در دسترس نیست». The shop's layout has the button; **a
layout you saved yourself has it not** until you add it.

## Watch out for

- **Relabelling a keyboard button** leaves customers with the old keyboard on screen: their tap sends the old label,
  which the bot answers «متوجه نشدم…» with the new menu — after which it works.
- **A dialog's changes are a draft** until the keyboard's «ذخیره».
- **A reset cannot be undone** — a text's, or the keyboard's.

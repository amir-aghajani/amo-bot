[فارسی](fa/Broadcasts.md)

# Broadcasts

«ربات › ارسال همگانی»: «پیام همگانی» — a message to many customers, in both panels — and, the owner's alone, «هدیه
همگانی» — days and traffic for many services at once.

## A message to many customers

A broadcast is **composed in the bot**, by one of its admins ([the bot's admins](Customers.md#the-bots-admins)): it is
their own Telegram message that goes out, with its media and formatting — or by you or the agent, from your own Telegram
account. The panel follows the runs and controls them, and so does the bot's management
([Managing the shop from the bot](Bot-Management.md#the-bot)).

1. Send `/broadcast` to the bot — or press «➕ پیام همگانی تازه» in «⚙️ مدیریت › 🤖 ربات › 📣 ارسال همگانی» —, then the
   message: text, a photo, a video, any message; a channel's post forwarded to the bot is forwarded on.
2. The bot answers with a **draft card**: what the message is, how it goes, to whom and how many, pinned or not, its
   buttons. Its buttons change them:
   - **«↪️ روش»** — «کپی» (from the bot, your link buttons under it) or «فوروارد» (with "Forwarded from" its first sender;
     a forward takes no buttons).
   - **«👥 مخاطب»** — «همه کاربران», «خریداران» (anyone who bought a service; a top-up alone is no purchase),
     «غیرفعال‌ها» (no service running now, nor stopped with its server), «غیرخریداران», one of the shop's customer groups,
     «نماینده‌ها» (the main bot's agents), or one server's customers (a service there, running or stopped with it) — each
     with how many it reaches. A list of more than 90 groups or servers comes in pages («بعدی», «قبلی»).
   - **«📌 پین»** — pinned, quietly, in each chat.
   - **«🔘 دکمه‌ها»** — link buttons under a copy: a row a line, the buttons of a row apart by `|`, each `text - link`
     (an `http://`, `https://` or `tg://` link; 8 rows of 4 at most):
     ```
     عضویت در کانال - https://t.me/mychannel
     سایت - https://example.com | پشتیبانی - https://t.me/support
     ```
   Sending another message replaces the message and keeps the rest.
3. **«✅ ارسال به n نفر»** asks once more, in the card's place — «❓ به n نفر ارسال شود؟», what goes, to whom, pinned or
   not, and that a message once received stays —: **«✔️ بله، ارسال شود»** sends it, «✖️ انصراف» goes back to the card.
   «❌ انصراف» on the card drops the draft. A question left further up the chat, asked before the message, its audience or
   anything else of the draft changed, sends nothing: it says so and shows the draft as it is now.

**Who is reached**: customers who are not banned and have a Telegram account — website customers without one are
neither counted nor reached. One who blocked the bot is counted («مسدود») and not sent to. Nobody gets it twice.

**The card becomes the run's progress** — sent, blocked, failed, how far —, redrawn as it goes, with «⏸️ توقف»,
«▶️ ادامه» and «✖️ لغو ارسال» (in the bot, at one press; those already sent keep it). Once a pinned run is over, «📌 لغو
پین» unpins it in every chat, with a progress card of its own.

**The pace**: 20 messages a second at most (a pin is one more). The first 50 go as you confirm it; the rest go with
the scheduler, up to 600 a run, and a run every minute by default
([«زمان‌بندی کارها»](Running-In-Production.md#the-task-schedule)) — **without the cron or the poller running, a broadcast
stops at its first 50** ([Running in production](Running-In-Production.md)). When the scheduler finishes a run, the
admin who sent it gets a summary.

**While Telegram is out of reach, or refuses the bot's token**, a run stands still where it is, and goes on by itself from
the same customer once messages go again: nobody is counted as «نرسید» for it, and the run in the panel (and in the bot's
management) says why it waits. A message Telegram did not answer for in time may have arrived all the same: it is not
sent again, and its customer counts as «نرسید». So does a customer whose own message Telegram keeps failing while it
answers the bot otherwise: the run waits for them three batches (some three minutes), then goes on without them. And so does the customer a run was cut
short at — the host stopped its process mid-send —: nobody can say whether the message reached them, so it is not sent
again, and the run says so under its numbers («ارسال به … نفر نیمه‌کاره ماند …»), in the panel and in the bot.

### The runs in the panel

«پیام همگانی» lists every run, newest first, as it goes: the message (its kind, its first words, copy or forward, pinned,
its buttons), the audience, the progress, the status — «در حال ارسال», «متوقف‌شده», «انجام‌شده», «لغوشده» — and who sent
it. Its menu: «توقف», «ادامه», «لغو پین» (asks first; the scheduler does the unpinning) and «لغو ارسال» (asks first).
From the panel, «ادامه» leaves the next batch to the scheduler. An agent's panel has this section alone, for their bot.

## The mass gift

«هدیه همگانی» › «هدیه جدید»: days and traffic for many services at once — a holiday gift, a long outage made good:

- **«به چه سرویس‌هایی»** — «همه سرویس‌ها», «فقط سرویس‌های نماینده‌ها» (the services sold by the bots of agents whose
  agency stands), «سرویس‌های یک سرور» or «سرویس‌های مشتری‌های یک گروه». For the last, pick «گروه مشتریان»: one of the
  main shop's customer groups ([«گروه‌ها»](Customers.md#groups), on the users page), each shown with how many services of
  its customers run or are stopped with their server, free tests aside. The gift then reaches those of the customers in
  that group as each one's turn comes.
- «تعداد روز» (0 to 365), «حجم (گیگابایت)» (0 to 10000), «دلیل» (300 characters, the customers read it), «سرویس‌های در
  انتظار اولین اتصال هم شامل شوند» (off) and «پیام به مشتری‌ها» (on) — as a [server's](Servers.md#adding-days-and-traffic).

«شروع هدیه» gives it as **one part per server**, each worked through on its own — service by service, the panel's word
deciding at each one's turn, exactly as a server's «افزودن زمان و حجم» (a service the days would end after
[the last day](Services.md#watch-out-for) is passed by): a panel out of reach holds up the services on it only, and the
rest go on. A service that moves to another server meanwhile gets the gift once, wherever it is at its turn, and is
counted in the part it began in. It reaches the services of every shop that existed as you gave it — never a free test, nor a «پرداخت به ازای
مصرف» service, which has no quota and no end to add to —, and
each customer is told by their own shop's bot. A server that sells packages takes no traffic, and days only where its
panel adds them ([Servers](Servers.md#a-server-that-sells-packages)): a gift its services can take nothing of leaves
that server out (the dialog counts none of the services of one that takes no gift at all), and «سرویس‌های یک سرور» on
one is refused what it takes none of. The card works it while open, the scheduler every minute (by default)
otherwise; «لغو» stops every part still going («لغوشده») — what was given stays given.

«هدیه جدید» waits while a gift on the list is running, and a server already running one refuses a new gift that would
reach it. The list shows the latest ten gifts — a server's own among them —, each server's part on that server's page
too, where it can be stopped alone.

## Watch out for

- **The bot's «✖️ لغو ارسال» does not ask first**; the panel's does.
- **A group or server deleted** after the draft leaves its audience empty: the card offers no «ارسال», and a run under way
  ends at its next batch.
- **A run needs the admin who sent it**: their message is copied from their own chat. When their account is gone — or
  has no Telegram any more —, the run ends as «لغوشده» at its next batch; those already sent keep it.
- **A run edited by hand in the database** to name no message or no audience ends as «لغوشده» at its next batch, as one
  whose admin is gone does; its progress message reads «—» for the audience. The list shows it — and an unpin run left
  without the run it unpins — with «—» for what is unknown.
- **Traffic a mass gift gives agents' customers** is not drawn from the agents' pools.
- **A customer group deleted while its gift runs** — the gift keeps its parts and its list line («سرویس‌های گروهی که حذف
  شد»), and reaches nobody more: it finishes, never turning into a gift for everyone. A customer taken out of the group
  meanwhile is passed by; one added is reached, if their service was there as the gift was given.

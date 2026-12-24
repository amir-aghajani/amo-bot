<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Reports;

use App\Modules\Bots\Services\Bots;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\Refusal;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Update\Update;
use App\Modules\Users\Models\User;
use Psr\Log\LoggerInterface;

/**
 * What the report group's buttons and replies share: who may act (admin(): whoever manages the shop from its bot, by
 * their own account — never anyone just for being in the group, nor what a button's data says), changing a message's
 * buttons, and the bot's word under someone's message. Nothing here throws over Telegram: a failure is logged.
 */
final class GroupButtons
{
    /** To an admin who wrote as the group itself (anonymously): there is no account to authorise. */
    public const ANONYMOUS = 'پیام ناشناس پذیرفته نمی‌شود؛ حالت ناشناس (Remain anonymous) خود را در این گروه خاموش کنید و دوباره بنویسید.';

    /** To an admin who pressed or wrote in a group the shop reports to no more (another was connected, or none is). */
    public const FORMER_GROUP = 'این گروه دیگر گروه گزارش‌های فروشگاه نیست و از اینجا کاری انجام نمی‌شود؛ از گروه فعلی، پنل یا «⚙️ مدیریت» ربات انجامش دهید.';

    public function __construct(
        private readonly BotApi $api,
        private readonly LoggerInterface $logger,
        private readonly AdminSeats $seats,
        private readonly Bots $bots,
        private readonly ReportGroupState $state,
    ) {}

    /**
     * To anyone who pressed or wrote but manages no shop here (admin()): who may (`$may`: «تیکت را ببندند»), and where a
     * bot admin's role is given.
     */
    public static function onlyAdmins(string $may): string
    {
        return "فقط مدیران فروشگاه می‌توانند {$may}؛ نقش «مدیر ربات» از صفحه کاربران پنل یا از «⚙️ مدیریت» ربات داده می‌شود.";
    }

    /**
     * The account behind a Telegram account that manages the shop from its bot, as its private chat lets them
     * (AdminSeats::exempt()): a bot admin (role admin), the owner's linked account in the main bot, the agent in their own
     * bot — never one banned —; null for anyone else.
     *
     * @param array<string, mixed>|null $from
     */
    public function admin(?array $from): ?User
    {
        if (!isset($from['id']) || ($from['is_bot'] ?? false) === true) {
            return null;
        }

        $user = User::query()->where('telegram_id', (int) $from['id'])->first();

        return $user !== null && $this->seats->exempt($user) ? $user : null;
    }

    /**
     * The topic a group message is in (its message_thread_id), or null for one in no topic.
     *
     * @param array<string, mixed> $message
     */
    public static function threadOf(array $message): ?int
    {
        return ($message['is_topic_message'] ?? false) === true ? (int) ($message['message_thread_id'] ?? 0) : null;
    }

    /**
     * Whoever pressed the button, when they manage the shop (admin()) and the group it is in is the one connected now; null
     * after telling anyone else why in a popup (`$notAdmin`, FORMER_GROUP).
     */
    public function presser(Update $update, string $notAdmin): ?User
    {
        $admin = $this->admin($update->from());
        $connected = (int) $update->chatId() === $this->state->chatId();
        if ($admin === null || !$connected) {
            $this->answer($update, $admin === null ? $notAdmin : self::FORMER_GROUP, alert: true);

            return null;
        }

        return $admin;
    }

    /** A command with no "@bot", or "@" this bot: in a group with several bots, another's command is not ours. */
    public function addressed(Update $update): bool
    {
        $to = $update->commandTarget();
        $bot = $this->bots->username();

        return $to === null || $bot === '' || strcasecmp($to, $bot) === 0;
    }

    /** Answer the press: stop its spinner, with a toast or (`$alert`) a popup. */
    public function answer(Update $update, ?string $text = null, bool $alert = false): void
    {
        $this->api->answerCallbackQuery((string) $update->callbackId(), $text, $alert);
    }

    /**
     * Put these buttons under the pressed message; null takes them off. Its «⚙️ مدیریت کاربر» stays under them
     * (UserManagement::kept()): a receipt decided, a ticket closed, the customer is still there to manage.
     *
     * @param list<list<array<string, mixed>>>|null $rows
     */
    public function buttons(Update $update, ?array $rows): void
    {
        $this->set((int) $update->chatId(), (int) $update->messageId(), [...$rows ?? [], ...UserManagement::kept(self::rowsOf($update))]);
    }

    /** Nothing is left to decide here: the pressed message loses its buttons (but «⚙️ مدیریت کاربر»); a popup says why. */
    public function dismiss(Update $update, string $why): void
    {
        $this->buttons($update, null);
        $this->answer($update, $why, alert: true);
    }

    /**
     * The customer is gone: the pressed message loses the «⚙️ مدیریت کاربر» pressed, its other buttons stay — in
     * Telegram and in its report's record, which a follow-up clearing its buttons keeps from (ReportSender); a popup
     * says why.
     */
    public function forget(Update $update, string $why): void
    {
        $chatId = (int) $update->chatId();
        $messageId = (int) $update->messageId();
        $data = (string) $update->callbackData();
        $this->set($chatId, $messageId, UserManagement::without(self::rowsOf($update), $data));
        foreach (ReportMessage::query()->where('chat_id', $chatId)->where('message_id', $messageId)->whereNotNull('keyboard')->get() as $report) {
            $report->forceFill(['keyboard' => UserManagement::without($report->keyboard ?? [], $data) ?: null])->save();
        }
        $this->answer($update, $why, alert: true);
    }

    /**
     * The buttons under the pressed message, as Telegram sent them with the press.
     *
     * @return list<list<array<string, mixed>>>
     */
    private static function rowsOf(Update $update): array
    {
        $rows = $update->message()['reply_markup']['inline_keyboard'] ?? [];

        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    /**
     * The message of the bot's own the group's message replies to — never its topic's first message, which every
     * message written there replies to (Update::repliedToBot()) —; null otherwise.
     *
     * @return array<string, mixed>|null
     */
    public function botReplied(Update $update): ?array
    {
        return $update->repliedToBot($this->api->botId());
    }

    /**
     * Whoever wrote `$message`, when they manage the shop (admin()) and the group is the one connected now; null after
     * telling the writer why their message does nothing — written anonymously (no account to authorise), by anyone else
     * (`$notAdmin`), or in a former group (FORMER_GROUP).
     *
     * @param array<string, mixed> $message
     */
    public function writer(int $chatId, array $message, string $notAdmin): ?User
    {
        if (isset($message['sender_chat'])) {
            $this->sayUnder($chatId, $message, self::ANONYMOUS);

            return null;
        }

        $admin = $this->admin(is_array($message['from'] ?? null) ? $message['from'] : null);
        $connected = $chatId === $this->state->chatId();
        if ($admin === null || !$connected) {
            $this->sayUnder($chatId, $message, $admin === null ? $notAdmin : self::FORMER_GROUP);

            return null;
        }

        return $admin;
    }

    /**
     * Rewrite the pressed message — the bot's own HTML — with these buttons under it. Words and buttons already as asked
     * are fine; a refusal is logged.
     *
     * @param list<list<array<string, mixed>>> $rows
     */
    public function rewrite(Update $update, string $html, array $rows): void
    {
        $this->rewriteMessage((int) $update->chatId(), (int) $update->messageId(), $html, $rows);
    }

    /**
     * Rewrite a message of the bot's — its own HTML — with these buttons under it, as rewrite() does.
     *
     * @param list<list<array<string, mixed>>> $rows
     */
    public function rewriteMessage(int $chatId, int $messageId, string $html, array $rows): void
    {
        try {
            $this->api->editMessageText($chatId, $messageId, $html, ['reply_markup' => ['inline_keyboard' => $rows]]);
        } catch (TelegramApiException $e) {
            $kept = self::withoutUserLinks($e, $rows);
            if ($kept !== null) {
                $this->rewriteMessage($chatId, $messageId, $html, $kept);

                return;
            }
            $this->logger->info('Message {message} in chat {chat} was not rewritten: {error}', ['message' => $messageId, 'chat' => $chatId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The rows without their buttons that link a Telegram user by id (tg://user?id= — a card's «💬 باز کردن پیوی» for a
     * customer without a @username), when Telegram refused the message as a plain bad request (`$e`: Refusal::BadRequest,
     * which is how it turns down such a link — a user whose privacy forbids it, BUTTON_USER_PRIVACY_RESTRICTED, or one it
     * does not know, BUTTON_USER_INVALID); null for any other refusal (nothing to change, a flood wait, the bot shut out)
     * or rows with no such button — so a message is sent again without them once, never twice.
     *
     * @param list<list<array<string, mixed>>> $rows
     * @return list<list<array<string, mixed>>>|null
     */
    public static function withoutUserLinks(TelegramApiException $e, array $rows): ?array
    {
        if ($e->refusal() !== Refusal::BadRequest) {
            return null;
        }
        $linksUser = static fn(array $button): bool => str_starts_with((string) ($button['url'] ?? ''), 'tg://user');
        $kept = [];
        foreach ($rows as $row) {
            $left = array_values(array_filter($row, static fn(array $button): bool => !$linksUser($button)));
            if ($left !== []) {
                $kept[] = $left;
            }
        }

        return $kept === $rows ? null : $kept;
    }

    /**
     * Set a message's buttons; null takes them off. Buttons already as asked are fine.
     *
     * @param list<list<array<string, mixed>>>|null $rows
     */
    public function set(int $chatId, int $messageId, ?array $rows): void
    {
        try {
            $this->api->editMessageReplyMarkup($chatId, $messageId, ['inline_keyboard' => $rows ?? []]);
        } catch (TelegramApiException $e) {
            $this->logger->info('The buttons of message {message} in chat {chat} stayed: {error}', ['message' => $messageId, 'chat' => $chatId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * The bot's words (plain text — or the bot's own HTML when `$html`) as a reply to `$replyTo` in topic `$thread`; the
     * message's id, or null when Telegram refused it.
     *
     * @param array<string, mixed>|null $markup
     */
    public function say(int $chatId, int $replyTo, ?int $thread, string $text, ?array $markup = null, bool $html = false): ?int
    {
        $options = ['reply_parameters' => ['message_id' => $replyTo, 'allow_sending_without_reply' => true]];
        if ($thread !== null && $thread > 0) {
            $options['message_thread_id'] = $thread;
        }
        if ($markup !== null) {
            $options['reply_markup'] = $markup;
        }

        try {
            $sent = $html ? $this->api->sendMessage($chatId, $text, $options) : $this->api->sendText($chatId, $text, $options);

            return (int) ($sent['message_id'] ?? 0);
        } catch (TelegramApiException $e) {
            $kept = is_array($markup['inline_keyboard'] ?? null) ? self::withoutUserLinks($e, $markup['inline_keyboard']) : null;
            if ($kept !== null) {
                return $this->say($chatId, $replyTo, $thread, $text, ['inline_keyboard' => $kept], $html);
            }
            $this->logger->warning('Could not write in group {chat}: {message}', ['chat' => $chatId, 'message' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Ask the admin who pressed for something typed: `$question` (plain text) under the pressed message, naming them when
     * they have a @username — after a left-to-right mark, or the Persian words before it would show it «sara@» —, with
     * Telegram's reply field open: theirs alone when it names them, anyone's when it does not (Telegram's `selective`
     * would open it for no one). Recorded as `$ref` of `$topic`, so a reply is known by the message it answers.
     */
    public function ask(Update $update, User $admin, Topic $topic, string $ref, string $question, string $placeholder): void
    {
        $chatId = (int) $update->chatId();
        $handle = $admin->handle();
        $text = $question . ($handle === null ? '' : " \u{200E}@" . $handle);
        $promptId = $this->say($chatId, (int) $update->messageId(), self::threadOf($update->message() ?? []), $text, [
            'force_reply' => true,
            ...($handle === null ? [] : ['selective' => true]),
            'input_field_placeholder' => $placeholder,
        ]);
        if ($promptId !== null) {
            ReportMessage::posted($topic, $text, $ref, $chatId, $promptId);
        }
    }

    /**
     * The bot's words as a reply to someone's `$message`, in its topic.
     *
     * @param array<string, mixed> $message
     */
    public function sayUnder(int $chatId, array $message, string $text): void
    {
        $this->say($chatId, (int) ($message['message_id'] ?? 0), self::threadOf($message), $text);
    }
}

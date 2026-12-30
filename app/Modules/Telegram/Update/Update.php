<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Update;

/**
 * Read-only view over one raw Telegram update, with the accessors the handlers need. The bot subscribes to messages,
 * button presses, its own membership changes and the question before a payment in its chat (config/telegram.php), so
 * those are the shapes read here.
 */
final class Update
{
    /**
     * What a message can carry, by Telegram's field names, in the order they are checked: an animation carries a
     * `document` too, so it comes first.
     */
    private const CONTENT = ['animation', 'photo', 'video', 'video_note', 'voice', 'audio', 'sticker', 'live_photo', 'paid_media', 'document', 'poll', 'location', 'contact', 'text'];

    /** The kinds of content that are media — what Telegram cannot edit into a text message. */
    private const MEDIA = ['animation', 'audio', 'document', 'live_photo', 'paid_media', 'photo', 'sticker', 'video', 'video_note', 'voice'];

    /** @param array<string, mixed> $raw */
    public function __construct(public readonly array $raw) {}

    public function id(): int
    {
        return (int) ($this->raw['update_id'] ?? 0);
    }

    /** "message", "callback_query", "my_chat_member", ... */
    public function type(): string
    {
        foreach (array_keys($this->raw) as $key) {
            if ($key !== 'update_id') {
                return (string) $key;
            }
        }

        return 'unknown';
    }

    /** @return array<string, mixed>|null The message — for a button press, the message the button is under. */
    public function message(): ?array
    {
        return self::fields($this->raw['message'] ?? $this->raw['callback_query']['message'] ?? null);
    }

    /** What the message carries, by Telegram's field name ("text", "photo", "document", "voice"…); null for none of them. */
    public function contentKind(): ?string
    {
        $message = $this->message() ?? [];
        foreach (self::CONTENT as $kind) {
            if (isset($message[$kind])) {
                return $kind;
            }
        }

        return null;
    }

    /** Whether the message carries media rather than text: Telegram cannot edit such a message into a text one. */
    public function hasMedia(): bool
    {
        return in_array($this->contentKind(), self::MEDIA, true);
    }

    public function isCallback(): bool
    {
        return isset($this->raw['callback_query']);
    }

    public function isMessage(): bool
    {
        return isset($this->raw['message']);
    }

    /** @return array<string, mixed>|null The sender (the Telegram User). */
    public function from(): ?array
    {
        return self::fields($this->raw['callback_query']['from']
            ?? $this->raw['message']['from']
            ?? $this->raw['my_chat_member']['from']
            ?? $this->raw['pre_checkout_query']['from']
            ?? null);
    }

    public function fromId(): ?int
    {
        $id = $this->from()['id'] ?? null;

        return $id === null ? null : (int) $id;
    }

    /** @return array<string, mixed>|null */
    public function chat(): ?array
    {
        return self::fields($this->message()['chat'] ?? $this->raw['my_chat_member']['chat'] ?? null);
    }

    public function chatId(): ?int
    {
        $id = $this->chat()['id'] ?? null;

        return $id === null ? null : (int) $id;
    }

    /** When the chat sent it (unix seconds); null for a button press, which carries no date of its own. */
    public function sentAt(): ?int
    {
        $date = $this->raw['message']['date'] ?? $this->raw['my_chat_member']['date'] ?? null;

        return is_int($date) ? $date : null;
    }

    public function isPrivateChat(): bool
    {
        return ($this->chat()['type'] ?? null) === 'private';
    }

    /** A group or a supergroup (the report group is one); a channel is neither. */
    public function isGroupChat(): bool
    {
        return in_array($this->chat()['type'] ?? null, ['group', 'supergroup'], true);
    }

    /** What a my_chat_member update says the bot now is in the chat ("member", "kicked" — blocked —, "administrator"…). */
    public function memberStatus(): ?string
    {
        $status = $this->raw['my_chat_member']['new_chat_member']['status'] ?? null;

        return is_string($status) && $status !== '' ? $status : null;
    }

    public function messageId(): ?int
    {
        $id = $this->message()['message_id'] ?? null;

        return $id === null ? null : (int) $id;
    }

    public function text(): ?string
    {
        $text = $this->raw['message']['text'] ?? null;

        return is_string($text) ? $text : null;
    }

    /** The words under a photo or a file the customer sent; null for none. */
    public function caption(): ?string
    {
        $caption = $this->raw['message']['caption'] ?? null;

        return is_string($caption) ? $caption : null;
    }

    public function isCommand(): bool
    {
        $text = $this->text();

        return $text !== null && str_starts_with($text, '/') && strlen($text) > 1;
    }

    /**
     * The message this one replies to, when the bot `$botId` wrote it — never the first message of a topic (the bot's,
     * when it made the topic), which every message written in the topic replies to without its writer replying to
     * anything; null otherwise.
     *
     * @return array<string, mixed>|null
     */
    public function repliedToBot(?int $botId): ?array
    {
        $message = $this->raw['message'] ?? null;
        $replied = is_array($message) ? $message['reply_to_message'] ?? null : null;
        if ($botId === null || !is_array($replied) || (int) ($replied['from']['id'] ?? 0) !== $botId) {
            return null;
        }
        $opensTopic = isset($replied['forum_topic_created'])
            || (($message['is_topic_message'] ?? false) === true && (int) ($replied['message_id'] ?? 0) === (int) ($message['message_thread_id'] ?? 0));

        return $opensTopic ? null : $replied;
    }

    /**
     * Whether a group's update is meant for the bot `$botId` — a press on a button of its, a command, a reply to one of
     * its messages (repliedToBot()) — rather than the group's own talk, all of which an admin of the group is sent.
     */
    public function isForBot(?int $botId): bool
    {
        return $this->isCallback() || $this->isCommand() || $this->repliedToBot($botId) !== null;
    }

    /** The command's name, lower case, without the slash or "@bot" suffix: "start". */
    public function command(): ?string
    {
        $parts = $this->commandParts();

        return $parts === null ? null : strtolower($parts['name']);
    }

    /** The bot a command is addressed to — "amo_bot" for "/start@amo_bot x", as a group writes it — or null for none. */
    public function commandTarget(): ?string
    {
        $target = $this->commandParts()['target'] ?? '';

        return $target === '' ? null : $target;
    }

    /** What follows the command — "ref_k7m2p9qa" for "/start ref_k7m2p9qa", a deep link's parameter — or null. */
    public function commandArgument(): ?string
    {
        $argument = $this->commandParts()['argument'] ?? '';

        return $argument === '' ? null : $argument;
    }

    public function callbackData(): ?string
    {
        $data = $this->raw['callback_query']['data'] ?? null;

        return is_string($data) ? $data : null;
    }

    /**
     * The pressed button's arguments after `$prefix` (CallbackData::args()): "plan:12:srv:3" after "plan:" is
     * ['12', 'srv', '3']; null for a message, or a button under another prefix.
     *
     * @return list<string>|null
     */
    public function callbackArgs(string $prefix): ?array
    {
        $data = $this->callbackData();

        return $data === null ? null : CallbackData::args($data, $prefix);
    }

    public function callbackId(): ?string
    {
        $id = $this->raw['callback_query']['id'] ?? null;

        return is_scalar($id) ? (string) $id : null;
    }

    /** Whether it is about a payment made in Telegram: its question before the money moves, or its word that it moved. */
    public function isPayment(): bool
    {
        return $this->preCheckout() !== null || $this->successfulPayment() !== null;
    }

    /**
     * @return array<string, mixed>|null Telegram's question before it takes a payer's money ({id, from, currency,
     *                                   total_amount, invoice_payload}); it names no chat.
     */
    public function preCheckout(): ?array
    {
        return self::fields($this->raw['pre_checkout_query'] ?? null);
    }

    /**
     * @return array<string, mixed>|null What a message says was paid ({currency, total_amount, invoice_payload,
     *                                   telegram_payment_charge_id, …}).
     */
    public function successfulPayment(): ?array
    {
        return self::fields($this->raw['message']['successful_payment'] ?? null);
    }

    /** @return array<string, mixed>|null The attached photo, its largest size. */
    public function photo(): ?array
    {
        $sizes = $this->raw['message']['photo'] ?? null;

        return is_array($sizes) ? self::fields(end($sizes)) : null;
    }

    /** @return array<string, mixed>|null */
    public function document(): ?array
    {
        return self::fields($this->raw['message']['document'] ?? null);
    }

    /**
     * The picture the message carries: a photo, or a file `$isPicture` judges to be one (a receipt or a ticket's picture
     * sent as a file). Null for a message without one.
     *
     * @param \Closure(array<string, mixed>): bool $isPicture Judges a document
     * @return array{file_id: string, unique_id: string|null, name: string|null}|null The file's Telegram id, the one that is
     *                                                                                the same wherever the file is seen, and its
     *                                                                                name as sent (a file's)
     */
    public function picture(\Closure $isPicture): ?array
    {
        $photo = $this->contentKind() === 'photo' ? $this->photo() : null;
        if ($photo !== null) {
            return ['file_id' => (string) ($photo['file_id'] ?? ''), 'unique_id' => self::uniqueId($photo), 'name' => null];
        }

        $document = $this->contentKind() === 'document' ? $this->document() : null;
        if ($document === null || !$isPicture($document)) {
            return null;
        }

        return ['file_id' => (string) ($document['file_id'] ?? ''), 'unique_id' => self::uniqueId($document), 'name' => isset($document['file_name']) ? (string) $document['file_name'] : null];
    }

    /** @param array<string, mixed> $file */
    private static function uniqueId(array $file): ?string
    {
        return is_string($file['file_unique_id'] ?? null) ? $file['file_unique_id'] : null;
    }

    /** @return array<string, mixed>|null A shared contact card ({phone_number, user_id?, first_name, …}). */
    public function contact(): ?array
    {
        return self::fields($this->raw['message']['contact'] ?? null);
    }

    /** Whether the shared contact is the sender's own number (the "request_contact" button), not one from their address book. */
    public function isOwnContact(): bool
    {
        $contact = $this->contact();

        return $contact !== null && isset($contact['user_id']) && (int) $contact['user_id'] === $this->fromId();
    }

    /**
     * An object of the update, or null for a field that is missing or of another shape: an agent can post anything to
     * its bot's webhook.
     *
     * @return array<string, mixed>|null
     */
    private static function fields(mixed $value): ?array
    {
        return is_array($value) ? $value : null;
    }

    /**
     * A command read the way Telegram marks one: "/name@target argument", the name ending at the first white space.
     *
     * @return array{name: string, target: string, argument: string}|null
     */
    private function commandParts(): ?array
    {
        if (!$this->isCommand() || preg_match('/^\/([^\s@]*)(?:@(\S*))?(?:\s+(.*))?\z/su', trim((string) $this->text()), $match) !== 1) {
            return null;
        }

        return ['name' => $match[1], 'target' => $match[2] ?? '', 'argument' => trim($match[3] ?? '')];
    }
}

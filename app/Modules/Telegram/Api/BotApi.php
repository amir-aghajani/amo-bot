<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Api;

use App\Core\Config\Repository as Config;
use App\Core\Logging\Redact;
use App\Core\Support\Sleeper;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Emoji\PremiumEmojiStatus;
use App\Modules\Telegram\Texts\PlainWording;
use App\Modules\Telegram\Texts\PremiumText;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * Thin client for the Telegram Bot API: one method per call the shop makes, refusals thrown as TelegramApiException.
 * It speaks as the current bot (CurrentBot: the main bot with config.php's token, an agent's with theirs), so the same
 * services serve every shop; forToken() checks a token no bot has yet. Answering a tap and deleting a message never
 * throw, and an edit to what a message already shows counts as done.
 *
 * @see https://core.telegram.org/bots/api
 */
final class BotApi
{
    /** The option a message takes when the links in it should not unfold into a preview (a subscription link, a report). */
    public const NO_LINK_PREVIEW = ['link_preview_options' => ['is_disabled' => true]];

    /** Longest 429 retry_after (seconds) worth sleeping through instead of failing the call — once a call, then it is asked again. */
    public const MAX_FLOOD_WAIT = 5;

    /** The largest file fetched (fileBytes()): the Bot API's own limit — a Bot API server of one's own hands over far larger. */
    public const MAX_DOWNLOAD = 20 * 1024 * 1024;

    /**
     * Seconds a call that uploads a guide's file from disk (sendVideo(), sendAnimation(), an album's uploads, a photo given
     * as a stream, a document given it), or a download to disk, may take at the least: a 50 MB video does not go in the
     * configured timeout of a call that carries words. More as its bytes grow (uploadTimeout()).
     */
    public const UPLOAD_TIMEOUT = 150.0;

    /** Bytes a second an upload or a download is counted on at the least (uploadTimeout()): a slow host's way to Telegram. */
    public const TRANSFER_RATE = 128 * 1024;

    /**
     * Seconds the answer to a pre-checkout query may take: Telegram drops the payment ten seconds after it asked, and an
     * answer that late is worth nothing.
     */
    public const PRE_CHECKOUT_TIMEOUT = 4.0;

    /** The most transactions getStarTransactions() answers at once. */
    public const STAR_TRANSACTIONS = 100;

    /** The most seconds one upload may take, however big: an album of ten 50 MB videos is not waited on for an hour. */
    public const MAX_UPLOAD_TIMEOUT = 900.0;

    /**
     * Seconds a long poll's answer may still be read after its own timeout. The poller only moves its polls between
     * batches, and curl counts time from the request's start: without this slack a poll answered while a batch waited
     * on a panel would fail with its answer unread.
     */
    public const LONG_POLL_SLACK = 60;

    /**
     * How every request goes: Telegram's refusals read from its envelope rather than thrown on a 4xx, and a redirect never
     * followed — the token is in the address's path, and goes to the Bot API's own address alone.
     */
    private const REQUEST = ['http_errors' => false, 'allow_redirects' => false];

    /** A premium emoji in a text or a caption: its tag, the plain emoji inside it (`$1`). */
    private const PREMIUM_EMOJI = '~<tg-emoji\b[^>]*>(.*?)</tg-emoji\s*>~is';

    private readonly string $apiUrl;

    /** A token this client speaks with whatever the current bot (forToken()). */
    private ?string $fixedToken = null;

    /**
     * @param \Closure(): string $mainToken The main bot's token, read per call (the settings screen may rewrite it)
     * @param PremiumEmojiStatus|null $premiumEmoji Remembers whether premium emoji go through; without it a message is still resent plain
     */
    public function __construct(
        private readonly ClientInterface $http,
        private readonly \Closure $mainToken,
        string $apiUrl,
        private readonly Sleeper $sleeper,
        private readonly ?PremiumEmojiStatus $premiumEmoji = null,
    ) {
        $this->apiUrl = rtrim($apiUrl, '/');
    }

    /** The shop's client: the main bot's token is the configuration's (config.php's TELEGRAM_BOT_TOKEN). */
    public static function fromConfig(ClientInterface $http, Config $config, Sleeper $sleeper, PremiumEmojiStatus $premiumEmoji): self
    {
        return new self($http, static fn(): string => (string) $config->get('telegram.token', ''), (string) $config->get('telegram.api_url'), $sleeper, $premiumEmoji);
    }

    /**
     * The longest one call can take with a `$timeout` per request: the request, a flood wait, and the request again —
     * what a lease on work that calls Telegram is sized by, so nobody takes it over mid-call.
     */
    public static function longestCall(float $timeout): int
    {
        return 2 * (int) ceil($timeout) + self::MAX_FLOOD_WAIT;
    }

    /** A client that speaks with this token, which no bot has yet (an agent's, checked before it is kept). */
    public function forToken(string $token): self
    {
        $client = new self($this->http, $this->mainToken, $this->apiUrl, $this->sleeper);
        $client->fixedToken = $token;

        return $client;
    }

    /** The same client over another HTTP client — the poller's, whose requests it drives itself (getUpdatesAsync()). */
    public function withHttp(ClientInterface $http): self
    {
        return new self($http, $this->mainToken, $this->apiUrl, $this->sleeper, $this->premiumEmoji);
    }

    /** Whether the bot it speaks as has a token at all. */
    public function hasToken(): bool
    {
        return $this->token() !== '';
    }

    /** The bot's own user id — the number in front of the ":" of its token; null without a token. */
    public function botId(): ?int
    {
        return BotToken::botId($this->token());
    }

    /** @return array<string, mixed> The bot itself, as Telegram describes it: id, username, first_name, can_join_groups… */
    public function getMe(): array
    {
        return (array) $this->call('getMe');
    }

    /**
     * Who the bot is (getMe): its id, @username without the "@" ('' without one) and the name Telegram shows for it.
     *
     * @return array{id: int, username: string, name: string}
     */
    public function identity(): array
    {
        $me = $this->getMe();

        return [
            'id' => (int) ($me['id'] ?? 0),
            'username' => (string) ($me['username'] ?? ''),
            'name' => mb_substr(trim((string) ($me['first_name'] ?? '')), 0, Limits::TITLE),
        ];
    }

    /**
     * @param int|string $chatId A chat id or "@username"
     * @return array<string, mixed> The Chat object (id, type, title, username?, invite_link? …)
     */
    public function getChat(int|string $chatId): array
    {
        return (array) $this->call('getChat', ['chat_id' => $chatId]);
    }

    /**
     * @return array<string, mixed> The ChatMember object; `status` is creator/administrator/member/restricted/left/kicked
     */
    public function getChatMember(int|string $chatId, int $userId): array
    {
        return (array) $this->call('getChatMember', ['chat_id' => $chatId, 'user_id' => $userId]);
    }

    /** A fresh primary invite link for a chat the bot administers (needs the "invite users" right). */
    public function exportChatInviteLink(int|string $chatId): string
    {
        return (string) $this->call('exportChatInviteLink', ['chat_id' => $chatId]);
    }

    /**
     * A message in Telegram HTML, like every text the bot words.
     *
     * @param array<string, mixed> $options Any sendMessage parameter (reply_markup, reply_parameters, ...)
     * @return array<string, mixed> The message sent
     */
    public function sendMessage(int|string $chatId, string $text, array $options = []): array
    {
        return (array) $this->call('sendMessage', ['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'HTML'] + $options);
    }

    /**
     * A message shown exactly as written, no markup parsed (words that are not the bot's own HTML).
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed> The message sent
     */
    public function sendText(int|string $chatId, string $text, array $options = []): array
    {
        return (array) $this->call('sendMessage', ['chat_id' => $chatId, 'text' => $text] + $options);
    }

    /** @param array<string, mixed> $options */
    public function editMessageText(int|string $chatId, int $messageId, string $text, array $options = []): void
    {
        $this->edit('editMessageText', ['chat_id' => $chatId, 'message_id' => $messageId, 'text' => $text, 'parse_mode' => 'HTML'] + $options);
    }

    /**
     * Replace only the buttons under a message; its text or media stays. An empty keyboard takes them off.
     *
     * @param array<string, mixed> $replyMarkup
     */
    public function editMessageReplyMarkup(int|string $chatId, int $messageId, array $replyMarkup): void
    {
        $this->edit('editMessageReplyMarkup', ['chat_id' => $chatId, 'message_id' => $messageId, 'reply_markup' => $replyMarkup]);
    }

    /**
     * Replace a message's content with a picture (a text message can become a photo one since Bot API 10.3); takes the
     * same options as sendPhoto().
     *
     * @param array<string, mixed> $options caption, reply_markup
     */
    public function editMessageMedia(int|string $chatId, int $messageId, string $bytes, string $filename, array $options = []): void
    {
        $media = ['type' => 'photo', 'media' => 'attach://photo', 'parse_mode' => 'HTML'];
        if (array_key_exists('caption', $options)) {
            $media['caption'] = $options['caption'];
            unset($options['caption']);
        }

        $this->edit('editMessageMedia', ['chat_id' => $chatId, 'message_id' => $messageId, 'media' => $media] + $options, ['photo' => [$bytes, $filename]]);
    }

    /** Take a message off a chat; false when Telegram would not (older than 48 hours, gone already) — never thrown. */
    public function deleteMessage(int|string $chatId, int $messageId): bool
    {
        try {
            $this->call('deleteMessage', ['chat_id' => $chatId, 'message_id' => $messageId]);

            return true;
        } catch (TelegramApiException) {
            return false;
        }
    }

    /**
     * Answer a tap: stop its spinner, with a toast or (`$alert`) a popup cut to Telegram's 200 units. False when Telegram
     * refused (a tap too old, Telegram out of reach) — never thrown: what most taps did shows in the chat anyway, and a
     * caller whose words show nowhere else sends them in a message (Handlers\OnlinePaymentHandler, Dispatcher::
     * reportFailure()).
     */
    public function answerCallbackQuery(string $callbackQueryId, ?string $text = null, bool $alert = false): bool
    {
        try {
            $this->call('answerCallbackQuery', [
                'callback_query_id' => $callbackQueryId,
                // A notice draws no premium emoji: each one's plain emoji (PlainWording).
                'text' => $text === null ? null : Limits::cut(PlainWording::shown($text), Limits::POPUP),
                'show_alert' => $alert,
            ]);

            return true;
        } catch (TelegramApiException) {
            return false;
        }
    }

    /**
     * A file's bytes by its file id; null when Telegram offers no download, or its size — as Telegram knows it (never as
     * an update claims it), or as the download's headers declare it — is over `$maxBytes`.
     *
     * @throws TelegramApiException
     */
    public function fileBytes(string $fileId, int $maxBytes = self::MAX_DOWNLOAD): ?string
    {
        $file = $this->getFile($fileId);
        $path = (string) ($file['file_path'] ?? '');
        if ($path === '' || (int) ($file['file_size'] ?? 0) > $maxBytes) {
            return null;
        }
        $response = $this->download($path, $maxBytes);

        return $response === null ? null : (string) $response->getBody();
    }

    /** @return array<string, mixed> The File object; `file_path` is what download() takes (valid for about an hour). */
    private function getFile(string $fileId): array
    {
        return (array) $this->call('getFile', ['file_id' => $fileId]);
    }

    /**
     * The file behind a path getFile() gave; null when its headers declare more than `$maxBytes` (stopped before its body).
     *
     * @param array<string, mixed> $options Guzzle request options of the caller's own (`timeout`, `sink`)
     * @throws TelegramApiException with no error code: the download is not an API call Telegram describes
     */
    private function download(string $filePath, int $maxBytes, array $options = []): ?ResponseInterface
    {
        $token = $this->requireToken();
        $tooBig = false;

        try {
            $response = $this->http->request('GET', "{$this->apiUrl}/file/bot{$token}/" . ltrim($filePath, '/'), self::REQUEST + $options + [
                'on_headers' => static function (ResponseInterface $response) use ($maxBytes, &$tooBig): void {
                    if ((int) $response->getHeaderLine('Content-Length') > $maxBytes) {
                        $tooBig = true;

                        throw new \LengthException('The download is larger than it may be.');
                    }
                },
            ]);
        } catch (GuzzleException $e) {
            if ($tooBig) {
                return null;
            }

            throw new TelegramApiException('Telegram file download failed: ' . Redact::text($e->getMessage()), 0, [], $e);
        }
        if ($response->getStatusCode() !== 200) {
            // A sink's handle is let go of, so its file can be deleted on Windows.
            $response->getBody()->close();

            throw new TelegramApiException(self::isRedirect($response) ? self::redirected('file download', $response) : "Telegram file download failed (HTTP {$response->getStatusCode()}).");
        }

        return $response;
    }

    /**
     * Send a copy of any message (text, media, formatting) to another chat; returns the new message id.
     *
     * @param array<string, mixed> $options Any copyMessage parameter (message_thread_id, caption + parse_mode, reply_parameters…)
     */
    public function copyMessage(int|string $chatId, int|string $fromChatId, int $messageId, array $options = []): int
    {
        $result = (array) $this->call('copyMessage', ['chat_id' => $chatId, 'from_chat_id' => $fromChatId, 'message_id' => $messageId] + $options);

        return (int) ($result['message_id'] ?? 0);
    }

    /**
     * Forward a message as it is — "Forwarded from" its first sender (a channel post the admin forwarded keeps its
     * channel). A forward takes no buttons of its own. Returns the new message's id.
     */
    public function forwardMessage(int|string $chatId, int|string $fromChatId, int $messageId): int
    {
        $result = (array) $this->call('forwardMessage', ['chat_id' => $chatId, 'from_chat_id' => $fromChatId, 'message_id' => $messageId]);

        return (int) ($result['message_id'] ?? 0);
    }

    /** Pin a message in a chat — quietly: the customer gets no second notification for the pin. */
    public function pinChatMessage(int|string $chatId, int $messageId): void
    {
        $this->call('pinChatMessage', ['chat_id' => $chatId, 'message_id' => $messageId, 'disable_notification' => true]);
    }

    /** Unpin that one message (and no other pinned there). */
    public function unpinChatMessage(int|string $chatId, int $messageId): void
    {
        $this->call('unpinChatMessage', ['chat_id' => $chatId, 'message_id' => $messageId]);
    }

    /**
     * Show the chat what is on its way — `$action` one of Telegram's: upload_photo, upload_video, upload_document… —, a
     * few seconds or until a message comes; refused at once for a chat that blocked the bot (a guide's upload, unmade).
     */
    public function sendChatAction(int|string $chatId, string $action): void
    {
        $this->call('sendChatAction', ['chat_id' => $chatId, 'action' => $action]);
    }

    /**
     * A topic in a forum supergroup (the bot needs the "manage topics" right there): its name (Limits::TITLE characters
     * at most), the icon colour — one of the six Telegram allows — and optionally a custom emoji icon from
     * getForumTopicIconStickers().
     *
     * @return array<string, mixed> The ForumTopic: message_thread_id, name, icon_color, icon_custom_emoji_id?
     */
    public function createForumTopic(int|string $chatId, string $name, int $iconColor, ?string $iconCustomEmojiId = null): array
    {
        return (array) $this->call('createForumTopic', [
            'chat_id' => $chatId,
            'name' => $name,
            'icon_color' => $iconColor,
            'icon_custom_emoji_id' => $iconCustomEmojiId,
        ]);
    }

    /** Open a closed topic again (the "manage topics" right, unless the bot made it). */
    public function reopenForumTopic(int|string $chatId, int $messageThreadId): void
    {
        $this->call('reopenForumTopic', ['chat_id' => $chatId, 'message_thread_id' => $messageThreadId]);
    }

    /**
     * Premium (custom) emoji by their ids — at most Limits::CUSTOM_EMOJI_IDS at once.
     *
     * @param list<string> $ids
     * @return list<array<string, mixed>> Their Sticker objects (`custom_emoji_id`, `emoji`, `thumbnail`, …)
     */
    public function getCustomEmojiStickers(array $ids): array
    {
        return self::stickers($this->call('getCustomEmojiStickers', ['custom_emoji_ids' => array_values($ids)]));
    }

    /** @return list<array<string, mixed>> The custom emoji stickers any topic may take as its icon (`emoji`, `custom_emoji_id`, …). */
    public function getForumTopicIconStickers(): array
    {
        return self::stickers($this->call('getForumTopicIconStickers'));
    }

    /**
     * A file sent as a document — its bytes, or a stream read as it uploads (a backup on disk, never whole in memory) —,
     * uploaded as multipart; the caption is HTML like every text. Telegram takes at most 50 MB from a bot.
     *
     * @param array<string, mixed> $options sendDocument options (caption, message_thread_id…)
     * @param float|null $timeout Seconds the upload may take (uploadTimeout() for a guide's file); null for the configured timeout
     * @return array<string, mixed> The message sent
     */
    public function sendDocument(int|string $chatId, string|StreamInterface $bytes, string $filename, array $options = [], ?float $timeout = null): array
    {
        return (array) $this->call('sendDocument', ['chat_id' => $chatId, 'parse_mode' => 'HTML'] + $options, ['document' => [$bytes, $filename]], $timeout);
    }

    /**
     * A picture — made on the fly (bytes), or a file on disk read as it uploads (a stream, within uploadTimeout()) —,
     * uploaded as multipart; the caption is HTML like every text.
     *
     * @param array<string, mixed> $options sendPhoto options (caption, reply_markup, reply_parameters…)
     * @return array<string, mixed> The message sent
     */
    public function sendPhoto(int|string $chatId, string|StreamInterface $bytes, string $filename, array $options = []): array
    {
        return (array) $this->call('sendPhoto', ['chat_id' => $chatId, 'parse_mode' => 'HTML'] + $options, ['photo' => [$bytes, $filename]], $bytes instanceof StreamInterface ? self::uploadTimeout((int) $bytes->getSize()) : null);
    }

    /**
     * Seconds a call carrying `$bytes` of files from disk may take: UPLOAD_TIMEOUT at the least, their time at
     * TRANSFER_RATE past that, MAX_UPLOAD_TIMEOUT at most.
     */
    public static function uploadTimeout(int $bytes): float
    {
        return min(self::MAX_UPLOAD_TIMEOUT, max(self::UPLOAD_TIMEOUT, ceil($bytes / self::TRANSFER_RATE)));
    }

    /**
     * Send a photo Telegram keeps, by its file id (nothing uploaded); the caption is HTML.
     *
     * @param array<string, mixed> $options sendPhoto options (caption, reply_markup…)
     * @return array<string, mixed> The message sent
     */
    public function sendPhotoById(int|string $chatId, string $fileId, array $options = []): array
    {
        return (array) $this->call('sendPhoto', ['chat_id' => $chatId, 'photo' => $fileId, 'parse_mode' => 'HTML'] + $options);
    }

    /**
     * A video file on disk, read as it uploads (never whole in memory, within uploadTimeout()), playable as it loads
     * (`supports_streaming`); the caption is HTML. Telegram takes at most 50 MB from a bot.
     *
     * @param array<string, mixed> $options sendVideo options (caption, reply_markup…)
     * @return array<string, mixed> The message sent
     */
    public function sendVideo(int|string $chatId, StreamInterface $video, string $filename, array $options = []): array
    {
        return (array) $this->call('sendVideo', ['chat_id' => $chatId, 'parse_mode' => 'HTML', 'supports_streaming' => true] + $options, ['video' => [$video, $filename]], self::uploadTimeout((int) $video->getSize()));
    }

    /**
     * Send a video Telegram keeps, by its file id (nothing uploaded); the caption is HTML.
     *
     * @param array<string, mixed> $options sendVideo options (caption, reply_markup…)
     * @return array<string, mixed> The message sent
     */
    public function sendVideoById(int|string $chatId, string $fileId, array $options = []): array
    {
        return (array) $this->call('sendVideo', ['chat_id' => $chatId, 'video' => $fileId, 'parse_mode' => 'HTML', 'supports_streaming' => true] + $options);
    }

    /**
     * A GIF (a GIF, or a silent MP4) file on disk, read as it uploads (within uploadTimeout()); the caption is HTML.
     *
     * @param array<string, mixed> $options sendAnimation options (caption, reply_markup…)
     * @return array<string, mixed> The message sent
     */
    public function sendAnimation(int|string $chatId, StreamInterface $animation, string $filename, array $options = []): array
    {
        return (array) $this->call('sendAnimation', ['chat_id' => $chatId, 'parse_mode' => 'HTML'] + $options, ['animation' => [$animation, $filename]], self::uploadTimeout((int) $animation->getSize()));
    }

    /**
     * Send a GIF Telegram keeps, by its file id (nothing uploaded); the caption is HTML.
     *
     * @param array<string, mixed> $options sendAnimation options (caption, reply_markup…)
     * @return array<string, mixed> The message sent
     */
    public function sendAnimationById(int|string $chatId, string $fileId, array $options = []): array
    {
        return (array) $this->call('sendAnimation', ['chat_id' => $chatId, 'animation' => $fileId, 'parse_mode' => 'HTML'] + $options);
    }

    /**
     * Send a file Telegram keeps as a document, by its file id (nothing uploaded); the caption is HTML.
     *
     * @param array<string, mixed> $options sendDocument options (caption, reply_markup…)
     * @return array<string, mixed> The message sent
     */
    public function sendDocumentById(int|string $chatId, string $fileId, array $options = []): array
    {
        return (array) $this->call('sendDocument', ['chat_id' => $chatId, 'document' => $fileId, 'parse_mode' => 'HTML'] + $options);
    }

    /**
     * An album: 2 to 10 photos and videos (InputMediaPhoto, InputMediaVideo: `type`, `media`, `caption`…) sent as one
     * message group — each `media` a file id Telegram keeps, or `attach://<name>` naming one of `$files`, a file on disk
     * read as it uploads (the call then within uploadTimeout() of them all). Every caption is HTML. An album takes no
     * buttons.
     *
     * @param list<array<string, mixed>> $media
     * @param array<string, array{StreamInterface, string}> $files Upload parts the media name: name => [stream, filename]
     * @param array<string, mixed> $options sendMediaGroup options (reply_parameters…)
     * @return list<array<string, mixed>> The messages sent, in the album's order
     */
    public function sendMediaGroup(int|string $chatId, array $media, array $files = [], array $options = []): array
    {
        $media = array_map(static fn(array $item): array => $item + ['parse_mode' => 'HTML'], array_values($media));
        $bytes = array_sum(array_map(static fn(array $file): int => (int) $file[0]->getSize(), $files));
        $result = $this->call('sendMediaGroup', ['chat_id' => $chatId, 'media' => $media] + $options, $files, $files === [] ? null : self::uploadTimeout($bytes));

        return is_array($result) ? array_values(array_filter($result, is_array(...))) : [];
    }

    /**
     * A file Telegram keeps, by its file id, written to `$path` as it downloads (the transport's `sink`: never whole in
     * memory), whole or not at all — a temporary file beside it, renamed over it; nothing left behind otherwise. False,
     * nothing written, when Telegram offers no download (a file past the Bot API's 20 MB) or its size is over `$maxBytes`:
     * as Telegram knows it, as the download's headers declare it (stopped before its body), or as it came.
     *
     * @throws TelegramApiException when Telegram cannot be asked, or the download fails or cannot be written
     */
    public function downloadTo(string $fileId, string $path, int $maxBytes = self::MAX_DOWNLOAD): bool
    {
        $file = $this->getFile($fileId);
        $filePath = (string) ($file['file_path'] ?? '');
        $declared = (int) ($file['file_size'] ?? 0);
        if ($filePath === '' || $declared > $maxBytes) {
            return false;
        }
        if (!is_dir(dirname($path))) {
            throw new TelegramApiException('The downloaded file could not be written.');
        }
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.part';

        try {
            $response = $this->download($filePath, $maxBytes, [
                'timeout' => self::uploadTimeout($declared > 0 ? $declared : $maxBytes),
                'sink' => $temporary,
            ]);
            if ($response === null) {
                return false;
            }
            // The sink's handle let go of first: a file still open is not renamed on Windows.
            $response->getBody()->close();
            clearstatcache(true, $temporary);
            $size = is_file($temporary) ? @filesize($temporary) : false;
            if ($size === false) {
                throw new TelegramApiException('The downloaded file could not be written.');
            }
            if ($size > $maxBytes) {
                return false;
            }
            if (!@rename($temporary, $path)) {
                throw new TelegramApiException('The downloaded file could not be written.');
            }

            return true;
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * A link that opens Telegram's own payment sheet for `$stars` whole Telegram Stars, paid to the bot. Telegram ends no
     * such link and lets anyone pay it, any number of times: what limits it is answerPreCheckoutQuery().
     *
     * @param string $title 1 to 32 characters, shown to the payer as `$description` (1 to 255) is
     * @param string $payload The bot's own id of it, 1 to 128 bytes: never shown, named by all that Telegram says of its payments
     */
    public function createInvoiceLink(string $title, string $description, string $payload, int $stars): string
    {
        $link = $this->call('createInvoiceLink', [
            'title' => $title,
            'description' => $description,
            'payload' => $payload,
            'currency' => 'XTR',
            'prices' => [['label' => $title, 'amount' => $stars]],
        ]);

        return is_string($link) ? $link : throw new TelegramApiException('Telegram answered createInvoiceLink without a link.');
    }

    /**
     * Let a payment go through (`$refusal` null), or refuse it with the words Telegram shows the payer: one request of
     * PRE_CHECKOUT_TIMEOUT at the most. A flood wait is not waited out — asked again after it, the answer would be too late.
     */
    public function answerPreCheckoutQuery(string $queryId, ?string $refusal): void
    {
        $this->request('answerPreCheckoutQuery', ['pre_checkout_query_id' => $queryId, 'ok' => $refusal === null, 'error_message' => $refusal], [], self::PRE_CHECKOUT_TIMEOUT, patient: false);
    }

    /**
     * The bot's Telegram Star transactions after its first `$offset`, the oldest first: STAR_TRANSACTIONS at most, none past
     * the last. A sale has a `source`; a refund the same `id` and a `receiver`.
     *
     * @return list<array<string, mixed>> StarTransaction objects
     */
    public function getStarTransactions(int $offset): array
    {
        $result = $this->call('getStarTransactions', ['offset' => $offset, 'limit' => self::STAR_TRANSACTIONS]);
        $transactions = is_array($result) ? $result['transactions'] ?? null : null;

        return is_array($transactions) && array_is_list($transactions)
            ? array_values(array_filter($transactions, is_array(...)))
            : throw new TelegramApiException('Telegram answered getStarTransactions without a list.');
    }

    /**
     * getUpdates without waiting, for the poller (one long poll open per bot). The promise is fulfilled with the updates
     * or rejected with a TelegramApiException.
     *
     * @param list<string> $allowedUpdates
     * @return PromiseInterface Fulfilled with list<array<string, mixed>>
     */
    public function getUpdatesAsync(int $offset = 0, int $timeout = 30, array $allowedUpdates = []): PromiseInterface
    {
        $token = $this->requireToken();
        $options = [
            'form_params' => self::encode(['offset' => $offset, 'timeout' => $timeout, 'limit' => 100, 'allowed_updates' => $allowedUpdates]),
            'timeout' => $timeout + self::LONG_POLL_SLACK,
        ] + self::REQUEST;

        return $this->http->requestAsync('POST', "{$this->apiUrl}/bot{$token}/getUpdates", $options)->then(
            static fn(ResponseInterface $response): array => array_values((array) self::unwrap('getUpdates', self::decode('getUpdates', $response))),
            static function (mixed $reason): never {
                throw $reason instanceof TelegramApiException
                    ? $reason
                    : new TelegramApiException('Telegram request getUpdates failed: ' . ($reason instanceof \Throwable ? Redact::text($reason->getMessage()) : 'unknown'), 0, [], $reason instanceof \Throwable ? $reason : null);
            },
        );
    }

    /**
     * @param list<string> $allowedUpdates
     * @param int|null $maxConnections The most calls Telegram makes to the webhook at once; null for its default (40)
     */
    public function setWebhook(string $url, ?string $secretToken = null, array $allowedUpdates = [], bool $dropPending = false, ?int $maxConnections = null): void
    {
        $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secretToken,
            'allowed_updates' => $allowedUpdates,
            'drop_pending_updates' => $dropPending,
            'max_connections' => $maxConnections,
        ]);
    }

    /** Take the bot's webhook down; `$dropPending` drops the updates queued meanwhile. */
    public function deleteWebhook(bool $dropPending = false): void
    {
        $this->call('deleteWebhook', ['drop_pending_updates' => $dropPending]);
    }

    /** @return array<string, mixed> */
    public function getWebhookInfo(): array
    {
        return (array) $this->call('getWebhookInfo');
    }

    /**
     * The bot's menu button beside every private chat's message box: `{type: web_app, text, web_app: {url}}` opens a mini
     * app, `{type: default}` gives Telegram's own back.
     *
     * @param array<string, mixed> $menuButton
     */
    public function setChatMenuButton(array $menuButton): void
    {
        $this->call('setChatMenuButton', ['menu_button' => $menuButton]);
    }

    /**
     * The bot's menu button as private chats have it now, in setChatMenuButton()'s shape — `{type: commands}` too, which
     * the shop may have set at @BotFather.
     *
     * @return array<string, mixed>
     */
    public function getChatMenuButton(): array
    {
        return (array) $this->call('getChatMenuButton');
    }

    /**
     * One Bot API call (arrays as JSON, multipart with files; a short flood wait honoured once). A message with premium
     * emoji carries no more than Telegram draws in one (capped()); refused while it carries them, it is sent again with
     * plain emoji and buttons without icons, so a customer never loses a message to an emoji. Refused over the emoji
     * themselves — only allowed while the bot's owner has Telegram Premium —, the "no" is remembered for a while
     * (PremiumEmojiStatus) so later messages go plain at once; taken, what Telegram kept of them is learned (learn()). A
     * button label's leading premium emoji (a bot text's, PlainWording) goes as the button's icon — plain, in the label,
     * when the message goes plain.
     *
     * @param array<string, mixed> $params
     * @param array<string, array{string|StreamInterface, string}> $files Upload parts: field name => [bytes or a stream, filename]
     * @param float|null $timeout Seconds the call may take (UPLOAD_TIMEOUT for a file from disk); null for the configured timeout
     * @throws TelegramApiException
     */
    private function call(string $method, array $params = [], array $files = [], ?float $timeout = null): mixed
    {
        $plain = self::withoutPremiumEmoji($params);
        if ($plain !== null && $this->premiumEmoji?->refusedLately() === true) {
            return $this->request($method, $plain, $files, $timeout);
        }

        $capped = self::capped($params);
        try {
            $result = $this->request($method, self::withIcons($capped), $files, $timeout);
        } catch (TelegramApiException $e) {
            // Refused over its premium emoji — or refused at all (a 400) while it carries some, which may be why: sent plain
            // once. Only the first says the bot may not send them. An edit to what the message shows already is no
            // refusal: plain, it would change the message.
            if ($plain === null || $e->errorCode !== 400 || $e->is(Refusal::NotModified)) {
                throw $e;
            }

            $result = $this->request($method, $plain, $files, $timeout);
            if ($e->is(Refusal::CustomEmoji)) {
                $this->premiumEmoji?->record(false);
            }

            return $result;
        }

        if ($plain !== null) {
            $this->learn($method, $capped, $result);
        }

        return $result;
    }

    /**
     * What a message sent with premium emoji tells: Telegram keeps them (custom_emoji entities) while the bot may send them
     * and drops them silently while it may not — learned (PremiumEmojiStatus) as it changes, in the chats Telegram lets a
     * bot send them to at all (private, group, supergroup). A "yes" from any of them; a "no" — which sends every message
     * plain for a while — only from a new message to a private chat, the one place a drop is known to mean it (/emoji's
     * own copy): an edit, a caption or a group's message dropping them says too little to turn them off for the shop.
     *
     * @param array<string, mixed> $params
     */
    private function learn(string $method, array $params, mixed $result): void
    {
        // Words Telegram reads as HTML alone: shown as typed, a tag's words are no premium emoji it could drop.
        $media = is_array($params['media'] ?? null) ? $params['media'] : [];
        $words = ($params['parse_mode'] ?? null) === 'HTML' ? $params['text'] ?? $params['caption'] ?? null : null;
        $words ??= ($media['parse_mode'] ?? null) === 'HTML' ? $media['caption'] ?? null : null;
        if ($this->premiumEmoji === null || !is_array($result) || !is_string($words) || stripos($words, '<tg-emoji') === false
            || !in_array($result['chat']['type'] ?? null, ['private', 'group', 'supergroup'], true)) {
            return;
        }

        $kept = PremiumEmojiStatus::kept($result);
        if (!$kept && ($method !== 'sendMessage' || ($result['chat']['type'] ?? null) !== 'private')) {
            return;
        }
        if ($kept ? ($this->premiumEmoji->current()['ok'] ?? null) !== true : !$this->premiumEmoji->refusedLately()) {
            $this->premiumEmoji->record($kept);
        }
    }

    /**
     * The parameters with no more premium emoji in a text or a caption — a picture's inside its media too — than Telegram
     * draws in one message (Limits::CUSTOM_EMOJI): the rest their plain emoji — as is one whose id Telegram does not read
     * (PremiumText::isId()), kept in a wording from before that rule: it would refuse the whole message.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function capped(array $params): array
    {
        $cap = static function (mixed $words): mixed {
            if (!is_string($words) || stripos($words, '<tg-emoji') === false) {
                return $words;
            }
            $count = 0;

            return preg_replace_callback(self::PREMIUM_EMOJI, static function (array $tag) use (&$count): string {
                $id = preg_match('/\semoji-id\s*=\s*["\']?([^"\'\s>]*)/i', $tag[0], $found) === 1 ? $found[1] : null;

                return PremiumText::isId($id) && ++$count <= Limits::CUSTOM_EMOJI ? $tag[0] : $tag[1];
            }, $words) ?? $words;
        };

        foreach (['text', 'caption'] as $key) {
            if (array_key_exists($key, $params)) {
                $params[$key] = $cap($params[$key]);
            }
        }

        return self::mapMediaCaptions($params, $cap);
    }

    /**
     * The parameters with `$map` applied to the caption of their media: the one item an edit sends, or each of an album's
     * (sendMediaGroup) — each item its own message.
     *
     * @param array<string, mixed> $params
     * @param \Closure(mixed): mixed $map
     * @return array<string, mixed>
     */
    private static function mapMediaCaptions(array $params, \Closure $map): array
    {
        if (!isset($params['media']) || !is_array($params['media'])) {
            return $params;
        }
        if (!array_is_list($params['media'])) {
            if (array_key_exists('caption', $params['media'])) {
                $params['media']['caption'] = $map($params['media']['caption']);
            }

            return $params;
        }
        foreach ($params['media'] as $i => $item) {
            if (is_array($item) && array_key_exists('caption', $item)) {
                $params['media'][$i]['caption'] = $map($item['caption']);
            }
        }

        return $params;
    }

    /**
     * An edit to what the message shows already is done, not refused.
     *
     * @param array<string, mixed> $params
     * @param array<string, array{string|StreamInterface, string}> $files
     */
    private function edit(string $method, array $params, array $files = []): void
    {
        try {
            $this->call($method, $params, $files);
        } catch (TelegramApiException $e) {
            if (!$e->is(Refusal::NotModified)) {
                throw $e;
            }
        }
    }

    /**
     * The parameters with each button label's leading premium emoji as the button's icon (PlainWording::icons()).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private static function withIcons(array $params): array
    {
        if (isset($params['reply_markup']) && is_array($params['reply_markup'])) {
            $params['reply_markup'] = PlainWording::icons($params['reply_markup']) ?? $params['reply_markup'];
        }

        return $params;
    }

    /**
     * The parameters with every premium emoji replaced by its plain emoji — a button label's too — and the icons taken off
     * the buttons; null when they carry none.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private static function withoutPremiumEmoji(array $params): ?array
    {
        $changed = false;
        $plain = static function (mixed $value) use (&$changed): mixed {
            if (!is_string($value) || stripos($value, '<tg-emoji') === false) {
                return $value;
            }
            $changed = true;

            return (string) preg_replace(self::PREMIUM_EMOJI, '$1', $value);
        };

        foreach (['text', 'caption'] as $key) {
            if (array_key_exists($key, $params)) {
                $params[$key] = $plain($params[$key]);
            }
        }
        $params = self::mapMediaCaptions($params, $plain);
        if (isset($params['reply_markup']) && is_array($params['reply_markup'])) {
            $labels = PlainWording::plainLabels($params['reply_markup']);
            if ($labels !== null) {
                $params['reply_markup'] = $labels;
                $changed = true;
            }
            foreach (['inline_keyboard', 'keyboard'] as $kind) {
                foreach (is_array($params['reply_markup'][$kind] ?? null) ? $params['reply_markup'][$kind] : [] as $r => $row) {
                    foreach (is_array($row) ? $row : [] as $b => $button) {
                        if (is_array($button) && array_key_exists('icon_custom_emoji_id', $button)) {
                            unset($params['reply_markup'][$kind][$r][$b]['icon_custom_emoji_id']);
                            $changed = true;
                        }
                    }
                }
            }
        }

        return $changed ? $params : null;
    }

    /**
     * One request as asked, with its short flood wait — unless it is not `$patient`: refused then, as after a long one.
     *
     * @param array<string, mixed> $params
     * @param array<string, array{string|StreamInterface, string}> $files
     * @throws TelegramApiException
     */
    private function request(string $method, array $params, array $files, ?float $timeout = null, bool $patient = true): mixed
    {
        $token = $this->requireToken();
        $fields = self::encode($params);

        if ($files === []) {
            $options = ['form_params' => $fields];
        } else {
            $multipart = [];
            foreach ($fields as $name => $value) {
                $multipart[] = ['name' => $name, 'contents' => $value];
            }
            foreach ($files as $name => [$bytes, $filename]) {
                $multipart[] = ['name' => $name, 'contents' => $bytes, 'filename' => $filename];
            }
            $options = ['multipart' => $multipart];
        }
        if ($timeout !== null) {
            $options['timeout'] = $timeout;
        }

        $url = "{$this->apiUrl}/bot{$token}/{$method}";
        $body = $this->send($method, $url, $options);

        // Flood control: Telegram tells us how long to wait; honour it once for short waits.
        if ($patient && !($body['ok'] ?? false) && (int) ($body['error_code'] ?? 0) === 429) {
            $retryAfter = (int) ($body['parameters']['retry_after'] ?? 0);
            if ($retryAfter > 0 && $retryAfter <= self::MAX_FLOOD_WAIT) {
                $this->sleeper->sleep($retryAfter);
                $body = $this->send($method, $url, $options);
            }
        }

        return self::unwrap($method, $body);
    }

    /**
     * Parameters as the Bot API takes them in a form or a multipart part: arrays and objects as JSON,
     * booleans as "true"/"false", null left out, the rest as text.
     *
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    private static function encode(array $params): array
    {
        $fields = [];
        foreach ($params as $key => $value) {
            $fields[$key] = match (true) {
                $value === null => null,
                is_array($value), is_object($value) => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                is_bool($value) => $value ? 'true' : 'false',
                default => (string) $value,
            };
        }

        return array_filter($fields, static fn(?string $value): bool => $value !== null);
    }

    /**
     * @param array<string, mixed> $options Guzzle request options
     * @return array<string, mixed> Decoded Bot API envelope
     * @throws TelegramApiException on transport failures or non-JSON replies
     */
    private function send(string $method, string $url, array $options): array
    {
        try {
            // Telegram describes failures in the JSON envelope (error_code/description); read it instead of throwing on 4xx.
            $response = $this->http->request('POST', $url, $options + self::REQUEST);
        } catch (GuzzleException $e) {
            // Guzzle's ConnectException: no address, no connection, no TLS handshake — a timeout of one of these too.
            throw new TelegramApiException("Telegram request {$method} failed: " . Redact::text($e->getMessage()), 0, [], $e, undone: $e instanceof ConnectException);
        }

        return self::decode($method, $response);
    }

    /**
     * @return array<string, mixed> The Bot API envelope an answer carries
     * @throws TelegramApiException when it carries none (a proxy's page, an outage)
     */
    private static function decode(string $method, ResponseInterface $response): array
    {
        if (self::isRedirect($response)) {
            throw new TelegramApiException(self::redirected($method, $response), undone: true);
        }
        $body = json_decode((string) $response->getBody(), true);

        return is_array($body) ? $body : throw new TelegramApiException(
            "Telegram returned a non-JSON response for {$method} (HTTP {$response->getStatusCode()}).",
            undone: TelegramApiException::serverFailed($response->getStatusCode()),
        );
    }

    private static function isRedirect(ResponseInterface $response): bool
    {
        return $response->getStatusCode() >= 300 && $response->getStatusCode() < 400;
    }

    /**
     * A redirect where the Bot API should have answered, not followed (REQUEST): said with the host it leads to alone —
     * its whole address would carry the token.
     */
    private static function redirected(string $what, ResponseInterface $response): string
    {
        $host = parse_url($response->getHeaderLine('Location'), PHP_URL_HOST);

        return sprintf('Telegram %s was answered with a redirect (HTTP %d%s), not followed: the Bot API address (TELEGRAM_API_URL) must be the one that answers.', $what, $response->getStatusCode(), is_string($host) && $host !== '' ? " to {$host}" : '');
    }

    /**
     * The `result` of a Bot API envelope, or Telegram's refusal as an exception.
     *
     * @param array<string, mixed> $body
     * @throws TelegramApiException
     */
    private static function unwrap(string $method, array $body): mixed
    {
        if (!($body['ok'] ?? false)) {
            throw new TelegramApiException(
                (string) ($body['description'] ?? "Telegram method {$method} failed"),
                (int) ($body['error_code'] ?? 0),
                (array) ($body['parameters'] ?? []),
            );
        }

        return $body['result'] ?? null;
    }

    /** @return list<array<string, mixed>> The sticker objects of an answer that lists them. */
    private static function stickers(mixed $result): array
    {
        return is_array($result) && array_is_list($result) ? array_values(array_filter($result, is_array(...))) : [];
    }

    /** The token of the bot it speaks as: forToken()'s, else the current bot's. */
    private function token(): string
    {
        if ($this->fixedToken !== null) {
            return $this->fixedToken;
        }

        return CurrentBot::isMain() ? ($this->mainToken)() : (string) CurrentBot::get()->token;
    }

    /** @throws TelegramApiException without a token: nothing can be asked. */
    private function requireToken(): string
    {
        $token = $this->token();

        return $token !== '' ? $token : throw new TelegramApiException('Telegram bot token is not configured.', undone: true);
    }
}

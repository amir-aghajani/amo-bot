<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Services;

use App\Core\Http\LongRunning;
use App\Core\Security\RateLimiter;
use App\Core\Security\ThrottleUnavailableException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\Limits as TelegramLimits;
use App\Modules\Telegram\Api\Refusal;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Context;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Telegram\Texts\TelegramHtml;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use GuzzleHttp\Psr7\LazyOpenStream;
use Psr\Log\LoggerInterface;

/**
 * A guide sent in the bot as customers get it — the customer's «📚 آموزش», and bot management's «👁 پیش‌نمایش» —: its media
 * first, then one text message (its title in bold, its steps) with the caller's buttons. Two to ten photos and videos go
 * as one album (an album takes no buttons); GIFs, documents and pictures Telegram takes as no photo for their size (sent
 * as files: TutorialFiles::asFile()) one by one; links are no message — they are buttons (linkButtons()).
 *
 * A file goes by its Telegram file id while that is this bot's (a file id is one bot's alone: after a token change it is
 * stale), else uploaded from the host — read from disk as it uploads, never whole in memory, given the time its size
 * takes (BotApi::uploadTimeout()) — and the file id it gets back kept for the next time. Before a guide's first upload the
 * chat is shown what is on its way (sendChatAction): a chat that blocked the bot refuses that at once, and nothing is
 * uploaded for it. A file being uploaded for one chat is held (UPLOAD_HOLD): another chat's send meanwhile leaves it out
 * rather than upload it again — once it went, it goes by its file id. An item with neither (its file gone after a
 * restore, a stale file id and no file) is left out quietly (logged), and so is one that does not go — Telegram turns it
 * down, fails on it, or its upload runs out of time (carryOn()) —: the customer always gets the guide's text, never an
 * error for an item. An album Telegram turns down is sent again from the host, then item by item.
 */
final class TutorialSender
{
    /**
     * Seconds a guide being sent to a chat holds off another send there (sendGuideOnce()) — any guide's: one at a time a
     * chat — at the least — held again at each upload for as long as it may take —; one that died lets go by then.
     */
    public const SENDING_SECONDS = 300;

    /** What a file being uploaded is held under, with its shop and its id (mayUpload()). */
    private const UPLOAD_HOLD = 'tutorial-upload';

    /** Seconds a request runs on past an upload's own time: the rest of the update. */
    private const AFTER_UPLOAD = 60;

    /** How many of the guide's files went, as it is sent. */
    private int $went = 0;

    /** Telegram was out of reach on an upload: the guide's other uploads would wait as long — none goes. */
    private bool $noUploads = false;

    /** Telegram was out of reach on a call that uploads nothing, or asked to wait: no more media; its text tells. */
    private bool $noMedia = false;

    /** The chat was shown that a file is on its way (announce()), once a guide. */
    private bool $announced = false;

    /** The hold of the chat sendGuideOnce() is sending to: its key; null for none. */
    private ?string $holding = null;

    /** @var list<string> The holds of the files this send is uploading (mayUpload()) */
    private array $uploads = [];

    /** @var array<int, bool> Whether each item goes as a file, by its id (TutorialFiles::asFile()), as the guide is sent */
    private array $asFile = [];

    public function __construct(
        private readonly BotApi $api,
        private readonly TutorialFiles $files,
        private readonly LoggerInterface $logger,
        private readonly RateLimiter $limiter,
    ) {}

    /**
     * Send the guide to the chat: its media, then its text message with `$keyboard` — the inline keyboard's rows, usually
     * linkButtons() and the caller's own («⬅️ بازگشت»). The text goes whatever its media did; turned down as asked (a
     * button Telegram will not take), once more without its URL buttons. The chat's own trouble (the customer blocked
     * the bot) goes up, and Telegram's when the text cannot go. How many of its files were left out: neither the host
     * nor this bot holds them, they are of a kind this version does not know, they are being uploaded for another chat,
     * or they did not go.
     *
     * @param list<list<array<string, mixed>>> $keyboard
     * @throws TelegramApiException
     */
    public function sendGuide(Context|int|string $chat, TutorialGuide $guide, array $keyboard = []): int
    {
        $chatId = $chat instanceof Context ? $chat->chatId() : $chat;
        $went = $this->sendMedia($chatId, $guide);
        $this->sendText($chatId, $guide, $keyboard);

        return $guide->media->filter(static fn(TutorialMedia $media): bool => $media->storedKind() !== MediaKind::Link)->count() - $went;
    }

    /**
     * sendGuide() — how many of its files were left out —, unless a guide is being sent to that chat already (tapped
     * again, or another guide tapped, while a big first upload goes): null then, and nothing goes. One guide at a time a
     * chat: twenty tapped at once are no flood of messages to wait on. The hold lets go once the guide went, or after
     * SENDING_SECONDS — each upload holds it again for its own time (keepGoingFor()) — when a send died; with no folder to
     * keep it in (RateLimiter's), the guide goes unheld.
     *
     * @param list<list<array<string, mixed>>> $keyboard
     * @throws TelegramApiException
     */
    public function sendGuideOnce(Context|int|string $chat, TutorialGuide $guide, array $keyboard = []): ?int
    {
        $chatId = $chat instanceof Context ? $chat->chatId() : $chat;
        $key = 'tutorial-sending|' . CurrentBot::id() . '|' . $chatId;
        try {
            if ($this->limiter->attempt([[$key, 1, self::SENDING_SECONDS]]) > 0) {
                return null;
            }
        } catch (ThrottleUnavailableException) {
            return $this->sendGuide($chatId, $guide, $keyboard);
        }

        $this->holding = $key;
        try {
            return $this->sendGuide($chatId, $guide, $keyboard);
        } finally {
            $this->holding = null;
            $this->limiter->clear($key);
        }
    }

    /**
     * The guide's install links and its link items as URL buttons, one a row, in order: for the text message's keyboard.
     *
     * @return list<list<array{text: string, url: string}>>
     */
    public static function linkButtons(TutorialGuide $guide): array
    {
        $rows = [];
        foreach ($guide->links ?? [] as $link) {
            $rows[] = [['text' => $link['label'], 'url' => $link['url']]];
        }
        foreach ($guide->media as $media) {
            if ($media->storedKind() === MediaKind::Link && $media->url !== null) {
                $rows[] = [['text' => (string) ($media->label ?? GuideMedia::LINK_LABEL), 'url' => $media->url]];
            }
        }

        return $rows;
    }

    /**
     * The guide's text message: its title in bold — its leading emoji premium where it has one —, then its steps. A title
     * that would take its steps past a message's length is left out (it is on the button that opened it).
     */
    public static function text(TutorialGuide $guide): string
    {
        $title = '<b>' . PremiumText::name(htmlspecialchars($guide->title, ENT_NOQUOTES), $guide->emoji_id)->text . '</b>';
        if ($guide->body === null || $guide->body === '') {
            return $title;
        }
        $text = $title . "\n\n" . $guide->body;

        return TelegramHtml::visibleLength($text) <= TelegramLimits::MESSAGE ? $text : $guide->body;
    }

    /**
     * The guide's media, in its order — the photos and videos together as one album, then its GIFs, documents and the
     * pictures that go as files —: how many went. The files it held to upload are let go of once it is over.
     *
     * @throws TelegramApiException The chat's own refusal (carryOn())
     */
    private function sendMedia(int|string $chatId, TutorialGuide $guide): int
    {
        [$this->went, $this->noUploads, $this->noMedia, $this->announced, $this->asFile] = [0, false, false, false, []];
        $bot = $this->api->botId();
        $together = [];
        $alone = [];
        foreach ($guide->media as $media) {
            $kind = $media->storedKind();
            if ($kind === MediaKind::Link) {
                continue;
            }
            if ($kind === null) {
                $this->logger->warning('Tutorial media #{id} was left out: its kind is not one this version knows', ['id' => $media->id]);

                continue;
            }
            if (!$this->byId($media, $bot) && $this->files->pathOf($media) === null) {
                $this->logger->info('Tutorial media #{id} was left out: neither its file nor a Telegram file id of this bot holds it', ['id' => $media->id]);

                continue;
            }
            $this->asFile[$media->id] = $this->files->asFile($media);
            if (in_array($this->sentAs($media), [MediaKind::Photo, MediaKind::Video], true)) {
                $together[] = $media;
            } else {
                $alone[] = $media;
            }
        }

        try {
            if (count($together) >= 2) {
                $this->sendAlbum($chatId, $together, $bot);
            } elseif ($together !== []) {
                $this->sendOne($chatId, $together[0], $bot);
            }
            foreach ($alone as $media) {
                $this->sendOne($chatId, $media, $bot);
            }
        } finally {
            $this->letGo();
        }

        return $this->went;
    }

    /**
     * The guide's text message with `$keyboard`. Turned down as asked (a button Telegram will not take — the editors'
     * check cannot know every one it refuses), it goes once more without the URL buttons, the caller's own rows («⬅️
     * بازگشت») kept, and the buttons it turned down logged.
     *
     * @param list<list<array<string, mixed>>> $keyboard
     * @throws TelegramApiException
     */
    private function sendText(int|string $chatId, TutorialGuide $guide, array $keyboard): void
    {
        $text = self::text($guide);
        try {
            $this->api->sendMessage($chatId, $text, BotApi::NO_LINK_PREVIEW + self::markup($keyboard));
        } catch (TelegramApiException $e) {
            $plain = array_values(array_filter($keyboard, static fn(array $row): bool => array_filter($row, static fn(array $button): bool => isset($button['url'])) === []));
            if (!$e->is(Refusal::BadRequest) || $plain === $keyboard) {
                throw $e;
            }
            $this->logger->warning('The text of tutorial guide #{id} was turned down with its link buttons ({message}); it went again without them: {urls}', [
                'id' => $guide->id,
                'message' => $e->getMessage(),
                'urls' => implode(' ', array_filter(array_column(array_merge(...$keyboard), 'url'), is_string(...))),
            ]);

            $this->api->sendMessage($chatId, $text, BotApi::NO_LINK_PREVIEW + self::markup($plain));
        }
    }

    /**
     * Two to ten photos and videos as one album: by file id where they can, else uploaded — one being uploaded for another
     * chat left out (mayUpload()), and fewer than two left go on their own. Turned down as asked while some went by file
     * id (stale, after a token change?), it goes again from the host; else — or turned down again — item by item.
     *
     * @param list<TutorialMedia> $items
     * @throws TelegramApiException The chat's own refusal
     */
    private function sendAlbum(int|string $chatId, array $items, ?int $bot): void
    {
        $items = array_values(array_filter($items, fn(TutorialMedia $media): bool => $this->byId($media, $bot) || $this->mayUpload($media)));
        if (count($items) < 2) {
            foreach ($items as $media) {
                $this->sendOne($chatId, $media, $bot);
            }

            return;
        }
        try {
            $this->album($chatId, $items, $bot, fromHost: false);

            return;
        } catch (TelegramApiException $refused) {
            $this->carryOn($refused, upload: array_filter($items, fn(TutorialMedia $media): bool => !$this->byId($media, $bot)) !== []);
            $this->logger->info('A tutorial album did not go ({message}); it is sent again from the host, or item by item', ['message' => $refused->getMessage()]);
        }

        // Sent by a file id, it may have been a stale one: the files on the host as an album, the others on their own.
        $onHost = $refused->errorCode === 400 && $this->anyById($items, $bot)
            ? array_values(array_filter($items, fn(TutorialMedia $media): bool => $this->files->pathOf($media) !== null && $this->mayUpload($media)))
            : [];
        if (count($onHost) >= 2) {
            try {
                $this->album($chatId, $onHost, $bot, fromHost: true);
                foreach ($items as $media) {
                    if (!in_array($media, $onHost, true)) {
                        $this->sendOne($chatId, $media, $bot);
                    }
                }

                return;
            } catch (TelegramApiException $e) {
                $this->carryOn($e, upload: true);
                $this->logger->info('A tutorial album was turned down again ({message}); its items are sent one by one', ['message' => $e->getMessage()]);
            }
        }

        foreach ($items as $media) {
            $this->sendOne($chatId, $media, $bot);
        }
    }

    /**
     * One sendMediaGroup: each item by its file id (unless `$fromHost`) or uploaded — the chat shown first that files are
     * on their way (announce()) —; the file ids those uploaded got kept.
     *
     * @param list<TutorialMedia> $items
     * @throws TelegramApiException
     */
    private function album(int|string $chatId, array $items, ?int $bot, bool $fromHost): void
    {
        $media = [];
        $files = [];
        $bytes = 0;
        $uploading = null;
        try {
            foreach ($items as $i => $item) {
                $entry = ['type' => $item->kind === MediaKind::Video ? 'video' : 'photo'] + ($item->caption === null ? [] : ['caption' => $item->caption]);
                if ($item->kind === MediaKind::Video) {
                    $entry['supports_streaming'] = true;
                }
                if (!$fromHost && $this->byId($item, $bot)) {
                    $entry['media'] = (string) $item->telegram_file_id;
                } else {
                    $path = (string) $this->files->pathOf($item);
                    $files["file{$i}"] = [new LazyOpenStream($path, 'rb'), self::filename($item, $path)];
                    $bytes += (int) @filesize($path);
                    $entry['media'] = "attach://file{$i}";
                    $uploading ??= $item->kind;
                }
                $media[] = $entry;
            }
            if ($uploading !== null) {
                $this->announce($chatId, $uploading);
                $this->keepGoingFor($bytes);
            }
            $messages = $this->api->sendMediaGroup($chatId, $media, $files);
        } finally {
            foreach ($files as [$stream]) {
                $stream->close();
            }
        }
        foreach ($items as $i => $item) {
            if (isset($files["file{$i}"])) {
                $this->remember($item, $messages[$i] ?? [], $bot);
            }
        }
        $this->went += count($items);
    }

    /**
     * One item on its own — a picture that goes as a file as a document —: by its file id, else — or that turned down as
     * asked — uploaded from the host unless another chat's send is uploading it (mayUpload()), the chat shown first that
     * a file is on its way (announce()), its file id kept. One that does not go is left out (carryOn()).
     *
     * @throws TelegramApiException The chat's own refusal
     */
    private function sendOne(int|string $chatId, TutorialMedia $media, ?int $bot): void
    {
        if ($this->noMedia) {
            return;
        }
        $kind = $this->sentAs($media);
        $options = $media->caption === null ? [] : ['caption' => $media->caption];
        if ($this->byId($media, $bot)) {
            try {
                $fileId = (string) $media->telegram_file_id;
                match ($kind) {
                    MediaKind::Photo => $this->api->sendPhotoById($chatId, $fileId, $options),
                    MediaKind::Video => $this->api->sendVideoById($chatId, $fileId, $options),
                    MediaKind::Animation => $this->api->sendAnimationById($chatId, $fileId, $options),
                    default => $this->api->sendDocumentById($chatId, $fileId, $options),
                };
                $this->went++;

                return;
            } catch (TelegramApiException $e) {
                $this->carryOn($e, upload: false);
                if ($e->errorCode === 400 && $kind === MediaKind::Photo && $this->files->pathOf($media) === null && $this->sentAsFileById($chatId, $media, $options)) {
                    return;
                }
                $this->logger->info('Tutorial media #{id} did not go by its file id ({message}); it is sent from the host if it is there', ['id' => $media->id, 'message' => $e->getMessage()]);
                if ($e->errorCode !== 400) {
                    return;
                }
            }
        }

        $path = $this->files->pathOf($media);
        if ($path === null || $this->noUploads || !$this->mayUpload($media)) {
            return;
        }
        $bytes = (int) @filesize($path);
        $stream = new LazyOpenStream($path, 'rb');
        $filename = self::filename($media, $path);
        try {
            $this->announce($chatId, $kind);
            $this->keepGoingFor($bytes);
            $message = match ($kind) {
                MediaKind::Photo => $this->api->sendPhoto($chatId, $stream, $filename, $options),
                MediaKind::Video => $this->api->sendVideo($chatId, $stream, $filename, $options),
                MediaKind::Animation => $this->api->sendAnimation($chatId, $stream, $filename, $options),
                default => $this->api->sendDocument($chatId, $stream, $filename, $options, BotApi::uploadTimeout($bytes)),
            };
            $this->remember($media, $message, $bot);
            $this->went++;
        } catch (TelegramApiException $e) {
            $this->carryOn($e, upload: true);
            $this->logger->warning('Tutorial media #{id} could not be sent: {message}', ['id' => $media->id, 'message' => $e->getMessage()]);
        } finally {
            $stream->close();
        }
    }

    /**
     * A picture whose file id Telegram turned down as a photo while its file is no longer on the host — so whether it went
     * as a file cannot be read off the file (TutorialFiles::asFile()) —: sent by that id as a file, which is what it is when
     * the picture once went as one (the id kept is a document's). Whether it went.
     *
     * @param array<string, mixed> $options
     * @throws TelegramApiException The chat's own refusal
     */
    private function sentAsFileById(int|string $chatId, TutorialMedia $media, array $options): bool
    {
        try {
            $this->api->sendDocumentById($chatId, (string) $media->telegram_file_id, $options);
            $this->went++;

            return true;
        } catch (TelegramApiException $e) {
            $this->carryOn($e, upload: false);

            return false;
        }
    }

    /**
     * After an item did not go: the chat's own refusal (blocked, gone) — or a token Telegram does not know — goes up, as
     * nothing reaches the chat; anything else leaves the item out and the rest go on. Out of reach (no answer, a
     * timeout) on an upload, the guide's other uploads would wait as long: none goes; on a call that uploads nothing, or
     * asked to wait, no more media go — its text tells whether Telegram is there.
     *
     * @throws TelegramApiException
     */
    private function carryOn(TelegramApiException $e, bool $upload): void
    {
        if ($e->is(Refusal::Forbidden, Refusal::ChatGone, Refusal::TokenRejected)) {
            throw $e;
        }
        if ($e->is(Refusal::FloodWait) || ($e->errorCode === 0 && !$upload)) {
            $this->noMedia = true;
        } elseif ($e->errorCode === 0) {
            $this->noUploads = true;
        }
    }

    /**
     * Before the guide's first upload from the host, the chat shown what is on its way («در حال ارسال ویدیو…»): a chat
     * that blocked the bot refuses it at once, so its refusal goes up (carryOn()) before any file does.
     *
     * @throws TelegramApiException
     */
    private function announce(int|string $chatId, MediaKind $kind): void
    {
        if ($this->announced) {
            return;
        }
        $this->announced = true;
        $this->api->sendChatAction($chatId, match ($kind) {
            MediaKind::Photo => 'upload_photo',
            MediaKind::Video => 'upload_video',
            default => 'upload_document',
        });
    }

    /**
     * Whether this send may upload the item: no other chat's send is uploading it now. Held then (UPLOAD_HOLD) for as long
     * as its upload may take, until this guide went (letGo()); one held by another is left out, logged — it goes by its
     * file id once that upload is over. With no folder to keep the hold in (RateLimiter's), it goes unheld.
     */
    private function mayUpload(TutorialMedia $media): bool
    {
        $key = self::UPLOAD_HOLD . '|' . CurrentBot::id() . '|' . $media->id;
        if (in_array($key, $this->uploads, true)) {
            return true;
        }
        $path = $this->files->pathOf($media);
        $seconds = (int) ceil(BotApi::uploadTimeout($path === null ? 0 : (int) @filesize($path))) + self::AFTER_UPLOAD;
        try {
            if ($this->limiter->attempt([[$key, 1, $seconds]]) > 0) {
                $this->logger->info('Tutorial media #{id} was left out: it is being uploaded to Telegram for another chat', ['id' => $media->id]);

                return false;
            }
        } catch (ThrottleUnavailableException) {
            return true;
        }
        $this->uploads[] = $key;

        return true;
    }

    /** The files this send held to upload let go of (mayUpload()). */
    private function letGo(): void
    {
        foreach ($this->uploads as $key) {
            $this->limiter->clear($key);
        }
        $this->uploads = [];
    }

    /** What the item goes as: a picture Telegram takes as no photo for its size, a document (TutorialFiles::asFile()). */
    private function sentAs(TutorialMedia $media): MediaKind
    {
        return $media->kind === MediaKind::Photo && ($this->asFile[$media->id] ?? false) ? MediaKind::Document : $media->kind;
    }

    /** Whether the item goes by its file id: one kept for this bot, as its token is now. */
    private function byId(TutorialMedia $media, ?int $bot): bool
    {
        return $media->heldBy($bot);
    }

    /** @param list<TutorialMedia> $items */
    private function anyById(array $items, ?int $bot): bool
    {
        foreach ($items as $media) {
            if ($this->byId($media, $bot)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keep the file id an upload got back for its item — this bot's, as what it went as —: the next send is by it. (One
     * sent by its file id keeps the one it has: Telegram may answer with another spelling of it each time.) No save of the
     * item: its `updated_at` stays, or an editor's form open on it would be refused (OpenedRow).
     *
     * @param array<string, mixed> $message
     */
    private function remember(TutorialMedia $media, array $message, ?int $bot): void
    {
        $file = match ($this->sentAs($media)) {
            MediaKind::Photo => is_array($message['photo'] ?? null) && $message['photo'] !== [] ? end($message['photo']) : null,
            MediaKind::Video => $message['video'] ?? $message['document'] ?? null,
            MediaKind::Animation => $message['animation'] ?? $message['document'] ?? null,
            default => $message['document'] ?? null,
        };
        $fileId = is_array($file) && is_string($file['file_id'] ?? null) ? $file['file_id'] : null;
        if ($fileId === null || $bot === null || ($fileId === $media->telegram_file_id && $media->heldBy($bot))) {
            return;
        }
        TutorialMedia::withoutTimestamps(static fn() => $media->forceFill(['telegram_file_id' => $fileId, 'telegram_bot' => (string) $bot])->save());
    }

    /**
     * The request kept going for an upload of `$bytes` — its own time (BotApi::uploadTimeout()) and the rest of the
     * update —, and the chat's hold (sendGuideOnce()) and the files' this send uploads (mayUpload()) held again as long:
     * a big upload never outlives them.
     */
    private function keepGoingFor(int $bytes): void
    {
        $seconds = (int) ceil(BotApi::uploadTimeout($bytes)) + self::AFTER_UPLOAD;
        LongRunning::keepGoing($seconds);
        foreach ([...($this->holding === null ? [] : [$this->holding]), ...$this->uploads] as $key) {
            try {
                $this->limiter->renew($key, max(self::SENDING_SECONDS, $seconds));
            } catch (ThrottleUnavailableException) {
                // Its folder went unwritable meanwhile: the guide goes on unheld.
            }
        }
    }

    /** The name an upload goes with: the one it came with, else its kind's and its extension. */
    private static function filename(TutorialMedia $media, string $path): string
    {
        return $media->file_name ?? $media->kind->value . '-' . $media->id . '.' . pathinfo($path, PATHINFO_EXTENSION);
    }

    /**
     * @param list<list<array<string, mixed>>> $keyboard
     * @return array<string, mixed>
     */
    private static function markup(array $keyboard): array
    {
        return $keyboard === [] ? [] : ['reply_markup' => ['inline_keyboard' => $keyboard]];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Emoji;

use App\Core\Support\FileCache;
use App\Core\Support\Picture;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\Limits;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Models\CustomEmoji;
use Psr\Log\LoggerInterface;

/**
 * The premium emoji an admin showed the bot (/emoji), kept for the panel's picker: Telegram's id, the plain emoji it
 * stands for, and how to draw it (a still picture, a Lottie or WebM animation, whether it takes the text's colour).
 * Pictures and animations are fetched from Telegram on demand and cached briefly (FileCache), never kept for good.
 */
final class CustomEmojis
{
    /** The most the library keeps; the oldest go first. */
    public const MAX = 200;

    /** How Telegram draws one (its sticker's `is_animated` / `is_video`). */
    public const STATIC = 'static';
    public const ANIMATED = 'animated';
    public const VIDEO = 'video';

    /** Telegram's own type of a .tgs file: a Lottie animation, gzipped. */
    public const LOTTIE_MIME = 'application/x-tgsticker';

    /** @param FileCache $fetched Where a file fetched from Telegram is kept a while */
    public function __construct(
        private readonly BotApi $api,
        private readonly LoggerInterface $logger,
        private readonly FileCache $fetched,
    ) {}

    /**
     * Keep the premium emoji a message carried, learning each one's sticker from Telegram (when it cannot answer, the
     * rest is learned later, when the panel asks). Returns how many were new.
     *
     * @param list<array{id: string, emoji: string}> $found
     */
    public function remember(array $found): int
    {
        if ($found === []) {
            return 0;
        }

        $stickers = [];
        try {
            foreach (array_chunk(array_column($found, 'id'), Limits::CUSTOM_EMOJI_IDS) as $ids) {
                foreach ($this->api->getCustomEmojiStickers($ids) as $sticker) {
                    $stickers['id' . ($sticker['custom_emoji_id'] ?? '')] = $sticker;
                }
            }
        } catch (TelegramApiException $e) {
            $this->logger->warning('Premium emoji stickers not read: {message}', ['message' => $e->getMessage()]);
        }

        $new = 0;
        foreach ($found as ['id' => $id, 'emoji' => $emoji]) {
            $sticker = $stickers['id' . $id] ?? [];
            $row = CustomEmoji::query()->firstOrNew(['emoji_id' => $id]);
            $new += $row->exists ? 0 : 1;
            $row->fill(['emoji' => mb_substr(is_string($sticker['emoji'] ?? null) && $sticker['emoji'] !== '' ? $sticker['emoji'] : $emoji, 0, 32)]);
            self::learn($row, $sticker);
            // Seen again: it moves to the front of the picker.
            $row->updated_at = now();
            $row->save();
        }

        // The oldest past MAX go: at most as many as this message brought.
        $over = CustomEmoji::query()->count() - self::MAX;
        if ($over > 0) {
            CustomEmoji::query()->whereKey(CustomEmoji::query()->oldest('updated_at')->oldest('id')->limit($over)->pluck('id')->all())->delete();
        }

        return $new;
    }

    /**
     * The picker's emoji, the latest seen first — each with how Telegram draws it (`format` null: not known yet).
     *
     * @return list<array{id: string, emoji: string, format: string|null, repaint: bool, updated_at: string|null}>
     */
    public function present(): array
    {
        return CustomEmoji::query()->latest('updated_at')->latest('id')->get()
            ->map(static fn(CustomEmoji $row): array => [
                'id' => $row->emoji_id,
                'emoji' => $row->emoji,
                'format' => $row->format,
                'repaint' => $row->repaint,
                'updated_at' => $row->updated_at?->toIso8601String(),
            ])
            ->values()->all();
    }

    /** Take one off the picker; a text that uses it keeps it. False when the picker did not have it. */
    public function forget(string $emojiId): bool
    {
        return CustomEmoji::query()->where('emoji_id', $emojiId)->delete() > 0;
    }

    /**
     * A still picture of a premium emoji (kept or not) with its type; null when Telegram has none or cannot be asked.
     *
     * @return array{body: string, mime: string}|null
     */
    public function picture(string $emojiId): ?array
    {
        $row = CustomEmoji::query()->where('emoji_id', $emojiId)->first();

        try {
            $fileId = $row->file_id ?? ($this->sticker($emojiId, $row)['file_id'] ?? null);
            $body = $fileId === null ? null : $this->file($fileId);
        } catch (TelegramApiException $e) {
            $this->logger->info('Premium emoji {id} has no picture now: {message}', ['id' => $emojiId, 'message' => $e->getMessage()]);

            return null;
        }

        return $body === null ? null : ['body' => $body, 'mime' => Picture::typeOf($body)];
    }

    /**
     * A premium emoji's animation (a gzipped Lottie .tgs, or a WebM); null for a still one, or when Telegram has none.
     *
     * @return array{body: string, mime: string}|null
     */
    public function animation(string $emojiId): ?array
    {
        $row = CustomEmoji::query()->where('emoji_id', $emojiId)->first();
        if ($row?->format === self::STATIC) {
            return null;
        }

        try {
            $fileId = $row->animation_file_id ?? ($this->sticker($emojiId, $row)['animation_file_id'] ?? null);
            $body = $fileId === null ? null : $this->file($fileId);
        } catch (TelegramApiException $e) {
            $this->logger->info('Premium emoji {id} has no animation now: {message}', ['id' => $emojiId, 'message' => $e->getMessage()]);

            return null;
        }

        // Told apart by their first bytes: gzip (a .tgs) and EBML (WebM).
        return match (true) {
            $body === null => null,
            str_starts_with($body, "\x1f\x8b") => ['body' => $body, 'mime' => self::LOTTIE_MIME],
            str_starts_with($body, "\x1a\x45\xdf\xa3") => ['body' => $body, 'mime' => 'video/webm'],
            default => null,
        };
    }

    /**
     * A file's bytes from Telegram, cached briefly (the picker shows the same emoji again and again); null for none.
     *
     * @throws TelegramApiException
     */
    private function file(string $fileId): ?string
    {
        return $this->fetched->remember('telegram|' . $fileId, fn(): ?string => $this->api->fileBytes($fileId));
    }

    /**
     * Telegram's sticker of an emoji, learned onto its row when kept; empty when Telegram has none.
     *
     * @return array{file_id?: string|null, animation_file_id?: string|null}
     * @throws TelegramApiException
     */
    private function sticker(string $emojiId, ?CustomEmoji $row): array
    {
        $sticker = $this->api->getCustomEmojiStickers([$emojiId])[0] ?? [];
        if ($sticker === []) {
            return [];
        }
        if ($row !== null) {
            self::learn($row, $sticker);
            $row->save();
        }

        return ['file_id' => self::pictureOf($sticker), 'animation_file_id' => self::animationOf($sticker)];
    }

    /**
     * Learn a sticker onto its row: a still picture, how it moves, the animation's file, whether it is repainted.
     *
     * @param array<string, mixed> $sticker
     */
    private static function learn(CustomEmoji $row, array $sticker): void
    {
        if ($sticker === []) {
            return;
        }

        $row->forceFill([
            'file_id' => self::pictureOf($sticker) ?? $row->file_id,
            'format' => match (true) {
                (bool) ($sticker['is_animated'] ?? false) => self::ANIMATED,
                (bool) ($sticker['is_video'] ?? false) => self::VIDEO,
                default => self::STATIC,
            },
            'animation_file_id' => self::animationOf($sticker),
            'repaint' => (bool) ($sticker['needs_repainting'] ?? false),
        ]);
    }

    /**
     * A still picture of the sticker: its thumbnail, or the sticker itself when it is a still one.
     *
     * @param array<string, mixed> $sticker
     */
    private static function pictureOf(array $sticker): ?string
    {
        $thumbnail = $sticker['thumbnail']['file_id'] ?? null;
        if (is_string($thumbnail) && $thumbnail !== '') {
            return $thumbnail;
        }

        return self::animationOf($sticker) === null ? self::fileOf($sticker) : null;
    }

    /**
     * The sticker itself when it moves (an animated or video one); null for a still one.
     *
     * @param array<string, mixed> $sticker
     */
    private static function animationOf(array $sticker): ?string
    {
        return ($sticker['is_animated'] ?? false) || ($sticker['is_video'] ?? false) ? self::fileOf($sticker) : null;
    }

    /** @param array<string, mixed> $sticker */
    private static function fileOf(array $sticker): ?string
    {
        $fileId = $sticker['file_id'] ?? null;

        return is_string($fileId) && $fileId !== '' ? $fileId : null;
    }
}

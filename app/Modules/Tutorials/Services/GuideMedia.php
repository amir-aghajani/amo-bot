<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Services;

use App\Core\Database\OpenedRow;
use App\Core\Database\Sorting;
use App\Core\Exceptions\ValidationException;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Tutorials\Enums\BotOnly;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Exceptions\DiskFullException;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Support\FileKinds;
use App\Modules\Tutorials\Support\KeptFile;
use App\Modules\Tutorials\Support\Limits;
use App\Modules\Tutorials\Support\RowLocks;
use App\Modules\Tutorials\Support\Words;
use App\Support\Input;
use App\Support\Persian;
use App\Support\Text;
use App\Support\Validation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Http\Message\UploadedFileInterface;

/**
 * A guide's media, Limits::MEDIA at most, each added after its others: a file uploaded in a panel (kept in the tutorials'
 * folder, TutorialFiles), a file an admin sent the bot (kept by its Telegram file id, and on the host too when Telegram
 * hands it over: keepFromTelegram()), or a link with its button's label. Their captions, order, a file's replacement (a
 * new row in its place: swap()) and deletion — a file goes once its row's deletion is saved.
 */
final class GuideMedia
{
    /** A link's button text when none is given. */
    public const LINK_LABEL = '🎬 دیدن ویدیو';

    public const LABEL_MAX = 64;

    /** A caption, as shown. */
    public const CAPTION_MAX = 1024;

    public const NOT_FOR_A_FILE = 'فایل آدرس و نام دکمه ندارد؛ فقط توضیح آن تغییر می‌کند.';

    public const GUIDE_GONE = 'این آموزش دیگر نیست؛ صفحه را دوباره باز کنید.';

    public const MEDIA_GONE = 'این رسانه دیگر نیست؛ صفحه را دوباره باز کنید.';

    /** A link's file replaced: it has none. */
    public const NO_FILE_IN_A_LINK = 'لینک فایلی ندارد؛ آدرس آن را ویرایش کنید.';

    public function __construct(
        private readonly TutorialFiles $files,
        private readonly BotApi $api,
    ) {}

    /**
     * A file uploaded in a panel, its kind told by its bytes (TutorialFiles::upload()), with its `caption`.
     *
     * @param array<string, mixed> $input The form's other fields: caption
     * @throws ValidationException 422 on `file` or `caption`, or on `status` once the guide has Limits::MEDIA
     * @throws DiskFullException 503: the host's disk nearly full
     * @throws \RuntimeException when the folder cannot be written
     */
    public function upload(TutorialGuide $guide, UploadedFileInterface $file, array $input): TutorialMedia
    {
        self::assertRoomIn($guide);
        $caption = self::caption($input);
        $kept = $this->files->upload($file);

        return $this->create($guide, ['kind' => $kept->kind, 'file_name' => $kept->fileName, 'caption' => $caption], $kept);
    }

    /**
     * A link: an http or https `url`, its button's `label` (LINK_LABEL when blank), a `caption`.
     *
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on a field, or on `status` once the guide has Limits::MEDIA
     */
    public function addLink(TutorialGuide $guide, array $input): TutorialMedia
    {
        self::assertRoomIn($guide);
        $errors = [];
        $url = self::url($input, $errors);
        $label = self::label($input, $errors);
        $caption = Words::html($input, 'caption', self::CAPTION_MAX, 'توضیح', $errors);
        ValidationException::ifAny($errors);

        return $this->create($guide, ['kind' => MediaKind::Link, 'url' => $url, 'label' => $label, 'caption' => $caption]);
    }

    /**
     * A file an admin sent the bot (bot management's «➕ افزودن رسانه»): kept by its Telegram file id — the current bot's
     * alone, so with that bot's Telegram id — and, when Telegram hands it over (its 20 MB) and it is what `$kind` says,
     * downloaded to the host too, so the mini app and the website show it; else it is «فقط در ربات», and `$botOnly` says
     * why. `$size` and `$mime` are what the message said of it (Telegram's `file_size`, `mime_type`). A document named as
     * a script or a page — or, downloaded, one whose bytes are one — is refused, as the panel refuses it.
     *
     * @param-out BotOnly|null $botOnly
     * @throws ValidationException 422 on `file` (a script or a page), on `caption` (Telegram HTML, CAPTION_MAX as shown),
     *                             on `kind` for a link, or on `status` once the guide has Limits::MEDIA
     * @throws \LogicException when the current bot has no token
     */
    public function keepFromTelegram(TutorialGuide $guide, MediaKind $kind, string $fileId, ?string $fileName = null, ?string $mime = null, ?int $size = null, ?string $caption = null, ?BotOnly &$botOnly = null): TutorialMedia
    {
        $botOnly = null;
        self::assertSendable($kind, $fileName);
        self::assertRoomIn($guide);
        $caption = self::caption(['caption' => $caption]);

        [$values, $kept, $alone] = $this->sent($kind, $fileId, $fileName, $mime, $size);
        $values['caption'] = $caption;
        if ($kept instanceof BotOnly) {
            $botOnly = $kept;

            return $this->create($guide, $values + $alone);
        }

        $media = $this->create($guide, $values, $kept, $alone);
        $botOnly = $media->path === null ? BotOnly::QuotaFull : null;

        return $media;
    }

    /**
     * A file item's file replaced by an upload, judged as upload() judges one, the old file counted as freed in an agent's
     * quota: a new row in the old one's place (swap()), its caption kept, no Telegram file id until the bot sends it.
     *
     * @throws ValidationException 422 on `file` (a link; the file refused; past the quota) or on `status` (the item gone)
     * @throws DiskFullException 503: the host's disk nearly full
     * @throws \RuntimeException when the folder cannot be written
     */
    public function replace(TutorialMedia $media, UploadedFileInterface $file): TutorialMedia
    {
        self::assertAFile($media);
        $kept = $this->files->upload($file, $this->hostBytes($media));

        return $this->swap($media, ['kind' => $kept->kind, 'file_name' => $kept->fileName], $kept);
    }

    /**
     * A file item's file replaced by one an admin sent the bot (bot management's «🔁 جایگزینی فایل»), kept as
     * keepFromTelegram() keeps one — the old file counted as freed in an agent's quota —: a new row in the old one's place
     * (swap()), its caption kept, with the sent file's Telegram file id; `$botOnly` says why it stays Telegram's alone.
     *
     * @param-out BotOnly|null $botOnly
     * @throws ValidationException 422 on `file` (a link; a script or a page), on `kind` for a link, or on `status` (the
     *                             item gone)
     * @throws \LogicException when the current bot has no token
     */
    public function replaceFromTelegram(TutorialMedia $media, MediaKind $kind, string $fileId, ?string $fileName = null, ?string $mime = null, ?int $size = null, ?BotOnly &$botOnly = null): TutorialMedia
    {
        $botOnly = null;
        self::assertAFile($media);
        self::assertSendable($kind, $fileName);

        [$values, $kept, $alone] = $this->sent($kind, $fileId, $fileName, $mime, $size, $this->hostBytes($media));
        if ($kept instanceof BotOnly) {
            $botOnly = $kept;

            return $this->swap($media, $values + $alone);
        }

        $new = $this->swap($media, $values, $kept, $alone);
        $botOnly = $new->path === null ? BotOnly::QuotaFull : null;

        return $new;
    }

    /**
     * An item's words: its caption, and a link's address and label — a field sent changes, one left out stays. A file has
     * no address or label. Saved on the item as its form was opened (OpenedRow), held (a send writing its file id back
     * waits): one deleted meanwhile — replaced, its guide deleted — is said to be gone, never saved as nothing.
     *
     * @param array<string, mixed> $input caption, url, label
     * @throws ValidationException 422 on a field, or on `status` (the item gone)
     */
    public function update(TutorialMedia $media, array $input): TutorialMedia
    {
        $errors = [];
        $values = [];
        if (array_key_exists('caption', $input)) {
            $values['caption'] = Words::html($input, 'caption', self::CAPTION_MAX, 'توضیح', $errors);
        }
        foreach (['url', 'label'] as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            if ($media->storedKind() !== MediaKind::Link) {
                if (!in_array($input[$field], [null, ''], true)) {
                    $errors[$field][] = self::NOT_FOR_A_FILE;
                }

                continue;
            }
            $values[$field] = $field === 'url' ? self::url($input, $errors) : self::label($input, $errors);
        }
        ValidationException::ifAny($errors);

        try {
            OpenedRow::save($media, $input, static fn() => $media->forceFill($values)->save());
        } catch (ModelNotFoundException) {
            throw ValidationException::on('status', self::MEDIA_GONE);
        }

        return $media;
    }

    /** An item; its file goes once that is saved. */
    public function delete(TutorialMedia $media): void
    {
        $path = $media->path;
        $media->delete();
        if ($path !== null) {
            $this->files->discard($path);
        }
    }

    /**
     * A guide's media in a new order, by its own items' ids (any other is passed over); the rest after them.
     *
     * @param list<int> $ids
     */
    public function reorder(TutorialGuide $guide, array $ids): void
    {
        Sorting::reorder(TutorialMedia::class, $ids, static fn(Builder $rows): Builder => $rows->where('guide_id', $guide->id));
    }

    /**
     * The row written after the guide's others, with the shop's and the guide's rows held (RowLocks) — two added at once
     * are counted one after the other —: the guide's room counted again there and, for a file (`$kept`, written whole),
     * the shop's quota; the file put in place with the row. Past the quota, a file sent to the bot is kept by its
     * Telegram file id alone (`$alone`: its columns then), an upload refused. A file whose row does not stand goes again.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed>|null $alone
     * @throws ValidationException 422 on `status` (the guide full, or gone meanwhile) or `file` (past the quota)
     */
    private function create(TutorialGuide $guide, array $values, ?KeptFile $kept = null, ?array $alone = null): TutorialMedia
    {
        return $this->holding($guide->id, $kept, function () use ($guide, $values, $kept, $alone): TutorialMedia {
            self::assertRoomIn($guide);

            return $this->insert($values + [
                'guide_id' => $guide->id,
                'sort' => (int) TutorialMedia::query()->where('guide_id', $guide->id)->max('sort') + 1,
            ], $kept, $alone);
        });
    }

    /**
     * The new row in the old one's place — its guide, its place and its caption as they are under the locks — and the old
     * one deleted with it. Never the same id: a file's address is its id, cached for an hour (PublishedTutorials::CACHE),
     * so new bytes under it would show the old file meanwhile; and a send in flight writes the file id Telegram gave back
     * onto the row it read (TutorialSender), which must never attach to the new file. With the shop's, the guide's and the
     * old row held (RowLocks), the quota is counted again with the old file freed; past it, a file sent to the bot is kept
     * by its Telegram file id alone (`$alone`: its columns then), an upload refused. The old file goes once that is saved;
     * a new file whose row does not stand goes again.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed>|null $alone
     * @throws ValidationException 422 on `status` (the item or its guide gone meanwhile) or `file` (past the quota)
     */
    private function swap(TutorialMedia $old, array $values, ?KeptFile $kept = null, ?array $alone = null): TutorialMedia
    {
        [$media, $freed] = $this->holding($old->guide_id, $kept, function () use ($old, $values, $kept, $alone): array {
            $current = TutorialMedia::query()->whereKey($old->id)->where('guide_id', $old->guide_id)->lockForUpdate()->first()
                ?? throw ValidationException::on('status', self::MEDIA_GONE);
            $media = $this->insert($values + [
                'guide_id' => $current->guide_id,
                'sort' => $current->sort,
                'caption' => $current->caption,
            ], $kept, $alone, $this->hostBytes($current));
            $current->delete();

            return [$media, $current->path];
        });
        if ($freed !== null) {
            $this->files->discard($freed);
        }

        return $media;
    }

    /**
     * `$write` in one transaction with the shop's row and the guide's held (RowLocks); a new file (`$kept`) whose row does
     * not stand goes again.
     *
     * @template T
     * @param \Closure(): T $write
     * @return T
     * @throws ValidationException 422 on `status`: the guide gone meanwhile
     */
    private function holding(int $guideId, ?KeptFile $kept, \Closure $write): mixed
    {
        try {
            return TutorialMedia::query()->getConnection()->transaction(static function () use ($guideId, $write): mixed {
                RowLocks::shop();
                if (!RowLocks::parent(TutorialGuide::class, $guideId)) {
                    throw ValidationException::on('status', self::GUIDE_GONE);
                }

                return $write();
            });
        } catch (\Throwable $e) {
            if ($kept !== null) {
                $this->files->drop($kept);
            }

            throw $e;
        }
    }

    /**
     * The row written, its file (`$kept`) put in place with it while it fits the shop's quota, `$freed` bytes of it let go
     * of; past it, the row has `$alone`'s columns and the file goes — or, with none, it is refused.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed>|null $alone
     * @throws ValidationException 422 on `file`: past the quota
     */
    private function insert(array $values, ?KeptFile $kept, ?array $alone, int $freed = 0): TutorialMedia
    {
        $placed = $kept !== null && $this->files->fits($kept->size - $freed);
        if ($kept !== null && !$placed && $alone === null) {
            throw ValidationException::on('file', TutorialFiles::overQuotaMessage());
        }
        $media = TutorialMedia::query()->create($values + ($placed ? $kept->columns() : ($alone ?? [])));
        if ($placed) {
            $this->files->place($kept);
        } elseif ($kept !== null) {
            $this->files->drop($kept);
        }

        // Read back whole: a column it was not given (a file's url) is there too, as null.
        return $media->refresh();
    }

    /**
     * A file an admin sent the bot as its row records it — its Telegram file id (the current bot's, with that bot's
     * Telegram id) and its name —, and what the host keeps of it (TutorialFiles::fromTelegram(), `$freed` bytes counted as
     * free in the quota): written whole, with the columns it has should its row find no room for it (`$alone`: Telegram's
     * alone, as the message described it); or why it stays Telegram's alone.
     *
     * @return array{0: array<string, mixed>, 1: KeptFile|BotOnly, 2: array<string, mixed>}
     * @throws ValidationException 422 on `file`: a document whose bytes are a script or a page
     * @throws \LogicException when the current bot has no token
     */
    private function sent(MediaKind $kind, string $fileId, ?string $fileName, ?string $mime, ?int $size, int $freed = 0): array
    {
        $bot = $this->api->botId() ?? throw new \LogicException('A file sent to the bot without a token.');
        $kept = $this->files->fromTelegram($fileId, $kind, $fileName, $size, $freed);
        $sent = $mime === null || trim($mime) === '' ? ($kind === MediaKind::Photo ? 'image/jpeg' : null) : mb_substr(trim($mime), 0, 96);

        return [
            ['kind' => $kind, 'telegram_file_id' => $fileId, 'telegram_bot' => (string) $bot, 'file_name' => FileKinds::cleanName($fileName)],
            $kept,
            ['path' => null, 'mime' => $sent, 'size' => $size],
        ];
    }

    /** The bytes the item's file takes of the shop's quota: its size while its file is on the host, as usage() counts it. */
    private function hostBytes(TutorialMedia $media): int
    {
        return $this->files->pathOf($media) === null ? 0 : (int) $media->size;
    }

    /**
     * An item of a kind this version does not know may still be replaced.
     *
     * @throws ValidationException 422 on `file`: a link has no file to replace
     */
    private static function assertAFile(TutorialMedia $media): void
    {
        if ($media->storedKind() === MediaKind::Link) {
            throw ValidationException::on('file', self::NO_FILE_IN_A_LINK);
        }
    }

    /** @throws ValidationException 422 on `kind` for a link, on `file` for a document named as a script or a page */
    private static function assertSendable(MediaKind $kind, ?string $fileName): void
    {
        if ($kind === MediaKind::Link) {
            throw ValidationException::on('kind', 'لینک فایلی در تلگرام ندارد.');
        }
        if ($kind === MediaKind::Document && FileKinds::refusedName(FileKinds::cleanName($fileName))) {
            throw ValidationException::on('file', TutorialFiles::REFUSED);
        }
    }

    /** @throws ValidationException 422 on `status`: the guide has Limits::MEDIA already */
    private static function assertRoomIn(TutorialGuide $guide): void
    {
        if (TutorialMedia::query()->where('guide_id', $guide->id)->count() >= Limits::MEDIA) {
            throw ValidationException::on('status', self::full());
        }
    }

    /** Why a guide with Limits::MEDIA already takes no more. */
    public static function full(): string
    {
        return 'هر آموزش حداکثر ' . Persian::number(Limits::MEDIA) . ' رسانه دارد؛ یکی را حذف کنید تا جا باز شود.';
    }

    /**
     * @param array<string, mixed> $input
     * @throws ValidationException 422 on `caption`
     */
    private static function caption(array $input): ?string
    {
        $errors = [];
        $caption = Words::html($input, 'caption', self::CAPTION_MAX, 'توضیح', $errors);
        ValidationException::ifAny($errors);

        return $caption;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function url(array $input, array &$errors): string
    {
        $url = Input::text($input, 'url');
        $problem = $url === '' ? 'آدرس لینک را وارد کنید؛ مثلا آدرس ویدیو در یوتیوب یا آپارات.' : Words::webAddressProblem($url, 'آدرس لینک');
        if ($problem !== null) {
            $errors['url'][] = $problem;
        }

        return $url;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function label(array $input, array &$errors): string
    {
        $label = Input::text($input, 'label');
        if (mb_strlen($label) > self::LABEL_MAX) {
            $errors['label'][] = Validation::tooLong('نام دکمه', self::LABEL_MAX);
        }

        return Text::blank($label) ? self::LINK_LABEL : $label;
    }
}

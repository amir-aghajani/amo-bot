<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Services;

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
use App\Support\Validation;
use Illuminate\Database\Eloquent\Builder;
use Psr\Http\Message\UploadedFileInterface;

/**
 * A guide's media, Limits::MEDIA at most, each added after its others: a file uploaded in a panel (kept in the tutorials'
 * folder, TutorialFiles), a file an admin sent the bot (kept by its Telegram file id, and on the host too when Telegram
 * hands it over: keepFromTelegram()), or a link with its button's label. Their captions, order and deletion — a file goes
 * once its row's deletion is saved.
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
        if ($kind === MediaKind::Link) {
            throw ValidationException::on('kind', 'لینک فایلی در تلگرام ندارد.');
        }
        $name = FileKinds::cleanName($fileName);
        if ($kind === MediaKind::Document && FileKinds::refusedName($name)) {
            throw ValidationException::on('file', TutorialFiles::REFUSED);
        }
        self::assertRoomIn($guide);
        $caption = self::caption(['caption' => $caption]);
        $bot = $this->api->botId() ?? throw new \LogicException('A file sent to the bot without a token.');

        $kept = $this->files->fromTelegram($fileId, $kind, $fileName, $size);
        $sent = $mime === null || trim($mime) === '' ? ($kind === MediaKind::Photo ? 'image/jpeg' : null) : mb_substr(trim($mime), 0, 96);
        $values = ['kind' => $kind, 'telegram_file_id' => $fileId, 'telegram_bot' => (string) $bot, 'caption' => $caption];
        // Telegram's alone: as the message described it.
        $alone = ['file_name' => $name, 'path' => null, 'mime' => $sent, 'size' => $size];
        if ($kept instanceof BotOnly) {
            $botOnly = $kept;

            return $this->create($guide, $values + $alone);
        }

        $media = $this->create($guide, $values + ['file_name' => $kept->fileName ?? $name], $kept, $alone);
        $botOnly = $media->path === null ? BotOnly::QuotaFull : null;

        return $media;
    }

    /**
     * An item's words: its caption, and a link's address and label — a field sent changes, one left out stays. A file has
     * no address or label.
     *
     * @param array<string, mixed> $input caption, url, label
     * @throws ValidationException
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
            if ($media->kind !== MediaKind::Link) {
                if (!in_array($input[$field], [null, ''], true)) {
                    $errors[$field][] = self::NOT_FOR_A_FILE;
                }

                continue;
            }
            $values[$field] = $field === 'url' ? self::url($input, $errors) : self::label($input, $errors);
        }
        ValidationException::ifAny($errors);
        $media->forceFill($values)->save();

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
        try {
            return TutorialMedia::query()->getConnection()->transaction(function () use ($guide, $values, $kept, $alone): TutorialMedia {
                RowLocks::shop();
                if (!RowLocks::parent(TutorialGuide::class, $guide->id)) {
                    throw ValidationException::on('status', self::GUIDE_GONE);
                }
                self::assertRoomIn($guide);
                $placed = $kept !== null && $this->files->fits($kept->size);
                if ($kept !== null && !$placed && $alone === null) {
                    throw ValidationException::on('file', TutorialFiles::overQuotaMessage());
                }
                // Read back whole: a column it was not given (a file's url) is there too, as null.
                $media = TutorialMedia::query()->create($values + ($placed ? $kept->columns() : ($alone ?? [])) + [
                    'guide_id' => $guide->id,
                    'sort' => (int) TutorialMedia::query()->where('guide_id', $guide->id)->max('sort') + 1,
                ]);
                if ($placed) {
                    $this->files->place($kept);
                } elseif ($kept !== null) {
                    $this->files->drop($kept);
                }

                return $media->refresh();
            });
        } catch (\Throwable $e) {
            if ($kept !== null) {
                $this->files->drop($kept);
            }

            throw $e;
        }
    }

    /** @throws ValidationException 422 on `status`: the guide has Limits::MEDIA already */
    private static function assertRoomIn(TutorialGuide $guide): void
    {
        if (TutorialMedia::query()->where('guide_id', $guide->id)->count() >= Limits::MEDIA) {
            throw ValidationException::on('status', 'هر آموزش حداکثر ' . Persian::number(Limits::MEDIA) . ' رسانه دارد؛ یکی را پاک کنید تا جا باز شود.');
        }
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

        return $label === '' ? self::LINK_LABEL : $label;
    }
}

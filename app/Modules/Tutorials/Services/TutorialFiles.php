<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Services;

use App\Core\Exceptions\ValidationException;
use App\Core\Support\Files;
use App\Core\Support\Picture;
use App\Core\Support\Uploads;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\Limits as TelegramLimits;
use App\Modules\Tutorials\Enums\BotOnly;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Exceptions\DiskFullException;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Support\FileKinds;
use App\Modules\Tutorials\Support\KeptFile;
use App\Modules\Tutorials\Support\Limits;
use App\Modules\Tutorials\Support\Photos;
use App\Support\Persian;
use App\Support\Validation;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Log\LoggerInterface;

/**
 * The tutorials' folder (the container's `tutorials.path`; never in a backup): each shop's guides' files in a sub-folder
 * of its own (`<bot id>/`), each under a random name the shop makes, with its kind's extension. A file is judged by its
 * first bytes (FileKinds) and copied a chunk at a time — a 50 MB video is never in memory —, a picture written again
 * without its metadata (Photos), written whole to a temporary name first (KeptFile), put in place under its name only
 * with its row (place(), GuideMedia) or let go of (drop()) — a file the shop keeps copied for another row the same way
 * (duplicate()). Held to its kind's limit (Limits), an agent's shop to its quota (Limits::AGENT_QUOTA: the files on the
 * host, usage()), and refused while the host's disk is nearly full (Uploads::ROOM, the room every upload keeps:
 * DiskFullException). A row's `path` is trusted only in the shape this folder writes, in its own shop's sub-folder: a
 * row restored from elsewhere names no other file. Deleted by discard(), once what deleted its row is saved; one no row
 * names is put aside by sweep() (after a restore, and once a day) and deleted by purge() once no state kept from before
 * a restore can name it again.
 */
final class TutorialFiles
{
    /** Seconds a file no row names waits before the daily sweep puts it aside: its row may be on its way (SendBackupsTask). */
    public const ORPHAN_AGE = 3600;

    /** Days a file put aside is kept at the most, whatever kept state may still name it (purge()). */
    public const SWEPT_DAYS = 30;

    public const NO_FILE = 'فایلی انتخاب نشده است.';
    public const EMPTY = 'فایل خالی است؛ فایل دیگری بفرستید.';
    public const REFUSED = 'این فایل پذیرفته نمی‌شود: اسکریپت و صفحه وب (مثل php، html، svg یا js) را نمی‌شود گذاشت؛ عکس، ویدیو، GIF، برنامه، فایل فشرده یا PDF بفرستید.';

    /** A kept file's name: the shop's sub-folder (1), a random part, its extension. */
    private const KEPT = '~^(\d{1,20})/[0-9a-f]{32}\.[a-z0-9]{1,10}$~D';

    /** A file being written in a shop's sub-folder: write()'s, or a download's beside it (BotApi::downloadTo()). */
    private const PART = '~^\.[0-9a-f]{32}\.part(?:\.[0-9a-f]{8}\.part)?$~D';

    /** A shop's sub-folder's own folder of the files sweep() put aside, under their names: no row's path, no shop's id. */
    private const SWEPT = '.swept';

    /** Seconds after which a file being written is one a write that died left behind (sweep()). */
    private const PART_AGE = 3600;

    /** How much of a file is read at a time. */
    private const CHUNK = 65_536;

    /**
     * @param string $folder The tutorials' folder (the container's `tutorials.path`)
     * @param int $room The bytes the shop keeps free on its disk: every upload's room (Uploads::ROOM)
     */
    public function __construct(
        private readonly string $folder,
        private readonly BotApi $api,
        private readonly LoggerInterface $logger,
        private readonly int $room = Uploads::ROOM,
    ) {}

    /**
     * An upload written whole into the current shop's sub-folder, waiting for its row (place()), judged by its first
     * bytes: a photo (JPEG, PNG, WebP) — written again without its metadata (Photos), its size what is kept —, an
     * animation (GIF), a video (MP4), else a document — never a script or a page — each within its kind's most, an
     * agent's shop within its quota as it is now (GuideMedia checks it again with the row), and none while the disk is
     * nearly full. A file sent to the bot as a photo is Telegram's own picture, its metadata gone already (fromTelegram()).
     *
     * @param int $freed The bytes of the file it takes the place of (GuideMedia::replace()), free once it is in place
     * @throws ValidationException 422 on `file`
     * @throws DiskFullException 503: the host's disk nearly full
     * @throws \RuntimeException when the folder cannot be written
     */
    public function upload(UploadedFileInterface $file, int $freed = 0): KeptFile
    {
        if ($file->getError() === UPLOAD_ERR_NO_FILE) {
            throw ValidationException::on('file', self::NO_FILE);
        }
        $failure = Validation::uploadFailure($file);
        if ($failure !== null) {
            throw ValidationException::on('file', $failure);
        }
        $declared = (int) $file->getSize();
        if ($declared > max(Limits::VIDEO_BYTES, Limits::DOCUMENT_BYTES)) {
            throw ValidationException::on('file', self::tooLarge(MediaKind::Document));
        }
        $this->assertRoomFor($declared, $freed);

        $stream = $file->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $head = self::head($stream);
        $name = FileKinds::cleanName($file->getClientFilename());
        [$kind, $mime, $extension] = FileKinds::sniff($head) ?? [MediaKind::Document, FileKinds::DOWNLOAD, FileKinds::extension($name) ?? 'bin'];
        if ($kind === MediaKind::Document && (FileKinds::refusedName($name) || FileKinds::isMarkup($head))) {
            throw ValidationException::on('file', self::REFUSED);
        }
        if ($declared > self::limit($kind)) {
            throw ValidationException::on('file', self::tooLarge($kind));
        }

        $temporary = $this->write($head, $stream, self::limit($kind));
        if ($temporary === null) {
            throw ValidationException::on('file', self::tooLarge($kind));
        }
        if ($kind === MediaKind::Photo) {
            self::clean($temporary, $mime);
        }
        clearstatcache(true, $temporary);
        $size = (int) @filesize($temporary);
        if ($size === 0 || !$this->fits($size - $freed)) {
            Files::delete($temporary);

            throw ValidationException::on('file', $size === 0 ? self::EMPTY : self::overQuotaMessage());
        }

        return new KeptFile(self::nameFor($extension), $kind, $mime, $size, $name, $temporary);
    }

    /**
     * A file an admin sent the bot, downloaded into the current shop's sub-folder to wait for its row (place()) when
     * Telegram hands it over (BotApi's 20 MB) and it is what `$kind` says (a photo a picture; a video an MP4; an
     * animation a GIF or an MP4; a document anything but a script or a page) — within an agent's quota as it is now and
     * the disk's room. Else why it stays Telegram's alone: the bot still sends it by its file id. `$size` is what the
     * message said of it; `$freed` the bytes of the file it takes the place of (GuideMedia::replaceFromTelegram()), free
     * once it is in place.
     *
     * @throws ValidationException 422 on `file`: a document that is a script or a page, by its name or its bytes
     */
    public function fromTelegram(string $fileId, MediaKind $kind, ?string $fileName, ?int $size = null, int $freed = 0): KeptFile|BotOnly
    {
        $name = FileKinds::cleanName($fileName);
        if ($kind === MediaKind::Document && FileKinds::refusedName($name)) {
            throw ValidationException::on('file', self::REFUSED);
        }
        if ($size !== null && $size > BotApi::MAX_DOWNLOAD) {
            return BotOnly::TooBig;
        }
        if (!$this->fits(max(1, (int) $size) - $freed)) {
            return BotOnly::QuotaFull;
        }
        if (!$this->hasRoomFor((int) $size)) {
            return BotOnly::DiskFull;
        }
        try {
            $temporary = $this->directory() . '/.' . bin2hex(random_bytes(16)) . '.part';
            if (!$this->api->downloadTo($fileId, $temporary, BotApi::MAX_DOWNLOAD)) {
                return BotOnly::TooBig;
            }
        } catch (\RuntimeException $e) {
            // Telegram would not hand it over (TelegramApiException), or the folder cannot be written.
            $this->logger->warning('A tutorial file sent to the bot could not be downloaded; it stays Telegram\'s: {message}', ['message' => $e->getMessage()]);

            return BotOnly::NotDownloaded;
        }

        $head = (string) @file_get_contents($temporary, length: FileKinds::HEAD);
        $sniffed = FileKinds::sniff($head);
        if ($kind === MediaKind::Document && $sniffed === null && FileKinds::isMarkup($head)) {
            Files::delete($temporary);

            throw ValidationException::on('file', self::REFUSED);
        }
        $judged = match ($kind) {
            MediaKind::Photo, MediaKind::Video => $sniffed !== null && $sniffed[0] === $kind ? $sniffed : null,
            MediaKind::Animation => $sniffed !== null && $sniffed[0] !== MediaKind::Photo ? [MediaKind::Animation, $sniffed[1], $sniffed[2]] : null,
            default => [MediaKind::Document, FileKinds::DOWNLOAD, FileKinds::extension($name) ?? 'bin'],
        };
        $bytes = (int) @filesize($temporary);
        if ($judged === null || $bytes === 0) {
            Files::delete($temporary);

            return $judged === null ? BotOnly::OtherKind : BotOnly::NotDownloaded;
        }

        return new KeptFile(self::nameFor($judged[2]), $kind, $judged[1], $bytes, $name, $temporary);
    }

    /**
     * The item's file on the host — in its own shop's sub-folder, wherever that is (pathOf()) — copied a chunk at a time
     * into the current shop's, under a new name with its extension, written whole to a temporary name and waiting for its
     * row (place()) or let go of (drop()), as an upload is: its kind, type and name, its size what was written. Null when
     * the item has no file on the host — one deleted as it was about to be read (replaced in another panel) too. The quota
     * is the caller's: it counts the whole set it copies.
     *
     * @throws DiskFullException 503: the host's disk nearly full
     * @throws \RuntimeException when a file that is there cannot be read, or the copy cannot be written
     */
    public function duplicate(TutorialMedia $from): ?KeptFile
    {
        $source = $this->pathOf($from);
        if ($source === null) {
            return null;
        }
        if (!$this->hasRoomFor((int) @filesize($source))) {
            throw new DiskFullException();
        }
        $handle = @fopen($source, 'rb');
        if ($handle === false) {
            clearstatcache(true, $source);
            if (!is_file($source)) {
                return null;
            }

            throw new \RuntimeException("Cannot read {$from->path} in the tutorials' folder.");
        }
        $stream = Utils::streamFor($handle);
        try {
            // No limit: the file is one the shop keeps already, judged when it came.
            $temporary = $this->write(self::head($stream), $stream, PHP_INT_MAX) ?? throw new \RuntimeException("Cannot copy {$from->path}.");
        } finally {
            $stream->close();
        }
        clearstatcache(true, $temporary);

        return new KeptFile(
            self::nameFor(pathinfo((string) $from->path, PATHINFO_EXTENSION)),
            $from->kind,
            $from->mime ?? FileKinds::DOWNLOAD,
            (int) @filesize($temporary),
            $from->file_name,
            $temporary,
        );
    }

    /**
     * A file written whole put in place under its name, as its row is saved (GuideMedia, in the row's transaction).
     *
     * @throws \RuntimeException when it cannot be
     */
    public function place(KeptFile $file): void
    {
        $absolute = $this->absolute($file->path);
        if (!@rename($file->temporary, $absolute)) {
            throw new \RuntimeException("Cannot put {$file->path} in place in the tutorials' folder.");
        }
        @chmod($absolute, Files::fileMode());
    }

    /** A file whose row did not stand let go of: where it waited, or its place once put there (best effort). */
    public function drop(KeptFile $file): void
    {
        Files::delete($file->temporary);
        $this->discard($file->path);
    }

    /** The file a media row names, on the host; null for none, one gone, or a path this folder never wrote for its shop. */
    public function pathOf(TutorialMedia $media): ?string
    {
        $path = (string) $media->path;
        if (!$this->isKept($path, (int) $media->bot_id)) {
            return null;
        }
        $absolute = $this->absolute($path);

        return is_file($absolute) ? $absolute : null;
    }

    /** Whether the media row's file is on the host (`has_file`). */
    public function has(TutorialMedia $media): bool
    {
        return $this->pathOf($media) !== null;
    }

    /**
     * Whether the bot sends the item as a file: a picture on the host Telegram takes as no photo for its size (a long
     * scrolling screenshot: TelegramLimits::isPhoto()), read off its header. A picture the bot alone holds is Telegram's
     * own photo, which fits.
     */
    public function asFile(TutorialMedia $media): bool
    {
        $path = $media->kind === MediaKind::Photo ? $this->pathOf($media) : null;
        $size = $path === null ? null : Picture::sizeOfFile($path);

        return $size !== null && !TelegramLimits::isPhoto($size[0], $size[1]);
    }

    /**
     * The current shop's files nobody needs any more — the one place one is deleted —, by their names in the folder: once
     * what deleted their rows is saved. A name of another shop's sub-folder (a row restored from elsewhere) is passed
     * over. One the host will not let go of is logged, never thrown: what deleted it stands.
     */
    public function discard(string ...$paths): void
    {
        foreach ($paths as $path) {
            $absolute = $this->absolute($path);
            if ($this->isKept($path, CurrentBot::id()) && is_file($absolute) && !Files::delete($absolute)) {
                $this->logger->warning('The tutorial file {path} could not be deleted', ['path' => $path]);
            }
        }
    }

    /**
     * A shop's sub-folder set straight with its rows — every shop's for `$shop` null —: after a restore (its rows
     * replaced, its files not: never in a backup), and once a day (SendBackupsTask, `$age` ORPHAN_AGE). A file a row names
     * that was put aside comes back (a state kept from before a restore, restored); a file no row names, `$age` seconds old
     * at least, is put aside (SWEPT, its time the time it went there: purge()); and a file being written that a write which
     * died left there over an hour is deleted. A row whose file is not on the host keeps naming it — put back by hand
     * (a move to another host), it shows again —, counted in no quota meanwhile (usage()). Only names in the shapes this
     * folder writes, in the folder of the shop their rows are of: nothing else is touched. Never throws: what cannot be
     * moved is logged. How many were put aside or deleted.
     */
    public function sweep(?int $shop = null, int $age = 0): int
    {
        $swept = 0;
        foreach ($shop === null ? $this->shops() : [$shop] as $bot) {
            try {
                $this->bringBack($bot);
            } catch (\Throwable $e) {
                $this->logger->warning('The tutorial files of shop {shop} were not swept: {message}', ['shop' => $bot, 'message' => $e->getMessage()]);

                continue;
            }
            $swept += $this->putAside($bot, $age);
        }

        return $swept;
    }

    /**
     * The files sweep() put aside in the shop's sub-folder before `$before` (a unix time) deleted: no state kept from
     * before a restore can name them any more (Backups::tidyTutorials()) — and those put aside over SWEPT_DAYS ago
     * whatever may name them: a state kept long ago does not hold the disk for good. How many went.
     */
    public function purge(int $shop, int $before): int
    {
        $before = max($before, time() - self::SWEPT_DAYS * 86400);
        $directory = $this->folder . '/' . $shop . '/' . self::SWEPT;
        $purged = 0;
        foreach (self::names($directory) as $name) {
            $path = $directory . '/' . $name;
            if (!$this->isKept($shop . '/' . $name, $shop) || !is_file($path) || is_link($path) || (Files::modifiedAt($path) ?? PHP_INT_MAX) >= $before) {
                continue;
            }
            if (Files::delete($path)) {
                $purged++;
            } else {
                $this->logger->warning('The tutorial file {path} put aside could not be deleted', ['path' => $shop . '/' . self::SWEPT . '/' . $name]);
            }
        }

        return $purged;
    }

    /**
     * The shops with a sub-folder here or a row naming a file: each one's bot id.
     *
     * @return list<int>
     */
    public function shops(): array
    {
        $shops = [];
        foreach (@scandir($this->folder) ?: [] as $name) {
            if (preg_match('/^\d{1,18}$/D', $name) === 1 && is_dir($this->folder . '/' . $name) && !is_link($this->folder . '/' . $name)) {
                $shops[(int) $name] = true;
            }
        }
        foreach (TutorialMedia::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereNotNull('path')->distinct()->pluck('bot_id') as $bot) {
            $shops[(int) $bot] = true;
        }

        return array_keys($shops);
    }

    /**
     * What the current shop's files take of the host, all together, in bytes: those its rows name in their place
     * (pathOf()) — a row whose file is gone (a restore on another host) takes nothing until its file is back — and those
     * sweep() put aside, until purge() deletes them.
     */
    public function usage(): int
    {
        $bytes = 0;
        foreach (TutorialMedia::query()->whereNotNull('path')->get(['id', 'bot_id', 'path', 'size']) as $media) {
            $bytes += $this->pathOf($media) === null ? 0 : (int) $media->size;
        }
        $aside = $this->folder . '/' . CurrentBot::id() . '/' . self::SWEPT;
        foreach (self::names($aside) as $name) {
            $path = $aside . '/' . $name;
            $bytes += is_file($path) && !is_link($path) ? (int) @filesize($path) : 0;
        }

        return $bytes;
    }

    /** The most an agent's shop's files may take (Limits::AGENT_QUOTA); null for the main shop, which has no quota. */
    public function quota(): ?int
    {
        return CurrentBot::isMain() ? null : Limits::AGENT_QUOTA;
    }

    /** Whether `$bytes` more fit in the current shop's quota as its rows say now (the main shop's always do). */
    public function fits(int $bytes): bool
    {
        $quota = $this->quota();

        return $quota === null || $bytes <= $quota - $this->usage();
    }

    /** The most a kind's file may be. */
    public static function limit(MediaKind $kind): int
    {
        return match ($kind) {
            MediaKind::Photo => Limits::PHOTO_BYTES,
            MediaKind::Video, MediaKind::Animation => Limits::VIDEO_BYTES,
            default => Limits::DOCUMENT_BYTES,
        };
    }

    /** «حجم ویدیو حداکثر ۵۰ مگابایت می‌تواند باشد.» */
    public static function tooLarge(MediaKind $kind): string
    {
        $what = match ($kind) {
            MediaKind::Photo => 'عکس',
            MediaKind::Video => 'ویدیو',
            MediaKind::Animation => 'GIF',
            default => 'فایل',
        };

        return "حجم {$what} حداکثر " . Persian::number(intdiv(self::limit($kind), 1024 * 1024)) . ' مگابایت می‌تواند باشد.';
    }

    /** An agent's shop's files would pass its quota. */
    public static function overQuotaMessage(): string
    {
        return 'فایل‌های آموزش این فروشگاه روی هم حداکثر ' . Persian::number(intdiv(Limits::AGENT_QUOTA, 1024 * 1024))
            . ' مگابایت می‌شوند و برای این فایل جا نیست؛ چند فایل دیگر را حذف کنید، یا ویدیو را به صورت لینک بگذارید.';
    }

    /**
     * The upload's head and the rest after it, copied into the current shop's sub-folder under a temporary name: where it
     * is, or null — nothing kept — once it runs past `$limit` bytes. Nothing is left behind when the copy fails.
     *
     * @throws \RuntimeException when the folder cannot be written, or the upload cannot be read
     */
    private function write(string $head, StreamInterface $rest, int $limit): ?string
    {
        $directory = $this->directory();
        $temporary = $directory . '/.' . bin2hex(random_bytes(16)) . '.part';
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            throw new \RuntimeException("Cannot write in {$directory}.");
        }
        @chmod($temporary, Files::FILE_MODE);

        $written = 0;
        $complete = false;
        try {
            $chunk = $head;
            while ($chunk !== '') {
                $written += strlen($chunk);
                if ($written > $limit || @fwrite($handle, $chunk) !== strlen($chunk)) {
                    break;
                }
                $chunk = $rest->eof() ? '' : $rest->read(self::CHUNK);
            }
            $complete = $chunk === '' && @fflush($handle);
        } finally {
            fclose($handle);
            if (!$complete) {
                Files::delete($temporary);
            }
        }
        if (!$complete) {
            if ($written > $limit) {
                return null;
            }

            throw new \RuntimeException("Cannot write a file in {$directory}.");
        }

        return $temporary;
    }

    /** A new name in the current shop's sub-folder for a file of that extension. */
    private static function nameFor(string $extension): string
    {
        return CurrentBot::id() . '/' . bin2hex(random_bytes(16)) . '.' . $extension;
    }

    /** The first bytes of a stream, enough to tell its kind (FileKinds::HEAD) — or all of a smaller one. */
    private static function head(StreamInterface $stream): string
    {
        $head = '';
        while (strlen($head) < FileKinds::HEAD && !$stream->eof()) {
            $chunk = $stream->read(FileKinds::HEAD - strlen($head));
            if ($chunk === '') {
                break;
            }
            $head .= $chunk;
        }

        return $head;
    }

    /**
     * The current shop's sub-folder, made when it is not there.
     *
     * @throws \RuntimeException when it cannot be written
     */
    private function directory(): string
    {
        $directory = $this->folder . '/' . CurrentBot::id();
        if (!Files::writableDirectory($directory)) {
            throw new \RuntimeException("The tutorials' folder {$directory} is not writable.");
        }

        return $directory;
    }

    /** @return list<string> The names in a folder; none for one not there, a link, or one that cannot be read. */
    private static function names(string $directory): array
    {
        return is_dir($directory) && !is_link($directory) ? @scandir($directory) ?: [] : [];
    }

    /** Each file the shop's rows name that sweep() put aside, back in place. */
    private function bringBack(int $shop): void
    {
        foreach (TutorialMedia::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('bot_id', $shop)->whereNotNull('path')->pluck('path') as $path) {
            $path = (string) $path;
            $absolute = $this->absolute($path);
            $aside = $this->folder . '/' . $shop . '/' . self::SWEPT . '/' . basename($path);
            if ($this->isKept($path, $shop) && !is_file($absolute) && is_file($aside) && !is_link($aside) && !@rename($aside, $absolute)) {
                $this->logger->warning('The tutorial file {path} put aside could not be put back', ['path' => $path]);
            }
        }
    }

    /**
     * The files of the shop's sub-folder no row names, `$age` seconds old at least, put aside (SWEPT, timed now), and the
     * ones being written a write which died left over an hour ago deleted (sweep()). How many.
     */
    private function putAside(int $shop, int $age): int
    {
        $directory = $this->folder . '/' . $shop;
        $names = self::names($directory);
        if ($names === []) {
            return 0;
        }
        try {
            $named = array_flip(array_map(strval(...), TutorialMedia::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('bot_id', $shop)->whereNotNull('path')->pluck('path')->all()));
        } catch (\Throwable $e) {
            $this->logger->warning('The tutorial files of shop {shop} were not swept: {message}', ['shop' => $shop, 'message' => $e->getMessage()]);

            return 0;
        }
        $swept = 0;
        foreach ($names as $name) {
            $path = $directory . '/' . $name;
            if (!is_file($path) || is_link($path)) {
                continue;
            }
            $modified = Files::modifiedAt($path) ?? PHP_INT_MAX;
            if (preg_match(self::PART, $name) === 1 && $modified < time() - self::PART_AGE) {
                if (Files::delete($path)) {
                    $swept++;
                } else {
                    $this->logger->warning('The tutorial file {path} could not be deleted', ['path' => $shop . '/' . $name]);
                }
            } elseif ($this->isKept($shop . '/' . $name, $shop) && !isset($named[$shop . '/' . $name]) && ($age === 0 || $modified < time() - $age)) {
                $aside = $directory . '/' . self::SWEPT;
                if (Files::writableDirectory($aside) && Files::delete($aside . '/' . $name) && @rename($path, $aside . '/' . $name)) {
                    @touch($aside . '/' . $name);
                    $swept++;
                } else {
                    $this->logger->warning('The tutorial file {path} could not be put aside', ['path' => $shop . '/' . $name]);
                }
            }
        }

        return $swept;
    }

    /** Whether a row's `path` is in the shape this folder writes, in `$shop`'s own sub-folder. */
    private function isKept(string $path, int $shop): bool
    {
        return preg_match(self::KEPT, $path, $match) === 1 && (int) $match[1] === $shop;
    }

    /**
     * An uploaded picture written again without its metadata, in place (Photos::cleaned()) — deleted when that cannot be
     * written whole.
     *
     * @throws \RuntimeException when it cannot be written again
     */
    private static function clean(string $path, string $mime): void
    {
        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || $bytes === '') {
            return;
        }
        $cleaned = Photos::cleaned($bytes, $mime);
        if ($cleaned !== $bytes && @file_put_contents($path, $cleaned) !== strlen($cleaned)) {
            Files::delete($path);

            throw new \RuntimeException("Cannot write a picture again in {$path}.");
        }
    }

    private function absolute(string $path): string
    {
        return $this->folder . '/' . $path;
    }

    /**
     * `$bytes` more on the host, `$freed` of them let go of once they are in place: the quota counts what is left, the
     * disk the whole (the old file stays until then).
     *
     * @throws ValidationException 422 on `file`: an agent's shop past its quota
     * @throws DiskFullException 503: the disk nearly full
     */
    private function assertRoomFor(int $bytes, int $freed = 0): void
    {
        if (!$this->fits($bytes - $freed)) {
            throw ValidationException::on('file', self::overQuotaMessage());
        }
        if (!$this->hasRoomFor($bytes)) {
            throw new DiskFullException();
        }
    }

    /** Whether the disk keeps the room the shop keeps free with `$bytes` more on it (logged when not); a host that does not say has room. */
    private function hasRoomFor(int $bytes): bool
    {
        $free = Files::freeSpace($this->folder);
        if ($free === null || $free - $bytes >= $this->room) {
            return true;
        }
        $this->logger->warning('A tutorial file was refused: the disk of the tutorials\' folder has {free} MB free, under the {room} MB the shop keeps free', [
            'free' => (int) floor($free / 1048576),
            'room' => intdiv($this->room, 1048576),
        ]);

        return false;
    }
}

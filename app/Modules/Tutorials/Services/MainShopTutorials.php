<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Services;

use App\Core\Database\Sorting;
use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Enums\PlatformKind;
use App\Modules\Tutorials\Exceptions\DiskFullException;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Support\KeptFile;
use App\Modules\Tutorials\Support\Limits;
use App\Modules\Tutorials\Support\RowLocks;
use Illuminate\Database\Eloquent\Collection;

/**
 * «کپی از فروشگاه اصلی» (in an agent's shop: the agent's, and the owner's working it): the main shop's «آموزش» as
 * customers see it added to the agent's as «بازگرداندن پیش‌فرض‌ها» adds the defaults (DefaultTutorials) — what it
 * lacks by name and title, after its own, nothing it has changed —, the files copied into the agent's sub-folder within
 * its quota. The main bot's Telegram file ids stay behind: the agent's bot uploads a copied file the first time it sends
 * it.
 */
final class MainShopTutorials
{
    public const IN_MAIN = 'آموزش‌های فروشگاه اصلی را فقط در فروشگاه نماینده‌ها می‌شود کپی کرد؛ اینجا خود فروشگاه اصلی است.';

    public function __construct(
        private readonly TutorialFiles $files,
    ) {}

    /**
     * The main shop's devices customers see (TutorialPlatform::published()) and their switched-on guides added to the
     * current shop: each device it has none of that name for, each guide its device of that name has none of that title
     * for, within the limits; files copied while they fit the shop's quota (else `no_room`), one the main bot alone holds
     * left out (`bot_only`). Guide by guide, each in one short transaction that counts and measures again with the shop's
     * row held (write()). A throw drops that guide's files and ends the run there: what was added stays, and a run again
     * adds the rest.
     *
     * @return array{added: array{platforms: int, guides: int, media: int}, left_out: array{bot_only: int, no_room: int}}
     * @throws ValidationException 422 on `status` in the main shop
     * @throws DiskFullException 503: the host's disk nearly full
     * @throws \RuntimeException when the tutorials' folder cannot be written
     */
    public function copyInto(): array
    {
        if (CurrentBot::isMain()) {
            throw ValidationException::on('status', self::IN_MAIN);
        }
        $added = ['platforms' => 0, 'guides' => 0, 'media' => 0];
        $leftOut = ['bot_only' => 0, 'no_room' => 0];
        $room = $this->room();
        foreach (self::mainDevices() as $source) {
            if (!self::platformFor($source, $added)) {
                continue;
            }
            foreach ($source->guides as $guide) {
                $this->addGuide($source, $guide, $room, $added, $leftOut);
            }
        }

        return ['added' => $added, 'left_out' => $leftOut];
    }

    /**
     * The main shop's devices customers see with their switched-on guides and the guides' media, in order — read in the
     * main shop, all of it loaded there: a relation read later would be the current shop's.
     *
     * @return Collection<int, TutorialPlatform>
     */
    private static function mainDevices(): Collection
    {
        return CurrentBot::run(CurrentBot::main(), static fn(): Collection => TutorialPlatform::published());
    }

    /**
     * Whether the current shop has a device of the source's name — made as the source is, switched on and after its own,
     * when it had none and has room —, with the shop's row held (RowLocks).
     *
     * @param array{platforms: int, guides: int, media: int} $added
     */
    private static function platformFor(TutorialPlatform $source, array &$added): bool
    {
        return TutorialPlatform::query()->getConnection()->transaction(static function () use ($source, &$added): bool {
            RowLocks::shop();
            if (self::named($source) !== null) {
                return true;
            }
            if (TutorialPlatform::query()->count() >= Limits::PLATFORMS) {
                return false;
            }
            TutorialPlatform::query()->create([
                'name' => $source->name, 'emoji_id' => $source->emoji_id, 'note' => $source->note,
                'kind' => $source->storedKind() ?? PlatformKind::Other,
                'is_active' => true, 'sort' => Sorting::next(TutorialPlatform::class),
            ]);
            $added['platforms']++;

            return true;
        });
    }

    /**
     * The source guide added to the current shop's device of its device's name, when that device lacks it and has room:
     * its files copied first, each while it fits `$room` with the ones copied before it, then its rows in one transaction
     * (write(), which leaves `$room` as it measured it less what it put in place). Counted only once it stands.
     *
     * @param int|null $room What the shop's quota leaves (room()), as last measured
     * @param array{platforms: int, guides: int, media: int} $added
     * @param array{bot_only: int, no_room: int} $leftOut
     * @throws DiskFullException
     * @throws \RuntimeException
     */
    private function addGuide(TutorialPlatform $source, TutorialGuide $guide, ?int &$room, array &$added, array &$leftOut): void
    {
        if (!self::lacks(self::named($source), $guide->title)) {
            return;
        }
        $counts = ['bot_only' => 0, 'no_room' => 0];
        $items = [];
        try {
            $pending = 0;
            foreach ($guide->media as $media) {
                $item = $this->item($media, $room, $pending, $counts);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
            $written = $this->write($source, $guide, $items, $room, $counts);
        } catch (\Throwable $e) {
            $this->dropAll($items);

            throw $e;
        }
        if ($written === null) {
            $this->dropAll($items);

            return;
        }
        $added['guides']++;
        $added['media'] += $written;
        $leftOut['bot_only'] += $counts['bot_only'];
        $leftOut['no_room'] += $counts['no_room'];
    }

    /**
     * A source item as its copy's row: a link as it is; a file on the host copied into the current shop's sub-folder
     * (TutorialFiles::duplicate()) when it fits `$room` with the guide's files copied before it (`$pending` bytes, not yet
     * in place), else counted `no_room`; a file only Telegram holds counted `bot_only`. Null for one left out — and,
     * uncounted, for one of a kind this version does not know (a row restored from a newer one).
     *
     * @param array{bot_only: int, no_room: int} $counts
     * @return array{values: array<string, mixed>, kept: KeptFile|null}|null
     * @throws DiskFullException
     * @throws \RuntimeException
     */
    private function item(TutorialMedia $media, ?int $room, int &$pending, array &$counts): ?array
    {
        $kind = $media->storedKind();
        if ($kind === null) {
            return null;
        }
        $values = ['kind' => $kind, 'caption' => $media->caption];
        if ($kind === MediaKind::Link) {
            return ['values' => $values + ['url' => $media->url, 'label' => $media->label], 'kept' => null];
        }
        $path = $this->files->pathOf($media);
        if ($path !== null && $room !== null && $pending + (int) @filesize($path) > $room) {
            $counts['no_room']++;

            return null;
        }
        $kept = $path === null ? null : $this->files->duplicate($media);
        if ($kept === null) {
            $counts['bot_only'] += (int) ((string) $media->telegram_file_id !== '');

            return null;
        }
        $pending += $kept->size;

        return ['values' => $values + ['file_name' => $kept->fileName], 'kept' => $kept];
    }

    /**
     * The guide's rows in one transaction, with the shop's row and its device's held (RowLocks): the device found again by
     * name and the guide counted again — null, nothing written, when the device is gone or has the guide or no room for it
     * now. With files to put in place, the quota is measured again there, once — the count that decides —, each file
     * fitting what is left after the ones put in place before it (one that does not is dropped, counted `no_room`), and
     * `$room` is left as that. How many media rows it wrote.
     *
     * @param list<array{values: array<string, mixed>, kept: KeptFile|null}> $items
     * @param array{bot_only: int, no_room: int} $counts
     */
    private function write(TutorialPlatform $source, TutorialGuide $guide, array $items, ?int &$room, array &$counts): ?int
    {
        return TutorialGuide::query()->getConnection()->transaction(function () use ($source, $guide, $items, &$room, &$counts): ?int {
            RowLocks::shop();
            $platform = self::named($source);
            if ($platform === null || !RowLocks::parent(TutorialPlatform::class, $platform->id) || !self::lacks($platform, $guide->title)) {
                return null;
            }
            $copy = TutorialGuide::query()->create([
                'platform_id' => $platform->id, 'title' => $guide->title, 'emoji_id' => $guide->emoji_id, 'body' => $guide->body,
                'links' => $guide->links, 'import_url' => $guide->import_url, 'featured' => $guide->featured, 'is_active' => true,
                'sort' => TutorialGuide::nextSort($platform->id),
            ]);
            $left = array_filter(array_column($items, 'kept')) === [] ? $room : $this->room();
            $sort = 0;
            foreach ($items as ['values' => $values, 'kept' => $kept]) {
                if ($kept !== null && $left !== null && $kept->size > $left) {
                    $this->files->drop($kept);
                    $counts['no_room']++;

                    continue;
                }
                TutorialMedia::query()->create($values + ($kept?->columns() ?? []) + ['guide_id' => $copy->id, 'sort' => ++$sort]);
                if ($kept !== null) {
                    $this->files->place($kept);
                    $left = $left === null ? null : $left - $kept->size;
                }
            }
            $room = $left;

            return $sort;
        });
    }

    /** What the current shop's quota leaves of its files, measured now (TutorialFiles::usage()); null for none. */
    private function room(): ?int
    {
        $quota = $this->files->quota();

        return $quota === null ? null : $quota - $this->files->usage();
    }

    /** The current shop's device of the source's name, by the database's comparison (as its unique index compares names). */
    private static function named(TutorialPlatform $source): ?TutorialPlatform
    {
        return TutorialPlatform::query()->where('name', $source->name)->first();
    }

    /** Whether a guide of that title has a place: no device yet, the shop with room for one; else on the device, none of that title and room. */
    private static function lacks(?TutorialPlatform $platform, string $title): bool
    {
        if ($platform === null) {
            return TutorialPlatform::query()->count() < Limits::PLATFORMS;
        }
        $guides = TutorialGuide::query()->where('platform_id', $platform->id);

        return !(clone $guides)->where('title', $title)->exists() && $guides->count() < Limits::GUIDES;
    }

    /**
     * Every file copied for a guide whose rows did not stand let go of — put in place or not.
     *
     * @param list<array{values: array<string, mixed>, kept: KeptFile|null}> $items
     */
    private function dropAll(array $items): void
    {
        foreach ($items as ['kept' => $kept]) {
            if ($kept !== null) {
                $this->files->drop($kept);
            }
        }
    }
}

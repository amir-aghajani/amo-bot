<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Services;

use App\Core\Exceptions\ValidationException;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Exceptions\DiskFullException;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Support\KeptFile;
use App\Modules\Tutorials\Support\Limits;
use App\Modules\Tutorials\Support\RowLocks;
use App\Support\Input;
use App\Support\Persian;

/**
 * A guide copied to a device of the shop — its own or another — as a draft: switched off (customers never see a copy
 * half edited) and not ⭐, after the device's guides, under the title given or the first free of «{title}», «{title}
 * (کپی)», «{title} (کپی ۲)» … «(کپی ۹)» — picked with the device held, the database saying which are taken as its
 * unique index says it, so two copies at once take one each. Its words as they are, and its media in order: links;
 * files on the host duplicated (TutorialFiles::duplicate()), the bot's file id kept — the same shop's bot —; files the
 * bot alone holds, by their file id, and so is one the bot holds whose host file went as it was about to be copied. An
 * item neither holds, or one whose check fails, is left out and counted. The files are copied before the rows are
 * written (a long copy holds no lock), an agent's shop held to its quota for them all, before and again with the shop's
 * row held; whatever stops the copy lets every one of them go.
 */
final class GuideCopier
{
    public const NO_FREE_TITLE = 'نامی برای کپی پیدا نشد؛ یک نام بنویسید.';

    /** The copies' marks tried after the title itself: «(کپی)», then «(کپی ۲)» to «(کپی ۹)». */
    private const COPIES = 9;

    /**
     * What a cut leaves at a title's end that goes before its mark: the spaces and controls PHP's rtrim() takes, and the
     * joiners (ZWNJ, ZWJ) — exactly these, as the panel's lib/tutorials/copy-title.ts takes them.
     */
    private const TRAILING = '/[ \t\n\r\x{0B}\x{00}\x{200C}\x{200D}]+\z/u';

    public function __construct(
        private readonly Tutorials $tutorials,
        private readonly TutorialFiles $files,
    ) {}

    /**
     * The copy, with its media, and how many of the guide's media were left out.
     *
     * @param array<string, mixed> $input platform_id (required), title (optional)
     * @return array{guide: TutorialGuide, left_out: int}
     * @throws ValidationException 422 on platform_id, title, status (target full), file (quota)
     * @throws DiskFullException 503
     */
    public function copy(TutorialGuide $guide, array $input): array
    {
        $platformId = Input::integer($input, 'platform_id');
        $platform = $platformId === null ? null : TutorialPlatform::query()->find($platformId);
        if ($platform === null) {
            throw ValidationException::on('platform_id', Tutorials::NO_PLATFORM);
        }
        $given = Input::text($input, 'title');
        $errors = [];
        // One given is held to a title's rules on the device; else the guide's own, a free one of it picked as it is saved.
        [$title, $emoji] = Tutorials::guideTitle(['title' => $given === '' ? $guide->title : $given], $given === '' ? null : $platform->id, null, $guide->emoji_id, $errors);
        ValidationException::ifAny($errors);
        if ($given === '' && self::freeOn($platform->id, $title) === null) {
            throw ValidationException::on('title', self::NO_FREE_TITLE);
        }
        if (TutorialGuide::query()->where('platform_id', $platform->id)->count() >= Limits::GUIDES) {
            throw ValidationException::on('status', Tutorials::guidesFull());
        }

        [$items, $leftOut] = $this->items($guide);
        if (!$this->files->fits(array_sum(array_map(static fn(array $item): int => (int) $item['from']?->size, $items)))) {
            throw ValidationException::on('file', TutorialFiles::overQuotaMessage());
        }
        $values = [
            'platform_id' => $platform->id,
            'title' => $title,
            'emoji_id' => $emoji,
            'body' => $guide->body,
            'links' => $guide->links,
            'import_url' => $guide->import_url,
            'featured' => false,
            'is_active' => false,
        ];

        /** @var array<int, KeptFile> $kept by the item's place in `$items` */
        $kept = [];
        try {
            foreach ($items as $i => $item) {
                if ($item['from'] === null) {
                    continue;
                }
                $file = $this->files->duplicate($item['from']);
                if ($file !== null) {
                    $kept[$i] = $file;
                } elseif ($item['alone'] !== null) {
                    // Its host file gone since it was looked at: the bot holds it still.
                    $items[$i]['values'] = $item['alone'];
                } else {
                    unset($items[$i]);
                    $leftOut++;
                }
            }
            $copy = TutorialGuide::query()->getConnection()->transaction(function () use ($values, $items, $kept, $given): TutorialGuide {
                RowLocks::shop();
                if (!$this->files->fits(array_sum(array_map(static fn(KeptFile $file): int => $file->size, $kept)))) {
                    throw ValidationException::on('file', TutorialFiles::overQuotaMessage());
                }
                if ($given === '') {
                    // With the device held: a copy saved meanwhile has taken its title already.
                    if (!RowLocks::parent(TutorialPlatform::class, $values['platform_id'])) {
                        throw ValidationException::on('platform_id', Tutorials::NO_PLATFORM);
                    }
                    $values['title'] = self::freeOn($values['platform_id'], $values['title']) ?? throw ValidationException::on('title', self::NO_FREE_TITLE);
                }
                $copy = new TutorialGuide();
                Tutorials::insertGuide($copy, $values);
                $sort = 0;
                foreach ($items as $i => $item) {
                    TutorialMedia::query()->create($item['values'] + (isset($kept[$i]) ? $kept[$i]->columns() : []) + ['guide_id' => $copy->id, 'sort' => ++$sort]);
                }
                foreach ($kept as $file) {
                    $this->files->place($file);
                }

                return $copy;
            });
        } catch (\Throwable $e) {
            foreach ($kept as $file) {
                $this->files->drop($file);
            }

            throw $e;
        }

        return ['guide' => $copy->refresh()->load('media'), 'left_out' => $leftOut];
    }

    /**
     * A copy's titles, the first free one taken (copy() asks the database which is): «{title}», «{title} (کپی)»,
     * «{title} (کپی ۲)» … «{title} (کپی ۹)», in order — the title cut (in characters) so each stays within
     * Tutorials::TITLE_MAX, what the cut leaves at its end before the mark taken off (TRAILING). The panel offers the
     * first of them its tree does not hold (lib/tutorials/copy-title.ts), by the same rules.
     *
     * @return list<string>
     */
    public static function candidates(string $title): array
    {
        $candidates = [];
        for ($n = 0; $n <= self::COPIES; $n++) {
            $mark = match ($n) {
                0 => '',
                1 => ' (کپی)',
                default => ' (کپی ' . Persian::number($n) . ')',
            };
            $cut = mb_substr($title, 0, Tutorials::TITLE_MAX - mb_strlen($mark));
            $candidates[] = (preg_replace(self::TRAILING, '', $cut) ?? $cut) . $mark;
        }

        return $candidates;
    }

    /** The first of the copy's titles (candidates()) no guide of the device has, as the database compares them; null for none. */
    private static function freeOn(int $platformId, string $title): ?string
    {
        foreach (self::candidates($title) as $candidate) {
            if (!TutorialGuide::query()->where('platform_id', $platformId)->where('title', $candidate)->exists()) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The guide's media as the copy takes them, in order — each one's columns; the item whose host file is duplicated for
     * it; and, for one the shop's bot holds too, its columns by its file id alone (`alone`), should its host file go
     * before it is copied —, and how many are left out: those the editors see neither on the host nor held by the
     * shop's bot, or unchecked (Tutorials::presentMedia(), which logs a check that failed).
     *
     * @return array{array<int, array{values: array<string, mixed>, from: TutorialMedia|null, alone: array<string, mixed>|null}>, int}
     */
    private function items(TutorialGuide $guide): array
    {
        $items = [];
        $leftOut = 0;
        foreach ($guide->media()->get() as $media) {
            $seen = $this->tutorials->presentMedia($media);
            if ($seen['check_failed'] === true) {
                $leftOut++;

                continue;
            }
            if ($seen['kind'] === MediaKind::Link->value) {
                $items[] = ['values' => ['kind' => MediaKind::Link, 'url' => $media->url, 'label' => $media->label, 'caption' => $media->caption], 'from' => null, 'alone' => null];

                continue;
            }
            $file = [
                'kind' => $media->kind,
                'file_name' => $media->file_name,
                'telegram_file_id' => $media->telegram_file_id,
                'telegram_bot' => $media->telegram_bot,
                'caption' => $media->caption,
            ];
            $alone = $seen['in_telegram'] === true ? $file + ['path' => null, 'mime' => $media->mime, 'size' => $media->size] : null;
            if ($seen['has_file'] === true) {
                $items[] = ['values' => $file, 'from' => $media, 'alone' => $alone];
            } elseif ($alone !== null) {
                $items[] = ['values' => $alone, 'from' => null, 'alone' => null];
            } else {
                $leftOut++;
            }
        }

        return [$items, $leftOut];
    }
}

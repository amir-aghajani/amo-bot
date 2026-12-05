<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\MirzaBot;

use App\Modules\Imports\Records\ImportedTutorial;
use App\Modules\Imports\Staging\Staged;
use App\Support\Persian;

/**
 * A bot of MirzaBot's line's «📚 آموزش», read alike: each guide (`help`: its name, its description sent as Telegram HTML,
 * a picture, video or file by its Telegram file id) under its category while the bot listed guides by category
 * (`categoryhelp` «1»), else all under one device; Faoxima's install link of a guide (`app_title`, `app_link`); and
 * MirzaBot's app download links (`app`, its «🔗 لینک دانلود برنامه»), a guide each under a device of that name. A file id
 * is the other bot's alone — its token, and so which bot it was, is in its config.php, never in its database —: a guide
 * comes without its file (withFiles()).
 */
final class Tutorials
{
    /** The device every guide goes under while the bot listed them without categories. */
    public const ONE_LIST = '📚 آموزش‌ها';

    /** MirzaBot's button for its app links (its lang's `keyboard.appDownloadLink`): the device they go under. */
    public const APPS = '🔗 لینک دانلود برنامه';

    /** The label Faoxima gives a guide's install link without a title of its own. */
    private const APP_LINK = 'دانلود برنامه';

    /** The files a guide was sent with (`type_Media_os`): any other was never shown. */
    private const FILES = ['photo', 'video', 'document'];

    private const FILES_LEFT = '%s آموزش در ربات قبلی عکس، ویدیو یا فایل داشت که فقط خود آن ربات می‌توانست بفرستد (هر ربات فایل‌های تلگرام خودش را دارد)؛ متن و لینک‌هایشان می‌آید، فایلشان را بعد از انتقال در «ربات › آموزش‌ها» دوباره بگذارید.';
    private const SWITCHED_OFF = '%s آموزش خاموش می‌آید تا اول در «ربات › آموزش‌ها» بررسی‌شان کنید و بعد روشنشان کنید؛ آموزشی که هم‌نامش در همان دستگاه فروشگاه هست، همان‌طور که هست می‌ماند.';

    /**
     * The guides and — with `$apps`, MirzaBot's — the app links, each under its staged row's key (Staged's seq), the two
     * tables walked together in the copy's order: a bot keeps a handful of each.
     *
     * @return iterable<int, ImportedTutorial>
     */
    public static function tutorials(Staged $staged, int $after = 0, bool $apps = true): iterable
    {
        $byCategory = Config::of($staged)->is(Config::SETTING, 'categoryhelp', '1');
        $rows = [];
        foreach ($staged->rows('help', $after) as $seq => $row) {
            $rows[$seq] = self::guide($row, $seq, $byCategory);
        }
        foreach ($apps ? $staged->rows('app', $after) : [] as $seq => $row) {
            $rows[$seq] = self::app($row, $seq);
        }
        ksort($rows);
        foreach ($rows as $seq => $tutorial) {
            if ($tutorial !== null) {
                yield $seq => $tutorial;
            }
        }
    }

    /** How many guides were sent with a file: they come without it. */
    public static function withFiles(Staged $staged): int
    {
        $count = 0;
        foreach ($staged->rows('help') as $row) {
            $count += self::name($row['name_os'] ?? null) !== null && Cell::text($row['Media_os'] ?? null) !== null
                && in_array(strtolower(trim((string) ($row['type_Media_os'] ?? ''))), self::FILES, true) ? 1 : 0;
        }

        return $count;
    }

    /**
     * What the owner is told of the guides that would come (`$tutorials`): that they come switched off, and how many
     * leave their file behind.
     *
     * @return list<string>
     */
    public static function warnings(Staged $staged, int $tutorials): array
    {
        $files = self::withFiles($staged);

        return array_values(array_filter([
            $tutorials > 0 ? sprintf(self::SWITCHED_OFF, Persian::number($tutorials)) : null,
            $files > 0 ? sprintf(self::FILES_LEFT, Persian::number($files)) : null,
        ]));
    }

    /**
     * A guide: under its category while the bot listed them so — «0», what MirzaBot writes for a guide added while it did
     * not (admin.php, `add_name_help`), and none, under the one list —; null without a name.
     *
     * @param array<string, ?string> $row
     */
    private static function guide(array $row, int $seq, bool $byCategory): ?ImportedTutorial
    {
        $title = self::name($row['name_os'] ?? null);
        if ($title === null) {
            return null;
        }
        $category = $byCategory ? self::name($row['category'] ?? null) : null;
        $category = $category === '0' ? null : $category;
        $link = Cell::text($row['app_link'] ?? null);

        return new ImportedTutorial(
            key: 'help:' . (Cell::text($row['id'] ?? null) ?? "#{$seq}"),
            deviceKey: $category === null ? 'list' : "category:{$category}",
            device: $category ?? self::ONE_LIST,
            title: $title,
            text: Cell::text($row['Description_os'] ?? null),
            links: $link === null ? [] : [['label' => self::name($row['app_title'] ?? null) ?? self::APP_LINK, 'url' => $link]],
        );
    }

    /**
     * An app's download link: a guide of its name with the link as its button, as MirzaBot showed it. Null without both.
     *
     * @param array<string, ?string> $row
     */
    private static function app(array $row, int $seq): ?ImportedTutorial
    {
        $name = self::name($row['name'] ?? null);
        $link = Cell::text($row['link'] ?? null);
        if ($name === null || $link === null) {
            return null;
        }

        return new ImportedTutorial(
            key: 'app:' . (Cell::text($row['id'] ?? null) ?? "#{$seq}"),
            deviceKey: 'apps',
            device: self::APPS,
            title: $name,
            links: [['label' => $name, 'url' => $link]],
        );
    }

    /** A name as a button shows it: a premium emoji's tag around its emoji dropped (the emoji kept); null for none. */
    private static function name(?string $value): ?string
    {
        return Cell::text(preg_replace('#<tg-emoji\b[^>]*>(.*?)</tg-emoji\s*>#isu', '$1', (string) $value));
    }
}

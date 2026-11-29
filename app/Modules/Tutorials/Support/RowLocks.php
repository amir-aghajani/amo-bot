<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Support;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;

/**
 * The rows a «آموزش» write holds while it counts and adds — in a transaction, always in this order: the shop's bot row
 * first, then the parent's —, so two at once (two panels, a panel and the bot, an album's pictures coming as webhooks of
 * their own) add one after the other, each counting what the other added: a shop's devices and its files' quota by the
 * shop's row, a device's guides by the device's, a guide's media by the guide's. Held for the count and the insert
 * alone: never while a file is copied or downloaded. (SQLite has no row locks: it writes one transaction at a time.)
 */
final class RowLocks
{
    /** The current shop's row (`bots`), held to the transaction's end. */
    public static function shop(): void
    {
        Bot::query()->whereKey(CurrentBot::id())->lockForUpdate()->value('id');
    }

    /**
     * A device's or a guide's row (the current shop's), held to the transaction's end; false when it is gone meanwhile.
     *
     * @param class-string<TutorialPlatform|TutorialGuide> $model
     */
    public static function parent(string $model, int $id): bool
    {
        return $model::query()->whereKey($id)->lockForUpdate()->value('id') !== null;
    }
}

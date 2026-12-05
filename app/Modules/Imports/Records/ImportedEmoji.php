<?php

declare(strict_types=1);

namespace App\Modules\Imports\Records;

/**
 * A premium emoji the other bot drew for a plain one in its texts: an entry of the shop's «ایموجی پرمیوم متن‌ها» map.
 */
final class ImportedEmoji
{
    public function __construct(
        /** The plain emoji as the map compares it (EmojiMap::key()). */
        public readonly string $key,
        public readonly string $emoji,
        /** Telegram's custom emoji id. */
        public readonly string $emojiId,
    ) {}
}

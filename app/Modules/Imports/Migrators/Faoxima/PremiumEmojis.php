<?php

declare(strict_types=1);

namespace App\Modules\Imports\Migrators\Faoxima;

use App\Modules\Imports\Migrators\MirzaBot\Cell;
use App\Modules\Imports\Migrators\MirzaBot\Config;
use App\Modules\Imports\Records\ImportedEmoji;
use App\Modules\Imports\Staging\Staged;
use App\Modules\Telegram\Emoji\EmojiMap;
use App\Modules\Telegram\Texts\PremiumText;

/**
 * Faoxima's premium emoji of its texts (`premium_emojis`: a plain emoji, the premium one drawn for it), drawn while its
 * switch was on (`setting.premium_emoji_status` «1»), as it reads them (botapi.php, getPremiumEmojiMap()): one plain
 * emoji, one premium — of two rows for it, the later (by `updated_at` when staged, else by the copy's order) —; a row
 * without its premium emoji (an emoji pack's placeholder) or with no single emoji drawn nothing. MirzaBot keeps no such
 * map: its premium emoji sit in its texts themselves.
 */
final class PremiumEmojis
{
    private const ON = '1';

    private const WAS_ON = 'ربات قبلی ایموجی پرمیوم متن‌ها را روشن داشت؛ ایموجی‌هایش به «ایموجی پرمیوم متن‌ها» اضافه می‌شود، ولی روشن کردنش با خودتان است (وقتی ربات بتواند ایموجی پرمیوم بفرستد). ایموجی‌ای که در فروشگاه ایموجی پرمیوم دیگری دارد همان‌طور که هست می‌ماند.';

    /**
     * Each plain emoji's premium one, under its row's key (Staged's seq) — the table read whole, a later row for the same
     * emoji winning as it did there.
     *
     * @return iterable<int, ImportedEmoji>
     */
    public static function emojis(Staged $staged, int $after = 0): iterable
    {
        $winners = [];
        foreach ($staged->rows('premium_emojis') as $seq => $row) {
            $emoji = trim((string) ($row['emoji'] ?? ''));
            $id = trim((string) ($row['custom_emoji_id'] ?? ''));
            if (!PremiumText::isId($id) || !EmojiMap::isOne($emoji)) {
                continue;
            }
            $key = EmojiMap::key($emoji);
            $at = Cell::whole($row['updated_at'] ?? null);
            if (!isset($winners[$key]) || $at >= $winners[$key]['at']) {
                $winners[$key] = ['seq' => $seq, 'at' => $at, 'emoji' => new ImportedEmoji(key: $key, emoji: $emoji, emojiId: $id)];
            }
        }
        $bySeq = array_column($winners, 'emoji', 'seq');
        ksort($bySeq);
        foreach ($bySeq as $seq => $emoji) {
            if ($seq > $after) {
                yield $seq => $emoji;
            }
        }
    }

    /** @return list<string> What the owner is told: the switch was on there, and here it is theirs to turn on. */
    public static function warnings(Staged $staged, int $emojis): array
    {
        return $emojis > 0 && Config::of($staged)->is(Config::SETTING, 'premium_emoji_status', self::ON) ? [self::WAS_ON] : [];
    }
}

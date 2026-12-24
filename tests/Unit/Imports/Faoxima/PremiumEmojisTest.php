<?php

declare(strict_types=1);

namespace Tests\Unit\Imports\Faoxima;

use App\Modules\Imports\Migrators\Faoxima\PremiumEmojis;
use App\Modules\Imports\Records\ImportedEmoji;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\ArrayStaged;

/**
 * Faoxima's premium emoji of its texts as it drew them: one premium emoji a plain one, the later row winning, a row
 * without its premium emoji or its single emoji drawing nothing; and the owner told when its switch was on.
 */
final class PremiumEmojisTest extends TestCase
{
    public function testOnePremiumEmojiAPlainOneTheLaterWinning(): void
    {
        $staged = new ArrayStaged(['premium_emojis' => [
            ['id' => 1, 'emoji' => '❤️', 'custom_emoji_id' => '5368324170671202286', 'label' => 'قلب'],
            ['id' => 2, 'emoji' => '🛒', 'custom_emoji_id' => '', 'label' => null],
            ['id' => 3, 'emoji' => '❤', 'custom_emoji_id' => '5368324170671202299', 'label' => null],
            ['id' => 4, 'emoji' => 'سلام', 'custom_emoji_id' => '5368324170671202300', 'label' => null],
            ['id' => 5, 'emoji' => '✅', 'custom_emoji_id' => 'abc', 'label' => null],
            ['id' => 6, 'emoji' => '🔥', 'custom_emoji_id' => '5368324170671202301', 'label' => null],
            ['id' => 7, 'emoji' => '⚡', 'custom_emoji_id' => '0', 'label' => null],
            ['id' => 8, 'emoji' => '💎', 'custom_emoji_id' => '99999999999999999999', 'label' => null],
        ]]);

        $emojis = iterator_to_array(PremiumEmojis::emojis($staged));

        self::assertEquals([3 => new ImportedEmoji('❤', '❤', '5368324170671202299'), 6 => new ImportedEmoji('🔥', '🔥', '5368324170671202301')], $emojis, 'a heart\'s two rows one, the later; an emoji pack\'s placeholder, words and an id that is none draw nothing');
        self::assertSame([6], array_keys(iterator_to_array(PremiumEmojis::emojis($staged, 3))), 'resumed after a row');
    }

    public function testTheLatestChangeWinsWhenItsTimeIsStaged(): void
    {
        $staged = new ArrayStaged(['premium_emojis' => [
            ['id' => 1, 'emoji' => '⭐', 'custom_emoji_id' => '111', 'updated_at' => '1730000900'],
            ['id' => 2, 'emoji' => '⭐', 'custom_emoji_id' => '222', 'updated_at' => '1730000100'],
        ]]);

        self::assertSame(['111'], array_map(static fn(ImportedEmoji $emoji): string => $emoji->emojiId, array_values(iterator_to_array(PremiumEmojis::emojis($staged)))), 'Faoxima reads them by updated_at, then id');
    }

    public function testTheOwnerIsToldWhenItsSwitchWasOn(): void
    {
        $on = new ArrayStaged(['setting' => [['id' => 1, 'premium_emoji_status' => '1']]]);

        self::assertCount(1, PremiumEmojis::warnings($on, 2));
        self::assertSame([], PremiumEmojis::warnings($on, 0));
        self::assertSame([], PremiumEmojis::warnings(new ArrayStaged(['setting' => [['id' => 1, 'premium_emoji_status' => '0']]]), 2));
    }
}

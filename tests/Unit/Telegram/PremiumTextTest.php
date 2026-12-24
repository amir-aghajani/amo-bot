<?php

declare(strict_types=1);

namespace Tests\Unit\Telegram;

use App\Modules\Telegram\Texts\PlainWording;
use App\Modules\Telegram\Texts\PremiumText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A name as the bot writes it — its leading emoji the premium one the shop chose — and what of a name and its premium
 * emoji the admin is told to change. Plain strings only: a model made here, before the database boots, would be booted
 * without its events — BelongsToBot's `creating` hook then missing for the rest of the run. A plan's and a category's
 * names are the bot's tests' (PremiumEmojiTest, BotPlanButtonsTest).
 */
final class PremiumTextTest extends TestCase
{
    public function testANamesLeadingEmojiIsDrawnPremiumWhenTheShopChoseOne(): void
    {
        self::assertSame('<tg-emoji emoji-id="5368324170671202286">🔥</tg-emoji> طلایی', PremiumText::name('🔥 طلایی', '5368324170671202286')->text);
        self::assertSame('<tg-emoji emoji-id="7">🛍️</tg-emoji>ویژه', PremiumText::name('🛍️ویژه', '7')->text, 'a symbol with its variation mark, whole');
        self::assertSame('🔥 طلایی', PremiumText::name('🔥 طلایی', null)->text, 'none chosen');
        self::assertSame('طلایی 🔥', PremiumText::name('طلایی 🔥', '7')->text, 'no emoji to stand for: as it is');
        self::assertSame('🔥 طلایی', PremiumText::name('🔥 طلایی', '007')->text, 'one kept that Telegram reads as none: plain');
    }

    /** Telegram reads an id as a signed 64-bit number and refuses the whole message for any other (tdlib's to_integer_safe()). */
    public function testAnIdIsOneTelegramReads(): void
    {
        foreach (['1', '5368324170671202286', '9223372036854775807'] as $id) {
            self::assertTrue(PremiumText::isId($id), $id);
        }
        foreach (['', '0', '007', '-7', '+7', ' 7', "7\n", '7.0', '۷', '9223372036854775808', '18446744073709551615', '99999999999999999999', '123456789012345678901', 7, null, ['7']] as $id) {
            self::assertFalse(PremiumText::isId($id), (string) json_encode($id));
        }
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function inLine(): iterable
    {
        $apart = static fn(string $name): string => "\u{200F}\u{2068}{$name}\u{2069}";

        yield 'a Latin name' => ['Atom', null, $apart('Atom')];
        yield 'one ending in a sign' => ['Atom+', null, $apart('Atom+')];
        yield 'one starting with a digit' => ['2X Pro', null, $apart('2X Pro')];
        yield 'one starting with a bracket' => ['(VIP) Atom', null, $apart('(VIP) Atom')];
        yield 'the first mark before its plain emoji' => ['🔥 Atom', null, "\u{200F}🔥 \u{2068}Atom\u{2069}"];
        yield 'before its plain flag, whose letters are left to right' => ['🇩🇪 Berlin', null, "\u{200F}🇩🇪 \u{2068}Berlin\u{2069}"];
        yield 'before its premium emoji too, and after it and its space' => ['🔥 Atom', '7', "\u{200F}" . '<tg-emoji emoji-id="7">🔥</tg-emoji> ' . $apart('Atom')];
        yield 'before its premium flag, shown plain wherever it is no icon' => ['🇩🇪 Berlin', '333', "\u{200F}" . '<tg-emoji emoji-id="333">🇩🇪</tg-emoji> ' . $apart('Berlin')];
        yield 'Persian with a Latin word: isolated too, right to left inside' => ['طلایی Pro', null, $apart('طلایی Pro')];
        yield 'and with its premium emoji' => ['🔥 طلایی Pro', '7', "\u{200F}" . '<tg-emoji emoji-id="7">🔥</tg-emoji> ' . $apart('طلایی Pro')];
        yield 'a plain flag before Persian words: the mark before it alone' => ['🇩🇪 آلمان', null, "\u{200F}🇩🇪 آلمان"];
        yield 'a premium flag before Persian words: and after it' => ['🇩🇪 آلمان', '333', "\u{200F}" . '<tg-emoji emoji-id="333">🇩🇪</tg-emoji> ' . "\u{200F}آلمان"];
        yield 'its own marks dropped inside the isolate' => ["Atom\u{200F}\u{2069} Pro", null, $apart('Atom Pro')];
        yield 'Persian: as it is' => ['طلایی', null, 'طلایی'];
        yield 'Persian with its premium emoji: as it is' => ['🔥 طلایی', '7', '<tg-emoji emoji-id="7">🔥</tg-emoji> طلایی'];
        yield 'digits alone: as they are' => ['100', null, '100'];
        yield 'an emoji alone: as it is' => ['🔥', null, '🔥'];
    }

    #[DataProvider('inLine')]
    public function testANameWithLatinLettersIsSetApartAfterItsLeadingEmoji(string $name, ?string $emojiId, string $inLine): void
    {
        self::assertSame($inLine, PremiumText::name($name, $emojiId)->inLine());
        // Telegram keeps only the last of two LRM/RLM side by side (tdlib's replace_offending_characters()).
        self::assertDoesNotMatchRegularExpression('/[\x{200E}\x{200F}]{2,}/u', PlainWording::shown($inLine), 'never two marks side by side');
        self::assertSame(PremiumText::name($name, $emojiId)->text, (string) PremiumText::name($name, $emojiId), 'its text stays as it is');
    }

    /**
     * Set apart, a Latin name's premium emoji is still a button's icon — at the label's start or in a wording's symbol's
     * place —, the words after it starting with their own mark; shown plain, the label starts with the mark.
     */
    public function testALatinNamesPremiumEmojiIsStillTheIconPastTheMarkBeforeIt(): void
    {
        $berlin = PremiumText::name('🇩🇪 Berlin', '333')->inLine();
        $apart = "\u{200F}\u{2068}Berlin\u{2069}";

        self::assertSame(['333', "{$apart} — ۱ گیگابایت"], PlainWording::icon("{$berlin} — ۱ گیگابایت"));
        self::assertSame(['333', $apart], PlainWording::icon("🌍 {$berlin}"), "in the 🌍's place");
        self::assertSame([null, "🌍\u{200F}🇩🇪 {$apart}"], PlainWording::icon("🌍{$berlin}"), 'run into the symbol: plain');
        self::assertSame("\u{200F}🇩🇪 {$apart}", PlainWording::shown($berlin), 'plain, the mark first');
        self::assertSame(['7', 'طلایی'], PlainWording::icon(PremiumText::name('🔥 طلایی', '7')->inLine()), 'a Persian name, as it was');
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function leading(): iterable
    {
        yield 'a pictograph' => ['🔥 طلایی', '🔥'];
        yield 'a symbol with its variation mark' => ['⬅️ قبلی', '⬅️'];
        yield 'a joined emoji' => ['👨‍💻 برنامه‌نویس', '👨‍💻'];
        yield 'a toned emoji' => ['👍🏽 خوب', '👍🏽'];
        yield 'a flag' => ['🇩🇪 آلمان', '🇩🇪'];
        yield 'a keycap' => ['1️⃣ اول', '1️⃣'];
        yield 'the information sign, a letter to Unicode' => ['ℹ️ راهنما', 'ℹ️'];
        yield 'two, the first alone' => ['🔥🔥 داغ', '🔥'];
        yield 'words first' => ['طلایی 🔥', null];
        yield 'a digit' => ['1 ماهه', null];
        yield 'nothing' => ['', null];
    }

    #[DataProvider('leading')]
    public function testANamesLeadingEmojiIsOneAsAReaderSeesIt(string $name, ?string $emoji): void
    {
        self::assertSame($emoji, PremiumText::leadingEmoji($name));
    }

    public function testTheRequestsPremiumEmojiIsTakenKeptOrRefused(): void
    {
        $take = static function (array $input, string $name, ?string $had) use (&$errors): ?string {
            $errors = [];

            return PremiumText::nameEmoji($input, $name, $had, $errors);
        };

        self::assertSame('7', $take(['emoji_id' => '7'], '🔥 طلایی', null));
        self::assertSame([], $errors);
        self::assertNull($take(['emoji_id' => ''], '🔥 طلایی', '7'), 'blank: none');
        self::assertNull($take(['emoji_id' => null], '🔥 طلایی', '7'), 'null: none');
        self::assertSame('7', $take([], '🔥 طلایی', '7'), 'left out: its own');
        self::assertNull($take([], 'طلایی', '7'), 'left out, its name without an emoji now: nothing left to stand for');
        self::assertSame([], $errors);

        self::assertNull($take(['emoji_id' => '7'], 'طلایی', null));
        self::assertSame(['name' => [PremiumText::NO_EMOJI]], $errors);
        self::assertNull($take(['emoji_id' => 'x7'], '🔥 طلایی', null));
        self::assertSame(['emoji_id' => [PremiumText::ID_REFUSED]], $errors);
        self::assertNull($take(['emoji_id' => 7], '🔥 طلایی', null), 'an id is a string: a JSON number past 2^53 would not survive');
        self::assertSame(['emoji_id' => [PremiumText::ID_REFUSED]], $errors);
        self::assertNull($take([], '<tg-emoji emoji-id="7">🔥</tg-emoji> طلایی', null));
        self::assertSame(['name' => [PremiumText::TAG_IN_NAME]], $errors);
    }
}

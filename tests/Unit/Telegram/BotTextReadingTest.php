<?php

declare(strict_types=1);

namespace Tests\Unit\Telegram;

use App\Modules\Telegram\Emoji\EmojiMap;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Telegram\Texts\TelegramHtml;
use PHPUnit\Framework\TestCase;

/**
 * How a bot text is read — what the customer sees of it, what in it is an emoji — is the contract of
 * tests/Fixtures/bot-texts.json, which the panels' editor (lib/bot-texts) is held to by its own tests.
 */
final class BotTextReadingTest extends TestCase
{
    public function testWhatTheCustomerSeesOfAWordingIsWhatTheContractSays(): void
    {
        $cases = self::contract()['shows'];
        self::assertGreaterThanOrEqual(7, count($cases));
        foreach ($cases as ['html' => $html, 'text' => $text]) {
            self::assertSame($text, TelegramHtml::visible($html), $html);
        }
    }

    public function testAnEmojiIsToldFromWordsAndSignsAsTheContractSays(): void
    {
        $cases = self::contract()['emoji'];
        self::assertGreaterThanOrEqual(25, count($cases));
        foreach ($cases as ['text' => $text, 'one' => $one, 'drawn' => $drawn, 'leading' => $leading]) {
            $name = (string) json_encode($text);
            self::assertSame($one, TelegramHtml::isEmoji($text), $name);
            self::assertSame($drawn, $one ? EmojiMap::drawnAsEmoji($text) : null, $name);
            self::assertSame($leading, PremiumText::leadingEmoji($text), $name);
        }
    }

    /** Emoji side by side are apart, which PCRE's own `\X` tells of no older PHP (PCRE2 up to 10.42, PHP 8.3's). */
    public function testATextIsSplitIntoTheCharactersAReaderSees(): void
    {
        $seen = ['🔥', '🔥', '👍🏽', '👍', '❤️', '❤️', '👨‍💻', '🇩🇪', '🇫🇷', '1️⃣', '2️⃣', '🏴󠁧󠁢󠁥󠁮󠁧󠁿', '✅', "✅\u{200C}", 'ه', 'ا', '۱', ' ', 'é', '→'];
        preg_match_all('/' . TelegramHtml::GRAPHEME . '/u', implode('', $seen), $split);

        self::assertSame($seen, $split[0]);
    }

    /** @return array{shows: list<array{html: string, text: string}>, emoji: list<array{text: string, one: bool, drawn: ?bool, leading: ?string}>} */
    private static function contract(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../../Fixtures/bot-texts.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}

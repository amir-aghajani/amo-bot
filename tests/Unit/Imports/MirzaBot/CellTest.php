<?php

declare(strict_types=1);

namespace Tests\Unit\Imports\MirzaBot;

use App\Modules\Imports\Migrators\MirzaBot\Cell;
use PHPUnit\Framework\TestCase;

/** MirzaBot's values read (and Faoxima's, descended from it): its placeholders as nothing, numbers kept as text, unix times, lists, channels. */
final class CellTest extends TestCase
{
    public function testTextWithoutItsPlaceholders(): void
    {
        self::assertSame(['a b', null, null, null, null], [Cell::text(' a b '), Cell::text(''), Cell::text('none'), Cell::text('NULL'), Cell::text(null)]);
    }

    public function testNumbersInTheirPlainestDigits(): void
    {
        self::assertSame(
            ['10', '12.5', '10000', '10000', '-3', '0', '30', null, null, null],
            [Cell::number('10'), Cell::number('12.50'), Cell::number('10,000'), Cell::number('۱۰٬۰۰۰'), Cell::number('-3'), Cell::number('-0'), Cell::number('30.000'), Cell::number('abc'), Cell::number('1e5'), Cell::number(null)],
        );
        self::assertSame([null, null, '1500000'], [Cell::number("10\n,"), Cell::number('1234567890123456'), Cell::number('۱،۵۰۰،۰۰۰')], 'a line break left inside, more digits than any amount, the Persian comma');
        foreach (['1,5', '۱٬۵', '۱،۵', '12,50', '1000,000', '1,0000', ',500', '500,', '10 5', '1,000,50'] as $cell) {
            self::assertSame([null, 0, '0.00', false], [Cell::number($cell), Cell::whole($cell), Cell::amount($cell), Cell::readable('10', $cell)], "{$cell}: a separator that sets no thousands apart is never read as another number");
        }
        self::assertSame(['-1500.5', '10000'], [Cell::number('-1,500.50'), Cell::number('10 000')]);
        self::assertTrue(Cell::readable('10,000', '', 'none', null), 'a number, or nothing said');
        self::assertSame([150000, 0, 12], [Cell::whole('150000'), Cell::whole('none'), Cell::whole('12.9')]);
        self::assertSame(['120000.00', '-30000.00', '0.00'], [Cell::amount('120000'), Cell::amount('-30000'), Cell::amount('')]);
    }

    public function testUnixTimesAndLists(): void
    {
        self::assertEquals(new \DateTimeImmutable('@1700000000'), Cell::moment('1700000000'));
        self::assertSame([null, null, null], [Cell::moment('0'), Cell::moment('none'), Cell::moment('1403/01/01')]);
        foreach (['1700000000', '0', '0.0', '', 'none', null] as $kept) {
            self::assertTrue(Cell::readableMoment($kept), json_encode($kept) . ': a moment, or none');
        }
        foreach (['1405/10/01', '2026-12-20 10:00:00', '-1700000000', '1700000000000', '1,700,000,000', '1700000000.5', 'فردا'] as $kept) {
            self::assertSame([null, false], [Cell::moment($kept), Cell::readableMoment($kept)], "{$kept}: another calendar, milliseconds or words are no moment, and never read as «no end»");
        }
        self::assertSame(['آلمان ۱', 'هلند'], Cell::list(' آلمان ۱ ,هلند,,آلمان ۱'));
        self::assertSame([], Cell::list(null));
    }

    public function testAChannelAsTheBotAsksTelegramAboutIt(): void
    {
        self::assertSame(
            ['-1001234567890', '@my_channel', '@my_channel', '@my_channel', '@vpn_news', '@vpn_news', '@vpn_news'],
            [Cell::chat('-1001234567890'), Cell::chat('@my_channel'), Cell::chat('my_channel'), Cell::chat('https://t.me/my_channel'), Cell::chat('t.me/s/vpn_news'), Cell::chat('https://telegram.me/vpn_news/'), Cell::chat('https://t.me/vpn_news?start=1')],
            'a chat id, an @username kept with its @, bare, or in a t.me link',
        );
        self::assertSame(
            [null, null, null, null, null],
            [Cell::chat('https://t.me/joinchat/AbCdEf'), Cell::chat('https://t.me/+AbCdEf'), Cell::chat('t.me/joinchat'), Cell::chat('@ab'), Cell::chat('-123')],
            'an invite link, a username Telegram would not take, a short number',
        );
    }
}

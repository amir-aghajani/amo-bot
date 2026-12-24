<?php

declare(strict_types=1);

namespace Tests\Unit\Telegram;

use App\Modules\Telegram\Admin\Ui\Fmt;
use PHPUnit\Framework\TestCase;

/** Text cut to a button's or a list line's room: never longer than it, and a «quote» it cuts through is closed again. */
final class AdminFmtTest extends TestCase
{
    public function testAQuoteACutGoesThroughIsClosedAgainWithinTheRoom(): void
    {
        self::assertSame('سرویس «ویژه»', Fmt::cut(" سرویس \n «ویژه» ", 12), 'what fits is kept whole, on one line');
        self::assertSame('سرویس رایگان «پلن هدیه…»', Fmt::cut('سرویس رایگان «پلن هدیه خیلی بلند»', 24));
        self::assertSame('هدیه «پلن «ویژه» نور…»', Fmt::cut('هدیه «پلن «ویژه» نوروز»', 22), 'a quoted name with quotes of its own');
        self::assertSame('هدیه «نوروز» همراه…', Fmt::cut('هدیه «نوروز» همراه خرید', 19), 'a quote closed before the cut has no second mark');
        self::assertSame('شارژ کیف…', Fmt::cut('شارژ کیف پول', 10));

        $text = 'دوباره بده: سرویس رایگان «پلن هدیه خیلی خیلی بلند» و «تست»';
        for ($most = 1; $most <= mb_strlen($text); $most++) {
            $cut = Fmt::cut($text, $most);
            self::assertLessThanOrEqual($most, mb_strlen($cut), "in {$most}");
            self::assertSame(substr_count($cut, '«'), substr_count($cut, '»'), $cut);
        }
    }
}

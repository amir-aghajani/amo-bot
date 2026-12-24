<?php

declare(strict_types=1);

namespace Tests\Unit\Tutorials;

use App\Modules\Tutorials\Services\GuideCopier;
use App\Modules\Tutorials\Services\Tutorials;
use PHPUnit\Framework\TestCase;

/**
 * A copy's titles, in the order the first free one is taken (which is free, the database says: GuideCopyTest): the
 * guide's own, then «(کپی)», «(کپی ۲)» … «(کپی ۹)» after it, the title cut short so the whole fits a title's most, what
 * the cut leaves at its end — a space, a half-space, a joiner — taken off before the mark.
 */
final class GuideCopierTitleTest extends TestCase
{
    public function testTheTitleThenTheCopyMarksUpToNineInPersianDigits(): void
    {
        self::assertSame([
            'v2rayNG',
            'v2rayNG (کپی)',
            'v2rayNG (کپی ۲)',
            'v2rayNG (کپی ۳)',
            'v2rayNG (کپی ۴)',
            'v2rayNG (کپی ۵)',
            'v2rayNG (کپی ۶)',
            'v2rayNG (کپی ۷)',
            'v2rayNG (کپی ۸)',
            'v2rayNG (کپی ۹)',
        ], GuideCopier::candidates('v2rayNG'));
    }

    public function testALongTitleIsCutSoTheWholeFits(): void
    {
        $long = str_repeat('ب', 64);
        self::assertSame(Tutorials::TITLE_MAX, mb_strlen($long));
        $candidates = GuideCopier::candidates($long);
        self::assertSame($long, $candidates[0]);
        self::assertSame(str_repeat('ب', 58) . ' (کپی)', $candidates[1]);
        self::assertSame(str_repeat('ب', 56) . ' (کپی ۲)', $candidates[2]);
        foreach ($candidates as $candidate) {
            self::assertLessThanOrEqual(Tutorials::TITLE_MAX, mb_strlen($candidate));
        }

        // Cut just after a space: the space goes too.
        $spaced = str_repeat('ب', 57) . ' v2ray';
        self::assertSame(str_repeat('ب', 57) . ' (کپی)', GuideCopier::candidates($spaced)[1]);
    }

    public function testACutLeavesNoJoinerHangingBeforeTheMark(): void
    {
        // «می‌خواهم»'s half-space (ZWNJ) or an emoji's joiner (ZWJ) just before the cut: it goes with the spaces before it.
        foreach (["\u{200C}" => 57, "\u{200D}" => 57, " \u{200C}" => 56] as $joiner => $kept) {
            $title = str_repeat('ب', $kept) . $joiner . str_repeat('خ', Tutorials::TITLE_MAX - $kept - mb_strlen($joiner));
            self::assertSame(Tutorials::TITLE_MAX, mb_strlen($title));
            self::assertSame(str_repeat('ب', $kept) . ' (کپی)', GuideCopier::candidates($title)[1], json_encode($joiner) ?: '');
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Telegram;

use App\Modules\Telegram\Texts\Html;
use PHPUnit\Framework\TestCase;

/** Lines of parts: one under another, and a part the admin emptied leaves no blank line. */
final class HtmlTest extends TestCase
{
    public function testAnEmptyPieceLeavesNoLineBehind(): void
    {
        self::assertSame("<b>یک</b>\nدو", Html::lines(Html::of(''), Html::of('<b>یک</b>'), Html::of(''), Html::of('دو'), Html::of(''))->html);
        self::assertSame('', Html::lines(Html::of(''))->html);
        self::assertSame('', Html::lines()->html);
    }
}

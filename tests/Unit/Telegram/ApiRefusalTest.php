<?php

declare(strict_types=1);

namespace Tests\Unit\Telegram;

use App\Modules\Telegram\Admin\Door\ApiRefusal;
use PHPUnit\Framework\TestCase;

/**
 * A refusal of the panels' API as the bot's management says it (ApiRefusal::lines()): one message as it is, several a
 * bulleted line each, a field's under its label — every letter of it kept, whatever it starts with.
 */
final class ApiRefusalTest extends TestCase
{
    public function testOneMessageIsSaidWholeWhateverItStartsWith(): void
    {
        foreach (['⏳ چند دقیقه بعد دوباره امتیاز دهید.', '… بیش از اندازه است.', '• نشانی کامل نیست.', 'نام را بنویسید.'] as $message) {
            self::assertSame($message, (new ApiRefusal(422, 'خطا', ['name' => [$message]]))->lines(), $message);
        }

        self::assertSame('⏳ مهلت: کمتر از یک روز نیست.', (new ApiRefusal(422, 'خطا', ['days' => ['کمتر از یک روز نیست.']]))->lines(['days' => '⏳ مهلت']), 'a label of its own, emoji and all');
    }

    public function testSeveralAreALineEachAndNoneIsTheGeneralMessage(): void
    {
        $refusal = new ApiRefusal(422, 'خطا', ['name' => ['نام را بنویسید.'], 'price' => ['⛔️ قیمت منفی نمی‌شود.', 'عدد بنویسید.']]);

        self::assertSame("• نام: نام را بنویسید.\n• ⛔️ قیمت منفی نمی‌شود.\n• عدد بنویسید.", $refusal->lines(['name' => 'نام']));
        self::assertSame('پیدا نشد.', (new ApiRefusal(404, 'پیدا نشد.'))->lines());
    }
}

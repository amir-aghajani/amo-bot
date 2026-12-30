<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Application;
use App\Modules\Rates\Support\Decimal;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

/**
 * The PHP settings the app starts with, whatever the host's php.ini says. Each test in a process of its own: it plays
 * another php.ini and boots the app on it.
 */
final class ApplicationTest extends TestCase
{
    /** A php.ini carried over from before PHP 7.1 says 17, under which 8.03 is written 8.0299999999999994. */
    #[RunInSeparateProcess]
    public function testADecimalNumberIsWrittenAsItWasReadWhateverPhpIniSays(): void
    {
        ini_set('serialize_precision', '17');
        self::assertNotSame('8.03', json_encode(8.03), 'the host as it is before the app starts');

        Application::boot(dirname(__DIR__, 3), $this->scratchDir() . '/config.php');

        self::assertSame('{"amount":8.03}', json_encode(['amount' => 8.03]), 'as an outside service is sent it');
        self::assertSame(['8.03', '33.33', '0.27047'], array_map(Decimal::of(...), (array) json_decode('[8.03, 33.33, 0.27047]', true)), 'as a price is read from its answer');
    }
}

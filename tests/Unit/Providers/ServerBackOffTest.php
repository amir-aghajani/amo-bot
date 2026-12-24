<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\Models\Server;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** How long a panel that failed is left alone (Server::isBackingOff()). */
final class ServerBackOffTest extends TestCase
{
    private const MINUTES = Server::BACKOFF_MINUTES;

    #[DataProvider('contacts')]
    public function testAPanelThatFailedIsLeftAloneForMinutesOnly(?string $error, ?int $secondsAgo, bool $leftAlone): void
    {
        $this->app();
        $server = (new Server())->forceFill(['last_error' => $error, 'last_checked_at' => $secondsAgo === null ? null : Carbon::now()->subSeconds($secondsAgo)]);

        self::assertSame($leftAlone, $server->isBackingOff());
    }

    /** @return iterable<string, array{?string, ?int, bool}> */
    public static function contacts(): iterable
    {
        yield 'never asked' => [null, null, false];
        yield 'answered just now' => [null, 0, false];
        yield 'failed just now' => ['timeout', 0, true];
        yield 'failed a second less than its minutes ago' => ['timeout', self::MINUTES * 60 - 1, true];
        yield 'failed its minutes ago' => ['timeout', self::MINUTES * 60, false];
        yield 'failed under a clock a little fast' => ['timeout', 1 - self::MINUTES * 60, true];
        yield 'failed under a clock that ran hours fast' => ['timeout', -3 * 3600, false];
    }
}

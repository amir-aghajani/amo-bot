<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\DTO\Expiry;
use PHPUnit\Framework\TestCase;

/** When a client stops working (Expiry): the three ways a panel can mean it, and the one moment each comes to. */
final class ExpiryTest extends TestCase
{
    private const NOW = 1_800_000_000;

    public function testADeadlineEndsAtItsOwnMomentWhateverTheClockSays(): void
    {
        $expiry = Expiry::at(new \DateTimeImmutable('@' . (self::NOW + 86_400)));

        self::assertSame(self::NOW + 86_400, $expiry->endFrom(self::NOW));
        self::assertSame(self::NOW + 86_400, $expiry->endFrom(self::NOW + 3_600), 'a fixed deadline does not move with the clock');
        self::assertNull($expiry->pendingSeconds());
    }

    public function testATermWaitingForTheFirstConnectionEndsThatFarFromNowWhereAPanelStartsItAtOnce(): void
    {
        $expiry = Expiry::afterFirstUse(30 * 86_400);

        self::assertNull($expiry->deadline(), 'its clock has not started');
        self::assertSame(self::NOW + 30 * 86_400, $expiry->endFrom(self::NOW));
    }

    public function testNeverHasNoEnd(): void
    {
        self::assertNull(Expiry::never()->endFrom(self::NOW));
    }

    public function testATermOfNoLengthIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Expiry::afterFirstUse(0);
    }
}

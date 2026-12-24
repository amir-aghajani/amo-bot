<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\DTO\Expiry;
use PHPUnit\Framework\TestCase;

/**
 * A client as a panel reports it: what it used in all is its two counters together — a whole number whatever the
 * panel said, since everything that reads a panel's clients (a sync, a claim) trusts it to be one.
 */
final class ClientInfoTest extends TestCase
{
    public function testWhatAClientUsedIsItsTwoCountersTogether(): void
    {
        self::assertSame(0, (new ClientInfo('amir_1', true))->usedBytes());
        self::assertSame(5 * 1024 ** 3, (new ClientInfo('amir_1', true, 2 * 1024 ** 3, 3 * 1024 ** 3))->usedBytes());
        self::assertNull((new ClientInfo('amir_1', true))->expiry->deadline(), 'no term said is none');
        self::assertSame(60, (new ClientInfo('amir_1', true, expiry: Expiry::afterFirstUse(60)))->expiry->pendingSeconds());
    }

    /** Counters past what a whole number holds would add up to a fraction, which no caller takes: they stop at the largest. */
    public function testCountersNoWholeNumberHoldsAddUpToTheLargestOne(): void
    {
        self::assertSame(PHP_INT_MAX, (new ClientInfo('amir_1', true, PHP_INT_MAX, PHP_INT_MAX))->usedBytes());
        self::assertSame(PHP_INT_MAX, (new ClientInfo('amir_1', true, PHP_INT_MAX, 1))->usedBytes());
        self::assertSame(PHP_INT_MAX - 1, (new ClientInfo('amir_1', true, PHP_INT_MAX - 2, 1))->usedBytes(), 'the last sum that is one');
        self::assertSame(PHP_INT_MIN, (new ClientInfo('amir_1', true, PHP_INT_MIN, -1))->usedBytes());
    }
}

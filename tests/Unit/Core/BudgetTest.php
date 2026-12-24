<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Scheduling\Budget;
use PHPUnit\Framework\TestCase;

/**
 * The time the scheduled work running now has: its turn's share of the run — the fraction of a second too, however
 * short the share (a busy run of many shops) —, none once the turn is over, and outside a run a turn of its own.
 */
final class BudgetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Budget::setTestNow(1000.0);
    }

    protected function tearDown(): void
    {
        Budget::setTestNow(null);

        parent::tearDown();
    }

    public function testATurnUnderHalfASecondStillHasItsTime(): void
    {
        $budget = new Budget();
        $budget->turn(0.5);
        Budget::setTestNow(1000.25);

        self::assertSame(0.25, $budget->seconds(), 'a short share is time to work in — a report or two —, never none');
    }

    public function testATurnThatIsOverHasNoneAndOutsideARunTheWorkHasATurnOfItsOwn(): void
    {
        $budget = new Budget();
        $budget->turn(5.0);
        Budget::setTestNow(1006.0);
        self::assertSame(0.0, $budget->seconds());

        $budget->turn(null);
        self::assertSame((float) Budget::OUTSIDE_A_RUN, $budget->seconds());
        self::assertSame(1006.0 + Budget::SCREEN_SECONDS, Budget::screen());
    }

    public function testItsClockIsTheRealOneUnlessATestHoldsIt(): void
    {
        Budget::setTestNow(null);

        self::assertEqualsWithDelta(microtime(true), Budget::now(), 60.0);
    }
}

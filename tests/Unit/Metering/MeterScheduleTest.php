<?php

declare(strict_types=1);

namespace Tests\Unit\Metering;

use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Scheduler;
use App\Modules\Metering\Tasks\MeterUsageTask;
use DI\Container;
use Illuminate\Support\Carbon;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\Fakes\CountingTask;
use Tests\Fakes\ListedShops;
use Tests\Fakes\TimedTask;
use Tests\TestCase;

/**
 * The meter's place in the minute's run (bootstrap/schedule.php): after every shop's minute work, so what their turns
 * leave is its — its share does not shrink with the number of shops (a run's time is shared out by turns, and each
 * shop's task is a turn in every shop).
 */
final class MeterScheduleTest extends TestCase
{
    public function testTheMeterGetsTheTimeEveryShopsMinuteWorkLeavesHoweverManyShopsThereAre(): void
    {
        Carbon::setTestNow('2026-12-12 12:00:30');
        foreach ([1, 40, 200] as $count) {
            $budget = new Budget();
            $meter = new TimedTask($budget);
            $container = new Container();
            $shops = new ListedShops();
            $shops->ids = range(1, $count);
            $scheduler = new Scheduler($container, $shops, $budget, new Logger('test', [new TestHandler()]), $this->scratchDir() . "/schedule-{$count}.json");
            (require dirname(__DIR__, 3) . '/bootstrap/schedule.php')($scheduler);
            foreach (array_keys($scheduler->tasks()) as $task) {
                $container->set($task, $task === MeterUsageTask::class ? $meter : new CountingTask());
            }

            $ran = $scheduler->run(force: true);

            self::assertSame(MeterUsageTask::class, $ran[array_key_last($ran)], 'last of the run');
            self::assertCount(1, $meter->given);
            self::assertGreaterThan(Scheduler::RUN_SECONDS - 5, $meter->given[0], "{$count} shops: the time their idle turns leave is the meter's");
        }
    }

    /** Where the turns before it leave it nothing, it still works LEAST_SECONDS: with the run's own, under the next tick. */
    public function testTheMetersLeastTimeEndsBeforeTheNextTick(): void
    {
        self::assertLessThan(60, Scheduler::RUN_SECONDS + MeterUsageTask::LEAST_SECONDS);
    }
}

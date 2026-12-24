<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Exceptions\ShopBusyException;
use App\Core\Scheduling\ShopWork;
use App\Core\Scheduling\ShopWorks;
use App\Core\Support\FileLock;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\Fakes\RecordingSleeper;
use Tests\TestCase;

/** One long work on the whole shop at a time (ShopWorks): whichever runs, none starts, and the refused one learns which. */
final class ShopWorksTest extends TestCase
{
    private string $folder;

    private string $scheduler;

    private RecordingSleeper $sleeper;

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();
        $root = $this->scratchDir();
        $this->folder = "{$root}/works";
        $this->scheduler = "{$root}/schedule.json.lock";
        $this->sleeper = new RecordingSleeper();
        $this->log = new TestHandler();
    }

    public function testWhileOneRunsNoneStartsAndItIsNamed(): void
    {
        foreach (ShopWork::cases() as $running) {
            $hold = $this->works()->take($running);
            foreach (ShopWork::cases() as $asked) {
                $refused = $this->refused($asked);
                self::assertSame([$running, $running->busy()], [$refused->running, $refused->getMessage()], "{$asked->value} while {$running->value} runs");
            }
            $hold->release();
            $hold->release();
        }

        foreach (ShopWork::cases() as $work) {
            $this->works()->take($work)->release();
        }
        self::assertSame([], $this->sleeper->seconds, 'refused at once, never waited for');
        self::assertCount(count(ShopWork::cases()), array_unique(array_map(static fn(ShopWork $work): string => $work->busy(), ShopWork::cases())), 'each in words of its own');
    }

    public function testAnInstallAndARestoreHoldTheSchedulerOffAndAnImportDoesNot(): void
    {
        foreach ([[ShopWork::Install, true], [ShopWork::Restore, true], [ShopWork::Import, false]] as [$work, $off]) {
            $hold = $this->works()->take($work);
            $run = FileLock::take($this->scheduler);
            self::assertSame($off, $run === null, $work->value);
            $run?->release();
            $hold->release();
            $run = FileLock::take($this->scheduler);
            self::assertNotNull($run, 'let go with the work');
            $run->release();
        }
    }

    public function testARunOfTheSchedulerIsWaitedForAMinuteAndTheShopIsNotKeptMeanwhile(): void
    {
        $run = FileLock::take($this->scheduler);
        self::assertNotNull($run);
        $refused = $this->refused(ShopWork::Restore);
        self::assertSame([null, ShopBusyException::SCHEDULER], [$refused->running, $refused->getMessage()]);
        self::assertSame(60, array_sum($this->sleeper->seconds));
        $this->works()->take(ShopWork::Import)->release();
        $run->release();

        $this->works()->take(ShopWork::Restore)->release();
    }

    /** A folder where a lock's file belongs: nothing to lock, as on a disk without locks. */
    public function testOnADiskWithoutLocksAWorkGoesAheadAndTheLogSaysSo(): void
    {
        mkdir("{$this->folder}/restore.lock", recursive: true);

        $this->works()->take(ShopWork::Restore)->release();

        self::assertTrue($this->log->hasWarningThatContains('A long work ({work}) runs without its lock'));
    }

    private function works(): ShopWorks
    {
        return new ShopWorks($this->folder, $this->scheduler, $this->sleeper, new Logger('test', [$this->log]));
    }

    private function refused(ShopWork $work): ShopBusyException
    {
        try {
            $this->works()->take($work);
        } catch (ShopBusyException $e) {
            return $e;
        }

        self::fail("{$work->value} was let in.");
    }
}

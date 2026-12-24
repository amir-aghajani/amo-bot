<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Security\RateLimiter;
use App\Core\Security\ThrottleUnavailableException;
use App\Core\Support\Files;
use Illuminate\Support\Carbon;
use Tests\Fakes\FullDisk;
use Tests\TestCase;

/**
 * Attempts counted per key in files: a window opens with the first attempt and closes `decay` seconds later, a success
 * closes it early — and a throttle that cannot keep count lets nobody try. What is held to a limit passes it never,
 * however many processes ask at the same moment.
 */
final class RateLimiterTest extends TestCase
{
    /**
     * One process of many at once: it says it is there (its `ready` file) and waits for the others (the `go` file), then
     * tries `tries` times to pass the window `limit` attempts a minute holds, and says how many of them passed.
     */
    private const RACER = <<<'PHP'
        <?php

        declare(strict_types=1);

        [, $autoload, $directory, $ready, $go, $tries, $limit] = $argv;
        require $autoload;

        $limiter = new App\Core\Security\RateLimiter($directory);
        touch($ready);
        while (!is_file($go)) {
            usleep(100);
        }
        $passed = 0;
        for ($try = 0; $try < (int) $tries; $try++) {
            $passed += $limiter->attempt([['race', (int) $limit, 60]]) === 0 ? 1 : 0;
        }
        echo $passed;
        PHP;

    public function testAttemptsFromManyProcessesAtOnceNeverPassTheLimit(): void
    {
        $autoload = $this->app()->basePath('vendor/autoload.php');
        $scratch = $this->scratchDir();
        $racer = $scratch . '/racer.php';
        $go = $scratch . '/go';
        file_put_contents($racer, self::RACER);

        // Six processes, fifty attempts each, at a window that takes a hundred: a look at the count before counting lets
        // most of them through (one reads what another is writing).
        $racers = [];
        $outputs = [];
        for ($process = 0; $process < 6; $process++) {
            $racers[] = proc_open([PHP_BINARY, $racer, $autoload, $scratch . '/throttle', "{$scratch}/ready-{$process}", $go, '50', '100'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $outputs[] = $pipes;
        }
        // Off together once all six are there: PHP starts slower than one of them takes for its fifty.
        $until = microtime(true) + 30;
        while (count(Files::in($scratch, prefix: 'ready-')) < 6 && microtime(true) < $until) {
            usleep(1_000);
        }
        touch($go);

        $passed = 0;
        foreach ($racers as $index => $process) {
            self::assertIsResource($process);
            [1 => $out, 2 => $err] = $outputs[$index];
            $said = (string) stream_get_contents($out);
            $errors = (string) stream_get_contents($err);
            fclose($out);
            fclose($err);
            proc_close($process);
            self::assertSame('', $errors);
            $passed += (int) $said;
        }

        self::assertSame(100, $passed, 'exactly what the window holds, of 300 asked at once');
    }

    public function testAnAttemptOverALaterWindowGivesBackWhatTheEarlierOnesCounted(): void
    {
        $limiter = new RateLimiter($this->scratchDir() . '/throttle');
        $windows = [['open|7', 5, 3600], ['message|7', 1, 600]];

        self::assertSame(0, $limiter->attempt($windows));
        self::assertSame(600, $limiter->attempt($windows), 'the message window is full: the wait is its');

        self::assertSame(0, $limiter->attempt([['open|7', 2, 3600]]), 'the refused attempt left the hour as it was: one, not two');
        self::assertSame(3600, $limiter->attempt([['open|7', 2, 3600]]));
    }

    public function testAKeyWaitsOnceItsAttemptsAreSpentAndOnlyThatKey(): void
    {
        $limiter = new RateLimiter($this->scratchDir() . '/throttle');

        self::assertSame(0, $limiter->availableIn('login|1.1.1.1', 3), 'a key that never tried');
        self::assertSame([1, 2, 3], [$limiter->hit('login|1.1.1.1', 900), $limiter->hit('login|1.1.1.1', 900), $limiter->hit('login|1.1.1.1', 900)]);
        self::assertSame(900, $limiter->availableIn('login|1.1.1.1', 3));
        self::assertSame(0, $limiter->availableIn('login|1.1.1.1', 4), 'one more allowed under a looser limit');
        self::assertSame(0, $limiter->availableIn('login|2.2.2.2', 3), 'another address is not held up');

        $limiter->clear('login|1.1.1.1');
        self::assertSame(0, $limiter->availableIn('login|1.1.1.1', 3), 'a sign-in that worked closes the window');
    }

    public function testAnAttemptIsCountedInEveryWindowWhileEachHasRoomAndInNoneOtherwise(): void
    {
        $limiter = new RateLimiter($this->scratchDir() . '/throttle');
        $windows = [['open|7', 2, 3600], ['message|7', 3, 600]];

        self::assertSame([0, 0], [$limiter->attempt($windows), $limiter->attempt($windows)]);
        self::assertSame(3600, $limiter->attempt($windows), 'the hour is spent: the wait is its');
        self::assertSame(0, $limiter->attempt([['message|7', 3, 600]]), 'nothing was counted for the refused one');
        self::assertSame(600, $limiter->attempt([['message|7', 3, 600]]));
    }

    public function testEnforceIsAnAttemptRefusedAsA429WithItsWaitInMinutes(): void
    {
        $limiter = new RateLimiter($this->scratchDir() . '/throttle');
        $windows = [['tickets|open|7', 1, 600]];
        $limiter->enforce($windows, 'تیکت‌های زیادی باز کرده‌اید');

        try {
            $limiter->enforce($windows, 'تیکت‌های زیادی باز کرده‌اید');
            self::fail('the window is full');
        } catch (TooManyAttemptsException $e) {
            self::assertSame([429, 'تیکت‌های زیادی باز کرده‌اید؛ ۱۰ دقیقه دیگر دوباره امتحان کنید.'], [$e->status(), $e->getMessage()]);
            self::assertSame(600, $e->retryAfter);
        }
        self::assertSame(2, $limiter->hit('tickets|open|7', 600), 'the refused one was not counted: the first, then this one');
    }

    public function testAnAttemptGivenBackLeavesItsRoomNeverLessThanNone(): void
    {
        $limiter = new RateLimiter($this->scratchDir() . '/throttle');
        $limiter->release('second_step|7');

        self::assertSame([1, 2], [$limiter->hit('second_step|7', 3600), $limiter->hit('second_step|7', 3600)], 'nothing was there to give back');
        $limiter->release('second_step|7');
        self::assertSame(2, $limiter->hit('second_step|7', 3600), 'one given back');

        $limiter->release('second_step|7');
        $limiter->release('second_step|7');
        $limiter->release('second_step|7');
        self::assertSame(1, $limiter->hit('second_step|7', 3600), 'never below none');
    }

    public function testAWindowClosesItsSecondsAfterItsFirstAttemptWhateverCameSince(): void
    {
        Carbon::setTestNow('2026-12-23 12:00:00');
        $limiter = new RateLimiter($this->scratchDir() . '/throttle');
        $limiter->hit('login|1.1.1.1', 900);

        Carbon::setTestNow('2026-12-23 12:10:00');
        self::assertSame(2, $limiter->hit('login|1.1.1.1', 900));
        self::assertSame(300, $limiter->attempt([['login|1.1.1.1', 2, 900]]), 'neither a later attempt nor a refused one holds it open longer');

        Carbon::setTestNow('2026-12-23 12:14:59');
        self::assertSame(1, $limiter->availableIn('login|1.1.1.1', 2));
        Carbon::setTestNow('2026-12-23 12:15:00');
        self::assertSame(0, $limiter->availableIn('login|1.1.1.1', 2));
        self::assertSame(1, $limiter->hit('login|1.1.1.1', 900), 'counted afresh');
    }

    public function testAClosedWindowStartsTheCountAgain(): void
    {
        $limiter = new RateLimiter($this->scratchDir() . '/throttle');
        $limiter->hit('link|1.1.1.1', 0);

        self::assertSame(0, $limiter->availableIn('link|1.1.1.1', 1), 'a window of no time is closed already');
        self::assertSame(1, $limiter->hit('link|1.1.1.1', 900), 'counted afresh');
    }

    public function testAWindowHeldAgainStaysFullAllAlongAndRunsFromNow(): void
    {
        Carbon::setTestNow('2026-12-23 12:00:00');
        $limiter = new RateLimiter($this->scratchDir() . '/throttle');
        $limiter->attempt([['sending|7', 1, 300]]);

        Carbon::setTestNow('2026-12-23 12:04:00');
        $limiter->renew('sending|7', 900);
        self::assertSame(900, $limiter->availableIn('sending|7', 1), 'its time runs from now');
        self::assertSame(900, $limiter->attempt([['sending|7', 1, 300]]), 'nobody else gets in, nor shortens it');

        // One whose time ran out is held all the same: its holder still works.
        Carbon::setTestNow('2026-12-23 13:00:00');
        $limiter->renew('sending|7', 300);
        self::assertSame(300, $limiter->availableIn('sending|7', 1));
    }

    /** One hit in fifty clears the counts a day old — in a shop installed under a path holding [ ] too. */
    public function testCountsADayOldGoInAFolderWhosePathReadsAsAPattern(): void
    {
        $dir = $this->scratchDir() . '/a[1]';
        $limiter = new RateLimiter($dir);
        $limiter->hit('login|1.1.1.1', 900);
        $old = $dir . '/' . hash('sha256', 'login|1.1.1.1') . '.json';
        touch($old, time() - 2 * 86400);

        for ($hit = 0; $hit < 2000 && is_file($old); $hit++) {
            $limiter->hit('login|2.2.2.2', 900);
            clearstatcache();
        }

        self::assertFileDoesNotExist($old);
        self::assertFileExists($dir . '/' . hash('sha256', 'login|2.2.2.2') . '.json', 'one still counting stays');
    }

    public function testAThrottleThatCannotKeepCountLetsNobodyTry(): void
    {
        // Its folder cannot be made: a file stands where it would be.
        $blocked = $this->scratchDir() . '/not-a-folder';
        file_put_contents($blocked, '');
        $limiter = new RateLimiter($blocked . '/throttle');

        foreach ([static fn() => $limiter->availableIn('login|1.1.1.1', 10), static fn() => $limiter->hit('login|1.1.1.1', 900)] as $attempt) {
            try {
                $attempt();
                self::fail('the throttle let an attempt through without counting it');
            } catch (ThrottleUnavailableException $e) {
                self::assertStringContainsString($blocked, $e->getMessage(), 'the log says which folder to fix');
            }
        }
    }

    public function testAnAttemptWhoseCountCannotBeWrittenIsRefusedNotLetThroughUncounted(): void
    {
        $dir = $this->scratchDir() . '/throttle';
        $limiter = new RateLimiter($dir);
        $limiter->hit('login|1.1.1.1', 900);

        // Something that is not a file stands where the address's count is kept.
        [$count] = Files::in($dir, '.json');
        unlink($count);
        mkdir($count);

        try {
            $limiter->hit('login|1.1.1.1', 900);
            self::fail('an attempt went uncounted');
        } catch (ThrottleUnavailableException $e) {
            self::assertStringContainsString($dir, $e->getMessage());
        }
    }

    /** A full disk (or a spent quota) takes the count's file and writes none of it: every attempt would be the first. */
    public function testAnAttemptOnADiskWithNoRoomIsRefusedNotCountedAsTheFirst(): void
    {
        FullDisk::mount();
        try {
            $limiter = new RateLimiter(FullDisk::SCHEME . '://throttle');
            foreach ([1, 2] as $try) {
                try {
                    $limiter->attempt([['login|1.1.1.1', 1, 900]]);
                    self::fail("attempt {$try} went through uncounted");
                } catch (ThrottleUnavailableException) {
                    self::addToAssertionCount(1);
                }
            }
        } finally {
            FullDisk::unmount();
        }
    }
}

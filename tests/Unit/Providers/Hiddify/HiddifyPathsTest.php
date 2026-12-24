<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Hiddify;

use App\Core\Security\Encrypter;
use App\Core\Support\Files;
use App\Modules\Providers\Drivers\Hiddify\HiddifyPaths;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The user path a Hiddify panel told the shop, kept across requests a day (an answer that did not come in time, a few
 * minutes: the path told before served meanwhile, within a week past its day, else none): under a name that gives away
 * neither the panel's address nor the admin's key, for what it was told to alone, forgotten on demand — and an
 * unwritable folder or no APP_KEY keeps nothing, never an error.
 */
final class HiddifyPathsTest extends TestCase
{
    private const TOLD_TO = "7\0https://hd.example/Ad7Pq2Lm9Xc\06f1c2a3b-4d5e-4f60-8a1b-2c3d4e5f6a7b";

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(new Carbon('2026-12-03 10:00:00', 'UTC'));
        $this->directory = $this->scratchDir() . '/panel-tokens';
    }

    public function testAPathIsKeptADayForWhatItWasToldTo(): void
    {
        $paths = $this->paths();
        self::assertNull($paths->find());

        $paths->keep('Us3rP4th');

        self::assertSame('Us3rP4th', $this->paths()->find(), 'another request finds it');
        self::assertNull($this->paths("8\0https://hd.example/Ad7Pq2Lm9Xc\06f1c2a3b-4d5e-4f60-8a1b-2c3d4e5f6a7b")->find(), 'another server');
        self::assertNull($this->paths("7\0https://hd.example/Ad7Pq2Lm9Xc\0aaaaaaaa-4d5e-4f60-8a1b-2c3d4e5f6a7b")->find(), 'another admin\'s key');

        $files = Files::in($this->directory);
        self::assertCount(1, $files);
        self::assertStringNotContainsString('hd.example', $files[0]);
        self::assertStringNotContainsString('6f1c2a3b', $files[0]);
        self::assertStringNotContainsString('6f1c2a3b', (string) file_get_contents($files[0]), 'the key is in the name\'s hash alone');

        Carbon::setTestNow(Carbon::now()->addSeconds(HiddifyPaths::KEEP_SECONDS - 1));
        self::assertSame('Us3rP4th', $this->paths()->find());
        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        self::assertNull($this->paths()->find(), 'a day later the panel is asked again');
        self::assertCount(1, Files::in($this->directory), 'the path told stays for a late answer');

        Carbon::setTestNow(Carbon::now()->addSeconds(HiddifyPaths::STALE_SECONDS));
        self::assertNull($this->paths()->find());
        self::assertSame([], Files::in($this->directory), 'a week past its day the file is gone');
    }

    public function testAForgottenPathIsAskedAgainAndKeepingClearsThoseGoneBy(): void
    {
        $this->paths()->keep('Us3rP4th');
        $this->paths()->forget();
        self::assertNull($this->paths()->find());

        $this->paths("9\0https://other.example/X\0bbbbbbbb-4d5e-4f60-8a1b-2c3d4e5f6a7b")->keep('Old');
        Carbon::setTestNow(Carbon::now()->addSeconds(HiddifyPaths::KEEP_SECONDS + HiddifyPaths::STALE_SECONDS));
        $this->paths()->keep('Us3rP4th');
        self::assertCount(1, Files::in($this->directory), 'one past its time deleted');
    }

    /** A shop installed under a path holding [ ], which a pattern reads as one of the characters inside. */
    public function testThoseGoneByGoFromAFolderWhosePathReadsAsAPattern(): void
    {
        $this->directory .= '/a[1]';
        $this->paths("9\0https://other.example/X\0bbbbbbbb-4d5e-4f60-8a1b-2c3d4e5f6a7b")->keep('Old');
        Carbon::setTestNow(Carbon::now()->addSeconds(HiddifyPaths::KEEP_SECONDS + HiddifyPaths::STALE_SECONDS));
        $this->paths()->keep('Us3rP4th');

        self::assertCount(1, Files::in($this->directory));
    }

    /**
     * A late answer past the path's day serves the path told before a few minutes more, again at each late answer — for
     * a week past its day, counted from its telling, not from the last late answer —; a path told since replaces it.
     */
    public function testALateAnswerServesThePathToldBeforeAFewMinutesWithinAWeek(): void
    {
        $this->paths()->keep('Us3rP4th');
        Carbon::setTestNow(Carbon::now()->addSeconds(HiddifyPaths::KEEP_SECONDS + 60));
        self::assertNull($this->paths()->find(), 'past its day: asked again');

        $this->paths()->keepNone();
        self::assertSame('Us3rP4th', $this->paths()->find(), 'the answer late: the path told before');
        Carbon::setTestNow(Carbon::now()->addSeconds(HiddifyPaths::NONE_SECONDS));
        self::assertNull($this->paths()->find(), 'a few minutes later the panel is asked again');

        Carbon::setTestNow(Carbon::now()->addSeconds(HiddifyPaths::STALE_SECONDS - HiddifyPaths::NONE_SECONDS - 120));
        $this->paths()->keepNone();
        self::assertSame('Us3rP4th', $this->paths()->find(), 'still within a week of its day');
        Carbon::setTestNow(Carbon::now()->addSeconds(HiddifyPaths::NONE_SECONDS));
        $this->paths()->keepNone();
        self::assertFalse($this->paths()->find(), 'a week past its day: none');

        $this->paths()->keep('N3wP4th');
        self::assertSame('N3wP4th', $this->paths()->find());
    }

    public function testAnAnswerThatDidNotComeInTimeIsKeptAsNoneAFewMinutes(): void
    {
        $this->paths()->keepNone();

        self::assertFalse($this->paths()->find(), 'none: not asked again');
        self::assertNull($this->paths("8\0https://hd.example/Ad7Pq2Lm9Xc\06f1c2a3b-4d5e-4f60-8a1b-2c3d4e5f6a7b")->find(), 'another server is asked');

        // Another server's path kept meanwhile leaves it be.
        $this->paths("8\0https://hd.example/Ad7Pq2Lm9Xc\06f1c2a3b-4d5e-4f60-8a1b-2c3d4e5f6a7b")->keep('Other');
        self::assertFalse($this->paths()->find());

        Carbon::setTestNow(Carbon::now()->addSeconds(HiddifyPaths::NONE_SECONDS - 1));
        self::assertFalse($this->paths()->find());
        Carbon::setTestNow(Carbon::now()->addSeconds(1));
        self::assertNull($this->paths()->find(), 'a few minutes later the panel is asked again');

        // A connection test asks afresh at once; a path told since replaces it.
        $this->paths()->keepNone();
        $this->paths()->forget();
        self::assertNull($this->paths()->find());
        $this->paths()->keepNone();
        $this->paths()->keep('Us3rP4th');
        self::assertSame('Us3rP4th', $this->paths()->find());
    }

    public function testWithoutAFolderAKeyOrAWritableFolderNothingIsKeptAndNothingFails(): void
    {
        $blocked = $this->scratchDir();
        touch($blocked . '/file');
        foreach ([new HiddifyPaths($this->service(Encrypter::class), '', self::TOLD_TO), new HiddifyPaths(new Encrypter(''), $this->directory, self::TOLD_TO), new HiddifyPaths($this->service(Encrypter::class), $blocked . '/file/paths', self::TOLD_TO)] as $paths) {
            $paths->keep('Us3rP4th');
            self::assertNull($paths->find());
            $paths->keepNone();
            self::assertNull($paths->find());
            $paths->forget();
        }
    }

    private function paths(string $toldTo = self::TOLD_TO): HiddifyPaths
    {
        return new HiddifyPaths($this->service(Encrypter::class), $this->directory, $toldTo);
    }
}

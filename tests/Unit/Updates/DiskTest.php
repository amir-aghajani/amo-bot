<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Modules\Updates\Disk;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use Tests\TestCase;

/**
 * The updater's file operations: a failure is an exception with PHP's reason, never a warning or a half-done file taken
 * for whole — a disk that fills midway among them —, and a delete takes a link itself, never what it points at.
 */
final class DiskTest extends TestCase
{
    public function testAWriteTheFileTakesNothingOfFailsAndSaysWhy(): void
    {
        $file = $this->scratchDir() . '/release.php';
        file_put_contents($file, 'whole');
        // Opened for reading alone, it takes nothing.
        $handle = fopen($file, 'rb');
        self::assertIsResource($handle);

        try {
            Disk::write($handle, 'more');
            self::fail('Not a byte was written.');
        } catch (\RuntimeException $e) {
            self::assertMatchesRegularExpression('/^Cannot write all of it: \S/', $e->getMessage());
        } finally {
            fclose($handle);
        }
        self::assertSame('whole', file_get_contents($file));
    }

    /** A disk that fills midway: PHP answers how much went, and no warning. */
    public function testAWriteCutShortFails(): void
    {
        $filling = new class {
            /** @var resource|null */
            public $context;
            private int $room = 4;

            public function stream_open(): bool
            {
                return true;
            }

            public function stream_write(string $bytes): int
            {
                $taken = min($this->room, strlen($bytes));
                $this->room -= $taken;

                return $taken;
            }
        };
        stream_wrapper_register('filling-disk', $filling::class);
        try {
            $handle = fopen('filling-disk://release.php', 'wb');
            self::assertIsResource($handle);
            Disk::write($handle, 'four');

            $this->expectExceptionObject(new \RuntimeException('Cannot write all of it.'));
            Disk::write(fopen('filling-disk://release.php', 'wb') ?: self::fail('not opened'), 'five5');
        } finally {
            stream_wrapper_unregister('filling-disk');
        }
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testAFullDiskFailsTheWrite(): void
    {
        $handle = fopen('/dev/full', 'wb');
        self::assertIsResource($handle);

        try {
            $this->expectException(\RuntimeException::class);
            Disk::write($handle, 'x');
        } finally {
            fclose($handle);
        }
    }

    public function testACopyThatFailsLeavesTheFileThereAsItWasAndNothingBesideIt(): void
    {
        $folder = $this->scratchDir();
        file_put_contents("{$folder}/.htaccess", 'old');

        try {
            Disk::copy("{$folder}/missing", "{$folder}/.htaccess");
            self::fail('There was nothing to copy.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('missing', $e->getMessage());
        }
        self::assertSame(['.htaccess'], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])));
        self::assertSame('old', file_get_contents("{$folder}/.htaccess"));
    }

    public function testAMoveThatCannotBeMadeSaysWhatWhereAndWhy(): void
    {
        $folder = $this->scratchDir();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('~^Cannot move \S*/missing to \S*/there: ~');
        Disk::move("{$folder}/missing", "{$folder}/there");
    }

    public function testADeleteGoesAsFarAsItsTimeAllowsAndSaysWhetherItIsDone(): void
    {
        $folder = $this->scratchDir() . '/vendor';
        Disk::folder("{$folder}/a/b");
        foreach (['x', 'a/y', 'a/b/z'] as $file) {
            file_put_contents("{$folder}/{$file}", '');
        }

        for ($calls = 1; !Disk::delete($folder, 0.0); $calls++) {
            self::assertDirectoryExists($folder);
            self::assertLessThan(20, $calls);
        }

        self::assertSame(6, $calls, 'three files and two folders, an entry a call, then the folder itself');
        self::assertDirectoryDoesNotExist($folder);
        self::assertTrue(Disk::delete($folder, INF), 'gone already');
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testADeleteTakesALinkAndNeverWhatItPointsAt(): void
    {
        $root = $this->scratchDir();
        Disk::folder("{$root}/shop");
        Disk::folder("{$root}/release");
        file_put_contents("{$root}/shop/config.php", 'the shop\'s');
        symlink("{$root}/shop", "{$root}/release/link");
        symlink("{$root}/shop", "{$root}/alone");

        self::assertTrue(Disk::delete("{$root}/release", INF));
        self::assertTrue(Disk::delete("{$root}/alone", INF));

        self::assertSame('the shop\'s', file_get_contents("{$root}/shop/config.php"));
        self::assertSame(['shop'], array_values(array_diff(scandir($root) ?: [], ['.', '..'])));
    }
}

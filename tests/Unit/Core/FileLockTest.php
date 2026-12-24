<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Core\Support\FileLock;
use PHPUnit\Framework\TestCase;

/**
 * The lock between processes: one holder at a time, free again once let go, and a disk that keeps no locks told apart
 * from a lock somebody holds — the scheduler goes on without one, but waits for another run.
 */
final class FileLockTest extends TestCase
{
    public function testOneHoldsItAtATime(): void
    {
        $path = sys_get_temp_dir() . '/amobot-lock-' . bin2hex(random_bytes(6)) . '.lock';
        try {
            $lock = FileLock::take($path);
            self::assertNotNull($lock);
            self::assertNull(FileLock::take($path), 'held');

            $lock->release();
            $again = FileLock::take($path);
            self::assertNotNull($again, 'let go');
            $again->release();
        } finally {
            @unlink($path);
        }
    }

    public function testADiskThatKeepsNoLocksIsNoOnesHold(): void
    {
        $disk = new class {
            /** @var resource|null */
            public $context;

            public function stream_open(): bool
            {
                return true;
            }

            /**
             * A lock refused for a reason of the disk's. flock() tells "somebody holds it" by the system's last error,
             * which a wrapper written in PHP cannot set — and an earlier test's refused lock leaves it at "would
             * block". A read of a missing file leaves it at "no such file", as such a disk leaves it at "no locks".
             */
            public function stream_lock(): bool
            {
                @file_get_contents(__DIR__ . '/no-such-file');

                return false;
            }

            /** @return array<string, int> */
            public function url_stat(): array
            {
                return ['mode' => 0o040777, 'uid' => 0, 'gid' => 0, 'size' => 0];
            }
        };
        stream_wrapper_register('lockless', $disk::class);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('keeps no locks');
            FileLock::take('lockless://disk/run.lock');
        } finally {
            stream_wrapper_unregister('lockless');
        }
    }
}

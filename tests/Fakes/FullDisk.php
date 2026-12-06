<?php

declare(strict_types=1);

namespace Tests\Fakes;

/**
 * A disk with no room left, as a stream wrapper (`fulldisk://…`): its folder is there and writable, a file opens and
 * reads, empties and takes a lock — and every write takes nothing, as a full disk or a spent quota does. PHP hands each
 * wrapper its `context` as a property of its own.
 */
#[\AllowDynamicProperties]
final class FullDisk
{
    public const SCHEME = 'fulldisk';

    /** @var array<string, string> What each file holds, by its address */
    private static array $files = [];

    private string $path = '';

    private int $position = 0;

    public static function mount(): void
    {
        self::$files = [];
        if (!in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_register(self::SCHEME, self::class);
        }
    }

    public static function unmount(): void
    {
        self::$files = [];
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $this->path = $path;
        self::$files[$path] ??= '';

        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$files[$this->path], $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    /** No room: nothing of it is written. */
    public function stream_write(string $data): int
    {
        return 0;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$files[$this->path]);
    }

    public function stream_truncate(int $size): bool
    {
        self::$files[$this->path] = substr(self::$files[$this->path], 0, $size);

        return true;
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool
    {
        $this->position = $offset;

        return true;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_lock(int $operation): bool
    {
        return true;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['mode' => 0o100666, 'size' => strlen(self::$files[$this->path])];
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return true;
    }

    /** @return array<string, int>|false A file it holds, else a folder anyone may write in */
    public function url_stat(string $path, int $flags): array|false
    {
        if (isset(self::$files[$path])) {
            return ['mode' => 0o100666, 'size' => strlen(self::$files[$path])];
        }

        return str_contains(substr($path, strlen(self::SCHEME) + 3), '.') ? false : ['mode' => 0o40777, 'size' => 0];
    }
}

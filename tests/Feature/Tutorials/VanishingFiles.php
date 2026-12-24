<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

/**
 * A tutorials' folder as a stream wrapper (`vanishing://…`) whose files are there for every look — is_file(), their size —
 * until one is opened: then it is gone, as a file another request deleted between the look and the read; or, one put as
 * unreadable, it stays and will not open. PHP hands each wrapper its `context` as a property of its own.
 */
#[\AllowDynamicProperties]
final class VanishingFiles
{
    public const SCHEME = 'vanishing';

    /** @var array<string, array{int, bool}> Each file's size and whether it goes once opened, by its address */
    private static array $files = [];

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

    /** A file of `$size` bytes at the address, there until it is opened — or, `$vanishes` false, there and never opened. */
    public static function put(string $address, int $size, bool $vanishes = true): void
    {
        self::$files[$address] = [$size, $vanishes];
    }

    /** Opened: gone, or unreadable. */
    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        if (self::$files[$path][1] ?? false) {
            unset(self::$files[$path]);
        }
        clearstatcache();

        return false;
    }

    /** @return array<string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        return isset(self::$files[$path]) ? ['mode' => 0o100644, 'size' => self::$files[$path][0]] : false;
    }
}

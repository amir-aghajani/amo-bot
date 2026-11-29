<?php

declare(strict_types=1);

namespace App\Core\Http;

use Psr\Http\Message\StreamInterface;

/**
 * A run of a file's bytes as an answer's body (FileResponder), read from disk a chunk at a time — never whole, so a 50 MB
 * video costs no memory. Its first byte is its position 0: Slim's emitter rewinds a body before it sends Content-Length
 * bytes of it, which on the file itself would send a range from the file's start. It ends where the file ends early (cut
 * short meanwhile), so a reader never waits on bytes that are not there.
 *
 * Read the first time while PHP answers a request (not on the command line), it lets go of PHP's output buffers and its
 * zlib compression first — nothing is in them by then (OutputGuardMiddleware took the stray output) —: a host whose
 * output_buffering is On (no limit) would keep the whole file in memory, and compression would send other bytes than
 * Content-Length says.
 */
final class FileSlice implements StreamInterface
{
    /** @var resource|null */
    private $handle;

    /** Where the next read starts, from the slice's first byte. */
    private int $position = 0;

    /** The file ended before the slice did. */
    private bool $cut = false;

    private bool $unbuffered = false;

    /** @param resource $handle */
    private function __construct($handle, private readonly int $first, private readonly int $length)
    {
        $this->handle = $handle;
    }

    /** `$length` bytes of the file from byte `$first`; null when it cannot be opened. */
    public static function open(string $path, int $first, int $length): ?self
    {
        $handle = is_file($path) ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            return null;
        }
        $slice = new self($handle, max(0, $first), max(0, $length));
        $slice->rewind();

        return $slice;
    }

    public function __toString(): string
    {
        try {
            $this->rewind();

            return $this->getContents();
        } catch (\RuntimeException) {
            return '';
        }
    }

    public function close(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function detach()
    {
        $handle = $this->handle;
        $this->handle = null;

        return $handle;
    }

    public function getSize(): int
    {
        return $this->length;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->handle === null || $this->cut || $this->position >= $this->length;
    }

    public function isSeekable(): bool
    {
        return $this->handle !== null;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $target = match ($whence) {
            SEEK_CUR => $this->position + $offset,
            SEEK_END => $this->length + $offset,
            default => $offset,
        };
        if ($this->handle === null || $target < 0 || fseek($this->handle, $this->first + $target) !== 0) {
            throw new \RuntimeException('The file cannot be read from there.');
        }
        $this->position = $target;
        $this->cut = false;
    }

    public function rewind(): void
    {
        $this->seek(0);
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('A file answer is not written to.');
    }

    public function isReadable(): bool
    {
        return $this->handle !== null;
    }

    public function read(int $length): string
    {
        if ($this->handle === null) {
            throw new \RuntimeException('The file is closed.');
        }
        $this->unbuffer();
        $wanted = min($length, $this->length - $this->position);
        if ($wanted <= 0 || $this->cut) {
            return '';
        }
        $bytes = @fread($this->handle, $wanted);
        if ($bytes === false || $bytes === '') {
            $this->cut = true;

            return '';
        }
        $this->position += strlen($bytes);
        $this->cut = strlen($bytes) < $wanted && feof($this->handle);

        return $bytes;
    }

    public function getContents(): string
    {
        $contents = '';
        while (!$this->eof()) {
            $contents .= $this->read(65_536);
        }

        return $contents;
    }

    public function getMetadata(?string $key = null): mixed
    {
        $metadata = $this->handle === null ? [] : stream_get_meta_data($this->handle);

        return $key === null ? $metadata : $metadata[$key] ?? null;
    }

    /** Let go of PHP's output buffers and compression once, as the answer goes out (not on the command line: a test's own). */
    private function unbuffer(): void
    {
        if ($this->unbuffered || PHP_SAPI === 'cli') {
            return;
        }
        $this->unbuffered = true;
        if (!headers_sent()) {
            @ini_set('zlib.output_compression', '0');
        }
        while (ob_get_level() > 0 && @ob_end_clean()) {
            // Each buffer in turn, the outermost last; one PHP will not let go of stays.
        }
    }
}

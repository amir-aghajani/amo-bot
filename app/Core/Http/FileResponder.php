<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Support\FileNames;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * A file on disk as an answer — a guide's picture, video or document —, streamed from disk (FileSlice), never read
 * whole, with what a browser's `<video>` needs: byte ranges (`Accept-Ranges: bytes`; one `Range` is a 206 with
 * `Content-Range`, one that starts past the end a 416; several ranges, another unit, a malformed one or one of another
 * version — `If-Range` — get the whole file), an ETag (`If-None-Match` naming it is a 304), its length, its
 * Cache-Control and `nosniff`. iOS plays a video only with working ranges. A range open at its end (`bytes=N-`, a
 * player's way of asking from N on) of a file shown inline gets OPEN_RANGE bytes at most, as a 206 with the file's
 * true length: a player that pauses its reading never holds a PHP process for a whole 50 MB video; it asks the next
 * part when it needs it. A file to save goes whole from N (a download resumed is not cut short), as
 * `application/octet-stream` with `Content-Disposition: attachment`, so nothing of it is ever rendered on the shop's
 * origin.
 */
final class FileResponder
{
    /** The most bytes a range open at its end of a file shown inline is answered with. */
    public const OPEN_RANGE = 2 * 1024 * 1024;

    /** The longest file name a Content-Disposition carries. */
    private const FILENAME_MAX = 120;

    /** The most digits a range's number is read with: more is past any file. */
    private const DIGITS = 18;

    /**
     * The answer for the file at `$path`: inline as `$type`, or — `$attachment`, the name to save it under — a download.
     * `$cache` is its Cache-Control. Null when the file is not there or cannot be read.
     */
    public static function serve(Request $request, Response $response, string $path, string $type, string $cache, ?string $attachment = null): ?Response
    {
        clearstatcache(true, $path);
        $stat = is_file($path) ? @stat($path) : false;
        if ($stat === false) {
            return null;
        }
        $size = (int) $stat['size'];
        // The file's version: a file kept under its name is never written again, so its size and time name it.
        $etag = '"' . substr(hash('sha256', $path . '|' . $size . '|' . (int) $stat['mtime']), 0, 32) . '"';

        $response = $response
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', $cache)
            ->withHeader('Accept-Ranges', 'bytes')
            ->withHeader('X-Content-Type-Options', 'nosniff');
        if (self::matches($request->getHeaderLine('If-None-Match'), $etag)) {
            return $response->withStatus(304);
        }

        // A part asked for only of the version its reader holds (If-Range) is the whole file once that is another one.
        $of = trim($request->getHeaderLine('If-Range'));
        $range = $of === '' || $of === $etag ? self::range($request->getHeaderLine('Range'), $size, $attachment === null ? self::OPEN_RANGE : null) : null;
        if ($range === false) {
            // Never kept for the address: the next ask may be another range. No body, so nothing to sniff either.
            return $response->withStatus(416)->withHeader('Content-Range', "bytes */{$size}")->withHeader('Content-Length', '0')->withHeader('Content-Type', 'text/plain')->withHeader('Cache-Control', 'no-store');
        }
        [$first, $last] = $range ?? [0, $size - 1];
        $body = FileSlice::open($path, $first, $last - $first + 1);
        if ($body === null) {
            return null;
        }

        $response = $response
            ->withBody($body)
            ->withHeader('Content-Type', $attachment === null ? $type : 'application/octet-stream')
            ->withHeader('Content-Length', (string) ($last - $first + 1));
        if ($attachment !== null) {
            $response = $response->withHeader('Content-Disposition', self::disposition($attachment));
        }

        return $range === null ? $response->withStatus(200) : $response->withStatus(206)->withHeader('Content-Range', "bytes {$first}-{$last}/{$size}");
    }

    /**
     * The one byte range `$header` asks of a file of `$size` bytes, its last byte within the file — one open at its end
     * `$open` bytes long at most (none for null) —: [first, last]; null for the whole file (no range, several, another
     * unit, a malformed one); false for one it cannot serve — starting past the end, the last 0 bytes, any range of an
     * empty file.
     *
     * @return array{int, int}|false|null
     */
    public static function range(string $header, int $size, ?int $open = null): array|false|null
    {
        if (preg_match('/^\s*bytes\s*=\s*(\d*)\s*-\s*(\d*)\s*$/Di', $header, $match) !== 1 || ($match[1] === '' && $match[2] === '')) {
            return null;
        }
        $from = self::number($match[1]);
        $to = self::number($match[2]);

        if ($from === null) {
            // The last $to bytes.
            if ($to === 0 || $size === 0) {
                return false;
            }

            return [max(0, $size - (int) $to), $size - 1];
        }
        if ($to !== null && $to < $from) {
            return null;
        }
        if ($from >= $size) {
            return false;
        }

        return [$from, min($to ?? ($open === null ? $size - 1 : $from + $open - 1), $size - 1)];
    }

    /** A range's number; null for none; PHP_INT_MAX for one longer than any file. */
    private static function number(string $digits): ?int
    {
        return match (true) {
            $digits === '' => null,
            strlen(ltrim($digits, '0')) > self::DIGITS => PHP_INT_MAX,
            default => (int) $digits,
        };
    }

    /** Whether `If-None-Match` names the ETag (weak or strong) or any version (`*`). */
    private static function matches(string $header, string $etag): bool
    {
        if (trim($header) === '') {
            return false;
        }
        foreach (explode(',', $header) as $tag) {
            $tag = trim($tag);
            if ($tag === '*' || preg_replace('/^W\//', '', $tag) === $etag) {
                return true;
            }
        }

        return false;
    }

    /**
     * A Content-Disposition — `attachment`, or `$type` `inline` — with the name to save it under: RFC 5987's for today's
     * browsers, a plain-ASCII one for the rest, nothing that can break the header. A long name loses the end of its name,
     * never its extension (an app saved without `.apk` does not install).
     */
    public static function disposition(string $name, string $type = 'attachment'): string
    {
        $name = FileNames::cut((string) preg_replace('/[\p{Cc}"\\\\]+/u', '', $name), self::FILENAME_MAX);
        if ($name === '') {
            return $type;
        }
        $ascii = (string) preg_replace('/[^A-Za-z0-9._-]/u', '_', $name);

        return sprintf("%s; filename=\"%s\"; filename*=UTF-8''%s", $type, $ascii, rawurlencode($name));
    }
}

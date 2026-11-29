<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Support;

use App\Core\Support\Picture;

/**
 * A guide's picture as the shop keeps and serves it (Services\TutorialFiles::upload()): written again by GD (Core\Support\
 * Picture, as Users\Services\CustomerPictures writes a receipt) — its pixels alone, no camera metadata, no location,
 * turned upright as its EXIF said (a JPEG's, a PNG's or a WebP's) — at its own size: a long screenshot stays legible,
 * never shrunk as a receipt is; a lossless WebP written lossless again. Where GD cannot, or would lose something — none,
 * a picture it does not read, an animated PNG or WebP (GD keeps one frame), one too large for PHP's free memory, one it
 * writes past a picture's most or writes broken — the metadata is cut out of the file instead, its pixels untouched: a
 * JPEG's APP1, APP3 to APP13 and APP15 segments, its comments and what follows its end (a phone's second picture); a
 * PNG's text, EXIF and time chunks; a WebP's EXIF and XMP chunks — its orientation alone written back, so it is never
 * shown on its side. A GIF and a video keep their bytes: GD keeps a GIF's first frame alone, and PHP has no video
 * encoder.
 */
final class Photos
{
    /** The quality a picture is written again with (JPEG, lossy WebP), as CustomerPictures writes one. */
    private const QUALITY = 85;

    /** Telegram's photo: width and height together at most this, in pixels. */
    private const TELEGRAM_SIDES = 10_000;

    /** Telegram's photo: its long side at most this many times its short one. */
    private const TELEGRAM_RATIO = 20;

    /** The PNG chunks that carry words, EXIF or a time, never pixels. */
    private const PNG_METADATA = ['tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME'];

    /** The most pixels a picture is decoded with at all: what its header claims past that is no host's memory. */
    private const MOST_PIXELS = 100_000_000;

    /** A picture's bytes (`$mime`: image/jpeg, image/png or image/webp) without their metadata. */
    public static function cleaned(string $bytes, string $mime): string
    {
        $orientation = self::orientationOf($bytes, $mime);

        return self::writtenAgain($bytes, $mime, $orientation) ?? match ($mime) {
            'image/jpeg' => self::jpegWithout($bytes, $orientation),
            'image/png' => self::pngWithout($bytes, $orientation),
            'image/webp' => self::webpWithout($bytes, $orientation),
            default => $bytes,
        };
    }

    /** Whether Telegram takes a `$width` × `$height` picture as a photo; past it, the bot sends it as a file. */
    public static function fitsTelegram(int $width, int $height): bool
    {
        return $width + $height <= self::TELEGRAM_SIDES && max($width, $height) <= self::TELEGRAM_RATIO * max(1, min($width, $height));
    }

    /**
     * The picture as GD writes it again, upright, in its own type — a lossless WebP lossless —; null where it cannot or
     * would lose something (see the class), or what it wrote is past a picture's most or does not read back.
     */
    private static function writtenAgain(string $bytes, string $mime, int $orientation): ?string
    {
        $chunks = array_column(match ($mime) {
            'image/png' => self::pngChunks($bytes)[0],
            'image/webp' => self::webpChunks($bytes)[0],
            default => [],
        }, 0);
        $lossless = in_array('VP8L', $chunks, true);
        if (array_intersect(['acTL', 'ANIM'], $chunks) !== [] || ($lossless && !defined('IMG_WEBP_LOSSLESS'))) {
            return null;
        }
        $size = Picture::size($bytes);
        $decodable = $size !== null && $size[0] * $size[1] <= self::MOST_PIXELS && Picture::decodable($size[0], $size[1], max($size), strlen($bytes));
        $image = $decodable ? Picture::decode($bytes) : null;
        if ($image === null) {
            return null;
        }
        $image = $orientation === 1 ? $image : Picture::upright($image, "\xFF\xD8" . self::orientationSegment($orientation));
        $quality = $lossless ? (int) constant('IMG_WEBP_LOSSLESS') : self::QUALITY;
        // GD warns, and writes part of a file, on a picture it read but cannot write (a palette index past its palette).
        set_error_handler(static fn(): bool => true);
        try {
            $encoded = Picture::encoded($image, $mime, $quality);
        } finally {
            restore_error_handler();
        }

        return $encoded !== null && strlen($encoded) <= Limits::PHOTO_BYTES && Picture::decode($encoded) !== null ? $encoded : null;
    }

    /** The orientation its EXIF says (1–8): a JPEG's APP1, a PNG's eXIf chunk, a WebP's EXIF chunk; 1 for none. */
    private static function orientationOf(string $bytes, string $mime): int
    {
        if ($mime === 'image/jpeg') {
            return Picture::orientation($bytes);
        }
        $chunks = $mime === 'image/png' ? self::pngChunks($bytes)[0] : ($mime === 'image/webp' ? self::webpChunks($bytes)[0] : []);
        foreach ($chunks as [$type, $chunk]) {
            if ($type === 'eXIf' || $type === 'EXIF') {
                $tiff = $type === 'eXIf' ? substr($chunk, 8, -4) : substr($chunk, 8, (int) unpack('V', $chunk, 4)[1]);
                $tiff = str_starts_with($tiff, "Exif\0\0") ? substr($tiff, 6) : $tiff;

                // Read as a JPEG's APP1 would hold it (Picture::orientation()), while it fits one.
                return strlen($tiff) > 65_000 ? 1 : Picture::orientation("\xFF\xD8\xFF\xE1" . pack('n', 8 + strlen($tiff)) . "Exif\x00\x00" . $tiff);
            }
        }

        return 1;
    }

    /**
     * A JPEG's segments up to its picture data without those that carry metadata (APP0's JFIF, APP2's colour profile and
     * APP14's Adobe colour kept), its orientation written back alone; nothing after its end. A segment it cannot read
     * ends the walk: the rest is kept as it is.
     */
    private static function jpegWithout(string $jpeg, int $orientation): string
    {
        if (!str_starts_with($jpeg, "\xFF\xD8")) {
            return $jpeg;
        }
        $kept = [];
        $at = 2;
        $length = strlen($jpeg);
        while ($at + 4 <= $length && $jpeg[$at] === "\xFF") {
            $marker = ord($jpeg[$at + 1]);
            if ($marker === 0xFF) {
                // A fill byte before the marker.
                $at++;

                continue;
            }
            $size = (ord($jpeg[$at + 2]) << 8) | ord($jpeg[$at + 3]);
            if ($marker === 0xDA || $size < 2 || $at + 2 + $size > $length) {
                break;
            }
            $segment = substr($jpeg, $at, 2 + $size);
            $metadata = ($marker >= 0xE1 && $marker <= 0xEF && $marker !== 0xEE && !($marker === 0xE2 && substr($segment, 4, 12) === "ICC_PROFILE\0")) || $marker === 0xFE;
            if (!$metadata) {
                $kept[] = $segment;
            }
            $at += 2 + $size;
        }
        if ($orientation !== 1) {
            // After JFIF's APP0, which comes first where there is one.
            array_splice($kept, isset($kept[0]) && str_starts_with($kept[0], "\xFF\xE0") ? 1 : 0, 0, [self::orientationSegment($orientation)]);
        }
        // The picture data ends at the first end marker: within it, 0xFF is always followed by 0x00 or a restart marker.
        $end = strpos($jpeg, "\xFF\xD9", $at);
        $rest = $end === false ? substr($jpeg, $at) : substr($jpeg, $at, $end + 2 - $at);

        return "\xFF\xD8" . implode('', $kept) . $rest;
    }

    /** A PNG's chunks without its text, EXIF and time ones — its orientation written back alone, after its header. */
    private static function pngWithout(string $png, int $orientation): string
    {
        [$chunks, $rest] = self::pngChunks($png);
        $kept = substr($png, 0, 8);
        foreach ($chunks as [$type, $chunk]) {
            $kept .= in_array($type, self::PNG_METADATA, true) ? '' : $chunk;
            if ($type === 'IHDR' && $orientation !== 1) {
                $tiff = self::orientationTiff($orientation);
                $kept .= pack('N', strlen($tiff)) . 'eXIf' . $tiff . pack('N', crc32('eXIf' . $tiff));
            }
        }

        return $kept . $rest;
    }

    /** A WebP's chunks without its EXIF and XMP ones — its orientation written back alone —, its header's flags and size told so. */
    private static function webpWithout(string $webp, int $orientation): string
    {
        if (!str_starts_with($webp, 'RIFF') || substr($webp, 8, 4) !== 'WEBP') {
            return $webp;
        }
        [$chunks, $rest] = self::webpChunks($webp);
        $kept = '';
        $extended = false;
        foreach ($chunks as [$type, $chunk]) {
            if ($type === 'VP8X' && strlen($chunk) > 8) {
                // Its flags: no XMP (0x04) any more, and EXIF (0x08) only for the orientation written back.
                $chunk[8] = chr((ord($chunk[8]) & ~0x0C) | ($orientation !== 1 ? 0x08 : 0));
                $extended = true;
            }
            $kept .= in_array($type, ['EXIF', 'XMP '], true) ? '' : $chunk;
        }
        if ($extended && $orientation !== 1) {
            $tiff = self::orientationTiff($orientation);
            $kept .= 'EXIF' . pack('V', strlen($tiff)) . $tiff;
        }
        $kept .= $rest;

        return 'RIFF' . pack('V', 4 + strlen($kept)) . 'WEBP' . $kept;
    }

    /**
     * A PNG's chunks, each [its type, its bytes], to its end; and what follows the last it could read — nothing after its
     * end, the rest as it is where a chunk cannot be read.
     *
     * @return array{list<array{string, string}>, string}
     */
    private static function pngChunks(string $png): array
    {
        $chunks = [];
        $at = 8;
        $length = strlen($png);
        while (str_starts_with($png, "\x89PNG") && $at + 12 <= $length) {
            $size = (int) unpack('N', $png, $at)[1];
            $type = substr($png, $at + 4, 4);
            if ($size > $length - $at - 12) {
                break;
            }
            $chunks[] = [$type, substr($png, $at, 12 + $size)];
            $at += 12 + $size;
            if ($type === 'IEND') {
                return [$chunks, ''];
            }
        }

        return [$chunks, substr($png, $at)];
    }

    /**
     * A WebP's chunks, each [its type, its bytes]; and what follows the last it could read, as it is.
     *
     * @return array{list<array{string, string}>, string}
     */
    private static function webpChunks(string $webp): array
    {
        $chunks = [];
        $at = 12;
        $length = strlen($webp);
        while (str_starts_with($webp, 'RIFF') && $at + 8 <= $length) {
            $size = (int) unpack('V', $webp, $at + 4)[1];
            if ($size > $length - $at - 8) {
                break;
            }
            $whole = 8 + $size + ($size % 2);
            $chunks[] = [substr($webp, $at, 4), substr($webp, $at, $whole)];
            $at += $whole;
        }

        return [$chunks, (string) substr($webp, $at)];
    }

    /** An APP1 segment whose EXIF holds the orientation alone. */
    private static function orientationSegment(int $orientation): string
    {
        $tiff = self::orientationTiff($orientation);

        return "\xFF\xE1" . pack('n', 2 + 6 + strlen($tiff)) . "Exif\x00\x00" . $tiff;
    }

    /** An EXIF block (TIFF, big-endian) holding the orientation alone. */
    private static function orientationTiff(int $orientation): string
    {
        return "MM\x00\x2A\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $orientation) . "\x00\x00" . "\x00\x00\x00\x00";
    }
}

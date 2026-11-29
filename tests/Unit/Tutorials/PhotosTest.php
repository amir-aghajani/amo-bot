<?php

declare(strict_types=1);

namespace Tests\Unit\Tutorials;

use App\Modules\Tutorials\Support\Photos;
use PHPUnit\Framework\TestCase;

/**
 * A guide's picture as the shop keeps it (Tutorials\Support\Photos): written again by GD — its pixels alone, upright as
 * its camera said — and, where GD cannot read it, its metadata cut out of the file instead (a JPEG's EXIF, XMP and
 * comments, its orientation kept; a PNG's text, EXIF and time; a WebP's EXIF and XMP); and Telegram's limits for a photo.
 */
final class PhotosTest extends TestCase
{
    private const GPS = 'GPSLatitude=35.6892N GPSLongitude=51.3890E Make=Samsung';

    public function testGdWritesAPhoneJpegAgainUprightWithNothingButItsPixels(): void
    {
        $image = imagecreatetruecolor(40, 20);
        self::assertNotFalse($image);
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();
        $phone = substr($jpeg, 0, 2) . self::exif(6) . substr($jpeg, 2, -2) . "\xFF\xFE\x00\x0Ca comment" . "\xFF\xD9";

        $kept = Photos::cleaned($phone, 'image/jpeg');

        self::assertStringNotContainsString('GPSLatitude', $kept);
        self::assertStringNotContainsString("Exif\x00\x00", $kept, 'no EXIF at all: the orientation is in its pixels now');
        self::assertSame([20, 40], array_slice((array) getimagesizefromstring($kept), 0, 2), 'turned upright as its camera said (6: a quarter turn)');
    }

    public function testAPngsTextIsGoneWhetherGdReadsItOrNot(): void
    {
        $image = imagecreatetruecolor(8, 8);
        self::assertNotFalse($image);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        $withText = substr($png, 0, 33) . self::chunk('tEXt', 'Comment' . "\x00" . self::GPS) . substr($png, 33);

        $kept = Photos::cleaned($withText, 'image/png');
        self::assertStringNotContainsString('GPSLatitude', $kept);
        self::assertSame([8, 8], array_slice((array) getimagesizefromstring($kept), 0, 2));

        // One GD does not read (a broken body): its chunks cut instead, and nothing after its end.
        $broken = "\x89PNG\r\n\x1A\n" . self::chunk('IHDR', pack('NN', 8, 8) . "\x08\x02\x00\x00\x00") . self::chunk('eXIf', self::GPS) . self::chunk('tIME', '1234567') . self::chunk('IDAT', 'not-zlib') . self::chunk('IEND', '') . 'trailing ' . self::GPS;
        self::assertSame("\x89PNG\r\n\x1A\n" . self::chunk('IHDR', pack('NN', 8, 8) . "\x08\x02\x00\x00\x00") . self::chunk('IDAT', 'not-zlib') . self::chunk('IEND', ''), Photos::cleaned($broken, 'image/png'));
    }

    public function testAJpegGdCannotReadLosesItsMetadataAndKeepsItsOrientation(): void
    {
        $jpeg = "\xFF\xD8" . "\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00" . self::exif(6) . "\xFF\xE1\x00\x11http://ns.adobe" . "\xFF\xED\x00\x0Biptc-city" . "\xFF\xFE\x00\x07hello"
            . "\xFF\xDB\x00\x04\x00\x00" . "\xFF\xDA\x00\x02 broken pixels \xFF\xD9" . "\xFF\xD8\xFF\xE1 a second picture's EXIF " . self::GPS;

        $kept = Photos::cleaned($jpeg, 'image/jpeg');

        self::assertStringNotContainsString('GPSLatitude', $kept, 'the EXIF, and the picture after the end, gone');
        self::assertStringNotContainsString('adobe', $kept);
        self::assertStringNotContainsString('iptc', $kept);
        self::assertStringNotContainsString('hello', $kept);
        self::assertSame(
            "\xFF\xD8" . "\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00" . "\xFF\xE1\x00\x22Exif\x00\x00MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00"
            . "\xFF\xDB\x00\x04\x00\x00" . "\xFF\xDA\x00\x02 broken pixels \xFF\xD9",
            $kept,
            'its JFIF, its tables and its pixels as they were; its orientation alone written back after the JFIF',
        );

        // Not even a JPEG's segments: as it came, past what can be read.
        self::assertSame("\xFF\xD8\xFF\xE0\x00\x10JFIF\x00first-picture", Photos::cleaned("\xFF\xD8\xFF\xE0\x00\x10JFIF\x00first-picture", 'image/jpeg'));
    }

    public function testAWebpGdCannotReadLosesItsExifAndXmpChunks(): void
    {
        $vp8x = self::riffChunk('VP8X', "\x0C\x00\x00\x00" . "\x07\x00\x00" . "\x07\x00\x00");
        $webp = self::riff($vp8x . self::riffChunk('VP8 ', 'not-a-picture') . self::riffChunk('EXIF', self::GPS) . self::riffChunk('XMP ', '<x:xmpmeta>city</x:xmpmeta>'));

        $kept = Photos::cleaned($webp, 'image/webp');

        self::assertSame(self::riff(self::riffChunk('VP8X', "\x00\x00\x00\x00" . "\x07\x00\x00" . "\x07\x00\x00") . self::riffChunk('VP8 ', 'not-a-picture')), $kept, 'its header says no EXIF and no XMP, and its size what is left');
    }

    /** A PNG's and a WebP's EXIF orientation turns them upright as GD writes them again, as a JPEG's does. */
    public function testAPngsAndAWebpsOrientationTurnsThemUpright(): void
    {
        $png = self::gd(static fn(\GdImage $image): bool => imagepng($image));
        $turned = substr($png, 0, 33) . self::chunk('eXIf', self::tiff(6)) . substr($png, 33);
        self::assertSame([20, 40], array_slice((array) getimagesizefromstring(Photos::cleaned($turned, 'image/png')), 0, 2));

        $vp8 = substr(self::gd(static fn(\GdImage $image): bool => imagewebp($image, null, 80)), 12);
        $webp = self::riff(self::riffChunk('VP8X', "\x08\x00\x00\x00" . "\x27\x00\x00" . "\x13\x00\x00") . $vp8 . self::riffChunk('EXIF', self::tiff(6)));
        self::assertSame([20, 40], array_slice((array) getimagesizefromstring(Photos::cleaned($webp, 'image/webp')), 0, 2));

        // Where GD cannot read it, its orientation is written back alone: never shown on its side.
        $broken = "\x89PNG\r\n\x1A\n" . self::chunk('IHDR', pack('NN', 40, 20) . "\x08\x02\x00\x00\x00") . self::chunk('eXIf', self::tiff(6) . self::GPS) . self::chunk('IDAT', 'not-zlib') . self::chunk('IEND', '');
        $kept = Photos::cleaned($broken, 'image/png');
        self::assertStringNotContainsString('GPSLatitude', $kept);
        self::assertStringContainsString(self::chunk('eXIf', self::tiff(6)), $kept);
    }

    /**
     * What GD would lose is not written again by it: an animated PNG keeps its frames (its metadata cut out alone), a
     * lossless WebP is written lossless, and a PNG GD reads but cannot write whole (a palette index past its palette) is
     * kept as it came, its metadata cut out.
     */
    public function testWhatGdWouldLoseIsKeptByCuttingTheMetadataAlone(): void
    {
        $png = self::gd(static fn(\GdImage $image): bool => imagepng($image));
        $animated = substr($png, 0, 33) . self::chunk('acTL', pack('NN', 2, 0)) . self::chunk('tEXt', 'Comment' . "\x00" . self::GPS) . substr($png, 33);
        self::assertSame(substr($png, 0, 33) . self::chunk('acTL', pack('NN', 2, 0)) . substr($png, 33), Photos::cleaned($animated, 'image/png'), 'its animation chunk kept');

        $lossless = self::gd(static fn(\GdImage $image): bool => imagewebp($image, null, IMG_WEBP_LOSSLESS));
        self::assertStringContainsString('VP8L', $lossless);
        $kept = Photos::cleaned($lossless, 'image/webp');
        self::assertStringContainsString('VP8L', $kept, 'lossless still');
        self::assertNotFalse(imagecreatefromstring($kept));

        $palette = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAyAAAAJYAQMAAACguBAzAAAAA1BMVEUAAACnej3aAAAApUlEQVR42u3NMREAIAwEsD+U47xVwPALU2IgmdpN6+QDiUQikUgkEolEIpFIJBKJRCKRSCQSiUQikUgkEolEIpFIJBKJRCKRSCQSiUQikUgkEolEIpFIJBKJRCKRSCQSiUQikUgkEolEIpFIJBKJRCKRSCQSiUQikUgkEolEIpFIJBKJRCKRAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAADwtmRVNKcy3SwbAAAAAElFTkSuQmCC', true);
        self::assertSame($palette, Photos::cleaned($palette, 'image/png'), 'as it came: GD wrote it broken');
    }

    public function testTelegramTakesAPhotoUpToTenThousandPixelsAroundAndATwentyToOneSide(): void
    {
        self::assertTrue(Photos::fitsTelegram(1080, 2400));
        self::assertTrue(Photos::fitsTelegram(5000, 5000));
        self::assertTrue(Photos::fitsTelegram(200, 4000));
        self::assertFalse(Photos::fitsTelegram(1080, 20000), 'a scrolling screenshot: 21080 around');
        self::assertFalse(Photos::fitsTelegram(6000, 4500));
        self::assertFalse(Photos::fitsTelegram(100, 2001), 'longer than 20 times its width');
    }

    /** An APP1 segment whose EXIF holds an orientation and a location's words. */
    private static function exif(int $orientation): string
    {
        $tiff = self::tiff($orientation) . self::GPS;

        return "\xFF\xE1" . pack('n', 2 + 6 + strlen($tiff)) . "Exif\x00\x00" . $tiff;
    }

    /** An EXIF block holding the orientation alone. */
    private static function tiff(int $orientation): string
    {
        return "MM\x00\x2A\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $orientation) . "\x00\x00" . "\x00\x00\x00\x00";
    }

    /**
     * A 40 × 20 picture GD writes.
     *
     * @param \Closure(\GdImage): bool $write
     */
    private static function gd(\Closure $write): string
    {
        $image = imagecreatetruecolor(40, 20);
        self::assertNotFalse($image);
        imagefilledrectangle($image, 0, 0, 19, 19, (int) imagecolorallocate($image, 200, 30, 30));
        ob_start();
        $write($image);

        return (string) ob_get_clean();
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    private static function riffChunk(string $type, string $data): string
    {
        return $type . pack('V', strlen($data)) . $data . (strlen($data) % 2 === 1 ? "\x00" : '');
    }

    private static function riff(string $chunks): string
    {
        return 'RIFF' . pack('V', 4 + strlen($chunks)) . 'WEBP' . $chunks;
    }
}

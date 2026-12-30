<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\QrSvg;
use chillerlan\QRCode\QRCode;
use PHPUnit\Framework\TestCase;

/** An address drawn as an SVG QR code reads back as that very address, and the picture loads and runs nothing. */
final class QrSvgTest extends TestCase
{
    public function testTheCodeReadsBackAsTheText(): void
    {
        foreach (['TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf', '0x55d398326f99059fF775485246999027B3197955', 'UQAbc_-123456789012345678901234567890123456789012'] as $text) {
            self::assertSame($text, (string) (new QRCode())->readFromBlob(self::drawn(QrSvg::markup($text))));
        }
    }

    public function testThePictureIsPlainMarkupAndItsAddressTheSame(): void
    {
        $svg = QrSvg::markup('T');

        self::assertDoesNotMatchRegularExpression('/<(?!\/?svg\b|path\b)|href|style|url\(/', $svg);
        self::assertSame($svg, base64_decode(substr(QrSvg::dataUri('T'), strlen('data:image/svg+xml;base64,')), true));
    }

    /** The markup's modules drawn as a PNG, ten pixels each. */
    private static function drawn(string $svg): string
    {
        self::assertSame(1, preg_match('/viewBox="0 0 (\d+) \1"/', $svg, $box));
        $side = max(1, (int) $box[1]) * 10;
        $image = imagecreatetruecolor($side, $side);
        imagefill($image, 0, 0, 0xFFFFFF);
        preg_match_all('/M(\d+) (\d+)h1v1h-1z/', $svg, $modules, PREG_SET_ORDER);
        foreach ($modules as [, $x, $y]) {
            imagefilledrectangle($image, (int) $x * 10, (int) $y * 10, (int) $x * 10 + 9, (int) $y * 10 + 9, 0);
        }
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * A QR code drawn as an SVG picture, black on white with the four modules of quiet zone the standard asks for: one path,
 * no script and nothing loaded, so it stands inside a page of the strictest policy (markup()) or in an <img> (dataUri()).
 * Needs no GD. For short text (an address) that always fits a code; the card a service comes with is Telegram\Qr\QrCard's.
 */
final class QrSvg
{
    /** Modules of white around the code on each side. */
    private const QUIET = 4;

    /** The code of `$text` as an <svg> element, as wide as what holds it. */
    public static function markup(string $text): string
    {
        $modules = (new QRCode(new QROptions(['eccLevel' => EccLevel::M, 'addQuietzone' => false])))->addByteSegment($text)->getQRMatrix()->getMatrix(true);
        $side = count($modules) + 2 * self::QUIET;
        $path = '';
        foreach ($modules as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $path .= sprintf('M%d %dh1v1h-1z', $x + self::QUIET, $y + self::QUIET);
                }
            }
        }

        return sprintf('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %1$d" shape-rendering="crispEdges"><path fill="#fff" d="M0 0h%1$dv%1$dH0z"/><path d="%2$s"/></svg>', $side, $path);
    }

    /** The same as a `data:` address, for an <img>. */
    public static function dataUri(string $text): string
    {
        return 'data:image/svg+xml;base64,' . base64_encode(self::markup($text));
    }
}

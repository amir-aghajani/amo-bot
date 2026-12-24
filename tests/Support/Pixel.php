<?php

declare(strict_types=1);

namespace Tests\Support;

/** The smallest pictures there are, by their bytes: a receipt, a ticket's screenshot, a logo of a test that only needs one. */
final class Pixel
{
    /** A PNG of one pixel. */
    public const PNG = "\x89PNG\r\n\x1A\n\0\0\0\x0DIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1F\x15\xC4\x89\0\0\0\x0DIDATx\xDAcd\xF8\xCFP\x0F\0\x03\x86\x01\x80Z4}k\0\0\0\0IEND\xAEB`\x82";

    /** Another PNG of one pixel: a second picture, where the same one twice means something (a receipt sent before). */
    public const OTHER_PNG = "\x89PNG\r\n\x1A\n\0\0\0\x0DIHDR\0\0\0\x01\0\0\0\x01\x08\x04\0\0\0\xB5\x1C\x0C\x02\0\0\0\x0BIDATx\xDAcd`\0\0\0\x06\0\x020\x81\xD0/\0\0\0\0IEND\xAEB`\x82";
}

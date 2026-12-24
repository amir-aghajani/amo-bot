<?php

declare(strict_types=1);

namespace App\Core\Support;

/** What every upload the shop takes is held to, whatever it is: PHP's own limit on this host, and the disk's room kept free. */
final class Uploads
{
    /** The room the shop keeps free on the host's disk: an upload that would eat into it is refused. */
    public const ROOM = 200 * 1024 * 1024;

    /** The most PHP takes in one upload on this host, bytes: the smaller of upload_max_filesize and post_max_size; 0 for none. */
    public static function limit(): int
    {
        $limits = array_filter(array_map(self::bytesOf(...), ['upload_max_filesize', 'post_max_size']));

        return $limits === [] ? 0 : min($limits);
    }

    /**
     * A size php.ini sets («12M»), in bytes; 0 for none. PHP warns of a unit it does not know («12MB») and reads the
     * number alone, as it does for itself: that is the limit, and no warning for every request.
     */
    public static function bytesOf(string $setting): int
    {
        $value = trim((string) ini_get($setting));

        return $value === '' ? 0 : max(0, (int) @ini_parse_quantity($value));
    }
}

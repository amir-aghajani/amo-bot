<?php

declare(strict_types=1);

namespace App\Support;

/**
 * A short name of what a confirmation showed — what a refund gives back and takes, which orders a quote counts —, sent
 * back with the yes: another one now means the yes was to something else. Ten characters, so a bot button carries it
 * within Telegram's 64 bytes; no secret, and none is kept from anyone by it.
 */
final class Fingerprint
{
    /** What one looks like: 10 of 0-9 and a-z. */
    public const PATTERN = '/^[0-9a-z]{10}\z/';

    public static function of(string $shown): string
    {
        return str_pad(base_convert(substr(hash('sha256', $shown), 0, 12), 16, 36), 10, '0', STR_PAD_LEFT);
    }
}

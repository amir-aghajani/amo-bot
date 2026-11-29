<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Support;

/**
 * How much a shop's «آموزش» holds: what the editors refuse past (in Persian, as a 422) and the panels show as the limits.
 * PHP's own upload limit (upload_max_filesize, post_max_size) may refuse a file before these do.
 */
final class Limits
{
    /** Platforms a shop. */
    public const PLATFORMS = 20;

    /** Guides a platform. */
    public const GUIDES = 30;

    /** Media items a guide: a Telegram album's most. */
    public const MEDIA = 10;

    /** Install and download links a guide. */
    public const LINKS = 6;

    /** A picture (JPEG, PNG or WebP): 10 MB. */
    public const PHOTO_BYTES = 10 * 1024 * 1024;

    /** A video (MP4) or a GIF (a GIF or an MP4): 50 MB. */
    public const VIDEO_BYTES = 50 * 1024 * 1024;

    /** Any other file: 50 MB. */
    public const DOCUMENT_BYTES = 50 * 1024 * 1024;

    /** The files of an agent's shop, all of them together: 300 MB. The main shop has no quota. */
    public const AGENT_QUOTA = 300 * 1024 * 1024;
}

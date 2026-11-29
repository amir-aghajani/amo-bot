<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Enums;

/**
 * What a guide's media item is: a picture, a video, a GIF (`animation`: a GIF or a silent MP4, as Telegram has it), any
 * other file (`document`: an app's installer, a PDF), or a `link` — an address with a button label (a video on YouTube
 * or Aparat, a channel post), no file of its own.
 */
enum MediaKind: string
{
    case Photo = 'photo';
    case Video = 'video';
    case Animation = 'animation';
    case Document = 'document';
    case Link = 'link';
}

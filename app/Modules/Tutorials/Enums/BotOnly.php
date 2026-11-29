<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Enums;

/**
 * Why a file an admin sent the bot stays Telegram's alone — kept by its file id, sent in the bot, but not on the host, so
 * the mini app and the website cannot show it («فقط در ربات») — as bot management says it when the file comes in.
 */
enum BotOnly
{
    /** Past the 20 MB Telegram hands a bot (or Telegram offers no download of it). */
    case TooBig;

    /** The agent's shop's files fill its quota (Limits::AGENT_QUOTA). */
    case QuotaFull;

    /** The host's disk is nearly full (Uploads::ROOM, the room every upload keeps). */
    case DiskFull;

    /** Its bytes are not what its kind says (a photo that is no picture, a video that is no MP4). */
    case OtherKind;

    /** Telegram did not hand it over, or the folder could not be written. */
    case NotDownloaded;

    /** Why, in a few plain words: «بیش از ۲۰ مگابایت است». */
    public function reason(): string
    {
        return match ($this) {
            self::TooBig => 'بیش از ۲۰ مگابایت است و تلگرام آن را به ربات نمی‌دهد',
            self::QuotaFull => 'فضای فایل‌های آموزش این فروشگاه پر است',
            self::DiskFull => 'فضای ذخیره سرور پر است',
            self::OtherKind => 'محتوای فایل با نوع آن جور نیست',
            self::NotDownloaded => 'دانلود آن از تلگرام انجام نشد',
        };
    }
}

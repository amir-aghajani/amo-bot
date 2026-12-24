<?php

declare(strict_types=1);

namespace App\Modules\Discounts\Enums;

/** How a discount code or a sale stands now, for the panels' badge (`used_up`: a code only). */
enum CodeState: string
{
    case Active = 'active';
    case Off = 'off';
    case Scheduled = 'scheduled';
    case Ended = 'ended';
    case UsedUp = 'used_up';

    /** Its name on the panels (lib/statuses.ts is held to it) and in the bot's management. */
    public function label(): string
    {
        return match ($this) {
            self::Active => 'فعال',
            self::Off => 'غیرفعال',
            self::Scheduled => 'شروع‌نشده',
            self::Ended => 'تمام‌شده',
            self::UsedUp => 'ظرفیت پر',
        };
    }
}

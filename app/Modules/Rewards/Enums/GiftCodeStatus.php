<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Enums;

/** Where a gift code stands, as the panels filter it: unused, redeemed, or expired untaken. */
enum GiftCodeStatus: string
{
    case Unused = 'unused';
    case Redeemed = 'redeemed';
    case Expired = 'expired';

    /** Its name on the panels (lib/statuses.ts is held to it) and in the bot's management. */
    public function label(): string
    {
        return match ($this) {
            self::Unused => 'استفاده‌نشده',
            self::Redeemed => 'استفاده‌شده',
            self::Expired => 'منقضی‌شده',
        };
    }
}

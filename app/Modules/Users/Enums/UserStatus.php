<?php

declare(strict_types=1);

namespace App\Modules\Users\Enums;

/** A customer's standing: the bot answers a banned one only with BotText::Banned, and the website refuses them. */
enum UserStatus: string
{
    case Active = 'active';
    case Banned = 'banned';

    /** Its name on the panels (lib/statuses.ts is held to it), in the report group and in the bot's management. */
    public function label(): string
    {
        return match ($this) {
            self::Active => 'فعال',
            self::Banned => 'مسدود',
        };
    }
}

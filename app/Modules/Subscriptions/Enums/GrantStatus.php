<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Enums;

/** Where a grant's part stands; a grant's own status is read off its parts (Models\Grant::status()). */
enum GrantStatus: string
{
    case Running = 'running';
    case Done = 'done';
    case Cancelled = 'cancelled';

    /** Its name on the panels (lib/statuses.ts is held to it) and in the bot's management. */
    public function label(): string
    {
        return match ($this) {
            self::Running => 'در حال انجام',
            self::Done => 'انجام‌شده',
            self::Cancelled => 'لغوشده',
        };
    }
}

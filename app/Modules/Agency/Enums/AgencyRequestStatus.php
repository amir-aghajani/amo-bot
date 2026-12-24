<?php

declare(strict_types=1);

namespace App\Modules\Agency\Enums;

/** Where an agency request — to become an agent, or a renewal — stands; a verdict is a compare-and-swap from pending. */
enum AgencyRequestStatus: string
{
    case Pending = 'pending';   // waiting for support
    case Approved = 'approved'; // the customer became an agent, or the agent's end moved on
    case Rejected = 'rejected'; // by support, or closed as the agency ended

    /** Its name on the panels (lib/statuses.ts is held to it) and in the bot's management. */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'در انتظار بررسی',
            self::Approved => 'تاییدشده',
            self::Rejected => 'ردشده',
        };
    }
}

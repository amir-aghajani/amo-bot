<?php

declare(strict_types=1);

namespace App\Modules\Reviews\Enums;

/**
 * Where a review stands (`reviews.status`): pending (waiting on support — the queue the panels count), approved (shown to
 * customers), or rejected (kept, never shown). Support may move an approved review to rejected and back.
 */
enum ReviewStatus: string
{
    case Pending = 'pending';

    case Approved = 'approved';

    case Rejected = 'rejected';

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

<?php

declare(strict_types=1);

namespace App\Modules\Support\Enums;

/**
 * Where a support ticket stands (`tickets.status`): open (waiting on support — the queue the panels count), answered
 * (support wrote last, waiting on the customer), or closed.
 */
enum TicketStatus: string
{
    case Open = 'open';

    case Answered = 'answered';

    case Closed = 'closed';

    /**
     * Its name on the panels and in the mini app (lib/statuses.ts is held to it), in the report group and in the bot's
     * management. What the customer reads in the bot is the shop's own text (BotText::TicketStatusOpen and its kin).
     */
    public function label(): string
    {
        return match ($this) {
            self::Open => 'در انتظار پاسخ',
            self::Answered => 'پاسخ‌داده‌شده',
            self::Closed => 'بسته‌شده',
        };
    }
}

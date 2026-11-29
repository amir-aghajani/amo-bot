<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/**
 * Whether one customer is offered a payment method now, and why (Services\MethodAccess) — its amounts and a card method's
 * room for the day aside: its switch, the account age it asks, and the customer's own rule on it (MethodRule).
 */
enum MethodState: string
{
    /** Offered: switched on, and their account old enough. */
    case On = 'on';
    /** Not offered: switched off. */
    case Off = 'off';
    /** Not offered: their account is younger than the method's `min_account_days`. */
    case Young = 'young';
    /** Never offered: they are on its block list. */
    case Blocked = 'blocked';
    /** Offered: they are on its allow list, whatever its switch and their account's age. */
    case Allowed = 'allowed';

    public function offered(): bool
    {
        return $this === self::On || $this === self::Allowed;
    }
}

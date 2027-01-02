<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Enums;

/** Where a service stands, as the shop last saw it on its panel. */
enum SubscriptionStatus: string
{
    case Active = 'active';
    /**
     * Frozen with its server (Services\ServerFreezes): its client switched off, the time and traffic left kept until its
     * server's services run again.
     */
    case Frozen = 'frozen';
    /** Its time or traffic ran out; a renewal (or an extension made on the panel) makes it run again. */
    case Expired = 'expired';
    /** Switched off by support; switched back on the same way. */
    case Disabled = 'disabled';
    /** Its panel no longer has the client (a sync or a screen found out); only deleting the row is left. */
    case Deleted = 'deleted';

    /** The services their customers have now: what Subscription::inForce() asks for. */
    public const IN_FORCE = [self::Active->value, self::Frozen->value];

    /**
     * Its name on the panels (lib/statuses.ts is held to it) and in the bot's management. What the customer reads in the
     * bot is the shop's own text (BotText::ServiceStatusActive and its kin).
     */
    public function label(): string
    {
        return match ($this) {
            self::Active => 'فعال',
            self::Frozen => 'متوقف‌شده',
            self::Expired => 'منقضی‌شده',
            self::Disabled => 'غیرفعال',
            self::Deleted => 'حذف‌شده',
        };
    }
}

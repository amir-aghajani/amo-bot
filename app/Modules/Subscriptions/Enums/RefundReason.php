<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Enums;

use App\Modules\Metering\MeteredGates;

/**
 * Why a prorated refund's amount comes to nothing (DTO\RefundQuote::$reason, the API's `SubscriptionRefundQuote.reason`):
 * the panels and the bot show it beside the 0 (label(): a clause, the bot adds what follows). A fee of 100% or a share
 * below one Toman is no reason: the breakdown says it.
 */
enum RefundReason: string
{
    /** No order counts: added by its link or brought from another bot, given free, or bought by whoever had it before. */
    case NothingPaid = 'nothing_paid';
    /** It ended — its time passed or its traffic is used up —: no money for a service that is over (a refund is refused). */
    case Ended = 'ended';
    /**
     * The shop's rule counts a share none of the orders counted has: the time of a service that never ends, unlimited
     * traffic, or orders without it (extra traffic by the time alone, extra time by the traffic alone).
     */
    case NotCounted = 'not_counted';
    /** All that was paid for is used: what is left was given free (support's days or traffic, a grant, a prize). */
    case UsedUp = 'used_up';
    /**
     * The traffic count holds less than its orders delivered — something took traffic away that nothing kept (its quota
     * lowered on the panel by hand, an order read off its plan) —, or more while an order is read off its plan (one
     * delivered before what it delivered was kept, its plan changed since): how much came free is not known, so none of
     * the traffic paid for is taken as left.
     */
    case UnknownUsage = 'unknown_usage';
    /**
     * The wallet pays it as it is used («پرداخت به ازای مصرف»): it has no period to take a share of, whatever its creation
     * fee was.
     */
    case Metered = 'metered';

    public function label(): string
    {
        return match ($this) {
            self::NothingPaid => 'برای این سرویس پرداختی از مشتری فعلی‌اش ثبت نشده است',
            self::Ended => 'سرویس تمام شده است (زمانش گذشته یا حجمش تمام شده)',
            self::NotCounted => 'با قاعده بازگشت وجه فروشگاه، چیزی از پرداختی این سرویس حساب نمی‌شود',
            self::UsedUp => 'هر چه پرداخت شده مصرف شده و آنچه مانده هدیه بوده است',
            self::UnknownUsage => 'مصرف حجم این سرویس کامل ثبت نشده است و همه حجم خریداری‌شده مصرف‌شده به حساب می‌آید',
            self::Metered => MeteredGates::NO_PERIOD,
        };
    }
}

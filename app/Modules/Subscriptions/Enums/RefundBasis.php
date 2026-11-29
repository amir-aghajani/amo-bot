<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Enums;

/**
 * What of a deleted service is left to give back (Services\RefundSettings, «بازگشت وجه»): the share of what was paid for
 * its current period that a prorated refund returns is the traffic left, the time left, or the less of the two — the
 * customer used more of one, and that one counts. Unlimited traffic, or a service that never ends, is no share: the other
 * alone counts, and with neither nothing is.
 */
enum RefundBasis: string
{
    /** «کمتر حجم و زمان باقی‌مانده»: the less of the traffic left and the time left. */
    case Both = 'both';
    /** «فقط زمان باقی‌مانده»: the time left alone. */
    case Time = 'time';
    /** «فقط حجم باقی‌مانده»: the traffic left alone. */
    case Traffic = 'traffic';

    public function label(): string
    {
        return match ($this) {
            self::Both => 'کمتر حجم و زمان باقی‌مانده',
            self::Time => 'فقط زمان باقی‌مانده',
            self::Traffic => 'فقط حجم باقی‌مانده',
        };
    }
}

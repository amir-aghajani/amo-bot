<?php

declare(strict_types=1);

namespace App\Modules\Agency\Enums;

/** What moved an agent's traffic (one line of `traffic_transactions`, Agency\Services\TrafficPool). */
enum TrafficTransactionType: string
{
    /** Bought from the main bot: a traffic order delivered. */
    case Purchase = 'purchase';
    /** Drawn by a purchase or extra traffic their bot delivered, or a free test account their bot made. */
    case Sale = 'sale';
    /** Drawn by a renewal their bot delivered. */
    case Renewal = 'renewal';
    /** Drawn by the traffic the shop gave one of their bot's services from its subscriptions screen («افزایش زمان و حجم»). */
    case Extension = 'extension';
    /**
     * Given back: what a failed or refunded delivery, or a failed extension, drew — or, out of the pool, what a refunded
     * traffic purchase had added.
     */
    case Refund = 'refund';
    /** Set right by the shop, either way. */
    case Adjust = 'adjust';
    /**
     * Drawn by the traffic their bot's «پرداخت به ازای مصرف» services used, as it was charged: never refused, so it may
     * take the pool below zero; no order's (TrafficPool's sums by order pass it by).
     */
    case Usage = 'usage';

    /** What the line was, as the traffic ledgers name it (the panels' lib/statuses.ts is held to it). */
    public function label(): string
    {
        return match ($this) {
            self::Purchase => 'خرید حجم',
            self::Sale => 'فروش',
            self::Renewal => 'تمدید',
            self::Extension => 'افزایش حجم',
            self::Refund => 'بازگشت حجم',
            self::Adjust => 'اصلاح پشتیبانی',
            self::Usage => 'پرداخت به ازای مصرف',
        };
    }
}

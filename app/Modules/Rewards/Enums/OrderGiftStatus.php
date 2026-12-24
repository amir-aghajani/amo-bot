<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Enums;

/**
 * Where a gift an order was promised stands (Models\OrderGift):
 * promised — the order is not being delivered yet; due — its delivery began: judged (a first purchase's), a lucky box
 * drawn, still to be given; given; void — not given, with its reason (GiftVoid); taken back — by the order's refund.
 */
enum OrderGiftStatus: string
{
    case Promised = 'promised';
    case Due = 'due';
    case Given = 'given';
    case Void = 'void';
    case TakenBack = 'taken_back';

    /** The status worded for the admin. */
    public function label(): string
    {
        return match ($this) {
            self::Promised => 'با تحویل داده می‌شود',
            self::Due => 'در انتظار تحویل',
            self::Given => 'داده شد',
            self::Void => 'داده نشد',
            self::TakenBack => 'پس گرفته شد',
        };
    }
}

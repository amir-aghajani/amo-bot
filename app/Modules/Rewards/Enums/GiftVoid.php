<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Enums;

/** Why a gift an order was promised was not given (Models\OrderGift::$reason). */
enum GiftVoid: string
{
    /** The offer is for a first purchase, and another of the customer's was paid before this one. */
    case NotFirst = 'not_first';
    /**
     * The offer is for so many orders, and another order of the customer's took its last use first: a customer's own
     * unpaid orders hold no use from each other, so the first delivered gets the gift.
     */
    case Used = 'used';
    /** What it gives is gone: its plan deleted, or nothing of a lucky box left to give. */
    case Gone = 'gone';
    /** It could not be given in days of trying (GiftGiving::GIVE_UP_DAYS): no server, or a suspended shop. */
    case Failed = 'failed';
    /** Its order was refunded, or closed, before it was given. */
    case Closed = 'closed';
    /** Days, traffic or devices for a plan made unlimited in them before the order was paid: there is nothing to add to. */
    case Needless = 'needless';

    /** The reason worded for the customer. */
    public function words(): string
    {
        return match ($this) {
            self::NotFirst => 'این هدیه برای خرید اول بود.',
            self::Used => 'این هدیه با سفارش دیگر شما داده شد.',
            self::Gone => 'این هدیه دیگر در فروشگاه نیست.',
            self::Failed => 'مشکلی پیش آمد؛ به پشتیبانی پیام بدهید.',
            self::Closed => 'سفارش بسته شد.',
            self::Needless => 'این بخش از سرویس شما نامحدود است و به این هدیه نیازی ندارد.',
        };
    }

    /** The reason worded for the admin. */
    public function label(): string
    {
        return match ($this) {
            self::NotFirst => 'برای خرید اول بود',
            self::Used => 'سقف این هدیه برای مشتری پر شده بود',
            self::Gone => 'دیگر در فروشگاه نبود',
            self::Failed => 'تلاش‌ها به جایی نرسید',
            self::Closed => 'سفارش قبل از دادن هدیه بسته شد',
            self::Needless => 'سرویس نامحدود بود و هدیه لازم نشد',
        };
    }
}

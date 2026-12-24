<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Enums;

/**
 * What a gift that comes with a purchase or a renewal gives (Models\GiftItem): days, traffic or devices more on the
 * service itself, wallet credit, a free service of a plan (an order of its own), or a discount code.
 */
enum GiftKind: string
{
    case Days = 'days';
    case Traffic = 'traffic';
    case Devices = 'devices';
    case Wallet = 'wallet';
    case Service = 'service';
    case Code = 'code';

    /** The kind worded for the admin. */
    public function label(): string
    {
        return match ($this) {
            self::Days => 'زمان اضافه',
            self::Traffic => 'حجم اضافه',
            self::Devices => 'کاربر اضافه',
            self::Wallet => 'شارژ کیف پول',
            self::Service => 'سرویس رایگان',
            self::Code => 'کد تخفیف',
        };
    }

    /**
     * Whether it goes into the terms of the very service the order buys or renews — delivered with it in one panel call
     * (Orders\Models\Order::givenPackage()) —, not given on its own afterwards.
     */
    public function onTerms(): bool
    {
        return match ($this) {
            self::Days, self::Traffic, self::Devices => true,
            self::Wallet, self::Service, self::Code => false,
        };
    }

    /** Whether its amount may be a percent: of the plan's traffic, of what is paid, or a code's off an order. */
    public function takesPercent(): bool
    {
        return $this === self::Traffic || $this === self::Wallet || $this === self::Code;
    }
}

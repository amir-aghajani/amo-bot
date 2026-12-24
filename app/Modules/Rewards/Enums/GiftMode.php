<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Enums;

/**
 * How an offer's gifts go to an order: all of them; one the customer picks before paying (the first, when nobody picks:
 * an automatic renewal, a website that knows of no gifts); or one drawn by weight as the order is delivered («جعبه شانس»:
 * its checkout names what it may be, never which).
 */
enum GiftMode: string
{
    case All = 'all';
    case Choice = 'choice';
    case Random = 'random';

    /** The mode worded for the admin. */
    public function label(): string
    {
        return match ($this) {
            self::All => 'همه هدیه‌ها',
            self::Choice => 'یکی به انتخاب مشتری',
            self::Random => 'جعبه شانس',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Enums;

/**
 * What became of a prize (Models\WheelSpin, Models\LotteryWinner): given; not given; or not known — its giving is under
 * way or was cut short, or the panel took the days or traffic and never answered —, held until it is
 * (Services\HeldPrizes): neither given again nor given back.
 */
enum PrizeState: string
{
    case Given = 'given';
    case Unsure = 'unsure';
    case NotGiven = 'not_given';

    /** The state worded for the admin. */
    public function label(): string
    {
        return match ($this) {
            self::Given => 'داده شد',
            self::Unsure => 'نامشخص',
            self::NotGiven => 'داده نشد',
        };
    }
}

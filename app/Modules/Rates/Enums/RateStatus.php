<?php

declare(strict_types=1);

namespace App\Modules\Rates\Enums;

/**
 * Where a currency's rate stands. Kept (`exchange_rates.status`): Missing, Waiting (a first rate the sources did not
 * agree on, waiting for the owner), Fresh, Held (a newer rate past the spike bound, the accepted one standing). Read only
 * (ExchangeRates::state()): Base (Toman), Off (switched off) and Stale (the accepted rate older than the owner's limit).
 * Only Base, Fresh and Held are usable: anything priced or paid in another waits.
 */
enum RateStatus: string
{
    case Base = 'base';
    case Off = 'off';
    case Missing = 'missing';
    case Waiting = 'waiting';
    case Fresh = 'fresh';
    case Held = 'held';
    case Stale = 'stale';

    /** Whether prices in the currency may be turned into Toman, and payments asked in it. */
    public function usable(): bool
    {
        return in_array($this, [self::Base, self::Fresh, self::Held], true);
    }

    /** Its name on the owner's screens. */
    public function label(): string
    {
        return match ($this) {
            self::Base => 'ارز پایه',
            self::Off => 'خاموش',
            self::Missing => 'بدون نرخ',
            self::Waiting => 'منتظر تایید اولین نرخ',
            self::Fresh => 'به‌روز',
            self::Held => 'نرخ تازه نگه داشته شده',
            self::Stale => 'قدیمی',
        };
    }
}

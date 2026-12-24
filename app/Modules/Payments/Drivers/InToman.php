<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers;

use App\Modules\Rates\Enums\Currency;

/** A payment driver whose gateway is asked in Toman — the shop's own, every driver's but one in another currency. */
trait InToman
{
    public function currency(array $settings): Currency
    {
        return Currency::IRT;
    }
}

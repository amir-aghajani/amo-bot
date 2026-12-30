<?php

declare(strict_types=1);

namespace App\Modules\Rates\Enums;

/** What a currency is: Toman, the shop's base; a country's money; a crypto; an app's own unit (the Telegram Star), which has no market. */
enum CurrencyKind: string
{
    case Base = 'base';
    case Fiat = 'fiat';
    case Crypto = 'crypto';
    case InApp = 'in_app';
}

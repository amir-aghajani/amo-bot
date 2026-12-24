<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A plan priced in a currency whose rate is usable, but whose Toman cannot be worked out at it — its prices as written
 * unreadable, or past the most a price may be at the rate now (Services\PlanRepricer leaves it unpriced): no rate to wait
 * for, so its refusal asks the customer to ask support (Services\SellingCurrencies::planRefusal()). A 422.
 */
final class PlanUnpricedException extends DomainRuleException
{
    public function __construct()
    {
        parent::__construct('قیمت این پلن الان در دسترس نیست؛ به پشتیبانی پیام بدهید.');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Rates\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Rates\DTO\RateState;

/**
 * Something priced or paid in a currency whose rate is not usable now (switched off, no rate yet, a first rate waiting
 * for the owner, too old): refused, in words a customer reads — the owner's reason is the state's (`state->reason`).
 */
final class CurrencyUnavailableException extends DomainRuleException
{
    public function __construct(
        /** Where the rate stands: the owner's reason (`reason`) is logged with the refusal. */
        public readonly RateState $state,
    ) {
        parent::__construct("قیمت این مورد به {$state->currency->title()} است و نرخ آن فعلا در دسترس نیست؛ کمی بعد دوباره امتحان کنید.");
    }
}

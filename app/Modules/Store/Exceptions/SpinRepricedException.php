<?php

declare(strict_types=1);

namespace App\Modules\Store\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A spin of the wheel whose cost is another than the page showed (`expected_cost`, Services\CustomerWheel): a 409 on it
 * naming the cost now, nothing spent — as a checkout's price is (CheckoutRefusedException::repriced()).
 */
final class SpinRepricedException extends DomainRuleException
{
    /** %s: a spin's cost now, or FREE. */
    public const MESSAGE = 'هزینه هر چرخش تغییر کرده و الان %s است؛ اگر هنوز می‌خواهید، دوباره بچرخانید.';
    public const FREE = 'رایگان';

    /** @param string|null $cost As the customer reads it; null: free now */
    public function __construct(?string $cost)
    {
        parent::__construct(sprintf(self::MESSAGE, $cost ?? self::FREE));
    }

    public function status(): int
    {
        return 409;
    }

    protected function field(): string
    {
        return 'expected_cost';
    }
}

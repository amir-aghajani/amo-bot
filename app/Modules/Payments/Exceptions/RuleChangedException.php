<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Payments\Enums\MethodRule;

/**
 * A change to a customer's rule on a payment method drawn from a screen that showed them on another list — or on none —
 * than they are on now (Services\PaymentMethodRules): another admin moved them meanwhile, so nothing is changed (a block
 * is never lifted unseen). A 422 under the field that carried what the screen showed (`rule` of a removal,
 * `expected_rule` of a change), saying where they are now.
 */
final class RuleChangedException extends DomainRuleException
{
    public const ON_A_LIST = 'این مشتری در این فاصله جابه‌جا شده و الان در %s این روش است؛ چیزی تغییر نکرد. دوباره نگاه کنید و اگر هنوز لازم است، دوباره انجام دهید.';
    public const ON_NONE = 'این مشتری در این فاصله از لیست‌های این روش برداشته شده است؛ چیزی تغییر نکرد. دوباره نگاه کنید و اگر هنوز لازم است، دوباره انجام دهید.';

    /** @param MethodRule|null $now Their rule now; null: on neither list */
    public function __construct(private readonly string $field, ?MethodRule $now)
    {
        parent::__construct($now === null ? self::ON_NONE : sprintf(self::ON_A_LIST, $now === MethodRule::Block ? '«لیست سیاه»' : '«لیست سفید»'));
    }

    protected function field(): string
    {
        return $this->field;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/**
 * A customer's rule for one payment method (`payment_method_users.rule`), above the method's switch and its account age
 * (`payment_methods.min_account_days`); no row is the method's own rules.
 */
enum MethodRule: string
{
    /** «لیست سفید»: offered the method even while it is switched off, whatever their account's age. */
    case Allow = 'allow';
    /** «لیست سیاه»: never offered it, a checkout with it refused, an open payment of it taking no receipt. */
    case Block = 'block';
}

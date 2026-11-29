<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Payments\Models\PaymentMethod;

/**
 * A built-in method — the wallet, the outside row — named for an allow list or a block list (Services\PaymentMethodRules):
 * it takes none — the wallet its switch alone, the outside row support's —, so it is as missing there as no row (404),
 * said in words.
 */
final class NoRulesException extends DomainRuleException
{
    public function __construct(PaymentMethod $method)
    {
        parent::__construct("«{$method->label}» روش داخلی فروشگاه است و لیست سفید و سیاه ندارد؛ فقط روشن و خاموش می‌شود.");
    }

    public function status(): int
    {
        return 404;
    }
}

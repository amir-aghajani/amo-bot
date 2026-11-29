<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * One of the shop's admins — also its customer — putting their own account on a payment method's allow list or block
 * list, or taking it off (Services\PaymentMethodRules): a 403, nobody allows or blocks themselves; another admin does it.
 */
final class OwnRuleException extends DomainRuleException
{
    public const MESSAGE = 'حساب خودتان را در لیست سفید یا سیاه روش پرداخت نمی‌توانید بگذارید یا بردارید؛ این کار با مدیر دیگری است.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function status(): int
    {
        return 403;
    }
}

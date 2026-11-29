<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * A Telegram account linked as the owner in the bot (OwnerLinks) put on a payment method's allow list or block list, or
 * taken off one, by anyone but the owner themselves (Services\PaymentMethodRules) — as only the owner bans it or changes
 * its role: a 403.
 */
final class OwnersRuleException extends DomainRuleException
{
    public const MESSAGE = 'این حساب تلگرام مالک فروشگاه است؛ لیست سفید یا سیاه روش‌های پرداختش را فقط خود مالک تغییر می‌دهد.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    public function status(): int
    {
        return 403;
    }
}

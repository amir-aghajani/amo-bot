<?php

declare(strict_types=1);

namespace App\Modules\Orders\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Subscriptions\Models\Subscription;

/**
 * A purchase of a «پرداخت به ازای مصرف» plan by a customer one of whose usage services is switched off for their wallet
 * (Metering's Meter::stateOf()): a new one would be born off too — the top-up that switches the one on comes first
 * (OrderService::openPurchase()). `$service` is the one off, for a screen that says which. A 422.
 */
final class UsageServiceOffException extends DomainRuleException
{
    public const MESSAGE = 'یکی از سرویس‌های «پرداخت به ازای مصرف» شما به‌خاطر موجودی کیف پول خاموش است؛ اول کیف پول را شارژ کنید تا روشن شود، بعد سرویس تازه بخرید.';

    public function __construct(public readonly Subscription $service)
    {
        parent::__construct(self::MESSAGE);
    }
}

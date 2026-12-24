<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Exceptions;

/**
 * A paid renewal whose service holds a renewal ahead its checkout never showed (ProvisioningService::renew(): one
 * delivered after the checkout was drawn — two checkouts open at once): replacing it would drop a period its customer was
 * not warned of, so nothing is renewed and nothing changes on the service. No failure for support to retry: the order is
 * closed and its payment goes to the customer's wallet (OrderService), who renews again from what is ahead now.
 */
final class RenewalAheadUnseenException extends \RuntimeException
{
    /** The order's notes, and its payment's: why it was closed and where its money went. */
    public const REASON = 'پیش از تحویل این تمدید، تمدید دیگری برای این سرویس ثبت شد که در پیش‌فاکتور آن نبود؛ سفارش لغو شد و مبلغ به کیف پول مشتری رفت.';

    public function __construct()
    {
        parent::__construct(self::REASON);
    }
}

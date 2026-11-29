<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Payments\Models\Payment;

/**
 * A receipt for a payment whose customer support put on its method's block list (Services\MethodAccess) — fake receipts
 * are the usual reason —: not taken, the customer sent to support; the payment stays for support to decide. A 422 on
 * `status` on the website, the bot's own words there («رسید از مشتری مسدود»).
 */
final class ReceiptBlockedException extends DomainRuleException
{
    public const MESSAGE = "رسید سفارش \u{200E}#%d پذیرفته نمی‌شود؛ لطفا برای پیگیری به پشتیبانی پیام دهید.";

    /** @param Payment $payment The payment the receipt was for */
    public function __construct(public readonly Payment $payment)
    {
        parent::__construct(sprintf(self::MESSAGE, $payment->order_id));
    }

    protected function field(): string
    {
        return 'status';
    }
}

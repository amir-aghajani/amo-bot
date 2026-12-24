<?php

declare(strict_types=1);

namespace App\Modules\Orders\Exceptions;

use App\Core\Exceptions\DomainRuleException;

/**
 * An Idempotency-Key reused for a different request: its order buys something else (another type, plan, server, service
 * or top-up amount — MESSAGE), it may still be paid and other gifts were picked with it (MESSAGE), or the key was first
 * sent with another payment method (OTHER_METHOD). A changed price is not a different request: the key's own order
 * answers it (OrderService::open()). Worded for the customer who pays; a website's developer has the field's name,
 * `idempotency_key`, and an admin's order by hand says it as Core\Exceptions\KeyReusedException (ManualOrders).
 */
final class RequestKeyReusedException extends DomainRuleException
{
    public const MESSAGE = 'این درخواست پیش‌تر برای سفارش دیگری فرستاده شده بود و این بار انجام نشد. اول در سفارش‌هایتان ببینید نتیجه بار قبل چه شد؛ اگر این یکی را هم می‌خواهید، از نو سفارش دهید.';
    public const OTHER_METHOD = 'این سفارش پیش‌تر با روش پرداخت دیگری فرستاده شده بود و این بار پرداختی انجام نشد. اگر می‌خواهید با این روش پرداخت کنید، از نو سفارش دهید.';

    public function __construct(string $message = self::MESSAGE)
    {
        parent::__construct($message);
    }

    /** The key's request asked for another way to pay. */
    public static function otherMethod(): self
    {
        return new self(self::OTHER_METHOD);
    }

    protected function field(): string
    {
        return 'idempotency_key';
    }
}

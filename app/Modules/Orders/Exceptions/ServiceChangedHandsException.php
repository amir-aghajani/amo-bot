<?php

declare(strict_types=1);

namespace App\Modules\Orders\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;

/**
 * A renewal or an extra whose delivery found its service handed to another customer since it was ordered (support's
 * transfer leaves the giver's orders paid or with a receipt in review): what they paid for is not added to someone
 * else's service (Models\Order::serviceChangedHands()). The order is cancelled and what paid it goes to the wallet of the
 * customer who paid (Services\OrderService); the message becomes the order's notes and its payment's, for support — the
 * customer is told in words of their own.
 */
final class ServiceChangedHandsException extends DomainRuleException
{
    public const MESSAGE = 'سرویس این سفارش پیش از تحویل به حساب دیگری منتقل شد و چیزی به آن اضافه نشد؛ سفارش لغو شد و مبلغی که پرداخت شده بود به کیف پول مشتری رفت.';

    /**
     * The notes of one whose money is left for support to give back: a try before this one may have sent it to its panel —
     * or it failed so in an earlier version.
     */
    private const FAILED = 'سرویس این سفارش پیش از تحویل به حساب دیگری منتقل شد و چیزی به آن اضافه نشد؛ مبلغ آن را به مشتری برگردانید.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    /** The order's notes when its money is left for support (FAILED). */
    public function leftToSupport(): string
    {
        return self::FAILED;
    }

    /** Whether the order failed for this refusal, its money left for support (FAILED). */
    public static function failedSo(Order $order): bool
    {
        return $order->status === OrderStatus::Failed && $order->notes === self::FAILED;
    }

    /** Whether the note, an order's or its payment's, is this refusal's. */
    public static function says(?string $note): bool
    {
        return $note === self::MESSAGE;
    }
}

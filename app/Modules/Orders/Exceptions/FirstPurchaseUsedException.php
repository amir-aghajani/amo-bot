<?php

declare(strict_types=1);

namespace App\Modules\Orders\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;

/**
 * An order made for the customer's first purchase — at the first-purchase price, or with a code for a first purchase
 * only — whose delivery found another purchase of theirs paid before it: two were ordered so before either was paid,
 * and only the first one paid is the first purchase (OrderService::assertFirstPurchase()). The order is
 * cancelled and what paid it goes to the customer's wallet (Services\OrderService); the message becomes the order's notes
 * and its payment's, for support — the customer is told in words of their own.
 */
final class FirstPurchaseUsedException extends DomainRuleException
{
    public const MESSAGE = 'این سفارش با قیمت خرید اول ثبت شده بود، ولی خرید دیگری از همین مشتری زودتر پرداخت شد؛ سفارش لغو شد و مبلغی که پرداخت شده بود به کیف پول مشتری رفت.';

    /** The same for an order made with a code for a first purchase only, by the code's text. */
    public const CODE = 'این سفارش با کد تخفیف خرید اول (%s) ثبت شده بود، ولی خرید دیگری از همین مشتری زودتر پرداخت شد؛ سفارش لغو شد و مبلغی که پرداخت شده بود به کیف پول مشتری رفت.';

    /**
     * The notes of ones whose money is left for support to give back: a try before this one may have sent it to its panel —
     * or it failed so in an earlier version.
     */
    private const FAILED = 'این سفارش با قیمت خرید اول ثبت شده بود، ولی خرید دیگری از همین مشتری زودتر پرداخت شد؛ مبلغ آن را به مشتری برگردانید.';
    private const FAILED_CODE = 'این سفارش با کد تخفیف خرید اول (%s) ثبت شده بود، ولی خرید دیگری از همین مشتری زودتر پرداخت شد؛ مبلغ آن را به مشتری برگردانید.';

    public function __construct(private readonly ?string $discountCode = null)
    {
        parent::__construct($discountCode === null ? self::MESSAGE : sprintf(self::CODE, $discountCode));
    }

    /** An order made with the first-purchase-only code `$code`. */
    public static function code(string $code): self
    {
        return new self($code);
    }

    /** The order's notes when its money is left for support (FAILED, FAILED_CODE). */
    public function leftToSupport(): string
    {
        return $this->discountCode === null ? self::FAILED : sprintf(self::FAILED_CODE, $this->discountCode);
    }

    /** Whether the order failed for this refusal, its money left for support (by the price or a code). */
    public static function failedSo(Order $order): bool
    {
        return $order->status === OrderStatus::Failed && self::reads((string) $order->notes, self::FAILED, self::FAILED_CODE);
    }

    /** Whether the note, an order's or its payment's, is this refusal's (by the price or a code). */
    public static function says(?string $note): bool
    {
        return self::reads((string) $note, self::MESSAGE, self::CODE);
    }

    private static function reads(string $note, string $words, string $withCode): bool
    {
        [$before, $after] = explode('%s', $withCode, 2);

        return $note === $words || (str_starts_with($note, $before) && str_ends_with($note, $after));
    }
}

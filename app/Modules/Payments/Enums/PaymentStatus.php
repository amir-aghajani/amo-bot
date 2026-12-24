<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/** Where a payment attempt stands. Every move between them is a compare-and-swap (PaymentService). */
enum PaymentStatus: string
{
    case Pending = 'pending';                 // started, not paid yet (a card transfer: no receipt yet)
    case AwaitingReview = 'awaiting_review';  // a card transfer's receipt waits for support
    case Paid = 'paid';
    case Failed = 'failed';                   // refused: a rejected receipt, or the gateway said no
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';

    /** Its name wherever support and customers read it; the panels' copy (lib/statuses.ts) is held to it. */
    public function label(): string
    {
        return match ($this) {
            self::Pending => 'در انتظار پرداخت',
            self::AwaitingReview => 'در انتظار بررسی',
            self::Paid => 'پرداخت‌شده',
            self::Failed => 'ناموفق',
            self::Cancelled => 'لغوشده',
            self::Refunded => 'بازپرداخت‌شده',
        };
    }

    /** @return list<self> Not settled: the money is not in, and even a refused receipt may still be approved by hand. */
    public static function open(): array
    {
        return [self::Pending, self::AwaitingReview, self::Failed];
    }

    public function isOpen(): bool
    {
        return in_array($this, self::open(), true);
    }

    /**
     * @return list<self> Where an online payment is one its gateway may still say was paid: waiting, given up on, or
     *                    dropped with its order — money may come on its page all the same, late or after the order closed.
     */
    public static function awaitingGateway(): array
    {
        return [self::Pending, self::Failed, self::Cancelled];
    }

    /** Whether an online payment in this state is one its gateway may still say was paid (awaitingGateway()). */
    public function awaitsGateway(): bool
    {
        return in_array($this, self::awaitingGateway(), true);
    }

    /** Paid — or refunded since —: the money came in, and its gateway has nothing more to say of it. */
    public function isSettled(): bool
    {
        return $this === self::Paid || $this === self::Refunded;
    }
}

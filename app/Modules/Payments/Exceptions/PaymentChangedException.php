<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Payments\Enums\PaymentStatus;

/**
 * Support decided a payment from a screen that showed it otherwise than it is now (Services\PaymentActions): a receipt
 * another admin rejected meanwhile, a payment held since «لغو شود؟» was asked, an order delivered since its refund was. A
 * 409 on `status`, nothing changed: the payment is read again, and asked about as it stands.
 */
final class PaymentChangedException extends DomainRuleException
{
    /** %s: the payment's status now. */
    public const STATUS = 'وضعیت این پرداخت از وقتی آن را دیدید عوض شده و الان «%s» است؛ کاری انجام نشد. دوباره نگاه کنید و اگر هنوز لازم است، دوباره انجام دهید.';

    public const REFUND = 'بعد از این سوال، وضعیت تحویل سفارش یا مبلغ بازپرداخت عوض شده است؛ برای همین چیزی بازپرداخت نشد. دوباره نگاه کنید و اگر هنوز می‌خواهید، تایید کنید.';

    /** Its status is no longer the one the screen showed: it is `$now`. */
    public static function to(PaymentStatus $now): self
    {
        return new self(sprintf(self::STATUS, $now->label()));
    }

    /** The receipt judged is no longer in review: `$why`, what became of it (PaymentActions::refusal()). */
    public static function decided(string $why): self
    {
        return new self($why);
    }

    /** The refund would do otherwise than its question said (Services\RefundTerms). */
    public static function refundTerms(): self
    {
        return new self(self::REFUND);
    }

    public function status(): int
    {
        return 409;
    }

    protected function field(): string
    {
        return 'status';
    }
}

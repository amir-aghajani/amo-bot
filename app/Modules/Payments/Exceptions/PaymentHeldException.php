<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;

/**
 * An order whose online payment is held for support (Services\OnlinePayments::isHeld()) — the gateway took money on it
 * that does not fit — is paid no other way meanwhile: the customer would pay twice. A 422 on `status` on the website, the
 * same words in the bot and on the gateway's return page (words()). Nothing was ordered or kept.
 */
final class PaymentHeldException extends DomainRuleException
{
    /** %d: the order, a left-to-right mark (U+200E) before it — after the Persian words it would read «12#». */
    public const MESSAGE = "پرداخت سفارش \u{200E}#%d برای بررسی به پشتیبانی رسیده است؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.";

    /**
     * MESSAGE of one held as its gateway hands the money back (PaymentService::NOTE_HELD_MONEY_BACK): never verified, the
     * customer is told it is on its way back. %d as in MESSAGE.
     */
    public const MONEY_BACK = "درگاه پرداخت سفارش \u{200E}#%d را تایید نکرد و مبلغ آن را به حساب شما برمی‌گرداند؛ این سفارش در بررسی پشتیبانی است و برای پیگیری می‌توانید به پشتیبانی پیام بدهید.";

    /** Whether its gateway hands the money back (PaymentService::NOTE_HELD_MONEY_BACK): the bot words it so too. */
    public readonly bool $moneyBack;

    /** @param Payment $held The order's payment held for support */
    public function __construct(Payment $held)
    {
        $this->moneyBack = $held->note === PaymentService::NOTE_HELD_MONEY_BACK;
        parent::__construct(self::words($held));
    }

    /** What the customer reads of a payment held for support: MONEY_BACK when its gateway hands the money back, else MESSAGE. */
    public static function words(Payment $held): string
    {
        return sprintf($held->note === PaymentService::NOTE_HELD_MONEY_BACK ? self::MONEY_BACK : self::MESSAGE, $held->order_id);
    }

    protected function field(): string
    {
        return 'status';
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Exceptions;

use App\Core\Exceptions\DomainRuleException;
use App\Modules\Payments\Enums\HeldMoney;
use App\Modules\Payments\Models\Payment;

/**
 * An order whose online payment is held for support (Services\OnlinePayments::isHeld()) — the gateway took money on it
 * that does not fit — is paid no other way meanwhile: the customer would pay twice. A 422 on `status` on the website, the
 * same words in the bot and on the gateway's return page (words()). Nothing was ordered or kept.
 */
final class PaymentHeldException extends DomainRuleException
{
    /** %d: the order, a left-to-right mark (U+200E) before it — after the Persian words it would read «12#». */
    public const MESSAGE = "پرداخت سفارش \u{200E}#%d برای بررسی به پشتیبانی رسیده است؛ دوباره پرداخت نکنید و برای پیگیری به پشتیبانی پیام بدهید.";

    /** MESSAGE of one whose gateway gives the money back to the payer's account (HeldMoney::ToAccount). %d as in MESSAGE. */
    public const MONEY_BACK = "درگاه پرداخت سفارش \u{200E}#%d را تایید نکرد و مبلغ آن را به حساب شما برمی‌گرداند؛ این سفارش در بررسی پشتیبانی است و برای پیگیری می‌توانید به پشتیبانی پیام بدهید.";

    /** MONEY_BACK of money the payer may have to claim from an email (HeldMoney::ByEmail). */
    public const MONEY_BACK_BY_EMAIL = "درگاه پرداخت سفارش \u{200E}#%d را تایید نکرد و مبلغ آن را برمی‌گرداند. اگر در صفحه درگاه ایمیل داده‌اید، ایمیلتان را ببینید؛ شاید باید پول را از آنجا پس بگیرید. این سفارش در بررسی پشتیبانی است و برای پیگیری می‌توانید به پشتیبانی پیام بدهید.";

    /** @param Payment $payment The order's payment held for support */
    public function __construct(public readonly Payment $payment)
    {
        parent::__construct(self::words($payment));
    }

    /** What the customer reads of a payment held for support, by where its money is. */
    public static function words(Payment $held): string
    {
        return sprintf(match (HeldMoney::of($held)) {
            HeldMoney::WithSupport => self::MESSAGE,
            HeldMoney::ToAccount => self::MONEY_BACK,
            HeldMoney::ByEmail => self::MONEY_BACK_BY_EMAIL,
        }, $held->order_id);
    }

    protected function field(): string
    {
        return 'status';
    }
}

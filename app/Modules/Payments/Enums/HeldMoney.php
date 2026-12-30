<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Rates\Enums\Currency;

/**
 * Where the money of a payment held for support is, as its customer is told: on the website and at the checkout
 * (Exceptions\PaymentHeldException), on the gateway's return page (Controllers\ReturnPage), in the bot
 * (Telegram\Handlers\OnlinePaymentHandler::held()) and in the notice (CustomerNotifier::paymentHeld()).
 */
enum HeldMoney
{
    /** Support's to look for. */
    case WithSupport;
    /** Its gateway gives it back (PaymentService::NOTE_HELD_MONEY_BACK), to the bank account it was paid from, by itself. */
    case ToAccount;
    /** Its gateway gives it back, and the payer may have to claim it from an email the gateway sends them (CoinPayments). */
    case ByEmail;

    /** A gateway asked in Toman is paid with a bank card; one asked in another currency, in a coin. */
    public static function of(Payment $held): self
    {
        return match (true) {
            $held->note !== PaymentService::NOTE_HELD_MONEY_BACK => self::WithSupport,
            ($held->currency ?? Currency::IRT)->isBase() => self::ToAccount,
            default => self::ByEmail,
        };
    }
}

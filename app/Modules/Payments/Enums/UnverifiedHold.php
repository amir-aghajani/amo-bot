<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

use App\Modules\Payments\Services\PaymentService;

/**
 * A hold for support whose payment the shop never verified (a held Exceptions\GatewayUnavailableException's
 * `unverified`): its note says so, never that the gateway confirmed it (PaymentService::NOTE_HELD), so nobody approves
 * by hand money the gateway is handing back.
 */
enum UnverifiedHold: string
{
    /** Not verified, and the gateway gives its money back to the payer (Vandar, NextPay, PayPing, PayStar past their windows). */
    case MoneyBack = 'money_back';
    /** Not verified by the shop — or the gateway would not say whether it was —: what came of its money is the gateway's panel's to show. */
    case Unknown = 'unknown';
    /**
     * A transfer named on the payment is in the shop's wallet and final, and its amount is no payment's: the money is real,
     * whose it is nobody knows — the hash shows a transfer, never who made it.
     */
    case Unclaimed = 'unclaimed';
    /**
     * The payment's own money, sent on a blockchain after its time was over, and worth less by now than the payment's sum —
     * or nobody can say what, the shop having no rate of the coin to use: whoever opens a payment and sends the coin only once it has fallen would pay the old price.
     */
    case CameLate = 'came_late';

    /** Its note on the payment: one of PaymentService::HELD_NOTES. */
    public function note(): string
    {
        return match ($this) {
            self::MoneyBack => PaymentService::NOTE_HELD_MONEY_BACK,
            self::Unknown => PaymentService::NOTE_HELD_UNCONFIRMED,
            self::Unclaimed => PaymentService::NOTE_HELD_UNCLAIMED,
            self::CameLate => PaymentService::NOTE_HELD_CAME_LATE,
        };
    }

    /**
     * Whether money of its own may be the shop's (Services\OnlinePayments::hold()'s `$money`): not for one the gateway
     * hands back, nor for a transfer that may be a stranger's — the customer of an order closed meanwhile is never told
     * it reached the shop.
     */
    public function money(): bool
    {
        return $this === self::Unknown || $this === self::CameLate;
    }
}

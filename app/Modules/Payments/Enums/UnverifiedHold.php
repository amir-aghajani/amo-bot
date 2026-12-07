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
    /** Not verified, and the gateway gives its money back to the payer (Vandar, NextPay, PayPing past their windows). */
    case MoneyBack = 'money_back';
    /** Not verified by the shop — or the gateway would not say whether it was —: what came of its money is the gateway's panel's to show. */
    case Unknown = 'unknown';

    /** Its note on the payment: one of PaymentService::HELD_NOTES. */
    public function note(): string
    {
        return match ($this) {
            self::MoneyBack => PaymentService::NOTE_HELD_MONEY_BACK,
            self::Unknown => PaymentService::NOTE_HELD_UNCONFIRMED,
        };
    }

    /**
     * Whether money of its own may be the shop's (Services\OnlinePayments::hold()'s `$money`): not for one the gateway
     * hands back — the customer of an order closed meanwhile is never told it reached the shop.
     */
    public function money(): bool
    {
        return $this !== self::MoneyBack;
    }
}

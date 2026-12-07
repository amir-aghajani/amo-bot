<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Models\Payment;

/**
 * An online gateway whose own question about a payment needs what the customer's return names (BitPay.ir: its verify
 * takes the transaction's id, `trans_id`, which only the address it sends the customer back to carries), or is helped
 * by it (PayPing: verify's `paymentRefId`, which its report may name too): the callback keeps that word on the payment,
 * each one apart (Services\OnlinePayments::heardReturn()) — the newest few at most, a newer one taking the oldest one's
 * place —, before it asks, so the shop's later asks (its task, «بررسی پرداخت», support's) have it too. The
 * return is the customer's browser and anyone may write its address, so the word is never believed: check() only asks
 * the gateway with it, and takes the gateway's answer for this payment only when it names this payment. With nothing
 * kept, a gateway that has no other way to ask says it could not (OnlineVerdict::$unasked: BitPay.ir); one that has
 * asks that way (PayPing's report), never unasked.
 */
interface NamingReturn extends OnlineGateway
{
    /**
     * The word to keep of a return to the payment's callback — its first field the gateway's id of what to ask about —;
     * null for a return that names nothing of the gateway's (the payment asked about as it stands). How many are kept is
     * the shop's (OnlinePayments::RETURNS_MOST), not the gateway's.
     *
     * @param array<string, mixed> $params The return's query, and its form's fields beneath it
     * @return array<string, string>|null
     */
    public function named(Payment $payment, array $params): ?array;
}

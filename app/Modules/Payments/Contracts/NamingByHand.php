<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

use App\Modules\Payments\Models\Payment;

/**
 * A gateway of returns (NamingReturn) whose return's word support may give by hand — what its own panel shows of a
 * payment whose customer paid and never came back (BitPay.ir: the transaction's id) —, kept and asked about as a
 * return's is (Services\PaymentActions::transaction()): never believed, only asked with.
 */
interface NamingByHand extends NamingReturn
{
    /**
     * The word a return naming `$id` would have kept on the payment (named()); null for what is not such an id.
     *
     * @return array<string, string>|null
     */
    public function typed(Payment $payment, string $id): ?array;
}

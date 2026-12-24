<?php

declare(strict_types=1);

namespace App\Modules\Users\Contracts;

use App\Modules\Users\Exceptions\InsufficientBalanceException;
use App\Modules\Users\Models\User;

/**
 * What a customer's «پرداخت به ازای مصرف» services used and their wallet has not paid yet: a service is charged once its
 * traffic is worth the shop's least charge, so for a while the balance holds money that is spent already. Whatever takes
 * money out of a wallet and refuses past its balance — a transfer, a purchase, a top-up's refund, the wheel's cost —
 * charges it first (charge()), so the balance it goes by is what the customer really has. Users owns this interface and
 * Metering's UnpaidUsageCharges implements it, so the dependency runs one way — Users and Payments name no meter
 * (LayersTest holds it).
 */
interface UnpaidUsage
{
    /**
     * What the customer's services owe now, in whole Toman, by the traffic read already: nothing is charged. One indexed
     * read for a customer who owes nothing.
     *
     * @return numeric-string
     */
    public function owed(User $customer): string;

    /**
     * Charge the customer's wallet what their services owe now, as owed() counts it: a usage line for each, which may take
     * the wallet into debt. One indexed read for a customer who owes nothing. Each charge is a transaction of its own that
     * locks the service, then the customer: never called inside one that holds the customer's row.
     *
     * @throws InsufficientBalanceException the debt would pass the deepest a wallet takes: nothing is to leave such a wallet
     */
    public function charge(User $customer): void;
}

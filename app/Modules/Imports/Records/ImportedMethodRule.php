<?php

declare(strict_types=1);

namespace App\Modules\Imports\Records;

/**
 * A customer the other bot kept from a way of paying, or let alone use it: a block or an allow on the shop's method that
 * way of paying came as (PaymentMethodRules).
 */
final class ImportedMethodRule
{
    public function __construct(
        public readonly string $key,
        public readonly string $customerKey,
        /** The way of paying, by its ImportedPaymentMethod key (`card`). */
        public readonly string $methodKey,
        /** An allow (true) or a block (false). */
        public readonly bool $allow,
        /** The reseller bot the customer is of, when they come only with its switch (ImportedCustomer::$reseller). */
        public readonly ?string $reseller = null,
    ) {}
}

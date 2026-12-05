<?php

declare(strict_types=1);

namespace App\Modules\Imports\Records;

/**
 * The free tests a customer had spent of their quota in the other bot, counted into this shop's quota as tests the shop
 * gave would be (TestAccounts): `$used` tests, those the other bot kept a trace of (`$tests`, the newest first) on their
 * day, panel and terms, the rest without. One record a customer.
 */
final class ImportedTestUse
{
    /** @param list<ImportedTest> $tests At most `$used` */
    public function __construct(
        /** The customer's key, as the import links their tests (Links::TEST_USE). */
        public readonly string $key,
        /** ImportedCustomer::$key. */
        public readonly string $customerKey,
        /** How many tests of their quota they had spent there; above 0. */
        public readonly int $used,
        public readonly array $tests = [],
        /** The other bot's reseller bot the customer belongs to (ImportedCustomer::$reseller); null for the bot itself. */
        public readonly ?string $reseller = null,
    ) {}
}

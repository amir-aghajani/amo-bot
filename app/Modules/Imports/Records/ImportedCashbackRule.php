<?php

declare(strict_types=1);

namespace App\Modules\Imports\Records;

/**
 * A cashback the other bot paid — a percent of what was paid by one way of paying, or of one customer group's renewals —,
 * made as one of the shop's cashback rules, switched off.
 */
final class ImportedCashbackRule
{
    public function __construct(
        public readonly string $key,
        /** A whole percent as the other bot kept it ("5"); the shop's rules take 1 to 100. */
        public readonly string $percent,
        /** The way of paying it holds for, by its ImportedPaymentMethod key; null for any. */
        public readonly ?string $methodKey = null,
        /** @var list<string>|null The kinds of order (OrderType values) it holds for; null for purchases and renewals. */
        public readonly ?array $orderTypes = null,
        /** The customer group it holds for (the survey's group name); null for any. */
        public readonly ?string $groupKey = null,
    ) {}
}

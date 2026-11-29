<?php

declare(strict_types=1);

namespace App\Modules\Payments\DTO;

/**
 * What a new card payment asks (Services\PaymentCards::amountFor()): its sum, and whether that sum may be another
 * payment's — none of its own was left while the shop listens to its bank SMS —, so no SMS approves it by itself: support
 * confirms it by its receipt (Models\Payment::sharesSum()).
 */
final class CardSum
{
    public function __construct(
        public readonly string $amount,
        public readonly bool $shared = false,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\DTO;

/**
 * A signed webhook's word (Contracts\SignedWebhook::hear()): the payment it names, by the gateway's reference for it —
 * null for an event about no payment —, and what the gateway said of it, kept on the payment as it is (its invoice's
 * `heard`) for the gateway's check() to read. `each`: the word names a thing of the gateway's own that it answers about
 * by itself — one of several for the payment (NOWPayments: one of the payments of its invoice — a coin picked again, a
 * deposit sent again), or its one invoice (Crypto Pay) —, so each different word is kept, in the order heard (`heard` a
 * list of them), not only the first, and a payment that has one is asked about once more before the shop gives up on it
 * (Services\OnlinePayments::close()).
 */
final class WebhookWord
{
    /** @param array<string, mixed> $word */
    public function __construct(
        public readonly ?string $reference,
        public readonly array $word,
        public readonly bool $each = false,
    ) {}
}

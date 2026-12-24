<?php

declare(strict_types=1);

namespace App\Modules\Imports\Records;

/**
 * A support conversation of the other bot's — a customer's messages and support's answers —, made as a ticket of the
 * customer's history: answered, or closed, never one waiting on support.
 */
final class ImportedTicket
{
    /**
     * `$messages` in order, their `at` null where the other bot kept no time. A conversation without a word is none: its
     * migrator passes it over.
     *
     * @param non-empty-list<array{staff: bool, text: string, at: \DateTimeImmutable|null}> $messages
     */
    public function __construct(
        /** What finds it in the other bot — MirzaBot's line: its code and its customer, `code|customer`. */
        public readonly string $key,
        public readonly string $customerKey,
        public readonly string $subject,
        public readonly array $messages,
        /** Closed; else answered — support's word was the last. */
        public readonly bool $closed = true,
        /** The reseller bot the customer is of, when they come only with its switch (ImportedCustomer::$reseller). */
        public readonly ?string $reseller = null,
    ) {}
}

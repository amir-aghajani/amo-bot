<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * A request as KeyedRequests keeps it: its Idempotency-Key, whose it is — a customer's of a shop, or its support's (and a
 * guest's) —, and a digest of what it asks, by which the same key with another request is told.
 */
final readonly class KeyedRequest
{
    private function __construct(
        public string $key,
        public int $shop,
        public int $user,
        public string $digest,
    ) {}

    /**
     * The request `$what` (a name of its own: «extend») asking `$asked` — the values as the work reads them, so the same
     * request typed otherwise is the same — under `$key`; null without one: the request is then done each time it comes.
     *
     * @param array<string, scalar|null> $asked
     * @param int $user The customer who sent it; 0 for support's, or a guest's
     */
    public static function of(?string $key, int $shop, string $what, array $asked, int $user = 0): ?self
    {
        return $key === null ? null : new self($key, $shop, $user, hash('sha256', $what . ' ' . json_encode($asked, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)));
    }
}

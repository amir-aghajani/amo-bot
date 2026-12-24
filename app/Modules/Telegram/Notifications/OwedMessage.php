<?php

declare(strict_types=1);

namespace App\Modules\Telegram\Notifications;

use App\Modules\Orders\Models\Order;
use App\Modules\Subscriptions\Models\Subscription;

/**
 * A message of something done that did not reach its customer, as their chat keeps it (OwedMessages): what it is about,
 * worded when it is sent — a service's link and password are never kept —, or, for what has no row to be worded from, its
 * words (Telegram HTML, no link nor password in them).
 */
final readonly class OwedMessage
{
    public const ORDER = 'order';
    public const TEST = 'test';
    public const LINK = 'link';
    public const WORDS = 'words';

    /**
     * @param string $kind One of the constants
     * @param int|string $what The order's or the service's id, or the words
     * @param int|null $at From when it may be sent by itself (a timestamp); null: only once the customer writes
     * @param int $since When it was first owed (a timestamp)
     */
    private function __construct(
        public string $kind,
        public int|string $what,
        public ?int $at,
        public int $since,
    ) {}

    /** What a paid order brought, or that its delivery failed: as the order stands when it is sent. */
    public static function order(Order $order): self
    {
        return new self(self::ORDER, $order->id, null, now()->getTimestamp());
    }

    public static function test(Subscription $test): self
    {
        return new self(self::TEST, $test->id, null, now()->getTimestamp());
    }

    /** A service's changed link, configs or password. */
    public static function link(Subscription $subscription): self
    {
        return new self(self::LINK, $subscription->id, null, now()->getTimestamp());
    }

    public static function words(string $html): self
    {
        return new self(self::WORDS, $html, null, now()->getTimestamp());
    }

    /** @param array<string, mixed> $kept toArray()'s */
    public static function of(array $kept): self
    {
        $what = $kept['what'] ?? '';

        return new self((string) ($kept['kind'] ?? ''), is_int($what) ? $what : (string) $what, isset($kept['at']) ? (int) $kept['at'] : null, (int) ($kept['since'] ?? 0));
    }

    public function from(?int $at): self
    {
        return new self($this->kind, $this->what, $at, $this->since);
    }

    public function about(self $other): bool
    {
        return $this->kind === $other->kind && $this->what === $other->what;
    }

    /** @return array{kind: string, what: int|string, at: int|null, since: int} */
    public function toArray(): array
    {
        return ['kind' => $this->kind, 'what' => $this->what, 'at' => $this->at, 'since' => $this->since];
    }
}

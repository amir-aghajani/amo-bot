<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\DTO;

use App\Modules\Orders\Models\Order;
use Illuminate\Database\Eloquent\Collection;

/**
 * What a renewal replaces (Services\CustomerRenewal::ahead()): the renewals of its service delivered whose period has not
 * begun, latest last — their money is the shop's, their term and traffic go with them. What every checkout warns of
 * before it is paid: `$hours` they take off the service and the traffic (takenBytes()), as their refunds would take them
 * back (`given_hours`, `given_bytes`, a plan's for one delivered before they were kept), and `$fingerprint`, which the
 * order keeps what its customer was shown by (Orders\Models\Order::$replaces_seen) and a door compares at the tap — the
 * first 8 hex of the sha1 of their ids, sorted and joined by ",", or "" for none.
 */
final class RenewalReplaces
{
    /**
     * @param list<Order> $orders
     * @param list<Order>|null $standing
     */
    private function __construct(
        public readonly array $orders,
        public readonly int $hours,
        public readonly string $fingerprint,
        private readonly int $taken,
        private readonly ?array $standing,
    ) {}

    /**
     * `$standing`: the service's renewals and extra time delivered and standing, in the order they were delivered, when
     * they were read with these (CustomerRenewal::replacesFor()) — what taking them off reads of the orders after them
     * (standing()).
     *
     * @param iterable<Order> $orders
     * @param iterable<Order>|null $standing
     */
    public static function of(iterable $orders, ?iterable $standing = null): self
    {
        $list = iterator_to_array($orders, false);
        $ids = array_map(static fn(Order $order): int => $order->id, $list);
        sort($ids);

        return new self(
            $list,
            array_sum(array_map(static fn(Order $order): int => $order->renewedHours(), $list)),
            $ids === [] ? '' : substr(sha1(implode(',', $ids)), 0, 8),
            // A reset of the traffic that replaced more than it gave takes nothing off (`given_bytes` less than nothing).
            array_sum(array_map(static fn(Order $order): int => max(0, $order->renewedBytes()), $list)),
            $standing === null ? null : iterator_to_array($standing, false),
        );
    }

    public static function none(): self
    {
        return self::of([]);
    }

    /** The traffic they take off the service, never less than nothing: each one's that gave any. */
    public function takenBytes(): int
    {
        return $this->taken;
    }

    /**
     * The orders' ids, in order — what a door passes on as what its customer was shown (OrderService::openRenewal()).
     *
     * @return list<int>
     */
    public function ids(): array
    {
        return array_map(static fn(Order $order): int => $order->id, $this->orders);
    }

    /**
     * The service's renewals and extra time delivered and standing as they were read with these, in the order they were
     * delivered — for TakeBacks::freed() to work out what taking them off hands on to the orders after them
     * without reading those again, a page of services at a time —; null when they were not read with them.
     *
     * @return Collection<int, Order>|null
     */
    public function standing(): ?Collection
    {
        return $this->standing === null ? null : new Collection($this->standing);
    }
}

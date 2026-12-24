<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\DTO;

use App\Modules\Orders\Models\Order;
use App\Modules\Rewards\DTO\GiftsBack;
use App\Modules\Subscriptions\Enums\RefundBasis;
use App\Modules\Subscriptions\Enums\RefundReason;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * What deleting a service would give back to its customer's wallet now (Services\RefundQuotes): what was paid for what it
 * still has (`paid`, its counted orders each less the cashback it earned), the shares of the traffic and the time paid for
 * that are left, the share of `paid` the counted orders' leftovers come to by the shop's rule (`fraction`), less the fee,
 * rounded down to whole Toman (`amount`) — and why that is nothing (`reason`), when the numbers were last read from the
 * panel (`syncedAt`), and a fingerprint of the orders counted, what each counts, the rule and the fee (`fingerprint`),
 * which a delete with money given back carries as it was when the amount was chosen. What the delete does with the gifts of
 * the counted orders (`gifts`, Rewards\Services\GiftRefunds::left()) is said with it: a free service and a code stand.
 */
final readonly class RefundQuote
{
    /**
     * `$orders`: the counted orders, in the order they were delivered, each with what it counts towards `paid`, the
     * traffic left of what it delivered (what an agent's pool gets back) and its share left by the rule ([part, whole]).
     * `$others`: the ids of the service's other standing orders — not counted —, which a delete giving money back closes
     * at a share of nothing.
     *
     * @param numeric-string $paid
     * @param numeric-string $amount
     * @param list<array{order: Order, amount: numeric-string, bytes_left: int, left: array{int, int}}> $orders
     * @param list<int> $others
     */
    public function __construct(
        public string $paid,
        /** 0 to 1; null for unlimited traffic, which is not counted. */
        public ?float $trafficLeft,
        /** 0 to 1; null for a service that never ends, which is not counted. */
        public ?float $timeLeft,
        public float $fraction,
        public int $feePercent,
        public string $amount,
        public RefundBasis $basis,
        public array $orders,
        /** 10 of 0-9 and a-z (Services\RefundQuotes::FINGERPRINT). */
        public string $fingerprint,
        public ?RefundReason $reason = null,
        public ?Carbon $syncedAt = null,
        public array $others = [],
        public GiftsBack $gifts = new GiftsBack(),
    ) {}

    /** Whether anything was paid for what the service still has: a refund with its delete may be given. */
    public function hasPaid(): bool
    {
        return Money::isPositive($this->paid);
    }

    /** Whether the service is over (its time passed or its traffic used up): nothing goes back for it. */
    public function ended(): bool
    {
        return $this->reason === RefundReason::Ended;
    }

    /**
     * Whether `$fingerprint` — the quote's as the admin saw it when they chose the amount (`refund_fingerprint`) — is this
     * one's: a renewal delivered or a payment refunded since, another order counted in place of one of the same price, the
     * same orders counting otherwise, or the shop's rule or fee changed, changes it, and the amount is to be chosen again.
     */
    public function seenAs(string $fingerprint): bool
    {
        return hash_equals($this->fingerprint, $fingerprint);
    }

    /**
     * The counted orders as the breakdown shows them, in the order they were delivered: each with what it counts towards
     * `paid` (`amount`), its share left by the rule (`left`, 0 to 1 to four places, rounded down) and what that is worth
     * before the fee (`worth`, Toman, rounded down to the cent). Their worths add up to `paid` × `fraction`, before
     * rounding.
     *
     * @return list<array{order: Order, amount: numeric-string, left: numeric-string, worth: numeric-string}>
     */
    public function lines(): array
    {
        return array_map(static fn(array $counted): array => [
            'order' => $counted['order'],
            'amount' => $counted['amount'],
            'left' => bcdiv((string) $counted['left'][0], (string) $counted['left'][1], 4),
            'worth' => Money::normalize(bcdiv(bcmul($counted['amount'], (string) $counted['left'][0], Money::SCALE), (string) $counted['left'][1], Money::SCALE)),
        ], $this->orders);
    }

    /**
     * `$given` (whole Toman, 0 to `paid`) split over the counted orders by what each is worth now (its amount × its share
     * left, exactly) — by what each counts when none is worth anything —, each share rounded down and never more than the
     * order counts, and what that leaves added newest first, to those worth something first, so the shares add up to
     * `$given` exactly. Kept on each order (`orders.refunded_amount`); an order whose share comes to nothing still keeps
     * its 0, as counted.
     *
     * @param numeric-string $given
     * @return array<int, numeric-string> By order id
     */
    public function shares(string $given): array
    {
        $given = Money::normalize($given);
        // Each worth as a whole number over one common denominator — the product of the shares' wholes.
        $common = array_reduce($this->orders, static fn(string $product, array $counted): string => bcmul($product, (string) $counted['left'][1], 0), '1');
        $weights = [];
        foreach ($this->orders as $counted) {
            [$part, $whole] = $counted['left'];
            $weights[$counted['order']->id] = bcdiv(bcmul(bcmul(bcmul($counted['amount'], '100', 0), (string) $part, 0), $common, 0), (string) $whole, 0);
        }
        $total = array_reduce($weights, static fn(string $sum, string $weight): string => bcadd($sum, $weight, 0), '0');
        if (bccomp($total, '0', 0) === 0) {
            foreach ($this->orders as $counted) {
                $weights[$counted['order']->id] = bcmul($counted['amount'], '100', 0);
            }
            $total = array_reduce($weights, static fn(string $sum, string $weight): string => bcadd($sum, $weight, 0), '0');
        }

        $shares = [];
        $left = $given;
        foreach ($this->orders as $counted) {
            $id = $counted['order']->id;
            $share = bccomp($total, '0', 0) > 0 ? Money::normalize(bcdiv(bcmul($given, $weights[$id], Money::SCALE), $total, 0)) : Money::normalize(0);
            $shares[$id] = Money::compare($share, $counted['amount']) > 0 ? Money::normalize($counted['amount']) : $share;
            $left = Money::subtract($left, $shares[$id]);
        }
        $newest = array_reverse($this->orders);
        usort($newest, static fn(array $a, array $b): int => (bccomp($weights[$b['order']->id], '0', 0) > 0) <=> (bccomp($weights[$a['order']->id], '0', 0) > 0));
        foreach ($newest as $counted) {
            if (!Money::isPositive($left)) {
                break;
            }
            $id = $counted['order']->id;
            $room = Money::subtract($counted['amount'], $shares[$id]);
            $more = Money::compare($room, $left) < 0 ? $room : $left;
            $shares[$id] = Money::add($shares[$id], $more);
            $left = Money::subtract($left, $more);
        }

        return $shares;
    }

    /**
     * As the API answers it (`SubscriptionRefundQuote`).
     *
     * @return array{paid: numeric-string, traffic_left: float|null, time_left: float|null, fraction: float, fee_percent: int, amount: numeric-string, basis: string, reason: string|null, synced_at: string|null, fingerprint: string, orders: list<array{id: int, type: string, amount: numeric-string, left: numeric-string, worth: numeric-string}>, gifts: array<string, mixed>|null}
     */
    public function toArray(): array
    {
        return [
            'paid' => $this->paid,
            'traffic_left' => $this->trafficLeft,
            'time_left' => $this->timeLeft,
            'fraction' => $this->fraction,
            'fee_percent' => $this->feePercent,
            'amount' => $this->amount,
            'basis' => $this->basis->value,
            'reason' => $this->reason?->value,
            'synced_at' => $this->syncedAt?->toIso8601String(),
            'fingerprint' => $this->fingerprint,
            'orders' => array_map(static fn(array $line): array => [
                'id' => $line['order']->id,
                'type' => $line['order']->type->value,
                'amount' => $line['amount'],
                'left' => $line['left'],
                'worth' => $line['worth'],
            ], $this->lines()),
            'gifts' => $this->gifts->toArray(),
        ];
    }
}

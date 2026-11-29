<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Rewards\Models\Cashback;
use App\Modules\Subscriptions\DTO\RefundQuote;
use App\Modules\Subscriptions\Enums\RefundBasis;
use App\Modules\Subscriptions\Enums\RefundReason;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * «بازگشت وجه»: what support's delete of a service gives back to its customer's wallet (SubscriptionActions::delete()),
 * worked out from the service's orders and what is left of it by the shop's rule (RefundSettings) — nothing saved until
 * give(). Which orders count, how each is worth what is left of what it delivered (walk(), in the order running() puts
 * them, free parts last) and why an amount is nothing (RefundReason): docs/Internals-Commerce.md, «Payments».
 */
final class RefundQuotes
{
    /** The wallet line of a prorated refund: «بازگشت وجه سرویس amir_1 (از ۳۰۰٬۰۰۰ تومان پرداختی دوره فعلی)». */
    public const LINE = 'بازگشت وجه سرویس %s (از %s پرداختی دوره فعلی)';

    /** What a quote's fingerprint looks like: 10 of 0-9 and a-z, short enough for a bot button to carry. */
    public const FINGERPRINT = '/^[0-9a-z]{10}$/';

    /** What an order of the service may have bought of what it still has. */
    private const TYPES = [OrderType::Purchase, OrderType::Renewal, OrderType::ExtraTraffic, OrderType::ExtraTime, OrderType::ExtraDevices];

    /** The orders that delivered days to the term, and traffic to the count. */
    private const DAYS = [OrderType::Purchase, OrderType::Renewal, OrderType::ExtraTime];
    private const TRAFFIC = [OrderType::Purchase, OrderType::Renewal, OrderType::ExtraTraffic];

    /** The decimals bcmath keeps for the share shown (`fraction`). */
    private const SCALE = 6;

    public function __construct(
        private readonly RefundSettings $settings,
        private readonly WalletService $wallet,
        private readonly TrafficPool $pool,
    ) {}

    /** What deleting the service would give back now. */
    public function quote(Subscription $subscription): RefundQuote
    {
        return $this->work($subscription, lock: false);
    }

    /**
     * quote() with its orders read under a lock, in the delete's transaction before they are unlinked from the service
     * (ProvisioningService::delete()'s `$kept`): a payment's full refund at the same moment (Payments\Services\
     * PaymentActions::refund()) lands before it, and is not counted, or after it, and is refused.
     */
    public function held(Subscription $subscription): RefundQuote
    {
        return $this->work($subscription, lock: true);
    }

    /**
     * Give `$given` (whole Toman, above 0 and at most `$quote`'s `paid`) to the service's customer's wallet in its shop —
     * a line naming the service and what was paid, kept with who gave it (`$reviewer`) —, keep each counted order's share
     * of it (RefundQuote::shares()) and close the service's other standing orders at a share of nothing (no full refund
     * of any of them after this, PaymentActions::refund()), and — in an agent's shop, unless the client stays on its
     * panel (`$leftOnPanel`: it keeps using that traffic) — give the agent's pool back the traffic left of what each
     * counted order delivered (TrafficPool::giveBackLeft()), in the delete's transaction that removes the service
     * (ProvisioningService::delete()'s `$removed`).
     *
     * @param numeric-string $given
     */
    public function give(Subscription $subscription, RefundQuote $quote, string $given, ?string $reviewer = null, bool $leftOnPanel = false): void
    {
        $shop = $subscription->shop();
        CurrentBot::run($shop, function () use ($subscription, $shop, $quote, $given, $reviewer, $leftOnPanel): void {
            $this->wallet->credit($subscription->user, $given, sprintf(self::LINE, $subscription->remote_name, Money::format($quote->paid)), $reviewer);
            foreach ($quote->shares($given) as $id => $share) {
                Order::query()->whereKey($id)->update(['refunded_amount' => $share]);
            }
            if ($quote->others !== []) {
                Order::query()->whereKey($quote->others)->whereNull('refunded_amount')->update(['refunded_amount' => Money::normalize(0)]);
            }
            if ($shop->isMain() || $leftOnPanel) {
                return;
            }
            foreach ($quote->orders as $counted) {
                if ($counted['bytes_left'] > 0) {
                    $this->pool->giveBackLeft($counted['order'], $shop, $counted['bytes_left']);
                }
            }
        });
    }

    private function work(Subscription $subscription, bool $lock): RefundQuote
    {
        return CurrentBot::run($subscription->shop(), function () use ($subscription, $lock): RefundQuote {
            $orders = self::standing($subscription, $lock);
            $termFrom = self::startOf($orders, 'reset_term');
            $trafficFrom = self::startOf($orders, 'reset_traffic');
            $basis = $this->settings->basis();
            $fee = $this->settings->feePercent();

            // Where the periods of the measures the rule counts begin: the orders since the earlier one count.
            $starts = array_merge(
                $basis !== RefundBasis::Traffic && $subscription->hasTerm() ? [$termFrom] : [],
                $basis !== RefundBasis::Time && $subscription->traffic_limit_bytes > 0 ? [$trafficFrom] : [],
            );
            $from = $starts !== [] ? min($starts) : match ($basis) {
                RefundBasis::Time => $termFrom,
                RefundBasis::Traffic => $trafficFrom,
                RefundBasis::Both => min($termFrom, $trafficFrom),
            };
            $counted = array_filter(self::net($subscription, $orders), static fn(int $i): bool => $i >= $from, ARRAY_FILTER_USE_KEY);
            $paid = array_reduce($counted, static fn(string $sum, string $amount): string => Money::add($sum, $amount), Money::normalize(0));
            $known = self::known($orders);
            $term = $subscription->hasTerm() ? self::term($subscription, $orders, $termFrom) : null;
            $layout = self::running($subscription, $orders, $termFrom, $term['start'] ?? null);
            $time = $term !== null ? self::time($subscription, $orders, $termFrom, $term, $layout, $known, $counted) : null;
            $traffic = self::traffic($subscription, $orders, $trafficFrom, $layout, $known, $counted);

            // What is left of each counted order by the rule, added up exactly: a sum of whole-number ratios, in cents.
            [$left, $of, $measured] = ['0', '1', false];
            $rows = [];
            foreach ($counted as $i => $amount) {
                $order = $orders[$i];
                $timeShare = $time === null ? null : match (true) {
                    $order->type === OrderType::ExtraDevices => $i < $termFrom ? [0, 1] : self::devicesLeft($subscription, $order),
                    !in_array($order->type, self::DAYS, true) => null,
                    default => $time['of'][$i] ?? [0, 1],
                };
                $trafficShare = $traffic === null || !in_array($order->type, self::TRAFFIC, true) ? null : $traffic['of'][$i] ?? [0, 1];
                $shares = array_values(array_filter(match ($basis) {
                    RefundBasis::Both => [$timeShare, $trafficShare],
                    RefundBasis::Time => [$timeShare],
                    RefundBasis::Traffic => [$trafficShare],
                }, static fn(?array $share): bool => $share !== null));
                $measured = $measured || $shares !== [];
                [$part, $whole] = self::least($shares);
                $worth = bcmul(bcmul($amount, '100', 0), (string) $part, 0);
                [$left, $of] = $whole === 1 ? [bcadd($left, bcmul($worth, $of, 0), 0), $of] : [bcadd(bcmul($left, (string) $whole, 0), bcmul($worth, $of, 0), 0), bcmul($of, (string) $whole, 0)];
                $rows[] = ['order' => $order, 'amount' => $amount, 'bytes_left' => $trafficShare !== null ? $trafficShare[0] : 0, 'left' => [$part, $whole]];
            }

            $reason = match (true) {
                !Money::isPositive($paid) => RefundReason::NothingPaid,
                $subscription->hasEnded() => RefundReason::Ended,
                !$measured => RefundReason::NotCounted,
                bccomp($left, '0', 0) !== 0 => null,
                $basis !== RefundBasis::Time && ($traffic['lost'] ?? false) => RefundReason::UnknownUsage,
                default => RefundReason::UsedUp,
            };
            $gives = $reason === null || $reason === RefundReason::UsedUp || $reason === RefundReason::UnknownUsage;
            if (!$gives) {
                // Nothing goes back, whatever is left: no order is worth anything (their worths add up to the nothing given).
                $rows = array_map(static fn(array $row): array => [...$row, 'left' => [0, 1], 'bytes_left' => 0], $rows);
            }
            // In cents, less the fee: one division, rounded down once.
            $amount = $gives ? bcdiv(bcmul($left, (string) (RefundSettings::FEE_MAX - $fee), 0), bcmul($of, (string) (100 * RefundSettings::FEE_MAX), 0), 0) : '0';
            $paidCents = bcmul($paid, '100', 0);

            return new RefundQuote(
                paid: $paid,
                trafficLeft: $traffic !== null ? self::ratio($traffic['share']) : null,
                timeLeft: $time !== null ? self::ratio($time['share']) : null,
                fraction: $gives && bccomp($paidCents, '0', 0) > 0 ? round((float) bcdiv($left, bcmul($of, $paidCents, 0), self::SCALE), 4) : 0.0,
                feePercent: $fee,
                amount: Money::normalize($amount),
                basis: $basis,
                orders: $rows,
                fingerprint: self::fingerprint($rows, $paid, $basis, $fee),
                reason: $reason,
                syncedAt: $subscription->last_synced_at,
                others: array_values(array_map(static fn(Order $order): int => $order->id, array_diff_key($orders, $counted))),
            );
        });
    }

    /**
     * The service's orders that may have bought what it still has — delivered, nothing of them taken back —, in the order
     * they were delivered (by `fulfilled_at`, then id; one delivered before that was kept by when it was made), locked
     * when `$lock`.
     *
     * @return list<Order>
     */
    private static function standing(Subscription $subscription, bool $lock): array
    {
        $query = Order::query()
            ->where('subscription_id', $subscription->id)
            ->whereIn('type', array_map(static fn(OrderType $type): string => $type->value, self::TYPES))
            ->where('status', OrderStatus::Fulfilled->value)
            ->whereNull('taken_back_at')
            ->with('plan');
        if ($lock) {
            $query->lockForUpdate();
        }
        $orders = $query->get()->all();
        usort($orders, static fn(Order $a, Order $b): int => [self::deliveredAt($a), $a->id] <=> [self::deliveredAt($b), $b->id]);

        return $orders;
    }

    private static function deliveredAt(Order $order): int
    {
        return ($order->fulfilled_at ?? $order->created_at)?->getTimestamp() ?? 0;
    }

    /**
     * Where the current period of `$flag` (`reset_term`, `reset_traffic`) begins among `$orders`: the last that started it
     * afresh, else the first.
     *
     * @param list<Order> $orders
     */
    private static function startOf(array $orders, string $flag): int
    {
        $from = 0;
        foreach ($orders as $i => $order) {
            if ($order->getAttribute($flag) === true) {
                $from = $i;
            }
        }

        return $from;
    }

    /**
     * The orders of `$orders` that may count (the class's rules), by where they stand among them, each with its amount less
     * the cashback it earned and kept.
     *
     * @param list<Order> $orders
     * @return array<int, numeric-string>
     */
    private static function net(Subscription $subscription, array $orders): array
    {
        $cashback = Cashback::query()
            ->whereIn('order_id', array_map(static fn(Order $order): int => $order->id, $orders))
            ->whereNull('reversed_at')
            ->pluck('amount', 'order_id');
        $owned = $subscription->owner_since;
        $back = $subscription->counted_from?->getTimestamp();
        $net = [];
        foreach ($orders as $i => $order) {
            if ((int) $order->user_id !== (int) $subscription->user_id
                || ($owned !== null && ($order->created_at === null || $order->created_at->lt($owned)))
                || ($back !== null && self::deliveredAt($order) < $back)
                || $order->pricing === OrderPricing::Gift
                || $order->refunded_amount !== null
                || ($order->type === OrderType::ExtraDevices && ServiceTerms::devicesGone($subscription, $order->fulfilled_at))) {
                continue;
            }
            $amount = Money::atLeastZero(Money::subtract($order->amount, (string) ($cashback[$order->id] ?? '0')));
            if (Money::isPositive($amount)) {
                $net[$i] = $amount;
            }
        }

        return $net;
    }

    /**
     * The orders of `$orders` that were paid for, counted or not — whoever placed them, whenever —: their parts are used in
     * the order they run; a gift's, or one at no price, came free (used last).
     *
     * @param list<Order> $orders
     * @return array<int, true>
     */
    private static function known(array $orders): array
    {
        $known = [];
        foreach ($orders as $i => $order) {
            if ($order->pricing !== OrderPricing::Gift && Money::isPositive($order->amount)) {
                $known[$i] = true;
            }
        }

        return $known;
    }

    /**
     * The current term, in seconds: the time left of it (all of it while it waits for the first connection, or for a
     * deadline with no term known — a client added by its link whose panel keeps none — until it passes), the term
     * (`duration_hours`, or its deadline less when its clock started when that is longer: days added on the panel by hand
     * move the deadline alone), less the time it had run when an order brought it back from its end after it began
     * (revivedAt()), and where it starts (its deadline less the term; null with no deadline).
     *
     * @param list<Order> $orders
     * @return array{left: int, whole: int, start: int|null}
     */
    private static function term(Subscription $subscription, array $orders, int $from): array
    {
        $deadline = $subscription->expires_at?->getTimestamp();
        $started = $subscription->starts_at?->getTimestamp();
        $left = $deadline === null ? PHP_INT_MAX : max(0, $deadline - Carbon::now()->getTimestamp());
        $ran = $deadline !== null && $started !== null ? max(0, $deadline - $started) : null;
        $term = match (true) {
            $subscription->duration_hours > 0 => max($subscription->duration_hours * ServiceTerms::HOUR, $ran ?? 0),
            $ran !== null => $ran,
            default => $left,
        };
        $back = self::revivedAt($subscription, $orders, $from);
        if ($back !== null && $deadline !== null) {
            $term -= min($term, max(0, $back - ($deadline - $term)));
        }

        return ['left' => $left, 'whole' => $term, 'start' => $deadline !== null ? $deadline - $term : null];
    }

    /**
     * The orders in the order the service uses what they delivered: as delivered, but a renewal queued behind the period
     * in use (`ip_limit_queued`) after the extras delivered while it waited — their days go in ahead of it (ServiceTerms::
     * grant() moves `period_ends_at`), their traffic is used before it — until its queue began: at the deadline it was
     * queued behind, as the term's parts place it from `$start` (free days, whose moment is not kept, after them). Where
     * the row keeps a queue's start it is taken as kept (`queues`, each its renewals and `begin`): `period_ends_at` for
     * the one still waiting (`waiting`: the renewals whose days fill the term from it to the deadline, run last), and
     * `ip_limit_reset_at` for the one that began last (ServiceTerms::periodOver()).
     *
     * @param list<Order> $orders
     * @return array{order: list<int>, queues: list<array{members: list<int>, begin: int}>, waiting: array{members: list<int>, begin: int}|null}
     */
    private static function running(Subscription $subscription, array $orders, int $termFrom, ?int $start): array
    {
        $queued = array_keys(array_filter($orders, static fn(Order $order, int $i): bool => $i >= $termFrom && $order->type === OrderType::Renewal && $order->ip_limit_queued, ARRAY_FILTER_USE_BOTH));
        $deadline = $subscription->expires_at?->getTimestamp();
        $waits = $subscription->period_ends_at?->getTimestamp();
        $began = $subscription->ip_limit_reset_at?->getTimestamp();
        // The renewals whose queue starts where the row says: the last one that waits, and the last delivered before the
        // queue that began last.
        $kept = [];
        if ($start !== null && $deadline !== null && $queued !== []) {
            $before = $began !== null && $began >= $start && $began <= Carbon::now()->getTimestamp()
                ? array_filter($queued, static fn(int $i): bool => self::deliveredAt($orders[$i]) < $began) : [];
            if ($before !== []) {
                $kept[max($before)] = $began;
            }
            if ($waits !== null) {
                $kept[max($queued)] = $waits;
            }
        }

        [$order, $queue, $queues] = [[], [], []];
        // The deadline as the parts delivered so far place it, and where the queue waiting (`$queue`) starts — as the row
        // keeps it (`$anchored`), or as worked out.
        [$placed, $starts, $anchored] = [$start ?? 0, 0, null];
        foreach ($orders as $i => $item) {
            if ($i < $termFrom) {
                $order[] = $i;

                continue;
            }
            // The queue began before this order was delivered: its renewals ran from then.
            if ($queue !== [] && self::deliveredAt($item) >= $starts) {
                $queues = $anchored !== null ? [...$queues, ['members' => $queue, 'begin' => $anchored]] : $queues;
                [$order, $queue, $anchored] = [[...$order, ...$queue], [], null];
            }
            $hours = in_array($item->type, self::DAYS, true) ? self::hoursOf($item) * ServiceTerms::HOUR : 0;
            if (in_array($i, $queued, true)) {
                if ($queue === []) {
                    $starts = $placed;
                }
                $queue[] = $i;
                if (isset($kept[$i])) {
                    [$starts, $anchored] = [$kept[$i], $kept[$i]];
                }
            } else {
                $order[] = $i;
                // Days bought while it waits go in ahead of it, and it starts that much later — unless the row says when.
                if ($queue !== [] && $item->type === OrderType::ExtraTime && $anchored === null) {
                    $starts += $hours;
                }
            }
            $placed += $hours;
        }
        if ($queue !== []) {
            $queues = $anchored !== null ? [...$queues, ['members' => $queue, 'begin' => $anchored]] : $queues;
            $order = [...$order, ...$queue];
        }

        $waiting = null;
        if ($waits !== null && $deadline !== null && isset($kept[max($queued ?: [-1])])) {
            // Still waiting: the renewals whose days fill the term from where the queue starts to the deadline, in turn.
            [$room, $members] = [$deadline - $waits, []];
            foreach (array_reverse($queued) as $i) {
                $hours = self::hoursOf($orders[$i]) * ServiceTerms::HOUR;
                if ($hours > $room) {
                    break;
                }
                [$room, $members] = [$room - $hours, [$i, ...$members]];
            }
            $queues = array_values(array_filter($queues, static fn(array $queue): bool => $queue['begin'] !== $waits && array_intersect($queue['members'], $members) === []));
            if ($members !== []) {
                $waiting = ['members' => $members, 'begin' => $waits];
                $order = [...array_values(array_diff($order, $members)), ...$members];
                $queues[] = $waiting;
            }
        }

        return ['order' => $order, 'queues' => $queues, 'waiting' => $waiting];
    }

    /**
     * The current term walked (walk()), in seconds: the days its orders delivered (since an order brought it back from its
     * end after it began, revivedAt(), only those since), each paid one a stretch in the order they run (running()), what
     * came free the term less them; that free time last — but a queue whose start the row keeps has the term before it
     * ahead of it: what that holds beyond what is placed before the queue is used before the queue's renewals.
     *
     * @param list<Order> $orders
     * @param array{left: int, whole: int, start: int|null} $term
     * @param array{order: list<int>, queues: list<array{members: list<int>, begin: int}>, waiting: array{members: list<int>, begin: int}|null} $layout
     * @param array<int, true> $known
     * @param array<int, numeric-string> $counted
     * @return array{share: array{int, int}, of: array<int, array{int, int}>, lost: bool}
     */
    private static function time(Subscription $subscription, array $orders, int $from, array $term, array $layout, array $known, array $counted): array
    {
        $back = self::revivedAt($subscription, $orders, $from);
        $parts = [];
        foreach ($layout['order'] as $i) {
            if ($i >= $from && in_array($orders[$i]->type, self::DAYS, true) && ($back === null || self::deliveredAt($orders[$i]) >= $back)) {
                $parts[$i] = self::hoursOf($orders[$i]) * ServiceTerms::HOUR;
            }
        }
        // Parts that add up to more than the term: it is as long as they are (a refunded reset-time renewal leaves the term
        // it gave back on the deadline alone).
        $whole = max($term['whole'], array_sum($parts));
        $paid = array_intersect_key($parts, $known);
        $free = $whole - array_sum($paid);

        // Where each queue the row places starts, by its first renewal paid for.
        $starts = [];
        foreach ($term['start'] !== null ? $layout['queues'] : [] as $queue) {
            $first = array_values(array_filter($queue['members'], static fn(int $i): bool => isset($paid[$i])))[0] ?? null;
            if ($first !== null) {
                $starts[$first] = $queue['begin'];
            }
        }
        [$stretches, $placed] = [[], $term['start'] ?? 0];
        foreach ($paid as $i => $part) {
            if (isset($starts[$i])) {
                $ahead = max(0, min($free, $starts[$i] - $placed));
                [$stretches[], $free, $placed] = [[null, $ahead], $free - $ahead, $placed + $ahead];
            }
            [$stretches[], $placed] = [[$i, $part], $placed + $part];
        }

        return self::walk($term['left'], $whole, [...$stretches, [null, $free]], $counted, lost: false);
    }

    /**
     * The current traffic count walked (walk()), in bytes: the traffic left — capped at what was queued once a queued
     * period's start has passed (as NextPeriodTask will cap it) — of its whole (the quota and `prior_used_bytes`, less what
     * it had used when an order brought it back from its end after it began: revivedAt(), and only the orders since are
     * parts), each paid order's traffic a stretch in the order they are used (running()), what came free the whole less
     * them, last — but while a renewal's traffic waits for the period in use to end (`next_period_bytes`), what the queued
     * period holds beyond the renewals queued and the extras bought meanwhile is the free traffic of that period, and the
     * rest of what came free went before it. Lost track (`lost`) when the parts add up to more than the whole, or — one of
     * them read off its plan — to less: how much came free is not known. Null for unlimited traffic.
     *
     * @param list<Order> $orders
     * @param array{order: list<int>, queues: list<array{members: list<int>, begin: int}>, waiting: array{members: list<int>, begin: int}|null} $layout
     * @param array<int, true> $known
     * @param array<int, numeric-string> $counted
     * @return array{share: array{int, int}, of: array<int, array{int, int}>, lost: bool}|null
     */
    private static function traffic(Subscription $subscription, array $orders, int $from, array $layout, array $known, array $counted): ?array
    {
        $limit = $subscription->traffic_limit_bytes;
        if ($limit <= 0) {
            return null;
        }
        $left = $subscription->remainingBytes() ?? 0;
        $endsAt = $subscription->period_ends_at;
        $cap = $subscription->next_period_bytes;
        if ($endsAt !== null && !$endsAt->isFuture() && $cap !== null) {
            $left = min($left, $cap);
        }
        $back = self::revivedAt($subscription, $orders, $from);
        [$parts, $guessed] = [[], false];
        foreach ($layout['order'] as $i) {
            $order = $orders[$i];
            if ($i >= $from && in_array($order->type, self::TRAFFIC, true) && ($back === null || self::deliveredAt($order) >= $back)) {
                $parts[$i] = self::bytesOf($order);
                $guessed = $guessed || self::offPlan($order);
            }
        }
        $whole = max(0, $limit + $subscription->prior_used_bytes - ($back !== null ? $subscription->counted_used_bytes : 0));
        $lost = array_sum($parts) > $whole || ($guessed && array_sum($parts) < $whole);
        $whole = max($whole, array_sum($parts));
        $paid = array_intersect_key($parts, $known);
        $free = $whole - array_sum($paid);

        $members = array_values(array_filter($layout['waiting']['members'] ?? [], static fn(int $i): bool => isset($paid[$i]) && $orders[$i]->reset_traffic !== true));
        if ($cap === null || $members === []) {
            return self::walk($left, $whole, [...self::stretches($paid), [null, $free]], $counted, $lost);
        }
        $queuedAt = self::deliveredAt($orders[$members[0]]);
        $meanwhile = array_filter($paid, static fn(int $i): bool => !in_array($i, $members, true) && $orders[$i]->type === OrderType::ExtraTraffic && self::deliveredAt($orders[$i]) >= $queuedAt, ARRAY_FILTER_USE_KEY);
        $ahead = array_diff_key($paid, $meanwhile, array_flip($members));
        $queue = array_intersect_key($paid, array_flip($members));
        $within = max(0, min($free, $cap - array_sum($meanwhile) - array_sum($queue)));

        return self::walk($left, $whole, [...self::stretches($ahead), [null, $free - $within], ...self::stretches($meanwhile), ...self::stretches($queue), [null, $within]], $counted, $lost);
    }

    /**
     * When an order brought the service back from its end (`counted_from`), if that was after the period beginning with
     * `$orders[$from]` began — a period begun since is the counted orders' alone —; null else.
     *
     * @param list<Order> $orders
     */
    private static function revivedAt(Subscription $subscription, array $orders, int $from): ?int
    {
        $back = $subscription->counted_from?->getTimestamp();

        return $back !== null && isset($orders[$from]) && self::deliveredAt($orders[$from]) < $back ? $back : null;
    }

    /**
     * Parts (by where their orders stand) as stretches of a walk, in their order.
     *
     * @param array<int, int> $parts
     * @return list<array{int, int}>
     */
    private static function stretches(array $parts): array
    {
        return array_map(null, array_keys($parts), array_values($parts));
    }

    /**
     * One measure walked: `$left` of a period whose whole is `$whole` kept by `$stretches` — each an order's part (where it
     * stands) or what came free (null), in the order they are used — from the last back, so what was used is taken from
     * the first. Each counted order's part comes back as [left, part]; the share is what is left of the counted parts —
     * or, with none, of the whole —; a measure that `$lost` track of what came free keeps none of the counted parts.
     *
     * @param list<array{int|null, int}> $stretches
     * @param array<int, numeric-string> $counted
     * @return array{share: array{int, int}, of: array<int, array{int, int}>, lost: bool}
     */
    private static function walk(int $left, int $whole, array $stretches, array $counted, bool $lost): array
    {
        $left = max(0, min($left, $whole));
        $rest = $lost ? 0 : $left;
        [$of, $bought] = [[], 0];
        foreach (array_reverse($stretches) as [$i, $part]) {
            $kept = min(max(0, $part), $rest);
            $rest -= $kept;
            if ($i !== null && isset($counted[$i])) {
                $of[$i] = [$kept, max(1, $part)];
                $bought += max(0, $part);
            }
        }
        ksort($of);

        return ['share' => $bought > 0 ? [array_sum(array_column($of, 0)), $bought] : [$left, max(1, $whole)], 'of' => $of, 'lost' => $lost];
    }

    /**
     * Extra devices' share left: of the period they last — from when they were bought (or the clock started, if later)
     * until the renewal queued behind it begins, else the deadline, and never past the days they were charged for
     * (`delivered_hours`: free days given since do not stretch it) — what is left; all of it while the term waits for the
     * first connection.
     *
     * @return array{int, int}
     */
    private static function devicesLeft(Subscription $subscription, Order $order): array
    {
        $bought = self::deliveredAt($order);
        $queued = $subscription->period_ends_at;
        $end = ($queued !== null && $bought < $queued->getTimestamp() ? $queued : $subscription->expires_at)?->getTimestamp();
        if ($end === null) {
            return [1, 1];
        }
        $start = max($bought, $subscription->starts_at?->getTimestamp() ?? 0);
        if ((int) $order->delivered_hours > 0) {
            $end = min($end, $start + (int) $order->delivered_hours * ServiceTerms::HOUR);
        }
        $left = $end - Carbon::now()->getTimestamp();
        $whole = $end - $start;

        return match (true) {
            $left <= 0 => [0, 1],
            $whole <= 0 => [1, 1],
            default => [min($left, $whole), $whole],
        };
    }

    /**
     * The traffic an order delivered its count: a purchase's or a renewal's package as it was delivered (its plan's now
     * for one delivered before that was kept: offPlan()), extra traffic's own.
     */
    private static function bytesOf(Order $order): int
    {
        return $order->type === OrderType::ExtraTraffic ? (int) $order->traffic_bytes : $order->delivered_bytes ?? $order->package()->bytes ?? 0;
    }

    /** Whether bytesOf() reads the order's traffic off its plan as it is now: a purchase's or renewal's not kept. */
    private static function offPlan(Order $order): bool
    {
        return $order->type !== OrderType::ExtraTraffic && $order->delivered_bytes === null && !$order->isBuilt();
    }

    /** The hours an order delivered its term: a purchase's or a renewal's package as delivered (bytesOf()), extra days. */
    private static function hoursOf(Order $order): int
    {
        return $order->type === OrderType::ExtraTime ? (int) $order->days * ServiceTerms::HOURS_A_DAY : $order->delivered_hours ?? $order->package()->hours ?? 0;
    }

    /**
     * The quote's fingerprint: of the orders counted — each with what it counts towards `paid` —, `paid`, the rule and the
     * fee, 10 of 0-9 and a-z (FINGERPRINT). Another order counted in place of one, the same orders counting otherwise, or
     * the shop's rule changed, gives another; usage read since does not.
     *
     * @param list<array{order: Order, amount: numeric-string, bytes_left: int, left: array{int, int}}> $rows
     */
    private static function fingerprint(array $rows, string $paid, RefundBasis $basis, int $fee): string
    {
        $text = implode(';', array_map(static fn(array $row): string => $row['order']->id . ':' . $row['amount'], $rows)) . "|{$paid}|{$basis->value}|{$fee}";

        return str_pad(base_convert(substr(hash('sha256', $text), 0, 12), 16, 36), 10, '0', STR_PAD_LEFT);
    }

    /**
     * The least of `$shares` (each [part, whole]); [0, 1] for none.
     *
     * @param list<array{int, int}> $shares
     * @return array{int, int}
     */
    private static function least(array $shares): array
    {
        $least = null;
        foreach ($shares as $share) {
            if ($least === null || bccomp(bcmul((string) $share[0], (string) $least[1], 0), bcmul((string) $least[0], (string) $share[1], 0), 0) < 0) {
                $least = $share;
            }
        }

        return $least ?? [0, 1];
    }

    /**
     * A share as the API shows it, 0 to 1 to four places.
     *
     * @param array{int, int} $share
     */
    private static function ratio(array $share): float
    {
        return round($share[0] / $share[1], 4);
    }
}

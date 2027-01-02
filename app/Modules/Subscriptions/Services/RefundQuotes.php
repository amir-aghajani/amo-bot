<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rewards\DTO\GiftsBack;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\Cashback;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Rewards\Services\GiftGiving;
use App\Modules\Rewards\Services\GiftRefunds;
use App\Modules\Subscriptions\DTO\RefundQuote;
use App\Modules\Subscriptions\Enums\RefundBasis;
use App\Modules\Subscriptions\Enums\RefundReason;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Services\WalletService;
use App\Support\Fingerprint;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * «بازگشت وجه»: what support's delete of a service gives back to its customer's wallet (SubscriptionActions::delete()),
 * worked out from the service's orders and what is left of it by the shop's rule (RefundSettings) — nothing saved until
 * give(). Which orders count, how each is worth what is left of what it delivered (walk(), in the order running() puts
 * them, free parts last) and why an amount is nothing (RefundReason): docs/Internals-Commerce.md, «Payments». A service
 * the wallet pays as it is used has no period to take a share of: nothing, whatever its creation fee was
 * (RefundReason::Metered).
 *
 * The days and traffic an order's gifts added («هدیه همراه خرید») came free: they lengthen the term and the count, are
 * used last as anything free, and are worth nothing; the wallet credit they gave, or are still to give, comes off what the
 * order was paid. A free service or a code an order came with stands — the quote says so (`gifts`) —: only a full refund of
 * the order takes it back (GiftRefunds). What else was not given yet never is (give()).
 */
final class RefundQuotes
{
    /**
     * The wallet line of a prorated refund: «بازگشت وجه سرویس amir_1 (از ۳۰۰٬۰۰۰ تومان پرداختی دوره فعلی)» — in full Toman
     * whatever price style the customer reads: it is kept, and shown as kept.
     */
    public const LINE = 'بازگشت وجه سرویس %s (از %s پرداختی دوره فعلی)';

    /** What a quote's fingerprint looks like: short enough for a bot button to carry. */
    public const FINGERPRINT = Fingerprint::PATTERN;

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
     * of any of them after this, PaymentActions::refund()), with what they were still to be given but wallet credit
     * (GiftGiving::settle()), and — in an agent's shop, unless the client stays on its panel (`$leftOnPanel`: it keeps
     * using that traffic) — give the agent's pool back the traffic left of what each counted order delivered, its gifts'
     * too (TrafficPool::giveBackLeft()), in the delete's transaction that removes the service
     * (ProvisioningService::delete()'s `$removed`).
     *
     * @param numeric-string $given
     */
    public function give(Subscription $subscription, RefundQuote $quote, string $given, ?string $reviewer = null, bool $leftOnPanel = false): void
    {
        $shop = $subscription->shop();
        CurrentBot::run($shop, function () use ($subscription, $shop, $quote, $given, $reviewer, $leftOnPanel): void {
            $this->wallet->credit($subscription->user, $given, sprintf(self::LINE, $subscription->remote_name, Money::format($quote->paid)), $reviewer);
            $shares = $quote->shares($given);
            foreach ($shares as $id => $share) {
                Order::query()->whereKey($id)->update(['refunded_amount' => $share]);
            }
            if ($quote->others !== []) {
                Order::query()->whereKey($quote->others)->whereNull('refunded_amount')->update(['refunded_amount' => Money::normalize(0)]);
            }
            GiftGiving::settle([...array_keys($shares), ...$quote->others]);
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

    /** The quote (quote(), held()): each counted order's share left by the shop's rule, added up exactly, less the fee. */
    private function work(Subscription $subscription, bool $lock): RefundQuote
    {
        return CurrentBot::run($subscription->shop(), function () use ($subscription, $lock): RefundQuote {
            if ($subscription->isMetered()) {
                return self::metered($subscription, $this->settings->basis(), $this->settings->feePercent());
            }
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
            $giftRows = self::giftRows($orders);
            $gifts = self::gifts($giftRows);
            $counted = array_filter(self::net($subscription, $orders, $gifts), static fn(int $i): bool => $i >= $from, ARRAY_FILTER_USE_KEY);
            $paid = array_reduce($counted, static fn(string $sum, string $amount): string => Money::add($sum, $amount), Money::normalize(0));
            $known = self::known($orders);
            $term = $subscription->hasTerm() ? self::term($subscription, $orders, $termFrom) : null;
            $layout = self::running($subscription, $orders, $termFrom, $term['start'] ?? null, $gifts);
            $time = $term !== null ? self::time($subscription, $orders, $termFrom, $term, $layout, $known, $counted) : null;
            $traffic = self::traffic($subscription, $orders, $trafficFrom, $layout, $known, $counted, $gifts);
            $giftBytes = $traffic === null ? [] : self::giftsLeft($orders, $trafficFrom, $layout['order'], $gifts, $traffic['free']);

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
                $rows[] = ['order' => $order, 'amount' => $amount, 'bytes_left' => ($trafficShare !== null ? $trafficShare[0] : 0) + ($giftBytes[$i] ?? 0), 'left' => [$part, $whole]];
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
                fingerprint: self::fingerprint($rows, $paid, $basis, $fee, $subscription->hasEnded()),
                reason: $reason,
                syncedAt: $subscription->last_synced_at,
                others: array_values(array_map(static fn(Order $order): int => $order->id, array_diff_key($orders, $counted))),
                // For whoever confirms the delete; the one it works out again under its locks shows nobody.
                gifts: $lock ? new GiftsBack() : GiftRefunds::left($giftRows->whereIn('order_id', array_map(static fn(array $row): int => $row['order']->id, $rows))),
            );
        });
    }

    /** The quote of a service the wallet pays as it is used: nothing counted, nothing paid for a period, nothing back. */
    private static function metered(Subscription $subscription, RefundBasis $basis, int $fee): RefundQuote
    {
        $nothing = Money::normalize(0);

        return new RefundQuote(
            paid: $nothing,
            trafficLeft: null,
            timeLeft: null,
            fraction: 0.0,
            feePercent: $fee,
            amount: $nothing,
            basis: $basis,
            orders: [],
            fingerprint: self::fingerprint([], $nothing, $basis, $fee),
            reason: RefundReason::Metered,
            syncedAt: $subscription->last_synced_at,
        );
    }

    /**
     * The service's orders that may have bought what it still has — delivered, nothing of them taken back —, in the order
     * they were delivered (by `fulfilled_at`, then id; one delivered before that was kept by when it was made). With
     * `$lock` those found are locked, by their ids and read afresh: a locking read that finds none would lock the gap.
     *
     * @return list<Order>
     */
    private static function standing(Subscription $subscription, bool $lock): array
    {
        $query = Order::query()
            ->where('subscription_id', $subscription->id)
            ->whereIn('type', array_map(static fn(OrderType $type): string => $type->value, self::TYPES))
            ->where('status', OrderStatus::Fulfilled->value)
            ->whereNull('taken_back_at');
        if ($lock) {
            $ids = (clone $query)->pluck('id')->all();
            if ($ids === []) {
                return [];
            }
            $query->whereKey($ids)->lockForUpdate();
        }
        $orders = $query->with('plan')->get()->all();
        usort($orders, static fn(Order $a, Order $b): int => [self::deliveredAt($a), $a->id] <=> [self::deliveredAt($b), $b->id]);

        return $orders;
    }

    /** Order::deliveredAt() as unix time; 0 when neither moment is known. */
    private static function deliveredAt(Order $order): int
    {
        return $order->deliveredAt()?->getTimestamp() ?? 0;
    }

    /**
     * A moment kept of the service or its orders (unix time) as its term now has it: later by the time the service stood
     * frozen since, which its dates moved on by. Moments kept are compared with one another as they are.
     */
    private static function onTerm(Subscription $subscription, int $moment): int
    {
        return $moment + $subscription->frozenSeconds(Carbon::createFromTimestamp($moment));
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
     * The gifts of the orders, given or still to be given; one read for them all.
     *
     * @param list<Order> $orders
     * @return Collection<int, OrderGift>
     */
    private static function giftRows(array $orders): Collection
    {
        $ids = array_map(static fn(Order $order): int => $order->id, array_filter($orders, static fn(Order $order): bool => $order->type === OrderType::Purchase || $order->type === OrderType::Renewal));

        return $ids === [] ? new Collection() : OrderGift::query()
            ->whereIn('order_id', array_values($ids))
            ->whereIn('status', [OrderGiftStatus::Due->value, OrderGiftStatus::Given->value])
            ->orderBy('id')
            ->get();
    }

    /**
     * What the gifts of each order gave, by order id: the hours and the bytes they added to its package, and the wallet
     * credit they gave or are still to give; an order with none of these left out.
     *
     * @param Collection<int, OrderGift> $rows
     * @return array<int, array{hours: int, bytes: int, wallet: numeric-string}>
     */
    private static function gifts(Collection $rows): array
    {
        $gifts = [];
        foreach ($rows->whereIn('kind', [GiftKind::Days, GiftKind::Traffic, GiftKind::Wallet]) as $row) {
            $gift = $gifts[$row->order_id] ?? ['hours' => 0, 'bytes' => 0, 'wallet' => Money::normalize(0)];
            match ($row->kind) {
                GiftKind::Days => $gift['hours'] += (int) $row->amount * ServiceTerms::HOURS_A_DAY,
                GiftKind::Traffic => $gift['bytes'] += (int) $row->bytes,
                default => $gift['wallet'] = Money::add($gift['wallet'], $row->amount ?? '0'),
            };
            $gifts[$row->order_id] = $gift;
        }

        return $gifts;
    }

    /**
     * The traffic left of what each order's gifts added to the current count, by where the order stands: of what is left
     * of all that came free (`$left`), the last order's in the order they are used first.
     *
     * @param list<Order> $orders
     * @param list<int> $order
     * @param array<int, array{hours: int, bytes: int, wallet: numeric-string}> $gifts
     * @return array<int, int>
     */
    private static function giftsLeft(array $orders, int $from, array $order, array $gifts, int $left): array
    {
        $kept = [];
        foreach (array_reverse($order) as $i) {
            $bytes = $i >= $from ? min($left, $gifts[$orders[$i]->id]['bytes'] ?? 0) : 0;
            if ($bytes > 0) {
                [$kept[$i], $left] = [$bytes, $left - $bytes];
            }
        }

        return $kept;
    }

    /**
     * The orders of `$orders` that may count (the class's rules), by where they stand among them, each with what it was
     * paid less the cashback it earned and kept and the wallet credit its gifts gave: its amount — or less, paid in
     * another currency worth less at the rate its payment kept (Payment::worth()).
     *
     * @param list<Order> $orders
     * @param array<int, array{hours: int, bytes: int, wallet: numeric-string}> $gifts
     * @return array<int, numeric-string>
     */
    private static function net(Subscription $subscription, array $orders, array $gifts): array
    {
        $ids = array_map(static fn(Order $order): int => $order->id, $orders);
        $cashback = Cashback::query()
            ->whereIn('order_id', $ids)
            ->whereNull('reversed_at')
            ->pluck('amount', 'order_id');
        $worth = self::worth($ids);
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
            $paid = $worth[$order->id] ?? null;
            $paid = $paid !== null && Money::compare($paid, $order->amount) < 0 ? $paid : $order->amount;
            $amount = Money::atLeastZero(Money::subtract(Money::subtract($paid, (string) ($cashback[$order->id] ?? '0')), $gifts[$order->id]['wallet'] ?? '0'));
            if (Money::isPositive($amount)) {
                $net[$i] = $amount;
            }
        }

        return $net;
    }

    /**
     * What the payment that paid each of the orders was worth (Payment::worth()), by order id — for those a payment paid
     * that did not go to the wallet; one read for them all.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private static function worth(array $ids): array
    {
        $worth = [];
        foreach (Payment::query()->whereIn('order_id', $ids)->where('status', PaymentStatus::Paid->value)->orderBy('id')->get() as $payment) {
            if (!$payment->wentToWallet()) {
                $worth[$payment->order_id] ??= $payment->worth();
            }
        }

        return $worth;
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
            $term -= min($term, max(0, self::onTerm($subscription, $back) - ($deadline - $term)));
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
     * `ip_limit_reset_at` for the one that began last (ServiceTerms::periodOver()). A package's gift days (`$gifts`) stand
     * with it.
     *
     * @param list<Order> $orders
     * @param array<int, array{hours: int, bytes: int, wallet: numeric-string}> $gifts
     * @return array{order: list<int>, queues: list<array{members: list<int>, begin: int}>, waiting: array{members: list<int>, begin: int}|null}
     */
    private static function running(Subscription $subscription, array $orders, int $termFrom, ?int $start, array $gifts): array
    {
        $queued = array_keys(array_filter($orders, static fn(Order $order, int $i): bool => $i >= $termFrom && $order->type === OrderType::Renewal && $order->ip_limit_queued, ARRAY_FILTER_USE_BOTH));
        $deadline = $subscription->expires_at?->getTimestamp();
        $waits = $subscription->period_ends_at?->getTimestamp();
        $began = $subscription->ip_limit_reset_at?->getTimestamp();
        $beginning = $began === null ? null : self::onTerm($subscription, $began);
        // The renewals whose queue starts where the row says: the last one that waits, and the last delivered before the
        // queue that began last.
        $kept = [];
        if ($start !== null && $deadline !== null && $queued !== []) {
            $before = $beginning !== null && $beginning >= $start && $beginning <= Carbon::now()->getTimestamp()
                ? array_filter($queued, static fn(int $i): bool => self::deliveredAt($orders[$i]) < $began) : [];
            if ($before !== []) {
                $kept[max($before)] = $beginning;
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
            if ($queue !== [] && self::onTerm($subscription, self::deliveredAt($item)) >= $starts) {
                $queues = $anchored !== null ? [...$queues, ['members' => $queue, 'begin' => $anchored]] : $queues;
                [$order, $queue, $anchored] = [[...$order, ...$queue], [], null];
            }
            $hours = in_array($item->type, self::DAYS, true) ? (self::hoursOf($item) + ($gifts[$item->id]['hours'] ?? 0)) * ServiceTerms::HOUR : 0;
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
        if ($waits !== null && $deadline !== null && $queued !== [] && isset($kept[max($queued)])) {
            // Still waiting: the renewals whose days fill the term from where the queue starts to the deadline, in turn.
            [$room, $members] = [$deadline - $waits, []];
            foreach (array_reverse($queued) as $i) {
                $hours = (self::hoursOf($orders[$i]) + ($gifts[$orders[$i]->id]['hours'] ?? 0)) * ServiceTerms::HOUR;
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
     * @return array{share: array{int, int}, of: array<int, array{int, int}>, free: int, lost: bool}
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
     * parts), each paid order's traffic a stretch in the order they are used (running()), what came free — gifts, support's
     * — the whole less them, last — but while a renewal's traffic waits for the period in use to end (`next_period_bytes`), what the queued
     * period holds beyond the renewals queued and the extras bought meanwhile is the free traffic of that period, and the
     * rest of what came free went before it. Lost track (`lost`) when the parts add up to more than the whole, or — one of
     * them read off its plan — to less, their gifts' traffic with them: how much came free is not known. Null for unlimited
     * traffic.
     *
     * @param list<Order> $orders
     * @param array{order: list<int>, queues: list<array{members: list<int>, begin: int}>, waiting: array{members: list<int>, begin: int}|null} $layout
     * @param array<int, true> $known
     * @param array<int, numeric-string> $counted
     * @param array<int, array{hours: int, bytes: int, wallet: numeric-string}> $gifts
     * @return array{share: array{int, int}, of: array<int, array{int, int}>, free: int, lost: bool}|null
     */
    private static function traffic(Subscription $subscription, array $orders, int $from, array $layout, array $known, array $counted, array $gifts): ?array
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
        [$parts, $added, $guessed] = [[], 0, false];
        foreach ($layout['order'] as $i) {
            $order = $orders[$i];
            if ($i >= $from && in_array($order->type, self::TRAFFIC, true) && ($back === null || self::deliveredAt($order) >= $back)) {
                $parts[$i] = self::bytesOf($order);
                $added += $gifts[$order->id]['bytes'] ?? 0;
                $guessed = $guessed || self::offPlan($order);
            }
        }
        $whole = max(0, $limit + $subscription->prior_used_bytes - ($back !== null ? $subscription->counted_used_bytes : 0));
        $lost = array_sum($parts) > $whole || ($guessed && array_sum($parts) + $added < $whole);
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
     * the first. Each counted order's part comes back as [left, part], and what is left of all that came free as `free`;
     * the share is what is left of the counted parts — or, with none, of the whole —; a measure that `$lost` track of what
     * came free keeps none of the counted parts.
     *
     * @param list<array{int|null, int}> $stretches
     * @param array<int, numeric-string> $counted
     * @return array{share: array{int, int}, of: array<int, array{int, int}>, free: int, lost: bool}
     */
    private static function walk(int $left, int $whole, array $stretches, array $counted, bool $lost): array
    {
        $left = max(0, min($left, $whole));
        $rest = $lost ? 0 : $left;
        [$of, $bought, $free] = [[], 0, 0];
        foreach (array_reverse($stretches) as [$i, $part]) {
            $kept = min(max(0, $part), $rest);
            $rest -= $kept;
            $free += $i === null ? $kept : 0;
            if ($i !== null && isset($counted[$i])) {
                $of[$i] = [$kept, max(1, $part)];
                $bought += max(0, $part);
            }
        }
        ksort($of);

        return ['share' => $bought > 0 ? [array_sum(array_column($of, 0)), $bought] : [$left, max(1, $whole)], 'of' => $of, 'free' => $free, 'lost' => $lost];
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
        $bought = self::onTerm($subscription, self::deliveredAt($order));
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
     * fee, and whether the service has ended (FINGERPRINT). Another order counted in place of one, the same orders counting
     * otherwise, the shop's rule changed, or a service over that runs again, gives another; usage read since does not.
     *
     * @param list<array{order: Order, amount: numeric-string, bytes_left: int, left: array{int, int}}> $rows
     */
    private static function fingerprint(array $rows, string $paid, RefundBasis $basis, int $fee, bool $ended = false): string
    {
        return Fingerprint::of(implode(';', array_map(static fn(array $row): string => $row['order']->id . ':' . $row['amount'], $rows)) . "|{$paid}|{$basis->value}|{$fee}" . ($ended ? '|ended' : ''));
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

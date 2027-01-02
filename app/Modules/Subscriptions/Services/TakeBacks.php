<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Bots\CurrentBot;
use App\Modules\Catalog\DTO\Package;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Exceptions\TermTooLongException;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * What an order gave a service, taken off it again: by its refund (undone()), or by a newer renewal that replaces it
 * (renewed(), dropped()) — and what each hands on to the orders delivered after it, so a service's orders refunded in any
 * order leave it where it was. Worked out from the rows alone, no panel asked and, but for handOn(), nothing saved:
 * ProvisioningService sends the terms and records them.
 */
final class TakeBacks
{
    public function __construct(private readonly ProviderRegistry $providers) {}

    /**
     * A renewal of `$subscription` by `$package` and `$method` (ServiceTerms::renewal()) once the renewals ahead of it
     * (`$ahead`, CustomerRenewal::ahead(), latest last) are taken off it (dropped()): what the delivery (ProvisioningService::renew()) and its
     * checkout's preview (CustomerRenewal::preview()) both work out, nothing asked, nothing saved. So the renewal goes on
     * from the period in use as the drops leave it — its deadline the queued period's end, its quota without their
     * traffic (a service that used that traffic is out of it: the renewal treats it as one that ran out). The renewal's
     * terms, then what dropped() gives.
     *
     * @param Collection<int, Order> $ahead
     * @return array{ServiceTerms, Subscription, array<string, mixed>, list<Order>, array<int, int>}
     * @throws TermTooLongException when the renewal would end the service past the last day the shop keeps
     */
    public static function renewed(Subscription $subscription, Collection $ahead, Package $package, bool $carryTraffic, RenewalMethod $method): array
    {
        [$row, $own, $handed, $unused] = self::dropped($subscription, $ahead);

        return [ServiceTerms::renewal($row, $package, $carryTraffic, $method, CustomerExtras::devicesBought($row, array_values($ahead->modelKeys()))), $row, $own, $handed, $unused];
    }

    /**
     * The renewals ahead (`$ahead`, latest last) taken off `$subscription` — each as its refund takes it back (undone()),
     * the latest first, the row each leaves the next one's, none handing anything on to another this change takes off —,
     * nothing saved: the row as they leave it (a copy, its id kept: the orders and the devices bought are read by it);
     * what they change on it besides their terms (undone()'s plan and `prior_used_bytes`); the orders still standing they
     * hand something on to (unsaved); and, by order, what each gives back to an agent's pool — the traffic it drew
     * (TrafficPool::bytesFor()) less what the customer used of it: what the quota it leaves runs over by, beyond what the
     * row ran over by before it. `$standing` is the service's renewals and extra time delivered and standing, in the order
     * they were delivered, when the caller read them already (RenewalReplaces::standing()): the orders after each are
     * found among them rather than read.
     *
     * @param Collection<int, Order> $ahead
     * @param Collection<int, Order>|null $standing
     * @return array{Subscription, array<string, mixed>, list<Order>, array<int, int>}
     */
    public static function dropped(Subscription $subscription, Collection $ahead, ?Collection $standing = null): array
    {
        [$row, $own, $handed, $dropped, $unused] = [$subscription, [], [], [], []];
        foreach ($ahead->reverse() as $order) {
            $later = self::later($order, $row, $dropped, $standing)->map(static fn(Order $after): Order => $handed[$after->id] ?? $after);
            [$terms, $changes] = self::undone($order, $row, $later);
            $left = $terms->onto($row)->forceFill($changes);
            $unused[$order->id] = max(0, TrafficPool::bytesFor($order) - max(0, self::over($left) - self::over($row)));
            [$row, $own] = [$left, array_replace($own, $changes)];
            foreach ($later as $after) {
                if ($after->isDirty()) {
                    $handed[$after->id] = $after;
                }
            }
            $dropped[] = $order->id;
        }

        return [$row, $own, array_values($handed), $unused];
    }

    /**
     * What a renewal's delivery gives back to an agent's pool of the renewals ahead it replaces (dropped()) — there for
     * its own traffic to be drawn from (OrderService). Nothing on a panel that sells packages. `$ahead` is the renewals
     * ahead (CustomerRenewal::ahead()) when the caller read them already: none gives nothing back — and `$standing` the
     * service's orders standing read with them.
     *
     * @param Collection<int, Order>|null $ahead
     * @param Collection<int, Order>|null $standing
     */
    public function freed(Subscription $subscription, ?Collection $ahead = null, ?Collection $standing = null): int
    {
        if ($this->providers->sellsPackages($subscription->server)) {
            return 0;
        }
        $ahead ??= CustomerRenewal::ahead($subscription);

        return $ahead->isEmpty() ? 0 : array_sum(self::dropped($subscription, $ahead, $standing)[3]);
    }

    /** The plan a renewal on `$planId` takes the service off (`plan_was`); null when it had none, or keeps its own. */
    public static function planReplaced(Subscription $row, ?int $planId): ?int
    {
        return $row->plan_id !== null && $planId !== null && (int) $row->plan_id !== $planId ? (int) $row->plan_id : null;
    }

    /**
     * What a refund of `$order` takes back from the service as its row has it now — the terms, and the plan (`$own`) —,
     * with what it hands on written onto `$later` (the renewals delivered after it and still standing, and the extra
     * days after it that started a new term, in that order; unsaved):
     * - a renewal's term and traffic as delivered (`given_hours`, `given_bytes`: less than nothing for a reset that
     *   replaced more than it gave, given back; its plan's as it is now for one delivered before they were kept), an
     *   extra's days (`given_hours` once they started a new term), traffic or devices;
     * - but nothing of a part a later order started afresh — the term (`reset_term`: a renewal's, or extra days for a
     *   service whose time ran out), the traffic count (`reset_traffic`), the device limit (`reset_ip_limit`, or the
     *   next period begun: ServiceTerms::devicesGone()) —: that part is handed on to the first such order, added to what
     *   it gave (devices: taken off the limit it replaced, while that counted them), so its own refund takes it with its
     *   own;
     * - what only the last renewal standing undoes goes back once none delivered after it stands, and is handed on to
     *   the next one until then, in place of what that one would undo of it: the plan, a term or a quota it gave a
     *   service that had none (`gave_plan`, `gave_term`, `gave_quota`: no plan again, never ending, unlimited); the
     *   plan it replaced (`plan_was`, a renewal onto another plan: back while it still exists, the plan still the one
     *   it gave); the term or the quota a package without one replaced (`term_was`, `expires_was`, `quota_was`: back
     *   whole, less what was handed on to it, the extras delivered after it and still standing on top — extrasAfter(),
     *   their refunds take them later —; handed on, with what was handed on to it less the extras between the two); and
     *   the device limit it set at once (limitPutBack(), with the moment the limit had last gone back to a package's),
     *   which the next one set at once replaced (its `ip_limit_was`, `ip_limit_reset_was`) — and, set at once, only
     *   while no period queued since began; one it queued behind the period in use goes back while no other was queued
     *   after it, else the one after replaces what it did.
     *
     * @param Collection<int, Order> $later
     * @return array{ServiceTerms, array<string, mixed>}
     */
    public static function undone(Order $order, Subscription $subscription, Collection $later): array
    {
        $renewal = $order->type === OrderType::Renewal;
        $hours = $renewal ? $order->renewedHours() : $order->given_hours ?? (int) $order->days * ServiceTerms::HOURS_A_DAY;
        $bytes = $renewal ? $order->renewedBytes() : $order->given_bytes ?? (int) $order->traffic_bytes;
        $devices = $renewal ? 0 : (int) $order->devices;
        $renewals = $later->filter(static fn(Order $after): bool => $after->type === OrderType::Renewal)->values();
        $next = $renewal ? $renewals->first() : null;
        $last = $renewal && $next === null;
        // A term or a quota it ended goes back whole (or to the next renewal), never to an order that restarted it.
        $keepsTerm = $order->term_was !== null;
        $keepsQuota = $order->quota_was !== null;
        $term = $keepsTerm ? null : $later->first(static fn(Order $after): bool => $after->reset_term);
        $traffic = $keepsQuota ? null : $later->first(static fn(Order $after): bool => $after->reset_traffic);
        $term?->forceFill(['given_hours' => (int) $term->given_hours + $hours]);
        // What the count it ended had used goes with its traffic: to the next reset, or back on the row with the count.
        $traffic?->forceFill(['given_bytes' => (int) $traffic->given_bytes + $bytes] + ($order->used_before_bytes !== null ? ['used_before_bytes' => (int) $traffic->used_before_bytes + $order->used_before_bytes] : []));

        if ($next !== null) {
            $between = $keepsTerm || $keepsQuota ? self::extrasAfter($order, $subscription, until: $next) : [0, 0];
            $next->forceFill(['gave_plan' => $next->gave_plan || $order->gave_plan] + match (true) {
                $order->gave_plan => ['plan_was' => null],
                $order->plan_was !== null => ['plan_was' => $order->plan_was],
                default => [],
            } + match (true) {
                $order->gave_term => ['gave_term' => true, 'term_was' => null, 'expires_was' => null],
                $keepsTerm => ['gave_term' => false, 'term_was' => $order->term_was, 'expires_was' => self::endedAt($order, $subscription)?->subSeconds(self::frozenSince($next, $subscription)), 'reset_term' => true, 'given_hours' => $hours - $between[0]],
                default => [],
            } + match (true) {
                $order->gave_quota => ['gave_quota' => true, 'quota_was' => null],
                $keepsQuota => ['gave_quota' => false, 'quota_was' => $order->quota_was, 'reset_traffic' => true, 'given_bytes' => $bytes - $between[1]],
                default => [],
            });
        }
        $row = $subscription;
        [$extraHours, $extraBytes] = [0, 0];
        if ($last && ($keepsTerm || $keepsQuota)) {
            [$extraHours, $extraBytes] = self::extrasAfter($order, $subscription);
            $row = $subscription->asOfNow()->forceFill(
                ($keepsTerm ? ['expires_at' => self::endedAt($order, $subscription), 'duration_hours' => $order->term_was] : [])
                + ($keepsQuota ? ['traffic_limit_bytes' => $subscription->usedBytes() + (int) $order->quota_was] : []),
            );
        }
        $takenHours = match (true) {
            $keepsTerm => $last ? $hours - $extraHours : 0,
            $term !== null => 0,
            default => $hours,
        };
        $takenBytes = match (true) {
            $keepsQuota => $last ? $bytes - $extraBytes : 0,
            $traffic !== null => 0,
            default => $bytes,
        };
        $terms = ServiceTerms::takeBack($row, $takenHours, $takenBytes, $renewal, $devices, $order->fulfilled_at, noTerm: $last && $order->gave_term, noQuota: $last && $order->gave_quota);

        if ($devices > 0 && ServiceTerms::devicesGone($subscription, $order->fulfilled_at)) {
            // Gone with the limit a later renewal put back at once: off the limit it replaced, which counted them.
            $reset = $renewals->first(static fn(Order $after): bool => $after->reset_ip_limit && ($after->ip_limit_reset_was === null || $after->ip_limit_reset_was->lte($order->fulfilled_at)));
            if ($reset?->ip_limit_was !== null) {
                $reset->forceFill(['ip_limit_was' => ServiceTerms::lessDevices($reset->ip_limit_was, $devices)]);
            }
        }
        if ($renewal && $order->given_ip_limit !== null) {
            $terms = self::limitBack($order, $subscription, $renewals, $terms);
        }

        // The renewal that gave the service its plan: refunded, it has none again; one onto another plan: the plan before.
        $own = match (true) {
            !$last || $subscription->plan_id === null || (int) $subscription->plan_id !== (int) $order->plan_id => [],
            $order->gave_plan => ['plan_id' => null, 'auto_renew' => false],
            $order->plan_was !== null && self::planStillThere($order) => ['plan_id' => $order->plan_was],
            default => [],
        };
        // A reset's count back: what it had used before the reset counts again (RefundQuotes reads the count's whole).
        if ($order->reset_traffic && $order->used_before_bytes !== null && $traffic === null && !$keepsQuota) {
            $own['prior_used_bytes'] = $subscription->prior_used_bytes + $order->used_before_bytes;
        }

        return [$terms, $own];
    }

    /**
     * Whether the plan a renewal onto another replaced (`plan_was`) still exists, in any shop: as read with the order
     * (CustomerRenewal::ahead() reads it with a page of renewals ahead), else asked.
     */
    private static function planStillThere(Order $order): bool
    {
        return $order->relationLoaded('planWas') ? $order->planWas !== null : Plan::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($order->plan_was)->exists();
    }

    /**
     * `$terms` with the device limit the refunded renewal `$order` gave put back, or handed on to the renewal after it
     * that replaced it (undone()).
     *
     * @param Collection<int, Order> $later
     */
    private static function limitBack(Order $order, Subscription $subscription, Collection $later, ServiceTerms $terms): ServiceTerms
    {
        $given = (int) $order->given_ip_limit;
        if ($order->ip_limit_queued) {
            $after = $later->first(static fn(Order $after): bool => $after->given_ip_limit !== null);
            if ($after === null) {
                return $terms->limitPutBack($given, $order->ip_limit_was, queued: true);
            }
            if ($after->ip_limit_queued && $after->ip_limit_was === $given) {
                $after->forceFill(['ip_limit_was' => $order->ip_limit_was]);
            }

            return $terms;
        }

        $after = $later->first(static fn(Order $after): bool => $after->given_ip_limit !== null && !$after->ip_limit_queued);
        if ($after === null) {
            // Still the service's while no period queued since began (its limit put back to a package's then).
            $since = $subscription->ip_limit_reset_at;

            return $since === null || $since->lte($order->fulfilled_at) ? $terms->limitPutBack($given, $order->ip_limit_was, queued: false, reset: $order->reset_ip_limit, resetWas: $order->ip_limit_reset_was) : $terms;
        }
        // The next set at once replaced it — unless a period that began between them had replaced it first.
        if ($after->ip_limit_was !== null && $order->ip_limit_was !== null && ($after->ip_limit_reset_was === null || $after->ip_limit_reset_was->lte($order->fulfilled_at))) {
            $after->forceFill([
                'ip_limit_was' => ServiceTerms::limitUndone($after->ip_limit_was, $given, $order->ip_limit_was),
                'ip_limit_reset_was' => $order->ip_limit_reset_was,
                'reset_ip_limit' => $after->reset_ip_limit || $order->reset_ip_limit,
            ]);
        }

        return $terms;
    }

    /**
     * The renewals delivered after `$order` and still standing, and the extra days after it that started a new term
     * (ServiceTerms::extra()), in the order they were delivered — but those of `$without`, taken off by the same change
     * (renewed()): what a take-back of it hands on to (undone()). Found among `$standing` — the service's renewals and
     * extra time delivered and standing, in the order they were delivered, read already (dropped()) — as the query would
     * find them, each a copy, for what it is handed to stay off the order read; else read.
     *
     * @param list<int> $without
     * @param Collection<int, Order>|null $standing
     * @return Collection<int, Order>
     */
    public static function later(Order $order, Subscription $subscription, array $without = [], ?Collection $standing = null): Collection
    {
        $after = $standing === null
            ? self::standingAfter($order, $subscription, [OrderType::Renewal, OrderType::ExtraTime])->whereKeyNot($without)->get()
            : $standing->filter(static fn(Order $after): bool => !in_array($after->id, $without, true) && self::deliveredAfter($after, $order))
                ->map(static fn(Order $after): Order => clone $after);

        return $after->filter(static fn(Order $after): bool => $after->type === OrderType::Renewal || $after->reset_term)->values();
    }

    /**
     * The deadline of the term the renewal ended (`expires_was`) as it would stand now: later by the time the service
     * stood frozen since.
     */
    private static function endedAt(Order $order, Subscription $subscription): ?Carbon
    {
        return $order->expires_was?->copy()->addSeconds(self::frozenSince($order, $subscription));
    }

    /** How long, in seconds, the service stood frozen since it had the order. */
    private static function frozenSince(Order $order, Subscription $subscription): int
    {
        return $order->fulfilled_at === null ? 0 : $subscription->frozenSeconds($order->fulfilled_at);
    }

    /**
     * Whether `$after` was delivered after `$order`, as standingAfter() asks it: later, or at the same moment with a higher
     * number — never either without the moment it was delivered.
     */
    private static function deliveredAfter(Order $after, Order $order): bool
    {
        $at = $after->fulfilled_at;
        $than = $order->fulfilled_at;

        return $at !== null && $than !== null && ($at->greaterThan($than) || ($at->equalTo($than) && $after->id > $order->id));
    }

    /**
     * The service's orders of `$types` that stand delivered (not taken back) after `$order` — and before `$until`, when
     * given —, in the order they were delivered (by `fulfilled_at`, then id).
     *
     * @param list<OrderType> $types
     * @return Builder<Order>
     */
    private static function standingAfter(Order $order, Subscription $subscription, array $types, ?Order $until = null): Builder
    {
        $query = Order::query()
            ->where('subscription_id', $subscription->id)
            ->whereIn('type', array_map(static fn(OrderType $type): string => $type->value, $types))
            ->where('status', OrderStatus::Fulfilled->value)
            ->whereNull('taken_back_at')
            ->where(static fn(Builder $later) => $later
                ->where('fulfilled_at', '>', $order->fulfilled_at)
                ->orWhere(static fn(Builder $tie) => $tie->where('fulfilled_at', $order->fulfilled_at)->where('id', '>', $order->id)));
        if ($until !== null) {
            $query->where(static fn(Builder $earlier) => $earlier
                ->where('fulfilled_at', '<', $until->fulfilled_at)
                ->orWhere(static fn(Builder $tie) => $tie->where('fulfilled_at', $until->fulfilled_at)->where('id', '<', $until->id)));
        }

        return $query->orderBy('fulfilled_at')->orderBy('id');
    }

    /**
     * The hours and bytes the extra days and traffic delivered after `$order` (and before `$until`) and still standing
     * gave, as their refunds take them back: a term or a quota put back whole as it was before `$order` keeps them on top,
     * so each of those refunds still finds its own.
     *
     * @return array{int, int}
     */
    private static function extrasAfter(Order $order, Subscription $subscription, ?Order $until = null): array
    {
        $extras = self::standingAfter($order, $subscription, [OrderType::ExtraTime, OrderType::ExtraTraffic], $until)->get();

        return [
            (int) $extras->sum(static fn(Order $extra): int => $extra->type === OrderType::ExtraTime ? $extra->given_hours ?? (int) $extra->days * ServiceTerms::HOURS_A_DAY : 0),
            (int) $extras->sum(static fn(Order $extra): int => $extra->type === OrderType::ExtraTraffic ? (int) $extra->traffic_bytes : 0),
        ];
    }

    /**
     * What a take-back handed on to each of `$orders` (undone(); unsaved), by order id: the columns as the database keeps
     * them. An order handed nothing is left out.
     *
     * @param iterable<Order> $orders
     * @return array<int, array<string, mixed>>
     */
    public static function handed(iterable $orders): array
    {
        $handed = [];
        foreach ($orders as $order) {
            if ($order->isDirty()) {
                $handed[$order->id] = $order->getDirty();
            }
        }

        return $handed;
    }

    /**
     * Write what handed() says onto each order.
     *
     * @param array<int, array<string, mixed>> $handed
     */
    public static function handOn(array $handed): void
    {
        foreach ($handed as $id => $values) {
            Order::query()->find($id)?->forceFill($values)->save();
        }
    }

    /** What the service's traffic runs over its quota by: used beyond it (0 for unlimited traffic, or within it). */
    private static function over(Subscription $row): int
    {
        return $row->traffic_limit_bytes > 0 ? max(0, $row->usedBytes() - $row->traffic_limit_bytes) : 0;
    }
}

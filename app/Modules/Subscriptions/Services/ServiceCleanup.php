<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * The removal of the shop's services that are done with, by its two rules: its ended services' (ExpiredServicesSettings
 * — so many hours after one ended, off by default) and its free tests' (TestAccountSettings — so many hours after a test
 * ended, so many days after one never connected was made, the time it stood frozen apart). The hours count from when a
 * service ended (`ended_at`, or a deadline passed before a sync said so). A service switched off by support is never
 * removed, nor one about which an order is open (Order::OPEN — a renewal waiting for its receipt, a delivery support must
 * retry), nor a «پرداخت به ازای مصرف» one for having ended — it has no end; its own rule is Metering's
 * (`delete_after_days`) — but once gone from its panel, for as long as it would be taken back at least
 * (ProvisioningService::backUntil()). An ended service its customer cannot renew — its server's renewals closed, its
 * services frozen — stays, and its hours count from when that was over at the earliest (`renewals_opened_at`); a free
 * test, which nobody renews, goes at its time.
 *
 * removesAt() says when a service goes, for every screen; due() lists the current shop's whose time came, and
 * stillDue() judges one again as its panel has it now (Tasks\CleanupServicesTask, through ProvisioningService::deleteIf()).
 */
final class ServiceCleanup
{
    /** The most of each rule's services one run takes up in a shop: the rest wait for the next. */
    private const BATCH = 100;

    public function __construct(
        private readonly ExpiredServicesSettings $expired,
        private readonly TestAccountSettings $tests,
    ) {}

    /**
     * When the shop removes the service by itself, by its rules now; null when it does not (it runs, no rule applies, or
     * its row has no time to count from: written outside AmoBot).
     */
    public function removesAt(Subscription $subscription): ?Carbon
    {
        $now = Carbon::now();
        if ($subscription->is_test) {
            if (!$this->tests->cleansUp()) {
                return null;
            }
            $ended = self::endedAt($subscription, $now);
            if ($ended !== null) {
                return $ended->copy()->addHours($this->tests->cleanupHours());
            }
            $days = $this->tests->unusedDays();
            $made = $days > 0 && $subscription->isActive() && $subscription->awaitsFirstUse() ? $subscription->created_at : null;

            return $made?->copy()->addDays($days)->addSeconds($subscription->frozenSeconds($made));
        }

        if ($subscription->metered && $subscription->status !== SubscriptionStatus::Deleted) {
            return null;
        }

        if (!$subscription->server->renews()) {
            return null;
        }
        $ended = $this->expired->enabled() ? self::endedAt($subscription, $now) : null;
        $at = $ended?->copy()->max($subscription->server->renewals_opened_at ?? $ended)->addHours($this->expired->hours());

        return $at?->max(ProvisioningService::backUntil($subscription) ?? $at);
    }

    /** The sooner of two rules' dates (removesAt(), Metering's MeteringSettings::removesAt()): when the service goes; null for neither. */
    public static function sooner(?Carbon $one, ?Carbon $other): ?Carbon
    {
        return $one === null || $other === null ? $one ?? $other : $one->min($other);
    }

    /**
     * The current shop's services whose time to go came at `$now`, by its rules: the ended tests and ended services past
     * their hours — but one that cannot be renewed (notRenewing()) —, and the tests never connected past their days —
     * none with an open order. At most BATCH of each.
     *
     * @return Collection<int, Subscription>
     */
    public function due(Carbon $now): Collection
    {
        $due = new Collection();
        if ($this->tests->cleansUp()) {
            $due = $due->merge(self::ended(Subscription::query()->where('is_test', true), $now, $this->tests->cleanupHours())->get());
            $days = $this->tests->unusedDays();
            if ($days > 0) {
                // The days one stood frozen are its row's to tell (removesAt()): one of a batch still to come holds up no
                // other.
                $unused = Subscription::active()->where('is_test', true)->whereNull('expires_at')->where('duration_hours', '>', 0)->where('created_at', '<=', $now->copy()->subDays($days));
                $due = $due->merge(self::inTurn($unused)->lazy(self::BATCH)->filter(fn(Subscription $test): bool => $this->removesAt($test)?->lte($now) === true)->take(self::BATCH));
            }
        }
        if ($this->expired->enabled()) {
            // A metered one only once gone from its panel, for good (removesAt()).
            $services = Subscription::query()->where('is_test', false)
                ->where(static fn(Builder $kept) => $kept->where('metered', false)->orWhere(static fn(Builder $gone) => $gone->where('status', SubscriptionStatus::Deleted->value)
                    ->where(static fn(Builder $read) => $read->whereNull('last_synced_at')->orWhere('last_synced_at', '<=', $now->copy()->subSeconds(ProvisioningService::BACK_WITHIN_SECONDS)))));
            $due = $due->merge(self::ended($services, $now, $this->expired->hours())->whereNotIn('server_id', self::notRenewing($now->copy()->subHours($this->expired->hours()))->select('id'))->get());
        }

        return $due->load('server');
    }

    /** Whether the service's time to go has come at `$now` as it is now (read afresh from its panel), with no order open. */
    public function stillDue(Subscription $subscription, Carbon $now): bool
    {
        $at = $this->removesAt($subscription);

        return $at !== null && $at->lte($now) && !self::openOrders()->where('subscription_id', $subscription->id)->exists();
    }

    /**
     * The servers whose ended services cannot be renewed, or could not until after `$since`.
     *
     * @return Builder<Server>
     */
    private static function notRenewing(Carbon $since): Builder
    {
        return Server::query()->where(static fn(Builder $closed) => $closed->whereNotNull('renewals_closed_at')->orWhereNotNull('frozen_at')->orWhere('renewals_opened_at', '>', $since));
    }

    /**
     * A batch() of the services over at `$now` for `$hours` at least, by endedAt() asked of the database.
     *
     * @param Builder<Subscription> $services
     * @return Builder<Subscription>
     */
    private static function ended(Builder $services, Carbon $now, int $hours): Builder
    {
        return self::batch(Subscription::over($services, $now)
            ->whereRaw('COALESCE(ended_at, CASE WHEN expires_at <= ? THEN expires_at END, updated_at) <= ?', [$now, $now->copy()->subHours($hours)]));
    }

    /**
     * At most BATCH of `$services`, inTurn().
     *
     * @param Builder<Subscription> $services
     * @return Builder<Subscription>
     */
    private static function batch(Builder $services): Builder
    {
        return self::inTurn($services)->limit(self::BATCH);
    }

    /**
     * `$services`, none with an order open, the lowest id first — after them those that need a panel that failed its last
     * contact, so a server down for good never fills a batch and holds up the others.
     *
     * @param Builder<Subscription> $services
     * @return Builder<Subscription>
     */
    private static function inTurn(Builder $services): Builder
    {
        $silent = Server::query()->selectRaw('COUNT(*)')->whereNotNull('last_error')->whereColumn('servers.id', 'subscriptions.server_id')
            ->where('subscriptions.status', '!=', SubscriptionStatus::Deleted->value);

        return $services->whereNotIn('id', self::openOrders()->select('subscription_id'))->orderBy($silent)->orderBy('id');
    }

    /** @return Builder<Order> The orders about a service that are not finished with. */
    private static function openOrders(): Builder
    {
        return Order::query()->whereNotNull('subscription_id')->whereIn('status', Order::OPEN);
    }

    /**
     * When it ended for the count (ended() asks the database the same): `ended_at`, else a deadline passed that no sync
     * has caught up with yet, else its row's last change; null while it is not over, or when it has none of the three.
     */
    private static function endedAt(Subscription $subscription, Carbon $now): ?Carbon
    {
        if (!$subscription->isOver($now)) {
            return null;
        }
        $deadline = $subscription->expires_at !== null && $subscription->expires_at->lte($now) ? $subscription->expires_at : null;

        return $subscription->ended_at ?? $deadline ?? $subscription->updated_at;
    }
}

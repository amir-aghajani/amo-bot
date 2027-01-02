<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Database\Transitions;
use App\Core\Database\Unreachable;
use App\Core\Scheduling\Budget;
use App\Modules\Bots\CurrentBot;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Api\Pacer;
use App\Modules\Users\Enums\UserStatus;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * «یادآوری»: tells the customer a service ends soon (within the admin's days of its deadline, for a term longer than
 * those days) or its traffic runs low (the admin's share of its quota used), by ReminderSettings.
 *
 * Each reminder goes once while the service stays past its threshold: a mark on the row (`expiry_reminded_at`,
 * `traffic_reminded_at`) is claimed before it goes, and cleared (rearm()) once the service is back under the threshold —
 * renewed, given traffic, counters reset, or no longer running — so it is reminded again next time. The rows are read
 * as the last sync left them. A service with «تمدید خودکار» on hears about its deadline from the renewal instead — but
 * in an agent's shop whose selling is suspended, which renews nothing, or at a renewal price the wallet does not take
 * (AutoRenewal::renews()); a banned customer and a free test hear nothing. On a server that sells fixed packages a
 * renewal is queued behind the package in use, which keeps its end (alreadyRenewed()): one bought during it is told
 * nothing. A service the wallet pays as it is used («پرداخت به ازای مصرف») is reminded of neither — a cap or an end set
 * on its panel by hand is no term of its own: its wallet's reminders are the meter's (Metering's UsageWarnings).
 */
final class ServiceReminders
{
    /**
     * At most this many reminders a run, paced like every bulk send (Pacer), and none past the run's share of the
     * scheduler's time (Budget): the rest go on the next.
     */
    private const BATCH = 100;

    public function __construct(
        private readonly ReminderSettings $settings,
        private readonly AutoRenewal $autoRenewal,
        private readonly CustomerNotifier $notifier,
        private readonly Pacer $pacer,
        private readonly ProviderRegistry $providers,
        private readonly Budget $budget,
        private readonly LoggerInterface $logger,
    ) {}

    /** Send the reminders that are due; returns how many went out. */
    public function send(): int
    {
        $until = $this->budget->deadline();
        $sent = $this->settings->expiryEnabled() ? $this->expiry($this->settings->expiryDays(), self::BATCH, $until) : 0;
        if ($this->settings->trafficEnabled()) {
            $sent += $this->traffic($this->settings->trafficPercent(), self::BATCH - $sent, $until);
        }

        return $sent;
    }

    /**
     * Services ending within `$days` days, among those whose term is longer than that: a shorter one (an hourly plan's)
     * would be reminded the moment its clock started.
     */
    private function expiry(int $days, int $limit, float $until): int
    {
        $window = now()->addDays($days);
        self::rearm('expiry_reminded_at', static fn(Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $window));

        // An agent's shop whose selling is suspended renews nothing by itself (AutoRenewal::due()): every service is told.
        $wallet = CurrentBot::get()->sells() ? $this->autoRenewal->wallet() : null;
        $sent = 0;
        $ending = Subscription::expiringWithin($days)->where('duration_hours', '>', $days * ServiceTerms::HOURS_A_DAY)->where('metered', false);
        foreach (self::due($ending, 'expiry_reminded_at')->lazyById(self::BATCH) as $subscription) {
            if ($sent >= $limit || microtime(true) >= $until) {
                break;
            }
            try {
                $renewable = $this->autoRenewal->renews($subscription, $wallet);
                // «تمدید خودکار» speaks for itself: it renews the service, or says the wallet is short.
                if (($renewable && $subscription->auto_renew) || $this->alreadyRenewed($subscription)) {
                    continue;
                }
                if (Transitions::claim($subscription, 'expiry_reminded_at')) {
                    $this->notifier->expiryReminder($subscription, autoRenewHint: $renewable);
                    $sent++;
                    $this->pacer->pace();
                }
            } catch (\Throwable $e) {
                $this->broke($subscription, 'end', $e);
            }
        }

        return $sent;
    }

    /**
     * Whether the service was renewed during the package in use, on a server that sells fixed packages — the panel queues
     * the renewal and the end it reports stays where it was, so its deadline says nothing of it: a renewal delivered
     * since the current package began (its end, less its term).
     */
    private function alreadyRenewed(Subscription $subscription): bool
    {
        if ($subscription->expires_at === null || !$this->providers->sellsPackages($subscription->server)) {
            return false;
        }

        return Order::query()
            ->where('subscription_id', $subscription->id)
            ->where('type', OrderType::Renewal->value)
            ->where('status', OrderStatus::Fulfilled->value)
            ->where('fulfilled_at', '>=', $subscription->expires_at->copy()->subHours($subscription->duration_hours))
            ->exists();
    }

    /** Services that used `$percent` percent of their quota or more. */
    private function traffic(int $percent, int $limit, float $until): int
    {
        self::rearm('traffic_reminded_at', static fn(Builder $q) => $q->where('traffic_limit_bytes', 0)->orWhereRaw('(upload_bytes + download_bytes) * 100 < traffic_limit_bytes * ?', [$percent]));

        $due = Subscription::active()->where('metered', false)->where('traffic_limit_bytes', '>', 0)->whereRaw('(upload_bytes + download_bytes) * 100 >= traffic_limit_bytes * ?', [$percent]);
        $sent = 0;
        foreach (self::due($due, 'traffic_reminded_at')->limit($limit)->get() as $subscription) {
            if (microtime(true) >= $until) {
                break;
            }
            try {
                if (Transitions::claim($subscription, 'traffic_reminded_at')) {
                    $this->notifier->trafficReminder($subscription);
                    $sent++;
                    $this->pacer->pace();
                }
            } catch (\Throwable $e) {
                $this->broke($subscription, 'traffic', $e);
            }
        }

        return $sent;
    }

    /**
     * One reminder that broke, logged: the others go on. Broken once its mark was claimed, it is not sent again — it may
     * have reached the customer.
     */
    private function broke(Subscription $subscription, string $what, \Throwable $e): void
    {
        Unreachable::rethrow($e);
        $this->logger->error('The reminder of the {what} of service {id} broke: {message}', ['what' => $what, 'id' => $subscription->id, 'message' => $e->getMessage(), 'exception' => $e]);
    }

    /**
     * Clear the mark of every service back under its threshold (`$under`) or no longer running, so it is reminded again
     * the next time it gets near. One frozen keeps it: it runs again as near as it was.
     *
     * @param \Closure(Builder<Subscription>): mixed $under
     */
    private static function rearm(string $mark, \Closure $under): void
    {
        Subscription::query()
            ->whereNotNull($mark)
            ->where(static fn(Builder $q) => $q->whereNotIn('status', SubscriptionStatus::IN_FORCE)->orWhere($under))
            ->update([$mark => null]);
    }

    /**
     * Narrow to those not reminded yet whose customer is not banned, free tests aside (nothing renews one).
     *
     * @param Builder<Subscription> $query
     * @return Builder<Subscription>
     */
    private static function due(Builder $query, string $mark): Builder
    {
        return $query->whereNull($mark)
            ->where('is_test', false)
            ->whereHas('user', static fn(Builder $user) => $user->where('status', UserStatus::Active->value))
            ->with(['user', 'plan', 'server'])
            ->oldest('id');
    }
}

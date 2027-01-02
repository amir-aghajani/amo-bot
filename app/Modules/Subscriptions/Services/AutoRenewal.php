<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Database\Ledger;
use App\Core\Database\Transitions;
use App\Core\Scheduling\Intervals;
use App\Core\Scheduling\Scheduler;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\SellingCurrencies;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Metering\MeteredGates;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Exceptions\OrderNotPayableException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Orders\Services\Pricing;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Services\GiftPromises;
use App\Modules\Rewards\Services\OrderGifts;
use App\Modules\Subscriptions\Enums\RenewalMethod;
use App\Modules\Subscriptions\Exceptions\AutoRenewUnavailableException;
use App\Modules\Subscriptions\Exceptions\TermTooLongException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Tasks\AutoRenewTask;
use App\Modules\Users\Contracts\UnpaidUsage;
use App\Modules\Users\Enums\UserStatus;
use App\Support\Money;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * «تمدید خودکار»: a service whose customer turned the switch on is renewed from their wallet once its deadline is within
 * the admin's days (RenewalSettings): a renewal order at the customer's price by the admin's default method
 * (RenewalSettings::defaultMethod()), paid by the wallet (an agent's credit counts), delivered like any renewal
 * (ProvisioningService::renew()); the window a customer renews in by hand (CustomerRenewal::window()) does not hold it
 * back. The customer is notified of the outcome: renewed, the wallet short (once per renewal window), or paid but not
 * delivered (support finishes it).
 *
 * Only a running service with a deadline qualifies, on a plan that may renew it now (renews() lists what that takes): the
 * switch of any other is not offered, and its customer is reminded of its end instead. By ResetTime, which throws away
 * the term left, the renewal waits for the last run before the deadline (lastRunMinutes()); a wallet that cannot pay is
 * still told at the window's start. A deadline is renewed once, and two runs never charge a service twice (claim()). What
 * the customer's «پرداخت به ازای مصرف» services used and the wallet has not paid yet is not there to renew with
 * (UnpaidUsage); such a service has no term, so it is never renewed itself.
 */
final class AutoRenewal
{
    /** Minutes a run may come late, beside the task's interval: the scheduler's minute, the shops before this one. */
    public const LATE_RUN_MINUTES = 5;

    /** Why it cannot be switched on for now, for its customer to read: the owner's choices on its server. */
    public const FROZEN = 'سرویس‌های این سرور فعلا متوقف‌اند؛ وقتی دوباره راه افتادند می‌توانید تمدید خودکار را روشن کنید.';
    public const CLOSED = 'تمدید سرویس‌های این سرور فعلا بسته است؛ وقتی دوباره باز شد می‌توانید تمدید خودکار را روشن کنید.';

    /** `orders.notes` of a renewal the wallet could not pay after all (its balance dropped between check and charge). */
    private const NOTE_UNPAID = 'تمدید خودکار: موجودی کیف پول کافی نبود';

    /** `orders.notes` of a renewal whose price moved outside the wallet's bounds as it was being made. */
    public const NOTE_OUT_OF_BOUNDS = 'تمدید خودکار: قیمت پلن همان موقع عوض شد و کیف پول این مبلغ را قبول نمی‌کند';

    public function __construct(
        private readonly RenewalSettings $settings,
        private readonly ProvisioningService $provisioning,
        private readonly OrderService $orders,
        private readonly PaymentService $payments,
        private readonly PaymentMethods $methods,
        private readonly CustomerNotifier $notifier,
        private readonly Pricing $pricing,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
        private readonly Intervals $intervals,
        private readonly ServerSelector $selector,
        private readonly SellingCurrencies $currencies,
        private readonly UnpaidUsage $usage,
    ) {}

    /**
     * How near its deadline a renewal by ResetTime waits to be: the last run before it — the task's interval, the owner's
     * (AutoRenewTask::INTERVAL_MINUTES by default) —, and LATE_RUN_MINUTES for a run that comes late, so the term it
     * throws away is that much at most.
     */
    public function lastRunMinutes(): int
    {
        return $this->intervals->minutes(Scheduler::key(AutoRenewTask::class), AutoRenewTask::INTERVAL_MINUTES) + self::LATE_RUN_MINUTES;
    }

    /** Whether the customer is offered the switch: the wallet, which pays, is on and could renew the service (renews()). */
    public function offeredFor(Subscription $subscription): bool
    {
        return $this->offeredForAll([$subscription])[$subscription->id];
    }

    /**
     * offeredFor() for a page of services, by id, asking about the wallet once.
     *
     * @param iterable<Subscription> $subscriptions Read with their customer and plan
     * @return array<int, bool>
     */
    public function offeredForAll(iterable $subscriptions): array
    {
        return $this->renewing($subscriptions, $this->wallet());
    }

    /** The wallet while it is switched on: it pays every automatic renewal, and without it nothing is renewed. */
    public function wallet(): ?PaymentMethod
    {
        return $this->methods->enabledWallet();
    }

    /**
     * Whether the service could renew itself, paid by `$wallet` (wallet(); none renews nothing): it runs and ends some
     * day; its plan is offered in renewals with a term of at least the renewal window — a shorter one would be due again
     * at once — (RenewalSettings::autoRenews()), its currency's rate usable (SellingCurrencies::sells()); the renewal
     * ends it by the last day the shop keeps (endsInTime()); on a package server the plan's package there still renews it
     * (ServerSelector::renewalProblem()); and the wallet takes its renewal price (PaymentMethods::within()). One that
     * could not is renewed by hand, and reminded of its end (ServiceReminders).
     */
    public function renews(Subscription $subscription, ?PaymentMethod $wallet): bool
    {
        return $this->renewing([$subscription], $wallet)[$subscription->id];
    }

    /**
     * renews() for a page of services, by id, each customer's prices read once — and only while the wallet has a bound
     * at all: their renewal price on the plan, as renew() charges it (Pricing::renewalOffers(): an agent's at the agent
     * price, less the automatic discount).
     *
     * @param iterable<Subscription> $subscriptions
     * @return array<int, bool>
     */
    private function renewing(iterable $subscriptions, ?PaymentMethod $wallet): array
    {
        $renews = [];
        $priced = [];
        foreach ($subscriptions as $subscription) {
            $renews[$subscription->id] = false;
            $plan = $subscription->plan;
            if ($subscription->isActive() && !$subscription->isMetered() && $subscription->duration_hours > 0 && $plan !== null && $this->settings->autoRenews($plan) && $this->currencies->sells($plan) && $this->endsInTime($subscription, $plan) && $this->selector->renewalProblem($plan, $subscription->server) === null) {
                $priced[$subscription->user_id][] = [$subscription, $plan];
            }
        }
        if ($wallet === null) {
            return $renews;
        }

        $bounded = $wallet->min_amount !== null || $wallet->max_amount !== null;
        foreach ($priced as $services) {
            $prices = $bounded ? $this->pricing->renewalOffers($services[0][0]->user, ...array_column($services, 1)) : null;
            foreach ($services as [$subscription, $plan]) {
                $renews[$subscription->id] = $prices === null || PaymentMethods::within($wallet, $prices[$plan->id]->amount());
            }
        }

        return $renews;
    }

    /**
     * Set the customer's switch (the bot's button, the website's) while the service is still theirs: one handed to
     * another customer since it was read is the new owner's wallet to commit. It is switched on only while it is offered
     * (offeredFor()), refused with what stops it where the customer has words for it (whyNot()); off always — a switch
     * left on is never held there by what stopped offering it.
     *
     * @throws AutoRenewUnavailableException 422 on `auto_renew`
     */
    public function set(Subscription $subscription, bool $on): void
    {
        if ($on && $subscription->isMetered()) {
            throw new AutoRenewUnavailableException(MeteredGates::AUTO_RENEW);
        }
        if ($on && !$this->offeredFor($subscription)) {
            throw new AutoRenewUnavailableException($this->whyNot($subscription));
        }
        if ($subscription->newModelQuery()->whereKey($subscription->id)->where('user_id', $subscription->user_id)->update(['auto_renew' => $on]) !== 1) {
            throw new AutoRenewUnavailableException();
        }
        $subscription->forceFill(['auto_renew' => $on])->syncOriginalAttribute('auto_renew');
    }

    /**
     * What stops the switch for now, worded for the customer: its server's services frozen, or its renewals closed, by the
     * owner; else its plan's currency (SellingCurrencies::planRefusal()). Null for anything else.
     */
    private function whyNot(Subscription $subscription): ?string
    {
        $plan = $subscription->plan;

        return match (true) {
            $subscription->isFrozen() || $subscription->server->isFrozen() => self::FROZEN,
            !$subscription->server->renews() => self::CLOSED,
            $plan !== null && $plan->for_renewal => $this->currencies->planRefusal($plan)?->getMessage(),
            default => null,
        };
    }

    /**
     * The services to renew now, nearest deadline first: switch on, deadline within the admin's days, customer not
     * banned, on a plan offered in renewals whose term is at least the window (RenewalSettings::autoRenews()) — by
     * ResetTime, renew() lets them wait for the last run. None in an agent's shop whose selling is suspended (a renewal
     * is a sale), as the database has it now (Bot::sellsNow(), once a run): they wait, and are renewed once it sells
     * again if still within their days.
     *
     * @return list<Subscription>
     */
    public function due(): array
    {
        if (!CurrentBot::get()->sellsNow()) {
            return [];
        }

        return Subscription::expiringWithin($this->settings->autoRenewDays())
            ->where('auto_renew', true)
            ->where('metered', false)
            ->whereHas('user', static fn(Builder $user) => $user->where('status', UserStatus::Active->value))
            ->whereHas('plan', fn(Builder $plan) => $plan->where('for_renewal', true)->where('duration_hours', '>=', $this->settings->autoRenewHours()))
            ->with(['user', 'plan', 'server'])
            ->oldest('expires_at')
            ->get()->values()->all();
    }

    /**
     * Renew one service if it is still due by the admin's default method, and tell the customer the outcome. The panel is
     * asked first — its deadline is the truth (an admin may have extended the client there) —; a panel out of reach or
     * in backoff waits for the next run with nothing charged. A renewal by ResetTime waits for the last run before the
     * deadline (renewsNow()), its panel not asked meanwhile. A customer whose wallet cannot pay is notified once per
     * renewal window, from its start whatever the method — while the service and its shop still stand as the run read
     * them (stillDue(), Bot::sellsNow()) —, and one whose delivery broke on a bug (paid, the order failed
     * for support's retry) too; that exception goes on up for the run to log.
     */
    public function renew(Subscription $subscription): void
    {
        $wallet = $this->wallet();
        // As it is now, at its price now: a run may reach a service long after it read them all.
        $plan = $this->planNow($subscription, $subscription->plan_id);
        // A plan whose term was shortened below the window since is not renewed, whatever the switch says — nor one whose
        // renewal would end the service past the last day the shop keeps: its panel is not asked, nor a short wallet told.
        if ($wallet === null || $plan === null || $subscription->isMetered() || !$this->settings->autoRenews($plan) || !$this->endsInTime($subscription, $plan) || $subscription->server->isBackingOff()) {
            return;
        }
        // A plan priced in a currency whose rate is not usable has no Toman to charge now: nothing is, and its customer is
        // reminded of its end (renews()) — it is renewed once the rate is back, if still due.
        $paused = $this->currencies->planReason($plan);
        if ($paused !== null) {
            $this->logger->info('Auto-renewal of subscription {id} waits: {reason}', ['id' => $subscription->id, 'reason' => $paused]);

            return;
        }
        // A plan that cannot renew a service on this server (its package there gone or changed, a traffic limit its panel
        // does not hold) buys nothing: its customer renews by hand.
        $problem = $this->selector->renewalProblem($plan, $subscription->server);
        if ($problem !== null) {
            $this->logger->info('Auto-renewal of subscription {id} is not made: {reason}', ['id' => $subscription->id, 'reason' => $problem]);

            return;
        }

        // The customer's price (agent price where theirs, less the automatic discount), as createRenewal() orders it — and
        // never a price outside the wallet's bounds (PaymentMethods::within()), which the wallet would refuse at checkout:
        // that service is not offered the switch (renews()), and its customer is reminded of its end (ServiceReminders).
        $price = $this->pricing->renewal($subscription->user, $subscription, $plan)->amount();
        if (!PaymentMethods::within($wallet, $price)) {
            return;
        }
        // Nothing to pay (a free plan, a whole discount) is always payable, whatever the wallet holds — a debt included. The
        // customer's usage is only set aside, not charged: a run that renews nothing yet writes no line, and one that
        // renews leaves what pays for it.
        $pays = !Money::isPositive($price)
            || Money::compare(Money::subtract($subscription->user->refresh()->spendable(), $this->usage->owed($subscription->user)), $price) >= 0;
        $method = $this->settings->defaultMethod();
        // Not its method's time yet (ResetTime's last run): its panel is not asked — but a short wallet is told from now.
        if ($pays && !$this->renewsNow($subscription->expires_at, $method)) {
            return;
        }

        try {
            $this->provisioning->inspect($subscription);
        } catch (ProviderException $e) {
            $this->logger->warning('Auto-renewal of subscription {id} waits for {server}: {message}', ['id' => $subscription->id, 'server' => $subscription->server->name, 'message' => $e->getMessage()]);

            return;
        }
        $deadline = $this->dueDeadline($subscription);
        if ($deadline === null) {
            return;
        }
        if (!$pays) {
            // Told only while the run would still renew it, as claim() asks: not one switched off, handed on or its switch
            // turned off since the run read it, nor in a shop whose selling was suspended since — nothing to top up for.
            if ($this->stillDue($subscription, $plan) && CurrentBot::get()->sellsNow()) {
                $this->short($subscription, $deadline, $price);
            }

            return;
        }
        if (!$this->renewsNow($deadline, $method)) {
            return;
        }
        // Judged again by the panel's deadline just read.
        if (!$this->endsInTime($subscription, $plan)) {
            $this->logger->info('Auto-renewal of subscription {id} is not made: it would end the service past the last day the shop keeps', ['id' => $subscription->id]);

            return;
        }

        $order = $this->claim($subscription, $method);
        if ($order === null) {
            return;
        }
        if (!PaymentMethods::within($wallet, $order->amount)) {
            // Its price moved past the wallet's bounds since it was read: as one outside them from the start, not renewed.
            $this->orders->cancel($order, self::NOTE_OUT_OF_BOUNDS);
            $this->logger->info('Auto-renewal of subscription {id} is not made: its price became {price}, outside the wallet\'s bounds (order {order} cancelled)', ['id' => $subscription->id, 'price' => $order->amount, 'order' => $order->id]);

            return;
        }

        try {
            ['payment' => $payment] = $this->payments->createForOrder($order, $wallet);
        } catch (OrderNotPayableException) {
            // Closed in the same moment (support cancelled it): nothing was charged.
            return;
        } catch (\Throwable $e) {
            // Paid, but the delivery broke on a bug: the order failed for support's retry, and the customer hears it as
            // any renewal paid but not delivered. The exception goes on to the run's log.
            if ($order->refresh()->status === OrderStatus::Failed) {
                $this->notifier->renewalFailed($order);
            }

            throw $e;
        }
        if (!$payment->isPaid()) {
            // The balance dropped below the price since it was read (another payment in the same moment).
            $this->orders->cancel($order, self::NOTE_UNPAID);
            $this->short($subscription, $deadline, $order->amount);

            return;
        }

        $order->refresh();
        $this->logger->info('Auto-renewal of subscription {id}: order {order} is {status}', ['id' => $subscription->id, 'order' => $order->id, 'status' => $order->status->value]);
        // Not delivered for a renewal ahead it did not know of: its money went to the wallet, and the customer was told.
        if ($order->status !== OrderStatus::Cancelled) {
            $order->status === OrderStatus::Fulfilled ? $this->notifier->autoRenewed($order) : $this->notifier->renewalFailed($order);
        }
    }

    /**
     * Whether the renewal on `$plan` by the admin's default method would end the service by the last day the shop keeps
     * (ServiceTerms::renewal()), by the row as it stands: one that would not renews nothing by itself — nothing charged,
     * the switch not offered (renews()) —, and its customer is reminded of its end instead, to hear why when they renew
     * by hand. Asked again once the panel's numbers are read into the row. The plan's own term alone: days a gift would add
     * past that day are not promised with it (GiftPromises).
     *
     * @phpstan-impure
     */
    private function endsInTime(Subscription $subscription, Plan $plan): bool
    {
        try {
            ServiceTerms::renewal($subscription, $plan->package(), $this->settings->carriesTraffic(), $this->settings->defaultMethod());
        } catch (TermTooLongException) {
            return false;
        }

        return true;
    }

    /**
     * The service's plan (`$planId`: its row's) as it is now, put on the service too; null for one deleted since the run
     * read it, which the log says: the service is renewed no more, and its customer is reminded of its end instead (renews()).
     */
    private function planNow(Subscription $subscription, ?int $planId): ?Plan
    {
        $plan = $planId === null ? null : Plan::query()->find($planId);
        if ($plan === null) {
            $this->logger->info('Auto-renewal of subscription {id} is not made: its plan was deleted; its customer is reminded of its end instead', ['id' => $subscription->id]);
        }
        $subscription->setRelation('plan', $plan);

        return $plan;
    }

    /** Whether the service's row as it is now is still the run's to renew (deadlineOf()), on a server that renews it now. */
    private function stillDue(Subscription $subscription, Plan $plan): bool
    {
        $row = $subscription->newModelQuery()->whereKey($subscription->id)->first();

        return $row !== null && $this->deadlineOf($row, $subscription) !== null && $this->selector->renewalProblem($plan, $row->server) === null;
    }

    /**
     * The deadline to renew `$row` for — the row of `$read` as it is now — while it is still the run's to renew: its switch
     * on, its owner the one the run read, running and due (dueDeadline()); null otherwise.
     */
    private function deadlineOf(?Subscription $row, Subscription $read): ?Carbon
    {
        return $row !== null && $row->auto_renew && (int) $row->user_id === (int) $read->user_id ? $this->dueDeadline($row) : null;
    }

    /** The deadline of a service that is running and within the admin's days of it; null for any other. */
    private function dueDeadline(Subscription $subscription): ?Carbon
    {
        $deadline = $subscription->expires_at;
        $due = $subscription->isActive() && $deadline !== null && $deadline->isFuture()
            && $deadline->lessThanOrEqualTo(now()->addDays($this->settings->autoRenewDays()));

        return $due ? $deadline : null;
    }

    /**
     * When a renewal by `$method` of a service due at `$deadline` may be made from: the admin's days before it — by
     * ResetTime, which throws away the term left, only from the last run before it (lastRunMinutes()).
     */
    private function opensAt(Carbon $deadline, RenewalMethod $method): Carbon
    {
        return $method === RenewalMethod::ResetTime
            ? $deadline->copy()->subMinutes($this->lastRunMinutes())
            : $deadline->copy()->subDays($this->settings->autoRenewDays());
    }

    /** Whether a service due at `$deadline` is renewed by `$method` now (opensAt()); one without a deadline is not. */
    private function renewsNow(?Carbon $deadline, RenewalMethod $method): bool
    {
        return $deadline !== null && now()->greaterThanOrEqualTo($this->opensAt($deadline, $method));
    }

    /**
     * Make the renewal order by `$method` under a lock on the service's row, only while the switch is still on, the row
     * still due by it now (another renewal may have moved its deadline since it was read), and no renewal of it by its
     * owner either is open — pending, paid, processing, or failed (a failed one waits for support's retry, never a
     * second charge) — or was delivered since this deadline's renewal could be made (opensAt(), the freezes since out of
     * it: Subscription::momentOf(); refunded since or not, this task's or the customer's own): one that left the deadline
     * where it was (a panel that kept its own) is not followed by another. So a deadline is renewed once, and two runs
     * never both charge. Nor while the service holds a renewal ahead (CustomerRenewal::ahead(): delivered, its period not
     * begun) — a renewal now would replace a paid one. One a previous owner left is never delivered onto it, so it holds
     * nothing — and a service handed to another customer since the run read it is not ordered for the one it read, whose
     * wallet would pay for someone else's service. The plan is read behind that lock, which holds off its deletion (the
     * service's `plan_id` would be emptied with it): one gone, or taken out of renewals since, orders nothing, and the
     * order is at its price now. A shop whose selling was suspended since the run began (createRenewal() asks afresh)
     * orders nothing: the service waits, as due() leaves it.
     */
    private function claim(Subscription $subscription, RenewalMethod $method): ?Order
    {
        $offers = GiftPromises::offers('on_renewal');

        return $this->db->transaction(function () use ($subscription, $method, $offers): ?Order {
            OrderGifts::lock($offers->filter(static fn(GiftOffer $offer): bool => $offer->capped())->modelKeys());
            $row = $subscription->newModelQuery()->whereKey($subscription->id)->lockForUpdate()->first();
            $deadline = $this->deadlineOf($row, $subscription);
            if ($row === null || $deadline === null || !$this->renewsNow($deadline, $method)) {
                return null;
            }
            $renewals = Order::query()
                ->where('subscription_id', $subscription->id)
                ->where('user_id', $row->user_id)
                ->where('type', OrderType::Renewal->value);
            $held = (clone $renewals)->whereIn('status', Order::OPEN)->exists()
                || $renewals->where('fulfilled_at', '>=', $row->momentOf($this->opensAt($deadline, $method)))->exists()
                || CustomerRenewal::ahead($row)->isNotEmpty();
            if ($held) {
                return null;
            }
            $plan = $this->planNow($subscription, $row->plan_id);
            // Its server as it is now: its renewals closed, or its services frozen, since the run read it charge nothing.
            if ($plan === null || !$this->settings->autoRenews($plan) || $this->selector->renewalProblem($plan, $row->server) !== null) {
                return null;
            }

            try {
                return $this->orders->createRenewal($subscription->user, $subscription, $plan, $method, $offers);
            } catch (SellingSuspendedException) {
                $this->logger->info('Auto-renewal of subscription {id} waits: its shop\'s selling is suspended', ['id' => $subscription->id]);

                return null;
            }
        }, Ledger::ATTEMPTS);
    }

    /**
     * The wallet cannot pay: tell the customer once per renewal window (it moves with the deadline, so the next one tells
     * them again; a freeze moves both on, and is no new window: Subscription::momentOf()). The mark is claimed first, so
     * two runs tell once; then what their usage owes is charged, so the balance they read, and what is missing, are true.
     */
    private function short(Subscription $subscription, Carbon $deadline, string $price): void
    {
        if (Transitions::claim($subscription, 'renewal_notified_at', before: $subscription->momentOf($deadline->copy()->subDays($this->settings->autoRenewDays())))) {
            $this->usage->charge($subscription->user);
            $this->notifier->autoRenewShort($subscription, $price);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Core\Database\Ledger;
use App\Core\Exceptions\DomainRuleException;
use App\Modules\Agency\Exceptions\TrafficShortException;
use App\Modules\Agency\Services\TrafficPool;
use App\Modules\Auth\Actor;
use App\Modules\Bots\Exceptions\SellingSuspendedException;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderPricing;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Exceptions\OrderNotPayableException;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentMethods;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Rewards\DTO\Given;
use App\Modules\Rewards\DTO\Reward;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Exceptions\RewardUnavailableException;
use App\Modules\Subscriptions\DTO\GiftFor;
use App\Modules\Subscriptions\Exceptions\GiftUnsureException;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Exceptions\TermTooLongException;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\KeptGifts;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceTerms;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\WalletService;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Delivers every prize or gift to a customer — the wheel's, the nightly draw's, a gift code's, the referral
 * program's:
 * - Toman: a wallet line;
 * - traffic or days: granted on a running service of theirs (ProvisioningService::grant()) — on a server that sells
 *   fixed packages, days alone and only where its panel adds them —; in an agent's shop the GB come out of the agent's
 *   pool;
 * - a plan: a free service — a purchase order at no price (`pricing` gift) on the plan's first server that can deliver
 *   it, settled by the shop's wallet row taking nothing, then delivered like any order (a failed delivery waits for
 *   support's retry: given all the same); never of a plan the owner keeps from an agent's sale (Plan::$hidden_by_owner).
 * The caller says what the reward was for, and words a panel failure while granting. An agent's shop whose selling is
 * suspended (Bot::sellsNow(), read afresh) gives only Toman.
 */
final class Rewards
{
    /** Minutes a free service's order opened with what it is given for may wait to be settled before leftOpen() takes its process for dead. */
    private const LEFT_MINUTES = 2;

    /** `orders.notes` of a prize's order that could not be settled. */
    private const NOTE_NOT_MADE = 'سرویس این جایزه ساخته نشد';

    public function __construct(
        private readonly WalletService $wallet,
        private readonly ProvisioningService $provisioning,
        private readonly TrafficPool $pool,
        private readonly ServerSelector $selector,
        private readonly OrderService $orders,
        private readonly PaymentService $payments,
        private readonly PaymentMethods $methods,
        private readonly CustomerNotifier $notifier,
        private readonly LoggerInterface $logger,
        private readonly ProviderRegistry $providers,
        private readonly KeptGifts $gifts,
        private readonly ConnectionInterface $db,
    ) {}

    /**
     * Writes down that the customer is owed the prize `$for` is of (KeptGifts), in the transaction that makes the spin or the
     * winner: a process that dies at any moment after it leaves the prize to HeldPrizes. Answers the service its traffic or
     * days go to, for give() and HeldPrizes::notGiven(); null for Toman or a plan — or when none takes them, which give()
     * then refuses.
     */
    public function owe(User $user, Reward $reward, GiftFor $for): ?Subscription
    {
        $service = $this->serviceFor($user, $reward);
        $service === null ? $this->gifts->beginWithout($user->shop(), $for) : $this->gifts->begin($service, $for);

        return $service;
    }

    /**
     * Gives `$reward` to the customer. `$reason` is the wallet line's words; `$service` is where traffic or days go (else
     * their newest service that takes them); `$tell` sends a plan's service to the customer once delivered. `$for` is what
     * it is a prize of, owed first (owe()) — traffic and days are always a prize of something —: it is written down as given,
     * and no longer owed, in the transaction of the wallet's line or of the service's record, or once a plan's order is
     * settled. One that could not be given stays owed until its giver settles it (HeldPrizes::notGiven()).
     *
     * @throws RewardUnavailableException nothing was given: no running service takes it, no server delivers the plan, or
     *                                    the shop's selling is suspended
     * @throws ServiceBusyException nothing was given by this process: another settled the prize, and told its customer, this
     *                              one taken for dead; or the service is under another change
     * @throws GiftUnsureException the service's panel may have the traffic or days, though it did not say so: neither given
     *                             nor not given until it is known (HeldPrizes)
     */
    public function give(User $user, Reward $reward, string $reason, ?Subscription $service = null, bool $tell = true, ?GiftFor $for = null): Given
    {
        // An agent's shop whose selling is suspended gives no traffic or days — nor a service (openPlan()), Toman to the
        // wallet still. Read afresh (Bot::sellsNow()): the bot's poller keeps a shop's row a while.
        if ($reward->kind->onService() && !$user->shop()->sellsNow()) {
            throw new RewardUnavailableException(RewardUnavailableException::SUSPENDED);
        }
        $given = match ($reward->kind) {
            RewardKind::Nothing => new Given($reward),
            RewardKind::Wallet => $this->credit($user, $reward, $reason, $for),
            RewardKind::Traffic, RewardKind::Days => $this->onService($user, $reward, $service, $for),
            RewardKind::Plan => $this->plan($user, $reward, $for),
        };
        $this->logger->info('Reward given to user {user}: {reward} ({reason})', ['user' => $user->id, 'reward' => $reward->words(), 'reason' => $reason]);
        if ($tell) {
            $this->sendService($given);
        }

        return $given;
    }

    /**
     * Sends the customer the service a plan reward made, once delivered (as any paid order's service is sent). A failed
     * delivery waits for support's retry, which tells them. Nothing for other rewards.
     */
    public function sendService(Given $given): void
    {
        if ($given->payment !== null && $given->order?->status === OrderStatus::Fulfilled) {
            $this->notifier->paymentSettled($given->payment);
        }
    }

    /**
     * sendService() once the prize is recorded as given (`$for`: what it was given for, in the log): a message that fails
     * is logged, never thrown, so no caller takes back or gives again a prize given (a spin refunded, a code freed, the
     * next winner drawn).
     */
    public function sendQuietly(Given $given, string $for): void
    {
        try {
            $this->sendService($given);
        } catch (\Throwable $e) {
            $this->logger->error('The service of {for} was given but not sent: {message}', ['for' => $for, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * How a prize that could not be given is logged (the wheel's, the nightly draw's): a panel's or a rule's refusal is
     * expected, a warning; anything else is a bug, an error.
     */
    public static function failureLevel(\Throwable $e): string
    {
        return $e instanceof DomainRuleException || $e instanceof ProviderException ? LogLevel::WARNING : LogLevel::ERROR;
    }

    /**
     * The customer's newest service that takes `$reward` (takes()), a running one before one frozen with its server; null
     * for none, or a reward of no service.
     */
    public function serviceFor(User $user, Reward $reward): ?Subscription
    {
        if (!$reward->kind->onService()) {
            return null;
        }

        return Subscription::inForce(Subscription::query())
            ->with(['server', 'user', 'plan'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->get()
            ->sortBy(static fn(Subscription $subscription): bool => $subscription->isFrozen())
            ->first(fn(Subscription $subscription): bool => $this->takes($subscription, $reward));
    }

    /**
     * Whether the service can take it: its customer's now (Subscription::isInForce()), no free test (removed once it
     * ends) nor one the wallet pays as it is used (no term nor quota of its own: a cap or an end set on its panel by hand
     * is no door to days or traffic), and for days one that ends some day with time and traffic left — a deadline passed
     * though no sync has said so yet is over: days would bring it back —, no later, with them, than the last day the shop
     * keeps (ServiceTerms::daysLeft()); for traffic one with a quota and time left. On a server that sells fixed packages
     * (Capabilities::$packages) no traffic, and days only where its panel adds them (Capabilities::$addDays); on one
     * whose panel holds no traffic limit (Capabilities::$quota) no traffic.
     */
    private function takes(Subscription $subscription, Reward $reward): bool
    {
        if (!$subscription->isInForce() || $subscription->is_test || $subscription->isMetered()) {
            return false;
        }
        $panel = $this->providers->capabilities($subscription->server);

        return match ($reward->kind) {
            RewardKind::Days => (!$panel->packages || $panel->addDays) && $subscription->hasTerm() && !$subscription->isExpiredByTime() && !$subscription->isExpiredByTraffic() && ServiceTerms::daysLeft($subscription) >= $reward->dayCount(),
            RewardKind::Traffic => !$panel->packages && $panel->quota && $subscription->traffic_limit_bytes > 0 && !$subscription->isExpiredByTime(),
            default => false,
        };
    }

    private function credit(User $user, Reward $reward, string $reason, ?GiftFor $for): Given
    {
        $this->db->transaction(function () use ($user, $reward, $reason, $for): void {
            if ($for !== null) {
                $kept = $this->gifts->kept($for, null);
                if ($kept === null || $this->gifts->take($kept) === null) {
                    // Settled by another process, this one stalled so long it was taken for dead: not credited again.
                    throw new ServiceBusyException();
                }
                ($for->given)(null, null);
            }
            $this->wallet->credit($user, $reward->amount ?? '0', $reason);
        }, Ledger::ATTEMPTS);

        return new Given($reward);
    }

    /** @throws RewardUnavailableException|GiftUnsureException */
    private function onService(User $user, Reward $reward, ?Subscription $service, ?GiftFor $for): Given
    {
        $service ??= $this->serviceFor($user, $reward);
        if ($service === null || $service->user_id !== $user->id || !$this->takes($service, $reward)) {
            throw new RewardUnavailableException(RewardUnavailableException::NO_SERVICE);
        }

        if ($for === null) {
            throw new \LogicException('Traffic and days are kept on their way by what they are a prize of: none was named.');
        }

        $service->loadMissing(['server', 'user', 'plan']);
        if ($reward->bytes() > 0 && !$service->shop()->isMain()) {
            $this->drawKept($service, $reward->bytes(), $for);
        }
        if (!$this->provisioning->grant($service, $reward->dayCount(), $reward->bytes(), $for)) {
            // On the service, but settled, and its customer told, by another process while this one stalled.
            throw new ServiceBusyException();
        }

        return new Given($reward, subscription: $service->refresh());
    }

    /**
     * Draws a gift's traffic from the agent's pool and keeps with the gift that it was drawn, together: a process that dies
     * after leaves HeldPrizes knowing what to give back.
     *
     * @throws TrafficShortException
     * @throws ServiceBusyException the gift was settled by another process, this one stalled so long it was taken for dead
     */
    private function drawKept(Subscription $service, int $bytes, GiftFor $for): void
    {
        $this->db->transaction(function () use ($service, $bytes, $for): void {
            $kept = $this->gifts->kept($for, $service);
            if ($kept === null || !$this->gifts->note($kept, ['pool' => $bytes])) {
                throw new ServiceBusyException();
            }
            $this->pool->drawExtension($service, Actor::system(), $bytes);
        }, Ledger::ATTEMPTS);
    }

    /**
     * The plan's free service: an order of its own, settled at once (settleOpened()).
     *
     * @throws RewardUnavailableException no server delivers the plan (serverFor()), or the shop's selling is suspended
     */
    private function plan(User $user, Reward $reward, ?GiftFor $for): Given
    {
        $plan = $reward->plan ?? throw new \LogicException('A plan reward without its plan.');
        $order = $for === null ? $this->openPlan($user, $plan) : $this->openKept($user, $plan, $for);
        $payment = $this->settleOpened($order, self::NOTE_NOT_MADE, static fn(): null => null);
        $mine = true;
        try {
            if ($for !== null) {
                $mine = $this->db->transaction(function () use ($order, $for): bool {
                    $kept = $this->gifts->kept($for, null);
                    if ($kept === null || $this->gifts->take($kept) === null) {
                        return false;
                    }
                    ($for->given)($order->subscription, $order);

                    return true;
                }, Ledger::ATTEMPTS);
            }
        } catch (\Throwable $e) {
            // Given all the same: thrown, it would be taken for not given and given again. HeldPrizes writes it down later.
            $this->logger->error('Order {id} gave its prize, but the prize could not be written down as given: {message}', ['id' => $order->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
        if (!$mine) {
            // By this very order, but written down, and the service sent, by another process while this one stalled.
            throw new ServiceBusyException();
        }

        return new Given($reward, subscription: $order->subscription, order: $order, payment: $payment);
    }

    /**
     * The order of a prize's free service, its number kept with the prize as it is opened — or the one a process that died
     * opened for it before.
     *
     * @throws RewardUnavailableException
     * @throws ServiceBusyException the prize was settled by another process
     */
    private function openKept(User $user, Plan $plan, GiftFor $for): Order
    {
        $id = $this->db->transaction(function () use ($user, $plan, $for): int {
            $kept = $this->gifts->kept($for, null);
            // Held while it is asked: of two processes at one prize, one opens its order.
            $now = $kept === null ? null : $this->gifts->locked($kept);
            if ($now === null) {
                throw new ServiceBusyException();
            }
            if ($now->number('order') > 0) {
                return $now->number('order');
            }
            $order = $this->openPlan($user, $plan);
            $this->gifts->note($now, ['order' => $order->id]);

            return $order->id;
        }, Ledger::ATTEMPTS);

        // Read once the transaction is over: one that waited for the lock still sees the orders as they were before it, and
        // would not find the one the other process just opened.
        return Order::query()->findOrFail($id);
    }

    /**
     * Whether a free service of the plan may be given at all, on sale or not: the owner does not keep it from the shop, the
     * wallet does not pay it as it is used, and its term ends by the last day the shop keeps.
     */
    public static function givesPlan(Plan $plan): bool
    {
        return !$plan->hidden_by_owner && !$plan->isUsage() && ServiceTerms::startsInTime($plan->duration_hours);
    }

    /**
     * The server a free service of the plan is given on now: the plan's first that can deliver it — for a gift promised
     * with an order that is paid (`$promised`) one whose new purchases were closed since, too (ServerSelector::promised()).
     *
     * @throws RewardUnavailableException a plan the owner keeps from an agent's sale, one no server delivers now, one
     *                                    whose term would end the service past the last day the shop keeps, or one the
     *                                    wallet pays as used (never a prize's: MeteredGates::PRIZE_PLAN refuses it where
     *                                    one is chosen)
     */
    public function serverFor(Plan $plan, bool $promised = false): Server
    {
        if (!ServiceTerms::startsInTime($plan->duration_hours)) {
            throw new RewardUnavailableException(TermTooLongException::message());
        }
        $choices = match (true) {
            !self::givesPlan($plan) => [],
            $promised => $this->selector->promised($plan),
            default => $this->selector->choices($plan),
        };
        $choice = $choices[0] ?? null;
        if ($choice === null) {
            throw new RewardUnavailableException(RewardUnavailableException::NO_SERVER);
        }

        return $choice['server'];
    }

    /**
     * Whether a free service of the plan promised with an order that is paid, which serverFor() finds no server for now,
     * is given once a server of it whose services are frozen runs them again (ServerSelector::awaited()).
     */
    public function awaited(Plan $plan): bool
    {
        return self::givesPlan($plan) && $this->selector->awaited($plan);
    }

    /**
     * Opens the plan's free service for the customer, in the transaction in which its caller takes what it is given for (a
     * gift code, a referral milestone) and keeps the order's number with it: both, or neither. The caller settles it after
     * the commit (settleOpened()), or finds it by leftOpen() should its process die first.
     *
     * @throws RewardUnavailableException no server delivers the plan (serverFor()), or the shop's selling is suspended
     */
    public function openPlan(User $user, Plan $plan): Order
    {
        try {
            return $this->orders->openGift($user, $plan, $this->serverFor($plan));
        } catch (SellingSuspendedException) {
            throw new RewardUnavailableException(RewardUnavailableException::SUSPENDED);
        }
    }

    /**
     * settleFree() of an order openPlan() opened. One that cannot be settled is cancelled with `$note`, and `$giveBack` run
     * in that transaction: what it was given for may be used again.
     *
     * @param \Closure(): mixed $giveBack
     * @throws \Throwable what kept it from being paid
     */
    public function settleOpened(Order $order, string $note, \Closure $giveBack): Payment
    {
        try {
            return $this->settleFree($order);
        } catch (\Throwable $e) {
            $cancelled = $this->db->transaction(function () use ($order, $note, $giveBack): bool {
                if (!$this->orders->cancel($order, $note)) {
                    return false;
                }
                $giveBack();

                return true;
            }, Ledger::ATTEMPTS);

            // Not cancelled: paid by another process in that same moment, so given — or closed before.
            $paid = $cancelled ? null : $order->refresh()->load('payments')->paidBy();

            return $paid ?? throw $e;
        }
    }

    /**
     * The current shop's orders openPlan() opened, among `$ids` (a query of the numbers kept with what they are for), that
     * nobody settled: their process died in between (Tasks\GiveGiftsTask).
     *
     * @return Collection<int, Order> Oldest first
     */
    public static function leftOpen(Builder $ids): Collection
    {
        return Order::query()
            ->where('status', OrderStatus::Pending->value)
            ->where('pricing', OrderPricing::Gift->value)
            ->where('created_at', '<=', now()->subMinutes(self::LEFT_MINUTES))
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get();
    }

    /**
     * Settles a free service's open order by the shop's wallet row, taking nothing, and delivers it; answers its payment,
     * the order read again after. Once it is paid the service is given, whatever its delivery does: one that broke on a
     * bug (OrderService::DELIVERY_BROKEN, rethrown) waits for support's retry as a panel's failure does — logged here,
     * never thrown, so no caller gives it again (a spin refunded, a milestone freed, the next winner drawn). One paid by
     * another process in the same moment answers that payment.
     *
     * @throws \Throwable what kept it from being paid: nothing was given
     */
    public function settleFree(Order $order): Payment
    {
        try {
            ['payment' => $payment] = $this->payments->createForOrder($order, $this->methods->wallet());
        } catch (\Throwable $e) {
            $payment = $order->refresh()->load('payments')->paidBy() ?? throw $e;
            if (!$e instanceof OrderNotPayableException) {
                $this->logger->error('The free service of order {id} was paid but its delivery broke: it waits for support\'s retry ({message})', ['id' => $order->id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
        $order->refresh();

        return $payment;
    }
}

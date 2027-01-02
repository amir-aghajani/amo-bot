<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Core\Database\Ledger;
use App\Core\Database\Transitions;
use App\Core\Database\Unreachable;
use App\Modules\Bots\CurrentBot;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Notifications\Enums\NoticeSubject;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Exceptions\GiftNotGivenException;
use App\Modules\Rewards\Exceptions\RewardUnavailableException;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Users\Services\WalletService;
use App\Support\Money;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Gives what an order's gifts («هدیه همراه خرید») are besides the terms of its own service — wallet credit, a discount
 * code, a free service of a plan — once its delivery is committed: right after it (give(), by OrderRewards), and for
 * what could not be given then by GiveGiftsTask (resume()), further apart each time, until GIVE_UP_DAYS after the
 * delivery — a free service whose server is frozen, for as long as it is (awaited()) —: then the gift is void, and the
 * report group hears it. Support may ask for one again (again()).
 *
 * Each gift is given at most once, whoever is at it: written with the gift's own state in one transaction, under the
 * order's row lock — which a refund takes first too — and then the gift's (claimed()). A free service is an order of its
 * own, its number written on the gift as it is made: whatever stops in between is taken up where it was.
 */
final class GiftGiving
{
    /** How many days after its order's delivery a gift that cannot be given is given up on. */
    public const GIVE_UP_DAYS = 3;

    /** The wallet line of a gift: «هدیه سفارش #12». */
    public const LINE = 'هدیه سفارش #%d';

    /** `orders.notes` of a free service's order never paid, whose gift was given up on or closed. */
    public const NOTE_DROPPED = 'هدیه‌ای که این سفارش برایش ساخته شده بود کنار گذاشته شد';

    /** A code whose days were not kept is good this long. */
    private const CODE_DAYS = 30;

    /** Minutes after the delivery before the task takes a gift up: the process that delivered it may still be giving it. */
    private const FIRST_MINUTES = 2;

    /** The longest the task waits between two tries, minutes. */
    private const WAIT_MINUTES = 180;

    /** What is given here — not made with the service itself —, the quickest first: a free service asks a panel. */
    public const KINDS = [GiftKind::Wallet, GiftKind::Code, GiftKind::Service];

    public function __construct(
        private readonly WalletService $wallet,
        private readonly DiscountCodes $codes,
        private readonly CustomerNotifier $notifier,
        private readonly ShopReports $reports,
        private readonly ConnectionInterface $db,
        private readonly LoggerInterface $logger,
        /**
         * Rewards and OrderService are resolved when a free service is given: delivering an order ends in OrderRewards,
         * which calls this service, so injecting them would be a constructor loop.
         */
        private readonly ContainerInterface $container,
    ) {}

    /**
     * Gives the delivered order every gift still due; never throws. What could not be given stays due, for the task.
     * Tells nobody: the order's own message says its gifts, and sendServices() sends the free services after it.
     */
    public function give(Order $order): void
    {
        try {
            $this->giveDue($order);
        } catch (\Throwable $e) {
            $this->logger->error('The gifts of order {id} were not given: {message}', ['id' => $order->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * Sends the customer the free services the order's gifts gave, each as its delivery's card and once: one still being
     * delivered, or whose delivery failed (support's retry sends it), is not sent here. Called after the order's own
     * message; never throws.
     */
    public function sendServices(Order $order): void
    {
        if (!self::mayHave($order)) {
            return;
        }
        try {
            CurrentBot::run($order->shop(), function () use ($order): void {
                $gifts = OrderGift::query()
                    ->where('order_id', $order->id)
                    ->where('kind', GiftKind::Service->value)
                    ->where('status', OrderGiftStatus::Given->value)
                    ->whereNotNull('gift_order_id')
                    ->orderBy('id')
                    ->pluck('gift_order_id');
                foreach ($gifts as $id) {
                    $free = Order::query()->find($id);
                    $payment = $free?->status === OrderStatus::Fulfilled && !self::sent($free) ? $free->paidBy() : null;
                    if ($payment !== null) {
                        $this->notifier->paymentSettled($payment);
                    }
                }
            });
        } catch (\Throwable $e) {
            $this->logger->error('A free service order {id} came with was given but not sent: {message}', ['id' => $order->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * The current shop's gifts still due, as GiveGiftsTask takes them up, until `$until` (microtime): given now, their
     * customer told once (told()); given up on when the order was delivered GIVE_UP_DAYS ago, unless its server is frozen
     * (awaited()); closed when it was cancelled or refunded meanwhile. One whose order is not delivered yet waits for it.
     * One query says whose turn has come, however many wait.
     */
    public function resume(float $until): void
    {
        $due = Order::query()
            ->join('order_gifts', 'order_gifts.order_id', '=', 'orders.id')
            ->where('order_gifts.status', OrderGiftStatus::Due->value)
            ->whereIn('orders.status', [OrderStatus::Fulfilled->value, OrderStatus::Cancelled->value, OrderStatus::Refunded->value])
            ->orderBy('orders.id')
            ->withCasts(['tried_at' => 'datetime'])
            ->get(['orders.id', 'orders.status', 'orders.fulfilled_at', 'orders.updated_at', 'order_gifts.tried_at'])
            ->filter(static fn(Order $order): bool => $order->status !== OrderStatus::Fulfilled || self::ripe($order->getAttribute('tried_at'), $order))
            ->pluck('id')
            ->unique();
        foreach ($due as $id) {
            if (microtime(true) >= $until) {
                return;
            }
            try {
                $order = Order::query()->findOrFail($id);
                if ($order->status !== OrderStatus::Fulfilled) {
                    $this->db->transaction(static function () use ($order): void {
                        Order::query()->whereKey($order->id)->lockForUpdate()->value('id');
                        self::close($order);
                    }, Ledger::ATTEMPTS);

                    continue;
                }
                $given = $this->giveDue($order, resuming: true);
                if ($given !== []) {
                    $this->told($order, $given);
                }
            } catch (\Throwable $e) {
                Unreachable::rethrow($e);
                $this->logger->error('The gifts of order {id} were not given: {message}', ['id' => $id,'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /**
     * Whether support may ask for the order's gift again (again()): the order delivered, the gift one given on its own
     * (KINDS) and still due, or given up on — but once a prorated refund closed the order, only what is due still.
     */
    public static function mayGive(OrderGift $gift, Order $order): bool
    {
        return $order->status === OrderStatus::Fulfilled
            && in_array($gift->kind, self::KINDS, true)
            && ($gift->status === OrderGiftStatus::Due || ($gift->status === OrderGiftStatus::Void && $gift->reason === GiftVoid::Failed && $order->refunded_amount === null));
    }

    /**
     * Support's «دوباره بده»: gives a gift still due, or given up on, now, and tells the customer; answers it as it is
     * after. One that still cannot be given stands as it did.
     *
     * @throws GiftNotGivenException it is neither, its order is not delivered (any more) or was closed by a prorated
     *                               refund, or it cannot be given now
     */
    public function again(OrderGift $gift): OrderGift
    {
        return CurrentBot::run($gift->shop(), function () use ($gift): OrderGift {
            $order = $gift->order;
            $revived = $this->db->transaction(function () use ($gift, $order): bool {
                $held = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
                $gift->setRawAttributes(OrderGift::query()->whereKey($gift->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
                if ($held->status !== OrderStatus::Fulfilled || ($held->refunded_amount !== null && $gift->status === OrderGiftStatus::Void)) {
                    throw new GiftNotGivenException(GiftNotGivenException::ORDER_CLOSED);
                }
                if (!self::mayGive($gift, $held)) {
                    throw new GiftNotGivenException(GiftNotGivenException::NOT_WAITING);
                }

                return Transitions::move($gift, 'status', [OrderGiftStatus::Void], OrderGiftStatus::Due, ['reason' => null]);
            }, Ledger::ATTEMPTS);

            try {
                $given = $this->giveOne($gift, $order);
            } catch (\Throwable $e) {
                $this->triedNow($gift);
                if ($revived && Transitions::move($gift, 'status', [OrderGiftStatus::Due], OrderGiftStatus::Void, ['reason' => GiftVoid::Failed])) {
                    self::dropUnpaid($gift);
                }
                $this->logger->log(Rewards::failureLevel($e), 'Gift {gift} of order {id} was not given again: {message}', ['gift' => $gift->id, 'id' => $order->id, 'message' => $e->getMessage(), 'exception' => $e]);

                throw $e instanceof GiftNotGivenException ? $e : new GiftNotGivenException(match (true) {
                    !$e instanceof RewardUnavailableException => GiftNotGivenException::BROKE,
                    $e->getMessage() === RewardUnavailableException::SUSPENDED => GiftNotGivenException::SUSPENDED,
                    default => GiftNotGivenException::NO_SERVER,
                }, previous: $e);
            }
            if ($given) {
                $this->told($order, [$gift]);
            } elseif ($gift->status === OrderGiftStatus::Void) {
                throw new GiftNotGivenException(GiftNotGivenException::GONE);
            }

            return $gift;
        });
    }

    /**
     * Closes what an order that is delivered no more was still to be given: its gifts promised or due are void, a free
     * service's order made for one and not paid yet cancelled. Idempotent; inside the caller's transaction when it has
     * one (GiftRefunds), under its lock on the order.
     */
    public static function close(Order $order): void
    {
        self::closeAmong(OrderGift::query()->where('order_id', $order->id));
    }

    /**
     * Closes what orders a prorated refund settled (`refunded_amount`) were still to be given, but wallet credit: it came
     * off what the refund gave (Subscriptions\Services\RefundQuotes), so it is given all the same. A free service paid
     * already stands too, only its gift not marked given yet: the task marks it. In the refund's transaction, under its
     * locks on the orders.
     *
     * @param list<int> $orders
     */
    public static function settle(array $orders): void
    {
        if ($orders !== []) {
            self::closeAmong(OrderGift::query()->whereIn('order_id', $orders)->where(static fn(Builder $gift) => $gift->whereNull('kind')->orWhere('kind', '!=', GiftKind::Wallet->value)), paidStands: true);
        }
    }

    /** @param Builder<OrderGift> $gifts */
    private static function closeAmong(Builder $gifts, bool $paidStands = false): void
    {
        foreach ($gifts->whereIn('status', [OrderGiftStatus::Promised->value, OrderGiftStatus::Due->value])->orderBy('id')->lockForUpdate()->get() as $gift) {
            if ($paidStands && self::servicePaid($gift)) {
                continue;
            }
            self::dropUnpaid($gift);
            Transitions::move($gift, 'status', [OrderGiftStatus::Promised, OrderGiftStatus::Due], OrderGiftStatus::Void, ['reason' => GiftVoid::Closed]);
        }
    }

    /** Whether the free service's order made for the gift is paid and not given back, read under its lock. */
    public static function servicePaid(OrderGift $gift): bool
    {
        return $gift->gift_order_id !== null
            && in_array(Order::query()->whereKey($gift->gift_order_id)->lockForUpdate()->value('status')?->value, Order::KEPT, true);
    }

    /**
     * The gifts due of a delivered order, each given or left due for the next try — on a task's run (`$resuming`) only
     * those whose turn has come (ripe()), and given up on past GIVE_UP_DAYS, but for one that waits for a frozen server
     * (awaited()).
     *
     * @return list<OrderGift> Those given by this call
     */
    private function giveDue(Order $order, bool $resuming = false): array
    {
        if (!self::mayHave($order)) {
            return [];
        }

        return CurrentBot::run($order->shop(), function () use ($order, $resuming): array {
            $gifts = OrderGift::query()->where('order_id', $order->id)->where('status', OrderGiftStatus::Due->value)->orderBy('id')->get();
            $given = [];
            foreach (self::KINDS as $kind) {
                foreach ($gifts->where('kind', $kind) as $gift) {
                    if ($resuming && !self::ripe($gift->tried_at, $order)) {
                        continue;
                    }
                    if ($this->tryOne($gift, $order)) {
                        $given[] = $gift;
                    } elseif ($resuming && self::overdue($order) && !$this->awaited($gift)) {
                        $this->giveUp($gift, $order);
                    }
                }
            }
            if ($gifts->isNotEmpty()) {
                // Read again by whoever shows the order next: what it held is as it was before.
                $order->unsetRelation('gifts');
            }

            return $given;
        });
    }

    /** giveOne(), a failure logged and noted on the gift (`tried_at`): the next try waits longer. */
    private function tryOne(OrderGift $gift, Order $order): bool
    {
        try {
            return $this->giveOne($gift, $order);
        } catch (\Throwable $e) {
            $this->logger->log(Rewards::failureLevel($e), 'Gift {gift} ({kind}) of order {id} could not be given now: {message}', [
                'gift' => $gift->id,
                'kind' => $gift->kind->value ?? '',
                'id' => $order->id,
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
            $this->triedNow($gift);

            return false;
        }
    }

    /** Notes when the gift, still due, was last tried. */
    private function triedNow(OrderGift $gift): void
    {
        OrderGift::query()->whereKey($gift->id)->where('status', OrderGiftStatus::Due->value)->update(['tried_at' => now()]);
    }

    /**
     * Gives the gift due, once: true when this call did; false when another process did first, the order is delivered no
     * more, or what it gives is gone for good (void then).
     *
     * @throws RewardUnavailableException it cannot be given now: no server delivers the service, or the shop is suspended
     * @throws \Throwable what broke: nothing was given, or a free service's order is made and not paid yet
     */
    private function giveOne(OrderGift $gift, Order $order): bool
    {
        if ($gift->kind !== GiftKind::Wallet && !$order->shop()->sellsNow()) {
            throw new RewardUnavailableException(RewardUnavailableException::SUSPENDED);
        }

        return match ($gift->kind) {
            GiftKind::Wallet => $this->credit($gift, $order),
            GiftKind::Code => $this->code($gift, $order),
            GiftKind::Service => $this->service($gift, $order),
            default => throw new \LogicException("Gift #{$gift->id} is part of its order's own service."),
        };
    }

    /**
     * Wallet credit, its amount cut to what is left of what the order was paid after its other wallet gifts and its
     * cashback (nothing left: void) — the amount the gift says from then on.
     */
    private function credit(OrderGift $gift, Order $order): bool
    {
        return $this->db->transaction(function () use ($gift, $order): bool {
            $held = self::claimed($gift, $order);
            if ($held === null) {
                return false;
            }
            $others = OrderGift::query()->where('order_id', $order->id)->whereKeyNot($gift->id)->where('kind', GiftKind::Wallet->value)->where('status', OrderGiftStatus::Given->value)->sum('amount');
            $room = Money::subtract(Money::subtract(Cashback::paid($held), (string) $others), Cashback::standing($held));
            $amount = Money::normalize($gift->amount ?? '0');
            $amount = Money::compare($room, $amount) < 0 ? $room : $amount;
            if (!Money::isPositive($amount)) {
                self::gone($gift);

                return false;
            }
            $this->wallet->credit($held->user, $amount, sprintf(self::LINE, $order->id));

            return self::given($gift, ['amount' => $amount, 'worth' => $amount]);
        }, Ledger::ATTEMPTS);
    }

    /** A discount code made for the customer, or for a friend of theirs (DiscountCodes::gift()), good from now. */
    private function code(OrderGift $gift, Order $order): bool
    {
        return $this->db->transaction(function () use ($gift, $order): bool {
            $held = self::claimed($gift, $order);
            if ($held === null) {
                return false;
            }
            $code = $this->codes->gift($held->user, $order->id, $gift->percent, $gift->amount ?? '0', $gift->max_amount, $gift->code_days ?? self::CODE_DAYS, $gift->code_for_friend);

            return self::given($gift, ['discount_code_id' => $code->id]);
        }, Ledger::ATTEMPTS);
    }

    /**
     * A free service: its order — made once, its number kept with the gift — paid and delivered; given once it is paid,
     * whatever its delivery came to.
     */
    private function service(OrderGift $gift, Order $order): bool
    {
        $free = $this->freeOrder($gift, $order);
        if ($free === null) {
            return false;
        }
        if ($free->status === OrderStatus::Pending) {
            $this->rewards()->settleFree($free);
        }

        return match ($free->status) {
            OrderStatus::Paid, OrderStatus::Processing, OrderStatus::Fulfilled, OrderStatus::Failed => self::given($gift),
            // Taken back by support before the gift said it was given.
            OrderStatus::Refunded => Transitions::move($gift, 'status', [OrderGiftStatus::Due], OrderGiftStatus::TakenBack) && false,
            OrderStatus::Pending, OrderStatus::Cancelled => throw new \RuntimeException("The free service's order #{$free->id} was not paid ({$free->status->value})."),
        };
    }

    /**
     * The gift's own order: the one made for it, or — none yet, or cancelled unpaid since — a new one on the first server
     * that delivers the plan now, its number written on the gift in the same transaction. Null when the gift is due no
     * more, or its plan is gone (void).
     *
     * @throws RewardUnavailableException no server delivers it now
     */
    private function freeOrder(OrderGift $gift, Order $order): ?Order
    {
        $made = self::liveOrder($gift);
        if ($made !== null) {
            return $made;
        }
        $plan = $gift->plan()->first();
        if ($plan === null || $plan->hidden_by_owner || $plan->isUsage()) {
            $this->db->transaction(static function () use ($gift, $order): void {
                if (self::claimed($gift, $order) !== null) {
                    self::gone($gift);
                }
            }, Ledger::ATTEMPTS);

            return null;
        }
        $server = $this->rewards()->serverFor($plan, promised: true);

        return $this->db->transaction(function () use ($gift, $order, $plan, $server): ?Order {
            $held = self::claimed($gift, $order);
            if ($held === null) {
                return null;
            }
            $made = self::liveOrder($gift);
            if ($made !== null) {
                return $made;
            }
            $free = $this->container->get(OrderService::class)->openGift($held->user, $plan, $server);
            $gift->update(['gift_order_id' => $free->id]);

            return $free;
        }, Ledger::ATTEMPTS);
    }

    /** The free service's order made for the gift, unless none was or it was cancelled unpaid. */
    private static function liveOrder(OrderGift $gift): ?Order
    {
        $order = $gift->gift_order_id === null ? null : Order::query()->find($gift->gift_order_id);

        return $order?->status === OrderStatus::Cancelled ? null : $order;
    }

    /**
     * The order and then the gift locked, in the caller's transaction, each read as it is now: the order — null when it
     * is delivered no more, or the gift due no more (given by another process meanwhile).
     */
    private static function claimed(OrderGift $gift, Order $order): ?Order
    {
        $held = Order::query()->whereKey($order->id)->lockForUpdate()->first();
        $now = OrderGift::query()->whereKey($gift->id)->lockForUpdate()->first();
        if ($now !== null) {
            $gift->setRawAttributes($now->getAttributes(), true);
        }

        return $held?->status === OrderStatus::Fulfilled && $now?->status === OrderGiftStatus::Due ? $held : null;
    }

    /** @param array<string, mixed> $attributes */
    private static function given(OrderGift $gift, array $attributes = []): bool
    {
        return Transitions::move($gift, 'status', [OrderGiftStatus::Due], OrderGiftStatus::Given, ['given_at' => now()] + $attributes);
    }

    private static function gone(OrderGift $gift): void
    {
        Transitions::move($gift, 'status', [OrderGiftStatus::Due], OrderGiftStatus::Void, ['reason' => GiftVoid::Gone]);
    }

    /**
     * Gives the gift up: void as failed, its free service's unpaid order cancelled, the report group told in the same
     * transaction — unless it was given meanwhile, or its order refunded.
     */
    private function giveUp(OrderGift $gift, Order $order): void
    {
        $this->db->transaction(function () use ($gift, $order): void {
            if (self::claimed($gift, $order) === null) {
                return;
            }
            self::dropUnpaid($gift);
            if (Transitions::move($gift, 'status', [OrderGiftStatus::Due], OrderGiftStatus::Void, ['reason' => GiftVoid::Failed])) {
                $this->reports->giftGivenUp($gift, $order);
            }
        }, Ledger::ATTEMPTS);
    }

    /** A free service's order made for the gift and not paid yet, cancelled: nothing pays it later. */
    private static function dropUnpaid(OrderGift $gift): void
    {
        $free = $gift->gift_order_id === null ? null : Order::query()->find($gift->gift_order_id);
        if ($free !== null) {
            Transitions::move($free, 'status', [OrderStatus::Pending], OrderStatus::Cancelled, ['notes' => self::NOTE_DROPPED]);
        }
    }

    /**
     * Whether the task's turn for a gift has come: some minutes after the delivery the first time, then as long after its
     * last try (`$tried`) as that try was after the delivery — each wait twice the one before —, WAIT_MINUTES at most.
     */
    private static function ripe(?Carbon $tried, Order $order): bool
    {
        $delivered = self::deliveredAt($order);
        if ($tried === null) {
            return $delivered->lte(now()->subMinutes(self::FIRST_MINUTES));
        }
        $wait = min(self::WAIT_MINUTES, max(1, (int) $delivered->diffInMinutes($tried)));

        return $tried->lte(now()->subMinutes($wait));
    }

    private static function overdue(Order $order): bool
    {
        return self::deliveredAt($order)->lte(now()->subDays(self::GIVE_UP_DAYS));
    }

    /** Whether the gift is a free service a frozen server of its plan gives once it runs again (Rewards::awaited()). */
    private function awaited(OrderGift $gift): bool
    {
        $plan = $gift->kind === GiftKind::Service ? $gift->plan()->first() : null;

        return $plan !== null && $this->rewards()->awaited($plan);
    }

    private static function deliveredAt(Order $order): Carbon
    {
        return $order->fulfilled_at ?? $order->updated_at ?? now();
    }

    /**
     * Tells the customer what came after the order's own message: wallet credit and codes in one notice, each free
     * service by its own card (sendServices()).
     *
     * @param list<OrderGift> $given
     */
    private function told(Order $order, array $given): void
    {
        $others = array_values(array_filter($given, static fn(OrderGift $gift): bool => $gift->kind !== GiftKind::Service));
        try {
            if ($others !== []) {
                $this->notifier->purchaseGifts($order, $others);
            }
        } catch (\Throwable $e) {
            $this->logger->error('The gifts of order {id} were given but not told: {message}', ['id' => $order->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
        if (count($others) < count($given)) {
            $order->unsetRelation('gifts');
            $this->sendServices($order);
        }
    }

    /** Whether the free service's card was sent already: its notice is kept before it is sent. */
    private static function sent(Order $free): bool
    {
        return Notification::query()
            ->where('user_id', $free->user_id)
            ->where('type', NoticeType::PaymentSettled->value)
            ->where('subject_type', NoticeSubject::Order->value)
            ->where('subject_id', $free->id)
            ->exists();
    }

    /** Whether the order may have gifts (OrderGifts::mayHave()) — asked without a query: none when they were read already and are none. */
    private static function mayHave(Order $order): bool
    {
        return OrderGifts::mayHave($order) && !($order->relationLoaded('gifts') && $order->gifts->isEmpty());
    }

    private function rewards(): Rewards
    {
        return $this->container->get(Rewards::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Orders\Tasks;

use App\Core\Database\KeyedRequests;
use App\Core\Database\Unreachable;
use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Bots\CurrentBot;
use App\Modules\Discounts\Services\DiscountCodes;
use App\Modules\Discounts\Services\DiscountSettings;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\RequestKey;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Deposit;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Services\PaymentService;
use App\Modules\Payments\Services\Receipts;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * Drops unpaid orders nobody touched for the owner's minutes (ScheduleSettings::orderMinutes(), two days by default),
 * quietly (PaymentService::expire()) — at this task's first run after they passed —; an order made with a discount code,
 * or promised a gift only so many orders in all may have (Rewards\Models\GiftOffer::$max_uses; a cap for each customer
 * keeps nothing from others), goes sooner, once the hold is over (DiscountSettings::holdMinutes()), which frees the use
 * it took. An order one of whose payments may still settle is never dropped meanwhile (Order::expirable(),
 * Payment::keepsOrder()): its money with support — a receipt in review, a card transfer taken in support's private chat,
 * an online payment held for support, a bank deposit held for a blocked customer —, money in at its gateway not settled
 * yet, or an online page the shop still asks its gateway about (open, closed within the owner's late hours, or still
 * pending with its last ask due) — except a renewal or an extra whose service changed hands since
 * (Order::serviceChangedHands()): no money can buy it, so only an open page keeps it, as PaymentService::expire() judges
 * it (changedHands()). Also forgets request keys older than RequestKey::KEEP_DAYS — those of requests that are no order's
 * too (KeyedRequests::prune()) — and bank SMS older than Deposit::KEEP_DAYS, the pictures of refused website receipts of orders dropped unpaid or with their service handed on,
 * as old (pruneReceipts()), and the discount codes orders gave that ended weeks ago unused
 * (DiscountCodes::pruneGifted()). Runs every INTERVAL_MINUTES by default (the owner's «زمان‌بندی کارها») in every shop.
 */
final class ExpireOrdersTask implements Task
{
    /** How often it runs, by default. */
    public const INTERVAL_MINUTES = 10;

    /** `orders.notes` of an order made with a code, dropped as the code's hold ran out. */
    public const NOTE_CODE_HOLD = 'مهلت استفاده از کد تخفیف تمام شد';

    /** `orders.notes` of an order holding a use of a limited gift, dropped as that hold ran out. */
    public const NOTE_GIFT_HOLD = 'مهلت پرداخت سفارشی که هدیه محدود داشت تمام شد';

    /** What an order dropped unpaid in time is noted with, whichever time ran out. */
    public const EXPIRED = [OrderService::NOTE_EXPIRED, self::NOTE_CODE_HOLD, self::NOTE_GIFT_HOLD];

    /** Days a run looks back past Deposit::KEEP_DAYS for receipt pictures to prune: a task stopped that long misses some. */
    private const PRUNE_SPAN_DAYS = 7;

    /** The most orders a run takes of each kind: far more than break at once, so those never keep the others waiting. */
    private const BATCH = 2_000;

    /** How many of them are read at a time. */
    private const LOADED = 100;

    public function __construct(
        private readonly PaymentService $payments,
        private readonly DiscountSettings $discounts,
        private readonly ScheduleSettings $schedule,
        private readonly Receipts $receipts,
        private readonly DiscountCodes $codes,
        private readonly KeyedRequests $requests,
        private readonly Budget $budget,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(): void
    {
        $idleSince = now()->subMinutes($this->schedule->orderMinutes());
        [$late, $review] = [$this->schedule->lateHours(), $this->schedule->reviewHours()];
        $until = $this->budget->deadline();

        $this->dropEach(Order::expirable($late, $review), $idleSince, $until, static fn(): string => OrderService::NOTE_EXPIRED);
        $this->dropEach(self::changedHands(Order::expirable(0, 0)), $idleSince, $until, static fn(): string => OrderService::NOTE_EXPIRED);

        $hold = $this->discounts->holdMinutes();
        if ($hold > 0) {
            $holding = Order::expirable($late, $review)->where(static fn(Builder $held) => $held
                ->whereNotNull('discount_code_id')
                ->orWhereHas('gifts', static fn(Builder $gift) => $gift
                    ->where('capped', true)
                    ->where('status', OrderGiftStatus::Promised->value)
                    ->whereHas('offer', static fn(Builder $offer) => $offer->whereNotNull('max_uses'))));
            $this->dropEach($holding, now()->subMinutes($hold), $until, static fn(Order $order): string => $order->discount_code_id !== null ? self::NOTE_CODE_HOLD : self::NOTE_GIFT_HOLD);
        }

        RequestKey::query()->where('created_at', '<', now()->subDays(RequestKey::KEEP_DAYS))->delete();
        $this->requests->prune(CurrentBot::id());
        Deposit::query()->where('created_at', '<', now()->subDays(Deposit::KEEP_DAYS))->delete();
        $this->pruneReceipts();
        $this->codes->pruneGifted();
    }

    /**
     * Those of `$orders` untouched since `$since`, the oldest first, BATCH at most and until `$until` (Budget::now()): what a
     * long backlog leaves is the next run's.
     *
     * @param Builder<Order> $orders
     * @param \Closure(Order): string $note
     */
    private function dropEach(Builder $orders, \DateTimeInterface $since, float $until, \Closure $note): void
    {
        $ids = $orders->where('updated_at', '<=', $since)->orderBy('updated_at')->orderBy('id')->limit(self::BATCH)->pluck('id')->all();
        foreach (array_chunk($ids, self::LOADED) as $chunk) {
            foreach (Order::query()->whereKey($chunk)->orderBy('updated_at')->orderBy('id')->get() as $order) {
                $this->drop($order, $since, $note($order));
                if (Budget::now() >= $until) {
                    return;
                }
            }
        }
    }

    /** One order dropped (PaymentService::expire()); one that breaks is logged, stays, and stops no other. */
    private function drop(Order $order, \DateTimeInterface $since, string $note): void
    {
        try {
            $this->payments->expire($order, $since, $note);
        } catch (\Throwable $e) {
            Unreachable::rethrow($e);
            $this->logger->error('Unpaid order {id} could not be dropped: {message}', ['id' => $order->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * `$orders` that are a renewal or an extra of a service handed to another customer since (Order::serviceChangedHands()
     * in SQL): the late-hours keep is no reason to hold them (PaymentService::expire()).
     *
     * @param Builder<Order> $orders
     * @return Builder<Order>
     */
    private static function changedHands(Builder $orders): Builder
    {
        $forService = array_values(array_map(static fn(OrderType $type): string => $type->value, array_filter(OrderType::cases(), static fn(OrderType $type): bool => $type->forService())));

        return $orders->whereIn('type', $forService)
            ->whereHas('subscription', static fn(Builder $service) => $service->whereColumn('subscriptions.user_id', '!=', 'orders.user_id'));
    }

    /**
     * The pictures of refused website receipts whose order was dropped unpaid or with its service handed on
     * (PaymentService::expire() keeps them: what support refused, maybe why they blocked its customer), once
     * Deposit::KEEP_DAYS old — as long as the bank SMS they could be matched with are kept. The payment keeps its
     * `receipt_path`, so the panels say the file is gone.
     */
    private function pruneReceipts(): void
    {
        $old = now()->subDays(Deposit::KEEP_DAYS);
        $paths = Payment::query()
            ->where('status', PaymentStatus::Cancelled->value)
            ->whereNotNull('receipt_path')
            ->where('updated_at', '<', $old)
            ->where('updated_at', '>=', $old->copy()->subDays(self::PRUNE_SPAN_DAYS))
            ->whereHas('order', static fn(Builder $order) => $order
                ->where('status', OrderStatus::Cancelled->value)
                ->whereIn('notes', [...self::EXPIRED, ServiceTransfers::NOTE_CANCELLED]))
            ->pluck('receipt_path')
            ->filter(static fn(mixed $path): bool => is_string($path))
            ->values()
            ->all();
        if ($paths !== []) {
            $this->receipts->discard(...$paths);
        }
    }
}

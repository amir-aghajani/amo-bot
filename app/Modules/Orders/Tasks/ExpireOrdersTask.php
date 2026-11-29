<?php

declare(strict_types=1);

namespace App\Modules\Orders\Tasks;

use App\Core\Scheduling\Task;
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
use App\Modules\Settings\Services\ScheduleSettings;
use App\Modules\Subscriptions\Services\ServiceTransfers;
use Illuminate\Database\Eloquent\Builder;

/**
 * Drops unpaid orders nobody touched for the owner's minutes (ScheduleSettings::orderMinutes(), two days by default),
 * quietly (PaymentService::expire()) — at this task's first run after they passed —; an order made with a discount code
 * goes sooner, once the code's hold is over (DiscountSettings::holdMinutes()), which frees its use. An order one of whose
 * payments may still settle is never dropped meanwhile (Order::expirable(), Payment::keepsOrder()): its money with
 * support — a receipt in review, a card transfer taken in support's private chat, an online payment held for support, a
 * bank deposit held for a blocked customer —, money in at its gateway not settled yet, or an online page the shop still
 * asks its gateway about (open, closed within the owner's late hours, or still pending with its last ask due) — except a
 * renewal or an extra whose service changed hands since (Order::serviceChangedHands()): no money can buy it, so only an
 * open page keeps it, as PaymentService::expire() judges it (changedHands()). Also forgets request keys older than
 * RequestKey::KEEP_DAYS and bank SMS older than Deposit::KEEP_DAYS, and the pictures of refused website receipts of
 * orders dropped unpaid or with their service handed on, as old (pruneReceipts()). Runs every INTERVAL_MINUTES by default
 * (the owner's «زمان‌بندی کارها») in every shop.
 */
final class ExpireOrdersTask implements Task
{
    /** How often it runs, by default. */
    public const INTERVAL_MINUTES = 10;

    /** `orders.notes` of an order made with a code, dropped as the code's hold ran out. */
    public const NOTE_CODE_HOLD = 'مهلت استفاده از کد تخفیف تمام شد';

    /** Days a run looks back past Deposit::KEEP_DAYS for receipt pictures to prune: a task stopped that long misses some. */
    private const PRUNE_SPAN_DAYS = 7;

    public function __construct(
        private readonly PaymentService $payments,
        private readonly DiscountSettings $discounts,
        private readonly ScheduleSettings $schedule,
        private readonly Receipts $receipts,
    ) {}

    public function run(): void
    {
        $idleSince = now()->subMinutes($this->schedule->orderMinutes());
        [$late, $review] = [$this->schedule->lateHours(), $this->schedule->reviewHours()];

        foreach (Order::expirable($late, $review)->where('updated_at', '<=', $idleSince)->get() as $order) {
            $this->payments->expire($order, $idleSince);
        }
        foreach (self::changedHands(Order::expirable(0, 0))->where('updated_at', '<=', $idleSince)->get() as $order) {
            $this->payments->expire($order, $idleSince);
        }

        $hold = $this->discounts->holdMinutes();
        if ($hold > 0) {
            $heldSince = now()->subMinutes($hold);
            foreach (Order::expirable($late, $review)->whereNotNull('discount_code_id')->where('updated_at', '<=', $heldSince)->get() as $order) {
                $this->payments->expire($order, $heldSince, self::NOTE_CODE_HOLD);
            }
        }

        RequestKey::query()->where('created_at', '<', now()->subDays(RequestKey::KEEP_DAYS))->delete();
        Deposit::query()->where('created_at', '<', now()->subDays(Deposit::KEEP_DAYS))->delete();
        $this->pruneReceipts();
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
                ->whereIn('notes', [OrderService::NOTE_EXPIRED, self::NOTE_CODE_HOLD, ServiceTransfers::NOTE_CANCELLED]))
            ->pluck('receipt_path')
            ->filter(static fn(mixed $path): bool => is_string($path))
            ->values()
            ->all();
        if ($paths !== []) {
            $this->receipts->discard(...$paths);
        }
    }
}

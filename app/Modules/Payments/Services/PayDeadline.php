<?php

declare(strict_types=1);

namespace App\Modules\Payments\Services;

use App\Modules\Discounts\Services\DiscountSettings;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\Payment;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\OrderGift;
use App\Modules\Settings\Services\ScheduleSettings;
use App\Support\LocalTime;
use App\Support\Persian;
use Illuminate\Support\Carbon;

/**
 * Until when an unpaid order may still be paid: the moment the idle checkout's expiry may drop it (Orders\Tasks\
 * ExpireOrdersTask) — the shop's «مهلت سفارش پرداخت‌نشده» (ScheduleSettings::orderMinutes()) after it or one of its open
 * payments was last touched, as PaymentService::expire() judges idleness, or a discount code's or a limited gift's hold
 * sooner. None while nothing drops it: while one of its payments may still settle (Payment::keepsOrder() — a receipt in
 * review, a transfer taken in support's private chat, an online payment held for support, with money in at its gateway,
 * or whose page the shop still asks about). The task runs every few minutes, so the drop comes up to that much later. The
 * Store API presents it (`pay_until`, while still ahead); the bot's card invoice and «یادآوری پرداخت» show it while it is
 * within a day.
 */
final class PayDeadline
{
    /** How near the deadline is when the bot's invoice shows it: a day. */
    public const SOON_MINUTES = 24 * 60;

    public function __construct(
        private readonly ScheduleSettings $schedule,
        private readonly DiscountSettings $discounts,
    ) {}

    /** The order's deadline; null for an order that is not pending, or that nothing drops meanwhile. Reads its payments with their methods. */
    public function of(Order $order): ?Carbon
    {
        if ($order->status !== OrderStatus::Pending || $order->updated_at === null) {
            return null;
        }
        $idle = $order->updated_at;
        [$late, $review] = [$this->schedule->lateHours(), $this->schedule->reviewHours()];
        foreach ($order->payments as $payment) {
            if ($payment->keepsOrder($late, $review)) {
                return null;
            }
            if ($payment->status->isOpen() && $payment->updated_at !== null && $payment->updated_at->gt($idle)) {
                $idle = $payment->updated_at;
            }
        }
        $minutes = $this->schedule->orderMinutes();
        $hold = $this->discounts->holdMinutes();
        if ($hold > 0 && $hold < $minutes && self::holdsUse($order)) {
            $minutes = $hold;
        }

        return $idle->copy()->addMinutes($minutes);
    }

    /** Whether the unpaid order holds a use others may take: its discount code's, or that of a gift only so many orders in all may have. */
    private static function holdsUse(Order $order): bool
    {
        return $order->discount_code_id !== null
            || $order->loadMissing('gifts')->gifts
                ->filter(static fn(OrderGift $gift): bool => $gift->capped && $gift->status === OrderGiftStatus::Promised)
                ->loadMissing('offer')
                ->contains(static fn(OrderGift $gift): bool => $gift->offer?->max_uses !== null);
    }

    /**
     * of(), while it is still ahead and at most SOON_MINUTES away — what the bot's card invoice shows; null otherwise. One
     * already past is never shown: the expiry drops the order at its next run.
     */
    public function soon(Order $order): ?Carbon
    {
        $until = $this->of($order);

        return $until !== null && $until->isFuture() && $until->lte(now()->addMinutes(self::SOON_MINUTES)) ? $until : null;
    }

    /**
     * A deadline within a day in the customer's words, on the shop's clock with Persian digits: «ساعت ۱۴:۳۰» today,
     * «فردا ساعت ۱۴:۳۰» on the next calendar day there — any later day by its date (Persian::date()), as one under 24
     * hours away may be across a night the clocks go forward.
     */
    public static function words(\DateTimeInterface $until): string
    {
        $day = LocalTime::midnight($until);
        $time = 'ساعت ' . Persian::digits(LocalTime::of($until)->format('H:i'));

        return match (true) {
            $day->lte(LocalTime::midnight()) => $time,
            $day->lte(LocalTime::midnight(days: 1)) => 'فردا ' . $time,
            default => Persian::date($until) . '، ' . $time,
        };
    }
}

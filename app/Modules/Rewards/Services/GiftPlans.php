<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Modules\Catalog\Contracts\GivesPlans;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use App\Modules\Rewards\Models\GiftOffer;
use App\Modules\Rewards\Models\OrderGift;
use App\Support\Persian;
use Illuminate\Database\Eloquent\Builder;

/**
 * The plans the shop's gift offers give a free service of («هدیه همراه خرید», those switched off too), and the free
 * services orders are promised still. One given is an order of its own, which points at the plan itself.
 */
final readonly class GiftPlans implements GivesPlans
{
    public function givenAs(Plan $plan): array
    {
        $places = [];
        $names = GiftOffer::query()
            ->whereHas('items', static fn(Builder $items) => $items->where('kind', GiftKind::Service)->where('plan_id', $plan->id))
            ->oldest('id')
            ->pluck('name')
            ->all();
        if ($names !== []) {
            $places[] = 'هدیه «' . implode('»، «', $names) . '» در «هدیه همراه خرید»';
        }
        $promised = self::promised($plan);
        if ($promised > 0) {
            $places[] = Persian::number($promised) . ' سفارش که سرویس رایگان این پلن را هدیه می‌گیرد';
        }

        return $places;
    }

    public function keepsPlan(): bool
    {
        return true;
    }

    /** How many orders neither cancelled nor refunded are to give a free service of the plan still — or, by a lucky box, may. */
    private static function promised(Plan $plan): int
    {
        $waiting = static fn(): Builder => OrderGift::query()
            ->whereIn('status', [OrderGiftStatus::Promised, OrderGiftStatus::Due])
            ->whereIn('order_id', Order::query()->select('id')->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Refunded]));

        $orders = array_fill_keys($waiting()->where('kind', GiftKind::Service)->where('plan_id', $plan->id)->pluck('order_id')->all(), true);
        foreach ($waiting()->whereNull('kind')->select(['id', 'order_id', 'options'])->lazyById() as $box) {
            if (in_array($plan->id, array_map(static fn(GiftLine $line): ?int => $line->planId, $box->boxLines()), true)) {
                $orders[$box->order_id] = true;
            }
        }

        return count($orders);
    }
}

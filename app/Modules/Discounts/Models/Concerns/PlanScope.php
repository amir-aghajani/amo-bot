<?php

declare(strict_types=1);

namespace App\Modules\Discounts\Models\Concerns;

use App\Modules\Discounts\Enums\CodeState;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which plans an offer of the shop holds for, and when — a discount code's, a sale's (DiscountScope), a gift offer's
 * (Rewards\Models\GiftOffer): the plans it names one by one (`plan_ids`) and the plan categories whose plans it holds for
 * (`category_ids`) — neither named, every plan —, and its window (`starts_at`, `ends_at`, null = open on that side) while
 * it is `enabled`.
 */
trait PlanScope
{
    /**
     * Whether it applies to an order of plan `$planId`, filed under category `$categoryId` as the plan is now: naming
     * neither plans nor categories, it holds for every plan; otherwise for a plan it names and for any plan in a category
     * it names — one moved there since too, one in a category switched off too. A service with no plan (null), or a plan
     * in no category, is reached by what names it alone.
     */
    public function takesPlan(?int $planId, ?int $categoryId): bool
    {
        if ($this->plan_ids === null && $this->category_ids === null) {
            return true;
        }

        return ($planId !== null && in_array($planId, $this->plan_ids ?? [], true))
            || ($categoryId !== null && in_array($categoryId, $this->category_ids ?? [], true));
    }

    /**
     * The shop's running now: switched on, started and not ended — windowState() active, as a query.
     *
     * @return Builder<static>
     */
    public static function running(): Builder
    {
        $now = now()->utc();

        return static::query()
            ->where('enabled', true)
            ->where(static fn(Builder $query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->where(static fn(Builder $query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', $now));
    }

    /** How its switch and window stand now: off, not started, ended, or active. */
    public function windowState(): CodeState
    {
        $now = now();

        return match (true) {
            !$this->enabled => CodeState::Off,
            $this->starts_at !== null && $this->starts_at > $now => CodeState::Scheduled,
            $this->ends_at !== null && $this->ends_at <= $now => CodeState::Ended,
            default => CodeState::Active,
        };
    }
}

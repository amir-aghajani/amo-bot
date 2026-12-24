<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Services;

use App\Modules\Catalog\Contracts\GivesPlans;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Rewards\Enums\RewardKind;
use App\Modules\Rewards\Models\GiftCode;
use App\Modules\Rewards\Models\WheelPrize;
use App\Support\Persian;

/**
 * The plans the shop's rewards give: the nightly draw's prize, the wheel's slices (switched off too), and the gift codes
 * still to be taken. What was won or taken is given already: its order points at the plan.
 */
final readonly class PrizePlans implements GivesPlans
{
    public function __construct(private LotterySettings $lottery) {}

    public function givenAs(Plan $plan): array
    {
        $places = [];
        if ($this->lottery->prize()?->plan?->id === $plan->id) {
            $places[] = 'جایزه «قرعه‌کشی شبانه»';
        }
        $slices = WheelPrize::query()->where('kind', RewardKind::Plan)->where('plan_id', $plan->id)->oldest('sort')->oldest('id')->pluck('label')->all();
        if ($slices !== []) {
            $places[] = 'جایزه «' . implode('»، «', $slices) . '» در «گردونه شانس»';
        }
        $codes = GiftCode::usable()->where('plan_id', $plan->id)->count();
        if ($codes > 0) {
            $places[] = Persian::number($codes) . ' کد استفاده‌نشده در «کدهای هدیه»';
        }

        return $places;
    }

    public function keepsPlan(): bool
    {
        return false;
    }
}

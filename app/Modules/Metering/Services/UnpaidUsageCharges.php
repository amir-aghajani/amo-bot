<?php

declare(strict_types=1);

namespace App\Modules\Metering\Services;

use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Contracts\UnpaidUsage;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Collection;

/**
 * The traffic a customer's metered services used and the meter has not charged yet (`meter_unbilled_bytes`), charged
 * before money leaves their wallet another way (Users' UnpaidUsage). Only what was read already: no panel is asked. The
 * charge is the meter's own (Meter::settle()), and what it does to a service is the meter's too: one its wallet pays for
 * no more is switched off, and its customer told, by the next minute's run (Tasks\MeterUsageTask).
 */
final class UnpaidUsageCharges implements UnpaidUsage
{
    public function __construct(
        private readonly Meter $meter,
        private readonly UsageWarnings $warnings,
    ) {}

    public function owed(User $customer): string
    {
        $owed = '0';
        foreach (self::owing($customer) as $service) {
            $owed = Money::add($owed, Meter::owes($service));
        }

        return $owed;
    }

    /** All of them charged first, then their customer reminded of a wallet that runs low, as the meter's minute does. */
    public function charge(User $customer): void
    {
        $charged = [];
        foreach (self::owing($customer) as $service) {
            if ($this->meter->settle($service, forced: true) !== null) {
                $charged[] = $service;
            }
        }
        foreach ($charged as $service) {
            $this->warnings->check($service);
        }
    }

    /**
     * The customer's metered services that owe a Toman or more, whatever their state: what is left under a Toman waits
     * for the next charge, and locks no row meanwhile.
     *
     * @return Collection<int, Subscription>
     */
    private static function owing(User $customer): Collection
    {
        return Subscription::acrossShops()
            ->where('user_id', $customer->id)
            ->where('metered', true)
            ->where('meter_unbilled_bytes', '>', 0)
            ->with('plan')
            ->orderBy('id')
            ->get()
            ->filter(static fn(Subscription $service): bool => Money::isPositive(Meter::owes($service)));
    }
}

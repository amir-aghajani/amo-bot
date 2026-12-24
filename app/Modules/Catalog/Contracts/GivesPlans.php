<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Contracts;

use App\Modules\Catalog\Models\Plan;

/**
 * A part of the shop that gives a plan free as a prize or a gift: the referral program's reward, the nightly draw, the
 * wheel's slices, the gift codes, the gifts that come with a purchase. A plan promised so stays by the term — one its
 * customer's wallet pays as it is used is nothing to give —, so PlanService asks each of them before it turns a plan to
 * «پرداخت به ازای مصرف», and those that keep their plan (keepsPlan()) before it deletes one. Catalog owns this interface
 * and the modules that give implement it (the container's list of them), so Catalog names none of them (LayersTest holds
 * it).
 */
interface GivesPlans
{
    /**
     * Where the current shop — the plan's — gives this plan, in the owner's words, as its screens name it: a list a refusal
     * joins; none when it gives it nowhere. A program switched off counts while it names the plan: switched on, it gives it.
     *
     * @return list<string>
     */
    public function givenAs(Plan $plan): array;

    /**
     * Whether a plan given here cannot be deleted: an order was promised its service. A prize is promised to nobody yet —
     * once its plan is deleted it is given no more.
     */
    public function keepsPlan(): bool;
}

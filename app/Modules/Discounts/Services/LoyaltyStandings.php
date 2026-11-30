<?php

declare(strict_types=1);

namespace App\Modules\Discounts\Services;

use App\Modules\Discounts\Models\LoyaltyTier;
use App\Modules\Orders\Models\Order;
use App\Modules\Users\Contracts\CustomerTiers;
use App\Modules\Users\Models\CustomerGroup;
use App\Modules\Users\Models\User;
use App\Support\Input;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The users table's loyalty tiers (Users' CustomerTiers), by the rule Loyalty puts one customer on a tier: what they spent
 * (Order::spending(), each order at what it kept) reaching the tier's threshold and not the next one's; none for one who
 * goes without the perks (Perks). A page's rows read what they spent in one query; the filter is SQL, so it narrows the
 * list's total as the other filters do.
 */
final class LoyaltyStandings implements CustomerTiers
{
    public function __construct(
        private readonly Loyalty $loyalty,
        private readonly DiscountSettings $settings,
    ) {}

    public function tiersOf(array $users): array
    {
        $ids = array_map(static fn(User $user): int => $user->id, $users);
        $tiers = $ids === [] ? [] : $this->loyalty->tiers();
        if ($tiers === []) {
            return array_fill_keys($ids, null);
        }

        $orders = Order::spending()->toBase();
        // Each order at what it kept (Order::keptAmount()), as Loyalty::spent() counts it.
        $spent = $orders->selectRaw('user_id, SUM(' . Order::keptAmount($orders->getGrammar()) . ') AS spent')->whereIn('user_id', $ids)->groupBy('user_id')->pluck('spent', 'user_id');
        $perks = $this->settings->agentsWithoutPerks();

        $refs = [];
        foreach ($users as $user) {
            $sum = $spent[$user->id] ?? null;
            $tier = $perks && self::paysAgentPrices($user) ? null : Loyalty::tierFor(Money::normalize(is_numeric($sum) ? (string) $sum : '0'), $tiers);
            $refs[$user->id] = $tier === null ? null : ['id' => $tier->id, 'name' => $tier->name];
        }

        return $refs;
    }

    public function narrow(Builder $users, string $loyalty): void
    {
        if ($loyalty === self::NONE) {
            $this->narrowToNone($users);

            return;
        }
        $id = Input::integerOf($loyalty);
        if ($id === null || $id === 0) {
            return;
        }

        $tiers = $this->loyalty->tiers();
        foreach ($tiers as $at => $tier) {
            if ($tier->id === $id) {
                $this->narrowToTier($users, $tier, $tiers[$at + 1] ?? null);

                return;
            }
        }
        // A tier the shop does not have (deleted since the list was opened).
        $users->whereRaw('1 = 0');
    }

    /**
     * The customers on `$tier`: what they spent reached it and not `$next` (the tier above, null at the top), and they do
     * not go without the perks.
     *
     * @param Builder<User> $users
     */
    private function narrowToTier(Builder $users, LoyaltyTier $tier, ?LoyaltyTier $next): void
    {
        $key = $users->getModel()->getQualifiedKeyName();
        if (Money::isPositive($tier->min_spent)) {
            $users->whereIn($key, self::reached($tier->min_spent, $next?->min_spent));
        } elseif ($next !== null) {
            // A tier from nothing spent holds every customer below the next, those who bought nothing too.
            Money::isPositive($next->min_spent) ? $users->whereNotIn($key, self::reached($next->min_spent)) : $users->whereRaw('1 = 0');
        }
        if ($this->settings->agentsWithoutPerks()) {
            $users->whereNot(static fn(Builder $agents) => self::wherePaysAgentPrices($agents));
        }
    }

    /**
     * The customers on no tier: below the lowest threshold, or going without the perks. A shop without tiers: everyone.
     *
     * @param Builder<User> $users
     */
    private function narrowToNone(Builder $users): void
    {
        $lowest = $this->loyalty->tiers()[0] ?? null;
        if ($lowest === null) {
            return;
        }
        $below = Money::isPositive($lowest->min_spent);
        $withheld = $this->settings->agentsWithoutPerks();
        if (!$below && !$withheld) {
            $users->whereRaw('1 = 0');

            return;
        }

        $key = $users->getModel()->getQualifiedKeyName();
        $users->where(static function (Builder $none) use ($below, $withheld, $lowest, $key): void {
            if ($below) {
                $none->whereNotIn($key, self::reached($lowest->min_spent));
            }
            if ($withheld) {
                $none->orWhere(static fn(Builder $agents) => self::wherePaysAgentPrices($agents));
            }
        });
    }

    /**
     * The ids of the customers whose spending reached `$min` Toman (and not `$below`, when given), as a subquery: the
     * shop's spending orders grouped by customer once (not a subquery per customer), each at what it kept, the sum
     * rounded to the Rial as Money rounds the one Loyalty::spent() reads. The thresholds are cast: SQLite compares a sum
     * with a bound text as text.
     *
     * @return QueryBuilder Of `user_id`
     */
    private static function reached(string $min, ?string $below = null): QueryBuilder
    {
        $orders = Order::spending()->toBase();
        $kept = 'ROUND(SUM(' . Order::keptAmount($orders->getGrammar()) . '), 2)';
        $orders->select('user_id')->groupBy('user_id')->havingRaw("{$kept} >= CAST(? AS DECIMAL(16, 2))", [Money::normalize($min)]);

        return $below === null ? $orders : $orders->havingRaw("{$kept} < CAST(? AS DECIMAL(16, 2))", [Money::normalize($below)]);
    }

    /**
     * User::paysAgentPrices() as SQL: an agent, or in a «همکار» group (LoyaltyTiers counts its tiers' customers by it too).
     *
     * @param Builder<User> $users
     */
    public static function wherePaysAgentPrices(Builder $users): void
    {
        $users->whereNotNull($users->qualifyColumn('agency_level_id'))->orWhereHas('groups', static fn(Builder $groups) => $groups->where('agent_pricing', true));
    }

    /** User::paysAgentPrices(), read from the groups loaded with the row when they are (a page asks no query per row). */
    private static function paysAgentPrices(User $user): bool
    {
        if (!$user->relationLoaded('groups')) {
            return $user->paysAgentPrices();
        }

        return $user->isAgent() || $user->groups->contains(static fn(CustomerGroup $group): bool => $group->agent_pricing);
    }
}

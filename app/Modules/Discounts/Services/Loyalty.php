<?php

declare(strict_types=1);

namespace App\Modules\Discounts\Services;

use App\Modules\Discounts\Models\LoyaltyTier;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Users\Models\User;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;

/**
 * Loyalty tiers («سطح وفاداری»): what a customer spent in the shop (Order::spending()) puts them on the highest tier
 * whose threshold they reached. A tier gives a discount (one of the automatic discounts) and extra cashback (read by
 * Rewards\Services\Cashback). A shop with no tier has no loyalty program — there is no separate switch. One who goes
 * without the customers' perks (Perks) stands on no tier, as in a shop without them.
 */
final class Loyalty
{
    public function __construct(private readonly Perks $perks) {}

    /** What the customer spent in the shop, in Toman: each order at what it kept (Order::keptAmount()). */
    public function spent(User $user): string
    {
        return self::kept(Order::spending()->where('user_id', $user->id));
    }

    /**
     * spent() of many customers in one grouped query, by their id; one who spent nothing is left out.
     *
     * @param list<int>|null $userIds Null: every customer of the shop
     * @return array<int, numeric-string>
     */
    public static function spentBy(?array $userIds = null): array
    {
        $orders = Order::spending()->when($userIds !== null, static fn(Builder $query) => $query->whereIn('user_id', $userIds))->toBase();
        $spent = $orders->selectRaw('user_id, SUM(' . Order::keptAmount($orders->getGrammar()) . ') AS spent')->groupBy('user_id')->pluck('spent', 'user_id');

        return $spent->map(self::toman(...))->all();
    }

    /**
     * The shop's tiers, the lowest threshold first.
     *
     * @return list<LoyaltyTier>
     */
    public function tiers(): array
    {
        return LoyaltyTier::query()->orderBy('min_spent')->orderBy('id')->get()->all();
    }

    /**
     * The tiers `$user` can stand on: the shop's, or none for one without the perks (Perks).
     *
     * @return list<LoyaltyTier>
     */
    public function tiersFor(User $user): array
    {
        return $this->perks->withheld($user) ? [] : $this->tiers();
    }

    /**
     * The customer's tier now; null for none, no tier at all, or one without the perks (Perks). `$tiers`: the shop's
     * tiers, from a caller that already asked Perks about them (tiersFor() when left out). What they spent is read only
     * when there are tiers.
     *
     * @param list<LoyaltyTier>|null $tiers The lowest threshold first
     */
    public function tierOf(User $user, ?array $tiers = null): ?LoyaltyTier
    {
        $tiers ??= $this->tiersFor($user);

        return $tiers === [] ? null : self::tierFor($this->spent($user), $tiers);
    }

    /**
     * Where the customer stands — the bot's wallet screen, their page in the panels, the website: their tier (null for
     * none), what they spent, and the next tier up with what is missing to reach it (null at the top, or with no tiers).
     *
     * @return array{tier: array{id: int, name: string, discount_percent: int, cashback_percent: int}|null, spent: string, next: array{name: string, min_spent: string, missing: string}|null}
     */
    public function standing(User $user): array
    {
        $tiers = $this->tiersFor($user);
        $spent = $this->spent($user);
        $tier = self::tierFor($spent, $tiers);
        $next = self::nextFor($spent, $tiers);

        return [
            'tier' => $tier === null ? null : [
                'id' => $tier->id,
                'name' => $tier->name,
                'discount_percent' => $tier->discount_percent,
                'cashback_percent' => $tier->cashback_percent,
            ],
            'spent' => $spent,
            'next' => $next === null ? null : [
                'name' => $next->name,
                'min_spent' => Money::normalize($next->min_spent),
                'missing' => Money::subtract($next->min_spent, $spent),
            ],
        ];
    }

    /**
     * The tier this order's delivery moved its customer up to, or null. The customer's fulfilled orders delivered before
     * it (by `fulfilled_at`, then id) are counted without it and with it, so each crossing of a threshold belongs to
     * exactly one order and is never announced twice. Two deliveries crossing a threshold in the same second, the later id
     * committing first, each count without the other and announce nothing: a missed congratulation is preferred to a
     * repeated one. An order at no price moves nobody.
     */
    public function promotedBy(Order $order): ?LoyaltyTier
    {
        $fulfilled = $order->fulfilled_at;
        if ($fulfilled === null || !$order->spends() || !Money::isPositive($order->amount)) {
            return null;
        }
        $tiers = $this->tiersFor($order->user);
        if ($tiers === []) {
            return null;
        }

        $at = $fulfilled->copy()->utc();
        $before = self::kept(Order::query()
            ->where('user_id', $order->user_id)
            ->where('status', OrderStatus::Fulfilled->value)
            ->whereIn('type', Order::SPENDING)
            ->whereKeyNot($order->id)
            ->where(static fn(Builder $query) => $query
                ->where('fulfilled_at', '<', $at)
                ->orWhere(static fn(Builder $tie) => $tie->where('fulfilled_at', $at)->where('id', '<', $order->id))));

        $was = self::tierFor($before, $tiers);
        $now = self::tierFor(Money::add($before, $order->kept()), $tiers);

        return $now !== null && $now->id !== $was?->id ? $now : null;
    }

    /**
     * The orders of `$orders` added up at what each kept (Order::keptAmount()): a prorated refund's share no spending.
     *
     * @param Builder<Order> $orders
     */
    private static function kept(Builder $orders): string
    {
        return self::toman($orders->sum(new Expression(Order::keptAmount($orders->getQuery()->getGrammar()))));
    }

    /**
     * A sum as the database gave it — text on MySQL, a number on SQLite.
     *
     * @return numeric-string
     */
    private static function toman(mixed $sum): string
    {
        return Money::normalize(is_numeric($sum) ? $sum : 0);
    }

    /**
     * The next tier above `$spent`: the lowest threshold not reached yet; null at the top.
     *
     * @param list<LoyaltyTier> $tiers The lowest threshold first
     */
    public static function nextFor(string $spent, array $tiers): ?LoyaltyTier
    {
        foreach ($tiers as $tier) {
            if (Money::compare($spent, $tier->min_spent) < 0) {
                return $tier;
            }
        }

        return null;
    }

    /**
     * The tier `$spent` Toman puts a customer on: the highest threshold reached; null for none.
     *
     * @param list<LoyaltyTier> $tiers The lowest threshold first
     */
    public static function tierFor(string $spent, array $tiers): ?LoyaltyTier
    {
        $reached = null;
        foreach ($tiers as $tier) {
            if (Money::compare($spent, $tier->min_spent) >= 0) {
                $reached = $tier;
            }
        }

        return $reached;
    }
}

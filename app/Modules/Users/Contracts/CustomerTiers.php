<?php

declare(strict_types=1);

namespace App\Modules\Users\Contracts;

use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The customers' loyalty tiers («سطح وفاداری») as the users table shows and filters them. Users owns this interface and
 * Discounts' LoyaltyStandings implements it, so the dependency runs one way — Users names no discount (LayersTest holds
 * it). A tier is the one Discounts' Loyalty puts the customer on now: none for one who goes without the perks.
 */
interface CustomerTiers
{
    /** The filter's value for the customers on no tier. */
    public const NONE = 'none';

    /**
     * Each of `$users`' tier now, by user id — what they spent read in one query for them all; null for none.
     *
     * @param list<User> $users
     * @return array<int, array{id: int, name: string}|null>
     */
    public function tiersOf(array $users): array;

    /**
     * Narrows `$users` to the customers on the tier `$loyalty` names (its id), or on none (NONE). A tier the shop does not
     * have finds nobody; any other value narrows nothing.
     *
     * @param Builder<User> $users
     */
    public function narrow(Builder $users, string $loyalty): void;
}

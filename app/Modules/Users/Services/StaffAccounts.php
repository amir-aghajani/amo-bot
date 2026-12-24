<?php

declare(strict_types=1);

namespace App\Modules\Users\Services;

use App\Core\Database\Ledger;
use App\Modules\Bots\Models\Bot;
use App\Modules\Telegram\Admin\OwnerLinks;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Exceptions\AccountChangedException;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Which accounts hold a role in running a shop: its admins, the agents, a Telegram account linked as the owner, an
 * agent's own account in their bot. A role is kept on the account's row but was given to its Telegram account, which is
 * whom the bot seats (Telegram\Admin\AdminSeats): so while an account holds one its Telegram account never changes
 * through the website, and its other ways in only from a strong sign-in (docs/Security.md).
 */
final class StaffAccounts
{
    public function __construct(private readonly OwnerLinks $owners) {}

    public function holds(User $user): bool
    {
        return $user->isAdmin() || self::isAgent($user) || $this->isOwners($user) || $this->isAgentsOwn($user);
    }

    /** An agent now or once: on a level, or owning a bot — which is theirs again when their agency is. */
    public static function isAgent(User $user): bool
    {
        return $user->isAgent() || Bot::query()->where('user_id', $user->id)->exists();
    }

    /** Whether `$user` is a Telegram account linked as the owner (OwnerLinks), in the main bot. */
    public function isOwners(User $user): bool
    {
        return (int) $user->bot_id === Bot::MAIN && $user->telegram_id !== null && $this->owners->isOwner((int) $user->telegram_id);
    }

    /** Whether `$user` is the agent's own account in their bot (the one AdminSeats seats as the agent). */
    public function isAgentsOwn(User $user): bool
    {
        if ((int) $user->bot_id === Bot::MAIN || $user->telegram_id === null) {
            return false;
        }
        $agent = Bot::query()->find($user->bot_id)?->agent;

        return $agent !== null && $agent->telegram_id === $user->telegram_id;
    }

    /**
     * Give a role to `$user`, or take it: `$write`, database work alone, in a transaction with the account's row locked and
     * read again in place — the lock none() and a merge take too, so a role and a change of the account's ways in come one
     * after the other, and the later sees the earlier. A role goes to a Telegram account: on another than `$user` was read
     * with, nothing is written. (Whether an account without one may be given a role is not judged here.)
     *
     * @template T
     * @param \Closure(): T $write
     * @param-immediately-invoked-callable $write
     * @return T
     * @throws AccountChangedException 409 its Telegram account is another now, or gone
     * @throws ModelNotFoundException the account is gone: merged into another
     */
    public static function change(User $user, \Closure $write): mixed
    {
        $seen = $user->telegram_id;

        return $user->getConnection()->transaction(static function () use ($user, $seen, $write): mixed {
            $row = $user->newQueryWithoutScopes()->lockForUpdate()->findOrFail($user->id);
            if ($row->telegram_id !== $seen) {
                throw new AccountChangedException();
            }
            $user->setRawAttributes($row->getAttributes(), sync: true)->setRelations([]);

            return $write();
        }, Ledger::ATTEMPTS);
    }

    /**
     * Narrow a write of a way in to an account that holds no role on its row: one given while the request ran keeps the
     * account as it was. (The owner's and the agent's own seats go by the Telegram id itself, which no such write moves.)
     *
     * @param Builder<User> $users
     * @return Builder<User>
     */
    public static function none(Builder $users): Builder
    {
        return $users->where('role', '!=', UserRole::Admin->value)
            ->whereNull('agency_level_id')
            ->whereNotExists(static fn(QueryBuilder $bots) => $bots->from('bots')->whereColumn('bots.user_id', 'users.id'));
    }
}

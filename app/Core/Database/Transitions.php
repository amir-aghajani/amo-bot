<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Compare-and-swap for state columns (orders.status, payments.status): the move is one conditional
 * `UPDATE … WHERE id = ? AND status IN (from)`, so of two processes racing for the same transition —
 * an admin approving while the auto-approve timer fires, two tabs, two taps in webhook mode — exactly
 * one wins and the other learns it lost instead of acting twice. A row worked through over time by one
 * process at a time is a Lease's.
 *
 * The row's `updated_at` is its fence: the moment move() and reclaim() write on it is the one the model holds, so
 * whoever took the row can ask later whether it is still as they wrote it (ProvisioningService::touch()).
 */
final class Transitions
{
    /**
     * Move `$column` from one of `$from` to `$to`, writing `$attributes` in the same statement. True
     * when this call moved the row; false when another process got there first — the model is then
     * re-read so the caller sees the state that won. `$to` is never one of `$from`: a move that stays
     * where it is moves nothing.
     *
     * @param list<\BackedEnum> $from
     * @param array<string, mixed> $attributes
     */
    public static function move(Model $model, string $column, array $from, \BackedEnum $to, array $attributes = []): bool
    {
        $query = $model->newModelQuery()->whereIn($column, array_map(static fn(\BackedEnum $state): int|string => $state->value, $from));

        return self::write($model, $query, [$column => $to] + $attributes);
    }

    /**
     * Take over a claim whose owner died: the row is already in `$state` and nobody has touched it for
     * `$idleSeconds` (its updated_at is the fence — the winner's fresh timestamp shuts everyone else
     * out). True when this call took it.
     *
     * @param array<string, mixed> $attributes
     */
    public static function reclaim(Model $model, string $column, \BackedEnum $state, int $idleSeconds, array $attributes = []): bool
    {
        $query = $model->newModelQuery()
            ->where($column, $state->value)
            ->where($model->getUpdatedAtColumn(), '<=', $model->freshTimestamp()->subSeconds($idleSeconds));

        return self::write($model, $query, [$column => $state] + $attributes);
    }

    /**
     * Mark the row for something done once — `$column`, a moment, set to now while it is empty, or older than
     * `$before` (a window that has passed) — so of two processes about to tell a customer the same thing, one does.
     * True when this call set it; the model then holds the moment.
     */
    public static function claim(Model $model, string $column, ?\DateTimeInterface $before = null): bool
    {
        $now = $model->freshTimestamp();
        $claimed = $model->newModelQuery()
            ->whereKey($model->getKey())
            ->where(static function (Builder $query) use ($column, $before): void {
                $query->whereNull($column);
                if ($before !== null) {
                    $query->orWhere($column, '<', $before);
                }
            })
            ->update([$column => $now]) === 1;

        if ($claimed) {
            $model->setAttribute($column, $now)->syncOriginalAttribute($column);
        }

        return $claimed;
    }

    /**
     * @param Builder<Model> $query The row's conditions, besides its key
     * @param array<string, mixed> $attributes
     */
    private static function write(Model $model, Builder $query, array $attributes): bool
    {
        // Filling first lets the casts turn enums, dates and JSON into their storage form.
        $model->forceFill($attributes);
        $stamped = $model->getUpdatedAtColumn();
        if ($stamped !== null) {
            $model->setUpdatedAt($model->freshTimestamp());
            $attributes[$stamped] = true;
        }

        // Every attribute given is written, not only those the model holds otherwise: in a transaction tried again after
        // a deadlock (Ledger::ATTEMPTS) the model still holds the first try's move, which the rollback took back. So is
        // the model's own updated_at, in the second it was last written in too: left out, Eloquent's update() adds one it
        // reads a moment later, maybe of the next second, and the holder no longer knows its own claim.
        $changes = array_intersect_key($model->getAttributes(), $attributes) + $model->getDirty();
        $written = $query->whereKey($model->getKey())->update($changes) === 1;

        if ($written) {
            $model->syncOriginal();
        } else {
            self::reread($model);
        }

        return $written;
    }

    /**
     * The model as the row is now, the state that won. In a transaction MySQL may answer a plain read from a snapshot
     * taken before the winner's move, so there the row is read last by a locking read, which sees what is committed — by
     * its id, the row the lost update has just asked the lock of.
     */
    private static function reread(Model $model): void
    {
        $model->refresh();
        if ($model->getConnection()->transactionLevel() > 0) {
            $row = $model->newQueryWithoutScopes()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();
            $model->setRawAttributes($row->getAttributes(), true);
        }
    }
}

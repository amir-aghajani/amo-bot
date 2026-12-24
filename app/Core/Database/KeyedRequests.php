<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Exceptions\KeyReusedException;
use App\Core\Exceptions\RequestUnderWayException;
use App\Core\Exceptions\RequestUnsureException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The requests done once whose Idempotency-Key has no row of its own to be kept on (`keyed_requests`): days added to a
 * service, a message sent to a customer, a ticket opened, a batch of codes made. The first request with a key takes it by
 * the unique index; the same one again is answered by what the first came to (its outcome, 32 characters at most: an id, a
 * word), the same key with another request is refused. A request without a key (null) is simply done.
 *
 * Two ways, by what the work is:
 * - record(): database work alone. The key and the work are one transaction, so either both are there or neither.
 * - once(): work outside the database (a panel, Telegram). The key is taken first and let go when the work fails; when
 *   nobody can say whether it was done — a panel that did not answer, a process that died in it —, the same request again
 *   is refused with that, for a person to look before they send another.
 */
final class KeyedRequests
{
    /** How long a key is remembered; no client tries a request again after that. */
    public const KEEP_DAYS = 7;

    private const TABLE = 'keyed_requests';

    /** `status`: at work, done (its `outcome` kept), or not known to be done. */
    private const DOING = 'doing';
    private const DONE = 'done';
    private const UNSURE = 'unsure';

    /** @param int $diedAfter A request under way this long (seconds) died in its work: past the longest a panel is waited for (the container's) */
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly int $diedAfter,
    ) {}

    /**
     * What the request came to when it was made before; null for one not made yet. Asked before a request is judged: what
     * it did itself may be why it would be refused now.
     *
     * @throws KeyReusedException 422 on `idempotency_key`: the key was another request's
     * @throws RequestUnderWayException 409: the first is still at work
     * @throws RequestUnsureException 409: nobody knows whether the first was done
     */
    public function answered(?KeyedRequest $request): ?string
    {
        $row = $request === null ? null : $this->row($request)->first();

        return $request === null || $row === null ? null : $this->outcome($request, $row);
    }

    /**
     * `$work` — database work alone, tried again on a deadlock (Ledger::ATTEMPTS) — with its key in one transaction (the
     * caller's, if any). Null when this call did it; else what the request came to before, nothing done.
     *
     * @param \Closure(): (string|int) $work What it answers is the outcome kept
     * @param-immediately-invoked-callable $work
     * @throws KeyReusedException 422 on `idempotency_key`: the key was another request's
     */
    public function record(?KeyedRequest $request, \Closure $work): ?string
    {
        return $this->db->transaction(function () use ($request, $work): ?string {
            $earlier = $request === null ? null : $this->take($request);
            if ($earlier !== null) {
                return $earlier;
            }
            $outcome = (string) $work();
            if ($request !== null) {
                $this->row($request)->update(['status' => self::DONE, 'outcome' => $outcome]);
            }

            return null;
        }, Ledger::ATTEMPTS);
    }

    /**
     * `$work` — a panel's or Telegram's, never inside a transaction — once for the request's key. Null when this call did
     * it; else what the request came to before, nothing done. Work that throws was not done, and the key is free again —
     * unless `$unsure` says of its failure that it may have been.
     *
     * @param \Closure(): ?string $work What it answers is the outcome kept; null when nothing came of it: the key is free again
     * @param-immediately-invoked-callable $work
     * @param \Closure(\Throwable): bool $unsure Whether the work may have been done though it failed so
     * @throws KeyReusedException 422 on `idempotency_key`: the key was another request's
     * @throws RequestUnderWayException 409: the first is still at work
     * @throws RequestUnsureException 409: nobody knows whether the first was done
     */
    public function once(?KeyedRequest $request, \Closure $work, \Closure $unsure): ?string
    {
        if ($request === null) {
            $work();

            return null;
        }
        $earlier = $this->take($request);
        if ($earlier !== null) {
            return $earlier;
        }

        try {
            $outcome = $work();
        } catch (\Throwable $e) {
            if ($unsure($e)) {
                $this->row($request)->update(['status' => self::UNSURE]);
            } else {
                $this->row($request)->delete();
            }

            throw $e;
        }
        if ($outcome === null) {
            $this->row($request)->delete();
        } else {
            $this->row($request)->update(['status' => self::DONE, 'outcome' => $outcome]);
        }

        return null;
    }

    /** Forget the shop's keys older than KEEP_DAYS. */
    public function prune(int $shop): void
    {
        $this->db->table(self::TABLE)->where('bot_id', $shop)->where('created_at', '<', now()->utc()->subDays(self::KEEP_DAYS))->delete();
    }

    /**
     * Take the request's key: null once it is this call's, else what the request that has it came to. Two at once are told
     * apart by the unique index — inside a transaction the second waits there for the first's to end.
     */
    private function take(KeyedRequest $request): ?string
    {
        try {
            $this->db->table(self::TABLE)->insert([
                'bot_id' => $request->shop,
                'user_id' => $request->user,
                'key' => $request->key,
                'digest' => $request->digest,
                'status' => self::DOING,
                'created_at' => now()->utc(),
            ]);

            return null;
        } catch (UniqueConstraintViolationException) {
            // Read locked: the row is there, and a transaction's plain read could miss what committed since it began. Gone
            // again already, the first failed this very moment: the caller comes back to a free key.
            $row = $this->row($request)->sharedLock()->first() ?? throw new RequestUnderWayException();

            return $this->outcome($request, $row);
        }
    }

    private function row(KeyedRequest $request): Builder
    {
        return $this->db->table(self::TABLE)->where('bot_id', $request->shop)->where('user_id', $request->user)->where('key', $request->key);
    }

    private function outcome(KeyedRequest $request, \stdClass $row): string
    {
        if (!hash_equals((string) $row->digest, $request->digest)) {
            throw new KeyReusedException();
        }
        if ($row->status === self::DONE) {
            return (string) $row->outcome;
        }
        // Kept in UTC, as «Y-m-d H:i:s»: compared as text.
        if ($row->status === self::DOING && (string) $row->created_at > now()->utc()->subSeconds($this->diedAfter)->format('Y-m-d H:i:s')) {
            throw new RequestUnderWayException();
        }

        throw new RequestUnsureException();
    }
}

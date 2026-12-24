<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

/**
 * A transaction met by a deadlock. A test's work is inside a transaction, where nothing is tried again: outermost() is a
 * connection that rolls back and tries as the outermost transaction does, for the services rebuilt with it (swap()) — and
 * a transaction inside another of theirs is never tried by itself, whatever attempts it asks for, as Laravel has it.
 */
trait Deadlocks
{
    private function outermost(): ConnectionInterface
    {
        $db = self::createStub(ConnectionInterface::class);
        $db->method('table')->willReturnCallback(fn(string $table): Builder => $this->db()->table($table));
        $test = $this->db()->transactionLevel();
        $db->method('transaction')->willReturnCallback(function (\Closure $work, int $attempts = 1) use ($test): mixed {
            $level = $this->db()->transactionLevel();
            $attempts = $level > $test ? 1 : $attempts;
            for ($attempt = 1; ; $attempt++) {
                $this->db()->beginTransaction();
                try {
                    $done = $work();
                    $this->db()->commit();

                    return $done;
                } catch (\Throwable $e) {
                    $this->db()->rollBack($level);
                    if ($attempt >= $attempts || !($e instanceof DeadlockException || str_contains($e->getMessage(), 'Deadlock found'))) {
                        throw $e;
                    }
                }
            }
        });

        return $db;
    }

    /**
     * The next `$times` statements that begin with `$sql` — and hold `$with`, when one of several writes of a table is
     * meant — fail as MariaDB fails one to break a deadlock; the answer says how many did.
     *
     * @return \Closure(): int
     */
    private function deadlockOn(string $sql, int $times = 1, ?string $with = null): \Closure
    {
        $met = 0;
        $this->db()->beforeExecuting(static function (string $query) use (&$met, $sql, $times, $with): void {
            if ($met < $times && str_starts_with($query, $sql) && ($with === null || str_contains($query, $with))) {
                $met++;
                throw new QueryException('mysql', $query, [], new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
            }
        });

        return static function () use (&$met): int {
            return $met;
        };
    }
}

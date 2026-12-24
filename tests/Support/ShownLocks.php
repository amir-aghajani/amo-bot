<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;

/**
 * Which reads ask for a row's lock. SQLite has none — a lockForUpdate() left out changes no answer there —, so the lock a
 * read asks for is written at the end of its SQL as a comment, "update lock" or "shared lock", while a test's work runs.
 */
trait ShownLocks
{
    /**
     * @param \Closure(): mixed $work
     * @return list<string> The selects `$work` ran, in order, each with the lock it asked for at its end
     */
    private function selectsOf(\Closure $work): array
    {
        $db = $this->db();
        $grammar = $db->getQueryGrammar();
        $db->setQueryGrammar(new class ($db) extends SQLiteGrammar {
            protected function compileLock(Builder $query, $value): string
            {
                return $value === false ? '/* shared lock */' : '/* update lock */';
            }
        });
        $selects = [];
        try {
            $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$selects): void {
                if (str_starts_with($query->sql, 'select')) {
                    $selects[] = $query->sql;
                }
            }, $work);
        } finally {
            $db->setQueryGrammar($grammar);
        }

        return $selects;
    }
}

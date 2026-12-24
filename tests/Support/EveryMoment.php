<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;

/**
 * Two pieces of work at once in one process, for a DatabaseTestCase: the second is done whole within the first, at every
 * moment of it there is — between two of its reads outside a transaction. What only a database's locks decide, a moment
 * inside a transaction, is not played.
 */
trait EveryMoment
{
    /**
     * `$scene` — given the moment's number — makes a pair of its own and says what must hold after it, given what each came
     * to and the moment in words; the second is done after the first's n-th read, for every n until the first has none left
     * — or, with `$done`, until the first came to something `$done` takes and wrote nothing after the second came: from there
     * on they are one after the other.
     *
     * @template A
     * @template B
     * @param \Closure(int): array{\Closure(): A, \Closure(): B, \Closure(A, B, string): void} $scene
     * @param (\Closure(A): bool)|null $done
     */
    private function atEveryMoment(\Closure $scene, ?\Closure $done = null): void
    {
        // The test's own transaction, which every test runs in.
        $outside = $this->db()->transactionLevel();
        for ($moment = 0; ; $moment++) {
            [$first, $second, $holds] = $scene($moment);
            $read = 0;
            $came = null;
            $after = null;
            // Whether the first was in a transaction of its own before the second came, and after it.
            $wrote = ['before' => false, 'since' => false];
            $answer = $this->whileListening(QueryExecuted::class, function (QueryExecuted $query) use (&$read, &$came, &$after, &$wrote, $moment, $second, $outside): void {
                if ($this->db()->transactionLevel() > $outside) {
                    $wrote[$after === null ? 'before' : 'since'] = true;
                } elseif ($after === null && $read++ === $moment) {
                    $after = $query->sql;
                    $came = $second();
                    $wrote['since'] = false;
                }
            }, $first);
            if ($after === null) {
                break;
            }

            $holds($answer, $came, "the second after read {$moment} of the first ({$after})");
            if ($done !== null && $done($answer) && $wrote === ['before' => true, 'since' => false]) {
                break;
            }
        }

        self::assertGreaterThan(2, $moment, 'the first reads before it writes');
    }
}

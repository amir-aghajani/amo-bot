<?php

declare(strict_types=1);

namespace Tests\Support;

/** The whole database as it stands, for a DatabaseTestCase that shows a refused request wrote nothing anywhere: a table added later is looked at too. */
trait WholeDatabase
{
    /**
     * Every table's rows but those of `$but`, each table's as one line of JSON: two of these compared name the table that
     * changed, and a text looked for in one is found in whichever row holds it.
     *
     * @return array<string, string> By the table's name, without the prefix
     */
    private function everyRow(string ...$but): array
    {
        $rows = [];
        foreach ($this->db()->getSchemaBuilder()->getTableListing(schemaQualified: false) as $table) {
            $name = substr($table, strlen($this->db()->getTablePrefix()));
            $rows[$name] = json_encode(in_array($name, $but, true) ? [] : $this->db()->table($name)->get(), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        self::assertSame([], array_diff($but, array_keys($rows)), 'left out, and no table');

        return array_diff_key($rows, array_flip($but));
    }

    /**
     * The tables of `$before` (everyRow()) hold what they held; one that does not is named, with its rows then and now.
     *
     * @param array<string, string> $before
     */
    private function assertNothingWritten(array $before, string $case): void
    {
        $now = array_intersect_key($this->everyRow(), $before);
        $changed = array_keys(array_diff_assoc($now, $before));

        self::assertSame([], $changed, "{$case}: written to\n" . implode("\n", array_map(static fn(string $table): string => "{$table}, before: {$before[$table]}\n{$table}, now: {$now[$table]}", $changed)));
    }
}

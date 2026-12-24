<?php

declare(strict_types=1);

namespace App\Modules\Backups;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * The rows a file brings back that name one there is not, once all of them are in: while a restore runs no key is checked
 * (ForeignKeys::without()), and MySQL and MariaDB never look back at what went in meanwhile. Each goes as its key says of
 * a row whose parent is deleted: SET NULL empties the column; CASCADE takes the row out, and what depends on it. A key
 * that would have kept the parent (RESTRICT) empties the column where it may be empty — a payment's card, a customer's
 * agency level: the money, the customer matter more than the link —, else takes the row out, since it cannot stand alone.
 */
final class Orphans
{
    /** The ids one statement names. */
    private const BATCH = 900;

    /** @var array<string, array<int, true>> The rows to take out, by table: their ids */
    private array $out = [];

    /** @var array<string, array<string, array<int, true>>> The columns to empty, by table and column: their rows' ids */
    private array $empty = [];

    /** @var array<string, int> The rows taken out already, of the tables without an id (nothing names a row of theirs) */
    private array $gone = [];

    private function __construct(
        private readonly Connection $db,
        private readonly BackupScope $scope,
    ) {}

    /**
     * Settle `$scope`'s rows of `$tables`, in the schema's order: a parent's before those naming it. First all of them are
     * found, then written from the last table back, so a database that still applies a key's own rule to a delete
     * (ForeignKeys::deleteActs()) finds nothing left to apply it to.
     *
     * @param list<string> $tables
     * @return array{left_out: array<string, int>, unlinked: array<string, int>} The rows taken out, and those with a column emptied, by table
     */
    public static function settle(Connection $db, array $tables, BackupScope $scope): array
    {
        $orphans = new self($db, $scope);
        foreach ($tables as $table) {
            $orphans->find($table);
        }

        return $orphans->write($tables);
    }

    private function find(string $table): void
    {
        $schema = $this->db->getSchemaBuilder();
        $prefix = strlen($this->db->getTablePrefix());
        $optional = array_column($schema->getColumns($table), 'nullable', 'name');
        $hasId = isset($optional['id']);
        $own = [];
        foreach ($schema->getForeignKeys($table) as $key) {
            // Every key of the schema is one column (tests/Unit/Database/SchemaTest).
            [$column, $parent, $named] = [$key['columns'][0], substr($key['foreign_table'], $prefix), $key['foreign_columns'][0]];
            $empties = $key['on_delete'] !== 'cascade' && $optional[$column];
            if ($parent === $table) {
                $own[] = [$column, $empties];
            }
            $lost = $this->rows($table)->whereNotNull("{$table}.{$column}")
                ->whereNotExists($this->db->table("{$parent} as named")->selectRaw('1')->whereColumn("named.{$named}", "{$table}.{$column}"));
            if ($hasId) {
                $this->note($table, $column, $empties, $lost);
            } else {
                $this->gone[$table] = ($this->gone[$table] ?? 0) + $lost->delete();
            }
            if ($parent !== $table) {
                $this->follow($table, $column, $parent, $empties, $hasId);
            }
        }
        // Rows of the table that name one of its own taken out, until none is: a row may hang from one that hangs from one.
        do {
            $before = count($this->out[$table] ?? []);
            foreach ($own as [$column, $empties]) {
                $this->follow($table, $column, $table, $empties, true);
            }
        } while (count($this->out[$table] ?? []) > $before);
    }

    /** The rows of `$table` naming, in `$column`, a row of `$parent` that is to be taken out. */
    private function follow(string $table, string $column, string $parent, bool $empties, bool $hasId): void
    {
        foreach (array_chunk(array_keys($this->out[$parent] ?? []), self::BATCH) as $ids) {
            $lost = $this->rows($table)->whereIn("{$table}.{$column}", $ids);
            if ($hasId) {
                $this->note($table, $column, $empties, $lost);
            } else {
                $this->gone[$table] = ($this->gone[$table] ?? 0) + $lost->delete();
            }
        }
    }

    private function note(string $table, string $column, bool $empties, Builder $lost): void
    {
        foreach ($lost->pluck("{$table}.id") as $id) {
            if ($empties) {
                $this->empty[$table][$column][(int) $id] = true;
            } else {
                $this->out[$table][(int) $id] = true;
            }
        }
    }

    /**
     * @param list<string> $tables
     * @return array{left_out: array<string, int>, unlinked: array<string, int>}
     */
    private function write(array $tables): array
    {
        $unlinked = [];
        foreach ($this->empty as $table => $columns) {
            $rows = [];
            foreach ($columns as $column => $ids) {
                $ids = array_diff_key($ids, $this->out[$table] ?? []);
                $rows += $ids;
                foreach (array_chunk(array_keys($ids), self::BATCH) as $chunk) {
                    $this->db->table($table)->whereIn('id', $chunk)->update([$column => null]);
                }
            }
            $unlinked[$table] = count($rows);
        }
        foreach (array_reverse($tables) as $table) {
            foreach (array_chunk(array_keys($this->out[$table] ?? []), self::BATCH) as $chunk) {
                $this->db->table($table)->whereIn('id', $chunk)->delete();
            }
        }

        return ['left_out' => array_filter($this->gone + array_map(count(...), $this->out)), 'unlinked' => array_filter($unlinked)];
    }

    private function rows(string $table): Builder
    {
        return BackupTables::rows($this->db, $table, $this->scope);
    }
}

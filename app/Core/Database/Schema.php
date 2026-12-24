<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Database\Drivers\DatabaseDriver;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Fluent;

/**
 * The tables database/schema.php describes. create() makes the ones a database lacks (the installer, the tests);
 * rebuild() (`db:rebuild`) makes every table again after an edit of the schema, carrying its rows over. An installed
 * shop follows a new release through database/upgrades/ instead (Upgrades).
 */
final class Schema
{
    /** What a table is called while a rebuild reads its rows into the new one. */
    public const ASIDE = '__old';

    /**
     * @param DatabaseDriver $driver The driver `$db` was made by
     * @param array{tables: array<string, \Closure(Blueprint): void>, rows?: array<string, \Closure(): list<array<string, mixed>>>} $definition
     */
    public function __construct(
        private readonly Connection $db,
        private readonly DatabaseDriver $driver,
        private readonly array $definition,
    ) {}

    /** @return list<string> Every table, in the order they are made. */
    public function tables(): array
    {
        return array_keys($this->definition['tables']);
    }

    /** @return list<string> The tables this database does not have. */
    public function missing(): array
    {
        $schema = $this->db->getSchemaBuilder();

        return array_values(array_filter($this->tables(), static fn(string $table) => !$schema->hasTable($table)));
    }

    /**
     * The columns of a table a row may be given a value for: all but the generated ones (grant_parts.running_server_id),
     * which the database computes and refuses a value for. Whatever copies rows whole — a backup, its restore, rebuild() —
     * copies these.
     *
     * @return list<string>
     */
    public function writable(string $table): array
    {
        $columns = array_filter($this->db->getSchemaBuilder()->getColumns($table), static fn(array $column): bool => ($column['generation'] ?? null) === null);

        return array_values(array_column($columns, 'name'));
    }

    /** Whether every table is there, whole: none that a creation cut short left without its indexes or keys. */
    public function isWhole(): bool
    {
        return $this->missing() === [] && $this->halfMade($this->tables()) === [];
    }

    /**
     * Make the tables this database does not have, in order, each with the rows a new shop starts with, and finish the one
     * an earlier creation was cut short in. `$enough` is asked after each: true leaves the rest for the next call.
     *
     * @param (\Closure(): bool)|null $enough
     * @return list<string> The tables made or finished
     */
    public function create(?\Closure $enough = null): array
    {
        $missing = $this->missing();
        $there = array_values(array_diff($this->tables(), $missing));
        $halfMade = $this->halfMade($there);
        // Each table gets its rows before the next is made: only the last one there can still wait for its own.
        $last = array_slice($there, -1)[0] ?? null;
        $made = [];
        foreach ($this->tables() as $table) {
            if (in_array($table, $missing, true)) {
                $this->make($table, withRows: true);
            } elseif (isset($halfMade[$table])) {
                $this->finish($table, $halfMade[$table]);
                $this->fill($table);
            } elseif ($table === $last && $missing !== [] && $this->isEmpty($table)) {
                $this->fill($table);

                continue;
            } else {
                continue;
            }
            $made[] = $table;
            if ($enough !== null && $enough()) {
                break;
            }
        }

        return $made;
    }

    /**
     * Make every table again as the schema says now and carry its rows over by column name: a shared column keeps its
     * values, a new one takes its default (a NOT NULL one needs one), a dropped one goes. A row the new shape will not
     * take stops the rebuild with the database's error; the old rows wait in `<table>__old`, and the next rebuild, after
     * the schema is fixed, picks up from there. Returns, per table, its rows now (null: new to this database) and the
     * columns it gained and lost.
     *
     * @return list<array{table: string, rows: int|null, added: list<string>, dropped: list<string>}>
     */
    public function rebuild(): array
    {
        $schema = $this->db->getSchemaBuilder();

        $schema->withoutForeignKeyConstraints(function () use ($schema): void {
            foreach ($this->tables() as $table) {
                if ($schema->hasTable($table . self::ASIDE)) {
                    // From a rebuild that stopped: the old rows stay aside, and what it made beside them is made again
                    // below, as the schema says now — that may be what stopped it.
                    $schema->dropIfExists($table);
                } elseif ($schema->hasTable($table)) {
                    $this->moveAside($table);
                }
            }
        });

        // With the checks on: MariaDB records a foreign key added while they are off differently (RESTRICT as NO ACTION).
        foreach ($this->tables() as $table) {
            $this->make($table, withRows: !$schema->hasTable($table . self::ASIDE));
        }

        return $schema->withoutForeignKeyConstraints(function () use ($schema): array {
            $report = array_map($this->carryOver(...), $this->tables());
            foreach ($this->tables() as $table) {
                $schema->dropIfExists($table . self::ASIDE);
            }

            return $report;
        });
    }

    private function make(string $table, bool $withRows): void
    {
        $this->db->getSchemaBuilder()->create($table, $this->definition['tables'][$table]);
        if ($withRows) {
            $this->fill($table);
        }
    }

    /** Put in the rows a new shop starts with, where the table has some. */
    private function fill(string $table): void
    {
        $rows = $this->definition['rows'][$table] ?? null;
        if ($rows !== null) {
            $this->db->table($table)->insert($rows());
        }
    }

    private function isEmpty(string $table): bool
    {
        return !$this->db->table($table)->exists();
    }

    /**
     * Those of `$tables` — all there — without an index or a foreign key of theirs, each with the commands that add what it
     * lacks: MySQL is sent the table first and each of its keys after it, so a creation cut short stops between them. Only
     * an empty one: a table with a row in it is a shop's, whose keys are its upgrades' to add.
     *
     * @param list<string> $tables
     * @return array<string, non-empty-list<Fluent<string, mixed>>>
     */
    private function halfMade(array $tables): array
    {
        $there = $this->driver->keys($this->db);
        $halfMade = [];
        foreach ($tables as $table) {
            // As the builder makes it: told first that it creates a table, or its columns would count as commands.
            $blueprint = new Blueprint($this->db, $table);
            $blueprint->create();
            $this->definition['tables'][$table]($blueprint);
            // Compiled for the keys named on a column (`->unique()`), which join the commands then.
            $blueprint->toSql();
            $lacking = [];
            foreach ($blueprint->getCommands() as $command) {
                $kind = $command->get('name');
                if (in_array($kind, ['index', 'unique', 'foreign'], true) && !in_array((array) $command->get('columns'), $there[$table][$kind] ?? [], true)) {
                    $lacking[] = $command;
                }
            }
            if ($lacking !== [] && $this->isEmpty($table)) {
                $halfMade[$table] = $lacking;
            }
        }

        return $halfMade;
    }

    /**
     * Send the database `$commands` of a table's own blueprint again (halfMade()), each as it would have been sent then.
     *
     * @param list<Fluent<string, mixed>> $commands
     */
    private function finish(string $table, array $commands): void
    {
        $blueprint = new class ($this->db, $table) extends Blueprint {
            /** @param list<Fluent<string, mixed>> $commands */
            public function send(array $commands): void
            {
                $this->commands = $commands;
                $this->build();
            }
        };
        $blueprint->send($commands);
    }

    /**
     * Rename the table to `<table>__old`. Some of its key names belong to the database rather than the table (MySQL's
     * foreign keys, SQLite's indexes), so they are dropped first for the new table to take; the old rows are only read
     * from now on.
     */
    private function moveAside(string $table): void
    {
        $schema = $this->db->getSchemaBuilder();
        $this->driver->releaseNames($schema, $table);
        $schema->rename($table, $table . self::ASIDE);
    }

    /**
     * Copy the old rows into the new table, emptied first: a copy from a rebuild that stopped, or a row the bot wrote
     * meanwhile, gives way to them.
     *
     * @return array{table: string, rows: int|null, added: list<string>, dropped: list<string>}
     */
    private function carryOver(string $table): array
    {
        $schema = $this->db->getSchemaBuilder();
        $aside = $table . self::ASIDE;
        if (!$schema->hasTable($aside)) {
            return ['table' => $table, 'rows' => null, 'added' => [], 'dropped' => []];
        }

        $columns = $schema->getColumnListing($table);
        $old = $schema->getColumnListing($aside);
        $shared = array_values(array_intersect($this->writable($table), $old));
        $this->db->table($table)->delete();
        $this->db->table($table)->insertUsing($shared, $this->db->table($aside)->select($shared));

        $before = $this->db->table($aside)->count();
        $after = $this->db->table($table)->count();
        if ($after !== $before) {
            throw new \RuntimeException("{$table} took {$after} of its {$before} rows; they wait in {$aside}.");
        }

        return [
            'table' => $table,
            'rows' => $after,
            'added' => array_values(array_diff($columns, $old)),
            'dropped' => array_values(array_diff($old, $columns)),
        ];
    }
}

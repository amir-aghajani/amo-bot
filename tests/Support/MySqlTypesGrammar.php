<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Database\Schema\Grammars\SQLiteGrammar;
use Illuminate\Support\Fluent;

/**
 * SQLite's schema grammar with what SQLite leaves out of a table and MySQL keeps: each column is declared by the type
 * MySQL would give it — a string's length, a decimal's digits, `unsigned` —, which SQLite keeps as it is written, and the
 * place MySQL would put it at (`after()`) is noted, since SQLite adds every column last. A counting id stays SQLite's
 * `integer`, the only type it counts, the type MySQL would give it noted beside (countingId()).
 */
final class MySqlTypesGrammar extends SQLiteGrammar
{
    /** @var \Closure(Fluent<string, mixed>): string A column's type in MySQL's words */
    private readonly \Closure $declared;

    /** @var array<string, list<string>> The columns of each table this grammar made, in the order they stand in on MySQL */
    private array $order = [];

    /** @var array<string, string> The type of each table's counting id in MySQL's words */
    private array $countingIds = [];

    public function __construct(Connection $connection)
    {
        parent::__construct($connection);

        $mySql = new class ($connection) extends MySqlGrammar {
            /** @param Fluent<string, mixed> $column */
            public function declared(Fluent $column): string
            {
                return $this->getType($column) . ($column->get('unsigned') ? ' unsigned' : '');
            }

            /**
             * MySQL's own asks the server its version, for a default no date of the schema has.
             *
             * @param Fluent<string, mixed> $column
             */
            protected function typeDate(Fluent $column): string
            {
                return 'date';
            }
        };
        $this->declared = $mySql->declared(...);
    }

    /** @return list<string> The columns of `$table`, which this grammar made, in the order they would stand in on MySQL */
    public function order(string $table): array
    {
        return $this->order[$table];
    }

    /** The type MySQL would give the counting id of `$table`, which this grammar made; null for a table without one */
    public function countingId(string $table): ?string
    {
        return $this->countingIds[$table] ?? null;
    }

    /** @param Fluent<string, mixed> $command */
    public function compileCreate(Blueprint $blueprint, Fluent $command): string
    {
        foreach ($blueprint->getColumns() as $column) {
            if ($column->get('autoIncrement')) {
                $this->countingIds[$blueprint->getTable()] = ($this->declared)($column);
            }
        }
        $this->order[$blueprint->getTable()] = array_values(array_map(static fn(Fluent $column): string => (string) $column->get('name'), $blueprint->getColumns()));

        return parent::compileCreate($blueprint, $command);
    }

    /** @param Fluent<string, mixed> $command */
    public function compileAdd(Blueprint $blueprint, Fluent $command): string
    {
        $order = $this->order[$blueprint->getTable()] ?? null;
        if ($order !== null) {
            /** @var Fluent<string, mixed> $column */
            $column = $command->get('column');
            $before = array_search($column->get('after'), $order, true);
            array_splice($order, $before === false ? count($order) : $before + 1, 0, [(string) $column->get('name')]);
            $this->order[$blueprint->getTable()] = $order;
        }

        return parent::compileAdd($blueprint, $command);
    }

    /**
     * @param Fluent<string, mixed> $command
     * @return list<string>|null
     */
    public function compileDropColumn(Blueprint $blueprint, Fluent $command): ?array
    {
        if (isset($this->order[$blueprint->getTable()])) {
            $this->order[$blueprint->getTable()] = array_values(array_diff($this->order[$blueprint->getTable()], (array) $command->get('columns')));
        }

        return parent::compileDropColumn($blueprint, $command);
    }

    /** @param Fluent<string, mixed> $column */
    protected function getType(Fluent $column): string
    {
        return $column->get('autoIncrement') ? parent::getType($column) : ($this->declared)($column);
    }
}

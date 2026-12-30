<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;

/**
 * Writes keys of a JSON column, each alone: one UPDATE over the value the row holds at that moment, so two processes
 * writing different keys both have theirs kept, and every other key stays as it is. For a value Laravel's own
 * `column->key` update cannot write on every database the shop runs on: a list or a map there is `cast(? as json)`, which
 * MariaDB does not know (error 1064), and on a column holding nothing (null, or `[]`) MySQL and MariaDB keep none of it.
 */
final class JsonKeys
{
    /**
     * Writes `$values` by their keys — null, a JSON null — into `$column` of the rows `$query` finds; how many it found.
     *
     * @param array<string, bool|int|string|array<array-key, mixed>|null> $values
     */
    public static function write(Builder $query, string $column, array $values): int
    {
        $sqlite = $query->getGrammar() instanceof SQLiteGrammar;
        $wrapped = $query->getGrammar()->wrap($column);
        $set = $bindings = [];
        foreach ($values as $key => $value) {
            if (preg_match('/\A\w+\z/', $key) !== 1) {
                throw new \InvalidArgumentException("\"{$key}\" is no key to write in {$column}.");
            }
            $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            // A plain value as each database writes it itself; any other by a function whose answer it knows for JSON, not
            // for a text to put in quotes: SQLite's json(), and MySQL's and MariaDB's json_extract() of the whole.
            $plain = !$sqlite && ($value === null || is_bool($value) || is_int($value));
            $set[] = "'$.\"{$key}\"', " . ($plain ? $json : ($sqlite ? 'json(?)' : "json_extract(?, '$')"));
            if (!$plain) {
                $bindings[] = $json;
            }
        }
        $kept = "case when upper(json_type({$wrapped})) = 'OBJECT' then {$wrapped} else '{}' end";
        $sql = $query->getGrammar()->compileUpdate($query, [$column => $query->raw("json_set({$kept}, " . implode(', ', $set) . ')')]);

        return $query->getConnection()->update($sql, [...$bindings, ...$query->getBindings()]);
    }
}

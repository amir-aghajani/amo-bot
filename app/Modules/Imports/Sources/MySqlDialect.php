<?php

declare(strict_types=1);

namespace App\Modules\Imports\Sources;

use App\Core\Http\LinkLocal;

/**
 * The other bot's MySQL (or MariaDB) database: utf8mb4, a few seconds to connect, a limit on each statement and on each
 * wait for the server's answer, every value read as text, the session read-only where the server can say so (MySQL
 * 5.6.5 and later, MariaDB 10.0 and later), its tables from information_schema. The address is the owner's word, so
 * whatever answers there is trusted with nothing: no local file is ever sent (LOAD DATA LOCAL), no statement stacked.
 */
final class MySqlDialect implements Dialect
{
    /** How long a connection may take to open, seconds. */
    private const TIMEOUT = 5;

    /** How long one statement may run on the other server, seconds: within a step, which is a request's few seconds. */
    private const STATEMENT_SECONDS = 20;

    /**
     * @param int $readSeconds How long the server may keep silent before an answer, seconds — its greeting too: an address
     *                         that takes the connection and never speaks MySQL (a web server's port, say) would otherwise
     *                         hold the request for mysqlnd's day. A statement's own limit, and a moment for its refusal.
     */
    public function __construct(private readonly int $readSeconds = self::STATEMENT_SECONDS + 5) {}

    public function connect(array $connection): \PDO
    {
        // A name that leads to a link-local address is refused as the address itself is.
        foreach (gethostbynamel($connection['host']) ?: [] as $address) {
            if (LinkLocal::holds($address)) {
                throw new \PDOException('The name leads to a link-local address');
            }
        }
        // mysqlnd takes its read timeout from the setting as a connection opens, and keeps it: set for this one alone.
        $before = ini_set('mysqlnd.net_read_timeout', (string) $this->readSeconds);
        try {
            $pdo = new \PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $connection['host'], $connection['port'], $connection['database']),
                $connection['username'],
                $connection['password'],
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_TIMEOUT => self::TIMEOUT, \PDO::ATTR_STRINGIFY_FETCHES => true] + self::untrusting(),
            );
        } finally {
            if ($before !== false) {
                ini_set('mysqlnd.net_read_timeout', $before);
            }
        }
        // Each told on its own: a server that knows none of them (an older one) or not the other's (MySQL's is in
        // milliseconds, MariaDB's in seconds) refuses it, and nothing here writes anyway.
        foreach (['SET SESSION TRANSACTION READ ONLY', 'SET SESSION max_execution_time = ' . self::STATEMENT_SECONDS * 1000, 'SET SESSION max_statement_time = ' . self::STATEMENT_SECONDS] as $setting) {
            try {
                $pdo->exec($setting);
            } catch (\PDOException) {
            }
        }

        return $pdo;
    }

    public function tables(\PDO $pdo, string $database): array
    {
        $statement = $pdo->prepare('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION');
        if ($statement === false || !$statement->execute([$database])) {
            throw new \PDOException('The tables of the database could not be read.');
        }
        $tables = [];
        foreach ($statement->fetchAll(\PDO::FETCH_NUM) as $line) {
            [$table, $column, $key] = array_map(strval(...), $line);
            $tables[$table] ??= ['columns' => [], 'key' => []];
            $tables[$table]['columns'][] = $column;
            if ($key === 'PRI') {
                $tables[$table]['key'][] = $column;
            }
        }

        return $tables;
    }

    public function quote(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    /**
     * No local file sent when the server asks for one, which a server may ask in answer to any statement, and no
     * statements stacked in one — pdo_mysql's options under PHP 8.4's Pdo\Mysql names, or before them PDO's.
     *
     * @return array<int, bool>
     */
    private static function untrusting(): array
    {
        $options = [];
        foreach (['LOCAL_INFILE', 'MULTI_STATEMENTS'] as $name) {
            foreach (["Pdo\\Mysql::ATTR_{$name}", "PDO::MYSQL_ATTR_{$name}"] as $option) {
                if (\defined($option)) {
                    $options[(int) \constant($option)] = false;

                    break;
                }
            }
        }

        return $options;
    }
}

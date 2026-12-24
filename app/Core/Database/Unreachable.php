<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Database\QueryException;

/**
 * A database no connection can be made to — none named in config.php, down, out of reach, refusing the user or database
 * config.php names, or out of connections —: the one failure of a row that is every other row's too, so a task's walk ends on it. A connection lost
 * midway is not: the next statement makes another, and a row too large for the server loses it every time.
 */
final class Unreachable
{
    /**
     * Whether `$failure` is PDO's connect error ("SQLSTATE[HY000] [2002] …"): read off the driver's own words, never the
     * statement and values a QueryException adds to them — or that there is no database to connect to.
     */
    public static function is(\Throwable $failure): bool
    {
        $driver = $failure instanceof QueryException ? $failure->getPrevious() : $failure;

        return $driver instanceof NoDatabaseException
            || ($driver instanceof \PDOException && preg_match('/^SQLSTATE\[\w{5}\] \[\d+\]/', $driver->getMessage()) === 1);
    }

    /**
     * What a walk's catch of one row's failure begins with: thrown on when it is the database's, the run over.
     *
     * @throws \Throwable `$failure` itself
     */
    public static function rethrow(\Throwable $failure): void
    {
        if (self::is($failure)) {
            throw $failure;
        }
    }
}

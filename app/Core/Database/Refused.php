<?php

declare(strict_types=1);

namespace App\Core\Database;

use Illuminate\Database\ConcurrencyErrorDetector;

/**
 * What another request did to this one at the same moment, read off the database's refusal: words for the person, where
 * the statement's own failure would only say that something broke.
 */
final class Refused
{
    /** MySQL's "Cannot add or update a child row", and SQLite's words for it (the tests' database). */
    private const NO_PARENT = 1452;
    private const NO_PARENT_SQLITE = 'FOREIGN KEY constraint failed';

    /** The database broke a deadlock, or ended a wait for a lock, on it: its transaction wrote nothing. */
    public static function crossed(\Throwable $failure): bool
    {
        return $failure instanceof \PDOException && (new ConcurrencyErrorDetector())->causedByConcurrencyError($failure);
    }

    /** A row it saved names one that is gone — deleted since the request read it. */
    public static function orphaned(\Throwable $failure): bool
    {
        return $failure instanceof \PDOException
            && (($failure->errorInfo[1] ?? null) === self::NO_PARENT || str_contains($failure->getMessage(), self::NO_PARENT_SQLITE));
    }
}

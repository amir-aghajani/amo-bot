<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * A query asked while config.php names no database (DatabaseManager::isChosen()): refused before any connection is tried.
 * A PDOException, so whoever handles a database that is not there handles this one the same way.
 */
final class NoDatabaseException extends \PDOException
{
    public function __construct()
    {
        parent::__construct('config.php names no database: DB_DATABASE is not set.');
    }
}

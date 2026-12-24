<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Core\Database\NoDatabaseException;
use App\Core\Database\Unreachable;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The one failure of a row that ends a task's walk: no connection to the database can be made. */
final class UnreachableTest extends TestCase
{
    /** @return iterable<string, array{bool, \Throwable}> */
    public static function failures(): iterable
    {
        $down = new \PDOException('SQLSTATE[HY000] [2002] Connection refused');
        yield 'down' => [true, $down];
        yield 'down, as a statement found it' => [true, new QueryException('mysql', 'select 1', [], $down)];
        yield 'its user refused' => [true, new \PDOException("SQLSTATE[HY000] [1045] Access denied for user 'bot'@'localhost'")];
        yield 'none named in config.php' => [true, new QueryException('mysql', 'select 1', [], new NoDatabaseException())];
        yield 'a connection lost midway, which the next statement makes again' => [false, new QueryException('mysql', 'update `orders`', [], new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'))];
        yield 'a statement refused, whatever its values say' => [false, new QueryException('mysql', 'update `t` set `a` = ?', ['SQLSTATE[HY000] [2002]'], new \PDOException('SQLSTATE[22001]: Data too long'))];
        yield 'another failure in the same words' => [false, new \RuntimeException('SQLSTATE[HY000] [2002] Connection refused')];
    }

    #[DataProvider('failures')]
    public function testOnlyADatabaseNoConnectionCanBeMadeTo(bool $unreachable, \Throwable $failure): void
    {
        self::assertSame($unreachable, Unreachable::is($failure));

        $thrown = null;
        try {
            Unreachable::rethrow($failure);
        } catch (\Throwable $e) {
            $thrown = $e;
        }
        self::assertSame($unreachable ? $failure : null, $thrown);
    }
}

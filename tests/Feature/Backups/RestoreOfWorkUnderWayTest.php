<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Core\Exceptions\ValidationException;
use App\Modules\Backups\BackupScope;
use App\Modules\Backups\Exceptions\BackupRefusals;
use App\Support\Text;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\DatabaseTestCase;
use Tests\Support\BackupFiles;

/**
 * The whole installation's backup restores whatever was under way as it was made — a server's move, a mass gift, whose rows
 * carry a column the database computes —, a file of an older version that holds those columns too. A file with a row the
 * database will not take is refused in words that name its table, and changes nothing. (A row naming one there is not:
 * RestoreOfOrphansTest.)
 */
final class RestoreOfWorkUnderWayTest extends DatabaseTestCase
{
    use BackupFiles;

    /** The columns the database computes, which a file made before 0.13.0 holds. */
    private const GENERATED = ['server_migrations' => 'open_source_id', 'grant_parts' => 'running_server_id'];

    /** @return iterable<string, array{string, bool}> */
    public static function moves(): iterable
    {
        foreach (['queued', 'running', 'paused', 'done'] as $status) {
            yield $status => [$status, false];
            yield "{$status}, from a file that holds the computed columns" => [$status, true];
        }
    }

    #[DataProvider('moves')]
    public function testAServersMoveComesBackAsItWas(string $status, bool $older): void
    {
        [$from, $to] = [$this->fakeServer('A')->id, $this->fakeServer('B')->id];
        $this->db()->table('server_migrations')->insert(['source_server_id' => $from, 'target_server_id' => $to, 'mode' => 'migrate', 'status' => $status, 'total' => 9, 'moved' => 4, 'created_at' => now()]);

        $this->comesBack('server_migrations', $older);

        self::assertSame($status === 'done' ? 0 : 1, $this->db()->table('server_migrations')->where('open_source_id', $from)->count(), 'one move at a time from a server, as before');
    }

    #[DataProvider('files')]
    public function testAMassGiftUnderWayComesBackAsItWas(bool $older): void
    {
        [$running, $done] = [$this->fakeServer('A')->id, $this->fakeServer('B')->id];
        $grant = $this->db()->table('grants')->insertGetId(['days' => 1, 'audience' => 'all', 'created_at' => now()]);
        $part = $this->db()->table('grant_parts')->insertGetId(['grant_id' => $grant, 'server_id' => $running, 'status' => 'running', 'total' => 2, 'granted' => 1]);
        $this->db()->table('grant_parts')->insert(['grant_id' => $grant, 'server_id' => $done, 'status' => 'done']);
        $this->db()->table('grant_shares')->insert([['grant_id' => $grant, 'grant_part_id' => $part, 'subscription_id' => 5, 'reached_at' => now()], ['grant_id' => $grant, 'grant_part_id' => $part, 'subscription_id' => 6, 'reached_at' => null]]);
        $shares = $this->rowsOf('grant_shares');

        $this->comesBack('grant_parts', $older);

        self::assertSame(1, $this->db()->table('grant_parts')->where('running_server_id', $running)->count());
        self::assertEquals($shares, $this->rowsOf('grant_shares'));
    }

    /** @return iterable<string, array{bool}> */
    public static function files(): iterable
    {
        yield 'a file of this version' => [false];
        yield 'one that holds the computed columns' => [true];
    }

    public function testABackupHoldsNoColumnTheDatabaseComputes(): void
    {
        foreach ($this->tablesOf($this->backup(BackupScope::installation())) as $table => $columns) {
            self::assertNotContains(self::GENERATED[$table] ?? '', $columns, $table);
        }
    }

    /** What 0.12.1 kept of a grant's part, and no column takes any more. */
    public function testAColumnDroppedSinceIsLeftOut(): void
    {
        $server = $this->fakeServer('A')->id;
        $grant = $this->db()->table('grants')->insertGetId(['days' => 1, 'audience' => 'all', 'created_at' => now()]);
        $this->db()->table('grant_parts')->insert(['grant_id' => $grant, 'server_id' => $server, 'status' => 'done']);
        $before = $this->rowsOf('grant_parts');

        $this->restore($this->withColumn($this->backup(BackupScope::installation()), 'grant_parts', 'last_subscription_id', 7));

        self::assertEquals($before, $this->rowsOf('grant_parts'));
    }

    public function testARowTheDatabaseRefusesIsSaidByItsTableAndWhy(): void
    {
        $this->customer(['telegram_id' => 77, 'first_name' => 'علی']);
        $this->customer(['telegram_id' => 78, 'first_name' => 'سارا']);
        $file = $this->backup(BackupScope::installation());
        $column = array_flip($this->tablesOf($file)['users']);

        foreach ([['telegram_id', 77, BackupRefusals::TAKEN], ['status', null, BackupRefusals::EMPTY_VALUE]] as [$name, $value, $why]) {
            $broken = $this->changed($file, 'users', static function (array $row) use ($column, $name, $value): array {
                if ($row[$column['telegram_id']] === 78) {
                    $row[$column[$name]] = $value;
                }

                return $row;
            });

            $this->assertRefused(sprintf(BackupRefusals::ROW_REFUSED, Text::isolated('users'), $why), $broken);
        }
    }

    /** A disk that is full is no fault of the file's: it is never said to be. */
    public function testAFailureThatIsNotTheFilesIsNotSaidToBe(): void
    {
        $this->customer(['telegram_id' => 77]);
        $file = $this->backup(BackupScope::installation());
        $this->expectExceptionMessage('the disk is full');

        $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query): void {
            if (str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'users')) {
                throw new \RuntimeException('the disk is full');
            }
        }, fn() => $this->restore($file));
    }

    /** Back up, lose the table's rows, restore: they are as they were. */
    private function comesBack(string $table, bool $older): void
    {
        $before = $this->rowsOf($table);
        $file = $this->backup(BackupScope::installation());
        if ($older) {
            foreach (self::GENERATED as $of => $column) {
                $file = $this->withColumn($file, $of, $column, $this->db()->table($of)->max($column));
            }
        }
        $this->db()->table($table)->delete();

        $this->restore($file);

        self::assertEquals($before, $this->rowsOf($table), 'row for row');
    }

    private function assertRefused(string $words, string $file): void
    {
        $before = $this->rowsOf('users');
        try {
            // In a transaction of its own, as a request restores: a refusal leaves everything as it was.
            $this->db()->transaction(fn() => $this->restore($file));
            self::fail('restored');
        } catch (ValidationException $e) {
            self::assertSame(['file' => [$words]], $e->errors());
        }
        self::assertEquals($before, $this->rowsOf('users'), 'nothing changed');
    }

    /** @return list<array<string, mixed>> */
    private function rowsOf(string $table): array
    {
        return array_values($this->db()->table($table)->orderBy('id')->get()->map(static fn(object $row): array => (array) $row)->all());
    }

    /** @return array<string, list<string>> The columns the file holds of each table */
    private function tablesOf(string $file): array
    {
        $tables = [];
        foreach (gzfile($file) ?: [] as $line) {
            $document = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (isset($document['table'])) {
                $tables[$document['table']] = $document['columns'];
            }
        }

        return $tables;
    }

    /** The file with a column more in one table, `$value` in each of its rows. */
    private function withColumn(string $file, string $table, string $column, mixed $value): string
    {
        return $this->changed($file, $table, static fn(array $row): array => [...$row, $value], $column);
    }

    /** @param \Closure(list<mixed>): array<int, mixed> $change A row of `$table` → what the file holds in its place */
    private function changed(string $file, string $table, \Closure $change, ?string $more = null): string
    {
        $in = null;

        return $this->rewritten($file, static function (string $line, int $i) use ($table, $change, $more, &$in): string {
            $document = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($i > 0 && !array_is_list($document)) {
                $in = $document['table'] ?? null;
                if ($in === $table && $more !== null) {
                    $document['columns'][] = $more;
                }
            } elseif ($i > 0 && $in === $table) {
                $document = $change($document);
                ksort($document);
            }

            return self::backupLine($document);
        });
    }
}

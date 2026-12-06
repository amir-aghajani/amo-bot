<?php

declare(strict_types=1);

namespace Tests\Unit\Imports\Sources;

use App\Core\Exceptions\ValidationException;
use App\Core\Security\Encrypter;
use App\Modules\Imports\Enums\ImportPhase;
use App\Modules\Imports\Enums\ImportSource;
use App\Modules\Imports\Models\Import;
use App\Modules\Imports\Models\ImportRow;
use App\Modules\Imports\Sources\RowWriter;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Tests\DatabaseTestCase;

/**
 * A batch many times past MySQL's max_allowed_packet meets no packet error: the server closes the connection without
 * saying why. Told by the batch being larger than the server, asked once more, takes, it refuses the reading in its
 * source's words as the packet error does; a connection lost on a batch the server takes is left as it came.
 */
final class RowWriterTest extends DatabaseTestCase
{
    private const REFUSAL = ['file', 'این فایل خراب است.'];

    public function testABatchPastWhatTheServerTakesIsRefusedThoughTheServerOnlyHangsUp(): void
    {
        $this->hangsUp();
        $import = $this->import();
        $writer = $this->writer($import, 4000);
        $writer->add('members', ['id' => '1', 'name' => str_repeat('x', 5000)]);

        try {
            $writer->flush([]);
            self::fail('past the packet');
        } catch (ValidationException $e) {
            self::assertSame(self::REFUSAL[1], $e->errors()[self::REFUSAL[0]][0] ?? null);
        }
        self::assertSame(0, ImportRow::query()->where('import_id', $import->id)->count(), 'nothing staged');
    }

    public function testAConnectionLostOnABatchTheServerTakesIsSaidAsItCame(): void
    {
        $this->hangsUp();
        $writer = $this->writer($this->import(), 64 * 1024 * 1024);
        $writer->add('members', ['id' => '1', 'name' => str_repeat('x', 5000)]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('server has gone away');
        $writer->flush([]);
    }

    /**
     * The database's own words are judged, never the statement the error quotes: a row whose text names the packet (a
     * ticket with a pasted MySQL error) on a batch the server takes leaves its failure as it came.
     */
    public function testARowThatNamesThePacketIsNoBatchPastIt(): void
    {
        $this->hangsUp();
        $writer = $this->writer($this->import(), 64 * 1024 * 1024);
        $writer->add('members', ['id' => '1', 'name' => "Got a packet bigger than 'max_allowed_packet' bytes"]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('server has gone away');
        $writer->flush([]);
    }

    /** Every staged row is refused the way MySQL hangs up on a statement past its packet. */
    private function hangsUp(): void
    {
        $table = $this->db()->getTablePrefix() . 'import_rows';
        $this->db()->statement("CREATE TRIGGER hangs_up BEFORE INSERT ON {$table} BEGIN SELECT RAISE(ABORT, 'MySQL server has gone away'); END");
    }

    private function import(): Import
    {
        return Import::query()->create(['bot_id' => 1, 'migrator' => 'tables', 'source' => ImportSource::Backup, 'phase' => ImportPhase::Reading]);
    }

    /** A writer over the test's database, whose server says it takes statements of `$most` bytes at most. */
    private function writer(Import $import, int $most): RowWriter
    {
        $db = $this->db();
        $server = new class ($db->getPdo(), $db->getDatabaseName(), $db->getTablePrefix(), $db->getConfig()) extends SQLiteConnection {
            public int $most = 0;

            /** Inside the test's own transaction: a savepoint, never a second transaction on the same handle. */
            public function within(int $level): static
            {
                $this->transactions = $level;

                return $this;
            }

            /** @param array<array-key, mixed> $bindings */
            public function selectOne($query, $bindings = [], $useReadPdo = true): mixed
            {
                return str_contains((string) $query, '@@max_allowed_packet') ? (object) ['most' => $this->most] : parent::selectOne($query, $bindings, $useReadPdo);
            }
        };
        $server->most = $most;

        return new RowWriter($server->within($db->transactionLevel()), $this->service(Encrypter::class), $import, [], self::REFUSAL);
    }
}

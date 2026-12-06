<?php

declare(strict_types=1);

namespace App\Modules\Imports\Sources;

use App\Core\Application;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\Encrypter;
use App\Modules\Imports\Exceptions\ImportRefusedException;
use App\Modules\Imports\Models\Import;
use App\Modules\Imports\Staging\Table;
use Illuminate\Database\Connection;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Database\QueryException;

/**
 * Stages rows into `import_rows` a batch at a time, each batch written together with where the reading got to — in one
 * transaction, so a reading stopped anywhere (its time up, the process killed) has staged every row once. A row is
 * kept as the migrator reads it: its columns (all the source's when it names none), a missing one null, every value
 * valid UTF-8, its secrets encrypted with APP_KEY. One row larger than the host's database takes in a statement refuses
 * the reading in its source's words (`tooLarge`), as every step would meet it again.
 */
final class RowWriter
{
    /** The rows one insert writes: three values each, within any driver's limit for one statement (SQLite's oldest, 999). */
    public const BATCH = 300;

    /**
     * The staged bytes past which a batch is full however few its rows: large rows never outgrow a host's memory_limit,
     * nor one insert MySQL's max_allowed_packet — escaped, under 1 MB, the least a host sets it to (4 MB by MySQL 5.7's
     * default; XAMPP's 1 MB).
     */
    public const BATCH_BYTES = 256 * 1024;

    /** MySQL's number for a statement larger than its max_allowed_packet. */
    private const PACKET_TOO_LARGE = 1153;

    /** Where the import's reading keeps how many rows it has staged in all. */
    public const STAGED = 'staged';

    /**
     * Where the import's reading keeps the version that began it (begun()): a reading an earlier one began staged what
     * that version read (Imports::read()).
     */
    public const BY = 'by';

    /** @var list<array{import_id: int, table_name: string, data: string}> */
    private array $pending = [];

    /** The bytes of the rows waiting to be flushed. */
    private int $bytes = 0;

    /**
     * @param array<string, Table> $tables
     * @param array{string, string}|null $tooLarge The field and the words the reading is refused with when a batch is
     *                                             larger than this host's database takes in one statement — a row past
     *                                             its max_allowed_packet, which every step would meet again —; null
     *                                             leaves the database's error as it came
     */
    public function __construct(
        private readonly Connection $db,
        private readonly Encrypter $encrypter,
        private readonly Import $import,
        private readonly array $tables,
        private readonly ?array $tooLarge = null,
    ) {}

    /** Text as valid UTF-8: what is not is replaced, never refused. */
    public static function utf8(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
    }

    /**
     * A row of the migrator's `$table`, staged with the next flush().
     *
     * @param array<string, ?string> $row By the migrator's names of the columns (Names)
     */
    public function add(string $table, array $row): void
    {
        $read = $this->tables[$table] ?? new Table();
        $data = [];
        foreach ($read->columns ?? array_keys($row) as $column) {
            $value = $row[$column] ?? null;
            if ($value !== null) {
                $value = self::utf8($value);
                if (in_array($column, $read->secrets, true)) {
                    $value = $this->encrypter->encrypt($value);
                }
            }
            $data[self::utf8((string) $column)] = $value;
        }
        $json = json_encode($data, JSON_FORCE_OBJECT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->pending[] = ['import_id' => $this->import->id, 'table_name' => $table, 'data' => $json];
        $this->bytes += strlen($json);
    }

    /** Whether a batch is waiting to be flushed: BATCH rows, or BATCH_BYTES of them. */
    public function full(): bool
    {
        return count($this->pending) >= self::BATCH || $this->bytes >= self::BATCH_BYTES;
    }

    /**
     * What a reading begins with: the version beginning it (BY).
     *
     * @return array{by: string}
     */
    public static function begun(): array
    {
        return [self::BY => Application::VERSION];
    }

    /**
     * The rows added since the last flush, staged, with the import's reading — and the schema, when given — saved in the
     * same transaction. The reading keeps how many rows are staged in all (STAGED), so a staged copy that lost rows since
     * (a restore empties it) is told before the reading goes on as though it had them (Imports).
     *
     * @param array<string, mixed> $reading
     * @param array<string, list<string>>|null $schema
     * @throws ValidationException `tooLarge`'s refusal: a batch past the database's max_allowed_packet
     */
    public function flush(array $reading, ?array $schema = null): void
    {
        $reading[self::STAGED] = (int) ($this->import->reading[self::STAGED] ?? 0) + count($this->pending);
        $statement = 0;
        $this->db->beginTransaction();
        try {
            foreach (array_chunk($this->pending, self::BATCH) as $batch) {
                $statement = self::bytesOf($batch);
                $this->db->table('import_rows')->insert($batch);
            }
            $statement = 0;
            $this->import->reading = $reading;
            if ($schema !== null) {
                $this->import->schema = $schema;
            }
            $this->import->save();
            $this->db->commit();
        } catch (\Throwable $e) {
            // What went wrong is what is said: MySQL closes the connection after a statement past its packet, so the
            // rollback's own failure would say only that.
            try {
                $this->db->rollBack();
            } catch (\Throwable) {
            }
            if ($this->tooLarge !== null && $e instanceof QueryException && $this->pastPacket($e, $statement)) {
                throw ImportRefusedException::on(...$this->tooLarge);
            }

            throw $e;
        }
        $this->pending = [];
        $this->bytes = 0;
    }

    /**
     * Whether the database refused the insert of `$statement` bytes (0: no insert) for its size: MySQL's
     * ER_NET_PACKET_TOO_LARGE (1153) — or, for a statement many times past its max_allowed_packet, the connection the
     * server closes without saying why, told by the statement being larger than the server, asked once more, takes. The
     * database's own words are read, never the exception's whole message: that quotes the statement, rows and all.
     */
    private function pastPacket(QueryException $e, int $statement): bool
    {
        if (($e->errorInfo[1] ?? null) === self::PACKET_TOO_LARGE || str_contains((string) ($e->errorInfo[2] ?? ''), 'max_allowed_packet')) {
            return true;
        }
        if ($statement === 0 || !(new LostConnectionDetector())->causedByLostConnection($e->getPrevious() ?? $e)) {
            return false;
        }

        try {
            $most = $this->db->selectOne('SELECT @@max_allowed_packet AS most');
        } catch (\Throwable) {
            return false;
        }

        return is_object($most) && is_numeric($most->most ?? null) && $statement > (int) $most->most;
    }

    /**
     * The bytes an insert of `$batch` sends, about: its values, with room for the statement around them.
     *
     * @param list<array{import_id: int, table_name: string, data: string}> $batch
     */
    private static function bytesOf(array $batch): int
    {
        $bytes = 1024;
        foreach ($batch as $row) {
            $bytes += strlen($row['table_name']) + strlen($row['data']) + 32;
        }

        return $bytes;
    }
}

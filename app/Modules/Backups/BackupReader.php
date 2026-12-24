<?php

declare(strict_types=1);

namespace App\Modules\Backups;

use App\Core\Application;
use App\Core\Database\Schema;
use App\Core\Exceptions\ValidationException;
use App\Core\Security\Encrypter;
use App\Modules\Backups\Exceptions\BackupRefusals;
use App\Modules\Bots\Models\Bot;

/**
 * Reads a backup file BackupWriter wrote. read() checks it whole before anything is restored: a backup of AmoBot, signed
 * by this installation's key over every line, by this version or an older one no older than the oldest it restores
 * (BackupTables::OLDEST_RESTORABLE), holding only the tables its scope holds — and, a shop's, only that shop's rows
 * (ShopRows). An upload is a stranger's file until its signature verifies: before that nothing past its header is
 * decoded, and no more than PIECE_BYTES of it is in memory at once. rows() then gives its rows, a line at a time.
 */
final class BackupReader
{
    /** The most of a file read at once before its signature verifies: more than a header, its first line, weighs. */
    private const PIECE_BYTES = 65536;

    /** How the signature's line, the last, begins: every other holds a row (a list), a table, the counts or the header. */
    private const SIGNATURE_LINE = '{"signature":';

    public function __construct(
        private readonly Encrypter $encrypter,
        private readonly Schema $schema,
    ) {}

    /** @throws ValidationException (BackupRefusals' words) when the file is none the shop restores */
    public function read(string $path): BackupContents
    {
        $file = @gzopen($path, 'rb');
        if ($file === false) {
            throw BackupRefusals::because(BackupRefusals::NOT_A_BACKUP);
        }

        try {
            return $this->check($file);
        } finally {
            gzclose($file);
        }
    }

    /**
     * The version a file's header names, read from its first line alone and unchecked — for a file this installation
     * wrote itself (a state kept before a restore), where checking it whole would read it all; null for one naming none.
     */
    public function version(string $path): ?string
    {
        $file = @gzopen($path, 'rb');
        if ($file === false) {
            return null;
        }
        try {
            $version = self::header($file)['app_version'] ?? null;
        } finally {
            gzclose($file);
        }

        return is_string($version) && $version !== '' ? $version : null;
    }

    /**
     * Each row of the file, with its table and columns, in the file's order — of a file read() took.
     *
     * @return \Generator<int, array{string, list<string>, list<mixed>}>
     */
    public function rows(string $path): \Generator
    {
        $file = gzopen($path, 'rb');
        if ($file === false) {
            throw new \RuntimeException("The backup {$path} cannot be read.");
        }

        try {
            gzgets($file);
            $table = null;
            $columns = [];
            while (($line = gzgets($file)) !== false) {
                $document = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                if (array_is_list($document)) {
                    yield [(string) $table, $columns, $document];
                } elseif (isset($document['table'])) {
                    [$table, $columns] = [$document['table'], $document['columns']];
                } else {
                    return;
                }
            }
        } finally {
            gzclose($file);
        }
    }

    /** @param resource $file */
    private function check($file): BackupContents
    {
        $header = self::header($file);
        if (($header['format'] ?? null) !== BackupWriter::FORMAT || !is_int($header['format_version'] ?? null)) {
            throw BackupRefusals::because(BackupRefusals::NOT_A_BACKUP);
        }

        // A shop's file names an agent's shop: the main shop is backed up only with the whole installation.
        $id = $header['shop']['id'] ?? null;
        $scope = match (true) {
            ($header['scope'] ?? null) !== 'shop' => BackupScope::installation(),
            is_int($id) && $id > Bot::MAIN => BackupScope::shop($id),
            default => throw BackupRefusals::because(BackupRefusals::NOT_A_BACKUP),
        };
        if (!$this->isSigned($file)) {
            throw BackupRefusals::because(BackupRefusals::BROKEN);
        }

        $columns = [];
        $rows = [];
        $declared = null;
        $guard = new ShopRows($scope);
        $table = null;
        gzrewind($file);
        gzgets($file);
        while ($declared === null && ($line = gzgets($file)) !== false) {
            $document = json_decode($line, true);
            if (is_array($document) && array_is_list($document) && $table !== null) {
                $rows[$table]++;
                $guard->row($table, $columns[$table], $document);
            } elseif (is_string($document['table'] ?? null) && is_array($document['columns'] ?? null) && !isset($columns[$document['table']])) {
                $table = $document['table'];
                $columns[$table] = array_values(array_map('strval', $document['columns']));
                $rows[$table] = 0;
            } elseif (is_array($document['end']['rows'] ?? null)) {
                $declared = $document['end']['rows'];
            } else {
                throw BackupRefusals::because(BackupRefusals::BROKEN);
            }
        }
        if ($declared !== $rows) {
            throw BackupRefusals::because(BackupRefusals::BROKEN);
        }

        $version = (string) ($header['app_version'] ?? '');
        if ($version === '' || version_compare($version, Application::VERSION, '>')) {
            throw BackupRefusals::because(sprintf(BackupRefusals::NEWER, $version, Application::VERSION));
        }
        if (version_compare($version, BackupTables::OLDEST_RESTORABLE, '<')) {
            throw BackupRefusals::because(sprintf(BackupRefusals::OLDER, $version, Application::VERSION, BackupTables::OLDEST_RESTORABLE));
        }
        // Only what its scope holds — signed by this installation's own writer, so never otherwise but for a bug.
        if (array_diff(array_keys($columns), BackupTables::of($scope, $this->schema->tables())) !== [] || $guard->strays()) {
            throw BackupRefusals::because(BackupRefusals::STRAY_ROWS);
        }

        $shop = $scope->shop === null ? null : ['id' => $scope->shop, 'username' => self::text($header['shop']['username'] ?? null), 'title' => self::text($header['shop']['title'] ?? null)];

        return new BackupContents($scope, $shop, $version, (string) ($header['made_at'] ?? ''), $rows);
    }

    /**
     * The file's header, its first line; none when that is no JSON object, or longer than a header is.
     *
     * @param resource $file At its start
     * @return array<array-key, mixed>
     */
    private static function header($file): array
    {
        $first = gzgets($file, self::PIECE_BYTES);
        $header = is_string($first) ? json_decode($first, true) : null;

        return is_array($header) ? $header : [];
    }

    /**
     * Whether the file ends in this installation's signature over every line before it.
     *
     * @param resource $file
     */
    private function isSigned($file): bool
    {
        $signature = hash_init('sha256', HASH_HMAC, $this->encrypter->macKey(BackupWriter::PURPOSE));
        $startsLine = true;
        gzrewind($file);
        while (($piece = gzgets($file, self::PIECE_BYTES)) !== false) {
            if ($startsLine && str_starts_with($piece, self::SIGNATURE_LINE)) {
                $given = json_decode($piece, true)['signature'] ?? null;

                return is_string($given) && hash_equals(hash_final($signature), $given) && gzgets($file, 2) === false;
            }
            hash_update($signature, $piece);
            $startsLine = str_ends_with($piece, "\n");
        }

        return false;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}

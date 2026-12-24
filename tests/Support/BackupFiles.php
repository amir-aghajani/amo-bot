<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Security\Encrypter;
use App\Modules\Backups\BackupReader;
use App\Modules\Backups\BackupScope;
use App\Modules\Backups\BackupWriter;
use App\Modules\Backups\Restorer;

/**
 * Backup files for a test of a DatabaseTestCase: one made now (backup()), one restored as the panel restores it
 * (restore()), and one changed line by line and signed again (rewritten()) — by a hand, by another installation, or into
 * what an earlier version wrote (olderFile()).
 */
trait BackupFiles
{
    /** A backup of `$scope` made now, in a scratch folder. */
    protected function backup(BackupScope $scope): string
    {
        $path = $this->backupPath();
        $this->service(BackupWriter::class)->write($scope, $path);

        return $path;
    }

    /**
     * The file restored as it is, every key holding after it: the rows put back, and what the admin is told first.
     *
     * @return array{array<string, int>, list<string>}
     */
    protected function restore(string $path): array
    {
        $contents = $this->service(BackupReader::class)->read($path);
        $restorer = $this->service(Restorer::class);
        $analysis = $restorer->analyse($path, $contents);
        $restored = $restorer->restore($path, $contents, $analysis)['rows'];
        self::assertSame([], $this->db()->select('PRAGMA foreign_key_check'), 'every key holds after the restore');

        return [$restored, $analysis->warnings()];
    }

    /**
     * The file with each line but the signature as `$change` makes it (null: left out), signed again — with this
     * installation's key, or `$key` — or (`$resign` false) under its old signature, as a hand that edits it leaves it.
     *
     * @param \Closure(string, int): ?string $change The line, its break with it, and its place
     */
    protected function rewritten(string $path, \Closure $change, bool $resign = true, ?string $key = null): string
    {
        $lines = gzfile($path) ?: [];
        $signed = (string) array_pop($lines);
        $signature = hash_init('sha256', HASH_HMAC, $key ?? $this->service(Encrypter::class)->macKey(BackupWriter::PURPOSE));
        $out = '';
        foreach ($lines as $i => $line) {
            $changed = $change($line, $i);
            if ($changed !== null) {
                hash_update($signature, $changed);
                $out .= $changed;
            }
        }
        $copy = $this->backupPath();
        file_put_contents($copy, (string) gzencode($out . ($resign ? json_encode(['signature' => hash_final($signature)]) . "\n" : $signed)));

        return $copy;
    }

    /**
     * The file as `$version` wrote it: its header naming it, without the tables and the columns (of any table) that came
     * after it, signed as this installation signs.
     *
     * @param list<string> $tables
     * @param list<string> $columns
     */
    protected function olderFile(string $path, string $version, array $tables = [], array $columns = []): string
    {
        $skipping = false;
        $dropped = [];
        $older = $this->rewritten($path, static function (string $line, int $i) use ($version, $tables, $columns, &$skipping, &$dropped): ?string {
            $document = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($i === 0) {
                $document['app_version'] = $version;
            } elseif (isset($document['table'])) {
                $skipping = in_array($document['table'], $tables, true);
                $dropped = array_intersect($document['columns'], $columns);
                $document['columns'] = array_values(array_diff($document['columns'], $columns));
            } elseif (isset($document['end'])) {
                $skipping = false;
                $document['end']['rows'] = array_diff_key($document['end']['rows'], array_flip($tables));
            } else {
                $document = array_values(array_diff_key($document, $dropped));
            }

            return $skipping ? null : self::backupLine($document);
        });
        $contents = $this->service(BackupReader::class)->read($older);
        self::assertSame([$version, []], [$contents->appVersion, array_intersect($tables, array_keys($contents->rows))]);

        return $older;
    }

    /**
     * A line of a backup file, as BackupWriter writes one.
     *
     * @param array<array-key, mixed> $document
     */
    protected static function backupLine(array $document): string
    {
        return json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
    }

    private function backupPath(): string
    {
        return $this->scratchDir() . '/' . bin2hex(random_bytes(4)) . '.json.gz';
    }
}

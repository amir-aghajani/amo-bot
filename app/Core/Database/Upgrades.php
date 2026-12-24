<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Support\Files;
use Illuminate\Database\Connection;

/**
 * Runs database/upgrades/<version>.php files: each returns `static function (Builder $schema, Connection $db): void`
 * and brings a database of the release before up to that version. A shop runs, in version order, the upgrades newer
 * than its database (the version Installation records) and not newer than its code; the caller records the version
 * after each, so a failed upgrade is where the next try starts. A fresh install runs none.
 *
 * One with work for more than a request takes a third argument, `?Closure $rest = null` (none from a caller that does not
 * stop, nor from 0.12.1's updater), and calls it after each piece of work that is kept, never inside a transaction, with
 * how far it is in percent where it knows: the run may end there, and the next one goes on from what the database shows.
 */
final class Upgrades
{
    /** An upgrade's file name: the version it brings the database to. */
    public const FILE = '/^(\d+\.\d+\.\d+)\.php\z/';

    public function __construct(private readonly Connection $db) {}

    /**
     * The upgrade files in `$folder` newer than `$from` and not newer than `$to`, by version, in version order.
     *
     * @return array<string, string>
     * @throws \UnexpectedValueException for a PHP file there that no version names: an upgrade that would never run
     */
    public function pending(string $folder, string $from, string $to): array
    {
        $pending = [];
        foreach (Files::in($folder, '.php') as $file) {
            if (preg_match(self::FILE, basename($file), $name) !== 1) {
                throw new \UnexpectedValueException(basename($file) . ' is in database/upgrades, but no version names it.');
            }
            if (version_compare($name[1], $from, '>') && version_compare($name[1], $to, '<=')) {
                $pending[$name[1]] = $file;
            }
        }
        uksort($pending, version_compare(...));

        return $pending;
    }

    /**
     * Run the pending upgrades in order; `$ran` is called with each version as soon as its upgrade is done, `$alive`
     * before every statement an upgrade sends — between its steps and its batches, whatever the upgrade's file —, so
     * whoever runs a long one can say it is still at work. `$enough` is asked wherever an upgrade may be left for another
     * request, with how far it is in percent (null: not said); true ends the run there.
     *
     * @param \Closure(string): void $ran
     * @param (\Closure(): void)|null $alive
     * @param (\Closure(int|null): bool)|null $enough
     * @return bool Whether they are all done; false when `$enough` ended the run
     * @throws UpgradeFailedException naming the upgrade that failed: the ones before it are done
     */
    public function run(string $folder, string $from, string $to, \Closure $ran, ?\Closure $alive = null, ?\Closure $enough = null): bool
    {
        $rest = $enough === null ? null : static function (?int $percent = null) use ($enough): void {
            if ($enough($percent)) {
                throw new UpgradePausedException();
            }
        };
        $pending = $this->pending($folder, $from, $to);
        // A connection keeps what it was told to call: `$alive` is let go here once the upgrades are over.
        $this->db->beforeExecuting(static function () use (&$alive): void {
            if ($alive !== null) {
                $alive();
            }
        });
        try {
            foreach ($pending as $version => $file) {
                try {
                    $upgrade = require $file;
                    if (!$upgrade instanceof \Closure) {
                        throw new \UnexpectedValueException(basename($file) . ' returns no upgrade.');
                    }
                    $upgrade($this->db->getSchemaBuilder(), $this->db, $rest);
                } catch (UpgradePausedException) {
                    return false;
                } catch (\Throwable $e) {
                    throw new UpgradeFailedException($version, $e);
                }
                $ran($version);
                if ($version !== array_key_last($pending) && $enough !== null && $enough(null)) {
                    return false;
                }
            }
        } finally {
            $alive = null;
        }

        return true;
    }
}

<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Support\Files;

/**
 * Whether the shop is installed: the installer writes storage/installed.lock when it is done. The lock also records
 * the version the database is at — set at install, moved by every upgrade (moveTo()) — where the next upgrades start.
 */
final class Installation
{
    /** The version of a database whose lock names none: installed by the first release, which did not write it. */
    public const FIRST_RELEASE = '0.1.0';

    /**
     * The lock's one line: when the shop was installed, then the version its database is at — or that version alone, as an
     * owner writes the file by hand.
     */
    private const LOCK = '/^(?:\x{FEFF})?(?:(?<at>\d{4}-\d\d-\d\dT\S+)(?:\s+(?<version>\d+\.\d+\.\d+))?|v?(?<alone>\d+\.\d+\.\d+))\z/u';

    public function __construct(private readonly string $lockPath) {}

    public function isInstalled(): bool
    {
        return is_file($this->lockPath);
    }

    /**
     * Write the lock: when, and the version the database is at — the app's own, or the older one of a shop whose lock was
     * lost (Database\DatabaseVersion).
     *
     * @throws \RuntimeException when it cannot be written
     */
    public function markInstalled(string $version = Application::VERSION): void
    {
        $this->write(date('c'), $version);
    }

    /** The version the database is at; null when the lock cannot be read or says neither a time nor a version: none is guessed. */
    public function version(): ?string
    {
        $lock = $this->read();

        return $lock === null ? null : $lock['version'] ?? self::FIRST_RELEASE;
    }

    /**
     * Whether the installed shop's database is older than the app's files — its upgrades are under way, were cut short, or
     * wait for files put in place by hand —, or its lock does not say (version()). The shop is held meanwhile
     * (Modules\Updates), whatever became of the work.
     */
    public function isBehind(): bool
    {
        if (!$this->isInstalled()) {
            return false;
        }
        $version = $this->version();

        return $version === null || version_compare($version, Application::VERSION, '<');
    }

    /** Whether the shop's own work may run (the scheduler, bot:poll, import:run): installed, and not held. */
    public function isOpen(): bool
    {
        return $this->isInstalled() && !$this->isBehind();
    }

    /**
     * Record that the database is now at `$version` (after an upgrade, an update or a rollback).
     *
     * @throws \RuntimeException when it cannot be written
     */
    public function moveTo(string $version): void
    {
        $this->write($this->read()['at'] ?? date('c'), $version);
    }

    /** @return array{at: string|null, version: string|null}|null What the lock's line says; null for one that says neither */
    private function read(): ?array
    {
        if (preg_match(self::LOCK, trim(Files::read($this->lockPath) ?? ''), $line, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }

        return ['at' => $line['at'], 'version' => $line['version'] ?? $line['alone']];
    }

    private function write(string $installedAt, string $version): void
    {
        Files::writeAtomically($this->lockPath, $installedAt . ' ' . $version . PHP_EOL);
    }
}

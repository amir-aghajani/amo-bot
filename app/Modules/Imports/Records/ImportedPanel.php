<?php

declare(strict_types=1);

namespace App\Modules\Imports\Records;

/**
 * A VPN panel the other bot sold on (Survey::$panels): the owner maps it to one of this shop's servers, has it added as a
 * new one, or leaves its services behind. Its services are found on the server it maps to by their client names.
 */
final class ImportedPanel
{
    /** @param array<string, mixed> $connection */
    public function __construct(
        /** What the other bot's services name it by (its own panel name or id): ImportedService::$panelKey. */
        public readonly string $key,
        public readonly string $name,
        /** The other bot's word for its kind ('marzban', 'x-ui_single' …), shown as it is. */
        public readonly string $type,
        /** The panel's address as the other bot kept it: a screen shows shownAddress(). */
        public readonly ?string $url,
        /** The panel connector its server is added through (PanelDriver::key()); null when the import does not bring it. */
        public readonly ?string $driver,
        /**
         * Why it does not come, in the owner's words, when `$driver` is null: no connector speaks to it, or the import
         * does not bring its kind yet.
         */
        public readonly ?string $unsupported,
        /**
         * The server form's values that add it as a server of this shop (`driver`'s form, as ServerService takes them:
         * `base_url`, `username`, `password`, `api_token` …) — its secrets in it, so it never leaves the server; empty
         * when it cannot be added.
         */
        public readonly array $connection,
        /** Its services the import would look for on it: those the other bot has running, and those it found gone (the newest of a client name). */
        public readonly int $services,
        /** The other bot sold on it: one it had closed to new sales comes as a server switched off. */
        public readonly bool $active = true,
        /** The most services the other bot sold on it (servers.capacity); null for no limit. */
        public readonly ?int $capacity = null,
        /**
         * The free tests it gave, as a server added of it keeps them (TestServers' form: `test_enabled`, `test_traffic_mb`,
         * `test_duration_hours`, `test_on_hold`); null when the other bot kept none this shop can hold.
         *
         * @var array{test_enabled: bool, test_traffic_mb: int, test_duration_hours: int, test_on_hold: bool}|null
         */
        public readonly ?array $test = null,
    ) {}

    /**
     * The address a screen shows, what the owner recognises the panel by: its scheme (when the other bot kept one), host,
     * port and path. A login written in it, a query and a fragment are left out — any may be a key. Null for none, and for
     * one that cannot be told apart from a login in it (a password with a «/», «?» or «#» of its own).
     */
    public function shownAddress(): ?string
    {
        $url = trim((string) $this->url);
        $schemeless = !str_contains($url, '://');
        $parts = parse_url($schemeless ? "https://{$url}" : $url);
        if (!is_array($parts) || ($parts['host'] ?? '') === '' || str_contains(($parts['path'] ?? '') . ($parts['query'] ?? '') . ($parts['fragment'] ?? ''), '@')) {
            return null;
        }

        return ($schemeless ? '' : ($parts['scheme'] ?? 'https') . '://') . $parts['host'] . (isset($parts['port']) ? ":{$parts['port']}" : '') . ($parts['path'] ?? '');
    }

    /** Whether the core can add it as a server of this shop. */
    public function addable(): bool
    {
        return $this->driver !== null && $this->connection !== [];
    }
}

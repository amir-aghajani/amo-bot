<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Application;
use App\Core\Installation;
use Illuminate\Database\Connection;

/**
 * The version a database is at by what is in it, for where storage/installed.lock does not say so: missing (the
 * installer), unreadable, or saying more than the database has (an older copy imported beside the newer lock, an update
 * that found no upgrade to run). Each upgrade is known by what it adds last (SIGNS); one that leaves nothing to see is read
 * as the version before, and so runs again, as every upgrade may.
 */
final class DatabaseVersion
{
    /**
     * What each upgrade of database/upgrades/ leaves in the tables, its last steps: `table`, `table.column`, or
     * `!table.column` for a column it drops — no other upgrade's work, and never undone by a later one. An upgrade that
     * changes rows alone leaves none.
     *
     * @var array<string, list<string>>
     */
    public const SIGNS = [
        '0.2.0' => ['referral_alerts', 'subscriptions.duration_hours', '!subscriptions.duration_days'],
        '0.3.0' => ['test_accounts', 'subscriptions.ended_at'],
        '0.4.0' => ['orders.quota_was'],
        '0.5.0' => ['payment_cards', 'bot_hidden_servers'],
        '0.6.0' => ['payments.checked_at'],
        '0.7.0' => ['ticket_messages.request_key'],
        '0.7.1' => [],
        '0.8.0' => ['mini_apps', 'websites.phone_login'],
        '0.9.0' => ['users.phone_exempt', 'deposits'],
        '0.10.3' => ['agency_requests.extended_to'],
        '0.11.0' => ['sales.category_ids'],
        '0.11.1' => ['tutorial_media', 'orders.refunded_amount', 'subscriptions.counted_used_bytes'],
        '0.11.2' => ['customer_groups.with_referrals', 'payment_card_groups'],
        '0.12.0' => ['subscriptions.configs'],
        '0.12.1' => ['server_inbounds.package_price', 'subscriptions.credentials'],
        '0.13.0' => ['subscriptions.moving', 'broadcasts.interrupted', 'payments.receipt_digest', 'grant_shares', 'grant_parts.moved', 'server_migrations.carrying', '!grant_parts.last_subscription_id', '!loyalty_tiers.sort'],
        '0.15.0' => ['chain_asks.looked'],
        '0.15.1' => ['subscriptions.freeze_tried_at'],
    ];

    /**
     * Tables the first release made, the last of its own in database/schema.php's order among them: a database with them
     * is a shop's, not one an installation was cut short on.
     */
    public const SHOPS = ['orders', 'custom_emojis'];

    /** @var array<string, list<string>> The columns read of each table; none: it is not there */
    private array $columns = [];

    public function __construct(private readonly Connection $db) {}

    /** Whether a shop's tables are there, of whichever version. */
    public function isShop(): bool
    {
        $this->columns = [];

        return array_filter(self::SHOPS, fn(string $table): bool => $this->columnsOf($table) === []) === [];
    }

    /** The version whose upgrade was the last to run here: the app's own when nothing is left to run. */
    public function read(): string
    {
        $version = $this->shortOf(Application::VERSION);
        if ($version !== null) {
            return $version;
        }
        // The newest upgrades may be ones that leave nothing to see: they run (again).
        $last = array_key_last(self::SIGNS);
        $seen = array_key_last(array_filter(self::SIGNS));

        return $seen === $last ? Application::VERSION : $seen;
    }

    /**
     * The version the database is really at when it lacks something an upgrade up to `$version` adds; null when it lacks
     * nothing. A handful of questions about its tables: for a screen the owner opens, never for every request.
     */
    public function shortOf(string $version): ?string
    {
        $this->columns = [];
        $at = Installation::FIRST_RELEASE;
        foreach (self::SIGNS as $upgrade => $signs) {
            if (version_compare($upgrade, $version, '>')) {
                break;
            }
            foreach ($signs as $sign) {
                if (!$this->has($sign)) {
                    return $at;
                }
            }
            $at = $signs === [] ? $at : $upgrade;
        }

        return null;
    }

    private function has(string $sign): bool
    {
        $gone = str_starts_with($sign, '!');
        [$table, $column] = explode('.', ltrim($sign, '!')) + [1 => null];
        $columns = $this->columnsOf($table);

        return $gone ? !in_array($column, $columns, true) : ($column === null ? $columns !== [] : in_array($column, $columns, true));
    }

    /** @return list<string> */
    private function columnsOf(string $table): array
    {
        return $this->columns[$table] ??= array_values($this->db->getSchemaBuilder()->getColumnListing($table));
    }
}

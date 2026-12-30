<?php

declare(strict_types=1);

namespace App\Modules\Backups;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

/**
 * What a backup holds, table by table — every table of database/schema.php is one of four kinds, so a table a later
 * version adds cannot be left out unnoticed (BackupTablesTest):
 * - a shop's own (SHOP): its rows carry the shop's `bot_id`;
 * - a shop's by its parent (CHILDREN): a row of a shop's row — a plan's servers, a ticket's messages;
 * - the owner's (OWNER): the installation's servers, its agents' terms and traffic, its mass grants and moves, what it
 *   keeps from an agent's shop — in a backup of the whole installation alone, and never touched by a shop's restore;
 * - what is true only now (TRANSIENT): sign-ins, chats half-way, a queue, an idempotency window, the panels' feed —
 *   never in a backup: restored, an old sign-in would open again.
 *
 * In the order database/schema.php makes them, a parent before its rows: a restore inserts in this order and deletes in
 * the reverse.
 */
final class BackupTables
{
    /**
     * The oldest version whose file a restore takes. A file's rows are cut to today's columns as they go in, and only then
     * do the upgrades since its version run (Restorer::restore()): data an upgrade moves — a column renamed, a value
     * carried into another table — would be lost on the way. An upgrade that moves data raises this to its own version,
     * so a file made before it is refused rather than restored without it (docs/Backups.md).
     */
    public const OLDEST_RESTORABLE = '0.8.0';

    /** A shop's own rows, found by their `bot_id`. */
    public const SHOP = [
        'settings', 'users', 'wallet_transactions', 'wallet_transfers', 'customer_groups', 'websites', 'mini_apps',
        'account_merges', 'notifications', 'plan_categories', 'plans', 'subscriptions', 'test_accounts', 'payment_methods',
        'payment_cards', 'payment_method_users', 'discount_codes', 'sales', 'loyalty_tiers', 'cashback_rules', 'wheel_prizes',
        // «هدیه همراه خرید»: the offers (their gifts are CHILDREN), and what each order was promised and given.
        'gift_offers', 'orders', 'order_gifts', 'gift_codes',
        'wheel_spins', 'cashbacks', 'lottery_draws', 'payments', 'usage_charges', 'deposits', 'referral_commissions', 'referral_bonuses', 'referral_rewards',
        'referral_alerts', 'tickets', 'reviews',
        // «آموزش»: its rows alone — a media item's file (storage/uploads/tutorials) is not in a backup, as receipts and
        // ticket pictures are not; restored without it, the item is skipped where it is shown until it is sent again.
        'tutorial_platforms', 'tutorial_guides', 'tutorial_media',
        'bot_channels', 'broadcasts', 'report_chats', 'report_topics', 'custom_emojis',
        // What the shop's imports of another bot brought (Imports\Links): a later import knows it again, so it goes with the
        // rows it names.
        'import_links',
    ];

    /**
     * A shop's rows found by their parent's, each as [its column naming the parent, the parent's table] — the parent a
     * SHOP table, or another child.
     *
     * @var array<string, array{string, string}>
     */
    public const CHILDREN = [
        'customer_group_user' => ['customer_group_id', 'customer_groups'],
        'payment_card_groups' => ['payment_card_id', 'payment_cards'],
        'plan_servers' => ['plan_id', 'plans'],
        'plan_server_inbounds' => ['plan_server_id', 'plan_servers'],
        'gift_items' => ['gift_offer_id', 'gift_offers'],
        'lottery_winners' => ['lottery_draw_id', 'lottery_draws'],
        'ticket_messages' => ['ticket_id', 'tickets'],
        'broadcast_pins' => ['broadcast_id', 'broadcasts'],
    ];

    /**
     * The owner's: the whole installation's backup holds them; a shop's backup and restore never do. Among them the owner's
     * imports of another bot (Imports) and their reports — an import's encrypted columns (`connection`, `panels`, set only
     * while it is open) as they are stored, like a server's password: only this installation's key reads them, and only it
     * signs a file its restore takes.
     */
    public const OWNER = [
        'bots', 'sequences', 'agency_levels', 'agency_requests', 'servers', 'server_inbounds', 'bot_hidden_servers', 'grants',
        'grant_parts', 'grant_shares', 'server_migrations', 'migration_failures', 'migration_leftovers', 'traffic_transactions', 'imports',
        'import_problems',
        // «نرخ ارز»: the installation's rates, which the plans' Toman prices were computed at — restored with them.
        'exchange_rates',
        // Payments made straight on a blockchain: a wallet serves any shop of the installation, and what a transfer paid or
        // an amount is kept for stays so whatever a shop's restore brings back.
        'chain_wallets', 'chain_transfers', 'chain_asks',
    ];

    /**
     * Never in a backup; a restore empties them — every row for the whole installation, the shop's (by its `bot_id`) for
     * a shop: a sign-in, a chat half-way, a queued report, a gift on its way.
     */
    public const TRANSIENT = [
        'change_versions', 'customer_sessions', 'auth_challenges', 'keyed_requests', 'request_keys', 'telegram_updates', 'telegram_sessions',
        'report_messages', 'import_rows', 'exchange_rate_history',
        // A gift on its way to a panel: restored days later, it would be looked for on a panel that has moved on since.
        'kept_gifts',
    ];

    /** Of the transient ones, what a restore keeps as it is: the panels' feed counts on, Telegram's updates stay answered once. */
    public const KEPT_ON_RESTORE = ['change_versions', 'telegram_updates'];

    /**
     * Of the transient ones, those of no shop, which only the whole installation's restore empties: an import's staged
     * copy of another bot's data (its panels' passwords among it), whose import is the owner's; the rates' history.
     */
    public const OWNERS_TRANSIENT = ['import_rows', 'exchange_rate_history'];

    /**
     * Columns of a shop's rows that are the owner's to set, kept as they are now by a shop's restore (a plan the owner
     * keeps from sale stays kept). Not the count a metered service's panel was last read at: a shop's restore works it out
     * with what the agent's traffic gave (ShopMeters).
     *
     * @var array<string, list<string>>
     */
    public const OWNERS_COLUMNS = ['plans' => ['hidden_by_owner']];

    /**
     * Columns of a shop's rows only the owner reads — why a delivery failed in full, the panel's address with it
     * (OrderDirectory::notes()) —, written empty in a shop's backup, which its agent downloads and gets in their report
     * group; a shop's restore keeps their values now.
     *
     * @var array<string, list<string>>
     */
    public const OWNER_ONLY_COLUMNS = ['orders' => ['diagnosis']];

    /**
     * Columns of a shop's rows naming who decided — the owner's login among them —, written in a shop's backup as anyone
     * but the owner reads them (Reviewers::shared(): «پشتیبانی» for the owner); a shop's restore keeps the owner's as
     * they are now.
     *
     * @var array<string, list<string>>
     */
    public const REVIEWER_COLUMNS = [
        'wallet_transactions' => ['reviewer'], 'orders' => ['created_by'], 'payments' => ['reviewer'], 'ticket_messages' => ['reviewer'],
        'reviews' => ['reviewer'], 'broadcasts' => ['reviewer'],
    ];

    /**
     * The owner's rows that name a shop's row, each as [table, column, the shop's table]: after a shop's restore, one
     * naming a row the restore left out names none (its foreign key's own rule, ON DELETE SET NULL).
     *
     * @var list<array{string, string, string}>
     */
    public const OWNERS_REFERENCES = [
        ['traffic_transactions', 'order_id', 'orders'],
        ['migration_failures', 'subscription_id', 'subscriptions'],
        ['migration_leftovers', 'subscription_id', 'subscriptions'],
        ['grants', 'customer_group_id', 'customer_groups'],
    ];

    /**
     * A shop's rows that name the owner's — a server, an inbound, an agency level — each as [table, column, the owner's
     * table, what a restore does when that row is gone now]: `refuse` (a service on a server that is gone: restored, it
     * would be a service on no server), `drop` (a plan's entry on it), `null` (an order's, a test's).
     *
     * @var list<array{string, string, string, 'refuse'|'drop'|'null'}>
     */
    public const SHOP_REFERENCES = [
        ['users', 'agency_level_id', 'agency_levels', 'null'],
        ['plan_servers', 'server_id', 'servers', 'drop'],
        ['plan_server_inbounds', 'server_inbound_id', 'server_inbounds', 'drop'],
        ['subscriptions', 'server_id', 'servers', 'refuse'],
        ['test_accounts', 'server_id', 'servers', 'null'],
        ['orders', 'server_id', 'servers', 'null'],
        ['usage_charges', 'server_id', 'servers', 'null'],
        ['import_links', 'import_id', 'imports', 'null'],
    ];

    /**
     * The tables a backup of `$scope` holds, in the schema's order.
     *
     * @param list<string> $schema Every table, in database/schema.php's order
     * @return list<string>
     */
    public static function of(BackupScope $scope, array $schema): array
    {
        $held = $scope->isShop() ? [...self::SHOP, ...array_keys(self::CHILDREN)] : [...self::SHOP, ...array_keys(self::CHILDREN), ...self::OWNER];

        return array_values(array_filter($schema, static fn(string $table): bool => in_array($table, $held, true)));
    }

    /** A table's rows of `$scope`: all of them for the installation; a shop's by its `bot_id`, or its parent's (CHILDREN). */
    public static function rows(Connection $db, string $table, BackupScope $scope): Builder
    {
        $query = $db->table($table);
        if ($scope->shop === null) {
            return $query;
        }
        if (in_array($table, self::SHOP, true)) {
            return $query->where('bot_id', $scope->shop);
        }
        [$column, $parent] = self::CHILDREN[$table] ?? throw new \LogicException("{$table} is no table of a shop's.");

        return $query->whereIn($column, self::rows($db, $parent, $scope)->select('id'));
    }
}

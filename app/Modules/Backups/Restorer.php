<?php

declare(strict_types=1);

namespace App\Modules\Backups;

use App\Core\Application;
use App\Core\Database\Schema;
use App\Core\Database\Upgrades;
use App\Core\Exceptions\ValidationException;
use App\Core\Installation;
use App\Modules\Auth\Services\Reviewers;
use App\Modules\Backups\Contracts\AgentTraffic;
use App\Modules\Backups\Exceptions\BackupRefusals;
use App\Modules\Bots\Models\Bot;
use App\Modules\Telegram\Admin\OwnerLinks;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Support\Text;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * Puts a checked backup file (BackupReader::read()) back in one transaction, all of it or nothing (docs/Backups.md):
 * - the whole installation: every table it holds emptied and filled from the file, the sign-ins, chats half-way and
 *   queued reports emptied (BackupTables::TRANSIENT); who is the owner in the bot (keepOwnerLinks()), each bot's webhook
 *   secret and the panels' sign-outs (keepSignOuts()), and which servers are frozen (KeptFreezes) stay as they are now;
 * - one shop: the same for its own rows alone — never the owner's (OWNERS_COLUMNS, OWNER_ONLY_COLUMNS,
 *   REVIEWER_COLUMNS), nor another shop's. A row naming a server that is gone now goes as its key would have it
 *   (SHOP_REFERENCES), and its «پرداخت به ازای مصرف» services go on from their panels' counts (ShopMeters). All of it
 *   in statements over sets of rows, never one a row: a shop with many orders restores as a small one does.
 * Either way a service is frozen with its server, or not, as the panels have it now (KeptFreezes).
 * What a file is too old to hold stays as it is now: «آموزش», the payment methods' rules, the cards' customer groups,
 * «هدیه همراه خرید» (the before…() checks). Once committed, the guides' files are set straight with the restored rows
 * (TutorialFiles::sweep()).
 * Columns a later version dropped are left out, columns it added take their default; a file of an older version then goes
 * through the upgrades since (each safe to repeat) — after the restore's commit, not in it: an upgrade's own changes to a
 * table commit on MySQL as they run, so one that fails leaves the rows restored — the whole installation's shop held
 * until its update screen runs what is left; one shop's file restored again runs it again.
 */
final class Restorer
{
    /** The values one insert carries at most: under any driver's limit (SQLite's oldest, 999). */
    private const INSERT_VALUES = 900;

    /**
     * «آموزش»'s tables (0.11.1), a parent before its children: a file made before them holds none, and they are left as
     * they are — they name only the bots and one another.
     */
    private const TUTORIALS = ['tutorial_platforms', 'tutorial_guides', 'tutorial_media'];

    /** The payment methods' allow and block lists (0.11.1): a file made before them holds no such table. */
    private const RULES = 'payment_method_users';

    /** The customer groups a card is shown to (0.11.2): a file made before them holds no such table. */
    private const CARD_GROUPS = 'payment_card_groups';

    /**
     * «هدیه همراه خرید»'s offers and their gifts (0.13.0), a parent before its children: a file made before them holds none,
     * and they are left as they are.
     */
    private const GIFTS = ['gift_offers', 'gift_items'];

    /** The version since which what a panel said is kept with its server's own secrets masked (`last_error`). */
    private const MASKED_ERRORS = '0.13.0';

    /** MySQL's errors for a value a row lacks, one too long or too large for its column, and one its column will not take. */
    private const EMPTY_VALUES = [1048, 1364];
    private const TOO_LONG_VALUES = [1264, 1406];
    private const OTHER_VALUES = [1265, 1366, 1906, 3105];

    /** The SQLSTATE classes of a value or a rule the row itself breaks: a data exception, an integrity constraint. */
    private const VALUE_STATES = ['22', '23'];

    /** @var array<string, list<string>> */
    private array $columns = [];

    /** @var array<string, list<string>> The columns the file holds of each table it restores rows into, as the restore goes */
    private array $fileColumns = [];

    public function __construct(
        private readonly Connection $db,
        private readonly Schema $schema,
        private readonly BackupReader $reader,
        private readonly Application $app,
        private readonly Reviewers $reviewers,
        private readonly TutorialFiles $tutorialFiles,
        private readonly AgentTraffic $traffic,
        private readonly Installation $installation,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * What restoring the file would leave out or change for what is gone since it was made — a shop's —, what it leaves as
     * it is (a file made before 0.11.1, 0.11.2 or 0.13.0), what it switches off (the cards keepCardGroups() would leave in no
     * group that the file brings back switched on: one off already is not switched off), the «پرداخت به ازای مصرف»
     * services it removes from their panels (ShopMeters), and whether it can be restored at all.
     *
     * @throws ValidationException when it cannot: services on servers that are gone
     */
    public function analyse(string $path, BackupContents $contents): BackupAnalysis
    {
        $keepsGroups = self::beforeCardGroups($contents);
        $cardGroups = $this->cardGroupsNow($contents->scope, $keepsGroups);
        /** @var array{payment_cards: array<int, true>, customer_groups: array<int, true>} $brought The cards the file brings back switched on and the groups it brings back, by id */
        $brought = ['payment_cards' => [], 'customer_groups' => []];
        $bring = static function (string $table, array $columns, array $row) use (&$brought): void {
            if (isset($brought[$table]) && ($table !== 'payment_cards' || self::switchedOn($columns, $row))) {
                $brought[$table][(int) self::value($columns, $row, 'id')] = true;
            }
        };

        if (!$contents->scope->isShop()) {
            foreach ($cardGroups === [] ? [] : $this->reader->rows($path) as [$table, $columns, $row]) {
                $bring($table, $columns, $row);
            }
            $off = self::leftInNoGroup($cardGroups, $brought['payment_cards'], $brought['customer_groups']);

            return new BackupAnalysis([], [], self::beforeTutorials($contents), self::beforeRules($contents), $keepsGroups, count($off), keepsGifts: self::beforeGifts($contents));
        }

        $named = [];
        $metered = [];
        foreach ($this->reader->rows($path) as [$table, $columns, $row]) {
            if ($table === 'subscriptions' && filter_var(self::value($columns, $row, 'metered'), FILTER_VALIDATE_BOOL)) {
                $metered[(int) self::value($columns, $row, 'id')] = ShopMeters::client(self::value($columns, $row, 'server_id'), self::value($columns, $row, 'remote_name'));
            }
            foreach (BackupTables::SHOP_REFERENCES as $i => [$referring, $column]) {
                if ($referring === $table && ($value = self::value($columns, $row, $column)) !== null) {
                    $named[$i][(string) $value] = ($named[$i][(string) $value] ?? 0) + 1;
                }
            }
            $bring($table, $columns, $row);
        }

        $missing = [];
        $counts = [];
        foreach (BackupTables::SHOP_REFERENCES as $i => [$table, , $owner, $rule]) {
            $ids = array_keys($named[$i] ?? []);
            $existing = $ids === [] ? [] : array_map('strval', $this->db->table($owner)->whereIn('id', $ids)->pluck('id')->all());
            $gone = array_values(array_diff(array_map('strval', $ids), $existing));
            if ($gone === []) {
                continue;
            }
            $missing[$i] = $gone;
            $rows = array_sum(array_map(static fn(string $id): int => $named[$i][$id], $gone));
            if ($rule === 'refuse') {
                throw BackupRefusals::because(sprintf(BackupRefusals::GONE_SERVERS, $rows, implode('، ', array_map(static fn(string $id): string => '#' . $id, $gone))));
            }
            $counts[$rule][$table] = ($counts[$rule][$table] ?? 0) + $rows;
        }

        $off = self::leftInNoGroup($cardGroups, $brought['payment_cards'], $brought['customer_groups']);
        $removed = ShopMeters::read($this->db, (int) $contents->scope->shop, $metered)->removed();

        return new BackupAnalysis($missing, $counts, self::beforeTutorials($contents), self::beforeRules($contents), $keepsGroups, count($off), $metered, $removed, self::beforeGifts($contents));
    }

    /**
     * Restore the file, all of it or nothing — but its rows naming one that is not there, which go as their key says
     * (Orphans): in an emergency everything else must come back.
     *
     * @return array{rows: array<string, int>, left_out: array<string, int>, unlinked: array<string, int>} By table: the
     *                                                                                                     rows put back, those left out, and those with a reference emptied
     * @throws ValidationException when the database will not take a row of the file (refusal())
     */
    public function restore(string $path, BackupContents $contents, BackupAnalysis $analysis): array
    {
        $scope = $contents->scope;
        $tables = BackupTables::of($scope, $this->schema->tables());
        $keptTutorials = self::beforeTutorials($contents) ? array_values(array_intersect($tables, self::TUTORIALS)) : [];
        $keptGifts = self::beforeGifts($contents) ? array_values(array_intersect($tables, self::GIFTS)) : [];
        $tables = array_values(array_diff($tables, $keptTutorials, $keptGifts));
        $keepsRules = self::beforeRules($contents);
        $keepsCardGroups = self::beforeCardGroups($contents);
        $deleteActs = ForeignKeys::deleteActs($this->db);
        $this->fileColumns = [];
        $older = version_compare($contents->appVersion, Application::VERSION, '<');
        // One shop's restore, which an agent may ask, never holds the others.
        $holds = $older && !$scope->isShop();
        $at = $this->installation->version() ?? Application::VERSION;

        $restore = fn(): array => ForeignKeys::without($this->db, fn(): array => $this->db->transaction(function () use ($path, $scope, $tables, $analysis, $deleteActs, $keptTutorials, $keptGifts, $keepsRules, $keepsCardGroups, $contents, $holds): array {
            // First: what the transaction reads from here on is as it is with the services' rows locked.
            $meters = $scope->shop !== null ? ShopMeters::read($this->db, $scope->shop, $analysis->metered) : null;
            $freezes = KeptFreezes::read($this->db, $scope);
            $owners = $scope->isShop() ? $this->ownersRows($scope, $deleteActs) : null;
            $bots = $scope->isShop() ? [] : $this->db->table('bots')->get(['id', 'panel_epoch', 'webhook_secret'])->all();
            $links = $scope->isShop() ? null : $this->ownerLinks();
            $methods = $this->methodsNow($scope, $keepsRules);
            $cardGroups = $this->cardGroupsNow($scope, $keepsCardGroups);
            $giftPlans = $keptGifts === [] ? [] : $this->giftPlansNow($scope);
            foreach (array_diff(BackupTables::TRANSIENT, BackupTables::KEPT_ON_RESTORE, $scope->isShop() ? BackupTables::OWNERS_TRANSIENT : []) as $table) {
                $this->db->table($table)->when($scope->shop !== null, static fn(Builder $query) => $query->where('bot_id', $scope->shop))->delete();
            }
            foreach (array_reverse($tables) as $table) {
                $this->rowsOf($table, $scope)->delete();
            }

            $rows = $this->insertAll($path, $tables, $analysis, $meters, $freezes);
            // Before what is put back beside the file's rows: that looks for the rows it names.
            $orphans = Orphans::settle($this->db, $tables, $scope);
            foreach ($orphans['left_out'] as $table => $count) {
                $rows[$table] -= $count;
            }
            if (array_filter($orphans) !== []) {
                $this->logger->warning('A backup held rows naming ones that are not there: left out {left_out}; unlinked {unlinked}', array_map(static fn(array $counts): string => (string) json_encode((object) $counts), $orphans));
            }
            $this->keepMethodRules($methods);
            $this->keepCardGroups($cardGroups, $scope);
            $this->keepGiftPlans($giftPlans);
            if (!$scope->isShop()) {
                $this->dropTutorialsOfBotsGone($keptTutorials);
                // Telegram's updates stay answered once (BackupTables::KEPT_ON_RESTORE), but for a bot the file does not bring back.
                $this->db->table('telegram_updates')->whereNotIn('bot_id', $this->db->table('bots')->select('id'))->delete();
                if ($keptGifts !== []) {
                    $this->dropGiftsOfBotsGone();
                }
            }
            if ($owners !== null) {
                $this->putBack($owners);
            } elseif ($links !== null) {
                $this->keepSignOuts($bots);
                $this->keepOwnerLinks($links);
                $freezes->keepServers($this->fileColumns['servers'] ?? []);
                $this->forgetPanelErrors($contents);
            }
            $meters?->carryOver($this->traffic);
            $this->restartOffClocks($scope);
            $this->maskWebhookAddresses($scope);
            if ($holds) {
                // Before the commit: from it until its upgrades are through the shop is held, a restore that dies between
                // them too — finished then by the update screen's «ادامه به‌روزرسانی».
                $this->installation->moveTo($contents->appVersion);
            }

            return ['rows' => $rows] + $orphans;
        }));
        try {
            $restored = $restore();
        } catch (\Throwable $e) {
            if ($holds) {
                $this->installation->moveTo($at);
            }

            throw $e;
        }

        // The guides' files are in no backup: the scope's set straight with the restored rows (never throws).
        $this->tutorialFiles->sweep($scope->shop);

        // Not part of the restore's transaction: the rows stand whether or not the upgrades go through (see above).
        if ($older) {
            (new Upgrades($this->db))->run($this->app->basePath('database/upgrades'), $contents->appVersion, Application::VERSION, function (string $version) use ($holds): void {
                if ($holds) {
                    $this->installation->moveTo($version);
                }
            });
            if ($holds) {
                $this->installation->moveTo($at);
            }
        }

        return $restored;
    }

    /** Whether the file was made before «آموزش» (0.11.1): it holds none of its tables — one since holds them all, empty or not. */
    private static function beforeTutorials(BackupContents $contents): bool
    {
        return array_intersect(self::TUTORIALS, array_keys($contents->rows)) === [];
    }

    /** Whether the file was made before the payment methods' allow and block lists (0.11.1): it holds no table of them. */
    private static function beforeRules(BackupContents $contents): bool
    {
        return !array_key_exists(self::RULES, $contents->rows);
    }

    /** Whether the file was made before the cards' customer groups (0.11.2): it holds no table of them. */
    private static function beforeCardGroups(BackupContents $contents): bool
    {
        return !array_key_exists(self::CARD_GROUPS, $contents->rows);
    }

    /** Whether the file was made before «هدیه همراه خرید» (0.13.0): it holds no table of its offers. */
    private static function beforeGifts(BackupContents $contents): bool
    {
        return array_intersect(self::GIFTS, array_keys($contents->rows)) === [];
    }

    /**
     * The plans the scope's gifts give a free service of, each with those gifts, read before the plans' rows go (a delete
     * may apply its key's rule: ForeignKeys::deleteActs()).
     *
     * @return array<int, list<int>> The gifts' ids, by plan
     */
    private function giftPlansNow(BackupScope $scope): array
    {
        $items = [];
        foreach ($this->rowsOf('gift_items', $scope)->whereNotNull('plan_id')->get(['id', 'plan_id']) as $item) {
            $items[(int) $item->plan_id][] = (int) $item->id;
        }

        return $items;
    }

    /**
     * After the file's rows went in (giftPlansNow() read before): each gift kept names its plan again while the file
     * brought that back, and no plan when it did not — as when the plan is deleted (its key's own rule).
     *
     * @param array<int, list<int>> $before
     */
    private function keepGiftPlans(array $before): void
    {
        foreach ($before as $plan => $items) {
            $kept = $this->db->table('plans')->where('id', $plan)->exists() ? $plan : null;
            foreach (array_chunk($items, self::INSERT_VALUES) as $chunk) {
                $this->db->table('gift_items')->whereIn('id', $chunk)->update(['plan_id' => $kept]);
            }
        }
    }

    /**
     * The gift offers a whole installation's restore kept (a file made before them) of a shop the file does not bring back
     * go, their gifts first: no row names a bot that is not there.
     */
    private function dropGiftsOfBotsGone(): void
    {
        $gone = fn(): Builder => $this->db->table('gift_offers')->whereNotIn('bot_id', $this->db->table('bots')->select('id'));
        $this->db->table('gift_items')->whereIn('gift_offer_id', $gone()->select('id'))->delete();
        $gone()->delete();
    }

    /**
     * The scope's cards' customer groups, read before their rows go (a delete may apply its key's rule: ForeignKeys::
     * deleteActs()) — for a file made before 0.11.2 (`$before`), which holds none; else nothing.
     *
     * @return list<array{payment_card_id: int, customer_group_id: int}>
     */
    private function cardGroupsNow(BackupScope $scope, bool $before): array
    {
        $rows = $before ? $this->rowsOf(self::CARD_GROUPS, $scope)->get(['payment_card_id', 'customer_group_id'])->all() : [];

        return array_values(array_map(static fn(object $row): array => ['payment_card_id' => (int) $row->payment_card_id, 'customer_group_id' => (int) $row->customer_group_id], $rows));
    }

    /**
     * After the file's rows went in (cardGroupsNow() read before): the cards' groups' rows put back as they were — those
     * of a card and a group the file brought back; the others go —, and a card the file brought back that is left in none
     * of its groups switched off (leftInNoGroup()): a card limited to groups is never shown to everyone.
     *
     * @param list<array{payment_card_id: int, customer_group_id: int}> $before
     */
    private function keepCardGroups(array $before, BackupScope $scope): void
    {
        if ($before === []) {
            return;
        }
        $cards = array_fill_keys(array_map(intval(...), $this->rowsOf('payment_cards', $scope)->pluck('id')->all()), true);
        $groups = array_fill_keys(array_map(intval(...), $this->rowsOf('customer_groups', $scope)->pluck('id')->all()), true);
        $kept = array_values(array_filter($before, static fn(array $row): bool => isset($cards[$row['payment_card_id']], $groups[$row['customer_group_id']])));
        foreach (array_chunk($kept, intdiv(self::INSERT_VALUES, 2)) as $chunk) {
            $this->db->table(self::CARD_GROUPS)->insert($chunk);
        }
        foreach (array_chunk(self::leftInNoGroup($before, $cards, $groups), self::INSERT_VALUES) as $chunk) {
            $this->db->table('payment_cards')->whereIn('id', $chunk)->update(['enabled' => false]);
        }
    }

    /**
     * The cards of `$rows` (their groups before a restore) that `$cards` holds, none of whose groups `$groups` does: a
     * restore of a file made before 0.11.2 switches them off, rather than leave them in no group — shown to everyone.
     *
     * @param list<array{payment_card_id: int, customer_group_id: int}> $rows
     * @param array<int, true> $cards
     * @param array<int, true> $groups
     * @return list<int>
     */
    private static function leftInNoGroup(array $rows, array $cards, array $groups): array
    {
        $kept = [];
        foreach ($rows as ['payment_card_id' => $card, 'customer_group_id' => $group]) {
            if (isset($cards[$card])) {
                $kept[$card] = ($kept[$card] ?? false) || isset($groups[$group]);
            }
        }

        return array_keys(array_filter($kept, static fn(bool $any): bool => !$any));
    }

    /**
     * What of the scope's payment methods a file made before 0.11.1 does not hold, read before their rows go (a delete
     * may apply its key's rule: ForeignKeys::deleteActs()): each method's least account age, and — `$rules`, the file
     * holding no lists — the allow and block lists' rows.
     *
     * @return array{ages: array<int, int>, rules: list<array<string, mixed>>}
     */
    private function methodsNow(BackupScope $scope, bool $rules): array
    {
        $ages = [];
        foreach ($this->rowsOf('payment_methods', $scope)->whereNotNull('min_account_days')->get(['id', 'min_account_days']) as $method) {
            $ages[(int) $method->id] = (int) $method->min_account_days;
        }

        return ['ages' => $ages, 'rules' => $rules ? array_values(array_map(static fn(object $row): array => (array) $row, $this->rowsOf(self::RULES, $scope)->get()->all())) : []];
    }

    /**
     * After the file's rows went in (methodsNow() read before): the lists' rows put back as they were — those of a customer
     * and a method the file brought back; the others go —, and each method the file brought back without a least account
     * age (a column it did not hold) keeping the one it had.
     *
     * @param array{ages: array<int, int>, rules: list<array<string, mixed>>} $before
     */
    private function keepMethodRules(array $before): void
    {
        if (!in_array('min_account_days', $this->fileColumns['payment_methods'] ?? ['min_account_days'], true)) {
            $byAge = [];
            foreach ($before['ages'] as $id => $days) {
                $byAge[$days][] = $id;
            }
            foreach ($byAge as $days => $ids) {
                foreach (array_chunk($ids, self::INSERT_VALUES) as $chunk) {
                    $this->db->table('payment_methods')->whereIn('id', $chunk)->update(['min_account_days' => $days]);
                }
            }
        }

        if ($before['rules'] === []) {
            return;
        }
        foreach (array_chunk($before['rules'], max(1, intdiv(self::INSERT_VALUES, count($before['rules'][0])))) as $chunk) {
            $this->db->table(self::RULES)->insert($chunk);
        }
        // The keys are not checked while a restore runs: a row naming a customer or a method the file did not bring back goes.
        $this->db->table(self::RULES)
            ->where(fn(Builder $rows) => $rows->whereNotIn('user_id', $this->db->table('users')->select('id'))->orWhereNotIn('payment_method_id', $this->db->table('payment_methods')->select('id')))
            ->delete();
    }

    /**
     * The «آموزش» rows a whole installation's restore kept (a file made before it: restore()) of a shop the file does not
     * bring back — made since — go: no row names a bot that is not there. Its media first, then its guides, then its
     * devices; their files go with the sweep after.
     *
     * @param list<string> $kept The tutorial tables kept, in BackupTables' order (a parent before its children)
     */
    private function dropTutorialsOfBotsGone(array $kept): void
    {
        foreach (array_reverse($kept) as $table) {
            $this->db->table($table)->whereNotIn('bot_id', $this->db->table('bots')->select('id'))->delete();
        }
    }

    /**
     * The whole installation's restore brings no agent's panel session back: each bot keeps the higher of its epoch now and
     * the file's — a sign-out since the backup («خروج از مرورگرهای دیگر», the agency taken away) stands —, and no one-time
     * login link the file held opens a panel. Nor any webhook secret the file held: each bot keeps its own now (renewed
     * since by «برداشتن Webhook» and «ثبت Webhook», or none), as it is stored (encrypted), and a bot that is not there now
     * comes back with none — Telegram calls each bot's webhook with the secret it was last given.
     *
     * @param list<object> $bots The bots' `id`, `panel_epoch` and `webhook_secret` before the restore
     */
    private function keepSignOuts(array $bots): void
    {
        $this->db->table('bots')->whereNotNull('webhook_secret')->update(['webhook_secret' => null]);
        foreach ($bots as $bot) {
            $this->db->table('bots')->where('id', $bot->id)->where('panel_epoch', '<', (int) $bot->panel_epoch)->update(['panel_epoch' => (int) $bot->panel_epoch]);
            if ($bot->webhook_secret !== null) {
                $this->db->table('bots')->where('id', $bot->id)->update(['webhook_secret' => $bot->webhook_secret]);
            }
        }
        $this->db->table('bots')->whereNotNull('login_code')->update(['login_code' => null, 'login_code_expires_at' => null]);
    }

    /**
     * Each bot's webhook address the restored settings keep (BotState) without its secret, as BotState::webhookSet() keeps
     * it since 0.11.0: a file made before held it whole, and a backup made after the restore would carry it again. Done
     * in the restore itself, never left to the upgrades after it.
     */
    private function maskWebhookAddresses(BackupScope $scope): void
    {
        foreach ($this->rowsOf('settings', $scope)->where('key', BackupWriter::WEBHOOK_URL)->get(['id', 'value']) as $row) {
            if (($masked = BackupWriter::withoutSecret($row->value)) !== $row->value) {
                $this->db->table('settings')->where('id', $row->id)->update(['value' => $masked]);
            }
        }
    }

    /**
     * What a panel said as it last failed, in a file made before its server's secrets were masked in it (MASKED_ERRORS), is
     * not brought back: each such server reads as not asked yet, until its next contact. 0.13.0's upgrade does so for the
     * database it finds from before it, never for one restored into.
     */
    private function forgetPanelErrors(BackupContents $contents): void
    {
        if (version_compare($contents->appVersion, self::MASKED_ERRORS, '<')) {
            $this->db->table('servers')->whereNotNull('last_error')->update(['last_error' => null, 'last_checked_at' => null]);
            $this->db->table('migration_leftovers')->whereNotNull('last_error')->update(['last_error' => null]);
        }
    }

    /**
     * A metered service that comes back switched off for its balance is off since now: its shop's «حذف سرویس خاموش‌شده»
     * (Metering\Tasks\RollupUsageTask) counts its days from the restore, or it would delete at once one that was topped up
     * since the backup and is off again only for what the restore took back. Not one frozen with its server: its days
     * count from when it runs again, and its customer would be told anew of a wallet that ran out meanwhile
     * (ProvisioningService::thawed()).
     */
    private function restartOffClocks(BackupScope $scope): void
    {
        $this->rowsOf('subscriptions', $scope)->where('metered', true)->whereNotNull('meter_off_at')->where('status', '!=', 'frozen')->update(['meter_off_at' => Carbon::now()]);
    }

    /**
     * Who is the owner in the bot now, read before the installation's rows go: the main shop's settings that say it
     * (OwnerLinks::KEYS), as their rows are, and the Telegram ids of its accounts that are admins now.
     *
     * @return array{rows: list<array<string, mixed>>, admins: list<int>}
     */
    private function ownerLinks(): array
    {
        $rows = $this->db->table('settings')->where('bot_id', Bot::MAIN)->whereIn('key', OwnerLinks::KEYS)->get(['bot_id', 'key', 'value', 'updated_at']);
        // Users\Enums\UserRole's admin, as the column keeps it.
        $admins = $this->db->table('users')->where('bot_id', Bot::MAIN)->where('role', 'admin')->whereNotNull('telegram_id')->pluck('telegram_id');

        return ['rows' => array_values($rows->map(static fn(object $row): array => (array) $row)->all()), 'admins' => array_values($admins->map(intval(...))->all())];
    }

    /**
     * The whole installation's restore leaves who is the owner in the bot as it was just before it — as no restore signs
     * the owner out of the panel —: the main shop's settings that say it as they were (ownerLinks()), so an account the
     * owner let go since the backup is not linked again, one linked since stays linked, and no link the file held opens;
     * and each account a link names, in the file or now, an admin only if it was one just before — a role a link gave goes
     * with the link, and one given since stays —: an admin of the main bot manages it from the bot with the owner's seat.
     *
     * @param array{rows: list<array<string, mixed>>, admins: list<int>} $links
     */
    private function keepOwnerLinks(array $links): void
    {
        // The accounts linked, or raised by a link, in the file and now: a list of Telegram ids each, kept as JSON.
        $accounts = [OwnerLinks::IDS, OwnerLinks::RAISED];
        $lists = [
            ...$this->db->table('settings')->where('bot_id', Bot::MAIN)->whereIn('key', $accounts)->pluck('value')->all(),
            ...array_column(array_filter($links['rows'], static fn(array $row): bool => in_array($row['key'], $accounts, true)), 'value'),
        ];
        $named = [];
        foreach ($lists as $list) {
            $ids = is_string($list) ? json_decode($list, true) : null;
            foreach (is_array($ids) ? array_filter($ids, is_numeric(...)) : [] as $id) {
                $named[(int) $id] = true;
            }
        }
        $named = array_keys($named);

        $this->db->table('settings')->where('bot_id', Bot::MAIN)->whereIn('key', OwnerLinks::KEYS)->delete();
        if ($links['rows'] !== []) {
            $this->db->table('settings')->insert($links['rows']);
        }
        if ($named !== []) {
            // Users\Enums\UserRole's values, as the column keeps them.
            $this->db->table('users')->where('bot_id', Bot::MAIN)->whereIn('telegram_id', array_intersect($named, $links['admins']))->update(['role' => 'admin']);
            $this->db->table('users')->where('bot_id', Bot::MAIN)->whereIn('telegram_id', array_diff($named, $links['admins']))->update(['role' => 'customer']);
        }
    }

    /**
     * Every row of the file into its table, a batch at a time; a shop's row naming what is gone, as its key would have it,
     * and its services' as `$meters` puts them right (ShopMeters::incoming()); every service's as `$freezes` does
     * (KeptFreezes::incoming()).
     * The columns the file holds of each table are noted (`fileColumns`).
     *
     * @param list<string> $tables
     * @return array<string, int>
     */
    private function insertAll(string $path, array $tables, BackupAnalysis $analysis, ?ShopMeters $meters, KeptFreezes $freezes): array
    {
        $restored = array_fill_keys($tables, 0);
        /** @var list<list<mixed>> $batch */
        $batch = [];
        $batchTable = '';
        $batchColumns = [];
        /** @var array<string, array<string, true>> $dropped Ids of rows left out, by table: a child of one goes too */
        $dropped = [];

        foreach ($this->reader->rows($path) as [$table, $columns, $row]) {
            if (!in_array($table, $tables, true)) {
                continue;
            }
            if ($table !== $batchTable) {
                $this->flush($batchTable, $batchColumns, $batch, $restored);
                [$batchTable, $batchColumns] = [$table, $table === 'subscriptions' ? KeptFreezes::columns($columns) : $columns];
                $this->fileColumns[$table] = $columns;
            }

            [$parentColumn, $parent] = BackupTables::CHILDREN[$table] ?? [null, null];
            if ($parent !== null && isset($dropped[$parent][(string) self::value($columns, $row, $parentColumn)])) {
                $dropped[$table][(string) self::value($columns, $row, 'id')] = true;

                continue;
            }
            foreach (BackupTables::SHOP_REFERENCES as $i => [$referring, $column, , $rule]) {
                if ($referring !== $table || !isset($analysis->missing[$i])) {
                    continue;
                }
                $at = array_search($column, $columns, true);
                if ($at === false || !in_array((string) $row[$at], $analysis->missing[$i], true)) {
                    continue;
                }
                if ($rule === 'drop') {
                    $dropped[$table][(string) self::value($columns, $row, 'id')] = true;

                    continue 2;
                }
                $row[$at] = null;
            }

            $batch[] = $table === 'subscriptions' ? $freezes->incoming($batchColumns, $meters?->incoming($columns, $row) ?? $row) : $row;
            if (count($batch) * max(1, count($batchColumns)) >= self::INSERT_VALUES) {
                $this->flush($batchTable, $batchColumns, $batch, $restored);
            }
        }
        $this->flush($batchTable, $batchColumns, $batch, $restored);

        return $restored;
    }

    /**
     * The rows gathered of a table into it, counted, and the batch emptied.
     *
     * @param list<string> $columns
     * @param list<list<mixed>> $batch
     * @param array<string, int> $restored
     */
    private function flush(string $table, array $columns, array &$batch, array &$restored): void
    {
        if ($batch !== [] && $table !== '') {
            $this->insert($table, $columns, $batch);
            $restored[$table] = ($restored[$table] ?? 0) + count($batch);
        }
        $batch = [];
    }

    /**
     * Rows of a table in `$columns`' order, as many per insert as the drivers take — only the columns the table has now.
     *
     * @param list<string> $columns
     * @param list<list<mixed>> $rows
     */
    private function insert(string $table, array $columns, array $rows): void
    {
        $current = $this->columns[$table] ??= $this->schema->writable($table);
        $kept = array_values(array_intersect($columns, $current));
        $at = array_map(static fn(string $column): int => (int) array_search($column, $columns, true), $kept);
        $assoc = array_map(static fn(array $row): array => array_combine($kept, array_map(static fn(int $i): mixed => $row[$i] ?? null, $at)), $rows);

        foreach (array_chunk($assoc, max(1, intdiv(self::INSERT_VALUES, max(1, count($kept))))) as $chunk) {
            try {
                $this->db->table($table)->insert($chunk);
            } catch (QueryException $e) {
                throw $this->refusal($table, $e) ?? $e;
            }
        }
    }

    /**
     * A row the database would not take, in the admin's words — the log has the database's own; null for a failure that is
     * not the file's (the disk, the connection, a lock).
     */
    private function refusal(string $table, QueryException $e): ?ValidationException
    {
        $code = (int) ($e->errorInfo[1] ?? 0);
        $reason = match (true) {
            $e instanceof UniqueConstraintViolationException => BackupRefusals::TAKEN,
            in_array($code, self::EMPTY_VALUES, true), str_contains($e->getMessage(), 'NOT NULL constraint failed') => BackupRefusals::EMPTY_VALUE,
            in_array($code, self::TOO_LONG_VALUES, true) => BackupRefusals::TOO_LONG,
            in_array(substr((string) ($e->errorInfo[0] ?? ''), 0, 2), self::VALUE_STATES, true) || in_array($code, self::OTHER_VALUES, true) => BackupRefusals::OTHER_VALUE,
            default => null,
        };
        if ($reason === null) {
            return null;
        }
        $this->logger->warning('A backup was not restored: {table} refused a row of it: {message}', ['table' => $table, 'message' => (string) ($e->errorInfo[2] ?? '')]);

        return BackupRefusals::because(sprintf(BackupRefusals::ROW_REFUSED, Text::isolated($table), $reason));
    }

    /**
     * What of the owner's a shop's restore keeps, read before the shop's rows go: its columns of the shop's rows
     * (OWNERS_COLUMNS) and what only it reads there (OWNER_ONLY_COLUMNS, REVIEWER_COLUMNS), each value with the rows
     * holding it (kept()); and for its rows naming the shop's (OWNERS_REFERENCES), the least and the most id the shop had
     * — with each row's pair too where a delete applies its key's rule (`$deleteActs`, ForeignKeys::deleteActs()).
     *
     * @return array{columns: list<array{string, string, mixed, list<int|string>, bool, mixed}>, references: list<array{string, string, string, mixed, mixed, array<int|string, mixed>}>}
     */
    private function ownersRows(BackupScope $scope, bool $deleteActs): array
    {
        $columns = [];
        foreach (BackupTables::OWNERS_COLUMNS as $table => $names) {
            foreach ($names as $column) {
                array_push($columns, ...$this->kept($table, $column, $scope, static fn(mixed $value): bool => true, false));
            }
        }
        foreach (BackupTables::OWNER_ONLY_COLUMNS as $table => $names) {
            foreach ($names as $column) {
                array_push($columns, ...$this->kept($table, $column, $scope, static fn(mixed $value): bool => true, true, null));
            }
        }
        // The owner's login alone: the file holds it as anyone else reads it.
        $owners = fn(mixed $value): bool => is_string($value) && $this->reviewers->shared($value) !== $value;
        foreach (BackupTables::REVIEWER_COLUMNS as $table => $names) {
            foreach ($names as $column) {
                array_push($columns, ...$this->kept($table, $column, $scope, $owners, true, Reviewers::SUPPORT));
            }
        }

        $references = [];
        foreach (BackupTables::OWNERS_REFERENCES as [$table, $column, $parent]) {
            $named = $deleteActs ? $this->db->table($table)->whereIn($column, $this->rowsOf($parent, $scope)->select('id'))->pluck($column, 'id')->all() : [];
            $references[] = [$table, $column, $parent, $this->rowsOf($parent, $scope)->min('id'), $this->rowsOf($parent, $scope)->max('id'), $named];
        }

        return ['columns' => $columns, 'references' => $references];
    }

    /**
     * The values of a column of the shop's rows `$keep` takes — of those that hold one, when `$masked` —, each with the
     * ids of the rows holding it, read a batch at a time: [table, column, value, ids, `$masked`, `$mask`]. A masked
     * value is put back only on a restored row holding `$mask`: what the file holds in its place.
     *
     * @param \Closure(mixed): bool $keep
     * @return list<array{string, string, mixed, list<int|string>, bool, mixed}>
     */
    private function kept(string $table, string $column, BackupScope $scope, \Closure $keep, bool $masked, mixed $mask = null): array
    {
        $values = [];
        $query = $this->rowsOf($table, $scope)->select(['id', $column]);
        foreach (($masked ? $query->whereNotNull($column) : $query)->lazyById(1000, 'id') as $row) {
            $value = $row->{$column};
            if ($keep($value)) {
                $values[serialize($value)] ??= [$value, []];
                $values[serialize($value)][1][] = $row->id;
            }
        }

        return array_values(array_map(static fn(array $kept): array => [$table, $column, $kept[0], $kept[1], $masked, $mask], $values));
    }

    /**
     * The owner's again, after the shop's rows came back: its columns as they were — what only it reads where the file
     * holds its mask —, its rows naming a shop's row the file brought back naming it still, and those naming one it did
     * not naming none: those rows alone, the ones that name a row that is not there among the ids the shop had.
     *
     * @param array{columns: list<array{string, string, mixed, list<int|string>, bool, mixed}>, references: list<array{string, string, string, mixed, mixed, array<int|string, mixed>}>} $owners
     */
    private function putBack(array $owners): void
    {
        foreach ($owners['columns'] as [$table, $column, $value, $ids, $masked, $mask]) {
            foreach (array_chunk($ids, self::INSERT_VALUES) as $chunk) {
                $this->db->table($table)->whereIn('id', $chunk)
                    ->when($masked, static fn(Builder $query) => $mask === null ? $query->whereNull($column) : $query->where($column, $mask))
                    ->update([$column => $value]);
            }
        }

        foreach ($owners['references'] as [$table, $column, $parent, $least, $most, $named]) {
            // What a delete's own rule emptied (ForeignKeys::deleteActs()), named again — by parent, a set of rows at once.
            $byParent = [];
            foreach ($named as $id => $parentId) {
                $byParent[(string) $parentId][] = $id;
            }
            foreach ($byParent as $parentId => $ids) {
                foreach (array_chunk($ids, self::INSERT_VALUES) as $chunk) {
                    $this->db->table($table)->whereIn('id', $chunk)->update([$column => $parentId]);
                }
            }
            if ($least !== null && $most !== null) {
                $this->db->table($table)
                    ->whereBetween($column, [$least, $most])
                    ->whereNotIn($column, $this->db->table($parent)->select('id'))
                    ->update([$column => null]);
            }
        }
    }

    /** A table's rows of `$scope` (BackupTables::rows()). */
    private function rowsOf(string $table, BackupScope $scope): Builder
    {
        return BackupTables::rows($this->db, $table, $scope);
    }

    /**
     * Whether the file's card row comes back switched on: its `enabled` as the file holds it — a file without the column
     * gives the card the column's default, on.
     *
     * @param list<string> $columns
     * @param list<mixed> $row
     */
    private static function switchedOn(array $columns, array $row): bool
    {
        return !in_array('enabled', $columns, true) || filter_var(self::value($columns, $row, 'enabled'), FILTER_VALIDATE_BOOL);
    }

    /**
     * @param list<string> $columns
     * @param list<mixed> $row
     */
    private static function value(array $columns, array $row, ?string $column): mixed
    {
        $at = $column === null ? false : array_search($column, $columns, true);

        return $at === false ? null : ($row[$at] ?? null);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Core\Application;
use App\Core\Database\DatabaseVersion;
use App\Core\Database\Drivers\SqliteDriver;
use App\Core\Database\Schema;
use App\Core\Database\UpgradeFailedException;
use App\Core\Database\Upgrades;
use App\Core\Installation;
use App\Core\Support\Files;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Tutorials\Support\Defaults;
use App\Modules\Updates\MissingKeys;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Fluent;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MySqlTypesGrammar;
use Tests\TestCase;

/**
 * Database upgrades (Core\Database\Upgrades and database/upgrades/*.php): which files run and in what order, a failure
 * naming its version, and the rule every release keeps — a shop installed at the first release, upgraded by every file
 * the code ships (once, twice, or after a run that stopped half-way), has exactly the database a fresh install makes —
 * its columns' types and places as MySQL would have them (MySqlTypesGrammar), which SQLite does not keep.
 */
final class UpgradesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    /** The `settings` key 0.11.1's run that makes «آموزش» leaves until every shop has its defaults. */
    private const MARK = 'upgrade.tutorial_defaults';

    private const GB = 1024 ** 3;

    /**
     * The columns that stand last in an upgraded shop's table and elsewhere in schema.php's: these upgrades added them
     * without after(), and have run on real shops. Nothing reads a column by its place. No later upgrade adds to them.
     */
    private const ADDED_LAST = [
        'agency_requests' => ['kind', 'extended_to'], // 0.10.3
        'discount_codes' => ['category_ids'], // 0.11.0
        'sales' => ['category_ids'], // 0.11.0
        'orders' => ['refunded_amount', 'delivered_bytes', 'delivered_hours', 'used_before_bytes'], // 0.11.1
        'payment_methods' => ['min_account_days'], // 0.11.1
        'subscriptions' => ['prior_used_bytes', 'owner_since', 'counted_from', 'counted_used_bytes'], // 0.11.1
        'customer_groups' => ['with_referrals'], // 0.11.2
    ];

    private Connection $db;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = self::connection();
        $this->db->getSchemaBuilder()->create('upgrades_ran', static function (Blueprint $table): void {
            $table->string('version');
        });
        $this->folder = $this->scratchDir();
    }

    public function testEveryShippedUpgradeIsNamedByAVersionNoNewerThanTheCode(): void
    {
        $files = Files::in(self::ROOT . '/database/upgrades', '.php');
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            self::assertSame(1, preg_match(Upgrades::FILE, basename($file), $name), basename($file) . ' is named by the version it brings the database to');
            self::assertTrue(version_compare($name[1], Application::VERSION, '<='), basename($file) . ' is no newer than the code');
            self::assertInstanceOf(\Closure::class, require $file, basename($file) . ' returns its upgrade');
        }
    }

    public function testAShopInstalledAtTheFirstReleaseIsUpgradedToWhatAFreshInstallMakes(): void
    {
        $installed = self::firstRelease();
        $ran = [];

        self::upgradeToCode($installed, static function (string $version) use (&$ran): void {
            $ran[] = $version;
        });
        self::upgradeToCode($installed);

        self::assertSame(self::shape(self::freshInstall()), self::shape($installed), 'every change of database/schema.php since the first release ships in an upgrade');
        self::assertSame(array_keys((new Upgrades($installed))->pending(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, Application::VERSION)), $ran, 'each ran, in version order — and ran again, it changes nothing');
    }

    public function testAnUpgradedShopsColumnsStandWhereAFreshInstallsDo(): void
    {
        $installed = self::firstRelease();
        self::upgradeToCode($installed);

        $expected = self::order(self::freshInstall());
        foreach (self::ADDED_LAST as $table => $last) {
            $expected[$table] = [...array_values(array_diff($expected[$table], $last)), ...$last];
        }

        self::assertSame($expected, self::order($installed), 'a column an upgrade adds goes after() the one schema.php has it after');
    }

    /** SQLite counts an `integer` alone, so shape() reads every counting id alike: a key made INT where the other is BIGINT is told here. */
    public function testAnUpgradedShopsIdsCountAsFarAsAFreshInstallsDo(): void
    {
        $installed = self::firstRelease();
        self::upgradeToCode($installed);
        $fresh = self::freshInstall();

        $ids = static function (Connection $db): array {
            $grammar = $db->getSchemaGrammar();
            self::assertInstanceOf(MySqlTypesGrammar::class, $grammar);
            $tables = $db->getSchemaBuilder()->getTableListing(schemaQualified: false);
            sort($tables);

            return array_combine($tables, array_map($grammar->countingId(...), $tables));
        };

        self::assertSame('bigint unsigned', $ids($fresh)['orders']);
        self::assertSame($ids($fresh), $ids($installed));
    }

    public function testAnUpgradeStoppedHalfWayIsFinishedByRunningItAgain(): void
    {
        // A run that stopped right after making a table, before its index and foreign key, and right after adding a
        // column to a table of the first release, before the column's index and foreign key.
        $installed = self::firstRelease();
        $installed->getSchemaBuilder()->create('sales', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1);
            $table->string('name', 64);
            $table->unsignedTinyInteger('percent');
            $table->json('order_types')->nullable();
            $table->json('plan_ids')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
        $installed->getSchemaBuilder()->table('orders', static function (Blueprint $table): void {
            $table->foreignId('discount_code_id')->nullable();
        });

        self::upgradeToCode($installed);

        self::assertSame(self::shape(self::freshInstall()), self::shape($installed));
    }

    /**
     * 0.8.0's run that stopped right after making `mini_apps` — MySQL makes a table, then its unique indexes and its key,
     * each on its own — gets them all when run again: one mini app a shop (MiniApps::current() counts on it).
     */
    public function testAMiniAppsTableMadeWithoutItsIndexesAndKeyGetsThemWhenRunAgain(): void
    {
        $installed = self::installedAt('0.7.2');
        $installed->getSchemaBuilder()->create('mini_apps', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1);
            $table->string('key', 24);
            $table->boolean('enabled')->default(false);
            $table->string('title', 64)->nullable();
            $table->string('accent_color', 7)->nullable();
            $table->string('logo_path', 100)->nullable();
            $table->string('announcement', 500)->nullable();
            $table->string('announcement_url', 255)->nullable();
            $table->boolean('fullscreen')->default(true);
            $table->boolean('reviews_enabled')->default(false);
            $table->boolean('menu_button')->default(true);
            $table->string('menu_button_text', 32)->nullable();
            $table->timestamps();
        });

        self::upgradeToCode($installed, from: '0.7.2');

        $fresh = self::shape(self::freshInstall());
        self::assertSame($fresh['mini_apps'], self::shape($installed)['mini_apps'], 'unique(bot_id), unique(key), the key to bots');
        self::assertSame($fresh, self::shape($installed));
    }

    /**
     * 0.9.0's run that stopped right after making the imports' tables, their columns alone — MySQL adds each index and key
     * on its own — gets them all when run again: what an import brought kept once a thing (the unique index of
     * `import_links`), and its staged rows and problems going with it (their keys to `imports`).
     */
    public function testTheImportsTablesMadeWithoutTheirIndexesAndKeysGetThemWhenRunAgain(): void
    {
        $installed = self::installedAt('0.8.1');
        $schema = $installed->getSchemaBuilder();
        $schema->create('imports', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1);
            $table->string('migrator', 32);
            $table->string('source', 16);
            $table->string('phase', 16);
            $table->string('file_name', 191)->nullable();
            $table->json('reading')->nullable();
            $table->text('connection')->nullable();
            $table->json('schema')->nullable();
            $table->string('version', 32)->nullable();
            $table->json('survey')->nullable();
            $table->text('panels')->nullable();
            $table->json('choices')->nullable();
            $table->string('stage', 24)->nullable();
            $table->unsignedBigInteger('cursor')->default(0);
            $table->json('counts')->nullable();
            $table->text('error')->nullable();
            $table->string('reviewer', 64)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
        $schema->create('import_rows', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('import_id');
            $table->string('table_name', 64);
            $table->longText('data');
        });
        $schema->create('import_links', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1);
            $table->string('migrator', 32);
            $table->string('kind', 24);
            $table->string('source_key', 191);
            $table->unsignedBigInteger('target_id')->nullable();
            $table->foreignId('import_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        $schema->create('import_problems', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('import_id');
            $table->string('kind', 24);
            $table->string('source_key', 191);
            $table->string('reason', 32);
            $table->string('detail', 500)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        self::upgradeToCode($installed, from: '0.8.1');

        $fresh = self::shape(self::freshInstall());
        foreach (['imports', 'import_rows', 'import_links', 'import_problems'] as $table) {
            self::assertSame($fresh[$table], self::shape($installed)[$table], $table);
        }
        self::assertSame($fresh, self::shape($installed));
    }

    /**
     * 0.11.1's run that stopped right after making the tables of «آموزش», their columns alone, gets every index and key
     * when run again: a name once a shop and a title once a platform (the unique indexes), a guide and its media going
     * with their platform (the keys' cascades). The defaults go in only while the mark the run that makes the tables leaves
     * is there: these were made with none (an earlier build of 0.11.1), so none are given («بازگرداندن پیش‌فرض‌ها» adds
     * them) — testARunStoppedBeforeAnyOfItsQueriesEndsAsAWholeRunWhenRunAgain has the run that leaves it.
     */
    public function testTheTutorialsTablesMadeWithoutTheirIndexesAndKeysGetThemWhenRunAgain(): void
    {
        $installed = self::installedAt('0.11.0');
        $schema = $installed->getSchemaBuilder();
        $schema->create('tutorial_platforms', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1);
            $table->string('name', 64);
            $table->string('emoji_id', 20)->nullable();
            $table->string('kind', 16)->default('other');
            $table->text('note')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort')->default(0);
            $table->timestamps();
        });
        $schema->create('tutorial_guides', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1);
            $table->foreignId('platform_id');
            $table->string('title', 64);
            $table->string('emoji_id', 20)->nullable();
            $table->text('body')->nullable();
            $table->json('links')->nullable();
            $table->string('import_url', 512)->nullable();
            $table->boolean('featured')->default(false);
            $table->boolean('is_active')->default(true);
            $table->integer('sort')->default(0);
            $table->timestamps();
        });
        $schema->create('tutorial_media', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1);
            $table->foreignId('guide_id');
            $table->string('kind', 16);
            $table->string('path', 255)->nullable();
            $table->string('file_name', 128)->nullable();
            $table->string('mime', 96)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->string('telegram_file_id', 255)->nullable();
            $table->string('telegram_bot', 32)->nullable();
            $table->string('url', 512)->nullable();
            $table->string('label', 64)->nullable();
            $table->text('caption')->nullable();
            $table->integer('sort')->default(0);
            $table->timestamps();
        });

        self::upgradeToCode($installed, from: '0.11.0');

        $fresh = self::shape(self::freshInstall());
        foreach (['tutorial_platforms', 'tutorial_guides', 'tutorial_media'] as $table) {
            self::assertSame($fresh[$table], self::shape($installed)[$table], $table);
        }
        self::assertSame($fresh, self::shape($installed));
        self::assertSame([], self::tutorials($installed, 1), 'the tables were there: no defaults');
    }

    public function testTheCardGroupsTableMadeWithoutItsIndexAndKeysGetsThemWhenRunAgain(): void
    {
        $installed = self::installedAt('0.11.1');
        // 0.11.2 stopped right after making the table (its columns and primary key, one statement), the switch added.
        $schema = $installed->getSchemaBuilder();
        $schema->table('customer_groups', static fn(Blueprint $table) => $table->boolean('with_referrals')->default(false));
        $schema->create('payment_card_groups', static function (Blueprint $table): void {
            $table->foreignId('payment_card_id');
            $table->foreignId('customer_group_id');
            $table->primary(['payment_card_id', 'customer_group_id']);
        });
        $fresh = self::shape(self::freshInstall());
        self::assertNotSame($fresh['payment_card_groups'], self::shape($installed)['payment_card_groups'], 'the index and keys missing before');

        self::upgradeToCode($installed, from: '0.11.1');

        self::assertSame($fresh['payment_card_groups'], self::shape($installed)['payment_card_groups'], 'its index and both keys added');
        self::assertSame($fresh['orders'], self::shape($installed)['orders'], 'the spending index too');
        self::assertSame($fresh, self::shape($installed));
    }

    /**
     * 0.13.0's run that stopped right after making its tables, their columns and primary keys alone — MySQL adds each index
     * and foreign key on its own — gets them all when run again: gifts going with their offer and their order, a request's
     * key once a shop's customer.
     */
    public function testTheTablesOf0130MadeWithoutTheirIndexesAndKeysGetThemWhenRunAgain(): void
    {
        $installed = self::installedAt('0.12.1');
        $fresh = self::shape(self::freshInstall());
        $made = [];
        foreach ((require self::ROOT . '/database/schema.php')['tables'] as $table => $define) {
            if (!$installed->getSchemaBuilder()->hasTable($table)) {
                self::makeColumnsAlone($installed, $table, $define);
                $made[] = $table;
            }
        }
        self::assertContains('order_gifts', $made);
        self::assertNotSame($fresh['order_gifts'], self::shape($installed)['order_gifts'], 'the indexes and keys missing before');

        self::upgradeToCode($installed, from: '0.12.1');

        foreach ($made as $table) {
            self::assertSame($fresh[$table], self::shape($installed)[$table], $table);
        }
        self::assertSame($fresh, self::shape($installed));
    }

    /**
     * 0.15.0's run stopped after any of its statements — a table made without its keys, one key of several — ends as a
     * whole one when run again: a transfer kept once, an amount one payment's, are its unique indexes' to hold. And until
     * its last, no reading of the tables alone takes it for done: with installed.lock lost it would never be run again.
     */
    public function testTheTablesOf0150CutShortAnywhereAreFinishedWhenRunAgain(): void
    {
        $fresh = self::shape(self::freshInstall());
        for ($stop = 1; $stop <= 16; $stop++) {
            $installed = self::installedAt('0.13.0');
            $rests = 0;
            try {
                (require self::ROOT . '/database/upgrades/0.15.0.php')($installed->getSchemaBuilder(), $installed, static function () use (&$rests, $stop): void {
                    if (++$rests === $stop) {
                        throw new \RuntimeException('stopped');
                    }
                });
                self::fail('three tables, six unique keys, four indexes, two foreign keys and a column: sixteen steps');
            } catch (\RuntimeException $e) {
                self::assertSame('stopped', $e->getMessage());
            }
            self::assertSame($stop === 16 ? null : '0.13.0', (new DatabaseVersion($installed))->shortOf('0.15.0'), "read off the tables after step {$stop}");
            self::upgradeToCode($installed, from: '0.13.0');
            foreach (['chain_wallets', 'chain_transfers', 'chain_asks'] as $table) {
                self::assertSame($fresh[$table], self::shape($installed)[$table], "{$table}, left after step {$stop}");
            }
        }
        $installed = self::installedAt('0.13.0');
        $steps = 0;
        (require self::ROOT . '/database/upgrades/0.15.0.php')($installed->getSchemaBuilder(), $installed, static function () use (&$steps): void {
            $steps++;
        });
        self::assertSame(16, $steps, 'none after the sixteenth');
    }

    /**
     * 0.15.1's run stopped before any of its statements ends as a whole one when run again, closing and freezing nothing;
     * and until its last, no reading of the tables alone takes it for done. Each leaves the run a place to rest.
     */
    public function testTheColumnsOf0151CutShortAnywhereAreFinishedWhenRunAgain(): void
    {
        $fresh = self::shape(self::freshInstall());
        $upgrade = require self::ROOT . '/database/upgrades/0.15.1.php';
        for ($stop = 1, $cut = true; $cut; $stop++) {
            $installed = self::installedAt('0.15.0');
            $cut = false;
            $steps = $rests = 0;
            $installed->beforeExecuting(static function (string $query) use (&$steps, &$cut, $stop): void {
                if (preg_match('/^\s*(?:alter table|create index)\b/i', $query) === 1 && !$cut && ++$steps === $stop) {
                    $cut = true;
                    throw new \RuntimeException('stopped');
                }
            });
            try {
                $upgrade($installed->getSchemaBuilder(), $installed, static function () use (&$rests): void {
                    $rests++;
                });
            } catch (\RuntimeException $e) {
                self::assertSame('stopped', $e->getMessage());
            }
            self::assertSame($cut ? '0.15.0' : null, (new DatabaseVersion($installed))->shortOf('0.15.1'), "read off the tables before step {$stop}");
            $upgrade($installed->getSchemaBuilder(), $installed);
            foreach (['servers', 'subscriptions'] as $table) {
                self::assertSame($fresh[$table], self::shape($installed)[$table], "{$table}, stopped before step {$stop}");
            }
        }
        self::assertSame([13, 13], [$steps, $rests], 'seven columns of a server, five of a service, and an index');
    }

    /** A development copy of 0.13.0 kept them there; on prefixed tables (DB_PREFIX), and nothing else of the settings is touched. */
    public function testTheGiftsKeptAmongTheSettingsGo(): void
    {
        $installed = self::installedAt('0.12.1', 'amo_');
        $installed->table('settings')->insert([
            ['bot_id' => 1, 'key' => 'gifts.sending.12.spin.7', 'value' => '{}'],
            ['bot_id' => 1, 'key' => 'gifts.enabled', 'value' => 'true'],
            ['bot_id' => 1, 'key' => 'gifts.sending', 'value' => 'true'],
        ]);

        self::upgradeToCode($installed, from: '0.12.1');
        self::upgradeToCode($installed, from: '0.12.1');

        self::assertSame(['gifts.enabled', 'gifts.sending'], $installed->table('settings')->where('key', 'like', 'gifts.%')->orderBy('key')->pluck('key')->all());
        self::assertSame(0, $installed->table('kept_gifts')->count());
    }

    /**
     * A grant under way goes on with the services its parts had not come to by their cursors, whoever they are of; those
     * they had come to are named as reached, in a part that is over too, so none is given again wherever it moves — nor one
     * 0.12.1 came to after a first try of the upgrade. On prefixed tables.
     */
    public function testAGrantUnderWayKeepsTheServicesStillToCome(): void
    {
        $installed = self::installedAt('0.12.1', 'amo_');
        $server = static fn(string $name): int => $installed->table('servers')->insertGetId(['name' => $name, 'driver' => '3x-ui', 'base_url' => "https://{$name}.test"]);
        [$a, $b] = [$server('a'), $server('b')];
        $level = $installed->table('agency_levels')->insertGetId(['name' => 'نقره‌ای']);
        $agent = $installed->table('users')->insertGetId(['telegram_id' => 1, 'agency_level_id' => $level]);
        $shop = $installed->table('bots')->insertGetId(['user_id' => $agent]);
        $service = static function (int $on, string $name, array $more = []) use ($installed, $agent): int {
            return $installed->table('subscriptions')->insertGetId($more + ['user_id' => $agent, 'server_id' => $on, 'remote_name' => $name, 'status' => 'active']);
        };
        $reached = $service($a, 'a_1');
        $next = $service($a, 'a_2');
        $service($a, 'a_3', ['status' => 'expired']);
        $service($a, 'a_4', ['is_test' => true]);
        $agents = $service($a, 'a_5', ['bot_id' => $shop]);
        $onB = $service($b, 'b_1');
        $upto = $onB;
        $service($a, 'a_6');
        $grant = static fn(string $audience): int => $installed->table('grants')->insertGetId(['days' => 5, 'audience' => $audience, 'upto_subscription_id' => $upto]);
        $part = static fn(int $grant, int $on, int $cursor, string $status = 'running'): int => $installed->table('grant_parts')->insertGetId(['grant_id' => $grant, 'server_id' => $on, 'status' => $status, 'last_subscription_id' => $cursor, 'total' => 3, 'granted' => 1]);
        $all = $grant('all');
        $over = $part($all, $b, 0, 'done');
        $running = $part($all, $a, $reached);
        $forAgents = $grant('agents');
        $through = $part($forAgents, $b, $onB);

        // A first try that stopped before the cursors went; 0.12.1 then came to one more.
        $installed->getSchemaBuilder()->create('grant_shares', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('grant_id');
            $table->foreignId('grant_part_id');
            $table->unsignedBigInteger('subscription_id');
            $table->timestamp('reached_at')->nullable();
        });
        $installed->table('grant_shares')->insert(['grant_id' => $all, 'grant_part_id' => $running, 'subscription_id' => $reached]);

        self::upgradeToCode($installed, from: '0.12.1');
        self::upgradeToCode($installed, from: '0.12.1');

        $shares = $installed->table('grant_shares')->where('grant_id', $all)->orderBy('subscription_id')->get(['grant_part_id', 'subscription_id', 'reached_at'])->map(static fn(\stdClass $share): array => [$share->grant_part_id, $share->subscription_id, $share->reached_at !== null])->all();
        self::assertSame([[$running, $reached, true], [$running, $next, false], [$running, $agents, false], [$over, $onB, true]], $shares);
        $statuses = $installed->table('grant_parts')->pluck('status', 'id')->all();
        self::assertSame(['done', 'running', 'done'], [$statuses[$over], $statuses[$running], $statuses[$through]], 'one its cursor had seen through is over');
        self::assertFalse($installed->getSchemaBuilder()->hasColumn('grant_parts', 'last_subscription_id'));
    }

    /** …an agents' and a group's grant with their own alone. */
    public function testAGrantUnderWayKeepsToItsAudience(): void
    {
        $installed = self::installedAt('0.12.1', 'amo_');
        $server = static fn(string $name): int => $installed->table('servers')->insertGetId(['name' => $name, 'driver' => '3x-ui', 'base_url' => "https://{$name}.test"]);
        [$a, $b] = [$server('a'), $server('b')];
        $level = $installed->table('agency_levels')->insertGetId(['name' => 'نقره‌ای']);
        $agent = $installed->table('users')->insertGetId(['telegram_id' => 1, 'agency_level_id' => $level]);
        $member = $installed->table('users')->insertGetId(['telegram_id' => 2]);
        $shop = $installed->table('bots')->insertGetId(['user_id' => $agent]);
        $group = $installed->table('customer_groups')->insertGetId(['name' => 'VIP']);
        $installed->table('customer_group_user')->insert(['customer_group_id' => $group, 'user_id' => $member]);
        $ids = [];
        foreach ([$a, $b] as $on) {
            foreach ([[$agent, $shop], [$member, 1], [$agent, 1]] as [$user, $bot]) {
                $ids[$on][] = $installed->table('subscriptions')->insertGetId(['user_id' => $user, 'bot_id' => $bot, 'server_id' => $on, 'remote_name' => "s_{$on}_{$user}_{$bot}", 'status' => 'active']);
            }
        }
        foreach ([['agents', null, $a], ['group', $group, $b]] as [$audience, $of, $on]) {
            $grant = $installed->table('grants')->insertGetId(['days' => 5, 'audience' => $audience, 'customer_group_id' => $of, 'upto_subscription_id' => 99]);
            $installed->table('grant_parts')->insert(['grant_id' => $grant, 'server_id' => $on, 'status' => 'running']);
        }

        self::upgradeToCode($installed, from: '0.12.1');

        self::assertSame([$ids[$a][0], $ids[$b][1]], $installed->table('grant_shares')->orderBy('id')->pluck('subscription_id')->map(intval(...))->all());
    }

    /** A backup of 0.12.1 restored: its rows went in without their cursors, so nobody can say who had their days. */
    public function testAGrantUnderWayInAnOlderBackupIsStoppedNotBegunAgain(): void
    {
        $restored = self::freshInstall();
        $server = $restored->table('servers')->insertGetId(['name' => 'a', 'driver' => '3x-ui', 'base_url' => 'https://a.test']);
        $grant = $restored->table('grants')->insertGetId(['days' => 5, 'audience' => 'all']);
        $restored->table('grant_parts')->insert(['grant_id' => $grant, 'server_id' => $server, 'status' => 'running', 'total' => 3, 'granted' => 1]);

        self::upgradeToCode($restored, from: '0.12.1');

        $part = $restored->table('grant_parts')->first() ?? self::fail('The part is gone.');
        self::assertSame(['cancelled', 1], [$part->status, (int) $part->granted]);
        self::assertNotNull($part->finished_at);
    }

    /**
     * 0.13.0 gives every purchase paid before it its place in the order its customer's were paid: the first of its
     * payments' times, a refunded one's too — none to one not paid, or of another kind. On prefixed tables, in batches,
     * and a run after one cut short leaves the places given as they are.
     */
    public function testThePurchasesPaidBeforeGetTheirPlacesInTheOrderTheyWerePaid(): void
    {
        $installed = self::installedAt('0.12.1', 'amo_');
        $user = $installed->table('users')->insertGetId(['telegram_id' => 1]);
        $method = $installed->table('payment_methods')->insertGetId(['driver' => 'card', 'label' => 'کارت', 'config' => '']);
        $order = static fn(string $type, string $status): int => $installed->table('orders')->insertGetId(['user_id' => $user, 'type' => $type, 'status' => $status, 'amount' => '120000', 'updated_at' => '2026-09-01 00:00:00']);
        $paid = static fn(int $order, ?string $at, string $status = 'paid'): bool => $installed->table('payments')->insert(['order_id' => $order, 'payment_method_id' => $method, 'status' => $status, 'amount' => '120000', 'paid_at' => $at]);
        $second = $order('purchase', 'fulfilled');
        $first = $order('purchase', 'refunded');
        $unpaid = $order('purchase', 'pending');
        $topUp = $order('wallet_topup', 'fulfilled');
        $paid($second, '2026-10-02 12:00:01');
        $paid($second, '2026-10-05 12:00:00');
        $paid($first, null, 'failed');
        $paid($first, '2026-10-02 12:00:00', 'refunded');
        $paid($unpaid, null, 'pending');
        $paid($topUp, '2026-10-01 12:00:00');
        $many = [];
        for ($i = 0; $i < 600; $i++) {
            $many[] = $order('purchase', 'fulfilled');
            $paid(end($many), '2026-10-03 12:00:00');
        }

        self::upgradeToCode($installed, from: '0.12.1');
        $turn = static fn(string $at): int => (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->getTimestamp() * 1_000_000;
        $places = static fn(array $ids): array => $installed->table('orders')->whereIn('id', $ids)->orderBy('id')->pluck('paid_turn')->map(static fn(mixed $place): ?int => $place === null ? null : (int) $place)->all();
        self::assertSame([$turn('2026-10-02 12:00:01'), $turn('2026-10-02 12:00:00'), null, null], $places([$second, $first, $unpaid, $topUp]));
        self::assertSame(array_fill(0, 600, $turn('2026-10-03 12:00:00')), $places($many), 'more than a batch');
        self::assertSame(['2026-09-01 00:00:00'], $installed->table('orders')->distinct()->pluck('updated_at')->all());

        // Cut short after one batch, with a purchase paid since by its own place.
        $installed->table('orders')->whereIn('id', array_slice($many, 300))->update(['paid_turn' => null]);
        $installed->table('orders')->where('id', $second)->update(['paid_turn' => 7]);
        self::upgradeToCode($installed, from: '0.12.1');
        self::assertSame([7], $places([$second]));
        self::assertSame(array_fill(0, 600, $turn('2026-10-03 12:00:00')), $places($many));
    }

    /**
     * …and each customer the last of theirs, which their next purchase's comes after though the server's clock is put
     * back: none to one who paid nothing, more than a batch of them, and one who bought since keeps their own.
     */
    public function testEachCustomersLastPlaceIsTheLargestOfTheirPurchases(): void
    {
        $installed = self::installedAt('0.12.1', 'amo_');
        $method = $installed->table('payment_methods')->insertGetId(['driver' => 'card', 'label' => 'کارت', 'config' => '']);
        $bought = static function (int $user, string ...$times) use ($installed, $method): void {
            foreach ($times as $at) {
                $order = $installed->table('orders')->insertGetId(['user_id' => $user, 'type' => 'purchase', 'status' => 'fulfilled', 'amount' => '120000']);
                $installed->table('payments')->insert(['order_id' => $order, 'payment_method_id' => $method, 'status' => 'paid', 'amount' => '120000', 'paid_at' => $at]);
            }
        };
        $users = [];
        for ($i = 1; $i <= 520; $i++) {
            $users[] = $installed->table('users')->insertGetId(['telegram_id' => $i, 'updated_at' => '2026-09-01 00:00:00']);
        }
        [$twice, $never] = $users;
        $far = $users[519];
        $bought($twice, '2026-10-05 12:00:00', '2026-10-02 12:00:00');
        $bought($far, '2026-10-04 12:00:00');

        self::upgradeToCode($installed, from: '0.12.1');
        $turn = static fn(string $at): int => (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->getTimestamp() * 1_000_000;
        $last = static fn(int $user): ?int => ($place = $installed->table('users')->where('id', $user)->value('last_paid_turn')) === null ? null : (int) $place;
        self::assertSame([$turn('2026-10-05 12:00:00'), null, $turn('2026-10-04 12:00:00')], [$last($twice), $last($never), $last($far)]);
        self::assertSame(['2026-09-01 00:00:00'], $installed->table('users')->distinct()->pluck('updated_at')->all());

        // Run again, after one bought since and one whose batch a run cut short had not written.
        $since = $turn('2026-10-09 12:00:00');
        $installed->table('users')->where('id', $twice)->update(['last_paid_turn' => $since]);
        $installed->table('users')->where('id', $far)->update(['last_paid_turn' => null]);
        $installed->table('orders')->where('user_id', $far)->update(['paid_turn' => null]);
        self::upgradeToCode($installed, from: '0.12.1');
        self::assertSame([$since, null, $turn('2026-10-04 12:00:00')], [$last($twice), $last($never), $last($far)]);
    }

    /** What a panel said as it failed may hold its server's token in the clear: kept by 0.12.1, it goes, and nothing else. */
    public function testWhatAPanelLastSaidIsForgottenAndItsServerReadsAsNotAsked(): void
    {
        $installed = self::installedAt('0.12.1', 'amo_');
        $server = static fn(string $name, ?string $error): int => $installed->table('servers')->insertGetId(['name' => $name, 'driver' => '3x-ui', 'base_url' => "https://{$name}.test", 'last_error' => $error, 'last_checked_at' => '2026-10-02 12:00:00']);
        $down = $server('down', 'پنل توکن API را نپذیرفت. (bad token tok-1)');
        $up = $server('up', null);
        $installed->table('migration_leftovers')->insert(['server_id' => $down, 'remote_name' => 'ali_1', 'last_error' => 'bad token tok-1']);

        self::upgradeToCode($installed, from: '0.12.1');
        self::upgradeToCode($installed, from: '0.12.1');

        $kept = static fn(int $id): array => array_values((array) $installed->table('servers')->where('id', $id)->first(['last_error', 'last_checked_at']));
        self::assertSame([[null, null], [null, '2026-10-02 12:00:00']], [$kept($down), $kept($up)], 'never as one that answered: its next failure would be told as a new one');
        self::assertSame([['ali_1', null]], $installed->table('migration_leftovers')->get(['remote_name', 'last_error'])->map(static fn(object $row): array => array_values((array) $row))->all());
    }

    public function testATermKeptInDaysIsKeptInHours(): void
    {
        $installed = self::firstRelease();
        $user = $installed->table('users')->insertGetId(['telegram_id' => 1]);
        $server = $installed->table('servers')->insertGetId(['name' => 'Berlin', 'driver' => 'fake', 'base_url' => 'https://berlin.test']);
        $monthly = $installed->table('plans')->insertGetId(['name' => 'یک‌ماهه', 'price' => '120000', 'duration_days' => 30]);
        $installed->table('plans')->insert(['name' => 'نامحدود', 'price' => '200000', 'duration_days' => 0]);
        $installed->table('subscriptions')->insert(['user_id' => $user, 'plan_id' => $monthly, 'server_id' => $server, 'remote_name' => 'ali_1', 'subscription_url' => 'https://berlin.test/sub/1', 'duration_days' => 33]);

        self::upgradeToCode($installed);
        self::upgradeToCode($installed);

        self::assertSame(['720', '0'], $installed->table('plans')->orderBy('id')->pluck('duration_hours')->map(strval(...))->all(), 'days × 24, and «never» stays 0 — once, however often it runs');
        self::assertSame('792', (string) $installed->table('subscriptions')->value('duration_hours'));
        self::assertFalse($installed->getSchemaBuilder()->hasColumn('subscriptions', 'duration_days'));
    }

    public function testAShopsReferralRateCarriesOverToRenewals(): void
    {
        $installed = self::firstRelease();
        $agent = $installed->table('bots')->insertGetId(['title' => 'agent']);
        $installed->table('settings')->insert([
            ['bot_id' => 1, 'key' => 'referral.rate', 'value' => '15'],
            ['bot_id' => $agent, 'key' => 'referral.rate', 'value' => '20'],
            ['bot_id' => $agent, 'key' => 'referral.renewal_rate', 'value' => '5'],
        ]);

        self::upgradeToCode($installed);
        self::upgradeToCode($installed);

        $renewal = $installed->table('settings')->where('key', 'referral.renewal_rate')->orderBy('bot_id')->pluck('value', 'bot_id')->all();
        self::assertSame([1 => '15', $agent => '5'], $renewal, 'a rate the shop set carries over; one set already stays — once, however often it runs');
    }

    public function testTheServicesThatEndedAreGivenWhenTheyEnded(): void
    {
        $installed = self::firstRelease();
        $user = $installed->table('users')->insertGetId(['telegram_id' => 1]);
        $server = $installed->table('servers')->insertGetId(['name' => 'Berlin', 'driver' => 'fake', 'base_url' => 'https://berlin.test']);
        $past = now()->subDay()->toDateTimeString();
        $read = now()->subHour()->toDateTimeString();
        $ahead = now()->addDay()->toDateTimeString();
        $service = static fn(string $name, string $status, ?string $expires): array => [
            'user_id' => $user, 'server_id' => $server, 'remote_name' => $name, 'subscription_url' => "https://berlin.test/sub/{$name}",
            'status' => $status, 'expires_at' => $expires, 'last_synced_at' => $read,
        ];
        $installed->table('subscriptions')->insert([
            $service('timed_out', 'expired', $past),
            $service('used_up', 'expired', $ahead),
            $service('gone', 'deleted', null),
            $service('running', 'active', $ahead),
        ]);

        self::upgradeToCode($installed);
        self::upgradeToCode($installed);

        $ended = $installed->table('subscriptions')->orderBy('id')->pluck('ended_at', 'remote_name')->all();
        self::assertSame(['timed_out' => $past, 'used_up' => $read, 'gone' => $read, 'running' => null], $ended, 'the deadline it passed, else its last read — once');
    }

    public function testEveryRenewalSoFarExtendedItsService(): void
    {
        $installed = self::firstRelease();
        $user = $installed->table('users')->insertGetId(['telegram_id' => 1]);
        $order = static fn(string $type): array => ['user_id' => $user, 'type' => $type, 'amount' => '120000'];
        $installed->table('orders')->insert([$order('renewal'), $order('purchase'), $order('topup')]);

        self::upgradeToCode($installed);
        self::upgradeToCode($installed);

        self::assertSame(['extend', null, null], $installed->table('orders')->orderBy('id')->pluck('renewal_method')->all(), 'a renewal extended its service; other orders have no method');
    }

    public function testACashbackRuleForEveryKindOfOrderIsForExtraDevicesToo(): void
    {
        $installed = self::installedAt('0.3.0');
        $rule = static fn(?array $kinds): array => ['percent' => 5, 'order_types' => $kinds === null ? null : json_encode($kinds)];
        $installed->table('cashback_rules')->insert([
            $rule(['purchase', 'renewal', 'extra_traffic', 'extra_time']),
            $rule(['renewal', 'purchase', 'extra_time', 'extra_traffic']),
            $rule(['purchase', 'renewal']),
            $rule(null),
        ]);

        self::upgradeToCode($installed);
        self::upgradeToCode($installed);

        $kinds = $installed->table('cashback_rules')->orderBy('id')->pluck('order_types')->map(static fn(?string $kinds): ?array => $kinds === null ? null : json_decode($kinds, true))->all();
        $every = ['purchase', 'renewal', 'extra_traffic', 'extra_time', 'extra_devices'];
        self::assertSame([$every, $every, ['purchase', 'renewal'], null], $kinds, 'every kind 0.3.0 sold is every kind still; fewer, or none named (purchases and renewals), stay — once, however often it runs');
    }

    public function testACardMethodsCardBecomesItsFirstCardRowAndEveryPaymentOfItWasShownIt(): void
    {
        $installed = self::installedAt('0.4.0');
        $agent = $installed->table('bots')->insertGetId(['title' => 'agent']);
        $method = static fn(int $bot, array $config): array => ['bot_id' => $bot, 'driver' => 'manual', 'label' => 'کارت', 'config' => json_encode($config), 'enabled' => true, 'sort' => 2];
        $mellat = $installed->table('payment_methods')->insertGetId($method(1, ['card_number' => '6037997700001119', 'card_holder' => ' Sara ', 'instructions' => 'رسید را بفرستید.', 'auto_approve_after' => 30]));
        // Kept as typed (its form read a kept number so): Persian digits, a dash and a space.
        $theirs = $installed->table('payment_methods')->insertGetId($method($agent, ['card_number' => '۵۸۹۲-۱۰۱۰ ۱۲۳۴ ۵۶۷۰', 'card_holder' => 'Reza']));
        $broken = $installed->table('payment_methods')->insertGetId($method(1, ['card_number' => '6037997700001111', 'card_holder' => 'AmoBot']));
        $user = $installed->table('users')->insertGetId(['telegram_id' => 1]);
        $order = $installed->table('orders')->insertGetId(['user_id' => $user, 'type' => 'topup', 'amount' => '100000']);
        foreach ([$mellat, $mellat, $broken] as $paidWith) {
            $installed->table('payments')->insert(['order_id' => $order, 'payment_method_id' => $paidWith, 'amount' => '100000']);
        }

        self::upgradeToCode($installed);
        self::upgradeToCode($installed);

        $cards = $installed->table('payment_cards')->orderBy('id')->get(['bot_id', 'payment_method_id', 'number', 'holder', 'bank', 'enabled', 'sort', 'daily_cap'])->map(static fn(object $card): array => (array) $card)->all();
        self::assertEquals([
            ['bot_id' => 1, 'payment_method_id' => $mellat, 'number' => '6037997700001119', 'holder' => 'Sara', 'bank' => null, 'enabled' => 1, 'sort' => 1, 'daily_cap' => null],
            ['bot_id' => $agent, 'payment_method_id' => $theirs, 'number' => '5892101012345670', 'holder' => 'Reza', 'bank' => null, 'enabled' => 1, 'sort' => 1, 'daily_cap' => null],
        ], $cards, "each method's card a row of its shop, its bare digits — once, however often it runs; a number its form would refuse makes none");
        $card = $installed->table('payment_cards')->where('payment_method_id', $mellat)->value('id');
        self::assertSame([$card, $card, null], $installed->table('payments')->orderBy('id')->pluck('card_id')->all(), 'its payments were shown it');
        $configs = $installed->table('payment_methods')->whereIn('id', [$mellat, $theirs, $broken])->orderBy('id')->pluck('config')->map(static fn(string $config): array => json_decode($config, true))->all();
        self::assertSame([['instructions' => 'رسید را بفرستید.', 'auto_approve_after' => 30], [], []], $configs, 'the card is no setting any more; the rest stays');
    }

    public function testAnUpgradeThatStopsBeforeItsEndLeavesTheCardWhereTheCodePutBackReadsIt(): void
    {
        $installed = self::installedAt('0.4.0');
        $card = ['card_number' => '6037997700001119', 'card_holder' => 'Sara'];
        $method = $installed->table('payment_methods')->insertGetId(['bot_id' => 1, 'driver' => 'manual', 'label' => 'کارت', 'config' => json_encode($card), 'enabled' => true, 'sort' => 2]);
        $config = static fn(): array => json_decode((string) $installed->table('payment_methods')->where('id', $method)->value('config'), true);
        // A later step fails — the disk is full when the outside row is written.
        $installed->statement("CREATE TRIGGER disk_full BEFORE INSERT ON payment_methods WHEN NEW.driver = 'outside' BEGIN SELECT RAISE(ABORT, 'database or disk is full'); END");

        try {
            self::upgradeToCode($installed);
            self::fail('The upgrade went through.');
        } catch (UpgradeFailedException) {
            // Stopped half-way: the update puts the code it came from back.
        }
        self::assertSame($card, $config(), 'the card 0.4.0 shows, still where it reads it');

        $installed->statement('DROP TRIGGER disk_full');
        self::upgradeToCode($installed);

        self::assertSame([], $config(), 'gone once the run is through');
        self::assertSame(1, $installed->table('payment_cards')->where('payment_method_id', $method)->count(), 'its one card row, however often it ran');
    }

    public function testEveryShopGetsTheOutsideRowAfterItsOtherMethods(): void
    {
        $installed = self::installedAt('0.4.0');
        $installed->table('bots')->insert(['id' => 2]);
        $installed->table('payment_methods')->insert([
            ['bot_id' => 2, 'driver' => 'wallet', 'label' => 'کیف پول', 'config' => '[]', 'enabled' => true, 'sort' => 1],
            ['bot_id' => 2, 'driver' => 'manual', 'label' => 'کارت', 'config' => '[]', 'enabled' => true, 'sort' => 4],
        ]);

        self::upgradeToCode($installed);
        self::upgradeToCode($installed);

        $outside = $installed->table('payment_methods')->where('driver', 'outside')->orderBy('bot_id')->get(['bot_id', 'label', 'sort'])->map(static fn(object $row): array => [(int) $row->bot_id, $row->label, (int) $row->sort])->all();
        self::assertSame([[1, 'خارج از فروشگاه', 2], [2, 'خارج از فروشگاه', 5]], $outside, 'one each, after the shop\'s other methods — once, however often it runs');
    }

    public function testAServerKeptBeforeTheProxyIsReachedStraightAsBefore(): void
    {
        $installed = self::installedAt('0.4.0');
        $installed->table('servers')->insert(['name' => 'Berlin', 'driver' => 'fake', 'base_url' => 'https://berlin.test:2053/base', 'meta' => '{"timeout":45}']);

        self::upgradeToCode($installed);

        $server = (new Server())->newFromBuilder((array) $installed->table('servers')->first());
        self::assertSame([false, null, null, null, null], [$server->proxy_enabled, $server->proxy_host, $server->proxy_port, $server->proxy_username, $server->getRawOriginal('proxy_password')], 'no proxy');
        $connection = PanelConnection::of($server);
        self::assertSame(['https://berlin.test:2053/base', 45, null], [$connection->baseUrl, $connection->timeout, $connection->proxy], 'its panel reached straight, its options as they were');
    }

    public function testTheLinesAndAnswersWrittenBeforeTheKeysAreKeptWithoutOne(): void
    {
        $installed = self::installedAt('0.6.0');
        $user = $installed->table('users')->insertGetId(['telegram_id' => 1]);
        $agent = $installed->table('bots')->insertGetId(['title' => 'agent']);
        $line = ['user_id' => $user, 'type' => 'credit', 'amount' => '1000', 'balance_after' => '1000', 'reviewer' => 'root'];
        $installed->table('wallet_transactions')->insert([$line, ['balance_after' => '2000'] + $line]);
        $traffic = ['bot_id' => $agent, 'type' => 'adjust', 'bytes' => 1, 'balance_after' => 1, 'reviewer' => 'root'];
        $installed->table('traffic_transactions')->insert([$traffic, ['balance_after' => 2] + $traffic]);
        $ticket = $installed->table('tickets')->insertGetId(['user_id' => $user, 'subject' => 'قطعی اتصال']);
        $answer = ['ticket_id' => $ticket, 'author' => 'support', 'reviewer' => 'root', 'body' => 'سلام', 'channel' => 'panel'];
        $installed->table('ticket_messages')->insert([$answer, $answer]);
        // A run that stopped after the wallet's column, before its index.
        $installed->getSchemaBuilder()->table('wallet_transactions', static function (Blueprint $table): void {
            $table->string('request_key', 64)->nullable();
        });

        self::upgradeToCode($installed);
        self::upgradeToCode($installed);

        self::assertSame(self::shape(self::freshInstall()), self::shape($installed));
        foreach (['wallet_transactions', 'traffic_transactions', 'ticket_messages'] as $table) {
            self::assertSame([null, null], $installed->table($table)->orderBy('id')->pluck('request_key')->all(), "{$table}: each row kept, with no key — many of them under the key's unique index");
        }
    }

    public function testAnOwnersCardTextShowsTheAmountToCopyInRialAsItsButtonCopiesIt(): void
    {
        $installed = self::installedAt('0.7.0');
        $agent = $installed->table('bots')->insertGetId(['title' => 'agent']);
        $encode = static fn(string $wording): string => json_encode($wording, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $installed->table('settings')->insert([
            ['bot_id' => 1, 'key' => 'bot.text.card_instructions', 'value' => $encode("مبلغ %amount% را واریز کنید:\n💳 <code>%card%</code>\n💰 مبلغ: <code>%amount_digits%</code> تومان")],
            ['bot_id' => $agent, 'key' => 'bot.text.pay_online_card', 'value' => $encode('یا به این کارت: <code>%card%</code>، <code>%amount_digits%</code> تومان')],
            // Worded otherwise: as the owner wrote it.
            ['bot_id' => $agent, 'key' => 'bot.text.card_instructions', 'value' => $encode('مبلغ %amount_digits% تومان را به <code>%card%</code> بزنید.')],
            ['bot_id' => 1, 'key' => 'bot.text.welcome', 'value' => $encode('<code>%amount_digits%</code> تومان')],
        ]);

        self::upgradeToCode($installed);
        self::upgradeToCode($installed);

        $wordings = $installed->table('settings')->orderBy('id')->pluck('value')->map(static fn(string $value): mixed => json_decode($value, true))->all();
        self::assertSame([
            "مبلغ %amount% را واریز کنید:\n💳 <code>%card%</code>\n💰 مبلغ: <code>%amount_rial%</code> ریال",
            'یا به این کارت: <code>%card%</code>، <code>%amount_rial%</code> ریال',
            'مبلغ %amount_digits% تومان را به <code>%card%</code> بزنید.',
            '<code>%amount_digits%</code> تومان',
        ], $wordings, 'only the card texts\' amount to copy, in every shop, once');
    }

    /**
     * Each bot's webhook address kept in its settings loses its secret — the main bot's and an agent's —, on a database
     * whose tables have a prefix (DB_PREFIX) too; nothing else is touched, and running it again changes nothing more.
     */
    public function testEachBotsKeptWebhookAddressLosesItsSecret(): void
    {
        $installed = self::installedAt('0.10.4', 'amo_');
        $agent = $installed->table('bots')->insertGetId(['title' => 'agent']);
        $encode = static fn(string $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $installed->table('settings')->insert([
            ['bot_id' => 1, 'key' => 'telegram.webhook_url', 'value' => $encode('https://shop.example/store/webhooks/telegram/main_secret-0123456789')],
            ['bot_id' => $agent, 'key' => 'telegram.webhook_url', 'value' => $encode("https://shop.example/store/webhooks/telegram/bot/{$agent}/0123456789abcdef0123456789abcdef0123456789abcdef")],
            ['bot_id' => 1, 'key' => 'telegram.poll_heartbeat_at', 'value' => $encode('2026-11-26T10:00:00+00:00')],
            ['bot_id' => 1, 'key' => 'bot.text.welcome', 'value' => $encode('https://shop.example/webhooks/telegram/a_word_of_the_owners')],
        ]);

        self::upgradeToCode($installed);
        self::upgradeToCode($installed);
        (require self::ROOT . '/database/upgrades/0.11.0.php')($installed->getSchemaBuilder(), $installed);

        self::assertSame([
            'https://shop.example/store/webhooks/telegram/***',
            "https://shop.example/store/webhooks/telegram/bot/{$agent}/***",
            '2026-11-26T10:00:00+00:00',
            'https://shop.example/webhooks/telegram/a_word_of_the_owners',
        ], $installed->table('settings')->orderBy('id')->pluck('value')->map(static fn(string $value): mixed => json_decode($value, true))->all(), 'every bot\'s address masked, once; nothing else');
        self::assertSame(4, (int) $installed->selectOne('select count(*) as n from "amo_settings"')->n, 'the prefixed table');

        // A fresh install has nothing to mask: the step finds no row.
        $fresh = self::connection();
        $fresh->setTablePrefix('amo_');
        (new Schema($fresh, new SqliteDriver(self::ROOT), require self::ROOT . '/database/schema.php'))->create();
        (require self::ROOT . '/database/upgrades/0.11.0.php')($fresh->getSchemaBuilder(), $fresh);
        self::assertSame(0, $fresh->table('settings')->count());
    }

    /**
     * 0.12.0 moves the settings search's favorites of «ساعت گزارش روزانه» and «ساعت قرعه‌کشی» to their fields' new names
     * — the owner's list and an agent's, on a database whose tables have a prefix (DB_PREFIX) —, each list in its order,
     * a setting held under both names once; nothing else is touched, and running it again changes nothing more.
     */
    public function testTheFavoritesOfTheReportsAndTheDrawsTimeFollowTheirFields(): void
    {
        $installed = self::installedAt('0.11.5', 'amo_');
        $agent = $installed->table('bots')->insertGetId(['title' => 'agent']);
        $encode = static fn(mixed $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $installed->table('settings')->insert([
            ['bot_id' => 1, 'key' => 'panel.favorites', 'value' => $encode(['page:/plans', 'setting:/bot-settings/reports#daily_report_hour', 'setting:/loyalty/lottery#lottery_hour', 'setting:/bot-settings/wallet#wallet_topup_min'])],
            ['bot_id' => $agent, 'key' => 'panel.favorites', 'value' => $encode(['setting:/bot-settings/reports#daily_report_time', 'setting:/bot-settings/reports#daily_report_hour'])],
            ['bot_id' => 1, 'key' => 'bot.text.welcome', 'value' => $encode('#lottery_hour')],
        ]);

        self::upgradeToCode($installed);
        (require self::ROOT . '/database/upgrades/0.12.0.php')($installed->getSchemaBuilder(), $installed);

        self::assertSame([
            ['page:/plans', 'setting:/bot-settings/reports#daily_report_time', 'setting:/loyalty/lottery#lottery_time', 'setting:/bot-settings/wallet#wallet_topup_min'],
            ['setting:/bot-settings/reports#daily_report_time'],
            '#lottery_hour',
        ], $installed->table('settings')->orderBy('id')->pluck('value')->map(static fn(string $value): mixed => json_decode($value, true))->all(), 'each list renamed in its order, a setting once; nothing else');
        self::assertSame(3, (int) $installed->selectOne('select count(*) as n from "amo_settings"')->n, 'the prefixed table');
    }

    /**
     * 0.11.1 gives every shop the default devices of «آموزش» — the main shop and an agent's, on a database whose tables
     * have a prefix (DB_PREFIX) — exactly as Tutorials\Support\Defaults holds them, which is what a fresh install gives the
     * main shop: the upgrade's own copy of them is the class's. Only the run that makes the tables does (its mark gone once
     * every shop has them): run again (a restore of an older backup runs every upgrade since), a shop that emptied its
     * «آموزش» on purpose keeps it empty, one with its own keeps them alone, and one opened since gets none from it (an
     * agent's shop opens with them: AgencyActions).
     */
    public function testOnlyTheRunThatMakesTheTablesGivesEveryShopTheDefaults(): void
    {
        $installed = self::installedAt('0.11.0', 'amo_');
        $agent = $installed->table('bots')->insertGetId(['title' => 'agent']);
        $emptied = $installed->table('bots')->insertGetId(['title' => 'emptied it']);
        $upgrade = require self::ROOT . '/database/upgrades/0.11.1.php';

        $upgrade($installed->getSchemaBuilder(), $installed);
        $defaults = self::defaultTutorials();
        self::assertSame($defaults, self::tutorials($installed, $emptied));
        $installed->table('tutorial_platforms')->where('bot_id', $emptied)->delete();
        $own = $installed->table('bots')->insertGetId(['title' => 'its own']);
        $installed->table('tutorial_platforms')->insert(['bot_id' => $own, 'name' => '📺 تلویزیون', 'kind' => 'tv', 'sort' => 1]);
        $late = $installed->table('bots')->insertGetId(['title' => 'opened since']);
        $upgrade($installed->getSchemaBuilder(), $installed);

        self::assertSame($defaults, self::tutorials($installed, 1), 'the main shop: the class\'s defaults, once');
        self::assertSame($defaults, self::tutorials($installed, $agent), 'an agent\'s shop too');
        self::assertSame([], self::tutorials($installed, $emptied), 'a shop that emptied its own keeps it empty');
        self::assertSame([], self::tutorials($installed, $late), 'the run after makes no table: none for a shop opened since');
        self::assertSame(['📺 تلویزیون'], $installed->table('tutorial_platforms')->where('bot_id', $own)->pluck('name')->all(), 'a shop with its own keeps them alone');
        self::assertSame(2 * 12, $installed->table('tutorial_guides')->count(), 'no guide twice');
        self::assertSame(2 * 4 + 1, (int) $installed->selectOne('select count(*) as n from "amo_tutorial_platforms"')->n, 'the prefixed table');
        self::assertSame(0, $installed->table('settings')->where('key', self::MARK)->count(), 'the mark went with the last shop');

        $fresh = self::freshInstall();
        self::assertSame($defaults, self::tutorials($fresh, 1), 'a fresh install gives the main shop the same');
        (require self::ROOT . '/database/upgrades/0.11.1.php')($fresh->getSchemaBuilder(), $fresh);
        self::assertSame(4, $fresh->table('tutorial_platforms')->count(), 'and the upgrade adds nothing to it');
    }

    /**
     * 0.11.1's payment method rules (`payment_methods.min_account_days`, `payment_method_users`), a prorated refund's
     * mark (`orders.refunded_amount`) and what it reads (`orders.delivered_bytes`, `delivered_hours`, `used_before_bytes`,
     * `subscriptions.prior_used_bytes`, `owner_since`, `counted_from`, `counted_used_bytes`) come on a run that finds
     * «آموزش» there already — a database that ran an earlier build of 0.11.1, a restore — after its defaults' rule, which
     * then gives none; a lists' table made without its indexes and keys gets them (a customer once per method, the rows
     * going with their method and customer).
     */
    public function testTheMethodRulesAndTheRefundMarkComeOnARunThatFindsTheTutorialsThere(): void
    {
        $installed = self::installedAt('0.11.0');
        $upgrade = require self::ROOT . '/database/upgrades/0.11.1.php';
        $upgrade($installed->getSchemaBuilder(), $installed);
        $schema = $installed->getSchemaBuilder();
        // As an earlier build of 0.11.1 left it: «آموزش» alone, and the lists' table its columns alone (a run cut short).
        $schema->drop('payment_method_users');
        $schema->table('payment_methods', static fn(Blueprint $table) => $table->dropColumn('min_account_days'));
        $schema->table('orders', static fn(Blueprint $table) => $table->dropColumn('refunded_amount'));
        $schema->table('orders', static fn(Blueprint $table) => $table->dropColumn(['delivered_bytes', 'delivered_hours', 'used_before_bytes']));
        $schema->table('subscriptions', static fn(Blueprint $table) => $table->dropColumn(['prior_used_bytes', 'owner_since', 'counted_from', 'counted_used_bytes']));
        $schema->create('payment_method_users', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('bot_id')->default(1);
            $table->foreignId('payment_method_id');
            $table->foreignId('user_id');
            $table->string('rule', 8);
            $table->string('note', 255)->nullable();
            $table->string('created_by', 64)->nullable();
            $table->timestamps();
        });
        $platforms = $installed->table('tutorial_platforms')->count();

        $upgrade($installed->getSchemaBuilder(), $installed);
        // The releases since 0.11.1 too, for the whole shape below.
        self::upgradeToCode($installed, from: '0.11.1');

        $fresh = self::shape(self::freshInstall());
        foreach (['payment_methods', 'payment_method_users', 'orders', 'subscriptions'] as $table) {
            self::assertSame($fresh[$table], self::shape($installed)[$table], $table);
        }
        self::assertSame($fresh, self::shape($installed));
        self::assertSame($platforms, $installed->table('tutorial_platforms')->count(), 'the tutorials were there: no defaults again');
    }

    /**
     * 0.11.1 fills in what the orders from before it delivered (their plan's while it was not changed since, a renewal
     * that reset nothing its own `given_*`), and seeds — on every run, where it is still 0 — what each service's traffic
     * count used before its panel's counters last started afresh: what the orders since the count began delivered beyond
     * its quota, where all of their traffic is known. So a restore of a backup made before 0.11.1, which runs this upgrade
     * on a database that has its columns, seeds the services it put back too; one seeded already is not seeded again, and
     * a run with nothing left to fill writes nothing. On prefixed tables (DB_PREFIX).
     */
    public function testTheOrdersFromBeforeAreFilledInAndWhatTheirCountsUsedSeeded(): void
    {
        $installed = self::installedAt('0.11.0', 'amo_');
        $gb = 1024 ** 3;
        $user = $installed->table('users')->insertGetId(['telegram_id' => 1]);
        $server = $installed->table('servers')->insertGetId(['name' => 'Berlin', 'driver' => 'fake', 'base_url' => 'https://berlin.test']);
        $plan = $installed->table('plans')->insertGetId(['name' => 'یک‌ماهه', 'price' => '120000', 'duration_hours' => 720, 'traffic_gb' => 30, 'updated_at' => '2026-09-01 12:00:00']);
        $edited = $installed->table('plans')->insertGetId(['name' => 'ویرایش‌شده', 'price' => '120000', 'duration_hours' => 720, 'traffic_gb' => 30, 'updated_at' => '2026-10-15 12:00:00']);
        $service = static fn(string $name, int $quota): int => $installed->table('subscriptions')->insertGetId(['user_id' => $user, 'plan_id' => $plan, 'server_id' => $server, 'remote_name' => $name, 'subscription_url' => "https://berlin.test/sub/{$name}", 'traffic_limit_bytes' => $quota]);
        $order = static fn(int $service, string $type, string $at, array $more = []): int => $installed->table('orders')->insertGetId($more + ['user_id' => $user, 'type' => $type, 'status' => 'fulfilled', 'plan_id' => $plan, 'subscription_id' => $service, 'amount' => '120000', 'fulfilled_at' => $at]);
        // Moved with 10 GB left of its 30: 20 GB used before the new client counted from 0.
        $moved = $service('moved', 10 * $gb);
        $order($moved, 'purchase', '2026-10-01 12:00:00');
        // Renewed (extend, 30 GB, given 30) into a period that began with 30 GB: 30 GB used or lost before.
        $begun = $service('begun', 30 * $gb);
        $order($begun, 'purchase', '2026-10-01 12:00:00');
        $extend = $order($begun, 'renewal', '2026-10-20 12:00:00', ['given_bytes' => 30 * $gb, 'given_hours' => 720]);
        // A reset-traffic renewal began its count: nothing before it counts.
        $reset = $service('reset', 30 * $gb);
        $order($reset, 'purchase', '2026-10-01 12:00:00');
        $order($reset, 'renewal', '2026-10-20 12:00:00', ['reset_traffic' => true, 'given_bytes' => 10 * $gb]);
        // Extra traffic on top: 30 + 10 delivered, a 40 GB quota.
        $extra = $service('extra', 40 * $gb);
        $order($extra, 'purchase', '2026-10-01 12:00:00');
        $order($extra, 'extra_traffic', '2026-10-05 12:00:00', ['plan_id' => null, 'traffic_bytes' => 10 * $gb]);
        // An order whose plan is gone: its traffic unknown, nothing seeded.
        $unknown = $service('unknown', 10 * $gb);
        $order($unknown, 'purchase', '2026-10-01 12:00:00', ['plan_id' => null]);
        $unlimited = $service('unlimited', 0);
        $order($unlimited, 'purchase', '2026-10-01 12:00:00');
        // Moved too, but its plan was changed after it was sold: what it delivered unknown, nothing seeded.
        $changed = $service('changed', 10 * $gb);
        $changedSale = $order($changed, 'purchase', '2026-10-01 12:00:00', ['plan_id' => $edited]);

        $upgrade = require self::ROOT . '/database/upgrades/0.11.1.php';
        $upgrade($installed->getSchemaBuilder(), $installed);

        self::assertSame(['moved' => 20, 'begun' => 30, 'reset' => 0, 'extra' => 0, 'unknown' => 0, 'unlimited' => 0, 'changed' => 0], self::priorUsed($installed));
        self::assertSame(['delivered_bytes' => 30 * $gb, 'delivered_hours' => 720], array_map('intval', (array) $installed->table('orders')->where('id', $extend)->first(['delivered_bytes', 'delivered_hours'])), 'a renewal that reset nothing: what it gave');
        self::assertSame(['delivered_bytes' => null, 'delivered_hours' => null], (array) $installed->table('orders')->where('id', $changedSale)->first(['delivered_bytes', 'delivered_hours']), 'its plan changed since: unknown');
        self::assertTrue($installed->getSchemaBuilder()->hasColumn('subscriptions', 'counted_used_bytes'));

        // Run again — a restore of a backup made before 0.11.1 runs every upgrade since, on a database with every column —:
        // the service it put back as it was then (nothing used before, what its order delivered unknown) is seeded, in one
        // statement with the rest of its 500; one seeded already keeps what it has.
        $installed->table('subscriptions')->where('id', $moved)->update(['prior_used_bytes' => 7 * $gb, 'traffic_limit_bytes' => $gb]);
        $restored = $service('restored', 5 * $gb);
        $restoredSale = $order($restored, 'purchase', '2026-10-01 12:00:00');
        $writes = self::writes($installed);
        $upgrade($installed->getSchemaBuilder(), $installed);
        self::assertSame(['moved' => 7, 'begun' => 30, 'reset' => 0, 'extra' => 0, 'unknown' => 0, 'unlimited' => 0, 'changed' => 0, 'restored' => 25], self::priorUsed($installed));
        self::assertSame(['delivered_bytes' => 30 * $gb, 'delivered_hours' => 720], array_map('intval', (array) $installed->table('orders')->where('id', $restoredSale)->first(['delivered_bytes', 'delivered_hours'])), 'its plan\'s');
        self::assertCount(1, array_filter($writes->getArrayCopy(), static fn(string $sql): bool => str_contains($sql, 'prior_used_bytes')), 'one statement seeds them');

        // Nothing left to fill: a run again writes nothing.
        $writes->exchangeArray([]);
        $upgrade($installed->getSchemaBuilder(), $installed);
        self::assertSame([], $writes->getArrayCopy());
        self::assertSame(['moved' => 7, 'begun' => 30, 'reset' => 0, 'extra' => 0, 'unknown' => 0, 'unlimited' => 0, 'changed' => 0, 'restored' => 25], self::priorUsed($installed));
    }

    /**
     * 0.11.1 stopped before any one of its queries — a time limit, a killed request: MySQL changes a table outside any
     * transaction — and run again ends as a run never stopped: every table, index and key there, every shop with the
     * default «آموزش» once (the mark the run that makes the tables leaves gives the shops left theirs), and what it fills
     * in filled in alike. Run again with nothing left to do, it writes nothing. On prefixed tables (DB_PREFIX).
     */
    public function testARunStoppedBeforeAnyOfItsQueriesEndsAsAWholeRunWhenRunAgain(): void
    {
        $template = $this->scratchDir() . '/0.11.0.sqlite';
        touch($template);
        $db = self::file($template);
        (new Schema($db, new SqliteDriver(self::ROOT), require self::ROOT . '/tests/Fixtures/schema-0.1.0.php'))->create();
        (new Upgrades($db))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.11.0', static function (): void {});
        self::pastSales($db);
        $db->disconnect();
        $upgrade = require self::ROOT . '/database/upgrades/0.11.1.php';

        $whole = self::copy($template);
        try {
            $queries = 0;
            $whole->beforeExecuting(static function () use (&$queries): void {
                $queries++;
            });
            $upgrade($whole->getSchemaBuilder(), $whole);
            $total = $queries;
            $rows = self::upgradedRows($whole);
            self::assertSame(array_fill_keys([1, 2, 3], self::defaultTutorials()), $rows['tutorials'], 'every shop: the defaults');
            self::assertSame(['moved' => [20 * self::GB, null, null, 0], 'built' => [30 * self::GB, null, null, 0], 'revived' => [10 * self::GB, null, '2026-10-10 12:00:00', 10 * self::GB], 'handed' => [0, '2026-10-05 12:00:00', null, 0], 'bought' => [0, '2026-10-02 12:00:00', null, 0], 'agents' => [25 * self::GB, null, null, 0]], $rows['services']);
            // Each run stopped and run again is held to the tables 0.11.1 makes or changes in full, the others by name.
            $mine = ['tutorial_platforms', 'tutorial_guides', 'tutorial_media', 'payment_methods', 'payment_method_users', 'orders', 'subscriptions'];
            $shape = self::shape($whole, $mine);
            // The releases since 0.11.1 too, for the whole shape.
            self::upgradeToCode($whole, from: '0.11.1');
            self::assertSame(self::shape(self::freshInstall('amo_')), self::shape($whole), 'as a fresh install');
            $writes = self::writes($whole);
            $upgrade($whole->getSchemaBuilder(), $whole);
            self::assertSame([], $writes->getArrayCopy(), 'run again, it writes nothing');
        } finally {
            $whole->disconnect();
        }

        for ($stop = 1; $stop <= $total; $stop++) {
            $db = self::copy($template);
            try {
                $at = $stop;
                $count = 0;
                $db->beforeExecuting(static function () use (&$at, &$count): void {
                    if (++$count === $at) {
                        throw new \RuntimeException("stopped before query {$count}");
                    }
                });
                $stopped = null;
                try {
                    $upgrade($db->getSchemaBuilder(), $db);
                } catch (\RuntimeException $e) {
                    $stopped = $e->getMessage();
                }
                self::assertSame("stopped before query {$stop}", $stopped);

                $at = 0;
                $upgrade($db->getSchemaBuilder(), $db);
                self::assertSame($rows, self::upgradedRows($db), "stopped before query {$stop}, then run again");
                self::assertSame($shape, self::shape($db, $mine), "stopped before query {$stop}, then run again");
            } finally {
                $db->disconnect();
            }
        }
    }

    /**
     * 0.11.1 fills in what the purchases and renewals from before delivered with a statement a rule — a big shop's update
     * fits in a web request — and comes to what its first build's loop, an order at a time, came to: over every mix of the
     * order's kind, state and plan (not changed since, changed after, changed the moment it was delivered, a fraction of a
     * gigabyte, never stamped, none), a service its customer built, what a renewal gave and started afresh, when it was
     * delivered or made, and what was known already — on a database with the columns already, as a restore of an older
     * backup runs it (the first run, from 0.11.0, fills alike: testARunStoppedBeforeAnyOfItsQueriesEndsAsAWholeRunWhenRunAgain).
     */
    public function testTheOrdersFromBeforeAreFilledInByAFewStatementsAsTheFirstBuildsLoopDid(): void
    {
        $installed = self::installedAt('0.11.1', 'amo_');
        $user = $installed->table('users')->insertGetId(['telegram_id' => 1]);
        $plan = static fn(string|int $gb, int $hours, ?string $updated): int => $installed->table('plans')->insertGetId(['name' => "plan {$gb} {$hours} {$updated}", 'price' => '120000', 'traffic_gb' => $gb, 'duration_hours' => $hours, 'updated_at' => $updated]);
        $fraction = $plan('0.5', 36, '2026-09-01 12:00:00');
        $plans = [$plan(30, 720, '2026-09-01 12:00:00'), $plan(30, 720, '2026-10-15 12:00:00'), $plan(30, 720, '2026-10-01 12:00:00'), $fraction, $plan(30, 720, null), null];
        $rows = [];
        foreach (['purchase', 'renewal', 'extra_time'] as $type) {
            foreach ($plans as $planId) {
                foreach ([[null, null], [50 * self::GB, 30], [null, 10]] as [$traffic, $days]) {
                    foreach ([[null, null], [5 * self::GB, 100], [-self::GB, -10]] as [$givenBytes, $givenHours]) {
                        foreach ([[false, false], [true, false], [false, true], [true, true]] as [$resetTraffic, $resetTerm]) {
                            foreach ([[null, null], [7, null], [null, 9]] as [$bytes, $hours]) {
                                $i = count($rows) + 1;
                                [$fulfilled, $made] = match ($i % 5) {
                                    0 => [null, null],
                                    1 => [null, '2026-10-01 12:00:00'],
                                    default => ['2026-10-01 12:00:00', '2026-09-30 12:00:00'],
                                };
                                $rows[] = [
                                    'user_id' => $user, 'type' => $type, 'status' => $i % 7 === 0 ? 'pending' : 'fulfilled', 'plan_id' => $planId, 'amount' => '120000',
                                    'traffic_bytes' => $traffic, 'days' => $days, 'given_bytes' => $givenBytes, 'given_hours' => $givenHours, 'reset_traffic' => $resetTraffic,
                                    'reset_term' => $resetTerm, 'delivered_bytes' => $bytes, 'delivered_hours' => $hours, 'fulfilled_at' => $fulfilled, 'created_at' => $made,
                                ];
                            }
                        }
                    }
                }
            }
        }
        foreach (array_chunk($rows, 40) as $chunk) {
            $installed->table('orders')->insert($chunk);
        }
        $before = $installed->table('orders')->orderBy('id')->get()->keyBy('id');
        $plansThen = $installed->table('plans')->get()->keyBy('id');
        $writes = self::writes($installed);

        (require self::ROOT . '/database/upgrades/0.11.1.php')($installed->getSchemaBuilder(), $installed);

        $expected = [];
        $filled = [];
        foreach ($installed->table('orders')->orderBy('id')->get(['id', 'delivered_bytes', 'delivered_hours']) as $order) {
            $then = $before[$order->id];
            $expected[$order->id] = self::deliveredAsTheLoopDid($then, $then->plan_id === null ? null : $plansThen[$then->plan_id]);
            $filled[$order->id] = [$order->delivered_bytes === null ? null : (int) $order->delivered_bytes, $order->delivered_hours === null ? null : (int) $order->delivered_hours];
        }
        self::assertSame($expected, $filled);
        $orderUpdates = array_filter($writes->getArrayCopy(), static fn(string $sql): bool => preg_match('/^\s*update\s+"amo_orders"/i', $sql) === 1);
        self::assertCount(6, $orderUpdates, 'a statement a rule and measure, for ' . count($rows) . ' orders');
        // Every purchase read off the half-gigabyte plan (none known before was more than 7 bytes): a whole number of bytes.
        self::assertSame([536870912], $installed->table('orders')->where('plan_id', $fraction)->where('type', 'purchase')->where('delivered_bytes', '>', 7)->distinct()->pluck('delivered_bytes')->all());
    }

    /**
     * 0.11.1 fills in when a service from before was last brought back after its time ran out, where it is still unknown:
     * when the latest standing order that did was delivered — a renewal that started its term afresh by any method but
     * «ریست زمان» (one of a package with no term ends the term, one to a service that never ended gives it its first: neither
     * brings it back), or extra days that did —, so the orders delivered before it count nothing towards a prorated refund,
     * as for one brought back since. When that order is a renewal that carried the traffic count on, what the count had
     * used by then goes with it: what it used before the panel's counters started afresh there (`prior_used_bytes`), as
     * the renewal's delivery writes both. On a database with the columns already, so one known is there to keep.
     */
    public function testWhenAServiceFromBeforeWasLastBroughtBackIsFilledIn(): void
    {
        $installed = self::installedAt('0.11.1', 'amo_');
        $user = $installed->table('users')->insertGetId(['telegram_id' => 1]);
        $server = $installed->table('servers')->insertGetId(['name' => 'Berlin', 'driver' => 'fake', 'base_url' => 'https://berlin.test']);
        $plan = $installed->table('plans')->insertGetId(['name' => 'یک‌ماهه', 'price' => '120000', 'duration_hours' => 720, 'traffic_gb' => 30]);
        $service = static fn(string $name, array $more = []): int => $installed->table('subscriptions')->insertGetId($more + ['user_id' => $user, 'plan_id' => $plan, 'server_id' => $server, 'remote_name' => $name, 'subscription_url' => "https://berlin.test/sub/{$name}"]);
        $order = static fn(int $service, string $type, string $at, array $more = []): int => $installed->table('orders')->insertGetId($more + ['user_id' => $user, 'type' => $type, 'status' => 'fulfilled', 'plan_id' => $plan, 'subscription_id' => $service, 'amount' => '120000', 'fulfilled_at' => $at, 'created_at' => $at]);
        $back = ['reset_term' => true, 'given_hours' => 720, 'renewal_method' => 'extend'];
        $ids = [];
        // Each with 7 GB used before its counters last started afresh (as seeded), 3 GB of it known for one.
        foreach (['extended', 'twice', 'made', 'methodless', 'reset traffic', 'restarted', 'termless', 'never ended', 'taken back', 'refunded', 'running', 'undated', 'known', 'counted already'] as $name) {
            $ids[$name] = $service($name, ['prior_used_bytes' => 7 * self::GB] + match ($name) {
                'known' => ['counted_from' => '2026-11-01 00:00:00'],
                'counted already' => ['counted_used_bytes' => 3 * self::GB],
                default => [],
            });
            $order($ids[$name], 'purchase', '2026-09-01 12:00:00');
        }
        $order($ids['extended'], 'renewal', '2026-10-01 12:00:00', $back);
        $order($ids['twice'], 'renewal', '2026-09-15 12:00:00', $back);
        $order($ids['twice'], 'extra_time', '2026-10-20 12:00:00', ['plan_id' => null, 'days' => 3, 'reset_term' => true, 'given_hours' => 72]);
        $order($ids['twice'], 'extra_time', '2026-10-25 12:00:00', ['plan_id' => null, 'days' => 3, 'given_hours' => 72]);
        $order($ids['made'], 'extra_time', '2026-10-03 12:00:00', ['plan_id' => null, 'days' => 3, 'reset_term' => true, 'given_hours' => 72, 'fulfilled_at' => null]);
        $order($ids['methodless'], 'renewal', '2026-10-04 12:00:00', ['renewal_method' => null] + $back);
        $order($ids['reset traffic'], 'renewal', '2026-10-04 12:00:00', ['reset_traffic' => true] + $back);
        $order($ids['restarted'], 'renewal', '2026-10-05 12:00:00', ['renewal_method' => 'reset_time'] + $back);
        $order($ids['termless'], 'renewal', '2026-10-06 12:00:00', ['given_hours' => 0] + $back);
        $order($ids['never ended'], 'renewal', '2026-10-06 12:00:00', ['gave_term' => true] + $back);
        $order($ids['taken back'], 'renewal', '2026-10-07 12:00:00', ['taken_back_at' => '2026-10-08 12:00:00'] + $back);
        $order($ids['refunded'], 'renewal', '2026-10-09 12:00:00', ['status' => 'refunded'] + $back);
        $order($ids['running'], 'renewal', '2026-10-10 12:00:00', ['reset_term' => false] + $back);
        $order($ids['undated'], 'renewal', '2026-10-10 12:00:00', ['fulfilled_at' => null, 'created_at' => null] + $back);
        $order($ids['known'], 'renewal', '2026-10-11 12:00:00', $back);
        $order($ids['counted already'], 'renewal', '2026-10-12 12:00:00', $back);
        $upgrade = require self::ROOT . '/database/upgrades/0.11.1.php';

        $upgrade($installed->getSchemaBuilder(), $installed);

        // Back since, and used by then in GB: a carried renewal's 7, extra days' (and a reset count's) none.
        self::assertSame([
            'extended' => ['2026-10-01 12:00:00', 7], 'twice' => ['2026-10-20 12:00:00', 0], 'made' => ['2026-10-03 12:00:00', 0],
            'methodless' => ['2026-10-04 12:00:00', 7], 'reset traffic' => ['2026-10-04 12:00:00', 0], 'restarted' => [null, 0], 'termless' => [null, 0],
            'never ended' => [null, 0], 'taken back' => [null, 0], 'refunded' => [null, 0], 'running' => [null, 0], 'undated' => [null, 0],
            'known' => ['2026-11-01 00:00:00', 0], 'counted already' => ['2026-10-12 12:00:00', 3],
        ], $installed->table('subscriptions')->orderBy('id')->get(['remote_name', 'counted_from', 'counted_used_bytes'])->mapWithKeys(static fn(object $service): array => [$service->remote_name => [$service->counted_from, intdiv((int) $service->counted_used_bytes, self::GB)]])->all());
        $writes = self::writes($installed);
        $upgrade($installed->getSchemaBuilder(), $installed);
        self::assertSame([], $writes->getArrayCopy(), 'run again, it writes nothing (an order with no date included)');
    }

    /**
     * 0.11.1 fills in when a service from before last changed hands, where it is still unknown: when its owner was told
     * it had come to them (the notice of its last transfer, `notifications` «service_received», kept 180 days), else when
     * another customer last made an order of it — so a handed-on service's orders from before count nothing towards a
     * prorated refund, as for one handed on since. On a database with the column already, so one known is there to keep.
     */
    public function testWhenAServiceFromBeforeLastChangedHandsIsFilledIn(): void
    {
        $installed = self::installedAt('0.11.1', 'amo_');
        $ali = $installed->table('users')->insertGetId(['telegram_id' => 1]);
        $sara = $installed->table('users')->insertGetId(['telegram_id' => 2]);
        $server = $installed->table('servers')->insertGetId(['name' => 'Berlin', 'driver' => 'fake', 'base_url' => 'https://berlin.test']);
        $plan = $installed->table('plans')->insertGetId(['name' => 'یک‌ماهه', 'price' => '120000', 'duration_hours' => 720, 'traffic_gb' => 30]);
        $service = static fn(string $name, int $owner, array $more = []): int => $installed->table('subscriptions')->insertGetId($more + ['user_id' => $owner, 'plan_id' => $plan, 'server_id' => $server, 'remote_name' => $name, 'subscription_url' => "https://berlin.test/sub/{$name}"]);
        $order = static fn(int $service, int $by, string $at, array $more = []): int => $installed->table('orders')->insertGetId($more + ['user_id' => $by, 'type' => 'purchase', 'status' => 'fulfilled', 'plan_id' => $plan, 'subscription_id' => $service, 'amount' => '120000', 'fulfilled_at' => $at, 'created_at' => $at]);
        $told = static fn(int $service, int $to, string $at, string $subject = 'subscription'): bool => $installed->table('notifications')->insert(['user_id' => $to, 'type' => 'service_received', 'text' => 'سرویسی به حساب شما منتقل شد', 'subject_type' => $subject, 'subject_id' => $service, 'created_at' => $at]);

        // Ali's, handed to Sara and back: Ali's purchase was made before it came back to him.
        $backAndForth = $service('back and forth', $ali);
        $order($backAndForth, $ali, '2026-09-01 12:00:00');
        $told($backAndForth, $sara, '2026-09-10 12:00:00');
        $told($backAndForth, $ali, '2026-09-20 12:00:00');
        // Handed to Sara after Ali renewed it: the notice, not his last order.
        $handed = $service('handed', $sara);
        $order($handed, $ali, '2026-09-01 12:00:00');
        $order($handed, $ali, '2026-09-05 12:00:00', ['type' => 'renewal']);
        $told($handed, $sara, '2026-09-10 12:00:00');
        // Sara's with no notice kept: Ali's last order of it, whatever came of it.
        $bought = $service('bought', $sara);
        $order($bought, $ali, '2026-09-02 12:00:00');
        $order($bought, $ali, '2026-09-06 12:00:00', ['type' => 'renewal', 'status' => 'cancelled', 'fulfilled_at' => null]);
        $order($bought, $sara, '2026-09-20 12:00:00', ['type' => 'renewal']);
        // A notice to someone else, or about an order of the same number: not its owner's transfer.
        $toOther = $service('told another', $ali);
        $order($toOther, $ali, '2026-09-01 12:00:00');
        $told($toOther, $sara, '2026-09-10 12:00:00');
        $aboutOrder = $service('about an order', $sara);
        $order($aboutOrder, $sara, '2026-09-01 12:00:00');
        $told($aboutOrder, $sara, '2026-09-10 12:00:00', 'order');
        // Known already, or never handed on: as it is.
        $known = $service('known', $sara, ['owner_since' => '2026-11-01 00:00:00']);
        $order($known, $ali, '2026-09-01 12:00:00');
        $own = $service('own', $ali);
        $order($own, $ali, '2026-09-01 12:00:00');

        (require self::ROOT . '/database/upgrades/0.11.1.php')($installed->getSchemaBuilder(), $installed);

        self::assertSame([
            'back and forth' => '2026-09-20 12:00:00', 'handed' => '2026-09-10 12:00:00', 'bought' => '2026-09-06 12:00:00', 'told another' => null,
            'about an order' => null, 'known' => '2026-11-01 00:00:00', 'own' => null,
        ], $installed->table('subscriptions')->orderBy('id')->pluck('owner_since', 'remote_name')->all());
    }

    /** @return iterable<string, array{string}> Every version with an upgrade */
    public static function shipped(): iterable
    {
        foreach (Files::in(self::ROOT . '/database/upgrades', '.php') as $file) {
            yield basename($file, '.php') => [basename($file, '.php')];
        }
    }

    /**
     * An upgrade run again on a shop long past it (a lock without its version, a restore, an update finished from its last
     * step) leaves every row as the shop has it: what its owner set otherwise since, and what the shop wrote since. On
     * prefixed tables.
     */
    #[DataProvider('shipped')]
    public function testAnUpgradeRunAgainOnAShopLongPastItChangesNoRow(string $version): void
    {
        $shop = self::livedShop();
        $before = self::rows($shop);

        (require self::ROOT . "/database/upgrades/{$version}.php")($shop->getSchemaBuilder(), $shop);

        self::assertSame($before, self::rows($shop));
        self::assertSame(self::shape(self::freshInstall('amo_')), self::shape($shop));
    }

    /** @return iterable<string, array{string, string, \Closure(Connection): void}> The version, the one before it, and the rows it works on */
    public static function guarded(): iterable
    {
        yield '0.2.0' => ['0.2.0', Installation::FIRST_RELEASE, static function (Connection $db): void {
            $db->table('settings')->insert(['bot_id' => 1, 'key' => 'referral.rate', 'value' => '15']);
            $db->table('plans')->insert(['name' => 'یک‌ماهه', 'price' => '120000', 'duration_days' => 30]);
        }];
        yield '0.4.0' => ['0.4.0', '0.3.0', static function (Connection $db): void {
            $db->table('cashback_rules')->insert(['percent' => 5, 'order_types' => json_encode(['purchase', 'renewal', 'extra_traffic', 'extra_time'])]);
        }];
        yield '0.5.0' => ['0.5.0', '0.4.0', static function (Connection $db): void {
            $user = $db->table('users')->insertGetId(['telegram_id' => 1]);
            foreach (['6037997700001119', '5892101012345670'] as $number) {
                $method = $db->table('payment_methods')->insertGetId(['driver' => 'manual', 'label' => 'کارت', 'config' => json_encode(['card_number' => $number, 'card_holder' => 'Sara'])]);
                $order = $db->table('orders')->insertGetId(['user_id' => $user, 'type' => 'topup', 'amount' => '100000']);
                $db->table('payments')->insert(['order_id' => $order, 'payment_method_id' => $method, 'amount' => '100000']);
            }
        }];
        yield '0.13.0' => ['0.13.0', '0.12.1', static fn(Connection $db) => self::purchasesAndGrants($db, 4)];
    }

    /**
     * An upgrade left for another request wherever it says it may be, over and over: each request goes on from what the
     * last one kept, so they come to an end, and to the database one run leaves — on a shop with more purchases than a
     * batch, and two grants under way.
     */
    public function testAnUpgradeLeftAtEachOfItsRestsIsFinishedByTheNextRuns(): void
    {
        $shop = static function (): Connection {
            $db = self::installedAt('0.12.1', 'amo_');
            self::purchasesAndGrants($db, 1_100);

            return $db;
        };
        $whole = $shop();
        self::upgradeToCode($whole, from: '0.12.1');

        $left = $shop();
        $upgrades = new Upgrades($left);
        $far = [];
        $placed = [];
        for ($runs = 1; ; $runs++) {
            self::assertLessThan(400, $runs, 'each run goes on from the last one');
            $done = $upgrades->run(self::ROOT . '/database/upgrades', '0.12.1', '0.13.0', static function (): void {}, enough: static function (?int $percent) use (&$far): bool {
                $far[] = $percent;

                return true;
            });
            if ($left->getSchemaBuilder()->hasColumn('orders', 'paid_turn')) {
                $placed[] = $left->table('orders')->whereNotNull('paid_turn')->count();
                self::assertSame(0, $left->table('users')->join('orders', 'orders.user_id', '=', 'users.id')->whereRaw('coalesce(amo_users.last_paid_turn, 0) < amo_orders.paid_turn')->count(), 'a batch and its customers together');
            }
            if ($done) {
                break;
            }
        }

        self::assertCount($runs - 1, $far, 'one piece of work a run');
        // The releases since 0.13.0 too, for the whole database.
        self::upgradeToCode($left, from: '0.13.0');
        self::assertSame([45, 90, 100], array_values(array_filter($far, is_int(...))));
        self::assertSame([0, 499, 998, 1_100], array_values(array_unique($placed)), 'a batch a run, the unpaid one among each');
        self::assertSame(self::rows($whole), self::rows($left));
        self::assertSame(self::shape(self::freshInstall('amo_')), self::shape($left));
    }

    /**
     * A shop 0.12.1's installer was cut short in — a table without its keys, taken for whole — gets them back, on prefixed
     * tables. One its rows break is left out with how many stand in its way, never the run stopped: a request booked twice
     * since, a line of a customer who is gone. It is written down once, however often the upgrade runs, until it is there.
     */
    public function testTheKeysAnInstallationCutShortLeftOutAreGivenBack(): void
    {
        $fresh = self::shape(self::freshInstall('amo_'));
        $cut = static function (): Connection {
            $db = self::installedAt('0.12.1', 'amo_');
            $db->getSchemaBuilder()->table('wallet_transactions', static function (Blueprint $table): void {
                $table->dropForeign(['user_id']);
                $table->dropIndex('wallet_transactions_balance_index');
                $table->dropUnique(['user_id', 'request_key']);
            });
            $user = $db->table('users')->insertGetId(['telegram_id' => 1]);
            foreach (['a', 'b', null, null] as $key) {
                $db->table('wallet_transactions')->insert(['user_id' => $user, 'type' => 'credit', 'amount' => '1000', 'balance_after' => '1000', 'request_key' => $key]);
            }

            return $db;
        };
        $mark = static fn(Connection $db): mixed => json_decode((string) $db->table('settings')->where('key', MissingKeys::MARK)->value('value'), true);

        $clean = $cut();
        self::assertNotSame($fresh['wallet_transactions'], self::shape($clean)['wallet_transactions'], 'they are missing before');
        self::upgradeToCode($clean, from: '0.12.1');
        self::assertSame([$fresh, null], [self::shape($clean), $mark($clean)]);

        $broken = $cut();
        $user = $broken->table('users')->value('id');
        $broken->table('wallet_transactions')->insert([
            ['user_id' => $user, 'type' => 'credit', 'amount' => '1000', 'balance_after' => '2000', 'request_key' => 'a'],
            ['user_id' => 999, 'type' => 'credit', 'amount' => '1000', 'balance_after' => '1000', 'request_key' => 'a'],
        ]);
        self::upgradeToCode($broken, from: '0.12.1');
        $missing = [
            ['table' => 'wallet_transactions', 'kind' => 'foreign', 'columns' => ['user_id'], 'rows' => 1],
            ['table' => 'wallet_transactions', 'kind' => 'unique', 'columns' => ['user_id', 'request_key'], 'rows' => 2],
        ];
        self::assertSame(['keys' => $missing, 'told' => false], $mark($broken));
        self::assertTrue($broken->getSchemaBuilder()->hasIndex('wallet_transactions', ['user_id', 'id', 'balance_after']), 'what its rows do not break is there');
        self::assertFalse($broken->getSchemaBuilder()->hasColumn('loyalty_tiers', 'sort'), 'the upgrade went on to its end');

        // Told, and run again: told already.
        $broken->table('settings')->where('key', MissingKeys::MARK)->update(['value' => json_encode(['told' => true, 'keys' => $missing])]);
        $before = self::rows($broken);
        self::upgradeToCode($broken, from: '0.12.1');
        self::assertSame($before, self::rows($broken));

        $broken->table('wallet_transactions')->where('user_id', 999)->orWhere('balance_after', '2000')->delete();
        self::upgradeToCode($broken, from: '0.12.1');
        self::assertSame([$fresh, null], [self::shape($broken), $mark($broken)]);
    }

    /** A run never told to stop gives an upgrade nothing to call, as 0.12.1's updater gives none; between two upgrades one may be left too. */
    public function testARunIsLeftBetweenTwoUpgradesWithTheFirstRecorded(): void
    {
        $this->upgrade('0.2.0');
        $this->upgrade('0.3.0');
        file_put_contents($this->folder . '/0.4.0.php', '<?php return static function ($schema, $db, ?Closure $rest = null): void { $db->table("upgrades_ran")->insert(["version" => $rest === null ? "whole" : "0.4.0"]); };');
        $at = '0.1.0';
        $upgrades = new Upgrades($this->db);
        $ran = static function (string $version) use (&$at): void {
            $at = $version;
        };

        self::assertFalse($upgrades->run($this->folder, $at, '0.3.0', $ran, enough: static fn(): bool => true));
        self::assertSame('0.2.0', $at);
        self::assertTrue($upgrades->run($this->folder, $at, '0.3.0', $ran, enough: static fn(): bool => true), 'nothing is left after the last');
        self::assertTrue($upgrades->run($this->folder, $at, '0.4.0', $ran));
        self::assertSame(['0.2.0', '0.3.0', 'whole'], $this->db->table('upgrades_ran')->pluck('version')->all());
    }

    /**
     * What tells a guarded step that the database is from before it is there until the step is done: stopped before any
     * column it adds or row it writes, and run again, an upgrade ends as one never stopped.
     *
     * @param \Closure(Connection): void $fill
     */
    #[DataProvider('guarded')]
    public function testAGuardedStepIsNotLostWhenTheRunStopsBeforeIt(string $version, string $before, \Closure $fill): void
    {
        $template = $this->scratchDir() . '/before.sqlite';
        touch($template);
        $db = self::file($template);
        (new Schema($db, new SqliteDriver(self::ROOT), require self::ROOT . '/tests/Fixtures/schema-0.1.0.php'))->create();
        (new Upgrades($db))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, $before, static function (): void {});
        $fill($db);
        $db->disconnect();
        $upgrade = require self::ROOT . "/database/upgrades/{$version}.php";

        // Runs it on a copy, stopped before the write `$stop` (0: never) and then run again: the rows it leaves, and how many
        // writes the first run came to. A table SQLite copies to change it is no step of the upgrade's.
        $play = static function (int $stop) use ($template, $upgrade): array {
            $db = self::copy($template);
            try {
                $writes = 0;
                $db->beforeExecuting(static function (string $query) use (&$writes, &$stop): void {
                    if (preg_match('/^\s*(?:insert|update|delete|alter table \S+ add column)\b/i', $query) === 1 && !str_contains($query, '__temp__') && ++$writes === $stop) {
                        throw new \RuntimeException('stopped');
                    }
                });
                try {
                    $upgrade($db->getSchemaBuilder(), $db);
                    self::assertSame(0, $stop, 'it was not stopped');
                } catch (\RuntimeException $e) {
                    self::assertSame('stopped', $e->getMessage());
                    $stop = 0;
                    $upgrade($db->getSchemaBuilder(), $db);
                }

                return [self::rows($db), $writes];
            } finally {
                $db->disconnect();
            }
        };

        [$whole, $total] = $play(0);
        self::assertGreaterThan(5, $total);
        for ($stop = 1; $stop <= $total; $stop++) {
            self::assertSame($whole, $play($stop)[0], "stopped before write {$stop}");
        }
    }

    /**
     * One shop's backup made before 0.11.1 restored runs that upgrade on every shop's rows: what a count used before is
     * worked out for the shop the file put back alone — after a run that stopped before it too —, and a service of
     * another shop whose limit its support lowered since has used no more for it.
     */
    public function testAnOldBackupsUpgradeSeedsTheRestoredShopsServicesAlone(): void
    {
        $db = self::livedShop();
        $restored = $db->table('bots')->insertGetId(['title' => 'restored']);
        $user = $db->table('users')->insertGetId(['bot_id' => $restored, 'telegram_id' => 9]);
        $plan = $db->table('plans')->insertGetId(['bot_id' => $restored, 'name' => 'یک‌ماهه', 'price' => '120000', 'duration_hours' => 720, 'traffic_gb' => 30, 'updated_at' => '2026-09-01 12:00:00']);
        $service = $db->table('subscriptions')->insertGetId(['bot_id' => $restored, 'user_id' => $user, 'plan_id' => $plan, 'server_id' => $db->table('servers')->min('id'), 'remote_name' => 'moved', 'traffic_limit_bytes' => 10 * self::GB]);
        $db->table('orders')->insert(['bot_id' => $restored, 'user_id' => $user, 'type' => 'purchase', 'status' => 'fulfilled', 'plan_id' => $plan, 'subscription_id' => $service, 'amount' => '120000', 'fulfilled_at' => '2026-10-01 12:00:00']);
        $upgrade = require self::ROOT . '/database/upgrades/0.11.1.php';
        $seeded = 0;
        $db->beforeExecuting(static function (string $query) use (&$seeded): void {
            if (preg_match('/^\s*update .*"prior_used_bytes" = case/i', $query) === 1 && ++$seeded === 1) {
                throw new \RuntimeException('stopped');
            }
        });

        try {
            $upgrade($db->getSchemaBuilder(), $db);
            self::fail('It seeds nothing.');
        } catch (\RuntimeException $e) {
            self::assertSame('stopped', $e->getMessage());
        }
        $upgrade($db->getSchemaBuilder(), $db);

        self::assertSame(['lowered' => 0, 'termless' => 0, 'moved' => 20], self::priorUsed($db));
        self::assertSame(0, $db->table('settings')->where('key', 'like', 'upgrade.%')->count(), 'no mark is left');
    }

    /** The same steps on a database whose tables have a prefix (DB_PREFIX): the prefixed tables get them. */
    public function testTheMethodRulesAndTheRefundMarkGoOnPrefixedTables(): void
    {
        $installed = self::installedAt('0.11.1', 'amo_');
        $schema = $installed->getSchemaBuilder();

        self::assertTrue($schema->hasColumn('payment_methods', 'min_account_days'));
        self::assertTrue($schema->hasColumn('orders', 'refunded_amount'));
        self::assertTrue($schema->hasIndex('payment_method_users', ['payment_method_id', 'user_id'], 'unique'));
        self::assertSame(0, (int) $installed->selectOne('select count(*) as n from "amo_payment_method_users"')->n, 'the prefixed table');
        self::assertIsArray($installed->select('select "min_account_days" from "amo_payment_methods"'), 'the prefixed column');
        self::assertIsArray($installed->select('select "refunded_amount" from "amo_orders"'), 'the prefixed column');
        self::assertIsArray($installed->select('select "delivered_bytes", "delivered_hours", "used_before_bytes" from "amo_orders"'), 'the prefixed columns');
        self::assertIsArray($installed->select('select "prior_used_bytes", "owner_since", "counted_from", "counted_used_bytes" from "amo_subscriptions"'), 'the prefixed columns');
    }

    public function testTheUpgradesBetweenTwoVersionsRunInVersionOrder(): void
    {
        foreach (['0.1.0', '0.2.0', '0.3.0', '0.10.0', '0.11.0'] as $version) {
            $this->upgrade($version);
        }

        $ran = [];
        (new Upgrades($this->db))->run($this->folder, '0.1.0', '0.10.0', static function (string $version) use (&$ran): void {
            $ran[] = $version;
        });

        self::assertSame(['0.2.0', '0.3.0', '0.10.0'], $ran, 'newer than the database, not newer than the code — 0.10.0 after 0.3.0, by version');
        self::assertSame($ran, $this->db->table('upgrades_ran')->pluck('version')->all(), 'each ran, in that order');
        self::assertSame(['0.2.0', '0.3.0', '0.10.0'], array_keys((new Upgrades($this->db))->pending($this->folder, '0.1.0', '0.10.0')));
        self::assertSame([], (new Upgrades($this->db))->pending($this->folder, '0.11.0', '0.11.0'), 'a database at the code\'s version has none to run');
    }

    /** Found nowhere, an upgrade would be passed over and the database still recorded at the code's version. */
    public function testTheUpgradesRunInAFolderWhosePathReadsAsAPattern(): void
    {
        $this->folder .= '/a[1]';
        mkdir($this->folder);
        $this->upgrade('0.2.0');

        (new Upgrades($this->db))->run($this->folder, '0.1.0', '0.2.0', static function (): void {});

        self::assertSame(['0.2.0'], $this->db->table('upgrades_ran')->pluck('version')->all());
    }

    public function testAnUpgradeThatFailsIsNamedAndTheOnesBeforeItStand(): void
    {
        $this->upgrade('0.2.0');
        file_put_contents($this->folder . '/0.3.0.php', '<?php return static function (): void { throw new RuntimeException("no room for the new column"); };');
        $this->upgrade('0.4.0');
        $ran = [];

        try {
            (new Upgrades($this->db))->run($this->folder, '0.1.0', '0.4.0', static function (string $version) use (&$ran): void {
                $ran[] = $version;
            });
            self::fail('The upgrade to 0.3.0 failed.');
        } catch (UpgradeFailedException $e) {
            self::assertSame('0.3.0', $e->version);
            self::assertSame('no room for the new column', $e->getPrevious()?->getMessage());
        }

        self::assertSame(['0.2.0'], $ran, 'where the database is: the next try starts at 0.3.0');
        self::assertSame(['0.2.0'], $this->db->table('upgrades_ran')->pluck('version')->all(), '0.4.0 waits for it');
    }

    public function testAFileNamedByNoVersionStopsIt(): void
    {
        file_put_contents($this->folder . '/add-a-column.php', '<?php return null;');

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('add-a-column.php');
        (new Upgrades($this->db))->pending($this->folder, '0.1.0', '0.2.0');
    }

    public function testAnUpgradeThatReturnsNoClosureFails(): void
    {
        file_put_contents($this->folder . '/0.2.0.php', '<?php return 42;');

        $this->expectException(UpgradeFailedException::class);
        (new Upgrades($this->db))->run($this->folder, '0.1.0', '0.2.0', static function (): void {});
    }

    private static function connection(): Connection
    {
        $db = (new ConnectionFactory(new Container()))->make((new SqliteDriver(self::ROOT))->connection(['DB_DATABASE' => SqliteDriver::MEMORY]));
        $db->setSchemaGrammar(new MySqlTypesGrammar($db));

        return $db;
    }

    /** A database as the first release installed it (tests/Fixtures/schema-0.1.0.php, kept as it shipped). */
    private static function firstRelease(string $prefix = ''): Connection
    {
        $db = self::connection();
        $db->setTablePrefix($prefix);
        (new Schema($db, new SqliteDriver(self::ROOT), require self::ROOT . '/tests/Fixtures/schema-0.1.0.php'))->create();

        return $db;
    }

    private static function freshInstall(string $prefix = ''): Connection
    {
        $db = self::connection();
        $db->setTablePrefix($prefix);
        (new Schema($db, new SqliteDriver(self::ROOT), require self::ROOT . '/database/schema.php'))->create();

        return $db;
    }

    /**
     * A shop's «آموزش» as the database holds it: each device in order with its guides in order, every column a shop
     * reads, the links decoded.
     *
     * @return list<array<string, mixed>>
     */
    private static function tutorials(Connection $db, int $bot): array
    {
        $platforms = [];
        foreach ($db->table('tutorial_platforms')->where('bot_id', $bot)->orderBy('sort')->orderBy('id')->get() as $platform) {
            $guides = [];
            foreach ($db->table('tutorial_guides')->where('platform_id', $platform->id)->orderBy('sort')->orderBy('id')->get() as $guide) {
                self::assertSame($bot, (int) $guide->bot_id);
                $guides[] = [
                    'title' => $guide->title, 'emoji_id' => $guide->emoji_id, 'body' => $guide->body,
                    'links' => $guide->links === null ? null : json_decode($guide->links, true), 'import_url' => $guide->import_url,
                    'featured' => (bool) $guide->featured, 'is_active' => (bool) $guide->is_active, 'sort' => (int) $guide->sort,
                ];
            }
            $platforms[] = [
                'name' => $platform->name, 'emoji_id' => $platform->emoji_id, 'kind' => $platform->kind, 'note' => $platform->note,
                'is_active' => (bool) $platform->is_active, 'sort' => (int) $platform->sort, 'guides' => $guides,
            ];
        }

        return $platforms;
    }

    /**
     * Tutorials\Support\Defaults as tutorials() reads a shop that has them: switched on, in their order.
     *
     * @return list<array<string, mixed>>
     */
    private static function defaultTutorials(): array
    {
        $platforms = [];
        foreach (Defaults::platforms() as $position => $platform) {
            $guides = [];
            foreach ($platform['guides'] as $place => $guide) {
                $guides[] = [
                    'title' => $guide['title'], 'emoji_id' => null, 'body' => $guide['body'], 'links' => $guide['links'], 'import_url' => $guide['import_url'],
                    'featured' => $guide['featured'], 'is_active' => true, 'sort' => $place + 1,
                ];
            }
            $platforms[] = ['name' => $platform['name'], 'emoji_id' => null, 'kind' => $platform['kind']->value, 'note' => null, 'is_active' => true, 'sort' => $position + 1, 'guides' => $guides];
        }

        return $platforms;
    }

    /** @param ?\Closure(string): void $ran */
    private static function upgradeToCode(Connection $db, ?\Closure $ran = null, string $from = Installation::FIRST_RELEASE): void
    {
        (new Upgrades($db))->run(self::ROOT . '/database/upgrades', $from, Application::VERSION, $ran ?? static function (): void {});
    }

    /**
     * Every table with its columns (name, type as MySQL has it, null or not, default, generated), its indexes (name,
     * columns, unique, primary) and its foreign keys (columns, the table and columns they point at, on update and on
     * delete), each sorted: what two databases must share to be the same. `$only`: those tables in full, every other one
     * by its name alone.
     *
     * @param list<string>|null $only
     * @return array<string, array{columns?: list<list<mixed>>, indexes?: list<list<mixed>>, foreign?: list<list<mixed>>}>
     */
    private static function shape(Connection $db, ?array $only = null): array
    {
        $schema = $db->getSchemaBuilder();
        $shape = [];
        foreach ($schema->getTableListing(schemaQualified: false) as $listed) {
            // The listing names the tables with their prefix (DB_PREFIX); the rest takes them without.
            $table = substr($listed, strlen($db->getTablePrefix()));
            if ($only !== null && !in_array($table, $only, true)) {
                $shape[$table] = [];

                continue;
            }
            $columns = array_map(static fn(array $column): array => [$column['name'], $column['type'], $column['nullable'], $column['default'], $column['generation']], $schema->getColumns($table));
            $indexes = array_map(static fn(array $index): array => [$index['name'], $index['columns'], $index['unique'], $index['primary']], $schema->getIndexes($table));
            $foreign = array_map(static fn(array $key): array => [$key['columns'], $key['foreign_table'], $key['foreign_columns'], $key['on_update'], $key['on_delete']], $schema->getForeignKeys($table));
            sort($columns);
            sort($indexes);
            sort($foreign);
            $shape[$table] = ['columns' => $columns, 'indexes' => $indexes, 'foreign' => $foreign];
        }
        ksort($shape);

        return $shape;
    }

    /**
     * Every table's columns in the order they stand in on MySQL.
     *
     * @return array<string, list<string>>
     */
    private static function order(Connection $db): array
    {
        $grammar = $db->getSchemaGrammar();
        self::assertInstanceOf(MySqlTypesGrammar::class, $grammar);
        $order = [];
        foreach ($db->getSchemaBuilder()->getTableListing(schemaQualified: false) as $table) {
            $order[$table] = $grammar->order($table);
        }
        ksort($order);

        return $order;
    }

    /** A database upgraded from the first release to `$version`, its tables behind `$prefix` as DB_PREFIX puts them. */
    private static function installedAt(string $version, string $prefix = ''): Connection
    {
        $db = self::firstRelease($prefix);
        (new Upgrades($db))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, $version, static function (): void {});

        return $db;
    }

    /**
     * The table as MySQL's first statement leaves it: its columns and its primary key, no other index and no foreign key.
     *
     * @param \Closure(Blueprint): void $define
     */
    private static function makeColumnsAlone(Connection $db, string $table, \Closure $define): void
    {
        $blueprint = new class ($db, $table, $define) extends Blueprint {
            public function alone(): void
            {
                $this->commands = array_values(array_filter($this->commands, static fn(Fluent $command): bool => $command->get('name') === 'primary'));
                $this->create();
                $this->build();
            }
        };
        $blueprint->alone();
    }

    /** A connection to the SQLite file `$path`, its tables prefixed as DB_PREFIX does — no waiting on the disk: a test's copy. */
    private static function file(string $path): Connection
    {
        $db = (new ConnectionFactory(new Container()))->make(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true, 'journal_mode' => 'memory', 'synchronous' => 'off']);
        $db->setSchemaGrammar(new MySqlTypesGrammar($db));
        $db->setTablePrefix('amo_');

        return $db;
    }

    /** A connection to a fresh copy of the SQLite file `$template`, made beside it where the last copy was. */
    private static function copy(string $template): Connection
    {
        $path = dirname($template) . '/copy.sqlite';
        self::assertTrue(copy($template, $path));

        return self::file($path);
    }

    /**
     * The statements that write — insert, update, delete, alter, create, drop — `$db` runs from now on.
     *
     * @return \ArrayObject<int, string>
     */
    private static function writes(Connection $db): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $writes */
        $writes = new \ArrayObject();
        $db->beforeExecuting(static function (string $query) use ($writes): void {
            if (preg_match('/^\s*(?:insert|update|delete|alter|create|drop)\b/i', $query) === 1) {
                $writes->append($query);
            }
        });

        return $writes;
    }

    /**
     * A database of 0.11.0 with what 0.11.1 fills in: three shops (the main one, an agent's, another), and services moved,
     * built by their customer, brought back after their time ran out, handed on, and bought by another customer.
     */
    private static function pastSales(Connection $db): void
    {
        $agent = $db->table('bots')->insertGetId(['title' => 'agent']);
        $db->table('bots')->insert(['title' => 'another']);
        $ali = $db->table('users')->insertGetId(['telegram_id' => 1]);
        $sara = $db->table('users')->insertGetId(['telegram_id' => 2]);
        $reza = $db->table('users')->insertGetId(['telegram_id' => 3, 'bot_id' => $agent]);
        $server = $db->table('servers')->insertGetId(['name' => 'Berlin', 'driver' => 'fake', 'base_url' => 'https://berlin.test']);
        $plan = $db->table('plans')->insertGetId(['name' => 'یک‌ماهه', 'price' => '120000', 'duration_hours' => 720, 'traffic_gb' => 30, 'updated_at' => '2026-09-01 00:00:00']);
        $service = static fn(string $name, int $owner, int $gb, int $bot = 1): int => $db->table('subscriptions')->insertGetId(['bot_id' => $bot, 'user_id' => $owner, 'plan_id' => $plan, 'server_id' => $server, 'remote_name' => $name, 'subscription_url' => "https://berlin.test/sub/{$name}", 'traffic_limit_bytes' => $gb * self::GB]);
        $order = static fn(int $service, int $by, string $type, string $at, array $more = []): bool => $db->table('orders')->insert($more + ['user_id' => $by, 'type' => $type, 'status' => 'fulfilled', 'plan_id' => $plan, 'subscription_id' => $service, 'amount' => '120000', 'fulfilled_at' => $at, 'created_at' => $at]);

        $order($service('moved', $ali, 10), $ali, 'purchase', '2026-09-01 12:00:00');
        $order($service('built', $ali, 20), $ali, 'purchase', '2026-09-01 12:00:00', ['plan_id' => null, 'traffic_bytes' => 50 * self::GB, 'days' => 30]);
        // Brought back by an extend renewal that carried the 20 GB left on: 10 GB used before (S9).
        $revived = $service('revived', $ali, 50);
        $order($revived, $ali, 'purchase', '2026-09-01 12:00:00');
        $order($revived, $ali, 'renewal', '2026-10-10 12:00:00', ['renewal_method' => 'extend', 'reset_term' => true, 'given_bytes' => 30 * self::GB, 'given_hours' => 720]);
        $handed = $service('handed', $sara, 30);
        $order($handed, $ali, 'purchase', '2026-09-01 12:00:00');
        $db->table('notifications')->insert(['user_id' => $sara, 'type' => 'service_received', 'text' => 'سرویسی به حساب شما منتقل شد', 'subject_type' => 'subscription', 'subject_id' => $handed, 'created_at' => '2026-10-05 12:00:00']);
        $order($service('bought', $sara, 30), $ali, 'purchase', '2026-10-02 12:00:00');
        $order($service('agents', $reza, 5, $agent), $reza, 'purchase', '2026-09-01 12:00:00', ['bot_id' => $agent]);
    }

    /**
     * A shop at the code's version that has lived with it, on prefixed tables: an owner's settings that an upgrade once
     * wrote otherwise, and rows the shop wrote since that an upgrade's step would take for ones from before it.
     */
    private static function livedShop(): Connection
    {
        $db = self::freshInstall('amo_');
        $encode = static fn(mixed $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        // A commission on purchases alone was chosen (renewals at the default); the card's amount in Toman again.
        $db->table('settings')->insert([
            ['bot_id' => 1, 'key' => 'referral.rate', 'value' => '15'],
            ['bot_id' => 1, 'key' => 'bot.text.card_instructions', 'value' => $encode('<code>%amount_digits%</code> تومان')],
            ['bot_id' => 1, 'key' => 'telegram.webhook_url', 'value' => $encode('https://shop.example/webhooks/telegram/***')],
            ['bot_id' => 1, 'key' => 'panel.favorites', 'value' => $encode(['setting:/loyalty/lottery#lottery_time'])],
        ]);
        // Cashback on everything but extra devices.
        $db->table('cashback_rules')->insert(['percent' => 5, 'order_types' => $encode(['purchase', 'renewal', 'extra_traffic', 'extra_time'])]);

        $agent = $db->table('bots')->insertGetId(['title' => 'emptied its tutorials']);
        $db->table('payment_methods')->insert(['bot_id' => $agent, 'driver' => 'outside', 'label' => 'خارج از فروشگاه', 'config' => '[]']);
        $user = $db->table('users')->insertGetId(['telegram_id' => 1, 'last_paid_turn' => 1_790_000_000_000_001]);
        $server = static fn(string $name): int => $db->table('servers')->insertGetId(['name' => $name, 'driver' => 'fake', 'base_url' => "https://{$name}.test", 'last_error' => 'پنل پاسخ نداد.', 'last_checked_at' => '2026-12-20 12:00:00']);
        [$berlin, $paris] = [$server('berlin'), $server('paris')];
        $db->table('migration_leftovers')->insert(['server_id' => $berlin, 'remote_name' => 'ali_1', 'last_error' => 'پنل پاسخ نداد.']);

        // A limit support lowered by hand; and a renewal onto a package with no term that a refund handed its days on to.
        $plan = $db->table('plans')->insertGetId(['name' => 'یک‌ماهه', 'price' => '120000', 'duration_hours' => 720, 'traffic_gb' => 30, 'updated_at' => '2026-09-01 12:00:00']);
        $service = static fn(string $name, int $gb): int => $db->table('subscriptions')->insertGetId(['user_id' => $user, 'plan_id' => $plan, 'server_id' => $berlin, 'remote_name' => $name, 'status' => 'active', 'traffic_limit_bytes' => $gb * self::GB]);
        $order = static fn(array $more): int => $db->table('orders')->insertGetId($more + ['user_id' => $user, 'type' => 'purchase', 'status' => 'fulfilled', 'plan_id' => $plan, 'amount' => '120000', 'fulfilled_at' => '2026-12-18 12:00:00', 'created_at' => '2026-12-18 12:00:00']);
        $lowered = $service('lowered', 10);
        $bought = $order(['subscription_id' => $lowered, 'delivered_bytes' => 30 * self::GB, 'delivered_hours' => 720, 'paid_turn' => 1_790_000_000_000_001]);
        $order(['subscription_id' => $service('termless', 30), 'type' => 'renewal', 'renewal_method' => 'extend', 'reset_term' => true, 'given_hours' => 720, 'given_bytes' => 30 * self::GB, 'delivered_bytes' => 30 * self::GB, 'delivered_hours' => 0]);
        // Paid once it was cancelled, so into the wallet: no purchase, and no place among them.
        $late = $order(['status' => 'cancelled', 'fulfilled_at' => null]);

        // A card-to-card payment asked while no card could be shown.
        $method = $db->table('payment_methods')->insertGetId(['driver' => 'manual', 'label' => 'کارت', 'config' => '{"instructions":"رسید را بفرستید."}']);
        $db->table('payment_cards')->insert(['payment_method_id' => $method, 'number' => '6037997700001119', 'holder' => 'Sara']);
        foreach ([$bought, $late] as $paid) {
            $db->table('payments')->insert(['order_id' => $paid, 'payment_method_id' => $method, 'status' => 'paid', 'amount' => '120000', 'paid_at' => '2026-12-19 12:00:00']);
        }

        // Lines of a wallet alike in all but what tells them apart: without a key, and one key from two customers.
        $other = $db->table('users')->insertGetId(['telegram_id' => 2]);
        foreach ([[$user, null], [$user, null], [$user, 'one-press'], [$other, 'one-press']] as [$of, $key]) {
            $db->table('wallet_transactions')->insert(['user_id' => $of, 'type' => 'credit', 'amount' => '1000', 'balance_after' => '1000', 'request_key' => $key]);
        }

        // A grant under way: a part with a service to come, and one whose only service moved as it was issued.
        $grant = $db->table('grants')->insertGetId(['days' => 5, 'audience' => 'all', 'upto_subscription_id' => 99]);
        $part = $db->table('grant_parts')->insertGetId(['grant_id' => $grant, 'server_id' => $berlin, 'status' => 'running', 'total' => 1]);
        $db->table('grant_parts')->insert(['grant_id' => $grant, 'server_id' => $paris, 'status' => 'running', 'total' => 0]);
        $db->table('grant_shares')->insert(['grant_id' => $grant, 'grant_part_id' => $part, 'subscription_id' => $lowered]);

        return $db;
    }

    /**
     * What 0.13.0 fills in from: `$purchases` paid by three customers against the order of their ids, one not paid; and two
     * grants under way on three servers, their parts' cursors between their services but one's, which is over.
     */
    private static function purchasesAndGrants(Connection $db, int $purchases): void
    {
        $method = $db->table('payment_methods')->insertGetId(['driver' => 'card', 'label' => 'کارت', 'config' => '']);
        $users = array_map(static fn(int $telegram): int => $db->table('users')->insertGetId(['telegram_id' => $telegram]), [1, 2, 3]);
        $db->table('orders')->insert(['user_id' => $users[0], 'type' => 'purchase', 'status' => 'pending', 'amount' => '120000']);
        $first = (int) $db->table('orders')->max('id') + 1;
        $orders = $payments = [];
        for ($i = 0; $i < $purchases; $i++) {
            $orders[] = ['id' => $first + $i, 'user_id' => $users[$i % 3], 'type' => 'purchase', 'status' => 'fulfilled', 'amount' => '120000'];
            $payments[] = ['order_id' => $first + $i, 'payment_method_id' => $method, 'status' => 'paid', 'amount' => '120000', 'paid_at' => gmdate('Y-m-d H:i:s', 1_790_000_000 - $i)];
        }
        foreach (array_chunk($orders, 100) as $at => $rows) {
            $db->table('orders')->insert($rows);
            $db->table('payments')->insert(array_chunk($payments, 100)[$at]);
        }

        // The server of each grant's part, its status, and the place of the last service it came to.
        $parts = [['berlin', 0, 'done', 8], ['paris', 0, 'running', 4], ['rome', 1, 'running', 5]];
        $servers = array_map(static fn(array $part): int => $db->table('servers')->insertGetId(['name' => $part[0], 'driver' => 'fake', 'base_url' => "https://{$part[0]}.test"]), $parts);
        $services = [];
        for ($i = 0; $i < 9; $i++) {
            $services[] = $db->table('subscriptions')->insertGetId(['user_id' => $users[$i % 3], 'server_id' => $servers[$i % 3], 'remote_name' => "s_{$i}", 'status' => 'active']);
        }
        $grants = array_map(static fn(int $days): int => $db->table('grants')->insertGetId(['days' => $days, 'audience' => 'all', 'upto_subscription_id' => max($services)]), [5, 7]);
        foreach ($parts as $at => [, $grant, $status, $came]) {
            $db->table('grant_parts')->insert(['grant_id' => $grants[$grant], 'server_id' => $servers[$at], 'status' => $status, 'last_subscription_id' => $services[$came], 'total' => 3]);
        }
    }

    /**
     * Every row of every table, as the database holds it, but the moments an upgrade stamps what it writes with: of a
     * service reached and a work ended, that it was.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private static function rows(Connection $db): array
    {
        $row = static fn(object $row): array => array_replace($row = array_diff_key((array) $row, ['created_at' => true, 'updated_at' => true]), array_map(static fn(mixed $at): bool => $at !== null, array_intersect_key($row, ['reached_at' => true, 'finished_at' => true])));
        $rows = [];
        foreach ($db->getSchemaBuilder()->getTableListing(schemaQualified: false) as $listed) {
            $table = substr($listed, strlen($db->getTablePrefix()));
            $rows[$table] = array_values($db->table($table)->get()->map($row)->all());
        }

        return $rows;
    }

    /**
     * What 0.11.1 leaves in the rows it fills: each shop's «آموزش» and the guides in all, what each order delivered, each
     * service's traffic used before, owner since, back since and used by then (by its client's name), and the mark.
     *
     * @return array<string, mixed>
     */
    private static function upgradedRows(Connection $db): array
    {
        $tutorials = [];
        foreach ($db->table('bots')->orderBy('id')->pluck('id') as $bot) {
            $tutorials[(int) $bot] = self::tutorials($db, (int) $bot);
        }
        $int = static fn(mixed $value): ?int => $value === null ? null : (int) $value;

        return [
            'tutorials' => $tutorials,
            'guides' => $db->table('tutorial_guides')->count(),
            'orders' => $db->table('orders')->orderBy('id')->get(['id', 'delivered_bytes', 'delivered_hours'])->mapWithKeys(static fn(object $order): array => [(int) $order->id => [$int($order->delivered_bytes), $int($order->delivered_hours)]])->all(),
            'services' => $db->table('subscriptions')->orderBy('id')->get(['remote_name', 'prior_used_bytes', 'owner_since', 'counted_from', 'counted_used_bytes'])->mapWithKeys(static fn(object $service): array => [$service->remote_name => [(int) $service->prior_used_bytes, $service->owner_since, $service->counted_from, (int) $service->counted_used_bytes]])->all(),
            'mark' => $db->table('settings')->where('key', self::MARK)->count(),
        ];
    }

    /**
     * What 0.11.1's first build wrote for an order, an order at a time — kept here to hold the statements that replaced its
     * loop to the same answers: the order's `delivered_bytes` and `delivered_hours` after it.
     *
     * @return array{int|null, int|null}
     */
    private static function deliveredAsTheLoopDid(object $order, ?object $plan): array
    {
        $known = [$order->delivered_bytes === null ? null : (int) $order->delivered_bytes, $order->delivered_hours === null ? null : (int) $order->delivered_hours];
        if (!in_array($order->type, ['purchase', 'renewal'], true) || $order->status !== 'fulfilled') {
            return $known;
        }
        $built = $order->plan_id === null && ($order->traffic_bytes !== null || $order->days !== null);
        $kept = $order->type === 'renewal';
        $delivered = $order->fulfilled_at ?? $order->created_at;
        $fromPlan = $plan !== null && $plan->updated_at !== null && $delivered !== null && (string) $plan->updated_at <= (string) $delivered;
        $bytes = match (true) {
            $built => (int) $order->traffic_bytes,
            $kept && !(bool) $order->reset_traffic && $order->given_bytes !== null => max(0, (int) $order->given_bytes),
            $fromPlan => (int) round((float) $plan->traffic_gb * 1024 ** 3),
            default => null,
        };
        $hours = match (true) {
            $built => (int) $order->days * 24,
            $kept && !(bool) $order->reset_term && $order->given_hours !== null => max(0, (int) $order->given_hours),
            $fromPlan => (int) $plan->duration_hours,
            default => null,
        };

        return [$known[0] ?? $bytes, $known[1] ?? $hours];
    }

    /**
     * Each service's `prior_used_bytes` in whole GB, by its client's name.
     *
     * @return array<string, int>
     */
    private static function priorUsed(Connection $db): array
    {
        return $db->table('subscriptions')->orderBy('id')->pluck('prior_used_bytes', 'remote_name')->map(static fn(mixed $bytes): int => intdiv((int) $bytes, 1024 ** 3))->all();
    }

    /** An upgrade to `$version` that writes down that it ran. */
    private function upgrade(string $version): void
    {
        file_put_contents("{$this->folder}/{$version}.php", sprintf(
            '<?php return static function (%s $schema, %s $db): void { $db->table("upgrades_ran")->insert(["version" => "%s"]); };',
            Builder::class,
            Connection::class,
            $version,
        ));
    }
}

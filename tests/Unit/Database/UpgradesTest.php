<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Core\Application;
use App\Core\Database\Drivers\SqliteDriver;
use App\Core\Database\Schema;
use App\Core\Database\UpgradeFailedException;
use App\Core\Database\Upgrades;
use App\Core\Installation;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Tutorials\Support\Defaults;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Tests\TestCase;

/**
 * Database upgrades (Core\Database\Upgrades and database/upgrades/*.php): which files run and in what order, a failure
 * naming its version, and the rule every release keeps — a shop installed at the first release, upgraded by every file
 * the code ships (once, twice, or after a run that stopped half-way), has exactly the database a fresh install makes.
 */
final class UpgradesTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    /** The `settings` key 0.11.1's run that makes «آموزش» leaves until every shop has its defaults. */
    private const MARK = 'upgrade.tutorial_defaults';

    private const GB = 1024 ** 3;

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
        foreach (glob(self::ROOT . '/database/upgrades/*.php') ?: [] as $file) {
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
        $installed = self::firstRelease();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.7.2', static function (): void {});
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

        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', '0.7.2', Application::VERSION, static function (): void {});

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
        $installed = self::firstRelease();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.8.1', static function (): void {});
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

        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', '0.8.1', Application::VERSION, static function (): void {});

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
        $installed = self::firstRelease();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.11.0', static function (): void {});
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

        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', '0.11.0', Application::VERSION, static function (): void {});

        $fresh = self::shape(self::freshInstall());
        foreach (['tutorial_platforms', 'tutorial_guides', 'tutorial_media'] as $table) {
            self::assertSame($fresh[$table], self::shape($installed)[$table], $table);
        }
        self::assertSame($fresh, self::shape($installed));
        self::assertSame([], self::tutorials($installed, 1), 'the tables were there: no defaults');
    }

    public function testTheCardGroupsTableMadeWithoutItsIndexAndKeysGetsThemWhenRunAgain(): void
    {
        $installed = self::firstRelease();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.11.1', static function (): void {});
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

        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', '0.11.1', Application::VERSION, static function (): void {});

        self::assertSame($fresh['payment_card_groups'], self::shape($installed)['payment_card_groups'], 'its index and both keys added');
        self::assertSame($fresh['orders'], self::shape($installed)['orders'], 'the spending index too');
        self::assertSame($fresh, self::shape($installed));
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
        $past = gmdate('Y-m-d H:i:s', time() - 86400);
        $read = gmdate('Y-m-d H:i:s', time() - 3600);
        $service = static fn(string $name, string $status, ?string $expires): array => [
            'user_id' => $user, 'server_id' => $server, 'remote_name' => $name, 'subscription_url' => "https://berlin.test/sub/{$name}",
            'status' => $status, 'expires_at' => $expires, 'last_synced_at' => $read,
        ];
        $installed->table('subscriptions')->insert([
            $service('timed_out', 'expired', $past),
            $service('used_up', 'expired', gmdate('Y-m-d H:i:s', time() + 86400)),
            $service('gone', 'deleted', null),
            $service('running', 'active', gmdate('Y-m-d H:i:s', time() + 86400)),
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
        $installed = self::firstRelease();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.3.0', static function (): void {});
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
        $installed = self::firstRelease();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.4.0', static function (): void {});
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
        $installed = self::firstRelease();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.4.0', static function (): void {});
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
        $installed = self::firstRelease();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.4.0', static function (): void {});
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
        $installed = self::firstRelease();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.4.0', static function (): void {});
        $installed->table('servers')->insert(['name' => 'Berlin', 'driver' => 'fake', 'base_url' => 'https://berlin.test:2053/base', 'meta' => '{"timeout":45}']);

        self::upgradeToCode($installed);

        $server = (new Server())->newFromBuilder((array) $installed->table('servers')->first());
        self::assertSame([false, null, null, null, null], [$server->proxy_enabled, $server->proxy_host, $server->proxy_port, $server->proxy_username, $server->getRawOriginal('proxy_password')], 'no proxy');
        $connection = PanelConnection::of($server);
        self::assertSame(['https://berlin.test:2053/base', 45, null], [$connection->baseUrl, $connection->timeout, $connection->proxy], 'its panel reached straight, its options as they were');
    }

    public function testTheLinesAndAnswersWrittenBeforeTheKeysAreKeptWithoutOne(): void
    {
        $installed = self::firstRelease();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.6.0', static function (): void {});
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
        $installed = self::firstRelease();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.7.0', static function (): void {});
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
        $installed = self::connection();
        $installed->setTablePrefix('amo_');
        (new Schema($installed, new SqliteDriver(self::ROOT), require self::ROOT . '/tests/Fixtures/schema-0.1.0.php'))->create();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.10.4', static function (): void {});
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
        $installed = self::connection();
        $installed->setTablePrefix('amo_');
        (new Schema($installed, new SqliteDriver(self::ROOT), require self::ROOT . '/tests/Fixtures/schema-0.1.0.php'))->create();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.11.5', static function (): void {});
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
        $installed = self::connection();
        $installed->setTablePrefix('amo_');
        (new Schema($installed, new SqliteDriver(self::ROOT), require self::ROOT . '/tests/Fixtures/schema-0.1.0.php'))->create();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.11.0', static function (): void {});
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
        $installed = self::firstRelease();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.11.0', static function (): void {});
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
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', '0.11.1', Application::VERSION, static function (): void {});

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
        $installed = self::connection();
        $installed->setTablePrefix('amo_');
        (new Schema($installed, new SqliteDriver(self::ROOT), require self::ROOT . '/tests/Fixtures/schema-0.1.0.php'))->create();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.11.0', static function (): void {});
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
            (new Upgrades($whole))->run(self::ROOT . '/database/upgrades', '0.11.1', Application::VERSION, static function (): void {});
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
        $installed = self::prefixedAt('0.11.1');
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
        $installed = self::prefixedAt('0.11.1');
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
        $installed = self::prefixedAt('0.11.1');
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

    /** The same steps on a database whose tables have a prefix (DB_PREFIX): the prefixed tables get them. */
    public function testTheMethodRulesAndTheRefundMarkGoOnPrefixedTables(): void
    {
        $installed = self::connection();
        $installed->setTablePrefix('amo_');
        (new Schema($installed, new SqliteDriver(self::ROOT), require self::ROOT . '/tests/Fixtures/schema-0.1.0.php'))->create();
        (new Upgrades($installed))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, '0.11.1', static function (): void {});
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
        return (new ConnectionFactory(new Container()))->make((new SqliteDriver(self::ROOT))->connection(['DB_DATABASE' => SqliteDriver::MEMORY]));
    }

    /** A database as the first release installed it (tests/Fixtures/schema-0.1.0.php, kept as it shipped). */
    private static function firstRelease(): Connection
    {
        $db = self::connection();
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
    private static function upgradeToCode(Connection $db, ?\Closure $ran = null): void
    {
        (new Upgrades($db))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, Application::VERSION, $ran ?? static function (): void {});
    }

    /**
     * Every table with its columns (name, type, null or not, default, generated), its indexes (name, columns, unique,
     * primary) and its foreign keys (columns, the table and columns they point at, on update and on delete), each sorted:
     * what two databases must share to be the same. `$only`: those tables in full, every other one by its name alone.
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
            $columns = array_map(static fn(array $column): array => [$column['name'], $column['type_name'], $column['nullable'], $column['default'], $column['generation']], $schema->getColumns($table));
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

    /** A database upgraded from the first release to `$version`, its tables prefixed as DB_PREFIX does. */
    private static function prefixedAt(string $version): Connection
    {
        $db = self::connection();
        $db->setTablePrefix('amo_');
        (new Schema($db, new SqliteDriver(self::ROOT), require self::ROOT . '/tests/Fixtures/schema-0.1.0.php'))->create();
        (new Upgrades($db))->run(self::ROOT . '/database/upgrades', Installation::FIRST_RELEASE, $version, static function (): void {});

        return $db;
    }

    /** A connection to the SQLite file `$path`, its tables prefixed as DB_PREFIX does — no waiting on the disk: a test's copy. */
    private static function file(string $path): Connection
    {
        $db = (new ConnectionFactory(new Container()))->make(['driver' => 'sqlite', 'database' => $path, 'prefix' => '', 'foreign_key_constraints' => true, 'journal_mode' => 'memory', 'synchronous' => 'off']);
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

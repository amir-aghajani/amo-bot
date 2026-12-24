<?php

declare(strict_types=1);

namespace Tests\Feature\Backups;

use App\Core\Application;
use App\Core\Database\Schema;
use App\Core\Scheduling\ShopWork;
use App\Core\Support\Files;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Auth\Services\Reviewers;
use App\Modules\Backups\BackupContents;
use App\Modules\Backups\BackupReader;
use App\Modules\Backups\Backups;
use App\Modules\Backups\BackupScope;
use App\Modules\Backups\BackupTables;
use App\Modules\Backups\BackupWriter;
use App\Modules\Backups\Exceptions\BackupRefusals;
use App\Modules\Backups\ForeignKeys;
use App\Modules\Backups\Restorer;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Models\LoyaltyTier;
use App\Modules\Imports\Enums\ImportPhase;
use App\Modules\Imports\Enums\ImportSource;
use App\Modules\Imports\Enums\ProblemReason;
use App\Modules\Imports\Models\Import;
use App\Modules\Imports\Models\ImportLink;
use App\Modules\Imports\Models\ImportProblem;
use App\Modules\Imports\Models\ImportRow;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\TestWith;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\DatabaseTestCase;
use Tests\Support\BackupFiles;

/**
 * Backups and restores, the engine: a shop's backup holds its own rows and nothing of the owner's or another shop's; a
 * shop's restore puts its rows back, signs its customers out and leaves everything else as it is now — the owner's
 * terms, traffic and choices on its plans, what only the owner reads, every other shop —; the whole installation's puts
 * it all back and signs every customer out; a file anybody changed, of another installation, of another scope or shop,
 * of a newer version or one older than a restore takes is refused before anything moves. Every key holds after a
 * restore (RestoreCommittedTest restores outside a test's transaction, as a shop does).
 */
final class BackupsTest extends DatabaseTestCase
{
    use BackupFiles;

    private Server $berlin;
    private Plan $plan;
    private User $ali;
    private Bot $shop;
    private Plan $theirPlan;
    private User $reza;

    protected function setUp(): void
    {
        parent::setUp();

        $this->berlin = $this->sellingServer('Berlin');
        $this->plan = $this->plan(['name' => 'اصلی'], $this->berlin);
        $this->ali = $this->customer(['telegram_id' => 501]);
        $this->subscription($this->ali, $this->plan, $this->berlin, 'ali_1');

        $this->shop = $this->agentBot();
        [$this->theirPlan, $this->reza] = CurrentBot::run($this->shop, function (): array {
            $plan = $this->plan(['name' => 'نماینده'], $this->berlin);
            $reza = $this->customer(['telegram_id' => 601, 'first_name' => 'رضا']);
            $this->subscription($reza, $plan, $this->berlin, 'reza_1');

            return [$plan, $reza];
        });
    }

    public function testAShopsBackupHoldsItsOwnRowsAndNothingOfTheOwnersOrAnotherShops(): void
    {
        $path = $this->backup(BackupScope::shop($this->shop->id));
        $contents = $this->service(BackupReader::class)->read($path);

        self::assertSame(['id' => $this->shop->id], array_intersect_key((array) $contents->shop, ['id' => 0]));
        self::assertSame([], array_values(array_intersect(array_keys($contents->rows), BackupTables::OWNER)), 'no server, no agent\'s terms or traffic');

        $users = [];
        foreach ($this->service(BackupReader::class)->rows($path) as [$table, $columns, $row]) {
            $values = array_combine($columns, $row);
            if (in_array($table, BackupTables::SHOP, true)) {
                self::assertSame((string) $this->shop->id, (string) $values['bot_id'], "{$table}: the shop's own rows only");
            }
            if ($table === 'users') {
                $users[] = (string) $values['telegram_id'];
            }
        }
        self::assertSame(['601'], $users, 'its customers, never the main shop\'s');
        self::assertSame(1, $contents->rows['subscriptions']);
        self::assertSame(1, $contents->rows['plan_servers'], 'its plan\'s entry on the server, found by its plan');
    }

    public function testAShopsRestorePutsItsRowsBackAndLeavesTheOwnersAndEveryOtherShopAsTheyAreNow(): void
    {
        $path = $this->backup(BackupScope::shop($this->shop->id));
        $order = CurrentBot::run($this->shop, fn() => $this->purchaseOrder($this->reza, $this->theirPlan, $this->berlin));
        $later = CurrentBot::run($this->shop, fn() => $this->purchaseOrder($this->reza, $this->theirPlan, $this->berlin));
        $this->db()->table('orders')->where('id', $later->id)->delete();
        $kept = $this->db()->table('orders')->where('id', $order->id)->first();
        self::assertNotNull($kept);

        // After the backup: the shop changes, and so do the owner and the main shop.
        CurrentBot::run($this->shop, function (): void {
            $this->reza->forceFill(['first_name' => 'تغییرکرده'])->save();
            $this->customer(['telegram_id' => 602]);
        });
        $this->theirPlan->forceFill(['hidden_by_owner' => true])->save();
        $this->shop->forceFill(['selling_suspended_at' => now()])->save();
        $sara = $this->customer(['telegram_id' => 502]);
        $this->customerSession($this->reza);
        $this->customerSession($sara);
        $ledger = $this->db()->table('traffic_transactions')->insertGetId(['bot_id' => $this->shop->id, 'type' => 'debit', 'bytes' => 1, 'balance_after' => 0, 'description' => 'x', 'order_id' => $order->id, 'created_at' => now()]);

        $this->restore($path);

        $theirs = CurrentBot::run($this->shop, static fn(): array => User::query()->orderBy('telegram_id')->pluck('first_name', 'telegram_id')->all());
        self::assertSame([601 => 'رضا'], $theirs, 'the shop as it was: its customer back as he was, the one since gone');
        self::assertSame(0, CurrentBot::run($this->shop, fn(): int => $this->db()->table('orders')->where('bot_id', $this->shop->id)->count()), 'its orders since gone');
        self::assertTrue((bool) $this->theirPlan->refresh()->hidden_by_owner, 'a plan the owner keeps from sale stays kept');
        self::assertNotNull($this->shop->refresh()->selling_suspended_at, 'the shop\'s terms are the owner\'s: untouched');
        self::assertTrue(User::query()->whereKey($sara->id)->exists(), 'the main shop as it is now');
        self::assertNull($this->db()->table('traffic_transactions')->where('id', $ledger)->value('order_id'), 'the owner\'s ledger names no order the restore left out');
        self::assertSame(1, Subscription::acrossShops()->where('bot_id', $this->shop->id)->count());
        self::assertSame([Bot::MAIN], $this->db()->table('customer_sessions')->pluck('bot_id')->map('intval')->all(), 'its customers sign in again; the main shop\'s stay signed in');
    }

    public function testTheOwnersLinesNamingARowTheFileBringsBackNameItStill(): void
    {
        $order = CurrentBot::run($this->shop, fn() => $this->purchaseOrder($this->reza, $this->theirPlan, $this->berlin));
        $ledger = $this->db()->table('traffic_transactions')->insertGetId(['bot_id' => $this->shop->id, 'type' => 'debit', 'bytes' => 1, 'balance_after' => 0, 'description' => 'x', 'order_id' => $order->id, 'created_at' => now()]);
        $path = $this->backup(BackupScope::shop($this->shop->id));

        $this->restore($path);

        self::assertSame((string) $order->id, (string) $this->db()->table('traffic_transactions')->where('id', $ledger)->value('order_id'));
    }

    public function testTheWholeInstallationsRestorePutsEverythingBackAndSignsEveryCustomerOut(): void
    {
        $path = $this->backup(BackupScope::installation());
        $everyone = User::query()->withoutGlobalScopes()->orderBy('telegram_id')->pluck('first_name', 'telegram_id')->all();
        $this->ali->forceFill(['first_name' => 'تغییرکرده'])->save();
        $this->customer(['telegram_id' => 503]);
        CurrentBot::run($this->shop, fn() => $this->customer(['telegram_id' => 603]));
        $this->fakeServer('Paris');
        $this->customerSession($this->ali);

        $this->restore($path);

        self::assertSame($everyone, User::query()->withoutGlobalScopes()->orderBy('telegram_id')->pluck('first_name', 'telegram_id')->all(), "every shop's customers, and the agents, as they were");
        self::assertSame(['Berlin'], Server::query()->pluck('name')->all(), 'the servers too: the owner\'s');
        self::assertSame(0, $this->db()->table('customer_sessions')->count(), 'every sign-in gone: a restored one would open again');
        self::assertSame(1, Bot::query()->whereKey($this->shop->id)->count());
    }

    public function testAnImportsRecordReportAndLinksComeBackWithTheWholeInstallationButNeverItsStagedCopy(): void
    {
        $done = Import::query()->create(['bot_id' => Bot::MAIN, 'migrator' => 'faoxima', 'source' => ImportSource::Backup, 'phase' => ImportPhase::Done, 'counts' => ['customers' => ['created' => 1]]]);
        ImportProblem::query()->create(['import_id' => $done->id, 'kind' => 'customers', 'source_key' => '7', 'reason' => ProblemReason::NotATelegramAccount]);
        ImportLink::query()->create(['bot_id' => Bot::MAIN, 'migrator' => 'faoxima', 'kind' => 'customer', 'source_key' => '501', 'target_id' => $this->ali->id, 'import_id' => $done->id]);
        $open = Import::query()->create(['bot_id' => Bot::MAIN, 'migrator' => 'faoxima', 'source' => ImportSource::Backup, 'phase' => ImportPhase::Reading]);
        ImportRow::query()->create(['import_id' => $open->id, 'table_name' => 'user', 'data' => '{"id":"501"}']);
        $theShops = $this->backup(BackupScope::shop($this->shop->id));
        $path = $this->backup(BackupScope::installation());

        $contents = $this->service(BackupReader::class)->read($path);
        self::assertSame([2, 1, 1], [$contents->rows['imports'] ?? null, $contents->rows['import_problems'] ?? null, $contents->rows['import_links'] ?? null], 'the owner\'s imports, their reports, what they brought');
        self::assertArrayNotHasKey('import_rows', $contents->rows, 'never the staged copy: it holds the other bot\'s panel passwords');

        $this->restore($theShops);
        self::assertSame(1, ImportRow::query()->count(), 'an agent\'s shop restored leaves the owner\'s import alone');

        ImportLink::query()->delete();
        ImportProblem::query()->delete();
        $this->restore($path);
        self::assertSame([$done->id, $open->id], Import::query()->orderBy('id')->pluck('id')->all());
        self::assertSame(1, ImportProblem::query()->where('import_id', $done->id)->count());
        self::assertSame($this->ali->id, ImportLink::query()->where('source_key', '501')->value('target_id'), 'a later import knows the customer again');
        self::assertSame(0, ImportRow::query()->count(), 'the staged copy is only true now: gone');
    }

    public function testTheWholeInstallationsRestoreBringsNoAgentsPanelSessionBack(): void
    {
        $path = $this->backup(BackupScope::installation());
        // Since the backup: the agent signed their other browsers out, and asked for a login link.
        $this->shop->forceFill(['panel_epoch' => $this->shop->panel_epoch + 1, 'login_code' => hash('sha256', 'code'), 'login_code_expires_at' => now()->addMinutes(5)])->save();
        $raised = $this->shop->panel_epoch;

        $this->restore($path);

        $bot = $this->shop->refresh();
        self::assertSame($raised, $bot->panel_epoch, 'a sign-out since the backup stands: the sessions it ended stay ended');
        self::assertNull($bot->login_code, 'no login link opens a panel from a restore');
    }

    /**
     * Nor any webhook secret the file held: «برداشتن Webhook» and «ثبت Webhook» renew an agent's, and Telegram calls its
     * bot with the secret it was last given — each bot keeps its own as it is now (none for one put off its webhook since),
     * and a bot that is gone now comes back with none.
     */
    public function testTheWholeInstallationsRestoreKeepsEachBotsWebhookSecretAsItIsNow(): void
    {
        $off = $this->agentBot($this->agent(overrides: ['telegram_id' => 9002]), overrides: ['telegram_id' => 777001, 'username' => 'off_shop_bot']);
        $gone = $this->agentBot($this->agent(overrides: ['telegram_id' => 9003]), overrides: ['telegram_id' => 777002, 'username' => 'gone_shop_bot']);
        foreach ([[$this->shop, 'old-secret-from-the-backup'], [$off, 'off-secret-from-the-backup'], [$gone, 'gone-secret-from-the-backup']] as [$bot, $secret]) {
            $bot->forceFill(['webhook_secret' => $secret])->save();
        }
        $path = $this->backup(BackupScope::installation());
        // Since the backup: the shop's renewed, the other's put off its webhook, and the third bot gone.
        $this->shop->forceFill(['webhook_secret' => 'new-secret-after-renewal'])->save();
        $stored = $this->db()->table('bots')->where('id', $this->shop->id)->value('webhook_secret');
        $off->forceFill(['webhook_secret' => null])->save();
        ForeignKeys::without($this->db(), fn() => $this->db()->table('bots')->where('id', $gone->id)->delete());

        $this->restore($path);

        self::assertSame('new-secret-after-renewal', $this->shop->refresh()->webhook_secret, 'the secret Telegram calls with now');
        self::assertSame($stored, $this->db()->table('bots')->where('id', $this->shop->id)->value('webhook_secret'), 'as it was stored');
        self::assertNull($off->refresh()->webhook_secret, 'none since: none still');
        $back = Bot::query()->find($gone->id);
        self::assertInstanceOf(Bot::class, $back, 'the bot gone since comes back');
        self::assertNull($back->webhook_secret, 'with no secret');
    }

    /**
     * A file made before 0.11.0 holds each bot's webhook address whole: without `$oldFiles` (an admin with a bot's seat,
     * BackupsController) it is refused at its check, and at its restore under a token checked for someone else — before
     * anything moves or any state is kept —; with it, restored.
     */
    public function testAFileMadeBeforeZeroElevenIsRestoredOnlyWithOldFiles(): void
    {
        $scope = BackupScope::installation();
        $backups = $this->service(Backups::class);
        $old = (string) file_get_contents($this->rewritten($this->backup($scope), static fn(string $line, int $i): string => $i === 0 ? str_replace('"app_version":"' . Application::VERSION . '"', '"app_version":"0.10.4"', $line) : $line));
        $upload = static fn(): UploadedFile => new UploadedFile((new StreamFactory())->createStream($old), 'b.json.gz', null, strlen($old));
        $refused = static function (\Closure $call, string $why): void {
            try {
                $call();
                self::fail($why);
            } catch (ActorRefusedException $e) {
                self::assertSame(ActorRefusedException::OWNERS_BACKUP, $e->getMessage(), $why);
            }
        };

        $refused(static fn() => $backups->inspect($upload(), $scope, false), 'not checked');
        $token = $backups->inspect($upload(), $scope, true)['token'];
        $since = $this->customer(['telegram_id' => 502]);
        $refused(static fn() => $backups->restore($token, $scope, false), 'not restored');
        self::assertTrue(User::query()->whereKey($since->id)->exists(), 'nothing moved');
        self::assertSame([], $backups->kept($scope, true), 'no state kept');

        $backups->restore($token, $scope, true);
        self::assertFalse(User::query()->whereKey($since->id)->exists(), 'restored');
    }

    /**
     * No backup holds a bot's webhook secret, whatever the database holds: one brought to this version by hand, or not
     * upgraded yet, may keep the address whole — the file's header names this version all the same.
     */
    public function testNoBackupHoldsAWebhookSecretWhateverTheDatabaseHolds(): void
    {
        $this->db()->table('settings')->insert([
            ['bot_id' => Bot::MAIN, 'key' => 'telegram.webhook_url', 'value' => json_encode('https://shop.example.com/webhooks/telegram/MAINSECRET0123456789abcdef'), 'updated_at' => now()],
            ['bot_id' => $this->shop->id, 'key' => 'telegram.webhook_url', 'value' => json_encode("https://shop.example.com/index.php/webhooks/telegram/bot/{$this->shop->id}/AGENTSECRET0123456789"), 'updated_at' => now()],
        ]);

        foreach ([BackupScope::installation(), BackupScope::shop($this->shop->id)] as $scope) {
            $path = $this->backup($scope);
            $addresses = array_column(array_filter($this->rowsIn($path, 'settings'), static fn(array $row): bool => $row['key'] === 'telegram.webhook_url'), 'value', 'bot_id');
            $masked = [$this->shop->id => "\"https://shop.example.com/index.php/webhooks/telegram/bot/{$this->shop->id}/***\""];
            self::assertEquals($scope->isShop() ? $masked : [Bot::MAIN => '"https://shop.example.com/webhooks/telegram/***"'] + $masked, $addresses, $scope->kind());
            self::assertStringNotContainsString('SECRET', (string) gzdecode((string) file_get_contents($path)), $scope->kind());
        }
        self::assertStringContainsString('MAINSECRET', (string) $this->db()->table('settings')->where('bot_id', Bot::MAIN)->where('key', 'telegram.webhook_url')->value('value'), 'the database as it is');
    }

    /**
     * A restore leaves no bot's webhook address in the settings with its secret, whatever the file held (one written
     * before 0.11.0 kept it whole): masked in the restore itself, for the whole installation and for a shop — never left
     * to the upgrades after it — so no backup made after it carries one.
     */
    public function testARestoreMasksTheWebhookAddressesItBringsBack(): void
    {
        $main = ['bot_id' => Bot::MAIN, 'key' => 'telegram.webhook_url'];
        $agent = ['bot_id' => $this->shop->id, 'key' => 'telegram.webhook_url'];
        $this->db()->table('settings')->insert([
            $main + ['value' => json_encode('https://shop.example.com/webhooks/telegram/***', JSON_UNESCAPED_SLASHES), 'updated_at' => now()],
            $agent + ['value' => json_encode("https://shop.example.com/webhooks/telegram/bot/{$this->shop->id}/***", JSON_UNESCAPED_SLASHES), 'updated_at' => now()],
        ]);
        // Files of this version holding the addresses whole, as a writer before 0.11.0 wrote them.
        $shop = $this->shop->id;
        $whole = static fn(string $line): string => str_replace(['telegram/***', "bot/{$shop}/***"], ['telegram/MAINSECRET0123456789abcdef', "bot/{$shop}/AGENTSECRET0123456789"], $line);
        $all = $this->rewritten($this->backup(BackupScope::installation()), $whole);
        $theirs = $this->rewritten($this->backup(BackupScope::shop($this->shop->id)), $whole);
        self::assertStringContainsString('MAINSECRET', (string) gzdecode((string) file_get_contents($all)));
        self::assertStringContainsString('AGENTSECRET', (string) gzdecode((string) file_get_contents($theirs)));
        $value = fn(array $row): mixed => $this->db()->table('settings')->where($row)->value('value');

        $this->restore($all);
        self::assertSame('"https://shop.example.com/webhooks/telegram/***"', $value($main));
        self::assertSame("\"https://shop.example.com/webhooks/telegram/bot/{$this->shop->id}/***\"", $value($agent));

        $this->db()->table('settings')->where($agent)->update(['value' => json_encode('https://elsewhere.example.com/webhooks/telegram/bot/1/***', JSON_UNESCAPED_SLASHES)]);
        $this->restore($theirs);
        self::assertSame("\"https://shop.example.com/webhooks/telegram/bot/{$this->shop->id}/***\"", $value($agent), 'a shop\'s restore too');
    }

    public function testAFileAnybodyChangedOrAnotherInstallationSignedIsRefused(): void
    {
        $path = $this->backup(BackupScope::shop($this->shop->id));

        $this->assertRefused(BackupRefusals::BROKEN, $this->rewritten($path, static fn(string $line): string => str_replace('رضا', 'Hacker', $line), resign: false), 'a name changed by hand');
        $this->assertRefused(BackupRefusals::BROKEN, $this->rewritten($path, static fn(string $line): string => $line, key: random_bytes(32)), 'another installation\'s key');
        $this->assertRefused(BackupRefusals::BROKEN, $this->truncated($path), 'cut short');
        // A shop's header naming the main shop, which only the whole installation's backup holds: no file this installation wrote.
        $main = $this->rewritten($path, fn(string $line, int $i): string => $i === 0 ? str_replace('"shop":{"id":' . $this->shop->id . ',', '"shop":{"id":' . Bot::MAIN . ',', $line) : $line, resign: false);
        self::assertStringContainsString('"shop":{"id":' . Bot::MAIN . ',', (string) gzdecode((string) file_get_contents($main)));
        $this->assertRefused(BackupRefusals::NOT_A_BACKUP, $main, 'a shop\'s header naming the main shop');
        file_put_contents($this->scratchDir() . '/plain.txt', 'hello');
        $this->assertRefused(BackupRefusals::NOT_A_BACKUP, $this->scratchDir() . '/plain.txt');
    }

    /** Nothing of a file is taken into memory whole before its signature verifies: a small upload may unpack to anything. */
    public function testAnUnsignedFileOfOneEndlessLineIsRefusedWithoutHoldingIt(): void
    {
        $lines = gzfile($this->backup(BackupScope::shop($this->shop->id))) ?: [];
        $path = $this->scratchDir() . '/bomb.json.gz';
        $file = gzopen($path, 'wb1');
        self::assertNotFalse($file);
        gzwrite($file, $lines[0] . '["');
        for ($megabytes = 0; $megabytes < 64; $megabytes++) {
            gzwrite($file, str_repeat('x', 1024 * 1024));
        }
        gzwrite($file, "\"]\n");
        gzclose($file);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->assertRefused(BackupRefusals::BROKEN, $path);
        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    /** What follows the signature is under none: a file with anything after it is refused. */
    public function testAFileWithALineAfterItsSignatureIsRefused(): void
    {
        $path = $this->backup(BackupScope::shop($this->shop->id));
        file_put_contents($path, (string) gzencode(gzdecode((string) file_get_contents($path)) . "[1]\n"));

        $this->assertRefused(BackupRefusals::BROKEN, $path);
    }

    /** An upload cut short on its way is said to be one — never taken for a file that is no backup of AmoBot. */
    public function testAnUploadCutShortIsSaidSo(): void
    {
        $cut = new UploadedFile((new StreamFactory())->createStream('half a file'), 'b.json.gz', null, 11, UPLOAD_ERR_PARTIAL);

        self::assertSame(['file' => ['آپلود فایل ناتمام ماند؛ دوباره تلاش کنید.']], $this->refusedWith(fn() => $this->service(Backups::class)->inspect($cut, BackupScope::installation(), true)));
    }

    public function testAFileOfANewerVersionIsRefusedAndOneOlderThanARestoreTakesToo(): void
    {
        $path = $this->backup(BackupScope::shop($this->shop->id));

        $newer = $this->rewritten($path, static fn(string $line, int $i): string => $i === 0 ? str_replace('"app_version":"' . Application::VERSION . '"', '"app_version":"9.0.0"', $line) : $line);
        $this->assertRefused(sprintf(BackupRefusals::NEWER, '9.0.0', Application::VERSION), $newer);

        $older = $this->rewritten($path, static fn(string $line, int $i): string => $i === 0 ? str_replace('"app_version":"' . Application::VERSION . '"', '"app_version":"0.7.2"', $line) : $line);
        $this->assertRefused(sprintf(BackupRefusals::OLDER, '0.7.2', Application::VERSION, BackupTables::OLDEST_RESTORABLE), $older, 'its rows may sit in columns since moved');
    }

    /**
     * A file of an older version a restore takes goes through the upgrades since, after its rows are in — as a database
     * of that version would: here 0.8.0's puts back an index the database lacks.
     */
    public function testAFileOfAnOlderVersionARestoreTakesGoesThroughTheUpgradesSince(): void
    {
        $path = $this->backup(BackupScope::shop($this->shop->id));
        $schema = $this->db()->getSchemaBuilder();
        $schema->table('users', static fn($table) => $table->dropIndex(['bot_id', 'phone']));
        self::assertFalse($schema->hasIndex('users', ['bot_id', 'phone']));
        $read = $this->service(BackupReader::class)->read($path);
        $older = new BackupContents($read->scope, $read->shop, '0.7.2', $read->madeAt, $read->rows);

        $restorer = $this->service(Restorer::class);
        $restorer->restore($path, $older, $restorer->analyse($path, $older));

        self::assertTrue($schema->hasIndex('users', ['bot_id', 'phone']), "0.8.0's upgrade ran");
        self::assertSame(1, CurrentBot::run($this->shop, static fn(): int => User::query()->count()));
    }

    /** A column dropped since a file was made (`loyalty_tiers.sort`, gone in 0.13.0) is left out; its rows come back whole. */
    public function testAColumnDroppedSinceTheFileWasMadeIsLeftOut(): void
    {
        $tier = CurrentBot::run($this->shop, fn(): LoyaltyTier => $this->loyaltyTier('طلایی', '500000', 5, 2));
        $tiers = false;
        $older = $this->rewritten($this->backup(BackupScope::shop($this->shop->id)), static function (string $line, int $i) use (&$tiers): string {
            $document = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($i === 0) {
                $document['app_version'] = '0.12.1';
            } elseif (isset($document['table'])) {
                $tiers = $document['table'] === 'loyalty_tiers';
                $document['columns'] = $tiers ? [...$document['columns'], 'sort'] : $document['columns'];
            } elseif ($tiers && array_is_list($document)) {
                $document[] = 3;
            }

            return json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        });
        self::assertSame(3, $this->rowsIn($older, 'loyalty_tiers')[$tier->id]['sort']);
        CurrentBot::run($this->shop, static fn() => $tier->delete());

        $this->restore($older);

        $restored = LoyaltyTier::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($tier->id);
        self::assertSame($tier->getAttributes(), $restored->getAttributes());
    }

    /**
     * What only the owner reads of a shop's rows never reaches its agent's file: why a delivery failed in full (the
     * panel's address), and the owner's login among those who decided — «پشتیبانی» there, as the agent reads it
     * everywhere. The shop's restore keeps both as they are now; the owner's own backup holds them as they are.
     */
    public function testAShopsBackupHoldsNothingOnlyTheOwnerReadsAndItsRestoreKeepsIt(): void
    {
        [$failed, $byAgent] = CurrentBot::run($this->shop, fn(): array => [
            $this->purchaseOrder($this->reza, $this->theirPlan, $this->berlin),
            $this->purchaseOrder($this->reza, $this->theirPlan, $this->berlin),
        ]);
        $diagnosis = 'cURL error 7: Failed to connect to secret-panel.example.com port 2053';
        $this->db()->table('orders')->where('id', $failed->id)->update(['notes' => 'تحویل ناموفق بود.', 'diagnosis' => $diagnosis, 'created_by' => 'admin']);
        $this->db()->table('orders')->where('id', $byAgent->id)->update(['created_by' => '@agent_shop_bot']);

        $path = $this->backup(BackupScope::shop($this->shop->id));
        $orders = $this->rowsIn($path, 'orders');
        self::assertNull($orders[$failed->id]['diagnosis'], "the panel's address is the owner's alone");
        self::assertSame('تحویل ناموفق بود.', $orders[$failed->id]['notes'], 'the word anyone may read stays');
        self::assertSame(Reviewers::SUPPORT, $orders[$failed->id]['created_by'], "the owner's login as anyone else reads it");
        self::assertSame('@agent_shop_bot', $orders[$byAgent->id]['created_by'], "the shop's own as they are");
        $whole = $this->rowsIn($this->backup(BackupScope::installation()), 'orders');
        self::assertSame([$diagnosis, 'admin'], [$whole[$failed->id]['diagnosis'], $whole[$failed->id]['created_by']], "the owner's own backup holds it all");

        // Since the backup: the owner took the agent's order over.
        $this->db()->table('orders')->where('id', $byAgent->id)->update(['created_by' => 'admin']);
        $this->restore($path);

        $now = $this->db()->table('orders')->whereIn('id', [$failed->id, $byAgent->id])->orderBy('id')->get(['diagnosis', 'created_by'])->map(static fn(object $row): array => (array) $row)->all();
        self::assertSame([['diagnosis' => $diagnosis, 'created_by' => 'admin'], ['diagnosis' => null, 'created_by' => '@agent_shop_bot']], $now, "what only the owner reads stays as it is; the file's own come back");
    }

    /** A table without an id is read by its primary key, a batch at a time: every row, past a batch and its first key. */
    public function testATableWithoutAnIdIsBackedUpWholeByItsKey(): void
    {
        $members = CurrentBot::run($this->shop, function (): array {
            $users = [];
            for ($i = 0; $i < 1200; $i++) {
                $users[] = ['bot_id' => $this->shop->id, 'telegram_id' => 700000 + $i, 'first_name' => 'م', 'created_at' => now(), 'updated_at' => now()];
            }
            foreach (array_chunk($users, 100) as $chunk) {
                $this->db()->table('users')->insert($chunk);
            }

            return User::query()->pluck('id')->all();
        });
        [$vip, $gold] = CurrentBot::run($this->shop, fn(): array => [$this->customerGroup('VIP'), $this->customerGroup('Gold')]);
        foreach ([$vip, $gold] as $group) {
            foreach (array_chunk($members, 400) as $chunk) {
                $this->db()->table('customer_group_user')->insert(array_map(static fn(int $user): array => ['customer_group_id' => $group->id, 'user_id' => $user], $chunk));
            }
        }

        $path = $this->backup(BackupScope::shop($this->shop->id));
        self::assertSame(2 * count($members), $this->service(BackupReader::class)->read($path)->rows['customer_group_user']);
        $pairs = array_map(static fn(array $row): string => $row['customer_group_id'] . '-' . $row['user_id'], $this->rowsIn($path, 'customer_group_user'));
        self::assertCount(2 * count($members), array_unique($pairs), 'each once');

        $this->restore($path);
        self::assertSame(2 * count($members), $this->db()->table('customer_group_user')->whereIn('customer_group_id', [$vip->id, $gold->id])->count());
    }

    /**
     * The states kept from before a restore are the last KEEP — the older ones go once a restore went through, never
     * before: a restore that fails leaves every one of them, its own besides.
     */
    public function testARestoreThatFailsKeepsEveryStateKeptBeforeIt(): void
    {
        $scope = BackupScope::shop($this->shop->id);
        $backups = $this->service(Backups::class);
        $file = (string) file_get_contents($this->backup($scope));
        $restore = static fn(): array => $backups->restore($backups->inspect(new UploadedFile((new StreamFactory())->createStream($file), 'b.json.gz', null, strlen($file)), $scope, true)['token'], $scope, true);
        for ($i = 0; $i < Backups::KEEP; $i++) {
            $restore();
        }
        self::assertCount(Backups::KEEP, $backups->kept($scope, true));

        try {
            $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query): void {
                if (str_starts_with($query->sql, 'insert into "amo_users"')) {
                    throw new \RuntimeException('the restore failed');
                }
            }, $restore);
            self::fail('restored');
        } catch (\RuntimeException $e) {
            self::assertSame('the restore failed', $e->getMessage());
        }
        self::assertCount(Backups::KEEP + 1, $backups->kept($scope, true), 'none of the states before it gone');

        $restore();
        self::assertCount(Backups::KEEP, $backups->kept($scope, true));
    }

    /**
     * A shop installed under a path holding [ ], which a pattern reads as one of the characters inside: the states kept are
     * listed and the older ones go, and what is past its time goes too — each a file of customers' data.
     */
    public function testNoBackupPilesUpInAFolderWhosePathReadsAsAPattern(): void
    {
        $folder = $this->scratchDir() . '/a[1]';
        $backups = $this->app()->container()->make(Backups::class, ['folder' => $folder]);
        self::assertInstanceOf(Backups::class, $backups);
        $scope = BackupScope::shop($this->shop->id);
        $file = (string) file_get_contents($this->backup($scope));
        $names = [];
        for ($i = 0; $i <= Backups::KEEP; $i++) {
            $token = $backups->inspect(new UploadedFile((new StreamFactory())->createStream($file), 'b.json.gz', null, strlen($file)), $scope, true)['token'];
            $names[] = $kept = $backups->restore($token, $scope, true)['kept'];
            touch("{$folder}/kept/shop-{$this->shop->id}/{$kept}", time() - 3600 + $i);
        }
        self::assertSame(array_reverse(array_slice($names, 1)), array_column($backups->kept($scope, true), 'name'), 'the last ones, newest first');
        self::assertFileDoesNotExist("{$folder}/kept/shop-{$this->shop->id}/{$names[0]}");

        $old = ["{$folder}/uploads/old.json.gz", "{$folder}/made/old.json.gz", "{$folder}/kept/shop-{$this->shop->id}/old.json.gz.part"];
        $young = ["{$folder}/uploads/new.json.gz", "{$folder}/made/new.json.gz", "{$folder}/kept/shop-{$this->shop->id}/new.json.gz.part"];
        @mkdir("{$folder}/made");
        array_map('touch', [...$old, ...$young]);
        foreach ($old as $path) {
            touch($path, time() - 2 * 3600);
        }

        $backups->prune();

        self::assertSame([false, false, false, true, true, true], array_map('is_file', [...$old, ...$young]));
        self::assertCount(Backups::KEEP, $backups->kept($scope, true), 'the states kept stay');
    }

    /** A write that fails half-way leaves nothing: neither the file nor its half-made part. */
    public function testABackupThatFailsHalfWayLeavesNothingBehind(): void
    {
        $path = $this->scratchDir() . '/failed.json.gz';

        try {
            $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query): void {
                if (str_contains($query->sql, 'from "amo_subscriptions"')) {
                    throw new \RuntimeException('disk full');
                }
            }, fn() => $this->service(BackupWriter::class)->write(BackupScope::shop($this->shop->id), $path));
            self::fail('written');
        } catch (\RuntimeException $e) {
            self::assertSame('disk full', $e->getMessage());
        }

        self::assertFileDoesNotExist($path);
        self::assertFileDoesNotExist($path . '.part');
    }

    /** Every table is read in one transaction of the writer's: the file is the database as it stood at one moment. */
    public function testEveryTableOfABackupIsReadInOneTransaction(): void
    {
        $outside = $this->db()->transactionLevel();
        $levels = [];
        $this->whileListening(QueryExecuted::class, function (QueryExecuted $query) use (&$levels): void {
            if (str_starts_with($query->sql, 'select') && (str_contains($query->sql, self::sqlTable('users')) || str_contains($query->sql, self::sqlTable('subscriptions')))) {
                $levels[] = $this->db()->transactionLevel();
            }
        }, fn() => $this->service(BackupWriter::class)->write(BackupScope::installation(), $this->scratchDir() . '/once.json.gz'));

        self::assertNotSame([], $levels);
        self::assertSame([$outside + 1], array_values(array_unique($levels)));
    }

    public function testAPlansEntryOnAServerGoneSinceIsLeftOutAndAServiceOnOneRefusesTheFile(): void
    {
        $paris = $this->fakeServer('Paris');
        $this->planEntry($this->theirPlan, $paris);
        $path = $this->backup(BackupScope::shop($this->shop->id));
        $paris->delete();

        [, $warnings] = $this->restore($path);
        self::assertSame(['کنار گذاشته می‌شود: ۱ سرور از پلن‌ها، چون دیگر وجود ندارند.'], $warnings);
        self::assertSame([$this->berlin->id], $this->db()->table('plan_servers')->where('plan_id', $this->theirPlan->id)->pluck('server_id')->map('intval')->all());

        $tokyo = $this->fakeServer('Tokyo');
        CurrentBot::run($this->shop, fn() => $this->subscription($this->reza, $this->theirPlan, $tokyo, 'reza_2'));
        $withService = $this->backup(BackupScope::shop($this->shop->id));
        Subscription::acrossShops()->where('server_id', $tokyo->id)->delete();
        $tokyo->delete();
        self::assertSame(['file' => [sprintf(BackupRefusals::GONE_SERVERS, 1, '#' . $tokyo->id)]], $this->refusedWith(fn() => $this->restore($withService)));
    }

    /**
     * A file only a bug of the writer's could make — this installation's own signature on rows its kind never holds — is
     * refused whole: another shop's row, a child of no row of the file's, a table of the owner's, one of what is only
     * true now, one the shop does not know.
     */
    public function testASignedFileHoldingWhatItsKindNeverHoldsIsRefused(): void
    {
        $shop = $this->backup(BackupScope::shop($this->shop->id));
        $whole = $this->backup(BackupScope::installation());
        $in = null;
        $edit = static fn(string $table, string $column, mixed $value): \Closure => static function (string $line, int $i) use (&$in, $table, $column, $value): string {
            $document = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (isset($document['table'])) {
                $in = $document;
            } elseif ($i > 0 && array_is_list($document) && $in['table'] === $table) {
                $document[array_search($column, $in['columns'], true)] = $value;
            }

            return self::backupLine($document);
        };
        $with = static fn(string $table): \Closure => static function (string $line) use ($table): string {
            $document = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if (!isset($document['end'])) {
                return $line;
            }
            $document['end']['rows'][$table] = 1;

            return self::backupLine(['table' => $table, 'columns' => ['id']]) . self::backupLine([1]) . self::backupLine($document);
        };

        $this->assertRefused(BackupRefusals::STRAY_ROWS, $this->rewritten($shop, $edit('users', 'bot_id', Bot::MAIN)), "the main shop's customer");
        $this->assertRefused(BackupRefusals::STRAY_ROWS, $this->rewritten($shop, $edit('plan_servers', 'plan_id', $this->plan->id)), "an entry of the main shop's plan");
        foreach (['servers', 'customer_sessions', 'no_such_table'] as $table) {
            $this->assertRefused(BackupRefusals::STRAY_ROWS, $this->rewritten($shop, $with($table)), "a shop's file: {$table}");
        }
        foreach (['customer_sessions', 'no_such_table'] as $table) {
            $this->assertRefused(BackupRefusals::STRAY_ROWS, $this->rewritten($whole, $with($table)), "a whole installation's file: {$table}");
        }
    }

    /**
     * A restore that fails after most of its rows went in — a shop's, or the whole installation's — leaves every row of
     * every table as it was: the shop's, the owner's, the other shops', and what is only true now (the sign-ins, the chats).
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testARestoreThatFailsHalfWayLeavesEveryRowAsItWas(bool $whole): void
    {
        CurrentBot::run($this->shop, fn() => $this->ticket($this->reza));
        $path = $this->backup($whole ? BackupScope::installation() : BackupScope::shop($this->shop->id));
        $this->changedSinceTheBackup();
        $before = $this->everyRow();
        $contents = $this->service(BackupReader::class)->read($path);
        $restorer = $this->service(Restorer::class);
        $analysis = $restorer->analyse($path, $contents);
        $restoredBefore = false;

        try {
            $this->whileListening(QueryExecuted::class, function (QueryExecuted $query) use (&$restoredBefore): void {
                if (str_starts_with($query->sql, 'insert into ' . self::sqlTable('ticket_messages'))) {
                    $restoredBefore = $this->db()->table('users')->where('id', $this->reza->id)->value('first_name') === 'رضا';

                    throw new \RuntimeException('the disk is full');
                }
            }, static fn() => $restorer->restore($path, $contents, $analysis));
            self::fail('restored');
        } catch (\RuntimeException $e) {
            self::assertSame('the disk is full', $e->getMessage());
        }

        self::assertTrue($restoredBefore, 'it failed with the customers already put back');
        $after = $this->everyRow();
        foreach ($before as $table => $rows) {
            self::assertSame($rows, $after[$table], $table);
        }
    }

    /**
     * What is only true now — sign-ins and their codes, a chat half-way, reports waiting, request keys, gifts on their way,
     * Telegram's updates — is in no file, and none of what stood when the backup was made comes back: a shop's restore empties its own and leaves
     * the others' as they are; the whole installation's empties everyone's. The updates stay, answered once.
     */
    public function testWhatIsOnlyTrueNowIsInNoFileAndNoRestoreBringsItBack(): void
    {
        $shops = array_values(array_diff(BackupTables::TRANSIENT, BackupTables::OWNERS_TRANSIENT, ['change_versions']));
        $emptied = array_values(array_diff($shops, BackupTables::KEPT_ON_RESTORE));
        $this->onlyTrueNow(Bot::MAIN, $this->ali, $this->plan);
        CurrentBot::run($this->shop, fn() => $this->onlyTrueNow($this->shop->id, $this->reza, $this->theirPlan));
        $count = fn(int $bot): array => array_combine($shops, array_map(fn(string $table): int => $this->db()->table($table)->where('bot_id', $bot)->count(), $shops));
        $each = array_fill_keys($shops, 1);
        self::assertSame([$each, $each], [$count(Bot::MAIN), $count($this->shop->id)], 'a row of each, in both shops');

        $theirs = $this->backup(BackupScope::shop($this->shop->id));
        $whole = $this->backup(BackupScope::installation());
        foreach ([$theirs, $whole] as $path) {
            self::assertSame([], array_intersect(BackupTables::TRANSIENT, array_keys($this->service(BackupReader::class)->read($path)->rows)));
            self::assertStringNotContainsString('only-true-now', (string) gzdecode((string) file_get_contents($path)));
        }

        $gone = array_fill_keys($emptied, 0) + $each;
        ksort($gone);
        $this->restore($theirs);
        [$main, $shop] = [$count(Bot::MAIN), $count($this->shop->id)];
        ksort($shop);
        self::assertSame([$each, $gone], [$main, $shop], "the shop's own emptied, the main shop's as they are");

        $this->restore($whole);
        $main = $count(Bot::MAIN);
        ksort($main);
        self::assertSame($gone, $main);
    }

    /** A checked file waits UPLOAD_MINUTES for its restore: past them its token restores nothing, and the file is gone. */
    public function testACheckedFileLeftPastItsTimeIsNotRestored(): void
    {
        $scope = BackupScope::shop($this->shop->id);
        $backups = $this->service(Backups::class);
        $file = (string) file_get_contents($this->backup($scope));
        $token = $backups->inspect(new UploadedFile((new StreamFactory())->createStream($file), 'b.json.gz', null, strlen($file)), $scope, true)['token'];
        $uploads = (string) $this->app()->container()->get('backups.path') . '/uploads';
        self::assertCount(2, Files::in($uploads), 'the file and what it was described as');
        CurrentBot::run($this->shop, fn() => $this->customer(['telegram_id' => 602]));
        foreach (Files::in($uploads) as $kept) {
            touch($kept, time() - Backups::UPLOAD_MINUTES * 60 - 60);
        }

        self::assertSame(['file' => [BackupRefusals::EXPIRED]], $this->refusedWith(static fn() => $backups->restore($token, $scope, true)));

        self::assertSame([], Files::in($uploads));
        self::assertSame(2, CurrentBot::run($this->shop, static fn(): int => User::query()->count()), 'nothing moved');
        self::assertSame([], $backups->kept($scope, true));
    }

    /**
     * A restore asked for while another runs — with the same token (a second press) or another file's — is refused, and
     * the shop is replaced once: by the lock, and on a disk that keeps none, by the token, spent before a row moves. The
     * other file waits as it did.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testOfTwoRestoresAtOnceOneRuns(bool $locks): void
    {
        $scope = BackupScope::shop($this->shop->id);
        $backups = $this->service(Backups::class);
        $file = (string) file_get_contents($this->backup($scope));
        $inspect = static fn(): string => $backups->inspect(new UploadedFile((new StreamFactory())->createStream($file), 'b.json.gz', null, strlen($file)), $scope, true)['token'];
        [$token, $other] = [$inspect(), $inspect()];
        if (!$locks) {
            // A folder where the lock's file belongs: nothing to lock, as on a disk without locks.
            foreach ([$this->app()->container()->get('shop.works') . '/restore.lock', (string) $this->app()->container()->get('schedule.lock')] as $lock) {
                is_file($lock) && unlink($lock);
                mkdir($lock, recursive: true);
            }
        }
        $second = null;

        $this->whileListening(QueryExecuted::class, function (QueryExecuted $query) use ($backups, $token, $other, $scope, $locks, &$second): void {
            if ($second === null && str_starts_with($query->sql, 'insert into ' . self::sqlTable('users'))) {
                $second = [];
                foreach ($locks ? [$token, $other] : [$token] as $asked) {
                    $second[] = $this->refusedWith(static fn() => $backups->restore($asked, $scope, true));
                }
            }
        }, static fn(): array => $backups->restore($token, $scope, true));

        self::assertSame($locks ? array_fill(0, 2, ['file' => [ShopWork::Restore->busy()]]) : [['file' => [BackupRefusals::EXPIRED]]], $second);
        self::assertCount(1, $backups->kept($scope, true), 'one state kept: one restore ran');
        self::assertSame(['file' => [BackupRefusals::EXPIRED]], $this->refusedWith(static fn() => $backups->restore($token, $scope, true)), 'its token is spent');
        $backups->restore($other, $scope, true);
        self::assertCount(2, $backups->kept($scope, true));
    }

    /** A restore that failed leaves its file waiting: pressed again, the same token restores it. */
    public function testARestoreThatFailedCanBeAskedForAgain(): void
    {
        $scope = BackupScope::shop($this->shop->id);
        $backups = $this->service(Backups::class);
        $file = (string) file_get_contents($this->backup($scope));
        $token = $backups->inspect(new UploadedFile((new StreamFactory())->createStream($file), 'b.json.gz', null, strlen($file)), $scope, true)['token'];
        CurrentBot::run($this->shop, fn() => $this->customer(['telegram_id' => 602]));

        try {
            $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query): void {
                if (str_starts_with($query->sql, 'insert into ' . self::sqlTable('users'))) {
                    throw new \RuntimeException('the disk is full');
                }
            }, static fn(): array => $backups->restore($token, $scope, true));
            self::fail('restored');
        } catch (\RuntimeException $e) {
            self::assertSame('the disk is full', $e->getMessage());
        }

        $backups->restore($token, $scope, true);
        self::assertSame(1, CurrentBot::run($this->shop, static fn(): int => User::query()->count()), 'the shop as the file has it');
    }

    /** Both shops, the owner's terms and what is only true now, moved on since a backup. */
    private function changedSinceTheBackup(): void
    {
        $this->customer(['telegram_id' => 502]);
        $this->wallet($this->ali, '70000');
        $this->customerSession($this->ali);
        $this->shop->forceFill(['selling_suspended_at' => now()])->save();
        CurrentBot::run($this->shop, function (): void {
            $this->reza->forceFill(['first_name' => 'تغییرکرده'])->save();
            $this->wallet($this->reza, '25000');
            $this->customer(['telegram_id' => 602]);
            $this->purchaseOrder($this->reza, $this->theirPlan, $this->berlin);
            $this->customerSession($this->reza);
        });
    }

    /** @return array<string, list<array<string, mixed>>> Every row of every table, by table */
    private function everyRow(): array
    {
        $rows = [];
        foreach ($this->service(Schema::class)->tables() as $table) {
            $rows[$table] = array_values(array_map(static fn(object $row): array => (array) $row, $this->db()->table($table)->orderBy($this->db()->raw('rowid'))->get()->all()));
        }

        return $rows;
    }

    /** One row of each table of what is only true now (BackupTables::TRANSIENT) that a shop has, in the shop `$bot`. */
    private function onlyTrueNow(int $bot, User $customer, Plan $plan): void
    {
        $order = $this->purchaseOrder($customer, $plan, $this->berlin);
        $this->customerSession($customer);
        foreach ([
            'auth_challenges' => ['purpose' => 'email', 'secret_hash' => 'only-true-now'],
            'keyed_requests' => ['key' => 'only-true-now', 'digest' => 'x', 'status' => 'done'],
            'request_keys' => ['user_id' => $customer->id, 'key' => 'only-true-now', 'order_id' => $order->id],
            'telegram_updates' => ['update_id' => 9],
            'telegram_sessions' => ['chat_id' => $customer->telegram_id, 'state' => 'only-true-now'],
            'report_messages' => ['topic' => 'users', 'text' => 'only-true-now'],
            'kept_gifts' => ['subscription_id' => $customer->id, 'kind' => 'spin', 'subject_id' => 1, 'state' => 'unsure', 'details' => 'only-true-now'],
        ] as $table => $row) {
            $this->db()->table($table)->insert(['bot_id' => $bot] + $row);
        }
    }

    /**
     * A table's rows in a backup file, each by its column, by id.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rowsIn(string $path, string $table): array
    {
        $rows = [];
        foreach ($this->service(BackupReader::class)->rows($path) as [$of, $columns, $row]) {
            if ($of === $table) {
                $values = array_combine($columns, $row);
                $rows[(int) ($values['id'] ?? count($rows))] = $values;
            }
        }

        return $rows;
    }

    private function assertRefused(string $message, string $path, string $why = ''): void
    {
        self::assertSame(['file' => [$message]], $this->refusedWith(fn() => $this->service(BackupReader::class)->read($path)), $why);
    }

    private function truncated(string $path): string
    {
        $lines = gzfile($path) ?: [];
        $copy = $this->scratchDir() . '/' . bin2hex(random_bytes(4)) . '.json.gz';
        file_put_contents($copy, (string) gzencode(implode('', array_slice($lines, 0, -3))));

        return $copy;
    }
}

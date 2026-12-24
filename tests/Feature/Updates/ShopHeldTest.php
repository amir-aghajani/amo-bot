<?php

declare(strict_types=1);

namespace Tests\Feature\Updates;

use App\Console\Commands\ImportRunCommand;
use App\Console\Commands\ScheduleRunCommand;
use App\Core\Application;
use App\Core\Http\Urls;
use App\Core\Installation;
use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Scheduler;
use App\Core\Support\Files;
use App\Modules\Bots\Models\Bot;
use App\Modules\Telegram\Admin\Door\BotAdminDoor;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Polling\Poller;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Updates\Http\UpdatingPage;
use App\Modules\Updates\Maintenance;
use App\Modules\Updates\Tasks\TellMissingKeysTask;
use App\Modules\Updates\Updater;
use App\Modules\Updates\Workspace;
use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Slim\Interfaces\RouteInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Fakes\CountingTask;
use Tests\Fakes\ListedShops;
use Tests\Support\OlderDatabase;

/**
 * The shop held for as long as its database is behind the app's files — files put in place by hand, an upgrade under way
 * for longer than its flag holds, one the host cut short —: every door of it answers that it is updating, a new one too,
 * and nothing runs by itself; while the owner signs in and finishes the update from their panel, on the older database as
 * it stands. Files older than the database hold nothing: the update screen says what is wrong.
 */
final class ShopHeldTest extends UpdateTestCase
{
    use OlderDatabase;

    private const SCREEN = '/api/admin/system/update';

    /** What answers while the shop is held: a monitor's question, what opens the owner's panel, their sign-in, the update screen. */
    private const ANSWERS = [
        'GET /health', 'GET /', 'GET /api/app',
        'POST /api/admin/auth/login', 'POST /api/admin/auth/recovery/key', 'POST /api/admin/auth/recovery', 'GET /api/admin/auth/me', 'POST /api/admin/auth/logout',
        'GET /api/admin/system/update', 'POST /api/admin/system/update/check', 'POST /api/admin/system/update/start',
        'POST /api/admin/system/update/step', 'POST /api/admin/system/update/cancel', 'POST /api/admin/system/update/rollback',
    ];

    /** @var (\Closure(): void)|null What an upgrade's file calls half-way (halfWay()) */
    public static ?\Closure $halfWay = null;

    protected function tearDown(): void
    {
        self::$halfWay = null;

        parent::tearDown();
    }

    /** @return iterable<string, array{string}> What the lock says of a shop that is held */
    public static function heldLocks(): iterable
    {
        yield 'an older version' => ['2026-09-17T14:26:14+00:00 ' . self::OLDER];
        yield 'an older version alone, written by hand' => [self::OLDER];
        yield 'nothing' => [''];
        yield 'something else' => ['installed'];
    }

    #[DataProvider('heldLocks')]
    public function testEveryDoorOfAHeldShopAnswersThatItIsUpdatingButTheOwnersWayToFinishIt(string $lock): void
    {
        file_put_contents($this->lock(), $lock);

        $answered = [];
        foreach ($this->routes() as [$method, $path, $pattern]) {
            if (in_array("{$method} {$pattern}", self::ANSWERS, true)) {
                $answered[] = "{$method} {$pattern}";

                continue;
            }
            // Asked as RouteGuardsTest asks: a stray field, so the request is held to no description — its answer still is.
            $response = $this->unchecked()->json($method, $path . ($method === 'GET' ? '?stray=1' : ''), ['stray' => 1]);

            if (str_starts_with($pattern, BotAdminDoor::PATH)) {
                self::assertSame(404, $response->getStatusCode(), "{$method} {$path}: no door from outside, held or not");

                continue;
            }
            if ($pattern === Urls::RIKHTAM_WEBHOOK) {
                self::assertSame([200, ['ok' => true]], [$response->getStatusCode(), $this->decode($response)], 'kept to be heard later (HeldRequestsTest)');

                continue;
            }
            self::assertSame(503, $response->getStatusCode(), "{$method} {$path}");
            self::assertSame('10', $response->getHeaderLine('Retry-After'), "{$method} {$path}");
            self::assertSame(
                ['message' => str_starts_with($pattern, '/api/admin/') ? Maintenance::UNFINISHED : Maintenance::MESSAGE, 'request_id' => $response->getHeaderLine('X-Request-Id')],
                $this->decode($response),
                "{$method} {$path}: as public/index.php answers while the files are swapped",
            );
        }
        self::assertEqualsCanonicalizing(self::ANSWERS, $answered, 'every one of them is a route of the shop');

        $health = $this->get('/health');
        self::assertSame([503, 'updating', 'ok'], [$health->getStatusCode(), $this->decode($health)['status'], $this->decode($health)['database']], 'a monitor tells the owner');
    }

    /** A page of the shop asked for by a browser: words a customer reads, and the same address asked again by itself. */
    public function testABrowserGetsAPageThatAsksAgain(): void
    {
        $this->service(Installation::class)->moveTo(self::OLDER);

        foreach (['/cron/token' => UpdatingPage::ANY, '/payments/callback/1/0' => UpdatingPage::PAYMENT] as $path => $said) {
            $page = $this->send('GET', $path, null, ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']);

            self::assertSame([503, '10', 'no-store'], [$page->getStatusCode(), $page->getHeaderLine('Retry-After'), $page->getHeaderLine('Cache-Control')]);
            self::assertSame(UpdatingPage::html($said), (string) $page->getBody());
            self::assertStringContainsString('<meta http-equiv="refresh" content="10">', (string) $page->getBody());
            self::assertStringNotContainsString('sandbox', $page->getHeaderLine('Content-Security-Policy'), 'a sandboxed page does not load again');
        }
    }

    /**
     * A lock nobody can read: held, no version guessed and no upgrade run — the owner signs in and reads what the file must
     * hold, by what the tables show; written so, the shop goes on from there.
     */
    public function testALockThatSaysNothingIsSaidOnTheUpdateScreenAndRunsNoUpgrade(): void
    {
        $this->playShopOf('0.12.1');
        $this->place($this->folder, $this->shippedUpgrades());
        file_put_contents($this->lock(), "\0\0\0");

        self::assertTrue($this->decode($this->get('/api/app'))['updating']);
        $screen = $this->screen($this->get(self::SCREEN));
        self::assertSame([null, sprintf(Updater::UNREADABLE_LOCK, '0.12.1')], [$screen['run'], $screen['mismatch']]);
        $refused = $this->postJson(self::SCREEN . '/step');
        self::assertSame([422, sprintf(Updater::UNREADABLE_LOCK, '0.12.1')], [$refused->getStatusCode(), $this->decode($refused)['message']]);
        self::assertFalse($this->db()->getSchemaBuilder()->hasTable('kept_gifts'), 'nothing ran');

        file_put_contents($this->lock(), "0.12.1\r\n");
        self::assertSame('0.12.1', $this->screen($this->get(self::SCREEN))['run']['from']);
        self::assertSame('done', $this->stepUntil('done')['run']['step']);
        self::assertSame(200, $this->get('/health')->getStatusCode());
    }

    /** A version alone is that version: none of the upgrades before it runs again on what the owner chose since. */
    public function testALockWithTheVersionAloneRunsNoOlderUpgrade(): void
    {
        $this->place($this->folder, $this->shippedUpgrades());
        $kinds = ['purchase', 'renewal', 'extra_traffic', 'extra_time'];
        $rule = $this->db()->table('cashback_rules')->insertGetId(['bot_id' => Bot::MAIN, 'percent' => 10, 'order_types' => json_encode($kinds)]);
        file_put_contents($this->lock(), self::CURRENT);

        self::assertNull($this->screen($this->get(self::SCREEN))['run']);
        self::assertSame(200, $this->get('/health')->getStatusCode());
        self::assertSame($kinds, json_decode((string) $this->db()->table('cashback_rules')->where('id', $rule)->value('order_types'), true));
    }

    /**
     * A lock that says more than the database has — an update that found no upgrade to run, an older copy imported beside a
     * newer lock —: found as the owner opens the panel (its dashboard asks the update screen), then held and finished.
     */
    public function testADatabaseShortOfItsLockIsFoundOnTheUpdateScreenAndBroughtAlong(): void
    {
        $this->playShopOf('0.12.1');
        $this->place($this->folder, $this->shippedUpgrades());
        $this->service(Installation::class)->moveTo(self::CURRENT);
        self::assertSame(200, $this->get('/health')->getStatusCode(), 'nobody looked yet');

        $run = $this->screen($this->get(self::SCREEN))['run'];
        self::assertSame(['install', '0.12.1', self::CURRENT], [$run['step'], $run['from'], $run['version']]);
        self::assertSame(503, $this->unchecked()->postJson('/webhooks/telegram/secret')->getStatusCode(), 'held from here on');

        self::assertSame('done', $this->stepUntil('done')['run']['step']);
        self::assertTrue($this->db()->getSchemaBuilder()->hasColumn('orders', 'paid_turn'));
        self::assertSame(200, $this->get('/health')->getStatusCode());
        self::assertNotNull($this->screen($this->get(self::SCREEN))['run'], 'the last run, over');
    }

    /**
     * A shop 0.12.1's installer was cut short in, whose wallet has held one request twice since: the update ends and the
     * shop opens without that key — the others given back —, and its owner is told which and why, on the update screen for as
     * long as it is missing and in the report group once.
     */
    public function testAKeyTheRowsBreakIsLeftOutAndTheOwnerIsTold(): void
    {
        $this->playShopOf('0.12.1');
        $builder = $this->db()->getSchemaBuilder();
        $builder->table('wallet_transactions', static function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'request_key']);
            $table->dropIndex('wallet_transactions_balance_index');
        });
        $user = $this->db()->table('users')->insertGetId(['telegram_id' => 1]);
        $line = ['user_id' => $user, 'type' => 'credit', 'amount' => '1000', 'request_key' => 'one-press'];
        $this->db()->table('wallet_transactions')->insert([['balance_after' => '1000'] + $line, ['balance_after' => '2000'] + $line]);
        $this->place($this->folder, $this->shippedUpgrades());

        $done = $this->stepUntil('done');

        self::assertSame(200, $this->get('/health')->getStatusCode(), 'the shop is open');
        $indexes = array_column($builder->getIndexes('wallet_transactions'), 'columns');
        self::assertSame([true, false], [in_array(['user_id', 'id', 'balance_after'], $indexes, true), in_array(['user_id', 'request_key'], $indexes, true)]);
        $said = "جدول \u{2068}wallet_transactions\u{2069}: نباید دو ردیف با \u{2068}user_id, request_key\u{2069} یکسان داشته باشد، ولی ۲ ردیف تکراری دارد.";
        self::assertStringContainsString($said, (string) $done['missing_keys']);
        self::assertNull($this->screen($this->get(self::SCREEN))['mismatch'], 'not taken for a database short of its lock');

        $this->telegram();
        $task = $this->service(TellMissingKeysTask::class);
        $told = static fn(): array => ReportMessage::query()->where('topic', Topic::Errors->value)->pluck('text')->all();
        $task->run();
        self::assertSame([], $told(), 'no group to tell yet');
        $this->reportGroup();
        $task->run();
        $task->run();
        self::assertSame(1, substr_count(implode("\n", $told()), $said), 'once');

        // Support clears the double line and adds the key: nothing more to say.
        $this->db()->table('wallet_transactions')->where('balance_after', '2000')->delete();
        $builder->table('wallet_transactions', static fn(Blueprint $table) => $table->unique(['user_id', 'request_key']));
        self::assertNull($this->screen($this->get(self::SCREEN))['missing_keys']);
    }

    public function testAShopNotInstalledRunsNothingByItself(): void
    {
        $this->installed(false);

        self::assertSame([], $this->service(Scheduler::class)->run(force: true));
    }

    public function testAShopAtItsFilesVersionIsNotHeld(): void
    {
        self::assertFalse($this->decode($this->get('/api/app'))['updating']);
        self::assertSame(200, $this->get('/health')->getStatusCode());
        self::assertSame(200, $this->get('/api/admin/shops')->getStatusCode());
    }

    /**
     * The owner of a shop whose files were put in place by hand, from a browser that is not signed in: on the database as
     * 0.12.1 left it — none of this version's columns and tables —, they sign in, see what waits and finish it. The
     * upgrades are the ones the release ships.
     */
    public function testTheOwnerSignsInAndFinishesTheUpdateOnTheOlderDatabase(): void
    {
        $this->playShopOf('0.12.1');
        $this->place($this->folder, $this->shippedUpgrades());
        self::assertFalse($this->db()->getSchemaBuilder()->hasTable('kept_gifts'), 'the older database');
        self::assertTrue($this->decode($this->get('/api/app'))['updating'], 'the panel opens the update screen');
        self::assertSame(204, $this->postJson('/api/admin/auth/logout')->getStatusCode());

        self::assertSame(401, $this->get('/api/admin/auth/me')->getStatusCode());
        self::assertSame(200, $this->postJson('/api/admin/auth/login', ['username' => self::ADMIN_USERNAME, 'password' => self::ADMIN_PASSWORD])->getStatusCode());
        self::assertSame(200, $this->get('/api/admin/auth/me')->getStatusCode());
        $waiting = $this->screen($this->get(self::SCREEN));
        self::assertSame(['install', Application::VERSION, '0.12.1', null], [$waiting['run']['step'], $waiting['run']['version'], $waiting['run']['from'], $waiting['run']['error']]);
        self::assertNull($waiting['mismatch']);

        self::assertSame('done', $this->stepUntil('done')['run']['step']);

        self::assertTrue($this->db()->getSchemaBuilder()->hasTable('kept_gifts'));
        self::assertFalse($this->decode($this->get('/api/app'))['updating']);
        self::assertSame(200, $this->get('/api/admin/shops')->getStatusCode(), 'open again');
        self::assertSame(200, $this->get('/health')->getStatusCode());
    }

    /**
     * An upgrade that takes longer than its flag holds: refreshed by the upgrade's own statements, whatever its file —
     * and where one statement alone outlasts the flag, the shop is held still, its database behind the files.
     */
    public function testAShopStaysHeldForAsLongAsItsUpgradeTakes(): void
    {
        $this->service(Installation::class)->moveTo(self::OLDER);
        $seen = [];
        $this->halfWay(function () use (&$seen): void {
            // Two minutes into it: what the flag says of its last refresh is as old, and as this process remembers it.
            file_put_contents($this->flag, (string) (time() - Maintenance::SECONDS));
            (new \ReflectionProperty(Maintenance::class, 'heldAt'))->setValue($this->maintenance(), time() - Maintenance::SECONDS);
            $seen['lapsed'] = Maintenance::retryAfter($this->flag, time());
            $customer = $this->get('/api/store/v1/' . str_repeat('0', 24));
            $seen['customer'] = [$customer->getStatusCode(), $this->decode($customer)['message']];
            $seen['telegram'] = $this->unchecked()->postJson('/webhooks/telegram/secret')->getStatusCode();
            $this->db()->table('users')->count();
            $seen['refreshed'] = Maintenance::retryAfter($this->flag, time());
        });

        self::assertSame('done', $this->stepUntil('done')['run']['step']);

        self::assertSame(['lapsed' => null, 'customer' => [503, Maintenance::MESSAGE], 'telegram' => 503, 'refreshed' => 10], $seen);
        self::assertFileDoesNotExist($this->flag);
        self::assertSame(200, $this->get('/health')->getStatusCode(), 'open once it is done');
    }

    /**
     * An upgrade the host cut half-way: held from the cut until the owner's next press finishes it, the panel answering
     * once the dead install's flag is over.
     */
    public function testAnUpgradeCutShortHoldsTheShopUntilItIsFinished(): void
    {
        $this->service(Installation::class)->moveTo(self::OLDER);
        $this->halfWay(static fn() => null);
        // What the dead request left: its flag, two minutes old by now, and its database still at the older version.
        file_put_contents($this->flag, (string) (time() - Maintenance::SECONDS));
        self::assertNull(Maintenance::retryAfter($this->flag, time()), 'public/index.php lets the app answer');

        self::assertSame(503, $this->unchecked()->postJson('/webhooks/telegram/secret')->getStatusCode());
        self::assertSame('install', $this->screen($this->get(self::SCREEN))['run']['step'], 'the owner is let in');
        self::assertSame('done', $this->stepUntil('done')['run']['step']);
        self::assertSame(200, $this->get('/health')->getStatusCode());
    }

    /**
     * An upgrade with more work than a request's share stops by itself between two of its pieces: the answer says there is
     * more and how far it is, the owner's next request is let in at once and goes on from there, and nobody else is until
     * the last one.
     */
    public function testAnUpgradeLongerThanARequestGoesOnInTheNextOnesWithTheShopHeld(): void
    {
        $this->service(Installation::class)->moveTo(self::OLDER);
        // Three pieces of work, ten seconds each by the clock a request's share is measured by.
        $this->place($this->folder, ['database/upgrades/' . self::CURRENT . '.php' => '<?php return static function ($schema, $db, ?Closure $rest = null): void {
            if (!$schema->hasTable("probe")) { $schema->create("probe", static fn($table) => $table->integer("piece")); }
            foreach ([1, 2, 3] as $piece) {
                if ($db->table("probe")->where("piece", $piece)->exists()) { continue; }
                $db->table("probe")->insert(["piece" => $piece]);
                App\Core\Scheduling\Budget::setTestNow(App\Core\Scheduling\Budget::now() + 10);
                $rest($piece * 30);
            }
        };']);
        Budget::setTestNow(1_000.0);

        try {
            $run = $this->screen($this->postJson(self::SCREEN . '/step'))['run'];
            self::assertSame(['install', 60, null, false], [$run['step'], $run['progress'], $run['error'], $run['cancel']]);
            self::assertSame([1, 2], $this->db()->table('probe')->pluck('piece')->all());
            self::assertFileDoesNotExist($this->flag, 'public/index.php lets the next step in');
            self::assertSame(self::OLDER, $this->service(Installation::class)->version());
            self::assertSame(503, $this->get('/health')->getStatusCode());
            self::assertSame(503, $this->unchecked()->postJson('/webhooks/telegram/secret')->getStatusCode());
            self::assertSame($run, $this->screen($this->get(self::SCREEN))['run'], 'a page opened anew shows it too');

            $done = $this->screen($this->postJson(self::SCREEN . '/step'))['run'];
        } finally {
            Budget::setTestNow(null);
        }

        self::assertSame(['done', 100], [$done['step'], $done['progress']]);
        self::assertSame([1, 2, 3], $this->db()->table('probe')->pluck('piece')->all());
        self::assertSame(200, $this->get('/health')->getStatusCode());
    }

    /** An upgrade that failed and has nothing to put back leaves the shop held, its reason on the owner's screen. */
    public function testAnUpgradeByHandThatFailedLeavesTheShopHeld(): void
    {
        $this->service(Installation::class)->moveTo(self::OLDER);
        $this->halfWay(static fn() => throw new \RuntimeException('Lock wait timeout exceeded'));

        self::assertSame(422, $this->postJson(self::SCREEN . '/step')->getStatusCode());

        self::assertFileDoesNotExist($this->flag, 'the owner\'s next request is answered at once');
        self::assertStringContainsString('Lock wait timeout exceeded', (string) $this->screen($this->get(self::SCREEN))['run']['error']);
        self::assertSame(503, $this->unchecked()->postJson('/webhooks/telegram/secret')->getStatusCode());
    }

    public function testNothingRunsByItselfWhileTheShopIsHeld(): void
    {
        $task = new CountingTask();
        $this->swap(CountingTask::class, $task);
        $scheduler = (new Scheduler($this->app()->container(), new ListedShops(), new Budget(), $this->service(LoggerInterface::class), $this->scratchDir() . '/schedule.json', installation: $this->service(Installation::class)))->everyMinutes(1, CountingTask::class);
        $this->swap(Scheduler::class, $scheduler, ScheduleRunCommand::class);
        $this->service(Installation::class)->moveTo(self::OLDER);

        self::assertSame([], $scheduler->run());
        self::assertSame(0, (new CommandTester($this->service(ScheduleRunCommand::class)))->execute(['--force' => true]));
        self::assertSame(0, $task->runs, 'a real cron does nothing, forced or not');
        self::assertNull($scheduler->lastRunAt());

        $import = new CommandTester($this->service(ImportRunCommand::class));
        self::assertSame(Command::FAILURE, $import->execute(['id' => '1']));
        self::assertStringContainsString('waits for its upgrades', $import->getDisplay());

        $this->telegram();
        $output = new BufferedOutput();
        $turns = 0;
        self::assertTrue($this->service(Poller::class)->run($output, 1, once: false, dropPending: false, schedule: true, stop: static function () use (&$turns): bool {
            return $turns++ > 3;
        }));
        self::assertSame([], $this->telegram()->calls(), 'no update taken from Telegram, which keeps them');
        self::assertSame(1, substr_count($output->fetch(), 'waits for its upgrades'), 'said once');
        self::assertSame(0, $task->runs);

        $this->service(Installation::class)->moveTo(self::CURRENT);
        self::assertSame([CountingTask::class], $scheduler->run(), 'what was due runs once the shop is open');
    }

    /** The app's own scheduler, as the container makes it, asks the same. */
    public function testTheAppsSchedulerIsHeld(): void
    {
        $this->service(Installation::class)->moveTo(self::OLDER);

        self::assertSame([], $this->service(Scheduler::class)->run(force: true));
    }

    /**
     * An older version's files on a newer database (going back by hand, its lock forgotten): the shop goes on, the owner is
     * let in, and the update screen says what is wrong and the ways out — no run to press without end.
     */
    public function testFilesOlderThanTheDatabaseAreSaidOnTheUpdateScreenAndHoldNothing(): void
    {
        $this->service(Installation::class)->moveTo($this->next);

        self::assertFalse($this->decode($this->get('/api/app'))['updating']);
        self::assertSame(200, $this->get('/api/admin/shops')->getStatusCode());
        $update = $this->screen($this->get(self::SCREEN));
        self::assertNull($update['run']);
        self::assertSame(sprintf(Updater::OLDER_THAN_DATABASE, self::CURRENT, $this->next), $update['mismatch']);

        $this->service(Installation::class)->moveTo(self::CURRENT);
        self::assertNull($this->screen($this->get(self::SCREEN))['mismatch']);
    }

    /** Another request's step under way — its flag over in a long statement —: the owner is told so, never a second upgrade beside it. */
    public function testAStepAskedForWhileTheUpgradeStillRunsIsRefused(): void
    {
        $this->service(Installation::class)->moveTo(self::OLDER);
        $this->halfWay(static fn() => null);
        $lock = (new Workspace($this->work))->lock();

        try {
            self::assertSame(409, $this->postJson(self::SCREEN . '/step')->getStatusCode());
        } finally {
            $lock->release();
        }
        self::assertSame(self::OLDER, $this->service(Installation::class)->version());
    }

    /** The lock's file. */
    private function lock(): string
    {
        return (string) $this->app()->container()->get('installation.lock');
    }

    /** This code's upgrade, put in the shop's folder: it asks the database, calls `$during`, and asks again. */
    private function halfWay(\Closure $during): void
    {
        self::assertNull(self::$halfWay, 'one upgrade a test');
        self::$halfWay = $during;
        $this->place($this->folder, ['database/upgrades/' . self::CURRENT . '.php' => sprintf(
            '<?php return static function ($schema, $db): void { $db->table("users")->count(); (%s::$halfWay)(); $db->table("users")->count(); };',
            '\\' . self::class,
        )]);
    }

    /** The Updater's own hold of the shop. */
    private function maintenance(): Maintenance
    {
        $maintenance = (new \ReflectionProperty(Updater::class, 'maintenance'))->getValue($this->service(Updater::class));
        self::assertInstanceOf(Maintenance::class, $maintenance);

        return $maintenance;
    }

    /** @return array<string, string> The upgrades this code ships, by their path in the app's folder */
    private function shippedUpgrades(): array
    {
        // With the schema beside them, which 0.13.0's holds every table to.
        $files = ['database/schema.php' => (string) file_get_contents($this->app()->databasePath('schema.php'))];
        foreach (Files::in($this->app()->databasePath('upgrades'), '.php') as $file) {
            $files['database/upgrades/' . basename($file)] = (string) file_get_contents($file);
        }

        return $files;
    }

    /** The shop's database as `$version` left it, and recorded so. */
    private function playShopOf(string $version): void
    {
        $this->playDatabaseOf($version);
        $this->service(Installation::class)->moveTo($version);
    }

    /**
     * Every route of the shop as a request: [method, path, the route's pattern], each placeholder filled by a value its
     * pattern takes.
     *
     * @return list<array{string, string, string}>
     */
    private function routes(): array
    {
        $routes = [];
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            /** @var RouteInterface $route */
            $path = (string) preg_replace_callback(Urls::PLACEHOLDER, static fn(array $placeholder): string => match (true) {
                $placeholder[1] === 'store' => str_repeat('0', 24),
                str_contains($placeholder[2] ?? '', '|') => explode('|', $placeholder[2])[0],
                str_starts_with($placeholder[2] ?? '', '[0-9]') => '1',
                default => 'x',
            }, $route->getPattern());
            foreach ($route->getMethods() as $method) {
                if ($method !== '*') {
                    $routes[] = [$method, $path, $route->getPattern()];
                }
            }
        }
        self::assertGreaterThan(300, count($routes), 'the routes were read');

        return $routes;
    }
}

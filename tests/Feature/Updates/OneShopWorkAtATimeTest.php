<?php

declare(strict_types=1);

namespace Tests\Feature\Updates;

use App\Console\Commands\ImportRunCommand;
use App\Core\Drivers\Registry;
use App\Core\Exceptions\ShopBusyException;
use App\Core\Scheduling\Scheduler;
use App\Core\Scheduling\ShopWork;
use App\Core\Scheduling\ShopWorks;
use App\Modules\Backups\Backups;
use App\Modules\Backups\BackupScope;
use App\Modules\Imports\Budget;
use App\Modules\Imports\Enums\ImportPhase;
use App\Modules\Imports\Imports;
use App\Modules\Imports\Models\Import;
use App\Modules\Imports\Records\ImportedCustomer;
use App\Modules\Users\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Fakes\FakeMigrator;
use Tests\Feature\Imports\Api\ImportsApiTest;
use Tests\Support\BackupFiles;
use Tests\Support\FakeRelease;

/**
 * An update's install, a restore and an import, each asked for in the middle of another one (another request's, played
 * here from inside its work): refused in words that name the one running, nothing of it begun, and done once that ended.
 */
#[RequiresPhpExtension('zip')]
final class OneShopWorkAtATimeTest extends UpdateTestCase
{
    use BackupFiles;

    private FakeMigrator $migrator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrator = new FakeMigrator();
        $this->migrator->customers = [new ImportedCustomer('1', 1001), new ImportedCustomer('2', 1002)];
        $this->swap('import.migrators', new Registry([$this->migrator]), Imports::class, ImportRunCommand::class);
        $this->customer(['telegram_id' => 501]);
    }

    public function testWhileARestoreRunsNoUpdateInstallsNoImportRunsAndTheSchedulerStaysOut(): void
    {
        $token = $this->uploadedBackup();
        $this->readyToInstall();
        $shop = $this->shop();
        $import = $this->begunImport();
        $seen = null;

        $this->whileListening(QueryExecuted::class, function (QueryExecuted $query) use (&$seen, $import): void {
            if ($seen === null && str_starts_with($query->sql, 'insert into ' . self::sqlTable('users'))) {
                $seen = [];
                $seen = [
                    'install' => $this->installRefused(),
                    'import' => $this->importRefused($import),
                    'begin' => $this->refusedWith(fn() => $this->begunImport()),
                    'scheduler' => $this->service(Scheduler::class)->run(force: true),
                ];
            }
        }, fn(): array => $this->service(Backups::class)->restore($token, BackupScope::installation(), true));

        $words = ShopWork::Restore->busy();
        self::assertSame(['install' => [409, $words], 'import' => [503, $words], 'begin' => ['import' => [$words]], 'scheduler' => []], $seen);
        self::assertSame($shop, $this->shop(), 'no file swapped');
        self::assertSame('done', $this->stepUntil('done')['run']['step'], 'once it ended, the install goes');
    }

    public function testWhileAnImportRunsNoUpdateInstallsAndNoBackupIsRestored(): void
    {
        $token = $this->uploadedBackup();
        $this->readyToInstall();
        $shop = $this->shop();
        $import = $this->begunImport();
        $this->imports()->advance($import, Budget::unlimited());
        self::assertSame(ImportPhase::Review, $import->phase);
        $this->imports()->start($import);
        $seen = null;
        $this->migrator->beforeEach = function () use (&$seen, $token): void {
            $seen ??= [$this->installRefused(), $this->refusedWith(fn() => $this->service(Backups::class)->restore($token, BackupScope::installation(), true))];
        };

        $this->imports()->advance($import, Budget::unlimited());

        $words = ShopWork::Import->busy();
        self::assertSame([[409, $words], ['file' => [$words]]], $seen);
        self::assertSame($shop, $this->shop(), 'no file swapped');
        self::assertSame(ImportPhase::Done, $import->phase, 'the import went on to its end');
        self::assertSame(3, User::query()->count());

        $this->service(Backups::class)->restore($token, BackupScope::installation(), true);
        self::assertSame([501], User::query()->pluck('telegram_id')->all(), 'once it ended, the same file restores');
    }

    public function testWhileAnUpdateInstallsNoBackupIsRestoredAndNoImportRuns(): void
    {
        $token = $this->uploadedBackup();
        $import = $this->begunImport();
        $this->readyToInstall(["database/upgrades/{$this->next}.php" => '<?php return static function (Illuminate\Database\Schema\Builder $schema, Illuminate\Database\Connection $db): void {
            $db->select("select 1 as install_probe");
        };']);
        $seen = null;

        $this->whileListening(QueryExecuted::class, function (QueryExecuted $query) use (&$seen, $token, $import): void {
            if ($seen === null && str_contains($query->sql, 'install_probe')) {
                $seen = [$this->refusedWith(fn() => $this->service(Backups::class)->restore($token, BackupScope::installation(), true)), $this->importRefused($import)];
            }
        }, fn(): array => $this->stepUntil('done'));

        $words = ShopWork::Install->busy();
        self::assertSame([['file' => [$words]], [503, $words]], $seen);
        self::assertTrue($this->imports()->advance($import, Budget::unlimited()), 'once it ended, the step goes');
        self::assertSame(ImportPhase::Review, $import->phase);
    }

    /** An older version put back swaps the files as an install does. */
    public function testWhileAnImportRunsNoVersionIsPutBack(): void
    {
        $this->readyToInstall();
        $this->stepUntil('done');
        $shop = $this->shop();
        $import = $this->begunImport();
        $this->imports()->advance($import, Budget::unlimited());
        $this->imports()->start($import);
        $seen = null;
        $this->migrator->beforeEach = function () use (&$seen): void {
            $answer = $this->postJson('/api/admin/system/update/rollback');
            $seen ??= [$answer->getStatusCode(), $this->decode($answer)['message']];
        };

        $this->imports()->advance($import, Budget::unlimited());

        self::assertSame([409, ShopWork::Import->busy()], $seen);
        self::assertSame($shop, $this->shop());
    }

    public function testImportRunWaitsForARestoreAndNamesIt(): void
    {
        $import = $this->begunImport();
        $hold = $this->service(ShopWorks::class)->take(ShopWork::Restore);
        $tester = new CommandTester($this->service(ImportRunCommand::class));
        try {
            $tester->execute(['id' => (string) $import->id]);
        } finally {
            $hold->release();
        }

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString("A backup's restore is running: waiting for it", $tester->getDisplay());
        self::assertStringContainsString("A backup's restore is still running after 5 minutes.", $tester->getDisplay());
        self::assertSame(ImportPhase::Reading, $import->refresh()->phase);
    }

    private function imports(): Imports
    {
        return $this->service(Imports::class);
    }

    /** An import of the fake bot's dump, begun as the panel does. */
    private function begunImport(): Import
    {
        return $this->imports()->fromBackup(FakeMigrator::KEY, new UploadedFile((new StreamFactory())->createStream(ImportsApiTest::DUMP), 'backup.sql', null, strlen(ImportsApiTest::DUMP)), 'root');
    }

    /** The token of the installation's backup, made now and checked for its restore. */
    private function uploadedBackup(): string
    {
        $file = (string) file_get_contents($this->backup(BackupScope::installation()));

        return $this->service(Backups::class)->inspect(new UploadedFile((new StreamFactory())->createStream($file), 'b.json.gz', null, strlen($file)), BackupScope::installation(), true)['token'];
    }

    /**
     * The next release, one step short of its install.
     *
     * @param array<string, string> $files More of the release's files
     */
    private function readyToInstall(array $files = []): void
    {
        $this->release()->publish($this->gitHub, $this->next, FakeRelease::files($this->next, $files));
        $this->postJson('/api/admin/system/update/start', ['version' => $this->next]);
        $this->stepUntil('install');
    }

    /** @return array{int, string} The install's step, refused: its status and words */
    private function installRefused(): array
    {
        $answer = $this->postJson('/api/admin/system/update/step');

        return [$answer->getStatusCode(), (string) $this->decode($answer)['message']];
    }

    /** @return array{int, string} The import's step, refused: its status and words */
    private function importRefused(Import $import): array
    {
        try {
            $this->imports()->advance(Import::query()->find($import->id) ?? $import, Budget::unlimited());
        } catch (ShopBusyException $e) {
            return [$e->status(), $e->getMessage()];
        }

        self::fail('The import\'s step went.');
    }
}

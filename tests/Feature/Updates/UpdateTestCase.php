<?php

declare(strict_types=1);

namespace Tests\Feature\Updates;

use App\Core\Application;
use App\Core\Database\DatabaseVersion;
use App\Core\Database\Upgrades;
use App\Core\Installation;
use App\Core\Scheduling\Budget;
use App\Core\Scheduling\ShopWorks;
use App\Core\Support\Sleeper;
use App\Modules\Updates\AppFolders;
use App\Modules\Updates\Controllers\UpdateController;
use App\Modules\Updates\Disk;
use App\Modules\Updates\GitHub;
use App\Modules\Updates\Maintenance;
use App\Modules\Updates\MissingKeys;
use App\Modules\Updates\ReleaseKey;
use App\Modules\Updates\Releases;
use App\Modules\Updates\Updater;
use App\Modules\Updates\Workspace;
use Illuminate\Database\Connection;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Tests\HttpTestCase;
use Tests\Support\FakeGitHub;
use Tests\Support\FakeRelease;

/**
 * The owner's update, played on a shop of the test's own — never this repository: this code installed in a scratch
 * folder at its own version (CURRENT; its own config.php and storage/, its database recorded at that version),
 * the updater's folder and its flag in that storage/, a release key made for the test (release(): FakeRelease), and
 * GitHub (FakeGitHub) the transport of the app's outgoing client. The update screen's API runs on an Updater made over
 * them; the owner is signed in. Every version is the code's or reckoned from it, so a new AmoBot release never
 * moves what the tests mean.
 */
abstract class UpdateTestCase extends HttpTestCase
{
    /** The version the shop runs: the code's own. */
    protected const CURRENT = Application::VERSION;

    /** A database older than the code: one that files put in place by hand left behind. */
    protected const OLDER = '0.0.9';

    /** The next release: newer than the shop, its next minor version (0.1.1 → 0.2.0). */
    protected string $next;

    /** A release newer still, two minor versions on. */
    protected string $later;

    /** The installed shop's folder. */
    protected string $folder;

    /** Its storage/updates — the updater's own. */
    protected string $work;

    /** The flag that holds the shop while an update installs. */
    protected string $flag;

    /** The router's table. */
    protected string $routes;

    /** The scheduler's lock. */
    protected string $schedulerLock;

    protected FakeGitHub $gitHub;

    private ?FakeRelease $release = null;

    private string $keyFile;

    protected function setUp(): void
    {
        parent::setUp();

        $root = $this->scratchDir();
        // A path a pattern would misread: an update works wherever the shop is installed.
        $this->folder = "{$root}/shop [1]";
        $this->work = "{$this->folder}/storage/updates";
        $this->flag = "{$this->folder}/storage/updating.flag";
        $this->routes = "{$this->folder}/storage/cache/routes";
        $this->schedulerLock = "{$this->folder}/storage/cache/schedule.json.lock";
        $this->keyFile = "{$root}/release-key.pub";
        [$this->next, $this->later] = [self::ahead(1), self::ahead(2)];
        // The shop's database at the code's version: a lock that names none reads as the first release's.
        $this->service(Installation::class)->markInstalled();
        $this->place($this->folder, [
            ...FakeRelease::files(self::CURRENT),
            'config.php' => "<?php return ['APP_NAME' => 'The shop'];",
            'storage/uploads/receipts/7.jpg' => 'a customer\'s receipt',
            'storage/cache/routes/routes-old.php' => '<?php return [];',
        ]);

        $this->gitHub = $this->outgoingFake(FakeGitHub::class);
        $this->swap(Updater::class, $this->updater(), UpdateController::class);
        $this->loginAsAdmin();
    }

    /** The key the test's releases are signed with, the shop's release key from the first time it is asked for. */
    protected function release(): FakeRelease
    {
        if ($this->release === null) {
            $this->release = new FakeRelease();
            file_put_contents($this->keyFile, $this->release->keyFile());
        }

        return $this->release;
    }

    /** What the shop's file `$path` holds. */
    protected function shopFile(string $path): string
    {
        return (string) file_get_contents("{$this->folder}/{$path}");
    }

    /**
     * The whole installed shop — its version's files, its config.php, its customers' files, the flag that would hold it —
     * as it is now, but for the updater's own folder and what the shop makes again by itself (storage/cache): each file's
     * path => the sha256 of what it holds. What a refused update must leave exactly as it was.
     *
     * @return array<string, string>
     */
    protected function shop(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            /** @var \SplFileInfo $file */
            $path = str_replace('\\', '/', substr($file->getPathname(), strlen($this->folder) + 1));
            if (!str_starts_with($path, 'storage/updates/') && !str_starts_with($path, 'storage/cache/')) {
                $files[$path] = (string) hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);
        self::assertArrayHasKey('app/Core/Application.php', $files, 'the shop was read');

        return $files;
    }

    /**
     * Files written under `$folder`, by their path in it.
     *
     * @param array<string, string> $files
     */
    protected function place(string $folder, array $files): void
    {
        foreach ($files as $path => $content) {
            Disk::folder(dirname("{$folder}/{$path}"));
            file_put_contents("{$folder}/{$path}", $content);
        }
    }

    /**
     * The update screen once its run is at `$until`: a step taken after another, each answered with a 200.
     *
     * @return array<string, mixed>
     */
    protected function stepUntil(string $until): array
    {
        for ($steps = 0; $steps < 50; $steps++) {
            $response = $this->postJson('/api/admin/system/update/step');
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $update = $this->screen($response);
            if (($update['run']['step'] ?? null) === $until) {
                return $update;
            }
        }

        self::fail("The update never reached {$until}.");
    }

    /**
     * The update screen an answer carries.
     *
     * @return array<string, mixed>
     */
    protected function screen(ResponseInterface $response): array
    {
        $update = $this->decode($response)['update'] ?? null;

        return is_array($update) ? $update : [];
    }

    /** The version `$minors` minor versions after the shop's (one on: 0.1.1 → 0.2.0). */
    private static function ahead(int $minors): string
    {
        [$major, $minor] = array_map(intval(...), explode('.', self::CURRENT));

        return "{$major}." . ($minor + $minors) . '.0';
    }

    /** The Updater of the test's shop: its folders, its key — the app's own services for the rest. */
    private function updater(): Updater
    {
        $workspace = new Workspace($this->work);

        return new Updater(
            $this->service(Releases::class),
            $this->service(GitHub::class),
            new ReleaseKey($this->keyFile),
            $workspace,
            new AppFolders($this->folder, $workspace->previous()),
            new Maintenance($this->flag),
            $this->service(Upgrades::class),
            $this->service(Installation::class),
            $this->service(Connection::class),
            $this->service(Budget::class),
            // The app's restores and imports, the test's own scheduler's lock.
            new ShopWorks((string) $this->app()->container()->get('shop.works'), $this->schedulerLock, $this->service(Sleeper::class), $this->service(LoggerInterface::class)),
            $this->service(LoggerInterface::class),
            $this->folder,
            $this->routes,
            $this->service(DatabaseVersion::class),
            $this->service(MissingKeys::class),
        );
    }
}

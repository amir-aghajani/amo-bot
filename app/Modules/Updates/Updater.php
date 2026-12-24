<?php

declare(strict_types=1);

namespace App\Modules\Updates;

use App\Core\Application;
use App\Core\Database\DatabaseVersion;
use App\Core\Database\UpgradeFailedException;
use App\Core\Database\UpgradePausedException;
use App\Core\Database\Upgrades;
use App\Core\Exceptions\ShopBusyException;
use App\Core\Exceptions\ValidationException;
use App\Core\Http\Json;
use App\Core\Http\LongRunning;
use App\Core\Installation;
use App\Core\Logging\Redact;
use App\Core\Scheduling\Budget;
use App\Core\Scheduling\ShopHold;
use App\Core\Scheduling\ShopWork;
use App\Core\Scheduling\ShopWorks;
use App\Core\Support\FileLock;
use App\Core\Support\Files;
use App\Modules\Updates\Exceptions\UpdateRefusedException;
use App\Support\Persian;
use App\Support\PhpVersion;
use App\Support\Text;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\BlueprintState;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Database\Schema\ForeignIdColumnDefinition;
use Illuminate\Database\Schema\ForeignKeyDefinition;
use Illuminate\Database\Schema\IndexDefinition;
use Illuminate\Support\Fluent;
use Psr\Log\LoggerInterface;
use Slim\ResponseEmitter;

/**
 * The owner's one-press update, one request per step, since a shared host gives a request half a minute and runs
 * nothing in between: Download (the signed manifest, then the zip), Extract (a slice per request), Preflight (PHP,
 * extensions, whether PHP may swap the app's folders), then Install — the shop held (Maintenance), the folders swapped
 * (AppFolders), the database upgraded (a share of it per request), the version recorded. A failure after the
 * swap takes it back; an install a crash cut short is finished by the next step. The replaced version stays aside for
 * rollback() while the database is unchanged and those files are still the ones in place. Files put in place by hand
 * make an upgrading run of their own. From the swap until the database is at the files' version the shop is held whatever
 * becomes of the work (Http\UpdatingMiddleware), this screen alone answering.
 */
final class Updater
{
    public const NO_KEY = 'این نسخه کلید امضای نسخه‌ها را ندارد و نمی‌تواند نسخه تازه را بررسی کند؛ دستی به‌روز کنید (راهنمای Upgrading).';

    public const NO_SODIUM = 'افزونه sodium روی PHP این هاست فعال نیست و بدون آن امضای نسخه تازه بررسی نمی‌شود؛ از پشتیبانی هاست بخواهید فعالش کند، یا دستی به‌روز کنید (راهنمای Upgrading).';

    public const NO_ZIP = 'افزونه zip روی PHP این هاست فعال نیست و بدون آن بسته نسخه تازه باز نمی‌شود؛ از پشتیبانی هاست بخواهید فعالش کند، یا دستی به‌روز کنید (راهنمای Upgrading).';

    public const CHECKOUT = 'این فروشگاه از یک کپی git اجرا می‌شود؛ آن را با git به‌روز کنید.';

    public const NOT_LATEST = 'این نسخه تازه‌ترین نسخه نیست؛ دوباره بررسی کنید.';

    public const UNDER_WAY = 'یک به‌روزرسانی در جریان است؛ آن را ادامه دهید یا لغو کنید.';

    public const NO_RUN = 'به‌روزرسانی‌ای در جریان نیست.';

    public const CANNOT_CANCEL = 'نصب شروع شده و دیگر لغو نمی‌شود؛ آن را ادامه دهید.';

    public const NOT_DONE = 'به‌روزرسانی تمام‌شده‌ای برای برگرداندن نیست.';

    public const DATABASE_CHANGED = 'این به‌روزرسانی دیتابیس را هم تغییر داده است؛ برگشت به نسخه قبلی فقط با نسخه پشتیبان دیتابیس ممکن است (راهنمای Upgrading).';

    public const NOTHING_KEPT = 'نسخه قبلی دیگر روی هاست نیست و نمی‌شود به آن برگشت.';

    /** The running version is not the one the last update installed (files put in place by hand since): sprintf'd with both. */
    public const NOT_THIS_VERSION = 'نسخه‌ای که الان اجرا می‌شود (%s) همان نسخه‌ای نیست که این به‌روزرسانی نصب کرد (%s)؛ فایل‌های برنامه بعد از آن دستی عوض شده‌اند و برگشت به نسخه قبلی از اینجا ممکن نیست.';

    /** The files are older than the database (an older version put in place by hand): sprintf'd with the files' version and the database's. */
    public const OLDER_THAN_DATABASE = "فایل‌های برنامه از نسخه \u{2068}%1\$s\u{2069} است، ولی دیتابیس فروشگاه برای نسخه \u{2068}%2\$s\u{2069} به‌روز شده؛ احتمالا فایل‌های نسخه قدیمی‌تر روی هاست گذاشته شده است و ممکن است بعضی کارها خطا بدهد. فایل‌های نسخه \u{2068}%2\$s\u{2069} یا تازه‌تر را روی هاست بگذارید. اگر دیتابیس را هم به نسخه قبل برگردانده‌اید، فایل \u{2068}storage/installed.lock\u{2069} همان موقع را هم برگردانید (راهنمای \u{2068}Upgrading\u{2069}).";

    /** The lock is there, but does not say the database's version: sprintf'd with the one its tables look to be at. */
    public const UNREADABLE_LOCK = "فایل \u{2068}storage/installed.lock\u{2069} خوانده نمی‌شود یا نسخه دیتابیس در آن نوشته نشده است، و فروشگاه تا درست شدن آن بسته می‌ماند. فایل را در \u{2068}File Manager\u{2069} هاست باز کنید، هر چه در آن هست پاک کنید و فقط نسخه دیتابیس را بنویسید: \u{2068}%s\u{2069} (این نسخه از روی جدول‌های دیتابیس شما پیدا شده است). بعد این صفحه را تازه کنید (راهنمای \u{2068}Upgrading\u{2069}).";

    public const ZIP_MISMATCH = 'فایل دانلودشده با امضای نسخه جور نیست و نصب نمی‌شود؛ دوباره امتحان کنید.';

    public const NOT_COMPLETE = 'بسته این نسخه کامل نیست؛ نصب نمی‌شود.';

    /** Seconds the zip may take to come down. */
    private const DOWNLOAD_SECONDS = 240;

    /**
     * Seconds of an install's request after which its database upgrades are left for the next one: well within the half
     * minute a web server may give a request, one statement more (an index on a large table) included.
     */
    private const INSTALL_SECONDS = 15;

    /** The most the manifest and its signature may weigh. */
    private const MANIFEST_BYTES = 65536;
    private const SIGNATURE_BYTES = 1024;

    /** Free disk a release needs, in times its zip: the zip, the release unpacked, and room. */
    private const ROOM = 4;

    /** Files every unpacked release must have: the autoloader, the boot, the front controller, the version. */
    private const RELEASE_FILES = ['vendor/autoload.php', 'bootstrap/app.php', 'public/index.php', 'app/Core/Application.php'];

    /**
     * Classes the swapping request still runs after the swap (the rest of the install or rollback, and the answer),
     * loaded before it: loaded afterwards, they would come from the other version's files.
     */
    private const LOADED_BEFORE_THE_SWAP = [
        AppFolders::class, Disk::class, UpdateRun::class, UpdateStep::class, Release::class, Maintenance::class,
        UpdateRefusedException::class, ValidationException::class, Installation::class, Upgrades::class,
        UpgradeFailedException::class, UpgradePausedException::class, LongRunning::class, Redact::class, ShopHold::class, FileLock::class, Json::class, ResponseEmitter::class,
        Blueprint::class, BlueprintState::class, ColumnDefinition::class, ForeignIdColumnDefinition::class,
        ForeignKeyDefinition::class, IndexDefinition::class, Fluent::class, Text::class, Persian::class,
    ];

    public function __construct(
        private readonly Releases $releases,
        private readonly GitHub $gitHub,
        private readonly ReleaseKey $key,
        private readonly Workspace $workspace,
        private readonly AppFolders $folders,
        private readonly Maintenance $maintenance,
        private readonly Upgrades $upgrades,
        private readonly Installation $installation,
        private readonly Connection $db,
        private readonly Budget $budget,
        /** No restore or import runs while an install swaps the app's files, nor does the scheduler. */
        private readonly ShopWorks $works,
        private readonly LoggerInterface $logger,
        /** The app's folder (Application::basePath()): its database/upgrades are the ones that run. */
        private readonly string $app,
        /** The router's table (Core\Http\RouteCache's folder). */
        private readonly string $routes,
        /** What the database holds, should the lock say otherwise or nothing. */
        private readonly DatabaseVersion $tables,
        /** The keys the last upgrades could not give a table back. */
        private readonly MissingKeys $missing,
    ) {}

    /**
     * The update screen: the running version, the newest release and when it was read, whether it is available, what
     * blocks a self-update, and the current or last run.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return $this->answer($this->releases->latest(), $this->run());
    }

    /**
     * Read the newest release from GitHub now (the owner's «بررسی دوباره»).
     *
     * @return array<string, mixed>
     * @throws UpdateRefusedException when GitHub does not answer
     */
    public function check(): array
    {
        $this->releases->check();

        return $this->status();
    }

    /**
     * Begin updating to `$version`, the newest release; its first step is the next request's.
     *
     * @return array<string, mixed>
     * @throws ValidationException when `$version` is not the newest release, newer than the shop's
     * @throws UpdateRefusedException when an update is under way, or the shop cannot update itself
     */
    public function start(string $version): array
    {
        $lock = $this->workspace->lock();
        try {
            if ($this->run()?->step->isUnderWay()) {
                throw UpdateRefusedException::busy(self::UNDER_WAY);
            }
            $this->requireReadableLock();
            $release = $this->releases->latest()['release'];
            if ($release === null || $release->version !== $version || !$release->isNewer()) {
                throw ValidationException::on('version', self::NOT_LATEST);
            }
            $blocker = $this->blocker($release);
            if ($blocker !== null) {
                throw UpdateRefusedException::refused($blocker);
            }
            $this->workspace->save(UpdateRun::begin($version, Application::VERSION));
            $this->logger->info('The owner began updating AmoBot {from} to {version}.', ['from' => Application::VERSION, 'version' => $version]);
        } finally {
            $lock->release();
        }

        return $this->status();
    }

    /**
     * Take the run's next step, or as much of it as this request has time for. With `$pauses` false an install's database
     * upgrades are run to their end: for a caller nobody can reach again until they are (the bot, held with the shop).
     *
     * @return array<string, mixed>
     * @throws UpdateRefusedException when the step is refused: said, and kept with the run for the screen
     */
    public function step(bool $pauses = true): array
    {
        $lock = $this->workspace->lock();
        try {
            $this->requireReadableLock();
            $run = $this->run();
            if ($run === null || !$run->step->isUnderWay()) {
                throw UpdateRefusedException::refused(self::NO_RUN);
            }
            // Read before the step: once an install swapped the app's files, nothing more of them is loaded.
            $latest = $this->releases->latest();
            try {
                $run = match ($run->step) {
                    UpdateStep::Download => $this->download($run),
                    UpdateStep::Extract => $this->extract($run),
                    UpdateStep::Preflight => $this->preflight($run),
                    default => $this->install($run, $pauses),
                };
            } catch (UpdateRefusedException $e) {
                $this->logger->warning('Updating AmoBot to {version} was refused at {step}: {message}', ['version' => $run->version, 'step' => $run->step->value, 'message' => $e->getMessage()]);
                // The run as its step last saved it: an install's records what it did before it was refused. Never another
                // run's: the one for files put in place by hand is saved first here, over the last update's.
                $kept = $this->workspace->run();
                $this->workspace->save(($kept !== null && $kept->version === $run->version && $kept->step === $run->step ? $kept : $run)->refused($e->getMessage()));

                throw $e;
            }
            $this->workspace->save($run);
        } finally {
            $lock->release();
        }

        return $this->answer($latest, $run);
    }

    /**
     * Cancel a run before its install began, deleting what it fetched and unpacked.
     *
     * @return array<string, mixed>
     * @throws UpdateRefusedException when there is none, or its install began
     */
    public function cancel(): array
    {
        $lock = $this->workspace->lock();
        try {
            $run = $this->workspace->run();
            if ($run === null || !$run->isCancellable()) {
                throw UpdateRefusedException::refused($run !== null && $run->step->isUnderWay() ? self::CANNOT_CANCEL : self::NO_RUN);
            }
            $this->workspace->forget();
            $this->discardDownloads();
            $this->logger->info('The owner cancelled updating AmoBot to {version}.', ['version' => $run->version]);
        } finally {
            $lock->release();
        }

        return $this->status();
    }

    /**
     * Put back the version the last update replaced — while it is kept, the update changed nothing of the database
     * (only a backup takes that back), and the app's files in place are still the version it installed (running()): a run
     * left from before files were put in place by hand would put an older version back over a newer one.
     *
     * @return array<string, mixed>
     * @throws UpdateRefusedException when it may not be taken back, or could not be
     */
    public function rollback(): array
    {
        $lock = $this->workspace->lock();
        try {
            $run = $this->workspace->run();
            if ($run === null || $run->step !== UpdateStep::Done) {
                throw UpdateRefusedException::refused(self::NOT_DONE);
            }
            if ($run->version !== $this->running()) {
                throw UpdateRefusedException::refused(sprintf(self::NOT_THIS_VERSION, $this->running(), $run->version));
            }
            if ($run->upgraded !== []) {
                throw UpdateRefusedException::refused(self::DATABASE_CHANGED);
            }
            if ($run->paths === [] || !$this->folders->kept()) {
                throw UpdateRefusedException::refused(self::NOTHING_KEPT);
            }

            $latest = $this->releases->latest();
            $hold = $this->takeTheShop();
            try {
                $this->loadWhatTheSwapNeeds();
                $this->logger->info('Taking AmoBot {version} back to {from}.', ['version' => $run->version, 'from' => $run->from]);
                $this->holdTheShop();
                $release = $this->workspace->release($run->version);
                try {
                    $this->folders->restore($release, $run->paths);
                    $this->installation->moveTo($run->from);
                } catch (\Throwable $e) {
                    $this->logger->error('Taking AmoBot {version} back failed: {message}', ['version' => $run->version, 'message' => $e->getMessage(), 'exception' => $e]);
                    $this->putBack(fn() => $this->folders->install($release, $run->paths), $run->version);
                    $this->forgetCompiledCode();
                    $this->maintenance->release();

                    throw UpdateRefusedException::refused(sprintf('برگشت به نسخه قبلی انجام نشد (%s)؛ فروشگاه روی نسخه %s ماند.', self::reason($e), $run->version));
                }
                $this->forgetCompiledCode();
                $this->maintenance->release();
                $run = $run->over(UpdateStep::RolledBack);
                $this->workspace->save($run);
                $this->logger->info('The owner took AmoBot {version} back to {from}.', ['version' => $run->version, 'from' => $run->from]);
                $this->discardDownloads();
            } finally {
                $hold->release();
            }
        } finally {
            $lock->release();
        }

        return $this->answer($latest, $run);
    }

    /**
     * Download: the manifest and its signature, verified against the release key, then the zip, checked against the
     * manifest. What an earlier run left goes first, except the version the last update replaced.
     */
    private function download(UpdateRun $run): UpdateRun
    {
        if (!$this->workspace->clear(['previous'], $this->budget->deadline())) {
            return $run;
        }
        foreach ([Release::MANIFEST => self::MANIFEST_BYTES, Release::SIGNATURE => self::SIGNATURE_BYTES] as $name => $bytes) {
            $this->gitHub->download($run->version, $name, $this->workspace->download($name), $bytes, self::DOWNLOAD_SECONDS);
        }
        $manifest = $this->manifest($run->version);

        $room = $manifest->size * self::ROOM;
        $free = $this->workspace->freeSpace();
        if ($free !== null && $free < $room) {
            throw UpdateRefusedException::refused(sprintf('فضای خالی هاست برای نسخه تازه کافی نیست (دست‌کم %d مگابایت لازم است)؛ جا باز کنید و دوباره امتحان کنید.', (int) ceil($room / 1048576)));
        }

        $zip = $this->workspace->download($manifest->file);
        $this->gitHub->download($run->version, $manifest->file, $zip, $manifest->size, self::DOWNLOAD_SECONDS);
        $this->checkZip($zip, $manifest);

        return $run->at(UpdateStep::Extract);
    }

    /**
     * Extract: the zip, checked again with every entry's path (Package::check()), unpacked a slice per request; then the
     * whole release checked. Files that are gone — an earlier try found them changed and deleted them — are fetched again.
     */
    private function extract(UpdateRun $run): UpdateRun
    {
        foreach ([Release::MANIFEST, "amobot-{$run->version}.zip"] as $name) {
            if (!is_file($this->workspace->download($name))) {
                return $run->at(UpdateStep::Download);
            }
        }

        $manifest = $this->manifest($run->version);
        $zip = $this->workspace->download($manifest->file);
        $package = new Package($zip, $manifest);
        if ($run->entry === 0) {
            $this->checkZip($zip, $manifest);
            $package->check();
            // What an earlier try unpacked.
            if (!$this->workspace->clear(['previous', 'download'], $this->budget->deadline())) {
                return $run;
            }
        }

        $release = $this->workspace->release($run->version);
        $next = $package->extract($release, $run->entry, $this->budget->deadline());
        if ($next < $package->count()) {
            return $run->unpacked($next, intdiv($next * 100, $package->count()));
        }

        $version = Application::versionIn($release);
        $missing = array_filter([...$manifest->paths, ...self::RELEASE_FILES], static fn(string $path): bool => !file_exists("{$release}/{$path}"));
        if ($missing !== [] || $version !== $manifest->version) {
            throw UpdateRefusedException::refused(self::NOT_COMPLETE);
        }

        return $run->at(UpdateStep::Preflight);
    }

    /**
     * Preflight: the release's PHP and extensions, and whether PHP may swap the app's paths (its own to change, on one
     * file system). The version the last update replaced is deleted now.
     */
    private function preflight(UpdateRun $run): UpdateRun
    {
        $manifest = $this->manifest($run->version);
        $blocker = $this->hostBlocker($manifest->paths);
        if ($blocker !== null) {
            throw UpdateRefusedException::refused($blocker);
        }
        $php = PhpVersion::host();
        if (version_compare($php, $manifest->php, '<')) {
            throw UpdateRefusedException::refused(sprintf('نسخه %s دست‌کم PHP %s می‌خواهد و PHP این هاست %s است؛ نسخه PHP را از تنظیمات هاست بالا ببرید.', $run->version, $manifest->php, $php));
        }
        // A release of the host's PHP branch with security holes the release names closed (PhpVersion): never installed on.
        if (!PhpVersion::isSafe($php, $manifest->phpMinimums)) {
            throw UpdateRefusedException::refused(sprintf('PHP این هاست (%s) حفره امنیتی دارد و نسخه %s روی آن نصب نمی‌شود؛ از تنظیمات هاست PHP را به %s یا بالاتر ببرید.', $php, $run->version, PhpVersion::required($php, $manifest->phpMinimums)));
        }
        $missing = array_values(array_filter($manifest->extensions, static fn(string $extension): bool => !extension_loaded($extension)));
        if ($missing !== []) {
            throw UpdateRefusedException::refused(sprintf('نسخه %s افزونه‌های %s را می‌خواهد که روی PHP این هاست فعال نیست؛ از پشتیبانی هاست بخواهید فعالشان کند.', $run->version, implode('، ', $missing)));
        }

        if (!$this->workspace->clear(['download', $run->version], $this->budget->deadline())) {
            return $run;
        }
        if (!$this->folders->renames()) {
            throw UpdateRefusedException::refused('PHP نمی‌تواند پوشه‌های برنامه را جابه‌جا کند: پوشه storage روی دیسک دیگری است، یا اجازه نوشتن در پوشه برنامه نیست؛ دستی به‌روز کنید (راهنمای Upgrading).');
        }

        return $run->at(UpdateStep::Install);
    }

    /**
     * Install: refuse while a restore or an import runs, wait for and hold off the scheduler, hold the shop, swap the
     * paths, run the upgrades, record the version, open the shop — or take the swap back if anything after it fails. Upgrades
     * longer than INSTALL_SECONDS are left for the next request between two of their batches (`$pauses`), the shop held
     * meanwhile by its database's version; an install a crash cut short is finished the same way, skipping the checks it passed.
     */
    private function install(UpdateRun $run, bool $pauses): UpdateRun
    {
        $until = $pauses ? Budget::now() + LongRunning::share(self::INSTALL_SECONDS) : null;
        $paths = $run->paths;
        if (!$run->installing) {
            $paths = $this->manifest($run->version)->paths;
            $blocker = $this->hostBlocker($paths);
            if ($blocker !== null) {
                throw UpdateRefusedException::refused($blocker);
            }
        }

        $hold = $this->takeTheShop();
        try {
            $this->loadWhatTheSwapNeeds();
            // Said before the swap: the log's own classes are loaded from the files in place too.
            $this->logger->info('Installing AmoBot {version} in place of {from}.', ['version' => $run->version, 'from' => $run->from]);
            $this->holdTheShop();
            try {
                $run = $run->installing(true, $paths);
                $this->workspace->save($run);
            } catch (UpdateRefusedException $e) {
                $this->maintenance->release();

                throw $e;
            }
            $release = $this->workspace->release($run->version);
            try {
                $this->folders->install($release, $paths);
                $this->forgetCompiledCode();
                $from = $this->installation->version() ?? throw new \RuntimeException('storage/installed.lock does not say the version the database is at.');
                $done = $this->upgrades->run("{$this->app}/database/upgrades", $from, $run->version, function (string $version) use (&$run): void {
                    $this->installation->moveTo($version);
                    $run = $run->upgraded($version);
                    $this->workspace->save($run);
                }, $this->maintenance->keep(...), $until === null ? null : static function (?int $percent) use (&$run, $until): bool {
                    $run = $run->upgradedTo($percent ?? $run->progress);

                    return Budget::now() >= $until;
                });
                if ($done) {
                    $this->installation->moveTo($run->version);
                }
            } catch (\Throwable $e) {
                throw $this->takeBack($run, $release, $e);
            }
            $this->maintenance->release();
            if (!$done) {
                $this->logger->info('Upgrading the database to AmoBot {version} goes on in the next request.', ['version' => $run->version]);

                return $run;
            }
            $this->logger->info('AmoBot {version} is installed in place of {from}.', ['version' => $run->version, 'from' => $run->from]);
            $run = $run->over(UpdateStep::Done);
            $this->workspace->save($run);
            $this->discardDownloads();

            return $run;
        } finally {
            $hold->release();
        }
    }

    /**
     * Take back an install that failed after its swap: the old paths restored (as far as possible) and the shop open.
     * The refusal says what failed and what the shop runs now.
     */
    private function takeBack(UpdateRun $run, string $release, \Throwable $failure): UpdateRefusedException
    {
        $this->logger->error('Installing AmoBot {version} failed: {message}', ['version' => $run->version, 'message' => $failure->getMessage(), 'exception' => $failure]);
        $restored = $this->putBack(fn() => $this->folders->restore($release, $run->paths), $run->version);
        $this->forgetCompiledCode();
        $this->maintenance->release();
        try {
            // Put back, the next try installs anew; not — or with nothing to put back (files put in place by hand) —, it
            // finishes this one.
            $this->workspace->save($run->installing(!$restored || $run->paths === [], $run->paths));
        } catch (UpdateRefusedException $e) {
            $this->logger->warning('The update\'s run was not kept: {message}', ['message' => $e->getMessage()]);
        }

        $what = $failure instanceof UpgradeFailedException
            ? sprintf('به‌روزرسانی دیتابیس به نسخه %s انجام نشد: %s.', $failure->version, self::reason($failure->getPrevious() ?? $failure))
            : sprintf('نصب نسخه %s انجام نشد: %s.', $run->version, self::reason($failure));
        $then = match (true) {
            !$restored => ' نسخه قبلی هم کامل برنگشت؛ پوشه‌های آن در storage/updates/previous است (راهنمای Upgrading).',
            $run->paths === [] => ' دوباره امتحان کنید.',
            default => sprintf(' فایل‌های برنامه به نسخه %s برگشت؛ دوباره امتحان کنید.', $run->from),
        };

        return UpdateRefusedException::refused($what . $then);
    }

    /**
     * Run `$work` (putting the app's paths back), logging a failure as critical; whether it went.
     *
     * @param \Closure(): void $work
     */
    private function putBack(\Closure $work, string $version): bool
    {
        try {
            $work();

            return true;
        } catch (\Throwable $e) {
            $this->logger->critical('Putting the app\'s files back after AmoBot {version} failed: {message} — the version they replaced is in storage/updates/previous.', ['version' => $version, 'message' => $e->getMessage(), 'exception' => $e]);

            return false;
        }
    }

    /**
     * The current or last run — or, when the files are newer than the database (put in place by hand, or a lost run),
     * an upgrading run for the upgrades they wait for; none while nobody can say where the database is (UNREADABLE_LOCK).
     */
    private function run(): ?UpdateRun
    {
        $run = $this->workspace->run();
        $database = $this->databaseVersion();
        if ($database === null) {
            return null;
        }
        $finishing = $run !== null && $run->version === Application::VERSION && $run->step === UpdateStep::Install;

        return version_compare($database, Application::VERSION, '<') && !$finishing ? UpdateRun::upgrading(Application::VERSION, $database) : $run;
    }

    /**
     * The version the lock says the database is at. One that says the code's is held to the tables: a database that lacks
     * what an upgrade since adds (an older copy imported beside a newer lock, an update that ran no upgrade) is recorded at
     * the version it is really at — so the shop is held, and its upgrades offered, as after any update cut short. Asked as
     * the owner opens the screen (the dashboard asks it too), never by a customer's request.
     */
    private function databaseVersion(): ?string
    {
        $version = $this->installation->version();
        $really = $version === Application::VERSION ? $this->tables->shortOf($version) : null;
        if ($really === null) {
            return $version;
        }
        $this->logger->error('storage/installed.lock says the database is at {version}, but it lacks what an upgrade since {really} adds: its upgrades run from there.', ['version' => $version, 'really' => $really]);
        try {
            $this->installation->moveTo($really);
        } catch (\RuntimeException $e) {
            $this->logger->critical('storage/installed.lock could not be set right: {message}', ['message' => $e->getMessage()]);

            return $version;
        }

        return $really;
    }

    /** @throws UpdateRefusedException while the lock does not say the database's version: nothing runs on a guess */
    private function requireReadableLock(): void
    {
        if ($this->installation->version() === null) {
            throw UpdateRefusedException::refused(sprintf(self::UNREADABLE_LOCK, $this->tables->read()));
        }
    }

    /**
     * @param array{release: Release|null, checked_at: int|null} $latest
     * @return array<string, mixed>
     */
    private function answer(array $latest, ?UpdateRun $run): array
    {
        $release = $latest['release'];
        // Under way, or just installed — by the code still answering, before the page reloads on the new one.
        $taken = $run !== null && ($run->step->isUnderWay() || ($run->step === UpdateStep::Done && $run->version === $release?->version));

        return [
            'current' => Application::VERSION,
            'latest' => $release?->present(),
            'checked_at' => $latest['checked_at'] === null ? null : gmdate(DATE_ATOM, $latest['checked_at']),
            'available' => $release !== null && $release->isNewer() && !$taken,
            'blocker' => $this->blocker($release),
            // One taken back after some of its upgrades went leaves this too: its own card says what to press.
            'mismatch' => $run?->step->isUnderWay() ? null : $this->mismatch(),
            'missing_keys' => $run?->step->isUnderWay() ? null : $this->missing->said(),
            'run' => $run?->present($run->step === UpdateStep::Done && $run->version === $this->running() && $run->upgraded === [] && $run->paths !== [] && $this->folders->kept()),
        ];
    }

    /**
     * The version the app's files in place are (their Application::VERSION), which every request from now on runs — the
     * one this request loaded when they cannot be read.
     */
    private function running(): string
    {
        return Application::versionIn($this->app) ?? Application::VERSION;
    }

    /**
     * What is wrong when the lock does not say where the database is — the shop is held until it does —, or when the files
     * in place are older than the database — the shop goes on, since nothing here can bring them together —; null when
     * neither is so. Asked of the files, not of this request's code: one that has just installed
     * an update still runs the version before.
     */
    private function mismatch(): ?string
    {
        [$files, $database] = [$this->running(), $this->installation->version()];
        if ($database === null) {
            return sprintf(self::UNREADABLE_LOCK, $this->tables->read());
        }

        return version_compare($database, $files, '>') ? sprintf(self::OLDER_THAN_DATABASE, $files, $database) : null;
    }

    /** What blocks a self-update to `$release`: the host, or a release without its signed files. */
    private function blocker(?Release $release): ?string
    {
        return $this->hostBlocker(Manifest::ESSENTIAL)
            ?? ($release !== null && $release->isNewer() && !$release->isInstallable()
                ? sprintf('نسخه %s فایل‌های امضاشده لازم برای به‌روزرسانی از پنل را ندارد؛ دستی به‌روز کنید (راهنمای Upgrading).', $release->version)
                : null);
    }

    /**
     * What blocks a self-update whatever the release: no release key, no sodium or zip, a git checkout, or `$paths` PHP
     * may not change.
     *
     * @param list<string> $paths
     */
    private function hostBlocker(array $paths): ?string
    {
        $unchangeable = $this->folders->unchangeable($paths);

        return match (true) {
            !$this->key->exists() => self::NO_KEY,
            !function_exists('sodium_crypto_sign_verify_detached') => self::NO_SODIUM,
            !class_exists(\ZipArchive::class) => self::NO_ZIP,
            $this->folders->isCheckout() => self::CHECKOUT,
            $unchangeable !== null => sprintf(
                'PHP اجازه عوض کردن فایل‌های برنامه (%s) را ندارد؛ از پشتیبانی هاست بخواهید PHP را با حساب خود شما اجرا کند، یا دستی به‌روز کنید (راهنمای Upgrading).',
                $unchangeable === '.' ? 'پوشه برنامه' : $unchangeable,
            ),
            default => null,
        };
    }

    /**
     * The fetched manifest, once its signature verifies and it is `$version`'s; otherwise both files are deleted, so
     * nothing unsigned is kept.
     *
     * @throws UpdateRefusedException
     */
    private function manifest(string $version): Manifest
    {
        try {
            return Manifest::verified(
                Files::read($this->workspace->download(Release::MANIFEST)) ?? '',
                Files::read($this->workspace->download(Release::SIGNATURE)) ?? '',
                $this->key,
                $version,
            );
        } catch (UpdateRefusedException $e) {
            $this->logger->warning('The manifest of AmoBot {version} was refused: {message}', ['version' => $version, 'message' => $e->getMessage()]);
            $this->discardDownloads();

            throw $e;
        }
    }

    /**
     * Check the zip's size and sha256 against the manifest, deleting it on a mismatch.
     *
     * @throws UpdateRefusedException
     */
    private function checkZip(string $zip, Manifest $manifest): void
    {
        clearstatcache(true, $zip);
        if (!is_file($zip) || filesize($zip) !== $manifest->size || !hash_equals($manifest->sha256, (string) hash_file('sha256', $zip))) {
            Files::delete($zip);

            throw UpdateRefusedException::refused(self::ZIP_MISMATCH);
        }
    }

    /** Delete what the run fetched and unpacked, as much as the time allows; the next run clears the rest. */
    private function discardDownloads(): void
    {
        try {
            $this->workspace->clear(['previous'], $this->budget->deadline());
        } catch (UpdateRefusedException $e) {
            $this->logger->warning('The update\'s downloads were not cleared: {message}', ['message' => $e->getMessage()]);
        }
    }

    /**
     * The shop held for the swap: no restore, no import and no scheduled run meanwhile.
     *
     * @throws UpdateRefusedException while one of them runs
     */
    private function takeTheShop(): ShopHold
    {
        try {
            return $this->works->take(ShopWork::Install);
        } catch (ShopBusyException $e) {
            throw UpdateRefusedException::busy($e->getMessage());
        }
    }

    /**
     * Hold the shop while the app's files are swapped.
     *
     * @throws UpdateRefusedException when the flag cannot be written: nothing is swapped then
     */
    private function holdTheShop(): void
    {
        try {
            $this->maintenance->hold();
        } catch (\RuntimeException) {
            throw UpdateRefusedException::refused(Maintenance::UNWRITABLE);
        }
    }

    /** Load LOADED_BEFORE_THE_SWAP and the schema builder while the files are still this version's. */
    private function loadWhatTheSwapNeeds(): void
    {
        foreach (self::LOADED_BEFORE_THE_SWAP as $class) {
            class_exists($class);
        }
        // The schema builder an upgrade gets, with its grammar.
        $this->db->getSchemaBuilder();
    }

    /** Forget the replaced code: the router's cached table and the opcode cache (where opcache.restrict_api allows). */
    private function forgetCompiledCode(): void
    {
        clearstatcache(true);
        foreach (Files::in($this->routes, '.php', 'routes-') as $table) {
            Files::delete($table);
        }
        if (function_exists('opcache_reset') && Files::mayUseOpcache()) {
            opcache_reset();
        }
    }

    /** A failure's first line for the owner, redacted and at most 300 characters. */
    private static function reason(\Throwable $e): string
    {
        $line = trim((string) strtok($e->getMessage(), "\n"));

        return mb_strimwidth(Redact::text($line !== '' ? $line : $e::class), 0, 300, '…');
    }
}

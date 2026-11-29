<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Core\Database\Upgrades;
use App\Core\Security\Encrypter;
use App\Modules\Backups\BackupReader;
use App\Modules\Backups\Backups;
use App\Modules\Backups\BackupScope;
use App\Modules\Backups\BackupWriter;
use App\Modules\Backups\Restorer;
use App\Modules\Backups\Tasks\SendBackupsTask;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\DefaultTutorials;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Modules\Tutorials\Support\Limits;
use Illuminate\Database\Connection;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\DatabaseTestCase;

/**
 * «آموزش» and the backups: a file made before it (0.8.0–0.11.0) holds none of its tables, so its restore leaves the
 * scope's devices, guides, media and files as they are (those of a shop the file does not bring back aside), and the
 * 0.11.1 upgrade run again after it gives no shop the defaults again — one that emptied its «آموزش» on purpose keeps it
 * empty —; a file made since holds them even empty, and its restore replaces them; and a restore — its rows replacing
 * the scope's while the guides' files stay on the host (they are in no backup) — puts aside the files of the scope no
 * restored row names (restoring the state kept before it brings them back) and deletes the half-written ones left over
 * an hour, touching nothing else: another shop's folder, a name the folder never writes; a row whose file is gone keeps
 * naming it (put back by hand, it shows again) and an agent's quota counts the files on the host alone. The daily sweep
 * does the same, and deletes what it put aside once no state kept from before a restore can name it.
 */
final class TutorialsRestoreTest extends DatabaseTestCase
{
    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00a-picture";
    private const JPEG_2 = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00another-picture-since";

    public function testTheUpgradeRunAgainLeavesAShopThatEmptiedItsTutorialsEmpty(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, function (): void {
            $this->service(DefaultTutorials::class)->seed();
            TutorialPlatform::query()->get()->each->delete();
        });
        $main = TutorialPlatform::query()->count();

        (new Upgrades($this->service(Connection::class)))->run($this->app()->basePath('database/upgrades'), '0.11.0', '0.11.1', static fn(string $version) => null);

        self::assertSame(0, CurrentBot::run($bot, static fn(): int => TutorialPlatform::query()->count()), 'the agent\'s emptied list stays empty');
        self::assertSame($main, TutorialPlatform::query()->count(), 'the main shop\'s as it was');
    }

    /**
     * The owner updated to 0.11.1, built the shop's «آموزش» and uploaded its videos, then restores yesterday's (0.11.0)
     * backup: the file holds none of its tables, so they stay as they are — rows and files —, the rest restored.
     */
    public function testAShopsRestoreOfAFileMadeBeforeTutorialsKeepsItsTutorialsAndFiles(): void
    {
        $bot = $this->agentBot();
        $path = $this->beforeTutorials($this->backup(BackupScope::shop($bot->id)));
        [$file, $tree] = CurrentBot::run($bot, function (): array {
            $this->service(DefaultTutorials::class)->seed();
            $file = $this->path($this->upload(self::JPEG));
            TutorialPlatform::query()->create(['name' => '📺 تلویزیون', 'kind' => 'tv', 'sort' => 9]);

            return [$file, $this->tree()];
        });
        $main = $this->tree();
        $since = CurrentBot::run($bot, fn() => $this->customer(['telegram_id' => 777_001]));

        $restored = $this->restore($path);

        self::assertArrayNotHasKey('tutorial_platforms', $restored);
        self::assertFalse(CurrentBot::run($bot, static fn(): bool => $since::query()->whereKey($since->id)->exists()), 'the rest as the file has it');
        self::assertSame($tree, CurrentBot::run($bot, fn(): array => $this->tree()), 'its «آموزش» as it was: the upgrade run again adds nothing');
        self::assertFileExists($file, 'and its files');
        self::assertSame($main, $this->tree(), 'the main shop\'s untouched');
    }

    /**
     * The same for the whole installation: every shop's «آموزش» stays as it is — but a shop made since, which the file does
     * not bring back, loses its rows with it (no row names a bot that is not there) and its files go with the sweep.
     */
    public function testTheWholeInstallationsRestoreOfAFileMadeBeforeTutorialsKeepsThemAll(): void
    {
        $bot = $this->agentBot();
        $path = $this->beforeTutorials($this->backup(BackupScope::installation()));
        [$agentFile, $agentTree] = CurrentBot::run($bot, function (): array {
            $this->service(DefaultTutorials::class)->seed();

            return [$this->path($this->upload(self::JPEG)), $this->tree()];
        });
        $mainFile = $this->path($this->upload(self::JPEG_2));
        $mainTree = $this->tree();
        $gone = $this->agentBot($this->agent(overrides: ['telegram_id' => 9_002, 'username' => 'since']), overrides: ['token' => '888001:shop-since-token', 'telegram_id' => 888001, 'username' => 'since_shop_bot']);
        $goneFile = CurrentBot::run($gone, function (): string {
            $this->service(DefaultTutorials::class)->seed();

            return $this->path($this->upload(self::JPEG));
        });

        $this->restore($path);

        self::assertSame($mainTree, $this->tree());
        self::assertSame($agentTree, CurrentBot::run($bot, fn(): array => $this->tree()));
        self::assertFileExists($mainFile);
        self::assertFileExists($agentFile);
        self::assertNull(Bot::query()->find($gone->id), 'the shop made since is not in the file');
        self::assertSame(0, TutorialPlatform::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('bot_id', $gone->id)->count(), 'nor its devices');
        self::assertSame(0, TutorialMedia::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('bot_id', $gone->id)->count());
        self::assertFileDoesNotExist($goneFile);
        foreach (['tutorial_platforms', 'tutorial_guides', 'tutorial_media'] as $table) {
            self::assertSame([], $this->db()->select('PRAGMA foreign_key_check(' . self::sqlTable($table) . ')'), "every key of {$table} holds");
        }
    }

    /** A file made since «آموزش» holds its tables even empty: the shop's are replaced by them — none. */
    public function testARestoreOfAFileWithEmptyTutorialsEmptiesTheShops(): void
    {
        $bot = $this->agentBot();
        $path = $this->backup(BackupScope::shop($bot->id));
        $file = CurrentBot::run($bot, function (): string {
            $this->service(DefaultTutorials::class)->seed();

            return $this->path($this->upload(self::JPEG));
        });

        $restored = $this->restore($path);

        self::assertSame(0, $restored['tutorial_platforms']);
        self::assertSame(0, CurrentBot::run($bot, static fn(): int => TutorialPlatform::query()->count()));
        self::assertFileDoesNotExist($file, 'no restored row names it');
    }

    public function testAShopsRestoreDeletesItsFilesNoRestoredRowNamesAndNothingElse(): void
    {
        $bot = $this->agentBot();
        $kept = CurrentBot::run($bot, function (): TutorialMedia {
            $this->service(DefaultTutorials::class)->seed();

            return $this->upload(self::JPEG);
        });
        $mainFile = $this->path($this->upload(self::JPEG));
        $path = $this->backup(BackupScope::shop($bot->id));
        $since = CurrentBot::run($bot, fn(): TutorialMedia => $this->upload(self::JPEG_2));
        [$keptFile, $sinceFile] = [$this->path($kept), $this->path($since)];
        $folder = dirname($keptFile);
        file_put_contents($oldPart = $folder . '/.' . str_repeat('a', 32) . '.part', 'half');
        touch($oldPart, time() - 7200);
        file_put_contents($oldDownload = $folder . '/.' . str_repeat('b', 32) . '.part.0123abcd.part', 'half');
        touch($oldDownload, time() - 7200);
        file_put_contents($youngPart = $folder . '/.' . str_repeat('c', 32) . '.part', 'being written');
        file_put_contents($other = $folder . '/notes.txt', 'not the folder\'s');
        self::assertSame(strlen(self::JPEG) + strlen(self::JPEG_2), CurrentBot::run($bot, fn(): int => $this->service(TutorialFiles::class)->usage()));

        $this->restore($path);

        self::assertFileExists($keptFile, 'a restored row\'s file stays');
        self::assertFileDoesNotExist($sinceFile, 'one no restored row names goes');
        self::assertFileExists($folder . '/.swept/' . basename($sinceFile), 'put aside: a state kept from before the restore names it');
        self::assertFileDoesNotExist($oldPart, 'a write left over an hour ago goes');
        self::assertFileDoesNotExist($oldDownload, 'a download\'s too');
        self::assertFileExists($youngPart, 'one being written stays');
        self::assertFileExists($other, 'a name the folder never writes is not touched');
        self::assertFileExists($mainFile, 'another shop\'s folder is not touched');
        self::assertSame(strlen(self::JPEG) + strlen(self::JPEG_2), CurrentBot::run($bot, fn(): int => $this->service(TutorialFiles::class)->usage()), 'what the quota counts is what the disk holds: the file put aside too, until it goes');
    }

    public function testTheWholeInstallationsRestoreSweepsEveryShopsFolder(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, fn() => $this->service(DefaultTutorials::class)->seed());
        $kept = $this->path($this->upload(self::JPEG));
        $path = $this->backup(BackupScope::installation());
        $mainSince = $this->path($this->upload(self::JPEG_2));
        $agentSince = CurrentBot::run($bot, fn(): string => $this->path($this->upload(self::JPEG_2)));
        // A shop gone since the backup: its folder's files are no row's either.
        $gone = $this->agentBot($this->agent(overrides: ['telegram_id' => 9_001, 'username' => 'gone']), overrides: ['token' => '888000:gone-shop-token', 'telegram_id' => 888000, 'username' => 'gone_shop_bot']);
        $goneFile = CurrentBot::run($gone, function (): string {
            $this->service(DefaultTutorials::class)->seed();

            return $this->path($this->upload(self::JPEG));
        });

        $this->restore($path);

        self::assertFileExists($kept);
        self::assertFileDoesNotExist($mainSince);
        self::assertFileDoesNotExist($agentSince);
        self::assertNull(Bot::query()->find($gone->id), 'the shop is not in the file');
        self::assertFileDoesNotExist($goneFile);
    }

    /**
     * Taking a restore back with the state kept from before it brings its files back too: the restore put aside the files
     * no restored row named, and the kept state's restore puts back each one its rows name.
     */
    public function testTakingARestoreBackBringsItsFilesBackToo(): void
    {
        $before = $this->backup(BackupScope::installation());
        $item = $this->upload(self::JPEG);
        $file = $this->path($item);
        $keptState = $this->backup(BackupScope::installation()); // what Backups::restore() keeps first

        $this->restore($before);
        self::assertFileDoesNotExist($file, 'no restored row names it');
        self::assertNull(TutorialMedia::query()->find($item->id));

        $this->restore($keptState);
        $back = TutorialMedia::query()->findOrFail($item->id);
        self::assertTrue($this->service(TutorialFiles::class)->has($back), 'the row and its file are back');
        self::assertSame(self::JPEG, file_get_contents($file));
        self::assertFileDoesNotExist(dirname($file) . '/.swept/' . basename($file));
    }

    /**
     * A restore on a host without the files (or a file gone by hand): its rows keep naming their files — put back with the
     * host's File Manager, they show again —, the sweep leaves them so, and an agent's quota counts only the files on the
     * host meanwhile: 299 MB of rows with no file leave room for a 2 MB upload.
     */
    public function testARowWhoseFileIsGoneKeepsNamingItAndTakesNoQuotaUntilItIsBack(): void
    {
        $bot = $this->agentBot();
        $media = CurrentBot::run($bot, static function () use ($bot): TutorialMedia {
            $platform = TutorialPlatform::query()->create(['name' => '🤖 اندروید', 'kind' => 'android']);
            $guide = TutorialGuide::query()->create(['platform_id' => $platform->id, 'title' => 'v2rayNG']);

            // As a restore on another host brings it back: its row, not its file.
            return TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'path' => $bot->id . '/' . str_repeat('a', 32) . '.mp4', 'mime' => 'video/mp4', 'size' => Limits::AGENT_QUOTA - 1024 * 1024]);
        });
        $files = $this->service(TutorialFiles::class);
        self::assertSame(0, CurrentBot::run($bot, static fn(): int => $files->usage()), 'no file, no bytes counted');

        $files->sweep($bot->id);
        $media = TutorialMedia::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($media->id);
        self::assertSame($bot->id . '/' . str_repeat('a', 32) . '.mp4', $media->path, 'the sweep leaves it naming its file');
        self::assertFalse($files->has($media));
        $zip = "PK\x03\x04" . str_repeat('z', 2 * 1024 * 1024);
        $guide = TutorialGuide::query()->withoutGlobalScope(CurrentBot::SCOPE)->findOrFail($media->guide_id);
        $added = CurrentBot::run($bot, fn(): TutorialMedia => $this->service(GuideMedia::class)->upload($guide, new UploadedFile((new StreamFactory())->createStream($zip), 'app.zip', null, strlen($zip)), []));
        self::assertNotNull($added->path, 'a 2 MB upload is taken');

        // Its file put back by hand: shown again, and counted.
        file_put_contents((string) $this->app()->container()->get('tutorials.path') . '/' . $media->path, 'the video');
        self::assertTrue($files->has($media));
        self::assertSame(Limits::AGENT_QUOTA - 1024 * 1024 + strlen($zip), CurrentBot::run($bot, static fn(): int => $files->usage()));
    }

    /**
     * Once a day (SendBackupsTask in the main shop) every shop's folder is set straight: a file no row names for an hour is
     * put aside, a younger one waits (its row may be on its way), a write that died over an hour ago goes; and the files
     * put aside before the oldest state kept from before a restore — the shop's or the whole installation's — are deleted,
     * those since kept, as restoring that state names them.
     */
    public function testTheDailySweepPutsOrphansAsideAndDeletesWhatNoKeptStateCanName(): void
    {
        $bot = $this->agentBot();
        $named = CurrentBot::run($bot, function (): string {
            $this->service(DefaultTutorials::class)->seed();

            return $this->path($this->upload(self::JPEG));
        });
        $folder = dirname($named);
        file_put_contents($orphan = $folder . '/' . str_repeat('1', 32) . '.jpg', 'no row names it');
        touch($orphan, time() - 7200);
        file_put_contents($young = $folder . '/' . str_repeat('2', 32) . '.jpg', 'its row is on its way');
        file_put_contents($part = $folder . '/.' . str_repeat('3', 32) . '.part', 'a write that died');
        touch($part, time() - 7200);
        @mkdir($folder . '/.swept');
        file_put_contents($old = $folder . '/.swept/' . str_repeat('4', 32) . '.jpg', 'put aside before every kept state');
        touch($old, time() - 30 * 86400);
        file_put_contents($recent = $folder . '/.swept/' . str_repeat('5', 32) . '.jpg', 'put aside after the oldest kept state');
        touch($recent, time() - 2 * 86400);
        // The states kept from before a restore: the shop's oldest ten days old; the installation's three.
        $kept = (string) $this->app()->container()->get('backups.path') . '/kept';
        @mkdir($kept . '/shop-' . $bot->id, 0o777, true);
        @mkdir($kept . '/installation', 0o777, true);
        file_put_contents($state = $kept . '/shop-' . $bot->id . '/amobot-backup-before-restore.json.gz', 'x');
        touch($state, time() - 10 * 86400);
        file_put_contents($whole = $kept . '/installation/amobot-backup-before-restore.json.gz', 'x');
        touch($whole, time() - 3 * 86400);

        $this->service(SendBackupsTask::class)->run();

        self::assertFileExists($named, 'a file a row names stays');
        self::assertFileDoesNotExist($orphan);
        self::assertFileExists($folder . '/.swept/' . basename($orphan), 'an orphan put aside');
        self::assertFileExists($young, 'a young one waits');
        self::assertFileDoesNotExist($part);
        self::assertFileDoesNotExist($old, 'put aside before the oldest kept state: no kept state names it');
        self::assertFileExists($recent, 'a kept state may name it');

        // With no state kept, what was put aside goes at the next day's run.
        unlink($state);
        unlink($whole);
        touch($folder . '/.swept/' . basename($orphan), time() - 86400);
        $this->service(SendBackupsTask::class)->run();
        self::assertFileDoesNotExist($recent);
        self::assertFileDoesNotExist($folder . '/.swept/' . basename($orphan));
        self::assertFileExists($named);
    }

    /**
     * An agent cycling «upload, restore an earlier backup» piles up no disk outside its quota: what was put aside counts
     * in its quota until it goes, and goes after SWEPT_DAYS whatever state kept long ago may still name it.
     */
    public function testWhatIsPutAsideCountsInTheQuotaAndGoesAfterAMonthWhateverIsKept(): void
    {
        $kept = (string) $this->app()->container()->get('backups.path') . '/kept/installation';
        @mkdir($kept, 0o777, true);
        file_put_contents($state = $kept . '/amobot-backup-before-restore-old.json.gz', 'x');
        touch($state, time() - 365 * 86400);
        $bot = $this->agentBot();
        $files = $this->service(TutorialFiles::class);
        $folder = (string) $this->app()->container()->get('tutorials.path') . '/' . $bot->id . '/.swept';
        @mkdir($folder, 0o777, true);
        file_put_contents($month = $folder . '/' . str_repeat('6', 32) . '.zip', str_repeat('z', 1000));
        touch($month, time() - (TutorialFiles::SWEPT_DAYS + 1) * 86400);
        file_put_contents($recent = $folder . '/' . str_repeat('7', 32) . '.zip', str_repeat('z', 500));
        touch($recent, time() - (TutorialFiles::SWEPT_DAYS - 1) * 86400);

        self::assertSame(1500, CurrentBot::run($bot, static fn(): int => $files->usage()), 'put aside, and counted');
        $this->service(Backups::class)->tidyTutorials();

        self::assertFileDoesNotExist($month, 'a month and more: gone, though a state kept a year ago may name it');
        self::assertFileExists($recent);
        self::assertSame(500, CurrentBot::run($bot, static fn(): int => $files->usage()));
    }

    private function upload(string $bytes): TutorialMedia
    {
        $guide = TutorialGuide::query()->where('title', 'Happ')->orderBy('id')->firstOrFail();

        return $this->service(GuideMedia::class)->upload($guide, new UploadedFile((new StreamFactory())->createStream($bytes), 'a.jpg', null, strlen($bytes)), []);
    }

    private function path(TutorialMedia $media): string
    {
        $path = $this->service(TutorialFiles::class)->pathOf($media);
        self::assertNotNull($path);

        return $path;
    }

    private function backup(BackupScope $scope): string
    {
        $path = $this->scratchDir() . '/' . bin2hex(random_bytes(4)) . '.json.gz';
        $this->service(BackupWriter::class)->write($scope, $path);

        return $path;
    }

    /**
     * The file restored as it is.
     *
     * @return array<string, int> The rows put back, by table
     */
    private function restore(string $path): array
    {
        $contents = $this->service(BackupReader::class)->read($path);
        $restorer = $this->service(Restorer::class);

        return $restorer->restore($path, $contents, $restorer->analyse($path, $contents));
    }

    /**
     * The file as 0.11.0 wrote it: of that version, with none of «آموزش»'s tables (nor their counts at its end), signed
     * again by this installation — restored, the upgrades since run after it.
     */
    private function beforeTutorials(string $path): string
    {
        $lines = gzfile($path) ?: [];
        array_pop($lines);
        $signature = hash_init('sha256', HASH_HMAC, $this->service(Encrypter::class)->macKey(BackupWriter::PURPOSE));
        $out = '';
        $skipping = false;
        foreach ($lines as $i => $line) {
            $document = json_decode($line, true);
            if (is_array($document) && isset($document['table'])) {
                $skipping = str_starts_with((string) $document['table'], 'tutorial_');
            } elseif (is_array($document) && isset($document['end']['rows'])) {
                $skipping = false;
                $document['end']['rows'] = array_filter($document['end']['rows'], static fn(string $table): bool => !str_starts_with($table, 'tutorial_'), ARRAY_FILTER_USE_KEY);
                $line = json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            } elseif ($i === 0 && is_array($document)) {
                $line = json_encode(['app_version' => '0.11.0'] + $document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
            }
            if ($skipping) {
                continue;
            }
            hash_update($signature, $line);
            $out .= $line;
        }
        $out .= json_encode(['signature' => hash_final($signature)]) . "\n";
        $copy = $this->scratchDir() . '/' . bin2hex(random_bytes(4)) . '.json.gz';
        file_put_contents($copy, (string) gzencode($out));
        self::assertSame('0.11.0', $this->service(BackupReader::class)->read($copy)->appVersion);

        return $copy;
    }

    /**
     * The current shop's «آموزش» as its rows say: each device's name with its guides' titles and its media's paths.
     *
     * @return array<string, array<string, list<string|null>>>
     */
    private function tree(): array
    {
        $tree = [];
        foreach (TutorialPlatform::query()->with('guides.media')->orderBy('id')->get() as $platform) {
            foreach ($platform->guides as $guide) {
                $tree[$platform->name][$guide->title] = $guide->media->map(static fn(TutorialMedia $media): ?string => $media->path)->values()->all();
            }
            $tree[$platform->name] ??= [];
        }

        return $tree;
    }
}

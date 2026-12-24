<?php

declare(strict_types=1);

namespace Tests\Feature\Updates;

use App\Core\Exceptions\ShopBusyException;
use App\Core\Installation;
use App\Core\Support\FileLock;
use App\Core\Support\Files;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Door\PanelBridge;
use App\Modules\Updates\AppFolders;
use App\Modules\Updates\GitHub;
use App\Modules\Updates\Manifest;
use App\Modules\Updates\Updater;
use App\Modules\Updates\UpdateRun;
use App\Modules\Updates\UpdateStep;
use App\Modules\Updates\Workspace;
use App\Modules\Users\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\Support\FakeGitHub;
use Tests\Support\FakeRelease;

/**
 * The owner's one-press update, end to end on a shop of the test's own: the newest release found, begun, taken a step
 * a request — its signed manifest believed, its zip checked against it and unpacked, the host checked — and installed in
 * one request while the shop is held: the app's folders the release's, the shop's data (config.php, storage/) untouched,
 * the database brought along, the version recorded; or, anything after the swap failing, the swap taken back. Nothing
 * unsigned, nothing other than what was signed, and nothing from elsewhere than GitHub is installed.
 */
#[RequiresPhpExtension('sodium')]
#[RequiresPhpExtension('zip')]
final class UpdateApiTest extends UpdateTestCase
{
    private const SCREEN = '/api/admin/system/update';

    public function testTheScreenSaysTheVersionTheNewestReleaseAndItsNotes(): void
    {
        $this->release()->publish($this->gitHub, $this->next, null, "Faster checkouts.\r\n\r\n- A fix <b>here</b>");

        $update = $this->screen($this->get(self::SCREEN));

        self::assertSame(self::CURRENT, $update['current']);
        self::assertSame([
            'version' => $this->next,
            'published_at' => '2026-10-01T09:30:00+00:00',
            'notes' => "Faster checkouts.\n\n- A fix <b>here</b>",
            'notes_cut' => false,
            'url' => "https://github.com/amir-aghajani/amo-bot/releases/tag/v{$this->next}",
        ], $update['latest'], 'the notes as plain text — the panel shows them as they are');
        self::assertTrue($update['available']);
        self::assertNull($update['blocker']);
        self::assertNull($update['run']);
        self::assertNotNull($update['checked_at']);

        self::assertSame(['GET ' . FakeGitHub::API], $this->gitHub->calls());
        self::assertSame('AmoBot/' . self::CURRENT, $this->gitHub->request(0)->getHeaderLine('User-Agent'), 'a User-Agent naming AmoBot and its version');
        $this->get(self::SCREEN);
        self::assertCount(1, $this->gitHub->calls(), 'read again only once a few hours have passed: GitHub takes 60 calls an hour from an address');
    }

    public function testAnUpdateGoesAStepARequestAndInstallsTheReleaseWithTheShopHeld(): void
    {
        $this->release()->publish($this->gitHub, $this->next, FakeRelease::files($this->next, ["database/upgrades/{$this->next}.php" => $this->upgrade()]));

        $started = $this->screen($this->postJson(self::SCREEN . '/start', ['version' => $this->next]));
        self::assertSame(['version' => $this->next, 'from' => self::CURRENT, 'step' => 'download', 'progress' => 0, 'error' => null, 'cancel' => true, 'rollback' => false, 'finished_at' => null], $started['run']);
        self::assertFalse($started['available'], 'one update at a time');

        $screen = $this->stepUntil('done');
        $done = $screen['run'];

        self::assertFalse($screen['available'], 'installed: nothing more to offer before the page reloads on the new code');
        self::assertSame([$this->next, 100, null, false, false], [$done['version'], $done['progress'], $done['error'], $done['cancel'], $done['rollback']], 'it changed the database: only a backup takes it back');
        self::assertNotNull($done['finished_at']);
        self::assertSame([$this->next, "# {$this->next}\n", "<p>{$this->next}</p>"], [$this->shopFile('app/marker.txt'), $this->shopFile('.htaccess'), $this->shopFile('public/admin/index.html')], 'the release in the app\'s place');
        self::assertSame("<?php return ['APP_NAME' => 'The shop'];", $this->shopFile('config.php'), 'the shop\'s configuration untouched');
        self::assertSame('a customer\'s receipt', $this->shopFile('storage/uploads/receipts/7.jpg'), 'and its files');
        self::assertSame(self::CURRENT, file_get_contents("{$this->work}/previous/app/marker.txt"), 'the version it replaced, kept until the next update');
        self::assertSame($this->next, $this->service(Installation::class)->version(), 'the version recorded');
        self::assertSame(['held'], $this->db()->table('update_probe')->pluck('shop')->all(), 'the database upgraded while every other request was told to come back');
        self::assertFileDoesNotExist($this->flag, 'and the shop open again');
        self::assertFileDoesNotExist("{$this->routes}/routes-old.php", 'the router\'s table of the old routes forgotten');
        self::assertDirectoryDoesNotExist("{$this->work}/download", 'the downloads gone');
        self::assertDirectoryDoesNotExist("{$this->work}/{$this->next}");

        $files = ['release.json', 'release.json.sig', "amobot-{$this->next}.zip"];
        $download = "GET https://github.com/amir-aghajani/amo-bot/releases/download/v{$this->next}/";
        self::assertSame(['GET ' . FakeGitHub::API, ...array_merge(...array_map(static fn(string $name): array => [
            $download . $name,
            'GET https://' . FakeGitHub::STORAGE . "/github-production-release-asset/{$name}?sig=x",
        ], $files))], $this->gitHub->calls(), 'each file from github.com, through its redirect to GitHub\'s storage');
        self::assertFalse($this->gitHub->options(1)['allow_redirects'], 'every redirect looked at before it is followed');
    }

    public function testAnUpdateThatChangedNothingOfTheDatabaseIsTakenBack(): void
    {
        // A file of the shop's version the release has not, and one of the release's the shop's version had not.
        $this->place($this->folder, ['app/OnlyBefore.php' => 'the version before']);
        $this->release()->publish($this->gitHub, $this->next, FakeRelease::files($this->next, ['app/OnlySince.php' => 'the release']));
        $before = $this->shop();
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        self::assertTrue($this->stepUntil('done')['run']['rollback']);
        self::assertSame([false, true], [is_file("{$this->folder}/app/OnlyBefore.php"), is_file("{$this->folder}/app/OnlySince.php")]);

        $response = $this->postJson(self::SCREEN . '/rollback');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame('rolled_back', $this->screen($response)['run']['step']);
        self::assertSame($before, $this->shop(), 'the shop as it was, file by file: the version it replaced in its place again');
        self::assertSame(self::CURRENT, $this->service(Installation::class)->version());
        self::assertFileDoesNotExist($this->flag);
        self::assertDirectoryDoesNotExist("{$this->work}/previous/app", 'nothing kept aside any more');
        self::assertSame(422, $this->postJson(self::SCREEN . '/rollback')->getStatusCode(), 'once');
    }

    /**
     * Files put in place by hand since the last update — a newer version over it — are not what it installed: taking it
     * back would put the older version back over them. Neither offered nor done.
     */
    public function testAnUpdateWhoseFilesWereReplacedByHandSinceIsNotTakenBack(): void
    {
        $this->release()->publish($this->gitHub, $this->next);
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        self::assertTrue($this->stepUntil('done')['run']['rollback']);
        $this->place($this->folder, FakeRelease::files($this->later));
        $before = $this->shop();

        self::assertFalse($this->screen($this->get(self::SCREEN))['run']['rollback'], 'not offered');
        $response = $this->postJson(self::SCREEN . '/rollback');

        self::assertSame([422, sprintf(Updater::NOT_THIS_VERSION, $this->later, $this->next)], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertSame($before, $this->shop(), 'the files put in place stay');
        self::assertDirectoryExists("{$this->work}/previous/app", 'what the update replaced is still kept');
    }

    /**
     * The version before lacks the guards that came since: one of the main shop's admins, from the bot's management with
     * the owner's seat, runs an update but takes none back; the owner's own linked account does.
     */
    public function testAnUpdateIsTakenBackByTheOwnerThemselvesAlone(): void
    {
        $this->release()->publish($this->gitHub, $this->next);
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        $this->stepUntil('done');
        $seats = $this->service(AdminSeats::class);
        $bridge = fn(User $user): PanelBridge => $this->service(PanelBridge::class)->for($seats->of($user) ?? throw new \LogicException('no seat'));

        $admin = $bridge($this->admin(['telegram_id' => 5151]));
        self::assertTrue($admin->get('/system/update')['update']['run']['rollback'] ?? null, 'the screen as the panel shows it');
        try {
            $admin->post('/system/update/rollback');
            self::fail('an admin took the update back');
        } catch (ApiRefusal $refusal) {
            self::assertSame([403, ActorRefusedException::OWNERS_ROLLBACK], [$refusal->status, $refusal->getMessage()]);
        }
        // Working an agent's shop with the owner's seat, still an admin.
        $elsewhere = $this->service(PanelBridge::class)->for(($seats->of($this->admin(['telegram_id' => 5152])) ?? throw new \LogicException('no seat'))->in($this->agentBot()));
        try {
            $elsewhere->post('/system/update/rollback');
            self::fail('an admin took the update back from another shop');
        } catch (ApiRefusal $refusal) {
            self::assertSame([403, ActorRefusedException::OWNERS_ROLLBACK], [$refusal->status, $refusal->getMessage()], 'nor from another shop');
        }
        self::assertSame($this->next, $this->shopFile('app/marker.txt'), 'nothing taken back');

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->customer(['telegram_id' => 7001]);
        $this->linkOwner(7001);
        $owner = $bridge(User::query()->where('telegram_id', 7001)->firstOrFail());
        self::assertSame('rolled_back', $owner->post('/system/update/rollback')['update']['run']['step'] ?? null);
        self::assertSame(self::CURRENT, $this->shopFile('app/marker.txt'), 'the owner\'s own linked account takes it back');
    }

    /**
     * The rest of the update is an admin's as it is the owner's: one of the main shop's admins, from the bot, begins one
     * and takes it to its end; an agent's bot's admin has no such address.
     */
    public function testAnAdminOfTheMainBotRunsAnUpdateAndAnAgentsNone(): void
    {
        $this->release()->publish($this->gitHub, $this->next);
        $seats = $this->service(AdminSeats::class);
        $before = $this->shop();

        $agents = $this->agentBot();
        $seat = CurrentBot::run($agents, fn() => $seats->of($this->admin(['telegram_id' => 5153])));
        self::assertNotNull($seat);
        $theirs = $this->service(PanelBridge::class)->for($seat);
        foreach ([fn() => $theirs->get('/system/update'), fn() => $theirs->post('/system/update/start', ['version' => $this->next]), fn() => $theirs->post('/system/update/step')] as $ask) {
            try {
                $ask();
                self::fail('an agent\'s bot\'s admin reached the update');
            } catch (ApiRefusal $refusal) {
                self::assertSame(404, $refusal->status);
            }
        }
        self::assertSame($before, $this->shop());
        self::assertSame([], $this->gitHub->calls(), 'nothing asked of GitHub for them');

        $admin = $this->service(PanelBridge::class)->for($seats->of($this->admin(['telegram_id' => 5151])) ?? throw new \LogicException('no seat'));
        self::assertSame('download', $admin->post('/system/update/start', ['version' => $this->next])['update']['run']['step'] ?? null);
        for ($steps = 0; $steps < 50 && ($step ?? null) !== 'done'; $steps++) {
            $step = $admin->post('/system/update/step')['update']['run']['step'] ?? null;
        }
        self::assertSame(['done', $this->next], [$step ?? null, $this->shopFile('app/marker.txt')]);
    }

    public function testAnUpdateThatChangedTheDatabaseIsTakenBackOnlyWithABackup(): void
    {
        $this->release()->publish($this->gitHub, $this->next, FakeRelease::files($this->next, ["database/upgrades/{$this->next}.php" => $this->upgrade()]));
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        $this->stepUntil('done');
        $installed = $this->shop();

        $response = $this->postJson(self::SCREEN . '/rollback');

        self::assertSame([422, Updater::DATABASE_CHANGED], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertSame($installed, $this->shop(), 'the release stays, whole');
        self::assertSame($this->next, $this->shopFile('app/marker.txt'));
    }

    public function testAnInstallWhoseDatabaseUpgradeFailsIsTakenBackAndSaysWhy(): void
    {
        $failing = '<?php return static function (): void { throw new RuntimeException("Duplicate column name \'badge\'"); };';
        $this->release()->publish($this->gitHub, $this->next, FakeRelease::files($this->next, ["database/upgrades/{$this->next}.php" => $failing]));
        $before = $this->shop();
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        $this->stepUntil('install');

        $response = $this->postJson(self::SCREEN . '/step');

        self::assertSame(422, $response->getStatusCode());
        self::assertSame("به‌روزرسانی دیتابیس به نسخه {$this->next} انجام نشد: Duplicate column name 'badge'. فایل‌های برنامه به نسخه " . self::CURRENT . ' برگشت؛ دوباره امتحان کنید.', $this->decode($response)['message']);
        self::assertSame($before, $this->shop(), 'the swap taken back, file by file');
        self::assertSame(self::CURRENT, $this->service(Installation::class)->version());
        self::assertFileDoesNotExist($this->flag, 'the shop open again');

        $run = $this->screen($this->get(self::SCREEN))['run'];
        self::assertSame(['install', $this->decode($response)['message'], true], [$run['step'], $run['error'], $run['cancel']], 'said with the run, for another try — or giving it up');
        self::assertSame(200, $this->postJson(self::SCREEN . '/cancel')->getStatusCode());
        self::assertNull($this->screen($this->get(self::SCREEN))['run']);
        self::assertDirectoryDoesNotExist("{$this->work}/{$this->next}", 'what it fetched and unpacked gone');
    }

    public function testAnInstallACrashCutShortIsFinishedByTheNextStep(): void
    {
        $this->release()->publish($this->gitHub, $this->next, FakeRelease::files($this->next, ["database/upgrades/{$this->next}.php" => $this->upgrade()]));
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        $this->stepUntil('install');
        // The install's request swapped the app's folders and died before its upgrades.
        $workspace = new Workspace($this->work);
        $run = $workspace->run();
        self::assertNotNull($run);
        $workspace->save($run->installing(true, FakeRelease::PATHS));
        (new AppFolders($this->folder, $workspace->previous()))->install($workspace->release($this->next), FakeRelease::PATHS);
        self::assertFalse($this->screen($this->get(self::SCREEN))['run']['cancel'], 'the app\'s files are the release\'s already');

        $done = $this->stepUntil('done');

        self::assertSame($this->next, $done['run']['version']);
        self::assertSame($this->next, $this->service(Installation::class)->version());
        self::assertSame(['held'], $this->db()->table('update_probe')->pluck('shop')->all());
        self::assertSame(self::CURRENT, file_get_contents("{$this->work}/previous/app/marker.txt"));
    }

    public function testFilesPutInPlaceByHandHaveTheirDatabaseBroughtAlong(): void
    {
        // This code uploaded over a shop whose database an older version left.
        $this->service(Installation::class)->moveTo(self::OLDER);
        $this->place($this->folder, ['database/upgrades/' . self::CURRENT . '.php' => $this->upgrade()]);

        $waiting = $this->screen($this->get(self::SCREEN))['run'];
        self::assertSame(['version' => self::CURRENT, 'from' => self::OLDER, 'step' => 'install', 'progress' => 0, 'error' => null, 'cancel' => false, 'rollback' => false, 'finished_at' => null], $waiting);

        $done = $this->stepUntil('done')['run'];

        self::assertFalse($done['rollback'], 'nothing was swapped, nothing is kept to put back');
        self::assertSame(self::CURRENT, $this->service(Installation::class)->version());
        self::assertSame(['held'], $this->db()->table('update_probe')->pluck('shop')->all());
        self::assertSame('# ' . self::CURRENT . "\n", $this->shopFile('.htaccess'), 'the files stay as they were put');
    }

    public function testFilesByHandWhoseUpgradeFailsAreUpgradedOnTheNextTry(): void
    {
        $this->service(Installation::class)->moveTo(self::OLDER);
        $once = "{$this->folder}/storage/fail-once";
        file_put_contents($once, '');
        $this->place($this->folder, ['database/upgrades/' . self::CURRENT . '.php' => sprintf(
            '<?php return static function (): void { if (is_file(%1$s)) { unlink(%1$s); throw new RuntimeException("Lock wait timeout exceeded"); } };',
            var_export($once, true),
        )]);

        $failed = $this->postJson(self::SCREEN . '/step');

        self::assertSame(422, $failed->getStatusCode());
        self::assertSame('به‌روزرسانی دیتابیس به نسخه ' . self::CURRENT . ' انجام نشد: Lock wait timeout exceeded. دوباره امتحان کنید.', $this->decode($failed)['message']);
        $run = $this->screen($this->get(self::SCREEN))['run'];
        self::assertSame(['install', false], [$run['step'], $run['cancel']], 'still the upgrades the files wait for: nothing to give up');
        self::assertSame(self::OLDER, $this->service(Installation::class)->version());

        self::assertSame('done', $this->stepUntil('done')['run']['step'], 'tried again, the upgrade goes');
        self::assertSame(self::CURRENT, $this->service(Installation::class)->version());
    }

    /**
     * Files put in place by hand after an update the panel installed: a refusal of their upgrades is kept with their own
     * run — never written onto the last update's, which the screen no longer shows —, so the screen still says why.
     */
    public function testARefusalOfFilesByHandIsKeptWithTheirRunNotTheLastUpdates(): void
    {
        (new Workspace($this->work))->save(new UpdateRun(self::OLDER, '0.0.1', UpdateStep::Done, 100, paths: ['app'], finishedAt: time()));
        $this->service(Installation::class)->moveTo(self::OLDER);
        $this->place($this->folder, ['database/upgrades/' . self::CURRENT . '.php' => $this->upgrade()]);
        $scheduler = FileLock::take($this->schedulerLock);

        try {
            $response = $this->postJson(self::SCREEN . '/step');
        } finally {
            $scheduler?->release();
        }

        self::assertSame([409, ShopBusyException::SCHEDULER], [$response->getStatusCode(), $this->decode($response)['message']]);
        $run = $this->screen($this->get(self::SCREEN))['run'];
        self::assertSame([self::CURRENT, self::OLDER, 'install', ShopBusyException::SCHEDULER], [$run['version'], $run['from'], $run['step'], $run['error']]);
        self::assertSame('done', $this->stepUntil('done')['run']['step'], 'once the run ended, the upgrades go');
        self::assertSame(self::CURRENT, $this->service(Installation::class)->version());
    }

    public function testAReleaseSignedByAnotherKeyIsNeverInstalled(): void
    {
        $this->release();
        $zip = FakeRelease::zip($this->next, FakeRelease::files($this->next));
        $manifest = FakeRelease::manifest($this->next, $zip);
        // A hijacked account publishes a release of its own, signed with a key of its own.
        $this->gitHub->publish($this->next, ["amobot-{$this->next}.zip" => $zip, 'release.json' => $manifest, 'release.json.sig' => (new FakeRelease())->sign($manifest)]);
        $before = $this->shop();
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);

        $response = $this->postJson(self::SCREEN . '/step');

        self::assertSame([422, Manifest::UNSIGNED], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertNotContains("GET https://github.com/amir-aghajani/amo-bot/releases/download/v{$this->next}/amobot-{$this->next}.zip", $this->gitHub->calls(), 'its zip never fetched');
        self::assertDirectoryDoesNotExist("{$this->work}/download", 'nothing unsigned kept');
        self::assertSame(['download', Manifest::UNSIGNED], [$this->screen($this->get(self::SCREEN))['run']['step'], $this->screen($this->get(self::SCREEN))['run']['error']]);
        self::assertSame($before, $this->shop(), 'the shop as it was, file by file');
    }

    /**
     * A download the connection cut short — the manifest, its signature or the zip, at its first bytes or its last — is
     * no file: refused as GitHub out of reach, nothing of it kept, the shop as it was; and the next try fetches it whole.
     */
    public function testADownloadCutShortIsRefusedWithTheShopAsItWasAndFetchedAgainByTheNextTry(): void
    {
        $zip = $this->release()->publish($this->gitHub, $this->next);
        $before = $this->shop();
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);

        foreach (['release.json' => 40, 'release.json.sig' => 20, "amobot-{$this->next}.zip" => strlen($zip) - 1] as $name => $bytes) {
            foreach ([0, $bytes] as $came) {
                $this->gitHub->breakOff($name, $came);

                $response = $this->postJson(self::SCREEN . '/step');

                self::assertSame([502, GitHub::UNREACHABLE], [$response->getStatusCode(), $this->decode($response)['message']], "{$name}, cut at {$came}");
                self::assertSame([], Files::in("{$this->work}/download", prefix: $name === 'release.json' ? 'release.json.part' : $name), "{$name}, cut at {$came}: nothing of it kept");
                $run = $this->screen($this->get(self::SCREEN))['run'];
                self::assertSame(['download', GitHub::UNREACHABLE, true], [$run['step'], $run['error'], $run['cancel']], $name);
                self::assertSame($before, $this->shop(), "{$name}: the shop as it was, file by file");
            }
        }

        $this->gitHub->breakOff('release.json', null);
        self::assertSame('done', $this->stepUntil('done')['run']['step'], 'the connection back, the same run goes on');
        self::assertSame($this->next, $this->shopFile('app/marker.txt'));
    }

    /**
     * Fewer bytes than the signed manifest says, in an answer that ends as if it were whole (a cache on the way kept half
     * of it): not the zip that was signed.
     */
    public function testAZipShorterThanItsManifestSaysIsNeverUnpacked(): void
    {
        $zip = FakeRelease::zip($this->next, FakeRelease::files($this->next));
        $manifest = FakeRelease::manifest($this->next, $zip);
        $before = $this->shop();
        foreach (['', substr($zip, 0, intdiv(strlen($zip), 2)), substr($zip, 0, -1)] as $short) {
            $this->gitHub->publish($this->next, ["amobot-{$this->next}.zip" => $short, 'release.json' => $manifest, 'release.json.sig' => $this->release()->sign($manifest)]);
            $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);

            $response = $this->postJson(self::SCREEN . '/step');

            self::assertSame([422, Updater::ZIP_MISMATCH], [$response->getStatusCode(), $this->decode($response)['message']], strlen($short) . ' bytes of ' . strlen($zip));
            self::assertFileDoesNotExist("{$this->work}/download/amobot-{$this->next}.zip");
            self::assertDirectoryDoesNotExist("{$this->work}/{$this->next}", 'nothing unpacked');
            self::assertSame($before, $this->shop(), 'the shop as it was, file by file');
            self::assertSame(200, $this->postJson(self::SCREEN . '/cancel')->getStatusCode());
        }
    }

    public function testAZipOtherThanTheOneSignedIsNeverUnpacked(): void
    {
        $zip = FakeRelease::zip($this->next, FakeRelease::files($this->next));
        $manifest = FakeRelease::manifest($this->next, $zip);
        // The same size, a byte of it another.
        $other = substr_replace($zip, chr(ord($zip[100]) ^ 1), 100, 1);
        $this->gitHub->publish($this->next, ["amobot-{$this->next}.zip" => $other, 'release.json' => $manifest, 'release.json.sig' => $this->release()->sign($manifest)]);
        $before = $this->shop();
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);

        $response = $this->postJson(self::SCREEN . '/step');

        self::assertSame([422, Updater::ZIP_MISMATCH], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertFileDoesNotExist("{$this->work}/download/amobot-{$this->next}.zip");
        self::assertDirectoryDoesNotExist("{$this->work}/{$this->next}", 'nothing unpacked');
        self::assertSame($before, $this->shop(), 'the shop as it was, file by file');
    }

    public function testAZipChangedSinceItCameDownIsFetchedAgainByTheNextTry(): void
    {
        $this->release()->publish($this->gitHub, $this->next);
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        $this->stepUntil('extract');
        file_put_contents("{$this->work}/download/amobot-{$this->next}.zip", 'x', FILE_APPEND);
        $before = $this->shop();

        $response = $this->postJson(self::SCREEN . '/step');
        self::assertSame([422, Updater::ZIP_MISMATCH], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertSame($before, $this->shop(), 'the shop as it was, file by file');

        $again = $this->screen($this->postJson(self::SCREEN . '/step'))['run'];
        self::assertSame(['download', null], [$again['step'], $again['error']]);
        self::assertSame('preflight', $this->stepUntil('preflight')['run']['step']);
    }

    public function testAZipBiggerThanItsManifestSaysIsNotTakenWhole(): void
    {
        $zip = FakeRelease::zip($this->next, FakeRelease::files($this->next));
        $manifest = FakeRelease::manifest($this->next, $zip);
        $this->gitHub->publish($this->next, ["amobot-{$this->next}.zip" => $zip . str_repeat('x', 100000), 'release.json' => $manifest, 'release.json.sig' => $this->release()->sign($manifest)]);
        $before = $this->shop();
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);

        $response = $this->postJson(self::SCREEN . '/step');

        self::assertSame($before, $this->shop(), 'the shop as it was, file by file');
        self::assertSame(422, $response->getStatusCode());
        self::assertSame("حجم فایل amobot-{$this->next}.zip از اندازه‌ای که باید باشد بیشتر است؛ نصب نمی‌شود.", $this->decode($response)['message']);
        self::assertSame([], Files::in("{$this->work}/download", prefix: "amobot-{$this->next}.zip"), 'not a byte of it kept');
    }

    /** @return iterable<string, array{0: string, 1?: string}> Where the redirect sends a release's file, and over what */
    public static function elsewhere(): iterable
    {
        yield 'another host' => ['downloads.example.com'];
        yield 'a host that ends as GitHub\'s does' => ['evilgithubusercontent.com'];
        yield 'GitHub\'s host as another\'s sub-domain' => ['release-assets.githubusercontent.com.evil.example'];
        yield 'github.com as another\'s sub-domain' => ['github.com.evil.example'];
        yield 'a sub-domain of github.com, which keeps no release' => ['pages.github.com'];
        yield 'GitHub\'s host as the login of another' => ['release-assets.githubusercontent.com@evil.example'];
        yield 'a login on GitHub\'s own' => ['someone@release-assets.githubusercontent.com'];
        yield 'another port' => ['release-assets.githubusercontent.com:8443'];
        yield 'in the clear' => ['release-assets.githubusercontent.com', 'http'];
        yield 'this machine' => ['127.0.0.1'];
        yield 'a cloud host\'s own address' => ['169.254.169.254', 'http'];
        yield 'this machine, over IPv6' => ['[::1]'];
    }

    #[DataProvider('elsewhere')]
    public function testAFileGitHubSendsElsewhereIsNotFetched(string $host, string $scheme = 'https'): void
    {
        $this->release()->publish($this->gitHub, $this->next);
        $this->gitHub->storeOn($host, $scheme);
        $before = $this->shop();
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);

        $response = $this->postJson(self::SCREEN . '/step');

        self::assertSame([422, 'GitHub برای دانلود release.json آدرسی بیرون از خودش داد؛ فایل دانلود نشد.'], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertSame(['GET ' . FakeGitHub::API, "GET https://github.com/amir-aghajani/amo-bot/releases/download/v{$this->next}/release.json"], $this->gitHub->calls(), 'the redirect\'s address never asked');
        self::assertSame($before, $this->shop(), 'the shop as it was, file by file');
    }

    public function testAHostTheReleaseOutgrowsIsSaidSoBeforeAnythingIsReplaced(): void
    {
        $needs = [
            [['php' => '99.0'], 'PHP 99.0'],
            [['extensions' => ['json', 'an_extension_nobody_has']], 'an_extension_nobody_has'],
            // A release of the host's PHP branch with holes the release names closed in a later one.
            [['php_minimums' => ['8.4' => '8.4.28']], 'حفره امنیتی دارد و نسخه ' . $this->next . ' روی آن نصب نمی‌شود؛ از تنظیمات هاست PHP را به 8.4.28 یا بالاتر ببرید.'],
        ];
        $before = $this->shop();
        foreach ($needs as [$needs, $said]) {
            $zip = FakeRelease::zip($this->next, FakeRelease::files($this->next));
            $manifest = FakeRelease::manifest($this->next, $zip, $needs);
            $this->gitHub->publish($this->next, ["amobot-{$this->next}.zip" => $zip, 'release.json' => $manifest, 'release.json.sig' => $this->release()->sign($manifest)]);
            $this->postJson(self::SCREEN . '/cancel');
            $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
            $this->stepUntil('preflight');

            $response = $this->postJson(self::SCREEN . '/step');

            self::assertSame(422, $response->getStatusCode());
            self::assertStringContainsString($said, $this->decode($response)['message']);
            self::assertSame($before, $this->shop(), 'the shop as it was, file by file');
        }
    }

    public function testAShopThatCannotCheckAReleaseIsUpdatedByHand(): void
    {
        $this->gitHub->publish($this->next);

        $update = $this->screen($this->get(self::SCREEN));
        self::assertSame([true, Updater::NO_KEY], [$update['available'], $update['blocker']], 'no release key of its own: a build made without one');
        $start = $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        self::assertSame([422, Updater::NO_KEY], [$start->getStatusCode(), $this->decode($start)['message']]);

        $this->release();
        self::assertSame(sprintf('نسخه %s فایل‌های امضاشده لازم برای به‌روزرسانی از پنل را ندارد؛ دستی به‌روز کنید (راهنمای Upgrading).', $this->next), $this->screen($this->get(self::SCREEN))['blocker'], 'a release without its signed files');

        mkdir("{$this->folder}/.git");
        self::assertSame(Updater::CHECKOUT, $this->screen($this->get(self::SCREEN))['blocker'], 'a clone of the repository');
    }

    public function testOnlyTheNewestReleaseNewerThanTheShopsIsBegunAndOneAtATime(): void
    {
        $this->release()->publish($this->gitHub, $this->next);

        $other = $this->postJson(self::SCREEN . '/start', ['version' => $this->later]);
        self::assertSame([422, ['version' => [Updater::NOT_LATEST]]], [$other->getStatusCode(), $this->decode($other)['errors']]);

        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        $again = $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        self::assertSame([409, Updater::UNDER_WAY], [$again->getStatusCode(), $this->decode($again)['message']]);

        // Another request works the update this moment.
        $before = $this->shop();
        $lock = FileLock::take("{$this->work}/state.lock");
        self::assertNotNull($lock);
        try {
            foreach (['step', 'cancel', 'rollback'] as $what) {
                $busy = $this->postJson(self::SCREEN . "/{$what}");
                self::assertSame([409, Workspace::BUSY], [$busy->getStatusCode(), $this->decode($busy)['message']], $what);
            }
            $busy = $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
            self::assertSame([409, Workspace::BUSY], [$busy->getStatusCode(), $this->decode($busy)['message']], 'a second start at the same moment');
        } finally {
            $lock->release();
        }
        self::assertSame($before, $this->shop(), 'the shop as it was, file by file');
        self::assertSame('download', $this->screen($this->get(self::SCREEN))['run']['step'], 'the run as it was');
    }

    public function testAnInstallWaitsForTheSchedulersRunAndDoesNotOutwaitIt(): void
    {
        $this->release()->publish($this->gitHub, $this->next);
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        $this->stepUntil('install');
        $before = $this->shop();
        $scheduler = FileLock::take($this->schedulerLock);
        self::assertNotNull($scheduler);

        try {
            $response = $this->postJson(self::SCREEN . '/step');
        } finally {
            $scheduler->release();
        }

        self::assertSame([409, ShopBusyException::SCHEDULER], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertSame($before, $this->shop(), 'nothing swapped, nothing written');
        self::assertFileDoesNotExist($this->flag, 'the shop never held');
        self::assertSame('done', $this->stepUntil('done')['run']['step'], 'once it ended, the install goes');
    }

    public function testARunIsGivenUpBeforeItsInstallAndNotAfter(): void
    {
        $this->release()->publish($this->gitHub, $this->next);
        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        $this->stepUntil('extract');

        $cancelled = $this->postJson(self::SCREEN . '/cancel');

        self::assertSame(200, $cancelled->getStatusCode());
        self::assertNull($this->screen($cancelled)['run']);
        self::assertDirectoryDoesNotExist("{$this->work}/download", 'what it fetched gone');
        self::assertSame(422, $this->postJson(self::SCREEN . '/cancel')->getStatusCode(), 'nothing left to give up');

        $this->postJson(self::SCREEN . '/start', ['version' => $this->next]);
        $this->stepUntil('done');
        $done = $this->postJson(self::SCREEN . '/cancel');
        self::assertSame([422, Updater::NO_RUN], [$done->getStatusCode(), $this->decode($done)['message']], 'an installed update is taken back, not given up');
    }

    public function testGitHubOutOfReachIsSaidAndTheReleaseReadLastStands(): void
    {
        $this->release()->publish($this->gitHub, $this->next);
        $this->get(self::SCREEN);
        $this->gitHub->down();

        $response = $this->postJson(self::SCREEN . '/check');

        self::assertSame(502, $response->getStatusCode());
        self::assertSame('GitHub جواب نداد؛ کمی بعد دوباره امتحان کنید.', $this->decode($response)['message']);
        self::assertSame($this->next, $this->screen($this->get(self::SCREEN))['latest']['version']);
    }

    public function testTheUpdateIsTheOwnersAlone(): void
    {
        $this->release()->publish($this->gitHub, $this->next);
        $_SESSION = [];
        self::assertSame(401, $this->get(self::SCREEN)->getStatusCode(), 'signed out');

        $this->loginAsAgent($this->agentBot());
        self::assertSame(404, $this->unchecked()->get('/api/agent/system/update')->getStatusCode(), 'an agent\'s panel has no such address');
        self::assertSame(404, $this->unchecked()->postJson('/api/agent/system/update/start', ['version' => $this->next])->getStatusCode());

        $_SESSION = [];
        $website = $this->website(['staff_grants' => []]);
        $this->loginAsStaff($website, $this->customer(['telegram_id' => 7002]));
        self::assertSame(404, $this->unchecked()->get($this->storeApi($website, '/admin/system/update'))->getStatusCode(), 'nor the shop\'s admins on its website');
        self::assertSame([], array_filter($this->gitHub->calls(), static fn(string $call): bool => str_contains($call, '/download/')), 'and nothing was fetched for any of them');
    }

    /** The database upgrade a test's release ships: it writes down whether the shop was held while it ran. */
    private function upgrade(): string
    {
        return sprintf(
            '<?php return static function (Illuminate\Database\Schema\Builder $schema, Illuminate\Database\Connection $db): void {
                $schema->create("update_probe", static function (Illuminate\Database\Schema\Blueprint $table): void { $table->string("shop"); });
                $db->table("update_probe")->insert(["shop" => is_file(%s) ? "held" : "open"]);
            };',
            var_export($this->flag, true),
        );
    }
}

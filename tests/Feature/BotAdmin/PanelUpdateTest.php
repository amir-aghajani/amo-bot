<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Core\Application;
use App\Core\Database\DatabaseVersion;
use App\Core\Database\Upgrades;
use App\Core\Installation;
use App\Core\Scheduling\Budget;
use App\Core\Scheduling\ShopWorks;
use App\Modules\Auth\Exceptions\ActorRefusedException;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Updates\AppFolders;
use App\Modules\Updates\Controllers\UpdateController;
use App\Modules\Updates\Disk;
use App\Modules\Updates\GitHub;
use App\Modules\Updates\Maintenance;
use App\Modules\Updates\Manifest;
use App\Modules\Updates\MissingKeys;
use App\Modules\Updates\ReleaseKey;
use App\Modules\Updates\Releases;
use App\Modules\Updates\Updater;
use App\Modules\Updates\Workspace;
use App\Modules\Users\Enums\UserRole;
use Illuminate\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Psr\Log\LoggerInterface;
use Tests\BotTestCase;
use Tests\Support\FakeGitHub;
use Tests\Support\FakeRelease;

/**
 * «⬆️ به‌روزرسانی» in the bot (Telegram\Admin\Sections\Panel\UpdateScreen), played on a shop of the test's own as the
 * update's API tests play it (Feature\Updates\UpdateTestCase): the newest release and its notes, the update asked first,
 * then taken a step a tap — each through POST /system/update/step — until it is installed; taken back by the owner
 * themselves alone.
 */
#[RequiresPhpExtension('zip')]
final class PanelUpdateTest extends BotTestCase
{
    private string $folder;

    private string $keyFile;

    private string $next;

    private FakeGitHub $gitHub;

    protected function setUp(): void
    {
        parent::setUp();

        $root = $this->scratchDir();
        $this->folder = "{$root}/shop";
        $this->keyFile = "{$root}/release-key.pub";
        [$major, $minor] = array_map(intval(...), explode('.', Application::VERSION));
        $this->next = "{$major}." . ($minor + 1) . '.0';
        $this->service(Installation::class)->markInstalled();
        foreach ([...FakeRelease::files(Application::VERSION), 'config.php' => "<?php return ['APP_NAME' => 'The shop'];"] as $path => $content) {
            Disk::folder(dirname("{$this->folder}/{$path}"));
            file_put_contents("{$this->folder}/{$path}", $content);
        }
        $this->gitHub = $this->outgoingFake(FakeGitHub::class);
        $workspace = new Workspace("{$this->folder}/storage/updates");
        $this->swap(Updater::class, new Updater(
            $this->service(Releases::class),
            $this->service(GitHub::class),
            new ReleaseKey($this->keyFile),
            $workspace,
            new AppFolders($this->folder, $workspace->previous()),
            new Maintenance("{$this->folder}/storage/updating.flag"),
            $this->service(Upgrades::class),
            $this->service(Installation::class),
            $this->service(Connection::class),
            $this->service(Budget::class),
            $this->service(ShopWorks::class),
            $this->service(LoggerInterface::class),
            $this->folder,
            "{$this->folder}/storage/cache/routes",
            $this->service(DatabaseVersion::class),
            $this->service(MissingKeys::class),
        ), UpdateController::class);

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
    }

    /** @return iterable<string, array{int, bool}> How many items the notes have, a hundred characters each with its line break, and whether they are cut */
    public static function lengths(): iterable
    {
        yield 'at what a window shows' => [25, false];
        yield 'just over it' => [26, true];
        yield 'far over it' => [600, true];
    }

    #[DataProvider('lengths')]
    public function testNotesLongerThanAWindowShowsEndWithAnItemAndLeadToTheReleasesPage(int $items, bool $cut): void
    {
        $item = '- See [the page](https://example.com/page) and `php bin/console x`';
        $item .= str_repeat('.', 99 - strlen($item));
        $this->gitHub->publish($this->next, notes: implode("\n", array_fill(0, $items, $item)));

        $this->tapAs(Nav::to('ppu'));

        $said = $this->said()[0];
        self::assertStringContainsString('<blockquote expandable>' . implode("\n", array_fill(0, min($items, 25), $item)) . '</blockquote>', $said, 'whole items');
        self::assertSame($cut, str_contains($said, 'یادداشت‌های این نسخه ادامه دارد'));
        self::assertSame($cut, str_contains($said, "<a href=\"https://github.com/amir-aghajani/amo-bot/releases/tag/v{$this->next}\">"));
        self::assertStringEndsNotWith('…', $said, 'the screen itself is whole');
    }

    public function testFilesOlderThanTheDatabaseAreSaid(): void
    {
        $this->service(Installation::class)->moveTo($this->next);

        $this->tapAs(Nav::to('ppu'));

        self::assertStringContainsString(sprintf(Updater::OLDER_THAN_DATABASE, Application::VERSION, $this->next), $this->said()[0]);
    }

    public function testTheNewestReleaseIsInstalledAStepATapAfterAYes(): void
    {
        $this->publish();

        $this->tapAs(Nav::to('ppu'));
        self::assertStringContainsString($this->next, $this->said()[0], 'the newest release');
        self::assertStringContainsString('Faster checkouts.', $this->said()[0], 'and its notes');
        self::assertContains(Nav::to('ppu', 'start'), $this->callbacks(0));

        $this->tapAs(Nav::to('ppu', 'start'));
        self::assertStringContainsString('پشتیبان بگیرید', $this->said()[0], 'asked first, in the panel\'s words');
        self::assertContains(Nav::to('ppu', 'go', $this->next), $this->callbacks(0), 'the yes names the version asked of');

        $this->tapAs(Nav::to('ppu', 'go', $this->next));
        self::assertStringContainsString('دانلود و بررسی امضا', implode("\n", $this->said()), 'begun, its steps shown');
        $this->stepUntilInstalled();
        self::assertStringContainsString('به‌روز شد', implode("\n", $this->said()), 'installed');
        self::assertSame($this->next, (string) file_get_contents("{$this->folder}/app/marker.txt"), 'the release in the app\'s place');
    }

    /**
     * The version before lacks the guards that came since: an admin with the owner's seat sees the rollback 🔒 and an
     * older window's button refused; the owner's own linked account takes it back.
     */
    public function testAnUpdateIsTakenBackByTheOwnerThemselvesAlone(): void
    {
        $this->publish();
        $this->tapAs(Nav::to('ppu', 'go', $this->next));
        $this->stepUntilInstalled();
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);

        $this->send($this->tap(Nav::to('ppu'), chat: 7100));
        self::assertStringContainsString('🔒 ' . ActorRefusedException::OWNERS_ROLLBACK, $this->said()[0]);
        self::assertNotContains(Nav::to('ppu', 'back'), $this->callbacks(0));
        foreach (['back', 'rollback'] as $action) {
            $this->send($this->tap(Nav::to('ppu', $action), chat: 7100));
            self::assertSame(ActorRefusedException::OWNERS_ROLLBACK, $this->popup(), $action);
        }
        self::assertSame($this->next, (string) file_get_contents("{$this->folder}/app/marker.txt"), 'nothing taken back');

        $this->tapAs(Nav::to('ppu'));
        self::assertContains(Nav::to('ppu', 'back'), $this->callbacks(0), 'offered to the owner');
        $this->tapAs(Nav::to('ppu', 'rollback'));
        self::assertSame(Words::CHANGED_SINCE, $this->popup(), 'a yes that names no update takes none back');
        self::assertSame($this->next, (string) file_get_contents("{$this->folder}/app/marker.txt"));
        $this->tapAs(Nav::to('ppu', 'back'));
        $yes = $this->marked(Nav::to('ppu', 'rollback'));
        $this->send($this->tap($yes, chat: 7100));
        self::assertSame(ActorRefusedException::OWNERS_ROLLBACK, $this->popup(), 'the owner\'s very yes, pressed by an admin');
        $this->send($this->tap($yes, chat: self::OWNER, message: ['message_id' => 41]));
        self::assertStringContainsString(Words::OLD_WINDOW, $this->lastSaid());
        self::assertSame($this->next, (string) file_get_contents("{$this->folder}/app/marker.txt"), 'nor from a message left from before');
        $this->tapAs($yes);
        self::assertSame(Application::VERSION, (string) file_get_contents("{$this->folder}/app/marker.txt"), 'the version before in the app\'s place again');

        $this->tapAs($yes);
        self::assertSame(Words::CHANGED_SINCE, $this->popup(), 'tapped twice, taken back once');
        $this->tapAs(Nav::to('ppu', 'back'));
        self::assertStringNotContainsString(Nav::to('ppu', 'rollback'), implode(' ', $this->offered()), 'an older window\'s button: nothing left to take back, nothing asked');
    }

    /** The very yes of the newest release, in a message left from before: it shows the screen, and installs nothing. */
    public function testAnOldWindowsYesBeginsNoUpdate(): void
    {
        $this->publish();
        $this->tapAs(Nav::to('ppu'));
        $this->send($this->tap(Nav::to('ppu', 'go', $this->next), chat: self::OWNER, message: ['message_id' => 41]));
        self::assertStringContainsString(Words::OLD_WINDOW, $this->lastSaid());
        self::assertStringNotContainsString('دانلود و بررسی امضا', $this->lastSaid(), 'nothing begun');
        self::assertContains(Nav::to('ppu', 'start'), $this->offered(), 'the way to it, asked again');
    }

    /** «ادامه» is of the step it was drawn under: tapped twice, it takes one step — never the install after it, unasked. */
    public function testAStepTappedTwiceIsTakenOnce(): void
    {
        $this->publish();
        $this->tapAs(Nav::to('ppu', 'go', $this->next));

        $said = [];
        for ($taps = 0; $taps < 20 && !str_contains(implode("\n", $this->said()), 'به‌روز شد'); $taps++) {
            $step = $this->marked(Nav::to('ppu', 'step'));
            $this->tapAs($step);
            $stands = $this->lastSaid();
            if (str_contains($stands, 'به‌روز شد')) {
                break;
            }
            $this->tapAs($step);
            self::assertSame($stands, $this->lastSaid(), 'the second tap took no step');
            self::assertStringContainsString('این مرحله انجام شده است', (string) $this->popup());
            $said[] = $stands;
        }
        self::assertGreaterThan(1, count(array_unique($said)), 'more than one step was walked');
        self::assertSame($this->next, (string) file_get_contents("{$this->folder}/app/marker.txt"));
    }

    /**
     * A yes begins the version it was asked of, as the panel sends the one on its screen: a yes naming another than the
     * newest — the newest changed between the question and the yes — is refused, and nothing begins.
     */
    public function testAYesBeginsTheVersionItWasAskedOfAlone(): void
    {
        $this->publish();
        [$major] = array_map(intval(...), explode('.', Application::VERSION));

        $this->tapAs(Nav::to('ppu', 'go', ($major + 1) . '.0.0'));
        self::assertNotNull($this->popup(), 'refused, said');
        $this->tapAs(Nav::to('ppu'));
        self::assertStringNotContainsString('دانلود و بررسی امضا', $this->said()[0], 'nothing begun');
        self::assertContains(Nav::to('ppu', 'start'), $this->callbacks(0), 'the newest still offered');

        $this->tapAs(Nav::to('ppu', 'go'));
        self::assertContains(Nav::to('ppu', 'go', $this->next), $this->callbacks(0), 'a yes that names none asks again');
    }

    /**
     * An install whose database upgrade fails puts the version before back: said with why, its try-again and its way out
     * under it, and nothing said to be updated; given up, nothing is left of it.
     */
    public function testAnInstallThatFailsIsSaidAndTheShopIsAsItWas(): void
    {
        $this->publish(["database/upgrades/{$this->next}.php" => '<?php return static function (): void { throw new RuntimeException("Duplicate column name \'badge\'"); };']);
        $this->tapAs(Nav::to('ppu', 'go', $this->next));
        for ($taps = 0; $taps < 20 && !in_array('🔁 تلاش دوباره', $this->buttonLabels($this->buttonsCall()), true); $taps++) {
            $this->tapAs($this->marked(Nav::to('ppu', 'step')));
        }

        self::assertStringContainsString("به‌روزرسانی دیتابیس به نسخه {$this->next} انجام نشد", $this->lastSaid());
        self::assertStringNotContainsString('به‌روز شد', $this->lastSaid());
        self::assertSame(Application::VERSION, (string) file_get_contents("{$this->folder}/app/marker.txt"), 'the version before in its place');
        self::assertSame(Application::VERSION, $this->service(Installation::class)->version());
        self::assertFileDoesNotExist("{$this->folder}/storage/updating.flag", 'the shop open');

        $this->tapAs(Nav::to('ppu', 'cancel'));
        self::assertStringContainsString('به‌روزرسانی لغو شد', (string) $this->popup());
        self::assertContains(Nav::to('ppu', 'start'), $this->offered(), 'to begin anew');
        $this->tapAs(Nav::to('ppu', 'cancel'));
        self::assertStringNotContainsString('✅', (string) $this->popup(), 'nothing left to give up');
    }

    /** The bot is held with the shop, so no tap could go on with an install: its database upgrades are run to their end in one. */
    public function testAnInstallFromTheBotDoesNotStopHalfWay(): void
    {
        $this->publish(["database/upgrades/{$this->next}.php" => '<?php return static function ($schema, $db, ?Closure $rest = null): void {
            $db->table("settings")->insert(["bot_id" => 1, "key" => "probe", "value" => $rest === null ? "whole" : "may stop"]);
        };']);
        $this->tapAs(Nav::to('ppu', 'go', $this->next));
        $this->stepUntilInstalled();

        self::assertSame('whole', $this->db()->table('settings')->where('key', 'probe')->value('value'));
        self::assertSame($this->next, $this->service(Installation::class)->version());
    }

    /** A release another key signed is no step further than its first, whoever presses on. */
    public function testAReleaseSignedByAnotherKeyIsNeverInstalled(): void
    {
        $this->publish();
        file_put_contents($this->keyFile, (new FakeRelease())->keyFile());
        $this->tapAs(Nav::to('ppu', 'go', $this->next));
        self::assertStringContainsString(Manifest::UNSIGNED, $this->lastSaid());
        $this->tapAs($this->marked(Nav::to('ppu', 'step')));
        self::assertStringContainsString(Manifest::UNSIGNED, $this->lastSaid());
        self::assertSame(Application::VERSION, (string) file_get_contents("{$this->folder}/app/marker.txt"));
    }

    /** Running an update is an admin's too, with the owner's seat; taking it back is not (above). */
    public function testAnAdminRunsAnUpdate(): void
    {
        $this->publish();
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        $this->send($this->tap(Nav::to('ppu', 'start'), chat: 7100));
        $this->send($this->tap(Nav::to('ppu', 'go', $this->next), chat: 7100));
        for ($taps = 0; $taps < 20 && !str_contains(implode("\n", $this->said()), 'به‌روز شد'); $taps++) {
            $this->send($this->tap($this->marked(Nav::to('ppu', 'step')), chat: 7100));
        }
        self::assertSame($this->next, (string) file_get_contents("{$this->folder}/app/marker.txt"));
    }

    /** An agent presses the update's very buttons, one under way: no step of it is taken, given up nor taken back. */
    public function testTheUpdateIsTheOwnersAlone(): void
    {
        $bot = $this->agentBot();
        $this->publish();
        $this->tapAs(Nav::to('ppu', 'go', $this->next));
        $step = $this->marked(Nav::to('ppu', 'step'));
        $stands = fn(): string => (string) file_get_contents("{$this->folder}/storage/updates/state.json");
        $before = $stands();
        foreach ([Nav::to('ppu'), Nav::to('ppu', 'go', $this->next), $step, Nav::to('ppu', 'cancel'), Nav::to('ppu', 'back'), Nav::to('ppu', 'rollback')] as $press) {
            $this->sendTo($bot, $this->tap($press, chat: self::AGENT_TELEGRAM_ID));
            self::assertStringContainsString('مدیریت فروشگاه', $this->said()[0], "{$press}: a screen it may not open is the home");
            self::assertSame($before, $stands(), $press);
        }
    }

    /**
     * The next release, signed with the test's key and published on the fake GitHub — with `$files` besides its own.
     *
     * @param array<string, string> $files
     */
    private function publish(array $files = []): void
    {
        $release = new FakeRelease();
        file_put_contents($this->keyFile, $release->keyFile());
        $release->publish($this->gitHub, $this->next, FakeRelease::files($this->next, $files), 'Faster checkouts.');
    }

    /** «▶️ ادامه به‌روزرسانی» tapped by the owner until the update is installed. */
    private function stepUntilInstalled(): void
    {
        for ($taps = 0; $taps < 20 && !str_contains(implode("\n", $this->said()), 'به‌روز شد'); $taps++) {
            $this->tapAs($this->marked(Nav::to('ppu', 'step')));
        }
    }
}

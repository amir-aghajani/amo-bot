<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Core\Drivers\Registry;
use App\Modules\Admin\Api\ImportsController;
use App\Modules\Imports\Exceptions\ImportRefusals;
use App\Modules\Imports\Imports;
use App\Modules\Imports\Models\Import;
use App\Modules\Imports\Records\ImportedCustomer;
use App\Modules\Imports\Records\ImportedPanel;
use App\Modules\Imports\Records\ImportedService;
use App\Modules\Imports\Sources\Stager;
use App\Modules\Imports\Survey\LeftBehind;
use App\Modules\Imports\Survey\Survey;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Telegram\Admin\Sections\Panel\Imports\Words as ImportWords;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Models\User;
use GuzzleHttp\Psr7\Response;
use Tests\BotTestCase;
use Tests\Fakes\FakeMigrator;
use Tests\Fakes\FakeProvider;
use Tests\Feature\Imports\Api\ImportsApiTest;
use Tests\Unit\Imports\Sources\SqliteDialect;

/**
 * «🔀 انتقال از ربات دیگر» in the bot (Telegram\Admin\Sections\Panel\Imports), on the imports' fake bot as their API
 * tests run it: its backup sent here as a file and read a step a tap to its review, a panel's services sent to a server
 * and a switch flipped — each saved at once —, started on a yes and written a step a tap to its report, which is then
 * deleted on a yes; its warnings and what stays behind each on a screen of its own, a page at a time, the review whole.
 * The owner's seat's, working the main shop.
 */
final class PanelImportsTest extends BotTestCase
{
    /** How many taps a loop makes at most before the test gives up on it. */
    private const MOST_TAPS = 20;

    private FakeMigrator $migrator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->migrator = new FakeMigrator();
        $folder = $this->scratchDir();
        $container = $this->app()->container();
        $stager = $container->make(Stager::class, ['folder' => $folder, 'dialect' => new SqliteDialect()]);
        $this->swap(Stager::class, $stager);
        $this->swap(Imports::class, $container->make(Imports::class, ['migrators' => new Registry([$this->migrator]), 'stager' => $stager, 'folder' => $folder]), ImportsController::class);

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
    }

    public function testABackupSentHereIsReadReviewedAndWrittenATapAtATime(): void
    {
        $berlin = $this->reviewed();
        $id = Import::query()->sole()->id;
        self::assertContains(Nav::to('ppip'), $this->offered());
        self::assertNotContains(Nav::to('ppin', 'w'), $this->offered(), 'no warnings, no button for them');
        self::assertNotContains(Nav::to('ppin', 'l'), $this->offered());

        $this->tapAs(Nav::to('ppip', 'p', 0));
        self::assertContains(Nav::to('ppip', 's', 0, $berlin->id, $id), $this->callbacks(0), 'a server on the same connector');
        $this->tapAs(Nav::to('ppip', 'k', 0, $id));
        self::assertSame('skip', $this->choices()['panels']['de']['action'] ?? null, 'saved at once');
        $this->tapAs(Nav::to('ppip', 's', 0, $berlin->id, $id));
        self::assertSame(['action' => 'server', 'server_id' => $berlin->id], $this->choices()['panels']['de'] ?? null);

        $this->tapAs(Nav::to('ppic'));
        self::assertStringContainsString('شماره موبایل‌ها', $this->said()[0]);
        $this->tapAs(Nav::to('ppic', 't', 2, 0, $id));
        self::assertFalse($this->choices()['phones'] ?? true, 'a switch flipped, saved at once');

        // A switch that goes with another: held off while that one is off, given back as it was once it is on again.
        $plans = $this->switchOf('پلن‌ها');
        $plansOn = $this->switchOf('پلن‌ها روشن بیایند');
        $this->tapAs(Nav::to('ppic', 't', $plansOn, 1, $id));
        self::assertTrue($this->choices()['plans_on'] ?? false);
        $this->tapAs(Nav::to('ppic', 't', $plans, 0, $id));
        self::assertSame([false, false], [$this->choices()['plans'] ?? null, $this->choices()['plans_on'] ?? null], 'no plans, none to come on');
        self::assertContains('🔒 پلن‌ها روشن بیایند', $this->buttonLabels($this->windowCall()), 'held while «پلن‌ها» is off');
        $this->tapAs(Nav::to('ppic', 't', $plans, 1, $id));
        self::assertSame([true, true], [$this->choices()['plans'] ?? null, $this->choices()['plans_on'] ?? null], 'given back as it was');

        $this->tapAs(Nav::to('ppi', 'start'));
        self::assertContains(Nav::to('ppi', 'go', $id), $this->callbacks(0), 'asked first');
        $this->tapAs(Nav::to('ppi', 'go', $id));
        $this->tapUntil('انتقال تمام شد');
        self::assertSame('25000.00', User::query()->where('telegram_id', 501)->sole()->balance(), 'written');
        self::assertStringContainsString('مشتری‌ها', implode("\n", $this->said()), 'what it did of each kind');

        $this->tapAs(Nav::to('ppio', 'del', $id));
        self::assertContains(Nav::to('ppio', 'gone', $id), $this->callbacks(0));
        $this->tapAs(Nav::to('ppio', 'gone', $id));
        self::assertSame(0, Import::query()->count(), 'its record deleted');
    }

    public function testManyPanelsAreShownAPageAtATimeEachButtonNamingItsOwn(): void
    {
        $this->reviewed(morePanels: 24);
        $id = Import::query()->sole()->id;

        $this->tapAs(Nav::to('ppip'));
        $page = $this->callbacks($this->windowCall());
        self::assertContains(Nav::to('ppip', 'p', 9), $page);
        self::assertNotContains(Nav::to('ppip', 'p', 10), $page, 'ten a page');
        self::assertContains(Nav::to('ppip', Nav::SHOW, 2), $page, 'the next page');

        $this->tapAs(Nav::to('ppip', Nav::SHOW, 3));
        $page = $this->callbacks($this->windowCall());
        self::assertSame([Nav::to('ppip', 'p', 20), Nav::to('ppip', 'p', 24)], [$page[0], $page[4]], 'the last panels, by their places among all');
        self::assertStringContainsString('P24', $this->said()[0]);
        self::assertStringNotContainsString('P9 ', $this->said()[0]);

        $this->tapAs(Nav::to('ppip', 'k', 24, $id));
        self::assertContains(Nav::to('ppip', 'p', 24), $this->callbacks($this->windowCall()), 'a choice saved keeps the page');
    }

    public function testAPanelsServersArePagedPastOneKeyboard(): void
    {
        $berlin = $this->reviewed();
        $id = Import::query()->sole()->id;
        $last = $berlin;
        for ($n = 1; $n < 100; $n++) {
            $last = $this->fakeServer("Node {$n}");
        }

        $this->tapAs(Nav::to('ppip', 'p', 0));
        self::assertLessThanOrEqual(100, count(array_merge(...$this->inlineKeyboard(0))), 'within the keyboard\'s 100 buttons');
        self::assertContains(Nav::to('ppip', 's', 0, $berlin->id, $id), $this->callbacks(0), 'the first page, from its button of before');
        self::assertContains(Nav::to('ppip', 'p', 0, 2), $this->callbacks(0), 'the next page');
        self::assertContains(Nav::to('ppip', 'k', 0, $id), $this->callbacks(0), 'left behind, on every page');

        $this->tapAs(Nav::to('ppip', 'p', 0, 3));
        self::assertContains(Nav::to('ppip', 's', 0, $last->id, $id), $this->callbacks(0), 'the last servers on the last page');
        self::assertNotContains(Nav::to('ppip', 's', 0, $berlin->id, $id), $this->callbacks(0));
        self::assertContains(Nav::to('ppip', 'k', 0, $id), $this->callbacks(0));
        $this->tapAs(Nav::to('ppip', 's', 0, $last->id, $id));
        self::assertSame(['action' => 'server', 'server_id' => $last->id], $this->choices()['panels']['de'] ?? null, 'picked from a later page');

        $this->tapAs(Nav::to('ppip', 'p', 0));
        self::assertContains(Nav::to('ppip', 's', 0, $last->id, $id), $this->callbacks(0), 'opened again at the server picked');
        self::assertContains(Words::PICKED . 'سرور «' . Fmt::name('Node 99') . '»', $this->buttonLabels(0));
    }

    public function testTheWarningsAndWhatStaysBehindOpenFromTheReviewEachWhole(): void
    {
        // Longer than a full MirzaBot's (24 warnings, about 4,400 characters; 15 things left behind): one long, one with
        // HTML's own characters.
        $warnings = [];
        for ($n = 1; $n <= 24; $n++) {
            $warnings[] = "هشدار {$n}: " . trim(str_repeat('این نکته را پیش از شروع انتقال بخوانید و در ربات قبلی بررسی کنید. ', $n === 7 ? 10 : 3));
        }
        $warnings[11] .= ' پنل «<DE> & "TR"» هم.';
        $left = [];
        for ($n = 1; $n <= 15; $n++) {
            $left[] = new LeftBehind("چیز {$n} که در ربات قبلی می‌ماند", $n);
        }
        $this->reviewed($left, $warnings);

        $this->tapAs(Nav::to('ppi'));
        $review = $this->lastSaid();
        self::assertLessThanOrEqual(4000, mb_strlen($review));
        self::assertStringContainsString('اگر این انتقال نهایی است', $review, 'the review whole, to its last note');
        self::assertStringEndsNotWith('…', $review, 'nothing cut');
        self::assertStringNotContainsString('هشدار 1:', $review, 'the warnings on a screen of their own');
        self::assertStringNotContainsString('چیز 1 ', $review, 'and what stays behind');
        self::assertContains(ImportWords::WARNINGS . Fmt::badge(24), $this->buttonLabels($this->windowCall()), 'counted on its button');
        self::assertContains(ImportWords::LEFT . Fmt::badge(15), $this->buttonLabels($this->windowCall()));
        self::assertContains(Nav::to('ppin', 'w'), $this->offered());
        self::assertContains(Nav::to('ppin', 'l'), $this->offered());

        // The warnings a page at a time, each whole on one of them.
        $this->tapAs(Nav::to('ppin', 'w'));
        $first = $this->lastSaid();
        self::assertStringContainsString(Fmt::number(24) . ' نکته', $first);
        self::assertStringNotContainsString(Fmt::e($warnings[23]), $first);
        self::assertContains(Nav::to('ppin', 'w', 2), $this->offered(), 'the next page');
        self::assertContains(Nav::to('ppi'), $this->offered(), 'back to the review');
        $this->tapAs(Nav::to('ppin', 'w', 2));
        $second = $this->lastSaid();
        self::assertStringContainsString(Fmt::e($warnings[23]), $second, 'the last one on the last page');
        self::assertContains(Nav::to('ppin', 'w', 1), $this->offered(), 'the page before');
        self::assertNotContains(Nav::to('ppin', 'w', 3), $this->offered(), 'two pages');
        self::assertContains(Nav::to('ppi'), $this->offered());
        foreach ([$first, $second] as $page) {
            self::assertLessThanOrEqual(4000, mb_strlen($page));
            self::assertStringEndsNotWith('…', $page, 'a page never cut');
        }
        foreach ($warnings as $warning) {
            self::assertSame(1, substr_count($first . "\n" . $second, Fmt::e($warning)), "every warning whole, once: {$warning}");
        }

        $this->tapAs(Nav::to('ppi'));
        self::assertStringContainsString('آنچه در ربات قبلی پیدا شد', $this->lastSaid(), 'back on the review');

        // What stays behind fits one page: no pages' row.
        $this->tapAs(Nav::to('ppin', 'l'));
        $list = $this->lastSaid();
        foreach ($left as $each) {
            self::assertStringContainsString('• ' . Fmt::e($each->what) . ': ' . Fmt::number($each->count), $list);
        }
        self::assertNotContains(Nav::to('ppin', 'l', 2), $this->offered());
        self::assertContains(Nav::to('ppi'), $this->offered(), 'back to the review');

        // A tap of before, once the review is over: the imports.
        $this->tapAs(Nav::to('ppi', 'cancel'));
        $this->tapAs($this->marked(Nav::to('ppi', 'cancelled')));
        $this->tapAs(Nav::to('ppin', 'w', 2));
        self::assertContains(Nav::to('ppis'), $this->offered(), 'a new import offered');
    }

    /**
     * A button names the import it is of: a switch, a panel's choice or a yes of another import's review — an older
     * window's, of one cancelled since — changes nothing of the one under way; and a report's delete never cancels an
     * import under way. A new import is not offered beside it.
     */
    public function testAButtonOfAnotherImportChangesNothing(): void
    {
        $berlin = $this->reviewed();
        $id = Import::query()->sole()->id;
        $other = $id + 1;

        $this->tapAs(Nav::to('ppic', 't', 2, 0, $other));
        self::assertSame('⚠️ ' . Words::OLD_BUTTON, $this->popup(), 'said');
        $this->tapAs(Nav::to('ppip', 'k', 0, $other));
        $this->tapAs(Nav::to('ppip', 's', 0, $berlin->id, $other));
        self::assertNull(Import::query()->sole()->choices, 'no choice saved');

        $this->tapAs(Nav::to('ppi', 'go', $other));
        $this->tapAs(Nav::to('ppi', 'cancelled', $id));
        self::assertSame(Words::CHANGED_SINCE, $this->popup(), 'a yes that names nothing whole');
        // Asked while nothing was written, answered once it writes: what a cancel keeps is another thing by now.
        $this->tapAs(Nav::to('ppi', 'cancel'));
        self::assertStringContainsString('هنوز چیزی در فروشگاه نوشته نشده است', $this->said()[0]);
        $yes = $this->marked(Nav::to('ppi', 'cancelled'));
        Import::query()->update(['phase' => 'importing']);
        $this->tapAs($yes);
        self::assertSame(Words::CHANGED_SINCE, $this->popup());
        self::assertSame('importing', Import::query()->sole()->phase->value, 'not cancelled');
        Import::query()->update(['phase' => 'review']);
        $this->tapAs(Nav::to('ppio', 'gone', $id));
        self::assertSame('review', Import::query()->sole()->phase->value, 'neither started, cancelled nor deleted');

        $this->tapAs(Nav::to('ppis'));
        self::assertStringContainsString('آنچه در ربات قبلی پیدا شد', $this->lastSaid(), 'the one under way, not a new one');
        $this->tapAs(Nav::to('ppid'));
        self::assertStringContainsString('آنچه در ربات قبلی پیدا شد', $this->lastSaid());
    }

    /** «▶️ شروع انتقال»'s yes is of the live window and of an import still in review: from an old message, or twice, it starts nothing. */
    public function testAnImportIsStartedOnceFromTheLiveWindowAlone(): void
    {
        $this->reviewed();
        $import = Import::query()->sole();
        $this->tapAs(Nav::to('ppi', 'start'));
        $go = Nav::to('ppi', 'go', $import->id);
        $this->send($this->tap($go, chat: self::OWNER, message: ['message_id' => 41]));
        self::assertStringContainsString(Words::OLD_WINDOW, $this->lastSaid());
        self::assertSame('review', $import->refresh()->phase->value);
        self::assertFalse(User::query()->where('telegram_id', 501)->exists(), 'nobody brought');

        $this->tapAs($go);
        self::assertNotSame('review', $import->refresh()->phase->value, 'the live window\'s');
        $this->tapAs($go);
        self::assertSame(Words::CHANGED_SINCE, $this->popup(), 'a second tap: it was begun already');
        for ($taps = 0; $taps < self::MOST_TAPS && $import->refresh()->phase->value !== 'done'; $taps++) {
            $this->tapAs(Nav::to('ppi', 'step'));
        }
        $this->tapAs($go);
        self::assertSame(Words::CHANGED_SINCE, $this->popup(), 'nor once it is over');
        self::assertSame(1, User::query()->where('telegram_id', 501)->count());
        self::assertSame('25000.00', User::query()->where('telegram_id', 501)->sole()->balance(), 'its balance brought once');
    }

    /**
     * A start refused — the import read before this version, say (READ_BEFORE) — is said over the review, whole (a
     * popup would cut it at 200 characters), where «⏹ لغو انتقال» is, as the panel says it under its review; nothing
     * starts.
     */
    public function testARefusedStartIsSaidOverTheReview(): void
    {
        $this->reviewed();
        $import = Import::query()->sole();
        $survey = (array) $import->survey;
        unset($survey['counts']['emojis']);
        $import->forceFill(['survey' => $survey])->save();

        $this->tapAs(Nav::to('ppi', 'go', $import->id));
        self::assertStringContainsString(Fmt::e(ImportRefusals::READ_BEFORE), $this->lastSaid(), 'said whole');
        self::assertStringContainsString('آنچه در ربات قبلی پیدا شد', $this->lastSaid(), 'over the review');
        self::assertContains(Nav::to('ppi', 'cancel'), $this->offered(), '«⏹ لغو انتقال» on it');
        self::assertSame('review', $import->refresh()->phase->value, 'nothing started');
    }

    /** A report deleted meanwhile — in the panel, or by the yes tapped twice — opens the imports, never a refusal. */
    public function testAReportGoneMeanwhileOpensTheImports(): void
    {
        $this->reviewed();
        $id = Import::query()->sole()->id;
        $this->tapAs(Nav::to('ppi', 'cancel'));
        $this->tapAs($this->marked(Nav::to('ppi', 'cancelled')));

        $this->tapAs(Nav::to('ppio', 'gone', $id));
        self::assertSame(0, Import::query()->count());
        foreach ([Nav::to('ppio', 'gone', $id), Nav::to('ppio', 'show', $id), Nav::to('ppiq', 'show', $id), Nav::to('ppiq', 'pg', $id, 2)] as $tap) {
            $this->tapAs($tap);
            self::assertStringContainsString('هنوز انتقالی انجام نشده است', $this->lastSaid(), $tap);
        }
    }

    /** The old database's password, never kept: typed, it can be taken out again — there is no kept one to stay with. */
    public function testATypedDatabasePasswordCanBeTakenOut(): void
    {
        $this->tapAs(Nav::to('ppid', 'e', 4));
        $this->sayAs('s3cret-pass');
        self::assertStringNotContainsString('s3cret-pass', implode("\n", $this->said()));

        self::assertContains('deleteMessage', $this->calls());

        $this->tapAs(Nav::to('ppid', 'e', 4));
        self::assertContains(Nav::to('ppid', 'x', 'password'), $this->callbacks(0));
        self::assertNotContains(Nav::to('ppid', 'k', 'password'), $this->callbacks(0));
        $this->tapAs(Nav::to('ppid', 'x', 4));
        self::assertStringContainsString('نوشته نشده', $this->said()[0]);
    }

    /**
     * The owner's seat's, in the main shop: an agent pressing the very buttons of one in review — and the owner themselves
     * with the agent's shop on screen — starts, cancels and deletes nothing; one of the main bot's admins works it.
     */
    public function testImportsAreTheOwnersSeatsInTheMainShopAlone(): void
    {
        $this->reviewed();
        $id = Import::query()->sole()->id;
        $this->tapAs(Nav::to('ppi', 'cancel'));
        $cancel = $this->marked(Nav::to('ppi', 'cancelled'));
        $presses = [Nav::to('ppi'), Nav::to('ppi', 'go', $id), $cancel, Nav::to('ppi', 'step'), Nav::to('ppio', 'gone', $id), Nav::to('ppic', 't', 2, 0, $id), Nav::to('ppis', 'up')];
        $bot = $this->agentBot();
        foreach ($presses as $press) {
            $this->sendTo($bot, $this->tap($press, chat: self::AGENT_TELEGRAM_ID));
            self::assertStringContainsString('مدیریت فروشگاه', $this->said()[0], "{$press}: a screen it may not open is the home");
        }
        $this->tapAs(Nav::to('shop', 'pick', $bot->id));
        foreach ($presses as $press) {
            $this->tapAs($press);
            self::assertStringContainsString(Words::OLD_BUTTON, $this->said()[0], "{$press}: nor in the agent's shop");
        }
        self::assertSame(['review', null], [Import::query()->sole()->phase->value, Import::query()->sole()->choices]);

        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        $this->send($this->tap($cancel, chat: 7100));
        self::assertSame('cancelled', Import::query()->sole()->phase->value, 'an admin with the owner\'s seat');
    }

    /**
     * The other bot's backup — one panel, «DE» on the fake connector, its customer and service — sent here and read to
     * its review, with what stays behind and the warnings `$left` and `$warnings` (none, the fake bot's own survey); the
     * shop's server on the same connector and address returned.
     *
     * @param list<LeftBehind> $left
     * @param list<string> $warnings
     */
    private function reviewed(array $left = [], array $warnings = [], int $morePanels = 0): Server
    {
        $this->fakePanel();
        $berlin = $this->sellingServer('Berlin', ['base_url' => 'https://berlin.test']);
        FakeProvider::put($berlin, new ClientInfo(name: 'ali_1', enabled: true, subscriptionUrl: 'https://berlin.test/sub/ali_1'));
        $this->migrator->panels = [new ImportedPanel('de', 'DE', 'x-ui_single', 'https://berlin.test', FakeProvider::driver(), null, ['base_url' => 'https://berlin.test', 'api_token' => 't'], 1)];
        for ($n = 1; $n <= $morePanels; $n++) {
            $this->migrator->panels[] = new ImportedPanel("p{$n}", "P{$n}", 'x-ui_single', "https://p{$n}.test", FakeProvider::driver(), null, ['base_url' => "https://p{$n}.test", 'api_token' => 't'], 0);
        }
        $this->migrator->customers = [new ImportedCustomer('1', 501, 'ali', balance: '25000')];
        $this->migrator->services = [new ImportedService('s1', '1', 'de', 'ali_1')];
        if ($left !== [] || $warnings !== []) {
            $this->migrator->survey = new Survey(null, ['customers' => 1, 'balances' => 1, 'services' => 1], '25000', $this->migrator->panels, left: $left, warnings: $warnings);
        }

        $this->tapAs(Nav::to('ppi'));
        self::assertStringContainsString('هنوز انتقالی انجام نشده است', $this->said()[0]);
        $this->tapAs(Nav::to('ppis'));
        self::assertStringContainsString(FakeMigrator::LABEL, $this->said()[0], 'the bots it reads');
        self::assertContains(Nav::to('ppid'), $this->callbacks(0), 'or its database');

        $this->tapAs(Nav::to('ppis', 'up'));
        $this->telegram()->reply(['file_path' => 'documents/backup.sql']);
        $this->telegram()->raw(new Response(200, [], ImportsApiTest::DUMP));
        $this->send($this->message(null, ['document' => ['file_id' => 'dump-1', 'file_name' => 'backup.sql', 'mime_type' => 'application/sql']], self::OWNER));
        self::assertStringContainsString('در حال خواندن', implode("\n", $this->said()), 'uploaded through POST /imports, its reading begun');

        $this->tapUntil('آنچه در ربات قبلی پیدا شد');

        return $berlin;
    }

    /** «▶️ ادامه» tapped until the window says `$words`. */
    private function tapUntil(string $words): void
    {
        for ($taps = 0; $taps < self::MOST_TAPS; $taps++) {
            if (str_contains(implode("\n", $this->said()), $words)) {
                return;
            }
            $this->tapAs(Nav::to('ppi', 'step'));
        }

        self::fail("The window never said «{$words}».");
    }


    /** The place of the switch labelled `$label` among «چه چیزهایی منتقل شود»'s, as its button carries it. */
    private function switchOf(string $label): int
    {
        $this->tapAs(Nav::to('ppic'));
        foreach (array_merge(...$this->inlineKeyboard($this->windowCall())) as $button) {
            if (preg_replace('/^\S+ /u', '', (string) ($button['text'] ?? '')) === $label && preg_match('/^a:ppic:t:(\d+):/', (string) ($button['callback_data'] ?? ''), $match) === 1) {
                return (int) $match[1];
            }
        }

        self::fail("No switch «{$label}».");
    }

    /** @return array<string, mixed> The import's choices as saved */
    private function choices(): array
    {
        $choices = Import::query()->sole()->choices;

        return is_array($choices) ? $choices : [];
    }
}

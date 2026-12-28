<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Enums\Delivery;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Models\ServerInbound;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Subscriptions\Models\GrantPart;
use App\Modules\Subscriptions\Models\MigrationLeftover;
use App\Modules\Subscriptions\Models\ServerMigration;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Admin\Sections\Owner\Servers\ServerWords;
use App\Modules\Telegram\Admin\Ui\Fmt;
use App\Modules\Telegram\Admin\Ui\Icons;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Users\Enums\UserRole;
use App\Support\Persian;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Tests\BotTestCase;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * «🖥 سرورها» in the bot (Telegram\Admin\Sections\Owner\Servers): the owner's list and a server's page, a check, its
 * inbounds for sale, a new server walked through its connector's described form with «🧪 تست اتصال», its connection
 * edited with its secret kept, its test accounts, a grant to its services, a move of them, and a delete asked first —
 * every write through the panel's own routes; the main shop's admins work them as the owner does.
 */
final class OwnerServersTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner();
    }

    public function testTheOwnerOpensAServerChecksItAndChoosesItsInboundsForSale(): void
    {
        $this->fakePanel();
        $server = $this->fakeServer('آلمان');
        $inbound = $this->inbound($server, '1', ['is_selectable' => false]);

        $this->send($this->message('/admin', chat: self::OWNER));
        self::assertContains(Nav::to('sv'), $this->callbacks(0), 'the servers on the home');

        $this->send($this->tap(Nav::to('sv'), chat: self::OWNER));
        self::assertStringContainsString('🟡 آلمان', implode(' ', $this->buttonLabels(0)), 'the button is the row: its chip and name');
        self::assertContains(Nav::to('svv', 'show', $server->id), $this->callbacks(0));
        self::assertContains(Nav::to('sva'), $this->callbacks(0), '«➕ افزودن سرور»');

        $this->send($this->tap(Nav::to('svv', 'show', $server->id), chat: self::OWNER));
        self::assertStringContainsString('بررسی نشده', $this->said()[0]);

        $this->send($this->tap(Nav::to('svi', 'show', $server->id), chat: self::OWNER));
        self::assertContains(Nav::to('svi', 'sell', $inbound->id, 1, $server->id), $this->callbacks(0), 'the switch names its server too');
        $this->send($this->tap(Nav::to('svi', 'sell', $inbound->id, 1, $server->id), chat: self::OWNER));
        self::assertTrue(ServerInbound::query()->findOrFail($inbound->id)->is_selectable);
        self::assertStringContainsString('۱ اینباند · ۱ برای فروش', $this->said()[0]);
        // An older version's switch (no server in it) acts on the server last opened.
        $this->send($this->tap(Nav::to('svi', 'sell', $inbound->id, 0), chat: self::OWNER));
        self::assertFalse(ServerInbound::query()->findOrFail($inbound->id)->is_selectable);
        $this->send($this->tap(Nav::to('svi', 'sell', $inbound->id, 1, $server->id), chat: self::OWNER));

        $this->send($this->tap(Nav::to('svv', 'check', $server->id), chat: self::OWNER));
        self::assertStringContainsString('اتصال برقرار شد', $this->said()[0], 'what the check found, on the page');
        self::assertNotNull($server->refresh()->last_checked_at, 'checked through the panel\'s route');
    }

    public function testALatinServerNameIsSetApartInItsRowAndOnItsPage(): void
    {
        $this->fakePanel();
        $server = $this->fakeServer('Germany 1');
        $marked = "\u{200F}\u{2068}Germany 1\u{2069}";
        self::assertSame($marked, Fmt::name('Germany 1'), 'as the customers\' bot sets it (PremiumText::inLine())');

        $this->send($this->tap(Nav::to('sv'), chat: self::OWNER));
        self::assertStringContainsString($marked . ' · ', implode("\n", $this->buttonLabels(0)), 'its row keeps the line right to left');

        $this->send($this->tap(Nav::to('svv', 'show', $server->id), chat: self::OWNER));
        self::assertStringStartsWith('<b>' . Icons::SERVERS . ' ' . $marked . '</b>', $this->said()[0], 'its title too');
        self::assertSame('آلمان', Fmt::name('آلمان'), 'a Persian name is left as it is');
    }

    public function testTheCardReadsTheInboundsAgainAndARebeccaPanelSellsFromOneAtATime(): void
    {
        $this->fakePanel();
        $server = $this->fakeServer('آلمان');
        $this->inbound($server, '1');
        $this->send($this->tap(Nav::to('svv', 'show', $server->id), chat: self::OWNER));
        self::assertContains(Nav::to('svv', 'sync', $server->id), $this->callbacks(0), 'read again from the card itself');
        self::assertStringContainsString('اینباندهای فروش: <b>۱ از ۱</b>', $this->said()[0]);

        self::assertNull($server->last_checked_at);
        $this->send($this->tap(Nav::to('svv', 'sync', $server->id), chat: self::OWNER));
        self::assertStringContainsString('اینباندها از پنل خوانده شدند', (string) $this->popup());
        self::assertNotNull($server->refresh()->last_checked_at, 'its panel asked, through POST …/inbounds/sync');
        self::assertStringContainsString('وضعیت: <b>🟢 متصل</b>', $this->said()[0], 'the card again, as the API now has it');

        $rebecca = $this->panelServer('RB', ['driver' => 'rebecca', 'base_url' => 'https://rb.example:8000', 'serves_subscriptions' => true]);
        $this->inbound($rebecca, '3');
        $second = $this->inbound($rebecca, '4', ['is_selectable' => false]);
        $this->send($this->tap(Nav::to('svi', 'show', $rebecca->id), chat: self::OWNER));
        self::assertContains(Nav::to('svi', 'sell', $second->id, 1, $rebecca->id), $this->callbacks(0));
        $this->send($this->tap(Nav::to('svi', 'sell', $second->id, 1, $rebecca->id), chat: self::OWNER));
        self::assertStringContainsString('اول علامت «فروش» اینباند دیگر این سرور را بردارید', (string) $this->popup(), 'the API\'s refusal, said');
        self::assertFalse($second->refresh()->is_selectable);
    }

    public function testAnOlderWindowsButtonsActOnTheServerTheyShowWhicheverPageWasOpenedSince(): void
    {
        $this->fakePanel();
        $germany = $this->fakeServer('آلمان');
        $holland = $this->fakeServer('هلند');
        MigrationLeftover::query()->create(['server_id' => $germany->id, 'remote_name' => 'ali_1']);
        MigrationLeftover::query()->create(['server_id' => $holland->id, 'remote_name' => 'sara_1']);

        // Germany checked, its inbounds and its leftovers' «فراموش کردن» asked…
        $this->send($this->tap(Nav::to('svv', 'check', $germany->id), chat: self::OWNER));
        $inbound = $this->inbound($germany, '7', ['is_selectable' => false]);
        $this->send($this->tap(Nav::to('svi', 'show', $germany->id), chat: self::OWNER));
        self::assertContains(Nav::to('svi', 'sync', $germany->id), $this->callbacks(0));
        $this->send($this->tap(Nav::to('svm', 'show', $germany->id), chat: self::OWNER));
        self::assertContains(Nav::to('svm', 'forget', $germany->id), $this->callbacks(0));
        $this->send($this->tap(Nav::to('svm', 'forget', $germany->id), chat: self::OWNER));
        $forgot = $this->marked(Nav::to('svm', 'forgot', $germany->id));

        // …then Holland's inbounds opened: its card shows no test of Germany's.
        $this->send($this->tap(Nav::to('svi', 'show', $holland->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svv', 'show', $holland->id), chat: self::OWNER));
        self::assertStringNotContainsString('نتیجه بررسی اتصال', $this->said()[0], 'another server\'s check is not this one\'s');

        // The older window's buttons still act on Germany.
        $this->send($this->tap(Nav::to('svi', 'sell', $inbound->id, 1, $germany->id), chat: self::OWNER));
        self::assertTrue($inbound->refresh()->is_selectable, 'PATCH /servers/{germany}/inbounds/{id}, not Holland\'s');
        self::assertStringContainsString('آلمان', $this->said()[0]);
        $this->send($this->tap(Nav::to('svv', 'show', $holland->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svi', 'sync', $germany->id), chat: self::OWNER));
        self::assertStringContainsString('<i>مدیریت › سرورها › آلمان</i>', $this->said()[0], 'POST /servers/{germany}/inbounds/sync: Germany\'s list');
        $this->send($this->tap(Nav::to('svv', 'show', $holland->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svm', 'clean', $germany->id), chat: self::OWNER));
        self::assertStringContainsString('<i>مدیریت › سرورها › آلمان</i>', $this->said()[0], 'POST /servers/{germany}/leftovers/clean: Germany\'s moves');
        self::assertNull(MigrationLeftover::query()->where('server_id', $holland->id)->value('removed_at'), 'Holland\'s leftover untouched');
        $this->send($this->tap(Nav::to('svv', 'show', $holland->id), chat: self::OWNER));
        $this->send($this->tap($forgot, chat: self::OWNER));
        self::assertSame(['sara_1'], MigrationLeftover::pending()->pluck('remote_name')->all(), 'DELETE /servers/{germany}/leftovers: Holland\'s kept');
    }

    public function testTheInboundsPagesNameTheirServerAndAnOlderPagerStillTurns(): void
    {
        $this->fakePanel();
        $germany = $this->fakeServer('آلمان');
        $holland = $this->fakeServer('هلند');
        $inbounds = array_map(fn(int $n): ServerInbound => $this->inbound($germany, (string) $n), range(1, 11));
        $sell = static fn(ServerInbound $inbound): string => Nav::to('svi', 'sell', $inbound->id, 0, $germany->id);

        $this->send($this->tap(Nav::to('svi', 'show', $germany->id), chat: self::OWNER));
        self::assertContains(Nav::to('svi', 'page', $germany->id, 2), $this->callbacks(0), 'the pager names its server');
        self::assertNotContains($sell($inbounds[10]), $this->callbacks(0), 'ten a page');

        $this->send($this->tap(Nav::to('svv', 'show', $holland->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svi', 'page', $germany->id, 2), chat: self::OWNER));
        self::assertContains($sell($inbounds[10]), $this->callbacks(0), 'Germany\'s second page, Holland\'s opened since');
        self::assertStringContainsString('<i>مدیریت › سرورها › آلمان</i>', $this->said()[0]);

        // An older version's pager (the page alone) turns the list last opened.
        $this->send($this->tap(Nav::to('svi', 'page', 1), chat: self::OWNER));
        self::assertContains($sell($inbounds[0]), $this->callbacks(0));
        self::assertNotContains($sell($inbounds[10]), $this->callbacks(0));
    }

    public function testAMovesDraftHasOneWayOutAskedFirstOnceChanged(): void
    {
        $this->fakePanel();
        $source = $this->fakeServer('آلمان');
        $this->fakeServer('هلند');

        $this->send($this->tap(Nav::to('svmn', 'new', $source->id), chat: self::OWNER));
        $labels = array_column(array_merge(...$this->inlineKeyboard(0)), 'text', 'callback_data');
        self::assertSame(Words::BACK, $labels[Nav::to('svmn', 'quit')] ?? null, 'as it started: «⬅️ بازگشت» the one way out');
        self::assertNotContains(Words::CANCEL, $labels);

        $this->send($this->tap(Nav::to('svmn', 'ntf', 0), chat: self::OWNER));
        $buttons = array_column(array_merge(...$this->inlineKeyboard(0)), null, 'callback_data');
        self::assertSame(['🗑 کنار گذاشتن', 'danger'], [$buttons[Nav::to('svmn', 'quit')]['text'] ?? null, $buttons[Nav::to('svmn', 'quit')]['style'] ?? null], 'changed: «🗑 کنار گذاشتن», red');
        self::assertNotContains(Words::BACK, array_column($buttons, 'text'));

        $this->send($this->tap(Nav::to('svmn', 'quit'), chat: self::OWNER));
        self::assertStringContainsString('این پیش‌نویس کنار گذاشته شود؟', $this->said()[0], 'asked first, in a form\'s words');
        self::assertSame([Nav::to('svmn', 'show'), Nav::to('svmn', 'gone')], $this->callbacks(0));
        $this->send($this->tap(Nav::to('svmn', 'show'), chat: self::OWNER));
        self::assertStringContainsString('پیام به مشتری‌ها: <b>⏸ خاموش</b>', $this->said()[0], 'not dropped: the draft as it was');
        $this->send($this->tap(Nav::to('svmn', 'gone'), chat: self::OWNER));
        self::assertSame(0, ServerMigration::query()->count(), 'dropped: nothing started');
        self::assertContains(Nav::to('svmn', 'new', $source->id), $this->callbacks(0), 'back on the moves');
    }

    public function testTheFormsQuestionsSayTheValueAndTheLimitsAndPutTheDefaultBackOrClearIt(): void
    {
        $server = $this->panelServer('DE-1');
        $this->send($this->tap(Nav::to('svf', 'edit', $server->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svf', 'adv', 1), chat: self::OWNER));
        $button = static fn(array $keyboard, string $label): string => (string) (array_values(array_filter(array_merge(...$keyboard), static fn(array $one): bool => str_starts_with((string) ($one['text'] ?? ''), $label)))[0]['callback_data'] ?? self::fail("no «{$label}»"));
        $timeout = $button($this->inlineKeyboard(0), '✏️ تایم‌اوت اتصال');
        $index = substr($timeout, strlen(Nav::to('svf', 'e')) + 1);

        $this->send($this->tap($timeout, chat: self::OWNER));
        $asked = $this->said()[0];
        self::assertStringContainsString('مقدار فعلی: <code>' . Persian::digits((string) PanelConnection::DEFAULT_TIMEOUT) . '</code>', $asked, 'the value now, in Persian digits, to copy');
        self::assertStringContainsString('محدوده: از ۵ تا ۱۲۰ ثانیه', $asked, 'its limits');
        self::assertNotContains(Nav::to('svf', 'df', $index), $this->callbacks(0), 'at its default: nothing to put back');
        $this->send($this->message('۲۵', chat: self::OWNER));
        self::assertStringContainsString('تایم‌اوت اتصال (ثانیه): <b>۲۵ ثانیه</b>', implode("\n", $this->said()));

        $this->send($this->tap($timeout, chat: self::OWNER));
        self::assertContains(Nav::to('svf', 'df', $index), $this->callbacks(0), '«↩️ پیش‌فرض» once it holds another');
        $this->send($this->tap(Nav::to('svf', 'df', $index), chat: self::OWNER));
        self::assertStringContainsString('تایم‌اوت اتصال (ثانیه): <b>' . Persian::number(PanelConnection::DEFAULT_TIMEOUT) . ' ثانیه</b>', $this->said()[0], 'back as it comes, in the draft');

        $subscription = $button($this->inlineKeyboard(0), '✏️ آدرس اشتراک');
        $this->send($this->tap($subscription, chat: self::OWNER));
        $this->send($this->message('https://sub.example.com/sub', chat: self::OWNER));
        $this->send($this->tap($subscription, chat: self::OWNER));
        $clear = Nav::to('svf', 'x', substr($subscription, strlen(Nav::to('svf', 'e')) + 1));
        self::assertContains($clear, $this->callbacks(0), '«🗑 خالی کردن» for a field that may be empty and holds a value');
        $this->send($this->tap($clear, chat: self::OWNER));
        self::assertStringContainsString('آدرس اشتراک: <b>—</b>', $this->said()[0]);
        self::assertSame(['DE-1', 'https://de-1.example:2053/base'], [$server->refresh()->name, $server->base_url], 'nothing saved before «💾»');
    }

    public function testANewServerWalksItsConnectorsFormIsTestedAndAdded(): void
    {
        $this->panelHttp()->healthyPanel();
        $this->panelHttp()->healthyPanel();

        $this->send($this->tap(Nav::to('sva'), chat: self::OWNER));
        self::assertContains(Nav::to('svf', 'new', '3x-ui'), $this->callbacks(0), 'each connector to pick');

        $this->send($this->tap(Nav::to('svf', 'new', '3x-ui'), chat: self::OWNER));
        self::assertStringContainsString('نام سرور', $this->said()[0], 'its first field asked');
        self::assertStringContainsString('مثال: <code>آلمان ۱</code>', $this->said()[0], 'the input\'s placeholder as the example, its «مثلا» off');
        self::assertSame([['📋 خلاصه'], [Words::CANCEL]], array_map(static fn(array $row): array => array_column($row, 'text'), $this->inlineKeyboard(0)), 'a required field empty: no skip; the summary a way of its own');
        $this->send($this->message('DE-1', chat: self::OWNER));
        self::assertStringContainsString('ایموجی پرمیوم', $this->said()[1] ?? $this->said()[0]);
        self::assertContains(Nav::to('svf', 's', 'emoji_id'), $this->callbacks($this->buttonsCall()), 'an optional field passed by');
        self::assertContains([Words::SKIP, '📋 خلاصه'], array_map(static fn(array $row): array => array_reverse(array_column($row, 'text')), $this->inlineKeyboard($this->buttonsCall())), 'the walk\'s ways a row of their own, «⏭ رد شدن» first');

        $this->send($this->tap(Nav::to('svf', 's', 1), chat: self::OWNER));
        self::assertStringContainsString('آدرس پنل', $this->said()[0]);
        $this->send($this->message('https://panel.example:2053/base/', chat: self::OWNER));
        $this->send($this->tap(Nav::to('svf', 'c', 3, 0), chat: self::OWNER));
        self::assertStringContainsString('✍️', $this->said()[0], 'the token asked once the way in is picked');
        $this->send($this->message('tok-1', chat: self::OWNER));
        self::assertContains('deleteMessage', $this->calls(), 'taken out of the chat');

        $card = implode("\n", $this->said());
        self::assertStringContainsString('DE-1', $card, 'the walk ends on the card');
        self::assertStringContainsString('تازه نوشته شده', $card, 'a secret typed is never shown back');
        self::assertStringNotContainsString('tok-1', $card);

        $this->send($this->tap(Nav::to('svf', 'test'), chat: self::OWNER));
        self::assertStringContainsString('اتصال برقرار شد', $this->said()[0], 'tested before anything is saved');
        self::assertSame(0, Server::query()->count());

        $this->send($this->tap(Nav::to('svf', 'save'), chat: self::OWNER));
        $server = Server::query()->sole();
        self::assertSame(['DE-1', '3x-ui', 'tok-1', 'https://panel.example:2053/base'], [$server->name, $server->driver, $server->api_token, $server->base_url]);
        self::assertStringContainsString('🖥 ' . Fmt::name('DE-1'), $this->said()[0], 'its page, with what its panel answered');
        self::assertStringContainsString('اتصال برقرار شد', $this->said()[0]);
    }

    public function testTheFormsCardHasOneWayOutAskedFirstOnceSomethingIsChanged(): void
    {
        $server = $this->panelServer('DE-1');
        $this->send($this->tap(Nav::to('svf', 'edit', $server->id), chat: self::OWNER));
        $labels = array_column(array_merge(...$this->inlineKeyboard(0)), 'text', 'callback_data');
        self::assertSame(Words::SAVE, $labels[Nav::to('svf', 'save')] ?? null, 'the one save word');
        self::assertSame(Words::BACK, $labels[Nav::to('svf', 'quit')] ?? null, 'nothing changed: «⬅️ بازگشت» the one way out');
        self::assertNotContains(Words::CANCEL, $labels);

        $this->send($this->tap(Nav::to('svf', 'e', 0), chat: self::OWNER));
        $this->send($this->message('DE-2', chat: self::OWNER));
        $buttons = array_column(array_merge(...$this->inlineKeyboard($this->buttonsCall())), null, 'callback_data');
        self::assertSame(['🗑 کنار گذاشتن', 'danger'], [$buttons[Nav::to('svf', 'quit')]['text'] ?? null, $buttons[Nav::to('svf', 'quit')]['style'] ?? null], 'changed: the one way out «🗑 کنار گذاشتن», red');
        self::assertNotContains(Words::BACK, array_column($buttons, 'text'), 'no second way out');

        // The way out — an older window's «⬅️ بازگشت» too, the same button — asks first.
        $this->send($this->tap(Nav::to('svf', 'quit'), chat: self::OWNER));
        self::assertStringContainsString('تغییرها کنار گذاشته شوند؟', $this->said()[0]);
        self::assertSame([Nav::to('svf', 'show'), Nav::to('svf', 'gone')], $this->callbacks(0), 'asked first: «✖️ انصراف» back to the card, the yes drops it');
        self::assertSame('danger', $this->inlineKeyboard(0)[0][1]['style'] ?? null);
        $this->send($this->tap(Nav::to('svf', 'show'), chat: self::OWNER));
        self::assertStringContainsString('نام سرور: <b>DE-2</b>', $this->said()[0], 'not dropped: the draft as it was');
        $this->send($this->tap(Nav::to('svf', 'gone'), chat: self::OWNER));
        self::assertSame('DE-1', $server->refresh()->name, 'dropped: nothing saved');
        self::assertStringContainsString('🖥 ' . Fmt::name('DE-1'), $this->said()[0], 'back on its page');
    }

    public function testEditingTheConnectionKeepsItsSecretAndARefusalIsSaidUnderItsField(): void
    {
        $server = $this->panelServer('DE-1');
        $this->send($this->tap(Nav::to('svv', 'check', $server->id), chat: self::OWNER));
        self::assertStringContainsString('نتیجه بررسی اتصال', $this->said()[0]);

        $this->send($this->tap(Nav::to('svf', 'edit', $server->id), chat: self::OWNER));
        self::assertStringContainsString('تنظیمات اتصال', $this->said()[0]);
        self::assertStringContainsString('ذخیره شده', $this->said()[0], 'the token kept, never shown');

        $this->send($this->tap(Nav::to('svf', 'e', 0), chat: self::OWNER));
        $this->send($this->message('DE-2', chat: self::OWNER));
        self::assertStringContainsString('تغییرها هنوز ذخیره نشده‌اند', implode("\n", $this->said()));

        $this->send($this->tap(Nav::to('svf', 'save'), chat: self::OWNER));
        $server->refresh();
        self::assertSame(['DE-2', 'tok-1'], [$server->name, $server->api_token], 'renamed, its token kept');
        self::assertStringNotContainsString('نتیجه بررسی اتصال', implode("\n", $this->said()), 'a check made with the settings before is not shown for the ones now');

        // A moved address without the token again: the API's words under the field, the draft kept.
        $this->send($this->tap(Nav::to('svf', 'edit', $server->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svf', 'e', 2), chat: self::OWNER));
        $this->send($this->message('https://other.example', chat: self::OWNER));
        self::assertStringContainsString('⚠️', implode("\n", $this->said()), 'the token\'s `moved` words said before the save');
        $this->send($this->tap(Nav::to('svf', 'save'), chat: self::OWNER));
        self::assertNotNull($this->popup(), 'refused');
        self::assertSame('https://de-1.example:2053/base', $server->refresh()->base_url);
    }

    public function testItsTestAccountsGrantsAndMovesAreTheOwners(): void
    {
        $this->fakePanel();
        $server = $this->sellingServer('آلمان');
        $other = $this->sellingServer('هلند');
        $plan = $this->plan([], $server);
        $this->subscription($this->customer(), $plan, $server, 'ali');

        // The test-account card is the catalog's (tsrv), opened from the server and back to it.
        $this->send($this->tap(Nav::to('svv', 'show', $server->id), chat: self::OWNER));
        self::assertContains(Nav::to('tsrv', 'srv', $server->id, 'v'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('tsrv', 'srv', $server->id, 'v'), chat: self::OWNER));
        self::assertStringContainsString('اکانت تست «آلمان»', $this->said()[0]);
        self::assertStringContainsString('مدیریت › سرورها › آلمان', $this->said()[0], 'in the server\'s path');
        self::assertContains(Nav::to('svv'), $this->callbacks(0), 'back to the server it was opened from');
        $switch = array_values(array_filter($this->callbacks(0), static fn(string $data): bool => preg_match('/^a:tsrv:[a-z]+:test_enabled(:|\z)/', $data) === 1))[0] ?? self::fail('no switch');
        $this->send($this->tap($switch, chat: self::OWNER));
        self::assertTrue((bool) $server->refresh()->test_enabled, 'switched through PUT …/test-account');

        $this->send($this->tap(Nav::to('svg', 'show', $server->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svgn', 'new', $server->id), chat: self::OWNER));
        self::assertStringContainsString('تعداد روز', $this->said()[0]);
        $this->send($this->tap(Nav::to('svgn', 'p', 0, 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svgn', 's', 1), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svgn', 's', 2), chat: self::OWNER));
        self::assertStringContainsString('به ۱ سرویس روی این سرور اضافه می‌شود', $this->said()[0], 'whom it reaches');
        $this->send($this->tap(Nav::to('svgn', 'save'), chat: self::OWNER));
        self::assertSame(1, GrantPart::query()->count());
        self::assertStringContainsString('افزودن زمان و حجم شروع شد', (string) $this->popup());
        self::assertStringContainsString('۳ روز', $this->said()[0], 'the grant on its list');
        self::assertContains(Nav::to('svg', 'stop', GrantPart::query()->sole()->id), $this->callbacks($this->buttonsCall()), 'the one under way stopped from there');
        $this->send($this->tap(Nav::to('svg', 'stop', 999), chat: self::OWNER));
        self::assertStringNotContainsString('لغو شود؟', $this->said()[0], 'a grant not of this server: nothing to ask');

        $this->send($this->tap(Nav::to('svmn', 'new', $server->id), chat: self::OWNER));
        self::assertNotContains(Nav::to('svmn', 'start'), $this->callbacks(0), 'no target yet');
        $this->send($this->tap(Nav::to('svmn', 'tgt', $other->id), chat: self::OWNER));
        self::assertStringContainsString('۱ سرویس منتقل می‌شود', $this->said()[0]);
        $this->send($this->tap(Nav::to('svmn', 'start'), chat: self::OWNER));
        self::assertStringContainsString('انتقال سرویس‌ها شروع شد', (string) $this->popup());
        $job = ServerMigration::query()->sole()->id;
        self::assertContains(Nav::to('svm', 'cancel', $job), $this->callbacks($this->buttonsCall()));
        $this->send($this->tap(Nav::to('svm', 'cancel', $job), chat: self::OWNER));
        self::assertContains(Nav::to('svm', 'cancelled', $job), $this->callbacks(0), 'asked first');
        $this->send($this->tap(Nav::to('svm', 'cancelled', $job), chat: self::OWNER));
        self::assertSame('cancelled', ServerMigration::query()->sole()->status->value);
    }

    public function testAGrantsTrafficIsShownWithTheDecimalsTyped(): void
    {
        $this->fakePanel();
        $server = $this->sellingServer('آلمان');
        $this->subscription($this->customer(), $this->plan([], $server), $server, 'ali');

        $this->send($this->tap(Nav::to('svgn', 'new', $server->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svgn', 's', 0), chat: self::OWNER));
        $this->send($this->message('۱٫۵', chat: self::OWNER));
        $this->send($this->tap(Nav::to('svgn', 's', 2), chat: self::OWNER));
        self::assertStringContainsString('حجم (گیگابایت): <b>۱٫۵ گیگابایت</b>', $this->said()[0], 'never rounded to 2: what is sent is 1.5');
    }

    public function testTheMoveFormPagesItsTargetsAndItsSwitchesCarryTheirValue(): void
    {
        $this->fakePanel();
        $server = $this->sellingServer('آلمان');
        $this->subscription($this->customer(), $this->plan([], $server), $server, 'ali');
        $targets = [];
        for ($n = 1; $n <= 45; $n++) {
            $targets[] = $this->sellingServer('S' . $n);
        }

        $this->send($this->tap(Nav::to('svmn', 'new', $server->id), chat: self::OWNER));
        self::assertContains(Nav::to('svmn', 'dis', 1), $this->callbacks(0), 'each switch carries the value it sets');
        self::assertContains(Nav::to('svmn', 'ntf', 0), $this->callbacks(0));
        $this->send($this->tap(Nav::to('svmn', 'ntf', 0), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svmn', 'ntf', 0), chat: self::OWNER));
        self::assertContains(Nav::to('svmn', 'ntf', 1), $this->callbacks(0), 'a second tap leaves it off');

        $this->send($this->tap(Nav::to('svmn', 'target', 1), chat: self::OWNER));
        self::assertLessThanOrEqual(100, count($this->callbacks(0)), 'within Telegram\'s keyboard');
        self::assertNotContains(Nav::to('svmn', 'tgt', $targets[44]->id), $this->callbacks(0), 'the 45th on the next page');
        self::assertContains(Nav::to('svmn', 'target', 2), $this->callbacks(0));
        $this->send($this->tap(Nav::to('svmn', 'target', 2), chat: self::OWNER));
        self::assertContains(Nav::to('svmn', 'tgt', $targets[44]->id), $this->callbacks(0));
        $this->send($this->tap(Nav::to('svmn', 'tgt', $targets[44]->id), chat: self::OWNER));
        self::assertStringContainsString('سرور مقصد: <b>' . Fmt::name('S45') . '</b>', $this->said()[0]);
    }

    public function testDeletingAServerIsAskedFirstAndRefusedWhileItHasServices(): void
    {
        $this->fakePanel();
        $busy = $this->sellingServer('آلمان');
        $this->subscription($this->customer(), $this->plan([], $busy), $busy, 'ali');
        $idle = $this->fakeServer('هلند');

        $this->send($this->tap(Nav::to('svv', 'gone', $busy->id), chat: self::OWNER));
        self::assertStringContainsString('اشتراک روی این سرور است', (string) $this->popup(), 'the API\'s refusal in a popup');
        self::assertNotNull(Server::query()->find($busy->id));
        self::assertSame($busy->id, Subscription::query()->sole()->server_id, 'its service on it still');

        $this->send($this->tap(Nav::to('svv', 'del', $idle->id), chat: self::OWNER));
        self::assertStringContainsString('هلند', $this->said()[0], 'which one, in the question');
        self::assertContains(Nav::to('svv', 'gone', $idle->id), $this->callbacks(0));
        self::assertNotNull(Server::query()->find($idle->id), 'asked, nothing done yet');
        $this->send($this->tap(Nav::to('svv', 'gone', $idle->id), chat: self::OWNER, message: ['message_id' => 41]));
        self::assertStringContainsString(Words::OLD_WINDOW, $this->lastSaid());
        self::assertNotNull(Server::query()->find($idle->id), 'a yes left in an old message deletes nothing');

        $this->send($this->tap(Nav::to('svv', 'gone', $idle->id), chat: self::OWNER));
        self::assertNull(Server::query()->find($idle->id));
        $this->send($this->tap(Nav::to('svv', 'gone', $idle->id), chat: self::OWNER));
        self::assertNotNull($this->popup(), 'tapped twice: it is gone, said');
        self::assertSame([$busy->id], Server::query()->pluck('id')->all(), 'and no other with it');
    }

    /** What is no panel's address is refused at the save, the draft kept, and the panel at the address kept is not moved. */
    public function testAPanelsAddressThatIsNoneIsRefusedAndNothingIsSaved(): void
    {
        $server = $this->panelServer('DE-1');
        $this->tapAs(Nav::to('svf', 'edit', $server->id));
        foreach (['de-1.example:2053', 'ftp://de-1.example', 'javascript:alert(1)', 'https://root:s3cret@de-1.example:2053', "https://de-1.example\nhttps://evil.example", 'https://de-1.example/?a=1'] as $typed) {
            Carbon::setTestNow(now()->addSeconds(10));
            $this->tapAs(Nav::to('svf', 'e', 'base_url'));
            $this->sayAs($typed);
            $this->tapAs(Nav::to('svf', 'e', 'api_token'));
            $this->sayAs('tok-2');
            $this->tapAs(Nav::to('svf', 'save'));
            self::assertStringContainsString('⚠️', implode("\n", [(string) $this->popup(), ...$this->said()]), $typed);
            self::assertSame(['https://de-1.example:2053/base', 'tok-1'], [$server->refresh()->base_url, $server->api_token], $typed);
        }
        self::assertSame([], $this->panelHttp()->calls(), 'no panel asked at any of them');
    }

    public function testAServerWhosePanelHasNoInboundsIsSaidToBeSoldWholeWithNothingToReadOrPick(): void
    {
        $server = $this->hiddifyServer('HD', ['serves_subscriptions' => true]);

        $this->send($this->tap(Nav::to('sv'), chat: self::OWNER));
        $row = implode(' ', $this->buttonLabels(0));
        self::assertStringContainsString(Fmt::name('HD') . ' · ۰ سرویس · کل سرور', $row, 'its row says it is sold whole');
        self::assertStringNotContainsString('اینباند', $row, 'no inbounds to count');

        $this->send($this->tap(Nav::to('svv', 'show', $server->id), chat: self::OWNER));
        self::assertStringContainsString(ServerWords::SOLD_WHOLE, $this->said()[0], 'the inbounds card\'s sentence');
        self::assertStringNotContainsString('اینباندهای فروش', $this->said()[0], 'no «۰ از ۰»');
        self::assertNotContains(Nav::to('svv', 'sync', $server->id), $this->callbacks(0), 'nothing to read from the panel');
        self::assertNotContains(Nav::to('svi', 'show', $server->id), $this->callbacks(0), 'nothing to pick');
        self::assertContains(Nav::to('svf', 'edit', $server->id), $this->callbacks(0), 'its connection still edited');

        // An older window's buttons: its inbounds page and its reads say so, and ask the panel nothing.
        $this->send($this->tap(Nav::to('svi', 'show', $server->id), chat: self::OWNER));
        self::assertStringContainsString(ServerWords::SOLD_WHOLE, $this->said()[0]);
        self::assertStringNotContainsString('خواندن دوباره از پنل', $this->said()[0], 'never offered to read inbounds that are not there');
        self::assertNotContains(Nav::to('svi', 'sync', $server->id), $this->callbacks(0));
        $this->send($this->tap(Nav::to('svi', 'sync', $server->id), chat: self::OWNER));
        self::assertStringContainsString(ServerWords::SOLD_WHOLE, $this->said()[0]);
        $this->send($this->tap(Nav::to('svv', 'sync', $server->id), chat: self::OWNER));
        self::assertSame(ServerWords::SOLD_WHOLE, $this->popup());
        self::assertNull($server->refresh()->last_checked_at, 'its panel never asked');

        // A check's verdict: the server sold whole, not «۰ اینباند (۰ فعال)».
        $probe = ['ok' => true, 'status' => null, 'inbounds' => [], 'serves_subscriptions' => true, 'subscription_probed' => true];
        self::assertSame('✅ <b>اتصال برقرار شد</b> · کل سرور فروخته می‌شود', ServerWords::probe($probe, $this->described('hiddify'))[0]);
        self::assertSame('✅ <b>اتصال برقرار شد</b> · ۰ اینباند (۰ فعال)', ServerWords::probe($probe, $this->described('3x-ui'))[0]);
    }

    public function testAPanelThatServesNoLinksIsToldWhatToDoInItsConnectorsWords(): void
    {
        $threeXui = $this->panelServer('XU', ['serves_subscriptions' => false, 'is_active' => true]);
        $hiddify = $this->hiddifyServer('HD', ['serves_subscriptions' => false, 'is_active' => false]);
        $turnOn = (string) ServerWords::noLinks($this->described('3x-ui'));
        $fillIn = (string) ServerWords::noLinks($this->described('hiddify'));
        self::assertStringContainsString('روشن کنید', $turnOn, '3x-ui: its subscription service switched on');
        self::assertStringNotContainsString('آدرس اشتراک', $turnOn, 'a prefix never makes a 3x-ui panel serve links');
        self::assertStringContainsString('«آدرس اشتراک»', $fillIn, 'Hiddify: the prefix filled in');
        self::assertStringNotContainsString('روشن کنید', $fillIn, 'Hiddify has no subscription service to switch on');
        self::assertNull(ServerWords::noLinks($this->described('marzban')), 'a panel that always serves links says nothing');

        $this->send($this->tap(Nav::to('svv', 'show', $threeXui->id), chat: self::OWNER));
        $page = $this->said()[0];
        self::assertStringContainsString('سرور لینک اشتراک نمی‌دهد؛ ' . Fmt::e($turnOn), $page, 'why nothing is sold on it (ServerReadiness)');
        self::assertStringContainsString('لینک اشتراک: <b>⛔️ ساخته نمی‌شود</b>', $page);
        self::assertSame(1, substr_count($page, Fmt::e($turnOn)), 'said once: the reason over the card carries it');

        // Switched off, the reason is that: the card says what to do about its links.
        $this->send($this->tap(Nav::to('svv', 'show', $hiddify->id), chat: self::OWNER));
        self::assertStringContainsString('سرور غیرفعال است.', $this->said()[0]);
        self::assertStringContainsString('لینک اشتراک: <b>⛔️ ساخته نمی‌شود</b> — ' . Fmt::e($fillIn), $this->said()[0]);

        $probe = ['ok' => true, 'status' => null, 'inbounds' => [], 'serves_subscriptions' => false, 'subscription_probed' => true];
        // Both connectors say they give configs: as the panel says it, those could be delivered instead — unless the
        // server's own capabilities, where known (its page, its saved form), say it gives none.
        $instead = ' به جای آن می‌توانید «تحویل سرویس» را «کانفیگ» کنید.';
        self::assertSame('⚠️ لینک اشتراک برای مشتریان ساخته نمی‌شود و این سرور قابل فروش نیست. ' . Fmt::e($fillIn) . $instead, ServerWords::probe($probe, $this->described('hiddify'))[1]);
        self::assertSame('⚠️ لینک اشتراک برای مشتریان ساخته نمی‌شود و این سرور قابل فروش نیست. ' . Fmt::e($turnOn) . $instead, ServerWords::probe($probe, $this->described('3x-ui'))[1]);
        self::assertSame('⚠️ لینک اشتراک برای مشتریان ساخته نمی‌شود و این سرور قابل فروش نیست. ' . Fmt::e($fillIn), ServerWords::probe($probe, $this->described('hiddify'), configs: false)[1], "a server that cannot give them (a Hiddify one whose links' start is unknown) is not told so");
        self::assertSame('⚠️ لینک اشتراک برای مشتریان ساخته نمی‌شود و این سرور قابل فروش نیست.', ServerWords::probe($probe)[1], 'no connector described: no advice of another\'s');
        self::assertStringEndsWith('مشتری لینک اشتراک و کانفیگ‌ها را می‌گیرد.', ServerWords::probe(['serves_subscriptions' => true] + $probe, null, Delivery::Both)[1], 'what a customer gets, delivering both');
        self::assertStringEndsWith('مشتری لینک اشتراک را می‌گیرد.', ServerWords::probe(['serves_subscriptions' => true] + $probe)[1]);
    }

    public function testTheFormsConnectionTestIsReadWithTheDraftsDelivery(): void
    {
        // Its panel's subscription service is off: no links — which a server delivering configs needs none of.
        $this->panelHttp()->healthyPanel(subscriptions: false);
        $server = $this->panelServer('DE-1', ['serves_subscriptions' => false, 'meta' => ['delivery' => 'configs']]);

        $this->send($this->tap(Nav::to('svf', 'edit', $server->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svf', 'test'), chat: self::OWNER));

        $card = implode("\n", $this->said());
        self::assertStringContainsString('🧪 نتیجه تست اتصال', $card);
        self::assertStringContainsString('لینک اشتراک لازم نیست', $card, "the draft's «تحویل سرویس», as the panel reads it");
        self::assertStringNotContainsString('قابل فروش نیست', $card);

        // Delivering the link, it is not sellable — and, the server giving configs, told it could deliver those instead.
        $this->panelHttp()->healthyPanel(subscriptions: false);
        $server->update(['meta' => ['delivery' => 'subscription']]);
        $this->send($this->tap(Nav::to('svf', 'edit', $server->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svf', 'test'), chat: self::OWNER));
        $card = implode("\n", $this->said());
        self::assertStringContainsString('قابل فروش نیست', $card);
        self::assertStringContainsString('به جای آن می‌توانید «تحویل سرویس» را «کانفیگ» کنید.', $card);
    }

    public function testTheFormsConnectionTestReadsWhetherTheTestedServerGivesConfigsFromTheProbe(): void
    {
        // Its last check found where its links start; its panel tells none now (an admin, not its super admin).
        $server = $this->hiddifyServer('HD', ['serves_subscriptions' => true]);
        $fillIn = Fmt::e((string) ServerWords::noLinks($this->described('hiddify')));
        $tellsNone = fn() => $this->panelHttp()->raw(
            self::answer(['name' => 'Owner', 'uuid' => '0f1e2d3c-4b5a-4968-8776-655443322110', 'mode' => 'admin']),
            self::answer(['version' => '14.2.0']),
            self::answer(['stats' => ['system' => ['cpu_percent' => 6.25, 'num_cpus' => 4, 'ram_used' => 1.0, 'ram_total' => 4.0, 'disk_used' => 8.0, 'disk_total' => 40.0, 'total_connections' => 12], 'top5' => []], 'usage_history' => []]),
            self::answer(['users' => [], 'me_uuid' => '0f1e2d3c-4b5a-4968-8776-655443322110']),
        );

        $tellsNone();
        $this->send($this->tap(Nav::to('svf', 'edit', $server->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svf', 'test'), chat: self::OWNER));
        $card = implode("\n", $this->said());
        self::assertStringContainsString('⚠️ لینک اشتراک برای مشتریان ساخته نمی‌شود و این سرور قابل فروش نیست. ' . $fillIn, $card);
        self::assertStringNotContainsString('به جای آن', $card, 'its configs come from under its links: no way round them');

        // Delivering configs: a panel that tells no links gives none either — unsellable so, as the web panel says it.
        $server->update(['meta' => ['delivery' => 'configs']]);
        $tellsNone();
        $this->send($this->tap(Nav::to('svf', 'edit', $server->id), chat: self::OWNER));
        $this->send($this->tap(Nav::to('svf', 'test'), chat: self::OWNER));
        $card = implode("\n", $this->said());
        self::assertStringContainsString('⚠️ پنل این سرور کانفیگ نمی‌دهد و با «تحویل سرویس» «کانفیگ» قابل فروش نیست.', $card);
        self::assertStringNotContainsString('لینک اشتراک لازم نیست', $card);
    }

    public function testATestedServerThatGivesNoConfigsIsUnsellableDeliveringThem(): void
    {
        $probe = ['ok' => true, 'status' => null, 'inbounds' => [], 'serves_subscriptions' => false, 'subscription_probed' => true];
        $none = ['capabilities' => ['inbounds' => false, 'link_rotation' => true, 'configs' => false]] + $probe;
        $some = ['capabilities' => ['configs' => true] + $none['capabilities']] + $probe;
        $unsellable = static fn(string $label): string => "⚠️ پنل این سرور کانفیگ نمی‌دهد و با «تحویل سرویس» «{$label}» قابل فروش نیست.";

        self::assertSame($unsellable('کانفیگ'), ServerWords::probe($none, $this->described('hiddify'), Delivery::Configs)[1]);
        self::assertSame($unsellable('لینک اشتراک و کانفیگ'), ServerWords::probe(['serves_subscriptions' => true] + $none, $this->described('hiddify'), Delivery::Both)[1], 'both: the configs are half of it');
        self::assertSame($unsellable('کانفیگ'), ServerWords::probe($none, $this->described('3x-ui'), Delivery::Configs, configs: true)[1], 'the probe\'s word on the server it tested first');
        self::assertStringContainsString('لینک اشتراک لازم نیست', ServerWords::probe($some, $this->described('3x-ui'), Delivery::Configs, configs: false)[1]);
        self::assertStringEndsWith('به جای آن می‌توانید «تحویل سرویس» را «کانفیگ» کنید.', ServerWords::probe($some, $this->described('hiddify'))[1]);
        self::assertSame($unsellable('کانفیگ'), ServerWords::probe($probe, $this->described('nxpanel'), Delivery::Configs, configs: false)[1], 'none in the probe: the server\'s own');
        self::assertStringContainsString('لینک اشتراک لازم نیست', ServerWords::probe($probe, null, Delivery::Configs)[1], 'nothing known: nothing said against it');
    }

    public function testACustomServersCardSaysHowItsRecipeSignsIn(): void
    {
        $recipe = Recipe::parse(RecipeTest::marzban())->toArray();
        $server = $this->panelServer('CP', ['driver' => 'custom', 'base_url' => 'https://panel.example', 'api_token' => null, 'username' => 'admin', 'meta' => ['recipe' => $recipe]]);

        foreach (['login' => "احراز هویت: <b>نام کاربری و رمز (\u{2068}admin\u{2069})</b>", 'token' => "احراز هویت: <b>توکن \u{2068}API\u{2069}</b>", 'none' => 'احراز هویت: <b>بدون ورود</b>'] as $mode => $said) {
            $server->update(['meta' => ['recipe' => ['auth' => ['mode' => $mode]] + $recipe]]);
            $this->send($this->tap(Nav::to('svv', 'show', $server->id), chat: self::OWNER));
            self::assertStringContainsString($said, $this->said()[0], "a recipe signing in by {$mode}");
        }
    }

    public function testAServerDeliveringConfigsSaysSoAndSellsWithoutSubscriptionLinks(): void
    {
        $this->fakePanel();
        $server = $this->fakeServer('آلمان', ['serves_subscriptions' => false, 'meta' => ['delivery' => 'configs']]);

        $this->send($this->tap(Nav::to('svv', 'show', $server->id), chat: self::OWNER));
        $page = $this->said()[0];
        self::assertStringContainsString('تحویل سرویس: <b>کانفیگ</b>', $page);
        self::assertStringContainsString('لینک اشتراک: <b>' . Fmt::e(ServerWords::linksUnneeded(Delivery::Configs)) . '</b>', $page);
        self::assertStringNotContainsString('فعلا چیزی روی این سرور فروخته', $page, 'a panel serving no links costs it nothing');

        $probe = ['ok' => true, 'status' => null, 'inbounds' => [], 'serves_subscriptions' => false, 'subscription_probed' => true];
        self::assertStringContainsString('لینک اشتراک لازم نیست', ServerWords::probe($probe, null, Delivery::Configs)[1]);
        self::assertSame('⚠️ لینک اشتراک برای مشتریان ساخته نمی‌شود و این سرور قابل فروش نیست.', ServerWords::probe($probe, null, Delivery::Both)[1], 'both needs the link');

        // Delivering both, a panel serving no links is unsellable again — and the card says why.
        $server->update(['meta' => ['delivery' => 'both']]);
        $this->send($this->tap(Nav::to('svv', 'show', $server->id), chat: self::OWNER));
        self::assertStringContainsString('تحویل سرویس: <b>لینک اشتراک و کانفیگ</b>', $this->said()[0]);
        self::assertStringContainsString('لینک اشتراک: <b>⛔️ ساخته نمی‌شود</b>', $this->said()[0]);

        // The connection's form offers «تحویل سرویس» among its advanced settings (the described form draws it).
        $this->send($this->tap(Nav::to('svf', 'edit', $server->id), chat: self::OWNER));
        $advanced = array_values(array_filter(array_merge(...$this->inlineKeyboard($this->buttonsCall())), static fn(array $button): bool => str_contains((string) $button['text'], 'تنظیمات پیشرفته')));
        self::assertCount(1, $advanced);
        $this->send($this->tap((string) $advanced[0]['callback_data'], chat: self::OWNER));
        self::assertStringContainsString('تحویل سرویس', implode("\n", [...$this->said(), ...$this->buttonLabels($this->buttonsCall())]));
    }

    public function testAShopsAdminWorksTheServersAsTheOwnerDoes(): void
    {
        $this->fakePanel();
        $server = $this->fakeServer('آلمان');
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);

        $this->send($this->message('/admin', chat: 7100));
        self::assertContains(Nav::to('sv'), $this->callbacks(0), 'the servers, on the home');

        $this->send($this->tap(Nav::to('svv', 'del', $server->id), chat: 7100));
        self::assertContains(Nav::to('svv', 'gone', $server->id), $this->callbacks(0), 'asked first, not the home');
        $this->send($this->tap(Nav::to('svv', 'gone', $server->id), chat: 7100));
        self::assertNull(Server::query()->find($server->id), 'deleted through the panel\'s route');
    }

    /**
     * A Hiddify Manager server — a panel without inbounds, sold whole —, as the owner added it.
     *
     * @param array<string, mixed> $overrides
     */
    private function hiddifyServer(string $name, array $overrides = []): Server
    {
        return Server::query()->create($overrides + [
            'name' => $name,
            'driver' => 'hiddify',
            'base_url' => 'https://hd.example/AdminPath',
            'api_token' => '0f1e2d3c-4b5a-4968-8776-655443322110',
        ]);
    }

    /** A Hiddify panel's answer: JSON, as every answer of its API is. */
    private static function answer(mixed $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /**
     * Connector `$key` as GET /servers/drivers describes it to the bot (decoded JSON).
     *
     * @return array<string, mixed>
     */
    private function described(string $key): array
    {
        $driver = $this->service(ProviderRegistry::class)->find($key);
        self::assertNotNull($driver, "the connector {$key}");

        return (array) json_decode((string) json_encode($driver->describe()->toArray()), true);
    }
}

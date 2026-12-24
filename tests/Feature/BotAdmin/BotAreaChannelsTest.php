<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\BotSettings;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Models\BotChannel;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\ReportGroupState;
use App\Modules\Telegram\Reports\ReportSettings;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Session\SessionStore;
use App\Modules\Users\Enums\UserRole;
use App\Support\Persian;
use Tests\BotTestCase;
use Tests\Support\FakeTelegram;

/**
 * «📢 کانال‌های اجباری» and «📋 گروه گزارش‌ها» from the bot (Sections\Bot): the rule's switch, a channel added by its link
 * (the panel's check of the bot's rights answering), checked, moved and removed, asked first; the report group connected
 * by its link, tested and disconnected, asked first.
 */
final class BotAreaChannelsTest extends BotTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->customer(['telegram_id' => self::OWNER, 'role' => UserRole::Admin]);
        $this->linkOwner(self::OWNER);
    }

    public function testAChannelIsAddedCheckedMovedAndRemoved(): void
    {
        $first = $this->channel(-1001000000009, 'کانال قدیمی');

        $this->send($this->tap(Nav::to('ch'), chat: self::OWNER));
        self::assertStringContainsString('خاموش است و این لیست اعمال نمی‌شود', $this->said()[0]);
        self::assertContains(Nav::to('ch', 'join', 1), $this->callbacks(0), 'the switch carries the value it sets');
        $this->send($this->tap(Nav::to('ch', 'join', 1), chat: self::OWNER));
        self::assertFalse($this->service(BotSettings::class)->joinRequired(), 'on holds customers back: asked first');
        self::assertContains(Nav::to('ch', 'join', 1, 'y'), $this->callbacks(0));
        $this->send($this->tap(Nav::to('ch', 'join', 1, 'y'), chat: self::OWNER));
        self::assertTrue($this->service(BotSettings::class)->joinRequired(), 'the rule, through the panel\'s route');
        $this->send($this->tap(Nav::to('ch', 'join', 1, 'y'), chat: self::OWNER));
        self::assertTrue($this->service(BotSettings::class)->joinRequired(), 'a second «yes»: still on, never flipped back');

        // A channel's link asked: a menu button's label leaves the question, never taken as the link.
        $this->send($this->tap(Nav::to('ch', 'add'), chat: self::OWNER));
        $this->send($this->message(Messages::MENU_SUPPORT, chat: self::OWNER));
        self::assertNotSame(Admin::INPUT, $this->service(SessionStore::class)->load(self::OWNER)->state());
        self::assertSame(1, BotChannel::query()->count());
        $middle = $this->channel(-1001000000008, 'کانال میانی');

        $this->telegram()->on('getChat', static fn(): array => ['id' => -1001000000001, 'type' => 'channel', 'title' => 'اخبار فروشگاه', 'username' => 'shop_news']);
        $this->telegram()->on('getChatMember', static fn(): array => ['status' => 'administrator', 'user' => ['id' => FakeTelegram::BOT_ID]]);
        $this->send($this->tap(Nav::to('ch', 'add'), chat: self::OWNER));
        $this->send($this->message('https://t.me/shop_news', chat: self::OWNER));
        $news = BotChannel::query()->where('title', 'اخبار فروشگاه')->sole();
        self::assertStringContainsString('اضافه شد', $this->said()[0]);

        $this->send($this->tap(Nav::to('chv', 'show', $news->id), chat: self::OWNER));
        self::assertStringContainsString('@shop_news', $this->said()[0]);
        self::assertContains(Nav::to('chv', 'up', $news->id, 3), $this->callbacks(0), 'its place in the list carried');
        $this->send($this->tap(Nav::to('chv', 'up', $news->id, 3), chat: self::OWNER));
        self::assertSame([$first->id, $news->id, $middle->id], BotChannel::query()->orderBy('sort')->pluck('id')->all());
        self::assertContains(Nav::to('chv', 'up', $news->id, 2), $this->offered(), 'drawn where it now is');
        // The same 🔼 again (a double tap, the old window), or the other channel's from before: from a place it is no
        // longer at, nothing moves.
        $this->send($this->tap(Nav::to('chv', 'up', $news->id, 3), chat: self::OWNER));
        $this->send($this->tap(Nav::to('chv', 'up', $middle->id, 2), chat: self::OWNER));
        self::assertSame([$first->id, $news->id, $middle->id], BotChannel::query()->orderBy('sort')->pluck('id')->all());

        $this->send($this->tap(Nav::to('chv', 'check', $news->id), chat: self::OWNER));
        self::assertStringContainsString('مدیر است', (string) $this->popup());

        $this->send($this->tap(Nav::to('chv', 'del', $news->id), chat: self::OWNER));
        self::assertStringContainsString('ربات از کانال بیرون نمی‌رود', $this->said()[0], 'asked first, in the panel\'s words');
        $this->send($this->tap(Nav::to('chv', 'gone', $news->id), chat: self::OWNER));
        self::assertNull(BotChannel::query()->find($news->id));
        $this->send($this->tap(Nav::to('chv', 'gone', $news->id), chat: self::OWNER));
        self::assertSame([$first->id, $middle->id], BotChannel::query()->orderBy('sort')->pluck('id')->all(), 'a second «yes» takes no other');
        self::assertSame('این کانال دیگر نیست.', $this->popup());
        $this->send($this->tap(Nav::to('chv', 'show', $news->id), chat: self::OWNER));
        self::assertSame('این کانال دیگر نیست.', $this->popup(), 'its button in the list from before');
    }

    public function testAnAgentsButtonNamingTheMainShopsChannelChangesNothing(): void
    {
        $first = $this->channel(-1001000000009, 'کانال قدیمی');
        $second = $this->channel(-1001000000008, 'کانال میانی');
        $bot = $this->agentBot();

        foreach ([Nav::to('chv', 'show', $first->id), Nav::to('chv', 'up', $second->id, 2), Nav::to('chv', 'gone', $first->id)] as $forged) {
            $this->sendTo($bot, $this->tap($forged, chat: self::AGENT_TELEGRAM_ID));
            self::assertStringNotContainsString('کانال قدیمی', implode("\n", $this->said()), $forged);
        }
        self::assertSame([$first->id, $second->id], BotChannel::query()->orderBy('sort')->pluck('id')->all(), 'neither moved nor removed');

        // The join rule is each shop's own.
        $this->sendTo($bot, $this->tap(Nav::to('ch', 'join', 1, 'y'), chat: self::AGENT_TELEGRAM_ID));
        self::assertTrue(CurrentBot::run($bot, fn(): bool => $this->service(BotSettings::class)->joinRequired()));
        self::assertFalse($this->service(BotSettings::class)->joinRequired(), 'the main shop\'s untouched');
    }

    public function testAChannelThePanelRefusesIsSaidOverTheQuestion(): void
    {
        $this->telegram()->on('getChat', static fn(): array => ['id' => -1001000000002, 'type' => 'channel', 'title' => 'Other', 'username' => 'other']);
        $this->telegram()->on('getChatMember', static fn(): array => ['status' => 'member']);

        $this->send($this->tap(Nav::to('ch', 'add'), chat: self::OWNER));
        $this->send($this->message('@other', chat: self::OWNER));
        self::assertStringStartsWith('<b>⚠️ ربات در این کانال ادمین نیست.', $this->said()[0], 'the panel\'s refusal');
        self::assertSame(Admin::INPUT, $this->service(SessionStore::class)->load(self::OWNER)->state(), 'the question still waits');

        // A sticker, and what names no channel, neither.
        $this->telegram()->on('getChat', static fn(): mixed => FakeTelegram::error(400, 'Bad Request: chat not found'));
        $this->send($this->message(null, ['sticker' => ['file_id' => 'x']], chat: self::OWNER));
        self::assertStringStartsWith('<b>⚠️ ', $this->said()[0]);
        $this->send($this->message(str_repeat('کانال ', 800), chat: self::OWNER));
        self::assertStringStartsWith('<b>⚠️ ', $this->said()[0]);
        self::assertSame(Admin::INPUT, $this->service(SessionStore::class)->load(self::OWNER)->state());
        self::assertSame(0, BotChannel::query()->count());
    }

    public function testTheReportGroupIsConnectedTestedAndDisconnected(): void
    {
        $this->send($this->tap(Nav::to('rg'), chat: self::OWNER));
        self::assertContains(Nav::to('rg', 'link'), $this->callbacks(0), 'not connected: a link to make');
        self::assertContains(Nav::to('rgt'), $this->callbacks(0), 'the topics\' switches');

        $this->send($this->tap(Nav::to('rg', 'link'), chat: self::OWNER));
        self::assertStringContainsString('t.me/amo_shop_bot?startgroup=', $this->said()[0]);
        self::assertContains(Nav::to('rg', 'link'), $this->callbacks(0), 'a fresh one');

        $this->reportGroup();
        $this->send($this->tap(Nav::to('rg'), chat: self::OWNER));
        self::assertStringContainsString('🟢 وصل است', $this->said()[0]);
        self::assertContains(Nav::to('rg', 'test'), $this->callbacks(0));

        // Reports that waited go out with the test: they are not counted against it.
        ReportMessage::query()->create(['topic' => Topic::Errors, 'priority' => Topic::Errors->priority(), 'text' => 'خطا']);
        $this->send($this->tap(Nav::to('rg', 'test'), chat: self::OWNER));
        self::assertSame('✅ پیام تست به ' . Persian::number(count(ReportSettings::topics())) . ' تاپیک فرستاده شد', $this->popup());

        $this->send($this->tap(Nav::to('rg', 'cut'), chat: self::OWNER));
        self::assertStringContainsString('دور ریخته می‌شوند', $this->said()[0], 'asked first');
        $yes = $this->marked(Nav::to('rg', 'cutd'));
        $this->service(ReportGroupState::class)->connected(-1009999, 'گروه تازه');
        $this->send($this->tap($yes, chat: self::OWNER));
        self::assertSame([Words::CHANGED_SINCE, -1009999], [$this->popup(), $this->service(ReportGroupState::class)->chatId()], 'another group since: not the one asked about');

        $this->send($this->tap(Nav::to('rg', 'cut'), chat: self::OWNER));
        $yes = $this->marked(Nav::to('rg', 'cutd'));
        $this->send($this->tap($yes, chat: self::OWNER));
        self::assertNull($this->service(ReportGroupState::class)->chatId());
        self::assertSame('✂️ اتصال گروه گزارش‌ها قطع شد', $this->popup());
        $this->send($this->tap($yes, chat: self::OWNER));
        self::assertSame('گروه گزارش‌ها از قبل وصل نیست.', $this->popup(), 'a second yes cuts nothing');
    }

    public function testAShopsAdminHasBothAsTheOwnerDoes(): void
    {
        $this->customer(['telegram_id' => 7100, 'role' => UserRole::Admin]);
        $this->reportGroup();

        $this->send($this->tap(Nav::to('ch', 'join', 1, 'y'), chat: 7100));
        self::assertTrue($this->service(BotSettings::class)->joinRequired(), 'the rule, through the panel\'s route');
        $this->send($this->tap(Nav::to('rg', 'cut'), chat: 7100));
        $this->send($this->tap($this->marked(Nav::to('rg', 'cutd')), chat: 7100));
        self::assertNull($this->service(ReportGroupState::class)->chatId(), 'the report group let go');
    }
}

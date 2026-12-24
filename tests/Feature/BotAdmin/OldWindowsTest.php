<?php

declare(strict_types=1);

namespace Tests\Feature\BotAdmin;

use App\Modules\Rewards\Models\GiftCode;
use App\Modules\Rewards\Services\GiftCodes;
use App\Modules\Subscriptions\Models\Grant;
use App\Modules\Telegram\Admin\Ui\Admin;
use App\Modules\Telegram\Admin\Ui\Nav;
use App\Modules\Telegram\Admin\Ui\Words;
use App\Modules\Telegram\BotSettings;
use App\Modules\Telegram\Models\TelegramSession;
use App\Modules\Users\Enums\UserRole;
use Tests\BotTestCase;
use Tests\Support\FakeTelegram;

/**
 * A message the management left in the chat (past the two days Telegram lets a bot delete in) keeps its buttons: what
 * they do is done from the live window alone (AdminHandler::tapped()) — from any other message the screen is shown as it
 * now stands, saying so, and that message is the window from then on. The live window's own «بله» is held to what it was
 * asked about (Admin::stillAbout()): the screens' own tests.
 */
final class OldWindowsTest extends BotTestCase
{
    /** A message the management once drew in, left in the chat. */
    private const OLD = 41;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config(['telegram.username' => 'amo_shop_bot']);
        $this->owner(UserRole::Admin);
    }

    public function testAnOldYesDeletesNothingAndShowsTheBatchOpenNow(): void
    {
        $this->service(GiftCodes::class)->make(['count' => 2, 'kind' => 'wallet', 'amount' => 10000, 'batch' => 'یلدا']);
        $this->tapAs(Nav::to('gc'));
        $this->tapAs(Nav::to('gcb', 'show', 0));
        $this->tapAs(Nav::to('gcb', 'drop'));
        $yes = $this->marked(Nav::to('gcb', 'dropped'));

        $this->tapOld($yes);
        self::assertSame(2, GiftCode::query()->count(), 'the very yes of the batch open now, from an old message: nothing');
        $this->assertShownInstead('سری «یلدا»');

        // That message is the window now, and the one before it is gone: pressed again there, it is done.
        self::assertSame([(string) self::WINDOW], $this->deleted(), 'one window stays');
        self::assertSame(self::OLD, $this->live());
        $this->send($this->tap($yes, chat: self::OWNER, message: ['message_id' => self::OLD]));
        self::assertSame(0, GiftCode::query()->count());
    }

    public function testAnOldSaveMakesNothingOfTheDraftTheChatHoldsNow(): void
    {
        $this->subscription($this->customer(['telegram_id' => 1001]), $this->plan(), $this->fakeServer(), 'ali_1');
        $this->tapAs(Nav::to('mgn', 'new'));
        $this->tapAs(Nav::to('mgn', 'a', 'all'));
        $this->sayAs('۷ روز');
        $this->tapAs(Nav::to('mgn', 'skip', 'gb'));
        $this->tapAs(Nav::to('mgn', 'skip', 'why'));

        $this->tapOld(Nav::to('mgn', 'go'));
        self::assertSame(0, Grant::query()->count(), 'no mass gift');
        $this->assertShownInstead('به ۱ سرویس اضافه می‌شود');

        // Nor does it change the draft: another audience picked from an old window leaves it as it was.
        $this->tapOld(Nav::to('mgn', 'a', 'agents'));
        $this->assertShownInstead('همه سرویس‌ها');
    }

    public function testAnOldConfirmationMovesNoMoney(): void
    {
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $sara = $this->customer(['telegram_id' => 2222, 'first_name' => 'Sara']);
        $this->tapAs(Nav::to('usw', 'add', $ali->id));
        $this->sayAs('۵۰۰۰۰');
        $this->tapAs(Nav::to('usw', 'skip', $ali->id));
        $do = $this->marked(Nav::to('usw', 'do', $ali->id));

        $this->tapOld($do);
        self::assertSame('0.00', $ali->balance());
        $this->assertShownInstead('هنوز تراکنشی ندارد');

        // The live window's own «✔️», drawn under other values than the draft has by now, sends neither.
        $this->tapAs(Nav::to('usw', 'amt', $ali->id));
        $this->sayAs('۹۰۰۰۰');
        $this->tapAs($do);
        self::assertSame(Words::CHANGED_SINCE, $this->popup());
        self::assertStringContainsString('۹۰٬۰۰۰ تومان', $this->lastSaid(), 'the change as it is now, to say yes to');
        self::assertSame('0.00', $ali->balance());

        $this->tapOld(Nav::to('usw', 'show', $sara->id));
        self::assertStringContainsString('Sara', $this->lastSaid(), 'the way around still works from anywhere');
        self::assertStringNotContainsString(Words::OLD_WINDOW, $this->lastSaid());
    }

    public function testAnOldSwitchSwitchesNothing(): void
    {
        $this->tapAs(Nav::to('bsg'));
        $this->tapOld(Nav::to('bsg', 'e', 'enabled', 0, 'y'));
        self::assertTrue($this->service(BotSettings::class)->enabled(), 'the bot still on');
        $this->assertShownInstead('ربات فعال باشد');
    }

    /** What only moves around — a screen, a list's page — works from any message, which becomes the window. */
    public function testAnOldWindowStillMovesAround(): void
    {
        foreach (range(1, 9) as $n) {
            $this->customer(['telegram_id' => 5000 + $n, 'first_name' => "Customer {$n}"]);
        }
        $this->tapAs(Nav::to('us'));
        $this->tapOld(Nav::to('us', Nav::PAGE, 2));
        self::assertStringNotContainsString(Words::OLD_WINDOW, $this->lastSaid());
        self::assertContains(Nav::to('us', Nav::PAGE, 1), $this->offered(), 'its second page');
        self::assertSame([(string) self::WINDOW], $this->deleted());
        self::assertSame(self::OLD, $this->live());
    }

    /** A chat whose window is not known (its row lost, the first tap of all): an action has no live window to be of. */
    public function testAChatWithNoLiveWindowActsOnNothing(): void
    {
        TelegramSession::query()->delete();
        $this->send($this->tap(Nav::to('bsg', 'e', 'enabled', 0, 'y'), chat: self::OWNER, message: ['message_id' => self::OLD]));
        self::assertTrue($this->service(BotSettings::class)->enabled());
        $this->assertShownInstead('ربات فعال باشد');
        self::assertSame([], $this->deleted(), 'no window before it');

        $this->send($this->tap(Nav::to('bsg', 'e', 'enabled', 0, 'y'), chat: self::OWNER, message: ['message_id' => self::OLD]));
        self::assertFalse($this->service(BotSettings::class)->enabled(), 'the window now: pressed again, done');
    }

    /** An old window's screen opens on what it was of: the row its buttons name — never a part of it taken for a row. */
    public function testAnOldActionOpensTheScreenItWasOnNeverAnotherRow(): void
    {
        $this->fakePanel();
        $first = $this->fakeServer('آلمان');
        $second = $this->fakeServer('فنلاند');
        $this->tapAs(Nav::to('svi', 'show', $second->id));
        self::assertStringContainsString('فنلاند', $this->lastSaid());

        // The inbound's id is the first server's too: the list stays the second's.
        $this->tapOld(Nav::to('svi', 'sell', $first->id, 1, $second->id));
        $this->assertShownInstead('فنلاند');
    }

    /** A screen Telegram would not draw left the window showing what was before: its buttons are of that, not of now. */
    public function testAWindowBehindWhatTheChatCameToActsOnNothing(): void
    {
        $ali = $this->customer(['telegram_id' => 1111, 'first_name' => 'Ali']);
        $this->send($this->message('/admin', chat: self::OWNER));
        $window = $this->live() ?? self::fail('no window');
        $tap = fn(string $data) => $this->send($this->tap($data, chat: self::OWNER, message: ['message_id' => $window]));
        $tap(Nav::to('usw', 'show', $ali->id));

        $this->telegram()->on('editMessageText', static fn(): mixed => FakeTelegram::error(500, 'Internal Server Error'));
        $tap(Nav::to('usw', 'add', $ali->id));
        $this->telegram()->on('editMessageText', static fn(): mixed => ['message_id' => $window]);
        $tap(Nav::to('bsg', 'e', 'enabled', 0, 'y'));
        self::assertTrue($this->service(BotSettings::class)->enabled());
        $this->assertShownInstead('ربات فعال باشد');

        $tap(Nav::to('bsg', 'e', 'enabled', 0, 'y'));
        self::assertFalse($this->service(BotSettings::class)->enabled(), 'drawn again: the live window');
    }

    /** The question promised the message would go: one Telegram keeps is said to be still there, under it — once. */
    public function testASecretTelegramWouldNotDeleteIsSaidToBeStillThere(): void
    {
        $refuse = static fn(): mixed => FakeTelegram::error(400, "Bad Request: message can't be deleted");
        $this->telegram()->on('deleteMessage', $refuse);
        $this->tapAs(Nav::to('wst', 'f', 'telegram_client_secret'));
        self::assertStringContainsString('Client Secret', $this->lastSaid());
        $this->send($this->message('client-SECRET-42', ['message_id' => 640], chat: self::OWNER));
        $told = array_values(array_filter($this->telegram()->history, static fn(array $call): bool => ($call['params']['text'] ?? '') === Words::SECRET_STAYS));
        self::assertCount(1, $told, 'said, once');
        self::assertSame(640, json_decode($told[0]['params']['reply_parameters'] ?? '{}', true)['message_id'] ?? null, 'under the message itself');

        // Any other answer that stays is no secret: nothing is said of it.
        $this->tapAs(Nav::to('us', 'search'));
        $this->sayAs('Ali');
        self::assertStringNotContainsString(Words::SECRET_STAYS, implode("\n", $this->said()));

        // Nor of a secret that went.
        $this->telegram()->on('deleteMessage', static fn(): mixed => true);
        $this->tapAs(Nav::to('wst', 'f', 'telegram_client_secret'));
        $this->sayAs('client-SECRET-43');
        self::assertStringNotContainsString(Words::SECRET_STAYS, implode("\n", $this->said()));
    }

    /** The owner taps `$data` on the old message while the chat's live window is another (WINDOW). */
    private function tapOld(string $data): void
    {
        $this->windowIs(self::OWNER, self::WINDOW);
        $this->send($this->tap($data, chat: self::OWNER, message: ['message_id' => self::OLD]));
    }

    /** The screen drawn in place of what the button says, saying that nothing was done, with `$words` on it. */
    private function assertShownInstead(string $words): void
    {
        self::assertStringStartsWith('<b>⚠️ ' . Words::OLD_WINDOW . '</b>', $this->lastSaid());
        self::assertStringContainsString($words, $this->lastSaid());
    }

    /** @return list<string> The messages the bot deleted since the last send(). */
    private function deleted(): array
    {
        return array_values(array_map(static fn(array $call): string => $call['params']['message_id'] ?? '', array_filter($this->telegram()->history, static fn(array $call): bool => $call['method'] === 'deleteMessage')));
    }

    /** The chat's live window, as it is kept. */
    private function live(): ?int
    {
        $fact = TelegramSession::query()->where('chat_id', self::OWNER)->sole()->data[Admin::FACT] ?? null;

        return is_array($fact) && is_int($fact['msg'] ?? null) ? $fact['msg'] : null;
    }
}

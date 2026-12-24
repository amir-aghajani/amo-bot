<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Telegram\Handlers\SubscriptionHandler;
use App\Modules\Telegram\Handlers\TutorialHandler;
use App\Modules\Telegram\Keyboard\KeyboardLayouts;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialPlatform;
use Illuminate\Database\Eloquent\Builder;
use Tests\BotTestCase;
use Tests\Fakes\FakeProvider;

/**
 * «📚 آموزش اتصال» on a service's screen: there while the shop's menu has «📚 آموزش» and a device customers see —
 * switched on, with a guide switched on, as «📚 آموزش» decides —, beside «ارسال گزارش اختلال» where «تغییر لینک» would
 * be, else on a row of its own under them; its tap sends «📚 آموزش» — the intro and the devices — as a new message, the
 * service's screen left where it is, and that message works as the menu's does; tapped once no device is left, a popup.
 */
final class BotServiceTutorialTest extends BotTestCase
{
    private Subscription $subscription;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakePanel();
        $this->withoutQr();
        $server = $this->fakeServer();
        $this->subscription = $this->mirrored($this->subscription($this->customer(), $this->plan(on: $server), $server, 'ali_1'));
    }

    public function testTheButtonIsThereWhileADeviceWithAGuideSwitchedOnIsOn(): void
    {
        // One device customers see: switched on, with one guide switched on.
        TutorialPlatform::query()->update(['is_active' => false]);
        TutorialGuide::query()->update(['is_active' => false]);
        $android = $this->platform('🤖 اندروید');
        $android->forceFill(['is_active' => true])->save();
        $guide = TutorialGuide::query()->where('platform_id', $android->id)->orderBy('sort')->firstOrFail();
        $guide->forceFill(['is_active' => true])->save();

        $this->openService();
        $rotate = array_search([self::text(BotText::ServiceRotate), self::text(BotText::ServiceReport)], $this->rows(), true);
        self::assertIsInt($rotate, 'change link | report, as before');
        self::assertSame([['text' => self::text(BotText::ServiceTutorial), 'callback_data' => TutorialHandler::freshCallback()]], $this->inlineKeyboard(0)[$rotate + 1], 'on a row of its own under them');

        // A panel that cannot change the link: in its place, beside the report (on its left: the report reads first).
        FakeProvider::$capabilities = new Capabilities(linkRotation: false);
        $this->openService();
        self::assertContains([
            ['text' => self::text(BotText::ServiceTutorial), 'callback_data' => TutorialHandler::freshCallback()],
            ['text' => self::text(BotText::ServiceReport), 'callback_data' => SubscriptionHandler::serviceCallback($this->subscription->id, 'report')],
        ], $this->inlineKeyboard(0));
    }

    public function testTheButtonIsAbsentWithNoDeviceCustomersSee(): void
    {
        // The shop's default devices, each with its guides: there.
        $this->openService();
        self::assertContains(TutorialHandler::freshCallback(), $this->callbacks(0));

        // Every device switched on, but no guide switched on.
        TutorialGuide::query()->update(['is_active' => false]);
        $this->openService();
        $this->assertNoTutorialButton('no guide switched on');

        // A guide switched on, on a device switched off.
        $android = $this->platform('🤖 اندروید');
        TutorialGuide::query()->where('platform_id', $android->id)->update(['is_active' => true]);
        TutorialPlatform::query()->update(['is_active' => false]);
        $this->openService();
        $this->assertNoTutorialButton('its device switched off');

        // No device at all.
        TutorialPlatform::query()->delete();
        $this->openService();
        $this->assertNoTutorialButton('no device');
        self::assertContains([self::text(BotText::ServiceRotate), self::text(BotText::ServiceReport)], $this->rows(), 'the rows as they were');
    }

    public function testTheTapSendsTheTutorialAsANewMessageAndLeavesTheServiceScreen(): void
    {
        $shown = TutorialPlatform::active()->whereHas('guides', static fn(Builder $guides): Builder => $guides->where('is_active', true))->pluck('id')->all();
        self::assertNotEmpty($shown);

        $this->send($this->tap(TutorialHandler::freshCallback()));

        self::assertSame(['sendMessage', 'answerCallbackQuery'], $this->calls(), 'a new message: the service\'s screen neither edited nor deleted');
        self::assertSame(self::text(BotText::Tutorial), $this->params(0)['text'], 'the intro');
        self::assertEqualsCanonicalizing(array_map(TutorialHandler::platformCallback(...), $shown), $this->callbacks(0), 'and a button per device customers see; under a reply keyboard no «بازگشت»');

        // A device from there: in place of that message, its «⬅️ بازگشت» to the devices as from the menu.
        $android = $this->platform('🤖 اندروید');
        $this->send($this->tap(TutorialHandler::platformCallback($android->id)));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
        self::assertContains(MainMenu::TUTORIAL, $this->callbacks(0));
        $this->send($this->tap(MainMenu::TUTORIAL));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls(), 'the devices again, in place');
        self::assertSame(self::text(BotText::Tutorial), $this->params(0)['text']);

        // Under an inline menu, the way back to the menu too, as the menu's «📚 آموزش» has.
        $this->inlineStartMenu([[['action' => 'tutorial', 'label' => 'آموزش']]]);
        $this->send($this->tap(TutorialHandler::freshCallback()));
        self::assertSame(['sendMessage', 'answerCallbackQuery'], $this->calls());
        self::assertSame(MainMenu::HOME, $this->callbacks(0)[array_key_last($this->callbacks(0))]);

        // A button left from before the devices went: said in a popup, as any tutorial button gone since; no message.
        TutorialPlatform::query()->update(['is_active' => false]);
        $this->send($this->tap(TutorialHandler::freshCallback()));
        self::assertSame(['answerCallbackQuery'], $this->calls());
        self::assertSame(self::text(BotText::TutorialGone), $this->popup());
        self::assertSame('true', $this->params(0)['show_alert'] ?? null, 'to read and dismiss');
    }

    public function testTheButtonWaitsOnTheMenusTutorialButtonToo(): void
    {
        // A menu laid out without «📚 آموزش»: its devices are kept out of the service's screen as well.
        $this->inlineStartMenu([[['action' => 'services', 'label' => 'سرویس‌های من'], ['action' => 'wallet', 'label' => 'کیف پول']]]);
        $this->openService();
        $this->assertNoTutorialButton('the menu has no «📚 آموزش»');

        $this->service(KeyboardLayouts::class)->save('start', ['type' => 'reply', 'rows' => [[['action' => 'buy', 'label' => 'خرید']], [['action' => 'services', 'label' => 'سرویس‌های من']]]]);
        $this->openService();
        $this->assertNoTutorialButton('nor as a reply keyboard');

        // Put back on the menu, in any row: there again.
        $this->service(KeyboardLayouts::class)->save('start', ['type' => 'reply', 'rows' => [[['action' => 'buy', 'label' => 'خرید']], [['action' => 'services', 'label' => 'سرویس‌های من'], ['action' => 'tutorial', 'label' => 'آموزش']]]]);
        $this->openService();
        self::assertContains(TutorialHandler::freshCallback(), $this->callbacks(0));
    }

    public function testTheButtonSaysTheShopsWording(): void
    {
        $this->service(BotTexts::class)->save(BotText::ServiceTutorial, '🎓 راهنمای وصل شدن');

        $this->openService();

        self::assertContains('🎓 راهنمای وصل شدن', $this->buttonLabels(0));
        self::assertNotContains(self::text(BotText::ServiceTutorial), $this->buttonLabels(0));
    }

    public function testTheButtonsDataFitsTelegramsSixtyFourBytes(): void
    {
        self::assertSame('tut:f', TutorialHandler::freshCallback());
        self::assertLessThanOrEqual(CallbackData::MAX_BYTES, strlen(TutorialHandler::freshCallback()));
    }

    /** The service's screen, opened from «سرویس‌های من». */
    private function openService(): void
    {
        $this->send($this->tap(SubscriptionHandler::serviceCallback($this->subscription->id)));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
    }

    /** @return list<list<string>> The labels of the screen's buttons, row by row. */
    private function rows(): array
    {
        return array_map(static fn(array $row): array => array_values(array_column($row, 'text')), $this->inlineKeyboard(0));
    }

    private function assertNoTutorialButton(string $why): void
    {
        self::assertNotContains(TutorialHandler::freshCallback(), $this->callbacks(0), $why);
        self::assertNotContains(self::text(BotText::ServiceTutorial), $this->buttonLabels(0), $why);
    }

    /** The main shop's default device of that name. */
    private function platform(string $name): TutorialPlatform
    {
        return TutorialPlatform::query()->where('name', $name)->firstOrFail();
    }
}

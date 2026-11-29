<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Security\RateLimiter;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Telegram\Handlers\TutorialHandler;
use App\Modules\Telegram\Keyboard\MainMenu;
use App\Modules\Telegram\Messages;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Update\CallbackData;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\DefaultTutorials;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Modules\Tutorials\Services\TutorialSender;
use GuzzleHttp\Psr7\Response;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\BotTestCase;
use Tests\Support\FakeTelegram;

/**
 * The customer's «📚 آموزش»: the shop's intro with a button per device customers see — switched on, with a guide switched
 * on —, two a row in the shop's order, a device's premium emoji its button's icon, and the intro alone with none; a device's
 * screen with its note and a button per guide switched on (⭐ for a featured one, the star kept beside a premium icon);
 * a guide sent as its media (an album where they go together, a GIF and a file one by one, by file id or uploaded) and one
 * text message with its links and «⬅️ بازگشت», in place of the device's screen, the tap answered before anything is sent
 * with «⏳ در حال فرستادن آموزش…» — tapped again while it goes, that word alone —; a button tapped since its device or
 * guide went answered with a popup and the list as it is now; each shop its own.
 */
final class BotTutorialTest extends BotTestCase
{
    private const EMOJI = '5368324170671202286';

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00a-picture";
    private const APK = "PK\x03\x04 the-apk";

    public function testTheDevicesCustomersSeeAreButtonsTwoARowInTheShopsOrderAndNoneLeavesTheIntroAlone(): void
    {
        $android = $this->platform('🤖 اندروید');
        $android->forceFill(['emoji_id' => self::EMOJI, 'sort' => 3])->save();
        $this->platform('🍎 مک')->forceFill(['is_active' => false])->save();
        // A device with no guide switched on is not shown either.
        TutorialGuide::query()->where('platform_id', $this->platform('💻 ویندوز')->id)->update(['is_active' => false]);
        $linux = TutorialPlatform::query()->create(['name' => '🐧 لینوکس', 'kind' => 'linux', 'sort' => 9]);
        $this->guide($linux, 'Hiddify', ['is_active' => false]);
        $tv = TutorialPlatform::query()->create(['name' => '📺 تلویزیون', 'kind' => 'tv', 'sort' => 10]);
        $this->guide($tv, 'v2rayTV');
        $ios = $this->platform('🍏 آیفون و آیپد');

        $this->send($this->message(Messages::MENU_TUTORIAL));

        self::assertSame(['sendMessage'], $this->calls());
        self::assertSame(self::text(BotText::Tutorial), $this->params(0)['text']);
        self::assertSame([
            [
                ['text' => 'اندروید', 'callback_data' => TutorialHandler::platformCallback($android->id), 'icon_custom_emoji_id' => self::EMOJI],
                ['text' => '🍏 آیفون و آیپد', 'callback_data' => TutorialHandler::platformCallback($ios->id)],
            ],
            [['text' => '📺 تلویزیون', 'callback_data' => TutorialHandler::platformCallback($tv->id)]],
        ], $this->inlineKeyboard(0), 'by the shop\'s order, two a row and the first on the right; the premium emoji the icon; under a reply keyboard no «بازگشت»');

        // Under an inline menu, in place of the menu, with the way back to it.
        $this->inlineStartMenu([[['action' => 'tutorial', 'label' => 'آموزش']]]);
        $this->send($this->tap(MainMenu::TUTORIAL));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
        self::assertSame([TutorialHandler::platformCallback($android->id), TutorialHandler::platformCallback($ios->id), TutorialHandler::platformCallback($tv->id), MainMenu::HOME], $this->callbacks(0));

        // No device left to show: the intro alone, as before devices were.
        TutorialPlatform::query()->update(['is_active' => false]);
        $this->send($this->tap(MainMenu::TUTORIAL));
        self::assertSame([self::text(BotText::Tutorial)], $this->said());
        self::assertSame([MainMenu::HOME], $this->callbacks(0));
    }

    public function testADevicesScreenHasItsNoteAndAButtonPerGuideSwitchedOnStarredWhenFeatured(): void
    {
        $android = $this->platform('🤖 اندروید');
        $android->forceFill(['emoji_id' => self::EMOJI, 'note' => 'برای <b>اندروید ۷</b> و بالاتر.'])->save();
        $v2rayNg = $this->guide($android, 'v2rayNG');
        $this->guide($android, 'Happ')->forceFill(['is_active' => false])->save();
        $hiddify = $this->guide($android, 'Hiddify');
        $hiddify->forceFill(['sort' => 0])->save();
        $fast = $this->guide($android, '🚀 Fast', ['emoji_id' => '42', 'featured' => true, 'sort' => 7]);

        $this->send($this->tap(TutorialHandler::platformCallback($android->id)));

        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls(), 'in place of the devices');
        self::assertSame(self::text(BotText::TutorialPlatform, [
            'platform' => '<tg-emoji emoji-id="' . self::EMOJI . '">🤖</tg-emoji> اندروید',
            'platform_note' => "\n\nبرای <b>اندروید ۷</b> و بالاتر.",
        ]), $this->params(0)['text'], 'its name premium, its note as the shop wrote it');
        self::assertSame([
            [['text' => 'Hiddify', 'callback_data' => TutorialHandler::guideCallback($android->id, $hiddify->id)]],
            [['text' => '⭐ v2rayNG', 'callback_data' => TutorialHandler::guideCallback($android->id, $v2rayNg->id)]],
            [['text' => '⭐ Fast', 'callback_data' => TutorialHandler::guideCallback($android->id, $fast->id), 'icon_custom_emoji_id' => '42']],
            [['text' => self::text(BotText::Back), 'callback_data' => MainMenu::TUTORIAL]],
        ], $this->inlineKeyboard(0), 'in their order, one a row, the one switched off left out; a featured one starred, beside its premium icon too');

        // A device without a note: its name and the line asking for an app.
        $ios = $this->platform('🍏 آیفون و آیپد');
        $this->send($this->tap(TutorialHandler::platformCallback($ios->id)));
        self::assertSame(self::text(BotText::TutorialPlatform, ['platform' => '🍏 آیفون و آیپد', 'platform_note' => '']), $this->params(0)['text']);
        self::assertSame(['⭐ Streisand', 'Happ', 'Hiddify', self::text(BotText::Back)], $this->buttonLabels(0));
    }

    public function testAGuideIsItsAlbumItsLoneItemsAndItsTextWithItsLinksInPlaceOfTheDevicesScreen(): void
    {
        $android = $this->platform('🤖 اندروید');
        $guide = $this->guide($android, 'v2rayNG');
        $guide->forceFill(['body' => "۱. نصب کنید.\n۲. <b>وصل</b> شوید."])->save();
        $bot = (string) FakeTelegram::BOT_ID;
        foreach ([
            ['kind' => MediaKind::Photo, 'telegram_file_id' => 'photo-1', 'caption' => 'قدم <b>اول</b>'],
            ['kind' => MediaKind::Document, 'telegram_file_id' => 'apk-1', 'file_name' => 'v2rayNG.apk'],
            ['kind' => MediaKind::Video, 'telegram_file_id' => 'video-1'],
            ['kind' => MediaKind::Link, 'url' => 'https://www.aparat.com/v/abc', 'label' => '🎬 ویدیو در آپارات'],
            ['kind' => MediaKind::Animation, 'telegram_file_id' => 'gif-1'],
        ] as $sort => $item) {
            TutorialMedia::query()->create($item + ['guide_id' => $guide->id, 'telegram_bot' => isset($item['telegram_file_id']) ? $bot : null, 'sort' => $sort]);
        }

        $this->send($this->tap(TutorialHandler::guideCallback($android->id, $guide->id)));

        self::assertSame(['answerCallbackQuery', 'sendMediaGroup', 'sendDocument', 'sendAnimation', 'sendMessage', 'deleteMessage'], $this->calls(), 'the tap answered before anything is sent; the device\'s screen deleted once the guide went');
        self::assertSame(self::text(BotText::TutorialSending), $this->popup(), 'the spinner stopped with a word that it is on its way');
        self::assertArrayNotHasKey('show_alert', array_filter($this->params(0), static fn(mixed $value): bool => $value === 'true'), 'a toast, not a box to close');
        self::assertSame([
            ['type' => 'photo', 'caption' => 'قدم <b>اول</b>', 'media' => 'photo-1', 'parse_mode' => 'HTML'],
            ['type' => 'video', 'supports_streaming' => true, 'media' => 'video-1', 'parse_mode' => 'HTML'],
        ], json_decode($this->params(1)['media'], true), 'the photo and the video as one album, by their file ids');
        self::assertSame(['apk-1', 'gif-1'], [$this->params(2)['document'], $this->params(3)['animation']], 'a file and a GIF each on its own, in their order');

        $guide->refresh();
        self::assertSame(TutorialSender::text($guide), $this->params(4)['text']);
        self::assertSame("<b>v2rayNG</b>\n\n۱. نصب کنید.\n۲. <b>وصل</b> شوید.", $this->params(4)['text']);
        self::assertSame([
            [['text' => 'Google Play', 'url' => 'https://play.google.com/store/apps/details?id=com.v2ray.ang']],
            [['text' => 'GitHub', 'url' => 'https://github.com/2dust/v2rayNG/releases']],
            [['text' => '🎬 ویدیو در آپارات', 'url' => 'https://www.aparat.com/v/abc']],
            [['text' => self::text(BotText::Back), 'callback_data' => TutorialHandler::platformCallback($android->id)]],
        ], $this->inlineKeyboard(4), 'its install links and its link as buttons, then the way back to its device; the album carries none');
        self::assertSame('77', $this->params(5)['message_id'], 'the tapped screen');

        // «⬅️ بازگشت» under the text turns it into the device's screen.
        $this->send($this->tap(TutorialHandler::platformCallback($android->id)));
        self::assertSame(['editMessageText', 'answerCallbackQuery'], $this->calls());
        self::assertSame(self::text(BotText::TutorialPlatform, ['platform' => '🤖 اندروید', 'platform_note' => '']), $this->params(0)['text']);
    }

    public function testAFileIdOfAnotherBotIsUploadedAgainAFileNeitherHoldsIsLeftOutAndAFileAloneGoesAlone(): void
    {
        $windows = $this->platform('💻 ویندوز');
        $guide = $this->guide($windows, 'v2rayN');
        $apk = $this->media()->upload($guide, new UploadedFile((new StreamFactory())->createStream(self::APK), 'v2rayN.zip', null, strlen(self::APK)), []);
        $apk->forceFill(['telegram_file_id' => 'another-bots-id', 'telegram_bot' => '999'])->save();
        // A video Telegram keeps for another bot, and nothing on the host: neither holds it.
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'telegram_file_id' => 'stale', 'telegram_bot' => '999', 'sort' => 5]);
        // A picture whose file went (a restore without the files).
        $picture = $this->media()->upload($guide, new UploadedFile((new StreamFactory())->createStream(self::JPEG), 'a.jpg', null, strlen(self::JPEG)), []);
        unlink((string) $this->service(TutorialFiles::class)->pathOf($picture));
        $this->telegram()->on('sendDocument', static fn(): array => ['message_id' => 301, 'document' => ['file_id' => 'new-apk-id']]);

        $this->send($this->tap(TutorialHandler::guideCallback($windows->id, $guide->id)));

        self::assertSame(['answerCallbackQuery', 'sendChatAction', 'sendDocument', 'sendMessage', 'deleteMessage'], $this->calls(), 'the file alone, no album — the chat shown it is on its way first —; the others left out quietly');
        self::assertSame(['document' => self::APK], $this->telegram()->files(2), 'uploaded from the host: another bot\'s file id is never sent');
        self::assertSame(['new-apk-id', (string) FakeTelegram::BOT_ID], [$apk->refresh()->telegram_file_id, $apk->telegram_bot], 'and the file id it got kept for the next time');
        self::assertSame(TutorialSender::text($guide->refresh()), $this->params(3)['text'], 'the text goes all the same');
    }

    public function testAGuidesTextTurnedDownForItsButtonsStillReachesTheCustomerWithTheWayBack(): void
    {
        $android = $this->platform('🤖 اندروید');
        $guide = $this->guide($android, 'v2rayNG');
        $bot = (string) FakeTelegram::BOT_ID;
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Photo, 'telegram_file_id' => 'p1', 'telegram_bot' => $bot, 'sort' => 1]);
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Photo, 'telegram_file_id' => 'p2', 'telegram_bot' => $bot, 'sort' => 2]);
        // A link saved before the editors refused such an address: Telegram will not take its button.
        $guide->forceFill(['links' => [['label' => 'Local', 'url' => 'http://localhost/app.apk']]])->save();
        $tries = 0;
        $this->telegram()->on('sendMessage', static function () use (&$tries): mixed {
            $tries++;

            return $tries === 1 ? FakeTelegram::error(400, 'Bad Request: BUTTON_URL_INVALID') : ['message_id' => 900];
        });

        $this->send($this->tap(TutorialHandler::guideCallback($android->id, $guide->id)));

        self::assertSame(['answerCallbackQuery', 'sendMediaGroup', 'sendMessage', 'sendMessage', 'deleteMessage'], $this->calls(), 'the album, then the text once more');
        self::assertSame(TutorialSender::text($guide->refresh()), $this->params(3)['text'], 'the steps reach the customer');
        self::assertSame([[['text' => self::text(BotText::Back), 'callback_data' => TutorialHandler::platformCallback($android->id)]]], $this->inlineKeyboard(3), 'with the way back alone');
    }

    public function testAGuideTappedAgainWhileItIsStillBeingSentIsNotSentTwice(): void
    {
        $android = $this->platform('🤖 اندروید');
        $guide = $this->guide($android, 'v2rayNG');
        $hold = 'tutorial-sending|' . CurrentBot::id() . '|' . self::CHAT;
        // The first tap's send still going — a big video uploading — holds the chat: this guide, and any other.
        $limiter = $this->service(RateLimiter::class);
        self::assertSame(0, $limiter->attempt([[$hold, 1, TutorialSender::SENDING_SECONDS]]));

        $this->send($this->tap(TutorialHandler::guideCallback($android->id, $guide->id)));
        self::assertSame(['answerCallbackQuery'], $this->calls(), 'nothing sent again, the screen it was tapped on kept');
        self::assertSame(self::text(BotText::TutorialSending), $this->popup(), 'the same word: it is on its way');
        $this->send($this->tap(TutorialHandler::guideCallback($android->id, $this->guide($android, 'Happ')->id)));
        self::assertSame(['answerCallbackQuery'], $this->calls(), 'another guide waits too: one guide at a time a chat');

        // Once the first went, a tap sends it again.
        $limiter->clear($hold);
        $this->send($this->tap(TutorialHandler::guideCallback($android->id, $guide->id)));
        self::assertSame(['answerCallbackQuery', 'sendMessage', 'deleteMessage'], $this->calls());
        self::assertSame(0, $limiter->attempt([[$hold, 1, TutorialSender::SENDING_SECONDS]]), 'and let go of it after');
    }

    /**
     * A chat Telegram turns down (it blocked the bot — or a forged update to an agent's own webhook names one): the chat
     * action before the guide's first upload is refused at once, so no tap uploads the file, however many come.
     */
    public function testAChatThatBlockedTheBotMakesNoTapUploadTheFile(): void
    {
        $windows = $this->platform('💻 ویندوز');
        $guide = $this->guide($windows, 'v2rayN');
        $this->media()->upload($guide, new UploadedFile((new StreamFactory())->createStream(self::APK), 'v2rayN.zip', null, strlen(self::APK)), []);
        $blocked = static fn(): Response => FakeTelegram::error(403, 'Forbidden: bot was blocked by the user');
        foreach (['sendChatAction', 'sendDocument', 'sendMessage'] as $method) {
            $this->telegram()->on($method, $blocked);
        }

        $uploads = 0;
        foreach ([1, 2, 3] as $tap) {
            try {
                $this->send($this->tap(TutorialHandler::guideCallback($windows->id, $guide->id)));
            } catch (TelegramApiException) {
                // The chat's own refusal, as the kernel takes it.
            }
            $uploads += count(array_filter($this->calls(), static fn(string $method): bool => $method === 'sendDocument'));
            self::assertContains('sendChatAction', $this->calls(), "tap {$tap}");
        }
        self::assertSame(0, $uploads, 'the file never went up');
    }

    public function testAButtonTappedSinceItsGuideOrDeviceWentSaysSoAndShowsTheListAsItIsNow(): void
    {
        $android = $this->platform('🤖 اندروید');
        $happ = $this->guide($android, 'Happ');
        $happ->forceFill(['is_active' => false])->save();

        // A guide switched off: the popup, and its device as it is now.
        $this->send($this->tap(TutorialHandler::guideCallback($android->id, $happ->id)));
        self::assertSame(['answerCallbackQuery', 'editMessageText'], $this->calls(), 'nothing sent, nothing deleted');
        self::assertSame(self::text(BotText::TutorialGone), $this->popup());
        self::assertSame('true', $this->params(0)['show_alert']);
        self::assertSame(['⭐ v2rayNG', 'Hiddify', self::text(BotText::Back)], $this->buttonLabels(1));

        // A guide deleted: the same.
        $hiddify = $this->guide($android, 'Hiddify');
        $hiddify->delete();
        $this->send($this->tap(TutorialHandler::guideCallback($android->id, $hiddify->id)));
        self::assertSame([self::text(BotText::TutorialGone), ['⭐ v2rayNG', self::text(BotText::Back)]], [$this->popup(), $this->buttonLabels(1)]);

        // Its device switched off: the devices as they are now, from the device's button and the guide's alike.
        $v2rayNg = $this->guide($android, 'v2rayNG');
        $android->forceFill(['is_active' => false])->save();
        $this->send($this->tap(TutorialHandler::platformCallback($android->id)));
        self::assertSame(['answerCallbackQuery', 'editMessageText'], $this->calls());
        self::assertSame([self::text(BotText::TutorialGone), self::text(BotText::Tutorial)], [$this->popup(), $this->params(1)['text']]);
        self::assertSame(['💻 ویندوز', '🍏 آیفون و آیپد', '🍎 مک'], $this->buttonLabels(1), 'the devices left, two a row');

        $this->send($this->tap(TutorialHandler::guideCallback($android->id, $v2rayNg->id)));
        self::assertSame(['answerCallbackQuery', 'editMessageText'], $this->calls(), 'one popup only');
        self::assertSame([self::text(BotText::TutorialGone), self::text(BotText::Tutorial)], [$this->popup(), $this->params(1)['text']]);

        // A device switched on with no guide switched on is gone as well.
        $android->forceFill(['is_active' => true])->save();
        TutorialGuide::query()->where('platform_id', $android->id)->update(['is_active' => false]);
        $this->send($this->tap(TutorialHandler::platformCallback($android->id)));
        self::assertSame([self::text(BotText::TutorialGone), self::text(BotText::Tutorial)], [$this->popup(), $this->params(1)['text']]);
    }

    public function testAnAgentsShopShowsItsOwnDevicesAndGuides(): void
    {
        $bot = $this->agentBot();
        $console = CurrentBot::run($bot, function (): TutorialPlatform {
            $this->service(DefaultTutorials::class)->seed();
            $console = TutorialPlatform::query()->create(['name' => '🎮 کنسول', 'kind' => 'other', 'sort' => 99]);
            $this->guide($console, 'Clash');

            return $console;
        });
        $mainOnly = TutorialPlatform::query()->create(['name' => '🧪 فقط فروشگاه اصلی', 'kind' => 'other', 'sort' => 99]);
        $this->guide($mainOnly, 'Only');

        $this->sendTo($bot, $this->message(Messages::MENU_TUTORIAL));
        $agentsOwn = CurrentBot::run($bot, static fn(): array => TutorialPlatform::active()->pluck('id')->all());
        self::assertSame(array_map(TutorialHandler::platformCallback(...), $agentsOwn), self::readingOrder($this->inlineKeyboard(0)), 'its own devices, in its order');
        self::assertContains(TutorialHandler::platformCallback($console->id), $this->callbacks(0));
        self::assertNotContains(TutorialHandler::platformCallback($mainOnly->id), $this->callbacks(0));
        self::assertSame(FakeTelegram::AGENT_TOKEN, $this->telegram()->tokenOf(0), 'from its own bot');

        $this->sendTo($bot, $this->tap(TutorialHandler::platformCallback($console->id)));
        self::assertSame(['Clash', self::text(BotText::Back)], $this->buttonLabels(0));

        // The main shop's device is no device of its.
        $this->sendTo($bot, $this->tap(TutorialHandler::platformCallback($mainOnly->id)));
        self::assertSame(self::text(BotText::TutorialGone), $this->popup());
    }

    public function testEveryButtonsDataFitsTelegramsSixtyFourBytes(): void
    {
        foreach ([
            TutorialHandler::guideCallback(PHP_INT_MAX, PHP_INT_MAX),
            TutorialHandler::platformCallback(PHP_INT_MAX, PHP_INT_MAX),
            TutorialHandler::listCallback(PHP_INT_MAX),
        ] as $data) {
            self::assertLessThanOrEqual(CallbackData::MAX_BYTES, strlen($data), $data);
        }
        self::assertSame(['tut:p:5', 'tut:p:5:2', 'tut:g:5:12', MainMenu::TUTORIAL, 'menu:tutorial:2'], [
            TutorialHandler::platformCallback(5),
            TutorialHandler::platformCallback(5, 2),
            TutorialHandler::guideCallback(5, 12),
            TutorialHandler::listCallback(1),
            TutorialHandler::listCallback(2),
        ]);
    }

    /** The main shop's default device of that name. */
    private function platform(string $name): TutorialPlatform
    {
        return TutorialPlatform::query()->where('name', $name)->firstOrFail();
    }

    /**
     * The device's guide of that title — made, switched on, after its others, when it has none.
     *
     * @param array<string, mixed> $attributes
     */
    private function guide(TutorialPlatform $platform, string $title, array $attributes = []): TutorialGuide
    {
        $guide = TutorialGuide::query()->where('platform_id', $platform->id)->where('title', $title)->first();
        if ($guide !== null) {
            return $guide;
        }

        return TutorialGuide::query()->create($attributes + ['platform_id' => $platform->id, 'title' => $title, 'sort' => 50]);
    }

    private function media(): GuideMedia
    {
        return $this->service(GuideMedia::class);
    }

    /**
     * A keyboard's callback data in reading order: each row right to left (Telegram lays a row out left to right).
     *
     * @param list<list<array<string, mixed>>> $rows
     * @return list<string>
     */
    private static function readingOrder(array $rows): array
    {
        return array_values(array_filter(array_column(array_merge(...array_map(array_reverse(...), $rows)), 'callback_data')));
    }
}

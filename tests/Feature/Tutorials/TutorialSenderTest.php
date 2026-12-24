<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Core\Exceptions\ValidationException;
use App\Core\Security\RateLimiter;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Api\TelegramApiException;
use App\Modules\Tutorials\Enums\BotOnly;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Modules\Tutorials\Services\TutorialSender;
use App\Modules\Tutorials\Support\Limits;
use GuzzleHttp\Psr7\Response;
use Tests\DatabaseTestCase;
use Tests\Support\FakeTelegram;

/**
 * A guide sent in the bot (TutorialSender): its photos and videos as one album, its GIFs and documents one by one, then
 * one text message with the caller's buttons; each file uploaded from the host the first time — read from disk as it
 * goes — and by the file id it got after that; a file id of another bot, or one Telegram turns down, uploaded again; an
 * item neither holds left out quietly. The chat shown a file is on its way before the first upload (a blocked one gets
 * none), a file being uploaded for one chat left out of another's meanwhile, one guide at a time a chat, and a picture
 * Telegram takes as no photo sent as a file. And a file an admin sends the bot kept by its file id, downloaded to the
 * host while Telegram hands it over (keepFromTelegram()).
 */
final class TutorialSenderTest extends DatabaseTestCase
{
    use TutorialFolder;

    private const CHAT = 5005;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00first-picture";
    private const JPEG_2 = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00second-picture";
    private const MP4 = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00the-video";
    private const GIF = 'GIF89a the-gif';
    private const APK = "PK\x03\x04 the-apk";

    private FakeTelegram $telegram;
    private TutorialGuide $guide;

    protected function setUp(): void
    {
        parent::setUp();

        $this->telegram = $this->telegram();
        $this->guide = TutorialGuide::query()->where('platform_id', TutorialPlatform::query()->where('name', '🤖 اندروید')->value('id'))->where('title', 'v2rayNG')->firstOrFail();
        $this->guide->forceFill(['body' => "۱. نصب کنید.\n۲. <b>وصل</b> شوید."])->save();
        // Telegram's answers carry the file ids it keeps.
        $this->telegram->on('sendMediaGroup', static fn(array $params): array => array_map(
            static fn(array $item, int $i): array => ['message_id' => 200 + $i, 'chat' => ['id' => self::CHAT, 'type' => 'private']] + ($item['type'] === 'video' ? ['video' => ['file_id' => "video-id-{$i}"]] : ['photo' => [['file_id' => "small-{$i}"], ['file_id' => "photo-id-{$i}"]]]),
            json_decode($params['media'], true),
            array_keys(json_decode($params['media'], true)),
        ));
        $this->telegram->on('sendAnimation', static fn(): array => ['message_id' => 300, 'animation' => ['file_id' => 'gif-id']]);
        $this->telegram->on('sendDocument', static fn(): array => ['message_id' => 301, 'document' => ['file_id' => 'apk-id']]);
        $this->telegram->on('sendPhoto', static fn(): array => ['message_id' => 302, 'photo' => [['file_id' => 'one-photo-id']]]);
    }

    public function testTheFirstTimeTheFilesAreUploadedTheAlbumAsOneMessageGroupThenTheText(): void
    {
        $first = $this->upload('a.jpg', self::JPEG, 'اول <b>این</b>');
        $video = $this->upload('how.mp4', self::MP4);
        $gif = $this->upload('loop.gif', self::GIF);
        $apk = $this->upload('v2rayNG.apk', self::APK);
        $second = $this->upload('b.jpg', self::JPEG_2);
        $this->media()->addLink($this->guide, ['url' => 'https://www.aparat.com/v/abc']);

        $keyboard = [...TutorialSender::linkButtons($this->guide->refresh()), [['text' => '⬅️ بازگشت', 'callback_data' => 'tutorial:p:1']]];
        $sent = $this->sender()->sendGuide(self::CHAT, $this->guide, $keyboard);

        self::assertSame(['sendChatAction', 'sendMediaGroup', 'sendAnimation', 'sendDocument', 'sendMessage'], $this->telegram->calls());
        self::assertSame(['chat_id' => (string) self::CHAT, 'action' => 'upload_photo'], $this->telegram->params(0), 'before the first upload, once: the chat sees a picture on its way');
        self::assertSame([
            ['type' => 'photo', 'caption' => 'اول <b>این</b>', 'media' => 'attach://file0', 'parse_mode' => 'HTML'],
            ['type' => 'video', 'supports_streaming' => true, 'media' => 'attach://file1', 'parse_mode' => 'HTML'],
            ['type' => 'photo', 'media' => 'attach://file2', 'parse_mode' => 'HTML'],
        ], json_decode($this->telegram->params(1)['media'], true), 'the photos and the video together, in order');
        self::assertSame(['file0' => self::JPEG, 'file1' => self::MP4, 'file2' => self::JPEG_2], $this->telegram->files(1), 'each file whole');
        self::assertSame(['animation' => self::GIF], $this->telegram->files(2));
        self::assertSame(['document' => self::APK], $this->telegram->files(3));
        self::assertSame('v2rayNG.apk', $this->telegram->params(3)['document'], 'a document goes with its own name');
        self::assertSame([BotApi::UPLOAD_TIMEOUT, BotApi::UPLOAD_TIMEOUT, BotApi::UPLOAD_TIMEOUT], array_map(fn(int $i): mixed => $this->telegram->history[$i]['options']['timeout'] ?? null, [1, 2, 3]), 'each upload gets the time an upload takes');
        self::assertNotSame(BotApi::UPLOAD_TIMEOUT, $this->telegram->history[4]['options']['timeout'] ?? null, 'words get the configured time');

        self::assertSame("<b>v2rayNG</b>\n\n۱. نصب کنید.\n۲. <b>وصل</b> شوید.", $this->telegram->params(4)['text']);
        self::assertSame([
            [['text' => 'Google Play', 'url' => 'https://play.google.com/store/apps/details?id=com.v2ray.ang']],
            [['text' => 'GitHub', 'url' => 'https://github.com/2dust/v2rayNG/releases']],
            [['text' => GuideMedia::LINK_LABEL, 'url' => 'https://www.aparat.com/v/abc']],
            [['text' => '⬅️ بازگشت', 'callback_data' => 'tutorial:p:1']],
        ], FakeTelegram::markupOf($this->telegram->params(4))['inline_keyboard'], 'its links and link items as buttons, then the caller\'s');
        self::assertSame(0, $sent, 'every file went; the link is no file');

        // The file ids Telegram gave, kept for this bot.
        self::assertSame(['photo-id-0', 'video-id-1', 'photo-id-2', 'gif-id', 'apk-id'], array_map(static fn(TutorialMedia $media): ?string => $media->refresh()->telegram_file_id, [$first, $video, $second, $gif, $apk]));
        self::assertSame((string) FakeTelegram::BOT_ID, $first->telegram_bot);

        // The next time, nothing is uploaded — and nothing announced.
        $this->telegram->reset();
        $this->sender()->sendGuide(self::CHAT, $this->guide->refresh());
        self::assertSame(['sendMediaGroup', 'sendAnimation', 'sendDocument', 'sendMessage'], $this->telegram->calls());
        self::assertSame([[], 'photo-id-0', 'gif-id', 'apk-id'], [$this->telegram->files(0), json_decode($this->telegram->params(0)['media'], true)[0]['media'], $this->telegram->params(1)['animation'], $this->telegram->params(2)['document']]);
        self::assertSame([[], []], [$this->telegram->files(1), $this->telegram->files(2)]);
    }

    public function testAnotherBotsFileIdIsUploadedAgainAndAFileIdTurnedDownIsSentFromTheHost(): void
    {
        $photo = $this->upload('a.jpg', self::JPEG);
        $photo->forceFill(['telegram_file_id' => 'old-bot-photo', 'telegram_bot' => '999'])->save();
        $saved = $photo->refresh()->updated_at;

        $this->sender()->sendGuide(self::CHAT, $this->guide->refresh());
        self::assertSame(['sendChatAction', 'sendPhoto', 'sendMessage'], $this->telegram->calls(), 'one photo is no album');
        self::assertSame(['photo' => self::JPEG], $this->telegram->files(1), 'a file id of another bot (its token changed) is never sent');
        self::assertSame(['one-photo-id', (string) FakeTelegram::BOT_ID], [$photo->refresh()->telegram_file_id, $photo->telegram_bot]);
        self::assertEquals($saved, $photo->updated_at, 'no save of the item: an editor\'s form open on it is not refused');

        // Two by file ids Telegram no longer takes: the album goes again from the host.
        $second = $this->upload('b.jpg', self::JPEG_2);
        $second->forceFill(['telegram_file_id' => 'gone-id', 'telegram_bot' => (string) FakeTelegram::BOT_ID])->save();
        $answers = $this->telegram;
        $tries = 0;
        $answers->on('sendMediaGroup', static function (array $params) use (&$tries): mixed {
            $tries++;

            return $tries === 1
                ? FakeTelegram::error(400, 'Bad Request: wrong file identifier/HTTP URL specified')
                : [['message_id' => 1, 'photo' => [['file_id' => 'new-0']]], ['message_id' => 2, 'photo' => [['file_id' => 'new-1']]]];
        });
        $this->telegram->reset();

        self::assertSame(0, $this->sender()->sendGuide(self::CHAT, $this->guide->refresh()), 'both went');
        self::assertSame(['sendMediaGroup', 'sendChatAction', 'sendMediaGroup', 'sendMessage'], $this->telegram->calls(), 'by their file ids, nothing announced; then from the host');
        self::assertSame([[], ['file0' => self::JPEG, 'file1' => self::JPEG_2]], [$this->telegram->files(0), $this->telegram->files(2)]);
        self::assertSame(['new-0', 'new-1'], [$photo->refresh()->telegram_file_id, $second->refresh()->telegram_file_id]);
    }

    public function testAnItemNeitherHoldsIsLeftOutQuietlyAndOneTelegramRefusesTooWhileTheTextGoes(): void
    {
        $photo = $this->upload('a.jpg', self::JPEG);
        unlink((string) $this->service(TutorialFiles::class)->pathOf($photo));
        TutorialMedia::query()->create(['guide_id' => $this->guide->id, 'kind' => MediaKind::Video, 'telegram_file_id' => 'stale', 'telegram_bot' => '999', 'sort' => 5]);
        $apk = $this->upload('v2rayNG.apk', self::APK);
        $this->telegram->on('sendDocument', static fn(): Response => FakeTelegram::error(400, 'Bad Request: file must be non-empty'));
        $logs = $this->logs();

        $sent = $this->sender()->sendGuide(self::CHAT, $this->guide->refresh());

        self::assertSame(['sendChatAction', 'sendDocument', 'sendMessage'], $this->telegram->calls(), 'the gone file and the stale id are not tried; the refused file is skipped');
        self::assertSame(3, $sent, 'what the preview says did not go');
        self::assertNull($apk->refresh()->telegram_file_id);
        self::assertTrue($logs->hasInfoThatContains('neither its file nor a Telegram file id of this bot holds it'));
        self::assertTrue($logs->hasWarningThatContains('could not be sent'));
    }

    public function testAnItemOfAKindThisVersionDoesNotKnowIsLeftOutAndTheRestGo(): void
    {
        $odd = $this->upload('a.jpg', self::JPEG);
        TutorialMedia::query()->whereKey($odd->id)->update(['kind' => 'hologram']);
        $this->upload('b.jpg', self::JPEG_2);
        $guide = $this->guide->refresh()->load('media');

        self::assertSame(1, $this->sender()->sendGuide(self::CHAT, $guide, TutorialSender::linkButtons($guide)), 'the odd one did not go');
        self::assertSame(['sendChatAction', 'sendPhoto', 'sendMessage'], $this->telegram->calls());
    }

    public function testTheChatsOwnTroubleGoesUp(): void
    {
        $this->upload('a.jpg', self::JPEG);
        $this->telegram->on('sendPhoto', static fn(): Response => FakeTelegram::error(403, 'Forbidden: bot was blocked by the user'));

        $this->expectException(TelegramApiException::class);
        $this->sender()->sendGuide(self::CHAT, $this->guide->refresh());
    }

    /**
     * An upload Telegram fails on (a 5xx) or turns down (a 400) is left out and the rest go on; one that gets no answer
     * (a timeout, a proxy's page) stops the guide's other uploads — they would wait as long — while what goes by file id
     * still goes; a call by file id with no answer stops the media: the text goes all the same, and tells.
     */
    public function testAFileThatDoesNotGoIsLeftOutAndTheRestAndTheTextGo(): void
    {
        $this->upload('how.mp4', self::MP4);
        $this->upload('loop.gif', self::GIF);
        $this->upload('v2rayNG.apk', self::APK);
        $this->telegram->on('sendVideo', static fn(): Response => FakeTelegram::error(502, 'Bad Gateway'));
        $this->telegram->on('sendAnimation', static fn(): Response => FakeTelegram::error(400, 'Bad Request: wrong file'));
        $logs = $this->logs();

        $sent = $this->sender()->sendGuide(self::CHAT, $this->guide->refresh());
        self::assertSame(['sendChatAction', 'sendVideo', 'sendAnimation', 'sendDocument', 'sendMessage'], $this->telegram->calls(), 'each failure its item\'s alone');
        self::assertSame('upload_video', $this->telegram->params(0)['action']);
        self::assertSame(2, $sent);
        self::assertTrue($logs->hasWarningThatContains('could not be sent'));

        // No answer to an upload: no other upload is tried; the GIF Telegram keeps by its file id still goes.
        TutorialMedia::query()->where('kind', MediaKind::Animation)->update(['telegram_file_id' => 'gif-kept', 'telegram_bot' => (string) FakeTelegram::BOT_ID]);
        TutorialMedia::query()->where('kind', MediaKind::Document)->update(['telegram_file_id' => null]);
        $this->telegram->on('sendVideo', static fn(): Response => new Response(504, ['Content-Type' => 'text/html'], '<html>Gateway Time-out</html>'));
        $this->telegram->on('sendAnimation', static fn(): array => ['message_id' => 300, 'animation' => ['file_id' => 'gif-kept']]);
        $this->telegram->reset();
        $sent = $this->sender()->sendGuide(self::CHAT, $this->guide->refresh());
        self::assertSame(['sendChatAction', 'sendVideo', 'sendAnimation', 'sendMessage'], $this->telegram->calls(), 'the document\'s upload not tried');
        self::assertSame(['gif-kept', 2], [$this->telegram->params(2)['animation'], $sent]);

        // No answer to a call by file id: Telegram is out of reach — no more media; the text is tried and goes here.
        TutorialMedia::query()->where('kind', MediaKind::Video)->update(['telegram_file_id' => 'video-kept', 'telegram_bot' => (string) FakeTelegram::BOT_ID]);
        $this->telegram->on('sendVideo', static fn(): Response => new Response(502, [], 'no JSON'));
        $this->telegram->reset();
        $sent = $this->sender()->sendGuide(self::CHAT, $this->guide->refresh());
        self::assertSame(['sendVideo', 'sendMessage'], $this->telegram->calls());
        self::assertSame(3, $sent);
    }

    public function testATextTurnedDownForItsButtonsGoesOnceMoreWithTheCallersRowsAlone(): void
    {
        $this->upload('a.jpg', self::JPEG);
        // Saved before the editors' check refused such addresses, or one Telegram refuses all the same.
        $this->guide->forceFill(['links' => [['label' => 'A', 'url' => "https://example.com\u{200B}/x"], ['label' => 'B', 'url' => 'https://user:pass@example.com/']]])->save();
        $tries = 0;
        $this->telegram->on('sendMessage', static function () use (&$tries): mixed {
            $tries++;

            return $tries === 1 ? FakeTelegram::error(400, 'Bad Request: BUTTON_URL_INVALID') : ['message_id' => 500];
        });
        $logs = $this->logs();
        $back = ['text' => '⬅️ بازگشت', 'callback_data' => 'tut:p:1'];

        $sent = $this->sender()->sendGuide(self::CHAT, $this->guide->refresh(), [...TutorialSender::linkButtons($this->guide), [$back]]);

        self::assertSame(['sendChatAction', 'sendPhoto', 'sendMessage', 'sendMessage'], $this->telegram->calls(), 'its media, then the text twice');
        self::assertSame($this->telegram->params(2)['text'], $this->telegram->params(3)['text'], 'the same steps');
        self::assertSame([[$back]], FakeTelegram::markupOf($this->telegram->params(3))['inline_keyboard'], 'with the way back alone');
        self::assertSame(0, $sent, 'its photo went');
        self::assertTrue($logs->hasWarningThatContains('https://user:pass@example.com/'), 'the buttons turned down logged');

        // Anything but a 400 — or one with no URL button to leave out — goes up as it is.
        $this->telegram->on('sendMessage', static fn(): Response => FakeTelegram::error(400, 'Bad Request: message is too long'));
        $this->telegram->reset();
        try {
            $this->sender()->sendGuide(self::CHAT, $this->guide->refresh(), [[$back]]);
            self::fail('A text turned down went nowhere');
        } catch (TelegramApiException) {
            self::assertSame(['sendPhoto', 'sendMessage'], $this->telegram->calls());
        }
    }

    public function testOnlyAnUploadKeepsAFileIdAndItsTimeGrowsWithItsSize(): void
    {
        $photo = $this->upload('a.jpg', self::JPEG);
        $photo->forceFill(['telegram_file_id' => 'kept-id', 'telegram_bot' => (string) FakeTelegram::BOT_ID])->save();
        $this->telegram->on('sendPhoto', static fn(): array => ['message_id' => 302, 'photo' => [['file_id' => 'another-spelling']]]);
        $saved = 0;
        $this->whileListening('eloquent.saved: ' . TutorialMedia::class, static function () use (&$saved): void {
            $saved++;
        }, fn(): int => $this->sender()->sendGuide(self::CHAT, $this->guide->refresh()));

        self::assertSame(['sendPhoto', 'sendMessage', 0, 'kept-id'], [...$this->telegram->calls(), $saved, $photo->refresh()->telegram_file_id], 'sent by its file id: nothing written, nothing announced');

        self::assertSame(BotApi::UPLOAD_TIMEOUT, BotApi::uploadTimeout(1024), 'a small file: the least');
        self::assertSame(400.0, BotApi::uploadTimeout(50 * 1024 * 1024), 'a 50 MB video: its time at the slow rate');
        self::assertSame(BotApi::MAX_UPLOAD_TIMEOUT, BotApi::uploadTimeout(10 * 50 * 1024 * 1024), 'ten of them: the most');
    }

    /** One guide at a time a chat: the same guide tapped again, or another one, while the first goes sends nothing. */
    public function testAGuideBeingSentToAChatHoldsOffAnyOtherSendThereMeanwhile(): void
    {
        $this->upload('a.jpg', self::JPEG);
        $other = TutorialGuide::query()->where('platform_id', $this->guide->platform_id)->whereKeyNot($this->guide->id)->firstOrFail();
        $hold = 'tutorial-sending|' . CurrentBot::id() . '|' . self::CHAT;
        $heldFor = null;
        $this->telegram->on('sendPhoto', function () use ($hold, &$heldFor): array {
            // An upload holds it again for as long as it may take.
            $heldFor = $this->service(RateLimiter::class)->availableIn($hold, 1);

            return ['message_id' => 302, 'photo' => [['file_id' => 'one-photo-id']]];
        });
        $again = 'not asked';
        $another = 'not asked';
        $this->telegram->on('sendMessage', function () use (&$again, &$another, $other): array {
            // Tapped again — and another guide tapped — while the first send goes: nothing.
            $again = $this->sender()->sendGuideOnce(self::CHAT, $this->guide);
            $another = $this->sender()->sendGuideOnce(self::CHAT, $other->load('media'));

            return ['message_id' => 600];
        });

        $first = $this->sender()->sendGuideOnce(self::CHAT, $this->guide->refresh());

        self::assertSame(0, $first);
        self::assertSame([null, null], [$again, $another]);
        self::assertGreaterThanOrEqual(TutorialSender::SENDING_SECONDS - 5, $heldFor, 'still held through the upload');
        self::assertSame(['sendChatAction', 'sendPhoto', 'sendMessage'], $this->telegram->calls(), 'the others sent nothing');
        $this->telegram->on('sendMessage', static fn(): array => ['message_id' => 601]);
        self::assertNotNull($this->sender()->sendGuideOnce(self::CHAT, $other), 'let go of once the first went');
        self::assertNotNull($this->sender()->sendGuideOnce(self::CHAT + 1, $this->guide), 'another chat\'s is its own');
    }

    /**
     * A chat that blocked the bot (or an update forged to name one) refuses the chat action that comes before the guide's
     * first upload: its refusal goes up and nothing is uploaded — tapped again and again, never a file.
     */
    public function testAChatThatBlockedTheBotGetsNoUpload(): void
    {
        $this->upload('how.mp4', self::MP4);
        $this->upload('v2rayNG.apk', self::APK);
        $this->telegram->on('sendChatAction', static fn(): Response => FakeTelegram::error(403, 'Forbidden: bot was blocked by the user'));

        foreach ([1, 2, 3] as $tap) {
            try {
                $this->sender()->sendGuideOnce(self::CHAT, $this->guide->refresh());
                self::fail('A blocked chat\'s refusal went nowhere');
            } catch (TelegramApiException $e) {
                self::assertSame(403, $e->errorCode, "tap {$tap}");
            }
        }

        self::assertSame(['sendChatAction', 'sendChatAction', 'sendChatAction'], $this->telegram->calls(), 'no file uploaded, no text tried');
        self::assertSame(0, $this->service(RateLimiter::class)->availableIn('tutorial-sending|' . CurrentBot::id() . '|' . self::CHAT, 1), 'the chat let go of');
    }

    /**
     * A file being uploaded for one chat is held: another chat's send meanwhile leaves it out — its text and links still
     * go, and the log says why — rather than upload it again; once the first upload landed, it goes by its file id.
     */
    public function testAFileBeingUploadedForOneChatIsLeftOutOfAnotherChatsSendMeanwhile(): void
    {
        $video = $this->upload('how.mp4', self::MP4);
        $logs = $this->logs();
        // Another webhook request — another customer — with a sender of its own.
        $other = new TutorialSender($this->service(BotApi::class), $this->service(TutorialFiles::class), $this->service(\Psr\Log\LoggerInterface::class), $this->service(RateLimiter::class));
        $uploads = 0;
        $meanwhile = null;
        $this->telegram->on('sendVideo', function (array $params) use (&$uploads, &$meanwhile, $other): array {
            if ($params['video'] === 'how.mp4') {
                $uploads++;
            }
            $meanwhile ??= $other->sendGuideOnce(self::CHAT + 1, TutorialGuide::query()->with('media')->findOrFail($this->guide->id));

            return ['message_id' => 400, 'video' => ['file_id' => 'video-id']];
        });

        $this->sender()->sendGuideOnce(self::CHAT, $this->guide->refresh());

        self::assertSame(1, $uploads, 'uploaded once');
        self::assertSame(1, $meanwhile, 'the other chat got the guide without it');
        self::assertSame(['sendChatAction', 'sendVideo', 'sendMessage', 'sendMessage'], $this->telegram->calls(), 'the other chat\'s text went while the upload was on its way');
        self::assertSame((string) (self::CHAT + 1), $this->telegram->params(2)['chat_id']);
        self::assertTrue($logs->hasInfoThatContains('it is being uploaded to Telegram for another chat'));
        self::assertSame('video-id', $video->refresh()->telegram_file_id);

        $this->telegram->reset();
        self::assertSame(0, $other->sendGuideOnce(self::CHAT + 1, $this->guide->refresh()), 'then by its file id');
        self::assertSame([['sendVideo', 'sendMessage'], 'video-id'], [$this->telegram->calls(), $this->telegram->params(0)['video']]);
    }

    /**
     * A picture Telegram takes as no photo for its size (width and height together past 10000, or one side 20 times the
     * other: a long scrolling screenshot) goes as a file, on its own and never in the album, and by that file's id after;
     * the editors see it (`as_file`).
     */
    public function testAPictureTelegramTakesAsNoPhotoGoesAsAFile(): void
    {
        $scroll = "\x89PNG\r\n\x1A\n" . "\x00\x00\x00\x0DIHDR" . pack('NN', 1080, 20000) . "\x08\x02\x00\x00\x00" . "\x00\x00\x00\x00" . 'pixels';
        $tall = $this->upload('scroll.png', $scroll);
        $this->upload('a.jpg', self::JPEG);
        $this->upload('how.mp4', self::MP4);
        $this->telegram->on('sendDocument', static fn(): array => ['message_id' => 301, 'document' => ['file_id' => 'scroll-doc-id']]);
        self::assertTrue($this->service(TutorialFiles::class)->asFile($tall));
        self::assertFalse($this->service(TutorialFiles::class)->asFile(TutorialMedia::query()->where('file_name', 'a.jpg')->firstOrFail()));

        self::assertSame(0, $this->sender()->sendGuide(self::CHAT, $this->guide->refresh()));
        self::assertSame(['sendChatAction', 'sendMediaGroup', 'sendDocument', 'sendMessage'], $this->telegram->calls());
        self::assertSame(['photo', 'video'], array_column(json_decode($this->telegram->params(1)['media'], true), 'type'), 'the album without it');
        self::assertSame(['document' => $scroll], $this->telegram->files(2), 'sent whole, as a file');
        self::assertSame('scroll-doc-id', $tall->refresh()->telegram_file_id);

        $this->telegram->reset();
        $this->sender()->sendGuide(self::CHAT, $this->guide->refresh());
        self::assertSame(['sendMediaGroup', 'sendDocument', 'sendMessage'], $this->telegram->calls());
        self::assertSame('scroll-doc-id', $this->telegram->params(1)['document'], 'by the file\'s id, as a file again');

        self::assertSame([true, false, false], array_map(fn(TutorialMedia $media): bool => $this->service(\App\Modules\Tutorials\Services\Tutorials::class)->presentMedia($media)['as_file'], TutorialMedia::query()->where('guide_id', $this->guide->id)->orderBy('sort')->get()->all()));
    }

    /**
     * A picture that once went as a file, its file gone from the host since (a restore on another host): its kept id is a
     * document's, which Telegram turns down as a photo — it goes by that id as a file, never left out.
     */
    public function testAPictureThatWentAsAFileGoesAsOneByItsIdOnceItsFileIsGone(): void
    {
        $scroll = "\x89PNG\r\n\x1A\n" . "\x00\x00\x00\x0DIHDR" . pack('NN', 1080, 20000) . "\x08\x02\x00\x00\x00" . "\x00\x00\x00\x00" . 'pixels';
        $tall = $this->upload('scroll.png', $scroll);
        $this->telegram->on('sendDocument', static fn(): array => ['message_id' => 301, 'document' => ['file_id' => 'scroll-doc-id']]);
        $this->sender()->sendGuide(self::CHAT, $this->guide->refresh());
        self::assertSame('scroll-doc-id', $tall->refresh()->telegram_file_id);
        unlink((string) $this->service(TutorialFiles::class)->pathOf($tall));
        $this->telegram->on('sendPhoto', static fn(array $params): mixed => $params['photo'] === 'scroll-doc-id' ? FakeTelegram::error(400, 'Bad Request: type of file mismatch') : ['message_id' => 302]);
        $this->telegram->reset();

        self::assertSame(0, $this->sender()->sendGuide(self::CHAT, $this->guide->refresh()), 'it went');
        self::assertSame(['sendPhoto', 'sendDocument', 'sendMessage'], $this->telegram->calls());
        self::assertSame('scroll-doc-id', $this->telegram->params(1)['document'], 'by its id, as a file');
    }

    public function testAnAlbumsPremiumEmojiGoPlainWhenTelegramRefusesThemAndTheFilesGoWholeAgain(): void
    {
        $this->upload('a.jpg', self::JPEG, '<tg-emoji emoji-id="5368324170671202286">👍</tg-emoji> اول');
        $this->upload('b.jpg', self::JPEG_2);
        $tries = 0;
        $this->telegram->on('sendMediaGroup', static function () use (&$tries): mixed {
            $tries++;

            return $tries === 1 ? FakeTelegram::error(400, 'Bad Request: CUSTOM_EMOJI_INVALID') : [['message_id' => 1], ['message_id' => 2]];
        });

        $this->sender()->sendGuide(self::CHAT, $this->guide->refresh());

        self::assertSame(['sendChatAction', 'sendMediaGroup', 'sendMediaGroup', 'sendMessage'], $this->telegram->calls());
        self::assertSame('<tg-emoji emoji-id="5368324170671202286">👍</tg-emoji> اول', json_decode($this->telegram->params(1)['media'], true)[0]['caption']);
        self::assertSame('👍 اول', json_decode($this->telegram->params(2)['media'], true)[0]['caption'], 'sent again with its plain emoji');
        self::assertSame(['file0' => self::JPEG, 'file1' => self::JPEG_2], $this->telegram->files(2), 'its files whole the second time too');
    }

    public function testAFloodWaitSendsTheWholeFileAgain(): void
    {
        $this->upload('loop.gif', self::GIF);
        $tries = 0;
        $this->telegram->on('sendAnimation', static function () use (&$tries): mixed {
            $tries++;

            return $tries === 1 ? FakeTelegram::flood(1) : ['message_id' => 9, 'animation' => ['file_id' => 'gif-id']];
        });

        self::assertSame(0, $this->sender()->sendGuide(self::CHAT, $this->guide->refresh()));
        self::assertSame([['animation' => self::GIF], ['animation' => self::GIF]], [$this->telegram->files(1), $this->telegram->files(2)]);
        self::assertSame(BotApi::UPLOAD_TIMEOUT, $this->telegram->history[1]['options']['timeout'] ?? null, 'an upload from disk gets an upload\'s time');
    }

    public function testTheTitleIsBoldWithItsPremiumEmojiAndLeftOutWhenItWouldNotFit(): void
    {
        $guide = new TutorialGuide(['title' => '🚀 <Fast> & co', 'emoji_id' => '42', 'body' => null]);
        self::assertSame('<b><tg-emoji emoji-id="42">🚀</tg-emoji> &lt;Fast&gt; &amp; co</b>', TutorialSender::text($guide));

        $guide->body = str_repeat('م', 4090);
        self::assertSame($guide->body, TutorialSender::text($guide), 'the steps alone: the title is on the button that opened them');
        $guide->body = 'کوتاه';
        self::assertSame("<b><tg-emoji emoji-id=\"42\">🚀</tg-emoji> &lt;Fast&gt; &amp; co</b>\n\nکوتاه", TutorialSender::text($guide));
    }

    public function testAFileAnAdminSendsIsKeptByItsFileIdAndDownloadedWhileTelegramHandsItOver(): void
    {
        $this->telegram->on('getFile', static fn(array $params): array => ['file_id' => $params['file_id'], 'file_path' => 'photos/file_7.jpg', 'file_size' => strlen(self::JPEG)]);
        $this->telegram->on('file_7.jpg', static fn(): Response => new Response(200, [], self::JPEG));

        $photo = $this->media()->keepFromTelegram($this->guide, MediaKind::Photo, 'AgAD-photo', null, null, strlen(self::JPEG), 'از <b>ربات</b>');
        self::assertSame(['AgAD-photo', (string) FakeTelegram::BOT_ID, 'image/jpeg', strlen(self::JPEG), 'از <b>ربات</b>'], [$photo->telegram_file_id, $photo->telegram_bot, $photo->mime, $photo->size, $photo->caption]);
        self::assertMatchesRegularExpression('~^1/[0-9a-f]{32}\.jpg$~', (string) $photo->path);
        self::assertSame(self::JPEG, file_get_contents((string) $this->service(TutorialFiles::class)->pathOf($photo)), 'downloaded to the host: the mini app shows it');

        // Past the Bot API's 20 MB: Telegram's alone, nothing asked — and why.
        $this->telegram->reset();
        $video = $this->media()->keepFromTelegram($this->guide, MediaKind::Video, 'BAAD-video', 'big.mp4', 'video/mp4', 30 * 1024 * 1024, null, $why);
        self::assertSame([[], null, 'big.mp4', 'video/mp4', 30 * 1024 * 1024, BotOnly::TooBig], [$this->telegram->calls(), $video->path, $video->file_name, $video->mime, $video->size, $why]);

        // A script is refused as the panel refuses it, by its name — or, downloaded, by its bytes; nothing is kept.
        foreach ([['install.php', 'text/x-php'], ['page.HTML', 'text/html'], ['feed.xml', 'text/xml']] as [$name, $mime]) {
            try {
                $this->media()->keepFromTelegram($this->guide, MediaKind::Document, 'BQAD-script', $name, $mime, 100);
                self::fail("{$name} was kept");
            } catch (ValidationException $e) {
                self::assertSame([TutorialFiles::REFUSED], $e->errors()['file'], $name);
            }
        }
        self::assertSame([], $this->telegram->calls(), 'not even downloaded');
        $this->telegram->on('getFile', static fn(): array => ['file_path' => 'documents/file_6.txt', 'file_size' => 40]);
        $this->telegram->on('file_6.txt', static fn(): Response => new Response(200, [], '<!-- note --><script>alert(1)</script>'));
        try {
            $this->media()->keepFromTelegram($this->guide, MediaKind::Document, 'BQAD-page', 'readme.txt', 'text/plain', 40);
            self::fail('A page named as text was kept');
        } catch (ValidationException $e) {
            self::assertSame([TutorialFiles::REFUSED], $e->errors()['file']);
        }
        self::assertSame(0, TutorialMedia::query()->where('telegram_file_id', 'like', 'BQAD-%')->count());

        // A file Telegram would not hand over stays Telegram's.
        $this->telegram->on('getFile', static fn(): Response => FakeTelegram::error(400, 'Bad Request: file is too big'));
        $apk = $this->media()->keepFromTelegram($this->guide, MediaKind::Document, 'BQAD-apk', 'v2rayNG.apk', 'application/vnd.android.package-archive', 1000, null, $why);
        self::assertSame([null, 'BQAD-apk', 'v2rayNG.apk', BotOnly::NotDownloaded], [$apk->path, $apk->telegram_file_id, $apk->file_name, $why]);

        // A GIF as Telegram keeps it — an MP4 — is an animation the host serves as video.
        $this->telegram->on('getFile', static fn(): array => ['file_path' => 'animations/file_9.mp4', 'file_size' => strlen(self::MP4)]);
        $this->telegram->on('file_9.mp4', static fn(): Response => new Response(200, [], self::MP4));
        $gif = $this->media()->keepFromTelegram($this->guide, MediaKind::Animation, 'CgAD-gif', 'loop.gif.mp4', 'video/mp4', strlen(self::MP4));
        self::assertSame(['animation', 'video/mp4'], [$gif->kind->value, $gif->mime]);
        self::assertNotNull($gif->path);

        // And a photo whose bytes are no picture is not kept on the host.
        $this->telegram->on('getFile', static fn(): array => ['file_path' => 'photos/file_8.jpg', 'file_size' => 5]);
        $this->telegram->on('file_8.jpg', static fn(): Response => new Response(200, [], '<html>'));
        self::assertNull($this->media()->keepFromTelegram($this->guide, MediaKind::Photo, 'AgAD-odd', botOnly: $why)->path);
        self::assertSame(BotOnly::OtherKind, $why);

        foreach (range(TutorialMedia::query()->count() + 1, Limits::MEDIA) as $n) {
            $this->media()->keepFromTelegram($this->guide, MediaKind::Video, "id-{$n}", size: 30 * 1024 * 1024);
        }
        try {
            $this->media()->keepFromTelegram($this->guide, MediaKind::Video, 'one-more', size: 30 * 1024 * 1024);
            self::fail('An eleventh item was kept');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('status', $e->errors());
        }
        self::assertSame([], array_values(array_filter($this->keptFiles(), static fn(string $file): bool => str_ends_with($file, '.part'))), 'no temporary file is left behind');
    }

    private function upload(string $name, string $bytes, ?string $caption = null): TutorialMedia
    {
        return $this->media()->upload($this->guide, $this->sent($name, $bytes), ['caption' => $caption]);
    }

    private function media(): GuideMedia
    {
        return $this->service(GuideMedia::class);
    }

    private function sender(): TutorialSender
    {
        return $this->service(TutorialSender::class);
    }
}

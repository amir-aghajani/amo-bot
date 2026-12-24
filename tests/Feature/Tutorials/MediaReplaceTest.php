<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Tutorials\Enums\BotOnly;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Modules\Tutorials\Support\Limits;
use GuzzleHttp\Psr7\Response;
use Tests\HttpTestCase;
use Tests\Support\FakeTelegram;

/**
 * A file item's file replaced in place: a new item under a new id takes the old one's place — its caption, its place
 * among the guide's media —, its kind and file the new file's, no Telegram file id until the bot sends it (or the sent
 * file's, from the bot); the old row and its file go. An agent's quota counts the old file as freed. A link, a refused
 * file or an item deleted meanwhile changes nothing and leaves no file behind (words saved for one replaced meanwhile are
 * refused as gone); and a send in flight writing a file id back onto the old row never reaches the new one.
 */
final class MediaReplaceTest extends HttpTestCase
{
    use TutorialFolder;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00jpeg-bytes";
    private const MP4 = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00mp4-bytes-0123456789";

    private TutorialGuide $guide;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
        $this->guide = TutorialGuide::query()->where('title', 'v2rayNG')->orderBy('id')->firstOrFail();
    }

    public function testAPhotoIsReplacedByAVideoUnderANewIdInItsPlace(): void
    {
        $photo = $this->uploaded('screen.jpg', self::JPEG, ['caption' => 'صفحه <b>اول</b>']);
        $link = $this->decode($this->postJson($this->mediaPath(), ['kind' => 'link', 'url' => 'https://www.aparat.com/v/abc']))['media'];
        // The bot sent it once: its file id is the old file's.
        TutorialMedia::query()->whereKey($photo['id'])->update(['telegram_file_id' => 'AgAD-old', 'telegram_bot' => (string) FakeTelegram::BOT_ID]);
        $this->telegram();
        $oldPath = (string) $this->service(TutorialFiles::class)->pathOf(TutorialMedia::query()->findOrFail($photo['id']));

        $response = $this->upload("/api/admin/tutorials/media/{$photo['id']}/replace", 'file', 'how.mp4', self::MP4, ['caption' => 'نادیده']);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $video = $this->decode($response)['media'];
        self::assertNotSame($photo['id'], $video['id'], 'a new id: no cache keeps showing the old file');
        self::assertSame(['video', 'how.mp4', 'video/mp4', strlen(self::MP4), true, false, 'صفحه <b>اول</b>', 1], [
            $video['kind'], $video['file_name'], $video['mime'], $video['size'], $video['has_file'], $video['in_telegram'], $video['caption'], $video['sort'],
        ], 'its caption and place kept, the caption sent ignored');
        self::assertNull(TutorialMedia::query()->find($photo['id']), 'the old row gone');
        $new = TutorialMedia::query()->findOrFail($video['id']);
        self::assertSame([null, null], [$new->telegram_file_id, $new->telegram_bot], 'the old file\'s Telegram id is no file id of the new one');
        self::assertFileDoesNotExist($oldPath);
        self::assertSame(self::MP4, file_get_contents((string) $this->service(TutorialFiles::class)->pathOf($new)));
        self::assertSame([basename((string) $new->path)], $this->keptFiles(), 'the new file alone: nothing left behind');
        self::assertSame([$video['id'], $link['id']], array_column($this->decode($this->get('/api/admin/tutorials'))['platforms'][0]['guides'][0]['media'], 'id'));
    }

    public function testAnAgentsShopNearItsQuotaCountsTheOldFileAsFreed(): void
    {
        $bot = $this->agentBot();
        $old = CurrentBot::run($bot, function (): TutorialMedia {
            $platform = TutorialPlatform::query()->create(['name' => '🤖 اندروید', 'kind' => 'android']);
            $guide = TutorialGuide::query()->create(['platform_id' => $platform->id, 'title' => 'v2rayNG']);
            // The shop's other files and this one leave it 10 bytes (as their rows say; their files are there).
            TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Document, 'path' => $this->standIn('zip'), 'size' => Limits::AGENT_QUOTA - 110, 'sort' => 1]);

            return TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Animation, 'path' => $this->standIn('gif'), 'mime' => 'image/gif', 'size' => 100, 'caption' => 'حلقه', 'sort' => 2]);
        });
        $oldFile = $this->tutorialsFolder() . '/' . $old->path;
        $this->loginAsAgent($bot);

        // 15 bytes more than the old file: past the room left even with it freed.
        $this->assertRefusedUnder('file', TutorialFiles::overQuotaMessage(), $this->upload("/api/agent/tutorials/media/{$old->id}/replace", 'file', 'b.gif', self::gif(115)));
        self::assertTrue(CurrentBot::run($bot, static fn(): bool => TutorialMedia::query()->whereKey($old->id)->exists()), 'the old item intact');
        self::assertFileExists($oldFile);
        self::assertCount(2, $this->keptFiles(), 'no file of the refused one');

        // 5 bytes more: it alone would not fit the 10 left, with the old one freed it does.
        $response = $this->upload("/api/agent/tutorials/media/{$old->id}/replace", 'file', 'c.gif', self::gif(105));
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $new = $this->decode($response)['media'];
        self::assertSame(['animation', 105, 'حلقه', 2], [$new['kind'], $new['size'], $new['caption'], $new['sort']]);
        self::assertFileDoesNotExist($oldFile);
        self::assertSame(['bytes' => Limits::AGENT_QUOTA - 5, 'quota' => Limits::AGENT_QUOTA], $this->decode($this->get('/api/agent/tutorials'))['usage']);
    }

    public function testAnItemOfAKindThisVersionDoesNotKnowCanStillBeReplaced(): void
    {
        $odd = $this->uploaded('screen.jpg', self::JPEG, ['caption' => 'قدیمی']);
        // Written by a version that knows a kind this one does not: shown as a file whose state could not be read.
        TutorialMedia::query()->whereKey($odd['id'])->update(['kind' => 'hologram']);

        $response = $this->upload("/api/admin/tutorials/media/{$odd['id']}/replace", 'file', 'how.mp4', self::MP4);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $video = $this->decode($response)['media'];
        self::assertSame(['video', 'قدیمی', false], [$video['kind'], $video['caption'], $video['check_failed']]);
        self::assertNull(TutorialMedia::query()->find($odd['id']), 'the odd row gone');
    }

    public function testALinkHasNoFileToReplace(): void
    {
        $link = $this->decode($this->postJson($this->mediaPath(), ['kind' => 'link', 'url' => 'https://www.aparat.com/v/abc']))['media'];

        $this->assertRefusedUnder('file', GuideMedia::NO_FILE_IN_A_LINK, $this->upload("/api/admin/tutorials/media/{$link['id']}/replace", 'file', 'a.jpg', self::JPEG));
        self::assertSame('https://www.aparat.com/v/abc', TutorialMedia::query()->findOrFail($link['id'])->url);
        self::assertSame([], $this->keptFiles(), 'refused before a byte was kept');

        $this->telegram();
        try {
            $this->service(GuideMedia::class)->replaceFromTelegram(TutorialMedia::query()->findOrFail($link['id']), MediaKind::Photo, 'AgAD-1');
            self::fail('A link\'s file was replaced');
        } catch (ValidationException $e) {
            self::assertSame(['file' => [GuideMedia::NO_FILE_IN_A_LINK]], $e->errors());
        }
        self::assertNotContains('getFile', $this->telegram()->calls());
    }

    public function testARefusedFileLeavesTheOldItemAsItWas(): void
    {
        $photo = $this->uploaded('screen.jpg', self::JPEG, ['caption' => 'صفحه اول']);
        $kept = $this->keptFiles();
        $path = "/api/admin/tutorials/media/{$photo['id']}/replace";

        $this->assertRefusedUnder('file', TutorialFiles::REFUSED, $this->upload($path, 'file', 'setup.php', '<?php echo 1;'));
        $this->assertRefusedUnder('file', TutorialFiles::EMPTY, $this->upload($path, 'file', 'empty.zip', ''));
        $this->assertRefusedUnder('file', 'حجم عکس حداکثر ۱۰ مگابایت می‌تواند باشد.', $this->upload($path, 'file', 'big.jpg', self::JPEG . str_repeat('x', Limits::PHOTO_BYTES)));
        $this->assertRefusedUnder('file', TutorialFiles::NO_FILE, $this->unchecked()->upload($path, 'other', 'a.jpg', self::JPEG));

        $same = TutorialMedia::query()->findOrFail($photo['id']);
        self::assertSame([MediaKind::Photo, 'screen.jpg', 'صفحه اول'], [$same->kind, $same->file_name, $same->caption]);
        self::assertSame(self::JPEG, file_get_contents((string) $this->service(TutorialFiles::class)->pathOf($same)));
        self::assertSame($kept, $this->keptFiles(), 'its file alone, nothing of the refused ones');

        // A document sent to the bot named as a script: refused before anything is asked of Telegram.
        $this->telegram();
        try {
            $this->service(GuideMedia::class)->replaceFromTelegram($same, MediaKind::Document, 'BQAD-php', 'setup.php');
            self::fail('A script was kept');
        } catch (ValidationException $e) {
            self::assertSame(['file' => [TutorialFiles::REFUSED]], $e->errors());
        }
        self::assertTrue(TutorialMedia::query()->whereKey($photo['id'])->exists());
        self::assertNotContains('getFile', $this->telegram()->calls());
    }

    public function testAnItemDeletedMeanwhileIsSaidToBeGoneAndLeavesNoFile(): void
    {
        $media = $this->service(GuideMedia::class);
        $stale = TutorialMedia::query()->findOrFail($this->uploaded('a.jpg', self::JPEG)['id']);
        // Deleted in another panel after this one read it.
        $media->delete(TutorialMedia::query()->findOrFail($stale->id));

        try {
            $media->replace($stale, $this->sent('how.mp4', self::MP4));
            self::fail('A deleted item was replaced');
        } catch (ValidationException $e) {
            self::assertSame(['status' => [GuideMedia::MEDIA_GONE]], $e->errors());
        }
        self::assertSame(0, TutorialMedia::query()->count(), 'none brought back');
        self::assertSame([], $this->keptFiles(), 'the new file let go of');

        // Its guide deleted meanwhile, the item with it.
        $other = TutorialMedia::query()->findOrFail($this->uploaded('b.jpg', self::JPEG)['id']);
        self::assertSame(204, $this->deleteJson("/api/admin/tutorials/guides/{$this->guide->id}")->getStatusCode());
        try {
            $media->replace($other, $this->sent('how.mp4', self::MP4));
            self::fail('An item of a deleted guide was replaced');
        } catch (ValidationException $e) {
            self::assertSame(['status' => [GuideMedia::GUIDE_GONE]], $e->errors());
        }
        self::assertSame([], $this->keptFiles());
    }

    public function testAFileSentToTheBotReplacesAnItemDownloadedOrByItsFileIdAlone(): void
    {
        $telegram = $this->telegram();
        $telegram->on('getFile', static fn(array $params): array => ['file_id' => $params['file_id'], 'file_path' => 'videos/file_1.mp4', 'file_size' => strlen(self::MP4)]);
        $telegram->on('file_1.mp4', static fn(): Response => new Response(200, [], self::MP4));
        $media = $this->service(GuideMedia::class);
        $photo = TutorialMedia::query()->findOrFail($this->uploaded('screen.jpg', self::JPEG, ['caption' => 'مرحله اول'])['id']);
        $photoFile = (string) $this->service(TutorialFiles::class)->pathOf($photo);

        // Downloaded: on the host, by the sent file's Telegram id.
        $video = $media->replaceFromTelegram($photo, MediaKind::Video, 'BAAD-1', 'how.mp4', 'video/mp4', strlen(self::MP4), $why);
        self::assertNull($why);
        self::assertNotSame($photo->id, $video->id);
        self::assertSame([MediaKind::Video, 'BAAD-1', (string) FakeTelegram::BOT_ID, 'how.mp4', 'video/mp4', strlen(self::MP4), 'مرحله اول', 1], [
            $video->kind, $video->telegram_file_id, $video->telegram_bot, $video->file_name, $video->mime, $video->size, $video->caption, $video->sort,
        ]);
        self::assertSame(self::MP4, file_get_contents((string) $this->service(TutorialFiles::class)->pathOf($video)));
        self::assertNull(TutorialMedia::query()->find($photo->id));
        self::assertFileDoesNotExist($photoFile);
        $videoFile = (string) $this->service(TutorialFiles::class)->pathOf($video);

        // Past what Telegram hands a bot: by its file id alone, nothing asked of Telegram, the old file gone all the same.
        $calls = count($telegram->calls());
        $big = $media->replaceFromTelegram($video, MediaKind::Video, 'BAAD-big', 'install.mp4', 'video/mp4', 30 * 1024 * 1024, $why);
        self::assertSame(BotOnly::TooBig, $why);
        self::assertSame([null, 'BAAD-big', (string) FakeTelegram::BOT_ID, 'install.mp4', 30 * 1024 * 1024, 'مرحله اول', 1], [
            $big->path, $big->telegram_file_id, $big->telegram_bot, $big->file_name, $big->size, $big->caption, $big->sort,
        ]);
        self::assertCount($calls, $telegram->calls(), 'nothing asked of Telegram');
        self::assertFileDoesNotExist($videoFile);
        self::assertSame([], $this->keptFiles());
        self::assertSame([$big->id], TutorialMedia::query()->pluck('id')->all());
    }

    /** Another file of the agent's placed while the sent one was downloaded: counted with the rows held, it stays Telegram's alone. */
    public function testAFileSentToTheBotPastTheQuotaOnceAnotherWriteLandedIsKeptByItsFileIdAlone(): void
    {
        $telegram = $this->telegram();
        $telegram->on('getFile', static fn(array $params): array => ['file_id' => $params['file_id'], 'file_path' => 'videos/file_1.mp4', 'file_size' => strlen(self::MP4)]);
        $telegram->on('file_1.mp4', static fn(): Response => new Response(200, [], self::MP4));
        $bot = $this->agentBot();
        [$old, $meanwhile] = CurrentBot::run($bot, function (): array {
            $platform = TutorialPlatform::query()->create(['name' => '🤖 اندروید', 'kind' => 'android']);
            $guide = TutorialGuide::query()->create(['platform_id' => $platform->id, 'title' => 'v2rayNG']);
            // 40 bytes left beside this 100-byte GIF: the video fits with it freed, as the download first counts it.
            TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Document, 'path' => $this->standIn('zip'), 'size' => Limits::AGENT_QUOTA - 140, 'sort' => 1]);
            $old = TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Animation, 'path' => $this->standIn('gif'), 'mime' => 'image/gif', 'size' => 100, 'caption' => 'حلقه', 'sort' => 2]);

            return [$old, $this->standIn('zip')];
        });
        $oldFile = $this->tutorialsFolder() . '/' . $old->path;

        $new = CurrentBot::run($bot, function () use ($old, $meanwhile, &$why): TutorialMedia {
            return $this->whileTheShopIsHeld(
                static fn() => TutorialMedia::query()->create(['guide_id' => $old->guide_id, 'kind' => MediaKind::Document, 'path' => $meanwhile, 'size' => 150, 'sort' => 3]),
                function () use ($old, &$why): TutorialMedia {
                    return $this->service(GuideMedia::class)->replaceFromTelegram($old, MediaKind::Video, 'BAAD-1', 'how.mp4', 'video/mp4', strlen(self::MP4), $why);
                },
            );
        });

        self::assertSame([null, 'BAAD-1', BotOnly::QuotaFull, 'how.mp4', 'حلقه', 2], [$new->path, $new->telegram_file_id, $why, $new->file_name, $new->caption, $new->sort], 'by its file id: the bot still sends it');
        self::assertFalse(CurrentBot::run($bot, static fn(): bool => TutorialMedia::query()->whereKey($old->id)->exists()), 'the old item gone all the same');
        self::assertFileDoesNotExist($oldFile);
        self::assertCount(2, $this->keptFiles(), 'the other two files alone: the download let go of');
    }

    /** Words saved for an item replaced meanwhile (another panel, the bot): said to be gone, never saved as nothing. */
    public function testWordsSavedForAnItemReplacedMeanwhileAreRefusedAsGone(): void
    {
        $media = $this->service(GuideMedia::class);
        $stale = TutorialMedia::query()->findOrFail($this->uploaded('a.jpg', self::JPEG, ['caption' => 'قدیمی'])['id']);
        $media->replace(TutorialMedia::query()->findOrFail($stale->id), $this->sent('how.mp4', self::MP4));

        self::assertSame(['status' => [GuideMedia::MEDIA_GONE]], $this->refusedWith(static fn() => $media->update($stale, ['caption' => 'تازه'])));
        self::assertSame(['قدیمی'], TutorialMedia::query()->pluck('caption')->all(), 'the new item as it was');

        $saved = $media->update(TutorialMedia::query()->firstOrFail(), ['caption' => 'تازه']);
        self::assertSame('تازه', $saved->caption);
    }

    public function testASendInFlightWritingAFileIdOntoTheOldRowLeavesTheNewOneAlone(): void
    {
        $photo = $this->uploaded('screen.jpg', self::JPEG);
        // What a send of the guide read before the file was replaced (TutorialSender).
        $inFlight = TutorialMedia::query()->findOrFail($photo['id']);

        $new = $this->decode($this->upload("/api/admin/tutorials/media/{$photo['id']}/replace", 'file', 'how.mp4', self::MP4))['media'];
        // The send ends: Telegram's file id for the old picture written back onto the row it read.
        $inFlight->forceFill(['telegram_file_id' => 'AgAD-old-picture', 'telegram_bot' => (string) FakeTelegram::BOT_ID])->save();

        self::assertSame([$new['id']], TutorialMedia::query()->pluck('id')->all(), 'the old row not brought back');
        self::assertSame([null, null], array_values(TutorialMedia::query()->findOrFail($new['id'])->only(['telegram_file_id', 'telegram_bot'])), 'the new file never sent as the old picture');
    }

    /**
     * Upload a file to the guide; its media item.
     *
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private function uploaded(string $name, string $bytes, array $fields = []): array
    {
        $response = $this->upload($this->mediaPath(), 'file', $name, $bytes, $fields);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['media'];
    }

    private function mediaPath(): string
    {
        return "/api/admin/tutorials/guides/{$this->guide->id}/media";
    }

    /** A GIF of `$bytes` bytes. */
    private static function gif(int $bytes): string
    {
        return str_pad('GIF89a', $bytes, 'x');
    }
}

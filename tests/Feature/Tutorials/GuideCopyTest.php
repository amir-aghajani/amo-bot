<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Tutorials\Api\TutorialsController;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\GuideCopier;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Modules\Tutorials\Services\Tutorials;
use App\Modules\Tutorials\Support\Limits;
use App\Support\Persian;
use App\Support\Validation;
use GuzzleHttp\Client;
use Psr\Log\LoggerInterface;
use Tests\Fakes\NullSleeper;
use Tests\HttpTestCase;

/**
 * A guide copied in the panels («کپی آموزش»): a draft — switched off, not ⭐ — after the device's guides, its words as
 * they are, its media in order: links, files on the host duplicated to files of their own (the bot's file id kept),
 * files the bot alone holds by their file id (one whose host file goes as it is copied too); an item neither holds, or
 * whose check fails, left out and counted. Its title the guide's own on another device, else the first free «(کپی)»,
 * picked with the device held (two copies at once take one each); one given is held to a title's rules. A full device,
 * a raced title or an agent's quota — counted again with the shop's row held — creates nothing and leaves no file behind.
 */
final class GuideCopyTest extends HttpTestCase
{
    use TutorialFolder;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00jpeg-bytes";
    private const MP4 = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00mp4-bytes-0123456789";
    private const EMOJI = '5368324170671202286';

    /** The bot id of FakeTelegram's token: the shop's bot holds what it sent by file ids of its own. */
    private const BOT = '4242';

    private TutorialPlatform $platform;

    private TutorialGuide $guide;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
        $this->telegram();
        $this->platform = $this->service(Tutorials::class)->createPlatform(['name' => '🧪 آزمایش', 'kind' => 'android']);
        $this->guide = $this->service(Tutorials::class)->createGuide([
            'platform_id' => $this->platform->id,
            'title' => '🚀 Fast',
            'emoji_id' => self::EMOJI,
            'body' => 'مرحله <b>اول</b>',
            'links' => [['label' => 'Google Play', 'url' => 'https://play.google.com/store/apps/details?id=fast']],
            'import_url' => 'fast://import/{link}',
            'featured' => true,
        ]);
    }

    public function testACopyIsADraftWithTheGuidesWordsAndMediaInOrder(): void
    {
        $photo = $this->uploaded($this->guide, 'screen.jpg', self::JPEG, ['caption' => 'صفحه <b>اول</b>']);
        $photo->forceFill(['telegram_file_id' => 'photo-id', 'telegram_bot' => self::BOT])->save();
        $link = $this->service(GuideMedia::class)->addLink($this->guide, ['url' => 'https://example.com/video', 'label' => 'ویدیو', 'caption' => 'ببینید']);
        $video = $this->uploaded($this->guide, 'how.mp4', self::MP4);
        $botOnly = TutorialMedia::query()->create(['guide_id' => $this->guide->id, 'kind' => MediaKind::Document, 'telegram_file_id' => 'apk-id', 'telegram_bot' => self::BOT, 'file_name' => 'fast.apk', 'mime' => 'application/octet-stream', 'size' => 1234, 'caption' => 'برنامه', 'sort' => 4]);
        // Neither on the host nor held by the shop's bot: one no file was ever kept for, one another bot sent.
        TutorialMedia::query()->create(['guide_id' => $this->guide->id, 'kind' => MediaKind::Photo, 'path' => null, 'sort' => 5]);
        TutorialMedia::query()->create(['guide_id' => $this->guide->id, 'kind' => MediaKind::Video, 'telegram_file_id' => 'old-id', 'telegram_bot' => '9999', 'sort' => 6]);
        $this->service(Tutorials::class)->createGuide(['platform_id' => $this->platform->id, 'title' => 'Other']);

        $response = $this->postJson("/api/admin/tutorials/guides/{$this->guide->id}/copy", ['platform_id' => $this->platform->id]);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $answer = $this->decode($response);
        $copy = $answer['guide'];

        self::assertSame(2, $answer['left_out']);
        self::assertSame(
            [$this->platform->id, '🚀 Fast (کپی)', self::EMOJI, 'مرحله <b>اول</b>', [['label' => 'Google Play', 'url' => 'https://play.google.com/store/apps/details?id=fast']], 'fast://import/{link}', false, false, 3],
            [$copy['platform_id'], $copy['title'], $copy['emoji_id'], $copy['body'], $copy['links'], $copy['import_url'], $copy['featured'], $copy['is_active'], $copy['sort']],
            'its words as they are; switched off, not featured, after the device\'s guides',
        );
        self::assertSame(['photo', 'link', 'video', 'document'], array_column($copy['media'], 'kind'), 'in order');
        self::assertSame([1, 2, 3, 4], array_column($copy['media'], 'sort'));
        self::assertSame(['صفحه <b>اول</b>', 'ببینید', null, 'برنامه'], array_column($copy['media'], 'caption'));
        self::assertSame([true, false, true, false], array_column($copy['media'], 'has_file'));
        self::assertSame([true, false, false, true], array_column($copy['media'], 'in_telegram'));

        $rows = TutorialMedia::query()->where('guide_id', $copy['id'])->orderBy('sort')->get()->all();
        $files = $this->service(TutorialFiles::class);
        foreach ([[$rows[0], $photo], [$rows[2], $video]] as [$copied, $source]) {
            self::assertNotSame($source->path, $copied->path, 'a file of its own');
            self::assertMatchesRegularExpression('~^1/[0-9a-f]{32}\.' . pathinfo((string) $source->path, PATHINFO_EXTENSION) . '$~', (string) $copied->path);
            self::assertSame(file_get_contents((string) $files->pathOf($source)), file_get_contents((string) $files->pathOf($copied)), 'byte for byte');
            self::assertSame([$source->file_name, $source->mime, $source->size], [$copied->file_name, $copied->mime, $copied->size]);
        }
        self::assertSame(['photo-id', self::BOT], [$rows[0]->telegram_file_id, $rows[0]->telegram_bot], 'the same shop\'s bot sends the copy by the same file id');
        self::assertNull($rows[2]->telegram_file_id);
        self::assertSame(['https://example.com/video', 'ویدیو'], [$rows[1]->url, $rows[1]->label]);
        self::assertSame([null, 'apk-id', self::BOT, 'fast.apk', 'application/octet-stream', 1234], [$rows[3]->path, $rows[3]->telegram_file_id, $rows[3]->telegram_bot, $rows[3]->file_name, $rows[3]->mime, $rows[3]->size], 'the bot\'s alone: by its file id');

        // The guide itself as it was, its files still there.
        self::assertSame([$photo->id, $link->id, $video->id, $botOnly->id], array_slice(TutorialMedia::query()->where('guide_id', $this->guide->id)->orderBy('sort')->pluck('id')->all(), 0, 4));
        self::assertNotNull($files->pathOf($photo->refresh()));
        self::assertTrue($this->guide->refresh()->is_active && $this->guide->featured);
    }

    public function testAnotherDeviceKeepsTheTitleAndAGivenTitleIsATitle(): void
    {
        $android = TutorialPlatform::query()->where('name', '🤖 اندروید')->firstOrFail();
        $path = "/api/admin/tutorials/guides/{$this->guide->id}/copy";

        self::assertSame('🚀 Fast', $this->decode($this->postJson($path, ['platform_id' => $android->id]))['guide']['title'], 'another device: its own title');
        self::assertSame('🚀 Fast (کپی)', $this->decode($this->postJson($path, ['platform_id' => $android->id, 'title' => '  ']))['guide']['title'], 'blank: the first free');
        $this->assertRefusedUnder('title', Tutorials::GUIDE_TAKEN, $this->postJson($path, ['platform_id' => $android->id, 'title' => '🚀 Fast']));
        $this->assertRefusedUnder('title', Validation::tooLong('عنوان آموزش', Tutorials::TITLE_MAX), $this->postJson($path, ['platform_id' => $android->id, 'title' => str_repeat('a', 65)]));

        $named = $this->decode($this->postJson($path, ['platform_id' => $android->id, 'title' => 'نسخه دوم']))['guide'];
        self::assertSame(['نسخه دوم', null], [$named['title'], $named['emoji_id']], 'no leading emoji: no premium one');

        // On its own device, with every copy's mark taken: a title to be given.
        for ($n = 1; $n <= 9; $n++) {
            TutorialGuide::query()->create(['platform_id' => $this->platform->id, 'title' => $n === 1 ? '🚀 Fast (کپی)' : '🚀 Fast (کپی ' . Persian::number($n) . ')', 'sort' => $n + 1]);
        }
        $this->assertRefusedUnder('title', GuideCopier::NO_FREE_TITLE, $this->postJson($path, ['platform_id' => $this->platform->id]));

        $this->assertRefusedUnder('platform_id', Tutorials::NO_PLATFORM, $this->postJson($path, ['platform_id' => 999999]));
        $theirs = CurrentBot::run($this->agentBot(), static fn(): TutorialPlatform => TutorialPlatform::query()->create(['name' => '🤖 اندروید', 'kind' => 'android']));
        $this->assertRefusedUnder('platform_id', Tutorials::NO_PLATFORM, $this->postJson($path, ['platform_id' => $theirs->id]), message: 'another shop\'s device');
        self::assertSame(0, CurrentBot::run(Bot::query()->findOrFail($theirs->bot_id), static fn(): int => TutorialGuide::query()->count()));
    }

    public function testAFullDeviceTakesNoCopy(): void
    {
        $this->uploaded($this->guide, 'screen.jpg', self::JPEG);
        $full = $this->service(Tutorials::class)->createPlatform(['name' => '📺 تلویزیون', 'kind' => 'tv']);
        for ($n = 1; $n <= Limits::GUIDES; $n++) {
            TutorialGuide::query()->create(['platform_id' => $full->id, 'title' => "Guide {$n}", 'sort' => $n]);
        }
        $files = $this->keptFiles();

        $this->assertRefusedUnder('status', Tutorials::guidesFull(), $this->postJson("/api/admin/tutorials/guides/{$this->guide->id}/copy", ['platform_id' => $full->id]));
        self::assertSame(Limits::GUIDES, TutorialGuide::query()->where('platform_id', $full->id)->count());
        self::assertSame($files, $this->keptFiles());
    }

    /** A title taken by another editor while the files were copied: refused as the form refuses it, every copied file gone. */
    public function testARacedTitleCreatesNothingAndLetsTheCopiedFilesGo(): void
    {
        $this->uploaded($this->guide, 'screen.jpg', self::JPEG);
        $this->uploaded($this->guide, 'how.mp4', self::MP4);
        $files = $this->keptFiles();
        $media = TutorialMedia::query()->count();

        $errors = $this->refusedWith(fn() => $this->whileListening('eloquent.creating: ' . TutorialGuide::class, function (TutorialGuide $copy) use ($files): void {
            self::assertCount(count($files) + 2, $this->keptFiles(), 'its files copied first');
            TutorialGuide::query()->insert(['bot_id' => 1, 'platform_id' => $copy->platform_id, 'title' => $copy->title, 'sort' => 99]);
        }, fn() => $this->service(GuideCopier::class)->copy($this->guide, ['platform_id' => $this->platform->id])));

        self::assertSame(['title' => [Tutorials::GUIDE_TAKEN]], $errors);
        self::assertSame($files, $this->keptFiles(), 'no file left behind');
        self::assertSame($media, TutorialMedia::query()->count());
        self::assertSame(['🚀 Fast'], TutorialGuide::query()->where('platform_id', $this->platform->id)->pluck('title')->all());
    }

    public function testAnAgentsShopPastItsQuotaCopiesNothing(): void
    {
        $bot = $this->agentBot();
        $guide = CurrentBot::run($bot, function (): TutorialGuide {
            $platform = TutorialPlatform::query()->create(['name' => '🤖 اندروید', 'kind' => 'android']);
            $guide = TutorialGuide::query()->create(['platform_id' => $platform->id, 'title' => 'v2rayNG']);
            $photo = $this->uploaded($guide, 'a.jpg', self::JPEG);
            // Its other files take all but 10 bytes of it (as its row says; a file is there).
            TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'path' => $this->standIn('mp4'), 'size' => Limits::AGENT_QUOTA - 10 - (int) $photo->size, 'sort' => 2]);

            return $guide;
        });
        $files = $this->keptFiles();
        $this->loginAsAgent($bot);

        $this->assertRefusedUnder('file', TutorialFiles::overQuotaMessage(), $this->postJson("/api/agent/tutorials/guides/{$guide->id}/copy", ['platform_id' => $guide->platform_id]));
        self::assertSame(1, CurrentBot::run($bot, static fn(): int => TutorialGuide::query()->count()), 'nothing created');
        self::assertSame($files, $this->keptFiles(), 'no file left behind');
    }

    /** The title picked once the device is held: two copies at once (two panels, a double tap) each take a free one. */
    public function testTwoCopiesAtOnceEachTakeAFreeTitle(): void
    {
        $copy = fn(): string => $this->service(GuideCopier::class)->copy($this->guide, ['platform_id' => $this->platform->id])['guide']->title;
        $other = '';

        $first = $this->whileTheShopIsHeld(static function () use ($copy, &$other): void {
            $other = $copy();
        }, $copy);

        self::assertSame(['🚀 Fast (کپی)', '🚀 Fast (کپی ۲)'], [$other, $first], 'the one that landed first took the first free mark');
        self::assertSame(3, TutorialGuide::query()->where('platform_id', $this->platform->id)->count());
    }

    /** The last free mark taken while the files were copied: a title to be given, every copied file gone. */
    public function testTheLastFreeTitleTakenMeanwhileLeavesNoFileBehind(): void
    {
        $this->uploaded($this->guide, 'screen.jpg', self::JPEG);
        for ($n = 1; $n <= 8; $n++) {
            TutorialGuide::query()->create(['platform_id' => $this->platform->id, 'title' => $n === 1 ? '🚀 Fast (کپی)' : '🚀 Fast (کپی ' . Persian::number($n) . ')', 'sort' => $n + 1]);
        }
        $files = $this->keptFiles();

        $errors = $this->refusedWith(fn() => $this->whileTheShopIsHeld(
            fn() => TutorialGuide::query()->create(['platform_id' => $this->platform->id, 'title' => '🚀 Fast (کپی ۹)', 'sort' => 50]),
            fn() => $this->service(GuideCopier::class)->copy($this->guide, ['platform_id' => $this->platform->id]),
        ));

        self::assertSame(['title' => [GuideCopier::NO_FREE_TITLE]], $errors);
        self::assertSame($files, $this->keptFiles(), 'no file left behind');
    }

    /** Another file of the agent's shop placed while these were copied: counted again with the shop's row held, refused. */
    public function testAnAgentsQuotaIsCountedAgainWithTheShopsRowHeld(): void
    {
        $bot = $this->agentBot();
        [$guide, $other, $meanwhile] = CurrentBot::run($bot, function (): array {
            $platform = TutorialPlatform::query()->create(['name' => '🤖 اندروید', 'kind' => 'android']);
            $guide = TutorialGuide::query()->create(['platform_id' => $platform->id, 'title' => 'v2rayNG']);
            $photo = $this->uploaded($guide, 'a.jpg', self::JPEG);
            // Another guide's files leave room for the copy of its picture and 5 bytes more, as the copy first counts it.
            $other = TutorialGuide::query()->create(['platform_id' => $platform->id, 'title' => 'Happ']);
            TutorialMedia::query()->create(['guide_id' => $other->id, 'kind' => MediaKind::Video, 'path' => $this->standIn('mp4'), 'size' => Limits::AGENT_QUOTA - 2 * (int) $photo->size - 5, 'sort' => 1]);

            return [$guide, $other, $this->standIn('zip')];
        });
        $files = $this->keptFiles();

        $errors = CurrentBot::run($bot, fn(): array => $this->refusedWith(fn() => $this->whileTheShopIsHeld(
            static fn() => TutorialMedia::query()->create(['guide_id' => $other->id, 'kind' => MediaKind::Document, 'path' => $meanwhile, 'size' => 10, 'sort' => 2]),
            fn() => $this->service(GuideCopier::class)->copy($guide, ['platform_id' => $guide->platform_id]),
        )));

        self::assertSame(['file' => [TutorialFiles::overQuotaMessage()]], $errors);
        self::assertSame(2, CurrentBot::run($bot, static fn(): int => TutorialGuide::query()->count()), 'nothing created');
        self::assertSame($files, $this->keptFiles(), 'no file left behind');
    }

    /**
     * A file deleted between the look and its copy (replaced in another panel): the shop's bot sends the copy by its file
     * id when it holds it, else it is left out — never an error. A file that is there but cannot be read still is one.
     */
    public function testAFileGoneAsItIsCopiedIsTheBotsByItsFileIdElseLeftOut(): void
    {
        VanishingFiles::mount();
        try {
            $folder = VanishingFiles::SCHEME . '://tutorials';
            $files = new TutorialFiles($folder, $this->service(BotApi::class), $this->service(LoggerInterface::class));
            $held = TutorialMedia::query()->create(['guide_id' => $this->guide->id, 'kind' => MediaKind::Video, 'path' => '1/' . str_repeat('a', 32) . '.mp4', 'file_name' => 'how.mp4', 'mime' => 'video/mp4', 'size' => 36, 'telegram_file_id' => 'video-id', 'telegram_bot' => self::BOT, 'caption' => 'ببینید', 'sort' => 1]);
            $alone = TutorialMedia::query()->create(['guide_id' => $this->guide->id, 'kind' => MediaKind::Document, 'path' => '1/' . str_repeat('b', 32) . '.zip', 'size' => 10, 'sort' => 2]);
            $gone = (new TutorialMedia())->forceFill(['bot_id' => 1, 'kind' => MediaKind::Document, 'path' => '1/' . str_repeat('c', 32) . '.zip']);
            $unreadable = (new TutorialMedia())->forceFill(['bot_id' => 1, 'kind' => MediaKind::Document, 'path' => '1/' . str_repeat('d', 32) . '.zip']);
            foreach ([$held, $alone, $gone] as $item) {
                VanishingFiles::put("{$folder}/{$item->path}", 10);
            }
            VanishingFiles::put("{$folder}/{$unreadable->path}", 10, vanishes: false);

            self::assertNull($files->duplicate($gone), 'gone as it was opened: nothing to copy');
            try {
                $files->duplicate($unreadable);
                self::fail('A file that cannot be read was copied');
            } catch (\RuntimeException) {
            }
            $copier = new GuideCopier($this->app()->container()->make(Tutorials::class, ['files' => $files]), $files);
            $copied = $copier->copy($this->guide, ['platform_id' => $this->platform->id]);

            self::assertSame(1, $copied['left_out'], 'the one no bot holds');
            self::assertSame([[MediaKind::Video, null, 'video-id', self::BOT, 'how.mp4', 'video/mp4', 36, 'ببینید', 1]], $copied['guide']->media->map(static fn(TutorialMedia $item): array => [
                $item->kind, $item->path, $item->telegram_file_id, $item->telegram_bot, $item->file_name, $item->mime, $item->size, $item->caption, $item->sort,
            ])->all(), 'the bot\'s, by its file id');
        } finally {
            VanishingFiles::unmount();
        }
    }

    public function testAnItemWhoseCheckFailsIsLeftOut(): void
    {
        $photo = $this->uploaded($this->guide, 'screen.jpg', self::JPEG);
        TutorialMedia::query()->create(['guide_id' => $this->guide->id, 'kind' => MediaKind::Video, 'telegram_file_id' => 'video-id', 'telegram_bot' => self::BOT, 'sort' => 2]);
        // A row restored from a newer version, of a kind this one does not know.
        $odd = TutorialMedia::query()->create(['guide_id' => $this->guide->id, 'kind' => MediaKind::Link, 'url' => 'https://example.com', 'sort' => 3]);
        TutorialMedia::query()->whereKey($odd->id)->update(['kind' => 'hologram']);
        $broken = new BotApi(new Client(), static fn(): string => throw new \RuntimeException('The token cannot be read.'), 'https://api.telegram.org', new NullSleeper());
        $this->swap(Tutorials::class, $this->app()->container()->make(Tutorials::class, ['api' => $broken]), GuideCopier::class, TutorialsController::class);
        $logs = $this->logs();

        $copied = $this->service(GuideCopier::class)->copy($this->guide, ['platform_id' => $this->platform->id]);

        self::assertSame(2, $copied['left_out']);
        self::assertSame([MediaKind::Photo], $copied['guide']->media->pluck('kind')->all());
        self::assertSame($photo->size, $copied['guide']->media[0]->size);
        self::assertTrue($logs->hasWarningThatContains('could not be checked: The token cannot be read.'));
    }

    /**
     * Upload a file to the guide.
     *
     * @param array<string, string> $input
     */
    private function uploaded(TutorialGuide $guide, string $name, string $bytes, array $input = []): TutorialMedia
    {
        return $this->service(GuideMedia::class)->upload($guide, $this->sent($name, $bytes), $input);
    }
}

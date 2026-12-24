<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Telegram\Admin\AdminSeat;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\Door\ApiRefusal;
use App\Modules\Telegram\Admin\Door\PanelBridge;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Enums\PlatformKind;
use App\Modules\Tutorials\Exceptions\DiskFullException;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\MainShopTutorials;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Modules\Tutorials\Support\Limits;
use Illuminate\Database\Events\QueryExecuted;
use Psr\Log\LoggerInterface;
use Tests\HttpTestCase;

/**
 * «کپی از فروشگاه اصلی»: the main shop's devices and guides customers see added to an agent's shop as the defaults are
 * added back — what it lacks by name and title, after its own, nothing it has changed, never past the limits, once —,
 * links copied, files copied into the agent's sub-folder within its quota (measured once a guide, counted with the files
 * copied before), the main bot's Telegram file ids left behind; a row of a kind this version does not know never stops
 * it. In an agent's shop alone — the agent's and the owner's, in the panels and at the bot's door —, the main shop refused.
 */
final class MainShopCopyTest extends HttpTestCase
{
    use TutorialFolder;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00jpeg-bytes";
    private const MP4 = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00mp4-bytes-0123456789";
    private const GIF = 'GIF89a';

    private const NOTHING = ['added' => ['platforms' => 0, 'guides' => 0, 'media' => 0], 'left_out' => ['bot_only' => 0, 'no_room' => 0]];

    public function testTheMainShopIsRefused(): void
    {
        try {
            $this->service(MainShopTutorials::class)->copyInto();
            self::fail('The main shop copied into itself');
        } catch (ValidationException $e) {
            self::assertSame(['status' => [MainShopTutorials::IN_MAIN]], $e->errors());
        }
    }

    public function testWhatTheAgentsShopLacksIsAddedAfterItsOwnAndWhatItHasStaysAsItIs(): void
    {
        $android = TutorialPlatform::query()->where('name', '🤖 اندروید')->firstOrFail();
        $android->forceFill(['emoji_id' => '5368324170671202286', 'note' => 'یادداشت <b>اصلی</b>'])->save();
        $android->guides()->where('title', 'Happ')->update(['emoji_id' => '5368324170671202287', 'body' => 'مراحل اصلی']);
        $bot = $this->agentBot();
        [$ownDevice, $ownGuide] = CurrentBot::run($bot, static function (): array {
            TutorialPlatform::query()->create(['name' => 'مال من', 'kind' => PlatformKind::Other, 'sort' => 1]);
            $device = TutorialPlatform::query()->create(['name' => '🤖 اندروید', 'kind' => PlatformKind::Other, 'note' => 'یادداشت خودم', 'is_active' => false, 'sort' => 2]);
            $guide = TutorialGuide::query()->create(['platform_id' => $device->id, 'title' => 'v2rayNG', 'body' => 'متن خودم', 'featured' => false, 'is_active' => false, 'sort' => 7]);

            return [$device->only(['name', 'emoji_id', 'kind', 'note', 'is_active', 'sort']), $guide->only(['title', 'emoji_id', 'body', 'links', 'import_url', 'featured', 'is_active', 'sort'])];
        });

        self::assertSame(['added' => ['platforms' => 3, 'guides' => 11, 'media' => 0], 'left_out' => ['bot_only' => 0, 'no_room' => 0]], $this->copy($bot));

        CurrentBot::run($bot, function () use ($ownDevice, $ownGuide): void {
            self::assertSame(['مال من', '🤖 اندروید', '🍏 آیفون و آیپد', '💻 ویندوز', '🍎 مک'], TutorialPlatform::query()->oldest('sort')->oldest('id')->pluck('name')->all(), 'the missing ones after the shop\'s own, in the main shop\'s order');
            $device = TutorialPlatform::query()->where('name', '🤖 اندروید')->firstOrFail();
            self::assertSame($ownDevice, $device->only(['name', 'emoji_id', 'kind', 'note', 'is_active', 'sort']), 'its own device as it was');
            self::assertSame(['v2rayNG', 'Happ', 'Hiddify'], $device->guides()->pluck('title')->all(), 'the guides it lacked after its own');
            $guides = $device->guides()->get()->keyBy('title');
            self::assertSame($ownGuide, $guides['v2rayNG']->only(['title', 'emoji_id', 'body', 'links', 'import_url', 'featured', 'is_active', 'sort']), 'its own guide as it was');
            self::assertSame(['5368324170671202287', 'مراحل اصلی', true, false], [$guides['Happ']->emoji_id, $guides['Happ']->body, $guides['Happ']->is_active, $guides['Happ']->featured]);

            $ios = TutorialPlatform::query()->where('name', '🍏 آیفون و آیپد')->firstOrFail();
            self::assertSame([PlatformKind::Ios, true], [$ios->kind, $ios->is_active]);
            $streisand = $ios->guides()->where('title', 'Streisand')->firstOrFail();
            self::assertSame([true, true, 'streisand://import/{link}#{name}'], [$streisand->featured, $streisand->is_active, $streisand->import_url], 'featured as the main shop\'s');
            self::assertSame([['label' => 'GitHub', 'url' => 'https://github.com/2dust/v2rayN/releases']], TutorialGuide::query()->where('title', 'v2rayN')->firstOrFail()->links, 'its install links');
        });
        self::assertSame(self::NOTHING, $this->copy($bot), 'run again, it adds nothing');
        self::assertSame(12, TutorialGuide::query()->count(), 'the main shop\'s own stay as they were');
    }

    public function testADevicesNoteAndPremiumEmojiComeWithIt(): void
    {
        TutorialPlatform::query()->where('name', '🍏 آیفون و آیپد')->update(['emoji_id' => '5368324170671202286', 'note' => 'یادداشت <b>اصلی</b>']);
        $bot = $this->agentBot();

        $this->copy($bot);

        self::assertSame(['5368324170671202286', 'یادداشت <b>اصلی</b>'], CurrentBot::run($bot, static fn(): array => array_values(TutorialPlatform::query()->where('name', '🍏 آیفون و آیپد')->firstOrFail()->only(['emoji_id', 'note']))));
    }

    public function testOnlyWhatTheMainShopShowsIsCopied(): void
    {
        TutorialPlatform::query()->where('name', '🍎 مک')->update(['is_active' => false]);
        TutorialGuide::query()->where('platform_id', TutorialPlatform::query()->where('name', '🤖 اندروید')->value('id'))->where('title', 'Happ')->update(['is_active' => false]);
        TutorialGuide::query()->where('platform_id', TutorialPlatform::query()->where('name', '💻 ویندوز')->value('id'))->update(['is_active' => false]);
        $bot = $this->agentBot();

        self::assertSame(['platforms' => 2, 'guides' => 5, 'media' => 0], $this->copy($bot)['added']);
        self::assertSame([
            ['🤖 اندروید', ['v2rayNG', 'Hiddify']],
            ['🍏 آیفون و آیپد', ['Streisand', 'Happ', 'Hiddify']],
        ], $this->tutorials($bot), 'a device or guide switched off in the main shop stays there, and so does a device with no guide switched on: customers see neither');
    }

    /** A row restored from a newer version, of a kind this one does not know, never stops the run. */
    public function testKindsThisVersionDoesNotKnowNeverStopTheRun(): void
    {
        $android = TutorialPlatform::query()->where('name', '🤖 اندروید')->firstOrFail();
        TutorialPlatform::query()->whereKey($android->id)->update(['kind' => 'hologram']);
        $media = $this->service(GuideMedia::class);
        $odd = $media->addLink($this->guide('v2rayNG'), ['url' => 'https://example.com/odd']);
        TutorialMedia::query()->whereKey($odd->id)->update(['kind' => 'hologram']);
        $media->addLink($this->guide('v2rayNG'), ['url' => 'https://example.com/video']);
        $bot = $this->agentBot();

        self::assertSame(['added' => ['platforms' => 4, 'guides' => 12, 'media' => 1], 'left_out' => ['bot_only' => 0, 'no_room' => 0]], $this->copy($bot), 'an item of a kind it does not know left out as one with no file is');
        CurrentBot::run($bot, function (): void {
            self::assertSame(PlatformKind::Other, TutorialPlatform::query()->where('name', '🤖 اندروید')->firstOrFail()->kind, 'a device of a kind it does not know: «سایر»');
            self::assertSame(['https://example.com/video'], TutorialMedia::query()->where('guide_id', $this->guide('v2rayNG')->id)->pluck('url')->all());
        });
    }

    /**
     * The agent's quota measured once for the run and once as each guide's files are put in place — never file by file —,
     * the guide's files copied before it counted with it: one that cannot fit with them is never copied.
     */
    public function testTheQuotaIsMeasuredOnceAGuideAndAFileThatCannotFitIsNeverCopied(): void
    {
        $guide = $this->guide('v2rayNG');
        $media = $this->service(GuideMedia::class);
        $media->upload($guide, $this->sent('screen.jpg', self::JPEG), []);
        $media->upload($guide, $this->sent('how.mp4', self::MP4), []);
        $media->upload($guide, $this->sent('loop.gif', self::GIF), []);
        $bot = $this->agentBot();
        // 40 bytes left: the picture fits, the video alone would (36) but not after it, the GIF does.
        $this->ownFiles($bot, Limits::AGENT_QUOTA - 40);
        $measured = 0;
        $waiting = null;

        $copied = $this->whileListening(QueryExecuted::class, static function (QueryExecuted $query) use (&$measured): void {
            $measured += (int) (preg_match('/^select "id", "bot_id", "path", "size" from "\w*tutorial_media"/', $query->sql) === 1);
        }, function () use ($bot, &$waiting): array {
            return $this->whileListening('eloquent.creating: ' . TutorialGuide::class, function (TutorialGuide $copy) use ($bot, &$waiting): void {
                if ($copy->title === 'v2rayNG') {
                    $waiting = count($this->waiting($bot));
                }
            }, fn(): array => $this->copy($bot));
        });

        self::assertSame(['added' => ['platforms' => 4, 'guides' => 12, 'media' => 2], 'left_out' => ['bot_only' => 0, 'no_room' => 1]], $copied);
        self::assertSame(2, $waiting, 'the video never copied');
        self::assertSame(2, $measured, 'once for the run, once with the guide\'s files');
        self::assertSame(['photo', 'animation'], CurrentBot::run($bot, fn(): array => TutorialMedia::query()->where('guide_id', $this->guide('v2rayNG')->id)->orderBy('sort')->pluck('kind')->map(static fn(MediaKind $kind): string => $kind->value)->all()));
    }

    /** Another file of the agent's placed while a guide's files were copied: counted with its rows, the one that no longer fits let go of. */
    public function testAFileThatNoLongerFitsOnceTheGuideIsWrittenIsLetGo(): void
    {
        $media = $this->service(GuideMedia::class);
        $media->upload($this->guide('v2rayNG'), $this->sent('how.mp4', self::MP4), []);
        $media->addLink($this->guide('v2rayNG'), ['url' => 'https://example.com/video']);
        $bot = $this->agentBot();
        $own = $this->ownFiles($bot, Limits::AGENT_QUOTA - 40);
        $meanwhile = CurrentBot::run($bot, fn(): string => $this->standIn('zip'));

        $copied = $this->whileItsFilesWait($bot, static fn() => TutorialMedia::query()->create(['guide_id' => $own, 'kind' => MediaKind::Document, 'path' => $meanwhile, 'size' => 10, 'sort' => 2]), fn(): array => $this->copy($bot));

        self::assertSame(['added' => ['platforms' => 4, 'guides' => 12, 'media' => 1], 'left_out' => ['bot_only' => 0, 'no_room' => 1]], $copied, 'the video does not fit the 30 bytes left now');
        self::assertSame(['link'], CurrentBot::run($bot, fn(): array => TutorialMedia::query()->where('guide_id', $this->guide('v2rayNG')->id)->pluck('kind')->map(static fn(MediaKind $kind): string => $kind->value)->all()));
        self::assertCount(2, $this->filesOf($bot), 'its own two files: the copy let go of');
        self::assertSame(Limits::AGENT_QUOTA - 30, CurrentBot::run($bot, fn(): int => $this->service(TutorialFiles::class)->usage()));
    }

    /** The guide added to the agent's device by another editor while its files were copied: theirs stays, the copies go. */
    public function testAGuideAddedMeanwhileStaysAsItIsAndTheCopiedFilesGo(): void
    {
        $media = $this->service(GuideMedia::class);
        $media->upload($this->guide('v2rayNG'), $this->sent('how.mp4', self::MP4), []);
        $media->addLink($this->guide('v2rayNG'), ['url' => 'https://example.com/video']);
        $bot = $this->agentBot();

        $copied = $this->whileItsFilesWait($bot, static fn() => TutorialGuide::query()->create([
            'platform_id' => TutorialPlatform::query()->where('name', '🤖 اندروید')->value('id'), 'title' => 'v2rayNG', 'body' => 'متن خودشان', 'sort' => 99,
        ]), fn(): array => $this->copy($bot));

        self::assertSame(['added' => ['platforms' => 4, 'guides' => 11, 'media' => 0], 'left_out' => ['bot_only' => 0, 'no_room' => 0]], $copied, 'neither the guide nor its media counted');
        CurrentBot::run($bot, function (): void {
            $theirs = $this->guide('v2rayNG');
            self::assertSame(['متن خودشان', 0], [$theirs->body, TutorialMedia::query()->where('guide_id', $theirs->id)->count()]);
        });
        self::assertSame([], $this->filesOf($bot), 'nothing left behind');
    }

    public function testLinksAndFilesAreCopiedTheMainBotsFileIdsNever(): void
    {
        $guide = $this->guide('v2rayNG');
        $media = $this->service(GuideMedia::class);
        $photo = $media->upload($guide, $this->sent('screen.jpg', self::JPEG), ['caption' => 'صفحه <b>اول</b>']);
        // The main bot has sent it: its file id is that bot's.
        $photo->forceFill(['telegram_file_id' => 'main-photo-id', 'telegram_bot' => '111'])->save();
        $media->addLink($guide, ['url' => 'https://example.com/video', 'label' => 'ویدیو', 'caption' => 'لینک']);
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'file_name' => 'big.mp4', 'telegram_file_id' => 'main-video-id', 'telegram_bot' => '111', 'sort' => 3]);
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Photo, 'sort' => 4]);
        $video = $media->upload($guide, $this->sent('how.mp4', self::MP4), []);
        $bot = $this->agentBot();

        self::assertSame(['added' => ['platforms' => 4, 'guides' => 12, 'media' => 3], 'left_out' => ['bot_only' => 1, 'no_room' => 0]], $this->copy($bot), 'an item with no file anywhere is no item to copy');

        $copied = CurrentBot::run($bot, fn(): array => TutorialMedia::query()->where('guide_id', $this->guide('v2rayNG')->id)->orderBy('sort')->get()->all());
        self::assertSame([
            ['photo', 'screen.jpg', 'image/jpeg', strlen(self::JPEG), null, null, 'صفحه <b>اول</b>', null, null, 1],
            ['link', null, null, null, null, null, 'لینک', 'https://example.com/video', 'ویدیو', 2],
            ['video', 'how.mp4', 'video/mp4', strlen(self::MP4), null, null, null, null, null, 3],
        ], array_map(static fn(TutorialMedia $item): array => [
            $item->kind->value, $item->file_name, $item->mime, $item->size, $item->telegram_file_id, $item->telegram_bot, $item->caption, $item->url, $item->label, $item->sort,
        ], $copied));
        $files = $this->service(TutorialFiles::class);
        foreach ([[$copied[0], self::JPEG, 'jpg'], [$copied[2], self::MP4, 'mp4']] as [$item, $bytes, $extension]) {
            self::assertMatchesRegularExpression('~^' . $bot->id . '/[0-9a-f]{32}\.' . $extension . '$~', (string) $item->path, 'in the agent\'s own sub-folder');
            self::assertSame($bytes, file_get_contents((string) $files->pathOf($item)));
        }
        self::assertNotSame($photo->refresh()->path, $copied[0]->path);
        self::assertSame(self::JPEG, file_get_contents((string) $files->pathOf($photo)), 'the main shop\'s file stays');
        self::assertSame(self::MP4, file_get_contents((string) $files->pathOf($video)));
        self::assertSame(strlen(self::JPEG) + strlen(self::MP4), CurrentBot::run($bot, static fn(): int => $files->usage()));

        self::assertSame(self::NOTHING, $this->copy($bot), 'run again, it adds nothing');
        self::assertCount(2, $this->filesOf($bot), 'and copies no file again');
    }

    public function testFilesPastTheAgentsQuotaAreLeftOut(): void
    {
        $guide = $this->guide('v2rayNG');
        $media = $this->service(GuideMedia::class);
        $media->upload($guide, $this->sent('screen.jpg', self::JPEG), []);
        $media->upload($guide, $this->sent('loop.gif', self::GIF), []);
        $media->addLink($guide, ['url' => 'https://example.com/video']);
        $bot = $this->agentBot();
        // Its own files take all but 10 bytes of its quota.
        $this->ownFiles($bot, Limits::AGENT_QUOTA - 10);

        self::assertSame(['added' => ['platforms' => 4, 'guides' => 12, 'media' => 2], 'left_out' => ['bot_only' => 0, 'no_room' => 1]], $this->copy($bot), 'the picture does not fit, the GIF does');
        self::assertSame(['animation', 'link'], CurrentBot::run($bot, fn(): array => TutorialMedia::query()->where('guide_id', $this->guide('v2rayNG')->id)->orderBy('sort')->pluck('kind')->map(static fn(MediaKind $kind): string => $kind->value)->all()));
        self::assertCount(2, $this->filesOf($bot), 'its own file and the GIF: nothing left behind');
    }

    public function testAThrowStopsAtItsGuideAndARunAgainAddsTheRest(): void
    {
        $media = $this->service(GuideMedia::class);
        $media->addLink($this->guide('v2rayNG'), ['url' => 'https://example.com/video']);
        $media->upload($this->guide('Happ'), $this->sent('screen.jpg', self::JPEG), []);
        $bot = $this->agentBot();
        // A disk that keeps more room than any has: the first file copied throws.
        $full = new MainShopTutorials(new TutorialFiles($this->tutorialsFolder(), $this->service(BotApi::class), $this->service(LoggerInterface::class), room: PHP_INT_MAX));

        try {
            CurrentBot::run($bot, static fn(): array => $full->copyInto());
            self::fail('A full disk took a file');
        } catch (DiskFullException) {
        }
        self::assertSame([['🤖 اندروید', ['v2rayNG']]], $this->tutorials($bot), 'what was added before stays');
        self::assertSame([], $this->filesOf($bot), 'nothing left behind');

        self::assertSame(['added' => ['platforms' => 3, 'guides' => 11, 'media' => 1], 'left_out' => ['bot_only' => 0, 'no_room' => 0]], $this->copy($bot));
        self::assertCount(1, $this->filesOf($bot));
    }

    public function testNothingIsAddedPastTheLimits(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, static function (): void {
            $android = TutorialPlatform::query()->create(['name' => '🤖 اندروید', 'kind' => PlatformKind::Android, 'sort' => 1]);
            foreach (range(1, Limits::GUIDES - 1) as $n) {
                TutorialGuide::query()->create(['platform_id' => $android->id, 'title' => "برنامه {$n}", 'sort' => $n]);
            }
            foreach (range(1, Limits::PLATFORMS - 3) as $n) {
                TutorialPlatform::query()->create(['name' => "دستگاه {$n}", 'kind' => PlatformKind::Other, 'sort' => 1 + $n]);
            }
        });

        self::assertSame(['platforms' => 2, 'guides' => 1 + 3 + 3, 'media' => 0], $this->copy($bot)['added'], 'one guide on a device of 29, two devices in a shop of 18');
        CurrentBot::run($bot, static function (): void {
            self::assertSame(Limits::PLATFORMS, TutorialPlatform::query()->count());
            self::assertFalse(TutorialPlatform::query()->where('name', '🍎 مک')->exists());
            $android = TutorialPlatform::query()->where('name', '🤖 اندروید')->firstOrFail();
            self::assertSame(Limits::GUIDES, $android->guides()->count());
            self::assertSame('v2rayNG', $android->guides()->get()->last()?->title);
        });
        self::assertSame(self::NOTHING, $this->copy($bot));
    }

    public function testTheAgentAndTheOwnerCopyInAnAgentsShopAndTheMainShopIsRefused(): void
    {
        $bot = $this->agentBot();
        $counted = ['added' => ['platforms' => 4, 'guides' => 12, 'media' => 0], 'left_out' => ['bot_only' => 0, 'no_room' => 0]];
        $this->loginAsAdmin();

        $this->assertRefusedUnder('status', MainShopTutorials::IN_MAIN, $this->postJson('/api/admin/tutorials/copy-main'));
        $this->openShop($bot);
        $copied = $this->postJson('/api/admin/tutorials/copy-main');
        self::assertSame([200, $counted], [$copied->getStatusCode(), $this->decode($copied)], 'the owner\'s panel on the agent\'s shop');
        self::assertSame(12, CurrentBot::run($bot, static fn(): int => TutorialGuide::query()->count()));

        $this->emptied($bot);
        $this->loginAsAgent($bot);
        $copied = $this->postJson('/api/agent/tutorials/copy-main');
        self::assertSame([200, $counted], [$copied->getStatusCode(), $this->decode($copied)], 'the agent\'s own panel');
        self::assertSame(12, CurrentBot::run($bot, static fn(): int => TutorialGuide::query()->count()));

        // The bot's door (BotAdminDoor): the owner's seat in the main shop refused as the panel refuses it; the agent's seat
        // in its own bot copies.
        $owner = $this->service(AdminSeats::class)->of($this->admin(['telegram_id' => 5151]));
        self::assertNotNull($owner);
        $refused = self::refusal(fn() => $this->service(PanelBridge::class)->for($owner)->post('/tutorials/copy-main'));
        self::assertSame([422, ['status' => [MainShopTutorials::IN_MAIN]]], [$refused->status, $refused->errors]);
        $this->emptied($bot);
        $seat = CurrentBot::run($bot, fn(): ?AdminSeat => $this->service(AdminSeats::class)->of($this->customer(['telegram_id' => self::AGENT_TELEGRAM_ID])));
        self::assertNotNull($seat);
        self::assertSame($counted, $this->service(PanelBridge::class)->for($seat)->post('/tutorials/copy-main'), 'the agent\'s door');
        self::assertSame(12, CurrentBot::run($bot, static fn(): int => TutorialGuide::query()->count()));
    }

    /** @return array{added: array{platforms: int, guides: int, media: int}, left_out: array{bot_only: int, no_room: int}} */
    private function copy(Bot $bot): array
    {
        return CurrentBot::run($bot, fn(): array => $this->service(MainShopTutorials::class)->copyInto());
    }

    /** The shop's devices and guides gone (none with media), so the next copy has all of them to add again. */
    private function emptied(Bot $bot): void
    {
        CurrentBot::run($bot, static function (): void {
            TutorialGuide::query()->delete();
            TutorialPlatform::query()->delete();
        });
    }

    /**
     * The shop's devices in order, each with its guides' titles in order.
     *
     * @return list<array{string, list<string>}>
     */
    private function tutorials(Bot $bot): array
    {
        return CurrentBot::run($bot, static fn(): array => TutorialPlatform::query()->with('guides')->oldest('sort')->oldest('id')->get()
            ->map(static fn(TutorialPlatform $platform): array => [$platform->name, $platform->guides->pluck('title')->all()])->all());
    }

    /** The current shop's guide of that title on its «🤖 اندروید». */
    private function guide(string $title): TutorialGuide
    {
        return TutorialGuide::query()->where('platform_id', TutorialPlatform::query()->where('name', '🤖 اندروید')->value('id'))->where('title', $title)->firstOrFail();
    }

    /** @return list<string> Every file in the shop's sub-folder, its temporary ones too. */
    private function filesOf(Bot $bot): array
    {
        $directory = $this->tutorialsFolder() . '/' . $bot->id;

        return array_values(array_filter(is_dir($directory) ? scandir($directory) ?: [] : [], static fn(string $name): bool => is_file($directory . '/' . $name)));
    }

    /** @return list<string> The shop's files copied and waiting for their rows (TutorialFiles' temporary names). */
    private function waiting(Bot $bot): array
    {
        return array_values(array_filter($this->filesOf($bot), static fn(string $name): bool => str_ends_with($name, '.part')));
    }

    /** The agent's own device and guide with a file of `$bytes` (as its row says; a file is there): the guide's id. */
    private function ownFiles(Bot $bot, int $bytes): int
    {
        return CurrentBot::run($bot, function () use ($bytes): int {
            $device = TutorialPlatform::query()->create(['name' => 'مال من', 'kind' => PlatformKind::Other]);
            $own = TutorialGuide::query()->create(['platform_id' => $device->id, 'title' => 'برنامه']);
            TutorialMedia::query()->create(['guide_id' => $own->id, 'kind' => MediaKind::Video, 'path' => $this->standIn('mp4'), 'size' => $bytes]);

            return $own->id;
        });
    }

    /**
     * whileTheShopIsHeld(), as a guide's rows are written in `$bot`'s shop: its files copied and waiting.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function whileItsFilesWait(Bot $bot, \Closure $write, \Closure $work): mixed
    {
        return $this->whileTheShopIsHeld($write, $work, fn(): bool => $this->waiting($bot) !== []);
    }

    private static function refusal(\Closure $call): ApiRefusal
    {
        try {
            $call();
        } catch (ApiRefusal $refusal) {
            return $refusal;
        }

        self::fail('the API answered');
    }
}

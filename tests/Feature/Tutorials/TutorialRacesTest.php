<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Tutorials\Enums\BotOnly;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\DefaultTutorials;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Modules\Tutorials\Services\Tutorials;
use App\Modules\Tutorials\Support\Limits;
use GuzzleHttp\Psr7\Response;
use Tests\DatabaseTestCase;

/**
 * Two «آموزش» writes at once — two panels, a panel and the bot, an album's pictures coming as webhooks of their own —
 * count one after the other: each holds the shop's row, then its parent's (Support\RowLocks), and counts again there.
 * SQLite writes one transaction at a time and has no row locks, so here the other write lands just as this one takes
 * its locks (the moment a real one would have committed before it): what it added is counted, the limit or the quota
 * holds, and the file written for the refused one leaves nothing behind. (On the one connection a test has, the other
 * write is undone with a refused one's transaction: the refusal and the files are what is checked then.)
 */
final class TutorialRacesTest extends DatabaseTestCase
{
    use TutorialFolder;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00sixty-bytes-of-a-picture-more-or-less-..........";

    /** @var list<string> The other items' files the tests put in the folder (stored()) */
    private array $standIns = [];

    public function testAnUploadPastTheQuotaOnceTheOtherWriteLandedIsRefusedAndLeavesNoFile(): void
    {
        $bot = $this->agentBot();
        CurrentBot::run($bot, function (): void {
            $this->service(DefaultTutorials::class)->seed();
            $guide = $this->guide();
            // Room left for this picture — as the upload first counts it.
            TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Document, 'path' => $this->stored(), 'size' => Limits::AGENT_QUOTA - strlen(self::JPEG) - 5, 'sort' => 1]);

            try {
                $this->whileTheShopIsHeld(
                    fn() => TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Document, 'path' => $this->stored(), 'size' => 10, 'sort' => 2]),
                    fn() => $this->service(GuideMedia::class)->upload($guide, $this->sent('a.jpg', self::JPEG), []),
                );
                self::fail('The quota was passed');
            } catch (ValidationException $e) {
                self::assertSame([TutorialFiles::overQuotaMessage()], $e->errors()['file']);
            }
        });
        self::assertSame([], $this->filesOf($bot), 'neither the file nor its temporary one');
    }

    public function testAFileSentToTheBotPastTheQuotaOnceTheOtherWriteLandedStaysTelegramsAlone(): void
    {
        $bot = $this->agentBot();
        $telegram = $this->telegram();
        $telegram->on('getFile', static fn(): array => ['file_path' => 'photos/file_1.jpg', 'file_size' => strlen(self::JPEG)]);
        $telegram->on('file_1.jpg', static fn(): Response => new Response(200, [], self::JPEG));
        $media = CurrentBot::run($bot, function () use (&$why): TutorialMedia {
            $this->service(DefaultTutorials::class)->seed();
            $guide = $this->guide();
            TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Document, 'path' => $this->stored(), 'size' => Limits::AGENT_QUOTA - strlen(self::JPEG) - 5, 'sort' => 1]);

            return $this->whileTheShopIsHeld(
                fn() => TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Document, 'path' => $this->stored(), 'size' => 10, 'sort' => 2]),
                function () use ($guide, &$why): TutorialMedia {
                    return $this->service(GuideMedia::class)->keepFromTelegram($guide, MediaKind::Photo, 'AgAD-1', size: strlen(self::JPEG), botOnly: $why);
                },
            );
        });

        self::assertSame([null, 'AgAD-1', BotOnly::QuotaFull], [$media->path, $media->telegram_file_id, $why], 'kept by its file id: the bot still sends it');
        self::assertSame([], $this->filesOf($bot), 'its download let go of');
    }

    public function testAnItemPastTheGuidesMostOnceTheOtherWriteLandedIsRefusedAndLeavesNoFile(): void
    {
        $guide = $this->guide();
        foreach (range(1, Limits::MEDIA - 1) as $n) {
            $this->service(GuideMedia::class)->addLink($guide, ['url' => "https://example.com/{$n}"]);
        }
        try {
            $this->whileTheShopIsHeld(
                static fn() => TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Link, 'url' => 'https://example.com/meanwhile', 'sort' => 50]),
                fn() => $this->service(GuideMedia::class)->upload($guide, $this->sent('a.jpg', self::JPEG), []),
            );
            self::fail('An eleventh item was kept');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('status', $e->errors());
        }
        self::assertSame([], $this->filesOf(Bot::query()->findOrFail(Bot::MAIN)));
    }

    public function testADevicePastTheShopsMostOnceTheOtherWriteLandedIsRefused(): void
    {
        foreach (range(TutorialPlatform::query()->count() + 1, Limits::PLATFORMS - 1) as $n) {
            TutorialPlatform::query()->create(['name' => "📦 دستگاه {$n}", 'kind' => 'other', 'sort' => $n]);
        }
        try {
            $this->whileTheShopIsHeld(
                static fn() => TutorialPlatform::query()->create(['name' => '📦 همزمان', 'kind' => 'other', 'sort' => 99]),
                fn() => $this->service(Tutorials::class)->createPlatform(['name' => '📺 تلویزیون', 'kind' => 'tv']),
            );
            self::fail('A twenty-first device was made');
        } catch (ValidationException $e) {
            self::assertSame([Tutorials::platformsFull()], $e->errors()['status']);
        }
    }

    /**
     * A guide — or its device — deleted while an item is added to it: the delete holds the shop's row and its own, then
     * reads its files, so the item that landed first is read and its file goes too; nothing is left on the disk with no
     * row. (A real one landing after would be refused: its guide gone.)
     */
    public function testAnItemAddedWhileItsGuideOrDeviceIsDeletedLeavesNoFileBehind(): void
    {
        $add = fn(TutorialGuide $guide) => fn() => $this->service(GuideMedia::class)->upload($guide, $this->sent('late.jpg', self::JPEG), []);
        $guide = $this->guide();
        $this->service(GuideMedia::class)->upload($guide, $this->sent('a.jpg', self::JPEG), []);

        $this->whileTheShopIsHeld($add($guide), fn() => $this->service(Tutorials::class)->deleteGuide($guide));
        self::assertSame(0, TutorialMedia::query()->where('guide_id', $guide->id)->count());
        self::assertSame([], $this->filesOf(Bot::query()->findOrFail(CurrentBot::id())), 'the late item\'s file went with it');

        $other = TutorialGuide::query()->where('title', 'v2rayNG')->orderBy('id')->firstOrFail();
        $platform = TutorialPlatform::query()->findOrFail($other->platform_id);
        $this->whileTheShopIsHeld($add($other), fn() => $this->service(Tutorials::class)->deletePlatform($platform));
        self::assertSame(0, TutorialMedia::query()->where('guide_id', $other->id)->count());
        self::assertSame([], $this->filesOf(Bot::query()->findOrFail(CurrentBot::id())));
    }

    private function guide(): TutorialGuide
    {
        return TutorialGuide::query()->where('title', 'Happ')->orderBy('id')->firstOrFail();
    }

    /** Another item's file (standIn()), left out of filesOf(). */
    private function stored(): string
    {
        $path = $this->standIn('zip');
        $this->standIns[] = basename($path);

        return $path;
    }

    /**
     * Every file of the shop's sub-folder of the tutorials' folder, its temporary ones too — the other items' (stored())
     * aside.
     *
     * @return list<string>
     */
    private function filesOf(Bot $bot): array
    {
        $folder = $this->tutorialsFolder() . '/' . $bot->id;

        return is_dir($folder) ? array_values(array_diff(scandir($folder) ?: [], ['.', '..'], $this->standIns)) : [];
    }
}

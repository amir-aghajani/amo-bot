<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Modules\Store\Models\Website;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\PublishedTutorials;
use GuzzleHttp\Client;
use Monolog\LogRecord;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\Fakes\NullSleeper;
use Tests\HttpTestCase;
use Tests\Support\FakeTelegram;

/**
 * «آموزش» on the website and in the mini app (the Store API) stands whatever one item does: an item whose checks throw —
 * here a row restored from a newer version, of a kind this one does not know — is left out as an unavailable one is,
 * logged with its id, and every other device, guide and item is there as before. A device of such a kind is «سایر»; a
 * bot token that cannot be read leaves out only the files the bot alone holds; a file of such a kind is not served.
 */
final class PublishedIsolationTest extends HttpTestCase
{
    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00jpeg-bytes-of-a-screenshot";

    private Website $website;

    protected function setUp(): void
    {
        parent::setUp();

        $this->telegram();
        $this->website = $this->website();
    }

    public function testAnItemWhoseChecksThrowIsLeftOutAndTheRestStands(): void
    {
        $guide = TutorialGuide::query()->where('title', 'v2rayNG')->orderBy('id')->firstOrFail();
        $media = $this->service(GuideMedia::class);
        $photo = $media->upload($guide, new UploadedFile((new StreamFactory())->createStream(self::JPEG), 'screen.jpg', null, strlen(self::JPEG)), []);
        $odd = $media->addLink($guide, ['url' => 'https://example.com/odd']);
        $link = $media->addLink($guide, ['url' => 'https://www.aparat.com/v/abc']);
        $before = $this->decode($this->get($this->storeApi($this->website, '/tutorial')));

        TutorialMedia::query()->whereKey($odd->id)->update(['kind' => 'hologram']);
        $logs = $this->logs();
        $after = $this->get($this->storeApi($this->website, '/tutorial'));

        self::assertSame(200, $after->getStatusCode(), (string) $after->getBody());
        $expected = $before;
        foreach ($expected['platforms'] as $p => $platform) {
            foreach ($platform['guides'] as $g => $shown) {
                $expected['platforms'][$p]['guides'][$g]['media'] = array_values(array_filter($shown['media'], static fn(array $item): bool => $item['id'] !== $odd->id));
            }
        }
        self::assertSame($expected, $this->decode($after), 'that item alone left out');
        $v2rayNg = array_values(array_filter(array_merge(...array_column($expected['platforms'], 'guides')), static fn(array $shown): bool => $shown['id'] === $guide->id))[0];
        self::assertSame([$photo->id, $link->id], array_column($v2rayNg['media'], 'id'));

        $logged = array_values(array_filter($logs->getRecords(), static fn(LogRecord $record): bool => str_contains($record->message, 'could not be checked')));
        self::assertCount(1, $logged);
        self::assertSame(['Warning', $odd->id, \ValueError::class], [$logged[0]->level->name,$logged[0]->context['id'] ?? null, $logged[0]->context['exception'] ?? null]);
    }

    public function testADeviceOfAKindThisVersionDoesNotKnowIsOther(): void
    {
        $android = TutorialPlatform::query()->where('name', '🤖 اندروید')->firstOrFail();
        $before = $this->decode($this->get($this->storeApi($this->website, '/tutorial')));
        TutorialPlatform::query()->whereKey($android->id)->update(['kind' => 'hologram']);
        $logs = $this->logs();

        $after = $this->get($this->storeApi($this->website, '/tutorial'));

        self::assertSame(200, $after->getStatusCode(), (string) $after->getBody());
        $expected = $before;
        foreach ($expected['platforms'] as $p => $platform) {
            $expected['platforms'][$p]['kind'] = $platform['id'] === $android->id ? 'other' : $platform['kind'];
        }
        self::assertSame($expected, $this->decode($after), 'shown as «سایر», the rest as before');
        $logged = array_values(array_filter($logs->getRecords(), static fn(LogRecord $record): bool => str_contains($record->message, 'kind this version does not know')));
        self::assertSame([['Warning', $android->id]], array_map(static fn(LogRecord $record): array => [$record->level->name, $record->context['id'] ?? null], $logged), 'once for the row');
    }

    /** The shop's bot's token unreadable: the files only the bot holds left out, everything else there. */
    public function testABotTokenThatCannotBeReadLeavesOutOnlyTheBotsFiles(): void
    {
        $guide = TutorialGuide::query()->where('title', 'v2rayNG')->orderBy('id')->firstOrFail();
        $media = $this->service(GuideMedia::class);
        $photo = $media->upload($guide, new UploadedFile((new StreamFactory())->createStream(self::JPEG), 'screen.jpg', null, strlen(self::JPEG)), []);
        $botOnly = TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'telegram_file_id' => 'video-id', 'telegram_bot' => (string) FakeTelegram::BOT_ID, 'sort' => 2]);
        $link = $media->addLink($guide, ['url' => 'https://www.aparat.com/v/abc']);
        $broken = new BotApi(new Client(), static fn(): string => throw new \RuntimeException('The token cannot be read.'), 'https://api.telegram.org', new NullSleeper());
        $logs = $this->logs();

        $ids = fn(PublishedTutorials $published): array => array_column(array_values(array_filter(
            array_merge(...array_column($published->platforms(static fn(TutorialMedia $item): string => "/file/{$item->id}"), 'guides')),
            static fn(array $shown): bool => $shown['id'] === $guide->id,
        ))[0]['media'], 'id');

        self::assertSame([$photo->id, $botOnly->id, $link->id], $ids($this->service(PublishedTutorials::class)), 'the bot\'s file shown while its token reads');
        self::assertSame([$photo->id, $link->id], $ids($this->app()->container()->make(PublishedTutorials::class, ['api' => $broken])));
        self::assertTrue($logs->hasWarningThatContains('The token cannot be read.'));
    }

    public function testAFileOfAKindThisVersionDoesNotKnowIsNotServed(): void
    {
        $guide = TutorialGuide::query()->where('title', 'v2rayNG')->orderBy('id')->firstOrFail();
        $photo = $this->service(GuideMedia::class)->upload($guide, new UploadedFile((new StreamFactory())->createStream(self::JPEG), 'screen.jpg', null, strlen(self::JPEG)), []);
        self::assertSame(200, $this->get($this->storeApi($this->website, "/tutorial/media/{$photo->id}"))->getStatusCode());
        TutorialMedia::query()->whereKey($photo->id)->update(['kind' => 'hologram']);

        $served = $this->get($this->storeApi($this->website, "/tutorial/media/{$photo->id}"));
        self::assertSame([404, 'این فایل در دسترس نیست.'], [$served->getStatusCode(), $this->decode($served)['message'] ?? null], 'unavailable, as one not on the host is');
        $this->loginAsAdmin();
        self::assertSame(404, $this->get("/api/admin/tutorials/media/{$photo->id}/file")->getStatusCode(), 'nor in the panels\' preview');
    }
}

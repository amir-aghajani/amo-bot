<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Modules\Bots\CurrentBot;
use App\Modules\Store\Models\Website;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\TutorialFiles;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\HttpTestCase;
use Tests\Support\FakeTelegram;

/**
 * «آموزش» on the website and in the mini app (the Store API): the devices switched on with a guide switched on, those
 * guides and their media — a file by its address under the door, one only the bot holds said to be the bot's, one nobody
 * holds left out, a link as it is —; and a file served while customers see it, with byte ranges, its ETag and a public
 * cache, as `<img>` and `<video>` take it without a header.
 */
final class StoreTutorialsTest extends HttpTestCase
{
    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00jpeg-bytes-of-a-screenshot";

    private Website $website;

    protected function setUp(): void
    {
        parent::setUp();

        $this->telegram();
        $this->website = $this->website();
    }

    public function testCustomersSeeWhatIsSwitchedOnEachFileByItsAddress(): void
    {
        $this->platform('🍎 مک')->forceFill(['is_active' => false])->save();
        TutorialGuide::query()->where('platform_id', $this->platform('💻 ویندوز')->id)->update(['is_active' => false]);
        $this->guide('🤖 اندروید', 'Happ')->forceFill(['is_active' => false])->save();
        $this->platform('🤖 اندروید')->forceFill(['note' => 'برای <b>اندروید ۸</b> و بالاتر', 'emoji_id' => '42'])->save();

        $guide = $this->guide('🤖 اندروید', 'v2rayNG');
        $photo = $this->service(GuideMedia::class)->upload($guide, $this->file('screen.jpg', self::JPEG), ['caption' => 'صفحه اول']);
        $apk = $this->service(GuideMedia::class)->upload($guide, $this->file('v2rayNG.apk', "PK\x03\x04apk"), []);
        $inBot = TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'telegram_file_id' => 'BAAD-video', 'telegram_bot' => (string) FakeTelegram::BOT_ID, 'file_name' => 'big.mp4', 'mime' => 'video/mp4', 'size' => 80_000_000, 'sort' => 3]);
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'telegram_file_id' => 'stale', 'telegram_bot' => '999', 'size' => 5, 'sort' => 4]);
        TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Photo, 'path' => '1/' . str_repeat('c', 32) . '.jpg', 'mime' => 'image/jpeg', 'size' => 5, 'sort' => 5]);
        $link = $this->service(GuideMedia::class)->addLink($guide, ['url' => 'https://www.aparat.com/v/abc']);

        $tutorial = $this->decode($this->get($this->storeApi($this->website, '/tutorial')));

        self::assertSame(['🤖 اندروید', '🍏 آیفون و آیپد'], array_column($tutorial['platforms'], 'name'), 'one switched off, one with no guide switched on: neither');
        $android = $tutorial['platforms'][0];
        self::assertSame(['android', 'برای <b>اندروید ۸</b> و بالاتر', '42'], [$android['kind'], $android['note'], $android['emoji_id']]);
        self::assertSame(['v2rayNG', 'Hiddify'], array_column($android['guides'], 'title'));
        $v2rayNg = $android['guides'][0];
        self::assertSame([true, 'v2rayng://install-sub?url={link_encoded}#{name}', 'GitHub'], [$v2rayNg['featured'], $v2rayNg['import_url'], $v2rayNg['links'][1]['label']]);
        self::assertSame([[], []], [$android['guides'][1]['links'], $android['guides'][1]['media']]);

        $base = 'http://localhost/api/store/v1/' . $this->website->key . '/tutorial/media/';
        self::assertSame([
            ['id' => $photo->id, 'kind' => 'photo', 'url' => $base . $photo->id, 'label' => null, 'caption' => 'صفحه اول', 'file_name' => 'screen.jpg', 'mime' => 'image/jpeg', 'size' => strlen(self::JPEG), 'in_bot_only' => false],
            ['id' => $apk->id, 'kind' => 'document', 'url' => $base . $apk->id, 'label' => null, 'caption' => null, 'file_name' => 'v2rayNG.apk', 'mime' => 'application/octet-stream', 'size' => 7, 'in_bot_only' => false],
            ['id' => $inBot->id, 'kind' => 'video', 'url' => null, 'label' => null, 'caption' => null, 'file_name' => 'big.mp4', 'mime' => 'video/mp4', 'size' => 80_000_000, 'in_bot_only' => true],
            ['id' => $link->id, 'kind' => 'link', 'url' => 'https://www.aparat.com/v/abc', 'label' => GuideMedia::LINK_LABEL, 'caption' => null, 'file_name' => null, 'mime' => null, 'size' => null, 'in_bot_only' => false],
        ], $v2rayNg['media'], 'a stale file id with no file, and a file gone from the host, are left out');
    }

    public function testAFileIsServedWhileCustomersSeeIt(): void
    {
        $guide = $this->guide('🤖 اندروید', 'v2rayNG');
        $photo = $this->service(GuideMedia::class)->upload($guide, $this->file('screen.jpg', self::JPEG), []);
        $url = $this->storeApi($this->website, "/tutorial/media/{$photo->id}");

        $whole = $this->get($url);
        self::assertSame([200, self::JPEG, 'image/jpeg', 'public, max-age=3600', 'bytes', 'nosniff', ''], [
            $whole->getStatusCode(), (string) $whole->getBody(), $whole->getHeaderLine('Content-Type'), $whole->getHeaderLine('Cache-Control'),
            $whole->getHeaderLine('Accept-Ranges'), $whole->getHeaderLine('X-Content-Type-Options'), $whole->getHeaderLine('Content-Disposition'),
        ]);
        $part = $this->get($url, ['Range' => 'bytes=-6']);
        self::assertSame([206, substr(self::JPEG, -6), 'bytes ' . (strlen(self::JPEG) - 6) . '-' . (strlen(self::JPEG) - 1) . '/' . strlen(self::JPEG)], [$part->getStatusCode(), (string) $part->getBody(), $part->getHeaderLine('Content-Range')]);
        self::assertSame(304, $this->get($url, ['If-None-Match' => $whole->getHeaderLine('ETag')])->getStatusCode());
        self::assertSame(416, $this->get($url, ['Range' => 'bytes=9999-'])->getStatusCode());

        $guide->forceFill(['is_active' => false])->save();
        self::assertSame(404, $this->get($url)->getStatusCode(), 'its guide switched off');
        $guide->forceFill(['is_active' => true])->save();
        $guide->platform->forceFill(['is_active' => false])->save();
        self::assertSame(404, $this->get($url)->getStatusCode(), 'its platform switched off');
        $guide->platform->forceFill(['is_active' => true])->save();
        self::assertSame(200, $this->get($url)->getStatusCode());

        $link = $this->service(GuideMedia::class)->addLink($guide, ['url' => 'https://a.example']);
        self::assertSame(404, $this->get($this->storeApi($this->website, "/tutorial/media/{$link->id}"))->getStatusCode(), 'a link has no file');
        unlink((string) $this->service(TutorialFiles::class)->pathOf($photo));
        self::assertSame(404, $this->get($url)->getStatusCode(), 'a file gone from the host');
    }

    public function testAnAgentsShopShowsItsOwnAndNeverAnothersFile(): void
    {
        $photo = $this->service(GuideMedia::class)->upload($this->guide('🤖 اندروید', 'v2rayNG'), $this->file('screen.jpg', self::JPEG), []);
        $bot = $this->agentBot();
        $theirs = CurrentBot::run($bot, function (): Website {
            $platform = TutorialPlatform::query()->create(['name' => '📺 تلویزیون', 'kind' => 'tv']);
            TutorialGuide::query()->create(['platform_id' => $platform->id, 'title' => 'v2rayTV']);

            return $this->website();
        });

        self::assertSame(['📺 تلویزیون'], array_column($this->decode($this->get($this->storeApi($theirs, '/tutorial')))['platforms'], 'name'));
        self::assertSame(404, $this->get($this->storeApi($theirs, "/tutorial/media/{$photo->id}"))->getStatusCode());
    }

    private function file(string $name, string $bytes): UploadedFile
    {
        return new UploadedFile((new StreamFactory())->createStream($bytes), $name, null, strlen($bytes));
    }

    private function platform(string $name): TutorialPlatform
    {
        return TutorialPlatform::query()->where('name', $name)->firstOrFail();
    }

    private function guide(string $platform, string $title): TutorialGuide
    {
        return TutorialGuide::query()->where('platform_id', $this->platform($platform)->id)->where('title', $title)->firstOrFail();
    }
}

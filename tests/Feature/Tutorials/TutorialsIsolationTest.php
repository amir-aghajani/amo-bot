<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Modules\Telegram\Api\BotApi;
use App\Modules\Tutorials\Api\TutorialsController;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\Tutorials;
use GuzzleHttp\Client;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\Fakes\NullSleeper;
use Tests\HttpTestCase;

/**
 * The editors' screen never goes down for one item: a file check the host refuses shows that item as unchecked
 * (`check_failed`) and is logged with its id, every other item as ever; the shop's files that cannot be measured leave
 * the usage unsaid. And it says when it is an agent's shop (`from_main`) — in the agent's own panel, or the owner's
 * opened on it —, where «کپی از فروشگاه اصلی» is offered.
 */
final class TutorialsIsolationTest extends HttpTestCase
{
    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00jpeg-bytes";

    private TutorialGuide $guide;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
        $this->guide = TutorialGuide::query()->where('title', 'v2rayNG')->firstOrFail();
    }

    public function testAnItemWhoseCheckThrowsIsShownUncheckedAndEveryOtherAsEver(): void
    {
        $photo = $this->service(GuideMedia::class)->upload($this->guide, new UploadedFile((new StreamFactory())->createStream(self::JPEG), 'a.jpg', null, strlen(self::JPEG)), []);
        $link = $this->service(GuideMedia::class)->addLink($this->guide, ['url' => 'https://example.com/v']);
        $sent = TutorialMedia::query()->create(['guide_id' => $this->guide->id, 'kind' => MediaKind::Video, 'telegram_file_id' => 'video-id', 'telegram_bot' => '4242', 'sort' => 3]);
        // The bot's token cannot be read (a key changed under an encrypted token…): checking a file id throws.
        $broken = new BotApi(new Client(), static fn(): string => throw new \RuntimeException('The token cannot be read.'), 'https://api.telegram.org', new NullSleeper());
        $this->swap(Tutorials::class, $this->app()->container()->make(Tutorials::class, ['api' => $broken]), TutorialsController::class);
        $logs = $this->logs();

        $response = $this->get('/api/admin/tutorials');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $screen = $this->decode($response);
        $media = array_column($this->guideOf($screen)['media'], null, 'id');

        self::assertSame(['has_file' => false, 'in_telegram' => false, 'as_file' => false, 'check_failed' => true], array_intersect_key($media[$sent->id], array_flip(['has_file', 'in_telegram', 'as_file', 'check_failed'])));
        self::assertSame([true, false, false, false], [$media[$photo->id]['has_file'], $media[$photo->id]['in_telegram'], $media[$photo->id]['as_file'], $media[$photo->id]['check_failed']], 'a file on the host, no file id: checked as ever');
        self::assertSame([false, 'https://example.com/v'], [$media[$link->id]['check_failed'], $media[$link->id]['url']]);
        self::assertSame(['id', 'kind', 'file_name', 'mime', 'size', 'has_file', 'in_telegram', 'as_file', 'check_failed', 'url', 'label', 'caption', 'sort', 'updated_at'], array_keys($media[$photo->id]));
        self::assertGreaterThan(1, count($screen['platforms']), 'every device still there');
        self::assertSame(strlen(self::JPEG), $screen['usage']['bytes']);
        self::assertTrue($logs->hasWarningThatContains("The tutorial media {$sent->id} could not be checked: The token cannot be read."));
        self::assertTrue($logs->hasWarningThatPasses(static fn($record): bool => $record->context['id'] === $sent->id && $record->context['exception'] === \RuntimeException::class));
    }

    /**
     * A row restored from a newer version, of a kind this one does not know: its item shown as an unchecked file — there to
     * be deleted —, its device as «سایر» — and edited as one —, both logged; the rest as ever.
     */
    public function testAKindThisVersionDoesNotKnowIsShownUncheckedAndCanBeDeleted(): void
    {
        $photo = $this->service(GuideMedia::class)->upload($this->guide, new UploadedFile((new StreamFactory())->createStream(self::JPEG), 'a.jpg', null, strlen(self::JPEG)), []);
        $odd = TutorialMedia::query()->create(['guide_id' => $this->guide->id, 'kind' => MediaKind::Video, 'sort' => 2]);
        TutorialMedia::query()->whereKey($odd->id)->update(['kind' => 'hologram']);
        TutorialPlatform::query()->whereKey($this->guide->platform_id)->update(['kind' => 'hologram']);
        $logs = $this->logs();

        $response = $this->get('/api/admin/tutorials');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $screen = $this->decode($response);
        $media = array_column($this->guideOf($screen)['media'], null, 'id');
        self::assertSame(['document', false, false, false, true], [$media[$odd->id]['kind'], $media[$odd->id]['has_file'], $media[$odd->id]['in_telegram'], $media[$odd->id]['as_file'], $media[$odd->id]['check_failed']]);
        self::assertSame(['photo', true, false], [$media[$photo->id]['kind'], $media[$photo->id]['has_file'], $media[$photo->id]['check_failed']]);
        self::assertSame('other', array_column($screen['platforms'], 'kind', 'id')[$this->guide->platform_id]);
        self::assertTrue($logs->hasWarningThatContains("The tutorial media {$odd->id} could not be checked: Its kind \"hologram\" is not one this version knows."));
        self::assertTrue($logs->hasWarningThatContains("The tutorial platform {$this->guide->platform_id} has a kind this version does not know: \"hologram\""));

        self::assertSame(204, $this->deleteJson("/api/admin/tutorials/media/{$odd->id}")->getStatusCode());
        self::assertFalse(TutorialMedia::query()->whereKey($odd->id)->exists());
        $edited = $this->putJson("/api/admin/tutorials/platforms/{$this->guide->platform_id}", ['name' => '🤖 اندروید', 'kind' => 'android']);
        self::assertSame([200, 'android'], [$edited->getStatusCode(), $this->decode($edited)['platform']['kind'] ?? null], (string) $edited->getBody());
        TutorialPlatform::query()->whereKey($this->guide->platform_id)->update(['kind' => 'hologram']);
        self::assertSame('other', $this->decode($this->putJson("/api/admin/tutorials/platforms/{$this->guide->platform_id}", ['name' => 'اندروید']))['platform']['kind'], 'edited without a kind: «سایر», as it was shown');
    }

    public function testTheUsageIsUnsaidWhileTheFilesCannotBeMeasured(): void
    {
        $photo = $this->service(GuideMedia::class)->upload($this->guide, new UploadedFile((new StreamFactory())->createStream(self::JPEG), 'a.jpg', null, strlen(self::JPEG)), []);
        $logs = $this->logs();

        // Measuring reads the rows' paths and sizes alone; the tree reads them whole.
        $response = $this->whileListening('eloquent.retrieved: ' . TutorialMedia::class, static function (TutorialMedia $read): void {
            if (!array_key_exists('kind', $read->getAttributes())) {
                throw new \RuntimeException('The disk cannot be read.');
            }
        }, fn() => $this->get('/api/admin/tutorials'));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $screen = $this->decode($response);
        self::assertSame(['bytes' => null, 'quota' => null], $screen['usage']);
        self::assertSame([$photo->id], array_column($this->guideOf($screen)['media'], 'id'), 'the tree as ever');
        self::assertTrue($logs->hasWarningThatContains("The tutorials' files could not be measured: The disk cannot be read."));
    }

    public function testFromMainIsAnAgentsShopInEitherPanel(): void
    {
        $bot = $this->agentBot();

        self::assertFalse($this->decode($this->get('/api/admin/tutorials'))['from_main'], 'the main shop');

        $this->openShop($bot);
        self::assertTrue($this->decode($this->get('/api/admin/tutorials'))['from_main'], 'the owner in the agent\'s shop');

        $this->loginAsAgent($bot);
        self::assertTrue($this->decode($this->get('/api/agent/tutorials'))['from_main'], 'the agent\'s own panel');
    }

    /**
     * @param array<string, mixed> $screen
     * @return array<string, mixed> The guide as the screen shows it
     */
    private function guideOf(array $screen): array
    {
        foreach ($screen['platforms'] as $platform) {
            foreach ($platform['guides'] as $guide) {
                if ($guide['id'] === $this->guide->id) {
                    return $guide;
                }
            }
        }

        self::fail('The guide is not on the screen.');
    }
}

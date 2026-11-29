<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Modules\Bots\CurrentBot;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\DefaultTutorials;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\TutorialFiles;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\HttpTestCase;

/**
 * An agent's panel against the main shop's «آموزش», by every route that takes an id: another shop's row is not there (404),
 * a device of another shop is none to add a guide to or move one to (422), and a reorder naming another shop's ids moves
 * none of them — nothing of the main shop changes, its file stays.
 */
final class TutorialsCrossShopTest extends HttpTestCase
{
    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00jpeg-bytes";

    public function testAnAgentReachesNoneOfTheMainShopsRows(): void
    {
        $mainGuide = TutorialGuide::query()->where('title', 'v2rayNG')->firstOrFail();
        $mainPlatform = $mainGuide->platform;
        $mainMedia = $this->service(GuideMedia::class)->upload($mainGuide, new UploadedFile((new StreamFactory())->createStream(self::JPEG), 'a.jpg', null, strlen(self::JPEG)), []);
        $mainMedia2 = $this->service(GuideMedia::class)->addLink($mainGuide, ['url' => 'https://example.com/v']);
        $mainSorts = TutorialPlatform::query()->orderBy('id')->pluck('sort', 'id')->all();
        $mainGuideSorts = TutorialGuide::query()->orderBy('id')->pluck('sort', 'id')->all();
        $mainMediaSorts = TutorialMedia::query()->orderBy('id')->pluck('sort', 'id')->all();

        $bot = $this->agentBot();
        CurrentBot::run($bot, fn() => $this->service(DefaultTutorials::class)->seed());
        [$ownPlatform, $ownGuide] = CurrentBot::run($bot, static function (): array {
            $p = TutorialPlatform::query()->orderBy('id')->firstOrFail();

            return [$p, $p->guides()->firstOrFail()];
        });
        $this->loginAsAgent($bot);

        $statuses = [
            'file' => $this->get("/api/agent/tutorials/media/{$mainMedia->id}/file")->getStatusCode(),
            'put media' => $this->putJson("/api/agent/tutorials/media/{$mainMedia2->id}", ['caption' => 'x'])->getStatusCode(),
            'delete media' => $this->deleteJson("/api/agent/tutorials/media/{$mainMedia->id}")->getStatusCode(),
            'store media' => $this->postJson("/api/agent/tutorials/guides/{$mainGuide->id}/media", ['kind' => 'link', 'url' => 'https://e.com'])->getStatusCode(),
            'media reorder foreign guide' => $this->postJson("/api/agent/tutorials/guides/{$mainGuide->id}/media/reorder", ['ids' => [$mainMedia2->id, $mainMedia->id]])->getStatusCode(),
            'guides reorder foreign platform' => $this->postJson("/api/agent/tutorials/platforms/{$mainPlatform->id}/guides/reorder", ['ids' => [$mainGuide->id]])->getStatusCode(),
            'patch platform' => $this->patchJson("/api/agent/tutorials/platforms/{$mainPlatform->id}", ['is_active' => false])->getStatusCode(),
            'patch guide' => $this->patchJson("/api/agent/tutorials/guides/{$mainGuide->id}", ['is_active' => false])->getStatusCode(),
            'create guide on foreign platform' => $this->postJson('/api/agent/tutorials/guides', ['platform_id' => $mainPlatform->id, 'title' => 'x'])->getStatusCode(),
            'move own guide to foreign platform' => $this->putJson("/api/agent/tutorials/guides/{$ownGuide->id}", ['platform_id' => $mainPlatform->id, 'title' => 'moved'])->getStatusCode(),
        ];
        // Reorders of their own lists naming the main shop's ids.
        $this->postJson('/api/agent/tutorials/platforms/reorder', ['ids' => array_keys($mainSorts)]);
        $this->postJson("/api/agent/tutorials/platforms/{$ownPlatform->id}/guides/reorder", ['ids' => array_reverse(array_keys($mainGuideSorts))]);
        $this->postJson("/api/agent/tutorials/guides/{$ownGuide->id}/media/reorder", ['ids' => array_reverse(array_keys($mainMediaSorts))]);

        self::assertSame([
            'file' => 404, 'put media' => 404, 'delete media' => 404, 'store media' => 404, 'media reorder foreign guide' => 404,
            'guides reorder foreign platform' => 404, 'patch platform' => 404, 'patch guide' => 404,
            'create guide on foreign platform' => 422, 'move own guide to foreign platform' => 422,
        ], $statuses);
        self::assertSame($mainSorts, TutorialPlatform::query()->orderBy('id')->pluck('sort', 'id')->all());
        self::assertSame($mainGuideSorts, TutorialGuide::query()->orderBy('id')->pluck('sort', 'id')->all());
        self::assertSame($mainMediaSorts, TutorialMedia::query()->orderBy('id')->pluck('sort', 'id')->all());
        self::assertNotNull($this->service(TutorialFiles::class)->pathOf($mainMedia->refresh()), 'the main shop\'s file is still there');
        self::assertTrue(TutorialPlatform::query()->findOrFail($mainPlatform->id)->is_active);
    }
}

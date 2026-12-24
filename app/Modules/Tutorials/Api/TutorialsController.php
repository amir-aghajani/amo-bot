<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Api;

use App\Core\Exceptions\ValidationException;
use App\Core\Http\ApiController;
use App\Modules\Tutorials\Exceptions\MediaUnavailableException;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\DefaultTutorials;
use App\Modules\Tutorials\Services\GuideCopier;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\MainShopTutorials;
use App\Modules\Tutorials\Services\PublishedTutorials;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Modules\Tutorials\Services\Tutorials;
use App\Support\Input;
use App\Support\Validation;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The panels' «آموزش‌ها» (both panels, the shop the tab shows): the platforms, their guides and the guides' media — add,
 * change, switch, order, delete, a guide copied, a file replaced —, a file's preview, «بازگرداندن پیش‌فرض‌ها», and in
 * an agent's shop «کپی از فروشگاه اصلی».
 */
final class TutorialsController extends ApiController
{
    public function __construct(
        private readonly Tutorials $tutorials,
        private readonly GuideMedia $media,
        private readonly DefaultTutorials $defaults,
        private readonly PublishedTutorials $published,
        private readonly GuideCopier $copier,
        private readonly MainShopTutorials $mainShop,
    ) {}

    /** GET /tutorials */
    public function index(Request $request, Response $response): Response
    {
        return $this->json($response, $this->tutorials->overview());
    }

    /** POST /tutorials/defaults */
    public function defaults(Request $request, Response $response): Response
    {
        return $this->json($response, ['added' => $this->defaults->seed()]);
    }

    /** POST /tutorials/platforms */
    public function storePlatform(Request $request, Response $response): Response
    {
        return $this->platform($response, $this->tutorials->createPlatform($this->input($request)), 201);
    }

    /**
     * PUT /tutorials/platforms/{id}
     *
     * @param array<string, string> $args
     */
    public function updatePlatform(Request $request, Response $response, array $args): Response
    {
        return $this->platform($response, $this->tutorials->updatePlatform($this->load(TutorialPlatform::class, $args), $this->input($request)));
    }

    /**
     * PATCH /tutorials/platforms/{id} — {is_active: bool}
     *
     * @param array<string, string> $args
     */
    public function patchPlatform(Request $request, Response $response, array $args): Response
    {
        return $this->platform($response, $this->tutorials->setPlatformActive($this->load(TutorialPlatform::class, $args), $this->switch($request, 'is_active')));
    }

    /**
     * DELETE /tutorials/platforms/{id} — with its guides and their media.
     *
     * @param array<string, string> $args
     */
    public function destroyPlatform(Request $request, Response $response, array $args): Response
    {
        $this->tutorials->deletePlatform($this->load(TutorialPlatform::class, $args));

        return $this->noContent($response);
    }

    /** POST /tutorials/platforms/reorder — {ids: [..]} */
    public function reorderPlatforms(Request $request, Response $response): Response
    {
        $this->tutorials->reorderPlatforms($this->reorderIds($request));

        return $this->json($response, $this->tutorials->overview());
    }

    /**
     * POST /tutorials/platforms/{id}/guides/reorder — {ids: [..]}
     *
     * @param array<string, string> $args
     */
    public function reorderGuides(Request $request, Response $response, array $args): Response
    {
        $platform = $this->load(TutorialPlatform::class, $args);
        $this->tutorials->reorderGuides($platform, $this->reorderIds($request));

        return $this->platform($response, $platform);
    }

    /** POST /tutorials/guides */
    public function storeGuide(Request $request, Response $response): Response
    {
        return $this->guide($response, $this->tutorials->createGuide($this->input($request)), 201);
    }

    /**
     * PUT /tutorials/guides/{id}
     *
     * @param array<string, string> $args
     */
    public function updateGuide(Request $request, Response $response, array $args): Response
    {
        return $this->guide($response, $this->tutorials->updateGuide($this->load(TutorialGuide::class, $args), $this->input($request)));
    }

    /**
     * PATCH /tutorials/guides/{id} — {is_active?: bool, featured?: bool}, one at least.
     *
     * @param array<string, string> $args
     */
    public function patchGuide(Request $request, Response $response, array $args): Response
    {
        $guide = $this->load(TutorialGuide::class, $args);
        $input = $this->input($request);
        $switches = [];
        foreach (['is_active', 'featured'] as $field) {
            if (array_key_exists($field, $input)) {
                $switches[$field] = Input::switch($input, $field);
            }
        }
        if ($switches === []) {
            throw ValidationException::on('is_active', Validation::NOT_A_SWITCH);
        }

        return $this->guide($response, $this->tutorials->switchGuide($guide, $switches['is_active'] ?? null, $switches['featured'] ?? null));
    }

    /**
     * DELETE /tutorials/guides/{id} — with its media.
     *
     * @param array<string, string> $args
     */
    public function destroyGuide(Request $request, Response $response, array $args): Response
    {
        $this->tutorials->deleteGuide($this->load(TutorialGuide::class, $args));

        return $this->noContent($response);
    }

    /**
     * POST /tutorials/guides/{id}/copy — {platform_id, title?}: the copy, switched off, and how many media were left out.
     *
     * @param array<string, string> $args
     */
    public function copyGuide(Request $request, Response $response, array $args): Response
    {
        $copied = $this->copier->copy($this->load(TutorialGuide::class, $args), $this->input($request));

        return $this->json($response, ['guide' => $this->tutorials->presentGuide($copied['guide']), 'left_out' => $copied['left_out']], 201);
    }

    /**
     * POST /tutorials/guides/{id}/media — a file as a form (`file`, `caption`), or a link as JSON (`kind` link).
     *
     * @param array<string, string> $args
     */
    public function storeMedia(Request $request, Response $response, array $args): Response
    {
        $guide = $this->load(TutorialGuide::class, $args);
        $input = $this->input($request);
        $file = $this->uploadedFile($request);
        $form = str_starts_with(strtolower($request->getHeaderLine('Content-Type')), 'multipart/form-data');

        $media = match (true) {
            $file !== null => $this->media->upload($guide, $file, $input),
            $form => throw ValidationException::on('file', TutorialFiles::NO_FILE),
            ($input['kind'] ?? null) !== 'link' => throw ValidationException::on('kind', 'رسانه را به صورت فایل بفرستید، یا یک لینک با kind برابر link.'),
            default => $this->media->addLink($guide, $input),
        };

        return $this->presentMedia($response, $media, 201);
    }

    /**
     * PUT /tutorials/media/{id} — caption; a link's url and label.
     *
     * @param array<string, string> $args
     */
    public function updateMedia(Request $request, Response $response, array $args): Response
    {
        return $this->presentMedia($response, $this->media->update($this->load(TutorialMedia::class, $args), $this->input($request)));
    }

    /**
     * POST /tutorials/media/{id}/replace — a file as a form (`file`): the new item, in the old one's place.
     *
     * @param array<string, string> $args
     */
    public function replaceMedia(Request $request, Response $response, array $args): Response
    {
        $media = $this->load(TutorialMedia::class, $args);
        $file = $this->uploadedFile($request) ?? throw ValidationException::on('file', TutorialFiles::NO_FILE);

        return $this->presentMedia($response, $this->media->replace($media, $file), 201);
    }

    /** POST /tutorials/copy-main — in an agent's shop (either panel, either bot door): what of the main shop's guides it added. */
    public function copyMain(Request $request, Response $response): Response
    {
        return $this->json($response, $this->mainShop->copyInto());
    }

    /**
     * DELETE /tutorials/media/{id}
     *
     * @param array<string, string> $args
     */
    public function destroyMedia(Request $request, Response $response, array $args): Response
    {
        $this->media->delete($this->load(TutorialMedia::class, $args));

        return $this->noContent($response);
    }

    /**
     * POST /tutorials/guides/{id}/media/reorder — {ids: [..]}
     *
     * @param array<string, string> $args
     */
    public function reorderMedia(Request $request, Response $response, array $args): Response
    {
        $guide = $this->load(TutorialGuide::class, $args);
        $this->media->reorder($guide, $this->reorderIds($request));

        return $this->guide($response, $guide);
    }

    /**
     * GET /tutorials/media/{id}/file — the preview, of an item switched off too: byte ranges, its ETag.
     *
     * @param array<string, string> $args
     * @throws MediaUnavailableException 404: a link, or a file not on the host
     */
    public function file(Request $request, Response $response, array $args): Response
    {
        return $this->published->serve($request, $response, $this->routeId($args), published: false) ?? throw new MediaUnavailableException();
    }

    private function platform(Response $response, TutorialPlatform $platform, int $status = 200): Response
    {
        return $this->json($response, ['platform' => $this->tutorials->presentPlatform($platform->load('guides.media'))], $status);
    }

    private function guide(Response $response, TutorialGuide $guide, int $status = 200): Response
    {
        return $this->json($response, ['guide' => $this->tutorials->presentGuide($guide->load('media'))], $status);
    }

    private function presentMedia(Response $response, TutorialMedia $media, int $status = 200): Response
    {
        return $this->json($response, ['media' => $this->tutorials->presentMedia($media)], $status);
    }
}

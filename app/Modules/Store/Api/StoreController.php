<?php

declare(strict_types=1);

namespace App\Modules\Store\Api;

use App\Core\Http\ApiController;
use App\Core\Http\Urls;
use App\Modules\Store\Http\StoreMiddleware;
use App\Modules\Store\Services\Storefront;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Telegram\Texts\BotTexts;
use App\Modules\Tutorials\Exceptions\MediaUnavailableException;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Services\PublishedTutorials;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The Store API's `GET /`: the shop the store key names, as a website introduces it (Store\Services\Storefront); and its
 * «آموزش», as the bot shows it — its text, its devices with their guides —, with the guides' files.
 */
final class StoreController extends ApiController
{
    /** A guide's file under the door's base address (`GET /tutorial/media/{id}`). */
    private const TUTORIAL_MEDIA = '/tutorial/media/';

    public function __construct(
        private readonly Storefront $storefront,
        private readonly BotTexts $texts,
        private readonly PublishedTutorials $tutorials,
        private readonly Urls $urls,
    ) {}

    /** GET / */
    public function show(Request $request, Response $response): Response
    {
        return $this->json($response, $this->storefront->present(StoreMiddleware::door($request)));
    }

    /**
     * GET /tutorial — the text under the bot's «آموزش» button, the shop's wording, in Telegram's HTML; then the devices
     * customers see, each file by its address under this door.
     */
    public function tutorial(Request $request, Response $response): Response
    {
        $base = $this->urls->store(StoreMiddleware::door($request)->storeKey()) . self::TUTORIAL_MEDIA;

        return $this->json($response, [
            'text' => $this->texts->get(BotText::Tutorial),
            'platforms' => $this->tutorials->platforms(static fn(TutorialMedia $media): string => $base . $media->id),
        ]);
    }

    /**
     * GET /tutorial/media/{id} — a guide's file, public under the door: byte ranges, its ETag.
     *
     * @param array<string, string> $args
     * @throws MediaUnavailableException 404: an item customers do not see, a link, or a file not on the host
     */
    public function tutorialMedia(Request $request, Response $response, array $args): Response
    {
        return $this->tutorials->serve($request, $response, $this->routeId($args), published: true) ?? throw new MediaUnavailableException();
    }
}

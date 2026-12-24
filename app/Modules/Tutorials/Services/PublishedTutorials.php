<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Services;

use App\Core\Http\FileResponder;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Enums\PlatformKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Support\FileKinds;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;

/**
 * The shop's «آموزش» as customers see it outside the bot — the mini app and the website (the Store API) —: the platforms
 * switched on that have a guide switched on, in order, each with those guides and their media; and a media item's file
 * (serve()), only while it, its guide and its platform are switched on. A file only the bot can send is said to be the
 * bot's (`in_bot_only`); one neither the host nor the bot holds is left out — and so is one whose checks fail, logged;
 * a device of a kind this version does not know is «سایر», and a bot token that cannot be read leaves out what the bot
 * alone holds: one row never takes the whole «آموزش» down with it.
 */
final class PublishedTutorials
{
    /** How long anyone may keep a guide's file: its name never holds another one, so a while. */
    public const CACHE = 'public, max-age=3600';

    /** The panels' preview of a file: the signed-in admin's alone. */
    public const PRIVATE_CACHE = 'private, max-age=3600';

    public function __construct(
        private readonly TutorialFiles $files,
        private readonly BotApi $api,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The platforms customers see, as the Store API lists them; `$fileUrl` gives a file's address (the Store API's
     * `GET /tutorial/media/{id}` under the door's key).
     *
     * @param \Closure(TutorialMedia): string $fileUrl
     * @return list<array<string, mixed>>
     */
    public function platforms(\Closure $fileUrl): array
    {
        $platforms = TutorialPlatform::published();
        $bot = $this->botId();

        return $platforms->map(fn(TutorialPlatform $platform): array => [
            'id' => $platform->id,
            'name' => $platform->name,
            'emoji_id' => $platform->emoji_id,
            'kind' => $this->kindOf($platform)->value,
            'note' => $platform->note,
            'guides' => $platform->guides->map(fn(TutorialGuide $guide): array => [
                'id' => $guide->id,
                'title' => $guide->title,
                'body' => $guide->body,
                'links' => array_values($guide->links ?? []),
                'import_url' => $guide->import_url,
                'featured' => $guide->featured,
                'media' => array_values(array_filter($guide->media->map(fn(TutorialMedia $media): ?array => $this->presentMedia($media, $bot, $fileUrl))->all())),
            ])->values()->all(),
        ])->values()->all();
    }

    /**
     * The answer for a media item's file (FileResponder: ranges, ETag): a picture, a video or a GIF inline, as its kind's
     * own type; anything else a download. `$published`: only while customers see it (the Store API); else any of the
     * shop's (a panel's preview). Null for none to serve — a link, an item not shown, a file not on the host, one of a kind
     * this version does not know (a row restored from a newer one).
     */
    public function serve(Request $request, Response $response, int $id, bool $published): ?Response
    {
        $media = TutorialMedia::query()->with('guide.platform')->find($id);
        // A row whose guide or platform is not there (restored with its keys off) is no item of a guide: none.
        $guide = $media?->guide;
        $platform = $guide?->platform;
        $kind = $media?->storedKind();
        if ($media === null || $guide === null || $platform === null || $kind === null || $kind === MediaKind::Link || ($published && (!$guide->is_active || !$platform->is_active))) {
            return null;
        }
        $path = $this->files->pathOf($media);
        if ($path === null) {
            return null;
        }
        $type = FileKinds::served($kind, $media->mime);
        $name = $type === null ? $media->file_name ?? 'file-' . $media->id . '.' . pathinfo($path, PATHINFO_EXTENSION) : null;

        return FileResponder::serve($request, $response, $path, $type ?? FileKinds::DOWNLOAD, $published ? self::CACHE : self::PRIVATE_CACHE, $name);
    }

    /** The shop's bot's Telegram id, from its token; null — logged — when the token cannot be read: what the bot alone holds is left out then. */
    private function botId(): ?int
    {
        try {
            return $this->api->botId();
        } catch (\Throwable $e) {
            $this->logger->warning('The shop\'s bot could not be read for its tutorials: {message}', ['message' => $e->getMessage(), 'exception' => $e::class]);

            return null;
        }
    }

    /** A platform's kind as stored; one this version does not know (a row restored from a newer one) is «سایر», logged. */
    private function kindOf(TutorialPlatform $platform): PlatformKind
    {
        $kind = $platform->storedKind();
        if ($kind === null) {
            $this->logger->warning('The tutorial platform {id} has a kind this version does not know: {kind}', ['id' => $platform->id, 'kind' => json_encode($platform->getRawOriginal('kind'))]);
        }

        return $kind ?? PlatformKind::Other;
    }

    /**
     * An item as customers see it; null — left out — for a file neither the host nor the bot holds, or for an item whose
     * checks throw (a row restored from a newer version, of a kind this one does not know), logged with its id.
     *
     * @param \Closure(TutorialMedia): string $fileUrl
     * @return array<string, mixed>|null
     */
    private function presentMedia(TutorialMedia $media, ?int $bot, \Closure $fileUrl): ?array
    {
        try {
            return $this->present($media, $bot, $fileUrl);
        } catch (\Throwable $e) {
            $this->logger->warning('The tutorial media {id} could not be checked: {message}', ['id' => $media->id, 'message' => $e->getMessage(), 'exception' => $e::class]);

            return null;
        }
    }

    /**
     * @param \Closure(TutorialMedia): string $fileUrl
     * @return array<string, mixed>|null Null for a file neither the host nor the bot holds
     */
    private function present(TutorialMedia $media, ?int $bot, \Closure $fileUrl): ?array
    {
        $link = $media->kind === MediaKind::Link;
        $onHost = !$link && $this->files->has($media);
        $inBot = !$link && $media->heldBy($bot);
        if (!$link && !$onHost && !$inBot) {
            return null;
        }

        return [
            'id' => $media->id,
            'kind' => $media->kind->value,
            'url' => $link ? $media->url : ($onHost ? $fileUrl($media) : null),
            'label' => $link ? $media->label : null,
            'caption' => $media->caption,
            'file_name' => $link ? null : $media->file_name,
            'mime' => $link ? null : ($onHost ? FileKinds::served($media->kind, $media->mime) ?? FileKinds::DOWNLOAD : $media->mime),
            'size' => $link ? null : $media->size,
            'in_bot_only' => !$link && !$onHost,
        ];
    }
}

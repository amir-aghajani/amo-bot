<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Services;

use App\Core\Http\FileResponder;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Support\FileKinds;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The shop's «آموزش» as customers see it outside the bot — the mini app and the website (the Store API) —: the platforms
 * switched on that have a guide switched on, in order, each with those guides and their media; and a media item's file
 * (serve()), only while it, its guide and its platform are switched on. A file only the bot can send is said to be the
 * bot's (`in_bot_only`); one neither the host nor the bot holds is left out.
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
        $platforms = TutorialPlatform::active()
            ->with(['guides' => static fn($guides) => $guides->where('is_active', true), 'guides.media'])
            ->get()
            ->filter(static fn(TutorialPlatform $platform): bool => $platform->guides->isNotEmpty());
        $bot = $this->api->botId();

        return $platforms->map(fn(TutorialPlatform $platform): array => [
            'id' => $platform->id,
            'name' => $platform->name,
            'emoji_id' => $platform->emoji_id,
            'kind' => $platform->kind->value,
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
     * shop's (a panel's preview). Null for none to serve — a link, an item not shown, a file not on the host.
     */
    public function serve(Request $request, Response $response, int $id, bool $published): ?Response
    {
        $media = TutorialMedia::query()->with('guide.platform')->find($id);
        // A row whose guide or platform is not there (restored with its keys off) is no item of a guide: none.
        $guide = $media?->guide;
        $platform = $guide?->platform;
        if ($media === null || $guide === null || $platform === null || $media->kind === MediaKind::Link || ($published && (!$guide->is_active || !$platform->is_active))) {
            return null;
        }
        $path = $this->files->pathOf($media);
        if ($path === null) {
            return null;
        }
        $type = FileKinds::served($media->kind, $media->mime);
        $name = $type === null ? $media->file_name ?? 'file-' . $media->id . '.' . pathinfo($path, PATHINFO_EXTENSION) : null;

        return FileResponder::serve($request, $response, $path, $type ?? FileKinds::DOWNLOAD, $published ? self::CACHE : self::PRIVATE_CACHE, $name);
    }

    /**
     * @param \Closure(TutorialMedia): string $fileUrl
     * @return array<string, mixed>|null Null for a file neither the host nor the bot holds
     */
    private function presentMedia(TutorialMedia $media, ?int $bot, \Closure $fileUrl): ?array
    {
        $link = $media->kind === MediaKind::Link;
        $onHost = !$link && $this->files->has($media);
        $inBot = !$link && $media->telegram_file_id !== null && $bot !== null && $media->telegram_bot === (string) $bot;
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

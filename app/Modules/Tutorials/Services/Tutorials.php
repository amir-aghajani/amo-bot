<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Services;

use App\Core\Database\OpenedRow;
use App\Core\Database\Sorting;
use App\Core\Exceptions\ValidationException;
use App\Core\Support\Uploads;
use App\Modules\Bots\CurrentBot;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Telegram\Texts\PremiumText;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Enums\PlatformKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Support\ImportUrl;
use App\Modules\Tutorials\Support\Limits;
use App\Modules\Tutorials\Support\RowLocks;
use App\Modules\Tutorials\Support\Words;
use App\Support\Input;
use App\Support\Persian;
use App\Support\Text;
use App\Support\Validation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;

/**
 * A shop's «آموزش» as its editors keep it — the panels and the bot's «⚙️ مدیریت» —: its platforms («دستگاه», a name unique
 * in the shop) and each one's guides (a title unique on its platform), their words, switches and order, within the
 * limits (Limits); the whole tree as the editors show it (overview()) — an item whose file cannot be checked shown as
 * such and logged, never the whole tree refused. Deleting a platform or a guide deletes its media and, once that is
 * saved, their files (TutorialFiles). A guide's media are GuideMedia's.
 */
final class Tutorials
{
    public const NAME_MAX = 64;
    public const TITLE_MAX = 64;

    /** A platform's note, as shown: a caption's most. */
    public const NOTE_MAX = 1024;

    /** A guide's steps, as shown: a message's most. */
    public const BODY_MAX = 4096;

    /** An install link's label. */
    public const LINK_LABEL_MAX = 32;

    public const PLATFORM_TAKEN = 'دستگاهی با این نام وجود دارد.';
    public const GUIDE_TAKEN = 'این دستگاه آموزشی با همین عنوان دارد.';
    public const NO_PLATFORM = 'این دستگاه پیدا نشد؛ صفحه را دوباره باز کنید.';
    public const KIND_REFUSED = 'نوع دستگاه را از فهرست انتخاب کنید.';

    public function __construct(
        private readonly TutorialFiles $files,
        private readonly BotApi $api,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The editors' screen: every platform in order — switched off ones too —, each with its guides and each guide with its
     * media, in theirs; the limits; what the shop's files take (null while the host cannot say); the platform kinds
     * offered; and whether it is an agent's shop — the agent's own panel, or the owner's opened on it — (`from_main`:
     * «کپی از فروشگاه اصلی» offered).
     *
     * @return array{platforms: list<array<string, mixed>>, limits: array<string, int>, usage: array{bytes: int|null, quota: int|null}, kinds: list<array{kind: string, label: string}>, from_main: bool}
     */
    public function overview(): array
    {
        $platforms = TutorialPlatform::query()->with('guides.media')->oldest('sort')->oldest('id')->get();

        return [
            'platforms' => $platforms->map($this->presentPlatform(...))->values()->all(),
            'limits' => [
                'platforms' => Limits::PLATFORMS,
                'guides' => Limits::GUIDES,
                'media' => Limits::MEDIA,
                'links' => Limits::LINKS,
                'photo_bytes' => Limits::PHOTO_BYTES,
                'video_bytes' => Limits::VIDEO_BYTES,
                'document_bytes' => Limits::DOCUMENT_BYTES,
                'upload_bytes' => Uploads::limit(),
            ],
            'usage' => ['bytes' => $this->usage(), 'quota' => $this->files->quota()],
            'kinds' => array_map(static fn(PlatformKind $kind): array => ['kind' => $kind->value, 'label' => $kind->label()], PlatformKind::cases()),
            'from_main' => !CurrentBot::isMain(),
        ];
    }

    /**
     * A platform added after the shop's others, counted with the shop's row held (RowLocks): two added at once are
     * counted one after the other.
     *
     * @param array<string, mixed> $input name, emoji_id, kind, note, is_active
     * @throws ValidationException 422 on a field, or on `status` once the shop has Limits::PLATFORMS
     */
    public function createPlatform(array $input): TutorialPlatform
    {
        return TutorialPlatform::query()->getConnection()->transaction(static function () use ($input): TutorialPlatform {
            RowLocks::shop();
            if (TutorialPlatform::query()->count() >= Limits::PLATFORMS) {
                throw ValidationException::on('status', self::platformsFull());
            }
            $platform = new TutorialPlatform(self::validatePlatform($input, new TutorialPlatform()) + ['sort' => Sorting::next(TutorialPlatform::class)]);
            self::save($platform, 'name', self::PLATFORM_TAKEN);

            return $platform;
        });
    }

    /** «این فروشگاه به سقف ۲۰ دستگاه رسیده است؛ …». */
    public static function platformsFull(): string
    {
        return 'این فروشگاه به سقف ' . Persian::number(Limits::PLATFORMS) . ' دستگاه رسیده است؛ یکی را حذف کنید تا جا باز شود.';
    }

    /**
     * @param array<string, mixed> $input As createPlatform() takes it; a field left out keeps its own. Saved on the
     *                                    platform as its form was opened (OpenedRow)
     * @throws ValidationException
     */
    public function updatePlatform(TutorialPlatform $platform, array $input): TutorialPlatform
    {
        OpenedRow::save($platform, $input, static fn() => self::save($platform->fill(self::validatePlatform($input, $platform)), 'name', self::PLATFORM_TAKEN));

        return $platform;
    }

    public function setPlatformActive(TutorialPlatform $platform, bool $active): TutorialPlatform
    {
        $platform->forceFill(['is_active' => $active])->save();

        return $platform;
    }

    /**
     * A platform with its guides and their media; their files go once that is saved. Its rows are held first (RowLocks, as
     * an item added holds them) and its files read then: one added meanwhile is either in that read or refused (its
     * guide gone), never left on the host with no row.
     */
    public function deletePlatform(TutorialPlatform $platform): void
    {
        $paths = $platform->getConnection()->transaction(static function () use ($platform): array {
            RowLocks::shop();
            RowLocks::parent(TutorialPlatform::class, $platform->id);
            // Found plainly, then held by their ids while still the platform's: one may be moving to another.
            $guides = TutorialGuide::query()->where('platform_id', $platform->id)->pluck('id')->all();
            $guides = TutorialGuide::query()->whereKey($guides)->where('platform_id', $platform->id)->lockForUpdate()->pluck('id')->all();
            $paths = self::deleteMedia(array_values($guides));
            TutorialGuide::query()->whereKey($guides)->delete();
            $platform->delete();

            return $paths;
        });
        $this->files->discard(...$paths);
    }

    /**
     * The platforms' new order: the ids as they should appear; the rest after them in theirs.
     *
     * @param list<int> $ids
     */
    public function reorderPlatforms(array $ids): void
    {
        Sorting::reorder(TutorialPlatform::class, $ids);
    }

    /**
     * A guide added to its platform (`platform_id`), after its others, counted with the platform's row held (RowLocks):
     * two added at once are counted one after the other.
     *
     * @param array<string, mixed> $input platform_id, title, emoji_id, body, links, import_url, featured, is_active
     * @throws ValidationException 422 on a field, or on `status` once the platform has Limits::GUIDES
     */
    public function createGuide(array $input): TutorialGuide
    {
        $guide = new TutorialGuide();
        $values = self::validateGuide($input, $guide);

        return $guide->getConnection()->transaction(static function () use ($guide, $values): TutorialGuide {
            self::insertGuide($guide, $values);

            return $guide;
        });
    }

    /**
     * A new guide saved after its platform's others, in the caller's transaction: the platform held and counted
     * (holdPlatform()), a title taken meanwhile refused as the form refuses it (createGuide(), GuideCopier).
     *
     * @param array{platform_id: int, title: string, emoji_id: string|null, body: string|null, links: list<array{label: string, url: string}>|null, import_url: string|null, featured: bool, is_active: bool} $values
     * @throws ValidationException 422 on `platform_id` (gone meanwhile), `status` (the platform full) or `title` (taken)
     */
    public static function insertGuide(TutorialGuide $guide, array $values): void
    {
        self::holdPlatform($values['platform_id']);
        $guide->fill($values + ['sort' => TutorialGuide::nextSort($values['platform_id'])]);
        self::save($guide, 'title', self::GUIDE_TAKEN);
    }

    /** «این دستگاه به سقف ۳۰ آموزش رسیده است؛ …». */
    public static function guidesFull(): string
    {
        return 'این دستگاه به سقف ' . Persian::number(Limits::GUIDES) . ' آموزش رسیده است؛ یکی را حذف کنید تا جا باز شود.';
    }

    /**
     * A guide changed; another `platform_id` moves it there, after that platform's guides — counted with that platform's
     * row held, as createGuide() counts. The platform the form names is held before the guide's own row, as
     * deletePlatform() holds the two.
     *
     * @param array<string, mixed> $input As createGuide() takes it; a field left out keeps its own. Saved on the guide as
     *                                    its form was opened (OpenedRow)
     * @throws ValidationException
     */
    public function updateGuide(TutorialGuide $guide, array $input): TutorialGuide
    {
        $guide->getConnection()->transaction(static function () use ($guide, $input): void {
            RowLocks::parent(TutorialPlatform::class, Input::integer($input, 'platform_id') ?? 0);
            OpenedRow::save($guide, $input, static function () use ($guide, $input): void {
                $values = self::validateGuide($input, $guide);
                if ($values['platform_id'] !== $guide->platform_id) {
                    self::holdPlatform($values['platform_id']);
                    $values['sort'] = TutorialGuide::nextSort($values['platform_id']);
                }
                self::save($guide->fill($values), 'title', self::GUIDE_TAKEN);
            });
        });
        $guide->unsetRelation('platform');

        return $guide;
    }

    /** A guide switched on or off, marked ⭐ «پیشنهادی» or not: each that is given. */
    public function switchGuide(TutorialGuide $guide, ?bool $active, ?bool $featured): TutorialGuide
    {
        $guide->forceFill(array_filter(['is_active' => $active, 'featured' => $featured], static fn(?bool $value): bool => $value !== null))->save();

        return $guide;
    }

    /** A guide with its media; their files go once that is saved — read with its rows held, as deletePlatform() reads them. */
    public function deleteGuide(TutorialGuide $guide): void
    {
        $paths = $guide->getConnection()->transaction(static function () use ($guide): array {
            RowLocks::shop();
            RowLocks::parent(TutorialGuide::class, $guide->id);
            $paths = self::deleteMedia([$guide->id]);
            $guide->delete();

            return $paths;
        });
        $this->files->discard(...$paths);
    }

    /**
     * A platform's guides in a new order, by its own guides' ids (any other is passed over); the rest after them.
     *
     * @param list<int> $ids
     */
    public function reorderGuides(TutorialPlatform $platform, array $ids): void
    {
        Sorting::reorder(TutorialGuide::class, $ids, static fn(Builder $rows): Builder => $rows->where('platform_id', $platform->id));
    }

    /**
     * A platform as the editors show it, with its guides; one of a kind this version does not know (a row restored from a
     * newer one) as «سایر», logged.
     *
     * @return array<string, mixed>
     */
    public function presentPlatform(TutorialPlatform $platform): array
    {
        $kind = $platform->storedKind();
        if ($kind === null) {
            $this->logger->warning('The tutorial platform {id} has a kind this version does not know: {kind}', ['id' => $platform->id, 'kind' => json_encode($platform->getRawOriginal('kind'))]);
        }

        return [
            'id' => $platform->id,
            'name' => $platform->name,
            'emoji_id' => $platform->emoji_id,
            'kind' => ($kind ?? PlatformKind::Other)->value,
            'note' => $platform->note,
            'is_active' => $platform->is_active,
            'sort' => $platform->sort,
            'updated_at' => $platform->updated_at?->toIso8601String(),
            'guides' => $platform->guides->map($this->presentGuide(...))->values()->all(),
        ];
    }

    /** @return array<string, mixed> A guide as the editors show it, with its media. */
    public function presentGuide(TutorialGuide $guide): array
    {
        return [
            'id' => $guide->id,
            'platform_id' => $guide->platform_id,
            'title' => $guide->title,
            'emoji_id' => $guide->emoji_id,
            'body' => $guide->body,
            'links' => array_values($guide->links ?? []),
            'import_url' => $guide->import_url,
            'featured' => $guide->featured,
            'is_active' => $guide->is_active,
            'sort' => $guide->sort,
            'updated_at' => $guide->updated_at?->toIso8601String(),
            'media' => $guide->media->map($this->presentMedia(...))->values()->all(),
        ];
    }

    /**
     * A media item as the editors show it: whether its file is on the host (`has_file`), whether the shop's bot, with its
     * token now, holds it by a file id (`in_telegram`) — neither: «فایل در دسترس نیست» —, and whether the bot sends a
     * picture as a file, Telegram taking it as no photo for its size (`as_file`). A check the host refuses (its folder
     * unreadable, a token that cannot be read) is logged and the item shown as unchecked (`check_failed`, the three
     * false) — so is one of a kind this version does not know (a row restored from a newer one), as a file, so it can be
     * deleted —: one item never takes the editors' screen down with it.
     *
     * @return array<string, mixed>
     */
    public function presentMedia(TutorialMedia $media): array
    {
        $kind = $media->storedKind();
        $link = $kind === MediaKind::Link;
        $checks = ['has_file' => false, 'in_telegram' => false, 'as_file' => false, 'check_failed' => false];
        if (!$link) {
            try {
                if ($kind === null) {
                    throw new \UnexpectedValueException('Its kind ' . json_encode($media->getRawOriginal('kind')) . ' is not one this version knows.');
                }
                $checks = ['has_file' => $this->files->has($media), 'in_telegram' => $this->inTelegram($media), 'as_file' => $this->files->asFile($media)] + $checks;
            } catch (\Throwable $e) {
                $this->logger->warning('The tutorial media {id} could not be checked: {message}', ['id' => $media->id, 'message' => $e->getMessage(), 'exception' => $e::class]);
                $checks['check_failed'] = true;
            }
        }

        return [
            'id' => $media->id,
            'kind' => ($kind ?? MediaKind::Document)->value,
            'file_name' => $link ? null : $media->file_name,
            'mime' => $link ? null : $media->mime,
            'size' => $link ? null : $media->size,
            ...$checks,
            'url' => $link ? $media->url : null,
            'label' => $link ? $media->label : null,
            'caption' => $media->caption,
            'sort' => $media->sort,
            'updated_at' => $media->updated_at?->toIso8601String(),
        ];
    }

    /** What the shop's files take (TutorialFiles::usage()); null — logged — while the host cannot say. */
    private function usage(): ?int
    {
        try {
            return $this->files->usage();
        } catch (\Throwable $e) {
            $this->logger->warning('The tutorials\' files could not be measured: {message}', ['message' => $e->getMessage(), 'exception' => $e::class]);

            return null;
        }
    }

    /** Whether the shop's bot, with its token now, holds the item by its file id (a file id is one bot's alone). */
    private function inTelegram(TutorialMedia $media): bool
    {
        return $media->telegram_file_id !== null && $media->heldBy($this->api->botId());
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, emoji_id: string|null, kind: PlatformKind, note: string|null, is_active: bool}
     * @throws ValidationException
     */
    private static function validatePlatform(array $input, TutorialPlatform $platform): array
    {
        $errors = [];
        $name = Input::text($input, 'name');
        $refusal = match (true) {
            Text::blank($name) => 'نام دستگاه را وارد کنید؛ مثلا «🤖 اندروید».',
            mb_strlen($name) > self::NAME_MAX => Validation::tooLong('نام دستگاه', self::NAME_MAX),
            TutorialPlatform::query()->where('name', $name)->when($platform->exists, static fn(Builder $rows) => $rows->whereKeyNot($platform->id))->exists() => self::PLATFORM_TAKEN,
            default => null,
        };
        if ($refusal !== null) {
            $errors['name'][] = $refusal;
        }
        $emoji = PremiumText::nameEmoji($input, $name, $platform->emoji_id, $errors);

        // One this version does not know is «سایر», as presentPlatform() shows it.
        $kind = $platform->storedKind() ?? PlatformKind::Other;
        if (array_key_exists('kind', $input)) {
            $kind = is_string($input['kind']) ? PlatformKind::tryFrom($input['kind']) : null;
            if ($kind === null) {
                $errors['kind'][] = self::KIND_REFUSED;
            }
        }
        $note = array_key_exists('note', $input) ? Words::html($input, 'note', self::NOTE_MAX, 'یادداشت دستگاه', $errors) : $platform->note;
        ValidationException::ifAny($errors);

        return [
            'name' => $name,
            'emoji_id' => $emoji,
            'kind' => $kind ?? PlatformKind::Other,
            'note' => $note,
            'is_active' => Input::active($input, $platform->exists ? $platform->is_active : null),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{platform_id: int, title: string, emoji_id: string|null, body: string|null, links: list<array{label: string, url: string}>|null, import_url: string|null, featured: bool, is_active: bool}
     * @throws ValidationException
     */
    private static function validateGuide(array $input, TutorialGuide $guide): array
    {
        $errors = [];
        $platformId = Input::integer($input, 'platform_id');
        $platform = $platformId === null ? null : TutorialPlatform::query()->find($platformId);
        if ($platform === null) {
            $errors['platform_id'][] = self::NO_PLATFORM;
        }

        [$title, $emoji] = self::guideTitle($input, $platform?->id, $guide->exists ? $guide->id : null, $guide->emoji_id, $errors);

        $body = array_key_exists('body', $input) ? Words::html($input, 'body', self::BODY_MAX, 'متن آموزش', $errors) : $guide->body;
        $links = array_key_exists('links', $input) ? self::links($input['links'], $errors) : $guide->links;

        $importUrl = $guide->import_url;
        if (array_key_exists('import_url', $input)) {
            $importUrl = Input::text($input, 'import_url');
            $problem = $importUrl === '' ? null : ImportUrl::problem($importUrl);
            if ($problem !== null) {
                $errors['import_url'][] = $problem;
            }
            $importUrl = $importUrl === '' ? null : $importUrl;
        }

        $featured = $guide->exists && $guide->featured;
        if (array_key_exists('featured', $input)) {
            if (!Input::isBoolean($input['featured'])) {
                $errors['featured'][] = Validation::NOT_A_SWITCH;
            }
            $featured = Input::truthy($input['featured']);
        }
        ValidationException::ifAny($errors);

        return [
            'platform_id' => (int) $platform?->id,
            'title' => $title,
            'emoji_id' => $emoji,
            'body' => $body,
            'links' => $links,
            'import_url' => $importUrl,
            'featured' => $featured,
            'is_active' => Input::active($input, $guide->exists ? $guide->is_active : null),
        ];
    }

    /**
     * A guide's title as given (`title`) — on the platform `$platformId`, where no guide but `$except` may have it — and
     * its premium emoji (`emoji_id`; left out, `$had` while the title still starts with an emoji), what is wrong put in
     * `$errors` under `title` or `emoji_id` (validateGuide(), GuideCopier).
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     * @return array{string, string|null} The title and its emoji's id
     */
    public static function guideTitle(array $input, ?int $platformId, ?int $except, ?string $had, array &$errors): array
    {
        $title = Input::text($input, 'title');
        $refusal = match (true) {
            Text::blank($title) => 'عنوان آموزش را وارد کنید؛ معمولا نام برنامه، مثلا v2rayNG.',
            mb_strlen($title) > self::TITLE_MAX => Validation::tooLong('عنوان آموزش', self::TITLE_MAX),
            $platformId !== null && TutorialGuide::query()->where('platform_id', $platformId)->where('title', $title)
                ->when($except !== null, static fn(Builder $rows) => $rows->whereKeyNot($except))->exists() => self::GUIDE_TAKEN,
            default => null,
        };
        if ($refusal !== null) {
            $errors['title'][] = $refusal;
        }
        // The premium emoji's refusals name the field `name`: here it is the title.
        $emojiErrors = [];
        $emoji = PremiumText::nameEmoji($input, $title, $had, $emojiErrors);
        foreach ($emojiErrors as $field => $messages) {
            $field = $field === 'name' ? 'title' : $field;
            $errors[$field] = [...($errors[$field] ?? []), ...$messages];
        }

        return [$title, $emoji];
    }

    /**
     * A guide's install links as given — a list of {label, url}, Limits::LINKS at most —: kept in order, null for none.
     *
     * @param array<string, list<string>> $errors
     * @return list<array{label: string, url: string}>|null
     */
    private static function links(mixed $given, array &$errors): ?array
    {
        if ($given === null || $given === []) {
            return null;
        }
        if (!is_array($given) || !array_is_list($given)) {
            $errors['links'][] = 'لینک‌های نصب باید فهرستی از نام و آدرس باشند.';

            return null;
        }
        if (count($given) > Limits::LINKS) {
            $errors['links'][] = 'هر آموزش حداکثر ' . Persian::number(Limits::LINKS) . ' لینک نصب دارد.';

            return null;
        }

        $links = [];
        foreach ($given as $i => $link) {
            $which = 'لینک ' . Persian::number($i + 1);
            $label = is_array($link) && is_string($link['label'] ?? null) ? trim($link['label']) : '';
            $url = is_array($link) && is_string($link['url'] ?? null) ? trim($link['url']) : '';
            $problem = match (true) {
                Text::blank($label) => "نام {$which} را بنویسید؛ مثلا Google Play.",
                !mb_check_encoding($label . $url, 'UTF-8') => Input::NOT_UTF8,
                mb_strlen($label) > self::LINK_LABEL_MAX => Validation::tooLong("نام {$which}", self::LINK_LABEL_MAX),
                default => Words::webAddressProblem($url, "آدرس {$which}"),
            };
            if ($problem !== null) {
                $errors['links'][] = $problem;

                continue;
            }
            $links[] = ['label' => $label, 'url' => $url];
        }

        return $links === [] ? null : $links;
    }

    /**
     * The platform a guide goes to held (RowLocks) and counted, in the caller's transaction.
     *
     * @throws ValidationException 422 on `platform_id` (gone meanwhile), or on `status`: it has Limits::GUIDES already
     */
    private static function holdPlatform(int $platformId): void
    {
        if (!RowLocks::parent(TutorialPlatform::class, $platformId)) {
            throw ValidationException::on('platform_id', self::NO_PLATFORM);
        }
        if (TutorialGuide::query()->where('platform_id', $platformId)->count() >= Limits::GUIDES) {
            throw ValidationException::on('status', self::guidesFull());
        }
    }

    /**
     * The guides' media rows deleted, by the ids read before (a delete that finds nothing would lock the gap where
     * another shop's rows go), in the caller's transaction, the shop's row held: the files they kept on the host.
     *
     * @param list<int> $guides
     * @return list<string>
     */
    private static function deleteMedia(array $guides): array
    {
        $paths = TutorialMedia::query()->whereIn('guide_id', $guides)->pluck('path', 'id');
        TutorialMedia::query()->whereKey($paths->keys()->all())->delete();

        return array_values(array_filter($paths->all()));
    }

    /**
     * Save the row as it was filled; its unique index taken meanwhile is the same refusal as the form's, and a row deleted
     * meanwhile is said, never answered as saved.
     *
     * @throws ValidationException under `$field`
     * @throws ModelNotFoundException 404: deleted since it was read
     */
    private static function save(TutorialPlatform|TutorialGuide $row, string $field, string $taken): void
    {
        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::on($field, $taken);
        }
        if (!$row->wasRecentlyCreated && !$row->newQuery()->whereKey($row->id)->exists()) {
            throw (new ModelNotFoundException())->setModel($row::class, [$row->id]);
        }
    }
}

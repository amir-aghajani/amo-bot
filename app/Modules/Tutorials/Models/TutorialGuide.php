<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Models;

use App\Core\Database\StampsEachSave;
use App\Modules\Bots\Models\Concerns\BelongsToBot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One guide of a tutorial platform («آموزش»), usually a VPN app (`title`: v2rayNG), its title unique on its platform: its
 * steps (`body`), where it is installed from (`links`), its media, and the address that hands a subscription link to the
 * app (`import_url`, the mini app's «اتصال سریع»: `{link}`, `{link_encoded}` and `{name}` filled in). A `featured` one is
 * marked ⭐ «پیشنهادی».
 *
 * @property int $id
 * @property int $platform_id
 * @property string $title
 * @property string|null $emoji_id The premium emoji the bot draws for the title's leading emoji; null for none
 * @property string|null $body Telegram HTML; null for none
 * @property list<array{label: string, url: string}>|null $links Install and download places, http/https; null for none
 * @property string|null $import_url
 * @property bool $featured
 * @property bool $is_active
 * @property int $sort
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read TutorialPlatform $platform
 * @property-read Collection<int, TutorialMedia> $media
 */
class TutorialGuide extends Model
{
    use BelongsToBot;
    use StampsEachSave;

    protected $table = 'tutorial_guides';

    protected $fillable = ['platform_id', 'title', 'emoji_id', 'body', 'links', 'import_url', 'featured', 'is_active', 'sort'];

    /** @var array<string, string> */
    protected $casts = [
        'platform_id' => 'integer',
        'links' => 'array',
        'featured' => 'boolean',
        'is_active' => 'boolean',
        'sort' => 'integer',
    ];

    /**
     * The guides switched on, in their order.
     *
     * @return Builder<static>
     */
    public static function active(): Builder
    {
        return static::query()->where('is_active', true)->oldest('sort')->oldest('id');
    }

    /** The place a new guide of the platform takes: after its others. */
    public static function nextSort(int $platformId): int
    {
        return (int) static::query()->where('platform_id', $platformId)->max('sort') + 1;
    }

    /** @return BelongsTo<TutorialPlatform, $this> */
    public function platform(): BelongsTo
    {
        return $this->belongsTo(TutorialPlatform::class, 'platform_id');
    }

    /** @return HasMany<TutorialMedia, $this> Its media, in their order. */
    public function media(): HasMany
    {
        return $this->hasMany(TutorialMedia::class, 'guide_id')->orderBy('sort')->orderBy('id');
    }
}

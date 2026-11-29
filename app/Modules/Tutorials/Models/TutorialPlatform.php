<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Models;

use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Tutorials\Enums\PlatformKind;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A device customers pick under «📚 آموزش» («دستگاه»: «🤖 اندروید»), its name unique in its shop, with the guides for it —
 * usually one VPN app each. Its `note` is shown above its guides. One switched off, or with no guide switched on, is not
 * shown to customers.
 *
 * @property int $id
 * @property string $name
 * @property string|null $emoji_id The premium emoji the bot draws for the name's leading emoji (Telegram\Texts\PremiumText);
 *                                 null for none
 * @property PlatformKind $kind
 * @property string|null $note Telegram HTML; null for none
 * @property bool $is_active
 * @property int $sort
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, TutorialGuide> $guides
 */
class TutorialPlatform extends Model
{
    use BelongsToBot;

    protected $table = 'tutorial_platforms';

    protected $fillable = ['name', 'emoji_id', 'kind', 'note', 'is_active', 'sort'];

    /** @var array<string, string> */
    protected $casts = [
        'kind' => PlatformKind::class,
        'is_active' => 'boolean',
        'sort' => 'integer',
    ];

    /**
     * The platforms switched on, in the shop's order (some may have no guide switched on).
     *
     * @return Builder<static>
     */
    public static function active(): Builder
    {
        return static::query()->where('is_active', true)->oldest('sort')->oldest('id');
    }

    /** @return HasMany<TutorialGuide, $this> Its guides, in their order. */
    public function guides(): HasMany
    {
        return $this->hasMany(TutorialGuide::class, 'platform_id')->orderBy('sort')->orderBy('id');
    }
}

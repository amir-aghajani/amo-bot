<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Core\Database\StampsEachSave;
use App\Modules\Bots\Models\Concerns\BelongsToBot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A group of plans the customer picks first ("ماهانه", "اقتصادی" …), its name unique in its shop. One switched off is
 * not offered, and its plans are sold under «سایر پلن‌ها» with the uncategorised ones (PlanCategoryService::catalogue()).
 *
 * @property int $id
 * @property string $name
 * @property string|null $emoji_id The premium emoji the bot draws for the name's leading emoji (Telegram\Texts\PremiumText);
 *                                 null for none
 * @property bool $is_active
 * @property int $sort
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Plan> $plans
 */
class PlanCategory extends Model
{
    use BelongsToBot;
    use StampsEachSave;

    protected $table = 'plan_categories';

    protected $fillable = ['name', 'emoji_id', 'is_active', 'sort'];

    /** @var array<string, string> */
    protected $casts = [
        'is_active' => 'boolean',
        'sort' => 'integer',
    ];

    /**
     * Categories the customer may browse, in display order.
     *
     * @return Builder<static>
     */
    public static function active(): Builder
    {
        return static::query()->where('is_active', true)->oldest('sort')->oldest('id');
    }

    /** @return HasMany<Plan, $this> */
    public function plans(): HasMany
    {
        return $this->hasMany(Plan::class, 'category_id');
    }
}

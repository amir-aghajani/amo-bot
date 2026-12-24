<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use App\Core\Database\StampsEachSave;
use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Discounts\Models\Concerns\PlanScope;
use App\Modules\Rewards\Enums\GiftMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An offer of gifts that come with a purchase or a renewal of the plans it names («هدیه همراه خرید»): what an order made
 * while it holds is promised (Services\GiftPromises) and given (Services\OrderGifts). Every offer that holds for an order
 * gives its gifts; none takes another's place.
 *
 * @property int $id
 * @property int $bot_id
 * @property string $name What the customer reads: «هدیه نوروز»
 * @property GiftMode $mode
 * @property bool $on_purchase
 * @property bool $on_renewal
 * @property int|null $early_days A renewal's: only one made while the period in use has at least this many days left, and
 *                                that replaces no renewal ahead; null — any renewal
 * @property list<int>|null $plan_ids The plans it names one by one
 * @property list<int>|null $category_ids The plan categories it names (PlanScope::takesPlan()); with `plan_ids`, null
 *                                        for every plan
 * @property bool $first_purchase_only
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property int|null $max_uses How many orders may take it in all; null — any number
 * @property int|null $per_user How many orders of one customer may; null — any number
 * @property bool $enabled
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, GiftItem> $items
 */
class GiftOffer extends Model
{
    use BelongsToBot;
    use PlanScope;
    use StampsEachSave;

    protected $table = 'gift_offers';

    protected $fillable = [
        'name', 'mode', 'on_purchase', 'on_renewal', 'early_days', 'plan_ids', 'category_ids', 'first_purchase_only', 'starts_at', 'ends_at',
        'max_uses', 'per_user', 'enabled',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'mode' => GiftMode::class,
        'on_purchase' => 'boolean',
        'on_renewal' => 'boolean',
        'early_days' => 'integer',
        'plan_ids' => 'array',
        'category_ids' => 'array',
        'first_purchase_only' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'max_uses' => 'integer',
        'per_user' => 'integer',
        'enabled' => 'boolean',
    ];

    protected $attributes = ['mode' => 'all', 'on_purchase' => true, 'on_renewal' => false, 'first_purchase_only' => false, 'enabled' => true];

    /** Whether how many orders may take it is limited, so an unpaid one holds a use. */
    public function capped(): bool
    {
        return $this->max_uses !== null || $this->per_user !== null;
    }

    /**
     * Its gifts in the owner's order.
     *
     * @return HasMany<GiftItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(GiftItem::class)->orderBy('sort')->orderBy('id');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use App\Modules\Catalog\Models\Plan;
use App\Modules\Rewards\Enums\GiftKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One gift of an offer (Models\GiftOffer) as the owner wrote it; what it comes to for an order is a DTO\GiftLine.
 *
 * @property int $id
 * @property int $gift_offer_id
 * @property GiftKind $kind
 * @property string|null $amount Days, devices, GB (traffic), Toman (wallet, a code) — or a percent (`percent`); null for a
 *                               service
 * @property bool $percent `amount` is a percent: of the plan's traffic, of what is paid (wallet), or off an order (a code)
 * @property string|null $max_amount The most Toman a percent of what is paid, or a percent code, comes to; null: no limit
 * @property int|null $plan_id A free service's plan; null once that plan was deleted
 * @property int|null $code_days How many days a code is good for
 * @property bool $code_for_friend
 * @property int $weight Its weight in a lucky box's draw
 * @property int $sort
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read GiftOffer $offer
 * @property-read Plan|null $plan
 */
class GiftItem extends Model
{
    protected $table = 'gift_items';

    protected $fillable = ['gift_offer_id', 'kind', 'amount', 'percent', 'max_amount', 'plan_id', 'code_days', 'code_for_friend', 'weight', 'sort'];

    /** @var array<string, string> */
    protected $casts = [
        'gift_offer_id' => 'integer',
        'kind' => GiftKind::class,
        'amount' => 'decimal:2',
        'percent' => 'boolean',
        'max_amount' => 'decimal:2',
        'plan_id' => 'integer',
        'code_days' => 'integer',
        'code_for_friend' => 'boolean',
        'weight' => 'integer',
        'sort' => 'integer',
    ];

    protected $attributes = ['percent' => false, 'code_for_friend' => false, 'weight' => 1, 'sort' => 0];

    /** @return BelongsTo<GiftOffer, $this> */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(GiftOffer::class, 'gift_offer_id');
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}

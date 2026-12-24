<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Discounts\Models\DiscountCode;
use App\Modules\Orders\Models\Order;
use App\Modules\Rewards\DTO\GiftLine;
use App\Modules\Rewards\Enums\GiftKind;
use App\Modules\Rewards\Enums\GiftMode;
use App\Modules\Rewards\Enums\GiftVoid;
use App\Modules\Rewards\Enums\OrderGiftStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A gift an order was promised as it was made, and what became of it (Services\OrderGifts): fixed then, whatever its offer
 * says since. A lucky box is one row whose `kind` is null until its draw, as the order's delivery begins.
 *
 * @property int $id
 * @property int $bot_id
 * @property int $order_id
 * @property int|null $gift_offer_id
 * @property int|null $gift_item_id
 * @property string $offer_name
 * @property GiftMode $mode
 * @property GiftKind|null $kind
 * @property string|null $amount
 * @property int|null $bytes
 * @property bool $percent
 * @property string|null $max_amount
 * @property int|null $plan_id
 * @property string|null $plan_name
 * @property int|null $code_days
 * @property bool $code_for_friend
 * @property list<array<string, mixed>>|null $options What a lucky box may give (GiftLine::columns() with `weight`)
 * @property bool $capped
 * @property bool $first_only
 * @property string|null $worth
 * @property OrderGiftStatus $status
 * @property GiftVoid|null $reason
 * @property int|null $gift_order_id A free service's own order
 * @property int|null $discount_code_id
 * @property Carbon|null $given_at
 * @property Carbon|null $tried_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order $order
 * @property-read GiftOffer|null $offer
 * @property-read Plan|null $plan
 * @property-read Order|null $giftOrder
 * @property-read DiscountCode|null $discountCode
 */
class OrderGift extends Model
{
    use BelongsToBot;

    protected $table = 'order_gifts';

    protected $fillable = [
        'order_id', 'gift_offer_id', 'gift_item_id', 'offer_name', 'mode', 'kind', 'amount', 'bytes', 'percent', 'max_amount', 'plan_id', 'plan_name',
        'code_days', 'code_for_friend', 'options', 'capped', 'first_only', 'worth', 'status', 'reason', 'gift_order_id', 'discount_code_id', 'given_at',
        'tried_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'order_id' => 'integer',
        'gift_offer_id' => 'integer',
        'gift_item_id' => 'integer',
        'mode' => GiftMode::class,
        'kind' => GiftKind::class,
        'amount' => 'decimal:2',
        'bytes' => 'integer',
        'percent' => 'boolean',
        'max_amount' => 'decimal:2',
        'plan_id' => 'integer',
        'code_days' => 'integer',
        'code_for_friend' => 'boolean',
        'options' => 'array',
        'capped' => 'boolean',
        'first_only' => 'boolean',
        'worth' => 'decimal:2',
        'status' => OrderGiftStatus::class,
        'reason' => GiftVoid::class,
        'gift_order_id' => 'integer',
        'discount_code_id' => 'integer',
        'given_at' => 'datetime',
        'tried_at' => 'datetime',
    ];

    protected $attributes = ['percent' => false, 'code_for_friend' => false, 'capped' => false, 'first_only' => false, 'status' => 'promised'];

    /** What it gives; null for a lucky box not drawn yet (boxLines() says what it may be). */
    public function line(): ?GiftLine
    {
        return $this->kind === null ? null : GiftLine::of(['kind' => $this->kind->value] + $this->attributesToArray());
    }

    /**
     * What a lucky box may give, as it was promised; empty for any other gift.
     *
     * @return list<GiftLine>
     */
    public function boxLines(): array
    {
        return array_map(GiftLine::of(...), $this->options ?? []);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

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

    /** @return BelongsTo<Order, $this> */
    public function giftOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'gift_order_id');
    }

    /** @return BelongsTo<DiscountCode, $this> */
    public function discountCode(): BelongsTo
    {
        return $this->belongsTo(DiscountCode::class);
    }
}

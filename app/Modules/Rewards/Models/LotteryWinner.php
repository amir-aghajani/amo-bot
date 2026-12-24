<?php

declare(strict_types=1);

namespace App\Modules\Rewards\Models;

use App\Modules\Orders\Models\Order;
use App\Modules\Rewards\Enums\PrizeState;
use App\Modules\Rewards\Models\Concerns\SettlesOnce;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A winner of a night's draw: who won, what became of the prize (state()) and where it went (an order or a service).
 * `outcome` is what they were given, as the customer reads it — or, a prize nobody can say was given or one that was not
 * after all, PrizeState's value.
 *
 * @property int $id
 * @property int $lottery_draw_id
 * @property int $user_id
 * @property string|null $outcome
 * @property int|null $order_id
 * @property int|null $subscription_id
 * @property Carbon|null $created_at
 * @property-read LotteryDraw $draw
 * @property-read User $user
 * @property-read Order|null $order
 * @property-read Subscription|null $subscription
 */
class LotteryWinner extends Model
{
    use SettlesOnce;

    public const UPDATED_AT = null;

    protected $table = 'lottery_winners';

    protected $fillable = ['lottery_draw_id', 'user_id', 'outcome', 'order_id', 'subscription_id'];

    /** @var array<string, string> */
    protected $casts = [
        'lottery_draw_id' => 'integer',
        'user_id' => 'integer',
        'order_id' => 'integer',
        'subscription_id' => 'integer',
    ];

    public function state(): PrizeState
    {
        return match ($this->outcome) {
            PrizeState::Unsure->value => PrizeState::Unsure,
            PrizeState::NotGiven->value => PrizeState::NotGiven,
            default => PrizeState::Given,
        };
    }

    /** @return BelongsTo<LotteryDraw, $this> */
    public function draw(): BelongsTo
    {
        return $this->belongsTo(LotteryDraw::class, 'lottery_draw_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}

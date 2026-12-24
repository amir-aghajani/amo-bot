<?php

declare(strict_types=1);

namespace App\Modules\Metering\Models;

use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One charge of a «پرداخت به ازای مصرف» service: the bytes it charged for, the Toman, the price per GB, the wallet line
 * that took it and — in an agent's shop — the bytes it drew from the agent's traffic, which may be all of it (`amount` 0,
 * no wallet line). Its service may be deleted since (`subscription_id` null). A customer's charges of a month are
 * gathered into one `usage` order (Services\UsageRollup).
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $subscription_id
 * @property int|null $server_id
 * @property int $bytes
 * @property string $amount Toman
 * @property string $gb_price Toman per GB it was charged at
 * @property int|null $wallet_transaction_id
 * @property int $pool_bytes What it drew from an agent's traffic; 0 in the main shop
 * @property int|null $order_id The month's usage order that gathered it; null until then
 * @property Carbon|null $created_at
 * @property-read User $user
 * @property-read Subscription|null $subscription
 * @property-read Server|null $server
 * @property-read Order|null $order
 */
class UsageCharge extends Model
{
    use BelongsToBot;

    public const UPDATED_AT = null;

    protected $table = 'usage_charges';

    protected $fillable = ['bot_id', 'user_id', 'subscription_id', 'server_id', 'bytes', 'amount', 'gb_price', 'wallet_transaction_id', 'pool_bytes', 'order_id'];

    /** @var array<string, string> */
    protected $casts = [
        'bot_id' => 'integer',
        'user_id' => 'integer',
        'subscription_id' => 'integer',
        'server_id' => 'integer',
        'bytes' => 'integer',
        'amount' => 'decimal:2',
        'gb_price' => 'decimal:2',
        'wallet_transaction_id' => 'integer',
        'pool_bytes' => 'integer',
        'order_id' => 'integer',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}

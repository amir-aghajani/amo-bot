<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Core\Database\StampsEachSave;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Payments\Drivers\Outside\OutsideGateway;
use App\Modules\Payments\Drivers\Wallet\WalletGateway;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A way to pay offered at checkout: a gateway driver with its settings (`config`), the admin's label («کارت به کارت
 * (ملت)») and the amounts it is offered for (`min_amount`, `max_amount`; null: no bound). Several rows may share a
 * driver; a card-to-card row shows one of its cards (PaymentCard) per payment; the wallet is the built-in row every shop
 * has. Who is offered it: a customer whose account is at least `min_account_days` old (null or 0: anyone) while it is
 * switched on — but a customer on its allow list even while it is off, and never one on its block list (`rules`,
 * PaymentMethodUser).
 *
 * @property int $id
 * @property string $driver
 * @property string $label
 * @property array<string, mixed> $config
 * @property string|null $min_amount
 * @property string|null $max_amount
 * @property int|null $min_account_days
 * @property bool $enabled
 * @property int $sort
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PaymentMethod extends Model
{
    use BelongsToBot;
    use StampsEachSave;

    protected $table = 'payment_methods';

    protected $fillable = ['driver', 'label', 'config', 'min_amount', 'max_amount', 'min_account_days', 'enabled', 'sort'];

    /** @var array<string, string> */
    protected $casts = [
        'config' => 'array',
        'min_amount' => 'decimal:2',
        'max_amount' => 'decimal:2',
        'min_account_days' => 'integer',
        'enabled' => 'boolean',
        'sort' => 'integer',
    ];

    /**
     * Everything the customer may pick, in checkout order.
     *
     * @return Builder<static>
     */
    public static function enabled(): Builder
    {
        return static::query()->where('enabled', true)->oldest('sort')->oldest('id');
    }

    /** Whether the shop `$bot` — the current one or another — has its wallet switched on as a way to pay. */
    public static function walletOn(int $bot): bool
    {
        return static::query()->withoutGlobalScope(CurrentBot::SCOPE)->where(['bot_id' => $bot, 'driver' => WalletGateway::key(), 'enabled' => true])->exists();
    }

    /** The built-in wallet: it pays from the customer's balance (and an agent's credit), so it cannot charge the wallet. */
    public function isWallet(): bool
    {
        return $this->driver === WalletGateway::key();
    }

    /** The built-in outside row: money support took outside the shop for an order it made — support's alone, never offered. */
    public function isOutside(): bool
    {
        return $this->driver === OutsideGateway::key();
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasMany<PaymentMethodUser, $this> The customers on its allow list and its block list. */
    public function rules(): HasMany
    {
        return $this->hasMany(PaymentMethodUser::class);
    }

    /** @return HasMany<PaymentCard, $this> A card method's cards, in their order. */
    public function cards(): HasMany
    {
        return $this->hasMany(PaymentCard::class)->orderBy('sort')->orderBy('id');
    }
}

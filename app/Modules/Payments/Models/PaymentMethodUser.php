<?php

declare(strict_types=1);

namespace App\Modules\Payments\Models;

use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Payments\Enums\MethodRule;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A customer on one payment method's allow list or block list (MethodRule), once per method: why (`note`, «رسید جعلی»)
 * and who put them there (`created_by`, as Auth\Services\Reviewers names an actor). Goes with its method and with its
 * customer.
 *
 * @property int $id
 * @property int $payment_method_id
 * @property int $user_id
 * @property MethodRule $rule
 * @property string|null $note
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read PaymentMethod $method
 * @property-read User $user
 */
class PaymentMethodUser extends Model
{
    use BelongsToBot;

    protected $table = 'payment_method_users';

    protected $fillable = ['payment_method_id', 'user_id', 'rule', 'note', 'created_by'];

    /** @var array<string, string> */
    protected $casts = [
        'rule' => MethodRule::class,
    ];

    /** @return BelongsTo<PaymentMethod, $this> */
    public function method(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'payment_method_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}

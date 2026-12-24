<?php

declare(strict_types=1);

namespace App\Modules\Referrals\Models;

use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Referrals\Enums\AlertReason;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;

/**
 * A fake-referral alert on a referrer (Services\ReferralAlerts): why, and how many referrals there were when raised.
 * While it stands (standing()) the referrer earns no gifts; clearing it deletes the row.
 *
 * @property int $id
 * @property int $referrer_id
 * @property AlertReason $reason
 * @property int $count
 * @property Carbon|null $created_at
 * @property-read User $referrer
 */
class ReferralAlert extends Model
{
    use BelongsToBot;

    public const UPDATED_AT = null;

    protected $table = 'referral_alerts';

    protected $fillable = ['referrer_id', 'reason', 'count'];

    /** @var array<string, string> */
    protected $casts = [
        'referrer_id' => 'integer',
        'reason' => AlertReason::class,
        'count' => 'integer',
    ];

    /**
     * The alerts that stand. One that says none of the referrals bought stands no more once an import found one of them
     * had bought in the bot the shop came from (`users.bought_elsewhere_at`): it was raised without knowing. A purchase
     * made here since takes nothing back: such an alert is support's to clear.
     *
     * @return Builder<static>
     */
    public static function standing(): Builder
    {
        return static::query()->whereNot(static fn(Builder $mistaken) => $mistaken
            ->where('reason', AlertReason::Idle->value)
            ->whereExists(static fn(QueryBuilder $buyers) => $buyers->from('users as invitees')->whereColumn('invitees.referred_by', 'referral_alerts.referrer_id')->whereNotNull('invitees.bought_elsewhere_at')));
    }

    /** @return BelongsTo<User, $this> */
    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_id');
    }
}

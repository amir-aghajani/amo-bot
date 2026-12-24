<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A service's share of a grant, written when the grant is issued (or once the service came into its audience): one a
 * service (the database's rule), in the part of the server it was on then, wherever it has moved since. It outlives its
 * service, which is then passed by.
 *
 * @property int $id
 * @property int $grant_id
 * @property int $grant_part_id
 * @property int $subscription_id
 * @property Carbon|null $reached_at when its turn came, written before its panel is touched; null: still to come
 */
class GrantShare extends Model
{
    public $timestamps = false;

    protected $table = 'grant_shares';

    /** @var array<string, string> */
    protected $casts = [
        'grant_id' => 'integer',
        'grant_part_id' => 'integer',
        'subscription_id' => 'integer',
        'reached_at' => 'datetime',
    ];

    /** @return Builder<static> The part's shares whose turn is still to come. */
    public static function toCome(GrantPart $part): Builder
    {
        return static::query()->where('grant_part_id', $part->id)->whereNull('reached_at');
    }
}

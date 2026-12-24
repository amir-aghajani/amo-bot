<?php

declare(strict_types=1);

namespace App\Modules\Rates\Models;

use App\Modules\Rates\Enums\Currency;
use App\Modules\Rates\Enums\RateStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A currency's rate, the installation's (see database/schema.php): Toman per unit as decimal text, before the owner's
 * markup. Written by Services\RateUpdater alone; read through Services\ExchangeRates.
 *
 * @property Currency $currency
 * @property string|null $live_rate The last good read of its sources
 * @property string|null $pricing_rate What its prices come to Toman at
 * @property string|null $source The source the live rate came from (a rates.drivers key)
 * @property Carbon|null $fetched_at When the live rate was read (the manual rate: set)
 * @property Carbon|null $source_time When the source said it was, if it said
 * @property Carbon|null $priced_at When the pricing rate last moved
 * @property RateStatus $status Missing, Waiting, Fresh or Held
 * @property string|null $held_rate A rate the spike guard holds, or a first rate waiting for the owner
 * @property string|null $held_source
 * @property Carbon|null $held_at When the held rate dates from: when it was read, or priced by its source if earlier
 * @property string|null $last_error Why the last run read nothing new, in the owner's words
 * @property bool $held_alerted The report group was told of this hold (or this first rate waiting)
 * @property Carbon|null $held_alerted_at When it was last told of a hold: another is told only ALERT_COOLDOWN_HOURS after
 * @property bool $stale_alerted The report group was told the rate is too old
 * @property Carbon|null $updated_at
 */
class ExchangeRate extends Model
{
    public const CREATED_AT = null;

    protected $table = 'exchange_rates';

    protected $primaryKey = 'currency';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['currency', 'live_rate', 'pricing_rate', 'source', 'fetched_at', 'source_time', 'priced_at', 'status', 'held_rate', 'held_source', 'held_at', 'last_error', 'held_alerted', 'held_alerted_at', 'stale_alerted'];

    /** @var array<string, string> */
    protected $casts = [
        'currency' => Currency::class,
        'status' => RateStatus::class,
        'fetched_at' => 'datetime',
        'source_time' => 'datetime',
        'priced_at' => 'datetime',
        'held_at' => 'datetime',
        'held_alerted' => 'boolean',
        'held_alerted_at' => 'datetime',
        'stale_alerted' => 'boolean',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'missing',
        'held_alerted' => false,
        'stale_alerted' => false,
    ];
}

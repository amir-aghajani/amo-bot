<?php

declare(strict_types=1);

namespace App\Modules\Users\Models;

use App\Core\Database\StampsEachSave;
use App\Modules\Bots\Models\Concerns\BelongsToBot;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * An admin-made group of customers («گروه»: VIP, a campaign…); a customer may be in many. A group marked «همکار»
 * (`agent_pricing`) gives its customers the plans' agent prices; one `with_referrals` takes its members' referrals in
 * with them (Services\CustomerGroups).
 *
 * @property int $id
 * @property string $name
 * @property bool $agent_pricing Its customers pay plans' agent prices (User::paysAgentPrices())
 * @property bool $with_referrals A member's referrals join it too
 * @property int $sort
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read int|null $users_count
 */
class CustomerGroup extends Model
{
    use BelongsToBot;
    use StampsEachSave;

    protected $table = 'customer_groups';

    protected $fillable = ['name', 'agent_pricing', 'with_referrals', 'sort'];

    /** @var array<string, string> */
    protected $casts = ['agent_pricing' => 'boolean', 'with_referrals' => 'boolean', 'sort' => 'integer'];

    /** @return BelongsToMany<User, $this> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'customer_group_user');
    }
}

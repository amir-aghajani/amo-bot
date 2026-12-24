<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Concerns\BelongsToBot;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A record of two customers merged (Services\AccountMerger): the survivor, the merged account's former id (its row is
 * gone) and how it was signed in and named — its mobile too, which a record made before the shop kept it lacks —, how
 * much of what it owned moved, and who merged them.
 *
 * @property int $id
 * @property int $user_id The account that stayed
 * @property int $merged_user_id The merged account's number, gone since
 * @property array{telegram_id: int|null, username: string|null, email: string|null, google: bool, phone?: string|null, first_name: string|null, last_name: string|null, created_at: string|null} $merged
 * @property array<string, int> $moved How many of each thing it owned moved (AccountMerger::REFERENCES' names)
 * @property string $actor Who merged them: AccountMerger::BY_CUSTOMER, or a panel's principal
 * @property Carbon|null $created_at
 */
class AccountMerge extends Model
{
    use BelongsToBot;

    public const UPDATED_AT = null;

    protected $table = 'account_merges';

    protected $fillable = ['user_id', 'merged_user_id', 'merged', 'moved', 'actor'];

    /** @var array<string, string> */
    protected $casts = [
        'user_id' => 'integer',
        'merged_user_id' => 'integer',
        'merged' => 'array',
        'moved' => 'array',
    ];

    /** The account that stayed of the one merged away under the id `$merged`, itself merged since or not; null for none. */
    public static function survivorOf(int $merged): ?User
    {
        $id = $merged;
        do {
            // The later record is always of a merge that came after: the walk ends.
            $id = self::query()->withoutGlobalScope(CurrentBot::SCOPE)->where('merged_user_id', $id)->latest('id')->value('user_id');
            $stays = $id === null ? null : User::query()->withoutGlobalScope(CurrentBot::SCOPE)->find($id);
        } while ($id !== null && $stays === null);

        return $stays;
    }
}

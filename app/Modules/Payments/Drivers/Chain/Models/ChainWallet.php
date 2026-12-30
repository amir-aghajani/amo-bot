<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Models;

use App\Modules\Payments\Drivers\Chain\Wallet;
use App\Modules\Rates\Enums\Currency;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A wallet the shops' payments are looked for on, once for the whole installation (see database/schema.php). One reader at
 * a time (Core\Database\Lease).
 *
 * @property int $id
 * @property string $network A Network's key
 * @property Currency $coin
 * @property string $address
 * @property string $account
 * @property string $cursor Where the next read goes on from, as its network writes it
 * @property Carbon|null $read_at When the last read that came to the list's end ended
 * @property Carbon|null $read_to The moment, on the network's clock, up to which the list was then whole (Reading::$upTo)
 * @property Carbon|null $gap_until Transfers made before this moment may be missing (Reading::$gapUntil)
 * @property int $failures Reads since the last that came any further
 * @property Carbon|null $failing_from When the first of them that the network answered beside was made
 * @property Carbon|null $failed_at When the last of them was made
 */
final class ChainWallet extends Model
{
    protected $table = 'chain_wallets';

    protected $fillable = ['network', 'coin', 'address', 'account', 'cursor', 'read_at', 'read_to', 'gap_until', 'failures', 'failing_from', 'failed_at'];

    /** @var array<string, string> */
    protected $casts = [
        'coin' => Currency::class,
        'read_at' => 'datetime',
        'read_to' => 'datetime',
        'gap_until' => 'datetime',
        'failures' => 'integer',
        'failing_from' => 'datetime',
        'failed_at' => 'datetime',
        'leased_until' => 'datetime',
    ];

    public function wallet(): Wallet
    {
        return new Wallet($this->coin, $this->address, $this->account);
    }
}

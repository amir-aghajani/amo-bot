<?php

declare(strict_types=1);

namespace App\Modules\Providers\Models;

use App\Modules\Providers\DTO\PackageTerms;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The shop's copy of an inbound (or a PasarGuard group) clients are attached to (DTO\InboundInfo), refreshed by every
 * check of the server. `enabled` follows the panel — one that vanished from it stays, switched off, since services and
 * plans may still point at it; `is_selectable` is the owner opting it in for sale. On a panel that sells fixed packages
 * (Capabilities::$packages) each row is one of them, its terms in `package_*` (packageTerms()).
 *
 * @property int $id
 * @property int $server_id
 * @property string $remote_key The driver's own identifier for it (InboundInfo::$key)
 * @property string $tag
 * @property string|null $protocol vless | vmess | trojan | shadowsocks | …; null when it is not one protocol
 * @property int|null $port null when it has none of its own
 * @property string|null $remark
 * @property bool $enabled
 * @property bool $is_selectable
 * @property string|null $network Transport (tcp, ws, grpc, …)
 * @property string|null $security none | tls | reality …
 * @property int $client_count
 * @property int|null $package_bytes A package's traffic, 0 = unlimited; null on a panel without packages
 * @property int|null $package_days A package's whole days, 0 = never ends
 * @property int|null $package_ip_limit A package's devices, 0 = none kept
 * @property string|null $package_price A package's price as its panel writes it (shown to the owner, never compared)
 * @property Carbon|null $synced_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ServerInbound extends Model
{
    protected $table = 'server_inbounds';

    protected $fillable = [
        'server_id',
        'remote_key',
        'tag',
        'protocol',
        'port',
        'remark',
        'enabled',
        'is_selectable',
        'network',
        'security',
        'client_count',
        'package_bytes',
        'package_days',
        'package_ip_limit',
        'package_price',
        'synced_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'port' => 'integer',
        'enabled' => 'boolean',
        'is_selectable' => 'boolean',
        'client_count' => 'integer',
        'package_bytes' => 'integer',
        'package_days' => 'integer',
        'package_ip_limit' => 'integer',
        'synced_at' => 'datetime',
    ];

    /** The package it is, as last synced (its remark the package's title); null for an inbound that is none. */
    public function packageTerms(): ?PackageTerms
    {
        if ($this->package_bytes === null || $this->package_days === null) {
            return null;
        }

        return new PackageTerms((string) $this->remark, $this->package_bytes, $this->package_days, (int) $this->package_ip_limit, $this->package_price);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Providers\Contracts;

use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;

/**
 * A connector whose panels can do what each server's settings say, not one thing for all — «پنل سفارشی», which does
 * what its owner described; Hiddify Manager, whose configs need the user path or «آدرس اشتراک»; and Guard and
 * Eylandoo, whose rotation renews no config, so a server handing configs offers none.
 * ProviderRegistry::capabilities() asks it per server; PanelDriver::capabilities() stays what it can do at most, for
 * the add-server picker.
 */
interface ShapedPerServer extends PanelDriver
{
    /**
     * What this server's panel can do, by its settings — by the server's own attributes alone, never a clock, a shop
     * setting or another row: the registry keeps the answer while those attributes stay as they are
     * (ProviderRegistry::capabilities()).
     */
    public function capabilitiesOf(Server $server): Capabilities;

    /**
     * Why the server cannot be sold yet, in the owner's words — its settings incomplete, or not yet tried on the panel
     * (Services\ServerReadiness asks it first) —; null when nothing of the connector's own stands in the way.
     */
    public function problemOf(Server $server): ?string;
}

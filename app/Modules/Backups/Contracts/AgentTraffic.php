<?php

declare(strict_types=1);

namespace App\Modules\Backups\Contracts;

/** An agent's prepaid traffic, which a restore of their shop leaves as it is now: Agency's side of it (Backups names no agency). */
interface AgentTraffic
{
    /**
     * Draw the `$bytes` that `$services` «پرداخت به ازای مصرف» services of the shop of bot `$shop` used and their agent's
     * traffic had not given yet, as a restore leaves them out — in its transaction.
     */
    public function drawRemoved(int $shop, int $bytes, int $services): void;
}

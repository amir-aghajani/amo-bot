<?php

declare(strict_types=1);

namespace App\Modules\Providers\Contracts;

use App\Modules\Providers\Models\Server;

/**
 * A connector whose servers sell only once tried — «پنل سفارشی», whose form is the owner's own work —: by a full test run
 * that passed, or by the owner's choice to sell without one. Which of the two sells a server is shown on it; what neither
 * does is refused by problemOf().
 */
interface SoldOnceTried extends PanelDriver
{
    /** Whether a full test run of what the server holds now passed. */
    public function passed(Server $server): bool;

    /** When the server's owner chose to sell on it without one (ISO 8601), while that is what lets it sell; null otherwise. */
    public function soldUntriedSince(Server $server): ?string;
}

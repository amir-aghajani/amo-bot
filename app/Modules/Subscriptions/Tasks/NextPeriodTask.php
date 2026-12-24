<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Tasks;

use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\PanelRound;
use App\Modules\Subscriptions\Services\ProvisioningService;

/**
 * Starts the renewed periods that are due (every 10 minutes, each shop): once a queued period's `period_ends_at` has
 * passed, what remains is capped at the renewed traffic and the device limit becomes the renewal's — a period queued
 * for its devices alone (unused traffic carried) too (ProvisioningService::startNextPeriod()). A panel out of reach
 * or in backoff, or a service another change holds, is tried again on a later run — the customer keeps what they had
 * meanwhile. A service deleted since the run read it is skipped; one that breaks is logged and stops no other.
 */
final class NextPeriodTask implements Task
{
    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly Budget $budget,
        private readonly PanelRound $round,
    ) {}

    public function run(): void
    {
        $until = $this->budget->deadline();
        $due = Subscription::active()->where('period_ends_at', '<=', now())->with(['user', 'server'])->oldest('period_ends_at')->get();

        $this->round->each($due, $until, 'renewed period', function (Subscription $subscription): void {
            $this->provisioning->startNextPeriod($subscription);
        });
    }
}

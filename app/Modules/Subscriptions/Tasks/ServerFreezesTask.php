<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Tasks;

use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Subscriptions\Services\ServerFreezes;

/**
 * «توقف سرویس‌ها» no page is working on: every minute, the services of the frozen servers switched off on their panels and
 * those of a server let run again switched on, for the scheduler's share of time; a panel that was out of reach is asked
 * again. Then their customers are told.
 */
final class ServerFreezesTask implements Task
{
    public function __construct(
        private readonly ServerFreezes $freezes,
        private readonly Budget $budget,
    ) {}

    public function run(): void
    {
        $this->freezes->run($this->budget->deadline());
    }
}

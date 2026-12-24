<?php

declare(strict_types=1);

namespace App\Modules\Rates\Tasks;

use App\Core\Scheduling\Task;
use App\Modules\Rates\Services\RateUpdater;

/**
 * «به‌روزرسانی نرخ ارز»: the exchange rates read from their sources, once for the whole installation (the owner's one
 * set of rates); nothing at all while no currency is switched on. See RateUpdater.
 */
final class UpdateRatesTask implements Task
{
    public function __construct(private readonly RateUpdater $updater) {}

    public function run(): void
    {
        $this->updater->run();
    }
}

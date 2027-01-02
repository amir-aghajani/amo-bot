<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Installation;
use App\Core\Scheduling\Scheduler;
use App\Modules\Accounts\Tasks\PruneAccountsTask;
use App\Modules\Agency\Tasks\AgencyStandingTask;
use App\Modules\Backups\Tasks\SendBackupsTask;
use App\Modules\Imports\Tasks\PruneImportsTask;
use App\Modules\Metering\Tasks\MeterUsageTask;
use App\Modules\Metering\Tasks\RollupUsageTask;
use App\Modules\Orders\Tasks\ExpireOrdersTask;
use App\Modules\Orders\Tasks\ResumeDeliveriesTask;
use App\Modules\Payments\Tasks\AutoApproveReceiptsTask;
use App\Modules\Payments\Tasks\OnlinePaymentsTask;
use App\Modules\Rates\Tasks\UpdateRatesTask;
use App\Modules\Rewards\Tasks\GiveGiftsTask;
use App\Modules\Rewards\Tasks\NightlyDrawTask;
use App\Modules\Subscriptions\Tasks\AutoRenewTask;
use App\Modules\Subscriptions\Tasks\CleanupServicesTask;
use App\Modules\Subscriptions\Tasks\GrantsTask;
use App\Modules\Subscriptions\Tasks\MigrationsTask;
use App\Modules\Subscriptions\Tasks\NextPeriodTask;
use App\Modules\Subscriptions\Tasks\SendRemindersTask;
use App\Modules\Subscriptions\Tasks\ServerFreezesTask;
use App\Modules\Subscriptions\Tasks\SyncSubscriptionsTask;
use App\Modules\Support\Tasks\PruneTicketsTask;
use App\Modules\Telegram\Tasks\DailyReportTask;
use App\Modules\Telegram\Tasks\PruneUpdatesTask;
use App\Modules\Telegram\Tasks\SendBroadcastsTask;
use App\Modules\Telegram\Tasks\SendReportsTask;
use App\Modules\Updates\Tasks\CheckReleasesTask;
use Tests\DatabaseTestCase;

/**
 * The schedule (bootstrap/schedule.php) as the container builds it: every task at its interval and from its start, in the
 * order a run takes them — a shop's work in every bot's shop, the servers' work once across them, the reminders and the clean-up of
 * ended services right after the sync they read, the report groups last — and the whole of it run together on a shop
 * with something in it, no task failing.
 */
final class ShopScheduleTest extends DatabaseTestCase
{
    public function testTheShopRunsEachTaskAtItsIntervalInTheOrderARunTakesThem(): void
    {
        $tasks = array_map(static fn(array $task): array => [$task['interval'] / 60, $task['eachBot'] ? 'each shop' : 'across shops', Scheduler::clock($task['start'])], $this->service(Scheduler::class)->tasks());

        self::assertSame([
            AutoApproveReceiptsTask::class => [1, 'each shop', '00:00'],
            OnlinePaymentsTask::class => [1, 'each shop', '00:00'],
            ResumeDeliveriesTask::class => [1, 'each shop', '00:00'],
            GiveGiftsTask::class => [1, 'each shop', '00:00'],
            ExpireOrdersTask::class => [10, 'each shop', '00:00'],
            SendBroadcastsTask::class => [1, 'each shop', '00:00'],
            AutoRenewTask::class => [30, 'each shop', '00:00'],
            NextPeriodTask::class => [10, 'each shop', '00:00'],
            ServerFreezesTask::class => [1, 'across shops', '00:00'],
            GrantsTask::class => [1, 'across shops', '00:00'],
            MigrationsTask::class => [1, 'across shops', '00:00'],
            SyncSubscriptionsTask::class => [15, 'across shops', '00:05'],
            SendRemindersTask::class => [15, 'each shop', '00:05'],
            CleanupServicesTask::class => [15, 'across shops', '00:05'],
            AgencyStandingTask::class => [60, 'across shops', '00:10'],
            RollupUsageTask::class => [5, 'across shops', '00:00'],
            PruneUpdatesTask::class => [60, 'across shops', '00:25'],
            PruneAccountsTask::class => [60, 'across shops', '00:40'],
            PruneTicketsTask::class => [60, 'each shop', '00:55'],
            NightlyDrawTask::class => [10, 'each shop', '00:00'],
            SendBackupsTask::class => [24 * 60, 'each shop', '00:00'],
            PruneImportsTask::class => [24 * 60, 'across shops', '03:00'],
            DailyReportTask::class => [10, 'each shop', '00:00'],
            CheckReleasesTask::class => [24 * 60, 'across shops', '03:30'],
            UpdateRatesTask::class => [5, 'across shops', '00:00'],
            SendReportsTask::class => [1, 'each shop', '00:00'],
            MeterUsageTask::class => [1, 'across shops', '00:00'],
        ], $tasks);
    }

    public function testAForcedRunGoesThroughEveryTaskInEveryShopAndNoneFails(): void
    {
        $this->telegram();
        $this->service(Installation::class)->markInstalled();
        $server = $this->sellingServer();
        $this->buy($this->customer(['username' => 'ali']), $this->plan([], $server), $server);
        $this->agentBot();
        $scheduler = $this->service(Scheduler::class);
        $logs = $this->logs();

        $ran = $scheduler->run(force: true);

        self::assertSame(array_keys($scheduler->tasks()), $ran, 'every task, in order');
        self::assertFalse($logs->hasErrorRecords() || $logs->hasCriticalRecords(), 'no task failed: ' . implode(' | ', array_column($logs->getRecords(), 'message')));
        self::assertNotNull($server->refresh()->last_checked_at, "the sync read the server's panel");
        self::assertNotNull($scheduler->lastRunAt());
    }
}

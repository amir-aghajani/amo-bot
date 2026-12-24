<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Tasks;

use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Metering\Services\UsageRollup;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\TestAccount;
use App\Modules\Subscriptions\Services\KeptGifts;
use App\Modules\Subscriptions\Services\PanelRound;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Subscriptions\Services\ServiceCleanup;
use App\Modules\Telegram\Reports\ShopReports;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * Removes the services that are done with (every 15 minutes), in every shop that has some — an agent's bot that stopped
 * running too, since its services sit on the installation's panels — by that shop's rules (ServiceCleanup): its ended
 * services once their hours are over, while it removes them; its free tests that ended, or never connected, while it
 * cleans them up. Each is read from its panel again under its hold and removed only if its time is still up
 * (ProvisioningService::deleteIf()) — a service renewed or extended, or a test first connected, since the shop last read
 * it stays —, without a word to its customer; a test's `test_accounts` row stays, so the quota still counts it. The ended
 * services (not the tests) a shop's run removed go to its report group in one report.
 *
 * Test claims a process left when it died before its test was made are given back, and a client it made for one is taken
 * off its panel (ProvisioningService::dropUnmadeTest()). A panel out of reach or in backoff,
 * or a service another change holds, is tried on a later run; a service, a test or a shop that breaks is logged and stops
 * no other.
 */
final class CleanupServicesTask implements Task
{
    /** A test's claim this old whose test never came was left by a process that died. */
    private const STALE_CLAIM_MINUTES = 30;

    public function __construct(
        private readonly ServiceCleanup $cleanup,
        private readonly ProvisioningService $provisioning,
        private readonly KeptGifts $gifts,
        private readonly UsageRollup $rollup,
        private readonly ShopReports $reports,
        private readonly Budget $budget,
        private readonly PanelRound $round,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(): void
    {
        $now = now();
        $until = $this->budget->deadline();
        // Every shop's, whatever became of its test: the client is the owner's panel's.
        foreach ($this->gifts->due([KeptGifts::TEST]) as $test) {
            if (microtime(true) >= $until) {
                return;
            }
            try {
                $this->provisioning->dropUnmadeTest($test);
            } catch (\Throwable $e) {
                $this->logger->error('The client of a test account that was never recorded ({test}) could not be looked for: {message}', ['test' => $test->id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
        // The shops with a service over, a test service or a test claim: each probe stops at the shop's first such row.
        $shops = Bot::query()
            ->whereExists(Subscription::over(Subscription::acrossShops(), $now)->whereColumn('subscriptions.bot_id', 'bots.id'))
            ->orWhereExists(Subscription::acrossShops()->where('is_test', true)->whereColumn('subscriptions.bot_id', 'bots.id'))
            ->orWhereExists(TestAccount::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereNull('issued_at')->whereColumn('test_accounts.bot_id', 'bots.id'))
            ->orderBy('id')
            ->get();
        // The run's time shared out: each shop a slice of what is left, so one with much to remove never eats the others'.
        $left = $shops->count();
        foreach ($shops as $shop) {
            $started = microtime(true);
            if ($started >= $until) {
                return;
            }
            $slice = $started + ($until - $started) / max(1, $left--);
            try {
                CurrentBot::run($shop, fn() => $this->cleanUp($now, $slice));
            } catch (\Throwable $e) {
                $this->logger->error('The clean-up of shop #{bot} broke: {message}', ['bot' => $shop->id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /**
     * The current shop's turn: its dead test claims given back, then its services whose time to go came — the ended ones
     * it removed told its report group in one report (ShopReports::servicesCleanedUp()) — a «پرداخت به ازای مصرف» one,
     * removed only once gone from its panel, in one of its own (ShopReports::meteredCleanedUp()), its customer's month
     * gathered at once when it was their last (UsageRollup::closeFor()).
     *
     * The report is queued after the loop, each removal committed in its own transaction before it
     * (ProvisioningService::deleteIf()): a run that dies midway reports nothing of what it removed, and a database error
     * queueing the report ends the shop's turn, logged, with the removals made. Accepted: the report is news for the admins, never the
     * record — and one report per removal, queued in its transaction, would flood the topic this one sums up.
     */
    private function cleanUp(Carbon $now, float $until): void
    {
        TestAccount::query()->whereNull('issued_at')->where('created_at', '<', $now->copy()->subMinutes(self::STALE_CLAIM_MINUTES))->delete();

        $removed = [];
        $metered = [];
        $this->round->each($this->cleanup->due($now), $until, 'removal', function (Subscription $service) use ($now, &$removed, &$metered): void {
            if (!$this->provisioning->deleteIf($service, fn(Subscription $read): bool => $this->cleanup->stillDue($read, $now)) || $service->is_test) {
                return;
            }
            if ($service->metered) {
                // Its client gone from its panel: what it used is gathered at once when it was their last.
                $metered[] = $service;
                $this->rollup->closeFor($service->loadMissing('user')->user);
            } else {
                $removed[] = $service;
            }
        });
        $this->reports->servicesCleanedUp($removed);
        $this->reports->meteredCleanedUp($metered);
    }
}

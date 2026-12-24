<?php

declare(strict_types=1);

namespace App\Modules\Metering\Tasks;

use App\Core\Database\Unreachable;
use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Metering\Services\Meter;
use App\Modules\Metering\Services\MeteringSettings;
use App\Modules\Metering\Services\UsageRollup;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\PanelRound;
use App\Modules\Subscriptions\Services\ProvisioningService;
use App\Modules\Telegram\Reports\ShopReports;
use App\Modules\Users\Models\User;
use App\Support\JalaliMonth;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;

/**
 * «پرداخت به ازای مصرف»'s housekeeping, every five minutes — a probe of a few rows when there is nothing to do —, in
 * every shop that has some, an agent's bot that stopped running too (its services sit on the installation's panels): the
 * months that are over gathered into each customer's `usage` order (UsageRollup::due()), then, where the shop set «حذف
 * سرویس خاموش‌شده» and sells now, the services their customer's wallet kept switched off longer than that deleted
 * through the usual delete. A panel out of reach or a service another change holds waits for a later run; a service, a
 * customer or a shop that breaks is logged and stops no other.
 */
final class RollupUsageTask implements Task
{
    public function __construct(
        private readonly UsageRollup $rollup,
        private readonly MeteringSettings $settings,
        private readonly ProvisioningService $provisioning,
        private readonly CustomerNotifier $notifier,
        private readonly ShopReports $reports,
        private readonly Budget $budget,
        private readonly PanelRound $round,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(): void
    {
        $until = $this->budget->deadline();
        $before = JalaliMonth::now()->start;
        // The shops with a month to gather, or a metered service switched off for the balance: each probe stops at its first row.
        $shops = Bot::query()
            ->whereExists(UsageRollup::toBill(UsageCharge::query()->withoutGlobalScope(CurrentBot::SCOPE))->where('created_at', '<', $before)->whereColumn('usage_charges.bot_id', 'bots.id'))
            ->orWhereExists(Subscription::acrossShops()->where('metered', true)->whereNotNull('meter_off_at')->whereColumn('subscriptions.bot_id', 'bots.id'))
            ->orderBy('id')
            ->get();
        // The run's time shared out: each shop a slice of what is left, so one with much to catch up never eats the others'.
        $left = $shops->count();
        foreach ($shops as $shop) {
            $now = microtime(true);
            if ($now >= $until) {
                return;
            }
            $slice = $now + ($until - $now) / max(1, $left--);
            try {
                CurrentBot::run($shop, function () use ($slice): void {
                    $this->rollup->due($slice);
                    $this->deleteSwitchedOff(now(), $slice);
                });
            } catch (\Throwable $e) {
                Unreachable::rethrow($e);
                $this->logger->error('The usage housekeeping of shop #{bot} broke: {message}', ['bot' => $shop->id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /**
     * The deleted service's customer told, and its shop's report group («حذف سرویس‌ها», off for the wallet since
     * `$offSince`): a failure of either logged.
     */
    private function told(Subscription $service, int $days, ?Carbon $offSince): void
    {
        try {
            $this->notifier->usageDeleted($service, $days);
        } catch (\Throwable $e) {
            $this->logger->error('The customer of deleted service {id} was not told: {message}', ['id' => $service->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
        try {
            $this->reports->meteredRemoved($service, $days, $offSince);
        } catch (\Throwable $e) {
            $this->logger->error('The removal of service {id} was not reported: {message}', ['id' => $service->id, 'message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    /**
     * The current shop's services their customer's wallet kept switched off longer than its «حذف سرویس خاموش‌شده» days
     * (Meter::offForBalanceSince(), the wallet read afresh each time it is asked), deleted — each customer told, and the
     * shop's group —; one gone from its panel not while it would be taken back (MeteringSettings::removesAt()). Never in a
     * shop that does not sell now (an agent's, suspended): its customers cannot top up there.
     */
    private function deleteSwitchedOff(Carbon $now, float $until): void
    {
        $days = $this->settings->deleteAfterDays();
        if ($days <= 0 || !CurrentBot::get()->sellsNow()) {
            return;
        }
        $since = $now->copy()->subDays($days);
        $stop = $this->settings->stopBalance();
        $least = $this->settings->leastCharge();
        // Since when the service was off for the wallet, as last judged: what its report says.
        $offSince = null;
        $still = static function (Subscription $read) use ($now, $since, $stop, $least, &$offSince): bool {
            $customer = $read->metered ? User::query()->withoutGlobalScope(CurrentBot::SCOPE)->whereKey($read->user_id)->first() : null;
            $offSince = $customer === null ? null : Meter::offForBalanceSince($read, $customer, $stop, $least);

            return $offSince !== null && $offSince->lessThanOrEqualTo($since) && ProvisioningService::backUntil($read)?->gt($now) !== true;
        };

        $candidates = Subscription::query()->where('metered', true)->where('status', '!=', SubscriptionStatus::Disabled->value)
            ->whereNotNull('meter_off_at')->where('meter_off_at', '<=', $since)->with(['user', 'server', 'plan'])->orderBy('id')->get();
        $this->round->each($candidates, $until, 'deletion', function (Subscription $service) use ($still, $days, &$offSince): void {
            // Paused, or off for the wallet for less time: left alone, its panel not asked.
            if (!$still($service) || !$this->provisioning->deleteIf($service, $still)) {
                return;
            }
            $this->logger->info('Service {id} ({name}) was deleted: switched off for the balance over {days} days', ['id' => $service->id, 'name' => $service->remote_name, 'days' => $days]);
            $this->rollup->closeFor($service->user);
            $this->told($service, $days, $offSince);
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Tasks;

use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\PanelBalances;
use App\Modules\Providers\Services\ServerHealth;
use App\Modules\Providers\Services\ServerReadiness;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use Psr\Log\LoggerInterface;

/**
 * Keeps the shop's copy of every running service (every bot's) close to its panel, every 15 minutes: one client list per
 * server with active services (ProvisioningService::syncServer()), and per server whose services are frozen, whose clients
 * are to be off there (syncFrozen()) — and of every «پنل سفارشی» server, with services or not, the shop's account on its
 * panel (PanelBalances::read()), so one blocked there stops selling and one paid up sells again. A panel in backoff is
 * skipped — every attempt costs its connect timeout, and under bot:poll the bot waits that long — and the run stops at
 * its share of the scheduler's time, in the middle of a server whose panel is asked for each client too: the servers read
 * longest ago come first, and on each the services read longest ago, so the next runs go on with the ones it did not
 * reach. A server that breaks is logged and stops no other; one whose connector this installation does not have reads as
 * down, said once like any (ServerHealth).
 */
final class SyncSubscriptionsTask implements Task
{
    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly PanelBalances $balances,
        private readonly ProviderRegistry $providers,
        private readonly ServerHealth $health,
        private readonly Budget $budget,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(): void
    {
        $until = $this->budget->deadline();
        $servers = Server::query()
            ->whereIn('id', Subscription::active(Subscription::acrossShops())->select('server_id'))
            ->orWhereNotNull('frozen_at')
            ->orWhere('driver', CustomDriver::KEY)
            ->oldest('last_checked_at')
            ->oldest('id')
            ->get();
        foreach ($servers as $server) {
            if (Budget::now() >= $until) {
                return;
            }
            if ($server->isBackingOff()) {
                continue;
            }

            try {
                $this->read($server, $until);
            } catch (ProviderException $e) {
                $this->logger->warning('Could not sync {server}: {message}', ['server' => $server->name, 'message' => $e->getMessage()]);
            } catch (\Throwable $e) {
                $this->logger->error('The sync of {server} broke: {message}', ['server' => $server->name, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    /** @throws ProviderException when its panel cannot be asked */
    private function read(Server $server, float $until): void
    {
        if (!$this->providers->has($server->driver)) {
            $this->health->record($server, ServerReadiness::NO_CONNECTOR);

            return;
        }
        $this->provisioning->syncServer($server, $until);
        $this->provisioning->syncFrozen($server);
        if ($server->driver === CustomDriver::KEY) {
            $this->balances->read($server);
        }
    }
}

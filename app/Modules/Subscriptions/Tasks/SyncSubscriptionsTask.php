<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Tasks;

use App\Core\Scheduling\Budget;
use App\Core\Scheduling\Task;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Services\PanelBalances;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\ProvisioningService;
use Psr\Log\LoggerInterface;

/**
 * Keeps the shop's copy of every running service (every bot's) close to its panel, every 15 minutes: one client list per
 * server with active services (ProvisioningService::syncServer()) — and of every «پنل سفارشی» server, with services or
 * not, the shop's account on its panel (PanelBalances::read()), so one blocked there stops selling and one paid up sells
 * again. A panel in backoff is skipped — every attempt costs its connect timeout, and under bot:poll the bot waits that
 * long — and the run stops at its share of the scheduler's time.
 */
final class SyncSubscriptionsTask implements Task
{
    public function __construct(
        private readonly ProvisioningService $provisioning,
        private readonly PanelBalances $balances,
        private readonly Budget $budget,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(): void
    {
        $until = $this->budget->deadline();
        $servers = Server::query()
            ->whereIn('id', Subscription::active(Subscription::acrossShops())->select('server_id'))
            ->orWhere('driver', CustomDriver::KEY)
            ->oldest('id')
            ->get();
        foreach ($servers as $server) {
            if (microtime(true) >= $until) {
                return;
            }
            if ($server->isBackingOff()) {
                continue;
            }

            try {
                $this->provisioning->syncServer($server);
            } catch (ProviderException $e) {
                $this->logger->warning('Could not sync the services on {server}: {message}', ['server' => $server->name, 'message' => $e->getMessage()]);

                continue;
            }
            if ($server->driver !== CustomDriver::KEY) {
                continue;
            }
            try {
                $this->balances->read($server);
            } catch (ProviderException $e) {
                $this->logger->warning('Could not read the panel balance of {server}: {message}', ['server' => $server->name, 'message' => $e->getMessage()]);
            }
        }
    }
}

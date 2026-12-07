<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Database\Lease;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use App\Modules\Providers\Services\ServerHealth;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use Psr\Log\LoggerInterface;

/**
 * The one place a service's config links are read from its panel (ProviderInterface::configsOf()) and kept on its row
 * (`subscriptions.configs`), for a server that delivers them («تحویل سرویس», Server::delivery()). They are read when they
 * are handed over — a purchase, a move, a new link (required()) — and when the customer or support looks at the service
 * (refresh()); never by the sync, which would ask every panel for every client. Only a running service's are read: a
 * panel may give an ended or switched-off client notice configs in place of its own.
 */
final class ServiceConfigs
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly ServerHealth $health,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The service's configs read now and kept, while that is due — its server delivers configs, its connector gives them,
     * its panel is not being left alone after a failure, and it runs —; else, or when the panel fails, the ones kept
     * (null when never read). Never throws for the panel: a failure is logged and recorded as any contact.
     *
     * @return list<string>|null
     */
    public function refresh(Subscription $subscription): ?array
    {
        $server = $subscription->server;
        if (!$this->due($subscription, $server)) {
            return $subscription->configs;
        }

        // The row's last write as it stands before the panel is asked — never the model's own stamp, which a write made
        // through the query builder since it was read (the look's inspect(), a lease's steps) leaves behind.
        $stamp = $subscription->newModelQuery()->whereKey($subscription->id)->toBase()->value('updated_at');
        try {
            $configs = $this->required($server, $subscription->remote_name);
        } catch (ProviderException $e) {
            $this->logger->warning('Could not read the config links of service #{id} on server "{server}": {error}', ['id' => $subscription->id, 'server' => $server->name, 'error' => $e->getMessage()]);

            return $subscription->configs;
        }
        if ($configs === $subscription->configs) {
            return $configs;
        }

        return $this->keep($subscription, $configs, is_string($stamp) ? $stamp : null);
    }

    /**
     * The client's configs as its panel gives them now, for a delivery that hands them over at once (a new service, a
     * move's target, a new link) — the caller decides what an empty list means.
     *
     * @return list<string>
     * @throws ProviderException the panel failed, or the connector gives none (UnsupportedOperationException)
     */
    public function required(Server $server, string $name): array
    {
        try {
            $configs = $this->providers->forServer($server)->configsOf($name);
        } catch (ProviderException $e) {
            $this->health->contacted($server, $e);

            throw $e;
        }
        $this->health->contacted($server, null);

        return $configs;
    }

    /**
     * Keep configs just read on the row — only while it is still the row this read started from: the same client on the
     * same server, still running, written by nothing since the read began (`$stamp`, its `updated_at` then; a JSON column
     * is not compared, MySQL's own JSON type would never equal a string) and held by no change (Lease::whereFree(): one
     * under way writes its own when it is through, within the stamp's second too). A new link or a move that wrote its
     * own configs meanwhile wins, and the row as it is now is what the caller gets. Written as the model's cast writes
     * the column, so every write reads alike; quietly: no `updated_at` of its own, so a later write still tells.
     *
     * @param list<string> $configs
     * @return list<string>|null
     */
    private function keep(Subscription $subscription, array $configs, ?string $stamp): ?array
    {
        $query = $subscription->newModelQuery()->whereKey($subscription->id)
            ->where('server_id', $subscription->server_id)
            ->where('remote_name', $subscription->remote_name)
            ->where('status', SubscriptionStatus::Active->value);
        $query = $stamp === null ? $query->whereNull('updated_at') : $query->where('updated_at', $stamp);
        $json = $subscription->newInstance()->forceFill(['configs' => $configs])->getAttributes()['configs'];
        $kept = Lease::whereFree($query)->toBase()->update(['configs' => $json]);
        if ($kept === 1) {
            $subscription->configs = $configs;
            $subscription->syncOriginalAttribute('configs');

            return $configs;
        }
        $subscription->refresh();

        return $subscription->configs;
    }

    /** Whether the service's configs are read now (refresh()). */
    private function due(Subscription $subscription, Server $server): bool
    {
        return $server->delivery()->configs()
            && $subscription->status === SubscriptionStatus::Active
            && $this->providers->has($server->driver)
            && $this->providers->capabilities($server)->configs
            && !$server->isBackingOff();
    }
}

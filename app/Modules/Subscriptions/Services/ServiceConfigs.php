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
 * (`subscriptions.configs`). A server that delivers them («تحویل سرویس», Server::delivery()) has them read when they are
 * handed over — a purchase, a move, a new link (required()) — and when the customer or support looks at the service
 * (refresh()); one that hands the link has the configs inside it read only when the customer opens them («کانفیگ‌های
 * داخل لینک», Server::linkConfigs(): opened()). Never by the sync, which would ask every panel for every client. Only a
 * running service's are read: a panel may give an ended or switched-off client notice configs in place of its own — one
 * switched off for its wallet's balance («پرداخت به ازای مصرف»: Subscription::runs()) among them.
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

        $stamp = self::stampOf($subscription);
        $configs = $this->read($subscription, $server);
        if ($configs === null || $configs === $subscription->configs) {
            return $subscription->configs;
        }

        return $this->keep($subscription, $configs, $stamp);
    }

    /**
     * Whether the customer can open the service's configs, each with its own link and QR code: handed over by its server
     * («تحویل سرویس» کانفیگ, or the link and configs) while the service is not gone, as before — or inside the link it
     * hands (insideLink()) while its connector gives configs.
     */
    public function offered(Subscription $subscription): bool
    {
        $server = $subscription->server;
        if ($subscription->status === SubscriptionStatus::Deleted) {
            return false;
        }

        return $server->delivery()->configs()
            || ($this->insideLink($subscription) && $this->providers->has($server->driver) && $this->providers->capabilities($server)->configs);
    }

    /**
     * Whether the configs the customer opens are the ones inside the link its server hands («کانفیگ‌های داخل لینک» on,
     * the delivery handing the link but no configs) — only while the service runs and the customer holds its link (one
     * whose panel served none was handed nothing to look inside). What the screens call them, and when they are read
     * (opened()). Says nothing of the connector: offered() does.
     */
    public function insideLink(Subscription $subscription): bool
    {
        $server = $subscription->server;
        $delivery = $server->delivery();

        return $delivery->link() && !$delivery->configs() && $server->linkConfigs()
            && $subscription->status === SubscriptionStatus::Active && $subscription->runs()
            && $subscription->deliverable()->link !== null;
    }

    /**
     * The configs the customer opens now — null when they are not offered, or none could be had. Handed ones: as kept,
     * read once when none are (refresh()). Inside the link: read from the panel now — only on this ask, never on a look —
     * and kept on the row, the list as the row holds it after (keep(): a row that changed meanwhile keeps its own), so
     * what is shown is what a config picked from it is found in (kept()); the last kept when the panel fails or is being
     * left alone.
     *
     * @return non-empty-list<string>|null
     */
    public function opened(Subscription $subscription): ?array
    {
        if (!$this->offered($subscription)) {
            return null;
        }
        if (!$this->insideLink($subscription)) {
            if (($subscription->configs ?? []) === []) {
                $this->refresh($subscription);
            }

            return $this->kept($subscription);
        }

        // Read once more when the row was written while the panel was read (the page's own look, a new link): a read from
        // the row as it is then is kept — never one that began before a write it would undo. A row that is no longer this
        // client on this server running (a move, a stop: keep() refused and read it again) is read no more.
        $client = [$subscription->server_id, $subscription->remote_name];
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $server = $subscription->server;
            if ($server->isBackingOff()) {
                break;
            }
            $stamp = self::stampOf($subscription);
            $configs = $this->read($subscription, $server);
            if ($configs === null || $configs === $subscription->configs || $this->keep($subscription, $configs, $stamp) === $configs) {
                break;
            }
            // Refused with the row unwritten (another change holds it): a second read would be refused the same.
            if ($subscription->getRawOriginal('updated_at') === $stamp || [$subscription->server_id, $subscription->remote_name] !== $client || $subscription->status !== SubscriptionStatus::Active || !$subscription->runs()) {
                break;
            }
        }

        return $this->kept($subscription);
    }

    /**
     * The configs as last kept — for one picked from a list already shown (a config's screen, its QR card), without asking
     * the panel again: null when they are not offered, or none are kept.
     *
     * @return non-empty-list<string>|null
     */
    public function kept(Subscription $subscription): ?array
    {
        if (!$this->offered($subscription)) {
            return null;
        }
        $configs = array_values(array_filter($subscription->configs ?? [], is_string(...)));

        return $configs === [] ? null : $configs;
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
     * The service's configs as its panel gives them now; null when it fails, which is logged.
     *
     * @return list<string>|null
     */
    private function read(Subscription $subscription, Server $server): ?array
    {
        try {
            return $this->required($server, $subscription->remote_name);
        } catch (ProviderException $e) {
            $this->logger->warning('Could not read the config links of service #{id} on server "{server}": {error}', ['id' => $subscription->id, 'server' => $server->name, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * The row's last write as it stands before its panel is asked (keep()) — never the model's own stamp, which a write
     * made through the query builder since it was read (the look's inspect(), a lease's steps) leaves behind.
     */
    private static function stampOf(Subscription $subscription): ?string
    {
        $stamp = $subscription->newModelQuery()->whereKey($subscription->id)->toBase()->value('updated_at');

        return is_string($stamp) ? $stamp : null;
    }

    /**
     * Keep configs just read on the row — only while it is still the row this read started from: the same client on the
     * same server, still running (nor switched off for its balance), written by nothing since the read began (`$stamp`,
     * its `updated_at` then; a JSON column is not compared, MySQL's own JSON type would never equal a string) and held by
     * no change (Lease::whereFree(): one under way writes its own when it is through, within the stamp's second too). A
     * new link or a move that wrote its own configs meanwhile wins, and the row as it is now is what the caller gets.
     * Written as the model's cast writes the column, so every write reads alike; quietly: no `updated_at` of its own, so
     * a later write still tells.
     *
     * @param list<string> $configs
     * @return list<string>|null
     */
    private function keep(Subscription $subscription, array $configs, ?string $stamp): ?array
    {
        $query = $subscription->newModelQuery()->whereKey($subscription->id)
            ->where('server_id', $subscription->server_id)
            ->where('remote_name', $subscription->remote_name)
            ->where('status', SubscriptionStatus::Active->value)
            ->whereNull('meter_off_at');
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
            && $subscription->status === SubscriptionStatus::Active && $subscription->runs()
            && $this->providers->has($server->driver)
            && $this->providers->capabilities($server)->configs
            && !$server->isBackingOff();
    }
}

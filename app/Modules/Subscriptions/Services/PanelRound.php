<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Services;

use App\Core\Scheduling\Budget;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Exceptions\ServiceBusyException;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Psr\Log\LoggerInterface;

/**
 * A scheduled job's round over services whose panels it has to ask, one after another until its time is up. A panel in
 * backoff is not asked, nor one that failed once in the round — each of its services would wait out the same timeout —:
 * they wait for a later run, as does a service another change holds. One that breaks is logged and stops no other.
 */
final class PanelRound
{
    public function __construct(private readonly LoggerInterface $logger) {}

    /**
     * Give `$visit` each of `$services` (read with their `server`), in order, until `$until` (a Budget's). One its panel
     * no longer has is visited whatever its panel's state: it is only the shop's to work on.
     *
     * @param iterable<Subscription> $services
     * @param string $work What a visit does, for the log ("removal")
     * @param \Closure(Subscription): void $visit
     */
    public function each(iterable $services, float $until, string $work, \Closure $visit): void
    {
        // The servers that failed in this round: each service's copy of its server was read before that.
        $silent = [];
        foreach ($services as $service) {
            if (Budget::now() >= $until) {
                return;
            }
            $server = $service->server;
            if ($service->status !== SubscriptionStatus::Deleted && (isset($silent[$server->id]) || $server->isBackingOff())) {
                continue;
            }

            try {
                $visit($service);
            } catch (ProviderException | ServiceBusyException $e) {
                if ($e instanceof ProviderException && $e->unavailable()) {
                    $silent[$server->id] = true;
                }
                $this->logger->warning('The {work} of service {id} waits: {message}', ['work' => $work, 'id' => $service->id, 'message' => $e->getMessage()]);
            } catch (ModelNotFoundException) {
                // Deleted since the run read it.
            } catch (\Throwable $e) {
                $this->logger->error('The {work} of service {id} broke: {message}', ['work' => $work, 'id' => $service->id, 'message' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }
}

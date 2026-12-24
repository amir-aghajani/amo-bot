<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Models\Plan;
use App\Modules\Metering\Models\UsageCharge;
use App\Modules\Orders\Enums\OrderType;
use App\Modules\Orders\Models\Order;
use App\Modules\Providers\DTO\ClientInfo;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Users\Models\User;
use App\Support\Traffic;
use Tests\Fakes\FakeProvider;

/**
 * «پرداخت به ازای مصرف» for its tests: a plan the wallet pays as used, and a service on it — its row metered (made so
 * by its delivery: ProvisioningService::provision()), no quota nor term, its client on the fake panel.
 */
trait MeteredServices
{
    /**
     * A plan the wallet pays as used: 5,000 Toman a GB, no creation fee, never in renewals.
     *
     * @param array<string, mixed> $overrides
     */
    protected function usagePlan(?Server $on = null, array $overrides = []): Plan
    {
        $plan = $this->plan($overrides + [
            'name' => 'مصرفی',
            'billing' => PlanBilling::Usage,
            'gb_price' => '5000.00',
            'price' => '0.00',
            'duration_hours' => 0,
            'traffic_gb' => 0,
            'for_renewal' => false,
        ], $on);
        self::assertTrue($plan->refresh()->isUsage(), 'a plan the wallet pays as used');

        return $plan;
    }

    /**
     * A running service on `$plan` the wallet pays as used, its client on the fake panel.
     *
     * @param array<string, mixed> $overrides
     */
    protected function meteredService(User $user, Plan $plan, Server $server, string $name, array $overrides = []): Subscription
    {
        $service = $this->mirrored($this->subscription($user, $plan, $server, $name, $overrides + ['metered' => true, 'meter_gb_price' => '5000.00']));
        self::assertTrue($service->refresh()->isMetered(), 'the row is metered');

        return $service;
    }

    /** The service's client on the fake panel counts `$bytes` used in all, everything else as it is. */
    protected function clientUsed(Subscription $service, int $bytes): void
    {
        $this->panelCounts($service->server, $service->remote_name, $bytes);
    }

    /** The client `$name` on the server's fake panel counts `$bytes` used in all, everything else as it is. */
    protected function panelCounts(Server $server, string $name, int $bytes): void
    {
        $client = FakeProvider::$clients[$server->id][$name] ?? self::fail("No client {$name} on the panel.");
        FakeProvider::put($server, new ClientInfo(
            name: $client->name,
            enabled: $client->enabled,
            uploadBytes: 0,
            downloadBytes: $bytes,
            totalBytes: $client->totalBytes,
            expiry: $client->expiry,
            subscriptionUrl: $client->subscriptionUrl,
            ipLimit: $client->ipLimit,
        ));
    }

    /** A charge of the customer's an hour ago, of a metered service of theirs deleted since: not gathered yet. */
    protected function openCharge(User $user, string $amount = '5000.00'): UsageCharge
    {
        $charge = (new UsageCharge())->forceFill(['bot_id' => $user->bot_id, 'user_id' => $user->id, 'bytes' => Traffic::GIGABYTE, 'amount' => $amount, 'gb_price' => '5000.00', 'created_at' => now()->subHour()]);
        $charge->save();

        return $charge;
    }

    /** The customer's charges not gathered yet were, once their last metered service went: one usage order claims them. */
    protected function assertGathered(User $user, UsageCharge $charge): void
    {
        $usage = Order::query()->where('user_id', $user->id)->where('type', OrderType::Usage->value)->sole();
        self::assertSame($usage->id, $charge->refresh()->order_id, 'gathered into their usage order at once');
    }
}

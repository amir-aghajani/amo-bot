<?php

declare(strict_types=1);

namespace Tests\Feature\Metering;

use App\Core\Exceptions\ValidationException;
use App\Modules\Catalog\Enums\PlanBilling;
use App\Modules\Catalog\Exceptions\NoServerAvailableException;
use App\Modules\Catalog\Services\ServerSelector;
use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\DTO\Capabilities;
use App\Modules\Providers\Models\Server;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use Tests\DatabaseTestCase;
use Tests\Fakes\FakeProvider;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * A custom panel's server with «پرداخت به ازای مصرف» services on it keeps a recipe that switches a user off and on: a
 * save of one that would no longer is refused under `recipe`, saying why — any other save goes as before —; and no such
 * service moves onto a panel that cannot.
 */
final class PlansCustomServerTest extends DatabaseTestCase
{
    public function testARecipeThatWouldStopSwitchingIsRefusedWhileUsageServicesAreOnTheServer(): void
    {
        $server = Server::query()->create(['name' => 'CP', 'driver' => CustomDriver::KEY, 'base_url' => 'https://panel.example', 'meta' => ['recipe' => self::recipe(RecipeTest::marzban())]]);
        $silent = RecipeTest::marzban();
        $silent['requests']['update']['body']['json'] = '{"expire": "{{expire_unix}}", "data_limit": "{{traffic_bytes}}"}';
        $plan = $this->plan(['billing' => PlanBilling::Usage, 'gb_price' => '2500', 'price' => '0', 'duration_hours' => 0, 'traffic_gb' => 0, 'for_renewal' => false], $server);

        self::assertNull($this->saved($server, $silent), 'nothing metered on it: saved as before');

        $service = $this->subscription($this->customer(), $plan, $server, 'ali_1', ['metered' => true]);
        self::assertSame([CustomDriver::SWITCH_KEPT], $this->saved($server, $silent));
        self::assertNull($this->saved($server, RecipeTest::marzban()), 'a recipe that still switches');

        $service->forceFill(['status' => SubscriptionStatus::Deleted])->save();
        self::assertNull($this->saved($server, $silent), 'a deleted one is on no panel');
    }

    public function testAMeteredServiceWhosePlanIsGoneMovesOnlyWhereThePanelSwitchesItOff(): void
    {
        $this->fakePanel();
        $target = $this->fakeServer('هلند');
        $this->inbound($target, '1');
        $selector = $this->service(ServerSelector::class);
        self::assertCount(1, $selector->moveTarget(null, $target, metered: true));

        FakeProvider::$capabilities = new Capabilities(inbounds: true, configs: true);
        self::assertCount(1, $selector->moveTarget(null, $target), 'one by the term, as before');
        $this->expectExceptionObject(new NoServerAvailableException('«هلند»: ' . ServerSelector::USAGE_NO_SWITCH));
        $selector->moveTarget(null, $target, metered: true);
    }

    /**
     * What a save of `$server` with `$recipe` is refused with under `recipe` (CustomDriver::besideForm()); null when it
     * is not.
     *
     * @param array<string, mixed> $recipe
     * @return list<string>|null
     */
    private function saved(Server $server, array $recipe): ?array
    {
        try {
            $this->service(CustomDriver::class)->besideForm([], ['base_url' => $server->base_url, 'meta' => ['recipe' => self::recipe($recipe)]], $server);

            return null;
        } catch (ValidationException $e) {
            return $e->errors()['recipe'] ?? ['(another field)'];
        }
    }

    /**
     * `$raw` as a save keeps it, checked.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private static function recipe(array $raw): array
    {
        return Recipe::tryParse($raw)?->toArray() ?? self::fail('the recipe reads');
    }

    public function testARecipeThatWouldStopSwitchingIsRefusedWhileServicesAreFrozenOnTheServer(): void
    {
        $server = Server::query()->create(['name' => 'CP', 'driver' => CustomDriver::KEY, 'base_url' => 'https://panel.example', 'meta' => ['recipe' => self::recipe(RecipeTest::marzban())]]);
        $silent = RecipeTest::marzban();
        $silent['requests']['update']['body']['json'] = '{"expire": "{{expire_unix}}", "data_limit": "{{traffic_bytes}}"}';
        $service = $this->subscription($this->customer(), $this->plan([], $server), $server, 'ali_1');

        $server->forceFill(['frozen_at' => now()])->save();
        self::assertSame([CustomDriver::SWITCH_FROZEN], $this->saved($server, $silent));
        self::assertNull($this->saved($server, RecipeTest::marzban()), 'a recipe that still switches');

        // Let run again, its services not all switched on yet.
        $server->forceFill(['frozen_at' => null])->save();
        $service->forceFill(['status' => SubscriptionStatus::Frozen, 'frozen_at' => now()])->save();
        self::assertSame([CustomDriver::SWITCH_FROZEN], $this->saved($server, $silent));

        $service->forceFill(['status' => SubscriptionStatus::Active, 'frozen_at' => null])->save();
        self::assertNull($this->saved($server, $silent));
    }
}

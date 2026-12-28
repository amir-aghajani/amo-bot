<?php

declare(strict_types=1);

namespace Tests\Unit\Metering;

use App\Modules\Providers\Drivers\Custom\CustomDriver;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\ProviderRegistry;
use Tests\TestCase;
use Tests\Unit\Providers\Custom\RecipeTest;

/**
 * Where a «پرداخت به ازای مصرف» plan may be sold: on a panel that switches a client off and on (Capabilities::$switches)
 * — every connector the shop ships but one whose count of a client's traffic starts from zero at each switch and each
 * restart (METERLESS: what was used could not be billed), and a custom panel's server while its recipe can each way: its disable and enable
 * requests, or an update that sends the switch (`{{status}}`, `{{enabled}}`); one whose update sends neither would leave
 * the user on without a word.
 */
final class CustomPanelSwitchesTest extends TestCase
{
    /** The connectors that switch a client off and on and still claim no `switches`: wg-easy's counters start again at each switch and restart. */
    private const METERLESS = ['wg-easy'];

    public function testEveryShippedConnectorSwitchesButOneWhoseUsageCannotBeBilled(): void
    {
        $registry = $this->service(ProviderRegistry::class);
        foreach ($registry->all() as $driver) {
            $key = $driver->describe()->key;
            self::assertSame(!in_array($key, self::METERLESS, true), $driver->capabilities()->switches, $key);
        }
    }

    public function testACustomPanelSwitchesWhileItsRecipeCanEachWay(): void
    {
        $driver = $this->service(CustomDriver::class);
        $marzban = RecipeTest::marzban();
        self::assertTrue($driver->capabilitiesOf(self::server($marzban))->switches, 'its update sends {{status}}');

        $silent = $marzban;
        $silent['requests']['update']['body']['json'] = '{"expire": "{{expire_unix}}", "data_limit": "{{traffic_bytes}}"}';
        self::assertFalse($driver->capabilitiesOf(self::server($silent))->switches, 'an update that sends no switch, and no request of its own');

        $byFlag = $marzban;
        $byFlag['requests']['update']['body']['json'] = '{"expire": "{{expire_unix}}", "enabled": "{{enabled}}"}';
        self::assertTrue($driver->capabilitiesOf(self::server($byFlag))->switches, '{{enabled}} switches it too');

        $offOnly = $silent;
        $offOnly['requests']['disable'] = ['method' => 'POST', 'path' => '/api/user/{{username}}/disable', 'query' => [], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        self::assertFalse($driver->capabilitiesOf(self::server($offOnly))->switches, 'off by its own request, but never on again');

        $both = $offOnly;
        $both['requests']['enable'] = ['method' => 'POST', 'path' => '/api/user/{{username}}/enable', 'query' => [], 'headers' => [], 'body' => ['type' => 'none', 'json' => '', 'form' => []]];
        self::assertTrue($driver->capabilitiesOf(self::server($both))->switches, 'its own requests each way');

        self::assertFalse($driver->capabilitiesOf(self::server(['broken' => true]))->switches, 'a recipe that cannot be read does nothing');
    }

    public function testASwitchSentOnlyInAValueTheSwitchLeavesOutIsNoSwitch(): void
    {
        $driver = $this->service(CustomDriver::class);
        $with = static function (string $json, array $values = []): array {
            $recipe = RecipeTest::marzban();
            $recipe['requests']['update']['body']['json'] = $json;
            $recipe['values'] = $values + ($recipe['values'] ?? []);

            return $recipe;
        };

        self::assertFalse($driver->capabilitiesOf(self::server($with('{"expire": "{{expire_unix}}", "note": "{{status}} {{comment}}"}')))->switches, 'the comment the shop did not read leaves the whole value out');
        self::assertTrue($driver->capabilitiesOf(self::server($with('{"status": "{{status}}", "note": "{{comment}}"}')))->switches, 'a value of its own');
        self::assertTrue($driver->capabilitiesOf(self::server($with('{"note": "{{username}}: {{status}}"}')))->switches, 'beside what a switch sends');
        self::assertFalse($driver->capabilitiesOf(self::server($with('{"state": "{{status}}-{{traffic_bytes}}"}', ['unlimited_traffic' => 'omit'])))->switches, 'a quota of none sent by leaving the key out takes the switch with it');
        self::assertTrue($driver->capabilitiesOf(self::server($with('{"state": "{{status}}-{{traffic_bytes}}"}', ['unlimited_traffic' => 'zero'])))->switches, 'a quota of none sent as 0 does not');

        $query = RecipeTest::marzban();
        $query['requests']['update']['body']['json'] = '{"expire": "{{expire_unix}}"}';
        $query['requests']['update']['query'] = [['state', '{{status}}{{comment}}']];
        self::assertTrue($driver->capabilitiesOf(self::server($query))->switches, 'in a query parameter what was not read is only blank');
    }

    /**
     * An unsaved custom server keeping `$recipe`, read as its save would keep it.
     *
     * @param array<string, mixed> $recipe
     */
    private static function server(array $recipe): Server
    {
        $parsed = Recipe::tryParse($recipe);
        if ($recipe !== ['broken' => true]) {
            self::assertNotNull($parsed, 'the recipe reads');
        }

        return new Server(['name' => 'CP', 'driver' => 'custom', 'base_url' => 'https://panel.example', 'meta' => ['recipe' => $parsed?->toArray() ?? $recipe]]);
    }
}

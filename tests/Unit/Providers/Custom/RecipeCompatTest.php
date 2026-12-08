<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Custom;

use App\Modules\Providers\Drivers\Custom\CustomPass;
use App\Modules\Providers\Drivers\Custom\Recipe\Recipe;
use App\Modules\Providers\Enums\Delivery;
use PHPUnit\Framework\TestCase;

/**
 * A 0.12.0 recipe is read, kept and fingerprinted byte for byte as 0.12.0 did: the canonical form and the full test run's
 * fingerprints below were taken with the v0.12.0 code, before any 0.12.1 part existed — so a live server's pass still
 * holds after the upgrade.
 */
final class RecipeCompatTest extends TestCase
{
    private const ADDRESS = 'https://panel.example.com';

    /** The Marzban-like recipe of the fixtures, as 0.12.0 kept it. */
    private const MARZBAN = <<<'JSON'
        {"version":1,"auth":{"mode":"login","login":{"request":{"method":"POST","path":"/api/admin/token","query":[],"headers":[],"body":{"type":"form","json":"","form":[["username","{{username}}"],["password","{{password}}"]]}},"token_path":"access_token","send":{"in":"header","name":"Authorization","value":"Bearer {{token}}"},"minutes":60}},"names":{"min":3,"max":32,"chars":"a-zA-Z0-9_","lowercase":false},"values":{"unlimited_traffic":"zero","never_expires":"zero","on":"active","off":"disabled"},"requests":{"create":{"method":"POST","path":"/api/user","query":[],"headers":[],"body":{"type":"json","json":"{\n  \"username\": \"{{username}}\",\n  \"proxies\": {\"vless\": {}},\n  \"inbounds\": {},\n  \"expire\": \"{{expire_unix}}\",\n  \"data_limit\": \"{{traffic_bytes}}\",\n  \"data_limit_reset_strategy\": \"no_reset\",\n  \"status\": \"{{status}}\",\n  \"note\": \"{{comment}}\"\n}","form":[]}},"get":{"method":"GET","path":"/api/user/{{username}}","query":[],"headers":[],"body":{"type":"none","json":"","form":[]}},"update":{"method":"PUT","path":"/api/user/{{username}}","query":[],"headers":[],"body":{"type":"json","json":"{\"expire\": \"{{expire_unix}}\", \"data_limit\": \"{{traffic_bytes}}\", \"data_limit_reset_strategy\": \"no_reset\", \"status\": \"{{status}}\", \"note\": \"{{comment}}\"}","form":[]}},"delete":{"method":"DELETE","path":"/api/user/{{username}}","query":[],"headers":[],"body":{"type":"none","json":"","form":[]}},"reset":{"method":"POST","path":"/api/user/{{username}}/reset","query":[],"headers":[],"body":{"type":"none","json":"","form":[]}},"list":{"method":"GET","path":"/api/users","query":[["offset","0"],["limit","500"]],"headers":[],"body":{"type":"none","json":"","form":[]}},"rotate":{"method":"POST","path":"/api/user/{{username}}/revoke_sub","query":[],"headers":[],"body":{"type":"none","json":"","form":[]}},"create_on_hold":{"method":"POST","path":"/api/user","query":[],"headers":[],"body":{"type":"json","json":"{\n  \"username\": \"{{username}}\",\n  \"proxies\": {\"vless\": {}},\n  \"inbounds\": {},\n  \"data_limit\": \"{{traffic_bytes}}\",\n  \"status\": \"on_hold\",\n  \"on_hold_expire_duration\": \"{{on_hold_seconds}}\",\n  \"note\": \"{{comment}}\"\n}","form":[]}}},"user":{"root":"","many":false,"name":"username","used":{"path":"used_traffic","unit":"bytes"},"limit":{"path":"data_limit","unit":"bytes"},"expire":{"path":"expire","unit":"unix"},"on_hold":{"path":"on_hold_expire_duration","unit":"seconds"},"enabled":{"path":"status","on":["active","on_hold"]},"link":{"path":"subscription_url"},"configs":{"path":"links"},"online":{"path":"online_at","unit":"iso"}},"list":{"items":"users","total":"total"},"errors":{"not_found":{"status":[404],"path":"detail","contains":"user not found"},"taken":{"status":[409]},"message":"detail"}}
        JSON;

    /** The recipe of the local fake panel's rig, as 0.12.0 kept it. */
    private const RIG = <<<'JSON'
        {"version":1,"auth":{"mode":"login","login":{"request":{"method":"POST","path":"/api/admin/token","query":[],"headers":[],"body":{"type":"form","json":"","form":[["username","{{username}}"],["password","{{password}}"]]}},"token_path":"access_token","send":{"in":"header","name":"Authorization","value":"Bearer {{token}}"},"minutes":60}},"names":{"min":3,"max":32,"chars":"a-z0-9_","lowercase":true},"values":{"unlimited_traffic":"zero","never_expires":"zero","on":"active","off":"disabled"},"requests":{"create":{"method":"POST","path":"/api/user","query":[],"headers":[],"body":{"type":"json","json":"{\"username\": \"{{username}}\", \"expire\": \"{{expire_unix}}\", \"data_limit\": \"{{traffic_bytes}}\", \"status\": \"{{status}}\", \"note\": \"{{comment}}\"}","form":[]}},"get":{"method":"GET","path":"/api/user/{{username}}","query":[],"headers":[],"body":{"type":"none","json":"","form":[]}},"update":{"method":"PUT","path":"/api/user/{{username}}","query":[],"headers":[],"body":{"type":"json","json":"{\"expire\": \"{{expire_unix}}\", \"data_limit\": \"{{traffic_bytes}}\", \"status\": \"{{status}}\", \"note\": \"{{comment}}\"}","form":[]}},"delete":{"method":"DELETE","path":"/api/user/{{username}}","query":[],"headers":[],"body":{"type":"none","json":"","form":[]}},"reset":{"method":"POST","path":"/api/user/{{username}}/reset","query":[],"headers":[],"body":{"type":"none","json":"","form":[]}},"list":{"method":"GET","path":"/api/users","query":[],"headers":[],"body":{"type":"none","json":"","form":[]}},"rotate":{"method":"POST","path":"/api/user/{{username}}/revoke_sub","query":[],"headers":[],"body":{"type":"none","json":"","form":[]}}},"user":{"root":"","many":false,"name":"username","used":{"path":"used_traffic","unit":"bytes"},"limit":{"path":"data_limit","unit":"bytes"},"expire":{"path":"expire","unit":"unix"},"enabled":{"path":"status","on":["active"]},"link":{"path":"subscription_url","prefix":"https://sub.fake-panel.test"},"configs":{"path":"links"}},"list":{"items":"users","total":"total"},"errors":{"not_found":{"status":[404]},"taken":{"status":[409]},"message":"detail"}}
        JSON;

    public function testThe012MarzbanRecipeIsKeptAndFingerprintedAsBefore(): void
    {
        $recipe = Recipe::parse(self::fixture('custom-panel-marzban.json'));

        self::assertSame(self::MARZBAN, $recipe->canonical());
        self::assertSame('ff8e31af83504c99f8af3f730cae752bd156de44eb030cf10cfaa2b0dedb3f7e', CustomPass::fingerprint($recipe, self::ADDRESS, Delivery::Subscription));
        self::assertSame('281bc6a748b325fe5ba85e9ec5f5934a8ec61777224268054c5106604c55462e', CustomPass::fingerprint($recipe, self::ADDRESS, Delivery::Both));
        self::assertFalse($recipe->sellsPackages());
    }

    public function testThe012RigRecipeIsKeptAndFingerprintedAsBefore(): void
    {
        $recipe = Recipe::parse(self::fixture('custom-panel-0.12-rig.json'));

        self::assertSame(self::RIG, $recipe->canonical());
        self::assertSame('9c5357f34087b0635d5cfba3053836fb55657690ae8c27fe1d0ac1cde2adab7e', CustomPass::fingerprint($recipe, self::ADDRESS, Delivery::Subscription));
        self::assertSame('e0503fba5860d1d57a19a4f3d96c1af3505fbe572f5db31163aaaf1287133f8a', CustomPass::fingerprint($recipe, self::ADDRESS, Delivery::Both));
    }

    public function testEach012RecipeReadsBackAsItself(): void
    {
        foreach (['custom-panel-marzban.json' => self::MARZBAN, 'custom-panel-0.12-rig.json' => self::RIG] as $file => $canonical) {
            $recipe = Recipe::parse(self::fixture($file));

            self::assertEquals($recipe, Recipe::parse($recipe->toArray()), "{$file}: read again from what it keeps");
            self::assertSame($canonical, Recipe::parse(json_decode($canonical, true))->canonical(), "{$file}: read again from its kept text");
            self::assertSame(json_decode($canonical, true), $recipe->toArray(), "{$file}: no new part kept");
        }
    }

    /** @return array<string, mixed> */
    private static function fixture(string $file): array
    {
        $recipe = json_decode((string) file_get_contents(__DIR__ . '/../../../Fixtures/' . $file), true);
        self::assertIsArray($recipe);

        /** @var array<string, mixed> $recipe */
        return $recipe;
    }
}

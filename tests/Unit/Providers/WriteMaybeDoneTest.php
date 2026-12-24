<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Core\Drivers\Registry;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\TestCase;

/**
 * An answer to a write that is neither the panel's yes nor its no is never "not done", whatever the panel: taken so, the
 * shop would make a second client beside the first, or renew a service twice.
 */
final class WriteMaybeDoneTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, string>, string, list<mixed>}> Each connector: its key, its way in, an inbound of its, and what it reads before a create (a body, or an answer whole: a sign-in that sets a cookie) */
    public static function panels(): iterable
    {
        yield '3X-UI' => ['3x-ui', ['api_token' => 'tok-1234'], '1', []];
        yield 'PasarGuard' => ['pasarguard', ['api_token' => 'pg_key_0f8e3b2a-1c4d-4e5f-8a9b-0c1d2e3f4a5b'], '1', []];
        yield 'HMPanel' => ['hmpanel', ['api_token' => 'hmp_AbCdEfGhIjKlMnOpQrSt'], 'p1:in1', []];
        yield 'Marzban' => ['marzban', ['username' => 'admin', 'password' => 'pw'], 'VLESS', [['access_token' => 'jwt'], ['vless' => [['tag' => 'VLESS', 'protocol' => 'vless']]]]];
        yield 'Rebecca' => ['rebecca', ['api_token' => 'rk_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'], '1', []];
        yield 'Remnawave' => ['remnawave', ['api_token' => 'eyJhbGciOiJIUzI1NiJ9.eyJ1dWlkIjoiYSJ9.ssssssssssssssssssssssssssssssssssssssssss0'], '7b1c2d3e-4f50-4a6b-8c7d-8e9fa0b1c2d3', []];
        yield 'NX-Panel' => ['nxpanel', ['api_token' => 'nx_0123456789abcdef'], '3', []];
        yield 'Hiddify' => ['hiddify', ['api_token' => '3f1c2b4a-5d6e-4f70-8a9b-0c1d2e3f4a5b'], '1', [[]]];
        yield 'S-UI' => ['s-ui', ['api_token' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'], '1', [['success' => true, 'obj' => ['inbounds' => [['id' => 1, 'tag' => 'a', 'users' => []]]]]]];
        yield 'W-UI' => ['w-ui', ['api_token' => 'wui_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM'], '1', [['items' => [], 'total' => 0, 'page' => 1, 'perPage' => 200]]];
        yield 'F-UI' => ['f-ui', ['api_token' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'], '1', [['success' => true, 'obj' => ['inbounds' => [['id' => 1, 'type' => 'mieru', 'tag' => 'a', 'users' => []]]]]]];
        yield 'Guard' => ['guard', ['api_token' => 'gk_3f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a'], '3', []];
        yield 'VPN-UI' => ['vpn-ui', ['username' => 'admin', 'password' => 'pw'], '2', [new Response(200, ['Content-Type' => 'application/json', 'Set-Cookie' => 'vpn-ui=session-1; Path=/; HttpOnly'], '{"success":true,"msg":"","obj":null}'), ['success' => true, 'msg' => '', 'obj' => [['inboundId' => 2, 'protocol' => 'trojan', 'remark' => 'Trojan', 'port' => 8443, 'enable' => true, 'slot' => null, 'clientId' => '']]]]];
        yield 'Zagros' => ['zagros', ['username' => 'admin', 'password' => 'pw'], 'xray:VLESS', [['access_token' => 'jwt'], ['groups' => [['core_id' => 'xray', 'name' => 'Xray (built-in)', 'enabled' => true, 'inbounds' => [['tag' => 'VLESS', 'protocol' => 'vless']]]], 'restricted' => false]]];
    }

    /**
     * A success in JSON of another shape — a release that answers the route anew —, and a gateway in front of the panel
     * giving up in JSON of its own, on a create the panel may have finished.
     *
     * @param array<string, string> $wayIn
     * @param list<mixed> $before
     */
    #[DataProvider('panels')]
    public function testACreateAnsweredInNoneOfThePanelsWordsMayHaveBeenDone(string $driver, array $wayIn, string $inbound, array $before): void
    {
        $answers = [
            'a success of another shape' => new Response(200, ['Content-Type' => 'application/json'], '{"status":"ok"}'),
            'one cut short' => new Response(200, ['Content-Type' => 'application/json'], '{"status":"o'),
            'a gateway that gave up' => new Response(504, ['Content-Type' => 'application/json'], '{"error":"gateway timeout","status":504}'),
            'and one that only says so' => new Response(504, ['Content-Type' => 'application/json'], '{"status":504}'),
        ];
        foreach ($answers as $case => $answer) {
            $panel = new FakePanel();
            $panel->raw(...array_map(static fn(mixed $body): Response => $body instanceof Response ? $body : new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body)), $before));
            // Those that look at what a write left find the same answer again.
            $panel->raw($answer, $answer, $answer);

            try {
                $this->connected($driver, $wayIn, $panel)->createClient([$inbound], new ClientSpec('ali_1'));
                self::fail("{$case}: no client was answered");
            } catch (ProviderException $e) {
                self::assertTrue($e->mayHaveBeenDone(), "{$case}: {$e->getMessage()}");
            }
        }
    }

    /** @param array<string, string> $wayIn */
    private function connected(string $driver, array $wayIn, FakePanel $panel): ProviderInterface
    {
        $drivers = $this->app()->container()->get('panel.drivers');
        self::assertInstanceOf(Registry::class, $drivers);
        $connector = $drivers->get($driver);
        self::assertInstanceOf(PanelDriver::class, $connector);
        $server = new Server(['name' => 'P', 'driver' => $driver, 'base_url' => 'https://panel.example/AdminPath', 'meta' => ['subscription_url' => 'https://sub.example.com/sub']] + $wayIn);

        return $connector->connect($server, new PanelHttp($panel->client(), new NullLogger()));
    }
}

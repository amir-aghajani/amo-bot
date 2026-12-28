<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Core\Drivers\Registry;
use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Drivers\Ibsng\Method;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\Support\CoversEveryConnector;
use Tests\Support\FakePanel;
use Tests\TestCase;
use Tests\Unit\Providers\Ibsng\IbsngAnswers;

/**
 * An answer to a write that is neither the panel's yes nor its no is never "not done", whatever the panel: taken so, the
 * shop would make a second client beside the first, or renew a service twice.
 */
final class WriteMaybeDoneTest extends TestCase
{
    use CoversEveryConnector;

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
        yield 'Marzneshin' => ['marzneshin', ['username' => 'admin', 'password' => 'pw'], '1', [['access_token' => 'jwt']]];
        yield 'Eylandoo' => ['eylandoo', ['api_token' => 'y0ur_s3cur3_ap1_k3y_h3r3'], 'openvpn', [['success' => true, 'total_users' => 1, 'allowed_resources' => ['nodes' => [], 'wg_instances' => [], 'singbox_inbounds' => []]]]];
        // Its tunnels, what the customers' files are to say, and that nobody has the name.
        yield 'WGDashboard' => ['wgdashboard', ['api_token' => 'kZ8vQ2mT5xR1nB7yL4cW9dF3gH6jP0sA_uE-iOaVtXk'], 'wg0', [['status' => true, 'message' => null, 'data' => [['Name' => 'wg0', 'Protocol' => 'wg', 'Status' => true]]], ['status' => true, 'message' => null, 'data' => ['Peers' => ['remote_endpoint' => 'vpn.example.com', 'peer_mtu' => '1420', 'peer_endpoint_allowed_ip' => '0.0.0.0/0']]], ['status' => true, 'message' => null, 'data' => ['configurationInfo' => [], 'configurationPeers' => [], 'configurationRestrictedPeers' => []]]]];
        // That nobody has the name, and that its network has an address left.
        yield 'wg-easy' => ['wg-easy', ['username' => 'admin', 'password' => 'pw'], '1', [[], ['name' => 'wg0', 'ipv4Cidr' => '10.8.0.0/24', 'ipv6Cidr' => 'fdcc:ad94:bacf:61a4::cafe:0/112'], []]];
        yield 'X-Panel' => ['x-panel', ['api_token' => '1767000000ABCDEFGH1234567'], '1', []];
        // Its group, its charge's rules, and that nobody has the name.
        yield 'IBSng' => ['ibsng', ['username' => 'shop', 'password' => 'S3cret-pass'], '30d', [new Response(200, ['Content-Type' => 'text/xml'], '<methodResponse><params><param><value><struct><member><name>group_name</name><value><string>30d</string></value></member><member><name>attrs</name><value><struct><member><name>normal_charge</name><value><string>Free</string></value></member></struct></value></member></struct></value></param></params></methodResponse>'), new Response(200, ['Content-Type' => 'text/xml'], '<methodResponse><params><param><value><array><data><value><struct><member><name>cpm</name><value><double>0.0</double></value></member><member><name>cpk</name><value><double>0.0</double></value></member><member><name>assumed_kps</name><value><int>12800</int></value></member></struct></value></data></array></value></param></params></methodResponse>'), new Response(200, ['Content-Type' => 'text/xml'], '<methodResponse><fault><value><struct><member><name>faultCode</name><value><int>1</int></value></member><member><name>faultString</name><value><string>NORMAL_USERNAME_DOESNT_EXISTS|User with Internet username ali_1 does not exists</string></value></member></struct></value></fault></methodResponse>')]];
    }

    public function testEveryConnectorIsAmongThem(): void
    {
        $this->assertCoversEveryConnector(array_column(iterator_to_array(self::panels()), 0), ['custom' => 'its recipe says what an answer means (CustomProviderTest)']);
    }

    /**
     * A success of another shape in the panel's own format (JSON; IBSng's XML-RPC) — a release that answers the route anew
     * —, and a gateway in front of the panel giving up in JSON of its own, on a create the panel may have finished.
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
        if ($driver === 'ibsng') {
            $answers['a success of another shape'] = IbsngAnswers::ok(['status' => 'ok']);
            $answers['one cut short'] = new Response(200, ['Content-Type' => 'text/xml'], '<?xml version="1.0"?><methodResponse><params><param><value><arr');
        }
        $connector = $this->connector($driver);
        foreach ($answers as $case => $answer) {
            $panel = new FakePanel();
            $panel->raw(...array_map(static fn(mixed $body): Response => $body instanceof Response ? $body : new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body)), $before));
            // Those that look at what a write left find the same answer again.
            $panel->raw($answer, $answer, $answer);

            try {
                $connector->connect(self::server($driver, $wayIn), new PanelHttp($panel->client(), new NullLogger()))->createClient([$inbound], new ClientSpec($connector->capabilities()->names->fit('ali_1')));
                self::fail("{$case}: no client was answered");
            } catch (ProviderException $e) {
                self::assertTrue($e->mayHaveBeenDone(), "{$case}: {$e->getMessage()}");
            }
            self::assertStringStartsNotWith('GET ', $panel->calls()[count($before)] ?? 'GET nothing', "{$case}: the answer was the create's, after the reads before it");
            if ($driver === 'ibsng') {
                // Its every call is a POST to one address: the method says which this was.
                self::assertSame(Method::AddUsers->value, IbsngAnswers::called($panel->request(count($before)))[0], $case);
            }
        }
    }

    private function connector(string $driver): PanelDriver
    {
        $drivers = $this->app()->container()->get('panel.drivers');
        self::assertInstanceOf(Registry::class, $drivers);
        $connector = $drivers->get($driver);
        self::assertInstanceOf(PanelDriver::class, $connector);

        return $connector;
    }

    /** @param array<string, string> $wayIn */
    private static function server(string $driver, array $wayIn): Server
    {
        return new Server(['name' => 'P', 'driver' => $driver, 'base_url' => 'https://panel.example/AdminPath', 'meta' => ['subscription_url' => 'https://sub.example.com/sub']] + $wayIn);
    }
}

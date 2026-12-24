<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Wui;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Wui\WuiApiException;
use App\Modules\Providers\Drivers\Wui\WuiClient;
use App\Modules\Providers\Drivers\Wui\WuiProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\Support\PanelDescription;

/**
 * Every request the W-UI connector sends — each ProviderInterface method's — is an operation of the description written
 * from the panel's reference and source (tests/Fixtures/w-ui-openapi.json, W-UI 3.4.3's: the panel publishes none): that
 * method and path, only documented query parameters, a body only where one is taken, with documented fields alone — the
 * panel refuses any other — whose values fit their schemas, and the token on every call. Every answer the cases queue
 * fits what the operation answers, so the connector is tried on what the panel says, not on what a test wished. A
 * reflection guard keeps a case per ProviderInterface method.
 */
final class WuiContractTest extends TestCase
{
    /** The panel's secret path: every request goes under it. */
    private const BASE_PATH = '/k3x9';

    private const OWNER = 'wui_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM';
    private const OPERATOR = 'wuo_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM';
    private const TOKEN = 'k9Zt3XvQm1Lr8Yw2Ns6Pb0Hd4Gf7Jc5A';
    private const DEADLINE = '2027-01-23T12:00:00Z';

    private FakePanel $panel;

    protected function setUp(): void
    {
        Carbon::setTestNow('2026-12-24 12:00:00 UTC');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    /**
     * @return iterable<string, array{0: \Closure(ProviderInterface): mixed, 1: list<Response>, 2: list<string>, 3?: string}> The call, the panel's answers, the requests it sends, and the token where it is an operator's
     */
    public static function calls(): iterable
    {
        $waiting = new ClientSpec('amir_1', 1 << 30, Expiry::afterFirstUse(86_400), 2, 42, '42 | amir');
        $fixed = new ClientSpec('amir_1', 0, Expiry::at(new \DateTimeImmutable(self::DEADLINE)), comment: '42 | amir', enabled: false);
        $never = new ClientSpec('amir_1');
        $waits = ['quotaBytes' => 1 << 30, 'deviceLimit' => 2, 'startOnFirstUse' => true, 'durationDays' => 1, 'telegramId' => 42];
        $none = self::page([]);
        $found = self::page([self::customer(['usedBytes' => 5])]);
        $link = self::json(['link' => 'http://vpn.test:2053/subscribe/' . self::TOKEN, 'token' => self::TOKEN, 'enabled' => true]);
        $meta = self::json(['version' => 'v3.4.3', 'protocols' => ['openvpn', 'wireguard'], 'locales' => ['en', 'fa'], 'defaultLocale' => 'en', 'enforcementActive' => true, 'shapingActive' => true]);
        $rotated = self::json(['rotated' => 1, 'link' => 'http://vpn.test:2053/subscribe/' . self::TOKEN, 'token' => self::TOKEN]);
        $userLink = self::json(['user' => 1, 'device' => 'user-1', 'token' => 'AnotherToken-1', 'link' => 'http://vpn.test:2053/subscribe/AnotherToken-1', 'tunnels' => ['wg0'], 'upBytes' => 0, 'downBytes' => 0, 'lastOnline' => null]);
        $list = 'GET /api/clients';
        $read = 'GET /api/clients/7/subscription';
        $settings = self::json(['enabled' => true, 'path' => '/subscribe/', 'host' => '', 'title' => 'W-UI', 'updateHours' => 1, 'reverseProxyUri' => '', 'listen' => '', 'port' => 0, 'certFile' => '', 'keyFile' => '', 'encode' => false, 'supportUrl' => '', 'profileUrl' => '', 'announce' => '', 'template' => 'classic']);

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), [$meta, $none], ['GET /api/meta', $list]];
        yield 'status' => [static fn(ProviderInterface $p) => $p->status(), [self::json(self::overview())], ['GET /api/overview/full']];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [self::json(self::tunnels())], ['GET /api/interfaces']];
        yield 'listInbounds (an operator\'s)' => [static fn(ProviderInterface $p) => $p->listInbounds(), [self::json([['id' => 1, 'name' => 'wg0', 'protocol' => 'wireguard', 'status' => 'up', 'clients' => 3, 'online' => 1]]), self::json(self::tunnels())], ['GET /api/operator/servers', 'GET /api/interfaces'], self::OPERATOR];
        yield 'servesSubscriptions' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [$settings], ['GET /api/subscription']];
        yield 'servesSubscriptions (an operator\'s)' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [$found, $link], [$list, $read], self::OPERATOR];
        yield 'createClient (a term from the first connection)' => [static fn(ProviderInterface $p) => $p->createClient(['1', '2'], $waiting), [$none, self::json(self::customer($waits), 201), $found, $link], [$list, 'POST /api/clients', $list, $read]];
        yield 'createClient (a deadline, switched off)' => [static fn(ProviderInterface $p) => $p->createClient(['1'], $fixed), [$none, self::json(self::customer(['expiresAt' => self::DEADLINE, 'status' => 'disabled']), 201), $found, $link], [$list, 'POST /api/clients', $list, $read]];
        yield 'createClient (made with another end, taken back)' => [
            static function (ProviderInterface $p) use ($fixed): void {
                try {
                    $p->createClient(['1'], $fixed);
                } catch (WuiApiException) {
                    // The refusal the case is about: what is checked here is the delete it sent first.
                }
            },
            [$none, self::json(self::customer(), 201), new Response(204)],
            [$list, 'POST /api/clients', 'DELETE /api/clients/7'],
        ];
        yield 'updateClient (waiting)' => [static fn(ProviderInterface $p) => $p->updateClient($waiting), [$found, self::json(self::customer($waits)), $link], [$list, 'PATCH /api/clients/7', $read]];
        yield 'updateClient (switched off)' => [static fn(ProviderInterface $p) => $p->updateClient($fixed), [$found, self::json(self::customer(['expiresAt' => self::DEADLINE, 'status' => 'disabled'])), $link], [$list, 'PATCH /api/clients/7', $read]];
        yield 'updateClient (endless)' => [static fn(ProviderInterface $p) => $p->updateClient($never), [self::page([self::customer(['telegramId' => 42, 'deviceLimit' => 2, 'expiresAt' => self::DEADLINE])]), self::json(self::customer()), $link], [$list, 'PATCH /api/clients/7', $read]];
        yield 'rotateClientCredentials' => [static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'), [$found, $link, $rotated, $userLink], [$list, $read, 'POST /api/clients/7/rotate-keys', 'POST /api/clients/7/subscription/users/1/rotate']];
        yield 'rotateClientCredentials (a plan for two)' => [
            static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'),
            [self::page([self::customer(['accounts' => [self::file(11, 'user-1'), self::file(12, 'user-2')]])]), $link, $rotated, $userLink, $userLink],
            [$list, $read, 'POST /api/clients/7/rotate-keys', 'POST /api/clients/7/subscription/users/1/rotate', 'POST /api/clients/7/subscription/users/2/rotate'],
        ];
        yield 'rotateClientCredentials (an Xray file)' => [
            static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'),
            [self::page([self::customer(['accounts' => [array_diff_key(self::file(11), ['publicKey' => true])]])]), $link, self::json(self::tunnels()), $rotated, self::json([self::file(21, 'user-2')], 201), new Response(204)],
            [$list, $read, 'GET /api/interfaces', 'POST /api/clients/7/rotate-keys', 'POST /api/clients/7/devices', 'DELETE /api/devices/11'],
        ];
        yield 'rotateClientCredentials (an IKEv2 file)' => [
            static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'),
            [self::page([self::customer(['accounts' => [['username' => 's7-device-1', 'interfaceId' => 4] + array_diff_key(self::file(11), ['publicKey' => true])]])]), $link, self::json([...self::tunnels(), ['id' => 4, 'name' => 'ike', 'protocol' => 'ikev2'] + self::tunnels()[0]]), $rotated, self::json([self::file(21, 'user-2')], 201), new Response(204)],
            [$list, $read, 'GET /api/interfaces', 'POST /api/clients/7/rotate-keys', 'POST /api/clients/7/devices', 'DELETE /api/devices/11'],
        ];
        yield 'rotateClientCredentials (no file)' => [static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'), [self::page([self::customer(['accounts' => []])]), $link, self::json(['link' => 'http://vpn.test:2053/subscribe/' . self::TOKEN, 'token' => self::TOKEN])], [$list, $read, 'POST /api/clients/7/subscription/rotate']];
        yield 'setClientEnabled' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [$found, self::json(self::customer(['status' => 'disabled']))], [$list, 'PATCH /api/clients/7']];
        yield 'deleteClient' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [$found, new Response(204)], [$list, 'DELETE /api/clients/7']];
        yield 'deleteClient (brought in from a node, switched off first)' => [
            static function (ProviderInterface $p): void {
                try {
                    $p->deleteClient('amir_1');
                } catch (WuiApiException) {
                    // Not deleted yet: what is checked here is the switch-off it sent.
                }
            },
            [self::page([self::customer(['accounts' => [['adopted' => 'alice@node'] + self::file(11)]])]), self::json(self::customer(['status' => 'disabled']))],
            [$list, 'PATCH /api/clients/7'],
        ];
        yield 'deleteClient (brought in from a node, off there)' => [
            static fn(ProviderInterface $p) => $p->deleteClient('amir_1'),
            [self::page([self::customer(['status' => 'disabled', 'updatedAt' => '2026-12-20T00:00:00Z', 'accounts' => [['adopted' => 'alice@node', 'nodeId' => 3] + self::file(11)]])]), self::json([['id' => 3, 'name' => 'frankfurt', 'kind' => 'xui', 'enabled' => true, 'reachable' => true, 'lastSeenAt' => '2026-12-24T11:59:45.5Z']]), new Response(204)],
            [$list, 'GET /api/nodes', 'DELETE /api/clients/7'],
        ];
        yield 'findClient (known by its id)' => [
            static function (ProviderInterface $p): void {
                $p->findClient('amir_1');
                $p->findClient('amir_1');
            },
            [$found, $link, self::json(self::customer())],
            [$list, $read, 'GET /api/clients/7'],
        ];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient('amir_1', presence: true), [$found, $link], [$list, $read]];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [$found, $link], [$list, $read]];
        yield 'findClientByLink' => [static fn(ProviderInterface $p) => $p->findClientByLink(ClientLink::find('https://vpn.test/subscribe/' . self::TOKEN) ?? self::fail('no link')), [$found, $link], [$list, $read]];
        yield 'configsOf' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [$found, new Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], base64_encode('wireguard://key@vpn.test:51820?publickey=pub#wg0'))], [$list, 'GET /api/clients/7/configs']];
        yield 'configsOf (none of its files a link)' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [$found, self::json(['error' => 'Nothing on this subscription has a link a proxy app imports: amir_1', 'code' => 'notFound'], 404)], [$list, 'GET /api/clients/7/configs']];
        yield 'resetClientTraffic' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [$found, self::json(self::customer())], [$list, 'POST /api/clients/7/reset']];
    }

    /**
     * @param \Closure(ProviderInterface): mixed $call
     * @param list<Response> $answers
     * @param list<string> $expected
     */
    #[DataProvider('calls')]
    public function testEveryCallIsAnOperationThePanelDescribes(\Closure $call, array $answers, array $expected, string $token = self::OWNER): void
    {
        $this->panel = new FakePanel();
        $this->panel->raw(...$answers);
        $connection = new PanelConnection('https://vpn.test:2053' . self::BASE_PATH);
        $call(new WuiProvider(new WuiClient(new PanelHttp($this->panel->client(), new NullLogger()), $connection, new PanelCredentials(AuthMode::Token, token: $token)), $connection));

        self::assertSame($expected, array_map(static fn(string $sent): string => str_replace(' ' . self::BASE_PATH . '/', ' /', $sent), $this->panel->calls()));
        foreach ($this->panel->history as $i => $entry) {
            self::assertSame("Bearer {$token}", $entry['request']->getHeaderLine('Authorization'));
            self::assertDocumented($entry['request'], $answers[$i]);
        }
    }

    public function testEveryProviderMethodHasACase(): void
    {
        $covered = array_unique(array_map(static fn(string $case): string => (string) strtok($case, ' '), array_keys(iterator_to_array(self::calls()))));
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(ProviderInterface::class))->getMethods());

        self::assertEqualsCanonicalizing($methods, array_values($covered), 'a ProviderInterface method without a contract case, or a case for one that is gone');
    }

    /** Nothing described is left without a caller: a description of routes the shop never asks would prove nothing. */
    public function testEveryOperationDescribedIsOneTheConnectorCalls(): void
    {
        $api = PanelDescription::of('w-ui');
        $called = [];
        foreach (self::calls() as $case) {
            foreach ($case[2] as $request) {
                [$method, $path] = explode(' ', $request, 2);
                $called["{$method} {$api->operation($method, $path)[0]}"] = true;
            }
        }

        self::assertEqualsCanonicalizing($api->operations(), array_keys($called));
        self::assertSame('3.4.3', $api->spec['info']['version'], 'the release the connector was written from');
    }

    /**
     * The request is an operation of the description, with the query and body the description gives it, and the answer
     * queued for it fits what the operation answers.
     */
    private static function assertDocumented(RequestInterface $request, Response $answer): void
    {
        $method = $request->getMethod();
        self::assertStringStartsWith(self::BASE_PATH . '/', $request->getUri()->getPath(), 'every request goes under the panel\'s address');
        $path = substr($request->getUri()->getPath(), strlen(self::BASE_PATH));

        $api = PanelDescription::of('w-ui');
        [$template, $operation] = $api->operation($method, $path);
        self::assertNotNull($operation, "{$method} {$path} is not in the panel's description");
        $key = "{$method} {$template}";
        self::assertNull($misfit = $api->misaddressed($template, $operation, $path, $request->getUri()->getQuery()), "{$key}: {$misfit}");

        $described = $operation['responses'][(string) $answer->getStatusCode()] ?? null;
        self::assertIsArray($described, "{$key}: the answer queued is one the description gives it");
        $body = (string) $answer->getBody();
        $type = (string) array_key_first($described['content'] ?? []);
        if ($type === '') {
            self::assertSame('', $body, "{$key} answers no body");
        } else {
            self::assertStringStartsWith($type, $answer->getHeaderLine('Content-Type'), "{$key} answers {$type}");
            self::assertNull($misfit = $api->misfit($type === 'application/json' ? json_decode($body, true) : $body, $described['content'][$type]['schema'], 'the answer'), "{$key}: {$misfit}");
        }

        $sent = (string) $request->getBody();
        $schema = $operation['requestBody']['content']['application/json']['schema'] ?? null;
        if ($schema === null) {
            self::assertSame('', $sent, "{$key} takes no body");

            return;
        }
        self::assertStringStartsWith('application/json', $request->getHeaderLine('Content-Type'));
        self::assertNull($misfit = $api->misfit(json_decode($sent, true), $schema, 'body', request: true), "{$key}: {$misfit}");
    }

    /**
     * A customer as W-UI answers one: active, endless, unlimited, with one WireGuard file.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function customer(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7,
            'name' => 'amir_1',
            'note' => '',
            'protocol' => 'wireguard',
            'ownerId' => 0,
            'adminId' => 0,
            'group' => '',
            'groups' => [],
            'telegramId' => 0,
            'baleId' => 0,
            'quotaBytes' => 0,
            'usedBytes' => 0,
            'upBytes' => 0,
            'downBytes' => 0,
            'expiresAt' => null,
            'startOnFirstUse' => false,
            'durationDays' => 0,
            'durationHours' => 0,
            'activatedAt' => null,
            'deviceLimit' => 0,
            'onlineNow' => 0,
            'speed' => null,
            'rateBitsPerSec' => 0,
            'resetCycle' => 'none',
            'lastResetAt' => null,
            'status' => 'active',
            'subId' => self::TOKEN,
            'accounts' => [self::file(11)],
            'createdAt' => '2026-12-24T11:59:59.123456789Z',
            'updatedAt' => '2026-12-24T11:59:59.123456789Z',
        ];
    }

    /** @return array<string, mixed> */
    private static function file(int $id, string $user = 'device-1'): array
    {
        return ['id' => $id, 'clientId' => 7, 'interfaceId' => 1, 'nodeId' => 1, 'deviceName' => $user, 'ip' => '10.66.0.2', 'publicKey' => 'cHVibGljLWtleQ==', 'online' => false, 'enabled' => true, 'upBytes' => 0, 'downBytes' => 0, 'lastHandshake' => null, 'lastEndpoint' => '', 'lastSeenAt' => null];
    }

    /** @return list<array<string, mixed>> */
    private static function tunnels(): array
    {
        $tunnel = ['nodeId' => 1, 'enabled' => true, 'listenPort' => 51820, 'mode' => 'standard', 'overCapacity' => false, 'expired' => false, 'clients' => 3, 'nodeName' => 'local', 'nodeLocal' => true, 'nodeUp' => true, 'running' => true];

        return [
            ['id' => 1, 'name' => 'wg0', 'protocol' => 'wireguard'] + $tunnel,
            ['id' => 2, 'name' => 'reality', 'protocol' => 'xray-native', 'xray' => ['variant' => 'vless', 'transport' => 'tcp', 'security' => 'reality']] + $tunnel,
            ['id' => 3, 'name' => 'de', 'protocol' => 'xray', 'xui' => ['kind' => 'trojan', 'network' => 'ws', 'security' => 'tls', 'enabled' => true, 'customers' => true]] + $tunnel,
        ];
    }

    /** @return array<string, mixed> */
    private static function overview(): array
    {
        $usage = ['used' => 2, 'total' => 8, 'percent' => 25];

        return [
            'system' => ['cpu' => ['percent' => 1.5, 'cores' => 2, 'model' => 'x'], 'memory' => $usage, 'swap' => $usage, 'disk' => $usage, 'host' => ['uptimeSec' => 60], 'network' => ['tcpConns' => 4, 'udpConns' => 2]],
            'panel' => ['version' => 'v3.4.3', 'enforcementActive' => true],
            'clients' => ['clients' => 1, 'active' => 1],
            'interfaces' => self::tunnels(),
        ];
    }

    /** @param list<array<string, mixed>> $customers */
    private static function page(array $customers): Response
    {
        return self::json(['items' => $customers, 'total' => count($customers), 'page' => 1, 'perPage' => 200]);
    }

    private static function json(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json; charset=utf-8'], (string) json_encode($body));
    }
}

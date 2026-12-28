<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\WgEasy;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\WgEasy\WgEasyClient;
use App\Modules\Providers\Drivers\WgEasy\WgEasyProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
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
 * Every request the wg-easy connector sends — each ProviderInterface method's — is an operation of the description
 * written from the panel's source (tests/Fixtures/wg-easy-openapi.json, wg-easy 15.5.0's; it says which words are its
 * unreleased master's): that method and path, only described query parameters, a body only where one is taken, with every
 * field a client's update wants, of its type. Every answer the cases queue fits the schema the description gives the
 * operation. A reflection guard keeps a case per ProviderInterface method.
 */
final class WgEasyContractTest extends TestCase
{
    /** A reverse proxy's path in front of the panel: every request goes under it. */
    private const BASE_PATH = '/wg';

    private const NOW = '2026-12-28 12:00:00 UTC';

    /** A day from NOW, as the panel writes a moment. */
    private const TOMORROW = '2026-12-29T12:00:00.000Z';

    private const FILE = "[Interface]\nPrivateKey = AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=\nAddress = 10.8.0.2/32\nMTU = 1420\n\n[Peer]\nPublicKey = BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBA=\nEndpoint = vpn.test:51820";

    private FakePanel $panel;

    protected function setUp(): void
    {
        Carbon::setTestNow(self::NOW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    /** @return iterable<string, array{\Closure(ProviderInterface): mixed, list<Response>, list<string>}> The call, the panel's answers, the requests it sends */
    public static function calls(): iterable
    {
        $spec = new ClientSpec('amir_1', expiry: Expiry::afterFirstUse(86_400), telegramId: 42, comment: '42 | amir');
        $off = new ClientSpec('amir_1', enabled: false);
        $interface = self::json(['name' => 'wg0', 'device' => 'eth0', 'port' => 51820, 'publicKey' => 'BBBB', 'ipv4Cidr' => '10.8.0.0/24', 'ipv6Cidr' => 'fdcc::/112', 'mtu' => 1420, 'jC' => 7, 'enabled' => true, 'firewallEnabled' => false]);
        $none = self::json([]);
        $room = [$interface, $none];
        $look = ['GET /api/client', 'GET /api/admin/interface', 'GET /api/client'];
        $defaults = self::json(['id' => 'wg0', 'defaultMtu' => 1420, 'defaultPersistentKeepalive' => 0, 'defaultDns' => ['1.1.1.1'], 'defaultAllowedIps' => ['0.0.0.0/0', '::/0'], 'defaultJC' => 7, 'defaultJMin' => 10, 'defaultJMax' => 1000, 'defaultI1' => null, 'defaultI2' => null, 'defaultI3' => null, 'defaultI4' => null, 'defaultI5' => null, 'host' => 'vpn.test', 'port' => 51820, 'createdAt' => '2026-12-01 00:00:00', 'updatedAt' => '2026-12-01 00:00:00']);
        $made = self::json(['success' => true, 'clientId' => 7]);
        $yes = self::json(['success' => true]);
        $one = self::json([self::listed()]);
        $disabled = self::json([self::listed(['enabled' => false, 'expiresAt' => null, 'transferRx' => null, 'transferTx' => null, 'latestHandshakeAt' => null, 'endpoint' => null])]);
        $page = self::json(['clients' => [self::listed()], 'total' => 1, 'page' => 1, 'pageSize' => 100]);
        $list = 'GET /api/client';

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), [$interface, $one, $defaults], ['GET /api/admin/interface', $list, 'GET /api/admin/userconfig']];
        yield 'status (none)' => [self::unsupported(static fn(ProviderInterface $p) => $p->status()), [], []];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [], []];
        yield 'servesSubscriptions' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [], []];
        yield 'createClient' => [static fn(ProviderInterface $p) => $p->createClient([], $spec), [$none, ...$room, $made, $one], [...$look, 'POST /api/client', $list]];
        yield 'createClient (without an end, switched off)' => [static fn(ProviderInterface $p) => $p->createClient([], $off), [$none, ...$room, $made, $yes, $disabled], [...$look, 'POST /api/client', 'POST /api/client/7/disable', $list]];
        yield 'createClient (in pages)' => [static fn(ProviderInterface $p) => $p->createClient([], $spec), [self::json(['clients' => [], 'total' => 0, 'page' => 1, 'pageSize' => 100]), ...$room, $made, $page], [...$look, 'POST /api/client', $list]];
        yield 'updateClient' => [static fn(ProviderInterface $p) => $p->updateClient($spec), [$one, self::json(self::client()), $yes, $one], [$list, 'GET /api/client/7', 'POST /api/client/7', $list]];
        yield 'updateClient (switched off, without an end)' => [static fn(ProviderInterface $p) => $p->updateClient($off), [$one, self::json(self::client()), $yes, $disabled], [$list, 'GET /api/client/7', 'POST /api/client/7', $list]];
        yield 'rotateClientCredentials (none)' => [self::unsupported(static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1')), [], []];
        yield 'setClientEnabled (off)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [self::json([self::listed(['expiresAt' => null])]), $yes, $disabled], [$list, 'POST /api/client/7/disable', $list]];
        yield 'setClientEnabled (on)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), [$disabled, $yes, self::json([self::listed(['expiresAt' => null])])], [$list, 'POST /api/client/7/enable', $list]];
        yield 'deleteClient' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [$disabled, $yes], [$list, 'DELETE /api/client/7']];
        yield 'deleteClient (connected: switched off first)' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [self::json([self::listed(['expiresAt' => null])]), $yes, $disabled, $yes], [$list, 'POST /api/client/7/disable', $list, 'DELETE /api/client/7']];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient('amir_1', presence: true), [$one], [$list]];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [$one], [$list]];
        yield 'listClients (in pages)' => [static fn(ProviderInterface $p) => $p->listClients(), [$page], [$list]];
        yield 'findClientByLink' => [static fn(ProviderInterface $p) => $p->findClientByLink(ClientLink::find('https://vpn.test/cnf/1a2b3c4d') ?? throw new \LogicException('a link')), [], []];
        yield 'resetClientTraffic' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [$one], [$list]];
        yield 'configsOf' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [$one, new Response(200, ['Content-Type' => 'application/octet-stream'], self::FILE)], [$list, 'GET /api/client/7/configuration']];
    }

    /**
     * @param \Closure(ProviderInterface): mixed $call
     * @param list<Response> $answers
     * @param list<string> $expected
     */
    #[DataProvider('calls')]
    public function testEveryCallIsAnOperationThePanelDescribes(\Closure $call, array $answers, array $expected): void
    {
        $this->panel = new FakePanel();
        $this->panel->raw(...$answers);
        $call(new WgEasyProvider(new WgEasyClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection('https://vpn.test' . self::BASE_PATH), new PanelCredentials(AuthMode::Password, username: 'admin', password: 'pw')), new NullLogger()));

        self::assertSame($expected, array_map(static fn(string $sent): string => str_replace(' ' . self::BASE_PATH . '/', ' /', $sent), $this->panel->calls()));
        foreach ($this->panel->history as $i => $entry) {
            self::assertDocumented($entry['request'], $answers[$i]);
        }
    }

    public function testEveryProviderMethodHasACase(): void
    {
        $covered = array_unique(array_map(static fn(string $case): string => (string) strtok($case, ' '), array_keys(iterator_to_array(self::calls()))));
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(ProviderInterface::class))->getMethods());

        self::assertEqualsCanonicalizing($methods, array_values($covered), 'a ProviderInterface method without a contract case, or a case for one that is gone');
    }

    /** What the connector answers "no" for is not in the description either: no renewal of keys, no traffic limit. */
    public function testTheDescriptionHasWhatTheConnectorSaysThePanelLacks(): void
    {
        $api = PanelDescription::of('wg-easy');

        self::assertSame([], array_values(preg_grep('/rotate|reset|quota/i', $api->operations()) ?: []));
        self::assertSame([], preg_grep('/quota|limit|total/i', array_keys($api->spec['components']['schemas']['ClientFields']['properties'])));
        self::assertCount(31, $api->spec['components']['schemas']['ClientFields']['required'], 'all of a client, each time');
        self::assertSame('15.5.0', $api->spec['info']['version'], 'the release the connector was written from');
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

        $api = PanelDescription::of('wg-easy');
        [$template, $operation] = $api->operation($method, $path);
        self::assertNotNull($operation, "{$method} {$path} is not in the panel's description");
        $key = "{$method} {$template}";
        self::assertNull($misfit = $api->misaddressed($template, $operation, $path, $request->getUri()->getQuery()), "{$key}: {$misfit}");
        self::assertStringStartsWith('Basic ', $request->getHeaderLine('Authorization'), $key);

        $response = $operation['responses']['200'];
        $content = isset($response['$ref']) ? $api->spec['components']['responses'][basename((string) $response['$ref'])]['content'] : $response['content'];
        $type = (string) array_key_first($content);
        self::assertSame($type, $answer->getHeaderLine('Content-Type'), "{$key}: the answer queued is of the type described");
        $said = $type === 'application/json' ? json_decode((string) $answer->getBody(), true) : (string) $answer->getBody();
        self::assertNull($misfit = $api->misfit($said, $content[$type]['schema'], 'the answer'), "{$key}: {$misfit}");

        $body = (string) $request->getBody();
        $schema = $operation['requestBody']['content']['application/json']['schema'] ?? null;
        if ($schema === null) {
            self::assertSame('', $body, "{$key} takes no body");

            return;
        }
        self::assertStringStartsWith('application/json', $request->getHeaderLine('Content-Type'), $key);
        $sent = json_decode($body, true);
        self::assertIsArray($sent, "{$key} is sent an object");
        self::assertNull($misfit = $api->misfit($sent, $schema, 'body', request: true), "{$key}: {$misfit}");
    }

    /**
     * A call the panel has nothing for: it asks it nothing.
     *
     * @param \Closure(ProviderInterface): mixed $call
     * @return \Closure(ProviderInterface): void
     */
    private static function unsupported(\Closure $call): \Closure
    {
        return static function (ProviderInterface $panel) use ($call): void {
            try {
                $call($panel);
            } catch (UnsupportedOperationException) {
                return;
            }

            self::fail('expected an UnsupportedOperationException');
        };
    }

    private static function json(mixed $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /** @return array<string, mixed> */
    private static function client(): array
    {
        return [
            'id' => 7, 'userId' => 1, 'interfaceId' => 'wg0', 'name' => 'amir_1', 'ipv4Address' => '10.8.0.2', 'ipv6Address' => 'fdcc::2',
            'preUp' => '', 'postUp' => '', 'preDown' => '', 'postDown' => '', 'publicKey' => 'DDDD', 'expiresAt' => self::TOMORROW,
            'allowedIps' => null, 'serverAllowedIps' => [], 'firewallIps' => null, 'persistentKeepalive' => 0, 'mtu' => 1420, 'jC' => 7, 'jMin' => 10, 'jMax' => 1000,
            'i1' => null, 'i2' => null, 'i3' => null, 'i4' => null, 'i5' => null, 'contentPaddingAddition' => null, 'rekeyAfterTime' => null, 'rekeyTimeout' => null,
            'rejectAfterTime' => null, 'keepaliveTimeout' => null, 'maxHandshakeAttempts' => null, 'disableCookies' => null, 'dns' => null, 'serverEndpoint' => null,
            'enabled' => true, 'createdAt' => '2026-12-01 00:00:00', 'updatedAt' => '2026-12-01 00:00:00',
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function listed(array $overrides = []): array
    {
        return $overrides + ['oneTimeLink' => null, 'latestHandshakeAt' => '2026-12-28T11:58:00.000Z', 'endpoint' => '203.0.113.9:40000', 'transferRx' => 100, 'transferTx' => 200] + self::client();
    }
}

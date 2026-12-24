<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Sui;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Sui\SuiClient;
use App\Modules\Providers\Drivers\Sui\SuiProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;

/**
 * Every request the S-UI connector sends — each ProviderInterface method's — is one S-UI 1.6.9 takes as the connector
 * means it, as its source reads (api/apiV2Handler.go, api/apiService.go, service/client.go; S-UI publishes no API
 * description): an action of /apiv2 under the web base path with the token in its header, a read with only the query
 * its action reads (`clients?id=` as ids joined by commas, `status?r=` as the parts S-UI knows), and a write only as a
 * save of clients — a form of object, action and data: a new client's whole row with its inbounds, links and the 15
 * credential sets under the shop's name with a secret tail; an edit's row with every column (S-UI zeroes one left out)
 * and both counters at 0 only for a reset (S-UI's reset of one client); a delete's bare id —, and the closing of an old
 * name's connections after a new link. A client's configs are reads alone: its full row, and the inbounds for those
 * switched off. Never apiv2/resetTraffic, which resets and switches on every client.
 * A reflection guard keeps a case per ProviderInterface method.
 */
final class SuiContractTest extends TestCase
{
    private const BASE = 'https://s.example:2095/app';
    private const TOKEN = 'Xk3pQ9vLm2Rt7Wz5Ab8Cd1Ef4Gh6Jk0N';
    private const UUID = 'b1c0e3f4-1234-4abc-8def-0123456789ab';

    /** The reads of S-UI's /apiv2 the shop may send, and the query each takes. */
    private const READS = ['clients' => ['id'], 'inbounds' => [], 'settings' => [], 'status' => ['r'], 'onlines' => []];

    /** What `status?r=` reads (service/server.go). */
    private const STATUS_PARTS = ['cpu', 'mem', 'dsk', 'dio', 'swp', 'net', 'sys', 'sbd', 'db'];

    /** A client's columns (database/model/model.go), every one of which an edit sends. */
    private const COLUMNS = ['id', 'enable', 'name', 'config', 'inbounds', 'links', 'volume', 'expiry', 'down', 'up', 'desc', 'group', 'remark', 'createdAt', 'onlineAt', 'delayStart', 'autoReset', 'resetDays', 'nextReset', 'totalUp', 'totalDown'];

    /** The protocols S-UI's page makes credentials for (s-ui-frontend src/types/clients.ts). */
    private const PROTOCOLS = ['mixed', 'socks', 'http', 'shadowsocks', 'shadowsocks16', 'shadowtls', 'vmess', 'vless', 'anytls', 'trojan', 'naive', 'hysteria', 'tuic', 'hysteria2', 'snell'];

    private FakePanel $panel;

    /**
     * @return iterable<string, array{\Closure(ProviderInterface): mixed, list<mixed>, list<string>, bool}> The call, the
     *                                                                                                      panel's objs, the requests, whether it resets
     */
    public static function calls(): iterable
    {
        $row = self::row();
        $list = ['clients' => [self::slim($row), self::slim(self::row(['id' => 8, 'name' => 'sara_2', 'expiry' => 1767225600]))]];
        $settings = ['subPort' => '2096', 'subPath' => '/sub/', 'subDomain' => 'sub.example.com', 'subCertFile' => '', 'subKeyFile' => '', 'subURI' => ''];
        $inbounds = ['inbounds' => [['id' => 1, 'type' => 'vless', 'tag' => 'vless-443', 'enable' => true, 'tls_id' => 1, 'users' => ['amir_1']], ['id' => 3, 'type' => 'trojan', 'tag' => 'trojan-8443', 'enable' => true, 'tls_id' => 1, 'users' => []]]];
        $echo = ['clients' => [self::slim($row)]] + $inbounds;
        $deadline = new \DateTimeImmutable('2030-01-01 00:00:00 UTC');
        $dated = self::row(['expiry' => $deadline->getTimestamp(), 'delayStart' => false, 'volume' => 60 * 1024 ** 3]);
        $made = self::row(['name' => SuiPanel::NEW, 'up' => 0, 'down' => 0]);
        $made1 = ['clients' => [self::slim($made)], 'inbounds' => []];

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), [['sys' => ['appVersion' => '1.6.9']]], ['GET status?r=sys'], false];
        yield 'status' => [static fn(ProviderInterface $p) => $p->status(), [['cpu' => 1.5, 'mem' => ['current' => 1, 'total' => 2], 'sbd' => ['running' => true]]], ['GET status?r=cpu,mem,dsk,sys,sbd'], false];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [$echo], ['GET inbounds'], false];
        yield 'servesSubscriptions' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [], [], false];
        yield 'createClient (a term from the first connection)' => [static fn(ProviderInterface $p) => $p->createClient(['1', '3'], new ClientSpec('amir_1', 30 * 1024 ** 3, Expiry::afterFirstUse(2_592_000), 1, 42, '42 | amir')), [$inbounds, $made1, ['clients' => [$made]], $settings], ['GET inbounds', 'POST save', 'GET clients?id=7', 'GET settings'], false];
        yield 'createClient (a deadline, switched off)' => [static fn(ProviderInterface $p) => $p->createClient(['1'], new ClientSpec('amir_1', 0, Expiry::at($deadline), enabled: false)), [$inbounds, $made1, ['clients' => [self::row(['name' => SuiPanel::NEW, 'up' => 0, 'down' => 0, 'volume' => 0, 'expiry' => $deadline->getTimestamp(), 'delayStart' => false, 'enable' => false])]], $settings], ['GET inbounds', 'POST save', 'GET clients?id=7', 'GET settings'], false];
        yield 'updateClient' => [static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', 60 * 1024 ** 3, Expiry::at($deadline), comment: '42 | amir')), [$list, ['clients' => [$row]], $echo, ['clients' => [$dated]], $settings], ['GET clients', 'GET clients?id=7', 'POST save', 'GET clients?id=7', 'GET settings'], false];
        yield 'updateClient (no traffic yet)' => [static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', 60 * 1024 ** 3, Expiry::at($deadline))), [$list, ['clients' => [self::row(['up' => 0, 'down' => 0])]], $echo, ['clients' => [['up' => 0, 'down' => 0] + $dated]], $settings], ['GET clients', 'GET clients?id=7', 'POST save', 'GET clients?id=7', 'GET settings'], false];
        yield 'rotateClientCredentials' => [static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'), [$list, ['clients' => [$row]], $made1, ['clients' => [['name' => SuiPanel::NEW] + $row]], null, $settings], ['GET clients', 'GET clients?id=7', 'POST save', 'GET clients?id=7', 'POST closeSessions', 'GET settings'], false];
        yield 'setClientEnabled' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [$list, ['clients' => [$row]], $echo, ['clients' => [['enable' => false] + $row]]], ['GET clients', 'GET clients?id=7', 'POST save', 'GET clients?id=7'], false];
        yield 'deleteClient' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [$list, ['clients' => [$row]], ['clients' => [], 'inbounds' => []], ['clients' => null]], ['GET clients', 'GET clients?id=7', 'POST save', 'GET clients?id=7'], false];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient('amir_1', presence: true), [$list, ['clients' => [$row]], ['user' => ['amir_1']], $settings], ['GET clients', 'GET clients?id=7', 'GET onlines', 'GET settings'], false];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [$list, ['clients' => [$row]], $settings], ['GET clients', 'GET clients?id=7', 'GET settings'], false];
        yield 'findClientByLink (a config)' => [static fn(ProviderInterface $p) => $p->findClientByLink(ClientLink::find('vless://' . self::UUID . '@s.example:443#amir') ?? throw new \LogicException()), [$list, $settings, ['clients' => [$row]]], ['GET clients', 'GET settings', 'GET clients?id=7,8'], false];
        yield 'configsOf' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [$list, ['clients' => [$row]], $inbounds], ['GET clients', 'GET clients?id=7', 'GET inbounds'], false];
        yield 'resetClientTraffic' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [$list, ['clients' => [$row]], $echo, ['clients' => [['up' => 0, 'down' => 0, 'totalUp' => 1024 ** 2, 'totalDown' => 1024 ** 3] + $row]]], ['GET clients', 'GET clients?id=7', 'POST save', 'GET clients?id=7'], true];
    }

    /**
     * @param \Closure(ProviderInterface): mixed $call
     * @param list<mixed> $objs
     * @param list<string> $expected
     */
    #[DataProvider('calls')]
    public function testEveryCallIsOneSuiTakesAsMeant(\Closure $call, array $objs, array $expected, bool $resets): void
    {
        $call($this->provider($objs));

        self::assertSame($expected, array_map(self::described(...), array_column($this->panel->history, 'request')));
        foreach (array_column($this->panel->history, 'request') as $request) {
            self::assertSame(self::TOKEN, $request->getHeaderLine('Token'));
            self::assertStringStartsWith('/app/apiv2/', $request->getUri()->getPath());
            $request->getMethod() === 'GET' ? self::assertRead($request) : self::assertSave($request, $resets);
        }
    }

    public function testEveryProviderMethodHasACase(): void
    {
        $covered = array_unique(array_map(static fn(string $case): string => (string) strtok($case, ' '), array_keys(iterator_to_array(self::calls()))));
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(ProviderInterface::class))->getMethods());

        self::assertEqualsCanonicalizing($methods, array_values($covered), 'a ProviderInterface method without a contract case, or a case for one that is gone');
    }

    private static function assertRead(RequestInterface $request): void
    {
        $action = basename($request->getUri()->getPath());
        self::assertArrayHasKey($action, self::READS, "GET {$action} is no read the shop sends");
        parse_str($request->getUri()->getQuery(), $query);
        self::assertSame([], array_diff(array_keys($query), self::READS[$action]), "GET {$action} reads no such query");
        if (isset($query['id'])) {
            self::assertMatchesRegularExpression('/^[1-9]\d*(,[1-9]\d*)*\z/', (string) $query['id']);
        }
        if (isset($query['r'])) {
            self::assertSame([], array_diff(explode(',', (string) $query['r']), self::STATUS_PARTS), 'status reads only the parts it knows, without spaces');
        }
    }

    private static function assertSave(RequestInterface $request, bool $resets): void
    {
        self::assertStringStartsWith('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        parse_str((string) $request->getBody(), $form);
        if (basename($request->getUri()->getPath()) === 'closeSessions') {
            self::assertSame(['u'], array_keys($form), 'closeSessions reads the user\'s name from `u`');
            self::assertMatchesRegularExpression('/^amir_1(~[a-z0-9]{12})?\z/', (string) $form['u']);

            return;
        }
        self::assertSame('save', basename($request->getUri()->getPath()), 'the writes: a save, or closing sessions — never resetTraffic or another action');
        self::assertSame(['object', 'action', 'data'], array_keys($form));
        self::assertSame('clients', $form['object']);
        $data = json_decode((string) $form['data'], false, flags: JSON_THROW_ON_ERROR);

        match ($form['action']) {
            'new' => self::assertNewClient($data),
            'edit' => self::assertEdit($data, $resets),
            'del' => self::assertTrue(is_int($data) && $data > 0, 'a delete is the bare id'),
            default => self::fail("save does not {$form['action']} clients for the shop"),
        };
    }

    private static function assertNewClient(mixed $data): void
    {
        self::assertInstanceOf(\stdClass::class, $data);
        $client = (array) $data;
        self::assertSame([], array_diff(array_keys($client), self::COLUMNS), 'only a client\'s columns');
        self::assertArrayNotHasKey('id', $client, 'S-UI gives the id');
        self::assertIsArray($client['inbounds'], 'S-UI reads inbounds on every save');
        self::assertNotSame([], $client['inbounds']);
        self::assertContainsOnly('int', $client['inbounds']);
        self::assertSame([], $client['links'], 'S-UI builds the local links');
        self::assertMatchesRegularExpression('/^amir_1~[a-z0-9]{12}\z/', $client['name'], 'the shop\'s name with a secret tail');
        self::assertConfig($client['config']);
        self::assertTrue($client['delayStart'] === false || $client['expiry'] === 0, 'a term waiting has no deadline');
    }

    private static function assertEdit(mixed $data, bool $resets): void
    {
        self::assertInstanceOf(\stdClass::class, $data);
        $client = (array) $data;
        self::assertEqualsCanonicalizing(self::COLUMNS, array_keys($client), 'every column: S-UI zeroes one left out');
        self::assertIsInt($client['id']);
        self::assertGreaterThan(0, $client['id']);
        self::assertIsArray($client['inbounds']);
        self::assertIsArray($client['links']);
        self::assertConfig($client['config']);
        self::assertSame($resets, $client['up'] === 0 && $client['down'] === 0, $resets ? 'a reset sends both counters at 0' : 'only a reset sends both counters at 0');
    }

    /** The 15 sets, each an object (S-UI decodes them as maps), each with the client's name or username. */
    private static function assertConfig(mixed $config): void
    {
        self::assertInstanceOf(\stdClass::class, $config);
        self::assertEqualsCanonicalizing(self::PROTOCOLS, array_keys((array) $config));
        foreach ((array) $config as $protocol => $set) {
            self::assertInstanceOf(\stdClass::class, $set, (string) $protocol);
            self::assertTrue(isset($set->name) || isset($set->username), "{$protocol}: the name S-UI writes the client's into");
        }
    }

    /** "METHOD action?query", the query's commas as S-UI reads them. */
    private static function described(RequestInterface $request): string
    {
        $query = rawurldecode($request->getUri()->getQuery());

        return $request->getMethod() . ' ' . basename($request->getUri()->getPath()) . ($query !== '' ? "?{$query}" : '');
    }

    /** @param list<mixed> $objs */
    private function provider(array $objs): ProviderInterface
    {
        $this->panel = new FakePanel();
        $this->panel->raw(...array_map(FakePanel::success(...), $objs));
        $connection = new PanelConnection(self::BASE);

        return new SuiProvider(new SuiClient(new PanelHttp((new SuiPanel($this->panel))->client(), new NullLogger()), $connection, new PanelCredentials(AuthMode::Token, token: self::TOKEN)), $connection, new NullLogger());
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function row(array $overrides = []): array
    {
        $login = ['username' => 'amir_1', 'password' => 'Q7w2Er9Ty4'];
        $named = ['name' => 'amir_1', 'password' => 'Q7w2Er9Ty4'];

        return $overrides + [
            'id' => 7,
            'enable' => true,
            'name' => 'amir_1',
            'config' => [
                'mixed' => $login, 'socks' => $login, 'http' => $login, 'naive' => $login,
                'shadowsocks' => ['name' => 'amir_1', 'password' => base64_encode(str_repeat('k', 32))],
                'shadowsocks16' => ['name' => 'amir_1', 'password' => base64_encode(str_repeat('k', 16))],
                'shadowtls' => ['name' => 'amir_1', 'password' => base64_encode(str_repeat('k', 32))],
                'vmess' => ['name' => 'amir_1', 'uuid' => self::UUID, 'alterId' => 0],
                'vless' => ['name' => 'amir_1', 'uuid' => self::UUID, 'flow' => 'xtls-rprx-vision'],
                'anytls' => $named, 'trojan' => $named, 'hysteria2' => $named,
                'hysteria' => ['name' => 'amir_1', 'auth_str' => 'Q7w2Er9Ty4'],
                'tuic' => ['name' => 'amir_1', 'uuid' => self::UUID, 'password' => 'Q7w2Er9Ty4'],
                'snell' => ['name' => 'amir_1', 'userkey' => str_repeat('a', 32)],
            ],
            'inbounds' => [1, 3],
            'links' => [['remark' => 'vless-443', 'type' => 'local', 'uri' => 'vless://' . self::UUID . '@s.example:443#vless-443']],
            'volume' => 30 * 1024 ** 3,
            'expiry' => 0,
            'down' => 1024 ** 3,
            'up' => 1024 ** 2,
            'desc' => '42 | amir',
            'group' => '',
            'remark' => '',
            'createdAt' => 1764000000,
            'onlineAt' => 1764500000,
            'delayStart' => true,
            'autoReset' => false,
            'resetDays' => 30,
            'nextReset' => 0,
            'totalUp' => 0,
            'totalDown' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function slim(array $row): array
    {
        return array_intersect_key($row, array_flip(['id', 'enable', 'name', 'desc', 'group', 'remark', 'inbounds', 'up', 'down', 'volume', 'expiry', 'createdAt', 'onlineAt']))
            + ['delayStart' => false, 'autoReset' => false, 'resetDays' => 0, 'nextReset' => 0, 'totalUp' => 0, 'totalDown' => 0];
    }
}

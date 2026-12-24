<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Zagros;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Zagros\DeviceLimit;
use App\Modules\Providers\Drivers\Zagros\ZagrosApiException;
use App\Modules\Providers\Drivers\Zagros\ZagrosClient;
use App\Modules\Providers\Drivers\Zagros\ZagrosProvider;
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
 * Every request the Zagros connector sends — each ProviderInterface method's, and the sign-in before them — is an
 * operation of Zagros's own description (tests/Fixtures/zagros-openapi.json, Zagros 1.1.6's, written from its source:
 * the panel publishes none but the one a running panel serves): that method and path, only documented query parameters,
 * a body only where one is taken — JSON or a form, as described — with documented fields whose values fit their schemas,
 * and the admin's token on every operation that asks for it. Every answer the cases queue fits the schema the
 * description gives the operation, so the connector is tried on what the panel says, not on what a test wished. A
 * reflection guard keeps a case per ProviderInterface method.
 */
final class ZagrosContractTest extends TestCase
{
    /** A reverse proxy's path in front of the panel: every request goes under it. */
    private const BASE_PATH = '/zg';

    /** Where the clock stands: a term from the first connection is written as a deadline that far from it. */
    private const NOW = '2026-12-24 12:00:00 UTC';

    /** A day from NOW, in unix seconds. */
    private const TOMORROW = 1798113600 + 86_400;

    /** A deadline of its own: the first second of 2030, in UTC. */
    private const FIXED = 1893456000;

    private FakePanel $panel;

    protected function setUp(): void
    {
        Carbon::setTestNow(self::NOW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    /**
     * @return iterable<string, array{0: \Closure(ProviderInterface): mixed, 1: list<Response>, 2: list<string>, 3?: DeviceLimit}> The call, the panel's answers after the sign-in, the requests it sends after it, and the limit the server chose where it is not the IP limit
     */
    public static function calls(): iterable
    {
        $waiting = new ClientSpec('amir_1', 1 << 30, Expiry::afterFirstUse(86_400), 2, 42, '42 | amir');
        $fixed = new ClientSpec('amir_1', 0, Expiry::at(new \DateTimeImmutable('@' . self::FIXED)), comment: '42 | amir', enabled: false);
        $started = self::user(['expire' => self::TOMORROW]);
        $planned = self::user(['expire' => self::TOMORROW, 'next_plan' => ['data_limit' => 1 << 30, 'expire' => 2_592_000, 'add_remaining_traffic' => true, 'fire_on_either' => false]]);
        $granted = ['core_access' => ['sing-box' => ['hy2-main'], 'wireguard' => ['wireguard']]];
        $held = self::user(['status' => 'on_hold', 'on_hold_expire_duration' => 86_400]);
        $off = ['status' => 'disabled'];
        $users = self::json(['users' => [self::user(['proxies' => ['trojan' => ['password' => 'Tr0jan-Pass-1', 'flow' => '']]])], 'total' => 1]);
        $system = self::json(['version' => '1.1.6', 'mem_total' => 1, 'mem_used' => 1, 'cpu_cores' => 2, 'cpu_usage' => 1.5, 'total_user' => 1, 'online_users' => 0, 'users_active' => 1, 'users_on_hold' => 0, 'users_disabled' => 0, 'users_expired' => 0, 'users_limited' => 0, 'incoming_bandwidth' => 0, 'outgoing_bandwidth' => 0, 'incoming_bandwidth_speed' => 0, 'outgoing_bandwidth_speed' => 0]);
        $core = self::json(['version' => '25.10.31', 'started' => true, 'logs_websocket' => '/api/core/logs']);
        $admin = self::json(['username' => 'admin', 'is_sudo' => true, 'permissions' => null]);
        $read = ['GET /api/user/amir_1'];
        $change = [...$read, 'PUT /api/user/amir_1'];
        $resume = [...$read, 'GET /api/zagros/access-catalog', 'PUT /api/user/amir_1'];
        $make = ['GET /api/zagros/access-catalog', 'POST /api/user'];

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), [self::json(self::catalog()), $system, $admin], ['GET /api/zagros/access-catalog', 'GET /api/system', 'GET /api/admin']];
        yield 'status' => [static fn(ProviderInterface $p) => $p->status(), [$system, $core], ['GET /api/system', 'GET /api/core']];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [self::json(self::catalog()), self::json(self::inbounds())], ['GET /api/zagros/access-catalog', 'GET /api/inbounds']];
        yield 'servesSubscriptions' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [], []];
        yield 'createClient (on Xray alone, a term from the first connection started)' => [static fn(ProviderInterface $p) => $p->createClient(['xray:VLESS TCP REALITY', 'xray:VMess WS'], $waiting), [self::json(self::catalog()), self::json($started)], $make];
        yield 'createClient (other cores too)' => [static fn(ProviderInterface $p) => $p->createClient(['xray:Trojan WS', 'sing-box:hy2-main', 'wireguard:wireguard'], $waiting), [self::json(self::catalog()), self::json($granted + $started)], $make];
        yield 'createClient (no Xray inbound, a deadline, switched off)' => [static fn(ProviderInterface $p) => $p->createClient(['wireguard:wireguard'], $fixed), [self::json(self::catalog()), self::json(self::user(['expire' => self::FIXED])), self::json(self::user($off + ['expire' => self::FIXED]))], [...$make, 'PUT /api/user/amir_1']];
        yield 'createClient (its end cut short by the panel, taken back)' => [
            static function (ProviderInterface $p) use ($waiting): void {
                try {
                    $p->createClient(['xray:VLESS TCP REALITY'], $waiting);
                } catch (ZagrosApiException) {
                    // The refusal the case is about: what is checked here is the delete it sent first.
                }
            },
            [self::json(self::catalog()), self::json(self::user(['expire' => self::TOMORROW - 3600])), self::json(['detail' => 'User successfully deleted'])],
            [...$make, 'DELETE /api/user/amir_1'],
        ];
        foreach ([[DeviceLimit::Hwid, ['ip_limit' => null, 'device_limit' => 2]], [DeviceLimit::Both, ['ip_limit' => 2, 'device_limit' => 2]]] as [$limit, $kept]) {
            yield "createClient (its devices held by: {$limit->value})" => [static fn(ProviderInterface $p) => $p->createClient(['xray:VLESS TCP REALITY'], $waiting), [self::json(self::catalog()), self::json($kept + $started)], $make, $limit];
            yield "updateClient (its devices held by: {$limit->value})" => [static fn(ProviderInterface $p) => $p->updateClient($waiting), [self::json($started), self::json($kept + $started)], $change, $limit];
        }
        yield 'updateClient (its next plan sent back)' => [static fn(ProviderInterface $p) => $p->updateClient($waiting), [self::json($planned), self::json($planned)], $change];
        yield 'updateClient (switched off, the duration the panel left it waiting with overwritten)' => [static fn(ProviderInterface $p) => $p->updateClient($fixed), [self::json($held), self::json(self::user($off + ['expire' => self::FIXED, 'on_hold_expire_duration' => -1]))], $change];
        yield 'updateClient (made active again, its grants sent back)' => [static fn(ProviderInterface $p) => $p->updateClient($waiting), [self::json(self::user($granted + ['status' => 'expired', 'expire' => 1790000000])), self::json(self::catalog()), self::json($granted + $started)], $resume];
        yield 'updateClient (made active again, a core of its grants without inbounds)' => [static fn(ProviderInterface $p) => $p->updateClient($waiting), [self::json(self::user($granted + ['status' => 'expired', 'expire' => 1790000000])), self::json(['groups' => array_slice(self::catalog()['groups'], 0, 2)] + self::catalog()), self::json($granted + $started)], $resume];
        yield 'rotateClientCredentials' => [static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'), [self::json(self::user())], ['POST /api/user/amir_1/revoke_sub']];
        yield 'setClientEnabled (off)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [self::json($planned), self::json($off + $planned)], $change];
        yield 'setClientEnabled (on)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), [self::json(self::user($off + ['expire' => self::FIXED])), self::json(self::user(['expire' => self::FIXED]))], $change];
        yield 'setClientEnabled (on, its grants sent back)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), [self::json(self::user($off + $granted)), self::json(self::catalog()), self::json(self::user($granted))], $resume];
        yield 'setClientEnabled (on, over its end and its traffic)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), [self::json(self::user($off + ['expire' => 1790000000, 'used_traffic' => 1 << 30])), self::json(self::user(['status' => 'limited']))], $change];
        yield 'setClientEnabled (on, a term the panel left waiting started)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), [self::json($off + $held), self::json($started)], $change];
        yield 'deleteClient' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [self::json(['detail' => 'User successfully deleted'])], ['DELETE /api/user/amir_1']];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient('amir_1', presence: true), [self::json(self::user(['online_at' => '2026-12-24T11:59:30Z']))], $read];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [$admin, $users], ['GET /api/admin', 'GET /api/users']];
        yield 'findClientByLink (a link: nothing asked)' => [static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://sub.example.com/sub/YW1pcl8xLDE3NjAyNjI0MDA4f3Kq1ZbXy')), [], []];
        yield 'findClientByLink (a config)' => [static fn(ProviderInterface $p) => $p->findClientByLink(self::link('trojan://Tr0jan-Pass-1@zg.example:443')), [$users, self::json(self::user())], ['GET /api/users', ...$read]];
        yield 'configsOf' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [self::json(self::user())], $read];
        yield 'resetClientTraffic' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [self::json(self::user(['used_traffic' => 5])), self::json(self::user())], [...$read, 'POST /api/user/amir_1/reset']];
        yield 'resetClientTraffic (out of traffic, its grants written back)' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [self::json(self::user($granted + ['status' => 'limited'])), self::json(self::catalog()), self::json(self::user($granted)), self::json(self::user($granted))], [...$read, 'GET /api/zagros/access-catalog', 'POST /api/user/amir_1/reset', 'PUT /api/user/amir_1']];
    }

    /**
     * @param \Closure(ProviderInterface): mixed $call
     * @param list<Response> $answers
     * @param list<string> $expected
     */
    #[DataProvider('calls')]
    public function testEveryCallIsAnOperationThePanelDescribes(\Closure $call, array $answers, array $expected, DeviceLimit $limit = DeviceLimit::Ip): void
    {
        $call($this->provider($answers, $limit));

        self::assertSame($expected === [] ? [] : ['POST /api/admin/token', ...$expected], $this->sent(), 'signed in first, then its own calls');
        foreach ($this->panel->history as $i => $entry) {
            self::assertDocumented($entry['request'], $i === 0 ? self::token() : $answers[$i - 1]);
        }
    }

    public function testEveryProviderMethodHasACase(): void
    {
        $covered = array_unique(array_map(static fn(string $case): string => (string) strtok($case, ' '), array_keys(iterator_to_array(self::calls()))));
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(ProviderInterface::class))->getMethods());

        self::assertEqualsCanonicalizing($methods, array_values($covered), 'a ProviderInterface method without a contract case, or a case for one that is gone');
    }

    /**
     * What the connector leans on that Marzban's API does not have is in the description, by the names Zagros gives it:
     * its picker's catalog, a user's grants and its two limits in what a write takes and an answer gives — and no route that
     * says whose a subscription token is.
     */
    public function testTheDescriptionHasWhatSetsZagrosApart(): void
    {
        $api = PanelDescription::of('zagros');
        $operations = $api->operations();
        $schemas = $api->spec['components']['schemas'];

        self::assertContains('GET /api/zagros/access-catalog', $operations);
        self::assertSame('access_picker_catalog', $api->spec['paths']['/api/zagros/access-catalog']['get']['operationId'], 'named as the panel names its routes');
        foreach (['UserCreate', 'UserModify', 'UserResponse'] as $model) {
            self::assertSame([], array_diff(['core_access', 'ip_limit', 'device_limit'], array_keys($schemas[$model]['properties'])), "{$model}: the fields the fork added");
        }
        self::assertSame([], array_values(array_filter($operations, static fn(string $operation): bool => str_ends_with($operation, '/info') && str_contains($operation, '{token}'))), 'no route answers whose a subscription token is');
        self::assertSame('1.1.6', $api->spec['info']['version'], 'the release the connector was written from');
        self::assertSame('1.1.6', ZagrosClient::FLOOR);
    }

    /**
     * The request is an operation of the description, with the query, body and credentials the description gives it, and
     * the answer queued for it fits what the operation answers.
     */
    private static function assertDocumented(RequestInterface $request, Response $answer): void
    {
        $method = $request->getMethod();
        self::assertStringStartsWith(self::BASE_PATH . '/', $request->getUri()->getPath(), 'every request goes under the panel\'s address');
        $path = substr($request->getUri()->getPath(), strlen(self::BASE_PATH));

        $api = PanelDescription::of('zagros');
        [$template, $operation] = $api->operation($method, $path);
        self::assertNotNull($operation, "{$method} {$path} is not in the panel's description");
        $key = "{$method} {$template}";
        self::assertNull($misfit = $api->misaddressed($template, $operation, $path, $request->getUri()->getQuery()), "{$key}: {$misfit}");

        // The admin's token where the operation asks for it (OAuth2PasswordBearer), and nowhere else.
        self::assertSame(isset($operation['security']), $request->hasHeader('Authorization'), "{$key}: the admin's token exactly where it is asked for");
        if (isset($operation['security'])) {
            self::assertSame('Bearer jwt-1', $request->getHeaderLine('Authorization'));
        }

        $described = $operation['responses'][(string) $answer->getStatusCode()]['content']['application/json']['schema'] ?? null;
        self::assertIsArray($described, "{$key}: the answer queued is one the description gives it");
        self::assertNull($misfit = $api->misfit(json_decode((string) $answer->getBody(), true), $described, 'the answer'), "{$key}: {$misfit}");

        $body = (string) $request->getBody();
        $content = $operation['requestBody']['content'] ?? null;
        if (!is_array($content)) {
            self::assertSame('', $body, "{$key} takes no body");

            return;
        }

        $type = (string) array_key_first($content);
        self::assertStringStartsWith($type, $request->getHeaderLine('Content-Type'), "{$key} takes {$type}");
        if ($type === 'application/json') {
            $sent = json_decode($body, true);
            // Each map of what a new user reaches goes as an object, an empty one too: a list there is refused.
            foreach (['proxies', 'inbounds', 'core_access'] as $map) {
                self::assertDoesNotMatchRegularExpression('/"' . $map . '":\[/', $body, "{$key}: {$map} is an object");
            }
        } else {
            parse_str($body, $sent);
        }
        self::assertIsArray($sent, "{$key} is sent an object");

        self::assertNull($misfit = $api->misfit($sent, $content[$type]['schema'], 'body', request: true), "{$key}: {$misfit}");
    }

    /** @return list<string> The requests sent, "METHOD /path" under the panel's address. */
    private function sent(): array
    {
        return array_map(static fn(string $call): string => str_replace(' ' . self::BASE_PATH . '/', ' /', $call), $this->panel->calls());
    }

    /** @param list<Response> $answers */
    private function provider(array $answers, DeviceLimit $limit): ProviderInterface
    {
        $this->panel = new FakePanel();
        $this->panel->raw(self::token(), ...$answers);
        $connection = new PanelConnection('https://zg.test:8000' . self::BASE_PATH);

        return new ZagrosProvider(new ZagrosClient(new PanelHttp($this->panel->client(), new NullLogger()), $connection, new PanelCredentials(AuthMode::Password, username: 'admin', password: 'pw')), $connection, new NullLogger(), $limit);
    }

    private static function token(): Response
    {
        return self::json(['access_token' => 'jwt-1', 'token_type' => 'bearer']);
    }

    /** @return array{groups: list<array<string, mixed>>, restricted: bool} */
    private static function catalog(): array
    {
        return ['groups' => [
            ['core_id' => 'xray', 'name' => 'Xray (built-in)', 'enabled' => true, 'inbounds' => [
                ['tag' => 'VLESS TCP REALITY', 'protocol' => 'vless', 'security_class' => null],
                ['tag' => 'VMess WS', 'protocol' => 'vmess', 'security_class' => null],
                ['tag' => 'Trojan WS', 'protocol' => 'trojan', 'security_class' => null],
            ]],
            ['core_id' => 'sing-box', 'name' => 'sing-box', 'enabled' => true, 'inbounds' => [['tag' => 'hy2-main', 'protocol' => 'hysteria2', 'security_class' => 'tls']]],
            ['core_id' => 'wireguard', 'name' => 'WireGuard', 'enabled' => true, 'inbounds' => [['tag' => 'wireguard', 'protocol' => 'wireguard', 'security_class' => null]]],
        ], 'restricted' => false];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function inbounds(): array
    {
        return [
            'vless' => [['tag' => 'VLESS TCP REALITY', 'protocol' => 'vless', 'network' => 'tcp', 'tls' => 'reality', 'port' => 443]],
            'vmess' => [['tag' => 'VMess WS', 'protocol' => 'vmess', 'network' => 'ws', 'tls' => 'none', 'port' => 8080]],
            'trojan' => [['tag' => 'Trojan WS', 'protocol' => 'trojan', 'network' => 'ws', 'tls' => 'tls', 'port' => 8443]],
        ];
    }

    /**
     * A user as Zagros answers one: active, endless, on one Xray inbound, owned by the sudo admin.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function user(array $overrides = []): array
    {
        return $overrides + [
            'username' => 'amir_1',
            'status' => 'active',
            'proxies' => ['vless' => ['id' => 'b1c0e3f4-0000-4000-8000-000000000000', 'flow' => '']],
            'inbounds' => ['vless' => ['VLESS TCP REALITY']],
            'expire' => null,
            'data_limit' => 1 << 30,
            'ip_limit' => 2,
            'device_limit' => null,
            'download_limit_mbps' => 0,
            'upload_limit_mbps' => 0,
            'core_access' => null,
            'core_access_error' => false,
            'used_traffic' => 0,
            'lifetime_used_traffic' => 0,
            'on_hold_expire_duration' => null,
            'online_at' => null,
            'created_at' => '2026-10-05T10:00:00',
            'links' => ['vless://b1c0e3f4-0000-4000-8000-000000000000@zg.example:443?security=reality#amir_1'],
            'subscription_url' => '/sub/dGVzdC10b2tlbi1zaWduZWQx',
            'admin' => ['id' => 1, 'username' => 'admin', 'is_sudo' => true],
        ];
    }

    private static function json(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    private static function link(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("No link in {$text}.");
    }
}

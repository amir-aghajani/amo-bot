<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Marzban;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Marzban\MarzbanClient;
use App\Modules\Providers\Drivers\Marzban\MarzbanProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\Support\PanelDescription;

/**
 * Every request the Marzban connector sends — each ProviderInterface method's, and the sign-in before them — is an
 * operation of Marzban's own description (tests/Fixtures/marzban-openapi.json, Marzban 0.8.4's, written from its source:
 * the panel publishes none but the one a running panel serves): that method and path, only documented query parameters,
 * a body only where one is taken — JSON or a form, as described — with documented fields whose values fit their schemas,
 * and the admin's token on every operation that asks for it, never on a public one. A reflection guard keeps a case per
 * ProviderInterface method.
 */
final class MarzbanContractTest extends TestCase
{
    /** A reverse proxy's path in front of the panel: every request goes under it. */
    private const BASE_PATH = '/mz';

    private const TOKEN = 'YW1pcl8xLDE3NjAyNjI0MDA4f3Kq1ZbXy';

    /** A user's admin as Marzban answers it; a user no admin owns has `admin: null`. */
    private const ADMIN = ['username' => 'admin', 'is_sudo' => true, 'telegram_id' => null, 'discord_webhook' => null, 'users_usage' => null];

    private FakePanel $panel;

    /**
     * @return iterable<string, array{\Closure(ProviderInterface): mixed, list<Response>, list<string>}> The call, the
     *                                                                                                   panel's answers after the sign-in, and the requests it sends after it
     */
    public static function calls(): iterable
    {
        $waiting = new ClientSpec('amir_1', 1 << 30, Expiry::afterFirstUse(86_400), 2, 42, '42 | amir');
        $fixed = new ClientSpec('amir_1', 0, Expiry::at(new \DateTimeImmutable('2030-01-01 00:00:00 UTC')), comment: '42 | amir', enabled: false);
        $planned = self::user(['status' => 'active', 'on_hold_expire_duration' => null, 'expire' => 1893456000, 'next_plan' => ['data_limit' => 1 << 30, 'expire' => 2_592_000, 'add_remaining_traffic' => true, 'fire_on_either' => false]]);
        $users = self::json(['users' => [self::user(['proxies' => ['trojan' => ['password' => 'Tr0jan-Pass-1', 'flow' => '']]])], 'total' => 1]);

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), [self::json(['users' => [], 'total' => 0])], ['GET /api/users']];
        yield 'status' => [static fn(ProviderInterface $p) => $p->status(), [self::json(['version' => '0.8.4', 'mem_total' => 1, 'mem_used' => 1, 'cpu_usage' => 1.5]), self::json(['version' => '25.10.31', 'started' => true, 'logs_websocket' => '/api/core/logs'])], ['GET /api/system', 'GET /api/core']];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [self::json(self::inbounds())], ['GET /api/inbounds']];
        yield 'servesSubscriptions' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [], []];
        yield 'createClient (on hold)' => [static fn(ProviderInterface $p) => $p->createClient(['VLESS TCP REALITY', 'VMess WS'], $waiting), [self::json(self::inbounds()), self::json(self::user())], ['GET /api/inbounds', 'POST /api/user']];
        yield 'createClient (a deadline, switched off)' => [static fn(ProviderInterface $p) => $p->createClient(['Trojan WS'], $fixed), [self::json(self::inbounds()), self::json(self::user()), self::json(self::user(['status' => 'disabled']))], ['GET /api/inbounds', 'POST /api/user', 'PUT /api/user/amir_1']];
        yield 'updateClient (on hold, its next plan sent back)' => [static fn(ProviderInterface $p) => $p->updateClient($waiting), [self::json($planned), self::json($planned)], ['GET /api/user/amir_1', 'PUT /api/user/amir_1']];
        yield 'updateClient (switched off, the duration it waited for overwritten)' => [static fn(ProviderInterface $p) => $p->updateClient($fixed), [self::json(self::user()), self::json(self::user(['status' => 'disabled']))], ['GET /api/user/amir_1', 'PUT /api/user/amir_1']];
        yield 'rotateClientCredentials' => [static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'), [self::json(self::user())], ['POST /api/user/amir_1/revoke_sub']];
        yield 'setClientEnabled (off)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [self::json($planned), self::json(self::user(['status' => 'disabled']))], ['GET /api/user/amir_1', 'PUT /api/user/amir_1']];
        yield 'setClientEnabled (on, back on hold)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), [self::json(self::user(['status' => 'disabled'])), self::json(self::user())], ['GET /api/user/amir_1', 'PUT /api/user/amir_1']];
        yield 'setClientEnabled (on)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), [self::json(self::user(['status' => 'disabled', 'on_hold_expire_duration' => null, 'expire' => 1893456000])), self::json(self::user())], ['GET /api/user/amir_1', 'PUT /api/user/amir_1']];
        yield 'deleteClient (an admin\'s user)' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [self::json(self::user(['admin' => self::ADMIN])), self::json(['detail' => 'User successfully deleted'])], ['GET /api/user/amir_1', 'DELETE /api/user/amir_1']];
        yield 'deleteClient (no admin\'s, switched off first; the panel\'s 500, then gone)' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [self::json($planned + ['admin' => null]), self::json(['status' => 'disabled'] + $planned), new Response(500, ['Content-Type' => 'text/plain; charset=utf-8'], 'Internal Server Error'), self::json(['detail' => 'User not found'], 404)], ['GET /api/user/amir_1', 'PUT /api/user/amir_1', 'DELETE /api/user/amir_1', 'GET /api/user/amir_1']];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient('amir_1', presence: true), [self::json(self::user())], ['GET /api/user/amir_1']];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [self::json(['username' => 'admin', 'is_sudo' => true]), $users], ['GET /api/admin', 'GET /api/users']];
        yield 'findClientByLink (a link)' => [static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://sub.example.com/sub/' . self::TOKEN)), [$users, self::json(['username' => 'amir_1']), self::json(self::user())], ['GET /api/users', 'GET /sub/' . self::TOKEN . '/info', 'GET /api/user/amir_1']];
        yield 'findClientByLink (a config)' => [static fn(ProviderInterface $p) => $p->findClientByLink(self::link('trojan://Tr0jan-Pass-1@mz.example:443')), [$users, self::json(self::user())], ['GET /api/users', 'GET /api/user/amir_1']];
        yield 'configsOf' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [self::json(self::user(['links' => ['vless://b1c0e3f4-0000-4000-8000-000000000000@mz.example:443?security=reality#amir_1']]))], ['GET /api/user/amir_1']];
        yield 'resetClientTraffic (put back on hold)' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [self::json(self::user()), self::json(self::user(['status' => 'active'])), self::json(self::user())], ['GET /api/user/amir_1', 'POST /api/user/amir_1/reset', 'PUT /api/user/amir_1']];
        yield 'resetClientTraffic (put back off)' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [self::json(self::user(['status' => 'disabled'])), self::json(self::user(['status' => 'active'])), self::json(self::user(['status' => 'disabled']))], ['GET /api/user/amir_1', 'POST /api/user/amir_1/reset', 'PUT /api/user/amir_1']];
    }

    /**
     * @param \Closure(ProviderInterface): mixed $call
     * @param list<Response> $answers
     * @param list<string> $expected
     */
    #[DataProvider('calls')]
    public function testEveryCallIsAnOperationThePanelDescribes(\Closure $call, array $answers, array $expected): void
    {
        $call($this->provider($answers));

        self::assertSame($expected === [] ? [] : ['POST /api/admin/token', ...$expected], $this->sent(), 'signed in first, then its own calls');
        foreach ($this->panel->history as $entry) {
            self::assertDocumented($entry['request']);
        }
    }

    public function testEveryProviderMethodHasACase(): void
    {
        $covered = array_unique(array_map(static fn(string $case): string => (string) strtok($case, ' '), array_keys(iterator_to_array(self::calls()))));
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(ProviderInterface::class))->getMethods());

        self::assertEqualsCanonicalizing($methods, array_values($covered), 'a ProviderInterface method without a contract case, or a case for one that is gone');
    }

    /** The request is an operation of the description, with the query, body and credentials the description gives it. */
    private static function assertDocumented(RequestInterface $request): void
    {
        $method = $request->getMethod();
        self::assertStringStartsWith(self::BASE_PATH . '/', $request->getUri()->getPath(), 'every request goes under the panel\'s address');
        $path = substr($request->getUri()->getPath(), strlen(self::BASE_PATH));

        $api = PanelDescription::of('marzban');
        [$template, $operation] = $api->operation($method, $path);
        self::assertNotNull($operation, "{$method} {$path} is not in the panel's description");
        $key = "{$method} {$template}";
        self::assertNull($misfit = $api->misaddressed($template, $operation, $path, $request->getUri()->getQuery()), "{$key}: {$misfit}");

        // The admin's token where the operation asks for it (OAuth2PasswordBearer), and nowhere else.
        self::assertSame(isset($operation['security']), $request->hasHeader('Authorization'), "{$key}: the admin's token exactly where it is asked for");
        if (isset($operation['security'])) {
            self::assertSame('Bearer jwt-1', $request->getHeaderLine('Authorization'));
        }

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
    private function provider(array $answers): ProviderInterface
    {
        $this->panel = new FakePanel();
        $this->panel->raw(self::json(['access_token' => 'jwt-1', 'token_type' => 'bearer']), ...$answers);
        $connection = new PanelConnection('https://mz.test:8000' . self::BASE_PATH);

        return new MarzbanProvider(new MarzbanClient(new PanelHttp($this->panel->client(), new NullLogger()), $connection, new PanelCredentials(AuthMode::Password, username: 'admin', password: 'pw')), $connection);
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
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function user(array $overrides = []): array
    {
        return $overrides + [
            'username' => 'amir_1',
            'status' => 'on_hold',
            'proxies' => ['vless' => ['id' => 'b1c0e3f4-0000-4000-8000-000000000000', 'flow' => '']],
            'inbounds' => ['vless' => ['VLESS TCP REALITY']],
            'expire' => null,
            'data_limit' => 1 << 30,
            'used_traffic' => 0,
            'on_hold_expire_duration' => 86_400,
            'online_at' => null,
            'created_at' => '2026-10-05T10:00:00',
            'subscription_url' => '/sub/dGVzdC10b2tlbi1zaWduZWQx',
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

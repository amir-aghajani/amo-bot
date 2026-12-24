<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Hiddify;

use App\Core\Application;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Hiddify\HiddifyClient;
use App\Modules\Providers\Drivers\Hiddify\HiddifyKeys;
use App\Modules\Providers\Drivers\Hiddify\HiddifyProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Exceptions\ProviderException;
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

/**
 * Every request the Hiddify connector sends — each ProviderInterface method's — is a route Hiddify Manager serves from
 * 10.50 on (hiddifypanel's api/v2 blueprints at v10.50.0 and v14.2.0; /users/ 14.x's alone): that method and path under
 * the admin path, its trailing slash, the key in lower case and the shop's own User-Agent, and a body only where one is
 * taken — held to the fields both 10.50's marshmallow schema (which refuses any other with a 422) and 14's pydantic one
 * describe, each of the type it says. A client's configs come from the user API (its api_user blueprint) under where the
 * customer's links start, as that user — its own UUID the key. A reflection guard keeps a case per ProviderInterface
 * method.
 */
final class HiddifyContractTest extends TestCase
{
    private const BASE = 'https://hd.example/Ad7Pq2Lm9Xc';
    private const PATH = '/Ad7Pq2Lm9Xc';
    private const KEY = '6F1C2A3B-4D5E-4F60-8A1B-2C3D4E5F6A7B';
    private const NOW = '2026-12-03 10:00:00';
    private const GIB = 1024 ** 3;
    /** amir_1's UUID on the panel. */
    private const MINE = 'b1f0c3d2-5e6f-4a7b-8c9d-0e1f2a3b4c5d';

    /** The routes the connector calls: method, path under the admin path (`{uuid}` a user's), the version that has it. */
    private const ROUTES = [
        'GET /api/v2/admin/me/',
        'GET /api/v2/panel/info/',
        'GET /api/v2/admin/server_status/',
        'GET /api/v2/admin/users/',
        'GET /api/v2/admin/all-configs/',
        'GET /api/v2/admin/user/',
        'POST /api/v2/admin/user/',
        'GET /api/v2/admin/user/{uuid}/',
        'PATCH /api/v2/admin/user/{uuid}/',
        'DELETE /api/v2/admin/user/{uuid}/',
    ];

    /** Where the customer's links start: the server's prefix the cases use. */
    private const USER_PATH = '/Us3rP4th';

    /** The user API's routes the connector calls as one user (its api_user blueprint), under where its links start. */
    private const USER_ROUTES = [
        'GET /api/v2/user/all-configs/',
    ];

    /**
     * A user's fields both schemas describe (10.50's UserSchema, 14's PostUserSchema and PatchUserSchema), with the type
     * each takes. `name` is required on a POST.
     */
    private const FIELDS = [
        'uuid' => 'uuid',
        'name' => 'string',
        'usage_limit_GB' => 'number',
        'package_days' => 'integer',
        'mode' => 'mode',
        'start_date' => 'date|null',
        'current_usage_GB' => 'number',
        'comment' => 'string',
        'telegram_id' => 'integer',
        'ed25519_private_key' => 'string',
        'ed25519_public_key' => 'string',
        'wg_pk' => 'string',
        'wg_pub' => 'string',
        'wg_psk' => 'string',
        'enable' => 'boolean',
    ];

    private const MODES = ['no_reset', 'monthly', 'weekly', 'daily'];

    private FakePanel $panel;

    protected function setUp(): void
    {
        Carbon::setTestNow(new Carbon(self::NOW, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    /**
     * @return iterable<string, array{\Closure(ProviderInterface): mixed, list<Response>, list<string>}> The call, the
     *                                                                                                   panel's answers, and the requests it sends
     */
    public static function calls(): iterable
    {
        $mine = self::MINE;
        $user = self::PATH . '/api/v2/admin/user/' . $mine . '/';
        $users = self::PATH . '/api/v2/admin/user/';
        $dated = new ClientSpec('amir_1', 30 * self::GIB, Expiry::at(new \DateTimeImmutable('2027-01-02 10:00:00 UTC')), 2, 42, '42 | amir');
        $waiting = new ClientSpec('amir_1', (int) (1.5 * self::GIB), Expiry::afterFirstUse(30 * 86_400), enabled: false);
        $endless = new ClientSpec('amir_1');
        $answer = self::answer(self::user());
        $list = self::answer([self::user()]);
        $none = self::answer(['msg' => 'You have no user'], 404);
        $missing = self::answer(['detail' => [], 'message' => 'User not found'], 404);
        // A create: its name looked for, the POST under a UUID minted in the call, the user read at it after.
        $create = ['GET ' . $users, 'POST ' . $users, 'GET ' . $users . '*'];

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), [self::answer(['name' => 'Owner', 'uuid' => strtolower(self::KEY), 'mode' => 'super_admin']), self::answer(['version' => '14.2.0'])], ['GET ' . self::PATH . '/api/v2/admin/me/', 'GET ' . self::PATH . '/api/v2/panel/info/']];
        yield 'status' => [static fn(ProviderInterface $p) => $p->status(), [self::answer(['stats' => ['system' => ['cpu_percent' => 10.0, 'num_cpus' => 2, 'ram_used' => 1.0, 'ram_total' => 2.0, 'disk_used' => 3.0, 'disk_total' => 9.0]]])], ['GET ' . self::PATH . '/api/v2/admin/server_status/']];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [], []];
        yield 'servesSubscriptions (14.x)' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [self::answer(['version' => '14.2.0']), self::answer(['users' => [], 'link_domains' => [['domain' => 'hd.example', 'kind' => 'current', 'base' => 'https://hd.example/Us3rP4th/']]])], ['GET ' . self::PATH . '/api/v2/panel/info/', 'GET ' . self::PATH . '/api/v2/admin/users/']];
        yield 'servesSubscriptions (a super admin before 14)' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [self::answer(['version' => '11.0.17']), self::answer(['mode' => 'super_admin']), self::answer(['chconfigs' => [['proxy_path_client' => 'Us3rP4th']]])], ['GET ' . self::PATH . '/api/v2/panel/info/', 'GET ' . self::PATH . '/api/v2/admin/me/', 'GET ' . self::PATH . '/api/v2/admin/all-configs/']];
        yield 'createClient (a deadline)' => [static fn(ProviderInterface $p) => $p->createClient([], $dated), [$none, $answer], $create];
        yield 'createClient (a term to start, switched off)' => [static fn(ProviderInterface $p) => $p->createClient([], $waiting), [$none, $answer], $create];
        yield 'createClient (no end, no quota)' => [static fn(ProviderInterface $p) => $p->createClient([], $endless), [$none, $answer], $create];
        yield 'updateClient' => [static fn(ProviderInterface $p) => $p->updateClient($dated), [$list, $answer], ['GET ' . $users, 'PATCH ' . $user]];
        yield 'updateClient (back to the first connection)' => [static fn(ProviderInterface $p) => $p->updateClient($waiting), [$list, $answer], ['GET ' . $users, 'PATCH ' . $user]];
        yield 'rotateClientCredentials' => [static fn(ProviderInterface $p) => HiddifyKeys::available() ? $p->rotateClientCredentials('amir_1') : null, HiddifyKeys::available() ? [$list, self::answer(['status' => 200]), $missing] : [], HiddifyKeys::available() ? ['GET ' . $users, 'PATCH ' . $user, 'GET ' . $users . '*'] : []];
        yield 'setClientEnabled' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [$list, $answer], ['GET ' . $users, 'PATCH ' . $user]];
        yield 'deleteClient' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [$list, self::answer(['status' => 200, 'msg' => 'ok'])], ['GET ' . $users, 'DELETE ' . $user]];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient('amir_1', presence: true), [$list], ['GET ' . $users]];
        yield 'findClient (none)' => [static fn(ProviderInterface $p) => $p->findClient('amir_1'), [$none], ['GET ' . $users]];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [$list], ['GET ' . $users]];
        yield 'findClientByLink' => [static fn(ProviderInterface $p) => $p->findClientByLink(ClientLink::find("https://hd.example/Us3rP4th/{$mine}/") ?? self::fail('no link')), [$answer, $list], ['GET ' . $user, 'GET ' . $users]];
        yield 'resetClientTraffic' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [$list, $answer], ['GET ' . $users, 'PATCH ' . $user]];
        yield 'configsOf' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [$list, self::answer([
            ['name' => 'Auto', 'domain' => 'ALL', 'link' => "https://sub.example.com/Us3rP4th/{$mine}/auto/#amir_1", 'protocol' => '', 'transport' => '', 'security' => '', 'type' => '', 'category' => 'subscription'],
            ['name' => 'vless reality', 'domain' => 'direct', 'link' => "vless://{$mine}@hd.example:443?security=reality&type=tcp#amir_1", 'protocol' => 'vless', 'transport' => 'tcp', 'security' => 'reality', 'type' => 'hd.example', 'category' => 'config'],
        ])], ['GET ' . $users, 'GET ' . self::USER_PATH . '/api/v2/user/all-configs/']];
    }

    /**
     * @param \Closure(ProviderInterface): mixed $call
     * @param list<Response> $answers
     * @param list<string> $expected A path ending in `*` stands for a user's own, minted in the call
     */
    #[DataProvider('calls')]
    public function testEveryCallIsARouteHiddifyServesWithFieldsItDescribes(\Closure $call, array $answers, array $expected): void
    {
        $prefix = str_contains((string) $this->dataName(), 'servesSubscriptions') ? null : 'https://sub.example.com/Us3rP4th';
        try {
            $call($this->provider($answers, $prefix));
        } catch (ProviderException $e) {
            // A minted UUID's read after a write gets the fake's "none": what counts here is what was sent.
            self::assertContains(end($expected), ['GET ' . self::PATH . '/api/v2/admin/user/*'], 'no other call may fail');
            self::assertTrue($e->mayHaveBeenDone(), $e->getMessage());
        }

        $calls = $this->panel->calls();
        self::assertCount(count($expected), $calls);
        foreach ($expected as $i => $request) {
            str_ends_with($request, '*')
                ? self::assertStringStartsWith(substr($request, 0, -1), $calls[$i])
                : self::assertSame($request, $calls[$i]);
        }
        foreach ($this->panel->history as $entry) {
            self::assertServed($entry['request']);
        }
    }

    public function testEveryProviderMethodHasACase(): void
    {
        $covered = array_unique(array_map(static fn(string $case): string => (string) strtok($case, ' '), array_keys(iterator_to_array(self::calls()))));
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(ProviderInterface::class))->getMethods());

        self::assertEqualsCanonicalizing($methods, array_values($covered), 'a ProviderInterface method without a contract case, or a case for one that is gone');
    }

    /**
     * A request: a route of ROUTES, the key and the shop's agent, a body of FIELDS where one is taken — or a route of
     * USER_ROUTES under where the links start (the server's prefix here), the user's own UUID as the key, never the
     * admin's.
     */
    private static function assertServed(RequestInterface $request): void
    {
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        if (str_starts_with($path, self::USER_PATH . '/')) {
            self::assertSame('sub.example.com', $request->getUri()->getHost(), 'where the customer\'s links start');
            self::assertContains($method . ' ' . substr($path, strlen(self::USER_PATH)), self::USER_ROUTES, "{$method} {$path}: a route of the user API");
            self::assertSame('', $request->getUri()->getQuery());
            self::assertSame(self::MINE, $request->getHeaderLine('Hiddify-API-Key'), 'the user\'s UUID in lower case, never the admin\'s key');
            self::assertSame('Amo-Connector/' . Application::VERSION, $request->getHeaderLine('User-Agent'));
            self::assertSame('', (string) $request->getBody());

            return;
        }
        self::assertStringStartsWith(self::PATH . '/api/v2/', $path, 'under the admin path');
        self::assertStringEndsWith('/', $path, 'every route with its slash');
        $route = $method . ' ' . preg_replace('#/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/#', '/{uuid}/', substr($path, strlen(self::PATH)));
        self::assertContains($route, self::ROUTES, "{$method} {$path}: a route Hiddify serves, a UUID in lower case");
        self::assertSame('', $request->getUri()->getQuery());

        self::assertSame(strtolower(self::KEY), $request->getHeaderLine('Hiddify-API-Key'));
        self::assertSame('Amo-Connector/' . Application::VERSION, $request->getHeaderLine('User-Agent'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));

        $body = (string) $request->getBody();
        if (!in_array($method, ['POST', 'PATCH'], true)) {
            self::assertSame('', $body, "{$route} takes no body");

            return;
        }
        $sent = json_decode($body, true);
        self::assertIsArray($sent);
        self::assertNotSame([], $sent);
        if ($method === 'POST') {
            self::assertArrayHasKey('name', $sent, 'required on a POST');
        }
        foreach ($sent as $field => $value) {
            self::assertArrayHasKey($field, self::FIELDS, "{$route}: «{$field}» is no field both schemas describe (before 13 a 422)");
            self::assertTrue(self::typed($value, self::FIELDS[$field]), "{$route}: «{$field}» is not a " . self::FIELDS[$field] . ': ' . json_encode($value));
        }
    }

    private static function typed(mixed $value, string $type): bool
    {
        return match ($type) {
            'uuid' => is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $value) === 1,
            'string' => is_string($value),
            'number' => is_int($value) || is_float($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            'mode' => in_array($value, self::MODES, true),
            'date|null' => $value === null || (is_string($value) && \DateTimeImmutable::createFromFormat('!Y-m-d', $value) !== false && preg_match('/^\d{4}-\d{2}-\d{2}\z/', $value) === 1),
            default => false,
        };
    }

    /** @param list<Response> $answers */
    private function provider(array $answers, ?string $prefix): ProviderInterface
    {
        $this->panel = new FakePanel();
        $this->panel->obliging = true;
        $this->panel->raw(...$answers);
        $connection = new PanelConnection(self::BASE, subscriptionUrl: $prefix);

        return new HiddifyProvider(new HiddifyClient(new PanelHttp($this->panel->client(), new NullLogger()), $connection, new PanelCredentials(AuthMode::Token, token: self::KEY)), $connection, new \DateTimeZone('Asia/Tehran'));
    }

    /**
     * A user as Hiddify answers one.
     *
     * @return array<string, mixed>
     */
    private static function user(): array
    {
        return ['id' => 1, 'uuid' => self::MINE, 'name' => 'amir_1', 'usage_limit_GB' => 30.0, 'package_days' => 30, 'mode' => 'no_reset', 'start_date' => null, 'current_usage_GB' => 0.0, 'last_online' => '0001-01-01 00:00:00', 'enable' => true, 'is_active' => true];
    }

    private static function answer(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

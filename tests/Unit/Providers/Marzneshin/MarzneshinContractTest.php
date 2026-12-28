<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Marzneshin;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Marzneshin\MarzneshinApiException;
use App\Modules\Providers\Drivers\Marzneshin\MarzneshinClient;
use App\Modules\Providers\Drivers\Marzneshin\MarzneshinProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Tests\Fakes\NullSleeper;
use Tests\Support\FakePanel;
use Tests\Support\PanelDescription;

/**
 * Every request the Marzneshin connector sends — each ProviderInterface method's, and the sign-in before them — is an
 * operation of a description of Marzneshin's API (tests/Fixtures/marzneshin-openapi.json): that method and path, only
 * documented query parameters, a body only where one is taken — JSON or a form, as described — with documented fields
 * whose values fit their schemas, and the admin's token on every operation that asks for it. Every answer the cases
 * queue fits the schema the description gives the operation. A reflection guard keeps a case per ProviderInterface
 * method.
 *
 * The description was written with this connector, from the panel's source at v0.7.4: that these pass says the connector
 * agrees with that reading, not with a live panel. Nothing here holds it to 0.6.x, which it accepts too.
 */
final class MarzneshinContractTest extends TestCase
{
    /** A reverse proxy's path in front of the panel: every request goes under it. */
    private const BASE_PATH = '/mn';

    private const KEY = '0f1e2d3c4b5a69788796a5b4c3d2e1f0';

    private FakePanel $panel;

    /** @return iterable<string, array{\Closure(ProviderInterface): mixed, list<Response>, list<string>}> The call, the panel's answers after the sign-in, and the requests it sends after it */
    public static function calls(): iterable
    {
        $waiting = new ClientSpec('amir_1', 1 << 30, Expiry::afterFirstUse(86_400), 0, 42, '42 | amir');
        $fixed = new ClientSpec('amir_1', 0, Expiry::at(new \DateTimeImmutable('2030-01-01 00:00:00 UTC')), comment: '42 | amir', enabled: false);
        $endless = new ClientSpec('amir_1');
        $held = ['expire_strategy' => 'start_on_first_use', 'usage_duration' => 86_400];
        $ends = ['data_limit' => null, 'expire_strategy' => 'fixed_date', 'expire_date' => '2030-01-01T00:00:00'];
        $off = ['enabled' => false, 'activated' => false, 'is_active' => false];
        $admin = self::json(['id' => 1, 'username' => 'admin', 'is_sudo' => true, 'enabled' => true, 'all_services_access' => false, 'modify_users_access' => true, 'service_ids' => [], 'subscription_url_prefix' => '']);
        $users = self::json(self::page([self::user()]));
        $read = ['GET /api/users/amir_1'];
        $change = ['PUT /api/users/amir_1'];
        $make = ['POST /api/users'];

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), [$users, $admin], ['GET /api/users', 'GET /api/admins/current']];
        yield 'testConnection (more users than a page)' => [static fn(ProviderInterface $p) => $p->testConnection(), [self::json(['total' => 900] + self::page([self::user()])), ...array_fill(0, 3, self::json(self::page([]))), $admin], [...array_fill(0, 4, 'GET /api/users'), 'GET /api/admins/current']];
        yield 'status (nothing to ask)' => [
            static function (ProviderInterface $p): void {
                try {
                    $p->status();
                } catch (UnsupportedOperationException) {
                    // The panel reports no host statistics: what is checked here is that nothing is asked for them.
                }
            },
            [],
            [],
        ];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [self::json(self::page([['id' => 1, 'name' => 'Germany', 'inbound_ids' => [1, 5], 'user_ids' => [7]], ['id' => 2, 'name' => null, 'inbound_ids' => [], 'user_ids' => []]]))], ['GET /api/services']];
        yield 'servesSubscriptions' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [], []];
        yield 'createClient (a term from the first connection)' => [static fn(ProviderInterface $p) => $p->createClient(['1', '3'], $waiting), [self::json(self::user($held + ['service_ids' => [1, 3]]))], $make];
        yield 'createClient (no quota, no end)' => [static fn(ProviderInterface $p) => $p->createClient(['1'], $endless), [self::json(self::user(['data_limit' => null]))], $make];
        yield 'createClient (a deadline, switched off)' => [static fn(ProviderInterface $p) => $p->createClient(['1'], $fixed), [self::json(self::user($ends)), self::json(self::user($off + $ends))], [...$make, 'POST /api/users/amir_1/disable']];
        yield 'createClient (without a service the panel dropped, taken back)' => [
            static function (ProviderInterface $p) use ($waiting): void {
                try {
                    $p->createClient(['1', '9'], $waiting);
                } catch (MarzneshinApiException) {
                    // The refusal the case is about: what is checked here is the delete it sent first.
                }
            },
            [self::json(self::user($held)), self::json(new \stdClass())],
            [...$make, 'DELETE /api/users/amir_1'],
        ];
        yield 'updateClient (a term from the first connection)' => [static fn(ProviderInterface $p) => $p->updateClient($waiting), [self::json(self::user($held)), self::json(self::user($held))], [...$read, ...$change]];
        yield 'updateClient (its activation deadline moved away)' => [static fn(ProviderInterface $p) => $p->updateClient($waiting), [self::json(self::user()), self::json(self::user($held + ['activation_deadline' => '2026-01-01T00:00:00'])), self::json(self::user($held + ['activation_deadline' => '9999-12-31T00:00:00']))], [...$read, ...$change, ...$change]];
        yield 'updateClient (no end, switched back on first)' => [static fn(ProviderInterface $p) => $p->updateClient($endless), [self::json(self::user($off)), self::json(self::user()), self::json(self::user(['data_limit' => null]))], [...$read, 'POST /api/users/amir_1/enable', ...$change]];
        yield 'updateClient (off its nodes though active, sent there first)' => [static fn(ProviderInterface $p) => $p->updateClient($waiting), [self::json(self::user(['activated' => false])), self::json(self::user($off)), self::json(self::user()), self::json(self::user($held))], [...$read, 'POST /api/users/amir_1/disable', 'POST /api/users/amir_1/enable', ...$change]];
        yield 'updateClient (a deadline, kept off)' => [static fn(ProviderInterface $p) => $p->updateClient($fixed), [self::json(self::user($off + $ends))], $change];
        yield 'rotateClientCredentials' => [static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'), [self::json(self::user(['sub_revoked_at' => '2026-12-28T10:00:00.123456']))], ['POST /api/users/amir_1/revoke_sub']];
        yield 'setClientEnabled (off)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [self::json(self::user($off))], ['POST /api/users/amir_1/disable']];
        yield 'setClientEnabled (on already)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), [self::json(['detail' => 'User is already enabled'], 409), self::json(self::user())], ['POST /api/users/amir_1/enable', ...$read]];
        yield 'deleteClient' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [self::json(new \stdClass())], ['DELETE /api/users/amir_1']];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient('amir_1', presence: true), [self::json(self::user(['online_at' => '2026-12-28T11:59:30.5']))], $read];
        yield 'findClient (none)' => [static fn(ProviderInterface $p) => $p->findClient('amir_1'), [self::json(['detail' => 'User not found'], 404)], $read];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [$admin, $users], ['GET /api/admins/current', 'GET /api/users']];
        yield 'findClientByLink (a link that names its user)' => [static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://mn.example/sub/reza_shop/' . self::KEY)), [self::json(self::user(['username' => 'reza_shop']))], ['GET /api/users/reza_shop']];
        yield 'findClientByLink (a config)' => [static fn(ProviderInterface $p) => $p->findClientByLink(self::link('trojan://' . hash('xxh128', self::KEY) . '@de.example:443')), [$users], ['GET /api/users']];
        yield 'configsOf' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [self::json(self::user()), new Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], base64_encode('trojan://pw@de.example:443#DE'))], [...$read, 'GET /sub/amir_1/' . self::KEY . '/v2ray']];
        yield 'resetClientTraffic' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [self::json(self::user(['traffic_reset_at' => '2026-12-28T10:00:00']))], ['POST /api/users/amir_1/reset']];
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

        self::assertSame($expected === [] ? [] : ['POST /api/admins/token', ...$expected], $this->sent(), 'signed in first, then its own calls');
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

    /** What the connector leans on is in the description by the panel's names, and what it goes without is not there. */
    public function testTheDescriptionHasWhatSetsMarzneshinApart(): void
    {
        $api = PanelDescription::of('marzneshin');
        $schemas = $api->spec['components']['schemas'];

        self::assertSame([], array_diff(['service_ids', 'expire_strategy', 'usage_duration', 'activation_deadline', 'key'], array_keys($schemas['UserCreate']['properties'])));
        self::assertSame(['username'], $schemas['UserModify']['required'], 'a change names its user in the body too');
        $answered = array_keys($schemas['UserResponse']['properties']);
        self::assertSame([], array_diff(['sub_revoked_at', 'enabled', 'is_active', 'subscription_url'], $answered), 'the field the floor is told by among them');
        self::assertSame([], array_values(array_intersect(['status', 'links', 'ip_limit', 'device_limit'], $answered)), 'no status, no configs, no limit of devices');
        self::assertSame(100, $api->spec['paths']['/api/users']['get']['parameters'][10]['schema']['maximum'], 'the most users a page');
        self::assertSame('0.1.0', $api->spec['info']['version'], 'what every release says of itself: no version to hold a floor to');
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

        $api = PanelDescription::of('marzneshin');
        [$template, $operation] = $api->operation($method, $path);
        self::assertNotNull($operation, "{$method} {$path} is not in the panel's description");
        $key = "{$method} {$template}";
        // The panel takes `username` as a list, repeated in the query: one of it is a list of one, which PHP reads as text.
        $query = str_replace('username=', 'username[]=', $request->getUri()->getQuery());
        self::assertNull($misfit = $api->misaddressed($template, $operation, $path, $query), "{$key}: {$misfit}");

        // The admin's token where the operation asks for it (OAuth2PasswordBearer), and nowhere else.
        self::assertSame(isset($operation['security']) ? 'Bearer jwt-1' : '', $request->getHeaderLine('Authorization'), "{$key}: the admin's token exactly where it is asked for");

        $described = $operation['responses'][(string) $answer->getStatusCode()]['content'] ?? null;
        self::assertIsArray($described, "{$key}: the answer queued is one the description gives it");
        $type = (string) array_key_first($described);
        self::assertStringStartsWith($type, $answer->getHeaderLine('Content-Type'), $key);
        $said = (string) $answer->getBody();
        self::assertNull($misfit = $api->misfit($type === 'application/json' ? json_decode($said, true) : $said, $described[$type]['schema'], 'the answer'), "{$key}: {$misfit}");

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
        $this->panel->raw(self::token(), ...$answers);
        $connection = new PanelConnection('https://mn.test:8000' . self::BASE_PATH);

        return new MarzneshinProvider(new MarzneshinClient(new PanelHttp($this->panel->client(), new NullLogger()), $connection, new PanelCredentials(AuthMode::Password, username: 'admin', password: 'pw')), $connection, new NullLogger(), new NullSleeper());
    }

    private static function token(): Response
    {
        return self::json(['access_token' => 'jwt-1', 'is_sudo' => true, 'token_type' => 'bearer']);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function page(array $items): array
    {
        return ['items' => $items, 'total' => count($items), 'page' => 1, 'size' => 100, 'pages' => 1];
    }

    /**
     * A user as Marzneshin answers one: switched on, endless, in one service.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function user(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7,
            'username' => 'amir_1',
            'expire_strategy' => 'never',
            'expire_date' => null,
            'usage_duration' => null,
            'activation_deadline' => null,
            'key' => self::KEY,
            'data_limit' => 1 << 30,
            'data_limit_reset_strategy' => 'no_reset',
            'note' => '42 | amir',
            'sub_updated_at' => null,
            'sub_last_user_agent' => null,
            'online_at' => null,
            'activated' => true,
            'is_active' => true,
            'expired' => false,
            'data_limit_reached' => false,
            'enabled' => true,
            'used_traffic' => 0,
            'lifetime_used_traffic' => 0,
            'sub_revoked_at' => null,
            'created_at' => '2026-12-01T10:00:00',
            'service_ids' => [1],
            'subscription_url' => '/sub/amir_1/' . self::KEY,
            'owner_username' => 'admin',
            'traffic_reset_at' => null,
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

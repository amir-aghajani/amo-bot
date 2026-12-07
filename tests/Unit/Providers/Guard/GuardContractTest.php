<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Guard;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Guard\GuardClient;
use App\Modules\Providers\Drivers\Guard\GuardProvider;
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

/**
 * Every request the Guard connector sends — each ProviderInterface method's, and an admin's sign-in — is an operation of
 * Guard's own description (tests/Fixtures/guard-openapi.json: the Swagger 2.0 its panels serve, trimmed to those
 * operations and converted to OpenAPI 3.0): that method and path, only documented query parameters within their bounds,
 * the admin's key in `X-API-Key` where the description secures the operation and nothing where it does not, and a body
 * only where one is taken — held to its schema: no field it does not describe, every value of the type it says. The
 * panel's answers in each case are held to the description too, so the connector is tried on what Guard writes. A
 * reflection guard keeps a case per ProviderInterface method.
 */
final class GuardContractTest extends TestCase
{
    private const KEY = 'gk_3f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a';

    /** The key an admin's sign-in answers with, which the calls after it carry. */
    private const ADMIN_KEY = 'b7a1d2e4f6a8c0b3d5e3f9a1c7e2b8d6';

    private const NOW = '2026-12-06 10:00:00';
    private const GIB = 1024 ** 3;
    private const MONTH = 30 * 86400;
    private const ACCESS_KEY = '0123456789abcdef0123456789abcdef';
    private const SERVER_KEY = 'b1c0e3f4-1234-4abc-8def-0123456789ab';

    /** @var array<string, mixed>|null */
    private static ?array $spec = null;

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
     * @return iterable<string, array{\Closure(ProviderInterface): mixed, list<Response>, list<string>, bool}> The call,
     *                                                                                                         the panel's answers, the requests it sends, and whether it signs in
     */
    public static function calls(): iterable
    {
        $deadline = new \DateTimeImmutable('2027-01-05 10:00:00 UTC');
        $dated = new ClientSpec('amir_1', 30 * self::GIB, Expiry::at($deadline), 2, 42, '42 | amir');
        $waiting = new ClientSpec('amir_1', self::GIB, Expiry::afterFirstUse(self::MONTH), comment: 'web#5 | USER', enabled: false);
        $one = self::json(200, self::lookup([self::subscription()]));
        $off = self::json(200, self::lookup([self::subscription(['enabled' => false])]));
        $page = self::json(200, self::page([self::subscription(['id' => 8, 'username' => 'sara_2', 'access_key' => 'ffffffffffffffffffffffffffffffff', 'server_key' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d']), self::subscription()]));
        $status = static function (ProviderInterface $p): void {
            try {
                $p->status();
            } catch (UnsupportedOperationException) {
                // Guard reports no host statistics: nothing asked.
            }
        };

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), [self::json(200, self::admin())], ['GET /api/admins/current'], false];
        yield 'testConnection (an admin\'s sign-in)' => [static fn(ProviderInterface $p) => $p->testConnection(), [self::json(200, ['token' => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2ln', 'type' => 'bearer', 'admin' => self::admin()]), self::json(200, self::admin())], ['POST /api/admins/token', 'GET /api/admins/current'], true];
        yield 'status' => [$status, [], [], false];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [self::json(200, self::page([self::serviceRow(3, 'Germany'), self::serviceRow(4, 'Netherlands')]))], ['GET /api/services'], false];
        yield 'servesSubscriptions' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [], [], false];
        yield 'createClient (a deadline, two services)' => [static fn(ProviderInterface $p) => $p->createClient(['3', '4'], $dated), [self::json(201, [self::subscription(['services' => [3, 4], 'limit_expire' => $deadline->getTimestamp()])])], ['POST /api/subscriptions'], false];
        yield 'createClient (a term from the first use, switched off)' => [static fn(ProviderInterface $p) => $p->createClient(['3'], $waiting), [self::json(201, [self::subscription()]), self::json(200, [self::subscription(['enabled' => false])])], ['POST /api/subscriptions', 'POST /api/subscriptions/disable'], false];
        yield 'createClient (no end, unlimited)' => [static fn(ProviderInterface $p) => $p->createClient(['3'], new ClientSpec('amir_1')), [self::json(201, [self::subscription(['limit_usage' => 0, 'limit_expire' => 0])])], ['POST /api/subscriptions'], false];
        yield 'updateClient (a deadline, another customer)' => [static fn(ProviderInterface $p) => $p->updateClient($dated), [self::json(200, self::lookup([self::subscription(['telegram_id' => '41'])])), self::json(200, [self::subscription(['limit_expire' => $deadline->getTimestamp()])])], ['GET /api/subscriptions', 'PUT /api/subscriptions'], false];
        yield 'updateClient (none, its Telegram id cleared)' => [static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1')), [$one, self::json(200, [self::subscription(['limit_usage' => 0, 'limit_expire' => 0])])], ['GET /api/subscriptions', 'PUT /api/subscriptions'], false];
        yield 'rotateClientCredentials' => [static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'), [$one, self::json(200, [self::subscription(['access_key' => 'fedcba9876543210fedcba9876543210', 'subscription_link' => 'https://sub.example.com/guard/fedcba9876543210fedcba9876543210'])])], ['GET /api/subscriptions', 'POST /api/subscriptions/revoke'], false];
        yield 'setClientEnabled (off)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [$one, self::json(200, [self::subscription(['enabled' => false])])], ['GET /api/subscriptions', 'POST /api/subscriptions/disable'], false];
        yield 'setClientEnabled (on)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), [$off, self::json(200, [self::subscription()])], ['GET /api/subscriptions', 'POST /api/subscriptions/enable'], false];
        yield 'deleteClient' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [$one, self::json(200, ['message' => '1 subscription(s) deleted'])], ['GET /api/subscriptions', 'DELETE /api/subscriptions'], false];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient('amir_1', presence: true), [$one], ['GET /api/subscriptions'], false];
        yield 'findClient (none)' => [static fn(ProviderInterface $p) => $p->findClient('amir_1'), [self::json(200, self::lookup([]))], ['GET /api/subscriptions'], false];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [$page], ['GET /api/subscriptions'], false];
        yield 'findClientByLink (a link)' => [static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://sub.example.com/guard/' . self::ACCESS_KEY)), [$page], ['GET /api/subscriptions'], false];
        yield 'findClientByLink (a config)' => [static fn(ProviderInterface $p) => $p->findClientByLink(self::link('vless://' . self::SERVER_KEY . '@de1.example.com:443?security=reality#amir_1')), [$page], ['GET /api/subscriptions'], false];
        yield 'resetClientTraffic' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [self::json(200, self::lookup([self::subscription(['total_usage' => 5 * self::GIB])])), self::json(200, [self::subscription(['total_usage' => 5 * self::GIB, 'reset_usage' => 5 * self::GIB])])], ['GET /api/subscriptions', 'POST /api/subscriptions/reset'], false];
        yield 'configsOf' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [$one, self::json(200, ['username' => 'amir_1', 'links' => [['label' => 'Germany', 'link' => 'vless://' . self::SERVER_KEY . '@de1.example.com:443?security=reality&type=tcp#Germany', 'link_name' => 'Germany']]])], ['GET /api/subscriptions', 'GET /api/subscriptions/amir_1/links'], false];
    }

    /**
     * @param \Closure(ProviderInterface): mixed $call
     * @param list<Response> $answers
     * @param list<string> $expected
     */
    #[DataProvider('calls')]
    public function testEveryCallIsAnOperationThePanelDescribes(\Closure $call, array $answers, array $expected, bool $signIn): void
    {
        $call($this->provider($answers, $signIn));

        self::assertSame($expected, $this->panel->calls());
        foreach ($this->panel->history as $i => $entry) {
            $key = self::assertDocumented($entry['request'], $signIn ? self::ADMIN_KEY : self::KEY);
            self::assertAnswerDescribed($key, $answers[$i]);
        }
    }

    public function testEveryProviderMethodHasACase(): void
    {
        $covered = array_unique(array_map(static fn(string $case): string => (string) strtok($case, ' '), array_keys(iterator_to_array(self::calls()))));
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(ProviderInterface::class))->getMethods());

        self::assertEqualsCanonicalizing($methods, array_values($covered), 'a ProviderInterface method without a contract case, or a case for one that is gone');
    }

    /** The fixture keeps the operations the connector calls, and those alone. */
    public function testTheDescriptionIsTrimmedToTheOperationsTheConnectorCalls(): void
    {
        $called = [];
        foreach (self::calls() as [$call, $answers, , $signIn]) {
            $call($this->provider($answers, $signIn));
            foreach ($this->panel->history as $entry) {
                [$template] = self::operation($entry['method'], $entry['path']);
                $called[] = "{$entry['method']} {$template}";
            }
        }

        $kept = [];
        foreach (self::spec()['paths'] as $template => $operations) {
            foreach (array_keys($operations) as $method) {
                $kept[] = strtoupper($method) . " {$template}";
            }
        }
        self::assertEqualsCanonicalizing($kept, array_values(array_unique($called)));
    }

    /** The fixture is Guard's own description, trimmed and converted, and says so. */
    public function testTheDescriptionIsGuardsOwnTrimmedAndConverted(): void
    {
        self::assertStringContainsString("Guard's own description", (string) (self::spec()['x-trimmed-from'] ?? ''));
        self::assertStringContainsString('converted to OpenAPI 3.0', (string) (self::spec()['x-trimmed-from'] ?? ''));
        self::assertSame('Management API', self::spec()['info']['title']);
        self::assertSame(['type' => 'apiKey', 'name' => 'X-API-Key', 'in' => 'header'], array_intersect_key(self::spec()['components']['securitySchemes']['BearerAuth'], ['type' => true, 'name' => true, 'in' => true]));
    }

    /**
     * The request is an operation of the description, with the path, query, credentials and body the panel takes.
     *
     * @return string Its "METHOD template"
     */
    private static function assertDocumented(RequestInterface $request, string $key): string
    {
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        self::assertStringStartsWith('/api/', $path, 'every request goes under /api at the panel\'s root');

        [$template, $operation] = self::operation($method, $path);
        self::assertNotNull($operation, "{$method} {$path} is not in the panel's description");
        $call = "{$method} {$template}";
        /** @var list<array<string, mixed>> $parameters */
        $parameters = $operation['parameters'] ?? [];

        parse_str($request->getUri()->getQuery(), $query);
        $described = array_column(array_filter($parameters, static fn(array $parameter): bool => $parameter['in'] === 'query'), null, 'name');
        self::assertSame([], array_values(array_diff(array_keys($query), array_keys($described))), "{$call} is sent query parameters the panel does not describe");
        foreach ($query as $name => $value) {
            $schema = $described[$name]['schema'];
            self::assertNull(self::misfit(self::typed((string) $value, $schema), $schema, (string) $name), "{$call}: ?{$name}={$value}");
        }

        // The admin's key where the description secures the operation (its BearerAuth is an API key in X-API-Key); none
        // on the sign-in, which it leaves open.
        if (isset($operation['security'])) {
            self::assertContains(['BearerAuth' => []], $operation['security'], "{$call} takes the admin's key");
            self::assertSame($key, $request->getHeaderLine('X-API-Key'), "{$call}: the admin's key");
        } else {
            self::assertSame('', $request->getHeaderLine('X-API-Key'), "{$call} is open: no key");
        }
        self::assertSame('', $request->getHeaderLine('Authorization'), "{$call}: the description knows no bearer");

        $body = (string) $request->getBody();
        if (!isset($operation['requestBody'])) {
            self::assertSame('', $body, "{$call} takes no body");

            return $call;
        }

        self::assertStringStartsWith('application/json', $request->getHeaderLine('Content-Type'), "{$call} takes JSON");
        $sent = json_decode($body, true);
        self::assertIsArray($sent, "{$call} is sent JSON");
        $schema = $operation['requestBody']['content']['application/json']['schema'];
        self::assertNull(self::misfit($sent, $schema, 'body', request: true), "{$call}: " . self::misfit($sent, $schema, 'body', request: true));

        return $call;
    }

    /** The panel's answer in the case is one the description gives for that status. */
    private static function assertAnswerDescribed(string $call, Response $answer): void
    {
        [$method, $template] = explode(' ', $call, 2);
        $status = (string) $answer->getStatusCode();
        $described = self::spec()['paths'][$template][strtolower($method)]['responses'][$status] ?? null;
        self::assertNotNull($described, "{$call} answers no {$status}");

        $schema = $described['content']['application/json']['schema'] ?? null;
        if ($schema === null) {
            self::assertSame('', (string) $answer->getBody(), "{$call}: {$status} has no content");

            return;
        }
        $body = json_decode((string) $answer->getBody(), true);
        self::assertNull(self::misfit($body, $schema, 'answer'), "{$call} {$status}: " . self::misfit($body, $schema, 'answer'));
    }

    /**
     * Why `$value` is not what `$schema` describes — the part of OpenAPI 3.0 this description uses: $ref, allOf, oneOf,
     * type, nullable, enum, pattern, lengths, bounds, maxItems, properties (none it does not describe; in a request, none
     * it marks read-only), required, items —; null when it is.
     *
     * @param array<string, mixed> $schema
     */
    private static function misfit(mixed $value, array $schema, string $at, bool $request = false): ?string
    {
        if (isset($schema['$ref'])) {
            return self::misfit($value, self::spec()['components']['schemas'][substr($schema['$ref'], strlen('#/components/schemas/'))], $at, $request);
        }
        if (isset($schema['oneOf'])) {
            $fits = array_filter($schema['oneOf'], static fn(array $branch): bool => self::misfit($value, $branch, $at, $request) === null);

            return count($fits) === 1 ? null : "{$at} fits " . count($fits) . ' of the shapes it may take';
        }
        if ($value === null) {
            return ($schema['nullable'] ?? false) === true || (!isset($schema['type']) && !isset($schema['allOf'])) ? null : "{$at} is null";
        }
        foreach ($schema['allOf'] ?? [] as $branch) {
            $misfit = self::misfit($value, $branch, $at, $request);
            if ($misfit !== null) {
                return $misfit;
            }
        }

        $type = $schema['type'] ?? null;
        $fits = match ($type) {
            null => true,
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'number' => is_int($value) || is_float($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            default => false,
        };
        if (!$fits) {
            return "{$at} is no {$type}: " . json_encode($value);
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            return "{$at} " . json_encode($value) . ' is none of ' . json_encode($schema['enum'], JSON_UNESCAPED_SLASHES);
        }
        if (is_string($value)) {
            if (isset($schema['pattern']) && preg_match('~' . str_replace('~', '\~', (string) $schema['pattern']) . '~u', $value) !== 1) {
                return "{$at} " . json_encode($value) . " does not match {$schema['pattern']}";
            }
            if (mb_strlen($value) < ($schema['minLength'] ?? 0) || mb_strlen($value) > ($schema['maxLength'] ?? PHP_INT_MAX)) {
                return "{$at} " . json_encode($value) . ' is not of the length described';
            }
        }
        if ((is_int($value) || is_float($value)) && (($schema['minimum'] ?? null) !== null && $value < $schema['minimum'] || isset($schema['maximum']) && $value > $schema['maximum'])) {
            return "{$at} {$value} is out of its bounds";
        }
        if ($type === 'array') {
            if (count($value) > ($schema['maxItems'] ?? PHP_INT_MAX)) {
                return "{$at} has more than {$schema['maxItems']} items";
            }
            foreach ($value as $i => $item) {
                $misfit = self::misfit($item, $schema['items'] ?? [], "{$at}[{$i}]", $request);
                if ($misfit !== null) {
                    return $misfit;
                }
            }
        }
        if ($type === 'object') {
            foreach ($schema['required'] ?? [] as $field) {
                if (!array_key_exists($field, $value)) {
                    return "{$at}.{$field} is required";
                }
            }
            $others = $schema['additionalProperties'] ?? null;
            foreach ($value as $field => $item) {
                $property = $schema['properties'][$field] ?? (is_array($others) ? $others : ($others === true ? [] : null));
                if ($property === null) {
                    return "{$at}.{$field} is not described";
                }
                if ($request && ($property['readOnly'] ?? false) === true) {
                    return "{$at}.{$field} is read-only";
                }
                $misfit = self::misfit($item, $property, "{$at}.{$field}", $request);
                if ($misfit !== null) {
                    return $misfit;
                }
            }
        }

        return null;
    }

    /**
     * A query's text as the value its schema types it: a number for a number, a switch for a switch, the text otherwise.
     *
     * @param array<string, mixed> $schema
     */
    private static function typed(string $text, array $schema): mixed
    {
        return match ($schema['type'] ?? null) {
            'integer', 'number' => preg_match('/^-?\d+$/', $text) === 1 ? (int) $text : (is_numeric($text) ? (float) $text : $text),
            'boolean' => in_array($text, ['true', 'false'], true) ? $text === 'true' : $text,
            default => $text,
        };
    }

    /**
     * The described operation `$method $path` is, with the template that matched.
     *
     * @return array{string, array<string, mixed>|null}
     */
    private static function operation(string $method, string $path): array
    {
        foreach (self::spec()['paths'] as $template => $operations) {
            $pattern = '#^' . preg_replace('/\\\{([^}]+)\\\}/', '(?<$1>[^/]+)', preg_quote((string) $template, '#')) . '$#';
            if (preg_match($pattern, $path) === 1 && isset($operations[strtolower($method)])) {
                return [(string) $template, $operations[strtolower($method)]];
            }
        }

        return [$path, null];
    }

    /** @return array<string, mixed> */
    private static function spec(): array
    {
        return self::$spec ??= json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/guard-openapi.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The connector on a panel answering `$answers` in order — with the admin's key, or signing in with its username and
     * password (`$signIn`).
     *
     * @param list<Response> $answers
     */
    private function provider(array $answers, bool $signIn): ProviderInterface
    {
        $this->panel = new FakePanel();
        $this->panel->raw(...$answers);
        $connection = new PanelConnection('https://guard.example');
        $credentials = $signIn ? new PanelCredentials(AuthMode::Password, username: 'admin', password: 'Adm1n-Pass-0123') : new PanelCredentials(AuthMode::Token, token: self::KEY);

        return new GuardProvider(new GuardClient(new PanelHttp($this->panel->client(), new NullLogger()), $connection, $credentials), $connection);
    }

    /**
     * A subscription as Guard answers one (SubcriptionResponse): on hold for a month.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function subscription(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7,
            'username' => 'amir_1',
            'owner_id' => 2,
            'owner_username' => 'seller1',
            'enabled' => true,
            'activated' => false,
            'access_key' => self::ACCESS_KEY,
            'server_key' => self::SERVER_KEY,
            'subscription_link' => 'https://sub.example.com/guard/' . self::ACCESS_KEY,
            'services' => [3],
            'limit_usage' => 30 * self::GIB,
            'limit_expire' => -self::MONTH,
            'total_usage' => 0,
            'reset_usage' => 0,
            'on_hold_since' => '2026-12-06T09:00:00Z',
            'on_hold_timeout_days' => 0,
            'expiry_grace_days' => 0,
            'limited_grace_days' => 0,
            'created_at' => '2026-12-06T09:00:00Z',
            'updated_at' => '2026-12-06T09:00:00Z',
            'expired_at' => '0001-01-01T00:00:00Z',
            'limited_at' => '0001-01-01T00:00:00Z',
            'first_online_at' => '0001-01-01T00:00:00Z',
            'last_online_at' => '0001-01-01T00:00:00Z',
            'last_request_at' => '0001-01-01T00:00:00Z',
            'last_reset_at' => '0001-01-01T00:00:00Z',
            'last_revoke_at' => '0001-01-01T00:00:00Z',
            'last_client_agent' => '',
            'note' => '42 | amir',
            'telegram_id' => '42',
            'phone' => '',
            'email' => '',
            'renewals' => [],
        ];
    }

    /** @return array<string, mixed> GET /api/admins/current for a seller (AdminResponse), its key in it. */
    private static function admin(): array
    {
        return ['id' => 2, 'username' => 'seller1', 'role' => 'seller', 'enabled' => true, 'api_key' => self::ADMIN_KEY, 'all_services' => false, 'services' => [['id' => 3, 'name' => 'Germany']], 'subscription_prefix' => 'https://sub.example.com', 'subscription_tag' => 'guard', 'user_limit' => 0, 'usage_limit' => 0];
    }

    /** @return array<string, mixed> A service as GET /api/services lists it to a seller (ServiceResponse). */
    private static function serviceRow(int $id, string $name): array
    {
        return ['id' => $id, 'name' => $name, 'nodes' => [], 'admin_ids' => [], 'auto_node_ids' => [], 'created_at' => '2026-11-01T10:00:00Z', 'updated_at' => '2026-11-01T10:00:00Z'];
    }

    /**
     * A page of a list (PaginatedResponse).
     *
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function page(array $items): array
    {
        return ['items' => $items, 'page' => 1, 'limit' => 100, 'total' => count($items)];
    }

    /**
     * The list filtered to one name, as a lookup asks it.
     *
     * @param list<array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private static function lookup(array $items): array
    {
        return ['items' => $items, 'page' => 1, 'limit' => 100, 'total' => count($items)];
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    private static function link(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("No link in {$text}.");
    }
}

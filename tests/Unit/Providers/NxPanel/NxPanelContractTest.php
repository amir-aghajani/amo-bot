<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\NxPanel;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\NxPanel\NxPanelClient;
use App\Modules\Providers\Drivers\NxPanel\NxPanelProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;

/**
 * Every request the NX-Panel connector sends — each ProviderInterface method's — is an operation of NX-Panel's own
 * description (tests/Fixtures/nxpanel-openapi.json: the one its docs publish, trimmed to those operations), served
 * under /api/v1 as the description says every path is: that method and path, a path's id an integer, only documented
 * query parameters and headers within their bounds, the token as the bearer, and a body only where one is taken — held to
 * its schema: no field it does not describe, none it marks read-only, every value of the type and range it says. The
 * panel's answers in each case are held to the description too (a list in the /api/v1 envelope), so the connector is
 * tried on what NX-Panel writes. A reflection guard keeps a case per ProviderInterface method.
 */
final class NxPanelContractTest extends TestCase
{
    /** The panel's secret path: every request goes under it. */
    private const BASE_PATH = '/k3Yp9';

    /** The frozen contract every path is served under as well. */
    private const V1 = '/api/v1';

    private const TOKEN = 'nxt_4f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a8c0b3d5e';
    private const NOW = '2026-12-03 10:00:00';
    private const GIB = 1024 ** 3;
    private const UUID = 'b1c0e3f4-1234-4abc-8def-0123456789ab';
    private const SUB_ID = 'a1b2c3d4e5f60718';

    /** What a rotation's answers carry for the subscription id it sent. */
    private const NEW_SUB_ID = 'NEWSUBID00000000';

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
     * @return iterable<string, array{\Closure(ProviderInterface): mixed, list<Response>, list<string>}> The call, the
     *                                                                                                   panel's answers, and the requests it sends
     */
    public static function calls(): iterable
    {
        $dated = new ClientSpec('amir_1', 30 * self::GIB, Expiry::at(new \DateTimeImmutable('2030-01-01 00:00:00 UTC')), 2, 42, '42 | amir');
        $waiting = new ClientSpec('amir_1', self::GIB, Expiry::afterFirstUse(2_592_000), comment: '42 | amir', enabled: false);
        $endless = new ClientSpec('amir_1');
        $page = self::json(200, self::page([self::user(), self::user(['id' => 8, 'name' => 'sara_2', 'subId' => 'ffeeddccbbaa9988', 'config' => ['uuid' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d']])]));
        $one = self::json(200, self::page([self::user()]));
        $bare = self::user();
        unset($bare['subUrl']);
        $moved = ['subId' => self::NEW_SUB_ID, 'subUrl' => 'https://sub.example.com/sub/' . self::NEW_SUB_ID];
        $kept = static function (ProviderInterface $p): void {
            try {
                $p->rotateClientCredentials('amir_1');
            } catch (UnsupportedOperationException) {
                // The panel's link did not follow the id: put back.
            }
        };

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), [self::json(200, self::me()), self::json(200, self::info())], ['GET /api/v1/me', 'GET /api/v1/panel/info']];
        yield 'status' => [static fn(ProviderInterface $p) => $p->status(), [self::json(200, self::info())], ['GET /api/v1/panel/info']];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [self::json(200, self::page([self::template(3, 'Germany'), self::template(4, 'Netherlands')]))], ['GET /api/v1/templates']];
        yield 'servesSubscriptions' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [], []];
        yield 'createClient (a deadline, two templates)' => [static fn(ProviderInterface $p) => $p->createClient(['3', '4'], $dated), [self::json(200, self::user(['expiry' => 1893456000, 'duration' => 0]))], ['POST /api/v1/users']];
        yield 'createClient (a term to start, switched off)' => [static fn(ProviderInterface $p) => $p->createClient(['3'], $waiting), [self::json(200, self::user(['enable' => false, 'disabledReason' => 'manual']))], ['POST /api/v1/users']];
        yield 'createClient (no end, an answer without its link)' => [static fn(ProviderInterface $p) => $p->createClient(['3'], $endless), [self::json(200, $bare), self::json(200, self::user(['duration' => 0]))], ['POST /api/v1/users', 'GET /api/v1/users/7']];
        yield 'updateClient (a deadline, other contacts kept)' => [static fn(ProviderInterface $p) => $p->updateClient($dated), [self::json(200, self::page([self::user(['contact' => ['telegram_id' => '41', 'email' => 'amir@example.com']])])), self::json(200, self::user())], ['GET /api/v1/users', 'PATCH /api/v1/users/7']];
        yield 'updateClient (kept off, out of its time)' => [static fn(ProviderInterface $p) => $p->updateClient($waiting), [self::json(200, self::page([self::user(['enable' => false, 'disabledReason' => 'expiry', 'duration' => 0, 'expiry' => 1796200000])])), self::json(200, self::user()), self::json(200, self::user(['enable' => false, 'disabledReason' => 'manual']))], ['GET /api/v1/users', 'PATCH /api/v1/users/7', 'PATCH /api/v1/users/7']];
        yield 'updateClient (a term running, no Telegram id)' => [static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', 0, Expiry::afterFirstUse(2_592_000))), [self::json(200, self::page([self::user(['activatedAt' => 1796000000, 'expiry' => 1798592000])])), self::json(200, self::user())], ['GET /api/v1/users', 'PATCH /api/v1/users/7']];
        yield 'rotateClientCredentials' => [static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'), [$one, self::json(200, self::user($moved)), self::json(200, self::user($moved))], ['GET /api/v1/users', 'PATCH /api/v1/users/7', 'PATCH /api/v1/users/7']];
        yield 'rotateClientCredentials (the link kept, the id put back)' => [$kept, [$one, self::json(200, self::user(['subId' => 'x0x0x0x0x0x0x0x0'])), self::json(200, self::user())], ['GET /api/v1/users', 'PATCH /api/v1/users/7', 'PATCH /api/v1/users/7']];
        yield 'setClientEnabled (off)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [$one, self::json(200, self::user(['enable' => false, 'disabledReason' => 'manual']))], ['GET /api/v1/users', 'PATCH /api/v1/users/7']];
        yield 'deleteClient' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [$one, new Response(200)], ['GET /api/v1/users', 'DELETE /api/v1/users/7']];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient('amir_1', presence: true), [$page], ['GET /api/v1/users']];
        yield 'findClient (none)' => [static fn(ProviderInterface $p) => $p->findClient('amir_1'), [self::json(200, self::page([]))], ['GET /api/v1/users']];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [$page], ['GET /api/v1/users']];
        yield 'findClientByLink (a link)' => [static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://sub.example.com/sub/' . self::SUB_ID)), [$one], ['GET /api/v1/users']];
        yield 'findClientByLink (a config)' => [static fn(ProviderInterface $p) => $p->findClientByLink(self::link('vless://' . self::UUID . '@de1.example.com:443?security=reality#amir_1')), [$page], ['GET /api/v1/users']];
        yield 'resetClientTraffic' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [$one, self::json(200, ['op' => 'reset-traffic', 'matched' => 1, 'affected' => 1, 'blocked' => 0, 'failed' => 0])], ['GET /api/v1/users', 'POST /api/v1/users/bulk/reset-traffic']];
        yield 'configsOf' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [$one, self::json(200, ['links' => ['vless://' . self::UUID . '@de1.example.com:443?security=reality&type=tcp#DE-Reality', 'trojan://Tr0jan-Pass-0123456789@de1.example.com:8443?security=tls#DE-Trojan']])], ['GET /api/v1/users', 'GET /api/v1/users/7/links']];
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

        self::assertSame($expected, $this->sent());
        foreach ($this->panel->history as $i => $entry) {
            $key = self::assertDocumented($entry['request']);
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
        foreach (self::calls() as [$call, $answers]) {
            $call($this->provider($answers));
            foreach ($this->panel->history as $entry) {
                [$template] = self::operation($entry['method'], self::described($entry['path']));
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

    /** The fixture is the published description, trimmed, and says so. */
    public function testTheDescriptionIsNxPanelsOwnTrimmed(): void
    {
        self::assertStringContainsString('nx-panel/nx-panel.github.io', (string) (self::spec()['x-trimmed-from'] ?? ''));
        self::assertSame('NX Panel API', self::spec()['info']['title']);
        self::assertSame(['type' => 'http', 'scheme' => 'bearer'], array_intersect_key(self::spec()['components']['securitySchemes']['bearerAuth'], ['type' => true, 'scheme' => true]));
    }

    /**
     * The request is an operation of the description, with the path, query, headers, credentials and body the panel takes.
     *
     * @return string Its "METHOD template"
     */
    private static function assertDocumented(RequestInterface $request): string
    {
        $method = $request->getMethod();
        self::assertStringStartsWith(self::BASE_PATH . self::V1 . '/', $request->getUri()->getPath(), 'every request goes under the panel\'s secret path, at the frozen contract');
        $path = self::described($request->getUri()->getPath());

        [$template, $operation] = self::operation($method, $path);
        self::assertNotNull($operation, "{$method} {$path} is not in the panel's description");
        $key = "{$method} {$template}";
        /** @var list<array<string, mixed>> $parameters */
        $parameters = $operation['parameters'] ?? [];

        preg_match(self::pattern($template), $path, $values);
        foreach (array_filter($parameters, static fn(array $parameter): bool => $parameter['in'] === 'path') as $parameter) {
            $value = rawurldecode((string) ($values[$parameter['name']] ?? ''));
            self::assertNull(self::misfit(self::typed($value, $parameter['schema']), $parameter['schema'], $parameter['name']), "{$key}: its path's {$parameter['name']} «{$value}»");
        }

        parse_str($request->getUri()->getQuery(), $query);
        $described = array_column(array_filter($parameters, static fn(array $parameter): bool => $parameter['in'] === 'query'), null, 'name');
        self::assertSame([], array_values(array_diff(array_keys($query), array_keys($described))), "{$key} is sent query parameters the panel does not describe");
        foreach ($query as $name => $value) {
            $schema = $described[$name]['schema'];
            self::assertNull(self::misfit(self::typed((string) $value, $schema), $schema, (string) $name), "{$key}: ?{$name}={$value}");
        }

        // A header of the panel's own (the Idempotency-Key) only where the operation takes it.
        $headers = array_column(array_filter($parameters, static fn(array $parameter): bool => $parameter['in'] === 'header'), null, 'name');
        if ($request->hasHeader('Idempotency-Key')) {
            self::assertArrayHasKey('Idempotency-Key', $headers, "{$key} takes no Idempotency-Key");
            self::assertNull(self::misfit($request->getHeaderLine('Idempotency-Key'), $headers['Idempotency-Key']['schema'], 'Idempotency-Key'));
        }

        // The token on every operation: the description secures them all, by a session or a bearer token.
        self::assertContains(['bearerAuth' => []], $operation['security'] ?? self::spec()['security'], "{$key} takes a bearer token");
        self::assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'), "{$key}: the token as the bearer");

        $body = (string) $request->getBody();
        if (!isset($operation['requestBody'])) {
            self::assertSame('', $body, "{$key} takes no body");

            return $key;
        }

        self::assertStringStartsWith('application/json', $request->getHeaderLine('Content-Type'), "{$key} takes JSON");
        $sent = json_decode($body, true);
        self::assertIsArray($sent, "{$key} is sent an object");
        $schema = $operation['requestBody']['content']['application/json']['schema'];
        self::assertNull(self::misfit($sent, $schema, 'body', request: true), "{$key}: " . self::misfit($sent, $schema, 'body', request: true));

        return $key;
    }

    /** The panel's answer in the case is one the description gives for that status — a list's in the /api/v1 envelope. */
    private static function assertAnswerDescribed(string $key, Response $answer): void
    {
        [$method, $template] = explode(' ', $key, 2);
        $status = (string) $answer->getStatusCode();
        $described = self::spec()['paths'][$template][strtolower($method)]['responses'][$status] ?? null;
        self::assertNotNull($described, "{$key} answers no {$status}");

        $schema = $described['content']['application/json']['schema'] ?? null;
        if ($schema === null) {
            self::assertSame('', (string) $answer->getBody(), "{$key}: {$status} has no content");

            return;
        }
        $body = json_decode((string) $answer->getBody(), true);
        if (($schema['type'] ?? null) === 'array') {
            self::assertNull(self::misfit($body, ['$ref' => '#/components/schemas/ListEnvelope'], 'answer'), "{$key} {$status}: " . self::misfit($body, ['$ref' => '#/components/schemas/ListEnvelope'], 'answer'));
            $body = $body['items'];
        }
        self::assertNull(self::misfit($body, $schema, 'answer'), "{$key} {$status}: " . self::misfit($body, $schema, 'answer'));
    }

    /**
     * Why `$value` is not what `$schema` describes — the part of OpenAPI 3.0 this description uses: $ref, allOf, type,
     * nullable, enum, pattern, lengths, bounds, properties (none it does not describe; in a request, none it marks
     * read-only), minProperties, required, items —; null when it is.
     *
     * @param array<string, mixed> $schema
     */
    private static function misfit(mixed $value, array $schema, string $at, bool $request = false): ?string
    {
        if (isset($schema['$ref'])) {
            return self::misfit($value, self::spec()['components']['schemas'][substr($schema['$ref'], strlen('#/components/schemas/'))], $at, $request);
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
            foreach ($value as $i => $item) {
                $misfit = self::misfit($item, $schema['items'] ?? [], "{$at}[{$i}]", $request);
                if ($misfit !== null) {
                    return $misfit;
                }
            }
        }
        if ($type === 'object') {
            if (count($value) < ($schema['minProperties'] ?? 0)) {
                return "{$at} has fewer than {$schema['minProperties']} fields";
            }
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
     * A path's or query's text as the value its schema types it: a number for a number, a switch for a switch, the text
     * otherwise.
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

    /** A request's path as the description writes it: under /api, the secret path and the v1 prefix taken off. */
    private static function described(string $path): string
    {
        return '/api' . substr($path, strlen(self::BASE_PATH . self::V1));
    }

    /** The pattern a path template matches, its parameters named. */
    private static function pattern(string $template): string
    {
        return '#^' . preg_replace('/\\\{([^}]+)\\\}/', '(?<$1>[^/]+)', preg_quote($template, '#')) . '$#';
    }

    /**
     * The described operation `$method $path` is, with the template that matched.
     *
     * @return array{string, array<string, mixed>|null}
     */
    private static function operation(string $method, string $path): array
    {
        foreach (self::spec()['paths'] as $template => $operations) {
            if (preg_match(self::pattern((string) $template), $path) === 1 && isset($operations[strtolower($method)])) {
                return [(string) $template, $operations[strtolower($method)]];
            }
        }

        return [$path, null];
    }

    /** @return array<string, mixed> */
    private static function spec(): array
    {
        return self::$spec ??= json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/nxpanel-openapi.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> The requests sent, "METHOD /path" under the panel's secret path. */
    private function sent(): array
    {
        return array_map(static fn(string $call): string => str_replace(' ' . self::BASE_PATH . '/', ' /', $call), $this->panel->calls());
    }

    /**
     * The connector on a panel answering `$answers` in order — NEW_SUB_ID in them standing for the last subscription id
     * sent, which a rotation draws at random.
     *
     * @param list<Response> $answers
     */
    private function provider(array $answers): ProviderInterface
    {
        $this->panel = new FakePanel();
        $this->panel->raw(...$answers);
        $sent = null;
        $handler = function (RequestInterface $request, array $options) use (&$sent): PromiseInterface {
            $body = json_decode((string) $request->getBody(), true);
            if (is_array($body) && is_string($body['subId'] ?? null)) {
                $sent = $body['subId'];
            }

            return ($this->panel)($request, $options)->then(static fn(ResponseInterface $response): ResponseInterface => $sent === null ? $response : $response->withBody(Utils::streamFor(str_replace(self::NEW_SUB_ID, $sent, (string) $response->getBody()))));
        };
        $connection = new PanelConnection('https://nx.test:28431' . self::BASE_PATH);

        return new NxPanelProvider(new NxPanelClient(new PanelHttp(new Client(['handler' => HandlerStack::create($handler)]), new NullLogger()), $connection, new PanelCredentials(AuthMode::Token, token: self::TOKEN)), $connection);
    }

    /**
     * A user as NX-Panel answers one (User): its term waiting a month for its first connection.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function user(array $overrides = []): array
    {
        return $overrides + [
            'id' => 7,
            'name' => 'amir_1',
            'enable' => true,
            'disabledReason' => '',
            'config' => ['uuid' => self::UUID, 'password' => 'Tr0jan-Pass-0123456789', 'ss16' => base64_encode('0123456789abcdef'), 'ss32' => base64_encode(str_repeat('k', 32)), 'flow' => 'xtls-rprx-vision'],
            'desc' => '42 | amir',
            'contact' => ['telegram_id' => '42'],
            'subToken' => 'tK9mQ2xW7pL4vB8n',
            'subId' => self::SUB_ID,
            'remark' => '',
            'volume' => 30 * self::GIB,
            'speedLimit' => 0,
            'ipLimit' => 2,
            'deviceLimit' => 0,
            'expiry' => 1798884000,
            'duration' => 2_592_000,
            'activatedAt' => 0,
            'up' => 1024,
            'down' => 4096,
            'onlineAt' => 1796291970,
            'subFetchedAt' => 0,
            'subSeenAt' => 0,
            'lastInbound' => '',
            'autoReset' => false,
            'resetDays' => 0,
            'resetPeriod' => '',
            'nextReset' => 0,
            'totalUp' => 1024,
            'totalDown' => 4096,
            'group' => '',
            'adminId' => 0,
            'allTemplates' => false,
            'ownerTemplates' => false,
            'templateIds' => [3],
            'configFilter' => null,
            'subUrl' => 'https://sub.example.com/sub/' . self::SUB_ID,
            'licensed' => true,
            'createdAt' => 1796200000,
            'updatedAt' => 1796291970,
        ];
    }

    /** @return array<string, mixed> A template as GET /templates lists it (Template), with two inbounds. */
    private static function template(int $id, string $name): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'remark' => '',
            'route' => ['rules' => []],
            'core' => null,
            'inbounds' => [['id' => 1, 'tag' => 'vless-reality', 'type' => 'vless', 'remark' => '', 'useNodeCert' => false, 'certificateId' => null, 'frontedOnly' => false, 'createdAt' => 1796000000, 'updatedAt' => 1796000000], ['id' => 2, 'tag' => 'hy2', 'type' => 'hysteria2', 'remark' => '', 'useNodeCert' => true, 'certificateId' => null, 'frontedOnly' => false, 'createdAt' => 1796000000, 'updatedAt' => 1796000000]],
            'outbounds' => [],
            'endpoints' => [],
            'ruleSets' => [],
            'createdAt' => 1796000000,
            'updatedAt' => 1796000000,
        ];
    }

    /** @return array<string, mixed> GET /me for an unrestricted sudo token (Me). */
    private static function me(): array
    {
        return ['id' => 1, 'username' => 'token:AmoBot', 'role' => 'sudo', 'base' => 'sudo', 'token' => true, 'scopes' => ['users:read', 'users:write', 'templates:read', 'settings:read']];
    }

    /** @return array<string, mixed> GET /panel/info (PanelInfo). */
    private static function info(): array
    {
        return ['version' => 'v0.2.1', 'go_version' => 'go1.25.4', 'uptime' => 86400, 'arch' => 'amd64', 'setup' => 'linux', 'num_cpu' => 4, 'num_goroutine' => 61, 'mem_alloc' => 52428800, 'mem_sys' => 104857600, 'sys_mem_total' => 8 * self::GIB, 'sys_mem_used' => 3 * self::GIB, 'load_avg_1' => 0.42, 'disk_total' => 80 * self::GIB, 'disk_used' => 20 * self::GIB, 'db_driver' => 'sqlite', 'db_size' => 10485760, 'db_usage_rows' => 1200, 'backup_last_at' => 0, 'backup_count' => 0, 'backup_enabled' => false, 'backup_interval_hours' => 0];
    }

    /**
     * A page of a /api/v1 list (ListEnvelope).
     *
     * @param list<array<string, mixed>> $items
     * @return array{items: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    private static function page(array $items): array
    {
        return ['items' => $items, 'total' => count($items), 'limit' => 1000, 'offset' => 0];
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

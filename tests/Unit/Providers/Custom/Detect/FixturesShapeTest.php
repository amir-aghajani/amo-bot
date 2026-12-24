<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Custom\Detect;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\FakeCustomPanel;
use Tests\Support\FakePackagePanel;

/**
 * The API descriptions «پنل سفارشی»'s builder is judged on (tests/Fixtures/custom-detect/), read as their standards
 * say and each held to the fake panel it describes: the fake's routes are the description's operations, no more and
 * no fewer; every request is built from the description alone (its base path, parameters, body media type and
 * sign-in); every answer has a status the operation lists, in the media type it lists, with every key its schema
 * requires and none it does not name, down to the last nested object; every status an operation lists is seen (but
 * the ones a fake never gives, named); and past each bound the package panel's description sets — a field it
 * requires, a type, a length, a range — the fake refuses as listed.
 *
 * @phpstan-type Operation array{
 *     id: mixed,
 *     path: string,
 *     params: list<array<mixed>>,
 *     body: array{type: string, schema: array<mixed>}|null,
 *     responses: array<string, array{type: string|null, schema: array<mixed>|null}>,
 *     needs: list<string>,
 *     secured: bool,
 * }
 */
final class FixturesShapeTest extends TestCase
{
    private const DIR = __DIR__ . '/../../../../Fixtures/custom-detect/';

    /** The fakes read the path alone. */
    private const ADDRESS = 'https://panel.example';

    /** Every route FakePackagePanel serves, under its BASE. */
    private const PACKAGE_ROUTES = [
        'GET /api/v1/clients',
        'GET /api/v1/clients/get-enabled-plans',
        'GET /api/v1/clients/show',
        'GET /api/v1/seller/balance',
        'POST /api/v1/clients/add-plan',
        'POST /api/v1/clients/delete',
        'POST /api/v1/clients/extend-plan',
        'POST /api/v1/clients/store',
        'POST /api/v1/clients/update',
        'POST /api/v1/clients/update-is-active',
    ];

    /** Every route FakeCustomPanel serves. */
    private const TERMS_ROUTES = [
        'DELETE /api/user/{username}',
        'GET /api/user/{username}',
        'GET /api/users',
        'POST /api/admin/token',
        'POST /api/user',
        'POST /api/user/{username}/reset',
        'POST /api/user/{username}/revoke_sub',
        'PUT /api/user/{username}',
    ];

    /** A UUID no client or plan has. */
    private const NOBODY = '00000000-0000-4000-8000-000000000000';

    /** @var array<mixed> The description read */
    private array $doc = [];

    /** @var array<string, Operation> Its operations, by "METHOD /path" as the fake sees it */
    private array $operations = [];

    /** @var array<string, list<string>> The statuses each operation was seen answering */
    private array $seen = [];

    private ?Client $http = null;

    /** The bearer token signed requests carry. */
    private string $token = '';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(new Carbon('2026-12-12 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, string, string}> */
    public static function descriptions(): array
    {
        return [
            'package panel, OpenAPI 3.0 YAML' => ['package-panel.yaml', 'openapi', '3.0.3'],
            'terms panel, OpenAPI 3.1 JSON' => ['terms-panel.json', 'openapi', '3.1.0'],
            'terms panel, Swagger 2.0 JSON' => ['terms-panel-swagger2.json', 'swagger', '2.0'],
            'no users, OpenAPI 3.0 JSON' => ['no-users.json', 'openapi', '3.0.0'],
        ];
    }

    #[DataProvider('descriptions')]
    public function testEachDescriptionIsWellFormedAndSaysItsStandard(string $file, string $standard, string $version): void
    {
        $text = (string) file_get_contents(self::DIR . $file);
        self::assertStringNotContainsString("\r", $text, 'LF line ends');
        self::assertStringStartsNotWith("\u{FEFF}", $text);

        $this->read($file);

        self::assertSame($version, $this->doc[$standard] ?? null);
        self::assertArrayNotHasKey($standard === 'swagger' ? 'openapi' : 'swagger', $this->doc);
        $info = (array) ($this->doc['info'] ?? []);
        self::assertNotSame('', (string) ($info['title'] ?? ''));
        self::assertNotSame('', (string) ($info['version'] ?? ''));
        self::assertNotSame([], $this->operations);
        foreach ($this->refs($this->doc) as $ref) {
            $this->pointer($ref);
        }
        $ids = [];
        foreach ($this->operations as $route => $operation) {
            self::assertNotSame([], array_filter(array_keys($operation['responses']), static fn(int|string $status): bool => ((string) $status)[0] === '2'), "{$route}: a success listed");
            preg_match_all('/\{([^}]+)\}/', $operation['path'], $names);
            foreach ($names[1] as $name) {
                self::assertTrue(self::declares($operation, 'path', $name), "{$route}: {{$name}} declared");
            }
            if ($operation['id'] !== null) {
                $ids[] = (string) $operation['id'];
            }
        }
        self::assertSame(array_values(array_unique($ids)), $ids, 'operationIds unique');
    }

    public function testTheUnrelatedDescriptionNamesNoUserLikeResource(): void
    {
        $text = (string) file_get_contents(self::DIR . 'no-users.json');

        foreach (['user', 'client', 'customer', 'account', 'subscriber', 'member', 'service', 'subscription', 'inbound', 'login'] as $word) {
            self::assertStringNotContainsStringIgnoringCase($word, $text);
        }
        $this->read('no-users.json');
        self::assertContains('POST /v1/notes', array_keys($this->operations), 'a resource with every operation, but not a user-like one');
        self::assertContains('DELETE /v1/notes/{id}', array_keys($this->operations));
    }

    public function testThePackagePanelDescriptionIsWhatFakePackagePanelAnswers(): void
    {
        $panel = new FakePackagePanel();
        $panel->creditLimit = 5_000_000;
        $this->open('package-panel.yaml', $panel);
        $servers = (array) ($this->doc['servers'] ?? []);
        self::assertSame(FakePackagePanel::BASE, ((array) ($servers[0] ?? []))['url'] ?? null, 'the fake takes its routes without the base too');
        self::assertSame(self::PACKAGE_ROUTES, array_keys($this->operations));
        self::assertSame([], array_keys(array_filter($this->operations, static fn(array $operation): bool => !$operation['secured'])), 'the token on every request');
        $this->signIn();
        $this->assertUnsignedRefused();

        $plans = $this->call(200, 'GET /api/v1/clients/get-enabled-plans');
        self::assertSame([FakePackagePanel::PLAN_15, FakePackagePanel::PLAN_45, FakePackagePanel::PLAN_UNLIMITED], array_column($plans['plans'], 'id'), 'the hidden plan left out');
        self::assertSame([15, 45, 'Unlimited'], array_column($plans['plans'], 'traffic_amount'), 'GB, or the word');

        // Clients made: the panel's own username, the shop's name kept as the label.
        $store = ['password' => 'pass1', 'plan_id' => FakePackagePanel::PLAN_15, 'name' => 'sara_1'];
        $this->assertBodyBoundsKept('POST /api/v1/clients/store', [], $store);
        $this->call(422, 'POST /api/v1/clients/store', body: ['plan_id' => FakePackagePanel::PLAN_HIDDEN] + $store);
        $sara = (string) $this->call(200, 'POST /api/v1/clients/store', body: $store)['client_id'];
        $nima = (string) $this->call(200, 'POST /api/v1/clients/store', body: [
            'password' => 'abcd1234', 'plan_id' => FakePackagePanel::PLAN_UNLIMITED, 'name' => 'nima', 'email' => 'nima@example.com',
            'phone' => '09120000000', 'telegram_id' => 'nima_t', 'chat_id' => '4242', 'is_child_protection_enabled' => '1',
        ])['client_id'];

        // Listed newest first, a page at a time; name and username matched in part, ignoring case.
        $this->assertQueryBoundsKept('GET /api/v1/clients', []);
        $found = $this->call(200, 'GET /api/v1/clients', query: ['name' => 'SARA', 'page' => 1, 'recordPerPage' => 100]);
        self::assertSame(['sara_1'], array_column($found['clients']['data'], 'name'));
        self::assertSame([2, 1], [$found['total_clients'], $found['clients']['total']], 'all clients; the ones found');
        $username = (string) $found['clients']['data'][0]['username'];
        self::assertSame([$sara], array_column($this->call(200, 'GET /api/v1/clients', query: ['username' => strtoupper(substr($username, 1))])['clients']['data'], 'id'));
        $first = $this->call(200, 'GET /api/v1/clients', query: ['page' => 1, 'recordPerPage' => 1]);
        self::assertSame([[$nima], 2], [array_column($first['clients']['data'], 'id'), $first['clients']['last_page']]);
        self::assertNull($first['clients']['prev_page_url']);
        self::assertNull($this->call(200, 'GET /api/v1/clients', query: ['page' => 2, 'recordPerPage' => 1])['clients']['next_page_url']);

        // Shown by id, with its plans.
        $this->assertQueryBoundsKept('GET /api/v1/clients/show', ['id' => $sara]);
        $this->call(404, 'GET /api/v1/clients/show', query: ['id' => self::NOBODY]);
        $shown = $this->call(200, 'GET /api/v1/clients/show', query: ['id' => $nima])['client'];
        self::assertSame([null, '4242', true], [$shown['active_plan']['traffic_amount'], $shown['chat_id'], $shown['is_child_protection_enabled']], 'unlimited; the chat id as the form sent it');

        // Edited (only the fields sent) and switched.
        $edit = ['id' => $sara, 'notes' => 'vip'];
        $this->assertBodyBoundsKept('POST /api/v1/clients/update', [], $edit);
        $this->call(422, 'POST /api/v1/clients/update', body: ['id' => self::NOBODY] + $edit);
        $edited = $this->call(200, 'POST /api/v1/clients/update', body: $edit + ['name' => 'sara_2', 'password' => 'longer-password', 'chat_id' => 42, 'is_child_protection_enabled' => true, 'email' => null]);
        self::assertSame(['sara_2', 'vip', 42, null], [$edited['client']['name'], $edited['client']['notes'], $edited['client']['chat_id'], $edited['client']['email']]);
        $switch = ['id' => $sara, 'is_active' => false];
        $this->assertBodyBoundsKept('POST /api/v1/clients/update-is-active', [], $switch);
        $this->call(422, 'POST /api/v1/clients/update-is-active', body: ['id' => self::NOBODY] + $switch);
        self::assertFalse($this->call(200, 'POST /api/v1/clients/update-is-active', body: $switch)['client']['is_active']);

        // A plan bought again: queued behind the running one.
        $again = ['id' => $sara, 'plan_id' => FakePackagePanel::PLAN_45];
        $this->assertBodyBoundsKept('POST /api/v1/clients/add-plan', [], $again);
        $this->call(422, 'POST /api/v1/clients/add-plan', body: ['id' => self::NOBODY] + $again);
        $this->call(200, 'POST /api/v1/clients/add-plan', body: $again);
        $panel->use($sara, 2.5);
        $plans = $this->call(200, 'GET /api/v1/clients/show', query: ['id' => $sara])['client']['plans'];
        self::assertSame([[false, true], [null, '2026-12-12T10:00:00.000000Z']], [array_column($plans, 'is_in_queue'), [$plans[1]['expire_date'], $plans[1]['queued_at']]]);
        self::assertSame([2.5, 15], [$plans[0]['used_traffic'], $plans[0]['traffic_amount']], 'GB');

        // Days added: to the running plan, never to a queued or an unlimited one.
        $days = ['id' => $sara, 'client_plan_id' => (string) $plans[0]['id'], 'extend_days' => 5];
        $this->assertBodyBoundsKept('POST /api/v1/clients/extend-plan', [], $days);
        $added = $this->call(200, 'POST /api/v1/clients/extend-plan', body: $days);
        self::assertSame(['2027-01-14', '2027-01-19'], [$added['old_expire_date'], $added['new_expire_date']], '33 days from today, then 5 more');
        $this->call(403, 'POST /api/v1/clients/extend-plan', body: ['client_plan_id' => (string) $plans[1]['id']] + $days);
        $this->call(403, 'POST /api/v1/clients/extend-plan', body: ['id' => $nima, 'client_plan_id' => (string) $shown['active_plan']['id']] + $days);
        $this->call(404, 'POST /api/v1/clients/extend-plan', body: ['client_plan_id' => self::NOBODY] + $days);
        $this->call(404, 'POST /api/v1/clients/extend-plan', body: ['id' => self::NOBODY] + $days);

        // The credit: a sale past it, or with sales blocked, refused.
        $balance = $this->call(200, 'GET /api/v1/seller/balance');
        self::assertEquals([5_000_000, 3_965_000, false], [$balance['credit_limit'], $balance['available_credit'], $balance['is_blocked_by_unpaid_invoice']], 'three plans bought');
        $panel->blocked = true;
        self::assertTrue($this->call(200, 'GET /api/v1/seller/balance')['is_blocked_by_unpaid_invoice']);
        $this->call(403, 'POST /api/v1/clients/store', body: $store);
        $this->call(403, 'POST /api/v1/clients/add-plan', body: $again);
        $panel->blocked = false;
        $panel->creditLimit = 0;
        $this->call(403, 'POST /api/v1/clients/store', body: $store);
        $panel->creditLimit = null;
        self::assertSame([null, null], array_values(array_intersect_key($this->call(200, 'GET /api/v1/seller/balance'), ['credit_limit' => 0, 'available_credit' => 0])), 'no limit');

        // A client whose plan ended: none running, its end kept.
        $panel->endPlan($nima);
        $ended = $this->call(200, 'GET /api/v1/clients/show', query: ['id' => $nima])['client'];
        self::assertSame([null, true, '2026-12-12T10:00:00.000000Z'], [$ended['active_plan'], $ended['is_expired'], $ended['expire_date']]);

        // Deleted: the queued plan's price given back.
        $this->assertBodyBoundsKept('POST /api/v1/clients/delete', [], ['id' => $sara]);
        self::assertNotSame('', $this->call(200, 'POST /api/v1/clients/delete', body: ['id' => $sara])['refund_message']);
        $this->call(404, 'POST /api/v1/clients/delete', body: ['id' => $sara]);
        self::assertSame('', $this->call(200, 'POST /api/v1/clients/delete', body: ['id' => $nima])['refund_message']);

        // At each bound a body sets, the request taken (last: these make clients and add days).
        $this->assertBodyBoundsTaken('POST /api/v1/clients/store', [], $store);
        $last = $this->call(200, 'GET /api/v1/clients/show', query: ['id' => (string) $this->call(200, 'GET /api/v1/clients', query: ['recordPerPage' => 1])['clients']['data'][0]['id']])['client'];
        $this->assertBodyBoundsTaken('POST /api/v1/clients/update', [], ['id' => (string) $last['id']]);
        $this->assertBodyBoundsTaken('POST /api/v1/clients/extend-plan', [], ['id' => (string) $last['id'], 'client_plan_id' => (string) $last['active_plan']['id'], 'extend_days' => 5]);

        $this->assertEveryListedAnswerSeen([]);
    }

    /** @return array<string, array{string}> */
    public static function termsDescriptions(): array
    {
        return ['OpenAPI 3.1, FastAPI style' => ['terms-panel.json'], 'Swagger 2.0' => ['terms-panel-swagger2.json']];
    }

    #[DataProvider('termsDescriptions')]
    public function testTheTermsPanelDescriptionIsWhatFakeCustomPanelAnswers(string $file): void
    {
        $panel = new FakeCustomPanel();
        $this->open($file, $panel);
        self::assertSame(self::TERMS_ROUTES, array_keys($this->operations));
        self::assertSame(['POST /api/admin/token'], array_keys(array_filter($this->operations, static fn(array $operation): bool => !$operation['secured'])), 'the token on every request but the sign-in');
        $this->signIn();
        $this->assertUnsignedRefused();

        // Made with every term the panel keeps, and with none: the keys always there are the ones required.
        $terms = ['status' => 'active', 'expire' => 1_800_000_000, 'data_limit' => 10 * 1024 ** 3, 'on_hold_expire_duration' => null, 'ip_limit' => 2, 'note' => 'first'];
        $made = $this->call(200, 'POST /api/user', body: ['username' => 'sara_1'] + $terms);
        self::assertSame(['sara_1', 0] + $terms, [$made['username'], $made['used_traffic']] + array_intersect_key($made, $terms));
        self::assertSame('User already exists', $this->call(409, 'POST /api/user', body: ['username' => 'sara_1'] + $terms)['detail']);
        $this->call(200, 'POST /api/user', body: ['username' => 'hold_1', 'status' => 'on_hold', 'data_limit' => 5 * 1024 ** 3, 'on_hold_expire_duration' => 30 * 86400, 'note' => null]);
        $bare = $this->call(200, 'POST /api/user', body: ['username' => 'bare_1']);
        $made200 = $this->operations['POST /api/user']['responses']['200'] ?? null;
        self::assertNotNull($made200);
        $required = (array) ($this->flatten((array) $made200['schema'])['required'] ?? []);
        self::assertEqualsCanonicalizing($required, array_keys($bare));
        $nulls = array_fill_keys(['expire', 'data_limit', 'on_hold_expire_duration', 'ip_limit', 'note'], null);
        self::assertSame($nulls, array_intersect_key($this->call(200, 'POST /api/user', body: ['username' => 'none_1'] + $nulls), $nulls), 'each term may be null');

        // Read by name: one it has not is a 404 saying so.
        self::assertSame($made, $this->call(200, 'GET /api/user/{username}', ['username' => 'sara_1']));
        self::assertSame('User not found', $this->call(404, 'GET /api/user/{username}', ['username' => 'nobody_1'])['detail']);

        // Changed (the terms left out kept), reset, revoked.
        $changed = $this->call(200, 'PUT /api/user/{username}', ['username' => 'sara_1'], body: ['status' => 'disabled', 'data_limit' => 0, 'ip_limit' => null]);
        self::assertSame(['disabled', 0, null, 'first', 1_800_000_000], [$changed['status'], $changed['data_limit'], $changed['ip_limit'], $changed['note'], $changed['expire']]);
        $this->call(404, 'PUT /api/user/{username}', ['username' => 'nobody_1'], body: ['status' => 'active']);
        $panel->users['sara_1']['used_traffic'] = 123_456;
        self::assertSame(0, $this->call(200, 'POST /api/user/{username}/reset', ['username' => 'sara_1'])['used_traffic']);
        $this->call(404, 'POST /api/user/{username}/reset', ['username' => 'nobody_1']);
        self::assertNotSame($made['subscription_url'], $this->call(200, 'POST /api/user/{username}/revoke_sub', ['username' => 'sara_1'])['subscription_url']);
        $this->call(404, 'POST /api/user/{username}/revoke_sub', ['username' => 'nobody_1']);

        // Listed in the order made, `limit` from `offset`, the total of all said.
        $page = $this->call(200, 'GET /api/users', query: ['offset' => 1, 'limit' => 1]);
        self::assertSame([['hold_1'], 4], [array_column($page['users'], 'username'), $page['total']]);
        self::assertSame(['sara_1', 'hold_1', 'bare_1', 'none_1'], array_column($this->call(200, 'GET /api/users')['users'], 'username'));

        $this->call(200, 'DELETE /api/user/{username}', ['username' => 'sara_1']);
        $this->call(404, 'DELETE /api/user/{username}', ['username' => 'sara_1']);

        // FastAPI lists its 422 on every operation; this fake checks no input, so never gives one.
        $this->assertEveryListedAnswerSeen(array_fill_keys(self::TERMS_ROUTES, ['422']));
    }

    /** The description `$file` read, and the fake `$panel` behind the client its requests go through. */
    private function open(string $file, callable $panel): void
    {
        $this->read($file);
        $this->http = new Client(['handler' => HandlerStack::create($panel), 'http_errors' => false, 'allow_redirects' => false]);
        $this->seen = [];
    }

    /** Reads the description `$file` (JSON or YAML) and its operations, by their full paths: the base, then the path. */
    private function read(string $file): void
    {
        $text = (string) file_get_contents(self::DIR . $file);
        $doc = str_ends_with($file, '.yaml') ? Yaml::parse($text) : json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($doc);
        $this->doc = $doc;
        $swagger = isset($doc['swagger']);
        $servers = (array) ($doc['servers'] ?? []);
        $base = rtrim($swagger ? (string) ($doc['basePath'] ?? '') : (string) parse_url((string) (((array) ($servers[0] ?? []))['url'] ?? ''), PHP_URL_PATH), '/');
        $this->operations = [];
        foreach ((array) ($doc['paths'] ?? []) as $path => $item) {
            $item = $this->deref((array) $item);
            foreach (['get', 'put', 'post', 'delete', 'patch'] as $method) {
                if (!isset($item[$method])) {
                    continue;
                }
                $operation = (array) $item[$method];
                $params = [];
                foreach ([...(array) ($item['parameters'] ?? []), ...(array) ($operation['parameters'] ?? [])] as $param) {
                    $param = $this->deref((array) $param);
                    $params[(string) $param['in'] . ' ' . (string) $param['name']] = $param;
                }
                $security = (array) ($operation['security'] ?? $doc['security'] ?? []);
                $needs = [];
                foreach ($security as $need) {
                    foreach (array_keys((array) $need) as $scheme) {
                        $needs[] = (string) $scheme;
                    }
                }
                $this->operations[strtoupper($method) . ' ' . $base . $path] = [
                    'id' => $operation['operationId'] ?? null,
                    'path' => $base . $path,
                    'params' => array_values($params),
                    'body' => $swagger ? $this->formOrBody($operation, array_values($params)) : $this->requestBody($operation),
                    'responses' => $this->responses($operation, $swagger),
                    'needs' => array_values(array_unique($needs)),
                    'secured' => $security !== [] && !in_array([], $security, true),
                ];
            }
        }
        ksort($this->operations);
    }

    /**
     * An OpenAPI 3 operation's body: its one media type and schema.
     *
     * @param array<mixed> $operation
     * @return array{type: string, schema: array<mixed>}|null
     */
    private function requestBody(array $operation): ?array
    {
        if (!isset($operation['requestBody'])) {
            return null;
        }
        $content = (array) ($this->deref((array) $operation['requestBody'])['content'] ?? []);
        self::assertCount(1, $content, 'one media type a body');
        $type = (string) array_key_first($content);

        return ['type' => $type, 'schema' => (array) (((array) $content[$type])['schema'] ?? [])];
    }

    /**
     * A Swagger 2 operation's body: its `in: body` parameter as JSON, or its `formData` ones as the form `consumes` names.
     *
     * @param array<mixed> $operation
     * @param list<array<mixed>> $params
     * @return array{type: string, schema: array<mixed>}|null
     */
    private function formOrBody(array $operation, array $params): ?array
    {
        $consumes = array_map('strval', (array) ($operation['consumes'] ?? $this->doc['consumes'] ?? ['application/json']));
        $form = ['type' => 'object', 'properties' => [], 'required' => []];
        foreach ($params as $param) {
            if ($param['in'] === 'body') {
                return ['type' => $consumes[0], 'schema' => (array) ($param['schema'] ?? [])];
            }
            if ($param['in'] === 'formData') {
                $form['properties'][(string) $param['name']] = array_diff_key($param, ['name' => 0, 'in' => 0, 'required' => 0]);
                if (($param['required'] ?? false) === true) {
                    $form['required'][] = (string) $param['name'];
                }
            }
        }

        return $form['properties'] === [] ? null : ['type' => in_array('multipart/form-data', $consumes, true) ? 'multipart/form-data' : 'application/x-www-form-urlencoded', 'schema' => $form];
    }

    /**
     * An operation's answers, by status: the media type and schema each lists (Swagger 2's from `produces`).
     *
     * @param array<mixed> $operation
     * @return array<string, array{type: string|null, schema: array<mixed>|null}>
     */
    private function responses(array $operation, bool $swagger): array
    {
        $answers = [];
        foreach ((array) ($operation['responses'] ?? []) as $status => $reply) {
            $reply = $this->deref((array) $reply);
            if ($swagger) {
                $produces = array_map('strval', (array) ($operation['produces'] ?? $this->doc['produces'] ?? ['application/json']));
                $answers[(string) $status] = isset($reply['schema']) ? ['type' => $produces[0], 'schema' => (array) $reply['schema']] : ['type' => null, 'schema' => null];

                continue;
            }
            $content = (array) ($reply['content'] ?? []);
            $type = array_key_first($content);
            $answers[(string) $status] = $type === null ? ['type' => null, 'schema' => null] : ['type' => (string) $type, 'schema' => (array) (((array) $content[$type])['schema'] ?? [])];
        }

        return $answers;
    }

    /** Signs in as the description says: the bearer token as it is, or a password sign-in at the flow's token URL. */
    private function signIn(): void
    {
        $names = array_values(array_unique(array_merge(...array_column($this->operations, 'needs'))));
        self::assertCount(1, $names, 'one way in');
        $schemes = isset($this->doc['swagger']) ? (array) ($this->doc['securityDefinitions'] ?? []) : (array) (((array) ($this->doc['components'] ?? []))['securitySchemes'] ?? []);
        $scheme = (array) ($schemes[$names[0]] ?? []);
        if (($scheme['type'] ?? null) === 'http') {
            self::assertSame('bearer', strtolower((string) ($scheme['scheme'] ?? '')));
            $this->token = FakePackagePanel::TOKEN;

            return;
        }
        self::assertSame('oauth2', $scheme['type'] ?? null);
        $flows = (array) ($scheme['flows'] ?? []);
        $flow = isset($this->doc['swagger']) ? (($scheme['flow'] ?? null) === 'password' ? $scheme : []) : (array) ($flows['password'] ?? []);
        $url = $flow['tokenUrl'] ?? null;
        self::assertIsString($url, 'a password flow');
        $route = 'POST ' . parse_url($url, PHP_URL_PATH);
        self::assertArrayHasKey($route, $this->operations, 'the token URL is an operation of the description');
        $this->call(401, $route, body: ['username' => FakeCustomPanel::USERNAME, 'password' => 'not-' . FakeCustomPanel::PASSWORD], signed: false);
        $this->token = (string) $this->call(200, $route, body: ['username' => FakeCustomPanel::USERNAME, 'password' => FakeCustomPanel::PASSWORD], signed: false)['access_token'];
    }

    /** Every operation the description secures refuses a request without the token, as it lists. */
    private function assertUnsignedRefused(): void
    {
        foreach ($this->operations as $route => $operation) {
            if ($operation['secured']) {
                preg_match_all('/\{([^}]+)\}/', $operation['path'], $names);
                $this->call(401, $route, array_fill_keys($names[1], 'sara_1'), signed: false);
            }
        }
    }

    /**
     * Past each bound a query parameter sets — required, a number, a range, a length, a UUID — the fake refuses the
     * request with the 422 listed; at the bound it takes it.
     *
     * @param array<string, mixed> $query A query the operation takes as it is
     */
    private function assertQueryBoundsKept(string $route, array $query): void
    {
        foreach ($this->operations[$route]['params'] as $param) {
            if ($param['in'] !== 'query') {
                continue;
            }
            $name = (string) $param['name'];
            $schema = $this->flatten((array) ($param['schema'] ?? $param));
            if (($param['required'] ?? false) === true) {
                $this->call(422, $route, query: array_diff_key($query, [$name => 0]));
            }
            if (in_array($schema['type'] ?? null, ['integer', 'number'], true)) {
                $this->call(422, $route, query: [$name => 'many'] + $query);
            }
            foreach (['minimum' => -1, 'maximum' => 1] as $bound => $step) {
                if (isset($schema[$bound])) {
                    $this->call(200, $route, query: [$name => (int) $schema[$bound]] + $query);
                    $this->call(422, $route, query: [$name => (int) $schema[$bound] + $step] + $query);
                }
            }
            if (isset($schema['maxLength'])) {
                $this->call(200, $route, query: [$name => str_repeat('a', (int) $schema['maxLength'])] + $query);
                $this->call(422, $route, query: [$name => str_repeat('a', (int) $schema['maxLength'] + 1)] + $query);
            }
            if (($schema['format'] ?? null) === 'uuid') {
                $this->call(422, $route, query: [$name => 'not-a-uuid'] + $query);
            }
        }
    }

    /**
     * Past each bound the operation's body sets — a field it requires left out, a JSON field of another type, a length
     * or a number out of its range — the fake refuses the request with the 422 listed.
     *
     * @param array<string, string> $path
     * @param array<string, mixed> $body A body the operation takes as it is
     */
    private function assertBodyBoundsKept(string $route, array $path, array $body): void
    {
        $taken = $this->operations[$route]['body'];
        self::assertNotNull($taken, "{$route} takes a body");
        $schema = $this->flatten($taken['schema']);
        foreach ((array) ($schema['required'] ?? []) as $name) {
            $this->call(422, $route, $path, body: array_diff_key($body, [(string) $name => 0]));
        }
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            $property = $this->flatten((array) $property);
            $past = [
                $taken['type'] === 'application/json' ? match ($property['type'] ?? null) {
                    'string' => 12345,
                    'integer', 'number' => 'many',
                    'boolean' => 'yes',
                    default => null,
                } : null,
                isset($property['minLength']) && $property['minLength'] > 0 ? str_repeat('a', (int) $property['minLength'] - 1) : null,
                isset($property['maxLength']) ? str_repeat('a', (int) $property['maxLength'] + 1) : null,
                isset($property['minimum']) ? (int) $property['minimum'] - 1 : null,
                isset($property['maximum']) ? (int) $property['maximum'] + 1 : null,
            ];
            foreach (array_filter($past, static fn(mixed $value): bool => $value !== null) as $value) {
                $this->call(422, $route, $path, body: [(string) $name => $value] + $body);
            }
        }
    }

    /**
     * At each bound the operation's body sets — a length, a range — the fake takes the request.
     *
     * @param array<string, string> $path
     * @param array<string, mixed> $body A body the operation takes as it is
     */
    private function assertBodyBoundsTaken(string $route, array $path, array $body): void
    {
        $taken = $this->operations[$route]['body'];
        self::assertNotNull($taken, "{$route} takes a body");
        $bounds = 0;
        foreach ((array) ($this->flatten($taken['schema'])['properties'] ?? []) as $name => $property) {
            $property = $this->flatten((array) $property);
            $at = [
                ...(isset($property['minLength']) ? [str_repeat('a', (int) $property['minLength'])] : []),
                ...(isset($property['maxLength']) ? [str_repeat('a', (int) $property['maxLength'])] : []),
                ...(isset($property['minimum']) ? [(int) $property['minimum']] : []),
                ...(isset($property['maximum']) ? [(int) $property['maximum']] : []),
            ];
            foreach ($at as $value) {
                $this->call(200, $route, $path, body: [(string) $name => $value] + $body);
                $bounds++;
            }
        }
        self::assertGreaterThan(0, $bounds, "{$route} sets a bound");
    }

    /**
     * Every status each operation lists was seen, but the ones `$never` names for it.
     *
     * @param array<string, list<string>> $never
     */
    private function assertEveryListedAnswerSeen(array $never): void
    {
        foreach ($this->operations as $route => $operation) {
            $unseen = array_diff(array_keys($operation['responses']), $this->seen[$route] ?? [], $never[$route] ?? [], ['default']);
            self::assertSame([], array_values($unseen), "{$route}: listed, never seen");
        }
    }

    /**
     * A request to operation `$route` built from the description alone — its path, query parameters, body media type
     * and token — sent to the fake; the answer must be `$status`, which the operation lists, in the media type it lists
     * and fitting its schema (and a request taken must fit the operation's body schema). Returns the answer read.
     *
     * @param array<string, string> $path
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    private function call(int $status, string $route, array $path = [], array $query = [], ?array $body = null, bool $signed = true): mixed
    {
        $operation = $this->operations[$route] ?? null;
        self::assertNotNull($operation, "the description has {$route}");
        $url = (string) preg_replace_callback('/\{([^}]+)\}/', static function (array $name) use ($operation, $path, $route): string {
            self::assertTrue(self::declares($operation, 'path', $name[1]), "{$route}: {$name[1]} a path parameter");
            self::assertArrayHasKey($name[1], $path);

            return rawurlencode($path[$name[1]]);
        }, $operation['path']);
        foreach (array_keys($query) as $name) {
            self::assertTrue(self::declares($operation, 'query', (string) $name), "{$route} takes the query parameter {$name}");
        }
        $options = ['query' => $query, 'headers' => ['Accept' => 'application/json']];
        if ($body !== null) {
            self::assertNotNull($operation['body'], "{$route} takes a body");
            $text = static fn(mixed $value): string => is_bool($value) ? ($value ? 'true' : 'false') : (string) (is_scalar($value) ? $value : '');
            $options += match ($operation['body']['type']) {
                'application/json' => ['json' => $body],
                'application/x-www-form-urlencoded' => ['form_params' => array_map($text, $body)],
                'multipart/form-data' => ['multipart' => array_map(static fn(string $name, mixed $value): array => ['name' => $name, 'contents' => $text($value)], array_keys($body), $body)],
                default => self::fail("{$route}: no way to send {$operation['body']['type']}"),
            };
        }
        if ($signed && $operation['secured']) {
            $options['headers']['Authorization'] = 'Bearer ' . $this->token;
        }
        self::assertNotNull($this->http);
        $response = $this->http->request(explode(' ', $route, 2)[0], self::ADDRESS . $url, $options);
        $answer = (string) $response->getBody();
        $got = $response->getStatusCode();
        self::assertSame($status, $got, "{$route}: {$answer}");
        $listed = $operation['responses'][(string) $got] ?? $operation['responses'][intdiv($got, 100) . 'XX'] ?? $operation['responses']['default'] ?? null;
        self::assertNotNull($listed, "{$route} answered {$got}, which the description does not list");
        $this->seen[$route][] = (string) $got;
        self::assertNotNull($listed['type'], "{$route} {$got}: the description says what the answer holds");
        self::assertStringStartsWith($listed['type'], $response->getHeaderLine('Content-Type'), "{$route} {$got}: the media type listed");
        $read = json_decode($answer, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $this->problems($read, (array) $listed['schema'], 'answer'), "{$route} {$got}: the answer fits the description");
        if ($got < 300 && $body !== null && $operation['body'] !== null) {
            self::assertSame([], $this->problems($body, $operation['body']['schema'], 'request', $operation['body']['type'] !== 'application/json'), "{$route}: the request taken fits the description");
        }

        return $read;
    }

    /**
     * What of `$value` the schema does not allow — keys it requires missing, keys it does not name (unless it allows
     * more), types, null, enums, formats, lengths, patterns, ranges; nothing when it fits. Form fields (`$form`) are
     * text whatever type the schema gives them.
     *
     * @param array<mixed> $schema
     * @return list<string>
     */
    private function problems(mixed $value, array $schema, string $at, bool $form = false): array
    {
        $schema = $this->flatten($schema);
        if ($value === null) {
            return $this->nullable($schema) ? [] : ["{$at} is null"];
        }
        foreach (['anyOf', 'oneOf'] as $kind) {
            if (isset($schema[$kind])) {
                $fits = array_filter((array) $schema[$kind], fn(mixed $branch): bool => $this->problems($value, (array) $branch, $at, $form) === []);
                if ($fits === [] || ($kind === 'oneOf' && count($fits) > 1)) {
                    return ["{$at} fits " . count($fits) . " of its {$kind}"];
                }
            }
        }
        $types = array_values(array_diff(array_map('strval', (array) ($schema['type'] ?? [])), ['null']));
        if (!$form && $types !== [] && array_filter($types, static fn(string $type): bool => self::is($value, $type)) === []) {
            return ["{$at} is " . get_debug_type($value) . ', not ' . implode('|', $types)];
        }
        $problems = [];
        if (isset($schema['enum']) && !in_array($value, (array) $schema['enum'], true)) {
            $problems[] = "{$at} is none of " . json_encode($schema['enum']);
        }
        if (is_string($value)) {
            $length = mb_strlen($value);
            $fits = match ($schema['format'] ?? null) {
                'date-time' => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})\z/', $value) === 1,
                'date' => preg_match('/^\d{4}-\d{2}-\d{2}\z/', $value) === 1,
                'uuid' => preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $value) === 1,
                'uri' => filter_var($value, FILTER_VALIDATE_URL) !== false,
                default => true,
            };
            $problems = [
                ...$problems,
                ...($fits ? [] : ["{$at} is no {$schema['format']}"]),
                ...(isset($schema['minLength']) && $length < $schema['minLength'] ? ["{$at} is shorter than {$schema['minLength']}"] : []),
                ...(isset($schema['maxLength']) && $length > $schema['maxLength'] ? ["{$at} is longer than {$schema['maxLength']}"] : []),
                ...(isset($schema['pattern']) && preg_match('/' . str_replace('/', '\/', (string) $schema['pattern']) . '/u', $value) !== 1 ? ["{$at} does not match {$schema['pattern']}"] : []),
            ];
        }
        if (is_int($value) || is_float($value)) {
            $problems = [
                ...$problems,
                ...(isset($schema['minimum']) && $value < $schema['minimum'] ? ["{$at} is under {$schema['minimum']}"] : []),
                ...(isset($schema['maximum']) && $value > $schema['maximum'] ? ["{$at} is over {$schema['maximum']}"] : []),
            ];
        }
        if (!is_array($value)) {
            return $problems;
        }
        if (in_array('array', $types, true)) {
            foreach ($value as $i => $item) {
                $problems = [...$problems, ...$this->problems($item, (array) ($schema['items'] ?? []), "{$at}[{$i}]", $form)];
            }

            return $problems;
        }
        $properties = (array) ($schema['properties'] ?? []);
        $more = $schema['additionalProperties'] ?? null;
        foreach ((array) ($schema['required'] ?? []) as $name) {
            if (!array_key_exists((string) $name, $value)) {
                $problems[] = "{$at}.{$name} is missing";
            }
        }
        foreach ($value as $name => $item) {
            $problems = [...$problems, ...match (true) {
                isset($properties[$name]) => $this->problems($item, (array) $properties[$name], "{$at}.{$name}", $form),
                is_array($more) => $this->problems($item, $more, "{$at}.{$name}", $form),
                $more === true || $properties === [] => [],
                default => ["{$at}.{$name} is not in the description"],
            }];
        }

        return $problems;
    }

    /**
     * Whether a schema allows null: OpenAPI 3.0's `nullable`, Swagger 2's `x-nullable`, 3.1's `null` type or branch,
     * or a schema that says nothing of a type.
     *
     * @param array<mixed> $schema
     */
    private function nullable(array $schema): bool
    {
        if (($schema['nullable'] ?? false) === true || ($schema['x-nullable'] ?? false) === true || in_array('null', (array) ($schema['type'] ?? []), true)) {
            return true;
        }
        foreach ([...(array) ($schema['anyOf'] ?? []), ...(array) ($schema['oneOf'] ?? [])] as $branch) {
            if ($this->nullable($this->flatten((array) $branch))) {
                return true;
            }
        }

        return array_intersect_key($schema, ['type' => 0, 'anyOf' => 0, 'oneOf' => 0, 'enum' => 0, 'properties' => 0]) === [];
    }

    private static function is(mixed $value, string $type): bool
    {
        return match ($type) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'object' => is_array($value) && (!array_is_list($value) || $value === []),
            default => true,
        };
    }

    /**
     * A schema with its `$ref` followed (the keys beside it kept, as 3.1 allows) and its `allOf` merged in: properties
     * and `required` joined, the first of each other key kept.
     *
     * @param array<mixed> $schema
     * @return array<mixed>
     */
    private function flatten(array $schema): array
    {
        $schema = $this->deref($schema);
        $parts = (array) ($schema['allOf'] ?? []);
        unset($schema['allOf']);
        foreach ($parts as $part) {
            $part = $this->flatten((array) $part);
            $schema['properties'] = (array) ($schema['properties'] ?? []) + (array) ($part['properties'] ?? []);
            $schema['required'] = array_values(array_unique([...(array) ($schema['required'] ?? []), ...(array) ($part['required'] ?? [])]));
            $schema += $part;
        }

        return $schema;
    }

    /**
     * `$node` with its local `$ref` followed, the keys beside the ref winning.
     *
     * @param array<mixed> $node
     * @return array<mixed>
     */
    private function deref(array $node): array
    {
        for ($hops = 0; isset($node['$ref']); $hops++) {
            self::assertLessThan(16, $hops, 'no $ref loop');
            $ref = (string) $node['$ref'];
            unset($node['$ref']);
            $node += $this->pointer($ref);
        }

        return $node;
    }

    /**
     * What a local `$ref` names in the description.
     *
     * @return array<mixed>
     */
    private function pointer(string $ref): array
    {
        self::assertStringStartsWith('#/', $ref, 'local refs only');
        $node = $this->doc;
        foreach (explode('/', substr($ref, 2)) as $step) {
            $step = str_replace(['~1', '~0'], ['/', '~'], $step);
            self::assertIsArray($node);
            self::assertArrayHasKey($step, $node, "{$ref} resolves");
            $node = $node[$step];
        }
        self::assertIsArray($node, "{$ref} names an object");

        return $node;
    }

    /** @return list<string> Every `$ref` in `$node`, however deep */
    private function refs(mixed $node): array
    {
        if (!is_array($node)) {
            return [];
        }
        $refs = isset($node['$ref']) && is_string($node['$ref']) ? [$node['$ref']] : [];
        foreach ($node as $child) {
            $refs = [...$refs, ...$this->refs($child)];
        }

        return $refs;
    }

    /** @param Operation $operation */
    private static function declares(array $operation, string $in, string $name): bool
    {
        foreach ($operation['params'] as $param) {
            if ($param['in'] === $in && $param['name'] === $name) {
                return true;
            }
        }

        return false;
    }
}

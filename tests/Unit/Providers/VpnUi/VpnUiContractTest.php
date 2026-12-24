<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\VpnUi;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\VpnUi\VpnUiApiException;
use App\Modules\Providers\Drivers\VpnUi\VpnUiClient;
use App\Modules\Providers\Drivers\VpnUi\VpnUiProvider;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\Support\PanelDescription;

/**
 * Every request the VPN-UI connector sends — each ProviderInterface method's, and the sign-in before them — is an
 * operation of the panel's description (tests/Fixtures/vpn-ui-openapi.json, written from VPN-UI 1.9.4's reference and
 * its controllers: the panel publishes none): that method and path, only documented query parameters, a body only where
 * one is taken — form fields or JSON, as described, a client's entry as the JSON text of one —, and the session on every
 * operation but the sign-in. Every answer the cases queue fits what the description says the operation answers. A
 * reflection guard keeps a case per ProviderInterface method.
 */
final class VpnUiContractTest extends TestCase
{
    /** The panel's base path: every request goes under it. */
    private const BASE_PATH = '/aX9k2m';

    private FakePanel $panel;

    /**
     * @return iterable<string, array{\Closure(ProviderInterface): mixed, list<Response>, list<string>}> The call, the panel's answers after the sign-in, the requests it sends after it
     */
    public static function calls(): iterable
    {
        $name = VpnUiAnswers::NAME;
        $spec = new ClientSpec($name, 1 << 30, Expiry::afterFirstUse(86_400), 2, 42, '42 | amir');
        $endless = new ClientSpec($name, enabled: false);
        $ok = VpnUiAnswers::ok();
        $settings = VpnUiAnswers::settings();
        $applied = VpnUiAnswers::ok(['applied' => 2, 'skipped' => 0]);
        $status = VpnUiAnswers::ok(['cpu' => 1.5, 'cpuCores' => 2, 'mem' => ['current' => 1, 'total' => 2], 'disk' => ['current' => 1, 'total' => 2], 'xray' => ['state' => 'running', 'errorMsg' => '', 'version' => '25.10.31'], 'uptime' => 1, 'tcpCount' => 1, 'udpCount' => 1]);
        $row = static fn(int ...$inbounds): Response => VpnUiAnswers::listed(VpnUiAnswers::row(array_values($inbounds)));
        $off = VpnUiAnswers::listed(VpnUiAnswers::row([1, 2], ['enable' => false]));

        $list = 'GET /panel/api/clients/list';
        $seats = 'GET /panel/api/clients/assignable';
        $super = 'GET /panel/admins/permissions';
        $links = 'POST /panel/setting/defaultSettings';
        $add = 'POST /panel/api/inbounds/addClient';
        $on = static fn(int $id): string => "GET /panel/api/inbounds/get/{$id}";
        $write = static fn(string $identity): string => "POST /panel/api/inbounds/updateClient/{$identity}";
        $delete = static fn(int $id): string => "POST /panel/api/inbounds/{$id}/delClientByEmail/{$name}";

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), [VpnUiAnswers::assignable(), VpnUiAnswers::permissions(), VpnUiAnswers::version('1.9.4')], [$seats, $super, 'GET /panel/api/server/checkUpdate']];
        yield 'status' => [static fn(ProviderInterface $p) => $p->status(), [$status], ['GET /panel/api/server/status']];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [VpnUiAnswers::assignable()], [$seats]];
        yield 'servesSubscriptions' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [$settings], [$links]];
        yield 'createClient (Vision, a term from the first connection)' => [static fn(ProviderInterface $p) => $p->createClient(['1'], $spec), [VpnUiAnswers::assignable(), VpnUiAnswers::inbound(1, settings: ['flow' => 'xtls-rprx-vision']), $ok, $row(1), $settings], [$seats, $on(1), $add, $list, $links]];
        yield 'createClient (VPN protocols, switched off)' => [static fn(ProviderInterface $p) => $p->createClient(['3', '4', '5', '9'], $endless), [VpnUiAnswers::assignable(), VpnUiAnswers::addressing(4, 0, 253), VpnUiAnswers::addressing(5, 0, 253), $ok, $row(3, 4, 5, 9), $settings], [$seats, 'GET /panel/api/inbounds/4/addressing', 'GET /panel/api/inbounds/5/addressing', $add, $list, $links]];
        yield 'updateClient' => [static fn(ProviderInterface $p) => $p->updateClient($spec), [$row(1), VpnUiAnswers::inbound(1), $ok, $row(1), $settings], [$list, $on(1), $write(VpnUiAnswers::UUID), $list, $links]];
        yield 'updateClient (a WireGuard device\'s keys sent back)' => [static fn(ProviderInterface $p) => $p->updateClient($endless), [$row(5), VpnUiAnswers::inbound(5), $ok, $row(5), $settings], [$list, $on(5), $write($name), $list, $links]];
        yield 'updateClient (switched on)' => [static fn(ProviderInterface $p) => $p->updateClient($spec), [$off, VpnUiAnswers::inbound(1), $ok, VpnUiAnswers::inbound(2), $ok, $row(1, 2), $settings], [$list, $on(1), $write(VpnUiAnswers::UUID), $on(2), $write('Tr0jan-Pass-1'), $list, $links]];
        yield 'rotateClientCredentials (its new id not listed)' => [
            static function (ProviderInterface $p) use ($name): void {
                try {
                    $p->rotateClientCredentials($name);
                } catch (VpnUiApiException) {
                    // These answers are fixed, and the id is made in the call: VpnUiProviderTest has the whole of it.
                }
            },
            [$row(1, 5, 6), VpnUiAnswers::inbound(1), VpnUiAnswers::inbound(5), VpnUiAnswers::inbound(6), $ok, $ok, $ok, $row(1, 5, 6)],
            [$list, $on(1), $on(5), $on(6), $write(VpnUiAnswers::UUID), $write($name), $write($name), $list],
        ];
        yield 'setClientEnabled (off, on several)' => [static fn(ProviderInterface $p) => $p->setClientEnabled($name, false), [$row(1, 2), VpnUiAnswers::inbound(1), $applied, $ok], [$list, $on(1), 'POST /panel/api/inbounds/bulkUpdateClients', 'POST /panel/api/server/restartXrayService']];
        yield 'setClientEnabled (off, on one)' => [static fn(ProviderInterface $p) => $p->setClientEnabled($name, false), [$row(1), VpnUiAnswers::inbound(1), $ok], [$list, $on(1), $write(VpnUiAnswers::UUID)]];
        yield 'deleteClient' => [static fn(ProviderInterface $p) => $p->deleteClient($name), [$row(1, 3), VpnUiAnswers::inbound(1), $applied, $ok, $ok], [$list, $on(1), 'POST /panel/api/inbounds/bulkUpdateClients', $delete(1), $delete(3)]];
        yield 'deleteClient (on no inbound)' => [static fn(ProviderInterface $p) => $p->deleteClient($name), [$row(), $ok], [$list, "POST /panel/api/inbounds/delAccount/{$name}"]];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient($name, presence: true), [$row(1), VpnUiAnswers::ok([$name]), VpnUiAnswers::ok([$name => 1798113590000]), $settings], [$list, 'POST /panel/api/inbounds/onlines', 'POST /panel/api/inbounds/lastOnline', $links]];
        yield 'findClient (none)' => [static fn(ProviderInterface $p) => $p->findClient($name), [VpnUiAnswers::listed(), VpnUiAnswers::permissions()], [$list, $super]];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [VpnUiAnswers::permissions(), $row(1, 2, 3), $settings], [$super, $list, $links]];
        yield 'findClientByLink (a link)' => [static fn(ProviderInterface $p) => $p->findClientByLink(self::link('https://sub.example.com/sub/sub0123456789abc')), [$row(1), $settings], [$list, $links]];
        yield 'findClientByLink (a config)' => [static fn(ProviderInterface $p) => $p->findClientByLink(self::link('trojan://Tr0jan-Pass-1@vu.example:443')), [$row(2), $settings], [$list, $links]];
        yield 'resetClientTraffic' => [static fn(ProviderInterface $p) => $p->resetClientTraffic($name), [$row(1), $ok, $row(1)], [$list, "POST /panel/api/inbounds/updateClientTraffic/{$name}", $list]];
        yield 'configsOf (nothing asked)' => [
            static function (ProviderInterface $p) use ($name): void {
                try {
                    $p->configsOf($name);
                } catch (UnsupportedOperationException) {
                    // What the case is about: the panel has no route for them, and none is asked.
                }
            },
            [],
            [],
        ];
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

        self::assertSame($expected === [] ? [] : ['POST /login', ...$expected], array_map(static fn(string $sent): string => str_replace(' ' . self::BASE_PATH . '/', ' /', $sent), $this->panel->calls()));
        foreach ($this->panel->history as $i => $entry) {
            self::assertDocumented($entry['request'], $i === 0 ? VpnUiAnswers::signedIn() : $answers[$i - 1]);
        }
    }

    public function testEveryProviderMethodHasACase(): void
    {
        $covered = array_unique(array_map(static fn(string $case): string => (string) strtok($case, ' '), array_keys(iterator_to_array(self::calls()))));
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(ProviderInterface::class))->getMethods());

        self::assertEqualsCanonicalizing($methods, array_values($covered), 'a ProviderInterface method without a contract case, or a case for one that is gone');
    }

    /** The panel of the flows' tests answers as this description says, or not at all: each of its answers passes here. */
    public function testThePanelThatKeepsWhatItIsToldAnswersAsDescribed(): void
    {
        $list = new Request('GET', 'https://vu.test/aX9k2m/panel/api/clients/list');
        $answer = VpnUiAnswers::listed(VpnUiAnswers::row());
        self::assertSame($answer, VpnUiPanel::described($list, '/panel/api/clients/list', $answer));

        foreach (['/panel/api/clients/list' => VpnUiAnswers::listed(['email' => 'amir_1']), '/panel/api/clients/all' => $answer] as $path => $wrong) {
            try {
                VpnUiPanel::described($list, $path, $wrong);
                self::fail("{$path}: taken for the panel's.");
            } catch (\LogicException $e) {
                self::assertStringContainsString($path, $e->getMessage());
            }
        }
    }

    /** What the panel asks of a client's entry: an email, and what its protocol knows it by. */
    public function testAnEntryWithoutWhatThePanelAsksForIsNotDescribed(): void
    {
        $api = PanelDescription::of('vpn-ui');
        $schema = ['$ref' => '#/components/schemas/ClientEntry'];
        foreach ([['id' => 'a'], ['password' => 'a'], ['auth' => 'a']] as $identity) {
            self::assertNull($api->misfit($identity + ['email' => 'amir_1'], $schema, 'the entry', request: true));
        }
        self::assertNotNull($api->misfit(['email' => 'amir_1'], $schema, 'the entry', request: true));
        self::assertNotNull($api->misfit(['id' => 'a'], $schema, 'the entry', request: true));
    }

    /** What sets it apart from 3x-ui, whose own description has none of it: the test of a connection leans on that. */
    public function testTheDescriptionHasWhatSetsVpnUiApart(): void
    {
        $api = PanelDescription::of('vpn-ui');
        $own = ['GET /panel/api/clients/assignable', 'GET /panel/admins/permissions', 'GET /panel/api/server/checkUpdate', 'POST /panel/api/inbounds/{id}/delClientByEmail/{email}'];

        self::assertSame([], array_diff($own, $api->operations()));
        self::assertSame([], array_intersect($own, PanelDescription::of('3x-ui')->operations()));
        self::assertSame('1.9.4', $api->spec['info']['version'], 'the release the connector was written from');
        self::assertTrue(version_compare(VpnUiClient::FLOOR, $api->spec['info']['version'], '<='));
    }

    /**
     * The request is an operation of the description, with the query, body and session the description gives it, and the
     * answer queued for it fits what the operation answers.
     */
    private static function assertDocumented(RequestInterface $request, Response $answer): void
    {
        $method = $request->getMethod();
        self::assertStringStartsWith(self::BASE_PATH . '/', $request->getUri()->getPath(), 'every request goes under the panel\'s base path');
        $path = substr($request->getUri()->getPath(), strlen(self::BASE_PATH));

        $api = PanelDescription::of('vpn-ui');
        [$template, $operation] = $api->operation($method, $path);
        self::assertNotNull($operation, "{$method} {$path} is not in the panel's description");
        $key = "{$method} {$template}";
        self::assertNull($misfit = $api->misaddressed($template, $operation, $path, $request->getUri()->getQuery()), "{$key}: {$misfit}");
        self::assertSame(isset($operation['security']) ? 'vpn-ui=c2Vzc2lvbi1vbmU=' : '', $request->getHeaderLine('Cookie'), "{$key}: the session exactly where it is asked for");

        $described = $operation['responses'][(string) $answer->getStatusCode()]['content']['application/json']['schema'] ?? null;
        self::assertIsArray($described, "{$key}: the answer queued is one the description gives it");
        self::assertNull($misfit = $api->misfit(json_decode((string) $answer->getBody(), true), $described, 'the answer'), "{$key}: {$misfit}");

        $content = $operation['requestBody']['content'] ?? null;
        if (!is_array($content)) {
            self::assertSame('', (string) $request->getBody(), "{$key} takes no body");

            return;
        }
        $type = (string) array_key_first($content);
        self::assertStringStartsWith($type, $request->getHeaderLine('Content-Type'), "{$key} takes {$type}");
        $schema = $content[$type]['schema'];
        $sent = $type === 'application/json' ? json_decode((string) $request->getBody(), true) : self::fields($request, $schema['properties']);

        self::assertNull($misfit = $api->misfit($sent, $schema, 'body', request: true), "{$key}: {$misfit}");
    }

    /**
     * A form's fields as the panel reads each: a list of every value sent under its name where it takes a list, a number
     * or a switch where it takes one, JSON text decoded.
     *
     * @param array<string, array<string, mixed>> $described
     * @return array<string, mixed>
     */
    private static function fields(RequestInterface $request, array $described): array
    {
        $fields = [];
        foreach (VpnUiAnswers::form($request) as $name => $values) {
            $schema = $described[$name] ?? [];
            $fields[$name] = match (true) {
                ($schema['type'] ?? null) === 'array' => array_map(intval(...), $values),
                count($values) > 1 => self::fail("{$name} is sent more than once"),
                ($schema['type'] ?? null) === 'integer' => ctype_digit($values[0]) ? (int) $values[0] : $values[0],
                isset($schema['$ref']) => json_decode($values[0], true),
                default => $values[0],
            };
        }

        return $fields;
    }

    /** @param list<Response> $answers */
    private function provider(array $answers): ProviderInterface
    {
        $this->panel = new FakePanel();
        $this->panel->raw(VpnUiAnswers::signedIn(), ...$answers);
        $connection = new PanelConnection('https://vu.test:2083' . self::BASE_PATH);

        return new VpnUiProvider(new VpnUiClient(new PanelHttp($this->panel->client(), new NullLogger()), $connection, new PanelCredentials(AuthMode::Password, username: 'admin', password: 'pw')), $connection);
    }

    private static function link(string $text): ClientLink
    {
        return ClientLink::find($text) ?? self::fail("No link in {$text}.");
    }
}

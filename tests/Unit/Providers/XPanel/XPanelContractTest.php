<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\XPanel;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\XPanel\XPanelClient;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Tests\Support\PanelDescription;

/**
 * Every request the X-Panel connector sends is an operation of the panel's API as its source has it
 * (tests/Fixtures/x-panel-openapi.json, written from its routes and controller: the panel publishes no description): that
 * method and path, a form of the fields its validation takes, in values it takes. Every answer the fake panel gives in
 * these cases fits what the description gives the operation, so the other tests here lean on the panel's shapes, not
 * on wished ones. A reflection guard keeps a case per ProviderInterface method.
 */
final class XPanelContractTest extends TestCase
{
    protected function setUp(): void
    {
        Carbon::setTestNow('2026-12-28 12:00:00 UTC');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    /** @return iterable<string, array{\Closure(ProviderInterface): mixed, list<array<string, mixed>>, list<string>}> The call, the panel's users, and the operations it sends */
    public static function calls(): iterable
    {
        $read = 'GET /api/{token}/user/{username}';
        $edit = [$read, 'POST /api/edituser', $read];
        $waiting = ['start_date' => '', 'date_one_connect' => '31'];
        $deadline = Expiry::at(new \DateTimeImmutable('2027-01-27 12:00:00 UTC'));
        $past = Expiry::at(new \DateTimeImmutable('2026-12-01 12:00:00 UTC'));

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), [], [$read, 'GET /api/{token}/online']];
        yield 'status' => [static function (ProviderInterface $p): void {
            try {
                $p->status();
                self::fail('X-Panel has no status to answer.');
            } catch (UnsupportedOperationException) {
                // The panel has no such route: nothing is asked.
            }
        }, [], []];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [], []];
        yield 'servesSubscriptions' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), [], []];
        yield 'createClient' => [static fn(ProviderInterface $p) => $p->createClient([], new ClientSpec('xp_amir_1', 1_500_000_001, $deadline, 2, 42, '42 | amir')), [], ['POST /api/adduser', $read]];
        yield 'createClient (waiting for the first connection)' => [static fn(ProviderInterface $p) => $p->createClient([], new ClientSpec('xp_amir_1', expiry: Expiry::afterFirstUse(86_400))), [], ['POST /api/adduser', $read]];
        yield 'createClient (ended and off)' => [static fn(ProviderInterface $p) => $p->createClient([], new ClientSpec('xp_amir_1', expiry: $past, enabled: false)), [], ['POST /api/adduser', $read, 'POST /api/renewal', 'POST /api/deactive', 'POST /api/deactive', $read]];
        yield 'updateClient' => [static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', 1 << 30, $deadline, 3)), [['email' => 'a@example.com', 'desc' => 'x']], $edit];
        yield 'updateClient (its clock started)' => [static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1')), [$waiting], [$read, 'POST /api/renewal', 'POST /api/edituser', $read]];
        yield 'updateClient (ended)' => [static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', expiry: $past)), [[]], [$read, 'POST /api/edituser', 'POST /api/renewal', $read]];
        yield 'rotateClientCredentials' => [static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'), [['end_date' => '2027-01-28']], [$read, 'POST /api/edituser', 'GET /api/{token}/kill/user/{username}', $read]];
        yield 'setClientEnabled (off)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [[]], [$read, 'POST /api/deactive', 'POST /api/deactive']];
        yield 'setClientEnabled (on)' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', true), [['status' => 'deactive']], [$read, 'POST /api/active']];
        yield 'deleteClient' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [[]], [$read, 'POST /api/edituser', 'POST /api/delete']];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient('amir_1', true), [[]], [$read, 'GET /api/{token}/online']];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [[], ['username' => 'sara_2'] + $waiting], ['GET /api/{token}/listuser']];
        yield 'findClientByLink' => [static fn(ProviderInterface $p) => $p->findClientByLink(ClientLink::find('ssh://amir_1:OLDPASS234567@xp.example:22/#amir_1') ?? self::fail('no link')), [[]], [$read]];
        yield 'resetClientTraffic' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [['status' => 'traffic']], ['POST /api/retraffic', $read, 'POST /api/active']];
        yield 'configsOf' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [[]], [$read]];
    }

    /**
     * @param \Closure(ProviderInterface): mixed $call
     * @param list<array<string, mixed>> $users
     * @param list<string> $expected
     */
    #[DataProvider('calls')]
    public function testEveryCallIsAnOperationOfThePanels(\Closure $call, array $users, array $expected): void
    {
        $panel = new FakeXPanel();
        $panel->online = [['username' => 'sara_2', 'connection' => 'one connection', 'ip' => '203.0.113.9', 'pid' => '77']];
        foreach ($users as $user) {
            $panel->has($user);
        }

        $call($panel->provider());

        self::assertSame($expected, array_map(static fn(array $entry): string => self::documented($entry['request'], $entry['response'] instanceof Response ? $entry['response'] : self::fail('no answer')), $panel->history));
    }

    public function testEveryProviderMethodHasACase(): void
    {
        $covered = array_unique(array_map(static fn(string $case): string => (string) strtok($case, ' '), array_keys(iterator_to_array(self::calls()))));
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(ProviderInterface::class))->getMethods());

        self::assertEqualsCanonicalizing($methods, array_values($covered), 'a ProviderInterface method without a contract case, or a case for one that is gone');
    }

    /** What the connector works around is so in the description: no wait in an edit, no link, no version, no host's vitals. */
    public function testTheDescriptionHasWhatTheConnectorWorksAround(): void
    {
        $api = PanelDescription::of('x-panel');
        $form = static fn(string $path): array => $api->spec['paths'][$path]['post']['requestBody']['content']['application/x-www-form-urlencoded']['schema'];

        self::assertArrayHasKey('connection_start', $form('/api/adduser')['properties']);
        self::assertArrayNotHasKey('connection_start', $form('/api/edituser')['properties'], 'a wait is set as a user is made, and never after');
        self::assertNotContains('expdate', $form('/api/edituser')['required'], 'left out, the user has no end');
        self::assertSame([], array_values(array_filter($api->operations(), static fn(string $operation): bool => preg_match('/sub|link|config|version|status/', $operation) === 1)));
        self::assertSame(XPanelClient::FLOOR, $api->spec['info']['version']);
    }

    /** The operation the request is, once it and its answer fit the description. */
    private static function documented(RequestInterface $request, Response $answer): string
    {
        $api = PanelDescription::of('x-panel');
        $path = $request->getUri()->getPath();
        [$template, $operation] = $api->operation($request->getMethod(), $path);
        self::assertNotNull($operation, "{$request->getMethod()} {$path} is not in the description");
        $key = "{$request->getMethod()} {$template}";
        self::assertNull($misfit = $api->misaddressed($template, $operation, $path, $request->getUri()->getQuery()), "{$key}: {$misfit}");

        $described = $operation['responses'][(string) $answer->getStatusCode()]['content']['application/json']['schema'] ?? null;
        self::assertIsArray($described, "{$key}: the answer is one the description gives it");
        self::assertNull($misfit = $api->misfit(json_decode((string) $answer->getBody(), true), $described, 'the answer'), "{$key}: {$misfit}");

        $form = $operation['requestBody']['content']['application/x-www-form-urlencoded']['schema'] ?? null;
        parse_str((string) $request->getBody(), $fields);
        $form === null
            ? self::assertSame([], $fields, "{$key} takes no form")
            : self::assertNull($misfit = $api->misfit($fields, $form, 'the form', request: true), "{$key}: {$misfit}");

        return $key;
    }
}

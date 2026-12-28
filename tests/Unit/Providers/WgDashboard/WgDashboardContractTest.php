<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\WgDashboard;

use App\Core\Support\SystemSleeper;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardClient;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardProvider;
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
use Tests\Support\PanelDescription;

/**
 * Every request the WGDashboard connector sends — each ProviderInterface method's — is an operation of the description
 * written from the panel's source (tests/Fixtures/wgdashboard-openapi.json, 4.3.5's: the panel publishes none): that
 * method and path, only described query parameters, a body only where one is taken, with described fields alone whose
 * values fit their schemas, and the key on every call. Every answer of the panel the tests play (FakeDashboard) fits
 * what the operation answers. The connector's author wrote that description, so this proves that the connector and the
 * played panel agree with one reading of the source, not with a live panel. A reflection guard keeps a case per
 * ProviderInterface method.
 */
final class WgDashboardContractTest extends TestCase
{
    protected function setUp(): void
    {
        Carbon::setTestNow('2026-12-28 12:00:00 UTC');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    /** @return iterable<string, array{0: \Closure(ProviderInterface): mixed, 1: list<string>, 2?: bool}> The call, the requests it sends, and whether its client is shut out before it */
    public static function calls(): iterable
    {
        $list = 'GET /api/getWireguardConfigurations';
        $peers = 'GET /api/getWireguardConfigurationInfo';
        $file = 'GET /api/getWireguardConfigurationRawFile';
        $settings = 'GET /api/getDashboardConfiguration';
        $jobs = '/api/PeerScheduleJob';
        $notes = 'POST /api/updatePeerSettings/wg0';
        $in = 'POST /api/allowAccessPeers/wg0';
        $out = 'POST /api/restrictPeers/wg0';
        $end = static fn(string $day): Expiry => Expiry::at(new \DateTimeImmutable("{$day}T12:00:00Z"));

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), ['GET /api/getDashboardVersion', $list, $settings]];
        yield 'status' => [static fn(ProviderInterface $p) => $p->status(), ['GET /api/systemStatus', $list, 'GET /api/getDashboardVersion']];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [$list, $settings]];
        yield 'servesSubscriptions' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), []];
        yield 'createClient' => [static fn(ProviderInterface $p) => $p->createClient(['wg0'], new ClientSpec('sara', 1 << 30, $end('2027-01-23'), 2, 42, '42 | sara')), [$list, $settings, $peers, $peers, 'POST /api/addPeers/wg0', "POST {$jobs}", "POST {$jobs}", $notes, $peers, 'GET /api/clients/allConfigurationsPeers']];
        yield 'createClient (an end alone)' => [static fn(ProviderInterface $p) => $p->createClient(['wg0'], new ClientSpec('sara', 0, Expiry::afterFirstUse(86_400))), [$list, $settings, $peers, $peers, 'POST /api/addPeers/wg0', "POST {$jobs}", "PUT {$jobs}", $notes, $peers, 'GET /api/clients/allConfigurationsPeers']];
        yield 'updateClient' => [static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', 2 << 30, $end('2027-02-23'), comment: 'renewed')), [$list, $peers, $peers, "POST {$jobs}", "POST {$jobs}", $notes, "DELETE {$jobs}", "DELETE {$jobs}", $peers]];
        yield 'updateClient (of one that is out)' => [static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', 2 << 30, enabled: false)), [$list, $peers, $peers, $in, $notes, $out, $peers], true];
        yield 'rotateClientCredentials' => [static function (ProviderInterface $p): void {
            try {
                $p->rotateClientCredentials('amir_1');
            } catch (UnsupportedOperationException) {
                // The panel has none: nothing is sent.
            }
        }, []];
        yield 'setClientEnabled' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [$list, $peers, $peers, $notes, $out, $peers]];
        yield 'deleteClient' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [$list, $peers, $peers, 'POST /api/deletePeers/wg0']];
        yield 'deleteClient (of one that is out)' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [$list, $peers, $peers, $in, 'POST /api/deletePeers/wg0'], true];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient('amir_1', presence: true), [$list, $peers, $peers]];
        yield 'findClient (of one that is gone)' => [static fn(ProviderInterface $p) => $p->findClient('nobody'), [$list, $peers, $peers, $list, $peers, $peers, $file, $file]];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [$list, $peers, $peers]];
        yield 'findClientByLink' => [static fn(ProviderInterface $p) => $p->findClientByLink(ClientLink::find('https://vpn.test/sub/a-token-of-a-link') ?? self::fail('no link')), []];
        yield 'configsOf' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [$list, $peers, $peers, 'GET /api/downloadPeer/wg0']];
        yield 'resetClientTraffic' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [$list, $peers, $peers, 'POST /api/resetPeerData/wg0', $peers]];
    }

    /**
     * @param \Closure(ProviderInterface): mixed $call
     * @param list<string> $expected
     */
    #[DataProvider('calls')]
    public function testEveryCallIsAnOperationThePanelDescribes(\Closure $call, array $expected, bool $isOut = false): void
    {
        $panel = new FakeDashboard();
        $panel->offset = 3600;
        $panel->configurations['wg1'] = $panel->configurations['wg0'];
        self::provider($panel)->createClient(['wg0'], new ClientSpec('amir_1', 1 << 30, Expiry::at(new \DateTimeImmutable('2027-01-23T12:00:00Z'))));
        $panel->use('amir_1', 0.1, 0.2);
        if ($isOut) {
            self::provider($panel)->setClientEnabled('amir_1', false);
        }
        $panel->forget();

        $call(self::provider($panel));

        self::assertSame($expected, array_map(static fn(RequestInterface $request): string => "{$request->getMethod()} {$request->getUri()->getPath()}", $panel->requests));
        foreach ($panel->requests as $i => $request) {
            self::assertSame(FakeDashboard::KEY, $request->getHeaderLine('wg-dashboard-apikey'));
            self::assertDocumented($request, $panel->answers[$i]);
        }
    }

    public function testEveryProviderMethodHasACase(): void
    {
        $covered = array_unique(array_map(static fn(string $case): string => (string) strtok($case, ' '), array_keys(iterator_to_array(self::calls()))));
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(ProviderInterface::class))->getMethods());

        self::assertEqualsCanonicalizing($methods, array_values($covered), 'a ProviderInterface method without a contract case, or a case for one that is gone');
    }

    /** Nothing described is left without a caller: a description of routes the shop never asks would prove nothing. */
    public function testEveryOperationDescribedIsOneTheConnectorCalls(): void
    {
        $api = PanelDescription::of('wgdashboard');
        $called = [];
        foreach (self::calls() as $case) {
            foreach ($case[1] as $request) {
                [$method, $path] = explode(' ', $request, 2);
                $called["{$method} {$api->operation($method, $path)[0]}"] = true;
            }
        }

        self::assertEqualsCanonicalizing($api->operations(), array_keys($called));
        self::assertSame('4.3.5', $api->spec['info']['version'], 'the release the connector was written from');
    }

    /**
     * The request is an operation of the description, with the query and body the description gives it, and its answer
     * fits what the operation answers.
     */
    private static function assertDocumented(RequestInterface $request, Response $answer): void
    {
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $api = PanelDescription::of('wgdashboard');
        [$template, $operation] = $api->operation($method, $path);
        self::assertNotNull($operation, "{$method} {$path} is not in the panel's description");
        $key = "{$method} {$template}";
        self::assertNull($misfit = $api->misaddressed($template, $operation, $path, $request->getUri()->getQuery()), "{$key}: {$misfit}");

        $described = $operation['responses'][(string) $answer->getStatusCode()] ?? null;
        self::assertIsArray($described, "{$key}: the answer is one the description gives it");
        self::assertNull($misfit = $api->misfit(json_decode((string) $answer->getBody(), true), $described['content']['application/json']['schema'], 'the answer'), "{$key}: {$misfit}");

        $sent = (string) $request->getBody();
        $schema = $operation['requestBody']['content']['application/json']['schema'] ?? null;
        if ($schema === null) {
            self::assertSame('', $sent, "{$key} takes no body");

            return;
        }
        self::assertStringStartsWith('application/json', $request->getHeaderLine('Content-Type'));
        self::assertNull($misfit = $api->misfit(json_decode($sent, true), $schema, 'body', request: true), "{$key}: {$misfit}");
    }

    private static function provider(FakeDashboard $panel): ProviderInterface
    {
        $connection = new PanelConnection('https://vpn.test:10086');

        return new WgDashboardProvider(new WgDashboardClient(new PanelHttp($panel->client(), new NullLogger()), $connection, new PanelCredentials(AuthMode::Token, token: FakeDashboard::KEY)), $connection, new NullLogger(), new SystemSleeper(), static fn(): array => ['wg0', 'wg1']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Eylandoo;

use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\DTO\Expiry;
use App\Modules\Providers\Exceptions\UnsupportedOperationException;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\PanelDescription;

/**
 * Every request the Eylandoo connector sends is an operation of the panel's API reference
 * (tests/Fixtures/eylandoo-openapi.json, written by hand from it: its `x-source` says what came from where): that method
 * and path, the key in `X-API-KEY`, a body only where one is taken and every field of it as described. The answers each
 * case is tried on are held to it too. A reflection guard keeps a case per ProviderInterface method.
 */
final class EylandooContractTest extends TestCase
{
    use AsksEylandoo;

    private const GIB = 1024 ** 3;

    protected function setUp(): void
    {
        Carbon::setTestNow(new Carbon('2026-12-28 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    /** @return iterable<string, array{\Closure(ProviderInterface): mixed, list<Response>}> The call, and the panel's answers */
    public static function calls(): iterable
    {
        $dated = new ClientSpec('amir_1', 30 * self::GIB, Expiry::at(new \DateTimeImmutable('2027-01-05 10:00:00 UTC')), 2, 42, '42 | amir');
        $waiting = new ClientSpec('amir_1', self::GIB + 1, Expiry::afterFirstUse(30 * 86400), enabled: false);
        $ends = ['expiry_date_actual_iso' => '2027-01-06T00:00:00', 'expiry_date_display' => '2027-01-06', 'remaining_days' => 9];
        $waits = ['activation_type' => 'flexible_days', 'pending_activation_days' => 30, 'data_limit' => 1024.01, 'data_limit_unit' => 'MB', 'max_clients' => 100];
        $began = ['activation_type' => 'flexible_days', 'pending_activation_days' => 30, 'first_connection_at_iso' => '2026-11-20T09:00:00', 'expiry_date_actual_iso' => '2026-12-20T09:00:00', 'download_bytes' => 0, 'upload_bytes' => 0, 'total_traffic_bytes' => 0];
        $none = ['data_limit' => null, 'max_clients' => 100];
        $status = static function (ProviderInterface $p): void {
            try {
                $p->status();
            } catch (UnsupportedOperationException) {
                // Eylandoo reports no host statistics: nothing asked.
            }
        };
        $configs = ['success' => true, 'download_links' => [], 'l2tp_config' => ['enabled' => false], 'cisco_config' => ['enabled' => false], 'singbox_inbounds' => [['tag' => 'reality-main', 'type' => 'vless', 'display_name' => 'Reality Main', 'servers' => [['name' => 'Reality Main', 'address' => 'example.com:20001', 'server_type' => 'main', 'endpoint_id' => 'main', 'is_tunnel' => false, 'is_main' => true, 'share_link' => 'vless://' . self::UUID . '@example.com:20001?type=tcp#amir_1']]]]];

        yield 'testConnection' => [static fn(ProviderInterface $p) => $p->testConnection(), [self::stats(), self::json(['success' => true, 'users' => [self::row()]]), self::user(), self::sub()]];
        yield 'status' => [$status, []];
        yield 'listInbounds' => [static fn(ProviderInterface $p) => $p->listInbounds(), [self::stats()]];
        yield 'servesSubscriptions' => [static fn(ProviderInterface $p) => $p->servesSubscriptions(), []];
        yield 'createClient (a deadline, every kind of inbound)' => [static fn(ProviderInterface $p) => $p->createClient(['openvpn', 'l2tp', 'cisco', 'wg:1', 'wg:2', 'sb:4'], $dated), [self::stats(), self::made(), self::user($ends), self::sub()]];
        yield 'createClient (a term from the first connection, switched off)' => [static fn(ProviderInterface $p) => $p->createClient(['sb:4'], $waiting), [self::stats(), self::made(), self::user($waits), self::done(), self::user(['is_active' => false] + $waits), self::sub()]];
        yield 'createClient (a name taken from a reseller)' => [static fn(ProviderInterface $p) => self::refused(static fn() => $p->createClient(['openvpn'], $dated)), [self::stats(), self::made('amir_1482'), self::done()]];
        yield 'updateClient (a deadline)' => [static fn(ProviderInterface $p) => $p->updateClient($dated), [self::user(), self::done(), self::user($ends)]];
        yield 'updateClient (a term started over, kept off)' => [static fn(ProviderInterface $p) => $p->updateClient($waiting), [self::user($began), self::done(), self::user($waits), self::done(), self::user(['is_active' => false] + $waits)]];
        yield 'updateClient (a term started now, the traffic used kept)' => [static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1', 30 * self::GIB, Expiry::afterFirstUse(86400), 2)), [self::user(['total_traffic_bytes' => 9] + $began), self::done(), self::user(['activation_type' => 'fixed_date', 'expiry_date_actual_iso' => '2026-12-30T00:00:00'] + $began)]];
        yield 'updateClient (no limits)' => [static fn(ProviderInterface $p) => $p->updateClient(new ClientSpec('amir_1')), [self::user(), self::done(), self::user($none)]];
        yield 'rotateClientCredentials' => [static fn(ProviderInterface $p) => $p->rotateClientCredentials('amir_1'), [self::user(), self::sub(), self::json(['success' => true, 'message' => 'Token for \'amir_1\' has been revoked instantly.', 'new_subscription_url' => 'https://sub.eylan.test:2083/sub/NEW_HASH/amir_1']), self::user(), self::sub('NEW_HASH')]];
        yield 'setClientEnabled' => [static fn(ProviderInterface $p) => $p->setClientEnabled('amir_1', false), [self::user(), self::done(), self::user(['is_active' => false])]];
        yield 'deleteClient' => [static fn(ProviderInterface $p) => $p->deleteClient('amir_1'), [self::user(), self::json(['success' => true, 'message' => 'User deleted.'])]];
        yield 'findClient' => [static fn(ProviderInterface $p) => $p->findClient('amir_1', presence: true), [self::user(), self::sub()]];
        yield 'findClient (none)' => [static fn(ProviderInterface $p) => $p->findClient('amir_1'), [self::gone()]];
        yield 'listClients' => [static fn(ProviderInterface $p) => $p->listClients(), [self::json(['success' => true, 'main_admin_users' => [self::row()], 'sub_admins' => [['id' => 1, 'username' => 'agent1', 'users' => []]]])]];
        yield 'listClients (January\'s shape)' => [static fn(ProviderInterface $p) => $p->listClients(), [self::json(['success' => true, 'main_admin' => ['users' => [self::row()]], 'sub_admins' => []])]];
        yield 'findClientByLink' => [static fn(ProviderInterface $p) => $p->findClientByLink(ClientLink::find('https://sub.eylan.test/sub/' . self::TOKEN . '/amir_1 vless://' . self::UUID . '@example.com:1') ?? self::fail('no link')), [self::sub(), self::user(), self::sub()]];
        yield 'resetClientTraffic' => [static fn(ProviderInterface $p) => $p->resetClientTraffic('amir_1'), [self::user(), self::json(['success' => true, 'message' => 'Traffic reset for \'amir_1\'.', 'user_re_enabled' => false]), self::user(['download_bytes' => 0, 'upload_bytes' => 0, 'total_traffic_bytes' => 0])]];
        yield 'configsOf' => [static fn(ProviderInterface $p) => $p->configsOf('amir_1'), [self::json($configs)]];
    }

    /**
     * @param \Closure(ProviderInterface): mixed $call
     * @param list<Response> $answers
     */
    #[DataProvider('calls')]
    public function testEveryCallIsAnOperationTheReferenceDescribes(\Closure $call, array $answers): void
    {
        $api = PanelDescription::of('eylandoo');
        $call($this->provider($answers));

        self::assertCount(count($answers), $this->panel->calls(), 'every answer was asked for');
        foreach ($this->panel->history as $i => ['request' => $request]) {
            $path = $request->getUri()->getPath();
            [$template, $operation] = $api->operation($request->getMethod(), $path);
            $key = "{$request->getMethod()} {$template}";

            self::assertNotNull($operation, "{$key} is not described");
            self::assertNull($api->misaddressed($template, $operation, $path, $request->getUri()->getQuery()));
            self::assertSame(self::API_KEY, $request->getHeaderLine('X-API-KEY'), $key);
            $schema = $operation['requestBody']['content']['application/json']['schema'] ?? null;
            $body = (string) $request->getBody();
            $schema === null ? self::assertSame('', $body, "{$key} takes no body") : self::assertNull($api->misfit(json_decode($body, true), $schema, $key, request: true));

            $answer = json_decode((string) $answers[$i]->getBody(), true);
            $described = $operation['responses'][$answers[$i]->getStatusCode()] ?? $operation['responses']['default'];
            self::assertNull($api->misfit($answer, $described['content']['application/json']['schema'], "{$key}'s answer"));
        }
    }

    public function testEveryProviderMethodHasACase(): void
    {
        $covered = array_unique(array_map(static fn(string $case): string => (string) strtok($case, ' '), array_keys(iterator_to_array(self::calls()))));
        $methods = array_map(static fn(\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(ProviderInterface::class))->getMethods());

        self::assertEqualsCanonicalizing($methods, array_values($covered));
    }

    /** The fixture keeps the operations the connector calls, and those alone. */
    public function testTheDescriptionIsTrimmedToTheOperationsTheConnectorCalls(): void
    {
        $api = PanelDescription::of('eylandoo');
        $called = [];
        foreach (self::calls() as [$call, $answers]) {
            $call($this->provider($answers));
            foreach ($this->panel->history as $entry) {
                $called[] = "{$entry['method']} {$api->operation($entry['method'], $entry['path'])[0]}";
            }
        }

        self::assertEqualsCanonicalizing($api->operations(), array_values(array_unique($called)));
    }

    /** @param \Closure(): mixed $call */
    private static function refused(\Closure $call): void
    {
        try {
            $call();
        } catch (\RuntimeException) {
            return;
        }
        self::fail('expected a refusal');
    }
}

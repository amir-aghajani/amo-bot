<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Fui\FuiDriver;
use App\Modules\Providers\Drivers\Guard\GuardDriver;
use App\Modules\Providers\Drivers\Hiddify\HiddifyDriver;
use App\Modules\Providers\Drivers\HmPanel\HmPanelDriver;
use App\Modules\Providers\Drivers\Marzban\MarzbanDriver;
use App\Modules\Providers\Drivers\NxPanel\NxPanelDriver;
use App\Modules\Providers\Drivers\PasarGuard\PasarGuardDriver;
use App\Modules\Providers\Drivers\Rebecca\RebeccaDriver;
use App\Modules\Providers\Drivers\Remnawave\RemnawaveDriver;
use App\Modules\Providers\Drivers\Sui\SuiDriver;
use App\Modules\Providers\Drivers\ThreeXui\ThreeXuiDriver;
use App\Modules\Providers\Drivers\VpnUi\VpnUiDriver;
use App\Modules\Providers\Drivers\Wui\WuiDriver;
use App\Modules\Providers\Drivers\Zagros\ZagrosDriver;
use App\Modules\Providers\DTO\ClientLink;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\TestCase;

/**
 * An answer a connector does not understand is never "nothing there", whatever the panel: read as none, it would tell a
 * clean-up that a service's client is gone, a sync that every one is, a server that it has no inbounds, and an owner
 * that a wrong address is connected.
 */
final class AnswerNotUnderstoodTest extends TestCase
{
    private const PASSWORD = '';

    /** Another site's JSON, inside each panel's envelope and without one. */
    private const OTHER = ['success' => true, 'obj' => ['status' => 'ok'], 'response' => ['status' => 'ok'], 'status' => 'ok'];

    /** @return iterable<string, array{class-string<PanelDriver>, string, string}> Each connector, with a token its form takes; PASSWORD for one that signs in */
    public static function panels(): iterable
    {
        yield '3X-UI' => [ThreeXuiDriver::class, '3x-ui', 'tok'];
        yield 'PasarGuard' => [PasarGuardDriver::class, 'pasarguard', 'pg_key_0f8e3b2a-1c4d-4e5f-8a9b-0c1d2e3f4a5b'];
        yield 'HMPanel' => [HmPanelDriver::class, 'hmpanel', 'hmp_AbCdEfGhIjKlMnOpQrSt'];
        yield 'Marzban' => [MarzbanDriver::class, 'marzban', self::PASSWORD];
        yield 'Rebecca' => [RebeccaDriver::class, 'rebecca', 'rk_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'];
        yield 'Remnawave' => [RemnawaveDriver::class, 'remnawave', 'eyJhbGciOiJIUzI1NiJ9.eyJ1dWlkIjoiYSJ9.ssssssssssssssssssssssssssssssssssssssssss0'];
        yield 'NX-Panel' => [NxPanelDriver::class, 'nxpanel', 'nx_0123456789abcdef'];
        yield 'Hiddify' => [HiddifyDriver::class, 'hiddify', '3f1c2b4a-5d6e-4f70-8a9b-0c1d2e3f4a5b'];
        yield 'S-UI' => [SuiDriver::class, 's-ui', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'];
        yield 'F-UI' => [FuiDriver::class, 'f-ui', 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'];
        yield 'W-UI' => [WuiDriver::class, 'w-ui', 'wui_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM'];
        yield 'Guard' => [GuardDriver::class, 'guard', 'gk_3f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a'];
        yield 'Zagros' => [ZagrosDriver::class, 'zagros', self::PASSWORD];
        yield 'VPN-UI' => [VpnUiDriver::class, 'vpn-ui', self::PASSWORD];
    }

    /** @param class-string<PanelDriver> $driver */
    #[DataProvider('panels')]
    public function testAnEmptySuccessToAReadIsNoClientMissingAndNoConnection(string $driver, string $key, string $token): void
    {
        foreach (['an empty body' => '', 'a bare value' => 'true'] as $case => $body) {
            $answer = static fn(): Response => new Response(200, ['Content-Type' => 'application/json'], $body);

            $lookup = $this->failure($driver, $key, $token, [$answer(), $answer()], static fn(ProviderInterface $panel) => $panel->findClient('amir_1'));
            self::assertInstanceOf(UnexpectedResponseException::class, $lookup, "{$case}: a client looked for");

            $test = $this->failure($driver, $key, $token, [$answer(), $answer()], static fn(ProviderInterface $panel) => $panel->testConnection());
            self::assertInstanceOf(UnexpectedResponseException::class, $test, "{$case}: the connection tried");
        }
    }

    /**
     * JSON of something else at that address (a health check, another product's API), bare or inside the panel's own
     * envelope, is no panel connected: each connector looks for what it asked for.
     *
     * @param class-string<PanelDriver> $driver
     */
    #[DataProvider('panels')]
    public function testAnotherSitesJsonIsNoConnection(string $driver, string $key, string $token): void
    {
        $list = [['id' => 1, 'title' => 'hello']];
        foreach (['bare' => ['status' => 'ok'], 'a list' => $list, 'in an envelope' => self::OTHER, 'a list in one' => ['obj' => $list, 'response' => $list] + self::OTHER] as $case => $body) {
            $test = $this->failure($driver, $key, $token, [self::json($body), self::json($body)], static fn(ProviderInterface $panel) => $panel->testConnection());

            self::assertNotNull($test, "{$case}: a wrong address counted as connected");
            self::assertNotInstanceOf(NotFoundException::class, $test, $case);
        }
    }

    /** @return iterable<string, array{class-string<PanelDriver>, string, string, list<array<string, mixed>>}> The answers before the list's */
    public static function lists(): iterable
    {
        $panels = iterator_to_array(self::panels());
        yield '3X-UI' => [...$panels['3X-UI'], []];
        yield 'NX-Panel' => [...$panels['NX-Panel'], []];
        yield 'PasarGuard' => [...$panels['PasarGuard'], []];
        yield 'HMPanel' => [...$panels['HMPanel'], []];
        yield 'Marzban' => [...$panels['Marzban'], [['username' => 'admin', 'is_sudo' => true]]];
        yield 'Rebecca' => [...$panels['Rebecca'], [['username' => 'admin', 'role' => 'sudo']]];
        yield 'Remnawave' => [...$panels['Remnawave'], []];
        yield 'S-UI' => [...$panels['S-UI'], []];
        yield 'F-UI' => [...$panels['F-UI'], []];
        yield 'W-UI' => [...$panels['W-UI'], []];
        yield 'Zagros' => [...$panels['Zagros'], [['username' => 'admin', 'is_sudo' => true]]];
        yield 'VPN-UI' => [...$panels['VPN-UI'], [['success' => true, 'msg' => '', 'obj' => [['slug' => 'accessInbounds']]]]];
    }

    /**
     * @param class-string<PanelDriver> $driver
     * @param list<array<string, mixed>> $before
     */
    #[DataProvider('lists')]
    public function testAnObjectWithoutTheListIsNoEmptyList(string $driver, string $key, string $token, array $before): void
    {
        $answers = array_map(self::json(...), [...$before, self::OTHER]);

        self::assertInstanceOf(UnexpectedResponseException::class, $this->failure($driver, $key, $token, $answers, static fn(ProviderInterface $panel) => $panel->listClients()), 'the clients');
        self::assertInstanceOf(UnexpectedResponseException::class, $this->failure($driver, $key, $token, [self::json(self::OTHER)], static fn(ProviderInterface $panel) => $panel->listInbounds()), 'the inbounds');
    }

    /**
     * A link's token is asked about under the path a listed user's own link has: an answer without that list is no
     * panel without users, which would tell a customer that the link is nobody's.
     */
    public function testAnObjectWithoutTheListIsNoLinkOfNobodys(): void
    {
        $link = ClientLink::find('https://sub.example.com/sub/YW1pcl8xLDE3NjAyNjI0MDA8f3Kq1ZbXy') ?? self::fail('no link');
        $panels = iterator_to_array(self::panels());
        // Guard, Hiddify and Zagros find no client by such a token: they ask nothing of it.
        foreach (['3X-UI', 'PasarGuard', 'HMPanel', 'Marzban', 'Rebecca', 'NX-Panel', 'S-UI', 'F-UI', 'W-UI', 'VPN-UI'] as $panel) {
            self::assertInstanceOf(UnexpectedResponseException::class, $this->failure(...[...$panels[$panel], [self::json(self::OTHER)], static fn(ProviderInterface $provider) => $provider->findClientByLink($link)]), $panel);
        }
        self::assertInstanceOf(UnexpectedResponseException::class, $this->failure(...[...$panels['Remnawave'], [self::json(['response' => ['status' => 'ok']])], static fn(ProviderInterface $provider) => $provider->findClientByLink($link)]), 'Remnawave');
    }

    /**
     * What `$call` throws on a server of this connector's that answers `$answers`, a sign-in first for one with a
     * username and password: its token, and the session cookie of the one that signs in so (VPN-UI).
     *
     * @param class-string<PanelDriver> $driver
     * @param list<Response> $answers
     * @param \Closure(ProviderInterface): mixed $call
     */
    private function failure(string $driver, string $key, string $token, array $answers, \Closure $call): ?ProviderException
    {
        $this->app(); // the encrypter the Server's casts need
        $panel = new FakePanel();
        $way = $token === self::PASSWORD ? ['username' => 'admin', 'password' => 'pw'] : ['api_token' => $token];
        if ($token === self::PASSWORD) {
            $panel->raw(new Response(200, ['Content-Type' => 'application/json', 'Set-Cookie' => 'vpn-ui=session-1; Path=/; HttpOnly'], '{"access_token":"jwt","success":true,"msg":"","obj":null}'));
        }
        $panel->raw(...$answers);
        $server = new Server(['name' => 'P', 'driver' => $key, 'base_url' => 'https://panel.example.com/AdminPath', 'meta' => ['subscription_url' => 'https://sub.example.com/sub']] + $way);

        try {
            $call($this->service($driver)->connect($server, new PanelHttp($panel->client(), new NullLogger())));
        } catch (ProviderException $e) {
            return $e;
        }

        return null;
    }

    private static function json(mixed $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

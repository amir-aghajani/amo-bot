<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\Contracts\PanelDriver;
use App\Modules\Providers\Contracts\ProviderInterface;
use App\Modules\Providers\Drivers\Eylandoo\EylandooDriver;
use App\Modules\Providers\Drivers\Fui\FuiDriver;
use App\Modules\Providers\Drivers\Guard\GuardDriver;
use App\Modules\Providers\Drivers\Hiddify\HiddifyDriver;
use App\Modules\Providers\Drivers\HmPanel\HmPanelDriver;
use App\Modules\Providers\Drivers\Ibsng\IbsngDriver;
use App\Modules\Providers\Drivers\Ibsng\Method;
use App\Modules\Providers\Drivers\Marzban\MarzbanDriver;
use App\Modules\Providers\Drivers\Marzneshin\MarzneshinDriver;
use App\Modules\Providers\Drivers\NxPanel\NxPanelDriver;
use App\Modules\Providers\Drivers\PasarGuard\PasarGuardDriver;
use App\Modules\Providers\Drivers\Rebecca\RebeccaDriver;
use App\Modules\Providers\Drivers\Remnawave\RemnawaveDriver;
use App\Modules\Providers\Drivers\Sui\SuiDriver;
use App\Modules\Providers\Drivers\ThreeXui\ThreeXuiDriver;
use App\Modules\Providers\Drivers\VpnUi\VpnUiDriver;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardDriver;
use App\Modules\Providers\Drivers\WgEasy\WgEasyDriver;
use App\Modules\Providers\Drivers\Wui\WuiDriver;
use App\Modules\Providers\Drivers\XPanel\XPanelDriver;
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
use Tests\Support\CoversEveryConnector;
use Tests\Support\FakePanel;
use Tests\TestCase;
use Tests\Unit\Providers\Ibsng\IbsngAnswers;

/**
 * An answer a connector does not understand is never "nothing there", whatever the panel: read as none, it would tell a
 * clean-up that a service's client is gone, a sync that every one is, a server that it has no inbounds, and an owner
 * that a wrong address is connected.
 */
final class AnswerNotUnderstoodTest extends TestCase
{
    use CoversEveryConnector;

    private const PASSWORD = '';

    /** Another site's JSON, inside each panel's envelope and without one. */
    private const OTHER = ['success' => true, 'obj' => ['status' => 'ok'], 'response' => ['status' => 'ok'], 'status' => 'ok'];

    /** The panel the last connector was asked against (failure()). */
    private FakePanel $panel;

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
        yield 'Marzneshin' => [MarzneshinDriver::class, 'marzneshin', self::PASSWORD];
        yield 'Eylandoo' => [EylandooDriver::class, 'eylandoo', 'y0ur_s3cur3_ap1_k3y_h3r3'];
        yield 'WGDashboard' => [WgDashboardDriver::class, 'wgdashboard', 'kZ8vQ2mT5xR1nB7yL4cW9dF3gH6jP0sA_uE-iOaVtXk'];
        yield 'wg-easy' => [WgEasyDriver::class, 'wg-easy', self::PASSWORD];
        yield 'X-Panel' => [XPanelDriver::class, 'x-panel', '1767000000ABCDEFGH1234567'];
        yield 'IBSng' => [IbsngDriver::class, 'ibsng', self::PASSWORD];
    }

    /** @param class-string<PanelDriver> $driver */
    #[DataProvider('panels')]
    public function testAnEmptySuccessToAReadIsNoClientMissingAndNoConnection(string $driver, string $key, string $token): void
    {
        $name = $this->service($driver)->capabilities()->names->fit('amir_1');
        foreach (['an empty body' => '', 'a bare value' => 'true'] as $case => $body) {
            $answer = static fn(): Response => new Response(200, ['Content-Type' => 'application/json'], $body);

            $lookup = $this->failure($driver, $key, $token, [$answer(), $answer()], static fn(ProviderInterface $panel) => $panel->findClient($name));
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

    /** Marzneshin signs in as Marzban does, at Guard's path: a server added under the wrong one of them is no connection. */
    public function testMarzneshinMarzbanAndGuardAreNotTakenForEachOther(): void
    {
        $theirs = ['Marzneshin' => ['items' => [], 'total' => 0, 'page' => 1, 'size' => 1, 'pages' => 0], 'Marzban' => ['users' => [], 'total' => 0]];
        foreach ([[MarzbanDriver::class, 'marzban', 'Marzneshin'], [GuardDriver::class, 'guard', 'Marzneshin'], [MarzneshinDriver::class, 'marzneshin', 'Marzban']] as [$driver, $key, $other]) {
            $test = $this->failure($driver, $key, self::PASSWORD, [self::json($theirs[$other])], static fn(ProviderInterface $panel) => $panel->testConnection());

            self::assertInstanceOf(UnexpectedResponseException::class, $test, "{$key} on a panel of {$other}'s");
        }
    }

    public function testEveryConnectorIsAmongThem(): void
    {
        $custom = ['custom' => 'its recipe says what an answer means (CustomProviderTest)'];

        $this->assertCoversEveryConnector(array_column(iterator_to_array(self::panels()), 1), $custom);
        $whole = 'sold whole, it asks nothing for its inbounds; its own provider test holds the clients';
        $this->assertCoversEveryConnector(array_column(iterator_to_array(self::lists()), 1), $custom + ['hiddify' => $whole, 'wg-easy' => $whole, 'x-panel' => $whole]);
    }

    /** @return iterable<string, array{class-string<PanelDriver>, string, string, list<mixed>}> The answers before the list's */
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
        yield 'Guard' => [...$panels['Guard'], []];
        yield 'Zagros' => [...$panels['Zagros'], [['username' => 'admin', 'is_sudo' => true]]];
        yield 'VPN-UI' => [...$panels['VPN-UI'], [['success' => true, 'msg' => '', 'obj' => [['slug' => 'accessInbounds']]]]];
        yield 'Marzneshin' => [...$panels['Marzneshin'], [['username' => 'admin', 'is_sudo' => true]]];
        yield 'Eylandoo' => [...$panels['Eylandoo'], []];
        yield 'WGDashboard' => [...$panels['WGDashboard'], []];
        yield 'IBSng' => [...$panels['IBSng'], [true]]; // the admin may see every user
    }

    /**
     * In the panel's own format: JSON — or, of IBSng, XML-RPC, to which JSON is another site's page.
     *
     * @param class-string<PanelDriver> $driver
     * @param list<mixed> $before
     */
    #[DataProvider('lists')]
    public function testAnObjectWithoutTheListIsNoEmptyList(string $driver, string $key, string $token, array $before): void
    {
        $written = $key === 'ibsng' ? IbsngAnswers::ok(...) : self::json(...);
        $answers = array_map($written, [...$before, self::OTHER]);

        self::assertInstanceOf(UnexpectedResponseException::class, $this->failure($driver, $key, $token, $answers, static fn(ProviderInterface $panel) => $panel->listClients()), 'the clients');
        if ($key === 'ibsng') {
            self::assertSame([Method::HasPermission->value, Method::SearchUsers->value], $this->methods(), 'the clients were asked for');
        }
        self::assertInstanceOf(UnexpectedResponseException::class, $this->failure($driver, $key, $token, [$written(self::OTHER)], static fn(ProviderInterface $panel) => $panel->listInbounds()), 'the inbounds');
        if ($key === 'ibsng') {
            self::assertSame([Method::Groups->value], $this->methods(), 'the groups were asked for');
        }
    }

    /** @return list<string> The methods of IBSng the last connector called (failure()): each goes to one address */
    private function methods(): array
    {
        return array_map(static fn(array $call): string => IbsngAnswers::called($call['request'])[0], $this->panel->history);
    }

    /**
     * A link's token is asked about under the path a listed user's own link has: an answer without that list is no
     * panel without users, which would tell a customer that the link is nobody's.
     */
    public function testAnObjectWithoutTheListIsNoLinkOfNobodys(): void
    {
        $link = ClientLink::find('https://sub.example.com/sub/YW1pcl8xLDE3NjAyNjI0MDA8f3Kq1ZbXy') ?? self::fail('no link');
        $panels = iterator_to_array(self::panels());
        // Guard, Hiddify, Zagros and Marzneshin find no client by such a token, nor Eylandoo without the user's name
        // beside it: they ask nothing of it. WGDashboard, wg-easy, X-Panel and IBSng have no
        // subscription links.
        foreach (['3X-UI', 'PasarGuard', 'HMPanel', 'Marzban', 'Rebecca', 'NX-Panel', 'S-UI', 'F-UI', 'W-UI', 'VPN-UI'] as $panel) {
            self::assertInstanceOf(UnexpectedResponseException::class, $this->failure(...[...$panels[$panel], [self::json(self::OTHER)], static fn(ProviderInterface $provider) => $provider->findClientByLink($link)]), $panel);
        }
        self::assertInstanceOf(UnexpectedResponseException::class, $this->failure(...[...$panels['Remnawave'], [self::json(['response' => ['status' => 'ok']])], static fn(ProviderInterface $provider) => $provider->findClientByLink($link)]), 'Remnawave');
    }

    /**
     * What `$call` throws on a server of this connector's that answers `$answers`, a sign-in first for one with a
     * username and password: its token, and the session cookie of the one that signs in so (VPN-UI). wg-easy and
     * IBSng have no sign-in: the username and password go with every call, so the first answer is the call's.
     *
     * @param class-string<PanelDriver> $driver
     * @param list<Response> $answers
     * @param \Closure(ProviderInterface): mixed $call
     */
    private function failure(string $driver, string $key, string $token, array $answers, \Closure $call): ?ProviderException
    {
        $this->app(); // the encrypter the Server's casts need
        $this->panel = $panel = new FakePanel();
        $way = $token === self::PASSWORD ? ['username' => 'admin', 'password' => 'pw'] : ['api_token' => $token];
        if ($token === self::PASSWORD && !in_array($key, ['wg-easy', 'ibsng'], true)) {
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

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
use App\Modules\Providers\DTO\ClientSpec;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Models\Server;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * A read a connector makes before its write — the client to change, the panel's inbounds — that times out sent no
 * write: never one that may have landed (ProviderException::mayHaveBeenDone()), so a gift waits for the panel instead of
 * counting the service failed, and a sale looks for no client of that name. Marzban's, Zagros's and VPN-UI's, behind
 * their sign-in, are MarzbanProviderTest's, ZagrosProviderTest's and VpnUiProviderTest's.
 */
final class ReadBeforeWriteTest extends TestCase
{
    private const REBECCA = 'rk_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    private const REMNAWAVE = 'eyJhbGciOiJIUzI1NiJ9.eyJ1dWlkIjoiYSJ9.ssssssssssssssssssssssssssssssssssssssssss0';
    private const NXPANEL = 'nx_0123456789abcdef';
    private const SUI = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const GUARD = 'gk_3f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a';
    private const WUI = 'wui_q3Jm9xT2vK7bR1nY5sL8wD4fH6gP0aZcXeUiOoVtBkM';

    /** @return iterable<string, array{class-string<PanelDriver>, string, string, string}> */
    public static function writes(): iterable
    {
        yield '3X-UI: an update' => [ThreeXuiDriver::class, '3x-ui', 'tok', 'update'];
        yield '3X-UI: a new link' => [ThreeXuiDriver::class, '3x-ui', 'tok', 'rotate'];
        yield 'PasarGuard: switching on' => [PasarGuardDriver::class, 'pasarguard', 'pg_key_0f8e3b2a-1c4d-4e5f-8a9b-0c1d2e3f4a5b', 'switch on'];
        yield 'HMPanel: an update' => [HmPanelDriver::class, 'hmpanel', 'hmp_AbCdEfGhIjKlMnOpQrSt', 'update'];
        yield 'Rebecca: an update' => [RebeccaDriver::class, 'rebecca', self::REBECCA, 'update'];
        yield 'Rebecca: a switch' => [RebeccaDriver::class, 'rebecca', self::REBECCA, 'switch off'];
        yield 'Remnawave: an update' => [RemnawaveDriver::class, 'remnawave', self::REMNAWAVE, 'update'];
        yield 'Remnawave: a delete' => [RemnawaveDriver::class, 'remnawave', self::REMNAWAVE, 'delete'];
        yield 'NX-Panel: an update' => [NxPanelDriver::class, 'nxpanel', self::NXPANEL, 'update'];
        yield 'NX-Panel: a traffic reset' => [NxPanelDriver::class, 'nxpanel', self::NXPANEL, 'reset'];
        yield 'Hiddify: an update' => [HiddifyDriver::class, 'hiddify', '3f1c2b4a-5d6e-4f70-8a9b-0c1d2e3f4a5b', 'update'];
        yield 'S-UI: a new client' => [SuiDriver::class, 's-ui', self::SUI, 'create'];
        yield 'S-UI: an update' => [SuiDriver::class, 's-ui', self::SUI, 'update'];
        yield 'F-UI: a new client' => [FuiDriver::class, 'f-ui', self::SUI, 'create'];
        yield 'F-UI: an update' => [FuiDriver::class, 'f-ui', self::SUI, 'update'];
        yield 'Guard: an update' => [GuardDriver::class, 'guard', self::GUARD, 'update'];
        yield 'Guard: a new link' => [GuardDriver::class, 'guard', self::GUARD, 'rotate'];
        yield 'Guard: a switch' => [GuardDriver::class, 'guard', self::GUARD, 'switch off'];
        yield 'Guard: a delete' => [GuardDriver::class, 'guard', self::GUARD, 'delete'];
        yield 'Guard: a traffic reset' => [GuardDriver::class, 'guard', self::GUARD, 'reset'];
        yield 'W-UI: a new client' => [WuiDriver::class, 'w-ui', self::WUI, 'create'];
        yield 'W-UI: an update' => [WuiDriver::class, 'w-ui', self::WUI, 'update'];
        yield 'W-UI: a new link' => [WuiDriver::class, 'w-ui', self::WUI, 'rotate'];
        yield 'W-UI: switching off' => [WuiDriver::class, 'w-ui', self::WUI, 'switch off'];
        yield 'W-UI: switching on' => [WuiDriver::class, 'w-ui', self::WUI, 'switch on'];
        yield 'W-UI: a delete' => [WuiDriver::class, 'w-ui', self::WUI, 'delete'];
        yield 'W-UI: a traffic reset' => [WuiDriver::class, 'w-ui', self::WUI, 'reset'];
    }

    /** @param class-string<PanelDriver> $driver */
    #[DataProvider('writes')]
    public function testAReadBeforeAWriteThatTimesOutSaysNothingWasWritten(string $driver, string $key, string $token, string $write): void
    {
        $this->app(); // the encrypter the Server's casts need
        $panel = new FakePanel();
        $panel->refuse(self::timeout());
        $server = new Server(['name' => 'P', 'driver' => $key, 'base_url' => 'https://panel.example.com/AdminPath', 'api_token' => $token, 'meta' => []]);
        $provider = $this->service($driver)->connect($server, new PanelHttp($panel->client(), new NullLogger()));

        $thrown = null;
        try {
            self::write($provider, $write);
        } catch (ProviderException $e) {
            $thrown = $e;
        }

        self::assertNotNull($thrown, 'nothing answered');
        self::assertFalse($thrown->mayHaveBeenDone(), 'no write was sent');
        self::assertTrue($thrown->unavailable(), 'the panel out of reach: tried again once it answers');
        self::assertCount(1, $panel->calls(), 'the read alone');
        self::assertStringStartsWith('GET ', $panel->calls()[0]);
    }

    /** @return iterable<string, array{class-string<PanelDriver>, string}> The connectors that sign in with a username and password */
    public static function signIns(): iterable
    {
        yield '3X-UI' => [ThreeXuiDriver::class, '3x-ui'];
        yield 'PasarGuard' => [PasarGuardDriver::class, 'pasarguard'];
        yield 'Marzban' => [MarzbanDriver::class, 'marzban'];
        yield 'S-UI' => [SuiDriver::class, 's-ui'];
        yield 'F-UI' => [FuiDriver::class, 'f-ui'];
        yield 'Guard' => [GuardDriver::class, 'guard'];
        yield 'Zagros' => [ZagrosDriver::class, 'zagros'];
        yield 'VPN-UI' => [VpnUiDriver::class, 'vpn-ui'];
    }

    /**
     * A sign-in is never the write a call is for: one that times out sent no write. A traffic reset, which some of them
     * send with no read before it.
     *
     * @param class-string<PanelDriver> $driver
     */
    #[DataProvider('signIns')]
    public function testASignInThatTimesOutBeforeAWriteSaysNothingWasWritten(string $driver, string $key): void
    {
        [$thrown, $panel] = $this->failed($driver, $key, [self::timeout()], 'reset');

        self::assertFalse($thrown->mayHaveBeenDone(), 'no write was sent');
        self::assertTrue($thrown->unavailable());
        self::assertCount(1, $panel->calls(), 'the sign-in alone');
    }

    /**
     * A user made switched on, whose switch-off meets the token refused and a sign-in that times out: that sent nothing —
     * yet the user is there, unless the panel takes it back.
     */
    public function testASignInThatFailsAfterTheClientWasMadeLeavesItMaybeMade(): void
    {
        foreach (['PasarGuard' => [PasarGuardDriver::class, 'pasarguard', []], 'Marzban' => [MarzbanDriver::class, 'marzban', [self::json(['vless' => [['tag' => '3', 'protocol' => 'vless']]])]]] as $case => [$driver, $key, $reads]) {
            $made = [self::json(['access_token' => 'jwt-1']), ...$reads, self::json(['username' => 'amir_1', 'status' => 'active']), new Response(401), self::timeout()];

            [$left] = $this->failed($driver, $key, [...$made, self::timeout()], 'create off');
            self::assertTrue($left->mayHaveBeenDone(), "{$case}: not taken back, so there");

            [$taken, $panel] = $this->failed($driver, $key, [...$made, self::json(['access_token' => 'jwt-2']), new Response(204)], 'create off');
            self::assertFalse($taken->mayHaveBeenDone(), "{$case}: taken back, so gone");
            self::assertStringStartsWith('DELETE ', $panel->calls()[count($panel->calls()) - 1]);
        }
    }

    /**
     * What `$write` throws on a server signed in to with a username and password that answers `$answers`.
     *
     * @param class-string<PanelDriver> $driver
     * @param list<Response|NetworkException> $answers
     * @return array{ProviderException, FakePanel}
     */
    private function failed(string $driver, string $key, array $answers, string $write): array
    {
        $this->app(); // the encrypter the Server's casts need
        $panel = new FakePanel();
        foreach ($answers as $answer) {
            PanelFailures::queue($panel, $answer);
        }
        $server = new Server(['name' => 'P', 'driver' => $key, 'base_url' => 'https://panel.example.com/AdminPath', 'username' => 'admin', 'password' => 'pw', 'meta' => []]);

        try {
            self::write($this->service($driver)->connect($server, new PanelHttp($panel->client(), new NullLogger())), $write);
        } catch (ProviderException $e) {
            return [$e, $panel];
        }

        self::fail('nothing answered');
    }

    private static function timeout(): NetworkException
    {
        return PanelFailures::curl(PanelFailures::TIMEOUT);
    }

    private static function json(mixed $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    private static function write(ProviderInterface $panel, string $write): void
    {
        switch ($write) {
            case 'create':
                $panel->createClient(['1'], new ClientSpec('amir_1'));
                break;
            case 'create off':
                $panel->createClient(['3'], new ClientSpec('amir_1', enabled: false));
                break;
            case 'update':
                $panel->updateClient(new ClientSpec('amir_1', 10 * 1024 ** 3));
                break;
            case 'rotate':
                $panel->rotateClientCredentials('amir_1');
                break;
            case 'delete':
                $panel->deleteClient('amir_1');
                break;
            case 'reset':
                $panel->resetClientTraffic('amir_1');
                break;
            default:
                $panel->setClientEnabled('amir_1', $write === 'switch on');
        }
    }
}

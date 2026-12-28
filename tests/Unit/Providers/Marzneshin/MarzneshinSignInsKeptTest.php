<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Marzneshin;

use App\Core\Security\Encrypter;
use App\Core\Support\Files;
use App\Modules\Providers\Drivers\Marzban\MarzbanClient;
use App\Modules\Providers\Drivers\Marzneshin\MarzneshinClient;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelTokens;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\TestCase;

/**
 * The bearer token an admin's sign-in on a Marzneshin panel gives, kept across requests in the panels' token store
 * (PanelTokens), encrypted, so every PHP request does not sign in again.
 * Until shortly before the end its JWT names — the panel's own setting —, else for a day; one the panel refuses dropped
 * and renewed once; nothing kept for a server not saved yet, nothing reused once the password, the address or the
 * server changes, and never a token Marzban's connector kept for the same server.
 */
final class MarzneshinSignInsKeptTest extends TestCase
{
    private const BASE = 'https://mn.test:8000';
    private const SERVER = 7;

    private FakePanel $panel;

    private string $directory;

    private PanelTokens $tokens;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-24 10:00:00');
        $this->panel = new FakePanel();
        $this->directory = $this->scratchDir() . '/panel-tokens';
        $this->tokens = new PanelTokens($this->service(Encrypter::class), $this->directory);
    }

    public function testAClientOfAnotherRequestUsesTheKeptTokenWithoutSigningIn(): void
    {
        $this->panel->raw(self::token('jwt-1'), self::json(200, []), self::json(200, ['again' => true]));

        $this->client()->get('/api/admins/current');
        self::assertSame(['again' => true], $this->client()->get('/api/admins/current'), 'the next request: a client of its own');

        self::assertSame(['POST /api/admins/token', 'GET /api/admins/current', 'GET /api/admins/current'], $this->panel->calls(), 'one sign-in for both');
        self::assertSame('Bearer jwt-1', $this->panel->request(2)->getHeaderLine('Authorization'));
        $kept = Files::in($this->directory);
        self::assertCount(1, $kept);
        self::assertStringNotContainsString('jwt-1', (string) file_get_contents($kept[0]), 'kept encrypted');

        // A token that names no end is kept a day, the panel's default: then one sign-in again.
        Carbon::setTestNow('2026-12-25 10:00:00');
        $this->panel->reset();
        $this->panel->raw(self::token('jwt-2'), self::json(200, []));
        $this->client()->get('/api/admins/current');
        self::assertSame(['POST /api/admins/token', 'GET /api/admins/current'], $this->panel->calls());
    }

    /** The panel's JWT_ACCESS_TOKEN_EXPIRE_MINUTES may give tokens of any life: one is sent until shortly before the end it names. */
    public function testATokenIsKeptUntilShortlyBeforeTheEndItNames(): void
    {
        $now = Carbon::now()->getTimestamp();
        $jwt = self::jwt(['sub' => 'admin', 'access' => 'sudo', 'iat' => $now, 'exp' => $now + 3600]);
        $this->panel->raw(self::token($jwt), self::json(200, []), self::json(200, []));

        $this->client()->get('/api/admins/current');
        Carbon::setTestNow(Carbon::createFromTimestamp($now + 3000));
        $this->client()->get('/api/admins/current');
        self::assertSame(['POST /api/admins/token', 'GET /api/admins/current', 'GET /api/admins/current'], $this->panel->calls());

        // Six minutes before its end (a tenth of its hour's life): signed in to again, never sent past it.
        Carbon::setTestNow(Carbon::createFromTimestamp($now + 3600 - 359));
        $this->panel->reset();
        $this->panel->raw(self::token($jwt), self::json(200, []));
        $this->client()->get('/api/admins/current');
        self::assertSame(['POST /api/admins/token', 'GET /api/admins/current'], $this->panel->calls());
    }

    public function testAKeptTokenThePanelRefusesIsDroppedAndRenewedOnce(): void
    {
        $this->panel->raw(self::token('old'), self::json(200, []));
        $this->client()->get('/api/admins/current');

        // The admin's password reset on the panel: the next request's client is refused the token, signs in, keeps the new one.
        $this->panel->reset();
        $this->panel->raw(self::json(401, ['detail' => 'Could not validate credentials']), self::token('new'), self::json(200, []));
        $this->client()->get('/api/admins/current');
        self::assertSame(['GET /api/admins/current', 'POST /api/admins/token', 'GET /api/admins/current'], $this->panel->calls());
        self::assertSame('Bearer new', $this->panel->request(2)->getHeaderLine('Authorization'));

        $this->panel->reset();
        $this->panel->raw(self::json(200, []));
        $this->client()->get('/api/admins/current');
        self::assertSame('Bearer new', $this->panel->request(0)->getHeaderLine('Authorization'), 'the renewed token kept');
    }

    public function testNothingIsKeptForAServerNotSavedAndNothingReusedOnceItsSignInChanges(): void
    {
        $this->panel->raw(self::token('jwt'), self::json(200, []));
        $this->client(server: null)->get('/api/admins/current');
        self::assertSame([], Files::in($this->directory), 'a server being tried before it is saved keeps it for the client\'s life');

        $this->panel->raw(self::token('jwt'), self::json(200, []));
        $this->client()->get('/api/admins/current');

        foreach (['another password' => fn(): MarzneshinClient => $this->client(password: 'An0ther-Pass'), 'another address' => fn(): MarzneshinClient => $this->client(base: 'https://mn2.test:8000'), 'another server' => fn(): MarzneshinClient => $this->client(server: 8)] as $case => $client) {
            $this->panel->reset();
            $this->panel->raw(self::token('jwt'), self::json(200, []));

            $client()->get('/api/admins/current');

            self::assertSame(['POST /api/admins/token', 'GET /api/admins/current'], $this->panel->calls(), $case);
        }
    }

    /** A server's connector is its panel: a token Marzban's connector kept for that server, address and admin is another panel's. */
    public function testATokenMarzbansConnectorKeptIsNotMarzneshins(): void
    {
        $way = [new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Password, username: 'admin', password: 'Adm1n-Pass-0123'), $this->tokens, self::SERVER];
        $this->panel->raw(self::token('marzban-jwt'), self::json(200, []), self::token('marzneshin-jwt'), self::json(200, []));

        (new MarzbanClient(...$way))->get('/api/system');
        (new MarzneshinClient(...$way))->get('/api/admins/current');

        self::assertSame(['POST /api/admin/token', 'GET /api/system', 'POST /api/admins/token', 'GET /api/admins/current'], $this->panel->calls());
        self::assertSame('Bearer marzneshin-jwt', $this->panel->request(3)->getHeaderLine('Authorization'));
        self::assertCount(2, Files::in($this->directory), 'each kept under its own name');
    }

    private function client(string $password = 'Adm1n-Pass-0123', string $base = self::BASE, ?int $server = self::SERVER): MarzneshinClient
    {
        return new MarzneshinClient(
            new PanelHttp($this->panel->client(), new NullLogger()),
            new PanelConnection($base),
            new PanelCredentials(AuthMode::Password, username: 'admin', password: $password),
            $this->tokens,
            $server,
        );
    }

    private static function token(string $jwt): Response
    {
        return self::json(200, ['access_token' => $jwt, 'is_sudo' => true, 'token_type' => 'bearer']);
    }

    /** @param array<string, mixed> $claims */
    private static function jwt(array $claims): string
    {
        $part = static fn(array $json): string => rtrim(strtr(base64_encode((string) json_encode($json)), '+/', '-_'), '=');

        return $part(['alg' => 'HS256', 'typ' => 'JWT']) . '.' . $part($claims) . '.c2lnbmF0dXJl';
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

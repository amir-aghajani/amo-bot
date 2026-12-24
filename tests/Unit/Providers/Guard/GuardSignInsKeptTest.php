<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Guard;

use App\Core\Security\Encrypter;
use App\Core\Support\Files;
use App\Modules\Providers\Drivers\Guard\GuardClient;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelTokens;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\TestCase;

/**
 * What an admin's sign-in on a Guard panel gives — its API key, or its token as the bearer — kept across requests in the
 * panels' token store (PanelTokens), encrypted: every PHP request does not sign in again. A key for a day, a token
 * until shortly before the end its JWT names; one the panel refuses dropped and renewed once; nothing kept for a server
 * not saved yet, and nothing reused once the password, the address or the server changes.
 */
final class GuardSignInsKeptTest extends TestCase
{
    private const BASE = 'https://guard.example';
    private const SERVER = 7;
    private const ADMIN_KEY = 'b7a1d2e4f6a8c0b3d5e3f9a1c7e2b8d6';
    private const NEW_KEY = 'a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1';

    private FakePanel $panel;

    private string $directory;

    private PanelTokens $tokens;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-06 10:00:00');
        $this->panel = new FakePanel();
        $this->directory = $this->scratchDir() . '/panel-tokens';
        $this->tokens = new PanelTokens($this->service(Encrypter::class), $this->directory);
    }

    public function testAClientOfAnotherRequestSendsTheKeptKeyWithoutSigningIn(): void
    {
        $this->panel->raw(self::signedIn(self::ADMIN_KEY), self::json(200, ['username' => 'admin']), self::json(200, ['username' => 'admin']));

        $this->client()->get(GuardClient::CURRENT);
        $this->client()->get(GuardClient::CURRENT);

        self::assertSame(['POST /api/admins/token', 'GET /api/admins/current', 'GET /api/admins/current'], $this->panel->calls(), 'the next request: a client of its own, no sign-in');
        self::assertSame(self::ADMIN_KEY, $this->panel->request(2)->getHeaderLine('X-API-Key'));
        $kept = Files::in($this->directory);
        self::assertCount(1, $kept);
        self::assertStringNotContainsString(self::ADMIN_KEY, (string) file_get_contents($kept[0]), 'kept encrypted');

        // A day on, the key is not sent from the store any more: one sign-in again.
        Carbon::setTestNow('2026-12-07 10:00:00');
        $this->panel->reset();
        $this->panel->raw(self::signedIn(self::ADMIN_KEY), self::json(200, ['username' => 'admin']));
        $this->client()->get(GuardClient::CURRENT);
        self::assertSame(['POST /api/admins/token', 'GET /api/admins/current'], $this->panel->calls());
    }

    public function testAKeptKeyThePanelRefusesIsDroppedAndRenewedOnce(): void
    {
        $refused = static fn(): Response => new Response(401, ['Content-Type' => 'text/plain'], 'Invalid or expired credentials');
        $this->panel->raw(self::signedIn(self::ADMIN_KEY), self::json(200, ['username' => 'admin']));
        $this->client()->get(GuardClient::CURRENT);

        // The key revoked in the admin's profile: the next request's client is refused it, signs in, and keeps the new one.
        $this->panel->reset();
        $this->panel->raw($refused(), self::signedIn(self::NEW_KEY), self::json(200, ['username' => 'admin']));
        $this->client()->get(GuardClient::CURRENT);
        self::assertSame(['GET /api/admins/current', 'POST /api/admins/token', 'GET /api/admins/current'], $this->panel->calls());
        self::assertSame(self::NEW_KEY, $this->panel->request(2)->getHeaderLine('X-API-Key'));

        $this->panel->reset();
        $this->panel->raw(self::json(200, ['username' => 'admin']));
        $this->client()->get(GuardClient::CURRENT);
        self::assertSame(self::NEW_KEY, $this->panel->request(0)->getHeaderLine('X-API-Key'), 'the renewed key kept');
    }

    /** Signing in again is logged: by the panel and its host alone. */
    public function testTheLogSaysASignInWasMadeAgainAndNoneOfWhatItHolds(): void
    {
        $refused = static fn(): Response => new Response(401, ['Content-Type' => 'text/plain'], 'Invalid or expired credentials');
        $this->panel->raw(self::signedIn(self::ADMIN_KEY), $refused());
        $log = new TestHandler();
        $client = $this->client(logger: new Logger('panels', [$log]));
        try {
            $client->get(GuardClient::CURRENT);
            self::fail('a fresh key refused is the end of it');
        } catch (AuthenticationException $e) {
            self::assertStringNotContainsString(self::ADMIN_KEY, $e->getMessage() . $e->panelMessage);
        }
        $this->panel->raw(self::signedIn(self::ADMIN_KEY), self::json(200, ['username' => 'admin']), $refused(), self::signedIn(self::NEW_KEY), self::json(200, ['username' => 'admin']));
        $client->get(GuardClient::CURRENT);
        $client->get(GuardClient::CURRENT);

        self::assertCount(1, $log->getRecords());
        $said = (string) json_encode($log->getRecords()[0]->toArray());
        self::assertStringContainsString('guard.example', $said);
        foreach ([self::ADMIN_KEY, self::NEW_KEY, 'Adm1n-Pass-0123', 'eyJ'] as $secret) {
            self::assertStringNotContainsString($secret, $said);
        }
    }

    /** A bearer is kept as its header line, whole: the store still reads the end its JWT names. */
    public function testABearerIsKeptUntilShortlyBeforeTheEndItsTokenNames(): void
    {
        $now = Carbon::now()->getTimestamp();
        $jwt = self::jwt(['sub' => 'admin', 'iat' => $now, 'exp' => $now + 3600]);
        $this->panel->raw(self::signedIn('', $jwt), self::json(200, ['username' => 'admin']), self::json(200, ['username' => 'admin']));

        $this->client()->get(GuardClient::CURRENT);
        $this->client()->get(GuardClient::CURRENT);
        self::assertSame(['POST /api/admins/token', 'GET /api/admins/current', 'GET /api/admins/current'], $this->panel->calls());
        self::assertSame('Bearer ' . $jwt, $this->panel->request(2)->getHeaderLine('Authorization'));
        self::assertSame('', $this->panel->request(2)->getHeaderLine('X-API-Key'));

        // Six minutes before its end (a tenth of its hour's life): signed in to again, never sent past it.
        Carbon::setTestNow(Carbon::createFromTimestamp($now + 3600 - 359));
        $this->panel->reset();
        $this->panel->raw(self::signedIn('', $jwt), self::json(200, ['username' => 'admin']));
        $this->client()->get(GuardClient::CURRENT);
        self::assertSame(['POST /api/admins/token', 'GET /api/admins/current'], $this->panel->calls());
    }

    public function testNothingIsKeptForAServerNotSavedAndNothingReusedOnceItsSignInChanges(): void
    {
        $this->panel->raw(self::signedIn(self::ADMIN_KEY), self::json(200, ['username' => 'admin']));
        $this->client(server: null)->get(GuardClient::CURRENT);
        self::assertSame([], Files::in($this->directory), 'a server being tried before it is saved keeps it for the client\'s life');

        $this->panel->raw(self::signedIn(self::ADMIN_KEY), self::json(200, ['username' => 'admin']));
        $this->client()->get(GuardClient::CURRENT);
        foreach (['another password' => fn(): GuardClient => $this->client(password: 'An0ther-Pass'), 'another address' => fn(): GuardClient => $this->client(base: 'https://guard2.example'), 'another server' => fn(): GuardClient => $this->client(server: 8)] as $case => $client) {
            $this->panel->reset();
            $this->panel->raw(self::signedIn(self::ADMIN_KEY), self::json(200, ['username' => 'admin']));
            $client()->get(GuardClient::CURRENT);
            self::assertSame(['POST /api/admins/token', 'GET /api/admins/current'], $this->panel->calls(), $case);
        }
    }

    private function client(string $password = 'Adm1n-Pass-0123', string $base = self::BASE, ?int $server = self::SERVER, LoggerInterface $logger = new NullLogger()): GuardClient
    {
        return new GuardClient(
            new PanelHttp($this->panel->client(), $logger),
            new PanelConnection($base),
            new PanelCredentials(AuthMode::Password, username: 'admin', password: $password),
            $this->tokens,
            $server,
        );
    }

    /** POST /api/admins/token's answer: the admin's own key in it (empty for one without), beside its token. */
    private static function signedIn(string $key, string $token = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJhZG1pbiJ9.c2lnbmF0dXJl'): Response
    {
        return self::json(200, ['token' => $token, 'type' => 'bearer', 'admin' => ['id' => 1, 'username' => 'admin', 'role' => 'owner', 'api_key' => $key]]);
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

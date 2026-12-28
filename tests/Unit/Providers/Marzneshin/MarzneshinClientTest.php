<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Marzneshin;

use App\Modules\Providers\Drivers\Marzneshin\MarzneshinApiException;
use App\Modules\Providers\Drivers\Marzneshin\MarzneshinClient;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\Support\PlainPersian;

/**
 * The transport of the Marzneshin connector: an admin's username and password traded once for a bearer token; every kind
 * of answer as the typed failure it stands for; a user's configs read from the subscription route on the panel's own
 * address; and no secret — a token, the password, a customer's key — in what a failure says.
 */
final class MarzneshinClientTest extends TestCase
{
    use CatchesPanelFailures;
    use PlainPersian;

    private const BASE = 'https://mn.test:8000';

    private const KEY = '0f1e2d3c4b5a69788796a5b4c3d2e1f0';

    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
    }

    public function testAPasswordIsTradedForATokenThatTheClientKeeps(): void
    {
        $this->panel->raw(self::token('jwt-1'), self::json(200, ['a' => 1]), self::json(200, ['items' => [], 'total' => 0]));
        $client = $this->client();

        self::assertSame(['a' => 1], $client->get('/api/admins/current'));
        self::assertSame(['items' => [], 'total' => 0], $client->get('/api/users', ['page' => 2, 'size' => 100]));

        self::assertSame(['POST /api/admins/token', 'GET /api/admins/current', 'GET /api/users'], $this->panel->calls());
        $login = $this->panel->request(0);
        self::assertStringStartsWith('application/x-www-form-urlencoded', $login->getHeaderLine('Content-Type'), 'an OAuth2 password form: Guard, at the same path, is sent JSON');
        self::assertSame(['grant_type' => 'password', 'username' => 'admin', 'password' => 'S3cret pass'], $this->panel->params(0));
        self::assertSame('', $login->getHeaderLine('Authorization'));
        self::assertSame(['Bearer jwt-1', 'Bearer jwt-1'], [$this->panel->request(1)->getHeaderLine('Authorization'), $this->panel->request(2)->getHeaderLine('Authorization')]);
        self::assertSame('application/json', $this->panel->request(1)->getHeaderLine('Accept'));
        self::assertSame('page=2&size=100', $this->panel->request(2)->getUri()->getQuery());
    }

    public function testAnExpiredTokenIsRenewedOnce(): void
    {
        $refused = self::json(401, ['detail' => 'Could not validate credentials']);
        $this->panel->raw(self::token('old'), self::json(200, []), $refused, self::token('new'), self::json(200, ['fresh' => true]));
        $client = $this->client();
        $client->get('/api/admins/current');

        self::assertSame(['fresh' => true], $client->get('/api/admins/current'));
        self::assertSame('Bearer new', $this->panel->request(4)->getHeaderLine('Authorization'));
    }

    /** An admin switched off on the panel still gets a token, which every call refuses: said as such, not as a wrong password. */
    public function testATokenRefusedRightAfterTheSignInIsAnAdminSwitchedOff(): void
    {
        $this->panel->raw(self::token('jwt'), self::json(401, ['detail' => 'Could not validate credentials']));

        $failure = self::failure(fn() => $this->client()->put('/api/users/amir_1', []));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Session, $failure->failure);
        self::assertStringContainsString('غیرفعال', $failure->hint);
        self::assertTrue($failure->unavailable());
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertCount(2, $this->panel->calls(), 'no loop');
    }

    public function testARefusedSignInSaysWhyInThePanelsWords(): void
    {
        $this->panel->raw(self::json(401, ['detail' => 'Incorrect username or password']));

        $failure = self::failure(fn() => $this->client()->get('/api/users'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame([AuthenticationFailure::Login, 'Incorrect username or password', ''], [$failure->failure, $failure->panelMessage, $failure->hint]);
        self::assertSame(['POST /api/admins/token'], $this->panel->calls());
    }

    public function testCredentialsThatAreNotThereAreSaidSoBeforeAnyCall(): void
    {
        $token = new MarzneshinClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Token, token: 'tok'));
        foreach (['no password' => $this->client(password: ''), 'a token, which is no way into Marzneshin' => $token] as $case => $client) {
            $failure = self::failure(static fn() => $client->get('/api/users'), $case);

            self::assertInstanceOf(AuthenticationException::class, $failure, $case);
            self::assertSame(AuthenticationFailure::Missing, $failure->failure, $case);
        }
        self::assertSame([], $this->panel->calls());
    }

    /** A sign-in answered with neither a token nor the panel's own refusal is no wrong password, and is never quoted. */
    public function testASignInAnsweredWithNeitherATokenNorARefusalIsNotAWrongPassword(): void
    {
        foreach ([
            'a token of another shape' => [self::json(200, ['token' => 'eyJ-a-credential']), UnexpectedResponseException::class, MarzneshinClient::HINT_NOT_API],
            'an empty token' => [self::json(200, ['access_token' => '']), UnexpectedResponseException::class, MarzneshinClient::HINT_NOT_API],
            'cut short' => [new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"eyJhbGciOiJIUzI1NiJ9.c2Vj'), UnexpectedResponseException::class, null],
            'a 401 that says nothing' => [new Response(401), UnexpectedResponseException::class, ''],
            'no such route: a Marzban panel' => [self::json(404, ['detail' => 'Not Found']), UnexpectedResponseException::class, null],
            'the form refused' => [self::json(422, ['detail' => ['username' => 'Field required']]), MarzneshinApiException::class, ''],
        ] as $case => [$answer, $class, $hint]) {
            $this->panel = new FakePanel();
            $this->panel->raw($answer);

            $failure = self::failure(fn() => $this->client()->post('/api/users', []), $case);

            self::assertInstanceOf($class, $failure, "{$case}: no AuthenticationException — the password was not refused");
            self::assertFalse($failure->mayHaveBeenDone(), "{$case}: the sign-in is not the write");
            self::assertStringNotContainsString('eyJ', $failure->getMessage(), $case);
            self::assertStringNotContainsString('S3cret', $failure->getMessage(), $case);
            self::assertSame(['POST /api/admins/token'], $this->panel->calls(), "{$case}: asked once");
            if ($hint !== null) {
                self::assertSame($hint, $failure->hint, $case);
            }
        }
    }

    public function testOnlyTheUserNotFoundAnswerMeansNoSuchUser(): void
    {
        $this->panel->raw(self::token('jwt'), self::json(404, ['detail' => 'User not found']), self::json(404, ['detail' => 'Not Found']), self::json(404, ['detail' => 'Service not found']));
        $client = $this->client();

        self::assertInstanceOf(NotFoundException::class, self::failure(static fn() => $client->get('/api/users/amir_1')));

        $route = self::failure(static fn() => $client->get('/api/users/amir_1'));
        self::assertInstanceOf(UnexpectedResponseException::class, $route, 'a route the panel does not have: a wrong address, a Marzban panel');
        self::assertSame(404, $route->httpStatus);
        self::assertStringContainsString('/dashboard', $route->hint);
        self::assertStringContainsString('Marzban', $route->hint);
        self::assertStringContainsString(MarzneshinClient::FLOOR, $route->hint);

        $other = self::failure(static fn() => $client->get('/api/services/9'));
        self::assertInstanceOf(MarzneshinApiException::class, $other);
        self::assertSame('Service not found', $other->panelMessage);
    }

    /**
     * A non-sudo admin is told "You're not allowed" of a user that is gone and of another admin's alike: hidden, never
     * gone. To a change it may be the admin's missing permission too, and anywhere else, or in other words, it is
     * neither.
     */
    public function testYoureNotAllowedHidesAUserOnlyToAReadOfIt(): void
    {
        $refusal = self::json(403, ['detail' => "You're not allowed"]);
        $this->panel->raw(self::token('jwt'), $refusal, $refusal, $refusal, $refusal, $refusal, self::json(403, ['detail' => 'Blocked by the firewall']), self::json(400, ['detail' => "You're not allowed"]));
        $client = $this->client();

        $read = self::failure(static fn() => $client->get('/api/users/zed_9'));
        self::assertInstanceOf(MarzneshinApiException::class, $read, 'no NotFoundException: a live service would be marked deleted');
        self::assertTrue($read->hidesAnothersClient());
        self::assertFalse($read->unavailable(), 'the panel is fine');
        self::assertStringContainsString('حذف شده', $read->hint);
        self::assertStringContainsString('sudo', $read->hint);

        foreach ([static fn() => $client->put('/api/users/zed_9', []), static fn() => $client->post('/api/users/zed_9/disable'), static fn() => $client->delete('/api/users/zed_9')] as $call) {
            $change = self::failure($call);
            self::assertInstanceOf(MarzneshinApiException::class, $change);
            self::assertFalse($change->hidesAnothersClient());
            self::assertStringContainsString('modify_users_access', $change->hint);
        }

        foreach (['another route' => '/api/services', 'other words' => '/api/users/zed_9', 'another status' => '/api/users/zed_9'] as $case => $path) {
            $other = self::failure(static fn() => $client->get($path));
            self::assertInstanceOf(MarzneshinApiException::class, $other, $case);
            self::assertSame([false, ''], [$other->hidesAnothersClient(), $other->hint], $case);
        }
    }

    /** What a refusal is, is read before its words are masked: a password may be one of them. */
    public function testARefusalIsReadBeforeThePanelsSecretsAreMaskedInIt(): void
    {
        $connection = new PanelConnection(self::BASE, secrets: ['allowed', 'enabled']);
        $client = new MarzneshinClient(new PanelHttp($this->panel->client(), new NullLogger()), $connection, new PanelCredentials(AuthMode::Password, username: 'admin', password: 'allowed'));
        $this->panel->raw(self::token('jwt'), self::json(403, ['detail' => "You're not allowed"]), self::json(409, ['detail' => 'User is not enabled']));

        $hidden = self::failure(static fn() => $client->get('/api/users/zed_9'));
        $so = self::failure(static fn() => $client->post('/api/users/zed_9/disable'));

        self::assertInstanceOf(MarzneshinApiException::class, $hidden);
        self::assertInstanceOf(MarzneshinApiException::class, $so);
        self::assertSame([true, true], [$hidden->hidesAnothersClient(), $so->alreadySo()]);
        self::assertStringNotContainsString('allowed', $hidden->panelMessage);
        self::assertStringNotContainsString('enabled', $so->getMessage());
    }

    public function testARefusedFieldIsSaidWithItsName(): void
    {
        $this->panel->raw(self::token('jwt'), self::json(422, ['detail' => ['username' => 'String should match pattern']]));

        $failure = self::failure(fn() => $this->client()->post('/api/users', ['username' => 'a']));

        self::assertInstanceOf(MarzneshinApiException::class, $failure);
        self::assertSame([422, 'username: String should match pattern', false], [$failure->httpStatus, $failure->panelMessage, $failure->mayHaveBeenDone()]);
        self::assertSame('Marzneshin POST /api/users failed: username: String should match pattern', $failure->getMessage());
    }

    public function testAnswersThatAreNotTheApiAreUnexpected(): void
    {
        $this->panel->raw(
            self::token('jwt'),
            new Response(307, ['Location' => 'https://mn.test:8000/']),
            new Response(200, ['Content-Type' => 'text/html'], '<html><body><h1>Marzneshin</h1></body></html>'),
        );
        $client = $this->client();

        $moved = self::failure(static fn() => $client->get('/api/users'));
        self::assertInstanceOf(UnexpectedResponseException::class, $moved);
        self::assertTrue($moved->isRedirect());
        self::assertStringContainsString('https', $moved->hint);

        $page = self::failure(static fn() => $client->get('/api/users'));
        self::assertInstanceOf(UnexpectedResponseException::class, $page);
        self::assertSame(['Marzneshin', MarzneshinClient::HINT_NOT_API], [$page->excerpt, $page->hint]);
    }

    /** The panel's plain-text 500 is about the one thing asked while it answers who is signed in. */
    public function testACrashOfAPanelThatAnswersOtherwiseIsAboutTheOneThingAsked(): void
    {
        foreach (['GET' => false, 'POST' => true] as $method => $done) {
            $this->panel->reset();
            $this->panel->raw(self::token('jwt'), self::crash(), self::json(200, ['username' => 'admin', 'is_sudo' => true]));
            $client = $this->client();

            $crash = self::failure(static fn() => $method === 'GET' ? $client->get('/api/users/amir-1') : $client->post('/api/users/amir-1/reset'));

            self::assertInstanceOf(MarzneshinApiException::class, $crash, $method);
            self::assertSame([500, true, false, $done], [$crash->httpStatus, $crash->isCrash(), $crash->unavailable(), $crash->mayHaveBeenDone()], $method);
            self::assertStringContainsString('Marzban', $crash->hint, 'a name brought from there is the likeliest cause');
            self::assertSame('GET /api/admins/current', $this->panel->calls()[2] ?? null, $method);
        }
    }

    /** One that cannot say who is signed in either is out of reach: its database may be gone. */
    public function testAPanelThatCrashesAtEverythingIsOutOfReach(): void
    {
        $timeout = PanelFailures::curl(PanelFailures::TIMEOUT);
        foreach (['crashes again' => self::crash(), 'a proxy\'s page' => new Response(502, ['Content-Type' => 'text/html'], '<h1>Bad Gateway</h1>'), 'no answer' => $timeout] as $case => $next) {
            $this->panel->raw(self::token('jwt'), self::crash());
            PanelFailures::queue($this->panel, $next);

            $down = self::failure(fn() => $this->client()->post('/api/users', []), $case);

            self::assertInstanceOf(UnexpectedResponseException::class, $down, $case);
            self::assertSame([500, true, true], [$down->httpStatus, $down->unavailable(), $down->mayHaveBeenDone()], $case);
            self::assertStringNotContainsString('Marzban', $down->hint, 'no word on a user');
        }
    }

    /** A crash at the sign-in or at who is signed in, and a proxy's own 500, are no word on one user: nothing more is asked. */
    public function testACrashThatIsAboutNoUserIsThePanelsOwn(): void
    {
        $page = new Response(500, ['Content-Type' => 'text/html'], '<html><body><h1>500 Internal Server Error</h1></body></html>');
        foreach (['the sign-in' => [[self::crash()], '/api/users'], 'the admin' => [[self::token('jwt'), self::crash()], '/api/admins/current'], 'a proxy\'s page' => [[self::token('jwt'), $page], '/api/users/amir_1']] as $case => [$answers, $path]) {
            $this->panel->reset();
            $this->panel->raw(...$answers);

            $down = self::failure(fn() => $this->client()->get($path), $case);

            self::assertInstanceOf(UnexpectedResponseException::class, $down, $case);
            self::assertTrue($down->unavailable(), $case);
            self::assertCount(count($answers), $this->panel->calls(), $case);
        }
    }

    /** The panel's own answer cut short is no page to quote: it carries users' keys. To a write, with a success, it may be done. */
    public function testJsonCutShortQuotesNoneOfItAndLeavesAWriteMaybeDone(): void
    {
        foreach (['GET' => false, 'POST' => true, 'PUT' => true, 'DELETE' => true] as $method => $done) {
            $this->panel->raw(self::token('jwt'), new Response(200, ['Content-Type' => 'application/json'], '{"username":"amir_1","key":"' . self::KEY));
            $client = $this->client();
            $failure = self::failure(static fn() => match ($method) {
                'GET' => $client->get('/api/users/amir_1'),
                'POST' => $client->post('/api/users', []),
                'PUT' => $client->put('/api/users/amir_1', []),
                'DELETE' => $client->delete('/api/users/amir_1'),
            });

            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $method);
            self::assertStringNotContainsString(self::KEY, $failure->getMessage() . $failure->excerpt, $method);
            self::assertSame($done, $failure->mayHaveBeenDone(), $method);
        }
    }

    public function testNothingAnsweringIsAConnectionFailure(): void
    {
        $this->panel->refuse(PanelFailures::curl('cURL error 7: Failed to connect to mn.test port 8000: Connection refused'));

        $failure = self::failure(fn() => $this->client()->get('/api/users'));

        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame(ConnectionFailure::Refused, $failure->failure);
    }

    public function testTheServersTimeoutAndTlsChoiceTuneEveryRequestAndRedirectsAreNotFollowed(): void
    {
        $this->panel->raw(self::token('jwt'), self::json(200, new \stdClass()), new Response(200, ['Content-Type' => 'text/plain'], ''));
        $client = new MarzneshinClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE, verifyTls: false, timeout: 7), new PanelCredentials(AuthMode::Password, username: 'admin', password: 'pw'));

        $client->delete('/api/users/amir_1');
        $client->configs('amir_1', self::KEY);

        foreach ([0, 1, 2] as $call) {
            $options = $this->panel->options($call);
            self::assertSame([false, 7.0, false, false], [$options['verify'], $options['timeout'], $options['allow_redirects'], $options['http_errors']]);
        }
    }

    /** A user's configs, from the route that names a format, on the panel's own address, without the admin's token. */
    public function testConfigsAreReadOnThePanelsAddressWithoutTheAdminsToken(): void
    {
        $links = "vless://b1c0e3f4-0000-4000-8000-000000000000@de.example:443?security=reality#DE 1\ntrojan://pw@nl.example:443#NL";
        $this->panel->raw(new Response(200, ['Content-Type' => 'text/plain; charset=utf-8'], base64_encode($links)));
        $client = new MarzneshinClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE . '/mn', subscriptionUrl: 'https://sub.example.com/sub'), new PanelCredentials(AuthMode::Password, username: 'admin', password: 'pw'));

        self::assertSame(['vless://b1c0e3f4-0000-4000-8000-000000000000@de.example:443?security=reality#DE%201', 'trojan://pw@nl.example:443#NL'], $client->configs('amir_1', self::KEY));

        self::assertCount(1, $this->panel->calls(), 'no sign-in for it');
        self::assertSame(self::BASE . '/mn/sub/amir_1/' . self::KEY . '/v2ray', (string) $this->panel->request(0)->getUri(), 'never the address customers get');
        self::assertFalse($this->panel->request(0)->hasHeader('Authorization'));
    }

    public function testAUserWithoutConfigsAndAPlaceholderAreAnEmptyList(): void
    {
        $placeholder = 'vmess://' . base64_encode((string) json_encode(['v' => '2', 'ps' => 'disabled', 'add' => '127.0.0.1', 'port' => 80, 'id' => '']));
        foreach (['nothing' => '', 'the panel\'s placeholder' => base64_encode($placeholder)] as $case => $body) {
            $this->panel->raw(new Response(200, ['Content-Type' => 'text/plain'], $body));

            self::assertSame([], $this->client()->configs('amir_1', self::KEY), $case);
        }
    }

    /**
     * An address that does not serve the subscription route — a proxy that lets the API alone through — is no user
     * without configs, and no panel out of reach either: the server goes on selling. Neither the customer's key nor
     * their configs are quoted.
     */
    public function testAnAddressThatServesNoConfigsIsARefusalThatLeavesTheServerInUse(): void
    {
        foreach ([
            'no such route' => self::json(404, ['detail' => 'Not Found']),
            'a proxy\'s page' => new Response(403, ['Content-Type' => 'text/html'], '<h1>Forbidden /sub/amir_1/' . self::KEY . '</h1>'),
            'a redirect' => new Response(302, ['Location' => 'https://mn.test/sub/amir_1/' . self::KEY]),
            'another site\'s page' => new Response(200, ['Content-Type' => 'text/html'], '<html><body><h1>Welcome</h1></body></html>'),
            'links that are not in base64' => new Response(200, ['Content-Type' => 'text/plain'], 'trojan://Tr0jan-Pass@de.example:443'),
            'a crash' => self::crash(),
        ] as $case => $answer) {
            $this->panel->raw($answer);

            $failure = self::failure(fn() => $this->client()->configs('amir_1', self::KEY), $case);

            self::assertInstanceOf(MarzneshinApiException::class, $failure, $case);
            self::assertSame([$answer->getStatusCode(), false, false, false], [$failure->httpStatus, $failure->unavailable(), $failure->hidesAnothersClient(), $failure->mayHaveBeenDone()], $case);
            self::assertStringContainsString('/sub', $failure->hint, $case);
            self::assertStringNotContainsString(self::KEY, $failure->getMessage() . $failure->panelMessage, $case);
            self::assertStringNotContainsString('Tr0jan', $failure->getMessage() . $failure->panelMessage, $case);
        }
    }

    public function testThePanelsDescriptionIsAskedForWithoutTheAdminsToken(): void
    {
        $this->panel->raw(self::json(200, ['openapi' => '3.1.0']), self::json(404, ['detail' => 'Not Found']), new Response(200, ['Content-Type' => 'text/html'], '<html></html>'));
        $client = $this->client();

        self::assertSame([['openapi' => '3.1.0'], null, null], [$client->description(), $client->description(), $client->description()]);
        self::assertSame(['GET /openapi.json', 'GET /openapi.json', 'GET /openapi.json'], $this->panel->calls());
    }

    public function testAPanelTooOldOrOfNoKnownAgeLeavesTheServerOutOfUse(): void
    {
        foreach ([MarzneshinApiException::tooOld(MarzneshinClient::FLOOR), MarzneshinApiException::unknownVersion(MarzneshinClient::FLOOR)] as $failure) {
            self::assertTrue($failure->unavailable());
            self::assertStringContainsString(MarzneshinClient::FLOOR, $failure->hint);
        }
    }

    /**
     * No tanwin, harakat, Arabic letters nor a hamza over a he in anything the connector says of a refusal, and every
     * Latin word set apart by an isolate that is closed.
     */
    public function testEveryHintIsPlainPersian(): void
    {
        $hints = ['tooOld' => MarzneshinApiException::tooOld('0.6.0')->hint, 'unknownVersion' => MarzneshinApiException::unknownVersion('0.6.0')->hint];
        foreach ([MarzneshinApiException::class, MarzneshinClient::class] as $class) {
            foreach ((new \ReflectionClass($class))->getReflectionConstants() as $constant) {
                if (str_starts_with($constant->getName(), 'HINT_')) {
                    $hints[$class . '::' . $constant->getName()] = $constant->getValue();
                }
            }
        }
        self::assertGreaterThanOrEqual(14, count($hints), 'each class\'s hints, private ones too');

        foreach ($hints as $name => $hint) {
            self::assertIsString($hint, $name);
            self::assertNotSame('', $hint, $name);
            self::assertPlainPersian($hint, $name);
            self::assertLatinSetApart($hint, $name);
        }
    }

    private function client(string $password = 'S3cret pass'): MarzneshinClient
    {
        return new MarzneshinClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Password, username: 'admin', password: $password));
    }

    /** The panel's own crash, as the framework words it. */
    private static function crash(): Response
    {
        return new Response(500, ['Content-Type' => 'text/plain; charset=utf-8'], 'Internal Server Error');
    }

    private static function token(string $jwt): Response
    {
        return self::json(200, ['access_token' => $jwt, 'is_sudo' => true, 'token_type' => 'bearer']);
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\NxPanel;

use App\Modules\Providers\Drivers\NxPanel\NxPanelApiException;
use App\Modules\Providers\Drivers\NxPanel\NxPanelClient;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;

/**
 * The NX-Panel transport: the API token as the bearer of every call under /api/v1 at the panel's secret path, and every
 * way the panel, or something in front of it, can answer, as a typed failure — a scope it lacks, a user it does not
 * have, a name taken in either version's words, a key still at work, its licence cap and its rate limit among them —,
 * none of them quoting the token or a secret the call carried.
 */
final class NxPanelClientTest extends TestCase
{
    private const BASE = 'https://nx.test:28431/k3Yp9';
    private const TOKEN = 'nxt_4f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a8c0b3d5e';

    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
    }

    public function testTheTokenIsTheBearerOfEveryCallUnderTheSecretPathsApi(): void
    {
        $this->panel->raw(self::json(200, ['items' => [], 'total' => 0, 'limit' => 1000, 'offset' => 0]), self::json(200, ['id' => 7, 'name' => 'amir_1']), self::json(200, ['id' => 7]));
        $client = $this->client();

        self::assertSame(['items' => [], 'total' => 0, 'limit' => 1000, 'offset' => 0], $client->get('/users', ['q' => 'amir_1', 'limit' => 1000]));
        $client->patch('/users/7', ['enable' => false]);
        $client->post('/users', ['name' => 'amir_1'], ['Idempotency-Key' => 'k-1']);

        self::assertSame(['GET /k3Yp9/api/v1/users', 'PATCH /k3Yp9/api/v1/users/7', 'POST /k3Yp9/api/v1/users'], $this->panel->calls());
        $request = $this->panel->request(0);
        self::assertSame('q=amir_1&limit=1000', $request->getUri()->getQuery());
        self::assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        self::assertSame(['enable' => false], $this->panel->params(1));
        self::assertSame('Bearer ' . self::TOKEN, $this->panel->request(1)->getHeaderLine('Authorization'));
        self::assertSame('k-1', $this->panel->request(2)->getHeaderLine('Idempotency-Key'));
        self::assertSame('', $this->panel->request(1)->getHeaderLine('Idempotency-Key'), 'only where the call asks for one');
    }

    public function testASuccessWithoutAnObjectIsAnEmptyOne(): void
    {
        $this->panel->raw(new Response(200, [], ''), self::json(200, true));
        $client = $this->client();

        $client->delete('/users/7');
        self::assertSame([], $client->get('/users/7'));
        self::assertCount(2, $this->panel->calls());
    }

    public function testATokenThatIsNotThereIsSaidSoBeforeAnyCall(): void
    {
        $client = new NxPanelClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Password, username: 'admin', password: 'pw'));

        $failure = self::failure(fn() => $client->get('/me'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        self::assertSame([], $this->panel->calls());
    }

    public function testARefusedTokenKeepsThePanelsWordsAndSaysWhereToMakeAnother(): void
    {
        $this->panel->raw(self::json(401, ['error' => 'invalid or expired token']));

        $failure = self::failure(fn() => $this->client()->get('/me'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Token, $failure->failure);
        self::assertSame('invalid or expired token', $failure->panelMessage);
        self::assertStringContainsString('Access ← API tokens', $failure->hint);
        self::assertStringNotContainsString(self::TOKEN, $failure->getMessage());
        self::assertTrue($failure->unavailable());
    }

    public function testATokenWithoutAScopeIsTheScopesRefusalWithWhatToMake(): void
    {
        $this->panel->raw(self::json(403, ['error' => 'token scope does not cover this route (needs templates:read)']));

        $failure = self::failure(fn() => $this->client()->get('/templates'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Scope, $failure->failure);
        self::assertSame('token scope does not cover this route (needs templates:read)', $failure->panelMessage);
        self::assertStringContainsString('users:write', $failure->hint);
        self::assertStringContainsString('templates:read', $failure->hint);
    }

    public function testAnyOther403IsThePanelsRefusalOfTheCallAloneAndNoNameTaken(): void
    {
        $this->panel->raw(self::json(403, ['error' => 'reseller has reached its user limit']));

        $failure = self::failure(fn() => $this->client()->post('/users', ['name' => 'amir_1']));

        self::assertInstanceOf(NxPanelApiException::class, $failure);
        self::assertSame([403, 'reseller has reached its user limit'], [$failure->httpStatus, $failure->panelMessage]);
        self::assertFalse($failure->unavailable());
        self::assertFalse($failure->hidesAnothersClient(), 'NX-Panel hides another\'s user with a 404, never a 403');
        self::assertStringContainsString('نماینده', $failure->hint);
    }

    public function testOnlyAUsersOwnRouteSays404ForNoSuchUser(): void
    {
        $this->panel->raw(self::json(404, ['error' => 'user not found']));
        self::assertInstanceOf(NotFoundException::class, self::failure(fn() => $this->client()->get('/users/7')));
        $this->panel->raw(self::json(404, ['error' => 'user not found']));
        self::assertInstanceOf(NotFoundException::class, self::failure(fn() => $this->client()->get('/users/7/links')), 'its config links are its own route too');

        foreach (['/me', '/templates', '/users', '/users/7/app-configs'] as $path) {
            $this->panel->raw(self::json(404, ['error' => 'not found']));
            $failure = self::failure(fn() => $this->client()->get($path));
            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $path);
            self::assertSame(404, $failure->httpStatus);
            self::assertStringContainsString('0.1.0', $failure->hint);
            self::assertStringContainsString('مسیر مخفی', $failure->hint);
        }

        // Go's own 404 for a path nothing serves: a wrong address, or one without the panel's secret path.
        $this->panel->raw(new Response(404, ['Content-Type' => 'text/plain'], '404 page not found'));
        $failure = self::failure(fn() => $this->client()->get('/me'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame('404 page not found', $failure->excerpt);
        self::assertStringContainsString('مسیر مخفی', $failure->hint);
    }

    /** 0.2 and later say a name taken with a 409, 0.1 with its database's 400: both are the 409 the shop takes for one. */
    public function testANameTakenIsA409InEitherVersionsWords(): void
    {
        $taken = [
            '0.2' => self::json(409, ['error' => 'a user named "amir_1" already exists']),
            '0.1 on SQLite' => self::json(400, ['error' => 'UNIQUE constraint failed: users.name']),
            '0.1 on PostgreSQL' => self::json(400, ['error' => 'ERROR: duplicate key value violates unique constraint "users_name_key" (SQLSTATE 23505)']),
        ];
        foreach ($taken as $case => $answer) {
            $this->panel->raw($answer);
            $failure = self::failure(fn() => $this->client()->post('/users', ['name' => 'amir_1']));
            self::assertInstanceOf(NxPanelApiException::class, $failure, $case);
            self::assertSame(409, $failure->httpStatus, $case);
            self::assertFalse($failure->mayHaveBeenDone(), "{$case}: refused, nothing made");
        }

        $this->panel->raw(self::json(400, ['error' => 'volume must not be negative']));
        $failure = self::failure(fn() => $this->client()->post('/users', ['name' => 'amir_1']));
        self::assertInstanceOf(NxPanelApiException::class, $failure);
        self::assertSame(400, $failure->httpStatus);
        self::assertSame('NX-Panel POST /users failed: volume must not be negative', $failure->getMessage());
    }

    public function testAKeyWhoseFirstRequestIsStillAtWorkIsMaybeDoneNeverANameTaken(): void
    {
        $this->panel->raw(new Response(409, ['Content-Type' => 'application/json', 'Retry-After' => '1'], (string) json_encode(['error' => 'a request with this Idempotency-Key is in progress', 'inProgress' => true])));

        $failure = self::failure(fn() => $this->client()->post('/users', ['name' => 'amir_1'], ['Idempotency-Key' => 'k-1']));

        self::assertInstanceOf(NxPanelApiException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone(), 'the first request may be making the user: asked about, never made under the next name');
    }

    public function testTheLicenceCapSaysWhatToDo(): void
    {
        $this->panel->raw(self::json(402, ['error' => 'the licence allows 50 users']));

        $failure = self::failure(fn() => $this->client()->post('/users', ['name' => 'amir_1']));

        self::assertInstanceOf(NxPanelApiException::class, $failure);
        self::assertSame([402, 'the licence allows 50 users'], [$failure->httpStatus, $failure->panelMessage]);
        self::assertStringContainsString('لایسنس', $failure->hint);
        self::assertFalse($failure->unavailable(), 'a cap refuses new users, not the server');
    }

    public function testAServerErrorOnAWriteMayHaveBeenDone(): void
    {
        $this->panel->raw(self::json(500, ['error' => 'database is locked']));
        $failure = self::failure(fn() => $this->client()->post('/users', ['name' => 'amir_1']));
        self::assertInstanceOf(NxPanelApiException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone());

        foreach (['PATCH' => fn() => $this->client()->patch('/users/7', ['enable' => false]), 'DELETE' => fn() => $this->client()->delete('/users/7')] as $method => $write) {
            $this->panel->raw(self::json(500, ['error' => 'database is locked']));
            self::assertTrue(self::failure($write)->mayHaveBeenDone(), $method);
        }

        $this->panel->raw(self::json(500, ['error' => 'database is locked']));
        self::assertFalse(self::failure(fn() => $this->client()->get('/users/7'))->mayHaveBeenDone(), 'a read changes nothing');
    }

    public function testATokenPastItsCallsPerMinuteLeavesThePanelAloneAWhileAndSaysWhatToDo(): void
    {
        $this->panel->raw(new Response(429, ['Content-Type' => 'application/json', 'Retry-After' => '12', 'X-RateLimit-Limit' => '120'], '{"error":"rate limit exceeded"}'));

        $failure = self::failure(fn() => $this->client()->get('/users'));

        self::assertInstanceOf(NxPanelApiException::class, $failure);
        self::assertSame([429, 'rate limit exceeded'], [$failure->httpStatus, $failure->panelMessage]);
        self::assertTrue($failure->unavailable(), 'every call is refused until the minute is over');
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertStringContainsString('120', $failure->hint);

        $said = ProviderErrorPresenter::explain($failure);
        self::assertStringStartsWith("پنل درخواست را رد کرد. \u{2068}NX-Panel\u{2069} هر توکن", $said['message']);
        self::assertSame('سرور در دسترس نبود.', ProviderErrorPresenter::summary($failure));
    }

    /** A lookup's value and a rotation's new credentials are a customer's secrets: no failure quotes them. */
    public function testTheSecretsACallCarriesReachNoMessage(): void
    {
        $token = 'f00dfacecafe1234';
        $this->panel->raw(new Response(502, ['Content-Type' => 'text/html'], "<html><body>Bad gateway for /api/v1/users?q={$token}</body></html>"));
        $failure = self::failure(fn() => $this->client()->get('/users', ['q' => $token, 'limit' => 1000]));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertStringNotContainsString($token, $failure->excerpt);
        self::assertStringNotContainsString($token, $failure->getMessage());

        $this->panel->raw(new Response(302, ['Location' => "https://nx.test/login?next=/api/v1/users%3Fq%3D{$token}"]));
        $failure = self::failure(fn() => $this->client()->get('/users', ['q' => $token]));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertStringNotContainsString($token, $failure->location);

        $password = '9b1f0c3e5a7d2468ace0bdf13579bdf0';
        $this->panel->raw(self::json(400, ['error' => "config.password \"{$password}\" is not allowed"]));
        $failure = self::failure(fn() => $this->client()->patch('/users/7', ['config' => ['password' => $password]], [$password]));
        self::assertInstanceOf(NxPanelApiException::class, $failure);
        self::assertStringNotContainsString($password, $failure->panelMessage);
        self::assertStringNotContainsString($password, $failure->getMessage());
        self::assertStringNotContainsString($token, $failure->getMessage());
    }

    /** The panel's own answer cut short is no page to quote: it carries a user's credentials. */
    public function testJsonCutShortIsQuotedInNoMessage(): void
    {
        $this->panel->raw(new Response(200, ['Content-Type' => 'application/json'], '{"id":7,"name":"amir_1","config":{"uuid":"b1c0e3f4-1234-4abc-8def-0123456789ab","password":"Tr0jan-Pass-0123'));

        $failure = self::failure(fn() => $this->client()->get('/users/7'));

        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame('', $failure->excerpt);
        self::assertStringNotContainsString('Tr0jan', $failure->getMessage());
        self::assertStringNotContainsString('b1c0e3f4', $failure->getMessage());
        self::assertFalse($failure->mayHaveBeenDone(), 'a read changes nothing');
    }

    /** A write answered with a success that cannot be read — the panel's own answer cut short — may have been done. */
    public function testAWriteAnsweredWithASuccessThatCannotBeReadMayHaveBeenDone(): void
    {
        $writes = [
            'POST' => fn() => $this->client()->post('/users', ['name' => 'amir_1']),
            'PATCH' => fn() => $this->client()->patch('/users/7', ['enable' => false]),
            'DELETE' => fn() => $this->client()->delete('/users/7'),
        ];
        foreach ($writes as $method => $write) {
            $this->panel->raw(new Response(200, ['Content-Type' => 'application/json'], '{"id":7,"name":"amir_1","config":{"uuid":"b1c0e3f4'));
            $failure = self::failure($write);
            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $method);
            self::assertTrue($failure->mayHaveBeenDone(), "{$method}: never taken for one not made, and made again");
        }

        $this->panel->raw(new Response(201, ['Content-Type' => 'text/html'], '<html><body>Created</body></html>'));
        self::assertTrue(self::failure(fn() => $this->client()->post('/users', ['name' => 'amir_1']))->mayHaveBeenDone(), 'whatever answered it, the write went through');

        $this->panel->raw(new Response(400, ['Content-Type' => 'text/html'], '<html><body>Bad request</body></html>'));
        self::assertFalse(self::failure(fn() => $this->client()->post('/users', ['name' => 'amir_1']))->mayHaveBeenDone(), 'a refusal is no write');
    }

    public function testAnswersThatAreNotTheApiAreUnexpected(): void
    {
        $this->panel->raw(new Response(301, ['Location' => 'https://nx.test:28431/k3Yp9/']));
        $failure = self::failure(fn() => $this->client()->get('/me'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertTrue($failure->isRedirect());

        // The panel's own page where the API was expected.
        $this->panel->raw(new Response(200, ['Content-Type' => 'text/html'], '<html><body><div id="app">NX Panel</div></body></html>'));
        $failure = self::failure(fn() => $this->client()->get('/me'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame('NX Panel', $failure->excerpt);
        self::assertStringContainsString('مسیر مخفی', $failure->hint);

        // A reverse proxy whose upstream is down.
        $this->panel->raw(new Response(502, [], ''));
        $failure = self::failure(fn() => $this->client()->get('/me'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame(502, $failure->httpStatus);
        self::assertTrue($failure->unavailable());
    }

    public function testNothingAnsweringIsAConnectionFailure(): void
    {
        $this->panel->refuse(new ConnectException('cURL error 7: Failed to connect to nx.test port 28431: Connection refused', new Request('GET', 'x')));

        $failure = self::failure(fn() => $this->client()->get('/me'));

        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame(ConnectionFailure::Refused, $failure->failure);
    }

    public function testTheServersTimeoutAndTlsChoiceTuneEveryRequestAndRedirectsAreNotFollowed(): void
    {
        $this->panel->raw(new Response(200));
        $client = new NxPanelClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE, verifyTls: false, timeout: 7), new PanelCredentials(AuthMode::Token, token: self::TOKEN));

        $client->delete('/users/7');

        $options = $this->panel->options(0);
        self::assertFalse($options['verify'], 'a self-signed certificate, NX-Panel\'s own by default');
        self::assertSame(7.0, $options['timeout']);
        self::assertFalse($options['allow_redirects']);
        self::assertFalse($options['http_errors']);
    }

    private function client(): NxPanelClient
    {
        return new NxPanelClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Token, token: self::TOKEN));
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /** @param \Closure(): mixed $call */
    private static function failure(\Closure $call): ProviderException
    {
        try {
            $call();
        } catch (ProviderException $e) {
            return $e;
        }

        self::fail('expected a ProviderException');
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Guard;

use App\Modules\Providers\Drivers\Guard\GuardApiException;
use App\Modules\Providers\Drivers\Guard\GuardClient;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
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
 * The Guard transport: an admin's API key in `X-API-Key` on every call under /api, or an admin's sign-in traded for its
 * own key — its token as the bearer when the answer has none —, made once and again once when refused; and every way
 * the panel, or something in front of it, can answer, as a typed failure: a key refused in plain text, the dashboard's
 * page for a path the panel does not have, an older GuardCore's FastAPI answer, the panel's own refusals. None quotes a
 * key, a password, a token or a body that looks like JSON.
 */
final class GuardClientTest extends TestCase
{
    private const BASE = 'https://guard.example';
    private const KEY = 'gk_3f9a1c7e2b8d6a3f5e0c9b7a1d2e4f6a';
    private const PASSWORD = 'Adm1n-Pass-0123';
    private const ADMIN_KEY = 'b7a1d2e4f6a8c0b3d5e3f9a1c7e2b8d6';
    private const JWT = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJhZG1pbiJ9.c2lnbmF0dXJl';

    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
    }

    public function testTheKeyGoesInItsHeaderOnEveryCallUnderTheApiAndADeleteCarriesItsBody(): void
    {
        $this->panel->raw(self::json(200, ['items' => [], 'page' => 1, 'limit' => 10, 'total' => 0]), self::json(200, [['username' => 'amir_1']]), self::json(201, [['username' => 'amir_1']]), self::json(200, ['message' => 'deleted']));
        $client = $this->client();

        self::assertSame(['items' => [], 'page' => 1, 'limit' => 10, 'total' => 0], $client->get('/api/subscriptions', ['usernames' => 'amir_1', 'limit' => 10]));
        self::assertSame([['username' => 'amir_1']], $client->put('/api/subscriptions', ['usernames' => ['amir_1'], 'enabled' => false]));
        $client->post('/api/subscriptions', ['username' => 'amir_1', 'services' => [1]]);
        self::assertSame(['message' => 'deleted'], $client->delete('/api/subscriptions', ['usernames' => ['amir_1']]));

        self::assertSame(['GET /api/subscriptions', 'PUT /api/subscriptions', 'POST /api/subscriptions', 'DELETE /api/subscriptions'], $this->panel->calls());
        self::assertSame('usernames=amir_1&limit=10', $this->panel->request(0)->getUri()->getQuery());
        foreach ([0, 1, 2, 3] as $i) {
            self::assertSame(self::KEY, $this->panel->request($i)->getHeaderLine('X-API-Key'), "call {$i}");
            self::assertSame('', $this->panel->request($i)->getHeaderLine('Authorization'), "call {$i}: no bearer beside the key");
            self::assertSame('application/json', $this->panel->request($i)->getHeaderLine('Accept'));
        }
        self::assertSame(['usernames' => ['amir_1']], $this->panel->params(3), 'the bulk delete names what it deletes in its body');
    }

    public function testASuccessWithoutABodyIsAnEmptyOne(): void
    {
        $this->panel->raw(new Response(200, [], ''));

        self::assertSame([], $this->client()->delete('/api/subscriptions', ['usernames' => ['amir_1']]));
    }

    public function testNoCredentialsAreSaidSoBeforeAnyCall(): void
    {
        $client = new GuardClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Password));

        $failure = self::failure(fn() => $client->get(GuardClient::CURRENT));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        self::assertSame([], $this->panel->calls());
    }

    public function testASignInIsTradedForTheAdminsOwnKeyOncePerClient(): void
    {
        $this->panel->raw(self::json(200, self::signedIn(self::ADMIN_KEY)), self::json(200, ['username' => 'admin']), self::json(200, ['username' => 'admin']));
        $client = $this->signingIn();

        $client->get(GuardClient::CURRENT);
        $client->get(GuardClient::CURRENT);

        self::assertSame(['POST /api/admins/token', 'GET /api/admins/current', 'GET /api/admins/current'], $this->panel->calls(), 'signed in once for the client\'s life');
        self::assertSame(['username' => 'admin', 'password' => self::PASSWORD], $this->panel->params(0), 'a JSON body');
        self::assertSame('', $this->panel->request(0)->getHeaderLine('X-API-Key'), 'the sign-in carries no key');
        foreach ([1, 2] as $i) {
            self::assertSame(self::ADMIN_KEY, $this->panel->request($i)->getHeaderLine('X-API-Key'));
            self::assertSame('', $this->panel->request($i)->getHeaderLine('Authorization'));
        }
    }

    public function testASignInWhoseAnswerHasNoKeySendsItsTokenAsTheBearer(): void
    {
        $this->panel->raw(self::json(200, self::signedIn('')), self::json(200, ['username' => 'admin']));

        $this->signingIn()->get(GuardClient::CURRENT);

        self::assertSame('Bearer ' . self::JWT, $this->panel->request(1)->getHeaderLine('Authorization'));
        self::assertSame('', $this->panel->request(1)->getHeaderLine('X-API-Key'));
    }

    public function testWhatASignInGaveIsRenewedOnceWhenRefusedAndARefusalRightAfterIsTheEnd(): void
    {
        $refused = static fn(): Response => new Response(401, ['Content-Type' => 'text/plain'], 'Invalid or expired credentials');
        $this->panel->raw(self::json(200, self::signedIn(self::ADMIN_KEY)), self::json(200, ['username' => 'admin']), $refused(), self::json(200, self::signedIn('a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1')), self::json(200, ['username' => 'admin']));
        $client = $this->signingIn();

        $client->get(GuardClient::CURRENT);
        $client->get(GuardClient::CURRENT);

        self::assertSame(['POST /api/admins/token', 'GET /api/admins/current', 'GET /api/admins/current', 'POST /api/admins/token', 'GET /api/admins/current'], $this->panel->calls());
        self::assertSame('a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1', $this->panel->request(4)->getHeaderLine('X-API-Key'), 'the key the new sign-in gave');

        $this->panel->reset();
        $this->panel->raw($refused(), self::json(200, self::signedIn(self::ADMIN_KEY)), $refused());
        $failure = self::failure(fn() => $client->get(GuardClient::CURRENT));
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Session, $failure->failure);
        self::assertCount(3, $this->panel->calls(), 'one sign-in again, no more');
    }

    public function testARefusedSignInKeepsThePanelsWordsAndNeverTheAnswersSecrets(): void
    {
        $refusals = [
            'JSON' => [self::json(401, ['message' => 'invalid username or password']), 'invalid username or password'],
            'plain text' => [new Response(401, ['Content-Type' => 'text/plain'], 'Invalid or expired credentials'), 'Invalid or expired credentials'],
            'a field refused' => [self::json(400, ['message' => 'validation failed', 'errors' => [['field' => 'password', 'tag' => 'required', 'value' => '', 'message' => 'password is required']]]), 'validation failed: password: password is required'],
            'an admin let in no more' => [self::json(403, ['message' => 'admin is disabled']), 'admin is disabled'],
        ];
        foreach ($refusals as $case => [$answer, $said]) {
            $this->panel->raw($answer);
            $failure = self::failure(fn() => $this->signingIn()->get(GuardClient::CURRENT));
            self::assertInstanceOf(AuthenticationException::class, $failure, $case);
            self::assertSame(AuthenticationFailure::Login, $failure->failure, $case);
            self::assertSame($said, $failure->panelMessage, $case);
            self::assertStringNotContainsString(self::PASSWORD, $failure->getMessage(), $case);
        }

        // An answer of the sign-in with neither a key nor a token: no admin's sign-in, and nothing of it quoted.
        $this->panel->raw(self::json(200, ['type' => 'bearer', 'admin' => ['username' => 'admin', 'password_legacy' => false]]));
        $failure = self::failure(fn() => $this->signingIn()->get(GuardClient::CURRENT));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame('', $failure->excerpt);
        self::assertStringContainsString('GuardCore', $failure->hint);
    }

    public function testAKeyRefusedInPlainTextIsTheKeysRefusalNeverAWrongAddress(): void
    {
        $this->panel->raw(new Response(401, ['Content-Type' => 'text/plain; charset=utf-8'], 'Invalid or expired credentials'));

        $failure = self::failure(fn() => $this->client()->get(GuardClient::CURRENT));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Token, $failure->failure);
        self::assertSame(401, $failure->httpStatus);
        self::assertSame('Invalid or expired credentials', $failure->panelMessage);
        self::assertStringContainsString('پروفایل ادمین', $failure->hint);
        self::assertStringNotContainsString(self::KEY, $failure->getMessage());
        self::assertTrue($failure->unavailable());
    }

    /** Guard answers a path it does not have with its dashboard's page and a 200, a method it does not take in plain text. */
    public function testAnAnswerThatIsNotJsonIsAFailureNeverData(): void
    {
        $this->panel->raw(new Response(200, ['Content-Type' => 'text/html'], '<!doctype html><html><head><title>Guard</title></head><body><div id="root"></div></body></html>'));
        $failure = self::failure(fn() => $this->client()->get('/api/subscriptions'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame(200, $failure->httpStatus);
        self::assertSame('Guard', $failure->excerpt);
        self::assertStringContainsString('GuardCore', $failure->hint, 'a wrong address, or the older panel');
        self::assertTrue($failure->unavailable());

        $this->panel->raw(new Response(404, ['Content-Type' => 'text/plain'], 'Cannot PUT /api/subscriptions/amir_1'));
        $failure = self::failure(fn() => $this->client()->put('/api/subscriptions', ['usernames' => ['amir_1']]));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame(404, $failure->httpStatus);
        self::assertStringContainsString('داشبورد', $failure->hint);
        self::assertFalse($failure->mayHaveBeenDone());

        // The dashboard's page for a write is a path the panel does not have: nothing was done.
        $this->panel->raw(new Response(200, ['Content-Type' => 'text/html'], '<html><body>Guard</body></html>'));
        self::assertFalse(self::failure(fn() => $this->client()->post('/api/subscriptions/disable', ['usernames' => ['amir_1']]))->mayHaveBeenDone());
    }

    /**
     * A route an older Guard does not have (getIfServed()): its dashboard with a success is none — null —, every other
     * answer as get() reads it: JSON, a refusal, a plain-text 404, JSON cut short, a proxy's error page.
     */
    public function testARouteAnOlderGuardDoesNotHaveIsNoneWhenItsDashboardAnswers(): void
    {
        $this->panel->raw(new Response(200, ['Content-Type' => 'text/html'], '<!doctype html><html><head><title>Guard</title></head><body><div id="root"></div></body></html>'));
        self::assertNull($this->client()->getIfServed('/api/subscriptions/amir_1/links'));
        self::assertSame(self::KEY, $this->panel->request(0)->getHeaderLine('X-API-Key'));

        $this->panel->raw(self::json(200, ['username' => 'amir_1', 'links' => []]));
        self::assertSame(['username' => 'amir_1', 'links' => []], $this->client()->getIfServed('/api/subscriptions/amir_1/links'));

        $this->panel->raw(self::json(404, ['message' => 'subscription not found']));
        self::assertInstanceOf(GuardApiException::class, self::failure(fn() => $this->client()->getIfServed('/api/subscriptions/amir_1/links')));
        $this->panel->raw(new Response(404, ['Content-Type' => 'text/plain'], '404 page not found'));
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->client()->getIfServed('/api/subscriptions/amir_1/links')));
        $this->panel->raw(new Response(200, ['Content-Type' => 'application/json'], '{"username":"amir_1","links":[{"link":"vless://b1c0'));
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->client()->getIfServed('/api/subscriptions/amir_1/links')), 'its own answer cut short is no dashboard');
        $this->panel->raw(new Response(502, ['Content-Type' => 'text/html'], '<html><body>Bad Gateway</body></html>'));
        self::assertTrue(self::failure(fn() => $this->client()->getIfServed('/api/subscriptions/amir_1/links'))->unavailable());
    }

    /** The panel's own answer cut short is no page to quote: it carries keys. To a write, with a success, it may be done. */
    public function testJsonCutShortIsQuotedInNoMessageAndToAWriteMayHaveBeenDone(): void
    {
        $cut = '{"items":[{"username":"amir_1","access_key":"0123456789abcdef0123456789abcdef","server_key":"b1c0e3f4';
        $this->panel->raw(new Response(200, ['Content-Type' => 'application/json'], $cut));
        $failure = self::failure(fn() => $this->client()->get('/api/subscriptions'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame('', $failure->excerpt);
        self::assertStringNotContainsString('0123456789abcdef', $failure->getMessage());
        self::assertFalse($failure->mayHaveBeenDone(), 'a read changes nothing');

        foreach (['POST' => fn() => $this->client()->post('/api/subscriptions', ['username' => 'amir_1']), 'PUT' => fn() => $this->client()->put('/api/subscriptions', ['usernames' => ['amir_1']]), 'DELETE' => fn() => $this->client()->delete('/api/subscriptions', ['usernames' => ['amir_1']])] as $method => $write) {
            $this->panel->raw(new Response(201, ['Content-Type' => 'application/json'], '[{"username":"amir_1","access_key":"0123'));
            self::assertTrue(self::failure($write)->mayHaveBeenDone(), $method);
        }
    }

    public function testAFastApiAnswerIsNoGuardsButAnOlderGuardCoresOrAnotherPanels(): void
    {
        $this->panel->raw(self::json(404, ['detail' => 'Not Found']));

        $failure = self::failure(fn() => $this->client()->get(GuardClient::CURRENT));

        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame('Not Found', $failure->excerpt);
        self::assertStringContainsString('GuardCore', $failure->hint);
    }

    public function testARefusalKeepsThePanelsWordsWithTheFieldsItRefused(): void
    {
        $this->panel->raw(self::json(400, ['message' => 'validation failed', 'errors' => [['field' => 'username', 'tag' => 'lowercase', 'value' => 'Amir_1', 'message' => 'username must be lowercase']]]));
        $failure = self::failure(fn() => $this->client()->post('/api/subscriptions', ['username' => 'Amir_1']));
        self::assertInstanceOf(GuardApiException::class, $failure);
        self::assertSame([400, 'validation failed: username: username must be lowercase'], [$failure->httpStatus, $failure->panelMessage]);
        self::assertSame('Guard POST /api/subscriptions failed: validation failed: username: username must be lowercase', $failure->getMessage());
        self::assertFalse($failure->unavailable());
        self::assertFalse($failure->mayHaveBeenDone());
    }

    /** A name taken is the 409 the shop takes for one, whatever status Guard said it with. */
    public function testANameTakenIsA409(): void
    {
        foreach ([self::json(400, ['message' => 'subscription with username amir_1 already exists']), self::json(409, ['message' => 'duplicate username'])] as $answer) {
            $this->panel->raw($answer);
            $failure = self::failure(fn() => $this->client()->post('/api/subscriptions', ['username' => 'amir_1']));
            self::assertInstanceOf(GuardApiException::class, $failure);
            self::assertSame(GuardApiException::CONFLICT, $failure->httpStatus);
        }
    }

    /**
     * Guard's words for a name taken are not known: a create refused for its username for a reason not about its shape,
     * or in words naming the username as taken, is the 409 — a wrong "no" would hold a delivery up for good. A refusal
     * about its shape, of another field (taken too: a Telegram id already used), or of another call stays as it is.
     */
    public function testACreateRefusedForItsUsernameInAnyWordsIsANameTaken(): void
    {
        $taken = [
            'a tag of its own' => self::json(400, ['message' => 'validation failed', 'errors' => [['field' => 'username', 'tag' => 'unique', 'value' => 'amir_1', 'message' => '']]]),
            'the field in capitals' => self::json(422, ['message' => 'invalid request', 'errors' => [['field' => 'Username', 'tag' => 'exists', 'value' => 'amir_1', 'message' => '']]]),
            'a field of a list' => self::json(400, ['message' => 'invalid request', 'errors' => [['field' => '[0].username', 'tag' => 'taken', 'value' => 'amir_1', 'message' => '']]]),
            'the field\'s words' => self::json(400, ['message' => 'validation failed', 'errors' => [['field' => 'username', 'tag' => '', 'value' => 'amir_1', 'message' => 'username is taken']]]),
            'the message\'s words' => self::json(400, ['message' => 'subscription with this username exists']),
            'a 403\'s words' => self::json(403, ['message' => 'username is taken by another admin']),
        ];
        foreach ($taken as $case => $answer) {
            $this->panel->raw($answer);
            $failure = self::failure(fn() => $this->client()->post('/api/subscriptions', ['username' => 'amir_1', 'services' => [3]]));
            self::assertInstanceOf(GuardApiException::class, $failure, $case);
            self::assertSame(GuardApiException::CONFLICT, $failure->httpStatus, $case);
        }

        $kept = [
            'its pattern' => [self::json(400, ['message' => 'validation failed', 'errors' => [['field' => 'username', 'tag' => 'username', 'value' => 'a-b', 'message' => 'username must match ^[a-z0-9_]{3,30}$']]]), 400, '/api/subscriptions'],
            'too short' => [self::json(400, ['message' => 'validation failed', 'errors' => [['field' => 'username', 'tag' => 'min', 'value' => 'ab', 'message' => '']]]), 400, '/api/subscriptions'],
            'too long' => [self::json(400, ['message' => 'validation failed', 'errors' => [['field' => 'username', 'tag' => 'max', 'value' => 'a', 'message' => '']]]), 400, '/api/subscriptions'],
            'missing' => [self::json(400, ['message' => 'validation failed', 'errors' => [['field' => 'username', 'tag' => 'required', 'value' => '', 'message' => '']]]), 400, '/api/subscriptions'],
            'another field' => [self::json(400, ['message' => 'validation failed', 'errors' => [['field' => 'services', 'tag' => 'exists', 'value' => '9', 'message' => 'service 9 does not exist']]]), 400, '/api/subscriptions'],
            'another field taken' => [self::json(400, ['message' => 'validation failed', 'errors' => [['field' => 'telegram_id', 'tag' => 'unique', 'value' => '42', 'message' => '']]]), 400, '/api/subscriptions'],
            'another field taken, in words' => [self::json(400, ['message' => 'validation failed', 'errors' => [['field' => 'note', 'tag' => '', 'value' => 'x', 'message' => 'duplicate note']]]), 400, '/api/subscriptions/revoke'],
            'a seller\'s cap' => [self::json(403, ['message' => 'user limit reached']), 403, '/api/subscriptions'],
            'another call' => [self::json(400, ['message' => 'username is taken']), 400, '/api/subscriptions/revoke'],
        ];
        foreach ($kept as $case => [$answer, $status, $path]) {
            $this->panel->raw($answer);
            $failure = self::failure(fn() => $this->client()->post($path, ['username' => 'amir_1', 'services' => [3]]));
            self::assertInstanceOf(GuardApiException::class, $failure, $case);
            self::assertSame($status, $failure->httpStatus, $case);
        }
    }

    /**
     * A 401 says what to check by the way in and the answer's shape: the key to a key; the login to an admin's sign-in,
     * whatever answered it (a page in front of the panel); an older GuardCore's FastAPI answer, the panel's kind.
     */
    public function testA401SaysWhatToCheckByTheWayInAndTheAnswersShape(): void
    {
        $this->panel->raw(new Response(401, ['Content-Type' => 'text/html'], '<html><head><title>401 Authorization Required</title></head></html>'));
        $failure = self::failure(fn() => $this->signingIn()->get(GuardClient::CURRENT));
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Login, $failure->failure);
        self::assertStringContainsString('نام کاربری و رمز', $failure->hint);
        self::assertStringNotContainsString('کلید', $failure->hint, 'no key was sent');

        foreach (['a key' => fn(): GuardClient => $this->client(), 'a sign-in' => fn(): GuardClient => $this->signingIn()] as $case => $client) {
            $this->panel->raw(self::json(401, ['detail' => 'Not authenticated']));
            $failure = self::failure(fn() => $client()->get(GuardClient::CURRENT));
            self::assertInstanceOf(AuthenticationException::class, $failure, $case);
            self::assertSame('Not authenticated', $failure->panelMessage, $case);
            self::assertStringContainsString('GuardCore', $failure->hint, "{$case}: the older panel is not supported");
        }
    }

    /** A sign-in is never the write a call is for: whatever fails it — a 5xx, an answer cut short, a timeout — sent none. */
    public function testAFailedSignInIsOneBeforeAnyWrite(): void
    {
        $failures = [
            'its 500' => static fn(FakePanel $panel) => $panel->raw(self::json(500, ['message' => 'database is locked'])),
            'a proxy\'s 502 page' => static fn(FakePanel $panel) => $panel->raw(new Response(502, ['Content-Type' => 'text/html'], '<html>Bad Gateway</html>')),
            'its answer cut short' => static fn(FakePanel $panel) => $panel->raw(new Response(200, ['Content-Type' => 'application/json'], '{"token":"ey')),
            'a timeout' => static fn(FakePanel $panel) => $panel->refuse(new ConnectException('cURL error 28: Operation timed out after 30001 milliseconds', new Request('POST', 'x'))),
        ];
        foreach ($failures as $case => $answer) {
            $answer($this->panel);
            $failure = self::failure(fn() => $this->signingIn()->post('/api/subscriptions', ['username' => 'amir_1', 'services' => [3]]));
            self::assertFalse($failure->mayHaveBeenDone(), $case);
            self::assertSame(['POST /api/admins/token'], $this->panel->calls(), $case);
            $this->panel->reset();
        }
    }

    public function testA403IsARuleOfTheAdminsNeverAnotherAdminsSubscription(): void
    {
        $this->panel->raw(self::json(403, ['message' => 'service 4 is not assigned to you']));

        $failure = self::failure(fn() => $this->client()->post('/api/subscriptions', ['username' => 'amir_1', 'services' => [4]]));

        self::assertInstanceOf(GuardApiException::class, $failure);
        self::assertSame(403, $failure->httpStatus);
        self::assertFalse($failure->hidesAnothersClient());
        self::assertFalse($failure->unavailable(), 'a rule refuses the call, not the server');
        self::assertStringContainsString('فروشنده', $failure->hint);
    }

    public function testAServerErrorOnAWriteMayHaveBeenDone(): void
    {
        foreach (['POST' => fn() => $this->client()->post('/api/subscriptions/reset', ['usernames' => ['amir_1']]), 'PUT' => fn() => $this->client()->put('/api/subscriptions', ['usernames' => ['amir_1']]), 'DELETE' => fn() => $this->client()->delete('/api/subscriptions', ['usernames' => ['amir_1']])] as $method => $write) {
            $this->panel->raw(self::json(500, ['message' => 'database is locked']));
            $failure = self::failure($write);
            self::assertInstanceOf(GuardApiException::class, $failure, $method);
            self::assertTrue($failure->mayHaveBeenDone(), $method);
        }

        $this->panel->raw(self::json(500, ['message' => 'database is locked']));
        self::assertFalse(self::failure(fn() => $this->client()->get('/api/subscriptions'))->mayHaveBeenDone(), 'a read changes nothing');
    }

    public function testARedirectAndNothingAnsweringAreTheirOwnFailures(): void
    {
        $this->panel->raw(new Response(301, ['Location' => 'https://guard.example/']));
        $failure = self::failure(fn() => $this->client()->get(GuardClient::CURRENT));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertTrue($failure->isRedirect());

        $this->panel->refuse(new ConnectException('cURL error 7: Failed to connect to guard.example port 443: Connection refused', new Request('GET', 'x')));
        $failure = self::failure(fn() => $this->client()->get(GuardClient::CURRENT));
        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame(ConnectionFailure::Refused, $failure->failure);
    }

    public function testTheServersTimeoutAndTlsChoiceTuneEveryRequestAndRedirectsAreNotFollowed(): void
    {
        $this->panel->raw(new Response(200));
        $client = new GuardClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE, verifyTls: false, timeout: 7), new PanelCredentials(AuthMode::Token, token: self::KEY));

        $client->delete('/api/subscriptions', ['usernames' => ['amir_1']]);

        $options = $this->panel->options(0);
        self::assertFalse($options['verify']);
        self::assertSame(7.0, $options['timeout']);
        self::assertFalse($options['allow_redirects']);
        self::assertFalse($options['http_errors']);
    }

    private function client(): GuardClient
    {
        return new GuardClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Token, token: self::KEY));
    }

    private function signingIn(): GuardClient
    {
        return new GuardClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Password, username: 'admin', password: self::PASSWORD));
    }

    /**
     * POST /api/admins/token's answer (AdminTokenResponse), the admin's own key in it — empty for one without.
     *
     * @return array<string, mixed>
     */
    private static function signedIn(string $key): array
    {
        return ['token' => self::JWT, 'type' => 'bearer', 'admin' => ['id' => 1, 'username' => 'admin', 'role' => 'owner', 'api_key' => $key]];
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

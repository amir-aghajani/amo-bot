<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Sui;

use App\Modules\Providers\Drivers\Sui\SuiApiException;
use App\Modules\Providers\Drivers\Sui\SuiClient;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;

/**
 * The S-UI transport: the token in its header on /apiv2 under the web base path, or the session of an admin's sign-in on
 * /api; S-UI's envelope with HTTP 200 for every answer, its refusals read from its msg; and every way the panel, or
 * something in front of it, can answer otherwise, as a typed failure that quotes no row and no secret.
 */
final class SuiClientTest extends TestCase
{
    use CatchesPanelFailures;

    private const BASE = 'https://s.test:2095/app';
    private const TOKEN = 'Xk3pQ9vLm2Rt7Wz5Ab8Cd1Ef4Gh6Jk0N';
    private const PASSWORD = 'n0t-in-any-message';

    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
    }

    public function testTheTokenRidesInItsHeaderOnEveryCallUnderTheWebBasePath(): void
    {
        $this->panel->ok(['clients' => [['id' => 7, 'name' => 'amir_1']]], ['clients' => [], 'inbounds' => []]);
        $client = $this->client();

        self::assertSame(['clients' => [['id' => 7, 'name' => 'amir_1']]], $client->get('clients', ['id' => '7,8']));
        $client->post('save', ['object' => 'clients', 'action' => 'del', 'data' => '7']);

        self::assertSame(['GET /app/apiv2/clients', 'POST /app/apiv2/save'], $this->panel->calls());
        $read = $this->panel->request(0);
        self::assertSame('id=7%2C8', $read->getUri()->getQuery());
        foreach ([0, 1] as $i) {
            $request = $this->panel->request($i);
            self::assertSame(self::TOKEN, $request->getHeaderLine('Token'));
            self::assertSame('XMLHttpRequest', $request->getHeaderLine('X-Requested-With'));
            self::assertSame('application/json', $request->getHeaderLine('Accept'));
            self::assertSame(['', '', ''], [$request->getHeaderLine('Origin'), $request->getHeaderLine('Referer'), $request->getHeaderLine('Authorization')], 'nothing for S-UI\'s same-origin guard to refuse');
        }
        self::assertSame(['object' => 'clients', 'action' => 'del', 'data' => '7'], $this->panel->params(1), 'a form, as S-UI reads it');
        self::assertStringStartsWith('application/x-www-form-urlencoded', $this->panel->request(1)->getHeaderLine('Content-Type'));
    }

    public function testAPasswordOpensASessionWhoseCookieTheSessionApiCallsCarry(): void
    {
        $this->panel->raw(new Response(200, ['Content-Type' => 'application/json', 'Set-Cookie' => 's-ui=MTc2NDc0; Path=/; HttpOnly; SameSite=Strict'], '{"success":true,"msg":"","obj":null}'));
        $this->panel->ok(['inbounds' => []], ['clients' => []]);
        $client = $this->client(new PanelCredentials(AuthMode::Password, username: 'admin', password: self::PASSWORD));

        $client->get('inbounds');
        $client->post('save', ['object' => 'clients', 'action' => 'del', 'data' => '7']);

        self::assertSame(['POST /app/api/login', 'GET /app/api/inbounds', 'POST /app/api/save'], $this->panel->calls(), 'one sign-in, then the session\'s own API');
        self::assertSame(['user' => 'admin', 'pass' => self::PASSWORD], $this->panel->params(0));
        self::assertSame('XMLHttpRequest', $this->panel->request(0)->getHeaderLine('X-Requested-With'));
        self::assertSame('', $this->panel->request(0)->getHeaderLine('Origin'));
        foreach ([1, 2] as $i) {
            self::assertSame('s-ui=MTc2NDc0', $this->panel->request($i)->getHeaderLine('Cookie'));
            self::assertSame('', $this->panel->request($i)->getHeaderLine('Token'));
            self::assertSame('XMLHttpRequest', $this->panel->request($i)->getHeaderLine('X-Requested-With'));
        }
    }

    public function testASessionThePanelNoLongerKnowsIsSignedInAgainOnce(): void
    {
        $this->panel->ok(null);
        $this->panel->raw(self::json(401, ['success' => false, 'msg' => 'Invalid login', 'obj' => null]));
        $this->panel->ok(null, ['inbounds' => []]);
        $client = $this->client(new PanelCredentials(AuthMode::Password, username: 'admin', password: self::PASSWORD));

        self::assertSame(['inbounds' => []], $client->get('inbounds'));
        self::assertSame(['POST /app/api/login', 'GET /app/api/inbounds', 'POST /app/api/login', 'GET /app/api/inbounds'], $this->panel->calls());

        // Refused right after a fresh sign-in: the end of it.
        $this->panel->reset();
        $this->panel->raw(self::json(401, ['success' => false, 'msg' => 'Invalid login', 'obj' => null]));
        $this->panel->ok(null);
        $this->panel->raw(self::json(401, ['success' => false, 'msg' => 'Invalid login', 'obj' => null]));
        $failure = self::failure(fn() => $client->get('inbounds'));
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Session, $failure->failure);
    }

    public function testARefusedSignInKeepsThePanelsWordsWithoutThePassword(): void
    {
        $this->panel->fail(': wrong user or password! IP: 198.51.100.4');

        $failure = self::failure(fn() => $this->client(new PanelCredentials(AuthMode::Password, username: 'admin', password: self::PASSWORD))->get('status'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Login, $failure->failure);
        self::assertSame('wrong user or password! IP: 198.51.100.4', $failure->panelMessage);
        self::assertSame('', $failure->hint);
        self::assertStringNotContainsString(self::PASSWORD, $failure->getMessage());
        self::assertSame(['POST /app/api/login'], $this->panel->calls(), 'nothing asked without a session');

        $this->panel->fail(': too many failed attempts, try again in 10 minute(s)');
        $failure = self::failure(fn() => $this->client(new PanelCredentials(AuthMode::Password, username: 'admin', password: self::PASSWORD))->get('status'));
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertStringContainsString('10 دقیقه', $failure->hint, 'the lockout explained');
    }

    public function testNoWayInIsSaidSoBeforeAnyCall(): void
    {
        $failure = self::failure(fn() => $this->client(new PanelCredentials(AuthMode::Password))->get('status'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        self::assertSame([], $this->panel->calls());
    }

    /** S-UI answers a token it does not take with HTTP 200 and its envelope — the only way to tell. */
    public function testARefusedTokenIsAnAuthenticationFailureThoughItCameWith200(): void
    {
        $this->panel->fail(": invalid token\n");

        $failure = self::failure(fn() => $this->client()->get('status'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Token, $failure->failure);
        self::assertSame('invalid token', $failure->panelMessage);
        self::assertStringContainsString('«ادمین‌ها»', $failure->hint);
        self::assertStringContainsString('انقضای 0', $failure->hint);
        self::assertStringNotContainsString(self::TOKEN, $failure->getMessage());
        self::assertTrue($failure->unavailable());
    }

    public function testANameInUseIsTheConflictTheShopTakesTheNextNameFor(): void
    {
        $this->panel->fail('save: client name "amir_1" is already in use');

        $failure = self::failure(fn() => $this->client()->post('save', ['object' => 'clients', 'action' => 'new', 'data' => '{}']));

        self::assertInstanceOf(SuiApiException::class, $failure);
        self::assertSame(409, $failure->httpStatus);
        self::assertSame('save: client name "amir_1" is already in use', $failure->panelMessage);
        self::assertSame('S-UI POST save failed: save: client name "amir_1" is already in use', $failure->getMessage());
        self::assertFalse($failure->mayHaveBeenDone(), 'S-UI rolled the save back');
        self::assertFalse($failure->hidesAnothersClient());
    }

    public function testARowMissedIsSaidSoAndAnyOtherRefusalIsThePanels(): void
    {
        $this->panel->fail('save: record not found');
        $missed = self::failure(fn() => $this->client()->post('save', ['object' => 'clients', 'action' => 'del', 'data' => '7']));
        self::assertInstanceOf(SuiApiException::class, $missed);
        self::assertSame([true, true], [$missed->rolledBack, $missed->rowMissing], 'whose row, the client list says');

        $this->panel->fail("save: unexpected end of JSON input\n");
        $failure = self::failure(fn() => $this->client()->post('save', ['object' => 'clients', 'action' => 'new', 'data' => '']));
        self::assertInstanceOf(SuiApiException::class, $failure);
        self::assertSame([200, 'save: unexpected end of JSON input'], [$failure->httpStatus, $failure->panelMessage]);
        self::assertFalse($failure->unavailable());
        self::assertSame('پنل درخواست را رد کرد.', ProviderErrorPresenter::explain($failure)['message']);
    }

    /** S-UI answers a path outside its web base path with an empty 404, and any host but its domain with an empty 403. */
    public function testEmpty404sAnd403sNameTheWebBasePathAndTheDomain(): void
    {
        $this->panel->raw(new Response(404, [], ''));
        $failure = self::failure(fn() => $this->client()->get('status'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame([404, ''], [$failure->httpStatus, $failure->excerpt]);
        self::assertStringContainsString('/app', $failure->hint);
        self::assertStringContainsString('1.6.8', $failure->hint);

        $this->panel->raw(new Response(403, [], ''));
        $failure = self::failure(fn() => $this->client()->get('status'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame(403, $failure->httpStatus);
        self::assertStringContainsString('دامنه پنل', $failure->hint);
        self::assertTrue($failure->unavailable());
    }

    public function testOtherAnswersThatAreNotTheApiAreUnexpected(): void
    {
        // The panel's sign-in page, for a path under the web base path that is no route of its own.
        $this->panel->raw(new Response(307, ['Location' => '/app/login']));
        $failure = self::failure(fn() => $this->client()->get('status'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertTrue($failure->isRedirect());
        self::assertSame('/app/login', $failure->location);

        $this->panel->raw(new Response(200, ['Content-Type' => 'text/html'], '<html><body><div id="app">S-UI</div></body></html>'));
        $failure = self::failure(fn() => $this->client()->get('status'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame('S-UI', $failure->excerpt);

        // JSON that is not S-UI's envelope is not quoted.
        $this->panel->raw(self::json(200, ['clients' => [['name' => 'amir_1', 'config' => ['vless' => ['uuid' => 'secret-uuid']]]]]));
        $failure = self::failure(fn() => $this->client()->get('clients'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertStringNotContainsString('secret-uuid', $failure->getMessage());
        self::assertSame('', $failure->excerpt);

        // An answer cut off on its way, or an envelope with another status: JSON, so maybe rows — never quoted.
        $full = '{"success":true,"msg":"","obj":{"clients":[{"id":7,"name":"amir_1","config":{"vless":{"uuid":"secret-uuid"';
        foreach ([
            'an answer that is not whole JSON' => new Response(200, ['Content-Type' => 'application/json'], $full),
            '' => self::json(500, ['success' => true, 'obj' => ['clients' => [['config' => ['trojan' => ['password' => 'secret-uuid']]]]]]),
        ] as $excerpt => $answer) {
            $this->panel->raw($answer);
            $failure = self::failure(fn() => $this->client()->get('clients', ['id' => '7']));
            self::assertInstanceOf(UnexpectedResponseException::class, $failure);
            self::assertSame([$excerpt, ''], [$failure->excerpt, $failure->hint]);
            self::assertStringNotContainsString('secret-uuid', $failure->getMessage());
        }

        $this->panel->raw(new Response(502, [], ''));
        $failure = self::failure(fn() => $this->client()->post('save', ['object' => 'clients', 'action' => 'edit', 'data' => '{}']));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertTrue($failure->mayHaveBeenDone(), 'a proxy that gave up waiting: S-UI may have saved it');
    }

    public function testNothingAnsweringIsAConnectionFailure(): void
    {
        $this->panel->refuse(PanelFailures::curl('cURL error 7: Failed to connect to s.test port 2095: Connection refused'));

        $failure = self::failure(fn() => $this->client()->get('status'));

        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame(ConnectionFailure::Refused, $failure->failure);
    }

    public function testTheServersTimeoutAndTlsChoiceTuneEveryRequestAndRedirectsAreNotFollowed(): void
    {
        $this->panel->ok(null);
        $client = new SuiClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE, verifyTls: false, timeout: 7), new PanelCredentials(AuthMode::Token, token: self::TOKEN));

        $client->get('status');

        $options = $this->panel->options(0);
        self::assertFalse($options['verify']);
        self::assertSame(7.0, $options['timeout']);
        self::assertFalse($options['allow_redirects']);
        self::assertFalse($options['http_errors']);
    }

    /** A save answered as done, its envelope cut short on its way: S-UI may have saved it. A read changed nothing. */
    public function testAnEnvelopeCutShortToASaveMayBeDone(): void
    {
        foreach (['GET' => false, 'POST' => true] as $method => $done) {
            $this->panel->raw(new Response(200, ['Content-Type' => 'application/json'], '{"success": true, "obj": {"clients": [{"password": "Tr0jan-Pa'));
            $failure = self::failure(fn() => $method === 'GET' ? $this->client()->get('clients') : $this->client()->post('save', ['object' => 'clients']));

            self::assertInstanceOf(UnexpectedResponseException::class, $failure);
            self::assertStringNotContainsString('Tr0jan', $failure->getMessage() . $failure->excerpt, $method);
            self::assertSame($done, $failure->mayHaveBeenDone(), $method);
        }
    }

    private function client(?PanelCredentials $credentials = null): SuiClient
    {
        return new SuiClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), $credentials ?? new PanelCredentials(AuthMode::Token, token: self::TOKEN));
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

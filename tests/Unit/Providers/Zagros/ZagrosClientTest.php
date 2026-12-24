<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\Zagros;

use App\Modules\Providers\Drivers\Zagros\ZagrosApiException;
use App\Modules\Providers\Drivers\Zagros\ZagrosClient;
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
use App\Modules\Providers\Support\PanelSecrets;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;

/**
 * The Zagros transport: an admin's token (kept for the client's life and renewed once), and every way the panel, or
 * something in front of it, can answer, as a typed failure — its refusals each with what the owner changes on the panel.
 */
final class ZagrosClientTest extends TestCase
{
    use CatchesPanelFailures;

    private const BASE = 'https://zg.test:8000';

    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
    }

    public function testAPasswordIsTradedForATokenThatTheClientKeeps(): void
    {
        $this->panel->raw(self::token('jwt-1'), self::json(200, ['a' => 1]), self::json(200, ['b' => 2]));
        $client = $this->client();

        self::assertSame(['a' => 1], $client->get('/api/system'));
        // The panel is not signed in to — nor its admins told of a login — on every call.
        self::assertSame(['b' => 2], $client->get('/api/zagros/access-catalog'));

        self::assertSame(['POST /api/admin/token', 'GET /api/system', 'GET /api/zagros/access-catalog'], $this->panel->calls());
        $login = $this->panel->request(0);
        self::assertStringStartsWith('application/x-www-form-urlencoded', $login->getHeaderLine('Content-Type'), 'an OAuth2 password form, not JSON');
        self::assertSame(['grant_type' => 'password', 'username' => 'admin', 'password' => 'S3cret pass'], $this->panel->params(0));
        self::assertSame('', $login->getHeaderLine('Authorization'));
        self::assertSame('Bearer jwt-1', $this->panel->request(1)->getHeaderLine('Authorization'));
        self::assertSame('Bearer jwt-1', $this->panel->request(2)->getHeaderLine('Authorization'));
        self::assertSame('application/json', $this->panel->request(1)->getHeaderLine('Accept'));
    }

    public function testAQueryIsSentAsItIs(): void
    {
        $this->panel->raw(self::token('jwt'), self::json(200, ['users' => [], 'total' => 0]));

        self::assertSame(['users' => [], 'total' => 0], $this->client()->get('/api/users', ['offset' => 0, 'limit' => 250, 'sort' => 'username']));
        self::assertSame('offset=0&limit=250&sort=username', $this->panel->request(1)->getUri()->getQuery());
    }

    public function testAnExpiredTokenIsRenewedOnceAndAFreshOneRefusedIsTheEnd(): void
    {
        $this->panel->raw(
            self::token('old'),
            self::json(200, []),
            self::json(401, ['detail' => 'Could not validate credentials']), // a day later: the panel's JWT expired
            self::token('new'),
            self::json(200, ['fresh' => true]),
        );
        $client = $this->client();
        $client->get('/api/system');

        self::assertSame(['fresh' => true], $client->get('/api/system'));
        self::assertSame('Bearer new', $this->panel->request(4)->getHeaderLine('Authorization'));

        $this->panel->raw(
            self::json(401, ['detail' => 'Could not validate credentials']),
            self::token('newer'),
            self::json(401, ['detail' => 'Could not validate credentials']),
        );
        $this->panel->reset();
        $failure = self::failure(fn() => $client->get('/api/system'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Session, $failure->failure);
        self::assertCount(3, $this->panel->calls(), 'one sign-in, no loop');

        // Nothing is kept from it: the next call signs in again.
        $this->panel->raw(self::token('again'), self::json(200, []));
        $this->panel->reset();
        $client->get('/api/system');
        self::assertSame('POST /api/admin/token', $this->panel->calls()[0]);
    }

    public function testARefusedSignInSaysWhyInThePanelsWords(): void
    {
        $this->panel->raw(self::json(401, ['detail' => 'Incorrect username or password']));

        $failure = self::failure(fn() => $this->client()->get('/api/system'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Login, $failure->failure);
        self::assertSame('Incorrect username or password', $failure->panelMessage);
        self::assertSame('', $failure->hint);
        self::assertSame(['POST /api/admin/token'], $this->panel->calls());
    }

    /** Zagros ends an admin's account at a date: its token dies in the middle of a day's work, and the sign-in says why. */
    public function testAnAdminWhoseAccountEndedIsRefusedWithWhatToDoAboutIt(): void
    {
        $this->panel->raw(self::token('jwt'), self::json(200, []), self::json(401, ['detail' => 'Admin account expired']), self::json(401, ['detail' => 'Admin account expired']));
        $client = $this->client();
        $client->get('/api/system');

        $failure = self::failure(fn() => $client->get('/api/system'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Login, $failure->failure, 'the sign-in after the token was refused');
        self::assertSame('Admin account expired', $failure->panelMessage);
        self::assertStringContainsString('Admins', $failure->hint);
        self::assertTrue($failure->unavailable(), 'nothing works on this server until the admin is let in again');
        self::assertSame(['POST /api/admin/token', 'GET /api/system', 'GET /api/system', 'POST /api/admin/token'], $this->panel->calls());
    }

    public function testASignInAnswerWithoutATokenIsNeverQuoted(): void
    {
        $this->panel->raw(self::json(200, ['token' => 'eyJ-a-credential-in-another-shape']));

        $failure = self::failure(fn() => $this->client()->get('/api/system'));

        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame('', $failure->excerpt);
        self::assertStringNotContainsString('eyJ', $failure->getMessage());
    }

    /** The panel's own answer cut short is no page to quote: it carries a token or users' links. To a write, with a success, it may be done. */
    public function testJsonCutShortQuotesNoneOfItAndLeavesAWriteMaybeDone(): void
    {
        $short = static fn(string $body, int $status = 200): Response => new Response($status, ['Content-Type' => 'application/json'], $body);

        $this->panel->raw($short('{"access_token":"eyJhbGciOiJIUzI1NiJ9.c2VjcmV0'));
        $failure = self::failure(fn() => $this->client()->put('/api/user/amir_1', ['status' => 'disabled']));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertStringNotContainsString('eyJ', $failure->getMessage() . $failure->excerpt);
        self::assertFalse($failure->mayHaveBeenDone(), 'the sign-in is not the write: that one was not sent');

        foreach (['GET' => false, 'POST' => true, 'PUT' => true, 'DELETE' => true] as $method => $done) {
            $this->panel->raw(self::token('jwt'), $short('{"username":"amir_1","links":["vless://b1c0e3f4-0000'));
            $client = $this->client();
            $failure = self::failure(static fn() => match ($method) {
                'GET' => $client->get('/api/user/amir_1'),
                'POST' => $client->post('/api/user', []),
                'PUT' => $client->put('/api/user/amir_1', []),
                'DELETE' => $client->delete('/api/user/amir_1'),
            });
            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $method);
            self::assertStringNotContainsString('b1c0e3f4', $failure->getMessage() . $failure->excerpt, $method);
            self::assertSame($done, $failure->mayHaveBeenDone(), $method);
        }
    }

    /**
     * Zagros writes its own row of a new user, then asks each core for its account: a core that will not answers 502 —
     * the row taken back when the panel can —, and its other cores not running 503. Neither is the panel's no.
     */
    public function testAServerErrorInJsonLeavesAWriteMaybeDone(): void
    {
        foreach ([
            'a core that would not take the account' => [502, "core 'wireguard' failed to provision account: wg set failed", 'Cores'],
            'the other cores not running' => [503, 'Zagros platform runtime is not initialized; core access cannot be provisioned', 'Cores'],
            'the speed limiter' => [503, 'bandwidth limiter could not apply user state: tc failed', 'Cores'],
            'something in front of it' => [503, 'upstream unavailable', null],
        ] as $case => [$status, $detail, $hint]) {
            foreach (['a write' => true, 'a read' => false] as $kind => $write) {
                $this->panel->raw(self::token('jwt'), self::json($status, ['detail' => $detail]));
                $client = $this->client();
                $failure = self::failure(static fn() => $write ? $client->post('/api/user', []) : $client->get('/api/user/amir_1'));
                self::assertInstanceOf(ZagrosApiException::class, $failure, "{$case}: {$kind}");
                self::assertSame($write, $failure->mayHaveBeenDone(), "{$case}: {$kind}");
                self::assertFalse($failure->unavailable(), "{$case}: {$kind}");
                $hint === null ? self::assertSame('', $failure->hint, $case) : self::assertStringContainsString($hint, $failure->hint, $case);
            }
        }
    }

    public function testCredentialsThatAreNotThereAreSaidSoBeforeAnyCall(): void
    {
        $failure = self::failure(fn() => $this->client(password: '')->get('/api/system'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        self::assertSame([], $this->panel->calls());

        // A token is no way into Zagros: a server keeping one but no login is missing its credentials.
        $client = new ZagrosClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Token, token: 'rk_abc'));
        $failure = self::failure(fn() => $client->get('/api/system'));
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        self::assertSame([], $this->panel->calls());
    }

    public function testOnlyTheUserNotFoundAnswerMeansNoSuchUser(): void
    {
        $this->panel->raw(self::token('jwt'), self::json(404, ['detail' => 'User not found']));
        $client = $this->client();
        self::assertInstanceOf(NotFoundException::class, self::failure(fn() => $client->get('/api/user/amir_1')));

        // A route the panel does not have — a wrong address, a Marzban panel, an older Zagros — is not a missing user.
        // Zagros's subscription route takes any GET of two folders or more that nothing else does, and says so its way.
        foreach (['the framework\'s' => 'Not Found', 'its subscription route\'s' => 'subscription not found'] as $case => $detail) {
            $this->panel->raw(self::json(404, ['detail' => $detail]));
            $failure = self::failure(fn() => $client->get('/api/zagros/access-catalog'));
            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $case);
            self::assertSame(404, $failure->httpStatus, $case);
            self::assertStringContainsString('/dashboard', $failure->hint, $case);
            self::assertStringContainsString(ZagrosClient::FLOOR, $failure->hint, $case);
            self::assertTrue($failure->unavailable(), $case);
        }

        foreach (["User doesn't have next plan", 'user has no platform identity', 'template 7 not found'] as $detail) {
            $this->panel->raw(self::json(404, ['detail' => $detail]));
            $failure = self::failure(fn() => $client->post('/api/user/amir_1/active-next'));
            self::assertInstanceOf(ZagrosApiException::class, $failure, $detail);
            self::assertSame($detail, $failure->panelMessage);
        }
    }

    /**
     * Zagros says "You're not allowed" for a user another admin made and for a section an admin's permissions keep from
     * it. Only a read of a user by its name can only be the first — its name is taken —; a change may be either, and
     * anything else is the permission.
     */
    public function testYoureNotAllowedIsAnotherAdminsUserOnlyToAReadOfIt(): void
    {
        $refusal = self::json(403, ['detail' => "You're not allowed"]);
        $this->panel->raw(self::token('jwt'), $refusal, $refusal, $refusal, $refusal, $refusal);
        $client = $this->client();

        $read = self::failure(fn() => $client->get('/api/user/zed_9'));
        self::assertInstanceOf(ZagrosApiException::class, $read);
        self::assertSame([403, "You're not allowed"], [$read->httpStatus, $read->panelMessage]);
        self::assertTrue($read->hidesAnothersClient(), 'nothing but whose user it is guards the route');
        self::assertStringContainsString('sudo', $read->hint);
        self::assertStringNotContainsString('edit', $read->hint);
        self::assertFalse($read->unavailable(), 'the panel is fine: this one user is not the admin\'s');

        foreach (['a change' => fn() => $client->put('/api/user/zed_9', ['status' => 'disabled']), 'a delete' => fn() => $client->delete('/api/user/zed_9')] as $case => $call) {
            $change = self::failure($call);
            self::assertInstanceOf(ZagrosApiException::class, $change, $case);
            self::assertFalse($change->hidesAnothersClient(), "{$case}: maybe a permission");
            self::assertStringContainsString('sudo', $change->hint, $case);
            self::assertStringContainsString('edit', $change->hint, "{$case}: both causes said");
        }

        foreach (['a new user' => fn() => $client->post('/api/user', ['username' => 'amir_1']), 'the catalog' => fn() => $client->get('/api/zagros/access-catalog')] as $case => $call) {
            $section = self::failure($call);
            self::assertInstanceOf(ZagrosApiException::class, $section, $case);
            self::assertFalse($section->hidesAnothersClient(), "{$case}: a name taken is a 409");
            self::assertSame(ZagrosApiException::HINT_PERMISSION, $section->hint, $case);
        }
    }

    /**
     * A 403 in other words than Zagros's — a firewall's or a proxy's, in JSON or a page — is no other admin's user, so no
     * name is stepped over for it, and nothing is said of a permission, a limit or a template: it is quoted as it came.
     */
    public function testA403InOtherWordsIsNeitherAnothersUserNorAnAdminsLimit(): void
    {
        $calls = [
            'a read of a user' => static fn(ZagrosClient $client) => $client->get('/api/user/zed_9'),
            'a new user' => static fn(ZagrosClient $client) => $client->post('/api/user', ['username' => 'amir_1']),
            'a change' => static fn(ZagrosClient $client) => $client->put('/api/user/zed_9', ['status' => 'disabled']),
        ];
        foreach ($calls as $case => $call) {
            foreach (['a detail of other words' => ['detail' => 'Request blocked by the firewall'], 'JSON that is not Zagros\'s' => ['success' => false, 'errors' => [['code' => 1020]]]] as $kind => $body) {
                $this->panel = new FakePanel();
                $this->panel->raw(self::token('jwt'), self::json(403, $body));
                $client = $this->client();

                $refusal = self::failure(static fn() => $call($client), "{$case}, {$kind}");

                self::assertInstanceOf(ZagrosApiException::class, $refusal, "{$case}, {$kind}");
                self::assertSame([403, false, ''], [$refusal->httpStatus, $refusal->hidesAnothersClient(), $refusal->hint], "{$case}, {$kind}");
                if (isset($body['detail'])) {
                    self::assertSame('Request blocked by the firewall', $refusal->panelMessage, $case);
                }
                self::assertFalse($refusal->mayHaveBeenDone(), "{$case}, {$kind}: refused");
            }

            $this->panel = new FakePanel();
            $this->panel->raw(self::token('jwt'), new Response(403, ['Content-Type' => 'text/html'], '<html><head><title>403 Forbidden</title></head><body><h1>403 Forbidden</h1></body></html>'));
            $client = $this->client();

            $page = self::failure(static fn() => $call($client), "{$case}, a page");

            self::assertInstanceOf(UnexpectedResponseException::class, $page, "{$case}: a page is no refusal of the panel's");
            self::assertSame(403, $page->httpStatus);
            self::assertStringNotContainsString('قالب', $page->hint, $case);
        }
    }

    /** A limit the panel set on the admin refuses a sale with a 403 of its own words: no name to pass by, and a hint at the limit. */
    public function testALimitSetOnTheAdminIsRefusedWithWhatToDoAboutIt(): void
    {
        $limits = [
            "admin 'reseller' reached the user cap (50); delete a user or raise the cap first.",
            "admin 'reseller' has an allocation budget (107374182400 bytes): unlimited users are not possible — set a finite data_limit.",
            "admin 'reseller' has an allocation budget (107374182400 bytes): users cannot be made unlimited — set a finite data_limit.",
            "admin 'reseller' allocation budget exceeded: granting 10737418240 more bytes pushes allocated traffic to 118111600640, past the 107374182400 byte cap.",
            "admin 'reseller' allows user durations of at most 30 days — this expiry exceeds that cap.",
            "admin 'reseller' allows user durations of at most 30 days.",
        ];
        $templates = [
            "admin 'reseller' may only create users from the assigned templates (ids: 1, 2) — template_id is required.",
            "template 3 is not assigned to admin 'reseller'.",
            'template 3 no longer exists.',
        ];
        $this->panel->raw(self::token('jwt'), ...array_map(static fn(string $detail): Response => self::json(403, ['detail' => $detail]), [...$limits, ...$templates]));
        $client = $this->client();

        foreach ($limits as $detail) {
            $failure = self::failure(fn() => $client->post('/api/user', ['username' => 'amir_1']));
            self::assertInstanceOf(ZagrosApiException::class, $failure, $detail);
            self::assertSame($detail, $failure->panelMessage);
            self::assertFalse($failure->hidesAnothersClient(), $detail);
            self::assertFalse($failure->mayHaveBeenDone(), "{$detail}: the panel's own no");
            self::assertStringContainsString('حد', $failure->hint, $detail);
        }
        foreach ($templates as $detail) {
            $failure = self::failure(fn() => $client->post('/api/user', ['username' => 'amir_1']));
            self::assertInstanceOf(ZagrosApiException::class, $failure, $detail);
            self::assertFalse($failure->hidesAnothersClient(), $detail);
            self::assertStringContainsString('قالب', $failure->hint, $detail);
        }
    }

    public function testAnInboundOrACoreThePanelNoLongerHasIsRefusedWithWhatToDoAboutIt(): void
    {
        $gone = [
            'a protocol switched off in its Xray config' => [400, 'Protocol vmess is disabled on your server'],
            'an Xray inbound gone' => [422, ['inbounds' => "Value error, Inbound VMess WS doesn't exist"]],
            'another core\'s inbound gone' => [502, "core 'sing-box' has no inbound 'hy2-main' (valid: ['tuic-main'])"],
            'a core switched off' => [502, "core 'wireguard' is not available (not installed/enabled)"],
        ];
        $this->panel->raw(
            self::token('jwt'),
            ...array_map(static fn(array $refusal): Response => self::json($refusal[0], ['detail' => $refusal[1]]), array_values($gone)),
        );
        $this->panel->raw(self::json(422, ['detail' => 'Selected inbounds are not permitted for your account']), self::json(409, ['detail' => 'User already exists']));
        $client = $this->client();

        foreach ($gone as $case => [$status]) {
            $failure = self::failure(fn() => $client->post('/api/user', ['username' => 'amir_1']));
            self::assertInstanceOf(ZagrosApiException::class, $failure, $case);
            self::assertSame($status, $failure->httpStatus, $case);
            self::assertStringContainsString('اینباندهای این سرور را دوباره بخوانید', $failure->hint, $case);
            self::assertStringNotContainsString('Admins', $failure->hint, $case);
        }

        $kept = self::failure(fn() => $client->post('/api/user', ['username' => 'amir_1']));
        self::assertInstanceOf(ZagrosApiException::class, $kept);
        self::assertStringContainsString('Admins', $kept->hint, 'an inbound outside the list the admin may give');

        $taken = self::failure(fn() => $client->post('/api/user', ['username' => 'amir_1']));
        self::assertInstanceOf(ZagrosApiException::class, $taken);
        self::assertSame([409, ''], [$taken->httpStatus, $taken->hint], 'a name taken has nothing to change on the panel');
        self::assertFalse($taken->mayHaveBeenDone());
    }

    public function testThePanelsRefusalsCarryItsDetailInOneLine(): void
    {
        $this->panel->raw(self::token('jwt'), self::json(409, ['detail' => 'User already exists']));
        $client = $this->client();
        $failure = self::failure(fn() => $client->post('/api/user', ['username' => 'amir_1']));
        self::assertInstanceOf(ZagrosApiException::class, $failure);
        self::assertSame(409, $failure->httpStatus);
        self::assertSame('User already exists', $failure->panelMessage);
        self::assertSame('Zagros POST /api/user failed: User already exists', $failure->getMessage());

        // Zagros's own 422: the field → message map its validation handler writes — a whole model's refusal under `body`.
        $this->panel->raw(self::json(422, ['detail' => ['status' => 'Value error, User cannot be on hold without a valid on_hold_expire_duration.']]));
        $failure = self::failure(fn() => $client->put('/api/user/a', ['status' => 'on_hold']));
        self::assertInstanceOf(ZagrosApiException::class, $failure);
        self::assertSame('status: Value error, User cannot be on hold without a valid on_hold_expire_duration.', $failure->panelMessage);

        $this->panel->raw(self::json(422, ['detail' => ['body' => 'Value error, Each user needs at least one Xray proxy or one core_access inbound']]));
        $failure = self::failure(fn() => $client->post('/api/user', []));
        self::assertInstanceOf(ZagrosApiException::class, $failure);
        self::assertSame('body: Value error, Each user needs at least one Xray proxy or one core_access inbound', $failure->panelMessage);

        // The framework's default shape, should something answer it.
        $this->panel->raw(self::json(422, ['detail' => [['loc' => ['body', 'username'], 'msg' => 'Field required', 'type' => 'missing']]]));
        $failure = self::failure(fn() => $client->post('/api/user', []));
        self::assertInstanceOf(ZagrosApiException::class, $failure);
        self::assertSame('username: Field required', $failure->panelMessage);

        // Its own routes' refusal: a code beside the words, of which the words are said.
        $this->panel->raw(self::json(400, ['detail' => ['error' => 'core_busy', 'message' => 'The core is restarting']]));
        $failure = self::failure(fn() => $client->get('/api/zagros/access-catalog'));
        self::assertInstanceOf(ZagrosApiException::class, $failure);
        self::assertSame('The core is restarting', $failure->panelMessage);
    }

    public function testAPanelTooOldLeavesTheServerOutOfUse(): void
    {
        $old = ZagrosApiException::tooOld('1.1.5', ZagrosClient::FLOOR);
        self::assertTrue($old->unavailable());
        self::assertFalse($old->mayHaveBeenDone());
        self::assertSame('Zagros 1.1.5 is older than ' . ZagrosClient::FLOOR, $old->panelMessage);
        self::assertStringContainsString("\u{2068}1.1.5\u{2069}", $old->hint, 'the version set apart in the Persian line');
        self::assertStringContainsString(ZagrosClient::FLOOR, $old->hint);

        $silent = ZagrosApiException::tooOld('', ZagrosClient::FLOOR);
        self::assertSame('Zagros did not say its version', $silent->panelMessage);
        self::assertStringContainsString('نسخه‌اش را نگفت', $silent->hint);
        self::assertTrue($silent->unavailable());

        // A version in words the shop does not read is not called older: it is not known to be new enough.
        $unread = ZagrosApiException::tooOld('nightly', ZagrosClient::FLOOR);
        self::assertSame('Zagros nightly is not known to be ' . ZagrosClient::FLOOR . ' or later', $unread->panelMessage);
        self::assertStringContainsString("\u{2068}nightly\u{2069}", $unread->hint);
        self::assertStringContainsString('شناخته نشد', $unread->hint);
        self::assertTrue($unread->unavailable());
    }

    /** What the panel says its version is reaches the owner in the hint too: masked as its words are, and cut. */
    public function testTheVersionInTheHintHidesTheShopsSecretsAndIsCut(): void
    {
        PanelSecrets::asked(new PanelConnection('https://zg.test:8000', secrets: ['S3cret pass']), []);

        $echoed = ZagrosApiException::tooOld('nightly S3cret pass', ZagrosClient::FLOOR);
        self::assertStringNotContainsString('S3cret', $echoed->hint . $echoed->panelMessage . $echoed->getMessage());
        self::assertStringContainsString("\u{2068}nightly " . PanelSecrets::MASK . "\u{2069}", $echoed->hint);

        $long = ZagrosApiException::tooOld(str_repeat('x', 30) . 'S3cret pass' . str_repeat('y', 500), ZagrosClient::FLOOR);
        self::assertStringNotContainsString('S3cr', $long->hint, 'masked before it is cut: no half of a secret is left');
        self::assertStringContainsString("\u{2068}" . str_repeat('x', 30) . PanelSecrets::MASK . "yyyyy…\u{2069}", $long->hint, 'forty characters');
    }

    /** A user the panel kept with another end than was sent: the shop's own refusal, with where to look. */
    public function testAUserKeptWithAnotherEndIsARefusalOfTheShopsOwnMaking(): void
    {
        $kept = ZagrosApiException::notKept('PUT', '/api/user/amir_1');
        self::assertSame('Zagros PUT /api/user/amir_1 failed: the user has another end than was sent', $kept->getMessage());
        self::assertStringContainsString('Admins', $kept->hint);
        self::assertFalse($kept->hidesAnothersClient());
        self::assertFalse($kept->unavailable(), 'the panel is fine: this admin\'s own end is in the way');

        $taken = ZagrosApiException::notKept('POST', '/api/user', deleted: true);
        self::assertStringContainsString('حذف شد', $taken->hint);
        self::assertNotSame($kept->hint, $taken->hint);
    }

    /** No tanwin, harakat nor a hamza over a he in anything the connector says of a refusal. */
    public function testEveryHintIsPlainPersian(): void
    {
        $hints = [];
        foreach ([ZagrosApiException::class, ZagrosClient::class] as $class) {
            foreach ((new \ReflectionClass($class))->getReflectionConstants() as $constant) {
                if (str_starts_with($constant->getName(), 'HINT_')) {
                    $hints[$class . '::' . $constant->getName()] = $constant->getValue();
                }
            }
        }
        self::assertGreaterThanOrEqual(14, count($hints), 'each class\'s hints, private ones too');
        foreach (['1.1.5', '', 'nightly'] as $version) {
            $hints["tooOld({$version})"] = ZagrosApiException::tooOld($version, ZagrosClient::FLOOR)->hint;
        }

        foreach ($hints as $name => $hint) {
            self::assertIsString($hint, $name);
            self::assertNotSame('', $hint, $name);
            self::assertSame(0, preg_match('/[\x{064B}-\x{0652}\x{0654}\x{0670}\x{06C0}\x{06C2}\x{064A}\x{0643}]/u', $hint), $name);
        }
    }

    public function testAnswersThatAreNotTheApiAreUnexpected(): void
    {
        $this->panel->raw(self::token('jwt'), new Response(307, ['Location' => 'https://zg.test:8000/']));
        $client = $this->client();
        $failure = self::failure(fn() => $client->get('/api/users'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertTrue($failure->isRedirect());
        self::assertSame('https://zg.test:8000/', $failure->location);

        // The panel's dashboard where the API was expected.
        $this->panel->raw(new Response(200, ['Content-Type' => 'text/html'], '<html><body><h1>Zagros</h1></body></html>'));
        $failure = self::failure(fn() => $client->get('/api/users'));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame('Zagros', $failure->excerpt);
        self::assertNotSame('', $failure->hint);

        // The panel's own crash: the framework answers plain text — a write may have been done before it.
        $this->panel->raw(new Response(500, ['Content-Type' => 'text/plain'], 'Internal Server Error'));
        $failure = self::failure(fn() => $client->post('/api/user', ['username' => 'amir_1']));
        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame(500, $failure->httpStatus);
        self::assertTrue($failure->mayHaveBeenDone());
    }

    public function testNothingAnsweringIsAConnectionFailure(): void
    {
        $this->panel->refuse(PanelFailures::curl('cURL error 7: Failed to connect to zg.test port 8000: Connection refused'));

        $failure = self::failure(fn() => $this->client()->get('/api/users'));

        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame(ConnectionFailure::Refused, $failure->failure);
    }

    public function testTheServersTimeoutAndTlsChoiceTuneEveryRequestAndRedirectsAreNotFollowed(): void
    {
        $this->panel->raw(self::token('jwt'), self::json(200, ['detail' => 'User successfully deleted']));
        $client = new ZagrosClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE, verifyTls: false, timeout: 7), new PanelCredentials(AuthMode::Password, username: 'admin', password: 'pw'));

        $client->delete('/api/user/amir_1');

        foreach ([0, 1] as $call) {
            $options = $this->panel->options($call);
            self::assertFalse($options['verify']);
            self::assertSame(7.0, $options['timeout']);
            self::assertFalse($options['allow_redirects']);
            self::assertFalse($options['http_errors']);
        }
    }

    /** A sign-in answered with neither a token nor the panel's own refusal is no wrong password, and is never quoted. */
    public function testASignInAnsweredWithNeitherATokenNorARefusalIsNotAWrongPassword(): void
    {
        foreach ([
            'an empty token' => [self::json(200, ['access_token' => '']), UnexpectedResponseException::class, ZagrosClient::HINT_NOT_API],
            'a 401 that says nothing' => [new Response(401), UnexpectedResponseException::class, ''],
            'no such route: another site, or a panel older than the route' => [self::json(404, ['detail' => 'Not Found']), UnexpectedResponseException::class, null],
            'a web server\'s own 404 page' => [new Response(404, ['Content-Type' => 'text/html'], '<html><head><title>404 Not Found</title></head><body><h1>Not Found</h1></body></html>'), UnexpectedResponseException::class, null],
            'the form refused' => [self::json(422, ['detail' => ['username' => 'Field required']]), ZagrosApiException::class, ''],
            'the panel not up yet' => [self::json(503, ['detail' => 'Service Unavailable']), ZagrosApiException::class, ''],
        ] as $case => [$answer, $class, $hint]) {
            $this->panel = new FakePanel();
            $this->panel->raw($answer);

            $failure = self::failure(fn() => $this->client()->get('/api/system'), $case);

            self::assertInstanceOf($class, $failure, "{$case}: no AuthenticationException — the password was not refused");
            self::assertFalse($failure->mayHaveBeenDone(), $case);
            self::assertStringNotContainsString('S3cret', $failure->getMessage(), $case);
            self::assertSame(['POST /api/admin/token'], $this->panel->calls(), "{$case}: asked once");
            if ($hint !== null) {
                self::assertSame($hint, $failure->hint, $case);
            } else {
                self::assertStringContainsString('Marzban', $failure->hint, "{$case}: the address, the panel and its version are what to check");
                self::assertStringContainsString(ZagrosClient::FLOOR, $failure->hint, $case);
            }
        }
    }

    /** What the panel says is read by its status and its words together: the same words under another status are no rule's. */
    public function testARefusalIsReadByItsStatusAndItsWordsTogether(): void
    {
        $this->panel->raw(
            self::token('jwt'),
            self::json(400, ['detail' => "You're not allowed"]),
            self::json(400, ['detail' => ['message' => 'plain words']]),
            self::json(422, ['detail' => 'Selected inbounds are not permitted for your account']),
            new Response(301, ['Location' => 'https://zg.test:8000/api/users']),
            new Response(404, ['Content-Type' => 'text/html'], '<html><head><title>404 Not Found</title></head><body><h1>Not Found</h1><p>nginx</p></body></html>'),
        );
        $client = $this->client();

        $other = self::failure(fn() => $client->get('/api/user/zed_9'));
        self::assertInstanceOf(ZagrosApiException::class, $other);
        self::assertSame([400, false, ''], [$other->httpStatus, $other->hidesAnothersClient(), $other->hint], 'only its 403 is about whose user it is');

        $plain = self::failure(fn() => $client->get('/api/zagros/access-catalog'));
        self::assertInstanceOf(ZagrosApiException::class, $plain);
        self::assertSame('message: plain words', $plain->panelMessage, 'a `message` with no `error` code beside it is a field like any other');

        $kept = self::failure(fn() => $client->put('/api/user/amir_1', ['core_access' => ['sing-box' => ['hy2-main']]]));
        self::assertInstanceOf(ZagrosApiException::class, $kept);
        self::assertStringContainsString('«اینباندهای مجاز»', $kept->hint, 'an inbound outside the list the admin may give: the list is what to change');
        self::assertStringNotContainsString('هسته‌اش خاموش است', $kept->hint, 'not an inbound gone');

        $moved = self::failure(fn() => $client->get('/api/users'));
        self::assertInstanceOf(UnexpectedResponseException::class, $moved);
        self::assertTrue($moved->isRedirect());
        self::assertStringContainsString('https', $moved->hint, 'a redirect is most often http where https was meant');

        $page = self::failure(fn() => $client->get('/api/users'));
        self::assertInstanceOf(UnexpectedResponseException::class, $page);
        self::assertSame(404, $page->httpStatus);
        self::assertStringContainsString('Marzban', $page->hint, 'a web server\'s 404 page: the address, or a panel that is not Zagros');
    }

    private function client(string $password = 'S3cret pass'): ZagrosClient
    {
        return new ZagrosClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Password, username: 'admin', password: $password));
    }

    private static function token(string $jwt): Response
    {
        return self::json(200, ['access_token' => $jwt, 'token_type' => 'bearer']);
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
    }
}

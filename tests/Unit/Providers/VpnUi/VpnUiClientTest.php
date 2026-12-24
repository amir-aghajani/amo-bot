<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\VpnUi;

use App\Core\Security\Encrypter;
use App\Core\Security\Totp;
use App\Core\Support\Files;
use App\Modules\Providers\Drivers\VpnUi\VpnUiApiException;
use App\Modules\Providers\Drivers\VpnUi\VpnUiClient;
use App\Modules\Providers\Drivers\VpnUi\VpnUiProvider;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelTokens;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\TestCase;

/**
 * The VPN-UI transport: an admin's session (kept for the client's life, across requests for a saved server, and renewed
 * once), the bare 404 that is a lost session or an unknown route, form fields as the panel reads them, and every way the
 * panel, or something in front of it, can answer, as a typed failure.
 */
final class VpnUiClientTest extends TestCase
{
    use CatchesPanelFailures;

    private const BASE = 'https://vu.test:2083/aX9k2m';

    private FakePanel $panel;

    protected function setUp(): void
    {
        parent::setUp();
        $this->panel = new FakePanel();
    }

    public function testAPasswordIsTradedForASessionThatTheClientKeeps(): void
    {
        $this->panel->raw(VpnUiAnswers::signedIn(), VpnUiAnswers::ok(['a' => 1]), VpnUiAnswers::ok(['b' => 2]));
        $client = $this->client();

        self::assertSame(['a' => 1], $client->get('/panel/api/server/status'));
        self::assertSame(['b' => 2], $client->get('/panel/api/clients/list', ['page' => 1, 'search' => 'a b']));

        self::assertSame(['POST /aX9k2m/login', 'GET /aX9k2m/panel/api/server/status', 'GET /aX9k2m/panel/api/clients/list'], $this->panel->calls(), 'one sign-in, one report to the panel\'s bot');
        self::assertSame(['username' => 'admin', 'password' => 'S3cret pass'], $this->panel->params(0), 'no code without a secret');
        self::assertSame('', $this->panel->request(0)->getHeaderLine('Cookie'));
        self::assertSame('page=1&search=a%20b', $this->panel->request(2)->getUri()->getQuery());
        foreach ([1, 2] as $call) {
            self::assertSame('vpn-ui=c2Vzc2lvbi1vbmU=', $this->panel->request($call)->getHeaderLine('Cookie'));
            self::assertSame(['XMLHttpRequest', 'en-US', 'application/json'], array_map($this->panel->request($call)->getHeaderLine(...), ['X-Requested-With', 'Accept-Language', 'Accept']), 'without the first, a lost session under /panel is a redirect to a page');
        }
    }

    public function testAnAdminsOneTimeCodeIsSentWhenItsSecretIsKept(): void
    {
        Carbon::setTestNow('2026-12-24 12:00:00 UTC');
        $this->panel->raw(VpnUiAnswers::signedIn(), VpnUiAnswers::ok());

        $this->client(totp: 'JBSWY3DPEHPK3PXP')->get('/panel/api/server/status');

        self::assertSame(Totp::code('JBSWY3DPEHPK3PXP'), $this->panel->params(0)['twoFactorCode']);
    }

    public function testARefusedSignInSaysWhetherACodeIsWanted(): void
    {
        $refusal = static fn(string $msg, mixed $obj = null): Response => new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['success' => false, 'msg' => $msg, 'obj' => $obj]));
        $this->panel->raw($refusal('Invalid username or password or two-factor code.'));
        $failure = self::failure(fn() => $this->client()->get('/panel/api/server/status'));
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame([AuthenticationFailure::Login, 'Invalid username or password or two-factor code.', ''], [$failure->failure, $failure->panelMessage, $failure->hint]);

        $this->panel->raw($refusal('Enter the code from your authenticator app to finish signing in.', ['twoFactorRequired' => true]));
        $failure = self::failure(fn() => $this->client()->get('/panel/api/server/status'));
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::TwoFactor, $failure->failure);
        self::assertStringContainsString('TOTP', $failure->hint);
        self::assertSame(['POST /aX9k2m/login', 'POST /aX9k2m/login'], $this->panel->calls(), 'each refused before any call');
    }

    /** 3x-ui signs in at the same route: an older one with a session of another name, a newer one after a CSRF token alone. */
    public function testA3xUiPanelIsToldApartAtTheSignIn(): void
    {
        foreach ([
            'an older 3x-ui' => new Response(200, ['Content-Type' => 'application/json', 'Set-Cookie' => '3x-ui=abc; Path=/'], '{"success":true,"msg":"","obj":null}'),
            'a newer 3x-ui' => new Response(403, ['Content-Type' => 'application/json'], '{"success":false,"msg":"invalid CSRF token"}'),
            'a host that is not the panel\'s' => new Response(403),
            'no sign-in there' => VpnUiAnswers::bare404(),
        ] as $case => $answer) {
            $this->panel->raw($answer);
            $failure = self::failure(fn() => $this->client()->post(VpnUiClient::ADD, ['id' => 1]));

            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $case);
            self::assertStringContainsString('3X-UI', $failure->hint, "{$case}: which connector it may want");
            self::assertTrue($failure->unavailable(), $case);
            self::assertFalse($failure->mayHaveBeenDone(), "{$case}: the write was not sent");
        }
    }

    public function testALostSessionIsRenewedOnceWhicheverWayThePanelSaysSo(): void
    {
        foreach (['under /panel/api' => VpnUiAnswers::bare404(), 'under /panel' => new Response(401, ['Content-Type' => 'application/json'], '{"success":false,"msg":"Your session has expired, please log in again","obj":null}')] as $case => $lost) {
            $this->panel->reset();
            $this->panel->raw(VpnUiAnswers::signedIn('old'), VpnUiAnswers::ok(), $lost, VpnUiAnswers::signedIn('new'), VpnUiAnswers::ok(['fresh' => true]));
            $client = $this->client();
            $client->get('/panel/api/server/status');

            self::assertSame(['fresh' => true], $client->post(VpnUiClient::ADD, ['id' => 1]), $case);
            self::assertSame('vpn-ui=new', $this->panel->request(4)->getHeaderLine('Cookie'), $case);
            self::assertCount(5, $this->panel->calls(), $case);
        }
    }

    public function testABareNotFoundToAFreshSessionIsAnUnknownRouteNeverAMissingClient(): void
    {
        $this->panel->raw(VpnUiAnswers::signedIn(), VpnUiAnswers::bare404());
        $failure = self::failure(fn() => $this->client()->get('/panel/api/clients/assignable'));

        self::assertInstanceOf(UnexpectedResponseException::class, $failure);
        self::assertSame(404, $failure->httpStatus);
        self::assertStringContainsString(VpnUiClient::FLOOR, $failure->hint);
        self::assertStringContainsString('3X-UI', $failure->hint);
        self::assertTrue($failure->unavailable());

        // Under /panel a session refused as soon as it was given is one.
        $this->panel->raw(VpnUiAnswers::signedIn(), new Response(401, [], '{}'));
        $failure = self::failure(fn() => $this->client()->get('/panel/admins/permissions'));
        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Session, $failure->failure);
    }

    public function testASessionIsKeptAcrossRequestsForASavedServerEncrypted(): void
    {
        $directory = $this->scratchDir() . '/panel-tokens';
        $tokens = new PanelTokens($this->service(Encrypter::class), $directory);
        $this->panel->raw(VpnUiAnswers::signedIn('kept-session'), VpnUiAnswers::ok(), VpnUiAnswers::ok());

        $this->client(tokens: $tokens, server: 7)->get('/panel/api/server/status');
        $this->client(tokens: $tokens, server: 7)->get('/panel/api/server/status');

        self::assertSame(['POST /aX9k2m/login', 'GET /aX9k2m/panel/api/server/status', 'GET /aX9k2m/panel/api/server/status'], $this->panel->calls(), 'the next request signs in no more');
        self::assertSame('vpn-ui=kept-session', $this->panel->request(2)->getHeaderLine('Cookie'));
        $kept = Files::in($directory);
        self::assertCount(1, $kept);
        self::assertStringNotContainsString('kept-session', (string) file_get_contents($kept[0]));

        // One the panel no longer knows — its own minutes are up — is dropped and renewed.
        $this->panel->reset();
        $this->panel->raw(VpnUiAnswers::bare404(), VpnUiAnswers::signedIn('next'), VpnUiAnswers::ok(), VpnUiAnswers::ok());
        $this->client(tokens: $tokens, server: 7)->get('/panel/api/server/status');
        $this->client(tokens: $tokens, server: 7)->get('/panel/api/server/status');
        self::assertSame('vpn-ui=next', $this->panel->request(3)->getHeaderLine('Cookie'));
    }

    public function testCredentialsThatAreNotThereAreSaidSoBeforeAnyCall(): void
    {
        $failure = self::failure(fn() => $this->client(password: '')->get('/panel/api/server/status'));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        self::assertSame([], $this->panel->calls());
    }

    public function testAWriteIsFormFieldsAListRepeatedAndASecretInThePathNeverNamed(): void
    {
        $this->panel->raw(VpnUiAnswers::signedIn(), VpnUiAnswers::ok(), VpnUiAnswers::refused('disk I/O error on S3cr/t Id'));
        $client = $this->client();

        $client->post(VpnUiClient::ADD, ['id' => 3, 'inboundIds' => [3, 7], 'enable' => true, 'settings' => '{"clients":[{"email":"a&b=ک"}]}']);
        self::assertSame('application/x-www-form-urlencoded', $this->panel->request(1)->getHeaderLine('Content-Type'));
        self::assertSame('id=3&inboundIds=3&inboundIds=7&enable=true&settings=%7B%22clients%22%3A%5B%7B%22email%22%3A%22a%26b%3D%DA%A9%22%7D%5D%7D', (string) $this->panel->request(1)->getBody());

        $failure = self::failure(static fn() => $client->post(VpnUiClient::UPDATE, ['id' => 3], carried: 'S3cr/t Id'));
        self::assertSame('/aX9k2m/panel/api/inbounds/updateClient/S3cr%2Ft%20Id', $this->panel->request(2)->getUri()->getPath());
        self::assertInstanceOf(VpnUiApiException::class, $failure);
        self::assertStringNotContainsString('S3cr', $failure->getMessage() . $failure->panelMessage, 'a customer\'s credential goes into no log');
        self::assertStringContainsString('/panel/api/inbounds/updateClient/', $failure->getMessage());
    }

    public function testARefusalIsReadByThePanelsEnglishReasonAlone(): void
    {
        foreach ([
            'a name taken' => ['Duplicate email: "amir_1" is already used by another client, on inbound "VLESS" (#1). Emails must be unique across all inbounds.', 409, ''],
            'a name that is another account\'s login' => ["Duplicate username: amir_1\n", 409, ''],
            'an inbound gone' => ['record not found', 200, 'اینباندهای این سرور را دوباره بخوانید'],
            'an inbound gone, of several' => ['inbound 9 not found', 200, 'اینباندهای این سرور را دوباره بخوانید'],
            'a pool that is full' => ["IP pool full for this l2tp inbound: it can hold at most 253 account(s) at the current User Limit (253 already present). Lower the User Limit, or add another inbound.\n", 200, 'User Limit'],
            'a shared key\'s one account' => ['PSK and EAP-TLS IKEv2 inbounds allow only one account', 200, 'IKEv2'],
            'two of a protocol that takes one' => ['an account cannot be on two l2tp inbounds at once ("A" and "B"). l2tp authenticates through a shared daemon', 200, 'L2TP'],
            'anything else' => ['Client email "a>b" contains a control character or \'>\'', 200, null],
        ] as $case => [$reason, $status, $hint]) {
            // The sentence before it is in the language of whoever asked the panel last.
            $answer = new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['success' => false, 'msg' => "مشکلی پیش آمد ({$reason})", 'obj' => null]));
            $this->panel->raw(VpnUiAnswers::signedIn(), $answer);
            $failure = self::failure(fn() => $this->client()->post(VpnUiClient::ADD, ['id' => 1]));

            self::assertInstanceOf(VpnUiApiException::class, $failure, $case);
            self::assertSame($status, $failure->httpStatus, $case);
            self::assertSame('مشکلی پیش آمد (' . trim($reason) . ')', $failure->panelMessage, "{$case}: on one line");
            ($hint ?? '') === '' ? self::assertSame('', $failure->hint, $case) : self::assertStringContainsString((string) $hint, $failure->hint, $case);
            self::assertSame([false, false, false], [$failure->mayHaveBeenDone(), $failure->unavailable(), $failure->hidesAnothersClient()], "{$case}: its verdict on the one call");
        }
    }

    public function testOnlyAnAnswerThePanelGaveIsItsVerdict(): void
    {
        $page = new Response(200, ['Content-Type' => 'text/html'], '<html><body><h1>Welcome</h1></body></html>');
        $short = new Response(200, ['Content-Type' => 'application/json'], '{"success":true,"obj":{"settings":"b1c0e3f4');
        foreach ([
            'another site\'s page' => [$page, UnexpectedResponseException::class, false],
            'an envelope cut short' => [$short, UnexpectedResponseException::class, true],
            'JSON of another shape' => [new Response(200, [], '{"ok":true}'), UnexpectedResponseException::class, true],
            'a redirect' => [new Response(307, ['Location' => 'https://vu.test/aX9k2m/']), UnexpectedResponseException::class, false],
            'the panel\'s crash' => [new Response(500), UnexpectedResponseException::class, true],
            'an envelope of a gateway' => [new Response(502, [], '{"success":false}'), VpnUiApiException::class, true],
            'the panel\'s words with a 5xx' => [new Response(500, [], '{"success":false,"msg":"database is locked"}'), VpnUiApiException::class, false],
        ] as $case => [$answer, $class, $mayHave]) {
            foreach (['a write', 'a read'] as $kind) {
                $this->panel->raw(VpnUiAnswers::signedIn(), $answer);
                $client = $this->client();
                $failure = self::failure(static fn() => $kind === 'a write' ? $client->post(VpnUiClient::ADD, ['id' => 1]) : $client->get('/panel/api/server/status'));

                self::assertInstanceOf($class, $failure, "{$case}: {$kind}");
                if ($kind === 'a write') {
                    self::assertSame($mayHave, $failure->mayHaveBeenDone(), $case);
                }
                self::assertStringNotContainsString('b1c0e3f4', $failure->getMessage(), "{$case}: {$kind}");
            }
        }

        // A read's success says what it read, null for nothing; one without is no VPN-UI's.
        $this->panel->raw(VpnUiAnswers::signedIn(), new Response(200, [], '{"success":true,"msg":""}'), new Response(200, [], '{"success":true,"msg":""}'));
        $client = $this->client();
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(static fn() => $client->get('/panel/api/server/status')));
        self::assertNull($client->post(VpnUiClient::ADD, ['id' => 1]));
    }

    public function testAPanelTooOldLeavesTheServerOutOfUse(): void
    {
        foreach (['1.9.2' => '1.9.2', '' => 'نگفت', 'nightly' => 'شناخته نشد'] as $version => $said) {
            $failure = VpnUiApiException::tooOld($version, VpnUiClient::FLOOR);

            self::assertTrue($failure->unavailable());
            self::assertStringContainsString($said, $failure->hint);
            self::assertStringContainsString(VpnUiClient::FLOOR, $failure->hint);
        }
    }

    /** No tanwin, harakat nor a hamza over a he, and Persian's own ye and kaf. */
    public function testEveryHintIsPlainPersian(): void
    {
        $hints = [];
        foreach ([VpnUiApiException::class, VpnUiClient::class, VpnUiProvider::class] as $class) {
            foreach ((new \ReflectionClass($class))->getReflectionConstants() as $constant) {
                if (str_starts_with($constant->getName(), 'HINT_')) {
                    $hints[$class . '::' . $constant->getName()] = $constant->getValue();
                }
            }
        }
        self::assertGreaterThanOrEqual(14, count($hints), 'each class\'s hints, private ones too');
        foreach (['1.9.2', '', 'nightly'] as $version) {
            $hints["tooOld({$version})"] = VpnUiApiException::tooOld($version, VpnUiClient::FLOOR)->hint;
        }

        foreach ($hints as $name => $hint) {
            self::assertIsString($hint, $name);
            self::assertNotSame('', $hint, $name);
            self::assertSame(0, preg_match('/[\x{064B}-\x{0652}\x{0654}\x{0670}\x{06C0}\x{06C2}\x{064A}\x{0643}]/u', $hint), $name);
        }
    }

    public function testNothingAnsweringIsAConnectionFailure(): void
    {
        $this->panel->refuse(PanelFailures::curl('cURL error 7: Failed to connect to vu.test port 2083: Connection refused'));
        $failure = self::failure(fn() => $this->client()->get('/panel/api/server/status'));

        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame(ConnectionFailure::Refused, $failure->failure);
        self::assertStringNotContainsString('aX9k2m', $failure->getMessage(), 'the base path is a secret of the panel\'s');
    }

    private function client(string $password = 'S3cret pass', ?string $totp = null, ?PanelTokens $tokens = null, ?int $server = null): VpnUiClient
    {
        return new VpnUiClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection(self::BASE), new PanelCredentials(AuthMode::Password, username: 'admin', password: $password), $totp, $tokens, $server);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\WgEasy;

use App\Modules\Providers\Drivers\WgEasy\WgEasyApiException;
use App\Modules\Providers\Drivers\WgEasy\WgEasyClient;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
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
 * The wg-easy transport: an admin's login on every call and the panel's own address on every write, the clients in either
 * shape a panel lists them, a client's file as text, and every way the panel, or something in front of it, can answer, as
 * a typed failure with what the owner changes.
 */
final class WgEasyClientTest extends TestCase
{
    use CatchesPanelFailures;
    use PlainPersian;

    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
    }

    public function testEveryCallCarriesTheLoginAndEveryWriteThePanelsAddress(): void
    {
        $this->panel->raw(self::json(200, ['a' => 1]), self::json(200, ['success' => true, 'clientId' => 7]), self::json(200, ['success' => true]), self::json(200, ['success' => true]));
        $client = $this->client('https://VPN.test:443/wg');

        self::assertSame(['a' => 1], $client->get('/api/admin/interface'));
        self::assertSame(['success' => true, 'clientId' => 7], $client->post('/api/client', ['name' => 'amir_1', 'expiresAt' => null]));
        $client->post('/api/client/7/disable');
        $client->delete('/api/client/7');

        self::assertSame(['GET /wg/api/admin/interface', 'POST /wg/api/client', 'POST /wg/api/client/7/disable', 'DELETE /wg/api/client/7'], $this->panel->calls());
        self::assertSame('{"name":"amir_1","expiresAt":null}', (string) $this->panel->request(1)->getBody());
        self::assertSame(['', ''], [(string) $this->panel->request(2)->getBody(), (string) $this->panel->request(3)->getBody()]);
        foreach ($this->panel->history as $i => $entry) {
            self::assertSame(['Basic ' . base64_encode('admin:p:w پ'), 'application/json'], [$entry['request']->getHeaderLine('Authorization'), $entry['request']->getHeaderLine('Accept')]);
            // As a browser writes it — lower case, no default port, no path —: the panel compares it as text.
            self::assertSame($i === 0 ? '' : 'https://vpn.test', $entry['request']->getHeaderLine('Origin'));
            self::assertFalse($entry['options']['allow_redirects']);
        }

        $this->panel->raw(self::json(200, ['success' => true]));
        $this->client('http://10.0.0.1:51821')->delete('/api/client/7');
        self::assertSame('http://10.0.0.1:51821', $this->panel->request(4)->getHeaderLine('Origin'));
    }

    public function testALoginThatIsNotThereIsSaidSoBeforeAnyCall(): void
    {
        $failure = self::failure(fn() => $this->client(password: '')->post('/api/client', ['name' => 'a']));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame([], $this->panel->calls());
    }

    /** Every client at once as a list, or — as the panel's master answers — a page with how many there are. */
    public function testTheClientsAreReadInEitherShape(): void
    {
        $rows = [['id' => 1], ['id' => 2]];

        self::assertSame(['clients' => $rows, 'total' => 2], $this->with(self::json(200, $rows))->clients('/api/client', ['page' => 1, 'pageSize' => 1]));
        self::assertSame('page=1&pageSize=1', $this->panel->request(0)->getUri()->getQuery());
        self::assertSame(['clients' => [], 'total' => 0], $this->with(self::json(200, []))->clients('/api/client', []));
        self::assertSame(['clients' => $rows, 'total' => 9], $this->with(self::json(200, ['clients' => $rows, 'total' => 9, 'page' => 1, 'pageSize' => 2]))->clients('/api/client', []));
        self::assertSame(['clients' => $rows, 'total' => null], $this->with(self::json(200, ['clients' => $rows]))->clients('/api/client', []));
    }

    /** "No clients" is what marks every service gone: an answer that is no list never says it. */
    public function testWhatIsNoListOfClientsIsNeverAnEmptyOne(): void
    {
        foreach (['{}', '{"status":"ok"}', '{"clients":{"a"', 'true', '', '[{"id":1}'] as $body) {
            $failure = self::failure(fn() => $this->with(new Response(200, ['Content-Type' => 'application/json'], $body))->clients('/api/client', []), $body);
            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $body);
        }
    }

    /** One answer stands for a wrong password and for a two-factor sign-in: what to do says both. */
    public function testALoginRefusedSaysWhatItMayBe(): void
    {
        foreach ([[401, 'Session failed'], [401, 'Session failed. User not found'], [400, 'Invalid Basic Authorization']] as [$status, $said]) {
            $failure = $this->refused($status, $said);
            self::assertInstanceOf(AuthenticationException::class, $failure);
            self::assertSame([AuthenticationFailure::Login, $said], [$failure->failure, $failure->panelMessage]);
            self::assertStringContainsString('رمز اشتباه', $failure->hint);
            self::assertStringContainsString('Two Factor Authentication', $failure->hint);
            self::assertTrue($failure->unavailable());
        }

        $off = $this->refused(403, 'Password authentication is disabled', 'POST');
        self::assertInstanceOf(AuthenticationException::class, $off);
        self::assertStringContainsString('DISABLE_PASSWORD_AUTH', $off->hint);
        self::assertFalse($off->mayHaveBeenDone());

        $user = $this->refused(403, 'User is disabled');
        self::assertInstanceOf(AuthenticationException::class, $user);
        self::assertStringContainsString('غیرفعال', $user->hint);

        $right = $this->refused(403, 'Permission denied');
        self::assertInstanceOf(AuthenticationException::class, $right);
        self::assertSame(AuthenticationFailure::Scope, $right->failure, 'a user who is no admin');
    }

    /** wg-easy 14 takes the bare password in the header, and says only `error`: an old panel, not a wrong password. */
    public function testWgEasy14IsToldApart(): void
    {
        foreach (['Incorrect Password', 'Not Logged In'] as $said) {
            $failure = self::failure(fn() => $this->with(self::json(401, ['error' => $said]))->get('/api/admin/interface'));
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertTrue($failure->unavailable());
            self::assertStringContainsString('latest', $failure->hint);
            self::assertStringContainsString(WgEasyClient::FLOOR, $failure->hint);
        }
        self::assertInstanceOf(UnexpectedResponseException::class, self::failure(fn() => $this->with(self::json(401, ['error' => 'no']))->get('/api/client')), 'a gateway\'s own');
    }

    public function testAWriteFromAnotherAddressLeavesTheServerOutOfUse(): void
    {
        foreach ([['status' => 403, 'statusText' => 'Invalid request origin'], ['statusCode' => 403, 'statusMessage' => 'Invalid request origin', 'message' => '']] as $body) {
            $failure = self::failure(fn() => $this->with(self::json(403, $body))->post('/api/client', ['name' => 'a']));
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertStringContainsString('TRUSTED_PROXIES', $failure->hint);
            self::assertTrue($failure->unavailable());
            self::assertSame([false, false], [$failure->mayHaveBeenDone(), $failure->hidesAnothersClient()]);
        }
    }

    /** "Gone" is final to the shop: the panel's words for a client, whole. */
    public function testOnlyThePanelsWordsForAClientMeanNoSuchClient(): void
    {
        self::assertInstanceOf(NotFoundException::class, $this->refused(404, 'Client not found'));
        self::assertInstanceOf(NotFoundException::class, self::failure(fn() => $this->with(self::json(404, ['status' => 404, 'statusText' => 'Client not found', 'message' => 'Client not found']))->delete('/api/client/7')), 'as master says it');
        foreach (['Page not found: /api/client/7', 'Interface not found', 'Client not found in cache'] as $said) {
            $failure = $this->refused(404, $said);
            self::assertInstanceOf(UnexpectedResponseException::class, $failure, $said);
            self::assertStringContainsString(WgEasyClient::FLOOR, $failure->hint);
            self::assertStringNotContainsString('/api/client/7', $failure->getMessage());
        }
    }

    public function testARefusedWriteSaysWhatToChange(): void
    {
        foreach ([[422, 'Client is expired. Please update the expiration date first.', '/api/client/7/enable', 'تمدید'], [400, 'mtu must be at least 1024', '/api/client/7', 'فیلدی'], [400, 'name is required', '/api/client', 'چیزی ساخته نشد'], [500, 'Server Error', '/api/client', 'Server Allowed IPs'], [500, 'Server Error', '/api/client/7', 'Server Allowed IPs']] as [$status, $said, $path, $says]) {
            $failure = $this->refused($status, $said, 'POST', $path);
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertSame([$status, $said], [$failure->httpStatus, $failure->panelMessage]);
            self::assertStringContainsString($says, $failure->hint);
            self::assertSame($status === 500, $failure->mayHaveBeenDone(), 'the panel keeps a client before it hands it to WireGuard');
            self::assertFalse($failure->unavailable());
        }
        self::assertFalse($this->refused(500, 'Server Error')->mayHaveBeenDone(), 'a read');
        self::assertTrue(self::failure(fn() => $this->with(self::json(504, ['error' => 'gateway timeout', 'status' => 504]))->post('/api/client'))->mayHaveBeenDone(), 'a gateway\'s, not the panel\'s');
    }

    /** Master says 422 of an interface that is down as well, once it has kept the client, and of a full network. */
    public function testOnlyTheWordsForAnEndedClientAreARefusalOfAnotherWrite(): void
    {
        foreach (['The VPN interface is down. Correct the saved MTU or routing table in the admin panel.', 'Maximum number of clients reached for 10.8.0.0/24. Choose a larger IPv4 subnet.'] as $said) {
            $failure = $this->refused(422, $said, 'POST');
            self::assertInstanceOf(WgEasyApiException::class, $failure);
            self::assertTrue($failure->mayHaveBeenDone(), $said);
            self::assertStringNotContainsString('تمدید', $failure->hint);
        }
        self::assertFalse($this->refused(422, 'The VPN interface is down.')->mayHaveBeenDone(), 'a read');
    }

    public function testAnswersThatAreNotTheApiLeadToTheAddress(): void
    {
        foreach ([
            [new Response(200, ['Content-Type' => 'text/html'], '<!doctype html><title>wg-easy</title>'), 'آدرس پنل'],
            [new Response(302, ['Location' => 'https://vpn.test/login']), 'https'],
            [new Response(404, ['Content-Type' => 'text/html'], '<h1>404</h1>'), WgEasyClient::FLOOR],
            [self::json(404, ['detail' => 'Not Found']), 'آدرس پنل'],
        ] as [$answer, $says]) {
            $failure = self::failure(fn() => $this->with($answer)->get('/api/client'));
            self::assertInstanceOf(UnexpectedResponseException::class, $failure);
            self::assertStringContainsString($says, $failure->hint);
        }

        $this->panel->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $failure = self::failure(fn() => $this->client()->get('/api/client'));
        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame(ConnectionFailure::Timeout, $failure->failure);
    }

    public function testAFileIsGivenAsItCameAndAnythingElseIsNeverQuoted(): void
    {
        $file = "[Interface]\nPrivateKey = c2VjcmV0\n\n[Peer]\nEndpoint = vpn.test:51820";
        self::assertSame($file, $this->with(new Response(200, ['Content-Type' => 'application/octet-stream'], $file))->file('/api/client/7/configuration'));
        self::assertSame($file, $this->with(new Response(200, [], str_replace("\n", "\r\n", $file)))->file('/api/client/7/configuration'));

        foreach (["[Interface]\nPrivateKey = c2VjcmV0", '{"PrivateKey":"c2VjcmV0"}', '<html>[Interface] c2VjcmV0 [Peer]</html>', ''] as $other) {
            $failure = self::failure(fn() => $this->with(new Response(200, [], $other))->file('/api/client/7/configuration'), $other);
            self::assertInstanceOf(UnexpectedResponseException::class, $failure);
            self::assertStringNotContainsString('c2VjcmV0', $failure->getMessage() . $failure->excerpt);
        }
        self::assertInstanceOf(NotFoundException::class, self::failure(fn() => $this->with(self::json(404, ['statusCode' => 404, 'message' => 'Client not found']))->file('/api/client/7/configuration')));
    }

    public function testEveryHintIsPlainPersian(): void
    {
        $hints = ['tooOld()' => WgEasyApiException::tooOld(WgEasyClient::FLOOR)->hint];
        foreach ([WgEasyApiException::class, WgEasyClient::class] as $class) {
            foreach ((new \ReflectionClass($class))->getReflectionConstants() as $constant) {
                if (str_starts_with($constant->getName(), 'HINT_')) {
                    $hints[$class . '::' . $constant->getName()] = $constant->getValue();
                }
            }
        }
        self::assertGreaterThanOrEqual(21, count($hints), 'each class\'s hints, private ones too');

        foreach ($hints as $name => $hint) {
            self::assertIsString($hint, $name);
            self::assertNotSame('', $hint, $name);
            self::assertPlainPersian($hint, $name);
            // A placeholder (%d, %1$s) stands for a number or a version.
            self::assertLatinSetApart((string) preg_replace('/%(\d\$)?[ds]/', '1', $hint), $name);
        }
    }

    /** What a call answered with a refusal in the panel's own shape throws. */
    private function refused(int $status, string $said, string $method = 'GET', string $path = '/api/client/7'): ProviderException
    {
        $client = $this->with(self::json($status, ['error' => true, 'url' => 'https://vpn.test' . $path, 'statusCode' => $status, 'statusMessage' => $said, 'message' => $said]));

        return self::failure(static fn() => $method === 'GET' ? $client->get($path) : $client->post($path), $said);
    }

    private function with(Response $answer): WgEasyClient
    {
        $this->panel->raw($answer);

        return $this->client();
    }

    private function client(string $address = 'https://vpn.test', string $password = 'p:w پ'): WgEasyClient
    {
        return new WgEasyClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection($address), new PanelCredentials(AuthMode::Password, username: 'admin', password: $password));
    }

    /** @param array<mixed> $body */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

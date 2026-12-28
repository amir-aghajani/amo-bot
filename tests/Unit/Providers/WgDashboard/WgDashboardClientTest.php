<?php

declare(strict_types=1);

namespace Tests\Unit\Providers\WgDashboard;

use App\Modules\Providers\Drivers\WgDashboard\Unsellable;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardApiException;
use App\Modules\Providers\Drivers\WgDashboard\WgDashboardClient;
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
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\CatchesPanelFailures;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;
use Tests\Support\PlainPersian;

/**
 * The WGDashboard transport: an API key in its own header on every call, the panel's envelope, and every way the panel,
 * or something in front of it, can answer, as a typed failure — most of its refusals an HTTP 200 —, each with what the
 * owner changes there.
 */
final class WgDashboardClientTest extends TestCase
{
    use CatchesPanelFailures;
    use PlainPersian;

    private FakePanel $panel;

    protected function setUp(): void
    {
        $this->panel = new FakePanel();
        Carbon::setTestNow('2026-12-28 12:00:00 UTC');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
    }

    public function testTheKeyGoesInItsHeaderWithEveryCallUnderThePanelsPrefix(): void
    {
        $this->panel->raw(self::said(true, ['a' => 1]), self::said(true, 'v4.3.5'), self::said(true, null), self::said(true, []));
        $client = $this->client();

        self::assertSame(['a' => 1], $client->get('/api/downloadPeer/wg0', ['id' => 'a+b/c=']));
        self::assertSame('v4.3.5', $client->post('/api/restrictPeers/wg0', ['peers' => ['a']]));
        self::assertNull($client->put('/api/PeerScheduleJob', ['JobID' => 'j']));
        self::assertSame([], $client->delete('/api/PeerScheduleJob', ['JobID' => 'j']));

        self::assertSame(['GET /wgd/api/downloadPeer/wg0', 'POST /wgd/api/restrictPeers/wg0', 'PUT /wgd/api/PeerScheduleJob', 'DELETE /wgd/api/PeerScheduleJob'], $this->panel->calls());
        self::assertSame('id=a%2Bb%2Fc%3D', $this->panel->request(0)->getUri()->getQuery());
        self::assertSame([['peers' => ['a']], ['JobID' => 'j'], ['JobID' => 'j']], [$this->panel->params(1), $this->panel->params(2), $this->panel->params(3)]);
        foreach ($this->panel->history as $entry) {
            self::assertSame([FakeDashboard::KEY, 'application/json'], [$entry['request']->getHeaderLine('wg-dashboard-apikey'), $entry['request']->getHeaderLine('Accept')]);
            self::assertSame([false, 12.0], [$entry['options']['allow_redirects'], $entry['options']['timeout']]);
        }
    }

    public function testAKeyThatIsNotThereIsSaidSoBeforeAnyCall(): void
    {
        $failure = self::failure(fn() => $this->client('')->post('/api/restrictPeers/wg0', []));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Missing, $failure->failure);
        self::assertFalse($failure->mayHaveBeenDone());
        self::assertSame([], $this->panel->calls());
    }

    public function testAKeyRefusedAndKeysSwitchedOffEachSayWhatToDo(): void
    {
        foreach (['API Key does not exist' => 'کلید تازه', 'Unauthorized access.' => 'خاموش است'] as $said => $says) {
            $failure = $this->answered(self::said(false, null, $said, 401), 'POST');
            self::assertInstanceOf(AuthenticationException::class, $failure);
            self::assertSame([AuthenticationFailure::Token, $said, false], [$failure->failure, $failure->panelMessage, $failure->mayHaveBeenDone()]);
            self::assertStringContainsString($says, $failure->hint);
            self::assertTrue($failure->unavailable());
        }
    }

    public function testARefusalIsOneWhateverItsStatusAndSaysWhatToChange(): void
    {
        $refusals = [
            [200, 'Allowed IPs entry format is incorrect', 'Address'],
            [200, 'No more available IP can assign', 'Address'],
            [200, 'Configuration does not exist', 'اینباندهای این سرور'],
            [404, 'Configuration does not exist', 'اینباندهای این سرور'],
            [200, 'Please provide configuration name', 'اینباندهای این سرور'],
            [404, 'Peer does not exist', ''],
            [409, 'Job already exists', ''],
            [200, 'MTU format is not correct', '1460'],
            [200, 'Endpoint Allowed IPs format is incorrect', '0.0.0.0/0'],
            [200, 'Allowed IP 10.8.0.2/32 already taken by another peer', ''],
        ];
        foreach ($refusals as [$status, $said, $says]) {
            $failure = $this->answered(self::said(false, null, $said, $status), 'POST');
            self::assertInstanceOf(WgDashboardApiException::class, $failure);
            self::assertSame([$status, $said, false, false, false], [$failure->httpStatus, $failure->panelMessage, $failure->mayHaveBeenDone(), $failure->unavailable(), $failure->hidesAnothersClient()], $said);
            $says === '' ? self::assertSame('', $failure->hint) : self::assertStringContainsString($says, $failure->hint, $said);
        }
        self::assertTrue(WgDashboardApiException::refused('DELETE', '/api/PeerScheduleJob', 200, 'Job does not exist')->saysNoJob());
        self::assertFalse(WgDashboardApiException::refused('DELETE', '/api/PeerScheduleJob', 200, 'Peer does not exist')->saysNoJob());
    }

    /** The panel undoes nothing of a write that broke off within it, whatever status it says so with. */
    public function testAWriteThatBrokeOffWithinThePanelMayBeDone(): void
    {
        foreach (['Internal server error', 'Add peers failed.', 'Failed to save configuration through WireGuard'] as $said) {
            $failure = $this->answered(self::said(false, null, $said), 'POST');
            self::assertInstanceOf(WgDashboardApiException::class, $failure);
            self::assertTrue($failure->mayHaveBeenDone(), $said);
            self::assertTrue($failure->brokeOff());
            self::assertNotSame('', $failure->hint);
            self::assertFalse($this->answered(self::said(false, null, $said))->mayHaveBeenDone(), 'a read');
        }

        // Flask's page is the panel's own fault: the address is right, and the server not out of reach.
        $failure = $this->answered(FakeDashboard::fault(), 'POST');
        self::assertInstanceOf(WgDashboardApiException::class, $failure);
        self::assertSame([500, true, false], [$failure->httpStatus, $failure->mayHaveBeenDone(), $failure->unavailable()]);
        self::assertFalse($this->answered(FakeDashboard::fault())->mayHaveBeenDone());
    }

    public function testAnswersThatAreNotTheApiAreUnexpectedAndLeadToTheAddress(): void
    {
        $cases = [
            [new Response(200, ['Content-Type' => 'text/html'], '<!doctype html><title>WGDashboard</title>'), 'پیشوند'],
            [new Response(308, ['Location' => 'https://vpn.test:10086/wgd/']), 'https'],
            [new Response(404, ['Content-Type' => 'text/html'], '<!doctype html><title>404 Not Found</title>'), 'پیشوند'],
            [self::json(200, ['status' => 'ok', 'data' => []]), 'پیشوند'],
            [self::json(200, ['success' => true, 'obj' => null]), 'پیشوند'],
        ];
        foreach ($cases as [$answer, $says]) {
            $failure = $this->answered($answer);
            self::assertInstanceOf(UnexpectedResponseException::class, $failure);
            self::assertStringContainsString($says, $failure->hint);
        }

        $this->panel = new FakePanel();
        $this->panel->refuse(PanelFailures::curl(PanelFailures::TIMEOUT));
        $failure = self::failure(fn() => $this->client()->get('/api/handshake'));
        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertSame(ConnectionFailure::Timeout, $failure->failure);
    }

    /** The envelope is the panel's verdict: a success without it says nothing of the write. */
    public function testAWriteAnsweredWithoutTheEnvelopeMayBeDone(): void
    {
        foreach ([new Response(200), self::json(200, true), self::json(200, ['ok' => true]), new Response(200, ['Content-Type' => 'application/json'], '{"status": tr')] as $answer) {
            self::assertTrue($this->answered($answer, 'POST')->mayHaveBeenDone());
            self::assertFalse($this->answered($answer)->mayHaveBeenDone(), 'a read');
        }
    }

    public function testAnAnswersMomentIsItsOwnDateElseTheShops(): void
    {
        $this->panel->raw(self::said(true, 1)->withHeader('Date', 'Mon, 28 Dec 2026 11:30:05 GMT'), self::said(true, 1)->withHeader('Date', 'yesterday'), self::said(true, 1));
        $client = $this->client();
        $now = Carbon::now()->getTimestamp();
        self::assertSame($now, $client->answeredAt());
        foreach ([$now - 1795, $now, $now] as $moment) {
            $client->get('/api/handshake');
            self::assertSame($moment, $client->answeredAt());
        }
    }

    public function testNoFailureQuotesTheKeyOrAPeersKeys(): void
    {
        $answers = [
            self::said(false, null, 'bad header ' . FakeDashboard::KEY),
            new Response(502, ['Content-Type' => 'text/html'], '<p>wg-dashboard-apikey: ' . FakeDashboard::KEY . '</p>'),
            self::json(200, ['private_key' => FakeDashboard::KEY]),
            new Response(200, ['Content-Type' => 'application/json'], '{"status": true, "data": [{"private_key": "' . FakeDashboard::KEY),
        ];
        foreach ($answers as $answer) {
            $failure = $this->answered($answer);
            self::assertStringNotContainsString(FakeDashboard::KEY, $failure->getMessage() . ($failure instanceof UnexpectedResponseException ? $failure->excerpt : ''));
        }
        $failure = WgDashboardApiException::tooOld("v4.2 <b>{$this->long()}</b>", WgDashboardClient::FLOOR);
        self::assertLessThan(150, mb_strlen($failure->getMessage()), 'a version is a few numbers');
    }

    public function testEveryHintIsPlainPersian(): void
    {
        $hints = [];
        foreach ([WgDashboardApiException::class, WgDashboardClient::class] as $class) {
            foreach ((new \ReflectionClass($class))->getReflectionConstants() as $constant) {
                if (str_starts_with($constant->getName(), 'HINT_')) {
                    $hints[$class . '::' . $constant->getName()] = $constant->getValue();
                }
            }
        }
        foreach (Unsellable::cases() as $why) {
            $hints["{$why->name}'s hint"] = $why->hint();
            $hints["{$why->name}'s label"] = $why->label();
        }
        foreach (['v4.3.4', ''] as $version) {
            $hints["tooOld({$version})"] = WgDashboardApiException::tooOld($version, WgDashboardClient::FLOOR)->hint;
        }

        $hints['notLoaded(), one'] = $one = WgDashboardApiException::notLoaded(['wg0'])->hint;
        $hints['notLoaded(), several'] = $several = WgDashboardApiException::notLoaded(['wg0', 'wg1'])->hint;
        self::assertStringStartsWith("تونل \u{2068}wg0\u{2069} الان در فهرست \u{2068}WGDashboard\u{2069} نیست؛ ", $one);
        self::assertStringEndsWith('تا فروشگاه نام تازه را بشناسد.', $one);
        self::assertStringStartsWith("این تونل‌ها در فهرست \u{2068}WGDashboard\u{2069} نیستند: \u{2068}wg0\u{2069}، \u{2068}wg1\u{2069}. ", $several);
        self::assertStringEndsWith('تا فروشگاه نام‌های تازه را بشناسد.', $several);

        self::assertGreaterThanOrEqual(18, count($hints), 'each class\'s hints, private ones too');
        foreach ($hints as $name => $hint) {
            self::assertIsString($hint, $name);
            self::assertNotSame('', $hint, $name);
            self::assertPlainPersian($hint, $name);
            self::assertLatinSetApart($hint, $name);
        }
    }

    private function long(): string
    {
        return str_repeat('9.', 200);
    }

    private function answered(Response $answer, string $method = 'GET'): ProviderException
    {
        $this->panel = new FakePanel();
        $this->panel->raw($answer);
        $client = $this->client();

        return self::failure(static fn() => $method === 'GET' ? $client->get('/api/getWireguardConfigurations') : $client->post('/api/addPeers/wg0', ['name' => 'amir_1']), (string) $answer->getBody());
    }

    private function client(string $key = FakeDashboard::KEY): WgDashboardClient
    {
        return new WgDashboardClient(new PanelHttp($this->panel->client(), new NullLogger()), new PanelConnection('https://vpn.test:10086/wgd', timeout: 12, secrets: [FakeDashboard::KEY]), new PanelCredentials(AuthMode::Token, token: $key));
    }

    private static function said(bool $status, mixed $data, ?string $message = null, int $http = 200): Response
    {
        return self::json($http, ['status' => $status, 'message' => $message, 'data' => $data]);
    }

    private static function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\Support\PanelFailures;

/**
 * A request to a panel through its SOCKS5 proxy: the proxy is the request's own option, and a transport failure is
 * named where it happened — a connection that could not be made is the proxy's (cURL connects to nothing else), a
 * timeout once connected or a certificate is the panel's — with no address or login of the proxy in what is said.
 */
final class PanelHttpTest extends TestCase
{
    private const PANEL = 'https://panel.test:2053/abc';

    private const PROXY = 'socks5h://shop:s3cret%40pw@proxy.example.com:1080';

    public function testTheProxyGoesWithTheRequest(): void
    {
        $panel = new FakePanel();
        $panel->ok(null, null);
        $http = new PanelHttp($panel->client(), new NullLogger());

        $http->send(new PanelConnection(self::PANEL, proxy: self::PROXY), 'GET', '/panel/api/server/status');
        $http->send(new PanelConnection(self::PANEL), 'GET', '/panel/api/server/status');

        self::assertSame(self::PROXY, $panel->options(0)['proxy'] ?? null);
        self::assertArrayNotHasKey('proxy', $panel->options(1), 'a panel without one is reached directly');
    }

    public function testAFailureAtTheProxyIsTheProxys(): void
    {
        foreach ([
            'its name' => 'cURL error 5: Could not resolve proxy: proxy.example.com (see https://curl.se/libcurl/c/libcurl-errors.html) for https://panel.test:2053/abc/panel/api/server/status',
            // cURL 8 looks a SOCKS proxy's name up as the host it connects to: 6, never the panel's (socks5h).
            'its name, said by cURL 8' => 'cURL error 6: Could not resolve host: proxy.example.com (see https://curl.se/libcurl/c/libcurl-errors.html) for https://panel.test:2053/abc/x',
            'its login' => 'cURL error 97: User was rejected by the SOCKS5 server (1 1).',
            'no way to the panel' => "cURL error 97: Can't complete SOCKS5 connection to panel.test. (4)",
            'an older cURL\'s handshake' => "cURL error 7: Can't complete SOCKS5 connection to panel.test. (5)",
            'its port closed' => "cURL error 7: Failed to connect to proxy.example.com port 1080 after 3 ms: Couldn't connect to server",
            'no answer while connecting' => 'cURL error 28: Connection timed out after 10001 milliseconds',
            'none while connecting, said by cURL 8' => 'cURL error 28: Failed to connect to proxy.example.com port 1080 after 10002 ms: Timeout was reached',
        ] as $case => $message) {
            self::assertSame(ConnectionFailure::Proxy, $this->failure($message, proxied: true)->failure, $case);
        }

        self::assertTrue(ConnectionFailure::Proxy->beforeRequest(), 'a write that never got past the proxy did not happen');
        self::assertSame('cURL error 5: Could not resolve proxy: proxy.example.com', $this->failure('cURL error 5: Could not resolve proxy: proxy.example.com (see https://curl.se/libcurl/c/libcurl-errors.html) for https://panel.test:2053/abc/x', proxied: true)->detail);
    }

    public function testWhatHappensPastTheProxyIsThePanels(): void
    {
        self::assertSame(ConnectionFailure::Timeout, $this->failure('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received', proxied: true)->failure, 'connected, then slow: the panel');
        self::assertSame(ConnectionFailure::Tls, $this->failure('cURL error 60: SSL certificate problem: self-signed certificate', proxied: true)->failure, 'its certificate');
        self::assertSame(ConnectionFailure::Refused, $this->failure('cURL error 7: Failed to connect to panel.test port 2053 after 21 ms: Connection refused', proxied: false)->failure, 'without a proxy, a closed port is the panel\'s');
        self::assertSame(ConnectionFailure::Timeout, $this->failure('cURL error 28: Connection timed out after 10001 milliseconds', proxied: false)->failure);
        self::assertSame(ConnectionFailure::Dns, $this->failure('cURL error 6: Could not resolve host: panel.test', proxied: false)->failure, 'without a proxy, a name not found is the panel\'s');
    }

    public function testNoProxyAddressOrLoginIsEverSaid(): void
    {
        $failure = $this->failure('cURL error 97: proxy socks5h://shop:s3cret%40pw@proxy.example.com:1080 refused the login', proxied: true);

        self::assertSame('cURL error 97: proxy [address] refused the login', $failure->detail);
        self::assertStringNotContainsString('s3cret', $failure->getMessage());
        self::assertStringNotContainsString('shop:', $failure->getMessage());
    }

    /**
     * An answer past ANSWER_MOST is never read: cURL stops it as soon as the size it announces or what came of it passes
     * the cap (the progress callback says so), and a transport that cannot stop it has it refused once it came — by its
     * Content-Length, or by what it holds. Up to the cap it is read as any other.
     */
    public function testAnAnswerPastTheCapIsRefusedBeforeItIsRead(): void
    {
        $most = PanelHttp::ANSWER_MOST;
        $panel = new FakePanel();
        $panel->raw(
            new Response(200, ['Content-Length' => (string) $most], 'ok'),
            new Response(200, ['Content-Length' => (string) ($most + 1)], '{}'),
            new Response(200, [], FnStream::decorate(Utils::streamFor('{}'), ['getSize' => static fn(): int => $most + 1])),
        );
        $http = new PanelHttp($panel->client(), new NullLogger(), $most);

        self::assertSame('ok', (string) $http->send(new PanelConnection(self::PANEL), 'GET', '/panel/api/inbounds/list')->getBody(), 'up to the cap');
        $progress = $panel->options(0)['progress'] ?? null;
        self::assertIsCallable($progress);
        self::assertFalse($progress($most, $most, 0, 0), 'at the cap: on');
        self::assertTrue($progress($most + 1, 0, 0, 0), 'an announced size past it stops cURL at once');
        self::assertTrue($progress(0, $most + 1, 0, 0), 'and so does an answer that brings more than it, announced or not');

        foreach (['its Content-Length', 'what it holds'] as $case) {
            try {
                $http->send(new PanelConnection(self::PANEL), 'GET', '/panel/api/inbounds/list');
                self::fail("{$case}: past the cap");
            } catch (ResponseTooLargeException $e) {
                self::assertSame($most, $e->most, $case);
                self::assertTrue($e->mayHaveBeenDone(), "{$case}: an answer came, the write it followed may be done");
            }
        }
    }

    /**
     * The cap leaves the host the memory to decode what it lets through: a list of small rows, the shape that takes most
     * for its size, read at the cap on the least memory_limit the shop asks for.
     */
    public function testTheCapFitsTheMemoryLeft(): void
    {
        $mib = 1024 * 1024;
        self::assertSame(PanelHttp::ANSWER_MOST, PanelHttp::most(-1, 900 * $mib), 'no limit');
        self::assertSame(PanelHttp::ANSWER_MOST, PanelHttp::most(2048 * $mib, 20 * $mib), 'never more than that');
        self::assertSame($mib, PanelHttp::most(64 * $mib, 64 * $mib), 'any one client\'s answer, however little is left');

        [$limit, $used] = [64 * $mib, 16 * $mib];
        $most = PanelHttp::most($limit, $used);
        self::assertGreaterThan(3 * $mib, $most, 'some thousands of clients');
        $row = '{"id":10001,"email":"ali_10001","enable":true,"totalGB":0,"expiryTime":0,"limitIp":0,"tgId":0,"subId":"abcdefghijklmnop","traffic":{"up":0,"down":0,"lastOnline":0},"inboundIds":[1]}';
        $body = '[' . implode(',', array_fill(0, intdiv($most, strlen($row) + 1), $row)) . ']';
        $before = memory_get_usage();
        $rows = json_decode($body, true);
        self::assertIsArray($rows);
        self::assertLessThan($limit - $used, memory_get_usage() - $before + strlen($body), 'the text and its rows');
    }

    public function testThePagesStartIsMaskedBeforeItIsCutAndNothingThatBeginsAsJsonIsQuoted(): void
    {
        $hide = static fn(string $text): string => str_replace('customers-token', '…', $text);
        foreach (range(186, 199) as $before) {
            self::assertStringNotContainsString('cust', PanelHttp::excerpt('<p>' . str_repeat('x', $before) . ' customers-token</p>', $hide), "a cut {$before} characters in");
        }
        // A long page is read to a size first: the word that cut went through is left out.
        foreach (range(1, 14) as $kept) {
            $page = str_repeat(' ', 256 * 1024 - $kept) . 'customers-token';
            self::assertSame('', PanelHttp::excerpt($page, $hide), "{$kept} characters of it read");
        }

        foreach (['{"token":"abc', '["abc', '"abc', "\xEF\xBB\xBF{\"token\":\"abc", "  \n{\"token\":\"abc"] as $json) {
            self::assertSame('', PanelHttp::excerpt($json), $json);
        }
        self::assertSame('404 page not found', PanelHttp::excerpt("404 page\n not found"));
    }

    /** A customer's secret in a call's path or query goes to the panel as it is, and into no failure of the call. */
    public function testWhatACallCarriesOfACustomersIsMaskedInItsFailuresAlone(): void
    {
        $panel = new FakePanel();
        $panel->raw(new Response(200, [], 'ok'), new Response(200, [], 'ok'));
        $http = new PanelHttp($panel->client(), new NullLogger());

        $http->send(new PanelConnection(self::PANEL), 'GET', '/links/kq3xj8vr2mn9pl4w', [PanelHttp::CARRIES => ['kq3xj8vr2mn9pl4w']]);
        self::assertSame('/abc/links/kq3xj8vr2mn9pl4w', $panel->request(0)->getUri()->getPath());
        self::assertArrayNotHasKey(PanelHttp::CARRIES, $panel->options(0), 'no option of Guzzle\'s');
        self::assertStringNotContainsString('kq3xj8vr2mn9pl4w', (new ProviderException('GET /links/kq3xj8vr2mn9pl4w failed'))->getMessage());

        $http->send(new PanelConnection(self::PANEL), 'GET', '/status');
        self::assertSame('kq3xj8vr2mn9pl4w', (new ProviderException('kq3xj8vr2mn9pl4w'))->getMessage(), 'the next call carries none');
    }

    public function testATransferCurlStoppedPastTheCapIsSaidAsThatNotAsAnUnreachablePanel(): void
    {
        $transport = static function (RequestInterface $request, array $options): RejectedPromise {
            $options['progress'](PanelHttp::ANSWER_MOST + 1, 1024, 0, 0);

            return new RejectedPromise(new RequestException('The transfer was aborted by the progress callback', $request));
        };
        $http = new PanelHttp(new Client(['handler' => HandlerStack::create($transport)]), new NullLogger());

        $this->expectException(ResponseTooLargeException::class);
        $http->send(new PanelConnection(self::PANEL), 'GET', '/panel/api/inbounds/list');
    }

    private function failure(string $message, bool $proxied): ConnectionException
    {
        $panel = new FakePanel();
        $panel->refuse(PanelFailures::curl($message));

        try {
            (new PanelHttp($panel->client(), new NullLogger()))->send(new PanelConnection(self::PANEL, proxy: $proxied ? self::PROXY : null), 'GET', '/panel/api/server/status');
        } catch (ConnectionException $e) {
            return $e;
        }

        self::fail("expected a ConnectionException for: {$message}");
    }
}

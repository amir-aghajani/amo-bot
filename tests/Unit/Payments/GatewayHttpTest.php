<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Contracts\OnlineGateway;
use App\Modules\Payments\Drivers\AqayePardakht\AqayePardakhtGateway;
use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Drivers\Vandar\VandarGateway;
use App\Modules\Payments\Drivers\Zarinpal\ZarinpalGateway;
use App\Modules\Payments\Drivers\Zibal\ZibalGateway;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Tests\Support\FakePanel;
use Tests\TestCase;

/**
 * A gateway's answer is read up to GatewayHttp::ANSWER_MOST: cURL stops one past it as soon as its size or what came of
 * it passes the cap, and a transport that cannot stop it has it refused once it came — the gateway out of reach, its
 * answer never read. What it says is read alike for every driver: a code, an id, and a server's error never as its word.
 */
final class GatewayHttpTest extends TestCase
{
    private const API = 'https://gateway.test/api/v1/invoice';

    /**
     * The application booted before any test builds a Payment: a model first built before Eloquent has its event
     * dispatcher boots without its listeners (BelongsToBot's `creating`) for the whole process — every later test's
     * new rows would lose their shop.
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->app();
    }

    public function testACodeAndAnIdAreReadAsTextOrANumber(): void
    {
        self::assertSame([100, -10, 0, 201], array_map(GatewayHttp::code(...), [100, '-10', '0', ' 201 ']));
        self::assertSame([null, null, null, null], array_map(GatewayHttp::code(...), ['', '1.0', 1.0, true]));

        $reference = static fn(mixed $value): ?string => GatewayHttp::id($value, GatewayHttp::REFERENCE);
        self::assertSame(['201', '0141196584609'], array_map($reference, [201, '0141196584609']));
        self::assertSame([null, null, null, null], array_map($reference, [0, '', "12\n", str_repeat('9', 300)]), 'nothing payments.reference could not keep');
    }

    /** The key a gateway was sent is out of what it says back, as it is, in a URL, in JSON, in HTML or in base64 — its public test one is no secret. */
    public function testTheCredentialAGatewayWasSentIsMaskedInItsWords(): void
    {
        $sent = static function (array $options, array $headers): void {
            GatewayHttp::call(new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], '{}')]))]), 'Gateway', 'POST', self::API, $options, $headers);
        };
        $key = 'sk/live+"7c41&e9a2';
        foreach ([[['json' => ['api_key' => $key]], []], [['form_params' => ['api' => $key]], []], [[], ['Authorization' => "Bearer {$key}"]], [[], ['X-API-Key' => $key]], [[], ['Crypto-Pay-API-Token' => $key]]] as [$options, $headers]) {
            $sent($options, $headers);
            foreach ([$key, strtoupper($key), rawurlencode($key), urlencode($key), trim((string) json_encode($key), '"'), htmlspecialchars($key), base64_encode($key)] as $written) {
                self::assertSame('bad key ••••, try another', GatewayHttp::said("bad key {$written}, try another"));
                self::assertSame('bad key ••••, try another', (new GatewayUnavailableException("bad key {$written}, try another"))->detail);
            }
        }

        $sent(['json' => ['merchant' => 'zibal', 'amount' => 500000]], []);
        self::assertSame('Zibal knows no such track id of 500000', GatewayHttp::said('Zibal knows no such track id of 500000'));
    }

    /** A key that is part of the address, named by the caller, is out of what is said too — the client's own words of a failed call among them. */
    public function testACredentialInTheAddressIsMaskedWhenItsCallerNamesIt(): void
    {
        $key = 'node-key-7c41e9a2';
        $url = "https://node.example.com/v1/{$key}";
        $unreachable = new MockHandler([new ConnectException("cURL error 6: Could not resolve host for {$url}", new Request('POST', $url))]);

        try {
            GatewayHttp::call(new Client(['handler' => HandlerStack::create($unreachable)]), 'The node', 'POST', $url, [], [], [$key]);
            self::fail('A node out of reach answers nothing.');
        } catch (GatewayUnavailableException $e) {
            self::assertSame('The node is out of reach: cURL error 6: Could not resolve host for https://node.example.com/v1/••••', $e->detail);
            self::assertFalse($e->oversized, 'out of reach is not an answer too large to read');
        }
        self::assertSame('no such key ••••', GatewayHttp::said("no such key {$key}"));
    }

    /** An address no request can be made of (a port no address has) is out of reach too, and what the client says of it masked: it quotes the address whole. */
    public function testAnAddressTheClientCannotAskIsOutOfReachWithItsKeyMasked(): void
    {
        $key = 'node-key-7c41e9a2';
        $answers = new MockHandler([new Response(200, [], '{}')]);

        try {
            GatewayHttp::call(new Client(['handler' => HandlerStack::create($answers)]), 'The node', 'POST', "https://node.example.com:99999/v1/{$key}", [], [], [$key]);
            self::fail('No request is made of such an address.');
        } catch (GatewayUnavailableException $e) {
            self::assertStringStartsWith('The node is out of reach: ', $e->detail);
            self::assertStringNotContainsString($key, $e->detail);
            self::assertStringContainsString('••••', $e->detail);
        }
        self::assertCount(1, $answers, 'nothing was sent');
    }

    /** A server's error whose body says "paid" — or "unknown", "expired" — settles and closes nothing: it is asked again. */
    public function testAServersErrorIsNeverAGatewaysWord(): void
    {
        $encrypter = new Encrypter(str_repeat('k', 32));
        $inquired = new Response(200, [], '{"data":{"status":"PAID","code":100}}');
        $track = ['track_id' => 77, 'amount' => 500000, 'sandbox' => false];
        $token = ['token' => 'abcd1234', 'amount' => 500000, 'order' => 'amo-1-abc'];
        $authority = ['authority' => 'A00000000000001', 'amount' => 500000, 'sandbox' => false];
        $zarinpal = static fn(ClientInterface $http): OnlineGateway => new ZarinpalGateway('merchant', false, $http, $encrypter);
        $zibal = static fn(ClientInterface $http): OnlineGateway => new ZibalGateway('merchant', false, $http, $encrypter);
        $vandar = static fn(ClientInterface $http): OnlineGateway => new VandarGateway('api-key', $http, new NullLogger());
        $cases = [
            'AqayePardakht' => [static fn(ClientInterface $http): OnlineGateway => new AqayePardakhtGateway('live-pin', $http), ['transid' => 'ABC12', 'amount' => 50000, 'sandbox' => false], [new Response(500, [], '{"status":"success","code":"1"}')]],
            'Zarinpal, inquiry' => [$zarinpal, $authority, [new Response(502, [], '{"data":[],"errors":{"code":-54}}')]],
            'Zarinpal, verify' => [$zarinpal, $authority, [$inquired, new Response(502, [], '{"data":{"code":100,"ref_id":201}}')]],
            'Zibal, inquiry' => [$zibal, $track, [new Response(500, [], '{"result":203}')]],
            'Zibal, verify' => [$zibal, $track, [new Response(200, [], '{"result":100,"status":2,"amount":500000}'), new Response(500, [], '{"result":100,"amount":500000}')]],
            'Vandar, transaction' => [$vandar, $token, [new Response(500, [], '{"status":1,"code":2,"amount":500000}')]],
            'Vandar, verify' => [$vandar, $token, [new Response(200, [], '{"status":1,"code":1,"amount":500000}'), new Response(500, [], '{"status":1,"amount":500000}')]],
        ];

        foreach ($cases as $case => [$gateway, $invoice, $answers]) {
            $panel = new FakePanel();
            $panel->raw(...$answers);
            try {
                $verdict = $gateway($panel->client())->check((new Payment())->forceFill(['id' => 1, 'amount' => '50000.00', 'invoice' => $invoice]));
                self::fail("{$case}: taken for {$verdict->state->value}");
            } catch (GatewayUnavailableException $e) {
                self::assertFalse($e->held, "{$case}: asked again, never held");
            }
        }
    }

    public function testAnAnswerPastTheCapIsNeverRead(): void
    {
        $most = GatewayHttp::ANSWER_MOST;
        $gateway = new FakePanel();
        $gateway->raw(
            new Response(200, ['Content-Length' => '13'], '{"status":"1"}'),
            new Response(200, ['Content-Length' => (string) ($most + 1)], '{}'),
            new Response(200, [], FnStream::decorate(Utils::streamFor('{}'), ['getSize' => static fn(): int => $most + 1])),
        );

        self::assertSame([200, ['status' => '1']], GatewayHttp::call($gateway->client(), 'Pay', 'POST', self::API));
        $progress = $gateway->options(0)['progress'] ?? null;
        self::assertIsCallable($progress);
        self::assertFalse($progress($most, $most, 0, 0), 'at the cap: on');
        self::assertTrue($progress($most + 1, 0, 0, 0), 'an announced size past it stops cURL at once');
        self::assertTrue($progress(0, $most + 1, 0, 0), 'and so does an answer that brings more than it');

        foreach (['its Content-Length', 'what it holds'] as $case) {
            try {
                GatewayHttp::call($gateway->client(), 'Pay', 'POST', self::API);
                self::fail("{$case}: past the cap");
            } catch (GatewayUnavailableException $e) {
                self::assertSame('Pay answered more than 1024 KiB; the answer was not read', $e->detail, $case);
                self::assertTrue($e->oversized, "{$case}: said so, for a caller that can ask for less at a time");
            }
        }
    }

    public function testATransferCurlStoppedPastTheCapIsSaidAsThat(): void
    {
        foreach (['call', 'text'] as $read) {
            $transport = static function (RequestInterface $request, array $options): RejectedPromise {
                $options['progress'](GatewayHttp::ANSWER_MOST + 1, 1024, 0, 0);

                return new RejectedPromise(new RequestException('The transfer was aborted by the progress callback', $request));
            };

            try {
                GatewayHttp::$read(new Client(['handler' => HandlerStack::create($transport)]), 'Pay', 'GET', self::API);
                self::fail("{$read}(): past the cap");
            } catch (GatewayUnavailableException $e) {
                self::assertStringContainsString('answered more than 1024 KiB', $e->detail, $read);
                self::assertTrue($e->oversized, $read);
            }
        }
    }

    /**
     * A credential's fingerprint (Contracts\CredentialBound) is one keyed hash for every gateway: 16 hex, the same for
     * the same credential, another for another; none for no credential or no shop key — and a payment kept without one,
     * or none to compare with now, is never told apart (asked as before).
     */
    public function testACredentialsFingerprintIsOneKeyedHashAndNoneForNothing(): void
    {
        $encrypter = new Encrypter(str_repeat('k', 32));
        $print = GatewayHttp::fingerprint($encrypter, 'merchant-one');
        self::assertIsString($print);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $print);
        self::assertSame($print, GatewayHttp::fingerprint($encrypter, 'merchant-one'));
        self::assertNotSame($print, GatewayHttp::fingerprint($encrypter, 'merchant-two'));
        self::assertNotSame($print, GatewayHttp::fingerprint(new Encrypter(str_repeat('j', 32)), 'merchant-one'), 'keyed: another shop key, another fingerprint');
        self::assertSame([null, null], [GatewayHttp::fingerprint($encrypter, ''), GatewayHttp::fingerprint(new Encrypter(''), 'merchant-one')]);

        $kept = (new Payment())->forceFill(['invoice' => [CredentialBound::PRINT => $print]]);
        self::assertSame([false, true, false], [GatewayHttp::otherCredential($kept, $print), GatewayHttp::otherCredential($kept, GatewayHttp::fingerprint($encrypter, 'merchant-two')), GatewayHttp::otherCredential($kept, null)]);
        self::assertFalse(GatewayHttp::otherCredential((new Payment())->forceFill(['invoice' => ['sandbox' => false]]), $print), 'kept without one');
    }

    /**
     * A gateway that answers in bare text (BitPay.ir) is read alike — its status and its words, trimmed of white space
     * and a byte-order mark, an error status read like any other — up to the same cap.
     */
    public function testATextAnswerIsReadUpToTheCapTrimmed(): void
    {
        $most = GatewayHttp::ANSWER_MOST;
        $gateway = new FakePanel();
        $gateway->raw(
            new Response(200, [], "\xEF\xBB\xBF 1250\r\n"),
            new Response(502, [], '<html>Bad Gateway</html>'),
            new Response(200, ['Content-Length' => (string) ($most + 1)], '1'),
            new Response(200, [], FnStream::decorate(Utils::streamFor('1'), ['getSize' => static fn(): int => $most + 1])),
        );

        self::assertSame([200, '1250'], GatewayHttp::text($gateway->client(), 'Pay', 'POST', self::API, ['form_params' => ['api' => 'k']]));
        self::assertSame([502, '<html>Bad Gateway</html>'], GatewayHttp::text($gateway->client(), 'Pay', 'POST', self::API));
        $options = $gateway->options(0);
        self::assertFalse($options['allow_redirects'] ?? null, 'an answer is the gateway\'s own host\'s or none');
        self::assertIsCallable($options['progress'] ?? null);
        foreach (['its Content-Length', 'what it holds'] as $case) {
            try {
                GatewayHttp::text($gateway->client(), 'Pay', 'POST', self::API);
                self::fail("{$case}: past the cap");
            } catch (GatewayUnavailableException $e) {
                self::assertSame('Pay answered more than 1024 KiB; the answer was not read', $e->detail, $case);
            }
        }
    }
}

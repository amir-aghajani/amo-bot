<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Core\Security\Encrypter;
use App\Modules\Payments\Contracts\CredentialBound;
use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use App\Modules\Payments\Models\Payment;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Tests\Support\FakePanel;
use Tests\TestCase;

/**
 * A gateway's answer is read up to GatewayHttp::ANSWER_MOST: cURL stops one past it as soon as its size or what came of
 * it passes the cap, and a transport that cannot stop it has it refused once it came — the gateway out of reach, its
 * answer never read.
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

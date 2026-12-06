<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Modules\Payments\Drivers\GatewayHttp;
use App\Modules\Payments\Exceptions\GatewayUnavailableException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\RejectedPromise;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Tests\Support\FakePanel;

/**
 * A gateway's answer is read up to GatewayHttp::ANSWER_MOST: cURL stops one past it as soon as its size or what came of
 * it passes the cap, and a transport that cannot stop it has it refused once it came — the gateway out of reach, its
 * answer never read.
 */
final class GatewayHttpTest extends TestCase
{
    private const API = 'https://gateway.test/api/v1/invoice';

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
        $transport = static function (RequestInterface $request, array $options): RejectedPromise {
            $options['progress'](GatewayHttp::ANSWER_MOST + 1, 1024, 0, 0);

            return new RejectedPromise(new RequestException('The transfer was aborted by the progress callback', $request));
        };

        try {
            GatewayHttp::call(new Client(['handler' => HandlerStack::create($transport)]), 'Pay', 'GET', self::API);
            self::fail('past the cap');
        } catch (GatewayUnavailableException $e) {
            self::assertStringContainsString('answered more than 1024 KiB', $e->detail);
        }
    }
}

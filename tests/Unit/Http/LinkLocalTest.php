<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Core\Http\LinkLocal;
use App\Core\Http\LinkLocalAddressException;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\TransferStats;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Link-local addresses, where a cloud host's metadata answers: known in whatever form a resolver reads as one, never
 * called, and nothing read of what a name led there answered. A private or local address is none of them.
 */
final class LinkLocalTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function linkLocal(): iterable
    {
        yield 'plain' => ['169.254.169.254'];
        yield 'the first' => ['169.254.0.0'];
        yield 'a dot at the end' => ['169.254.169.254.'];
        yield 'its dots encoded' => ['169%2e254.169.254'];
        yield 'one number' => ['2852039166'];
        yield 'hexadecimal' => ['0xA9FEA9FE'];
        yield 'octal' => ['0251.0376.0251.0376'];
        yield 'two numbers' => ['169.16689662'];
        yield 'three numbers, two bases' => ['0xa9.254.43518'];
        yield 'IPv6' => ['[fe80::1]'];
        yield 'the last of its block' => ['febf:ffff::1'];
        yield 'IPv4 in IPv6' => ['[::ffff:169.254.169.254]'];
        yield 'the same in hexadecimal' => ['[::ffff:a9fe:a9fe]'];
        yield 'by NAT64' => ['[64:ff9b::a9fe:a9fe]'];
    }

    #[DataProvider('linkLocal')]
    public function testItIsKnownInEveryForm(string $host): void
    {
        self::assertTrue(LinkLocal::holds($host));
    }

    /** @return iterable<string, array{string}> */
    public static function others(): iterable
    {
        foreach (['127.0.0.1', '10.0.0.5', '192.168.1.10', '172.16.0.1', '[::1]', '[fd00::1]', '[fec0::1]', '169.253.255.255', '169.255.0.0', '2130706433', 'localhost', 'panel.example', '169.254.169.254.example', '169.254.169.254.1', '0x', '256.254.1.1', '99999999999', ''] as $host) {
            yield $host => [$host];
        }
    }

    #[DataProvider('others')]
    public function testNoOtherAddressIsTakenForOne(string $host): void
    {
        self::assertFalse(LinkLocal::holds($host));
    }

    public function testACallToOneIsNotMade(): void
    {
        $calls = 0;
        $client = $this->client('169.254.169.254', $calls);

        $this->expectException(LinkLocalAddressException::class);
        try {
            $client->request('GET', 'http://169.254.169.254/latest/meta-data/');
        } finally {
            self::assertSame(0, $calls);
        }
    }

    public function testACallWhoseNameLedToOneFailsAndAnotherIsAnswered(): void
    {
        $calls = 0;
        $told = null;
        $client = $this->client('10.0.0.5', $calls);
        $answer = $client->request('GET', 'http://panel.example/', ['on_stats' => static function (TransferStats $stats) use (&$told): void {
            $told = $stats->getHandlerStat('primary_ip');
        }]);
        self::assertSame(['the answer', '10.0.0.5'], [(string) $answer->getBody(), $told], "the caller's own statistics still come");

        $this->expectException(LinkLocalAddressException::class);
        $this->client('fe80::1', $calls)->request('GET', 'http://panel.example/');
    }

    /** A client over the guard whose every connection reaches `$address`. */
    private function client(string $address, int &$calls): Client
    {
        $stack = HandlerStack::create(static function (RequestInterface $request, array $options) use ($address, &$calls): PromiseInterface {
            $calls++;

            return self::answered($request, $options, $address);
        });
        $stack->push(LinkLocal::guard());

        return new Client(['handler' => $stack]);
    }

    /** @param array<mixed> $options */
    private static function answered(RequestInterface $request, array $options, string $address): PromiseInterface
    {
        $response = new Response(200, [], 'the answer');
        $options['on_stats'](new TransferStats($request, $response, 0.1, null, ['primary_ip' => $address]));

        return Create::promiseFor($response);
    }
}

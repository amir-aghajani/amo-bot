<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\PanelApiException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A write that failed with no answer of the panel's may have been done all the same — what a move asks the panel about
 * and a grant never gives again: once the request was on its way and nothing the panel said came back, or whenever the
 * read after a write the panel took failed.
 */
final class ProviderExceptionTest extends TestCase
{
    /** @return iterable<string, array{ProviderException, bool}> */
    public static function failures(): iterable
    {
        yield 'a timeout' => [new ConnectionException(ConnectionFailure::Timeout, 'Operation timed out'), true];
        yield 'a connection cut off' => [new ConnectionException(ConnectionFailure::Other, 'Connection reset by peer'), true];
        yield "a proxy's gateway timeout" => [new UnexpectedResponseException(504, 'Gateway Time-out'), true];
        yield "a proxy's bad gateway" => [new UnexpectedResponseException(502, 'Bad gateway'), true];
        yield 'no address for its name' => [new ConnectionException(ConnectionFailure::Dns, 'Could not resolve host'), false];
        yield 'no connection' => [new ConnectionException(ConnectionFailure::Refused, 'Connection refused'), false];
        yield 'no TLS handshake' => [new ConnectionException(ConnectionFailure::Tls, 'SSL certificate problem'), false];
        yield 'no way through its proxy' => [new ConnectionException(ConnectionFailure::Proxy, 'SOCKS5 connect failed'), false];
        yield 'an unknown route' => [new UnexpectedResponseException(404), false];
        yield 'a redirect' => [new UnexpectedResponseException(301, location: 'https://panel.test/abc/'), false];
        yield "the panel's own refusal, a 500 too, where the call is said to be no write" => [new PanelApiException('The panel refused it.', 500, 'internal error'), false];
        yield "the panel's own error to a write" => [new PanelApiException('The panel failed.', 500, 'internal error', write: true), true];
        yield "the panel's refusal of a write" => [new PanelApiException('The panel refused it.', 400, 'no such inbound', write: true), false];
        yield 'its credentials refused' => [AuthenticationException::rejectedToken(401), false];
        yield 'no such client' => [new NotFoundException('The panel has no such client.'), false];
        yield 'no connection for the read after a write' => [(new ConnectionException(ConnectionFailure::Refused, 'Connection refused'))->afterWrite(), true];
        yield "the panel's refusal of the read after a write" => [(new PanelApiException('The panel refused it.', 200, 'database is locked'))->afterWrite(), true];
        yield 'an unknown route for the read after a write' => [(new UnexpectedResponseException(404))->afterWrite(), true];
    }

    #[DataProvider('failures')]
    public function testAWriteMayHaveBeenDoneOnlyOnceItWasSentAndNoAnswerOfThePanelsCame(ProviderException $e, bool $mayHave): void
    {
        self::assertSame($mayHave, $e->mayHaveBeenDone());
    }

    /**
     * A failure passed up through the steps of one change may be marked at more than one: a sign-in that failed before the
     * switch-off of a client just made sent nothing, yet the client is there; a write taken back is on the panel no more.
     */
    public function testTheLastMarkOnAFailureIsTheOneThatCounts(): void
    {
        foreach ([
            'a timeout' => new ConnectionException(ConnectionFailure::Timeout, 'Operation timed out'),
            'no connection' => new ConnectionException(ConnectionFailure::Refused, 'Connection refused'),
            "the panel's refusal" => new PanelApiException('The panel refused it.', 403, 'no'),
            "the panel's own error to a write" => new PanelApiException('The panel failed.', 500, 'database is locked', write: true),
            'an answer too large' => new ResponseTooLargeException(1024),
            'an answer not understood' => new UnexpectedResponseException(504),
        ] as $case => $failure) {
            self::assertTrue($failure->beforeWrite()->afterWrite()->mayHaveBeenDone(), "{$case}: after a write");
            self::assertFalse($failure->afterWrite()->beforeWrite()->mayHaveBeenDone(), "{$case}: no write left");
        }
    }

    /** cURL's one code for a timeout is of two kinds: a panel that is down never got the write, a slow one may have made it. */
    public function testATimeoutWhileStillConnectingSentNoWrite(): void
    {
        $transport = static fn(string $said): ConnectionException => ConnectionException::fromTransport(new \RuntimeException("cURL error 28: {$said}"));

        foreach (['Connection timed out after 10001 milliseconds', 'Failed to connect to panel.test port 2053 after 10002 ms: Timeout was reached', 'Resolving timed out after 10000 milliseconds'] as $said) {
            self::assertSame([ConnectionFailure::Timeout, false], [$transport($said)->failure, $transport($said)->mayHaveBeenDone()], $said);
            self::assertFalse($transport($said)->withHint('آدرس را بررسی کنید.')->mayHaveBeenDone(), "{$said}: with a remedy too");
            self::assertTrue($transport($said)->afterWrite()->mayHaveBeenDone(), "{$said}: of the read after a write");
        }
        self::assertTrue($transport('Operation timed out after 30001 milliseconds with 0 bytes received')->mayHaveBeenDone(), 'connected, then slow');
    }

    /** A read a connector makes before its write (the client to change) that times out sent no write: nothing to ask about. */
    public function testAFailedReadBeforeTheWriteSaysNoWriteWasSent(): void
    {
        foreach ([
            'a timeout' => new ConnectionException(ConnectionFailure::Timeout, 'Operation timed out'),
            "a proxy's gateway timeout" => new UnexpectedResponseException(504, 'Gateway Time-out'),
        ] as $case => $failure) {
            $thrown = null;
            try {
                ProviderException::readBefore(static fn(): array => throw $failure);
            } catch (ProviderException $e) {
                $thrown = $e;
            }
            self::assertSame($failure, $thrown, "{$case}: as it came");
            self::assertFalse($failure->mayHaveBeenDone(), $case);
            self::assertTrue($failure->unavailable(), "{$case}: the panel out of reach, to be tried again");
        }

        self::assertSame(['id' => 1], ProviderException::readBefore(static fn(): array => ['id' => 1]));
    }

    /** What follows a write the panel took — the read of what it left — and times out leaves the write standing. */
    public function testAFailureOfWhatFollowsAWriteSaysTheWriteMayStand(): void
    {
        foreach ([
            'a timeout' => new ConnectionException(ConnectionFailure::Timeout, 'Operation timed out'),
            "a proxy's gateway timeout" => new UnexpectedResponseException(504, 'Gateway Time-out'),
            'a read marked as made before a write' => (new UnexpectedResponseException(502, 'Bad Gateway'))->beforeWrite(),
        ] as $case => $failure) {
            $thrown = null;
            try {
                ProviderException::afterwards(static fn(): array => throw $failure);
            } catch (ProviderException $e) {
                $thrown = $e;
            }
            self::assertSame($failure, $thrown, "{$case}: as it came");
            self::assertTrue($failure->mayHaveBeenDone(), $case);
        }

        self::assertSame(['id' => 1], ProviderException::afterwards(static fn(): array => ['id' => 1]));
    }
}

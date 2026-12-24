<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Core\Security\Encrypter;
use App\Core\Support\Files;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelSignIn;
use App\Modules\Providers\Support\PanelTokens;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;
use Tests\Support\CatchesPanelFailures;
use Tests\TestCase;

/**
 * The sign-in Marzban, PasarGuard and Guard share, at its edges: a sign-in that fails, a token whose end comes while a
 * client holds it, two requests signing in at once, an answer that is no refusal of the token — and none of it, token or
 * password, in the log or in what is thrown.
 */
final class PanelSignInTest extends TestCase
{
    use CatchesPanelFailures;

    private const PASSWORD = 'S3cret-pass';

    private PanelTokens $tokens;

    private string $directory;

    /** @var list<string> The tokens the calls were sent with */
    private array $sent = [];

    /** How many times the username and password were traded. */
    private int $signIns = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = $this->scratchDir() . '/panel-tokens';
        $this->tokens = new PanelTokens($this->service(Encrypter::class), $this->directory);
    }

    public function testASignInThatFailsKeepsNothingSendsNoCallAndIsTriedAtTheNextOne(): void
    {
        $signIn = $this->signIn(fn(): string => $this->signIns === 1 ? throw new ConnectionException(ConnectionFailure::Timeout, 'cURL error 28') : 'token-1');

        $failure = self::failure(fn() => $signIn->send($this->answering(200)));
        self::assertInstanceOf(ConnectionException::class, $failure);
        self::assertFalse($failure->mayHaveBeenDone(), 'the call it was for was not sent');
        self::assertSame([[], 1, []], [$this->sent, $this->signIns, Files::in($this->directory)]);

        $signIn->send($this->answering(200));
        self::assertSame([['token-1'], 2], [$this->sent, $this->signIns]);
    }

    /** The kept token is refused, and the sign-in after it fails: that token is gone all the same, never sent again. */
    public function testARefusedTokenIsGoneThoughTheSignInAfterItFails(): void
    {
        $this->signIn(static fn(): string => 'old')->send($this->answering(200));

        $signIn = $this->signIn(static fn(): string => throw new ConnectionException(ConnectionFailure::Timeout, 'cURL error 28'));
        self::assertFalse(self::failure(fn() => $signIn->send($this->answering(401)))->mayHaveBeenDone(), 'the refused call did nothing, and it was not sent again');

        self::assertSame([], Files::in($this->directory));
        $this->signIn(static fn(): string => 'new')->send($this->answering(200));
        self::assertSame(['old', 'old', 'new'], $this->sent);
    }

    /** A client holds its token past the end the token names (a long run): the panel refuses it, and one sign-in renews it. */
    public function testATokenThatEndsWhileAClientHoldsItIsRenewedOnce(): void
    {
        $signIn = $this->signIn(fn(): string => $this->signIns === 1 ? self::jwt(now()->getTimestamp() + 60) : 'renewed');
        $signIn->send($this->answering(200));

        Carbon::setTestNow(now()->addSeconds(61));
        $signIn->send($this->answering(401, 200));

        self::assertSame([3, 'renewed', 2], [count($this->sent), $this->sent[2], $this->signIns]);
    }

    /** Two requests that found no token kept: each signs in and works with its own, and what one drops is never the other's. */
    public function testTwoRequestsSigningInAtOnceEachKeepTheirOwn(): void
    {
        $trades = ['second'];
        $second = $this->signIn(static function () use (&$trades): string {
            return array_shift($trades) ?? throw AuthenticationException::loginFailed('No.', false);
        });
        $first = $this->signIn(function () use ($second): string {
            // The other request comes, signs in and keeps its token while this one is still signing in.
            $second->send($this->answering(200));

            return 'first';
        });

        $first->send($this->answering(200));
        $second->send($this->answering(200));
        self::assertSame(['second', 'first', 'second'], $this->sent);

        self::assertSame('first', $this->tokens->find($this->issuedFor()), 'the last one signed in for is the one kept');

        // The panel no longer takes the second's, and its sign-in fails: the first's, still good, stays kept.
        self::failure(fn() => $second->send($this->answering(401)));
        self::assertSame('first', $this->tokens->find($this->issuedFor()));
    }

    /** Only a 401 is the token's refusal: a permission missing, an error, a limit are the call's, sent once with the token kept. */
    public function testAnyOtherRefusalIsTheCallsAndKeepsTheToken(): void
    {
        $signIn = $this->signIn(static fn(): string => 'token-1');
        foreach ([403, 429, 500, 302] as $status) {
            self::assertSame($status, $signIn->send($this->answering($status))->getStatusCode());
        }

        self::assertSame([4, 1, 'token-1'], [count($this->sent), $this->signIns, $this->tokens->find($this->issuedFor())]);
    }

    public function testAFreshTokenRefusedIsTheEndOfItAndNothingSaysTheTokenOrThePassword(): void
    {
        $logs = $this->logs();
        $this->signIn(static fn(): string => 'token-old')->send($this->answering(200));

        $failure = self::failure(fn() => $this->signIn(static fn(): string => 'token-new')->send($this->answering(401, 401)));

        self::assertInstanceOf(AuthenticationException::class, $failure);
        self::assertSame(AuthenticationFailure::Session, $failure->failure);
        self::assertSame([['token-old', 'token-old', 'token-new'], 2, []], [$this->sent, $this->signIns, Files::in($this->directory)], 'no third try, nothing kept');

        $said = $failure->getMessage() . json_encode(array_map(static fn($record): array => [$record->message, $record->context], $logs->getRecords()));
        self::assertStringContainsString('signing in again', $said, 'the second sign-in is noted');
        foreach (['token-old', 'token-new', self::PASSWORD] as $secret) {
            self::assertStringNotContainsString($secret, $said);
        }
    }

    /** @param \Closure(): string $trade */
    private function signIn(\Closure $trade): PanelSignIn
    {
        return new PanelSignIn('Marzban', $this->service(LoggerInterface::class), self::connection(), self::credentials(), function () use ($trade): string {
            $this->signIns++;

            return $trade();
        }, $this->tokens, 7);
    }

    /**
     * A call the panel answers with these statuses, one a time it is sent.
     *
     * @return \Closure(string): Response
     */
    private function answering(int ...$statuses): \Closure
    {
        return function (string $token) use (&$statuses): Response {
            $this->sent[] = $token;

            return new Response(array_shift($statuses) ?? self::fail('sent more often than the panel answered'));
        };
    }

    private function issuedFor(): string
    {
        return PanelTokens::issuedFor(7, self::connection(), self::credentials());
    }

    private static function connection(): PanelConnection
    {
        return new PanelConnection('https://mz.test:8000');
    }

    private static function credentials(): PanelCredentials
    {
        return new PanelCredentials(AuthMode::Password, username: 'admin', password: self::PASSWORD);
    }

    private static function jwt(int $end): string
    {
        return 'e30.' . rtrim(strtr(base64_encode((string) json_encode(['exp' => $end])), '+/', '-_'), '=') . '.c2ln';
    }
}

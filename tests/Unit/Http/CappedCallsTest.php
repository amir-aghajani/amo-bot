<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Core\Captcha\CaptchaAttempt;
use App\Core\Captcha\CaptchaUnavailableException;
use App\Core\Captcha\Drivers\Turnstile;
use App\Core\Mail\ResendTransport;
use App\Modules\Accounts\Oidc\CodeExchange;
use App\Modules\Accounts\Oidc\OidcProvider;
use App\Modules\Accounts\Oidc\ProviderUnreachableException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Email;

/**
 * The outgoing calls that are no client of their own — a captcha's check, a sign-in's code, an email — read no more of an
 * answer than it should hold, whoever answers at that address: cURL is told to stop past the cap, and one that came all
 * the same is not read.
 */
final class CappedCallsTest extends TestCase
{
    private MockHandler $answers;

    public function testACaptchasCheckPastTheCapIsNoVerdict(): void
    {
        $turnstile = new Turnstile($this->client(['success' => true, 'hostname' => 'shop.example']), new NullLogger());

        try {
            $turnstile->verify(['secret_key' => 'secret'], new CaptchaAttempt('token', null, ['shop.example'], null));
            self::fail('An answer of megabytes was read.');
        } catch (CaptchaUnavailableException) {
            $this->assertStopsPastTheCap();
        }
    }

    public function testASignInsCodePastTheCapIsNoToken(): void
    {
        $exchange = new CodeExchange($this->client(['id_token' => 'a.b.c']), new NullLogger());

        try {
            $exchange->idToken(OidcProvider::telegram(), 'client', 'secret', 'code', 'https://shop.example/back', 'verifier');
            self::fail('An answer of megabytes was read.');
        } catch (ProviderUnreachableException) {
            $this->assertStopsPastTheCap();
        }
    }

    public function testAnEmailsAnswerPastTheCapIsReadByItsStatusAlone(): void
    {
        $email = (new Email())->from('no-reply@shop.example')->to('sara@example.com')->subject('کد')->text('۱۲۳۴۵۶');

        $sent = (new ResendTransport($this->client(['id' => 'resend-1']), 'key'))->send($email);
        self::assertNotSame('resend-1', $sent?->getMessageId(), 'taken: nothing is sent again for what was not read');
        $this->assertStopsPastTheCap();

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Resend refused the email (422): no reason given');
        (new ResendTransport($this->client(['message' => 'the domain is not verified'], 422), 'key'))->send($email);
    }

    /** @param array<string, mixed> $answer Answered with megabytes beside it */
    private function client(array $answer, int $status = 200): Client
    {
        $this->answers = new MockHandler([new Response($status, ['Content-Type' => 'application/json'], (string) json_encode($answer + ['padding' => str_repeat('x', 2 * 1024 * 1024)]))]);

        return new Client(['handler' => HandlerStack::create($this->answers)]);
    }

    private function assertStopsPastTheCap(): void
    {
        $progress = $this->answers->getLastOptions()['progress'] ?? self::fail('cURL is not told to stop.');
        self::assertSame([false, true], [$progress(0, 10_000), $progress(0, 1024 * 1024)]);
    }
}

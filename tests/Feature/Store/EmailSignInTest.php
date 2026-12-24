<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Core\Http\AfterResponse;
use App\Core\Mail\MailAfterResponse;
use App\Core\Mail\Mailer;
use App\Core\Mail\MailMessage;
use App\Modules\Accounts\Models\AuthChallenge;
use App\Modules\Accounts\Models\CustomerSession;
use App\Modules\Accounts\Services\AuthChallenges;
use App\Modules\Accounts\Services\EmailSignIn;
use App\Modules\Auth\Exceptions\SignInRefusedException;
use App\Modules\Auth\Services\SignInThrottle;
use App\Modules\Bots\CurrentBot;
use App\Modules\Store\Api\AuthController;
use App\Modules\Store\Models\Website;
use App\Modules\Users\Enums\UserStatus;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use Monolog\LogRecord;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Fakes\RecordingMailTransport;
use Tests\HttpTestCase;

/**
 * Email and password sign-in (one answer for a wrong address or password, failures counted per address and account, the
 * hash upgraded) and the forgotten-password flow.
 */
final class EmailSignInTest extends HttpTestCase
{
    private Website $website;

    private RecordingMailTransport $mail;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->mail = $this->mail();
        $this->website = $this->website();
    }

    public function testACustomerSignsInWithTheirEmailAndPassword(): void
    {
        $sara = $this->webCustomer();
        self::assertTrue(password_needs_rehash((string) $sara->password_hash, PASSWORD_DEFAULT), 'a hash of a cheaper day');
        $sara->forceFill(['last_seen_at' => now()->subDay()])->save();

        $response = $this->login(' Sara@Example.com ', self::WEB_PASSWORD);

        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $answer = $this->decode($response);
        self::assertSame([$sara->id, null, self::WEB_EMAIL, true], [$answer['customer']['id'], $answer['customer']['telegram'], $answer['customer']['email'], $answer['customer']['has_password']]);
        $sara->refresh();
        self::assertFalse(password_needs_rehash((string) $sara->password_hash, PASSWORD_DEFAULT), 'made again as PHP makes one today');
        self::assertTrue(password_verify(self::WEB_PASSWORD, (string) $sara->password_hash), 'the same password');
        self::assertTrue($sara->last_seen_at?->equalTo(now()), 'seen');
        $this->bearer($answer['token']);
        self::assertSame(200, $this->get($this->storeApi($this->website, '/me'))->getStatusCode());
    }

    public function testAWrongPasswordAndAnAddressWithoutOneAreOneAnswer(): void
    {
        $this->webCustomer();
        $this->customer(['email' => 'bot@example.com']);

        foreach ([[self::WEB_EMAIL, 'wrong-password'], ['nobody@example.com', self::WEB_PASSWORD], ['bot@example.com', 'any-password']] as [$email, $password]) {
            $response = $this->login($email, $password);

            self::assertSame([401, SignInRefusedException::WRONG_EMAIL_OR_PASSWORD], [$response->getStatusCode(), $this->decode($response)['message']], $email);
        }
        self::assertSame(0, CustomerSession::query()->count());

        $blank = $this->login('not an address', '');
        self::assertSame(422, $blank->getStatusCode());
        self::assertSame(['email', 'password'], array_keys($this->decode($blank)['errors']));
    }

    public function testABannedCustomerIsRefused(): void
    {
        $this->webCustomer(['status' => UserStatus::Banned]);

        $response = $this->login(self::WEB_EMAIL, self::WEB_PASSWORD);

        self::assertSame([403, SignInRefusedException::BANNED], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertSame(0, CustomerSession::query()->count());
        self::assertSame(401, $this->login(self::WEB_EMAIL, 'a guess')->getStatusCode(), 'only whoever knows the password hears of the ban: a stranger learns no address by it');
    }

    /** An address without an account is checked against a hash that costs what a real one does today: its answer takes as long. */
    public function testTheHashAnAddressWithoutAnAccountIsCheckedAgainstCostsWhatARealOneDoes(): void
    {
        $nobody = (new \ReflectionMethod(EmailSignIn::class, 'nobody'))->invoke(null);

        self::assertFalse(password_needs_rehash($nobody, PASSWORD_DEFAULT), 'PHP moved its default cost on: add a hash at it to EmailSignIn::NOBODY');
    }

    public function testAnAddressWhoseSignInsKeepFailingWaits(): void
    {
        $this->webCustomer();
        for ($i = 1; $i < SignInThrottle::WEBSITE_ATTEMPTS; $i++) {
            self::assertSame(401, $this->login(self::WEB_EMAIL, "guess-{$i}")->getStatusCode(), "failure {$i}");
        }
        self::assertSame(200, $this->login(self::WEB_EMAIL, self::WEB_PASSWORD)->getStatusCode(), 'one more may still be tried — and works');
        self::assertSame(401, $this->login('nobody@example.com', 'guess')->getStatusCode(), 'its count stood: the last failure the window takes');

        $waiting = $this->login(self::WEB_EMAIL, self::WEB_PASSWORD);

        self::assertSame(429, $waiting->getStatusCode(), 'even the right password waits now');
        self::assertGreaterThan(0, (int) $waiting->getHeaderLine('Retry-After'));
    }

    /** The shop trusts no proxy here: an address written into the request by whoever sends it is no address of theirs. */
    public function testAForwardedForHeaderGivesAGuesserNoFreshAddress(): void
    {
        $this->webCustomer();
        $guess = fn(int $n, string $password): ResponseInterface => $this->send('POST', $this->storeApi($this->website, '/auth/login'), ['email' => self::WEB_EMAIL, 'password' => $password], ['X-Forwarded-For' => "198.51.100.{$n}", 'X-Real-IP' => "198.51.100.{$n}", 'Forwarded' => "for=198.51.100.{$n}"]);
        for ($i = 1; $i <= SignInThrottle::WEBSITE_ATTEMPTS; $i++) {
            self::assertSame(401, $guess($i, "guess-{$i}")->getStatusCode(), "failure {$i}");
        }

        self::assertSame(429, $guess(200, self::WEB_PASSWORD)->getStatusCode());
    }

    public function testAPasswordGuessedAtFromManyAddressesMakesTheAccountWait(): void
    {
        $this->webCustomer();
        $throttle = $this->service(SignInThrottle::class);
        for ($i = 1; $i <= SignInThrottle::MAX_ACCOUNT_ATTEMPTS; $i++) {
            $throttle->failed(SignInThrottle::WEBSITE, self::from("10.0.{$i}.1"), ' SARA@example.com');
        }

        self::assertSame(429, $this->login(self::WEB_EMAIL, self::WEB_PASSWORD)->getStatusCode(), 'the account waits, its own owner too, from any address');
        self::assertSame(401, $this->login('someone@example.com', 'guess')->getStatusCode(), 'another account is not held up, nor this address');
    }

    public function testAnAddressGuessedAtInAnotherShopHoldsNoAccountOfThisOneUp(): void
    {
        $this->webCustomer();
        $throttle = $this->service(SignInThrottle::class);
        CurrentBot::run($this->agentBot(), static function () use ($throttle): void {
            for ($i = 1; $i <= SignInThrottle::MAX_ACCOUNT_ATTEMPTS; $i++) {
                $throttle->failed(SignInThrottle::WEBSITE, self::from("10.0.{$i}.1"), self::WEB_EMAIL);
            }
        });

        self::assertSame(200, $this->login(self::WEB_EMAIL, self::WEB_PASSWORD)->getStatusCode(), "an agent's website's customer of that address is another account: this shop's is not locked out");
    }

    public function testAForgottenPasswordIsSetAgainWithTheCodeEveryOtherSessionEnded(): void
    {
        $sara = $this->webCustomer();
        $elsewhere = $this->customerSession($sara);

        $forgot = $this->forgot(self::WEB_EMAIL);

        self::assertSame([202, ['expires_in' => AuthChallenges::CODE_SECONDS]], [$forgot->getStatusCode(), $this->decode($forgot)]);
        [$email] = $this->mail->to(self::WEB_EMAIL);
        self::assertSame('کد بازیابی رمز عبور AmoBot', $email->getSubject());
        $code = RecordingMailTransport::codeIn($email);

        $reset = $this->postJson($this->storeApi($this->website, '/auth/password/reset'), ['email' => self::WEB_EMAIL, 'code' => $code, 'password' => 'a-new-secret']);

        self::assertSame(200, $reset->getStatusCode(), (string) $reset->getBody());
        self::assertSame($sara->id, $this->decode($reset)['customer']['id'], 'signed in');
        self::assertTrue(password_verify('a-new-secret', (string) $sara->refresh()->password_hash));
        self::assertSame(1, CustomerSession::query()->count(), 'this device alone');
        $this->bearer($elsewhere);
        self::assertSame(401, $this->get($this->storeApi($this->website, '/me'))->getStatusCode(), 'every other session ended');
        $this->bearer(null);
        self::assertSame(401, $this->login(self::WEB_EMAIL, self::WEB_PASSWORD)->getStatusCode(), 'the old password opens nothing');
        self::assertSame(200, $this->login(self::WEB_EMAIL, 'a-new-secret')->getStatusCode());
        self::assertWrongCode($this->postJson($this->storeApi($this->website, '/auth/password/reset'), ['email' => self::WEB_EMAIL, 'code' => $code, 'password' => 'yet-another-one']), 'a code is spent once');
    }

    public function testAnAddressWithoutAnAccountIsEmailedThatItHasNoneAndTheAnswerIsTheSame(): void
    {
        $response = $this->forgot('nobody@example.com');

        self::assertSame([202, ['expires_in' => AuthChallenges::CODE_SECONDS]], [$response->getStatusCode(), $this->decode($response)]);
        [$email] = $this->mail->to('nobody@example.com');
        self::assertSame('بازیابی رمز عبور AmoBot', $email->getSubject(), 'an email either way, so its time tells nothing either');
        self::assertStringContainsString('حسابی با این ایمیل در این فروشگاه نیست', (string) $email->getTextBody());
        self::assertDoesNotMatchRegularExpression('/^\d{6}$/m', (string) $email->getTextBody(), 'no code in it');
        self::assertSame(1, AuthChallenge::query()->count(), 'one nobody was sent waits: guesses at it are counted as at an account\'s');
        self::assertSame(429, $this->forgot('nobody@example.com')->getStatusCode(), 'and it waits the minute an address with an account would: the wait tells nothing either');
        self::assertCount(1, $this->mail->sent());
    }

    /**
     * Where PHP closes a request early, the email goes once the answer is out — the code and the "no account here" alike,
     * so how long the mail server takes shows in no answer's time. One that does not go then gives back what it counted:
     * the address may ask again at once, and a "no account here" one is sent on the next ask.
     */
    public function testWhereTheRequestClosesEarlyTheEmailGoesAfterTheAnswer(): void
    {
        $after = new AfterResponse($this->app()->container(), new NullLogger(), closes: true);
        $this->swap(MailAfterResponse::class, new MailAfterResponse($this->service(Mailer::class), $after, new NullLogger()), EmailSignIn::class, AuthController::class);
        $this->webCustomer();

        foreach ([self::WEB_EMAIL => 'کد', 'nobody@example.com' => 'حسابی با این ایمیل در این فروشگاه نیست'] as $address => $words) {
            self::assertSame(202, $this->forgot($address)->getStatusCode(), $address);
            self::assertSame([], $this->mail->to($address), "{$address}: nothing sent before the answer");
            $after->run(static fn(): bool => true);
            self::assertCount(1, $this->mail->to($address), "{$address}: sent after it");
            self::assertStringContainsString($words, (string) $this->mail->to($address)[0]->getTextBody(), $address);
        }

        Carbon::setTestNow(now()->addDay());
        $this->mail->reset();
        $this->mail->failing('SMTP down');
        foreach ([self::WEB_EMAIL, 'nobody@example.com'] as $address) {
            self::assertSame(202, $this->forgot($address)->getStatusCode(), "{$address}: the answer came before the mail server failed");
            $after->run(static fn(): bool => true);
        }
        self::assertSame([], $this->mail->sent());

        $this->mail->failing(null);
        foreach ([self::WEB_EMAIL, 'nobody@example.com'] as $address) {
            self::assertSame(202, $this->forgot($address)->getStatusCode(), "{$address}: what it counted was given back");
            $after->run(static fn(): bool => true);
            self::assertCount(1, $this->mail->to($address), "{$address}: sent now — the day's \"no account here\" turn given back too");
        }
    }

    /** What an email not sent gives back failing in turn (throttle files unwritable) is logged, and stops no other email. */
    public function testAGiveBackThatFailsStopsNoOtherEmailSentAfterTheAnswer(): void
    {
        $logs = $this->logs();
        $after = new AfterResponse($this->app()->container(), new NullLogger(), closes: true);
        $mails = new MailAfterResponse($this->service(Mailer::class), $after, $this->service(LoggerInterface::class));
        $this->swap(MailAfterResponse::class, $mails);
        $this->mail->failing('SMTP down');
        $givenBack = [];

        $mails->send(new MailMessage('a@example.com', 'کد', '<p>کد</p>', 'کد'), static fn() => throw new \RuntimeException('throttle folder not writable'));
        $mails->send(new MailMessage('b@example.com', 'کد', '<p>کد</p>', 'کد'), static function () use (&$givenBack): void {
            $givenBack[] = 'b';
        });
        $after->run(static fn(): bool => true);

        self::assertSame(['b'], $givenBack, 'the second email was still tried, and gave back what it counted');
        self::assertTrue($logs->hasErrorThatContains('not sent gives back failed'));
        self::assertStringNotContainsString('a@example.com', implode("\n", array_map(static fn(LogRecord $record): string => $record->message . json_encode($record->context), $logs->getRecords())), 'an address is logged masked');
    }

    public function testAResetCodeIsTheAccountsAndTakesFiveTries(): void
    {
        $this->webCustomer();
        $this->forgot(self::WEB_EMAIL);
        $code = RecordingMailTransport::codeIn($this->mail->to(self::WEB_EMAIL)[0]);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($try = 1; $try <= AuthChallenges::CODE_ATTEMPTS; $try++) {
            $this->assertWrongCode($this->postJson($this->storeApi($this->website, '/auth/password/reset'), ['email' => self::WEB_EMAIL, 'code' => $wrong, 'password' => 'a-new-secret']), "try {$try}");
        }
        $this->assertWrongCode($this->postJson($this->storeApi($this->website, '/auth/password/reset'), ['email' => self::WEB_EMAIL, 'code' => $code, 'password' => 'a-new-secret']), 'tried out');
        self::assertTrue(password_verify(self::WEB_PASSWORD, (string) User::query()->sole()->password_hash), 'the password is as it was');

        $short = $this->postJson($this->storeApi($this->website, '/auth/password/reset'), ['email' => self::WEB_EMAIL, 'code' => $code, 'password' => 'short']);
        self::assertSame(['password' => ['رمز عبور باید دست‌کم 8 کاراکتر باشد.']], $this->decode($short)['errors'], 'the one password rule');
    }

    /** Six digits open what they were sent for: that address, in that shop, for a reset. */
    public function testAResetCodeOpensNoOtherAddressShopOrPurpose(): void
    {
        $this->webCustomer();
        $leila = $this->webCustomer(['email' => 'leila@example.com']);
        $bot = $this->agentBot();
        [$agentsSite, $theirs] = CurrentBot::run($bot, fn(): array => [$this->website(['email_signup' => true]), $this->webCustomer()]);
        $this->website->forceFill(['email_signup' => true])->save();
        $this->forgot(self::WEB_EMAIL);
        $code = RecordingMailTransport::codeIn($this->mail->to(self::WEB_EMAIL)[0]);
        $reset = fn(Website $website, string $email): ResponseInterface => $this->postJson($this->storeApi($website, '/auth/password/reset'), ['email' => $email, 'code' => $code, 'password' => 'a-new-secret']);

        $this->assertWrongCode($reset($this->website, 'leila@example.com'), "another customer's address");
        $this->assertWrongCode($reset($agentsSite, self::WEB_EMAIL), "the same address in an agent's shop: another account");
        $this->assertWrongCode($this->postJson($this->storeApi($this->website, '/auth/register/verify'), ['email' => self::WEB_EMAIL, 'code' => $code]), "a sign-up's code it is not");

        self::assertTrue(password_verify(self::WEB_PASSWORD, (string) $leila->refresh()->password_hash));
        self::assertTrue(password_verify(self::WEB_PASSWORD, (string) CurrentBot::run($bot, static fn(): ?string => $theirs->refresh()->password_hash)));
        self::assertSame(0, CurrentBot::everywhere(static fn(): int => CustomerSession::query()->count()), 'nobody signed in');
        self::assertSame(200, $reset($this->website, self::WEB_EMAIL)->getStatusCode(), 'where it was sent, it opens');
    }

    public function testAResetCodeLivesFifteenMinutesAndANewOneEndsTheLast(): void
    {
        $this->webCustomer();
        $reset = fn(string $code): ResponseInterface => $this->postJson($this->storeApi($this->website, '/auth/password/reset'), ['email' => self::WEB_EMAIL, 'code' => $code, 'password' => 'a-new-secret']);
        $this->forgot(self::WEB_EMAIL);
        $first = RecordingMailTransport::codeIn($this->mail->to(self::WEB_EMAIL)[0]);
        Carbon::setTestNow(now()->addSeconds(SignInThrottle::CODE_EVERY_SECONDS));
        $this->forgot(self::WEB_EMAIL);
        $second = RecordingMailTransport::codeIn($this->mail->to(self::WEB_EMAIL)[1]);
        if ($first !== $second) {
            $this->assertWrongCode($reset($first), 'asked again: the first is replaced, not kept alive beside it');
        }

        Carbon::setTestNow(now()->addSeconds(AuthChallenges::CODE_SECONDS + 1));

        $this->assertWrongCode($reset($second), 'expired');
        self::assertTrue(password_verify(self::WEB_PASSWORD, (string) User::query()->sole()->password_hash));
    }

    public function testNoCodeGoesOutWhileTheShopsEmailDoesNot(): void
    {
        $this->webCustomer();
        $this->config(['mail.from_address' => '']);

        $response = $this->forgot(self::WEB_EMAIL);

        self::assertSame([503, SignInRefusedException::MAIL_OFF], [$response->getStatusCode(), $this->decode($response)['message']]);
    }

    private function login(string $email, string $password): ResponseInterface
    {
        return $this->postJson($this->storeApi($this->website, '/auth/login'), ['email' => $email, 'password' => $password]);
    }

    private function forgot(string $email): ResponseInterface
    {
        return $this->postJson($this->storeApi($this->website, '/auth/password/forgot'), ['email' => $email]);
    }

    private function assertWrongCode(ResponseInterface $response, string $message = ''): void
    {
        self::assertSame([422, ['code' => [EmailSignIn::WRONG_CODE]]], [$response->getStatusCode(), $this->decode($response)['errors'] ?? null], $message);
    }

    /** A sign-in from that address. */
    private static function from(string $address): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/', ['REMOTE_ADDR' => $address]);
    }
}

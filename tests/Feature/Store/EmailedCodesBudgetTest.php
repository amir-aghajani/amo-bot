<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Modules\Accounts\Services\AuthChallenges;
use App\Modules\Accounts\Services\EmailSignIn;
use App\Modules\Auth\Services\SignInThrottle;
use App\Modules\Bots\CurrentBot;
use App\Modules\Notifications\Enums\NoticeType;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Store\Models\Website;
use App\Modules\Users\Models\User;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\RecordingMailTransport;
use Tests\HttpTestCase;

/**
 * The budget of wrong emailed codes per address (ten an hour, twenty a day, counted before judging, only while a code
 * waits): spent, a 429 and no new code, the account notified once a day. A right code gives its room back; an address
 * without an account is held too, and nothing tells the two apart.
 */
final class EmailedCodesBudgetTest extends HttpTestCase
{
    private Website $website;

    private RecordingMailTransport $mail;

    private User $sara;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->telegram();
        $this->mail = $this->mail();
        $this->website = $this->website();
        $this->sara = $this->webCustomer();
    }

    public function testTenWrongCodesAnHourThenTheAddressWaitsItsAccountToldOnce(): void
    {
        $code = $this->wrongCodes(SignInThrottle::CODE_FAILURES_HOURLY);

        $refused = $this->reset($code);

        self::assertSame(429, $refused->getStatusCode(), 'the right code even: the budget is spent');
        self::assertEqualsWithDelta(3600, (int) $refused->getHeaderLine('Retry-After'), 300, 'until the hour is over');
        self::assertSame(1, $this->told(), 'the account told: someone is guessing at its codes');
        self::assertSame(429, $this->reset($code)->getStatusCode());
        self::assertSame(1, $this->told(), 'once');
        self::assertTrue(password_verify(self::WEB_PASSWORD, (string) $this->sara->refresh()->password_hash), 'nothing changed');

        Carbon::setTestNow(now()->addSeconds(SignInThrottle::CODE_EVERY_SECONDS));
        $sent = count($this->mail->sent());
        self::assertSame(429, $this->forgot()->getStatusCode(), 'no new code goes to the address meanwhile');
        self::assertCount($sent, $this->mail->sent());

        Carbon::setTestNow(now()->addHour());
        self::assertSame(200, $this->reset($this->newCode())->getStatusCode(), 'an hour on');
    }

    public function testTwentyADayThenTheAddressWaitsUntilTheNextDay(): void
    {
        $this->wrongCodes(SignInThrottle::CODE_FAILURES_HOURLY);
        Carbon::setTestNow(now()->addHour());
        $this->wrongCodes(SignInThrottle::CODE_FAILURES_DAILY - SignInThrottle::CODE_FAILURES_HOURLY);
        Carbon::setTestNow(now()->addHour());

        self::assertSame(429, $this->forgot()->getStatusCode(), 'twenty wrong codes in a day: none goes until the next');

        Carbon::setTestNow(now()->addDay());
        self::assertSame(200, $this->reset($this->newCode())->getStatusCode());
    }

    public function testACodeThatOpensGivesItsRoomBack(): void
    {
        $code = $this->wrongCodes(SignInThrottle::CODE_FAILURES_HOURLY - 1);

        self::assertSame(200, $this->reset($code)->getStatusCode(), 'the right code, counted before it was judged…');
        $this->assertWrongCode($this->reset(self::wrong($this->newCode())), '…gave its room back: one more wrong code is still judged');
        self::assertSame(429, $this->reset('000000')->getStatusCode(), 'and the next is not');
        self::assertSame(1, $this->told());
    }

    public function testACodeOfNoSixDigitsSpendsNoneOfIt(): void
    {
        $code = $this->newCode();
        for ($try = 1; $try <= SignInThrottle::CODE_FAILURES_DAILY + 1; $try++) {
            $this->assertWrongCode($this->reset('not-a-code'), "try {$try}");
        }

        self::assertSame(200, $this->reset($code)->getStatusCode());
    }

    /**
     * A stranger guessing at an address no code was asked for opens nothing, so it costs the address nothing: neither
     * its budget of wrong codes nor its sign-ins. Its owner resets their password, or a newcomer signs up, all the same.
     */
    public function testGuessesWhileNoCodeWaitsKeepNobodyFromTheirCode(): void
    {
        $this->website->forceFill(['email_signup' => true])->save();
        for ($guess = 1; $guess <= SignInThrottle::CODE_FAILURES_DAILY; $guess++) {
            $this->assertWrongCode($this->reset(sprintf('%06d', $guess)), "blind guess {$guess}");
        }
        for ($guess = SignInThrottle::CODE_FAILURES_DAILY + 1; $guess < SignInThrottle::WEBSITE_ATTEMPTS; $guess++) {
            $this->assertWrongCode($this->postJson($this->storeApi($this->website, '/auth/register/verify'), ['email' => 'new@example.com', 'code' => '000000']), "blind guess {$guess}");
        }

        self::assertSame(200, $this->reset($this->newCode())->getStatusCode());
        self::assertSame(202, $this->register('new@example.com')->getStatusCode());
        self::assertSame(0, $this->told());
    }

    /**
     * What a stranger may ask of any address — a reset, a sign-up — then guess at: each answer is the same for one with
     * an account and one without, the 429 of a spent budget among them.
     */
    #[DataProvider('asks')]
    public function testGuessesAreAnsweredAlikeWhetherOrNotTheAddressHasAnAccount(string $ask, string $try): void
    {
        $this->website->forceFill(['email_signup' => true])->save();
        $answers = [];
        foreach ([self::WEB_EMAIL, 'nobody@example.com'] as $email) {
            for ($code = 1; $code <= 2; $code++) {
                Carbon::setTestNow(now()->addSeconds(SignInThrottle::CODE_EVERY_SECONDS + 1));
                $answers[$email][] = $this->ask($ask, $email)->getStatusCode();
                for ($guess = 1; $guess <= AuthChallenges::CODE_ATTEMPTS + 1; $guess++) {
                    $answers[$email][] = $this->postJson($this->storeApi($this->website, $try), ['email' => $email, 'code' => $this->wrongFor($email)] + ($try === '/auth/password/reset' ? ['password' => 'a-new-secret'] : []))->getStatusCode();
                }
            }
            Carbon::setTestNow(now()->addSeconds(SignInThrottle::CODE_EVERY_SECONDS + 1));
            $answers[$email][] = $this->ask($ask, $email)->getStatusCode();
            Carbon::setTestNow(now()->addSeconds(SignInThrottle::DECAY_SECONDS));
        }

        self::assertSame($answers[self::WEB_EMAIL], $answers['nobody@example.com']);
        self::assertSame(429, $answers[self::WEB_EMAIL][array_key_last($answers[self::WEB_EMAIL])], 'ten tries at codes that waited: spent');
    }

    /** @return iterable<string, array{string, string}> */
    public static function asks(): iterable
    {
        yield 'a forgotten password' => ['/auth/password/forgot', '/auth/password/reset'];
        yield 'a sign-up' => ['/auth/register', '/auth/register/verify'];
    }

    public function testWrongCodesInAnotherShopHoldNoAddressOfThisOneUp(): void
    {
        $agentsSite = CurrentBot::run($this->agentBot(), fn(): Website => $this->website());
        for ($try = 1; $try <= SignInThrottle::CODE_FAILURES_HOURLY; $try++) {
            if (($try - 1) % AuthChallenges::CODE_ATTEMPTS === 0) {
                Carbon::setTestNow(now()->addSeconds(SignInThrottle::CODE_EVERY_SECONDS));
                self::assertSame(202, $this->postJson($this->storeApi($agentsSite, '/auth/password/forgot'), ['email' => self::WEB_EMAIL])->getStatusCode());
            }
            $this->assertWrongCode($this->postJson($this->storeApi($agentsSite, '/auth/password/reset'), ['email' => self::WEB_EMAIL, 'code' => '000000', 'password' => 'a-new-secret']), "wrong code {$try}");
        }

        Carbon::setTestNow(now()->addSeconds(SignInThrottle::CODE_EVERY_SECONDS));
        self::assertSame(429, $this->postJson($this->storeApi($agentsSite, '/auth/password/forgot'), ['email' => self::WEB_EMAIL])->getStatusCode(), 'spent there');
        self::assertSame(200, $this->reset($this->newCode())->getStatusCode(), "whoever guesses at an agent's website locks nobody out of this shop's");
        self::assertSame(0, $this->told());
    }

    public function testAnAccountAddingEmailsGuessesFromABudgetOfItsOwn(): void
    {
        $this->bearer($this->customerSession($this->customer()));
        for ($try = 1; $try <= SignInThrottle::CODE_FAILURES_HOURLY; $try++) {
            $email = 'guess' . intdiv($try - 1, AuthChallenges::CODE_ATTEMPTS) . '@example.com';
            if (($try - 1) % AuthChallenges::CODE_ATTEMPTS === 0) {
                self::assertSame(202, $this->askLink($email)->getStatusCode());
            }
            $this->assertWrongCode($this->addEmail($email), "wrong code {$try}");
        }

        self::assertSame(202, $this->askLink('another@example.com')->getStatusCode());
        self::assertSame(429, $this->addEmail('another@example.com')->getStatusCode(), 'whatever address it guesses at next');
    }

    /**
     * `$count` wrong codes for Sara's address, a new code asked for before one is tried out — so a live one is left: it.
     */
    private function wrongCodes(int $count): string
    {
        $code = '';
        for ($try = 1; $try <= $count; $try++) {
            if (($try - 1) % (AuthChallenges::CODE_ATTEMPTS - 1) === 0) {
                $code = $this->newCode();
            }
            $this->assertWrongCode($this->reset(self::wrong($code)), "wrong code {$try}");
        }

        return $code;
    }

    /** A code of six digits that is not `$code`. */
    private static function wrong(string $code): string
    {
        return $code === '000000' ? '111111' : '000000';
    }

    /** A new reset code for Sara's address, a minute after the last one asked: the code. */
    private function newCode(): string
    {
        Carbon::setTestNow(now()->addSeconds(SignInThrottle::CODE_EVERY_SECONDS));
        self::assertSame(202, $this->forgot()->getStatusCode(), 'a code goes');
        $emails = $this->mail->to(self::WEB_EMAIL);

        return RecordingMailTransport::codeIn($emails[array_key_last($emails)]);
    }

    private function forgot(): ResponseInterface
    {
        return $this->postJson($this->storeApi($this->website, '/auth/password/forgot'), ['email' => self::WEB_EMAIL]);
    }

    private function reset(string $code, string $email = self::WEB_EMAIL): ResponseInterface
    {
        return $this->postJson($this->storeApi($this->website, '/auth/password/reset'), ['email' => $email, 'code' => $code, 'password' => 'a-new-secret']);
    }

    private function register(string $email): ResponseInterface
    {
        return $this->postJson($this->storeApi($this->website, '/auth/register'), ['first_name' => 'Sara', 'email' => $email, 'password' => 'a-new-secret']);
    }

    private function ask(string $path, string $email): ResponseInterface
    {
        return $path === '/auth/register' ? $this->register($email) : $this->postJson($this->storeApi($this->website, $path), ['email' => $email]);
    }

    /** A code for an email the signed-in customer adds, asked for. */
    private function askLink(string $email): ResponseInterface
    {
        return $this->postJson($this->storeApi($this->website, '/me/identities/email'), ['email' => $email, 'password' => 'a-new-secret']);
    }

    /** A wrong code for an email the signed-in customer is adding. */
    private function addEmail(string $email): ResponseInterface
    {
        return $this->postJson($this->storeApi($this->website, '/me/identities/email/verify'), ['email' => $email, 'code' => $this->wrongFor($email)]);
    }

    /** A code that is not the last one emailed to the address, if one was. */
    private function wrongFor(string $email): string
    {
        $emails = $this->mail->to($email);
        $body = $emails === [] ? '' : (string) $emails[array_key_last($emails)]->getTextBody();

        return str_contains($body, '000000') ? '111111' : '000000';
    }

    private function assertWrongCode(ResponseInterface $response, string $message): void
    {
        self::assertSame([422, ['code' => [EmailSignIn::WRONG_CODE]]], [$response->getStatusCode(), $this->decode($response)['errors'] ?? null], $message);
    }

    /** How many times the account was told its codes were failed until none goes. */
    private function told(): int
    {
        return Notification::query()->where('type', NoticeType::EmailCodesFailed->value)->count();
    }
}

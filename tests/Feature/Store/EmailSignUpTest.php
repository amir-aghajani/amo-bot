<?php

declare(strict_types=1);

namespace Tests\Feature\Store;

use App\Core\Mail\MailFailedException;
use App\Modules\Accounts\Models\AuthChallenge;
use App\Modules\Accounts\Models\CustomerSession;
use App\Modules\Accounts\Services\AuthChallenges;
use App\Modules\Accounts\Services\EmailSignIn;
use App\Modules\Accounts\Tasks\PruneAccountsTask;
use App\Modules\Auth\Exceptions\SignInRefusedException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Referrals\Services\ReferralService;
use App\Modules\Store\Models\Website;
use App\Modules\Telegram\Models\ReportMessage;
use App\Modules\Telegram\Reports\Topic;
use App\Modules\Telegram\Texts\BotText;
use App\Modules\Users\Models\User;
use App\Support\Persian;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\RecordingMailTransport;
use Tests\HttpTestCase;

/**
 * Email sign-up: a code to the address (or an "already registered" email, with the same answer), the code typed back
 * registering the account as every newcomer, tries and resends limited, and no sign-up while it is off or mail is down.
 */
final class EmailSignUpTest extends HttpTestCase
{
    private const FORM = ['first_name' => 'Sara', 'last_name' => 'Ahmadi', 'email' => 'sara@example.com', 'password' => 'sara-secret-1'];

    private Website $website;

    private RecordingMailTransport $mail;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->telegram();
        $this->mail = $this->mail();
        $this->website = $this->website(['email_signup' => true]);
    }

    public function testANewcomerSignsUpWithTheCodeTheirEmailCarried(): void
    {
        $this->reportGroup();
        $this->referralProgram();
        $referrer = $this->customer(['telegram_id' => 7070, 'first_name' => 'Owner']);
        $invite = $this->service(ReferralService::class)->codeFor($referrer);

        $response = $this->register(['email' => ' Sara@Example.COM ', 'referral_code' => strtoupper($invite)]);

        self::assertSame([202, ['expires_in' => AuthChallenges::CODE_SECONDS]], [$response->getStatusCode(), $this->decode($response)]);
        self::assertSame(1, User::query()->count(), 'nobody made yet: the address is not proven');
        [$email] = $this->mail->to('sara@example.com');
        self::assertSame('کد تایید ثبت‌نام در AmoBot', $email->getSubject());
        self::assertStringNotContainsString('Sara', (string) $email->getTextBody() . $email->getHtmlBody(), 'nothing in it the requester typed: a sign-up may name anyone\'s address');
        self::assertStringContainsString('dir="ltr"', (string) $email->getHtmlBody(), 'the code set apart, left to right');
        $code = RecordingMailTransport::codeIn($email);
        self::assertStringNotContainsString($code, (string) AuthChallenge::query()->sole()->secret_hash, 'the code is kept nowhere as it is');

        $signedUp = $this->verify(Persian::digits($code));

        self::assertSame(200, $signedUp->getStatusCode(), (string) $signedUp->getBody());
        $sara = User::query()->where('email', 'sara@example.com')->sole();
        $answer = $this->decode($signedUp);
        self::assertSame([
            'id' => $sara->id,
            'first_name' => 'Sara',
            'last_name' => 'Ahmadi',
            'telegram' => null,
            'email' => 'sara@example.com',
            'google' => false,
            'has_password' => true,
            'two_factor' => false,
            'phone' => null,
            'phone_exempt' => false,
            'balance' => '0.00',
            'created_at' => '2026-10-07T12:00:00+00:00',
        ], $answer['customer']);
        self::assertTrue(password_verify('sara-secret-1', (string) $sara->password_hash), 'the password as typed, hashed');
        self::assertSame([null, $referrer->id], [$sara->telegram_id, $sara->referred_by], 'no Telegram account; the code\'s owner brought her');
        $reports = ReportMessage::query()->where('topic', Topic::Users)->pluck('text')->all();
        self::assertCount(1, $reports, 'reported, as every newcomer is');
        self::assertStringContainsString("Sara Ahmadi · sara@example.com · \u{200E}<code>#{$sara->id}</code>", $reports[0], 'no Telegram profile to link: the name, the email, her number');
        self::assertStringContainsString('<code>7070</code>', $reports[0], 'with whoever brought her');
        self::assertSame([self::text(BotText::ReferralJoined)], $this->telegram()->sentTo(7070), 'who is told');

        $this->bearer($answer['token']);
        self::assertSame($answer['customer'], $this->decode($this->get($this->storeApi($this->website, '/me')))['customer']);
        $this->bearer(null);
        self::assertSame(422, $this->verify($code)->getStatusCode(), 'a code opens one account, once');
    }

    public function testAnAddressWithAnAccountGetsAnEmailSayingSoAndTheSameAnswer(): void
    {
        $this->webCustomer();

        $response = $this->register();

        self::assertSame([202, ['expires_in' => AuthChallenges::CODE_SECONDS]], [$response->getStatusCode(), $this->decode($response)], 'the answer tells nothing');
        [$email] = $this->mail->to(self::WEB_EMAIL);
        self::assertSame('حساب شما در AmoBot', $email->getSubject(), 'the address\'s owner learns it has an account');
        self::assertDoesNotMatchRegularExpression('/^\d{6}$/m', (string) $email->getTextBody(), 'no code');
        self::assertSame(1, AuthChallenge::query()->count(), 'one nobody was sent waits: guesses at it are counted as at a newcomer\'s');
        self::assertSame(1, User::query()->count());
    }

    public function testACodeTakesFiveTriesAndOneThatIsNoCodeTakesNone(): void
    {
        $this->register();
        $code = RecordingMailTransport::codeIn($this->mail->to('sara@example.com')[0]);
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->assertWrongCode($this->verify('not a code'));
        for ($try = 1; $try <= AuthChallenges::CODE_ATTEMPTS; $try++) {
            $this->assertWrongCode($this->verify($wrong), "try {$try}");
        }

        $this->assertWrongCode($this->verify($code), 'the right code, tried out');
        self::assertSame(0, User::query()->count());
    }

    /** Six digits open what they were sent for — that address, in that shop, for a sign-up —, for fifteen minutes. */
    public function testACodeOpensNoOtherAddressShopOrPurposeNorAnythingOnceExpired(): void
    {
        $agentsSite = CurrentBot::run($this->agentBot(), fn(): Website => $this->website(['email_signup' => true]));
        $this->register(['email' => 'victim@example.com']);
        $this->register();
        $code = RecordingMailTransport::codeIn($this->mail->to('sara@example.com')[0]);

        if ($code !== RecordingMailTransport::codeIn($this->mail->to('victim@example.com')[0])) {
            $this->assertWrongCode($this->verify($code, 'victim@example.com'), 'an address its holder never proved');
        }
        $this->assertWrongCode($this->postJson($this->storeApi($agentsSite, '/auth/register/verify'), ['email' => 'sara@example.com', 'code' => $code]), "in an agent's shop");
        $this->assertWrongCode($this->postJson($this->storeApi($this->website, '/auth/password/reset'), ['email' => 'sara@example.com', 'code' => $code, 'password' => 'a-new-secret']), "a reset's code it is not");

        Carbon::setTestNow(now()->addSeconds(AuthChallenges::CODE_SECONDS + 1));
        $this->assertWrongCode($this->verify($code), 'expired');
        self::assertSame(0, CurrentBot::everywhere(static fn(): int => User::query()->whereNotNull('email')->count()), 'no account made by any of them');
    }

    public function testSigningUpAgainReplacesTheCodeOnceAMinute(): void
    {
        $this->register();
        $first = RecordingMailTransport::codeIn($this->mail->to('sara@example.com')[0]);

        $soon = $this->register(['first_name' => 'Sarah']);
        self::assertSame(429, $soon->getStatusCode(), 'the address had a code a moment ago');
        self::assertLessThanOrEqual(60, (int) $soon->getHeaderLine('Retry-After'));
        self::assertCount(1, $this->mail->sent(), 'no second email');

        Carbon::setTestNow(now()->addSeconds(61));
        self::assertSame(202, $this->register(['first_name' => 'Sarah'])->getStatusCode());
        $second = RecordingMailTransport::codeIn($this->mail->to('sara@example.com')[1]);
        if ($first !== $second) {
            $this->assertWrongCode($this->verify($first), 'the first code is replaced');
        }
        self::assertSame(200, $this->verify($second)->getStatusCode());
        $sara = User::query()->sole();
        self::assertSame('Sarah', $sara->first_name, 'the account the last sign-up kept: the same password, the same person');
        self::assertTrue(password_verify(self::FORM['password'], (string) $sara->password_hash));
    }

    /**
     * A stranger signs the same address up while its owner is at it: the newest code, typed by the owner, never opens an
     * account whose password — or invite code, or name — the stranger chose. Their sign-ups agree on nothing but the
     * address, so the account has no password until its owner sets one.
     *
     * @param list<array{int, bool}> $signUps Seconds after the last, and whether the stranger makes it
     */
    #[DataProvider('contests')]
    public function testASignUpTwoPeopleMadeOpensAnAccountWithNobodysPassword(array $signUps): void
    {
        $this->referralProgram();
        $invite = $this->service(ReferralService::class)->codeFor($this->customer(['telegram_id' => 7070]));
        $stranger = ['first_name' => 'Mallory', 'password' => 'mallory-secret', 'referral_code' => $invite];

        foreach ($signUps as [$after, $strangers]) {
            Carbon::setTestNow(now()->addSeconds($after));
            $answer = $this->register($strangers ? $stranger : []);
            self::assertSame($after > 60 ? 202 : 429, $answer->getStatusCode(), 'the contest is told to nobody');
        }
        $emails = $this->mail->to('sara@example.com');
        $verified = $this->verify(RecordingMailTransport::codeIn($emails[array_key_last($emails)]));

        self::assertSame(200, $verified->getStatusCode(), (string) $verified->getBody());
        $answer = $this->decode($verified);
        self::assertFalse($answer['customer']['has_password'], 'which tells the website to ask for one');
        $sara = User::query()->where('email', 'sara@example.com')->sole();
        self::assertSame([null, null, null], [$sara->password_hash, $sara->first_name, $sara->referred_by], 'nothing the two did not agree on');
        foreach (['mallory-secret', self::FORM['password']] as $password) {
            self::assertSame(401, $this->postJson($this->storeApi($this->website, '/auth/login'), ['email' => 'sara@example.com', 'password' => $password])->getStatusCode());
        }

        $this->bearer($answer['token']);
        $set = $this->putJson($this->storeApi($this->website, '/me/password'), ['password' => 'sara-secret-2']);
        self::assertSame(200, $set->getStatusCode(), 'the owner, signed in by the code, sets one');
        self::assertTrue(password_verify('sara-secret-2', (string) $sara->refresh()->password_hash));
    }

    /** @return iterable<string, array{list<array{int, bool}>}> */
    public static function contests(): iterable
    {
        yield 'the stranger second' => [[[61, false], [61, true]]];
        yield 'the stranger first' => [[[61, true], [61, false]]];
        yield 'the stranger twice: agreeing with oneself settles nothing' => [[[61, false], [61, true], [61, true]]];
        yield "the owner refused within the stranger's minute" => [[[61, true], [10, false]]];
        yield 'once the first code expired' => [[[61, false], [AuthChallenges::CODE_SECONDS + 1, true]]];
    }

    public function testACodeTriedOutStillRemembersWhoseSignUpItWas(): void
    {
        $this->register();
        $code = RecordingMailTransport::codeIn($this->mail->to('sara@example.com')[0]);
        for ($try = 1; $try <= AuthChallenges::CODE_ATTEMPTS; $try++) {
            $this->assertWrongCode($this->verify($code === '000000' ? '111111' : '000000'));
        }

        Carbon::setTestNow(now()->addSeconds(61));
        self::assertSame(202, $this->register(['password' => 'mallory-secret'])->getStatusCode());
        self::assertSame(200, $this->verify(RecordingMailTransport::codeIn($this->mail->to('sara@example.com')[1]))->getStatusCode());

        self::assertNull(User::query()->sole()->password_hash, 'a stranger who used its tries up gains nothing by it');
    }

    /** The hourly prune takes no sign-up a stranger could then pass for: its owner may come back to the form hours later. */
    public function testASignUpIsRememberedHoursPastItsCode(): void
    {
        $this->register();
        Carbon::setTestNow(now()->addSeconds(AuthChallenges::CODE_SECONDS + 3600));
        $this->service(PruneAccountsTask::class)->run();

        self::assertSame(202, $this->register(['first_name' => 'Mallory', 'password' => 'mallory-secret'])->getStatusCode());
        self::assertSame(200, $this->verify(RecordingMailTransport::codeIn($this->mail->to('sara@example.com')[1]))->getStatusCode());
        self::assertNull(User::query()->sole()->password_hash);

        $this->register(['email' => 'reza@example.com']);
        Carbon::setTestNow(now()->addSeconds(AuthChallenges::CODE_SECONDS + AuthChallenges::SIGN_UP_REMEMBERED));
        $this->service(PruneAccountsTask::class)->run();
        self::assertSame(0, AuthChallenge::query()->count(), 'forgotten in the end');
    }

    public function testASignUpThatComesWhileTheLastOnesEmailIsStillGoingSendsNone(): void
    {
        // The same sign-up sent again while the mail server still talks to the first: the address's turn was taken
        // before its email went, so the second waits — one email, not two.
        $second = null;
        $first = $this->whileListening('eloquent.created: ' . AuthChallenge::class, function () use (&$second): void {
            if ($second === null) {
                $second = false; // what the second one raises is not this moment
                $second = $this->register();
            }
        }, fn(): ResponseInterface => $this->register());

        self::assertSame(202, $first->getStatusCode(), (string) $first->getBody());
        self::assertInstanceOf(ResponseInterface::class, $second);
        self::assertSame(429, $second->getStatusCode(), 'the address has a code on its way');
        self::assertCount(1, $this->mail->sent(), 'one email');
    }

    /**
     * The owner refused in the moment a stranger's sign-up took the address's turn and kept no code yet: the code that
     * then comes opens no account with the stranger's password. The same sign-up sent twice at once keeps its own.
     */
    #[DataProvider('secondsAtOnce')]
    public function testASignUpRefusedWhileAnotherIsOnItsWayToItsCodeContestsIt(string $first, bool $kept): void
    {
        $owner = null;
        $stranger = $this->whileListening(QueryExecuted::class, function (QueryExecuted $query) use (&$owner): void {
            if ($owner === null && preg_match('/^select .*auth_challenges/', $query->sql) === 1) {
                $owner = false;
                $owner = $this->register();
            }
        }, fn(): ResponseInterface => $this->register(['password' => $first]));
        self::assertInstanceOf(ResponseInterface::class, $owner);
        self::assertSame([202, 429], [$stranger->getStatusCode(), $owner->getStatusCode()]);

        self::assertSame(200, $this->verify(RecordingMailTransport::codeIn($this->mail->to('sara@example.com')[0]))->getStatusCode());

        $sara = User::query()->sole();
        self::assertSame($kept, $sara->password_hash !== null && password_verify($first, $sara->password_hash));
        self::assertSame('Sara', $sara->first_name, 'what both typed alike');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function secondsAtOnce(): iterable
    {
        yield "a stranger's" => ['mallory-secret', false];
        yield 'their own, sent twice' => [self::FORM['password'], true];
    }

    public function testEveryRefusalOfTheFormIsSaidAtOnce(): void
    {
        $response = $this->register(['first_name' => "\u{200C}", 'last_name' => str_repeat('ن', 65), 'email' => 'sara@', 'password' => 'short']);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([
            'email' => ['ایمیل درست نیست؛ آن را مثل name@example.com بنویسید.'],
            'first_name' => ['نام را وارد کنید.'],
            'last_name' => ['نام خانوادگی حداکثر 64 کاراکتر است.'],
            'password' => ['رمز عبور باید دست‌کم 8 کاراکتر باشد.'],
        ], $this->decode($response)['errors']);
        self::assertSame([], $this->mail->sent());
    }

    public function testNoSignUpWhileItIsOffOrNoEmailGoesOut(): void
    {
        $this->website->forceFill(['email_signup' => false])->save();
        $off = $this->register();
        self::assertSame([422, SignInRefusedException::EMAIL_OFF], [$off->getStatusCode(), $this->decode($off)['message']]);

        $this->website->forceFill(['email_signup' => true])->save();
        $this->config(['mail.from_address' => '']);
        $noMail = $this->register();
        self::assertSame([503, SignInRefusedException::MAIL_OFF], [$noMail->getStatusCode(), $this->decode($noMail)['message']]);
        self::assertSame([], $this->mail->sent());
    }

    public function testAnEmailThatDidNotGoIsAskedForAgainAtOnce(): void
    {
        $this->mail->failing('Connection could not be established with host "mail.example.com:587"');

        $failed = $this->register();

        self::assertSame([502, MailFailedException::MESSAGE], [$failed->getStatusCode(), $this->decode($failed)['message']], 'the customer is told it did not go, never why');
        $this->mail->failing(null);
        self::assertSame(202, $this->register()->getStatusCode(), 'no minute to wait for an email that never went');
    }

    public function testAnAddressAnotherSignUpTookMeanwhileIsA409(): void
    {
        $this->register();
        $code = RecordingMailTransport::codeIn($this->mail->to('sara@example.com')[0]);
        $this->webCustomer();

        $response = $this->verify($code);

        self::assertSame([409, SignInRefusedException::EMAIL_TAKEN], [$response->getStatusCode(), $this->decode($response)['message']]);
        self::assertSame(1, User::query()->count());
        self::assertSame(0, CustomerSession::query()->count());
    }

    public function testAnAgentsWebsiteSignsUpItsOwnShopsCustomersSignedWithItsName(): void
    {
        $bot = $this->agentBot();
        $website = CurrentBot::run($bot, fn(): Website => $this->website(['email_signup' => true]));
        $this->webCustomer();

        $response = $this->postJson($this->storeApi($website, '/auth/register'), self::FORM);

        self::assertSame(202, $response->getStatusCode());
        [$email] = $this->mail->to(self::WEB_EMAIL);
        self::assertSame('کد تایید ثبت‌نام در فروشگاه نماینده', $email->getSubject(), "the main shop's customer is no customer of the agent's: a code, in the agent's shop's name");
        self::assertSame('فروشگاه نماینده', $email->getFrom()[0]->getName(), 'from the shop the email is about');
        $verified = $this->postJson($this->storeApi($website, '/auth/register/verify'), ['email' => self::WEB_EMAIL, 'code' => RecordingMailTransport::codeIn($email)]);
        self::assertSame(200, $verified->getStatusCode());
        self::assertSame(1, CurrentBot::run($bot, static fn(): int => User::query()->where('email', self::WEB_EMAIL)->count()));
    }

    /** @param array<string, string> $fields */
    private function register(array $fields = []): ResponseInterface
    {
        return $this->postJson($this->storeApi($this->website, '/auth/register'), $fields + self::FORM);
    }

    private function verify(string $code, string $email = 'sara@example.com'): ResponseInterface
    {
        return $this->postJson($this->storeApi($this->website, '/auth/register/verify'), ['email' => $email, 'code' => $code]);
    }

    private function assertWrongCode(ResponseInterface $response, string $message = ''): void
    {
        self::assertSame([422, ['code' => [EmailSignIn::WRONG_CODE]]], [$response->getStatusCode(), $this->decode($response)['errors'] ?? null], $message);
    }
}

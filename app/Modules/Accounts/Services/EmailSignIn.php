<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Core\Captcha\CaptchaUnavailableException;
use App\Core\Exceptions\TooManyAttemptsException;
use App\Core\Exceptions\ValidationException;
use App\Core\Mail\MailAfterResponse;
use App\Core\Mail\Mailer;
use App\Core\Mail\MailFailedException;
use App\Modules\Accounts\Contracts\SignInSite;
use App\Modules\Accounts\DTO\SignedIn;
use App\Modules\Accounts\DTO\TwoFactorChallenge;
use App\Modules\Accounts\Enums\CaptchaAction;
use App\Modules\Accounts\Enums\ChallengePurpose;
use App\Modules\Accounts\Enums\SignInMethod;
use App\Modules\Accounts\Exceptions\AccountRefusedException;
use App\Modules\Accounts\Mail\AlreadyRegistered;
use App\Modules\Accounts\Mail\LinkEmailCode;
use App\Modules\Accounts\Mail\NoAccount;
use App\Modules\Accounts\Mail\PasswordResetCode;
use App\Modules\Accounts\Mail\SignUpCode;
use App\Modules\Accounts\Models\CustomerSession;
use App\Modules\Auth\Exceptions\SignInRefusedException;
use App\Modules\Auth\Services\SignInThrottle;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Services\Bots;
use App\Modules\Notifications\Services\CustomerNotifier;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\Customers;
use App\Modules\Users\Services\StaffAccounts;
use App\Support\Email;
use App\Support\Input;
use App\Support\Password;
use App\Support\Persian;
use Illuminate\Database\UniqueConstraintViolationException;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Signing up and in on the website with an email and a password, and a signed-in customer's own email and password.
 * Every stored address is proven by a six-digit code emailed to it, and no answer — nor its time — tells whether an
 * address has an account. Every email is held to its budgets before it goes, given back when none went (emailCode());
 * every six-digit code typed while one waits is counted against the address's budget of wrong codes before it is judged
 * (code()).
 */
final class EmailSignIn
{
    public const WRONG_CODE = 'کد درست نیست یا منقضی شده است.';

    public const WRONG_PASSWORD = 'رمز عبور درست نیست.';

    /** The account's password asked again before a change (confirm()), and left blank. */
    public const NO_PASSWORD = 'رمز عبور حساب را وارد کنید.';

    /** How long a sign-up refused for now is remembered for one still being kept: longer than any request takes. */
    private const REFUSED_SECONDS = 120;

    /**
     * Bcrypt hashes of nothing anyone knows, at PASSWORD_DEFAULT's costs — 10 before PHP 8.4, 12 since. An address without
     * an account is checked against the one at the running PHP's cost (nobody()), so it answers as slowly as a wrong
     * password.
     */
    private const NOBODY = [
        '$2y$10$1MJJ8KlqfAULLnoAN.u6guudmvJ0/gdPoDsMhKbD8KbFJsqbQzSrK',
        '$2y$12$IuRTkh01D4edR0VFyylU4u6G8FOtmPOjbXE2WNIznhp1KUKrKYxP2',
    ];

    public function __construct(
        private readonly AuthChallenges $challenges,
        private readonly Customers $customers,
        private readonly CustomerSessions $sessions,
        private readonly SignInThrottle $throttle,
        private readonly Captcha $captcha,
        private readonly Mailer $mailer,
        private readonly Bots $bots,
        private readonly CustomerNotifier $notifier,
        private readonly MailAfterResponse $later,
        private readonly StaffAccounts $staff,
    ) {}

    /**
     * A sign-up's first step: a code to the address — or, when it has an account, an email saying so; the answer is the
     * same either way. How long the code waits.
     *
     * @param array<string, mixed> $input {first_name, last_name?, email, password, referral_code?, captcha?}
     * @throws SignInRefusedException 422 email sign-up off; 503 the shop's email does not go out, or its budget is spent
     * @throws ValidationException 422 under the fields, the captcha's too
     * @throws CaptchaUnavailableException 503 the captcha could not be judged
     * @throws TooManyAttemptsException 429 the address had a code a moment ago, or it — or this network — had its emails
     * @throws MailFailedException 502 the email did not go
     */
    public function register(SignInSite $site, ServerRequestInterface $request, array $input): int
    {
        if (!$site->allowsEmailSignUp()) {
            throw SignInRefusedException::emailOff();
        }
        if (!$this->mailer->ready()) {
            throw SignInRefusedException::mailOff();
        }

        $errors = [];
        $email = self::email($input, $errors);
        $firstName = AccountNames::first($input, $errors);
        $lastName = AccountNames::last($input, $errors);
        $password = self::newPassword($input, $errors);
        ValidationException::ifAny($errors);
        assert($email !== null && $firstName !== null);

        $this->captcha->check($site, $request, $input, CaptchaAction::SignUp);
        $referralCode = ProviderSignIn::referralCode($input);
        $shop = $this->bots->name($site->shop());
        $account = ['first_name' => $firstName, 'last_name' => $lastName, 'referral_code' => $referralCode];

        try {
            $this->emailCode($request, $email, function () use ($email, $account, $password, $shop): void {
                // Hashed, compared and kept either way: an address with an account answers no sooner than one without, and
                // a code nobody was sent waits for it, so guesses at either are counted alike (code()).
                $hash = Password::hash($password);
                $contested = $this->contested($email, $password);
                $kept = $contested === null ? $account + ['password_hash' => $hash] : self::agreed($account, $contested);
                $code = $this->challenges->issueCode(ChallengePurpose::SignUp, $email, null, $kept, AuthChallenges::CODE_SECONDS);
                // One refused before the code was kept had nothing to mark, and left what it would have kept.
                foreach ($this->challenges->keptNow(ChallengePurpose::SignUpRefused, $email) as $refused) {
                    if (!self::same($refused, $password)) {
                        $this->challenges->keepInstead(ChallengePurpose::SignUp, $email, self::agreed(array_intersect_key($kept, $account), $refused));

                        break;
                    }
                }
                $this->mailer->send(User::query()->where('email', $email)->exists() ? AlreadyRegistered::message($email, $shop) : SignUpCode::message($email, $shop, $code));
            });
        } catch (TooManyAttemptsException|SignInRefusedException $e) {
            // Refused, this sign-up sends no code; but the code already in the inbox may be another's, and must not open
            // the account they chose a password for. Nor may one still being kept: left first and looked for second, while
            // the other keeps its own first and looks second, so at least one of the two sees the other.
            if ($this->throttle->comparing($request)) {
                $this->challenges->issue(ChallengePurpose::SignUpRefused, $email, null, $account + ['password_hash' => Password::hash($password)], self::REFUSED_SECONDS);
                $contested = $this->contested($email, $password);
                if ($contested !== null) {
                    $this->challenges->keepInstead(ChallengePurpose::SignUp, $email, self::agreed($account, $contested));
                }
            }

            throw $e;
        }

        return AuthChallenges::CODE_SECONDS;
    }

    /**
     * A sign-up's last step: the code typed back registers the account it kept (Customers::byEmail(), as every newcomer)
     * and signs it in — without a password when the sign-up was contested(): the customer, whose address the code proved,
     * sets one afterwards (changePassword(), reset()).
     *
     * @param array<string, mixed> $input {email, code}
     * @throws SignInRefusedException 422 email sign-up off; 409 the address has an account since
     * @throws ValidationException 422 on `email`; on `code`: wrong, expired, spent or tried out
     * @throws TooManyAttemptsException 429 while the address or the account must wait
     */
    public function verify(SignInSite $site, ServerRequestInterface $request, array $input): SignedIn
    {
        if (!$site->allowsEmailSignUp()) {
            throw SignInRefusedException::emailOff();
        }

        $errors = [];
        $email = self::email($input, $errors);
        ValidationException::ifAny($errors);
        assert($email !== null);

        $account = $this->code(ChallengePurpose::SignUp, $email, $request, $input);

        try {
            $user = $this->customers->byEmail(
                $email,
                is_string($account['password_hash'] ?? null) ? $account['password_hash'] : null,
                Customers::profile(null, $account['first_name'] ?? null, $account['last_name'] ?? null),
                is_string($account['referral_code'] ?? null) ? $account['referral_code'] : null,
            );
        } catch (UniqueConstraintViolationException) {
            throw SignInRefusedException::emailTaken();
        }

        return $this->sessions->open($user, $request, SignInMethod::Password);
    }

    /**
     * A sign-in with an address and its password; for an account with two-factor sign-in, its second step's challenge.
     * The hash is made again when PHP's default cost moved on.
     *
     * @param array<string, mixed> $input {email, password, captcha?}
     * @throws SignInRefusedException 401 not the address and password of an account; 403 banned
     * @throws ValidationException 422 under the fields, the captcha's too
     * @throws CaptchaUnavailableException 503 the captcha could not be judged
     * @throws TooManyAttemptsException 429 while the address or the account must wait
     */
    public function login(SignInSite $site, ServerRequestInterface $request, array $input): SignedIn|TwoFactorChallenge
    {
        $errors = [];
        $email = self::email($input, $errors);
        $password = Input::password($input, 'password');
        if ($password === '') {
            $errors['password'][] = 'رمز عبور را وارد کنید.';
        }
        ValidationException::ifAny($errors);
        assert($email !== null);

        $this->throttle->check(SignInThrottle::WEBSITE, $request, $email);
        $this->captcha->check($site, $request, $input, CaptchaAction::SignIn);

        $user = User::query()->where('email', $email)->whereNotNull('password_hash')->first();
        $hash = $user->password_hash ?? self::nobody();
        // Checked against a hash either way: an address without an account answers no sooner than a wrong password.
        if (!$this->throttle->password(SignInThrottle::WEBSITE, $request, $email, static fn(): bool => password_verify($password, $hash) && $user !== null)) {
            throw SignInRefusedException::wrongEmailOrPassword();
        }
        assert($user !== null);
        if ($user->isBanned()) {
            throw SignInRefusedException::banned();
        }
        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            $user->password_hash = Password::hash($password);
        }
        $this->customers->seen($user);

        return $user->hasTwoFactor() ? $this->challenges->secondStep($user) : $this->sessions->open($user, $request, SignInMethod::Password);
    }

    /**
     * A forgotten password: a code to an address with an account, or a "no account here" email (NoAccount, once a day an
     * address — later asks that day send nothing but count the same). The answer is the same either way, and where PHP
     * closes a request early the email goes after it (MailAfterResponse), so its time cannot tell an address that is sent
     * nothing either: one that does not go then gives back what it counted, and is logged. How long a code waits.
     *
     * @param array<string, mixed> $input {email, captcha?}
     * @throws SignInRefusedException 503 the shop's email does not go out, or its budget is spent
     * @throws ValidationException 422 on `email`, on `captcha`
     * @throws CaptchaUnavailableException 503 the captcha could not be judged
     * @throws TooManyAttemptsException 429 the address had a code a moment ago, or it — or this network — had its emails
     * @throws MailFailedException 502 the email did not go (sent before the answer)
     */
    public function forgot(SignInSite $site, ServerRequestInterface $request, array $input): int
    {
        if (!$this->mailer->ready()) {
            throw SignInRefusedException::mailOff();
        }
        $errors = [];
        $email = self::email($input, $errors);
        ValidationException::ifAny($errors);
        assert($email !== null);

        $this->captcha->check($site, $request, $input, CaptchaAction::PasswordReset);
        $shop = $this->bots->name($site->shop());
        // Given back in this shop's budgets, whenever the email turns out not to have gone.
        $bot = CurrentBot::id();
        $this->emailCode($request, $email, function () use ($request, $email, $shop, $bot): void {
            $user = User::query()->where('email', $email)->first();
            if ($user === null) {
                // A code nobody was sent waits all the same: guesses at it are counted as at an account's (code()).
                $this->challenges->issueCode(ChallengePurpose::PasswordReset, $email, null, [], AuthChallenges::CODE_SECONDS);
                $this->throttle->noAccountEmail($email, fn() => $this->later->send(NoAccount::message($email, $shop), fn() => CurrentBot::run($bot, function () use ($request, $email): void {
                    $this->throttle->noAccountEmailNotSent($email);
                    $this->throttle->emailNotSent($request, $email);
                })));

                return;
            }
            $code = $this->challenges->issueCode(ChallengePurpose::PasswordReset, $email, $user, [], AuthChallenges::CODE_SECONDS);
            $this->later->send(PasswordResetCode::message($email, $shop, $code), fn() => CurrentBot::run($bot, fn() => $this->throttle->emailNotSent($request, $email)));
        });

        return AuthChallenges::CODE_SECONDS;
    }

    /**
     * A new password with the code forgot() sent: set, every session of the account ended, this device signed in, the
     * customer told. With two-factor sign-in on, nothing changes yet: the new hash waits in the second step's challenge
     * and only that step sets it (TwoFactor::signIn()). Without it, an account that holds a role in running the shop gets
     * none this way: its ways in change from a strong sign-in alone, and a mailbox is none.
     *
     * @param array<string, mixed> $input {email, code, password}
     * @throws SignInRefusedException 403 banned, or a role on an account without two-factor sign-in
     * @throws ValidationException 422 under the fields; on `code`: wrong, expired, spent or tried out
     * @throws TooManyAttemptsException 429 while the address or the account must wait
     */
    public function reset(SignInSite $site, ServerRequestInterface $request, array $input): SignedIn|TwoFactorChallenge
    {
        $errors = [];
        $email = self::email($input, $errors);
        $password = self::newPassword($input, $errors);
        ValidationException::ifAny($errors);
        assert($email !== null);

        $this->code(ChallengePurpose::PasswordReset, $email, $request, $input);
        $user = User::query()->where('email', $email)->first() ?? throw ValidationException::on('code', self::WRONG_CODE);
        if ($user->isBanned()) {
            throw SignInRefusedException::banned();
        }
        if ($user->hasTwoFactor()) {
            return $this->challenges->secondStep($user, [TwoFactor::NEW_PASSWORD => Password::hash($password)]);
        }
        if ($this->staff->holds($user)) {
            throw SignInRefusedException::staffReset();
        }

        $user->password_hash = Password::hash($password);
        $this->customers->seen($user);
        $this->sessions->endAll($user);
        $this->notifier->passwordChanged($user);

        return $this->sessions->open($user, $request, SignInMethod::Password);
    }

    /**
     * The signed-in customer sets or changes their password. The account needs an email (the password signs in with it);
     * a current password, when there is one, must be typed and right (confirm()). Every other session ends; the customer
     * is notified.
     *
     * @param array<string, mixed> $input {current_password?, password}
     * @throws AccountRefusedException 422 no email on the account
     * @throws ValidationException 422 under the fields
     * @throws TooManyAttemptsException 429 while the address or the account must wait
     */
    public function changePassword(User $user, CustomerSession $current, ServerRequestInterface $request, array $input): User
    {
        if ($user->email === null) {
            throw AccountRefusedException::needsEmail();
        }

        $errors = [];
        $password = self::newPassword($input, $errors);
        $typed = Input::password($input, 'current_password');
        if ($user->password_hash !== null && $typed === '') {
            $errors['current_password'][] = 'رمز عبور فعلی را وارد کنید.';
        }
        ValidationException::ifAny($errors);
        if ($user->password_hash !== null) {
            $this->confirm($user, $request, $typed, 'current_password');
        }

        $user->forceFill(['password_hash' => Password::hash($password)])->save();
        $this->sessions->endOthers($user, $current);
        $this->notifier->passwordChanged($user);

        return $user;
    }

    /**
     * Check the account's password typed again before a change it guards. A wrong one is refused under `$field` and counts
     * as a failed sign-in against the address and the account, so this is no way around the sign-in throttle.
     *
     * @throws ValidationException 422 on `$field`
     * @throws TooManyAttemptsException 429 while the address or the account must wait
     */
    public function confirm(User $user, ServerRequestInterface $request, string $password, string $field): void
    {
        if ($password === '') {
            throw ValidationException::on($field, self::NO_PASSWORD);
        }
        $hash = $user->password_hash;
        if (!$this->throttle->password(SignInThrottle::WEBSITE, $request, $user->email, static fn(): bool => $hash !== null && password_verify($password, $hash))) {
            throw ValidationException::on($field, self::WRONG_PASSWORD);
        }
    }

    /**
     * Email a code to an address a signed-in customer adds to their account (the account has none), keeping the hash of
     * the password chosen for it. The code goes whether or not another account has the address: it is proven first. How
     * long the code waits.
     *
     * @param array<string, mixed> $input {email, password}
     * @throws AccountRefusedException 422 the account has an email
     * @throws SignInRefusedException 503 the shop's email does not go out, or its budget is spent
     * @throws ValidationException 422 under the fields
     * @throws TooManyAttemptsException 429 the address had a code a moment ago, or it, this network or this account had its emails
     * @throws MailFailedException 502 the email did not go
     */
    public function sendLinkCode(SignInSite $site, ServerRequestInterface $request, User $user, array $input): int
    {
        if ($user->email !== null) {
            throw AccountRefusedException::hasEmail();
        }
        if (!$this->mailer->ready()) {
            throw SignInRefusedException::mailOff();
        }
        $errors = [];
        $email = self::email($input, $errors);
        $password = self::newPassword($input, $errors);
        ValidationException::ifAny($errors);
        assert($email !== null);

        $shop = $this->bots->name($site->shop());
        $this->emailCode($request, $email, function () use ($email, $user, $password, $shop): void {
            $code = $this->challenges->issueCode(ChallengePurpose::LinkEmail, $email, $user, ['password_hash' => Password::hash($password)], AuthChallenges::CODE_SECONDS);
            $this->mailer->send(LinkEmailCode::message($email, $shop, $code));
        }, $user);

        return AuthChallenges::CODE_SECONDS;
    }

    /**
     * The code sendLinkCode() sent, typed back by the account it was sent for: the address proven theirs, and the hash of
     * the password they chose for it.
     *
     * @param array<string, mixed> $input {email, code}
     * @return array{email: string, password_hash: string}
     * @throws AccountRefusedException 422 the account has an email
     * @throws ValidationException 422 on `email`; on `code`: wrong, expired, spent, tried out or another account's
     * @throws TooManyAttemptsException 429 while the address or the account must wait
     */
    public function proveLink(ServerRequestInterface $request, User $user, array $input): array
    {
        if ($user->email !== null) {
            throw AccountRefusedException::hasEmail();
        }
        $errors = [];
        $email = self::email($input, $errors);
        ValidationException::ifAny($errors);
        assert($email !== null);

        $kept = $this->code(ChallengePurpose::LinkEmail, $email, $request, $input, $user);
        if (!is_string($kept['password_hash'] ?? null)) {
            throw ValidationException::on('code', self::WRONG_CODE);
        }

        return ['email' => $email, 'password_hash' => $kept['password_hash']];
    }

    /**
     * What the address's last sign-up kept, when it may be someone else's than the one typing `$password`: it kept another
     * password, or was contested itself. Null when there is none, or it is the same person's (the same password).
     *
     * The code goes to the address whoever asked for it, so of two sign-ups of one address the owner cannot tell whose
     * code they type: a stranger's, sent after theirs or before it, would open an account with the stranger's password.
     * A code expired or tried out counts too, or a stranger would wait for it to expire or use its tries up.
     *
     * @return array<string, mixed>|null
     */
    private function contested(string $email, string $password): ?array
    {
        $earlier = $this->challenges->lastKept(ChallengePurpose::SignUp, $email);

        return self::same($earlier, $password) ? null : $earlier;
    }

    /**
     * Whether a sign-up kept `$password`. Checked against a hash either way: the time tells nobody whether the address
     * has a sign-up waiting.
     *
     * @param array<string, mixed>|null $kept
     */
    private static function same(?array $kept, string $password): bool
    {
        $hash = $kept['password_hash'] ?? null;

        return password_verify($password, is_string($hash) ? $hash : self::nobody()) && is_string($hash);
    }

    /**
     * What a contested sign-up keeps: only what both typed alike, and no password — a name or an invite code of the
     * stranger's is no more the owner's choice than the password is.
     *
     * @param array<string, string|null> $account first_name, last_name, referral_code
     * @param array<string, mixed> $earlier contested()
     * @return array<string, string|null>
     */
    private static function agreed(array $account, array $earlier): array
    {
        return ['password_hash' => null] + array_filter($account, static fn(?string $typed, string $field): bool => $typed === ($earlier[$field] ?? null), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Send an email to `$address` by `$send`, its budgets counted first (SignInThrottle::emailing(); `$askedBy`, a
     * signed-in customer adding an email, has a budget too). The address's turn is taken before the mail server is asked,
     * so requests that come meanwhile send nothing of their own; everything counted is given back when no email went.
     *
     * @param \Closure(): void $send
     * @throws TooManyAttemptsException 429 the address had a code a moment ago, or it, the network or the account had its emails
     * @throws SignInRefusedException 503 the shop's or the installation's budget is spent
     * @throws MailFailedException 502 the email did not go
     */
    private function emailCode(ServerRequestInterface $request, string $address, \Closure $send, ?User $askedBy = null): void
    {
        $this->throttle->emailing($request, $address, $askedBy?->id);

        try {
            $send();
        } catch (\Throwable $e) {
            $this->throttle->emailNotSent($request, $address, $askedBy?->id);

            throw $e;
        }
    }

    /**
     * Take back the code typed for `$email` (with `$holder`, only one sent for that account): what was kept with it.
     *
     * Something that is not six digits takes no try off the real code nor off the budget. A six-digit code is counted
     * against the address's (and the holder's) budget of wrong codes before it is judged — spent, a 429 whatever it is,
     * and the address's account notified once a day — and gives its count back when right; but only while a code waits to
     * be tried (AuthChallenges::liveCode()): with none, a guess opens nothing whatever it is, so it costs the address
     * nothing — or a stranger guessing blind would keep its owner from resetting their password or signing up. What waits
     * tells nobody whether the address has an account: one without gets a code nobody was sent (register(), forgot()). A
     * wrong one also counts as a failed sign-in: against the address while a code waited, against this network alone
     * otherwise.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws ValidationException 422 on `code`
     * @throws TooManyAttemptsException
     */
    private function code(ChallengePurpose $purpose, string $email, ServerRequestInterface $request, array $input, ?User $holder = null): array
    {
        $code = Persian::latinDigits(Input::text($input, 'code'));
        if ($code === '') {
            throw ValidationException::on('code', 'کدی را که به ایمیل‌تان فرستاده شد وارد کنید.');
        }
        $this->throttle->check(SignInThrottle::WEBSITE, $request, $email);

        $kept = null;
        $waiting = preg_match('/^\d{6}$/D', $code) === 1 && $this->challenges->liveCode($purpose, $email, $holder) !== null;
        if ($waiting) {
            $this->throttle->emailedCode($email, $holder?->id, fn() => $this->codesFailed($email));
            $kept = $this->challenges->checkCode($purpose, $email, $code, $holder);
            if ($kept !== null) {
                $this->throttle->emailedCodeOpened($email, $holder?->id);
            }
        }
        if ($kept === null) {
            $this->throttle->failed(SignInThrottle::WEBSITE, $request, $waiting ? $email : null);

            throw ValidationException::on('code', self::WRONG_CODE);
        }

        return $kept;
    }

    /** The codes emailed to `$address` ran out their budget: notify its account in this shop, if any. */
    private function codesFailed(string $address): void
    {
        $owner = User::query()->where('email', $address)->first();
        if ($owner !== null) {
            $this->notifier->emailCodesFailed($owner);
        }
    }

    /**
     * The new password typed under `password`, or why it cannot be one (App\Support\Password) under it.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function newPassword(array $input, array &$errors): string
    {
        $password = Input::password($input, 'password');
        $problem = Password::problem($password);
        if ($problem !== null) {
            $errors['password'][] = $problem;
        }

        return $password;
    }

    /** The NOBODY hash at this PHP's default cost (else the dearest), so checking it costs what a real one does. */
    private static function nobody(): string
    {
        foreach (self::NOBODY as $hash) {
            if (!password_needs_rehash($hash, PASSWORD_DEFAULT)) {
                return $hash;
            }
        }

        return self::NOBODY[array_key_last(self::NOBODY)];
    }

    /**
     * The form's address as the shop keeps one (App\Support\Email); null, with why under `email`.
     *
     * @param array<string, mixed> $input
     * @param array<string, list<string>> $errors
     */
    private static function email(array $input, array &$errors): ?string
    {
        $typed = Input::text($input, 'email');
        $problem = Email::problem($typed);
        if ($problem !== null) {
            $errors['email'][] = $problem;

            return null;
        }

        return Email::of($typed);
    }
}

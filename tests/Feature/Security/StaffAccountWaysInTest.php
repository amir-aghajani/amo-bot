<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Core\Security\Totp;
use App\Modules\Accounts\Enums\SignInMethod;
use App\Modules\Accounts\Enums\WayIn;
use App\Modules\Accounts\Exceptions\AccountRefusedException;
use App\Modules\Accounts\Http\RecentSignInMiddleware;
use App\Modules\Accounts\Http\StaffSignInMiddleware;
use App\Modules\Accounts\Models\AccountMerge;
use App\Modules\Accounts\Models\CustomerSession;
use App\Modules\Accounts\Services\AccountMerger;
use App\Modules\Accounts\Services\CustomerSessions;
use App\Modules\Accounts\Services\Identities;
use App\Modules\Agency\Enums\AgencyRequestStatus;
use App\Modules\Agency\Services\AgencyActions;
use App\Modules\Auth\Exceptions\SignInRefusedException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Bots\Models\Bot;
use App\Modules\Store\Http\StaffMiddleware;
use App\Modules\Store\Models\Website;
use App\Modules\Telegram\Admin\AdminSeats;
use App\Modules\Telegram\Admin\OwnerLinks;
use App\Modules\Telegram\Admin\SeatKind;
use App\Modules\Users\Enums\UserRole;
use App\Modules\Users\Exceptions\AccountChangedException;
use App\Modules\Users\Models\User;
use App\Modules\Users\Services\UserActions;
use App\Modules\Users\Services\UserDirectory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\ResponseInterface;
use Tests\Fakes\RecordingMailTransport;
use Tests\Feature\Store\WebsiteSignIns;
use Tests\HttpTestCase;
use Tests\Support\FakeGoogleLogin;
use Tests\Support\FakeTelegramLogin;

/**
 * An account that holds a role in running a shop — an admin's, an agent's, one linked as the owner — on the shop's
 * website: its ways in change from a session signed in strongly alone, whatever a weak one proves since; its Telegram
 * account, which the role was given to, is never taken off or replaced there; and no merge brings the role to anyone, nor
 * anyone's sessions to it. So one SMS read, or one password stolen, makes nobody a manager.
 */
final class StaffAccountWaysInTest extends HttpTestCase
{
    use WebsiteSignIns;

    private const PHONE = '+989121234567';
    private const ADMIN_TELEGRAM = 7001;
    private const STRANGER = 666_000_666;

    private Website $website;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-10-07 12:00:00');
        $this->telegram();
        $this->telegramLogin();
        $this->website = $this->website(['phone_login' => true, 'google_client_id' => self::GOOGLE_CLIENT_ID, 'email_signup' => true]);
    }

    public function testOneSmsReadOnAnAdminsNumberMakesNobodyTheOwnerInTheBot(): void
    {
        $admin = $this->customer(['telegram_id' => self::ADMIN_TELEGRAM, 'phone' => self::PHONE, 'role' => UserRole::Admin]);
        $this->signInBySms();

        self::assertSame(403, $this->deleteJson($this->api('/me/identities/telegram'))->getStatusCode());
        self::assertSame(403, $this->linkTelegram(self::STRANGER)->getStatusCode());

        self::assertSame([self::ADMIN_TELEGRAM, UserRole::Admin], [$admin->refresh()->telegram_id, $admin->role]);
        self::assertNull($this->seatOf(self::STRANGER));
        self::assertSame(SeatKind::Owner, $this->seatOf(self::ADMIN_TELEGRAM), 'the admin manages on');
    }

    public function testOneSmsReadOnAnAgentsNumberMakesNobodyTheAgentInTheirBot(): void
    {
        $bot = $this->agentBot();
        $agent = User::query()->findOrFail($bot->user_id);
        $agent->forceFill(['phone' => self::PHONE])->save();
        $this->signInBySms();

        self::assertSame(403, $this->deleteJson($this->api('/me/identities/telegram'))->getStatusCode());
        self::assertSame(403, $this->linkTelegram(self::STRANGER)->getStatusCode());

        $fresh = Bot::query()->with('agent')->findOrFail($bot->id);
        self::assertNull(CurrentBot::run($fresh, fn(): ?SeatKind => $this->seatOf(self::STRANGER)));
        self::assertSame(SeatKind::Agent, CurrentBot::run($fresh, fn(): ?SeatKind => $this->seatOf((int) $agent->telegram_id)));
    }

    public function testAPasswordAloneNeverMakesItselfTheStrongSignInTheAdminApiAsks(): void
    {
        $this->website->forceFill(['staff_enabled' => true])->save();
        $admin = $this->webCustomer(['role' => UserRole::Admin, 'telegram_id' => self::ADMIN_TELEGRAM]);
        $this->bearer($this->decode($this->postJson($this->api('/auth/login'), ['email' => self::WEB_EMAIL, 'password' => self::WEB_PASSWORD]))['token']);

        $this->assertWeak($this->postJson($this->api('/me/2fa/setup')));
        $this->assertWeak($this->postJson($this->api('/me/2fa/enable'), ['code' => '123456']));
        $this->assertWeak($this->linkGoogle());
        self::assertSame(200, $this->postJson($this->api('/me/reauthenticate'), ['method' => 'password', 'password' => self::WEB_PASSWORD])->getStatusCode());

        self::assertSame(403, $this->get($this->api('/admin/users'))->getStatusCode());
        self::assertFalse($admin->refresh()->hasTwoFactor());
        self::assertNull($admin->google_sub);
    }

    /**
     * How a session proved who it is is settled at its sign-in: what is proven on it since makes it recent, never strong.
     */
    public function testWhatAnAdminProvesOnAWeakSessionMakesItRecentButNeverStrong(): void
    {
        $this->website->forceFill(['staff_enabled' => true])->save();
        $admin = $this->webCustomer(['role' => UserRole::Admin, 'telegram_id' => self::ADMIN_TELEGRAM]);
        $secret = $this->twoFactorOn($this->website, $admin)['secret'];
        $this->bearer($this->customerSession($admin, ['authenticated_at' => now()->subHour()]));

        Carbon::setTestNow(now()->addSeconds(31));
        self::assertSame(200, $this->postJson($this->api('/me/reauthenticate'), ['method' => 'password', 'password' => self::WEB_PASSWORD, 'code' => Totp::code($secret)])->getStatusCode());
        self::assertSame(200, $this->postJson($this->api('/me/reauthenticate'), ['method' => 'telegram'] + $this->telegramProof(self::ADMIN_TELEGRAM))->getStatusCode());

        $session = CustomerSession::query()->sole();
        self::assertSame(SignInMethod::Password, $session->method);
        self::assertTrue(CustomerSessions::isRecent($session));
        self::assertSame(StaffMiddleware::SIGN_IN_STRONGLY, $this->decode($this->get($this->api('/admin/users')))['message']);

        // Signed in with Telegram, a session of its own: strong.
        $this->bearer($this->decode($this->postJson($this->api('/auth/telegram'), $this->telegramProof(self::ADMIN_TELEGRAM)))['token']);
        self::assertSame(200, $this->get($this->api('/admin/users'))->getStatusCode());
        self::assertSame(200, $this->linkGoogle()->getStatusCode(), 'and it changes the ways in');
    }

    /** A customer's account keeps what the wiki promises: a strong way proven makes the session strong. */
    public function testACustomersSessionIsStillMadeStrongByAStrongWayProvenOnIt(): void
    {
        $this->bearer($this->customerSession($this->webCustomer(['telegram_id' => 7002])));

        self::assertSame(200, $this->postJson($this->api('/me/reauthenticate'), ['method' => 'telegram'] + $this->telegramProof(7002))->getStatusCode());

        self::assertSame(SignInMethod::Telegram, CustomerSession::query()->sole()->method);
        self::assertSame(200, $this->deleteJson($this->api('/me/identities/telegram'))->getStatusCode(), 'their Telegram account is theirs to take off');
    }

    /** @return iterable<string, array{string}> */
    public static function roles(): iterable
    {
        yield 'an admin' => ['admin'];
        yield 'an agent' => ['agent'];
        yield 'an agent whose agency ended, their shop kept for them' => ['ended'];
        yield 'an account linked as the owner, no admin by role' => ['owner'];
        yield "the agent's own account in their bot, no admin by role" => ['own'];
    }

    #[DataProvider('roles')]
    public function testEveryChangeOfAWayInAsksAStrongSignInOfWhoeverHoldsARole(string $role): void
    {
        [$user, $website] = $this->holder($role);
        $this->bearer($this->customerSession($user));
        $kept = static fn(): array => $user->refresh()->only([...WayIn::columns(), 'password_hash', 'totp_enabled_at']);
        $before = $kept();

        foreach ($this->changes(fn(string $path): string => $this->storeApi($website, $path)) as $change => $response) {
            $this->assertWeak($response ?? self::fail('asked nothing'), "{$role}: {$change}");
        }
        self::assertSame($before, $kept(), 'nothing changed');
    }

    /** Every route behind a recent sign-in that changes how the account is signed in to is in the test above. */
    public function testNoRouteThatChangesAWayInIsLeftOut(): void
    {
        $routes = [];
        foreach ($this->app()->http()->getRouteCollector()->getRoutes() as $route) {
            if (preg_match('~^/api/store/v1/\{[^/]+\}(/me/(?:password|2fa|identities|merge).*)\z~', $route->getPattern(), $path) === 1) {
                $routes[] = implode('|', $route->getMethods()) . ' ' . preg_replace('/\{(\w+)[^}]*\}/', '{$1}', $path[1]);
            }
        }
        $tried = array_map(static fn(string $change): string => (string) preg_replace('~^DELETE /me/identities/\w+\z~', 'DELETE /me/identities/{kind}', $change), array_keys(iterator_to_array($this->changes(null))));

        self::assertEqualsCanonicalizing($routes, array_values(array_unique($tried)));
    }

    #[DataProvider('roles')]
    public function testTheTelegramAccountOfWhoeverHoldsARoleNeverGoesThroughTheWebsite(string $role): void
    {
        [$user, $website] = $this->holder($role);
        $this->bearer($this->customerSession($user, ['method' => SignInMethod::Telegram]));

        $refused = $this->deleteJson($this->storeApi($website, '/me/identities/telegram'));

        self::assertSame([422, AccountRefusedException::STAFF_TELEGRAM], $this->message($refused));
        self::assertNotNull($user->refresh()->telegram_id);
        self::assertSame(200, $this->deleteJson($this->storeApi($website, '/me/identities/email'))->getStatusCode(), 'another way in goes from a strong session');
    }

    /** The role given while the request ran: the account's Telegram stays all the same. */
    public function testARoleGivenAsTheTelegramAccountIsTakenOffKeepsIt(): void
    {
        $sara = $this->webCustomer(['telegram_id' => 7002]);
        $this->bearer($this->customerSession($sara, ['method' => SignInMethod::Telegram]));
        $given = false;
        $this->db()->beforeExecuting(function (string $query) use ($sara, &$given): void {
            if (!$given && str_starts_with($query, 'update') && str_contains($query, 'set "telegram_id" = ')) {
                $given = true;
                User::query()->whereKey($sara->id)->update(['role' => UserRole::Admin->value]);
            }
        });

        $refused = $this->deleteJson($this->api('/me/identities/telegram'));

        self::assertTrue($given);
        self::assertSame([422, AccountRefusedException::STAFF_TELEGRAM], $this->message($refused));
        self::assertSame(7002, $sara->refresh()->telegram_id);
    }

    /**
     * A stranger's own account, signed in strongly, reaches an admin's by the number they read, or by the admin's own
     * Telegram: neither is a merge from there. The admin signs in to the account that has the role and adds the other's
     * way in.
     */
    public function testAMergeWithAnAdminsAccountIsOfferedToNobodyElse(): void
    {
        $admin = $this->customer(['telegram_id' => null, 'google_sub' => 'the-admins', 'phone' => self::PHONE, 'role' => UserRole::Admin]);
        $boss = $this->customer(['telegram_id' => self::ADMIN_TELEGRAM, 'role' => UserRole::Admin]);
        $this->bearer($this->customerSession($this->customer(['telegram_id' => self::STRANGER]), ['method' => SignInMethod::Telegram]));
        $sms = $this->sms();

        $this->postJson($this->api('/me/identities/phone'), ['phone' => self::PHONE]);
        $byNumber = $this->postJson($this->api('/me/identities/phone/verify'), ['phone' => self::PHONE, 'code' => $sms->lastCodeTo(self::PHONE)]);
        self::assertSame([422, AccountRefusedException::STAFF_ACCOUNT], $this->message($byNumber));

        $this->bearer($this->customerSession($this->webCustomer()));
        self::assertSame([422, AccountRefusedException::STAFF_ACCOUNT], $this->message($this->linkTelegram(self::ADMIN_TELEGRAM)));

        self::assertSame([null, self::ADMIN_TELEGRAM], [$admin->refresh()->telegram_id, $boss->refresh()->telegram_id]);
        self::assertNull($this->seatOf(self::STRANGER));
        self::assertSame(0, AccountMerge::query()->count());
    }

    /** An offer made before the role was given is judged again when it is accepted, on both sides. */
    public function testAnOfferedMergeIsRefusedOnceEitherAccountHoldsARole(): void
    {
        $web = $this->webCustomer();
        $ali = $this->customer(['telegram_id' => 7002]);
        $this->bearer($this->customerSession($web));
        foreach ([[$ali, 422, AccountRefusedException::STAFF_ACCOUNT], [$web, 403, StaffSignInMiddleware::SIGN_IN_STRONGLY]] as [$raised, $status, $refusal]) {
            $offer = $this->decode($this->linkTelegram(7002))['merge']['token'];
            $raised->forceFill(['role' => UserRole::Admin])->save();

            self::assertSame([$status, $refusal], $this->message($this->postJson($this->api('/me/merge'), ['token' => $offer])));

            $raised->forceFill(['role' => UserRole::Customer])->save();
        }
        self::assertSame(2, User::query()->count());
    }

    public function testAnAdminMergesTheirOtherAccountFromAStrongSessionAndItsSessionsEnd(): void
    {
        $sms = $this->sms();
        // The older account stays: here the plain one, which takes the role and the Telegram account it was given to.
        $other = $this->customer(['telegram_id' => null, 'phone' => self::PHONE, 'google_sub' => 'another', 'created_at' => now()->subYear()]);
        $left = $this->customerSession($other, ['method' => SignInMethod::Google]);
        $admin = $this->customer(['telegram_id' => self::ADMIN_TELEGRAM, 'role' => UserRole::Admin]);
        $this->bearer($own = $this->customerSession($admin, ['method' => SignInMethod::Telegram]));

        $this->postJson($this->api('/me/identities/phone'), ['phone' => self::PHONE]);
        $offer = $this->postJson($this->api('/me/identities/phone/verify'), ['phone' => self::PHONE, 'code' => $sms->lastCodeTo(self::PHONE)]);
        self::assertSame(202, $offer->getStatusCode(), (string) $offer->getBody());
        self::assertSame(200, $this->postJson($this->api('/me/merge'), ['token' => $this->decode($offer)['merge']['token']])->getStatusCode());

        $one = User::query()->sole();
        self::assertSame([$other->id, self::ADMIN_TELEGRAM, UserRole::Admin], [$one->id, $one->telegram_id, $one->role]);
        $this->bearer($left);
        self::assertSame(401, $this->get($this->api('/me'))->getStatusCode(), "a session of the other account's opens no admin's");
        $this->bearer($own);
        self::assertSame(200, $this->get($this->api('/me'))->getStatusCode());
    }

    public function testASignInBySmsOffersNoMergeToOrWithAnAdmin(): void
    {
        $this->customer(['telegram_id' => self::ADMIN_TELEGRAM, 'phone' => self::PHONE, 'role' => UserRole::Admin]);
        $plain = $this->customer(['telegram_id' => null, 'phone' => self::PHONE]);
        self::assertArrayNotHasKey('merge', $this->signInBySms(), 'the admin signed in, weakly');

        User::query()->whereKey($plain->id)->update(['telegram_id' => 7002, 'last_seen_at' => now()->addDay()]);
        User::query()->where('role', UserRole::Admin->value)->update(['telegram_id' => null]);
        Carbon::setTestNow(now()->addMinutes(2));
        self::assertArrayNotHasKey('merge', $this->signInBySms(), 'the other signed in: the admin\'s account is not offered');
    }

    /** Google's word for an address puts a Google account on a customer's account; on an admin's it does not. */
    public function testASignInWithGoogleTakesNoAdminsAccountOnByItsAddress(): void
    {
        $this->googleLogin();
        $admin = $this->webCustomer(['email' => 'sara@gmail.com', 'telegram_id' => self::ADMIN_TELEGRAM, 'role' => UserRole::Admin]);
        $nonce = $this->nonce();

        $refused = $this->postJson($this->api('/auth/google'), ['id_token' => FakeGoogleLogin::idToken(FakeGoogleLogin::claims(self::GOOGLE_CLIENT_ID, $nonce, ['sub' => 'g-1', 'email' => 'sara@gmail.com', 'email_verified' => true])), 'nonce' => $nonce]);

        self::assertSame([409, SignInRefusedException::GOOGLE_ACCOUNT_EXISTS], $this->message($refused));
        self::assertNull($admin->refresh()->google_sub);
    }

    /** The code in a mailbox alone sets no admin's password; with the app's code, which is a strong sign-in, it does. */
    public function testAnAdminsPasswordIsResetOnlyWithTheirSecondStep(): void
    {
        $mail = $this->mail();
        $admin = $this->webCustomer(['telegram_id' => self::ADMIN_TELEGRAM, 'role' => UserRole::Admin]);
        $reset = function () use ($mail): ResponseInterface {
            $this->postJson($this->api('/auth/password/forgot'), ['email' => self::WEB_EMAIL]);
            $emails = $mail->to(self::WEB_EMAIL);

            return $this->postJson($this->api('/auth/password/reset'), ['email' => self::WEB_EMAIL, 'code' => RecordingMailTransport::codeIn($emails[array_key_last($emails)]), 'password' => 'a-new-secret']);
        };

        self::assertSame([403, SignInRefusedException::STAFF_RESET], $this->message($reset()));
        self::assertTrue(password_verify(self::WEB_PASSWORD, (string) $admin->refresh()->password_hash));

        $secret = $this->twoFactorOn($this->website, $admin)['secret'];
        Carbon::setTestNow(now()->addMinutes(2));
        $challenge = $this->decode($reset())['two_factor']['challenge'];
        self::assertSame(200, $this->postJson($this->api('/auth/login/2fa'), ['challenge' => $challenge, 'code' => Totp::code($secret)])->getStatusCode());
        self::assertTrue(password_verify('a-new-secret', (string) $admin->refresh()->password_hash));
    }

    /** The routes' own guard first asks a strong sign-in, then a recent one. */
    public function testAStrongButOldSignInIsAskedToBeRecent(): void
    {
        $admin = $this->webCustomer(['telegram_id' => self::ADMIN_TELEGRAM, 'role' => UserRole::Admin]);
        $this->bearer($this->customerSession($admin, ['method' => SignInMethod::Telegram, 'authenticated_at' => now()->subHour()]));

        $refused = $this->postJson($this->api('/me/2fa/setup'));

        self::assertSame([403, RecentSignInMiddleware::SIGN_IN_AGAIN], $this->message($refused));
    }

    /**
     * Every change of a way in, asked with a body its description takes; with no `$api`, only their names.
     *
     * @param (\Closure(string): string)|null $api
     * @return \Generator<string, ResponseInterface|null>
     */
    private function changes(?\Closure $api): \Generator
    {
        $proof = ['id_token' => 'a.b.c', 'nonce' => str_repeat('a', 64)];
        $changes = [
            'PUT /me/password' => ['current_password' => self::WEB_PASSWORD, 'password' => 'a-new-secret'],
            'POST /me/2fa/setup' => [],
            'POST /me/2fa/enable' => ['code' => '123456'],
            'POST /me/2fa/disable' => ['password' => self::WEB_PASSWORD],
            'POST /me/identities/telegram' => $proof,
            'POST /me/identities/google' => $proof,
            'POST /me/identities/email' => ['email' => 'new@example.com', 'password' => 'a-new-secret'],
            'POST /me/identities/email/verify' => ['email' => 'new@example.com', 'code' => '123456'],
            'POST /me/identities/phone' => ['phone' => self::PHONE],
            'POST /me/identities/phone/verify' => ['phone' => self::PHONE, 'code' => '123456'],
            'DELETE /me/identities/telegram' => [],
            'DELETE /me/identities/google' => [],
            'DELETE /me/identities/email' => [],
            'DELETE /me/identities/phone' => [],
            'POST /me/merge' => ['token' => str_repeat('a', 64)],
        ];
        foreach ($changes as $change => $body) {
            [$method, $path] = explode(' ', $change);
            yield $change => $api === null ? null : match ($method) {
                'PUT' => $this->putJson($api($path), $body),
                'DELETE' => $this->deleteJson($api($path)),
                default => $this->postJson($api($path), $body),
            };
        }
    }

    /** @return array{User, Website} An account that holds `$role`, with an email, a password and a Telegram account, and its shop's website */
    private function holder(string $role): array
    {
        $ways = ['telegram_id' => self::ADMIN_TELEGRAM, 'email' => self::WEB_EMAIL, 'password_hash' => password_hash(self::WEB_PASSWORD, PASSWORD_BCRYPT, ['cost' => 4])];
        if ($role === 'admin') {
            return [$this->customer(['role' => UserRole::Admin] + $ways), $this->website];
        }
        if ($role === 'owner') {
            $user = $this->customer($ways);
            $owners = $this->service(OwnerLinks::class);
            $this->config(['telegram.username' => 'amo_shop_bot']);
            $link = $owners->link() ?? self::fail('no link');
            self::assertTrue($owners->redeem(substr((string) strstr($link['url'], 'start='), 6), self::ADMIN_TELEGRAM));

            return [$user, $this->website];
        }

        $bot = $this->agentBot();
        $agent = User::query()->findOrFail($bot->user_id);
        if ($role === 'own') {
            return CurrentBot::run($bot, fn(): array => [
                $this->customer(['telegram_id' => $agent->telegram_id] + $ways),
                $this->website(['phone_login' => true, 'google_client_id' => self::GOOGLE_CLIENT_ID]),
            ]);
        }
        $agent->forceFill(['telegram_id' => $agent->telegram_id] + $ways + ($role === 'ended' ? ['agency_level_id' => null] : []))->save();

        return [$agent->refresh(), $this->website];
    }

    /**
     * What becomes of an account between an admin's request reading it and giving it a role.
     *
     * @return iterable<string, array{\Closure(self, User): void, class-string<\Throwable>}>
     */
    public static function meanwhile(): iterable
    {
        yield 'its Telegram account taken off on the website' => [static function (self $t, User $ali): void {
            $t->service(Identities::class)->remove($t->website, User::query()->findOrFail($ali->id), WayIn::Telegram);
        }, AccountChangedException::class];
        yield 'another account\'s Telegram come with a merge' => [static function (self $t, User $ali): void {
            $ali->newQuery()->whereKey($ali->id)->update(['telegram_id' => null]);
            $ali->refresh();
            $t->service(AccountMerger::class)->merge($ali->fresh() ?? $ali, $t->customer(['telegram_id' => self::STRANGER]), 'root');
        }, AccountChangedException::class];
        yield 'merged away into an older one' => [static function (self $t, User $ali): void {
            $older = $t->customer(['telegram_id' => null, 'phone' => self::PHONE]);
            $older->forceFill(['created_at' => now()->subYear()])->save();
            $t->service(AccountMerger::class)->merge($older, $ali->fresh() ?? $ali, 'root');
        }, ModelNotFoundException::class];
    }

    /**
     * A role goes to the account as the admin saw it, or to nobody: given (UserActions::setRole()), or an agency approved.
     *
     * @param \Closure(self, User): void $meanwhile
     * @param class-string<\Throwable> $refused
     */
    #[DataProvider('meanwhile')]
    public function testARoleIsNotGivenToAnAccountThatChangedSinceItWasRead(\Closure $meanwhile, string $refused): void
    {
        foreach (['role', 'agency'] as $given) {
            $ali = $this->customer(['telegram_id' => $given === 'role' ? 8001 : 8002, 'email' => "{$given}@example.com"]);
            $request = $this->agencyRequest($ali);
            $request->setRelation('user', $ali);
            $level = $this->agencyLevel(['name' => $given]);
            $meanwhile($this, $ali);

            try {
                $given === 'role'
                    ? $this->service(UserActions::class)->setRole($ali, $this->panelActor(), ['role' => 'admin'])
                    : $this->service(AgencyActions::class)->approve($request, $this->panelActor(), $level, null);
                self::fail("{$given}: given all the same");
            } catch (AccountChangedException|ModelNotFoundException $e) {
                self::assertSame($refused, $e::class, $given);
            }
            self::assertFalse(User::query()->where('role', UserRole::Admin->value)->orWhereNotNull('agency_level_id')->exists(), $given);
            self::assertSame(AgencyRequestStatus::Pending, $request->fresh()?->status, $given);
            User::query()->whereIn('telegram_id', [self::STRANGER])->update(['telegram_id' => null]);
            User::query()->where('phone', self::PHONE)->update(['phone' => null]);
        }
    }

    public function testARoleGivenToAnAccountMergedAwayInThatMomentIsAnsweredNotFound(): void
    {
        $this->loginAsAdmin();
        $ali = $this->customer(['telegram_id' => 8001]);
        $older = $this->customer(['telegram_id' => null, 'email' => 'ali@example.com']);
        $older->forceFill(['created_at' => now()->subYear()])->save();
        // Read by the request, then merged away before its role is written.
        $read = $merged = false;
        $this->db()->beforeExecuting(function (string $query) use ($ali, $older, &$read, &$merged): void {
            if ($read && !$merged) {
                $merged = true;
                $this->service(AccountMerger::class)->merge($older, $ali, 'root');
            }
            $read = $read || str_starts_with($query, 'select * from ' . self::sqlTable('users') . ' where ' . self::sqlTable('users') . '."id" = ?');
        });

        $response = $this->putJson("/api/admin/users/{$ali->id}/role", ['role' => 'admin']);

        self::assertSame(404, $response->getStatusCode(), (string) $response->getBody());
        self::assertFalse(User::query()->where('role', UserRole::Admin->value)->exists());
    }

    /** What every edit of one customer answers with: their row as it is now, or that there is none. */
    public function testTheRowOfAnAccountMergedAwayMeanwhileIsNotFound(): void
    {
        $stays = $this->customer(['telegram_id' => null, 'email' => 'ali@example.com']);
        $ali = $this->customer(['telegram_id' => 8001]);
        $this->service(AccountMerger::class)->merge($stays, User::query()->findOrFail($ali->id), 'root');
        self::assertFalse(User::query()->whereKey($ali->id)->exists());

        $this->expectException(ModelNotFoundException::class);
        $this->service(UserDirectory::class)->presentWithCounts($ali);
    }

    /** @return array<string, mixed> The answer of a sign-in by the code texted to PHONE, its token the next requests' */
    private function signInBySms(): array
    {
        $sms = $this->sms();
        $this->bearer(null);
        $this->postJson($this->api('/auth/phone'), ['phone' => self::PHONE]);
        $signedIn = $this->decode($this->postJson($this->api('/auth/phone/verify'), ['phone' => self::PHONE, 'code' => $sms->lastCodeTo(self::PHONE)]));
        $this->bearer($signedIn['token']);

        return $signedIn;
    }

    private function linkTelegram(int $id): ResponseInterface
    {
        return $this->postJson($this->api('/me/identities/telegram'), $this->telegramProof($id));
    }

    /** @return array{id_token: string, nonce: string} */
    private function telegramProof(int $id): array
    {
        $this->telegramLogin();
        $nonce = $this->nonce();

        return ['id_token' => FakeTelegramLogin::idToken(FakeTelegramLogin::claims(self::WEBSITE_CLIENT_ID, $nonce, ['id' => $id, 'sub' => "oidc-{$id}"])), 'nonce' => $nonce];
    }

    private function linkGoogle(): ResponseInterface
    {
        $this->googleLogin();
        $nonce = $this->nonce();

        return $this->postJson($this->api('/me/identities/google'), ['id_token' => FakeGoogleLogin::idToken(FakeGoogleLogin::claims(self::GOOGLE_CLIENT_ID, $nonce)), 'nonce' => $nonce]);
    }

    /** The seat a Telegram account has in the current bot, met there as the bot meets it. */
    private function seatOf(int $telegramId): ?SeatKind
    {
        $user = User::query()->firstOrNew(['telegram_id' => $telegramId], ['first_name' => 'X']);

        return $this->service(AdminSeats::class)->of($user)?->kind;
    }

    private function assertWeak(ResponseInterface $response, string $message = ''): void
    {
        self::assertSame([403, StaffSignInMiddleware::SIGN_IN_STRONGLY], $this->message($response), $message);
        self::assertSame(StaffSignInMiddleware::CHALLENGE, $response->getHeaderLine('WWW-Authenticate'), $message);
    }

    private function api(string $path): string
    {
        return $this->storeApi($this->website, $path);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Core\Security\Encrypter;
use App\Core\Security\RateLimiter;
use App\Modules\Accounts\DTO\TwoFactorChallenge;
use App\Modules\Accounts\Enums\ChallengePurpose;
use App\Modules\Accounts\Exceptions\SignInsBusyException;
use App\Modules\Accounts\Models\AuthChallenge;
use App\Modules\Bots\CurrentBot;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * The sign-in flows' short-lived secrets (`auth_challenges`, per shop): only a hash is kept, with an encrypted payload,
 * until each is spent once by one conditional DELETE. One is spent only by whoever it was issued to — a signed-in
 * customer's by them alone, a sign-in's (issued to nobody) by a sign-in alone —, so a redirect state another browser
 * brings back opens nothing. Those tried with codes take CODE_ATTEMPTS tries, each counted before it is judged.
 */
final class AuthChallenges
{
    /** How long a nonce for an id_token sign-in waits for its token (POST /auth/nonce). */
    public const NONCE_SECONDS = 1800;

    /** The nonces — and separately the redirect states — a shop has alive at most, so no stranger can fill the table. */
    public const LIVE_MAX = 5000;

    /** How long an emailed code may be typed back. */
    public const CODE_SECONDS = 900;

    /** How long past its code's time a sign-up not finished is remembered (prune()): six hours, a form left open. */
    public const SIGN_UP_REMEMBERED = 21_600;

    /** How many codes a challenge takes; the next finds it spent, whatever is typed. */
    public const CODE_ATTEMPTS = 5;

    public function __construct(
        private readonly Encrypter $encrypter,
        private readonly RateLimiter $limiter,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * A new secret for `$purpose`, good for `$seconds`: 64 hex characters, only its sha256 kept. One anyone may ask for
     * is held to the shop's room (room()).
     *
     * @param array<string, mixed> $payload What spend() gives back
     * @throws SignInsBusyException 503: the shop issued LIVE_MAX of them in their lifetime
     */
    public function issue(ChallengePurpose $purpose, ?string $subject, ?User $user, array $payload, int $seconds): string
    {
        if ($purpose->anyonesToAsk()) {
            $this->room($purpose, $seconds);
        }
        $secret = bin2hex(random_bytes(32));
        $this->keep($purpose, $subject, $user, hash('sha256', $secret), $payload, $seconds);

        return $secret;
    }

    /** A nonce for an id_token sign-in: the site hands it to the provider, the token comes back with it, the sign-in spends it. */
    public function nonce(): string
    {
        return $this->issue(ChallengePurpose::Nonce, null, null, [], self::NONCE_SECONDS);
    }

    /**
     * Take the secret back: its payload the first time, before it expires. Null for a secret not issued for `$purpose` to
     * `$holder` (none: issued to nobody) and, with `$subject`, about it; for one already spent (now or by a request at the
     * same moment); and for one expired, which goes all the same.
     *
     * @return array<string, mixed>|null
     */
    public function spend(ChallengePurpose $purpose, string $secret, ?User $holder = null, ?string $subject = null): ?array
    {
        $challenges = self::bySecret($purpose, $secret);
        if ($subject !== null) {
            $challenges->where('subject', $subject);
        }
        $challenge = self::isSecret($secret) ? self::heldBy($challenges, $holder)->first() : null;
        if ($challenge === null || AuthChallenge::query()->whereKey($challenge->id)->delete() !== 1 || $challenge->expires_at->isPast()) {
            return null;
        }

        return self::payloadOf($challenge);
    }

    /** The challenge a secret names while codes may be tried on it (attempt()): not expired, its tries not used up. */
    public function find(ChallengePurpose $purpose, string $secret): ?AuthChallenge
    {
        return self::isSecret($secret) ? self::live(self::bySecret($purpose, $secret)->first()) : null;
    }

    /**
     * A new six-digit code for `$purpose` about `$subject` (the address it is emailed to), good for `$seconds` and
     * CODE_ATTEMPTS tries. It replaces the same holder's last code for that address — never another customer's. Six digits
     * are no secret to a bare hash, so it is kept as a hash keyed with APP_KEY: the database alone does not give it away.
     *
     * With `$deliver` (an SMS provider asked to send it), the new code is kept beside the last one while it goes, and
     * replaces it only once `$deliver` returns: one that throws takes the new code away and leaves the last one — the code
     * the customer already has — standing.
     *
     * @param array<string, mixed> $payload What checkCode() gives back
     * @param (\Closure(string): void)|null $deliver
     */
    public function issueCode(ChallengePurpose $purpose, string $subject, ?User $user, array $payload, int $seconds, ?\Closure $deliver = null): string
    {
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $earlier = static fn(): Builder => self::heldBy(AuthChallenge::query()->where('purpose', $purpose->value)->where('subject', $subject), $user);
        if ($deliver === null) {
            $earlier()->delete();
        }
        $kept = $this->keep($purpose, $subject, $user, $this->codeHash($purpose, $subject, $code), $payload, $seconds);
        if ($deliver === null) {
            return $code;
        }

        try {
            $deliver($code);
        } catch (\Throwable $e) {
            AuthChallenge::query()->whereKey($kept->id)->delete();

            throw $e;
        }
        $earlier()->where('id', '<', $kept->id)->delete();

        return $code;
    }

    /**
     * The latest code issued for `$purpose` and `$subject` (with `$holder`, to that customer) while a try may still be made
     * on it: unexpired, its tries not used up. Null while none is.
     */
    public function liveCode(ChallengePurpose $purpose, string $subject, ?User $holder = null): ?AuthChallenge
    {
        return self::live(self::latestCode($purpose, $subject, $holder));
    }

    /**
     * What the latest code issued for `$purpose` and `$subject` keeps, live or not — one expired or tried out too, until
     * prune() takes it (a sign-up's, hours later); null when there is none.
     *
     * @return array<string, mixed>|null
     */
    public function lastKept(ChallengePurpose $purpose, string $subject): ?array
    {
        $challenge = self::latestCode($purpose, $subject, null);

        return $challenge === null ? null : self::payloadOf($challenge);
    }

    /**
     * What everything issued to nobody for `$purpose` and `$subject` and not expired keeps, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function keptNow(ChallengePurpose $purpose, string $subject): array
    {
        $challenges = self::heldBy(AuthChallenge::query()->where('purpose', $purpose->value)->where('subject', $subject)->where('expires_at', '>', now()), null)->latest('id')->get();

        return array_values(array_map(self::payloadOf(...), $challenges->all()));
    }

    /**
     * Keep `$payload` with the latest code issued for `$purpose` and `$subject` in place of what it keeps; the code, its
     * time and its tries stay as they are.
     *
     * @param array<string, mixed> $payload
     */
    public function keepInstead(ChallengePurpose $purpose, string $subject, array $payload): void
    {
        self::latestCode($purpose, $subject, null)?->forceFill(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)])->save();
    }

    /**
     * Try a code (attempt()): its payload when `$code` is the latest one issued for `$purpose` and `$subject` (with
     * `$holder`, to that customer), unexpired and with a try left. Null for anything else.
     *
     * @return array<string, mixed>|null
     */
    public function checkCode(ChallengePurpose $purpose, string $subject, string $code, ?User $holder = null): ?array
    {
        $challenge = self::latestCode($purpose, $subject, $holder);
        $hash = $this->codeHash($purpose, $subject, $code);

        return $challenge === null ? null : $this->attempt($challenge, static fn(): bool => hash_equals($challenge->secret_hash, $hash));
    }

    /**
     * Keep `$payload` for the customer for `$seconds`, replacing their last one for `$purpose`. It is found by its
     * customer (held()), never by a secret.
     *
     * @param array<string, mixed> $payload
     */
    public function hold(ChallengePurpose $purpose, User $user, array $payload, int $seconds): void
    {
        AuthChallenge::query()->where('purpose', $purpose->value)->where('user_id', $user->id)->delete();
        $this->keep($purpose, null, $user, hash('sha256', random_bytes(32)), $payload, $seconds);
    }

    /** What hold() kept for the customer, while codes may still be tried on it (attempt()). */
    public function held(ChallengePurpose $purpose, User $user): ?AuthChallenge
    {
        return self::live(AuthChallenge::query()->where('purpose', $purpose->value)->where('user_id', $user->id)->latest('id')->first());
    }

    /**
     * The second step a sign-in asks of an account with two-factor sign-in: the challenge TwoFactor::signIn() opens with
     * the app's code. `$payload` is what the sign-in sets or says once it opens (TwoFactor::NEW_PASSWORD, BY_PHONE).
     *
     * @param array<string, string> $payload
     */
    public function secondStep(User $user, array $payload = []): TwoFactorChallenge
    {
        return new TwoFactorChallenge($this->issue(ChallengePurpose::TwoFactor, null, $user, $payload, TwoFactor::CHALLENGE_SECONDS), TwoFactor::CHALLENGE_SECONDS);
    }

    /**
     * Forget the second steps the customer's sign-ins wait at: none opens any more. Deleted by the ids found, so nothing
     * found locks nothing (docs/Conventions.md, "Only once").
     */
    public static function forgetSecondSteps(User $user): void
    {
        $waiting = AuthChallenge::query()->where('purpose', ChallengePurpose::TwoFactor->value)->where('user_id', $user->id)->pluck('id')->all();
        if ($waiting !== []) {
            AuthChallenge::query()->whereKey($waiting)->delete();
        }
    }

    /**
     * One code tried on a challenge: counted first by a conditional UPDATE while tries are left (two at once count twice),
     * judged by `$right`, then spent by a conditional DELETE (of two right tries at once, one wins). The payload for the
     * try that opened it; null otherwise.
     *
     * @param \Closure(array<string, mixed>): bool $right
     * @return array<string, mixed>|null
     */
    public function attempt(AuthChallenge $challenge, \Closure $right): ?array
    {
        if ($challenge->expires_at->isPast()) {
            return null;
        }

        $tried = AuthChallenge::query()->whereKey($challenge->id)->where('attempts', '<', self::CODE_ATTEMPTS)->increment('attempts');
        $payload = self::payloadOf($challenge);
        if ($tried !== 1 || !$right($payload)) {
            return null;
        }

        return AuthChallenge::query()->whereKey($challenge->id)->delete() === 1 ? $payload : null;
    }

    /**
     * Forget every shop's challenges that expired: nobody can spend them any more. A sign-up's stays SIGN_UP_REMEMBERED
     * longer: the next sign-up of its address is judged by what it kept (lastKept()), and one forgotten sooner would let a
     * stranger's pass for the only one, its code typed by whoever left the form open.
     */
    public function prune(): void
    {
        CurrentBot::everywhere(static function (): void {
            AuthChallenge::query()->where('expires_at', '<=', now())->where('purpose', '!=', ChallengePurpose::SignUp->value)->delete();
            AuthChallenge::query()->where('expires_at', '<=', now()->subSeconds(self::SIGN_UP_REMEMBERED))->delete();
        });
    }

    /**
     * Count one more of what anyone may ask for in the current shop, at most LIVE_MAX within its lifetime. Past it a
     * warning is logged once a window and the asker gets a 503 until the window closes.
     *
     * @throws SignInsBusyException
     */
    private function room(ChallengePurpose $purpose, int $seconds): void
    {
        $key = 'challenges|' . CurrentBot::id() . '|' . $purpose->value;
        $wait = $this->limiter->attempt([[$key, self::LIVE_MAX, $seconds]]);
        if ($wait === 0) {
            return;
        }
        if ($this->limiter->hit("{$key}|logged", $seconds) === 1) {
            $this->logger->warning('The website of shop {shop} issued {max} of {purpose} in {seconds} seconds — no more for {wait} seconds: someone asks for them by the thousand', [
                'shop' => CurrentBot::id(),
                'max' => self::LIVE_MAX,
                'purpose' => $purpose->value,
                'seconds' => $seconds,
                'wait' => $wait,
            ]);
        }

        throw new SignInsBusyException();
    }

    /** @param array<string, mixed> $payload */
    private function keep(ChallengePurpose $purpose, ?string $subject, ?User $user, string $hash, array $payload, int $seconds): AuthChallenge
    {
        return AuthChallenge::query()->create([
            'purpose' => $purpose,
            'subject' => $subject,
            'user_id' => $user?->id,
            'secret_hash' => $hash,
            'payload' => $payload === [] ? null : json_encode($payload, JSON_THROW_ON_ERROR),
            'expires_at' => now()->addSeconds($seconds),
        ]);
    }

    /** A code's keyed hash, bound to its purpose and the address it went to. */
    private function codeHash(ChallengePurpose $purpose, string $subject, string $code): string
    {
        return $this->encrypter->mac("{$purpose->value}|{$subject}|{$code}");
    }

    /** The latest code issued for `$purpose` and `$subject` — with `$holder`, to that customer alone —, live or not. */
    private static function latestCode(ChallengePurpose $purpose, string $subject, ?User $holder): ?AuthChallenge
    {
        $codes = AuthChallenge::query()->where('purpose', $purpose->value)->where('subject', $subject);
        if ($holder !== null) {
            $codes->where('user_id', $holder->id);
        }

        return $codes->latest('id')->first();
    }

    /** @return Builder<AuthChallenge> The current shop's challenge for `$purpose` a secret names. */
    private static function bySecret(ChallengePurpose $purpose, string $secret): Builder
    {
        return AuthChallenge::query()->where('purpose', $purpose->value)->where('secret_hash', hash('sha256', $secret));
    }

    /**
     * @param Builder<AuthChallenge> $challenges
     * @return Builder<AuthChallenge> Those issued to `$holder` — to nobody, without one
     */
    private static function heldBy(Builder $challenges, ?User $holder): Builder
    {
        return $holder === null ? $challenges->whereNull('user_id') : $challenges->where('user_id', $holder->id);
    }

    /** The challenge while codes may be tried on it: not expired, its tries not used up. */
    private static function live(?AuthChallenge $challenge): ?AuthChallenge
    {
        return $challenge !== null && !$challenge->expires_at->isPast() && $challenge->attempts < self::CODE_ATTEMPTS ? $challenge : null;
    }

    /** A secret as issue() hands them out: 64 hex characters — anything else names none. */
    private static function isSecret(string $secret): bool
    {
        return preg_match('/^[0-9a-f]{64}$/D', $secret) === 1;
    }

    /** @return array<string, mixed> */
    private static function payloadOf(AuthChallenge $challenge): array
    {
        $payload = json_decode((string) $challenge->payload, true);

        return is_array($payload) ? $payload : [];
    }
}

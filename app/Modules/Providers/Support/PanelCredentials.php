<?php

declare(strict_types=1);

namespace App\Modules\Providers\Support;

use App\Core\Forms\Fields\Choice;
use App\Core\Forms\Fields\Field;
use App\Core\Forms\Fields\Secret;
use App\Core\Forms\Fields\Text;
use App\Core\Forms\FieldSpec;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Models\Server;

/**
 * The way into a panel, as every connector takes it: an API token, or an admin's username and password, kept in
 * `servers.api_token`, `servers.username` and `servers.password` (secrets encrypted). A server keeps one way at a time;
 * which credentials it has is its way in (of()). Every connector's form uses the same fields (fields()); a connector
 * may add fields to the password way (WITH_PASSWORD: 3x-ui's and VPN-UI's two-factor secret), or offer one way alone. A
 * secret left blank keeps the stored one only while the panel's address stays on its host, and its proxy and TLS check
 * as they were (PanelConnection::bound()).
 */
final class PanelCredentials
{
    /** The field the way in is picked by; no column of its own — it is which credentials a server keeps (of()). */
    public const MODE = 'auth_mode';

    /** The `when` of every field of the password way in (FieldSpec::$when). */
    public const WITH_PASSWORD = [self::MODE => [AuthMode::Password->value]];

    /** The password way in, by its name in the form. */
    private const LOGIN = [AuthMode::Password->value => 'نام کاربری و رمز'];

    /** The longest username kept (servers.username). */
    private const USERNAME_MAX = 128;

    public function __construct(
        public readonly AuthMode $mode,
        #[\SensitiveParameter]
        public readonly ?string $token = null,
        public readonly ?string $username = null,
        #[\SensitiveParameter]
        public readonly ?string $password = null,
    ) {}

    /** The credentials a stored server signs in with. */
    public static function of(Server $server): self
    {
        return ($server->api_token ?? '') !== ''
            ? new self(AuthMode::Token, token: $server->api_token)
            : new self(AuthMode::Password, username: $server->username, password: $server->password);
    }

    /**
     * The form's fields of the way in: which way; the API token, worded by the connector (`$token`: «توکن API»,
     * «کلید API»; `$tokenHint`: where on the panel it is made) and held to its shape (`$tokenPattern`, refused with
     * `$tokenMismatch`); or an admin's username and password (`$loginHint`: whose). A panel whose API takes its token
     * alone (`$loginHint` null: HMPanel's key API) offers that one way, and no username or password.
     *
     * @return list<Field<mixed>>
     */
    public static function fields(string $token, string $tokenHint, string $tokenPattern, string $tokenMismatch, ?string $loginHint): array
    {
        return [
            self::way([AuthMode::Token->value => $token] + ($loginHint !== null ? self::LOGIN : [])),
            new Secret(
                'api_token',
                'api_token',
                '',
                pattern: $tokenPattern,
                mismatch: $tokenMismatch,
                missing: "{$token} را وارد کنید.",
                boundTo: PanelConnection::bound(),
                moved: PanelConnection::MOVED . "{$token} را دوباره وارد کنید.",
                spec: new FieldSpec($token, hint: $tokenHint, when: [self::MODE => [AuthMode::Token->value]]),
            ),
            ...($loginHint !== null ? self::login($loginHint) : []),
        ];
    }

    /**
     * The form's fields of the way in for a panel whose API has no tokens (Marzban, Zagros, Marzneshin, VPN-UI,
     * wg-easy, IBSng): an admin's username and password, the one way offered (`$loginHint`: whose).
     *
     * @return list<Field<mixed>>
     */
    public static function loginAlone(string $loginHint): array
    {
        return [self::way(self::LOGIN), ...self::login($loginHint)];
    }

    /**
     * Which way in, the first of `$ways` unless the form says otherwise.
     *
     * @param non-empty-array<string, string> $ways Each way's name, by AuthMode
     */
    private static function way(array $ways): Choice
    {
        return new Choice(
            self::MODE,
            self::MODE,
            array_key_first($ways),
            array_keys($ways),
            refusal: 'یکی از روش‌های احراز هویت را انتخاب کنید.',
            spec: new FieldSpec('احراز هویت', options: $ways),
        );
    }

    /**
     * An admin's username and password.
     *
     * @return list<Field<mixed>>
     */
    private static function login(string $loginHint): array
    {
        return [
            new Text('username', 'username', '', label: 'نام کاربری', max: self::USERNAME_MAX, required: true, spec: new FieldSpec('نام کاربری', hint: $loginHint, when: self::WITH_PASSWORD, ltr: true)),
            // A password is no token: its hint gives none of it away.
            new Secret(
                'password',
                'password',
                '',
                pattern: '/^[^\x00-\x1f\x7f]{1,255}$/Du',
                mismatch: 'رمز عبور حداکثر 255 کاراکتر است، بدون کاراکترهای کنترلی.',
                hint: Secret::hidden(),
                missing: 'رمز عبور را وارد کنید.',
                boundTo: PanelConnection::bound(),
                moved: PanelConnection::MOVED . 'رمز عبور را دوباره وارد کنید.',
                spec: new FieldSpec('رمز عبور', when: self::WITH_PASSWORD),
            ),
        ];
    }

    /** An API token to sign in with. */
    public function usesToken(): bool
    {
        return $this->mode === AuthMode::Token && ($this->token ?? '') !== '';
    }

    /** A username and password to sign in with. */
    public function canLogin(): bool
    {
        return ($this->username ?? '') !== '' && ($this->password ?? '') !== '';
    }
}

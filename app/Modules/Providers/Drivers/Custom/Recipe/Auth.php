<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * How the shop signs in to the recipe's panel (`auth`): not at all, with the form's API token sent as `token` says,
 * with the form's username and password sent with every request as HTTP Basic (`basic`, no sign-in request), or with
 * them traded by the `login` request for a token at `token_path` in its answer (sent as `send` says) — or, `token_path`
 * "", for the session cookies its answer sets. A sign-in is kept `minutes` long; a 401 or 403 forgets it and signs in
 * once more.
 */
final readonly class Auth
{
    public const NONE = 'none';
    public const TOKEN = 'token';
    public const LOGIN = 'login';
    public const BASIC = 'basic';

    private const WHERE = 'ورود به پنل';

    public function __construct(
        public string $mode = self::NONE,
        public ?Attach $token = null,
        public ?Request $login = null,
        public string $tokenPath = '',
        public ?Attach $send = null,
        public int $minutes = 60,
    ) {}

    /** Whether a sign-in is a session's cookies rather than a token. */
    public function cookies(): bool
    {
        return $this->mode === self::LOGIN && $this->tokenPath === '';
    }

    public static function read(mixed $raw, Problems $problems): self
    {
        $raw = $problems->object($raw, self::WHERE, ['mode', 'token', 'login']);
        $mode = $raw === null ? null : $problems->choice($raw['mode'] ?? null, self::WHERE . ' › راه ورود', [self::NONE, self::TOKEN, self::LOGIN, self::BASIC]);
        if ($raw === null || $mode === null) {
            return new self();
        }
        if ($mode === self::TOKEN) {
            $where = self::WHERE . ' › توکن API';
            if (!isset($raw['token'])) {
                $problems->add($where, '«توکن کجا فرستاده شود» داده نشده است (token).');
            }

            return new self(self::TOKEN, token: isset($raw['token']) ? Attach::read($raw['token'], $where, [Attach::HEADER, Attach::QUERY], $problems, 'مقدار هدر') : null);
        }
        if ($mode === self::NONE) {
            return new self();
        }
        if ($mode === self::BASIC) {
            return new self(self::BASIC);
        }

        $where = self::WHERE . ' › نام کاربری و رمز';
        $login = isset($raw['login']) ? $problems->object($raw['login'], $where, ['request', 'token_path', 'send', 'minutes']) : null;
        if ($login === null) {
            if (!isset($raw['login'])) {
                $problems->add($where, 'درخواست ورود داده نشده است (login).');
            }

            return new self(self::LOGIN);
        }
        $request = Request::read($login['request'] ?? null, 'login', $problems);
        $tokenPath = $problems->path($login['token_path'] ?? '', "{$where} › جای توکن در جواب") ?? '';
        $send = null;
        if ($tokenPath !== '') {
            $send = isset($login['send'])
                ? Attach::read($login['send'], $where, [Attach::HEADER, Attach::QUERY, Attach::COOKIE], $problems)
                : null;
            if (!isset($login['send'])) {
                $problems->add($where, '«توکن کجا فرستاده شود» داده نشده است (send).');
            }
        }
        $minutes = $problems->whole($login['minutes'] ?? null, "{$where} › مدت نگه داشتن ورود (دقیقه)", 1, 1440) ?? 60;

        return new self(self::LOGIN, login: $request, tokenPath: $tokenPath, send: $send, minutes: $minutes);
    }

    /**
     * The sign-in as the recipe keeps it: the parts of its own mode alone.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return match ($this->mode) {
            self::TOKEN => ['mode' => self::TOKEN, 'token' => $this->token?->toArray()],
            self::LOGIN => ['mode' => self::LOGIN, 'login' => [
                'request' => $this->login?->toArray(),
                'token_path' => $this->tokenPath,
            ] + ($this->send !== null ? ['send' => $this->send->toArray()] : []) + ['minutes' => $this->minutes]],
            self::BASIC => ['mode' => self::BASIC],
            default => ['mode' => self::NONE],
        };
    }
}

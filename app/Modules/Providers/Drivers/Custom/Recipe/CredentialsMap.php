<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * Where a user's username and password are in the get request's answer (`user.credentials`), for a server that hands
 * them over: each a path, or blank — the username then the shop's own name for the user, the password the secret the
 * shop last sent (`{{secret}}`). Kept with both keys, blank as "".
 */
final readonly class CredentialsMap
{
    public function __construct(
        /** Null: the shop's name for the user. */
        public ?string $username = null,
        /** Null: the secret the shop last sent. */
        public ?string $password = null,
    ) {}

    public static function read(mixed $raw, string $where, Problems $problems): ?self
    {
        $raw = $problems->object($raw, $where, ['username', 'password']);
        if ($raw === null) {
            return null;
        }
        $username = $problems->path($raw['username'] ?? '', "{$where} › نام کاربری");
        $password = $problems->path($raw['password'] ?? '', "{$where} › رمز");

        return $username === null || $password === null ? null : new self($username === '' ? null : $username, $password === '' ? null : $password);
    }

    /** @return array{username: string, password: string} */
    public function toArray(): array
    {
        return ['username' => $this->username ?? '', 'password' => $this->password ?? ''];
    }
}

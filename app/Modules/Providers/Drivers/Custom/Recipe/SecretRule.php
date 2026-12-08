<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Recipe;

/**
 * The secret the shop makes for a user (`secret`, what `{{secret}}` stands for): `length` random characters of `chars` —
 * digits, lowercase English letters and digits, or letters of both cases and digits. A new one for every request that
 * sends it; the one sent is kept as the user's password.
 */
final readonly class SecretRule
{
    public const CHARACTERS = ['0-9', 'a-z0-9', 'a-zA-Z0-9'];

    public const SHORTEST = 4;

    public const LONGEST = 64;

    /** The rule in the editor's words. */
    public const WHERE = 'رمز کاربرها';

    public function __construct(
        public int $length,
        public string $chars,
    ) {}

    public static function read(mixed $raw, Problems $problems): ?self
    {
        $raw = $problems->object($raw, self::WHERE, ['length', 'chars']);
        if ($raw === null) {
            return null;
        }
        $length = $problems->whole($raw['length'] ?? null, self::WHERE . ' › طول رمز (حرف)', self::SHORTEST, self::LONGEST);
        $chars = $problems->choice($raw['chars'] ?? null, self::WHERE . ' › حرف‌های مجاز', self::CHARACTERS);

        return $length === null || $chars === null ? null : new self($length, $chars);
    }

    /** A new secret of the rule, each character drawn by random_int(). */
    public function generate(): string
    {
        $alphabet = match ($this->chars) {
            '0-9' => '0123456789',
            'a-z0-9' => 'abcdefghijklmnopqrstuvwxyz0123456789',
            default => 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789',
        };
        $secret = '';
        for ($i = 0; $i < $this->length; $i++) {
            $secret .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $secret;
    }

    /** @return array{length: int, chars: string} */
    public function toArray(): array
    {
        return ['length' => $this->length, 'chars' => $this->chars];
    }
}

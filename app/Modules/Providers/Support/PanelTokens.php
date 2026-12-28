<?php

declare(strict_types=1);

namespace App\Modules\Providers\Support;

use App\Core\Security\Encrypter;
use App\Core\Support\Files;

/**
 * What a panel's sign-in gave the shop, kept across requests — a file each under the container's `panel.tokens`
 * (storage/cache/panel-tokens) — so a panel, which may report every sign-in to its Telegram admins, is not signed in to
 * by every PHP request: the bot's steps, a sync, an import. PanelSignIn keeps Marzban's, Zagros's and Marzneshin's bearer
 * tokens here, VPN-UI's session cookie and the header a Guard sign-in gives; «پنل سفارشی» its token or a session's
 * cookies (Drivers\Custom\CustomClient), in a line that names its own end — the recipe's minutes, or its JWT's when
 * sooner —, which CustomClient holds it to. A token is kept encrypted with APP_KEY, in a file named by a keyed hash
 * (Encrypter::mac()) of everything it was issued for (issuedFor(); CustomClient adds the recipe's sign-in) —, so a
 * changed one never reuses it and the name gives none of it away; until shortly before the end its JWT names (`exp`),
 * else for a day (until()). An unwritable folder, an unreadable file or no APP_KEY keeps nothing, never an error: the
 * shop then signs in as it would without.
 */
final class PanelTokens
{
    /** The keyed hash's purpose: a key derived for file names alone. */
    private const PURPOSE = 'panel-token';

    /** The life of a token that names no end: Marzban's default (its JWT_ACCESS_TOKEN_EXPIRE_MINUTES, 1440). */
    private const DEFAULT_LIFE_SECONDS = 86_400;

    /** How long before its end a token stops being sent: the two clocks may differ a little. */
    private const MARGIN_SECONDS = 600;

    private const SUFFIX = '.token';

    public function __construct(
        private readonly Encrypter $encrypter,
        /** Where the tokens are kept (the container's `panel.tokens`). */
        private readonly string $directory,
    ) {}

    /**
     * Everything an admin's sign-in is for, as the tokens are keyed: the saved server, the panel's address, the way there
     * (the proxy, its login included, and the TLS check — as a kept password is bound to them) and the admin's username
     * and password; `$kind`, what tells one panel's sign-ins from another's, before them.
     */
    public static function issuedFor(int $server, PanelConnection $connection, PanelCredentials $credentials, ?string $kind = null): string
    {
        return (string) json_encode([
            ...($kind !== null ? [$kind] : []),
            $server, $connection->baseUrl, $connection->proxy, $connection->verifyTls, $credentials->username, $credentials->password,
        ]);
    }

    /** The token kept for `$issuedFor` while it has time left; null otherwise (one past its time is deleted). */
    public function find(#[\SensitiveParameter] string $issuedFor): ?string
    {
        try {
            $file = $this->file($issuedFor);
        } catch (\RuntimeException) {
            return null;
        }

        $kept = $this->read($file);
        if ($kept === null) {
            Files::delete($file);

            return null;
        }

        return $kept['token'];
    }

    /** Keep `$token` for `$issuedFor` — not one whose time is up already —, and delete the kept ones past their time. */
    public function keep(#[\SensitiveParameter] string $issuedFor, #[\SensitiveParameter] string $token): void
    {
        $until = self::until($token);
        if ($until <= now()->getTimestamp()) {
            return;
        }

        try {
            Files::writeAtomically($this->file($issuedFor), $this->encrypter->encrypt((string) json_encode(['token' => $token, 'until' => $until])));
        } catch (\RuntimeException) {
            return;
        }

        foreach (Files::in($this->directory, self::SUFFIX) as $file) {
            if ($this->read($file) === null) {
                Files::delete($file);
            }
        }
    }

    /**
     * Drop `$token`, which the panel refused, while it is the one kept for `$issuedFor` — not one another request kept
     * meanwhile.
     */
    public function forget(#[\SensitiveParameter] string $issuedFor, #[\SensitiveParameter] string $token): void
    {
        try {
            $file = $this->file($issuedFor);
        } catch (\RuntimeException) {
            return;
        }

        $kept = $this->read($file);
        if ($kept === null || hash_equals($kept['token'], $token)) {
            Files::delete($file);
        }
    }

    /** @throws \RuntimeException without APP_KEY */
    private function file(#[\SensitiveParameter] string $issuedFor): string
    {
        return $this->directory . '/' . $this->encrypter->mac($issuedFor, self::PURPOSE) . self::SUFFIX;
    }

    /** @return array{token: string, until: int}|null What the file keeps while its time is not up */
    private function read(string $file): ?array
    {
        $payload = Files::read($file);
        if ($payload === null) {
            return null;
        }

        try {
            $kept = json_decode($this->encrypter->decrypt($payload), true);
        } catch (\RuntimeException) {
            return null;
        }

        return is_array($kept) && is_string($kept['token'] ?? null) && is_int($kept['until'] ?? null) && $kept['until'] > now()->getTimestamp()
            ? ['token' => $kept['token'], 'until' => $kept['until']]
            : null;
    }

    /** When a token stops being sent (unix seconds): as its JWT says (endOf()), else MARGIN_SECONDS before a day is up. */
    private static function until(#[\SensitiveParameter] string $token): int
    {
        return self::endOf($token) ?? now()->getTimestamp() + self::DEFAULT_LIFE_SECONDS - self::MARGIN_SECONDS;
    }

    /**
     * When a JWT stops being sent (unix seconds): a margin before the end it names — MARGIN_SECONDS, or a tenth of its
     * life (from its `iat`, else from now) when that is shorter, so a panel giving tokens of a few minutes still has them
     * kept —; null for a token that names no end. An issue moment that cannot be one (before the epoch, after the end)
     * counts as none: a panel's absurd number is never a failure of the shop's arithmetic.
     */
    public static function endOf(#[\SensitiveParameter] string $token): ?int
    {
        $parts = explode('.', $token);
        $claims = count($parts) === 3 ? json_decode((string) Raw::base64($parts[1]), true) : null;
        $end = is_array($claims) ? self::secondsOf($claims['exp'] ?? null) : null;
        if (!is_array($claims) || $end === null) {
            return null;
        }

        $issued = self::secondsOf($claims['iat'] ?? null);
        $from = $issued !== null && $issued >= 0 && $issued <= $end ? $issued : now()->getTimestamp();

        return $end - min(self::MARGIN_SECONDS, $end > $from ? intdiv($end - $from, 10) : 0);
    }

    /** A JWT's moment (NumericDate, RFC 7519: a number, a fraction allowed) in whole seconds; null for anything else. */
    private static function secondsOf(mixed $claim): ?int
    {
        return is_int($claim) || (is_float($claim) && abs($claim) < PHP_INT_MAX) ? (int) $claim : null;
    }
}

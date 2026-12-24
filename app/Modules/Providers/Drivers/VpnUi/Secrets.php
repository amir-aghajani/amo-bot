<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\VpnUi;

use Ramsey\Uuid\Uuid;

/**
 * An account's credentials, made by the shop: VPN-UI mints them in its browser form, and refuses a new client whose
 * entry lacks the one its inbound's protocol knows it by. The account keeps one of each kind for every inbound it is on
 * — one id for VLESS, VMess and TUIC, one password for Trojan and every VPN with a login —, so one set serves them all;
 * a Shadowsocks 2022 inbound alone takes a key of its cipher's length, its own (ssKey()). None of them holds a slash: the
 * panel is asked about a client under its credential, as a part of the address — and a Shadowsocks key too, which the
 * panel makes the account's password when that inbound is its first.
 */
final class Secrets
{
    /** The key a Shadowsocks 2022 cipher takes, bytes; every other cipher takes any password. */
    private const SS_KEYS = ['2022-blake3-aes-128-gcm' => 16, '2022-blake3-aes-256-gcm' => 32, '2022-blake3-chacha20-poly1305' => 32];

    private function __construct(
        #[\SensitiveParameter]
        private readonly string $uuid,
        #[\SensitiveParameter]
        private readonly string $password,
        #[\SensitiveParameter]
        private readonly string $auth,
        #[\SensitiveParameter]
        private readonly string $secret,
    ) {}

    public static function mint(): self
    {
        return new self(Uuid::uuid4()->toString(), bin2hex(random_bytes(16)), bin2hex(random_bytes(16)), bin2hex(random_bytes(16)));
    }

    /**
     * The credentials of an entry on an inbound of `$protocol` (`$method`: a Shadowsocks inbound's cipher), by the names
     * the panel keeps them under. None for GRE, which has none, nor for WireGuard and AmneziaWG, whose keys are the
     * panel's to make.
     *
     * @return array<string, string>
     */
    public function on(string $protocol, string $method = ''): array
    {
        return match ($protocol) {
            'vmess', 'vless' => ['id' => $this->uuid],
            'tuic' => ['id' => $this->uuid, 'password' => $this->password],
            'hysteria', 'hysteria2' => ['auth' => $this->auth],
            'mtproto' => ['secret' => $this->secret],
            'shadowsocks' => ['password' => self::ssKey($method) ?? $this->password],
            'wg-c', 'awg', 'gre', 'wireguard' => [],
            default => ['password' => $this->password],
        };
    }

    /**
     * All of them under the names the panel lifts them onto the account by, whichever inbound's entry carries them: what
     * the inbounds the account joins besides that one are then given.
     *
     * @return array<string, string>
     */
    public function carried(): array
    {
        return ['uuid' => $this->uuid, 'password' => $this->password, 'auth' => $this->auth, 'secret' => $this->secret];
    }

    /** Whether a Shadowsocks cipher takes a key of its own length, which its inbound keeps for itself. */
    public static function isKeyed(string $method): bool
    {
        return self::ssKey($method) !== null;
    }

    /** A key a Shadowsocks 2022 cipher takes; null for a cipher that takes any password. */
    private static function ssKey(string $method): ?string
    {
        $bytes = self::SS_KEYS[strtolower(trim($method))] ?? null;

        if ($bytes === null) {
            return null;
        }
        do {
            $key = base64_encode(random_bytes($bytes));
        } while (str_contains($key, '/'));

        return $key;
    }
}

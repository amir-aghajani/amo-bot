<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\VpnUi;

/**
 * What VPN-UI's protocols differ in for an account on them, by the words the panel names them with (its clients.go,
 * accountproject.go and inbound.go): which field of a client's entry the panel knows it by, which of an entry's fields
 * are its protocol's own, and which protocols run inside Xray.
 */
final class Protocol
{
    /**
     * Those whose clients Xray itself keeps, in its running process: a client the panel writes is put into it, or taken
     * out, on the one inbound the call names — on the others only as Xray next restarts.
     */
    public const XRAY = ['vless', 'vmess', 'trojan', 'hysteria', 'hysteria2', 'tuic', 'anytls', 'naive', self::SHADOWSOCKS];

    public const SHADOWSOCKS = 'shadowsocks';

    /** The Xray inbound of WireGuard: its accounts are in no subscription of the panel's, so nothing on it is sold. */
    public const XRAY_WIREGUARD = 'wireguard';

    /** Those that give each account addresses of a pool, which may be full (GET /{id}/addressing). */
    public const POOLED = ['ikev2', 'l2tp', 'pptp', 'openvpn', 'openconnect', 'sstp', 'wg-c', 'awg', 'gre'];

    /** Those whose keys the panel makes, a pair for each device: an entry without them is given new ones. */
    public const KEYED = ['wg-c', 'awg', self::XRAY_WIREGUARD];

    /** The fields of an entry those keys are in. */
    public const KEYS = ['privKey', 'pubKey', 'psk', 'devices'];

    /**
     * Which inbound a new client is addressed to, first to last: the panel holds that one alone to what its protocol
     * asks — IKEv2 with a shared key takes one account, a login no other account may have, a pool room for one more.
     */
    private const FIRST = ['ikev2', 'l2tp', 'pptp', 'openvpn', 'openconnect', 'sstp', 'ssh', 'wg-c', 'awg', 'gre', 'mtproto', ...self::XRAY];

    /** Those a customer signs in to with a name and a password. */
    private const LOGINS = ['ikev2', 'l2tp', 'pptp', 'openvpn', 'openconnect', 'sstp', 'ssh'];

    /** Those whose entry's `id` repeats the client's name; nothing reads it, but the panel wants one. */
    private const NAMED = ['wg-c', 'awg', 'gre', 'mtproto', self::XRAY_WIREGUARD];

    /**
     * The credentials an entry may carry for the account's other inbounds. The panel lifts each onto the account
     * whenever the entry is written, so one kept from an earlier write would bring an old credential back.
     */
    private const CARRIED = ['uuid', 'password', 'vpnUsername', 'auth', 'secret', 'naiveUsername'];

    /** The field of an entry the panel knows a client by, on an inbound of `$protocol` (its clientIdentityKey()). */
    public static function identityKey(string $protocol): string
    {
        return match ($protocol) {
            'trojan', 'l2tp', 'pptp', 'openvpn', 'openconnect', 'sstp', 'ikev2', 'anytls', 'naive' => 'password',
            self::SHADOWSOCKS => 'email',
            'hysteria', 'hysteria2' => 'auth',
            default => 'id',
        };
    }

    /** Whether what the panel knows a client by is a secret a config of it carries, rather than its name. */
    public static function identityIsSecret(string $protocol): bool
    {
        return in_array($protocol, self::XRAY, true) && $protocol !== self::SHADOWSOCKS;
    }

    public static function inXray(string $protocol): bool
    {
        return in_array($protocol, self::XRAY, true);
    }

    /** Where an inbound of `$protocol` stands among those a new client could be addressed to: the lowest is. */
    public static function precedence(string $protocol): int
    {
        $place = array_search($protocol, self::FIRST, true);

        return is_int($place) ? $place : count(self::FIRST);
    }

    /**
     * What a new entry has besides its credentials (Secrets::on()): the client's name as its login, or where the panel
     * wants an `id` that no one reads; VMess's cipher.
     *
     * @return array<string, string>
     */
    public static function named(string $protocol, string $name): array
    {
        return match (true) {
            in_array($protocol, self::LOGINS, true), in_array($protocol, self::NAMED, true) => ['id' => $name],
            $protocol === 'vmess' => ['security' => 'auto'],
            default => [],
        };
    }

    /**
     * An entry as the panel keeps it, without the credentials it carries for other protocols (CARRIED): the account
     * keeps those it has.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    public static function own(string $protocol, array $entry): array
    {
        return array_diff_key($entry, array_flip(self::others($protocol)));
    }

    /**
     * Whether an entry carries a credential for other protocols, which the panel lifts onto the account when it writes
     * that inbound for a change made on another, too. (The login never changes.)
     *
     * @param array<string, mixed> $entry
     */
    public static function carriesOthers(string $protocol, array $entry): bool
    {
        return array_diff(array_intersect(self::others($protocol), array_keys($entry)), ['vpnUsername']) !== [];
    }

    /** @return list<string> The credentials (CARRIED) that are not `$protocol`'s own */
    private static function others(string $protocol): array
    {
        $own = match ($protocol) {
            'vmess', 'vless', 'gre', 'wg-c', 'awg', self::XRAY_WIREGUARD => [],
            'hysteria', 'hysteria2' => ['auth'],
            'mtproto' => ['secret'],
            default => ['password'],
        };

        return array_values(array_diff(self::CARRIED, $own));
    }
}

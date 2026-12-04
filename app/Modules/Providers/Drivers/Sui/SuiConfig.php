<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Sui;

use Ramsey\Uuid\Uuid;

/**
 * A client's `config` on S-UI: its credentials for each of the panel's protocols, which the panel never makes itself —
 * whoever saves a client sends them. A new client gets all 15 sets as S-UI's own page makes them
 * (s-ui-frontend src/types/clients.ts): one password of 10 letters and digits for the protocols that take a password
 * (the socks family's beside the client's name as its username), one UUID for vless, vmess and tuic, a Shadowsocks key
 * of 32 random bytes (also shadowtls') and one of 16 (a 2022 cipher of 128 bits), and snell's 32-character key. The
 * panel writes the client's name into every set itself.
 */
final class SuiConfig
{
    private const ALPHABET = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /** The length of the password S-UI's page makes. */
    private const PASSWORD_LENGTH = 10;

    private const SNELL_KEY_LENGTH = 32;

    /** The keys of a set that hold a secret (a username is the client's name, and the name is no secret). */
    private const SECRETS = ['uuid', 'password', 'auth_str', 'userkey'];

    /**
     * Fresh credentials for every protocol, for the client `$name`.
     *
     * @return array<string, array<string, string|int>>
     */
    public static function fresh(string $name): array
    {
        $password = self::random(self::PASSWORD_LENGTH);
        $uuid = Uuid::uuid4()->toString();
        $key32 = base64_encode(random_bytes(32));
        $login = ['username' => $name, 'password' => $password];

        return [
            'mixed' => $login,
            'socks' => $login,
            'http' => $login,
            'shadowsocks' => ['name' => $name, 'password' => $key32],
            'shadowsocks16' => ['name' => $name, 'password' => base64_encode(random_bytes(16))],
            'shadowtls' => ['name' => $name, 'password' => $key32],
            'vmess' => ['name' => $name, 'uuid' => $uuid, 'alterId' => 0],
            'vless' => ['name' => $name, 'uuid' => $uuid, 'flow' => 'xtls-rprx-vision'],
            'anytls' => ['name' => $name, 'password' => $password],
            'trojan' => ['name' => $name, 'password' => $password],
            'naive' => $login,
            'hysteria' => ['name' => $name, 'auth_str' => $password],
            'tuic' => ['name' => $name, 'uuid' => $uuid, 'password' => $password],
            'hysteria2' => ['name' => $name, 'password' => $password],
            'snell' => ['name' => $name, 'userkey' => self::random(self::SNELL_KEY_LENGTH)],
        ];
    }

    /**
     * `$config` with new secrets in every protocol's set, for the client `$name` — as S-UI's own page renews them: only
     * the UUIDs, passwords and keys (and the set's name or username) change, so what an admin set by hand beside them
     * (a vless flow cleared on purpose) stays; a set the config lacks is added whole.
     *
     * @param array<mixed> $config
     * @return array<mixed>
     */
    public static function renewed(array $config, string $name): array
    {
        foreach (self::fresh($name) as $protocol => $set) {
            $kept = $config[$protocol] ?? null;
            $config[$protocol] = is_array($kept) ? array_replace($kept, array_intersect_key($set, array_flip([...self::SECRETS, 'name', 'username']))) : $set;
        }

        return $config;
    }

    /**
     * The secrets a config holds — its UUIDs, passwords and keys —, each once; a value that is the client's own name is
     * none (anyone who knows the name could send it).
     *
     * @param array<mixed> $config
     * @return list<string>
     */
    public static function secrets(array $config, string $name): array
    {
        $secrets = [];
        foreach ($config as $set) {
            foreach (is_array($set) ? self::SECRETS : [] as $key) {
                $value = $set[$key] ?? null;
                if (is_string($value) && $value !== '' && strcasecmp($value, $name) !== 0) {
                    $secrets[$value] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($secrets));
    }

    /** `$length` characters of ALPHABET, each drawn by the system's secure generator. */
    private static function random(int $length): string
    {
        $text = '';
        for ($i = 0; $i < $length; $i++) {
            $text .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $text;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Hiddify;

/**
 * The secrets a Hiddify user is known by, minted the way Hiddify mints them (hutils/crypto.py): its UUID — every proxy's
 * credential and its subscription link's path —, its WireGuard keys (`wg_pk`, `wg_pub`, `wg_psk`: a clamped X25519
 * private key, its public key and a preshared key, 32 bytes each in standard base64, as `wg genkey` writes them) and its
 * SSH keys (`ed25519_private_key` in OpenSSH's own container as PEM, `ed25519_public_key` as an "ssh-ed25519 …" line).
 * Hiddify makes the last two only as a user is first stored, so a new link (rotation) sends fresh ones with the new
 * UUID: else its WireGuard and SSH configs would keep working. The keys need PHP's sodium extension (available()).
 */
final class HiddifyKeys
{
    private const SSH_TYPE = 'ssh-ed25519';

    /** OpenSSH wraps its private key's base64 at 70 characters. */
    private const PEM_WIDTH = 70;

    /** OpenSSH pads an unencrypted key's private part to 8 bytes. */
    private const PEM_BLOCK = 8;

    /** Whether this PHP can mint WireGuard and SSH keys: its sodium extension is loaded. */
    public static function available(): bool
    {
        return function_exists('sodium_crypto_scalarmult_base') && function_exists('sodium_crypto_sign_seed_keypair');
    }

    /** A random UUID (version 4), in lower case as Hiddify keeps them. */
    public static function uuid4(): string
    {
        return self::uuidOf(bin2hex(random_bytes(16)));
    }

    /** 32 hex digits (or more: the first 32 are taken) as a version-4 UUID: the version and variant bits set. */
    public static function uuidOf(string $hex): string
    {
        $hex = strtolower(substr($hex, 0, 32));
        $hex[12] = '4';
        $hex[16] = dechex((hexdec($hex[16]) & 0x3) | 0x8);

        return self::format($hex);
    }

    /** 32 hex digits written as a UUID, as they are. */
    public static function format(string $hex): string
    {
        $hex = strtolower($hex);

        return implode('-', [substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12)]);
    }

    /**
     * Fresh WireGuard keys; `$secret` and `$preshared` (32 bytes each) only for a test's known values.
     *
     * @return array{wg_pk: string, wg_pub: string, wg_psk: string}
     */
    public static function wireGuard(?string $secret = null, ?string $preshared = null): array
    {
        // Clamped as `wg genkey` does (curve25519_clamp_secret).
        $secret ??= random_bytes(32);
        $secret[0] = chr(ord($secret[0]) & 248);
        $secret[31] = chr((ord($secret[31]) & 127) | 64);

        return [
            'wg_pk' => base64_encode($secret),
            'wg_pub' => base64_encode(sodium_crypto_scalarmult_base($secret)),
            'wg_psk' => base64_encode($preshared ?? random_bytes(32)),
        ];
    }

    /**
     * A fresh Ed25519 pair as Hiddify stores it; `$seed` (32 bytes) and `$check` only for a test's known values.
     *
     * @return array{ed25519_private_key: string, ed25519_public_key: string}
     */
    public static function ssh(?string $seed = null, ?int $check = null): array
    {
        $pair = sodium_crypto_sign_seed_keypair($seed ?? random_bytes(32));
        $public = sodium_crypto_sign_publickey($pair);
        $blob = self::string(self::SSH_TYPE) . self::string($public);

        return [
            'ed25519_private_key' => self::openSshPrivate($blob, $public, sodium_crypto_sign_secretkey($pair), $check ?? random_int(0, 0xFFFFFFFF)),
            'ed25519_public_key' => self::SSH_TYPE . ' ' . base64_encode($blob),
        ];
    }

    /**
     * OpenSSH's private key container (PROTOCOL.key), unencrypted: the public key, then the private part — a check number
     * twice, the key type, the public key, the 64-byte secret (seed and public key), an empty comment, padding 1, 2, 3, …
     * —, armoured as PEM.
     */
    private static function openSshPrivate(string $blob, string $public, string $secret, int $check): string
    {
        $private = pack('NN', $check, $check) . self::string(self::SSH_TYPE) . self::string($public) . self::string($secret) . self::string('');
        for ($pad = 1; strlen($private) % self::PEM_BLOCK !== 0; $pad++) {
            $private .= chr($pad);
        }
        $key = "openssh-key-v1\0" . self::string('none') . self::string('none') . self::string('') . pack('N', 1) . self::string($blob) . self::string($private);

        return "-----BEGIN OPENSSH PRIVATE KEY-----\n" . chunk_split(base64_encode($key), self::PEM_WIDTH, "\n") . "-----END OPENSSH PRIVATE KEY-----\n";
    }

    /** SSH's string: its length (four bytes, big-endian), then its bytes. */
    private static function string(string $bytes): string
    {
        return pack('N', strlen($bytes)) . $bytes;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Providers\Support;

/** WireGuard keys for the panels that take a new client's from the shop (Hiddify, NX-Panel). */
final class WireGuardKey
{
    /**
     * A private key as `wg genkey` makes one: 32 random bytes clamped for X25519 (curve25519_clamp_secret), raw; `$bytes`
     * only for a test's known values.
     */
    public static function secret(?string $bytes = null): string
    {
        $bytes ??= random_bytes(32);
        $bytes[0] = chr(ord($bytes[0]) & 248);
        $bytes[31] = chr((ord($bytes[31]) & 127) | 64);

        return $bytes;
    }
}

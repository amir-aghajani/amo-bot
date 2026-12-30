<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Tron;

/**
 * A TRON address in its two forms: base58check, which wallets show (34 characters from «T»), and the 21 bytes in hex
 * (`41` and 40 digits), which half of TronGrid's answers write. Read in plain PHP, its checksum included, so a mistyped
 * one is told without asking anybody.
 */
final class TronAddress
{
    private const ALPHABET = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';

    /** Bytes of an address with its checksum, and of the checksum alone. */
    private const BYTES = 25;
    private const CHECKSUM = 4;

    /** The base58 address in hex, in small letters; null for what is no address. */
    public static function hex(string $address): ?string
    {
        if (preg_match('/\AT[' . self::ALPHABET . ']{33}\z/', $address) !== 1) {
            return null;
        }
        // Long division over bytes: the number is past PHP's integers.
        $bytes = array_fill(0, self::BYTES, 0);
        foreach (str_split($address) as $char) {
            $carry = (int) strpos(self::ALPHABET, $char);
            for ($i = self::BYTES - 1; $i >= 0; $i--) {
                $carry += $bytes[$i] * 58;
                $bytes[$i] = $carry & 255;
                $carry >>= 8;
            }
            if ($carry !== 0) {
                return null;
            }
        }
        $raw = pack('C*', ...$bytes);
        $body = substr($raw, 0, self::BYTES - self::CHECKSUM);
        $sum = substr(hash('sha256', hash('sha256', $body, true), true), 0, self::CHECKSUM);

        return $body[0] === "\x41" && hash_equals($sum, substr($raw, -self::CHECKSUM)) ? bin2hex($body) : null;
    }
}

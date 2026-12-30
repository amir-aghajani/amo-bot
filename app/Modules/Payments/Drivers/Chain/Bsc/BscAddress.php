<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Bsc;

/**
 * An address of BNB Smart Chain, as of every chain of Ethereum's kind: `0x` and 40 hex digits, its letters' case no part
 * of it. Kept in small letters, the one spelling every server makes alike. Wallets write it in mixed case, which is its
 * checksum (EIP-55), so a mistyped one is told; one typed in small letters or in capitals alone carries none.
 */
final class BscAddress
{
    /** The address in small letters; null for what is none, or whose mixed case is not its checksum's. */
    public static function read(string $typed): ?string
    {
        if (preg_match('/\A0x([0-9a-f]{40})\z/i', $typed, $found) !== 1) {
            return null;
        }
        $digits = $found[1];
        $small = strtolower($digits);

        return in_array($digits, [$small, strtoupper($digits), self::checksummed($small)], true) ? "0x{$small}" : null;
    }

    /** 40 digits in the case their checksum gives them: a letter is a capital where the same digit of their Keccak-256 is 8 or more. */
    private static function checksummed(string $digits): string
    {
        $hash = Keccak::hash($digits);
        foreach (str_split($digits) as $i => $digit) {
            $digits[$i] = hexdec($hash[$i]) >= 8 ? strtoupper($digit) : $digit;
        }

        return $digits;
    }
}

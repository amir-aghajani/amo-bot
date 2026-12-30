<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Ton;

/**
 * The 256-bit hash that names a transaction or a message on TON, in the one form the shop keeps: 64 hex digits, in small
 * letters. toncenter's answers and half the explorers write it in base64, others in base64url or hex.
 */
final class TonHash
{
    /** A hash in any of its forms; null for anything else. */
    public static function hex(mixed $hash): ?string
    {
        if (!is_string($hash)) {
            return null;
        }
        if (preg_match('/\A(?:0x)?([0-9a-f]{64})\z/i', $hash, $digits) === 1) {
            return strtolower($digits[1]);
        }
        $bytes = preg_match('~\A[A-Za-z0-9+/_-]{43}=?\z~', $hash) === 1 ? (string) base64_decode(strtr($hash, '-_', '+/'), true) : '';

        return strlen($bytes) === 32 ? bin2hex($bytes) : null;
    }

    /**
     * The hash in what a payer or support pasted, among any words: itself, or an explorer's link (tonviewer.com/transaction/…,
     * tonscan.org/tx/…, ton.cx/tx/<time>:<hash>:<address>, or one with `hash=`); null for none, or for more than one. A
     * base64 hash may hold a slash of its own, so a link is not split at them.
     */
    public static function pasted(string $pasted): ?string
    {
        $found = [];
        foreach (preg_split('/\s+/', $pasted) ?: [] as $text) {
            if (preg_match('~/(?:transaction|tx)/([^?#]+)~i', $text, $link) === 1 || preg_match('~[?&]hash=([^&#]+)~i', $text, $link) === 1) {
                $text = rtrim($link[1], '/');
            }
            $text = rawurldecode($text);
            $found[] = self::hex(preg_match('/\A\d+:([^:]+):[^:]+\z/', $text, $parts) === 1 ? $parts[1] : $text);
        }
        $hashes = array_unique(array_filter($found));

        return count($hashes) === 1 ? reset($hashes) : null;
    }
}

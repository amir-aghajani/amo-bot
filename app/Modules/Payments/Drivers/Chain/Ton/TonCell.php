<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Ton;

/**
 * TON's cells — what its contracts read and write — as toncenter carries them: a «bag of cells» in base64. Of one only
 * the root's own data is read here, which holds all the shop asks for: an address a contract answers with, a jetton
 * message's amount. One is written: the address a contract is asked about.
 */
final class TonCell
{
    private const MAGIC = "\xB5\xEE\x9C\x72";

    /** A bag of one cell of an address, up to its data: a byte for each count, no checksum, 267 bits. */
    private const ADDRESS_BAG = "\xB5\xEE\x9C\x72\x01\x01\x01\x01\x00\x24\x00\x00\x43";

    /** Before an address's workchain and account: «a standard address, none of it replaced». And what fills its last byte. */
    private const ADDRESS_TAG = '100';
    private const ADDRESS_END = '10000';

    /** A cell of the raw address of an account in the basechain. */
    public static function ofAddress(string $raw): string
    {
        $bits = self::ADDRESS_TAG . self::bits("\0" . hex2bin(substr($raw, 2))) . self::ADDRESS_END;

        return base64_encode(self::ADDRESS_BAG . implode('', array_map(static fn(string $byte): string => chr((int) bindec($byte)), str_split($bits, 8))));
    }

    /** The raw address a cell holds, of an account in the basechain; null for anything else. */
    public static function address(mixed $bag): ?string
    {
        $data = self::data($bag);
        if ($data === null || preg_match('/\A' . self::ADDRESS_TAG . '0{8}([01]{256})' . self::ADDRESS_END . '\z/', self::bits($data), $found) !== 1) {
            return null;
        }

        return '0:' . strtoupper(implode('', array_map(static fn(string $byte): string => sprintf('%02x', bindec($byte)), str_split($found[1], 8))));
    }

    /** The data of a bag's root cell, whole bytes; null for what is no bag of one root. */
    public static function data(mixed $bag): ?string
    {
        $bytes = is_string($bag) ? (string) base64_decode($bag, true) : '';
        if (!str_starts_with($bytes, self::MAGIC) || strlen($bytes) < 6) {
            return null;
        }
        // The header: flags with the bytes of a count, the bytes of an offset, three counts (cells, roots, absent), the
        // cells' size, the root's place and, when flagged, each cell's offset.
        $flags = ord($bytes[4]);
        $count = $flags & 7;
        $offset = ord($bytes[5]);
        if ($count < 1 || $count > 4 || $offset < 1 || $offset > 8) {
            return null;
        }
        $number = static fn(int $at): int => (int) hexdec(bin2hex(substr($bytes, $at, $count)));
        $root = 6 + 3 * $count + $offset;
        if ($number(6 + $count) !== 1 || $number($root) !== 0) {
            return null;
        }
        $cell = $root + $count + (($flags & 0x80) !== 0 ? $number(6) * $offset : 0);
        // A cell: how many it refers to, twice its bytes (less one when the last is part full), its data.
        $head = substr($bytes, $cell, 2);
        if (strlen($head) !== 2 || ord($head[0]) > 4) {
            return null;
        }
        $length = intdiv(ord($head[1]) + 1, 2);
        $data = substr($bytes, $cell + 2, $length);

        return strlen($data) === $length ? $data : null;
    }

    private static function bits(string $bytes): string
    {
        return $bytes === '' ? '' : implode('', array_map(static fn(string $byte): string => sprintf('%08b', ord($byte)), str_split($bytes)));
    }
}

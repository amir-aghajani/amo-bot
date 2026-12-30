<?php

declare(strict_types=1);

namespace App\Modules\Payments\Drivers\Chain\Bsc;

/**
 * Keccak-256, the hash of every chain of Ethereum's kind, worked out in PHP: its own `sha3-256` is the later standard,
 * which pads the text otherwise and gives another hash, and only a new OpenSSL has this one. A lane of the state is one
 * of PHP's 64-bit integers.
 */
final class Keccak
{
    /** Bytes of the text taken in at a time, and the lanes they fill. */
    private const RATE = 136;
    private const RATE_LANES = 17;

    /** Each round's constant (iota); one of the top bit is past PHP's hex literals, which would make it a float. */
    private const ROUNDS = [
        0x1, 0x8082, PHP_INT_MIN | 0x808A, PHP_INT_MIN | 0x80008000, 0x808B, 0x80000001,
        PHP_INT_MIN | 0x80008081, PHP_INT_MIN | 0x8009, 0x8A, 0x88, 0x80008009, 0x8000000A,
        0x8000808B, PHP_INT_MIN | 0x8B, PHP_INT_MIN | 0x8089, PHP_INT_MIN | 0x8003, PHP_INT_MIN | 0x8002, PHP_INT_MIN | 0x80,
        0x800A, PHP_INT_MIN | 0x8000000A, PHP_INT_MIN | 0x80008081, PHP_INT_MIN | 0x8080, 0x80000001, PHP_INT_MIN | 0x80008008,
    ];

    /** The lanes in the order each takes the one before it (pi), and the bits it is turned by on the way (rho). */
    private const MOVES = [
        10 => 1, 7 => 3, 11 => 6, 17 => 10, 18 => 15, 3 => 21, 5 => 28, 16 => 36, 8 => 45, 21 => 55, 24 => 2, 4 => 14,
        15 => 27, 23 => 41, 19 => 56, 13 => 8, 12 => 25, 2 => 43, 20 => 62, 14 => 18, 22 => 39, 9 => 61, 6 => 20, 1 => 44,
    ];

    /** The hash of `$text`, in hex. */
    public static function hash(string $text): string
    {
        $padded = $text . "\x01" . str_repeat("\0", self::RATE - 1 - strlen($text) % self::RATE);
        $padded[-1] = $padded[-1] | "\x80";
        $state = array_fill(0, 25, 0);
        foreach (str_split($padded, self::RATE) as $block) {
            foreach (array_values((array) unpack('P' . self::RATE_LANES, $block)) as $i => $lane) {
                $state[$i] ^= $lane;
            }
            $state = self::mixed($state);
        }

        return bin2hex(pack('P4', ...array_slice($state, 0, 4)));
    }

    /**
     * The state after the 24 rounds.
     *
     * @param array<int, int> $state
     * @return array<int, int>
     */
    private static function mixed(array $state): array
    {
        foreach (self::ROUNDS as $constant) {
            // Theta: each lane with the two columns beside its own.
            $columns = [];
            for ($x = 0; $x < 5; $x++) {
                $columns[$x] = $state[$x] ^ $state[$x + 5] ^ $state[$x + 10] ^ $state[$x + 15] ^ $state[$x + 20];
            }
            for ($i = 0; $i < 25; $i++) {
                $state[$i] ^= $columns[($i + 4) % 5] ^ self::turned($columns[($i + 1) % 5], 1);
            }
            $carried = $state[1];
            foreach (self::MOVES as $to => $bits) {
                [$state[$to], $carried] = [self::turned($carried, $bits), $state[$to]];
            }
            // Chi: each lane with the next two of its row.
            for ($row = 0; $row < 25; $row += 5) {
                $lanes = array_slice($state, $row, 5);
                for ($x = 0; $x < 5; $x++) {
                    $state[$row + $x] = $lanes[$x] ^ (~$lanes[($x + 1) % 5] & $lanes[($x + 2) % 5]);
                }
            }
            $state[0] ^= $constant;
        }

        return $state;
    }

    /** A lane turned left by 1 to 62 bits: PHP's `>>` copies the sign in from the left, which is masked off. */
    private static function turned(int $lane, int $bits): int
    {
        return ($lane << $bits) | (($lane >> (64 - $bits)) & ((1 << $bits) - 1));
    }
}

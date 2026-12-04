<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Sui;

/**
 * A client's name on S-UI beside the shop's. S-UI's name is also the client's subscription link and its sing-box user,
 * so a client the shop makes there is named `<shop name>~<tail>`: a secret tail of TAIL_LENGTH lower-case letters and
 * digits (some 62 bits) that nobody guesses from the shop's name, and that a new link (rotation) replaces. `~` is in no
 * name of the shop's (SuiDriver's name rule), so the tail is unmistakable — and `~` is a plain character in a URL, a
 * sing-box user name and a socks or HTTP username. The shop knows the client by its own name: an S-UI name stands for
 * the shop's name with a tail, or as it is (a client made before the tail, or by hand and claimed); a `~`-tail is
 * dropped from what S-UI reports, and any other name reads exactly as it is.
 */
final class SuiName
{
    /** The tail's characters, after its `~`. */
    public const TAIL_LENGTH = 12;

    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    /** A tail at the end of a name, its `~` included. */
    private const TAIL = '~[a-z0-9]{12}';

    /** A new S-UI name for the shop's client `$name`: it with a fresh tail, each character drawn by the system's secure generator. */
    public static function fresh(string $name): string
    {
        $tail = '';
        for ($i = 0; $i < self::TAIL_LENGTH; $i++) {
            $tail .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return "{$name}~{$tail}";
    }

    /** The shop's name for an S-UI name: without the `~`-tail it ends with, if any (once). */
    public static function shop(string $suiName): string
    {
        $shop = (string) preg_replace('/' . self::TAIL . '\z/', '', $suiName);

        return $shop !== '' ? $shop : $suiName;
    }

    /**
     * How an S-UI name stands for the shop's `$name`: 2 with a tail (the shop's own make), 1 as it is (an older or
     * hand-made client), 0 not at all. Of several clients for one name, the shop takes the highest, then the newest.
     */
    public static function rank(string $suiName, string $name): int
    {
        return match (true) {
            preg_match('/^' . preg_quote($name, '/') . self::TAIL . '\z/', $suiName) === 1 => 2,
            $suiName === $name => 1,
            default => 0,
        };
    }
}

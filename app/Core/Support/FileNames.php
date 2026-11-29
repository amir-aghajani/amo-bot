<?php

declare(strict_types=1);

namespace App\Core\Support;

/** A file name as it is kept or handed over: the one place a sender's name is made safe to keep, and a long one cut. */
final class FileNames
{
    /**
     * A file name as the sender's device gave it, kept to show and to save the file under: its last part alone, without
     * the characters a viewer acts on (control codes, bidi overrides), `$most` characters at most (cut()); null for none.
     */
    public static function clean(?string $name, int $most): ?string
    {
        $clean = (string) preg_replace('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', '', (string) $name);
        $clean = trim(basename(str_replace('\\', '/', $clean)));

        return $clean === '' ? null : self::cut($clean, $most);
    }

    /**
     * A file name `$most` characters at most: a longer one loses the end of its name, never its extension (ten characters
     * at most) — an app saved without `.apk` does not install.
     */
    public static function cut(string $name, int $most): string
    {
        if (mb_strlen($name) <= $most) {
            return $name;
        }
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $keep = $extension !== '' && mb_strlen($extension) <= 10 ? '.' . $extension : '';

        return rtrim(mb_substr($name, 0, $most - mb_strlen($keep))) . $keep;
    }
}

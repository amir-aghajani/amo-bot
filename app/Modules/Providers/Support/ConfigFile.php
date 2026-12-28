<?php

declare(strict_types=1);

namespace App\Modules\Providers\Support;

/**
 * A config that is a file's text and not a link — a WireGuard or AmneziaWG `.conf`, which its app takes as a file or
 * as the QR code of its text —, carried where a client's config links are (ProviderInterface::configsOf()), so that a
 * server hands it over as it hands those over («تحویل سرویس» «کانفیگ») and everything that keeps, counts and sends
 * configs keeps working: one line, `conf://<the text in URL-safe base64>#<the file's name>`. The bot sends it as a file
 * with the QR code of its text, the panels and the mini app offer both, a website decodes it itself.
 *
 * The text is the panel's, as it gave it: the shop writes no config itself. The line is the connector's alone to make
 * (line()): one a panel lists among its links is dropped (ConfigLinks::clean()). The panels' copy of read() is
 * `configFile()` in `resources/panel/src/lib/config-links.ts`: the two change together.
 */
final class ConfigFile
{
    /** The scheme of the line that carries a file. */
    public const SCHEME = 'conf';

    /**
     * The longest text carried, in bytes: its line stays within ConfigLinks::MAX_LENGTH. (A QR code a phone reads holds
     * far less: a file's code is drawn only for a text of QrCard::FILE_TEXT_MOST at most.)
     */
    public const TEXT_MOST = 2800;

    /** Every file's extension, whatever its line calls it: what a customer is sent is a config, never a program. */
    private const EXTENSION = '.conf';

    /**
     * The longest name of a file before its extension: WireGuard's apps name the tunnel after the file, and take at most
     * 15 of `a-zA-Z0-9_=+.-` (Android refuses to import a longer one).
     */
    public const TUNNEL_MOST = 15;

    /**
     * How much of a longer name's end is kept, the rest from its start: a customer's services are told apart at the end
     * of their names (`amir_1`, `amir_2`), and two files of one name are one tunnel to the app.
     */
    private const TUNNEL_END = 8;

    /** What a file is called, before its extension, when its panel gave no name that can be kept. */
    private const UNNAMED = 'config';

    private function __construct(
        /** The file's name, safe to save under: Latin letters, digits and `_ . = + -`, ending in `.conf`. */
        public readonly string $name,
        /** Its text, lines ended by `\n`. */
        public readonly string $text,
    ) {}

    /**
     * The file `$name` with `$text` as a config's line; null for a text that is empty, is no UTF-8 text, holds a NUL or
     * is too long to carry — a connector then says so, never hands over half a file.
     */
    public static function line(string $name, string $text): ?string
    {
        $text = self::lines($text);
        if ($text === '' || strlen($text) > self::TEXT_MOST || preg_match('//u', $text) !== 1 || str_contains($text, "\0")) {
            return null;
        }

        return self::SCHEME . '://' . rtrim(strtr(base64_encode($text), '+/', '-_'), '=') . '#' . rawurlencode(self::named($name));
    }

    /** The file a config's line carries; null for a config that is a link, or a line that is no whole file. */
    public static function read(string $config): ?self
    {
        if (preg_match('~^(?i:' . self::SCHEME . ')://([A-Za-z0-9_-]+)(?:#(\S*))?\z~', $config, $parts) !== 1) {
            return null;
        }
        $text = base64_decode(strtr($parts[1], '-_', '+/'), true);
        if ($text === false || self::lines($text) === '' || strlen($text) > self::TEXT_MOST || preg_match('//u', $text) !== 1 || str_contains($text, "\0")) {
            return null;
        }

        return new self(self::named(rawurldecode($parts[2] ?? '')), self::lines($text));
    }

    /** Whether the config is a file's line, its scheme in either case (read() says whether it is a whole one). */
    public static function is(string $config): bool
    {
        return strncasecmp($config, self::SCHEME . '://', strlen(self::SCHEME) + 3) === 0;
    }

    /** The text with its lines ended alike and one line break at its end; '' for nothing but space. */
    private static function lines(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));

        return $text === '' ? '' : $text . "\n";
    }

    /**
     * A name a file can be saved under anywhere, always a `.conf`'s: one that ends otherwise gets the extension after
     * its own (`update.bat.conf`). Before it, what is no Latin letter, digit or `_ . = + -` becomes `_`, no dot stands
     * first (a hidden file) nor last (Windows drops it), and a name past TUNNEL_MOST keeps its start and its end
     * (TUNNEL_END), so that WireGuard's apps import it and two services' files stay two; nothing left but `_` is
     * UNNAMED.
     */
    private static function named(string $name): string
    {
        $name = (string) preg_replace('/[^A-Za-z0-9_.=+\-]+/', '_', trim($name));
        $tunnel = trim((string) preg_replace('/\.conf\.*\z/i', '', $name), '.');
        if (strlen($tunnel) > self::TUNNEL_MOST) {
            $tunnel = substr($tunnel, 0, self::TUNNEL_MOST - self::TUNNEL_END) . substr($tunnel, -self::TUNNEL_END);
        }

        return (trim($tunnel, '_') === '' ? self::UNNAMED : $tunnel) . self::EXTENSION;
    }
}

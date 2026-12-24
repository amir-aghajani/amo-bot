<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\Http\Urls;

/**
 * Takes secrets out of text bound for a log line or an error: bot tokens (Telegram's URLs carry them), the login of an
 * address (a panel's SOCKS5 proxy: socks5h://user:password@host), a key an address carries in its query (a payment
 * gateway's: …?api_key=…), the secret segment the machine addresses end with (Urls::SECRET_PATHS) and the values of a
 * statement the database refused (statement()). Logs get pasted into issues; a token there is the bot.
 */
final class Redact
{
    private const TOKENS = [
        // An address's login: scheme://user:password@host.
        '~\b([a-z][a-z0-9+.-]*://)[^\s/?#@\'"<>]+@~i' => '$1***@',
        // Telegram's URLs: …/bot<token>/<method> and …/file/bot<token>/<path>.
        '~bot\d+:[A-Za-z0-9_-]+~' => 'bot***',
        // A bare token (123456789:AA…, 35 characters after the colon).
        '~\b\d{5,}:[A-Za-z0-9_-]{30,}~' => '***',
        // A key in an address's query: ?api_key=…, &token=…, &access_token=…
        '~([?&](?:[\w.-]*[_.-])?(?:api_?key|secret|token|password|key)=)[^&\s#\'"<>]+~i' => '$1***',
    ];

    /** One segment of a path, as far as a log line shows it. */
    private const SEGMENT = '[^/\s?#"\']';

    /**
     * What Laravel's QueryException adds to the driver's words, to its message's end: the connection, which stays, and the
     * statement. A `; ` between them is statement()'s own: such a message was done already.
     */
    private const STATEMENT = '~ \((Connection: (?:(?!; ).)*?), SQL: (.*)\z~s';

    /** A statement that carries no value: whole, it says what an upgrade stopped at. */
    private const VALUELESS = '~\A\s*(?:alter|create|drop|rename|truncate)\b~i';

    /** @var array<string, string>|null Pattern => replacement */
    private static ?array $patterns = null;

    public static function text(string $text): string
    {
        $patterns = self::$patterns ??= self::TOKENS + self::secretPaths();

        return (string) preg_replace(array_keys($patterns), array_values($patterns), self::statement($text));
    }

    /**
     * A failure's message without the values of the statement the database refused — a customer's subscription link among
     * them —: the driver's own words, the connection, then what was done to which table. Where the statement ends cannot be told from its
     * values, so whatever follows it goes too: asked of a message by itself.
     */
    public static function statement(string $message): string
    {
        return (string) preg_replace_callback(self::STATEMENT, static function (array $found): string {
            [$whole, $connection, $sql] = $found;
            if (preg_match(self::VALUELESS, $sql) === 1) {
                return $whole;
            }
            $verb = strtok(ltrim($sql), " \n\t");
            $table = preg_match('~\b(?:into|update|from)\s+[`"](\w+)[`"]~i', $sql, $named) === 1 ? ' ' . $named[1] : '';

            return " ({$connection}; {$verb}{$table}, values left out)";
        }, $message);
    }

    /**
     * A pattern per machine address matching its last segment, the secret (an address that only shares a prefix, like
     * `/webhooks/telegram/bot/…`, is not mistaken for one).
     *
     * @return array<string, string>
     */
    private static function secretPaths(): array
    {
        $patterns = [];
        foreach (Urls::SECRET_PATHS as $path) {
            $prefix = substr($path, 0, (int) strrpos($path, '{'));
            $literals = array_map(static fn(string $literal): string => preg_quote($literal, '~'), preg_split(Urls::PLACEHOLDER, $prefix) ?: []);
            $patterns['~(' . implode(self::SEGMENT . '+', $literals) . ')' . self::SEGMENT . '++(?!/)~'] = '$1***';
        }

        return $patterns;
    }
}

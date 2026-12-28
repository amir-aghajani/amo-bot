<?php

declare(strict_types=1);

namespace App\Core\Security;

/**
 * An outside service may write back the credential it was sent — «bad key …», a page that quotes the request —, and its
 * words go to the log, a report group or a screen: hide() takes the credential out of them, in each form it may be
 * written in.
 */
final class SecretMask
{
    /** What a secret is shown as. */
    public const MASK = '••••';

    /**
     * `$text` with each of `$secrets` written as MASK, in every form it may be written back (forms()) and whatever its
     * case: `%2f` for `%2F`, a key in small letters.
     *
     * @param list<string> $secrets
     */
    public static function hide(string $text, #[\SensitiveParameter] array $secrets): string
    {
        return $text === '' || $secrets === [] ? $text : str_ireplace(self::forms($secrets), self::MASK, $text);
    }

    /**
     * Each of `$secrets` as it is and as a service may write it back (written()), the longest first, so one inside another
     * goes with it.
     *
     * @param list<string> $secrets
     * @return list<string>
     */
    public static function forms(#[\SensitiveParameter] array $secrets): array
    {
        $forms = [];
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                array_push($forms, $secret, ...self::written($secret));
            }
        }
        $forms = array_values(array_unique($forms));
        usort($forms, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

        return $forms;
    }

    /**
     * The ways a service may write `$secret` back, each with those of its language's writers that differ:
     *
     * - in a URL (inUrl()), and encoded twice, in an address inside another: `/login?next=…`;
     * - in JSON text (inJson()) — a page quoting a request —, and that as a page prints it;
     * - in HTML (inHtml());
     * - in XML text (`&`, `<` and `>` as entities, the quotes left — an XML-RPC request a fault quotes —), and that again
     *   as a page prints it;
     * - as Python prints a value (repr(): a backslash doubled, a `'` escaped or left);
     * - in base64 (a header it quotes), either alphabet's, padded or not — and a secret that is base64 itself (HTTP Basic's
     *   login) without its padding.
     *
     * @return list<string>
     */
    private static function written(string $secret): array
    {
        $json = self::inJson($secret);
        $xml = htmlspecialchars($secret, ENT_XML1 | ENT_NOQUOTES | ENT_SUBSTITUTE);
        $base64 = base64_encode($secret);

        return [
            ...self::inUrl($secret),
            rawurlencode(rawurlencode($secret)),
            ...$json,
            ...array_merge(...array_map(self::inHtml(...), $json)),
            ...self::inHtml($secret),
            $xml,
            ...self::inHtml($xml),
            str_replace('\\', '\\\\', $secret),
            str_replace(['\\', "'"], ['\\\\', "\\'"], $secret),
            $base64,
            rtrim($base64, '='),
            rtrim(strtr($base64, '+/', '-_'), '='),
            preg_match('~\A(?:[A-Za-z0-9+/]{4})+[A-Za-z0-9+/]{2,3}={1,2}\z~', $secret) === 1 ? rtrim($secret, '=') : $secret,
        ];
    }

    /**
     * `$text` percent-encoded: everything but letters, digits and `-_.~` (rawurlencode); a query's (urlencode, `+` for a
     * space); JavaScript's encodeURIComponent, which leaves `!'()*`; Python's quote, which leaves `/`.
     *
     * @return list<string>
     */
    private static function inUrl(string $text): array
    {
        $encoded = rawurlencode($text);

        return [
            $encoded,
            urlencode($text),
            strtr($encoded, ['%21' => '!', '%27' => "'", '%28' => '(', '%29' => ')', '%2A' => '*']),
            str_replace('%2F', '/', $encoded),
        ];
    }

    /**
     * `$text` inside a JSON string: PHP's (`\/`, letters beyond ASCII as `\u…` or left), Python's (`/` left, letters
     * escaped), JavaScript's (both left) and Go's (`\u0026` for `&` too); and `\/` alone.
     *
     * @return list<string>
     */
    private static function inJson(string $text): array
    {
        $json = static fn(int $flags): string => substr((string) json_encode($text, $flags | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);

        return [
            $json(0),
            $json(JSON_UNESCAPED_UNICODE),
            $json(JSON_UNESCAPED_SLASHES),
            $json(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $json(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
            str_replace('/', '\\/', $text),
        ];
    }

    /**
     * `$text` as a page prints it: its entities, the quotes' in each spelling or left, Go's `&#43;` for `+`.
     *
     * @return list<string>
     */
    private static function inHtml(string $text): array
    {
        $html = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401);
        $numbered = str_replace(['&quot;', '&#039;'], ['&#34;', '&#39;'], $html);

        return [
            $html,
            htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5),
            htmlspecialchars($text, ENT_COMPAT | ENT_SUBSTITUTE | ENT_HTML401),
            str_replace('&#039;', '&#39;', $html),
            str_replace('&#039;', '&#x27;', $html),
            $numbered,
            str_replace('+', '&#43;', $numbered),
        ];
    }
}

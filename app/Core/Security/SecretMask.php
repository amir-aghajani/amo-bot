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
     * The ways a service may write `$secret` back: in a URL (rawurlencode, urlencode — a query, a redirect's Location —,
     * and encoded twice, in an address inside another: `/login?next=…`), in JSON text (its escapes, `\/` among them, and
     * Go's `\u0026` for `&` — a page quoting a request), in HTML (its entities, the quotes' in each spelling, Go's `&#43;`
     * for `+`) and in base64 (a header it quotes), either alphabet's.
     *
     * @return list<string>
     */
    private static function written(string $secret): array
    {
        $html = htmlspecialchars($secret, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401);
        $numbered = str_replace(['&quot;', '&#039;'], ['&#34;', '&#39;'], $html);
        $json = static fn(int $flags): string => substr((string) json_encode($secret, $flags | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);

        return [
            rawurlencode($secret),
            urlencode($secret),
            rawurlencode(rawurlencode($secret)),
            $html,
            htmlspecialchars($secret, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5),
            str_replace('&#039;', '&#39;', $html),
            str_replace('&#039;', '&#x27;', $html),
            $numbered,
            str_replace('+', '&#43;', $numbered),
            base64_encode($secret),
            rtrim(strtr(base64_encode($secret), '+/', '-_'), '='),
            str_replace('/', '\\/', $secret),
            $json(0),
            $json(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $json(JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Providers\Support;

use App\Core\Security\SecretMask;
use App\Modules\Providers\Models\Server;
use GuzzleHttp\Cookie\CookieJar;

/**
 * A panel may write the shop's own secrets back at it — an error page that prints the request, «bad token …», a redirect
 * with the token in its address —, and its words are shown, kept on the server, reported to a group and logged. So every
 * failure of a panel masks them as it is made (ProviderException and its kinds pass what they quote through hide()),
 * whatever the connector: PanelHttp::send() says whose they are, the panel asked last being the one that is quoted.
 */
final class PanelSecrets
{
    /** What a secret is shown as. */
    public const MASK = SecretMask::MASK;

    /** A secret shorter than this is not looked for: it would mask half of what the panel says. */
    private const LEAST = 4;

    /** The columns of a server a connector's form keeps its secrets in (`Core\Forms\Fields\Secret`). */
    public const COLUMNS = ['api_token', 'password', 'totp_secret', 'proxy_password'];

    /** The headers a connector signs in with: Authorization, X-API-Key, Token, Hiddify-API-Key, X-CSRF-Token, Cookie. */
    private const HEADERS = '/auth|key|token|cookie/i';

    /** @var list<string> Those of the panel asked last. */
    private static array $asked = [];

    /**
     * A server's own secrets: the credentials its form keeps — its login as HTTP Basic writes it too —, and its address's
     * path, which many panels are hidden behind.
     *
     * @return list<string>
     */
    public static function of(Server $server): array
    {
        $secrets = array_map(static fn(string $column): string => (string) $server->getAttribute($column), self::COLUMNS);
        if (($server->username ?? '') !== '' && ($server->password ?? '') !== '') {
            $secrets[] = base64_encode("{$server->username}:{$server->password}");
        }
        $path = trim((string) parse_url($server->base_url, PHP_URL_PATH), '/');
        if (strlen($path) >= self::LEAST) {
            $secrets[] = "/{$path}";
        }

        return array_values(array_filter($secrets, static fn(string $secret): bool => $secret !== ''));
    }

    /**
     * The panel at `$connection` is being asked with `$options`: its server's secrets, and what the request signs in with
     * — a token or cookies a sign-in gave are on no server —, and what it carries of a customer's (`$carried`:
     * PanelHttp::CARRIES), are what a failure from here on masks.
     *
     * @param array<string, mixed> $options Guzzle request options
     * @param list<string> $carried
     */
    public static function asked(PanelConnection $connection, array $options, #[\SensitiveParameter] array $carried = []): void
    {
        self::$asked = [...$connection->secrets, ...$carried];
        foreach ((array) ($options['headers'] ?? []) as $name => $value) {
            if (is_string($value) && preg_match(self::HEADERS, (string) $name) === 1) {
                self::$asked[] = (string) preg_replace('/^(Bearer|Basic) /i', '', $value);
                if (strcasecmp((string) $name, 'Cookie') === 0) {
                    // Each cookie's value by itself: a panel names the session it refuses, not the whole header.
                    array_push(self::$asked, ...array_map(static fn(string $cookie): string => trim(explode('=', $cookie, 2)[1] ?? ''), explode(';', $value)));
                }
            }
        }
        if (($options['cookies'] ?? null) instanceof CookieJar) {
            array_push(self::$asked, ...array_map(static fn(array $cookie): string => (string) ($cookie['Value'] ?? ''), $options['cookies']->toArray()));
        }
    }

    /** `$text`, which quotes the panel asked last, without that panel's secrets. */
    public static function hide(string $text): string
    {
        return self::mask($text, self::$asked);
    }

    /**
     * `$text` with each of `$secrets` long enough to look for masked (SecretMask::hide()).
     *
     * @param list<string> $secrets
     */
    public static function mask(string $text, #[\SensitiveParameter] array $secrets): string
    {
        return SecretMask::hide($text, self::worth($secrets));
    }

    /**
     * The secrets long enough to look for, each in every form a panel may write it back (SecretMask::forms()).
     *
     * @param list<string> $secrets
     * @return list<string>
     */
    public static function forms(#[\SensitiveParameter] array $secrets): array
    {
        return SecretMask::forms(self::worth($secrets));
    }

    /**
     * @param list<string> $secrets
     * @return list<string>
     */
    private static function worth(#[\SensitiveParameter] array $secrets): array
    {
        return array_values(array_filter($secrets, static fn(string $secret): bool => mb_strlen($secret) >= self::LEAST));
    }
}

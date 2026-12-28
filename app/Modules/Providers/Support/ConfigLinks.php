<?php

declare(strict_types=1);

namespace App\Modules\Providers\Support;

use App\Modules\Providers\DTO\ClientLink;

/**
 * A client's config links as a panel hands them over (ProviderInterface::configsOf()), made fit to give a customer: one
 * link per line of any `scheme://` but a web address (vless, vmess, trojan, ss, hysteria2, tuic, anytls, wireguard … —
 * the shop builds none itself), without the panel's own notes — comment lines, subscription addresses and the links
 * that install one in an app, and the pseudo-configs panels mix in to show a remark (Rebecca's host `x`, a loopback or
 * documentation address, port 0 or 1) — and without a file's line (ConfigFile), which only the shop writes, in UTF-8,
 * each at most MAX_LENGTH long, MOST of them.
 */
final class ConfigLinks
{
    /** The most configs kept for one client. */
    public const MOST = 30;

    /** The longest config kept: a panel's longest (xhttp's extra options) stays far below it. */
    public const MAX_LENGTH = 4000;

    /** The most lines of a subscription's body read: far more than a client has configs and notes. */
    private const LINES_MOST = 5000;

    private const LINK = '~^[a-z][a-z0-9+.\-]*://\S+\z~i';

    /** A web address, plain or percent-encoded, after an `import/` or `install-config/` of a link's path (installs()). */
    private const INSTALLS_BY_PATH = '~(?:://|/)(?:import|install-config)/https?(?:://|%3A%2F%2F)~i';

    /** Hosts no customer connects to: what panels write into a config that only carries a remark. */
    private const NO_HOSTS = ['x', 'localhost', '0.0.0.0', '::', '::1'];

    /**
     * The configs among `$lines`, in order: trimmed, a remark's spaces percent-encoded (remarked()), comment lines (`#…`),
     * bytes that are no UTF-8 text and anything that is no link left out, the pseudo-configs left out, the same link
     * once. What it gives, cleaned again, comes back as it is. A `conf://` line among them is left out too: a connector
     * whose panel hands out files makes their lines itself (ConfigFile::line()), so one that a panel lists is a file of
     * nobody knows what, which the shop's bot would send its customers.
     *
     * @param iterable<mixed> $lines
     * @return list<string>
     */
    public static function clean(iterable $lines): array
    {
        $configs = [];
        foreach ($lines as $line) {
            $link = is_string($line) ? trim($line) : '';
            if ($link === '' || str_starts_with($link, '#') || preg_match('//u', $link) !== 1) {
                continue;
            }
            $link = self::remarked($link);
            if (strlen($link) > self::MAX_LENGTH || preg_match(self::LINK, $link) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $link) === 1) {
                continue;
            }
            // A web address is a subscription (a panel's own, or an outside one), never a config; nor is a link that
            // installs one in an app.
            if (preg_match('~^https?://~i', $link) === 1 || ConfigFile::is($link) || self::installs($link) || self::isPseudo($link) || in_array($link, $configs, true)) {
                continue;
            }
            $configs[] = $link;
            if (count($configs) === self::MOST) {
                break;
            }
        }

        return $configs;
    }

    /**
     * The configs in a subscription's body: base64 of its lines (either alphabet, padded or not), or the lines themselves.
     *
     * @return list<string>
     */
    public static function fromBody(string $body): array
    {
        $text = trim($body);
        if ($text !== '' && !str_contains($text, '://')) {
            $decoded = Raw::base64((string) preg_replace('/\s+/', '', $text));
            if ($decoded !== null && str_contains($decoded, '://')) {
                $text = $decoded;
            }
        }

        return self::clean(preg_split('/\r\n|\r|\n/', $text, self::LINES_MOST) ?: []);
    }

    /**
     * What the config calls itself — its decoded `#name`, or a vmess config's `ps` — on one line (oneLine()); null for
     * none.
     */
    public static function name(string $link): ?string
    {
        $vmess = self::vmess($link);
        if ($vmess !== null) {
            $name = $vmess['ps'] ?? null;

            return is_string($name) ? self::oneLine($name) : null;
        }
        $hash = strpos($link, '#');

        return $hash === false ? null : self::oneLine(rawurldecode(substr($link, $hash + 1)));
    }

    /**
     * The configs that carry one of the client's `$credentials` (its ids and passwords, as ClientLink reads a config):
     * for a panel that may hand back stale configs, or ones of no client (an admin's notice configs).
     *
     * @param list<string> $links
     * @param list<string> $credentials
     * @return list<string>
     */
    public static function carrying(array $links, array $credentials): array
    {
        $credentials = array_values(array_filter($credentials, static fn(string $credential): bool => $credential !== ''));

        return array_values(array_filter($links, static fn(string $link): bool => $credentials !== [] && (ClientLink::find($link)?->hasCredential(...$credentials) ?? false)));
    }

    /**
     * A name fit for one line: its control characters (a line break, a NUL) and runs of space made one space, trimmed;
     * null when nothing is left, or it is no UTF-8 text.
     */
    private static function oneLine(string $name): ?string
    {
        if (preg_match('//u', $name) !== 1) {
            return null;
        }
        $name = trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', $name));

        return $name === '' ? null : $name;
    }

    /**
     * The link with the spaces of its remark (after `#`) written `%20`, as a link writes them: a panel may put a name
     * there as it was typed («Germany 1»). A space before the remark is no link's.
     */
    private static function remarked(string $link): string
    {
        $hash = strpos($link, '#');

        return $hash === false ? $link : substr($link, 0, $hash + 1) . str_replace(' ', '%20', substr($link, $hash + 1));
    }

    /**
     * Whether the link only installs a subscription in an app, which a panel may list beside its configs: a web address
     * as its `url` option (`clash://install-config?url=…`, `sing-box://import-remote-profile?url=…`), or in its path
     * right after `import/` or `install-config/` (`hiddify://import/https://…`, `streisand://import/https%3A%2F%2F…`) —
     * the part before its options and name.
     */
    private static function installs(string $link): bool
    {
        if (preg_match(self::INSTALLS_BY_PATH, (string) preg_replace('/[?#].*\z/s', '', $link)) === 1) {
            return true;
        }
        $query = (string) parse_url((string) preg_replace('/#.*\z/s', '', $link), PHP_URL_QUERY);
        foreach (explode('&', $query) as $option) {
            // Read by hand: parse_str() drops every option of a link with more than PHP's max_input_vars.
            [$name, $value] = explode('=', $option, 2) + ['', ''];
            if (strcasecmp(urldecode($name), 'url') === 0 && preg_match('~^\s*https?://~i', urldecode($value)) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Whether the config only carries a remark: a host no one connects to, or port 0 or 1. */
    private static function isPseudo(string $link): bool
    {
        $vmess = self::vmess($link);
        if ($vmess !== null) {
            $host = $vmess['add'] ?? null;
            $port = $vmess['port'] ?? null;

            return !is_string($host) || self::noHost($host) || (is_numeric($port) && (int) $port <= 1);
        }
        $parts = parse_url((string) preg_replace('/#.*\z/s', '', $link));
        if (!is_array($parts) || !isset($parts['host'])) {
            // Not a host address (a base64 Shadowsocks of the old form, a WireGuard key…): nothing to judge by.
            return false;
        }

        return self::noHost($parts['host']) || (isset($parts['port']) && $parts['port'] <= 1);
    }

    private static function noHost(string $host): bool
    {
        $host = strtolower(trim($host, '[] '));
        if ($host === '' || in_array($host, self::NO_HOSTS, true)) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            // Loopback, "this network" and TEST-NET-1 (192.0.2.0/24, where 3x-ui puts its info node).
            return str_starts_with($host, '127.') || str_starts_with($host, '0.') || str_starts_with($host, '192.0.2.');
        }

        return false;
    }

    /**
     * A vmess config's JSON (base64 after the scheme); null for any other config.
     *
     * @return array<string, mixed>|null
     */
    private static function vmess(string $link): ?array
    {
        if (stripos($link, 'vmess://') !== 0) {
            return null;
        }
        $body = (string) preg_replace('/[?#].*\z/s', '', substr($link, 8));
        $config = str_contains($body, '@') ? null : json_decode((string) Raw::base64($body), true);

        return is_array($config) ? $config : null;
    }
}

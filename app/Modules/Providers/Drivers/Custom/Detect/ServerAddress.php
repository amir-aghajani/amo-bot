<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Support\Text;

/**
 * «آدرس پنل» as an API description puts it: the recipe's paths are the description's, so the address they are joined to
 * is its server's — the first of its servers that is not a developer's own machine (LOCAL), absolute or relative to where
 * the description was found (or, for an uploaded file, to the given address's origin) — and suggested when it differs
 * from the one given. A server on another origin never moves the address there — not to another host, nor from https to
 * http, nor to another port —: the given origin keeps, with the server's path. A path the owner typed is kept unless the
 * server's goes on from it, or the description's paths under the server still run through it (keeps()): a panel behind a
 * proxy may live under a path its description never names. No address given: an absolute server that is not local is
 * suggested as it is. No server at all: the given address stays, unless every path of the description already starts
 * with its path (then its origin, or the paths would carry it twice).
 */
final class ServerAddress
{
    /** The longest address kept (servers.base_url). */
    private const MOST = 255;

    /** A path an address may have: plain segments, without `@`, a backslash, a space or anything a URL would read otherwise. */
    private const PATH = '#^(/[A-Za-z0-9._~!$&\'()*+,;=:%-]*)*\z#';

    /** Hosts a description written on a developer's machine names: never a panel's address. */
    private const LOCAL = '/^(localhost|127\.\d+\.\d+\.\d+|0\.0\.0\.0|\[::1?\])\z/i';

    /**
     * The address to suggest (null when the given one already fits, or none can be told) and why, in the owner's words.
     *
     * @param string|null $given The form's address; null when none was given
     * @param list<string> $servers The description's server URLs, as written
     * @param list<string> $paths The description's operation paths
     * @param string|null $foundAt Where the description was read from; null for an uploaded file
     * @return array{suggested: string|null, note: string}
     */
    public static function suggest(?string $given, array $servers, array $paths, ?string $foundAt): array
    {
        $given = $given !== null && trim($given) !== '' ? rtrim(trim($given), '/') : null;
        $server = self::first($servers);
        if ($server === null) {
            return self::serverless($given, $paths);
        }
        if (str_contains($server, '\\')) {
            return self::none(sprintf('آدرس سرور در توضیح %s (%s) آدرسی نیست که پنل بگیرد؛ «آدرس پنل» را خودتان بدهید.', self::latin('API'), self::latin($server)));
        }
        if (str_contains($server, '{')) {
            return self::none(sprintf('آدرس سرور در توضیح %s متغیر دارد (%s)؛ «آدرس پنل» را خودتان بدهید: آدرسی که مسیرهای توضیح به آن اضافه می‌شوند.', self::latin('API'), self::latin($server)));
        }
        $base = $foundAt ?? ($given !== null ? DescriptionFinder::origin($given) . '/' : null);
        $resolved = self::resolve($server, $base);
        if ($resolved === null) {
            return self::none(sprintf('توضیح %s مسیر سرور را %s گفته است؛ «آدرس پنل» باید به همین مسیر ختم شود.', self::latin('API'), self::latin($server)));
        }
        $note = sprintf('مسیرهای توضیح %s به آدرس سرور آن اضافه می‌شوند؛ «آدرس پنل» باید همین آدرس باشد.', self::latin('API'));
        if ($given !== null && DescriptionFinder::origin($resolved) !== DescriptionFinder::origin($given)) {
            $path = rtrim((string) parse_url($resolved, PHP_URL_PATH), '/');
            $note = sprintf(
                'توضیح %s سرور را جای دیگری گفته است (%s)؛ پروتکل، هاست و پورت «آدرس پنل» همان ماند که داده‌اید و فقط مسیر سرور (%s) به آن اضافه شد.',
                self::latin('API'),
                self::latin($resolved),
                self::latin($path === '' ? '/' : $path),
            );
            $resolved = DescriptionFinder::origin($given) . $path;
        } elseif ($given === null && self::local($resolved)) {
            return self::none(sprintf('توضیح %s آدرس محلی سازنده‌اش را گفته است (%s)؛ «آدرس پنل» را خودتان بدهید و مسیر %s را نگه دارید.', self::latin('API'), self::latin($resolved), self::latin((string) parse_url($resolved, PHP_URL_PATH) ?: '/')));
        }
        if (strlen($resolved) > self::MOST || preg_match('#^https?://[^/?\#@\s]+\z#i', DescriptionFinder::origin($resolved)) !== 1 || preg_match(self::PATH, (string) parse_url($resolved, PHP_URL_PATH)) !== 1) {
            return self::none(sprintf('آدرس سرور در توضیح %s (%s) آدرسی نیست که پنل بگیرد؛ «آدرس پنل» را خودتان بدهید.', self::latin('API'), self::latin($server)));
        }
        if ($given !== null && self::same($resolved, $given)) {
            return self::none(sprintf('«آدرس پنل» همان آدرس سرور در توضیح %s است.', self::latin('API')));
        }
        if ($given !== null && !self::keeps($given, $resolved, $paths)) {
            return self::none(sprintf(
                'توضیح %s آدرس سرور را %s گفته است، اما «آدرس پنل» داده شده مسیر خودش (%s) را دارد و ماند — شاید پنل پشت پراکسی‌ای با همین مسیر است؛ اگر درخواست‌ها با آن جواب ندادند، %s را بگذارید.',
                self::latin('API'),
                self::latin($server),
                self::latin((string) parse_url($given, PHP_URL_PATH)),
                self::latin($resolved),
            ));
        }

        return ['suggested' => $resolved, 'note' => $note];
    }

    /**
     * The server the paths are joined to: the first not on a developer's own machine (a path counts as not), else the
     * first; null for none.
     *
     * @param list<string> $servers
     */
    private static function first(array $servers): ?string
    {
        $servers = array_values(array_filter(array_map(trim(...), $servers), static fn(string $server): bool => $server !== ''));
        foreach ($servers as $server) {
            if (!self::local(str_starts_with($server, '//') ? "https:{$server}" : $server)) {
                return $server;
            }
        }

        return $servers[0] ?? null;
    }

    /** Whether `$url` is on a developer's own machine (LOCAL); a path is not. */
    private static function local(string $url): bool
    {
        return preg_match(self::LOCAL, (string) parse_url($url, PHP_URL_HOST)) === 1;
    }

    /**
     * Whether `$suggested` may take the place of the address the owner gave, which has a path of its own (none: always):
     * when its path goes on from the given one, or every path of the description under it still runs through the given
     * one — a path typed is never taken away on the server's word alone.
     *
     * @param list<string> $paths
     */
    private static function keeps(string $given, string $suggested, array $paths): bool
    {
        $typed = rtrim((string) parse_url($given, PHP_URL_PATH), '/');
        $path = rtrim((string) parse_url($suggested, PHP_URL_PATH), '/');
        if ($typed === '' || str_starts_with($path . '/', $typed . '/')) {
            return true;
        }

        return $paths !== [] && array_filter($paths, static fn(string $operation): bool => !str_starts_with($path . $operation . '/', $typed . '/')) === [];
    }

    /**
     * A description without a server: the address given stays — unless every path already starts with its path, which
     * the recipe's paths then carry themselves.
     *
     * @param list<string> $paths
     * @return array{suggested: string|null, note: string}
     */
    private static function serverless(?string $given, array $paths): array
    {
        if ($given === null) {
            return self::none(sprintf('توضیح %s آدرس سرور ندارد؛ «آدرس پنل» را خودتان بدهید: آدرسی که مسیرهای توضیح به آن اضافه می‌شوند.', self::latin('API')));
        }
        $prefix = rtrim((string) parse_url($given, PHP_URL_PATH), '/');
        $carried = $prefix !== '' && $paths !== [] && array_filter($paths, static fn(string $path): bool => $path !== $prefix && !str_starts_with($path, $prefix . '/')) === [];
        if ($carried) {
            return [
                'suggested' => DescriptionFinder::origin($given),
                'note' => sprintf('مسیرهای توضیح %s خودشان با %s شروع می‌شوند؛ «آدرس پنل» باید بدون آن باشد.', self::latin('API'), self::latin($prefix)),
            ];
        }

        return self::none(sprintf('توضیح %s آدرس سرور ندارد؛ مسیرهایش به همان «آدرس پنل» داده شده اضافه می‌شوند.', self::latin('API')));
    }

    /**
     * `$server` made absolute against `$base` (a URL whose folder a relative path is in; a host without a scheme takes
     * its scheme); null when it is a path and there is no base.
     */
    private static function resolve(string $server, ?string $base): ?string
    {
        $server = (string) preg_replace('/[?#].*\z/s', '', $server);
        if (preg_match('#^https?://#i', $server) === 1) {
            return self::tidy($server);
        }
        // A host without a scheme (Swagger 2.0's `host` without `schemes`): the base's scheme, else https.
        if (str_starts_with($server, '//')) {
            return self::tidy(($base !== null ? parse_url($base, PHP_URL_SCHEME) : 'https') . ':' . $server);
        }
        if ($base === null || preg_match('#^[a-z][a-z0-9+.-]*:#i', $server) === 1) {
            return null;
        }
        $path = str_starts_with($server, '/') ? $server : DescriptionFinder::folder((string) parse_url($base, PHP_URL_PATH)) . '/' . $server;

        return self::tidy(DescriptionFinder::origin($base) . self::dotless($path));
    }

    /** A URL without its trailing slash, its scheme and host lowercase, any login left out. */
    private static function tidy(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        return rtrim(DescriptionFinder::origin($url) . self::dotless($parts['path'] ?? ''), '/');
    }

    /** A path with its `.` and `..` segments taken away. */
    private static function dotless(string $path): string
    {
        $kept = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($kept);
            } elseif ($segment !== '.') {
                $kept[] = $segment;
            }
        }

        return implode('/', $kept);
    }

    /** Whether two addresses are the same panel address: scheme, host and default port alike, the same path. */
    private static function same(string $a, string $b): bool
    {
        $canonical = static fn(string $url): string => DescriptionFinder::origin($url) . rtrim((string) parse_url($url, PHP_URL_PATH), '/');

        return $canonical($a) === $canonical($b);
    }

    /** @return array{suggested: null, note: string} */
    private static function none(string $note): array
    {
        return ['suggested' => null, 'note' => $note];
    }

    private static function latin(string $text): string
    {
        return Text::isolated(mb_substr($text, 0, 200));
    }
}

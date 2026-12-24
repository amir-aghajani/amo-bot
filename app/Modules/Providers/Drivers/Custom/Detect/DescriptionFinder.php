<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Custom\Detect;

use App\Core\Http\AnswerCap;
use App\Modules\Providers\Drivers\Custom\CustomClient;
use App\Modules\Providers\Drivers\Custom\Recipe\Problems;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\ResponseTooLargeException;
use App\Modules\Providers\Services\ProviderErrorPresenter;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelHttp;
use App\Support\Persian;

/**
 * A panel's API description looked for at its address: a GET of each place a web framework serves one (PATHS), under the
 * address's own path first and then its origin — the first answer ApiDescription reads wins. Every request goes as a
 * panel's do (PanelHttp: the server's TLS rule and SOCKS5 proxy, the shop's outgoing client) and carries no credential:
 * the token, the password and any cookie stay home. A redirect is followed on the same origin alone (or from http to
 * https on the same host), HOPS at most; an answer is read as it came — never inflated — and never past
 * ApiDescription::MOST_BYTES; each request has REQUEST_SECONDS at most and all of them SECONDS together, on the app's
 * clock. A host that does not answer the first place asked ends the search at once; once one place answered, a place
 * that does not is counted and the next asked.
 */
final class DescriptionFinder
{
    /**
     * Where frameworks serve their description, most likely first: FastAPI and apiflask, Laravel's Scramble, L5-Swagger
     * (its docs route answers the JSON itself) and Scribe, NestJS (`SwaggerModule.setup('api' | 'docs')` adds `-json`),
     * the plain files Flask-RESTX, drf-yasg and Express setups serve, Go's swag, Spring's springdoc, ASP.NET's
     * Swashbuckle and its own, and Fastify's.
     */
    public const PATHS = [
        '/openapi.json',
        '/docs/api.json',
        '/docs',
        '/docs.openapi',
        '/api-json',
        '/docs-json',
        '/swagger.json',
        '/openapi.yaml',
        '/swagger/doc.json',
        '/v3/api-docs',
        '/swagger/v1/swagger.json',
        '/openapi/v1.json',
        '/documentation/json',
    ];

    /** The longest the search takes, every request together. */
    public const SECONDS = 25;

    /** The longest one request takes (less when the search has less left, or the server's own timeout is shorter). */
    private const REQUEST_SECONDS = 8;

    /** The longest a connection takes to open. */
    private const CONNECT_SECONDS = 5;

    /** The most redirects one place is followed through. */
    private const HOPS = 3;

    private const ACCEPT = 'application/json, application/yaml;q=0.9, text/yaml;q=0.9, */*;q=0.5';

    public function __construct(private readonly PanelHttp $http) {}

    /**
     * The description found at `$connection`'s address, and the URL it was read from.
     *
     * @return array{description: ApiDescription, url: string}
     * @throws DescriptionMissing when none was found (how many places were tried, and why some were not read), or the
     *                            panel did not answer the first place asked
     */
    public function find(PanelConnection $connection): array
    {
        $deadline = CustomClient::clock() + self::SECONDS;
        $tried = $answered = $guarded = $large = $silent = 0;
        $late = false;
        foreach (self::places($connection->baseUrl) as $url) {
            if ($deadline - CustomClient::clock() < 1) {
                $late = true;

                break;
            }
            $tried++;
            try {
                $answer = $this->fetch($connection, $url, $deadline);
            } catch (ResponseTooLargeException) {
                $answered++;
                $large++;

                continue;
            } catch (ConnectionException $e) {
                if ($answered === 0) {
                    throw new DescriptionMissing(self::unreachable($e));
                }
                $silent++;

                continue;
            }
            $answered++;
            if ($answer === null) {
                continue;
            }
            if (in_array($answer['status'], [401, 403], true)) {
                $guarded++;

                continue;
            }
            if ($answer['status'] < 200 || $answer['status'] >= 300 || str_starts_with(ltrim($answer['body']), '<')) {
                continue;
            }
            try {
                return ['description' => ApiDescription::read($answer['body']), 'url' => $answer['url']];
            } catch (DescriptionRefused) {
                continue;
            } catch (\Throwable $e) {
                // A reader's bug is no reason to stop looking: noted, and the next place asked.
                $this->http->logger->error('An API description found at a custom panel could not be read: {error}', ['error' => $e->getMessage(), 'exception' => $e]);

                continue;
            }
        }

        throw new DescriptionMissing(self::missing($tried, $guarded, $large, $silent, $late));
    }

    /**
     * The places looked at, in order: each of PATHS under the address's own path (when it has one), then under its origin.
     *
     * @return list<string>
     */
    public static function places(string $address): array
    {
        $origin = self::origin($address);
        $path = rtrim((string) parse_url($address, PHP_URL_PATH), '/');
        $places = [];
        foreach ($path !== '' ? [$path, ''] : [''] as $base) {
            foreach (self::PATHS as $place) {
                $places[] = $origin . $base . $place;
            }
        }

        return array_values(array_unique($places));
    }

    /**
     * `$url`'s answer — its status and body, and the URL it came from once a redirect was followed —; null for a redirect
     * the search does not follow, past HOPS, or once the search's time is up.
     *
     * @return array{status: int, body: string, url: string}|null
     * @throws ConnectionException when nothing answered
     * @throws ResponseTooLargeException past ApiDescription::MOST_BYTES
     */
    private function fetch(PanelConnection $connection, string $url, float $deadline): ?array
    {
        for ($hop = 0; $hop <= self::HOPS; $hop++) {
            $left = $deadline - CustomClient::clock();
            if ($left < 1) {
                return null;
            }
            $stopped = false;
            $options = [
                // As it came: a compressed answer is never inflated past the cap.
                'headers' => ['Accept' => self::ACCEPT, 'Accept-Encoding' => 'identity'],
                'decode_content' => false,
                'timeout' => (float) min(self::REQUEST_SECONDS, $connection->timeout, $left),
                'connect_timeout' => (float) min(self::CONNECT_SECONDS, $left),
            ] + AnswerCap::options(ApiDescription::MOST_BYTES, $stopped);
            $at = new PanelConnection(self::origin($url), $connection->verifyTls, $connection->timeout, proxy: $connection->proxy, secrets: $connection->secrets);
            try {
                $response = $this->http->send($at, 'GET', self::pathOf($url), $options);
            } catch (ConnectionException $e) {
                throw $stopped ? new ResponseTooLargeException(ApiDescription::MOST_BYTES) : $e;
            }
            if (AnswerCap::past($response, ApiDescription::MOST_BYTES)) {
                throw new ResponseTooLargeException(ApiDescription::MOST_BYTES);
            }
            if (!PanelHttp::isRedirect($response)) {
                return ['status' => $response->getStatusCode(), 'body' => (string) $response->getBody(), 'url' => $url];
            }
            $next = self::resolve($url, $response->getHeaderLine('Location'));
            if ($next === null || !self::followed($url, $next)) {
                return null;
            }
            $url = $next;
        }

        return null;
    }

    /**
     * Whether a redirect from `$from` to `$to` is followed: the same origin, or the upgrade from http to https on the same
     * host — from http's default port to https's, never from another port.
     */
    private static function followed(string $from, string $to): bool
    {
        $host = (string) parse_url($from, PHP_URL_HOST);

        return self::origin($from) === self::origin($to)
            || (self::origin($from) === "http://{$host}" && strcasecmp(self::origin($to), "https://{$host}") === 0);
    }

    /** Why the search ended at its first place, in the owner's words: the panel did not answer it. */
    private static function unreachable(ConnectionException $e): string
    {
        $why = $e->failure === ConnectionFailure::Timeout
            ? 'پنل به اولین درخواست به‌موقع جواب نداد؛ آدرس پنل و دسترسی سرور فروشگاه به آن را بررسی کنید'
            : rtrim(ProviderErrorPresenter::explain($e)['message'], '.');

        return sprintf('%s؛ یا فایل توضیح %s پنل را بارگذاری کنید.', $why, Problems::latin('API'));
    }

    /**
     * Why nothing was found, in the owner's words: how many places were tried, those that asked a sign-in, were too
     * large or did not answer, a search out of time.
     */
    private static function missing(int $tried, int $guarded, int $large, int $silent, bool $late): string
    {
        $why = sprintf('در %s جای معمول آدرس پنل توضیح %s پیدا نشد', Persian::digits($tried), Problems::latin('API'));
        if ($guarded > 0) {
            $why .= sprintf('؛ %s جا ورود به پنل می‌خواست', Persian::digits($guarded));
        }
        if ($large > 0) {
            $why .= sprintf('؛ جواب %s جا از %s مگابایت بزرگ‌تر بود', Persian::digits($large), Persian::digits(intdiv(ApiDescription::MOST_BYTES, 1_048_576)));
        }
        if ($silent > 0) {
            $why .= sprintf('؛ %s جا به‌موقع جواب نداد', Persian::digits($silent));
        }
        if ($late) {
            $why .= sprintf('؛ وقت جستجو (%s ثانیه) تمام شد', Persian::digits(self::SECONDS));
        }

        return $why . sprintf('. فایل توضیح %s پنل (%s یا %s) را بارگذاری کنید.', Problems::latin('API'), Problems::latin('OpenAPI'), Problems::latin('Swagger'));
    }

    /**
     * Where `$location` (a redirect's Location) points from `$from`, as a URL without any login in it; null for none, or
     * one that is no http(s) URL.
     */
    private static function resolve(string $from, string $location): ?string
    {
        $location = trim($location);
        $next = match (true) {
            $location === '' || preg_match('/[\s\\\\]/', $location) === 1 => null,
            preg_match('#^https?://#i', $location) === 1 => $location,
            str_starts_with($location, '//') => parse_url($from, PHP_URL_SCHEME) . ':' . $location,
            str_starts_with($location, '/') => self::origin($from) . $location,
            preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1 => null,
            default => self::origin($from) . self::folder((string) parse_url($from, PHP_URL_PATH)) . '/' . $location,
        };
        $parts = $next === null ? false : parse_url($next);
        if (!is_array($parts) || !isset($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            return null;
        }

        return self::origin((string) $next) . self::pathOf((string) $next);
    }

    /** The folder a path is in, without its trailing slash ('' for the root): what a relative reference is joined to. */
    public static function folder(string $path): string
    {
        $cut = strrpos($path, '/');

        return $cut === false ? '' : substr($path, 0, $cut);
    }

    /**
     * A URL's scheme, host and port, lowercase and without a default port (80 for http, 443 for https): what PanelHttp
     * joins a path to, and what two addresses are compared by — no login in it. (PanelConnection::origin() is the
     * panel's own, written as the owner typed it: what a customer's link starts with.)
     */
    public static function origin(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower(is_array($parts) ? $parts['scheme'] ?? 'https' : 'https');
        $port = is_array($parts) ? $parts['port'] ?? null : null;
        $port = $port === null || ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443) ? '' : ":{$port}";

        return $scheme . '://' . strtolower(is_array($parts) ? $parts['host'] ?? '' : '') . $port;
    }

    /** A URL's path and query, as PanelHttp sends it under the origin. */
    private static function pathOf(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);

        return ($path === '' ? '/' : $path) . (is_string($query) && $query !== '' ? '?' . $query : '');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\NxPanel;

use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP transport for NX-Panel's API under /api/v1 — the frozen contract — at the panel's address (its secret path
 * included): JSON in, JSON out, an API token made in the panel as the bearer on every call. A token acts as the admin it
 * is bound to (a reseller's sees only its own users), within its role and scopes, and is answered 120 calls a minute
 * unless it was made with more.
 *
 * Failures are typed: ConnectionException (nothing answered), AuthenticationException (a token refused: 401; one without
 * a scope a call needs: a 403 that names a scope), NotFoundException (a 404 of a user's own route, /users/{id} or its
 * /links — a reseller's token gets it for another's user too), UnexpectedResponseException (a redirect, a page, a 404
 * of any other route: a wrong address, a missing secret path, a panel before 0.1) and NxPanelApiException (the panel
 * said no, in its `error`; a name taken is a 409 whichever version said it, a token past its calls per minute is a
 * 429). The token travels in a header only and reaches no message; nor do the values a call names as secrets (a
 * lookup's `q`, the credentials a rotation sends), masked in whatever of an answer a failure quotes.
 */
final class NxPanelClient
{
    /** The scopes the shop's calls need (NxPanelProvider): users read, made and changed, templates read. */
    public const SCOPES = ['users:read', 'users:write', 'templates:read'];

    /** Where the panel serves its API's frozen contract, under its address. */
    private const API = '/api/v1';

    /** A user's own routes — the user, its config links —, whose 404 is no such user; any other route's is not the API. */
    private const USER_ROUTE = '#^/users/\d+(?:/links)?$#';

    /** How NX-Panel words a refusal for a scope a token lacks. */
    private const SCOPE = '/\bscope/i';

    private const HINT_TOKEN = "توکن \u{2068}API\u{2069} اشتباه است، حذف شده یا تاریخش گذشته (هر توکن می‌تواند مدت اعتبار داشته باشد)؛ در «\u{2068}Access ← API tokens\u{2069}» پنل توکن تازه‌ای بسازید.";
    private const HINT_ADDRESS = "آدرس پنل همان آدرسی است که پنل با آن باز می‌شود، با مسیر مخفی پنل و بدون مسیر صفحه‌ها (مثل \u{2068}https://panel.example.com:28431/secret-path\u{2069})، و نسخه پنل باید 0.1.0 یا بالاتر باشد.";
    private const HINT_REDIRECT = "معمولا \u{2068}https\u{2069} به‌جای \u{2068}http\u{2069}، یا آدرس دیگری برای پنل.";
    private const HINT_NOT_API = 'احتمالا آدرس پنل اشتباه است، مثلا بدون مسیر مخفی پنل، آدرس یکی از صفحه‌های پنل، صفحه اشتراک یا سایتی دیگر.';

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
    ) {}

    /**
     * @param array<string, scalar> $query `q` is masked in any failure's words
     * @return array<string, mixed>
     * @throws ProviderException
     */
    public function get(string $path, array $query = []): array
    {
        $secrets = isset($query['q']) ? [(string) $query['q']] : [];

        return $this->request('GET', $path, $query === [] ? [] : ['query' => $query], $secrets);
    }

    /**
     * @param array<string, mixed> $json
     * @param array<string, string> $headers
     * @return array<string, mixed>
     * @throws ProviderException
     */
    public function post(string $path, array $json, array $headers = []): array
    {
        return $this->request('POST', $path, ['json' => $json, 'headers' => $headers]);
    }

    /**
     * @param array<string, mixed> $json
     * @param list<string> $secrets What `$json` carries that no failure may quote (new credentials)
     * @return array<string, mixed>
     * @throws ProviderException
     */
    public function patch(string $path, array $json, array $secrets = []): array
    {
        return $this->request('PATCH', $path, ['json' => $json], $secrets);
    }

    /** @throws ProviderException */
    public function delete(string $path): void
    {
        $this->request('DELETE', $path, []);
    }

    /**
     * What to do about a token without `$missing` scopes, in NX-Panel's own terms: a token's scopes are chosen as it is
     * made, so another is made.
     *
     * @param list<string> $missing
     */
    public static function scopeHint(array $missing): string
    {
        $named = $missing === [] ? '' : ' ' . implode('، ', $missing);

        return "توکن \u{2068}API\u{2069} دسترسی{$named} را ندارد؛ در «\u{2068}Access ← API tokens\u{2069}» پنل توکن تازه‌ای با دسترسی‌های \u{2068}users:read\u{2069}، \u{2068}users:write\u{2069} و \u{2068}templates:read\u{2069} بسازید (یا بدون محدودیت دسترسی).";
    }

    /**
     * @param array<string, mixed> $options Guzzle request options
     * @param list<string> $secrets
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function request(string $method, string $path, array $options, array $secrets = []): array
    {
        if (!$this->credentials->usesToken()) {
            throw AuthenticationException::missingCredentials();
        }

        $response = $this->http->send($this->connection, $method, self::API . $path, PanelHttp::withHeaders($options, [
            'Authorization' => 'Bearer ' . (string) $this->credentials->token,
            'Accept' => 'application/json',
        ]));

        return $this->decode($method, $path, $response, array_values(array_filter($secrets, static fn(string $secret): bool => $secret !== '')));
    }

    /**
     * The answer's JSON body, or the typed failure it stands for. `$method` and `$path` name the call in the log (its
     * query left out); `$secrets` are masked in whatever of the answer a failure quotes — a page's start or a redirect's
     * address may repeat the query, the panel's words a value it refused. A success that is no object is an empty one;
     * one that is no JSON at all, to a write, a failure after the write (ProviderException::afterWrite()).
     *
     * @param list<string> $secrets
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function decode(string $method, string $path, ResponseInterface $response, array $secrets): array
    {
        $status = $response->getStatusCode();
        $hide = static fn(string $text): string => $secrets === [] ? $text : str_replace([...$secrets, ...array_map(rawurlencode(...), $secrets)], '…', $text);
        if (PanelHttp::isRedirect($response)) {
            throw new UnexpectedResponseException($status, location: $hide($response->getHeaderLine('Location')), hint: self::HINT_REDIRECT);
        }

        // Every answer of the API is JSON, its refusals included; anything else came from something else.
        $raw = trim((string) $response->getBody());
        if ($raw === '' && $status < 300) {
            return [];
        }
        // The token's calls a minute run out, said in no JSON (a limiter in front of the panel): still that.
        if ($status === 429 && ($raw === '' || !json_validate($raw))) {
            throw NxPanelApiException::rateLimited($method, $path, '');
        }
        if ($raw === '' || !json_validate($raw)) {
            $page = PanelHttp::notTheApi($response, self::HINT_ADDRESS, self::HINT_NOT_API);

            // JSON cut short is the panel's own answer — a user's, credentials and all —: none of it is quoted.
            $json = str_starts_with($raw, '{') || str_starts_with($raw, '[');
            $failure = new UnexpectedResponseException($status, $json ? '' : $hide($page->excerpt), hint: $page->hint);

            // A write answered with a success that cannot be read (most likely the panel's answer cut short) may be done.
            throw $method !== 'GET' && $status < 300 ? $failure->afterWrite() : $failure;
        }
        $body = json_decode($raw, true);
        if ($status < 300) {
            return is_array($body) ? $body : [];
        }

        $body = is_array($body) ? $body : [];
        $said = $hide(self::said($body));

        throw match (true) {
            $status === 401 => new AuthenticationException("The panel refused the API token (HTTP 401): {$said}", AuthenticationFailure::Token, $said, self::HINT_TOKEN, httpStatus: 401),
            $status === 403 && preg_match(self::SCOPE, $said) === 1 => AuthenticationException::insufficientScope($said, self::scopeHint([])),
            $status === 404 && preg_match(self::USER_ROUTE, $path) === 1 => new NotFoundException("NX-Panel {$method} {$path}: {$said}"),
            // Another route the panel does not answer: a wrong address, or a panel without the API's v1 contract.
            $status === 404 => new UnexpectedResponseException(404, hint: self::HINT_ADDRESS),
            $status === 409 && Raw::bool($body, 'inProgress') => NxPanelApiException::inProgress($method, $path, $said),
            $status === 429 => NxPanelApiException::rateLimited($method, $path, $said),
            default => NxPanelApiException::refused($method, $path, $status, $said),
        };
    }

    /**
     * The panel's `error` as one line.
     *
     * @param array<mixed> $body
     */
    private static function said(array $body): string
    {
        $error = $body['error'] ?? $body['message'] ?? null;

        return match (true) {
            is_array($error) => implode('; ', Raw::stringsOf($error)),
            is_scalar($error) => (string) $error,
            default => '',
        };
    }
}

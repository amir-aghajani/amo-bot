<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\ThreeXui;

use App\Core\Security\Totp;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\AnswerHints;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;
use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP transport for the 3x-ui v3 panel API (its own description: tests/Fixtures/3x-ui-openapi.json).
 *
 * Every /panel/api endpoint answers the envelope {"success": bool, "msg": string, "obj": mixed}; this class signs in and
 * unwraps `obj`. It signs in with a Bearer API token, or with a session cookie from POST /login. The login sits behind
 * the panel's CSRF guard: GET /csrf-token opens the anonymous session and hands out the token every unsafe request
 * replays. An expired session is signed in again once. Every request is marked XHR, because only then does 3x-ui answer
 * refused credentials with a 401 (otherwise a bare 404, indistinguishable from a wrong base path).
 *
 * Failures are typed so the owner can be told what to fix: ConnectionException (nothing answered),
 * AuthenticationException (token or login refused), UnexpectedResponseException (a 404, a redirect or a web page
 * instead of the API — usually a wrong web base path) and ThreeXuiApiException (the panel said no, and why). A remedy in
 * 3x-ui's own terms rides as the exception's `hint`.
 */
final class ThreeXuiClient
{
    /** What to do about a refused token, in 3x-ui's own terms — appended to the generic explanation. */
    private const HINT_TOKEN = 'توکن را از مسیر Settings → Security → API Token دوباره کپی کنید یا اگر منقضی یا غیرفعال شده، توکن جدیدی بسازید.';
    private const HINT_SCOPE = 'توکنی با دسترسی Admin بسازید؛ توکن‌های Monitor و Node فقط وضعیت را می‌خوانند.';
    private const HINT_TWO_FACTOR = 'به جای رمز می‌توانید از توکن API استفاده کنید.';
    /** A 404 from a 3x-ui host is almost always the web base path missing from the URL, or a panel before v3. */
    private const HINT_BASE_PATH = 'آدرس باید شامل مسیر پایه وب باشد (مثل https://host:2053/AbCdEf) و پنل باید نسخه 3 یا بالاتر باشد.';
    private const HINT_REDIRECT = 'معمولا https به جای http، یا آدرس با مسیر پایه وب.';
    private const HINT_NOT_API = 'احتمالا آدرس پایه اشتباه است یا نسخه پنل قدیمی است.';

    private readonly CookieJar $cookies;
    private bool $sessionReady = false;
    private ?string $csrfToken = null;

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
        /** Base32 TOTP secret, for a cookie login on a panel with two-factor authentication on. */
        private readonly ?string $totpSecret = null,
    ) {
        $this->cookies = new CookieJar();
    }

    /**
     * The `obj` of an envelope endpoint, read with GET. `$carried`: a customer's secret in the path, which no failure names.
     *
     * @throws ProviderException
     */
    public function get(string $path, #[\SensitiveParameter] ?string $carried = null): mixed
    {
        return self::content($this->request('GET', $path, $carried === null ? [] : [PanelHttp::CARRIES => [$carried]]));
    }

    /**
     * The `obj` of one of the few reads 3x-ui takes as a POST (its settings, who is online).
     *
     * @throws ProviderException
     */
    public function getByPost(string $path): mixed
    {
        return self::content($this->request('POST', $path, []));
    }

    /**
     * The `obj` of a write, POSTed a JSON body (none when null); null when the panel says no more than that it was done.
     *
     * @param array<string, mixed>|list<mixed>|null $json
     * @throws ProviderException
     */
    public function post(string $path, ?array $json = null): mixed
    {
        return $this->request('POST', $path, $json === null ? [] : ['json' => $json])['obj'] ?? null;
    }

    /**
     * What a read's envelope carries. The panel always writes its `obj`, null for nothing: a success without one is
     * something else's.
     *
     * @param array<string, mixed> $body
     * @throws UnexpectedResponseException
     */
    private static function content(array $body): mixed
    {
        return array_key_exists('obj', $body) ? $body['obj'] : throw new UnexpectedResponseException(200, 'an answer without its content', hint: self::HINT_NOT_API);
    }

    /**
     * Send an authenticated request: the envelope of its success.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function request(string $method, string $path, array $options): array
    {
        $response = $this->authenticated($method, $path, $options);
        $body = self::decode($response, write: $method !== 'GET');

        if (!Raw::bool($body, 'success')) {
            $said = Raw::string($body, 'msg');

            throw new ThreeXuiApiException($method, $path, $response->getStatusCode(), $said, write: $method !== 'GET' && $said === '');
        }

        return $body;
    }

    /**
     * Send with the token, or with the session — signing in first when there is none, and once more when it expired.
     *
     * @param array<string, mixed> $options
     * @throws ProviderException
     */
    private function authenticated(string $method, string $path, array $options): ResponseInterface
    {
        if ($this->credentials->usesToken()) {
            return $this->guard($this->send($method, $path, PanelHttp::withHeaders($options, ['Authorization' => 'Bearer ' . $this->credentials->token])));
        }

        // A login that fails sent nothing of the call it was for, a write say.
        if (!$this->sessionReady) {
            ProviderException::readBefore($this->login(...));
        }
        $response = $this->send($method, $path, $this->sessionOptions($method, $options));

        if ($this->sessionExpired($method, $response)) {
            $this->http->logger->info('The 3x-ui session at {host} expired; signing in again', ['host' => parse_url($this->connection->baseUrl, PHP_URL_HOST)]);
            ProviderException::readBefore($this->login(...));
            $response = $this->send($method, $path, $this->sessionOptions($method, $options));

            if ($this->sessionExpired($method, $response)) {
                throw $response->getStatusCode() === 403 ? AuthenticationException::csrfRejected() : AuthenticationException::sessionRejected($response->getStatusCode());
            }
        }

        return $this->guard($response);
    }

    /**
     * Establish the session cookie: the anonymous session's CSRF token first (it survives the login, so it is fetched
     * once), then the login with it — and the one-time code when a TOTP secret is set.
     *
     * @throws ProviderException
     */
    private function login(): void
    {
        if (!$this->credentials->canLogin()) {
            throw AuthenticationException::missingCredentials();
        }

        $payload = ['username' => $this->credentials->username, 'password' => $this->credentials->password];
        if (($this->totpSecret ?? '') !== '') {
            $payload['twoFactorCode'] = Totp::code((string) $this->totpSecret);
        }

        $this->cookies->clear();
        $this->sessionReady = false;
        $this->csrfToken = $this->fetchCsrfToken();

        $response = $this->send('POST', '/login', $this->sessionOptions('POST', ['json' => $payload]));
        if ($response->getStatusCode() === 403) {
            throw AuthenticationException::csrfRejected();
        }

        $body = self::decode($response);
        if (!Raw::bool($body, 'success')) {
            $twoFactor = !isset($payload['twoFactorCode']) && $this->twoFactorEnabled();

            throw AuthenticationException::loginFailed(Raw::string($body, 'msg'), $twoFactor, $twoFactor ? self::HINT_TWO_FACTOR : '');
        }

        $this->sessionReady = true;
    }

    /**
     * Whether the panel asks for a one-time code at login — only to word a refused login, so a panel that cannot say
     * (an older build without the endpoint) counts as no.
     */
    private function twoFactorEnabled(): bool
    {
        try {
            return Raw::bool(self::decode($this->send('POST', '/getTwoFactorEnable', $this->sessionOptions('POST'))), 'obj');
        } catch (ProviderException) {
            return false;
        }
    }

    /**
     * The anonymous session's CSRF token, which the login and every later unsafe request replay; '' from a panel without
     * the guard (no such route: 404).
     *
     * @throws ProviderException
     */
    private function fetchCsrfToken(): string
    {
        $response = $this->send('GET', '/csrf-token', ['cookies' => $this->cookies]);
        if ($response->getStatusCode() === 404) {
            return '';
        }

        return Raw::string(self::decode($response), 'obj');
    }

    /**
     * A 401, or (on builds that ignore the XHR marker) a redirect to the panel's own login page — or, for an unsafe
     * request, the CSRF guard's 403: it stands before the session check, and a session that is gone holds no token to
     * match. Either way the panel did nothing.
     */
    private function sessionExpired(string $method, ResponseInterface $response): bool
    {
        $status = $response->getStatusCode();
        if ($status === 401 || ($status === 403 && $method !== 'GET')) {
            return true;
        }
        if (!PanelHttp::isRedirect($response)) {
            return false;
        }

        $location = rtrim($response->getHeaderLine('Location'), '/');
        $base = $this->connection->baseUrl;

        return $location === $base || $location === rtrim((string) parse_url($base, PHP_URL_PATH), '/');
    }

    /**
     * Answers that are not the panel's API, as typed failures. Requests are marked XHR, so every v3 build answers a 401
     * for credentials it does not take: a 404 really is an unknown route, and a redirect really is one.
     *
     * @throws AuthenticationException|UnexpectedResponseException
     */
    private function guard(ResponseInterface $response): ResponseInterface
    {
        $status = $response->getStatusCode();

        if ($status === 401) {
            throw $this->credentials->usesToken() ? AuthenticationException::rejectedToken($status, self::HINT_TOKEN) : AuthenticationException::sessionRejected($status);
        }
        if ($status === 403 && $this->credentials->usesToken()) {
            throw AuthenticationException::insufficientScope(self::panelMessage($response), self::HINT_SCOPE);
        }
        if (PanelHttp::isRedirect($response)) {
            throw PanelHttp::redirected($response, self::hints());
        }
        if (str_contains($response->getHeaderLine('Content-Type'), 'text/html')) {
            throw PanelHttp::notTheApi($response, self::hints());
        }

        return $response;
    }

    /** 3x-ui's likely causes of an answer that is not its API: a 404 is a missing web base path, or a panel before v3. */
    private static function hints(): AnswerHints
    {
        return new AnswerHints(redirect: self::HINT_REDIRECT, unknownRoute: self::HINT_BASE_PATH, notApi: self::HINT_NOT_API);
    }

    /**
     * The session's cookies, and the CSRF token on an unsafe request.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function sessionOptions(string $method, array $options = []): array
    {
        $headers = $method !== 'GET' && ($this->csrfToken ?? '') !== '' ? ['X-CSRF-Token' => (string) $this->csrfToken] : [];

        return PanelHttp::withHeaders($options, $headers) + ['cookies' => $this->cookies];
    }

    /**
     * @param array<string, mixed> $options
     * @throws ProviderException
     */
    private function send(string $method, string $path, array $options): ResponseInterface
    {
        return $this->http->send($this->connection, $method, $path, PanelHttp::withHeaders($options, ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']));
    }

    /**
     * The envelope, or the failure of an answer that is none: a redirect with where it points (the sign-in's requests
     * reach here unguarded: an http address of an https panel), a page, or JSON of something else — a proxy's error, a
     * 404 of a route no 3x-ui answers —, which is never the panel's word on a client. A `$write` answered with a success so,
     * or with an envelope cut short, may have been done (PanelHttp::unreadable()).
     *
     * @return array<string, mixed>
     * @throws UnexpectedResponseException
     */
    private static function decode(ResponseInterface $response, bool $write = false): array
    {
        if (PanelHttp::isRedirect($response)) {
            throw PanelHttp::redirected($response, self::hints());
        }
        $decoded = json_decode((string) $response->getBody(), true);
        if (is_array($decoded) && array_key_exists('success', $decoded)) {
            return $decoded;
        }

        throw PanelHttp::unreadable($response, $write, self::hints());
    }

    /** The panel's own words in a refusal's body, when it gave some. */
    private static function panelMessage(ResponseInterface $response): string
    {
        $decoded = json_decode((string) $response->getBody(), true);

        return Raw::string(Raw::objectOf($decoded), 'msg');
    }
}

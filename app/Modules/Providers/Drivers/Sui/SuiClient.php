<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Sui;

use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use GuzzleHttp\Cookie\CookieJar;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP transport for S-UI's API (1.6.8 and later), under the panel's web base path: `/apiv2/<action>` with an API token
 * in the `Token` header, or the same actions at `/api/<action>` with the session an admin's username and password open
 * (POST /api/login, a form of `user` and `pass`; cookie `s-ui`). Reads are GETs with a query, writes are POSTs of a form
 * (`save`: object, action, data as JSON text). Every request is marked XHR and carries no Origin or Referer: that is
 * what S-UI's same-origin guard lets through on a session's writes, and what makes a session it does not know a 401
 * instead of a redirect to its sign-in page. An expired session is signed in again once.
 *
 * Every answer of the API is the envelope {"success", "msg", "obj"} with HTTP 200 — a refused token too (its msg says
 * "invalid token") —; this class unwraps `obj`. Failures are typed: ConnectionException (nothing answered),
 * AuthenticationException (a token or login refused), NotFoundException (S-UI's "record not found": a client deleted
 * meanwhile), UnexpectedResponseException (an empty 404 — a path outside the panel's web base path —, an empty 403 —
 * the panel's domain setting is another host —, a redirect, a page) and SuiApiException (the panel said no, in its
 * msg). No answer's rows reach a message or the log: they carry the clients' credentials. The token and the password
 * travel in a header and the sign-in form only.
 */
final class SuiClient
{
    private const TOKEN_API = '/apiv2/';
    private const SESSION_API = '/api/';

    /** How S-UI words a token it does not take (unknown, deleted, or past its expiry). */
    private const INVALID_TOKEN = 'invalid token';

    /** How S-UI words a write on a row that is gone (gorm's). */
    private const RECORD_NOT_FOUND = 'record not found';

    /** How S-UI words the sign-in it locks for a while after 10 failures from one IP. */
    private const LOCKED = 'too many failed attempts';

    private const HINT_TOKEN = 'توکن پیدا نشد، حذف شده یا انقضایش گذشته است؛ در صفحه «ادمین‌ها» (Admins) پنل، بخش «توکن‌های API»، توکن تازه‌ای با انقضای 0 (بدون انقضا) بسازید.';
    private const HINT_LOCKED = 'S-UI بعد از 10 ورود ناموفق از یک IP، ورود از آن IP را 10 دقیقه می‌بندد؛ نام کاربری و رمز را درست کنید و کمی بعد دوباره امتحان کنید، یا با توکن API وصل شوید.';
    private const HINT_BASE_PATH = "آدرس پنل باید شامل مسیر پایه وب پنل باشد (پیش‌فرض \u{2068}/app\u{2069}، مثل https://panel.example.com:2095/app)، بدون \u{2068}/apiv2\u{2069} یا \u{2068}/api\u{2069}؛ و نسخه پنل باید 1.6.8 یا بالاتر باشد.";
    private const HINT_DOMAIN = 'در تنظیمات S-UI دامنه پنل (Domain) تعیین شده و پنل فقط با همان دامنه جواب می‌دهد؛ آدرس پنل را با همان دامنه وارد کنید.';
    private const HINT_REDIRECT = 'معمولا https به‌جای http، یا آدرسی که مسیر پایه وب پنل را ندارد یا مسیر یکی از صفحه‌های پنل را دارد.';
    private const HINT_NOT_API = 'احتمالا آدرس پنل اشتباه است، مثلا آدرس یکی از صفحه‌های پنل، سرور اشتراک یا سایتی دیگر.';

    private readonly CookieJar $cookies;
    private bool $signedIn = false;

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
    ) {
        $this->cookies = new CookieJar();
    }

    /**
     * The `obj` of a read.
     *
     * @param array<string, scalar> $query
     * @throws ProviderException
     */
    public function get(string $action, array $query = []): mixed
    {
        return $this->request('GET', $action, $query === [] ? [] : ['query' => $query]);
    }

    /**
     * The `obj` of a write, POSTed `$form`.
     *
     * @param array<string, scalar> $form
     * @throws ProviderException
     */
    public function post(string $action, array $form): mixed
    {
        return $this->request('POST', $action, ['form_params' => $form]);
    }

    /**
     * @param array<string, mixed> $options Guzzle request options
     * @throws ProviderException
     */
    private function request(string $method, string $action, array $options): mixed
    {
        $body = $this->decode($this->authorized($method, $action, $options));
        if (($body['success'] ?? null) !== true) {
            $said = self::said($body);

            throw match (true) {
                str_contains($said, self::INVALID_TOKEN) => new AuthenticationException("The panel refused the API token: {$said}", AuthenticationFailure::Token, $said, self::HINT_TOKEN),
                str_contains($said, self::RECORD_NOT_FOUND) => new NotFoundException("S-UI {$method} {$action}: {$said}"),
                default => SuiApiException::refused($method, $action, $said),
            };
        }

        return $body['obj'] ?? null;
    }

    /**
     * Send with the token, or with the session — signing in first when there is none, and once more when the panel no
     * longer knows it (a 401: it was restarted with a new secret, or the session's age ran out).
     *
     * @param array<string, mixed> $options
     * @throws ProviderException
     */
    private function authorized(string $method, string $action, array $options): ResponseInterface
    {
        if ($this->credentials->usesToken()) {
            return $this->send($method, self::TOKEN_API . $action, PanelHttp::withHeaders($options, ['Token' => (string) $this->credentials->token]));
        }

        if (!$this->signedIn) {
            $this->signIn();
        }
        $response = $this->send($method, self::SESSION_API . $action, $options + ['cookies' => $this->cookies]);
        if ($response->getStatusCode() === 401) {
            $this->http->logger->info('The S-UI session at {host} expired; signing in again', ['host' => parse_url($this->connection->baseUrl, PHP_URL_HOST)]);
            $this->signIn();
            $response = $this->send($method, self::SESSION_API . $action, $options + ['cookies' => $this->cookies]);
            if ($response->getStatusCode() === 401) {
                $this->signedIn = false;

                throw AuthenticationException::sessionRejected(401);
            }
        }

        return $response;
    }

    /**
     * Open a session with the admin's username and password. A refusal keeps S-UI's words — never the password, which
     * they do not hold —, with what to do when it locked the sign-in.
     *
     * @throws ProviderException
     */
    private function signIn(): void
    {
        $this->signedIn = false;
        if (!$this->credentials->canLogin()) {
            throw AuthenticationException::missingCredentials();
        }

        $this->cookies->clear();
        $body = $this->decode($this->send('POST', self::SESSION_API . 'login', [
            'form_params' => ['user' => (string) $this->credentials->username, 'pass' => (string) $this->credentials->password],
            'cookies' => $this->cookies,
        ]));
        if (($body['success'] ?? null) !== true) {
            $said = self::said($body);

            throw AuthenticationException::loginFailed($said, false, str_contains($said, self::LOCKED) ? self::HINT_LOCKED : '');
        }

        $this->signedIn = true;
    }

    /**
     * The envelope of an answer, or the typed failure of one that is not the API: a redirect (an http address of an
     * https panel, a path S-UI sends to its sign-in page), an empty 403 (the domain the panel is bound to is another), an
     * empty 404 (a path outside its web base path), a page, a proxy's error. Only a page is quoted: anything that may be
     * JSON — no envelope, an envelope with another status, one cut off on its way — may hold rows, and so credentials.
     *
     * @return array<mixed>
     * @throws ProviderException
     */
    private function decode(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        if (PanelHttp::isRedirect($response)) {
            throw PanelHttp::redirected($response, self::HINT_REDIRECT);
        }

        $raw = trim((string) $response->getBody());
        if ($status === 403 && $raw === '') {
            throw new UnexpectedResponseException(403, hint: self::HINT_DOMAIN);
        }
        if ($status === 401 && $this->credentials->usesToken()) {
            throw AuthenticationException::rejectedToken(401, self::HINT_TOKEN);
        }
        $body = $raw !== '' && json_validate($raw) ? json_decode($raw, true) : null;
        if ($status === 200 && is_array($body) && array_key_exists('success', $body)) {
            return $body;
        }

        $page = !str_starts_with($raw, '{') && !str_starts_with($raw, '[');
        if ($page) {
            throw PanelHttp::notTheApi($response, self::HINT_BASE_PATH, self::HINT_NOT_API);
        }

        throw new UnexpectedResponseException($status, hint: match (true) {
            $status === 404 => self::HINT_BASE_PATH,
            $status < 400 => self::HINT_NOT_API,
            default => '',
        });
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
     * S-UI's msg on one line, without the ": " a refusal without a context starts with (": invalid token").
     *
     * @param array<mixed> $body
     */
    private static function said(array $body): string
    {
        $msg = is_scalar($body['msg'] ?? null) ? trim((string) $body['msg']) : '';

        return trim((string) preg_replace(['/^:\s*/', '/\s+/'], ['', ' '], $msg));
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\PasarGuard;

use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\AnswerHints;
use App\Modules\Providers\Support\MarzbanFamily;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelSignIn;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP transport for the PasarGuard API (FastAPI, under /api at the panel's root): JSON in, JSON out — but for a
 * user's subscription in a format of lines, read as text (text()).
 *
 * It signs in with an API key (`X-Api-Key`, PasarGuard 5.1+), or trades an admin's username and password at
 * POST /api/admin/token (an OAuth2 password form) for a bearer token it keeps for its own life (PanelSignIn). The client
 * lives a while (ProviderRegistry), so the panel — which costs a bcrypt and notifies its admins on each sign-in — is not
 * signed in to on every call.
 *
 * Failures are typed: ConnectionException (nothing answered), AuthenticationException (credentials refused: a key
 * unknown or unusable, a key without the right, a sign-in refused, an admin switched off), NotFoundException (only
 * PasarGuard's own "User not found" 404), UnexpectedResponseException (an unknown route, a redirect, a web page: a wrong
 * address or a panel too old) and PasarGuardApiException (the panel said no, in its `detail`). No secret reaches a
 * message or a log line: the key, token and password travel in headers and the sign-in form only, and a sign-in answer
 * is never quoted.
 */
final class PasarGuardClient
{
    /** The `detail` of PasarGuard's 404 for a user it does not have. */
    private const USER_NOT_FOUND = 'User not found';

    /** The `detail` of the framework's 404 for a route the panel does not have. */
    private const ROUTE_NOT_FOUND = 'Not Found';

    /** The `detail` of PasarGuard's 403 for an admin switched off — at sign-in, or on a token it signed before. */
    private const DISABLED = 'your account has been disabled';

    /**
     * What to do about a refused API key, in PasarGuard's own terms — appended to the generic explanation. The panel
     * answers 401 for a key it does not know and for one it no longer takes: revoked or switched off, past its date, out
     * of requests, or of an admin switched off or removed.
     */
    private const HINT_KEY = 'کلید API پیدا نشد، منقضی یا لغو شده، به سقف درخواست‌هایش (Max Requests) رسیده، یا ادمینی که کلید به نام اوست غیرفعال شده است؛ از بخش API Keys پنل کلید تازه‌ای بسازید (بدون تاریخ انقضا و سقف درخواست) یا آن ادمین را فعال کنید. کلید API از نسخه 5.1 پنل به بعد کار می‌کند؛ در نسخه‌های قدیمی‌تر با نام کاربری و رمز وصل شوید.';
    private const HINT_KEY_SCOPE = 'کلید را با گزینه «ارث‌بری مجوزهای مدیر» (Inherit admin permissions) بسازید، یا به آن دسترسی کاربرها (ایجاد، مشاهده، ویرایش، حذف، بازنشانی مصرف و لغو اشتراک)، مشاهده گروه‌ها (فهرست ساده هم کافی است) و مشاهده سیستم بدهید.';
    private const HINT_DISABLED = 'حساب این ادمین در PasarGuard غیرفعال است؛ آن را در بخش Admins پنل فعال کنید.';
    private const HINT_ENV_ADMIN = 'ادمینی که در فایل env پنل تعریف شده (SUDO_USERNAME) بیرون از حالت Debug وارد نمی‌شود؛ در داشبورد یک ادمین بسازید و با آن وصل شوید.';
    private const HINT_ADDRESS = "آدرس پنل همان آدرس داشبورد بدون \u{2068}/dashboard\u{2069} است (مثل https://panel.example.com:8000) و نسخه پنل باید 3.1 یا بالاتر باشد.";
    private const HINT_REDIRECT = 'معمولا https به جای http، یا آدرس دیگری برای پنل.';
    private const HINT_NOT_API = 'احتمالا آدرس پنل اشتباه است، مثلا آدرس داشبورد یا سایتی دیگر.';

    private const SIGN_IN = '/api/admin/token';

    private readonly PanelSignIn $signIn;

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
    ) {
        $this->signIn = new PanelSignIn('PasarGuard', $http->logger, $connection, $credentials, $this->traded(...));
    }

    /**
     * @param array<string, scalar> $query
     * @return array<string, mixed>
     * @throws ProviderException
     */
    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, $query === [] ? [] : ['query' => $query]);
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array<string, mixed>
     * @throws ProviderException
     */
    public function post(string $path, ?array $json = null): array
    {
        return $this->request('POST', $path, $json === null ? [] : ['json' => $json]);
    }

    /**
     * @param array<string, mixed> $json
     * @return array<string, mixed>
     * @throws ProviderException
     */
    public function put(string $path, array $json): array
    {
        return $this->request('PUT', $path, ['json' => $json]);
    }

    /** @throws ProviderException */
    public function delete(string $path): void
    {
        $this->request('DELETE', $path, []);
    }

    /**
     * GET one of the panel's public subscription routes, without the API's credentials: its JSON object, or null for any
     * other answer (PanelHttp::anonymous()).
     *
     * @return array<string, mixed>|null
     * @throws ProviderException when nothing answered
     */
    public function anonymous(string $path): ?array
    {
        return $this->http->anonymous($this->connection, $path);
    }

    /**
     * GET a route that answers plain text — a user's subscription in one of its formats of lines —: its body. A refusal
     * is the typed failure any call's is (decode(): the API refuses in JSON); a web page in place of the text is no
     * answer of the API. The body is never quoted in an error: it holds the user's credentials.
     *
     * @throws ProviderException
     */
    public function text(string $path): string
    {
        $response = $this->authorized('GET', $path, []);
        $status = $response->getStatusCode();
        if ($status >= 300) {
            // Never comes back: a status past 2xx is a failure whatever its body.
            $this->decode('GET', $path, $response);
        }
        if (str_contains(strtolower($response->getHeaderLine('Content-Type')), 'html')) {
            throw new UnexpectedResponseException($status, hint: self::HINT_NOT_API);
        }

        return (string) $response->getBody();
    }

    /**
     * @param array<string, mixed> $options Guzzle request options
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function request(string $method, string $path, array $options): array
    {
        return $this->decode($method, $path, $this->authorized($method, $path, $options));
    }

    /**
     * Send with the API key, or with the token of the admin's sign-in (PanelSignIn).
     *
     * @param array<string, mixed> $options
     * @throws ProviderException
     */
    private function authorized(string $method, string $path, array $options): ResponseInterface
    {
        if ($this->credentials->usesToken()) {
            return $this->send($method, $path, PanelHttp::withHeaders($options, ['X-Api-Key' => (string) $this->credentials->token]));
        }

        return $this->signIn->send(
            fn(#[\SensitiveParameter] string $token): ResponseInterface => $this->send($method, $path, PanelHttp::withHeaders($options, ['Authorization' => 'Bearer ' . $token])),
        );
    }

    /**
     * The admin's username and password traded for a bearer token (PanelSignIn).
     *
     * @throws ProviderException
     */
    private function traded(): string
    {
        $response = $this->send('POST', self::SIGN_IN, ['form_params' => ['grant_type' => 'password', 'username' => $this->credentials->username, 'password' => $this->credentials->password]]);

        // 401: wrong username or password; 403: the admin is disabled; 400: an env-defined admin outside debug mode.
        $status = $response->getStatusCode();
        $refusal = in_array($status, [400, 401, 403], true) ? json_decode((string) $response->getBody(), true) : null;
        if (is_array($refusal) && isset($refusal['detail'])) {
            throw AuthenticationException::loginFailed(MarzbanFamily::detail($refusal), false, match ($status) {
                400 => self::HINT_ENV_ADMIN,
                403 => self::HINT_DISABLED,
                default => '',
            });
        }

        // A sign-in answer is never quoted in an error: whatever it holds may be a credential.
        $token = $this->decode('POST', self::SIGN_IN, $response)['access_token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new UnexpectedResponseException($status, hint: self::HINT_NOT_API);
        }

        return $token;
    }

    /**
     * The answer's JSON body (PanelHttp::json()), or the typed failure it stands for: something that is not the API, or
     * the panel's refusal, in its `detail`. `$method` and `$path` name the call in the log.
     *
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function decode(string $method, string $path, ResponseInterface $response): array
    {
        $body = PanelHttp::json($response, $method !== 'GET', self::hints());
        $status = $response->getStatusCode();
        if ($status < 300) {
            return $body;
        }

        $detail = MarzbanFamily::detail($body);

        // A 403 is a key without the right only when the panel says "Permission denied"; its other 403s — an admin out of
        // traffic, a role's rule, another admin's user on a panel before 5.0 — are refusals of the call, either way in.
        throw match (true) {
            $status === 401 => AuthenticationException::rejectedToken($status, self::HINT_KEY),
            $status === 403 && $detail === self::DISABLED => AuthenticationException::loginFailed($detail, false, self::HINT_DISABLED),
            $status === 403 && $this->credentials->usesToken() && str_starts_with($detail, PasarGuardApiException::DENIED) => AuthenticationException::insufficientScope($detail, self::HINT_KEY_SCOPE),
            $status === 404 && $detail === self::USER_NOT_FOUND => new NotFoundException("PasarGuard {$method} {$path}: {$detail}"),
            $status === 404 && $detail === self::ROUTE_NOT_FOUND => new UnexpectedResponseException(404, hint: self::HINT_ADDRESS),
            default => PasarGuardApiException::refused($method, $path, $status, $detail),
        };
    }

    /**
     * @param array<string, mixed> $options
     * @throws ProviderException
     */
    private function send(string $method, string $path, array $options): ResponseInterface
    {
        return $this->http->send($this->connection, $method, $path, PanelHttp::withHeaders($options, ['Accept' => 'application/json']));
    }

    /** PasarGuard's likely causes of an answer that is not its API. */
    private static function hints(): AnswerHints
    {
        return new AnswerHints(redirect: self::HINT_REDIRECT, unknownRoute: self::HINT_ADDRESS, notApi: self::HINT_NOT_API);
    }
}

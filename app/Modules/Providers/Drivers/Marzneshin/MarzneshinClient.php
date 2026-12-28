<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Marzneshin;

use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\AnswerHints;
use App\Modules\Providers\Support\ConfigLinks;
use App\Modules\Providers\Support\MarzbanFamily;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelSignIn;
use App\Modules\Providers\Support\PanelTokens;
use App\Modules\Providers\Support\Raw;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP transport for the Marzneshin API (FastAPI, under /api at the panel's root): JSON in, JSON out. Written from the
 * source of v0.7.4 (commit 447cae891e) and of master (d3b25e23), and held against v0.6.0.
 *
 * Marzneshin's API has no keys: the client trades an admin's username and password at POST /api/admins/token (an OAuth2
 * password form) for a bearer token it keeps — a day by default (the panel's JWT_ACCESS_TOKEN_EXPIRE_MINUTES) —, for the
 * client's life and, for a saved server, across requests (PanelSignIn, PanelTokens). Guard signs in at the same path,
 * but with JSON, which Marzneshin refuses; the connection test tells the two apart by /api/users.
 *
 * Failures are typed: ConnectionException (nothing answered), AuthenticationException (credentials refused, an admin
 * switched off), NotFoundException (only the panel's own "User not found" 404), UnexpectedResponseException (an unknown
 * route, a redirect, a web page: a wrong address, a Marzban panel; a panel that crashes at everything) and
 * MarzneshinApiException (the panel said no, in its `detail`, or crashed at the one thing asked). No secret reaches a
 * message or a log line: the token and password travel in the header and the sign-in form only, and a sign-in answer is
 * never quoted.
 */
final class MarzneshinClient
{
    /**
     * The oldest Marzneshin the shop works with: from it a change of a user's term clears what the term before it left
     * (app/db/crud.py, update_user()). The panel says no version of its own — its code has "0.1.0" in every release —,
     * so it is told by a field that came with it (MarzneshinProvider::testConnection()).
     */
    public const FLOOR = '0.6.0';

    /** The `detail` of Marzneshin's 404 for a user it does not have, which a sudo admin alone is told. */
    private const USER_NOT_FOUND = 'User not found';

    /** The `detail` of the framework's 404 for a route the panel does not have. */
    private const ROUTE_NOT_FOUND = 'Not Found';

    private const HINT_ADDRESS = "آدرس پنل همان آدرس داشبورد بدون \u{2068}/dashboard\u{2069} است (مثل \u{2068}https://panel.example.com:8000\u{2069})، پنل باید \u{2068}Marzneshin\u{2069} باشد (نه \u{2068}Marzban\u{2069}) و نسخه‌اش " . self::FLOOR . ' یا بالاتر.';
    private const HINT_REDIRECT = "معمولا \u{2068}https\u{2069} به جای \u{2068}http\u{2069}، یا آدرس دیگری برای پنل.";
    private const HINT_DISABLED = "پنل \u{2068}Marzneshin\u{2069} نام کاربری و رمز را پذیرفت ولی همان لحظه ورود را رد کرد؛ شاید این ادمین در پنل غیرفعال است. آن را در بخش ادمین‌های پنل فعال کنید یا با ادمین دیگری وصل شوید.";
    private const HINT_BROKEN = "پنل \u{2068}Marzneshin\u{2069} یا پراکسی جلوی آن خطای داخلی می‌دهد؛ شاید دیتابیس پنل در دسترس نیست. لاگ پنل را ببینید و اگر لازم بود آن را دوباره راه‌اندازی کنید.";

    /** What to do about an answer that is not Marzneshin's API. */
    public const HINT_NOT_API = 'احتمالا آدرس پنل اشتباه است، مثلا آدرس داشبورد یا سایتی دیگر.';

    /** The admin signed in with: any admin may read it. */
    public const ADMIN = '/api/admins/current';

    private const SIGN_IN = '/api/admins/token';

    /** What tells Marzneshin's kept sign-ins from another panel's (PanelTokens::issuedFor()). */
    private const KIND = 'marzneshin';

    private readonly PanelSignIn $signIn;

    /** `$tokens`: where the bearer token outlives the client, for the saved server `$server`; null: for its life alone. */
    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
        ?PanelTokens $tokens = null,
        ?int $server = null,
    ) {
        $this->signIn = new PanelSignIn('Marzneshin', $http->logger, $connection, $credentials, $this->traded(...), $tokens, $server, self::KIND);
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
     * The description of its API the panel serves to anyone — at /openapi.json whatever its DOCS setting, which hides the
     * pages that show it alone (app/marzneshin.py) —; null when it does not (a proxy that lets only the API through).
     *
     * @return array<string, mixed>|null
     * @throws ProviderException when nothing answered
     */
    public function description(): ?array
    {
        return $this->http->anonymous($this->connection, '/openapi.json');
    }

    /**
     * The config links of the user `$username`, whose key is `$key`: GET /sub/{username}/{key}/v2ray, on the panel's own
     * address whatever address the server gives customers. No route for an admin has them.
     *
     * This is the subscription route that names a format, and reading it leaves no mark on the user: its handler
     * (app/routes/subscription.py, user_subscription_with_client_type()) never calls crud.update_user_sub(), which
     * records the time and the app of a read (`sub_updated_at`, `sub_last_user_agent`) — only the bare
     * /sub/{username}/{key} (user_subscription()) does, and only that one answers by the app that asks. `v2ray` is the
     * links, one a line, in base64; the plain `links` beside it fails before 0.7.4. A user with no config has an empty
     * body.
     *
     * @return list<string>
     * @throws ProviderException
     */
    public function configs(string $username, #[\SensitiveParameter] string $key): array
    {
        $response = $this->http->send($this->connection, 'GET', '/sub/' . rawurlencode($username) . '/' . rawurlencode($key) . '/v2ray', [
            'headers' => ['Accept' => 'text/plain'],
            PanelHttp::CARRIES => [$key],
        ]);
        $status = $response->getStatusCode();
        $body = trim((string) $response->getBody());
        if ($status !== 200 || ($body !== '' && !str_contains((string) Raw::base64($body), '://'))) {
            throw MarzneshinApiException::noConfigs($status);
        }

        return ConfigLinks::fromBody($body);
    }

    /**
     * @param array<string, mixed> $options Guzzle request options
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function request(string $method, string $path, array $options): array
    {
        try {
            $response = $this->signIn->send(
                fn(#[\SensitiveParameter] string $token): ResponseInterface => $this->send($method, $path, PanelHttp::withHeaders($options, ['Authorization' => 'Bearer ' . $token])),
            );
        } catch (AuthenticationException $e) {
            // An admin switched off on the panel still gets a token (its authenticate_admin() does not look), which every
            // call then refuses (get_admin()).
            throw $e->failure === AuthenticationFailure::Session ? new AuthenticationException($e->getMessage(), $e->failure, hint: self::HINT_DISABLED) : $e;
        }

        return $this->decode($method, $path, $response);
    }

    /**
     * The admin's username and password traded for a bearer token (PanelSignIn).
     *
     * @throws ProviderException
     */
    private function traded(): string
    {
        $response = $this->send('POST', self::SIGN_IN, ['form_params' => ['grant_type' => 'password', 'username' => $this->credentials->username, 'password' => $this->credentials->password]]);

        // 401: "Incorrect username or password".
        $status = $response->getStatusCode();
        $refusal = $status === 401 ? json_decode((string) $response->getBody(), true) : null;
        if (is_array($refusal) && isset($refusal['detail'])) {
            throw AuthenticationException::loginFailed(MarzbanFamily::detail($refusal), false);
        }

        // A sign-in answer is never quoted in an error: whatever it holds may be a credential.
        $token = $this->decode('POST', self::SIGN_IN, $response)['access_token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new UnexpectedResponseException($status, hint: self::HINT_NOT_API);
        }

        return $token;
    }

    /**
     * The answer's JSON body (PanelHttp::json()), or the typed failure it stands for. `$method` and `$path` name the call
     * in the log. A crash of the panel's own is about the one thing asked while the panel answers something else
     * (answers()), and leaves the server in use; else the panel is out of reach. A write may have come before either.
     *
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function decode(string $method, string $path, ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        if ($status === 500 && trim((string) $response->getBody()) === MarzneshinApiException::CRASH && !in_array($path, [self::SIGN_IN, self::ADMIN], true) && $this->answers()) {
            throw MarzneshinApiException::crashed($method, $path);
        }

        $body = PanelHttp::json($response, $method !== 'GET', self::hints());
        if ($status < 300) {
            return $body;
        }

        $detail = MarzbanFamily::detail($body);

        throw match (true) {
            $status === 404 && $detail === self::USER_NOT_FOUND => new NotFoundException("Marzneshin {$method} {$path}: {$detail}"),
            $status === 404 && $detail === self::ROUTE_NOT_FOUND => new UnexpectedResponseException(404, hint: self::HINT_ADDRESS),
            default => MarzneshinApiException::refused($method, $path, $status, $detail),
        };
    }

    /**
     * Whether the panel answers a call that is about no user, right after it crashed at another. Its crash is worded
     * alike for one user it cannot answer about and for a database that is gone, which this call needs too: every route
     * reads the admin first (app/dependencies.py, get_admin()).
     */
    private function answers(): bool
    {
        try {
            $this->get(self::ADMIN);
        } catch (ProviderException) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $options
     * @throws ProviderException
     */
    private function send(string $method, string $path, array $options): ResponseInterface
    {
        return $this->http->send($this->connection, $method, $path, PanelHttp::withHeaders($options, ['Accept' => 'application/json']));
    }

    /** Marzneshin's likely causes of an answer that is not its API. */
    private static function hints(): AnswerHints
    {
        return new AnswerHints(redirect: self::HINT_REDIRECT, unknownRoute: self::HINT_ADDRESS, notApi: self::HINT_NOT_API, byStatus: [500 => self::HINT_BROKEN]);
    }
}

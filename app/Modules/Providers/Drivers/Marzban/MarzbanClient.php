<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Marzban;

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
use App\Modules\Providers\Support\PanelTokens;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP transport for the Marzban API (FastAPI, under /api at the panel's root): JSON in, JSON out.
 *
 * Marzban's API has no keys: the client trades an admin's username and password at POST /api/admin/token (an OAuth2
 * password form) for a bearer token it keeps — a day by default (the panel's JWT_ACCESS_TOKEN_EXPIRE_MINUTES) —, for the
 * client's life and, for a saved server, across requests (PanelSignIn, PanelTokens): the panel reports every sign-in to
 * its Telegram admins, so it is not signed in to on every call, nor by every PHP request.
 *
 * Failures are typed: ConnectionException (nothing answered), AuthenticationException (credentials refused),
 * NotFoundException (only Marzban's own "User not found" 404), UnexpectedResponseException (an unknown route, a
 * redirect, a web page: a wrong address) and MarzbanApiException (the panel said no, in its `detail`). No secret reaches
 * a message or a log line: the token and password travel in the header and the sign-in form only, and a sign-in answer
 * is never quoted.
 */
final class MarzbanClient
{
    /** The `detail` of Marzban's 404 for a user it does not have. */
    private const USER_NOT_FOUND = 'User not found';

    /** The `detail` of the framework's 404 for a route the panel does not have. */
    private const ROUTE_NOT_FOUND = 'Not Found';

    private const HINT_ADDRESS = "آدرس پنل همان آدرس داشبورد بدون \u{2068}/dashboard\u{2069} است (مثل https://panel.example.com:8000) و نسخه پنل باید 0.8 یا بالاتر باشد.";
    private const HINT_REDIRECT = 'معمولا https به جای http، یا آدرس دیگری برای پنل.';

    /** What to do about an answer that is not Marzban's API. */
    public const HINT_NOT_API = 'احتمالا آدرس پنل اشتباه است، مثلا آدرس داشبورد یا سایتی دیگر.';

    private const SIGN_IN = '/api/admin/token';

    private readonly PanelSignIn $signIn;

    /** `$tokens`: where the bearer token outlives the client, for the saved server `$server`; null: for its life alone. */
    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
        ?PanelTokens $tokens = null,
        ?int $server = null,
    ) {
        $this->signIn = new PanelSignIn('Marzban', $http->logger, $connection, $credentials, $this->traded(...), $tokens, $server);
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
     * GET one of the panel's public subscription routes, without the admin's token: its JSON object, or null for any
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
     * @param array<string, mixed> $options Guzzle request options
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function request(string $method, string $path, array $options): array
    {
        return $this->decode($method, $path, $this->signIn->send(
            fn(#[\SensitiveParameter] string $token): ResponseInterface => $this->send($method, $path, PanelHttp::withHeaders($options, ['Authorization' => 'Bearer ' . $token])),
        ));
    }

    /**
     * The admin's username and password traded for a bearer token (PanelSignIn).
     *
     * @throws ProviderException
     */
    private function traded(): string
    {
        $response = $this->send('POST', self::SIGN_IN, ['form_params' => ['grant_type' => 'password', 'username' => $this->credentials->username, 'password' => $this->credentials->password]]);

        // 401: "Incorrect username or password" — an admin of the panel's database or its env's SUDO_USERNAME alike.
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
     * in the log. Marzban's own 500 is the framework's plain text, read as something else's page, which a write may have
     * come before.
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

        throw match (true) {
            $status === 404 && $detail === self::USER_NOT_FOUND => new NotFoundException("Marzban {$method} {$path}: {$detail}"),
            $status === 404 && $detail === self::ROUTE_NOT_FOUND => new UnexpectedResponseException(404, hint: self::HINT_ADDRESS),
            default => MarzbanApiException::refused($method, $path, $status, $detail),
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

    /** Marzban's likely causes of an answer that is not its API. */
    private static function hints(): AnswerHints
    {
        return new AnswerHints(redirect: self::HINT_REDIRECT, unknownRoute: self::HINT_ADDRESS, notApi: self::HINT_NOT_API);
    }
}

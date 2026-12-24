<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Guard;

use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\AnswerHints;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelSecrets;
use App\Modules\Providers\Support\PanelSignIn;
use App\Modules\Providers\Support\PanelTokens;
use App\Modules\Providers\Support\Raw;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP transport for Guard's management API (ErfJab's Go panel, under /api at the panel's root): JSON in, JSON out.
 *
 * It signs in with an admin's API key (`X-API-Key`, from the admin's profile), or trades an admin's username and
 * password at POST /api/admins/token for the admin's own API key — or, when the answer carries none, its token as the
 * bearer, as the dashboard sends it. What a sign-in gave is kept for the client's life and, for a saved server, across
 * requests (PanelSignIn, PanelTokens) — a day for a key, until shortly before its end for a token —, so the panel is not
 * signed in to by every PHP request.
 *
 * Guard answers a path it does not have with its dashboard's page and a 200, a method it does not take with a plain-text
 * 404, and a key it does not take with a plain-text 401: any answer that is not JSON is a failure, never data.
 *
 * Failures are typed: ConnectionException (nothing answered), AuthenticationException (a key, a token or a sign-in
 * refused), UnexpectedResponseException (a redirect, a page, plain text, an older GuardCore's FastAPI answer: a wrong
 * address) and GuardApiException (the panel said no, in its `message`). No secret reaches a message or a log line: the
 * key, token and password travel in headers and the sign-in body only, a sign-in answer is never quoted, nor is a body
 * that looks like JSON — the panel's answers carry admins' keys and subscriptions' access keys.
 */
final class GuardClient
{
    /** The admin the key or sign-in is: what the connection test reads. */
    public const CURRENT = '/api/admins/current';

    private const SIGN_IN = '/api/admins/token';

    /** What to do about an answer that is not Guard's API, in its own terms — appended to the generic explanation. */
    public const HINT_NOT_API = "این آدرس جواب داد، اما نه مثل \u{2068}API\u{2069} پنل \u{2068}Guard\u{2069}: آدرس پنل اشتباه است (مثلا آدرس یکی از صفحه‌های پنل یا سایتی دیگر)، یا پنل \u{2068}GuardCore\u{2069} قدیمی است که پشتیبانی نمی‌شود.";

    private const HINT_ADDRESS = "آدرس پنل همان آدرسی است که داشبورد \u{2068}Guard\u{2069} با آن باز می‌شود، بدون مسیر صفحه‌ها (مثل \u{2068}https://panel.example.com\u{2069})؛ پنل \u{2068}GuardCore\u{2069} قدیمی پشتیبانی نمی‌شود.";
    private const HINT_REDIRECT = "معمولا \u{2068}https\u{2069} به جای \u{2068}http\u{2069}، یا آدرس دیگری برای پنل.";
    private const HINT_KEY = "کلید \u{2068}API\u{2069} اشتباه است یا عوض شده (باطل کردن کلید در پروفایل ادمین کلید تازه‌ای می‌سازد)؛ کلید فعلی را از پروفایل ادمین در پنل کپی کنید.";
    private const HINT_LOGIN = 'نام کاربری و رمز یک ادمین پنل را بدهید؛ همان که با آن وارد داشبورد می‌شوید.';
    private const HINT_DISABLED = 'پنل ورود این ادمین را نپذیرفت؛ شاید ادمین در پنل غیرفعال است.';

    /** What tells Guard's kept sign-ins from another panel's (PanelTokens::issuedFor()). */
    private const KIND = 'guard';

    private readonly PanelSignIn $signIn;

    /** `$tokens`: where what a sign-in gave outlives the client, for the saved server `$server`; null: for its life alone. */
    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
        ?PanelTokens $tokens = null,
        ?int $server = null,
    ) {
        $this->signIn = new PanelSignIn('Guard', $http->logger, $connection, $credentials, $this->traded(...), $tokens, $server, self::KIND);
    }

    /**
     * @param array<string, scalar> $query
     * @return array<mixed>
     * @throws ProviderException
     */
    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, $query === [] ? [] : ['query' => $query]);
    }

    /**
     * A GET of a route an older Guard does not have: its answer, or null when a page came back with a success — the
     * dashboard Guard serves for a path it does not know. Any other answer as get() reads it.
     *
     * @return array<mixed>|null
     * @throws ProviderException
     */
    public function getIfServed(string $path): ?array
    {
        $response = $this->authorized('GET', $path, []);
        $raw = trim((string) $response->getBody());
        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300 && $raw !== '' && !json_validate($raw) && !PanelHttp::looksJson($raw)) {
            return null;
        }

        return $this->decode('GET', $path, $response);
    }

    /**
     * @param array<string, mixed> $json
     * @return array<mixed>
     * @throws ProviderException
     */
    public function post(string $path, array $json): array
    {
        return $this->request('POST', $path, ['json' => $json]);
    }

    /**
     * @param array<string, mixed> $json
     * @return array<mixed>
     * @throws ProviderException
     */
    public function put(string $path, array $json): array
    {
        return $this->request('PUT', $path, ['json' => $json]);
    }

    /**
     * A DELETE with a JSON body: Guard's bulk delete names what it deletes in it.
     *
     * @param array<string, mixed> $json
     * @return array<mixed>
     * @throws ProviderException
     */
    public function delete(string $path, array $json): array
    {
        return $this->request('DELETE', $path, ['json' => $json]);
    }

    /**
     * @param array<string, mixed> $options Guzzle request options
     * @return array<mixed>
     * @throws ProviderException
     */
    private function request(string $method, string $path, array $options): array
    {
        return $this->decode($method, $path, $this->authorized($method, $path, $options));
    }

    /**
     * Send with the API key, or with the header a sign-in gave (PanelSignIn: kept as its line, "<name>: <value>").
     *
     * @param array<string, mixed> $options
     * @throws ProviderException
     */
    private function authorized(string $method, string $path, array $options): ResponseInterface
    {
        if ($this->credentials->usesToken()) {
            return $this->send($method, $path, PanelHttp::withHeaders($options, ['X-API-Key' => (string) $this->credentials->token]));
        }

        return $this->signIn->send(function (#[\SensitiveParameter] string $line) use ($method, $path, $options): ResponseInterface {
            [$name, $value] = explode(': ', $line, 2);

            return $this->send($method, $path, PanelHttp::withHeaders($options, [$name => $value]));
        });
    }

    /**
     * The admin's username and password traded at POST /api/admins/token for the header the calls then carry, as its line:
     * the admin's own API key when the answer has one, else its token as the bearer — whole in it, so PanelTokens reads
     * the end a JWT names.
     *
     * @throws ProviderException
     */
    private function traded(): string
    {
        $response = $this->send('POST', self::SIGN_IN, ['json' => ['username' => (string) $this->credentials->username, 'password' => (string) $this->credentials->password]]);

        // 400: a field its validation refused; 401: a wrong username or password; 403: an admin it will not let in.
        $status = $response->getStatusCode();
        $refusal = in_array($status, [400, 401, 403], true) ? self::refusal($response) : null;
        if ($refusal !== null) {
            throw AuthenticationException::loginFailed($refusal, false, $status === 403 ? self::HINT_DISABLED : self::HINT_LOGIN);
        }

        // A sign-in answer is never quoted in an error: it carries the admin's key and token.
        $answer = $this->decode('POST', self::SIGN_IN, $response);
        $key = Raw::string(Raw::array($answer, 'admin'), 'api_key');
        $token = Raw::string($answer, 'token');

        return match (true) {
            $key !== '' => "X-API-Key: {$key}",
            $token !== '' => "Authorization: Bearer {$token}",
            default => throw new UnexpectedResponseException($status, hint: self::HINT_NOT_API),
        };
    }

    /**
     * The answer's JSON body — an object, or a list (a bulk call's subscriptions) — as PanelHttp::json() reads it, or the
     * typed failure it stands for. `$method` and `$path` name the call in the log (its query left out). A 401 is the
     * credentials refused, whatever its body (unauthorized()).
     *
     * @return array<mixed>
     * @throws ProviderException
     */
    private function decode(string $method, string $path, ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        if ($status === 401) {
            throw $this->unauthorized($response, trim((string) $response->getBody()));
        }
        $body = PanelHttp::json($response, $method !== 'GET', new AnswerHints(redirect: self::HINT_REDIRECT, unknownRoute: self::HINT_ADDRESS, notApi: self::HINT_NOT_API));
        if ($status < 300) {
            return $body;
        }

        // FastAPI's {"detail": …} — the older GuardCore's, or another panel's — is no answer of Guard's.
        if (array_key_exists('detail', $body) && !array_key_exists('message', $body)) {
            throw new UnexpectedResponseException($status, is_scalar($body['detail']) ? mb_substr(PanelSecrets::hide((string) $body['detail']), 0, 200) : '', hint: self::HINT_NOT_API);
        }

        throw GuardApiException::refused($method, $path, $status, self::said($body), $body);
    }

    /**
     * A 401's failure, with what to check by the way in and the answer's shape: an older GuardCore's FastAPI answer
     * (`detail`) is an address that is no Guard API; else the key refused (Guard says it in plain text) — or, to an
     * admin's sign-in (the only 401 a password connection reads here: authorized() takes the others), the login.
     */
    private function unauthorized(ResponseInterface $response, string $raw): AuthenticationException
    {
        $body = $raw !== '' && json_validate($raw) ? json_decode($raw, true) : null;
        $fastApi = is_array($body) && array_key_exists('detail', $body) && !array_key_exists('message', $body);
        $said = $fastApi ? (is_scalar($body['detail']) ? mb_substr(PanelSecrets::hide((string) $body['detail']), 0, 200) : '') : self::words($raw);

        return $this->credentials->usesToken()
            ? AuthenticationException::rejectedToken(401, $fastApi ? self::HINT_NOT_API : self::HINT_KEY, $said)
            : AuthenticationException::loginFailed($said, false, $fastApi ? self::HINT_NOT_API : self::HINT_LOGIN);
    }

    /**
     * The panel's words for a refused sign-in: its JSON `message`, or a 401's plain text; null for an answer of anything
     * else (a page), left to decode().
     */
    private static function refusal(ResponseInterface $response): ?string
    {
        $raw = trim((string) $response->getBody());
        if ($raw !== '' && json_validate($raw)) {
            $body = json_decode($raw, true);

            return is_array($body) && !array_key_exists('detail', $body) ? self::said($body) : null;
        }

        return $response->getStatusCode() === 401 && !PanelHttp::looksJson($raw) && !str_contains($raw, '<') ? mb_substr(PanelSecrets::hide($raw), 0, 200) : null;
    }

    /** What an answer says in a line: its JSON `message`, or the start of its text; nothing of a body that looks like JSON. */
    private static function words(string $raw): string
    {
        if ($raw !== '' && json_validate($raw)) {
            $body = json_decode($raw, true);

            return is_array($body) ? self::said($body) : '';
        }

        return PanelHttp::excerpt($raw);
    }

    /**
     * The panel's `message` as one line, with each field its validation refused (`errors`: field and why).
     *
     * @param array<mixed> $body
     */
    private static function said(array $body): string
    {
        $said = GuardApiException::messageOf($body);

        $issues = [];
        foreach (Raw::objectsOf($body['errors'] ?? null) as $issue) {
            $field = Raw::string($issue, 'field');
            $why = Raw::string($issue, 'message') !== '' ? Raw::string($issue, 'message') : Raw::string($issue, 'tag');
            $issues[] = ($field !== '' ? "{$field}: " : '') . $why;
        }

        return $issues === [] ? $said : ltrim("{$said}: " . implode('; ', $issues), ': ');
    }

    /**
     * @param array<string, mixed> $options
     * @throws ProviderException
     */
    private function send(string $method, string $path, array $options): ResponseInterface
    {
        return $this->http->send($this->connection, $method, $path, PanelHttp::withHeaders($options, ['Accept' => 'application/json']));
    }
}

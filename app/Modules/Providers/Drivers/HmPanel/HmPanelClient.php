<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\HmPanel;

use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\AnswerHints;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\Raw;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP transport for HMPanel's key API (NestJS, under /api at the panel's root; its routes under /api/v1): JSON in, JSON
 * out, an `hmp_…` API key as the bearer on every call. The key acts as one HMPanel admin — a reseller's reaches only its
 * own clients — and the panel answers each key a limited number of calls a minute (60 unless it was made with more).
 *
 * Failures are typed: ConnectionException (nothing answered), AuthenticationException (a key refused, or one without a
 * scope a call needs — HMPanel's 403 «Missing scope: …» — named in its hint), NotFoundException (only HMPanel's own
 * "Client not found", and "Subscription not found" for a client's configs: nodes()), UnexpectedResponseException (a
 * route the panel does not have, a redirect, a web page: a wrong address or a panel before 2.5) and HmPanelApiException
 * (the panel said no, in its `message`; a key past its calls per minute too). The key travels in a header only and
 * reaches no message; a lookup's value travels in the query, and a client's subscription token in a path no message
 * names, so neither is repeated either.
 */
final class HmPanelClient
{
    /** The scopes the shop's calls need (HmPanelProvider): clients read, made and changed, their usage reset, inbounds read. */
    public const SCOPES = ['clients.read', 'clients.write', 'clients.renew', 'inbounds.read'];

    /** The scope of a key made with every right. */
    public const EVERY_SCOPE = '*';

    /** Where the panel serves its API (Nest's global prefix). */
    private const API = '/api';

    /** The route that finds a client by any of its values: its name, its token, its UUID. */
    public const LOOKUP = '/v1/clients/lookup';

    /** HMPanel's 404 for a client it does not have, or not within the key's admin's. */
    private const CLIENT_NOT_FOUND = 'Client not found';

    /** HMPanel's 404 on its subscription routes for a token no client has. */
    private const SUBSCRIPTION_NOT_FOUND = 'Subscription not found';

    /** How the call for a client's configs is named in a message: its token is a secret of the client's. */
    private const NODES = '/subscriptions/{token}/nodes';

    /** How Nest words a 404 for a route it does not have: "Cannot GET /api/v1/…". */
    private const UNKNOWN_ROUTE = '/^Cannot [A-Z]+ \//';

    /** How HMPanel words a key without the scope a route needs. */
    private const MISSING_SCOPE = '/^Missing scope: (\S+)$/D';

    /** What to do about a refused key, in HMPanel's own terms — appended to the generic explanation. */
    private const HINT_KEY = 'کلید API پیدا نشد یا لغو شده است، یا ادمینی که کلید به نام اوست در HMPanel غیرفعال یا منقضی شده؛ در «تنظیمات ← API» پنل کلید تازه‌ای بسازید یا آن ادمین را فعال کنید.';
    private const HINT_ADDRESS = "آدرس پنل همان آدرس صفحه ورود HMPanel است، بدون مسیرهایی مثل \u{2068}/api\u{2069} یا \u{2068}/dashboard\u{2069} (مثل https://panel.example.com)، و نسخه پنل باید 2.5 یا بالاتر باشد.";
    private const HINT_REDIRECT = 'معمولا https به جای http، یا آدرس دیگری برای پنل.';
    private const HINT_NOT_API = 'احتمالا آدرس پنل اشتباه است، مثلا آدرس یکی از صفحه‌های پنل یا سایتی دیگر.';

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
    ) {}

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
     * The client HMPanel finds by `$value`, a part of a link a customer sent (its token, a config's UUID): a page or a
     * redirect in place of the answer may quote the query, so no failure repeats it.
     *
     * @return array<string, mixed>
     * @throws ProviderException
     */
    public function byLink(#[\SensitiveParameter] string $value): array
    {
        return $this->request('GET', self::LOOKUP, ['query' => ['key' => $value], PanelHttp::CARRIES => [$value]]);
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
    public function patch(string $path, array $json): array
    {
        return $this->request('PATCH', $path, ['json' => $json]);
    }

    /** @throws ProviderException */
    public function delete(string $path): void
    {
        $this->request('DELETE', $path, []);
    }

    /**
     * A client's configs as HMPanel lists them for its subscription (GET /api/subscriptions/{token}/nodes): a list of
     * `{link, protocol, tag}`. The token travels in the path, which no message repeats; a token no client has is the
     * contract's NotFoundException, an answer that is no list a failure, never "no configs".
     *
     * @return list<mixed>
     * @throws ProviderException
     */
    public function nodes(string $token): array
    {
        $nodes = $this->request('GET', '/subscriptions/' . rawurlencode($token) . '/nodes', [PanelHttp::CARRIES => [$token]], self::NODES);

        return array_is_list($nodes) ? $nodes : throw new UnexpectedResponseException(200, 'an answer that is not the list of nodes', hint: self::HINT_NOT_API);
    }

    /**
     * What to do about a key without `$missing` scopes, in HMPanel's own terms: a key's scopes are chosen as it is made,
     * so another key is made.
     *
     * @param list<string> $missing
     */
    public static function scopeHint(array $missing): string
    {
        return 'کلید دسترسی ' . implode('، ', $missing) . ' را ندارد؛ در «تنظیمات ← API» پنل کلید تازه‌ای با دسترسی * بسازید، یا با clients.read، clients.write، clients.renew و inbounds.read.';
    }

    /**
     * @param array<string, mixed> $options Guzzle request options
     * @param string|null $named How a message names the call, when its path holds a secret
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function request(string $method, string $path, array $options, ?string $named = null): array
    {
        if (!$this->credentials->usesToken()) {
            throw AuthenticationException::missingCredentials();
        }

        $response = $this->http->send($this->connection, $method, self::API . $path, PanelHttp::withHeaders($options, [
            'Authorization' => 'Bearer ' . (string) $this->credentials->token,
            'Accept' => 'application/json',
        ]));

        return $this->decode($method, $named ?? $path, $response);
    }

    /**
     * The answer's JSON body (PanelHttp::json()), or the typed failure it stands for. `$method` and `$path` name the call
     * in the log.
     *
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function decode(string $method, string $path, ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        try {
            $body = PanelHttp::json($response, $method !== 'GET', new AnswerHints(redirect: self::HINT_REDIRECT, unknownRoute: self::HINT_ADDRESS, notApi: self::HINT_NOT_API));
        } catch (UnexpectedResponseException $e) {
            // The key's calls a minute run out, said in no JSON (a limiter in front of the panel): still that.
            throw $status === 429 ? HmPanelApiException::rateLimited($method, $path, '') : $e;
        }
        if ($status < 300) {
            return $body;
        }

        // Nest's sentence, or its validation's list.
        $said = Raw::line($body['message'] ?? $body['error'] ?? null);

        throw match (true) {
            $status === 401 => AuthenticationException::rejectedToken(401, self::HINT_KEY, $said),
            $status === 403 && preg_match(self::MISSING_SCOPE, $said, $scope) === 1 => AuthenticationException::insufficientScope($said, self::scopeHint([$scope[1]])),
            $status === 404 && $said === self::CLIENT_NOT_FOUND => new NotFoundException("HMPanel {$method} {$path}: {$said}"),
            $status === 404 && $said === self::SUBSCRIPTION_NOT_FOUND && $path === self::NODES => new NotFoundException("HMPanel {$method} {$path}: {$said}"),
            // Nest's words name the route asked for: the panel's address, which no message repeats.
            $status === 404 && preg_match(self::UNKNOWN_ROUTE, $said) === 1 => new UnexpectedResponseException(404, hint: self::HINT_ADDRESS),
            $status === 429 => HmPanelApiException::rateLimited($method, $path, $said),
            default => new HmPanelApiException($method, $path, $status, $said),
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\VpnUi;

use App\Core\Security\Totp;
use App\Modules\Providers\Enums\AuthenticationFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\AnswerHints;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelSignIn;
use App\Modules\Providers\Support\PanelTokens;
use App\Modules\Providers\Support\Raw;
use GuzzleHttp\Cookie\SetCookie;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP transport for the VPN-UI panel (Sir-MmD/vpn-ui, written from v1.9.4, whose controllers are `main`'s at commit
 * 9b5b5b1d): its routes under /panel/api, and the few it keeps under /panel. Form fields in — a client as JSON text in
 * one of them —, the envelope {"success": bool, "msg": string, "obj": mixed} out, with HTTP 200 for a refusal too.
 *
 * VPN-UI has no API tokens: the client signs in at POST /login with an admin's username and password (and a one-time
 * code, when the admin's two-factor login is on) and keeps the session cookie it is given, `vpn-ui` — for the client's
 * life and, for a saved server, across requests (PanelSignIn, PanelTokens): the panel's Telegram bot reports every
 * sign-in. A session it does not know is a 401 under /panel, as every request is marked XHR; under /panel/api it is a
 * bare 404 — and so is a route it does not have. A bare 404 is therefore answered by one new sign-in, and is an unknown
 * route only when the fresh session meets it too; the panel refuses it before any handler, so no write is sent twice.
 *
 * Failures are typed: ConnectionException (nothing answered), AuthenticationException (credentials refused),
 * UnexpectedResponseException (an unknown route, a redirect, a page: a wrong address, a 3x-ui panel, a VPN-UI too old)
 * and VpnUiApiException (the panel said no, and why).
 */
final class VpnUiClient
{
    /** The oldest VPN-UI the shop works with: from it an account that no inbound serves can be taken off the panel. */
    public const FLOOR = '1.9.3';

    /** A new client. */
    public const ADD = '/panel/api/inbounds/addClient';

    /** A client changed, by its credential on the inbound the call names: the credential follows. */
    public const UPDATE = '/panel/api/inbounds/updateClient/';

    /** What the panel runs, beside the release it could be updated to. */
    public const VERSION = '/panel/api/server/checkUpdate';

    private const SIGN_IN = '/login';

    /** The session cookie: 3x-ui's has another name. */
    private const COOKIE = 'vpn-ui';

    /** What tells VPN-UI's kept sign-ins from another panel's (PanelTokens::issuedFor()). */
    private const KIND = 'vpn-ui';

    /** What a customer's secret in a call's path is shown as. */
    private const HIDDEN = '…';

    private const HINT_ADDRESS = "آدرس باید با مسیر پایه پنل باشد (مثل \u{2068}https://host:2083/aX9k2m\u{2069}) و پنل باید \u{2068}VPN-UI\u{2069} نسخه " . self::FLOOR . " یا بالاتر باشد؛ برای پنل \u{2068}3x-ui\u{2069} کانکتور \u{2068}3X-UI\u{2069} را انتخاب کنید.";
    private const HINT_REDIRECT = "معمولا \u{2068}https\u{2069} به جای \u{2068}http\u{2069}، یا آدرس با مسیر پایه پنل.";
    private const HINT_FORBIDDEN = "پنل این آدرس را نپذیرفت: اگر در تنظیمات \u{2068}VPN-UI\u{2069} دامنه پنل (\u{2068}Listen Domain\u{2069}) تعیین شده، آدرس پنل را با همان دامنه بدهید؛ اگر پنل \u{2068}3x-ui\u{2069} است، کانکتور \u{2068}3X-UI\u{2069} را انتخاب کنید.";
    private const HINT_OTHER_PANEL = "این پنل \u{2068}VPN-UI\u{2069} نیست؛ برای پنل \u{2068}3x-ui\u{2069} کانکتور \u{2068}3X-UI\u{2069} را انتخاب کنید.";
    private const HINT_TWO_FACTOR = "ورود دومرحله‌ای این ادمین در \u{2068}VPN-UI\u{2069} روشن است؛ کلید \u{2068}TOTP\u{2069} آن را در همین فرم وارد کنید، یا با ادمین دیگری وصل شوید.";

    /** What to do about an answer that is not VPN-UI's API. */
    public const HINT_NOT_API = 'احتمالا آدرس پنل اشتباه است، مثلا آدرس سایتی دیگر یا آدرس بدون مسیر پایه پنل.';

    private readonly PanelSignIn $signIn;

    /** `$tokens`: where the session outlives the client, for the saved server `$server`; null: for its life alone. */
    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
        /** Base32 TOTP secret, for an admin whose two-factor login is on. */
        #[\SensitiveParameter]
        private readonly ?string $totpSecret = null,
        ?PanelTokens $tokens = null,
        ?int $server = null,
    ) {
        $this->signIn = new PanelSignIn('VPN-UI', $http->logger, $connection, $credentials, $this->traded(...), $tokens, $server, self::KIND);
    }

    /**
     * The `obj` of a read. `$carried`: a customer's secret in the query, which no failure names.
     *
     * @param array<string, scalar> $query
     * @throws ProviderException
     */
    public function get(string $path, array $query = [], #[\SensitiveParameter] ?string $carried = null): mixed
    {
        return self::content($this->request('GET', $path, ($query === [] ? [] : ['query' => $query]) + self::carries($carried), $path));
    }

    /**
     * The `obj` of one of the reads VPN-UI takes as a POST (its settings, who is online).
     *
     * @throws ProviderException
     */
    public function getByPost(string $path): mixed
    {
        return self::content($this->request('POST', $path, [], $path));
    }

    /**
     * The `obj` of a write, POSTed as form fields — a list as its field repeated, as the panel reads one —; null when the
     * panel says no more than that it was done. `$carried`: a customer's secret that ends the path — `$path` goes without
     * it —, which no failure names.
     *
     * @param array<string, scalar|list<int>> $fields
     * @throws ProviderException
     */
    public function post(string $path, array $fields = [], #[\SensitiveParameter] ?string $carried = null): mixed
    {
        $options = $fields === [] ? [] : ['headers' => ['Content-Type' => 'application/x-www-form-urlencoded'], 'body' => self::form($fields)];

        return $this->request('POST', $path . rawurlencode($carried ?? ''), $options + self::carries($carried), $carried !== null ? $path . self::HIDDEN : $path)['obj'] ?? null;
    }

    /**
     * The one write VPN-UI takes as JSON (a client's counters).
     *
     * @param array<string, mixed> $json
     * @throws ProviderException
     */
    public function postJson(string $path, array $json): void
    {
        $this->request('POST', $path, ['json' => $json], $path);
    }

    /**
     * Send a signed-in request: the envelope of its success. `$shown` names the call in the log.
     *
     * @param array<string, mixed> $options Guzzle request options, and PanelHttp::CARRIES
     * @return array<string, mixed>
     * @throws ProviderException
     */
    private function request(string $method, string $path, array $options, string $shown): array
    {
        $unknown = false;
        try {
            $response = $this->signIn->send(function (#[\SensitiveParameter] string $session) use ($method, $path, $options, &$unknown): ResponseInterface {
                $response = $this->send($method, $path, PanelHttp::withHeaders($options, ['Cookie' => self::COOKIE . '=' . $session]));
                $unknown = $response->getStatusCode() === 404 && trim((string) $response->getBody()) === '';

                // The panel's bare 404 is a session it does not know, or a route: PanelSignIn signs in anew on a 401.
                return $unknown ? $response->withStatus(401) : $response;
            });
        } catch (AuthenticationException $e) {
            throw $unknown && $e->failure === AuthenticationFailure::Session ? new UnexpectedResponseException(404, hint: self::HINT_ADDRESS) : $e;
        }

        $body = self::decode($response, write: $method !== 'GET');
        if (!Raw::bool($body, 'success')) {
            throw VpnUiApiException::refused($method, $shown, $response->getStatusCode(), self::said($body));
        }

        return $body;
    }

    /**
     * The admin's username and password traded for a session (PanelSignIn): the value of the cookie VPN-UI sets. A
     * success that sets none of that name is another panel's — 3x-ui signs in at the same route.
     *
     * @throws ProviderException
     */
    private function traded(): string
    {
        $fields = ['username' => (string) $this->credentials->username, 'password' => (string) $this->credentials->password];
        if (($this->totpSecret ?? '') !== '') {
            $fields['twoFactorCode'] = Totp::code((string) $this->totpSecret);
        }
        $response = $this->send('POST', self::SIGN_IN, ['form_params' => $fields]);
        if (in_array($response->getStatusCode(), [403, 404], true)) {
            // No sign-in of VPN-UI's: a host it does not answer for, or a newer 3x-ui, which wants a CSRF token first.
            throw new UnexpectedResponseException($response->getStatusCode(), hint: self::hints()->of($response->getStatusCode()));
        }

        $body = self::decode($response);
        if (!Raw::bool($body, 'success')) {
            // Said only once the password was right: the admin has a second factor, and no code was sent.
            $twoFactor = Raw::bool(Raw::array($body, 'obj'), 'twoFactorRequired');

            throw AuthenticationException::loginFailed(self::said($body), $twoFactor, $twoFactor ? self::HINT_TWO_FACTOR : '');
        }
        foreach ($response->getHeader('Set-Cookie') as $header) {
            $cookie = SetCookie::fromString($header);
            if ($cookie->getName() === self::COOKIE && (string) $cookie->getValue() !== '') {
                return (string) $cookie->getValue();
            }
        }

        throw new UnexpectedResponseException($response->getStatusCode(), 'a sign-in without VPN-UI\'s session', hint: self::HINT_OTHER_PANEL);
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
     * The envelope, or the failure of an answer that is none (PanelHttp::unreadable()): a redirect, a page, JSON of
     * something else. A `$write` answered so with a success may have been done.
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

    /**
     * The panel's own words on one line: a reason of several parts ends in a line break of its own.
     *
     * @param array<string, mixed> $body
     */
    private static function said(array $body): string
    {
        return trim((string) preg_replace(['/\s+/u', '/ \)\z/'], [' ', ')'], Raw::string($body, 'msg')));
    }

    /**
     * Form fields as the panel reads them: a switch as true or false, a list as its field repeated.
     *
     * @param array<string, scalar|list<int>> $fields
     */
    private static function form(array $fields): string
    {
        $pairs = [];
        foreach ($fields as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                $pairs[] = rawurlencode($name) . '=' . rawurlencode(is_bool($item) ? ($item ? 'true' : 'false') : (string) $item);
            }
        }

        return implode('&', $pairs);
    }

    /** @return array<string, list<string>> */
    private static function carries(#[\SensitiveParameter] ?string $secret): array
    {
        return $secret !== null ? [PanelHttp::CARRIES => [$secret]] : [];
    }

    /**
     * Every request asks for English — what the panel says is kept for the owner and read by VpnUiApiException — and is
     * marked XHR, without which the routes under /panel answer a lost session with a redirect.
     *
     * @param array<string, mixed> $options
     * @throws ProviderException
     */
    private function send(string $method, string $path, array $options): ResponseInterface
    {
        return $this->http->send($this->connection, $method, $path, PanelHttp::withHeaders($options, ['Accept' => 'application/json', 'Accept-Language' => 'en-US', 'X-Requested-With' => 'XMLHttpRequest']));
    }

    /** VPN-UI's likely causes of an answer that is not its API: it answers a 403 only for a host that is not its own. */
    private static function hints(): AnswerHints
    {
        return new AnswerHints(redirect: self::HINT_REDIRECT, unknownRoute: self::HINT_ADDRESS, notApi: self::HINT_NOT_API, byStatus: [403 => self::HINT_FORBIDDEN]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Providers\Drivers\Hiddify;

use App\Core\Application;
use App\Modules\Providers\Enums\AuthMode;
use App\Modules\Providers\Enums\ConnectionFailure;
use App\Modules\Providers\Exceptions\AuthenticationException;
use App\Modules\Providers\Exceptions\ConnectionException;
use App\Modules\Providers\Exceptions\NotFoundException;
use App\Modules\Providers\Exceptions\ProviderException;
use App\Modules\Providers\Exceptions\UnexpectedResponseException;
use App\Modules\Providers\Support\AnswerHints;
use App\Modules\Providers\Support\PanelConnection;
use App\Modules\Providers\Support\PanelCredentials;
use App\Modules\Providers\Support\PanelHttp;
use App\Modules\Providers\Support\PanelSecrets;
use App\Modules\Providers\Support\Raw;
use Psr\Http\Message\ResponseInterface;

/**
 * HTTP transport for Hiddify Manager's API v2 (Flask, under the panel's admin path — the server's address —: the admin
 * API at /api/v2/admin, the panel's version at /api/v2/panel): JSON in, JSON out, an admin's UUID as the
 * `Hiddify-API-Key` on every call, in lower case as Hiddify keeps it (10.x looks it up as it is sent). The key acts as
 * that admin, who sees the users of its own branch only. A client as one user (asUser()) calls the user API under the
 * user path instead, that user's UUID its key. Every route ends with a slash: without it Flask redirects.
 *
 * Hiddify refuses (400 «invalid») a User-Agent its bot list knows — the shop's own «AmoBot/…» among them —, so every
 * call says it is «Amo-Connector/<version>», which no pattern of that list matches. Behind Hiddify's HAProxy, a path
 * that is not the admin's reaches a decoy website: a page, not JSON.
 *
 * Failures are typed: ConnectionException (nothing answered), AuthenticationException (the key refused: 401 on 14.x,
 * 403 «Unathorized» (sic) before), NotFoundException (only Hiddify's own «User not found», and «You have no user» for an
 * empty list), UnexpectedResponseException (a redirect, a page, a route the panel does not have: a wrong address or a
 * panel too old) and HiddifyApiException (the panel said no). The key travels in a header only, and a user's UUID in a
 * path or in an answer is masked in whatever a failure quotes: it is the customer's credential. No answer's body goes
 * into a failure — a listing carries every user's private keys.
 */
final class HiddifyClient
{
    /** Where the admin API is, under the address. */
    public const ADMIN = '/api/v2/admin';

    /** Where the panel's own information is, under the address. */
    public const PANEL = '/api/v2/panel';

    /** Where the user API is, under the user path — where the customer's links start (asUser()). */
    public const USER = '/api/v2/user';

    /** What the shop calls itself to Hiddify: no word of its bot list (ua-parser's spiders) — «bot» is one. */
    private const AGENT = 'Amo-Connector';

    private const UUID = '/[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}/';

    /** Hiddify's words for a user it does not have (or not in the key's admin's branch), and for an empty list. */
    private const NOT_FOUND = '/user not found|^you have no user/i';

    /** How Hiddify refuses a key: «Unathorized» (sic) before 14, «Unauthorized» on 14. */
    private const REFUSED_KEY = '/^una?u?thori[sz]ed/i';

    /** Hiddify 11 answers a route it does not have with a 500 quoting Werkzeug's 404. */
    private const UNKNOWN_ROUTE = '/^404 Not Found/i';

    /** Hiddify's refusal of a UUID one of its users has, and the database's (a 13.x panel's deleted user keeps it). */
    private const EXISTS = '/^the user exists/i';
    private const DUPLICATE = '/duplicate|unique constraint|integrityerror/i';

    /** A user limit of the key's admin: users, active users, total traffic, online users. */
    private const LIMIT = '/limit reached/i';

    /** Hiddify's 400 for a path that is not the admin's, and for a User-Agent of its bot list. */
    private const INVALID_PATH = 'invalid request';
    private const INVALID_AGENT = 'invalid';

    /**
     * Hiddify 14's 403s on a child node: an admin's or agent's key refused there altogether («Only the super admin can
     * manage a node; use the parent panel»), and any write refused («Users and admins are managed on the parent panel;
     * on a node they are read-only»).
     */
    private const CHILD_NODE = '/manage a node|managed on the parent panel/i';

    /** What of an error of Hiddify's own (a 5xx) may be repeated: a short sentence, no statement, values or trace. */
    private const OWN_MAX = 160;
    private const NOT_OWN = '/\[SQL|\[parameters|Traceback|\n/i';

    /** The longest panel message kept. */
    private const SAID_MAX = 300;

    /** What to do about a refusal, in Hiddify's own terms — appended to the generic explanation. */
    private const HINT_KEY = "«کلید API» همان UUID آخر لینک پنل ادمین است (\u{2068}https://panel.example.com/AdminPath/UUID\u{2069})؛ UUID ادمینی را بدهید که در پنل هست، و آدرس پنل را با مسیر همان پنل.";
    private const HINT_ADDRESS = "آدرس پنل لینک پنل ادمین \u{2068}Hiddify\u{2069} است تا پیش از UUID ادمین (مثل \u{2068}https://panel.example.com/AdminPath\u{2069})، و نسخه پنل باید 10.50 یا بالاتر باشد.";
    private const HINT_REDIRECT = "معمولا \u{2068}https\u{2069} به جای \u{2068}http\u{2069}، یا آدرس دیگری برای پنل.";
    private const HINT_NOT_API = "احتمالا مسیر ادمین در آدرس پنل اشتباه است: \u{2068}Hiddify\u{2069} به هر مسیر دیگری سایت پوششی خود را نشان می‌دهد. آدرس پنل لینک پنل ادمین است تا پیش از UUID ادمین.";
    public const HINT_SHAPE = "پاسخ پنل شبیه پاسخ‌های \u{2068}Hiddify API\u{2069} نبود؛ آدرس پنل لینک پنل ادمین است تا پیش از UUID ادمین.";
    private const HINT_PATH = 'مسیر آدرس پنل مسیر ادمین نیست (شاید مسیر لینک کاربران است)؛ لینک پنل ادمین را تا پیش از UUID ادمین بدهید.';
    private const HINT_AGENT = "\u{2068}Hiddify\u{2069} درخواست را به خاطر \u{2068}User-Agent\u{2069} آن رد کرد؛ اگر پراکسی یا \u{2068}CDN\u{2069} جلوی پنل این هدر را عوض می‌کند، آن را خاموش کنید.";
    private const HINT_LIMIT = 'ادمین «کلید API» به سقف کاربر، کاربر فعال یا ترافیکی که در پنل برایش گذاشته شده رسیده است؛ سقف این ادمین را در پنل بالا ببرید، یا کاربری را خاموش یا حذف کنید.';
    private const HINT_ANOTHER = 'این کاربر زیرمجموعه ادمین «کلید API» نیست؛ UUID یک سوپر ادمین، یا ادمینی را بدهید که کاربران فروشگاه را ساخته است.';
    private const HINT_NODE = "این آدرس یک نود فرزند \u{2068}Hiddify\u{2069} است، که کاربرانش را پنل اصلی (والد) اداره می‌کند؛ آدرس پنل و «کلید API» را از پنل اصلی بدهید.";
    private const HINT_USER_PATH = "پنل در مسیر لینک کاربران کانفیگ‌های این کاربر را نداد: آن مسیر به همین پنل نمی‌رسد. اگر «آدرس اشتراک» سرور پر است، باید پیشوند لینک کاربران همین پنل باشد، تا پیش از UUID کاربر (مثل \u{2068}https://sub.example.com/UserPath\u{2069}).";
    private const HINT_USER_REDIRECT = "مسیر لینک کاربران درخواست کانفیگ‌ها را به آدرس دیگری فرستاد (معمولا \u{2068}https\u{2069} به جای \u{2068}http\u{2069}). اگر «آدرس اشتراک» سرور پر است، آن را با همان آدرسی بدهید که لینک کاربران با آن باز می‌شود، تا پیش از UUID کاربر.";

    public function __construct(
        private readonly PanelHttp $http,
        private readonly PanelConnection $connection,
        private readonly PanelCredentials $credentials,
        /** A client of the user API as one user (asUser()), whose failures are read for that path. */
        private readonly bool $asUser = false,
    ) {}

    /**
     * A client of the user API (USER) as the user `$uuid`, its UUID the key — the admin's is never sent there —, on a
     * connection of its own rooted at `$base`, where the customer's links start (HiddifyProvider::linkBase(): the user
     * path, never the admin's), with this one's TLS rule, timeout and proxy.
     */
    public function asUser(string $base, string $uuid): self
    {
        $connection = new PanelConnection(rtrim($base, '/'), $this->connection->verifyTls, $this->connection->timeout, proxy: $this->connection->proxy, secrets: $this->connection->secrets);

        return new self($this->http, $connection, new PanelCredentials(AuthMode::Token, token: strtolower($uuid)), asUser: true);
    }

    /** The User-Agent of every call. */
    public static function userAgent(): string
    {
        return self::AGENT . '/' . Application::VERSION;
    }

    /**
     * @return array<mixed> The answer: an object, or a list
     * @throws ProviderException
     */
    public function get(string $path): array
    {
        return $this->request('GET', $path, []);
    }

    /**
     * GET a route that answers a list, held to being one: an empty object, decoded, would read as an empty list.
     *
     * @return array<mixed>
     * @throws ProviderException
     */
    public function list(string $path): array
    {
        return $this->request('GET', $path, [], list: true);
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
    public function patch(string $path, array $json): array
    {
        return $this->request('PATCH', $path, ['json' => $json]);
    }

    /** @throws ProviderException */
    public function delete(string $path): void
    {
        $this->request('DELETE', $path, []);
    }

    /** Text with every UUID in it masked: a user's is its credential. */
    public static function mask(string $text): string
    {
        return preg_replace(self::UUID, '…', $text) ?? '';
    }

    /**
     * @param array<string, mixed> $options Guzzle request options
     * @return array<mixed>
     * @throws ProviderException
     */
    private function request(string $method, string $path, array $options, bool $list = false): array
    {
        if (!$this->credentials->usesToken()) {
            throw AuthenticationException::missingCredentials();
        }

        try {
            $response = $this->http->send($this->connection, $method, $path, PanelHttp::withHeaders($options, [
                'Hiddify-API-Key' => strtolower(trim((string) $this->credentials->token)),
                'Accept' => 'application/json',
                'User-Agent' => self::userAgent(),
            ]));

            $body = $this->decode($method, self::mask($path), $response);
        } catch (ConnectionException|AuthenticationException|UnexpectedResponseException|HiddifyApiException $e) {
            throw $this->asUser ? self::userFailure($method, self::mask($path), $e) : $e;
        }
        if ($list && (!array_is_list($body) || !str_starts_with(ltrim((string) $response->getBody()), '['))) {
            throw new UnexpectedResponseException(200, 'an answer that is not the list asked for', hint: self::HINT_SHAPE);
        }

        return $body;
    }

    /**
     * A failure of the user API as what it says on that path, about this call alone — the admin API the user was read by
     * works, so the server is not left alone for it: the key refused (no user of that UUID where the links start), a
     * page, a route the panel does not have there, a path that is not a user path, nothing taking the connection there
     * (`0`: no status) or a proxy's error page — the start of the links reaching no user API of this panel's —, or a
     * redirect (`https` for `http`, another host). A timeout stays the server's failure, with what to check there: it
     * cost the whole timeout, so the server is left alone for a while rather than every look waiting it out. Any other
     * failure as it is.
     */
    private static function userFailure(string $method, string $shown, ProviderException $e): ProviderException
    {
        if ($e instanceof ConnectionException && $e->failure === ConnectionFailure::Timeout) {
            return $e->withHint(self::HINT_USER_PATH);
        }
        [$status, $said, $hint] = match (true) {
            $e instanceof ConnectionException => [0, $e->detail, self::HINT_USER_PATH],
            $e instanceof AuthenticationException => [$e->httpStatus, $e->panelMessage, self::HINT_USER_PATH],
            $e instanceof UnexpectedResponseException && $e->isRedirect() => [$e->httpStatus, $e->location, self::HINT_USER_REDIRECT],
            $e instanceof UnexpectedResponseException => [$e->httpStatus, $e->excerpt, self::HINT_USER_PATH],
            $e instanceof HiddifyApiException && $e->hint === self::HINT_PATH => [$e->httpStatus, $e->panelMessage, self::HINT_USER_PATH],
            default => [null, '', ''],
        };

        return $status === null ? $e : new HiddifyApiException($method, $shown, $status, $said, $hint);
    }

    /**
     * The answer's JSON (PanelHttp::json()) — judged by parsing it: 10.x answers some routes with JSON text as a page —, or
     * the typed failure it stands for: a page is HAProxy's decoy site, mostly, for a path that is not the admin's. `$method` and `$shown` (the path, masked) name the call in the log.
     *
     * @return array<mixed>
     * @throws ProviderException
     */
    private function decode(string $method, string $shown, ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        $hints = new AnswerHints(redirect: self::HINT_REDIRECT, unknownRoute: self::HINT_ADDRESS, notApi: self::HINT_NOT_API, refused: self::HINT_NOT_API);
        $body = PanelHttp::json($response, $method !== 'GET', $hints, self::mask(...));
        if ($status < 300) {
            return $body;
        }

        // Judged by what Hiddify said, quoted masked: a common word may be a secret of the server's too (a proxy's password).
        $said = self::said($body);
        $quoted = self::quoted($said);
        $unknownRoute = $status >= 500 && preg_match(self::UNKNOWN_ROUTE, $said) === 1;

        throw match (true) {
            $status === 401, $status === 403 && preg_match(self::REFUSED_KEY, $said) === 1 => AuthenticationException::rejectedToken($status, self::HINT_KEY, $quoted),
            $status === 403 && preg_match(self::CHILD_NODE, $said) === 1 => new HiddifyApiException($method, $shown, 403, $quoted, self::HINT_NODE, broken: true),
            $status === 403 => new HiddifyApiException($method, $shown, 403, $quoted, self::HINT_ANOTHER),
            ($status === 404 || $unknownRoute) && preg_match(self::NOT_FOUND, $said) === 1 => new NotFoundException("Hiddify {$method} {$shown}: {$quoted}"),
            // A route the panel does not have: its words name the address, which no message repeats.
            $status === 404, $unknownRoute => new UnexpectedResponseException(404, hint: self::HINT_ADDRESS),
            $status === 400 && $said === self::INVALID_PATH => new HiddifyApiException($method, $shown, 400, $quoted, self::HINT_PATH, broken: true),
            $status === 400 && $said === self::INVALID_AGENT => new HiddifyApiException($method, $shown, 400, $quoted, self::HINT_AGENT, broken: true),
            $status === 400 && preg_match(self::EXISTS, $said) === 1 => new HiddifyApiException($method, $shown, 400, $quoted, clash: true),
            $status >= 500 && preg_match(self::DUPLICATE, $said) === 1 => new HiddifyApiException($method, $shown, $status, 'Duplicate entry', clash: true),
            $status === 400 && preg_match(self::LIMIT, $said) === 1 => new HiddifyApiException($method, $shown, 400, $quoted, self::HINT_LIMIT),
            $status >= 500 => new HiddifyApiException($method, $shown, $status, mb_strlen($said) <= self::OWN_MAX && preg_match(self::NOT_OWN, $said) !== 1 ? $quoted : ''),
            default => new HiddifyApiException($method, $shown, $status, $quoted),
        };
    }

    /**
     * What a failure may quote of the panel's words: a UUID in them masked, and the server's secrets (its hidden path, its
     * proxy's password) — before the cut: one cut through shows in part.
     */
    private static function quoted(string $said): string
    {
        return mb_substr(PanelSecrets::hide(self::mask($said)), 0, self::SAID_MAX);
    }

    /**
     * The panel's words as one line: `msg` (Hiddify's own), else `message` (its framework's, answering JSON), and for a
     * validation the fields it refused with why — never the values sent.
     *
     * @param array<mixed> $body
     */
    private static function said(array $body): string
    {
        $message = $body['msg'] ?? $body['message'] ?? null;
        $said = is_scalar($message) ? (string) $message : '';

        $issues = [];
        $fields = Raw::array(Raw::objectOf($body['detail'] ?? null), 'json');
        foreach ($fields as $field => $why) {
            // Marshmallow's (before 14): a field and its messages; pydantic's (14): a list of {loc, msg, …}.
            $issues[] = is_array($why) && isset($why['msg'])
                ? implode('.', Raw::stringsOf($why['loc'] ?? null)) . ': ' . Raw::string($why, 'msg')
                : "{$field}: " . implode(' ', Raw::stringsOf($why));
        }

        return $issues === [] ? $said : ltrim("{$said}: " . implode('; ', $issues), ': ');
    }
}
